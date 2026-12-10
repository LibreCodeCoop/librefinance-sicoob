<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Sicoob read-only statement transport

Reused, with provenance headers in each file, from LibreCodeCoop/banking-connectors@c124079e3280f21afe2320b0e09765030a350bb6 (AGPL-3.0-or-later): `SicoobHttpClient`, `SicoobHttpFailure`, `MtlsCertificateVerifier`, `ScopedSicoobCredentials`, `SicoobCredentialResolver` and the connector wiring.

## Supported contract
- Statement: Sicoob Conta Corrente `GET {API}/extrato/{month}/{year}?diaInicial&diaFinal&numeroContaCorrente` (the "v4" shape parsed by `SicoobStatementMapper`; the exact API version string is taken from the deployed `LIBREFINANCE_SICOOB_API_URL`, not guessed here).
- OAuth2 client credentials, scope `cco_consulta` only, plus mTLS. Hosts are limited to `auth.sicoob.com.br` and `api.sicoob.com.br`, HTTPS, no port, no redirects, peer and host verification always on.
- 401: one retry with a fresh token. 403, 429, 5xx and network/TLS errors are never retried here; they surface as safe codes (`bank_api_forbidden`, `bank_api_rate_limited` with bounded `Retry-After`, `bank_api_temporarily_unavailable`, `bank_api_network_failed`). A caller must not treat them as an empty statement.
- Reference behavior kept: HTTP 204 on the statement request is an empty statement.

## Credentials (outside settings, logs and fixtures)
Environment (deployment, not app settings): `LIBREFINANCE_SICOOB_SECRETS_DIR` (absolute), `LIBREFINANCE_SICOOB_AUTH_URL`, `LIBREFINANCE_SICOOB_API_URL`.
Files under `<root>/sicoob/space-{S}/account-{A}/`: `client-id`, `account-number`, `client.pem`, `client-key.pem`, `client-key-password` (mode 0600, no symlinks). The reference must equal the `BankConnectionContext` reference exactly. Absent, mismatched, expired, mismatching key/cert or wrong account number all fail closed.

## Credential generation
A reader pins one verified generation: a SHA-256 fingerprint of `client-id`, `account-number`, `client.pem`, `client-key.pem` and `client-key-password`, taken around a double verification. It is rechecked before the reader's expiry gate and immediately before every outgoing request (token and statement). Any change fails closed with `bank_credential_generation_changed`, permanently for that reader; a renewal needs a new `forContext()` build with full verification (which also moves the expiry gate). Residual risk: a swap in the instant between the last check and the transport opening the files cannot be excluded while the transport reads TLS material by path (curl is given file paths). The secrets directory must be writable only by the provisioning process.

## Not available / not implemented
- Sandbox mode (the reference uses a manually supplied token file), Pix enrichment (`pix.read`), payments and any write: not carried over.
- The CredentialVault `RenderedSecretFiles` of the reference is not a dependency; an equivalent local scope check is used. A real vault/worker that builds `SicoobOAuthStatementReader::forContext()` is not part of this app, and the registered provider still has no reader (fails closed).
- Bank-side acceptance of the certificate and the exact production field semantics are unverified.

## Injection and what the worker/deployment must still supply
`SicoobOAuthStatementReader::forContext(BankConnectionContext, string $accountNumber, ?array $environment, ?Closure $exchange, ?Closure $clock)` is the explicitly scoped, injectable entry point; pass its result from the `SicoobProvider` reader resolver. The pinned core `BankConnectionContext` carries only space, bank account, provider, currency and credential reference, and `FinanceApi::requireBankAccount` returns currency only, so the core supplies no trusted bank account number. This app does not invent one: the authorized worker or deployment mapping must provide the expected account number, which is compared with the provisioned `account-number` secret (mismatch: `bank_account_number_not_verified`). Until a worker does this, the registered provider has no reader and fails closed.

## Qualification prerequisites (not performed)
Separately authorized sandbox, then production: bank-issued client id and certificate for the specific account, approval of the deployment endpoints, a read-only authenticated statement GET by an authorized operator, and review of the results. Automated tests never contact the bank.
