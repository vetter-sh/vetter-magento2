<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model;

/**
 * Refuses list URLs that point inside the server's own network (SSRF guard).
 *
 * The host is resolved once; every address it resolves to must be public. The download is
 * then pinned to the checked address (CURLOPT_RESOLVE), so a second DNS answer cannot
 * redirect it to an internal address.
 */
class HostCheck
{
    /**
     * Resolve the host of an https URL to one public address.
     *
     * @param string $url
     * @return array ['ok' => bool, 'error' => string, 'resolve' => string CURLOPT_RESOLVE entry, '' for IP hosts]
     */
    public function check(string $url): array
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
        if ($host === '') {
            return $this->fail('The list URL has no host.');
        }
        $port = (int) ($parts['port'] ?? 443);

        if (VetterList::isIp($host)) {
            return VetterList::isLocal($host)
                ? $this->fail('The list URL points to a local or private address.')
                : ['ok' => true, 'error' => '', 'resolve' => ''];
        }
        if ($host === 'localhost' || substr($host, -10) === '.localhost' || strpos($host, '.') === false) {
            return $this->fail('The list URL points to a local host name.');
        }

        $addresses = [];
        // Magento turns PHP warnings into exceptions: a failed lookup just yields no addresses.
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $v4 = gethostbynamel($host);
        } catch (\Throwable $e) {
            $v4 = false;
        }
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $v6 = dns_get_record($host, DNS_AAAA);
        } catch (\Throwable $e) {
            $v6 = false;
        }
        if (is_array($v4)) {
            $addresses = $v4;
        }
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (!empty($record['ipv6'])) {
                    $addresses[] = (string) $record['ipv6'];
                }
            }
        }
        $addresses = array_values(array_filter(array_unique($addresses), [VetterList::class, 'isIp']));
        if (!$addresses) {
            return $this->fail('Could not resolve the host of the list URL.');
        }
        foreach ($addresses as $address) {
            if (VetterList::isLocal($address)) {
                return $this->fail('The list URL resolves to a local or private address.');
            }
        }
        $pin = $addresses[0];
        if (strpos($pin, ':') !== false) {
            $pin = '[' . $pin . ']';
        }
        return ['ok' => true, 'error' => '', 'resolve' => $host . ':' . $port . ':' . $pin];
    }

    /**
     * Failed check.
     *
     * @param string $message
     * @return array
     */
    private function fail(string $message): array
    {
        return ['ok' => false, 'error' => $message, 'resolve' => ''];
    }
}
