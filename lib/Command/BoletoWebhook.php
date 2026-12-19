<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Command;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinanceSicoob\AppInfo\Application;
use OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader;
use OCA\LibreFinanceSicoob\Webhook\PixWebhookTokens;
use OCP\IURLGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Operator command for the boleto payment webhook of a Sicoob connection: issue,
 * rotate or revoke its secret URL, register it at the bank (Cobrança Bancária
 * v3, movement 7 = payment) and show what the bank has registered.
 */
final class BoletoWebhook extends Command {
    public function __construct(private PixWebhookTokens $tokens,
        private BankConnectionService $connections,
        private IURLGenerator $urls) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance-sicoob:boleto-webhook')
            ->setDescription('Issue, register or revoke the boleto payment webhook URL of a Sicoob bank connection')
            ->addArgument('space', InputArgument::REQUIRED, 'LibreFinance space id')
            ->addArgument('connection', InputArgument::REQUIRED, 'Bank connection id')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Revoke the current URL')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show how many boleto webhooks the bank has registered')
            ->addOption('register', null, InputOption::VALUE_REQUIRED, 'Issue a new URL and register it at the bank, with this contact e-mail')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Write the issued URL to this new file (mode 0600)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $space = (int)$input->getArgument('space');
        $connection = (int)$input->getArgument('connection');
        $tokens = $this->tokens->forBoleto();
        if ($input->getOption('revoke')) {
            $output->writeln($tokens->revoke($space, $connection) ? 'revoked' : 'not_found');
            return 0;
        }
        $context = $this->connections->requireExecutionContext($space, $connection);
        if ($context->providerId !== 'sicoob') {
            $output->writeln('<error>connection_not_sicoob</error>');
            return 1;
        }
        if ($input->getOption('status')) {
            $listed = SicoobOAuthStatementReader::forAuthorizedContext($context)->boletoWebhooks();
            $items = $listed['resultado'] ?? [];
            $output->writeln('registered=' . (is_array($items) ? count($items) : 0));
            return 0;
        }
        $email = $input->getOption('register');
        $file = $input->getOption('output');
        if (is_string($file) && $file !== '' && file_exists($file)) {
            $output->writeln('<error>output_exists</error>');
            return 1;
        }
        $url = $this->urls->linkToRouteAbsolute(Application::APP_ID . '.boletoWebhook.receive',
            ['token' => $tokens->issue($space, $connection)]);
        if (is_string($email) && $email !== '') {
            try {
                SicoobOAuthStatementReader::forAuthorizedContext($context)->registerBoletoWebhook($url, $email);
            } catch (\Throwable $e) {
                $tokens->revoke($space, $connection);
                $code = preg_match('/\A[a-z][a-z0-9_]{1,80}\z/D', $e->getMessage()) === 1 ? $e->getMessage() : 'register_failed';
                $output->writeln('<error>' . $code . (property_exists($e, 'status') ? ' http=' . (int)$e->status : '') . '</error>');
                return 1;
            }
            $output->writeln('registered');
        }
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
        if (!is_string($email) || $email === '') {
            $output->writeln($url);
        }
        return 0;
    }
}
