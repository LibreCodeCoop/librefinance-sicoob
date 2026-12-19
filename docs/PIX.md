<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Received Pix and refunds

When the installed LibreFinance core offers `PixProviderInterface`, the
connector registers `SicoobPixProvider`: statements keep using the conta-corrente
API unchanged, and the standard Pix API (BACEN v2) is used with the same scoped
mTLS credentials of the connection:

| Core call | Sicoob Pix API | Scope |
|---|---|---|
| received Pix in a window | `GET {PIX}/pix?inicio&fim` (all pages, at most 20 x 100) | `pix.read` |
| one received Pix | `GET {PIX}/pix/{e2eid}` | `pix.read` |
| refund | `PUT {PIX}/pix/{e2eid}/devolucao/{id}` with `{valor, descricao}` | `pix.write` |
| refund status | `GET {PIX}/pix/{e2eid}/devolucao/{id}` | `pix.read` |

`{PIX}` is `LIBREFINANCE_SICOOB_PIX_API_URL` (optional, default
`https://api.sicoob.com.br/pix/api/v2`; only Sicoob hosts are accepted). Each
scope gets its own token, so reads never carry the write scope. The Sicoob app
must have the "API Pix" product with these scopes.

The refund id is chosen by the core and makes the `PUT` idempotent at the bank:
asking again with the same id never refunds twice. Amounts are exact decimal
strings, never floats. Statuses: `EM_PROCESSAMENTO` = processing, `DEVOLVIDO` =
refunded, `NAO_REALIZADO` = failed (an unknown status counts as processing).

Failure codes: 400/409/422 on the refund = `pix_refund_rejected` (nothing
moved); a missing write token, credential failure or invalid request before
sending = `pix_refund_not_sent`; a connection that does not match the reader's
binding = `pix_binding_mismatch` (nothing sent); 401/403 = `pix_access_rejected`; 404 = `pix_not_found`;
429 = `pix_rate_limited`; timeouts, network errors and 5xx after sending =
`pix_refund_unconfirmed` (the core keeps the refund as processing and checks it
again). Bank texts and payloads are never returned or logged.
