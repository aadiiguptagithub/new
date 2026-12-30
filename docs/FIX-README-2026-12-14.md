# Atelier BOQ — Fix README (SaaS Admin + User Panel)

**Audit date:** 14 Dec 2026
**Audit type:** read-only. No code was changed during the audit.

**Sources:**
- 5 independent code audits:
  - SaaS security
  - SaaS features
  - User-panel security
  - User-panel features
  - Failing-test root cause
- Full Pest run: 409 tests, 392 passed, 17 failed or errored.
- `composer audit` and `npm audit`.
- Manual re-verification of every Critical/High item.

Use this file as the task list for Antigravity. Each task has an **ID**, **priority**, **files**, **what is wrong**, **how to fix** and **how to verify**. Do tasks **in the order given** (P0 → P3). Paths are relative to `laravel/` unless they start with `docs/`, `tools/` or `.tools/`.

---

## 0. Rules for whoever fixes this (read first)

1. Read `AGENTS.md` → `RULES.md` → `MEMORY.md` → `TASKS.md` before starting.
2. **Fix one task ID at a time.** After each one, run its "Verify" commands, then commit with a message like `fix(SEC-01): …`.
3. **Do not change these without owner approval:**
   - `reference-ui/*.html`
   - `resources/views/workspace/boq/builder-summary.blade.php`
   - `.tools/database.json` (credentials)
   - `tests/Snapshot/goldens/*`
4. Keep the stack as it is:
   - MySQL only: `127.0.0.1:3307`. No SQLite, no Redis.
   - Strict CSP: no inline `style=""` or `<script>`.
   - Keep the global `/confirm-access` removal. Sensitive saves use the inline `<x-admin-password-confirm />`.
5. **Never** log or echo passwords, API keys or secrets.
6. Standard verification after every task:

```powershell
Set-Location "c:\xampp\htdocs\atelier-boq\laravel"
npm.cmd run lint
npm.cmd run build
npm.cmd run budgets          # js <= 102400, css <= 61440 gzip bytes
..\.tools\php\php.exe artisan view:clear
..\.tools\php\php.exe artisan config:clear
..\.tools\php\php.exe artisan route:clear
..\.tools\php\php.exe vendor/bin/phpstan analyse --memory-limit=1G
..\.tools\php\php.exe vendor/bin/pest <test files for the task>
# after green:
..\.tools\php\php.exe artisan config:cache
..\.tools\php\php.exe artisan route:cache
(Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:8000/up?warm=1").StatusCode   # expect 200
```

7. For any new migration, run it on **both** databases: `artisan migrate --force` and `artisan migrate --env=testing --force`.

---

## 1. Priority overview

| Priority | Meaning | Task IDs |
|---|---|---|
| **P0** | Security holes. Fix today. | SEC-01, SEC-02, SEC-03, SEC-04 |
| **P1** | Security hardening + dependency upgrades | SEC-05 … SEC-13 |
| **P2** | Failing tests + real functional bugs | TEST-01 … TEST-10, BUG-01 … BUG-16 |
| **P3** | Incomplete features + UX consistency | FEAT-01 … FEAT-14, UX-01 … UX-08 |

---

## 2. P0 — Critical / High security (both panels)

### SEC-01 · MFA bypass via forced re-enrollment (CRITICAL · both panels)
**Files:**
- `routes/auth.php:30-31`
- `app/Http/Controllers/Auth/MfaController.php:36-45` (`store`) and `:73-81` (`confirm`)
- `app/Domain/Identity/Actions/MfaEnrollment.php:29-31`

**Problem:**
- `POST /security/mfa` and `/security/mfa/confirm` are registered outside the `panel.mfa` group.
- `store()` never checks `session('mfa_at')`.
- With `force=1`, `MfaEnrollment::start()` sets `two_factor_confirmed_at = null`. `RequireMfa` then stops asking for MFA.

**Result:** a stolen password alone gives full Super Admin or owner access.

**Fix:**
1. At the top of `MfaController::store()` and `confirm()`, copy the guard that `toggle()` already has (line 50):
   ```php
   $account = $request->user();
   if ($account->two_factor_confirmed_at && ! $request->session()->get('mfa_at')) {
       return redirect(PanelResolver::path($request, '/two-factor-challenge'));
   }
   ```
2. In `MfaEnrollment::start()`, refuse `$force === true` unless the caller passes a flag saying the session is MFA-verified. Simplest option: add a `bool $sessionVerified` parameter and throw a `ValidationException` when `$force && ! $sessionVerified`.
3. Record a `SecurityEvent` (`mfa.reenroll.blocked`) when the guard triggers.

**Verify:** add a Pest test, e.g. `tests/Security/MfaReenrollmentBypassTest.php`, for both `admin.atelier.test` and `app.atelier.test`:
- Create a user with confirmed MFA.
- Sign in **without** `mfa_at`.
- `POST /security/mfa` with `password` and `force=1`.
- Assert a redirect to `/two-factor-challenge`, and that `two_factor_confirmed_at` is still **not null** in the DB.

---

### SEC-02 · Any member can switch off a tenant's owner-MFA requirement (HIGH · user panel)
**Files:**
- `routes/workspace.php:42`
- `app/Http/Controllers/Workspace/RegistrationController.php` → `skipMfa()`

**Problem:**
- `/onboarding/mfa/skip` sits only behind `panel.auth` + `panel.verified`.
- It updates `tenants.owner_mfa_required = false` for whatever `tenant_id` is in the session. Any member can put any of their tenants there via `/tenants/switch`.
- This defeats the per-company MFA requirement set by the Super Admin.

**Fix:**
1. In `RegistrationController::store()`, after the new tenant is created, store `session(['onboarding_tenant_id' => $tenant->id])`.
2. In `skipMfa()`:
   - Abort 403 unless `session('onboarding_active')` is set **and** `session('onboarding_tenant_id')` exists.
   - The caller must have an **active `owner` membership** for that tenant.
   - Update only `where('id', session('onboarding_tenant_id'))`.
   - Then `forget('onboarding_tenant_id')`.
3. Never clear the flag when the platform admin set it. Add a migration with a boolean `owner_mfa_required_by_platform` (default false), set it in `Platform\CompanyController` (around line 99) when the admin turns the requirement on, and skip the update in `skipMfa()` when it is true.

**Verify:** Pest test with a viewer member of tenant B:
- Switch to B, then `POST /onboarding/mfa/skip` → expect 403, and `owner_mfa_required` unchanged.
- A real onboarding owner can still skip, when the platform setting allows it.

---

### SEC-03 · Owner takeover via delegated "Team & roles" permission (HIGH · user panel)
**Files:**
- `app/Domain/**/WorkspaceRoles.php`:
  - `resolveRoleChoice` (~line 314)
  - `updateMember` (~272-307)
  - `addMember` (~205-261)
- `app/Http/Controllers/Workspace/TeamRoleController.php:69-100`

**Problem:**
- A member with only the `team.manage` permission (possible through a custom role) can:
  - give themselves the built-in `owner` role, then demote or suspend the real owner;
  - use the "add member" path with the owner's email and `viewer` role, which updates the existing membership with **no last-owner check**.
- The same path also re-activates suspended members.

**Fix:**
1. In `resolveRoleChoice`/`updateMember`/`addMember`:
   - Only a caller whose **own** membership `role === 'owner'` may grant the `owner` role, or edit/suspend a member whose role is `owner`. Otherwise throw `AuthorizationException` (403).
2. Run the existing "last active owner" check in **every** path that changes role or status, including `addMember`'s update branch.
3. A non-owner may never change their **own** membership role or status.

**Verify:** Pest test:
- A custom role holding `team.manage` cannot promote itself to owner, and cannot demote or suspend the owner (expect 403).
- `addMember` with the owner's email → 403 or a validation error; the owner remains owner.

---

### SEC-04 · Billing authorization checks "owner of ANY tenant" (MEDIUM, but affects money → P0)
**Files:**
- `app/Policies/MembershipPolicy.php:19`
- Used by `BillingOrderController` (`:35,90,122,130,139`) and `StoreBillingOrderRequest:14`.

**Problem:** the query is
`Membership::query()->where('user_id', …)->where('status','active')->where('role','owner')->exists()`
and it has **no tenant filter**. A viewer in company B who owns company A can view and change B's plan and billing.

**Fix:** add `->where('tenant_id', app(\App\Domain\Tenancy\TenantContext::class)->id())`. The tenant context must be set on those routes; it already is under the `tenant` middleware.

**Verify:** Pest test where a user owns tenant A and is a viewer in tenant B:
- With B active, `GET /account/billing` → 403.
- `POST` to the billing order route → 403.

---

## 3. P1 — Security hardening

### SEC-05 · Upgrade vulnerable Composer packages
**Problem:** `composer audit` reports the following.
- `laravel/framework` **v13.44.1** has 10 medium advisories, including:
  - open-redirect bypass;
  - X-Forwarded-Prefix URL / password-reset-link injection;
  - `whereRelation` operator injection;
  - `distinct` validation DoS.
- `spomky-labs/pki-framework` <1.6.4: several **high**.
- `spomky-labs/cbor-php` <3.4.3: **high**.
- `web-auth/webauthn-lib` <5.3.18: attestation bypass.
- `nesbot/carbon` ≤3.15.1 and `guzzlehttp/guzzle`: low/medium.

**Fix:**
```powershell
Set-Location "c:\xampp\htdocs\atelier-boq\laravel"
composer update laravel/framework spomky-labs/pki-framework spomky-labs/cbor-php web-auth/webauthn-lib nesbot/carbon guzzlehttp/guzzle --with-dependencies
composer audit
```

**Verify:**
- `composer audit` shows no advisories, or only ones that are accepted and documented.
- Then run the **full** Pest suite and compare against the baseline in section 7.

### SEC-06 · Inline admin password can be brute-forced
**Files:**
- `app/Http/Middleware/RequireRecentConfirmation.php:23-27`
- `app/Providers/AppServiceProvider.php` (rate limiters, around line 86)

**Problem:** a wrong `admin_password` only throws a validation error. The only limit is the shared `plan-write` limiter at 30/min.

**Fix:**
1. Add a `RateLimiter::for('admin-password', …)`: 5 per minute plus 30 per day, keyed by `user id + IP`.
2. In the middleware, hit the limiter on each failure.
3. Record `SecurityEvent::record($user, 'password.confirm.failed')`.
4. After 10 failures, log the session out (`Auth::logout()` + `session()->invalidate()`).

**Verify:** Pest test — 6 wrong passwords in a row return 429 or a lockout message, and the correct password still works after the decay.

### SEC-07 · Password-free 5-minute window, including right after login
**Files:**
- `RequireRecentConfirmation.php:29,34-42`
- `app/Http/Controllers/Auth/SessionController.php:39`

**Problem:** the login sets `password_confirmed_at`, so every sensitive save is password-free for 5 minutes after login.

**Fix:**
1. Remove the `password_confirmed_at` write from `SessionController` (login).
2. Product decision (ask the owner): keep a short window (e.g. 2 minutes) after an *inline* confirmation, or require the password on every save.
3. The UI text "Session verified · Optional" in `components/admin-password-confirm.blade.php` must match whichever is chosen.

**Verify:** right after login, `POST /plans` without `admin_password` → validation error, or 403 for JSON.

### SEC-08 · SSRF in AI Connect `base_url` (both panels)
**Files:**
- `app/Domain/Ai/AiConnectionStore.php:297-329` (`assertSafePublicHttpsUrl`)
- `app/Domain/Ai/AiProviderClient.php:63-64,148`

**Problem:**
- Only the hostname string is checked, so `169.254.169.254.nip.io` passes.
- Redirects are followed.
- Provider error bodies are echoed back to the user.
- Tenant owners can use this too.

**Fix:**
1. Resolve the host with `dns_get_record` / `gethostbynamel`. Reject any private, loopback, link-local or reserved IP (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`).
2. Pin the resolved IP with the cURL `CURLOPT_RESOLVE` option.
3. Add `->withoutRedirecting()` to the HTTP client.
4. Return a generic "Provider request failed" message instead of the provider body. Log a scrubbed version server-side.
5. Optional: an allowlist of known provider hosts (OpenAI, Google AI Studio, DeepSeek, dl.new, OpenRouter, Anthropic).

**Verify:** Pest test — saving `https://169.254.169.254.nip.io/v1` or `https://127.0.0.1.nip.io` gives a validation error.

### SEC-09 · Backup download and "reveal access" are GET routes without re-auth
**Files:**
- `routes/platform.php:97` (`companies/{company}/reveal-access`)
- `routes/platform.php:110` (`settings/backup/{archive}/download`)
- `Platform/CompanyController.php:148-149`

**Fix:**
1. Change both routes to `POST` with `panel.recent:password`.
2. Change the buttons in the views (`platform/companies/show.blade.php`, `platform/settings/backup.blade.php`) into small forms with `<x-admin-password-confirm compact />`.
3. Update `tests/Feature/CustomersAndPlansE2eTest.php:254-255`, which currently expects GET.

**Verify:** a GET returns 405; a POST without a password is rejected; a POST with the password works.

### SEC-10 · Seat limit not enforced when adding team members (user panel)
**Files:** `WorkspaceRoles::addMember` (~239-249) and the suspended→active branch of `updateMember`.

**Fix:**
1. Call `ManageQuota::reserve(QuotaResource::Seats, 'member:'.$publicId, 1)` inside the transaction, as `AccountInvitations.php:101` already does.
2. Release the seat on suspend or remove.

**Verify:** on a plan with 1 seat, adding a 2nd member fails with a quota message.

### SEC-11 · Adding a co-worker creates a verified account the adder controls (user panel)
**Files:** `WorkspaceRoles.php:205-211,260-261` and `TeamRoleController.php:69-70`.

**Problem:**
- The app creates a user for any email address, with `email_verified_at = now()`.
- It shows the password-setup link to the adder.

**Fix:**
1. Use the existing `AccountInvitations` flow: the token is emailed to the invitee, who accepts it.
2. Do not set `email_verified_at`.
3. Do not show the reset URL to the adder.

**Verify:** after adding a member, an invitation row exists, the user stays unverified, and no reset link appears in the response.

### SEC-12 · Storage quota and image-bomb protection for uploads (user panel)
**Files:**
- `SiteVisitAttachments::upload` (`:44-110`, `:206`)
- `BoqLineEditor.php:113-114`
- `BoqReferenceImage.php:57`

**Fix:**
1. Reserve the `QuotaResource::Storage` bytes for each upload, and release them on delete.
2. Before `imagecreatefromstring()`, call `getimagesizefromstring()`. Reject anything over 40 MP or over 8000 px on a side.
3. Long term: store BOQ reference images as files, not base64 inside JSON columns.

### SEC-13 · Lead widget spam protection (user panel public form)
**Files:**
- `PublicWidgetController::submit` (`:143-152`)
- `PublicWidgetController.php:508` (consent checkbox is `checked`)
- `AppServiceProvider.php:91-95`

**Fix:**
1. Add a honeypot field plus a minimum fill time (e.g. 3 s). Optionally use reCAPTCHA/Turnstile, reusing the existing captcha settings.
2. When the form has **no** allowed origins, accept only submissions from the hosted widget page (check `Origin`/`Referer` = the forms host).
3. Add a per-tenant daily submission cap.
4. Remove the `checked` attribute so consent is **unchecked by default** (needed for legal consent).

### Lower-priority security items (do after the above)

| ID | Item | Fix |
|---|---|---|
| SEC-14 | `/renewals/tasks` toggle and delete have no owner/assignee check (`PlatformDashboardController.php:480-527`) | Allow only the creator, the assignee, or a platform owner. |
| SEC-15 | `/renewals/sync` runs `Artisan::call` inside the web request | Dispatch a queued job, or add a 1/min limiter. |
| SEC-16 | `panel.recent:strict` checks MFA freshness only for JSON (`RequireRecentConfirmation.php:35`) | Enforce it for HTML forms too. |
| SEC-17 | Platform MFA is optional by default (`RequireMfa.php:25-31`) | Default `require_platform_mfa = true` for the Super Admin panel. |
| SEC-18 | `.env`: `SESSION_SECURE_COOKIE=false`, `SESSION_ENCRYPT=false` | Must be `true` in production. Force `secure` when the request is HTTPS. |
| SEC-19 | Registration enumerates accounts (`unique:users,email`) and has no CAPTCHA (`RegistrationController::store:60`) | Return a generic error and add a captcha. |
| SEC-20 | Signed public PDF links also serve **draft** quotations for 7 days (`QuotationDelivery.php:474,344`) | Allow only `sent`/`accepted`. |
| SEC-21 | `LeadFormController::canPublish` (`:288`) checks the raw role, so custom roles with `company.manage` can't publish | Use a Gate/permission check. |
| SEC-22 | Site-visit download filename is built by hand (`LeadActivityController:492`) | Use `HeaderUtils::makeDisposition`. |

---

## 4. P2 — Failing tests (fix the code or the test as stated)

Baseline: **409 tests — 392 pass, 17 fail or error.**

| ID | Test | Root cause | Exact fix |
|---|---|---|---|
| TEST-01 | `tests/Feature/PlatformLoadTest.php:116` (20 > 15 queries) | `/renewals` (`PlatformDashboardController::work`) runs about 15 queries in the controller, plus about 5 from session/layout. Also, `PlatformSettings::read()` skips its per-request memo when `app()->runningUnitTests()`. | (a) Merge the 4 "Needs attention" feeds into one `UNION ALL`. (b) Load the company and staff pickers only when the task drawer opens (small JSON endpoint). (c) Fold the open-ticket count into the summary query and reuse it in the layout composer. (d) Use `simplePaginate` for follow-ups. (e) Remove the `runningUnitTests()` bypass in `PlatformSettings::read()`, and clear the memo on write. |
| TEST-02 | `tests/Database/InfrastructureTest.php:42` (MySQL 1553) | `database/migrations/2026_12_11_020000_add_performance_columns_and_indexes.php` `down()` drops `boq_qdeliv_tenant_quote_opens_idx`, but the FK `(tenant_id, quotation_id)` now depends on that index. | In `down()`, first create a `(tenant_id, quotation_id)` index named `boq_quotation_deliveries_tenant_id_quotation_id_foreign` (guarded by `hasIndex`), **then** drop `boq_qdeliv_tenant_quote_opens_idx`, in separate `Schema::table` calls. Note: `atelier_test` was left half rolled back; the `hasIndex` guards make a re-run safe. |
| TEST-03 | `tests/Api/VersionedApiContractTest.php:119` | `docs/openapi.yaml` is missing 4 routes: `/api/v1/platform/ai/ask`, `/api/v1/ai/ask`, `/api/v1/ai/autofill`, `/api/v1/ai/apply`. | Copy the structure of `/api/v1/platform/dashboard` (around line 3362). Use `servers` `admin.atelier.test:8000` or `app.atelier.test:8000`, `security` `platformSession`/`workspaceSession`, and responses `200,401,403,404,422,429,500` plus `502`. Request: `prompt` (string, required, max 1200) and `current_path` (string, nullable, max 200). For `apply`: `action` enum `create_catalogue_items|create_categories|create_lead` and `items` (1-15 objects). |
| TEST-04 | `tests/Snapshot/QuotationDocumentTest.php` | `workspace/quotations/document.blade.php:115,141` read `$line['amounts']['subtotal_minor']` with no fallback. **Also**, the golden file still has the old layout. | Use `(int) ($line['amounts']['subtotal_minor'] ?? 0)` on both lines. Regenerating `tests/Snapshot/goldens/quotation-document.txt` **needs owner review** (rule 3). |
| TEST-05 | `tests/Feature/BoqCalculationTest.php:48` | The test is out of date. The controller now redirects to the friendly route `workspace.calculations.show` (`/boq-templates/{slug}/items/{slug}/calculation`). "Division by zero" is the *expected* validation message. | Update the test to expect `route('workspace.calculations.show', [FriendlyUrl::id($docId,'Calc scope'), FriendlyUrl::id($lineId,'Calc item')])`. Change the next `method=invalid` assertion the same way. |
| TEST-06 | `tests/Feature/BoqTemplateTest.php:201` (11 vs 12) | Whether the session is written depends on `_previous.url`, so the first and second GETs differ by one query. | Do an unmeasured warm-up GET to the same URL before `DB::enableQueryLog()`. |
| TEST-07 | `tests/Feature/WorkScheduleTest.php:24` | The dashboard sets `hidePageHeading => true`, so the description is never rendered, and the "Confirmed projects" KPI was renamed to "Projects". | Update the assertions (e.g. "Projects", "Approved value"), or render the description as visually hidden. |
| TEST-08 | `tests/Feature/WebsiteRegistrationTest.php:128` | Expects "Company profile"; the sidebar says "Company Profile" (`UiCatalogue.php:114`, `home.blade.php:46`). | Change the label to **"Company profile"**, which also matches the page title. Separately, 2 tests need the PHP `sockets` extension (environment). |
| TEST-09 | `tests/Security/MembershipAuthorizationTest.php:30` (422 vs 200) | `GET /?role=…` goes to `FoundationController::home`, which only validates `period`. | Add `'role' => ['prohibited']` to the validation in `FoundationController.php:32-34`. |
| TEST-10 | `tests/Database/BoqTemplateMigrationTest.php:10` | Leftover Playwright fixture rows in `atelier_test.boq_templates` (tenants 6050/6051, slugs `d4d-browser-*`). | Add teardown of `d4d-browser-*` tenants to `tests/Support/boq-calculation-browser-fixture.php`, then delete those rows from **atelier_test only**. |

### Environment-only failures (not code bugs: set up the local tools)

| ID | Test(s) | Fix |
|---|---|---|
| ENV-01 | `PlatformSettingsTest` B07, `CompanyInvitationDeliveryTest`, `MailDeliveryTest` (Mailpit) | Start Mailpit without rewriting `.env`: `.tools\mailpit\mailpit.exe --listen 127.0.0.1:8025 --smtp 127.0.0.1:1025 --allowed-hosts 127.0.0.1,localhost --disable-version-check --max 100 --database .tools\mailpit\mail.db` |
| ENV-02 | `CompanyManagementTest:88`, `ManualSubscriptionPaymentTest:41` (ClamAV) | In the same shell, set the variables and refresh the signatures: `$env:COMPANY_SCAN_EXECUTABLE='C:/xampp/htdocs/atelier-boq/.tools/clamav/clamav-1.5.5.win.x64/clamscan.exe'`, `$env:COMPANY_SCAN_DEFINITIONS='C:/xampp/htdocs/atelier-boq/.tools/clamav/clamav-1.5.5.win.x64/database'`, then `.tools\clamav\clamav-1.5.5.win.x64\freshclam.exe --config-file=.tools\clamav\clamav-1.5.5.win.x64\freshclam.conf --datadir=.tools\clamav\clamav-1.5.5.win.x64\database` (signatures are stale since 04-12, max age 96 h). |
| ENV-03 | `tests/Integration/LocalRecoveryTest.php` (`new_target_provision`) | The MySQL **root** login to `127.0.0.1:3307` is denied (error 1045). It worked on 05-12. **Needs owner approval** (credential state): restart mysqld once with an `--init-file` that re-creates or aligns `root@127.0.0.1` with the existing `database.json` root password, then delete the init file. Do **not** edit `database.json`. |
| ENV-04 | 2 tests in `WebsiteRegistrationTest` | Enable the PHP `sockets` extension in `.tools/php/php.ini`. |

---

## 5. P2 — Functional bugs

### 5a. SaaS Admin

| ID | Sev | Location | Problem | Fix |
|---|---|---|---|---|
| BUG-01 | High | `Platform/PlatformDashboardController.php:136-151` | The status donut loads **every tenant row** with no limit, buckets them in PHP, and uses the stored status, so expired trials still count as "Free Trial". | Use one SQL `GROUP BY` with a CASE on effective status (compare `ends_at` with now). Gate it by `$companyAccess`. Show an empty state when there are 0 tenants (around line 642). |
| BUG-02 | High | `layouts/panel.blade.php:37,101-106` | Search says "Search companies, plans, invoices…" but only searches page names. | Add a JSON search endpoint that searches companies, plans and invoices, limited to 5 each and filtered by role; or change the placeholder text. |
| BUG-03 | Med | `SaasInvoiceController.php:41-56` | `/payments` and `/invoices` run the same query. | `/payments` should list `billing_captures` plus approved `manual_subscription_payments`. |
| BUG-04 | Med | `SaasInvoiceController.php:44-45` | KPI totals add up all currencies and label them ₹. | Filter `currency='INR'`, or group by currency. |
| BUG-05 | Med | Dashboard, renewals, subscriptions, companies, invoices, audit, SMTP and backup views | Timezones are mixed: `Asia/Kolkata` is hard-coded, raw UTC is printed, and the `general.display_timezone` setting is ignored. | Create `App\Support\DisplayTime::format($utc, $format)`, which reads `display_timezone` (fallback `Asia/Kolkata`), and use it everywhere. Group dashboard month buckets with `CONVERT_TZ`. Renewals must use the same timezone as Today's tasks. |
| BUG-06 | Med | `platform/settings/gateway.blade.php:17,19` | Shows "Accepting live payments" even when `RazorpayGateway` returns null. | Base the label on the real gateway state. |
| BUG-07 | Low | `components/directory-pagination.blade.php` | The Rows selector is ignored on about 8 tables (refunds, captures, plan versions, staff, announcements, audit, company members/events, renewal follow-ups) and changes both tables on two-table pages. | Use `PerPage::resolve()` with a unique query key per paginator, or hide the selector. |
| BUG-08 | Low | `PlatformDashboardController.php:176-190` | Fake "Customize Theme" checklist item that is always done; the renewal item says 14 days while the Renewals page uses 7. | Remove the fake item and use 7 days everywhere. |
| BUG-09 | Low | `app/Support/UiCatalogue.php:246` | Sidebar Dashboard is not active on `/dashboard`. | Make the active pattern match both `platform.home` and `platform.dashboard`. |
| BUG-10 | Low | `PlatformBackupController.php:44-48`, `PlatformSettingsController.php:255` | `abort(409, msg)` shows a bare error page. | Throw a `ValidationException` (flash message) instead. |
| BUG-11 | Low | Renewals, announcements, subscriptions and manual-payment pickers | Capped at 50/100 companies with no search. | Use a searchable remote select backed by a JSON endpoint. |
| BUG-12 | Low | `PlatformOperationsController.php:140` | Audit export silently cuts off at 5,000 rows and leaves out `changes`. | Show a warning, add the column, and allow date-range exports. |

### 5b. User Panel

| ID | Sev | Location | Problem | Fix |
|---|---|---|---|---|
| BUG-13 | **High** | `Domain/Boq/BoqQuotations.php:95-98`, `BoqWorkspace.php:251` | Creating a revised **draft** immediately marks the previous quotation (even sent or accepted) as `superseded`. The client's live V1 link stops working before V2 is published. | Supersede the old quotation only when the new edition is **sent/published**. Until then V1 stays active, as the agreed flow says. |
| BUG-14 | **High** | `BoqQuotations.php:146-150` (`invalidate()`) | Saving a new BOQ version supersedes **all** older quotations, including accepted or final ones. | Exclude `accepted`/`is_final` quotations; supersede only through the explicit revise flow. |
| BUG-15 | Med | `BoqQuotations.php:73-82` | Each revision gets a new quote number (Q-YYYY-n+1), and the date/year come from UTC `now()`, so the quote shows the wrong date between 00:00 and 05:30 IST and the wrong year on 1 Jan. | Reuse `previous->number` for revisions (only the edition increments). Use the display timezone for the date and year. |
| BUG-16 | Med | `Workspace/BoqQuotationController.php:180-181` | `orderByDesc('id')->get()->keyBy('source_revision')` keeps the **oldest** quote, and the query is unbounded. | Use `orderBy('id')` (so the newest wins in `keyBy`) and add a limit. |
| BUG-17 | Med | `Domain/Boq/QuotationDelivery.php:422-439` | WhatsApp "send" marks the quote `sent` as soon as the wa.me link is generated, and Indian numbers like `0XXXXXXXXXX` are not normalised. | Strip a leading `0` and add `91`. Mark as sent only after the user confirms ("Mark as sent" button). |
| BUG-18 | Med | `QuotationDelivery.php:343` | The PDF link expires after 7 days regardless of `quote_valid_until`. | expiry = max(7 days, quote validity). |
| BUG-19 | Med | `Workspace/FoundationController.php:131-133` | The dashboard donut loads **all** projects (unbounded) and classifies them by name keywords. | Use a SQL `GROUP BY` on a project type column (add one if it is missing). |
| BUG-20 | Low | `QuotationDelivery.php:366-400` | Email is sent synchronously in the request, and the `sent` status is written outside a transaction. | Queue the mail job and update the status after the job succeeds. |
| BUG-21 | Low | `BoqWorkspace.php:361-372` | If the last instalment stage is invalid it is skipped, so the schedule adds up to less than the grand total. | Allocate the remainder to the last **valid** stage. |
| BUG-22 | Low | `workspace/quotations/document.blade.php:200-203` | The "Additional charges" row sits between Discount and Taxable amount, but the taxable amount excludes it, so the rows don't add up visually. | Move the row below Taxable amount, or include the charge in taxable (decide per GST rules). |
| BUG-23 | Low | `BoqQuotationController.php:105` | The lead picker is capped at 120 with no search. | Use a searchable remote select. |
| BUG-24 | Low | `FoundationController.php:224`, `ui/notifications.blade.php:60,95`, `leads/show.blade.php:17`, `leads/visits.blade.php:34` | The views strip a hard-coded `'DEMO - '` prefix. | Remove that code and clean the seed data instead. |

---

## 6. P3 — Incomplete features

### 6a. SaaS Admin

| ID | Feature | Current state | What to build |
|---|---|---|---|
| FEAT-01 | Admin subscription **upgrade / downgrade / renew / change cycle** | Missing. `ChangeSubscriptionRequest.php:17` only allows `in:suspend,resume`. | Add `change_plan`, `change_cycle` and `renew` actions in `ManageSubscriptions`, with a drawer on `/subscriptions` (plan, cycle, effective date, proration note) and `panel.recent:password` + an audit event. |
| FEAT-02 | Invoice **cancel / void** and manual invoice create | Missing; the PRD asks for "audited cancellation". | Add a `cancelled_at`/`cancel_reason` column, `POST /invoices/{number}/cancel` (password + audit), and exclude cancelled invoices from totals and reports. Also add search, date and status filters to `/invoices`. |
| FEAT-03 | Dashboard finance KPIs | Partial (counts only). | Add MRR, payments received in the last 30 days, and outstanding, using `SaasFinanceReport`. |
| FEAT-04 | Audit log filters | Partial: exact action and raw company ULID only, with raw IDs and JSON shown. | Add actor, company-name and date-range filters plus search; show names and `ReadableId` instead of ULIDs; show `changes` as a key/value list. |
| FEAT-05 | Email templates | Partial: custom templates are saved but never sent. | Either remove "Add template", or wire custom templates to triggers (event selector). |
| FEAT-06 | Email outbox / delivery log | Missing UI. | A page listing `saas_email_outbox` (status, retries) with a retry button. |
| FEAT-07 | Staff invitations | Partial. | List pending invitations, with resend and revoke. |
| FEAT-08 | Announcements | Partial. | Add plan/status targeting, and edit/delete for drafts. |
| FEAT-09 | Notification center | Partial (open tickets only). | Add pending manual payments, pending refunds and renewals due, with a read state. |
| FEAT-10 | Support tickets | Partial. | Let the admin create a ticket for a company; add assignment and unread state (see TASKS.md:117). |
| FEAT-11 | Gateway "check config" | Missing. | Add a button that runs a test Razorpay API call with the saved keys. |
| FEAT-12 | Tenant cancel / close account, company impersonation | Missing. | **Ask the owner first**; impersonation may be excluded on purpose. |

### 6b. User Panel

| ID | Feature | Current state | What to build |
|---|---|---|---|
| FEAT-13 | WhatsApp send | Partial (wa.me deep link only). | Fine for v1; add the "Mark as sent" confirmation (BUG-17). Use the WhatsApp Business API later. |
| FEAT-14 | Meta Pixel / CAPI and Lead Ads (M01/M02) | Missing or pending per `docs/module-status.json`. | Build per the PRD when that module is scheduled. |
| — | Billing upgrade (B01-B03 Razorpay) | Blocked per module-status. | Needs live gateway credentials and owner approval. |
| — | Quotation document golden (Q08) | Stale (see TEST-04). | Owner reviews the new layout, then regenerate the golden. |

Implemented and working, no action needed: leads, statuses, work schedule, site visits, call questionnaires, clients/projects/documents, BOQ builder, templates, calculations, rate catalogue + CSV import/export, quotation PDF designs, email send with PDF, accept/reject, installments, cost reports, lead forms + popup designs, team & roles (after SEC-03), support chat, AI autofill, appearance/themes.

---

## 7. P3 — UX consistency

| ID | Panel | Issue | Fix |
|---|---|---|---|
| UX-01 | Both | Currency formatting varies: `formatIndian` vs `format`, `₹` vs `USD 999.00` built by hand in about 8 places, and Plans hard-codes ₹. | One helper, `App\Support\Money::format(int $minor, string $currency)`, used everywhere. |
| UX-02 | Both | Timezone labels are mixed (UTC/IST/unlabelled). | Use `DisplayTime` (BUG-05) and label times with the timezone abbreviation. |
| UX-03 | Admin | Raw ULIDs in Audit logs; the filter asks for a "Company ID". | Use `ReadableId` and names (FEAT-04). |
| UX-04 | User | Raw ULIDs in `workspace/billing/index.blade.php:203` and `workspace/conversions/show.blade.php:3`. | Use `ReadableId::order()` and a readable project code. |
| UX-05 | Admin | Staff, Announcements and Audit pages have no KPI row; Staff has no empty state. | Add `<x-workspace-kpis>` and `<x-empty-state>`. |
| UX-06 | Both | Leftover preview components (`ui-kpis`, `ui-table`, `preview-status`, with "Backend pending" / "Presentation only" text) are still reachable via `/ui/{screen}`. | Delete them, or make sure every `/ui/{screen}` redirects. |
| UX-07 | User | "Edition N" (document/WhatsApp) and "V1/V2" (BOQ) are both used for the same flow. | Use **"V1, V2…"** everywhere, as agreed with the owner. |
| UX-08 | Admin | Date windows differ: 14 days vs 7 days vs "this fortnight". | Use 7 days everywhere. |

---

## 8. Things checked and found CLEAN (no action needed)
- **CSRF and middleware:** CSRF on every mutation; only the Razorpay webhook is exempt. Every platform route has auth, verified, MFA and throttle.
- **Webhook:** HMAC with `hash_equals`, replay dedupe, 128 KB cap.
- **Injection and XSS:**
  - No SQL injection: raw SQL is static or bound, and sort keys are whitelisted.
  - No `{!! !!}` with user data.
  - Widget JS uses `json_encode` with HEX flags.
  - Popup colours are restricted to `#[0-9a-f]{6}`.
- **Secrets:**
  - Gateway, SMTP and AI keys are encrypted and masked.
  - `admin_password` is never flashed or logged.
- **Tenant isolation:**
  - Global `tenant_id` scope on tenant models.
  - Public flows set and clear `TenantContext` in `finally`.
- **Public quotation link:** 64-hex token in the URL fragment, `hash_equals`, revocation and expiry, throttled.
- **Uploads:** documents are MIME-checked, private, digest-verified and virus-scanned. Photos are re-encoded to WebP. SVG is not accepted.
- **Billing tampering:** amount, currency and tenant are `prohibited` in requests.
- **CSV:** exports use `SpreadsheetText::safe` (formula-injection safe).
- **Headers and session:**
  - Strict CSP, `frame-ancestors 'none'`, `nosniff`, `no-referrer`.
  - Host-only cookies; session is regenerated on login and MFA.
- **Redirects:** no open redirects.
- **npm audit:** 0 vulnerabilities.

---

## 9. Suggested prompts for Antigravity (copy one at a time)

1. `Read docs/FIX-README-2026-12-14.md and fix SEC-01 exactly as described, add the Pest test, run the verification commands, and commit.`
2. `Fix SEC-02, SEC-03 and SEC-04 from docs/FIX-README-2026-12-14.md one by one, each with its Pest test and verification.`
3. `Do SEC-05 (composer update) from docs/FIX-README-2026-12-14.md and run the full Pest suite; report any new failures.`
4. `Fix SEC-06 to SEC-13 from docs/FIX-README-2026-12-14.md, one task per commit.`
5. `Fix TEST-01 to TEST-10 from docs/FIX-README-2026-12-14.md. Do not regenerate the snapshot golden for TEST-04 without asking me.`
6. `Fix BUG-13 and BUG-14 (quotation revision flow) from docs/FIX-README-2026-12-14.md with tests.`
7. `Fix BUG-01 to BUG-24 from docs/FIX-README-2026-12-14.md in priority order.`
8. `Build FEAT-01 and FEAT-02 from docs/FIX-README-2026-12-14.md.` (Ask before FEAT-12.)
9. `Apply UX-01 to UX-08 from docs/FIX-README-2026-12-14.md.`

**Done criteria for the whole list:**
- `composer audit` is clean.
- The full Pest suite passes. Only ENV-xx tests may fail, and only if their tools are not running.
- PHPStan reports 0 errors.
- Lint, build and budgets are green.
- The live server warm-up returns 200.
