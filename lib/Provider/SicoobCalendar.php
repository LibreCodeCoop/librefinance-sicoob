<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

/**
 * Sicoob's own calendar: statement booking dates, Pix and boleto due dates and
 * payment scheduling dates are Brasília calendar days. Every provider declares
 * it to the core (BankTimeZoneInterface); nothing else in this app names a zone.
 */
final class SicoobCalendar {
    public const TIMEZONE = 'America/Sao_Paulo';

    public static function zone(): \DateTimeZone {
        return new \DateTimeZone(self::TIMEZONE);
    }
}
