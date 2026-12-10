<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use RuntimeException;

/** Fail-closed default: no transport, credential or network is configured. */
final class UnavailableSicoobStatementReader implements SicoobStatementReader {
    public function boundContext(): BankConnectionContext {
        throw new RuntimeException('sicoob_reader_unavailable');
    }

    public function read(int $year, int $month, int $startDay, int $endDay): array {
        throw new RuntimeException('sicoob_reader_unavailable');
    }
}
