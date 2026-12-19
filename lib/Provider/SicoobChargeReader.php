<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Pix charges (BACEN cob/cobv) and boletos (Cobrança Bancária v3) bound to one
 * authorized context. Returns the decoded bank payloads; mapping and failure
 * codes belong to the provider. Charges collect money; nothing here pays out.
 */
interface SicoobChargeReader {
    public function boundContext(): BankConnectionContext;

    /** @return array{pixKey:?string,boletoClientNumber:?string} */
    public function chargeSettings(): array;

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function pixChargeCreate(string $kind, string $txid, array $body): array;

    /** @return array<string,mixed> */
    public function pixCharge(string $kind, string $txid): array;

    /** @return array<string,mixed> */
    public function pixChargeCancel(string $kind, string $txid): array;

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function boletoCreate(array $body): array;

    /** @return array<string,mixed> */
    public function boleto(string $clientNumber, string $nossoNumero): array;

    /** @return array<string,mixed> */
    public function boletosByPayer(string $clientNumber, string $taxId, int $situation, string $from, string $to): array;

    /** @return array<string,mixed> */
    public function boletoCancel(string $clientNumber, string $nossoNumero): array;
}
