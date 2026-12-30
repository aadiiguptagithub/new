# Release gates

Day 3 billing at `3a39a6b` passed 152 PHP/MySQL tests and two focused billing browser cases after the approved rotation fix. The earlier full Chromium suite passed 13 cases. The hosted Razorpay sandbox, public registration and first-time checkout, remaining finance and CRM parts and the final Day 3 gate are pending. [Day 3 acceptance evidence](../../artifacts/test-reports/day-03/mandates/verification.json)

## Day 1 foundation checkpoint

Day 1 local foundation acceptance passes for F01–F05, source
42d2ab49b3a3640f6b7362b69f9e3ffeb5b8cee2. This does not approve a production
release. Day 2 is not started.

Executed: 40 Pest tests / 361 assertions, 5 Chromium tests, actual MySQL rollback,
locks/queues/constraints and tenant isolation, authentication/authorization,
local queued email delivery, axe/responsive/keyboard/print, lint, static analysis,
API contract, dependency audits, secret scan, zero duplication and asset budgets.
See artifacts/test-reports/day-01/v61-verification.json and docs/day-01.md.

Coverage targets for implemented domain and tenant authorization are met. Browser
screenshots use synthetic data; private failure context and runtime credentials
are excluded from Git. No provider token or mock API/auth/database is shipped.

Not run: remote GitHub Actions; business modules and provider certification for
Days 2–7; independent ASVS review, staging authenticated ZAP/active scanning,
load/capacity testing, backup restore drill, staging deployment and owner approval.
These remain later-day release gates and are not represented as passing suites.

Future day gates follow the [Docker-free verification workflow](../security-verification.md)
after all implementation parts. Collect the independent review, full Playwright,
local passive ZAP MCP and applicable Sentry evidence alongside the other checks.
Record unavailable checks and obtain owner approval before applying findings.
The historical Day 1 checkpoint and its recorded assessment scope are preserved.
