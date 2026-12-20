<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobCredentialResolver.php (AGPL-3.0-or-later).
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Verifies, without any bank call, that scoped credentials exist, match the
 * exact authorized context and carry a current, matching mTLS pair.
 * Deployment endpoints/root come from the process environment, not app settings.
 */
final class SicoobCredentialResolver {
    /**
     * @param string $accountNumber Expected account number of the bank account (digits, may be formatted).
     * @param array<string,string>|null $environment Defaults to the process environment.
     * @return array{config:array<string,string>,valid_to:int}
     */
    public function verify(BankConnectionContext $context, string $accountNumber, ?array $environment = null, ?int $now = null): array {
        $env = static fn(string $k): string => (string)($environment[$k] ?? ($environment === null ? getenv($k) : ''));
        $root = $env('LIBREFINANCE_SICOOB_SECRETS_DIR');
        $auth = $env('LIBREFINANCE_SICOOB_AUTH_URL');
        $api = $env('LIBREFINANCE_SICOOB_API_URL');
        if ($root === '' || $auth === '' || $api === '') {
            throw new DomainException('bank_credentials_not_configured');
        }
        if ($context->providerId !== 'sicoob' || $context->currency !== 'BRL') {
            throw new DomainException('bank_credential_scope_mismatch');
        }
        try {
            $config = (new ScopedSicoobCredentials($root, $auth, $api))
                ->resolve($context->spaceId, $context->bankAccountId, $context->credentialReference);
            // Optional: standard Pix API base; the client validates the host and defaults it.
            $config['PIX_API_URL'] = $env('LIBREFINANCE_SICOOB_PIX_API_URL');
            // Optional: Pix Pagamentos base (outgoing Pix); same host rules, defaults to v3.
            $config['PIX_PAYMENTS_URL'] = $env('LIBREFINANCE_SICOOB_PIX_PAYMENTS_URL');
            // Optional: Cobrança Bancária v3 base for boletos; the client validates the host and defaults it.
            $config['COBRANCA_API_URL'] = $env('LIBREFINANCE_SICOOB_COBRANCA_API_URL');
        } catch (\InvalidArgumentException) {
            throw new DomainException('bank_credentials_not_configured');
        }
        $raw = trim($accountNumber);
        $digits = preg_replace('/[^0-9]/', '', $raw);
        if (!preg_match('/^[0-9.\/ -]{1,40}$/D', $raw) || !is_string($digits) || $digits === ''
            || !hash_equals($digits, $config['ACCOUNT_NUMBER'])) {
            throw new DomainException('bank_account_number_not_verified');
        }
        $validTo = (new MtlsCertificateVerifier())->verify($config, $now);
        return ['config' => $config, 'valid_to' => $validTo];
    }
}
