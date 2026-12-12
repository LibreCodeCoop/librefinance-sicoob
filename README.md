<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Sicoob Connector

Optional read-only Sicoob statement connector for LibreFinance.

**Status:** registers provider `sicoob` through `RegisterBankProvidersEvent` with a native reader built from the deployment's scoped OAuth2/mTLS credentials and the connection's authorized `providerAccountRef`. Without them `fetch()` fails closed with core codes (`sync_binding_mismatch`, `sync_reader_unavailable`). No payments, Pix or posting; automated tests never contact the bank. Not qualified against the real provider; see the qualification procedure in [docs/TRANSPORT.md](docs/TRANSPORT.md). Not for production.

## Contract for later authorized synchronization

- A scheduled worker supplies, per `BankConnectionContext`, a `SicoobStatementReader` bound to exactly that space, account, provider and credential reference (mismatch: `bank_binding_scope_mismatch`). Secrets stay inside the reader's transport.
- Windows are date-only, at most 35 days, split at month boundaries. Any rejected row, row outside its window, or duplicate ID fails the whole fetch; transport errors surface as `sicoob_transport_unavailable`.
- Entries keep the bank `transactionId`; amounts are exact BRL minor units (credit positive, debit negative).
- Mapping and window logic are adapted from LibreCodeCoop/banking-connectors@c124079e3280f21afe2320b0e09765030a350bb6 (AGPL-3.0-or-later).
- Optional transport (`SicoobOAuthStatementReader::forContext()`, OAuth2 `cco_consulta` + mTLS, production hosts only) is documented in [docs/TRANSPORT.md](docs/TRANSPORT.md), including unavailable contracts and qualification prerequisites. It is not wired into the registered provider; automated tests use synthetic fixtures only.
- Installed checks: `php tests/integration.php` (app enabled) and `php tests/integration.php disabled` (after the coordinator disables the app); the script never changes enablement.

## Architecture

Use the verified core bank-provider contract and portable banking-connectors adapter. Core owns connections, staging, deduplication, checkpoints and reconciliation. No outgoing payments, Pix execution or automatic posting.

[LibreFinance core](https://github.com/LibreCodeCoop/librefinance) remains independently installable. Compatibility target: Nextcloud 35 and 36, PHP 8.3–8.5, following the core. Compatibility is validated against the installed core, not just the manifest. App ID: librefinance_sicoob.

Run composer lint and reuse lint. Installed Nextcloud integration tests against a pinned core are mandatory before enabling a provider. Licensed under AGPL-3.0-or-later.
