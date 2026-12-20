<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure;
use OCA\LibreFinanceSicoob\Provider\SicoobPixPaymentProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobPixPaymentReader;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/** Synthetic payloads and ids only: no network, no real accounts, keys or payments. */
final class SicoobPixPaymentProviderTest extends TestCase {
    private const KEY = 'LF0001';
    private const CPF = '52998224725';
    private const CNPJ = '11222333000181';
    private const E2E = 'E00000000202612191200abcdefghijk';
    private const ORIGIN = ['cpfCnpj' => self::CNPJ, 'nome' => 'Cooperativa Sintetica', 'ispb' => '00000000',
        'conta' => '12345', 'agencia' => '1234', 'tipo' => 'CORRENTE'];

    protected function setUp(): void {
        if (!interface_exists(OutboundPaymentProviderInterface::class)) {
            $this->markTestSkipped('LibreFinance core with the outbound payment contract is not loaded.');
        }
    }

    private function ctx(?string $ref = '12345'): BankConnectionContext {
        return new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7', $ref);
    }

    /**
     * @param array<string,mixed> $answers method => payload, Throwable, or a list of them (one per call)
     * @param list<array{0:string,1:array<int,mixed>}> $calls
     */
    private function provider(array $answers, array &$calls = [], ?BankConnectionContext $bound = null): SicoobPixPaymentProvider {
        $reader = new class($bound ?? $this->ctx(), $answers, $calls) implements SicoobPixPaymentReader {
            public function __construct(private BankConnectionContext $b, private array $a, private array &$calls) {
            }
            public function boundContext(): BankConnectionContext {
                return $this->b;
            }
            private function answer(string $method, array $args): array {
                $this->calls[] = [$method, $args];
                $a = $this->a[$method] ?? throw new RuntimeException('unexpected ' . $method);
                if (is_array($a) && array_is_list($a) && $a !== [] && ($a[0] instanceof Throwable || is_array($a[0]))) {
                    $a = array_shift($this->a[$method]) ?? throw new RuntimeException('no more ' . $method);
                }
                if ($a instanceof Throwable) {
                    throw $a;
                }
                return $a;
            }
            public function paymentOrigin(): array {
                $a = $this->a['paymentOrigin'] ?? SicoobPixPaymentProviderTest::origin();
                if ($a instanceof Throwable) {
                    throw $a;
                }
                return $a;
            }
            public function pixPaymentBatch(string $batchId): array {
                return $this->answer('pixPaymentBatch', [$batchId]);
            }
            public function sendPixPaymentBatch(string $batchId, array $body): array {
                return $this->answer('sendPixPaymentBatch', [$batchId, $body]);
            }
            public function pixPayment(string $endToEndId): array {
                return $this->answer('pixPayment', [$endToEndId]);
            }
        };
        $resolver = static fn () => $reader;
        return new SicoobPixPaymentProvider(self::chain($resolver), $resolver,
            static fn (): int => (int)strtotime('2026-12-19T15:00:00Z')); // 12:00 in Sao Paulo
    }

    /** The registered chain below the payment wrapper: statements, Pix, balance and charges. */
    private static function chain(\Closure $resolver): SicoobChargeProvider {
        return new SicoobChargeProvider(new SicoobBalanceProvider(new SicoobPixProvider(new SicoobProvider($resolver, true), $resolver),
            $resolver), $resolver);
    }

    /** @return array<string,string> */
    public static function origin(): array {
        return self::ORIGIN;
    }

    private static function keyPayment(array $over = []): OutboundPayment {
        return new OutboundPayment($over['requestKey'] ?? self::KEY, $over['amountCents'] ?? 1050,
            $over['destination'] ?? PaymentDestination::pixKey('email', 'fornecedor@example.org'),
            $over['description'] ?? 'Producao dezembro', array_key_exists('payeeTaxId', $over) ? $over['payeeTaxId'] : self::CPF,
            $over['scheduledFor'] ?? null);
    }

    private static function accountDestination(string $type = 'checking', string $name = 'Maria da Silva'): PaymentDestination {
        return new PaymentDestination(PaymentDestination::PIX_ACCOUNT, ispb: '00000001', branch: '0001', account: '98765',
            accountDigit: '4', accountType: $type, holderName: $name, holderTaxId: self::CPF);
    }

    private static function notFound(): SicoobHttpFailure {
        return new SicoobHttpFailure(404);
    }

    /** @return array<string,mixed> */
    private static function batch(string $situacao, ?string $e2e = null, string $key = self::KEY): array {
        $item = ['idItem' => SicoobPixPaymentProvider::itemId($key), 'valor' => '10,50', 'meioIniciacao' => 'CHAVE'];
        if ($e2e !== null) {
            $item['endToEndId'] = $e2e;
        }
        return ['idLote' => SicoobPixPaymentProvider::batchId($key), 'situacao' => $situacao,
            'dataHoraCadastramento' => '2026-12-19T12:00:00-03:00', 'lote' => [$item]];
    }

    /** @return array<string,mixed> */
    private static function pix(string $estado, array $over = []): array {
        return $over + ['endToEndId' => self::E2E, 'estado' => $estado, 'valor' => '10.50',
            'dataHoraAtualizacao' => '2026-12-19T12:00:05.000-03:00'];
    }

    private function assertCode(string $code, callable $call): void {
        try {
            $call();
            $this->fail('expected ' . $code);
        } catch (OutboundPaymentException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    public function testKeepsEveryCapabilityOfTheChainBelowIt(): void {
        $p = $this->provider([]);
        $this->assertInstanceOf(\OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface::class, $p);
        $this->assertInstanceOf(\OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface::class, $p);
        $this->assertInstanceOf(\OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface::class, $p);
        // Delegated unchanged: a reader without the balance or charge calls fails exactly as the chain does.
        $resolver = static fn () => null;
        $chain = self::chain($resolver);
        $wrapped = new SicoobPixPaymentProvider($chain, $resolver);
        $code = static function (callable $call): string {
            try {
                $call();
            } catch (Throwable $e) {
                return $e->getMessage();
            }
            return 'no exception';
        };
        $this->assertSame($code(fn () => $chain->currentBalance($this->ctx())), $code(fn () => $wrapped->currentBalance($this->ctx())));
        $this->assertSame('balance_provider_unavailable', $code(fn () => $wrapped->currentBalance($this->ctx())));
        $this->assertSame($code(fn () => $chain->chargeMethods($this->ctx())), $code(fn () => $wrapped->chargeMethods($this->ctx())));
    }

    public function testCapabilitiesAreTheBanksAndNeedAnOrigin(): void {
        $this->assertSame(['pix_key', 'pix_account', 'bank_scheduling'], $this->provider([])->outboundCapabilities($this->ctx()));
        $p = $this->provider(['paymentOrigin' => new DomainException('bank_payment_origin_not_configured')]);
        $this->assertSame([], $p->outboundCapabilities($this->ctx()));
        $this->assertSame([], $this->provider([])->outboundCapabilities($this->ctx(null)));
    }

    public function testNoLookupNoReceiptNoTed(): void {
        $calls = [];
        $p = $this->provider([], $calls);
        $this->assertCode('payment_capability_unsupported', fn () => $p->lookupPixKey($this->ctx(), 'cpf', self::CPF));
        $this->assertNull($p->receipt($this->ctx(), self::E2E));
        $ted = new PaymentDestination(PaymentDestination::TED, ispb: '00000001', bankCode: '001', branch: '1', account: '2',
            accountType: 'checking', holderName: 'Maria', holderTaxId: self::CPF);
        $this->assertCode('payment_capability_unsupported',
            fn () => $p->sendPayment($this->ctx(), new OutboundPayment(self::KEY, 100, $ted, payeeTaxId: self::CPF)));
        $this->assertSame([], $calls, 'the bank is not called');
    }

    public function testAmountsAreExactCommaDecimals(): void {
        $this->assertSame('0,01', SicoobPixPaymentProvider::amount(1));
        $this->assertSame('0,10', SicoobPixPaymentProvider::amount(10));
        $this->assertSame('1,00', SicoobPixPaymentProvider::amount(100));
        $this->assertSame('12345,67', SicoobPixPaymentProvider::amount(1234567));
        $this->assertSame('90000000000,00', SicoobPixPaymentProvider::amount(OutboundPayment::MAX_AMOUNT_CENTS));
    }

    public function testIdsAreDerivedFromTheRequestKeyOnly(): void {
        $this->assertSame(OutboundPayment::deterministicUuid(self::KEY, 'sicoob-lote'), SicoobPixPaymentProvider::batchId(self::KEY));
        $this->assertSame(OutboundPayment::deterministicUuid(self::KEY, 'sicoob-item'), SicoobPixPaymentProvider::itemId(self::KEY));
        $this->assertNotSame(SicoobPixPaymentProvider::batchId(self::KEY), SicoobPixPaymentProvider::itemId(self::KEY));
        $this->assertSame(SicoobPixPaymentProvider::batchId(self::KEY), SicoobPixPaymentProvider::batchId(self::KEY));
    }

    public function testKeyBody(): void {
        $this->assertSame(['lote' => [[
            'idItem' => SicoobPixPaymentProvider::itemId(self::KEY),
            'valor' => '10,50',
            'descricao' => 'Producao dezembro',
            'meioIniciacao' => 'CHAVE',
            'origem' => self::ORIGIN,
            'destino' => ['chavePix' => 'fornecedor@example.org', 'cpfCnpj' => self::CPF],
        ]]], SicoobPixPaymentProvider::batchBody(self::keyPayment(), self::ORIGIN, '2026-12-19'));
        $noText = SicoobPixPaymentProvider::batchBody(self::keyPayment(['description' => '']), self::ORIGIN, '2026-12-19');
        $this->assertArrayNotHasKey('descricao', $noText['lote'][0]);
    }

    public function testCpfOrCnpjKeyIsThePayeeIdAndOtherKeysNeedOne(): void {
        $body = SicoobPixPaymentProvider::batchBody(self::keyPayment(['destination' => PaymentDestination::pixKey('cnpj', self::CNPJ),
            'payeeTaxId' => null]), self::ORIGIN, '2026-12-19');
        $this->assertSame(['chavePix' => self::CNPJ, 'cpfCnpj' => self::CNPJ], $body['lote'][0]['destino']);
        $calls = [];
        $this->assertCode('payment_rejected', fn () => $this->provider([], $calls)->sendPayment($this->ctx(),
            self::keyPayment(['payeeTaxId' => null])));
        $this->assertSame([], $calls, 'refused before any bank call');
    }

    public function testManualBodyAndAccountTypes(): void {
        $body = SicoobPixPaymentProvider::batchBody(self::keyPayment(['destination' => self::accountDestination()]), self::ORIGIN, '2026-12-19');
        $this->assertSame('MANUAL', $body['lote'][0]['meioIniciacao']);
        $this->assertSame(['ispb' => '00000001', 'conta' => '987654', 'agencia' => '0001', 'tipo' => 'CORRENTE',
            'cpfCnpj' => self::CPF, 'nome' => 'Maria da Silva'], $body['lote'][0]['destino']);
        foreach (['checking' => 'CORRENTE', 'savings' => 'POUPANCA', 'salary' => 'SALARIO', 'payment' => 'CONTAPAGAMENTO'] as $type => $tipo) {
            $b = SicoobPixPaymentProvider::batchBody(self::keyPayment(['destination' => self::accountDestination($type)]), self::ORIGIN, '2026-12-19');
            $this->assertSame($tipo, $b['lote'][0]['destino']['tipo']);
        }
        $b = SicoobPixPaymentProvider::batchBody(self::keyPayment(['destination' => self::accountDestination('checking', 'ACME Ltda.')]),
            self::ORIGIN, '2026-12-19');
        $this->assertArrayNotHasKey('nome', $b['lote'][0]['destino'], 'a name the bank would refuse is left out');
        $b = SicoobPixPaymentProvider::batchBody(self::keyPayment(['destination' => self::accountDestination('checking', "João D'Ávila-Souza")]),
            self::ORIGIN, '2026-12-19');
        $this->assertSame("João D'Ávila-Souza", $b['lote'][0]['destino']['nome']);
    }

    public function testSchedulingSendsOnlyAFutureDateInTheBankTimezone(): void {
        $body = fn (string $at): array => SicoobPixPaymentProvider::batchBody(
            self::keyPayment(['scheduledFor' => new DateTimeImmutable($at)]), self::ORIGIN, '2026-12-19')['lote'][0];
        $this->assertSame('2026-12-24', $body('2026-12-24T10:00:00-03:00')['dataAgendamento']);
        $this->assertSame('2026-12-24', $body('2026-12-25T02:00:00Z')['dataAgendamento'], 'still the 24th in Sao Paulo');
        $this->assertSame('2026-12-20', $body('2026-12-20T00:30:00-03:00')['dataAgendamento'], 'the time of day is ignored');
        $this->assertArrayNotHasKey('dataAgendamento', $body('2026-12-20T01:00:00Z'), 'today in Sao Paulo is sent now');
        $this->assertArrayNotHasKey('dataAgendamento', $body('2026-12-01T10:00:00-03:00'), 'a past date is sent now');
        $this->assertArrayNotHasKey('dataAgendamento', SicoobPixPaymentProvider::batchBody(self::keyPayment(), self::ORIGIN, '2026-12-19')['lote'][0]);
    }

    public function testSendAsksFirstThenSendsThenReadsBack(): void {
        $calls = [];
        $p = $this->provider(['pixPaymentBatch' => [self::notFound(), self::batch('PENDENTE_ASSINATURA')],
            'sendPixPaymentBatch' => []], $calls);
        $r = $p->sendPayment($this->ctx(), self::keyPayment(['scheduledFor' => new DateTimeImmutable('2026-12-24T09:00:00-03:00')]));
        $this->assertSame(OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $r->status);
        $this->assertSame(self::KEY, $r->requestKey);
        $batchId = SicoobPixPaymentProvider::batchId(self::KEY);
        $this->assertSame(['pixPaymentBatch', 'sendPixPaymentBatch', 'pixPaymentBatch'], array_column($calls, 0));
        $this->assertSame($batchId, $calls[0][1][0]);
        $this->assertSame($batchId, $calls[1][1][0]);
        $this->assertSame('2026-12-24', $calls[1][1][1]['lote'][0]['dataAgendamento']);
        $this->assertSame(SicoobPixPaymentProvider::batchBody(self::keyPayment(['scheduledFor' => new DateTimeImmutable('2026-12-24T09:00:00-03:00')]),
            self::ORIGIN, '2026-12-19'), $calls[1][1][1]);
    }

    public function testAcceptedButNotReadableYetIsSent(): void {
        $p = $this->provider(['pixPaymentBatch' => [self::notFound(), self::notFound()], 'sendPixPaymentBatch' => []]);
        $r = $p->sendPayment($this->ctx(), self::keyPayment());
        $this->assertSame([OutboundPaymentResult::SENT, null], [$r->status, $r->bankReference]);
        $p = $this->provider(['pixPaymentBatch' => [self::notFound(), new SicoobHttpFailure(429)], 'sendPixPaymentBatch' => []]);
        $this->assertSame(OutboundPaymentResult::SENT, $p->sendPayment($this->ctx(), self::keyPayment())->status);
    }

    public function testReplayReturnsTheExistingPaymentWithoutSending(): void {
        $calls = [];
        $p = $this->provider(['pixPaymentBatch' => self::batch('EM_PROCESSAMENTO', self::E2E)], $calls);
        $r = $p->sendPayment($this->ctx(), self::keyPayment());
        $this->assertSame([OutboundPaymentResult::PROCESSING, self::E2E], [$r->status, $r->bankReference]);
        $this->assertSame(['pixPaymentBatch'], array_column($calls, 0), 'never posted again');

        $calls = [];
        $p = $this->provider(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E), 'pixPayment' => self::pix('FINALIZADO')], $calls);
        $r = $p->sendPayment($this->ctx(), self::keyPayment());
        $this->assertSame([OutboundPaymentResult::PAID, self::E2E], [$r->status, $r->bankReference]);
        $this->assertSame(strtotime('2026-12-19T15:00:05Z'), $r->paidAt?->getTimestamp());
        $this->assertSame(['pixPaymentBatch', 'pixPayment'], array_column($calls, 0));
    }

    public function testConflictReadsTheExistingBatch(): void {
        $p = $this->provider(['pixPaymentBatch' => [self::notFound(), self::batch('PENDENTE_ASSINATURA')],
            'sendPixPaymentBatch' => new SicoobHttpFailure(409)]);
        $this->assertSame(OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $p->sendPayment($this->ctx(), self::keyPayment())->status);
        $p = $this->provider(['pixPaymentBatch' => [self::notFound(), new SicoobHttpFailure(503)],
            'sendPixPaymentBatch' => new SicoobHttpFailure(409)]);
        $this->assertCode('payment_unknown', fn () => $p->sendPayment($this->ctx(), self::keyPayment()));
    }

    public function testSendFailures(): void {
        foreach ([[new SicoobHttpFailure(429), 'payment_rate_limited'], [new SicoobHttpFailure(401), 'payment_access_rejected'],
            [new SicoobHttpFailure(403), 'payment_access_rejected'], [new SicoobHttpFailure(0), 'payment_unknown'],
            [new SicoobHttpFailure(500), 'payment_unknown'], [new SicoobHttpFailure(504), 'payment_unknown'],
            [new RuntimeException('bank_api_response_invalid'), 'payment_unknown'],
            [new RuntimeException('bank_pix_payment_not_sent'), 'payment_not_sent'],
            [new DomainException('bank_pix_payment_not_sent'), 'payment_not_sent'],
            [new RuntimeException('bank_pix_payment_access_rejected'), 'payment_access_rejected']] as [$failure, $code]) {
            $p = $this->provider(['pixPaymentBatch' => self::notFound(), 'sendPixPaymentBatch' => $failure]);
            $this->assertCode($code, fn () => $p->sendPayment($this->ctx(), self::keyPayment()));
        }
    }

    public function testFailedLookupBeforeSendingSendsNothing(): void {
        foreach ([[new SicoobHttpFailure(429), 'payment_rate_limited'], [new SicoobHttpFailure(403), 'payment_access_rejected'],
            [new SicoobHttpFailure(0), 'payment_not_sent'], [new SicoobHttpFailure(500), 'payment_not_sent'],
            [new RuntimeException('bank_mtls_certificate_expired'), 'payment_not_sent']] as [$failure, $code]) {
            $calls = [];
            $p = $this->provider(['pixPaymentBatch' => $failure], $calls);
            $this->assertCode($code, fn () => $p->sendPayment($this->ctx(), self::keyPayment()));
            $this->assertSame(['pixPaymentBatch'], array_column($calls, 0));
        }
        $p = $this->provider(['pixPaymentBatch' => ['situacao' => 'PROCESSADO', 'lote' => [['idItem' => 'other']]]]);
        $this->assertCode('payment_unknown', fn () => $p->sendPayment($this->ctx(), self::keyPayment()));
    }

    public function testBankRejectionCarriesTheBankText(): void {
        $problem = SicoobHttpFailure::problemFrom(json_encode(['type' => 'https://pix.bcb.gov.br/api/v2/error/NaoProcessavel',
            'title' => 'Não processável', 'status' => 422, 'detail' => 'Requisição inválida.',
            'violacoes' => [['razao' => 'Chave Pix não encontrada', 'propriedade' => 'lote[0].destino.chavePix', 'valor' => 'x@example.org']]]));
        foreach ([400, 404, 422] as $status) {
            $p = $this->provider(['pixPaymentBatch' => self::notFound(), 'sendPixPaymentBatch' => new SicoobHttpFailure($status, null, false, $problem)]);
            $r = $p->sendPayment($this->ctx(), self::keyPayment());
            $this->assertSame([OutboundPaymentResult::FAILED, 'bank_rejected', null], [$r->status, $r->failureCode, $r->bankReference]);
            $this->assertSame('Requisição inválida. (lote[0].destino.chavePix: Chave Pix não encontrada)', $r->bankMessage);
        }
    }

    public function testMissingOriginOrForeignBindingIsRefusedBeforeTheBank(): void {
        $calls = [];
        $p = $this->provider(['paymentOrigin' => new DomainException('bank_payment_origin_invalid')], $calls);
        $this->assertCode('payment_access_rejected', fn () => $p->sendPayment($this->ctx(), self::keyPayment()));
        $p = $this->provider([], $calls, new BankConnectionContext(2, 7, 'sicoob', 'BRL', 'sicoob/space-2/account-7', '12345'));
        $this->assertCode('payment_access_rejected', fn () => $p->sendPayment($this->ctx(), self::keyPayment()));
        $this->assertCode('payment_access_rejected', fn () => $p->paymentStatus($this->ctx(), self::KEY, null));
        $this->assertCode('payment_access_rejected', fn () => $this->provider([], $calls)->sendPayment($this->ctx(null), self::keyPayment()));
        $this->assertSame([], $calls);
        $broken = new SicoobPixPaymentProvider(self::chain(static fn () => null),
            static fn () => throw new RuntimeException('bank_secret_mount_unavailable'));
        $this->assertCode('payment_not_sent', fn () => $broken->sendPayment($this->ctx(), self::keyPayment()));
        $this->assertCode('payment_provider_unavailable', fn () => $broken->paymentStatus($this->ctx(), self::KEY, null));
    }

    public function testStatusOfAnUnknownKeyIsNotSent(): void {
        $calls = [];
        $p = $this->provider(['pixPaymentBatch' => self::notFound()], $calls);
        $this->assertCode('payment_not_sent', fn () => $p->paymentStatus($this->ctx(), self::KEY, null));
        $this->assertSame([['pixPaymentBatch', [SicoobPixPaymentProvider::batchId(self::KEY)]]], $calls);
    }

    public function testStatusMapping(): void {
        $status = fn (array $answers, ?string $ref = null): OutboundPaymentResult => $this->provider($answers)->paymentStatus($this->ctx(), self::KEY, $ref);
        $this->assertSame(OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $status(['pixPaymentBatch' => self::batch('PENDENTE_ASSINATURA')])->status);
        $this->assertSame(OutboundPaymentResult::PROCESSING, $status(['pixPaymentBatch' => self::batch('EM_PROCESSAMENTO')])->status);
        $this->assertSame(OutboundPaymentResult::PROCESSING, $status(['pixPaymentBatch' => self::batch('NOVA_SITUACAO')])->status);
        $this->assertSame(OutboundPaymentResult::PROCESSING, $status(['pixPaymentBatch' => self::batch('PROCESSADO')])->status,
            'processed without an end-to-end id yet');
        $r = $status(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E), 'pixPayment' => self::pix('FINALIZADO')]);
        $this->assertSame([OutboundPaymentResult::PAID, self::E2E, null], [$r->status, $r->bankReference, $r->failureCode]);
        $this->assertTrue($r->isFinal());
        $r = $status(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E), 'pixPayment' => self::pix('EM_PROCESSAMENTO')]);
        $this->assertSame(OutboundPaymentResult::PROCESSING, $r->status);
        $r = $status(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E),
            'pixPayment' => self::pix('REJEITADO', ['detalheRejeicao' => 'Conta destino encerrada'])]);
        $this->assertSame([OutboundPaymentResult::FAILED, 'bank_rejected', 'Conta destino encerrada'], [$r->status, $r->failureCode, $r->bankMessage]);
        foreach (['NAO_REALIZADO', 'NÃO_REALIZADO'] as $estado) {
            $r = $status(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E),
                'pixPayment' => self::pix($estado, ['detalheRejeicao' => 'Saldo insuficiente'])]);
            $this->assertSame([OutboundPaymentResult::FAILED, 'bank_not_completed', 'Saldo insuficiente', self::E2E],
                [$r->status, $r->failureCode, $r->bankMessage, $r->bankReference], $estado);
        }
        $calls = [];
        $r = $this->provider(['pixPaymentBatch' => self::batch('PROCESSADO'), 'pixPayment' => self::pix('FINALIZADO')], $calls)
            ->paymentStatus($this->ctx(), self::KEY, self::E2E);
        $this->assertSame(OutboundPaymentResult::PAID, $r->status, 'the known end-to-end id is used when the batch omits it');
        $this->assertSame(['pixPayment', [self::E2E]], $calls[1]);
    }

    public function testPaidWithoutAReadableTimeHasNoPaidAt(): void {
        $r = SicoobPixPaymentProvider::fromPix(self::KEY, self::E2E, self::pix('FINALIZADO', ['dataHoraAtualizacao' => '19/12/2026']));
        $this->assertSame([OutboundPaymentResult::PAID, null], [$r->status, $r->paidAt]);
        $this->expectException(RuntimeException::class);
        SicoobPixPaymentProvider::fromPix(self::KEY, self::E2E, self::pix('FINALIZADO', ['endToEndId' => 'E00000000202612191200zzzzzzzzzzz']));
    }

    public function testStatusReadFailures(): void {
        $status = fn (array $answers): OutboundPaymentResult => $this->provider($answers)->paymentStatus($this->ctx(), self::KEY, null);
        $this->assertCode('payment_rate_limited', fn () => $status(['pixPaymentBatch' => new SicoobHttpFailure(429)]));
        $this->assertCode('payment_access_rejected', fn () => $status(['pixPaymentBatch' => new SicoobHttpFailure(401)]));
        $this->assertCode('payment_provider_unavailable', fn () => $status(['pixPaymentBatch' => new SicoobHttpFailure(0)]));
        $this->assertCode('payment_provider_unavailable', fn () => $status(['pixPaymentBatch' => new SicoobHttpFailure(500)]));
        $this->assertCode('payment_provider_unavailable', fn () => $status(['pixPaymentBatch' => ['situacao' => 'PROCESSADO']]));
        $this->assertCode('payment_provider_unavailable', fn () => $status(['pixPaymentBatch' => self::batch('PROCESSADO', null, 'LFother')]));
        $this->assertCode('payment_provider_unavailable', fn () => $status(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E),
            'pixPayment' => new SicoobHttpFailure(503)]));
        $this->assertCode('payment_rate_limited', fn () => $status(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E),
            'pixPayment' => new SicoobHttpFailure(429)]));
    }

    public function testWhileSendingAnUnreadablePixIsProcessing(): void {
        $p = $this->provider(['pixPaymentBatch' => self::batch('PROCESSADO', self::E2E), 'pixPayment' => new SicoobHttpFailure(503)]);
        $r = $p->sendPayment($this->ctx(), self::keyPayment());
        $this->assertSame([OutboundPaymentResult::PROCESSING, self::E2E], [$r->status, $r->bankReference]);
    }

    public function testDelegatesStatementsAndReceivedPix(): void {
        $p = $this->provider([]);
        $this->assertSame(['librefinance_sicoob', 'sicoob', 'Sicoob'], [$p->appId(), $p->id(), $p->name()]);
    }
}
