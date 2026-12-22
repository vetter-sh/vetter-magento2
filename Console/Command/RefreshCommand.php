<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Vetter\Blocklist\Model\Updater;

/**
 * bin/magento vetter:refresh
 */
class RefreshCommand extends Command
{
    /**
     * @var Updater
     */
    private $updater;

    /**
     * @param Updater $updater Proxy (see etc/di.xml)
     */
    public function __construct(Updater $updater)
    {
        $this->updater = $updater;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure()
    {
        $this->setName('vetter:refresh');
        $this->setDescription('Download the Vetter list now (only when Vetter is enabled).');
        parent::configure();
    }

    /**
     * @inheritdoc
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $result = $this->updater->refresh();
        $tag = $result['ok'] ? 'info' : 'error';
        $output->writeln('<' . $tag . '>' . $result['message'] . '</' . $tag . '>');
        return $result['ok'] ? Command::SUCCESS : Command::FAILURE;
    }
}
