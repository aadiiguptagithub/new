# Phase 4 | BOQ, catalogue and quotations

**70 of 71 original tests passed, 756 assertions.** The catalogue, template, workspace, costing, measurement, quotation, snapshot and concurrency selection returned 69/70. A separate Chromium PDF test passed with 13 assertions, included in the total.

## User Admin browser

Rate Catalogue, Categories, BOQ Templates, BOQ Builder and Quotations returned 200. The desktop and mobile checks found no page overflow or selected axe violations. Chrome blocked submission of a blank custom item. A draft with material 100, labour 20, waste 10% and selected category and unit passed browser validation. CSV import, category, subcategory and template drawers opened. The builder switcher accepted the Phase 2 test lead. Quotation search found that lead and opened its empty quotation state. A subsequent click timed out after the selection changed the screen. No second record was created. No catalogue or template drafts were published.

## Findings

- **Room deletion conflicts with history protection.** BoqWorkspaceTest.php:264 adds a pinned item and confirms both lines, then expects forced deletion to succeed. BoqTemplateService.php:170 rejects deletion of a room containing calculation history. Resolve the UI and test expectation without removing the safeguard. Verify the warning and whether archiving is offered.
- **Single-item PDF spills onto page two.** The draft quotation passed the native renderer, authorized download and tamper checks. A second transaction produced the same synthetic PDF for visual inspection. Both A4 pages were rendered. Page one held a single line, terms and totals. Page two held only signature areas and the footer. Test a compact print layout before changing long-document pagination.
- **Phase 3 follow-up.** The converted project fixture displayed BOQ & quotation and View conversion details. Both internal destinations returned 200, each with a BOQ URL. No standalone Open BOQ action appeared. ClientProjectController.php can return an embedded lead view before constructing the fallback project card. The onward routes worked. The final BOQ destination was not exercised through this fixture.
- **Arithmetic.** 10 units at INR 150 gave INR 1,500. Removing INR 150 discount left INR 1,350 taxable. GST at 18% was INR 243 and the displayed grand total was INR 1,593. This checks the synthetic example only.

Local-only evidence ? 19 December 2026 ? [Phase tracker](user-admin-local-2026-12-19.md)
