<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use RuntimeException;
use Throwable;

/**
 * Sicoob provider with the core outbound payment capability (Pix Pagamentos v3):
 * Pix by key (CHAVE) and by bank data (MANUAL), with bank scheduling by date.
 * Statements, received Pix, refunds, the balance and charges are delegated to
 * SicoobChargeProvider unchanged. Registered only when the installed core offers
 * OutboundPaymentProviderInterface (and, before it, the charge capability).
 *
 * One payment is one batch ("lote") of one item. The batch and item UUIDs are
 * derived only from the request key, so a retry reaches the bank with the same
 * ids, and the batch is always looked up before it is sent.
 *
 * Not offered by the bank API: DICT key lookup, receipts, cancelling a scheduled
 * Pix and TED. See docs/PAYMENTS.md.
 */
final class SicoobPixPaymentProvider implements BankProviderInterface, PixProviderInterface, BalanceProviderInterface,
    ChargeProviderInterface, OutboundPaymentProviderInterface, BankTimeZoneInterface {
    public const BATCH_NAMESPACE = 'sicoob-lote';
    public const ITEM_NAMESPACE = 'sicoob-item';
    public const BANK_TIMEZONE = SicoobCalendar::TIMEZONE;
    public const FAILURE_REJECTED = 'bank_rejected';
    public const FAILURE_NOT_COMPLETED = 'bank_not_completed';

    /**
     * @param Closure(BankConnectionContext):?object $readerResolver
     * @param ?Closure():int $clock Unix time; defaults to time().
     */
    public function __construct(
        private readonly SicoobChargeProvider $charges,
        private readonly Closure $readerResolver,
        private readonly ?Closure $clock = null,
    ) {
    }

    public function appId(): string {
        return $this->charges->appId();
    }

    public function id(): string {
        return $this->charges->id();
    }

    /** Sicoob's calendar for booking, due and scheduling dates (core BankCalendar). */
    public function bankTimeZone(): string {
        return SicoobCalendar::TIMEZONE;
    }

    public function name(): string {
        return $this->charges->name();
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        return $this->charges->fetch($context, $from, $through);
    }

    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        return $this->charges->receivedPix($context, $from, $through);
    }

    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix {
        return $this->charges->receivedPixById($context, $endToEndId);
    }

    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund {
        return $this->charges->refundPix($context, $endToEndId, $refundId, $amountCents, $description);
    }

    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund {
        return $this->charges->pixRefund($context, $endToEndId, $refundId);
    }

    public function currentBalance(BankConnectionContext $context): ProviderBalance {
        return $this->charges->currentBalance($context);
    }

    public function chargeMethods(BankConnectionContext $context): array {
        return $this->charges->chargeMethods($context);
    }

    public function createCharge(BankConnectionContext $context, ChargeRequest $request): ProviderCharge {
        return $this->charges->createCharge($context, $request);
    }

    public function charge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ?ProviderCharge {
        return $this->charges->charge($context, $request, $providerRef);
    }

    public function cancelCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ProviderCharge {
        return $this->charges->cancelCharge($context, $request, $providerRef);
    }

    /** Pix by key and by bank data, bank scheduling by date; empty when the connection has no payment origin. */
    public function outboundCapabilities(BankConnectionContext $context): array {
        try {
            $this->reader($context)->paymentOrigin();
        } catch (Throwable) {
            return [];
        }
        return [PaymentDestination::PIX_KEY, PaymentDestination::PIX_ACCOUNT, OutboundPayment::CAPABILITY_BANK_SCHEDULING];
    }

    /** Pix Pagamentos v3 has no DICT lookup. */
    public function lookupPixKey(BankConnectionContext $context, string $keyType, string $key): PixKeyOwner {
        throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
    }

    public function sendPayment(BankConnectionContext $context, OutboundPayment $payment): OutboundPaymentResult {
        if (!$payment->destination->isPix()) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        $reader = $this->sendingReader($context);
        try {
            $origin = $reader->paymentOrigin();
        } catch (Throwable) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_ACCESS_REJECTED);
        }
        // Built (and validated) before any bank call: invalid data never reaches the bank.
        $body = self::batchBody($payment, $origin, $this->today());
        $batchId = self::batchId($payment->requestKey);
        $itemId = self::itemId($payment->requestKey);

        // Ask first: a batch the bank already has is this payment, sent before.
        try {
            $existing = $reader->pixPaymentBatch($batchId);
        } catch (Throwable $e) {
            if (!$e instanceof SicoobHttpFailure || $e->status !== 404) {
                // Nothing was sent by this call; the same key may be tried again.
                throw new OutboundPaymentException(self::readFailureCode($e, OutboundPaymentException::PAYMENT_NOT_SENT));
            }
            $existing = null;
        }
        if ($existing !== null) {
            return $this->afterSend($reader, $payment->requestKey, $itemId, $existing);
        }

        try {
            $reader->sendPixPaymentBatch($batchId, $body);
        } catch (Throwable $e) {
            if ($e instanceof SicoobHttpFailure && $e->status === 409) {
                // Duplicate batch id: the bank already has it; report its state.
                try {
                    return $this->afterSend($reader, $payment->requestKey, $itemId, $reader->pixPaymentBatch($batchId));
                } catch (Throwable) {
                    throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
                }
            }
            if ($e instanceof SicoobHttpFailure && in_array($e->status, [400, 404, 422], true)) {
                // Refused synchronously: nothing was registered; the bank text helps the operator fix the data.
                return new OutboundPaymentResult($payment->requestKey, OutboundPaymentResult::FAILED, null,
                    self::FAILURE_REJECTED, $e->problem);
            }
            throw new OutboundPaymentException(self::sendFailureCode($e));
        }

        // Accepted (202). Read the state back once; if the bank cannot show it yet, it is "sent".
        try {
            return $this->afterSend($reader, $payment->requestKey, $itemId, $reader->pixPaymentBatch($batchId));
        } catch (Throwable) {
            return new OutboundPaymentResult($payment->requestKey, OutboundPaymentResult::SENT);
        }
    }

    public function paymentStatus(BankConnectionContext $context, string $requestKey, ?string $bankReference): OutboundPaymentResult {
        try {
            $reader = $this->reader($context);
        } catch (OutboundPaymentException $e) {
            throw $e;
        } catch (Throwable) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
        }
        try {
            $batch = $reader->pixPaymentBatch(self::batchId($requestKey));
        } catch (Throwable $e) {
            if ($e instanceof SicoobHttpFailure && $e->status === 404) {
                throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_NOT_SENT);
            }
            throw new OutboundPaymentException(self::readFailureCode($e, OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE));
        }
        $fallback = $bankReference !== null && preg_match(SicoobHttpClient::END_TO_END_ID_PATTERN, $bankReference) ? $bankReference : null;
        try {
            return $this->resultFrom($reader, $requestKey, self::itemId($requestKey), $batch, $fallback, false);
        } catch (OutboundPaymentException $e) {
            throw $e;
        } catch (Throwable) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
        }
    }

    /** Pix Pagamentos offers no receipt (comprovante). */
    public function receipt(BankConnectionContext $context, string $bankReference): ?PaymentReceipt {
        return null;
    }

    public static function batchId(string $requestKey): string {
        return OutboundPayment::deterministicUuid($requestKey, self::BATCH_NAMESPACE);
    }

    public static function itemId(string $requestKey): string {
        return OutboundPayment::deterministicUuid($requestKey, self::ITEM_NAMESPACE);
    }

    /** Pure rule: integer cents to the request's comma decimal ("0,01", "12345,67"); never through floats. */
    public static function amount(int $cents): string {
        if ($cents < 1) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
        }
        return intdiv($cents, 100) . ',' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Pure rule: the one-item batch for $payment. $today is the bank's current
     * date (Y-m-d, Sicoob's calendar); a scheduled date after it becomes
     * dataAgendamento, an earlier or equal one is sent now (the bank refuses
     * today's date as a schedule). Data the bank would refuse throws
     * payment_rejected here, before any call.
     * @param array<string,string> $origin
     * @return array{lote: list<array<string,mixed>>}
     */
    public static function batchBody(OutboundPayment $payment, array $origin, string $today): array {
        $d = $payment->destination;
        $item = ['idItem' => self::itemId($payment->requestKey), 'valor' => self::amount($payment->amountCents)];
        if ($payment->description !== '') {
            $item['descricao'] = $payment->description;
        }
        $item['meioIniciacao'] = $d->method === PaymentDestination::PIX_KEY ? 'CHAVE' : 'MANUAL';
        if ($payment->scheduledFor !== null) {
            $date = $payment->scheduledFor->setTimezone(new DateTimeZone(self::BANK_TIMEZONE))->format('Y-m-d');
            if ($date > $today) {
                $item['dataAgendamento'] = $date;
            }
        }
        $item['origem'] = $origin;
        if ($d->method === PaymentDestination::PIX_KEY) {
            // Sicoob requires the payee's CPF/CNPJ with a key; a CPF or CNPJ key is itself the payee's id.
            $taxId = $payment->payeeTaxId ?? (in_array($d->keyType, ['cpf', 'cnpj'], true) ? $d->key : null);
            if ($taxId === null || !preg_match(SicoobPaymentOrigin::TAX_ID_PATTERN, $taxId)) {
                throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
            }
            $item['destino'] = ['chavePix' => (string)$d->key, 'cpfCnpj' => $taxId];
        } elseif ($d->method === PaymentDestination::PIX_ACCOUNT) {
            $account = (string)$d->account . ($d->accountDigit ?? '');
            $type = SicoobPaymentOrigin::ACCOUNT_TYPES[(string)$d->accountType] ?? null;
            if ($type === null || strlen($account) > 20 || !preg_match('/^[0-9A-Z]{8}$/D', (string)$d->ispb)
                || !preg_match(SicoobPaymentOrigin::TAX_ID_PATTERN, (string)$d->holderTaxId)) {
                throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
            }
            $item['destino'] = ['ispb' => (string)$d->ispb, 'conta' => $account, 'agencia' => (string)$d->branch,
                'tipo' => $type, 'cpfCnpj' => (string)$d->holderTaxId];
            // "nome" is optional and only letters, accents, apostrophe, hyphen and space; other names are left out.
            if ($d->holderName !== null && preg_match(SicoobPaymentOrigin::NAME_PATTERN, $d->holderName)) {
                $item['destino']['nome'] = $d->holderName;
            }
        } else {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        return ['lote' => [$item]];
    }

    /**
     * Pure rule: one sent Pix (GET /pagamentos/pix/{e2e}) to a result.
     * FINALIZADO = paid; REJEITADO and NAO_REALIZADO (also spelled NÃO_REALIZADO) =
     * failed with detalheRejeicao; EM_PROCESSAMENTO and anything else = processing.
     */
    public static function fromPix(string $requestKey, string $endToEndId, mixed $pix): OutboundPaymentResult {
        if (!is_array($pix) || (isset($pix['endToEndId']) && $pix['endToEndId'] !== $endToEndId)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $detail = is_string($pix['detalheRejeicao'] ?? null) ? $pix['detalheRejeicao'] : null;
        return match ($pix['estado'] ?? null) {
            'FINALIZADO' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::PAID, $endToEndId, null, null,
                self::instantOrNull($pix['dataHoraAtualizacao'] ?? null)),
            'REJEITADO' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::FAILED, $endToEndId,
                self::FAILURE_REJECTED, $detail),
            'NAO_REALIZADO', 'NÃO_REALIZADO' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::FAILED,
                $endToEndId, self::FAILURE_NOT_COMPLETED, $detail),
            default => new OutboundPaymentResult($requestKey, OutboundPaymentResult::PROCESSING, $endToEndId),
        };
    }

    /** Pure rule: closed code for a failed read; $otherwise for anything but 429 and 401/403. */
    public static function readFailureCode(Throwable $e, string $otherwise): string {
        if ($e instanceof OutboundPaymentException) {
            return $e->code();
        }
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => OutboundPaymentException::PAYMENT_RATE_LIMITED,
                in_array($e->status, [401, 403], true) => OutboundPaymentException::PAYMENT_ACCESS_REJECTED,
                default => $otherwise,
            };
        }
        return $otherwise;
    }

    /**
     * Pure rule: closed code for a failed batch POST (409 and 400/404/422 are
     * handled by the caller). Only an answer from the bank, or a failure before
     * sending, proves that nothing moved; anything else is payment_unknown.
     */
    public static function sendFailureCode(Throwable $e): string {
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => OutboundPaymentException::PAYMENT_RATE_LIMITED,
                in_array($e->status, [401, 403], true) => OutboundPaymentException::PAYMENT_ACCESS_REJECTED,
                default => OutboundPaymentException::PAYMENT_UNKNOWN,
            };
        }
        return match ($e->getMessage()) {
            'bank_pix_payment_not_sent', 'invalid_pix_payment_batch', 'invalid_pix_payment_batch_id' => OutboundPaymentException::PAYMENT_NOT_SENT,
            'bank_pix_payment_access_rejected' => OutboundPaymentException::PAYMENT_ACCESS_REJECTED,
            default => OutboundPaymentException::PAYMENT_UNKNOWN,
        };
    }

    /** State of a batch the bank has, while sending: an unreadable one leaves the outcome unknown. */
    private function afterSend(SicoobPixPaymentReader $reader, string $requestKey, string $itemId, array $batch): OutboundPaymentResult {
        try {
            return $this->resultFrom($reader, $requestKey, $itemId, $batch, null, true);
        } catch (Throwable) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
        }
    }

    /**
     * Batch (GET /pagamentos/lotes/{idLote}) to a result: PENDENTE_ASSINATURA =
     * awaiting_bank_signature, EM_PROCESSAMENTO = processing, PROCESSADO = the
     * item's Pix state (processing while it has no end-to-end id); anything else
     * = processing. While sending ($lenient), a failed Pix read is processing.
     * @param array<string,mixed> $batch
     */
    private function resultFrom(SicoobPixPaymentReader $reader, string $requestKey, string $itemId, array $batch,
        ?string $fallbackEndToEndId, bool $lenient): OutboundPaymentResult {
        $items = $batch['lote'] ?? null;
        if (!is_string($batch['situacao'] ?? null) || !is_array($items) || !array_is_list($items)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $item = null;
        foreach ($items as $candidate) {
            if (is_array($candidate) && is_string($candidate['idItem'] ?? null) && strtolower($candidate['idItem']) === $itemId) {
                $item = $candidate;
            }
        }
        if ($item === null) {
            // A batch with this payment's id must carry this payment's item.
            throw new RuntimeException('bank_api_response_invalid');
        }
        $e2e = is_string($item['endToEndId'] ?? null) && preg_match(SicoobHttpClient::END_TO_END_ID_PATTERN, $item['endToEndId'])
            ? $item['endToEndId'] : $fallbackEndToEndId;
        switch ($batch['situacao']) {
            case 'PENDENTE_ASSINATURA':
                return new OutboundPaymentResult($requestKey, OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $e2e);
            case 'PROCESSADO':
                if ($e2e === null) {
                    break;
                }
                try {
                    $pix = $reader->pixPayment($e2e);
                } catch (Throwable $e) {
                    if ($lenient) {
                        return new OutboundPaymentResult($requestKey, OutboundPaymentResult::PROCESSING, $e2e);
                    }
                    throw new OutboundPaymentException(self::readFailureCode($e, OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE));
                }
                return self::fromPix($requestKey, $e2e, $pix);
        }
        return new OutboundPaymentResult($requestKey, OutboundPaymentResult::PROCESSING, $e2e);
    }

    private static function instantOrNull(mixed $value): ?DateTimeImmutable {
        if (!is_string($value)) {
            return null;
        }
        try {
            return new DateTimeImmutable('@' . SicoobPixProvider::instant($value));
        } catch (Throwable) {
            return null;
        }
    }

    private function today(): string {
        $now = $this->clock !== null ? (int)($this->clock)() : time();
        return (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(self::BANK_TIMEZONE))->format('Y-m-d');
    }

    /** Reader for a send: a binding mismatch refuses the connection, any other failure means nothing was sent. */
    private function sendingReader(BankConnectionContext $context): SicoobPixPaymentReader {
        try {
            return $this->reader($context);
        } catch (OutboundPaymentException $e) {
            throw $e;
        } catch (Throwable) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_NOT_SENT);
        }
    }

    /** Reader bound to exactly this context; same checks as statements and received Pix. */
    private function reader(BankConnectionContext $context): SicoobPixPaymentReader {
        if ($context->providerId !== SicoobProvider::PROVIDER_ID || $context->currency !== 'BRL' || $context->providerAccountRef === null) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_ACCESS_REJECTED);
        }
        $reader = ($this->readerResolver)($context);
        if (!$reader instanceof SicoobPixPaymentReader) {
            throw new DomainException('bank_reader_unavailable');
        }
        $bound = $reader->boundContext();
        if ($bound->spaceId !== $context->spaceId || $bound->bankAccountId !== $context->bankAccountId
            || $bound->providerId !== $context->providerId || $bound->currency !== $context->currency
            || $bound->credentialReference !== $context->credentialReference
            || $bound->providerAccountRef !== $context->providerAccountRef) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_ACCESS_REJECTED);
        }
        return $reader;
    }
}
