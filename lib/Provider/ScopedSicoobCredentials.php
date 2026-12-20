<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: scope and endpoint validation adapted from LibreCodeCoop/banking-connectors,
 * revision c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/ScopedSicoobCredentials.php (AGPL-3.0-or-later). The reference
 * format is the LibreFinance one: sicoob/space-{id}/account-{id}.
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Resolves rendered secret files for exactly one authorized space/account.
 * Secrets are never read into settings or logs; only file paths and the
 * non-secret client id/account number are returned.
 */
final class ScopedSicoobCredentials {
    private const FILES = ['client-id', 'account-number', 'client.pem', 'client-key.pem', 'client-key-password'];
    /** Optional per-account origin data for outgoing Pix (see docs/PAYMENTS.md). */
    public const PAYMENT_ORIGIN_FILE = 'payment-origin.json';
    /**
     * Optional, non-secret charge settings kept beside the credential (same 0600 rule):
     * the Pix key that receives Pix charges and the boleto beneficiary contract number.
     * A charge method is offered only when its file is present.
     */
    public const OPTIONAL_FILES = ['pix-key' => 'PIX_KEY', 'boleto-client-number' => 'BOLETO_CLIENT_NUMBER'];

    public function __construct(
        private readonly string $root,
        private readonly string $authUrl,
        private readonly string $apiBaseUrl,
    ) {
        if ($root === '' || $root[0] !== '/') {
            throw new InvalidArgumentException('bank_secret_root_must_be_absolute');
        }
        self::assertEndpoint($authUrl, 'auth.sicoob.com.br');
        self::assertEndpoint($apiBaseUrl, 'api.sicoob.com.br');
    }

    /** @return array<string,string> */
    public function resolve(int $spaceId, int $accountId, ?string $reference): array {
        if ($spaceId < 1 || $accountId < 1 || $reference !== "sicoob/space-{$spaceId}/account-{$accountId}") {
            throw new DomainException('bank_credential_scope_mismatch');
        }
        $root = realpath($this->root);
        if ($root === false || !is_dir($root)) {
            throw new RuntimeException('bank_secret_mount_unavailable');
        }
        $dir = realpath($root . '/' . $reference);
        if ($dir === false || !is_dir($dir)) {
            throw new RuntimeException('bank_secret_file_unavailable');
        }
        if (!str_starts_with($dir, $root . '/') || $dir !== $root . '/' . $reference) {
            throw new DomainException('bank_credential_scope_mismatch');
        }
        $paths = [];
        foreach (self::FILES as $name) {
            $path = $dir . '/' . $name;
            if (is_link($path)) {
                throw new RuntimeException('bank_secret_file_invalid');
            }
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException('bank_secret_file_unavailable');
            }
            $perms = fileperms($path);
            if ($perms === false || ($perms & 0077) !== 0) {
                throw new RuntimeException('bank_secret_permissions_unsafe');
            }
            $paths[$name] = $path;
        }
        // Optional, non-secret: the account's own data that outgoing Pix needs as origin.
        $originPath = $dir . '/' . self::PAYMENT_ORIGIN_FILE;
        $origin = null;
        if (file_exists($originPath) || is_link($originPath)) {
            if (is_link($originPath) || !is_file($originPath) || !is_readable($originPath)) {
                throw new RuntimeException('bank_secret_file_invalid');
            }
            $perms = fileperms($originPath);
            if ($perms === false || ($perms & 0077) !== 0) {
                throw new RuntimeException('bank_secret_permissions_unsafe');
            }
            $origin = $originPath;
        }
        $clientId = self::text($paths['client-id'], 256);
        $accountNumber = self::text($paths['account-number'], 40);
        if (!preg_match('/^[A-Za-z0-9._-]{1,256}$/D', $clientId)) {
            throw new RuntimeException('bank_client_identity_invalid');
        }
        if (!preg_match('/^[0-9]+$/D', $accountNumber)) {
            throw new RuntimeException('bank_account_identity_invalid');
        }
        $optional = [];
        foreach (self::OPTIONAL_FILES as $name => $key) {
            $path = $dir . '/' . $name;
            if (!file_exists($path) && !is_link($path)) {
                continue;
            }
            if (is_link($path) || !is_file($path) || !is_readable($path)) {
                throw new RuntimeException('bank_secret_file_invalid');
            }
            $perms = fileperms($path);
            if ($perms === false || ($perms & 0077) !== 0) {
                throw new RuntimeException('bank_secret_permissions_unsafe');
            }
            $value = self::text($path, 77);
            if ($key === 'PIX_KEY' ? !self::isPixKey($value) : !preg_match('/^[0-9]{1,10}$/D', $value)) {
                throw new RuntimeException('bank_charge_setting_invalid');
            }
            $optional[$key] = $value;
        }
        if ($origin !== null) {
            $optional['PAYMENT_ORIGIN_FILE'] = $origin;
        }
        return $optional + [
            'MODE' => 'production',
            'CLIENT_ID' => $clientId,
            'ACCOUNT_NUMBER' => $accountNumber,
            'AUTH_URL' => $this->authUrl,
            'API_BASE_URL' => $this->apiBaseUrl,
            'TLS_CERT_PATH' => $paths['client.pem'],
            'TLS_KEY_PATH' => $paths['client-key.pem'],
            'TLS_KEY_PASSWORD_FILE' => $paths['client-key-password'],
        ];
    }

    /** Pure rule: a DICT key as the bank stores it (random key, e-mail, +55 phone, CPF or CNPJ digits). */
    public static function isPixKey(string $value): bool {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value) === 1
            || preg_match('/^\+[1-9][0-9]{10,13}$/D', $value) === 1
            || preg_match('/^(?:[0-9]{11}|[0-9]{14})$/D', $value) === 1
            || (strlen($value) <= 77 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false);
    }

    private static function text(string $path, int $max): string {
        $size = filesize($path);
        $value = $size === false || $size > $max + 2 ? false : @file_get_contents($path);
        if (!is_string($value)) {
            throw new RuntimeException('bank_secret_file_invalid');
        }
        return trim($value);
    }

    private static function assertEndpoint(string $value, string $host): void {
        $p = parse_url($value);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || strtolower((string)($p['host'] ?? '')) !== $host
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || isset($p['query']) || isset($p['port'])) {
            throw new InvalidArgumentException('untrusted_bank_endpoint');
        }
    }
}
