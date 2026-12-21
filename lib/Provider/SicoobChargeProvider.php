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
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use Throwable;

/**
 * Sicoob provider with the core charge capability on top of the balance one:
 * statements, Pix and balance are delegated to SicoobBalanceProvider unchanged;
 * invoices are charged by a Pix charge (BACEN cob without due date, cobv with
 * one, the core charge id as txid) or by a registered boleto (Cobrança Bancária
 * v3, the core reference as seuNumero). Pix needs a pix-key file and boleto a
 * boleto-client-number file beside the connection's credential. Registered only
 * when the core offers the charge capability.
 */
final class SicoobChargeProvider implements BankProviderInterface, PixProviderInterface, BalanceProviderInterface, ChargeProviderInterface, BankTimeZoneInterface {
    /** Days a Pix with due date can still be paid after it (BACEN validadeAposVencimento). */
    public const PIX_DAYS_AFTER_DUE = 30;
    private const READ_CODES = ['charge_rate_limited', 'charge_access_rejected', 'charge_provider_unavailable',
        'charge_binding_mismatch', 'charge_not_found', 'charge_method_unavailable'];
    private const CREATE_CODES = ['charge_rate_limited', 'charge_access_rejected', 'charge_binding_mismatch',
        'charge_method_unavailable', 'charge_payer_invalid', 'charge_rejected', 'charge_not_sent', 'charge_unconfirmed'];

    /**
     * @param Closure(BankConnectionContext):?object $readerResolver
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly SicoobBalanceProvider $balance, private readonly Closure $readerResolver,
        private readonly ?Closure $clock = null) {
    }

    public function appId(): string {
        return $this->balance->appId();
    }

    public function id(): string {
        return $this->balance->id();
    }

    /** Sicoob's calendar for booking, due and scheduling dates (core BankCalendar). */
    public function bankTimeZone(): string {
        return SicoobCalendar::TIMEZONE;
    }

    public function name(): string {
        return $this->balance->name();
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        return $this->balance->fetch($context, $from, $through);
    }

    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        return $this->balance->receivedPix($context, $from, $through);
    }

    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix {
        return $this->balance->receivedPixById($context, $endToEndId);
    }

    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund {
        return $this->balance->refundPix($context, $endToEndId, $refundId, $amountCents, $description);
    }

    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund {
        return $this->balance->pixRefund($context, $endToEndId, $refundId);
    }

    public function currentBalance(BankConnectionContext $context): ProviderBalance {
        return $this->balance->currentBalance($context);
    }

    public function chargeMethods(BankConnectionContext $context): array {
        return $this->read(fn (): array => self::methodsFrom($this->reader($context)->chargeSettings()));
    }

    public function createCharge(BankConnectionContext $context, ChargeRequest $request): ProviderCharge {
        try {
            $reader = $this->reader($context);
            $settings = $reader->chargeSettings();
        } catch (Throwable $e) {
            throw new DomainException($e->getMessage() === 'charge_binding_mismatch' ? 'charge_binding_mismatch' : 'charge_not_sent');
        }
        if (!in_array($request->method, self::methodsFrom($settings), true)) {
            throw new DomainException('charge_method_unavailable');
        }
        // Bodies are built before anything is sent: invalid payer data fails as charge_payer_invalid.
        if ($request->method === ChargeRequest::PIX) {
            $kind = self::pixKind($request);
            $body = self::pixBody($request, (string)$settings['pixKey']);
            try {
                return self::pixChargeFrom($reader->pixChargeCreate($kind, $request->chargeId, $body), $request, $this->now());
            } catch (Throwable $e) {
                throw new DomainException(self::createFailureCode($e));
            }
        }
        $body = self::boletoBody($request, (string)$settings['boletoClientNumber'], (string)$context->providerAccountRef);
        try {
            return self::boletoFrom($reader->boletoCreate($body), $request, $this->now(), null);
        } catch (Throwable $e) {
            throw new DomainException(self::createFailureCode($e));
        }
    }

    public function charge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ?ProviderCharge {
        try {
            return $this->read(function () use ($context, $request, $providerRef): ?ProviderCharge {
                $reader = $this->reader($context);
                if ($request->method === ChargeRequest::PIX) {
                    return self::pixChargeFrom($reader->pixCharge(self::pixKind($request), $request->chargeId), $request, $this->now());
                }
                $client = self::clientNumber($reader);
                if ($providerRef !== null) {
                    return self::boletoFrom($reader->boleto($client, $providerRef), $request, $this->now(), null);
                }
                return $this->recoverBoleto($reader, $client, $request);
            });
        } catch (DomainException $e) {
            if ($e->getMessage() === 'charge_not_found') {
                return null;
            }
            throw $e;
        }
    }

    public function cancelCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ProviderCharge {
        $reader = $this->read(fn (): SicoobChargeReader => $this->reader($context));
        if ($request->method === ChargeRequest::PIX) {
            try {
                return self::pixChargeFrom($reader->pixChargeCancel(self::pixKind($request), $request->chargeId), $request, $this->now());
            } catch (Throwable $e) {
                throw new DomainException(self::cancelFailureCode($e));
            }
        }
        $client = $this->read(fn (): string => self::clientNumber($reader));
        if ($providerRef === null) {
            $found = $this->read(fn (): ?ProviderCharge => $this->recoverBoleto($reader, $client, $request));
            $providerRef = $found?->providerRef;
            if ($providerRef === null) {
                throw new DomainException('charge_not_found');
            }
            if ($found->status !== ProviderCharge::OPEN) {
                return $found;
            }
        }
        try {
            $reader->boletoCancel($client, $providerRef);
        } catch (Throwable $e) {
            throw new DomainException(self::cancelFailureCode($e));
        }
        // The write-off answers without a body: read the boleto back for its state.
        return $this->read(fn (): ProviderCharge => self::boletoFrom($reader->boleto($client, $providerRef), $request, $this->now(), null));
    }

    /** Pure rule: methods offered by the provisioned settings. @param array{pixKey:?string,boletoClientNumber:?string} $settings */
    public static function methodsFrom(array $settings): array {
        $methods = [];
        if (($settings['pixKey'] ?? null) !== null) {
            $methods[] = ChargeRequest::PIX;
        }
        if (($settings['boletoClientNumber'] ?? null) !== null) {
            $methods[] = ChargeRequest::BOLETO;
        }
        return $methods;
    }

    /** Pure rule: a Pix with a due date is a cobv, without one an immediate cob. */
    public static function pixKind(ChargeRequest $request): string {
        return $request->dueOn !== null ? 'cobv' : 'cob';
    }

    /**
     * Pure rule: BACEN cob/cobv body. A cobv needs the debtor's CPF or CNPJ and name.
     * @return array<string,mixed>
     */
    public static function pixBody(ChargeRequest $request, string $pixKey): array {
        $debtor = null;
        if ($request->payer->taxId !== null) {
            $debtor = [strlen($request->payer->taxId) === 11 ? 'cpf' : 'cnpj' => $request->payer->taxId,
                'nome' => mb_substr(trim($request->payer->name), 0, 200)];
        }
        $body = $request->dueOn !== null
            ? ['calendario' => ['dataDeVencimento' => $request->dueOn, 'validadeAposVencimento' => self::PIX_DAYS_AFTER_DUE]]
            : ['calendario' => ['expiracao' => $request->expiresInSeconds]];
        if ($debtor !== null) {
            $body['devedor'] = $debtor;
        } elseif ($request->dueOn !== null) {
            throw new DomainException('charge_payer_invalid');
        }
        $body['valor'] = ['original' => self::money($request->amountCents)];
        $body['chave'] = $pixKey;
        if (trim($request->description) !== '') {
            $body['solicitacaoPagador'] = trim($request->description);
        }
        return $body;
    }

    /**
     * Pure rule: Cobrança Bancária v3 body for a simple registered boleto (modality 1,
     * species DM, no discount, fine or interest), issued and delivered by the beneficiary.
     * The payer needs CPF/CNPJ and a full address; anything missing fails before sending.
     * @return array<string,mixed>
     */
    public static function boletoBody(ChargeRequest $request, string $clientNumber, string $accountNumber): array {
        $payer = $request->payer;
        $account = preg_replace('/[^0-9]/', '', $accountNumber);
        $postal = preg_replace('/[^0-9]/', '', (string)$payer->postalCode);
        $region = strtoupper(trim((string)$payer->region));
        $text = static fn (?string $v, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v) ?? ''), 0, $max);
        $name = $text($payer->name, 50);
        $street = $text($payer->addressLine, 40);
        $district = $text($payer->district, 30);
        $city = $text($payer->city, 40);
        if ($payer->taxId === null || $name === '' || $street === '' || $district === '' || $city === ''
            || !preg_match('/^[0-9]{8}$/D', (string)$postal) || !preg_match('/^[A-Z]{2}$/D', $region)) {
            throw new DomainException('charge_payer_invalid');
        }
        if (!preg_match('/^[0-9]{1,10}$/D', $clientNumber) || !is_string($account) || !preg_match('/^[0-9]{1,20}$/D', $account)) {
            throw new DomainException('charge_method_unavailable');
        }
        $pagador = ['numeroCpfCnpj' => $payer->taxId, 'nome' => $name, 'endereco' => $street, 'bairro' => $district,
            'cidade' => $city, 'cep' => $postal, 'uf' => $region];
        if ($payer->email !== null && filter_var($payer->email, FILTER_VALIDATE_EMAIL) !== false) {
            $pagador['email'] = $payer->email;
        }
        return [
            'numeroCliente' => (int)$clientNumber,
            'codigoModalidade' => 1,
            'numeroContaCorrente' => (int)$account,
            'codigoEspecieDocumento' => 'DM',
            'dataEmissao' => $request->issuedOn,
            'dataVencimento' => $request->dueOn,
            'seuNumero' => $request->reference,
            'identificacaoBoletoEmpresa' => $request->reference,
            'identificacaoEmissaoBoleto' => 2,
            'identificacaoDistribuicaoBoleto' => 2,
            'valor' => round($request->amountCents / 100, 2),
            'tipoDesconto' => 0,
            'tipoMulta' => 0,
            'tipoJurosMora' => 3,
            'numeroParcela' => 1,
            'gerarPdf' => false,
            'pagador' => $pagador,
        ];
    }

    /** Pure rule: BACEN cob/cobv payload to the core value object; anything unexpected fails closed. */
    public static function pixChargeFrom(mixed $payload, ChargeRequest $request, int $now): ProviderCharge {
        if (!is_array($payload) || ($payload['txid'] ?? null) !== $request->chargeId || !is_string($payload['status'] ?? null)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $amount = SicoobPixProvider::cents($payload['valor']['original'] ?? null);
        $copy = $payload['pixCopiaECola'] ?? ($payload['brcode'] ?? null);
        $copy = is_string($copy) && strlen($copy) <= 512 && preg_match('/^[\x20-\x7E]+$/D', $copy) ? $copy : null;
        $status = match ($payload['status']) {
            'ATIVA' => ProviderCharge::OPEN,
            'CONCLUIDA' => ProviderCharge::PAID,
            'REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_PSP' => ProviderCharge::CANCELLED,
            default => throw new \RuntimeException('bank_api_response_invalid'),
        };
        if ($status === ProviderCharge::OPEN && !isset($payload['calendario']['dataDeVencimento'])
            && is_string($payload['calendario']['criacao'] ?? null) && is_int($payload['calendario']['expiracao'] ?? null)
            && SicoobPixProvider::instant($payload['calendario']['criacao']) + $payload['calendario']['expiracao'] <= $now) {
            $status = ProviderCharge::EXPIRED;
        }
        $paid = null;
        $paidAt = null;
        $ref = null;
        if ($status === ProviderCharge::PAID) {
            $received = $payload['pix'] ?? null;
            if (!is_array($received) || !array_is_list($received) || $received === []) {
                throw new \RuntimeException('bank_api_response_invalid');
            }
            $paid = 0;
            foreach ($received as $item) {
                $pix = SicoobPixProvider::receivedFrom($item);
                $paid += $pix->amountCents;
                $paidAt = max($paidAt ?? 0, $pix->receivedAt);
                $ref ??= $pix->endToEndId;
            }
        }
        try {
            return new ProviderCharge($status, $amount, null, $copy, null, null, $paid, $paidAt, $ref);
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
    }

    /**
     * Pure rule: Cobrança v3 boleto payload (creation answer or query) to the core value object.
     * $situation is the listing's codigoSituacao when the item itself carries no state.
     */
    public static function boletoFrom(mixed $payload, ChargeRequest $request, int $now, ?int $situation): ProviderCharge {
        $item = is_array($payload) && is_array($payload['resultado'] ?? null) ? $payload['resultado'] : $payload;
        if (is_array($item) && array_is_list($item) && count($item) === 1) {
            $item = $item[0];
        }
        if (!is_array($item) || !isset($item['nossoNumero']) || !preg_match('/^[0-9]{1,20}$/D', (string)$item['nossoNumero'])
            || (isset($item['seuNumero']) && (string)$item['seuNumero'] !== $request->reference)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        $amount = isset($item['valor']) ? self::numberCents($item['valor']) : $request->amountCents;
        $digits = static fn (mixed $v, string $pattern): ?string => is_scalar($v) && preg_match($pattern, (string)$v) ? (string)$v : null;
        $line = $digits($item['linhaDigitavel'] ?? null, '/^[0-9]{47,48}$/D');
        $barcode = $digits($item['codigoBarras'] ?? null, '/^[0-9]{44}$/D');
        $qr = $item['qrCode'] ?? null;
        $qr = is_string($qr) && strlen($qr) <= 512 && preg_match('/^[\x20-\x7E]+$/D', $qr) ? $qr : null;
        $state = is_string($item['situacaoBoleto'] ?? null) ? mb_strtolower(trim($item['situacaoBoleto'])) : null;
        $status = match (true) {
            $state === 'liquidado', $state === null && $situation === 3 => ProviderCharge::PAID,
            $state === 'baixado', $state === null && $situation === 2 => ProviderCharge::CANCELLED,
            default => ProviderCharge::OPEN,
        };
        $paid = null;
        $paidAt = null;
        if ($status === ProviderCharge::PAID) {
            $paid = $amount;
            foreach (['valorPago', 'valorRecebido', 'valorLiquidado'] as $key) {
                if (isset($item[$key])) {
                    $paid = self::numberCents($item[$key]);
                    break;
                }
            }
            $paidAt = self::paidDay($item) ?? $now;
        }
        try {
            return new ProviderCharge($status, $amount, (string)$item['nossoNumero'], $qr, $line, $barcode, $paid, $paidAt, null);
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
    }

    /** Pure rule: closed code for a failed creation. Only an answer from the bank proves nothing was created. */
    public static function createFailureCode(Throwable $e): string {
        if ($e instanceof DomainException && in_array($e->getMessage(), self::CREATE_CODES, true)) {
            return $e->getMessage();
        }
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => 'charge_rate_limited',
                in_array($e->status, [401, 403], true) => 'charge_access_rejected',
                in_array($e->status, [400, 404, 406, 409, 422], true) => 'charge_rejected',
                default => 'charge_unconfirmed',
            };
        }
        return match ($e->getMessage()) {
            'bank_charge_not_sent', 'invalid_pix_charge_kind', 'invalid_pix_txid', 'invalid_boleto_identity' => 'charge_not_sent',
            default => 'charge_unconfirmed',
        };
    }

    /** Pure rule: closed code for a failed cancellation. */
    public static function cancelFailureCode(Throwable $e): string {
        if ($e instanceof DomainException && in_array($e->getMessage(), self::READ_CODES, true)) {
            return $e->getMessage();
        }
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => 'charge_rate_limited',
                in_array($e->status, [401, 403], true) => 'charge_access_rejected',
                $e->status === 404 => 'charge_not_found',
                in_array($e->status, [400, 406, 409, 422], true) => 'charge_rejected',
                default => 'charge_unconfirmed',
            };
        }
        return 'charge_unconfirmed';
    }

    /** Pure rule: closed code for a failed read. */
    public static function readFailureCode(Throwable $e): string {
        if ($e instanceof DomainException && in_array($e->getMessage(), self::READ_CODES, true)) {
            return $e->getMessage();
        }
        if ($e instanceof SicoobHttpFailure) {
            return match (true) {
                $e->status === 429 => 'charge_rate_limited',
                in_array($e->status, [401, 403], true) => 'charge_access_rejected',
                $e->status === 404 => 'charge_not_found',
                default => 'charge_provider_unavailable',
            };
        }
        return 'charge_provider_unavailable';
    }

    /** Cents ("12.34" exact string, or a JSON number with at most two places). */
    public static function numberCents(mixed $value): int {
        if (is_int($value) && $value >= 0) {
            return $value * 100;
        }
        if (is_float($value) && $value >= 0 && abs($value * 100 - round($value * 100)) < 1e-6) {
            return (int)round($value * 100);
        }
        if (is_string($value) && preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $value, $m)) {
            return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
        }
        throw new \RuntimeException('bank_api_response_invalid');
    }

    private static function money(int $cents): string {
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Settlement day of a paid boleto as noon in Brasília, from the first date field the bank gives. */
    private static function paidDay(array $item): ?int {
        $candidates = [$item['dataLiquidacao'] ?? null, $item['dataPagamento'] ?? null, $item['dataCredito'] ?? null];
        foreach (is_array($item['listaHistorico'] ?? null) ? $item['listaHistorico'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['descricaoHistorico'] ?? null)
                && preg_match('/liquida/i', $entry['descricaoHistorico'])) {
                $candidates[] = $entry['dataHistorico'] ?? null;
            }
        }
        foreach ($candidates as $value) {
            if (is_string($value) && preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})/', $value, $m)) {
                $day = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $m[1] . ' 12:00', SicoobCalendar::zone());
                if ($day !== false && $day->format('Y-m-d') === $m[1]) {
                    return $day->getTimestamp();
                }
            }
        }
        return null;
    }

    /** Find a boleto whose creation answer was lost by its seuNumero among the payer's boletos due that day. */
    private function recoverBoleto(SicoobChargeReader $reader, string $client, ChargeRequest $request): ?ProviderCharge {
        if ($request->payer->taxId === null || $request->dueOn === null) {
            return null;
        }
        foreach ([1, 3, 2] as $situation) {
            try {
                $page = $reader->boletosByPayer($client, $request->payer->taxId, $situation, $request->dueOn, $request->dueOn);
            } catch (SicoobHttpFailure $e) {
                if ($e->status === 404) {
                    continue;
                }
                throw $e;
            }
            $list = $page['resultado'] ?? ($page['boletos'] ?? []);
            if (is_array($list) && isset($list['boletos'])) {
                $list = $list['boletos'];
            }
            if (!is_array($list) || !array_is_list($list)) {
                throw new \RuntimeException('bank_api_response_invalid');
            }
            foreach ($list as $item) {
                if (is_array($item) && (string)($item['seuNumero'] ?? '') === $request->reference) {
                    return self::boletoFrom($item, $request, $this->now(), $situation);
                }
            }
        }
        return null;
    }

    private static function clientNumber(SicoobChargeReader $reader): string {
        $client = $reader->chargeSettings()['boletoClientNumber'] ?? null;
        if ($client === null) {
            throw new DomainException('charge_method_unavailable');
        }
        return $client;
    }

    /** Reader bound to exactly this context; same checks as statements, Pix and balance. */
    private function reader(BankConnectionContext $context): SicoobChargeReader {
        if ($context->providerId !== SicoobProvider::PROVIDER_ID || $context->currency !== 'BRL' || $context->providerAccountRef === null) {
            throw new DomainException('charge_binding_mismatch');
        }
        try {
            $reader = ($this->readerResolver)($context);
        } catch (Throwable) {
            throw new DomainException('charge_provider_unavailable');
        }
        if (!$reader instanceof SicoobChargeReader) {
            throw new DomainException('charge_provider_unavailable');
        }
        $bound = $reader->boundContext();
        if ($bound->spaceId !== $context->spaceId || $bound->bankAccountId !== $context->bankAccountId
            || $bound->providerId !== $context->providerId || $bound->currency !== $context->currency
            || $bound->credentialReference !== $context->credentialReference
            || $bound->providerAccountRef !== $context->providerAccountRef) {
            throw new DomainException('charge_binding_mismatch');
        }
        return $reader;
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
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
