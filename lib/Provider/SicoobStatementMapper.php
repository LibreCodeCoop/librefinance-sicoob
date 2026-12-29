<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobStatementMapper.php (AGPL-3.0-or-later). Akaunting
 * runtime types were replaced by the LibreFinance BankStatementEntry contract.
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;

/** Stateless parser of Sicoob Conta Corrente v4 statements; no network or writes. */
final class SicoobStatementMapper {
    /**
     * Credit is positive and debit negative, in exact BRL minor units.
     * @param array<string,mixed> $response
     * @return array{entries:list<BankStatementEntry>,rejected:list<array{index:int,reason:string}>}
     */
    public function map(array $response): array {
        $list = $response['resultado']['transacoes'] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidArgumentException('missing_transaction_list');
        }
        $seen = [];
        $entries = [];
        $rejected = [];
        foreach ($list as $index => $row) {
            try {
                if (!is_array($row)) {
                    throw new InvalidArgumentException('invalid_record');
                }
                $id = $row['transactionId'] ?? null;
                if (!is_string($id) || trim($id) === '') {
                    throw new InvalidArgumentException('missing_stable_bank_id');
                }
                if (isset($seen[$id])) {
                    throw new InvalidArgumentException('duplicate_bank_id_in_response');
                }
                $sign = match (strtoupper(trim((string)($row['tipo'] ?? '')))) {
                    'C', 'CR', 'CREDITO', 'CRÉDITO' => 1,
                    'D', 'DB', 'DEBITO', 'DÉBITO' => -1,
                    default => throw new InvalidArgumentException('unknown_direction'),
                };
                $description = self::safeDescription($row['descricao'] ?? null);
                if ($description === null) {
                    throw new InvalidArgumentException('invalid_description');
                }
                $entry = new BankStatementEntry(
                    $id,
                    self::parseDate($row['data'] ?? null),
                    $sign * self::parseMoney($row['valor'] ?? null),
                    $description,
                    self::counterparty($row['descInfComplementar'] ?? null),
                );
                $seen[$id] = true;
                $entries[] = $entry;
            } catch (InvalidArgumentException $e) {
                $rejected[] = ['index' => (int)$index, 'reason' => $e->getMessage()];
            }
        }
        return ['entries' => $entries, 'rejected' => $rejected];
    }

    private static function safeDescription(mixed $description): ?string {
        if (!is_string($description) || !preg_match('//u', $description)) {
            return null;
        }
        $description = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $description) ?? '');
        return $description !== '' && strlen($description) <= 240 ? $description : null;
    }

    /**
     * Name of who paid or was paid, from the complementary text ("A|@B|@C"): the
     * favored or remitting party of a transfer, else the name written right before
     * a tax id. Null when the bank tells none; it never rejects the entry.
     */
    private static function counterparty(mixed $text): ?string {
        if (!is_string($text) || !preg_match('//u', $text)) {
            return null;
        }
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $parts = array_map(static fn(string $part): string => trim(ltrim(trim($part), '@')), explode('|', $text));
        $name = null;
        if (preg_match('/^(?:FAV|REM)\.?:\s*(.*)$/iu', $parts[0], $match)) {
            // Never the other names of the text: they belong to the other side.
            $name = $match[1];
        } else {
            foreach ($parts as $index => $part) {
                if ($index > 0 && preg_match('/^[\d*][\d*.\/ -]{9,}$/', $part)) {
                    // The first part of a Pix names the operation ("Pagamento Pix"), not a person.
                    $name = $index === 1 && preg_match('/^pix\b|\bpix$/iu', $parts[0]) ? null : $parts[$index - 1];
                    break;
                }
            }
        }
        return $name !== null && preg_match('/\pL/u', $name) ? trim(mb_substr($name, 0, 160)) : null;
    }

    private static function parseDate(mixed $input): string {
        // NUL bytes make createFromFormat() throw ValueError, not a rejection.
        if (!is_string($input) || str_contains($input, "\0")) {
            throw new InvalidArgumentException('invalid_date');
        }
        foreach ([
            '!Y-m-d' => 'Y-m-d', '!d/m/Y' => 'd/m/Y',
            '!Y-m-d\TH:i' => 'Y-m-d\TH:i',
            '!Y-m-d\TH:i:s' => 'Y-m-d\TH:i:s',
        ] as $pattern => $expected) {
            $date = DateTimeImmutable::createFromFormat($pattern, $input);
            if ($date && $date->format($expected) === $input) {
                return $date->format('Y-m-d');
            }
        }
        throw new InvalidArgumentException('invalid_date');
    }

    private static function parseMoney(mixed $amount): int {
        if (!is_string($amount)) {
            throw new InvalidArgumentException('invalid_amount');
        }
        $amount = trim($amount);
        if (preg_match('/^[0-9]{1,3}(?:\.[0-9]{3})+,[0-9]{2}$/', $amount)) {
            $amount = str_replace(',', '.', str_replace('.', '', $amount));
        } elseif (preg_match('/^[0-9]+,[0-9]{2}$/', $amount)) {
            $amount = str_replace(',', '.', $amount);
        } elseif (!preg_match('/^[0-9]+\.[0-9]{2}$/', $amount)) {
            throw new InvalidArgumentException('invalid_amount');
        }
        [$major, $fraction] = explode('.', $amount);
        if (strlen($major) > 14) {
            throw new InvalidArgumentException('amount_overflow');
        }
        $cents = (int)$major * 100 + (int)$fraction;
        if ($cents <= 0) {
            throw new InvalidArgumentException('invalid_amount');
        }
        return $cents;
    }
}
