# Atelier BOQ product requirements

Updated 28 November 2026, Asia/Calcutta. This document describes the product, not
a claim that all screens are implemented. README section 13 controls module/day
order; its acceptance criteria and the existing checklist remain binding.
[TASKS.md](TASKS.md) tracks parts; [docs/module-status.json](docs/module-status.json)
is authoritative for verified module completion.

## Objectives and business model

Deliver one multi-tenant SaaS for interior-work enquiries, follow-ups, site visits,
BOQ measurement/costing and quotations. Keep enquiries lead-owned until a sent
quotation is explicitly accepted/finalized. Preserve commercial history when the
lead becomes a client and confirmed project. Reduce duplicate entry, missed
follow-ups, inconsistent costing and unaudited changes.

The platform sells versioned subscription plans and entitlements to companies.
Trial, active, grace/past-due, expired, cancelled and suspended behavior must be
explicit. Manual renewals and approved recurring mandates use Razorpay hosted
checkout. Platform SaaS billing is separate from customer project work. No browser
callback alone grants subscription access; verified server-side settlement does.

## Scope and authoritative references

| Panel | Authority | Users and isolation |
| --- | --- | --- |
| Customer Admin | [Customer V61](reference-ui/atelier-boq-manager-orange-v61.html) | Company owner/staff; only authorized selected tenant |
| Super Admin | [Super Admin V4](reference-ui/atelier-boq-super-admin-orange-v4.html) | Authorized platform staff; explicit least-privilege actions |
| Public forms | V61 form/widget/questionnaire workflows | Published safe schema; no authenticated panel or provider secrets |

Both files contain historical render overrides, demo records and simulated API
flows. Final active workflows plus README exclusions are authoritative, not every
older function or label still present in their source. No reference HTML may be
edited without explicit permission. [DESIGN.md](DESIGN.md) specifies their visual
system; [docs/v61-reference-diff.json](docs/v61-reference-diff.json) records V40→V61
script/style differences.

Implemented now: F01–F05 foundation, separate panel authentication, shared UI,
membership/context endpoints, tenant safeguards and database infrastructure.
Customer business screens, platform company/plan administration and provider
integrations are planned for their existing days. Disabled future navigation is
not evidence of a completed business module.

## Users and permissions

| User | Required permissions and restrictions |
| --- | --- |
| Platform Owner | Platform companies/plans/team/settings/finance/support; sensitive actions require recent password/MFA confirmation |
| Platform Support | Authorized/assigned shared tickets; no refunds, finance or arbitrary private project browsing |
| Platform Finance | SaaS invoices/payments/refunds/reconciliation/reports; no blanket project file access |
| Platform Operations | Company operations and renewal work; no implicit finance/team privileges |
| Company Owner | Own company/team/entitlements, CRM, BOQ, quotations, projects/files and support; mandatory MFA |
| Manager | Assigned CRM/BOQ/workspace operations; no implicit company ownership or platform access |
| Estimator | BOQ/catalogue/quotation responsibilities and authorized reads |
| Sales | Leads, conversations/follow-ups and authorized reads |
| Viewer | Authorized read-only workspace data; no mutations |
| Public visitor | Published form/questionnaire submission only; rate limits and consent apply |

The implemented permission enum currently grants a small foundation matrix;
future document, refund, plan, invitation and support policies must add explicit
resource/action permissions with negative tests. A planned capability in this
table is not an already registered Gate. Unknown/inactive roles deny access.
Opaque public IDs never replace object-level authorization.

## Customer Admin feature inventory

| Area | Complete required capability | Existing modules / day |
| --- | --- | --- |
| Shell and context | Sidebar groups, header/breadcrumb, account actions, authorized workspace switch, active client/project indicator, responsive tables/forms/dialogs, reusable filters and empty/error states | F03–F05 / 1; client/project data C10 / 5 |
| Dashboard / Today's Work | Accurate lead/client/project/final quote metrics, recent enquiries, callback priority, due follow-ups, reminders/tasks and date filters; no invented revenue/payment cards | C01 / 3 |
| Lead directory | Manual creation; list-only search/filter/pagination; service/property/contact/source/priority/interested flag; custom status master with immutable transition history; safe export | C02 / 3 |
| Lead detail | Contact/profile/requirements, conversations and paginated Q&A/remarks, call history, follow-ups, site visits, commercial BOQ/quotation links and activity timeline | C03 / 3; commercial actions C07/C08 / 4 |
| Call outcome | Call/WhatsApp links, outcome-specific notes, callback date/time, site-visit request and questionnaire selection; save truthful outcome/activity without assuming a call/message was delivered | C03 / 3 |
| Site Visits | Directory, lead/contact/date/time/location/notes/status, search and dependent chips, schedule/edit/cancel/complete with lead activity and permissions | C03/C01 / 3 |
| Questionnaires | Prebuilt and custom versioned templates, supported question/answer types/options/required flags, inline builder within Call Outcome, preview, internal feedback, issue/copy secure response URL, answer capture and safe export | C03/C12/C04 / 3 |
| Attribution | Meta/Facebook/Instagram, Google Ads, WhatsApp, organic website and other valid sources; campaign, Ad Set, Ad Group, Ad ID, Form ID and Page/external lead IDs where supplied; UTM/click IDs/landing/referrer/consent | C02/C04/C12 / 3; M01/M02 / 5 |
| Filters | Draft chip offcanvas, parent-dependent available options, reset invalid children, clear/cancel/Escape/apply, active count and bounded server allowlists; right-aligned toolbar | F03 / 1, reused by C02/C03/C12 and other relevant screens |
| Lead Forms | Multiple forms, field validation/ordering/types, service/interested/consent settings, domain allowlist, publish immutable version, live safe preview, directory status/count/actions and normal Widget URL | C04/C12 / 3 |
| Widget studio | Hosted URL, isolated iframe/async embed, per-form visual options/accent/font/layout/button/success states, desktop/mobile preview and approved per-form Pixel configuration; no WordPress shortcode dependency | C12 / 3; live tracking M01 / 5 |
| Taxonomy/catalogue | Categories/subcategories/trades, units, specifications, material/labour/markup rates, indexed filters and version history | C05 / 4 |
| Templates and groups | Reusable whole-scope/room/work-group BOQ templates, nested groups, ordering, duplication, scope picker and authorized apply-to-room/workflow | C05 / 4 |
| Measurement and costing | Universal manual quantities and controlled advanced takeoff formulas; L×W/L×H/L/L×W×H, custom units, multiple rows, multiplier, wastage and optional billable wastage, material/labour/markup, decimal totals | C06 / 4 |
| BOQ workspace | Lead-owned draft before client/project, room/group/item editing/moving/excluding, selected versions/revisions, cost breakdown, category/room insights, budget targets, discounts/taxes/additional charges and exports | C07 / 4 |
| Quotations | Numbering/company branding/address, source BOQ version, saved immutable quotation, PDF/print, email or secure share, truthful send/delivery state, rejection/revision/reapproval and final acceptance | C08 / 4 |
| Conversion | Explicit final accepted sent quotation gate; link/create client and create one confirmed project atomically; retain all lead/requirements/BOQ/quote histories; open linked work | C09 / 5 |
| Clients and projects | Search/list/detail, profile/location/contact metadata, linked enquiries/projects, client/project switch and authorized context, BOQ/quote/version links | C10 / 5 |
| Client/project documents | Categories, optional project link, remarks, private upload/quarantine/scan, preview where safe, authorized view/download/archive/delete, audit and retention | C10 / 5 |
| Workspace settings | Project/property types, identity, pricing/tax/company details, branding and approved design settings/export; platform-approved email/CAPTCHA options only | C11 / 5 |
| Support/help | Shared ticket list/detail/conversation, create/reply/close/reopen, priority/status/assignment/unread, authorized attachments; useful help/workflow guidance | B04 / 5 |
| Marketing connections | Separate Pixel/CAPI versus Instant Form imports; connect authorized Meta Page, discover forms automatically, choose Form IDs, show real sync/connection/error state and safe retry/backfill | M01/M02 / 5 |
| Optional assistance | Tours/video guides/AI setup or copilot only if approved; disabled by default, server-owned credentials, read-only or explicitly confirmed audited mutations | C11 optional / 5; P2 remains deferred |

## Super Admin feature inventory

| Area | Required capability | Existing modules / day |
| --- | --- | --- |
| Overview | Company/subscription/renewal/work counters, KPI cards, relevant activity and real filtered lists | S03 / 2 |
| Plans | Plan code/name, versioned prices/currency/cycles/features/limits, safe publication/archive and existing subscription snapshots | S02 / 2 |
| Companies | Search/filter/pagination, create/edit company and owner invitation, status/suspend/reactivate, membership access and scoped audit | S01 / 2 |
| Company workspace | Overview, documents, access/memberships, subscription/billing links and company support tabs; private downloads and audited actions | S04 / 2; billing B01–B03 / 3, support B04 / 5 |
| Access management | Issue expiring single-use setup/invite links and revoke access; replace prototype generated-password/copy-credential drawers with secure server flows | S01/S04 / 2 |
| Subscriptions / renewals | Trial/active/grace/expiry/suspension state, plan/cycle/version, dates, manual trial activation until billing verified and idempotent renewal work queue | S02/S01/S03 / 2; B02 / 3 |
| SaaS invoices | Immutable numbering/tax/party/amount snapshots, status, detail/print/PDF and audited cancellation rules | B03 / 3 |
| SaaS payments/refunds | Captured payment records, safe verified manual/provider reconciliation, partial/full refunds, permissions and immutable audit | B03 / 3 |
| Finance reports | SaaS revenue/unpaid/payment/refund totals, time/cycle filters, pagination and restricted CSV export matching ledger | B05 / 3 |
| Shared support | All authorized company tickets, assignments, conversations/internal notes, reply, priority/status/unread and audit | B04 / 5 |
| Announcements | Draft/publish/expiry/targeting, authorized tenant audience and consistent delivery/read surfaces | B06 / 2 |
| Platform team | Owner/Support/Finance/Operations invitations, least-privilege role changes, revocation and MFA | B06 / 2 |
| Audit | Append-only actor/action/target/time/request context, redacted diffs, search/pagination and restricted export | B06 / 2; audit integrated across all mutations |
| General/brand/legal settings | Platform/company identity, appearance/legal content and validated platform defaults | B07 / 2 |
| Mail/templates/security | Central SMTP/provider test and queued delivery, email templates, CAPTCHA/security policy, encrypted/masked credentials and recent confirmation | B07 / 2 |
| Gateway settings | Authorized encrypted test/live Razorpay credentials, webhook configuration and mode; no live activation without approval | B07 configuration / 2; functional integration B01–B03 / 3 |
| Backup/restore and monitoring | Settings/status surface cannot pretend a backup succeeded; actual encrypted backup, disposable restore, operational metrics/runbooks and restricted controls | B07 surface / 2; A05 execution / 7 |

Company billing/support tabs depend on their existing later-day modules. Before
those modules exist, use a truthful unavailable state; do not move their delivery
into Day 2 or copy the prototype's editable fake financial records.

## Required journeys and state invariants

1. Platform owner versions a plan → creates company/trial → invites owner → owner
   verifies email/sets password/MFA → signs in on customer host with active membership.
2. Manual/widget/verified Meta intake creates a lead with source and consent →
   status/interested priority → conversation/call outcome → follow-up/site visit →
   optional questionnaire issued and answered → activity remains tenant-owned.
3. Lead requirements → lead-owned BOQ draft → decimal server calculation → saved
   version → sent quotation → explicit final/accepted status → conversion. Lost,
   rejected, draft or revised/unapproved quotation cannot authorize conversion.
4. Conversion locks lead/final quote, enforces one conversion, creates/links client
   and confirmed project once. Twenty concurrent attempts must converge safely.
5. Public questionnaire links use random hashed, expiring/revocable server tokens
   with bounded schema and response authorization. No answers/schema/PII in URL
   fragments; no localStorage transport. Cross-tenant replay fails.
6. Widget submission validates published form/origin/consent/CAPTCHA/quota and
   idempotency. A committed lead gets a stable conversion event ID. Failed tracking
   never loses a committed lead; separate legitimate enquiries remain separate.
7. Pixel and CAPI reuse the same permitted event name/ID/dataset after commit.
   Instant Form imports instead verify signed webhook and Page/Form ownership,
   retrieve lead by external ID, deduplicate and retain actual attribution.
8. SaaS checkout uses server plan/version/amount/account/mode. Signed callback,
   provider fetch and durable signed webhook converge on one captured payment and
   one entitlement period; timeout/duplicate/out-of-order/refund paths are audited.
9. Customer raises ticket → same database thread in platform inbox → assigned
   agent replies → customer reads/replies → close/reopen. Internal notes are not
   exposed to tenants; read cursors are per participant; mail outage loses no thread.
10. Documents enter private quarantine → validation/scanner → authorized release.
    Denied/foreign IDs, malicious MIME, unsafe preview and expired links cannot
    expose files. Storage quotas are enforced under concurrency.

## Functional and non-functional acceptance

- Each feature includes schema/indexes, validation, policy, transaction/action,
  safe UI/API, tests and actual evidence. Every sensitive resource has A/B tenant
  and role denial tests; context missing/suspended/changed must fail closed.
- All non-repeatable operations use scoped durable request/business uniqueness,
  payload-hash conflict detection and safe retries. Cache is never the authority.
- Bound page sizes (maximum 100), filters/payload sizes and exports; prevent N+1.
  Initial list-query budget ≤10 excluding documented infrastructure overhead;
  validate against 1 and 50 rows and realistic MySQL query plans.
- Self-hosted Outfit, minimum 12px, keyboard/focus/labels/status text, responsive
  tables/drawers and desktop/tablet/mobile/print evidence. App-owned gzip budgets:
  JS ≤100 KB and CSS ≤60 KB. Preserve dynamic classes and accessibility corrections.
- MySQL cache/locks/rate limits/sessions/queues; no Redis/Horizon/Predis/PhpRedis.
  Encrypted private storage/backups and provider credentials; no PII/secrets in
  browser databases, public URLs, reports, logs or monitoring payloads.
- Proposed staging targets, not measured promises: 200 VUs; read p95 ≤300ms,
  ordinary write p95 ≤500ms, p99 ≤1.5s, unexpected errors <0.5%, queue p95 ≤30s,
  burst backlog drain ≤5min. Zero unauthorized effects, duplicate business effects
  or accepted-data loss. Hardware/dataset/RPS/headroom must accompany evidence.
- Coverage targets: domain ≥80%; billing, tenant authorization and conversion
  ≥90% with state/branch review. Whole-app coverage is a separate measurement.
- OWASP/ASVS, API security, dependency/secret/SAST/DAST, load and restore evidence
  are release gates, not certification. Proposed RPO ≤24h/RTO ≤4h require measured
  restore and business agreement. Owner/provider/privacy/tax approvals remain gates.
- Each completed development day uses the [Docker-free assessment and owner
  approval workflow](docs/security-verification.md), including an independent
  code review of delivered authorization, tenant boundaries and business rules.

## Explicit exclusions

Do not reintroduce a standalone budget estimate module, customer/project invoices,
project payments/installments/payment schedules, delivery/payment/quotation terms,
scope exclusions/assumptions or Kanban/board view. Keep legitimate BOQ calculation,
cost budget targets, additional quotation charges and platform SaaS billing.
Do not build duplicate support services, platform-preview tenant databases,
fake connections, demo authentication, insecure reset/setup passwords or browser
API/provider-secret configuration. AI/tours/Reverb/live integrations remain off
until their explicit scope, permissions and tests are satisfied.

## Acceptance index

The module checks below are imported verbatim from the existing HTML catalog.
Checkboxes reflect the existing canonical JSON on 28 November 2026, not tests
executed by this documentation run. The catalog also includes V61 extensions;
all original checks remain required. Parts may divide these checks but never
replace them or mark a whole module passed after only its first part.

### F01 — Repository, CI and UI inventory

Day 1; P0; Foundation. Recorded state: pass / implementation complete.

- [x] F01.1: Both final prototypes mapped to routes and exclusions; no prototype data or inline render overrides
- [x] F01.2: Composer/npm lockfiles, CI and environment setup reproducible
- [x] F01.3: Inventory, threat model and OpenAPI reviewed

### F02 — Database infrastructure

Day 1; P0; Foundation. Recorded state: pass / implementation complete.

- [x] F02.1: MySQL migrations and rollback on disposable DB; cache, locks, sessions and queues exist once
- [x] F02.2: Database driver tests with no Redis service; job retries and worker restarts
- [x] F02.3: Transaction, constraint and concurrent lock tests

### F03 — Shared UI and asset pipeline

Day 1; P0; Foundation. Recorded state: pass / implementation complete.

- [x] F03.1: Blade components and Vite shared across both panels; no duplicate CSS/JS
- [x] F03.2: Keyboard, mobile, empty/error states and print tested
- [x] F03.3: Bundle budgets and lint/duplication review recorded
- [x] F03.4: V61 shell/context indicators, draft chip offcanvas, right-aligned filters and spacing verified at desktop/tablet/mobile

### F04 — Authentication and sessions

Day 1; P0; Foundation. Recorded state: pass / implementation complete.

- [x] F04.1: Separate guards, providers, hosts and cookie names; cross-host session rejection
- [x] F04.2: MFA, password reset, verified email, logout and session revocation
- [x] F04.3: Rate limiting, CSRF, recovery codes and sensitive-action reauthentication

### F05 — Tenancy and roles

Day 1; P0; Foundation. Recorded state: pass / implementation complete.

- [x] F05.1: Tenant A/B isolation across routes, nested IDs, exports, files and jobs
- [x] F05.2: Platform and tenant permission matrix; tenant switch and suspension
- [x] F05.3: Composite foreign keys, scoped queries/cache and job context cleanup

### S02 — Plans, pricing and entitlements

Day 2; P0; Super Admin. Recorded state: verified locally.

- [x] S02.1: Version plan prices, limits and features; existing subscription preserved
- [x] S02.2: Concurrent seat/project/storage limits enforced on server
- [x] S02.3: Trial, active, grace, expired and suspended transitions

### S01 — Companies and membership

Day 2; P0; Super Admin. Recorded state: verified locally.

- [x] S01.1: Create company, invite owner and sign in on customer host
- [x] S01.2: Edit company, suspend/reactivate and revoke sessions
- [x] S01.3: Company access, search/pagination and audit history

### S04 — Company workspace and files

Day 2; P1; Super Admin. Recorded state: verified locally.

- [x] S04.1: Company detail, membership, subscription and document tabs
- [x] S04.2: Private document authorization and audit events
- [x] S04.3: Pagination, file validation and restricted downloads

### B06 — Announcements, team and audit

Day 2; P1; Super Admin. Recorded state: verified locally.

- [x] B06.1: Announcements targeting and publication; platform staff roles
- [x] B06.2: Audit logs append-only and redacted; restricted export
- [x] B06.3: No unauthorized role escalation or cross-tenant data exposure

### B07 — General, email and security settings

Day 2; P1; Super Admin. Recorded state: verified locally.

- [x] B07.1: SMTP test, templates, CAPTCHA, branding/legal and platform configuration
- [x] B07.2: Secrets encrypted, masked, restricted; configuration changes audited
- [x] B07.3: Queue delivery/retry, provider failures, no unsafe settings bypass

### S03 — Platform dashboard and renewals

Day 2; P0; Super Admin. Recorded state: verified locally.

- [x] S03.1: Company/renewal counters agree with DB; filtered lists
- [x] S03.2: Renewal work and expiry Artisan commands idempotent
- [x] S03.3: Role restrictions and indexed queries

### B01 — Razorpay checkout and orders

Day 3; P0; Billing & support. Recorded state: pending.

- [ ] B01.1: Server-side plan price, currency and order; test-mode Checkout
- [ ] B01.2: Signature, account/mode, captured amount and provider status verified
- [ ] B01.3: Callback/webhook race grants exactly one subscription period

### B02 — SaaS subscriptions and webhooks

Day 3; P0; Billing & support. Recorded state: pending.

- [ ] B02.1: Raw-body signature and unique event ID; durable webhook inbox
- [ ] B02.2: Duplicate/out-of-order events and retry/replay safe
- [ ] B02.3: Recurring mandate sandbox where approved; failed renewal and expiry

### B03 — SaaS invoices, payments and refunds

Day 3; P0; Billing & support. The ledger and refund controls passed local verification. Hosted Razorpay refund verification is pending. [D3-D evidence](artifacts/test-reports/day-03/part-d/verification.json)

- [x] B03.1: Platform-only ledger and invoice numbering; no customer project accounting
- [ ] B03.2: Partial/full refund and reconciliation with provider; audit
- [x] B03.3: Finance permissions and amount/rounding/duplicate guards

### B05 — Platform finance reports

Day 3; P1; Super Admin. Verified at `bc88fcb`. [D3-E evidence](artifacts/test-reports/day-03/part-e/verification.json)

- [x] B05.1: SaaS-only revenue, unpaid amounts, filters and totals
- [x] B05.2: Export authorization and reconciliation with ledger
- [x] B05.3: Date/timezone, pagination and query budgets

### C02 — Lead pipeline and status master

Day 3; P0; Customer Admin. Recorded state: complete (D3-F verified).

- [x] C02.1: Manual lead creation, table, search, source and pagination; no board
- [x] C02.2: Interested flag, callback priority, custom statuses and history
- [x] C02.3: No conversion before sent/final quotation; invalid transitions rejected
- [x] C02.4: V61 dependent chip filters cover normalized source, campaign, ad set/ad group, ad and form identifiers

### C03 — Lead offcanvas and follow-ups

Day 3; P0; Customer Admin. Recorded state: complete (D3-G & D3-H verified).

- [x] C03.1: Call/WhatsApp links, paginated unlimited Q&A and remarks
- [x] C03.2: Follow-up creation, editing and history; ownership enforced
- [x] C03.3: Concurrent edits, validation, escaping and access tests
- [x] C03.4: V61 call outcomes, Site Visits and inline questionnaire builder use shared lead history, validation and policies

### C04 — Public lead intake

Day 3; P0; Customer Admin. Recorded state: complete (D3-I verified).

- [x] C04.1: Published form, interested checkbox, domain mapping and validation
- [x] C04.2: Concurrent duplicate submission gives one lead; distinct requests retained
- [x] C04.3: Spam limits, CAPTCHA, consent and attribution; no tenant secrets
- [x] C04.4: V61 questionnaire share tokens expire/revoke securely; attribution is consent-aware and tenant-owned

### C12 — Form builder and widget studio

Day 3; P1; Customer Admin. Recorded state: complete (D3-J verified).

- [x] C12.1: Multiple forms, fields, preview, design options and published version
- [x] C12.2: Embed/offcanvas, responsive, domain allowlist and per-form Pixel
- [x] C12.3: Old published versions stable; script CSP and unsafe input tests
- [x] C12.4: V61 versioned questionnaire templates and normal widget URLs replace shortcode workflows

### C01 — Dashboard and today’s work

Day 3; P0; Customer Admin. Recorded state: complete (D3-K verified).

- [x] C01.1: Lead/client/project/quote metrics accurate; no project payment cards
- [x] C01.2: Follow-ups, reminders and due-date filters
- [x] C01.3: Tenant permissions and query budgets

### C05 — Categories, groups and rate catalogue

Day 4; P0; Customer Admin. Recorded state: pending.

- [ ] C05.1: Categories/subcategories correct; room groups, nested items and ordering
- [ ] C05.2: Rate catalogue filtering, reusable groups/templates and rate versions
- [ ] C05.3: Tenant isolation, CRUD validation and indexed pagination

### C06 — BOQ measurement and costing

Day 4; P0; Customer Admin. Recorded state: pending.

- [ ] C06.1: Manual, L×W, L×H, L, L×W×H methods and units tested
- [ ] C06.2: Decimal rounding, waste, multiplier, material/labour, markup and taxes
- [ ] C06.3: Zero/negative/edge quantities, concurrency and immutable versions

### C07 — BOQ workspace and cost insights

Day 4; P0; Customer Admin. Recorded state: pending.

- [ ] C07.1: Lead-linked draft before client exists; add/edit/move/exclude items
- [ ] C07.2: Cost summaries, discounts, tax and budget match engine
- [ ] C07.3: Query count, large BOQ and mobile/print regression

### C08 — Quotation and PDF

Day 4; P0; Customer Admin. Recorded state: pending.

- [ ] C08.1: Numbering, branding, totals and PDF/print snapshots
- [ ] C08.2: Send securely; status/delivery truthful; rejection/revisions and reapproval
- [ ] C08.3: Final snapshot immutable; no payment schedule, project invoice or terms

### C09 — Lead to client and project conversion

Day 5; P0; Customer Admin. Recorded state: complete locally (D5-A verified 4 December 2026).

- [x] C09.1: Only accepted sent quote enables conversion; direct API protected
- [x] C09.2: 20 concurrent attempts produce one conversion/project
- [x] C09.3: History, BOQ, quote and client linkage preserved; rollback tested

### C10 — Clients, projects and documents

Day 5; P0; Customer Admin. Recorded state: complete locally; verified4December2026, source ba92f55.

- [x] C10.1: Client/project lists, context and metadata; authorized document actions
- [x] C10.2: Private storage, file size/MIME, malicious content quarantine and download
- [x] C10.3: Cross-tenant access, audit log and deletion/retention

### C11 — Workspace settings and branding

Day 5; P1; Customer Admin. Recorded state: complete locally; verified4December2026, source ba92f55.

- [x] C11.1: Project types, pricing/tax, company branding and export
- [x] C11.2: Settings validated and tenant scoped; no project payment terms
- [x] C11.3: Tour and AI optional/disabled until authorized and tested

### B04 — Shared support tickets

Day 5; P0; Billing & support. Recorded state: complete locally; verified4December2026, source ba92f55.

- [x] B04.1: Customer raise → platform inbox → reply → close/reopen
- [x] B04.2: Company isolation, assignment, priority/status and unread cursor
- [x] B04.3: Message idempotency, notification failure and browser E2E

### M01 — Meta Pixel and Conversions API

Day 5; P0; Integrations. Recorded state: pending.

- [ ] M01.1: Consent gates, per-form dataset mapping and browser/server event ID match
- [ ] M01.2: Lead persisted first; CAPI retries and deduplication
- [ ] M01.3: Test Events evidence, no raw PII/secrets in URLs/logs; feature flag until approved

### M02 — Meta Lead Ads

Day 5; P1; Integrations. Recorded state: pending.

- [ ] M02.1: Webhook challenge/signature and page/form mapping verified
- [ ] M02.2: Retrieve lead by external ID; duplicate event creates one lead
- [ ] M02.3: Token encryption, revocation, retries and test lead; approval before live
- [ ] M02.4: V61 Meta Page discovery and selected Form ID sync use verified webhooks and server-only encrypted tokens

### M04 — Notifications, jobs and scheduler

Day 5; P0; Integrations. Recorded state: complete locally; verified4December2026, source ba92f55.

- [x] M04.1: Database queue, outbox, worker restart, backoff and failure tracking
- [x] M04.2: Idempotent scheduled commands and lock contention tests
- [x] M04.3: SMTP sandbox and retry without losing business events; no Redis

### M03 — API contract and duplicate requests

Day 6; P0; Integrations. Recorded state: verified locally5December2026, source bf03485; evidence artifacts/test-reports/day-06/security/verification.json.

- [x] M03.1: OpenAPI version, authentication, policies, validation and error schema
- [x] M03.2: Idempotency key/payload hash/unique constraints; 409 on conflicting reuse
- [x] M03.3: Rate limits, concurrent requests, API schema and real DB tests

### A01 — OWASP security review

Day 6; P0; Audit & release. Recorded state: verified locally5December2026, source bf03485; evidence artifacts/test-reports/day-06/security/verification.json.

- [x] A01.1: ASVS matrix, Top 10/API Top 10 and threat model with evidence
- [x] A01.2: Authorized authenticated ZAP scans + manual role/tenant/logic checks
- [x] A01.3: No unresolved critical/high findings; medium exceptions approved

### A02 — Static analysis and dependency audit

Day 6; P0; Audit & release. Recorded state: verified locally5December2026, source bf03485; evidence artifacts/test-reports/day-06/security/verification.json.

- [x] A02.1: Pint, PHPStan/Larastan, ESLint, Stylelint and duplicate review
- [x] A02.2: Composer/npm audits, Semgrep, Gitleaks and lockfiles
- [x] A02.3: Findings fixed or approved, reports and commit captured

### A03 — DB indexing and N+1 audit

Day 6; P0; Audit & release. Recorded state: verified locally5December2026, source bf03485; evidence artifacts/test-reports/day-06/security/verification.json.

- [x] A03.1: EXPLAIN ANALYZE on realistic disposable MySQL datasets
- [x] A03.2: Eager loading, query budgets, keyset pagination and index review
- [x] A03.3: Lock waits, slow queries and infrastructure table contention measured

### A04 — Performance and concurrency

Day 7; P0; Audit & release. Recorded state: in progress; local smoke still fails and target pending;5December2026, source c667283.

- [ ] A04.1: k6 smoke, baseline, 200 VU launch and burst; report RPS/p95/p99
- [ ] A04.2: Same-key replay and parallel conversion/payment effects remain unique
- [ ] A04.3: Soak, resource headroom and queue lag; 1000 VU stretch only if safe

### A05 — Backup, restore and deployment

Day 7; P0; Audit & release. Recorded state: local recovery component verified; full offsite/staging/load prerequisites pending;5December2026, source c667283.

- [ ] A05.1: Encrypted backups and disposable restore drill; RPO/RTO measured
- [ ] A05.2: Nginx public root, TLS, secrets, PHP-FPM and queue/scheduler supervision
- [ ] A05.3: Staging smoke, monitoring, rollback and UAT; no live release without gates

### A06 — Complete test and release evidence

Day 7; P0; Audit & release. Recorded state: local evidence inventory prepared; all-gate acceptance and sign-off pending;5December2026, source c667283.

- [ ] A06.1: All ten suites executed, reports linked to exact commit and environment
- [ ] A06.2: Provider approvals and production credentials verified or features disabled
- [ ] A06.3: Owner sign-off; no missing P0, no false production readiness claim

## Historical D2-A delivery slice

S02 plan catalogue, metadata snapshots, exact monthly/annual INR price versions,
publish/archive and platform-only policy/UI/API are implemented. S02 remains
incomplete: D2-B must add subscription references, feature limits and lifecycle
acceptance. Shared UI corrections belong to F03; no new module IDs or acceptance
criteria are introduced. Actual verification and limitations: docs/day-02.md.


D2-B completes S02's original three domain criteria against source 9807b42dc998748c14d4073c76bd77a770bfc6c1;
see docs/day-02.md and part-b/verification.json. Existing subscriptions retain
prices/limits/features; MySQL quota races and all lifecycle states pass. Real
provider verification remains Day 3, and D2-GATE remains pending. No new module IDs.
