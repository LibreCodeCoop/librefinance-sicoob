<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: wiring adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobConnector.php (AGPL-3.0-or-later).
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Read-only reader bound to one authorized context. Built only by a scheduled
 * worker; fails closed when credentials, scope or the mTLS pair are not valid.
 *
 * A reader holds exactly one verified credential generation: a fingerprint of the
 * identity, certificate, key and password files taken at verification. It is
 * rechecked before the reader's own expiry gate and immediately before every
 * outgoing request (token and statement). Any change fails closed, permanently
 * for this reader; a renewed or replaced credential needs a new forContext() build
 * with full verification. A file swapped in the instant between the final check
 * and the transport reading it cannot be excluded without in-memory TLS material.
 */
final class SicoobOAuthStatementReader implements SicoobStatementReader, SicoobPixReader, SicoobPixPaymentReader {
    private function __construct(
        private readonly BankConnectionContext $context,
        private readonly SicoobHttpClient $client,
        private readonly int $validTo,
        private readonly ?Closure $clock,
        private readonly Closure $assertGeneration,
        private readonly string $accountNumber = '',
        private readonly ?string $paymentOriginFile = null,
    ) {
    }

    /**
     * @param array<string,string>|null $environment Defaults to the process environment.
     * @param ?Closure $exchange Test seam; omitted in production.
     */
    public static function forContext(
        BankConnectionContext $context,
        string $accountNumber,
        ?array $environment = null,
        ?Closure $exchange = null,
        ?Closure $clock = null,
    ): self {
        $now = $clock !== null ? (int)$clock() : null;
        $resolver = new SicoobCredentialResolver();
        $verified = $resolver->verify($context, $accountNumber, $environment, $now);
        $config = $verified['config'];
        $fingerprint = self::fingerprint($config);
        // Verify again after the fingerprint so the pinned generation is the verified one. The
        // whole resolved configuration (client id, account number, paths, endpoints) must be
        // identical, not only the file bytes: the retained $config is what the client will send.
        $again = $resolver->verify($context, $accountNumber, $environment, $clock !== null ? (int)$clock() : null);
        if ($again['config'] !== $config || $again['valid_to'] !== $verified['valid_to']
            || !hash_equals($fingerprint, self::fingerprint($config))) {
            throw new DomainException('bank_credential_generation_changed');
        }

        $revoked = false;
        $assert = static function () use ($config, $fingerprint, &$revoked): void {
            if ($revoked || !hash_equals($fingerprint, self::fingerprint($config))) {
                $revoked = true;
                throw new DomainException('bank_credential_generation_changed');
            }
        };
        $inner = $exchange ?? Closure::fromCallable(new SicoobTransport());
        $guarded = static function (string $m, string $u, array $h, ?array $f, array $tls) use ($inner, $assert): array {
            $assert();
            return $inner($m, $u, $h, $f, $tls);
        };
        return new self($context, new SicoobHttpClient($config, $guarded, $clock), $verified['valid_to'], $clock, $assert,
            $config['ACCOUNT_NUMBER'], $config['PAYMENT_ORIGIN_FILE'] ?? null);
    }

    /** @var ?Closure Test-only exchange replacement; only usable behind the CLI test guard. */
    private static ?Closure $testExchange = null;

    /**
     * The seam is honored only in a CLI process that explicitly opted in through the environment
     * (installed integration tests). A web request or a normal worker can never use it, so evidence
     * of the native factory always comes from the authenticated SicoobTransport there.
     */
    private static function testSeamAllowed(): bool {
        return PHP_SAPI === 'cli' && getenv('LIBREFINANCE_SICOOB_ALLOW_TEST_EXCHANGE') === '1';
    }

    /** Test seam: replaces only the exchange; host allowlist, mTLS and scope checks still run. */
    public static function overrideExchangeForTests(?Closure $exchange): void {
        if ($exchange !== null && !self::testSeamAllowed()) {
            throw new \LogicException('test_exchange_not_allowed');
        }
        self::$testExchange = $exchange;
    }

    /**
     * Native entry point: the account number is exclusively the operator-authorized
     * providerAccountRef of the connection (compared with the provisioned secret,
     * never inferred). A null reference (legacy connection) fails closed. Deployment
     * environment supplies secrets root and trusted endpoints.
     */
    public static function forAuthorizedContext(BankConnectionContext $context): self {
        $ref = $context->providerAccountRef;
        if ($ref === null) {
            throw new DomainException('bank_account_number_not_verified');
        }
        $exchange = self::testSeamAllowed() ? self::$testExchange : null;
        return self::forContext($context, $ref, null, $exchange);
    }

    /** @param array<string,string> $config */
    private static function fingerprint(array $config): string {
        $dir = dirname((string)($config['TLS_CERT_PATH'] ?? ''));
        $parts = [];
        foreach (['client-id', 'account-number', 'client.pem', 'client-key.pem', 'client-key-password',
            ScopedSicoobCredentials::PAYMENT_ORIGIN_FILE] as $name) {
            $hash = is_file("$dir/$name") ? @hash_file('sha256', "$dir/$name") : false;
            $parts[] = $name . ':' . ($hash === false ? 'missing' : $hash);
        }
        return hash('sha256', implode("\n", $parts));
    }

    public function boundContext(): BankConnectionContext {
        return $this->context;
    }

    public function read(int $year, int $month, int $startDay, int $endDay): array {
        $this->guard();
        return $this->client->statement($year, $month, $startDay, $endDay);
    }

    public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array {
        $this->guard();
        return $this->client->pixReceived($start, $end);
    }

    public function pixByEndToEndId(string $endToEndId): array {
        $this->guard();
        return $this->client->pixByEndToEndId($endToEndId);
    }

    public function pixRefund(string $endToEndId, string $refundId, int $amountCents, string $description): array {
        try {
            $this->guard();
        } catch (\Throwable) {
            throw new DomainException('bank_pix_refund_not_sent');
        }
        try {
            return $this->client->pixRefund($endToEndId, $refundId, $amountCents, $description);
        } catch (DomainException $e) {
            // The exchange guard refuses a changed credential before anything is sent.
            if ($e->getMessage() === 'bank_credential_generation_changed') {
                throw new DomainException('bank_pix_refund_not_sent');
            }
            throw $e;
        }
    }

    public function pixRefundStatus(string $endToEndId, string $refundId): array {
        $this->guard();
        return $this->client->pixRefundStatus($endToEndId, $refundId);
    }

    public function paymentOrigin(): array {
        ($this->assertGeneration)();
        if ($this->paymentOriginFile === null) {
            throw new DomainException('bank_payment_origin_not_configured');
        }
        $json = @file_get_contents($this->paymentOriginFile, false, null, 0, 4097);
        if (!is_string($json)) {
            throw new DomainException('bank_payment_origin_invalid');
        }
        return SicoobPaymentOrigin::fromJson($json, $this->accountNumber);
    }

    public function pixPaymentBatch(string $batchId): array {
        $this->guard();
        return $this->client->pixPaymentBatch($batchId);
    }

    public function sendPixPaymentBatch(string $batchId, array $body): array {
        try {
            $this->guard();
        } catch (\Throwable) {
            throw new DomainException('bank_pix_payment_not_sent');
        }
        try {
            return $this->client->sendPixPaymentBatch($batchId, $body);
        } catch (DomainException $e) {
            // The exchange guard refuses a changed credential before anything is sent.
            if ($e->getMessage() === 'bank_credential_generation_changed') {
                throw new DomainException('bank_pix_payment_not_sent');
            }
            throw $e;
        }
    }

    public function pixPayment(string $endToEndId): array {
        $this->guard();
        return $this->client->pixPayment($endToEndId);
    }

    /** Same credential-generation and certificate-expiry gate before every outgoing call. */
    private function guard(): void {
        ($this->assertGeneration)();
        $now = $this->clock !== null ? (int)($this->clock)() : time();
        if ($now >= $this->validTo) {
            throw new DomainException('bank_mtls_certificate_expired');
        }
    }
}
