# Phase 5 | Lead forms, questionnaires, widgets and integrations

**2 of 15 original tests passed, 149 assertions.** FormBuilderWidget, PublicLeadIntake, WidgetStudio and LeadIntegrationsHubAndWebhooks returned 1 pass, 12 failures and 1 error. The selected V61 questionnaire scenario passed separately and is included above. Treat this phase as unresolved.

## User Admin browser

All four destinations returned 200. Both create drawers accepted draft titles and adding a field increased visible input counts. Preview opened for existing form and questionnaire entries. The ten popup designs were individually selected. A color change appeared in the preview without saving. Integration filters changed the displayed link set. Delivery log was clicked, but no independent check of log entries was completed. No external providers were contacted through the browser.

## Findings

- **Questionnaire preview is labelled as a website popup.** Preview on the call questionnaire displayed website visitor instructions, a generic consultation offer, lead capture fields and a booking CTA. Compare with the actual shared questionnaire before using this preview to approve customer content.
- **Popup contrast.** Two automated color flags at each width, including the preview badge. No document overflow on any of the four pages.
- **Website mapping status.** LeadIntegrationsHubAndWebhooksTest.php:371 expected ignored, observed creating_leads after the status request. The mismatch persisted with a trial fixture. Verify the redirect reason, saved mapping and subsequent intake with an eligible test user before treating ignore as reliable.
- **Entitlement and session setup.** Several tests created unsubscribed tenants and failed at publication. A separate diagnostic copy starting a trial returned 2/14, 194 assertions. It exposed three unexpected 401 responses and one 403 on a submission. Four paid Meta or Google scenarios reported a Studio Pro requirement. Other failures included channel-count and guide text expectations. These do not establish 13 separate application bugs. Repeat with a provisioned integration plan and separate authenticated sessions for each host. No test expectations or business rules were changed.

Local-only evidence ? 19 December 2026 ? [Phase tracker](user-admin-local-2026-12-19.md)
