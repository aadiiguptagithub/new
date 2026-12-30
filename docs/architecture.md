# Day 1 architecture

One modular Laravel 13 deployment, MySQL 8.4/InnoDB/utf8mb4 and UTC. Database
cache/locks, sessions and durable queues are shared infrastructure. There is no
Redis runtime dependency. Blade and Vite compile a shared token/component layer.

Exact admin.atelier.test and app.atelier.test routes use platform and web guards,
separate platform_users/users providers and reset brokers. Cookies are host-only,
distinctly named, HttpOnly and SameSite=Lax; production requires HTTPS/Secure.
forms.atelier.test is reserved for later public forms and exposes no login.
Host handling precedes sessions and restores changed configuration on exit.

Fortify's encryption/TOTP actions support explicit panel-aware authentication.
Mandatory MFA applies to platform accounts and tenant owners. Login, MFA,
recovery and reset are rate limited. Password reset revokes provider-specific
sessions. Session timestamps enforce idle and absolute limits server-side.

Tenants and memberships establish selected context from authenticated membership,
never a caller-supplied tenant_id. Tenant models fail closed without context;
policies verify role and ownership. Composite foreign keys prevent mismatched
tenant references. Database jobs restore and clear context in finally blocks.

No business modules, dashboards with invented metrics, support implementations,
billing, project accounting or public intake are part of Day 1. Future module
boundaries follow README section 3. Day 1 includes only foundation endpoints.


## 18. Authoritative Customer Admin V61 reference

Customer visual/workflow reference: `reference-ui/atelier-boq-manager-orange-v61.html`.
It supersedes all earlier Customer Admin references. Super Admin remains
`reference-ui/atelier-boq-super-admin-orange-v4.html`. The seven-day order and
stable module IDs remain unchanged. Prototype API connections and localStorage
are illustrations, never backend implementation or security evidence.

| V61 requirement | Existing module / day | Acceptance extension |
| --- | --- | --- |
| Shared sidebar/header, active client/project context, chips and filter offcanvas, spacing, responsive tables/dialogs | F03 / Day 1 | Reusable components; empty client/project context until authorized records exist; no demo records |
| Lead-first CRM; details tabs for conversations, requirements and activity; call outcome; Site Visits | C02/C03/C01 / Day 3 | Tenant-scoped histories, scheduled visits, policies and indexed filters; no duplicate Site Visits module |
| Attribution: Meta/Facebook/Instagram, Google Ads, WhatsApp, organic; campaign/ad set/ad group/ad/form IDs | C04/C02/C12 / Day 3; M01/M02 / Day 5 | Consent-aware immutable attribution, normalized distinct IDs, dependent filters; absent data stays unknown |
| Prebuilt/custom questionnaires; inline builder inside Call Outcome; secure share URLs | C03/C12/C04 / Day 3 | Versioned templates and lead-specific drafts; random hashed expiring/revocable server tokens, bounded schema, abuse controls; no schema/PII in URL fragments |
| Lead Forms use normal published widget URLs | C12/C04 / Day 3 | Hosted URL and iframe/embed; no WordPress shortcode dependency |
| Connect Meta Page, discover Instant Forms, synchronize selected Form IDs, webhook import/deduplication | M02 / Day 5 | Encrypted server tokens; verified signatures; trusted Page/Form ownership; new forms disabled by default; durable inbox and unique external lead identity |
| BOQ and quotation; conversion only after explicit final approval | C05–C08 / Day 4; C09 / Day 5 | Server-enforced sent/final gate, immutable versions, transactional conversion |
| Client/project documents | C10 / Day 5 | Private quarantine/storage, MIME/size controls, tenant-scoped authorized downloads |

Dynamic dependent filters use draft state: child options reset when a parent
changes; Cancel/Escape discards the draft; Apply commits once. Backend query
allowlists, tenant scoping and pagination remain authoritative. Filter buttons
align right; tables own horizontal overflow. V61 spacing uses 20px desktop gaps,
16px mobile gaps and 24px bottom padding, with print-specific overrides.

Removed budget estimates, customer invoices, project payments/installments,
terms/exclusions and Kanban remain excluded. Platform SaaS billing is retained.
Meta, questionnaires, site visits, CRM and BOQ are not activated during Day 1.

### Verified foundation implementation for V61

HTTP controllers delegate enrollment and password-reset transactions to identity
actions. Domain code has no dependency on HTTP request classes. Exact-host route
groups use separate platform/workspace providers, guards, brokers and host-only
encrypted cookies. Queue notifications are encrypted at rest and delivered after
commit. Local SMTP is Mailpit on loopback; external mail is a later deployment gate.

TenantModel qualifies its global scope and rejects cross-context saves/deletes.
The actor-only AvailableMemberships query is an explicit identity directory for
workspace selection, not a bypass for tenant business data. MembershipPolicy
protects the opaque membership endpoint; all role permissions are registered Gates.
An additive migration backfills opaque membership IDs and constrains session
tenant/membership pairs with a composite FK and MySQL CHECK. Existing data and
local credentials are preserved.

TenantJobContext validates active account, membership and company, sets context
and clears it in finally on success, denial or exception. RefreshMembershipCache
uses tenant/environment namespaced keys and stores only a short-lived role display
summary; authorization always rechecks durable membership. Role/status model
changes revoke sessions and invalidate the display cache after commit. Future
membership mutations must use the model/action, not raw bulk query updates.

V61 Blade components consume server-provided data; no simulated API, browser
database, provider token or fake dashboard record is shipped. Client/project
indicators remain empty until their Day 5 authorization paths exist. Future links
are disabled. The filter component owns draft state and safe radio chips;
controllers allowlist query values. Native dialog supplies focus trapping/Escape.
Separate token/base/component/print CSS and scoped Vanilla JavaScript replace the
prototype override stack. Dynamic classes and authentication states are retained.

The historical tools/verify-day-one.ps1 is Day 1-specific, not a routine part or
documentation runner. Follow root ARCHITECTURE.md/RULES.md/TASKS.md for prospective
part-wise execution and day-close assessment cadence. The Day 1 runner uses only the
disposable MySQL test schema and isolated browser server on port 18080. It never
restarts the existing application server on port 8000. Raw browser failure context
is private; published screenshots show synthetic workspace data only.
