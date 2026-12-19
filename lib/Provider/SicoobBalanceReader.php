<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/** Current account balance (conta-corrente GET /saldo) bound to one authorized context. Read-only. */
interface SicoobBalanceReader {
    public function boundContext(): BankConnectionContext;

    /** @return array<string,mixed> the decoded bank payload */
    public function balance(): array;
}
