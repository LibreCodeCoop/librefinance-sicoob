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
            $options[CURLOPT_POSTFIELDS] = http_build_query($form);
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        // TLS/network errors (including untrusted or mismatched server certificates) give status 0.
        return ['status' => is_string($body) ? $status : 0, 'body' => is_string($body) ? $body : null, 'retry_after' => $retryAfter];
    }
}
