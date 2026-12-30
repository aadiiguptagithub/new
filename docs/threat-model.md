# Day 1 threat model

Assets: credentials, TOTP secrets/recovery codes, reset tokens, session IDs,
membership authority and tenant data. Boundaries: browser → exact panel host →
session → guard → email verification/MFA → active membership → policy → MySQL.
The public host has no authenticated panel routes. Queue workers are a separate
execution boundary requiring explicit context restoration and cleanup.

| Abuse case | Required control and verification |
| --- | --- |
| Replay another panel cookie/session | Distinct cookies, guards, panel stamp; cross-host HTTP/browser tests |
| Fixate a session | Regenerate login/MFA, invalidate logout; session tests |
| Brute force password/TOTP/reset | Database rate limits per identity/IP and global IP; HTTP tests |
| Reset or recovery replay | Expiring hashed reset tokens, separate brokers; one-time recovery transaction |
| Skip MFA or email verification | Protected middleware on every authenticated route; negative tests |
| Select a foreign/suspended company | Membership resolution, policy, fail-closed scopes; A/B tests |
| Attach foreign child IDs | Composite tenant foreign keys; real MySQL rejection test |
| Worker leaks previous tenant | finally cleanup, missing-context failure; sequential job tests |
| CSRF/XSS/clickjacking | Framework CSRF, escaped Blade, external assets, strict CSP/frame headers |
| Secrets in source/reports | Ignored runtime state, generated credentials, redacted scans |

Independent security review, staging TLS, full ASVS mapping, active ZAP and load
tests remain later-day release gates. No production security certification implied.

V61 checkpoint controls now have executable regression coverage in Feature,
Security, Database and browser suites. Composite tenant/membership session FKs,
opaque scoped membership reads, cross-context model save/delete denial, policy
403 versus foreign-tenant 404, raw role mass-assignment rejection, escaped tenant
names and finally cleanup after tenant worker failure are tested. Cache summaries
are display data, never authority. Reset/verification queue payloads are encrypted;
actual delivery is exercised through local Mailpit. Provider secrets and future
share links will remain server-controlled on their assigned delivery days.
