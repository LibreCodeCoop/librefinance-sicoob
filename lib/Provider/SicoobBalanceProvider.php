<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use Throwable;

/**
 * Sicoob provider with the core balance capability on top of the Pix one:
 * statements and Pix are delegated to SicoobPixProvider unchanged; the current
 * balance comes from conta-corrente GET /saldo with the same scoped, read-only
 * credentials. Registered only when the core offers both capabilities.
 */
final class SicoobBalanceProvider implements BankProviderInterface, PixProviderInterface, BalanceProviderInterface, BankTimeZoneInterface {
    /**
     * @param Closure(BankConnectionContext):?object $readerResolver
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly SicoobPixProvider $pix, private readonly Closure $readerResolver,
        private readonly ?Closure $clock = null) {
    }

    public function appId(): string {
        return $this->pix->appId();
    }

    public function id(): string {
        return $this->pix->id();
    }

    /** Sicoob's calendar for booking, due and scheduling dates (core BankCalendar). */
    public function bankTimeZone(): string {
        return SicoobCalendar::TIMEZONE;
    }

    public function name(): string {
        return $this->pix->name();
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        return $this->pix->fetch($context, $from, $through);
    }

    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        return $this->pix->receivedPix($context, $from, $through);
    }

    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix {
        return $this->pix->receivedPixById($context, $endToEndId);
    }

    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund {
        return $this->pix->refundPix($context, $endToEndId, $refundId, $amountCents, $description);
    }

    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund {
        return $this->pix->pixRefund($context, $endToEndId, $refundId);
    }

    public function currentBalance(BankConnectionContext $context): ProviderBalance {
        $reader = $this->reader($context);
        try {
            $payload = $reader->balance();
            return self::balanceFrom($payload, $this->clock !== null ? (int)($this->clock)() : time());
        } catch (Throwable $e) {
            // Fresh exception: provider text, paths and payloads are never chained.
            throw new DomainException(self::failureCode($e));
        }
    }

    /** Pure rule: conta-corrente balance payload to the core value object; anything unexpected fails closed. */
    public static function balanceFrom(mixed $payload, int $now): ProviderBalance {
        $result = is_array($payload) ? ($payload['resultado'] ?? null) : null;
        if (!is_array($result) || !array_key_exists('saldo', $result)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $optional = static fn (mixed $v): ?int => $v === null ? null : self::signedCents($v);
        try {
            return new ProviderBalance(self::signedCents($result['saldo']), $now,
                $optional($result['saldoBloqueado'] ?? null), $optional($result['saldoLimite'] ?? null));
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
    }

    /** Exact signed decimal string with up to two places ("-12.34") to cents; never through floats. */
    public static function signedCents(mixed $value): int {
        if (!is_string($value) || !preg_match('/^(-?)([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $value, $m)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $cents = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        return $m[1] === '-' ? -$cents : $cents;
    }

    /** Pure rule: closed code for a failed balance read. */
    public static function failureCode(Throwable $e): string {
        if ($e instanceof DomainException && in_array($e->getMessage(),
            ['balance_rate_limited', 'balance_access_rejected', 'balance_binding_mismatch', 'balance_provider_unavailable'], true)) {
            return $e->getMessage();
        }
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => 'balance_rate_limited',
                in_array($e->status, [401, 403], true) => 'balance_access_rejected',
                default => 'balance_provider_unavailable',
            };
        }
        return 'balance_provider_unavailable';
    }

    /** Reader bound to exactly this context; same checks as statements and Pix. */
    private function reader(BankConnectionContext $context): SicoobBalanceReader {
        if ($context->providerId !== SicoobProvider::PROVIDER_ID || $context->currency !== 'BRL' || $context->providerAccountRef === null) {
            throw new DomainException('balance_binding_mismatch');
        }
        try {
            $reader = ($this->readerResolver)($context);
        } catch (Throwable $e) {
            // Same binding failures as statements: the account number or scope does not match.
            throw new DomainException(in_array($e->getMessage(), ['bank_account_number_not_verified',
                'bank_credential_scope_mismatch', 'bank_binding_scope_mismatch'], true)
                ? 'balance_binding_mismatch' : 'balance_provider_unavailable');
        }
        if (!$reader instanceof SicoobBalanceReader) {
            throw new DomainException('balance_provider_unavailable');
        }
        $bound = $reader->boundContext();
        if ($bound->spaceId !== $context->spaceId || $bound->bankAccountId !== $context->bankAccountId
            || $bound->providerId !== $context->providerId || $bound->currency !== $context->currency
            || $bound->credentialReference !== $context->credentialReference
            || $bound->providerAccountRef !== $context->providerAccountRef) {
            throw new DomainException('balance_binding_mismatch');
        }
        return $reader;
    }
}
