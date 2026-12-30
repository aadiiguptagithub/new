# WhatsApp bridge

Keeps WhatsApp numbers that were linked with a QR code connected, and passes their messages to and from the CRM.
Why it exists and how it is designed: [docs/whatsapp-qr-linking.md](../docs/whatsapp-qr-linking.md).

## Before you use it

- This is not an official WhatsApp way. WhatsApp's terms do not allow it, and it can restrict or ban a number. Use Meta's
  official API for a number the business cannot lose.
- The bridge has to run all the time. Shared hosting such as Hostinger web hosting cannot do that. Use a VPS or a computer
  that stays on. The CRM itself can stay on shared hosting.
- One bridge serves one CRM. A session that the CRM does not know is removed from its phone, so never point a copy of the
  CRM, such as a staging site, at the bridge of the live one.

## What it needs

Node.js 22.13 or newer, about 200 MB of disk space, and outgoing internet access to WhatsApp and to the CRM.

## Quick start: the bridge and the CRM on one computer

The CRM has to be installed first, with its `laravel/.env` (see [INSTALL.md](../INSTALL.md)).

```bash
cd whatsapp-bridge
npm ci --omit=dev
npm run setup     # one secret for both, WHATSAPP_ENABLED=true, and the address of the CRM
npm start         # keep this window open
```

On Windows a double click on `start-whatsapp.cmd` in the main folder does all of this. When the settings of the CRM are cached,
run `php artisan config:cache` again. Then open WhatsApp, Connections, Link by QR code. The plan of the company needs
"Personal WhatsApp".

## Set up on a server

1. Copy this folder to the server, without `node_modules` and `data`.
2. Install the exact versions from the lock file: `npm ci --omit=dev`
3. Make a secret: `node -e "console.log(require('crypto').randomBytes(48).toString('base64url'))"`
4. Copy `.env.example` to `.env`, fill it in, and let only the service user read it (`chmod 600 .env`).
5. In the `.env` of the CRM set `WHATSAPP_ENABLED=true`, the same `WHATSAPP_BRIDGE_SECRET`, and `WHATSAPP_BRIDGE_URL`. Then run
   `php artisan config:cache`.
6. Start the bridge as a service (below).
7. Turn on "Personal WhatsApp" in the plan of the company. Then open WhatsApp, Connections, Connect number, Scan a QR code.

| Setting | Meaning |
| --- | --- |
| `WHATSAPP_BRIDGE_SECRET` | At least 32 characters. Signs every call in both directions and encrypts the saved links. |
| `WHATSAPP_BRIDGE_APP_URL` | The forms address of the CRM (`FORMS_HOST`), with https. With `SINGLE_HOST` it ends with `/forms`. |
| `WHATSAPP_BRIDGE_HOST` | Where the bridge listens. Keep `127.0.0.1`. |
| `WHATSAPP_BRIDGE_PORT` | Default 18095. |
| `WHATSAPP_BRIDGE_DATA` | Folder for the saved links. Default `data`. |
| `WHATSAPP_BRIDGE_MAX_NUMBERS` | Default 100. |
| `WHATSAPP_BRIDGE_LOG` | `info`, `warn` or `error`. Message texts are never logged. |

### Run it as a service (Linux)

`/etc/systemd/system/whatsapp-bridge.service`:

```ini
[Unit]
Description=WhatsApp bridge
After=network-online.target
Wants=network-online.target

[Service]
User=whatsapp-bridge
WorkingDirectory=/opt/whatsapp-bridge
EnvironmentFile=/opt/whatsapp-bridge/.env
ExecStart=/usr/bin/node src/index.mjs
Restart=always
RestartSec=5
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=/opt/whatsapp-bridge/data

[Install]
WantedBy=multi-user.target
```

Create the `data` folder for that user, then run `systemctl enable --now whatsapp-bridge`. The log is in
`journalctl -u whatsapp-bridge`.

### When the CRM runs on another server

`WHATSAPP_BRIDGE_URL` must then start with `https://`. Put a proxy in front, for example with Caddy:

```
bridge.example.com {
    request_body {
        max_size 10MB
    }
    reverse_proxy 127.0.0.1:18095
}
```

Allow only the address of the CRM server in the firewall when you can. The bridge refuses every call without a valid signature,
and the clocks of both servers may differ by five minutes at most.

## Everyday operation

- **Backup:** the `data` folder holds the links. It is encrypted, but whoever has it and the secret can use the numbers. Stop
  the bridge before you copy it.
- **Move to another server:** stop the old bridge first, then copy `data` and `.env`. Two bridges with the same data throw each
  other out ("Another program took over this link").
- **Change the secret:** the saved links can no longer be read. Stop the bridge, delete `data`, set the new secret on both
  sides, start again, and scan every number again. Chats in the CRM stay.
- **"The WhatsApp link service needs an update":** WhatsApp no longer accepts this version. Install a newer `baileys` version,
  run `npm test`, and restart. Take it only from the official package, [baileys](https://www.npmjs.com/package/baileys). Copies
  under similar names have stolen WhatsApp accounts.
- **The CRM is down:** messages wait on the disk of the bridge and arrive later, in order.

## Test

`npm test` runs against a pretend WhatsApp and touches no real account.
