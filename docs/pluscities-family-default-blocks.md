# Family → Default Blocks

**UPDATE 2026-12-05 (Block Library redesign, step 5):** the data model this whole doc describes
(family-level `default_*_blocks`/`always_*_blocks`/`happy_path_*_blocks`, the Always/Default/
Optional/Excluded buckets, the rankings and matrix below) is **unchanged and still accurate** — only
WHO edits it moved. The Niche Library admin screen (`admin/pluscities_niches.php`) lost these fields
entirely; **Block Library** (`admin/pluscities_blocks.php`) is now the only place any of this is
edited, at family, niche, *and* (new, step 3) service level via one Off/Optional/Default/Always
status control instead of the separate checkbox-grid/text-field split described below. Every
`drivers[]`/"driver-authoritative" mention below (the mechanism that once let `foundation-repair`/
`lawyer`/`insurance-agency` override composition per service) describes a system retired 2026-12-05
(step 4) — see `docs/pluscities-niche-to-page-architecture.md`'s own 2026-12-05 update for the full
writeup. Per-service overrides now work the plain way every other niche always has: Block Library's
Service Overrides, a flip-off checkbox, no driver list involved.

A per-family **happy-path default**: a recommended, smaller-than-the-full-pool block selection an
agency gets out of the box when creating a page, swappable from the family's real pool the same way
any pick always has been. Started 2026-11-26, one family at a time — reviewed here as each one gets
worked through, not all at once.

## FINAL DECISION — locked default vs. optional blocks per family (2026-11-26)

**Status: LOCKED AND SHIPPED, 2026-11-26.** All 4 families' picks below are live in
`niche_families/*.json` (seeded through the real `pluscities_family_save()` path) and read by
`pluscities_niche_resolved()` — every real niche under a family inherits them automatically, no
per-niche setup. **Block Library** (`admin/pluscities_blocks.php`) edits all 4 buckets (Off/Optional/
Default/Always) per family — and, since 2026-12-05, per niche and per service too — with real
save-time validation (moved here from the Niche Library's own form, see the 2026-12-05 update at the
top of this doc); the Add Page / New Client pickers pre-check the Default picks under a "Recommended"
heading, "Optional" below. A third consumer joined 2026-11-26:
the New Client wizard's "Multiple pages" bulk-create mode applies a service's happy-path picks to
every page it creates automatically, with no inline picker at all — see `docs/pluscities-system-
reference.md` §3.2a. Everything in this section is now
the real behavior, not a target to build toward. This is the one section to build against — everything
below it in this doc is the rationale/history that produced these numbers, kept for context, not a

**Note, 2026-11-28**: every "N furniture pieces" count below assumes a niche WITHOUT the new Soil &
Foundation Snapshot (`wants_soil_snapshot`, `docs/pluscities-system-reference.md` §2.3g) — that piece
is gated per NICHE, not per family, so it doesn't change any family's generic count here. Today it
applies to exactly one real niche, `foundation-repair` (home-trades), which would show 8 furniture
pieces, not home-trades' documented 7 — `hvac`/`water-damage-restoration`, the family's other real
niches, are still accurately 7.

**Update, 2026-12-01**: Legal's own numbers below (and the matrix further down) are now out of date —
reviewed and fixed live today, not just ranked on paper. `niche_families/legal.json`'s
`always_city_blocks` dropped `housing_stock`/`climate_data`, mirroring professional-services' already-
correct demotion (both are now in the pickable pool, not forced); `legal`'s `happy_path_city_blocks`
changed from `[reviews_from_city, seasonal_guide, hazards]` to `[reviews_from_city, housing_stock]` —
`housing_stock` moved from always-on straight into the happy-path default pick instead, so it still ships
on most pages, just as a swappable pick rather than a forced block. Legal's new real totals: always-on
down from 5 to 3 (`neighborhoods`, `common_problems`, `process`); DEFAULT picks now `reviews_from_city`,
`housing_stock` (city) + `why_choose_us`, `cited_expert_guidance`, `cost_factors` (service) — 5 picks, not
6; total blocks 4 spine + 3 always + 5 picks = 12 (was 15). Climate Chart furniture no longer renders by
default (`climate_data` isn't always-on or a default pick anymore, only available if manually picked from
the pool) — Housing Snapshot still renders, since furniture keys off an actual pick, not family
membership, and `housing_stock` is still a default pick. `lawyer` — the niche this section's own
"no real niche to check against" caveat was written about — also adopted `drivers[]` for the first time
this same day (`real-estate-law`/`bankruptcy` each got a `house-age`/`census_acs` driver) and got a real
`main` service (`personal-injury`), closing the exact gap that caveat called out. `professional-services`'
blocks/happy-path were unchanged today (only its family-level default `compliance_preset` moved from
`contractor` to `insurance`, a trap-closing fix with no live behavior change since `insurance-agency`
already had its own correct override) — `legal`'s default `compliance_preset` got the identical fix,
`contractor` → `legal`, also with no live behavior change (lawyer already overrides it). A 3rd content-fit
category was also established this session, worth recording here since it bears directly on any future
happy-path ranking: `med-spa`'s 10 elective/comparison-shopping treatments don't fit either `legal`'s
crisis-resolution framing or `insurance-agency`'s risk-assessment framing — no driver was added to any
`med-spa` service on purpose, rather than forcing a bad-fit reuse of `housing_stock`/Census data the same
mistake already caught once this session for `lawyer`. See `docs/pluscities-family-niche-blocks.md` and
`docs/pluscities-niche-to-page-architecture.md` for the full mechanics, and the Roadmap tab's 2026-12-01
entry for the complete session writeup, including two real platform bugs found live (a SQLite concurrency
crash, since fixed in code; the `invented_prices` validator still wrongly flagging generic pricing
phrases, still open).

second source of truth. "Default" means ships on every new page automatically (spine + always-on +
the pre-selected happy-path picks); "Optional" means still in the family's pool and swappable in, just
not pre-checked. Word targets are prose only (spine + always-on + default picks) and exclude furniture
(charts/maps/tables aren't competing for the same uniqueness scrutiny as written prose — see "Why this
exists" below).

### Home-trades
- **Target word count:** ~1,200–1,800 words
- **Total blocks:** 15 (4 spine + 5 always-on + 6 default picks) + 7 furniture pieces
- **DEFAULT** — spine: `hero`, `overview`, `faq`, `service_area` · always-on: `housing_stock`,
  `neighborhoods`, `climate_data`, `common_problems`, `process` · picks: `reviews_from_city`,
  `hazards`, `seasonal_guide` (city) + `why_choose_us`, `cost_factors`, `cited_expert_guidance`
  (service)
- **OPTIONAL** (pool, not pre-selected): `permits`, `utilities`, `hoa_rules` (city) + `repair_vs_replace`,
  `maintenance`, `niche_data_table`, `before_the_tech_arrives` (service)

### Legal
- **Superseded 2026-12-01 — see the "Update, 2026-12-01" note near the top of this doc.** The numbers
  immediately below are what shipped 2026-11-26; real as of today's fix: **Total blocks:** 12 (4 spine +
  3 always-on + 5 default picks) + 6 furniture pieces (Climate Chart no longer fires by default).
  **DEFAULT** picks — city: `reviews_from_city`, `housing_stock` · service: `why_choose_us`,
  `cited_expert_guidance`, `cost_factors`. **Always-on** down to `neighborhoods`, `common_problems`,
  `process` (`housing_stock`/`climate_data` demoted out). `seasonal_guide`/`hazards` dropped from the
  happy path into plain pool status (still pickable, just not pre-checked).
- **Original 2026-11-26 numbers, kept for history:**
- **Target word count:** ~1,200–1,800 words
- **Total blocks:** 15 (4 spine + 5 always-on + 6 default picks) + 7 furniture pieces
- **DEFAULT** — spine: `hero`, `overview`, `faq`, `service_area` · always-on: `housing_stock`,
  `neighborhoods`, `climate_data`, `common_problems`, `process` · picks: `reviews_from_city`,
  `seasonal_guide`, `hazards` (city) + `why_choose_us`, `cited_expert_guidance`, `cost_factors`
  (service)
- **OPTIONAL** (pool, not pre-selected): `permits`, `utilities`, `hoa_rules` (city, flagged `pool⚠` —
  no real fit against any of the 4 niches actually on the roadmap) + `niche_data_table` (service)
- **Confidence note, updated 2026-11-27, now resolved 2026-12-01:** `lawyer` is now a real, built niche
  with `drivers[]` adopted (`real-estate-law`/`bankruptcy` → `house-age`/`census_acs`) and a real `main`
  service (`personal-injury`) — this family's picks HAVE now been checked against a real niche, the gap
  this note originally flagged.

### Professional-services
- **Target word count:** ~900–1,400 words — down from the original ~1,200–1,800 estimate now that
  `common_problems` is gone (see below); not re-measured against real generated pages yet.
- **Total blocks:** 12 (4 spine + 2 always-on + 6 default picks) + 7 furniture pieces — down from 15,
  2026-11-27: this family's `always_service_blocks` lost `common_problems` entirely (no real
  "common problems" framing fits any professional-services niche), so always-on dropped from 5 to 2.
- **DEFAULT** — spine: `hero`, `overview`, `faq`, `service_area` · always-on: `neighborhoods`,
  `process` · picks: `reviews_from_city`, `seasonal_guide`, `hazards` (city) + `why_choose_us`,
  `cited_expert_guidance`, `cost_factors` (service) — the 6 default picks are unchanged; only the
  always-on set shrank.
- **OPTIONAL** (pool, not pre-selected): `climate_data`, `housing_stock`, `permits`, `utilities`,
  `hoa_rules` (city) + `niche_data_table` (service). `climate_data`/`housing_stock` moved here FROM
  always-on, 2026-11-27 — genuinely fits `insurance-agency` (weather/home-value risk is real content
  for home/auto insurance) but not a general-practice `lawyer` page, so demoted to optional rather
  than staying forced; an insurance-specific page can still pick them in manually. `common_problems`
  is gone from the pool entirely, not just demoted — no professional-services niche has a natural
  "common problems" section the way a repair trade does.
- **Confidence note, updated 2026-11-27:** this family now has a real niche (`insurance-agency`,
  built 2026-11-26) and its block fit has actually been checked against it — the fix above is the
  result, not a remaining open question the way Legal's still is.

### Medical-wellness
- **Target word count:** ~900–1,300 words — scaled down from the other 3 families' 1,200–1,800
  target in proportion to this family's smaller default block count (11 vs. 15), not a separate guess
- **Total blocks:** 11 (4 spine + 3 always-on + 4 default picks) + 5 furniture pieces (no Housing
  Snapshot/Climate Chart by default — this family never carries `climate_data`)
- **DEFAULT** — spine: `hero`, `overview`, `faq`, `service_area` · always-on: `neighborhoods`,
  `common_problems`, `process` · picks: `reviews_from_city` (city) + `why_choose_us`,
  `cited_expert_guidance`, `cost_factors` (service)
- **OPTIONAL** (pool, not pre-selected): `housing_stock` (city — deliberately excluded from default,
  not just unranked: demoted from always-on this same week for lacking real content tie-in to a
  medical-office visit) + `maintenance`, `repair_vs_replace`, `niche_data_table` (service)

**What shipped, 2026-11-26** (was "what implementation needs" — now built, see
`docs/pluscities-system-reference.md` §2.3c for the full writeup): `happy_path_city_blocks[]` /
`happy_path_service_blocks[]` fields on every `niche_families/*.json`, seeded with exactly the
DEFAULT pick lists above; `pluscities_niche_resolved()` passes them through, clipped to each niche's
real resolved pool; Block Library edits them with real validation (Niche Library's own form, 2026-11-26
through 2026-12-05); the Add Page / New Client pickers pre-check them under a Recommended heading.
**Deliberately still deferred, same
reasoning as before**: the deterministic per-city variance picker (so real pages don't all draw the
identical N-of-M picks verbatim) and any per-niche override of the happy-path list — neither is
needed for this to work correctly today, and both can layer onto the same 2 fields later without a
data model change.

## Matrix — every block × every family, at a glance

Status as of 2026-11-26, now live in code (see "FINAL DECISION" above) — this matrix was originally a
design/ranking reference before a real `happy_path_*_blocks` field existed; it still accurately
describes the shipped data, just verify against `niche_families/*.json` directly (or the live Block
Library tab, the real editor of this data since 2026-12-05) if this doc and the code ever disagree.

**Legend:** `ALWAYS` = auto-included, never pickable · `PICK` = this doc's happy-path default ·
`pool` = in the family's pickable pool (per `niche_families/*.json`), available but not a happy-path
default · `pool⚠` = technically in the pool per the JSON blueprint, but this review found it doesn't
really fit any niche currently on the roadmap for this family — dead weight today, a candidate for a
future niche-level `blocks_off` trim once a real niche exists (see Legal's "Follow-up finding" below)
· `—` = not in this family's pool at all, excluded at the family level because it genuinely doesn't
apply to this kind of business.

| CITY BLOCKS | Home-Trades | Legal | Prof-Services | Medical-Wellness |
|---|---|---|---|---|
| `climate_data` | ALWAYS | pool (demoted, 2026-12-01 — see the Update above) | pool (demoted, 2026-11-27 — see the family-niche-blocks.md update) | — |
| `housing_stock` | ALWAYS | PICK (happy-path default, 2026-12-01 — was ALWAYS) | pool (demoted, 2026-11-27 — see the family-niche-blocks.md update) | pool (demoted — see Medical-wellness section) |
| `soils_geology` | pool (new, 2026-11-29 — see below) | — | — | — |
| `neighborhoods` | ALWAYS | ALWAYS | ALWAYS | ALWAYS |
| `reviews_from_city` | PICK | PICK | PICK | PICK |
| `seasonal_guide` | PICK | pool (2026-12-01 — dropped from legal's happy path, still in the pool) | PICK | — |
| `hazards` | PICK | pool (2026-12-01 — dropped from legal's happy path, still in the pool) | PICK | — |
| `permits` | pool | pool⚠ | pool⚠ | — |
| `hoa_rules` | pool | pool⚠ | pool⚠ | — |
| `utilities` | pool | pool⚠ | pool⚠ | — |

| SERVICE BLOCKS | Home-Trades | Legal | Prof-Services | Medical-Wellness |
|---|---|---|---|---|
| `common_problems` | ALWAYS | ALWAYS | ALWAYS | ALWAYS |
| `process` | ALWAYS | ALWAYS | ALWAYS | ALWAYS |
| `why_choose_us` | PICK | PICK | PICK | PICK |
| `cited_expert_guidance` | PICK | PICK | PICK | PICK |
| `cost_factors` | PICK | PICK | PICK | PICK |
| `maintenance` | pool | — | — | pool |
| `repair_vs_replace` | pool | — | — | pool |
| `niche_data_table` | pool (dup-risk) | pool (dup-risk) | pool (dup-risk) | pool (dup-risk) |
| `before_the_tech_arrives` | pool (weakest — 1/21 live-page picks) | — | — | — |

**What jumps out:** `legal`/`professional-services` carry 3 `pool⚠` cells each (`permits`/`hoa_rules`/
`utilities`) — still technically in their pool per the JSON, but this pass found none of them has a
real fit against any niche actually planned for that family (see Legal's section below). `medical-
wellness` is the most trimmed family overall — 6 of 9 city blocks and 1 of 9 service blocks are
excluded outright, not just unranked, because they describe home-visit/field-service concepts
(hazards, permits, utilities, hoa_rules, seasonal trade cycles, a technician arriving) that don't
describe an office-visit business at all. `niche_data_table` is `pool`-only in every family for the
same reason: it's shared verbatim across every client/city in a niche, a deliberate duplicate-content
guard, not an oversight.

## Why this exists (separate from `docs/pluscities-family-niche-blocks.md`)

That doc defines what each family's pool *is*. This doc defines what a page should actually *ship
with by default* — a real gap found while reviewing home-trades: the pickable pool's "choose up to
N" cap had never been revisited after 3 city blocks and 2 service blocks were promoted to always-on
(2026-11-25/26 work). For home-trades specifically, the remaining pickable city pool was exactly 6
items and the cap also 6 — meaning there's no actual choice happening; every page already
includes all 6 remaining pool blocks whether an agency picks anything or not. Lowering the cap alone
doesn't fix this, because most agencies never touch the picker — they accept whatever's pre-checked.
**The default selection, not the cap, is what determines real-world page composition.**

**Update, 2026-11-29**: a new block, `soils_geology`, was added to home-trades' pickable city pool
(`docs/pluscities-niche-to-page-architecture.md`, built for `foundation-repair`'s new driver-
authoritative services) — home-trades' pickable city pool is now 7 of 10, not 6 of 9, so the "no real
choice happening" finding above is slightly less absolute than when it was written, though still
mostly true. `soils_geology` was not added to home-trades' `happy_path_city_blocks`, so it sits in the
plain "Optional" bucket today, same as `permits`/`hoa_rules`/`utilities` above — it only actually
appears on a page automatically for a service whose own `drivers[]` list pulls it in (currently just
`foundation-repair`'s 3 driver-equipped services), not via this family-wide happy-path mechanism.

**Design principle — a ranked preference list, not a fixed set.** A happy path that's one static
trio used verbatim on every page would just recreate the same problem one level down (3 pool blocks
quietly becoming pseudo-always-on, identical page to page). Instead, each family below gets a
**ranked preference list** across its pool, and the actual per-page selection should draw from the
top of that list with **deterministic variance keyed per city** (reusing the exact mechanism Safety
Toolkit already uses — a crc32 hash picking 3 of 5 items per client domain, proven in production) —
real pages differ from each other while still skewing toward the blocks that are genuinely most
valuable. This hasn't been implemented in code yet; this doc is the design reference for when it is.

**Target page shape, established while reviewing home-trades, applies to every family:**
- ~12-16 real content blocks (spine + always-on + happy-path picks), not the full pool
- ~1,200-1,800 words of real unique AI-written prose (excludes furniture — charts/maps/tables/reviews
  aren't competing for the same uniqueness scrutiny as prose)
- Furniture (automatic, data-gated, not a pick) adds page weight but not prose-duplication risk

## Home-trades — ✅ reviewed, 2026-11-26

**City pool ranking** (pool of 6 after always-on subtraction; pick target 3):
1. `reviews_from_city` — real client reviews, inherently unique, highest trust value
2. `hazards` — directly ties the service to a real local reason to need it
3. `seasonal_guide` — maps to real trade demand cycles (freeze-thaw, summer heat, storm season)
4. `permits` — valuable but narrower (matters most for install/electrical-type work)
5. `utilities` — lower direct customer relevance
6. `hoa_rules` — situational, only bites for HOA-heavy markets

**Service pool ranking** (pool of 7 after always-on subtraction; pick target 3):
1. `why_choose_us` — client-grounded (AI-written from the client's own profile facts), unique by
   construction
2. `cost_factors` — client-grounded, unique by construction, highest search-intent match
3. `cited_expert_guidance` — independently AI-generated per page, adds E-E-A-T
4. `repair_vs_replace` — genuinely useful for HVAC/roofing-type decisions, situational by trade
5. `maintenance` — same tier as above
6. `niche_data_table` — valuable but **shared verbatim across every client and city in the niche** —
   deliberately kept pool-only, not a happy-path default, specifically because of that duplicate-
   content exposure (the uniqueness validator only compares a client's own pages against each other,
   never cross-client, so nothing else catches this)
7. `before_the_tech_arrives` — confirmed lowest real-world value (picked on just 1 of 21 real pages
   in the sample that drove the always-on promotions)

**Full render sequence** (spine + always-on + furniture insertion points, as the engine actually
builds it — furniture positions confirmed against `docs/pluscities-system-reference.md` §2.3a's
render-loop table):

```
hero
  → trust_bar (furniture)
overview
[city: housing_stock, neighborhoods, climate_data (always-on) + happy-path picks]
  → Housing Snapshot (furniture, right after housing_stock)
  → Climate Chart(s) (furniture, right after climate_data)
[service: common_problems, process (always-on) + happy-path picks]
  → cta_band (furniture, right before faq)
faq
service_area
  → City Info (furniture)
  → Area Map (furniture)
  → Safety Toolkit (furniture, always last)
```

**Totals:** 4 spine + 5 always-on + 6 happy-path picks = 15 content blocks, plus 7 furniture pieces.
Target real prose: ~1,200-1,800 words.

**Status:** design locked 2026-11-26. Not yet implemented in code — no `happy_path_city_blocks`/
`happy_path_service_blocks` field exists on `niche_families/home-trades.json` yet, and the
deterministic-variance picker mechanism described above hasn't been built. This is the reference for
when that work happens.

## Legal — ✅ reviewed, 2026-11-26

**Superseded in part, 2026-11-27 and 2026-12-01 — see the "Update, 2026-12-01" note near the top of this
doc.** `lawyer` is now a real, built niche with `drivers[]` adopted, and the family's always-on/happy-path
sets below are no longer what's live (`housing_stock`/`climate_data` are out of always-on; the happy path
is now `reviews_from_city`+`housing_stock`, not `reviews_from_city`+`seasonal_guide`+`hazards`). The
detailed pool rankings immediately below are still accurate as *pool* commentary (what's available and
why) — only the DEFAULT/ALWAYS labeling has changed.

**Caveat up front, unlike home-trades:** home-trades' ranking was grounded in 21 real live pages'
pick-frequency data. `legal` has **no live niche built yet** (per `docs/pluscities-family-niche-
blocks.md`), so there's no real page to measure against — the ranking below is a generic logical
best-guess for "some law firm," not an empirical one, and should be revisited once a real legal niche
(personal injury, real estate, estate planning, etc.) gets built and produces real pages. Flagging this
honestly rather than presenting it with the same confidence as home-trades' data-backed picks.

**Follow-up finding, second pass:** the ranking below originally justified `hoa_rules`/`permits` with
real-estate/HOA-dispute examples — but checking against `docs/pluscities-niche-roadmap.md`'s actual
planned legal niches (personal injury attorney, family law attorney, DUI/criminal defense attorney,
estate planning attorney), **none of them is real-estate law.** Re-checked against the real 4:
`hoa_rules`/`permits`/`utilities` have no genuine fit with any of them — marked `pool⚠` in the matrix
above, not just low-ranked. `seasonal_guide` turns out to be the most broadly-applicable pick across
all 4 real niches (personal injury's weather-correlated accidents, family law's custody-schedule
timing around the school year/holidays, DUI's holiday-enforcement spikes, estate planning's year-end
tax timing) — a stronger pick than it first looked. `hazards` stays the best available #3: strong for
personal injury (the first legal niche listed on the roadmap) even though it has no fit for the other
3. The real fix here is a **niche-level**, not family-level, one: once personal injury (or any of the
4) gets built, that niche's own `blocks_off[]` should denylist whichever of
`hoa_rules`/`permits`/`utilities`/`hazards` don't apply to it — the same mechanism
`niche_families/*.json` already uses for family-level exclusions, just applied one level down. A
single family-wide ranking is a structurally weaker fit for `legal` than for `home-trades`, because
home-trades niches (HVAC, plumbing, roofing...) share a genuinely similar relevance pattern with each
other in a way personal injury / family law / DUI / estate planning do not — `legal` may be the one
family where the happy path eventually needs to live at the niche level, not the family level.

**City pool ranking** (pool of 6 after always-on subtraction, identical pool to home-trades — `legal`
doesn't trim the city side, only the service side; pick target 3):
1. `reviews_from_city` — universal trust signal, arguably even higher-stakes for legal than for a
   repair trade (attorney selection is a high-trust, high-stakes decision, and reviews are how most
   people shop for one)
2. `seasonal_guide` — the one city block with plausible relevance across *most* legal practice areas
   (tax deadlines, open-enrollment benefits timing, year-end estate planning, back-to-school custody
   schedule changes) rather than tying to just one
3. `hazards` — strong fit for personal injury specifically (one of the most common, highest-value real
   law-firm niches), weak-to-irrelevant for others — ranked here as a bet on which niche gets built
   first, not a universal fit
4. `hoa_rules` — strong fit for real-estate/HOA-dispute practices, same niche-dependency caveat as
   `hazards`
5. `permits` — real-estate/land-use relevance, narrower than `hoa_rules`
6. `utilities` — weakest general tie-in (eminent-domain/utility-law edge case only)

**Service pool ranking** (pool of 4 after always-on subtraction — smaller than home-trades' 7 because
`legal` already drops `repair_vs_replace`/`maintenance`/`before_the_tech_arrives` at the family level;
pick target 3, which leaves exactly 1 excluded):
1. `why_choose_us` — client-grounded, unique by construction, same reasoning as home-trades
2. `cited_expert_guidance` — E-E-A-T value is higher here than for home-trades: legal advice is
   explicitly YMYL ("Your Money or Your Life") content under Google's own quality guidelines, which
   weight E-E-A-T more heavily than for a repair-trade page
3. `cost_factors` — client-grounded, high search-intent match ("how much does a lawyer cost," "attorney
   fees for X")
4. `niche_data_table` — excluded from the happy path for the same reason as home-trades: shared
   verbatim across every client and city in the niche, deliberately kept pool-only to avoid duplicate-
   content exposure

**Full render sequence** (same spine/always-on/furniture positions as home-trades — furniture
placement is an engine-level loop, not family-configurable, per `docs/pluscities-system-reference.md`
§2.3a; `legal` carries `climate_data` in its always-on set, so Housing Snapshot and Climate Chart both
render here too):

```
hero
  → trust_bar (furniture)
overview
[city: housing_stock, neighborhoods, climate_data (always-on) + happy-path picks]
  → Housing Snapshot (furniture, right after housing_stock)
  → Climate Chart(s) (furniture, right after climate_data)
[service: common_problems, process (always-on) + happy-path picks]
  → cta_band (furniture, right before faq)
faq
service_area
  → City Info (furniture)
  → Area Map (furniture)
  → Safety Toolkit (furniture, always last)
```

**Totals:** 4 spine + 5 always-on + 6 happy-path picks = 15 content blocks, plus 7 furniture pieces —
same totals as home-trades, since both families share the same pool/pick shape (6 city, pick 3;
service pool size differs but pick target is still 3). Target real prose: ~1,200-1,800 words.

**Status:** design locked 2026-11-26, **lower-confidence than home-trades** per the caveat above — no
`happy_path_city_blocks`/`happy_path_service_blocks` field exists on `niche_families/legal.json` yet,
same as home-trades. Revisit this ranking (not just implement it as-is) once a real legal niche exists.

## Professional-services — ✅ reviewed, 2026-11-26

Block config is byte-identical to `legal` (confirmed in `docs/pluscities-family-niche-blocks.md`'s
family-consolidation review — both are untested stubs, kept as two families on the bet that a real
niche in each will eventually diverge). Same caveat as `legal` applies: no live niche yet, so this is
a generic best-guess ranking, not data-backed.

**City pool ranking** — identical pool to `legal`, reasoning reframed for accounting/financial-
advising/consulting businesses instead of law firms:
1. `reviews_from_city` — same universal trust logic, high-stakes purchase decision
2. `seasonal_guide` — the single strongest fit in this family: tax season is the dominant demand cycle
   for the most likely first professional-services niche (accounting/tax prep), a stronger fit than it
   had for `legal`
3. `hazards` — weak fit generically (no obvious professional-services niche ties to physical hazards
   the way personal-injury law does) — kept at the same rank as `legal` only for consistency; flagged
   as the weakest of the three picks here, first thing to re-rank once a real niche exists
4. `hoa_rules` — niche-dependent (property-management consulting)
5. `permits` — niche-dependent (business-licensing consultants)
6. `utilities` — weakest tie-in

Pick target 3: `reviews_from_city`, `seasonal_guide`, `hazards` — pick #3 is the lowest-confidence
single choice of any family's happy path in this doc; expect `permits` or `hoa_rules` to replace it
depending which real niche gets built first.

**Service pool ranking** — identical pool and reasoning to `legal` (same 4 items, byte-identical
config): `why_choose_us`, `cited_expert_guidance`, `cost_factors` as the happy-path picks,
`niche_data_table` pool-only for the same duplicate-content reason. Financial/tax advice is also YMYL
content, so `cited_expert_guidance`'s E-E-A-T value carries over from `legal`'s reasoning unchanged.

**Render sequence / totals:** identical structure to `legal` and `home-trades` (furniture positions are
engine-level, not family-specific) — 4 spine + 5 always-on + 6 happy-path picks = 15 content blocks,
plus 7 furniture pieces.

**Status:** design locked 2026-11-26, same no-live-niche caveat as `legal`.

## Medical-wellness — ✅ reviewed, 2026-11-26

Different shape from the other 3 families — a much smaller city pool (3 types total vs. 9), and the
only family where `housing_stock` is NOT in the always-on set (demoted back to pickable 2026-11-26
after a direct content-fit review found no real tie-in between Census home-value stats and a dental
visit — see `docs/pluscities-system-reference.md` §2.3a). **Update, 2026-12-25: no longer a
no-empirical-data family.** `med-spa` already has 3 real clients (`lumina-med-spa`, `premier-med-spa`,
`complete-beauty-medical-spa-and-salon`). `dental-practice` (the niche this section was originally
written against as a stub) was taken from 2 unvalidated services with zero clients to 9 real services
and its own first real client, `apex-dental-institute` (9 Raleigh-Durham NC cities, 12 real pages, 3
already live) — the "stub with no real pages" framing below is historical, not current.

**City pool ranking** (pool of only 2 after always-on subtraction — `neighborhoods` is the only
always-on city block for this family; pick target **1, not 3** — a pool of 2 can't support a 3-pick
happy path without just including everything, which would recreate the exact "cap equals pool size,
no real choice" problem this doc exists to fix):
1. `reviews_from_city` — same universal trust logic, arguably the single highest-value block in this
   entire family given how review-driven patients already are when choosing a medical/dental provider
2. `housing_stock` — **deliberately left out of the happy path, not just ranked low**: it was demoted
   from always-on to pickable this same week specifically because direct review found no real
   content tie-in to a medical-office visit. Promoting it straight back into the happy-path default
   would quietly undo that finding one layer down — the exact failure mode this doc's "Why this
   exists" section describes. Left pool-only, available if an agency wants it, not pre-selected.

**Service pool ranking** (pool of 6 after always-on subtraction — the biggest practical difference
from home-trades: `before_the_tech_arrives` is the *only* block this family drops at the family level,
so `repair_vs_replace`/`maintenance` both stay, unlike `legal`/`professional-services` which drop all
3; pick target 3):
1. `why_choose_us` — client-grounded, same reasoning as every other family
2. `cited_expert_guidance` — highest E-E-A-T value of any family here: medical/health content is the
   textbook YMYL category under Google's own quality guidelines, more so than legal or financial advice
3. `cost_factors` — high search-intent match ("cost of a dental cleaning," "how much does an implant
   cost")
4. `maintenance` — just below the top 3: fits well generically (ongoing checkups/preventive care
   applies to nearly any medical-wellness niche) but home-trades' own top-3 didn't include its
   `maintenance` either, kept consistent
5. `repair_vs_replace` — fits some medical-wellness niches well (dental: repair a tooth vs. replace it
   with an implant; orthopedic: repair a joint vs. replace it) but not others (a wellness/mental-health
   practice has no equivalent) — niche-dependent, same caveat as the niche-dependent `legal` picks
6. `niche_data_table` — pool-only, same duplicate-content reasoning as every other family

**Render sequence:** same engine-level furniture positions as the other 3 families, **except no
Climate Chart** — this family never carried `climate_data` in its city pool at all (per §2.3a: "not
medical-wellness — its family never had climate_data to begin with"), so that insertion point never
fires here. Housing Snapshot furniture also won't fire by default since `housing_stock` isn't a
happy-path pick — furniture keys off an actual city-block *pick*, not family membership, so it would
still render if an agency manually added `housing_stock` from the pool.

```
hero
  → trust_bar (furniture)
overview
[city: neighborhoods (always-on) + reviews_from_city (happy-path pick)]
  (no Housing Snapshot / Climate Chart furniture by default — see above)
[service: common_problems, process (always-on) + happy-path picks]
  → cta_band (furniture, right before faq)
faq
service_area
  → City Info (furniture)
  → Area Map (furniture)
  → Safety Toolkit (furniture, always last)
```

**Totals:** 4 spine + 3 always-on (1 city + 2 service, vs. the other 3 families' 5) + 4 happy-path
picks (1 city + 3 service) = 11 content blocks, plus 5 furniture pieces (no Housing Snapshot/Climate
Chart by default). Noticeably lighter than the other 3 families' 15-block/7-furniture shape — now
worth actually revisiting: both real niches in this family have real pages (`med-spa` with 3 clients,
`dental-practice` with its first), so whether this family warrants its own target word/block count
rather than the shared ~12-16 block / ~1,200-1,800-word target set at the top of this doc is a
decision that can be made against real page content now, not deferred for lack of data.

**Status:** design locked 2026-11-26. No longer the lowest-confidence family by lack of empirical
data — both real niches now have real clients and real pages — but the design itself (smallest pool,
genuinely different shape from the other 3 rather than a smaller copy) hasn't been re-reviewed against
that real data yet.

---

**All four families now reviewed.** Next real step is implementation (the `happy_path_*_blocks`
fields on each `niche_families/*.json` + the deterministic per-city variance picker described in
"Design principle" above), not further design.
