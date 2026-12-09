<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: bounded-window handling adapted from LibreCodeCoop/banking-connectors,
 * revision c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobProvider.php (AGPL-3.0-or-later).
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use RuntimeException;
use Throwable;

/** Read-only Sicoob provider; reader is resolved per exact authorized context. */
final class SicoobProvider implements BankProviderInterface {
    public const PROVIDER_ID = 'sicoob';
    public const APP_ID = 'librefinance_sicoob';

    /** @param Closure(BankConnectionContext):?SicoobStatementReader $readerResolver */
    public function __construct(private readonly Closure $readerResolver) {
    }

    public function appId(): string {
        return self::APP_ID;
    }

    public function id(): string {
        return self::PROVIDER_ID;
    }

    public function name(): string {
        return 'Sicoob';
    }

    /** @return list<\OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry> */
    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        if ($context->providerId !== self::PROVIDER_ID || $context->currency !== 'BRL') {
            throw new DomainException('bank_binding_scope_mismatch');
        }
        if ($from->format('H:i:s') !== '00:00:00' || $through->format('H:i:s') !== '00:00:00') {
            throw new InvalidArgumentException('date_only_required');
        }
        // Single calendar-date convention: each endpoint's own wall-clock date
        // (as written in its timezone) is the requested day. Both are rebuilt
        // at UTC midnight so offsets never shift, add or drop a day.
        $utc = new \DateTimeZone('UTC');
        $from = new DateTimeImmutable($from->format('Y-m-d') . ' 00:00:00', $utc);
        $through = new DateTimeImmutable($through->format('Y-m-d') . ' 00:00:00', $utc);
        if ($from > $through || (int)$from->diff($through)->format('%a') > 35) {
            throw new InvalidArgumentException('invalid_polling_window');
        }

        $reader = ($this->readerResolver)($context);
        if (!$reader instanceof SicoobStatementReader) {
            throw new RuntimeException('sicoob_reader_unavailable');
        }
        $bound = $reader->boundContext();
        if ($bound->spaceId !== $context->spaceId
            || $bound->bankAccountId !== $context->bankAccountId
            || $bound->providerId !== $context->providerId
            || $bound->currency !== $context->currency
            || $bound->credentialReference !== $context->credentialReference) {
            throw new DomainException('bank_binding_scope_mismatch');
        }

        $mapper = new SicoobStatementMapper();
        $entries = [];
        $seen = [];
        $cursor = $from;
        while ($cursor <= $through) {
            $lastDay = $cursor->modify('last day of this month');
            $end = $lastDay < $through ? $lastDay : $through;
            try {
                $response = $reader->read(
                    (int)$cursor->format('Y'),
                    (int)$cursor->format('m'),
                    (int)$cursor->format('d'),
                    (int)$end->format('d'),
                );
            } catch (Throwable) {
                throw new RuntimeException('sicoob_transport_unavailable');
            }
            $mapped = $mapper->map($response);
            if ($mapped['rejected'] !== []) {
                throw new RuntimeException('bank_statement_requires_review');
            }
            foreach ($mapped['entries'] as $entry) {
                if ($entry->date < $cursor->format('Y-m-d') || $entry->date > $end->format('Y-m-d')) {
                    throw new RuntimeException('bank_statement_outside_requested_window');
                }
                if (isset($seen[$entry->externalId])) {
                    throw new RuntimeException('bank_statement_duplicate_identity');
                }
                $seen[$entry->externalId] = true;
                $entries[] = $entry;
            }
            $cursor = $end->modify('+1 day');
        }
        return $entries;
    }
}
