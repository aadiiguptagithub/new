# Atelier BOQ SaaS — Laravel Implementation Blueprint

**Revision:** Day-wise execution v2 — Super Admin first; database-first infrastructure, Redis-ready, no Redis or Horizon in week one.  
**Status:** Engineering specification / Codex implementation contract, not an implemented or audited application.  
**Target:** 7-day MVP / staging release, followed by production approval gates.  
**Reference UI:** `atelier-boq-manager-orange-v61.html` (customer workspace) and `atelier-boq-super-admin-orange-v4.html` (platform administration).
**Date:** 27 November 2026.

## 0. Start here — Codex workspace and daily execution

Create the following folder and open the **outer `atelier-boq/` folder** in Codex. The four supplied files must remain available before installing Laravel. Do not initialize Laravel into a non-empty reference folder or overwrite the supplied README.

```text
atelier-boq/
├── README.md
├── README-checklist.html
├── reference-ui/
│   ├── atelier-boq-super-admin-orange-v4.html
│   └── atelier-boq-manager-orange-v61.html
├── AGENTS.md                # Codex creates
├── laravel/                 # Codex creates; one Laravel application
├── docs/                    # Codex creates; architecture, progress and daily evidence
├── artifacts/test-reports/  # Codex creates; sanitized reports
└── .github/workflows/       # CI at outer Git root
```

**First prompt to Codex:**

> Read README.md, README-checklist.html and both reference-ui HTML files completely. Start **Day 1 only**, using section 13 as the authoritative execution sequence. Verify the environment and install missing compatible tools from official sources with required approvals. Create one Laravel application in laravel/ and one Git repository at the outer root. Implement and test the Day 1 modules, not merely a plan. Preserve both prototypes. Do not install Redis, Horizon, Predis or PhpRedis. Create AGENTS.md, docs/progress.md, docs/module-status.json and daily evidence reports. Stop at the Day 1 checkpoint and report actual pass/fail/blocked results. Do not proceed to Day 2 until the foundation gate is satisfied.

From the outer root, after verifying PHP, Composer, Node, MySQL and Git and confirming `laravel/` is absent or empty, initialize with `composer create-project laravel/laravel laravel "^13.0"`. Do not reinstall an existing project. Run `git init` at the outer root only if no repository exists; avoid nested Git repositories. Maintain the root README and checklist as the specification. Create root `.gitignore` covering Laravel secrets, generated dependencies and private reports; never commit credentials or customer data.

**Path convention:** commands containing `artisan`, `vendor/bin`, `npm`, or `tests/load` run from `atelier-boq/laravel/` unless stated otherwise. Relative `artifacts/` paths in command examples are local working report directories under `laravel/`; collect redacted reports in the outer `artifacts/test-reports/day-XX/` and record outer-root-relative paths in evidence. Root-level `docs/` is canonical; when a tool needs an OpenAPI or configuration file, pass its explicit relative path (e.g. `../docs/openapi.yaml`). CI uses the Laravel working directory for application commands and the outer root for repository checks.

## 1. Architecture decision (read first)

Build **one Laravel application, one Git repository, one deployment, two independently protected panels**. Do not build two Laravel installations, duplicate controllers, or introduce microservices in week one. Use a modular monolith with explicit domain boundaries. The same database-backed support service must serve both panels. The HTML files are visual/functional references only; never port their localStorage database, inline scripts, demo credentials, prototype render overrides or CSS wholesale.

| Concern | Decision |
|---|---|
| Super Admin | `admin.example.com` — platform owner, support, finance and operations |
| Customer Admin | `app.example.com` — company owner and company staff; selected tenant context |
| Public forms | `forms.example.com` — hosted widget iframe and public submissions only |
| Backend | Laravel 13.x, PHP 8.4 (pin compatible patched versions; Laravel 13 requires PHP 8.3+) |
| Frontend | Blade components, Vite, shared CSS design tokens, small ES modules; no jQuery or SPA framework required |
| Database | MySQL 8.4 LTS, InnoDB, utf8mb4, UTC timestamps, shared schema with tenant isolation |
| Infrastructure | MySQL-backed cache, locks, rate limits, sessions and queues; native Laravel queue workers; Nginx + PHP-FPM; private S3-compatible object storage. Redis/Horizon deferred. |
| Auth | Laravel Fortify + session authentication; Sanctum only for scoped API tokens or a genuine first-party SPA |
| Payments | Razorpay hosted Checkout + Orders API for manual renewals; Razorpay Subscriptions for approved recurring mandates |
| Testing | Pest/PHPUnit, Pest browser/Playwright, PHPStan/Larastan, Pint, k6, OWASP ZAP |
| API | Versioned REST `/api/v1`, OpenAPI 3.1 contract, server-authorized resources |

**Build order:** Day 1 shared foundation → Day 2 SaaS Super Admin → Day 3 SaaS billing + Customer CRM → Day 4 BOQ/quotation → Day 5 clients/projects/Meta/support → Day 6 security/API audit → Day 7 load testing and staging release. Section 13 is the authoritative execution order. Test each module as it is developed, not only on day 7.

Separate subdomains are a security boundary in addition to policies, not a replacement for them. Use exact host routing, host-only session cookies with distinct names and guard/session separation; no parent-domain cookie. Do not share login sessions between admin and app. If per-host config is used, apply it before session middleware and avoid mutable global configuration leaking between requests/workers. Local dev: `admin.atelier.test`, `app.atelier.test`, `forms.atelier.test` mapped to the same Laravel deployment. Production domains are placeholders until chosen.

### 1.1 Infrastructure contract — database now, Redis-ready later

**Week-one hard requirement: no Redis service, PhpRedis extension, Predis package, Horizon package, Redis Docker container or Redis CI dependency.** Do not install or start them, and do not require Redis credentials, connections or availability for application boot, tests, queue workers or deployment. Retain Laravel's stock optional connection definitions; do not add custom Redis-specific infrastructure now.

Set these active defaults in `.env.example`, local, CI integration and staging environments:

```dotenv
CACHE_STORE=database
SESSION_DRIVER=database
QUEUE_CONNECTION=database
```

- Use the framework migrations for `cache`, `cache_locks`, `sessions`, `jobs`, `job_batches` and `failed_jobs`. Verify they exist once; generate only missing migrations. Use database-backed sessions for revocation and distinct host-only panel cookies as defined above. Keep rate limiting and scheduler locks on the shared default database cache store.
- Use native abstractions: `Cache::remember()`, `Cache::forget()`, `Cache::lock()`, `RateLimiter`, `ShouldQueue`, `dispatch()`, `Bus`, queue middleware (`WithoutOverlapping`) and the `ShouldBeUnique` job interface where appropriate, and Laravel session APIs. Configure via `config/cache.php`, `config/queue.php`, `config/session.php` and `config/database.php`. No `Redis::` facade, direct Redis commands, Lua, Redis-only queue middleware, Redis-only cache tags, hardcoded `Cache::store('redis')` / `onConnection('redis')`, or third-party packages that require Redis. Prefer framework APIs over a custom adapter layer.
- Cache keys and lock names must include application/environment namespace plus tenant or platform scope, operation and resource ID where appropriate. Use bounded TTLs and explicit invalidation after commit. Never globally flush a shared cache in normal business code. Keep DB unique constraints, idempotency records, row locks, webhook inbox and transactional outbox authoritative even if cache is cleared or a queue retries.
- Use durable database queues, named queues, bounded attempts/backoff, monitored failed jobs and scheduler-managed outbox retries. Do not switch to `sync` to avoid running workers. Keep jobs small and pass IDs, not sensitive payloads or large serialized model graphs. Restore tenant context explicitly and clear it between jobs.
- Inspect framework table indexes and execution plans on real MySQL; monitor cache hit/miss benefit versus DB overhead, lock wait times, session churn, pending jobs/oldest job age and failed jobs. Schedule bounded cleanup of expired cache entries/locks and old sessions; respect live lock ownership. Schedule pruning of old batches and failed jobs under retention rules; do not delete pending or reserved jobs. Reserve worker/DB capacity for billing and lead ingestion; isolate long PDF/export work. Do not add redundant indexes blindly.
- Tests: integration and concurrency suites run without a Redis service and use database stores, not `array`/`sync` substitutes for lock/queue correctness. Unit tests can use fakes. Verify tenant isolation in cache keys, cache invalidation, atomic locks, rate limits, queue retries, process restarts and session revocation. Add a CI check that production application code contains no Redis-only dependencies or explicit Redis calls (stock framework configuration and this future migration documentation are allowed).

**Future migration (document only; do not implement this week):** When measured database cache/queue contention or latency warrants it, provision a private authenticated Redis instance, install a supported client, configure separate cache/queue/session namespaces and resource/eviction policies. First migrate cache and rate limiting, then queues, then optionally sessions. Example future configuration (not current defaults):

```dotenv
CACHE_STORE=redis
QUEUE_CONNECTION=redis
# Keep SESSION_DRIVER=database initially; switch only after an explicit session migration decision.
```

Switch cache/lock stores during a controlled cutover with producers/workers and scheduled lock holders coordinated; do not let two stores grant the same critical lock or reset rate limits unnoticed. Pause job producers/outbox dispatch briefly, drain existing database queues including delayed/retrying jobs or reconcile and safely transfer them, then switch workers and producers together. Never assume queued jobs automatically migrate. Rebuild config cache and restart workers; verify queue lag, retries, payment/lead deduplication, cache invalidation and tenant isolation. For sessions, retain the database driver or explicitly migrate/invalidate sessions and communicate re-login. Horizon is optional only after Redis queues are in use. Rollback must coordinate the same drain/lock/session steps. Re-run the full integration, concurrency, security and load suites before rollout. Business/domain code should not require rewriting; infrastructure configuration and operational procedures will change.

## 2. Non-negotiable scope

### Customer Admin (tenant workspace)

- Dashboard: lead, client, project, approved quotation metrics; Today's Work, follow-up tasks, reminders.
- Leads: manual entry, embedded form, Meta Lead Ads, searchable table and filters, pagination, source, interested flag, priority badge, call/WhatsApp links, unlimited Q&A/remarks in a paginated drawer, status master, history. No Kanban/board view.
- Lead workflow: New → Interested/Contacted → BOQ Requested → Quoted → Finalized → Won; Lost is a separate terminal state. Custom stages may be configured but cannot grant conversion privileges. Interested flag gives callback priority independently of status.
- Lead-linked BOQ draft before client/project exists: room groups, categories/subcategories, catalogue, item wizard, measurement methods, material/labour, markup, quantities, waste, billable quantities, discounts/taxes and cost insights.
- Reusable BOQ templates/groups, versioned costing, project settings, quotation numbering and PDF branding, send via supported email / secure share link or WhatsApp link, revisions, rejection and final approval. Do not falsely report delivery based on opening a WhatsApp link.
- Convert to client **only after a sent quotation has been explicitly marked final/accepted**. Transaction creates or links client and creates confirmed project; retains all original drafts, BOQ versions, quotations and history. Client documents and files; authorized upload, view, download and delete/archive.
- Forms: multiple forms, configurable questions, interested checkbox, design studio, published versions, embed script/iframe, responsive preview, domain allowlist, spam prevention, attribution, form-level Pixel settings. Never expose tenant credentials.
- Workspace settings: project identity/types/pricing/tax/company branding, export; AI setup and guided tour if enabled, with safe read-only or explicitly confirmed actions. Support tickets and announcements. Customer-side SMTP/CAPTCHA configuration should not silently bypass centrally enforced security; retain platform control, expose only approved tenant options.
- **Do not restore removed features:** standalone budget estimate module, project invoices, project payments, installments, payment schedule, payment/delivery terms, quotation terms or scope exclusions/assumptions fields. BOQ estimation and quotation totals are retained. No customer project accounting tables/routes/UI/CSS. Project context remains.
- SaaS plan/entitlement display and a restricted subscription checkout link are separate from project accounting; customer sees own subscription state only. No project invoice/payment sidebar.

### Super Admin (platform workspace)

- Dashboard, renewals & work, company management, company detail and documents, account activation/suspension, membership administration, subscriptions, plan pricing/versioning, entitlements and limits.
- SaaS invoices, payments, refunds/reconciliation, revenue reports; these are platform subscription records, not interior project billing.
- Support inbox: all authorized companies, create ticket, reply, priority/status, assign support agent, filters/pagination, unread counters, audit trail.
- Announcements, team & roles, audit logs, platform settings, SMTP queue and email templates, CAPTCHA/security, payment gateway, backup/restore, branding/legal.
- No unrestricted tenant record browsing by default. Any exceptional access must be authorized, time-limited, scoped, explicitly logged and preferably approved. Support agents see assigned/authorized support tickets, not platform finance or private project records.

### Shared ticket workflow

Company raises ticket → shared database ticket with immutable public number → platform inbox → agent replies / changes status → company reads/replies → agent closes → company can reopen. Store messages individually and use per-participant read cursors. Customer must not see internal notes or other companies. Queue notifications after commit; use polling initially (e.g. 20–30 seconds while visible), optional Reverb later. Both panels use one `Support` module. No duplicate preview panel, localStorage sync or hardcoded company name.

## 3. Repository and code architecture

The following application paths are relative to `laravel/`; `docs/`, `reference-ui/`, `.github/`, and the canonical `README.md` are at the outer repository root (section 0).

```text
app/
  Domain/
    Identity/ Tenancy/ Entitlements/ Billing/ Leads/ Forms/
    Boq/ Quotations/ Clients/ Projects/ Support/ Marketing/
    Documents/ Notifications/ Audit/ Platform/
    # each module: Actions/, Models/, Policies/, DTOs/, Events/, Jobs/ as needed
  Http/
    Controllers/{Platform,Workspace,PublicForms,Api,Webhooks}/
    Requests/ Middleware/ Resources/
  Providers/
  Console/Commands/
bootstrap/app.php
config/{auth,session,tenancy,services,queue,cache,database}.php
routes/{web,platform,workspace,public,api,console}.php
resources/
  views/{layouts,components,platform,workspace,public}/
  css/{app,tokens,base,components,utilities,platform,workspace,print}.css
  js/{app,components,modules,widget}/
database/{migrations,factories,seeders}/
tests/{Unit,Feature,Api,Database,Browser,Console,Architecture,Snapshot,Integration,Security}/
tests/load/{smoke.js,baseline.js,burst.js,soak.js}/
docs/{architecture,openapi.yaml,threat-model,security,runbooks,release}/
reference-ui/  # two immutable supplied HTML prototypes
.github/workflows/ci.yml
README.md
```

- Thin controllers: FormRequest validation + policy + domain action + response/resource. Domain actions own transactions and state transitions. No database/network calls from Blade or templates. Do not generate generic repository wrappers around every Eloquent model. Use interfaces where external providers must be swappable (payment, mail, Meta, storage).
- One source of truth for calculation rules, status transitions, plan limits, permissions and notification templates. Use typed enums, DTOs and explicit field allowlists. Prefer simple composition, avoid overengineering.
- Use route names and view components, not HTML string replacement or repeated global render functions. No raw user input in `{!! !!}`, `innerHTML` or string-built SQL. Use `textContent`, escaped Blade, validated URLs and bound query parameters.
- Server is authoritative; JS improves UI but does not authorize or calculate final amounts. Never store tokens, PII, tickets or business records in localStorage. Only non-sensitive preferences may be stored there.
- Preserve approved orange-white UI, Outfit font, minimum 12px text and existing spacing/layout where feasible. Extract shared components (sidebar, topbar, cards, tables, forms, badges, drawers, pagination, toasts, modal, empty/loading states). CSS variables for colors/spacing/radius; shared component CSS once, panel-specific styling only for actual differences. Use one delegated event handler or scoped module initialization; no duplicate listeners, dead CSS, copy-paste JS, inline styles except validated CSS custom properties, inline event handlers, or unnecessary libraries. Use self-hosted WOFF2, accessible focus, keyboard drawers, mobile layout, print styles. Run Stylelint and ESLint; review duplicate selectors and unused CSS with browser coverage (including dynamic states). Build/minify with Vite and content hashes. Target initial app-owned JS ≤100 KB gzip and CSS ≤60 KB gzip, measured; third-party payment/Meta bundles load only where needed.

## 4. Tenancy, authentication and authorization

- Separate `platform_users` and `users` providers/guards (`platform` and `web`), separate login routes, password brokers and MFA recovery. Fortify supports auth actions; configure separate guard-aware flows/providers explicitly rather than assuming a single Fortify configuration isolates both panels. No public registration for platform users; invite only. Tenant users register/invite with verified email; membership links user and company. Platform roles: Owner, Support, Finance, Operations (least privilege). Tenant roles: Owner, Manager, Estimator, Sales, Viewer; permission matrix tested per action. No role assignment from client input.
- Mandatory TOTP MFA for platform accounts and tenant owners; recovery codes protected and one-time; require password/MFA confirmation for gateway credentials, refunds, role changes, backup restore, email change and sensitive export. Optional MFA for staff; enforce per-tenant policy. Consider WebAuthn/passkeys later. Passwords hashed with Argon2id (benchmark safe cost) or Laravel bcrypt if required. Minimum 12 chars, allow long passphrases, compromised-password check, no arbitrary periodic rotations. Single-use expiring reset/verification tokens, generic auth responses, revoke sessions on reset/suspension/role escalation, regenerate session on authentication and privilege changes; logout invalidates session and regenerates CSRF token. Secure, HttpOnly, SameSite=Lax cookies; HTTPS everywhere; no JWT in localStorage.
- Starting policy: login 5 attempts/minute per normalized identity + IP plus IP-wide cap; progressively throttle with cooldown (avoid account lockout DoS). MFA/reset/invites individually limited; CAPTCHA risk-based, not a substitute for rate limits. Platform idle 15–30 min, absolute 8 hours; tenant idle 60 min, absolute 24 hours (explicit re-auth for high risk). Enforce absolute expiry server-side. Audit MFA reset, failed auth, membership changes. Don't log passwords/OTP/tokens.
- Middleware order: host validation → session → auth → verified/MFA → tenant membership and active state → entitlement (where relevant) → policy. Resolve tenant from verified membership, not arbitrary `tenant_id` in payload, header or query. Tenant switching rechecks membership and resets selected project context. All tenant routes and APIs use scoped queries and object-level policies including search, counts, exports, PDFs, nested resources and file downloads. Missing tenant context must fail closed. Return 404 for foreign object lookups where appropriate; 403 for known forbidden actions.
- Every tenant-owned row has non-null `tenant_id`; use explicit tenant-aware model scope and tenant-scoped bindings, composite foreign keys across tenant-owned relations. Admin cross-tenant access must be a separate explicit authorized query. Do not broadly call `withoutGlobalScopes()`. Set tenant context in jobs, commands, events and caches, and clear it in finally blocks. Prefix private storage/cache keys by tenant. Test tenant A vs tenant B on every sensitive endpoint, including nested IDs, file access, jobs and search. Shared DB isolation depends on these controls; MySQL has no PostgreSQL-style row-level security policy.
- Subscription limits must be enforced server-side with transactional counters or row locking, including concurrent seat/project/storage creation; UI flags alone are insufficient. Define trial, active, grace/past_due, suspended, cancelled/expired behavior. Suspended company cannot mutate business data; designated owner retains tightly scoped billing/support and permitted export access per product policy.

## 5. Database model and indexing

Use bigint unsigned internal primary keys and unique opaque ULID public identifiers where exposed. Public IDs are not authorization. Use foreign keys, NOT NULL, unique constraints and explicit delete rules; archive financial/audit/quotation records rather than destructive cascades. Monetary settlement amounts are integer paise; BOQ rates/quantities use `DECIMAL` with explicit precision (e.g. quantity DECIMAL(18,4), rate DECIMAL(18,4)), never PHP/JS float for authoritative money. Use decimal arithmetic and explicit rounding/tax rules. Save immutable quotation snapshots and price versions. Database stores UTC; display localized timezone.

| Tables / domain | Initial keys and query-driven indexes (besides PK/FK requirements) |
|---|---|
| `tenants` | UNIQUE(slug), INDEX(status, created_at, id) |
| `users`, `platform_users` | UNIQUE(normalized_email) per provider |
| `memberships` | UNIQUE(tenant_id,user_id), INDEX(user_id,tenant_id), INDEX(tenant_id,role,status) |
| `plans`, `plan_versions`, `subscriptions` | UNIQUE(plan_code), UNIQUE(plan_id,version); subscriptions INDEX(tenant_id,status,ends_at), INDEX(status,ends_at,id), unique provider subscription ID scoped by provider account/mode |
| `billing_orders`, `saas_invoices`, `saas_payments`, `refunds` | unique internal invoice number and provider object IDs in provider account/mode; INDEX(tenant_id,status,created_at,id), INDEX(invoice_id,status), INDEX(status,due_at,id) where applicable |
| `leads` | INDEX(tenant_id,status_id,created_at,id), INDEX(tenant_id,interested,created_at,id), INDEX(tenant_id,source,created_at,id), INDEX(tenant_id,normalized_phone), INDEX(tenant_id,normalized_email) |
| `lead_statuses`, `lead_remarks`, `lead_qa`, `followups`, `lead_attributions` | UNIQUE(tenant_id,status_slug), INDEX(tenant_id,lead_id,created_at,id), followups INDEX(tenant_id,status,due_at,id) |
| `lead_external_ids` | UNIQUE(tenant_id,source,external_id); Meta source mapping should include account/page/form as appropriate |
| `clients`, `projects`, `lead_conversions` | INDEX(tenant_id,created_at,id), INDEX(tenant_id,client_id,created_at,id); UNIQUE(tenant_id,lead_id) in conversions; one conversion per lead |
| `boqs`, `boq_rooms`, `boq_groups`, `boq_items`, `boq_versions`, `boq_version_items` | INDEX(tenant_id,boq_id,sort_order,id), INDEX(tenant_id,room_id,sort_order,id), UNIQUE(tenant_id,boq_id,version), INDEX(tenant_id,boq_version_id,id); lead XOR confirmed project owner before/after conversion |
| `categories`, `subcategories`, `rate_catalogue`, `boq_templates` | UNIQUE(tenant_id,parent_id,slug) for child taxonomy; INDEX(tenant_id,category_id,subcategory_id,id); INDEX(tenant_id,updated_at,id) |
| `quotations`, `quotation_versions` | UNIQUE(tenant_id,quote_number), UNIQUE(tenant_id,quotation_id,version), INDEX(tenant_id,boq_id,status,id), INDEX(tenant_id,status,updated_at,id) |
| `forms`, `form_versions`, `form_fields`, `form_domains`, `form_submissions` | UNIQUE(public_form_id), UNIQUE(tenant_id,form_id,version), UNIQUE(tenant_id,form_id,normalized_origin), UNIQUE(tenant_id,form_id,submission_uuid), INDEX(tenant_id,form_id,created_at,id) |
| `meta_connections`, `meta_form_mappings`, `conversion_events` | unique active page/form owner mapping, UNIQUE(tenant_id,dataset_id,event_name,event_id), INDEX(status,next_attempt_at,id) |
| `tickets`, `ticket_messages`, `ticket_reads` | UNIQUE(public_ticket_no), INDEX(tenant_id,status,updated_at,id), INDEX(status,updated_at,id) for platform, INDEX(tenant_id,ticket_id,created_at,id), UNIQUE(ticket_id,participant_type,participant_id) |
| `documents`, `audit_logs`, `notifications` | INDEX(tenant_id,owner_type,owner_id,created_at,id), INDEX(tenant_id,created_at,id), INDEX(actor_type,actor_id,created_at,id), recipient/status/date indexes |
| `idempotency_keys`, `webhook_inbox`, `outbox_events` | UNIQUE(scope,operation,key_hash), INDEX(expires_at); UNIQUE(provider,account_scope,external_event_id), INDEX(status,next_attempt_at,id) |

Index definitions are proposed, not blindly additive. Each tenant-owned parent used by a composite FK must have UNIQUE(tenant_id,id); each child uses FK(tenant_id,parent_id) referencing it. For nullable polymorphic ownership use explicit separate references or an ownership table with enforced tenant constraints, not unchecked morph IDs. Ensure invoice/refund relationships and provider account scope similarly. For one current final quotation per lead, keep a locked lead/final pointer or dedicated one-row approval table, not a naive nullable unique flag. Make state updates transactional with constraints. Normalize phone/email for matching; do not globally unique lead contact data because repeat enquiries can be legitimate. Use exact phone/email search or prefix/full-text where appropriate; `%term%` cannot use normal B-tree efficiently. Evaluate FULLTEXT only if required and always tenant-filter results.

### Performance rules — no N+1

- Eager load `with()`, `withCount()`, `withSum()` and scoped selected columns with needed primary/foreign keys. `Model::preventLazyLoading()` in dev/test; log or fail safely in production policy. No relationship lookups in resource loops, accessors or Blade. Add query-budget tests comparing 1 vs 50 rows; lead/ticket lists should stay constant in query count, starting target ≤10 SQL queries per list request excluding explicitly documented infrastructure checks.
- Use cursor pagination with stable indexed sort (created_at,id) for large feeds; standard pagination only when total count is needed. Limit page size to 100. Select columns, use `chunkById` for exports/jobs, no `Model::all()` on unbounded tables. Queue PDFs, email, imports and exports; protect exports against CSV formula injection.
- Inspect `EXPLAIN ANALYZE` on representative SELECTs in staging with realistic cardinality; record plans and rows examined. Slow query log, query fingerprints and latency histograms; avoid speculative indexes, remove redundant ones after measurement. Keep transactions short, avoid network calls under locks, consistent lock order, retry bounded deadlocks. No long locks around PDF generation or webhooks.
- Cache tenant-specific settings/catalogue/entitlements, TTL + explicit invalidation after committed writes. Never cache authorized data globally or trust stale entitlement for financial mutations. Protect cache stampede with atomic locks where useful. Use the configured database cache store initially; a future Redis store is an accelerator, never the source of truth.
- Seed test data: 1,000 companies × 10 forms, at least 100,000 leads, 50,000 BOQ items, realistic histories, and separate load accounts. Do not use real client PII or generate seeds in production.

## 6. Duplicate requests, race conditions and safe retries

Use idempotency for all non-repeatable mutations: form submissions, lead conversion, quotation finalization, checkout creation, gateway events/refunds, document uploads, ticket creation/replies and notification dispatch. Disable submit button for UX only; never rely on it for correctness.

1. Client generates a UUID once per logical action; retries reuse it in `Idempotency-Key`. Scope by tenant (or public form/account), authenticated actor where applicable, endpoint/action, and key. Validate length/format; store hash of key and canonical request payload. Do not include transient timestamps or unrelated headers in hash.
2. Acquire unique DB claim within transaction; same key + same payload returns previous safe response/resource ID; same key + different payload returns 409. Pending request returns 409/202 with retry guidance. Do not expose previous responses to unauthorized actors; authenticate and authorize every retry. Use 24–72h retention for general keys, permanent provider event/financial uniqueness according to retention policy. Do not store secrets in response snapshots.
3. Enforce business uniqueness independently of the request key. Lead conversion locks lead and final quotation; check approval, unique conversion, client/project references and active entitlements; commit exactly one conversion. Quotation approval/version and sequential numbering use scoped counters/row locking. For concurrent edits use optimistic `lock_version` or `If-Match`; stale writes return 409/412 instead of silently overwriting.
4. Use transactional outbox: mutation and event recorded in the same DB transaction; dispatcher publishes durable jobs; consumers deduplicate by event ID; retries use exponential backoff with jitter, max attempts, dead-letter/failed-job monitoring. For simple noncritical jobs `afterCommit()` suffices; it alone does not guarantee delivery if process crashes after commit. Laravel driver-independent unique job/cache locks are useful supplements, not the final correctness boundary.
5. Outbound providers: only retry when safe and when provider contract supports it. If Razorpay order creation times out after possible success, reconcile against known reference/provider records before issuing another order. Never assume a generic idempotency header is supported by every provider endpoint. Store external IDs, request correlation, state and errors; never make blind payment retries.

Acceptance: send 20 concurrent identical requests and distinct-key attempts for the same business action; exactly one lead/project/payment/event where required, no lost updates, no duplicated emails, stable response or documented conflict. Simulate crash, deadlock, queue retry, out-of-order events, timeout, and key reuse with altered body.

## 7. Razorpay — SaaS subscription billing only

Public plans are listed at `www.atelier.test/plans` in local development. A workspace owner with an existing free subscription can select a paid plan on the website, authenticate to the workspace and return to the hosted checkout. Customer Admin offers the same free-to-paid upgrade directly under Subscription. Public registration and checkout for customers without a workspace are pending.

The Super Admin finance screen records received payments and displays verified Razorpay captures automatically. Bank transfers and UPI require a transaction reference and a screenshot. Cash requires selecting the company and Cash. Manual entries use the assigned paid plan price and require a separate authorized finance reviewer before applying a subscription period. Screenshots are scanned and stored privately. Razorpay test checkout requires a configured test account and webhook; the local provider switch is off until those are available. See [Day 3 verification](docs/day-03.md).

The opt-in test mandate path is controlled by `RAZORPAY_TEST_MANDATES` and defaults to off. A local operator can link an already-authorized Razorpay test subscription using `php artisan billing:link-test-mandate <local-subscription-public-id> <razorpay-test-subscription-id>`. The provider subscription must carry the matching local ID in `notes.atelier_subscription`. The command verifies the plan and price before linking. The signed webhook worker independently verifies the captured payment and its paid invoice before applying a subscription period.

Super Admin Finance opens the SaaS ledger at `/invoices` or `/payments` and refund review at `/refunds`. Settled checkout, recurring captures and approved manual receipts produce one numbered subscription invoice with the company, plan, cycle and paid amount. Finance can record an already completed manual refund by reference and amount, or reconcile a processed Razorpay test refund by ID. Another authorized finance user must approve it. Pending and approved refunds reserve part of the original paid amount. The ledger computes net collections from the paid amount and approved refunds. Hosted refund validation and release tax invoice requirements remain pending. [Razorpay Fetch Refund With ID](https://razorpay.com/docs/api/refunds/fetch-with-id/)

Super Admin Finance Reports at `/reports` covers subscription collections, approved refunds and outstanding amounts. Filters use local reporting dates, time zone and billing cycle. The activity list and CSV also support a status filter. Recent confirmation is required for the audited CSV export. [Day 3 report verification](artifacts/test-reports/day-03/part-e/verification.json)

Implement `PaymentGateway` interface and `RazorpayGateway` adapter. Platform creates/versions plans and entitlements, customer selects allowed plan and billing cycle. Never accept amount, discount, provider plan ID or tenant identity as authoritative from browser. Snapshot server-calculated price, tax, currency and plan version on billing order. Separate test/live accounts, secrets, webhook endpoints or account scope; credentials encrypted/vault-managed, never returned by API. Use official SDK only after checking PHP/Laravel compatibility.

### Payment flows

- Manual renewal: server creates local pending billing intent + provider order; return public key, order ID, amount/currency and minimal checkout fields. Hosted Checkout collects card/UPI data; application never stores PAN, CVV or payment credentials. Client sends checkout IDs/signature to backend. Verify signature using **server-stored** order ID and provider payment ID; fetch provider order/payment to verify account, amount, currency, association and captured/paid state. Authorized is not captured. No access grant from redirect, screenshot or JS success alone.
- Recurring subscription: server creates provider subscription from mapped plan; obtain user mandate via hosted checkout, verify signature according to subscription-specific formula/SDK (not Orders formula), synchronize authorized subscription and charge status. Extend entitlements only on verified billable charge/period and only once. Failed/retried charge → past due/grace → restricted access according to policy; halt/cancel/expiry/refund states explicitly handled. Never create custom card-storage or auto-debit logic. Recurring live mode depends on provider account approval, mandate support and applicable requirements.
- Webhook endpoint: unauthenticated by browser session but authenticated by HMAC-SHA256 of **raw** body with webhook secret; constant-time comparison; validate body size/schema/account/mode. Persist verified event in `webhook_inbox` unique by provider/account/mode + `x-razorpay-event-id`; acknowledge 2xx only after durable storage, queue processing. Invalid signature → 401/400 without mutations; duplicate valid event → 2xx, no repeat effects. Keep prior secret securely for in-flight retries during rotation if required. Process supported documented events (e.g. payment.captured, order.paid, payment.failed, subscription.activated, subscription.charged, subscription.halted, subscription.cancelled, refund.processed); reconcile uncertain/out-of-order events by provider fetch. Never downgrade captured state because an older authorized event arrives.
- Handler locks local billing records; validates reference/amount/currency/tenant, records ledger/payment, finalizes invoice and subscription entitlement in one transaction; outbox emits email and audit events. Multiple event types about one payment must converge via unique provider payment ID. Financial audit history append-only; refunds linked to original payment, partial/full amounts bounded by settled amount minus pending/processed refunds. Maker-checker or owner confirmation for refunds/manual overrides. No direct UI editing of settled amounts.
- Reconciliation Artisan job scheduled daily and frequent pending-order checks: compare provider payments/refunds/subscriptions, detect missing/duplicate/mismatch, report and alert, do not silently rewrite ledger. Separate test and live logs; hide provider secrets. GST/tax invoice numbering, retention, refund and grace rules require business/accountant approval before live release. Hosted checkout reduces exposure but does not automatically establish PCI compliance; confirm applicable obligations.

Test: success, cancel, failure, pending, wrong amount/currency, forged signature, duplicate webhook, different event same payment, callback/webhook race, old/new events, refund repeat/partial/over-refund, renewal failure/grace/expiry, invalid plan, cross-tenant access, network timeout and reconciliation. Test mode only in CI/staging; no live charges in automated tests.

## 8. Meta Pixel, Conversions API and Meta Lead Ads

These are **three distinct integrations**. Pixel is browser event tracking; Conversions API (CAPI) is server event tracking; Meta Lead Ads API/webhook imports lead form data. Pixel does not send actual CRM leads into your database.

### Public widget / website lead intake

- Tenant creates/publishes versioned form and allowlists exact origins; embed a lightweight async loader that mounts a sandboxed/isolated hosted iframe, or first-party hosted form. Use random non-secret public form ID, origin-scoped short-lived submission token where useful, allowed frame ancestors and exact `postMessage` origin/source checks. For iframe CORS use exact origins on necessary cross-origin endpoints, not wildcard credentials. Origin/referrer is a browser signal, not proof against bot clients. Validate public form/version, fields, payload size, CAPTCHA server-side, honeypot, rate limit (IP + form + tenant quota), and suspicious submissions. No auth/session cookies required on public form endpoint. Never let submitted tenant ID, form configuration, role or destination override server lookup. Do not expose form's secret access token.
- Form schema: allowlisted input types and max lengths; strip/escape content; mandatory/optional fields, phone/email normalization, consent and interested checkbox. Capture source, landing URL (remove sensitive query params), UTM source/medium/campaign/content/term, click IDs `fbclid`, `_fbp`, `_fbc` if available and permitted, timestamp, consent version, approved referrer/ad identifiers; do not fabricate missing fbc/fbp. Capture first/last touch separately if implemented. Consent/marketing choices must not be bundled with required service processing. Document privacy notice, retention, deletion and opt-out behavior; no PII in URLs or Pixel event custom data.
- On successful DB commit create lead + attribution + outbox conversion event. Return persisted `lead_id`, stable event UUID, and whether browser tracking is permitted. Fire standard `Lead` Pixel event only after confirmed submission, e.g. `fbq('trackSingle', pixelId, 'Lead', {}, {eventID: eventId})`; if host already loads Pixel, avoid duplicate init/events. Hosted iframe may have cookie restrictions; host-side tracking only via documented validated bridge and consent. On replay reuse same event ID; do not fire Lead for failed validation, button click or preview. Analytics failure must not lose the lead.
- CAPI worker sends same `event_name=Lead` and `event_id` to same configured dataset/pixel; provider deduplicates browser/server events by matching identifiers within its supported window. Include actual `event_time`, `action_source=website`, `event_source_url`, permitted user agent/IP and normalized SHA-256 email/phone where permitted, `_fbp/_fbc` un-hashed if available. Respect field-specific Meta requirements; avoid sending sensitive remarks/Q&A. Separate event identity per lead event type; uniqueness per tenant/dataset/name/id. Retry transient failures within provider event age limits, persist response/trace ID (redacted), mark permanently failed events and allow controlled replay with same ID. Use Test Events, Events Manager diagnostics and deduplication verification before live.
- Configure dataset/pixel ID per published form with tenant default; validate ownership/authorization, access token encrypted server-side, permissions/revocation handled. Load only that tenant's Pixel on its public form, not other customer or platform admin screens. Never send one company's leads to another company's dataset. Do not invent an API version; pin supported Graph API version at implementation and record it in config and upgrade calendar.

### Facebook / Instagram Instant Form leads

- Meta app authorization and tenant Page/form mapping; store encrypted Page tokens, least required permissions, required app review/business verification and lead access assignment. Webhook GET verifies challenge/token; POST verifies `X-Hub-Signature-256` from raw body/app secret before accepting. Persist inbox; resolve tenant from verified Page/form mapping, queue Graph lead retrieval using `leadgen_id` and authorized Page token. Do not trust arbitrary incoming tenant ID. Map field_data to configured lead fields; save source `meta_lead_ads`, leadgen ID, page/form/ad identifiers where present, interested flag if applicable. Unique external lead identity prevents duplicate import. Handle pagination, rate limits, token expiry/revocation, unmapped forms, missing fields, test leads and delayed events; retry/backfill safely within provider constraints.
- Avoid counting imported Instant Form lead as a fresh website Pixel Lead. If CRM downstream conversion tracking is enabled, send only approved event types (e.g. qualified lead / converted client) using current Meta CRM integration schema and permitted lead IDs; do not fabricate website context. Use Leads Access/Testing Tool and Events Manager test evidence. Account approval and credentials are external dependencies; keep live sync disabled until verified.

## 9. API contract and error handling

Use named routes, Laravel FormRequests, Policies, API Resources and OpenAPI. Browser Blade requests use session + CSRF; external API tokens use scoped Sanctum abilities plus membership/policies, TTL and revocation, not admin tokens reused in widgets. TLS only. Never use generic CORS `*` with credentialed endpoints. Set content type and max body sizes, stable pagination, validated filtering/sorting. Return JSON errors without stack traces. Use request ID and correlation ID; no secrets/PII in logs. API versioning/backward compatibility documented.

| Method and representative route | Auth / responsibility |
|---|---|
| GET/POST `/api/v1/leads` | Workspace, list/create scoped leads |
| GET/PATCH `/api/v1/leads/{lead}` | Workspace, permission and version check |
| POST `/api/v1/leads/{lead}/remarks` and `/questions` | Workspace, append history/Q&A |
| POST `/api/v1/leads/{lead}/convert` | Workspace, final approval required, idempotent |
| POST `/api/v1/boqs/{boq}/versions` | Workspace, immutable version and recalculation |
| POST `/api/v1/quotations/{quote}/send`, `/finalize` | Workspace, transition check + idempotency |
| GET/POST `/api/v1/support/tickets` | Workspace scoped; platform uses separate route group |
| POST `/api/v1/support/tickets/{ticket}/messages` | Both separate guard routes share domain action |
| PATCH `/api/v1/platform/support/tickets/{ticket}` | Platform agent, authorized status/assignment |
| POST `/api/v1/billing/checkout` and `/verify` | Workspace owner, own SaaS subscription only |
| GET/POST `/api/v1/platform/companies`, `/plans` | Platform, explicit role policies |
| GET `/api/v1/public/forms/{publicId}` | Public, published safe schema only |
| POST `/api/v1/public/forms/{publicId}/submissions` | Public, abuse controls + idempotency |
| POST `/webhooks/razorpay` | Verified provider signature; durable inbox |
| GET/POST `/webhooks/meta` | Challenge and signed delivery |

Status semantics: 200 read/update/replay, 201 create, 202 accepted async operation (job/status ID where appropriate), 204 no body, 400 malformed, 401 unauthenticated, 403 forbidden, 404 unavailable/foreign record, 409 conflict/idempotency collision, 412 stale precondition, 422 validation, 429 throttling with Retry-After, 503 temporary unavailable. Preserve original successful status on idempotent replay if contract specifies. Example error: `{"message":"Validation failed","code":"VALIDATION_FAILED","errors":{"email":["Invalid email"]},"request_id":"..."}`.

Generate/validate OpenAPI in CI; import to Postman/Bruno if useful. Every route: success, invalid/missing/extra fields, mass assignment, auth/role/tenant, status transitions, limits, pagination/filter bounds, content type, replay/concurrency, error format, secret redaction; contract tests for response schema. No API marked complete without tests. External integrations use recorded redacted fixtures/fakes for CI and explicit opt-in sandbox integration suites.

## 10. Security audit and OWASP release checklist

Target OWASP ASVS 5.0 Level 2 (risk assess additional Level 3 controls for platform billing/admin), OWASP Top 10:2025 and API Security Top 10:2023. These are standards/checklists, not certification or proof of security. Record requirement ID, risk, control, test evidence, owner, result and remediation in `docs/security/asvs-matrix.md` and threat model with assets, entrypoints, trust boundaries and abuse cases. Authorization and payment replay are highest risks. Only scan owned/authorized isolated staging; do not load-test live payment/Meta providers.

| Audit area | Mandatory evidence |
|---|---|
| Broken access control / BOLA / BFLA | Tenant/role matrix, tampered IDs, nested resource, export/PDF/files, suspended account, invite/escalation, tenant switch/cache/queue isolation |
| Injection & XSS | Parameter binding, field/sort allowlists, stored/reflected/DOM XSS, malicious CSV cells, HTML/PDF templates; no arbitrary shell commands, safe rendering |
| CSRF, CORS, clickjacking, CSP | CSRF for all session mutations, exact webhook exemptions only, strict trusted hosts and origins, CSP nonce/hash where needed, `frame-ancestors 'none'` admin/app and domain allowlist for public forms, HSTS after TLS verification, nosniff, Referrer-Policy; provider-specific CSP reviewed |
| Authentication & session | MFA/recovery, rate limits, password reset/invite replay, session fixation, cookie flags, session revocation, generic errors, privilege changes, host guard isolation |
| Crypto & secrets | HTTPS, Laravel encryption/vault, APP_KEY/secret rotation plan, encrypted backups, no secrets in git/bundles/debug/logs, key access audit, separate environment credentials |
| SSRF / unsafe external API | Allowlisted provider endpoints; reject arbitrary callback/fetch URLs, private/loopback/link-local IP and redirects, DNS rebinding precautions, egress policy, timeouts, validate provider response |
| File upload | Private bucket, extension + server MIME + size allowlist, random storage names, quarantine/scan, archive bomb/path traversal prevention, reject active HTML/SVG/executables or sanitize dedicated approved cases, auth on download, short expiry signed URLs, no public bucket, storage quotas |
| Supply chain & integrity | Lockfiles, Composer/npm audit, secret scan, SBOM, dependency license review, CI least privileges, trusted pinned workflow actions, artifact integrity, patch plan |
| Resource abuse / API business flows | Rate limits, bounded queries/payloads, tenant quota/locks, spam/CAPTCHA, checkout/idempotency/replay, load test, queue backpressure |
| Logging, exceptional conditions & misconfiguration | APP_DEBUG=false, trusted proxies, no public debugging or queue administration endpoints, health endpoint minimal, nonroot service user, least privilege DB, structured redacted logs, alerting, fail-closed exceptions, error budgets |

- Automated: `composer audit --locked`, `npm audit`, Gitleaks/secret scan, Semgrep (review PHP/Laravel rule coverage), PHPStan/Larastan, authenticated and unauthenticated OWASP ZAP baseline plus scoped active scan on staging with separate platform/tenant accounts. Review false positives manually. ZAP cannot validate all business logic or tenant isolation; explicit manual and automated abuse tests required.
- Independent manual review: verify auth flows, authorization coverage, mass assignment, query scopes, malicious uploads, consent, payment logic, race conditions, Webhooks, restore/recovery and deployment. Gate production on no open critical/high severity findings; medium risks require named approval, due date and mitigation. Report actual tool versions, commands, commit SHA, environment, date, failures and evidence. Do not claim clean audit without executed results.
- Logs: audit actor, role, tenant, action, target, safe diff, timestamp, request ID; restrict edits/deletes, offsite log retention as appropriate. Avoid raw PII, secrets, payment card data, full form payloads. Document retention, tenant data export/delete, backup retention and consent deletion. Legal/privacy/tax review required before live use.

## 11. Mandatory testing strategy (all ten categories)

Use independent test data/factories; no real personal data, live secrets or production DB. Run critical DB/concurrency tests against actual MySQL with database-backed cache, locks, sessions and queues, not only SQLite. Never mark mocked provider tests as real provider certification. Use Laravel time travel for expiry, fake notifications/queues only where appropriate, and real queue/integration tests for critical workflows.

| Test category | Tools / required scenarios |
|---|---|
| Unit | Pest/PHPUnit: BOQ formulas (manual, length×width, length×height, length, length×width×height), waste, multiplier, rate/markup, decimals, tax/discount rounding, zero/negative/overflow, entitlement logic, signature verification, status machine |
| Feature | Laravel HTTP feature tests: login/MFA, invitations, tenant membership, lead lifecycle, status master, Q&A, conversion gate, quotation revisions, support replies/read/reopen, file authorization, plan restrictions |
| API / HTTP | JSON contract, auth/CSRF/token abilities, invalid input, unauthorized tenant, pagination, status codes, rate limits, idempotency, webhook signatures/retries, provider response schema |
| Database | Migrations up/down on disposable DB, foreign keys/composite tenancy, unique constraints, precision, transactions/rollback, parallel duplicate conversions/orders, lock/deadlock behavior, index plans, N+1 budgets |
| Browser / E2E | Pest browser or Playwright: actual two panel domains, login/MFA, company provisioning, public form → lead → BOQ → sent/final quote → convert → client files; ticket raise/reply/reopen; test checkout, keyboard/mobile/print/PDF; unauthorized navigation blocked |
| Console / Artisan | Renewals, expired subscriptions, payment reconciliation, outbox dispatch, retry/dead-letter, Meta replay, backup/restore to disposable DB, tenant-scoped export, schedule overlap prevention; verify output/exit status and idempotency |
| Architecture | Pest arch tests: Domain not dependent on HTTP/Blade; controllers thin, no debug calls, no raw environment access outside config, no unscoped tenant queries by convention/static review; no deprecated project payment/estimate modules |
| Snapshot | Stable normalized quotation HTML/PDF text, API schemas, important UI visual baselines at desktop/mobile; freeze dates/IDs where needed, explicitly review changes; snapshots supplement semantic assertions |
| Integration | Real MySQL/database cache and locks/database queue/private test storage; Razorpay sandbox (signatures, webhook duplicate/race/reconciliation), Meta test events/lead retrieval with approved test account, SMTP sandbox, CAPTCHA test keys; timeouts, failures and retries |
| Performance / Load | k6 ramp, steady, spike, concurrency, soak; browser performance and query profiling; load scenarios below, never hit real payment/Meta endpoints |

Add dedicated `Security` test suite for abuse/tenant escapes and separate audit artifacts. Use coverage for insight, not a substitute for assertions. Target ≥80% line coverage for application domain logic; ≥90% for billing, tenant authorization and lead-conversion critical paths with branch/state coverage review. No ignored failing tests. Use deterministic test isolation; parallelize independent suites, reserve concurrency scenarios for controlled real infrastructure.

### Critical end-to-end acceptance cases

- Tenant A cannot access Tenant B by changing URL, payload, nested relation, export, file path, public ID, API token, job or cache key. Platform Support cannot refund; Finance cannot browse project files. Cross-host cookies cannot authenticate wrong guard.
- A lead without a sent/final quotation cannot be converted by direct API. Approved quote conversion is atomic; 20 parallel attempts produce one client linkage/project and preserve all history. Rejected or revised quote cannot be silently treated as approved. Finalized snapshot cannot be altered in place. Revisions create new immutable versions and require reapproval.
- Two simultaneous public submissions with same request key create one lead; valid different enquiries remain separate; webhook import deduplicates by external lead ID; Pixel/CAPI stable event ID and consent; failed Meta call leaves lead committed.
- Same payment captured via callback plus several webhook events grants exactly one entitlement period and one ledger payment. Invalid signature/amount/account never changes subscription. Expiry, cancellation, failed charge and refunds follow policy.
- Tenant ticket and platform inbox display same messages with correct roles, status and read cursor; unauthorized company sees nothing. Notification outage does not lose messages; duplicate send request does not create duplicate message.
- Every screen has loading/empty/error/permission states, server validation, accessible controls, pagination, responsive UI; no prototype demo buttons in production; no project invoices/payments/terms restored.

## 12. Load testing, benchmarks and resource limits

The following are **proposed targets, not measured capacity guarantees**. Define staging hardware, workers, MySQL version and database driver configuration, network location, dataset and commit SHA. Starting reference environment: app 4 vCPU/8 GB, separate MySQL 4 vCPU/8 GB, database-backed infrastructure tables and queue workers sized from measurement; adjust budget as needed. Use an external load generator. Distinguish concurrent virtual users from requests per second. 1,000 companies × 10 forms = 10,000 configured forms, not automatically 10,000 simultaneous users.

| Scenario | Proposed test |
|---|---|
| Smoke | 5 VUs for 2 min, auth and core routes |
| Baseline | 50 VUs for 10 min, realistic read/write mix and think time |
| Launch target | Ramp 50 → 100 → 200 concurrent VUs, sustain 200 for 15 min; report actual RPS |
| Form surge | 200 submissions arriving in one second, unique keys; then 20 identical replay attempts; verify data and queue |
| Stretch | Ramp to 500 then 1,000 VUs; separately test a 1,000-submission one-second burst only if infrastructure permits; measure breakpoint, not guaranteed acceptance |
| Soak | 100–200 VUs for 1–2 hours; track memory, connections, queue lag and error trends |

Mix suggestion: 45% lead/project lists, 20% details, 15% BOQ editing, 10% public forms, 5% tickets, 5% simulated checkout/webhooks. Use seeded auth sessions, separate login burst, test realistic cache cold/warm and large datasets. Mock external providers in performance tests using representative latency/failures, not zero-latency only. Include scheduled background jobs and PDF generation separately.

Initial SLOs at 200 VUs: list/read p95 ≤300 ms; normal writes/form commits p95 ≤500 ms; p99 ≤1.5 s; unexpected HTTP errors <0.5%; zero data loss, unauthorized access or duplicate business effects. External-provider calls and asynchronous PDF jobs have separately measured SLOs; queue processing p95 ≤30 s under baseline, backlogs drain within 5 min after agreed burst. Track expected 429 separately; don't hide overload or drop accepted submissions. Define acceptable throttling under quotas before launch. Monitor CPU/memory, PHP-FPM queue, DB connections/slow queries/locks, database cache size/expiry, infrastructure query overhead and queue polling contention, job retries, queue age and p50/p95/p99/RPS. Keep sustained headroom (e.g. CPU <75% under baseline), no swap/OOM, no connection exhaustion. If thresholds fail, profile and rerun; do not advertise 1,000 concurrent users until measured.

Optimization order: SQL query plans and pagination → N+1 → blocking external work → indexes → cache → PHP-FPM/worker sizing → horizontal app scaling. Use OPcache and Laravel production config/route/view caches; Octane only after profiling and long-lived tenant context safety tests. No microservices/Kubernetes needed for initial MVP.

## 13. Seven-day implementation schedule — authoritative daily checkpoints

This is an aggressive staging MVP sprint, not a production guarantee. Day numbers are development milestones, not fixed calendar deadlines. Do not skip a prerequisite or mark a day complete to match the calendar. The SaaS Super Admin comes before Customer Admin business modules. Earlier tests are rerun whenever a later module changes shared behavior. Security, indexes, idempotency, authorization and clean CSS/JS are required from Day 1, not postponed to audit day.

| Day | Focus | Module IDs | Exit gate |
|---|---|---|---|
| 1 | Foundation & authentication | F01, F02, F03, F04, F05 | Both logins and cross-panel isolation pass; tenant A/B negative tests, database locks/queues and migration rollback verified. |
| 2 | SaaS Super Admin | S02, S01, S04, B06, B07, S03 | Create company and invite owner → customer login; plan limits, trial/suspend and role tests pass. No customer business modules yet. |
| 3 | SaaS billing + Customer CRM | B01, B02, B03, B05, C02, C03, C04, C12, C01 | Verified sandbox payment or explicit blocker/disabled live path; duplicate webhooks grant one period; manual/widget lead creation, public intake deduplication and role/tenant tests pass. |
| 4 | BOQ & quotations | C05, C06, C07, C08 | Lead → BOQ → sent/final quotation works; calculation, rounding, revision, PDF and concurrent edit tests pass. |
| 5 | Clients, projects, Meta & support | C09, C10, C11, B04, M01, M02, M04 | Final quote → one client/project; secure files; raise/reply/close/reopen ticket; Meta test events and deduplication where credentials exist. Block external integrations without approval. |
| 6 | Security, OWASP & API audit | M03, A01, A02, A03 | No unresolved critical/high security findings for release; isolation, API, concurrency and query evidence recorded; incomplete external tests remain blocked. |
| 7 | Load testing & staging release | A04, A05, A06 | Measured load results, all required reports and restore evidence attached; staging review complete. Production remains gated by actual tests and owner/provider approvals. |

### Part-wise continuation amendment — 28 November 2026

The module order, dependencies and acceptance criteria in this section remain
unchanged. Day 1 is already verified in docs/module-status.json; do not restart
development or reset its data/checkmarks/evidence. Read AGENTS.md, RULES.md,
MEMORY.md, TASKS.md, PRD.md, ARCHITECTURE.md and DESIGN.md before this README,
then the checklist, relevant checkpoint and both approved references.

TASKS.md divides each day into smaller parts. Execute exactly one eligible part
per run. A user Continue resumes the saved incomplete part or selects the next
eligible part; after all implementation parts, execute the day-closing assessment
gate. The next day requires a verified gate and explicit user authorization.
Day 3 remains on hold until the user explicitly requests it. The seven-day
sequence remains in effect.

Context7 MCP supplies version-matched official documentation before each part.
Run applicable unit, feature, MySQL, API, lint and static checks during each part.
After all parts finish, follow the [Docker-free verification workflow](docs/security-verification.md): PHPUnit, Larastan, Semgrep, Gitleaks, Composer Audit, npm Audit, compatible Enlightn or the Laravel fallback, full Playwright, local passive ZAP with official MCP, and Sentry MCP runtime review.

An independent AI-assisted code audit follows the automated checks. Review both
panels and subscriptions against current OWASP Top 10, API Security Top 10, ASVS
and Laravel guidance. Include authorization, tenant boundaries, sessions, input
and output handling, files, credentials and logs, and asynchronous operations.
Consolidate security and functional findings with source lines and regression
recommendations. Save sanitized evidence under
`artifacts/test-reports/day-XX/security/` and present findings for explicit owner
approval before application fixes. After approved fixes, rerun affected tests and
update TASKS and MEMORY. Required checks and UI verification must pass and all
Critical and High findings must be resolved before a day can be fully verified.
Report unavailable checks with their actual blocker. Preserve historical evidence.

### Daily work contract

At the beginning of every day, read AGENTS.md, this README, the checklist, and the previous checkpoint. Verify prerequisites; inspect existing code rather than regenerate. Implement modules in the exact order listed for the day (independent tasks may be parallelized without breaking dependencies). Each module requires schema/indexes, policies, validation, domain action/API, UI where applicable, tests and actual evidence. Run existing regression tests after each module. Install only missing compatible tools, and record versions/commands; the tool IDs below are suggested first-use checkpoints, not restrictions on earlier use. Test suite IDs indicate applicable coverage, not blanket passes for incomplete suites.

### Day 1 — Foundation & authentication

**Ordered modules:** `F01` Repository, CI and UI inventory → `F02` Database infrastructure → `F03` Shared UI and asset pipeline → `F04` Authentication and sessions → `F05` Tenancy and roles

**Implementation:** Verify environment; initialize Laravel in laravel/; establish Git/CI, MySQL database stores, shared UI, domain routes, isolated panel logins, MFA, policies and tenant context. Provision secure test platform owner and two tenant fixtures.

**Tool setup/verification:** T01 T02 T03 T04 T05 T06 T07 T08 T09 T10 T13 T14 T20 T21 (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q06 Q07 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** Both logins and cross-panel isolation pass; tenant A/B negative tests, database locks/queues and migration rollback verified.

**Codex prompt for Day 1:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 1 (Foundation & authentication) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-01.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### Day 2 — SaaS Super Admin

**Ordered modules:** `S02` Plans, pricing and entitlements → `S01` Companies and membership → `S04` Company workspace and files → `B06` Announcements, team and audit → `B07` General, email and security settings → `S03` Platform dashboard and renewals

**Implementation:** Build plans and feature limits first; then companies, owner invites, membership, subscription states, company workspace, staff permissions, announcements, audit and platform settings. Connect dashboard and renewal counts to implemented data. Use safe sandbox/manual trial activation until billing is verified.

**Tool setup/verification:** T18 T19 T22 (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q06 Q07 Q09 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** Create company and invite owner → customer login; plan limits, trial/suspend and role tests pass. No customer business modules yet.

**Codex prompt for Day 2:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 2 (SaaS Super Admin) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-02.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### Day 3 — SaaS billing + Customer CRM

**Ordered modules:** `B01` Razorpay checkout and orders → `B02` SaaS subscriptions and webhooks → `B03` SaaS invoices, payments and refunds → `B05` Platform finance reports → `C02` Lead pipeline and status master → `C03` Lead offcanvas and follow-ups → `C04` Public lead intake → `C12` Form builder and widget studio → `C01` Dashboard and today’s work

**Implementation:** Implement Razorpay test-mode order/subscription webhooks, ledger, invoices and reports for SaaS only. Then customer lead status master, table, interested priority, call/WhatsApp, Q&A, follow-ups, public intake and form/widget publishing. Connect dashboard metrics only for data already implemented.

**Tool setup/verification:** T11 (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q06 Q07 Q09 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** Verified sandbox payment or explicit blocker/disabled live path; duplicate webhooks grant one period; manual/widget lead creation, public intake deduplication and role/tenant tests pass.

**Codex prompt for Day 3:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 3 (SaaS billing + Customer CRM) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-03.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### Day 4 — BOQ & quotations

**Ordered modules:** `C05` Categories, groups and rate catalogue → `C06` BOQ measurement and costing → `C07` BOQ workspace and cost insights → `C08` Quotation and PDF

**Implementation:** Implement taxonomy, rate catalogue, groups, decimal calculation engine, lead-linked BOQ, costing insights, quotation revisions, send, final approval and immutable PDF snapshot.

**Tool setup/verification:** — (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q07 Q08 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** Lead → BOQ → sent/final quotation works; calculation, rounding, revision, PDF and concurrent edit tests pass.

**Codex prompt for Day 4:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 4 (BOQ & quotations) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-04.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### Day 5 — Clients, projects, Meta & support

**Ordered modules:** `C09` Lead to client and project conversion → `C10` Clients, projects and documents → `C11` Workspace settings and branding → `B04` Shared support tickets → `M01` Meta Pixel and Conversions API → `M02` Meta Lead Ads → `M04` Notifications, jobs and scheduler

**Implementation:** Convert only approved lead to client and project; implement documents, workspace settings, shared cross-panel support tickets, Meta Pixel/CAPI and Lead Ads, mail/notification workers and scheduler. Reconcile dashboards and earlier partial integrations.

**Tool setup/verification:** T12 (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q06 Q07 Q08 Q09 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** Final quote → one client/project; secure files; raise/reply/close/reopen ticket; Meta test events and deduplication where credentials exist. Block external integrations without approval.

**Codex prompt for Day 5:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 5 (Clients, projects, Meta & support) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-05.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### Day 6 — Security, OWASP & API audit

**Ordered modules:** `M03` API contract and duplicate requests → `A01` OWASP security review → `A02` Static analysis and dependency audit → `A03` DB indexing and N+1 audit

**Implementation:** Run full API contract and duplicate request audit; authenticated OWASP ZAP against authorized staging, SAST, dependency/secret scans, authorization matrix, query plans, N+1, CSS/JS duplicate and asset checks. Fix findings and run regressions.

**Tool setup/verification:** T15 T16 (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q06 Q07 Q08 Q09 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** No unresolved critical/high security findings for release; isolation, API, concurrency and query evidence recorded; incomplete external tests remain blocked.

**Codex prompt for Day 6:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 6 (Security, OWASP & API audit) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-06.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### Day 7 — Load testing & staging release

**Ordered modules:** `A04` Performance and concurrency → `A05` Backup, restore and deployment → `A06` Complete test and release evidence

**Implementation:** Run k6 smoke/baseline/burst/soak on authorized staging with mock external providers, optimize and retest; perform backup restore drill, deployment verification, all ten suites, release review and handoff.

**Tool setup/verification:** T17 (section 17.1); reuse already verified installations.

**Applicable tests:** Q01 Q02 Q03 Q04 Q05 Q06 Q07 Q08 Q09 Q10 (section 17.2); run substantive module assertions and prior regressions.

**Exit gate:** Measured load results, all required reports and restore evidence attached; staging review complete. Production remains gated by actual tests and owner/provider approvals.

**Codex prompt for Day 7:**

> Read AGENTS.md, README.md, README-checklist.html and the previous checkpoint if present. Execute only the next eligible incomplete part of Day 7 (Load testing & staging release) from TASKS.md, preserving the listed module order. Verify prerequisite evidence, implement actual code, install missing approved compatible tools, run applicable tests and previous regressions, fix failures, update docs/module-status.json, docs/progress.md and docs/day-07.md with actual reports and blockers. Export checklist-compatible progress. Stop after this part. On a later Continue select the next eligible part, or the next day only after its mandatory gate passes.

### End-of-day checkpoint and evidence sync

- Record completed, failed, blocked and not-run modules; never mark a skipped test as passed. Every status must refer to actual commands, test counts, environment, source commit SHA and evidence paths. Record reviewer and follow-up work.
- Use the checklist JSON format `{ "schema": 1, "state": { "F01": { "done": true, "checks": [true, true, true], "outcome": "pass", "commit": "actual-sha", "environment": "actual environment", "evidence": "actual report path", "owner": "reviewer", "notes": "actual commands/results" } } }` as a shape example only; never copy the placeholder pass values. See the HTML export for exact wrapper and field conventions. Keep stable module IDs. Update the machine-readable root `docs/module-status.json` and import it into the HTML; verify import works. Local HTML state is not CI evidence.
- Save `docs/day-01.md` through `docs/day-07.md`, with test outputs in `artifacts/test-reports/day-01/` through `day-07/`. Review and commit code; link evidence to the tested source commit, then commit evidence separately if needed. If source changes, invalidate affected passes and rerun. Do not alter test results to satisfy the checkpoint.
- Stop if a P0 prerequisite fails; fix it before dependent work. A missing provider account or approval may block a sandbox/live feature; keep that path disabled and report the gap, not a fabricated pass. Independent work can proceed only when its prerequisites are satisfied. Production requires section 15 gates.

P0: auth/tenant isolation, roles/entitlements, lead-to-client pipeline, BOQ/quotation correctness, public lead intake, shared tickets, verified SaaS billing, core security/API tests and deployment recovery. P1: full widget design variants, complete reports and settings, Meta live onboarding, advanced PDF/email templates, document polish, remaining UI parity. P2: AI copilot automation, optional Reverb, advanced analytics, additional visual variants. If time runs short, keep unfinished features disabled and list exact gaps; never remove security gates to hit schedule. Test all P0 flows before P1 polish. External approvals, payment KYC/mandates, Meta app review and independent security review are not controlled by coding speed.

## 14. Local setup, CI and deployment

### Setup (commands for the future repository)

Install compatible PHP/Composer/Node LTS/MySQL; verify official Laravel 13 docs and package constraints before installing. Example initialization: `composer create-project laravel/laravel laravel "^13.0" (from the outer root; run only once)`. Use a pinned dependency lockfile; install Fortify, Sanctum if needed, Razorpay SDK and selected testing/dev tools per compatible documentation. Do not blindly install every listed optional package.

```bash
# From the implemented repository, not this README alone:
composer install
npm ci
cp .env.example .env
php artisan key:generate
# Configure isolated local DB, database-backed cache/queue/session, storage and local hosts first
php artisan migrate --seed
npm run build
php artisan test --parallel
# In separate processes / supervisor (local only):
php artisan queue:work --queue=billing,leads,notifications,default --sleep=2 --tries=3 --timeout=60
# Separate worker process for slow jobs; configure retry_after above its timeout:
php artisan queue:work --queue=exports,pdf --sleep=3 --tries=3 --timeout=120
php artisan schedule:work
```

`.env.example` must include blank placeholders, never credentials: `APP_ENV`, `APP_DEBUG`, `APP_URL`, `PLATFORM_HOST`, `WORKSPACE_HOST`, `FORMS_HOST`, `DB_*`, `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION`, `MAIL_*`, `FILESYSTEM_DISK`, `AWS_*`, `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`, `RAZORPAY_MODE`, `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `META_GRAPH_VERSION`, CAPTCHA provider keys. Per-tenant Meta tokens stored encrypted via authorized setup, not shared environment variables. Configure per-host cookies explicitly in code. Local demo seeders only in local/test environment; provision first platform owner via secure Artisan invite/setup command, no default password.

Set database queue `retry_after` greater than the longest worker/job timeout (for these examples, 150 seconds initially); align external HTTP timeouts and job-specific limits. Configure separate worker pools for critical and slow queues. Production process management must restart failed workers.

### CI stages (every PR)

```bash
composer validate --strict
composer audit --locked
vendor/bin/pint --test
vendor/bin/phpstan analyse
npm ci
npm audit
npm run lint             # define ESLint + Stylelint scripts in package.json
npm run build
php artisan test --parallel
# Separate jobs: real-DB concurrency/integration and browser suites
# Separate jobs: OpenAPI validation, secret scan, Semgrep, dependency/SBOM report
# Staging-only jobs: authorized ZAP scans, k6 and restore drill
```

Define actual scripts and suite groups in repository, fail CI if required jobs fail. Pin GitHub Actions by trusted commit SHA, minimal permissions, secrets only on protected deployment jobs; no untrusted PR access to production. Store coverage, JUnit, query plans, browser traces/screenshots (redacted), audit output, performance summaries and release manifest as artifacts. Test fixtures must not leak credentials. No `--force` audit fixes without review. CI uses test DB and sandbox provider credentials only. Browser and snapshot changes reviewed explicitly.

### Production deployment checklist

- Nginx document root `public/` only, TLS, HTTP→HTTPS, trusted hosts/proxies, block dotfiles and `.env`, appropriate upload/body/time limits; APP_DEBUG=false. PHP-FPM nonroot, database least privilege, MySQL/private storage not exposed publicly; firewall and SSH keys. Use private network and encrypted backups. Configure health checks and uptime monitoring; Queue monitoring endpoints, if added, must be platform-only via policy.
- Deployment uses immutable release artifact from CI, reviewed migration plan with backup, backward-compatible expand/contract migrations, `php artisan migrate --force` only in approved deployment; `php artisan optimize`, gracefully restart native queue workers (`php artisan queue:restart`) and reload PHP-FPM, smoke test. Atomic release switch and documented rollback; destructive schema change needs restore/migration plan, not blind rollback. Do not run `key:generate` on existing production.
- Supervisor/systemd manages native `queue:work` processes. Set queue-specific concurrency (billing, leads, notifications, exports/PDF); worker timeout less than retry_after; rate-limit external services, use failure alerts. Scheduler cron runs `php artisan schedule:run` every minute; overlap/single-server locks on shared cache as appropriate. Automated backup daily, encrypted offsite, test point-in-time restore where supported. Proposed RPO ≤24h / RTO ≤4h, stronger billing durability through transaction logs and provider reconciliation; confirm with business.
- Observability: structured request logs and correlation IDs, error tracking with PII scrubbing, metrics/alerts for auth anomalies, 5xx, slow queries, queue backlog, webhook failures, reconciliation mismatches, certificate expiry, backup failure. Separate audit access and retention. On incident: isolate, revoke credentials/sessions, preserve evidence, investigate, notify per applicable obligations and restore safely.

## 15. Release gates and evidence (do not mark as passed until run)

- [ ] UI inventory mapped: both prototypes, active features, approved exclusions and no demo/localStorage business data.
- [ ] Unit, Feature, API/HTTP, Database, Browser, Console, Architecture, Snapshot, Integration and Load tests executed; results linked with commit SHA.
- [ ] Tenant and role matrix, MFA and session/host separation, protected files, idempotency and concurrency tests pass.
- [ ] Razorpay test mode verified, reconciliation and refunds safe; live account approval, legal/tax/mandate checks complete before activation.
- [ ] Meta test events, matching event IDs, approved page/form mappings, permissions and consent confirmed; live integration remains off if approval missing.
- [ ] OWASP ASVS matrix, Top 10 and API Top 10 review, authorized scan/manual findings; no unresolved critical/high; approved medium-risk exceptions recorded.
- [ ] Load targets measured, query budgets and EXPLAIN plans recorded, no data loss/duplicate effects; resource headroom documented.
- [ ] CI lint/static analysis/audits green; no secrets, duplicate CSS/JS or obsolete routes. Accessibility and responsive checks complete.
- [ ] Restore drill, production configuration, monitoring, alerting, runbooks, rollback and UAT sign-off complete.

Create `docs/release/acceptance.md` with pass/fail/not-run, evidence, owner, issue and next action for each gate. An unexecuted test or unavailable external approval is **not passed**. Release live only after owner approves and required gates pass. Week-one staging can use sandbox providers and clearly flagged deferred features.

## 16. Codex execution rules

1. Read this README and both immutable references before coding. Produce `docs/feature-inventory.md`, `docs/architecture.md`, `docs/threat-model.md` and initial `docs/openapi.yaml` before module implementation. Identify actual final UI state, not superseded prototype functions; note conflicts, choose scope defined here, and list any remaining decisions.
2. Work in small reviewable commits per vertical slice. For every feature: schema/constraint → permission and validation → action/API → UI → tests → documentation. Run tests before committing; do not just generate empty scaffolding or TODO-only functionality and mark done.
3. Never duplicate project payment features in tenant UI, reuse prototype CSS/JS wholesale, expose real secrets or create insecure bypasses for demos. Use framework primitives first; avoid excessive packages, abstraction and boilerplate. Redis/Horizon are future-only; use the database defaults and portable interfaces in section 1.1, including in CI and deployment. Do not run destructive commands on production, disable auth, weaken tests, or silently alter requirements to pass.
4. Maintain `docs/progress.md`: actual commands, changed files, tests passed/failed/not run, remaining bugs, blockers, next task. Keep migration rollback and compatibility in mind. For external service credentials use safe placeholders/fakes and feature flags until configured; do not fake success in live code.
5. Every module must have backend authorization, data persistence, UI and automated acceptance tests. No claim of production-ready, OWASP-certified, PCI-compliant or 1,000-user capacity without applicable evidence and approval. Stop live release if security/billing/isolation checks fail.

### Official implementation references

- Laravel 13 releases / PHP requirements: https://laravel.com/docs/13.x/releases
- Laravel authentication, Fortify, Sanctum and authorization: https://laravel.com/docs/13.x/authentication ; https://laravel.com/docs/13.x/fortify ; https://laravel.com/docs/13.x/sanctum ; https://laravel.com/docs/13.x/authorization
- Laravel testing, queues, rate limiting, Eloquent, cache and sessions: https://laravel.com/docs/13.x/testing ; https://laravel.com/docs/13.x/queues ; https://laravel.com/docs/13.x/rate-limiting ; https://laravel.com/docs/13.x/eloquent-relationships ; https://laravel.com/docs/13.x/cache ; https://laravel.com/docs/13.x/session
- Razorpay official docs (verify exact current SDK/event details): https://razorpay.com/docs/ ; https://razorpay.com/docs/webhooks/ ; https://razorpay.com/docs/payments/subscriptions/ ; https://razorpay.com/blog/payment-gateway-webhooks-india/
- Meta CAPI parameters: https://developers.facebook.com/docs/marketing-api/conversions-api/parameters/ ; deduplication: https://developers.facebook.com/docs/marketing-api/conversions-api/deduplicate-pixel-and-server-events/ ; lead webhooks: https://developers.facebook.com/docs/graph-api/webhooks/getting-started/webhooks-for-leadgen/ ; lead retrieval: https://developers.facebook.com/docs/marketing-api/guides/lead-ads/retrieving/
- OWASP ASVS: https://owasp.org/projects/ASVS/ ; Top 10: https://owasp.org/projects/Top-Ten/ ; API Security: https://api-security.owasp.org/ ; ZAP: https://www.zaproxy.org/docs/
- Pest: https://pestphp.com/docs ; Playwright: https://playwright.dev/docs/intro ; k6: https://grafana.com/docs/k6/latest/ ; MySQL EXPLAIN: https://dev.mysql.com/doc/refman/8.4/en/explain.html

**Assumptions requiring owner confirmation before production:** domains, team size, hosting budget/region, Razorpay account/KYC and billing/tax/refund policy, Meta app/Page/dataset permissions and consent/privacy requirements, tenant role policy, retention, actual launch concurrency and SLAs. The proposed defaults are intentionally conservative; they are not existing account configurations. No application code, sandbox calls, security audit or load test is delivered by this specification alone.

## 17. Executable test tooling and module acceptance tracker

Companion file: `README-checklist.html` — standalone interactive version of this complete specification. It stores non-sensitive checklist state locally, supports JSON export/import and printing. All statuses start unverified. No HTML checkbox runs a shell command or proves a test passed; Codex must install compatible tools, implement the repository, execute real tests, retain artifacts and update the evidence. Do not paste credentials or real customer records into the tracker. Commit the exported progress JSON only if sanitized.

### 17.1 Tool installation and verification protocol

Use official repositories and documentation below; choose compatible patched versions for PHP/Laravel/Node, review licenses and transitive dependencies, pin lockfiles or exact CLI/container versions/digests. Prefer existing tools if already available. Commands are templates for the implemented repository, not for this standalone HTML. Run application commands from `laravel/` with isolated local/test/staging configuration. Do not run destructive tests, active scans or load traffic against production or third-party services. Create `artifacts/` before collecting reports. No Redis, Horizon, Predis or PhpRedis now. Install only missing required tools; no redundant framework/testing stacks. Keep dev dependencies out of production artifacts. Record actual version, install command, version check, execution result and evidence path. If a tool is unavailable or approval is missing, mark blocked with reason; never fabricate a green result.

| ID | Tool | Requirement | Official docs / repository | Purpose |
|---|---|---|---|---|
| T01 | PHP 8.4 + Composer | Required | [Docs](https://www.php.net/downloads.php) · [GitHub](https://github.com/composer/composer) | Runtime, dependency checks |
| T02 | Node LTS + npm | Required | [Docs](https://nodejs.org/en/download) · [GitHub](https://github.com/nodejs/node) | Vite, UI tests |
| T03 | MySQL 8.4 LTS | Required | [Docs](https://dev.mysql.com/doc/refman/8.4/en/installing.html) · [GitHub](https://github.com/mysql/mysql-server) | Real DB, indexes and locks |
| T04 | Laravel / Fortify / Sanctum | Required | [Docs](https://laravel.com/docs/13.x) · [GitHub](https://github.com/laravel/framework) | Auth, API, framework |
| T05 | Pest + Laravel plugin | Required | [Docs](https://pestphp.com/docs/installation) · [GitHub](https://github.com/pestphp/pest) | Unit, feature, API, DB, console, arch, snapshots, integration |
| T06 | Pest Browser + Playwright | Required | [Docs](https://pestphp.com/docs/browser-testing) · [GitHub](https://github.com/pestphp/pest-plugin-browser) | Browser E2E, screenshots |
| T07 | Pint | Required | [Docs](https://laravel.com/docs/13.x/pint) · [GitHub](https://github.com/laravel/pint) | PHP formatting |
| T08 | Larastan / PHPStan | Required | [Docs](https://github.com/larastan/larastan) · [GitHub](https://github.com/phpstan/phpstan) | Static types, code quality |
| T09 | ESLint + Stylelint | Required | [Docs](https://eslint.org/docs/latest/use/getting-started) · [GitHub](https://github.com/stylelint/stylelint) | JS/CSS lint |
| T10 | jscpd duplication scanner | Required | [Docs](https://github.com/kucherenko/jscpd) · [GitHub](https://github.com/kucherenko/jscpd) | Duplicate PHP/JS/CSS detection; manual CSS selector review still needed |
| T11 | Razorpay PHP SDK | Required | [Docs](https://razorpay.com/docs/) · [GitHub](https://github.com/razorpay/razorpay-php) | Billing integration |
| T12 | Meta Graph API / Events Manager | Required | [Docs](https://developers.facebook.com/docs/marketing-api/conversions-api/) · [GitHub](https://github.com/facebook/facebook-php-business-sdk) | Pixel, CAPI and lead import |
| T13 | Redocly CLI | Required | [Docs](https://redocly.com/docs/cli/) · [GitHub](https://github.com/Redocly/redocly-cli) | OpenAPI lint; runtime contract assertions separately |
| T14 | Gitleaks | Required | [Docs](https://github.com/gitleaks/gitleaks/releases) · [GitHub](https://github.com/gitleaks/gitleaks) | Secrets scanning |
| T15 | Semgrep | Required | [Docs](https://semgrep.dev/docs/getting-started/) · [GitHub](https://github.com/semgrep/semgrep) | SAST, manual review still required |
| T16 | ZAP + Docker/Podman | Required | [Docs](https://www.zaproxy.org/docs/docker/) · [GitHub](https://github.com/zaproxy/zaproxy) | DAST, OWASP review |
| T17 | Grafana k6 | Required | [Docs](https://grafana.com/docs/k6/latest/set-up/install-k6/) · [GitHub](https://github.com/grafana/k6) | Load, burst, soak |
| T18 | Mailpit | Recommended | [Docs](https://mailpit.axllent.org/docs/install/) · [GitHub](https://github.com/axllent/mailpit) | Email sandbox |
| T19 | ClamAV or equivalent scanner | Required for live uploads | [Docs](https://docs.clamav.net/) · [GitHub](https://github.com/Cisco-Talos/clamav) | Document upload safety |
| T20 | Git + GitHub Actions | Required | [Docs](https://docs.github.com/en/actions) · [GitHub](https://github.com/actions/runner) | Reproducible CI |
| T21 | Dependency audits | Required | [Docs](https://getcomposer.org/doc/03-cli.md#audit) · [GitHub](https://github.com/composer/composer) | SCA and dependency inventory |
| T22 | MySQL EXPLAIN + browser coverage | Required | [Docs](https://dev.mysql.com/doc/refman/8.4/en/explain.html) · [GitHub](https://github.com/mysql/mysql-server) | SQL plans, unused CSS/JS |
| T23 | Redis / Horizon | Deferred | [Docs](https://laravel.com/docs/13.x/cache) · [GitHub](https://github.com/laravel/horizon) | Future migration only |

**T01 — PHP 8.4 + Composer**

```bash
Install supported PHP/Composer and required extensions for Laravel; use official OS instructions.
php -v
php -m
composer --version
```

**T02 — Node LTS + npm**

```bash
Install supported Node LTS; pin via .nvmrc or equivalent.
node -v
npm -v
npm ci
```

**T03 — MySQL 8.4 LTS**

```bash
Install MySQL and create isolated test database/user.
mysql --version
# Verify SELECT VERSION() on the test connection.
```

**T04 — Laravel / Fortify / Sanctum**

```bash
composer require laravel/fortify
# Only if API tokens are needed: composer require laravel/sanctum
composer show laravel/framework
php artisan about
```

**T05 — Pest + Laravel plugin**

```bash
composer require --dev pestphp/pest pestphp/pest-plugin-laravel
# Initialize Pest if not configured; retain existing suite config.
./vendor/bin/pest --version
```

**T06 — Pest Browser + Playwright**

```bash
composer require --dev pestphp/pest-plugin-browser
npm install -D playwright
npx playwright install chromium
# Linux CI: npx playwright install --with-deps chromium
npx playwright --version
```

**T07 — Pint**

```bash
composer require --dev laravel/pint
./vendor/bin/pint --test
```

**T08 — Larastan / PHPStan**

```bash
composer require --dev larastan/larastan
# Configure phpstan.neon before analysis.
./vendor/bin/phpstan analyse
```

**T09 — ESLint + Stylelint**

```bash
npm install -D eslint @eslint/js stylelint stylelint-config-standard
# Configure both lint scripts and project rules.
npm run lint
```

**T10 — jscpd duplication scanner**

```bash
npm install -D jscpd
npx jscpd --version
# Configure source scope, exclude generated/vendor code; review actual duplicates.
npx jscpd app resources
```

**T11 — Razorpay PHP SDK**

```bash
composer require razorpay/razorpay
composer show razorpay/razorpay
# Use sandbox keys and webhook secret; never live funds in tests.
```

**T12 — Meta Graph API / Events Manager**

```bash
# Use Laravel HTTP client; SDK optional, not required.
# Configure test app/Page/dataset and Test Events; use fake responses in CI.
```

**T13 — Redocly CLI**

```bash
npm install -D @redocly/cli
npx redocly lint ../docs/openapi.yaml
```

**T14 — Gitleaks**

```bash
# Install pinned release for OS or official container.
gitleaks version
gitleaks git --redact --report-format json --report-path artifacts/gitleaks.json
```

**T15 — Semgrep**

```bash
# Install pinned CLI in isolated tooling environment (e.g. pipx).
semgrep --version
semgrep scan --config p/php --config p/javascript --json --output artifacts/semgrep.json --error app resources routes
```

**T16 — ZAP + Docker/Podman**

```bash
docker --version
# Pin reviewed stable image digest in CI.
docker pull ghcr.io/zaproxy/zaproxy:stable
# Baseline/full/API scans against owned isolated staging only; see section 17.
```

**T17 — Grafana k6**

```bash
# Install pinned k6 binary via official OS instructions.
k6 version
# Run only against isolated owned staging with test fixtures.
k6 run tests/load/smoke.js
```

**T18 — Mailpit**

```bash
# Install pinned local binary/container and bind to local/test network.
mailpit --version
# Configure local SMTP and inspect captured emails.
```

**T19 — ClamAV or equivalent scanner**

```bash
# Install supported scanner or approved managed alternative; update signatures.
clamscan --version
# Verify quarantine with a safe standard test fixture.
```

**T20 — Git + GitHub Actions**

```bash
git --version
# Configure CI workflows, pinned action SHAs and artifact upload; do not install a self-hosted runner unless needed.
```

**T21 — Dependency audits**

```bash
composer audit --locked
npm audit
# Triage findings; do not auto-force upgrades.
```

**T22 — MySQL EXPLAIN + browser coverage**

```bash
# On disposable realistic dataset: EXPLAIN ANALYZE SELECT ...;
# Use Chromium DevTools Coverage, including dynamic states.
```

**T23 — Redis / Horizon**

```bash
DO NOT INSTALL NOW. Keep CACHE_STORE, SESSION_DRIVER and QUEUE_CONNECTION on database.
```

### 17.2 Actual execution and artifact collection

Define each suite directory with substantive assertions before running the corresponding command. No empty suite may count as passing. Capture exit codes and test counts (including failures/skips), timestamps, environment, exact commit SHA and report path. CI should fail on nonzero exit codes, unexpected skips or missing artifacts. Use safe fixtures and sandbox credentials. Run each suite separately; also run full regression. Example Pest JUnit output: `./vendor/bin/pest tests/Unit --log-junit artifacts/unit.xml`. Keep real MySQL concurrency tests isolated from parallel runner database transaction wrappers when they require separate committed connections.

| ID | Test suite | Command | Coverage |
|---|---|---|---|
| Q01 | Unit | `./vendor/bin/pest tests/Unit` | Calculation/rounding and state transitions |
| Q02 | Feature | `./vendor/bin/pest tests/Feature` | Business workflows and permissions |
| Q03 | API / HTTP | `./vendor/bin/pest tests/Api` | Auth, HTTP schema, errors, idempotency |
| Q04 | Database | `./vendor/bin/pest tests/Database` | Real MySQL, constraints, locks, race conditions |
| Q05 | Browser E2E | `./vendor/bin/pest tests/Browser` | Both hosts, responsive UI, flows, accessibility |
| Q06 | Console | `./vendor/bin/pest tests/Console` | Artisan, scheduling, queue replay |
| Q07 | Architecture | `./vendor/bin/pest tests/Architecture` | Domain boundaries and dependency rules |
| Q08 | Snapshot | `./vendor/bin/pest tests/Snapshot` | Stable quote HTML/PDF text, schema and UI |
| Q09 | Integration | `./vendor/bin/pest tests/Integration` | Sandbox providers and real database services |
| Q10 | Performance / Load | `k6 run tests/load/baseline.js` | k6 smoke, baseline, burst, soak |

Additional authorized staging-only ZAP examples (POSIX shell; use an equivalent PowerShell mount on Windows). Set `STAGING_URL` to an owned, disposable test instance reachable from the container; configure authenticated contexts for both panels and API, excluding external providers and destructive routes. Review scan config and scope before active scans. The bare examples below are not a substitute for an authenticated scan or manual audit. Pin the reviewed image digest before CI use. The OpenAPI server URLs must point only to the isolated target.

```bash
mkdir -p artifacts
# Run from project root; mount report directory writable by ZAP container user.
docker run --rm -v "$(pwd)/artifacts:/zap/wrk:rw" ghcr.io/zaproxy/zaproxy:stable zap-baseline.py -t "$STAGING_URL" -r baseline.html -J baseline.json
# Active scan: only after explicit staging scope approval.
docker run --rm -v "$(pwd)/artifacts:/zap/wrk:rw" ghcr.io/zaproxy/zaproxy:stable zap-full-scan.py -t "$STAGING_URL" -r full.html -J full.json
# Copy validated staging-specific OpenAPI contract into artifacts first.
docker run --rm -v "$(pwd)/artifacts:/zap/wrk:rw" ghcr.io/zaproxy/zaproxy:stable zap-api-scan.py -t /zap/wrk/openapi-staging.yaml -f openapi -r api.html -J api.json
# Run staged load scripts only after environment/fixture validation.
k6 run --summary-export artifacts/k6-smoke.json tests/load/smoke.js
k6 run --summary-export artifacts/k6-baseline.json tests/load/baseline.js
k6 run --summary-export artifacts/k6-burst.json tests/load/burst.js
k6 run --summary-export artifacts/k6-soak.json tests/load/soak.js
```

ZAP exit codes and findings require review; do not suppress warnings to force green CI. Configure authenticated scan via official ZAP automation docs. For k6 record thresholds, actual RPS, p95/p99, errors, database/queue metrics and final duplicate counts. External calls mocked for load tests. Tools do not certify OWASP compliance.

### 17.3 Module checklist (mirrors interactive HTML)

For each module record implementation complete, each acceptance criterion executed, outcome, commit SHA, evidence path, owner and blockers. Tick only criteria supported by actual evidence. `Passed` in the HTML requires all criteria ticked, implementation confirmed, a valid commit SHA, evidence and an explicit pass outcome. A manual checkbox is not independent verification. P1 gaps can be deferred only if feature disabled and release scope approved; P0 gates cannot be bypassed.

#### F01 · Day 1 · P0 — Repository, CI and UI inventory (Foundation)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Both final prototypes mapped to routes and exclusions; no prototype data or inline render overrides.
- [ ] Composer/npm lockfiles, CI and environment setup reproducible.
- [ ] Inventory, threat model and OpenAPI reviewed.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### F02 · Day 1 · P0 — Database infrastructure (Foundation)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] MySQL migrations and rollback on disposable DB; cache, locks, sessions and queues exist once.
- [ ] Database driver tests with no Redis service; job retries and worker restarts.
- [ ] Transaction, constraint and concurrent lock tests.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### F03 · Day 1 · P0 — Shared UI and asset pipeline (Foundation)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Blade components and Vite shared across both panels; no duplicate CSS/JS.
- [ ] Keyboard, mobile, empty/error states and print tested.
- [ ] Bundle budgets and lint/duplication review recorded.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### F04 · Day 1 · P0 — Authentication and sessions (Foundation)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Separate guards, providers, hosts and cookie names; cross-host session rejection.
- [ ] MFA, password reset, verified email, logout and session revocation.
- [ ] Rate limiting, CSRF, recovery codes and sensitive-action reauthentication.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### F05 · Day 1 · P0 — Tenancy and roles (Foundation)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Tenant A/B isolation across routes, nested IDs, exports, files and jobs.
- [ ] Platform and tenant permission matrix; tenant switch and suspension.
- [ ] Composite foreign keys, scoped queries/cache and job context cleanup.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### S02 · Day 2 · P0 — Plans, pricing and entitlements (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Version plan prices, limits and features; existing subscription preserved.
- [ ] Concurrent seat/project/storage limits enforced on server.
- [ ] Trial, active, grace, expired and suspended transitions.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### S01 · Day 2 · P0 — Companies and membership (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Create company, invite owner and sign in on customer host.
- [ ] Edit company, suspend/reactivate and revoke sessions.
- [ ] Company access, search/pagination and audit history.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### S04 · Day 2 · P1 — Company workspace and files (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Company detail, membership, subscription and document tabs.
- [ ] Private document authorization and audit events.
- [ ] Pagination, file validation and restricted downloads.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B06 · Day 2 · P1 — Announcements, team and audit (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Announcements targeting and publication; platform staff roles.
- [ ] Audit logs append-only and redacted; restricted export.
- [ ] No unauthorized role escalation or cross-tenant data exposure.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B07 · Day 2 · P1 — General, email and security settings (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] SMTP test, templates, CAPTCHA, branding/legal and platform configuration.
- [ ] Secrets encrypted, masked, restricted; configuration changes audited.
- [ ] Queue delivery/retry, provider failures, no unsafe settings bypass.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### S03 · Day 2 · P0 — Platform dashboard and renewals (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Company/renewal counters agree with DB; filtered lists.
- [ ] Renewal work and expiry Artisan commands idempotent.
- [ ] Role restrictions and indexed queries.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B01 · Day 3 · P0 — Razorpay checkout and orders (Billing & support)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Server-side plan price, currency and order; test-mode Checkout.
- [ ] Signature, account/mode, captured amount and provider status verified.
- [ ] Callback/webhook race grants exactly one subscription period.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B02 · Day 3 · P0 — SaaS subscriptions and webhooks (Billing & support)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Raw-body signature and unique event ID; durable webhook inbox.
- [ ] Duplicate/out-of-order events and retry/replay safe.
- [ ] Recurring mandate sandbox where approved; failed renewal and expiry.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B03 · Day 3 · P0 — SaaS invoices, payments and refunds (Billing & support)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Platform-only ledger and invoice numbering; no customer project accounting.
- [ ] Partial/full refund and reconciliation with provider; audit.
- [ ] Finance permissions and amount/rounding/duplicate guards.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B05 · Day 3 · P1 — Platform finance reports (Super Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] SaaS-only revenue, unpaid amounts, filters and totals.
- [ ] Export authorization and reconciliation with ledger.
- [ ] Date/timezone, pagination and query budgets.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C02 · Day 3 · P0 — Lead pipeline and status master (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Manual lead creation, table, search, source and pagination; no board.
- [ ] Interested flag, callback priority, custom statuses and history.
- [ ] No conversion before sent/final quotation; invalid transitions rejected.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C03 · Day 3 · P0 — Lead offcanvas and follow-ups (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Call/WhatsApp links, paginated unlimited Q&A and remarks.
- [ ] Follow-up creation, editing and history; ownership enforced.
- [ ] Concurrent edits, validation, escaping and access tests.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C04 · Day 3 · P0 — Public lead intake (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Published form, interested checkbox, domain mapping and validation.
- [ ] Concurrent duplicate submission gives one lead; distinct requests retained.
- [ ] Spam limits, CAPTCHA, consent and attribution; no tenant secrets.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C12 · Day 3 · P1 — Form builder and widget studio (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Multiple forms, fields, preview, design options and published version.
- [ ] Embed/offcanvas, responsive, domain allowlist and per-form Pixel.
- [ ] Old published versions stable; script CSP and unsafe input tests.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C01 · Day 3 · P0 — Dashboard and today’s work (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Lead/client/project/quote metrics accurate; no project payment cards.
- [ ] Follow-ups, reminders and due-date filters.
- [ ] Tenant permissions and query budgets.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C05 · Day 4 · P0 — Categories, groups and rate catalogue (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Categories/subcategories correct; room groups, nested items and ordering.
- [ ] Rate catalogue filtering, reusable groups/templates and rate versions.
- [ ] Tenant isolation, CRUD validation and indexed pagination.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C06 · Day 4 · P0 — BOQ measurement and costing (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Manual, L×W, L×H, L, L×W×H methods and units tested.
- [ ] Decimal rounding, waste, multiplier, material/labour, markup and taxes.
- [ ] Zero/negative/edge quantities, concurrency and immutable versions.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C07 · Day 4 · P0 — BOQ workspace and cost insights (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Lead-linked draft before client exists; add/edit/move/exclude items.
- [ ] Cost summaries, discounts, tax and budget match engine.
- [ ] Query count, large BOQ and mobile/print regression.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C08 · Day 4 · P0 — Quotation and PDF (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Numbering, branding, totals and PDF/print snapshots.
- [ ] Send securely; status/delivery truthful; rejection/revisions and reapproval.
- [ ] Final snapshot immutable; no payment schedule, project invoice or terms.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C09 · Day 5 · P0 — Lead to client and project conversion (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Only accepted sent quote enables conversion; direct API protected.
- [ ] 20 concurrent attempts produce one conversion/project.
- [ ] History, BOQ, quote and client linkage preserved; rollback tested.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C10 · Day 5 · P0 — Clients, projects and documents (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Client/project lists, context and metadata; authorized document actions.
- [ ] Private storage, file size/MIME, malicious content quarantine and download.
- [ ] Cross-tenant access, audit log and deletion/retention.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### C11 · Day 5 · P1 — Workspace settings and branding (Customer Admin)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Project types, pricing/tax, company branding and export.
- [ ] Settings validated and tenant scoped; no project payment terms.
- [ ] Tour and AI optional/disabled until authorized and tested.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### B04 · Day 5 · P0 — Shared support tickets (Billing & support)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Customer raise → platform inbox → reply → close/reopen.
- [ ] Company isolation, assignment, priority/status and unread cursor.
- [ ] Message idempotency, notification failure and browser E2E.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### M01 · Day 5 · P0 — Meta Pixel and Conversions API (Integrations)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Consent gates, per-form dataset mapping and browser/server event ID match.
- [ ] Lead persisted first; CAPI retries and deduplication.
- [ ] Test Events evidence, no raw PII/secrets in URLs/logs; feature flag until approved.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### M02 · Day 5 · P1 — Meta Lead Ads (Integrations)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Webhook challenge/signature and page/form mapping verified.
- [ ] Retrieve lead by external ID; duplicate event creates one lead.
- [ ] Token encryption, revocation, retries and test lead; approval before live.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### M04 · Day 5 · P0 — Notifications, jobs and scheduler (Integrations)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Database queue, outbox, worker restart, backoff and failure tracking.
- [ ] Idempotent scheduled commands and lock contention tests.
- [ ] SMTP sandbox and retry without losing business events; no Redis.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### M03 · Day 6 · P0 — API contract and duplicate requests (Integrations)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] OpenAPI version, authentication, policies, validation and error schema.
- [ ] Idempotency key/payload hash/unique constraints; 409 on conflicting reuse.
- [ ] Rate limits, concurrent requests, API schema and real DB tests.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### A01 · Day 6 · P0 — OWASP security review (Audit & release)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] ASVS matrix, Top 10/API Top 10 and threat model with evidence.
- [ ] Authorized authenticated ZAP scans + manual role/tenant/logic checks.
- [ ] No unresolved critical/high findings; medium exceptions approved.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### A02 · Day 6 · P0 — Static analysis and dependency audit (Audit & release)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Pint, PHPStan/Larastan, ESLint, Stylelint and duplicate review.
- [ ] Composer/npm audits, Semgrep, Gitleaks and lockfiles.
- [ ] Findings fixed or approved, reports and commit captured.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### A03 · Day 6 · P0 — DB indexing and N+1 audit (Audit & release)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] EXPLAIN ANALYZE on realistic disposable MySQL datasets.
- [ ] Eager loading, query budgets, keyset pagination and index review.
- [ ] Lock waits, slow queries and infrastructure table contention measured.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### A04 · Day 7 · P0 — Performance and concurrency (Audit & release)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] k6 smoke, baseline, 200 VU launch and burst; report RPS/p95/p99.
- [ ] Same-key replay and parallel conversion/payment effects remain unique.
- [ ] Soak, resource headroom and queue lag; 1000 VU stretch only if safe.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### A05 · Day 7 · P0 — Backup, restore and deployment (Audit & release)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] Encrypted backups and disposable restore drill; RPO/RTO measured.
- [ ] Nginx public root, TLS, secrets, PHP-FPM and queue/scheduler supervision.
- [ ] Staging smoke, monitoring, rollback and UAT; no live release without gates.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

#### A06 · Day 7 · P0 — Complete test and release evidence (Audit & release)

- [ ] Implementation complete (backend, frontend, authorization, validation, persistence).
- [ ] All ten suites executed, reports linked to exact commit and environment.
- [ ] Provider approvals and production credentials verified or features disabled.
- [ ] Owner sign-off; no missing P0, no false production readiness claim.
- [ ] Record actual passing evidence, commit SHA and owner (or failure/blocker).

### 17.4 Codex handoff and evidence format

Start each session by reading README, the HTML checklist, AGENTS.md, the previous daily checkpoint and the two UI files. Follow the ordered day gates in section 13. Use module IDs in commits and test names. Update `docs/progress.md` and `docs/release/acceptance.md` after each module, including failed or skipped checks. Keep `artifacts/` private/redacted, link relative paths or CI runs, and export sanitized tracker JSON. A suggested evidence record:

```json
{"module":"F04","status":"blocked","commit":"<actual git SHA>","owner":"<reviewer>","environment":"<test configuration>","commands":["<actual executed command>"],"passed":0,"failed":0,"skipped":0,"evidence":"<relative CI artifact path>","blocker":"<reason if not executed>"}
```

The tracker JSON is a manual coordination artifact, not trusted CI attestation. Reconcile it with actual reports for the release commit. If code changes after a pass, reset affected modules/suites and rerun. Day 7 production remains blocked until P0, all ten required test suites, security review, required tooling, provider approvals and owner release gates are satisfied. No live billing or Meta integration until approved; a sandbox staging MVP is not production certification.


## 18. Authoritative Customer Admin V61 reference

Customer visual/workflow reference: `reference-ui/atelier-boq-manager-orange-v61.html`.
It supersedes all earlier Customer Admin references. Super Admin remains
`reference-ui/atelier-boq-super-admin-orange-v4.html`. The seven-day order and
stable module IDs remain unchanged. Prototype API connections and localStorage
are illustrations, never backend implementation or security evidence.

| V61 requirement | Existing module / day | Acceptance extension |
| --- | --- | --- |
| Shared sidebar/header, active client/project context, chips and filter offcanvas, spacing, responsive tables/dialogs | F03 / Day 1 | Reusable components; empty client/project context until authorized records exist; no demo records |
| Lead-first CRM; details tabs for conversations, requirements and activity; call outcome; Site Visits | C02/C03/C01 / Day 3 | Tenant-scoped histories, scheduled visits, policies and indexed filters; no duplicate Site Visits module |
| Attribution: Meta/Facebook/Instagram, Google Ads, WhatsApp, organic; campaign/ad set/ad group/ad/form IDs | C04/C02/C12 / Day 3; M01/M02 / Day 5 | Consent-aware immutable attribution, normalized distinct IDs, dependent filters; absent data stays unknown |
| Prebuilt/custom questionnaires; inline builder inside Call Outcome; secure share URLs | C03/C12/C04 / Day 3 | Versioned templates and lead-specific drafts; random hashed expiring/revocable server tokens, bounded schema, abuse controls; no schema/PII in URL fragments |
| Lead Forms use normal published widget URLs | C12/C04 / Day 3 | Hosted URL and iframe/embed; no WordPress shortcode dependency |
| Connect Meta Page, discover Instant Forms, synchronize selected Form IDs, webhook import/deduplication | M02 / Day 5 | Encrypted server tokens; verified signatures; trusted Page/Form ownership; new forms disabled by default; durable inbox and unique external lead identity |
| BOQ and quotation; conversion only after explicit final approval | C05–C08 / Day 4; C09 / Day 5 | Server-enforced sent/final gate, immutable versions, transactional conversion |
| Client/project documents | C10 / Day 5 | Private quarantine/storage, MIME/size controls, tenant-scoped authorized downloads |

Dynamic dependent filters use draft state: child options reset when a parent
changes; Cancel/Escape discards the draft; Apply commits once. Backend query
allowlists, tenant scoping and pagination remain authoritative. Filter buttons
align right; tables own horizontal overflow. V61 spacing uses 20px desktop gaps,
16px mobile gaps and 24px bottom padding, with print-specific overrides.

Removed budget estimates, customer invoices, project payments/installments,
terms/exclusions and Kanban remain excluded. Platform SaaS billing is retained.
Meta, questionnaires, site visits, CRM and BOQ are not activated during Day 1.

## 19. Permanent project documentation

- [RULES.md](RULES.md): coding/security, MCP use, part/day testing and evidence rules.
- [MEMORY.md](MEMORY.md): concise checkpoint/decisions/blockers; never secrets.
- [TASKS.md](TASKS.md): one-part execution, dependencies, next eligible part and day gates.
- [PRD.md](PRD.md): both-panel feature inventory and unchanged acceptance index.
- [ARCHITECTURE.md](ARCHITECTURE.md): implemented foundation separately from planned modules.
- [DESIGN.md](DESIGN.md): exact reference tokens/layouts/components and targeted static UI follow-ups.

The existing JSON remains authoritative for verified module completion. Existing
checklist catalog/state and historical reports must be preserved. Original setup
examples are for initial provisioning only, not instructions to reinstall, reset
a database or generate a new key when resuming this checkpoint. Full day-assessment
jobs use the new cadence. CI now selects full browser checks only through explicit
day_close dispatch; ATELIER_REPORT_DIR routes future evidence to a new part path.
Historical Day 1 verification/sync helpers remain Day 1-specific.

### D2-A implementation checkpoint — 28 November 2026

Platform plan catalogue: `http://admin.atelier.test:8000/plans`. Owner creates
plan drafts, exact INR monthly/yearly price versions, publishes or archives;
finance/operations can read. Metadata changes also create snapshots. Existing
published prices/history remain unchanged. Entitlements and subscription states
are D2-B, not activated here. [Day 2 evidence](docs/day-02.md) records actual checks
and deferred browser and then-required Strix verification. Existing database, local
credentials, Day 1 reports and port-8000 server are preserved.

### Faster local start after the loading correction

From CMD at the outer project, use `start.cmd` after stopping the previous server
with Ctrl+C. It enables bundled OPcache with per-request source timestamp checks
and caches only hashed public build assets. Authenticated pages stay no-store;
credentials and data are unchanged. See docs/day-02.md for measured results.


### Complete frontend presentation previews

All customer V61 and platform V4 screen families have authenticated presentation routes under `/ui/{screen}`. Start at `http://app.atelier.test:8000/ui/dashboard` or `http://admin.atelier.test:8000/ui/dashboard`. Frontend-only sections carry **UI preview · Backend pending** chips and cannot save business records. Backend delivery/completion remains on the original roadmap. The source-linked UI inventory and tests are in docs/day-02.md.


### Verified D2-B checkpoint

S02 plan entitlements/subscription lifecycle now use real MySQL-backed services.
Platform /plans and /subscriptions are working; future /ui sections explicitly
show **UI preview · Backend pending** chips. See docs/day-02.md and
artifacts/test-reports/day-02/part-b/verification.json for actual tests, limits and source 9807b42.
No public paid activation/provider adapter; Day 3 and the full Day 2 gate remain
pending. Next eligible part is D2-C on a later Continue. Existing data, local
credentials and server were preserved.


### Day 2 local checkpoint

Companies, owner invitations, private documents, announcements, platform staff,
audit, settings and renewal work are implemented and locally verified. Use
`/companies` and `/renewals` on the Super Admin host. The queue worker handles
`notifications,documents` and the scheduler refreshes expiry and renewal work.
See [Day 2 verification](docs/day-02.md) and the [Day 2 security remediation evidence](artifacts/test-reports/day-02/security/remediation/summary.md).
