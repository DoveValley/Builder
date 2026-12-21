# Family → Niche Blocks

How the Niche Library decides what's on a page, and exactly where that decision stops being the
Niche Library's job and starts being a client's. Written 2026-11-26, verified directly against
the real code and the real family/niche files on disk — not the original design spec.

**Update, 2026-11-28, superseded 2026-12-05 (Block Library redesign step 5)**: Block Library
(`admin/pluscities_blocks.php`) started as a second, block-first *view* onto the same family-pool
data the Niche Library's family form edited — by 2026-12-05 it's the *only* editor. The Niche Library
form lost its 6 block-pool fields entirely (`default_*_blocks`/`always_*_blocks`/`happy_path_*_blocks`);
Block Library now owns Off/Optional/Default/Always as one status control, at family, niche, **and**
(new, step 3) service level — a 4th narrowing layer this doc's "4 layers" section below didn't cover
yet at the time it was written, see the note added to that section. The data model (`niche_families/
*.json` + `niche_blueprints/*.json`, the 4-layer merge) is unchanged — only which admin screen edits
it moved.

**Update, 2026-12-05**: the `drivers[]`/"driver-authoritative" per-service mechanism mentioned a few
places below (`lawyer`'s `real-estate-law`/`bankruptcy`, `insurance-agency`'s `home-insurance`) was
retired the same day Block Library became the sole family-pool editor — see
`docs/pluscities-niche-to-page-architecture.md`'s 2026-12-05 update for the full writeup. Per-service
block narrowing now works the plain way described in the paragraph above (Block Library's Service
Overrides), not a driver list.

## What a family is

A **family** is a fixed, hand-authored grouping of niches that share one block template —
same always-on blocks, same pickable pool, same compliance preset. A family exists so that a new
niche can be onboarded by pointing at an already-proven template instead of designing one from
scratch. There are **4**, defined in `niche_families/*.json`; none are user-creatable from the
admin panel today — `PLUSCITIES_FAMILY_IDS` is a hardcoded PHP constant
(`includes/pluscities_niche_library.php`), so adding, removing, or merging a family is a code
change, not an admin-panel action. `niche_families/*.json` itself carries no description field
yet — the definitions below are written from what each family's real block configuration implies,
not copied from an existing field:

| Family | What it's for | Real niches in it today |
|---|---|---|
| **home-trades** | Residential trade/contractor services performed at the customer's property — repair, install, maintenance, *or* emergency/disaster-response (water, fire, mold, storm damage), *or* exterior property services (pressure washing, lawn/landscape). All three used to be separate families (`home-trades`, `restoration`, `outdoor-cleaning`) until the 2026-11-26 consolidation found they were byte-identical in every field that matters — see "The consolidation" below. | `hvac`, `water-damage-restoration`, `foundation-repair` |
| **legal** | Attorneys / law firms serving a local area. Keeps the housing/neighborhood/climate always-on set (a firm's local-authority content still benefits from it) but drops the service-side blocks that only make sense for physical repair work (`repair_vs_replace`, `maintenance`, `before_the_tech_arrives`). | `lawyer` |
| **professional-services** | Local professional/consultative services that aren't medical or legal (accounting, financial advising, insurance, and similar). | `insurance-agency` |
| **medical-wellness** | Licensed medical/dental/wellness practices. The one family that's actually different in shape, not just in compliance text: no climate chart (a dental practice has no reason to show NOAA weather data), a much shorter always-on/pickable pool, and the `medical` compliance preset instead of `contractor`. | `dental-practice`, `med-spa` |

**Update, 2026-11-27**: both families now have a real niche in them (`lawyer` built 2026-11-26,
`insurance-agency` built the same day), and they're **no longer byte-identical** — reviewing
`professional-services` directly against the niche actually built in it (rather than assuming the
`legal` config still fit) surfaced a real content-fit problem: `common_problems` and
`housing_stock`/`climate_data` as *always-on* were copied verbatim from `home-trades` and never
re-checked. There's no natural "common problems with your insurance policy" framing, and
`housing_stock`/`climate_data` fit insurance (genuinely tied to home/auto risk) but not `legal`'s one
real niche, `lawyer` (a general-practice firm has no reason to always show weather data). Fixed in
`professional-services` only (`niche_families/professional-services.json`), through the real Niche
Library family-edit screen: `common_problems` dropped from the pool entirely, `housing_stock`/
`climate_data` demoted from always-on to the optional pool. `legal` was deliberately left unchanged —
nothing has shown its current config to be a bad fit for `lawyer` yet. See "The real data" below for
the current, now-diverged table.

## The consolidation (2026-11-26): 6 families → 4

Scott flagged that `restoration` looked a lot like `home-trades`, and `professional-services` a
lot like `legal`. A field-by-field diff of the raw family JSON confirmed it, but the two pairs
turned out to be different *kinds* of duplicate:

- **`home-trades` / `restoration` / `outdoor-cleaning` were true duplication, merged.**
  `outdoor-cleaning` was byte-identical to `home-trades` (only `label`/`family_id` differed).
  `restoration` differed by exactly two fields: `default_radius_minutes` (45 vs 25) and
  `schema_type_family` (`HomeAndConstructionBusiness` vs `LocalBusiness`) — and that second field
  turned out to be dead code, resolved into `pluscities_niche_resolved()`'s output but never read
  by any renderer (the real JSON-LD `@type` comes from the niche-level `schema_subtype` field
  instead, which `water-damage-restoration.json` already sets correctly). The radius difference is
  a one-number override already supported per-niche (`radius_minutes_override`). Neither family had
  a principled reason to stay separate, and `outdoor-cleaning` never had a real niche in it at all.
- **`legal` / `professional-services` were judged NOT the same kind of duplicate, kept separate.**
  They're configured identically today, but for a different reason: neither has a real niche built
  in it yet, so nothing has forced either to diverge. A real law-firm niche (case results, practice
  areas, bar-admission disclaimers) plausibly needs different content from a real
  accounting/consulting niche (services offered, certifications, fiduciary language) — unlike
  home-trades/restoration, there's a real business-shape argument for keeping these apart, just not
  yet evidence either way.

Mechanically: `water-damage-restoration.json`'s `family_id` was repointed from `restoration` to
`home-trades` (via the real `pluscities_niche_save()` path), with `radius_minutes_override` set to
`45` so its effective behavior is unchanged. The two orphaned family files were quarantined to
`niche_families_deleted/`. Verified `pluscities_niche_resolved('water-damage-restoration')` returns
identical `city_blocks`/`service_blocks`/`always_*_blocks` before and after — zero content impact
on the real clients in this niche. See `docs/pluscities-niche-roadmap.md` for the ~50-niche
buildout list this review fed into, prioritized by real agency demand rather than build order.

## The short version

A client never defines its own block set. A client points at a niche (`niche_id`); a niche
belongs to exactly one family (`family_id`); the family is where the real block configuration
lives. Everything below lives in `niche_families/*.json` + `niche_blueprints/*.json` — edited
through Block Library (pool/always/default/off, at family/niche/service level, since 2026-12-05)
and the Niche Library screens (everything else: compliance presets, keyword data, trust bar, niche
reference table, research fields, blog topics, photos, build checklist). A client
record (`pluscities_clients/*.json`) carries zero fields for any of this — confirmed by reading
a real one (`meade-restoration.json`): just a `niche_id` pointer, plus purely client-specific
data (licenses, hours, reviews, photos, branding, `block_styles` for visual overrides only).

## The 4 layers

Every page is built from four layers, and a given block type lives in exactly one of them —
never two.

1. **Spine** — fixed for every page, every family, no exceptions: `hero`, `overview`, `faq`,
   `service_area`. Not family-specific at all; this doesn't come from the Niche Library.
2. **Always-on blocks** — the owning family guarantees these on every page of that family. Not a
   checkbox, not skippable, not part of the pickable pool. Lives in each family's
   `always_city_blocks` / `always_service_blocks`.
3. **Pickable pool** — what's left after subtracting the always-ons. An agency chooses from this
   list, up to a cap, when building a real service-area page. Lives in each family's
   `default_city_blocks` / `default_service_blocks`, minus its own always-on list, minus
   whatever that specific niche further denies (`blocks_off` / `service_blocks_off` — a niche can
   only narrow its family's pool, never add to it). **Added 2026-12-05 (step 3):** a 4th, deeper
   narrowing layer — one specific *service* within a niche can deny further still, from its own
   `blocks_off`/`service_blocks_off` on the service entry itself (`pluscities_niche_resolved_
   for_service()`), same subtract-only relationship a niche already has to its family. Edited via
   Block Library's Service Overrides, not a niche-wide setting.
4. **Furniture** — rendered unconditionally, outside the pick system entirely (Safety Toolkit,
   Area Map, Housing/Climate charts). Gated on whether the niche carries the underlying data for
   it (e.g. `climate_chart_ids`), not on family membership or a page-builder's checkbox. The 5th
   piece, Soil & Foundation Snapshot (`wants_soil_snapshot`, 2026-11-28, true only on
   `foundation-repair`), is the clearest example of this — gated purely per niche, not even shared
   by its own family-mates (`hvac`/`water-damage-restoration` don't have it either).

The real merge happens in `pluscities_niche_resolved()`
(`includes/pluscities_niche_library.php:389`):

```php
$alwaysCityBlocks = $family['always_city_blocks'];
$cityBlocks = array_values(array_diff($family['default_city_blocks'], $niche['blocks_off'], $alwaysCityBlocks));
// same pattern for service blocks
```

Always-on blocks get merged back in — AFTER validation, not before — when a real page is created
(`pluscities_create_page()`, `includes/pluscities_lifecycle.php:217-218`), so a page-builder's
submitted picks are checked only against the pickable pool, and the always-ons can never be
wrongly rejected as "not in the pool" (they were deliberately subtracted out of it one step
earlier).

## The real data, as of 2026-11-27 — 4 families

| Family | Always city | Pickable city pool | Always service | Pickable service pool | Compliance preset |
|---|---|---|---|---|---|
| **home-trades** | housing_stock, neighborhoods, climate_data | soils_geology, permits, utilities, hoa_rules, seasonal_guide, hazards, reviews_from_city | common_problems, process | cited_expert_guidance, niche_data_table, cost_factors, why_choose_us, repair_vs_replace, maintenance, before_the_tech_arrives | contractor |
| **legal** | neighborhoods *(2026-12-01: housing_stock/climate_data demoted out of always-on)* | housing_stock, climate_data, permits, utilities, hoa_rules, seasonal_guide, hazards, reviews_from_city | common_problems, process | cited_expert_guidance, niche_data_table, cost_factors, why_choose_us | legal *(2026-12-01, was contractor — no live behavior change, lawyer already overrides it)* |
| **professional-services** | neighborhoods | climate_data, housing_stock, permits, utilities, hoa_rules, seasonal_guide, hazards, reviews_from_city | process | cited_expert_guidance, niche_data_table, cost_factors, why_choose_us | insurance *(2026-12-01, was contractor — no live behavior change, insurance-agency already overrides it)* |
| **medical-wellness** | neighborhoods | housing_stock, reviews_from_city | common_problems, process | cited_expert_guidance, niche_data_table, cost_factors, why_choose_us, repair_vs_replace, maintenance | medical |

**Update, 2026-11-29**: `soils_geology` (a new real block type — USDA-sourced soil/shrink-swell text,
`docs/pluscities-niche-to-page-architecture.md`) was added to `home-trades`' pickable city pool,
specifically to support `foundation-repair`'s new driver-authoritative service drivers. It's a
family-level addition, not niche-specific, so it's technically also manually pickable for `hvac`/
`water-damage-restoration` pages — same class of "inherited pool item with no proven fit yet" already
flagged elsewhere in this doc for other blocks, not acted on since nothing has actually picked it for a
non-foundation-repair niche. Home-trades' city catalog is now 10 types total (was 9), pickable pool 7
(was 6) — see `docs/pluscities-family-default-blocks.md`'s own "exactly 6, pick-cap of 6, no real choice"
finding, which this changes slightly (6 of 7 now, not 6 of 6).

**Update, 2026-12-01**: `legal`'s row in the real-data table below is now stale — fixed live today, not
just re-ranked on paper. `niche_families/legal.json`'s `always_city_blocks` dropped `housing_stock`/
`climate_data`, mirroring `professional-services`' already-correct pattern from the 2026-11-27 update
above (both demoted into the pickable pool, not removed — `legal`'s always-on city set is now just
`neighborhoods`, same shape as `professional-services`). The family's default `compliance_preset` also
moved `contractor` → `legal` — a trap-closing fix with **no live behavior change**, since `lawyer` already
carries its own `compliance_preset_override: "legal"`. `professional-services`' own default
`compliance_preset` got the identical fix the same day, `contractor` → `insurance` (`insurance-agency`
already overrides it too, so also no live behavior change) — these two families no longer share a default
preset value, closing the same class of "nobody's checked this since the 6→4 consolidation" gap this doc
already flagged for their block pools. Both families also had a dead `"civic"` research topic removed
from `research_topics` this same session (confirmed never present in `pluscities_research_catalog()`'s
real 6-topic list, so it could never produce a fact card) — found in 4 of 4 real families total (also
`medical-wellness` and `home-trades`), almost certainly traceable to `home-trades` being the original
family every other one was copy-pasted from. See `docs/pluscities-family-default-blocks.md`'s own
2026-12-01 addendum for the resulting happy-path/matrix changes, and the Roadmap tab's 2026-12-01 entry
for the full session (2 real platform bugs found live — a SQLite concurrency crash, since fixed in code;
the `invented_prices` validator wrongly flagging generic pricing phrases, still open — plus 5 real
clients built out to full page coverage and a project-wide `main`-service validator gap backfilled on 4
niches that predated that rule).

Read directly out of `niche_families/*.json` — not copied from a spec. Two real things worth
noting in this data, not smoothed over:

- **`legal` and `professional-services` have diverged, 2026-11-27, then diverged further 2026-12-01.**
  They started byte-identical (see "The consolidation" above). `professional-services` got its own real
  niche (`insurance-agency`) first and its block fit was checked against it 2026-11-27 —
  `common_problems` dropped, `housing_stock`/`climate_data` demoted. `legal` kept the original
  home-trades-derived set unchanged until `lawyer` finally got the same treatment 2026-12-01 —
  `housing_stock`/`climate_data` demoted the identical way (the two families' always-on city sets are
  now both just `neighborhoods` again, re-converged on that one axis even though they diverged to get
  there independently). `medical-wellness` is still the only family that's different in *shape* from the
  home-trades original (no `climate_data` at all, a much shorter city pool, the `medical` compliance
  preset).
- **Both families now have a real niche exercising their configuration** — `lawyer` in `legal`,
  `insurance-agency` in `professional-services` — so from here on, any further divergence should be
  driven by what those real niches' pages actually need, the same way `professional-services`'s own
  fix just was, not left to assumption.

**Pool membership vs. default selection — a separate, now-implemented concept.** This table (and
`niche_families/*.json`) defines what's *in* each family's pool. It deliberately says nothing about
what a new page actually ships with by default out of that pool — that's a second field,
`happy_path_city_blocks[]`/`happy_path_service_blocks[]`, added 2026-11-26 and documented in
`docs/pluscities-family-default-blocks.md`. Same family record, same admin screen (Block Library →
Families, since 2026-12-05), genuinely separate concern: this doc's table answers "can a page have X
at all," the other doc answers "does a new page start with X pre-checked."

## The 8 real niches today, and which family owns their blocks

| Niche | Family | What that gets it |
|---|---|---|
| `hvac` | home-trades | Full 9-type pool, climate chart always on, contractor compliance rules |
| `water-damage-restoration` | home-trades | Same as above — repointed here from the old `restoration` family in the 2026-11-26 consolidation, with its 45-minute radius preserved via `radius_minutes_override` |
| `foundation-repair` | home-trades | Same as above, unmodified — inherits home-trades' pool/always-on/compliance verbatim, with its own 45-minute `radius_minutes_override` (built 2026-11-28; also the niche that surfaced the missing "source the image" step, see Building a Niche Blueprint) |
| `septic-services` | home-trades | Same as above, unmodified (`radius_minutes_override: null`, no blocks removed from the family pool) — built from scratch 2026-12-18 for Dove Valley's `septicpartners.com` rank-and-rent client |
| `dental-practice` | medical-wellness | The short pool, no climate chart, medical compliance rules |
| `med-spa` | medical-wellness | Same as `dental-practice` |
| `lawyer` | legal | Legal's own narrower pool (3 contractor-specific service blocks dropped at the family level). Adopted `drivers[]` for the first time 2026-12-01 — `real-estate-law`/`bankruptcy` each got the `house-age`/`census_acs` driver, `personal-injury` marked `main`; 30 of 30 real pages now live on `demo-lawyer.q111.xyz` |
| `insurance-agency` | professional-services | Diverged from `legal`'s original byte-identical shape — `common_problems` dropped, `housing_stock`/`climate_data` demoted from always-on (see §2.3d in the Claude tab's System Reference). Adopted a `hazards` driver on `home-insurance` 2026-12-01 (marked `main`); 12 of 12 real pages now live on `demo-insurance-agency.q111.xyz` |

A niche can only narrow what its family offers — `hvac`'s blueprint could deny `hazards` from its
pickable pool if that stopped being useful, but it could never add a block type `medical-wellness`
doesn't have. The family is the ceiling; the niche is a denylist under that ceiling.

## How it all lines up, end to end

```
 NICHE LIBRARY  (admin-authored, shared, never per-client)
 ───────────────────────────────────────────────────────────
  FAMILY (1 of 4 fixed, hand-authored, not user-creatable)
    always_city_blocks / always_service_blocks   ← guaranteed, never pickable
    default_city_blocks / default_service_blocks ← baseline pool before subtraction
    compliance_preset (default)
         │
         │  inherited by
         ▼
  NICHE  (e.g. "hvac" — belongs to exactly 1 family)
    blocks_off / service_blocks_off  ← can only REMOVE from the family's pool
    compliance_preset_override       ← can only SWAP to a different preset, never invent one
    climate_chart_ids / safety_toolkit_items / image_slots  ← furniture, opt-in per niche
         │
         │  pluscities_niche_resolved() merges family + niche into one real answer:
         │    city_blocks       = family.default_city_blocks − niche.blocks_off − family.always_city_blocks
         │    always_city_blocks = family.always_city_blocks   (unchanged, just passed through)
         │    (same formula for service blocks)
         ▼
 ───────────────────────────────────────────────────────────
  CLIENT  (e.g. "Meade Restoration" — points at 1 niche via niche_id)
    No block configuration of its own. Zero fields for any of the above.
         │
         │  pluscities_create_page() — one real page for one city + one service:
         ▼
  PAGE
    spine            = hero, overview, faq, service_area           (always, no niche involved)
    + always blocks   = niche.always_city_blocks + always_service_blocks   (auto-included)
    + picked blocks   = whatever the agency chose, validated against the pickable pool only
    + furniture       = Safety Toolkit / Area Map / charts, rendered if the niche has the data
```

## Why this split exists (not just how)

Keeping the whole table inside the Niche Library — rather than letting a client override any of
it — is what makes "every client in a niche gets the content that's already proven to work for
that kind of business" true by construction. A page-builder can still get real variety (which
pool items are picked, what the client's own facts/photos/reviews say), but can't accidentally
ship a restoration client a page missing its climate data, or force a dental practice into a
weather chart it has no reason to show. If a block's placement in this table ever needs to
change — promote something to always-on, add a new pickable item, loosen a family's pool — that's
a Niche Library edit in one place, not a per-client fix repeated across every client that niche
has.
