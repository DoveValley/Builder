# PlusCities Block Library & Data Charts Redesign — Design Spec

Status: **approved design, not yet built** (2026-12-05). Read this before starting any of the
build steps below — it's the result of an extended design discussion, not a quick note.

## Why this exists

The Block Library (`admin/pluscities_blocks.php`) was found to be confusing — not because its own
layout is bad, but because the same underlying data (which blocks a family/niche shows) is split
across three different admin screens (Block Library, Niche Library, Niche Information), edited two
different ways (checkbox grids vs. comma-separated text boxes), with no single place showing the
whole picture. Separately, there's a newer "driver" system (built for foundation-repair/lawyer/
insurance-agency) that uses an automatic priority-resolution algorithm to decide which one chart
shows per service — which conflicts with the real goal here: a human needs to be able to adjust
block/chart choices fast, in response to Google's ranking preferences changing over time, without
touching code.

This doc is the resulting redesign, covering all of it: Block Library, the Data Charts catalog, the
driver system's replacement, Niche Library's trim, and a new per-city service-selection capability.

## Guiding principles

- **Humans decide, code doesn't.** No priority-resolution algorithms. Every outcome traces back to
  a checkbox someone deliberately set — changeable in seconds when Google's preferences shift,
  never a code change.
- **One pattern, everywhere.** The same simple grid (check a box) is the control for blocks,
  charts, and services alike. No special cases to remember, no "this screen works differently than
  that one."
- **One set of screens, not two.** The wizard and ongoing maintenance use the *same* screens — the
  wizard is a guided first pass through them with sensible defaults pre-filled; going back later to
  add, remove, or change something is opening the same screen again, not a separate system that can
  drift out of sync with it.
- **Preserve what already works for SEO.** The existing pool-rotation logic that keeps two cities'
  pages for the same service from reading identically is untouched by any of this.

## 1. Data Charts — one unified chart system

**Problem today:** 13 data-driven pieces exist (confirmed by direct code read, 2026-12-05):

- 11 "climate chart" types, all built on one shared, JSON-config-driven engine
  (`includes/pluscities_climate_chart.php`) — temperature, freeze days, days over 90°F, rain days
  (several variants), rainfall vs. average, flood history by decade, house-age-by-decade, water
  hardness, pest-season length. Of these, only 7 are actually wired to a live niche today; 4 sit
  unused, two of them belonging to niches with no blueprint at all yet.
- 2 one-off, hardcoded pieces with no shared mechanism: the Housing Snapshot (Census: home values/
  income/year built, `includes/pluscities_data_chart.php`) and the Soil & Foundation Snapshot
  (USDA shrink-swell risk, `includes/pluscities_soil_snapshot.php`).

**Design:** fold all 13 into one system. One "Data Chart" block type; "which chart" is just a
setting chosen from a library, the same way you'd pick a flavor from a menu. Home Values and Soil
Risk get moved into the same editable (JSON-config-driven) format the weather charts already use —
no more special cases. This is real but bounded engineering (extracting already-working logic into
the existing config shape), not a rewrite from scratch.

**New "Data Charts" admin screen:**
- A full catalog: plain-English description of what each chart shows, its real data source, and
  where it's currently used.
- A simple on/off grid for assigning any chart to any niche — replacing today's hand-edited JSON
  file as the only way to do this.
- Full lifecycle, not just add+assign: **add** a new chart definition, **edit** an existing one's
  title/captions/data source, **delete** one that's no longer wanted, and **assign/unassign** it to
  any niche — all through this one screen, replacing today's hand-edited JSON file entirely.
- An "Add a new chart" form for new ideas — with an upfront, honest check that the underlying
  government data source actually publishes that number before promising it. (A past attempt at a
  humidity chart had to be reverted — NOAA simply doesn't publish monthly humidity normals at all.
  Not every idea has public data behind it.)

## 2. Block Library — the one real source of truth

**Problem today:** the same settings (which blocks are Always-on, Default/happy-path, Optional, or
Off) are split across two pages using two different kinds of input — a checkbox grid on one page, a
plain comma-separated text box on another.

**Design:** Block Library becomes the only place this is edited. Every block gets one clear status —
**Always / Default / Optional / Off** — set the same way, at every level:

- **Family** — the baseline for every niche under it.
- **Niche** — exceptions to the family baseline (today's `blocks_off`/`service_blocks_off`
  mechanism, kept as-is in spirit — a niche subtracts from the family's pool, it doesn't redefine
  it from scratch).
- **Service** (new) — exceptions to the niche baseline for one specific service only (e.g. "same as
  Lawyer, except Real Estate Law also gets the housing chart"). Once set, that becomes the standing
  default for that service everywhere it's used — not something to redo per city. Same
  exception-on-top-of-a-default pattern as niche-on-family, just one level deeper.

**The driver system's replacement:** no separate automatic system decides which single visual wins
when a page could show more than one. If a chart-producing block is switched on, its chart simply
shows — full stop. If two chart-blocks end up on at once for the same niche, both show, visibly, as
a one-click fix in Block Library rather than a hidden algorithmic conflict buried in a separate
config. This deliberately removes `pluscities_resolve_page_drivers()`'s priority/visual_plan
resolution logic (`includes/pluscities_driver_library.php`) once every niche no longer needs it.

**Explicitly kept, unchanged:** the plain, narrow safety check
(`pluscities_block_has_real_data()`/`pluscities_driver_has_real_data()`) that stops an always-on
block from showing invented content when there's genuinely no real fact behind it for a given city.
This isn't a ranking decision, just basic honesty, and isn't going anywhere.

## 3. Niche Library — trimmed, not removed

Confirmed by direct code read (2026-12-05) that `admin/pluscities_niches.php` manages far more than
blocks. It loses only the block-editing fields (`default_*_blocks`/`always_*_blocks`/
`happy_path_*_blocks`, now fully owned by Block Library). It keeps everything else: compliance
presets, schema type, each service's keywords/primary-keyword data, the driver-config-turned-service-
override fields, trust bar text, the niche's reference data table, custom research questions, blog
topics, default photos per block/service, and the live build-checklist audit.

## 3a. Full lifecycle audit — what already exists vs. what's a real gap

Confirmed by direct code read (2026-12-05), prompted by making sure every add/edit/delete need is
actually covered somewhere:

**Already built and working today — this redesign doesn't need to touch these:**
- Add a new niche (`admin/pluscities_niches_save.php`'s `save_niche` action — same form creates or
  edits depending on whether the niche ID already exists).
- Delete a niche (`delete_niche` action → `pluscities_delete_niche()`).
- Delete a page (`pluscities_delete_page()`).
- Add/swap/lock/delete a block on one specific page — this is a different, already-working
  mechanism from Block Library's niche-wide defaults (see note in section 2) and isn't touched by
  this redesign either.

**Two real gaps found, not previously covered by this spec:**
- **Deleting an entire family doesn't exist anywhere in the code today** — only niche-level delete
  does. Given there are only 4 families and they're rarely created or destroyed, my recommendation
  is to leave family-delete out of this redesign's scope (low value, unusually high blast radius if
  ever misused) rather than build it just for completeness — but this is Scott's call, not a
  default to assume.
- **Removing a service from a niche's blueprint has no safety check against pages that already
  exist for it.** Confirmed by reading the save handler directly: no warning, no block — the
  service just quietly stops being tracked by the niche's own screens (keyword scoring, pickers),
  while any already-built pages for it keep rendering untouched, just orphaned from management.
  Recommendation: add a simple, non-blocking warning (same spirit as existing confirm() guards
  elsewhere in this admin) — "This service has N live pages across M clients; removing it won't
  delete them, but they'll no longer be tracked here" — rather than silently allowing it as today,
  or fully blocking the removal.

## 4. Niche Information — retired

A third, fully read-only view of the same resolved data (`admin/pluscities_niche_info.php`) becomes
redundant once Block Library shows everything clearly. Remove it from the nav once Block Library
covers its ground.

## 5. Per-city service selection (new capability)

**Problem today:** confirmed by direct code read of `includes/pluscities_bulk_pages_cli.php` — page
creation takes one flat list of cities and one flat list of services and builds the full cross
product; there is no way to say "this city doesn't get this service" in one step. Achieving that
today means running the bulk builder multiple times with different combinations, or deleting
unwanted individual pages by hand afterward.

**Design:** a simple grid — cities down one side, services across the top — for choosing which
combinations actually apply for a given client. Starts out fully checked (today's behavior, nothing
changes by default for existing clients); uncheck a box when a service genuinely doesn't belong in
a specific city.

## 6. Wizard and maintenance — the same screens, not two systems

The New Client wizard keeps its guided, step-by-step first-time experience — nothing about that
experience is removed. What changes is how it's built: it walks through the same real screens
(Block Library, Data Charts, the city/service grid) with sensible defaults pre-filled, instead of
having its own separate copy of "pick services, pick blocks" logic that could quietly drift out of
sync with the maintenance screens over time. Opening those same screens later to add a city or flip
a block is the identical action, not a different code path.

**Regeneration:** when a change affects pages that already exist (a block gets turned off, a
service drops out of a city), the system identifies which real pages are affected and runs them
through the regenerate/publish mechanism that already exists today (the same mechanism behind
"Generate / Refresh Selected" on a client's Pages tab) — not a new rebuild system.

## Build order

1. **Data Charts screen** — additive, no risk, closes a real missing capability immediately.
2. **Unify Home Values / Soil Risk** into the same chart system as the weather charts.
3. **Extend Block Library** to own Always/Default/Optional/Off at family, niche, *and* service
   level.
4. **Remove the old driver-resolution logic**, replaced by direct block-to-chart ties.
5. **Trim Niche Library**, retire Niche Information.
6. **Add per-city service selection.**
7. **Add the service-removal safety warning** (section 3a) — small, standalone, can land anytime.
8. **Rebuild the wizard** on top of the same screens; confirm regeneration handles all of the
   above.

Family deletion is explicitly **not** in this build order — see section 3a for why, pending
confirmation either way.

## Explicit non-goals

- Per-service overrides stay a checkbox, not an algorithm — the system doesn't get smarter at
  picking things, a human still decides every outcome.
- The pool-rotation/variety logic (what keeps two cities' pages for the same service from reading
  identically) is untouched — it's a working SEO mechanism, not part of this redesign.
- No new chart type gets promised without first confirming the real government/Census data it
  would need actually exists.
