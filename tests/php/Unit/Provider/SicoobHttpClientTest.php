<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use InvalidArgumentException;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpClient;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Controlled synthetic HTTP fixtures only: no network, no real secrets. */
final class SicoobHttpClientTest extends TestCase {
    private function config(array $over = []): array {
        return $over + [
            'MODE' => 'production', 'CLIENT_ID' => 'synthetic-client', 'ACCOUNT_NUMBER' => '12345',
            'AUTH_URL' => 'https://auth.sicoob.com.br/token', 'API_BASE_URL' => 'https://api.sicoob.com.br/conta-corrente/v4',
            'TLS_CERT_PATH' => '/nonexistent/c.pem', 'TLS_KEY_PATH' => '/nonexistent/k.pem', 'TLS_KEY_PASSWORD_FILE' => '/nonexistent/p',
        ];
    }

    /** @param list<array<string,mixed>> $script */
    private function exchange(array $script, array &$log): \Closure {
        return function (string $m, string $u, array $h, ?array $f, array $tls) use (&$script, &$log): array {
            $log[] = ['m' => $m, 'u' => $u, 'h' => $h, 'f' => $f];
            return array_shift($script) ?? ['status' => 0, 'body' => null];
        };
    }

    private const TOKEN = ['status' => 200, 'body' => '{"access_token":"synthetic-token","expires_in":300}'];
    private const OK = ['status' => 200, 'body' => '{"resultado":{"transacoes":[]}}'];

    public function testScopedReadOnlyRequests(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, self::OK, self::OK], $log));
        $this->assertSame(['resultado' => ['transacoes' => []]], $c->statement(2026, 1, 1, 31));
        $c->statement(2026, 1, 1, 31);
        $this->assertCount(3, $log, 'token is cached until expiry');
        $this->assertSame('POST', $log[0]['m']);
        $this->assertSame('cco_consulta', $log[0]['f']['scope']);
        $this->assertSame('GET', $log[1]['m']);
        $this->assertStringContainsString('numeroContaCorrente=12345', $log[1]['u']);
        $this->assertStringContainsString('/extrato/1/2026?', $log[1]['u']);
        $this->assertContains('Authorization: Bearer synthetic-token', $log[1]['h']);
    }

    public function testExpiredTokenIsRenewed(): void {
        $log = [];
        $now = 1000;
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, self::OK, self::TOKEN, self::OK], $log),
            // By reference: an arrow function would freeze $now at 1000 and the token would never expire.
            function () use (&$now): int {
                return $now;
            });
        $c->statement(2026, 1, 1, 2);
        $now = 2000;
        $c->statement(2026, 1, 1, 2);
        $this->assertCount(4, $log);
    }

    public function testSingleRetryOn401ThenFailClosed(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([
            self::TOKEN, ['status' => 401, 'body' => 'x'], self::TOKEN, ['status' => 401, 'body' => 'x'],
        ], $log));
        try {
            $c->statement(2026, 1, 1, 2);
            $this->fail('expected failure');
        } catch (SicoobHttpFailure $e) {
            $this->assertSame('bank_api_unauthorized', $e->getMessage());
        }
        $this->assertCount(4, $log);
    }

    public function testRateLimitAndTransientErrorsAreSafeAndNotRetried(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, ['status' => 429, 'body' => 'secret-body', 'retry_after' => '30']], $log));
        try {
            $c->statement(2026, 1, 1, 2);
            $this->fail('expected failure');
        } catch (SicoobHttpFailure $e) {
            $this->assertSame('bank_api_rate_limited', $e->getMessage());
            $this->assertSame(30, $e->retryDelaySeconds());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
        $this->assertCount(2, $log);
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, ['status' => 503, 'body' => 'x']], $log));
        $this->expectExceptionMessage('bank_api_temporarily_unavailable');
        $c->statement(2026, 1, 1, 2);
    }

    public function testNetworkOrTlsFailureIsStatusZero(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([], $log));
        $this->expectExceptionMessage('bank_api_network_failed');
        $c->statement(2026, 1, 1, 2);
    }

    public function testInvalidJsonAndBadTokenFailClosed(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, ['status' => 200, 'body' => '{not json']], $log));
        $this->expectExceptionMessage('bank_api_response_invalid');
        $c->statement(2026, 1, 1, 2);
    }

    public function testMissingAccessTokenFailsClosed(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([['status' => 200, 'body' => '{}']], $log));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bank_token_response_invalid');
        $c->statement(2026, 1, 1, 2);
    }

    public function testUntrustedEndpointsAndModesRejected(): void {
        foreach ([
            ['AUTH_URL' => 'http://auth.sicoob.com.br/token'],
            ['API_BASE_URL' => 'https://evil.example/v4'],
            ['API_BASE_URL' => 'https://api.sicoob.com.br:8443/v4'],
        ] as $over) {
            try {
                new SicoobHttpClient($this->config($over));
                $this->fail('expected rejection');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('untrusted_bank_endpoint', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('sicoob_mode_unavailable');
        new SicoobHttpClient($this->config(['MODE' => 'sandbox']));
    }

    public function testInvalidWindowRejectedBeforeAnyRequest(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([], $log));
        try {
            $c->statement(2026, 2, 1, 30);
            $this->fail('expected rejection');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('invalid_statement_window', $e->getMessage());
        }
        $this->assertSame([], $log);
    }
}
