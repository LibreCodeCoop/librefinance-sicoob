<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Installed-Nextcloud checks. Run from custom_apps/librefinance_sicoob/tests:
 *   php integration.php            (phase "enabled": app enabled by coordinator)
 *   php integration.php disabled   (phase "disabled": app disabled by coordinator)
 * This script never changes app enablement and never uses a real transport.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../lib/base.php';

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobStatementReader;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Server;

$phase = $argv[1] ?? 'enabled';
$passed = 0;
$check = static function (bool $ok, string $name) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAILED: $name\n");
        exit(1);
    }
    $passed++;
};
$throws = static function (callable $fn, string $message) : bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() === $message;
    }
    return false;
};

$apps = Server::get(IAppManager::class);
$event = new RegisterBankProvidersEvent();
Server::get(IEventDispatcher::class)->dispatchTyped($event);
$providers = $event->providers();

if ($phase === 'disabled') {
    $check(!$apps->isEnabledForUser('librefinance_sicoob'), 'app is disabled');
    $check(!isset($providers['sicoob']), 'disabled app does not register provider');
    echo "ALL CHECKS PASSED: $passed\n";
    exit(0);
}

$check($phase === 'enabled', 'known phase');
$check($apps->isEnabledForUser('librefinance_sicoob'), 'app is enabled');
$check(isset($providers['sicoob']), 'provider registered through native event');
$provider = $providers['sicoob'];
$check($provider instanceof SicoobProvider, 'provider class');
$check($provider->appId() === 'librefinance_sicoob' && $provider->id() === 'sicoob', 'provider identity');

$ctx = new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7');
$from = new DateTimeImmutable('2026-01-30');
$through = new DateTimeImmutable('2026-02-02');
$check($throws(static fn() => $provider->fetch($ctx, $from, $through), 'sicoob_reader_unavailable'),
    'registered provider fails closed without scoped reader');

$reader = static fn(BankConnectionContext $bound, array $responses) => new class($bound, $responses) implements SicoobStatementReader {
    public int $calls = 0;
    public function __construct(private BankConnectionContext $bound, private array $responses) {
    }
    public function boundContext(): BankConnectionContext {
        return $this->bound;
    }
    public function read(int $year, int $month, int $startDay, int $endDay): array {
        return $this->responses[$this->calls++] ?? throw new RuntimeException('no_response');
    }
};
$row = static fn(string $id, string $date, string $type, string $value) => [
    'transactionId' => $id, 'data' => $date, 'tipo' => $type, 'valor' => $value, 'descricao' => 'Synthetic',
];
$good = [
    ['resultado' => ['transacoes' => [$row('a1', '2026-01-31', 'C', '1.234,56')]]],
    ['resultado' => ['transacoes' => [$row('a2', '2026-02-01', 'D', '0,05')]]],
];
$synthetic = new SicoobProvider(static fn(BankConnectionContext $c) => $reader($c, $good));
$entries = $synthetic->fetch($ctx, $from, $through);
$check(count($entries) === 2 && $entries[0]->amountMinor === 123456 && $entries[1]->amountMinor === -5
    && $entries[0]->date === '2026-01-31', 'month boundary, exact minor units and direction');

$other = new BankConnectionContext(2, 7, 'sicoob', 'BRL', 'sicoob/space-2/account-7');
$wrong = new SicoobProvider(static fn(BankConnectionContext $c) => $reader($other, $good));
$check($throws(static fn() => $wrong->fetch($ctx, $from, $through), 'bank_binding_scope_mismatch'),
    'cross-space reader denied');

$outside = [['resultado' => ['transacoes' => [$row('b1', '2026-02-01', 'C', '1,00')]]], $good[1]];
$bad = new SicoobProvider(static fn(BankConnectionContext $c) => $reader($c, $outside));
$check($throws(static fn() => $bad->fetch($ctx, $from, $through), 'bank_statement_outside_requested_window'),
    'out-of-window evidence rejected');

$malformed = new SicoobProvider(static fn(BankConnectionContext $c) => $reader($c, [['resultado' => []]]));
$check($throws(static fn() => $malformed->fetch($ctx, $from, $from), 'missing_transaction_list'),
    'malformed response rejected');

$down = new SicoobProvider(static fn(BankConnectionContext $c) => $reader($c, []));
$check($throws(static fn() => $down->fetch($ctx, $from, $through), 'sicoob_transport_unavailable'),
    'unavailable transport fails closed');

echo "ALL CHECKS PASSED: $passed\n";
