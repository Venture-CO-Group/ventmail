# Handoff — ventMail inbound for ventTask (e-mail → task)

Status: **open, needs owner decisions** (2026-11-30). Source of the request: ventTask
`HUMAN-QUEUE.md` H40 (owner approved go-live 2026-11-30). This document is what ventMail must add or
decide before ventTask's `VENTMAIL_INBOUND_LIVE` can be switched on. Nothing here is deployed.

## What ventTask needs

- Every recipient of `in.task.ventureco.app` (`<32 chars [a-z2-7]>@in.task.ventureco.app`) delivered to
  `POST https://task.ventureco.app/hooks/ventmail/inbound`, JSON.
- A shared secret on both sides (ventTask env `VENTMAIL_INBOUND_SECRET`).
- A trustworthy sender verdict: ventTask creates a task only if the `From` address is the token owner's
  verified address **and** ventMail says DMARC `pass` (or, with no DMARC policy, an aligned DKIM pass).
  SPF alone is not enough. A forged verdict lets anyone who learns an address create tasks as its owner.

## What ventMail has today (origin/main, 8fe637a)

The A4 Inbound module exists in code: MX listener (`inbound:serve`, `MxSession`), sandboxed MIME parser,
route engine (`match_recipient` / `match_header` / `catch_all`), `forward(url)` with HMAC, retries
(6 attempts, exponential) and a dead letter, ClamAV / ventSec scan, 3-day retention, routes API
(`/v1/routes`, `routes:write`, entitlement `inbound_routes`), per-route signing secret shown once.

## Gaps (measured on prod `mail`, 2026-11-30)

### 1. Inbound is not running in production

- `INBOUND_ENABLED=false` in `/srv/apps/ventmail/.env`; `compose.prod.yml` has no `inbound-mx` service
  (only the dev `docker-compose.yml` has it).
- Port 25 on both public IPs (141.95.64.117, 51.38.111.172) is taken by Postal (`postal-tx-smtp`,
  `postal-mk-smtp`). The MX listener needs **its own IP** (or Postal in front, relaying the domain to
  the listener on 2525 with `INBOUND_PROXY_PROTOCOL` / trusted sources set accordingly).
- `INBOUND_MX_TARGET` / `INBOUND_HOSTNAME` default to `mx.ventmail.app`, which **does not resolve**.

### 2. DNS the owner must add (none exist today)

| Record | Value | Why |
|---|---|---|
| `A mx.ventmail.app` (or the chosen MX host) | the new inbound IP | MX target; reverse DNS (PTR) to the same name |
| `MX in.task.ventureco.app` | `10 mx.ventmail.app.` | routes the domain to ventMail |
| DKIM / SPF / DMARC for `in.task.ventureco.app` | as ventMail's domain wizard prints them | `VerifyInboundMx` only accepts a domain that is also a **verified sending domain** in the `venture` workspace (ownership proof) |

Then: add `in.task.ventureco.app` as a domain in workspace `venture`, verify it, run
`inbound:verify-mx` until `inbound_mx_status = verified`.

### 3. Sender authentication is not computed — BLOCKER (security)

`MailAuthenticationReader` only **reads** an `Authentication-Results` header whose authserv-id is
`INBOUND_AUTHSERV_ID` (default `mx.ventmail.app`). Nothing in the inbound chain (MxSession, ingest,
parser) verifies SPF, DKIM or DMARC or strips incoming `Authentication-Results` headers, and no
filter (rspamd) runs in front. So today the sender can write
`Authentication-Results: mx.ventmail.app; dmarc=pass` into the message and ventMail would forward
`dmarc: pass`. ventMail must, before any route goes live:

1. remove every incoming `Authentication-Results` (and `ARC-*` it does not itself seal) carrying its own
   authserv-id at the MX, and
2. compute SPF (client IP + `MAIL FROM`), DKIM (all signatures) and DMARC (policy + alignment with the
   `From` domain) itself — or put rspamd in front and trust only its header — and
3. expose the alignment: ventTask needs `dkim_aligned` (a passing DKIM signature whose `d=` aligns with
   the `From` domain) for the "no DMARC policy" case.

Per `.claude/rules/50-inbound.md` this is parser/auth surface: **venture-security second reviewer**.

### 4. Payload and signature contract differ from what ventTask implemented

| | ventMail `forward(url)` today | ventTask `venttask-inbound/1` (H40) |
|---|---|---|
| Signature | `X-VentMail-Signature: <hex>` + `X-VentMail-Timestamp: <t>`; HMAC-SHA256(secret, `t.body`) | `X-VentMail-Signature: t=<t>,v1=<hex>`; same HMAC input |
| Body | `id`, `timestamp`, `sender`, `recipient` (one), `subject`, `message-id`, `body-plain`, `body-html`, `stripped-text`, `headers`, `authentication{spf,dkim,dmarc,spam_score}`, `attachments[{name, content_type, size, sha256, scan, url}]` | `format`, `id`, `message_id`, `received_at`, `envelope{mail_from, rcpt_to[]}`, `from{address,name}`, `to[]`, `cc[]`, `subject`, `text`, `authentication{spf,dkim,dmarc,dkim_aligned}`, `attachments[{filename, content_type, size, content_base64}]` |
| Attachments | presigned URL, clean ones only, 15 min | inline base64, ≤ 10, each ≤ 20 MB, body ≤ 30 MB |
| Size limit | message ≤ 25 MB (`INBOUND_MAX_MESSAGE_BYTES`) | body ≤ 30 MB |

The HMAC input is identical; only the header shape differs. Two ways to close the gap — **owner decides**:

- **A (recommended): ventTask adapts to ventMail's native `inbound.message` payload.** One platform
  contract for every family app (ventMail owns inbound). ventTask maps `sender` → `from`, reads
  `X-VentMail-Timestamp`, fetches clean attachments from the presigned URL (host allowlisted to
  ventMail's store, size-checked) instead of base64. ventMail still adds, additively:
  `authentication.dkim_aligned`, parsed `from{address,name}` / `to[]` / `cc[]` (today only in `headers`),
  `envelope.mail_from`. ventTask change: `VentMailWebhookSignature` + `InboundMessage::fromPayload`.
- **B: ventMail adds a route-level `payload_format` (`ventmail/1` default, `venttask-inbound/1`).**
  Keeps ventTask unchanged but puts an app-specific shape into the platform; not recommended.

## Go-live sequence once 1–4 are done

1. ventMail: `POST /v1/routes` in workspace `venture`: `match_type=match_recipient`,
   `expression` `^[a-z2-7]{32}@in\.task\.ventureco\.app$`, `actions` `[{type: forward, target: https://task.ventureco.app/hooks/ventmail/inbound}, {type: stop}]`.
   The response shows the signing secret **once**: pipe it straight into ventTask's env, never
   print it: `… | ssh products 'umask 077; IFS= read -r s; … echo "VENTMAIL_INBOUND_SECRET=$s" >> /srv/apps/venttask/.env'`.
2. ventTask: `VENTMAIL_INBOUND_LIVE=true`, redeploy with the current tag.
3. Proof: a real mail from a DMARC-pass mailbox to a test user's address creates a task; a forged
   `From` (DMARC fail) is dropped (202, `inbound_mail_dropped` in ventTask's log); delete the test task.
