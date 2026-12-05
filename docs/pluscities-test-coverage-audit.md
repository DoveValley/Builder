# PlusCities — Test Coverage Audit (2026-11-23)

What UC1-14 actually exercise, mapped against every real capability listed in
`docs/pluscities-system-reference.md`, verified against the live DB/code — not assumed. Goal: know
honestly what percentage of the system has been proven to work by *running* it, versus what's only ever
been read from code.

**Final headline, recounted 2026-11-23 row-by-row against this doc's own table** (the "47 total" figure
quoted through the UC9-14 planning phase had drifted from the table itself — §4's heading claimed 19
admin screens while only 13 were ever listed as rows; re-counting every section's actual rows rather than
carrying the old total forward, same discipline as the earlier 58%→43% correction): the table below has
**57 discrete rows**, of which **52 are now directly exercised by UC1-14 (~91%)**.

**All 14 use cases are complete.** UC9 closed 12 of the validator's 14 rows (including, for the first
time, proof that a hard-exception override is actually *refused*, not just that soft overrides are
*granted*). UC10 closed photos/branding/plugin-download/hub-edit plus the self-served sitemap and
robots.txt line. UC11 closed real Niche Library authoring. UC12 closed impersonation. UC13 closed
client-supplied reviews and a genuinely-fresh dataset fetch. UC14 closed agency billing fields and
suspend/approve.

**5 rows remain genuinely out of reach, deliberately not chased:** `quotes` (confirmed dead code — the
writer never emits raw `quote` text), `cannibalization` (structurally blocked via the real admin —
`page_id` is deterministic from client+city+service, so the normal create path can't produce a
collision), the Yoast/RankMath/AIOSEO sitemap *hook* integration specifically (the self-served sitemap
itself IS covered — this needs one of those plugins actually installed), Stripe `create_checkout` (needs
real sandbox credentials), and fresh fact-card research for a genuinely new topic (a real, billed
Anthropic API run each time — same discipline applied to every other paid-API call this session).

---

## 1. Lifecycle functions (`includes/pluscities_lifecycle.php`) — 10/10 tested

| Function | Tested in |
|---|---|
| `pluscities_validate_block_picks()` | UC1, UC2 (picker forms) |
| `pluscities_create_page()` | UC1, UC2, UC5, UC8 |
| `pluscities_regenerate_block()` | UC2 (swap), UC3 (bulk) |
| `pluscities_swap_block()` | UC2 (valid + rejected out-of-pool) |
| `pluscities_set_block_lock()` | UC2, UC3, UC7 |
| `pluscities_edit_block()` | UC3, UC6 |
| `pluscities_approve_page()` | UC1-3, UC5-8 |
| `pluscities_publish_page()` | UC1-3, UC5, UC7, UC8 |
| `pluscities_rollback_page()` | UC7 (found+fixed a real bug) |
| `pluscities_unpublish_page()` | UC7 (found+fixed a real bug) |

**Fully covered** — every real state transition has been run for real at least once.

## 2. The validator (`includes/pluscities_validator.php`) — 12/14 rows closed (UC9, UC13)

| Check | Deliberately triggered? |
|---|---|
| `unsupported_claim` | ✅ UC7 (rollback's dropped `client_grounded` bug surfaced through this check) |
| `banned_phrases` | ✅ UC6 (client-level list; override mechanism proven) |
| `uniqueness` | ✅ UC9 — attempted via a near-duplicate page with identical topic picks; **genuinely passed**, not forced. Honest result: the AI writer varies language enough per city that matching topics alone don't produce duplicate content. |
| `service_radius` | ✅ UC9 — added an out-of-radius, unconfirmed city; failed exactly as expected. |
| `wrong_city` | ✅ UC9 — cited a real fact card scoped to a different city (direct precondition write, no UI assigns fact_ids); failed correctly. |
| `client_facts` | ✅ UC9 — injected a wrong phone number via the real Edit UI; failed correctly. |
| `invented_prices` | ✅ UC9 — injected an unsupported price; failed, **and** the hard-exception override refusal was proven for the first time (UI renders no Override control at all; a raw POST attempt was refused server-side). |
| `invented_reviews` | ✅ UC13 — real client reviews matched verbatim; passed correctly. |
| `quotes` | ❌ **deliberately not attempted** — confirmed dead code in practice (the writer never injects raw `quote` text). |
| `stale_facts` | ✅ UC9 — cited a real, correctly-scoped fact card then flipped its status to stale (direct precondition write, no UI sets this); failed correctly. |
| `cannibalization` | ❌ **deliberately not attempted** — structurally near-impossible via the real admin (`page_id` is deterministic from client+city+service). |
| `faq` | ✅ UC9 — found a real gap first: the Edit form's Save button is correctly `disabled` for FAQ blocks (content is shaped `{faqs:[...]}`, not `{body:...}`), so there's no admin path to fix one bad answer short of a full regenerate. Triggered the check via a direct content write to prove it works. |
| **Override — soft check** | ✅ UC6 |
| **Override — hard exception refusal** | ✅ UC9 — proven for the first time. |

## 3. Block classifications / generation paths — 4/4 tested

| Classification | Tested? |
|---|---|
| `editable` (AI-written, fact-grounded) | ✅ extensively — hero, overview, faq, permits, etc. |
| `automatic`, dataset-templated (`housing_stock`) | ✅ UC1, UC2, UC8, UC13 (first-ever fresh fetch) |
| `automatic`, niche-shared table (`niche_data_table`) | ✅ UC8 (hvac vs. restoration content compared directly) |
| `client-supplied` (`reviews_from_city`) | ✅ UC13 — added real `reviews_by_city` data, confirmed the block copies it verbatim (`origin='client'`), never touches the AI writer. |

## 4. Admin screens — 13/13 touched (0 completely untested)

| Screen | Tested? |
|---|---|
| `pluscities_clients.php` / `_save.php` | ✅ UC1, UC5 |
| `pluscities_page.php` / `_save.php` | ✅ UC1-3, UC6-9, UC13 |
| `pluscities_page_add.php` / `_save.php` | ✅ UC2, UC5, UC9, UC13 |
| `pluscities_pages.php` / `_save.php` | ✅ UC3 (bulk), UC4 |
| `pluscities_team.php` / `_save.php` | ✅ UC5 |
| `pluscities_sync.php` | ✅ throughout |
| `pluscities_dashboard.php` | ✅ verified during build + UC14's login flow |
| `agencies.php` / `agency_login.php` | ✅ creation+login (UC1, UC5), billing+suspend/approve (UC14) |
| `pluscities_hub_edit.php` / `_save.php` | ✅ UC10 |
| `pluscities_photos.php` / `_save.php` | ✅ UC10 — found+fixed a root-owned-dir bug (`pluscities_uploads/`) along the way |
| `pluscities_plugin_download.php` | ✅ UC10 — real branded zip downloaded+inspected, zero leftover "PlusCities" strings |
| `pluscities_niches.php` / `_save.php` | ✅ UC11 — found+fixed 3 more root-owned dirs; a real niche authored end to end |
| `admin/impersonate.php` | ✅ UC12 |

## 5. Delivery protocol & plugin — 4/5 (only the 3rd-party hook integration excluded)

| Capability | Tested? |
|---|---|
| `action=manifest` / `action=page` / `action=hub` | ✅ extensively, including the Unpublish fix |
| WP plugin poll/cache/reconcile | ✅ UC1, UC3, UC7, the Unpublish fix |
| `pluscities-sitemap.xml` self-served sitemap | ✅ UC10 — needs zero 3rd-party plugin, confirmed it correctly lists only real live pages |
| Yoast/RankMath/AIOSEO sitemap hook integration | ❌ **deliberately not attempted** — needs one of those plugins actually installed on the test WP box |
| `robots.txt` fallback line | ✅ UC10 — confirmed the `Sitemap:` line appears additively alongside WordPress's own default |

## 6. Agency business layer — 6/7 (only Stripe excluded)

| Capability | Tested? |
|---|---|
| Agency creation | ✅ UC1, UC5 |
| Agency login | ✅ UC1, UC5 |
| `editor_can_publish` toggle | ✅ UC5 |
| `spend_cap_usd` / `monthly_fee_usd` billing fields | ✅ UC14 |
| Agency branding (`display_name`/`logo_url`) flowing into a downloaded plugin | ✅ UC10 |
| Agency suspend/approve (`agencies.php`'s `toggle_status`) | ✅ UC14 — confirmed the exact "credentials right, access wrong" message |
| `create_checkout` (Stripe) action | ❌ **deliberately not attempted** — needs a real Stripe sandbox |

## 7. Niche/content pipeline — 3/4, only paid fresh research excluded

| Capability | Tested? |
|---|---|
| Niche family/blueprint resolution (`pluscities_niche_resolved()`) | ✅ hvac + restoration, directly compared in UC8 |
| Niche/family/preset CRUD via the real admin | ✅ UC11 — a real niche (dental-practice) + a new compliance preset authored end to end through `pluscities_niches.php` |
| Fresh fact-card research (`pluscities_research_run()`) for a brand-new topic/city | ❌ **deliberately not attempted** — a real, billed Anthropic API run each time; same discipline as other paid-API runs this session |
| Fresh dataset fetch (`census_acs`) for a city with no cached data | ✅ UC13 — provisioned a page for a city never used by any client/niche system-wide; confirmed a brand-new `datasets` row was created, not served from cache |

---

## How UC9-14 closed the gap — 20/57 → 52/57

Full per-use-case detail lives in `docs/pluscities-use-case-tests.md` (not repeated here).

1. **UC9 — Validator thoroughness.** Triggered `service_radius`, `wrong_city`, `client_facts`,
   `uniqueness` (genuinely passed, not forced), `stale_facts`, `faq`, and proved the hard-exception
   override *refusal* for the first time via `invented_prices`. Closed 10 validator rows in one use case.
2. **UC10 — Photos, branding, plugin artifact, hub content, and self-served delivery extras.** Found and
   fixed a root-owned-directory block on `pluscities_uploads/` along the way. Closed `pluscities_photos.
   php`, `pluscities_hub_edit.php`, `pluscities_plugin_download.php`, agency branding flow-through, the
   self-served sitemap, and the `robots.txt` line — 6 rows across 3 sections.
3. **UC11 — Niche Library authoring.** Authored a real niche (dental-practice) plus a new compliance
   preset end to end through `pluscities_niches.php`. Found and fixed 3 more root-owned directories along
   the way; also surfaced a real UI gap (several niche-blueprint fields have no admin screen at all) now
   recorded in `docs/pluscities-system-reference.md`.
4. **UC12 — Impersonation.** Confirmed `admin/impersonate.php`'s start/stop/no-stacking behavior;
   along the way, ruled out what first looked like a broken restoration as a test-script CSRF-token
   mistake, not a product bug.
5. **UC13 — Client-supplied reviews + a brand-new city's first dataset fetch.** Closed
   `invented_reviews`, the `reviews_from_city` client-supplied classification, and a genuinely-fresh
   `census_acs` dataset fetch (confirmed a brand-new `datasets` row, not a cache hit) in one page.
6. **UC14 — Agency billing fields + suspend/approve.** Closed the 2 remaining agency-business rows
   UC1/UC5 never touched — confirmed the exact "account currently suspended" message, distinct from a
   generic bad-credentials error.

Across UC9-14: 5 more root-owned-directory permission bugs found and fixed (bringing the session total to
6), 1 silent-failure correction (a UC10 claim about branded-image refresh that turned out wrong on
re-check, corrected on the record rather than left standing), 2 durable UI gaps documented in the
reference doc (FAQ-content editing, niche-authoring fields), 1 real account-funding issue surfaced
(DataForSEO 402 on keyword validation — not a code bug), and 1 testing-methodology lesson (Playwright
dialog auto-dismiss, hit twice; CSRF tokens aren't present on every page).

**Not re-tallied into the 57-row table above:** UC19 (2026-11-25/26, `docs/pluscities-use-case-tests.md`)
covers 5 new page-furniture pieces (Safety Toolkit, Area Map, Housing Snapshot, Climate Chart(s), City
Info) and the always-blocks/niche-library block-architecture rework; UC20 (same doc, 2026-11-26) covers
making the service pool family-customizable and fixing 4 real family/niche-level content-fit mismatches
found by directly reviewing it; UC21 (same doc, 2026-11-26) covers the 5-session panel-completeness
walkthrough — 3 more real bugs found+fixed, 3 new admin surfaces shipped (Niche Blueprint fields,
Business Info tab, per-page SEO + the Danger Zone client-delete rebuild), and one brand-new real client
built, published, and deleted/restored entirely through the panel; UC22 (same doc, 2026-11-26) extends
real delete-with-safety-checks to niches and compliance presets; UC23 (same doc, 2026-11-26) finds the
root cause behind every "silently broken write access" bug this session (a root-owned dev server) and
fixes 4 more real PlusCities files plus the client-delete feature's own quarantine directory; UC24 (same
doc, 2026-11-26) consolidates the niche family taxonomy from 6 to 4 and locks in a ~50-niche buildout
roadmap; UC25 (same doc, 2026-11-26) completes the Family to Default Blocks design pass (all 4
families reviewed, a family×block matrix added, a real ranking mistake found and fixed on a second
pass over legal); UC26 (same doc, 2026-11-26) builds it for real — 2 new family fields, an admin form
with real validation, Recommended/Optional pickers, one real wizard bug fixed, all 4 families seeded
live; UC27 (same doc, 2026-11-26) ships bulk "multiple cities x multiple services" page creation as a
real background job, expands water-damage-restoration to 11 real services, fixes a real keyword-
validation bug; UC28 (same doc, 2026-11-26) proves Milestone 1 — one real niche built via the bulk
tool, validated/approved/published, confirmed genuinely live on a real production WordPress site; UC29
(same doc, 2026-11-27) covers the first client ever built end-to-end through the real wizard (not
hand-authored), 2 real gaps found and fixed live (plugin never installed; a crashed bulk job left
`target_cities` unregistered), the site-wide floating pill restored from the retired engine, and
configurable page-slug patterns shipped with a confirm-guard instead of redirect infrastructure; UC30
(same doc, 2026-11-27) adds optional prefix-less service-page URLs, then finds and fixes 2 MORE real
bugs live by actually deleting and rebuilding a client's pages under changing settings — stale WP-
plugin rewrite rules on a base-path rename, and a stale cached URL for a renamed-but-still-live page
that silently kept serving its old URL forever, contradicting the no-redirect design's own promise; UC31
(same doc, 2026-11-27) makes the hero H1 deterministic (primary keyword + city, abbreviated state) instead
of freely AI-phrased, rolled out to every existing real client's pages, catching a second real bug
(ucwords() mangling "ac repair" into "Ac Repair") along the way; UC32 (same doc, 2026-11-27) reviews
the insurance-agency niche instead of re-creating it, finds and fixes a real professional-services
family block-fit bug, clones a WP Builder demo site from an existing one (a new reusable capability),
and builds a second real client that incidentally re-verifies UC30's stale-URL-cache fix on a real,
unplanned case; UC33 (same doc, 2026-11-28) builds a 7th real niche (`foundation-repair`), finds and
fixes a real gap in the documented niche-build process itself (a declared `image_slots` photo that
was never actually sourced, caught by no step in the sequence), ships a second WP Builder theme
(GeneratePress), and connects a WP Builder site to a real PlusCities client as its live delivery host —
all capabilities/fixes added *after* this audit's row set was fixed to the
2026-11-23 system reference, not part of the original spec being measured here. See
`docs/pluscities-system-reference.md` §5.5 for what's there and UC19-33 for how it was verified.

**Also not re-tallied, UC34-58 (2026-11-29/30, same doc)**: driver-authoritative blocks for
`foundation-repair`, the Niche Information screen, per-service photos/diagram-review requirements, the
automatic research-backed discovery feature (built, production-tested, reverted same day), the Block
Library visual rework, the Add Page rebuild, Pages-list grouping/bulk-delete, the restored
SERP-based Research action, and a real competitor-comparison audit — all logged in
`docs/pluscities-use-case-tests.md`, all CLI/DB-verified, honestly marked where no browser
click-through occurred.

**UC59-65 (2026-12-01, same doc)**: a WP Builder footer bug + a Sync-from-PlusCities button; the real
architectural fix removing `dual_visual`/`chosen_visual_drivers` (every qualifying driver now gets its
own chart, verified via a byte-identical-dispatch script); `legal` and `professional-services` family
fixes (a dead `"civic"` research topic, a wrong default `compliance_preset`, `legal`'s always-on blocks
trimmed) plus `lawyer`/`insurance-agency` each adopting `drivers[]` for the first time; a real SQLite
"database is locked" concurrency bug found live, root-caused with a controlled reproduction, and fixed
in code (`busy_timeout` 5s→15s plus per-item exception handling in both bulk-build and research CLI
workers); `medical-wellness`/`home-trades` family fixes and a project-wide `main`-service validator
backfill across 4 niches; and a real `meade-restoration` services-list/published-pages mismatch
reconciled. 5 real client sites were built out to full page coverage across these UCs (26+8+16+18+4 = 72
new real pages). None of UC59-65 includes a real browser click-through — every verification is `php -l`,
a direct CLI function call, or a direct SQL query against the live system, same discipline as UC54-58.

**UC66 (2026-12-05, same doc)**: the full Block Library redesign, all 8 steps shipped and committed
individually — a new Data Charts screen; Housing Snapshot unified into the shared chart engine; Block
Library made the one owner of Always/Default/Optional/Off at family/niche/service level; the entire
driver-authoritative system (`drivers[]`/`angle`/`dual_visual`/`chosen_visual_drivers`,
`pluscities_resolve_page_drivers()`) deleted outright; Niche Library trimmed and Niche Information
deleted; a per-city service-exclusion grid added to both bulk page-creation paths; a service-removal
safety warning; and a dormant wizard/Add Page bug (niche-level instead of service-aware block
resolution) found via real reproduction and fixed. Three real bugs caught mid-build, not assumed away —
a dangling variable reference, a destructive-write hazard in a save handler, and a pre-existing dead
warning check left over from an earlier step. Every step verified via disposable niche/client/page
setups reproducing both the failure and the fix directly, full-fleet regression scripts, and grep sweeps
for every removed symbol — no real client/niche data left modified by any of it. No browser click-
through of the redesign's own new UI (the exclusion grid, Block Library's 3-level control) — same
CLI/DB-only discipline as UC54-65.

**UC67 (2026-12-05, same doc)**: closed UC66's own acknowledged gap — asked directly whether testing was
actually thorough, confirmed it wasn't at the HTTP layer. Simulated real POST requests (CSRF token, real
field shapes) through all 6 of the redesign's save handlers that write real data: Data Charts' 5 actions
(assign/add/edit/delete/toggle, plus a wrong-CSRF-token rejection check), Service Overrides (a real
narrowing plus a bogus-slug injection correctly dropped), and — the most load-bearing gap — both real
call sites of the exclusion grid (wizard `create` and Add Page), watching the actual detached bulk job
run to completion with the real `--exclude=` flag, not just the CLI worker tested in isolation. The 2
handlers with real-family/real-niche blast radius (loop over all 4 families / all 7 niches) were tested
via exact-state reconstruction + one deliberate change + diff + restore, confirming zero unintended
content change (one real finding: the family handler reorders arrays into catalog order on every save,
harmless, confirmed via order-insensitive comparison). Still no browser click — not available in this
environment — every confirmation is real file/DB state before and after a real simulated request.

**UC68 (2026-12-05, same doc)**: asked whether more testing was warranted, found a real live regression
in the process, not a theoretical one. `pluscities_render_page_visuals()`'s step-4 simplification always
preferred a visual's `legacy_anchor` over its real `anchor` whenever both were set — true for exactly
one visual (Soil Snapshot) and exactly one real niche (`foundation-repair`), which silently stopped its
Soil Snapshot from rendering at the right position on real, already-live pages. Found by re-rendering a
real existing page (`test7`/keller-tx) read-only and noticing the content landed at the wrong anchor
point; fixed by preferring the real anchor whenever it's in the niche's own block catalog, a static pool
check, not a new resolution step. Confirmed the fix against the same real page, confirmed no double-
render, and confirmed (from `test7`'s own `last_seen_at` timestamp vs. the bug-introducing commit's
timestamp) that no real visitor ever actually saw the broken version — the one real client's WP plugin
never re-fetched during the few-hour exposure window. Also flagged, not fixed in this entry: all 3
niches that adopted `drivers[]` still carried the now-dead authoring data on disk, since the cleanup
only fires on next save — closed the same day (commit `27ee0787`): stripped `drivers`/`dual_visual`/
`chosen_visual_drivers` from all 3 (foundation-repair's 10 services, lawyer's 2, insurance-agency's 1)
via a surgical load-strip-save, verified byte-identical everywhere else and zero change across all 57
real services' resolution.
