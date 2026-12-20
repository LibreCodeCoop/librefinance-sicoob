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
Environment (deployment, not app settings): `LIBREFINANCE_SICOOB_SECRETS_DIR` (absolute), `LIBREFINANCE_SICOOB_AUTH_URL`, `LIBREFINANCE_SICOOB_API_URL`; optional `LIBREFINANCE_SICOOB_PIX_API_URL` ([PIX.md](PIX.md)) and `LIBREFINANCE_SICOOB_PIX_PAYMENTS_URL` ([PAYMENTS.md](PAYMENTS.md)).
Optional `LIBREFINANCE_SICOOB_PROXY` (`http://host:port`, no credentials): an egress proxy for a server whose IP is not on the Sicoob app's allowlist. Requests are CONNECT-tunnelled, so TLS and mTLS stay end to end; restrict the proxy to the Sicoob hosts and to the server's source IP. Any other value fails closed (network failure code); unset means direct, ignoring any inherited proxy variables.
Files under `<root>/sicoob/space-{S}/account-{A}/`: `client-id`, `account-number`, `client.pem`, `client-key.pem`, `client-key-password` (mode 0600, no symlinks), plus the optional `pix-key` and `boleto-client-number` for charges ([CHARGES.md](CHARGES.md)) and `payment-origin.json` for outgoing Pix ([PAYMENTS.md](PAYMENTS.md)), under the same rules. The reference must equal the `BankConnectionContext` reference exactly. Absent, mismatched, expired, mismatching key/cert or wrong account number all fail closed.

## Credential generation
A reader pins one verified generation: a SHA-256 fingerprint of `client-id`, `account-number`, `client.pem`, `client-key.pem`, `client-key-password` and, when present, `pix-key`, `boleto-client-number` and `payment-origin.json`, taken around a double verification. It is rechecked before the reader's expiry gate and immediately before every outgoing request (token and statement). Any change fails closed with `bank_credential_generation_changed`, permanently for that reader; a renewal needs a new `forContext()` build with full verification (which also moves the expiry gate). Residual risk: a swap in the instant between the last check and the transport opening the files cannot be excluded while the transport reads TLS material by path (curl is given file paths). The secrets directory must be writable only by the provisioning process.

## Not available / not implemented
- Sandbox mode (the reference uses a manually supplied token file): not carried over. Received Pix and refunds use the standard Pix API, see [PIX.md](PIX.md); outgoing Pix uses Pix Pagamentos v3, see [PAYMENTS.md](PAYMENTS.md). TED is not implemented.
- The CredentialVault `RenderedSecretFiles` of the reference is not a dependency; an equivalent local scope check is used.
- Bank-side acceptance of the certificate, the exact production field semantics and whether `diaFinal` is inclusive in the real service are unverified.

## Native wiring (core contract)
The registered provider builds a reader per context through `SicoobOAuthStatementReader::forAuthorizedContext()`, which uses the existing `forContext()` resolver with the operator-authorized `providerAccountRef` of the core connection as the account number (compared with the provisioned `account-number` secret). A null (legacy) or different reference fails closed; ownership is never inferred and no URL comes from a request. Secrets root and endpoints come from the deployment environment.

The core passes a half-open window `[from, through)` of whole UTC days. In core mode the provider requests days `from` .. `through - 1` (so `through` is never requested, and an entry dated on it is `sync_result_out_of_window`); empty, inverted, non-midnight or over-35-day windows fail closed with `sync_window_incomplete`. The original inclusive-end behavior remains when `SicoobProvider` is built without the core flag.

Failure mapping (fresh `DomainException`, never chained, no provider text): `bank_account_number_not_verified`, `bank_credential_scope_mismatch`, `bank_binding_scope_mismatch` → `sync_binding_mismatch`; `bank_api_rate_limited` → `sync_rate_limited`; `bank_api_unauthorized`/`bank_api_forbidden` → `sync_access_rejected`; `bank_api_temporarily_unavailable`, `bank_api_network_failed` and any unknown read failure → `sync_provider_unavailable`; `bank_statement_requires_review` → `sync_review_required`; missing credentials, unsafe or mismatched secrets, expired certificate, changed generation and absent reader → `sync_reader_unavailable`; everything else → `sync_provider_failed`.

## Read-only qualification procedure (separately authorized; not performed)
Prerequisites, outside this repository: written authorization of account holder and bank for a named workspace and account; bank-issued client id and mTLS certificate for that account; secrets rendered under `<root>/sicoob/space-{S}/account-{A}/`; deployment endpoints approved; a core connection whose `providerAccountRef` is the authorized account number. No payments, collections, Pix or transfers, no real data in public artifacts.
1. Run `php tests/integration.php` (and `disabled` after the coordinator disables the app).
2. Confirm a foreign/absent account reference, missing files or unsafe permissions fail with `sync_binding_mismatch` / `sync_reader_unavailable` and send nothing.
3. With the authorized operator, run one manual synchronization of a short window; compare the bank's own statement for those days with the pending evidence (count, exact amounts and direction, stable ids, balances), and confirm `diaFinal` inclusivity and that nothing dated on `through` appears.
4. Replay the same window: no new evidence. Record only closed codes, counts and dates, privately.
