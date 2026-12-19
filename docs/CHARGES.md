<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Invoice charges: Pix and boleto

With a LibreFinance core that offers the charge capability
(`ChargeProviderInterface`), the registered `sicoob` provider can charge a
sales invoice in two ways. Charges collect money: the payer pays on their
own and nothing leaves the account.

| Method | Bank API | Identity | States read back |
| --- | --- | --- | --- |
| Pix without due date | BACEN `PUT /cob/{txid}` | core charge id as `txid` | `ATIVA` open (expired after `expiracao`), `CONCLUIDA` paid, `REMOVIDA_*` cancelled |
| Pix with due date | BACEN `PUT /cobv/{txid}`, 30 days valid after it | core charge id as `txid` | same |
| Boleto | Cobrança Bancária v3 `POST /boletos` (modality 1, species DM, no discount, fine or interest) | core reference as `seuNumero`, bank `nossoNumero` | `Em Aberto` open, `Liquidado` paid, `Baixado` cancelled |

The core records every request before it reaches the bank and only trusts
what the provider reads back. A Pix charge is idempotent at the bank by its
`txid`. Cobrança v3 has no request key, so a boleto whose answer was lost is
found again by its `seuNumero` among the payer's boletos due that day
(`GET /pagadores/{cpfCnpj}/boletos`). Cancelling writes the boleto off
(`POST /boletos/{nossoNumero}/baixar`) or removes the Pix charge
(`PATCH` status `REMOVIDA_PELO_USUARIO_RECEBEDOR`).

A Pix with due date needs the payer's CPF or CNPJ. A boleto needs CPF or
CNPJ, street, district, city, state and postal code. Missing data fails with
`charge_payer_invalid` before anything is sent.

## Setup

Charges use the connection's credential directory. Each method is offered only
when its setting file exists there, readable by the web server user only
(mode 0600), like the credential files:

| File | Content |
| --- | --- |
| `pix-key` | the Pix key (DICT) that receives Pix charges: random key, e-mail, `+55` phone, CPF or CNPJ |
| `boleto-client-number` | the boleto beneficiary contract number (`numeroCliente`) |

The Sicoob application needs the scopes `cob.read cob.write cobv.read
cobv.write` for Pix and `boletos_consulta boletos_inclusao boletos_alteracao`
for boletos. `LIBREFINANCE_SICOOB_COBRANCA_API_URL` is optional (default
`https://api.sicoob.com.br/cobranca-bancaria/v3`); only Sicoob hosts are
accepted.

## Settling paid invoices

The core re-reads open charges every 5 minutes and settles a paid invoice
by itself. Two webhooks make it immediate; both are only hints, their bodies
are never parsed or stored:

- The Pix webhook ([WEBHOOK.md](WEBHOOK.md)) also re-reads the connection's
  open charges. Sicoob only notifies Pix with a `txid`, which is what a Pix
  charge is.
- The boleto payment webhook (movement 7):

      occ librefinance-sicoob:boleto-webhook <space> <connection> --register=<contact e-mail>

  issues a secret URL and registers it at the bank (scopes
  `webhooks_consulta webhooks_inclusao`). `--status` shows how many boleto
  webhooks the bank has, `--output=<new file>` writes the URL without
  registering it, and `--revoke` disables it here.
