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
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobStatementReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SicoobProviderTest extends TestCase {
    protected function setUp(): void {
        if (!class_exists(BankConnectionContext::class)) {
            $this->markTestSkipped('Pinned LibreFinance core classes are not loaded.');
        }
    }

    private function ctx(int $space = 1): BankConnectionContext {
        return new BankConnectionContext($space, 7, 'sicoob', 'BRL', "sicoob/space-$space/account-7");
    }

    private function reader(BankConnectionContext $bound, array $responses): SicoobStatementReader {
        return new class($bound, $responses) implements SicoobStatementReader {
            private int $i = 0;
            public function __construct(private BankConnectionContext $b, private array $r) {
            }
            public function boundContext(): BankConnectionContext {
                return $this->b;
            }
            public function read(int $year, int $month, int $startDay, int $endDay): array {
                return $this->r[$this->i++] ?? throw new RuntimeException('down');
            }
        };
    }

    private function resp(string $id, string $date): array {
        return ['resultado' => ['transacoes' => [['transactionId' => $id, 'data' => $date,
            'tipo' => 'C', 'valor' => '1,00', 'descricao' => 'Synthetic']]]];
    }

    public function testMonthBoundarySplitsWindows(): void {
        $p = new SicoobProvider(fn($c) => $this->reader($c, [$this->resp('a', '2026-01-31'), $this->resp('b', '2026-02-01')]));
        $e = $p->fetch($this->ctx(), new DateTimeImmutable('2026-01-31'), new DateTimeImmutable('2026-02-01'));
        $this->assertCount(2, $e);
    }

    public function testNoReaderFailsClosed(): void {
        $this->expectExceptionMessage('sicoob_reader_unavailable');
        (new SicoobProvider(fn() => null))->fetch($this->ctx(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'));
    }

    public function testCrossAccountReaderDenied(): void {
        $this->expectException(DomainException::class);
        (new SicoobProvider(fn() => $this->reader($this->ctx(2), [])))
            ->fetch($this->ctx(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'));
    }

    public function testOutOfWindowAndDuplicateRejected(): void {
        $p = new SicoobProvider(fn($c) => $this->reader($c, [$this->resp('a', '2026-01-05')]));
        try {
            $p->fetch($this->ctx(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'));
            $this->fail('expected rejection');
        } catch (RuntimeException $e) {
            $this->assertSame('bank_statement_outside_requested_window', $e->getMessage());
        }
        $p = new SicoobProvider(fn($c) => $this->reader($c, [$this->resp('a', '2026-01-31'), $this->resp('a', '2026-02-01')]));
        $this->expectExceptionMessage('bank_statement_duplicate_identity');
        $p->fetch($this->ctx(), new DateTimeImmutable('2026-01-31'), new DateTimeImmutable('2026-02-01'));
    }

    public function testMixedTimezoneEndpointsKeepRequestedFinalDay(): void {
        $p = new SicoobProvider(fn($c) => $this->reader($c, [$this->resp('a', '2026-01-31'), $this->resp('b', '2026-02-01')]));
        $e = $p->fetch($this->ctx(),
            new DateTimeImmutable('2026-01-31 00:00:00', new \DateTimeZone('Pacific/Auckland')),
            new DateTimeImmutable('2026-02-01 00:00:00', new \DateTimeZone('America/Sao_Paulo')));
        $this->assertCount(2, $e);
        $this->assertSame('2026-02-01', $e[1]->date);
    }

    public function testSameZoneMultiMonthPositiveControl(): void {
        $tz = new \DateTimeZone('America/Sao_Paulo');
        $p = new SicoobProvider(fn($c) => $this->reader($c, [
            $this->resp('a', '2026-01-31'), $this->resp('b', '2026-02-28'), $this->resp('c', '2026-03-02')]));
        $e = $p->fetch($this->ctx(), new DateTimeImmutable('2026-01-31', $tz), new DateTimeImmutable('2026-03-02', $tz));
        $this->assertCount(3, $e);
    }

    public function testReaderBoundToDifferentCurrencyDenied(): void {
        $usd = new BankConnectionContext(1, 7, 'sicoob', 'USD', 'sicoob/space-1/account-7');
        $p = new SicoobProvider(fn($c) => $this->reader($usd, [$this->resp('a', '2026-01-01')]));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('bank_binding_scope_mismatch');
        $p->fetch($this->ctx(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'));
    }

    public function testUnavailableTransport(): void {
        $this->expectExceptionMessage('sicoob_transport_unavailable');
        (new SicoobProvider(fn($c) => $this->reader($c, [])))
            ->fetch($this->ctx(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'));
    }
}
