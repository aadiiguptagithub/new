# Day 1 — Laravel foundation and authentication

**29 November security recheck.** Day 1 remains verified. Finding D1-RE-001 was fixed in `8d22004` and confirmed through persistent MySQL session regressions. The focused suite passed 28 tests with 226 assertions, and both admin panel authentication flows passed on Chromium. [Day 1 security recheck](../artifacts/test-reports/day-01/security/reverification-2026-11-29/security-summary.md)

Date: 27 November 2026 (Asia/Calcutta). Scope: F01 → F02 → F03 → F04 → F05 only.

Environment: Windows x64; project-local PHP 8.4.28 with pdo_mysql, intl, sodium,
mbstring, sockets and zip; Composer 2.8.4; Node 24.18.0 / npm 11.16.0; Git 2.47.1;
MySQL 8.4.13.1 bound to 127.0.0.1:3307 with isolated atelier_local/atelier_test.
Laravel 13.44.1; Fortify 1.44.0; Pest 4.7.8; Pest Browser 4.3.1; Larastan 3.15.0.
No Redis service, Horizon, Predis or PhpRedis was installed.

F01/F02 source checkpoint: 325da3c. PHPUnit initial architecture checks passed
3 tests / 12 assertions. Redocly lint passed. Corrected MySQL infrastructure
regression passed 10 tests / 46 assertions, zero failures/skips. Reports:
artifacts/test-reports/day-01/f01.xml and f02.xml. Includes migration rollback
and reapply on the isolated test schema; durable queue retry through two worker
processes; concurrent database lock rejection; transaction rollback; live-lock
preservation during bounded cleanup.

Observed and fixed: missing PHP sockets extension; initial lock test released
before competing process boot; framework Fortify auto-routes lacked host scope;
CSS formatting/ESLint browser globals; a browser boolean-attribute assertion;
brand accessible-name mismatch. Initial failures remain documented here and in
Git history; corrected checks are rerun rather than counted as passing skips.

F03: ESLint and Stylelint passed; Vite build passed. Assets measured at 344 bytes
JS gzip and 2272 bytes CSS gzip; Outfit WOFF2 is self-hosted. Two actual Chromium
tests passed on admin.atelier.test and app.atelier.test: axe accessibility,
keyboard dialog open/Escape/focus restoration, 390px overflow check and print
button visibility. Browser coverage summaries attached to JUnit report at
artifacts/test-reports/day-01/browser.xml. F03 feature/unit checks passed 2 tests
/ 14 assertions. Full final-source verification remains pending.

F04/F05 implementation checkpoint: separate providers/guards/brokers, encrypted
host-only sessions with panel-scoped database handler, absolute/idle expiry,
Fortify authenticator enrollment, one-time recovery, verification/reset routes,
rate limits and revocation implemented. Five authentication tests passed (15
assertions). Tenant A/B HTTP test passed (8 assertions), including real password
login, recovery challenge, authenticated context, foreign switch rejection and
suspension. PHPStan/Larastan passed with zero errors after three fixes.

The full suite initially ran 22 tests with 20 passes and two failures. Rollback
needed to process every migration batch; the JSON test client needed explicit
credentials to send its session cookie. Both narrow checks were rerun after fixes.
Latest full regression is recorded in regression.xml; do not infer a full Day 1
pass from narrow tests. Final browser checks again passed 2 tests; lint, OpenAPI
and budgets passed. Gitleaks install initially failed checksum-manifest decoding;
the archive was not executed. Its corrected verification is being rerun.

Remaining Day 1 acceptance: complete authentication browser workflows, CSRF/reset/
verification replay and expiry tests; tenant composite child constraints, job
context cleanup, policy enforcement/matrix, tenant-switch UI; final duplication,
coverage, dependency/secret scan evidence and HTML import validation. F03/F04/F05
must remain incomplete. Local mail uses the array sink; actual reset/verification
email delivery is not configured or verified. No external blockers are implied.

Local fixture credentials: .tools/day01-credentials-local.json (ignored; never
copy into reports). Accounts require MFA setup on first login. Production uses
the interactive platform:owner command, never these fixtures.

Latest verified source checkpoint: 3c6b8a8. Full Pest regression passed 22 tests /
100 assertions, zero failures/skips. PHPStan/Larastan passed with zero errors.
Composer audit and npm audit reported zero vulnerabilities. Gitleaks 8.30.1 was
checksum-verified and scanned all 3 source commits (2.47 MB), no leaks found;
report: artifacts/test-reports/day-01/gitleaks.json. Earlier scan attempted zero
commits because of Git ownership configuration and does not count as evidence.
Canonical progress JSON and HTML embedded snapshot now reflect incomplete gates.

Later days, full security audit,
load tests and production release gates have not run. Remote CI is configured
but has not executed. No production-readiness claim is made.

## V61 continuation — verified checkpoint

This section supersedes the incomplete checkpoint above. Tested application
source: `42d2ab49b3a3640f6b7362b69f9e3ffeb5b8cee2`. F01–F05 mandatory local
acceptance now passes. Day 2 was not started. The existing application and local
credentials were preserved; the only local schema change was an additive migration.
The existing port-8000 server was not restarted. Both app/admin login URLs return
HTTP 200 and resolve to 127.0.0.1 (v61-local-http.json).

V61 is the sole Customer Admin authority. The Super Admin reference hash remains
unchanged. Full script AST/CSS comparison is in docs/v61-reference-diff.json:
406 added, 314 changed and 229 removed resolved CSS rules. Semantic changes and
all retained requirements map to existing module IDs/days in README section 18
and feature-inventory.md. No later-day CRM, provider, questionnaire, BOQ or
conversion endpoint was activated. Removed customer accounting/Kanban remain absent.

Implemented UI: shared sidebar/navigation/header, verified workspace and empty
client/project indicators, actual authorized workspace switch drawer, self-hosted
Outfit, orange/white tokens, responsive cards/tables/forms, buttons/badges,
right-aligned filters and reusable dependent chip dialog. Cancel/Escape restores
the applied draft; Apply sends allowlisted server filters. No prototype database,
fake authentication or Meta token is shipped. Safe screenshots cover 1440, 768
and 390px. Chromium CSS coverage includes dialog/navigation/responsive/print
states; authentication/error and dynamically generated classes were reviewed and
retained. No automatic purge was applied. jscpd found zero clones in 58 files.

Backend additions: domain enrollment/reset actions, HTTP-independent domain code,
registered role Gates and membership policy, opaque scoped membership API,
tenant save/delete enforcement, additive composite session FK/CHECK, actor-only
membership directory, namespaced database cache and tenant job finally cleanup.
Role/status changes revoke sessions. Reset/verification notifications use encrypted
database queue payloads and were actually delivered through a separate worker to
loopback Mailpit. Private local fixture credentials were not regenerated.

Final executed command: `powershell -ExecutionPolicy Bypass -File tools/verify-day-one.ps1`.
The runner records exact executable/arguments, timestamps, exit codes and logs in
artifacts/test-reports/day-01/v61-verification.json. All 13 steps exited zero:

| Check | Verified result |
| --- | --- |
| Pest: Unit, Feature, API, MySQL Database, Console, Architecture, Security | 40 tests, 361 assertions; 0 failures/errors/skips |
| Chromium browser suite | 5 passed; real panel password/TOTP/recovery/revocation, CSRF, cross-host denial, workspace switch, filters, axe, keyboard, responsive and print |
| PHP coverage, Xdebug 3.5.3 | Domain 144/159 = 90.57%; tenant authorization 69/72 = 95.83%; entire app 311/455 = 68.35% |
| PHPStan/Larastan, Pint, ESLint, Stylelint, OpenAPI | Passed; static analysis 0 errors |
| Vite and gzip budgets | JS 598 bytes / 102400 limit; CSS 3221 bytes / 61440 limit; fonts self-hosted |
| jscpd | 0 clones |
| Strict Composer validation and Composer/npm audits | Passed; zero reported advisories/vulnerabilities |
| Gitleaks 8.30.1, redacted Git-history scan | 5 commits / about 3.42 MB scanned; no leaks |
| MySQL | Rollback/reapply, transaction rollback, actual process lock competition, durable job retry, composite FK rejection, scoped cache/worker cleanup and EXPLAIN/index checks passed |

Coverage is PHP test-process line coverage; independent queue workers and browser
server processes are not merged. Domain/tenant targets are met; this is not a
claim of 80% coverage across every console/controller file or branch coverage.
State review covers all explicit role combinations, unknown/inactive roles,
foreign opaque IDs, peer-policy denial, missing/suspended context, worker failure,
expired/replayed verification/reset/recovery and sensitive session revocation.
EXPLAIN uses the small foundation dataset, not a production capacity benchmark.

Failures found and fixed during this continuation: insufficient orange text
contrast (darkened accessible orange), duplicate landmark names, missing default
account attributes in unsaved test instances, explicit JSON-client cookie handling,
five pre-existing formatter violations, and an incorrect setup-php action SHA.
Official Git tags verified all four action pins. The first Xdebug download failed
Windows TLS negotiation; Node HTTPS downloaded the official DLL successfully.
Earlier failed/narrow JUnit files are retained as history; v61-final.xml and the
verification manifest are authoritative. PowerShell may label native stderr info
as NativeCommandError in logs; recorded process exit codes and JUnit remain decisive.

New tools: Mailpit 1.34.0 official GitHub release, verified against the release
asset digest `8f080d41374bf22686606374a0a483c8563c1bf29ae078179792392ff8c911d7`;
Xdebug 3.5.3 PHP 8.4 NTS VS17 x64 from xdebug.org, HTTPS download SHA256
`a94d4fcfe4086a300b2decaf7c04e59f4981aa5e56992d48b55c5e49dfd9b9ee` recorded
locally (not an assertion of an upstream published checksum). Xdebug defaults
off. Mailpit listens only on 127.0.0.1:1025/8025 and sends no external mail.
No Redis, Horizon, Predis or PhpRedis was installed.

Remaining scope: remote GitHub Actions has not executed; full staging ASVS/ZAP,
load/restore drills, provider certification and production approval remain release
gates for their later days. No mandatory local Day 1 acceptance gap remains.
Later module/suite states are preserved; suite evidence is explicitly Day 1 only.
Checklist JSON import is exercised in Chromium and rechecked after synchronization.

To run locally from a new PowerShell terminal:

```powershell
cd C:\xampp\htdocs\atelier-boq
powershell -ExecutionPolicy Bypass -File .\tools\start-database.ps1
powershell -ExecutionPolicy Bypass -File .\tools\start-mailpit.ps1
cd laravel
& ..\.tools\php\php.exe artisan migrate
& "C:\Program Files\nodejs\npm.cmd" run build
& ..\.tools\php\php.exe artisan serve --host=127.0.0.1 --port=8000
```

Run the last command only if the existing port-8000 server is stopped. Keep that
terminal open. For reset/verification delivery, start a separate worker terminal:

```powershell
cd C:\xampp\htdocs\atelier-boq\laravel
& ..\.tools\php\php.exe artisan queue:work database --queue=notifications,foundation,default --tries=3 --timeout=60
```

Customer: http://app.atelier.test:8000/login. Super Admin:
http://admin.atelier.test:8000/login. Local mail: http://127.0.0.1:8025.
Credentials: `.tools/day01-credentials-local.json` (ignored, private; no default
password). Existing authenticator enrollment remains intact. If hosts resolution
is absent on another machine, use tools/configure-hosts.ps1 with its Windows
administrator prompt; existing mappings are preserved.
