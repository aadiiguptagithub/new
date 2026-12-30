# Day 3 — SaaS billing and Customer CRM

4December2026 provider checkpoint: hosted Razorpay remains **owner-deferred**, not passed. Local billing/races16tests/369assertions pass; no Test credentials configured, gateway disabled, zero provider calls. Owner explicitly authorized starting Day6 while this provider gate stays pending. [Evidence](../artifacts/test-reports/day-03/provider-recheck-2026-12-04/verification.json).

**29 November 2026 · In progress**. Day 2 was verified at `41d2648`. Day 3 billing source is `db9e08af46b44876846a6f532cdff7b61ac5fe3e`.

## Verified local scope

- **D3-A / B01.1.** Workspace owners can prepare Razorpay test orders for their assigned plan version and billing cycle. The server fixes the price and currency. Request keys are tenant-scoped. A create timeout leaves a durable order, and a repeat request looks up the original receipt without sending a second create.
- **D3-B / B01.2–3.** Checkout validates the browser signature against the stored order, then fetches the payment through the configured test account. Authorized-only, refunded, foreign and wrong-price results cannot activate a subscription. MySQL locks and unique constraints converge checkout and webhook processing on one capture and subscription period.
- **D3-C / B02.1–2.** The platform endpoint verifies the raw-body signature and configured merchant before writing a redacted durable inbox record. Duplicate event IDs and body hashes converge. The scheduled worker retries uncertain captures with a bounded backoff and ignores events that cannot grant access.

The provider switch defaults to disabled. The application rejects test checkout in production. The existing local gateway settings contained no configured test credentials or webhook secret. Hosted checkout and recurring mandate certification were not executed. The three additive billing migrations applied on the isolated test schema and local application schema.

## Executed checks

| Check | Verified result |
| --- | --- |
| D3-A MySQL and architecture | 8 tests, 123 assertions |
| D3-B MySQL and architecture | 21 tests, 283 assertions |
| Final targeted MySQL and architecture | 28 tests, 394 assertions, including a two-connection settlement race |
| Targeted Chromium | 1 test, using an intercepted provider script to observe the Checkout callback form |
| Pint, Larastan, ESLint, Stylelint, OpenAPI lint | Passed |
| Vite build and gzip budgets | JS 2,191 bytes and CSS 6,190 bytes |
| Gitleaks source diff | Zero matches |

The first D3-A run caught the membership projection and middleware-priority mismatch. The fix applies the owner policy to the selected tenant and runs rate limiting without requiring the tenant context before its middleware executes. The final production-mode regression verifies that the adapter remains disabled even when its switch is on.

Context7 returned the Laravel 13.x HTTP client, locks, routes and middleware documentation through its current-index fallback. The provider adapter follows official order receipt lookup, Checkout signature verification and payment fetch behavior. [Razorpay order lookup](https://razorpay.com/docs/api/orders/fetch-all/) · [Checkout integration](https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/integration-steps/) · [Payment fetch](https://razorpay.com/docs/api/payments/fetch-with-id/)

## Remaining acceptance

On baseline `b740c62`, 144 PHP tests with 1,653 assertions passed on disposable MySQL and all 12 Chromium tests passed after one MFA timeout rerun. Semgrep, Gitleaks, Composer and npm Audit, the Laravel configuration fallback, passive ZAP MCP and hosted Sentry MCP ran. The baseline report retains Medium finding D3-RG-001 as originally recorded. [Baseline regression and security report](../artifacts/test-reports/day-03/current-regression/security/security-summary.md)

### Payment channels follow-up · `38ef41e`

- The public plans catalogue hands off checkout to an authenticated owner of an existing free workspace and returns to the website with a short-lived signed URL. The Customer Admin Subscription screen also supports the free-to-paid upgrade. The server sets the published price and applies the paid plan only after verified capture.
- Super Admin Finance records Cash, Bank Transfer and UPI payments and displays verified Razorpay captures automatically. Bank Transfer and UPI require a transaction ID and a privately stored, ClamAV-scanned screenshot. Cash needs only the company and payment method. A different authorized finance user reviews the payment before a subscription period is applied. The assigned paid plan supplies the amount.
- A repeated checkout submission or new request key for the same upgrade reuses the provider order. Failed, authorized-only, refunded, foreign-order, wrong-currency and wrong-amount results cannot grant access. Duplicate callback and webhook delivery apply one subscription period. The late signed callback case also passes without renewed recent authentication. That case previously reproduced D3-RG-001.
- The full local regression passed 148 MySQL/PHP tests with 1,763 assertions. All 13 Chromium cases passed counting the isolated rerun of the billing spec. The initial browser run recorded one assertion failure because it queried a fieldset instead of the disabled fields. Four HTTP smoke cases passed on the migrated local database. Pint, Larastan, frontend lint, OpenAPI lint and asset budgets passed. JavaScript is 2,379 bytes gzip and CSS is 6,190 bytes gzip. Gitleaks found zero matches in the staged billing source. The sole Semgrep case was an existing test-only command deleting its fixed fixture path, recorded as a false positive. [Payment regression evidence](../artifacts/test-reports/day-03/payment-regression/verification.json)

Razorpay's hosted sandbox remains unverified because the local test account and webhook are unconfigured. Public registration and first-time paid checkout for customers without a workspace remain pending. Resume D3-C recurring mandates before completing D3-D ledger, invoices and refunds, D3-E finance reports and D3-F through D3-K Customer CRM. The final Day 3 verification gate is pending. [Earlier targeted evidence](../artifacts/test-reports/day-03/part-c/verification.json)

### Recurring mandate follow-up · `8d88fdd`

The local test-mode operator command links an already-authorized Razorpay mandate to one existing paid workspace subscription. It verifies the merchant's subscription record, the matching local subscription reference, customer authorization state, quantity, currency, price and interval. The provider toggle defaults to off. Signed mandate events use the existing durable inbox. A verified captured payment and its matching paid invoice grant one period. Duplicate invoices and payment IDs cannot grant a second period. Failure, pause or cancellation do not erase paid time. Existing scheduled grace and expiry still apply.

The 16-test MySQL billing suite passed with 317 assertions, including out-of-order event protection and real ClamAV proof scans. The additive migration ran against local MySQL and the isolated verification schemas. The actual hosted subscription enrollment, capture and webhook tests require approved Razorpay sandbox credentials. No initial mandate is created or charged by the operator command. [Razorpay subscription webhook reference](https://razorpay.com/docs/webhooks/subscriptions/) · [Razorpay invoice verification](https://razorpay.com/docs/api/payments/invoices/fetch-with-id)

The independent review confirmed Medium finding D3-RG-002. After owner approval, `3a39a6b` moved new billing records to a stable merchant identity and retained verified legacy key aliases. The rotation regression proved that the replacement key reconciles pending checkout and recurring billing for the same merchant. An unrelated merchant cannot settle either. The focused MySQL suite passed 19 tests with 366 assertions. Records already orphaned before migration require separate verification of their original provider account. [Current verification](../artifacts/test-reports/day-03/mandates/verification.json) · [Independent review and fix](../artifacts/test-reports/day-03/mandates/security/ai-security-audit.md)

The final Day 3 gate remains pending on the hosted Razorpay sandbox, public account enrollment, the remaining finance and CRM parts and the end-of-day verification on that complete scope.

The current full disposable MySQL suite passed 152 tests with 1,838 assertions on the fixed source. The preceding complete Chromium run passed 13 cases, and both billing browser cases passed after the fix. Current security evidence covers static analysis, both dependency audits, the Laravel configuration fallback, redacted Gitleaks, passive ZAP MCP and one hosted synthetic Sentry event retrieved via MCP. [Interim security summary](../artifacts/test-reports/day-03/mandates/security/security-summary.md)

### D3-D · SaaS invoices, payments and refunds · `f5288ed`

Super Admin Owner and Finance can open the subscription ledger, numbered invoice and refund history. Settlement writes one immutable invoice alongside a checkout capture, recurring capture or approved manual payment. The additive migration snapshots historical settled payments, and invoice totals stay stable when the company or published plan changes. Historical manual billing cycles are shown as unavailable when the old records do not uniquely identify the cycle.

The ledger records executed refunds. Razorpay test refunds are fetched from the original merchant and matched by processed status, payment ID, currency and amount. A separate finance user approves or rejects the entry. Pending and approved refunds cap further requests at the original payment. Rejecting a pending refund releases the reserved amount. The original payment and subscription grant remain recorded.

The final scoped suite passed 22 PHP/MySQL tests with 473 assertions. Two real MySQL connections competed for the same refundable balance and one reservation succeeded. The earlier payment settlement race still produced one invoice. The real platform Chromium flow verified navigation, mobile overflow, axe checks and MFA. Pint, Larastan, frontend lint and asset budgets passed. Semgrep reported zero findings in 19 scoped files, and Gitleaks reported zero matches. [D3-D evidence](../artifacts/test-reports/day-03/part-d/verification.json)

Hosted Razorpay reconciliation could not execute with the local provider configuration. The saved implementation continues with D3-E finance reporting, then D3-F through D3-K CRM. The Day 3 final gate remains pending.

### D3-E · Finance reports · `bc88fcb`

Super Admin Owner and Finance can report settled payments and approved refunds by their own ledger dates. The report shows current outstanding upgrade checkouts and overdue renewals for previously paid subscriptions. Local dates become half-open UTC ranges, including across daylight-saving changes. Date and billing cycle filter the totals. Activity status filters the paginated rows and CSV download.

The CSV requires recent confirmation and adds an audit event. Amounts stay in integer minor units for reconciliation. Company and plan fields beginning with spreadsheet formula markers export with a visible text prefix. The export accepts up to 5,000 rows and asks for narrower filters when that limit is exceeded. [OWASP CSV injection guidance](https://owasp.org/www-community/attacks/CSV_Injection)

Eight MySQL tests passed with 211 assertions. The tests reconciled CSV amounts and timezone boundaries, proved Finance authorization and confirmed two finance-report queries for a 25-row page. The scoped Chromium platform flow passed with live filters, desktop and mobile layouts, and axe checks. Pint, Larastan, frontend lint, budgets, Semgrep and Gitleaks passed. The additive report index ran on testing and local MySQL. The initial renewal fixture violated the MySQL time-order constraint and was corrected. [D3-E evidence](../artifacts/test-reports/day-03/part-e/verification.json)

Day 4 is authorized after Day 3 acceptance.

### D3-F · Lead pipeline and status master · `170a6c6`

Customer Admin can create manual leads with request-key idempotency, search/paginate the list-only directory, prioritize interested/callback leads, add custom tenant statuses (`ManageCompany`), track immutable `lead_activity` history, and filter via dependent attribution chips (`source`, `campaign_id`, `ad_set_id`, `ad_group_id`, `ad_id`, `form_id`). Invalid pipeline transitions (`non-new -> new`, `closed -> qualified`) return `409` and premature conversion endpoints remain absent (`404`).

On 1 December, Context7 returned `/laravel/framework` (`v13.37.0`) query builder, pagination, validation, and gate docs. `LeadController.php` was formatted with Pint and `LeadPipelineTest.php` added search-escaping, closed-to-qualified denial, and status-permission regressions. Pest passed `9 tests / 198 assertions` (`LeadPipelineTest`, `LeadActivityTest`, `Architecture`), Larastan passed with `0 errors`, Pint passed, ESLint passed (`0 errors`), Vite build and asset budgets passed (`JS 58,889 / CSS 8,537` gzip bytes; Stylelint retains 16 pre-existing errors in `components.css`). [D3-F summary](../artifacts/test-reports/day-03/part-f/summary.md)

### D3-GATE · Day 3 assessment & security verification

On 1 December, the Docker-free `D3-GATE` assessment ran across the completed Day 3 scope (`B01`–`B03`, `B05`, `C02`, `C03`, `C04`, `C12`, `C01`). **Zero Critical or High findings** were found. Playwright (`8` specs), Larastan (`0` errors), Semgrep (`0` findings across 15 CRM files), Gitleaks (`laravel/app`, `0` leaks), Composer Audit (`0` vulnerabilities), OpenAPI contract lint, Vite build/budgets, Laravel security config check, and ClamAV (`12/12` tests, `222` assertions) passed. Full Pest (`173` passed, `4` failed, `1` error, `1` skipped) surfaced 3 ClamAV env-var misses (subsequently passed) plus 2 test-hygiene findings (`D3-GATE-001` `BillingCaptureConcurrencyTest` `saas_email_outbox` FK teardown and `D3-GATE-002` `WebsiteRegistrationTest` stock stub), both subsequently fixed and verified (`remediation-pest.xml`: `2` passed, `11` assertions). `npm audit` reported 1 indirect devDependency (`cross-spawn`). Hosted Razorpay sandbox (`B01`–`B03`) remains unconfigured/blocked, and ZAP/Sentry MCP were not run in this session. [D3-GATE summary](../artifacts/test-reports/day-03/gate/summary.md) · [Audit](../artifacts/test-reports/day-03/gate/ai-security-audit.md)

### D3-K · CRM dashboard and today's work

`CrmDashboardController` serves accurate lead/pipeline totals (`total`, `new_count`, `interested`, `callback_due`), `due` (`today`, `overdue`, `upcoming`, `all`), `scope` (`all`, `mine`), and `kind` (`follow_up`, `site_visit`) filters, plus `$assignees` for inline task rescheduling, with links only to implemented lead records and zero invented client/project/payment metrics. `EditLeads` gate (`viewer` denied `403`), tenant isolation, and CRM domain query budget (≤5 CRM queries) are verified.

On 1 December, Context7 returned `/laravel/framework` `Connection::getQueryLog`, `AuthorizesRequests::authorize`, `Builder::paginate`, and `Gate` docs. Pest passed `14 tests / 333 assertions` (`CrmDashboardTest`, `FormBuilderWidgetTest`, `PublicLeadIntakeTest`, `LeadActivityTest`, `LeadPipelineTest`, `Architecture`), Larastan passed with `0 errors`, and Pint passed. All Day 3 CRM implementation parts are complete; `D3-GATE` is next. [D3-K summary](../artifacts/test-reports/day-03/part-k/summary.md)

### D3-J · Form builder and widget studio

The versioned form builder (`lead` forms and `questionnaire` templates) retains immutable published versions in `lead_form_versions`, enforces optimistic revision locks (`409`), validates `origins` allowlists and numeric `pixel_id` without leaking `pixel_id` on public widget HTML, sets `HostBoundary` CSP `frame-ancestors` headers (`'none'` + `X-Frame-Options: DENY` when empty), escapes unsafe HTML/script titles, and exposes normal hosted widget URLs with desktop/mobile (390px) preview in `form-edit.blade.php`.

On 1 December, Context7 returned `/laravel/framework` Blade escaping (`CompilesEchos` / `BladeCompiler`) and `ResponseTrait::header` docs. Pest passed `13 tests / 303 assertions` (`FormBuilderWidgetTest`, `PublicLeadIntakeTest`, `LeadActivityTest`, `LeadPipelineTest`, `Architecture`), Larastan passed with `0 errors`, and Pint passed. [D3-J summary](../artifacts/test-reports/day-03/part-j/summary.md)

### D3-I · Public lead intake and questionnaire shares

Public widget intake (`POST /widget/{form}` on `forms_host`) now validates published lead forms against allowed `Origin` headers (`403` when disallowed or missing with an allowlist), enforces `consent` (`accepted`), `interested`, dynamic `LeadFormSchema::answers()`, `LeadSource` attribution rules, prohibited internal/conversion fields, `public-crm` rate limits (30/min per IP, 120/min per form), and request-key idempotency (`widget:<form>:<request_key>`) returning one lead on replay and `409` on conflicting payloads. Stateless `widget.blade.php` renders without session/CSRF dependencies or tenant ID exposure. Questionnaire shares (`/q/{share}`) enforce expiring/revocable SHA-256 fragment tokens and idempotent answer submission.

On 1 December, Context7 returned `/laravel/framework` `ThrottleRequests` / `RateLimiter` docs. Pest passed `12 tests / 265 assertions` (`PublicLeadIntakeTest`, `LeadActivityTest`, `LeadPipelineTest`, `Architecture`), Larastan passed with `0 errors`, and Pint passed on all modified PHP files. [D3-I summary](../artifacts/test-reports/day-03/part-i/summary.md)

### D3-G · Lead detail, follow-up rescheduling, and Q&A pagination

Lead detail now preserves independent query-string paginators (`activity_page`, `tasks_page`, `notes_page`, `responses_page`) via `withQueryString()`, and the JSON lead detail endpoint returns paginated `responses` alongside `responses_pagination` metadata. Open follow-ups and site visits can be rescheduled via `LeadWork::reschedule` (`PATCH /leads/{lead}/tasks/{task}/reschedule` and `/api/v1/leads/{lead}/tasks/{task}/reschedule`), enforcing open state (`409` if closed), site-visit `location` (`422` if empty), active tenant-member assignee (`404` if foreign), and recording `task.rescheduled` in `lead_activity`.

On 1 December, Context7 returned `/laravel/framework` pagination docs (`AbstractPaginator::appends` / `preserveQuery`). Pest passed `10 tests / 224 assertions` (`LeadActivityTest`, `LeadPipelineTest`, `Architecture`), Larastan passed with `0 errors`, and Pint passed on all modified PHP files. [D3-G summary](../artifacts/test-reports/day-03/part-g/summary.md)

### D3-H · Inline call questionnaire

The Customer Admin Call Outcome drawer supports a prebuilt brief, a saved template or custom questions. The inline editor supports short text, long text, dropdown options and required answers. Staff can add and remove questions without losing their call notes. Laravel still validates the existing questionnaire schema. A rejected save restores both the draft and the entered questions.

The focused MySQL run passed 4 tests and 105 assertions, covering lead operations, Site Visits, duplicate calls and tenant isolation. Chromium passed a real draft, rejected save, corrected save and link generation. Scoped ESLint, Pint, Larastan, the Vite build and gzip budgets passed. Context7 returned Laravel validation documentation via its current-index fallback. [MySQL report](../artifacts/test-reports/day-03/part-h/phpunit.xml) · [Chromium report](../artifacts/test-reports/day-03/part-h/browser/browser.xml)

D3-G still has follow-up rescheduling and Q&A pagination acceptance to finish. Public lead form submissions remain deferred. Hosted Razorpay and the Day 3 final gate remain pending.
