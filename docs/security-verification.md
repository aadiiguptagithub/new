# End-of-day security verification

Run this workflow after all implementation parts of a day are complete. During a part, run the relevant unit, feature, MySQL, API, lint and static checks. Keep the seven-day module sequence and its acceptance criteria in README section 13. Retain historical Strix records as assessment history. The current gate uses the Docker-free workflow below.

## Compatibility and local scope

Check the installed Windows, PHP, Laravel and Node.js versions against the official package requirements and lockfiles before setup. Install Windows tools locally from their official releases and verify supplied digests. Keep scanners, tool caches, fixture credentials and raw captures out of source control. Use the isolated MySQL test database, synthetic accounts and an explicit loopback host/route allowlist. For ZAP, use an isolated session, local-only proxy and MCP endpoints, and passive examination of ordinary application traffic. Keep authenticated traffic, if authorized, isolated from published reports. Exclude production, real provider integrations, unrelated localhost services and customer data.

- [Context7](https://context7.com/docs/overview) supplies current framework and library documentation per part. Record the version actually returned and any index fallback. See `tools/context7-mcp.cjs`.
- [Larastan](https://github.com/larastan/larastan) uses the checked-in `laravel/phpstan.neon`; PHPUnit uses the existing Pest runner and project suites. Collect JUnit XML and Larastan JSON.
- [Enlightn](https://github.com/enlightn/enlightn) 2.10.0 requires Laravel 9–11 and Larastan 2. The existing Laravel 13 and Larastan 3 cannot satisfy those constraints. Use supported Laravel configuration checks, Laravel-specific tests and independent review as the fallback. Recheck compatibility at future day gates.
- [Semgrep](https://github.com/semgrep/semgrep) runs natively on Windows with a compatible Python wheel. Run static rules locally with metrics disabled and record the version, rule configuration, file scope and parser errors. [Gitleaks](https://github.com/gitleaks/gitleaks) runs natively against reviewed Git history and release evidence with redaction. Record the exact revision range.
- [Composer Audit](https://getcomposer.org/doc/03-cli.md#audit) and [npm Audit](https://docs.npmjs.com/cli/commands/npm-audit) check the existing lockfiles. Preserve the JSON and the exit codes.
- [Playwright](https://playwright.dev/docs/test-reporters) uses the existing isolated suite for functional, responsive, accessibility and V61/V4 comparisons. Record fixture scope and each run's counts, and keep private traces in ignored storage.
- [ZAP](https://github.com/zaproxy/zaproxy) uses the [official MCP Integration add-on](https://www.zaproxy.org/docs/desktop/addons/mcp-integration/). Record observed scope, passive queue completion and the report. Keep the listener and its credentials local.
- [Sentry MCP](https://mcp.sentry.dev/) requires OAuth and an authorized, instrumented development project. Scope to that project and collect sanitized runtime findings. Record a blocker if project access or instrumentation is missing.

## Execution and approval

1. Verify all scheduled parts are complete and record the audited commit.
2. Run PHPUnit and Larastan.
3. Run Semgrep, Gitleaks, Composer Audit and npm Audit.
4. Run Enlightn when compatible. Record the compatibility limitation and run the Laravel fallback when required.
5. Run Playwright's full day suite against both UI references.
6. Complete the local ZAP passive assessment through its official MCP integration.
7. Review Sentry runtime findings for the instrumented development environment.
8. Conduct an independent AI-assisted code review using [OWASP Top 10:2025](https://top10.owasp.org/2025/0x00_2025-Introduction/), [OWASP API Security Top 10:2023](https://devguide.owasp.org/en/07-training-education/07-api-top-ten/), [OWASP ASVS 5.0.0](https://asvs.owasp.org/) and [Laravel security documentation](https://laravel.com/docs/13.x/authentication) retrieved through Context7 where available. Recheck the applicable versions at future gates. Review routes/API, middleware/policies, controllers, actions/models, queries/migrations/transactions, authentication/MFA/sessions, frontend and backend validation, files, queues/scheduler, environment, both panels, tenant scoping and subscription enforcement.
9. Consolidate and deduplicate scanner, review and functional findings. Separate confirmed issues, suspected issues and false positives. Use Critical, High, Medium, Low or Informational severity. Record a unique ID, title, description, CWE where applicable, module, exact file and line, root cause, evidence, impact, remediation, suggested regression and status.
10. Present the report for owner review and wait for explicit approval before applying fixes. After approval, fix the agreed issues and run the affected regressions. Update TASKS, MEMORY, the daily checkpoint and evidence. Verify that all required checks executed successfully, UI review is complete and all Critical and High findings are resolved before passing the gate. Record any unavailable check and continue supported checks. Preserve historical passes and execution dates.

## Dedicated security regression coverage

For delivered features, verify tenant and company isolation, object-level access (IDOR/BOLA), both admin panels and role permissions, authentication and MFA, session expiry and revocation, CSRF, SQL injection and XSS defenses, mass assignment, private downloads, upload validation and malware scanning, subscription and feature quotas, API authorization and rate limits, sensitive output and encrypted settings, audit integrity, and queue/scheduler boundaries. Record direct tests, partial coverage and feature-dependent checks with their assigned module. Independently assess race conditions, duplicate operations, transaction protection, failure handling, and data integrity. Scanner and test results are evidence for their measured scope.

## Evidence

Save evidence in `artifacts/test-reports/day-XX/security/`. Use `security-summary.md`, `verification.json`, `phpunit-report.xml`, `larastan-report.json`, `semgrep-report.json`, `gitleaks-report.json`, `composer-audit.json`, `npm-audit.json`, `zap-report.html`, `playwright-report/`, `sentry-summary.md`, `ai-security-audit.md`, and an Enlightn report in the supported format when run. Record the actual produced formats and paths in the manifest. Use an explicit blocked or not-run entry for missing evidence. Redact credentials, cookies, tokens, private request/response data and personal information before publication.

## Windows Day 2 command references

Run from the repository root. Use a fresh output directory for a repeat run. The existing PHPUnit runner uses the designated MySQL test schema. It omits the historical infrastructure suite that rolls back migrations. Set `COMPANY_SCAN_EXECUTABLE` and `COMPANY_SCAN_DEFINITIONS` to the verified local ClamAV executable and signature directory before running the document integration case.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\verify-part-a.ps1 -Part D2-GATE -ReportDirectory artifacts/test-reports/day-02/security/backend
& .\.tools\php\php.exe .\tools\check-laravel-security.php
```

The backend runner includes Composer and npm audits. Use `php vendor/bin/phpstan analyse --no-progress --error-format=json` in `laravel/` to collect Larastan JSON. The native Windows Semgrep CLI used `scan --metrics off --disable-version-check --strict --config p/php --config p/javascript --config p/security-audit` over `laravel/app`, `bootstrap/app.php`, `config`, `routes`, migrations and application JS and views. Store its JSON with `--json-output`. Gitleaks used `git . --redact=100 --report-format json` over the current Git history. A scanner exit and its triage are recorded separately.

```powershell
$env:ATELIER_PHP = (Resolve-Path .\.tools\php\php.exe).Path
$env:PLAYWRIGHT_BROWSERS_PATH = (Resolve-Path .\.tools\browsers).Path
$env:ATELIER_FAST_SERVER = '1'
$env:ATELIER_REPORT_DIR = 'artifacts/test-reports/day-02/security/playwright-report'
Set-Location .\laravel
& 'C:\Program Files\nodejs\npm.cmd' run test:browser
```

For native ZAP setup use the official cross-platform release and Marketplace MCP and Passive Scanner add-ons compatible with that release. Use the [documented silent option](https://www.zaproxy.org/docs/desktop/cmdline/) to suppress unsolicited requests and run in Safe mode. Send authorized local browser traffic through the proxy, allow the passive queue to drain and use the official MCP status and reporting tools. Retain the add-on versions and any report sanitization details.

## Sentry fixture runtime

The Laravel Sentry SDK is installed as a development dependency. Sentry error
reporting requires both the isolated `testing` environment and the explicit
`ATELIER_SENTRY_DEV_DSN` setting for an authorized development project. Pass the
DSN to the verification process through its environment. Keep it out of Git,
terminal output, browser code and saved reports. The exception reporter emits
only the sanitized fixture label, the exception type and basic event metadata.
Request contents, identities, paths and stack traces are removed before transport.
Logs, breadcrumbs, traces, metrics and profiling are disabled for this integration.

Run `foundation:sentry-smoke --env=testing --no-interaction` in Laravel with
`APP_ENV=testing` and the process-local DSN to generate one synthetic exception.
Use the official Sentry CLI's `sentry mcp <organization>/<project> --skills inspect`
with read-only OAuth. Retrieve the reported event ID through `get_issue_details`.
Record the observed project and event ID. A local capture or CLI event ID alone
does not establish cloud ingestion. [Sentry CLI MCP configuration](https://mcp.sentry.dev/)
