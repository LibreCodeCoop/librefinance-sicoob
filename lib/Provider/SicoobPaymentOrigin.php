<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use DomainException;

/**
 * The connection's own account as Pix Pagamentos wants it in "origem". The
 * account number is always the verified `account-number` of the connection;
 * the rest comes from the operator-provided `payment-origin.json` next to it:
 *
 *   {"ispb": "<8 chars>", "branch": "<1-4 digits>", "accountType": "checking",
 *    "holderTaxId": "<CPF or CNPJ, no punctuation>", "holderName": "<optional>"}
 *
 * Nothing is guessed: a missing or invalid field fails closed with
 * bank_payment_origin_invalid.
 */
final class SicoobPaymentOrigin {
    /** Core account types (PaymentDestination::ACCOUNT_TYPES) to Pix Pagamentos "tipo". */
    public const ACCOUNT_TYPES = ['checking' => 'CORRENTE', 'savings' => 'POUPANCA', 'salary' => 'SALARIO',
        'payment' => 'CONTAPAGAMENTO'];
    /** Pix Pagamentos "nome": letters (Latin-1 accents), apostrophe, hyphen and space, 1-140. */
    public const NAME_PATTERN = "/^[A-Za-z\u{00C0}-\u{00D6}\u{00D8}-\u{00F6}\u{00F8}-\u{00FF}' -]{1,140}$/uD";
    public const TAX_ID_PATTERN = '/^([0-9]{11}|[0-9A-Z]{12}[0-9]{2})$/D';
    private const KEYS = ['ispb', 'branch', 'accountType', 'holderTaxId', 'holderName'];

    /**
     * Pure rule: the "origem" object, or bank_payment_origin_invalid.
     * @return array{cpfCnpj: string, nome?: string, ispb: string, conta: string, agencia: string, tipo: string}
     */
    public static function fromJson(string $json, string $accountNumber): array {
        try {
            $data = strlen($json) <= 4096 ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $data = null;
        }
        if (!is_array($data) || array_is_list($data) || array_diff(array_keys($data), self::KEYS) !== []) {
            throw new DomainException('bank_payment_origin_invalid');
        }
        $ispb = $data['ispb'] ?? null;
        $branch = $data['branch'] ?? null;
        $type = $data['accountType'] ?? null;
        $taxId = $data['holderTaxId'] ?? null;
        $name = $data['holderName'] ?? null;
        if (!is_string($ispb) || !preg_match('/^[0-9A-Z]{8}$/D', $ispb)
            || !is_string($branch) || !preg_match('/^[0-9]{1,4}$/D', $branch)
            || !is_string($type) || !isset(self::ACCOUNT_TYPES[$type])
            || !is_string($taxId) || !preg_match(self::TAX_ID_PATTERN, $taxId)
            || ($name !== null && (!is_string($name) || !preg_match(self::NAME_PATTERN, $name) || trim($name) !== $name))
            || !preg_match('/^[0-9]{1,20}$/D', $accountNumber)) {
            throw new DomainException('bank_payment_origin_invalid');
        }
        $origin = ['cpfCnpj' => $taxId];
        if ($name !== null) {
            $origin['nome'] = $name;
        }
        return $origin + ['ispb' => $ispb, 'conta' => $accountNumber, 'agencia' => $branch, 'tipo' => self::ACCOUNT_TYPES[$type]];
    }
}
