<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Cron;

use Vetter\Blocklist\Model\Updater;

/**
 * Hourly list refresh (Magento cron, group "default").
 */
class Refresh
{
    /**
     * @var Updater
     */
    private $updater;

    /**
     * @param Updater $updater
     */
    public function __construct(Updater $updater)
    {
        $this->updater = $updater;
    }

    /**
     * Refresh the list; does nothing while Vetter is disabled.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->updater->refresh();
    }
}
