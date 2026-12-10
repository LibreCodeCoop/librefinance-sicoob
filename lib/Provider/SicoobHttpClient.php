<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobHttpClient.php (AGPL-3.0-or-later). Sandbox token-file
 * mode and the Pix endpoint of the reference are intentionally not carried over.
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/** Read-only OAuth2 client-credentials + mTLS statement client (production hosts only). */
final class SicoobHttpClient {
    public const SCOPE = 'cco_consulta';
    private const HOSTS = ['auth.sicoob.com.br', 'api.sicoob.com.br'];

    /** @var array{token:string,until:int}|null */
    private ?array $token = null;
    private Closure $exchange;

    /** @param array<string,string> $config @param ?Closure $exchange Test seam; defaults to the real transport. */
    public function __construct(private readonly array $config, ?Closure $exchange = null, private readonly ?Closure $clock = null) {
        if (($config['MODE'] ?? '') !== 'production') {
            throw new InvalidArgumentException('sicoob_mode_unavailable');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,256}$/D', (string)($config['CLIENT_ID'] ?? ''))) {
            throw new InvalidArgumentException('invalid_sicoob_client_id');
        }
        foreach (['AUTH_URL', 'API_BASE_URL'] as $key) {
            $p = parse_url((string)($config[$key] ?? ''));
            if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string)($p['host'] ?? '')), self::HOSTS, true)
                || isset($p['port']) || isset($p['user']) || isset($p['pass'])) {
                throw new InvalidArgumentException('untrusted_bank_endpoint');
            }
        }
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

    private function accessToken(): string {
        if ($this->token !== null && $this->token['until'] > $this->now()) {
            return $this->token['token'];
        }
        $json = $this->request('POST', $this->config['AUTH_URL'], ['Content-Type: application/x-www-form-urlencoded'], [
            'grant_type' => 'client_credentials',
            'client_id' => $this->config['CLIENT_ID'],
            'scope' => self::SCOPE,
        ], false);
        $token = $json['access_token'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/[\r\n]/', $token)) {
            throw new RuntimeException('bank_token_response_invalid');
        }
        $expires = filter_var($json['expires_in'] ?? null, FILTER_VALIDATE_INT);
        $ttl = $expires !== false && $expires > 0 ? min($expires, 3600) : 60;
        $this->token = ['token' => $token, 'until' => $this->now() + max(0, $ttl - 30)];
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
            $this->token = null;
            return $call();
        }
    }
}
