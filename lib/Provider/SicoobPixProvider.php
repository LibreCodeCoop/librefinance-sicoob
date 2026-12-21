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
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use Throwable;

/**
 * Sicoob provider with the core Pix capability: statements are delegated to
 * SicoobProvider unchanged; received Pix and refunds use the standard Pix API with
 * the same scoped credentials. Registered only when the core offers the capability.
 */
final class SicoobPixProvider implements BankProviderInterface, PixProviderInterface, BankTimeZoneInterface {
    private const READ_CODES = [
        'pix_rate_limited', 'pix_access_rejected', 'pix_provider_unavailable', 'pix_binding_mismatch', 'pix_not_found',
    ];

    /** @param Closure(BankConnectionContext):?object $readerResolver */
    public function __construct(private readonly SicoobProvider $statements, private readonly Closure $readerResolver) {
    }

    public function appId(): string {
        return $this->statements->appId();
    }

    public function id(): string {
        return $this->statements->id();
    }

    /** Sicoob's calendar for booking, due and scheduling dates (core BankCalendar). */
    public function bankTimeZone(): string {
        return SicoobCalendar::TIMEZONE;
    }

    public function name(): string {
        return $this->statements->name();
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        return $this->statements->fetch($context, $from, $through);
    }

    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        return $this->read(function () use ($context, $from, $through): array {
            $out = [];
            foreach ($this->reader($context)->pixReceived($from, $through) as $item) {
                $pix = self::receivedFrom($item);
                // The bank's window is inclusive at both ends; the core's is [from, through).
                if ($pix->receivedAt >= $from->getTimestamp() && $pix->receivedAt < $through->getTimestamp()) {
                    $out[] = $pix;
                }
            }
            return $out;
        });
    }

    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix {
        try {
            return $this->read(fn (): ReceivedPix => self::receivedFrom($this->reader($context)->pixByEndToEndId($endToEndId)));
        } catch (DomainException $e) {
            if ($e->getMessage() === 'pix_not_found') {
                return null;
            }
            throw $e;
        }
    }

    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund {
        try {
            $reader = $this->reader($context);
        } catch (Throwable $e) {
            throw new DomainException($e->getMessage() === 'pix_binding_mismatch' ? 'pix_binding_mismatch' : 'pix_refund_not_sent');
        }
        try {
            $refund = self::refundFrom($reader->pixRefund($endToEndId, $refundId, $amountCents, $description));
        } catch (Throwable $e) {
            throw new DomainException(self::refundFailureCode($e));
        }
        if ($refund->refundId !== $refundId) {
            throw new DomainException('pix_refund_unconfirmed');
        }
        return $refund;
    }

    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund {
        return $this->read(fn (): PixRefund => self::refundFrom($this->reader($context)->pixRefundStatus($endToEndId, $refundId)));
    }

    /** Pure rule: closed code for a failed refund PUT. Only an answer from the bank proves nothing moved. */
    public static function refundFailureCode(Throwable $e): string {
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => 'pix_rate_limited',
                in_array($e->status, [401, 403], true) => 'pix_access_rejected',
                $e->status === 404 => 'pix_not_found',
                in_array($e->status, [400, 409, 422], true) => 'pix_refund_rejected',
                default => 'pix_refund_unconfirmed',
            };
        }
        return match ($e->getMessage()) {
            'bank_pix_refund_not_sent', 'invalid_pix_refund', 'invalid_pix_end_to_end_id', 'invalid_pix_refund_id' => 'pix_refund_not_sent',
            default => 'pix_refund_unconfirmed',
        };
    }

    /** Pure rule: closed code for a failed read. */
    public static function readFailureCode(Throwable $e): string {
        if ($e instanceof DomainException && in_array($e->getMessage(), self::READ_CODES, true)) {
            return $e->getMessage();
        }
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => 'pix_rate_limited',
                in_array($e->status, [401, 403], true) => 'pix_access_rejected',
                $e->status === 404 => 'pix_not_found',
                default => 'pix_provider_unavailable',
            };
        }
        return 'pix_provider_unavailable';
    }

    /** Pure rule: BACEN received-Pix payload to the core value object; anything unexpected fails closed. */
    public static function receivedFrom(mixed $item): ReceivedPix {
        if (!is_array($item) || !is_string($item['endToEndId'] ?? null) || !is_string($item['horario'] ?? null)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $at = self::instant($item['horario']);
        $txid = is_string($item['txid'] ?? null) && preg_match('/^[A-Za-z0-9]{1,35}$/D', $item['txid']) ? $item['txid'] : null;
        $payer = $item['pagador']['nome'] ?? ($item['nomePagador'] ?? null);
        $payer = is_string($payer) && trim($payer) !== '' ? mb_substr(trim($payer), 0, 200) : null;
        $refunds = [];
        $listed = $item['devolucoes'] ?? [];
        if (!is_array($listed) || !array_is_list($listed)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        foreach ($listed as $refund) {
            $refunds[] = self::refundFrom($refund);
        }
        try {
            return new ReceivedPix($item['endToEndId'], self::cents($item['valor'] ?? null), $at, $txid, $payer, $refunds);
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
    }

    /** Pure rule: BACEN refund payload to the core value object. An unknown status counts as processing. */
    public static function refundFrom(mixed $item): PixRefund {
        if (!is_array($item) || !is_string($item['id'] ?? null)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $status = match ($item['status'] ?? null) {
            'DEVOLVIDO' => PixRefund::REFUNDED,
            'NAO_REALIZADO' => PixRefund::FAILED,
            default => PixRefund::PROCESSING,
        };
        $returnId = is_string($item['rtrId'] ?? null) && preg_match('/^[A-Za-z0-9]{1,40}$/D', $item['rtrId']) ? $item['rtrId'] : null;
        try {
            return new PixRefund($item['id'], self::cents($item['valor'] ?? null), $status, $returnId);
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
    }

    /** Strict RFC 3339 instant (fraction optional, Z or numeric offset); relative or impossible dates fail. */
    public static function instant(string $value): int {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/D', $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', substr($value, 0, 19) . ($m[7] === 'Z' ? '+00:00' : $m[7]));
        if ($date === false) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        return $date->getTimestamp();
    }

    /** Exact decimal string with two places ("12.34") to cents; never through floats. */
    public static function cents(mixed $value): int {
        if (!is_string($value) || !preg_match('/^([0-9]{1,13})\.([0-9]{2})$/D', $value, $m)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        return (int)$m[1] * 100 + (int)$m[2];
    }

    /** Reader bound to exactly this context; same checks as statements. */
    private function reader(BankConnectionContext $context): SicoobPixReader {
        if ($context->providerId !== SicoobProvider::PROVIDER_ID || $context->currency !== 'BRL' || $context->providerAccountRef === null) {
            throw new DomainException('pix_binding_mismatch');
        }
        $reader = ($this->readerResolver)($context);
        if (!$reader instanceof SicoobPixReader) {
            throw new DomainException('pix_provider_unavailable');
        }
        $bound = $reader->boundContext();
        if ($bound->spaceId !== $context->spaceId || $bound->bankAccountId !== $context->bankAccountId
            || $bound->providerId !== $context->providerId || $bound->currency !== $context->currency
            || $bound->credentialReference !== $context->credentialReference
            || $bound->providerAccountRef !== $context->providerAccountRef) {
            throw new DomainException('pix_binding_mismatch');
        }
        return $reader;
    }

    /**
     * @template T
     * @param callable():T $call
     * @return T
     */
    private function read(callable $call): mixed {
        try {
            return $call();
        } catch (Throwable $e) {
            // Fresh exception: provider text, paths and payloads are never chained.
            throw new DomainException(self::readFailureCode($e));
        }
    }
}
