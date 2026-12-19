<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Pix webhook (near-real-time hint)

Sicoob has no webhook for current-account statements. Its Pix API can notify
a registered URL when a Pix arrives (BACEN standard: Pix with a `txid`). This
app uses that call only as a **hint**: it re-reads the connection's recent
statement days (`refreshRecent`, yesterday and today in UTC) through the same
read-only sync, gates, lease and deduplication as the scheduled job. The
scheduled job keeps running every 5 minutes, so a missed or rejected call
loses nothing.

The notification body is never parsed or stored. A forged call can at most
cause one extra statement read; calls for the same connection closer than
15 seconds are acknowledged without a new read, and anonymous calls are
rate-limited and brute-force throttled by Nextcloud.

## Setup

1. Issue the secret URL of a connection (the URL is the credential; keep it
   out of logs and tickets):

       occ librefinance-sicoob:pix-webhook <space> <connection> --output=/path/new-file

   Running it again rotates the URL; `--revoke` disables it.
2. Register the URL for the Pix key with the Sicoob Pix API
   (`PUT /pix/api/v2/webhook/{chave}`, scopes `webhook.read webhook.write`).
   Read `GET /webhook/{chave}` first: a PUT replaces any URL already
   registered for that key. Sicoob appends `/pix` to the URL; both forms are
   accepted.
3. The connection must have automatic sync enabled; otherwise calls are
   acknowledged and ignored.

The provider app must be enabled without a group restriction: background and
webhook work run without a user session, and a group-restricted provider app
is treated as disabled there.

## Responses

`200` with `status` `refreshed`, `debounced`, `ignored` (auto sync off) or
`deferred` (the read failed; the scheduled job retries). Unknown tokens get
`404` and are throttled.
