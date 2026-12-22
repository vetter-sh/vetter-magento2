<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Observer;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Vetter\Blocklist\Model\Updater;

/**
 * After the settings are saved with Vetter enabled, download the list right away.
 */
class ConfigSaved implements ObserverInterface
{
    /**
     * @var Updater
     */
    private $updater;

    /**
     * @var ReinitableConfigInterface
     */
    private $appConfig;

    /**
     * @var ManagerInterface
     */
    private $messageManager;

    /**
     * @param Updater $updater
     * @param ReinitableConfigInterface $appConfig
     * @param ManagerInterface $messageManager
     */
    public function __construct(
        Updater $updater,
        ReinitableConfigInterface $appConfig,
        ManagerInterface $messageManager
    ) {
        $this->updater = $updater;
        $this->appConfig = $appConfig;
        $this->messageManager = $messageManager;
    }

    /**
     * @inheritdoc
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function execute(Observer $observer)
    {
        $this->appConfig->reinit();
        $result = $this->updater->refresh();
        if ($result['status'] === 'disabled') {
            return;
        }
        if ($result['ok']) {
            $this->messageManager->addSuccessMessage(__('Vetter: %1', $result['message']));
        } else {
            $this->messageManager->addErrorMessage(__('Vetter: %1', $result['message']));
        }
    }
}
