<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model;

use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;

/**
 * Downloads the selected list (one GET, nothing sent about the site) and stores it.
 *
 * Fails open: on any error the last good list is kept and the error recorded.
 */
class Updater
{
    public const MAX_ENTRIES = 200000;
    public const MAX_BYTES = 8388608; // 8 MB; the largest Vetter list is under 1 MB
    public const TIMEOUT = 15;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Storage
     */
    private $storage;

    /**
     * @var CurlFactory
     */
    private $curlFactory;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var HostCheck
     */
    private $hostCheck;

    /**
     * @param Config $config
     * @param Storage $storage
     * @param CurlFactory $curlFactory
     * @param LoggerInterface $logger
     * @param HostCheck $hostCheck
     */
    public function __construct(
        Config $config,
        Storage $storage,
        CurlFactory $curlFactory,
        LoggerInterface $logger,
        HostCheck $hostCheck
    ) {
        $this->config = $config;
        $this->storage = $storage;
        $this->curlFactory = $curlFactory;
        $this->logger = $logger;
        $this->hostCheck = $hostCheck;
    }

    /**
     * Refresh the list. Does nothing while the module is disabled.
     *
     * @return array ['ok' => bool, 'status' => 'updated'|'not_modified'|'disabled'|'error', 'message' => string]
     */
    public function refresh(): array
    {
        if (!$this->config->isEnabled()) {
            return ['ok' => false, 'status' => 'disabled', 'message' => 'Vetter is disabled.'];
        }
        $url = $this->config->getListUrl();
        if ($url === '') {
            return $this->fail('The custom list URL is missing or is not https.');
        }
        $host = $this->hostCheck->check($url);
        if (!$host['ok']) {
            return $this->fail($host['error'] . ' Kept the last good list.');
        }

        $meta = $this->storage->getMeta();
        $sameUrl = ($meta['url'] ?? '') === $url && $this->storage->getPacked() !== '';
        $headers = ['User-Agent' => Config::USER_AGENT, 'Accept' => 'text/plain'];
        if ($sameUrl && !empty($meta['etag'])) {
            $headers['If-None-Match'] = (string) $meta['etag'];
        }
        if ($sameUrl && !empty($meta['last_modified'])) {
            $headers['If-Modified-Since'] = (string) $meta['last_modified'];
        }

        $tooLarge = false;
        try {
            $curl = $this->curlFactory->create();
            $curl->setTimeout(self::TIMEOUT);
            $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::TIMEOUT);
            $curl->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            $curl->setOption(CURLOPT_SSL_VERIFYPEER, true);
            $curl->setOption(CURLOPT_SSL_VERIFYHOST, 2);
            $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
            if ($host['resolve'] !== '') {
                $curl->setOption(CURLOPT_RESOLVE, [$host['resolve']]); // connect to the address checked above
            }
            // Size cap: refuse a declared Content-Length over the cap, and abort a body that grows past it.
            // No compressed transfer, so the cap is the size of what is kept in memory.
            $curl->setOption(CURLOPT_MAXFILESIZE, self::MAX_BYTES);
            $curl->setOption(CURLOPT_NOPROGRESS, false);
            $curl->setOption(
                CURLOPT_PROGRESSFUNCTION,
                static function ($handle, $total, $now) use (&$tooLarge) {
                    if ($total > self::MAX_BYTES || $now > self::MAX_BYTES) {
                        $tooLarge = true;
                        return 1;
                    }
                    return 0;
                }
            );
            $curl->setHeaders($headers);
            $curl->get($url);
            $status = (int) $curl->getStatus();
            $body = (string) $curl->getBody();
            $responseHeaders = array_change_key_case((array) $curl->getHeaders(), CASE_LOWER);
        } catch (\Exception $e) {
            if ($tooLarge || stripos($e->getMessage(), 'file size') !== false) {
                return $this->fail('The download is too large to be a Vetter list. Kept the last good list.');
            }
            return $this->fail('Download failed: ' . $e->getMessage());
        }

        $now = time();
        if ($status === 304 && $sameUrl) {
            $meta['checked_at'] = $now;
            $meta['last_error'] = '';
            $this->storage->saveMeta($meta);
            return ['ok' => true, 'status' => 'not_modified', 'message' => 'The list has not changed.'];
        }
        if ($status >= 300 && $status < 400) {
            return $this->fail('Download failed: HTTP ' . $status . ' (redirects are not followed; '
                . 'use the final https:// address). Kept the last good list.');
        }
        if ($status !== 200) {
            return $this->fail('Download failed: HTTP ' . $status . '. Kept the last good list.');
        }
        if (strlen($body) > self::MAX_BYTES) {
            return $this->fail('The download is too large to be a Vetter list. Kept the last good list.');
        }

        $parsed = VetterList::parse($body, self::MAX_ENTRIES);
        unset($body);
        if ($parsed === null) {
            return $this->fail(
                'The download is not an IP list (HTML page, junk or too many entries). Kept the last good list.'
            );
        }

        $this->storage->saveList($parsed['packed'], [
            'url' => $url,
            'entries' => (int) $parsed['entries'],
            'ranges' => (int) $parsed['ranges'],
            'generated' => (string) $parsed['generated'],
            'etag' => $this->header($responseHeaders, 'etag'),
            'last_modified' => $this->header($responseHeaders, 'last-modified'),
            'fetched_at' => $now,
            'checked_at' => $now,
            'last_error' => '',
            'error_at' => 0,
        ]);
        return [
            'ok' => true,
            'status' => 'updated',
            'message' => sprintf('Loaded %d entries.', (int) $parsed['entries']),
        ];
    }

    /**
     * Record an error, keep the stored list.
     *
     * @param string $message
     * @return array
     */
    private function fail(string $message): array
    {
        $meta = $this->storage->getMeta();
        $meta['last_error'] = $message;
        $meta['error_at'] = time();
        try {
            $this->storage->saveMeta($meta);
        } catch (\Exception $e) {
            $this->logger->warning('Vetter: could not save list status: ' . $e->getMessage());
        }
        $this->logger->info('Vetter: ' . $message);
        return ['ok' => false, 'status' => 'error', 'message' => $message];
    }

    /**
     * One response header as a string.
     *
     * @param array $headers
     * @param string $name
     * @return string
     */
    private function header(array $headers, string $name): string
    {
        $value = $headers[$name] ?? '';
        if (is_array($value)) {
            $value = (string) end($value);
        }
        return trim((string) $value);
    }
}
