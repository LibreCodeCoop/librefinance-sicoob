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
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceReader;
use OCA\LibreFinanceSicoob\Provider\SicoobHttpFailure;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Synthetic payloads only: no network, no real balance or secrets. */
final class SicoobBalanceProviderTest extends TestCase {
    protected function setUp(): void {
        if (!interface_exists(BalanceProviderInterface::class)) {
            $this->markTestSkipped('LibreFinance core with the balance capability is not loaded.');
        }
    }

    private function ctx(?string $ref = '12345'): BankConnectionContext {
        return new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7', $ref);
    }

    private function provider(mixed $answer, ?BankConnectionContext $bound = null, int &$calls = 0): SicoobBalanceProvider {
        $reader = new class($bound ?? $this->ctx(), $answer, $calls) implements SicoobBalanceReader {
            public function __construct(private BankConnectionContext $b, private mixed $a, private int &$calls) {
            }
            public function boundContext(): BankConnectionContext {
                return $this->b;
            }
            public function balance(): array {
                $this->calls++;
                if ($this->a instanceof \Throwable) {
                    throw $this->a;
                }
                return $this->a;
            }
        };
        $resolver = static fn (BankConnectionContext $c): object => $reader;
        $statements = new SicoobProvider(static fn (BankConnectionContext $c) => null, true);
        return new SicoobBalanceProvider(new SicoobPixProvider($statements, $resolver), $resolver, static fn (): int => 1797681600);
    }

    public function testReadsBalanceBlockedAndLimitExactly(): void {
        $balance = $this->provider(['mensagens' => [], 'resultado' => ['saldo' => '12345.67', 'saldoLimite' => '1000.00', 'saldoBloqueado' => '0.50']])
            ->currentBalance($this->ctx());
        $this->assertSame(1234567, $balance->balanceMinor);
        $this->assertSame(100000, $balance->limitMinor);
        $this->assertSame(50, $balance->blockedMinor);
        $this->assertSame(1797681600, $balance->asOf);
    }

    public function testNegativeAndShortDecimals(): void {
        $this->assertSame(-1205, SicoobBalanceProvider::signedCents('-12.05'));
        $this->assertSame(1250, SicoobBalanceProvider::signedCents('12.5'));
        $this->assertSame(1200, SicoobBalanceProvider::signedCents('12'));
    }

    /** @return list<array{0:mixed}> */
    public static function badAmounts(): array {
        return [[12.34], ['12,34'], ['1.234'], [''], ['abc'], [null], [['x']]];
    }

    /** @dataProvider badAmounts */
    #[\PHPUnit\Framework\Attributes\DataProvider('badAmounts')]
    public function testMalformedAmountsFailClosed(mixed $value): void {
        $this->expectException(RuntimeException::class);
        SicoobBalanceProvider::signedCents($value);
    }

    public function testMissingBalanceIsUnavailable(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('balance_provider_unavailable');
        $this->provider(['resultado' => ['saldoLimite' => '0.00']])->currentBalance($this->ctx());
    }

    public function testFailureCodes(): void {
        foreach ([429 => 'balance_rate_limited', 401 => 'balance_access_rejected', 403 => 'balance_access_rejected',
            500 => 'balance_provider_unavailable'] as $status => $code) {
            try {
                $this->provider(new SicoobHttpFailure($status))->currentBalance($this->ctx());
                $this->fail('expected ' . $code);
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    public function testBindingIsCheckedBeforeAnyCall(): void {
        $calls = 0;
        foreach ([[$this->ctx(null), null], [$this->ctx(), $this->ctx('99999')]] as [$ctx, $bound]) {
            try {
                $this->provider(['resultado' => ['saldo' => '1.00']], $bound, $calls)->currentBalance($ctx);
                $this->fail('expected binding mismatch');
            } catch (DomainException $e) {
                $this->assertSame('balance_binding_mismatch', $e->getMessage());
            }
        }
        $this->assertSame(0, $calls);
    }

    public function testResolverBindingFailuresAreBindingMismatches(): void {
        foreach (['bank_account_number_not_verified' => 'balance_binding_mismatch',
            'bank_credential_scope_mismatch' => 'balance_binding_mismatch',
            'something_else' => 'balance_provider_unavailable'] as $reason => $code) {
            $resolver = static fn (BankConnectionContext $c): object => throw new RuntimeException($reason);
            $statements = new SicoobProvider(static fn (BankConnectionContext $c) => null, true);
            $p = new SicoobBalanceProvider(new SicoobPixProvider($statements, $resolver), $resolver, static fn (): int => 1797681600);
            try {
                $p->currentBalance($this->ctx());
                $this->fail('expected ' . $code);
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    public function testIdentityIsDelegated(): void {
        $p = $this->provider(['resultado' => ['saldo' => '1.00']]);
        $this->assertSame(['librefinance_sicoob', 'sicoob', 'Sicoob'], [$p->appId(), $p->id(), $p->name()]);
    }
}
