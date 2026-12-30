# Phase 6 | Workspace settings, roles and AI

**32 of 34 original tests passed, 436 assertions.** WorkspaceSettings, ClientAppearance, WorkspaceRbacAndSidebar and AiConnect ran against local MySQL.

## User Admin browser

All six pages returned 200. A blank company name failed browser validation and a sample name and city were accepted. Workspace defaults, Add status, Create custom role, Add co-worker and Manage access were inspected. Role and co-worker draft inputs were exercised. Theme preview changed from espresso to ivory and reset to espresso. Try Aura opened and accepted draft text. No configuration was saved. No external prompt, invitation or account change was sent.

## Findings

- **AI test prerequisites.** AiConnectTest.php:90 and :130 expected 200 but got 403. The controller checks for active or trial access. Both tests had created tenants without subscriptions. A temporary diagnostic run with trial subscriptions passed all 4 AI tests and 94 assertions using mocked providers. Keep the access check and update eligible fixtures separately from denial tests. No live AI service was verified.
- **Percentage feedback.** The browser treated 101 as valid for discount and tax text inputs. WorkspaceSettings.php caps both at 100 on the server. Add immediate feedback consistent with the server. Markup has a different cap and 101 is valid there.
- **AI Connect contrast.** One muted field hint flagged at each width. The other five pages had no flags in the selected checks. No document overflow was detected.

Local-only evidence ? 19 December 2026 ? [Phase tracker](user-admin-local-2026-12-19.md)
