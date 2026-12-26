# PlusCities — System Reference (as-built, 2026-11-26)

## 0. How to use this doc

This is **as-built ground truth**, verified directly against the real code, the real SQLite DB, and real
client JSON files — last fully re-verified 2026-11-29, after a driver-authoritative page-building pass
(§2.3j) that made a service's own local-fact drivers the real, authoritative source of which city blocks
it gets, which single furniture chart shows, and whether a page can be built at all (`foundation-repair`
only — every other niche untouched), on top of a 2026-11-26 page-visual/block-architecture pass that
reshaped the block model into 4 real categories (spine/always-blocks/pool/furniture) and shipped 5 new
generated-image/chart furniture pieces (see §2.3a), on top of a 2026-11-24 production-readiness push that
shipped a real approval workflow, real client cancellation, the admin panel's own domain, and more (see
§3.1, §3.2, §3.6, §4) — not the original design intent. For *why* something was designed a
certain way, or what's planned for later phases, read `docs/PLUSCITIES_FEATURE_SPEC.md` (750 lines, the
original Phase 1-4 roadmap) or `docs/pluscities-niche-to-page-architecture.md` (the driver-authoritative
design, §2.3j's full spec). Trust **this** doc for *what's actually there today*; trust those for *intent
and roadmap*. In at least two places (noted in §4) the shipped code deliberately diverges from the spec
— that's not drift to "fix," it's a real decision made during the build.

Two other docs exist that describe a **different, older system** sharing this repo: `docs/lpc-vs-site-
factory-boundary.md` and `docs/landing-page-clients-onboarding.md`. Both are about **LPC** ("Landing Page
Clients"), the system PlusCities is replacing. They remain accurate for what they describe — LPC's own
separate delivery server, its own renderer, its own onboarding wizard — but they are not about PlusCities
and should not be read as describing the current product. See §6.

Full history of the LPC→PlusCities discovery and rehoming work is in memory
(`project_lpc_to_pluscities_migration`), not repeated here — this doc is the current-state reference, that
memory is the narrative of how we got here.

**Update, 2026-12-25** (not yet folded into the sections below): `dental-practice` (medical-wellness)
taken from a 2-service, zero-real-client stub to a real 9-service niche — `teeth-cleaning` dropped,
`dental-implants`/`all-on-4-dental-implants`/`implant-supported-dentures`/`emergency-dental` kept/added
first, then `root-canal`/`wisdom-teeth-removal`/`tooth-extraction`/`bone-grafting`/`gum-disease-treatment`
added after a real competitive check against 12 real DFW implant/oral-surgery practices. First real
client: `apex-dental-institute` (`apexdentalinstitute.com`, agency `scotts-agency`), 9 Raleigh-Durham NC
cities × the first 4 services = 12 pages (3 live). Also shipped: a new **Generate AI Photo** button in
Niche Library (`admin/pluscities_niches_save.php`'s `generate_service_photo` action) — a real gap closed,
not just this niche's own photos; and a real bug fix in `pluscities_niche_build_checklist()`'s
"Per-service photos" check, which only ever read the legacy singular `services[].photo` field, not the
current `services[].photos.hero` shape both the upload and new generate actions write. A real scoping gap
was also found, not fixed: auto-research (`pluscities_research_launch()`) asks all 6 catalog topics for
every city regardless of niche, but `medical-wellness`'s own resolved city-block pool only ever uses 1-2
of those 6 — most research spend against this niche can never back a real block. See the Platform Info
panel's Building a Niche Blueprint / Research / Plugin tabs for the full account of each.

**Update, 2026-12-01** (not yet folded into the sections below — read this first, then the per-topic docs
named for full detail; everything here was verified by direct PHP/CLI function calls and SQL queries
against the live system, **not** a real browser session):
- **The `dual_visual`/`chosen_visual_drivers` visual-cap mechanism was deleted outright.**
  `pluscities_resolve_page_drivers()` (`includes/pluscities_lifecycle.php`) no longer ranks/caps a
  service's qualifying drivers into 1-2 "favorite" charts — every driver with real data for a city now
  gets its own visual, full stop. Root cause of a real finding: `foundation-repair`'s own pages were
  showing only a text-based soil card on cities where real housing-age and climate chart data both
  existed and simply never got a turn. New `includes/pluscities_visual_registry.php` (modeled on the old
  Site Factory's `register_plugin()` pattern) replaces the old hand-written switch statements;
  `pluscities_render_page_visuals()` is now a generic loop over it. Verified byte-identical dispatch
  before/after for both legacy and drivers-equipped niches. See
  `docs/pluscities-niche-to-page-architecture.md`'s own 2026-12-01 addendum for the full writeup.
- **`lawyer` and `insurance-agency` adopted `drivers[]` for the first time** — `real-estate-law`/
  `bankruptcy` (lawyer) got the `house-age`/`census_acs` driver, `home-insurance` (insurance-agency) got
  `hazards`; each niche also got a real `main` service for the first time. A content-fit principle came
  out of deciding which services should NOT get a driver (crisis-resolution vs. risk-assessment vs.
  elective/comparison-shopping framing — `med-spa` deliberately got none) — see
  `docs/pluscities-building-a-niche-blueprint.md`'s 2026-12-01 update.
- **All 4 real niche families had a dead `"civic"` research topic removed** from `research_topics`
  (`legal`, `professional-services`, `medical-wellness`, `home-trades` — confirmed never present in
  `pluscities_research_catalog()`'s real 6-topic list, so it could never produce a fact card; almost
  certainly traces back to `home-trades` being the family every other one was copy-pasted from). `legal`
  and `professional-services` also each got their family-level default `compliance_preset` corrected
  (`contractor` → `legal`/`insurance` respectively) — a trap-closing fix with no live behavior change,
  since both families' one real niche already carries its own correct override. `legal`'s
  `always_city_blocks` also dropped `housing_stock`/`climate_data` (demoted to the pickable pool,
  mirroring `professional-services`' already-correct pattern). See
  `docs/pluscities-family-niche-blocks.md` and `docs/pluscities-family-default-blocks.md`'s own
  2026-12-01 updates.
- **A project-wide gap found and backfilled**: `pluscities_niche_validate_drivers()` has required exactly
  one service marked `main` the moment a niche has any services, since 2026-11-29 — never backfilled onto
  niches that predate that rule. `med-spa`, `water-damage-restoration`, `hvac`, and `dental-practice` all
  had zero services marked `main`, meaning any further admin edit to any of those 4 niches would hard-fail
  outright. Fixed as pure metadata (one `main: true` flag each) — zero content/page impact.
  `dental-practice` was also confirmed to have zero real clients at the time. **No longer true as of
  2026-12-25** — see the dated update block below.
- **A real SQLite concurrency bug, root-caused and fixed in code**: running the 2026-11-30 "Research
  selected cities" job (restored after §2.3k's revert — see the Platform Info panel's "Research" tab,
  not yet its own numbered section here) concurrently with a bulk page-build job against the same client
  crashed the whole batch with an
  uncaught `PDOException` ("database is locked"), zero result recorded, one real page left with silently
  empty blocks. Fixed in `includes/pluscities_bulk_pages_cli.php` and `includes/pluscities_research_cli.php`
  (per-item try/catch, so one collision now fails only that combo) plus a `busy_timeout` bump (5s→15s,
  `admin/infra/lib/pluscities_db.php`) — root-caused first with a controlled reproduction confirming the
  pragma itself already worked, the window was just too short for real contention.
- **5 real client sites built out to full page coverage** (all via `pluscities_bulk_create_pages_launch()`,
  0 failures across every run): `lufkin-lawyers` (30 of 30 pages, up from 4), `lufkin-insurance` (12 of
  12, up from 4), `lumina-med-spa` (20 of 20, up from 4), `test7`/`demo-foundationrepairco.q111.xyz`
  (20 of 20, up from 2 — the same physical WP Builder demo box previously used for the now-removed
  `cornerstone-foundation-repair` client; its stale "Cornerstone Foundation Repair" footer branding is
  the exact footer bug fixed above), and `meade-restoration` (8 of 8
  across 4 services, up from 4 — this one also had a real services-list/published-pages mismatch
  reconciled: `mold-remediation` was live but not in the configured list at all, `fire-damage-restoration`/
  `smoke-damage-cleaning` were configured but never built).
- **A real WP Builder bug fixed** (footer echoing the literal word "Array" instead of service names,
  after an earlier commit changed `services_list`'s shape without updating this consumer) plus a new
  "Sync from PlusCities client" button for refreshing a WP Builder site's branding after a client
  repoint. Two furniture pieces also gained real copy that previously existed but was invisible: the soil
  narrative now weaves in an active `neighborhoods` fact-card claim when one exists; the Area Map's
  nearby-town distances (already computed, previously alt-text-only) are now visible caption text.
- **Still open, not fixed**: the `invented_prices` validator wrongly flags generic industry-standard
  pricing phrases ("$1 million", "$10-20 per month") as fabricated — worked around by hand on the 2
  affected FAQ answers, not fixed in code. The `cited_expert_guidance`/`authority` research-topic gap
  (documented 2026-11-30) is still open. `clearwater-restoration-pros`/`lonestar-restoration` (confirmed
  real page gaps) and `hvac`'s 4 real clients were not reviewed for page-completeness this session.

## 1. What PlusCities is, in one paragraph

PlusCities is a multi-tenant local-SEO landing-page platform: **Platform → Agency → Client → Page →
Block**. An agency onboards a client (a real local-service business); the client gets one page per
city×service combination, each page built from a fixed set of content blocks drawn from a niche-specific
pool; pages go through a draft → validate → approve → publish lifecycle; published pages are served to
real visitors through a thin WordPress plugin on the client's own site, which fetches pre-rendered HTML
from this platform over a polling API. Real traffic is served today via `admin/pluscities_sync.php` +
`wp-plugin/pluscities-delivery/` — **not** the old LPC file-rsync-to-a-separate-delivery-server pipeline.
The admin panel itself is reachable at `https://app.pluscities.com` as of 2026-11-24 (real Cloudflare
Origin CA cert, `Full (strict)` SSL, raw-IP/plain-HTTP access 301-redirected) — previously raw-IP-only with
a self-signed cert issued under an unrelated niche site's name. `pluscities.com` itself remains a separate,
already-live WordPress marketing site, not this codebase.

## 2. Data model

### 2.1 SQLite — `admin/infra/state/pluscities.db`

Defined in `admin/infra/lib/pluscities_db.php`. Deliberately a **separate** SQLite file from the fleet's
own `fleet.db` — the file's own comment says this split exists specifically to avoid repeating LPC's
"shared database" coupling mistake (see `docs/lpc-vs-site-factory-boundary.md` §2). WAL mode, lazy static
PDO singleton, 5s busy timeout.

**`fact_cards`** — one externally-sourced, cited claim per row.
```
id            TEXT PRIMARY KEY   -- "fc_<scope_key>_<topic>_<hash>"
scope         TEXT               -- city | service | niche (only "city" has real rows today)
scope_key     TEXT               -- e.g. "frisco-tx"
topic         TEXT               -- e.g. "permits", "neighborhoods", "authority"
claim         TEXT
value_json    TEXT
source_url    TEXT
source_title  TEXT
quote         TEXT               -- verbatim substring, <15 words, checked at research time
checked_at    TEXT
expires_at    TEXT               -- per-topic window, e.g. permits=6mo, climate_data=60mo
status        TEXT DEFAULT "active"   -- active | stale | rejected
```
Index: `(scope, scope_key, topic, status)`.

**`datasets`** — uncited provider data, keyed `(city_id, provider)`. No citation fields at all — "the
provider IS the source." Only one real provider wired today: `census_acs`.

**`pages`** — one row per city×service page.
```
page_id          TEXT PRIMARY KEY   -- "pg_<client_id>_<city_id>_<service_key>"
client_id        TEXT               -- -> pluscities_clients/<client_id>.json (file-based, not a DB FK)
city_id          TEXT
service_key      TEXT
slug             TEXT                     -- resolved from client.slug_pattern at creation, directly editable after — see §3.5a
status           TEXT DEFAULT "draft"     -- draft | approved | live | unpublished
approval_stage   TEXT DEFAULT "none"      -- none | pending_client_review | approved (real values as of 2026-11-24 — see §3.1)
live_revision_id INTEGER                  -- -> revisions.number
draft_hash       TEXT                     -- sha256 of concatenated block content_json, in position order
validation_json  TEXT
index_status     TEXT                     -- declared; empty in every real row today
```

**`blocks`** — one row per content block on a page.
```
id              INTEGER PRIMARY KEY AUTOINCREMENT
page_id         TEXT            -- -> pages.page_id
block_type      TEXT            -- "hero","overview","permits","faq","service_area","niche_data_table"...
position        INTEGER         -- render order
pool            TEXT            -- spine | city | service
classification  TEXT            -- editable | automatic | client-supplied
content_json    TEXT
fact_ids        TEXT DEFAULT "[]"     -- JSON array of fact_cards.id
dataset_refs    TEXT DEFAULT "[]"     -- JSON array of {city_id, provider}
locked          INTEGER DEFAULT 0
origin          TEXT            -- generated | edited | data | client (4 real values; column comment only names 3)
client_grounded INTEGER DEFAULT 0     -- added later via an additive ALTER TABLE, not in the original CREATE
```
Index: `(page_id)`.

**`revisions`** — immutable, insert-only publish snapshots. `(page_id, number)` primary key,
`snapshot_json = {"blocks":[...full block rows...], "slug": "..."}`, `hash` = the page's draft_hash at
publish time.

**`events`** — append-only audit log. `actor` (e.g. `"super_admin:admin"`), `action` (e.g.
`create_page`, `publish_page`, `swap_block`), `target` (e.g. `"page:<id>"`), `detail`, `timestamp`.
Written exclusively via `pluscities_log_event()`.

**`overrides`** — a validator-check exemption, keyed `(page_id, check_name, draft_hash)` — tying it to
the *exact* draft hash it was granted against means any further edit silently stops it applying, no
explicit revoke needed. **0 rows in the live DB today** — built, not yet exercised in practice.

> **The single most important, least obvious mechanic in this whole system:** `pages.status` is a
> **one-way ratchet** — `draft → approved → live → unpublished` — that never regresses on its own. A page
> that has gone live stays `status='live'` forever, even while a brand-new, unapproved edit sits on top
> of it. `pages.approval_stage` is the **separate, resettable** axis: it gets reset to `'none'` on *every*
> block mutation (edit, regenerate, swap, rollback), via one chokepoint function, `pluscities_touch_page()`.
> Real proof from the live DB: `pg_meaderestoration_bedford-tx_water-damage-restoration` has
> `status='live'` **and** `approval_stage='none'` *at the same time* — it was published once, then a block
> was edited afterward, re-requiring Validate → Approve → Publish without the live site going dark. This
> is correct-by-design, not corruption — don't "fix" a page you find in this state.

### 2.2 Client JSON record — `pluscities_clients/<client_id>.json`

File-based, not in SQLite. Built in `admin/pluscities_clients_save.php`. 6 real files exist today:
`elite-air-hvac.json`, `lonestar-restoration.json`, `meade-restoration.json`, and 3 built through the
actual wizard rather than hand-authored JSON, all 2026-11-27: `lumina-med-spa.json` (Coastal Marketing
agency, med-spa niche, 2 real cities × 2 real services, used directly to prove out §3.5a's slug-pattern
work end to end), `lufkin-lawyers.json` (Coastal Marketing, `lawyer` niche), and `lufkin-insurance.json`
(Coastal Marketing, `insurance-agency` niche, the client used to exercise §2.3d's family block-fit
fix — on the same domain as a WP Builder demo site, where the PlusCities Delivery plugin turned out to
already be present from the clone, still holding the prior client's API key, swapped for the real one).
Plus a 7th real client, 2026-11-28: `cornerstone-foundation-repair.json` (Coastal Marketing, the new
`foundation-repair` niche, bulk-built through the real "Multiple pages" wizard mode — 5 services × 3
real DFW cities = 15 pages, happy-path blocks only, no block-picker — see §2.3e). Same "share a domain
with an existing WP Builder site" pattern as `lufkin-insurance.json` above, except here the plugin had
to be installed fresh rather than already being present from a clone.
Plus 3 demo-only files, built 2026-11-24 specifically for sales demos, deliberately separate from both
the real clients above and the QA suite's fixtures: `lone-star-comfort-heating-air-2.json`,
`coastal-breeze-hvac-services.json`, `clearwater-restoration-pros.json` (under the demo agency
`northstar-digital-marketing-demo`).

| Field | Meaning | Notes |
|---|---|---|
| `client_id` | slugified business name, filename stem | join key into `pages.client_id` |
| `agency_id` | owning agency | scopes visibility everywhere |
| `niche_id` | → `niche_blueprints/<niche_id>.json` | resolved via `pluscities_niche_resolved()` |
| `domain` | production domain | used to build canonical/service URLs |
| `site_rev` | bump counter | the **sole** signal the WP plugin's manifest poll compares against |
| `plugin_rev`, `plugin_version`, `last_seen_at` | delivery-plugin handshake state | `plugin_version`/`last_seen_at` are real as of 2026-11-24 — see §3.5's health check-in |
| `theme`, `seo_plugin` | delivery-plugin health, added 2026-11-24 | Active WP theme name and detected SEO plugin (`Yoast SEO`/`Rank Math`/`All in One SEO`/`none`), reported alongside `plugin_version`/`last_seen_at` on every manifest check-in — see §3.5 |
| `site_suspended`, `site_suspended_at` | platform-level kill switch, added 2026-11-24 | Set by Platform Admin's "Suspend Site" action (`admin/pluscities_clients_save.php`); when `site_suspended` is true, `pluscities_publish_page()` refuses to publish for *any* actor role, including `super_admin`, until explicitly un-suspended. Distinct from `status`/`canceled_at` — no grace period, immediate unpublish of every live page. See §3.2/§3.7. |
| `class_prefix` | CSS/asset namespace, `lpc-<slug>` | delivery plugin |
| `radius_minutes` | default service radius | overridable per niche |
| `identity.business_name`, `identity.hubs[]` | NAP data | **only `hubs[0]` is ever read anywhere** — multi-hub is modeled, not consumed |
| `licenses[]`, `years_in_business` | stated directly as trusted client facts (never fact-id-tagged) | |
| `hours` | free text (mon_fri/sat/sun) | not actually read by the writer today |
| `banned_phrases[]` | client-level style denylist | passed into every writer prompt |
| `photos_by_city` | declared, empty `[]` in every real file | **no reader found anywhere** — planned, not implemented |
| `reviews_by_city` | client-supplied only, keyed by city_id | becomes `reviews_from_city`'s entire content, never touches the AI writer |
| `price_ranges` | `null` in every real file | feeds writer prompts if ever populated; enforced by the Invented Prices check |
| `billing.tier` | plan-tier id (e.g. `"50"`), not a dollar figure | |
| `requires_client_approval` | Per-client toggle, off by default | Replaced the old unused `approval_gate_override` placeholder 2026-11-24. When on, `pluscities_approve_page()` routes to `pending_client_review` instead of straight to `approved` — see §3.1/§3.2. Toggled from a button on each client's row in `pluscities_clients.php`, Agency Admin/Platform Admin only. |
| `status` | `active` \| `canceled`, added 2026-11-24 | Drives client cancellation — see §3.6. Default `active` on every existing client (missing key reads as falsy, same effect). |
| `canceled_at` | ISO timestamp or `null`, added 2026-11-24 | Set when `status` flips to `canceled`; the grace-period clock starts here. |
| `services[]` | slugs, must match the niche blueprint's `services[].slug` | |
| `target_cities[]` | `{city_id, drive_minutes, confirmed_by_client}` | |
| `url_base_path` | default `"service-area"` | builds page slugs |
| `slug_pattern` | token template, added 2026-11-27, default `{city}-{state}/{service}` when unset | only applies to pages created after it's set — see §3.5a |
| `prefix_service_pages` | bool, added 2026-11-27, default `true` | whether a service page nests under `url_base_path` or sits at the site root — see §3.5d. The hub page always keeps `url_base_path` regardless. |
| `branding` | logo/accent/dark + detected-color cache | resolution: override > detected > fallback (`#1C2B45`) |
| `images` | object keyed by slot_id (not an array, despite defaulting to `[]`) | |
| `hub_content` | `{top_text, footer_text}`, `{{business_name}}` token | renders the client's hub/listing page |

**Known drift (real, harmless today):** `lonestar-restoration.json` and `meade-restoration.json` are both
missing `hub_content` entirely, and 2 of 3 files are missing the newer `branding.*_override`/`detected_*`
fields — both were added to the save handler *after* those client files existed. Everything reads these
with `?? [...]` fallbacks, so nothing breaks, but **unlike the SQLite side's `ALTER TABLE` backfill
pattern, client JSON has no backfill mechanism at all** — a field added to the save handler only appears
on client files created after that point. Same pattern again as of 2026-11-24: client files created before
the `approval_gate_override` → `requires_client_approval` rename still carry the old, now-dead field name
as orphaned cruft (confirmed harmless — it was never read anywhere even before the rename) alongside the
new field, which gets added the first time that client's approval toggle is touched.

### 2.3 Niche blueprint model — three-level hierarchy

- **`niche_families/`** — **4 files** (`home-trades`, `legal`, `medical-wellness`,
  `professional-services`), fixed and hand-authored, not user-creatable. Consolidated 2026-11-26 from
  an original 6 — `restoration` and `outdoor-cleaning` were byte-identical to `home-trades` in every
  field but `schema_type_family` (dead — never read by any renderer) and `default_radius_minutes`
  (already expressible per-niche via `radius_minutes_override`); see §2.3b below.
- **`niche_blueprints/`** — **only 3 real files exist**: `hvac.json` (family: home-trades),
  `water-damage-restoration.json` (family: home-trades, repointed from `restoration` 2026-11-26, radius
  preserved via `radius_minutes_override: 45`), `dental-practice.json` (family: medical-wellness,
  authored in UC11 testing).
- **`compliance_presets/`** — **only 1 file**: `contractor.json`.

Both pools are per-family (as of 2026-11-26 — see §2.3a for the fix): `family.default_city_blocks`
minus the niche's own `blocks_off[]` denylist, and `family.default_service_blocks` minus the niche's own
`service_blocks_off[]` denylist — e.g. home-trades' city pool is `climate_data, housing_stock,
neighborhoods, permits, utilities, hoa_rules, seasonal_guide, hazards, reviews_from_city` (9 types), its
service pool is `common_problems, cited_expert_guidance, niche_data_table, process, cost_factors,
why_choose_us, repair_vs_replace, maintenance, before_the_tech_arrives` (9 types) — shared identically by
`home-trades`, `restoration`, and `outdoor-cleaning` (all 3 describe genuine field-visit trades, real or
plausible). The other 2 placeholder families diverge: `medical-wellness` drops `before_the_tech_arrives`
only (8 types — "a technician arrives at your home" doesn't fit an office-visit business like a dental
practice); `legal` and `professional-services` drop all 3 contractor-specific blocks —
`before_the_tech_arrives`, `repair_vs_replace`, `maintenance` (6 types each — none of the 3 make sense
for an office/consultative business regardless of which specific legal or professional-services niche
eventually gets built). Every removal happened at the FAMILY level, not a per-niche denylist, since each
mismatch is true of the whole business category, not one specific niche — same reasoning
`medical-wellness` already applied to its own city pool (no `climate_data`/`permits`/`hoa_rules`/etc.,
none of which fit a medical office either).

A resolved niche blueprint (`pluscities_niche_resolved()`) contains: `schema_subtype` (real schema.org
type), `services[]` (with keyword-research data per service), `blocks_off[]`, `service_blocks_off[]`,
`research_topics[]`, `niche_table` (the hand-authored shared data table), `trust_bar_items[]`,
`blog_topics[]`, `image_slots[]`, `always_city_blocks[]`, `always_service_blocks[]`, and
`climate_chart_ids[]` (all added 2026-11-26, see §2.3a).

### 2.3a Block architecture: 4 categories, not 2 (added 2026-11-26)

A page-styling pass (2026-11-25/26) compared real PlusCities pages against the fleet's own proven
reference sites (baileyrestoration.com, wrenappliancerepair.com, gannmoldremediation.com) and found
PlusCities pages were missing whole content types those sites share, not just styling polish. What
shipped reshaped "spine blocks + two pickable pools" (§2.3 above) into four real categories:

1. **SPINE — 4, hardcoded, never pool, never swapped.** `hero`, `overview` (front) + `faq`,
   `service_area` (back) — built directly in `pluscities_create_page()`, identical for every niche.
   Unchanged from before this pass.

2. **ALWAYS-BLOCKS — auto-included, not pickable, varies by family, both sides of the pool.** New
   mechanism. A family's `always_city_blocks[]`/`always_service_blocks[]` are each subtracted from their
   respective `default_city_blocks`/`default_service_blocks` by `pluscities_niche_resolved()` before
   either pool is handed to any caller — a block is either always-on or pickable, never both, and the
   subtraction happens once so every caller (Add Page picker, new-client wizard, swap dropdown,
   `pluscities_create_page()` itself) sees an already-correctly-shaped pool. Populated per family from
   real pick-frequency data (21 live pages, gathered before deciding, all of them home-trades/
   restoration — no medical-wellness page had ever existed to validate against): `housing_stock` +
   `neighborhoods` always-on city blocks for the 5 "field visit" families (18/21 and 17/21 picks — safe
   there); `medical-wellness` only keeps `neighborhoods` always-on (`housing_stock` demoted back to
   pickable 2026-11-26 once a direct review found no real content tie-in between Census home-value/
   homeownership stats and a dental visit, unlike the natural fit for home-trades/restoration). `+climate_data`
   always-on only for the 5 families that already carried it in their city pool (not `medical-wellness` —
   its family never had `climate_data` to begin with, so nothing is force-added to a niche the library
   already excludes it from); `common_problems` + `process` always-on service blocks for all 6 families
   (15/21 and 14/21 picks). The service side started 2026-11-26 as one global constant
   (`PLUSCITIES_ALWAYS_SERVICE_BLOCKS`) specifically because the service pool wasn't family-customizable
   yet at all — fixed the same day the gap was flagged (see the closing note below).

3. **POOL — what's left, genuinely optional, capped and pickable.** Same mechanism as before
   (§2.3), just a shorter remaining list now that the near-universal picks moved to always-blocks. A
   real bug fixed in the same pass: the Add Page/new-client pickers rendered the pool in a fixed catalog
   order with a hard "choose up to N" cap enforced by JS — whoever built a page checked top-down until
   the cap, so whatever sat near the end of a long list was starved regardless of real value
   (`before_the_tech_arrives` was picked on just 1 of 21 real pages, literally last in the list). Fixed
   by shuffling the remaining pool's checkbox order per page load in both pickers.

4. **FURNITURE — not `blocks` table rows at all; rendered unconditionally by the production loop,
   keyed on `city_id` (sometimes `+niche_id`), never a pick, never regenerated per-page.** This is
   where all the new image/chart work lives — see the table below. Inserted at fixed points in the
   render loop (`admin/pluscities_sync.php` and `admin/pluscities_page_styling.php`, both updated
   identically): `trust_bar` right after `hero`; `cta_band` right before `faq`; **City Info** then
   **Area Map** right after `service_area`; **Housing Snapshot chart** right after `housing_stock` (when
   present); **Climate Chart(s)** right after `climate_data` (when present); `safety_toolkit` at the very
   end.

**Every furniture piece follows the same generation/render split as the rest of this system**
(§3.2's table) — a `pluscities_ensure_X()` function does the real work (network calls, AI writing, SVG
build, rasterize) and runs ONLY from `pluscities_create_page()` + a one-time backfill script; a
`pluscities_render_X()` function is cache-READ ONLY and is the only one called from
`admin/pluscities_sync.php` (real production) and `admin/pluscities_page_styling.php` (admin preview).
Neither render function ever triggers generation; every piece degrades to `''` gracefully when its data
isn't ready.

| Piece | File | Source | Cache key |
|---|---|---|---|
| Safety Toolkit | `includes/pluscities_writer.php` (`pluscities_render_safety_toolkit`) | niche's own `safety_toolkit_items` (hand-curated) | none — deterministic crc32 pick per client domain, no image |
| Area Map | `includes/pluscities_area_map.php` | OSM tiles + Nominatim boundary + the `cities` table (haversine nearby-towns, no AI guess) | `city_id` only — shared across every client/niche covering that city |
| Housing Snapshot | `includes/pluscities_data_chart.php` | Census ACS (`pluscities_dataset_get('census_acs')`) — the exact same dataset the `housing_stock` block already renders as a bullet list, no new network dependency | `city_id` only |
| Climate Chart(s) | `includes/pluscities_climate_chart.php` | NOAA Climate Normals (station-based monthly) or NOAA Storm Events (county-level lookup), shelled out to the old system's `plugins/image-data-chart/providers/lpc_bridge.py`/`datasets.py`, reusing `charts.php`'s series/caption functions directly | `(city_id, chart_id)` — a niche can carry multiple `climate_chart_ids[]`. Both real niches with climate data carry all 6 of the old system's water-restoration chart types: water-damage-restoration = `rainfall_vs_average, avg_temp_monthly, freeze_days, wet_days, heavy_rain_days, flood_decades`; hvac = `hot_days, avg_temp_monthly, freeze_days, wet_days, heavy_rain_days, flood_decades`. Every chart added past the first required zero PHP changes — a new per-niche-captioned JSON definition only |
| City Info | `includes/pluscities_city_info.php` | Real photo via `plugins/city-image/fetch.php`'s Wikipedia lead-image fetch (CC-licensed, auto-attributed); narrative AI-written, adapted from the old system's `city_spotlight` prompt, grounded only in `population` + PlusCities' own `neighborhoods` fact-card topic — no business framing, pure city-level furniture | `city_id` only — shared across every client/niche |

**Real bugs/limits found building this, worth remembering:**
- SQLite TEXT-affinity columns (`lat`/`lng`) silently do STRING comparison against float literals —
  `CAST(... AS REAL)` required (Area Map).
- A chart's combined source citation can overflow a fixed-width SVG canvas — wrap at logical
  boundaries, size the canvas to the wrapped line count (Climate Chart).
- Wikipedia throttles rapid *different* city lookups with a silent empty-200, not a 429/5xx — no error
  signal to retry on; backfills need unconditional pacing (a flat sleep), not adaptive retry (City Info).
- A read-through dataset cache (`pluscities_dataset_get()`) had no way to know its underlying source
  gained a new field — adding a new chart type to an already-fetched niche folder left existing cities
  stale until a `$force` parameter was added; can even change which NOAA station qualifies, since every
  requested data type must come from the same station.
- Shipping new generation logic only inside `pluscities_create_page()` leaves EXISTING pages untouched —
  every piece above required an explicit one-time backfill of every live (city, niche) pair plus a
  `site_rev` bump on every affected client in the same pass, or the live WordPress sites never refetch.
  Learned the hard way on Area Map (a real gap Scott caught: "I don't see it live"), applied proactively
  on every piece built after.

Items-shaped block styling (Tier 2, same pass): `why_choose_us`, `process`, `common_problems`, and
`seasonal_guide` each moved off the generic heading+paragraph fallback onto one generalized writer,
`pluscities_write_items_block($instruction, ...)` (`includes/pluscities_writer.php`) — one function,
a different instruction string per type, rather than 4 near-duplicate writers. `process` → a connected
numbered-step timeline; `common_problems` → an icon grid (same card pattern as Safety Toolkit);
`seasonal_guide` → a 4-up Spring/Summer/Fall/Winter grid, validated directly against
baileyrestoration.com's own "Seasonal Mitigation Guide". A block falls through to the old generic
render until it's actually regenerated since the shape changed — this pass required an explicit
backfill of 27 already-regenerated blocks across 8 live clients for the first two types.

**Closed, 2026-11-26 (same day it was flagged):** the service pool was a global `PLUSCITIES_SERVICE_POOL`
constant shared by every niche regardless of business type, unlike the city pool which was already
family-customizable — a real asymmetry (e.g. `before_the_tech_arrives` makes sense for an in-home HVAC
visit in a way it doesn't for a water-damage emergency call-out). Fixed by extending the exact same
mechanism the city pool already used: `family.default_service_blocks` + `family.always_service_blocks`
+ `niche.service_blocks_off[]`, resolved into `niche['service_blocks']`/`['always_service_blocks']` by
`pluscities_niche_resolved()` identically to `city_blocks`. The global `PLUSCITIES_SERVICE_POOL`/
`PLUSCITIES_ALWAYS_SERVICE_BLOCKS` constants were removed outright (not deprecated/kept-for-compat) once
every call site (`pluscities_validate_block_picks()`, `pluscities_create_page()`, `pluscities_swap_block()`,
and 4 admin pickers) migrated to the niche-resolved values. Shipped in two steps: first the mechanism
(all 6 families seeded with an identical 9-item service pool, zero behavior change), then a real
customization the same day — `medical-wellness` dropped `before_the_tech_arrives` from its
`default_service_blocks` ("a technician arrives at your home" doesn't fit an office-visit business),
removed at the family level since the mismatch applies to any medical-wellness niche, not
`dental-practice` specifically (see below for `legal`/`professional-services` getting the same
treatment the same day). Also fixed in the same pass: `admin/pluscities_niches_save.php`'s `save_family` action had
no fallback preserving `always_city_blocks`/`always_service_blocks` (both fields have no form input yet) —
every save through that form would have silently wiped them to `[]`, the same bug class `image_slots` hit
on the niche side (2026-11-23). Verified directly: `pluscities_niche_resolved()` produces identical pool
contents for `hvac`/`water-damage-restoration`/`dental-practice` before and after the refactor.

**Same-day follow-on: the CITY pool got a real second look too.** Asked directly whether
`dental-practice`'s city pool had similar mismatches, not just the service pool — found two. `utilities`
("info on the city's utility providers/setup relevant to the service") has no sensible dental framing the
way it ties to HVAC equipment, so it was dropped from `medical-wellness`'s `default_city_blocks` outright
(3 of 4 city blocks now, not 4 of 4) — its now-unused `utilities` research topic was cleaned out of the
family's `research_topics` in the same pass (confirmed zero code anywhere actually reads
`research_topics` yet — pure forward-looking metadata today, so this was a zero-risk cleanup, not a
behavior change). `housing_stock` was a softer call — it renders real Census home-value/income/
homeownership stats, a natural fit for home-trades/restoration (older housing stock → more repair
demand) but just generic city color for a dental practice, with no real content tie-in either way. Rather
than remove it, demoted it from always-on back to pickable for `medical-wellness` specifically, since the
original "always-on for all 6 families" decision was extrapolated from 21 real pages that were ALL
home-trades/restoration — no real medical-wellness page ever existed to validate it belonged there at
all. Verified: `dental-practice` resolves to `city_blocks = [housing_stock, reviews_from_city]`,
`always_city_blocks = [neighborhoods]` only; confirmed no existing live page under any niche had
`utilities`/`housing_stock` picked under a medical-wellness client (every real instance of either belongs
to `hvac`/`water-damage-restoration`), so nothing needed backfilling.

**Same-day follow-on #2: checked the remaining 5 families for the same class of mismatch, not just
`medical-wellness`.** `home-trades`/`restoration` were skipped outright — both have a real niche with
real live pages, so their pool isn't a guess, it's the validated baseline the always-blocks promotions
were themselves derived from. `outdoor-cleaning` was also left alone — no real niche yet, but the family
describes a genuine field-visit trade (pressure washing, lawn care, pool/gutter service), the same
business shape as home-trades/restoration, so the shared template is a reasonable fit rather than a
copy-paste oversight. `legal` and `professional-services` got a real fix: both describe office/
consultative businesses (no real niche committed to either yet), and 3 service blocks are unambiguously
contractor-framed regardless of which specific legal/professional niche eventually gets built —
`before_the_tech_arrives` (no technician visits for a legal consult), `repair_vs_replace` and
`maintenance` (both meaningless outside physical equipment) — dropped from both families'
`default_service_blocks` (6 of 9 now, not 9 of 9). Their CITY pool (`permits`, `utilities`, `hoa_rules`,
`climate_data`, `hazards`, `seasonal_guide`) was deliberately left untouched — those could plausibly fit
*some* legal/professional-services niche (construction law, HOA disputes, weather-related injury claims)
but not others (family law, criminal defense), and unlike `medical-wellness`/`dental-practice`, neither
family has a committed real niche yet to reason about concretely — pruning now would be guessing at a
business that doesn't exist yet, not a confident fix. Confirmed via direct DB query: every existing live
use of `before_the_tech_arrives`/`repair_vs_replace`/`maintenance` belongs to `home-trades`/`restoration`
clients, none to `legal`/`professional-services` (no niche blueprint references either family at all),
so nothing needed backfilling.

**Same-day follow-on #3: a different mismatch category, found at the NICHE level, not the family
level.** Checked the 3 real `niche_blueprints/*.json` for the same business-category-fit mismatch found
at the family level — found none; both real niches are internally consistent field-visit trades.
Instead found a real, different issue: `niche_table` and `climate_chart_ids` are **niche-wide shared
content with no per-service variation** (`pluscities_write_niche_data_table_block()`'s own docblock:
"not per-city at all... shared by every client/city in the niche" — true for every service too, there's
no `service_key` in the function signature at all), but 2 of the 3 real niches declare MULTIPLE distinct
services under one niche: `hvac` has `ac-repair` + `furnace-repair`; `water-damage-restoration` has
`water-damage-restoration` + `fire-damage-restoration` + `smoke-damage-cleaning`. Both niches' shared
`niche_table` was authored around only the niche's namesake service — `hvac`'s table covered AC
problems only (nothing about furnaces), `water-damage-restoration`'s covered IICRC water categories only
(nothing about fire/smoke) — so a visitor on `furnace-repair`/`fire-damage-restoration`/
`smoke-damage-cleaning` saw a reference table about a different service entirely. `dental-practice`
coincidentally avoided this only because it has no `niche_table` authored yet (`null`), not because it
was designed around its 2 services (`teeth-cleaning`/`emergency-dental`) correctly.

**Fixed as a content broadening, not an architecture change** (Scott's call — a per-service
`niche_table`/`climate_chart_ids` mechanism was offered as the "real fix" alternative and declined in
favor of the cheaper option): `hvac`'s table retitled "Common AC & Furnace Problems: Cause & Urgency"
with 5 new furnace-specific rows appended (won't-turn-on, blows-cold-air, yellow/flickering pilot light →
real carbon-monoxide-risk guidance, short-cycling, startup odor); `water-damage-restoration`'s table
retitled "Restoration Reference: Water, Fire & Smoke Damage Categories" with the original 3 IICRC water
rows relabeled `Water — Category N` for consistency, plus 4 new rows covering the 3 recognized smoke
residue types (dry/wet/protein) and structural fire damage. Both edited directly via
`pluscities_niche_save()` (hand-authored content, not AI-written — same path the Niche Library admin
form itself writes through). **Backfilled immediately, same discipline as every furniture piece this
session**: `niche_table` is a cached `content_json` per block, not re-read live, so the content change
alone wouldn't reach existing pages without an explicit regenerate — ran
`pluscities_regenerate_block()` on all 12 existing `niche_data_table` blocks fleet-wide (not just the
3 previously-mismatched fire/smoke pages — the `ac-repair`/`water-damage-restoration` pages also got a
richer table and needed the same refresh) and bumped `site_rev` on all 6 affected clients. Verified
directly: block #202 (`meade-restoration`'s `fire-damage-restoration` page) now contains all 7 rows
including the 3 new fire/smoke entries, confirmed by reading its `content_json` straight from the DB
after regeneration.

**Still open, flagged not fixed:** `dental-practice` correctly has no climate chart option at all (no
old-system folder exists for it, no climate angle applies). Richer per-city economic research
(`market_blurb`/`top_employers`/`industries`) for City Info's narrative isn't wired to any PlusCities
research topic yet — only 2 of the original prompt's 5 inputs are populated, an accepted v1 tradeoff. A
fleet-wide regeneration to apply a separate city-label prompt fix (the AI writer fed the raw `city_id`
slug, "bedford-tx", instead of "Bedford, TX," fixed at the one shared context-building call site) to
already-generated content was flagged and left to Scott's judgment, not done.

### 2.3b Family consolidation: 6 → 4 (2026-11-26)

A direct review of the 6 families (prompted by Scott noticing `restoration` looked a lot like
`home-trades`, and `professional-services` a lot like `legal`) found the two pairs were different in
kind, not just degree:

- **`home-trades`, `restoration`, `outdoor-cleaning` were true duplication.** A field-by-field diff of
  the raw JSON showed `outdoor-cleaning` was byte-identical to `home-trades` (only `label`/`family_id`
  differed), and `restoration` differed from `home-trades` by exactly two fields:
  `default_radius_minutes` (45 vs 25) and `schema_type_family` (`HomeAndConstructionBusiness` vs
  `LocalBusiness`). The second of those turned out to be dead code — resolved into
  `pluscities_niche_resolved()`'s output but never read by anything that builds real JSON-LD; the actual
  `@type` comes from the niche-level `schema_subtype` field (`includes/pluscities_schema.php:58`), which
  `water-damage-restoration.json` already sets correctly and independently of family. The radius
  difference is a one-number override already supported per-niche. Neither family had a principled
  reason to stay separate, and `outdoor-cleaning` had never had a real niche in it at all. **Folded both
  into `home-trades`.**
- **`legal`/`professional-services` were judged NOT the same kind of duplicate**, despite having an
  identical config today — same conclusion §4 already drew at the raw-data level. Neither has a real
  niche built in it yet, so nothing has ever forced them to diverge. A real law-firm niche (case results,
  practice areas, bar-admission disclaimers) and a real accounting/consulting niche (services offered,
  certifications, fiduciary language) plausibly need genuinely different content once built — unlike
  home-trades/restoration, there's a real business-shape argument for keeping these separate, just not
  yet evidence either way. **Kept as two families**, flagged as untested stubs rather than merged.

**What changed, mechanically:** `PLUSCITIES_FAMILY_IDS` (`includes/pluscities_niche_library.php`)
dropped from 6 entries to 4. `water-damage-restoration.json`'s `family_id` was repointed from
`restoration` to `home-trades` via the real `pluscities_niche_save()` path (not a hand-edited file), with
`radius_minutes_override` set to `45` so its effective behavior doesn't change. The two orphaned family
files were quarantined to `niche_families_deleted/` (hand-rolled, since families have no delete feature
by design — config.php's own comment at the `PLUSCITIES_NICHE_BLUEPRINTS_DELETED_DIR` definition already
states this is a hardcoded-constant change, not a data delete). Verified `pluscities_niche_resolved
('water-damage-restoration')` returns identical `city_blocks`/`service_blocks`/`always_*_blocks` to
before the merge, with only `radius_minutes` unchanged at 45 — zero content or behavior impact on the 3
real clients in this niche (`lonestar-restoration`, `meade-restoration`, `clearwater-restoration-pros`).
See `docs/pluscities-family-niche-blocks.md` for the full family definitions post-consolidation, and
`docs/pluscities-niche-roadmap.md` for the ~50-niche buildout list this review fed into.

### 2.3c Family to Default Blocks: a happy-path selection, not just a pool (shipped 2026-11-26)

`docs/pluscities-family-niche-blocks.md` (§2.3a/§2.3b above) defines what each family's pickable pool
*is*. A separate doc, `docs/pluscities-family-default-blocks.md`, defines what a page should actually
*ship with by default* — a real gap found reviewing home-trades: after the always-on promotions in
§2.3a, home-trades' remaining pickable city pool is exactly 6 items with a pick-cap of 6, meaning no
real choice happens; every page gets the entire remaining pool regardless of what's picked. All 4
families got a reviewed, ranked preference list plus a family×block matrix in that doc (ALWAYS /
DEFAULT / OPTIONAL / EXCLUDED, per block per family — 4 explicit buckets by design, not collapsed to
2, since Always and Default are genuinely different: one can never be swapped out, the other can).

**Now real code, not just a design doc.** Two new family fields, `happy_path_city_blocks[]` /
`happy_path_service_blocks[]` (`includes/pluscities_niche_library.php`), hold each family's DEFAULT
picks; `pluscities_niche_resolved()` passes them through, clipped to that niche's actual resolved
pool (so a niche's own `blocks_off`/`service_blocks_off` denylist can remove a family's happy-path
pick and it simply disappears from the recommendation, no separate bookkeeping). "Optional" and
"Excluded" are never stored — both are derived at display time (`Optional = default − always −
happy_path`, `Excluded = full catalog − default`), so there's nothing extra that can drift out of
sync. The Niche Library admin form (`admin/pluscities_niches.php`/`_niches_save.php`) edits all 4
buckets per family, with real save-time validation (every slug must be a genuine catalog type and a
member of that family's own pool; Always and Default can't overlap) — closing a gap that used to
exist for the free-text pool fields. The Add Page (`admin/pluscities_page_add.php`) and New Client
(`admin/pluscities_clients.php`) pickers render the pool split into a pre-checked "Recommended" group
and an unchecked "Optional" group, via one shared helper
(`pluscities_render_pool_picker()`, `includes/pluscities_block_catalog.php`) so the two pickers can't
drift apart. **Still deliberately deferred**: the deterministic per-city variance picker (reusing the
Safety Toolkit's proven crc32-per-domain mechanism) and any per-niche override of the happy-path list
— neither blocks this from working correctly today. See the "Family to Default Blocks" admin tab for
the full per-family write-up.

### 2.3d `professional-services` family block-fit fix, 2026-11-27

`legal` and `professional-services` were byte-identical since the 2026-11-26 consolidation (§2.3b),
and stayed that way with no niche in either to check the fit against. `insurance-agency` (built
2026-11-26) changed that — reviewing it directly surfaced a real mismatch: `always_service_blocks`
included `common_problems` (no professional-services niche has a natural "common problems" framing
the way a repair trade does), and `always_city_blocks` included `housing_stock`/`climate_data`
unconditionally even though they only genuinely fit a niche like insurance (home/auto risk framing),
not `legal`'s one real niche, `lawyer` (general practice, no reason to always show weather data).
Fixed in `niche_families/professional-services.json` only, through the real Niche Library family-edit
screen: `common_problems` dropped from the pool entirely; `housing_stock`/`climate_data` demoted from
always-on to the optional pool (still pickable per-page, just not forced). `legal` deliberately left
unchanged — nothing has shown ITS config to be a bad fit for `lawyer` yet, this was a targeted fix
against a real observed mismatch, not a blanket re-audit. See the "Family to Niche Blocks" and "Family
to Default Blocks" admin tabs for the full before/after data.

### 2.3e `foundation-repair` niche built; a real gap found in the build process itself, 2026-11-28

The 7th real niche, `home-trades` family, built end to end through the documented process (`docs/
pluscities-building-a-niche-blueprint.md`): blueprint authored via `pluscities_niche_save()`, all 10
services keyword-validated for real against DataForSEO (`foundation repair` alone: 60,500/mo volume,
$57.54 CPC — among the highest-value keyword sets of any niche built so far), resolved shape verified,
then one real client (`cornerstone-foundation-repair`, Coastal Marketing) bulk-built through the real
"Multiple pages" wizard mode — 15 pages, zero manual block picks, 14 published clean on the first
Validate pass, 1 caught a genuine empty `climate_data` block (a transient miss from the bulk-generation
run, same class of issue as other clients have hit) and was fixed by regenerating that one block, not
by overriding the check.

**The real process gap this surfaced**: `image_slots.hero` was declared in the blueprint (pointing at
`niche_default_images/foundation-repair/hero.png`) but the file itself was never actually created.
Nothing in the 4-step build sequence catches this — `pluscities_resolve_image_url()` just returns
`null` when the file doesn't exist, so every page quietly rendered with no hero photo and nothing
flagged it, not the validator, not the bulk job, not page creation. Found only by visually checking a
published page. Audited the other 6 real niches directly — every one of them already has a real file
at its own `image_slots` path, so this was a one-off miss on this niche specifically, not a systemic
gap in the library's actual data. But the *documented process* had no step that would have caught it
either way, so it's now a required step (`docs/pluscities-building-a-niche-blueprint.md`'s sequence,
step 3), with one more thing learned building the replacement photo: an unqualified AI image prompt
("foundation repair technician installing a pier") reproduced a real national competitor's actual
logo/uniform branding/van livery (Groundworks) — strongly associated enough in the model's training
data that it came through unprompted. Regenerated with explicit no-logo/no-brand-name/no-text
constraints; the doc now carries this as a required prompting discipline, not just "generate a photo."

**Also established, not new architecture**: reusing an *existing* WP Builder site as a real PlusCities
client's delivery host, by installing `pluscities-delivery` fresh and pointing the client's own
`domain` field at that site — same pattern `lufkin-insurance.json` used (§2.2), except there the plugin
was already present from a clone; here it had to be installed new. Confirmed this requires updating the
client's `domain` field to match wherever the plugin actually lives, not just installing the plugin —
`domain` drives canonical URLs/schema/redirects (§3.5), independent of the plugin's own API-key-based
auth (§3.5), so a mismatch there would have shipped wrong canonical tags even with the pill and pages
both working. Separately, `wpb_create_site()` (WP Builder, not PlusCities) gained a real `$theme`
parameter — previously hardcoded to `'astra'` — so a second theme (GeneratePress) could be used without
another hardcoded literal; defaults to `'astra'`, zero behavior change for every existing caller.

### 2.3f Block Library — a block-first editing screen, added 2026-11-28

New `admin/pluscities_blocks.php` (`super_admin` only, "Build Tools" nav, next to Niche Library). Same
underlying data as the Niche Library family form's `default_city_blocks`/`default_service_blocks`
fields — this doesn't add a new storage mechanism, it's a second, block-first VIEW onto the exact same
family arrays, built because the only existing way to edit pool membership was a free-text comma-
separated field with no visible catalog next to it. Reads `includes/pluscities_block_catalog.php`
(the same source the agency-facing Add Page/New Client pickers already use) as its row source, so it
can't show a block that doesn't actually exist. One row per block, one checkbox per family; saving
writes the full family record back through `pluscities_family_save()` (never a partial array — that
function deep-merges against blank defaults, not against what's on disk, so a partial submit would
silently blank out unrelated fields like `label`/`compliance_preset`). Unchecking a block also strips
it from that family's `always_city_blocks`/`happy_path_city_blocks` (and the service-side equivalents)
if present, so there's never a stale "always-on" entry pointing at a block no longer in the pool.

**No delete capability, and that's by design, not a gap** (confirmed directly, 2026-11-28 — zero
references to any delete action anywhere in `pluscities_blocks.php`/`_save.php`/the catalog file).
Two different things worth keeping separate: unchecking a family's box is a reversible TOGGLE, not a
delete — no confirmation, no quarantine, because nothing is destroyed, the block still exists for
every other family that still has it checked. Deleting a block *type* from the catalog entirely isn't
possible through this screen at all, deliberately — a block type is defined in real PHP (a catalog
entry plus matching render logic and a `content_json` shape elsewhere in the engine), not an
admin-editable record the way a niche or compliance preset is. You can't create a new block type
through the admin either; both creation and deletion of the TYPE roster require a real code change.
Niche Library's real type-to-confirm delete (niches/presets, with quarantine and in-use checks) isn't
a precedent this screen should follow, since blocks aren't in the same category of thing.

**Deliberately scoped to pool-block MEMBERSHIP only** — not always-on/happy-path ranking, which stays
on Niche Library's own form; changing always-on status is a bigger decision (forces a block onto every
page in the family) than a simple available/not-available toggle, so it wasn't folded in.

**Spine and furniture are shown but not editable here, by explicit decision, not an oversight.** Spine
is trivial (universal, nothing to toggle). Furniture was the real scoping question — it doesn't share
one storage shape the way pool blocks do: Area Map/City Info/Safety Toolkit render unconditionally on
every page regardless of niche; Housing Snapshot and Climate Chart aren't independently toggled at all,
they piggyback on whether the `housing_stock`/`climate_data` POOL blocks are present (so they're
already covered indirectly once those are editable here); Climate Chart has a second layer on top,
`climate_chart_ids[]`, picking which specific chart types. Building one honest checkbox grid across all
three shapes would mean either faking uniformity that doesn't exist, or quietly deciding some of
today's always-on furniture should become optional — a real design decision, not a UI task, left for
whenever there's an actual reason to make one of those pieces niche-optional. (The soil/pier-depth
furniture block discussed in that same conversation has since been built — see §2.3g below — and
turned out to prove the point: it's the first furniture piece gated NARROWER than family-level,
opt-in per NICHE, not something a family-wide checkbox grid could have expressed anyway.)

Verified before shipping: a dry run of the save logic against the real `home-trades` family data
(resubmitting its own current state) round-tripped byte-identical to what's on disk — confirms the
computation can't silently drop or duplicate anything before it's ever pointed at a real write.

### 2.3g Soil & Foundation Snapshot — the 5th furniture piece, and the 1st gated per-niche not per-family, 2026-11-28

Real USDA Soil Data Access (SDA) lookup per city — point in (a city's own lat/lng, already on file),
shrink-swell risk classification out (Low/Moderate/High, the standard NRCS linear-extensibility
bucketing: LEP < 3% / 3-6% / > 6%), rendered as a text/table card right after the Area Map. New module
`admin/infra/lib/soil_data.php` (one module per external service, per CLAUDE.md) — confirmed live
against the same 5 real DFW cities validated earlier in the same research conversation (Highland
Village/Corinth: moderate risk, 42-50% clay, the `Birome-Rayex-Aubrey complex`; Flower Mound: low risk,
8-25% clay, `Gasil fine sandy loam` — real, meaningfully different results ~8 miles apart, not a flat
regional answer).

**No new caching mechanism** — unlike the 4 image-based furniture pieces (which each rasterize an
SVG→webp), this is a handful of real numbers, so it reuses the EXISTING generic dataset cache
(`pluscities_dataset_get()`, §2.1/§3.4, already caching Census ACS and NOAA data by `(city_id,
provider)`) via one new `provider === 'soil_sda'` branch — the whole cache layer is one new `elseif`,
not a new table or new file plumbing.

**Gated per NICHE, not per family** — a real first for this engine's furniture. Every other furniture
piece is either universal (Area Map, City Info, Safety Toolkit) or gated on a POOL BLOCK's membership
(Housing Snapshot ← `housing_stock`, Climate Chart ← `climate_data`), which is itself a family-level
decision. The soil snapshot's new `wants_soil_snapshot` niche field (`pluscities_niche_defaults()`,
same opt-in shape as `climate_chart_ids`) is set directly on ONE niche (`foundation-repair`), with
every other niche — including its own family-mates `hvac`/`water-damage-restoration` under
home-trades — defaulting to `false`. Pure data, no code path checks `niche_id` by name anywhere;
turning it on for a future niche is a one-field change, not a code change — confirmed directly when
Scott asked "is this currently only foundation-repair, just a notation, no coding guardrails" and the
answer, checked against the real code, was yes on both counts.

**Real bug caught live, before it ever reached a page**: `pluscities_niche_resolved()` explicitly
whitelists which niche fields it passes through into its return array (one line per field — it's not a
generic merge). The new `wants_soil_snapshot` field wasn't added to that whitelist at first, so the
resolved niche read it as unset even though the blueprint file genuinely had it set `true` — caught
immediately because the real backfill against real cities failed (`{"ok":false}` for all 3), not
silently. Fixed by adding the one missing line; same class of bug `climate_chart_ids` would have hit if
that field were ever added without updating this same whitelist.

**Real caching gotcha found live, same session**: after fixing the bug above and backfilling, the CSS
for the new section (`includes/pluscities_writer.php`'s `pluscities_page_style_css()`) didn't show up
on the real published page on the first check — not a bug in the CSS itself, but because the WP
Delivery plugin caches fetched page content in a WordPress transient keyed off `site_rev`, and the
`site_rev` bump had happened BEFORE the CSS was written, so the cached copy predated it. A second
`site_rev` bump (content and styling both need one, not just content) resolved it — confirmed the
amber "Moderate" badge on Highland Village's real page and the green "Low" badge on Flower Mound's.

### 2.3h Soil Snapshot sibling-city cross-reference, 2026-11-28

Scott walked the scope question conversationally before any code, same discipline as the Block Library
scoping conversation: the general "link to a related page" capability already exists platform-wide
(the spine `service_area` block), so what was actually missing was narrower — a link that exists
*because the real data says two cities genuinely match*, which only the Soil Snapshot (today's only
furniture piece with real per-city comparable data) can honestly produce. Explicit instruction before
building: "the scope of the block should be kept within the block if possible."

**Built entirely inside `includes/pluscities_soil_snapshot.php`** — the two call sites
(`pluscities_sync.php`, `pluscities_page_styling.php`) only widen by two parameters (`$client`,
`$service_key`) they already had in scope; no comparison logic lives outside this one file. New
`pluscities_soil_snapshot_sibling_match($client, $city_id, $service_key)`: pure local comparison
against already-cached `datasets` rows (no new fetch, no new cache, no network call) — walks the
client's other `target_cities`, compares each sibling's cached `mukey` (the exact SSURGO map-unit key,
not a fuzzy name match) against the current city's, and only returns a match if that sibling ALSO has
a real `live` row in the `pages` table for the same `service_key` — a soil match with nothing live to
link to renders nothing, same graceful no-op as every other furniture piece's missing-data case.

`pluscities_dataset_get()`'s `soil_sda` branch now also persists the real `mukey` it was already
computing but previously discarding — the 3 already-cached cities were force-refetched to backfill it.
Verified live against the exact real-world case this whole soil-research thread started with: Highland
Village and Corinth share the identical real map unit (confirmed back when this was still live SDA
research, before any niche existed) and now genuinely cross-link to each other's real published pages;
Flower Mound's genuinely different soil correctly shows no link at all.

### 2.3i Climate Chart niche-slug table gap found live on `foundation-repair`, fixed + backfilled;
a broader audit for the same failure shape, 2026-11-29

Comparing a real live `foundation-repair` page
(`https://demo-foundationrepairco.q111.xyz/service-area/trophy-club-tx/foundation-repair/`, client
`test3`) against a real competitor page turned up zero rendered chart images anywhere on the page,
despite `foundation-repair`'s blueprint (built 2026-11-28, §2.3e) correctly listing all 6
`climate_chart_ids` (`rainfall_vs_average`, `avg_temp_monthly`, `freeze_days`, `wet_days`,
`heavy_rain_days`, `flood_decades`). Root cause: `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS`
(`includes/pluscities_climate_chart.php`) is a SECOND, separate hardcoded table mapping each niche_id
to the old system's legacy chart-generator folder name — only 2 entries existed
(`water-damage-restoration` → `water-restoration`, `hvac` → `appliance-repair`), and `foundation-repair`
was never added when the niche was built the day before. `pluscities_ensure_climate_chart()` checks
this table first and silently returns when the niche_id isn't in it — no error, nothing logged, just
zero chart images generated for any `foundation-repair` city, ever, until someone looks at a live page.

**Fixed** by adding `'foundation-repair' => 'water-restoration'` — foundation movement is driven by the
same soil-moisture/rainfall cycles (clay shrink-swell) water-restoration's chart set already models,
and all 6 of foundation-repair's configured chart_ids already have real definitions in
`plugins/image-data-chart/niches/water-restoration/`, so this reuses existing chart math/captions
rather than needing anything new — same reasoning the pre-existing `hvac → appliance-repair` mapping
already used. Then ran `pluscities_ensure_climate_chart()` for both of `test3`'s real cities
(`trophy-club-tx`, `westlake-tx`) to backfill — all 6 chart types generated and cached for both — and
bumped `test3`'s `site_rev` so the delivery plugin picks up the change (same bump every content-
changing action in this codebase already does, §3.5f).

**This is now a required step in `docs/pluscities-building-a-niche-blueprint.md`'s build sequence**
(new step 4) — there is no generic/fallback chart path; a niche with any `climate_chart_ids` has to be
mapped to one of the 4 existing legacy folders (`water-restoration`, `appliance-repair`,
`mold-remediation`, `pest`) by hand, and nothing in the Niche Blueprints admin form surfaces this
second table at all.

**A broader read-only audit then looked for other hardcoded per-niche lookup tables with this same
failure shape** (a blueprint field says a niche wants something, a SEPARATE PHP table also has to know
the niche_id, and a missing entry fails silently) — 4 findings:

1. **The real root-cause pattern isn't this one table — it's `pluscities_niche_resolved()`
   (§2.3/§2.3c) itself**, which has its own hand-maintained whitelist of which blueprint fields get
   passed through to callers at all. This exact shape already bit once before, with
   `wants_soil_snapshot` (§2.3g) silently not passing through until the function was patched. Currently
   in sync for all 4 real niches with live clients (`water-damage-restoration`, `hvac`,
   `foundation-repair`, `dental-practice`) — nothing broken today — but it means the next new blueprint
   field anyone adds (a 6th furniture piece, another `*_ids[]` list) will silently vanish for every
   niche unless this whitelist is remembered too. A standing process risk, not a bug — see §5.5.
2. **`dental-practice` has the identical gap** in `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS` — also simply
   not in the table. Currently 100% harmless: `dental-practice`'s blueprint has `climate_chart_ids: []`
   (empty), so the code path short-circuits before ever reaching the missing lookup. Asked directly
   whether to add a pre-emptive entry anyway — explicit answer: no, "dental is not a focus right now…
   let's leave it alone." A deliberate decision, not an oversight — see §5.5.
3. **PlusCities' own marketing site** (`includes/wp_builder_profiles/pluscities.php`, the "Industries"
   page builder) has no card/example for `foundation-repair` at all, and its "dental" entry's slug has
   already drifted from the real product `niche_id` (`dental-practice`). Lower priority — marketing
   copy, not a functional break — not yet decided or actioned; see §5.5.
4. **One more hit, confirmed dead code, not a real gap**: `admin/infra/lib/research.php`'s
   `INFRA_RESEARCH_NATIONAL_BRANDS_BY_NICHE` has the same per-niche-table shape but zero callers
   anywhere — it belongs to the old retired Site Factory/LPC system, not PlusCities. Noted here only so
   nobody re-discovers it and re-investigates a dead end.

### 2.3j Driver-authoritative blocks + page recipe, `foundation-repair` only, 2026-11-29

A real architecture change, not a bugfix: `services[]` entries can now carry a real `drivers[]` list
(`[{key, angle}]`, order significant), a `dual_visual` bool, and a `main` bool (exactly one per niche,
enforced at save time). For any service with a non-empty `drivers[]`, this REPLACES free-pick/happy-path
city-block selection — the resolver (`pluscities_resolve_page_drivers()`,
`includes/pluscities_lifecycle.php`) walks the list in order, checks each driver against a new shared
driver library (`includes/pluscities_driver_library.php`: driver key → block type → real data source →
optional furniture visual), includes only the block types with real data for that city, and requires
≥3 qualifying before the page is created at all — below that, `pluscities_create_page()` refuses outright
(no row written), surfaced in the bulk CLI as a real `'skipped'` status (distinct from `'failed'`, not
counted against the run's exit code) and in the Add Page screen as a live read-only qualify/skip summary
(`admin/pluscities_resolve_drivers_ajax.php`, new). A service with an EMPTY `drivers[]` — every real
niche except `foundation-repair`, and 7 of `foundation-repair`'s own 10 services — gets
`legacy=true` from the resolver and is completely unaffected; this is opt-in per SERVICE, not per niche.
Full design: `docs/pluscities-niche-to-page-architecture.md`.

**What else is new, all gated behind the same `legacy` check:**
- A new real block type, `soils_geology` (dataset-backed `'automatic'` classification, same pattern as
  `housing_stock`, added to `home-trades`' pool — see §2.3a's table, now 10 city types not 9).
- Which single furniture chart renders now follows the resolved driver list (first qualifying driver
  with a non-null `visual`, or first two if `dual_visual`) instead of each chart type gating
  independently — a page could previously show the housing chart AND climate chart AND soil snapshot
  simultaneously; a drivers-equipped page now shows at most 1 (or 2). One new shared function,
  `pluscities_render_page_visuals()`, called identically by `admin/pluscities_sync.php` (production) and
  `admin/pluscities_page_styling.php` (admin preview) — previously each hardcoded its own 3 independent
  conditions. For `legacy` services this falls back to the exact old independent-gating behavior,
  confirmed byte-identical by direct diff.
- Always-on blocks (`always_city_blocks`/`always_service_blocks`) now degrade gracefully for a
  drivers-equipped page — a block with no real data for that city is skipped for that one page, same
  best-effort spirit every furniture piece already uses — and a SECONDARY (non-`main`) service's
  always-on lists are further trimmed to just the single highest-priority surviving entry from each
  (family-authored list order, filtered for real data first), freeing real budget for the service's own
  picks. `main` services keep the full always-on list, data-filtered only.
- A block-count cap (page recipe: main ≤12, secondary ≤10 total blocks, 4 spine always fixed) trims the
  service-pool side only, via `pluscities_cap_service_block_picks()`, ranked by the family's existing
  `happy_path_service_blocks` order.
- A new validator check, `word_count` (§3.3), fails a drivers-equipped page below ~70% of its target
  (main ~1,000, secondary ~700 words) — `legacy` pages always pass, untouched.
- The per-service `angle` (a one-sentence framing hint, required whenever 2+ services in one niche
  share a driver) threads into the writer prompt via `$context['angle']` — confirmed live with a visible
  before/after content shift on a real regenerated block.
- **Bundled fix, same pass**: `pluscities_regenerate_block()`'s fact-topic lookup for `hoa_rules`/
  `seasonal_guide` (previously the block's own type name, wrong for both — see §4's "known specific
  bugs") now resolves the real topic (`hoa`/`seasons`) via the driver library's reverse index, generalized
  rather than the old block-specific override map. Confirmed live on a real production client
  (`elite-air-hvac`): a real, previously-unreachable `hoa`-topic fact card is now found and cited
  correctly. This fix is NOT gated on `legacy` — it's a correctness fix that applies to any niche using
  these 2 block types, not new driver-equipped behavior.
- **Also fixed in the same pass, found live**: `pluscities_niche_resolved()`'s hand-picked return array
  (the exact mechanism §2.3i §1 above flagged as a standing risk) was replaced with a spread-then-
  override — the raw blueprint now passes through automatically, computed fields layered on top with
  identical keys. Confirmed byte-identical for all 7 real niches' previously-exposed keys. This closes
  the standing risk §2.3i documented, not just for this feature's own new fields.
- **One real bug found and fixed during live verification**: pool-membership validation in
  `pluscities_create_page()` was rejecting a driver-resolved pick that's always-on for the family (e.g.
  `house-age` → `housing_stock`, always-on for `home-trades`, therefore NOT in the pickable pool by
  design) — fixed by only running that validation for a `legacy` service; a drivers-equipped service's
  picks come from the resolver itself and are correct by construction.

**Scope, explicit**: `foundation-repair` only, 3 of its 10 services given real drivers as the proving
walkthrough (`foundation-repair` as `main`, `foundation-inspection`, `french-drain-installation`).
Verified live end to end on real clients (`test3`, `elite-air-hvac`) — real success (new page, correct
blocks, real generated content), real refusal (zero DB rows), real bulk run (`ok`/`skipped`/`ok` with
correct exit code), real regression checks (legacy/non-adopting niches byte-identical). All test
artifacts created during verification were cleaned up afterward. New Platform Information tab, **Niche
to Page Architecture**, renders the full design doc.

**Follow-up, same day**: the existing **Niche Information** screen (`pluscities_niche_info.php`, §5.2)
was found to have no visibility into any of the above — still showing only the old family-level
Always/Default/Optional composition with no mention of which services now override it with a real
`drivers[]` list. Closed by adding a per-service driver/angle/main/dual_visual section, verified against
the real `foundation-repair` data before writing any HTML (3 driver-equipped services, 7 legacy, all 9
real driver entries' block/visual mappings confirmed correct).

**Second follow-up, same day**: per-service photos, an explicit per-service diagram choice, and a real
build checklist — `docs/pluscities-niche-to-page-architecture.md`'s own follow-up section has the full
detail. In brief: `services[].photo` (one optional photo per service, a drop-zone UI in the Niche
Library scoped down from Pic Drop's full system — no real/AI pairing or propagation, nothing to
propagate for a single self-contained service photo); `services[].chosen_visual_drivers` (dropdown-
picked explicit chart choice, degrades gracefully to implicit order when the chosen driver has no real
data for a city); and `pluscities_niche_build_checklist()`, a live 9-item checklist shown in the Niche
Library for every real niche, which immediately surfaced a genuine, previously-unknown finding: **HVAC's
services have never had their keywords validated**.

**Third follow-up, same day**: `foundation-repair` fully finished — all 10 services now have a real,
individually-inspected AI-generated photo and a deliberately reviewed diagram choice (not just the 3
driver-equipped ones). Hero `alt` text checked and confirmed to already include service + city, varying
per page (reuses the existing deterministic hero-heading string, §3.7) — no change needed. Per-service
photos and diagram-choice review then promoted from a soft "never fails" tracker to a real hard
requirement in the Build Checklist (driver *adoption* itself stays optional) — `foundation-repair` is now
9 of 9 pass; `hvac` correctly shows a hard fail on missing photos regardless of its own driver adoption.

### 2.3k Automatic research-backed fact discovery — BUILT, PRODUCTION-TESTED, REVERTED same day, 2026-11-29

Built to close a real gap (`pluscities_research_run()` had zero callers anywhere, so no research-type
driver could ever get real data without a hand-written fact card) — then reverted the same day after a
second real bulk build (`test6`, 10 pages) showed it averaging ~85 seconds/page, each missing topic
blocking that page on a live web search + fetch + AI citation call. Ties page-build speed to live search
reliability, which isn't acceptable. Fully removed: the SERP source finder, the auto-research
orchestrator, the `pending` fact-card status and its validator/approval plumbing, the Research Catalog
admin screen, the niche-checklist item. `pluscities_driver_has_real_data()`'s research branch is back to
a plain `pluscities_fact_card_get_active()` check, same as before any of this existed. **What was kept,
and is the actual fix**: dropping the `≥3 qualifying drivers` hard refusal in `pluscities_create_page()`
— a page now builds with whatever real local-data drivers qualify instead of being thrown away outright,
with the shortfall shown only as an informational note. Confirmed in production on two bulk builds after
the revert (`test6`, `test7`) — back to ~20 sec/page, pages no longer vanish for falling short. Full
account, including the 3 real bugs found along the way before reverting: `docs/pluscities-niche-to-page-
architecture.md`'s research-automation addendum.

### 2.3l Secondary keywords wired into the writer, and per-niche City Size Tiers added, 2026-12-20/21

Two related additions, both grown out of polishing `septic-services` toward sell-ready
and then generalized platform-wide, not niche-specific hacks.

**Secondary keywords** (`services[].secondary_keywords`) existed as a stored field since
the original niche-blueprint schema but had zero callers — nothing read it. Now wired
into every AI-writer function (`pluscities_write_editable_block()`,
`pluscities_write_items_block()`, `pluscities_write_faq_block()`, all in
`includes/pluscities_writer.php`) via one shared prompt fragment,
`pluscities_keyword_focus_instruction()`: the service's `primary_keyword` is stated as
the section's required central subject; any `secondary_keywords` may be mentioned
naturally but are explicitly told never to compete with or dilute that focus. Verified
live both with real secondary keywords present (a generated page naturally worked in a
secondary term once, without displacing the primary keyword) and with none set (a
control case on a real, unrelated HVAC page — primary keyword stayed the sole focus,
unchanged behavior). The Niche Library screen (`admin/pluscities_niches.php`) gained a
dedicated per-service field for this, plus a dedicated primary-keyword field separate
from the bulk add/remove-services textarea — editing a keyword there now automatically
clears that service's old validated score (it was measured against the previous
wording), rather than silently leaving a stale score attached to new text.

**City Size Tiers** — new niche fields `city_tier_small_max`/`city_tier_large_min`
(population cutoffs) and `city_tier_small_services[]`/`city_tier_medium_services[]`
(explicit per-tier service picklists; Large always means every service). Both null by
default — tiering is opt-in per niche, not a platform-wide behavior change. Consumed by
`pluscities_city_tier_default_services()` (`includes/pluscities_niche_library.php`),
which both the single-client Add Page screen and the New Client Wizard's bulk city×
service grid call to decide what's pre-checked for a given city, based on its real
population — still fully overridable by hand, this only changes the starting default.
A city with no population on file defaults to Small (explicit decision — favors
building fewer pages over silently over-building). Configured with real population data
(not guessed round numbers) for 6 niches as of this writing: `septic-services`,
`water-damage-restoration`, `med-spa`, `lawyer`, `foundation-repair`, `hvac`. Left
unconfigured for `dental-practice`/`insurance-agency` — no real deployed clients yet to
ground a threshold in.

**Picker-screen previews, same two days** — both screens now also show, per service: a
thumbnail of the REAL resolved photo (same priority chain the page itself renders with —
`pluscities_resolve_service_image_url()` then `pluscities_resolve_image_url()`'s
niche-wide `hero` fallback), the primary keyword as plain text, a "Main" badge on the
niche's flagship service, and — per city — the computed tier and why, plus a visual
marker on any checkbox manually changed away from its tier default. All four are
preview-only; none add editing capability to the picker screen itself. Deliberate,
stated design rule behind this: a niche-wide or client-wide setting (a keyword, a
niche-level photo) already has exactly one real screen that controls it (Niche Library,
or the client's own Photos screen) — adding a second editable copy on the picker screen
would fragment "where do I actually fix this" rather than clarify it. Real gap surfaced
while building the photo preview, not fixed: there is no per-client PER-SERVICE photo
override anywhere in this admin today — only a niche-wide client override exists.

### 2.4 Block `content_json` shapes, by classification

**`editable`** (AI-written, fact-grounded) — real `overview` example:
```json
{"heading":"Professional AC Repair in Frisco, TX",
 "body":"...with 12 years of experience and an HVAC Contractor license TACLB123456C (TX)..."}
```
Client facts (license, phone) appear as plain prose; only externally-sourced claims get `[[fact_id]]`
tags, stripped only at render time, never at write time — one render function
(`pluscities_render_block()`) does the stripping, shared by publish and preview, so that rule lives in
exactly one place.

**`automatic`, no AI call** — real `service_area` example (pure template fill):
```json
{"drive_minutes":12,"hub_address":"412 Main St, Frisco, TX 75034",
 "main_service_url":"https://eliteairhvac.com/ac-repair/",
 "other_services_this_city":[{"label":"furnace-repair","url":"/service-area/frisco-tx/furnace-repair/"}],
 "service_area_url":"/service-area/"}
```

**`automatic`, dataset-templated** — real `housing_stock` example (one non-specific AI sentence + raw
numbers, model never touches the actual values):
```json
{"intro":"<one AI-written general sentence, no numbers>",
 "dataset_values":{"income_median":146158,"home_value_median":595400,"year_built_median":2009,"homeownership_pct":66.5}}
```

**`client-supplied`** — `reviews_from_city`'s content is the client's own `reviews_by_city[city_id]`
array, copied straight through, `origin='client'`, never touching the AI writer at all.

## 3. Business logic / lifecycle

### 3.1 The state machine (see §2.1's callout for the real example)

`status`: `draft → approved → live → unpublished`, one-way ratchet.

`approval_stage`: real as of 2026-11-24, replacing the old schema-reserved-but-dead
`pending_platform_review`/`pending_agency_review` concept (see §4) with a simpler, actually-working model —
**two independent, optional gates, both off by default:**
- **Agency-level** (`agency.requires_approval_gate` — the switch already existed on `admin/settings.php`
  but was dead code until 2026-11-24, nothing read it). When on, `pluscities_approve_page()` refuses an
  `agency_editor` actor — only Agency Admin/Platform Admin can approve. Same shape as the pre-existing
  `editor_can_publish` gate on publish.
- **Client-level** (`client.requires_client_approval`, per client not per agency). When on, approving a
  page sets `approval_stage = 'pending_client_review'` instead of `'approved'` directly.
  `pluscities_publish_page()` already refuses anything that isn't the literal string `'approved'`, so this
  blocks publish automatically — no change needed there. The client approves their own way, via the new
  `pluscities_client_approve_page()` (the one write action on the otherwise-read-only End Client portal,
  `admin/client_portal_page.php`), which moves `approval_stage` the rest of the way to `'approved'`.

With both gates off (the default), behavior is unchanged from before: one approve call sets
`approval_stage = 'approved'` directly. Reset to `'none'` by `pluscities_touch_page()` on every
edit/regenerate/swap/rollback, same as always — editing an already-reviewed page re-requires both gates
again, regardless of how many times it cleared them before.

### 3.2 Lifecycle functions — `includes/pluscities_lifecycle.php`

| Function | Does | Touches | Guards |
|---|---|---|---|
| `pluscities_validate_block_picks()` | Whitelists+caps a caller's city/service block picks against the niche's real pools (silently drops invalid, caps 6 city/4 service) | nothing (pure helper) | — |
| `pluscities_create_page()` | Inserts the page row + spine blocks (hero/overview first, faq/service_area last by design) + chosen city/service blocks, then regenerates every block | `pages`, `blocks` | Rejects picks not in the niche's real pool (returns a named error, doesn't silently drop like the validator helper above) |
| `pluscities_regenerate_block()` | Re-writes one block's content via the writer, dispatched by classification | `blocks` | Fails if locked; fails if `client-supplied`. **Added 2026-11-27**: for `hero` specifically, the AI-written heading is overwritten afterward with a deterministic `{primary_keyword} in {city_label}` (title-cased via `pluscities_title_case()`) — see §3.7 |
| `pluscities_swap_block()` | Changes a block's type within its own pool | `blocks` | **Pool-membership validation added 2026-11-22** — previously had none at all despite a doc comment claiming it did |
| `pluscities_set_block_lock()` | Toggles `blocks.locked` | `blocks` | **None** — no existence check, thinnest function in the file |
| `pluscities_edit_block()` | Human edit; auto-locks, sets `origin='edited'`, `client_grounded=1` unconditionally | `blocks` | — |
| `pluscities_touch_page()` | Recomputes `draft_hash`, resets `approval_stage='none'`, **re-runs the validator (added 2026-11-29)** | `pages` | The *only* place `draft_hash` is ever written — called by every mutation below it in this table, so a page's validation can no longer go stale between an edit and an Approve click (see §3.2b) |
| `pluscities_approve_page()` | `draft→approved`, or `draft→pending_client_review` if the client's gate is on (never regresses a live page) | `pages` | Validation must be current (`hash_checked_against` must match `draft_hash` — structurally guaranteed by `touch_page()` above since 2026-11-29, not something the caller has to remember to re-run); all validator checks must pass-or-be-overridden; refuses an `agency_editor` actor if `agency.requires_approval_gate` is on (added 2026-11-24) |
| `pluscities_client_approve_page()` | `pending_client_review→approved` | `pages` | Added 2026-11-24. Re-checks both `client_id` match and that the page is actually `pending_client_review` server-side — doesn't trust the portal UI's button visibility as the real guard |
| `pluscities_publish_page()` | Snapshots `blocks` into `revisions`, sets `live_revision_id`, `status='live'`, bumps client `site_rev` | `pages`, `revisions`, client JSON | Requires `approval_stage='approved'` exactly (so `pending_client_review` blocks it automatically — no separate check added); an `agency_editor` additionally needs the agency's `editor_can_publish` flag — enforced **inside this function**, not just the UI; **refuses publish for every role, including `super_admin`, if the client's `site_suspended` is set (added 2026-11-24)** — a platform-level suspension can't be routed around mid-incident by anyone, not even the admin who could lift it |
| `pluscities_set_block_lock()` loop (no dedicated function) | "Lock All"/"Unlock All" on a page, added 2026-11-24 | `blocks` | Convenience wrapper in `admin/pluscities_page_save.php`'s `lock_all`/`unlock_all` actions — loops the same `pluscities_set_block_lock()` above over every block on a page, not new locking architecture |
| `pluscities_rollback_page()` | Restores an old revision's blocks into the live table | `blocks` | Then re-enters draft via `touch_page()` — **never an instant revert**; must go through Validate→Approve→Publish again, "not even through history" |
| `pluscities_unpublish_page()` | `*→unpublished`, bumps `site_rev` | `pages`, client JSON | Returns bool (inconsistent with the `{ok,msg}` shape everything else uses) |

### 3.2a Bulk page creation — a detached background job (added 2026-11-26)

The New Client wizard's "Multiple pages" mode: pick several cities + several services at once
(`admin/pluscities_clients.php`), every resulting page uses its service's family happy-path blocks
automatically (§2.3c) — no per-combo block picker, keeps the bulk path simple. Runs as a real detached
CLI job, not inline in the HTTP request, since each combo is a full `pluscities_create_page()` call
(real AI generation + furniture) and a batch can take minutes.

Reuses the multisite fleet's own proven background-job mechanism (`includes/multisite/batch.php`:
`ms_launch_job_now()`, `ms_detach_prefix()`, `ms_with_launch_lock()`, `ms_active_run()`, `ms_pid_alive()`)
rather than rebuilding a second detach/liveness system — confirmed fully generic (no multisite-specific
coupling) before reusing it. That mechanism already solved the hard bugs this needed solved too: a
`systemd-run --user --scope` detach so an `apache2.service` restart's cgroup `KillMode=control-group`
can't SIGKILL the job mid-run, and comparing `/proc/$pid/stat`'s start-time (not just PID existence) so
a reused PID never misreads as "still our job."

| Piece | File | Role |
|---|---|---|
| `pluscities_bulk_create_pages_launch()` | `includes/pluscities_lifecycle.php` | Launches the detached worker, one job at a time per client (`ms_with_launch_lock()`-guarded). **Gained an optional `$excluded_combos` param 2026-12-05** (Block Library redesign step 6) — "city_id\|service_key" pairs to skip, passed through as `--exclude=` |
| `pluscities_bulk_job_status()` | `includes/pluscities_lifecycle.php` | Liveness-corrected status read (`ms_read_run()` downgrades a dead `running` to `stale`) |
| `pluscities_bulk_pages_cli.php` | `includes/` | The detached worker — loops city×service combos, calls `pluscities_create_page()` once per combo, writes its own run-status JSON **after every single combo**, not just at the end, so a multi-minute run shows live progress throughout; also registers each new city on the client's own `target_cities[]`, same as `pluscities_page_add_save.php` already does for one page. **2026-12-05**: `--exclude=` combos are recorded with status `skipped` (never attempted, not a build error) instead of being built |
| `pluscities_bulk_progress.php` / `_status.php` | `admin/` | Polling progress screen + its thin JSON endpoint |
| `PLUSCITIES_BULK_RUNS_DIR` | `config.php` | One subfolder per client for run-status JSON + raw job logs — gitignored, ephemeral |

**Known gap, not yet built:** the "Multiple pages" mode's only UI entry point is the New Client wizard
(brand-new clients only) — there's no bulk-add-pages action for an *already-existing* client. Found
2026-11-26 trying to rebuild a real client's pages with it; worked around by calling
`pluscities_bulk_create_pages_launch()` directly, same function the wizard calls, just with no button
for it yet on an existing client's own screens.

**Proven live, not just unit-tested**: used to rebuild `meade-restoration`'s pages from scratch (2
cities × 2 services), then every one of those 4 pages was carried through `pluscities_run_validator()`
(all passed clean) → `pluscities_approve_page()` → `pluscities_publish_page()` → confirmed genuinely
live on `meaderestoration.com`, a real external production WordPress site running the real delivery
plugin (not the local `test-wordpress` QA fixture) — screenshotted directly, real theme/nav/branding,
real furniture (Housing Snapshot, Local Housing Stock) alongside the happy-path content blocks.

### 3.2b The validation-stale trap, closed at its root (fixed 2026-11-29)

`pluscities_create_page()` never called the validator — it left a new page's `validation_json` as
`NULL`. `pluscities_approve_page()`'s guard (`hash_checked_against !== draft_hash`) is therefore
always true for a brand-new page, so **every single client's very first Approve click failed** with
"Validation is stale — re-run it before approving," even though nothing had ever actually run.
Confirmed 100%-reproducible, hit independently by two different people in the same session (Scott,
through the real panel; this doc's author, scripting the same lifecycle calls directly) before being
traced to the real cause rather than patched around.

Fixed at the single real choke point instead of at every call site: `pluscities_touch_page()` (§3.2's
table) now calls `pluscities_run_validator($page_id)` immediately after recomputing `draft_hash`.
Since `touch_page()` is the *only* place `draft_hash` is ever written (confirmed by grep before
relying on it), and every mutation in §3.2's table already calls it, a page's validation can no longer
drift out of sync with its own content under any code path — not just the creation path this bug was
first found on. The "Validate" button (`admin/pluscities_page_save.php`'s `validate` action) still
exists for an explicit manual re-check but is no longer load-bearing for Approve to ever succeed.

Verified live: re-ran `touch_page()` against a real draft page and confirmed `hash_checked_against`
now matches `draft_hash` immediately; then pushed 4 real pages through
approve→client-approve→publish with zero validation errors (previously would have failed on step 1).

### 3.2c Bulk job progress visibility — Client/Agency Overview banners (added 2026-11-29)

The bulk job's own progress screen (`admin/pluscities_bulk_progress.php`) was only ever reachable via
the one-time redirect right after submitting the wizard — leaving that screen before bookmarking its
URL left no way back in anywhere in the panel, even though the detached job itself (§3.2a) kept
running fine regardless.

`pluscities_active_bulk_run(string $client_id): ?array` (`includes/pluscities_lifecycle.php`) finds a
client's own currently-running job by scanning its runs dir directly — no `run_id` needed in advance,
unlike `pluscities_bulk_job_status()`. `admin/pluscities_client_overview.php` shows a
"Building pages in background — {business_name}: X of Y done" banner with a link to the real progress
screen whenever one is active, no banner otherwise.

`pluscities_active_bulk_runs_for_agency(string $agency_id): array` extends this agency-wide — more
than one of an agency's clients really can have a bulk job running at once (nothing serializes
different clients' jobs against each other, only same-client runs are locked one-at-a-time via
`ms_with_launch_lock()`), so `admin/agency_overview.php` renders one banner per active run, not just
one. Built against the real `PLUSCITIES_CLIENTS_DIR` data model — found along the way that
`agency_overview.php`'s pre-existing `$clientCount` still reads `lpc_list_clients()`/`lpc_load_client()`
(the OLD retired LPC client tree, `CLIENTS_DIR`), not PlusCities clients at all — a real, pre-existing
staleness, **not fixed in this pass** (out of scope for what was asked; noted in §5.5).

### 3.3 The validator — `includes/pluscities_validator.php`

Entry point `pluscities_run_validator($page_id)` runs all built checks every time, writes the combined
result to `pages.validation_json` keyed against the page's *current* `draft_hash`.

**14 built checks:** unsupported_claim, uniqueness (shingle-Jaccard vs. this client's other pages for the
same service, ≥50% overlap fails), service_radius, wrong_city, client_facts, banned_phrases (niche preset
= never overridable, client's own list = overridable — the flag is per-result, not per-check-name),
invented_prices, invented_reviews, quotes, stale_facts, cannibalization, faq, items (corrected
2026-11-26 — this doc had said 12 and missed `items`, found while verifying all 4 pages from the first
real bulk-created batch pass validation cleanly, see §3.2a), and **`word_count`** (added 2026-11-29,
§2.3j — the page-recipe word-count floor; only engages for a drivers-equipped service, always passes a
`legacy` one).

**`invented_prices` had a real false-fail bug, fixed 2026-11-29**: it compared a bare dollar token
extracted from generated content (e.g. `$150`) against the client's whole typed Price Ranges string
(`"AC Repair: $150-$400"`) as an *exact string match* — `"$150" !== "AC Repair: $150-$400"`, so any
price the client actually supplied always failed as "invented." Fixed by extracting the real dollar
tokens from each stored range with the same pattern checked against content, before comparing.
Business Info's Price Ranges field was also changed from one comma-separated line to one range per
line in the same pass, independent of this bug — a range containing its own comma
(`"Water Heater, Tank: $800-$1200"`) was silently mis-splitting against the field's own delimiter.

**2 deferred, not built:** block-mix ratio check, Sources check (spec's own "small, deferred per design
rule #1" tier).

**Hard exceptions (never overridable by anyone):** `unsupported_claim, invented_prices,
invented_reviews, wrong_city, client_facts, quotes`.

**Override mechanism** (`pluscities_override_validator_check()`): Agency Admin or Platform Owner only,
requires a typed reason, refused for hard exceptions or an already-passing check, writes to `overrides`
keyed to the exact `draft_hash` (see §2.1) — any further edit silently un-applies it, no revoke step.

### 3.4 Content generation — three real inputs, not one pipeline

- **Fact cards**: one hand-picked real source URL per topic (government/official site), fetched,
  stripped, one Claude call extracts a single factual claim with a verbatim ≤15-word quote check and a
  per-topic expiry window. Shared across every client/city in that scope ("research once, reuse
  everywhere").
- **Datasets**: flat provider values, no citation, no AI call at all. Only `census_acs` is wired (Phase 1).
- **Client facts**: stated plainly in the prompt (business name, phone, license, years in business),
  never bracket-tagged since they're not externally-sourced claims.

**4 concrete generation strategies, by block type:**
1. Hero/Overview — pure AI prose, grounded *only* in client-profile facts, zero fact cards.
2. FAQ — AI Q&A, required to ground at least one answer in a real city-scoped fact card.
3. Niche data table — **not AI-written at all**: the niche blueprint's own hand-authored table, identical
   across every client/city in that niche.
4. Housing stock — hybrid: real Census numbers templated in, with one short non-specific AI sentence
   wrapped around them; the model never touches the actual data values.

### 3.5 Sync/delivery contract

`admin/pluscities_sync.php` ↔ `wp-plugin/pluscities-delivery/pluscities-delivery.php`.

Auth: `Authorization: Bearer <key>` header, matched by iterating `pluscities_clients/*.json` against a
per-client secret file (matched by client_id, not by scanning key content — avoids a collision
authenticating as the wrong client).

- **`action=manifest&site_rev=N`** → `{site_rev, changed_pages:[{page_id,revision,url}], live_page_ids:[...],
  cancelled, cache_ttl_seconds, pill_enabled, pill_text, base_path}`. Phase 1 simplification: "changed since
  N" just means "is `client.site_rev` > N" — if so, returns **every** currently-live page, not a true
  per-page diff (Phase 2 item). `cache_ttl_seconds` and `cancelled`/`redirect_to` added 2026-11-24 — see
  §3.6. `pill_enabled`/`pill_text`/`base_path` added 2026-11-27 — see §3.5b — sent on **every** manifest
  response regardless of whether `site_rev` advanced (the plugin persists them unconditionally, not gated
  on the `site_rev` check below), so a pill edit takes effect immediately rather than waiting for the next
  unrelated content change.
- **Health check-in, added 2026-11-24**: the plugin appends `plugin_version`, `theme`, `seo_plugin` as GET
  params on every manifest request (its own `PLUSCITIES_DELIVERY_VERSION` constant, `wp_get_theme()`'s
  name, and the already-detected SEO plugin reused from the sitemap-registration logic below). The server
  merges these plus a real `last_seen_at` onto the client JSON — but **only writes to disk when something
  changed or an hour has passed**, since this request fires on every single front-end page view (via
  `template_redirect` below), not a slow poll; writing on every hit would be wasteful disk I/O for no
  benefit. Surfaced on `admin/pluscities_clients.php` as a line: plugin version, theme, SEO plugin, last
  synced (or "Plugin never synced yet").
- **`action=page&page_id=X`** → `{html, style, head}`, fully server-rendered (breadcrumbs + blocks, CTA
  band injected before FAQ, trust bar injected after hero — fixed positions, not a rhythm engine).
- **`action=hub`** → the client-level aggregate listing page (every live page grouped by city), smaller
  dedicated stylesheet, "coming soon" state if zero live pages.

Plugin side (`pluscities_delivery_sync_if_needed()`): triggered at request time on `template_redirect`
(not WP-cron — a Phase 1 simplification, same contract either way). Compares
`pluscities_site_rev_seen` against the manifest's `site_rev`; if behind, fetches each changed page + the
hub, caches each as a transient keyed to `cache_ttl_seconds` from the manifest (**no longer a no-expiry
transient as of 2026-11-24** — see §3.6 for why; defaults to `0`/forever only if an old-format manifest
response omits the field). A URL miss (never synced, or expired) 404s. **Invalidation is entirely
`client.site_rev`-driven** for normal unpublish — there's no invalidation finer than "whole client" today —
plus the separate cancellation-driven wipe described in §3.6.

Plugin is currently `0.3.0` (`PLUSCITIES_DELIVERY_VERSION` constant). `wp-plugin/pluscities-delivery/uninstall.php`
(added 2026-11-24) is the WordPress-standard file that runs automatically, and only, when a user deletes the
plugin from the Plugins screen (never on deactivate) — deletes every option the plugin created plus the
dynamic `pluscities_page_url_*` options and their matching transients, verified live against a loaded WP
test install.

### 3.5a Page URL slugs — configurable patterns, added 2026-11-27

Before this date, a page's URL was hardcoded: `{url_base_path}/{city_id}/{service_key}/`, built once in
`pluscities_create_page()` (`includes/pluscities_lifecycle.php`) and never touched again. Scott walked
through the full design conversationally before any code — wanted a real primary-keyword-driven URL
shape (e.g. `/botox-corpus-christi-tx/`), explicitly decided against building redirect infrastructure for
it ("keep it simple" — the deferred item is recorded on the Product Roadmap tab's Tier 3 —
differentiators, `gate: differentiate`), and landed on a confirm-only guard instead.

- **`client.slug_pattern`** (§2.2) — a token template, editable on `admin/pluscities_hub_edit.php` right
  next to `url_base_path`. Tokens: `{primary_keyword}` (from the niche service's own `primary_keyword`
  field, falling back to the service's `slug`), `{city}`, `{state}` (both split from `city_id` via
  `pluscities_split_city_state()` — the last hyphen-segment is the state if it's exactly 2 letters),
  `{service}` (the service slug). Default, when unset: `{city}-{state}/{service}` — chosen specifically to
  reproduce every existing client's URLs byte-for-byte (confirmed via direct comparison against a real
  stored page slug), so a client that never touches this field sees no change at all. **Only applies to
  pages created after the pattern changes — it is never retroactively applied to an existing page.**
- **`pages.slug`** (§2.1) is now resolved by `pluscities_resolve_slug($client, $niche, $city_id,
  $service_key)`, which substitutes the tokens then sanitizes the result (`pluscities_sanitize_slug()` —
  lowercases, strips to `[a-z0-9-/]`, collapses any run touching a slash to a single `/`, collapses
  repeated hyphens). A pattern is free to contain `/` (producing a nested path, today's default shape) or
  no `/` at all (a flat single segment) — both are handled identically by the routing change below.
- **Per-page override**: `admin/pluscities_page.php`'s "URL Slug" field edits `pages.slug` directly — not
  a separate override-vs-pattern field, just the real stored value, pre-filled, directly editable (the
  pattern only ever matters at the moment a page is first created; after that there's just "the page's
  slug"). `pluscities_set_page_slug($page_id, $new_slug, $actor, $confirmed)`
  (`includes/pluscities_lifecycle.php`) is the single write path for both the admin save handler and any
  future caller:
  - A **draft** page's slug changes freely — nothing is indexed yet, nothing to protect.
  - A **live** page's slug change requires `$confirmed = true`, or the call returns
    `['ok' => false, 'needs_confirm' => true, 'msg' => '...']` instead of saving. The UI pairs a
    client-side `confirm()` dialog with a server-side `confirm_live_slug_change` hidden field the save
    handler actually checks (`admin/pluscities_page_save.php`'s `edit_slug` action) — not client-side trust
    alone. **There is deliberately no redirect from the old URL to the new one** — the warning text says so
    explicitly, and the old URL will 404 the moment the change is confirmed.
  - Both paths call `pluscities_slug_is_unique($client_id, $slug, $exclude_page_id)` — a slug that would
    collide with another page on the same client is rejected with a named error, never silently allowed to
    shadow another page.
- Either write path bumps `client.site_rev` (same signal every other live-page-affecting edit already
  uses) so the WP plugin's next poll picks up the new slug.

### 3.5b Site-wide floating Service Area pill, restored 2026-11-27

The retired "Landing Page Client" plugin (`wp-plugin/landing-page-client`, deleted from the repo in the
Stage 3 cleanup, recovered from git history at `8391774e~1` for reference) rendered a fixed bottom-right
badge on **every** page of a client's site, linking back to its hub/listing page — the PlusCities rewrite
only ever carried over the per-page inline "Related Services" link row (§2.4's `service_area` block
content), not this. Re-added as `pluscities_delivery_render_pill()`
(`wp-plugin/pluscities-delivery/pluscities-delivery.php`), hooked on `wp_footer` so it fires on **every**
page the theme renders, including pages PlusCities itself never touches (the client's own homepage, blog,
etc.) — this is also the only hook that calls `pluscities_delivery_sync_if_needed()` on those pages, since
neither of the two `template_redirect` handlers below ever fires there.

Driven by the exact same `client.hub_content.pill_enabled`/`pill_text` fields (§2.2) the per-page inline
pill already reads — one checkbox on `admin/pluscities_hub_edit.php` now turns off both the floating and
the inline version together, not two separate settings.

### 3.5c Routing change: fixed two-segment parse → catch-all + lookup-by-slug, 2026-11-27

Required by §3.5a: a slug pattern can produce a flat single segment or a nested path of any depth, which
a fixed two-capture rewrite rule can't parse positionally. `pluscities_delivery_add_rewrite_rules()`
changed from `^{base}/([^/]+)/([^/]+)/?$` (→ `pluscities_city`/`pluscities_service` query vars,
reconstructed into a URL to look up) to one catch-all `^{base}/(.+)/?$` (→ a single `pluscities_slug`
query var, used directly — no reconstruction, no positional meaning). The lookup mechanism itself didn't
change: the plugin already cached each page keyed by its full URL string
(`pluscities_page_url_<md5($url)>`, populated from the manifest's `changed_pages[].url`), so this was a
routing simplification, not a new cache layer. The bare-base-path hub rule is unaffected — `(.+)` requires
at least one character past `{base}/`, so it never overlaps with the hub rule's zero-segment match
regardless of rule order. Verified live: every existing nested-path page still resolves unchanged, and a
newly-created flat-pattern page resolves correctly, side by side on the same site.

### 3.5d Optional prefix-less service-page URLs, added 2026-11-27

`client.prefix_service_pages` (default `true` — no change for any existing client), set on
`admin/pluscities_hub_edit.php` right below Slug Pattern. When `true` (default), `pluscities_resolve_slug()`
nests a service page under `url_base_path` same as always. When `false`, it drops that prefix entirely —
a service page lives at the site root (e.g. `/botox-corpus-christi-tx/` instead of
`/service-area/botox-corpus-christi-tx/`). The hub page itself always keeps its own `url_base_path` slug
regardless of this setting — these are deliberately two separate concepts, not one overloaded field,
since emptying `url_base_path` itself would also break the hub's own bare-path rewrite rule (it would
become `^/?$` — the client's real homepage).

**The real constraint this runs into**: `/service-area/*` is a reserved namespace — nothing else on a
client's real WordPress site will ever use it, so the plugin can safely claim the whole thing with one
rewrite rule. A service page at the site root can't get that same guarantee; a root-level catch-all
rewrite rule would try to intercept every real page/post on the site, not just PlusCities ones. Instead,
prefix-less pages are served through a NEW fallback (`template_redirect`, priority 20, after the two
reserved-namespace routes) that only ever engages on a genuine WordPress 404 — real content on the
client's site always wins a collision; a PlusCities page that happens to share a slug with real content
just stays unreachable, a disclosed tradeoff (surfaced in the admin screen's own help text), not a silent
corruption. Requires an explicit `status_header(200)` before rendering — WordPress already sends a 404
status by the time this fallback runs, and shipping real content behind a 404 status would make it
unindexable; found as a real bug during first verification (content was correct, status code wasn't).
The title/meta/schema/`get_header()`/`get_footer()` placement logic used by all three routes (the city/
service route, the hub route, and this fallback) was extracted into one shared
`pluscities_delivery_output_page()` while adding the third copy, rather than pasting a fourth near-
identical block.

### 3.5e Two real bugs found live during end-to-end slug-pattern testing, 2026-11-27

Both found by actually deleting and rebuilding a real client's pages under changing settings and checking
the live site, not by reading the code — see Use Cases UC30 for the full narrative.

1. **Stale rewrite rules on a `url_base_path` rename.** The plugin's own `pluscities_base_path` WP option
   (which drives its actual REGISTERED rewrite rules) was never synced from the server's
   `client.url_base_path` at all — changing the Service Area slug server-side updated every new page's
   stored slug correctly, but the plugin kept matching the OLD base path until something explicitly
   regenerated + flushed its rewrite rules, which nothing did. Fixed in
   `pluscities_delivery_sync_if_needed()`: sync `base_path` from the manifest, and when it changes,
   explicitly `unset()` the plugin's own previously-registered rule entries from
   `$wp_rewrite->extra_rules_top` before re-registering with the new value and flushing —
   `add_rewrite_rule()` only ever adds, it has no "replace what I registered last time" concept, so
   without the explicit removal the old base path kept matching forever alongside the new one (both
   were observed serving the same hub page simultaneously before this fix).
2. **Stale cached URL for a renamed-but-still-live page.** The cache-reconciliation step in
   `pluscities_delivery_sync_if_needed()` only ever checked "is this page's ID still live" to decide
   whether a cached `pluscities_page_url_*` mapping was stale — never "is THIS SPECIFIC cached URL still
   that page's current one." A page whose slug changed (via the per-page Slug field, or a Niche Library
   primary-keyword edit) kept its OLD url serving the same content forever, directly contradicting §3.5a's
   own "no redirect — the old URL just 404s" design. Fixed by building the valid-URL-hash set from the
   manifest's `changed_pages` (which already carries every live page's CURRENT url whenever `site_rev`
   advances — a Phase 1 guarantee, see §3.5) and purging any cached mapping whose hash isn't in that set,
   independent of whether its page_id is still live.

### 3.5f A site_rev-zero edge case in the plugin's own resync gate, found swapping an API key live, 2026-11-29

The plugin's admin settings handler already resets `pluscities_site_rev_seen` to `0` whenever the API
key changes (line ~232, "force a full re-sync after a key change") — but that reset only actually
forces anything if the NEW client's real `site_rev` is higher than `0`. A client that has never had a
page published yet (`site_rev` genuinely `0`, e.g. right after creation) never clears that bar, so
`pluscities_delivery_sync_if_needed()`'s own gate (`if ((int) $manifest['site_rev'] <= $seenRev) return;`
— §3.5's sync contract) silently no-ops: the hub/page content caches never refresh, and the site keeps
serving whichever client was configured *before* the key swap, indefinitely, with no error anywhere.

Found live, not hypothetically: swapped a real demo site's key to a brand-new client, confirmed via
`wp option get`/`wp transient get` that the key itself updated correctly, but the hub content transient
still showed the PREVIOUS client's cities. Worked around (not a code fix — this is the plugin's real
designed behavior, just an edge case its "reset to 0" strategy didn't anticipate) by bumping the new
client's own `site_rev` by 1 directly, the same bump every other data-changing action in this codebase
already does — confirmed live afterward that the hub content correctly refreshed. **Recurs on every
key swap into a client that's never published a page** — the panel's own "API Key" popup (§3.8) does
not currently warn about or auto-handle this; a future fix could have the `get_api_key` action (or a
dedicated "repoint this site" action) bump the target client's `site_rev` itself when it's `0`, rather
than relying on whoever changes the key to know to do this by hand.

### 3.6 Client cancellation — added 2026-11-24

Before this date, **no cancellation mechanism of any kind existed for a PlusCities client** — not even a
crude one. (An earlier version of the Product Roadmap claimed "cancel just disables the API key"; that was
simply untrue — grepped the whole admin for any disable/revoke/cancel action and found none. The only
place an API key is ever written is once, at client creation, in `admin/pluscities_clients_save.php`.) The
WP plugin's cache was also hardcoded to never expire (`set_transient(..., 0)`) — deliberate, for offline
resilience — which meant even a hypothetical key-revoke wouldn't have taken a client's pages down; the
plugin's own "offline, serve whatever's cached" fallback would have kept serving them forever.

**What's built now:**
- Two platform-wide settings (`pluscities_platform_settings()`, `admin/settings.php`, Platform-Admin-only,
  stored in `pluscities_platform_settings.json`): `cancellation_grace_days` (default 14) and
  `plugin_cache_ttl_hours` (default 24, replacing "forever").
- A real Cancel/Reactivate action (`admin/pluscities_clients_save.php`, `action=cancel`/`reactivate`,
  super_admin/agency_admin only) sets `client.status`/`canceled_at` (§2.2).
- `admin/pluscities_sync.php` checks, before dispatching either `manifest` or `page`, whether
  `now - canceled_at > grace_days`. Within grace: behaves completely normally (the client relationship can
  still be resolved without anything changing). Past grace: `manifest` returns `cancelled: true,
  redirect_to: "https://<client's domain>/", live_page_ids: []` — the empty `live_page_ids` deliberately
  reuses the plugin's **existing** cache-reconciliation logic (built for ordinary unpublish) to wipe every
  cached page, rather than inventing a second cache-clearing mechanism; `page` returns a plain 404.
- The plugin stores the redirect target in a WP option and checks it on every PlusCities-URL request
  (`template_redirect`), issuing a real 301 before attempting to serve anything — belt and suspenders with
  the cache wipe above, not relying on the cache alone.

**Verified live end to end** against a real demo client: normal manifest within grace, correct
`cancelled`/`redirect_to`/empty-`live_page_ids` once backdated past grace, direct page fetch 404, full
restoration on reactivate.

**Real, stated-plainly limitation:** this requires the *updated* plugin. The 3 real clients
(`elite-air-hvac`, `lonestar-restoration`, `meade-restoration`) are running the plugin version from before
this date and won't get cancellation protection until their plugin is reinstalled — this protects new
clients going forward, not retroactively.

### 3.7 Deterministic hero H1 — added 2026-11-27

Before this date, a hero block's `heading` was entirely AI-written (`pluscities_write_editable_block()`,
§3.4) — the prompt only says "write a heading + short paragraph, topic: hero, City: X, Service: Y," with
no instruction constraining the heading's exact wording. Real, live inconsistency this produced: the
same service in the same niche got "Dermal Fillers in Galveston, TX" on one city and "Refresh Your Look
With Dermal Fillers in Corpus Christi" on another — same facts, different phrasing, because nothing
forced agreement.

`pluscities_regenerate_block()` now overwrites a hero block's `heading` after generation (not via a
tighter prompt — "a prompt instruction is a request, not a guarantee," the same reasoning that already
governs the SEO `<title>` tag, §3.5): always `{primary_keyword} in {city_label}`, title-cased via the new
`pluscities_title_case()` rather than plain `ucwords()` (which turns "ac repair" into "Ac Repair," not
"AC Repair" — a real bug found live, fixed with a small explicit acronym exception list, not a general
acronym detector). `$primary_keyword` is the SAME field (same fallback-to-slug behavior) that
`pluscities_resolve_slug()` uses for `{primary_keyword}` (§3.5a) — deliberately not the niche's display
`label`, so the H1 and the URL always agree on the same keyword. The AI still writes the body paragraph
underneath; only the heading is no longer left to its phrasing. Same fix also corrected
`$context['service_label']` (used in every hero/overview prompt's "Service: ..." line) from the raw
`service_key` slug to the niche's real label — a pre-existing imprecision, found while wiring up the
label lookup this needed anyway.

**Rolled out to every REAL client's existing pages** (not just applied to future ones): Lumina Med Spa
(4 pages), `meade-restoration` (4, live on meaderestoration.com), `lonestar-restoration` (1),
`elite-air-hvac` (1 of 2 — the other, Frisco/AC-repair, is a human-edited block with `locked=1`,
correctly left untouched rather than silently overwritten). Demo/sales and QA-fixture clients
deliberately scoped out for now, on request.

### 3.8 New Client Wizard + client-workspace maintenance screens — simplification pass, 2026-11-29

A review of the wizard and the 7-screen client workspace (§5.2), aimed at simplifying creation while
keeping full maintenance capability. Shipped across 3 commits (`b01c24e7`, `5a8fa06f`, `000ba07a`).

**Wizard (`admin/pluscities_clients.php`)**: a real search-and-radius city-picker (search box +
"find cities near an anchor" with a mile-radius filter) replaced free-text `first_city_id`/
`bulk_cities` inputs — reuses `admin/infra/lib/cities.php`'s city-lookup functions (relocated from
the Sales tool as the shared home, not duplicated; `includes/sales_prospecting.php`'s equivalents are
now thin wrappers). Red-asterisk markers on every genuinely-required field. Review step's Cities/
Services rows are click-to-expand, showing real labels instead of just counts. Step 3 renamed
"Cities & Services"; mode radios renamed "Single city"/"Multiple cities." Single-city mode now locks
the picker once one city is added (previously you could add several when only the first was ever
used — small print said so, nothing enforced it). A rejected submission (e.g. the new domain check
below) now repopulates Step 1/2's plain fields from a session-stashed draft instead of wiping the
whole form; city/service picks aren't restored (would need far more than a simple field-level
fallback — these early checks are the realistic failure point, not the picker state).

**Client creation gained a domain-uniqueness check** (`admin/pluscities_clients_save.php`) — found
necessary live, not hypothetically: two real clients (`cornerstone-foundation-repair`, `test-2`) had
ended up pointing at the exact same domain with nothing warning either time, which meant whichever
one's API key happened to be configured in the WordPress plugin silently won and the other's content
never reached it. Checked against every active client (not quarantined ones — their domain is free to
reuse), names who already has it.

**Deleted Clients + Restore** (`admin/pluscities_clients.php`, super_admin only) — a client's soft
delete (§5.5 item 8) had no way back except moving files by hand. `pluscities_deleted_clients()`/
`pluscities_restore_client()` (`includes/pluscities_lifecycle.php`) list every quarantined record and
reverse the delete exactly (client json + secret both move back) — blocked if the id or domain would
now collide with an active client, same protection as the create-time check above.

**Client Overview** (`admin/pluscities_client_overview.php`) gained two popups: **API Key** (fetches
the real key via a new `action=get_api_key` GET endpoint gated by `pluscities_actor_can_access_client()`,
copy-and-close) and **Download Plugin** (install-steps walkthrough, with the real download inside it
— found and fixed a real bug building this: the link had been passing `?client_id=` but
`pluscities_plugin_download.php` only ever reads `?agency_id=`, silently 404ing for any super_admin).
Overview and Business Info also gained the same "choose a client" fallback Photos already had for a
missing/bad `?client_id=` in the URL.

**Business Info** (`admin/pluscities_business_info.php`) gained a Service Radius field
(`radius_minutes` had no edit home anywhere before this — only settable at creation); Price Ranges
moved from comma-separated to one-per-line (§3.3); `years_in_business = 0` no longer silently
collapses to `null` (both here and in the wizard — `(int)0 ?: null` treated a real "brand new
business" answer as no answer).

**Pages list** (`admin/pluscities_pages.php`) now warns before a bulk Approve/Publish submits if a
selected row is already showing a failing validation dot, instead of only reporting the skip
afterward. `admin/pluscities_page.php` gained the client subtab bar it was the one screen missing
(§5.2) — a real dead end for anyone landing there from Approve or page creation.

**Shared CSS**: the byte-identical `.pc-card`/`.pc-client-pick` rules copy-pasted into all 7 client-
workspace screens moved into `lpc_admin_head_assets()` (`admin/lpc_admin_layout.php`) — edited once
from now on. `.pc-form-row` was deliberately left alone: its sub-rules carry real per-screen variance
(different field widths) that would need a careful per-file audit to merge safely, out of proportion
for this pass.

**Still deferred, by explicit decision**: bulk-adding pages to an *already-existing* client (§3.2a's
"known gap" — the wizard's bulk mode is still creation-only).

**Addendum, 2026-11-29 — the "Single city"/"Multiple cities" mode toggle removed entirely.** Explicit
design request: you shouldn't have to declare a mode up front — just pick cities (one or several) and
services (one or several); the toggle only ever existed because the two resulting code paths run
differently under the hood (§3.2/§3.2a), an implementation detail, not a decision the agency should
make. `admin/pluscities_clients_save.php`'s create action now reads one `cities` list + one
`services[]` list, computes `$isSinglePage = count($cities)===1 && count($validServices)===1` right
after niche resolution, and uses that single flag everywhere the old `$isBulk` flag was — same two
code paths (`pluscities_create_page()` vs `pluscities_bulk_create_pages_launch()`), same
`target_cities` seeding, just driven by the real count instead of a posted mode value. The wizard's
Block Topics picker (described above) still only shows for the exactly-one-page case, per explicit
scope instruction ("leave blocks like it is") — now gated on the live combo count instead of which
radio was checked, with a one-line hint showing how many pages the current picks will create. Real
side-benefit: service-list validation now happens before the client record is written for every case
— previously only the bulk path checked this upfront; single-page mode silently fell back to the
niche's first service instead — so a request with nothing real selected now fails cleanly with no
orphan client, for either case.

### 3.9 Safety-UX hardening on Add Page and Service Area Page, 2026-11-29

Called out directly as "a very dangerous screen… one wrong click and things happen that may surprise
the user" — specifically `admin/pluscities_page_add.php` (+ Add Page) and `admin/pluscities_hub_edit.php`
(Service Area Page). Neither screen's role gate changed; both still require + access check (§5.2) —
this pass is entirely about what happens between opening the screen and the data actually changing.

**Add Page**: the City field was a bare free-text "City ID" input with nothing checking it against the
real `cities` table — a typo silently created a page tied to a nonexistent `city_id`, and every piece
that depends on a real city lookup (Area Map, Climate Chart, City Info, Housing Snapshot) would render
blank for it with no error anywhere, while the H1 fell back to showing the raw slug. Replaced with a
validated type-ahead search reusing the exact same read-only endpoint the New Client wizard's own city
picker already calls (`pluscities_clients_save.php?action=search_cities`, `admin/infra/lib/cities.php`)
— no second lookup implementation. `admin/pluscities_page_add_save.php` also re-checks the posted
`city_id` server-side (`infra_city_get($cityId)`) before creating anything — defense in depth, so a
bypassed or replayed request can't recreate the same gap the client-side picker closes. A `confirm()`
now summarizes City/Service/block-topic-counts before "Create Page" submits, the one chance to catch a
wrong pick before a cleanup is needed (the page still lands as a draft, not live, either way).

**Service Area Page**: the single "Save" button covered every field on the screen — flipping "enabled"
off (takes the page offline immediately, no redirect) and changing the URL slug (breaks the exact live
URL immediately, no redirect, and changes the link every already-live page points to) carried the exact
same one-click weight as editing the top/footer text. Split into two independent forms, "Save Page
Settings" (enabled/url_base_path/slug_pattern/prefix_service_pages/pill) and "Save Content"
(top_text/footer_text/hub_city_format) — `admin/pluscities_hub_edit_save.php` now merges each POST onto
the existing `hub_content` record instead of rebuilding it wholesale, since each form only ever carries
its own half. Added a `confirm()` when unchecking "enabled," and a `confirm()` when changing the slug
while the page could have real outside traffic today (`$hubIsLive = $enabled && domain set` — same bar
`pluscities_page.php`'s own pre-existing slug-change guard uses) — neither fires for a disabled page or
a client with no domain configured yet, since those genuinely can't have real visitors.

Both screens' role gates and `admin/pluscities_pages.php`'s existing subtab-based navigation are
unchanged — this is purely a same-screen UX/validation hardening pass, not a new capability.

## 4. Functional scope — what's real vs. scaffolding, today

Honest numbers, not aspirational ones:

- **Niche families: 4 total (consolidated from 6, 2026-11-26), 2 with a real distinct shape.**
  `home-trades` (now also covering what `restoration`/`outdoor-cleaning` used to be — they were
  byte-identical to it, folded in) and `medical-wellness` have genuine, distinct defaults and real
  labels. `legal` and `professional-services` are still byte-identical placeholder stubs to each
  other — real `label`s now, but no live niche has forced either to actually diverge yet. This
  paragraph's earlier claim that all families shared one `contractor` preset is stale: `medical-wellness`
  has used its own `medical` preset for a while now (§2.3a's medical-wellness divergence work), it just
  hadn't been reflected here.
- **Niche blueprints: 3 real** (`hvac`, `water-damage-restoration`, `dental-practice`).
- **Compliance presets: 2 real** (`contractor`, `medical`).
- **Real clients: 3** (`elite-air-hvac`, `lonestar-restoration`, `meade-restoration`), plus 3 demo-only
  clients built 2026-11-24 for sales demos (see §2.2) — never counted as additional proof-at-scale, kept
  deliberately separate.
- **Validator: 14 checks built** (13 from the original spec, plus a new `word_count` check added
  2026-11-29 for the page-recipe work, §2.3j/§3.3); block-mix and Sources checks (from the original
  spec) remain deferred by design, not debt.
- **Approval gates: real and working as of 2026-11-24**, replacing the old schema-reserved-but-dead
  `pending_platform_review`/`pending_agency_review` concept (that one really did exist in the old LPC
  system, `includes/landing_page_clients_approvals.php`, deleted 2026-11-23 Stage 3, never ported — but the
  replacement isn't a straight port, it's a simpler model: two independent off-by-default toggles, agency-
  level and client-level, see §3.1/§3.6). Verified live, not just read in source.
- **Manifest diffing**: whole-client, not true per-page revision diffing yet (Phase 2).
- **Dataset providers**: Census (`census_acs`) and, as of 2026-11-26, NOAA (`noaa_climate:{niche_slug}`,
  both Climate Normals and Storm Events, via the old system's `plugins/image-data-chart/` bridge — see
  §2.3a) are wired. The `climate_data` block type itself is still a normal AI-written Editable block
  grounded in a fact card — the NOAA data drives a separate rendered Climate Chart furniture piece
  alongside it, not the block's own text. FEMA is still unbuilt.
- **Real block-selection algorithm** (spec's ≥50% city-block word ratio, ≤50% service-block overlap
  across a client's cities, varied ordering): still not built for a **`legacy`** service —
  `pluscities_create_page()` takes an agency's raw picks as-is, same as always. **A real, different
  selection algorithm now exists for a drivers-equipped service** (§2.3j, `foundation-repair` only):
  city-block picks come from the resolved driver list, gated on real per-city data, with a ≥3-driver
  minimum and a block-count cap — not the original spec's word-ratio/overlap approach, a different
  mechanism answering the same underlying problem.
- **Known specific bugs:**
  - ~~`hoa_rules`/`seasonal_guide` block types are meant to draw on `hoa`/`seasons` fact-card topics, but
    the generic lookup uses the block's own type name as the topic key — so they draw on the wrong
    topic~~ — **fixed 2026-11-29** (§2.3j), as a bundled side-effect of the driver library needing the
    correct topic names to work at all. Confirmed live on a real production client (`elite-air-hvac`): a
    real `hoa`-topic fact card is now found and cited that previously would have been missed. Not gated
    on driver adoption — applies to any niche using these 2 block types.
  - `reviews_from_city` is spec'd to default-lock (protecting a real client review from accidental AI
    overwrite); shipped code does not lock it by default.
  - `fact_cards.status` values `stale`/`rejected` are schema- and spec-documented, but the only function
    that can set them (`pluscities_fact_card_deactivate()`) has zero call sites — every live row is
    `active` in practice. (A real third status, `pending`, briefly existed 2026-11-29 as part of an
    auto-research trigger — built, production-tested, and fully reverted the same day; see §2.3k. No
    `pending` rows exist anymore.)
  - ~~No admin UI path exists to correct a single FAQ answer~~ (found 2026-11-23, UC9; **fixed
    2026-11-23**): `admin/pluscities_page.php` now renders a per-question editor for FAQ blocks (one
    question input + one answer textarea per entry) instead of a disabled generic Save button; a new
    `edit_faq` action in `admin/pluscities_page_save.php` rebuilds the `faqs` array and reuses
    `pluscities_edit_block()` unchanged, so the auto-lock/`origin=edited`/`client_grounded=1` behavior is
    identical to every other manual edit. Verified directly against a real FAQ block.
  - ~~The Niche Library's real `save_niche` form has no fields at all for `niche_table`,
    `trust_bar_items`, `blog_topics`, `custom_research_fields`, or `approved_sources_extra`~~ —
    **CLOSED 2026-11-26, panel-coverage walkthrough Session 2.** All 5 now have real, simple form
    fields: `trust_bar_items`/`approved_sources_extra` as comma-separated text inputs (same convention
    `blocks_off`/`approved_sources` already use); `custom_research_fields`/`blog_topics`/`niche_table` as
    pipe-delimited textareas, one line per item (same convention `services_lines` already uses —
    `niche_table`'s first line is the column headers, every line after is one row). Verified live:
    resubmitted `hvac`'s real niche form through all 5 new fields with its exact existing content,
    confirmed a byte-for-byte match (`git diff` showed only the expected `updated_at` timestamp); then
    created and fully populated a brand-new disposable test niche end-to-end through the panel alone —
    zero hand-JSON — including a 2-row reference table and a blog topic with `related_topics`, confirmed
    `pluscities_niche_resolved()` parses the result correctly, then deleted the test file directly (no
    delete action exists in the panel for this — see the gap noted in §5.5). Still genuinely hand-JSON
    only: `radius_minutes_override`, `compliance_preset_override`, `match_keywords`, `climate_chart_ids`,
    `safety_toolkit_items` — deliberately out of scope for a simple text-field treatment (the first two
    are rare per-niche overrides, `climate_chart_ids` is tightly coupled to a hardcoded old-system
    slug mapping that only resolves for 3 real niches today (`water-damage-restoration`, `hvac`,
    `foundation-repair` as of 2026-11-29 — see §2.3i), and `safety_toolkit_items` carries raw SVG
    icon markup that doesn't fit a plain text field cleanly) — flagged as a real but lower-priority gap,
    not silently dropped. **`image_slots` no longer belongs on this list either** — real dedicated UI was
    built for it at some point after UC11 (an "Add Image Slot" picker tied to the real block catalog +
    a per-slot upload form, both verified live 2026-11-26) — this doc's own list had gone stale on that
    point until the walkthrough caught it.
  - **A second round of the same bug class, found via a deliberate panel walkthrough, 2026-11-26**:
    `climate_chart_ids`/`safety_toolkit_items` were missing from `save_niche`'s unexposed-field
    preservation list (the same `$existing[...] ?? ...` fallback pattern that protects `niche_table`/
    `trust_bar_items`/etc.) — confirmed live by resubmitting `hvac`'s real niche form with its current
    visible values unchanged: its 6 real `climate_chart_ids` were silently wiped to `[]`, which would
    have stopped every HVAC client's Climate Chart furniture from rendering. Restored immediately,
    then fixed at the source (both fields added to the preservation list) and re-verified via the same
    resubmit on both `hvac` and `water-damage-restoration` (the only niche with real
    `safety_toolkit_items`) — both now survive a resave unchanged.
  - **`pluscities_rollback_page()` dropped `blocks.client_grounded` on restore** (fixed 2026-11-23, found
    via real use-case testing — see `docs/pluscities-use-case-tests.md` UC7): its INSERT statement omitted
    the column entirely, silently resetting it to 0 regardless of what the revision snapshot actually
    stored, which could fail a hero/overview block's `unsupported_claim` check after any rollback even
    though the content was valid before. Fixed by adding the column to the restore statement.
  - **"Unpublish" didn't take content offline on the real delivered site — fixed 2026-11-23** (found via
    live testing — see `docs/pluscities-use-case-tests.md` UC7): the manifest only ever returned
    `status='live'` pages, so an unpublished page simply stopped appearing in future manifest responses —
    but nothing signaled the WP plugin to delete its already-cached, no-expiry transient. Confirmed live
    before the fix: a real visitor hitting the actual URL kept seeing the old content indefinitely.
    **Fixed** by adding `live_page_ids` (the full current live set) to the manifest response, and having
    the plugin's `pluscities_delivery_sync_if_needed()` reconcile its cached pages against it, deleting
    anything no longer live. Also fixed the function's gate (was keyed on `changed_pages` being non-empty,
    which skipped reconciliation entirely when a client's *last* live page was unpublished). Verified live
    both ways (one-of-several unpublished, and last-remaining-page unpublished) with the other page
    confirmed unaffected. **Deployment note**: this plugin is already installed on real client sites — the
    fix only reaches a site once it re-downloads the plugin zip; no auto-update mechanism exists, so
    already-running installs won't get this automatically.
- **Deferred by design, not debt** (explicitly Phase 3/4 per the spec): Stripe Connect/rebilling,
  **per-agency** custom dashboard domain (every agency still shares `app.pluscities.com` — the admin
  panel's *own* domain is live now, see §1, but a distinct domain per agency is a separate, explicitly
  deferred decision, needs real Cloudflare for SaaS setup), CSV bulk import, GSC indexing-status monitoring,
  white-labeled PDF reports, call tracking, scheduled fact-card refresh, Spanish pages, webhooks, audit-log
  UI, HMAC signing of the sync API, a "Request Changes" action for the client (approve-only for now, see
  §3.1 — no notes/messaging concept exists anywhere in this app yet for a rejection-with-a-note flow).
  **No longer on this list, built 2026-11-24:** a client approval action (not a distinct "Client Approver"
  role in the role model — still just `end_client` — but the actual approve capability, gated by a real
  per-client toggle, is real and working).

## 5. User roles & menu capability

### 5.1 Role model

`lpc_current_actor_role()` returns `$_SESSION['actor_role'] ?? 'super_admin'` — defaults to super_admin
whenever unset, which is every session started via the platform operator's own `login.php` (it never sets
`actor_role` explicitly).

| Role | Set by | Scope | Can / can't |
|---|---|---|---|
| `super_admin` | Default whenever `actor_role` is unset (`login.php`) | Everything | Full access to every PlusCities + platform-only screen (Agencies, Niche Library, Block Library, Settings, Platform Info, WP Builder, Site Factory). Only role that can impersonate. **Cannot** access `pluscities_team.php` directly (agency_admin-only) except by impersonating that agency. |
| `agency_admin` | `agency_login.php` | Own `agency_id` | Create/manage own agency's clients, pages, photos, hub text, branding, team roster (`editor_can_publish` toggle), client cancellation (§3.6), per-client approval toggle (§3.1). Can override a failed validator check (agency_editor cannot, see below — not agency-configurable). Blocked from every platform-only screen. Sees the agency's **own** branding (display_name/logo) in the shared sidebar as of 2026-11-24 — `lpc_actor_branding()` existed with correct logic since before this date but had zero callers anywhere; the sidebar was simply never wired to it, so every agency saw "PlusCities" regardless of what branding they'd saved. |
| `agency_editor` | `agency_login.php`, real per-person account (`includes/pluscities_users.php`) | Same agency, further narrowed by `assigned_client_ids` (empty = sees all of agency's clients) | Edit/lock/regenerate/swap freely. **Approve is conditionally blocked** as of 2026-11-24 if `agency.requires_approval_gate` is on (default on) — only Agency Admin/Platform Admin can approve; enforced inside `pluscities_approve_page()` itself. **Publish is conditionally blocked** unless the agency's `editor_can_publish` flag is on (off by default) — enforced inside `pluscities_publish_page()` itself, not just the UI. **Cannot override a failed validator check, ever** — unlike Approve/Publish this isn't agency-configurable, it's a flat role check in `pluscities_page.php`. Was missing from the agency-branding sidebar check entirely until 2026-11-24 (fell through to the platform default even though an Agency Admin at the same agency saw it correctly) — now included. |
| `end_client` | **Impersonation only, as of 2026-11-24** — `admin/impersonate.php`'s `type=client` path, reachable via a "Log in as" button on `pluscities_clients.php` (super_admin/agency_admin only). No self-service login exists — a real business owner cannot log in with their own credentials; only a platform/agency operator can view the role's one screen on their behalf. | N/A | Excluded from every other `pluscities_*.php` screen, same as always. Two screens, both rebuilt 2026-11-24 against the current data model: `admin/client_portal.php` lists **every** page regardless of status (draft/approved/live/unpublished, not just live — the old version only showed live pages), with an honest status pill per row; `admin/client_portal_page.php` shows one page's real content block-by-block, strictly read-only, **except** a real Approve button when that specific page is `pending_client_review` (see §3.1) — the one write action anywhere on this role's screens. `admin/impersonate.php` itself was also broken until the same 2026-11-24 fix: it called `lpc_load_client()` against the old (now-empty) LPC client store, so impersonating ANY client — not just reaching the destination page — failed with "Client not found" for every PlusCities client. `client_login.php` (a genuine self-service login) remains deleted and unbuilt — see §5.5. |

Impersonation (`admin/impersonate.php`) overlays role/agency/client without touching the real login flag:
`super_admin` → any agency (as its admin) or any client (as end_client); `agency_admin` → one of its own
clients. One hop only, no stacking.

### 5.2 Admin page inventory — `admin/pluscities_*.php`

| File | Screen | Role gate |
|---|---|---|
| `pluscities_clients.php` / `_save.php` | Client list + **"+ New Client Wizard"** (4 steps: identity, hub, Cities & Services via the real city-picker, Review & Create — §3.8), plus (super_admin only) the **Deleted Clients** list with one-click Restore (§3.8, §5.5 item 10). Row-level "Open" link goes to `pluscities_client_overview.php`, the per-client workspace home | Auth + role ≠ end_client; Deleted Clients / Restore is super_admin only |
| `pluscities_client_overview.php` | Client workspace home (clicked into from the list above) — status summary (site live/down badge, plugin/theme/SEO/last-synced line), a "Building pages in background — {name}: X of Y done" banner when a bulk job is active (§3.2c), Download Plugin + API Key popups (§3.8), "Log in as" (impersonate), per-client approval toggle, Cancel/Reactivate (§3.6), platform-level Suspend/Un-suspend Site kill switch (super_admin only, §3.2/§3.7), Danger Zone delete (§5.5 item 8) | Auth + role ≠ end_client; Suspend/Un-suspend and Danger Zone are super_admin only, the other action buttons are super_admin/agency_admin only |
| `pluscities_business_info.php` / `_save.php` | Edit a client's facts after creation — identity/hub/hours, Service Radius (§3.8), licenses, banned phrases, Price Ranges (one per line, §3.3), reviews by city | + access check (§5.5 item 5) |
| `pluscities_page_styling.php` | Admin preview of a client's rendered page styling/furniture — shares the same render functions as the real public sync endpoint (§2.3g) | + access check |
| `client_portal.php` / `client_portal_page.php` | End Client's own screens — page list (all statuses) + single-page read-only content view with a conditional Approve button | `end_client` only (reached via impersonation, not direct login — §5.4) |
| `pluscities_page.php` / `_save.php` | Single-page block editor — Edit/Lock/Regenerate/Swap/Validate/Override/Approve/Publish/Rollback/Lock All/Unlock All (added 2026-11-24, loops the existing per-block lock), plus a "Compare to current" link per revision opening `pluscities_page_diff.php` | + `pluscities_actor_can_access_client()` on the page's client |
| `pluscities_page_diff.php` | Read-only revision compare view, added 2026-11-24 — shows unchanged/changed/added/removed per block between an old revision's snapshot and the page's current content | + `pluscities_actor_can_access_client()` on the page's client; not in the nav, reached only from `pluscities_page.php` |
| `pluscities_page_add.php` / `_save.php` | Add a city/service page to an existing client. **Hardened 2026-11-29** (§3.9): the free-text City ID field is now a validated type-ahead search against the real `cities` table (reusing the wizard's own `search_cities` lookup), with a create-page confirm summary and a server-side `infra_city_get()` re-check before the page is created. **Gained a per-combo exclusion grid 2026-12-05** (Block Library redesign step 6, same addition on the New Client wizard): once 2+ real combos are picked, a city×service checkbox grid appears, fully checked by default — uncheck a box to skip that one combo. Posts as `excluded_combos` (newline-separated "city\|service" pairs), re-validated server-side against the request's own cities/services before being passed to `pluscities_bulk_create_pages_launch()` | + access check |
| ~~`pluscities_resolve_drivers_ajax.php`~~ | **Deleted 2026-12-05** (Block Library redesign step 4) — was a thin GET wrapper around `pluscities_resolve_page_drivers()`, itself deleted the same day; confirmed zero callers before removal | — |
| `pluscities_bulk_progress.php` / `_status.php` | Polling progress screen for a "Multiple pages" wizard job (§3.2a) — state, X of Y done, per-combo results | + access check (`pluscities_actor_can_access_client()`) |
| `pluscities_pages.php` / `_save.php` | Table of all pages — stage-dot matrix, bulk **validate** (added 2026-11-29)/approve/publish/unpublish (unpublish added 2026-11-24)/regenerate, plus City/Service filter dropdowns (added 2026-11-24, server-side via GET params). Bulk Approve had a real gate-bypass bug until 2026-11-24 — it never passed the actor's role into `pluscities_approve_page()`, so it silently skipped the `agency_editor` approval gate (§3.2) that the single-page Approve button already enforced; now passes `lpc_current_actor_role()` the same way. **Fixed 2026-11-29**: every bulk action's redirect previously dropped the client/city/service filter you were viewing, bouncing you to the unfiltered every-client list — found from a direct report ("I work on some pages, press enter, and it takes me to all the pages"); the bulk form now carries the same 3 hidden fields the filter form already did, and the save handler rebuilds the redirect from exactly what was submitted. Approve/Publish also warn (client-side, before submitting) if a selected row is already showing a failing-validation dot | **Fixed 2026-11-24** — now filters through `pluscities_actor_can_access_client()` per client, not just agency-level scoping (see §5.5) |
| `pluscities_photos.php` / `_save.php` | Logo + brand color + per-slot photo upload | **Fixed 2026-11-24** — list view now filters through `pluscities_actor_can_access_client()` per client, not just agency-level scoping (see §5.5); save handler already checked per-client access |
| `pluscities_hub_edit.php` / `_save.php` | Edit a client's hub/listing page text. **Hardened 2026-11-29** (§3.9): single Save split into independent "Save Page Settings"/"Save Content" forms, each merging only its own half onto `hub_content`; confirm() guards on unchecking "enabled" and on changing the slug while the page could have real outside traffic | + access check |
| `pluscities_plugin_download.php` | Zips the delivery plugin, text-substitutes agency branding | Auth only, no role exclusion |
| `pluscities_sync.php` | **Public API endpoint** for the WP plugin | No session/role gate at all — Bearer API-key auth, by design, outside the actor-role system entirely |
| `pluscities_team.php` / `_save.php` | Manage Agency Editor accounts + `editor_can_publish` toggle | **`agency_admin`-only** — excludes super_admin too, not just lower roles |
| `pluscities_niches.php` / `_save.php` | Niche Library — families, niches, compliance presets. **2026-11-29**: gained a live Build Checklist panel (every real niche), per-service photo drop-zones (`upload_service_photo`, JSON response), and a per-service diagram-choice dropdown. **Trimmed 2026-12-05** (Block Library redesign step 5): the family form's 6 block-pool fields (`default_*_blocks`/`always_*_blocks`/`happy_path_*_blocks`) were removed — Block Library is now the only writer; `_save.php`'s `save_family` action carries the existing stored values through unchanged so a plain label/preset edit can't blank them out | **`super_admin`-only** |
| ~~`pluscities_niche_info.php`~~ | **Deleted 2026-12-05** (Block Library redesign step 5) — was Niche Information, a read-only "what does this niche actually amount to" summary per real niche. Its one genuinely unique section (resolved block composition) became redundant once Block Library grew niche/service-level views (step 3); everything else it showed read-only was always also editable on Niche Library | — |
| `pluscities_blocks.php` / `_save.php` | Block Library (added 2026-11-28) — block-first view/edit of the same family pool arrays Niche Library edits family-first. **Became the sole editor of family block-pool fields 2026-12-05** (step 5, see above) | **`super_admin`-only** |

### 5.3 Nav structure — `admin/lpc_admin_layout.php`'s `lpc_admin_nav_items()`

Shared by LPC + PlusCities admin pages (not the ~80-page Site Factory, which has its own separate chrome).

- `end_client` has one nav item — Reporting → `client_portal.php`. This item itself was never removed in
  Stage 3 (correcting an earlier version of this doc that claimed it was) — it kept pointing at a file
  that *was* deleted, a real 404 for anyone who ever reached this role, found and fixed 2026-11-24 (see
  §5.1 and §5.5).
- Everyone else sees, in order: **PlusCities Clients** → **PlusCities Pages** → **Photos** →
  *(agency_admin only: My Branding, Team)* → *(super_admin only — split into two sections, "Platform
  Ops" and "Build Tools": Agencies, Platform Information, Settings; Niche Library, Block Library
  (added 2026-11-28), Data Charts (added 2026-12-05), WP Builder, Site Demos, Sales, ← Site
  Factory)*. The old-LPC items (All Clients, New Client, Approvals, Niche Profiles "(old)",
  Demo Sites) were removed across LPC Stage 3's retirement (nav cleanup 2026-11-23, with Demo Sites
  removed in the final step the same day) — none of them exist anymore, in the nav or on disk.
  **Niche Information** (added 2026-11-26, between Niche Library and Block Library) was itself
  retired 2026-12-05 (Block Library redesign step 5) — see §5.2's table above.

**The "two parallel niche systems" situation this section used to describe no longer applies.**
`niche_profiles.php` (the old engine) and its reader `landing_page_clients_ai.php` were both deleted in
Stage 3. `pluscities_niches.php` (the real PlusCities Niche Library) is now the only niche system.

Not in the nav at all (reached only via links from other pages): `pluscities_client_overview.php`,
`pluscities_business_info.php`, `pluscities_hub_edit.php`, `pluscities_page_styling.php`,
`pluscities_page_add.php`, `pluscities_page.php`, `pluscities_page_diff.php`, `pluscities_plugin_download.php`.
The first 4 are reached via `pluscities_client_subtabs()`'s 7-screen bar (§3.8), which itself isn't a
nav item — it's a contextual sub-bar scoped by `?client_id=` on every client-workspace screen.

### 5.4 Auth entry points

| File | Who | Redirects to |
|---|---|---|
| `admin/login.php` | Platform operator | `sites.php` (Site Factory) |
| `admin/agency_login.php` | Agency Admin or Agency Editor | `pluscities_dashboard.php` on successful login (corrected from an earlier version of this doc, which said `clients.php` — that's only the "already logged in" pre-check redirect at the top of the file; `clients.php` itself wasn't deleted in Stage 3, its old client-list content was replaced with a thin redirect stub to `pluscities_clients.php`, since ~19 other files still redirect to it) |
| ~~`admin/client_login.php`~~ | Deleted 2026-11-23 (LPC Stage 3) | N/A — no self-service `end_client` login exists; the role is only reachable via `admin/impersonate.php` (see §5.1) |

`admin/login.php`'s target (`sites.php`, Site Factory) remains the one staff-facing login that doesn't
land on a PlusCities-native screen — a real, already-present inconsistency worth knowing about, not new.

### 5.5 Known gaps (real, not hypothetical — found via direct code read)

1. **No self-service `end_client` login exists — only operator-driven impersonation.** Originally (pre
   Stage 3) this gap meant `client_login.php`/`client_portal.php` existed but were 100% scoped to the old
   `lpc_client_dir()` tree, not `PLUSCITIES_CLIENTS_DIR` — so a PlusCities client could never obtain the
   role. Stage 3 (2026-11-23) then deleted both files entirely, breaking impersonation's destination too —
   confirmed live-broken (every client impersonation attempt failed with "Client not found," because
   `admin/impersonate.php` still called `lpc_load_client()` against the by-then-empty old client store).
   Fixed 2026-11-24: `admin/impersonate.php` now loads PlusCities clients correctly, `admin/client_portal.php`
   was rebuilt against the current data model (real page list, city/service/status, live-pages only), and
   a "Log in as" button was added to `pluscities_clients.php` (super_admin/agency_admin only — no button
   existed anywhere before this). **What's still missing**: a genuine self-service login — a real business
   owner cannot log into their own reporting with their own credentials today; the role is only reachable
   by an operator choosing to view it on their behalf. Building real `end_client` credentials + a login
   form remains unbuilt, for either system.
2. **Fixed 2026-11-24** — Agency Editor's `assigned_client_ids` restriction was enforced on writes but not
   consistently on reads. `pluscities_clients.php`, `pluscities_pages.php`, and `pluscities_photos.php`'s
   list views previously applied only agency-level scoping, not the per-editor restriction — an editor
   could see every client/page in the agency even if assigned to only some (the corresponding `_save.php`
   handlers already checked per-client access, so this was within-agency over-exposure on reads, never a
   cross-agency leak or a write-path hole). All three now filter through `pluscities_actor_can_access_client()`
   per client, same as the write handlers — verified live with a real restricted Agency Editor account
   (created, logged in directly, confirmed scoping, tested a URL-manipulation negative case, then deleted).
3. **No admin UI for the audit log.** A real append-only log (`events` table, `pluscities_log_event()`)
   already records ~20 distinct actions platform-wide (page/block lifecycle, client create/suspend/cancel,
   branding, hub edits, validator overrides) — but nothing anywhere queries or displays it, so it's
   write-only today. Separately, `admin/impersonate.php` writes nothing at all when an impersonation
   session starts or ends — not even an error-log line — a real gap in exactly the action most worth
   logging.
4. ~~No delete action exists anywhere in the Niche Library screen~~ — **CLOSED 2026-11-26** for the 2
   real deletable entities, image slots given a lighter removal, family deletion deliberately excluded.
   `admin/pluscities_niches_save.php` had exactly 6 actions, none a delete/remove — found during the
   panel-coverage walkthrough's Session 1, built the same day the client-delete action was.
   `pluscities_delete_niche()`/`pluscities_delete_preset()` (`includes/pluscities_niche_library.php`)
   share one new helper, `pluscities_quarantine_move()`, with the client-delete mechanism rather than
   each reimplementing file-move logic — soft delete, same quarantine-not-wipe pattern, same
   type-to-confirm-the-exact-label UI (checked in JS, enforced again server-side). Both have a real
   safety check a client delete never needed: a client has no downstream dependents, but a niche can
   have real clients pointing at it and a preset can be referenced by a family's `compliance_preset` or
   a niche's `compliance_preset_override` — `pluscities_niche_clients_using()`/
   `pluscities_preset_usages()` block the delete outright and name exactly what's still using it, rather
   than silently orphaning a reference. Verified live: deleting a real in-use niche/preset is correctly
   refused (named the blocking client/family); a disposable unused niche/preset deletes cleanly and
   restores cleanly by hand. Image slots got a plain "Remove" link instead of the same heavier machinery
   — a single array entry, not a whole file, so type-to-confirm would be disproportionate; the uploaded
   photo itself is left on disk, only the slot reference is removed. **Family deletion was deliberately
   NOT built** — `PLUSCITIES_FAMILY_IDS` is a hardcoded PHP constant, not user-created data (every
   dropdown in this screen iterates it directly), so "deleting" one would need a code change, not a data
   change — fixed taxonomy by design, the same way spine blocks aren't user-removable.
5. ~~No admin UI existed to edit a client's `licenses[]`, `years_in_business`, `hours`,
   `banned_phrases`, `price_ranges`, or `reviews_by_city` after creation~~ — **CLOSED 2026-11-26,
   panel-coverage walkthrough Session 3.** All 6 were only ever settable at client-creation time
   (`admin/pluscities_clients.php`'s wizard) — a typo in a license number, or any update after launch,
   had no panel path at all, despite every one of these being real inputs the AI writer states directly
   and the validator checks content against (`pluscities_client_facts_for_writer()`,
   `pluscities_check_banned_phrases()`/`pluscities_check_invented_prices()`) or that drive real schema
   output (`reviews_by_city` → `AggregateRating`, `includes/pluscities_schema.php`). Built a new
   **Business Info** client sub-tab (`admin/pluscities_business_info.php`/`_save.php`), added to
   `pluscities_client_subtabs()` right after Overview — licenses as a pipe-delimited textarea
   (`number|state|trade`, one per line), banned phrases/price ranges as comma-separated inputs (same
   convention as the rest of the admin), and reviews as one pipe-delimited textarea per target city
   (`text|author|rating`). Verified live: resubmitted a real client's (`elite-air-hvac`) exact existing
   licenses/hours/banned-phrases/2-city-reviews through the new form unchanged — `git diff`-equivalent
   showed zero real content change (only the expected `site_rev` bump and a harmless `null`→`[]`
   normalization on a field that was never set). **A real bug was caught before it could ship**:
   `pluscities_split_csv_field()` was defined only locally inside `admin/pluscities_niches_save.php`,
   making it unavailable to the new save handler — the first live save attempt 500'd. Fixed by moving
   the function to the shared `includes/helpers.php` (removing the duplicate-definition risk entirely,
   not just patching around it) and re-verified clean. **Honest caveat, not oversold**: saving new facts
   here doesn't retroactively fix already-generated page content — it only changes what the writer
   grounds *future* regenerations in; an edit here plus a manual Regenerate on the affected blocks is
   still the real path to a corrected live page, same as every other content edit in this system.
6. ~~Every page's `<title>`/meta description was 100% hardcoded with zero per-page override~~ —
   **CLOSED 2026-11-26, panel-coverage walkthrough Session 4.** `admin/pluscities_sync.php`'s
   `action=page` built both directly from a fixed template string
   (`"{service} in {city} | {business}"` / `"Professional {service} in {city} from {business}."`) every
   time, with no stored override anywhere — every client's every page shared the exact same templated
   meta-description SHAPE, a real missed lever for search-result click-through and a real risk of Search
   Console flagging near-duplicate meta descriptions at scale. Added `pages.seo_title`/
   `pages.seo_description` columns (additive migration, same convention as `blocks.client_grounded`) and
   a new **SEO Title & Meta Description** section on `admin/pluscities_page.php`, with the
   auto-generated default shown as the field's own placeholder text so blank never looks like "nothing
   happens here." `admin/pluscities_sync.php` now uses a non-empty override when present, falling back
   to the exact same template otherwise — the template itself is never persisted, so a future copy tweak
   to it still reaches every page that never overrode it. **A real gap in this same new feature caught
   before it shipped wrong**: the new `edit_seo` action initially didn't bump the owning client's
   `site_rev` at all — `sync.php` reads these two columns live off the `pages` row (not a frozen
   revision snapshot), so the raw endpoint was already correct, but the production WordPress plugin only
   re-polls a page's head data when `site_rev` advances; without the bump, a real site would have kept
   serving its stale cached title/description forever. Fixed by bumping `site_rev` in the same action,
   matching `admin/pluscities_hub_edit_save.php`'s existing pattern for the same category of change
   (a per-page/per-client "settings" edit that takes effect immediately, not gated behind
   validate→approve→publish the way a content block edit is). Verified live end to end: set a real
   override on `elite-air-hvac`'s real live `mckinney-tx`/`ac-repair` page, confirmed the real production
   sync endpoint (hit directly with the client's real Bearer key) returned the override; cleared it and
   confirmed the endpoint fell back to the exact original template text; confirmed `site_rev` advanced on
   both the set and the clear.
7. **A related, smaller fix found in the same pass**: `niche_data_table` blocks showed literally
   nothing in the page editor — no content preview, no edit control that did anything, just a disabled
   empty textarea (the generic body-editor assumes every block has a `body` key; this one doesn't).
   `service_area` and `housing_stock` had the same dead-control problem. Added a real read-only table
   preview for `niche_data_table` (first 4 rows + a link to edit it where it's actually authored, the
   Niche Library) and a plain "auto-generated, nothing to edit" note for `service_area`; the generic
   editor now only renders at all when a block actually has a `body` key, so `housing_stock` (shape is
   `intro`+dataset values, no `body`) no longer shows a dead disabled button either.
8. ~~Client deletion ("Danger Zone") doesn't exist, despite the roadmap claiming it does~~ — **CLOSED
   2026-11-26.** Found during the Session 5 end-to-end check-walkthrough (building a real test client
   then trying to clean it up): no delete action of any kind existed in `pluscities_clients.php`/
   `_save.php`/`pluscities_client_overview.php`, though the roadmap had claimed since 2026-11-22 that a
   type-to-confirm Danger Zone action existed — likely lost in the 2026-11-25 client-workspace
   consolidation without being re-added. **Built for real** (not re-adding the old version, building it
   fresh): `pluscities_delete_client()` (`includes/pluscities_lifecycle.php`) moves
   `pluscities_clients/{id}.json` and its API secret into a new `PLUSCITIES_CLIENTS_DELETED_DIR`
   quarantine directory (gitignored, same reasoning as `pluscities_clients_secrets/`) rather than
   destroying them — soft delete, not a true wipe. Works because both
   `pluscities_client_ids_for_current_actor()` and `pluscities_actor_can_access_client()` glob/check
   `PLUSCITIES_CLIENTS_DIR` directly, so pulling the file out is sufficient on its own to make the client
   vanish from every list and access check — no second `is_deleted` flag needed anywhere. Page/block rows
   in `pluscities.db` are deliberately left untouched: unreachable the moment the client file is gone,
   fully restored (with nothing to regenerate) the moment the file is moved back. Server-side name
   verification is the real guard (`trim($confirm_name) !== $realName`), not just client-side JS — the
   panel's "Danger Zone" card (`admin/pluscities_client_overview.php`, Platform Admin only) adds a typed
   text field the JS also checks before submitting, but the server never trusts that alone. Verified
   live end to end: a wrong typed name is rejected with the file left untouched; an `agency_admin`
   session is rejected by the role gate specifically (isolated from a CSRF-token false-positive by fixing
   the session's own token first); the correct super_admin + exact name path moves both files into
   quarantine, the client vanishes from the list and both its own overview and its page's editor degrade
   to a graceful "not found" (no fatal error); restoring the files by hand brings the client and its page
   back immediately with zero regeneration needed, proving the "recoverable by hand" claim for real
   rather than just asserting it.
9. **A real infrastructure bug found and fixed, affecting real PlusCities data: the local dev server
   used for every panel test this session had been running as `root`, not `www-data`, since
   2026-11-24.** Every real form resubmission through it silently re-owned whatever file it touched back
   to `root` — the same class of bug already documented in memory for Meade Restoration, just recurring
   from a different source. Confirmed via direct `sudo -u www-data` write tests (not just `ls -la`
   ownership) that this had silently broken write access to 4 real, currently-active PlusCities files:
   `niche_blueprints/water-damage-restoration.json`, `niche_families/home-trades.json`,
   `compliance_presets/contractor.json`, and `pluscities_clients/elite-air-hvac.json` — meaning the real
   production Apache (which genuinely runs as `www-data`) would have silently failed to save any future
   edit to any of them. Fixed by re-owning all 4 to `www-data` and, more importantly, fixing the actual
   root cause: killed the root dev-server process and restarted it as `www-data`, so this can't recur
   from future testing. **Also caught a bug in this session's own new client-delete feature before it
   could ever bite in production**: `PLUSCITIES_CLIENTS_DELETED_DIR` (the quarantine directory
   `pluscities_delete_client()` creates) had itself been created root-owned by the same broken test
   session, which would have silently blocked any *future* real deletion from working at all — fixed the
   same way. A broader sweep of the rest of the webroot (Site Factory's own data, ~3,000 more files) was
   also done the same pass, out of scope for this PlusCities-specific doc — see memory
   (`project_pluscities_service_area_page_build`) for that detail.
10. ~~No domain-uniqueness check anywhere; no restore-from-quarantine UI~~ — **CLOSED 2026-11-29.**
    Found live, not hypothetically: a real client (`cornerstone-foundation-repair`, plugin already
    installed+working) got soft-deleted mid-session and replaced by a different new client (`test-2`)
    saved pointing at the exact same domain — item 8's quarantine mechanism had no way back except
    moving files by hand, and nothing anywhere had ever checked whether a domain was already taken.
    Both closed together (§3.8): client creation now rejects a duplicate domain by name; a "Deleted
    Clients" list + one-click Restore now lives on `pluscities_clients.php` (super_admin only),
    blocking the restore itself on a fresh id/domain collision with an active client.
11. **WP Builder's own site chrome isn't kept in sync when a site gets repointed to a different
    PlusCities client — real, recurring, confirmed NOT a PlusCities bug.** A WP Builder-created site's
    business name/tagline/city (`wpb_business_name`/`wpb_tagline`/`wpb_city`, plain WP options set once
    at site-creation time, `wp-plugin/wp-builder-site/wp-builder-site.php`) are completely independent
    of the PlusCities delivery plugin's own data. The demo domain `demo-foundationrepairco.q111.xyz` has
    been manually repointed across 4 different PlusCities clients this session (Cornerstone→test-2→
    test-a→test3, each via an API-key swap) — the plugin's own content (hub page, service pages) was
    confirmed correct every time, but the site's static header/footer kept showing "Cornerstone
    Foundation Repair / Serving Highland Village" regardless of which client actually owned the domain,
    since nothing ever re-runs `wpb_apply_site_options()` on a repoint. Same root-cause class as the
    pre-existing Astra-footer leftover-branding pending item on `demo-lawyer.q111.xyz`/
    `demo-insurance-agency.q111.xyz`. **Not fixed** — a real "repoint this site to a client" action
    (updating `wpb_business_name`/`wpb_tagline`/`wpb_city` alongside the API key, not just the key alone)
    would close this for good; today it's a fully manual `wp option update` per repoint.
12. **`admin/agency_overview.php`'s client count reads the wrong data model.** `$clientCount` still
    calls `lpc_list_clients()`/`lpc_load_client()` — the OLD retired LPC client tree (`CLIENTS_DIR`,
    `clients/{id}/data/client.json`), not `PLUSCITIES_CLIENTS_DIR`. Found 2026-11-29 while adding the
    agency-wide bulk-job banner (§3.2c), which was written against the real PlusCities data model from
    the start — the existing count is a separate, pre-existing bug, **not fixed in this pass** (out of
    scope for what was asked). Likely shows 0 (or a stale number) for any agency whose clients were all
    created after Stage 3's retirement (2026-11-23), i.e. every real agency today.
13. ~~`pluscities_niche_resolved()`'s own hand-maintained field whitelist is a standing process risk~~ —
    **CLOSED 2026-11-29 (§2.3j).** Found 2026-11-29 while auditing the `foundation-repair` climate-chart
    gap (§2.3i) for other instances of the same failure shape; already bit once before, with
    `wants_soil_snapshot` (§2.3g). Fixed at the root rather than patched around again: the function now
    spreads the raw (already defaults-merged) blueprint through first, then layers the computed fields
    on top with identical keys — a new blueprint field can no longer silently vanish because someone
    forgot to add a line here. Confirmed byte-identical for every previously-exposed key across all 7
    real niches before/after the change.
14. **PlusCities' own marketing site has no `foundation-repair` example, and its "dental" entry's slug
    has drifted from the real product niche_id.** `includes/wp_builder_profiles/pluscities.php` (the
    "Industries" page builder for PlusCities' own site) was never updated when `foundation-repair` was
    built (2026-11-28) or afterward. Found 2026-11-29 during the same audit as item 13. Lower priority —
    marketing copy, not a functional break in the product itself — not yet decided or actioned.
15. **`dental-practice` has the identical `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS` gap `foundation-repair`
    had (§2.3i) — this one is a confirmed decision, not an open gap.** `dental-practice`'s own
    `climate_chart_ids` is empty, so the missing table entry is never reached and nothing is broken.
    Asked directly whether to add a pre-emptive entry anyway; explicit answer, 2026-11-29: no — "dental
    is not a focus right now… let's leave it alone." Recorded here so a future reviewer doesn't mistake
    this for an overlooked instance of item 13's pattern.

## 6. Relationship to the old LPC system — RETIRED 2026-11-23 (historical section)

**The old LPC system no longer exists.** Everything below describes the relationship as it stood before
LPC Stage 3 retirement (`docs/lpc-stage3-retirement-scoping.md`) — kept here as history, since §7 below
still refers back to the shared-database lesson it taught, not because any of it is still live.

What was genuinely shared, and what happened to each piece at retirement: `admin/lpc_admin_layout.php`
(nav/chrome) — **kept**, now serves PlusCities + Site Factory only, all old-LPC nav items removed.
`includes/helpers.php`-style utilities, `admin/infra/lib/http.php`, the image plugins
(`plugins/image-data-chart/*`, `plugins/image-area-map/*`) — **kept**, were never LPC-specific to begin
with, just co-used. `includes/landing_page_clients_agencies.php` (billing/session engine) — **kept**,
renamed to `includes/agencies.php`, now PlusCities' own. `niche_profiles.php` and its reader
`landing_page_clients_ai.php` — **deleted**, not ported; `pluscities_niches.php` is now the only niche
system.

What was fully separate, and what happened: LPC's own standalone delivery server + WordPress renderer —
**deleted** (`wp-plugin/landing-page-client/`, the standalone delivery service on `2.24.196.58`, and its
data); PlusCities' server-side-render-and-sync model is unaffected and was never coupled to it. The
database (`fleet.db`-adjacent LPC state vs. `pluscities.db`) — moot, LPC's side is gone. Billing
(`stripe_client.php`) — was LPC-only at the time this was written, is **now PlusCities'** (via the
renamed `agencies.php`, kept shared on purpose, see the Stage 3 doc §1). The admin client-record shape —
`clients/*/data/client.json` (old-LPC) was **deleted** along with the real client it held
(`meade-restoration`, migrated to `pluscities_clients/meade-restoration.json` first); `pluscities_clients/
*.json` is now the only client-record shape.

`docs/lpc-vs-site-factory-boundary.md` and `docs/landing-page-clients-onboarding.md` — **both now
historical-only** per `CLAUDE.md`'s docs table; the code they describe (LPC's own delivery server, its
own renderer, the old onboarding wizard) has been deleted. Read `docs/lpc-stage3-retirement-scoping.md`
for what was retired and why; read this doc for current PlusCities state.

## 7. Relationship to Site Factory

Checked directly against the real code, 2026-11-23 — not assumed to mirror LPC's situation just because
both share this repo.

**Cleanly separate, confirmed in code:**
- **Database.** `admin/infra/state/pluscities.db` is a deliberately separate SQLite file from the fleet's
  own `fleet.db` — its own code comment in `admin/infra/lib/pluscities_db.php` says this split exists
  specifically to avoid repeating LPC's shared-database mistake (§6, `docs/lpc-vs-site-factory-
  boundary.md` §2). PlusCities got this right from day one; it didn't need a later fix.
- **Delivery/rendering.** PlusCities' server-side-render-and-sync model (`admin/pluscities_sync.php` +
  `wp-plugin/pluscities-delivery/`) vs. Site Factory's own in-house block renderer (`includes/blocks.php`)
  and theme/color system. No shared rendering code, by design — same reasoning LPC's renderer split uses.
- **Billing.** PlusCities touches no billing system at all (`includes/stripe_client.php` is LPC-only;
  agency billing fields exist on `client_agencies/*.json` but nothing wires them to Stripe yet — see
  `docs/pluscities-use-case-tests.md` UC14).
- **Client records.** `pluscities_clients/*.json` vs. Site Factory's own site/client data — intentionally
  never reconciled, same as LPC's `clients/*/data/client.json` split (§6).

**Not actually separate — the real finding, same unresolved problem LPC has:**
- **Anthropic API key.** One `.ai_key` file, one `ANTHROPIC_API_KEY` constant (`config.php`), used by Site
  Factory's content pipeline, PlusCities' writer (`includes/pluscities_writer.php`) and research
  (`includes/pluscities_research.php`), and LPC's own AI calls — all three businesses, one account, one
  quota.
- **OpenAI API key.** Same situation: one `.openai_key` file (`includes/openai_images.php`), shared by Site
  Factory's image generation and PlusCities' image pipeline (`includes/pluscities_images.php`).
- **DataForSEO.** Same situation again (`admin/infra/lib/keywords.php`) — and not hypothetical: PlusCities'
  own UC11 test (`docs/pluscities-use-case-tests.md`) hit a real HTTP 402 Payment Required on a keyword
  validation call, because Site Factory's own usage had drawn down the same shared account.

**The fix, scoped the same way it's already scoped for LPC (`docs/lpc-vs-site-factory-boundary.md` §2):**
give PlusCities (and LPC) their own Anthropic/OpenAI/DataForSEO credentials instead of sharing Site
Factory's. Same module code stays — `includes/anthropic.php`, `includes/openai_images.php`,
`admin/infra/lib/keywords.php` are reused correctly (see next point) — only the underlying account/key
changes per business. Mechanically trivial once someone creates and funds the accounts; not yet done for
either LPC or PlusCities.

**Fine to share, not a violation:** the module code itself. Reusing one well-built API client
(`includes/anthropic.php`, `includes/openai_images.php`, `admin/infra/lib/keywords.php`) across every
business that needs that service is the correct, explicitly endorsed pattern this whole codebase follows
(see CLAUDE.md's "API calls: one module per service, reused everywhere" rule and its own stated reasoning
— duplicated clients drift into different ones). The violation above is sharing the **account/credential/
quota** behind that module, not sharing the module. Also fine to share for the same reason: nav chrome
(`admin/lpc_admin_layout.php`), generic helpers (`includes/helpers.php`), `admin/infra/lib/http.php`, and
the image-rendering plugins (`plugins/image-data-chart/*`, `plugins/image-area-map/*`).

**The one deliberate exception:** the niche library. The underlying facts about a niche — what services
exist, seasonal/local relevance, research fields — are business-model-agnostic and should be written
once, with each system's own framing layer (referral-network vs. direct-operator, same distinction
`docs/lpc-vs-site-factory-boundary.md` §1 already draws for LPC) kept separately on top. This is the same
planned-but-not-yet-built item flagged there (§4) for LPC vs. Site Factory; it applies identically to
PlusCities' niche blueprints (`niche_blueprints/*.json`) vs. Site Factory's `niche_brief.json` — neither
has been reconciled with the other yet, and neither should be merged outright given the framing
difference, just eventually generated from one shared fact source.

## 8. Appendix — source-of-truth file index

| File | What it is |
|---|---|
| `admin/infra/lib/pluscities_db.php` | SQLite schema + connection |
| `includes/pluscities_lifecycle.php` | Page/block state machine, all lifecycle verbs |
| `includes/pluscities_writer.php` | Content generation per block classification |
| `includes/pluscities_research.php` | Fact-card research + dataset fetch |
| `includes/pluscities_validator.php` | The 13 compliance/quality checks |
| `includes/pluscities_niche_library.php` | Niche family/blueprint/preset resolution, incl. `always_city_blocks`/`happy_path_*_blocks` (§2.3a/§2.3c) |
| `includes/pluscities_bulk_pages_cli.php` | Detached worker for "Multiple pages" bulk creation (§3.2a) |
| `includes/pluscities_schema.php` | JSON-LD assembly, city-label resolution |
| `includes/pluscities_color_detect.php` | Brand color resolution precedence |
| `includes/pluscities_images.php` | Photo slot model |
| `includes/pluscities_area_map.php` | Furniture: real OSM basemap + nearby-towns (§2.3a) |
| `includes/pluscities_data_chart.php` | Furniture: Housing Snapshot chart from Census ACS (§2.3a) |
| `includes/pluscities_climate_chart.php` | Furniture: NOAA climate chart(s), multi-chart-per-niche (§2.3a) |
| `includes/pluscities_city_info.php` | Furniture: real Wikipedia photo + AI city narrative (§2.3a) |
| `includes/pluscities_users.php` | Agency Editor accounts |
| `admin/pluscities_sync.php` | The public delivery API (manifest/page/hub) |
| `wp-plugin/pluscities-delivery/pluscities-delivery.php` | The WP plugin (fetch/cache/place), v0.3.0 — now also self-reports version/theme/SEO plugin |
| `wp-plugin/pluscities-delivery/uninstall.php` | Clean-uninstall cleanup, added 2026-11-24 — deletes every option/transient the plugin ever created |
| `admin/lpc_admin_layout.php` | Shared nav/chrome + role-driven menu |
| `admin/login.php` / `agency_login.php` | The two remaining auth entry points (`client_login.php` deleted 2026-11-23, LPC Stage 3) |
| `admin/pluscities_clients.php` / `_save.php` | Client creation, first-page picker, impersonate/approval-toggle/cancel/suspend-site actions, site-live badge, plugin health line |
| `admin/client_portal.php` / `client_portal_page.php` | End Client's own screens, added/rebuilt 2026-11-24 |
| `admin/pluscities_page.php` / `_save.php` | Single-page block editor + lifecycle actions, Lock All/Unlock All |
| `admin/pluscities_page_diff.php` | Read-only revision compare view, added 2026-11-24 |
| `admin/pluscities_bulk_progress.php` / `_status.php` | Bulk page-creation progress screen + polling endpoint (§3.2a) |
| `admin/pluscities_pages.php` / `_save.php` | Bulk page table — approve/publish/unpublish/regenerate, city/service filters |
| `admin/settings.php` / `platform_settings_save.php` | Platform-wide settings — approval-gate toggles, cancellation grace period, plugin cache TTL |
| `config.php` | All `PLUSCITIES_*` path/dir constants |
| `pluscities_platform_settings.json` | The actual stored values for the Settings-page toggles above |
| `docs/PLUSCITIES_FEATURE_SPEC.md` | Original design intent/roadmap (not as-built) |
