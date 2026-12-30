# Reports & Analytics timeline audit

20 December 2026 · Atelier BOQ local User Admin · Asia/Kolkata

## Verdict

The live dashboard can show the current state of leads created in a selected period. Its historical totals can change after that period closes. The largest business risks are the gap between quotation acceptance and project conversion, booked value disappearing after lead archival, and different follow-up buckets across screens.

The audit covers Executive, Calls, WhatsApp, Team & Live and Exports, plus the Lead Directory, Activity Log, Worked Leads, Follow-ups, Site Visits, BOQ and quotation workflows that feed them. Findings apply to the inspected local working tree. Production data, release behavior and large-volume MySQL throughput were outside this run.

**Evidence labels** — Reproduced means an isolated runtime fixture demonstrated the result. Source-verified means the inspected implementation establishes the behavior. Policy decision means the expected business rule needs agreement.

## Past periods

| Severity | Finding | Evidence and business impact |
|---|---|---|
| High | **A01 · Closed-period reports change over time.** | **Reproduced.** A lead created on 2 June was included in that day's cohort. Changing its current status later changed the old closed count. Archiving it removed it from the original cohort. Stage, owner and current archive state are read when the report runs. The created-cohort view and an as-of-period close report need separate definitions. |
| High | **A02 · Funnel and activity use different clocks.** | **Reproduced.** A 3 June connected call counted in the 2 June cohort funnel while the 2 June Calls KPI was zero. Visit and quotation milestones also lack an end-date cutoff by inspection. The current funnel can describe eventual conversion of a cohort. A period activity report requires an event-date cutoff. |
| High | **A03 · Archiving a booked lead removes its historical booking.** | **Reproduced.** A converted test lead had one booking and nonzero booked value. After setting its archive state, the all-time report returned zero bookings and zero booked value for that fixture. The conversion record was still present. Commercial history should follow the conversion record if archival is an operational action. |
| Medium | **A04 · Ownership changes rewrite staff history.** | **Source-verified.** Reports first limit outreach to leads matching current assignment and live lead filters, then group calls by the recorded actor. A rep may disappear from an older report after reassignment, or appear under another rep's lead filter with calls and zero assigned leads. Activity Log personal scope also requires current lead ownership plus event actor. Keep current pipeline ownership and event actor attribution explicitly distinct, with role-appropriate access. |
| Medium | **A05 · Audit history has a retention limit.** | **Source-verified.** Activity Log can include archived lead events, while Analytics and Worked Leads exclude archived leads. Permanent lead deletion removes related lead activity. Document the retention rule and use a dedicated retained record if the business needs a permanent audit ledger. |

Sources — [Analytics queries](../laravel/app/Http/Controllers/Workspace/AnalyticsController.php#L76), [Activity Log scope](../laravel/app/Http/Controllers/Workspace/ActivityLogController.php#L95), [Lead deletion](../laravel/app/Domain/Crm/LeadDirectory.php#L804), [Report labels](../laravel/resources/views/workspace/analytics/index.blade.php#L157).

## Present-day reporting

| Severity | Finding | Evidence and business impact |
|---|---|---|
| High | **A06 · Accepted quotation value can disappear before conversion.** | **Reproduced.** A single sent quotation contributed to quoted pipeline. After acceptance, pipeline and booked value were both zero. Converting the approved quotation restored the value in Booked. Add an **Accepted · conversion pending** amount, or explicitly define acceptance as the booking event. Confirmed-project creation can remain a separate milestone. |
| High | **A07 · Custom stage configuration can contradict a successful booking.** | **Source-verified edge case.** Conversion falls back to the first closed stage if a Won/Converted stage is absent, and leaves the current stage unchanged if there is no closed stage. A configured Lost label can therefore coexist with Booked, or a booked lead can still count in New/Qualified and Closed on the Status chart. Require a canonical converted bucket or make the status aggregations mutually exclusive. |
| Medium | **A08 · User search and filtered export can disagree.** | **Source-verified.** “Filter user or role” hides table rows in the browser. Report total and export continue to use the server-side selection. A filtered file can include rows hidden by that search. Either make the search part of export scope or clearly label it as table-only and show which filters the file uses. |
| Medium | **A09 · Report totals and download coverage can differ.** | **Source-verified.** The UI caps fields/property at 50, matrix combinations at 250 and each date series at 366 buckets. Export queries remove those caps. The date-series merge can produce more than 366 rows when active dates differ across metrics. Show visible versus full totals and make the shared date limit explicit, or provide paging. |
| Medium | **A10 · Export rules differ between reporting surfaces.** | **Policy decision.** The existing tests intentionally let Sales export their personal aggregate report. Activity Log additionally requires the lead-export permission. Tenant and personal scope checks passed. Confirm whether aggregate exports should remain a separate entitlement and make that distinction visible in role settings. |
| Medium | **A11 · Legacy call outcomes can count differently.** | **Source-verified legacy risk.** Reports count unanswered from attempt status or the legacy outcome. Worked Leads also recognizes an explicit Not connected value. Current writes generally set the standard outcome. Backfill or share a normalizer if imports or older rows use only the connection field. |
| Low | **A12 · WhatsApp counts are activity notes.** | **Verified by source.** The report counts CRM conversations whose channel is WhatsApp and the page labels them as notes. Sent, delivered, read and replied figures need provider events. The current metric is suitable for notes activity. |

Sources — [Commercial totals](../laravel/app/Http/Controllers/Workspace/AnalyticsController.php#L91), [Exports and caps](../laravel/app/Http/Controllers/Workspace/AnalyticsController.php#L134), [Table search](../laravel/resources/js/modules/workspace-ui.js#L159), [Quotation acceptance](../laravel/app/Domain/Boq/BoqQuotations.php#L127), [Conversion stage handling](../laravel/app/Domain/Crm/ConvertLead.php#L100), [Worked Leads call logic](../laravel/app/Http/Controllers/Workspace/WorkedLeadsController.php#L60).

## Future and scheduled work

| Severity | Finding | Evidence and business impact |
|---|---|---|
| Medium | **A13 · Follow-up bucket labels differ across screens.** | Reports Upcoming starts tomorrow, while the Follow-ups hub has a separate Tomorrow bucket. Reports Total Open includes snoozed tasks, while the hub's All Open excludes active snoozes. Site Visits uses the exact current time for overdue, while Reports and the hub use midnight for overdue. The tomorrow and snooze differences were reproduced through both application routes. The same-day Site Visits difference was reproduced with equivalent SQL predicates. A shared IST bucket contract should specify midnight, exact due time and what totals include. |
| Medium | **A14 · Snoozed tasks can still mark Leads overdue.** | **Source-verified.** Lead callback refresh selects the earliest open follow-up without checking snooze expiry, and the Leads overdue filter checks the cached callback or the open task. A lead can therefore look overdue while its task is snoozed in the hub. Use the effective due time consistently and test expiry. |
| Medium | **A15 · Live queue drill-down loses report filters.** | **Source-verified.** Report dates intentionally leave the live queue unchanged. Other report filters can narrow it through eligible lead IDs, but Open queue only passes Team/My scope. Match the drill-down filters or label the destination as the full queue. |
| Medium | **A16 · Future report dates create empty buckets, without forecast semantics.** | **Source-verified.** Custom validation accepts future dates and the date ledger fills them with zeros. The live queue still reflects now. Mark future ranges as scheduled-only, cap actuals at the current IST date, or expose a distinct forecast backed by explicitly scheduled work. |
| Medium | **A17 · Expired sent quotations remain in quoted pipeline.** | **Source-verified, policy decision.** The report selects the latest sent quotation per open lead without checking validity. Public links use quotation expiry, while manual approval follows a separate rule. Decide whether expired amounts stay in gross pipeline, move to an expired bucket or are excluded from actionable pipeline. |

Sources — [Live report buckets](../laravel/app/Http/Controllers/Workspace/AnalyticsController.php#L180), [Follow-ups hub buckets](../laravel/app/Http/Controllers/Workspace/LiveWorkspaceController.php#L98), [Site Visits time rules](../laravel/app/Http/Controllers/Workspace/LeadActivityController.php#L864), [Lead callback recalculation](../laravel/app/Domain/Crm/LeadWork.php#L317), [Live queue link](../laravel/resources/views/workspace/analytics/team.blade.php#L20), [Future date validation](../laravel/app/Http/Controllers/Workspace/AnalyticsController.php#L269), [Quotation validity](../laravel/app/Domain/Boq/QuotationDelivery.php#L388).

## Verification

- The focused MySQL suite passed **40 tests and 670 assertions** across Reports, Activity Log, Follow-ups, Worked Leads, BOQ Workspace, BOQ handoff, quotations and conversion. It covers tenant/person scoping, immutable snapshots, duplicate-safe conversion, filtered/complete exports and basic scheduling.
- Three isolated reporting probes passed **40 assertions** confirming historical, commercial and queue behavior in **A01–A03, A06 and A13**. They used synthetic fixtures and rolled back test data. A passing probe demonstrates the reported behavior rather than approving it as a business rule.
- An independent read-only MySQL predicate check covered tomorrow, same-day overdue and active snooze. Two independent source reviews covered commercial state transitions, activity and follow-up attribution.
- Prior local Chrome evidence for the same report flow covered 39 chip selections, the deliberate section jump and a filtered CSV download. The 50-lakh preview uses synthetic aggregates and is useful for visual layout only. It does not establish production database or export capacity.

## Fix order and acceptance criteria

1. **Historical and financial correctness.** Freeze a June report before and after later call, assignment, stage change, conversion and archive. Agree which values remain stable. Check a quotation from Draft → Sent → Accepted pending conversion → Converted → Archived, including kept history and equality between screen and exports.
2. **Queue semantics.** Use the same fixture at IST midnight, earlier today, tomorrow, after tomorrow, active snooze, expired snooze and completed. List and Agenda, Reports, Leads, Today’s Work and Site Visits should map to the agreed buckets and open counts. Verify an assignee-filtered drill-down preserves its meaning.
3. **Attribution, exports and scale.** Test reassignments, staff visibility, audit retention and CSV/Excel parity. Test more than 50 fields, more than 250 matrix combinations and disjoint or long date series. Profile real indexed queries and exports on a dedicated staging dataset before choosing production limits.

No application changes or deployment were made in this audit.

