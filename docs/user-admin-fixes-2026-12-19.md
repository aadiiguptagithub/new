# User Admin corrections | 19 December 2026

The [original phase tracker](user-admin-local-2026-12-19.md) preserves the initial findings. This follow-up records the local fixes and retests. No live deployment or external provider test took place.

## Verification

Chrome used the workspace host on loopback. The [browser results](user-admin-browser-recheck-2026-12-19.json) cover the dashboard, 28 other destinations and a populated lead at 1440 and 390 CSS pixels. All 60 responses reached a main region with HTTP 200. No horizontal page overflow, page exceptions or violations of the selected axe rules appeared. Rules covered color contrast, button names, link names, labels, target size and valid ARIA attribute values. These checks do not exercise every possible record, action, theme or drawer. The lead also fit at 360 px. Sign out returned to login, as did a subsequent protected request.

[MySQL test selections and results](user-admin-regression-2026-12-19.json) include 222 successful executions with 3,782 assertions. Counts include overlapping regression selections and one added widget access denial test. They do not represent 222 distinct tests. The native Chromium PDF test is included once. Diagnostic probes are excluded.

| Phase | Passed | Assertions | Result |
|---|---:|---:|---|
| 1 | Browser | | Login, navigation and logout rechecked locally. |
| 2 | 31 | 759 | IST scheduling, mobile detail, lead and visit contrast, location data and cross-host session continuity. |
| 3 | 35 | 514 | Client and project routing, BOQ access, conversion, documents, archive and costs. |
| 4 | 71 | 759 | Room history protection, catalogue, calculations, templates, quotations, concurrency and native PDF. |
| 5 | 16 | 577 | Questionnaire, widget, origin, subscription, webhook, attribution and mapping checks. |
| 6 | 34 | 465 | Company settings, workspace defaults, appearance, team permissions and mocked AI. |
| 7 | 35 | 708 | Billing, MFA, authentication, support, membership, dashboard and end-to-end extensions. |

## Changes and evidence

- Today's Work now groups tasks using IST midnight boundaries, displays IST and sends the timezone when creating and rescheduling tasks. UTC storage and the existing API default remain unchanged. The regression creates a task for midnight tomorrow and moves it to 01:00 today. It checks UTC storage, date filters and the reschedule value.
- The mobile journey tooltip no longer widens the document. Table headings, badges, counts, stage indicators, the popup header, AI hints and Help filters have improved contrast. A transaction supplied populated client and project HTML for separate Chrome renders at 1440, 390 and 360 px. Both fitted at all three widths with zero contrast flags. This was a layout test, not live editing of the account's empty project list.
- The project tab now loads commercial links under the existing BOQ permission. A converted project test verified the rendered Open BOQ destination, followed redirects and found its Living room. Only accepted quotations qualify for the accepted quotation link.
- The BOQ room manager counts items across filters, explains deletion restrictions and disables deletion for calculated rooms and quoted BOQs. A forced request still receives 409 and leaves the room intact. No room archive action was introduced.
- Narrow screen styles no longer collapse A4 print columns. The one-line Chromium PDF rendered on one page including signatures and footer. INR 1,500 less 150 plus 243 GST equals 1,593. The test also covered authorized download and tamper detection. Long-document pagination was not exhaustively reviewed.
- Questionnaire preview now shows disabled schema fields without website contact fields or a booking button. Chrome showed the three design brief fields. Default popup text contrast was corrected. Existing custom palettes remain user configurable.
- An integration test checks the mapping status redirect, database state and next submission. Ignored input was skipped without creating a lead. Integration tests use entitled fixtures, permitted origins and a real lead in the simulated retry. A separate unsubscribed workspace received 403. Tests clear inherited request headers and cached guards when switching back from a public host. Runtime authentication middleware and plan enforcement were left unchanged.
- In Chrome, 101 was rejected for discount and tax and accepted for markup. AI tests use eligible fixtures and mocked providers. Support tests confirm that closed tickets stay closed. Quotation sharing rejects a stale revision and accepts the revision returned by template editing. The coworker test restores assignment before checking limited access. Pagination tests verify independent page parameters and selected filters.

## Limits

Automatic review rejected a shared authentication middleware change and an external map link containing site coordinates. The test-only session reset resolved the cross-host failures. The visit row instead provides an internal Site coordinates disclosure. It sends no coordinates to an external map service.

Production asset compilation, targeted Stylelint, PHP syntax and Pint on 16 files, and PHPStan on the three changed application PHP files passed. The existing aggregate CSS budget remains exceeded at 68,159 gzip bytes against 61,440. JavaScript is 101,911 against 102,400. Limits were unchanged. This is not day-close or deployment approval. Live SMTP, Razorpay, AI, integration delivery, hosting and worker checks remain separate.

## Local production packages

The 16 changed runtime files were compared with the local production copy before synchronization. Both build destinations received the current assets and manifest. The private and public ZIPs passed CRC checks and byte comparisons against the packaged files before replacement. The private production environment file remained unchanged and is included only in the private archive. Keep that archive outside the public web root.

19 December 2026 | Password visibility buttons added to both logins, registration and both reset screens. Chrome verified mouse and keyboard at 1440 and 390 px with synthetic input. Authentication and MFA tests passed (8 tests, 66 assertions). Both local production archives refreshed and verified. CSS is 68,295 gzip bytes against 61,440. No deployment.
