# Approved UI design system

4 December card-reference follow-up — **Client cards restyled from the owner-provided image** across all five themes: white surfaces, pastel borders, rounded corners and soft shadows; shared KPI cards add icon tiles, dividers, prominent real values and decorative waves. No invented trends. **30 MySQL tests / 597 assertions**, 24 live page/viewport checks, all five palette accents, axe, drawers and print pass; CSS lint/build/budgets pass. Four existing PHP clone blocks remain, with no new card clone. Existing data and module states preserved. [Evidence](artifacts/test-reports/day-04/reference-cards/verification.json).

4 December client appearance — **Five saved preset theme cards complete locally**: Navy Blue, Royal Indigo, Forest Emerald, Plum Purple and Graphite Slate at Settings → Appearance. Company owners can save a preset; it persists in MySQL across reload/login and follows the selected company. Dark sidebar, grey canvas and white-card layout retained. **18 MySQL tests / 156 assertions**, all five real browser saves/reloads, new login, responsive cards, axe and CSRF denial pass; Pint/Larastan 0/CSS lint/build/budgets pass. Four existing PHP duplication blocks remain; no new picker clones. Existing states/data preserved; Meta import deferred. [Evidence](artifacts/test-reports/day-04/theme-presets/verification.json).

4 December sidebar follow-up — **Client sidebar fully navy** (`#142D4E`), including brand and workspace footer surfaces; light text/icons and contrasting active selection. Mobile navigation matches. Final 21 live page/viewport checks, 3 catalogue drawer sizes, desktop/mobile axe and Escape pass; CSS lint/build pass. Existing geometry, databases and module states preserved. [Evidence](artifacts/test-reports/day-04/navy-sidebar/verification.json).

## Owner-approved client palette — 4 December 2026

The owner selected dark navy as the active client palette. Client-only tokens in `laravel/resources/css/client-navy.css` supersede the orange color values below for the client panel. Original reference files and all geometry remain unchanged; SaaS branding retains its existing palette.

| Role | Active client value |
| --- | --- |
| Primary / hover | `#142D4E` / `#0D2039` |
| Canvas | `#F3F5F8` |
| Cards / drawer surfaces | `#FFFFFF` |
| Soft selection | `#E9EEF5` |
| Borders | `#DFE4EC` |
| Card shadow | `0 2px 8px #142d4e0a` |

Status success/error colors remain semantic. Existing CSS consumes scoped presentation tokens with original-color fallbacks, preserving the SaaS panel. [Verification](artifacts/test-reports/day-04/client-navy/verification.json).

Derived 28 November 2026 from the complete Customer V61 and Super Admin V4 HTML
sources, including later CSS/script overrides. This specifies the intended UI;
the implemented Day 1 foundation has the explicit static differences listed below.
No full browser comparison/assessment was run in this documentation-only change.

## References and cascade authority

| Reference | SHA256 | Review scope |
| --- | --- | --- |
| [Customer V61](reference-ui/atelier-boq-manager-orange-v61.html) | `a0d67f1671dba98bf40be18a8e16d426c8ca097e16f99295dcdae132fbe11911` | 813218 bytes; all 4 scripts parsed; 2532 CSS rules inspected |
| [Super Admin V4](reference-ui/atelier-boq-super-admin-orange-v4.html) | `f28187e08d4fb2c0272be7f792f2fc81275dbc616d591a90215aa2c2e1722e25` | 116680 bytes; complete script parsed; 445 CSS rules inspected |

The earlier dark/lavender shell, smaller first-declared drawers and removed board/
estimate/payment screens remain in prototype source but are not final authority.
Later orange/warm-white overrides win. Resolve selector specificity, media,
inline/dynamic state and important declarations before extracting a component;
a root variable alone is not proof of a final rendered dimension. Never modify
these source files or copy their entire override stacks into Laravel.

## Exact reference color and token palette

| Role / reference token | Final customer V61 | Final platform V4 |
| --- | --- | --- |
| Ink `--ink` | `#101827` | `#101827` |
| Muted `--muted` / `--ui-slate` | `#536071` | `#536071` |
| Divider `--line` / `--ui-border` | `#e7e5e3` | `#e7e5e3` |
| Canvas `--bg` | `#faf8f6` | `#faf8f6` |
| White `--white` / `--ui-white` | `#fff` | `#fff` |
| Accent `--primary` / `--ui-orange` | `#e96508` | `#e96508` |
| Deep accent `--primaryDeep` | `#c84d00` | `#c84d00` |
| Soft accent `--lav` / `--ui-orange-soft` | `#fff0e4` | `#fff0e4` |
| Warm secondary surface `--ui-warm` | `#fefbf8` | Use explicit warm panel surfaces below |
| Input border `--ui-input-border` | `#e4e7ef` | Final inputs use warm neutral border variants |
| Sidebar actual surface | `#fcfaf8` | `#fcfaf8` |
| Sidebar border | `#e8e3de` | `#e8e3de` |
| Topbar actual surface | White | `#fdfbf9` |
| Topbar divider | `#e9e5e1` | `#e9e5e1` |
| Panel border | `#e7e4e1` | `#e7e4e1` |
| Root radius | `--radius:12px` | `--r:12px` |
| Shadow | Root `0 3px 12px #29201606`; panels `0 3px 13px #27201a05` | Root `0 3px 13px #27201a05` |

Both canvases use a very light warm gradient: customer
`linear-gradient(145deg,#fbf8f6 0,#faf9f8 52%,#f9f8f7 100%)`; platform
`linear-gradient(145deg,#fbf8f6,#faf9f8 52%,#f9f8f7)`.
Platform active nav is `linear-gradient(95deg,#fff2e6,#fbe5d2)`, text `#b84a00`,
left accent `#ef7015`, icon `#d65500`. Hover is `#f7eee7`/`#a74000`.

The current Laravel accessible text/primary-action token is deliberately
`--color-brand:#b94308`, hover `#a33e00`; decorative accent remains `#e96508`.
Keep this verified contrast correction. Do not revert text to a reference color
that fails contrast merely to match a hex value. Retain the orange hue and test
the actual foreground/background pair. Existing danger/success tokens are
`#a12525`/`#176745`; they are implementation choices, not invented reference tokens.

## Outfit typography

Use self-hosted variable Outfit WOFF2, with Arial/system sans fallback. Existing
`@fontsource-variable/outfit` import provides Latin/Latin-ext files. Do not copy
Google font fetch logic, store user-selected arbitrary font URLs or add a font
library. No text below 12px, including captions, chips, validation and table controls.

| Surface | Customer reference | Platform reference |
| --- | --- | --- |
| Body | 14px / 1.5 | 14px / 1.5 |
| Page title | 32px, weight/letter spacing from `.page-head`; 29px ≤1450, 26px ≤900, 25px ≤640 | 29px, line-height 1.2; 25px ≤480 |
| Main panel heading | 20px / letter-spacing −.035em | 20px / −.035em, 18px on small screens |
| Secondary heading | 15–18px according to component hierarchy | Drawer section heading 15px; main panel 20px |
| Navigation | Final platform-style 14px medium; preserve group labels | 14px medium, group labels 13px |
| Table / descriptions | Generally 13px, contextual body copy 14px | Tables 13px, panel descriptions 13px |
| Chip / caption / badge / compact action | At least 12px; filter legend 13px semibold | Badges/captions/compact controls at least 12px |
| KPI value | Respect actual dashboard component, not a generic metric card | 29px desktop, 24px ≤850, 22px ≤480 |

Labels and values use different weight/color, not unreadably small typography.
Numbers and long titles must wrap or truncate with accessible full labels.
The current app's 16px body and clamp-based heading are documented differences,
not a claim of exact reference typography parity.

## Shell, sidebar, header and active context

| Dimension / behavior | Customer V61 | Super Admin V4 |
| --- | --- | --- |
| Desktop sidebar | `.side` 254px; 235px at ≤1450 | `--side:254px`; 225px at 851–1200 |
| Mobile navigation | Offcanvas by ≤900; reference rail width 250px | Offcanvas by ≤850; base mobile sidebar width 244px |
| Header | 72px; 66px at ≤900 | `--head:72px`; 64px at ≤850 |
| Header horizontal padding | 28px desktop; 23px ≤1450, 15px ≤900, 11px ≤640 | 28px desktop, 18px tablet, 12px mobile |
| Content max width | 1900px | 1900px after final override |
| Desktop content padding | `28px 30px 54px` | `28px 30px 54px` |
| Tablet/small content | 24px horizontal ≤1450; `24px 18px 45px` ≤900 | `24px 20px` at 851–1200 |
| Mobile content | `20px 12px 45px` ≤640 | `20px 13px 35px` ≤850 |

Sidebar: branded mark/name, grouped icon navigation, clearly active row/count,
scoped scrollable navigation and account/workspace footer. Use one reusable
structure with actual panel variants, not two duplicate sidebar implementations.
Platform nav is square-ended with an orange leading indicator; preserve the warm
active treatment. Header includes breadcrumb/title, useful scoped search/actions
and account access. Never display prototype “saved locally/offline” as server state.

Customer context below the header distinguishes selected company, active client
and project plus switch action. Final context values are 14px, supporting labels
at least 12px; use safe overflow/wrapping. Switching clears stale client/project
context and reauthorizes server-side. Empty client/project state remains explicit
until Day 5 records exist. Platform context is platform-wide and must not imply
unrestricted tenant impersonation or borrow the customer project switcher.

## Cards, spacing, dashboards and tables

V61's last spacing contract: `--card-space:20px`,
`--card-space-mobile:16px`, `--card-bottom:24px`. At ≤640px card space resolves to
16px and card bottom to **18px**. Apply consistent gaps/top/bottom boundaries
without doubling adjacent margin/gap. Final generic customer panels/stat cards
are 12px radius, replacing the earlier 8px override.

Customer panel header padding `20px 23px 17px`; divider `#efedeb`. Tables occupy
the panel width with no wrapper padding/margins; scrolling is owned by the table
region. Footer/pager respects card-bottom spacing. No arbitrary blank card height
or overlay obscuring the last row/action. Use min-width:0 in grid/flex children.

Platform panels: radius 12px, header `20px 23px 17px`, body 22px; filters
`15px 22px`; mobile header/body 15px and filters `12px 15px`. Platform KPI grid
is four columns, two ≤1200; gap 18px desktop/10px mobile. Cards have
`19px 21px` padding, minimum height 125px desktop/115px small screens, subtle warm
gradient and decorative noninteractive circles; 40px icon circles shrink to 32px.
Do not fabricate KPI values to reproduce their appearance.

Platform table minimum width is 710px, collapsed borders, 13px copy; final header
`#f5f2ef` / `#405063`, `14px 16px` cells and `#ece8e4` row dividers. Hover
`#fffbf7`. Footer `13px 22px`, mobile `12px 15px`. Customer specialized tables
retain their intended column/action widths and local horizontal scrolling.
Actions stay reachable by keyboard/touch; form-row controls and compact actions
must not overflow the page. Real pagination/filter totals must reflect authorized DB data.

## Buttons, icons, badges and interaction states

Customer base button: minimum height 42px, padding `10px 16px`, radius 10px,
13px text, gap 8px, neutral border `#e1dfdc`. V59 URL/row actions intentionally
use compact 30px controls, `5px 8px`, 4px radius and 12px copy. Platform base:
42px, `10px 15px`, radius 9px; compact 33px, `5px 10px`, radius 7px. At ≤480px
platform base controls are 39px with `9px 12px`. Preserve accessible hit areas,
labels and spacing even where the visual control is compact.

Reference platform primary gradient `linear-gradient(180deg,#ed7310,#d95600)`
with `#d95600` border; hover `#c84d00`. Neutral hover border `#f1b58b`, surface
`#fff8f2`, text `#a74000`. Danger uses `#b52a32` on `#fff5f4`/`#f2d1d0`.
Use the contrast-safe implementation variant wherever white/small text fails AA.
Inline SVG icons inherit currentColor; decorative icons aria-hidden, icon-only
actions require a meaningful accessible name. No extra icon-library dependency.

Status badges have readable text in addition to color. Platform neutral pill:
`#f5f3f0`/`#526071`, border `#e8e3de`, 12px, `4px 9px`, 20px radius. Active
success: `#e5f5e9`/`#157443`, border `#d4edda`; negative:
`#fff0ed`/`#a63c31`, border `#f2d5d0`. Customer approved/active:
`#e8f7eb`/`#11834d`, border `#caedd4`; sent:
`#e9f1ff`/`#2e5a9d`, border `#d8e5ff`. Validate contrast when implementing.

Hover, focus, pressed/current and disabled states must be distinct. Reference
focus outline is 2px orange/warm accent with 2px offset; current app uses a stronger
3px accessible dark-orange outline. Keep visible focus and reduced-motion support.
Disabled controls are noninteractive with explanatory status, not low-opacity
clickable demos. A dynamic badge class must be allowlisted and retained in CSS review.

## Chip filters and offcanvas system

Filters align right in table/lead header toolbars. Use an active-filter count,
clear affordance and form/fieldset legends. V53 chips: minimum height 34px,
`8px 12px`, 4px radius, 12px text, 7px row gap, wrapping; active background
`#fff0e4`, accent border, deep accent text/semibold. Group legend 13px/600;
group spacing 18px. Radios for exclusive choices, proper button/radio semantics
and keyboard operation; do not use color alone for selected state.

Draft begins from applied filters; parent changes remove invalid child choices
(source→campaign→Ad Set/Ad Group→ad→form where applicable). Cancel, close and
Escape discard draft; Clear resets draft; Apply commits once and validates on
server. Dependent options come from authorized data, not prototype seeded lists.

| Drawer/dialog variant | Exact reference width and behavior |
| --- | --- |
| Customer generic modal/offcanvas | `min(680px,100vw)`; wide `min(830px,100vw)`; full viewport height; mobile ≤640 full width; older centered 520px modal is superseded |
| Customer legacy drawer component | Final `.drawer` `min(620px,100%)`, only for screens still using that component |
| Customer lead/BOQ drawer | `.v34-drawer .modal`: `min(720px,100vw)` |
| Customer client document drawer | `min(790px,100vw)` |
| Customer support ticket | `min(620px,100%)` |
| Call Outcome | `--call-drawer-width:880px`, capped to viewport, scrollable interior, pinned actions |
| Filter offcanvas | `min(440px,100vw)`, right edge, zero radius, 100dvh, independent scroll body |
| Retained V46 standalone/secondary questionnaire builder variant | `min(680px,calc(100% - 24px))`, maximum 90dvh, radius 12px; use only where the final template workflow actually needs a separate dialog |
| Platform ordinary / wide offcanvas | `min(560px,100vw)` / `min(780px,100vw)`, full height, square edge; old centered 640/920px dialogs are superseded |

Customer filter body `22px 24px`, gap 18px; mobile body 18px/footer 14px. Fixed
header/footer, min-height:0 scrolling center and overscroll containment prevent
lost action bars. Platform drawer header/body 24px, footer `17px 24px`; ≤700px
all use 17px. Platform overlay slides .2s; filter .18s; reduced motion removes
animations. Native dialog/backdrop, focus trap/return, title/description, Escape
and dirty-state handling must be reusable; no duplicate mounted drawers/listeners.

## Forms, questionnaire builders and feedback

Label every input; preserve required/optional/help and inline validation text,
correct autocomplete/type, phone/email normalization and safe error focus. Use
two-column form grids only where space permits; platform collapses at ≤480px,
customer layouts adapt around 640/550px. Long fields/file previews span safely.
Never expose secrets as editable plain values copied from prototype forms.

Question templates include title/outcome category, ordered question rows, supported
answer types, options when needed, required flags, add/remove/reorder and preview.
Inline Call Outcome builder retains parent draft/outcome/visit data; supports
select existing/prebuilt/custom template, explicit save/reset, internal feedback
and share-link issuance/response state. Preserve distinct template version versus
lead response. V56's final Create Form behavior is inline inside the mounted Call
Outcome drawer; do not replace it with the earlier V46 popup simply because that
helper/CSS remains in the prototype. Public preview is safe and cannot submit a
fake CRM lead.

Widget studio uses accurate desktop/mobile preview, per-form appearance and normal
published URL/copy/embed actions. Copy success must reflect actual clipboard work;
queued mail/payment/Meta actions show pending/failed/confirmed truthfully. No fake
“connected”, “imported”, “delivered” or “saved locally” production notifications.
Toast/status announcements use appropriate live regions; errors remain actionable.
Lists/forms have loading, empty, no-results, error, unauthorized, disabled and
retry states. Destructive confirmation explains the affected record/action.

## Responsive, accessibility and print acceptance

Test real content at wide desktop (including >1450px), 1440/1280, tablet 900/850/768
and mobile 640/480/390/375 as relevant to each panel's breakpoints. No document
overflow; table overflow remains local. Keep right-aligned filters, wrapping
actions, usable drawers and bottom safe area. Navigation closes/restores focus;
small screens do not hide the only way to submit/cancel/read validation errors.

WCAG AA contrast, semantic headings/landmarks/tables/forms, visible focus, logical
tab order, no color-only meaning, named icon actions, accessible validation,
reduced motion and status announcements are mandatory. Axe is supplemented by
manual keyboard/visual checks, not treated as complete accessibility certification.
Print removes navigation/toolbars/backdrops/decorative chrome, preserves quotation
tables/headers/totals and avoids clipped scrolling regions. Quote HTML/PDF snapshot
tests freeze dates/IDs and preserve immutable source versions.

## Reusable component inventory and current follow-ups

Existing components: brand, navigation, icon, context-bar, card, button, badge,
input, feedback, empty-state, drawer and filter-drawer; panel/auth layouts and
workspace home use shared CSS/JS. Extend variants instead of duplicating them.
Future reusable pieces, added only when assigned modules need them: paginated
table/pager, search/filter summary, KPI, tabs, timeline, status actions, phone/
WhatsApp links, document list/quarantine state, questionnaire row/builder/response,
widget preview, quotation/PDF and support conversation/read state.

Static differences confirmed from current source, **not new browser findings**:

| Task | Existing module | Current implementation → reference | Completion / impact |
| --- | --- | --- | --- |
| UI-01 | F03 | Shared sidebar 245px and collapse at 1024px → per-panel 254/235/225px and 900/850px behavior | Introduce tested panel variants; only affected F03 layout criteria await revalidation after code changes |
| UI-02 | F03 | Shared radius 8px → final reference panel radius 12px | Target card/button shape without reverting accessible colors |
| UI-03 | F03 | Body 16px / clamp heading → 14px body and reference title scales | Keep minimum 12px and test actual text/contrast/overflow |
| UI-04 | F03 | One shared drawer 480px → filter 440px/platform 560/780px/customer screen-specific widths | Add width variants while preserving focus and draft behavior |
| UI-05 | F03 | Content max 1440px and mobile card bottom 24px → reference 1900px/content padding and V61 18px mobile bottom | Verify both panels and card/table footer spacing |
| UI-06 | F03 | Shared white sidebar/header → reference warm sidebar and platform header surfaces | Apply panel tokens with contrast regression |

These tasks remain pending and are applied only within the relevant future part
that uses the component, preserving README module order. No code changed today;
no existing completion/checkmark is invalidated by documenting the differences.
The first Day 2 platform slice must account for shared shell follow-ups; final
proof belongs to the full Day 2 browser gate. Do not silently defer them beyond
that gate or label static inspection as a completed UI comparison.

The [day-close verification workflow](docs/security-verification.md) includes
functional, responsive and accessibility evidence for both approved references.
Report UI defects with the affected screen and viewport before making approved
changes.

## D2-A implementation delta

UI-01–06 shared-shell corrections are now implemented: per-panel rail widths and
collapse breakpoints, warm surfaces, 12px cards, 14px body/title scales, 1900px
content bounds and V61 mobile bottom spacing. Accessible dark-orange text/buttons
remain. Filter width is 440px; current ordinary customer drawer is 680px, platform
560px with a reusable 780px wide variant. Business-specific future drawer variants
remain planned. Drawer bodies scroll independently and plan actions stay pinned.
Plan cards, right-aligned chip filters, search, price history and create/edit/
publish/archive forms share the foundation. No prototype business storage copied.
Lint/build/budgets are per-part checks; visual/reference/accessibility/keyboard/
responsive browser acceptance for changed components is pending D2-GATE.


## Verified complete presentation refresh (859c6b6)

61 presentation routes now use the approved shared design. Live reference comparisons at 1440px confirm 14px bodies, customer 29px/platform 32px titles, customer 235px/platform 254px rails, and both topbars 72px with #fdfbf9 background. Headers are sticky per the user request. This supersedes earlier static-size notes. No sample business records or unsafe prototype persistence copied. Preview-only sections carry backend-pending chips. Evidence and limits are recorded in docs/day-02.md and ui-refresh/verification.json.
