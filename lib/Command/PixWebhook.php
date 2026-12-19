<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Command;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinanceSicoob\AppInfo\Application;
use OCA\LibreFinanceSicoob\Webhook\PixWebhookTokens;
use OCP\IURLGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ librefinance-sicoob:pix-webhook <space> <connection> [--revoke] [--output=<file>]
 * Issues (or rotates) the secret webhook URL of a Sicoob connection. The URL
 * is the credential: write it to a 0600 file with --output instead of a log.
 */
final class PixWebhook extends Command {
    public function __construct(private PixWebhookTokens $tokens,
        private BankConnectionService $connections,
        private IURLGenerator $urls) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance-sicoob:pix-webhook')
            ->setDescription('Issue, rotate or revoke the Pix webhook URL of a Sicoob bank connection')
            ->addArgument('space', InputArgument::REQUIRED, 'LibreFinance space id')
            ->addArgument('connection', InputArgument::REQUIRED, 'Bank connection id')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Revoke the current URL')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Write the URL to this new file (mode 0600)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $space = (int)$input->getArgument('space');
        $connection = (int)$input->getArgument('connection');
        if ($input->getOption('revoke')) {
            $output->writeln($this->tokens->revoke($space, $connection) ? 'revoked' : 'not_found');
            return 0;
        }
        $context = $this->connections->requireExecutionContext($space, $connection);
        if ($context->providerId !== 'sicoob') {
            $output->writeln('<error>connection_not_sicoob</error>');
            return 1;
        }
        $file = $input->getOption('output');
        if (is_string($file) && $file !== '' && file_exists($file)) {
            $output->writeln('<error>output_exists</error>');
            return 1;
        }
        $url = $this->urls->linkToRouteAbsolute(Application::APP_ID . '.pixWebhook.receive',
            ['token' => $this->tokens->issue($space, $connection)]);
        if (is_string($file) && $file !== '') {
            $old = umask(0077);
            try {
                if (file_put_contents($file, $url . "\n", LOCK_EX) === false) {
                    $output->writeln('<error>output_write_failed</error>');
                    return 1;
                }
            } finally {
                umask($old);
            }
            $output->writeln('issued');
            return 0;
        }
        $output->writeln($url);
        return 0;
    }
}
