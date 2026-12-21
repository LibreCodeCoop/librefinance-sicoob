<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use OCA\LibreFinance\Domain\Banking\BankCalendar;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobCalendar;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobPixPaymentProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use PHPUnit\Framework\TestCase;

final class SicoobCalendarTest extends TestCase {
    /** @return list<array{0:class-string}> */
    public static function providers(): array {
        return [[SicoobProvider::class], [SicoobPixProvider::class], [SicoobChargeProvider::class],
            [SicoobBalanceProvider::class], [SicoobPixPaymentProvider::class]];
    }

    /** @dataProvider providers */
    #[\PHPUnit\Framework\Attributes\DataProvider('providers')]
    public function testEveryProviderDeclaresTheBrasiliaCalendarToTheCore(string $class): void {
        $provider = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $this->assertInstanceOf(BankTimeZoneInterface::class, $provider);
        $this->assertSame('America/Sao_Paulo', $provider->bankTimeZone());
        $this->assertSame('America/Sao_Paulo', BankCalendar::providerZone($provider)?->getName());
    }

    public function testCalendarZone(): void {
        // 2026-12-20 01:30 UTC is still the 19th at the bank.
        $this->assertSame('2026-12-19', (new \DateTimeImmutable('@1797730200'))->setTimezone(SicoobCalendar::zone())->format('Y-m-d'));
    }
}
