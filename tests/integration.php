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
// Each optional core capability wraps the previous one, in this order, and exactly one provider
// object is registered: the wrapper that ends the longest prefix of the chain the core offers.
$chain = ['PixProviderInterface' => 'SicoobPixProvider', 'BalanceProviderInterface' => 'SicoobBalanceProvider',
    'ChargeProviderInterface' => 'SicoobChargeProvider', 'OutboundPaymentProviderInterface' => 'SicoobPixPaymentProvider'];
$expected = SicoobProvider::class;
foreach ($chain as $capability => $class) {
    if (!interface_exists('OCA\\LibreFinance\\Domain\\Banking\\Providers\\' . $capability)) {
        break;
    }
    $check(is_a($provider, 'OCA\\LibreFinance\\Domain\\Banking\\Providers\\' . $capability), 'provider implements ' . $capability);
    $expected = 'OCA\\LibreFinanceSicoob\\Provider\\' . $class;
}
$check(get_class($provider) === $expected, 'provider class');
if ($provider instanceof \OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface) {
    // A legacy context without an authorized account reference can never pay.
    $check($provider->outboundCapabilities(new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7')) === [],
        'no payment capabilities without an authorized account reference');
}
$check($provider->appId() === 'librefinance_sicoob' && $provider->id() === 'sicoob', 'provider identity');

$ctx = new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7');
$from = new DateTimeImmutable('2026-01-30');
$through = new DateTimeImmutable('2026-02-02');
// Superseded by the verified core contract: the registered provider now has a native reader
// resolver; a legacy context without an authorized providerAccountRef fails closed.
$check($throws(static fn() => $provider->fetch($ctx, $from, $through), 'sync_binding_mismatch'),
    'registered provider fails closed for a null provider account reference');
$check($throws(static fn() => (new SicoobProvider(static fn() => null))->fetch($ctx, $from, $through), 'sicoob_reader_unavailable'),
    'provider without a reader fails closed (original behavior kept)');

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

// ---- Registered (real event dispatch) provider under the core half-open contract, synthetic transport ----
$OAuth = \OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader::class;
$ctxRef = static fn(int $space, int $acct, ?string $ref, string $cur = 'BRL') => new BankConnectionContext(
    $space, $acct, 'sicoob', $cur, "sicoob/space-$space/account-$acct", $ref);
$utc = static fn(string $d) => new DateTimeImmutable($d . ' 00:00:00', new DateTimeZone('UTC'));
$winFrom = $utc('2026-01-30');
$winThrough = $utc('2026-02-02');           // exclusive: last requested day is 2026-02-01

$previous = [];
foreach ($env as $k => $_) {
    $previous[$k] = getenv($k);
}
$restoreEnv = static function () use ($previous): void {
    foreach ($previous as $k => $v) {
        putenv($v === false ? $k : "$k=$v");
    }
};
register_shutdown_function($restoreEnv);

// The test exchange seam is refused unless this CLI process explicitly opted in.
putenv('LIBREFINANCE_SICOOB_ALLOW_TEST_EXCHANGE');
$check($throws(static fn() => $OAuth::overrideExchangeForTests(static fn(): array => ['status' => 0, 'body' => null]), 'test_exchange_not_allowed'),
    'test exchange seam is refused without the explicit CLI opt-in');
putenv('LIBREFINANCE_SICOOB_ALLOW_TEST_EXCHANGE=1');
register_shutdown_function(static fn() => putenv('LIBREFINANCE_SICOOB_ALLOW_TEST_EXCHANGE'));

// Absent configuration, then a null reference: nothing is read and nothing is sent.
$sent = [];
$OAuth::overrideExchangeForTests(static function (...$args) use (&$sent): array {
    $sent[] = $args;
    return ['status' => 0, 'body' => null];
});
foreach ($env as $k => $_) {
    putenv($k);
}
$check($throws(static fn() => $provider->fetch($ctxRef(1, 7, '12345'), $winFrom, $winThrough), 'sync_reader_unavailable')
    && $sent === [], 'registered provider: absent deployment configuration is sync_reader_unavailable, nothing sent');
foreach ($env as $k => $v) {
    putenv("$k=$v");
}
$check($throws(static fn() => $provider->fetch($ctxRef(1, 7, null), $winFrom, $winThrough), 'sync_binding_mismatch')
    && $sent === [], 'registered provider: null account reference denied before any request');
$check($throws(static fn() => $provider->fetch($ctxRef(1, 7, '99999'), $winFrom, $winThrough), 'sync_binding_mismatch')
    && $sent === [], 'registered provider: foreign account reference denied before any request');
$check($throws(static fn() => $provider->fetch($ctxRef(1, 55, '12345'), $winFrom, $winThrough), 'sync_reader_unavailable')
    && $sent === [], 'registered provider: unprovisioned account has no credentials');
$check($throws(static fn() => $provider->fetch($ctxRef(1, 7, '12345', 'USD'), $winFrom, $winThrough), 'sync_binding_mismatch')
    && $sent === [], 'registered provider: non-BRL context denied');
$check($throws(static fn() => $provider->fetch($ctxRef(1, 7, '12345'), $winFrom, $winFrom), 'sync_window_incomplete')
    && $throws(static fn() => $provider->fetch($ctxRef(1, 7, '12345'), $winThrough, $winFrom), 'sync_window_incomplete')
    && $sent === [], 'registered provider: empty and inverted windows denied');

// Positive: half-open window, only days before `through` are requested; mixed month boundary.
$sent = [];
$script = [$tokenOk, $json(['resultado' => ['transacoes' => [$row('s1', '2026-01-31', 'C', '1.234,56')]]]),
    $json(['resultado' => ['transacoes' => [$row('s2', '2026-02-01', 'D', '0,05')]]])];
$OAuth::overrideExchangeForTests(static function (string $m, string $u, array $h, ?array $f, array $tls) use (&$sent, &$script): array {
    $sent[] = ['m' => $m, 'u' => $u, 'f' => $f];
    return array_shift($script) ?? ['status' => 0, 'body' => null];
});
$entries = $provider->fetch($ctxRef(1, 7, '12345'), $winFrom, $winThrough);
$check(count($entries) === 2 && $entries[0]->amountMinor === 123456 && $entries[1]->amountMinor === -5
    && $entries[0]->externalId === 's1' && $entries[1]->date === '2026-02-01', 'registered provider: exact synthetic entries for the half-open window');
$check(count($sent) === 3 && $sent[0]['f']['scope'] === 'cco_consulta'
    && str_contains($sent[1]['u'], '/extrato/1/2026?diaInicial=30&diaFinal=31&numeroContaCorrente=12345')
    && str_contains($sent[2]['u'], '/extrato/2/2026?diaInicial=1&diaFinal=1&numeroContaCorrente=12345')
    && !str_contains($sent[2]['u'], 'diaFinal=2'), 'registered provider: through day excluded; read-only token and GET only');
$check(array_unique(array_map(static fn(array $r): string => $r['m'], array_slice($sent, 1))) === ['GET'],
    'registered provider: no outgoing operation other than statement GET');

// Failure mapping through the registered provider (no chaining, no provider text).
foreach ([[429, 'sync_rate_limited'], [403, 'sync_access_rejected'], [401, 'sync_access_rejected'], [503, 'sync_provider_unavailable']] as [$status, $code]) {
    $script = $status === 401 ? [$tokenOk, ['status' => 401, 'body' => 'SECRET'], $tokenOk, ['status' => 401, 'body' => 'SECRET']]
        : [$tokenOk, ['status' => $status, 'body' => 'SECRET', 'retry_after' => '5']];
    try {
        $provider->fetch($ctxRef(1, 7, '12345'), $winFrom, $winFrom->modify('+1 day'));
        $check(false, "status $status must fail");
    } catch (Throwable $e) {
        $check($e instanceof DomainException && $e->getMessage() === $code && $e->getPrevious() === null,
            "registered provider: HTTP $status is exactly $code, unchained");
    }
}
$OAuth::overrideExchangeForTests(null);

// ---- Installed core synchronization with a self-provisioned synthetic scope ----
// Only the disposable installed integration environment has this harness and
// the synthetic credentials. No external request and no direct core table writes.
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';
$fixture = new \LibreFinance\Tests\Integration\TestHarness();
$syncUid = 'lfmaintestA';
$space = $fixture->check('Sicoob: create synthetic sync space', $syncUid, 'POST', '/spaces',
    ['name' => 'Synthetic Sicoob ' . bin2hex(random_bytes(6)), 'kind' => 'personal', 'currency' => 'BRL'], 201);
$syncSpace = (int)$space['id'];
$chart = $fixture->check('Sicoob: read synthetic bank account', $syncUid, 'GET', '/spaces/' . $syncSpace . '/accounts', null, 200);
$codes = array_column($chart['accounts'], 'id', 'code');
$syncAccount = (int)($codes['1000'] ?? 0);
$check($syncSpace > 0 && $syncAccount > 0, 'installed sync: native synthetic BRL bank scope created');
$syncPass = false;
if ($syncSpace > 0 && $syncAccount > 0 && $syncUid !== '') {
    $B = 'OCA\\LibreFinance\\Domain\\Banking\\';
    $conns = Server::get($B . 'BankConnectionService');
    $sync = Server::get($B . 'BankSynchronizationService');
    $checkpoints = Server::get($B . 'BankSyncCheckpointService');
    $ingestion = Server::get($B . 'ProviderStatementIngestionService');
    $user = Server::get(\OCP\IUserManager::class)->get($syncUid);
    $check($user !== null, 'installed sync: synthetic user exists');
    Server::get(\OCP\IUserSession::class)->setUser($user);

    $ref = "sicoob/space-$syncSpace/account-$syncAccount";
    $write($syncSpace, $syncAccount, '12345', $good1);
    $created = $conns->create($syncSpace, $syncAccount, 'sicoob', 'BRL', $ref, '12345');
    $connId = (int)$created['id'];
    $check($created['status'] === 'active' && $created['providerAccountBound'] === true
        && !array_key_exists('providerAccountRef', $created) && ($created['providerAccountMask'] ?? null) !== '12345'
        && str_starts_with((string)($created['providerAccountMask'] ?? ''), '*'), 'installed sync: connection bound to authorized account, reference masked');
    $check($throws(static fn() => $conns->create($syncSpace, $syncAccount, 'sicoob', 'BRL', $ref, '12345'), 'connection_duplicate_active'),
        'installed sync: duplicate active connection denied');
    $ctxInstalled = $conns->executionContext($syncSpace, $connId);
    $check($ctxInstalled !== null && $ctxInstalled->providerAccountRef === '12345', 'installed sync: execution context carries the authorized reference');

    // Synthetic statement served by a controlled fake transport (no bank request).
    $today = intdiv(time(), 86400) * 86400;
    $dayStr = static fn(int $back): string => gmdate('Y-m-d', $today - $back * 86400);
    $data = [
        $dayStr(3) => [$row('inst-1', $dayStr(3), 'C', '100,00')],
        $dayStr(2) => [$row('inst-2', $dayStr(2), 'D', '30,00')],
        $dayStr(1) => [$row('inst-3', $dayStr(1), 'C', '5,50')],
    ];
    $expectedBalance = 10000 - 3000 + 550;
    $mode = 'fail429';
    $requests = [];
    $OAuth::overrideExchangeForTests(static function (string $m, string $u, array $h, ?array $f, array $tls) use (&$requests, &$mode, &$data): array {
        $requests[] = ['m' => $m, 'u' => $u];
        if ($m === 'POST') {
            return ['status' => 200, 'body' => '{"access_token":"synthetic-token","expires_in":60}'];
        }
        if ($mode === 'fail429') {
            return ['status' => 429, 'body' => 'SECRET', 'retry_after' => '5'];
        }
        preg_match('#/extrato/(\d+)/(\d+)\?#', $u, $p);
        parse_str((string)parse_url($u, PHP_URL_QUERY), $q);
        $rows = [];
        for ($d = (int)$q['diaInicial']; $d <= (int)$q['diaFinal']; $d++) {
            $key = sprintf('%04d-%02d-%02d', (int)$p[2], (int)$p[1], $d);
            foreach ($data[$key] ?? [] as $r) {
                $rows[] = $r;
            }
        }
        return ['status' => 200, 'body' => json_encode(['resultado' => ['transacoes' => $rows]])];
    });

    // Failed window: closed code, no checkpoint advance, nothing recorded as an empty window.
    $before = $checkpoints->status($syncSpace, $connId);
    $check($before['windowEnd'] === null && $before['revision'] === 0 && !$before['leased'], 'installed sync: new connection has no completed checkpoint');
    $check($throws(static fn() => $sync->run($syncSpace, $connId, null, 3), 'sync_rate_limited'), 'installed sync: provider throttling surfaces as sync_rate_limited');
    $after = $checkpoints->resumePoint($syncSpace, $connId);
    $failed = $checkpoints->status($syncSpace, $connId);
    $check($after === null && $failed['windowEnd'] === null && $failed['revision'] === $before['revision'] && !$failed['leased'], 'installed sync: failed window does not advance the checkpoint');

    // Historical window completes; checkpoint reaches the last completed UTC day.
    $mode = 'ok';
    $requests = [];
    $run = $sync->run($syncSpace, $connId, null, 3);
    $check($run['status'] === 'completed' && $run['windowStart'] === $today - 3 * 86400 && $run['windowEnd'] === $today
        && $run['entries'] === 3 && $run['created'] === 3 && $run['skipped'] === 0 && $run['hasMore'] === false,
        'installed sync: historical window stages exactly the three synthetic entries as pending evidence');
    $check($checkpoints->resumePoint($syncSpace, $connId) === $today, 'installed sync: checkpoint advanced to the end of the window');
    $check(count($requests) > 0
        && array_diff(array_unique(array_map(static fn(array $r): string => $r['m'], $requests)), ['POST', 'GET']) === [],
        'installed sync: only token POST and statement GET were issued');
    $check(array_reduce($requests, static fn(bool $ok, array $r): bool => $ok && (str_starts_with($r['u'], 'https://api.sicoob.com.br/')
        || str_starts_with($r['u'], 'https://auth.sicoob.com.br/')), true), 'installed sync: only trusted hosts addressed, no arbitrary URL');
    $check(array_reduce($requests, static fn(bool $ok, array $r): bool => $ok && !str_contains($r['u'], '/pix') && !str_contains($r['u'], 'pagamento'), true),
        'installed sync: no payment, Pix or transfer endpoint');

    // Independent balance comparison of the entries the registered provider returns for the same window.
    $win = $checkpoints->resumePoint($syncSpace, $connId);
    $fetched = $provider->fetch($ctxInstalled, (new DateTimeImmutable('@' . ($today - 3 * 86400)))->setTimezone(new DateTimeZone('UTC')),
        (new DateTimeImmutable('@' . $today))->setTimezone(new DateTimeZone('UTC')));
    $sum = 0;
    foreach ($fetched as $e) {
        $sum += $e->amountMinor;
    }
    $check($sum === $expectedBalance && $win === $today, 'installed sync: independently expected balance equals sum of retrieved evidence');

    // Incremental: nothing new to retrieve, no new request for an already completed window.
    $requests = [];
    $inc = $sync->run($syncSpace, $connId, null, 3);
    $check($inc['status'] === 'up_to_date' && $inc['created'] === 0 && $requests === [], 'installed sync: incremental run is up to date and sends nothing');

    // Replay and deduplication of the same window through the core ingestion.
    $list = $fetched;
    usort($list, static fn($a, $b): int => strcmp($a->externalId, $b->externalId));
    $key = $sync::batchKey($connId, $today - 3 * 86400, $today);
    $replay = $ingestion->accept($syncSpace, $connId, $key, $list, 'BRL');
    $check((int)$replay['created'] === 0 && (int)$replay['skipped'] === 3 && (int)$replay['entries'] === 3,
        'installed sync: replay of the window is idempotent, entries deduplicated');

    // Staging fidelity without a read API: a changed amount under the same identity conflicts, and the staged set is unchanged.
    $altered = $list;
    $altered[0] = new \OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry($list[0]->externalId, $list[0]->date,
        $list[0]->amountMinor + 1, $list[0]->description);
    $conflictCode = null;
    try {
        $ingestion->accept($syncSpace, $connId, $key, $altered, 'BRL');
    } catch (DomainException $e) {
        $conflictCode = $e->getMessage();
    }
    $check(in_array($conflictCode, ['bank_import_conflict', 'provider_batch_conflict', 'invalid_import_transaction', 'invalid_import_batch'], true),
        'installed sync: a changed amount for a staged identity is rejected as a conflict');
    $again = $ingestion->accept($syncSpace, $connId, $key, $list, 'BRL');
    $check((int)$again['created'] === 0 && (int)$again['skipped'] === 3 && (int)$again['entries'] === 3
        && $checkpoints->resumePoint($syncSpace, $connId) === $today,
        'installed sync: staged evidence and checkpoint are unchanged after the rejected batch');

    // Denied foreign scope and lifecycle.
    $foreignSpace = $syncSpace + 1000000;
    $check($throws(static fn() => $sync->run($foreignSpace, $connId), 'connection_not_found'), 'installed sync: foreign workspace cannot run this connection');
    // The capability gate precedes the lookup, so any refusal (capability or connection_not_found) is a denial.
    $triggerDenied = false;
    try {
        $conns->requireSyncTrigger($foreignSpace, $connId);
    } catch (Throwable) {
        $triggerDenied = true;
    }
    $check($triggerDenied, 'installed sync: foreign workspace cannot trigger');
    $paused = $conns->pause($syncSpace, $connId, (int)$created['version']);
    $check($throws(static fn() => $sync->run($syncSpace, $connId), 'sync_connection_inactive'), 'installed sync: paused connection does not run');

    // Revoke frees the live binding; the secrets live in the temporary folder.
    $conns->revoke($syncSpace, $connId, (int)$paused['version']);

    // Bounded incremental retrieval: a fresh connection on the same account (new checkpoint) with a ~40 day history.
    // First run is capped at 31 days (hasMore); the second starts exactly at the stored checkpoint end.
    $created2 = $conns->create($syncSpace, $syncAccount, 'sicoob', 'BRL', $ref, '12345');
    $conn2 = (int)$created2['id'];
    $check($conn2 !== $connId, 'installed sync: revoked connection is replaced by a new one with its own checkpoint');
    $ctx2 = $conns->executionContext($syncSpace, $conn2);
    $check($ctx2 !== null, 'installed sync: second connection has an execution context');
    $data = [
        $dayStr(35) => [$row('inc-1', $dayStr(35), 'C', '200,00')],
        $dayStr(5) => [$row('inc-2', $dayStr(5), 'D', '50,00'), $row('inc-3', $dayStr(5), 'C', '1,25')],
    ];
    $mode = 'ok';
    $requests = [];
    $w1 = $sync->run($syncSpace, $conn2, null, 40);
    $check($w1['status'] === 'completed' && $w1['hasMore'] === true && $w1['windowStart'] === $today - 40 * 86400
        && $w1['windowEnd'] - $w1['windowStart'] === 31 * 86400 && $w1['entries'] === 1 && $w1['created'] === 1,
        'installed sync: first historical window is capped at 31 days with hasMore and stages only its own entry');
    $check($checkpoints->resumePoint($syncSpace, $conn2) === $w1['windowEnd'], 'installed sync: checkpoint equals the end of the capped window');
    $dayOf = static function (string $u): array {
        preg_match('#/extrato/(\d+)/(\d+)\?#', $u, $p);
        parse_str((string)parse_url($u, PHP_URL_QUERY), $q);
        return [sprintf('%04d-%02d-%02d', (int)$p[2], (int)$p[1], (int)$q['diaInicial']),
            sprintf('%04d-%02d-%02d', (int)$p[2], (int)$p[1], (int)$q['diaFinal'])];
    };
    $gets = array_values(array_filter($requests, static fn(array $r): bool => $r['m'] === 'GET'));
    $firstDay = gmdate('Y-m-d', $w1['windowStart']);
    $lastDay = gmdate('Y-m-d', $w1['windowEnd'] - 86400);
    $check($gets !== [] && array_reduce($gets, static fn(bool $ok, array $r): bool => $ok
        && $dayOf($r['u'])[0] >= $firstDay && $dayOf($r['u'])[1] <= $lastDay, true),
        'installed sync: first window requests only days inside [start, end)');
    $requests = [];
    $w2 = $sync->run($syncSpace, $conn2, null, 40);
    $check($w2['status'] === 'completed' && $w2['hasMore'] === false && $w2['windowStart'] === $w1['windowEnd']
        && $w2['windowEnd'] === $today && $w2['entries'] === 2 && $w2['created'] === 2 && $w2['skipped'] === 0,
        'installed sync: incremental window starts at the stored checkpoint end and stages only the new entries');
    $check($checkpoints->resumePoint($syncSpace, $conn2) === $today, 'installed sync: incremental window advances the checkpoint to today');
    $gets2 = array_values(array_filter($requests, static fn(array $r): bool => $r['m'] === 'GET'));
    $startDay2 = gmdate('Y-m-d', $w2['windowStart']);
    $lastDay2 = gmdate('Y-m-d', $today - 86400);
    $check($gets2 !== [] && array_reduce($gets2, static fn(bool $ok, array $r): bool => $ok
        && $dayOf($r['u'])[0] >= $startDay2 && $dayOf($r['u'])[1] <= $lastDay2, true),
        'installed sync: incremental window never re-requests days before the checkpoint or the through day');
    $requests = [];
    $w3 = $sync->run($syncSpace, $conn2, null, 40);
    $check($w3['status'] === 'up_to_date' && $requests === [], 'installed sync: completed incremental history is up to date and sends nothing');

    // The provider's own bound (35 days) is enforced through the registered provider.
    $utcAt = static fn(int $ts): DateTimeImmutable => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'));
    $requests = [];
    $check($throws(static fn() => $provider->fetch($ctx2, $utcAt($today - 40 * 86400), $utcAt($today)), 'sync_window_incomplete')
        && $requests === [], 'installed sync: provider refuses a window over 35 days before any request');

    $conns->revoke($syncSpace, $conn2, (int)$created2['version']);
    $OAuth::overrideExchangeForTests(null);
    $syncPass = true;
}

if ($syncPass) {
    echo "LF_SICOOB_INSTALLED_SYNC_PASS\n";
} else {
    fwrite(STDERR, "NOTICE: installed core synchronization not executed (LF_SICOOB_SYNC_SPACE_ID/ACCOUNT_ID/UID not provisioned); "
        . "LF_SICOOB_INSTALLED_SYNC_PASS is therefore NOT emitted\n");
    // Evidence for the missing fixture boundary: public methods of the installed core, read via reflection only.
    foreach (['OCA\\LibreFinance\\PublicAPI\\FinanceApi', 'OCA\\LibreFinance\\Domain\\Banking\\BankSyncCheckpointService',
        'OCA\\LibreFinance\\Domain\\Banking\\ProviderStatementIngestionService'] as $cls) {
        if (!class_exists($cls)) {
            fwrite(STDERR, "NOTICE: $cls not found\n");
            continue;
        }
        $names = [];
        foreach ((new ReflectionClass($cls))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if (!$m->isConstructor() && !$m->isStatic()) {
                $names[] = $m->getName() . '(' . implode(', ', array_map(
                    static fn(ReflectionParameter $p): string => ($p->getType() ? $p->getType() . ' ' : '') . '$' . $p->getName(),
                    $m->getParameters())) . ')';
            }
        }
        fwrite(STDERR, "NOTICE: $cls public API: " . implode('; ', $names) . "\n");
    }
}
echo "ALL CHECKS PASSED: $passed\n";
