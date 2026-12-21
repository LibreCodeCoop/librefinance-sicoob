<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * The Sicoob connector registered with the core: one object with every
 * capability (statements, Pix and refunds, balance, charges, outgoing Pix).
 * Each capability is its own class over the same scoped reader; this is the
 * only place that puts them together.
 */
final class SicoobConnector {
    public const APP_ID = 'librefinance_sicoob';
    public const ID = 'sicoob';
    public const NAME = 'Sicoob';
    /** Sicoob statement days and due dates follow Brasília. */
    public const TIME_ZONE = SicoobPixPaymentProvider::BANK_TIMEZONE;

    private function __construct() {
    }

    /**
     * @param Closure(BankConnectionContext):?object $resolver scoped reader of one authorized connection
     */
    public static function create(Closure $resolver): BankConnector {
        return new BankConnector(self::APP_ID, self::ID, self::NAME,
            statements: new SicoobProvider($resolver, true),
            pix: new SicoobPixProvider($resolver),
            balance: new SicoobBalanceProvider($resolver),
            charges: new SicoobChargeProvider($resolver),
            payments: new SicoobPixPaymentProvider($resolver),
            timeZone: self::TIME_ZONE);
    }
}
