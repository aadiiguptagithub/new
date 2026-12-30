# Google Chrome SaaS admin retest | 19 December 2026

Installed Chrome 159.0.8154.108, isolated visible window. The existing Chrome session and VS Code browser were inaccessible through the connector. Live authenticated owner session. See [previous findings](saas-admin-audit-2026-12-19.md).

## Coverage

28 desktop states at 1366 x 800 and 28 mobile states at 390 x 844. The 28 mobile documents returned HTTP 200, contained a main region, and opened and closed the menu. On desktop 21 states were reached by sidebar click with the expected URL. Direct navigation covered the rest, including slower transitions. Desktop page script exceptions observed: 0.

56 distinct visible main button labels counted per page and summed. 54 clicked including retries and simulated clipboard, 2 disabled. Repeated row instances are not counted separately. After login the browser intercepted all non-GET/HEAD requests before transmission and returned synthetic 204 responses. 15 requests were intercepted across tabs, including possible background requests. These are not server results. No claim of save, delivery, billing, deletion, permission enforcement or persistence. The presence of an invalid field anywhere in a page was not taken as proof of validation by the clicked form.

## Navigation and forms

Search accepted a sample query. Header AI, notification and account panels opened. Company, plan, invoice and ticket details opened. All six company tabs reached their expected URLs with an active tab. Email template preview, edit and add dialogs opened. The gateway Copy URL action passed an HTTPS string to a test clipboard without changing the system clipboard. New ticket and four company buttons timed out on the first attempt and opened successfully on retry. Both company delete triggers opened the same drawer. No destructive confirmation was submitted.

## Mobile defects

Reports measured 442 px and company overview measured 725 px at 390 px viewport width. Both regressions persist. All other sampled documents fit horizontally. This does not exclude clipping inside a component.

| Page | Desktop route | Mobile document width | Control results |
|---|---|---:|---|
| / | direct | 375 | No visible main button label |
| /renewals | clicked | 375 | Sync queue — clicked [request intercepted during click]<br>Add today’s work — dialog, Escape closed (title filled)<br>New task — dialog, Escape closed (title filled)<br>Filters — dialog, Escape closed |
| /companies | clicked | 375 | Add company — dialog, Escape closed (name filled)<br>Search — clicked |
| /subscriptions | clicked | 375 | Start company trial — dialog, Escape closed<br>Search — clicked<br>Manage / renew — dialog, Escape closed (note filled)<br>Suspend access — dialog, Escape closed |
| /plans | clicked | 375 | New plan — dialog, Escape closed (name filled)<br>Search — clicked<br>Delete — dialog, Escape closed<br>Edit — dialog, Escape closed (name filled) |
| /invoices | direct | 375 | Filter — clicked |
| /payments | clicked | 375 | Filter — clicked |
| /reports | clicked | 442 | Apply filters — clicked |
| /payments/manual | clicked | 375 | Find company — clicked<br>Record for review — clicked<br>Approve — dialog, Escape closed<br>Reject — dialog, Escape closed |
| /tickets | direct | 375 | New ticket — dialog on retry<br>Search — clicked |
| /announcements | clicked | 375 | New announcement — dialog, Escape closed (title filled)<br>Publish — clicked [request intercepted during click]<br>Edit — dialog, Escape closed (title filled)<br>Delete — clicked [request intercepted during click]<br>Withdraw — clicked [request intercepted during click] |
| /staff | clicked | 375 | Invite staff — dialog, Escape closed (name filled)<br>Edit — dialog, Escape closed |
| /audit | clicked | 375 | Filter events — clicked |
| /email-outbox | clicked | 375 | Filter outbox — clicked |
| /settings/theme | direct | 375 | Save theme — clicked [request intercepted during click]<br>Reset preview — clicked |
| /settings/general | clicked | 375 | Save general settings — clicked |
| /settings/smtp | clicked | 375 | Save SMTP settings — clicked<br>Check setup — disabled |
| /settings/email-templates | clicked | 375 | No visible main button label |
| /settings/captcha | clicked | 375 | Save security settings — clicked [request intercepted during click] |
| /settings/gateway | clicked | 375 | Save gateway settings — clicked [request intercepted during click]<br>Check saved configuration — clicked [request intercepted during click]<br>Copy URL — simulated clipboard |
| /settings/backup | clicked | 375 | Save backup policy — clicked [request intercepted during click]<br>Create backup — disabled |
| /settings/branding | clicked | 375 | Save branding — clicked [request intercepted during click] |
| /settings/website | clicked | 375 | Save website & publish — clicked [request intercepted during click] |
| /settings/ai-connect | clicked | 375 | Open Aura — dialog, Escape closed (prompt filled)<br>Test connection — clicked [request intercepted during click]<br>Save AI connection — clicked [request intercepted during click]<br>Try Aura — dialog, Escape closed (prompt filled) |
| /security | clicked | 375 | Enable authenticator — clicked<br>Revoke all sessions — clicked [request intercepted during click] |
| /notifications | direct | 375 | Mark all as read — clicked [request intercepted during click] |
| /refunds | direct | 390 | No visible main button label |
| /companies/{record} | direct | 725 | Edit company — dialog on retry<br>Suspend company — dialog on retry<br>Delete — dialog on retry<br>Delete company — dialog on retry |
