<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobConnector;
use OCA\LibreFinanceSicoob\Provider\SicoobPixPaymentProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/** The one registered object: identity and every capability, each answered by its own class. */
final class SicoobConnectorTest extends TestCase {
    private function ctx(): BankConnectionContext {
        return new BankConnectionContext(1, 20, 'sicoob', 'BRL', 'sicoob/space-1/account-20', '12345');
    }

    private static function code(callable $call): string {
        try {
            $call();
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        return 'no exception';
    }

    public function testOneObjectWithEveryCapabilityAndTheSicoobIdentity(): void {
        $connector = SicoobConnector::create(static fn () => null);
        foreach ([BankProviderInterface::class, PixProviderInterface::class, BalanceProviderInterface::class,
            ChargeProviderInterface::class, OutboundPaymentProviderInterface::class] as $interface) {
            $this->assertInstanceOf($interface, $connector);
        }
        $this->assertSame(['librefinance_sicoob', 'sicoob', 'Sicoob'], [$connector->appId(), $connector->id(), $connector->name()]);
        $this->assertSame('America/Sao_Paulo', $connector->bankTimeZone());
        $statements = new SicoobProvider(static fn () => null, true);
        $this->assertSame([$statements->appId(), $statements->id(), $statements->name()],
            [$connector->appId(), $connector->id(), $connector->name()]);
    }

    public function testEachCapabilityAnswersExactlyAsItsOwnClass(): void {
        $resolver = static fn () => null;
        $connector = SicoobConnector::create($resolver);
        $ctx = $this->ctx();
        $from = new DateTimeImmutable('2026-12-01T00:00:00Z');
        $through = new DateTimeImmutable('2026-12-02T00:00:00Z');
        $pairs = [
            [fn () => (new SicoobProvider($resolver, true))->fetch($ctx, $from, $through), fn () => $connector->fetch($ctx, $from, $through)],
            [fn () => (new SicoobPixProvider($resolver))->receivedPix($ctx, $from, $through), fn () => $connector->receivedPix($ctx, $from, $through)],
            [fn () => (new SicoobBalanceProvider($resolver))->currentBalance($ctx), fn () => $connector->currentBalance($ctx)],
            [fn () => (new SicoobChargeProvider($resolver))->chargeMethods($ctx), fn () => $connector->chargeMethods($ctx)],
        ];
        foreach ($pairs as [$own, $registered]) {
            $this->assertSame(self::code($own), self::code($registered));
        }
        $this->assertSame('sync_reader_unavailable', self::code(fn () => $connector->fetch($ctx, $from, $through)));
        $this->assertSame('balance_provider_unavailable', self::code(fn () => $connector->currentBalance($ctx)));
        $this->assertSame((new SicoobPixPaymentProvider($resolver))->outboundCapabilities($ctx), $connector->outboundCapabilities($ctx));
    }
}
