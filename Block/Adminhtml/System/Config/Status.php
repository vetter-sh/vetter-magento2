<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Vetter\Blocklist\Model\ClientIp;
use Vetter\Blocklist\Model\Config;
use Vetter\Blocklist\Model\Guard;
use Vetter\Blocklist\Model\Storage;
use Vetter\Blocklist\Model\VetterList;

/**
 * Read-only status of the stored list.
 */
class Status extends Field
{
    /**
     * @var Config
     */
    private $config;

    /**
     * @var Storage
     */
    private $storage;

    /**
     * @var Guard
     */
    private $guard;

    /**
     * @var ClientIp
     */
    private $clientIp;

    /**
     * @param Context $context
     * @param Config $config
     * @param Storage $storage
     * @param Guard $guard
     * @param ClientIp $clientIp
     * @param array $data
     */
    public function __construct(
        Context $context,
        Config $config,
        Storage $storage,
        Guard $guard,
        ClientIp $clientIp,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->config = $config;
        $this->storage = $storage;
        $this->guard = $guard;
        $this->clientIp = $clientIp;
    }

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
        $meta = $this->storage->getMeta();
        $counter = $this->storage->getCounter();
        $ip = $this->clientIp->getClientIp();
        $lastGood = $this->storage->getLastGoodCheck();
        $rows = [];

        $rows[] = [__('State'), $this->config->isEnabled() ? __('Enabled') : __('Disabled (nothing is downloaded)')];
        $entries = $this->storage->getPacked() !== '' ? (int) ($meta['entries'] ?? 0) : 0;
        $rows[] = [__('Entries loaded'), (string) $entries];
        $rows[] = [__('List generated'), (string) ($meta['generated'] ?? '') ?: '-'];
        $rows[] = [__('Last successful refresh'), $lastGood ? $this->formatUtc($lastGood) : __('Never')];
        if (!empty($meta['last_error'])) {
            $rows[] = [
                __('Last error'),
                (string) $meta['last_error'] . ' (' . $this->formatUtc((int) ($meta['error_at'] ?? 0)) . ')',
            ];
        }
        $rows[] = [
            __('Requests refused'),
            $counter['count'] . ($counter['since'] ? ' ' . __('since %1', $this->formatUtc($counter['since'])) : ''),
        ];

        if (!VetterList::isIp($ip)) {
            $ipState = __('could not be determined');
        } elseif (VetterList::isLocal($ip)) {
            $ipState = __('local address, never refused');
        } elseif (!$this->guard->isInList($ip)) {
            $ipState = __('not listed');
        } elseif ($this->guard->isAllowed($ip)) {
            $ipState = __('listed, but on your allow list');
        } else {
            $ipState = __('LISTED');
        }
        $rows[] = [__('Your IP address'), $ip . ' (' . $ipState . ')'];

        $html = '<table class="vetter-status" style="width:100%">';
        foreach ($rows as $row) {
            $html .= '<tr><th style="text-align:left;padding:2px 12px 2px 0;white-space:nowrap">'
                . $this->escapeHtml((string) $row[0]) . '</th><td style="padding:2px 0">'
                . $this->escapeHtml((string) $row[1]) . '</td></tr>';
        }
        $html .= '</table>';

        $warnings = [];
        if ($this->config->isEnabled() && $lastGood && time() - $lastGood > Guard::MAX_AGE) {
            $warnings[] = __('The list has not been refreshed for more than 7 days, so nothing is being blocked. '
                . 'Check that Magento cron runs and that this server can reach vetter.sh.');
        }
        if (!VetterList::isLocal($ip) && $this->guard->isInList($ip) && !$this->guard->isAllowed($ip)) {
            $warnings[] = __('Your own IP address is on the list. Add it to the allow list, or you will be '
                . 'refused at the login screen and when saving anything, including these settings.');
        }
        if (!$this->config->isBehindCloudflare() && $this->clientIp->isCloudflareConnection()) {
            $warnings[] = __('Your connection comes from a Cloudflare address. If your store uses Cloudflare, '
                . 'set Behind Cloudflare to Yes, so visitors are checked by their own address.');
        }
        foreach ($warnings as $warning) {
            $html .= '<div class="message message-warning" style="margin-top:10px">'
                . $this->escapeHtml((string) $warning) . '</div>';
        }
        return $html;
    }

    /**
     * Format a Unix time in UTC.
     *
     * @param int $time
     * @return string
     */
    private function formatUtc(int $time): string
    {
        return $time ? gmdate('Y-m-d H:i:s', $time) . ' UTC' : '-';
    }
}
