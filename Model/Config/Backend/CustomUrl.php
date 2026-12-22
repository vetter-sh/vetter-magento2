<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Vetter\Blocklist\Model\Config;

/**
 * The custom list URL must be https.
 */
class CustomUrl extends Value
{
    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $url = trim((string) $this->getValue());
        $this->setValue($url);
        $list = $this->getFieldsetDataValue('list');
        if ($url !== '' && !$this->isHttpsUrl($url)) {
            throw new LocalizedException(__('Custom list URL must be a valid https:// address.'));
        }
        if ($url === '' && $list === Config::LIST_CUSTOM) {
            throw new LocalizedException(__('Enter a custom list URL, or choose one of the Vetter lists.'));
        }
        return parent::beforeSave();
    }

    /**
     * True for a well-formed https:// URL with a host.
     *
     * @param string $url
     * @return bool
     */
    private function isHttpsUrl(string $url): bool
    {
        if (stripos($url, 'https://') !== 0 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '';
    }
}
