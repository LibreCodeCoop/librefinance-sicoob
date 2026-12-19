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
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobPixReader;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Synthetic payloads only: no network, no real Pix or secrets. */
final class SicoobPixProviderTest extends TestCase {
    private const E2E = 'E12345678202612191158ABCDEFGHIJK';

    protected function setUp(): void {
        if (!interface_exists(PixProviderInterface::class)) {
            $this->markTestSkipped('LibreFinance core with the Pix capability is not loaded.');
        }
    }

    private function ctx(?string $ref = '12345'): BankConnectionContext {
        return new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7', $ref);
    }

    /** @param array<string,mixed> $answers method => payload or Throwable */
    private function provider(array $answers, ?BankConnectionContext $bound = null, array &$calls = []): SicoobPixProvider {
        $reader = new class($bound ?? $this->ctx(), $answers, $calls) implements SicoobPixReader {
            public function __construct(private BankConnectionContext $b, private array $a, private array &$calls) {
            }
            public function boundContext(): BankConnectionContext {
                return $this->b;
            }
            private function answer(string $method, array $args): array {
                $this->calls[] = [$method, $args];
                $a = $this->a[$method] ?? throw new RuntimeException('unexpected');
                if ($a instanceof \Throwable) {
                    throw $a;
                }
                return $a;
            }
            public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array {
                return $this->answer('pixReceived', [$start, $end]);
            }
            public function pixByEndToEndId(string $e): array {
                return $this->answer('pixByEndToEndId', [$e]);
            }
            public function pixRefund(string $e, string $id, int $cents, string $d): array {
                return $this->answer('pixRefund', [$e, $id, $cents, $d]);
            }
            public function pixRefundStatus(string $e, string $id): array {
                return $this->answer('pixRefundStatus', [$e, $id]);
            }
        };
        $resolver = static fn () => $reader;
        return new SicoobPixProvider(new SicoobProvider($resolver, true), $resolver);
    }

    private static function pix(array $over = []): array {
        return $over + ['endToEndId' => self::E2E, 'valor' => '10.50', 'horario' => '2026-12-19T11:58:01.000Z',
            'pagador' => ['nome' => 'Pagador Sintético'], 'devolucoes' => []];
    }

    public function testListsReceivedPixWithRefunds(): void {
        $p = $this->provider(['pixReceived' => [self::pix(['txid' => 'abc123', 'devolucoes' => [
            ['id' => 'LF1', 'rtrId' => 'D1234', 'valor' => '0.50', 'status' => 'DEVOLVIDO'],
            ['id' => 'LF2', 'valor' => '1.00', 'status' => 'NAO_REALIZADO'],
            ['id' => 'LF3', 'valor' => '2.00', 'status' => 'EM_PROCESSAMENTO'],
        ]])]]);
        $list = $p->receivedPix($this->ctx(), new DateTimeImmutable('2026-12-19T03:00:00Z'), new DateTimeImmutable('2026-12-20T03:00:00Z'));
        $this->assertCount(1, $list);
        $this->assertSame(1050, $list[0]->amountCents);
        $this->assertSame('abc123', $list[0]->txid);
        $this->assertSame('Pagador Sintético', $list[0]->payerName);
        $this->assertSame(strtotime('2026-12-19T11:58:01Z'), $list[0]->receivedAt);
        $this->assertSame([PixRefund::REFUNDED, PixRefund::FAILED, PixRefund::PROCESSING], array_map(fn ($r) => $r->status, $list[0]->refunds));
        $this->assertSame(1050 - 50 - 200, $list[0]->refundableCents(), 'failed refunds do not count');
    }

    public function testAmountsAreExactDecimalStrings(): void {
        $this->assertSame(1, SicoobPixProvider::cents('0.01'));
        $this->assertSame(123456, SicoobPixProvider::cents('1234.56'));
        foreach (['1.5', '1', 1.5, '-1.00', '1,00', '1.005'] as $bad) {
            try {
                SicoobPixProvider::cents($bad);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStrictInstantsAndWindowEnd(): void {
        $this->assertSame(strtotime('2026-12-19T11:58:01Z'), SicoobPixProvider::instant('2026-12-19T08:58:01.123-03:00'));
        foreach (['now', '2026-02-30T10:00:00Z', '2026-12-19 10:00:00Z', '2026-12-19T24:00:00Z'] as $bad) {
            try {
                SicoobPixProvider::instant($bad);
                $this->fail('accepted ' . $bad);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $p = $this->provider(['pixReceived' => [self::pix(), self::pix(['endToEndId' => 'E12345678202612191158ABCDEFGHIJL', 'horario' => '2026-12-20T03:00:00Z'])]]);
        $list = $p->receivedPix($this->ctx(), new DateTimeImmutable('2026-12-19T03:00:00Z'), new DateTimeImmutable('2026-12-20T03:00:00Z'));
        $this->assertSame([self::E2E], array_map(fn ($x) => $x->endToEndId, $list), 'a Pix at the exclusive end belongs to the next window');
    }

    public function testNonListRefundsFailClosed(): void {
        $this->expectException(RuntimeException::class);
        SicoobPixProvider::receivedFrom(self::pix(['devolucoes' => 'none']));
    }

    public function testMalformedPayloadFailsClosed(): void {
        $p = $this->provider(['pixReceived' => [self::pix(['valor' => 10.5])]]);
        $this->expectExceptionObject(new DomainException('pix_provider_unavailable'));
        $p->receivedPix($this->ctx(), new DateTimeImmutable('2026-12-19'), new DateTimeImmutable('2026-12-20'));
    }

    public function testReadFailuresAreClosedCodes(): void {
        foreach ([429 => 'pix_rate_limited', 403 => 'pix_access_rejected', 401 => 'pix_access_rejected',
            404 => 'pix_not_found', 500 => 'pix_provider_unavailable', 0 => 'pix_provider_unavailable'] as $status => $code) {
            $this->assertSame($code, SicoobPixProvider::readFailureCode(new SicoobHttpFailure($status)));
        }
        $this->assertSame('pix_provider_unavailable', SicoobPixProvider::readFailureCode(new RuntimeException('secret text')));
    }

    public function testUnknownPixIsNull(): void {
        $p = $this->provider(['pixByEndToEndId' => new SicoobHttpFailure(404)]);
        $this->assertNull($p->receivedPixById($this->ctx(), self::E2E));
    }

    public function testRefundSendsExactRequestAndMapsAnswer(): void {
        $calls = [];
        $p = $this->provider(['pixRefund' => ['id' => 'LFabc', 'valor' => '0.01', 'status' => 'EM_PROCESSAMENTO', 'rtrId' => 'D99']], null, $calls);
        $r = $p->refundPix($this->ctx(), self::E2E, 'LFabc', 1, 'Devolução');
        $this->assertSame([PixRefund::PROCESSING, 1, 'D99'], [$r->status, $r->amountCents, $r->returnId]);
        $this->assertSame(['pixRefund', [self::E2E, 'LFabc', 1, 'Devolução']], $calls[0]);
    }

    public function testRefundWithAnotherIdIsUnconfirmed(): void {
        $p = $this->provider(['pixRefund' => ['id' => 'OTHER', 'valor' => '0.01', 'status' => 'DEVOLVIDO']]);
        $this->expectExceptionObject(new DomainException('pix_refund_unconfirmed'));
        $p->refundPix($this->ctx(), self::E2E, 'LFabc', 1, 'x');
    }

    public function testRefundFailureCodes(): void {
        foreach ([400 => 'pix_refund_rejected', 422 => 'pix_refund_rejected', 409 => 'pix_refund_rejected',
            429 => 'pix_rate_limited', 403 => 'pix_access_rejected', 404 => 'pix_not_found',
            500 => 'pix_refund_unconfirmed', 504 => 'pix_refund_unconfirmed', 0 => 'pix_refund_unconfirmed'] as $status => $code) {
            $this->assertSame($code, SicoobPixProvider::refundFailureCode(new SicoobHttpFailure($status)), (string)$status);
        }
        $this->assertSame('pix_refund_not_sent', SicoobPixProvider::refundFailureCode(new RuntimeException('bank_pix_refund_not_sent')));
        $this->assertSame('pix_refund_unconfirmed', SicoobPixProvider::refundFailureCode(new RuntimeException('anything')));
    }

    public function testBindingIsCheckedBeforeAnyCall(): void {
        $calls = [];
        $p = $this->provider(['pixRefund' => ['id' => 'LFabc', 'valor' => '0.01', 'status' => 'DEVOLVIDO']],
            new BankConnectionContext(2, 7, 'sicoob', 'BRL', 'sicoob/space-2/account-7', '12345'), $calls);
        try {
            $p->refundPix($this->ctx(), self::E2E, 'LFabc', 1, 'x');
            $this->fail('expected binding failure');
        } catch (DomainException $e) {
            $this->assertSame('pix_binding_mismatch', $e->getMessage());
        }
        $this->assertSame([], $calls, 'nothing sent to the bank');
        $this->expectExceptionObject(new DomainException('pix_binding_mismatch'));
        $this->provider([])->receivedPix($this->ctx(null), new DateTimeImmutable('2026-12-19'), new DateTimeImmutable('2026-12-20'));
    }

    public function testStatementsAreDelegated(): void {
        $p = $this->provider([]);
        $this->assertSame(['librefinance_sicoob', 'sicoob', 'Sicoob'], [$p->appId(), $p->id(), $p->name()]);
    }
}
