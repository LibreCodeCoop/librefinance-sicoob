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

    public function testBalanceIsAReadOnlyGetWithTheStatementScope(): void {
        $log = [];
        $answer = ['status' => 200, 'body' => '{"mensagens":[],"resultado":{"saldo":"10.00","saldoLimite":"0.00","saldoBloqueado":"0.00"}}'];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, $answer], $log));
        $this->assertSame('10.00', $c->balance()['resultado']['saldo']);
        $this->assertSame('cco_consulta', $log[0]['f']['scope']);
        $this->assertSame('GET', $log[1]['m']);
        $this->assertSame('https://api.sicoob.com.br/conta-corrente/v4/saldo?numeroContaCorrente=12345', $log[1]['u']);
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

    private const E2E = 'E12345678202612191158ABCDEFGHIJK';

    public function testPixReadsUseTheirOwnReadScopeAndAllPages(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([
            self::TOKEN,
            ['status' => 200, 'body' => '{"parametros":{"paginacao":{"paginaAtual":0,"quantidadeDePaginas":2}},"pix":[{"endToEndId":"A"}]}'],
            ['status' => 200, 'body' => '{"parametros":{"paginacao":{"paginaAtual":1,"quantidadeDePaginas":2}},"pix":[{"endToEndId":"B"}]}'],
        ], $log));
        $items = $c->pixReceived(new \DateTimeImmutable('2026-12-19T00:00:00-03:00'), new \DateTimeImmutable('2026-12-20T00:00:00-03:00'));
        $this->assertSame(['A', 'B'], array_column($items, 'endToEndId'));
        $this->assertSame('pix.read', $log[0]['f']['scope']);
        $this->assertStringStartsWith('https://api.sicoob.com.br/pix/api/v2/pix?', $log[1]['u']);
        $this->assertStringContainsString('inicio=2026-12-19T03%3A00%3A00.000Z', $log[1]['u']);
        $this->assertStringContainsString('paginacao.paginaAtual=1', $log[2]['u']);
        $this->assertCount(3, $log, 'one token for both pages');
    }

    public function testPixRefundIsAnIdempotentPutWithTheWriteScope(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([
            ['status' => 200, 'body' => '{"access_token":"write-token","expires_in":300}'],
            ['status' => 201, 'body' => '{"id":"LF1","valor":"10.05","status":"EM_PROCESSAMENTO"}'],
        ], $log));
        $this->assertSame('LF1', $c->pixRefund(self::E2E, 'LF1', 1005, 'Devolução')['id']);
        $this->assertSame('pix.write', $log[0]['f']['scope']);
        $this->assertSame('PUT', $log[1]['m']);
        $this->assertSame('https://api.sicoob.com.br/pix/api/v2/pix/' . self::E2E . '/devolucao/LF1', $log[1]['u']);
        $this->assertSame(['valor' => '10.05', 'descricao' => 'Devolução'], $log[1]['f']);
        $this->assertContains('Content-Type: application/json', $log[1]['h']);
        $this->assertContains('Authorization: Bearer write-token', $log[1]['h']);
    }

    public function testPixRefundWithoutWriteTokenIsNotSent(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([['status' => 400, 'body' => '{}']], $log));
        try {
            $c->pixRefund(self::E2E, 'LF1', 1, 'x');
            $this->fail('expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame('bank_pix_refund_not_sent', $e->getMessage());
        }
        $this->assertCount(1, $log, 'only the token request');
    }

    public function testPixRejectsBadIdsAndForeignPixHost(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([], $log));
        foreach ([fn () => $c->pixByEndToEndId('E1/../x'), fn () => $c->pixRefundStatus(self::E2E, 'a/b'),
            fn () => $c->pixRefund(self::E2E, 'LF1', 0, 'x')] as $call) {
            try {
                $call();
                $this->fail('accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['https://pix.example.com/v2', 'https://api.sicoob.com.br/pix/api/v2?x=1', 'https://api.sicoob.com.br/pix/api/v2#f'] as $url) {
            try {
                new SicoobHttpClient($this->config(['PIX_API_URL' => $url]), $this->exchange([], $log));
                $this->fail('accepted ' . $url);
            } catch (InvalidArgumentException $e) {
                $this->assertSame('untrusted_bank_endpoint', $e->getMessage());
            }
        }
    }

    public function testPixListWithoutPageCountFailsClosedWhenThePageIsFull(): void {
        $log = [];
        $full = json_encode(['parametros' => ['paginacao' => ['paginaAtual' => 0]], 'pix' => array_fill(0, 100, ['endToEndId' => 'A'])]);
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, ['status' => 200, 'body' => $full]], $log));
        $this->expectExceptionObject(new RuntimeException('bank_api_response_invalid'));
        $c->pixReceived(new \DateTimeImmutable('2026-12-19T00:00:00Z'), new \DateTimeImmutable('2026-12-20T00:00:00Z'));
    }

    public function testPixContradictoryPageCountFailsClosed(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN,
            ['status' => 200, 'body' => '{"parametros":{"paginacao":{"quantidadeDePaginas":0}},"pix":[]}'],
            ['status' => 200, 'body' => '{"parametros":{"paginacao":{"quantidadeDePaginas":0}},"pix":[{"endToEndId":"A"}]}']], $log));
        $this->assertSame([], $c->pixReceived(new \DateTimeImmutable('2026-12-19T00:00:00Z'), new \DateTimeImmutable('2026-12-20T00:00:00Z')));
        $this->expectExceptionObject(new RuntimeException('bank_api_response_invalid'));
        $c->pixReceived(new \DateTimeImmutable('2026-12-19T00:00:00Z'), new \DateTimeImmutable('2026-12-20T00:00:00Z'));
    }

    public function testPixEmptyWindowAndMissingList(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN,
            ['status' => 200, 'body' => '{"parametros":{"paginacao":{"paginaAtual":0}}}'],
            ['status' => 200, 'body' => '{"something":"else"}']], $log));
        $this->assertSame([], $c->pixReceived(new \DateTimeImmutable('2026-12-19T00:00:00Z'), new \DateTimeImmutable('2026-12-20T00:00:00Z')));
        $this->expectExceptionObject(new RuntimeException('bank_api_response_invalid'));
        $c->pixReceived(new \DateTimeImmutable('2026-12-19T00:00:00Z'), new \DateTimeImmutable('2026-12-20T00:00:00Z'));
    }

    public function testRefundPutUsesTheTokenAlreadyObtained(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([
            ['status' => 200, 'body' => '{"access_token":"short","expires_in":10}'],
            ['status' => 201, 'body' => '{"id":"LF1","valor":"0.01","status":"EM_PROCESSAMENTO"}'],
        ], $log));
        $c->pixRefund(self::E2E, 'LF1', 1, 'x');
        $this->assertCount(2, $log, 'no second token call before the PUT');
        $this->assertContains('Authorization: Bearer short', $log[1]['h']);
    }

    public function testPixChargeIsAPutWithItsKindWriteScope(): void {
        $log = [];
        $answer = ['status' => 201, 'body' => '{"txid":"LFabcdefghijklmnopqrstuvwxyz1234","status":"ATIVA"}'];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, $answer, self::TOKEN, $answer], $log));
        $c->pixChargeCreate('cob', 'LFabcdefghijklmnopqrstuvwxyz1234', ['valor' => ['original' => '1.00']]);
        $this->assertSame('cob.write', $log[0]['f']['scope']);
        $this->assertSame('PUT', $log[1]['m']);
        $this->assertSame('https://api.sicoob.com.br/pix/api/v2/cob/LFabcdefghijklmnopqrstuvwxyz1234', $log[1]['u']);
        $this->assertSame(['valor' => ['original' => '1.00']], $log[1]['f']);
        $this->assertContains('Content-Type: application/json', $log[1]['h']);
        $c->pixCharge('cobv', 'LFabcdefghijklmnopqrstuvwxyz1234');
        $this->assertSame('cobv.read', $log[2]['f']['scope']);
        $this->assertSame('GET', $log[3]['m']);
    }

    public function testPixChargeWithoutWriteTokenIsNotSentAndBadIdsAreRefused(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([['status' => 401, 'body' => '{}']], $log));
        try {
            $c->pixChargeCreate('cob', 'LFabcdefghijklmnopqrstuvwxyz1234', []);
            $this->fail('sent without token');
        } catch (RuntimeException $e) {
            $this->assertSame('bank_charge_not_sent', $e->getMessage());
        }
        $this->assertCount(1, $log);
        foreach ([['cobx', 'LFabcdefghijklmnopqrstuvwxyz1234'], ['cob', 'short'], ['cob', '../pix/abcdefghijklmnopqrstuvwxyz']] as [$kind, $txid]) {
            try {
                $c->pixCharge($kind, $txid);
                $this->fail('accepted ' . $kind . ' ' . $txid);
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertCount(1, $log, 'nothing else was sent');
    }

    public function testBoletoCallsUseTheCobrancaApiAndTheirScopes(): void {
        $log = [];
        $created = ['status' => 200, 'body' => '{"resultado":{"nossoNumero":987}}'];
        $noBody = ['status' => 204, 'body' => ''];
        $list = ['status' => 200, 'body' => '{"resultado":[]}'];
        $c = new SicoobHttpClient($this->config(), $this->exchange([self::TOKEN, $created, self::TOKEN, $noBody, self::TOKEN, $list], $log));
        $this->assertSame(987, $c->boletoCreate(['seuNumero' => 'LF1'])['resultado']['nossoNumero']);
        $this->assertSame('boletos_inclusao', $log[0]['f']['scope']);
        $this->assertSame(['POST', 'https://api.sicoob.com.br/cobranca-bancaria/v3/boletos'], [$log[1]['m'], $log[1]['u']]);
        $this->assertSame([], $c->boletoCancel('123456', '987'), 'a write-off without body is accepted');
        $this->assertSame('boletos_alteracao', $log[2]['f']['scope']);
        $this->assertSame('https://api.sicoob.com.br/cobranca-bancaria/v3/boletos/987/baixar', $log[3]['u']);
        $this->assertSame(['numeroCliente' => 123456, 'codigoModalidade' => 1], $log[3]['f']);
        $c->boletosByPayer('123456', '11144477735', 3, '2027-01-20', '2027-01-20');
        $this->assertSame('boletos_consulta', $log[4]['f']['scope']);
        $this->assertSame('https://api.sicoob.com.br/cobranca-bancaria/v3/pagadores/11144477735/boletos?numeroCliente=123456'
            . '&codigoSituacao=3&dataInicio=2027-01-20&dataFim=2027-01-20', $log[5]['u']);
    }

    public function testBoletoQueriesRejectBadInputBeforeSending(): void {
        $log = [];
        $c = new SicoobHttpClient($this->config(), $this->exchange([], $log));
        foreach ([fn () => $c->boleto('12a', '1'), fn () => $c->boleto('1', '1/2'),
            fn () => $c->boletosByPayer('1', '123', 1, '2027-01-01', '2027-01-02'),
            fn () => $c->boletosByPayer('1', '11144477735', 4, '2027-01-01', '2027-01-02'),
            fn () => $c->registerBoletoWebhook('1', 'http://example.test/hook', 'ops@example.test')] as $call) {
            try {
                $call();
                $this->fail('accepted bad input');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame([], $log);
    }

    public function testChargeSettingsAndCobrancaHost(): void {
        $c = new SicoobHttpClient($this->config(['PIX_KEY' => 'key@example.test', 'BOLETO_CLIENT_NUMBER' => '123']));
        $this->assertSame(['pixKey' => 'key@example.test', 'boletoClientNumber' => '123'], $c->chargeSettings());
        $this->assertSame(['pixKey' => null, 'boletoClientNumber' => null], (new SicoobHttpClient($this->config()))->chargeSettings());
        $this->expectExceptionMessage('untrusted_bank_endpoint');
        new SicoobHttpClient($this->config(['COBRANCA_API_URL' => 'https://example.test/cobranca-bancaria/v3']));
    }
}
