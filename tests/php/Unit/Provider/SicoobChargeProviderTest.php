<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeReader;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Synthetic payloads only: no network, no real charges, payers or secrets. */
final class SicoobChargeProviderTest extends TestCase {
    private const TXID = 'LFabcdefghijklmnopqrstuvwxyz1234';
    private const REF = 'LFabcdefghijklmnop';
    private const NOW = 1_800_000_000;
    private const LINE = '75691234012345678901234567890123456789012345678';
    private const BAR = '75691234567890123456789012345678901234567890';

    protected function setUp(): void {
        if (!interface_exists(ChargeProviderInterface::class) || !interface_exists(BalanceProviderInterface::class)) {
            $this->markTestSkipped('LibreFinance core with the charge and balance capabilities is not loaded.');
        }
    }

    private function ctx(?string $ref = '12345'): BankConnectionContext {
        return new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7', $ref);
    }

    private function payer(?string $taxId = '11144477735', ?string $district = 'Centro'): ChargePayer {
        return new ChargePayer('Synthetic Payer', $taxId, 'payer@example.test', 'Rua Teste, 10', $district,
            'Rio de Janeiro', 'rj', '20000-000');
    }

    private function request(string $method = 'pix', ?string $dueOn = null, ?ChargePayer $payer = null): ChargeRequest {
        return new ChargeRequest($method, self::TXID, self::REF, 1234, $dueOn, 3600, 'Fatura 42', $payer ?? $this->payer(), '2026-12-19');
    }

    /** @param array<string,\Closure> $answers */
    private function provider(array $answers, array &$log, array $settings = ['pixKey' => '00000000-0000-4000-8000-000000000001',
        'boletoClientNumber' => '123456'], ?BankConnectionContext $bound = null): SicoobChargeProvider {
        $reader = new class($bound ?? $this->ctx(), $answers, $settings, $log) implements SicoobChargeReader {
            public function __construct(private BankConnectionContext $b, private array $a, private array $s, private array &$log) {
            }
            public function boundContext(): BankConnectionContext {
                return $this->b;
            }
            public function chargeSettings(): array {
                return $this->s;
            }
            private function call(string $name, array $args): array {
                $this->log[] = [$name, $args];
                if (!isset($this->a[$name])) {
                    throw new \LogicException('unexpected ' . $name);
                }
                return ($this->a[$name])(...$args);
            }
            public function pixChargeCreate(string $kind, string $txid, array $body): array {
                return $this->call(__FUNCTION__, [$kind, $txid, $body]);
            }
            public function pixCharge(string $kind, string $txid): array {
                return $this->call(__FUNCTION__, [$kind, $txid]);
            }
            public function pixChargeCancel(string $kind, string $txid): array {
                return $this->call(__FUNCTION__, [$kind, $txid]);
            }
            public function boletoCreate(array $body): array {
                return $this->call(__FUNCTION__, [$body]);
            }
            public function boleto(string $clientNumber, string $nossoNumero): array {
                return $this->call(__FUNCTION__, [$clientNumber, $nossoNumero]);
            }
            public function boletosByPayer(string $clientNumber, string $taxId, int $situation, string $from, string $to): array {
                return $this->call(__FUNCTION__, [$clientNumber, $taxId, $situation, $from, $to]);
            }
            public function boletoCancel(string $clientNumber, string $nossoNumero): array {
                return $this->call(__FUNCTION__, [$clientNumber, $nossoNumero]);
            }
        };
        $resolver = static fn (BankConnectionContext $c): object => $reader;
        $balance = new SicoobBalanceProvider(new SicoobPixProvider(new SicoobProvider($resolver, true), $resolver), $resolver);
        return new SicoobChargeProvider($balance, $resolver, static fn (): int => self::NOW);
    }

    private static function cob(string $status, array $extra = []): array {
        return $extra + ['txid' => self::TXID, 'status' => $status, 'valor' => ['original' => '12.34'],
            'calendario' => ['criacao' => '2027-01-15T08:00:00Z', 'expiracao' => 3600], 'pixCopiaECola' => '00020101021226SYNTHETIC'];
    }

    public function testMethodsFollowTheProvisionedSettings(): void {
        $this->assertSame(['pix', 'boleto'], SicoobChargeProvider::methodsFrom(['pixKey' => 'k', 'boletoClientNumber' => '1']));
        $this->assertSame(['boleto'], SicoobChargeProvider::methodsFrom(['pixKey' => null, 'boletoClientNumber' => '1']));
        $this->assertSame([], SicoobChargeProvider::methodsFrom(['pixKey' => null, 'boletoClientNumber' => null]));
        $log = [];
        $this->assertSame(['pix'], $this->provider([], $log, ['pixKey' => 'k', 'boletoClientNumber' => null])->chargeMethods($this->ctx()));
    }

    public function testImmediatePixBody(): void {
        $body = SicoobChargeProvider::pixBody($this->request(), 'key');
        $this->assertSame(['expiracao' => 3600], $body['calendario']);
        $this->assertSame(['cpf' => '11144477735', 'nome' => 'Synthetic Payer'], $body['devedor']);
        $this->assertSame(['original' => '12.34'], $body['valor']);
        $this->assertSame('key', $body['chave']);
        $this->assertSame('Fatura 42', $body['solicitacaoPagador']);
        $this->assertArrayNotHasKey('devedor', SicoobChargeProvider::pixBody($this->request('pix', null, $this->payer(null)), 'key'));
    }

    public function testPixWithDueDateIsACobvAndNeedsTheDebtor(): void {
        $request = $this->request('pix', '2027-01-20', $this->payer('11222333000181'));
        $this->assertSame('cobv', SicoobChargeProvider::pixKind($request));
        $body = SicoobChargeProvider::pixBody($request, 'key');
        $this->assertSame(['dataDeVencimento' => '2027-01-20', 'validadeAposVencimento' => 30], $body['calendario']);
        $this->assertSame('11222333000181', $body['devedor']['cnpj']);
        $this->expectExceptionMessage('charge_payer_invalid');
        SicoobChargeProvider::pixBody($this->request('pix', '2027-01-20', $this->payer(null)), 'key');
    }

    public function testPixChargeStates(): void {
        $open = SicoobChargeProvider::pixChargeFrom(self::cob('ATIVA'), $this->request(), self::NOW);
        $this->assertSame([ProviderCharge::OPEN, 1234, '00020101021226SYNTHETIC'], [$open->status, $open->amountCents, $open->pixCopyPaste]);
        $brcode = self::cob('ATIVA', ['brcode' => '00020101BRCODE']);
        unset($brcode['pixCopiaECola']);
        $this->assertSame('00020101BRCODE', SicoobChargeProvider::pixChargeFrom($brcode, $this->request(), self::NOW)->pixCopyPaste);
        $expired = self::cob('ATIVA', ['calendario' => ['criacao' => '2020-01-01T00:00:00Z', 'expiracao' => 60]]);
        $this->assertSame(ProviderCharge::EXPIRED, SicoobChargeProvider::pixChargeFrom($expired, $this->request(), self::NOW)->status);
        $paid = SicoobChargeProvider::pixChargeFrom(self::cob('CONCLUIDA', ['pix' => [
            ['endToEndId' => 'E12345678202701151000abcdefghijk', 'valor' => '12.34', 'horario' => '2027-01-15T10:00:00Z'],
        ]]), $this->request(), self::NOW);
        $this->assertSame([ProviderCharge::PAID, 1234, 'E12345678202701151000abcdefghijk'], [$paid->status, $paid->paidCents, $paid->paymentRef]);
        $this->assertSame(strtotime('2027-01-15T10:00:00Z'), $paid->paidAt);
        $this->assertSame(ProviderCharge::CANCELLED,
            SicoobChargeProvider::pixChargeFrom(self::cob('REMOVIDA_PELO_USUARIO_RECEBEDOR'), $this->request(), self::NOW)->status);
    }

    public function testPixChargeAnswersThatDoNotMatchFailClosed(): void {
        foreach ([self::cob('ATIVA', ['txid' => 'LFsomeotherchargeidentity12345']), self::cob('UNKNOWN'), self::cob('CONCLUIDA'),
            self::cob('ATIVA', ['valor' => ['original' => 12.34]])] as $payload) {
            try {
                SicoobChargeProvider::pixChargeFrom($payload, $this->request(), self::NOW);
                $this->fail('accepted an unexpected payload');
            } catch (RuntimeException $e) {
                $this->assertSame('bank_api_response_invalid', $e->getMessage());
            }
        }
    }

    public function testBoletoBody(): void {
        $body = SicoobChargeProvider::boletoBody($this->request('boleto', '2027-01-20'), '123456', '12.345-6');
        $this->assertSame(123456, $body['numeroCliente']);
        $this->assertSame(123456, $body['numeroContaCorrente']);
        $this->assertSame([1, 'DM', '2026-12-19', '2027-01-20', self::REF, 12.34, 3],
            [$body['codigoModalidade'], $body['codigoEspecieDocumento'], $body['dataEmissao'], $body['dataVencimento'],
                $body['seuNumero'], $body['valor'], $body['tipoJurosMora']]);
        $this->assertSame(['numeroCpfCnpj' => '11144477735', 'nome' => 'Synthetic Payer', 'endereco' => 'Rua Teste, 10',
            'bairro' => 'Centro', 'cidade' => 'Rio de Janeiro', 'cep' => '20000000', 'uf' => 'RJ', 'email' => 'payer@example.test'],
            $body['pagador']);
        foreach ([$this->payer(null), $this->payer('11144477735', null)] as $payer) {
            try {
                SicoobChargeProvider::boletoBody($this->request('boleto', '2027-01-20', $payer), '123456', '12345');
                $this->fail('accepted an incomplete payer');
            } catch (DomainException $e) {
                $this->assertSame('charge_payer_invalid', $e->getMessage());
            }
        }
    }

    public function testBoletoStates(): void {
        $created = SicoobChargeProvider::boletoFrom(['resultado' => ['nossoNumero' => 987, 'seuNumero' => self::REF,
            'linhaDigitavel' => self::LINE, 'codigoBarras' => self::BAR, 'valor' => 12.34]], $this->request('boleto', '2027-01-20'), self::NOW, null);
        $this->assertSame([ProviderCharge::OPEN, '987', self::LINE, self::BAR, 1234],
            [$created->status, $created->providerRef, $created->boletoLine, $created->barcode, $created->amountCents]);
        $paid = SicoobChargeProvider::boletoFrom(['resultado' => ['nossoNumero' => 987, 'situacaoBoleto' => 'Liquidado',
            'valor' => 12.34, 'dataLiquidacao' => '2027-01-18']], $this->request('boleto', '2027-01-20'), self::NOW, null);
        $this->assertSame([ProviderCharge::PAID, 1234], [$paid->status, $paid->paidCents]);
        $this->assertSame((new \DateTimeImmutable('2027-01-18 12:00', new \DateTimeZone('America/Sao_Paulo')))->getTimestamp(), $paid->paidAt);
        $this->assertSame(ProviderCharge::CANCELLED, SicoobChargeProvider::boletoFrom(['nossoNumero' => 987, 'situacaoBoleto' => 'Baixado'],
            $this->request('boleto', '2027-01-20'), self::NOW, null)->status);
        $this->assertSame(ProviderCharge::PAID, SicoobChargeProvider::boletoFrom(['nossoNumero' => 987, 'valor' => 12.34],
            $this->request('boleto', '2027-01-20'), self::NOW, 3)->status);
        $this->expectExceptionMessage('bank_api_response_invalid');
        SicoobChargeProvider::boletoFrom(['nossoNumero' => 987, 'seuNumero' => 'OTHER'], $this->request('boleto', '2027-01-20'), self::NOW, null);
    }

    public function testCreatePixSendsTheTxidAndMapsTheAnswer(): void {
        $log = [];
        $p = $this->provider(['pixChargeCreate' => fn (): array => self::cob('ATIVA')], $log);
        $charge = $p->createCharge($this->ctx(), $this->request());
        $this->assertSame(ProviderCharge::OPEN, $charge->status);
        $this->assertSame(['cob', self::TXID], [$log[0][1][0], $log[0][1][1]]);
    }

    public function testCreateFailuresAreClosedCodes(): void {
        $cases = [
            [new SicoobHttpFailure(400), 'charge_rejected'],
            [new SicoobHttpFailure(429), 'charge_rate_limited'],
            [new SicoobHttpFailure(403), 'charge_access_rejected'],
            [new SicoobHttpFailure(503), 'charge_unconfirmed'],
            [new SicoobHttpFailure(0), 'charge_unconfirmed'],
            [new RuntimeException('bank_charge_not_sent'), 'charge_not_sent'],
            [new DomainException('bank_charge_not_sent'), 'charge_not_sent'],
            [new RuntimeException('bank_api_response_invalid'), 'charge_unconfirmed'],
        ];
        foreach ($cases as [$failure, $code]) {
            $log = [];
            $p = $this->provider(['pixChargeCreate' => fn (): array => throw $failure], $log);
            try {
                $p->createCharge($this->ctx(), $this->request());
                $this->fail('no failure');
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage(), get_class($failure) . ' ' . $failure->getMessage());
            }
        }
    }

    public function testCreateRefusesUnconfiguredMethodsAndForeignBindings(): void {
        $log = [];
        try {
            $this->provider([], $log, ['pixKey' => null, 'boletoClientNumber' => null])->createCharge($this->ctx(), $this->request());
            $this->fail('created without a pix key');
        } catch (DomainException $e) {
            $this->assertSame('charge_method_unavailable', $e->getMessage());
        }
        try {
            $this->provider([], $log, bound: new BankConnectionContext(2, 7, 'sicoob', 'BRL', 'sicoob/space-2/account-7', '12345'))
                ->createCharge($this->ctx(), $this->request());
            $this->fail('created for a foreign binding');
        } catch (DomainException $e) {
            $this->assertSame('charge_binding_mismatch', $e->getMessage());
        }
        $this->assertSame([], $log, 'nothing reached the bank');
    }

    public function testReadMissingPixChargeIsNull(): void {
        $log = [];
        $p = $this->provider(['pixCharge' => fn (): array => throw new SicoobHttpFailure(404)], $log);
        $this->assertNull($p->charge($this->ctx(), $this->request(), null));
        $p = $this->provider(['pixCharge' => fn (): array => throw new SicoobHttpFailure(500)], $log);
        $this->expectExceptionMessage('charge_provider_unavailable');
        $p->charge($this->ctx(), $this->request(), null);
    }

    public function testLostBoletoAnswerIsRecoveredByItsReference(): void {
        $log = [];
        $p = $this->provider(['boletosByPayer' => fn (string $c, string $t, int $situation): array => match ($situation) {
            1 => throw new SicoobHttpFailure(404),
            3 => ['resultado' => [['nossoNumero' => 55, 'seuNumero' => 'OTHERREF', 'valor' => 1],
                ['nossoNumero' => 987, 'seuNumero' => self::REF, 'valor' => 12.34]]],
            default => ['resultado' => []],
        }], $log);
        $found = $p->charge($this->ctx(), $this->request('boleto', '2027-01-20'), null);
        $this->assertSame([ProviderCharge::PAID, '987'], [$found?->status, $found?->providerRef]);
        $this->assertSame(['123456', '11144477735', 1, '2027-01-20', '2027-01-20'], $log[0][1]);
    }

    public function testCancelBoletoWritesOffAndReadsItBack(): void {
        $log = [];
        $p = $this->provider([
            'boletoCancel' => fn (): array => [],
            'boleto' => fn (): array => ['resultado' => ['nossoNumero' => 987, 'situacaoBoleto' => 'Baixado']],
        ], $log);
        $charge = $p->cancelCharge($this->ctx(), $this->request('boleto', '2027-01-20'), '987');
        $this->assertSame(ProviderCharge::CANCELLED, $charge->status);
        $this->assertSame(['boletoCancel', 'boleto'], array_column($log, 0));
    }

    public function testCancelPixCharge(): void {
        $log = [];
        $p = $this->provider(['pixChargeCancel' => fn (): array => self::cob('REMOVIDA_PELO_USUARIO_RECEBEDOR')], $log);
        $this->assertSame(ProviderCharge::CANCELLED, $p->cancelCharge($this->ctx(), $this->request(), null)->status);
        $p = $this->provider(['pixChargeCancel' => fn (): array => throw new SicoobHttpFailure(400)], $log);
        $this->expectExceptionMessage('charge_rejected');
        $p->cancelCharge($this->ctx(), $this->request(), null);
    }

    public function testNumberCents(): void {
        $this->assertSame(1234, SicoobChargeProvider::numberCents(12.34));
        $this->assertSame(1200, SicoobChargeProvider::numberCents(12));
        $this->assertSame(1230, SicoobChargeProvider::numberCents('12.3'));
        $this->expectExceptionMessage('bank_api_response_invalid');
        SicoobChargeProvider::numberCents(12.345);
    }
}
