# User Admin AJAX filter audit

20 December 2026 | Local Atelier BOQ workspace

Chrome opened 34 User Admin destinations from the sidebar and direct workspace routes. Three populated detail screens were checked separately. Filter checks used read-only requests. Browser instrumentation recorded request type, whether the document survived, and whether the main skeleton appeared. This is representative coverage of the available controls and fixtures.

## Update these screens

| Priority | Screen | Verified action | Observed behavior |
|---|---|---|---|
| High | Dashboard and CRM Overview | Performance period and work filters | AJAX, full content skeleton |
| High | Site Visits | Search/filter drawer | AJAX, full content skeleton |
| High | Clients and Projects | Search/filter drawer | AJAX, full content skeleton |
| High | Cost Reports | Scope filter | AJAX, full content skeleton |
| High | Quotations | Search | AJAX, full content skeleton |
| High | Rate Catalogue and Categories | Search/filter toolbar | AJAX, full content skeleton |
| High | BOQ Templates | Search | AJAX, full content skeleton |
| High | BOQ Builder and BOQ detail | Rows per page and item filters on an existing BOQ | AJAX, full content skeleton |
| Medium | Lead Forms and Call Questionnaires | Search/filter drawer | AJAX, full content skeleton |
| Medium | Support Tickets | Search | AJAX, full content skeleton |
| Medium | Team & Roles | Rows per page | AJAX, full content skeleton |
| Medium | Integrations | Refresh | AJAX, full content skeleton |

Recommended behavior is to keep the existing list or report visible during the request, update it after the response, and preserve the URL, active filters and scroll position. Treat BOQ detail anchor navigation and directory pagination as part of the change.

## Already updating in place

Reports & Analytics, Follow-ups & Tasks, Activity Log, Worked Leads and Today's Work passed representative filter checks using AJAX with no skeleton. Leads and Archive search used the dedicated results-only AJAX endpoint. Auto Distribution's Distribution Log tab switched within the page with no request. Integration connector search and delivery status filtering use local display logic for rendered rows. Retain that behavior unless a server-side filter is needed across pages of data.

No full browser reload was observed in the verified server-backed filter actions. The skeleton transition caused the page content to disappear despite retaining the document. Settings, builders and account views without a record filter were checked for visible controls. Blank client/project and quotation directories limited their nested checks. File downloads and actual save or delete actions were outside this filter scan.


## Implementation verification

The workspace panel now keeps its current body visible during same-view filter, pagination and refresh requests. CRM dashboard and Today's Work route aliases are handled as the same view. Integration Refresh explicitly requests fresh data. A failed request keeps the previous results and the filter drawer available. Successful responses preserve the existing BOQ estimate anchor behavior.

- Local Chrome passed 24 representative interactions across the 17 audited changes and seven existing AJAX flows. Each request was delayed by 500 ms to check that the old results stayed visible, the skeleton stayed hidden and the browser document survived.
- Three more Chrome checks passed for request failure with the drawer open, Back and Forward after filtering, and normal workspace sidebar navigation.
- Targeted ESLint and Vite build passed with Node 24.18.0 and Vite 8.4.0.
- Context7 returned upstream MDN guidance for History and Fetch cancellation. Independent implementation review confirmed the scope and BOQ anchor behavior before edits.
- Client, Project and Quotation detail rows remained unavailable in the local audit account. The verification used the local workspace and production was outside this run.