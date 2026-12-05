# PlusCities — Niche-to-Page Architecture

**UPDATE 2026-12-05: the driver-authoritative system this entire doc describes is RETIRED — this
file is now historical record, not current behavior.** Block Library redesign step 4
(`docs/pluscities-block-library-redesign.md`) deleted `pluscities_resolve_page_drivers()`,
`services[].drivers[]`/`angle`/`dual_visual`/`chosen_visual_drivers`, and the driver-ordered
visual-selection logic (§3 below) entirely — not disabled, removed from the codebase. What replaced
each piece:
- **Which blocks a service gets** — Block Library's Service Overrides (step 3), a plain flip-off
  checkbox per block per service, not an algorithmic resolution from a driver list.
- **Which chart(s) a page shows** — every registered visual (housing/climate/soil) now renders
  unconditionally whenever its anchor block is on the page, full stop — no per-service cap, no
  ordering, no `dual_visual` exception needed, because there's no competition left to resolve.
- **Per-service content "angle" framing** — removed outright, not replaced; every writer prompt
  already treated a missing angle as "no change from today," same as every niche that never adopted
  one experienced the whole time this mechanism existed.
- **The ≥3-real-drivers build gate / `driver_note`** — already gone before this (see the 2026-11-29
  addendum lower in this file) — nothing left to update there.
- **`admin/pluscities_niche_info.php` (Niche Information)** — the admin tab this doc's "What this
  changes" section says shows driver data was itself deleted 2026-12-05 (step 5) — redundant once
  Block Library grew niche/service-level views.

Sections 1-3 and 6, the "What this changes in the existing admin/docs surface" section, and every
mention of `drivers[]`/`angle`/`dual_visual`/`chosen_visual_drivers`/Niche Information anywhere below
describe that retired system as it existed 2026-11-29 through 2026-12-05 — kept for historical
record (same reason the reverted research-automation addendum further down was kept, not deleted),
not a guide to current behavior. Section 4 (Regions) was never implemented at all — pure proposal,
confirmed via a direct code search, still open if ever wanted. Read
`docs/pluscities-block-library-redesign.md` and `docs/pluscities-system-reference.md` for current
reality.

---

**Update, 2026-12-01: visual selection simplified, `dual_visual`/`chosen_visual_drivers` removed.**
Comparing a real `foundation-repair` demo page against a live competitor surfaced that the page showed
zero actual chart images (only the text-based soil card) despite housing-age and climate data both
being real and available for that city — traced to `chosen_visual_drivers`/`dual_visual` deliberately
capping the page at 1 "favorite" chart and suppressing the rest, even when they had real data to show.
Removed the cap and the override entirely: `pluscities_resolve_page_drivers()`'s `visual_plan` is now
simply every driver in a service's list that has real data for the given city AND maps to a chart —
no picking, no competing, no per-service dropdown to maintain. This is the same one rule every other
niche's blocks already followed (block picked = its content shows); `foundation-repair` was the only
niche that had built a second, separate mechanism on top of it. The Niche Library's "Diagram Choice" UI,
its save-handler fields, the validator checks against it, and the "Diagram choice reviewed" checklist
item are all gone — nothing to configure, nothing to review. `services[].drivers[]` itself is
unchanged — it still decides, per niche, which local-fact drivers a service uses at all; only the
downstream "which one gets to be a picture" logic was removed. The sections below describing
`chosen_visual_drivers`/`dual_visual` are left as historical record of what was built 2026-11-29 and
later reverted — not current behavior.

**Also 2026-12-01: 2 more real niches adopted `drivers[]`, no longer "foundation-repair only."**
`lawyer` (`legal` family) gave `real-estate-law` and `bankruptcy` each the existing `house-age`/
`census_acs` driver (home value + homeownership rate — genuinely relevant *resolution-context* for a
real-estate transaction or a bankruptcy means test, not a generic reuse); `insurance-agency`
(`professional-services` family) gave `home-insurance` a `hazards` driver (local risk data — someone
shopping for home insurance is still assessing their own risk, a closer fit to home-trades' framing than
to legal's). Both niches also got a real `main` service for the first time (`personal-injury` for
`lawyer`, `home-insurance` for `insurance-agency`) — `pluscities_niche_validate_drivers()` requires
exactly one the moment a niche has any services at all. A real content-fit principle came out of this
work, worth recording here since it governs which drivers get added to which niche going forward: real
local data splits into "prevalence data" (how common is this problem here — fits home-trades, where the
visitor is still assessing their own risk) vs. "resolution-context data" (facts that are literally part
of the matter being handled — fits legal/insurance, where the visitor already knows their problem and is
evaluating a provider). Prevalence-style drivers (local crash/DUI-arrest/crime-rate/divorce-rate
statistics) were explicitly considered and rejected for `personal-injury`/`dui`/`criminal-defense`/
`family-law`/`divorce` on exactly this basis — see `docs/pluscities-building-a-niche-blueprint.md`'s own
2026-12-01 update for the full writeup, including why `med-spa` deliberately got no driver at all (a
third category, elective/comparison-shopping, where neither prevalence nor resolution-context data
applies cleanly). `hvac`, `water-damage-restoration`, `dental-practice`, and `med-spa` remain untouched —
none of this engages until a niche's services get a real `drivers[]` list authored through the Niche
Library.

**Status: built and shipped, 2026-11-29, for `foundation-repair` first; `lawyer`/`insurance-agency`
followed 2026-12-01 (1 service each, see above).** Read `docs/pluscities-system-reference.md` first for
the full as-built baseline this extends. Read `docs/pluscities-building-a-niche-blueprint.md` for the
niche-authoring process this adds new steps to. See memory `project_pluscities_architecture_completion_scope`
for the decision trail.

**Follow-up, same day: per-service photos, explicit diagram choice, and a general niche-build
checklist.** Three real gaps found right after the above shipped, reviewing whether Niche Library/Niche
Information/Block Library still worked together: (1) every service in a niche shared exactly one
fallback photo — a generic photo for one service could show on an unrelated service's pages; (2) which
chart a page shows was purely implicit (driver list order), never a deliberate, reviewable choice; (3)
"is this niche done" lived only as prose someone had to remember to follow, the same class of gap that
already caused 2 real silent failures (a missing hero image file, a missing climate-chart mapping).

Closed, 2026-11-29:
- **`services[].photo`** — one optional photo per service (`{default_image_path}`), uploaded via a
  drag-and-drop zone in the Niche Library (`admin/pluscities_niches.php`, scoped down from Pic Drop's
  full real/AI/propagation system to just the drop-and-auto-save ergonomics — nothing to propagate here,
  each service's photo is fully self-contained). Resolved by the new
  `pluscities_resolve_service_image_url()` (`includes/pluscities_images.php`), tried first by the Hero
  render case (now threaded a `?string $service_key` parameter through `pluscities_render_block()` and
  both real render-loop callers), falling back to the niche-wide `hero` default exactly as before when a
  service has no photo of its own — zero migration needed, every niche behaves identically until a
  photo is actually uploaded for a specific service.
- **`services[].chosen_visual_drivers`** — an explicit, dropdown-picked (not free-text) 0-2-entry
  override of which qualifying driver's chart wins, validated at save time (must be one of that
  service's own drivers, must actually have a chart, can't exceed the service's visual cap). Spliced
  into `pluscities_resolve_page_drivers()`'s `visual_plan` computation via `array_intersect` against the
  drivers that actually qualified for the city — a chosen driver with no real data for a given city
  degrades to the next-best qualifying driver automatically, confirmed live, never a broken/empty chart.
- **`pluscities_niche_build_checklist()`** (`includes/pluscities_niche_library.php`) — a real, live,
  auto-computed 9-item checklist rendered in the Niche Library's edit screen for **every** real niche,
  not just `foundation-repair`. A niche with zero driver-equipped services shows the driver/diagram
  items as a genuine, visible warning ("recommended for every niche"), never silently hidden — this is
  the general "does this niche have what it needs" standard the project wanted, replacing prose in
  `docs/pluscities-building-a-niche-blueprint.md` that was easy to forget to check by hand. Running it
  live against the 3 real niches with services surfaced a genuine, previously-unknown finding: **HVAC's
  services have never had their keywords validated** — found by the checklist itself, not a design
  exercise.

**Second follow-up, same day: `foundation-repair` fully finished, and the checklist's two softest items
made real requirements.** All 10 services now have a real per-service photo (AI-generated via the
existing `openai_images_generate_many()` module, same discipline as every other niche-default image in
this engine — explicit no-logo/no-brand-name/no-text constraints in every prompt, each one visually
inspected before saving, given this exact niche's own prior incident with an unqualified prompt
reproducing a real competitor's branding) and a deliberately reviewed diagram choice — the resolved
default for each was checked against that service's real story first (soil for ground-movement repairs,
house-age for era-driven ones, climate for moisture/water-intrusion issues) before being accepted and
made explicit, rather than left as "happens to default correctly." Distribution across all 10: 4 soil, 3
housing, 3 climate charts — reasonably even, not skewed to one chart.

**Per-service photos and diagram-choice review are now hard requirements (`fail`, not `warn`) in
`pluscities_niche_build_checklist()`** — reversed from the original "soft tracker, never fails" design
once `foundation-repair` proved every service can realistically have its own finished photo and
reviewed chart. Driver *adoption* itself stays optional per niche (a niche with zero driver-equipped
services still shows that item as a `warn`, not a `fail`) — but once a service has a chart-capable
driver, finishing it is no longer optional. Confirmed: `foundation-repair` is 9 of 9 checklist items
`pass`; `hvac` (no drivers adopted) correctly shows a hard `fail` on per-service photos (required
regardless of driver adoption) alongside a softer `warn` on diagram review (not yet applicable there).

**Confirmed already correct, no change needed**: hero image alt text already includes both the service
and the city, and already varies per page — it's the same deterministic `"{Service} in {City}, {ST}"`
string already forced onto the hero heading (§3.7), reused verbatim as the `alt` attribute. Verified
directly against a real rendered block before concluding this needed no fix.

**Two real implementation details that differ from the original plan below, found while building it:**
- The always-on trim (§6) doesn't rank by the family's `happy_path_*` lists — those lists structurally
  exclude always-on blocks (they're subtracted from the pool before happy-path is computed), so there's
  no ranking signal there for always-on entries. It uses the family's own `always_city_blocks`/
  `always_service_blocks` list order instead (filter for real data first, then take the first 1) — same
  "list order = priority" convention driver lists already use.
- Pool-membership validation in `pluscities_create_page()` only runs for a `legacy` service now — a
  drivers-equipped service's picks come from the resolver itself (correct by construction) and may
  legitimately include a block that's always-on for the family (e.g. `house-age` → `housing_stock`,
  which is always-on for home-trades, not in the pickable pool) — validating those against the pickable
  pool would wrongly reject them.

## The one idea everything below implements

A niche blueprint already lists drivers per service (`slab-repair: drivers: [house-age, utilities,
soil]`). Today that list only decides which text blocks get picked. **Everything in this doc makes that
one list the single source of truth the rest of the page-build reads from** — not five separate
mechanisms that happen to look related. From one per-service driver list should flow:

1. Which local-fact text blocks appear
2. Which single chart/visual appears (not a fixed per-niche flag)
3. How that block is framed for *this* service specifically (the "angle")
4. Which services/FAQs apply at all, once a city's region is factored in
5. How big the resulting page is (the recipe sizes against "how many drivers does this page have")

Nothing here is a new parallel system. It's finishing the one that half-exists today (furniture pieces
like Area Map/Climate Chart/Soil Snapshot are driver-shaped ideas, just wired as one-off niche flags
instead of entries in a real driver list — see `docs/pluscities-system-reference.md` §2.3a).

---

## 1. The driver library (new, shared config, not per-niche)

One list, defined once, referenced by any niche — same spirit as the existing family→niche pool
inheritance, one level more granular.

```json
{
  "soil":          {"block": "soils_geology",   "source": {"type": "dataset", "provider": "soil_sda"},
                     "visual": "soil_snapshot"},
  "climate":       {"block": "climate_data",     "source": {"type": "dataset", "provider": "noaa_climate"},
                     "visual": "climate_chart"},
  "house-age":     {"block": "housing_stock",    "source": {"type": "dataset", "provider": "census_acs"},
                     "visual": "housing_chart"},
  "permits":       {"block": "permits",          "source": {"type": "research", "topic": "permits"},
                     "visual": null},
  "hoa":           {"block": "hoa_rules",        "source": {"type": "research", "topic": "hoa"},
                     "visual": null},
  "seasons":       {"block": "seasonal_guide",   "source": {"type": "research", "topic": "seasons"},
                     "visual": null},
  "hazards":       {"block": "hazards",          "source": {"type": "research", "topic": "hazards"},
                     "visual": null},
  "neighborhoods": {"block": "neighborhoods",    "source": {"type": "research", "topic": "neighborhoods"},
                     "visual": null}
}
```

A new driver = one entry here + (if it needs new data) a provider or research topic — never a
niche-only driver, same rule the concept docs already named. `visual: null` means that driver has no
furniture counterpart — it only ever produces text.

**This replaces:** the one-off `wants_soil_snapshot` boolean, the separate `climate_chart_ids[]` +
`PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS` table, and the implicit "housing_stock block present → Housing
Snapshot furniture renders" coupling. All three become "this driver's `visual` key is non-null and this
service's driver list includes it" — one rule instead of three.

## 2. Per-service driver entries, upgraded shape

Today a niche card's service lists plain driver keys. Upgrade each entry to optionally carry an angle —
plain string still valid (no angle = generic framing, same as today):

```json
"services": {
  "slab-repair": {
    "name": "Slab Foundation Repair",
    "drivers": [
      {"key": "house-age", "angle": "post-tension slab era and pipe age"},
      {"key": "utilities"},
      {"key": "soil", "angle": "shrink-swell risk specific to slab foundations"}
    ]
  },
  "pier-and-beam": {
    "name": "Pier and Beam Repair",
    "drivers": [
      {"key": "house-age", "angle": "raised-floor homes built before 1980"},
      {"key": "neighborhoods"},
      {"key": "seasons"}
    ]
  }
}
```

The `angle` string feeds directly into the writer prompt for that block, on that service's pages only —
one short clause appended to the existing instruction (`pluscities_write_editable_block()`'s prompt
already takes `$heading_hint`; angle is a second, optional hint of the same kind). No angle authored =
no change from today's generic prompt.

**Angle is required, not optional, whenever a driver is shared by 2+ services in one niche.** That's the
one case where skipping it actually causes two pages to read the same — a driver used by only one
service in the niche can leave `angle` off with no consequence. Niche-save validation
(`pluscities_niche_save()`) should check this directly: for any driver key that appears in more than one
service's list, every one of those services needs its own `angle` string, or the save is refused with a
named error (same spirit as the existing "every service needs ≥3 drivers" loader check — a missing
angle on a shared driver is the same class of authoring mistake, just content-shaped instead of
structure-shaped).

**Honest limit, worth restating:** the angle changes *framing*, not *facts*. The underlying fact cards
and datasets stay exactly as shared/cached as they are today (city-level, research-once-reuse-
everywhere) — this doesn't invent service-specific data, it chooses which real fact to lead with and how
to talk about it.

## 3. Visual selection follows the driver list

At page-build time: look at the page's service's driver list, **in order**, find the first driver whose
library entry has a non-null `visual`, render only that one. If none of the page's drivers have a
visual, fall back to hero photo + area map only (2 visuals, not 3) — area map is not itself a driver,
it's unconditional furniture, unchanged from today.

Example: `slab-repair`'s drivers are `[house-age, utilities, soil]` → `house-age` has `visual:
housing_chart` → that's the one chart shown. `pier-and-beam`'s drivers are `[house-age, neighborhoods,
seasons]` → same first driver, same chart — *unless* a niche orders a service's driver list to put a
different driver first specifically to get a different chart. That ordering becomes a real, deliberate
per-service authoring choice, not an accident.

**Exception: a service can be flagged for 2 charts, not 1, when it genuinely has two strong, distinct
driver stories.** Default stays 1 (3 total visuals). A per-service `"dual_visual": true` flag (on the
service entry, not the driver) raises the cap to 2 charts for that service only — the first *and*
second drivers (in list order) that each have a non-null `visual` both render, total visuals 4. This
isn't a platform-wide rule; it's a deliberate per-service call a niche author makes because the content
genuinely supports it (foundation repair's main service — soil *and* climate are both real, different
stories — is the worked example; most services on most niches won't need this).

## 4. Regions

Add to the niche blueprint, optional, inert if absent:

```json
"regions": {
  "midwest-northeast": {
    "states": ["IL","OH","MI","IN","WI","MN","IA","MO","PA","NY","NJ","MA","CT","NH","VT","ME","RI"],
    "services": { "...": "replaces the base services list entirely, same shape as above" },
    "faq_topics": ["..."]
  }
}
```

Resolver change: `pluscities_niche_resolved()` looks up the target city's state, finds a matching
region, and if found, substitutes that region's `services`/`faq_topics` over the base lists — everything
else (block pools, compliance preset, etc.) still inherits normally. No region defined, or city's state
not listed in any region → base lists apply, unchanged from today. This is the real mechanism for
"uniqueness by part of the US" — the schema shape already exists in `FOUNDATION_REPAIR_BLUEPRINT.md`'s
worked example; this is just wiring the resolver to read it.

## 5. Per-page block-order seed

A deterministic shuffle of the page's non-spine block order, seeded on `page_id` (same crc32-per-key
trick already proven live on Safety Toolkit's per-domain pick). Spine order never changes (hero,
overview first; faq, service_area last, as today). Pure render-time ordering — doesn't change which
blocks exist, just the sequence they're laid out in, so two pages with an identical block list still
don't read as identically structured.

## 6. The page recipe

| | Main service page | Secondary service page |
|---|---|---|
| Total content blocks (spine + always + picks) | 10-12 | 8-10 |
| Total visuals (hero photo + area map + 1 driver-selected chart, or 2 if `dual_visual`) | 3 (4 if `dual_visual`) | 3 |
| Target body words | ~1,000-1,300 | ~700-950 |
| Word-count floor | validator fails if well under the low end (e.g. under ~70% of it) — regenerate rather than publish thin |
| Minimum real local drivers | **≥ 3 drivers with real data, or the page isn't built at all** |

**Visual cap mechanics:** hero photo (if the client supplied one for this city, else none — no stock
fallback, unchanged from today) + area map (unconditional, unchanged) + 1 chart from §3 (2 if that
service is flagged `dual_visual`). The generic city photo (today's "City Info" furniture image) is
dropped — it carries no proof-of-service or ranking value, only page weight.

**Minimum local drivers (new gate, added back after a second pass on this plan):** a page needs at
least 3 of its service's listed drivers to actually have real data for that city (dataset present, or
an active, non-expired fact card) — same logic furniture pieces already use to decide whether to render
("degrades to `''` gracefully when its data isn't ready"), now applied as a real go/no-go at plan time,
not just a silent per-piece degrade. Below 3, the page is not created — shown in the New Client wizard's
page plan as skipped, with the reason (e.g. "Allen — Drainage: only 2 local drivers have real data"),
same presentation the original concept doc proposed. This is the actual backstop against a page with no
real local substance ever going live, which nothing today prevents.

**Always-on list rebalance (the real content decision this recipe forces):** today's always-on lists
(3 city + 2 service for home-trades, for example) are sized for a ~15-block page and alone almost fill
the entire 8-10 secondary-page budget before any niche-specific pick happens. Main pages keep the full
always-on list (comprehensiveness is the point of the main page). **Secondary pages get a trimmed
always-on list: the single highest-ranked driver block + single highest-ranked service-basics block
from that family's existing happy-path ranking (`docs/pluscities-family-default-blocks.md` already
ranks these — this reuses that ranking, not a new judgment call), not the full always-on set.** Default
applies to every family; revisit per-family only if a real secondary page built against it looks wrong,
the same way every other family default here has been tuned from real pages rather than guessed up
front.

---

## Build order

0. **Fix the field-whitelist fragility before adding more fields to it** (this plan adds at least 2 new
   blueprint fields — `regions`, the upgraded driver objects — onto a mechanism that has already
   silently dropped 2 different fields in this exact codebase: `wants_soil_snapshot` and
   `climate_chart_ids`, both caught only because someone happened to notice a feature not working).
   `pluscities_niche_resolved()` currently returns a hand-picked list of fields copied one-by-one from
   the raw blueprint — replace this with the raw blueprint object spread into the result first, then the
   computed/resolved fields (pools, always-lists, happy-path, region substitution) layered on top. Any
   field present in the JSON now survives resolution automatically; nothing new can silently vanish
   because nobody remembered to add a line for it. Do this first, since every step below adds a field
   that would otherwise be at risk of hitting the exact same bug a third time.
1. Driver library (§1) + upgraded per-service driver entries (§2) — the data-shape foundation
   everything else reads from.
2. Angle threading into the writer prompt (§2's second half), plus the save-time validation requiring
   it on shared drivers.
3. Visual selection by driver list (§3), including the `dual_visual` exception — replaces the three
   one-off furniture-gating mechanisms named in §1.
4. Regions in the resolver (§4).
5. Per-page ordering seed (§5).
6. Recipe enforcement — block-count target, word floor, the minimum-3-drivers gate, visual cap,
   always-on rebalance (§6). Comes last because the gate and the always-on trim need the driver
   abstraction (steps 1-3) to already exist before "does this page have 3 real drivers" is even a
   question the system can ask.

## Explicitly out of scope (carried forward, not forgotten)

- **Cross-client uniqueness check** — declined; territory (one client per niche per city) is the
  control, by Scott's choice.
- **A real territory lock** — declined for now; relying on manual provisioning discipline until
  self-serve agency signup exists (see `project_pluscities_architecture_completion_scope` for why this
  needs revisiting if that ever changes).
- **The niche-wide reference table's (`niche_table`) duplicate content** — real, flagged, deliberately
  left alone.
- **Track 2** (self-serve billing, the `agency_overview.php` client-count bug, WP Builder demo-chrome
  repoint, end-client self-service login) — not part of this round.

## What this changes in the existing admin/docs surface

- **`docs/pluscities-family-niche-blocks.md` / Niche to Family / Family to Niche Blocks (admin tab)** —
  pool entries need a way to say which ones are drivers (have a real source behind them) vs. plain
  know-how, so recipe sizing and visual selection can tell them apart.
- **`docs/pluscities-family-default-blocks.md` / Family to Default Blocks (admin tab)** — the single
  "happy path" list becomes two: a main-service happy path and a leaner secondary-service happy path
  (§6's always-on rebalance).
- **`docs/pluscities-building-a-niche-blueprint.md` / Building a Niche Blueprint (admin tab)** — new
  authoring steps: optional regions, an angle sentence per service+driver pair where it matters, and a
  check that the niche's default block picks actually fit the recipe's block-count target.
- **Use Cases / Flow Diagrams** — sync a new entry once any of this ships, standing practice.
- **`admin/pluscities_niche_info.php` (Niche Information admin tab)** — shipped 2026-11-29, same day as
  the rest of this: shows each driver-equipped service's `main`/`dual_visual` flags and driver
  priority/block/visual/angle table, so this screen's "what does this niche amount to" summary doesn't
  silently go stale the moment a service adopts drivers.

---

## Research-automation addendum — BUILT, PRODUCTION-TESTED, REVERTED (2026-11-29)

A real bulk build (all 10 `foundation-repair` services for Southlake, TX) surfaced a real gap:
`pluscities_research_run()` (fetch-a-real-URL, extract-one-cited-claim) was fully built but had zero
callers anywhere — every research-type driver (`permits`/`hoa`/`seasons`/`hazards`/`neighborhoods`/
`utilities`) silently failed the `≥3 qualifying drivers` gate for any city without a hand-written fact
card. A full auto-research trigger was built to close this: a panel-visible search-recipe catalog, a new
SERP-backed source finder (with real fixes found live — Google's click-tracking redirect wrapper, a
wrong `.gov`-preferred domain heuristic, a wrong-city citation guard), wired into
`pluscities_driver_has_real_data()` so a missing fact triggered a live search-fetch-cite chain during
page creation itself.

**Reverted the same day, after real production testing.** A second real bulk build (client `test6`, all
10 services) showed why: averaging ~85 seconds per page — each missing topic blocking that page's
creation on a live web search, page fetch, and AI citation call, sometimes two topics deep on one page.
That's not a tuning problem; it ties page-build speed to whether Google happens to index a clean
government page for a given small city *right now*, which is neither fast nor reliable. Matches a
pattern Scott had already spent real money on before, without it working. Fully reverted: the SERP
finder, the orchestrator, the `pending` fact-card status and its validator/approval plumbing, the
Research Catalog admin screen, and the niche-checklist item are all gone. `pluscities_driver_has_real_
data()`'s research branch is back to a plain, instant `pluscities_fact_card_get_active()` check — the
exact behavior from before any of this started.

**What was kept, and is the actual fix**: dropping the `≥3 qualifying drivers` hard refusal in
`pluscities_create_page()`. A page now builds with whatever real local-data drivers qualify — even zero —
instead of being thrown away outright for falling short. The missing-driver shortfall still surfaces, but
as an informational note on an otherwise-successful build (`driver_note` on the page-creation result,
shown on the bulk-progress screen), never a skip. This alone fixed the real Southlake case: pages that
previously vanished entirely now build using whatever soil/climate/house-age data is actually available,
with no live network dependency and no added latency. Confirmed in production on two separate real bulk
builds (`test6`, `test7`) after the revert — pages build in ~20 sec/page again, same as before any of
this started.

**Still a real, open, pre-existing gap — unrelated to any of the above, not fixed or touched by this
addendum**: checking the actual rendered content of a fully-qualifying page (`foundation-repair` itself,
all 3 drivers qualifying) found every text block (`hero`, `overview`, `cost_factors`, `cited_expert_
guidance`, `common_problems`, etc.) carries zero fact citations — confirmed this is original behavior
from 2026-11-21 (Phase 2, spine blocks), not a regression. The one real local differentiator on a page is
the single chart (`visual_plan`); the actual written prose is grounded only in client-profile facts
(business name, phone), never in research or dataset facts. Worth its own look — separate decision,
separate session.

---

## UPDATE 2026-11-30 — the reverted SERP finder + catalog are back, but NOT wired to page-build

The paragraph above says "Fully reverted: the SERP finder... are all gone." That's now only half true.
`infra_serp_find_sources()`/`infra_serp_resolve_redirect()`/`infra_serp_official_domain_score()`
(`admin/infra/lib/serp.php`) and `pluscities_research_catalog()` (`includes/pluscities_research.php`)
were restored byte-for-byte from this same reverted commit (`1602bc8f`) — because the actual problem
UC53 diagnosed was never the finder/scoring logic itself, it was tying page-build speed to a live search
call. Restored this time behind an explicit "Research selected cities" button on
`admin/pluscities_pages.php` **only** — `pluscities_driver_has_real_data()`'s research branch, the
`pending` fact-card status, the automatic trigger during `pluscities_create_page()`, and the old Research
Catalog admin screen are all still gone, exactly as this addendum originally described. Nothing about
this file's own driver-authoritative page model (STEP 6's drivers[]/qualifying-count logic, the visual
rendering funnel) changed — this update is scoped entirely to where a fact card can come from, not to
how a page decides to use one. See the Platform Info panel's new "Research" tab for the restored
mechanism's full writeup, including a real content-quality fix (a relevance-tightening rule added to
`pluscities_research_run()`'s extraction prompt after a keller-tx/permits run cited a real but
irrelevant narrow permit sub-category) verified via direct CLI calls as `www-data` and DB queries — not
yet verified via a real browser click-through.

---

## UPDATE 2026-12-01 — a real SQLite concurrency crash in this exact mechanism, found and fixed

Running this restored Research job concurrently with a bulk page-build job against the same client
crashed the WHOLE bulk batch with an uncaught `PDOException: SQLSTATE[HY000]: General error: 5 database
is locked` inside `pluscities_regenerate_block()`, zero result recorded for anything, one real page left
with 3 silently empty blocks (`{}`). Root cause: neither `includes/pluscities_bulk_pages_cli.php` nor this
section's own `includes/pluscities_research_cli.php` caught exceptions around their per-item work, so one
collision took down the entire job rather than just the colliding item. Fixed by wrapping both CLI
workers' per-item work in try/catch (one combo now fails on its own, with a clear recorded error) and
bumping `busy_timeout` 5000→15000 in `admin/infra/lib/pluscities_db.php` (root-caused first with a
controlled 8-second-lock-hold reproduction, before any code change, confirming the pragma itself was
already working correctly — the window was just too short for real multi-process contention). Verified
against an 18-second lock hold (exceeding even the new 15s timeout) on a disposable test combo — the job
now completes cleanly as a per-item failure instead of a whole-batch crash. Running a bulk build and a
Research job against the same client concurrently is still not recommended, but no longer destroys data
if it happens. See the Platform Info Roadmap tab's 2026-12-01 entry for the full session this surfaced
during (5 real niches' remaining pages built out, the `dual_visual` removal above, `lawyer`/
`insurance-agency` adopting `drivers[]`).
