<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Injectable read-only transport boundary. An implementation is bound to exactly
 * one authorized context, resolves its own secrets outside this app's context
 * objects and must never perform payments, Pix execution or any write.
 */
interface SicoobStatementReader {
    /** The exact context this reader is authorized for. */
    public function boundContext(): BankConnectionContext;

    /**
     * Returns the decoded Sicoob Conta Corrente v4 statement for one calendar
     * month window (startDay..endDay inclusive).
     * @return array<string,mixed>
     */
    public function read(int $year, int $month, int $startDay, int $endDay): array;
}
