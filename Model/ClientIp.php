<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * The visitor address Vetter checks, with a guard against forged proxy headers.
 *
 * Reads the same settings as Magento's RemoteAddress (the alternativeHeaders and
 * trustedProxies arguments in di.xml are inherited by this class), but Magento reads
 * those headers from any connection and, without trustedProxies, takes the left-most
 * X-Forwarded-For address, which the visitor controls. Here a proxy header is used only
 * when the connection itself (REMOTE_ADDR) comes from a proxy: a loopback or private
 * address, or an address in trustedProxies. In a list of addresses the right-most one
 * that is not one of those proxies is taken. Otherwise REMOTE_ADDR is used.
 *
 * Cloudflare is trusted only when "Behind Cloudflare" is set to Yes: then a connection
 * from a Cloudflare edge may supply CF-Connecting-IP, and Cloudflare edges count as
 * proxies in X-Forwarded-For. With No, Cloudflare addresses are like any public address.
 */
class ClientIp extends RemoteAddress
{
    /**
     * Cloudflare edge ranges (https://www.cloudflare.com/ips/).
     */
    private const CLOUDFLARE = "173.245.48.0/20\n103.21.244.0/22\n103.22.200.0/22\n103.31.4.0/22\n"
        . "141.101.64.0/18\n108.162.192.0/18\n190.93.240.0/20\n188.114.96.0/20\n197.234.240.0/22\n"
        . "198.41.128.0/17\n162.158.0.0/15\n104.16.0.0/13\n104.24.0.0/14\n172.64.0.0/13\n131.0.72.0/22\n"
        . "2400:cb00::/32\n2606:4700::/32\n2803:f800::/32\n2405:b500::/32\n2405:8100::/32\n"
        . "2a06:98c0::/29\n2c0f:f248::/32";

    /** Headers Cloudflare sets or appends itself, so a Cloudflare edge is trusted for them. */
    private const CLOUDFLARE_HEADERS = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'];

    private const CF_HEADER = 'HTTP_CF_CONNECTING_IP';

    /**
     * @var Config
     */
    private $config;

    /**
     * @var RequestInterface
     */
    private $httpRequest;

    /**
     * @var bool|null
     */
    private $behindCloudflare;

    /**
     * @var string[]
     */
    private $headerNames;

    /**
     * @var string Packed trustedProxies ('' when none)
     */
    private $proxies;

    /**
     * @var string|null Packed Cloudflare ranges, built on first use
     */
    private $cloudflare;

    /**
     * @var string|null
     */
    private $clientIp;

    /**
     * Same arguments as RemoteAddress (plus the module config), so the store's proxy settings apply here too.
     *
     * @param Config $config
     * @param RequestInterface $httpRequest
     * @param array $alternativeHeaders
     * @param string[]|null $trustedProxies
     */
    public function __construct(
        Config $config,
        RequestInterface $httpRequest,
        array $alternativeHeaders = [],
        ?array $trustedProxies = null
    ) {
        parent::__construct($httpRequest, $alternativeHeaders, $trustedProxies);
        $this->config = $config;
        $this->httpRequest = $httpRequest;
        $this->headerNames = array_values(array_filter($alternativeHeaders, 'is_string'));
        $this->proxies = $trustedProxies ? VetterList::packText(implode("\n", $trustedProxies)) : '';
    }

    /**
     * @inheritDoc
     */
    public function _resetState(): void
    {
        parent::_resetState();
        $this->clientIp = null;
        $this->behindCloudflare = null;
    }

    /**
     * Visitor address ('' when the connection has no valid address).
     *
     * @return string
     */
    public function getClientIp(): string
    {
        if ($this->clientIp === null) {
            $this->clientIp = $this->resolve();
        }
        return $this->clientIp;
    }

    /**
     * Does the connection (REMOTE_ADDR) come from a Cloudflare edge? Used for the settings hint.
     *
     * @return bool
     */
    public function isCloudflareConnection(): bool
    {
        $remote = trim((string) $this->httpRequest->getServer('REMOTE_ADDR'));
        return VetterList::isIp($remote) && $this->isCloudflare($remote);
    }

    /**
     * Is "Behind Cloudflare" set to Yes?
     *
     * @return bool
     */
    private function behindCloudflare(): bool
    {
        if ($this->behindCloudflare === null) {
            $this->behindCloudflare = $this->config->isBehindCloudflare();
        }
        return $this->behindCloudflare;
    }

    /**
     * Work out the visitor address.
     *
     * @return string
     */
    private function resolve(): string
    {
        $remote = trim((string) $this->httpRequest->getServer('REMOTE_ADDR'));
        if (!VetterList::isIp($remote)) {
            return '';
        }
        $cloudflare = $this->behindCloudflare() && $this->isCloudflare($remote);
        if ($cloudflare) {
            // Cloudflare overwrites CF-Connecting-IP with the address that connected to it.
            $value = $this->httpRequest->getServer(self::CF_HEADER, false);
            $value = is_string($value) ? trim($value) : '';
            if (VetterList::isIp($value)) {
                return $value;
            }
        }
        foreach ($this->headerNames as $name) {
            $value = $this->httpRequest->getServer($name, false);
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            // Same order as Magento: the first configured header that is present wins.
            if (!$this->isProxy($remote) && !($cloudflare && $this->cloudflareHeader($name))) {
                return $remote; // the header did not come from our proxy: anyone could have sent it
            }
            $found = '';
            foreach (array_reverse(explode(',', $value)) as $hop) {
                $hop = trim($hop);
                if (!VetterList::isIp($hop)) {
                    break; // garbage in the chain: trust nothing further left
                }
                $found = $hop;
                if (!$this->isProxy($hop) && !($this->behindCloudflare() && $this->isCloudflare($hop))) {
                    break; // right-most address that is not one of our proxies
                }
            }
            return $found !== '' ? $found : $remote;
        }
        return $remote;
    }

    /**
     * Is $ip a proxy we may take headers from (local/private or in trustedProxies)?
     *
     * @param string $ip
     * @return bool
     */
    private function isProxy(string $ip): bool
    {
        return VetterList::isLocal($ip) || ($this->proxies !== '' && VetterList::contains($this->proxies, $ip));
    }

    /**
     * Is $ip a Cloudflare edge server?
     *
     * @param string $ip
     * @return bool
     */
    private function isCloudflare(string $ip): bool
    {
        if ($this->cloudflare === null) {
            $this->cloudflare = VetterList::packText(self::CLOUDFLARE);
        }
        return VetterList::contains($this->cloudflare, $ip);
    }

    /**
     * Does Cloudflare set this header itself (overwrite or append), so a visitor cannot forge it through Cloudflare?
     *
     * @param string $name $_SERVER key, e.g. HTTP_X_FORWARDED_FOR
     * @return bool
     */
    private function cloudflareHeader(string $name): bool
    {
        return in_array(strtoupper($name), self::CLOUDFLARE_HEADERS, true);
    }
}
