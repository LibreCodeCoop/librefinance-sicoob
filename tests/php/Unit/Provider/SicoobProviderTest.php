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

    // ---- Core BankProviderInterface contract (coreContract = true): half-open window, closed codes ----

    private function core(array $script, array &$calls): SicoobProvider {
        return new SicoobProvider(function (BankConnectionContext $c) use ($script, &$calls) {
            return new class($c, $script, $calls) implements SicoobStatementReader {
                public function __construct(private BankConnectionContext $b, private array $s, private array &$calls) {
                }
                public function boundContext(): BankConnectionContext {
                    return $this->b;
                }
                public function read(int $year, int $month, int $startDay, int $endDay): array {
                    $this->calls[] = [$year, $month, $startDay, $endDay];
                    $next = array_shift($this->s) ?? new RuntimeException('down');
                    if ($next instanceof \Throwable) {
                        throw $next;
                    }
                    return $next;
                }
            };
        }, true);
    }

    private function refCtx(?string $ref = '12345'): BankConnectionContext {
        return new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7', $ref);
    }

    private function utc(string $d): DateTimeImmutable {
        return new DateTimeImmutable($d, new \DateTimeZone('UTC'));
    }

    private function coreCode(callable $fn): string {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf(DomainException::class, $e);
            $this->assertNull($e->getPrevious());
            return $e->getMessage();
        }
        return 'no_exception';
    }

    public function testCoreHalfOpenWindowExcludesThroughDay(): void {
        $calls = [];
        $e = $this->core([$this->resp('a', '2026-01-30')], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'));
        $this->assertCount(1, $e);
        $this->assertSame([[2026, 1, 30, 30]], $calls);
        $calls = [];
        $e = $this->core([$this->resp('a', '2026-01-31'), $this->resp('b', '2026-02-01')], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-31'), $this->utc('2026-02-02'));
        $this->assertCount(2, $e);
        $this->assertSame([[2026, 1, 31, 31], [2026, 2, 1, 1]], $calls);
        $calls = [];
        $this->assertSame('sync_result_out_of_window', $this->coreCode(fn() => $this->core([$this->resp('a', '2026-01-31')], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
    }

    public function testCoreInvalidWindowsAndScopesFailClosedWithoutReading(): void {
        $calls = [];
        $p = $this->core([$this->resp('a', '2026-01-30')], $calls);
        $this->assertSame('sync_window_incomplete', $this->coreCode(fn() => $p->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-30'))));
        $this->assertSame('sync_window_incomplete', $this->coreCode(fn() => $p->fetch($this->refCtx(), $this->utc('2026-02-01'), $this->utc('2026-01-30'))));
        $this->assertSame('sync_window_incomplete', $this->coreCode(fn() => $p->fetch($this->refCtx(), $this->utc('2026-01-30 12:00:00'), $this->utc('2026-02-01'))));
        $this->assertSame('sync_window_incomplete', $this->coreCode(fn() => $p->fetch($this->refCtx(), $this->utc('2026-01-01'), $this->utc('2026-03-01'))));
        $this->assertSame('sync_binding_mismatch', $this->coreCode(fn() => $p->fetch($this->refCtx(null), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        $usd = new BankConnectionContext(1, 7, 'sicoob', 'USD', 'sicoob/space-1/account-7', '12345');
        $this->assertSame('sync_binding_mismatch', $this->coreCode(fn() => $p->fetch($usd, $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        $this->assertSame([], $calls);
    }

    public function testCoreFailureCodesAreClosedAndUnchained(): void {
        $this->assertSame('sync_binding_mismatch', $this->coreCode(fn() => (new SicoobProvider(
            fn() => throw new DomainException('bank_account_number_not_verified'), true))
            ->fetch($this->refCtx('99999'), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        foreach (['bank_credentials_not_configured', 'bank_secret_file_unavailable', 'bank_mtls_key_mismatch',
            'bank_mtls_certificate_expired', 'bank_credential_generation_changed'] as $raw) {
            $this->assertSame('sync_reader_unavailable', $this->coreCode(fn() => (new SicoobProvider(
                fn() => throw new DomainException($raw), true))
                ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))), $raw);
        }
        $this->assertSame('sync_reader_unavailable', $this->coreCode(fn() => (new SicoobProvider(fn() => null, true))
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        $http = [429 => 'sync_rate_limited', 401 => 'sync_access_rejected', 403 => 'sync_access_rejected',
            503 => 'sync_provider_unavailable', 0 => 'sync_provider_unavailable', 418 => 'sync_provider_failed'];
        foreach ($http as $status => $expected) {
            $calls = [];
            $this->assertSame($expected, $this->coreCode(fn() => $this->core(
                [new \OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure($status, '30', true)], $calls)
                ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))), (string)$status);
        }
        $calls = [];
        $this->assertSame('sync_provider_unavailable', $this->coreCode(fn() => $this->core(
            [new RuntimeException('SECRET https://x token=abc')], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        $bad = ['resultado' => ['transacoes' => [['transactionId' => 'x', 'data' => '2026-01-30', 'valor' => '1,00', 'descricao' => 'No direction']]]];
        $this->assertSame('sync_review_required', $this->coreCode(fn() => $this->core([$bad], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        $this->assertSame('sync_provider_failed', $this->coreCode(fn() => $this->core([['resultado' => []]], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
    }

    public function testCoreCodePassThroughIsExactMembershipOnly(): void {
        foreach (['sync_x secret', 'sync_rate_limited ', 'sync_', 'sync_rate_limitedX'] as $leak) {
            $this->assertSame('sync_provider_failed', $this->coreCode(fn() => (new SicoobProvider(
                fn() => throw new DomainException($leak), true))
                ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))), $leak);
        }
        $this->assertSame('sync_rate_limited', $this->coreCode(fn() => (new SicoobProvider(
            fn() => throw new DomainException('sync_rate_limited'), true))
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
    }

    public function testReaderBoundToDifferentProviderAccountRefIsDeniedWithoutReading(): void {
        $calls = [];
        $stale = new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7', '99999');
        $p = new SicoobProvider(function () use ($stale, &$calls) {
            return new class($stale, $calls) implements SicoobStatementReader {
                public function __construct(private BankConnectionContext $b, private array &$calls) {
                }
                public function boundContext(): BankConnectionContext {
                    return $this->b;
                }
                public function read(int $year, int $month, int $startDay, int $endDay): array {
                    $this->calls[] = [$year, $month];
                    return ['resultado' => ['transacoes' => []]];
                }
            };
        }, true);
        $this->assertSame('sync_binding_mismatch',
            $this->coreCode(fn() => $p->fetch($this->refCtx('12345'), $this->utc('2026-01-30'), $this->utc('2026-01-31'))));
        $this->assertSame([], $calls);
        $matching = $this->core([$this->resp('a', '2026-01-30')], $calls);
        $this->assertCount(1, $matching->fetch($this->refCtx('12345'), $this->utc('2026-01-30'), $this->utc('2026-01-31')));
    }

    public function testFractionalSecondEndpointsAreNotMidnight(): void {
        $calls = [];
        $frac = new DateTimeImmutable('2026-01-30T00:00:00.500000Z');
        $p = $this->core([$this->resp('a', '2026-01-30')], $calls);
        $this->assertSame('sync_window_incomplete',
            $this->coreCode(fn() => $p->fetch($this->refCtx(), $frac, $this->utc('2026-01-31'))));
        $this->assertSame('sync_window_incomplete',
            $this->coreCode(fn() => $p->fetch($this->refCtx(), $this->utc('2026-01-30'), new DateTimeImmutable('2026-01-31T00:00:00.000001Z'))));
        $this->assertSame([], $calls);
        $this->assertCount(1, $this->core([$this->resp('a', '2026-01-30')], $calls)
            ->fetch($this->refCtx(), $this->utc('2026-01-30'), $this->utc('2026-01-31')));
        $this->expectException(\InvalidArgumentException::class);
        (new SicoobProvider(fn($c) => $this->reader($c, [])))->fetch($this->ctx(), $frac, new DateTimeImmutable('2026-01-31'));
    }

    public function testDefaultModeKeepsOriginalInclusiveBehavior(): void {
        $p = new SicoobProvider(fn($c) => $this->reader($c, [$this->resp('a', '2026-01-31')]));
        $this->assertCount(1, $p->fetch($this->ctx(), new DateTimeImmutable('2026-01-31'), new DateTimeImmutable('2026-01-31')));
    }
}
