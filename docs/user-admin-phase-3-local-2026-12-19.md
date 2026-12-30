# User Admin Phase 3 | Local browser and MySQL audit | 19 December 2026

**Tested with findings.** Local Chrome used app.atelier.test on 127.0.0.1:8000. No production requests, code fixes, external messages or permanent deletions. The account had no confirmed clients, projects or cost rows. Populated screens therefore used a separate transactional MySQL test fixture. The two kinds of evidence are distinguished below.

## Local account

- Clients opened with zero records. Search filters submitted. View all projects opened Projects and a no-match search showed zero projects. Creation is through accepted quotation conversion.
- Cost Reports showed zero BOQs, zero active quotations and zero totals with no page exceptions.
- Archive and restore were exercised on the Phase 2 synthetic lead only. Both requests redirected successfully. The archived item disappeared from the active list, appeared in Archive with its existing remark, disappeared from Archive after restore and returned as one active search result with the same remark. One click timed out while waiting for navigation. The request and persisted result were checked before proceeding. No duplicate submission.
- All four screens returned 200 at load. No document overflow at 1440 or 390 px. The Archive table had 6 desktop and 1 mobile automated contrast flags, including its lead column heading. Login and logout succeeded.

## Populated fixture

An isolated accepted quotation was converted in a MySQL test transaction. Five HTML responses were rendered in Chrome using the local compiled stylesheets. These were layout checks on the rendered responses, not interactive browser CRUD on the signed-in account. The first unstyled scan was discarded. A favicon request failed in the isolated rendering harness. The temporary probe was removed.

| Screen | Extra width at 390 px | Contrast flags at 1440 / 390 |
|---|---:|---:|
| Clients list | 0 | 0 / 0 |
| Projects list | 0 | 0 / 0 |
| Project detail | 52 px | 2 / 5 |
| Client detail | 52 px | 2 / 5 |
| Cost report | 0 | 0 / 0 |

1. **Mobile overflow on both detail pages.** A 390 px viewport produced a 442 px document. Temporarily removing hidden .ld-journey-tooltip elements from layout reduced the width to 375 px on both pages. This matches the Phase 2 Lead Detail issue. Check the shared component in resources/css/lead-detail.css around line 3383.
2. **Low contrast.** Inspect .ld-count-chip and archive table headings. Counts describe flagged elements on a single snapshot. Selected axe rules also covered accessible names, labels, target size and ARIA values.
3. **Commercial navigation needs follow-up.** The populated detail card exposed View conversion details. A dedicated Open BOQ link was absent in these snapshots. The template in resources/views/workspace/projects/show.blade.php only includes it when a scope exists. Verify the scope selection and onward navigation during Phase 4 before classifying this as a broken link.

### Cost check

The sample displayed INR 1,100 materials plus INR 200 labour, matching INR 1,300 execution cost. INR 1,350 pre-tax BOQ less INR 1,300 produced INR 50 margin and 3.7%. INR 243 tax brought the quotation to INR 1,593. All three calculations reconciled. No general claim about other rates, discount combinations or rounding cases.

## Automated regression

**35 original tests, 34 passed, 1 failed, 500 assertions.** The client/project, document, conversion, context and concurrency suites reported 31 of 32 passed with 361 assertions. Three selected archive and cost-report scenarios passed with 139 assertions.

ClientProjectTest.php line 30 checks a raw ampersand with escaping disabled. The actual HTML includes &amp; and Chrome displayed the expected heading. An isolated diagnostic copy used assertSeeText and passed 24 assertions including project updates, stale revision rejection, escaped names and validation. This diagnostic is separate from the official count. The original test remains unchanged and failing.

Next is Phase 4 for rate catalogue, categories, templates, BOQ builder, quotations and PDF totals.
