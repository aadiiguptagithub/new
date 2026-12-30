# Atelier BOQ — Mobile UI Plan (Phase A: Audit & Design Only)

> **Scope:** App-like mobile UI (`width < 768px`, upgrading existing `width <= 760px` breakpoint) for the **Workspace CRM** shown inside the Android WebView. **No code was edited.** Desktop UI (`>= 768px`) must remain unchanged. All patterns follow existing Blade components, CSS structure, CSP (`default-src 'self'`), and `AGENTS.md` (no new frontend framework).

---

## A1. Full Workspace Inventory

Every authenticated Workspace route/page, tab, drawer, form, action, export, and upload (verified from `laravel/routes/workspace.php`, `laravel/app/Support/UiCatalogue.php`, and `laravel/resources/views/workspace/`):

### A1.1 Auth & Workspace Entry (`routes/auth.php`, `routes/workspace.php:62-82`)
| Route / Area | View / Controller | Key UI Elements & Actions |
| --- | --- | --- |
| `/login`, `/login/otp`, `/login/workspace-token` | `auth/*`, `SessionController`, `EmailOtpController`, `WorkspaceTokenController` | Email/password form, CAPTCHA, 6-digit OTP verify/resend, 4-digit workspace PIN |
| `/register`, `/register/verify-otp` | `workspace/register.blade.php`, `RegistrationController` | Studio signup form, OTP verification |
| `/forgot-password`, `/reset-password/{token}` | `auth/*`, `PasswordController` | Password reset request & confirm |
| `/verify-email` | `auth/*`, `VerificationController` | Email verification notice & resend |
| `/join/{invitation}`, `/invitations/{invitation}`, `/team/invitations/{membership}/accept` | `auth/*`, `workspace/team/accept-invitation.blade.php` | Invitation accept flow |
| `/workspace-token`, `/tenants/switch` | `workspace/tenant-token.blade.php`, `TenantSwitchController` | Device PIN gate & company switcher drawer (`components/company-switcher.blade.php`) |

### A1.2 Dashboard, Work & Activity
| Route / Area | View / Controller | Tabs / Sections / Controls / Actions |
| --- | --- | --- |
| `/`, `/dashboard` | `workspace/dashboard.blade.php`, `DashboardController` + 25 partials in `workspace/dashboard/*` | Role-tailored KPIs (`kpi-leads`, `kpi-visits`, `kpi-boqs`, `kpi-wins`), `admin`, `boq-desk`, `callers`, `calling`, `distribution`, `field-team`, `first-steps`, `leaderboard`, `makers`, `next-visits`, `performance`, `popups`, `progress`, `recent`, `reports`, `site`, `sources`, `steps`, `tasks`, `trend`, `visit-status` |
| `/dashboard/alerts/{alert}`, `/dashboard/members/{member}`, `/dashboard/site-visits` | `workspace/dashboard/popup/*`, `DashboardDetailController` | Popup detail drawers for alerts, member performance, site visits |
| `/crm-overview` | `CrmDashboardController` | CRM overview KPIs & summary |
| `/work`, `/todays-work`, `/follow-ups` | `workspace/live/work.blade.php`, `LiveWorkspaceController` | Due filter tabs, `follow-up-filters`, `follow-up-presets`, `work-filters`, task table, snooze (2h / resume), complete/cancel, reschedule modal, schedule new follow-up drawer (`POST /follow-ups`), `log-call-drawer`, `tel:` call button |
| `/todays-work/schedule/{lead}` | `LiveWorkspaceController::workForLead` | Lead-scoped follow-up scheduler |
| `/activity-log` | `workspace/activity/index.blade.php`, `ActivityLogController` | Filterable audit log of workspace CRM events (role/user/date/kind filters) |
| `/worked-leads` | `workspace/leads/worked.blade.php`, `WorkedLeadsController` | Leads worked by caller, call drawer (`log-call-drawer`), filters |
| `/reports`, `/reports/default` | `workspace/analytics/index.blade.php`, `team.blade.php`, `outreach-kpis.blade.php`, `export-menu.blade.php` | Analytics dashboards, team metrics, outreach KPIs, save default view, CSV export menu |
| `/reports/cost-margins`, `/cost-reports` | `workspace/live/reports.blade.php`, `LiveWorkspaceController::reports` | BOQ cost & margin reports |
| `/notifications`, `/notifications/feed`, `/notifications/read` | `ui/notifications`, `components/notifications-dropdown.blade.php` | Notification center, polling feed, mark read |
| `/api/v1/search` | `components/panel-search.blade.php`, `WorkspaceSearchController` | Global search modal (leads, clients, projects, BOQs, pages) |

### A1.3 CRM & Leads (`workspace/leads/*`, `LeadController`, `LeadActivityController`, `LeadDistributionController`)
| Route / Area | View / Controller | Tabs / Sections / Controls / Actions |
| --- | --- | --- |
| `/leads` | `leads/index.blade.php`, `directory-results.blade.php`, `lead-cell.blade.php`, `owner-cell.blade.php`, `remark-cell.blade.php`, `row-actions.blade.php`, `advanced-filters.blade.php` | View tabs (`all`, `active`, `my`, `unassigned`, `visit_scheduled`, `overdue`, `proposal_sent`, `closed`, `archived`), search, filters (source, status, assignee, traffic, website page, attribution, dates), create drawer (`leads/create`), bulk selection & bulk archive/restore/delete, CSV export (`/leads/export.csv`), quick status select, owner picker, quick remark drawer, follow-up drawer, call outcome drawer, `tel:` & `wa.me` quick actions |
| `/archive` | `LeadController::archived` | Archived leads directory, restore, permanent delete (when no BOQ) |
| `/leads/{lead}` + tabs | `leads/show.blade.php` | **8 Tabs:** `overview` (contact, attribution, intake, activity timeline, tasks log), `conversation` (remarks + add remark form, manual call outcomes, **synced device calls** card), `whatsapp` (`leads/whatsapp-tab.blade.php`), `requirements` (`leads/requirements-tab.blade.php`, questionnaire share/revoke), `site_visit` (`leads/site-visit-tab.blade.php`), `commercial` (`leads/commercial.blade.php`, BOQ request card, quotations card), `client` (`leads/client-project-tabs.blade.php`), `project` (`leads/client-project-tabs.blade.php`). Sub-pages: `/client/edit`, `/project/edit`, `/schedule-visit`, `/call-outcome`, `/follow-ups`, `/quotations/{quote}`. Actions: Call, WhatsApp, Edit Profile, Change Status, Assign, Archive/Restore, Delete, Complete, Unlink/Relink Client, No Site Visit, Request/Cancel BOQ, Transfer to BOQ. |
| `/leads/{lead}/call-outcome` | `leads/call-drawer-form.blade.php`, `call-drawer.blade.php` | `tel:` Dial now button, previous call attempts list, `Connected` / `Not connected`, disposition chips (`Interested`, `Meeting Agreed`, `Send More Info`, `Call Back Later`, `Not Interested`, `Budget Mismatch`, `Cancelled`, `Rejected` / `Not Picked`, `RNR`, `Busy`, `Cut the call`, `Not Reachable`, `Switched Off`, `Invalid`, `Multiple RNR`), notes textarea, follow-up presets (`1h`, `2h`, `tomorrow`, `2d`, `3d`, `week`, `next`, `custom`, `none`), schedule site visit fields (date/time, title, location, lat/lng, notes), no site visit checkbox, BOQ confirmed checkbox, prepare questionnaire / internal rejection feedback |
| `/team-calls/{lead}` | `workspace/team-calls/form.blade.php`, `TeamCallController` | `tel:` Dial now, picked/not picked, team-specific status (`BOQ` or `Visit`), remark, recent 10 team calls |
| `/lead-distribution` | `leads/distribution.blade.php`, `LeadDistributionController` | Rules CRUD, toggle active, duplicate, delete, conditions/targets, simulator |

### A1.4 Site Visits (`workspace/site-visits/*`, `workspace/leads/visit-*.blade.php`)
| Route / Area | View / Controller | Sections / Actions |
| --- | --- | --- |
| `/site-visits`, `/active`, `/completed`, `/reviews`, `/live` | `leads/visits.blade.php`, `site-visits/live-board.blade.php` | State/visitor/search filter chips, visit cards/table, live board, reassign request/review drawer |
| `/site-visits/clients/{lead}`, `/site-visits/{lead}/{task}` | `site-visits/client-workspace.blade.php`, `client-details.blade.php`, `crm-brief.blade.php`, `leads/visit-workflow.blade.php`, `visit-gps-card.blade.php`, `visit-reach-reason.blade.php`, `visit-files.blade.php`, `visit-measurements.blade.php`, `visitor-questionnaires.blade.php`, `visitor-remarks.blade.php`, `command-undo.blade.php` | Workflow actions (`confirm`, `start`, `reach`, `checkin`, `submit`, `review`, `schedule`), GPS capture (`gps.js`) & trail map (`track`), photo/PDF folder CRUD & **file upload** (with client-side `photo-shrink.js`), measurements CRUD, visitor questionnaires & remarks CRUD, AI voice command upload, reassign request/review, `tel:` & `wa.me` actions |
| `/site-visits/settings` | `leads/visit-settings.blade.php` | Reviewer roles configuration |

### A1.5 BOQ, Rate Catalogue, Templates & Quotations (`workspace/boq/*`, `workspace/quotations/*`, `workspace/conversions/*`)
| Route / Area | View / Controller | Sections / Actions |
| --- | --- | --- |
| `/boq-builder` | `boq/builder.blade.php` + 12 partials | Active BOQ editor, room/groups, line items, item drawer & catalogue picker, item editor, measurements & costing preview, summary, history, insights, settings, snapshot, prepare quotation, CSV export, `wa.me` summary share |
| `/boqs`, `/boqs/leads/{lead}/{section?}` | `boq/workspaces.blade.php`, `boq/lead.blade.php`, `lead-hand-over`, `lead-requirements`, `lead-remarks`, `lead-site-report` | BOQ desk list, assign BOQ maker, lead hand-over/requirements/remarks/site-report tabs, saved versions, trades, item edit/copy/calculation, CSV export |
| `/boq-templates`, `/boq-templates/{template}` | `boq/templates.blade.php`, `template.blade.php`, `template-controls`, `template-drawers`, `template-order` | Reusable template CRUD, groups/lines/order/clone/apply, line calculation |
| `/rate-catalogue` | `boq/catalogue.blade.php`, `catalogue-add`, `catalogue-detail` | Items & units CRUD, search/filter, **CSV import upload**, `sample.csv` download |
| `/catalogue/categories` | `boq/taxonomy.blade.php` | Categories & subcategories CRUD, seed defaults |
| `/quotations`, `/quotations/{quote}` | `quotations/index.blade.php`, `directory.blade.php`, `show.blade.php`, `review-card.blade.php`, `document.blade.php`, `print.blade.php` | Quotations list, approval review (`request`, `approve`, `return`), decisions (`accept`, `reject`, `revise`, `reopen`), mark sent, template switch, PDF download (`download.pdf`), email delivery, share link & revoke, print |
| `/quotations/{quote}/convert-to-project`, `/conversions/{conversion}` | `conversions/create.blade.php`, `show.blade.php` | Convert accepted quotation to Client + Project |

### A1.6 Clients, Projects, Documents & WhatsApp
| Route / Area | View / Controller | Sections / Actions |
| --- | --- | --- |
| `/clients`, `/clients/{record}`, `/edit` | `workspace/projects/index.blade.php`, `show.blade.php`, `client-drawer.blade.php` | Directory, detail, edit, create repeat enquiry |
| `/projects`, `/projects/{record}`, `/edit`, `/context/projects` | `workspace/projects/*` | Directory, detail, edit, context switcher drawer |
| `/documents` | `workspace/documents/index.blade.php`, `table.blade.php` | Private vault list, **file upload**, signed download, archive |
| `/whatsapp/connections`, `/chats`, `/templates`, `/campaigns` | `whatsapp/*`, `components/wa/*` | QR/Cloud API connections, team inbox (send text/media/template, link lead, retry/fetch), templates CRUD/sync/duplicate, campaigns CRUD/audience/test/pause/resume (hidden/404 when `WHATSAPP_ENABLED=false`) |

### A1.7 Forms, Integrations, Settings, Billing, AI & Support
| Route / Area | View / Controller | Sections / Actions |
| --- | --- | --- |
| `/lead-forms`, `/archived`, `/{form}/edit`, `/drawer` | `leads/forms.blade.php`, `form-edit.blade.php`, `form-fields.blade.php` | Lead form builder, bulk actions, duplicate, archive/restore |
| `/call-questionnaires`, `/archived`, `/{form}/edit` | `leads/forms.blade.php` | Call questionnaire templates CRUD & share/revoke on leads |
| `/lead-forms/popup-designer` | `workspace/live/widget-studio.blade.php` | Popup color palettes & publish |
| `/integrations`, `/setup-lab`, `/{provider}` | `workspace/integrations/*` | Meta Ads, Google Ads, Website/WordPress capture, form mappings, test/check/discover/backfill, OAuth callback |
| `/settings/workspace` (+ `/export`), `/settings/appearance` | `workspace/settings.blade.php`, `appearance.blade.php` | Office hours, defaults, export, theme/color, **logo & favicon uploads**, document images, browser title |
| `/settings/company-profile` | `workspace/profile.blade.php` | Company profile & GST/address |
| `/settings/lead-statuses` | `workspace/live/statuses.blade.php` | Lead statuses & site visit statuses CRUD |
| `/settings/team-and-roles` | `workspace/team/index.blade.php` | Team members CRUD, send credentials, custom roles & permissions CRUD |
| `/settings/mobile-devices` | `workspace/mobile-devices.blade.php` | Connected Android devices list & **Revoke** button |
| `/settings/ai-connect` + `/api/v1/ai/*` | `components/ai-assistant.blade.php`, `AiConnectController` | AI provider setup/test, Aura drawer (ask, autofill, voice transcribe, apply) |
| `/account/billing`, `/billing`, `/billing/data` | `workspace/billing/*` | Plan upgrade, Razorpay checkout, bank transfer proof upload, invoices PDF, switch to free, studio data export |
| `/support/tickets`, `/help`, `/announcements` | `support/*`, `workspace/live/help.blade.php`, `announcements.blade.php` | Tickets CRUD/reply/**file upload**, knowledge base, announcements |

---

## A2. Role & Permission Audit (Verified from Code)

Verified against `laravel/app/Domain/Identity/Permission.php:88-157`, `AppServiceProvider.php:221-264`, `AuthorizeCrmWrite.php`, `SiteVisitWorkflow.php:49-50,112-120`, `TeamCalls.php`, `LeadAccess.php`, and `LeadController.php:706`.

### A2.1 Role Corrections / Confirmations
- **`owner`:** Confirmed — all 14 workspace permissions.
- **`manager`:** Confirmed — **Site Visits are EXCLUDED** from `manager` by default (`Permission.php:92` grants `boq.edit`, `boq.view`, `boq.lead`, `quotation.finalize`, `leads.edit`, `leads.view_all`, `leads.export`, `leads.delete`, `workspace.read`; `SiteVisitWorkflow::FIXED_REVIEWERS` is strictly `['owner', 'site_visitor_lead']`).
- **`sales`:** Confirmed — `leads.edit`, `workspace.read` (assigned leads only; no `view_all`, no BOQ, no site visits table).
- **`estimator`:** Confirmed — `boq.edit`, `boq.view`, `workspace.read`.
- **`boq_lead`:** Confirmed — `boq.edit`, `boq.view`, `boq.lead`, `workspace.read`.
- **`site_visitor`:** Confirmed — `site_visits.edit`, `workspace.read` (assigned visits only).
- **`site_visitor_lead`:** Confirmed — `site_visits.edit`, `site_visits.assign`, `site_visits.review`, `workspace.read`.
- **`viewer`:** Confirmed — `boq.view`, `workspace.read`.
- **Custom roles:** Stored in `workspace_roles`, mapped via `memberships.custom_role_permissions` (`Permission::matchesCustomList()` automatically adds `workspace.read`, adds `boq.view` if `boq.edit`/`boq.lead`, and adds `view_all`/`export`/`delete` leads if `company.manage`/`team.manage`).

### A2.2 Access Matrix (`V`=View, `C`=Create, `E`=Edit, `D`=Delete, `As`=Assign, `Ap`=Approve, `Ex`=Export, `—`=No access)

| Feature / Area | Owner | Manager | Sales | Estimator | BOQ Lead | Site Visitor | Site Visitor Lead | Viewer |
| --- | :---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| Dashboard / Home | V | V | V | V | V | V | V | V |
| Today's Work / Follow-ups | V/C/E | V/C/E | V/C/E (own) | — | — | — | — | — |
| Leads (list, detail, remarks, calls) | V/C/E/D/As/Ex | V/C/E/D/As/Ex | V/C/E (own) | — | — | — | — | — |
| Worked Leads / Activity Log / Reports | V/Ex | V/Ex | V (own) | — | — | — | — | — |
| Team Calls (`/team-calls/{lead}`) | — | — | — | V/C (BOQ) | V/C (BOQ) | V/C (Visit) | V/C (Visit) | — |
| Lead Distribution Rules | V/C/E/D | — | — | — | — | — | — | — |
| Site Visits (list/detail/GPS/photos/notes) | V/C/E/As/Ap | — | C (book unassigned via call/lead only) | — | — | V/E (own) | V/E/As/Ap | — |
| Site Visit Settings | V/E | — | — | — | — | — | — | — |
| BOQ List / Builder / Versions | V/C/E/As | V/C/E/As | — | V/C/E (own) | V/C/E/As | — | — | V |
| Rate Catalogue / Categories / Templates | V/C/E/D/Ex | V/C/E/D/Ex | — | V/C/E/D | V/C/E/D | — | — | V |
| Quotations & Approval | V/C/E/Ap/Ex | V/C/E/Ap/Ex | — | V/C/E | V/C/E/Ap | — | — | V |
| Convert Quote → Client & Project | C | C | — | — | — | — | — | — |
| Clients & Projects | V/E | V/E | V (own) | V | V | — | — | V |
| Documents Vault | V/C/D (arch) | V/C/D (arch) | — | V/C | V/C | — | — | V |
| WhatsApp Inbox / Connections / Campaigns | V/C/E | V/C/E | V/C (scoped) | — | — | — | — | — |
| Lead Forms / Questionnaires / Popup Designer | V/C/E/D | — | — | — | — | — | — | — |
| Integrations (Meta/Google/Webhooks) | V/C/E/D | — | — | — | — | — | — | — |
| Workspace / Appearance / Profile / Statuses | V/E | — | — | — | — | — | — | — |
| Team & Roles | V/C/E/D | — | — | — | — | — | — | — |
| Mobile Devices (`/settings/mobile-devices`) | V/D (all) | V/D (all) | V/D (own) | V/D (own) | V/D (own) | V/D (own) | V/D (own) | V/D (own) |
| Plan & Billing / Data Export | V/C/E/Ex | — | — | — | — | — | — | — |
| Support Tickets | V/C/E | — | — | — | — | — | — | — |
| Help / Announcements / Notifications | V | V | V | V | V | V | V | V |

### A2.3 Plan & Subscription Restrictions
- **Lapsed/Suspended Subscription (`AuthorizeCrmWrite.php:51-63`):** All CRM writes (leads, calls, follow-ups, visits, forms, widgets, team calls) are blocked server-side with `403 ENTITLEMENT_DENIED` (JSON) or redirect/error (HTML).
- **Plan Feature Flags (`plan_versions`):** `mobile_app` (gates mobile device token & call log sync), `site_visit`, `boq_pdf_only`, `meta_integration`, `google_integration`, `conversion_api`, `personal_whatsapp`, `whatsapp_business_api`, `automation_level`.

### A2.4 Server-vs-UI Audit Flags
1. **`/settings/mobile-devices` is server-protected (`GET`/`DELETE`) but NOT linked in `UiCatalogue.php` sidebar yet** — users cannot discover it without a direct URL. Add under **More → Mobile Devices** (and sidebar).
2. **`LeadController::show()` enforces `commercial` tab with `abort_if(!$canSeeBoq, 403)`**, and all other tabs inherit `EditLeads` + `authorizeLeadAccess`. Confirmed safe.
3. **`phone.css` currently shrinks controls below 48px** (`--control-height: 36px`, `--header-height: 52px`, topbar icons `34×34px`). Must be upgraded to `>= 48px` touch targets in mobile CSS override.

---

## A3. Permission-Driven Mobile Bottom Navigation

Navigation is built strictly from **permissions / gates** (never role names), reusing `App\Support\BottomNav` so custom roles automatically receive the right tabs (max 5 including **More**):

| Typical Role | Resulting Tabs (from permissions) | Notes |
| --- | --- | --- |
| `sales` (`leads.edit`, no `leads.view_all`) | **Today** · **Leads** · **Follow-ups** · **More** *(+ Calls once gap G1 built)* | Calls tab MUST be hidden until the Calls list endpoint exists (see A7-G1). |
| `owner` / `manager` (`leads.view_all` + `leads.edit`) | **Home** · **Leads** · **Reports** · **More** *(+ Team shortcut under More or tab when `team.manage`)* | Note: `manager` lacks `team.manage` (`Permission.php:92`), so **Team** tab shows only for `team.manage` (Owner / custom role). |
| `site_visitor` (`site_visits.edit`) | **Today** · **Visits** · **More** | Direct access to assigned visits. |
| `site_visitor_lead` (`site_visits.edit` + `assign`/`review`) | **Today** · **Visits** · **Reviews** · **More** | Shows active review queue badge. |
| `estimator` (`boq.edit`, no `boq.lead`) | **Work** · **BOQs** · **Quotes** · **More** | Links to `/boqs`, `/boq-builder`, `/quotations`. |
| `boq_lead` (`boq.edit` + `boq.lead`) | **Work** · **Assign** · **BOQs** · **Quotes** · **More** | Assign tab opens BOQ desk hand-over/maker queue. |
| `viewer` (`boq.view` only) | **Home** · **BOQs** · **More** | Read-only. |
| **Custom role** | First 4 permitted primaries by priority + **More** | Always falls back gracefully to **Home** + **More**. |

---

## A4. Mobile Screen Specifications (360px Wireframes)

Common rules on all screens: `48px+` touch targets, `16px` input font (prevents Android zoom), single-column stacked cards, sticky `56px` app header, fixed bottom nav (`64px` + safe-area), Android back button closes top-most bottom sheet/drawer before navigating.

### A4.1 Today (Sales / Visits / Work)
- **Purpose:** Single daily action queue at a glance.
- **Sections in order:** Greeting + status chip → 2×2 compact KPI grid (Overdue follow-ups, Due today, Untouched leads, Visits today — *missed calls card added only after A7-G1*) → Priority list cards (one-tap **Call** / **Log**) → Pull-to-refresh hint.
- **Primary action:** Tap card to open Call Outcome sheet or Visit detail.
- **Secondary actions:** Snooze 2h, Mark done, Filter chips (`All`, `Overdue`, `Today`, `Scheduled`).
- **States:** Empty ("All caught up for today"), Loading (skeleton cards), Error (retry banner), Offline (banner: "No internet — reconnect to update").
```text
+----------------------------------+
| [=] Today          [Q] [Bell]    |  56px
+----------------------------------+
| [Overdue: 4]     [Due today: 7]  |
| [Untouched: 3]   [Visits: 2]     |
+----------------------------------+
| (All) (Overdue) (Today)          |  scroll chips
+----------------------------------+
| Ravi Sharma          OVERDUE 2h  |
| 3BHK Kitchen · Follow-up         |
| [ Call ]  [ WhatsApp ]  [ Log ]  |  48px btns
+----------------------------------+
| [Home][Leads][Follow-ups][More]  |  64px nav
+----------------------------------+
```

### A4.2 Leads List (`/leads`)
- **Purpose:** Fast browse, search, filter, and one-tap dial/message.
- **Sections:** Search bar (48px) → Horizontal filter chips (status/view + `Filter` sheet trigger) → Lead cards (Name, Status badge, Phone, Last call outcome chip, Follow-up chip, Owner initial) → Floating `+` Add Lead button (48–56px).
- **Primary action:** Tap card → Lead Detail.
- **Secondary actions:** One-tap `Call` (`tel:`), `WhatsApp` (`wa.me`), `Log` (opens Call Outcome bottom sheet).
- **States:** Empty ("No leads match these filters" + Reset), Loading (4 card skeletons), Error (inline retry), Offline (read-only banner).
```text
+----------------------------------+
| [=] Leads       [Export] [Bell]  |
+----------------------------------+
| [ Search name or phone...      ] |  48px
| (All)(Active)(My)(Overdue)[Filt] |
+----------------------------------+
| Anita Verma             [NEW]    |
| +91 98765 43210 · Meta Ads       |
| Last: RNR · Follow-up: Today 4pm |
| [  Call  ] [ WhatsApp ] [ Log ]  |  48px
+----------------------------------+
|                              (+) |  FAB + Lead
| [Home][Leads][Follow-ups][More]  |
+----------------------------------+
```

### A4.3 Lead Detail (`/leads/{lead}`)
- **Purpose:** Full lead context with thumb-reachable actions and combined call timeline.
- **Sections:** Back + Name + Status pill header → Scrollable 8 tabs (`Overview`, `Conversations`, `WhatsApp`, `Requirements`, `Site Visit`, `BOQ`, `Client`, `Project` — `BOQ` hidden if `!boq.view`) → Active tab content → **Sticky bottom action bar** (`Call`, `WhatsApp`, `Follow-up`, `Note`).
- **Timeline clarity:** Manual call outcomes (`lead.call`) carry a **"Manual"** badge; synced Android calls (`call_logs`) carry a **"Synced"** badge with direction icon, duration (`2m 25s`), SIM slot, and IST timestamp.
```text
+----------------------------------+
| [<-] Anita Verma         [NEW v] |
| +91 98765 43210 · Meta · Owner   |
+----------------------------------+
| Overview | Conv | WA | Req | ... |  scroll tabs
+----------------------------------+
| [Synced] Outgoing · 2m 25s       |
| 30 Dec, 3:45 pm · SIM 1          |
+----------------------------------+
| [Manual] Interested · Picked     |
| "Wants 3BHK quote next week."    |
+----------------------------------+
| [Call] [WA] [Follow-up] [Note]   |  sticky 56px
+----------------------------------+
```

### A4.4 Call Outcome Bottom Sheet
- **Purpose:** Log call outcome in under 15 seconds right after dialing.
- **Controls (only existing fields):** `tel:` **Dial now** button → Segmented toggle (`Connected` / `Not connected`) → Disposition chips grid (48px) → Notes textarea → Follow-up preset chips (`1h`, `2h`, `Tomorrow`, `2d`, `3d`, `Custom`, `None`) → Expandable optional cards: `Schedule Site Visit`, `No Visit Needed`, `Confirm BOQ`, `Prepare Questionnaire / Rejection Feedback` → Sticky `Save Call` button.
```text
+----------------------------------+
| ---  Log call · Anita Verma  [X] |  drag handle
+----------------------------------+
| [       Dial +91 98765...      ] |  48px
| [  Connected  ] [Not connected]  |
| (Interested) (Meeting) (Info)    |
| (Call Back) (Not Int.) (Budget)  |
| [ Outcome note...              ] |
| Follow-up: (1h)(Tomorrow)(None)  |
| [ ] Schedule site visit          |
| [ ] Confirm BOQ                  |
+----------------------------------+
| [          Save call           ] |  sticky 48px
+----------------------------------+
```

### A4.5 Add / Edit Lead, Follow-ups, Calls & Team Calls
- **Add / Edit Lead:** Bottom sheet / full-height modal with stacked single-column fields (Name, Phone, Email, Source, Requirements, Attribution collapsed).
- **Follow-ups (`/follow-ups`):** Overdue / Today / Upcoming / Snoozed chips; cards with lead name, due time, priority badge, `Call`, `Snooze 2h`, `Done` buttons.
- **Calls list:** **See A7-G1** — dedicated workspace Calls list route does **not** exist yet; do not ship a broken tab until implemented.
- **Team Calls (`/team-calls/{lead}`):** Bottom sheet for BOQ/Visit teams only (`Dial now`, `Picked`/`Not picked`, team status chips, remark, last 10 team calls).

### A4.6 Site Visit Flow (`/site-visits/*`)
- **List (`/site-visits`):** Chips (`All`, `Active`, `Completed`, `Reviews` if reviewer) + visit cards showing address, time, visitor, status badge.
- **Execution workspace (`/site-visits/{lead}/{task}`):** Step progress bar (`Confirm` → `Start` → `Reach (GPS)` → `Check-in` → `Photos & Notes` → `Submit`) → Primary full-width sticky action button for current step → Cards for GPS check (`gps.js`), site photos (`<input type="file">` + `photo-shrink.js`), measurements list, questionnaires, remarks, voice command.
- **Review mode (`site_visitor_lead`/`owner`):** Approve or Request Follow-up sticky footer.

### A4.7 BOQ List, Builder, Approval & Quotation View
- **BOQ List (`/boqs`):** Lead cards with status pill, maker name, quote count, `Open BOQ` button.
- **BOQ Builder (`/boq-builder`):** Room/group accordions, compact line cards (item, qty, unit, amount), tap line → full-height editor sheet, sticky bottom total bar + `Prepare Quotation`.
- **Quotation View & Share (`/quotations/{quote}`):** Summary card, status badge, approval actions (`Approve` / `Return` for `boq.lead`/`quotation.finalize`), `Download PDF`, `Send Email`, `Share Link`, `WhatsApp` button, `Print`.

### A4.8 Clients, Projects, Documents, WhatsApp, Notifications, Search, Settings, Mobile Devices & More
- **Clients / Projects:** Simple searchable card lists with detail summary cards & edit sheet.
- **Documents:** File cards (name, type, scan status, size), upload button, signed download link, archive.
- **WhatsApp Inbox (`/whatsapp/chats`):** Mobile single-pane toggle (Conversation list → Full-screen chat thread with Android back returning to list, sticky composer with text/attachment/template).
- **Notifications / Global Search:** Full-screen sheets with 48px rows and quick clear/mark-read.
- **Mobile Devices (`/settings/mobile-devices`):** Device cards (name, member, ID, last used, expiry) + red `Revoke` button with confirm dialog.
- **More Menu:** Grouped 52px tappable rows filtered by permissions (only links the user can open): Secondary modules, Settings, Mobile Devices, Billing (Owner only), Help, Switch Company, Sign Out.

---

## A5. Component Library (Reusing Existing Blade & CSS)

| Component | Variants / States | Existing Reuse |
| --- | --- | --- |
| App Header | Root (menu + title + search + bell) / Detail (back + title + menu) | `.topbar`, `phone.css` (upgrade height `52px→56px`, icons `34px→48px`) |
| Bottom Nav | 3–5 permission-driven items + safe-area | `components/bottom-nav.blade.php`, `App\Support\BottomNav`, `phone-navigation.css` |
| Card | Default, Compact KPI, Alert/Overdue | `components/card.blade.php`, `components/kpi-card.blade.php`, `cards.css`, `kpi-cards.css` |
| Filter Chip | Default, Selected, Scrollable rail | `components/filter-chip-group.blade.php` |
| Status Badge | Neutral, Info, Success, Warning, Danger | `components/badge.blade.php` |
| List Row | Avatar/icon + 2-line text + trailing action/chevron | `.nav-link`, `.ld-pro-entry` |
| Bottom Sheet | Drag handle, sticky footer, Android back closes first | `components/drawer.blade.php`, `drawers.css` (add `@media < 768px` bottom-anchor rules) |
| Sticky Action Bar | 2–4 equal thumb buttons + safe-area | New small `.mobile-action-bar` utility in `phone.css` |
| Floating Add Button | Primary circular 56px FAB above bottom nav | Reuse `.bottom-nav-link.is-centre` styling pattern |
| Tabs | Scrollable horizontal pill/underline bar | Existing lead detail tabs + `phone.css` |
| Form Controls | 48px inputs/selects/textareas, 16px text, error inline | `components/input.blade.php`, `components/date-time-input.blade.php`, `fields.css` |
| Toast | Success, Warning, Error (auto-dismiss 4s) | `components/feedback.blade.php` |
| Confirm Dialog | Standard, Danger (Revoke/Delete) | `<dialog class="confirm-dialog">` in `workspace-panel.blade.php` |
| Skeleton | Card, List row, KPI shimmer | `components/page-skeleton.blade.php`, `page-skeleton.css` |

---

## A6. Keep or Move Matrix (Nothing Silently Removed)

| Classification | Items & Reason |
| --- | --- |
| **Primary (Bottom Nav / Core Mobile)** | Today/Dashboard, Leads list & detail, Call Outcome sheet, Follow-ups, Site Visit execution & review, BOQ list/builder/quotations (for BOQ roles), WhatsApp chats, Notifications, Global Search |
| **Under More (Accessible on Phone)** | Worked Leads, Clients, Projects, Documents, Activity Log, Reports & Analytics, Cost Reports, Team Calls, Rate Catalogue, BOQ Templates, Categories, Mobile Devices (`/settings/mobile-devices`), Company Profile, Announcements, Support Tickets, Knowledge Base, Billing (Owner), Switch Company, Sign Out |
| **Desktop-only (Banner notice, still reachable if opened)** | Lead Distribution rule builder, Popup Form Designer, Lead Form & Questionnaire visual builder, Integrations Setup Lab & OAuth mapping tables, Theme/Appearance asset uploader, Bulk CSV Rate Catalogue import, Multi-column print preview editing (reason: wide multi-column builders/drag-and-drop are poor UX on 360px phones; keep links working without deletion) |

---

## A7. Gaps (Missing Data, Queries or Endpoints)

1. **G1 — Dedicated Calls list & Missed Calls count:** No workspace route or query returns a combined list of manual (`lead.call`) + synced (`call_logs`) calls or a missed-call count for the **Today** screen or a **Calls** bottom-nav tab. *(Unmatched calls are NOT stored, so any Calls screen must only show matched/ambiguous `call_logs` and `lead.call` entries.)*
2. **G2 — `UiCatalogue.php` link for Mobile Devices:** `/settings/mobile-devices` exists and works, but is missing from the sidebar/More menu.
3. **G3 — Android Back Button & Sheet Stack:** Existing `<dialog>`/`drawer.js` needs a lightweight `history.pushState`/`popstate` hook so Android hardware/gesture back closes open bottom sheets before navigating away.
4. **G4 — Camera `Permissions-Policy`:** `HostBoundary.php:95` sets `camera=()` on Workspace. WebView camera capture via `getUserMedia` requires changing to `camera=(self)` (note: `<input type="file" capture>` depends on Android `WebChromeClient.onShowFileChooser`).
5. **G5 — Offline banner / read-only detection:** No `navigator.onLine` toast/banner module exists yet.

---

## Open Questions for Project Owner

1. Should we add the **Calls list** endpoint (`G1`, matched/ambiguous synced calls + manual calls only) so Sales gets the **Calls** bottom-nav tab, or keep the 4-tab bar (**Today · Leads · Follow-ups · More**) for v1?
2. Should **Camera** inside Site Visits be enabled via `Permissions-Policy: camera=(self)` (`G4`)?
3. Should **Desktop-only** builders (Distribution, Form Builder, Popup Designer) show a slim "Best viewed on desktop" banner on phones while remaining usable, or redirect to a desktop-recommended card?
4. For **More → Mobile Devices** (`G2`), should every workspace role see it (their own tokens) and Owner/Manager see all workspace tokens (matching the current server rule)?

---

## Small-Step Build Order (After Approval)

1. **Step 1 — Foundations:** Upgrade `phone.css` breakpoint to `< 768px`, raise touch targets to `>= 48px`, add `.mobile-action-bar` & bottom-sheet styles, add `popstate` back-button support for drawers/sheets.
2. **Step 2 — Navigation & Discovery:** Upgrade `App\Support\BottomNav` to pure permission-based tabs (all 7 role combinations + custom roles), add `/settings/mobile-devices` to `UiCatalogue.php` More menu, add offline banner.
3. **Step 3 — Core Sales Flow:** Mobile Lead cards, search/filter sheet, sticky Lead Detail action bar, combined labelled timeline (`Manual` vs `Synced`), Call Outcome bottom sheet, Today & Follow-ups card views.
4. **Step 4 — Field Site Visits:** Step-based mobile execution cards, sticky step CTA, photo upload/GPS ergonomics, review queue cards.
5. **Step 5 — BOQ, Quotes & Comms:** Mobile BOQ list/builder summary bar, Quotation review/share card, single-pane WhatsApp inbox toggle.
6. **Step 6 — Polish & Verification:** Visual check at 360px & 390px across every role, verify zero desktop regressions at 1280px+, run Pest + Pint + Vite build checks.
