<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobHttpClient.php (AGPL-3.0-or-later). Sandbox token-file
 * mode of the reference is intentionally not carried over.
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * OAuth2 client-credentials + mTLS client (production hosts only): statement reads
 * (conta-corrente), the standard Pix API (received Pix and their refunds) and
 * Pix Pagamentos v3 (outgoing Pix in batches, "lotes").
 * Each scope gets its own token, so a read never carries a write scope.
 */
final class SicoobHttpClient {
    public const SCOPE = 'cco_consulta';
    public const PIX_READ_SCOPE = 'pix.read';
    public const PIX_WRITE_SCOPE = 'pix.write';
    public const DEFAULT_PIX_API_URL = 'https://api.sicoob.com.br/pix/api/v2';
    /** Pages of 100 received Pix read for one window before failing closed. */
    public const PIX_MAX_PAGES = 20;
    /** Pix Pagamentos (outgoing Pix): query and send scopes. */
    public const PIX_PAYMENTS_READ_SCOPE = 'pixpagamentos_consulta';
    public const PIX_PAYMENTS_WRITE_SCOPE = 'pixpagamentos_escrita';
    public const DEFAULT_PIX_PAYMENTS_URL = 'https://api.sicoob.com.br/pix-pagamentos/v3';
    /** Pix Pagamentos allows 1 request per second; calls of one client are spaced by this much. */
    public const PIX_PAYMENTS_MIN_INTERVAL_US = 1_050_000;
    public const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    /** Pix end-to-end id; the ISPB part may be alphanumeric. */
    public const END_TO_END_ID_PATTERN = '/^[ED][0-9A-Z]{8}[0-9]{12}[A-Za-z0-9]{11}$/D';
    public const DEFAULT_COBRANCA_API_URL = 'https://api.sicoob.com.br/cobranca-bancaria/v3';
    /** Pix charge kinds (BACEN /cob immediate, /cobv with due date) and their read/write scopes. */
    public const CHARGE_SCOPES = ['cob' => ['cob.read', 'cob.write'], 'cobv' => ['cobv.read', 'cobv.write']];
    public const BOLETO_READ_SCOPE = 'boletos_consulta';
    public const BOLETO_CREATE_SCOPE = 'boletos_inclusao';
    public const BOLETO_CHANGE_SCOPE = 'boletos_alteracao';
    public const WEBHOOK_READ_SCOPE = 'webhooks_consulta';
    public const WEBHOOK_CREATE_SCOPE = 'webhooks_inclusao';
    private const HOSTS = ['auth.sicoob.com.br', 'api.sicoob.com.br'];

    /** @var array<string,array{token:string,until:int}> */
    private array $tokens = [];
    private string $pixBaseUrl;
    private string $pixPaymentsBaseUrl;
    private string $cobrancaBaseUrl;
    private Closure $exchange;
    private Closure $pause;
    /**
     * End of the last Pix Pagamentos call per client id, for the whole process: the core builds a
     * new reader (and client) for every provider call, so per-instance pacing would not space two
     * payments of one batch run.
     * @var array<string,int> hrtime nanoseconds
     */
    private static array $lastPaymentCalls = [];

    /**
     * @param array<string,string> $config
     * @param ?Closure $exchange Test seam; defaults to the real transport.
     * @param ?Closure(int):void $pause Test seam for the Pix Pagamentos spacing (microseconds); defaults to usleep().
     */
    public function __construct(private readonly array $config, ?Closure $exchange = null, private readonly ?Closure $clock = null,
        ?Closure $pause = null) {
        if (($config['MODE'] ?? '') !== 'production') {
            throw new InvalidArgumentException('sicoob_mode_unavailable');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,256}$/D', (string)($config['CLIENT_ID'] ?? ''))) {
            throw new InvalidArgumentException('invalid_sicoob_client_id');
        }
        $config['PIX_API_URL'] = ($config['PIX_API_URL'] ?? '') !== '' ? $config['PIX_API_URL'] : self::DEFAULT_PIX_API_URL;
        $config['PIX_PAYMENTS_URL'] = ($config['PIX_PAYMENTS_URL'] ?? '') !== '' ? $config['PIX_PAYMENTS_URL'] : self::DEFAULT_PIX_PAYMENTS_URL;
        $config['COBRANCA_API_URL'] = ($config['COBRANCA_API_URL'] ?? '') !== '' ? $config['COBRANCA_API_URL'] : self::DEFAULT_COBRANCA_API_URL;
        foreach (['AUTH_URL', 'API_BASE_URL', 'PIX_API_URL', 'PIX_PAYMENTS_URL', 'COBRANCA_API_URL'] as $key) {
            $p = parse_url((string)($config[$key] ?? ''));
            if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string)($p['host'] ?? '')), self::HOSTS, true)
                || isset($p['port']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
                throw new InvalidArgumentException('untrusted_bank_endpoint');
            }
        }
        $this->pixBaseUrl = rtrim($config['PIX_API_URL'], '/');
        $this->pixPaymentsBaseUrl = rtrim($config['PIX_PAYMENTS_URL'], '/');
        $this->cobrancaBaseUrl = rtrim($config['COBRANCA_API_URL'], '/');
        $this->exchange = $exchange ?? Closure::fromCallable(new SicoobTransport());
        $this->pause = $pause ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    /**
     * @param list<string> $headers @param array<string,string>|null $form
     * @return array<string,mixed>
     */
    private function request(string $method, string $url, array $headers, ?array $form, bool $statement, bool $payment = false): array {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string)($p['host'] ?? '')), self::HOSTS, true)) {
            throw new RuntimeException('bank_api_host_not_trusted');
        }
        $tls = array_intersect_key($this->config, array_flip(['TLS_CERT_PATH', 'TLS_KEY_PATH', 'TLS_KEY_PASSWORD_FILE']));
        $r = ($this->exchange)($method, $url, $headers, $form, $tls);
        $status = (int)($r['status'] ?? 0);
        $body = $r['body'] ?? null;
        if ($status === 0 || !is_string($body)) {
            throw new SicoobHttpFailure(0);
        }
        if ($status === 204 && $statement) {
            return ['resultado' => ['transacoes' => []]];
        }
        if ($status < 200 || $status >= 300) {
            $retry = $r['retry_after'] ?? null;
            throw new SicoobHttpFailure($status, is_string($retry) ? $retry : null, $statement,
                $payment ? SicoobHttpFailure::problemFrom($body) : null);
        }
        if ($payment && trim($body) === '') {
            // Pix Pagamentos accepts a batch with 202 and no body; callers validate what they read.
            return [];
        }
        if (trim($body) === '') {
            // A command without a body (boleto write-off answers 204). Callers that need fields fail closed on [].
            return [];
        }
        try {
            $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        if (!is_array($json)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return $json;
    }

    private function accessToken(string $scope = self::SCOPE): string {
        $cached = $this->tokens[$scope] ?? null;
        if ($cached !== null && $cached['until'] > $this->now()) {
            return $cached['token'];
        }
        $json = $this->request('POST', $this->config['AUTH_URL'], ['Content-Type: application/x-www-form-urlencoded'], [
            'grant_type' => 'client_credentials',
            'client_id' => $this->config['CLIENT_ID'],
            'scope' => $scope,
        ], false);
        $token = $json['access_token'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/[\r\n]/', $token)) {
            throw new RuntimeException('bank_token_response_invalid');
        }
        $expires = filter_var($json['expires_in'] ?? null, FILTER_VALIDATE_INT);
        $ttl = $expires !== false && $expires > 0 ? min($expires, 3600) : 60;
        $this->tokens[$scope] = ['token' => $token, 'until' => $this->now() + max(0, $ttl - 30)];
        return $token;
    }

    /** @return array<string,mixed> */
    public function statement(int $year, int $month, int $dayFrom, int $dayTo): array {
        if ($month < 1 || $month > 12 || $year < 2020 || !checkdate($month, $dayFrom, $year)
            || !checkdate($month, $dayTo, $year) || $dayFrom > $dayTo) {
            throw new InvalidArgumentException('invalid_statement_window');
        }
        $account = (string)($this->config['ACCOUNT_NUMBER'] ?? '');
        if (!preg_match('/^[0-9]+$/D', $account)) {
            throw new RuntimeException('bank_account_identity_invalid');
        }
        $url = rtrim($this->config['API_BASE_URL'], '/') . '/extrato/' . $month . '/' . $year . '?'
            . http_build_query(['diaInicial' => $dayFrom, 'diaFinal' => $dayTo, 'numeroContaCorrente' => $account]);
        $call = fn(): array => $this->request('GET', $url, [
            'Authorization: Bearer ' . $this->accessToken(),
            'client_id: ' . $this->config['CLIENT_ID'],
            'Accept: application/json',
        ], null, true);
        try {
            return $call();
        } catch (SicoobHttpFailure $e) {
            // A 401 may mean early token invalidation: one retry with a fresh token; never for 403/429/5xx.
            if ($e->status !== 401) {
                throw $e;
            }
            unset($this->tokens[self::SCOPE]);
            return $call();
        }
    }

    /** @return array<string,mixed> Current balance of the configured account (GET /saldo, read-only scope). */
    public function balance(): array {
        $account = (string)($this->config['ACCOUNT_NUMBER'] ?? '');
        if (!preg_match('/^[0-9]+$/D', $account)) {
            throw new RuntimeException('bank_account_identity_invalid');
        }
        $url = rtrim($this->config['API_BASE_URL'], '/') . '/saldo?' . http_build_query(['numeroContaCorrente' => $account]);
        $call = fn(): array => $this->request('GET', $url, [
            'Authorization: Bearer ' . $this->accessToken(),
            'client_id: ' . $this->config['CLIENT_ID'],
            'Accept: application/json',
        ], null, true);
        try {
            return $call();
        } catch (SicoobHttpFailure $e) {
            // Same single retry on 401 as statements; never for 403/429/5xx.
            if ($e->status !== 401) {
                throw $e;
            }
            unset($this->tokens[self::SCOPE]);
            return $call();
        }
    }

    /**
     * Received Pix with horario in [$start, $end) (BACEN GET /pix), all pages.
     * @return list<array<string,mixed>>
     */
    public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array {
        $utc = new DateTimeZone('UTC');
        $items = [];
        for ($page = 0; $page < self::PIX_MAX_PAGES; $page++) {
            $json = $this->pix('GET', '/pix?' . http_build_query([
                'inicio' => $start->setTimezone($utc)->format('Y-m-d\TH:i:s.v\Z'),
                'fim' => $end->setTimezone($utc)->format('Y-m-d\TH:i:s.v\Z'),
                'paginacao.paginaAtual' => $page,
                'paginacao.itensPorPagina' => 100,
            ]), null, self::PIX_READ_SCOPE);
            // An empty window may omit the list, but only next to the pagination parameters.
            $pix = $json['pix'] ?? (isset($json['parametros']) ? [] : null);
            if (!is_array($pix) || !array_is_list($pix)) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            array_push($items, ...$pix);
            $pages = $json['parametros']['paginacao']['quantidadeDePaginas'] ?? null;
            if ($pages !== null && !is_int($pages)) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            // A negative count, or zero pages that still carry items, contradicts itself.
            if ($pages !== null && ($pages < 0 || ($pages === 0 && $pix !== []))) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            // Without a page count only a short page proves the window is complete.
            if ($pages === null ? count($pix) < 100 : $page + 1 >= $pages) {
                return $items;
            }
            if ($pages === null) {
                throw new RuntimeException('bank_api_response_invalid');
            }
        }
        throw new RuntimeException('bank_pix_result_too_large');
    }

    /** @return array<string,mixed> One received Pix (BACEN GET /pix/{e2eid}). */
    public function pixByEndToEndId(string $endToEndId): array {
        return $this->pix('GET', '/pix/' . self::e2e($endToEndId), null, self::PIX_READ_SCOPE);
    }

    /**
     * Refund (BACEN PUT /pix/{e2eid}/devolucao/{id}). MOVES MONEY. The id makes it
     * idempotent: the same id never refunds twice. A failure to get the write token
     * is reported as bank_pix_refund_not_sent, because nothing reached the bank then.
     * @return array<string,mixed>
     */
    public function pixRefund(string $endToEndId, string $refundId, int $amountCents, string $description): array {
        if ($amountCents < 1 || $amountCents > 99_999_999_999 || $description === '' || mb_strlen($description) > 140) {
            throw new InvalidArgumentException('invalid_pix_refund');
        }
        try {
            $token = $this->accessToken(self::PIX_WRITE_SCOPE);
        } catch (\Throwable) {
            throw new RuntimeException('bank_pix_refund_not_sent');
        }
        $body = ['valor' => intdiv($amountCents, 100) . '.' . str_pad((string)($amountCents % 100), 2, '0', STR_PAD_LEFT),
            'descricao' => $description];
        return $this->pix('PUT', '/pix/' . self::e2e($endToEndId) . '/devolucao/' . self::refundId($refundId), $body, self::PIX_WRITE_SCOPE, $token);
    }

    /** @return array<string,mixed> One refund (BACEN GET /pix/{e2eid}/devolucao/{id}). */
    public function pixRefundStatus(string $endToEndId, string $refundId): array {
        return $this->pix('GET', '/pix/' . self::e2e($endToEndId) . '/devolucao/' . self::refundId($refundId), null, self::PIX_READ_SCOPE);
    }

    /** @return array<string,mixed> One Pix Pagamentos batch (GET /pagamentos/lotes/{idLote}); 404 when the bank has none. */
    public function pixPaymentBatch(string $batchId): array {
        return $this->pixPayments('GET', '/pagamentos/lotes/' . self::uuid($batchId), null, self::PIX_PAYMENTS_READ_SCOPE);
    }

    /**
     * Send a batch (POST /pagamentos/lotes/{idLote}). MOVES MONEY. The client-made
     * batch id makes it idempotent: the bank answers 409 to a batch id it already has.
     * A failure to get the write token is reported before anything is sent, as
     * bank_pix_payment_access_rejected when the token endpoint refused the client or
     * scope and bank_pix_payment_not_sent otherwise.
     * @param array{lote: list<array<string,mixed>>} $body
     * @return array<string,mixed> Usually empty (202 without a body).
     */
    public function sendPixPaymentBatch(string $batchId, array $body): array {
        $items = $body['lote'] ?? null;
        if (array_keys($body) !== ['lote'] || !is_array($items) || !array_is_list($items) || $items === [] || count($items) > 10) {
            throw new InvalidArgumentException('invalid_pix_payment_batch');
        }
        $path = '/pagamentos/lotes/' . self::uuid($batchId);
        return $this->pixPayments('POST', $path, $body, self::PIX_PAYMENTS_WRITE_SCOPE, $this->paymentWriteToken());
    }

    /** Write token; a failure here means nothing was sent. */
    private function paymentWriteToken(): string {
        try {
            return $this->accessToken(self::PIX_PAYMENTS_WRITE_SCOPE);
        } catch (SicoobHttpFailure $e) {
            throw new RuntimeException(in_array($e->status, [400, 401, 403], true)
                ? 'bank_pix_payment_access_rejected' : 'bank_pix_payment_not_sent');
        } catch (\Throwable) {
            throw new RuntimeException('bank_pix_payment_not_sent');
        }
    }

    /** @return array<string,mixed> One sent Pix (GET /pagamentos/pix/{endToEndId}). */
    public function pixPayment(string $endToEndId): array {
        if (!preg_match(self::END_TO_END_ID_PATTERN, $endToEndId)) {
            throw new InvalidArgumentException('invalid_pix_end_to_end_id');
        }
        return $this->pixPayments('GET', '/pagamentos/pix/' . $endToEndId, null, self::PIX_PAYMENTS_READ_SCOPE);
    }

    /** Test seam: forget the process-wide Pix Pagamentos pacing (it only ever adds waits). */
    public static function forgetPaymentPacingForTests(): void {
        self::$lastPaymentCalls = [];
    }

    private static function uuid(string $value): string {
        if (!preg_match(self::UUID_V4_PATTERN, $value)) {
            throw new InvalidArgumentException('invalid_pix_payment_batch_id');
        }
        return $value;
    }

    /**
     * Pix Pagamentos request, spaced from the previous one of this client by the
     * bank's 1 request/second limit (pacing only; a 429 is never retried here).
     * @param array<string,mixed>|null $json JSON body (POST only)
     * @return array<string,mixed>
     */
    private function pixPayments(string $method, string $path, ?array $json, string $scope, ?string $token = null): array {
        $call = function () use ($method, $path, $json, $scope, &$token): array {
            $bearer = $token ?? ($json !== null ? $this->paymentWriteToken() : $this->accessToken($scope));
            $token = null;
            $last = self::$lastPaymentCalls[$this->config['CLIENT_ID']] ?? null;
            if ($last !== null) {
                $waited = intdiv(hrtime(true) - $last, 1000);
                if ($waited < self::PIX_PAYMENTS_MIN_INTERVAL_US) {
                    ($this->pause)(self::PIX_PAYMENTS_MIN_INTERVAL_US - $waited);
                }
            }
            $headers = ['Authorization: Bearer ' . $bearer, 'client_id: ' . $this->config['CLIENT_ID'],
                'Accept: application/json'];
            if ($json !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            try {
                return $this->request($method, $this->pixPaymentsBaseUrl . $path, $headers, $json, false, true);
            } finally {
                self::$lastPaymentCalls[$this->config['CLIENT_ID']] = hrtime(true);
            }
        };
        try {
            return $call();
        } catch (SicoobHttpFailure $e) {
            // One retry on 401 with a fresh token; safe for the POST because the batch id is idempotent.
            if ($e->status !== 401) {
                throw $e;
            }
            unset($this->tokens[$scope]);
            return $call();
        }
    }

    /** @return array{pixKey:?string,boletoClientNumber:?string} charge settings provisioned beside the credential */
    public function chargeSettings(): array {
        $pix = (string)($this->config['PIX_KEY'] ?? '');
        $client = (string)($this->config['BOLETO_CLIENT_NUMBER'] ?? '');
        return ['pixKey' => $pix !== '' ? $pix : null, 'boletoClientNumber' => $client !== '' ? $client : null];
    }

    /**
     * Create a Pix charge (BACEN PUT /cob/{txid} or /cobv/{txid}). Collects money, never
     * moves it out. The txid makes it idempotent at the bank. A failure to get the write
     * token is reported as bank_charge_not_sent, because nothing reached the bank then.
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function pixChargeCreate(string $kind, string $txid, array $body): array {
        [, $write] = self::chargeScopes($kind);
        $path = '/' . $kind . '/' . self::txid($txid);
        try {
            $token = $this->accessToken($write);
        } catch (\Throwable) {
            throw new RuntimeException('bank_charge_not_sent');
        }
        return $this->pix('PUT', $path, $body, $write, $token);
    }

    /** @return array<string,mixed> One Pix charge (BACEN GET /cob/{txid} or /cobv/{txid}). */
    public function pixCharge(string $kind, string $txid): array {
        [$read] = self::chargeScopes($kind);
        return $this->pix('GET', '/' . $kind . '/' . self::txid($txid), null, $read);
    }

    /** @return array<string,mixed> Cancel an open Pix charge (BACEN PATCH status REMOVIDA_PELO_USUARIO_RECEBEDOR). */
    public function pixChargeCancel(string $kind, string $txid): array {
        [, $write] = self::chargeScopes($kind);
        return $this->pix('PATCH', '/' . $kind . '/' . self::txid($txid), ['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR'], $write);
    }

    /**
     * Register a boleto (Cobrança Bancária v3 POST /boletos). The bank has no request
     * key: a lost answer is recovered by the boleto's seuNumero (boletosByPayer).
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function boletoCreate(array $body): array {
        try {
            $token = $this->accessToken(self::BOLETO_CREATE_SCOPE);
        } catch (\Throwable) {
            throw new RuntimeException('bank_charge_not_sent');
        }
        return $this->api($this->cobrancaBaseUrl, 'POST', '/boletos', $body, self::BOLETO_CREATE_SCOPE, $token);
    }

    /** @return array<string,mixed> One boleto by its nosso número (GET /boletos). */
    public function boleto(string $clientNumber, string $nossoNumero): array {
        return $this->api($this->cobrancaBaseUrl, 'GET', '/boletos?' . http_build_query([
            'numeroCliente' => self::digits($clientNumber, 10), 'codigoModalidade' => 1,
            'nossoNumero' => self::digits($nossoNumero, 20)]), null, self::BOLETO_READ_SCOPE);
    }

    /**
     * Boletos of one payer in one situation (1 open, 2 written off, 3 paid) due in [$from, $to].
     * @return array<string,mixed>
     */
    public function boletosByPayer(string $clientNumber, string $taxId, int $situation, string $from, string $to): array {
        if (!in_array($situation, [1, 2, 3], true) || !self::isDate($from) || !self::isDate($to)
            || !preg_match('/^(?:[0-9]{11}|[0-9]{14})$/D', $taxId)) {
            throw new InvalidArgumentException('invalid_boleto_query');
        }
        return $this->api($this->cobrancaBaseUrl, 'GET', '/pagadores/' . $taxId . '/boletos?' . http_build_query([
            'numeroCliente' => self::digits($clientNumber, 10), 'codigoSituacao' => $situation,
            'dataInicio' => $from, 'dataFim' => $to]), null, self::BOLETO_READ_SCOPE);
    }

    /** @return array<string,mixed> Write off an open boleto so it can no longer be paid (POST /boletos/{n}/baixar). */
    public function boletoCancel(string $clientNumber, string $nossoNumero): array {
        return $this->api($this->cobrancaBaseUrl, 'POST', '/boletos/' . self::digits($nossoNumero, 20) . '/baixar', [
            'numeroCliente' => (int)self::digits($clientNumber, 10), 'codigoModalidade' => 1], self::BOLETO_CHANGE_SCOPE);
    }

    /** @return array<string,mixed> Boleto payment webhooks registered for the contract (GET /webhooks). */
    public function boletoWebhooks(string $clientNumber): array {
        return $this->api($this->cobrancaBaseUrl, 'GET', '/webhooks?' . http_build_query([
            'numeroCliente' => self::digits($clientNumber, 10), 'codigoTipoMovimento' => 7]), null, self::WEBHOOK_READ_SCOPE);
    }

    /** @return array<string,mixed> Register the boleto payment webhook (POST /webhooks, movement 7 = payment). */
    public function registerBoletoWebhook(string $clientNumber, string $url, string $email): array {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !isset($p['host']) || strlen($url) > 500
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('invalid_boleto_webhook');
        }
        return $this->api($this->cobrancaBaseUrl, 'POST', '/webhooks', [
            'url' => $url, 'codigoTipoMovimento' => 7, 'codigoPeriodoMovimento' => 1, 'email' => $email,
            'numeroCliente' => (int)self::digits($clientNumber, 10)], self::WEBHOOK_CREATE_SCOPE);
    }

    /** @return array{0:string,1:string} */
    private static function chargeScopes(string $kind): array {
        $scopes = self::CHARGE_SCOPES[$kind] ?? null;
        if ($scopes === null) {
            throw new InvalidArgumentException('invalid_pix_charge_kind');
        }
        return $scopes;
    }

    private static function txid(string $value): string {
        if (!preg_match('/^[A-Za-z0-9]{26,35}$/D', $value)) {
            throw new InvalidArgumentException('invalid_pix_txid');
        }
        return $value;
    }

    private static function digits(string $value, int $max): string {
        if (!preg_match('/^[0-9]{1,' . $max . '}$/D', $value)) {
            throw new InvalidArgumentException('invalid_boleto_identity');
        }
        return $value;
    }

    private static function isDate(string $value): bool {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value;
    }

    private static function e2e(string $value): string {
        if (!preg_match('/^[ED][0-9]{20}[A-Za-z0-9]{11}$/D', $value)) {
            throw new InvalidArgumentException('invalid_pix_end_to_end_id');
        }
        return $value;
    }

    private static function refundId(string $value): string {
        if (!preg_match('/^[A-Za-z0-9]{1,35}$/D', $value)) {
            throw new InvalidArgumentException('invalid_pix_refund_id');
        }
        return $value;
    }

    /**
     * @param array<string,mixed>|null $json JSON body (PUT only)
     * @return array<string,mixed>
     */
    private function pix(string $method, string $path, ?array $json, string $scope, ?string $token = null): array {
        return $this->api($this->pixBaseUrl, $method, $path, $json, $scope, $token);
    }

    /**
     * @param array<string,mixed>|null $json JSON body
     * @return array<string,mixed>
     */
    private function api(string $base, string $method, string $path, ?array $json, string $scope, ?string $token = null): array {
        $call = function () use ($base, $method, $path, $json, $scope, &$token): array {
            // The first attempt uses the token already obtained, so no token call sits between it and the request.
            $bearer = $token ?? $this->accessToken($scope);
            $token = null;
            $headers = ['Authorization: Bearer ' . $bearer, 'client_id: ' . $this->config['CLIENT_ID'],
                'Accept: application/json'];
            if ($json !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            return $this->request($method, $base . $path, $headers, $json, false);
        };
        try {
            return $call();
        } catch (SicoobHttpFailure $e) {
            // Same single retry on 401 as statements: a 401 is refused before the bank acts, and the
            // refund and Pix charge PUTs are idempotent by their ids anyway.
            if ($e->status !== 401) {
                throw $e;
            }
            unset($this->tokens[$scope]);
            return $call();
        }
    }
}
