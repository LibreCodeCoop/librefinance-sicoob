<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpClient;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure;
use OCA\LibreFinanceSicoob\Provider\SicoobPaymentOrigin;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Pix Pagamentos HTTP shape, origin and bank problems. Synthetic fixtures only: no network. */
final class SicoobPixPaymentsHttpTest extends TestCase {
    private const BATCH = '2f1c3a4b-5d6e-4f70-8a9b-0c1d2e3f4a5b';
    private const E2E = 'E00000000202612191200abcdefghijk';
    private const TOKEN = ['status' => 200, 'body' => '{"access_token":"synthetic-token","expires_in":300}'];
    private const BODY = ['lote' => [['idItem' => '3f1c3a4b-5d6e-4f70-8a9b-0c1d2e3f4a5b', 'valor' => '0,01', 'meioIniciacao' => 'CHAVE']]];

    protected function setUp(): void {
        SicoobHttpClient::forgetPaymentPacingForTests();
    }

    private function config(array $over = []): array {
        return $over + [
            'MODE' => 'production', 'CLIENT_ID' => 'synthetic-client', 'ACCOUNT_NUMBER' => '12345',
            'AUTH_URL' => 'https://auth.sicoob.com.br/token', 'API_BASE_URL' => 'https://api.sicoob.com.br/conta-corrente/v4',
            'TLS_CERT_PATH' => '/nonexistent/c.pem', 'TLS_KEY_PATH' => '/nonexistent/k.pem', 'TLS_KEY_PASSWORD_FILE' => '/nonexistent/p',
        ];
    }

    /** @param list<array<string,mixed>> $script @param list<int> $pauses */
    private function client(array $script, array &$log, array &$pauses = [], array $config = []): SicoobHttpClient {
        $exchange = function (string $m, string $u, array $h, ?array $f, array $tls) use (&$script, &$log): array {
            $log[] = ['m' => $m, 'u' => $u, 'h' => $h, 'f' => $f];
            return array_shift($script) ?? ['status' => 0, 'body' => null];
        };
        return new SicoobHttpClient($this->config($config), $exchange, null, function (int $us) use (&$pauses): void {
            $pauses[] = $us;
        });
    }

    public function testSendIsAScopedJsonPostToTheV3Batch(): void {
        $log = [];
        $c = $this->client([self::TOKEN, ['status' => 202, 'body' => '']], $log);
        $this->assertSame([], $c->sendPixPaymentBatch(self::BATCH, self::BODY));
        $this->assertSame('pixpagamentos_escrita', $log[0]['f']['scope']);
        $this->assertSame('POST', $log[1]['m']);
        $this->assertSame('https://api.sicoob.com.br/pix-pagamentos/v3/pagamentos/lotes/' . self::BATCH, $log[1]['u']);
        $this->assertSame(self::BODY, $log[1]['f']);
        $this->assertContains('Content-Type: application/json', $log[1]['h']);
        $this->assertContains('client_id: synthetic-client', $log[1]['h']);
        $this->assertContains('Authorization: Bearer synthetic-token', $log[1]['h']);
    }

    public function testReadsUseTheQueryScopeAndAreSpaced(): void {
        $log = [];
        $pauses = [];
        $c = $this->client([self::TOKEN, ['status' => 200, 'body' => '{"situacao":"PROCESSADO","lote":[]}'],
            ['status' => 200, 'body' => '{"estado":"FINALIZADO"}']], $log, $pauses);
        $this->assertSame('PROCESSADO', $c->pixPaymentBatch(self::BATCH)['situacao']);
        $this->assertSame('FINALIZADO', $c->pixPayment(self::E2E)['estado']);
        $this->assertSame('pixpagamentos_consulta', $log[0]['f']['scope']);
        $this->assertSame(['GET', 'GET'], [$log[1]['m'], $log[2]['m']]);
        $this->assertStringEndsWith('/pix-pagamentos/v3/pagamentos/lotes/' . self::BATCH, $log[1]['u']);
        $this->assertStringEndsWith('/pix-pagamentos/v3/pagamentos/pix/' . self::E2E, $log[2]['u']);
        $this->assertCount(3, $log, 'one token for both reads');
        $this->assertCount(1, $pauses, 'the second call waits for the 1 request/second limit');
        $this->assertGreaterThan(0, $pauses[0]);
        $this->assertLessThanOrEqual(SicoobHttpClient::PIX_PAYMENTS_MIN_INTERVAL_US, $pauses[0]);
    }

    public function testSpacingHoldsAcrossClientsOfOneApplication(): void {
        // The core builds a new reader for every provider call: two payments of one run use two clients.
        $log = [];
        $pauses = [];
        $this->client([self::TOKEN, ['status' => 202, 'body' => '']], $log, $pauses)->sendPixPaymentBatch(self::BATCH, self::BODY);
        $this->assertSame([], $pauses);
        try {
            $this->client([self::TOKEN, ['status' => 404, 'body' => '']], $log, $pauses)->pixPaymentBatch(self::BATCH);
        } catch (SicoobHttpFailure) {
        }
        $this->assertCount(1, $pauses, 'a new client of the same application still waits');
        $other = [];
        try {
            $this->client([self::TOKEN, ['status' => 404, 'body' => '']], $log, $other, ['CLIENT_ID' => 'other-client'])
                ->pixPaymentBatch(self::BATCH);
        } catch (SicoobHttpFailure) {
        }
        $this->assertSame([], $other, 'another application has its own limit');
    }

    public function testConfiguredBaseUrlMustBeSicoob(): void {
        $log = [];
        $pauses = [];
        $c = $this->client([self::TOKEN, ['status' => 404, 'body' => '']], $log, $pauses,
            ['PIX_PAYMENTS_URL' => 'https://api.sicoob.com.br/pix-pagamentos/v4/']);
        try {
            $c->pixPaymentBatch(self::BATCH);
            $this->fail('expected 404');
        } catch (SicoobHttpFailure $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertSame('https://api.sicoob.com.br/pix-pagamentos/v4/pagamentos/lotes/' . self::BATCH, $log[1]['u']);
        $this->expectExceptionObject(new InvalidArgumentException('untrusted_bank_endpoint'));
        $this->client([], $log, $pauses, ['PIX_PAYMENTS_URL' => 'https://pix.example.org/pix-pagamentos/v3']);
    }

    public function testInvalidIdsAndBodiesAreNeverSent(): void {
        $log = [];
        $c = $this->client([self::TOKEN], $log);
        foreach ([fn () => $c->pixPaymentBatch('not-a-uuid'), fn () => $c->sendPixPaymentBatch('2F1C3A4B-5D6E-4F70-8A9B-0C1D2E3F4A5B', self::BODY),
            fn () => $c->sendPixPaymentBatch(self::BATCH, ['lote' => []]),
            fn () => $c->sendPixPaymentBatch(self::BATCH, ['lote' => array_fill(0, 11, self::BODY['lote'][0])]),
            fn () => $c->pixPayment('E1')] as $call) {
            try {
                $call();
                $this->fail('accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $log);
    }

    public function testWriteTokenFailureMeansNothingWasSent(): void {
        $log = [];
        $c = $this->client([['status' => 400, 'body' => '{"error":"invalid_scope"}']], $log);
        $this->expectExceptionObject(new RuntimeException('bank_pix_payment_access_rejected'));
        try {
            $c->sendPixPaymentBatch(self::BATCH, self::BODY);
        } finally {
            $this->assertCount(1, $log);
        }
    }

    public function testWriteTokenNetworkFailureIsNotSent(): void {
        $log = [];
        $this->expectExceptionObject(new RuntimeException('bank_pix_payment_not_sent'));
        $this->client([], $log)->sendPixPaymentBatch(self::BATCH, self::BODY);
    }

    public function testRejectionKeepsOnlyTheProblemSummary(): void {
        $log = [];
        $problem = '{"type":"https://pix.bcb.gov.br/api/v2/error/RequisicaoInvalida","title":"Requisição inválida","status":400,'
            . '"detail":"A requisição possui campos inválidos.","violacoes":[{"razao":"Formato inválido","propriedade":"lote[0].valor","valor":"0.01"}]}';
        $c = $this->client([self::TOKEN, ['status' => 400, 'body' => $problem]], $log);
        try {
            $c->sendPixPaymentBatch(self::BATCH, self::BODY);
            $this->fail('expected 400');
        } catch (SicoobHttpFailure $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('A requisição possui campos inválidos. (lote[0].valor: Formato inválido)', $e->problem);
            $this->assertSame('bank_api_request_failed', $e->getMessage());
        }
    }

    public function testUnauthorizedIsRetriedOnceWithTheSameBatch(): void {
        $log = [];
        $c = $this->client([self::TOKEN, ['status' => 401, 'body' => ''], self::TOKEN, ['status' => 202, 'body' => '']], $log);
        $this->assertSame([], $c->sendPixPaymentBatch(self::BATCH, self::BODY));
        $this->assertSame(['POST', 'POST', 'POST', 'POST'], array_column($log, 'm'));
        $this->assertSame($log[1]['u'], $log[3]['u']);
        $this->assertSame($log[1]['f'], $log[3]['f']);
    }

    public function testStatementsAndPixCallsKeepNoProblemText(): void {
        $log = [];
        $c = $this->client([self::TOKEN, ['status' => 400, 'body' => '{"detail":"x"}']], $log);
        try {
            $c->pixByEndToEndId('E12345678202612191158ABCDEFGHIJK');
            $this->fail('expected 400');
        } catch (SicoobHttpFailure $e) {
            $this->assertNull($e->problem);
        }
    }

    public function testProblemParsing(): void {
        $this->assertSame('Not found', SicoobHttpFailure::problemFrom('{"type":"x","title":"Not found","status":404}'));
        $this->assertSame('valor: zero', SicoobHttpFailure::problemFrom('{"violacoes":[{"razao":"zero","propriedade":"valor","valor":"0,00"}]}'));
        $this->assertNull(SicoobHttpFailure::problemFrom('<html>gateway</html>'));
        $this->assertNull(SicoobHttpFailure::problemFrom(''));
        $this->assertNull(SicoobHttpFailure::problemFrom('[1,2]'));
        $this->assertSame('a b', SicoobHttpFailure::problemFrom("{\"detail\":\"a\\n\\u0000b\"}"));
        $this->assertSame(255, mb_strlen((string)SicoobHttpFailure::problemFrom(json_encode(['detail' => str_repeat('é', 400)]))));
        $this->assertStringNotContainsString('segredo', (string)SicoobHttpFailure::problemFrom(
            '{"detail":"d","violacoes":[{"razao":"r","propriedade":"p","valor":"segredo"}]}'));
    }

    public function testOrigin(): void {
        $json = '{"ispb":"00000000","branch":"1234","accountType":"checking","holderTaxId":"11222333000181","holderName":"Cooperativa Sintética"}';
        $this->assertSame(['cpfCnpj' => '11222333000181', 'nome' => 'Cooperativa Sintética', 'ispb' => '00000000', 'conta' => '12345',
            'agencia' => '1234', 'tipo' => 'CORRENTE'], SicoobPaymentOrigin::fromJson($json, '12345'));
        $this->assertSame(['cpfCnpj' => '11222333000181', 'ispb' => '0000000A', 'conta' => '1', 'agencia' => '1', 'tipo' => 'POUPANCA'],
            SicoobPaymentOrigin::fromJson('{"ispb":"0000000A","branch":"1","accountType":"savings","holderTaxId":"11222333000181"}', '1'));
        foreach (['', '[]', 'null', '{"ispb":"00000000"}',
            '{"ispb":"0000000","branch":"1","accountType":"checking","holderTaxId":"11222333000181"}',
            '{"ispb":"00000000","branch":"12345","accountType":"checking","holderTaxId":"11222333000181"}',
            '{"ispb":"00000000","branch":"1","accountType":"CORRENTE","holderTaxId":"11222333000181"}',
            '{"ispb":"00000000","branch":"1","accountType":"checking","holderTaxId":"11.222.333/0001-81"}',
            '{"ispb":"00000000","branch":"1","accountType":"checking","holderTaxId":"11222333000181","holderName":"ACME Ltda."}',
            '{"ispb":"00000000","branch":"1","accountType":"checking","holderTaxId":"11222333000181","account":"999"}',
            '{"ispb":"00000000","branch":1,"accountType":"checking","holderTaxId":"11222333000181"}'] as $bad) {
            try {
                SicoobPaymentOrigin::fromJson($bad, '12345');
                $this->fail('accepted ' . $bad);
            } catch (DomainException $e) {
                $this->assertSame('bank_payment_origin_invalid', $e->getMessage());
            }
        }
        $this->expectExceptionObject(new DomainException('bank_payment_origin_invalid'));
        SicoobPaymentOrigin::fromJson('{"ispb":"00000000","branch":"1","accountType":"checking","holderTaxId":"11222333000181"}', '');
    }
}
