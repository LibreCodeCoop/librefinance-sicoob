<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Sicoob Connector

Optional Sicoob connector for LibreFinance: read-only statements, received Pix and Pix refunds, and outgoing Pix.

**Status:** registers provider `sicoob` (one `BankConnector` from the core kit; needs a core that ships it) through `RegisterBankProvidersEvent` with a native reader built from the deployment's scoped OAuth2/mTLS credentials and the connection's authorized `providerAccountRef`. Without them `fetch()` fails closed with core codes (`sync_binding_mismatch`, `sync_reader_unavailable`). Where the core offers the Pix capability, it also lists received Pix and refunds them on an explicit manager request (see [docs/PIX.md](docs/PIX.md)); where it offers charges, it charges invoices by Pix or boleto and lets the core settle them when paid (see [docs/CHARGES.md](docs/CHARGES.md)); where it offers the outbound payment contract, it sends Pix that LibreFinance approved, through Sicoob Pix Pagamentos v3 (see [docs/PAYMENTS.md](docs/PAYMENTS.md)); no TED and no posting. Automated tests never contact the bank. Not qualified against the real provider; see the qualification procedure in [docs/TRANSPORT.md](docs/TRANSPORT.md). Not for production.

## Contract with the core synchronization

- The registered provider follows the core `BankProviderInterface` contract: the core passes a half-open window `[from, through)` of whole UTC days with no fraction of a second (anything else is `sync_window_incomplete`); the provider requests days `from` to `through - 1`. Failures are fresh `DomainException`s with an exact closed code (`sync_rate_limited`, `sync_access_rejected`, `sync_provider_unavailable`, `sync_binding_mismatch`, `sync_review_required`, `sync_reader_unavailable`, or a core code); anything else is `sync_provider_failed`.
- The reader is built per connection by `SicoobOAuthStatementReader::forAuthorizedContext()` from the deployment's scoped OAuth2 `cco_consulta` + mTLS credentials and the operator-authorized `providerAccountRef` (null or different: `sync_binding_mismatch`). Secrets stay inside the reader's transport; the native path always uses `SicoobTransport` (a test-only exchange seam is refused outside an explicitly opted-in CLI test process).
- Without core flag, `SicoobProvider` keeps its original inclusive-end behavior with raw codes (`bank_binding_scope_mismatch`, `sicoob_transport_unavailable`, ...), used by the unit tests.
- Windows are date-only, at most 35 days, split at month boundaries. Any rejected row, row outside its window, or duplicate ID fails the whole fetch.
- Entries keep the bank `transactionId`; amounts are exact BRL minor units (credit positive, debit negative).
- Mapping and window logic are adapted from LibreCodeCoop/banking-connectors@c124079e3280f21afe2320b0e09765030a350bb6 (AGPL-3.0-or-later).
- Transport details, the unverified provider facts and the separately authorized read-only qualification gate (required before any production use) are in [docs/TRANSPORT.md](docs/TRANSPORT.md); automated tests use synthetic fixtures only.
- Installed checks: `php tests/integration.php` (app enabled) and `php tests/integration.php disabled` (after the coordinator disables the app); the script never changes enablement.

## Architecture

Use the verified core bank-provider contract and portable banking-connectors adapter. Core owns connections, staging, deduplication, checkpoints and reconciliation. No automatic posting. Money moves only when LibreFinance asks: a Pix refund a manager requests, or an outgoing Pix approved through the core's outbound payment contract.

[LibreFinance core](https://github.com/LibreCodeCoop/librefinance) remains independently installable. Compatibility target: Nextcloud 35 and 36, PHP 8.3–8.5, following the core. Compatibility is validated against the installed core, not just the manifest. App ID: librefinance_sicoob.

Run composer lint and reuse lint. Installed Nextcloud integration tests against a pinned core are mandatory before enabling a provider. Licensed under AGPL-3.0-or-later.
