# Atelier BOQ — CRM Technical Report for Android App & Call Log Sync

> **Mode:** Read-only architecture audit. No files were modified, deleted, refactored, or installed. No migrations were run and no database writes were performed. All secrets, passwords, API keys, tokens, DB credentials, and real customer data are replaced with `[HIDDEN]`. Unverified items are marked `NOT FOUND`.

---

## Executive Summary (One-Page Brief)

**What this CRM is:** Atelier BOQ is a multi-tenant SaaS CRM, Site Visit, Bill of Quantities (BOQ), Quotation, and WhatsApp Business platform built specifically for interior design studios. It runs on **Laravel 13 (`^13.17`) / PHP `^8.4`** with **MySQL 8.4** (database-backed sessions, cache, locks, and queues; no Redis). It serves four separate host/prefix areas:

1. **Public Website** (`www.atelier.test` / `/`) — marketing pages, plans, contact form, checkout.
2. **Public Forms & Webhooks** (`forms.atelier.test` / `/forms/*`) — client questionnaires, public quotations, embeddable lead widgets, Meta/Google/WhatsApp webhooks.
3. **Platform Admin** (`admin.atelier.test` / `/saas-admin/*`) — SaaS owner/staff control panel for studios, plans, invoices, manual payments, backups, and global settings.
4. **Workspace CRM** (`app.atelier.test` / `/app/*`) — the tenant-isolated interior studio CRM that the Android app will target.

**Key facts for the Android APK + Call Log Sync AI:**

- **No token-based mobile auth exists today.** All `/api/v1/*` routes use **host-only encrypted database session cookies** (`atelier_workspace_session`) + **CSRF tokens** (`X-CSRF-TOKEN` / `X-XSRF-TOKEN`). There is no Sanctum, Passport, JWT, or personal access token system (`docs/openapi.yaml:6-7`, `laravel/composer.json:8-15`).
- **Session lifetimes & no Remember Me:** Workspace idle timeout is **180 min** (3 h), absolute max **24 h** (`laravel/app/Domain/Identity/Panel.php:31-34`, `laravel/app/Http/Middleware/PanelAuthenticate.php:40`). Login does **not** pass `$remember = true` (`laravel/app/Http/Controllers/Auth/SessionController.php:87`).
- **Strong WebView compatibility caveats:**
  - `Content-Security-Policy` forbids inline scripts/styles (`default-src 'self'; script-src 'self'`).
  - `Permissions-Policy` on Workspace sets **`camera=()`** (blocks camera inside WebView!), `microphone=(self)`, `geolocation=(self)` (`laravel/app/Http/Middleware/HostBoundary.php:92-95`).
  - `X-Frame-Options: DENY` and `frame-ancestors 'none'` are sent (safe for top-level WebView, blocks iframe embedding).
  - No PWA `manifest.webmanifest` or service worker exists (`laravel/public/build/manifest.json` is Vite's asset manifest only).
- **Phone normalization already exists!** `leads.phone` (raw, `varchar(20)`), `leads.phone_normalized` (`varchar(20)`, indexed with `tenant_id`), and `leads.alternate_phones` (`json`) already exist, and `App\Support\PhoneDigits::key()` strips non-digits, `00`, leading `0`, `91`, and `091` for Indian 10-digit matching (`laravel/app/Support/PhoneDigits.php:40-53`, `laravel/database/migrations/2026_12_14_173000_add_deduplication_and_alternates_to_leads_table.php:12-20`).
- **Call tracking today is manual only:** Sales/Manager/Owner log calls as `lead_activity` rows with `kind = 'lead.call'` (`POST /leads/{lead}/call-outcome`), and BOQ/Site Visit teams log calls with `kind = 'lead.boq_call'` or `'lead.visit_call'` (`POST /team-calls/{lead}`). There is **no dedicated `call_logs` table** and **no automated sync endpoint** yet.
- **Recommended architecture for Android + Call Log Sync:** Keep the WebView for the Workspace UI (with minor CSP/Permissions-Policy & file/dialer intent adjustments), **add Laravel Sanctum (or opaque device tokens)** for background native Kotlin sync (so call log sync survives 3h/24h WebView session expiry), and **add a dedicated `call_logs` table + idempotent batch endpoint (`POST /api/v1/mobile/call-logs/sync`)** that matches normalized phone numbers against `leads.phone_normalized` and `leads.alternate_phones`.
- **Skipped items:** `laravel/vendor/`, `laravel/node_modules/`, `laravel/storage/`, `.tools/`, `.git/`, `laravel/public/site/` binary assets, `reference-ui/*.html`, and raw `.env` secret values (all listed in Section 3).

---

## 1. Overview

**Purpose:** Atelier BOQ is a multi-tenant SaaS CRM & BOQ costing platform for interior design studios. It manages lead capture (manual, embeddable widgets, Meta/Google Ads), sales calling & follow-ups, field site visits with GPS/photos/measurements/voice notes, BOQ rate catalogues & templates, versioned quotations (PDF/email/share link), client/project conversion, WhatsApp Business messaging, and SaaS subscription billing.

**User Roles (Verified in `laravel/app/Domain/Identity/Permission.php:88-117`):**

| Panel | Role | Default Permissions |
| --- | --- | --- |
| **Platform** (`platform` guard) | `owner` | `finance.manage`, `support.manage`, `company.manage`, `team.manage` |
| **Platform** | `finance` | `finance.manage` |
| **Platform** | `support` | `support.manage` |
| **Platform** | `operations` | `company.manage` |
| **Workspace** (`web` guard) | `owner` | All 14 workspace permissions (Admin) |
| **Workspace** | `manager` | `boq.edit`, `boq.view`, `boq.lead`, `quotation.finalize`, `leads.edit`, `leads.view_all`, `leads.export`, `leads.delete`, `workspace.read` |
| **Workspace** | `sales` | `leads.edit`, `workspace.read` (assigned leads only) |
| **Workspace** | `estimator` | `boq.edit`, `boq.view`, `workspace.read` |
| **Workspace** | `boq_lead` | `boq.edit`, `boq.view`, `boq.lead`, `workspace.read` |
| **Workspace** | `site_visitor` | `site_visits.edit`, `workspace.read` |
| **Workspace** | `site_visitor_lead` | `site_visits.edit`, `site_visits.assign`, `site_visits.review`, `workspace.read` |
| **Workspace** | `viewer` | `boq.view`, `workspace.read` |
| **Workspace** | Custom roles | Stored in `workspace_roles`, mapped via `memberships.custom_role_permissions` JSON (`Permission.php:119-156`) |

**Main Modules:**
- **CRM & Leads:** Lead directory, duplicate detection, alternate phones/emails, quick status, auto-distribution rules, archive/restore/bulk actions, CSV export, call outcome logging, follow-up queue & snoozing.
- **Site Visits:** Unassigned booking from leads, assignment to site visitors, workflow (`confirm`, `start`, `reach`, `checkin`, `submit`, `review`, `schedule`), GPS trail tracking, photo/PDF folders, measurements, voice commands, questionnaires.
- **BOQ & Quotations:** Rate catalogue, categories/subcategories/units, reusable BOQ templates, line-item measurement/costing engine (`ext-bcmath`), versioned snapshots, approval workflow, Dompdf PDF export, public quotation share links.
- **Clients & Projects:** Lead-to-client/project conversion from accepted quotations, private document vault.
- **WhatsApp Business:** Official Meta Cloud API + optional QR-linked `whatsapp-bridge/` Node.js service (Baileys), team inbox, templates, campaigns.
- **Lead Integrations:** Meta Ads lead intake & Conversion API, Google Ads lead webhook & OAuth conversions, website/WordPress capture scripts, popup widget studio.
- **AI Assistant (Aura):** Multi-provider AI connect (OpenAI, DeepSeek, Google Gemini, Custom OpenAI-compatible) for Q&A, autofill, and voice transcription.
- **SaaS Billing & Platform Ops:** Plans/versions (note `mobile_app` boolean flag already exists in `plan_versions`! `laravel/routes/console.php:128,156,184,212`), Razorpay checkout/mandates/webhooks, manual bank transfers, GST invoices, refunds, support tickets, announcements, backups, over-limit notices.

**Main Workflows:**
1. Lead arrives (widget / Meta / Google / manual) → auto-distributed to Sales → Sales dials via `tel:` and logs outcome → Follow-up scheduled OR Site Visit booked OR BOQ confirmed OR Lead closed.
2. Site Visit assigned → visitor confirms, starts travel (GPS), reaches site, uploads photos/measurements/notes, submits → Site Visitor Lead reviews/approves.
3. BOQ Lead assigns BOQ Maker → Maker builds BOQ from catalogue/templates → Quotation generated → Lead approves → sent via PDF/email/WhatsApp → Client accepts → converted to Client + Project.

---

## 2. Tech Stack

- **PHP:** `^8.4` with required extensions `ext-bcmath`, `ext-sodium` (`laravel/composer.json:9-11`).
- **Framework:** Laravel `^13.17` (`laravel/composer.json:13`). Not core PHP.
- **Database:** MySQL 8.4 (`laravel/.env.example:30-35`, local port `3307`). Used for application data, sessions (`SESSION_DRIVER=database`), cache/locks (`CACHE_STORE=database`), and queues (`QUEUE_CONNECTION=database`). No Redis.
- **Frontend:** Server-rendered Blade templates + vanilla ES modules (no React/Vue/jQuery/Bootstrap). Custom CSS (`laravel/resources/css/`, 56 files + `website/` + `widget/`). Bundled with **Vite `^8.0.0`** and `laravel-vite-plugin` `^3.1` (`laravel/package.json:27-30`).
- **Node engine:** `>=24.18.0 <25` (`laravel/package.json:7`).
- **Production Composer packages (`laravel/composer.json:8-15`):**
  - `dompdf/dompdf` `^3.1` (PDF generation)
  - `laravel/framework` `^13.17`
  - `laravel/tinker` `^3.0`
- **Dev Composer packages (`laravel/composer.json:16-31`):** `fakerphp/faker`, `itsgoingd/clockwork`, `larastan/larastan`, `laravel/boost`, `laravel/pail`, `laravel/pao`, `laravel/pint`, `mockery/mockery`, `nunomaduro/collision`, `pestphp/pest` (+ browser/laravel plugins), `phpunit/phpunit`, `sentry/sentry-laravel`.
- **npm packages (`laravel/package.json:18-38`):**
  - Prod: `chart.js` `4.6.2`, `leaflet` `^1.9.4`
  - Dev: `@axe-core/playwright`, `@eslint/js`, `@fontsource-variable/outfit`, `@playwright/test`, `@redocly/cli`, `eslint`, `globals`, `jscpd`, `laravel-vite-plugin`, `stylelint`, `stylelint-config-standard`, `vite`
- **Companion service (`whatsapp-bridge/package.json`):** Node `>=22.13` ESM service using `baileys` `7.3.1`, `pino` `9.14.0`, `qrcode` `1.5.4` for QR-linked WhatsApp numbers.
- **Third-party services:**
  - **Payment:** Razorpay (checkout, mandates, webhooks) (`laravel/config/billing.php`, `laravel/.env.example:71-74`).
  - **WhatsApp:** Meta WhatsApp Business Cloud API (`v27.0`) + optional self-hosted QR bridge (`laravel/config/whatsapp.php:1-25`).
  - **Email:** SMTP (configurable in `.env` and Platform Settings DB; Mailpit used locally) (`laravel/config/mail.php`, `laravel/.env.example:54-61,89`).
  - **Ads / Lead Intake:** Meta Graph API (`v25.0`), Google Ads OAuth/webhooks (`laravel/config/services.php:42-45`).
  - **Maps / Location:** Leaflet + Google Maps / OSM / CartoDB / ArcGIS tiles, `GOOGLE_MAPS_API_KEY` optional (`laravel/config/services.php:38-40`, `HostBoundary.php:82-83`).
  - **AI Providers:** DeepSeek, Google Gemini, OpenAI, Custom OpenAI-compatible (`laravel/config/ai.php:22-76`).
  - **CAPTCHA:** Google reCAPTCHA v2/v3 or Cloudflare Turnstile (`HostBoundary.php:77-81`, `laravel/.env.example:79-81`).
  - **Antivirus (optional):** Local ClamAV binary (`COMPANY_SCAN_EXECUTABLE`, `laravel/.env.example:84-88`).
  - **SMS:** `NOT FOUND`
  - **Telephony / Cloud Calling / IVR:** `NOT FOUND` (only `tel:` links and manual logging; marketing icon PNGs for Exotel/Knowlarity/3CX/etc. exist in `laravel/public/site/images/icons/` but no backend integration).

---

## 3. Folder Structure

```text
atelier-boq-github/
├── .htaccess                  # Denies all direct Apache access to repo root
├── .github/workflows/ci.yml   # CI workflow
├── docs/                      # OpenAPI spec (openapi.yaml), architecture, audit notes
├── whatsapp-bridge/           # Standalone Node.js Baileys service for QR-linked WhatsApp
├── tools/                     # Dev/verification/seeding PowerShell & PHP scripts
├── reference-ui/              # Static HTML reference UI (read-only)
└── laravel/                   # Main Laravel 13 application
    ├── bootstrap/app.php      # Middleware, routing, exception handling, dontFlash list
    ├── config/                # 23 config files (auth, session, tenancy, whatsapp, ai, etc.)
    ├── routes/
    │   ├── web.php            # Host/prefix routing: website, forms, platform, workspace
    │   ├── auth.php           # Shared login, OTP, invitation, password reset, security
    │   ├── platform.php       # SaaS Admin routes (~226 lines)
    │   ├── workspace.php      # Tenant CRM/BOQ/Visit/WhatsApp routes (~689 lines)
    │   └── console.php        # Scheduler (18 tasks) & Artisan commands
    ├── database/
    │   ├── migrations/        # 132 MySQL migration files
    │   ├── factories/         # 4 factories
    │   └── seeders/           # 1 seeder
    ├── app/
    │   ├── Console/Commands/  # 20 Artisan commands (backups, billing, meta sync, WA, AI)
    │   ├── Domain/            # Business logic by bounded context:
    │   │   ├── Ai/            # 18 files (assistant, knowledge index, privacy, budget)
    │   │   ├── Billing/       # 22 files (orders, invoices, refunds, Razorpay, manual pay)
    │   │   ├── Boq/           # 28 files + Jobs(2) + Models(6)
    │   │   ├── Crm/           # 46 files + Jobs(1) + Models(3) (leads, visits, TeamCalls)
    │   │   ├── Dashboard/     # 10 files
    │   │   ├── Entitlements/  # 11 files + Actions(6) + Jobs(1) + Models(3)
    │   │   ├── Identity/      # 2 files + Actions(9) + Models(2) + Notifications(3)
    │   │   ├── Integrations/  # 13 files + Jobs(3) (Meta, Google Ads, capture scripts)
    │   │   ├── Platform/      # 1 file + Actions(13) + Jobs(4) + Models(1)
    │   │   ├── Retention/     # 7 files (free-plan over-limit rules)
    │   │   ├── Support/       # 3 files + Jobs(1)
    │   │   ├── Tenancy/       # 4 files + Actions(6) + Jobs(2) + Models(3) + Notifications(1)
    │   │   └── WhatsApp/      # 21 files + Jobs(4)
    │   ├── Http/
    │   │   ├── Controllers/   # Auth(8), Platform(17), Website(9), Workspace(42), WA(6), Ui(2)
    │   │   ├── Middleware/    # HostBoundary, PanelAuthenticate, ResolveTenant, AuthorizeCrmWrite, VersionedApi, ReadPhoneDigits, etc.
    │   │   ├── Requests/      # Form requests
    │   │   └── Resources/     # API JSON resources (Platform:2, Workspace:2)
    │   ├── Infrastructure/    # PanelDatabaseSessionHandler & Billing adapters
    │   ├── Policies/          # 7 authorization policies
    │   ├── Providers/         # AppServiceProvider (Gates, rate limiters, Blade, Queue hooks)
    │   └── Support/           # 43 helpers (PhoneDigits, FriendlyUrl, Icons, DisplayTime, etc.)
    ├── resources/
    │   ├── css/               # 56 CSS files + website(7) + widget(13)
    │   ├── js/                # 4 entry files + modules(51) + widget(3)
    │   └── views/             # Blade templates for auth, website, platform, workspace, whatsapp
    ├── public/                # Web root, .htaccess, build/ (Vite output), site/ (static media)
    └── scripts/               # JS lint/budget/browser test helpers
```

**Skipped folders / files (and why):**
- `laravel/vendor/`, `laravel/node_modules/`, `whatsapp-bridge/node_modules/` — third-party dependencies.
- `laravel/storage/` — runtime logs, compiled views, uploaded private files.
- `.tools/` — local bundled PHP/MySQL binaries and runtime data.
- `.git/` — VCS internals.
- `laravel/public/site/` — static marketing images/video binaries.
- `reference-ui/*.html` — static reference mockups (not executed by Laravel).
- `laravel/.env` and `laravel/.env.testing` — live/test environment files (skipped to avoid exposing secrets; `.env.example` was read instead).
- `production/` — referenced in `AGENTS.md` but **NOT FOUND** in this repository checkout.

---

## 4. Routing and Pages

Routing is host-separated by default (`PLATFORM_HOST`, `WORKSPACE_HOST`, `FORMS_HOST`, `WEBSITE_HOST`), or prefix-separated when `SINGLE_HOST` is set (`laravel/routes/web.php:20-23,50,124,130`).

### 4.1 Public Website (`routes/web.php:25-48`)
- `GET /`, `/features`, `/integrations`, `/pricing`, `/plans`, `/software`, `/software/{software}`, `/software-image/{file}`, `/brand-asset/{kind}` — Public marketing pages.
- `GET /sign-in`, `/sign-up`, `/get-started`, `/register` — Redirect/handover to Workspace panel.
- `GET|POST /contact` — Public contact lead form (`throttle:website-contact`).
- `GET /checkout/{order}/pay`, `/start`, `/checkout/{order}`, `POST /checkout/{order}/verify` — SaaS checkout (`signed` on pay/start).

### 4.2 Public Forms & Webhooks (`routes/web.php:50-122`, no session/CSRF)
- `GET|POST /q/{share}`, `/brief/{studio}/{share}` — Public client requirement questionnaires.
- `GET|POST /quotation/{share}`, `/proposal/{studio}/{share}`, `/quotation/{share}/pdf` (`signed`), `/quotation-note/{quote}` (`signed`) — Public quotation viewer, PDF download, and client remarks.
- `GET /invoice/{number}`, `/invoice/{number}/pdf` — Public signed SaaS invoice view/PDF.
- `GET|POST|OPTIONS /widget/{form}`, `/enquiry/{studio}/{form}`, `/capture/{siteKey}/forms.js`, `/lead-capture/{siteKey}` — Embeddable lead capture widgets & scripts.
- `GET|POST /webhooks/whatsapp/{channel}`, `POST /webhooks/whatsapp-link/{channel}` — WhatsApp Cloud API & QR-bridge webhooks.
- `GET|POST /webhooks/lead-intake/meta/{connection}`, `POST /webhooks/lead-intake/google-ads/{connection}`, `POST /webhooks/lead-intake/{provider}/{connection}` — Lead intake webhooks.
- `GET /location/search`, `/location/reverse` — Geocoding proxy (`throttle:20,1`).

### 4.3 Shared Auth Routes (`routes/auth.php:1-45`, included on both Platform & Workspace)
- Public: `GET|POST /login`, `/login/otp`, `/login/otp/resend`, `/join/{invitation}`, `/invitations/{invitation}`, `/forgot-password`, `/reset-password`.
- Auth (`panel.auth`): `POST /logout`, `GET|POST /verify-email`, `GET /email/verify/{publicId}/{hash}` (`signed`).
- Platform only (`$withAccountSecurity = true`): `/account/security`, `/security`, `/confirm-access`, `DELETE /security/sessions`.

### 4.4 Platform Admin (`routes/platform.php:1-226`, `panel.auth` + `panel.verified`)
- Stateless webhook: `POST /api/v1/billing/webhooks/razorpay` (no session/CSRF).
- Devices: `/login/devices`, `DELETE /security/device`.
- Dashboard & Renewals: `/`, `/dashboard`, `/renewals` (+ `/api/v1/platform/dashboard`, `/api/v1/platform/renewals`).
- Companies: `/companies` (+ `/api/v1/platform/companies`, export CSV, documents, reveal-access, workspace PIN rotate/email, plan override, AI toggle).
- Plans & Subscriptions: `/plans`, `/subscriptions` (+ `/api/v1/platform/plans`, `/api/v1/platform/subscriptions`).
- Finance: `/reports`, `/invoices`, `/payments`, `/refunds`, `/payments/manual` (+ CSV exports, PDF, refunds, proof download).
- Support, Ops & Settings: `/tickets`, `/staff`, `/announcements`, `/audit`, `/email-outbox`, `/website-leads`, `/software`, `/settings/{section}`, `/settings/backup/*`, `/settings/ai-connect`, `/api/v1/platform/ai/ask`, `/notifications/*`.

### 4.5 Workspace CRM (`routes/workspace.php:1-689`)
Auth stack on main group (line 84): `panel.auth`, `panel.verified`, `tenant`, `throttle:versioned-api`, `AuthorizeCrmWrite`.
- **Auth extras (lines 62-82):** `/register`, `/register/verify-otp`, `/login/workspace-token`, `/workspace-token` (4-digit workspace PIN gate), `/tenants/switch`, `/team/invitations/{membership}/accept`.
- **Dashboard & Work:** `/`, `/dashboard`, `/crm-overview`, `/work`, `/todays-work`, `/follow-ups`, `/follow-ups/{lead}/{task}/snooze`, `/worked-leads`, `/activity-log`, `/notifications/*` (`workspace.read` / `leads.edit`).
- **Leads (also mirrored under `/api/v1/leads`):** `/leads`, `/archive`, `/lead-distribution`, `/leads/{lead}` + sub-tabs (`conversations`, `whatsapp`, `requirements`, `site-visit`, `commercial`, `client`, `project`, `schedule-visit`), `/leads/{lead}/call-outcome`, `/leads/{lead}/follow-ups`, `/leads/{lead}/quick-status`, `/leads/{lead}/assign`, `/leads/{lead}/profile`, `/leads/{lead}/tasks`, `/leads/{lead}/boq-request`, `/leads/{lead}/boq-transfer`, `/leads/export.csv` (`leads.edit`; `view_all`, `export`, `delete` gated individually).
- **Team Calls (line 176-177):** `GET|POST /team-calls/{lead}` (BOQ team & Site Visit team only; 403 otherwise).
- **Site Visits:** `/site-visits`, `/active`, `/completed`, `/reviews`, `/live`, `/settings`, `/site-visits/{lead}/{task}` + `workflow/{operation}`, `location` (GPS store), `track`, `notes/{operation}`, `measurements`, `ai-command`, `attachments`, `folders` (`site_visits.edit` / `assign` / `review` / `leads.edit`).
- **BOQ & Quotations:** `/boq-builder`, `/boqs`, `/boqs/leads/{lead}/{section?}`, `/boq-templates`, `/rate-catalogue`, `/catalogue/categories`, `/quotations`, `/quotations/{quote}/convert-to-project` (`boq.view` / `boq.edit` / `boq.lead` / `quotation.finalize`).
- **Clients, Projects & Documents:** `/clients`, `/projects`, `/documents`, `/context/project`.
- **Lead Forms & Widgets:** `/lead-forms`, `/call-questionnaires`, `/lead-forms/popup-designer`.
- **WhatsApp:** `/whatsapp/*` and `/api/v1/whatsapp/*` (`connections`, `conversations`, `templates`, `campaigns`, `media`). 404 when `WHATSAPP_ENABLED=false`.
- **Integrations:** `/integrations`, `/setup-lab`, `/integrations/{provider}/*`, Google OAuth callback.
- **Settings, Team, Billing, AI, Support:** `/settings/workspace`, `/settings/appearance`, `/settings/company-profile`, `/settings/lead-statuses`, `/settings/team-and-roles`, `/settings/ai-connect`, `/api/v1/ai/{ask,autofill,transcribe,apply}`, `/billing`, `/account/billing`, `/support/tickets`, `/help`, `/announcements`, `/api/v1/search`, `/api/v1/context`, `/api/v1/entitlements`.

---

## 5. Database

Engine: **MySQL 8.4**, 132 migration files in `laravel/database/migrations/`. All tenant-owned tables use `tenant_id` with composite foreign keys `(tenant_id, fk_id)` to guarantee database-level tenant isolation (e.g., `leads_owned_status_fk`, `activity_owned_lead_fk`, `tasks_owned_lead_fk`).

### 5.1 Key Table Groups (from migrations)
- **Framework/System:** `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `infrastructure_probes`, `idempotency_keys`.
- **Identity & Tenancy:** `platform_users`, `platform_password_reset_tokens`, `platform_login_slots`, `security_events`, `tenants`, `memberships`, `workspace_roles`, `workspace_device_grants`, `account_invitations`, `workspace_settings`.
- **CRM & Leads:** `lead_statuses`, `leads`, `lead_activity`, `lead_tasks`, `lead_task_attachments`, `visit_folders`, `visit_file_cleanup`, `site_visit_statuses`, `site_visit_locations`, `lead_forms`, `lead_form_versions`, `lead_questionnaire_shares`, `lead_form_responses`, `lead_distribution_rules`, `lead_distribution_conditions`, `lead_distribution_targets`, `lead_distribution_logs`, `lead_boq_requests`, `lead_boq_assignments`.
- **Clients, Projects & Docs:** `clients`, `projects`, `lead_conversions`, `client_documents`, `client_document_events`, `company_documents`.
- **BOQ & Quotations:** `boq_categories`, `boq_subcategories`, `boq_units`, `boq_catalogue_items`, `boq_catalogue_item_versions`, `boq_templates`, `boq_template_groups`, `boq_template_lines`, `boq_template_requests`, `boq_line_calculations`, `boq_workspace_versions`, `boq_quotation_sequences`, `boq_quotations`, `boq_quotation_events`, `boq_quotation_deliveries`, `boq_quotation_remarks`.
- **WhatsApp:** `whatsapp_channels`, `whatsapp_channel_members`, `whatsapp_contacts`, `whatsapp_conversations`, `whatsapp_templates`, `whatsapp_campaigns`, `whatsapp_messages`, `whatsapp_campaign_recipients`, `whatsapp_webhook_receipts`.
- **Integrations:** `integration_connections`, `integration_form_mappings`, `integration_webhook_receipts`, `integration_conversion_deliveries`.
- **AI:** `ai_connections`, `ai_knowledge_sync`, `ai_knowledge`, `ai_knowledge_words`.
- **SaaS Billing & Platform:** `plans`, `plan_versions`, `plan_events`, `tenant_subscriptions`, `entitlement_usage`, `quota_claims`, `subscription_events`, `subscription_period_grants`, `billing_orders`, `billing_captures`, `billing_webhook_inbox`, `billing_order_requests`, `billing_mandates`, `billing_mandate_charges`, `billing_merchant_key_aliases`, `manual_subscription_payments`, `saas_invoices`, `saas_refunds`, `saas_revenue_archive`, `over_limit_notices`, `platform_audit_events`, `platform_announcements`, `platform_settings`, `platform_mail_checks`, `platform_work_tasks`, `renewal_work`, `support_tickets`, `support_messages`, `support_reads`, `support_ticket_events`, `support_notification_outbox`, `saas_email_outbox`, `website_leads`, `software_products`.

### 5.2 Core CRM Schemas (Verified)

**`users` / `platform_users`** (`0001_01_01_000000_create_users_table.php`, `2026_11_27_054642_create_identity_foundation.php:15-55`):
- `id`, `public_id` (ulid unique), `name`, `email` (254), `normalized_email` (254 unique), `email_verified_at`, `password`, `status` (20, default `active`), `security_version` (uint, default 1), `remember_token`, timestamps. `platform_users` also has `role` (20).

**`tenants` & `memberships`** (`2026_11_27_060000_create_tenant_foundation.php:11-31`):
- `tenants`: `id`, `public_id` (ulid unique), `name`, `slug` (unique), `status`, timestamps, plus theme/pin/branding columns added in later migrations.
- `memberships`: `id`, `tenant_id` (FK), `user_id` (FK), `role` (20), `status` (20), unique `(tenant_id, user_id)`, plus custom role & invitation expiry columns.

**`leads`** (`2026_11_30_000003_create_crm_leads.php:24-52`, `2026_12_14_173000_add_deduplication_and_alternates_to_leads_table.php:12-20`, plus later migrations):
- `id`, `public_id` (ulid unique), `tenant_id` (FK), `status_id` (composite FK to `lead_statuses`), `name` (120), `email` (254, nullable), `alternate_emails` (json), `phone` (20, nullable), `phone_normalized` (20, nullable, indexed with `tenant_id`), `alternate_phones` (json), `source` (24), `submission_count` (uint), `campaign_id`, `ad_set_id`, `ad_group_id`, `ad_id`, `form_id`, `callback_at` (datetime), `requirements` (text), `revision` (uint, optimistic locking), `request_key` (char 64, idempotency), `request_fingerprint` (char 64), `assignee_id`, `archived_at`, `last_submitted_at`, `intake` (json), timestamps.
- *Note:* `interested` boolean column was dropped in `2026_12_14_174500_drop_lead_priority_interested_column.php`.

**`lead_activity`** (`2026_11_30_000003_create_crm_leads.php:54-65`, `2026_11_30_000004_create_lead_tasks.php:12-16`):
- `id`, `tenant_id`, `lead_id` (composite FK to `leads`), `user_id` (nullable FK to `users`), `kind` (24 — e.g. `lead.call`, `lead.boq_call`, `lead.visit_call`, `lead.conversation`, `lead.profile`), `body` (text nullable), `details` (json nullable), `request_key` (char 64 unique per tenant), `request_fingerprint` (char 64), `created_at`.

**`lead_tasks`** (`2026_11_30_000004_create_lead_tasks.php:17-39`, `2026_12_20_120000_add_follow_up_queue_fields.php:11-14`):
- `id`, `public_id` (ulid unique), `tenant_id`, `lead_id`, `assignee_id` (nullable after `2026_12_26_000001`), `kind` (`follow_up` | `site_visit`), `state` (`open` | `complete` | `cancelled`), `starts_at` (UTC datetime), `location` (255, required for `site_visit`, null for `follow_up`), `notes`, `finished_at`, `priority` (12, default `normal`), `snoozed_until` (nullable datetime), `request_key`, `request_fingerprint`, timestamps, plus site visit workflow/GPS columns added in later migrations.

**Dedicated `calls` / `call_logs` table:** `NOT FOUND`. All calls are stored in `lead_activity`.

### 5.3 Phone Number Format & Deduplication
- **Input middleware (`laravel/app/Http/Middleware/ReadPhoneDigits.php:9-15`):** Runs globally on every request. Any field matching `phone`, `whatsapp`, `mobile`, or `whatsapp_number` converts Indian-script digits (`0-9` equivalents in Devanagari, Bengali, Gujarati, Tamil, Arabic-Indic, etc.) to ASCII and converts leading `00` international prefix to `+`.
- **Validation (`LeadActivityController.php:148-150,165`):** Strips spaces, `(`, `)`, `.`, `-` and requires `/\A\+?[0-9]{7,15}\z/`.
- **Storage:** `leads.phone` keeps the cleaned value (max 20 chars). `leads.phone_normalized` stores the matching key (`varchar(20)`). `leads.alternate_phones` (JSON) holds extra numbers merged during deduplication.
- **Matching key (`laravel/app/Support/PhoneDigits.php:40-53`):**
  1. Converts script digits to ASCII, strips all `\D+`.
  2. Strips leading `00` (if length ≥ 12).
  3. If 11 digits starting with `0` → strips `0` (10 digits).
  4. If 12 digits starting with `91` → strips `91` (10 digits).
  5. If 13 digits starting with `091` → strips `091` (10 digits).
  6. Otherwise keeps raw digits (international numbers).
- **Duplicates:** Non-unique index `(tenant_id, phone_normalized)` allows duplicates if manually created or different leads exist, though deduplication logic uses `phone_normalized` + `alternate_phones`.

---

## 6. Authentication

- **Guards (`laravel/config/auth.php:8-11`):**
  - `web` → session driver → `App\Models\User` (Workspace).
  - `platform` → session driver → `App\Domain\Identity\Models\PlatformUser` (Platform Admin).
- **Login Flow (`laravel/app/Http/Controllers/Auth/SessionController.php:35-103`):**
  1. Optional CAPTCHA check (`VerifyLoginCaptcha`).
  2. `AuthenticateAccount` verifies credentials and active status.
  3. Optional 6-digit Email OTP challenge (`EmailOtp::loginEnabled($panel)`).
  4. Optional 4-digit **Workspace Device PIN** challenge for non-owner Workspace members on new devices (`WorkspaceDeviceToken::requiresTokenChallenge`, `ResolveTenant.php:28-42,72-75`).
  5. Invalidates old session, logs in via `Auth::guard($panel->guard())->login($account)` (line 87), remembers known device cookie, regenerates session ID, stores `panel`, `security_version`, `authenticated_at`, `last_seen_at`, `password_confirmed_at`.
  6. Redirects to `/verify-email` if unverified; Platform enforces concurrent device slot limit (`PlatformSessions`).
- **Session & Cookie Settings (`HostBoundary.php:55-59`, `config/session.php`, `.env.example:38-43`):**
  - Driver: `database` (custom `PanelDatabaseSessionHandler` in `AppServiceProvider.php:356`).
  - Cookie names: `atelier_workspace_session`, `atelier_platform_session`, `atelier_website_session` (`Panel.php:25-28`).
  - `domain`: `null` (host-only).
  - `encrypt`: `true` (forced in `HostBoundary.php:57`).
  - `http_only`: `true` (default in `config/session.php:185`).
  - `same_site`: `'lax'` (`config/session.php:202`).
  - `secure`: `true` when HTTPS or `APP_ENV=production` or `SESSION_SECURE_COOKIE=true` (`HostBoundary.php:58`).
- **Session Timeouts (`Panel.php:31-34`, `PanelAuthenticate.php:37-41`):**
  - **Workspace:** 180 min (3 h) idle, 86,400 s (24 h) absolute.
  - **Platform:** 60 min (1 h) idle, 28,800 s (8 h) absolute.
  - Also invalidated immediately if `account.security_version` changes or `account.status !== 'active'`.
- **Remember Me:** **NOT USED.** `SessionController.php:87` calls `login($account)` without the `$remember` boolean parameter.
- **Password Hashing:** Laravel default Bcrypt (`BCRYPT_ROUNDS=12` in `.env.example:23`). Password policy enforces `min(12)->max(72)->uncompromised()` outside unit tests (`AppServiceProvider.php:87-89`).
- **Role / Permission Checks:** `Gate::define` registered for all 16 `Permission` enum cases (`AppServiceProvider.php:221-264`). Write middleware `AuthorizeCrmWrite` wraps CRM mutations in a DB transaction with `lockForUpdate()` on tenant, user, and membership rows, and blocks writes when subscription is lapsed (`AuthorizeCrmWrite.php:38-66`).
- **CSRF Protection:** Standard Laravel CSRF (`PreventRequestForgery`). JS modules pass `X-CSRF-TOKEN` header (`ai-assistant.js`, `boq-builder.js`, `support-updates.js`, `wa-api.js`). Only public forms/webhooks (`routes/web.php:51`) and Razorpay webhook (`routes/platform.php:38`) opt out.
- **Rate Limiting (`AppServiceProvider.php:134-220,362-387`):** `login` (5/min per account+IP, 40/min IP), `crm-write` (40/min), `boq-write` (90/min), `boq-preview` (240/min), `versioned-api` (120/min), `whatsapp-send` (80/min), `ai-ask` (20/min), `otp` (10/min), etc.

---

## 7. APIs and AJAX

All `/api/v1/*` routes pass through `VersionedApi` middleware (`laravel/app/Http/Middleware/VersionedApi.php:20-93`):
- Forces `Accept: application/json`, sets `X-API-Version: 1`, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`.
- Max body size: **1 MiB** (`1048576` bytes).
- Standardized error JSON: `{ "message": "...", "code": "UNAUTHENTICATED|FORBIDDEN|NOT_FOUND|VALIDATION_FAILED|..." }` (+ `errors` on 422).
- **Auth:** Session cookie + CSRF token for all authenticated endpoints. No bearer/API tokens exist.
- Formal spec: `docs/openapi.yaml` (OpenAPI 3.1.0, 12,601 lines).

**Key Workspace JSON Endpoints (`routes/workspace.php`):**

| Method & Path | Purpose | Auth / Permission |
| --- | --- | --- |
| `GET /api/v1/context` | Active user, tenant, membership context | Session + `tenant` |
| `GET /api/v1/entitlements` | Plan limits & feature flags (incl. `mobile_app`) | Session + `tenant` |
| `GET /api/v1/search` | Global workspace search | Session + `tenant` |
| `GET /api/v1/leads` | Paginated leads list (`LeadResource`) | `leads.edit` |
| `POST /api/v1/leads` | Create lead (requires `request_key` UUID) | `leads.edit` + `crm-write` |
| `GET /api/v1/leads/{lead}` | Single lead detail | `leads.edit` |
| `PATCH /api/v1/leads/{lead}` | Update lead (requires `revision`) | `leads.edit` |
| `POST /api/v1/leads/{lead}/call-outcome` | Log call outcome (+ optional follow-up/visit/BOQ) | `leads.edit` |
| `POST /api/v1/leads/{lead}/conversations` | Add conversation remark | `leads.edit` |
| `POST /api/v1/leads/{lead}/tasks` | Schedule follow-up or site visit | `leads.edit` |
| `PATCH /api/v1/leads/{lead}/tasks/{task}` | Complete/cancel task | `leads.edit` |
| `GET/POST /api/v1/boqs/*`, `/boq-templates/*`, `/catalogue/*`, `/taxonomy/*` | BOQ workspace & rate library | `boq.view` / `boq.edit` |
| `GET/POST /api/v1/quotations/*`, `/conversions/*` | Quotations & lead conversion | `boq.view` / `quotation.finalize` |
| `GET/POST /api/v1/whatsapp/*` | WhatsApp connections, inbox, templates, campaigns | `WHATSAPP_ENABLED` + chat access |
| `POST /api/v1/ai/{ask,autofill,transcribe,apply}` | AI assistant endpoints | `ATELIER_AI_ENABLED` + `ai-ask` |
| `GET /notifications/feed` | Bell polling feed (AJAX) | Session + `support-poll` |
| `GET /leads` (`X-Lead-Table-Ping: 1` / `X-Lead-Table-Ajax: 1`) | Lead table change polling & partial reload | `leads.edit` |

**Sample Request & Response (Dummy Data — `POST /api/v1/leads/{lead}/call-outcome`):**
Verified against `LeadActivityController.php:325-350,565-567` and `LeadResource.php:15-21`:
```http
POST /api/v1/leads/01JXYZDUMMYLEAD00000000000/call-outcome HTTP/1.1
Host: app.atelier.test
Cookie: atelier_workspace_session=[HIDDEN]
X-CSRF-TOKEN: [HIDDEN]
Content-Type: application/json
Accept: application/json

{
  "connection": "Connected",
  "disposition": "Interested",
  "notes": "Client wants 3BHK modular kitchen quote.",
  "request_key": "550e8400-e29b-41d4-a716-446655440000",
  "follow_up_preset": "tomorrow"
}
```
Response (`200 OK`, `X-API-Version: 1`):
```json
{
  "saved": true
}
```
*(When `prepare_questionnaire` is true and a share link is created, it returns `{"saved": true, "url": "https://forms.atelier.test/q/..."}` per line 559.)*

---

## 8. Existing Call Features

1. **Click-to-call (`tel:` links):** Present across Lead Detail (`show.blade.php:257,316,390`), Call Drawer (`call-drawer-form.blade.php:105`), Team Call form (`team-calls/form.blade.php:25`), Work Queue (`live/work.blade.php:98`), BOQ Quotation (`leads/quotation.blade.php:22`), Team Call Link component (`components/team-call-link.blade.php:3`), and Platform Website Leads (`platform/website-leads/index.blade.php:71`).
2. **WhatsApp quick links (`https://wa.me/...`):** Present in `lead-quick-actions.blade.php:16`, `show.blade.php:177`, `boq/builder.blade.php:370`, `requirements-tab.blade.php:44`, `site-visits/client-details.blade.php:37`.
3. **Sales Call Outcome Logger (`LeadActivityController.php:55-83,251-580`):**
   - Stores rows in `lead_activity` with `kind = 'lead.call'` and JSON `details` (`outcome`, `attempt_status`, `connection`, `disposition`, `disposition_kind`, `follow_up_preset`, `internal_feedback`).
   - Outcomes: **Connected** (`Interested`, `Meeting Agreed`, `Send More Info`, `Call Back Later`, `Not Interested`, `Budget Mismatch`, `Cancelled`, `Rejected`); **Not connected** (`Not Picked`, `RNR`, `Busy`, `Cut the call`, `Not Reachable`, `Switched Off`, `Invalid`, `Multiple RNR`).
   - Side effects: advances lead to `contacted`, completes open follow-ups, optionally schedules a new follow-up, schedules a site visit, triggers BOQ request, or closes the lead on negative dispositions.
4. **BOQ & Site Visit Team Calls (`TeamCallController.php`, `TeamCalls.php:15-73`):**
   - Stored in `lead_activity` with `kind = 'lead.boq_call'` or `'lead.visit_call'`.
   - Never moves lead status or plans follow-ups.
5. **Follow-up Reminders:** Stored in `lead_tasks` (`kind = 'follow_up'`, `starts_at`, `priority`, `snoozed_until`). Viewable at `/follow-ups`, `/work`, `/todays-work`.
6. **Where Call Log Sync Data Fits Best:**
   - **Do NOT overload `lead_activity` with raw device call logs.** Raw SIM call logs include personal/unknown calls, high-volume retries, exact `duration_sec`, `sim_slot`, `direction` (`incoming`/`outgoing`/`missed`/`rejected`), and `device_call_id` deduplication.
   - **Best fit:** Create a new tenant-scoped `call_logs` table (keyed uniquely by `(tenant_id, user_id, device_call_key)` for idempotency) with nullable `lead_id`, `phone_raw`, `phone_normalized` (matching `PhoneDigits::key()`), `direction`, `duration_sec`, `started_at` (UTC), `sim_slot`, `source` (`android_sync`), `raw_name`, and `matched_at`. Optionally link/surface matched calls on the Lead timeline (`show.blade.php`) and `call-drawer-form.blade.php` alongside `lead.call` manual outcomes.

---

## 9. Mobile Readiness

- **Viewport Tag:** Present in workspace layout: `<meta name="viewport" content="width=device-width, initial-scale=1">` (`laravel/resources/views/layouts/workspace-panel.blade.php:41`).
- **Mobile Navigation:** Already includes a hamburger toggle (`data-dialog-open="mobile-navigation"`), slide-over drawer, and `<x-bottom-nav>` component (`workspace-panel.blade.php:63,91-92`).
- **Soft Navigation:** Uses SPA-like fragment swaps via `X-Panel-Fragment: 1` (`workspace-panel.blade.php:37-39`, `HostBoundary.php:71`).
- **PWA Manifest / Service Worker:** `NOT FOUND` (only Vite's `laravel/public/build/manifest.json` exists).
- **Camera / Mic / Geolocation:**
  - `Permissions-Policy` in `HostBoundary.php:92-95` sets **`camera=(), microphone=(self), geolocation=(self)`** for Workspace! Camera capture via `getUserMedia` is blocked at the HTTP header level; `<input type="file" capture>` requires WebView `onShowFileChooser` support.
  - Geolocation is used in `laravel/resources/js/modules/gps.js:4-25` (`navigator.geolocation.getCurrentPosition`).
  - Voice note recording exists in Site Visits (`SiteVisitClientNotesController.php:219`) and AI transcribe (`AiConnectController.php:611`).
- **File Uploads:** Site visit attachments (`photo-shrink.js` compresses photos client-side before upload), client documents, support ticket attachments, WhatsApp media, appearance logo/favicon, rate catalogue CSV import. Android WebView **must** implement `WebChromeClient.onShowFileChooser`.
- **Downloads / Exports / Print:** CSV exports (`/leads/export.csv`, `/boqs/{scope}/export.csv`, platform exports), PDF downloads (quotations, SaaS invoices), and `window.print()` (`public-quotation.js:117,169,185`, `workspace-ui.js:154`). WebView **must** handle `DownloadListener` (with session cookie) and Android `PrintManager`.
- **New Tabs / Popups:** `target="_blank"` is used for `https://wa.me/...` links, external website links (`lead-cell.blade.php:65`), `boq-item-drawer.js:174`, and `support-updates.js:27`. WebView must intercept `tel:`, `mailto:`, `https://wa.me/`, and external hosts to launch native Android Intents.

---

## 10. Background Work

- **Queue Driver:** `database` (`jobs`, `job_batches`, `failed_jobs` tables; `retry_after=150s`, `after_commit=true` in `laravel/config/queue.php:16,46-53`).
- **Dual Worker Strategy:**
  - Scheduled worker runs every minute (`queue:work database --stop-when-empty --max-time=30 --max-jobs=20 --tries=3`) when `QUEUE_SCHEDULED_WORKER=true` (`routes/console.php:55-69`).
  - `web_pump` (`QUEUE_WEB_PUMP=true`) and `LookForMetaLeads` middleware also advance lead integration work after web requests on shared hosting without cron (`bootstrap/app.php:37`, `config/queue.php:19`).
- **Scheduled Tasks (`laravel/routes/console.php:24-71`):**
  - Every minute: `meta:recover-leads` (+ parallel `meta:sync-leads` runners), `subscriptions:refresh`, `platform:send-saas-emails`, `billing:process-webhooks`, `whatsapp:work`, `queue:work`.
  - Every 5 min: `quotations:recover`, `workspace:recover`.
  - Every 10 min: `visits:cleanup`.
  - Every 15 min: `renewals:refresh`, `whatsapp:tell-owners`, `ai:learn`.
  - Hourly: `foundation:prune`, `visits:trail-prune` (30-day GPS trail retention), `quotations:prune`, `plans:over-limit`.
  - Daily: `queue:prune-batches`, `queue:prune-failed`, `platform:backup-scheduled` (`02:00 UTC`), `billing:expire-orders` (`03:20 UTC`).
- **Notifications & Emails:** Database-backed outboxes (`saas_email_outbox`, `support_notification_outbox`) + in-app bell feed (`/notifications/feed`). **No push notification system (FCM/APNs)** exists (`NOT FOUND`).

---

## 11. Hosting

- **Server Type:** Apache-compatible shared hosting or VPS (`laravel/.htaccess` denies root checkout; `laravel/public/.htaccess` enables `mod_rewrite`, forwards `Authorization` and `X-XSRF-Token` headers, sets 1-year immutable cache on static assets).
- **HTTPS:** `URL::forceScheme('https')` enforced when `APP_ENV=production` and `APP_URL` starts with `https://` (`AppServiceProvider.php:125-127`). HSTS header (`max-age=31536000`) sent on secure requests (`HostBoundary.php:42-44,96-98`).
- **Trusted Proxies:** Configurable via `TRUSTED_PROXIES` (`AppServiceProvider.php:117-124`), left empty by default for shared hosting.
- **Base URL / Multi-Host Handling:** Controlled by `config/tenancy.php`: either 4 subdomains (`PLATFORM_HOST`, `WORKSPACE_HOST`, `FORMS_HOST`, `WEBSITE_HOST`) or single host (`SINGLE_HOST`) with prefixes `/saas-admin`, `/app`, `/forms`, `/`.
- **Environment Config:** Standard Laravel `.env` (template at `laravel/.env.example`). Secrets are `[HIDDEN]`.
- **Deployment:** `AGENTS.md` mentions a `production/` bundle (`private-app/`, `public_html/`, SQL dump) and `php artisan optimize`; however, `production/` is not present in this checkout. CI workflow exists at `.github/workflows/ci.yml`.

---

## 12. Security Audit (Read-Only — Not Fixed)

Overall posture is **strong** (composite tenant FKs, encrypted DB sessions, host isolation, strict CSP, `lockForUpdate()` write transactions, `dontFlash` secret list, `SpreadsheetText` CSV formula protection, `e()` escaping). Findings below are ranked by risk for this report:

| Severity | Finding | Location |
| --- | --- | --- |
| **High (for Android)** | **No token-based API authentication & no device revocation for mobile sync.** Using WebView cookies for background call log sync breaks on 3h idle / 24h max expiry and forces fragile cookie scraping. | `config/auth.php:8-11`, `Panel.php:31-34`, `PanelAuthenticate.php:40` |
| **Medium** | **Camera blocked by HTTP `Permissions-Policy`.** Workspace sends `camera=()`, blocking any WebView `getUserMedia` camera capture for site visits. | `app/Http/Middleware/HostBoundary.php:95` |
| **Medium** | **`raw` SQL expressions exist in reporting/domain queries** (reviewed: mostly static literals/bound `?` params like `AiWorkspaceActions.php:476,500`, `SaasFinanceReport.php:112,118`, `RefreshRenewalWork.php:30-79`). Any future raw query changes must keep strict parameter binding. | `SaasFinanceReport.php`, `RefreshRenewalWork.php`, `AiWorkspaceActions.php` |
| **Medium** | **Unescaped Blade `{!! !!}` usage** for server-generated icons (`$icons[...]`), CSS files (`pdf.blade.php:11-12`), and formatted WA preview (`phone-preview.blade.php:18`, which escapes `$body` with `e()` first). Safe today, but fragile if new untrusted inputs are passed. | `resources/views/workspace/boq/`, `resources/views/workspace/leads/`, `resources/views/components/wa/phone-preview.blade.php:18` |
| **Low** | **No explicit `X-Frame-Options` / CSP relaxation plan** if any third-party flow ever needs embedding; currently `DENY` / `frame-ancestors 'none'` (good for security). | `HostBoundary.php:86-87` |
| **Low** | **Uploaded favicon/logo fallback extension** uses `getClientOriginalName()` only if `$file->extension()` is empty, and is allow-listed (`png,ico,jpg,jpeg,webp`) + validated with `isValidFaviconFile()`. | `AppearanceController.php:205,219-222` |
| **Low** | **No push notification / device attestation** for mobile endpoints yet (`NOT FOUND`). | N/A |

*SQL injection / missing auth / exposed files:* No unparameterized user-input SQL injection or missing auth middleware was found in the inspected controllers/routes. Root `.htaccess` blocks direct access to the repo root.

---

## 13. Android Plan (WebView App + Call Log Sync)

### 13.1 What Must Change in PHP/Laravel
1. **Add Mobile Device Token Auth (recommended: Laravel Sanctum or custom `mobile_device_tokens` table):**
   - Endpoints: `POST /api/v1/mobile/auth/login` (email, password, optional workspace PIN/OTP, device metadata → returns opaque hashed bearer token + tenant/user info + `mobile_app` plan flag), `POST /api/v1/mobile/auth/logout`, `GET /api/v1/mobile/auth/me`.
   - Enforce `plan_versions.mobile_app` entitlement flag (already seeded in `routes/console.php:128,156,184,212`!).
   - Keep `HostBoundary` / `TenantContext` strictly bound to the token's `(user_id, tenant_id)` and check `memberships.status = 'active'`, `tenants.status = 'active'`, and `users.security_version` on every request.
2. **Add `call_logs` Table & Migration:**
   - Columns: `id`, `public_id` (ulid), `tenant_id`, `user_id`, `membership_id`, `lead_id` (nullable composite FK), `device_call_key` (unique per tenant+user for idempotency), `phone_raw` (32), `phone_normalized` (20, indexed with `tenant_id`), `contact_name` (nullable), `direction` (`incoming` | `outgoing` | `missed` | `rejected` | `unknown`), `duration_sec` (uint), `started_at` (UTC datetime), `sim_slot` (nullable tinyint), `raw_meta` (json nullable), `created_at`.
3. **Add Call Log Sync Endpoints:**
   - `POST /api/v1/mobile/call-logs/sync` — accepts batch (e.g. up to 100 entries), normalizes each phone using `App\Support\PhoneDigits::key()`, matches against `leads.phone_normalized` (and `leads.alternate_phones` JSON), inserts idempotently (`insertOrIgnore` / upsert on `device_call_key`), returns synced count + matched lead references.
   - `GET /api/v1/mobile/call-logs` — paginated history for a user or lead.
   - Optional: `GET /api/v1/mobile/leads/lookup?phone=...` — quick caller-ID lookup for Android incoming/post-call overlay.
4. **Update Workspace UI (small targeted edits):**
   - Show synced device call logs in `workspace/leads/show.blade.php` and `workspace/leads/call-drawer-form.blade.php` (distinguished visually from manual `lead.call` outcomes).
   - Relax `Permissions-Policy` in `HostBoundary.php:95` from `camera=()` to `camera=(self)` if in-WebView camera capture is desired.
5. **No Changes Needed For:** `PhoneDigits::key()`, `leads.phone_normalized`, `ReadPhoneDigits`, `VersionedApi` (already JSON-first), `tel:` and `wa.me` links.

### 13.2 Affected Files
- New migration: `database/migrations/*_create_call_logs_table.php` (and `mobile_device_tokens` if not using Sanctum).
- New routes: `routes/workspace.php` (or new `routes/mobile.php` included under Workspace domain/prefix).
- New controllers/services: `app/Http/Controllers/Workspace/MobileAuthController.php`, `CallLogSyncController.php`, `app/Domain/Crm/CallLogSync.php`.
- Modified: `app/Http/Middleware/HostBoundary.php` (line 95 camera policy if needed), `app/Http/Middleware/ResolveTenant.php` (only if bearer tokens bypass cookie session), `resources/views/workspace/leads/show.blade.php`, `resources/views/workspace/leads/call-drawer-form.blade.php`.

### 13.3 Android App Requirements & Risks
- **Google Play Policy Risk (Critical):** `READ_CALL_LOG` is a restricted permission on Google Play. If distributing via Play Store, an app must qualify as a default Phone/Caller ID handler or enterprise/sideloaded APK (direct APK download from CRM is far lower friction for internal sales teams).
- **Privacy / Personal Calls:** Sales reps often use personal dual-SIM phones. Add a **SIM slot selector** and **sync only CRM-matched numbers** toggle (or client-side allow-list sync) so personal calls are not uploaded.
- **Session vs Token Mismatch:** WebView needs `CookieManager` persistence + graceful re-login handling on 3h/24h expiry. Background `WorkManager` call sync must use the bearer token, not WebView cookies.
- **WebView Handlers:** Must implement `shouldOverrideUrlLoading` (`tel:`, `mailto:`, `https://wa.me/`, external domains), `onShowFileChooser` (uploads/camera), `onGeolocationPermissionsShowPrompt` (site visits), `DownloadListener` (PDF/CSV exports), and `PrintManager` (quotations).
- **Dual-SIM & OEM Battery Killers:** Handle Xiaomi/Oppo/Vivo/Samsung background restrictions and deduplicate `CallLog.Calls._ID` + `DATE` + `NUMBER` cleanly.

---

## 14. Open Questions for the Project Owner

1. **Distribution channel:** Will this APK be sideloaded privately for studio staff, or published on the Google Play Store? (Determines whether `READ_CALL_LOG` is allowed without Play policy rejection.)
2. **Personal vs CRM-only calls:** Should the app upload *all* device calls and match on the server, or only calls matching synced CRM lead numbers / a chosen work SIM slot?
3. **Authentication choice:** May we install `laravel/sanctum` for mobile bearer tokens, or do you prefer a zero-dependency custom `mobile_device_tokens` table?
4. **Plan gating:** Should call log sync be gated by the existing `plan_versions.mobile_app` flag (enabled on `Interior Pro` and `Studio Enterprise`, off on `Free` and `Starter`)?
5. **Single-host vs multi-subdomain in production:** Which URL structure (`https://app.<domain>` vs `https://<domain>/app`) is live on the production server so the APK can pin the correct base host?
6. **Camera & voice inside WebView:** Should `Permissions-Policy` allow `camera=(self)` for site visit photos taken directly inside the app?
7. **Post-call popup:** After a call ends, should the Android app open a native prompt / notification to log the CRM call outcome (`Connected`/`Not connected` + disposition + remark + follow-up)?
8. **Auto-matching ambiguous numbers:** If two leads share the same `phone_normalized` inside one studio, should a synced call attach to the most recently updated open lead, or remain unlinked for manual selection?
