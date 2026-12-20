<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Outgoing Pix (Pix Pagamentos v3)

When the installed LibreFinance core offers `OutboundPaymentProviderInterface`
(and the balance and charge capabilities before it), the connector registers
`SicoobPixPaymentProvider`. It sends Pix from the connection's own account
through Sicoob's **Pix Pagamentos v3** API, with the same scoped mTLS
credentials as statements and received Pix. Statements, received Pix, refunds,
the balance and charges are delegated unchanged (see [PIX.md](PIX.md) and
[CHARGES.md](CHARGES.md)).

## Registration

The core resolves one provider object per provider id and checks `instanceof`
for each optional capability. PHP cannot implement an interface only when it
exists, so each capability is a small wrapper around the previous one, and the
listener registers the wrapper that ends the longest chain the installed core
supports, in the order the core gained the interfaces:

| Core offers | Registered | Adds |
|---|---|---|
| none of the below | `SicoobProvider` | statements |
| `PixProviderInterface` | `SicoobPixProvider` | received Pix, refunds |
| + `BalanceProviderInterface` | `SicoobBalanceProvider` | current balance |
| + `ChargeProviderInterface` | `SicoobChargeProvider` | charges |
| + `OutboundPaymentProviderInterface` | `SicoobPixPaymentProvider` | outgoing Pix |

The chain stops at the first interface the core lacks, so an older core keeps
working with fewer capabilities. Every core with the outbound payment contract
also has the other three. Nextcloud cannot declare a dependency between apps,
so `info.xml` names no core version; outgoing Pix needs a core that includes
the outbound payment contract (LibreFinance 0.18.63 or later is known to).

The core decides what to pay, records it and asks for approval before any
call. This app only talks to the bank.

## Capabilities

| Capability | Offered | Notes |
|---|---|---|
| `pix_key` | yes | `meioIniciacao: CHAVE`. Sicoob requires the payee's CPF/CNPJ with the key: `payeeTaxId`, or the key itself for a CPF or CNPJ key. Otherwise `payment_rejected` with no bank call. |
| `pix_account` | yes | `meioIniciacao: MANUAL` (Pix by ISPB, branch, account and type). The account digit is appended to the account number. |
| `bank_scheduling` | yes, by date | `dataAgendamento` (`YYYY-MM-DD`). Only a date after today in `America/Sao_Paulo` is sent; today or a past date is sent now, because the bank refuses today's date as a schedule. The bank chooses the time of day. |
| `pix_key_lookup` | no | v3 has no DICT lookup, so the payee's name cannot be shown before paying. |
| `bank_receipt` | no | There is no receipt endpoint. The sent-Pix query (end-to-end id, state, update time) is the only bank-side proof. |
| `ted`, `internal` | no | Sicoob's TED API (SPB) is not available for new applications. Same-bank payments go by Pix. |

`outboundCapabilities()` is empty for a connection whose payment origin is
not configured or does not match the binding.

## Calls

| Core call | Pix Pagamentos v3 | Scope |
|---|---|---|
| `sendPayment()` | `GET {PAY}/pagamentos/lotes/{idLote}`, then `POST {PAY}/pagamentos/lotes/{idLote}` with `{"lote":[item]}`, then `GET` the batch again | `pixpagamentos_consulta`, `pixpagamentos_escrita` |
| `paymentStatus()` | `GET {PAY}/pagamentos/lotes/{idLote}`; once processed, `GET {PAY}/pagamentos/pix/{endToEndId}` | `pixpagamentos_consulta` |

`{PAY}` is `LIBREFINANCE_SICOOB_PIX_PAYMENTS_URL`. It is optional and defaults
to `https://api.sicoob.com.br/pix-pagamentos/v3`; only Sicoob hosts are
accepted. Every call sends `Authorization: Bearer` and `client_id`. Each scope
gets its own token, so a query never carries the send scope.

**One payment is one batch of one item.** `idLote` is
`OutboundPayment::deterministicUuid(requestKey, 'sicoob-lote')`, and `idItem` is
the same with `'sicoob-item'`. Both come only from the core's request key, so a
retry reaches the bank with the same ids. The bank accepts up to 10 items per
batch; grouping several payments into one batch is possible later without
changing the contract.

**Amounts** are integer cents turned into the bank's comma decimal (`1` ->
`"0,01"`, `1234567` -> `"12345,67"`), never through floats. Responses use a dot
decimal.

**Names**: the bank accepts only letters (with Latin accents), apostrophe,
hyphen and space in `nome`. A payee name with any other character is left
out, since the field is optional. The origin's `holderName` must follow the
rule.

## Idempotency and failures

1. Before sending, the batch is looked up. If the bank already has it, its
   state is returned and nothing is posted again.
2. The `POST` answers 202. The batch is then read back once; if the bank
   cannot show it yet, the result is `sent`.
3. A 409 (duplicate batch) reads the batch and returns its state; if that read
   fails, the result is `payment_unknown`.

| Situation | Result |
|---|---|
| lookup before sending fails (network, 5xx) | `payment_not_sent` (nothing was posted; retry with the same key) |
| write token refused (400/401/403 at the token endpoint) | `payment_access_rejected` |
| write token unavailable, credential changed, certificate expired | `payment_not_sent` |
| 401/403 | `payment_access_rejected` |
| 429 | `payment_rate_limited` (core backs off; nothing is retried here) |
| 400, 404, 422 on the `POST` | `failed` with `failureCode` `bank_rejected` and the bank's problem summary in `bankMessage` |
| timeout, network error, 5xx or an unreadable answer after the `POST` | `payment_unknown` (core must call `paymentStatus()` first) |
| missing or invalid payment origin, binding mismatch | `payment_access_rejected` (no bank call) |
| `paymentStatus()` with no batch for the key (404) | `payment_not_sent` |
| other read failures | `payment_provider_unavailable` |

The bank message is built only from the RFC 7807 answer: `detail` (or `title`)
plus each violation as `propriedade: razao`. Violation values, raw bodies and
tokens are never kept.

## Statuses

| Bank | Result |
|---|---|
| batch `PENDENTE_ASSINATURA` | `awaiting_bank_signature` (see below) |
| batch `EM_PROCESSAMENTO`, or an unknown batch state | `processing` |
| batch `PROCESSADO` without an end-to-end id yet | `processing` |
| batch `PROCESSADO`, Pix `EM_PROCESSAMENTO` (or unknown) | `processing` |
| Pix `FINALIZADO` | `paid`, `bankReference` = end-to-end id, `paidAt` = `dataHoraAtualizacao` when it is a valid RFC 3339 time |
| Pix `REJEITADO` | `failed`, `bank_rejected`, `bankMessage` = `detalheRejeicao` |
| Pix `NAO_REALIZADO` (also spelled `NÃO_REALIZADO`) | `failed`, `bank_not_completed`, `bankMessage` = `detalheRejeicao` |

## Signing at the bank

A batch can stay `PENDENTE_ASSINATURA` until the account's responsible people
sign (approve) it in the Sicoob app or internet banking. The core shows it as
waiting for that signature and keeps polling. There is no API to sign, and no
API to cancel a scheduled Pix; both happen in the bank's own channels.

## Configuration

1. **Sicoob application.** The application (Client ID) must subscribe to the
   **Pix Pagamentos v3** product with the scopes `pixpagamentos_consulta` and
   `pixpagamentos_escrita`. Sicoob requires payment applications to register
   fixed public IPs and to be approved by the account's responsible people in
   the app or internet banking. An application subscribed only to v2 is refused
   by the gateway with 401. Use `LIBREFINANCE_SICOOB_PROXY` (see
   [TRANSPORT.md](TRANSPORT.md)) when the server's own IP is not the
   registered one.
2. **Payment origin.** Create `payment-origin.json` next to the other
   credential files in `<root>/sicoob/space-{S}/account-{A}/`. It must be
   mode 0600 and not a symlink, like the secrets:

   ```json
   {"ispb": "<ISPB>", "branch": "<agência, 1-4 digits>", "accountType": "checking",
    "holderTaxId": "<CPF or CNPJ, no punctuation>", "holderName": "<optional>"}
   ```

   - `accountType`: `checking` -> `CORRENTE`, `savings` -> `POUPANCA`,
     `salary` -> `SALARIO`, `payment` -> `CONTAPAGAMENTO`.
   - The account number is always the verified `account-number` secret, never
     this file.
   - `ispb` is the ISPB that Sicoob expects for the account. It has no default:
     confirm the value with Sicoob for the account's cooperative.
   - The file is part of the reader's credential generation, so changing it
     needs a new reader. A missing or invalid file disables payments for the
     connection (`payment_access_rejected`, empty capabilities).
3. **Endpoint** (optional): `LIBREFINANCE_SICOOB_PIX_PAYMENTS_URL`.

## Limits

- Pix Pagamentos allows **1 request per second**. Calls of one Sicoob
  application (client id) are spaced by about 1 s across all readers of the PHP
  process, because the core builds a new reader for every provider call.
  Separate processes (a manual refresh during the scheduled run) are not
  coordinated; the bank then answers 429. A send takes three calls (lookup,
  `POST`, read back) plus one more once processed, so about 3 to 4 seconds per
  payment. A 429 is reported, never retried here.
- 1 to 10 items per batch (this provider sends 1).
- `descricao` up to 140 characters; `nome` with the character rule above.

## Safety

- `sendPayment()` moves money. Automated tests use synthetic payloads and fake
  readers only; no test, fixture or CI job contacts the bank, uses real keys,
  accounts or credentials, or sends, schedules or cancels a payment.
- Invalid data is refused before any bank call. Batch and item ids come only
  from the request key, and the batch is always looked up first, so a retry
  never pays twice.
- Bank texts reach operators only through `bankMessage` (at most 255
  characters). Exception messages are always the core's closed codes.

## Not yet implemented

- **Payment webhook** (`PUT /pagamentos/webhook`, callback on `/pagamentos`):
  out of scope for now; the core polls `paymentStatus()`. A later change can
  register it and use callbacks only as a hint to query again, like the
  received-Pix webhook.
- Several payments per batch, `QRCODE` (copia e cola) payments.
