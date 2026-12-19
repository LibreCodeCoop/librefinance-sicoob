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
 * (conta-corrente) and the standard Pix API (received Pix and their refunds).
 * Each scope gets its own token, so a read never carries the Pix write scope.
 */
final class SicoobHttpClient {
    public const SCOPE = 'cco_consulta';
    public const PIX_READ_SCOPE = 'pix.read';
    public const PIX_WRITE_SCOPE = 'pix.write';
    public const DEFAULT_PIX_API_URL = 'https://api.sicoob.com.br/pix/api/v2';
    /** Pages of 100 received Pix read for one window before failing closed. */
    public const PIX_MAX_PAGES = 20;
    private const HOSTS = ['auth.sicoob.com.br', 'api.sicoob.com.br'];

    /** @var array<string,array{token:string,until:int}> */
    private array $tokens = [];
    private string $pixBaseUrl;
    private Closure $exchange;

    /** @param array<string,string> $config @param ?Closure $exchange Test seam; defaults to the real transport. */
    public function __construct(private readonly array $config, ?Closure $exchange = null, private readonly ?Closure $clock = null) {
        if (($config['MODE'] ?? '') !== 'production') {
            throw new InvalidArgumentException('sicoob_mode_unavailable');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,256}$/D', (string)($config['CLIENT_ID'] ?? ''))) {
            throw new InvalidArgumentException('invalid_sicoob_client_id');
        }
        $config['PIX_API_URL'] = ($config['PIX_API_URL'] ?? '') !== '' ? $config['PIX_API_URL'] : self::DEFAULT_PIX_API_URL;
        foreach (['AUTH_URL', 'API_BASE_URL', 'PIX_API_URL'] as $key) {
            $p = parse_url((string)($config[$key] ?? ''));
            if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string)($p['host'] ?? '')), self::HOSTS, true)
                || isset($p['port']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
                throw new InvalidArgumentException('untrusted_bank_endpoint');
            }
        }
        $this->pixBaseUrl = rtrim($config['PIX_API_URL'], '/');
        $this->exchange = $exchange ?? Closure::fromCallable(new SicoobTransport());
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    /**
     * @param list<string> $headers @param array<string,string>|null $form
     * @return array<string,mixed>
     */
    private function request(string $method, string $url, array $headers, ?array $form, bool $statement): array {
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
            throw new SicoobHttpFailure($status, is_string($retry) ? $retry : null, $statement);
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
     * @param array<string,string>|null $json JSON body (PUT only)
     * @return array<string,mixed>
     */
    private function pix(string $method, string $path, ?array $json, string $scope, ?string $token = null): array {
        $call = function () use ($method, $path, $json, $scope, &$token): array {
            // The first attempt uses the token already obtained, so no token call sits between it and the request.
            $bearer = $token ?? $this->accessToken($scope);
            $token = null;
            $headers = ['Authorization: Bearer ' . $bearer, 'client_id: ' . $this->config['CLIENT_ID'],
                'Accept: application/json'];
            if ($json !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            return $this->request($method, $this->pixBaseUrl . $path, $headers, $json, false);
        };
        try {
            return $call();
        } catch (SicoobHttpFailure $e) {
            // Same single retry on 401 as statements; safe for the refund PUT because its id is idempotent.
            if ($e->status !== 401) {
                throw $e;
            }
            unset($this->tokens[$scope]);
            return $call();
        }
    }
}
