<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Options for the List setting.
 */
class ListOptions implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'all-7d', 'label' => __('All attacks, last 7 days (recommended)')],
            ['value' => 'all-30d', 'label' => __('All attacks, last 30 days')],
            ['value' => 'magento-7d', 'label' => __('Magento attacks only, last 7 days')],
            ['value' => 'web-7d', 'label' => __('Website attacks only, last 7 days')],
            ['value' => 'custom', 'label' => __('Custom URL (Vetter Pro or your own)')],
        ];
    }
}
