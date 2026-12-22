<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Controller\Adminhtml\Refresh;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Vetter\Blocklist\Model\Updater;

/**
 * "Refresh now": download the list and return to the settings page.
 *
 * GET with the admin secret key and the form key in the URL: both are checked, so the
 * request cannot be forged even when "Add Secret Key to URLs" is switched off. Needs the
 * Vetter_Blocklist::config permission.
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Vetter_Blocklist::config';

    /**
     * @var Updater
     */
    private $updater;

    /**
     * @param Context $context
     * @param Updater $updater
     */
    public function __construct(Context $context, Updater $updater)
    {
        parent::__construct($context);
        $this->updater = $updater;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create()
            ->setPath('adminhtml/system_config/edit', ['section' => 'vetter']);
        if (!$this->_formKeyValidator->validate($this->getRequest())) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Please refresh the page.'));
            return $redirect;
        }
        $result = $this->updater->refresh();
        if ($result['ok']) {
            $this->messageManager->addSuccessMessage(__('Vetter: %1', $result['message']));
        } elseif ($result['status'] === 'disabled') {
            $this->messageManager->addNoticeMessage(__('Vetter is disabled. Enable it and save first.'));
        } else {
            $this->messageManager->addErrorMessage(__('Vetter: %1', $result['message']));
        }
        return $redirect;
    }
}
