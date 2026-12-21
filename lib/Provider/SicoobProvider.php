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
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use RuntimeException;
use Throwable;

/** Read-only Sicoob provider; reader is resolved per exact authorized context. */
final class SicoobProvider implements BankProviderInterface, BankTimeZoneInterface {
    public const PROVIDER_ID = 'sicoob';
    public const APP_ID = 'librefinance_sicoob';

    /**
     * Raw provider-text codes of the reader/transport/credential layers mapped to the
     * closed BankProviderInterface codes. Anything not listed is sync_provider_failed.
     */
    private const CORE_CODE_MAP = [
        'bank_account_number_not_verified' => 'sync_binding_mismatch',
        'bank_credential_scope_mismatch' => 'sync_binding_mismatch',
        'bank_binding_scope_mismatch' => 'sync_binding_mismatch',
        'bank_statement_requires_review' => 'sync_review_required',
        'bank_statement_outside_requested_window' => 'sync_result_out_of_window',
        'sicoob_reader_unavailable' => 'sync_reader_unavailable',
        'bank_credentials_not_configured' => 'sync_reader_unavailable',
        'bank_secret_mount_unavailable' => 'sync_reader_unavailable',
        'bank_secret_file_unavailable' => 'sync_reader_unavailable',
        'bank_secret_file_invalid' => 'sync_reader_unavailable',
        'bank_secret_permissions_unsafe' => 'sync_reader_unavailable',
        'bank_client_identity_invalid' => 'sync_reader_unavailable',
        'bank_account_identity_invalid' => 'sync_reader_unavailable',
        'bank_mtls_certificate_invalid' => 'sync_reader_unavailable',
        'bank_mtls_certificate_expired' => 'sync_reader_unavailable',
        'bank_mtls_key_invalid' => 'sync_reader_unavailable',
        'bank_mtls_key_mismatch' => 'sync_reader_unavailable',
        'bank_credential_generation_changed' => 'sync_reader_unavailable',
        'bank_api_rate_limited' => 'sync_rate_limited',
        'bank_api_unauthorized' => 'sync_access_rejected',
        'bank_api_forbidden' => 'sync_access_rejected',
        'bank_api_temporarily_unavailable' => 'sync_provider_unavailable',
        'bank_api_network_failed' => 'sync_provider_unavailable',
        'sicoob_transport_unavailable' => 'sync_provider_unavailable',
    ];

    /**
     * @param Closure(BankConnectionContext):?SicoobStatementReader $readerResolver
     * @param bool $coreContract true: fetch() follows the core BankProviderInterface contract
     *        (half-open [from, through) window, closed sync_* failure codes, no chaining).
     *        false keeps the original inclusive-end, raw-code behavior.
     */
    public function __construct(private readonly Closure $readerResolver, private readonly bool $coreContract = false) {
    }

    /** Closed codes of BankProviderInterface (provider codes and core compatibility codes). */
    private const CLOSED_CODES = [
        'sync_rate_limited', 'sync_access_rejected', 'sync_provider_unavailable', 'sync_binding_mismatch',
        'sync_review_required', 'sync_reader_unavailable',
        'sync_evidence_conflict', 'sync_result_invalid', 'sync_result_too_large', 'sync_result_out_of_window',
        'sync_staging_unverified', 'sync_connection_inactive', 'sync_history_invalid', 'sync_provider_failed',
        'sync_window_incomplete', 'sync_lease_held', 'sync_lease_stale',
    ];

    /** Pure rule: closed core code for a provider-layer failure; nothing of the input is kept. */
    public static function coreFailureCode(Throwable $e): string {
        $code = $e->getMessage();
        if ($e instanceof DomainException && in_array($code, self::CLOSED_CODES, true)) {
            return $code;
        }
        return self::CORE_CODE_MAP[$code] ?? 'sync_provider_failed';
    }

    /** Exact whole-day instant: no time of day and no fraction of a second. */
    private static function isMidnight(DateTimeImmutable $d): bool {
        return $d->format('H:i:s.u') === '00:00:00.000000';
    }

    public function appId(): string {
        return self::APP_ID;
    }

    public function id(): string {
        return self::PROVIDER_ID;
    }

    /** Sicoob's calendar for booking, due and scheduling dates (core BankCalendar). */
    public function bankTimeZone(): string {
        return SicoobCalendar::TIMEZONE;
    }

    public function name(): string {
        return 'Sicoob';
    }

    /** @return list<\OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry> */
    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        if ($this->coreContract) {
            return $this->fetchForCore($context, $from, $through);
        }
        if ($context->providerId !== self::PROVIDER_ID || $context->currency !== 'BRL') {
            throw new DomainException('bank_binding_scope_mismatch');
        }
        if (!self::isMidnight($from) || !self::isMidnight($through)) {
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
        return $this->load($context, $from, $through, false);
    }

    /**
     * Core contract: [from, through) are whole UTC days (through exclusive), so the last
     * requested statement day is through - 1 day. Fails closed with exact closed codes only.
     *
     * @return list<\OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry>
     */
    private function fetchForCore(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        try {
            if ($context->providerId !== self::PROVIDER_ID || $context->currency !== 'BRL') {
                throw new DomainException('sync_binding_mismatch');
            }
            if ($context->providerAccountRef === null) {
                // Legacy connection: ownership is never inferred.
                throw new DomainException('sync_binding_mismatch');
            }
            if (!self::isMidnight($from) || !self::isMidnight($through)) {
                throw new DomainException('sync_window_incomplete');
            }
            $utc = new \DateTimeZone('UTC');
            $from = new DateTimeImmutable($from->format('Y-m-d') . ' 00:00:00', $utc);
            $through = new DateTimeImmutable($through->format('Y-m-d') . ' 00:00:00', $utc);
            if ($from >= $through || (int)$from->diff($through)->format('%a') > 35) {
                throw new DomainException('sync_window_incomplete');
            }
            return $this->load($context, $from, $through->modify('-1 day'), true);
        } catch (Throwable $e) {
            // Fresh exception: provider text, paths and payloads are never chained.
            throw new DomainException(self::coreFailureCode($e));
        }
    }

    /**
     * @param bool $keepReadCode true: a read failure keeps its own safe code (core mode);
     *        false: every read failure is sicoob_transport_unavailable (original behavior).
     * @return list<\OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry>
     */
    private function load(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through, bool $keepReadCode): array {
        $reader = ($this->readerResolver)($context);
        if (!$reader instanceof SicoobStatementReader) {
            throw new RuntimeException('sicoob_reader_unavailable');
        }
        $bound = $reader->boundContext();
        if ($bound->spaceId !== $context->spaceId
            || $bound->bankAccountId !== $context->bankAccountId
            || $bound->providerId !== $context->providerId
            || $bound->currency !== $context->currency
            || $bound->credentialReference !== $context->credentialReference
            || $bound->providerAccountRef !== $context->providerAccountRef) {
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
            } catch (Throwable $e) {
                if ($keepReadCode && $e instanceof SicoobHttpFailure) {
                    throw new RuntimeException($e->safeCode);
                }
                if ($keepReadCode && isset(self::CORE_CODE_MAP[$e->getMessage()])
                    && $e->getMessage() !== 'sicoob_transport_unavailable') {
                    throw new RuntimeException($e->getMessage());
                }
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
