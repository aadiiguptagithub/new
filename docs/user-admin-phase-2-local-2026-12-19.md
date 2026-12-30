# User Admin Phase 2 | Local CRM checks | 19 December 2026

**Result ? tested with open findings.** The authenticated browser run used Google Chrome restricted to app.atelier.test at 127.0.0.1:8000 and MySQL atelier_local. The seven automated suites used the project's MySQL test environment. No production access, application fixes, external messages or distribution rule changes in this phase.

## Findings and reproducible steps

1. **High priority for scheduling ? Today?s Work and Site Visits use different calendar days.** A callback for 17:20 IST appeared as 11:50 UTC. Rescheduling to 12:10 UTC correctly produced 17:40 IST. A site visit moved to 20 December 01:00 IST displayed correctly under Site Visits, yet appeared under Today on 19 December at 19:30 UTC and contributed to the due-today count. The instant is correct. The day grouping can mislead staff near midnight. The Today?s Work screen explicitly uses UTC (resources/views/workspace/live/work.blade.php lines 20?29, 68 and 100?118). Confirm the intended workspace timezone, then align date filters, counters, input defaults and presentation while retaining UTC storage.
2. **Mobile Lead Detail overflow.** On the synthetic lead the document was 442 px at a 390 px viewport and 414 px at 360 px. The invisible .ld-journey-tooltip extended beyond the right edge. Temporarily removing those tooltips from layout in Chrome reduced document width to 375 px at 390 px. Reload restored the unmodified page. See resources/css/lead-detail.css around line 3383. Constrain the tooltip and check both touch and keyboard access.
3. **Contrast flags.** Desktop and mobile checks found contrast issues on Leads, Lead Detail and Site Visits. Review column headers and submission count chips. Counts below are flagged elements on these snapshots, not independent defects.

| Screen | 1440 px flags | 390 px flags | Extra width at 390 px |
|---|---:|---:|---:|
| Leads | 62 | 32 | 0 |
| Lead Detail | 3 | 5 | 52 px |
| Today?s Work | 0 | 0 | 0 |
| Site Visits | 7 | 3 | 0 |
| Auto Distribution | 0 | 0 | 0 |

Selected axe rules included color contrast, labels, link and button names, target size and ARIA values. No other selected rule flagged these snapshots. No full accessibility certification.

## Browser actions and outcomes

- Leads blocked blank name and malformed email before submission. A synthetic manual lead saved under the signed-in admin. City and requirements survived a reload. Search narrowed the list to one row.
- The follow-up appeared on both screens. Today?s Work filters found one matching row. Rescheduling persisted. Done produced a completed history entry and no open follow-up. New Task opened for inspection.
- Site Visits accepted the Tomorrow 11 AM shortcut. The edit drawer persisted rescheduling, including the midnight case above. The test visit was subsequently cancelled and verified in history.
- Log Call saved a simulated picked call and remark with no follow-up or questionnaire send. The detail page showed one call after reload.
- Distribution simulator matched the sample to the priority 10 Meta rule. Rules, FIFS Queue, Distribution Log and Completions tabs opened. The rule editor was inspected without saving. No changes to staff routing or real assignments.
- Local session signed out. Synthetic lead **QA Phase2 4971424** remains in the active list with its history. Automatic approval review rejected archiving as outside Phase 2. Existing leads were not edited.

## Automated regression

**31 tests, 29 passed, 1 failed, 1 errored, 653 assertions.** Both exceptions reproduced separately. Suites covered LeadPipeline, LeadActivity, WorkSchedule, LeadAutoDistribution, LeadDeduplicationAndDirectoryUi, CrmDashboard and CrmAuthorizationRace. Routing checks included priority, weighted split, caps, queue order, manual assignment restrictions and tenant isolation.

- LeadDeduplicationAndDirectoryUiTest.php:22 creates a fixture without starting a subscription. LeadForms.php:161 rejects widget publication before duplicate handling is exercised. Retest with an entitled fixture and keep a separate denial test.
- LeadDeduplicationAndDirectoryUiTest.php:521 expected 200 and received 401 on the workspace call-outcome request following a forms-host request. Check test session continuity between hosts before attributing this to product authorization. The later reassignment and questionnaire assertions remain unverified.

No deletion, file uploads, customer sends or live configuration changes were tested. Next phase covers clients, projects, cost reports and archive.
