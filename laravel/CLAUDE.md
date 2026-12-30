# Laravel App — Lean Agent Guide

Follow the root [AGENTS.md](../AGENTS.md) rules. Keep MySQL-backed cache/locks/sessions/queues, strict tenant isolation, and never auto-load old docs or Gravitas unless explicitly requested.

- Run scoped checks with `../.tools/php/php.exe`:
  - Pest: `vendor/bin/pest <path-to-test> --no-coverage`
  - Pint: `vendor/bin/pint --test <changed-files>`
  - PHPStan: `-d memory_limit=1G vendor/bin/phpstan analyse --no-progress <changed-files>`
- **Gravitas (manual only):** After a backend or feature task, ask *"Gravitas testing karni hai?"* — only run it if the user says yes.
