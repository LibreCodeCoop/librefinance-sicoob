<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: curl options adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6, Connectors/Sicoob/SicoobHttpClient.php
 * (AGPL-3.0-or-later).
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

/**
 * The only place that talks to the network. Peer and host verification are
 * always on, redirects are never followed and mTLS material is passed by path.
 * Automated tests inject a closure with the same signature instead of this class.
 */
final class SicoobTransport {
    /**
     * Optional deployment egress proxy (environment, never app settings), for a
     * server whose own IP is not on the bank's allowlist. Only a plain
     * http://host:port proxy without credentials is accepted; requests are
     * CONNECT-tunnelled, so TLS and mTLS stay end to end with the bank.
     */
    public const PROXY_ENV = 'LIBREFINANCE_SICOOB_PROXY';

    /** Pure rule: the validated proxy URL, null when unset; anything else fails closed. */
    public static function proxyFrom(?string $value): ?string {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        $p = parse_url($value);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'http' || !isset($p['host'], $p['port'])
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || !in_array($p['path'] ?? '', ['', '/'], true)
            || preg_match('/\A[A-Za-z0-9.-]{1,253}\z/D', $p['host']) !== 1) {
            throw new \InvalidArgumentException('bank_proxy_invalid');
        }
        return 'http://' . $p['host'] . ':' . (int)$p['port'];
    }

    /**
     * @param list<string> $headers
     * @param array<string,string>|null $form
     * @param array<string,string> $tls TLS_CERT_PATH, TLS_KEY_PATH, TLS_KEY_PASSWORD_FILE
     * @return array{status:int,body:?string,retry_after:?string}
     */
    public function __invoke(string $method, string $url, array $headers, ?array $form, array $tls): array {
        $password = @file_get_contents($tls['TLS_KEY_PASSWORD_FILE'] ?? '');
        if (!is_string($password) || !is_file($tls['TLS_CERT_PATH'] ?? '') || !is_file($tls['TLS_KEY_PATH'] ?? '')) {
            return ['status' => 0, 'body' => null, 'retry_after' => null];
        }
        try {
            $proxy = self::proxyFrom(getenv(self::PROXY_ENV) ?: null);
        } catch (\InvalidArgumentException) {
            return ['status' => 0, 'body' => null, 'retry_after' => null];
        }
        $retryAfter = null;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => null, 'retry_after' => null];
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLCERT => $tls['TLS_CERT_PATH'],
            CURLOPT_SSLKEY => $tls['TLS_KEY_PATH'],
            CURLOPT_KEYPASSWD => rtrim($password, "\r\n"),
            CURLOPT_HEADERFUNCTION => static function ($h, string $header) use (&$retryAfter): int {
                if (strncasecmp($header, 'Retry-After:', 12) === 0) {
                    $retryAfter = trim(substr($header, 12));
                }
                return strlen($header);
            },
        ];
        if ($form !== null) {
            // A JSON request (Pix refund) says so in its own headers; token requests stay form-encoded.
            $json = in_array('Content-Type: application/json', $headers, true);
            $encoded = $json ? json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : http_build_query($form);
            if (!is_string($encoded)) {
                return ['status' => 0, 'body' => null, 'retry_after' => null];
            }
            $options[CURLOPT_POSTFIELDS] = $encoded;
        }
        // Explicit: an unset proxy disables any proxy inherited from the process environment.
        $options[CURLOPT_PROXY] = $proxy ?? '';
        if ($proxy !== null) {
            $options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            $options[CURLOPT_HTTPPROXYTUNNEL] = true;
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // No curl_close(): a no-op since PHP 8.0 and deprecated in 8.5; the handle is freed with $ch.
        // TLS/network errors (including untrusted or mismatched server certificates) give status 0.
        return ['status' => is_string($body) ? $status : 0, 'body' => is_string($body) ? $body : null, 'retry_after' => $retryAfter];
    }
}
