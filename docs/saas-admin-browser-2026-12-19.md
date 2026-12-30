# SaaS admin browser evidence · 19 December 2026

Chromium, authenticated owner session. Widths in CSS pixels. Buttons are distinct visible main-area labels per desktop page, including actions left untouched. Forms include shared shell forms. Contrast counts are automated flags.

| Page | HTTP desktop / mobile | Extra width 1440 / 390 | Forms | Contrast | Visible button labels | Interaction |
|---|---|---|---:|---:|---|---|
| / | 200 / 200 | 0 / 0 | 3 | 3 | — | Shell dimensions measured |
| /renewals | 200 / 200 | 0 / 0 | 6 | 0 | Sync queue, Add today’s work, New task, Filters | New task title filled, Filters opened |
| /companies | 200 / 200 | 0 / 0 | 5 | 5 | Add company, Search | Add company name filled, search submitted, mobile navigation clicked |
| /subscriptions | 200 / 200 | 0 / 0 | 7 | 3 | Start company trial, Search, Manage / renew, Suspend access | Trial 91 rejected by browser range, manage drawer opened, search submitted |
| /plans | 200 / 200 | 0 / 0 | 7 | 0 | New plan, Search, Delete, Edit | New plan name filled, Edit opened, search submitted |
| /invoices | 200 / 200 | 0 / 0 | 4 | 0 | Filter | Search and three statuses submitted, PDF returned HTML |
| /payments | 200 / 200 | 0 / 0 | 4 | 0 | Filter | Razorpay filter submitted |
| /reports | 200 / 200 | 0 / 51 | 4 | 0 | Apply filters | Four date ranges submitted, timezone edited |
| /payments/manual | 200 / 200 | 0 / 0 | 6 | 0 | Find company, Record for review, Approve, Reject | Company lookup submitted |
| /tickets | 200 / 200 | 0 / 0 | 5 | 0 | New ticket, Search | Subject filled, search submitted |
| /announcements | 200 / 200 | 0 / 0 | 8 | 0 | New announcement, Publish, Edit, Delete, Withdraw | Title filled, edit drawer opened |
| /staff | 200 / 200 | 0 / 0 | 7 | 4 | Invite staff, Edit | Invite name filled, Edit opened |
| /audit | 200 / 200 | 0 / 0 | 4 | 0 | Filter events | Event filter submitted |
| /email-outbox | 200 / 200 | 0 / 0 | 4 | 0 | Filter outbox | Outbox filter submitted |
| /settings/theme | 200 / 200 | 0 / 0 | 4 | 0 | Save theme, Reset preview | Changed preview and clicked Reset |
| /settings/general | 200 / 200 | 0 / 0 | 4 | 0 | Save general settings | Support email edited |
| /settings/smtp | 200 / 200 | 0 / 0 | 5 | 0 | Save SMTP settings, Check setup | SMTP user edited, service unconfigured |
| /settings/email-templates | 200 / 200 | 0 / 0 | 3 | 0 | — | Add template name filled |
| /settings/captcha | 200 / 200 | 0 / 0 | 4 | 0 | Save security settings | Provider selection changed locally |
| /settings/gateway | 200 / 200 | 0 / 0 | 5 | 0 | Save gateway settings, Copy URL, Check saved configuration | Manual instructions edited |
| /settings/backup | 200 / 200 | 0 / 0 | 5 | 0 | Save backup policy, Create backup | Frequency changed locally, schedule paused |
| /settings/branding | 200 / 200 | 0 / 0 | 4 | 0 | Save branding | Brand name edited |
| /settings/website | 200 / 200 | 0 / 0 | 4 | 0 | Save website & publish | Top badge edited |
| /settings/ai-connect | 200 / 200 | 0 / 0 | 5 | 0 | Open Aura, Test connection, Save AI connection, Try Aura | Model edited, Aura opened |
| /security | 200 / 200 | 0 / 0 | 5 | 0 | Enable authenticator, Revoke all sessions | Synthetic input only |
| /notifications | 200 / 200 | 0 / 0 | 4 | 2 | Mark all as read | Read-only review, contrast flags |
| /refunds | 200 / 200 | 0 / 0 | 3 | 0 | — | Read-only review |
| /companies/{record} | 200 / 200 | 0 / 335 | 7 | 1 | Edit company, Suspend company, Delete, Delete company | Edit name filled, tab destinations requested |

## Additional authenticated GET requests

Record identifiers and query values omitted. Duplicate patterns represent distinct URLs. CSV bodies were discarded.

| # | Relative destination and parameter names | HTTP | MIME type |
|---:|---|---:|---|
| 1 | /tickets?state | 200 | text/html |
| 2 | /companies?add | 200 | text/html |
| 3 | /companies/{record}?edit | 200 | text/html |
| 4 | /companies/{record} | 200 | text/html |
| 5 | /companies/{record}?edit | 200 | text/html |
| 6 | /companies/{record} | 200 | text/html |
| 7 | /companies/{record}?edit | 200 | text/html |
| 8 | /companies/{record} | 200 | text/html |
| 9 | /companies/{record}?edit | 200 | text/html |
| 10 | /companies/{record} | 200 | text/html |
| 11 | /companies/{record}?edit | 200 | text/html |
| 12 | /renewals?task_view | 200 | text/html |
| 13 | /renewals?task_view | 200 | text/html |
| 14 | /renewals?task_view | 200 | text/html |
| 15 | /renewals?task_view | 200 | text/html |
| 16 | /renewals?task_view | 200 | text/html |
| 17 | /tickets/{record} | 200 | text/html |
| 18 | /renewals?state&kind | 200 | text/html |
| 19 | /renewals?state&kind | 200 | text/html |
| 20 | /renewals?state | 200 | text/html |
| 21 | /reports?from&to&timezone&status | 200 | text/html |
| 22 | /companies/export | 200 | text/csv |
| 23 | /companies/{record} | 200 | text/html |
| 24 | /companies/{record}?edit | 200 | text/html |
| 25 | /companies/{record} | 200 | text/html |
| 26 | /companies/{record}?edit | 200 | text/html |
| 27 | /plans/{record} | 200 | text/html |
| 28 | /plans/{record} | 200 | text/html |
| 29 | /plans/{record} | 200 | text/html |
| 30 | /plans/{record} | 200 | text/html |
| 31 | /plans/{record} | 200 | text/html |
| 32 | /invoices/export | 200 | text/csv |
| 33 | /invoices/{record} | 200 | text/html |
| 34 | /invoices/{record}/pdf?download | 200 | text/html |
| 35 | /invoices/export?payments_ledger | 200 | text/csv |
| 36 | /reports/export?from&to&timezone&status | 200 | text/csv |
| 37 | /reports?from&to&timezone | 200 | text/html |
| 38 | /reports?from&to&timezone | 200 | text/html |
| 39 | /reports?from&to&timezone | 200 | text/html |
| 40 | /reports?from&to&timezone | 200 | text/html |
| 41 | /tickets?state | 200 | text/html |
| 42 | /tickets/{record} | 200 | text/html |
| 43 | /tickets/{record} | 200 | text/html |
| 44 | /tickets/{record} | 200 | text/html |
| 45 | /settings/email-templates?preview | 200 | text/html |
| 46 | /settings/email-templates?add | 200 | text/html |
| 47 | /settings/email-templates?preview | 200 | text/html |
| 48 | /settings/email-templates?edit | 200 | text/html |
| 49 | /settings/email-templates?preview | 200 | text/html |
| 50 | /settings/email-templates?edit | 200 | text/html |
| 51 | /settings/email-templates?preview | 200 | text/html |
| 52 | /settings/email-templates?edit | 200 | text/html |
| 53 | /settings/email-templates?preview | 200 | text/html |
| 54 | /settings/email-templates?edit | 200 | text/html |
| 55 | /tickets/{record} | 200 | text/html |
| 56 | /companies/{record}?tab | 200 | text/html |
| 57 | /companies/{record}?tab | 200 | text/html |
| 58 | /companies/{record}?tab | 200 | text/html |
| 59 | /companies/{record}?tab | 200 | text/html |
| 60 | /companies/{record}?tab | 200 | text/html |
| 61 | /companies/{record}?tab | 200 | text/html |
| 62 | /plans/{record} | 200 | text/html |
| 63 | /invoices?company | 200 | text/html |
| 64 | /invoices?company | 200 | text/html |
| 65 | /invoices?company | 200 | text/html |
| 66 | /invoices?company | 200 | text/html |
| 67 | /plans/{record} | 200 | text/html |
| 68 | /invoices?company | 200 | text/html |
| 69 | /audit/export | 200 | text/csv |
| 70 | /audit?page | 200 | text/html |
