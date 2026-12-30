# Full User Panel audit

20 December 2026 · Atelier BOQ local User Admin · Asia/Kolkata

## Verdict

The active theme renders consistently across the tested User Panel pages. The main issues are in workflows that span screens or dates. Cost Reports can misstate historical margin and budget, the work queues use different definitions of today and overdue, and CRM archive, close and restore actions can change open work or assignment counts in different ways.

This audit covers the User Admin sidebar and representative nested flows. The earlier Reports & Analytics audit is included as a linked appendix. Review labels below distinguish facts observed in Chrome or MySQL from source-confirmed paths and business rules that need a decision.

## UI and theme coverage

Chrome opened **37 destinations** with the local workspace account. All returned HTTP 200 and rendered a main heading. The scan checked rendered layout at **1440 px and 390 px**. The browser found no page-level horizontal overflow beyond 2 px, no unstyled native controls under the scan rules, and no underlined visible content links in that sample. At desktop width the scan inspected computed styles for **522 link instances and 243 input, select or textarea instances**. These are observations across rendered pages, including repeated controls. The scan did not navigate every link or submit every form.

| Area | Screens opened and checks |
|---|---|
| Navigation and work | Dashboard, CRM Overview, Today's Work, Follow-ups & Tasks, Activity Log and Reports & Analytics. Reviewed AJAX and time labels using the prior targeted tests and fresh desktop/mobile render checks. |
| CRM | Leads, lead detail, Worked Leads, Site Visits, Archive, Auto Distribution, Lead Statuses, Lead Forms, Call Questionnaires and Popup Form Designs. |
| Costing and sales | BOQ Builder, existing BOQ editor, Quotations, Rate Catalogue, Categories & Subcategories, BOQ Templates and Cost Reports & Margins. |
| Delivery | Clients and Projects directories. Record-specific variants depend on the local account's available data. |
| Administration | Integrations, Meta connector detail, Company Profile, Workspace Settings, Theme & Appearance, Team & Roles, AI Connect, Plan & Billing and Account Security. |
| Support | Help Center, Support Tickets and Announcements. |
| Mobile drawers | New Lead, Activity filters, Report filters and Add co-worker opened successfully at 390 px. The measured visible form controls fit inside the viewport. |

**UI finding U01 · Lead detail type size** — Some journey and attribution labels use 11 px and the information icon glyph uses 10 px. The workspace checklist expects at least 12 px where feasible. For the information glyph, check the full clickable hit area separately from the visual icon. Verify size and contrast across palette presets before applying a global size adjustment. [Lead detail styles](../laravel/resources/css/lead-detail.css#L3200), [Theme checklist](../README-checklist.html#L314).

**UI finding U02 · Mobile header overlap** — **Observed at 390 px** on Dashboard, Leads, BOQ Builder, Cost Reports, Billing and Appearance. The top-bar search control covers part of the date/time text. There is no page overflow because the items overlap inside the header. Give the date/time and actions separate responsive space and verify the longest visible date. [Workspace header](../laravel/resources/views/layouts/workspace-panel.blade.php#L64), [Header styles](../laravel/resources/css/reference-home.css#L700).

**UI finding U03 · Cost KPI labels truncate on mobile** — **Observed at 390 px.** Direct execution cost and quotation total labels are ellipsized in the two-column grid. On mobile, the user's ability to distinguish pre-tax and tax-inclusive figures depends on those labels. Allow the full labels to wrap or use a narrower-width layout with more label space. Verify long labels and large INR values outside Reports & Analytics as well. [KPI styles](../laravel/resources/css/metric-cards.css#L88).
## Past · history and saved records

| ID | Severity | Finding | Evidence and acceptance |
|---|---|---|---|
| P01 | High | **Historical Cost Reports use current BOQ cost.** | **Source-confirmed.** Customer quote snapshots contain public data, while cost reporting expects private totals and room/trade fields. The fallback uses the working BOQ cost. A later cost edit can modify the margin or leave old room and trade breakdowns blank. Read the linked immutable internal BOQ version, and prove Quote V1 stays unchanged after V2 costs change. |
| P02 | High | **Older quotes can open with missing cost figures.** | **Source-confirmed.** The selected historical quote is looked up, but reporting data comes from up to 100 recent quotes before selection. Older records can have a heading and empty figures. Query the selected record directly and make KPI coverage match its selected scope. |
| P03 | High | **Historical CRM totals can change after a period closes.** | **Reproduced in prior local MySQL audit.** Later calls can affect an old cohort funnel, status changes change earlier close counts, and archiving removes converted value from all-time booked totals. Define an as-of close view or label the live cohort clearly and preserve historical booked results. |
| P04 | Medium | **Worked Leads date filters behave like last-touch filters.** | **Source-confirmed.** Dials are aggregated before filtering by latest event date. A Wednesday touch can remove the lead from Monday's window, and Wednesday still counts Monday calls. Make Last touched explicit or calculate period totals from in-range events. Verify event time and displayed actor align for backfilled events. |
| P05 | Medium | **Distribution SLA history can change after a rule edit.** | **Source-confirmed.** Completed work is classified against current rule targets and lead assignment. Snapshot completed owner and SLA target so changing or deleting a rule preserves earlier performance. |
| P06 | Medium | **Removing an integration can erase delivery history.** | **Source-confirmed, retention policy.** Deleting the connection cascades to form mappings, receipts and conversion delivery records. Decide which data is retained, what happens to pending attempts, and make the removal confirmation explicit. |
| P07 | Medium | **Activity history changes after permanent lead deletion.** | **Source-confirmed, retention policy.** The Lead Directory removes the lead activity history on permanent deletion. Activity Log and Reports also handle archived leads differently. Decide retention and report both operational and retained history consistently. |

Sources — [Cost Reports query and snapshot use](../laravel/app/Http/Controllers/Workspace/LiveWorkspaceController.php#L177), [Quotation snapshot](../laravel/app/Domain/Boq/BoqQuotations.php#L94), [Analytics timeline audit](user-admin-reports-business-logic-audit-2026-12-20.md), [Worked Leads query](../laravel/app/Http/Controllers/Workspace/WorkedLeadsController.php#L57), [Distribution SLA query](../laravel/app/Domain/Crm/LeadDistributor.php#L1474), [Integration removal](../laravel/app/Http/Controllers/Workspace/LeadIntegrationsController.php#L2137), [Integration schema](../laravel/database/migrations/2026_12_15_193500_create_lead_integrations_tables.php#L37), [Lead deletion](../laravel/app/Domain/Crm/LeadDirectory.php#L804).

## Present · current operational figures and actions

| ID | Severity | Finding | Evidence and acceptance |
|---|---|---|---|
| C01 | High | **Cost Reports can show a misleading Within budget result.** | **Source-confirmed.** The headline compares all evaluated BOQ budgets with available quote values when any quote exists, including separate alternatives. Incomplete BOQs can show green because uncalculated lines are excluded from the amount. Reconcile budget, cost and selling price on the same record set and mark incomplete figures as provisional. |
| C02 | High | **Accepted quotation amount goes missing before conversion.** | **Reproduced in prior local MySQL audit.** Sent amount counts in pipeline, disappears on acceptance, and returns only after project conversion. Add an Accepted pending conversion metric or agree acceptance is the booking event. |
| C03 | Medium | **BOQ handoff rules vary by entry point.** | **Source-confirmed.** The per-lead builder checks transfer, archive and conversion state. Quotations still offers Start Lead BOQ through the older create path. A new BOQ can stay absent from the transferred queue. Define handoff consistency across supported entry points and check legacy records remain accessible. |
| C04 | Medium | **Today’s Work count and list can disagree.** | **Source-confirmed.** The today count has a start-of-day bound. The Today’s Work list can include overdue items from earlier days, while the Follow-ups Hub applies both bounds. Show Today and Overdue separately or include matching totals for the combined list. |
| C05 | Medium | **A closed lead can retain future open tasks depending on how it was closed.** | **Source-confirmed, workflow policy.** Negative call disposition cancels open tasks, while closing through the pipeline updates stage and can leave tasks open. Use one closing policy and test both entry points, including intentional exceptions. |
| C06 | Medium | **Team invite can report delivery even when mail fails.** | **Source-confirmed.** The invitation workflow can catch transport failure while the controller returns an email-sent message. Seat allocation precedes delivery. Report queued, sent or failed accurately and give the owner a retry or revoke path. |
| C07 | Medium | **Export and on-screen filters do not always describe the same rows.** | **Source-confirmed.** Reports user search hides browser rows while filtered export uses server-side filters. Analytics and Activity Log also use different permissions for export. Preserve tenant isolation and confirm intended aggregate export policy for Sales. |
| C08 | Medium | **Client document upload can reserve quota without a stored file.** | **Source-confirmed failure path.** The quarantined row and reservation commit before file storage. Scan recovery requires a file and cannot resolve a missing object. Clean up failed reservations, expose a recoverable error and test storage interruption with retained quota totals. |
| C09 | Low | **Billing access to older orders is limited in the main card.** | **Source-confirmed.** The billing card is explicitly recent and shows up to ten orders, with no paging in that card. Known order references have a detail path. Confirm how a workspace owner should discover earlier invoice and order records before promising a complete account ledger. |
| C10 | Medium | **Workspace settings cannot edit default quotation terms.** | **Source-confirmed and seen in an earlier feature run.** The settings logic validates and saves quotation terms, but the workspace settings page exposes the footer alone. A user can change terms inside a BOQ. Workspace defaults should be editable and persist in the settings UI. [Settings domain](../laravel/app/Domain/Crm/WorkspaceSettings.php#L28), [Workspace settings form](../laravel/resources/views/workspace/settings.blade.php#L6), [Prior failing assertion](../laravel/tests/Feature/V61UiParityAdditionsTest.php#L116). |
| C11 | Low | **Closed-ticket reply gives the wrong recovery guidance.** | **Source-confirmed.** If the ticket closes before reply submission, the error suggests reopening. Workspace users need to start a new ticket in this state. Show the action available to their role. [Support reply handling](../laravel/app/Domain/Support/SupportTickets.php#L146). |
Sources — [Cost aggregation](../laravel/app/Http/Controllers/Workspace/LiveWorkspaceController.php#L536), [Budget presentation](../laravel/resources/views/workspace/live/reports.blade.php#L10), [BOQ entry points](../laravel/app/Http/Controllers/Workspace/BoqWorkspaceController.php#L47), [Quotation action](../laravel/resources/views/workspace/quotations/index.blade.php#L159), [Work date bounds](../laravel/app/Http/Controllers/Workspace/LiveWorkspaceController.php#L88), [Call disposition](../laravel/app/Http/Controllers/Workspace/LeadActivityController.php#L327), [Lead pipeline](../laravel/app/Domain/Crm/LeadDirectory.php#L668), [Team invite response](../laravel/app/Http/Controllers/Workspace/TeamRoleController.php#L86), [Invite delivery](../laravel/app/Domain/Tenancy/WorkspaceRoles.php#L294), [Client documents](../laravel/app/Domain/Crm/ClientDocuments.php#L64), [Billing orders](../laravel/app/Http/Controllers/Workspace/BillingOrderController.php#L81).

## Future · due dates, retries and lifecycle

| ID | Severity | Finding | Evidence and acceptance |
|---|---|---|---|
| F01 | High | **CRM Overview and the hub disagree on the IST day.** | **Source-confirmed.** CRM Overview uses the UTC default for start of day. The hub converts IST midnight to UTC. Verify the same task just before/after IST midnight and during early IST morning across CRM Overview, Today's Work, Follow-ups and Reports. |
| F02 | High | **Restoring archived leads can exceed FIFO capacity.** | **Source-confirmed.** Archiving assigned lead A can dispatch queued B. Restoring A retains its assignment without a capacity check. Test a rep with one slot and decide whether restoration queues, reassigns or requires an explicit override. |
| F03 | Medium | **Future scheduled work can disappear and later return overdue.** | **Source-confirmed.** Archiving hides linked tasks from the work listing while task rows remain open. Scheduling domain accepts an archived lead, and restore exposes prior open tasks again. Define hold, cancel or restore behavior and align it with task creation validation. |
| F04 | Medium | **Snooze and overdue differ across lists.** | **Previously reproduced for Reports and Follow-ups Hub.** Report Upcoming includes tomorrow and Report Total Open includes snoozed items. Hub separates tomorrow and excludes active snoozes from All Open. Leads callback calculations can still surface snoozed work as overdue. Adopt shared bucket rules and test snooze expiry. |
| F05 | Medium | **Schedule form copy and server policy differ.** | **Source-confirmed.** UI says Today or Future, while the scheduling action validates date syntax without enforcing a lower bound. Decide whether authorized backdating is intended. The New Work picker shows recent leads only, so older leads require the Lead Detail path. |
| F06 | Medium | **Quote expiry and private approval rules need one contract.** | **Source-confirmed, policy decision.** Expired sent quotes can remain in pipeline and manual approval has its own rule. Verify whether expiry blocks acceptance, or whether an authorized override and a separate expired pipeline bucket are required. |
| F07 | Medium | **Invited seats can stay reserved after link expiry.** | **Source-confirmed, policy decision.** Invite links are signed for seven days, with no matching expiry release in the examined membership workflow. Decide whether an expired invite should continue reserving a seat, then test expiration, resend, revoke and plan capacity. |
| F08 | Medium | **Restoring an archived questionnaire can revive a shared link.** | **Source-confirmed, policy decision.** Archive hides the form from the public route. Existing unrevoked links can become usable after restore if they have not expired. Decide whether archive should revoke outstanding links. [Share handling](../laravel/app/Domain/Crm/LeadForms.php#L131), [Public lookup](../laravel/app/Http/Controllers/Website/PublicQuestionnaireController.php#L59). |

Sources — [Workspace default timezone](../laravel/config/app.php#L68), [CRM Overview dates](../laravel/app/Http/Controllers/Workspace/CrmDashboardController.php#L24), [Hub buckets](../laravel/app/Http/Controllers/Workspace/LiveWorkspaceController.php#L88), [Archive and restore](../laravel/app/Domain/Crm/LeadDirectory.php#L769), [Assignment capacity](../laravel/app/Domain/Crm/LeadDistributor.php#L1625), [Scheduling domain](../laravel/app/Domain/Crm/LeadWork.php#L101), [Work form](../laravel/resources/views/workspace/live/work.blade.php#L100), [Quotation validity](../laravel/app/Domain/Boq/QuotationDelivery.php#L388), [Invite link](../laravel/app/Domain/Tenancy/WorkspaceRoles.php#L371).

## Fix order

1. **Financial history and workload consistency.** Fix reproducibility of booked revenue and historical margin, reconcile quote and budget totals, use one IST boundary and guard FIFO capacity.
2. **Lifecycle rules.** Align archive, close, restore, snooze, BOQ handoff and invitations across entry points. Preserve state history when integrations or records are removed according to agreed retention.
3. **Theme and operational regression.** Recheck representative form saves, narrow table overflow, contrast, keyboard focus and thumbnail/detail views under alternative palettes. Add server-side export parity and large-data checks.

## Evidence and scope limits

- Fresh authenticated Chrome check across 37 destinations. Three nested entries used populated lead, BOQ and Meta connector records. Four dialogs were opened read-only. Live provider delivery, Razorpay settlement, SMTP transmission and destructive actions were excluded.
- The broad MySQL run covered 29 feature test files. **150 of 152 tests passed with 3,122 assertions.** Both failures reproduced when run alone. The Sales sidebar test expects only two Overview links, while the current menu adds Follow-ups & Tasks, Activity Log and Reports & Analytics. Reconcile its expectation with the current personal-scope access contract. The multi-visit badge test expects a hard-coded 20 December 16:00 IST appointment to remain Pending after the wall clock passed it. An isolated copy of the visit test passed 40 assertions when the IST clock was frozen before the appointment. The original suite remains red until its time fixture and the sidebar expectation are updated. [Sidebar assertion](../laravel/tests/Feature/WorkspaceRbacAndSidebarTest.php#L43), [Visit assertion](../laravel/tests/Feature/LeadDeduplicationAndDirectoryUiTest.php#L273).
- Six mobile snapshots were reviewed visually. The four tested drawers were rechecked after their opening animation and the measured controls fit. Browser evidence covers the active workspace palette.
- Earlier audits contain AJAX filter interactions and the 17 Reports-specific findings with their isolated MySQL reproductions. [Shared AJAX audit](user-admin-ajax-filter-audit-2026-12-20.md), [Reports audit](user-admin-reports-business-logic-audit-2026-12-20.md).
- Source findings and policy items require targeted regression tests when fixed. The 50-lakh analytics preview is synthetic and establishes no real database throughput result.
- No application changes or deployment made by this audit.


## Local remediation · 21 December 2026

The findings above describe the audited baseline. Local remediation covers the following workflows.

| Findings | Change |
|---|---|
| P01, P02, C01, C03 | Cost Reports use the saved internal BOQ version linked to each quotation. Historical quotations can be selected directly. The report identifies provisional budgets when cost inputs are incomplete. Creating a BOQ from Quotations follows the lead handoff rules, and existing BOQs remain accessible. |
| P03, C02, C07 | Reports use the selected IST period for dated milestones, preserve archived bookings, show accepted value pending conversion, and apply the assigned-user search on the server for both visible totals and filtered exports. Sales retains personal aggregate report and export access. |
| P04, C04, F01, F04, F05 | Worked Leads counts dated activity inside the selected window. CRM Overview, Today's Work, Follow-ups and live Analytics share IST day boundaries and queue rules. Today, overdue, tomorrow and snoozed work have separate treatment. The work form can find older leads and manual scheduling validates past dates. |
| P05, C05, F02, F03 | Distribution completion records the responsible owner and SLA at closure. Closing an unconverted lead cancels its remaining open work. Archiving holds existing work and blocks new scheduling. Restore checks assignment capacity and keeps original due dates. |
| P06, P07 | Disconnecting an integration retains previous receipts, mappings and deliveries. Lead archive keeps CRM history. Permanent lead deletion explicitly removes that lead's history. |
| C06, C08, C09, C10, C11, F07, F08 | Invite feedback reflects delivery status and expired invitations release seat reservations. A failed document write releases the storage reservation. Billing history is paginated, default quote terms are editable, closed support tickets point users to a new ticket, and archived questionnaires revoke old public links. |
| F06 | Quotation expiry includes the stated validity day in IST. Expired sent quotations remain in history and cannot be accepted, sent or shared. |
| U01–U03 | Lead Detail labels and information hit area are larger. Mobile header controls fit at narrow widths and Cost Reports KPI labels can wrap. |

Historical dashboard stage and assignment labels still use current lead metadata. Dated milestones use event timestamps. Old records without a saved BOQ cost version or completion SLA snapshot cannot supply those historical figures. The two additive migrations were applied to the local and test MySQL databases. Live SMTP, external provider delivery, Razorpay settlement and production deployment are outside this local verification.

### Reports follow-through

Converted leads use the booked reporting bucket even with custom stage configuration. Legacy unanswered call records contribute to the report when their connection status identifies an unanswered call. Date, intake-field and matrix views identify display limits, and exports use the full matching range. Live queue drill-down is labelled **Open full queue** because it keeps Team or My scope and opens the workspace queue. WhatsApp totals represent recorded notes. Site Visits uses appointment time for punctuality and the follow-up queues use IST dates for their daily buckets. [Original Reports findings](user-admin-reports-business-logic-audit-2026-12-20.md)

### Verification

- Local MySQL regression across 31 affected feature test files passed with **180 tests and 3,543 assertions**. The six-file follow-up also passed with **44 tests and 529 assertions**, including the quotation expiry boundary at IST midnight.
- Authenticated Chrome covered 13 affected routes at 390 px and three at 320 px. A post-build Chrome rerun checked representative narrow screens, server-backed report search, Cost Reports labels and the 24 px Lead Detail information target.
- Targeted PHP syntax checks, ESLint, Stylelint, the Vite production asset build and scoped Git whitespace checks passed. The earlier broad test's expiry-case failure was traced to its request path and session clock. The passing test uses the workspace route and crosses midnight by one minute.
- The working tree already contains other in-progress edits. Source and evidence remain in the local working tree without a mixed commit.
