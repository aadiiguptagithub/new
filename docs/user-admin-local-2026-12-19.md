# User Admin | Local browser audit | 19 December 2026

## Original Phase 1 to 7 findings

19 December 2026 | [User Admin corrections](user-admin-fixes-2026-12-19.md) | 222 local test executions passed, 3,782 assertions. Chrome verified 60 page and width combinations. CSS exceeds budget. No deployment or roadmap change.

Authenticated testing used isolated Google Chrome on http://app.atelier.test:8000 mapped to 127.0.0.1 with local MySQL atelier_local. External browser requests were blocked by policy. An initial public workspace URL was opened before local-only clarification. No credentials were submitted there. All results below are local. Phase 1 did not save business forms. Phase 2 used a synthetic local lead.

| Phase | Scope | Status |
|---|---|---|
| 1 | Login, dashboard, navigation, search, notifications, logout and route smoke checks | Complete |
| 2 | Today’s Work, leads, follow-ups, site visits and auto distribution | [Tested with findings](user-admin-phase-2-local-2026-12-19.md) |
| 3 | Clients, projects, cost reports and archive | [Tested with findings](user-admin-phase-3-local-2026-12-19.md) |
| 4 | Rate catalogue, categories, templates, BOQ builder, quotations and PDF totals | [Tested with findings](user-admin-phase-4-local-2026-12-19.md) |
| 5 | Lead forms, questionnaires, popup designer and integrations | [Tested with findings](user-admin-phase-5-local-2026-12-19.md) |
| 6 | Company settings, workspace, lead statuses, appearance, team roles and AI settings | [Tested with findings](user-admin-phase-6-local-2026-12-19.md) |
| 7 | Account billing, security, help, tickets, announcements and end-to-end regression | [Tested with findings](user-admin-phase-7-local-2026-12-19.md) |

## Phase 1 evidence

All 29 sidebar destinations reached HTTP 200 with a main region. Navigation used direct local URLs for coverage. Width checks resized each loaded page to 1440 and 390 CSS pixels. No document-level horizontal overflow occurred. This does not establish component-level visual correctness or successful writes. No page exceptions or HTTP errors were recorded by the route scan.

- Dashboard Open leads and View all reached Leads. The work link reached Today’s Work. New lead opened a drawer, accepted draft input and was dismissed without saving.
- Search returned HTTP 200 and a matching page link for Leads. Search, AI drawer, notifications popover and account menu opened and closed with Escape. No AI request was submitted. Notifications loaded separately with HTTP 200.
- Mobile menu opened and navigated to Today’s Work. BOQ Builder redirected to the BOQs route as designed in BoqWorkspaceController::builder.
- Dashboard axe checks at both widths found no violations for contrast, button names, link names, labels, target sizes and valid ARIA attribute values. No full accessibility certification.
- Confirmed sign-out returned to login. A fresh request for Leads in the same context also ended at login.

## Route evidence

| Local path | Final HTTP | Extra width at 1440 | Extra width at 390 |
|---|---:|---:|---:|
| / | 200 | 0 | 0 |
| /todays-work | 200 | 0 | 0 |
| /leads | 200 | 0 | 0 |
| /site-visits | 200 | 0 | 0 |
| /clients | 200 | 0 | 0 |
| /projects | 200 | 0 | 0 |
| /reports/cost-margins | 200 | 0 | 0 |
| /archive | 200 | 0 | 0 |
| /lead-distribution | 200 | 0 | 0 |
| /boq-builder (redirect to BOQs) | 200 | 0 | 0 |
| /quotations | 200 | 0 | 0 |
| /rate-catalogue | 200 | 0 | 0 |
| /catalogue/categories | 200 | 0 | 0 |
| /boq-templates | 200 | 0 | 0 |
| /lead-forms | 200 | 0 | 0 |
| /call-questionnaires | 200 | 0 | 0 |
| /lead-forms/popup-designer | 200 | 0 | 0 |
| /integrations | 200 | 0 | 0 |
| /settings/company-profile | 200 | 0 | 0 |
| /settings/workspace | 200 | 0 | 0 |
| /settings/lead-statuses | 200 | 0 | 0 |
| /settings/appearance | 200 | 0 | 0 |
| /settings/team-and-roles | 200 | 0 | 0 |
| /settings/ai-connect | 200 | 0 | 0 |
| /account/billing | 200 | 0 | 0 |
| /account/security | 200 | 0 | 0 |
| /support/help | 200 | 0 | 0 |
| /support/tickets | 200 | 0 | 0 |
| /support/announcements | 200 | 0 | 0 |

## Phases 4?7 summary

Local Chrome and MySQL only. 20 main destinations at 1440 and 390 CSS pixels. Selected axe checks covered contrast, accessible button and link names, labels, target size and ARIA attribute values. No application fixes or provider actions.

135 of 155 original automated tests passed with 2,013 assertions. 20 did not pass. Fixture diagnostics are excluded. See the linked reports above before release sign-off.
