# Permanent development rules

Effective 28 November 2026. The user's current instructions take precedence.
README section 13 remains authoritative for module IDs/order/dependencies and
day acceptance; TASKS adds smaller parts without weakening those requirements.
docs/module-status.json is authoritative for verified module completion.
Read AGENTS and its ordered documents before making changes.

## Preserve and resume

1. Inspect Git status/latest commits and checkpoint files before editing. Preserve
   unrelated user changes, application/data, credentials, checklist state, history
   and existing test evidence. No reinstall, fresh migration, database reset,
   checklist regeneration, default seed overwrite or force-push as a resume step.
2. Keep one Laravel app in `laravel/`, one outer Git repository and one deployment.
   Approved V61 customer and V4 platform HTML are immutable without explicit
   permission. Read their complete source and final overrides before UI work;
   implementation uses extracted components, never prototype storage/security.
3. Day 1 F01–F05 are historically verified. Do not reopen/retest all Day 1 solely
   because the execution contract changes. Record confirmed issues as narrow
   correction tasks mapped to existing modules. Documentation-only changes do
   not invalidate runtime acceptance.
4. One development run executes exactly one selected part. The next user Continue
   selects the earliest eligible incomplete part from saved TASKS and evidence.
   Once the day gate is verified, explicit authorization for the next day selects
   its first part. Day 3 requires the user's explicit instruction.
   Never chain multiple implementation parts/days in one run.
5. Resume an in-progress/failed part from its recorded substeps; do not repeat
   verified work unless code/environment changes or a confirmed issue require it.
   A blocked part gets prerequisite rechecking and an honest blocker, not fake
   implementation. Do not skip mandatory predecessors or day gates.
6. Read evidence as well as checkboxes. Parts have independent status/steps in
   TASKS; a module split across parts passes only after all its implementation
   and original checks have actual passing evidence. Preserve partial progress.

## Context7, Sentry and assessment tools

- Before implementing each part, discover Context7 MCP and retrieve official
  documentation scoped to installed/pinned Laravel/PHP/JavaScript/packages and
  external API versions. Record library/version/doc topic, retrieval date and
  compatibility decision. Prefer supported framework APIs; avoid deprecated calls.
  Inspect locks/installed versions first. Do not invent a Graph/SDK version.
- Context7 unavailable is a real prerequisite blocker for dependent implementation.
  Report it and save the checkpoint; browser/web documentation is not a claimed
  Context7 run. This documentation-only contract setup may proceed from inspected
  local sources and is explicitly recorded as not implementing a business part.
- Use Sentry MCP for applicable instrumented development/runtime diagnostics:
  actual exceptions, frontend errors, failed requests, slow queries and performance
  regressions. Record sanitized issue/trace references and actual resolution tests.
  No instrumentation or unavailable MCP means not run/blocked, never zero errors.
- Never send passwords, cookies, auth headers, access tokens, OTP/recovery codes,
  raw form bodies, customer records or private files to monitoring. Scrub before
  ingestion/export; restrict environment/access/retention and use synthetic fixtures.
- Run the complete [Docker-free verification workflow](docs/security-verification.md)
  after all parts of a day are finished. During each part, run the necessary
  module-level checks and record their scope. Preserve earlier assessment history.
- At day close, run PHPUnit and Larastan, then Semgrep, Gitleaks, Composer Audit
  and npm Audit. Run Enlightn when compatible or the documented Laravel fallback.
  Run both-panel Playwright, authorized local passive ZAP through official MCP,
  and review Sentry MCP for the instrumented development environment.
- Independently review the actual code against current OWASP Top 10, API Security
  Top 10, ASVS and Laravel documentation. Review authorization and tenant access,
  identity and sessions, inputs/outputs, transactions and race conditions, files,
  configuration, secrets, queues, audit integrity and subscriptions. Gather
  defensive evidence using isolated local fixtures.
- Consolidate findings with severity, status, source line, root cause, evidence,
  impact, remediation and a suggested regression. Save redacted day evidence,
  including `ai-security-audit.md`. Present findings and wait for explicit owner
  approval before application changes. After approval rerun affected tests and
  update TASKS and MEMORY. Pass the gate after required checks and UI verification
  succeed and all Critical and High findings are resolved. Record blockers for
  unexecuted checks. Keep release-specific checks on their assigned days.

## Laravel and database standards

- Follow existing local Laravel AGENTS/rules and relevant skills when editing
  application paths. Use compatible Artisan generators, descriptive typed PHP,
  enums/DTOs and thin controllers. FormRequest/allowlist → policy → domain action
  transaction → safe response/resource. No business database/network calls in Blade.
- Domain logic must not depend on HTTP/Blade; use explicit provider boundaries
  where swapping is justified. No generic repository layer for every model or
  unnecessary abstraction/framework/library. Do not remove tests to make CI green.
- New schema changes are additive/reviewable with explicit indexes/FKs/delete rules,
  safe bounded backfills and rollback tests on a disposable MySQL database only.
  Keep bigint internal/opaque public IDs and UTC. Use exact decimal arithmetic for
  BOQ quantities/rates/taxes, integer settlement minor units and explicit rounding.
- Index real tenant/status/date/contact/provider queries; inspect EXPLAIN at
  realistic cardinality. Eager-load selected fields and required keys; prevent
  lazy loading/N+1. Query budgets compare 1 versus 50 rows (initial ≤10 excluding
  documented infrastructure overhead); paginate/limit ≤100, chunk large jobs.
- Cache, locks, rate limits, sessions and durable queues remain MySQL-backed.
  Do not install/start Redis, Horizon, Predis or PhpRedis or replace real queue,
  lock/constraint tests with array/sync/SQLite. Framework unused optional config
  does not authorize installing those services.
- Use application/environment/tenant resource namespaces, bounded TTLs and
  explicit after-commit invalidation. Never trust cached permissions/entitlements
  for financial mutations or globally flush shared cache in normal business code.

## Security, tenancy and correctness

- Exact hosts, separate guards/providers/brokers, encrypted host-only cookies,
  verified email and mandatory platform/owner MFA stay intact. No public platform
  registration/default passwords; invitations/reset links are hashed/expiring/
  single-use. Recent confirmation protects privileged actions. Production needs TLS.
- Resolve tenant from active authenticated membership, never submitted tenant_id.
  All tenant models/queries/nested resources/search/counts/files/exports/jobs need
  scopes and policies. Composite tenant FKs supplement application checks. Clear
  context in finally between jobs; explicit privileged queries need separate policy.
- Validate unknown/mass-assigned fields, sorting/filter identifiers, page/payload
  bounds and URLs. Use parameter binding, escaped Blade/textContent, no untrusted
  raw HTML, arbitrary shell commands, eval-based formulas or browser-side authority.
- Session mutations require CSRF; API abilities never replace membership/policies.
  Enforce exact CORS/origins/trusted hosts, CSP/security headers and server rate
  limits. Webhook exemptions are exact and require verified raw-body signatures.
- Idempotency requires scoped unique DB claims/key and canonical payload hashes,
  safe same-payload replay, 409 conflicts and independent business uniqueness.
  Row locks/optimistic versions protect counters, finalization and conversion.
  Commit before provider/PDF work; critical delivery uses transactional outbox.
- Preserve lead-first workflow and sent/final quotation conversion gate. Reject
  direct API bypass/revisions without reapproval. All concurrency/replay tests use
  real isolated MySQL where constraints/locks matter.
- Private uploads require MIME/size/type limits, random names, quarantine/scanning,
  tenant prefixes, authorized preview/download and quota/retention policy. Scanner
  failure never becomes an approved file. No public storage for customer documents.
- Razorpay/Meta credentials are encrypted server-side, least privilege and never
  returned to HTML/JS/browser storage. Separate sandbox/live and provider account
  scope. Do not activate live integrations or send real monitoring/customer data
  without applicable authorization/approval.
- OWASP/ASVS/API security requirements, SAST/DAST/dependency/secret review and
  independent business-logic abuse tests stay binding. No critical/high release
  findings; medium exceptions require named approval/mitigation/due date. Tools
  and green tests are not security certification.

## Frontend and reference fidelity

- Derive exact panel tokens/layouts from DESIGN and full references. Reuse Blade
  components, CSS variables and scoped Vanilla ES modules; panel differences use
  explicit variants, not repeated stylesheet/render overrides. Keep self-hosted
  Outfit and minimum 12px; preserve the verified accessible dark orange correction.
- No prototype localStorage/IndexedDB business database, fake API/authentication,
  seeded product dashboards, simulated payment/sync success or exposed provider
  keys. Only non-sensitive preferences may use browser storage.
- Right-align filters/actions where specified, use chip draft/cancel/Escape/apply
  behavior and dependent option resets. Server filter allowlists remain authority.
  Native accessible dialogs manage focus; tables contain their horizontal overflow.
- Review unused CSS across dynamic/open/invalid/loading/disabled/print states;
  protect generated status classes. Remove confirmed obsolete/duplicate code, not
  classes merely absent from one scan. No wholesale prototype CSS/JS copying.
- Run ESLint/Stylelint/build/budgets/duplication when affected. App-owned initial
  gzip budgets stay JS ≤102400 bytes and CSS ≤61440 bytes; load provider bundles
  only where needed. Record asset/hash/measurement scope and reviewed UI deltas.

## Verification, evidence and checkpoint protocol

For an implementation part: use applicable Unit/Feature/API/MySQL/Console/
Architecture/Security tests and regression, PHP static analysis/formatting, and
affected frontend lint/build/contract checks. Execute meaningful assertions; do
not add tests merely mirroring implementation. No empty/skipped suite is a pass.
Do not run broad database-reset tests or a full browser/security day assessment
for documentation-only edits. Validate links, roadmap/state preservation and
document consistency instead.

Typical application commands run from `laravel/` with project PHP:

```powershell
& ..\.tools\php\php.exe vendor/bin/pest <affected-test-paths> --log-junit ../artifacts/test-reports/day-XX/part-ID.xml
& ..\.tools\php\php.exe vendor/bin/phpstan analyse --no-progress
& ..\.tools\php\php.exe vendor/bin/pint --dirty --format agent
& "C:\Program Files\nodejs\npm.cmd" run lint
& "C:\Program Files\nodejs\npm.cmd" run contract
& "C:\Program Files\nodejs\npm.cmd" run build
& "C:\Program Files\nodejs\npm.cmd" run budgets
```

Replace placeholders and inspect implemented scripts before execution. Current duplicates/browser/report helpers accept ATELIER_REPORT_DIR under
artifacts/test-reports; default is day-02/part-a. Set a fresh day/part path for
each later run and protect historical reports. The historical full
`tools/verify-day-one.ps1`, summarizer and sync script are Day 1-specific; do not
use them for routine parts or to stamp later work. In particular, sync-progress
hardcodes Day 1 passes; it is not a general completion engine. Future CI should
keep full Playwright and security verification at day-close/release gates.
CI-01 is implemented in D2-A: full browser checks require explicit day_close
dispatch. Configured jobs do not constitute executed remote evidence.

After each part:

1. Record exact part/substeps, changed files, successful/failed/skipped/not-run
   commands, counts, versions, environment and sanitized evidence in a new
   day/part report. Record tool/provider blockers without fabricated results.
2. Review and commit tested source in a small meaningful commit. Record source SHA
   in evidence; then commit evidence/progress. Do not amend/delete historical
   evidence or treat a manual checkbox as CI attestation.
3. Update TASKS and concise MEMORY, docs/progress and relevant daily checkpoint;
   update only module criteria actually verified and import/sync the existing
   HTML without rebuilding its catalog, storage key or resetting other state.
4. If subsequent source changes affect a passed criterion, mark only that check
   awaiting revalidation and link its preserved earlier evidence. Keep unrelated
   checks, implementation work and history. UI layout changes do not invalidate
   unrelated authentication/FK tests. Broad invalidation requires a demonstrated
   broad dependency impact.
5. Save next eligible part and blockers. Stop after the selected part. A day gate
   is its own later run after all implementation parts, with full assessments;
   only verified mandatory day acceptance permits a subsequent Continue to advance.

Never commit runtime secrets/private reports. Never claim a tool ran when it is
unavailable, a mocked provider is certified, remote CI passed without a run, or a
capacity/production approval exists without evidence. No live deployment occurs
merely because the seven development milestones are complete.
