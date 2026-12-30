# Day 2 — SaaS Super Admin

**Final gate passed on 29 November 2026.** All implementation parts passed local verification. The authorized hosted Sentry development project received one sanitized Laravel fixture event. Read-only MCP retrieved the exact event. Day 3 awaits explicit authorization. [Verified security fixes](../artifacts/test-reports/day-02/security/remediation/summary.md) · [Hosted Sentry verification](../artifacts/test-reports/day-02/security/sentry-follow-up/sentry-summary.md)

**29 November security recheck.** The combined MySQL baseline passed 129 tests with 1,481 assertions. Final Chromium results passed 11 tests, and two focused private-document regressions passed with fresh ClamAV signatures. No additional Day 2 issue was confirmed. [Combined security recheck](../artifacts/test-reports/day-02/security/reverification-2026-11-29/security-summary.md)

## Super Admin V4 visual follow-up · 30 November 2026

The shared Blade shell uses V4 navigation, typography, cards, tables and page illustrations. Companies now includes the directory actions, the Add company drawer and the company profile layout. Subscriptions uses the V4 register structure, and the invoice register displays totals from settled payments and approved refunds. The owner's simplified header remains in place.

MySQL passed 12 tests with 308 assertions, including filtered company CSV export. One focused Chromium test passed, capturing 19 primary screens and the Add company drawer and checking for page overflow at 390 px. The Vite build, asset budgets, scoped ESLint, Stylelint and Larastan passed. The repository-wide CSS lint still reports existing violations in `components.css`. These screenshots record the layout and real fixture states. Plans with no records and finance states can differ from the populated V4 examples. [Comparison](../artifacts/test-reports/day-02/v4-platform-reference/final/comparison.png) · [Chromium report](../artifacts/test-reports/day-02/v4-platform-reference/final/browser.xml) · [MySQL report](../artifacts/test-reports/day-02/v4-platform-reference/phpunit.xml)

## SaaS support and lifecycle email · 1 December 2026

Workspace owners now create tickets and reply from Customer Admin. Platform Owner and Support staff use the same MySQL conversation, can reply, close and reopen, and see the open-ticket count in Renewals & work when authorized. Ticket writes use tenant-scoped records, idempotency keys and row locks. Assignment, priority, unread cursors and ticket notifications remain open in the extended support roadmap.

Paid subscriptions queue one renewal reminder per billing window when the period ends within seven days. Settled invoices and company suspensions queue the associated configured template. The MySQL outbox and Laravel scheduler deliver to the current verified workspace owner. Interrupted handoffs are recorded as uncertain to avoid duplicate messages. That state requires operator review before any resend. Both migrations ran on local and test MySQL.

Hosted SMTP delivery, hosted Razorpay checkout and refund certification, and the staging recovery drill retain their separate evidence requirements.

The final focused MySQL suite passed 16 tests with 600 assertions. Chromium passed both panel cases, including the platform inbox and workspace ticket creation and reply. Larastan, ESLint and scoped Pint passed. The broader Pint invocation flagged existing formatting in `ManageCompanies.php`. [MySQL report](../artifacts/test-reports/day-02/saas-support/phpunit-final.xml) · [Chromium report](../artifacts/test-reports/day-02/saas-support/browser/browser.xml)

## Local module regression · 1 December 2026

The combined local regression verified the completed SaaS Admin and workspace modules. All 167 selected MySQL cases and 13 Chromium cases passed across the original runs and targeted retests. Hosted Razorpay certification and staging restore coverage remain open. [Regression report](../artifacts/test-reports/regression-2026-11-30/summary.md)

## Renewals and work V4 follow-up

Renewals & work uses the V4 summary cards, renewal queue and payment follow-ups. The renewal and trial counters use current scheduled work. The finance-only panel uses the same outstanding items as the finance report, scoped to the last 30 calendar days. Filters remain available in a drawer. The support card displays a pending count until shared tickets are implemented under Day 5.

Three MySQL tests passed with 163 assertions. Pint, Larastan and focused ESLint passed. Chromium passed the filter drawer, apply and clear actions, and the mobile overflow check. [Renewals screenshot](../artifacts/test-reports/day-02/renewals-v4/browser/work-laravel.png) · [Chromium report](../artifacts/test-reports/day-02/renewals-v4/browser/browser.xml) · [MySQL report](../artifacts/test-reports/day-02/renewals-v4/phpunit.xml)

## Super Admin dashboard chart and workspaces

The six-month revenue overview uses Chart.js 4.6.2 to render orange INR bars and payment tooltips from settled SaaS invoices. The chart module loads when the authorized dashboard displays revenue. The monthly amounts remain readable from a table, and the zero-payment state is explicit. The Customer workspaces table shares the Companies directory markup and shows the owner, workspace, email, plan, status, renewal or expiry date, and authorized Open and Edit actions. The dashboard displays the latest five companies.

Three MySQL tests passed with 154 assertions. They cover inclusion of an approved payment and the finance role's lack of access to the company directory. Pint, Larastan, scoped ESLint and Stylelint, the build and asset budgets passed. npm Audit reported zero vulnerabilities. Gzip sizes were 8,429 bytes CSS and 58,093 bytes JavaScript in total, including the 53.60 kB dashboard chart chunk reported by Vite. [MySQL report](../artifacts/test-reports/day-02/dashboard-v4/phpunit.xml) · [Chart.js integration](https://www.chartjs.org/docs/latest/getting-started/integration.html)

The final Chromium run confirmed the chart canvas paints, the accessible amounts table has six months, the workspace table matches the seven column labels, and Open and Edit point to the authorized company routes. The 390 px overflow check passed. [Dashboard screenshot](../artifacts/test-reports/day-02/dashboard-v4/browser/dashboard-laravel.png) · [Chromium report](../artifacts/test-reports/day-02/dashboard-v4/browser/browser.xml)

## Super Admin action alignment follow-up

The button-only follow-up copied the V4 desktop and mobile button sizes, the primary gradient, hover colors and compact icon-button dimensions into the Super Admin stylesheet. The final Chromium run matched the computed size, padding, border, background and typography values for Add company and template Preview, with the existing layout and responsive checks passing. Vite, scoped CSS and JavaScript lint and asset budgets passed. CSS and JavaScript measured 8,298 and 4,231 bytes gzip. [Button comparison run](../artifacts/test-reports/day-02/v4-button-parity/browser.xml)

The V4 button sizing and alignment now apply across Super Admin page headers, table rows, form actions and drawer footers. Dashboard, company details, renewals, announcements, team and roles, audit, reports and settings use the corresponding V4 section layouts wherever the Laravel workflow provides the underlying data. The simplified header, pending Support tickets workflow and authenticated billing actions explain the remaining visible differences from the sample screens.

Focused MySQL regression passed 22 tests and 518 assertions. Vite, scoped CSS and JavaScript lint, Pint and Larastan passed. Gzip sizes were 8,183 bytes CSS and 4,231 bytes JavaScript. [MySQL report](../artifacts/test-reports/day-02/v4-layout-pass/phpunit.xml)

The final Chromium run passed. It captured 24 V4 and Laravel pairs across 19 main pages, the company profile, Add Company, and Add, Edit and Preview for email templates. It checked common header action alignment, matching Add Company footer button positions and heights, and 390 px overflow. The initial expanded run timed out at sign-out because the screenshot helper left the preview drawer open. The passing run returns to the template list after capture. [Screenshot comparison](../artifacts/test-reports/day-02/v4-layout-pass/final/comparison.png) · [Chromium report](../artifacts/test-reports/day-02/v4-layout-pass/final/browser.xml)

## Shared SMTP and email templates · 30 November 2026

Super Admin owners manage SMTP centrally at `/settings/smtp`. The V4 layout pairs mail server configuration with service controls and stacks the cards on narrower screens. Customer workspaces use the shared mailer for account notifications. Select a server-approved host and port, save the encrypted credential, and configure the sender and reply-to. Save with shared SMTP disabled, run **Check setup**, then enable it after the status reads **Verified**. Changing the endpoint, credential or sender requires a new verification. Remote endpoints require TLS.

Set `PLATFORM_SMTP_ALLOWED_ENDPOINTS` on the server using `smtp://host:port` for STARTTLS and `smtps://host:port` for implicit TLS. Use a sender address verified with the selected provider. Laravel uses the configured `MAIL_MAILER` when shared SMTP is disabled. The per-minute limit applies across workspaces. **Queue emails** controls the verification delivery. Account and security notifications remain queued.

`/settings/email-templates` uses the V4 template library layout and shared right-side drawers for Add, Edit and Preview. The preview preserves placeholders, and the editor lists the placeholders supported by the selected template. A customized Workspace welcome template applies to existing workspace invitations and retains the invitation link and expiration. The renewal, invoice and suspension templates are editable library entries. Their automatic delivery triggers are pending. SMTP verification uses a separate editable template.

Automated tests and provider verification are deferred at the owner's request. The existing Day 2 evidence below applies to the earlier checkpoint.

## Panel navigation performance · 30 November 2026

The panel renders its authorized sidebar links once. Mobile navigation and page search populate from those links when opened. Platform settings and finance menu checks reuse their authorization decision within each render. Private page responses retain their existing no-store policy. The local login measurements before this change ranged from 329 to 999 ms to first byte across four requests. These timings are for sign-in, so they do not establish a before-and-after improvement for authenticated navigation.

The focused Super Admin Chromium check passed on the separate local testing server. It covered login, MFA, sidebar links, mobile navigation and session revocation. The frontend build, targeted ESLint and PHP formatting passed. Compressed assets measured 3.68 kB JavaScript and 6.75 kB CSS. [Chromium report](../artifacts/test-reports/day-02/navigation-optimization/browser.xml)

The Super Admin sidebar now shows the destination heading and a content skeleton before navigating. In Chromium, a deliberately paused invoice request kept the sidebar and loading state visible. Releasing the request displayed the real invoice page and cleared the placeholder. The initial run missed the loading state. The passing run gives the browser a paint opportunity before starting navigation. [Chromium report](../artifacts/test-reports/day-02/navigation-loading/final/browser.xml)

## Platform session and dashboard query follow-up · 30 November 2026

The existing hourly `foundation:prune` schedule removes expired platform session rows in batches of up to 1,000. Super Admin page requests no longer run session garbage collection. Authentication still reads and updates the encrypted session in MySQL and enforces the 20-minute idle timeout and eight-hour absolute timeout. Workspace and website request cleanup policies remain in place.

The four owner dashboard counts use one MySQL statement with separately scoped counts. The query log confirmed one count round trip and the role checks still restrict which counts can be selected. The MySQL regression run passed 20 tests and 211 assertions, covering idle and absolute expiry, revocation, dashboard permissions and the cleanup command. The initial run used a mismatched disposable password in the new test. Correcting the fixture produced the passing run. [PHPUnit evidence](../artifacts/test-reports/day-02/platform-queries/phpunit-final.xml)

## CAPTCHA, gateway, recovery and branding · 30 November 2026

- **CAPTCHA & security.** Super Admin selects Google reCAPTCHA v2, Google reCAPTCHA v3 or Cloudflare Turnstile and can protect either panel's sign-in. Laravel verifies the token with the selected provider and checks the hostname. v3 also checks the returned action and minimum score. Turnstile checks the action. MFA and login limits still apply. Register the exact sign-in hosts with the provider. Set `PLATFORM_CAPTCHA_LOGIN_ENABLED=false` on the server and refresh cached configuration to recover from misconfigured keys while retaining password and MFA checks. Public lead submission remains pending.
- **Payment gateway.** Test stays available in development under `RAZORPAY_TEST_CHECKOUT`. Razorpay Live requires `APP_ENV=production`, `RAZORPAY_LIVE_CHECKOUT=true`, a matching Live key pair, merchant account ID and Live webhook secret. Checkout is on the website and Customer Admin. Test and Live orders use distinct mode snapshots and merchant fingerprints. The existing recurring mandate worker remains Test-only. Live merchant onboarding, hosted checkout and webhook certification are pending.
- **Backup & restore.** Configure `BACKUP_ENCRYPTION_KEY` with a privately stored base64-encoded 32-byte key, `BACKUP_MYSQLDUMP` and `BACKUP_MYSQL_CLIENT` with the server's MySQL tools. Manual jobs run on `php artisan queue:work database --queue=backups --timeout=125`. The scheduler uses the daily or Sunday schedule at 02:00 app time. Keep the queue connection's retry timeout above 125 seconds. Recovery uses an explicitly configured separate, empty `atelier_restore_*` schema and a dedicated DB account restricted to that schema. The verified scope is MySQL. Archive download supports offsite custody, and automatic offsite replication, private-file backups and staging recovery targets remain pending.
- **Branding & legal.** The public website and sign-in use the saved platform name and HTTPS Terms, Privacy and Support links. The public homepage can display the saved tagline.

The focused PHP suite passed 25 tests and 414 assertions. Provider replies were simulated locally with HTTP fakes. A real MySQL drill created a 125,435-byte encrypted archive and restored 45 tables and 30 migrations on a disposable target. The restore rejected a tampered archive and a non-empty target. The local billing schema migration completed. Static analysis and the frontend build passed. The first PHP run caught a sandbox copy regression and a stopped loopback SMTP sink. The final run passed after the sandbox label was restored and the sink started. Chromium passed all four authenticated settings screens after the navigation test captured the loading state before the request. [PHPUnit](../artifacts/test-reports/day-02/platform-settings-follow-up/phpunit-final.xml) · [Restore evidence](../artifacts/test-reports/day-02/platform-settings-follow-up/database-restore.json) · [Chromium](../artifacts/test-reports/day-02/platform-settings-follow-up/browser-final/browser.xml)

## Company onboarding drawer · 30 November 2026

Super Admin can enter the complete company profile, optionally upload four checklist documents and choose a published plan, billing cycle and initial status from one drawer. Company creation, plan assignment, quota reservations and the owner invitation share the existing idempotent workflow. A paid plan starts with a 14-day trial; instant Active is available for free plans. Owner access uses a single-use invitation followed by MFA. Checklist documents are private, limited to 1 MB each and quarantined before scanning. Missing or rejected checklist files can be uploaded from the company’s Documents tab. The directory and profile show real plan, status, renewal and usage data.

The additive migration ran on testing and local MySQL. The focused suite passed 21 tests and 416 assertions with real ClamAV, including duplicate submission and paid activation rejection. Chromium passed drawer creation, trial assignment, Mailpit delivery, invitation redemption, owner MFA, suspension and session revocation. The first run exposed a leaked Blade loop variable in the drawer and a missing scanner path in testing. Both were corrected before the passing runs. [PHPUnit](../artifacts/test-reports/day-02/company-onboarding/phpunit-final.xml) · [Chromium](../artifacts/test-reports/day-02/company-onboarding/browser/browser.xml)

## Connected company subscriptions and billing · 30 November 2026

Company, subscription and plan detail pages now link by public identifiers. Company billing opens the scoped invoice ledger, payment ledger and manual-payment view. The finance export uses the same company scope, recent confirmation and audit logging. Free subscriptions stay out of the manual payment form. Owners can assign an active free plan from Companies or Subscriptions. The new company MFA switch defaults to required. An unenrolled owner with exactly one active workspace membership may use password-only access if the platform owner switches it off at onboarding. Additional active memberships and enrolled authenticators retain MFA, and Super Admin still requires it.

The local Free plan is published at ₹0 monthly and annually. A dedicated local owner signed in, verified the selected company and Customer Admin billing, received an authorization denial on the Super Admin API and signed out. The credential file is private and excluded from evidence. The mandatory-MFA onboarding journey passed separately in Chromium. MySQL verified 63 tests and 989 assertions across company management, plan publishing, entitlements, billing, refunds, reports and authentication. The final scoped ledger export suite passed 2 tests and 105 assertions. The reference layout was adapted to the real workflow. Settlement issues SaaS invoices, and hosted Razorpay certification remains pending. [MySQL](../artifacts/test-reports/day-02/connected-company/phpunit-final.xml) · [Export](../artifacts/test-reports/day-02/connected-company/ledger-export.xml) · [Chromium](../artifacts/test-reports/day-02/connected-company/browser/browser.xml) · [Local owner](../artifacts/test-reports/day-02/connected-company/local-owner.json)

## Approved remediation checkpoint

Source `210d51e` fixes S01 owner invitation revocation and redemption, B07 SMTP
endpoint and delivery controls, S04 signature freshness, Apache checkout access,
and CORS for panel APIs. See the [remediation evidence](../artifacts/test-reports/day-02/security/remediation/verification.json).

`PLATFORM_SMTP_ALLOWED_ENDPOINTS` accepts comma-separated `smtp://host:port` or
`smtps://host:port` entries. The local default is `smtp://127.0.0.1:1025`.
When the new setting is absent, existing host lists allow port 1025 on
`127.0.0.1` and implicit TLS on port 465 for other listed hosts. Set an explicit
endpoint for any existing custom port. Remote SMTP requires TLS. The panel shows
an Uncertain result after an ambiguous handoff, and the queue preserves that
state without automatic resubmission.

Configure FreshClam to update the definitions directory regularly. The default
application age limit is `COMPANY_SCAN_MAX_AGE_HOURS=96`. A stale daily database
makes the upload route unavailable and holds existing files in quarantine.
Previously quarantined jobs can retry after verified definitions are updated.
[ClamAV signature management](https://docs.clamav.net/manual/Usage/SignatureManagement.html)

For Apache use Laravel's `public/` as the document root. The checkout protection
was verified on Apache 2.4 using `.htaccess` with `AllowOverride All`. A server
that manages overrides centrally needs equivalent directory access rules.
[Apache authorization directives](https://httpd.apache.org/docs/2.4/mod/mod_authz_core.html)

## Replacement security assessment checkpoint

Source reviewed `b82a814`. The compatible Windows stack executed native Semgrep,
Gitleaks, Pest/PHPUnit on MySQL, Larastan, Composer/npm audits, the 11-case
Playwright suite and local passive OWASP ZAP via MCP. Enlightn 2.10.0 could not
resolve against Laravel 13 and Larastan 3. Supported Laravel configuration checks
passed. The initially skipped S04 scanner case passed with real ClamAV, and the
real SMTP regression passed with Mailpit. Gitleaks' historical match was a
verified artifact digest. ZAP observed eight anonymous loopback requests and its
passive queue drained. Sentry OAuth access and runtime instrumentation were
unavailable. The independent audit identified one High finding awaiting user
approval. The gate remains blocked and Day 3 requires explicit instruction.

See the [verification manifest](../artifacts/test-reports/day-02/security/verification.json)
and the [independent audit](../artifacts/test-reports/day-02/security/ai-security-audit.md).

## Historical D2-A checkpoint

28 November 2026, Asia/Calcutta. **D2-A complete. S02 and Day 2 remain incomplete.**
Next eligible part is D2-B on the next Continue; it was not started here.
Tested source: `93ca3dcdfe241f06754033028e08f914eab83c8b`.
Historical Day 1 source/evidence remain `42d2ab4` / `e499223`.

## Delivered scope

Platform `/plans` and `/api/v1/platform/plans` now support indexed, bounded plan
listing/search/status filters, detail/history, create, metadata edits, new price
versions, explicit publication and archive. Owner can mutate; active owner,
finance and operations can read. Unknown/support/customer identities cannot access
the catalogue. Existing exact hosts, independent cookies/guards, verification,
MFA and recent confirmation protect the routes. Policy checks precede opaque-ID
lookup; controllers delegate validation and transactional changes.

Monthly/yearly INR prices use exact integer minor units. Names, descriptions and
prices are version snapshots. New drafts preserve the published pointer until
explicit publish; archive retains all versions/events. There is no delete API.
MySQL unique/composite foreign keys and CHECK constraints protect codes, version
ownership, bounds and publication state. Application model guards reject version
updates/deletes; privileged raw SQL is not prevented by immutability triggers.

Mutations lock and reauthorize the current actor, lock the plan and check revision.
Actor/environment/operation-scoped hashed request keys retain safe responses for
72 hours; matching retries replay, altered/expired keys and stale writes return
409. Plan code/version uniqueness also protects independent business identity.
CSRF and a 30/minute per-actor mutation limiter apply to JSON and form routes.

S02.1 remains **partial at parent-module level**: price snapshots/references are
tested, but subscriptions do not exist yet. D2-B must add consumers retaining
their original versions, entitlements, lifecycle states and concurrent limits.
No checkout, payment, company/CRM or later-day business module was implemented.

UI-01–06 corrections under F03 include panel-specific 254/235/225px rails,
900/850px collapse thresholds, warm surfaces, 12px cards, 14px body/reference
titles, 1900px content bounds and V61 18px mobile card bottom padding. Native
drawers have scrollable bodies/pinned actions; filters are 440px, platform ordinary
drawers 560px, wide variant 780px, current customer ordinary drawers 680px.
Plan cards/forms reuse Blade fields, badges, chip filters and existing Vanilla JS.
Accessible dark orange and self-hosted Outfit are preserved. Full visual,
responsive, keyboard, accessibility and print browser verification awaits D2-GATE.
Only F03 checks 2 and 4 were selectively queued for revalidation; its implementation
checkmark and previous verified record are preserved. Other Day 1 states remain.

CI-01 now runs part backend/static checks on push/PR. Full browser requires explicit
`workflow_dispatch` with `day_close=true`. New report helpers accept
`ATELIER_REPORT_DIR` under `artifacts/test-reports`; the current default is
`artifacts/test-reports/day-02/part-a`. No remote CI execution is claimed.

## Executed verification

Environment: existing Windows x64, PHP 8.4.28, Laravel 13, Xdebug 3.5.3 for test CLI
only, real MySQL 8.4.13.1 on loopback 3307, Node 24.18.0, Vite 8.4.0. Existing
database cache/session/queue configuration retained; no Redis components installed.

Reproduce from the outer repository in PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\verify-part-a.ps1
```

This runner never executes the historical full-database rollback suite, rotates
credentials, restarts port 8000 or launches the full browser/Strix assessment.
It uses the isolated test schema and disposable identities. The concurrency test
removes only its committed fixtures; ordinary tests roll back transactions.

| Actual check | Result |
| --- | --- |
| Unit, Feature, API, Security, Architecture, targeted MySQL and Console regression | **70 tests / 535 assertions; 0 failures/errors/skips** |
| Parallel MySQL/PHP requests | 20 identical create requests → one effect; 20 competing distinct-key versions → one success / 19 conflicts |
| Price/authorization/host/CSRF/recent confirmation/XSS/validation/replay tests | Passed in the regression above |
| MySQL constraints and query budgets | Passed; catalogue queries constant at 1 versus 50 rows, ≤4 catalogue queries |
| 1,000 synthetic catalogue-row EXPLAIN | Status/name range uses composite index; prefix OR uses index merge; version history uses plan/version index. Not a load benchmark |
| Pint / Larastan level 5 | Passed / 0 errors |
| ESLint / Stylelint / OpenAPI | Passed |
| Vite build / bundle budgets | Passed; **JS 617 / CSS 3,766 gzip bytes**, limits 102,400 / 61,440 |
| Duplication | 0 clones in configured app/resources scope |
| Composer strict validation / locked audit / npm audit | Passed; audit reports saved |
| Gitleaks | Passed; scoped to the committed D2-A source change, redacted report |
| Blade compile/cache and clear | Executed successfully before source commit |
| Existing platform/customer login URLs | Both HTTP 200 on existing port-8000 server; no restart |

Measured PHPUnit line coverage: domain **90.59%**, new plan domain **97.92%**,
tenant authorization **95.95%**, whole application **72.35%**. Independent PHP
concurrency/worker processes are not merged; these are not branch-coverage claims.

Primary evidence: [verification.json](../artifacts/test-reports/day-02/part-a/verification.json),
[checks.json](../artifacts/test-reports/day-02/part-a/checks.json),
[Pest JUnit](../artifacts/test-reports/day-02/part-a/pest.xml),
[coverage](../artifacts/test-reports/day-02/part-a/coverage-summary.json),
[MySQL query plans](../artifacts/test-reports/day-02/part-a/plan-query-plans.json).
The manifest lists all 61 source files and exact commands/exit codes. PowerShell
native output logs were decoded from UTF-16 and saved as UTF-8 for review; results
were not changed. Initial/failing reports are retained alongside final evidence.

## Actual failures and corrections

1. An optional immutability-trigger migration failed with MySQL 1419 because the
   limited schema user lacks SUPER under binary logging. No global privilege or
   server setting was changed. Only the four newly created, verified-empty test
   tables were recovered; existing foundation row counts were unchanged. Removed
   optional triggers, retained app/API append-only guards, reapplied successfully
   to test MySQL, then applied the additive local migration successfully. No schema
   reset, fixture overwrite or old migration rewrite occurred.
2. First static/frontend run found a redundant nullsafe timestamp call and CSS
   formatting/selector-order errors. Corrected types/order/formatting without
   suppressing rules. Final static/lint checks pass.
3. First broad regression was 68/69: the new CSRF-negative test bound deprecated
   `ValidateCsrfToken`, which is not Laravel 13's active middleware. Retrieved
   Context7's Laravel 13 upgrade/CSRF guidance, confirmed installed source, bound
   `PreventRequestForgery` only in that test and verified actual 419 rejection.
   Corrected narrow run passed 13 tests; final expanded regression passes 70.
4. Evidence assembly initially encountered Windows PowerShell UTF-16 native logs;
   corrected decoding before reading measurements and synchronized state only
   after validating all 12 actual successful check records.
5. The preservation assertion caught a shallow-copy history snapshot sharing its
   checkbox array with the new F03 state. Restored the historical snapshot directly
   from the committed baseline and verified exact equality before saving evidence.
   The application and historical report files were unaffected.

## Documentation and tool preflight

Actual read-only JSON-RPC Context7 MCP calls to `https://mcp.context7.com/mcp`
executed before implementation: initialization, tool discovery, library resolution
for Laravel/PHP/MDN and official docs queries for transactions/locks, requests,
migrations/composite indexes, integer/enums and dialogs/forms. Laravel queries
reported no indexed version 13 and served current docs whose returned source
links are `laravel/docs/blob/13.x`; compatibility was also checked against installed
framework source. This fallback is not represented as an exact version-index hit.
CSRF follow-up retrieved the actual 13.x middleware rename. Retrieval metadata,
timestamps, response hashes and source links are saved in
[context7-retrieval.json](../artifacts/test-reports/day-02/part-a/context7-retrieval.json).
Full text stays in ignored `.tools`; no private application data was sent.

Reusable official transport for the next part, using public technical queries only:

```powershell
& "C:\Program Files\nodejs\node.exe" .\tools\context7-mcp.cjs query /laravel/docs "Public technical documentation query" 13.x
```

Sentry MCP/instrumentation is absent: applicable runtime diagnostics were **not
reviewed**, rather than reported as zero exceptions. Strix is unavailable and
remains a day-close tool prerequisite. Full Playwright/reference/axe/responsive
and Strix assessments were **not run**, as explicitly required by the part-wise
contract; they belong to D2-GATE after D2-A–H. Remote CI, providers, load, staging
and production are not passed. Existing Day 1 assessment reports are unchanged.

## Run and local access

Existing server remains running. If it has been stopped, from **CMD**:

```bat
cd /d C:\xampp\htdocs\atelier-boq
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\start-database.ps1
cd laravel
..\.tools\php\php.exe artisan serve --host=127.0.0.1 --port=8000
```

PowerShell equivalent from the outer repository:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\start-database.ps1
Set-Location .\laravel
& ..\.tools\php\php.exe artisan serve --host=127.0.0.1 --port=8000
```

Keep existing Windows hosts mappings for `admin.atelier.test` and
`app.atelier.test` to `127.0.0.1`.

- Super Admin login: `http://admin.atelier.test:8000/login`
- Customer login: `http://app.atelier.test:8000/login`
- Plans after platform login: `http://admin.atelier.test:8000/plans`
- Existing credentials: ignored private `.tools/day01-credentials-local.json`
  outside the Laravel public root; passwords were not changed or copied to reports.

Source commit precedes this evidence/progress checkpoint. Stop here; next part
is D2-B, and S02's whole-module criteria remain pending until that work is verified.


### User-requested loading/navigation correction — 28 November 2026

Source `019bfee8b28a730e1e2bb2d8f0a79e212a11cadc`. Shared auth/panel asset component preloads the local Outfit
font while retaining render-blocking CSS in the head and deferred module JS. No
body hiding or client-side auth/data cache. New `start.cmd` invokes the bundled
PHP server with OPcache and timestamp checking on every request. Only content-
hashed public CSS/JS/woff2 files get immutable caching; authenticated HTML remains
private/no-store. Existing port 8000 is preserved; restart it manually with the
new command to activate the runtime improvement. No global php.ini/config changes.

Measured isolated warmed login median TTFB: **362.14 → 81.45 ms (77.5% lower)**
across eight requests per mode. This is a local observation, not a production SLA
or a measured 77.5% improvement for every sidebar click. Focused Chromium test
measured no layout shift (CLS 0), first content paint after CSS response, one font
request, cached CSS/fonts on subsequent real authenticated sidebar navigations,
and no page JS errors. Observed sidebar timings are saved in the report.

Validation: **19 Pest tests / 165 assertions** and **2 focused browser tests**
passed; PHP syntax, Pint, frontend lint, build and budgets passed. JS 617/CSS 3766
bytes gzip unchanged. Initial browser test had one incorrect crossorigin assertion;
corrected to Chromium's normalized anonymous value and rerun successfully.
[Evidence](../artifacts/test-reports/day-02/loading-fix/verification.json).
Full day gate/Strix remain pending; this targeted browser regression is justified
by the reported loading issue. Historical reports, credentials and data preserved.

CMD from the outer project, after stopping the old server with Ctrl+C:

```bat
cd /d C:\xampp\htdocs\atelier-boq
start.cmd
```

Next business part remains D2-B; it has not started.


## Full frontend prerequisite for D2-B — 28 November 2026

User explicitly authorized all reference presentation screens before D2-B, with
visible **UI preview · Backend pending** chips. UI source: `859c6b67ad55cf2f2593343f908c70ab3f42f900`.
Implemented **36 customer + 25 platform** screen definitions under authenticated
`/ui/{screen}` routes, plus the existing live plans/account foundation. Distinct
layouts include dashboards, directories, client/company/project details, BOQ,
measurement, quotation/invoice previews, templates, settings, call outcome with
inline questionnaire editor, widget studio and support conversations. Shared
sidebar/header, clock, search, notifications preview, context strips, native
drawers, tables and responsive controls use reusable Blade/CSS/Vanilla JS.

Both headers are sticky. Outfit is self-hosted. Reference computed styles at
1440px matched: body 14px; customer title 29px/sidebar 235px; platform title
32px/sidebar 254px; both topbars 72px and rgb(253,251,249). These live measurements
supersede the earlier static documentation's platform 29px/white customer topbar
notes. Accessible dark-orange text/buttons remain; no false pixel-identical claim
is made for sample-data states or intentional pending-backend indicators.

Actual source-linked checks: **17 HTTP tests / 415 assertions**, **2 targeted
browser tests**, **183 screen/viewport renders** at 1440/768/390, zero errors or
skips. Sticky scrolling, mobile navigation/Escape, representative axe, filter
preview, inline questions and widget preview passed. Pint, ESLint/Stylelint and
Larastan passed; all five recorded native exit codes are 0. Duplication check
reported 0 clones in configured app/resources scope. Build/budgets pass: JS
1518/CSS 5948 gzip bytes.

Future actions are disabled or preview-only; no browser business database,
provider tokens, generated share URLs, real customer records or fake save/send/
payment/connection success. Read-only routes enforce host/auth/MFA/tenant/role
boundaries and reject POST. Preview chips apply to each pending section; working
plan/account pages retain their actual backend behavior. Existing credentials,
data, port 8000, approved reference bytes and all old reports are preserved.

Evidence/inventory/screenshots: [UI verification](../artifacts/test-reports/day-02/ui-refresh/verification.json).
Initial Blade, lint and locator failures are retained and explained there. This
is targeted verification of the explicit frontend change, not the full Day 2
business/Strix gate. F03's remaining full-gate criteria are not fabricated passes.

Customer preview: http://app.atelier.test:8000/ui/dashboard
Super Admin preview: http://admin.atelier.test:8000/ui/dashboard

UI prerequisite complete. Next authorized work in this run: **D2-B / S02**.
D2-C and future business backends remain outside this run.


## D2-B / S02 complete — 28 November 2026

Source `9807b42dc998748c14d4073c76bd77a770bfc6c1` precedes this evidence checkpoint. D2-B implements
immutable seat/project/storage limits and Meta feature snapshots; exact decimal
GB → integer byte conversion; subscription version retention; owner-only existing
company trials, suspension/resumption; effective trial/active/grace/expired/
suspended states; scheduled idempotent expiry; tenant-scoped quota reservation,
replay and release. Existing active memberships consume seats when assigned.
Business transactions roll back their claims together with their own writes.
No company/project/document backend was pulled forward.

Working platform pages: /plans and /subscriptions. Working subscription sections
are labelled Database-backed; every presentation-only section retains the visible
**UI preview · Backend pending** chip. All 61 presentation screens were delivered
in the preceding UI checkpoint; their separate evidence remains unchanged.

Actual final verification: **100 Pest tests / 1035 assertions**,
zero failures/errors/skips, all **12** part checks exit 0. Pint, Larastan,
ESLint/Stylelint, OpenAPI, build/budgets, duplicate review, strict Composer
validation, Composer/npm audits and source-change Gitleaks pass. Gzip JS
**1518 bytes**, CSS **6011 bytes**. Line coverage:
domain 92.48%, entitlement domain 96.07%,
tenant authorization 96.05% (CLI process only;
worker coverage not merged; not branch coverage).

The quota test launched 80 independent PHP/MySQL requests in four 20-worker
phases: identical keys → one effect; seats → two new seats plus one existing;
projects → three successes; storage → ten 10-byte successes against 100 bytes.
Over-limit workers denied access. Tenant A/B, unknown/missing context, foreign
composite FK, stale revision, forged paid activation, role and recent-confirmation
checks pass. Query-plan reports show real indexed lookups, not a capacity claim.

One focused Chromium owner journey passed against this source: MFA, real plan
creation with limits, publish, real trial, suspend and resume; axe and overflow
checks pass at 1440/768/390. Existing port 8000 was preserved; browser identities
and their business rows were disposable on port 18080. This is not the full
D2-GATE business/browser/Strix assessment. Screenshots and steps are in part-b/.

Guarded isolated MySQL rollback/reapply of only the latest two empty D2-B
migrations passed, preserving legacy rows. Local migrations were additive only;
legacy rows/snapshots and the private credentials file were byte-preserved.
No reset, seed, credential rotation or running-server restart.

Paid activation has **no public HTTP endpoint**. Only the internal
VerifiedSubscriptionPeriod port can grant periods after amount/currency/cycle/
version/tenant/date checks, globally unique reference deduplication and overlap/
gap/suspension guards. Tests use a trusted internal receipt fixture, not a real
provider verification. Day 3 must supply verified capture/account/mode/order
reconciliation; no fake settlement or provider certification is claimed.

Recorded corrections: duplicate casts compile failure; semantic MySQL JSON key
order assertions; redundant nullsafe static warnings; an unsupported validation
rule discovered by malformed-unit tests (500 fixed to 422); explicit non-null
suspended-state CHECK semantics. Initial failures and aborted empty reports are
identified in verification.json, never counted as passes. Context7 retrieval
actually ran; its version fallback and source links are recorded separately.

[Source-linked verification](../artifacts/test-reports/day-02/part-b/verification.json) lists changed files,
commands, outcomes, coverage, concurrency and limitations. Existing Day 1, D2-A,
loading/UI evidence and immutable reference bytes are unchanged. Only S02 module
completion changed; F03's full-gate revalidation and all other module states stay
as previously recorded. Sentry tool/instrumentation and Strix remain unavailable;
full day-close assessments, remote CI, provider/load/staging/production gates are
pending. **Stop here. Next eligible part: D2-C on a later Continue.**

Run from CMD only when port 8000 is stopped:

```bat
cd /d C:\xampp\htdocs\atelier-boq
start.cmd
```

PowerShell equivalent: cd C:\xampp\htdocs\atelier-boq then .\start.cmd.
Login URLs: http://admin.atelier.test:8000/login and
http://app.atelier.test:8000/login. Existing local credentials remain in the ignored
private .tools/day01-credentials-local.json outside laravel/public; never publish it.

Reproduce part checks: powershell -NoProfile -ExecutionPolicy Bypass -File
tools/verify-part-a.ps1 -Part D2-B -ReportDirectory artifacts/test-reports/day-02/part-b.
Targeted browser command: from laravel with ATELIER_PHP, PLAYWRIGHT_BROWSERS_PATH,
ATELIER_FAST_SERVER=1 and ATELIER_REPORT_DIR set, run npx.cmd playwright test
tests/browser/entitlements.spec.js. Full browser assessment stays at D2-GATE.

## Navigation, offcanvas and Customer V61 follow-up — 28 November 2026

Source `0ffe2f3351b186c37c773b0e8fd0d306f4d98925`. Both panels use per-page SVG
icons and the same authorized links in the desktop sidebar, mobile navigation
and page search. Account Security displays the selected active company's menu
after MFA. Account recovery and security remain available when company access
is lost. The display lookup does not establish a tenant context.

Company owners see company settings. Managers see sales and costing previews,
sales users see lead and form previews, estimators see costing previews, and
viewers see shared read-only pages. Platform finance sees billing previews,
operations sees company and renewal previews, and support sees ticket previews.
Live Plans and Subscriptions links use the existing policies. Preview routes
apply the same permission checks as the menus.

Drawers have a grey backdrop that closes on outside click or tap. Mobile
drawers leave room for the backdrop and mobile navigation opens from the left.
The Customer dashboard follows V61's tasks banner, four metric cards and
recent enquiries order. Its context bar uses the V61 warm surface and places
workspace switching beside the active company on small screens. Preview labels
and disabled saves communicate the pending business backend.

The final run passed 14 Pest tests with 463 assertions and three Chromium
tests, including 108 Customer screen and viewport combinations at 1440, 768
and 390px. The 320px dashboard check verified no horizontal overflow and
correct context row alignment. Browser checks exercised native and fallback
outside dismissal, inside click, Escape, focus restoration, filter reset,
MFA and representative axe scans. Font sizes, rail width and header dimensions
and background matched the measured V61 values. Pint, Larastan, frontend lint,
build and bundle budgets passed. Gzip sizes were 1,731 bytes JS and 6,170 bytes CSS.

An initial 320px run missed the chosen height threshold. The final check verifies
row alignment directly after placing the workspace and switch action explicitly.
The two browser suites were run separately so each could enroll fresh MFA
fixtures. [Verification reports](../artifacts/test-reports/day-02/navigation-drawers/verification.json).


## Day 2 remaining modules verified — 28 November 2026

D2-C through D2-H are implemented in source `f18dc0964e9100cdc7f461008c67325372073a06`. The checklist test
correction is `eb863a5`.

- **S01** — Company creation, real queued owner email, single-use correct-host setup, MFA, scoped profile and membership changes, company suspension/reactivation, session revocation, filtered directory and audited history.
- **S04** — Scoped company tabs, storage quota, MIME/extension/size validation, private quarantine, actual ClamAV scan, audited download and failure closure.
- **B06** — Scheduled and targeted workspace notices, owner-only staff onboarding and changes, append-only application audit records and redacted CSV export.
- **B07** — Authorized encrypted platform settings, branding/legal and CAPTCHA configuration, safe gateway test configuration, real SMTP template delivery and database-worker retry/failure.
- **S03** — Authorized dashboard counters, bounded work and date filters, MySQL indexes and repeatable renewal/expiry commands.

The local checks passed **122 Pest tests / 1420 assertions**,
**11 Chromium tests** and **183 Customer/Super Admin screen and viewport
renders**. All 12 regression, lint, static, build, budget and audit checks passed.
Gzip bundles are JS **1856 bytes** and CSS **6190 bytes**. Domain line coverage was
92.39% and tenant authorization was 95.83%. MySQL index
and query plans, real Mailpit delivery and worker retry, and the official ClamAV
scan are recorded in the [verification report](../artifacts/test-reports/day-02/remaining/verification.json).

Chromium exercised company creation, the real owner email and customer MFA,
trial assignment, suspension and session revocation. Local additive migrations
preserved the existing data and credentials. Existing port 8000 remains running,
and local queue and scheduler processes are active.

**Historical D2-GATE status under the previous policy.** No approved Strix tool
was available. Sentry has no project instrumentation or connector. Payment and
CAPTCHA settings remain configuration for the assigned integration days. Staff
roles and company document access are restricted by their server policies.
Day 3 remains pending.

From the project root in CMD, start the web server when it is stopped with
`start.cmd`. In separate terminals, the local background services can be run from
`laravel` with `..\.tools\php\php.exe artisan queue:work database --queue=notifications,documents`
and `..\.tools\php\php.exe artisan schedule:work`. Local mail is at
http://127.0.0.1:8025. Existing credentials remain in the ignored private
`.tools/day01-credentials-local.json`.
## Persistent local SaaS demo data · 1 December 2026

The owner selected the existing Atelier Free Demo Studio for a paid demo plan.
It now uses DEMO Studio Paid at INR 999/month. Finance shows one synthetic cash
settlement and invoice, plus rejected and pending manual examples. Operations
shows two support conversations, two targeted notices and three demo staff roles.
The existing customer credentials still work. Ten browser result groups passed;
seven populated pages returned HTTP 200 without page errors or desktop/mobile
overflow. Rerunning the guarded provisioning helper inserted no duplicates.
These are local demo receipts, not real money or verified Razorpay captures.
[Evidence](../artifacts/test-reports/day-02/saas-demo-data/summary.md).

## Finance summary UI · 1 December 2026

The report summary uses four platform KPI cards with muted currency labels,
aligned amounts and shared icons. Desktop/tablet/phone render four/two/one
columns. Two MySQL tests / 47 assertions and the focused live Chromium check
passed, along with build, scoped CSS lint and asset budgets. Billing data and
totals are unchanged. [Evidence](../artifacts/test-reports/day-02/finance-summary-ui/summary.md).

## Invoice detail UI · 1 December 2026

The invoice page uses responsive metadata, a payment-status badge, four payment
summary cards, aligned refund fields/actions and shared empty-state presentation.
The isolated MySQL invoice/refund suite passed 2 tests / 112 assertions; focused
Chromium verified the requested local invoice and unchanged amounts. Build,
scoped CSS lint and budgets passed. [Evidence](../artifacts/test-reports/day-02/invoice-detail-ui/summary.md).

## Sidebar scroll position · 1 December 2026

The shared sidebar preserves its position between page loads and ensures the
active item is visible. Only the navigation container scrolls. Five focused
Chromium checks passed, covering lower-menu navigation, refresh, browser Back
and unavailable browser storage. Changed-file ESLint, build and budgets passed.
[Evidence](../artifacts/test-reports/day-02/sidebar-scroll/summary.md).

