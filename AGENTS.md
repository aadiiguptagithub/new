# Atelier BOQ — Lean Agent Guide

Read only the files needed for the user's current request. Do **not** auto-read `README.md`, `README-checklist.html`, `MEMORY.md`, `TASKS.md`, `PRD.md`, or `reference-ui/*.html` unless explicitly asked.

## Key Paths
- Laravel 13 app: `laravel/` (routes: `routes/web.php`, `routes/platform.php`, `routes/workspace.php`)
- Production deploy bundle: `production/` (`private-app/`, `public_html/`, `atelier-boq-database.sql`)
- Local runtime: PHP in `.tools/php/php.exe`, MySQL 8.4 on `127.0.0.1:3307` (`.tools/mysql-8.4.13.1-winx64/`)

## Hard Rules
- Keep MySQL-backed cache, locks, sessions, and queues (no Redis, no SQLite substitutes for MySQL tests).
- Separate panel hosts/guards/cookies (`platform` vs `workspace` vs `forms` vs `website`). Never bypass tenant isolation or policies.
- Never commit or print secrets, passwords, API keys, or `.env` values.
- Do not restore removed features (standalone budget estimates, project invoices, project payments/installments, quotation terms, scope exclusions, Kanban board, Site Visit map picker).
- Keep `reference-ui/*.html` unmodified unless explicitly authorized.
- Verify edits with scoped Pest/Pint/PHPStan/Vite checks before claiming done, and sync changed runtime files to `production/private-app/` (and `public_html/` for builds) when asked.
- **Production speed:** Keep `APP_DEBUG=false`, never include Clockwork/dev packages in `production/`, and run `php artisan optimize` (`view:cache`, `config:cache`, `route:cache`, `event:cache`) on deploy (leave `view:cache` warm locally after Blade checks).
- **Gravitas (manual only):** Do **not** auto-load or run Gravitas during normal coding/fixes. After completing a backend or feature task, simply ask: *"Gravitas testing karni hai?"* — only load/run it if the user says yes.
