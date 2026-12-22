<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Widget\Button;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * "Refresh now" button.
 */
class RefreshButton extends Field
{
    /**
     * @inheritdoc
     */
    protected function _isInheritCheckboxRequired(AbstractElement $element)
    {
        return false;
    }

    /**
     * @inheritdoc
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function _getElementHtml(AbstractElement $element)
    {
        $url = $this->getUrl('vetter/refresh/index', ['form_key' => $this->getFormKey()]);
        /** @var Button $button */
        $button = $this->getLayout()->createBlock(Button::class);
        $button->setData([
            'id' => 'vetter_refresh_now',
            'label' => __('Refresh now'),
            'onclick' => "setLocation('" . $this->escapeJs($url) . "')",
        ]);
        $note = __('Save your settings first; the list refreshes every hour through Magento cron.');
        return $button->toHtml() . '<p class="note"><span>' . $this->escapeHtml((string) $note) . '</span></p>';
    }
}
