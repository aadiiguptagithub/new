# Atelier BOQ technical architecture

As inspected 28 November 2026. [PRD.md](PRD.md) is product scope;
[DESIGN.md](DESIGN.md) is UI authority; [RULES.md](RULES.md) governs changes.
This file separates implemented mechanisms from planned domain architecture.
Do not create planned directories/tables merely to make this diagram appear true.

## Implemented checkpoint

Application source `42d2ab49b3a3640f6b7362b69f9e3ffeb5b8cee2`; evidence checkpoint
`e499223`. F01–F05 are recorded passed in [module progress](docs/module-status.json).
[Day 1 evidence](artifacts/test-reports/day-01/v61-verification.json) records 40
Pest tests/361 assertions, 5 Chromium tests, a separate checklist import test,
domain line coverage 90.57% and tenant authorization 95.83%. These are historical
results; no application test or scan was rerun for this documentation-only change.
Whole-app coverage was 68.35%; separate queue/browser processes were not merged.

One outer Git repository, one Laravel modular monolith in `laravel/`, one shared
MySQL schema per environment and independently protected platform/customer hosts.
Locked packages include Laravel 13.44.1/Fortify 1.44.0; recorded environment is PHP
8.4.28, Composer 2.8.4, MySQL 8.4.13.1, Node 24.18.0/npm 11.16.0. Inspect current
lockfiles/installed versions before modifying APIs; do not infer new compatibility
from this historical snapshot. Sanctum, billing/Meta modules and Sentry integration
are not implemented by the foundation.

```mermaid
flowchart LR
    P[Exact platform host] --> H[HostBoundary before sessions]
    W[Exact customer host] --> H
    H --> A[Separate guards and encrypted host-only sessions]
    A --> V[Verified email and MFA]
    V --> T[Active workspace membership when required]
    T --> G[Gates and membership policy]
    G --> D[Domain actions and MySQL constraints]
    D --> Q[Database queue]
    Q --> J[Tenant job context restored and cleared]
    Q --> M[Encrypted auth notifications to local Mailpit]
```

## Existing directory and execution structure

| Path | Actual responsibility |
| --- | --- |
| `laravel/app/Domain/Identity` | Panel/permission enums, account/platform models, authenticate/MFA/reset/revoke/audit actions and queued notifications |
| `laravel/app/Domain/Tenancy` | Tenant/membership models, fail-closed context/model, actor membership directory, tenant queue middleware/cache job |
| `laravel/app/Domain/Platform/Jobs` | Infrastructure probe used by actual queue/retry tests, not a platform dashboard service |
| `laravel/app/Http` | Exact panel resolver, host/auth/verified/MFA/recent-confirmation/tenant middleware, auth/workspace controllers and login request |
| `laravel/app/Policies` | Membership policy; future business policies are not present yet |
| `laravel/app/Infrastructure` | Panel-aware database session handler |
| `laravel/app/Providers` | Gate/policy registration, scoped tenant context, session driver, view data and database rate limits |
| `laravel/app/Console/Commands` | Health/pruning/lock probes, secure owner/local fixtures and testing-only browser fixtures |
| `laravel/bootstrap/app.php` | Middleware aliases/order, route registration and JSON exception negotiation |
| `laravel/routes` | `web.php` exact hosts, shared `auth.php`, `platform.php`, `workspace.php`, scheduled `console.php` |
| `laravel/config` | Auth/session/cache/database/queue/tenancy/Fortify and framework configuration |
| `laravel/database` | Seven existing migrations plus factories/seeders; no business table scaffolding |
| `laravel/resources` | Blade layouts/auth/workspace/platform/components; token/base/component/print CSS; small app/filter ES modules |
| `laravel/tests` | Unit, Feature, Api, Database, Console, Architecture, Security; Playwright under lowercase `tests/browser` |
| `tools/` | Existing environment installers/start scripts, reference inspection and historical Day 1 verification/report helpers |
| `docs/`, `artifacts/test-reports/` | Canonical module state, API/threat model/checkpoints and sanitized evidence |
| `.github/workflows/ci.yml` | Pinned-action foundation CI configuration; remote execution remains unverified |

The current app uses root `/` per panel as foundation home. `/workspace`, business
route examples in inventory and future API families are planned, not existing
routes. A disabled menu entry does not register a business endpoint.

## Implemented MySQL architecture and indexes

MySQL 8.4/InnoDB/utf8mb4 and UTC. The existing local instance is loopback 3307;
`atelier_local` and disposable `atelier_test` use separate limited users. Runtime
secrets stay in ignored private files outside `public/`. This run issues no DB
commands and does not start/restart services or alter either schema.

| Existing table(s) | Constraints/indexes and purpose |
| --- | --- |
| `users`, `platform_users` | Internal bigint IDs; unique opaque `public_id` and normalized email per provider; active/security version; encrypted MFA secret/recovery and last accepted TOTP step |
| `password_reset_tokens`, `platform_password_reset_tokens` | Separate email-keyed hashed token stores; 30-minute expiry through separate brokers |
| `tenants` | Unique public ID/slug, status and `(status,created_at,id)` index |
| `memberships` | FK tenant/user with restricted delete; unique `(tenant_id,user_id)`, `(tenant_id,id)` and public ID; indexes `(user_id,tenant_id)` and `(tenant_id,role,status)` |
| `sessions` | ID PK, user/activity indexes, panel/user index; nullable tenant/membership pair with composite FK to memberships and CHECK restricting non-null pairs to workspace panel |
| `cache`, `cache_locks` | Key PK, expiry indexes; atomic locks retain owner token and protect live locks from pruning |
| `jobs`, `job_batches`, `failed_jobs` | Durable database work, queue index, UUID uniqueness and failed-job connection/queue/date index |
| `security_events` | Foundation actor type/ID/action/time and actor/time index; not the future complete business audit log |
| `infrastructure_probes` | Unique run ID and timestamps for actual transaction/worker-retry tests |

The latest migration adds/backfills membership public IDs and composite session
references. Do not replay it by resetting existing data. Future changes use
reviewed additive migrations and bounded backfills; rollback acceptance belongs
only on a confirmed disposable test database.

## Implemented authentication and tenant boundaries

| Boundary | Mechanism |
| --- | --- |
| Platform | `admin.atelier.test`, guard `platform`, provider/broker `platform_users`, cookie `atelier_platform_session` |
| Customer | `app.atelier.test`, guard `web`, provider/broker `users`, cookie `atelier_workspace_session` |
| Public | `forms.atelier.test` reserved for later public forms; no panel login route |
| Sessions | Database/encrypted/host-only/HttpOnly/SameSite; platform idle 20min/absolute 8h, customer idle 60min/absolute 24h; Secure required with production HTTPS |
| MFA | Fortify enrollment/TOTP, step replay denial and transactional one-use recovery; platform/owner mandatory; recent password+second factor for sensitive actions |
| Revocation | Security version + database session deletion after password reset/role/status/security changes; logout invalidates session and CSRF |
| HTTP headers | Self-only CSP, no-store/private, anti-framing/nosniff/referrer protections; HSTS on secure requests |

HostBoundary selects panel before session/auth resolution and restores mutable
configuration/guards in finally. Tenant resolution checks active actor membership
and tenant, not caller `tenant_id`. TenantModel qualifies its global scope and
rejects cross-context save/delete. Missing context fails closed. MembershipPolicy
adds ownership/status checks; registered permission Gates add role checks.
The explicit AvailableMemberships identity directory returns only the actor's
active companies; it is not a general unscoped business-data bypass.

## Implemented API, frontend and background processing

`GET /api/v1/context` and `GET /api/v1/memberships/{publicId}` use verified
session/MFA/tenant authorization on the customer host. Safe JSON responses omit
internal identity details. Foreign IDs return 404; peer policy denial is 403;
unauthenticated API calls are 401. [OpenAPI](docs/openapi.yaml) describes current
foundation contracts. Panel auth uses Blade forms with CSRF and named routes.

Blade receives authorized view data from controllers/composers, not DB calls in
templates. Vite builds hashed assets; Outfit WOFF2 comes from the installed
self-hosted font package. CSS is token/base/component/print; JS has delegated
dialog/submit behavior and scoped chip filters. `data-panel` supports actual
panel-specific styling without duplicating a frontend. Current static parity
follow-ups are documented in DESIGN/TASKS; there is no generic-dashboard replacement.

Active cache, locks, rate limits, sessions and queues use MySQL. Queue retry_after
is 150s; worker/job timeout must remain lower. Auth notifications are encrypted
and queued after commit. Local Mailpit 1.34.0 is a loopback sink (SMTP 1025/UI
8025), not production email delivery. TenantJobContext validates active membership
and always clears context; RefreshMembershipCache uses environment/tenant keys
and short TTL. Cached role summaries are presentation, never authorization.
Role/status model updates revoke sessions and invalidate cache after commit;
future writes must use actions/models, not bulk updates bypassing hooks.
Scheduler already runs bounded infrastructure and failed-job/batch pruning.
Historical retry/lock tests used real independent MySQL worker processes.

## Planned domain relationships and API architecture

| Domain / dependency | Assigned delivery and planned design |
| --- | --- |
| Entitlements → Platform | S02 then S01/S04/B06/B07/S03, Day 2: plan versions/limits/state, company provisioning/invites/access/documents, staff/settings, real dashboard |
| Billing → Entitlements | B01/B02/B03/B05, Day 3: server-price intents, verified provider orders/capture, immutable ledger/invoices/refunds and reconciliation |
| Leads + Forms | C02/C03/C04/C12/C01, Day 3: tenant lead/status/history, visits/questions/follow-ups, published schema, intake/attribution/widgets and accurate work counts |
| Boq → Quotations | C05–C08, Day 4: taxonomy/rates/templates, decimal calculations, immutable versions/snapshots, safe PDF/send/final approval |
| Leads + final Quotations → Clients/Projects | C09/C10, Day 5: one locked conversion, retained histories, confirmed context and private documents |
| Workspace settings / Support | C11/B04, Day 5: validated tenant branding/types; one cross-panel ticket service with participant read cursors/internal-note permissions |
| Marketing / Notifications | M01/M02/M04, Day 5: consented Pixel/CAPI, Page/Form-owned imports, durable outbox, scheduler and provider retries |
| API/security/audit | M03/A01/A02/A03, Day 6: complete OpenAPI/abilities/contracts/idempotency audit, OWASP/SAST/DAST and measured SQL/query budgets |
| Load / recovery / release | A04/A05/A06, Day 7: isolated load data, actual capacity/restore, staging rollout and complete evidence |

Add directories/classes only when their part is executed. Use FormRequests,
Policies, Resources, typed actions/DTOs and named versioned REST routes as needed.
Keep separate panel route groups around shared domain services. Sanctum is only
for a genuine scoped token need; do not add JWT/browser-storage auth. Public form
IDs resolve server-owned published schemas; never accept tenant/role/provider
ownership from request data. API filter/sort/page limits and error schema are
contract-tested. Support polling is initially visible-page polling, not Redis/Reverb.

## Planned durable correctness and integrations

Future tenant-owned parent/child relationships require `(tenant_id,id)` parent
uniqueness and composite FKs, including nested documents/BOQs/history. Use explicit
ownership references rather than unchecked polymorphic IDs. Index actual list,
status/date/source/contact/provider queries with stable tie-break IDs. Bound page
sizes to 100, select necessary fields and eager-load; compare query budgets on 1
and 50 rows and EXPLAIN realistic disposable datasets. Avoid redundant indexes.

All non-repeatable operations require database-scoped key/hash claims, payload
conflict 409, original safe response for valid retry and independent business
uniqueness. Finalization/conversion/counters use short transactions/row locks and
optimistic versions; never make provider calls under business locks. A transactional
outbox is planned for critical delivery. Current afterCommit notifications alone
are not a complete crash-safe outbox. Twenty duplicate/concurrent attempts must
produce one required effect. Cache/unique-job locks only supplement constraints.

Razorpay: raw-body webhook HMAC, account/mode/event uniqueness, durable inbox before
2xx, queue/reconcile out-of-order events and verify captured amount/currency/plan.
No live funds in tests; settled amounts are not editable UI fields. Meta: pin a
supported Graph version when implementing; verify challenge/raw-body signature,
authorized Page/Form mapping and selected form sync; encrypt server-only tokens;
deduplicate external lead identity. Pixel/CAPI share stable permitted event IDs
after lead commit and consent; imported Instant Forms are not fake website events.
Do not invent provider approvals, SDK compatibility or API versions in advance.

Questionnaire URLs require hashed random expiring/revocable tokens and server
schema/answers; widget URLs are ordinary hosted URLs. Document storage uses private
tenant prefixes, validation/quarantine/scanning, authorized safe preview/download
and quotas. Scanner unavailable means uploads stay unavailable/quarantined; no
pretend clean status. Provider failures never lose committed business records.

## Security, performance, deployment and observability

Implemented local security evidence is not a production certification. Planned
staging uses Nginx `public/` root, TLS/PHP-FPM/OPcache, least-privilege DB/private
storage, immutable releases and reviewed expand/contract migrations. Native queue
workers and scheduler need supervision, bounded retries, failure alerts and
separate critical/slow pools. Queue monitoring must be policy-protected. Never
run key generation, recreate .env, destructive migration or reset on an existing
environment as an automatic startup step.

Performance targets and staging hardware assumptions remain those in README
section 12. Record dataset, VUs/RPS/p95/p99, SQL/lock waits, cache/session/queue
overhead, resource headroom and data invariants. No claim of 1,000-user capacity.
Keep encrypted/offsite backups and measure restore RPO/RTO on a disposable target.
Production deployment requires owner and applicable provider/security approval.

Sentry MCP is not available in this session and no Sentry package/instrumentation
was found in the inspected application manifests. Diagnostics/slow-query traces
have not been reviewed through Sentry. Future monitoring must scrub auth headers,
cookies, tokens, OTPs, request bodies/customer PII and attachment data, bound
retention/sampling and restrict access. This is planned integration, not a working
connection. Context7 and Sentry availability and blockers are recorded in TASKS and
MEMORY. Full browser, passive security and independent code-review checks follow
the [day-close verification workflow](docs/security-verification.md).

## Implemented D2-A catalogue boundary

Entitlements/Plan and PlanVersion now store globally owned platform catalogue
records, not tenant customer data. PlanPolicy accepts active platform identities:
owner writes; owner/finance/operations read. Exact platform host, existing separate
session/verification/MFA and recent confirmation apply to web and versioned JSON
routes. Policies execute before opaque-ID lookup.

ManagePlanCatalogue owns append-only price snapshots and publication/archive
transactions. RunPlanMutation locks and reauthorizes the current actor, then the
plan, checks optimistic revision and records a hashed actor/environment/operation
key plus canonical payload and safe response for 72-hour replay. Independent
unique plan codes and (plan_id,version) constraints supplement idempotency.
Monthly/yearly amounts are exact integer minor units; only INR is currently
supported. A new draft never changes published_version_id until explicit publish.
Composite FKs prevent cross-plan version pointers; MySQL CHECKs bound prices and
publication state. Versions reject Eloquent update/delete; no raw-SQL immutability
trigger is claimed. No subscription references or counters exist until D2-B.

Platform forms reuse Blade drawer/price/CSRF/request-key controls. New UI uses
scoped panel CSS variants and native dialogs with scrollable bodies/pinned
actions. Full visual/keyboard/browser acceptance remains at D2-GATE. Report paths
are separate from historical Day 1. See docs/day-02.md for measured verification.


UI presentation catalogue (`859c6b6`): config/ui.php contains screen metadata only. UiCatalogue projects explicit role-based navigation; PreviewController runs behind existing panel/MFA/tenant middleware. Read-only /ui/{screen} views never load mock business records or accept mutations. Shared Blade layouts/components and modular preview.js implement in-memory visual controls only. No localStorage business data/provider connections. Future routes/policies/actions remain on assigned backend days.

## S02 entitlement boundary (D2-B)

Plan versions also snapshot seat/project/storage limits and the Meta feature flag.
Storage uses integer bytes; decimal GB inputs convert exactly without floats.
An existing active company can receive one owner-authorized trial against a
published version. Existing active memberships consume seats. Trials expire
without paid grace; verified paid periods progress active → grace → expired.
Suspension preserves the underlying state and never extends dates on resume.

ManageQuota locks company, subscription and usage in a consistent order on MySQL.
Claims use tenant/resource/reference uniqueness, immutable assigned-version limits
and positive integer amounts. Replay returns one result; release decrements once.
Future membership/project/document actions must reserve/release inside their own
business transaction; a read snapshot is never permission to write. No public
quota-mutation endpoint or future business module is implemented in D2-B.

Paid activation accepts only the internal VerifiedSubscriptionPeriod port. No
production adapter exists until Day 3 verifies provider capture, account/mode,
ownership, order amount/currency and period. Typed-port tests are not provider
certification. A hashed global verification reference deduplicates period grants;
changed payloads, overlaps, gaps and suspension bypasses are rejected. Public
platform requests can only start trials, suspend or resume. Exact hosts, distinct
guards, recent confirmation, CSRF, policies and existing idempotency/rate limits
remain in force. Subscription events have tenant composite foreign keys.

The every-minute subscriptions:refresh command persists due transitions once;
request-time effective-state checks deny expired access even before it runs.
Production scheduler/service deployment remains outside this local checkpoint.

## Day 2 company onboarding and platform operations

Company profile writes use a revision, a platform idempotency key and a company
row lock. Owner invitations bind one intended role, account panel and recipient
to a company. The database stores a digest and expiry. The encrypted notification
carries the setup link, and its fragment keeps the token out of URL requests.
Acceptance checks the digest under lock and creates a verified identity. The
existing login flow still requires MFA. An existing workspace identity must pass
its own authentication before it can use an invite. Role and suspension changes
invalidate the relevant sessions, and tenant resolution also checks company status.

Company uploads use a private disk and generated paths. The upload reserves storage
inside the same database transaction as the document record. The documents queue
checks integrity and invokes the configured ClamAV executable with official
definitions. A download needs a clean scan state, matching tenant/document IDs,
matching file digest and platform owner policy. Scanner errors leave the file in
quarantine. Neither the filename supplied by the uploader nor the storage path
is used as a download URL.

Workspace notices select only published items for the verified tenant within the
saved dates. The platform audit stream uses explicit state transitions and field
names. It exposes no mutation endpoint. Platform settings encrypt stored values,
omit secrets from rendered data and restrict test SMTP to approved hosts. The
test job delivers to the owner's own verified email and tracks success or terminal
failure. Gateway and CAPTCHA credentials are stored for their roadmap integrations.

The platform dashboard derives metrics from MySQL within the existing role policies.
The renewal command uses a compound subscription/period key and resolves outdated
work. The indexed directory bounds both date filters and page size. The final
local and external assessment states are recorded separately in docs/day-02.md.
