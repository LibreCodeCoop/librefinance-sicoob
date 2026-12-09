<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Sicoob Connector

Optional read-only Sicoob statement connector for LibreFinance.

**Development bootstrap:** no provider registered, no import or synchronization, not for production.

## Architecture

Use the verified core bank-provider contract and portable banking-connectors adapter. Core owns connections, staging, deduplication, checkpoints and reconciliation. No outgoing payments, Pix execution or automatic posting.

[LibreFinance core](https://github.com/LibreCodeCoop/librefinance) remains independently installable. Initial target: Nextcloud 36, PHP 8.3–8.5, following the current core. App ID: librefinance_sicoob.

Run composer lint and reuse lint. Installed Nextcloud integration tests against a pinned core are mandatory before enabling a provider. Licensed under AGPL-3.0-or-later.
