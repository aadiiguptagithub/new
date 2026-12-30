# Prototype inventory and Day 1 boundary

The README, checklist and two current references are inventoried by
tools/inspect-references.cjs, which reads all bytes and records SHA-256.
tools/review-v61.cjs additionally parses every V61 script and CSS rule and compares
them with V40 in checkpoint 6bf4961. Both current references remain immutable.
Later overrides determine the final UI state; V61 supersedes the older history below.

| Reference area | Final intended route family | Delivery milestone |
| --- | --- | --- |
| Orange/white sidebar, topbar, cards, tables, forms, drawers, states, Outfit | Shared Blade components and Vite assets | F03 |
| Separate panel access, account security, selected workspace | /login, /security, /workspace, /tenants/switch on exact hosts | F04/F05 |
| Platform companies, detail documents/access, plans, subscriptions, renewals | Platform /companies, /plans, /subscriptions | Day 2 |
| Platform announcements, staff, audit, branding/security/mail configuration | Platform /announcements, /team, /audit, /settings | Day 2 |
| Platform SaaS invoices, payments, refunds, finance reports | Platform /billing/* | Day 3 |
| Customer dashboard, today's work, lead directory/status master, Q&A/followups | Workspace /dashboard, /work, /leads | Day 3 |
| Forms, widget studio, hosted intake, attribution | Workspace /forms; public /forms/{publicId} | Day 3 |
| Categories, groups/templates, catalogue, measurement/BOQ, revisions | Workspace /catalogue, /boqs | Day 4 |
| Quotation builder, saved immutable BOQ source, send/final approval/PDF | Workspace /quotations | Day 4 |
| Convert approved quotation to client/confirmed project | Workspace /leads/{lead}/convert | Day 5 |
| Clients, project context, private document library, workspace settings | Workspace /clients, /projects, /settings | Day 5 |
| Shared customer/platform support inbox with conversations and activity | Both panels /support/tickets | Day 5 |
| Meta Pixel/CAPI and Lead Ads | Workspace /marketing; signed webhooks | Day 5 |

Manager scripts include superseded board, estimate and project-billing code.
V34 makes prospect BOQ lead-owned until explicit quotation finalization. The final
V35/V36 behavior forces a paginated list-only lead directory and removes board,
estimate and project invoice/payment routes. V37 adds client documents in IndexedDB;
this must become private server storage in Day 5. V38 removes terms, exclusions,
milestones and project accounting from stored snapshots. V39 adds shared support
using browser storage and a platform-preview mode; neither is a production design.
The platform reference's company access drawer generates demo-only passwords;
production provisioning must use secure server-side invite/setup, not demo access.

Explicit exclusions: budget-estimate module; project invoices/payments/installments,
payment schedule and delivery/payment/quotation terms, exclusions/assumptions;
Kanban; duplicate support preview; localStorage business data; prototype seeds,
inline event handlers/styles and repeated render patches. Optional AI/tours and
videos are deferred. Shared design is reimplemented, never copied wholesale.

Day 1 decisions: local-only deployment; generated fixture identities in isolated
local/test databases; no public registration until invitation business flow in Day 2.
No future route above is enabled merely because it appears in this inventory.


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

Machine-readable full script/style comparison: docs/v61-reference-diff.json. The superseded V40 source is retained in Git history, not restored into the reference directory.

## Persistent documentation handoff — 28 November 2026

PRD.md contains the complete both-panel inventory and verbatim existing module
acceptance index. DESIGN.md records exact reference tokens and confirmed static
foundation differences. TASKS.md maps all existing module IDs into ordered parts.
The V61/V4 references and canonical progress are unchanged. No business module
was implemented and no historical acceptance was invalidated in this docs run.

## D2-A current delivery

Platform /plans and /api/v1/platform/plans now deliver catalogue drafts, immutable
price/name snapshots, publish/archive/history, owner mutations and read-only
finance/operations views. Shared UI-01–06 corrections belong to F03 and await
D2-GATE browser comparison. Entitlement fields/quota counters/subscriptions remain
D2-B; SaaS checkout remains Day 3. No duplicate module or removed feature added.


Complete presentation inventory: artifacts/test-reports/day-02/ui-refresh/verification.json (`859c6b6`), 36 customer + 25 platform routes. All preview sections explicitly mark backend pending; live plan/auth/tenant modules are preserved. Presentation delivery does not complete future modules.
