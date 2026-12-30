# WhatsApp numbers linked with a QR code

Audit, decision, plan and implementation prompt for linking ordinary WhatsApp and WhatsApp Business numbers by scanning
a QR code. Written 27 December 2026.

## 1. Audit: what was there

| Part | State before |
| --- | --- |
| Official numbers (Meta Cloud API) | Complete: connect, test, chats, templates, campaigns, webhooks |
| "Scan a QR code" in the connect panel | A disabled button. No backend |
| `whatsapp_channels.type` | Exists, but every row is `official` |
| Plan feature `personal_whatsapp` | Exists. Only quotation sharing used it |
| Inbox, leads, staff access, media | Work per number, so a second kind of number can use them |
| Sending | `Messenger` and `Inbox` call Meta directly and always apply the 24-hour rule |

## 2. Research and decision

A QR link makes our software a linked device of the phone, like WhatsApp Web. It needs a WebSocket that stays open day
and night. PHP requests end after each answer, so a separate long-running program has to hold the connections.

| Option | Result |
| --- | --- |
| **Baileys 7.3.1** (Node, MIT) | **Chosen.** Speaks the protocol directly, no browser, many numbers in one process, active security releases |
| whatsapp-web.js | Rejected. One Chromium for every number |
| whatsmeow (Go) | Good, but adds a second language and build chain to this project |
| Evolution API and similar servers | Rejected. A large extra product with its own database and admin access |

Facts that shaped the design:

- **It is unofficial.** WhatsApp's terms do not allow it and WhatsApp can restrict or ban a number. Baileys itself asks
  people not to use it for bulk messages. So linked numbers do one-to-one chats; campaigns and templates stay on the
  official API.
- **Fake packages exist.** `lotusbail`, a copy of Baileys, stole WhatsApp sessions in 2025. Only the package `baileys`
  is used, pinned to an exact version with a lock file, installed without scripts, and with registry signatures checked.
- **7.3.1 is the lowest safe version.** Earlier 7.x versions have published security advisories.
- `useMultiFileAuthState` is for demos only, so sessions live in our own encrypted store.
- A phone can have four linked devices, and WhatsApp unlinks them when the phone is offline for about 14 days.
- **Shared hosting cannot run this.** The bridge needs a VPS or another computer that stays on.

## 3. Design

```
Phone <-> WhatsApp <-> whatsapp-bridge (Node) <-> CRM (Laravel) <-> browser
                         sessions, encrypted         MySQL: numbers, chats, messages
```

- The **CRM** owns numbers, access rights, plans, chats and messages. The browser only talks to the CRM.
- The **bridge** owns the WhatsApp connections and their keys. It knows sessions by a random id and no company data.
- Both directions are HTTP calls signed with HMAC-SHA256 over time, method, path and body, with one shared secret.
- Events go out in the same shape as Meta's webhooks, so one receiver handles duplicates, retries, leads and opt-outs
  for both kinds of number.
- The bridge writes every event to disk before it is sent and keeps it until the CRM has confirmed it.

### States

| Bridge | CRM number | Shown to the user |
| --- | --- | --- |
| `starting`, `qr`, `linking` | `connecting` | QR code, then "Phone found" |
| `expired` | `connecting` | "This code has expired", new code button |
| `connected` | `connected` or `paused` | Connected |
| `offline` for over two minutes | `attention` | Reconnects by itself |
| `logged_out` | `attention` | Scan again. Chats stay |
| `blocked` | `attention` | WhatsApp has restricted the number |

### Rules

- Linking needs the plan feature `personal_whatsapp` and the permission to manage the company.
- One company can have 20 numbers of both kinds together.
- Scanning with a phone that is already connected in the company is refused and that link is removed again.
- A number that was disconnected earlier gets its old chats back when it is linked again.
- Scanning with a different phone during a reconnect is refused, so chats of two numbers never mix.
- Groups, channels, status updates and old history are never read. Only new one-to-one messages arrive.
- Replies typed on the phone appear in the CRM too.
- The 24-hour rule does not apply to linked numbers.

## 4. Implementation prompt

> You are a senior software architect, full-stack developer and tester on a multi-tenant Laravel 13 CRM (MySQL, Blade,
> plain ES modules). Add linking of ordinary WhatsApp numbers by QR code. Follow `AGENTS.md`. Reuse the existing
> WhatsApp module; do not build a second inbox.
>
> **Bridge** (`whatsapp-bridge/`, Node 22.13 or newer, ES modules)
> 1. Depend only on `baileys` 7.3.1, `pino` and `qrcode`, all at exact versions. Use `node:sqlite` and `node:http`.
> 2. Store credentials, signal keys, recent messages and waiting events in SQLite, each value sealed with AES-256-GCM
>    under a key derived from the shared secret. Support every key type of Baileys 7.3 and `listIds`.
> 3. Hold one socket per session (`autoConnect: false`). Reconnect with growing pauses. Stop on 401, 402, 403, 406,
>    411 and 440. Resume every linked session after a restart. Give up on a QR code nobody scans.
> 4. Offer: start, state with QR image, send, download a file, remove, list. Refuse unsigned, old or oversized calls.
>    Listen on 127.0.0.1 unless told otherwise.
> 5. The same reference never sends twice. Leave a short pause between messages of one number.
> 6. Turn messages, replies typed on the phone and receipts into Meta's webhook shape. Prefer the phone number over
>    WhatsApp's hidden id (LID), and keep the hidden id when no phone number is known.
> 7. Never log message text, phone numbers, QR codes or keys.
>
> **CRM**
> 1. `BridgeClient` is the only class that calls the bridge. `LinkedNumbers` owns linking, relinking, state changes,
>    removal and the regular comparison with the bridge.
> 2. API: `POST connections/link`, `GET connections/{channel}/link`, `POST connections/{channel}/link`. Existing
>    actions (default, pause, resume, disconnect, staff, settings) work for both kinds.
> 3. Webhook `POST /webhooks/whatsapp-link/{session}` checks the signature and its age, stores the call, then works
>    through it with the existing receiver.
> 4. Sending, files and retry choose Meta or the bridge by the type of the number. Campaigns and templates refuse
>    linked numbers on the server, not only in the page.
> 5. Every query stays inside the company. The QR code is never stored and only managers can read it.
>
> **Page**
> 1. Enable "Scan a QR code" when the server has a bridge and the plan allows it; otherwise say which one is missing.
> 2. Name the connection, state the risk in plain words, show the code with three steps, follow the state live, and
>    cover loading, expired, refused, bridge down and connected.
> 3. Show the kind of number on cards and in chats. Hide the template button and the 24-hour line for linked numbers.
> 4. Existing design tokens, keyboard use, screen readers, 1440 px and 390 px.
>
> **Tests**: bridge unit and HTTP tests with a pretend WhatsApp, Pest tests for rights, plans, isolation, signatures,
> duplicates, relinking and sending, a browser run of the whole flow, and one check that the real WhatsApp servers
> hand out a QR code.

## 5. Operation

Setup, the environment values, a systemd unit and moving to another server are in
[whatsapp-bridge/README.md](../whatsapp-bridge/README.md).
