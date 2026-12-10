<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobHttpFailure.php (AGPL-3.0-or-later).
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use RuntimeException;

/**
 * Non-sensitive transport error. Never retains HTTP body, bearer tokens,
 * certificate paths, response headers or underlying curl messages.
 */
final class SicoobHttpFailure extends RuntimeException {
    public readonly string $safeCode;
    public readonly ?int $retryAfterSeconds;

    public function __construct(
        public readonly int $status,
        ?string $retryAfter = null,
        public readonly bool $statementRequest = false,
    ) {
        $this->safeCode = match (true) {
            $status === 0 => 'bank_api_network_failed',
            $status === 401 => 'bank_api_unauthorized',
            $status === 403 => 'bank_api_forbidden',
            $status === 429 => 'bank_api_rate_limited',
            in_array($status, [408, 425, 500, 502, 503, 504], true) => 'bank_api_temporarily_unavailable',
            default => 'bank_api_request_failed',
        };
        $this->retryAfterSeconds = self::parseRetryAfter($retryAfter);
        parent::__construct($this->safeCode);
    }

    public function retryDelaySeconds(): ?int {
        return $this->retryAfterSeconds;
    }

    public static function parseRetryAfter(?string $header): ?int {
        if ($header === null || strlen($header) > 128) {
            return null;
        }
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,7}$/D', $header)) {
            return min(3600, max(1, (int)$header));
        }
        // Strict RFC 9110 IMF-fixdate only; no free-form parsing of untrusted input.
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('GMT'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $header) {
            return null;
        }
        $seconds = $date->getTimestamp() - time();
        return $seconds > 0 ? min(3600, $seconds) : null;
    }
}
