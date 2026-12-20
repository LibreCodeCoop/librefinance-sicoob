<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Pix Pagamentos v3 (outgoing Pix) boundary bound to one authorized context.
 * Returns the decoded bank payloads; mapping and failure codes belong to the
 * provider. sendPixPaymentBatch() MOVES MONEY.
 */
interface SicoobPixPaymentReader {
    public function boundContext(): BankConnectionContext;

    /**
     * The connection's own account as "origem" (SicoobPaymentOrigin::fromJson()).
     * Throws bank_payment_origin_not_configured or bank_payment_origin_invalid.
     * @return array<string,string>
     */
    public function paymentOrigin(): array;

    /** @return array<string,mixed> GET /pagamentos/lotes/{idLote}; SicoobHttpFailure(404) when unknown. */
    public function pixPaymentBatch(string $batchId): array;

    /**
     * POST /pagamentos/lotes/{idLote}. Throws bank_pix_payment_not_sent or
     * bank_pix_payment_access_rejected when nothing was sent.
     * @param array{lote: list<array<string,mixed>>} $body
     * @return array<string,mixed>
     */
    public function sendPixPaymentBatch(string $batchId, array $body): array;

    /** @return array<string,mixed> GET /pagamentos/pix/{endToEndId}. */
    public function pixPayment(string $endToEndId): array;
}
