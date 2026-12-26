# Building a Niche Blueprint

**UPDATE 2026-12-05 (Block Library redesign, steps 1-5):** several things below changed the same
day. Read this before following the sequence further down.
- **Step 1a (drivers + angles + main service) is RETIRED — skip it entirely.** The whole
  `drivers[]`/`angle`/`dual_visual`/`chosen_visual_drivers` mechanism it describes was deleted
  (step 4), not disabled — the Niche Library UI for it is gone. Per-service block control is now
  **Block Library's Service Overrides**: a plain flip-off checkbox per block, per service, no driver
  list to author. Marking a `main` service (still required — `pluscities_niche_validate_main_
  service()`) is the only piece of step 1a still relevant, and it's unrelated to drivers — it just
  picks which service gets the larger page-recipe target.
- **Step 4 (the `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS` table)** no longer silently zeroes out every
  chart for an unmapped niche — `pluscities_climate_chart_folder()` now falls back to the niche's own
  ID if it has no entry in that table (step 1). Still worth an explicit, deliberate mapping if a
  niche's own ID folder doesn't actually exist yet, but a forgotten entry is no longer a silent,
  completely broken state the way it was when this step was written.
- **Chart assignment has a real screen now** — the new **Data Charts** admin tab (step 1) is the one
  real place to assign/unassign a chart to a niche (catalog, add/edit/delete), replacing hand-editing
  `climate_chart_ids[]`'s raw JSON as the only way to do it.
- **The field table below is trimmed** — `blocks_off[]`/`service_blocks_off[]` are still niche-level
  fields on this same Niche Library form, but the family-level fields this doc's "what's inherited for
  free" section describes (the block pool, always-on blocks, happy-path picks) moved to **Block
  Library** (step 5) — Niche Library's own family form no longer edits them at all.
- **Removing a service now warns** (step 7) if it still has real live pages, instead of silently
  letting it drop out of tracking with no notice.

What a "niche blueprint" actually is, field by field, how it's built, and how it fits into the
Niche Library → client → page chain. Written 2026-11-26, prompted by planning the "Lawyer" niche
(the real legal niche named in `docs/pluscities-niche-roadmap.md`) — that worked example is used
throughout below because it surfaces real judgment calls a home-trades niche never did.

## What it is

A niche blueprint is one real file, `niche_blueprints/{niche_id}.json`, authored through the Niche
Library admin screen (`admin/pluscities_niches.php`, "Niche Blueprints" card — platform-owner only).
It's the middle layer of a 3-level hierarchy:

```
FAMILY (hand-authored, fixed — home-trades/legal/medical-wellness/professional-services)
  sets the baseline every niche in it inherits: block pool, always-on blocks,
  happy-path default picks, compliance preset, approved sources, radius
         │ inherits + overrides
         ▼
NICHE BLUEPRINT  ◄── this doc is about building one of these
  adds what's actually niche-specific: real services with real validated
  keywords, a denylist against the family's pool, a shared reference table,
  research topics, trust-bar items, photo slots
         │ pluscities_niche_resolved($niche_id) — the ONE merge function
         ▼
CLIENT  →  PAGE (one per city × service)
```

**Update, 2026-11-27**: `lawyer` (`legal`) and `insurance-agency` (`professional-services`) have since
been built — the worked example below still walks through building "Lawyer" as a from-scratch
exercise (useful as a tutorial regardless), but it's no longer literally the first niche either family
has had. 6 real niches exist today total: `hvac`, `water-damage-restoration` (`home-trades`),
`dental-practice`, `med-spa` (`medical-wellness`), `lawyer` (`legal`), `insurance-agency`
(`professional-services`).

**Update, 2026-11-28**: `foundation-repair` (`home-trades`) built — 7 real niches exist today. This
build is what surfaced the missing "source the image" step added to the sequence below (step 3):
the niche went through authoring, keyword validation, and a full 15-page real client build with
nothing flagging that `image_slots.hero` had no actual file behind it, until a published page was
visually inspected and had no hero photo.

**Update, 2026-12-25**: `dental-practice` taken from its original 2-service shell (`teeth-cleaning`,
`emergency-dental`, neither keyword-validated, zero real clients) to a genuinely built-out 9-service
niche, relabeled "High-Value Dental (Implants, Emergency, Dentures)" to match the real research behind
it. `teeth-cleaning` dropped (commodity pricing doesn't fit this niche's per-patient-value pitch);
`dental-implants` (main), `all-on-4-dental-implants`, `implant-supported-dentures`, `emergency-dental`
kept/added first, then `root-canal`, `wisdom-teeth-removal`, `tooth-extraction`, `bone-grafting`,
`gum-disease-treatment` added after a real competitive check against 12 real DFW implant/oral-surgery
practices confirmed the lineup matches what the market actually offers (and surfaced the 2 that were
missing — bone grafting and periodontal treatment both appeared in several of those 12 practices'
own service menus). All 9 got real per-service photos via the new Generate AI Photo button (step 1b).
First real client built in this niche: `apex-dental-institute` (`apexdentalinstitute.com`, agency
`scotts-agency`), 9 Raleigh-Durham Triangle cities × the first 4 services = 12 pages, city research run
for real. Keyword validation is still genuinely blocked for this niche (and project-wide) — no
DataForSEO/Ahrefs credentials exist anywhere in this environment, confirmed by checking for the actual
config file, not assumed.

**Update, 2026-11-29**: the SAME `foundation-repair` niche turned out to have a second, separate
silent gap — this one in `climate_chart_ids`, not `image_slots` — found a day later while reviewing a
live page and noticing zero chart images rendered anywhere. Added as a new required step (step 4)
below: `climate_chart_ids[]` isn't actually enough on its own to make charts render — a niche also has
to be added by `niche_id` to `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS`
(`includes/pluscities_climate_chart.php`), a second, separate hardcoded table nothing in the Niche
Blueprints admin form touches. `foundation-repair` had `climate_chart_ids` fully populated (6 real
chart types) and was still generating nothing, because that table only had 2 entries
(`water-damage-restoration`, `hvac`) before this was found. No error anywhere — `pluscities_ensure_
climate_chart()` just returns early when the niche_id isn't in the table. Fixed by adding `'foundation-
repair' => 'water-restoration'` (foundation movement is driven by the same soil-moisture/rainfall
cycles water-restoration's chart set already covers, and every one of foundation-repair's chart_ids
already had a definition in that folder), then backfilling both of the one real client's cities by
hand. `dental-practice` has the identical gap in that same table — left alone, by explicit decision,
because `dental-practice`'s own `climate_chart_ids` is empty, so it never reaches the missing lookup;
not something to fix pre-emptively for a niche that isn't using the feature.

## What's inherited for free — zero new work

Everything the family already defines gets inherited automatically the moment
`pluscities_niche_resolved()` runs — no niche-level configuration needed for any of this:
- The block pool (`default_city_blocks`/`default_service_blocks`)
- Always-on blocks (never pickable, auto-included on every page)
- Happy-path default picks (pre-checked "Recommended" blocks — shipped 2026-11-26, see "Family to
  Default Blocks")
- Compliance preset (unless overridden — see below)
- Approved sources, default radius

This is why `hvac` and `water-damage-restoration` were cheap to build: both inherit an already-proven
`home-trades` family shape. `legal` has never had this inheritance actually exercised by a real
niche, so building "Lawyer" is the first real test of whether that family's shape (inherited straight
from home-trades' structure during the 2026-11-26 consolidation) actually fits a law firm.

## The real fields that need authoring (`pluscities_niche_defaults()`, `includes/pluscities_niche_library.php`)

| Field | What it is | For "Lawyer," concretely |
|---|---|---|
| `schema_subtype` | The real schema.org type for JSON-LD | `Attorney` or `LegalService`, not generic `LocalBusiness` |
| `service_noun` / `local_angle` / `seasonal_calendar` | Shared facts used across prompts/content | e.g. "legal representation," a real local-authority angle, real filing-deadline seasonal patterns |
| `services[]` | The keyword backbone — `{slug, label, primary_keyword, primary_keyword_data:{volume,kd,cpc,score}, secondary_keywords}` per service, validated once via `pluscities_validate_service_keyword()` against real Ahrefs/DataForSEO data | The 15 practice areas already planned in the roadmap doc (personal injury, DUI, criminal defense, family law, divorce, traffic tickets, real estate, estate planning, bankruptcy, immigration, workers' comp, employment law, business/corporate, civil litigation, tax) |
| `blocks_off[]` / `service_blocks_off[]` | Denylist trimming this niche's pool below the family default | Family already drops contractor-specific blocks; this niche may want to trim further once real content proves something doesn't fit |
| `niche_table` | ONE shared reference table, same content on every page in the niche | **The hardest field for Lawyer specifically** — home-trades' table worked because every service was mechanically similar (repair cost ranges, timelines). Personal injury, bankruptcy, and tax law don't share a table that means anything across all 15 — may need to be much thinner than other niches', or rethought entirely |
| `research_topics` / `custom_research_fields` | Which family research topics this niche actually uses, plus any niche-specific research questions | |
| `trust_bar_items[]` | Real trust/verification copy shown in the trust bar furniture | Law-firm-appropriate trust signals, not a home-trades license badge |
| `image_slots[]` | One stock photo per slot, shared by every client in the niche until they upload their own | Needs genuinely different concepts than home-trades (no "technician in a van") — attorney/office-type imagery |
| `safety_toolkit_items[]` | 5 trust/verification org cards (3 shown per client, deterministic) | **Questionable fit** — this is a home-trades-shaped concept ("Homeowner Safety Toolkit"); doesn't obviously map to "find a lawyer" at all |
| `climate_chart_ids[]` | Which real NOAA chart types render as furniture — edited on the **Data Charts** admin tab since 2026-12-05 (step 1), not hand-edited JSON | `legal` inherited `climate_data` as an always-on block straight from home-trades — is weather data genuinely relevant to a law firm page, or is this an inherited mismatch nobody's checked yet (same class of issue already found and fixed for `medical-wellness`)? A niche with no entry in the separate `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS` table now falls back to its own niche ID (step 4 below) rather than silently rendering zero charts — still worth an explicit mapping if that's not a real folder yet. |
| `wants_soil_snapshot` | Boolean — shows the real USDA soil/shrink-swell furniture card (`includes/pluscities_soil_snapshot.php`) when true, now including a real sibling-city cross-link when two of a client's cities share the same real soil unit and both have a live page | Added 2026-11-28, true only for `foundation-repair` so far — unlike every field above, this one genuinely is niche-specific (soil behavior directly causes foundation movement), not something to default on for an unrelated niche just because it's easy to |
| `compliance_preset_override` | Override the family's compliance preset | `legal` currently points at the `contractor` preset (banned phrases/validator rules built for home-trades). A real law firm needs real, different rules — attorney-advertising disclaimers, no-guarantee-of-outcome language — this probably needs a genuinely new preset, not a reused one |
| `radius_minutes_override` | Override the family's default service radius | |
| `blog_topics[]` / `match_keywords[]` | Auto-blog topic pool; LPC-only industry auto-match | |

**Update, 2026-11-29**: the driver-authoritative model shipped (`docs/pluscities-niche-to-page-
architecture.md`) — for `foundation-repair` only so far, opt-in per niche. Each service can now carry a
real `drivers[]` list (3+ local-fact driver keys, in priority order, each with an optional `angle`
framing hint — required when 2+ services share a driver), a `dual_visual` flag, and exactly one service
flagged `main`. A niche with no drivers authored on any service behaves exactly as before this shipped —
nothing here is required to keep building niches the old way.

**Update, same day**: two more per-service additions (folded into the sequence below as step 1b), plus a
real Build Checklist (step 7) — the exact 6 items in "How it's actually built" below, now auto-checked
live in the Niche Library instead of prose to remember by hand. **Update, later the same day**: once
`foundation-repair` proved every service can realistically get a real photo and a reviewed diagram
choice, step 1b's two items became real requirements, not optional polish — the checklist now fails a
niche that's missing either, the same way it already failed one missing a hero image file or a climate-
chart mapping.

**Update, 2026-11-29 (later still)**: a 10th checklist item, "Research automation wired," briefly existed
here as part of an auto-research trigger — built, production-tested, and fully reverted the same day
(see `docs/pluscities-niche-to-page-architecture.md`'s research-automation addendum). The checklist is
back to the original 9 items. What was kept from that same day's work: the `≥3 qualifying drivers` hard
refusal was dropped from page creation — a niche's services still need real drivers authored via step 1a
to get real local differentiation, but a page no longer gets thrown away outright for falling short of
the count; the shortfall just shows as an informational note instead.

**Update, 2026-12-01**: `lawyer` — this doc's own worked example, written back when it was still only
planned — is now the real case study it was always meant to become. Step 1a (assign drivers + angles +
mark a main service) was actually applied to it for the first time: `real-estate-law` and `bankruptcy`
each got the existing `house-age`/`census_acs` driver (home value + homeownership rate — genuinely
relevant *resolution-context* for those two practice areas specifically, achievable with zero new fetch
code since the data is already pulled for every city), and `personal-injury` was marked the niche's
required `main` service (none was set before — `pluscities_niche_validate_drivers()` requires exactly
one the moment a niche has any services at all, step 1a's own save-time check). A real content-fit
principle came out of deciding which of lawyer's other 13 services should NOT get a driver: real local
data splits into "prevalence data" (how common is this problem here — good for home-trades, where the
visitor is still assessing their own risk) vs. "resolution-context data" (facts that are literally part
of the matter being handled — good when the visitor already knows their problem and is evaluating a
provider). Prevalence-style drivers (local crash/DUI-arrest/crime-rate/divorce-rate statistics) were
explicitly considered and rejected for `personal-injury`/`dui`/`criminal-defense`/`family-law`/`divorce` —
not for a profiling-optics reason, but because someone searching for a DUI lawyer already knows their
situation; telling them how many other people share it doesn't help them evaluate the firm. The same
session applied the identical driver/main-service work to `insurance-agency` (`home-insurance` got a
`hazards` driver instead — insurance genuinely benefits from local risk data, since someone shopping for
coverage is still assessing their own risk, closer to home-trades' framing than to legal's) and
deliberately declined to add any driver to `med-spa` — its 10 elective/comparison-shopping treatments are
a third category distinct from both, where reusing Census data would repeat the exact "technically local
but doesn't help evaluate the provider" mistake just caught for lawyer.

**Also found this same day**: step 1a's own `main`-service requirement had never been backfilled onto
niches built before it existed (2026-11-29) — `med-spa`, `water-damage-restoration`, `hvac`, and
`dental-practice` all had zero services marked `main`, meaning any further edit to any of those 4 niches
through the real Niche Library form would hard-fail outright with "No service is marked as the Main
Service — pick exactly one," invisible until someone actually tried to save one. Not something the Build
Checklist (step 7) catches either — fixed as pure metadata (one `main: true` flag each, zero content/page
impact), but worth adding to step 1's own checklist description: a niche authored before 2026-11-29 isn't
automatically safe from this requirement just because it predates it.

**A real robustness fix relevant to step 6 ("build one real client")**: bulk-building pages (step 6, or
the Add Page/wizard bulk modes it reuses) concurrently with a Research run against the same client used
to crash the WHOLE bulk job on a SQLite "database is locked" error with zero result recorded for anything
— found live while building out `insurance-agency`'s missing pages. Fixed 2026-12-01 in
`includes/pluscities_bulk_pages_cli.php` and `includes/pluscities_research_cli.php` (per-item try/catch,
so one collision now fails only that one city/service combo) plus a `busy_timeout` bump in
`admin/infra/lib/pluscities_db.php` (5s → 15s) — see the Roadmap tab's 2026-12-01 entry. Running a bulk
build and a Research job against the same client at the same time is still not recommended, but no longer
destroys the whole batch if it happens.

## How it's actually built (the real sequence, same for every niche)

1. **Author the blueprint** through the Niche Blueprints admin form — `niche_id`, `family_id`,
   `schema_subtype`, and every field above. Saved via `pluscities_niche_save()` (atomic write,
   deep-merged against defaults — never hand-edit the JSON directly).
1a. **RETIRED 2026-12-05 — the "assign drivers + angles per service" half of this step no longer
   exists; only "mark the main service" is still real.** This step originally described authoring a
   `drivers[]` list per service to control which chart/text-block/framing it got — that whole
   mechanism was deleted (Block Library redesign step 4), not just hidden; there's no UI for it
   anymore. If a service needs a block turned off for itself only, that's Block Library's Service
   Overrides now (a flip-off checkbox, no list to author or reorder). **Still required, unchanged:**
   pick exactly one service as `main` — it gets the larger page-recipe target (more blocks, more
   words) than every other ("secondary") service; `pluscities_niche_validate_main_service()` refuses
   a save with zero or 2+ services marked `main` the moment the niche has any services at all.
1b. **Give every service its own photo (required, not optional — reversed 2026-11-29).** As of
   2026-12-25, click **Generate AI Photo** directly on that service's box in the Niche Library — no
   free-text prompt field; the prompt is built automatically from the service's own label + the
   niche's `service_noun`, with the same explicit no-logo/no-brand-name/no-text/no-people constraint
   every other niche-default image in this engine uses (`admin/pluscities_niches_save.php`'s
   `generate_service_photo` action). Dragging/uploading a real stock photo instead still works exactly
   as before (`upload_service_photo`) — generate is a second option, not a replacement. It has to be
   that service's OWN photo either way, not left sharing the niche-wide default. The niche-wide
   fallback still exists and still renders if a photo is genuinely missing (never a broken page), but
   the Build Checklist fails this niche until every service has one — a niche isn't "done" with shared
   generic photos everywhere. **A real bug found building this, 2026-12-25**: the Build Checklist's
   "Per-service photos" item only ever read the legacy singular `services[].photo.default_image_path`
   field — a photo set via either `upload_service_photo` or the new `generate_service_photo` (both
   write the current `services[].photos.hero.default_image_path` shape) rendered correctly on the page
   but still showed as "fail" on the checklist. Fixed in `pluscities_niche_build_checklist()`
   (`includes/pluscities_niche_library.php`) to check both shapes, same precedence the admin UI's own
   render already used — don't be surprised if an older niche still carries the legacy singular field
   on some services; both are read correctly now. **The "deliberately reviewed diagram choice" half of this step, present when it
   was written, is gone as of 2026-12-05** — it depended on the now-deleted `chosen_visual_drivers`
   dropdown; the Build Checklist's matching "Diagram choice reviewed" item was removed the same day
   (9 items down to 8). Which chart(s) a service's pages show is no longer a per-service choice to
   review here at all — every registered visual (housing/climate/soil) renders unconditionally
   whenever its block is on, so there's nothing left to pick.
2. **Validate each service's keyword** — `pluscities_validate_service_keyword()`, one real API call
   per service against a real provider (Ahrefs/DataForSEO), writes `primary_keyword_data` with real
   volume/KD/CPC/score. This is what makes `services[]` real instead of guessed.
3. **Source a real photo for every declared `image_slots` entry**, saved to the exact
   `default_image_path` the blueprint declares (e.g. `niche_default_images/{niche_id}/hero.png`) —
   AI-generated (`openai_images_generate()`) or real stock, either is fine, but the file has to
   actually exist at that path before this niche is done. This step is easy to skip silently: a
   missing file doesn't error anywhere, it just degrades to no image on every page in the niche
   (`pluscities_resolve_image_url()` returns `null` when the file isn't there) — found live
   2026-11-28 building `foundation-repair`, where this step was skipped and nobody noticed until a
   real published page had no hero photo. **A niche is not done until this file exists on disk —
   verify it with `file_exists()`, don't just trust that the path was declared.**
   When generating via AI, explicitly prohibit logos/brand names/text in the prompt — the first
   `foundation-repair` generation came back wearing a real national competitor's ("Groundworks")
   actual logo, uniform branding, and van livery, because that imagery is so strongly associated
   with the trade in the model's training data that an unqualified prompt reproduced it outright.
   Always inspect the generated image directly before saving it, the same discipline as any other
   AI-written content in this engine — don't assume a clean generation.
4. **Assign charts to this niche on the Data Charts admin tab (added 2026-12-05, Block Library
   redesign step 1)** — the real catalog of every data-driven chart and the one real place to
   assign/unassign one to a niche, replacing hand-editing `climate_chart_ids[]`'s raw JSON as the only
   way to do this. **The silent-failure risk this step originally warned about is mostly closed**:
   `pluscities_climate_chart_folder()` (`includes/pluscities_climate_chart.php`) now falls back to the
   niche's own ID when `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS` has no entry for it, instead of the old
   behavior (`pluscities_ensure_climate_chart()` returning early, zero charts, no error anywhere) —
   found live for `foundation-repair` 2026-11-29, a full day after the niche was otherwise considered
   done, which is what prompted the fallback. Still worth an explicit, deliberate mapping in that table
   if this niche's own ID folder (`plugins/image-data-chart/niches/{niche_id}/`) doesn't actually exist
   yet and a legacy folder (`water-restoration`, `appliance-repair`, `mold-remediation`, `pest`) is a
   closer real fit — but a forgotten mapping is no longer a silent, completely broken state.
5. **Verify the resolved shape** — `pluscities_niche_resolved($niche_id)` should return the expected
   `city_blocks`/`service_blocks`/`always_*`/`happy_path_*` with nothing surprising, before any real
   client is created against it. **Caution, not a per-niche step**: this function also has its own
   hand-maintained whitelist of which blueprint fields get passed through to callers at all — a field
   added to a blueprint's JSON that isn't also added to this function's own return array will silently
   vanish for EVERY niche, not just the one being built (this already happened once, with
   `wants_soil_snapshot`). Worth rereading the function itself when adding a genuinely new blueprint
   field, not just when authoring a niche using existing fields.
6. **Build one real client** in the niche (through the real New Client wizard, not hand-authored) to
   prove the whole chain actually produces a sensible page — this is where mismatches like the ones
   flagged above for Lawyer (climate chart, safety toolkit, niche_table) actually surface, the same
   way `medical-wellness`'s `housing_stock`/`climate_data` mismatches were found by direct review, not
   by inspecting the schema alone.
7. **(New) Check the live Build Checklist**, right there in the Niche Library edit screen for this
   niche (`pluscities_niche_build_checklist()`, `includes/pluscities_niche_library.php`) — this is
   literally steps 1-6 above, auto-checked instead of remembered by hand, specifically because steps 3
   and 4 have each already failed silently once in production (a missing hero image file, a missing
   climate-chart niche mapping, both found only by a human looking at a live page afterward). **8 real
   items as of 2026-12-05** (was 9 before the driver system's "Diagram choice reviewed" item was
   deleted along with it, step 4): blueprint authored, main service, keywords validated, image files
   exist, per-service photos, climate chart mapping, resolved-shape sanity, real client built. Applies
   the same way to every real niche — nothing here is conditional on anything from the retired
   drivers[]/angle/dual_visual mechanism anymore. Running this checklist against real niches with
   services immediately surfaced a real, previously-unknown gap this way: `hvac`'s services had never
   actually had their keywords validated (step 2 above) — a finding the checklist caught, not something
   anyone had noticed by reading the schema.

## How it fits into the client and the page

A client (`pluscities_clients/{client_id}.json`) just points at one `niche_id` — nothing about the
client record itself encodes family/niche-level block configuration; that's deliberate (the Niche
Library owns 100% of it, so changing a niche's shape automatically reshapes every client in it, not
just new ones created after the change). A page is one city × one service from the niche's
`services[]`, built via `pluscities_create_page()`, which reads the fully-resolved niche (spine +
always-on + the agency's picks, now pre-filled from happy-path) and the niche's own `niche_table`/
`image_slots`/etc. directly. Building the blueprint well is what determines whether every single page
in the niche — current and future, one client or a hundred — actually makes sense, since nothing
downstream re-decides any of this per page.
