<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Standard Pix API (BACEN v2) boundary bound to one authorized context. Returns
 * the decoded bank payloads; mapping and failure codes belong to the provider.
 * pixRefund() is the only call in this app that moves money.
 */
interface SicoobPixReader {
    public function boundContext(): BankConnectionContext;

    /** @return list<array<string,mixed>> Received Pix with horario in [$start, $end). */
    public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array;

    /** @return array<string,mixed> */
    public function pixByEndToEndId(string $endToEndId): array;

    /** @return array<string,mixed> */
    public function pixRefund(string $endToEndId, string $refundId, int $amountCents, string $description): array;

    /** @return array<string,mixed> */
    public function pixRefundStatus(string $endToEndId, string $refundId): array;
}
