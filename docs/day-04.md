# Day 4 Checkpoint — BOQ & Quotations (`C05`–`C08`)

6 December — Full BOQ page reference follow-up. Added the active enquiry/project strip, four KPI cards, inline quotation summary, live category bars, project overview and version labels. Quote validity persists in working BOQs and immutable quotation snapshots. Existing Day 4 statuses were preserved. [Verification](../artifacts/test-reports/sales-v61-ui-2026-12-05/boq-full-page-v61-2026-12-06.json).

6 December — Screenshot follow-up for BOQ tables. Inline pricing uses the current BOQ revision and the immutable server costing flow. Manual quantities can be entered inline and advanced quantities retain their takeoff. Table line amounts use the subtotal before discount and GST. The existing records and day gates were preserved. [Verification](../artifacts/test-reports/sales-v61-ui-2026-12-05/boq-inline-table-2026-12-06.json).

6 December — V61 follow-up for the BOQ Builder. Added an atomic line editor with custom and pinned rates, server preview, manual and advanced takeoff, nested room rows, template application, and saved quotation preparation. Existing Day 4 completion and immutable history preserved. [Verification](../artifacts/test-reports/sales-v61-ui-2026-12-05/boq-builder-v61-2026-12-06.json).

4 December card-reference follow-up — **Client cards restyled from the owner-provided image** across all five themes: white surfaces, pastel borders, rounded corners and soft shadows; shared KPI cards add icon tiles, dividers, prominent real values and decorative waves. No invented trends. **30 MySQL tests / 597 assertions**, 24 live page/viewport checks, all five palette accents, axe, drawers and print pass; CSS lint/build/budgets pass. Four existing PHP clone blocks remain, with no new card clone. Existing data and module states preserved. [Evidence](../artifacts/test-reports/day-04/reference-cards/verification.json).

4 December client appearance — **Five saved preset theme cards complete locally**: Navy Blue, Royal Indigo, Forest Emerald, Plum Purple and Graphite Slate at Settings → Appearance. Company owners can save a preset; it persists in MySQL across reload/login and follows the selected company. Dark sidebar, grey canvas and white-card layout retained. **18 MySQL tests / 156 assertions**, all five real browser saves/reloads, new login, responsive cards, axe and CSRF denial pass; Pint/Larastan 0/CSS lint/build/budgets pass. Four existing PHP duplication blocks remain; no new picker clones. Existing states/data preserved; Meta import deferred. [Evidence](../artifacts/test-reports/day-04/theme-presets/verification.json).

4 December sidebar follow-up — **Client sidebar fully navy** (`#142D4E`), including brand and workspace footer surfaces; light text/icons and contrasting active selection. Mobile navigation matches. Final 21 live page/viewport checks, 3 catalogue drawer sizes, desktop/mobile axe and Escape pass; CSS lint/build pass. Existing geometry, databases and module states preserved. [Evidence](../artifacts/test-reports/day-04/navy-sidebar/verification.json).

4 December client palette — **Dark navy palette active**: navy `#142D4E`, grey canvas `#F3F5F8`, white cards and subtle shadows. Existing layout/button/drawer measurements and SaaS branding preserved. Both-panel UI suite (2 cases) and final live client check (21 page/viewport combinations, 3 drawers, axe/Escape) pass; CSS/JS lint, build and budgets pass. Duplication scan reports 4 existing PHP clones, zero CSS clones; no unrelated refactor. Database/module states preserved; Meta import remains deferred. [Evidence](../artifacts/test-reports/day-04/client-navy/verification.json). The new palette supersedes historical client color comparisons; previous functional/security results remain scoped to their original runs.

4 December completion recheck — **Day 4 remains complete locally; no testing pending.** Fresh existing-MySQL recheck: **39 tests / 672 assertions**, Pint passed, Larastan **0 errors**. No application source changes or database reset. Full day-close evidence remains valid; historical pending notes below describe earlier checkpoints. Day 5 remains unstarted. [Fresh evidence](../artifacts/test-reports/day-04/completion-recheck-2026-12-04/verification.json).

## D4-A (`C05.1 / C05.3`) — Categories, Subcategories, Units & Rate Catalogue (Complete)

- **Context7 preflight:** Retrieved `/laravel/framework` query/validation/relationship docs via `tools/context7-mcp.cjs`.
- **Schema:** `laravel/database/migrations/2026_12_02_000001_create_boq_catalogue_tables.php` applied cleanly to local (`atelier_boq`) and test (`atelier_test`) MySQL schemas with composite `(tenant_id, ...)` foreign keys.
  - Tables: `boq_categories`, `boq_subcategories`, `boq_units`, `boq_catalogue_items`, `boq_catalogue_item_versions`.
- **Domain & Authorization:**
  - Models: `BoqCategory`, `BoqSubcategory`, `BoqUnit`, `BoqCatalogueItem`, `BoqCatalogueItemVersion` (extending `TenantModel`; `BoqCatalogueItemVersion` enforces immutability).
  - Service: `App\Domain\Boq\BoqCatalogueService` (classification parent-child integrity, minor-unit pricing via `PlanPrice`, waste validation 0–50%, revision conflict checks, prefix search & indexed filters).
  - Policy & Routes: `App\Policies\BoqCataloguePolicy`, `TaxonomyController`, `CatalogueController`, `workspace.taxonomy.*`, `workspace.catalogue.*`, and `/api/v1/taxonomy` + `/api/v1/catalogue` API endpoints.
- **Checks passed:**
  - `artisan test tests/Feature/BoqCatalogueTest.php tests/Feature/UiPreviewTest.php`: `12 passed (408 assertions)`
  - `phpstan analyse --no-progress`: `0 errors`
  - `pint --test`: `passed`

## D4-B (`C05.1–2`) — Nested groups and reusable BOQ templates (Complete locally)

Source: `f63848e8e179484c732812d3e39e4ec1e0f0e4c6`. Verification used the existing
workspace checkpoint, including pre-existing uncommitted D4-A dependencies and
other earlier work; this source commit contains only the D4-B additions.

- Project/room/work template library and lead-owned scope copies at
  `/boq-templates`, with matching `/api/v1/boq-templates` endpoints.
- Nested room/work groups (eight levels), move/rename/remove-empty operations,
  complete sibling ordering, pinned catalogue versions and exact decimal default
  quantities. Group/item order can be changed with keyboard-accessible buttons.
- Whole-scope or selected-subtree cloning and apply into a lead scope. Copies get
  independent IDs and retain immutable rate-version references. Reusing a request
  key returns the original result; a new key intentionally appends a new copy.
- Tenant-scoped policies and queries, opaque API IDs, composite parent/document/
  tenant/rate/lead FKs, canonical replay hashes, tenant row locks and source/target
  revision checks. Limits: 200 groups / 500 items per document. Archive/reactivate
  preserves history; nonempty group removal is refused.
- Additive migration applied to existing local/test MySQL; no prior database reset.
  A guarded rollback/reapply drill touched only empty new D4-B test tables and
  preserved previous migration rows and lead count.

Actual final verification: **20 MySQL Pest tests / 562 assertions**, including
the existing D4-A catalogue and UI-preview regressions, plus two-process replay
and stale-edit races. **Larastan: 0 errors. Pint, scoped ESLint, build and budgets
passed.** Directory queries stayed at 7 total / 2 domain for 1 versus 50 rows;
EXPLAIN used the tenant/kind/status/id compound index. Focused Chromium verified
ordering, scope-picker options and Escape at 1440/768/390px with no JS errors or
document overflow, using synthetic feature-test-rendered HTML and actual assets.

Context7 retrieved official Laravel 13.x locking/transaction/array-validation docs.
Sentry MCP was unavailable in this session. Full Playwright/security day-close
checks were not run and are not claimed as passed. C05 is locally verified;
the Day 4 final gate remains pending. No C06–C08 work started.

[Detailed evidence](../artifacts/test-reports/day-04/part-b/verification.json).

## D4-C / C06.1 — Exact measurement engine (Complete locally)

Source: `9217335`. Context7 preflight retrieved official Laravel 13.x numeric validation and transaction/lock documentation before implementation. BCMath decimal-string arithmetic covers manual, length, L×W, L×H and volume; mm/cm/m/in/ft conversion, catalogue units and explicit custom SI factors, multiple rows, repeat counts and multiplier. A bounded dimension-aware formula grammar supports arithmetic/parentheses and rejects injection, bad dimensions, zero division, negative/overflow and oversized input. Quantity rounds half up to four decimals. Initial independent fixtures: **28 tests / 36 assertions**, retained in [D4-C evidence](../artifacts/test-reports/day-04/part-c/verification.json). The final D4-D regression also verifies the precision-zero input correction.

## D4-D / C06.2–3 — Costing, versions and live editor (Complete locally)

Source: `6dcb685f705be787700edf93b580083d3e9884e0`. The owner explicitly requested both D4-C and D4-D in this run, superseding the default one-part limit. Context7 preflight was performed separately before this part.

- Each scope line now opens Measurement & costing. The editor supports adding/removing rows, method and unit selection, formulas, multiplier, waste, billable waste, markup, discount and tax. Validation retains input and returns to this form even after an API history read; errors are visible. Expanded history remains horizontally contained on mobile.
- Pinned server-side material/labour rates are authoritative. Waste affects material consumption; labour uses measured quantity. Billable waste optionally affects billable quantity. Markup → half-up paise subtotal → discount → tax; quantities use four decimals. Cost/margin are preserved separately. The exact policy is stored with every result.
- A version saves measurement inputs, unit configuration, catalogue version, rates, policy and totals. Prior versions are immutable through model/service/endpoints, with no update/delete route. Privileged direct SQL is outside that application guarantee. Unit/rate edits do not rewrite saved results or labels. Quantity edits clear the current pointer and retain history; deleting a calculated line is refused. Clones create independent lines with no inherited current pointer.
- Tenant/document/line/rate FKs and a same-line composite current pointer protect references. Active membership/policy is rechecked in a transaction under a tenant row lock. Canonical payload/request hashes make retries return the same snapshot; a reused changed payload or stale parallel save returns 409.
- Additive migration applied to existing **atelier_local** and **atelier_test** MySQL schemas; no resets or prior-state replacement. A guarded rollback/reapply drill touches only empty new test tables and retains the previous ledger/lead count. The historical D4-A schema label above is preserved; the actual local schema in this run is atelier_local.
- Final verification: **63 tests / 722 assertions**, including D4-A/B regressions and independent PHP/MySQL calculation/template races. History remains 20 per page with **3 calculation queries for 1 vs 51 versions**. Full Larastan **0 errors**; scoped Pint/ESLint, Vite, budgets and Composer strict/platform checks pass. BCMath is declared as an existing runtime requirement; package versions were unchanged.
- Focused **real HTTP/MySQL Chromium**: unique temporary owner/tenant login → scope → multi-row area measurement → saved total 477900 paise → zero-division error with no new version → corrected billable-waste version at 525690 paise → retained history. Add/remove rows, last-row guard, missing-CSRF 419, no JS errors and no overflow at 1440/768/390px passed. The isolated fixture and credentials were cleaned up. Reproduce with `tools/verify-d4d-browser.cjs` using the local Node executable; it refuses an occupied test port and does not run the reset-based browser setup.

The final evidence includes initial failures and their corrections; an overlapping fixture invocation was discarded and race fixtures now use unique names. Session cleanup lottery is disabled only inside the existing list-query test to remove unrelated random GC queries. Source commits isolate this part; tests used the existing working tree, including pre-existing uncommitted prerequisites. Sentry MCP was unavailable; no diagnosis is claimed. Full Playwright/security independent review/owner approval remain at the Day 4 gate.

[Detailed D4-D / C06 evidence](../artifacts/test-reports/day-04/part-d/verification.json).

## Handoff for Next Run (D4-E)

**C05 and C06 locally verified. Stop here. Next eligible: D4-E / C07**, the lead-owned BOQ workspace and cost insights, only on a later instruction. D4-F/D4-G quotations/PDF and D4-GATE remain pending. C07/C08 and prior day states were not reset or marked complete.

2 December owner scope decision: lead intake stays **manual entry + widget**. Meta automatic lead import (D5-H/D5-I / M02) remains deferred/pending until a later explicit instruction. No Meta provider activation/import was performed.


## Client V61 frontend and offcanvas correction — 2 December

2 December — **Client V61 frontend/offcanvas correction verified**, source `eb19071`. Client-only reference components now align navigation/header, buttons, forms, cards/tables, live Leads/dashboard/catalogue/classification/form screens and full-height drawers. Pinned 42px footer controls, internal scrolling, Escape/cancel and visual field editing are verified. **37 MySQL tests / 869 assertions; 99 page/viewport checks and 152 offcanvas layouts at 1440/768/390px**, real lead save, filter apply/discard and form publishing passed. Pint, full Larastan (0 errors), scoped CSS/JS lint, build/budgets passed. References/data/credentials preserved; existing SaaS layout/backend work retained. Full day-close assessment remains pending. Next roadmap part stays **D4-E**; manual/widget-only intake and deferred Meta import unchanged. [Evidence](../artifacts/test-reports/day-04/client-reference/verification.json).

The owner prioritized client frontend fidelity before further business parts, and explicitly included every client offcanvas. Extracted presentation components use a client-scoped stylesheet and a dedicated client layout. Prototype business storage/authentication/scripts were not imported. Pending features retain their backend-pending/disabled states, and displayed values come from existing services. SaaS routing, guards, session separation and existing platform styling were preserved.

Strict browser evidence covers 33 reachable client routes × 3 viewports and 152 reachable drawer layouts, including exact variant widths, full viewport height, independently scrollable bodies, contained/visible 42px footer buttons and valid submit associations. Direct reference comparisons cover the topbar/title/actions/table headings; earlier mobile cascade findings were corrected. Real lead create, filter draft/cancel/apply/clear, Ctrl+K, account Escape and form-builder publish pass. This is targeted UI verification; whole-day security, print and release/provider gates are not newly passed. No business module/checklist state was reset or promoted by this correction.

[Detailed evidence](../artifacts/test-reports/day-04/client-reference/verification.json).


## D4-E / C07 complete locally

2 December — **D4-E / C07 complete locally**, source `72ee3df`. Lead-owned BOQ workspace, room/item placement and exclusion, exact cost/budget/charges/tax insights, immutable versions and safe CSV/print verified. **18 MySQL tests / 320 assertions**, 1-vs-50 query budget (4 BOQ queries), independent legacy races, Pint, Larastan 0 and real HTTP/MySQL browser flow pass. Existing data preserved. The owner explicitly authorized the whole remaining Day 4; continue D4-F then D4-G and the final gate in this run. [Evidence](../artifacts/test-reports/day-04/part-e/verification.json).

No reset or earlier-state replacement. Default one-part execution was superseded by the owner's explicit full-Day-4 request. The browser fixture cleanup initially encountered the new lead-scope FK; cleanup order was corrected and only that synthetic tenant removed. Final browser, CSV, responsive and print checks pass. Continue D4-F; full day-close security/print/provider checks remain separate.


## D4-F quotation snapshot and approval checkpoint

2 December — **D4-F locally verified**, source `63eec78a931b4189a0f87098b305e2559dea315c`. Numbered immutable quotation snapshots, current-BOQ revision checks, owner/manager final decisions and one-final-per-lead database invariant are implemented. BOQ edits supersede old acceptance. **18 MySQL tests / 357 assertions**, separate numbering/replay concurrency and empty-table migration drill (2 tests / 31 assertions), Pint, Larastan 0 and real quotation/revision browser at 1440/768/390px pass. C08 remains incomplete until D4-G send/share/PDF checks pass; the full Day 4 gate remains pending. [Evidence](../artifacts/test-reports/day-04/part-f/verification.json).

SMTP handoff in the decision feature tests is explicitly an internal state fixture, not provider evidence. Initial contact-field and mobile overflow failures were corrected before final verification. No source/database reset or reference modification. Continue D4-G in the owner-authorized full-Day-4 run.


## D4-G / C08 and full local Day4 gate — complete, 4December

4 December — **Day 4 C05–C08 and D4-GATE complete locally**, source `61623d7`. BOQ → immutable numbered quotation → queued private PDF/secure email → explicit final acceptance verified. The four independently reviewed security findings were explicitly owner-approved and resolved. **261 unique backend checks / 3444 assertions** green after scoped antivirus revalidation; **8 browser specs /13 cases**, real queue/PDF/SMTP/share, MySQL races, Pint/Larastan0, audits, official ZAP/Sentry MCP pass. Header project switching is separate from account-menu company access; real client/project records remain Day5. Manual/widget lead intake only; Meta automatic import stays deferred. **Stop; Day5 needs explicit authorization.** [Evidence](../artifacts/test-reports/day-04/security/verification.json).


Source: `61623d7d228e6f11db816f48952415ee97d97d84`. D4-E/C07, D4-F and D4-G/C08 are implemented and verified locally. The owner authorized the whole remaining day and explicitly approved the four independent audit remediations. No Day 5 implementation was performed.

The final backend matrix has **261 unique passing cases / 3444 assertions**, with no unresolved failure or skip. This is an explicit composite: the full run retained 257 passes, three stale-signature failures and one scanner skip; after official signed definitions were refreshed, all 15 related cases passed (267 assertions), including those four cases. Both reports and the identity-based matrix remain available; no second full run is invented. Historical whole-schema InfrastructureTest.php was omitted under the established existing-database workflow.

All **8 browser specs / 13 cases** pass using the full suite plus affected rechecks. Earlier failures are retained. The final real quotation journey consumed the serialized MySQL job, generated a private PDF from the immutable159300-paise snapshot, handed one email with attachment/link to a loopback Mailpit sink, opened/downloaded anonymously, recorded explicit final acceptance and rejected the revoked link. Responsive checks pass at1440/768/390px. This demonstrates SMTP handoff, not customer inbox delivery.

Pint, full Larastan(0), ESLint/stylelint, build/budgets, OpenAPI and Composer strict validation pass. Semgrep106rules/399files found0 issues; source/evidence Gitleaks found0; Composer/npm audit found0 advisories. The supported Laravel security fallback passes because Enlightn2.10 does not support Laravel13/Larastan3. Independent review found four issues; all were owner-approved, fixed and re-reviewed, including exceptional context cleanup, subscription revocation, deletion-failure quota retention and durable queue deduplication. Its independent MySQL run passed18/18(263 assertions).

Official ZAP MCP ran locally in Safe passive mode over anonymous/login/denial requests and the authenticated synthetic quote lifecycle, with its queue drained. Rule10010 concerns the framework XSRF-TOKEN cookie, intentionally readable by JavaScript; authenticated session cookies remain HttpOnly and host-only under tested guards. Rule10044 concerns standard escaped redirect HTML; the observed redirects carry route identifiers and no quotation snapshot, password or capability. These Low alerts are expected framework behavior, not open application findings. The informational application/session/comment detections are retained. Raw authenticated captures remain private; 48 evidence cells were redacted before publishing the report.

Sentry development runtime was actually verified: one sanitized fixture event was submitted, retrieved through hosted REST, then retrieved through official read-only MCP get_issue_details with matching event/issue IDs. The initial certificate lookup failure was corrected by using the existing trusted CA bundle, without disabling TLS verification. This verifies fixture ingestion/retrieval, not that every application path has no runtime errors.

Only additive migrations were applied to the existing local/test MySQL schemas. A guarded empty-Day4-table down/up drill preserved prior migration/lead states. Definitions/runtime were resumed/refreshed without reinitializing MySQL, changing credentials or resetting states. Reference hashes remain unchanged. Required existing C05/CSV prerequisites and relevant frontend reference helpers were included in source; unrelated dirty work remains preserved.

The requested header now says **Switch project**; company access is separate in the account menu. The project drawer truthfully shows no client projects while C09/C10 remain pending; no fake project list or company-switch POST is attached to that control.

This is local Day4 acceptance, not a production deployment, remote CI/provider certification or later-day approval. Day3 hosted-provider blockers, later release gates and deferred Meta import remain unchanged. Stop here; Day5 requires explicit owner authorization.


## 5 December client demo follow-up

5 December — Client demo verified (`f00bfe7`): active Tester company received 12 synthetic manual leads, 8 rates, 3 calculated BOQs/draft quotations, 1 reusable template, 2 forms and 6 appointments. Authorized BOQ preview/sidebar links reach the working builder. 23 transactional MySQL tests/612 assertions, Pint/Larastan0 and 10 focused browser checks pass; additive rerun adds zero duplicates. Other companies, credentials, subscriptions, UI assets and module checkmarks preserved. No delivery or conversion simulated; Day7 remains incomplete, hosted Razorpay/Meta deferred.

Each BOQ contains three rooms, nested work groups, six calculated lines, a saved version and a draft quotation. Local CLI helper requires explicit tenant/owner public IDs and a local atelier_local database. Existing demo documents are left untouched on reruns. Client/project records were not fabricated outside the sent/final quotation conversion gate. Focused browser verification used a private temporary session, removed afterward. This is not a new full Day4/day-close or hosted acceptance claim.

Evidence: [client demo verification](../artifacts/test-reports/client-demo-2026-12-05/verification.json).

## 5 December V61 Builder follow-up

The client BOQ Builder now opens the selected project's active scope when available. With no project selected it opens the latest active lead BOQ. The full-width room estimate, filters, catalogue rates, cost summary, responsive drawers and version table are backed by the existing tenant-scoped actions. Item inclusion preserves line order. New saved versions can record a reason. Historical versions are still checked against their original hash after restoring the field order normalized by MySQL. Pricing uses the pinned catalogue version and the measurement editor. Quotations continue to use the current saved commercial version.

Source `4d54303`. Verified 23 MySQL tests / 622 assertions, Chromium at 1440, 768 and 390 px, Pint, Larastan, Stylelint and Vite build. [Evidence](../artifacts/test-reports/day-04/boq-builder-reference/verification.json).

21 December 2026 | C07 local BOQ list UI. Transferred enquiries and lead BOQs use compact headings, aligned search and actions, stacked mobile rows and a dedicated saved-version empty state. Shared narrow topbar controls fit without clipping. Authenticated Chrome passed at 1440, 390 and 320 px. MySQL BOQ handoff passed with 45 assertions. Targeted Stylelint and Vite build passed.

21 December 2026 | C07 BOQ item entry sends one AJAX save request and receives the refreshed builder fragment directly. Save & add another keeps the selected work group and focuses the next item name. Optional description or image edits do not recalculate the preview. The local MySQL BOQ and handoff suite passed 11 tests and 278 assertions. Chrome verified the supplied BOQ, the single-submit UI flow, retained group and focus using an intercepted write. ESLint, Pint and Vite build passed.
