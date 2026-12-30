# Platform admin review | 20 December 2026

The review used local Chrome and MySQL. It covered the December 19 report and addenda. No live payment, refund, invitation, publication or security setting was changed.

- The expanded announcement table measured 1,273 px inside 757 px. It now fits 757 px, with separately labelled confirmation controls. Search results are separate links and include empty and failure states. The header clock updates in IST.
- Audit entries resolve task, announcement and document names when available. Correlation codes remain. Outbox support references are expandable. Clean document and proof downloads use descriptive filenames. The report's quarantined test file passed the local scanner and the download link appeared. The existing queued scan is idempotent. Keep the documents worker running on the host. Chrome password suggestions cannot be guaranteed across profiles.
- Studio Pro pricing was checked against the published record and now displays 100 BOQs, 100 quotations and 2 GB. Zero projects means no project capacity. Existing price patterns reject negative prices on submission. Archived drafts, filtered subscriptions, renewal impact and grace days are clearer.
- Invoice controls fit one row at 1024 px. Payment IDs appear in details. Filtered empty states, proof requirements, refund navigation and invalid finance filter feedback were checked. The report keeps Not/AZone visible and suppresses stale results. The Free plan detail opened successfully.
- Staff controls measured 40 px after adjustment. The SMTP sample opened locally. Template chips insert the original tokens. The delivery wrapper adds the invitation action. MFA help, support email and SMTP wording were updated.

Twelve screens at 390 and 1024 px returned 200 without page overflow. Only selected interactions were exercised. Some first loads remained slow, including a 16-second SMTP page during concurrent testing. This is not a performance benchmark. The invoice PDF response was tested programmatically. Local HTTP browser download restrictions were not bypassed.

71 tests passed with 1,445 assertions using local ClamAV and loopback Mailpit. PHPStan, targeted JS and CSS lint, Pint and asset compilation passed. Gzip totals are 102,352 JS bytes and 68,879 CSS bytes. CSS exceeds the existing 61,440-byte limit. Live hosting and provider validation remain outstanding.
