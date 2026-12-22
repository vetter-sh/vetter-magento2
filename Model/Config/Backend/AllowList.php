<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Vetter\Blocklist\Model\VetterList;

/**
 * Rejects an allow list that holds anything but addresses, ranges and comments.
 */
class AllowList extends Value
{
    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $bad = VetterList::invalidLines((string) $this->getValue());
        if ($bad) {
            throw new LocalizedException(
                __('Allow list: these lines are not valid IP addresses or CIDR ranges: %1', implode(', ', $bad))
            );
        }
        return parent::beforeSave();
    }
}
