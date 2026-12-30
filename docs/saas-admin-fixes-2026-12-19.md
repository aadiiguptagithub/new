# SaaS admin corrections | 19 December 2026

Scope covers the [audit](saas-admin-audit-2026-12-19.md) and [Chrome retest](saas-admin-chrome-2026-12-19.md). Independent review preceded changes. The local Laravel source and production package were updated. No live deployment took place.

| Finding | Change | Evidence |
|---|---|---|
| F1 | Totals aggregate the unpaginated filtered ledger. Cancelled invoices do not count as settlements. CSV distinguishes partially_refunded from refunded. | MySQL tests cover a partial refund, paid and cancelled empty subsets, plus CSV. |
| F2 | Chromium remains primary. Dompdf 3.1.6 provides a PHP fallback with remote resources disabled, a simplified layout and no logo image. Download requests cannot silently receive an HTML sheet on a null render. | Forced PHP renderer returned a PDF attachment. A synthetic A4 invoice rendered in one page with INR 1,000 less 305 and net 695. |
| F3 and F4 | Constrained the company stack and positioned the cell containing the accessible finance reference. | Chrome saw no page overflow on seven affected pages at 360, 390 and 1440 px. |
| F5 | Darkened amber admin avatar and non-urgent notification text to #a83f0c. | Desktop axe color-contrast check returned no violations on all six previously flagged pages. |
| F6 | Desktop header uses #fdfbf9 and 30 px horizontal padding. Dashboard heading uses 32 px. | Computed styles confirmed at 1440 px. |

The report description clarifies current outstanding balances and excludes future dues. No forecasting, grace-period or historical accounting rules changed. The mobile and contrast checks substituted the built local stylesheet in an isolated Chrome session on authenticated pages and applied the matching finance cell class in the browser. They do not verify a deployed release.

## Verification

Laravel 13.x queries reference retrieved through Context7. Sentry MCP unavailable. Four MySQL feature tests passed with 172 assertions. Targeted Pint, PHPStan, Stylelint and Vite build passed. Seven application and Composer files matched byte for byte. Both production asset manifests resolved to matching local build files. Production autoload resolved Dompdf. Keep the updated production vendor tree and both build directories together.

Asset budget failed. CSS totals 68,109 gzip bytes against 61,440. Substituting the previous platform stylesheet gives 68004 bytes. JavaScript totals 101,911 against 102,400. No budget was raised.

SMTP, CAPTCHA and backup scheduling remain unchanged. Disabled setup and backup controls require provider or environment configuration. The repeated Chrome clicks that initially timed out succeeded on retry. No live business writes, full day-close suite or deployment performed.
