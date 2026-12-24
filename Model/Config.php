<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Reads the module settings (Stores > Configuration > Security > Vetter, default scope only).
 */
class Config
{
    public const VERSION = '1.0.2';
    public const USER_AGENT = 'Vetter-Magento/' . self::VERSION . ' (+https://vetter.sh)';

    public const XML_ENABLED = 'vetter/general/enabled';
    public const XML_LIST = 'vetter/general/list';
    public const XML_CUSTOM_URL = 'vetter/general/custom_url';
    public const XML_SCOPE = 'vetter/general/scope';
    public const XML_ALLOW_LIST = 'vetter/general/allow_list';
    public const XML_BEHIND_CLOUDFLARE = 'vetter/general/behind_cloudflare';

    public const SCOPE_FORMS = 'forms';
    public const SCOPE_SITE = 'site';

    public const LIST_CUSTOM = 'custom';

    /** List keys and URLs, in the order shown in settings. */
    public const LISTS = [
        'all-7d' => 'https://vetter.sh/lists/vetter-all-7d.txt',
        'all-30d' => 'https://vetter.sh/lists/vetter-all-30d.txt',
        'magento-7d' => 'https://vetter.sh/lists/vetter-magento-7d.txt',
        'web-7d' => 'https://vetter.sh/lists/vetter-web-7d.txt',
    ];

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Is blocking (and downloading) switched on?
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_ENABLED);
    }

    /**
     * URL of the selected list, or '' when the custom URL is missing or not https.
     *
     * @return string
     */
    public function getListUrl(): string
    {
        $key = (string) $this->scopeConfig->getValue(self::XML_LIST);
        if ($key === self::LIST_CUSTOM) {
            $url = trim((string) $this->scopeConfig->getValue(self::XML_CUSTOM_URL));
            return $this->isHttpsUrl($url) ? $url : '';
        }
        return self::LISTS[$key] ?? self::LISTS['all-7d'];
    }

    /**
     * Is the whole site protected (not only logins and forms)?
     *
     * @return bool
     */
    public function isWholeSite(): bool
    {
        return $this->scopeConfig->getValue(self::XML_SCOPE) === self::SCOPE_SITE;
    }

    /**
     * Raw allow list text.
     *
     * @return string
     */
    public function getAllowList(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_ALLOW_LIST);
    }

    /**
     * Does the store sit behind Cloudflare (trust Cloudflare edges as proxies)?
     *
     * @return bool
     */
    public function isBehindCloudflare(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_BEHIND_CLOUDFLARE);
    }

    /**
     * True for a well-formed https:// URL with a host.
     *
     * @param string $url
     * @return bool
     */
    public function isHttpsUrl(string $url): bool
    {
        if (stripos($url, 'https://') !== 0 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '';
    }
}
