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
 * Non-sensitive transport error. Never retains the raw HTTP body, bearer tokens,
 * certificate paths, response headers or underlying curl messages. Only payment
 * calls keep $problem: a short operator text built by problemFrom() from the
 * bank's RFC 7807 answer (title, detail and violated properties with their
 * reasons; never the offending values).
 */
final class SicoobHttpFailure extends RuntimeException {
    public const PROBLEM_MAX_LENGTH = 255;

    public readonly string $safeCode;
    public readonly ?int $retryAfterSeconds;

    public function __construct(
        public readonly int $status,
        ?string $retryAfter = null,
        public readonly bool $statementRequest = false,
        public readonly ?string $problem = null,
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

    /**
     * Pure rule: "detail (propriedade: razao; ...)" from an RFC 7807 problem body,
     * title when there is no detail; null for anything else. Control characters
     * are dropped and the text is cut to PROBLEM_MAX_LENGTH characters.
     */
    public static function problemFrom(?string $body): ?string {
        if ($body === null || $body === '' || strlen($body) > 65536) {
            return null;
        }
        try {
            $json = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($json)) {
            return null;
        }
        $text = is_string($json['detail'] ?? null) && trim($json['detail']) !== '' ? $json['detail']
            : (is_string($json['title'] ?? null) ? $json['title'] : '');
        $violations = [];
        foreach (is_array($json['violacoes'] ?? null) ? $json['violacoes'] : [] as $v) {
            $reason = is_array($v) && is_string($v['razao'] ?? null) ? trim($v['razao']) : '';
            if ($reason === '') {
                continue;
            }
            $property = is_string($v['propriedade'] ?? null) ? trim($v['propriedade']) : '';
            $violations[] = $property !== '' ? $property . ': ' . $reason : $reason;
        }
        if ($violations !== []) {
            $text = trim($text) === '' ? implode('; ', $violations) : $text . ' (' . implode('; ', $violations) . ')';
        }
        $text = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $text));
        return $text === '' ? null : mb_substr($text, 0, self::PROBLEM_MAX_LENGTH);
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
