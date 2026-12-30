# Atelier BOQ — Local Setup & Installation Guide

This guide explains how to run Atelier BOQ locally from a fresh clone or ZIP extract.

## 1. Prerequisites

- **PHP `>= 8.4`** with extensions: `bcmath`, `sodium`, `pdo_mysql`, `mbstring`, `openssl`, `curl`, `fileinfo`, `gd` (or `imagick`), `zip`
- **Composer** (v2+)
- **MySQL `8.4`** (database-backed sessions, cache, locks, and queues — **do not** use SQLite or Redis as substitutes)
- **Node.js `24.x`** (`>= 24.18.0 < 25`) & **npm**
- **Optional:** `ffmpeg` (for compressing uploaded Site Visit videos to WebM)

## 2. Quick Setup

```bash
cd laravel

# 1. Install PHP dependencies
composer install

# 2. Create local environment file
cp .env.example .env        # Windows PowerShell: Copy-Item .env.example .env

# 3. Generate application key
php artisan key:generate

# 4. Install frontend dependencies & build assets
npm install
npm run build
```

## 3. Configure Environment (`laravel/.env`)

Update your MySQL and host settings in `laravel/.env`:

```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://app.atelier.test:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306            # or 3307 if using a separate MySQL instance
DB_DATABASE=atelier_boq
DB_USERNAME=root
DB_PASSWORD=your_password

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database

# For local HTTP testing only (keep true on HTTPS production)
SESSION_SECURE_COOKIE=false
```

### Multi-Host Local Routing (Optional)
Add these entries to your hosts file (`C:\Windows\System32\drivers\etc\hosts` on Windows or `/etc/hosts` on macOS/Linux):

```text
127.0.0.1  admin.atelier.test
127.0.0.1  app.atelier.test
127.0.0.1  forms.atelier.test
127.0.0.1  www.atelier.test
```

*(Alternatively, set `SINGLE_HOST=127.0.0.1` and `APP_URL=http://127.0.0.1:8000` in `.env` to serve website on `/`, workspace on `/app`, platform admin on `/saas-admin`, and public forms on `/forms`.)*

## 4. Database Migrations & First Admin

Create an empty MySQL database (`atelier_boq`) first, then run all **132 migrations**:

```bash
cd laravel
php artisan migrate
```

> **Note:** `DatabaseSeeder.php` intentionally contains **no default passwords**. To create the first SaaS Platform Owner interactively and seed the 4 published plans (`Free`, `Starter`, `Interior Pro`, `Studio Enterprise`):
> ```bash
> php artisan platform:owner
> php artisan atelier:seed-plans
> ```
> Then run a queue worker so verification, mail, integration, document, and backup jobs are processed:
> ```bash
> php artisan queue:work database --queue=notifications,mail,whatsapp,documents,integrations,backups,foundation,default,campaigns --tries=3
> ```
> *(Or run the scheduler `* * * * * php artisan schedule:run`, which also drains all queues automatically.)*

## 5. Run Locally

### Option A — Standard Laravel Server
```bash
cd laravel
php artisan serve --port=8000
```

### Option B — Vite Hot Reload (for CSS/JS edits)
Open a second terminal:
```bash
cd laravel
npm run dev
```

*(For fast local rendering after Blade edits, keep views warm with `php artisan view:cache` — run `php artisan view:clear` only when debugging.)*

### WhatsApp

The WhatsApp menu needs two things:

1. `WHATSAPP_ENABLED=true` in `laravel/.env` (already set in `.env.example`). After a change run `php artisan config:clear`.
2. A plan that includes it: **Interior Pro** or **Studio Enterprise** for the official API, **Starter** and higher for a phone linked by QR code.
   Set the plan of a company in SaaS Admin.

**Link by QR code** also needs the small Node.js program in `whatsapp-bridge/`. Without it the page says *"QR linking is not ready"*.
With the app already running, open a second terminal:

```bash
cd whatsapp-bridge
npm ci --omit=dev
npm run setup      # writes the shared secret and the addresses into both .env files
npm start          # keep this window open
```

On Windows a double click on `start-whatsapp.cmd` does the same. If you ran `php artisan config:cache` or `optimize`, run it again after
`npm run setup`. The bridge cannot run on shared hosting; on a VPS run it as a service ([whatsapp-bridge/README.md](whatsapp-bridge/README.md)).
Linking by QR code is not an official WhatsApp way and WhatsApp can restrict such a number: use the official API for an important one.

## 6. Panel URLs

| Panel | Multi-Host URL | Single-Host Path |
|---|---|---|
| SaaS Admin (Platform) | `http://admin.atelier.test:8000` | `/saas-admin` |
| Studio Workspace (User) | `http://app.atelier.test:8000` | `/app` |
| Public Forms & Questionnaires | `http://forms.atelier.test:8000` | `/forms` |
| Marketing Website | `http://www.atelier.test:8000` | `/` |

## 7. Quality Checks & Tests

```bash
cd laravel
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress
php artisan test
npm run lint
```

## 8. Optional AI Assistant (Aura)

Enable/disable globally via `ATELIER_AI_ENABLED=true|false` in `.env`.
Configure your API key securely inside the UI under **Settings → AI Connect** (never commit API keys to Git).

- For **audio file upload transcription** on Site Visits, use **Google AI Studio (`gemini-3.5-flash-lite`)** or **OpenAI**.

## 9. Production Deployment Checklist

- Set `APP_ENV=production` and `APP_DEBUG=false`
- Set `SESSION_SECURE_COOKIE=true` (HTTPS required)
- Install **without** dev packages: `composer install --no-dev --optimize-autoloader` (never deploy Clockwork/dev tools)
- Build frontend assets: `npm ci && npm run build`
- Run migrations: `php artisan migrate --force`
- Warm caches for speed: `php artisan optimize` (`config:cache`, `route:cache`, `view:cache`, `event:cache`)
- Configure cron scheduler (`* * * * * php artisan schedule:run`) and queue worker

## Why This Repo ZIP Is ~15 MB (Instead of 2+ GB)

Heavy, generated, and secret files are excluded by `.gitignore` and rebuilt during install:

- `.tools/` (~1.18 GB) — portable local PHP/MySQL binaries
- `laravel/storage/` (~247 MB) — runtime logs, Clockwork traces, cached views/sessions, uploaded files
- `production/` (~214 MB) — generated deployment bundles
- `laravel/vendor/` (~161 MB) — restored by `composer install`
- `laravel/node_modules/` (~114 MB) — restored by `npm install`
- `whatsapp-bridge/node_modules/`, `data/` and `.env` — restored by `npm ci` and `npm run setup`; `data/` holds the linked phones
- `.git/`, `laravel/.env`, `*.zip`, `*.wav` — local history, secrets, and temp test artifacts
