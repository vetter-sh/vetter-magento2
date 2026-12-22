<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Options for the Protect setting.
 */
class Scope implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'forms', 'label' => __('Logins and forms (recommended)')],
            ['value' => 'site', 'label' => __('Whole site')],
        ];
    }
}
