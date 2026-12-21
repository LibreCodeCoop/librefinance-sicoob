<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use OCA\LibreFinance\Domain\Banking\BankCalendar;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinanceSicoob\Provider\SicoobCalendar;
use OCA\LibreFinanceSicoob\Provider\SicoobConnector;
use PHPUnit\Framework\TestCase;

final class SicoobCalendarTest extends TestCase {
    public function testTheRegisteredConnectorDeclaresTheBrasiliaCalendarToTheCore(): void {
        $connector = SicoobConnector::create(static fn () => null);
        $this->assertInstanceOf(BankTimeZoneInterface::class, $connector);
        $this->assertSame('America/Sao_Paulo', $connector->bankTimeZone());
        $this->assertSame('America/Sao_Paulo', BankCalendar::providerZone($connector)?->getName());
    }

    public function testCalendarZone(): void {
        // 2026-12-20 01:30 UTC is still the 19th at the bank.
        $this->assertSame('2026-12-19', (new \DateTimeImmutable('@1797730200'))->setTimezone(SicoobCalendar::zone())->format('Y-m-d'));
    }
}
