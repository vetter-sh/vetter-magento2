<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;
use Vetter\Blocklist\Model\Storage;

/**
 * Runs on "bin/magento module:uninstall --remove-data Vetter_Blocklist": removes settings,
 * pending cron jobs and the stored list in var/vetter/.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @var Storage
     */
    private $storage;

    /**
     * @param Storage $storage
     */
    public function __construct(Storage $storage)
    {
        $this->storage = $storage;
    }

    /**
     * @inheritdoc
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $connection = $setup->getConnection();
        $connection->delete($setup->getTable('core_config_data'), ['path LIKE ?' => 'vetter/%']);
        $connection->delete($setup->getTable('cron_schedule'), ['job_code = ?' => 'vetter_blocklist_refresh']);
        $this->storage->deleteAll();
    }
}
