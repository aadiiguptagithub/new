# SaaS admin audit | 19 December 2026

**Decision** Hold sign-off on invoice reporting, PDF delivery and mobile usability. The admin panel was reachable. Two finance workflows gave misleading results despite successful HTTP responses.

[Page-by-page browser evidence and 70 link results](saas-admin-browser-2026-12-19.md)

## Scope and evidence

Live host **boq.classifymarketing.com**, under /saas-admin. The integrated browser agent failed during sandbox startup. A separate ephemeral Playwright Chromium session exercised the live owner UI from login through confirmed logout. This was a focused browser audit, separate from the day-close suite. No permanent CSS or application edits, business record saves, outbound messages or deployment. Login, logout and export requests can create normal session and audit records.

- 28 page states at 1440 and 390 CSS pixels, all 56 returned 200. Additional 360 and 768 checks on the two failing pages. Mobile navigation opened Customers & Plans and reached Companies.
- 70 additional distinct authenticated GET URLs from rendered links returned 200, including five text/csv exports. One promised PDF returned HTML. The checks followed destinations directly and did not simulate every individual click or verify CSV row contents. No page exceptions or HTTP errors in the monitored page run.
- 56 distinct visible main button labels counted per desktop page and summed across pages. The evidence lists labels, form counts and actual interactions separately. Search, date and filter forms were submitted. Create, edit and configuration fields were exercised without saving. The 91-day trial input triggered native range overflow. Plan and staff Edit dialogs opened on retry using their visible text.
- All 48 compared files across platform views, platform controllers and routes/platform.php matched by hash between laravel and production/private-app. The remote server build was not independently hashed. Git HEAD ea6194b with pre-existing local changes. Paths below are relative to production/private-app unless specified.

## Confirmed findings

### F1 | High | Invoice status changes the list but leaves totals unchanged

Go to Invoices, select All, then Refunded, then Cancelled / Void and click Filter each time. All showed one settled invoice and INR 999 received. Both narrower views showed no invoice links yet retained those same totals. An operator reconciling the filtered list can copy an unrelated figure. This does not establish a wrong charge.

In app/Http/Controllers/Platform/SaasInvoiceController.php lines 55-81 and 202-209 the list applies status. The separate totals query always excludes cancellations and handles search and dates but skips status. Use a common filtered scope with explicit cancellation accounting, or clearly label any intentionally global totals. Verify paid, partial refund, full refund, void and empty subsets against the export.

### F2 | High | Download PDF opens an HTML invoice

Open an invoice and use the download destination ending in /pdf?download=1. Request 34 in the evidence returned 200 text/html. Chromium displayed the invoice sheet. This reproduces B-01 from LIVE_E2E_TEST_REPORT.md. SaasInvoiceController.php lines 267-279 falls back to an HTML view when rendering returns no bytes. app/Domain/Billing/SaasInvoicePdf.php lines 32-36, 85-90 contain several failure paths. The exact hosting cause remains unknown.

Verify the renderer in the deployed environment. Offer a clearly labelled print fallback when unavailable. Acceptance requires application/pdf, attachment disposition, PDF signature and a readable downloaded invoice with matching totals.

### F3 | High on mobile | Company detail extends beyond the viewport

Open Companies and a company overview. The document was 725 px wide at both 360 and 390 px, an excess of 365 and 335 px. Tabs and content reached beyond the screen. At 768 px the document fit. In a temporary browser test, min-width zero on .company-detail-stack reduced 725 to 390 at a 390 px viewport. See resources/css/platform-reference.css lines 181-223. Constrain the stack and keep horizontal scrolling within the tabs. Retest all six tabs, focus visibility and long company names.

### F4 | Medium | Finance report has page-level horizontal scrolling

Reports measured 441 px at 360 and 390, an excess of 81 and 51 px. The ledger itself correctly used a 362 px scroll container for a 960 px table at 390. A visually hidden reference started at x=440.3. Temporarily hiding just that element reduced the document to 390. See resources/views/platform/finance-reports/index.blade.php lines 139-142. Anchor the hidden text to a positioned cell and preserve its accessible name. Verify keyboard scrolling and screen reader output.

### F5 | Medium | Orange text on pale orange falls below 4.5 to 1

Selected axe rules flagged 18 elements on six desktop states. Foreground #c44d12 over #fdf0e7 measured 4.25 to 1. Dashboard 3, Companies 5, Subscriptions 3, Staff 4, Notifications 2, company detail 1. Prioritize the small notification tags. Some avatar initials are decorative and hidden from assistive technology, so these are flags, not 18 independent compliance failures. Darken the text token and retest normal, hover and focus states. Other sampled rules covered button/link names, field labels, ARIA values, duplicate ARIA IDs and target size. This was not a full accessibility certification.

### F6 | Design review | Header styling differs from the documented baseline

At 1440 the dashboard rail measured 254 px, header 72 px and body type 14 px, matching DESIGN.md line 308. Header was white instead of #fdfbf9 and dashboard h1 was 28 px versus 32 px. Header horizontal padding was 28 px and main content 30 px, a 2 px inset difference. Main padding was 28/30/54 px, chart card 20/22 px and card heading bottom margin 10 px. Confirm the newer dashboard theme before treating these as defects. No blanket margin reset is justified.

## Past, present and future business checks

| Area | Evidence and implication | Next acceptance check |
|---|---|---|
| Previous audit | PDF B-01 still reproduced. B-02 favicon now returned 200 and was linked by the panel. The previous subscription-manage error banner fix is present in resources/views/platform/subscriptions.blade.php line 23. | Verify the banner with a rejected staging update. |
| Historical period | November 1-30, 2026 submitted successfully in UTC. app/Domain/Billing/SaasFinanceReport.php lines 33-63 uses current company, order and subscription state for outstanding items. | Decide whether reports promise a historical snapshot or outstanding items as of now. Re-run a past period after renewal and suspension. Label changing numbers accordingly. |
| Current period | December 19, 2026 accepted. Reversed December 19-1 returned to /reports without applying the range. | Verify visible error feedback and local midnight boundaries with known ledger entries. |
| Future period | January 1-31, 2027 accepted. The outstanding renewal query requires ends_at at or before now. | Do not treat future results as a forecast. Explain this limit or provide a separate upcoming-renewals view. |
| Partial refunds | SaasInvoiceController.php lines 138-141 exports any positive approved refund as refunded. The amount columns remain available. | Test a partial refund and distinguish partial from full if downstream accounting depends on status. |
| Access transitions | app/Domain/Entitlements/SubscriptionStatus.php excludes trials from grace. ManageSubscriptions.php lines 220-223 extends early renewals from the future end and late ones from now. | Verify exact expiry, zero grace, month end, leap year, suspended access and duplicate renewal submission in isolated MySQL fixtures. |

## Operational findings and limits

SMTP displayed **Not configured**, CAPTCHA **Disabled**, and automatic backup schedule **Paused**. The first two match the prior audit. These are observed settings. Delivery failure, absence of external backups and provider availability were not established. Verify mail delivery with a controlled inbox, review login protection and confirm an independent restore drill before relying on these services.

Remaining coverage includes real create/update persistence, suspension, deletion, publish/withdraw, invites, retries, payment review, refunds, password/MFA changes, backups and restores, AI/provider calls, notification writes, non-owner roles, data-dependent empty states and other browser engines. Use disposable staging fixtures and test providers for these. No full day-close, security suite, production changes or release approval. Context7 and Sentry were unavailable. No runtime root cause is attributed to unobserved server logs.
