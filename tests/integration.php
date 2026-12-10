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

// ---- Scoped OAuth/mTLS reader with controlled synthetic HTTP/TLS fixtures (no bank network) ----
// Nextcloud's own temp manager: the app directory may be read-only for the CLI user.
$tmp = rtrim(Server::get(\OCP\ITempManager::class)->getTemporaryFolder('lfsicoob'), '/');
$rrm = static function (string $dir) use (&$rrm): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$dir/$f") && !is_link("$dir/$f") ? $rrm("$dir/$f") : @unlink("$dir/$f");
        }
    }
    @rmdir($dir);
};
register_shutdown_function(static fn() => $rrm($tmp));
mkdir($tmp . '/secrets', 0700, true);

$pair = static function (int $days, string $pw): array {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = $key ? openssl_csr_new(['commonName' => 'synthetic.invalid'], $key, ['digest_alg' => 'sha256']) : false;
    $crt = $csr ? openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256']) : false;
    if (!$key || !$crt || !openssl_x509_export($crt, $certPem) || !openssl_pkey_export($key, $keyPem, $pw)) {
        fwrite(STDERR, "FAILED: synthetic TLS fixture generation\n");
        exit(1);
    }
    return ['cert' => $certPem, 'key' => $keyPem, 'pw' => $pw];
};
$write = static function (int $space, int $account, string $number, array $certPair, ?array $keyPair = null, int $mode = 0600) use ($tmp): void {
    $dir = "$tmp/secrets/sicoob/space-$space/account-$account";
    mkdir($dir, 0700, true);
    $keyPair ??= $certPair;
    foreach (['client-id' => 'synthetic-client', 'account-number' => $number, 'client.pem' => $certPair['cert'],
        'client-key.pem' => $keyPair['key'], 'client-key-password' => $keyPair['pw']] as $name => $content) {
        file_put_contents("$dir/$name", $content);
        chmod("$dir/$name", $mode);
    }
};
$good1 = $pair(30, 'synthetic-pass-1');
$good2 = $pair(30, 'synthetic-pass-2');
$write(1, 7, '12345', $good1);
$write(1, 8, '12345', $good1, $good2);            // key does not match certificate
$write(1, 9, '12345', $good1, null, 0644);        // unsafe permissions
$env = [
    'LIBREFINANCE_SICOOB_SECRETS_DIR' => $tmp . '/secrets',
    'LIBREFINANCE_SICOOB_AUTH_URL' => 'https://auth.sicoob.com.br/token',
    'LIBREFINANCE_SICOOB_API_URL' => 'https://api.sicoob.com.br/conta-corrente/v4',
];
$tokenOk = ['status' => 200, 'body' => '{"access_token":"synthetic-token","expires_in":60}'];
$emptyOk = ['status' => 200, 'body' => '{"resultado":{"transacoes":[]}}'];
$json = static fn(array $d): array => ['status' => 200, 'body' => json_encode($d)];
$exchange = static function (array $script, array &$log): Closure {
    return static function (string $m, string $u, array $h, ?array $f, array $tls) use (&$script, &$log): array {
        $log[] = ['m' => $m, 'u' => $u, 'h' => $h, 'f' => $f, 'tls' => $tls];
        return array_shift($script) ?? ['status' => 0, 'body' => null];
    };
};
$readerFor = static fn(BankConnectionContext $c, string $number, array $e, ?Closure $x, ?Closure $clock = null)
    => \OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader::forContext($c, $number, $e, $x, $clock);

// Valid scoped credentials: scoped requests, month split, exact amounts.
$log = [];
$script = [$tokenOk, $json(['resultado' => ['transacoes' => [$row('a1', '2026-01-31', 'C', '1.234,56')]]]),
    $json(['resultado' => ['transacoes' => [$row('a2', '2026-02-01', 'D', '0,05')]]])];
// The exchange is built outside the arrow function: arrow functions capture by value,
// which would record requests into a private copy of $log instead of the one asserted below.
$liveExchange = $exchange($script, $log);
$live = new SicoobProvider(static fn(BankConnectionContext $c) => $readerFor($c, '123-45', $env, $liveExchange));
$entries = $live->fetch($ctx, $from, $through);
$check(count($entries) === 2 && $entries[0]->amountMinor === 123456 && $entries[1]->amountMinor === -5,
    'oauth reader: exact amounts through scoped transport');
$check(count($log) === 3 && $log[0]['m'] === 'POST' && $log[0]['f']['scope'] === 'cco_consulta'
    && $log[0]['f']['grant_type'] === 'client_credentials', 'oauth reader: read-only scope cco_consulta, token cached');
$check($log[1]['m'] === 'GET' && str_contains($log[1]['u'], '/extrato/1/2026?diaInicial=30&diaFinal=31&numeroContaCorrente=12345')
    && str_contains($log[2]['u'], '/extrato/2/2026?diaInicial=1&diaFinal=2'), 'oauth reader: bounded dates and scoped account');
$check(str_starts_with($log[1]['tls']['TLS_CERT_PATH'], $tmp . '/secrets/sicoob/space-1/account-7/')
    && !str_contains(json_encode($log[1]['tls']), 'synthetic-pass'), 'oauth reader: only the scoped mTLS file paths reach the transport');

// Wrong account, absent/untrusted configuration, other scope, unsafe or mismatched material.
$check($throws(static fn() => $readerFor($ctx, '99999', $env, null), 'bank_account_number_not_verified'), 'wrong account number denied');
$check($throws(static fn() => $readerFor($ctx, '12345', [], null), 'bank_credentials_not_configured'), 'absent configuration fails closed');
$check($throws(static fn() => $readerFor($ctx, '12345', ['LIBREFINANCE_SICOOB_API_URL' => 'https://evil.example/v4'] + $env, null),
    'bank_credentials_not_configured'), 'untrusted endpoint fails closed');
$check($throws(static fn() => $readerFor(new BankConnectionContext(1, 55, 'sicoob', 'BRL', 'sicoob/space-1/account-55'), '12345', $env, null),
    'bank_secret_file_unavailable'), 'unprovisioned account has no credentials');
$check($throws(static fn() => $readerFor(new BankConnectionContext(1, 9, 'sicoob', 'BRL', 'sicoob/space-1/account-9'), '12345', $env, null),
    'bank_secret_permissions_unsafe'), 'unsafe secret permissions rejected');
$check($throws(static fn() => $readerFor(new BankConnectionContext(1, 8, 'sicoob', 'BRL', 'sicoob/space-1/account-8'), '12345', $env, null),
    'bank_mtls_key_mismatch'), 'mismatched key and certificate rejected');
$check($throws(static fn() => $readerFor(new BankConnectionContext(1, 7, 'sicoob', 'USD', 'sicoob/space-1/account-7'), '12345', $env, null),
    'bank_credential_scope_mismatch'), 'non-BRL context rejected');

// Expired certificate (at construction and while a reader is held), token expiry/renewal.
$future = static fn(int $days): Closure => static fn(): int => time() + 86400 * $days;
$check($throws(static fn() => $readerFor($ctx, '12345', $env, null, $future(400)), 'bank_mtls_certificate_expired'),
    'expired certificate rejected');
$off = 0;
$clock = static function () use (&$off): int {
    return time() + $off;
};
$log = [];
$script = [$tokenOk, $emptyOk, $tokenOk, $emptyOk, $emptyOk];
$held = $readerFor($ctx, '12345', $env, $exchange($script, $log), $clock);
$held->read(2026, 1, 1, 2);
$off = 100;
$held->read(2026, 1, 1, 2);
$check(count($log) === 4 && $log[2]['m'] === 'POST', 'expired access token is renewed, not reused');
$off = 86400 * 40;
$check($throws(static fn() => $held->read(2026, 1, 1, 2), 'bank_mtls_certificate_expired') && count($log) === 4,
    'certificate expiring while held blocks further requests');

// Identity files changing between the two verifications must not leave a stale client id in the reader.
$write(1, 11, '12345', $good1);
$ctx11 = new BankConnectionContext(1, 11, 'sicoob', 'BRL', 'sicoob/space-1/account-11');
$calls = 0;
$swapClientId = static function () use (&$calls, $tmp): int {
    if (++$calls === 2) {   // second call happens after the first verification and fingerprint
        $f = $tmp . '/secrets/sicoob/space-1/account-11/client-id';
        file_put_contents($f, 'other-client');
        chmod($f, 0600);
    }
    return time();
};
$check($throws(static fn() => $readerFor($ctx11, '12345', $env, null, $swapClientId), 'bank_credential_generation_changed')
    && $calls === 2, 'client id changed between verifications is rejected, not pinned with the stale value');
$write(1, 12, '12345', $good1);
$stable = $readerFor(new BankConnectionContext(1, 12, 'sicoob', 'BRL', 'sicoob/space-1/account-12'), '12345', $env, null);
$check($stable->boundContext()->bankAccountId === 12, 'unchanged credentials still construct a reader');

// One credential generation per reader: replaced or renewed files never mix with the old token/identity/expiry.
$good3 = $pair(60, 'synthetic-pass-3');
$write(1, 10, '12345', $good1);
$ctx10 = new BankConnectionContext(1, 10, 'sicoob', 'BRL', 'sicoob/space-1/account-10');
$dir10 = $tmp . '/secrets/sicoob/space-1/account-10';
$put = static function (array $p) use ($dir10): void {
    foreach (['client.pem' => $p['cert'], 'client-key.pem' => $p['key'], 'client-key-password' => $p['pw']] as $n => $c) {
        file_put_contents("$dir10/$n", $c);
        chmod("$dir10/$n", 0600);
    }
};
$log = [];
$gen = $readerFor($ctx10, '12345', $env, $exchange([$tokenOk, $emptyOk, $tokenOk, $emptyOk], $log));
$gen->read(2026, 1, 1, 2);
$check(count($log) === 2, 'generation A reader works before any replacement');
$put($good3);
$check($throws(static fn() => $gen->read(2026, 1, 1, 2), 'bank_credential_generation_changed') && count($log) === 2,
    'replaced credential files fail closed without sending the new material with the old token');
$put($good1);
$check($throws(static fn() => $gen->read(2026, 1, 1, 2), 'bank_credential_generation_changed') && count($log) === 2,
    'a revoked reader stays revoked even if the original files return');
$put($good3);
$log2 = [];
$renewed = $readerFor($ctx10, '12345', $env, $exchange([$tokenOk, $emptyOk], $log2), $future(40));
$renewed->read(2026, 1, 1, 2);
$check(count($log2) === 2, 'a fresh, fully verified reader accepts the renewed generation and its later expiry');

// Errors, partial statements and invalid TLS never fabricate success or completeness.
$log = [];
$script = [$tokenOk, ['status' => 429, 'body' => 'SECRET-BODY', 'retry_after' => '30']];
$limited = $readerFor($ctx, '12345', $env, $exchange($script, $log));
try {
    $limited->read(2026, 1, 1, 2);
    $check(false, 'rate limit must fail');
} catch (\OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure $e) {
    $check($e->getMessage() === 'bank_api_rate_limited' && $e->retryDelaySeconds() === 30
        && !str_contains($e->getMessage(), 'SECRET') && count($log) === 2, 'rate limit: safe code, bounded Retry-After, no retry');
}
$script = [$tokenOk, ['status' => 503, 'body' => 'x']];
$check($throws(static fn() => (new SicoobProvider(static fn($c) => $readerFor($c, '12345', $env, $exchange($script, $log))))
    ->fetch($ctx, $from, $from), 'sicoob_transport_unavailable'), 'transient failure surfaces as unavailable, not as empty');
$script = [$tokenOk, $json(['resultado' => ['transacoes' => [
    $row('p1', '2026-01-30', 'C', '1,00'), ['transactionId' => 'p2', 'data' => '2026-01-30', 'valor' => '1,00', 'descricao' => 'No direction'],
]]])];
$check($throws(static fn() => (new SicoobProvider(static fn($c) => $readerFor($c, '12345', $env, $exchange($script, $log))))
    ->fetch($ctx, $from, $from), 'bank_statement_requires_review'), 'partial statement rejected as a whole');
$script = [];
$check($throws(static fn() => $readerFor($ctx, '12345', $env, $exchange($script, $log))->read(2026, 1, 1, 2), 'bank_api_network_failed'),
    'TLS/network failure (status 0) fails closed');
$transport = new \OCA\LibreFinanceSicoob\Provider\SicoobTransport();
$check($transport('GET', 'https://api.sicoob.com.br/x', [], null, [
    'TLS_CERT_PATH' => $tmp . '/missing.pem', 'TLS_KEY_PATH' => $tmp . '/missing-key.pem', 'TLS_KEY_PASSWORD_FILE' => $tmp . '/missing-pw',
])['status'] === 0, 'real transport refuses to send without verified mTLS files (no request made)');

echo "ALL CHECKS PASSED: $passed\n";
