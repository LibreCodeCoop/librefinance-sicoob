<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contributor guidance

Use the verified core bank-provider contract and portable banking-connectors adapter. Core owns connections, staging, deduplication, checkpoints and reconciliation. Money moves only through the core contracts (Pix refunds, outbound payments in docs/PAYMENTS.md); no automatic posting.

- Optional native Nextcloud app; public OCP and LibreFinance contracts only.
- Exactly one provider object is registered: the core kit's `BankConnector`, built in `SicoobConnector::create()` from one class per capability; a new capability is a new class passed there (see docs/PAYMENTS.md, Registration, and the core's docs/BANK-CONNECTORS.md).
- No customer data, credentials or real financial operations in fixtures, logs or CI; tests never send, schedule or cancel a payment.
- Deny unauthorized, disabled or incompatible operations. Never write directly to core tables.
- Test installed Nextcloud with a pinned core and relevant SQLite, MariaDB and PostgreSQL paths.
- Signed incremental DCO commits; no automatic squash; follow approved issue scope and independent review.
- Record actual CI evidence in artifacts, not repeated checkpoint commits. Preserve SPDX and upstream license notices.
