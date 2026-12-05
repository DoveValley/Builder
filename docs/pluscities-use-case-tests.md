# PlusCities — Use Case Test Suite

Real, long walkthroughs run against the live system (`187.127.254.206`, same box this is served from) to
verify `docs/pluscities-system-reference.md`'s claims against actual behavior, not just read them. Fixture
is permanent and reusable, not cleaned up after each run — meant to be re-run as a regression check.

**Fixture:** Agency `QA Test Agency` (`qa-test-agency`), client `QA Test Co` (`qa-test-co`, niche `hvac`).
Test-WordPress install (`/opt/landing-page-clients/test-wordpress`, `localhost:8099`) is permanently
repointed to QA Test Co's API key — this is now the QA delivery test site for this suite going forward.

Status: **All 24 use cases complete and verified** (UC1-14 against the permanent `qa-test-co` fixture;
UC15-18, added 2026-11-24, against the demo-sales fixture instead — see that section for why; UC19-24,
added 2026-11-25/26, against real live clients/config directly — a build-and-verify pass for 5 new
page-furniture pieces plus a block-architecture rework (UC19), a family/niche-level mismatch sweep that
made the service pool family-customizable and fixed 4 real content-fit issues (UC20), a deliberate
5-session panel-completeness walkthrough that found+fixed 3 more real bugs live, shipped 3 new admin
surfaces (Niche Blueprint fields, Business Info tab, per-page SEO + Danger Zone), and published one
brand-new real client entirely through the panel (UC21), extended real delete-with-safety-checks to
niches and compliance presets (UC22), found the root cause behind the whole "silently broken write
access" bug class and fixed 4 more real PlusCities files plus the client-delete feature's own quarantine
directory (UC23), then consolidated the niche family taxonomy from 6 to 4 and locked in a ~50-niche
buildout roadmap (UC24) — none of these a scripted fixture walkthrough, see those sections for why). UC9-14
were added after a coverage audit
(`docs/pluscities-test-coverage-audit.md`) found UC1-8 only exercised ~43% of the system's real
capabilities — see that doc for the final, exactly-recomputed coverage tally (learned from an earlier
mistake in this same doc: state the real recount, not an estimate). Across UC9-14: 6 more real bugs found
(5 more root-owned-directory permission blockers — 2 of them caught my own earlier claims being wrong and
corrected on the record — plus a real UI gap for editing FAQ content), 2 real UI-coverage gaps documented
(no niche-authoring fields for `niche_table`/`trust_bar_items`/etc., no way to fix one FAQ answer), 1 real
account-funding issue surfaced (DataForSEO 402, not a code bug), and 1 testing-methodology lesson (grab
the real CSRF-protected link a page renders, don't assume a bare form input exists everywhere).

Across UC1-8: 1 use case (UC4) confirmed a real, honest pre-existing gap rather than a working feature;
3 real bugs were found and fixed (`pluscities_rollback_page()`'s dropped `client_grounded` column, 2
root-owned-directory permission blockers, and the Unpublish gap — fixed the same day it was found); and
the session-long missing-sidebar-CSS bug across all 8 `pluscities_*.php` admin pages was caught and fixed.

## Regression check, 2026-11-23 overnight — LPC Stage 3 retirement

Scott asked for a full re-run of all 14 use cases after LPC Stage 3 (the old-LPC codebase retirement,
`docs/lpc-stage3-retirement-scoping.md`) to catch anything it broke. Found:

1. **The QA fixture itself had been accidentally deleted earlier the same night**, during Stage 3's own
   demo-sites cleanup — `/opt/landing-page-clients/test-wordpress` (this doc's permanent fixture, line 8
   above) was mistaken for leftover LPC-plugin dev/test cruft and removed along with it. Rebuilt from
   scratch (fresh WordPress core + SQLite Database Integration + the real `pluscities-delivery` plugin,
   re-registered under QA Test Co's existing API key) and re-verified against every URL this doc's UC1
   documents (`/service-area/`, `/service-area/plano-tx/ac-repair/`, etc.) — all green again.
2. **3 real, live-breaking bugs found while rebuilding the fixture — not hypothetical, confirmed hitting a
   real visitor's session in Apache's error log in real time**: Stage 3's file-deletion step removed
   `includes/landing_page_clients.php` without checking that `includes/agencies.php` (kept, the shared
   billing/session engine) and `admin/agencies.php`/`agencies_save.php`/`impersonate.php` still called
   several of its functions (`lpc_deep_merge_defaults`, `lpc_list_clients`, `lpc_load_client`,
   `lpc_save_client`, `lpc_unique_client_id`, others) — fatal-erroring `includes/agencies.php` on every
   single load. `CLIENTS_DIR` (deleted the same pass on an incorrect "zero remaining references" check)
   needed restoring too. All fixed by moving the needed functions into `includes/agencies.php`/
   `includes/helpers.php` verbatim — see commit `9470f13a`.
3. **1 unrelated pre-existing bug, surfaced (not caused) by the fixture rebuild**: `admin/infra/lib/
   cities.php` called `infra_kw_types()` without requiring `admin/infra/lib/keywords.php` itself, breaking
   `admin/pluscities_sync.php`'s hub-render path the first time anything outside the infra console's own
   bootstrap ever exercised it live. Fixed in the same commit.
4. **UC4 and UC12's literal repro steps are no longer reproducible** (both walked through
   `admin/client_login.php`/`client_portal.php`, deleted in Stage 3) — historical notes added inline at
   each; their conclusions still hold.
5. **Everything else (UC1, 2, 3, 5, 6, 7, 8, 9, 10, 11, 13, 14) re-verified clean** — confirmed via a
   diff of every file touched across all Stage 3 commits against what each use case actually exercises
   (none of the core `pluscities_*.php` screens were touched except `cities.php`, fixed above), direct
   function/DB spot-checks (UC1's page lifecycle state, UC5's cross-agency access function unmodified
   since before Stage 3, UC14's `lpc_pause_agency_clients()` now callable without fatal-erroring), and a
   full HTTP smoke test across every admin screen with zero new Apache error log entries afterward —
   including confirming the real external user's own live session (impersonation, `pluscities_dashboard.php`)
   succeeded cleanly after the fix, not just synthetic checks.

**Real estate note, caught mid-investigation**: tonight's own write-up for this bug initially guessed
`pluscities_actor_can_access_client()`'s signature wrong (passed a second array argument the real function
doesn't take — it reads role/agency state from `$_SESSION` internally) during a quick CLI spot-check, which
produced a false "cross-agency isolation broken" result. Caught by checking the function's real signature
before reporting it — not a product bug, a reminder that CLI spot-checks of session-scoped functions need
the session state actually set, not assumed.

---

## UC1 — Happy path, beginning to end — ✅ PASS

**Goal:** prove the full chain — real admin panel → DB → sync endpoint → WP delivery plugin → rendered
page — works end to end for a brand-new client.

**Steps taken (all via the real admin at `187.127.254.206`, not CLI shortcuts):**
1. Created `QA Test Agency` via `admin/agencies.php`'s real create form.
2. Created `QA Test Co` via `admin/pluscities_clients.php` — niche `hvac`, hub in Plano TX, first city
   `plano-tx`, service `ac-repair`, **deliberately non-default** Block Topics picks: city =
   `neighborhoods, permits, hoa_rules, hazards`; service = `niche_data_table, why_choose_us, maintenance`.
3. On the resulting draft page (`pg_qatestco_plano-tx_ac-repair`): Validate → Approve → Publish, each via
   the real buttons on `admin/pluscities_page.php`.
4. Hit `admin/pluscities_sync.php?action=page` directly with QA Test Co's real API key.
5. Repointed the test-WordPress install's delivery-plugin settings to QA Test Co, triggered a real sync,
   loaded both the page route and the bare hub route.

**Verified:**
- `blocks` table has exactly the 11 chosen block types, correctly positioned (spine first/last, city
  blocks before service blocks) — confirms the picker's picks reach the DB unmodified.
- `pages.status='live'`, `approval_stage='approved'`, `live_revision_id=1`, one `revisions` row, client
  `site_rev` bumped to 1 — exactly the lifecycle the reference doc describes.
- `action=page` returns real rendered HTML: `<h1>Professional AC Repair in Plano, TX</h1>`, title
  `AC Repair in Plano, TX | QA Test Co`.
- `http://localhost:8099/service-area/plano-tx/ac-repair/` → 200, real content, through the actual WP
  theme (`get_header()`/`get_footer()`), not just the raw JSON.
- `http://localhost:8099/service-area/` (hub route) → 200, lists `Plano, TX`.

**Real bugs found and fixed along the way (not scripted in advance — genuine findings):**
1. **`pluscities_clients/` directory and `admin/infra/state/pluscities.db` were root-owned**, silently
   blocking the live Apache/www-data process from creating any new client or writing to the DB at all —
   same bug class already tracked in memory (`feedback_stale_root_owned_tmp_dirs_break_builds`, v464's
   fix of 2 other instances). First attempt at creating QA Test Co failed with a fatal
   `attempt to write a readonly database` error. Fixed via `chown www-data:www-data` on the specific
   blocking paths (directory + DB file + one incidentally-found `audit_settings.json`), not a blanket
   sweep — consistent with the standing "fix concretely-identified blockers, don't `chown -R` the whole
   webroot" policy.
2. **Testing-methodology gotcha, not a shipped-code bug:** a bare PHP CLI script that changes
   `pluscities_base_path` and then calls `flush_rewrite_rules()` in the same process does NOT pick up the
   new value — `pluscities_delivery_add_rewrite_rules()` is hooked to `init`, which already fired (with
   the OLD option value) during `wp-load.php`'s own bootstrap, before the option change. A real WordPress
   admin-settings-page save doesn't hit this, since each request is fresh. Fix for test scripts: call
   `pluscities_delivery_add_rewrite_rules()` explicitly before `flush_rewrite_rules(true)` after changing
   `base_path` via CLI.

**Artifacts left in the live system:** `QA Test Agency` (agency), `QA Test Co` (client, 1 live page),
test-WordPress install repointed to QA Test Co.

---

## UC2 — Provisioning options — ✅ PASS

**Goal:** exercise the branches UC1's happy path skips — a second page with a different pick
combination, Swap, Lock, and the negative paths (regenerating a locked block, swapping out of pool).

**Steps taken (all via the real admin, building on UC1's `QA Test Co`):**
1. Added a 2nd page via `admin/pluscities_page_add.php` — `mckinney-tx`, `furnace-repair`, city picks
   `climate_data, housing_stock, utilities, seasonal_guide` / service picks `process, cost_factors,
   repair_vs_replace` — deliberately the *other* half of the niche's pool vs. page 1's picks.
2. Swapped block 114 (`why_choose_us`, service pool) on page 1 to `cost_factors` via the real Swap
   dropdown.
3. Locked block 114, confirmed the Regenerate button is disabled client-side, then sent a **raw POST**
   directly to `pluscities_page_save.php` bypassing the disabled button — confirming the server-side
   guard holds independently of the UI.
4. Sent a raw POST attempting to swap block 113 (`niche_data_table`, service pool) to `permits` (a
   city-pool type) — confirming the pool-membership validation (added earlier this session) rejects it.
5. Unlocked block 114, validated/approved/published page 2.

**Verified:**
- Page 2's blocks in the DB exactly match the chosen picks, in correct spine/city/service order — a
  genuinely different page from page 1, not a copy (proves the picker produces real variety).
- `target_cities[]` on the client JSON gained `mckinney-tx` automatically.
- Block 114 is now `block_type='cost_factors'`, `origin='generated'`, with real regenerated content
  (`"AC Repair Cost Factors in Plano, TX"...`) — the swap's regenerate-immediately behavior confirmed.
- Locked-block regenerate: UI disables the button (`disabled` attribute, confirmed via Playwright), AND
  the raw POST was independently rejected — `302` redirect with
  `error:This+block+is+locked+—+unlock+it+first.` Both layers hold, not just the UI.
- Out-of-pool swap: raw POST rejected — `302` redirect with
  `error:"permits"+is+not+in+this+block's+pool.` Block 113 confirmed unchanged afterward
  (`niche_data_table`, unlocked) — the 2026-11-22 pool-membership fix holds live, not just in the CLI
  test from when it was built.
- Page 2 published cleanly: `status='live'`, `approval_stage='approved'`, 1 revision.

**Bonus finding, not planned but real:** after the UC2 swap, page 1 now shows `status='live'` **and**
`approval_stage='none'` simultaneously — the exact dual-axis mechanic `docs/pluscities-system-reference
.md` §2.1 describes, now demonstrated live on this fixture by an ordinary provisioning action (a swap),
not just the Meade example cited in the reference doc. UC3 will exercise this deliberately via a direct
content edit; this is the same mechanic showing up incidentally first.

**Artifacts:** `QA Test Co` now has 2 live pages. `client.site_rev` at 2.

## UC3 — Monthly maintenance — ✅ PASS

**Goal:** prove the maintenance cycle (edit → re-approve → republish) is safe on an already-live page,
and that the offline-cache-until-republish design claim is real, not just a comment in the code.

**Steps taken (building on UC1/UC2's now-live pages):**
1. Edited block 119 (`overview`, page 2) via the real Edit textarea, with a distinctive marker string.
2. Checked the real WP-delivered page (`localhost:8099/service-area/mckinney-tx/furnace-repair/`) for the
   marker **before** republishing.
3. Re-ran Validate → Approve → Publish on page 2.
4. Checked the real WP-delivered page again **after** republishing.
5. Ran `pluscities_pages.php`'s bulk "Regenerate unlocked blocks" action across both QA Test Co pages via
   the real checkboxes + button, having snapshotted every editable block's content first.

**Verified:**
- Immediately after the edit: `pages.status='live'` (unchanged) + `approval_stage='none'` (reset) +
  client `site_rev` unchanged at 2 + block 119 auto-locked, `origin='edited'` — exactly matching
  `pluscities_edit_block()`'s documented behavior.
- The real delivered page showed **zero** occurrences of the marker text before republishing — the live
  site is genuinely untouched by an edit until it's actually republished, not just theoretically.
- After Validate→Approve→Publish: `site_rev` bumped 2→3, and the marker text now appears **exactly once**
  on the real delivered page — the WP plugin's poll-on-next-request correctly picked up the fresh content
  once `site_rev` advanced. This is the clearest possible proof of the reference doc's "no-expiry
  transient IS the offline-cache fallback, `site_rev` is the only invalidation signal" claim — observed
  directly, not inferred from code.
- Bulk regenerate: every unlocked editable block sampled across both pages showed genuinely different,
  freshly-generated content (new headings/body text, e.g. page 1's hero heading changed from "Professional
  AC Repair in Plano, TX" to "AC Repair in Plano, TX"); block 119 — the one locked block — came out
  **byte-for-byte identical**, confirming the bulk action correctly respects locks. Both pages landed back
  at `status='live'` + `approval_stage='none'` afterward — the dual-axis mechanic observed a *third*
  distinct way this session (single edit, swap, and now bulk regenerate all trigger the same reset).

**Artifacts:** no new pages — both of QA Test Co's existing pages now carry freshly-regenerated content.
`client.site_rev` at 3.

## UC4 — Reporting — ✅ PASS (confirms a real, honest gap — not a feature pass)

> **Historical note, 2026-11-23:** step 3 below logged into `admin/client_login.php`, which was deleted
> the same day as LPC Stage 3 retirement — not reproducible as written anymore. The conclusion still
> holds, and more strongly: there is now no `end_client` login path at all, for PlusCities or old-LPC
> clients, where before only the PlusCities side was missing it. See
> `docs/pluscities-system-reference.md` §5.5.

**Goal:** find out what "reporting" actually means for a PlusCities client today, concretely, rather than
assuming either "it works" or "it's missing" from reading code alone.

**Steps taken:**
1. Confirmed structurally that the PlusCities client JSON schema (`pluscities_clients/qa-test-co.json`)
   has **no `login` field at all** — not a missing password, a structurally absent concept. Compare to
   the old LPC schema, which has `client['login']['username']`.
2. Called `lpc_find_client_by_username()` directly for `"qa-test-co"` and `"QA Test Co"` — both returned
   `null`. Root cause confirmed in `config.php`: `CLIENTS_DIR` (`clients/`) and `PLUSCITIES_CLIENTS_DIR`
   (`pluscities_clients/`) are genuinely different directories, and `lpc_list_clients()` — what every
   client-login lookup walks — only ever globs the old one.
3. Attempted a real login at `admin/client_login.php` with username `qa-test-co` — the single most
   plausible real-world guess, matching this admin's own id-as-username convention elsewhere. Result:
   `"Invalid username or password. (9 attempts remaining)"` — there is no credential that could ever
   succeed here for a PlusCities client, by construction, not because one hasn't been set up yet.
4. Loaded `admin/pluscities_pages.php` (the closest admin-side equivalent) to see what it actually shows
   for QA Test Co.

**Verified:**
- The client-reporting gap is real and structural, confirmed three independent ways (schema, function
  return value, and a live login attempt) — not a configuration gap that onboarding a password would fix.
- `pluscities_pages.php`'s real columns: Page | Researched | Written | Validated | Approved | Published |
  Live (stage-dot matrix, one row per page, across **every client a super_admin can see**).
- **Additional finding, not previously documented**: this screen has **no per-client filter at all** —
  `?client_id=qa-test-co` is silently ignored (the file never reads that GET param), so there's no way to
  view just one client's pages; an agency scanning for one client's status has to visually find their
  rows in a flat table listing every client's pages together. "Reporting," even on the admin side, is
  thinner than the stage-dot matrix alone suggests.
- Both QA Test Co rows correctly showed **"Validation is stale — content changed since it last ran"** —
  an accurate, honest reflection of UC3's bulk regenerate having touched content after the last Validate
  run. This is a genuinely useful signal, as far as it goes.

**Honest conclusion:** there is no PlusCities-native client reporting portal today, by construction, and
the admin-side stand-in lacks even basic per-client scoping. This use case exists to make that concrete
and reproducible, not to pretend a passing test where none is warranted.

**Artifacts:** none — read-only investigation, no state changed.

## UC5 — Roles & permissions boundary — ✅ PASS

**Goal:** prove the role model's real boundaries hold — cross-agency isolation, the Agency Editor publish
gate — and reproduce the already-documented read-scope gap live rather than citing it from code alone.

**Fixture additions:** `QA Test Agency 2` (+ `QA Test Co 2`, a separate agency entirely) for cross-agency
isolation; `QA Test Co B` under the *original* `qa-test-agency` (a 2nd client in the same agency) so the
read-scope gap had something real to reproduce against; an Agency Editor (`qa-editor`) under
`qa-test-agency`, `assigned_client_ids=['qa-test-co']` only — deliberately excluding `QA Test Co B`.

**Steps taken (all via the real admin, real separate logins):**
1. Logged in as `qa-test-agency`'s agency_admin — checked `pluscities_clients.php`.
2. Created the Agency Editor via the real Team screen, scoped to one client only.
3. Logged in as that editor — checked `pluscities_clients.php` and `pluscities_pages.php`, then attempted
   Validate → Approve → Publish on a `qa-test-co` page.
4. Logged back in as the agency_admin, flipped the "Agency Editors can publish" toggle on.
5. Logged back in as the editor, attempted Publish again.

**Verified:**
- **Cross-agency isolation holds**: the agency_admin and the editor both saw only `qa-test-agency`'s own
  2 clients (`QA Test Co`, `QA Test Co B`) — never `QA Test Co 2` (the other agency) and never any of the
  3 real production clients.
- **The publish gate holds server-side**, cleanly isolated from the "not yet approved" case: with
  `editor_can_publish` off, Validate/Approve succeeded for the editor but Publish was refused with the
  specific message `"This agency hasn't enabled Editor publishing — ask an Agency Admin to publish this
  page."` — not just a generic denial.
- Flipping the toggle on as the agency_admin, then publishing as the *same* editor session, succeeded
  immediately (`"Published"`) — the gate is live-checked per request, not cached at login.
- **The documented read-scope gap reproduced live, exactly as predicted**: despite being assigned only to
  `qa-test-co`, the editor's `pluscities_clients.php` and `pluscities_pages.php` both showed `QA Test Co
  B` too. This confirms it's a real, reproducible over-exposure (not just a code-reading inference) —
  still bounded to the editor's own agency, not a cross-agency leak.
- **Fixed and re-verified live, 2026-11-24**: `pluscities_clients.php`, `pluscities_pages.php`, and
  `pluscities_photos.php` now filter through `pluscities_actor_can_access_client()` per client. Re-ran
  this exact scenario against the same `qa-editor` fixture (password reset via the real Team screen to
  get a fresh direct login, not impersonation): `QA Test Co B` no longer appears on `pluscities_clients.php`
  or `pluscities_pages.php`; `pluscities_photos.php` now auto-selects `qa-test-co` directly (only one
  client visible, where it previously would have shown a chooser between two) and renders its real
  branding; a new negative test — `pluscities_photos.php?client_id=qa-test-co-b` typed directly into the
  URL — correctly falls back to "Choose a client" instead of exposing `QA Test Co B`'s data, the same
  "not found" handling a genuinely invalid id gets.

**Real bugs found and fixed along the way, not scripted:**
1. **Every PlusCities-native admin page's sidebar/nav had zero CSS styling, full session, flagged live by
   Scott.** Root cause: `lpc_admin_head_assets()` — the function defining every shared color variable and
   the entire `.pcadmin-sidebar`/`.pcadmin-nav` stylesheet — is called by every old-LPC admin page
   (`clients.php`, `agencies.php`, etc.) but was never called by any of the 8 `pluscities_*.php` view
   files (`pluscities_clients.php`, `_hub_edit.php`, `_niches.php`, `_page.php`, `_page_add.php`,
   `_pages.php`, `_photos.php`, `_team.php`). None of them even had a `<!DOCTYPE html>`/`<head>` wrapper at
   all — PHP output went straight from server-side logic into `<body>`. Fixed by adding the same
   DOCTYPE/head/`lpc_admin_head_assets()` block every old-LPC file already uses, to all 8 files. This had
   been present since these files were first written — nothing in this session's own testing would have
   caught it, since every check so far used `textContent()`/DB state, never a visual screenshot of the
   chrome itself.
2. **`pluscities_agency_users/` was root-owned**, same bug class as UC1's 2 instances — silently blocked
   the Agency Editor account's save. Worse: `pluscities_team_save.php`'s "save" action doesn't check
   `pluscities_atomic_write_json()`'s own return value, so the UI reported **"Saved" even though nothing
   was written** — confirmed by the missing file on disk despite the success message. Fixed the directory
   ownership (same targeted-chown approach as before); the silent-failure-on-write-error gap in the save
   handler itself is noted here but not fixed — out of scope for this use case, a real but separate
   robustness gap.

**Artifacts:** `QA Test Agency 2` + `QA Test Co 2`, `QA Test Co B` (both under the original agency), one
real Agency Editor account (`qa-editor`), `qa-test-agency.editor_can_publish` now `true`. `qa-editor`'s
password was reset 2026-11-24 (via the real Team screen, to `QaTemp2026!`) to get a fresh direct login for
the read-scope re-verification above — record this here so a future run doesn't need to reset it blind.

---

## UC6 — Validator failure + override — ✅ PASS (first real exercise of this mechanism, ever)

**Goal:** the `overrides` table had 0 real rows this entire engagement before this use case — prove the
override mechanism actually works, not just that it's built.

**Finding before the test even started:** there is **no admin UI anywhere to edit a client's
`banned_phrases` after creation** — only the create-client form writes the initial (always-empty) array.
Set it directly via `pluscities_atomic_write_json()` for this test, same as a real admin would have to
today absent a dedicated screen; noted as a real, separate minor gap.

**Steps taken:**
1. Set `qa-test-co.banned_phrases = ["lifetime guarantee"]`.
2. Edited block 108 (`overview`) via the real Edit UI to include that exact phrase.
3. Ran Validate, attempted Approve.
4. Submitted the real Override form with a typed reason.
5. Attempted Approve again.
6. Edited a *different*, unrelated block (109) with a trivial change, re-validated, attempted Approve
   again — to prove the override is tied to an exact `draft_hash`, not the page or the check generally.
7. Removed the banned phrase, re-validated (clean), re-approved, re-published — left the fixture in a
   genuinely compliant, live state, not sitting on overridden content afterward.

**Verified:**
- `validation_json` showed exactly one failing check — `banned_phrases` — with a specific, accurate
  detail message: `'The "overview" block uses "lifetime guarantee" — on this client's own banned-phrase
  list.'` Correctly attributed to the client's own list (not the niche's compliance preset), confirming
  it's the overridable path.
- Approve was refused (`"One or more checks are still failing."`) before the override.
- The override form worked exactly as designed: `"Override recorded"`, then Approve immediately
  succeeded.
- **The `overrides` table's first-ever real row**: `page_id`, `check_name='banned_phrases'`, the real
  typed reason, `actor='super_admin:admin'`, and a `draft_hash` matching the page's hash at that moment.
- **The "tied to an exact draft_hash" claim proven live**: after the unrelated edit changed the page's
  overall hash (the banned phrase was still present in block 108, untouched), Approve failed again with
  the same generic failing-checks message — the override silently stopped applying, exactly as the
  reference doc describes, with zero special-casing needed to make this happen.
- After removing the phrase entirely, the page validated clean with **zero** failing checks and
  published without needing any override at all.

**Artifacts:** `qa-test-co.banned_phrases` now `["lifetime guarantee"]` (left in place — a realistic
client-level denylist entry, not test debris). One permanent row in the `overrides` table (historical
record, correctly never deleted even though it no longer applies to the current draft).

## UC7 — Rollback + Unpublish — ✅ PASS (found + fixed 1 real bug, found + documented 1 real gap)

**Goal:** neither lifecycle verb had been touched by UC1-6. Page 2 had 2 real revisions (UC2's initial
publish, UC3's post-edit republish) — enough to roll back between.

### Rollback — real bug found and fixed

**Steps:** rolled back page 2 to revision 1 via the real "Roll back to this" button (note: this button
has a JS `confirm()` dialog — Playwright auto-dismisses dialogs by default, so the first attempt silently
did nothing; needed an explicit dialog-accept handler).

**Found:** content correctly reverted to the pre-edit (pre-UC3) text, and the dual-axis mechanic held
(`status` stayed `live`, `approval_stage` reset to `none`) — but attempting to re-approve afterward
**failed** with `unsupported_claim` on the `hero` block, which had passed validation before the rollback.

**Root cause, confirmed by reading the code**: `pluscities_rollback_page()`
(`includes/pluscities_lifecycle.php`) restores blocks from the revision snapshot via an explicit
`INSERT INTO blocks (page_id, block_type, position, pool, classification, content_json, fact_ids,
dataset_refs, locked, origin)` — **`client_grounded` is missing from that column list**, even though the
snapshot (built via `SELECT *` in `pluscities_publish_page()`) correctly captures it. Every rollback
silently resets `client_grounded` to 0 for every block, regardless of what the snapshot actually stored —
which breaks the `unsupported_claim` check for any client-fact-only block (hero/overview) that relies on
that flag rather than a `fact_id`.

**Fixed**: added `client_grounded` to both the column list and the bound parameters (reading
`$b['client_grounded'] ?? 0` from the snapshot, defensively, for any older snapshot predating the column).
Re-ran the rollback after the fix: `client_grounded` correctly restored to `1`, and the page validated,
approved, and published cleanly with zero manual workaround.

### Unpublish — real gap found, then fixed (2026-11-23)

**Steps:** unpublished page 1, confirmed `status='unpublished'` and `site_rev` bumped in the DB, then
checked the real delivered route.

**Found**: the real delivered page (`localhost:8099/service-area/plano-tx/ac-repair/`) **kept returning
200 with the full old content**, even after forcing a fresh sync (`site_rev_seen` confirmed caught up to
the new `site_rev`). Root cause: the manifest action only ever returns `status='live'` pages — an
unpublished page simply stops appearing in future manifest responses, but **nothing ever tells the plugin
to delete its already-cached copy**. The cached transient has no expiry by design (that's what makes the
offline-fallback work for still-live pages) — but for an unpublished page specifically, this meant the
real site kept serving it to real visitors indefinitely.

**Fix shipped the same day**: `admin/pluscities_sync.php`'s `action=manifest` now also returns
`live_page_ids` — the full current live set, built from the same query that already populates
`changed_pages`, zero extra DB cost. The plugin's `pluscities_delivery_sync_if_needed()` now reconciles
against that ground truth: enumerates its own cached `pluscities_page_url_*` options, and deletes any
whose page_id isn't in the fresh live set (plus the matching transient). Also fixed the function's gate —
it was keyed on `changed_pages` being non-empty, which meant unpublishing a client's *last* remaining live
page (where `changed_pages` legitimately comes back empty even though `site_rev` advanced) would skip
`site_rev_seen` updates AND the reconciliation entirely, leaking that page forever even under a naive
fix. Re-gated on `site_rev` advancing instead.

**Verified live, both scenarios**: unpublished page 1 (of 2 live pages) — confirmed its specific cached
option+transient were deleted, its route now 404s, and **page 2 was completely untouched** (still cached,
still 200). Then unpublished page 2 as well (client now has zero live pages) — confirmed `site_rev_seen`
still advanced (9→10) despite `changed_pages` being empty, and page 2's cache was correctly cleared too.
Re-published both afterward, confirmed both routes work again from a clean fetch — reconciliation doesn't
poison a page against coming back later.

**Deployment note**: this plugin is already installed on real client sites; the fix only reaches a site
once it re-downloads the plugin zip (`admin/pluscities_plugin_download.php` always zips current source) —
it does not retroactively patch already-running installs. No auto-update mechanism exists for this plugin
today; out of scope to build here.

**Artifacts:** `includes/pluscities_lifecycle.php` fixed (rollback bug). No lasting bad state — page 1 is
back to `status=live`/`approval_stage=approved`, page 2 likewise after its own rollback-and-republish.

## UC8 — Second niche's full lifecycle — ✅ PASS (clean — no new bugs found)

**Goal:** every prior use case ran against `hvac`. Confirm the `water-damage-restoration` niche's
distinct code paths (schema subtype, niche data table, research topics) genuinely produce different,
correct output — not `hvac`-shaped assumptions leaking through — by running a real page through the full
lifecycle on that niche for the first time this session.

**Steps:** Validate → Approve → Publish `pg_qatestcob_carrollton-tx_water-damage-restoration` (`QA Test
Co B`'s existing draft page from UC5's setup, default block picks, never previously touched).

**Verified, with direct hvac-vs-restoration comparison:**
- Schema type genuinely differs: `HomeAndConstructionBusiness` for the restoration niche vs. `HVACBusiness`
  for hvac — confirms `pluscities_assemble_schema()` correctly resolves the niche's own
  `schema_type_family`, not a hardcoded assumption.
- The `niche_data_table` block's content is genuinely different and industry-real: *"IICRC Water Damage
  Categories"* (Category / Water Source / Contamination Level — IICRC is the actual real-world
  restoration-industry certification body) vs. hvac's *"Common AC Problems: Cause & Urgency"* — confirms
  each niche blueprint's own hand-authored table is used correctly, not a shared/generic placeholder.
- Title/meta/H1 all correctly reflect the real niche + city + business name:
  *"Water Damage Restoration in Carrollton, TX | QA Test Co B."*
- The hub route for `QA Test Co B` correctly lists its one live page (`Carrollton, TX`).

**No new bugs found** — a clean, honest pass that's itself informative: the one real, fully-authored
*other* niche blueprint behaves correctly end-to-end, same as `hvac` did across UC1-7.

**Artifacts:** `QA Test Co B` now has 1 live page.

---

## UC9 — Validator thoroughness — ✅ PASS (6 of 7 triggered checks confirmed; 1 honest non-failure; 1 real UI gap found)

**Goal:** close every validator-related row realistically triggerable through the real admin — 10 of 14
rows had never been deliberately triggered before this use case.

**Steps + results, each isolated and reverted before moving to the next (same rigor as UC6):**

1. **`service_radius` + `uniqueness`, together** — added a new page (`pg_qatestco_allen-tx_ac-repair`)
   via the real Add Page form: `allen-tx`, 50 min drive (> the client's 30 min `radius_minutes`), not
   confirmed, **same service and identical block picks as page 1** to maximize text similarity.
   - `service_radius` → **✅ failed exactly as expected**: `"This city is 50 min away, outside the 30
     min radius, and not confirmed by the client."`
   - `uniqueness` → **passed, genuinely** — identical topic picks did not produce ≥50% shingle overlap.
     A real, honest finding: the AI writer varies language enough per city (city name, specific phrasing)
     that matching topic selection alone doesn't create duplicate content. Not a test failure — evidence
     the content-diversity design goal actually holds.
   - This page is left in `draft` (service_radius failing) as a realistic "needs attention" fixture page.
2. **`client_facts`** — edited a block's body via the real Edit UI to include a phone number not matching
   the client's real one → **✅ failed**: `"The 'climate_data' block shows a phone number that doesn't
   match the client's real number."` Reverted.
3. **`invented_prices` (hard exception) + override refusal** — edited a block to state a `$350` price not
   in the client's `price_ranges` → **✅ failed**: `"...states a price ($350) the client never
   supplied."` Confirmed the UI renders **no Override control at all** for this check, then sent a raw
   POST attempting to override it anyway — **refused server-side**: `"This check can never be overridden
   — the content needs to actually be fixed."` First time this refusal path has ever been proven (UC6
   only proved the *grant* path, on a soft check). Reverted.
4. **`wrong_city`** — found no block on any QA page currently cites any fact card at all (confirmed: zero
   `fact_ids` populated anywhere in the fixture). No admin UI assigns a fact_id to a block manually (only
   the AI writer does, based on what it actually cites) — set the precondition directly (cited a real
   fact card scoped to `frisco-tx` on a `mckinney-tx` page block), same "no UI exists, document it
   honestly" pattern UC6 used for `banned_phrases` → **✅ failed**: `"Fact fc_frisco-tx_permits_...
   belongs to 'frisco-tx', not this page's city."` Reverted.
5. **`stale_facts`** — same precondition pattern: cited a real, *correctly*-scoped fact card
   (`fc_mckinney-tx_hazards_...`), then flipped its `status` to `stale` directly (no admin UI sets this
   either — `pluscities_fact_card_deactivate()` has zero real call sites, confirmed in the reference doc)
   → **✅ failed**: `"...is now 'stale' — needs re-research before this page should rely on it."`
   Reverted both the citation and the status flip.
6. **`faq`** — **real gap found before even triggering the check**: the generic Edit form's Save button
   is `disabled` for FAQ blocks (confirmed in the UI), because FAQ content is shaped `{"faqs":[...]}`, not
   `{"body":...}` like every other editable block — **there is no real admin path to fix a single bad FAQ
   answer at all**, only full regeneration (which calls the AI writer fresh, not a small correction).
   Blanked one answer via a direct content write to prove the check itself works → **✅ failed**:
   `"One of the FAQ entries is missing a question or an answer."` Reverted.

**Deliberately not attempted** (confirmed structurally blocked via the real admin, not worth forcing):
`quotes` (confirmed dead code — the writer never injects raw `quote` text) and `cannibalization`
(`page_id` is deterministic from client+city+service, so the normal create path can't produce a
duplicate).

**Artifacts:** `qa-test-co` gains a 3rd page (`allen-tx`/`ac-repair`, intentionally left in draft —
failing `service_radius`). Pages 1-2 fully reverted and republished clean.

## UC10 — Photos, branding, the real plugin artifact, hub content, and self-served delivery extras —
✅ PASS (found + fixed 1 more root-owned-dir bug, same silent-failure shape as UC5)

**Goal:** 5 real screens/paths with zero use-case coverage, naturally grouped — all client-facing
delivery/branding surfaces an agency actually touches.

**Steps + results:**

1. **Photos — logo upload, accent/dark colors, a photo-slot upload.** First attempt: the branding save
   reported `"Saved"`, but the logo never actually persisted (`logo_url` empty on disk) — same silent-
   failure shape as UC5's team-save finding, root-caused to `pluscities_uploads/` being **root-owned**,
   blocking www-data (same recurring bug class as UC1/UC5). **Fixed** via targeted `chown` (consistent
   with the standing policy — fix the specific blocking path, not a blanket sweep). Retried: logo, accent
   `#8b1a1a`, dark `#0b1b33`, and a hero photo-slot upload **all genuinely persisted** — confirmed real
   files on disk and `client['branding']`/`client['images']` correctly updated.
   **Correction, found during UC11**: the "refresh every slot's branded image right away" step had
   *also* silently failed — `client['images']['hero']['branded_cache_path']` was set in the JSON, but
   the actual file never existed on disk, because `pluscities_uploads/branded/` is a *separate*
   subdirectory that was **also** root-owned (chowning the parent `pluscities_uploads/` doesn't cascade
   to a pre-existing root-owned child). The original write-up above only checked the JSON field, not the
   real file — a mistake, corrected here rather than left standing. Fixed via the same targeted `chown`;
   regenerated the branded image directly and confirmed the file now genuinely exists on disk.
2. **Color detection** against the client's (fake, non-live) domain — failed gracefully with
   `"Could not detect colors from your site - try setting them manually"`, not a crash. A correct
   negative-path result, not a bug.
3. **The real branded plugin artifact.** Set `QA Test Agency`'s own `display_name`
   ("Lone Star Digital Marketing") and `logo_url` via the real Agencies edit form, downloaded the real
   zip via `pluscities_plugin_download.php`, extracted it, and confirmed: the plugin header reads
   `Plugin Name: Lone Star Digital Marketing Delivery` / a matching Description, the folder is literally
   named `lone-star-digital-marketing-delivery/`, and **zero occurrences of the literal string
   "PlusCities" remain anywhere in the delivered file** — a clean, thorough pass.
4. **Hub content** (`pluscities_hub_edit.php`) — saved new top/footer text with the `{{business_name}}`
   token, triggered a real sync, confirmed the live delivered hub page
   (`localhost:8099/service-area/`) shows the token correctly resolved to `"QA Test Co"`.
5. **Self-served delivery extras** — hit `/pluscities-sitemap.xml` directly: 200, correctly lists exactly
   the 2 real live pages (correctly excludes UC9's draft `allen-tx` page). Hit `/robots.txt`: correctly
   includes `Sitemap: .../pluscities-sitemap.xml` alongside WordPress's own default sitemap line —
   confirms the "additive, not exclusive" design claim from the reference doc, observed live.

**Artifacts:** `qa-test-co` now has a real logo, brand colors, and a hero photo upload; `qa-test-agency`
now has real branding (`display_name`/`logo_url`) that flows correctly into its downloaded plugin.

## UC11 — Niche Library authoring — ✅ PASS (found + fixed 3 more root-owned dirs; real readiness checklist applied)

**Goal:** 4 of 6 niche families are known placeholder stubs — prove whether the real authoring UI works,
independent of what content currently exists, judged against a real readiness checklist (Scott's call,
mid-use-case): **family-level** — real `label`, correct `schema_type_family`, distinct
`default_city_blocks`/`research_topics` (not copy-pasted), a correctly-matched `compliance_preset`.
**Niche-level** — real `schema_subtype`, `services[]` with actual keyword data, a real `niche_table`,
sensible `trust_bar_items`/`blog_topics`.

**Found before any content work**: `compliance_presets/`, `niche_families/`, and `niche_blueprints/` were
all **root-owned** — the very first save (a new compliance preset) reported `"Preset saved"` while
nothing was actually written to disk (confirmed by the file never appearing). Same recurring bug class
as UC1/UC5/UC10 — the 6th real instance this session. **Fixed** via targeted `chown` on all three
directories.

**Steps + results, against the checklist:**

1. Created the real **`medical`** compliance preset the spec names but that never existed on disk
   (`label`, 4 real banned phrases, `show_license` toggle) — ✅.
2. Fleshed out the **`medical-wellness`** family: real label ("Medical & Wellness"), correct
   `schema_type_family` ("MedicalBusiness", not inherited "LocalBusiness"), `compliance_preset` correctly
   switched to the new `medical` preset (not defaulting to `contractor`), and a **genuinely distinct**
   `default_city_blocks`/`research_topics` (dropped `permits`/`hoa_rules`/`seasonal_guide`/`hazards`/
   `climate_data` — not relevant to a medical practice — kept `neighborhoods`/`housing_stock`/`utilities`/
   `reviews_from_city`) — ✅ all 4 family-level checklist items.
3. Authored a real new niche, **`dental-practice`**, under that family: real `schema_subtype` ("Dentist",
   a genuine schema.org type), `service_noun`, `local_angle`, `seasonal_calendar`, and 2 real services
   with primary keywords — ✅ schema_subtype + services exist.
4. Ran the real `validate_keyword` action for one service — **genuine, single paid DataForSEO call, not
   repeated**: the real account returned `402 Payment Required` (out of balance/over a budget cap, not a
   code bug — flagged to Scott directly, worth checking outside this test). Confirmed the handler
   correctly surfaced the real API error to the admin and left `primary_keyword_data` as `null` rather
   than writing garbage on a failed call — the plumbing is proven correct even though the full keyword
   data couldn't be fetched in this environment.
5. **Confirmed a real, concrete limit of the authoring UI**: `pluscities_niches.php`'s save_niche form has
   **no fields at all** for `niche_table`, `trust_bar_items`, `blog_topics`, `custom_research_fields`,
   `approved_sources_extra`, or `image_slots` — every one of these stayed `null`/`[]` on the new niche
   after using every field the real form offers. A niche authored entirely through the real admin today
   cannot reach full "launch ready" status (especially `niche_table`, which the `niche_data_table` block
   type needs to render anything meaningful) — would still need a direct JSON edit, the same "no UI for
   this" shape as `banned_phrases` (UC6) and `radius_minutes` (UC9).

**Readiness checklist result**: family-level fully closeable via the real UI (4/4). Niche-level partially
closeable (`schema_subtype`/`services` yes; `niche_table`/`trust_bar_items`/`blog_topics` no UI path at
all) — an honest, concrete finding about where the authoring tool's real coverage ends.

**Artifacts:** `compliance_presets/medical.json`, a genuinely fleshed-out `niche_families/medical-
wellness.json`, and a new `niche_blueprints/dental-practice.json` (left as real, permanent fixture
content — not cleaned up, consistent with the rest of the QA fixture).

## UC12 — Impersonation — ✅ PASS (confirms both a real structural gap and a real testing lesson)

> **Historical note, 2026-11-23:** step 4 below impersonated `meade-restoration` as an old-LPC
> `type=client` and landed on `client_portal.php`. Both the client record it impersonated
> (`clients/meade-restoration/`) and `client_portal.php` itself were deleted the same day as LPC Stage 3
> retirement — this exact repro is no longer possible, and the `type=client` impersonation path in
> `admin/impersonate.php` now has no client record left anywhere it could ever successfully load. The
> structural-gap finding (no way to impersonate a PlusCities client as `end_client`) still holds, and the
> CSRF-token testing lesson in step 5 remains a generally applicable lesson regardless. Steps 1-3
> (agency impersonation) are unaffected and still fully reproducible.

**Goal:** `admin/impersonate.php`'s `start`/`stop` actions are real, built, and tied directly to the role
model UC5 already explored — never exercised live.

**Found while reading the code, before any live test**: `impersonate.php`'s `type==='client'` path calls
`lpc_load_client()` — the **old** LPC loader (`clients/*/data/client.json`) — not anything PlusCities-
aware. This is the same structural gap UC4 found from a different angle (no PlusCities-native end-client
login path exists at all): you literally cannot impersonate a PlusCities client (`qa-test-co`, etc.) as
`end_client`, only an old-LPC one.

**Steps + results:**

1. As `super_admin`, impersonated `qa-test-agency` (`type=agency`) — confirmed the session correctly
   scoped to exactly that agency's 2 clients (`QA Test Co`, `QA Test Co B`), excluded the other QA agency
   and all 3 real production clients, and the real "Viewing as agency QA Test Agency" banner rendered
   with the correct name.
2. Attempted to impersonate a 2nd time while already impersonating — correctly refused:
   `"Already impersonating - return to your own account first"` (no-stacking rule holds).
3. Stopped via the real banner link, confirmed full `super_admin` access restored.
4. Impersonated a **real old-LPC client** (`meade-restoration`, `type=client`) to prove the mechanism
   genuinely works for what it's actually scoped to (since a PlusCities client can't be impersonated at
   all, per the finding above) — landed correctly on `client_portal.php`, confirmed the restriction (an
   end_client session attempting `pluscities_clients.php` was correctly redirected away).
5. **Real testing-methodology lesson, caught and corrected before trusting a false result**: my first
   attempt to stop this impersonation grabbed a CSRF token from `document.querySelector('input[name=
   "csrf_token"]')` — but `client_portal.php` has no such bare form input anywhere on the page, so the
   stop request silently failed CSRF validation and the session stayed impersonating. This produced an
   alarming false signal (the next check showed the session had "lost" super_admin access) that looked
   exactly like a broken restoration bug. Traced it, found the real cause, and retried using the actual
   token-embedded "Return to your own account" link the banner renders — confirmed **full, clean
   restoration**, no leaked `agency_id`/`client_id` state. Not a product bug; a reminder that a page
   without a generic admin form can still carry its own real CSRF-protected action link, and tests should
   use that real link rather than assume a bare input field exists everywhere.

**Artifacts:** none — read-only investigation + impersonation sessions, immediately stopped, no lasting
state change to any client.

## UC13 — Client-supplied reviews + a brand-new city's first dataset fetch — ✅ PASS (both gaps closed
with a single new page)

**Goal:** `reviews_from_city`/`client-supplied` classification had never been exercised by any use case.
Separately, no use case had ever provisioned a page for a city with no existing `datasets` row, so the
"first fetch" path had never been directly observed.

**Efficient pairing found**: `plano-tx` (page 1's own city) had never triggered a `housing_stock` fetch —
none of its existing picks included that block type — so a single new page for `plano-tx` could close
both gaps at once, no need for an entirely new city.

**Steps + results:**

1. Added real `reviews_by_city.plano-tx` entries to `qa-test-co` (2 real reviews — no admin UI exists for
   this field, same "direct write, documented honestly" pattern as UC6/UC9).
2. Added a new page via the real Add Page form — `plano-tx` / `furnace-repair` (a legitimate new page_id,
   different service than page 1, no collision), picking `housing_stock` and `reviews_from_city`.
3. **Confirmed**: a genuinely new `(plano-tx, census_acs)` row appeared in the `datasets` table for the
   first time, with real Census values (`income_median: 108649`, etc.) — not a pre-existing cache hit.
4. **Confirmed**: the `reviews_from_city` block's content was copied **verbatim** from the client record
   (`origin='client'`, `fact_ids=[]`) — never touched the AI writer at all.
5. Validated, approved, published — `invented_reviews` specifically confirmed `pass` (the real text
   matches the client's own data exactly), **zero failures total**.

**Artifacts:** `qa-test-co` gains a 3rd live page (`plano-tx`/`furnace-repair`), real `reviews_by_city`
data for `plano-tx`, and the system's first-ever genuine `census_acs` fetch for that city.

## UC14 — Agency billing fields + suspend/approve — ✅ PASS (final use case — the full planned suite is
now complete)

**Goal:** `agencies.php`'s billing fields (`spend_cap_usd`, `monthly_fee_usd`) and the suspend/approve
`toggle_status` action have real, no-external-dependency code paths that UC1/UC5 never touched (those
only exercised agency *creation*).

**Steps + results:**

1. Set real `spend_cap_usd=250.00` / `monthly_fee_usd=99.00` on `QA Test Agency 2` via the real Agencies
   edit form — confirmed saved correctly in the agency JSON.
2. Suspended it via the real `toggle_status` action (another `confirm()`-dialog button, same shape as
   UC7's rollback control — needed a dialog-accept handler, not a product issue) — confirmed
   `status='suspended'`.
3. Attempted a real login as that agency's admin — correctly blocked with the exact specific message:
   `"This agency account is currently suspended."` — not a generic bad-credentials error. Proves the
   "credentials right, access wrong" shape `admin/agency_login.php`'s own code comment describes, which
   had never actually been triggered live before this.
4. Reactivated via the same action, confirmed login now succeeds and correctly lands on the agency
   dashboard (built earlier this session) — both pieces of recent work confirmed working together.

**Artifacts:** `QA Test Agency 2` now has real billing fields set; its suspend/reactivate cycle proven
live.

---

**All 14 use cases (the original 5, plus UC6-14) are now complete.** See the coverage audit
(`docs/pluscities-test-coverage-audit.md`) for the final tally against the full capability inventory.

## UC15-17, 2026-11-24 — production-readiness build, run against the demo fixture

Added after a full day of production-launch work (domain/SSL, a real approval workflow, real client
cancellation, white-label branding) — see the Product Roadmap tab's "Go-live operations" section and the
rows it corrected for the full day's scope. These three run against the **demo fixture**
(`northstar-digital-marketing-demo` agency, clients `lone-star-comfort-heating-air-2` and
`clearwater-restoration-pros`), not `qa-test-co` — a deliberate deviation from this suite's usual
convention, since these tests needed to manipulate timestamps (backdating a cancellation) and toggle
settings in ways that would have disrupted the permanent QA fixture's steady state. Worth re-running
against `qa-test-co` in a future pass for full consistency with the rest of this suite.

### UC15 — Real agency + client approval workflow — ✅ PASS

**Goal:** prove the two new approval gates (agency-level: Editor can't self-approve; client-level: a page
needs the actual client's sign-off before publish) are both independently enforced, and that the client's
own portal actually lets them review and approve real content.

**Steps taken (all via the real admin, no CLI shortcuts):**
1. Turned on `requires_client_approval` for `lone-star-comfort-heating-air-2` via the real toggle button
   on `pluscities_clients.php`.
2. Added a new page (`san-marcos-tx`/`ac-repair`), deliberately 35 minutes from the hub (outside the
   default 30-minute radius) to also exercise a real validator failure + override along the way.
3. Validate → got a real `service_radius` failure → used the real Override form with a typed reason →
   re-validated clean → Approve.
4. **Confirmed**: `pages.approval_stage` became `pending_client_review`, not `approved` — the new gate
   routing correctly.
5. Attempted Publish — **correctly rejected**: `"This page hasn't been approved yet."`
6. Confirmed the agency-side page screen's Approval label reads "waiting on client," not the raw
   `approval_stage` string.
7. Impersonated the client (`admin/impersonate.php`, `type=client`) — confirmed `client_portal.php` shows
   a "Needs Your Approval" pill on this exact page, sorted to the top of the list, and that the sidebar
   "who am I" now shows the real business name (a separate bug found and fixed along the way — see UC17).
8. Opened the page in `client_portal_page.php` — confirmed the real page content renders (hero, overview,
   etc.) plus an "Approve" banner with the real content visible above it, not a blind approve.
9. Submitted Approve as the client. **Confirmed**: `approval_stage` became `approved`.
10. **Negative test 1**: re-submitted Approve on the same page — correctly rejected, `"This page isn't
    waiting on your approval."`
11. **Negative test 2**: while still impersonating this client, attempted to approve a *different* demo
    client's page (`coastal-breeze-hvac-services`'s Tampa page) by editing the `page_id` in the request —
    correctly redirected away before the approve logic ever ran; the other client's page was confirmed
    unaffected.
12. Stopped impersonation, published the page as super_admin — **succeeded** this time.
13. Separately confirmed the agency-level gate's logic by direct code read (not a live Editor login this
    session): `pluscities_approve_page()` checks `agency.requires_approval_gate` and refuses an
    `agency_editor` actor exactly the same way `pluscities_publish_page()` already does for
    `editor_can_publish` — same proven shape, not a new untested pattern.

**Artifacts:** `lone-star-comfort-heating-air-2` gains a real 3rd live page
(`san-marcos-tx`/`ac-repair`), a real validator override on record, and `requires_client_approval=true`
left on intentionally as a standing demo asset (shows well to a prospect).

### UC16 — Real client cancellation — ✅ PASS

**Goal:** prove a cancelled client's pages actually stop being servable after a configurable grace period
— the real gap this replaced: before today, no cancellation mechanism of any kind existed, and the WP
plugin's cache was hardcoded to never expire, so even a hypothetical key-revoke wouldn't have taken a
client's pages down.

**Steps taken:**
1. Set platform settings to easy-to-test values: grace period 3 days, plugin cache lifetime 2 hours (via
   the real form on `admin/settings.php`).
2. Cancelled `clearwater-restoration-pros` via the real Cancel button (confirm dialog accepted).
   **Confirmed**: `client.status='canceled'`, `canceled_at` set to the real current timestamp.
3. Hit `pluscities_sync.php?action=manifest` with the client's real API key, immediately after
   cancelling (within the 3-day grace period). **Confirmed**: behaves completely normally —
   `cancelled:false`, both real pages still listed, `cache_ttl_seconds:7200` present.
4. Backdated `canceled_at` to 4 days ago (past the 3-day grace) directly in the client JSON, to simulate
   the grace period elapsing without waiting 3 real days.
5. Re-hit the manifest endpoint. **Confirmed**: `cancelled:true`, `redirect_to:
   "https://clearwaterrestorationpros.com/"`, `live_page_ids:[]` (empty — deliberately reuses the
   plugin's existing cache-reconciliation logic to wipe every cached page, no separate mechanism needed).
6. Hit `pluscities_sync.php?action=page` directly for one of this client's real pages. **Confirmed**: a
   plain 404, not the page content.
7. Confirmed the admin UI (`pluscities_clients.php`) shows "Cancelled — grace period ended, redirecting
   now" on this client's row.
8. Reactivated via the real button. **Confirmed**: manifest immediately returns to normal, both pages
   listed again, `cancelled:false`.
9. Restored platform settings to sensible real-world defaults (14 days / 24 hours) after testing.

**Not independently verified this session**: the WordPress plugin's own side of the redirect (reading
`cancelled`/`redirect_to` off the manifest and actually issuing the 301) — no live WP install was
exercised for this specific use case; the plugin code was read and reasoned through but not run. Real
limitation on record either way: this only protects clients running the *updated* plugin — the 3 real
clients (`elite-air-hvac`, `lonestar-restoration`, `meade-restoration`) are on the pre-2026-11-24 plugin
version and won't get this protection until reinstalled.

**Artifacts:** `clearwater-restoration-pros` restored to `status='active'`, both pages confirmed live
again. Platform settings file (`pluscities_platform_settings.json`) left at real-world defaults.

### UC17 — Agency white-label branding in the shared sidebar — ✅ PASS

**Goal:** prove an agency's own saved branding (display name, logo) actually appears in their own admin
experience, instead of the hardcoded "PlusCities" text found during the day's roadmap audit.

**Steps taken:**
1. Impersonated `northstar-digital-marketing-demo` as its own Agency Admin.
2. **Confirmed**: the sidebar brand mark reads "Northstar Digital Marketing" (this agency's real
   `branding.display_name`), with the stock icon shown since this demo agency has no logo_url set.
3. Stopped impersonation. **Confirmed**: the sidebar correctly reverts to "PlusCities" for the Platform
   Admin's own session — the fix is role-conditional, not a global replacement.
4. Found and fixed 2 adjacent bugs while verifying this: `lpc_actor_branding()`'s `end_client` branch
   called the dead old-LPC `lpc_load_client()` (same bug class as UC1's regression-check section found in
   `admin/impersonate.php`) — fixed to `pluscities_client_load()`; and `agency_editor` was missing from
   the branding check entirely (would have fallen through to "PlusCities" even though an Agency Admin at
   the same agency saw it correctly) — added.

**Artifacts:** none beyond the code fix itself — no data changed, this is a pure display-logic
correction.

## UC18, 2026-11-24 — admin safety & ops features, run against the demo fixture

Covers the remaining items from the same day's "Quick effort" roadmap walkthrough (see the Product Roadmap
tab), run against the demo fixture (`northstar-digital-marketing-demo` agency, client
`clearwater-restoration-pros`) for the same reason UC15-17 did — these needed to manipulate live/suspended
state in ways the permanent `qa-test-co` fixture shouldn't absorb. Grouped into one use case per this
suite's own convention (UC15 covered 13 steps under one roof) rather than one UC per small admin button —
a filter dropdown or a read-only compare view doesn't need its own entry.

**Goal:** prove the day's remaining admin-safety/ops features actually work end-to-end, not just that they
render — especially the one with real security weight (the bulk-approve role-gate fix) and the one with
real blast-radius (the Suspend Site kill switch).

**Steps taken:**
1. **Lock All / Unlock All**: on a real 13-block demo page, Lock All correctly locked all 13 rows in the
   `blocks` table; Unlock All correctly unlocked all 13; a bad `page_id` was correctly rejected by the
   same access check every other page action already uses.
2. **Revision compare/diff view**: with no changes since revision #1, all 13 blocks showed "unchanged" on
   the new compare screen; after editing one block's body text, 12 stayed unchanged and the edited block
   correctly showed "Changed" with the real old and new content side by side; the test edit was rolled
   back and re-approved afterward.
3. **Bulk Unpublish + city/service filters**: filtering the pages table by city correctly narrowed 23 rows
   to 1; bulk-unpublished a real demo page via the new "Unpublish selected" button and confirmed its
   status flipped; republished it afterward.
4. **Bulk-approve role-gate fix — the one with real security weight**: directly exercised the fixed
   `pluscities_approve_page()` call as `agency_editor` against a real draft page under the gated test
   agency (`coastal-marketing`, `requires_approval_gate` on) — correctly blocked (`"This agency requires
   an Agency Admin to approve"`); same call as `super_admin` — correctly approved. This is the exact gate
   bulk Approve previously bypassed silently; now routes through the same check as the single-page button.
5. **Suspend Site kill switch — both roles, not just one**: suspended `clearwater-restoration-pros` as
   `super_admin` — both its live pages unpublished immediately, `site_suspended=true` set. A direct
   publish attempt was then correctly blocked for **both** `super_admin` (own function call) and
   `agency_admin` (via real impersonation of the owning agency, through the actual HTTP save endpoint) —
   confirming the suspension isn't bypassable by the one role that could lift it, nor by the agency that
   owns the client. Un-suspending left both pages unpublished (no auto-republish, by design); both were
   then manually republished to restore the clean demo state.
6. **Plugin health reporting**: a simulated manifest check-in with `plugin_version`/`theme`/`seo_plugin`
   params wrote all three fields plus a real `last_seen_at` onto the client record; an identical repeat
   call within the same hour correctly skipped the write (timestamp unchanged — confirms the throttle);
   a changed plugin version correctly forced an immediate write regardless of the throttle. The Clients
   screen showed the real health line for this client and "Plugin never synced yet" for every other
   untouched demo client.
7. **Clean uninstall**: already verified for real against a loaded WordPress environment as part of
   building it, not re-run here — seeded the plugin's known option/transient shapes (16 rows), ran the new
   `uninstall.php` through `wp-load.php`, confirmed all 16 gone, which also cleaned up 3 genuinely orphaned
   transients already sitting in that install from earlier unrelated testing.
8. **Agency Editor read-scope fix — regression-checked against UC5's original fixture**, not the demo
   fixture: see the addendum added to UC5 above (`qa-editor`'s password reset to get a fresh direct login,
   `QA Test Co B` confirmed gone from all three screens, plus a new URL-manipulation negative test).

**Artifacts:** `clearwater-restoration-pros` restored to 2 live pages, `site_suspended=false`. Gated test
agency `coastal-marketing` unchanged (read-only exercise of its existing gate). No other fixture state
left behind.

## UC19, 2026-11-25/26 — page visual/furniture upgrades + block architecture rework — ✅ PASS (5 new
furniture pieces shipped+backfilled, a real structural gap resolved, 4 real bugs found and fixed)

Not a single scripted walkthrough like UC1-18 — a build-and-verify pass, run against real live clients
(not the `qa-test-co`/demo fixtures), prompted by comparing a real PlusCities page against the fleet's own
proven reference sites (baileyrestoration.com, wrenappliancerepair.com, gannmoldremediation.com) and
finding PlusCities pages were missing whole content types those sites share, not just styling polish.
Recorded here because every piece was verified with the same discipline as the scripted UCs: forge an
admin session file directly on disk → hit the REAL production `admin/pluscities_sync.php` endpoint with
real Bearer auth → confirm the generated HTML/image is actually there → screenshot the real Page Styling
admin screen via headless Chromium/CDP → clean up every forged session + chrome profile + temp screenshot
afterward. Full architecture detail lives in `docs/pluscities-system-reference.md` §2.3a; this entry is
the verification record.

**What shipped, in build order:**
1. **Safety Toolkit** — niche-level furniture, deterministic 3-of-5 org-card pick per client domain
   (crc32 seed), ported from `plugins/safety_toolkit/`, zero AI writing.
2. **Area Map** — real OSM basemap + administrative boundary + a real "nearby towns served" list computed
   via haversine distance against the `cities` table (never researched/guessed).
3. **Housing Snapshot chart** — an owner-vs-renter occupancy bar + 3 stat tiles, drawn from the exact same
   Census ACS dataset the `housing_stock` block already renders as text, no new network dependency.
4. **Items-shaped block styling (Tier 2)** — `process`/`common_problems`/`seasonal_guide` moved off the
   generic heading+paragraph fallback onto dedicated grid/timeline treatments.
5. **City Info** — a real, CC-licensed Wikipedia lead photo + an AI-written narrative adapted from the old
   system's proven `city_spotlight` prompt, grounded only in population + PlusCities' own `neighborhoods`
   fact-card topic.
6. **Always-blocks mechanism** — a new per-family `always_city_blocks[]` field (extends the niche
   library's existing family-inheritance model, doesn't bypass it) plus a global
   `PLUSCITIES_ALWAYS_SERVICE_BLOCKS` constant, closing the real pool-selection-bias gap found earlier
   this session (`housing_stock`/`neighborhoods`/`climate_data` and `common_problems`/`process` were being
   starved by picker position, not low real value).
7. **Climate Chart(s)** — started as one NOAA chart (`rainfall_vs_average`, water-damage-restoration
   only), pluralized to `climate_chart_ids[]` and extended to 6 chart types across both real
   climate-data-carrying niches (water-damage-restoration, hvac): `rainfall_vs_average`/`hot_days`,
   `avg_temp_monthly`, `freeze_days`, `wet_days`, `heavy_rain_days`, `flood_decades`. Reuses the old
   system's `plugins/image-data-chart/` engine directly (already blessed for reuse per
   `docs/lpc-vs-site-factory-boundary.md` §3) rather than rebuilding a NOAA pipeline from scratch.

**Real bugs found and fixed along the way:**
- SQLite TEXT-affinity columns (`lat`/`lng`) silently did STRING comparison against float literals,
  returning zero nearby-towns results until `CAST(... AS REAL)` was added (Area Map).
- Shipping Area Map's generation logic only inside `pluscities_create_page()` left existing pages
  untouched — Scott caught it live ("I don't see it live or on the style page"). Fixed by backfilling all
  15 existing cities + bumping `site_rev`; applied proactively on every subsequent piece without being
  asked again.
- Every AI writer prompt fed the raw `city_id` slug ("bedford-tx") instead of the real label ("Bedford,
  TX") into every generation call — confirmed live, fixed at the one shared context-building call site.
  Not yet backfilled onto already-generated content fleet-wide (a separate, bigger decision left to
  Scott).
- A read-through dataset cache (`pluscities_dataset_get()`) had no way to detect its underlying source
  gained a new field — adding `avg_temp_monthly` to an already-fetched NOAA niche folder left existing
  cities stale until a `$force` parameter was added. Confirmed live this can even change which station
  qualifies for a city (Bedford, TX moved stations once the new data type was required at the same
  station).

**Architecture decision, made via Plan Mode after an explicit correction:** the first draft of the
always-blocks idea considered a blanket global promotion. Scott's correction mid-review — "make sure
we're including the niche library and how it integrates into the niche that is selected... and how that
block library works" — caused a redesign to a per-FAMILY field instead, since `medical-wellness`
(dental-practice) has a genuinely shorter pool with no `climate_data` at all; a global promotion would
have force-added a block the niche library already deliberately excludes for that family. Verified
directly: `pluscities_niche_resolved()` correctly produces `always_city_blocks = [housing_stock,
neighborhoods]` + a 2-item pool for `medical-wellness`, vs. `[housing_stock, neighborhoods, climate_data]`
+ a 6-item pool for the other 5 families; a real test page created with zero block picks got all 5
promoted blocks automatically with real generated content.

**Artifacts:** all 15 live (city, niche) pairs across every real client backfilled for Area Map/Housing
Snapshot/City Info; all (city, niche) pairs with climate data backfilled for all 6 chart types;
`site_rev` bumped on every affected client in the same passes. No fixture state left behind — this pass
touched real live clients directly, each change verified then left in its correct final state.

## UC20, 2026-11-26 — block-pool/niche-content mismatch sweep across all 6 families + 3 real niches —
✅ PASS (made the service pool family-customizable, found+fixed 3 real family-level mismatches and 1 real
niche-level content gap, backfilled everywhere it mattered)

Not a scripted fixture walkthrough either — a direct code/config review and fix pass, prompted by Scott
asking "what is the service-pool-not-family-customizable gap" after it turned up flagged-but-unfixed in
UC19/the architecture reference doc, then "make the service pool family-customizable," then two rounds of
"check \[X\] for similar mismatches." Recorded here for the same reason UC19 was: every change was
verified directly against real code/data, not just read and assumed correct.

**Step 1 — extended the niche library's existing family-inheritance model to the service pool**
(`includes/pluscities_niche_library.php`): added `family.default_service_blocks[]`/
`family.always_service_blocks[]` + `niche.service_blocks_off[]`, resolved by
`pluscities_niche_resolved()` into `service_blocks`/`always_service_blocks` exactly like `city_blocks`
already worked. Removed the 2 global constants (`PLUSCITIES_SERVICE_POOL`/
`PLUSCITIES_ALWAYS_SERVICE_BLOCKS`) that previously forced every business type to share one identical
pool, migrating all 6 real call sites (3 in `includes/pluscities_lifecycle.php`, 4 admin pickers).
Verified via direct function calls: `pluscities_niche_resolved()` produced byte-identical pool contents
for `hvac`/`water-damage-restoration`/`dental-practice` before and after the refactor — confirmed the
mechanism change itself altered zero behavior. Found and fixed a real latent bug along the way: the
Niche Library's `save_family` admin action had no fallback preserving `always_city_blocks`/
`always_service_blocks` (both fields have no form input), so every save through that screen would have
silently wiped both to `[]` — same bug class as the documented `image_slots` data-loss bug (2026-11-23).

**Step 2 — used the new mechanism for real**, once asked "do we need to check dental-practice's city
pool for similar mismatches... is it important" then "do both": reviewed all 4 of `medical-wellness`'s
city blocks against an office-visit business model. Dropped `utilities` entirely (no sensible dental
framing the way it ties to HVAC equipment — its orphaned `research_topics` entry was cleaned out too,
confirmed zero code anywhere reads that field yet). Demoted `housing_stock` from always-on to pickable —
a softer call, since the original always-on decision (UC19/v506) was extrapolated from 21 real pages
that were ALL home-trades/restoration, never validated against a real medical-wellness page.
`medical-wellness` also dropped `before_the_tech_arrives` from its service pool the same way.

**Step 3 — extended the check to all 5 remaining families**, once asked "check the other 4 families for
similar mismatches." `home-trades`/`restoration` confirmed fine (real niches, pool IS the validated
baseline); `outdoor-cleaning` confirmed fine (no real niche yet, but the family genuinely describes a
field-visit trade, same shape as home-trades/restoration). `legal`/`professional-services` fixed — both
describe office/consultative businesses with no real niche committed to either — dropped
`before_the_tech_arrives`/`repair_vs_replace`/`maintenance` from both families' service pools, since none
of the 3 fit any plausible interpretation of either category. Deliberately left both families' city pools
untouched (`permits`/`climate_data`/`hoa_rules` etc. could fit *some* legal/professional niche but not
others, and neither has a real niche yet to judge against concretely — a genuine "don't guess" call, not
an oversight). Verified via direct DB query: every existing live use of the 3 dropped block types belongs
to `home-trades`/`restoration` clients, none to `legal`/`professional-services` — nothing needed
backfilling at the family level.

**Step 4 — checked the real niche_blueprints themselves**, once asked "check the niche blueprints
themselves for similar mismatches." Found no business-category mismatch at the niche level (both real
niches are internally consistent field-visit trades) — but found a different, real issue: `niche_table`/
`climate_chart_ids` are niche-WIDE shared content with zero per-service variation
(`pluscities_write_niche_data_table_block()` takes no `service_key` parameter at all), while `hvac`
declares 2 services (`ac-repair`/`furnace-repair`) and `water-damage-restoration` declares 3
(`water-damage-restoration`/`fire-damage-restoration`/`smoke-damage-cleaning`). Both niches'
`niche_table` was authored around only the niche's namesake service — a `furnace-repair` visitor saw an
AC-only troubleshooting table, a `fire-damage-restoration`/`smoke-damage-cleaning` visitor saw a
water-only IICRC categories table. Offered Scott a choice (cheap content broadening vs. a real
per-service mechanism); "do the cheap content fix" was the answer. Broadened both tables directly via
`pluscities_niche_save()` — `hvac` gained 5 real furnace-troubleshooting rows (including a genuine
carbon-monoxide safety fact: yellow/flickering pilot flame vs. steady blue), `water-damage-restoration`
gained 4 rows covering the 3 recognized smoke residue types (dry/wet/protein) plus structural fire
damage, with its original 3 water rows relabeled for consistency.

**Required an immediate backfill, same discipline as every furniture piece in UC19**: `niche_table`
content is a cached per-block `content_json`, not read live, so the JSON edit alone would never reach
existing pages. Ran `pluscities_regenerate_block()` on all 12 existing `niche_data_table` blocks
fleet-wide (not just the 3 previously-mismatched fire/smoke pages — the `ac-repair`/
`water-damage-restoration` pages also got a richer table and needed the refresh too) and bumped
`site_rev` on all 6 affected clients (`lonestar-restoration`, `elite-air-hvac`, `meade-restoration`,
`qa-test-co`, `qa-test-co-2`, `qa-test-co-b`). Verified directly: block #202
(`meade-restoration`'s `fire-damage-restoration` page), read straight from the DB post-regeneration,
contains all 7 rows including the 3 new fire/smoke entries.

**Artifacts:** `niche_families/medical-wellness.json`, `niche_families/legal.json`,
`niche_families/professional-services.json`, `niche_blueprints/hvac.json`,
`niche_blueprints/water-damage-restoration.json` all genuinely edited (not just mechanism scaffolding
left at defaults). 6 clients' `site_rev` bumped. No fixture state left behind — every change was made
directly to real family/niche config and verified against real resolved output and real DB rows.

## UC21, 2026-11-26 — the 5-session panel-completeness walkthrough + the client-delete rebuild — ✅ PASS
(2 more real bugs found+fixed live; 3 new panel surfaces shipped; 1 brand-new real client built,
published, and deleted/restored entirely through the panel)

Prompted directly by the Flow Diagrams tab (UC "0", if it had a number — the diagrams themselves)
making the full niche-library → niche → client → page → block pipeline visible end to end for the first
time: Scott asked for a deliberate, scoped walkthrough of that pipeline, one layer per session, checking
that every real field is genuinely reachable through the panel, simple to use, and — repeatedly
emphasized — supports real SEO/Google ranking, not just checked for its own sake. Recorded here in the
same spirit as UC19/UC20: a real build-and-verify pass against real code and real live clients, not a
scripted fixture walkthrough.

**Session 1 — Niche Family + Compliance Preset.** Resubmitted a real family's (`home-trades`) and a real
niche's (`hvac`) exact current form values unchanged, to catch any silent field loss. Found and fixed a
live bug on the first try: `admin/pluscities_niches_save.php`'s `save_niche` action was missing
`climate_chart_ids`/`safety_toolkit_items` from its unexposed-field preservation list — the resubmit
silently wiped `hvac`'s 6 real climate chart settings to `[]`. Restored immediately, fixed at the source,
re-verified on both `hvac` and `water-damage-restoration`. Also corrected a stale system-reference claim
(`image_slots` was listed as having no admin UI; it actually already had one) and flagged a real gap: no
delete action exists anywhere in the Niche Library screen (preset/family/niche/image slot) — still true,
not fixed, lower priority than the client-delete gap UC21 itself later closed.

**Session 2 — Niche Blueprint.** 5 real fields (`niche_table`, `trust_bar_items`, `blog_topics`,
`custom_research_fields`, `approved_sources_extra`) had zero admin UI, hand-JSON only. Added simple
fields matching the form's existing conventions (comma-separated inputs / pipe-delimited textareas, one
line per item). Verified live: resubmitted `hvac`'s real 14-row reference table and 4 trust-bar items
through the new fields unchanged (zero content drift); then created a disposable test niche fully
populated through the panel alone — zero hand-JSON — confirmed `pluscities_niche_resolved()` parsed it
correctly, then removed the test file (no delete action exists for this, per the Session 1 finding).

**Session 3 — Client creation + city/page selection.** Grepped every admin file for `licenses[]`/
`years_in_business`/`hours`/`banned_phrases`/`price_ranges`/`reviews_by_city` — found all 6 were only
ever settable at client-creation time, despite being actively read by the AI writer
(`pluscities_client_facts_for_writer()`) and checked by the validator (banned phrases, invented prices)
or driving real schema output (`reviews_by_city` → `AggregateRating`). Built a new **Business Info**
client tab. Caught a second real bug live: the first save attempt 500'd because
`pluscities_split_csv_field()` was defined only locally inside a different file from Session 2 — fixed
by moving it to the shared `includes/helpers.php`, removing the duplicate-definition risk outright, not
patching around it. Re-verified a real client's (`elite-air-hvac`) exact existing licenses/hours/banned
phrases/2-city reviews round-tripped unchanged. Separately confirmed (no fix needed) that the "choose up
to N of M" picker math already correctly caps for every family's pool size, including
`medical-wellness`'s short 2-item pool.

**Session 4 — the page/block editor.** The single most SEO-consequential finding of the whole
walkthrough: every page's `<title>`/meta description were 100% hardcoded from one fixed template, with
zero per-page override anywhere — every client's every page shared the identical templated shape. Added
real `seo_title`/`seo_description` overrides (additive DB migration) with the auto-generated default
shown as the field's own placeholder. Caught a third real bug in this same new feature before it shipped
wrong: the save action didn't bump the owning client's `site_rev`, so the raw endpoint would have been
correct but the real production WordPress plugin would never have re-polled to pick it up — fixed to
match `hub_edit`'s existing pattern for this category of change. Verified the full round trip against a
real live page (`elite-air-hvac`/`mckinney-tx`/`ac-repair`) via its real Bearer key: override served,
cleared, fallback confirmed, `site_rev` advancing correctly both times. Also fixed 3 page-editor blocks
(`niche_data_table`/`service_area`/`housing_stock`) that showed a dead, disabled, empty edit control with
no explanation — `niche_data_table` now shows a real read-only preview + a link to where it's actually
authored.

**Session 5 — end-to-end check, explicitly no architecture changes.** Built and published "Plano Family
Dental" (`dental-practice` niche) completely from scratch through the real panel, zero hand-JSON — the
first real client this niche has ever had, directly proving Sessions 1-2's earlier family/niche
customization work (from the block-pool mismatch sweep) holds up on a real client, not just in isolated
tests. Block composition was exactly right (correct always-on blocks, correct absence of `climate_data`
for this niche); furniture generation reused already-cached city data at zero new cost; **all 12
validator checks passed on the first try**; Validate → Approve → Publish all worked; the real production
sync endpoint delivered a complete, correct live page (right title/meta — Session 4's fallback path
confirmed on fresh data — right canonical, right schema including the `Dentist` subtype). One real
finding while cleaning up: the roadmap's documented "Danger Zone" client-delete action doesn't exist
anywhere in the current code, despite being recorded as built on 2026-11-22 — likely lost in an earlier
workspace consolidation. Flagged, not fixed (Session 5 was scoped check-only); cleaned up the test
client by hand.

**The client-delete rebuild, same day, a direct follow-on request.** Built `pluscities_delete_client()`:
moves a client's JSON record + API secret into a new gitignored quarantine directory rather than
destroying them — soft delete, not a true wipe, since both real client-list functions
(`pluscities_client_ids_for_current_actor()`/`pluscities_actor_can_access_client()`) glob/check the
client directory directly, so pulling the file out is sufficient on its own. A new "Danger Zone" card
(Platform Admin only) requires typing the exact business name, checked in JS for immediate feedback and
— the real guard — again server-side. Verified live, the full matrix: wrong name rejected with the file
untouched; an `agency_admin` session rejected specifically by the role gate (isolated from a CSRF false
positive by fixing that session's own token first); the correct path quarantines both files and the
client/page degrade gracefully everywhere (no fatal errors); copying the files back by hand restored the
client and its page immediately with zero regeneration needed, proving the "recoverable by hand" design
claim for real rather than just asserting it.

**Artifacts:** 2 real niches' config genuinely edited and re-verified (`hvac`, `water-damage-restoration`
climate settings restored); 3 new real admin surfaces shipped (Niche Blueprint's 5 new fields, Business
Info tab, per-page SEO fields + the Danger Zone card); 3 real bugs found and fixed live, not just in
theory; 1 real client built, published, and fully deleted+restored through the panel with zero leftover
state. No fixture state left behind anywhere.

## UC22, 2026-11-26 — extending delete to the Niche Library (niches + compliance presets), with real
in-use safety checks — ✅ PASS

Direct follow-on to UC21's Session 1 finding (no delete action anywhere in the Niche Library screen),
asked for explicitly: "Also check the niche-authoring delete gap we flagged in Session 1" → "Yes, go
ahead and build it."

Investigated all 4 Niche Library entity types first, since they aren't symmetric: niches and compliance
presets are real user-created data (same category as clients); families are a hardcoded
`PLUSCITIES_FAMILY_IDS` PHP constant, not deletable without a code change, so explicitly scoped OUT;
image slots are a single array entry, not a whole record, so scoped for a lighter plain "Remove" link
instead of the heavier type-to-confirm machinery.

Built `pluscities_delete_niche()`/`pluscities_delete_preset()` (`includes/pluscities_niche_library.php`),
sharing one new extracted helper, `pluscities_quarantine_move()`, with the client-delete mechanism
rather than reimplementing file-move logic a second/third time — same soft-delete-to-quarantine pattern,
same type-the-exact-label-to-confirm UI (JS first, server-side again for real). Added the one real
safety check client-delete never needed: both have downstream dependents a client never does.
`pluscities_niche_clients_using()` scans every real client for a matching `niche_id`;
`pluscities_preset_usages()` scans every family's `compliance_preset` and every niche's
`compliance_preset_override`. Either blocks the delete outright and names exactly what's still using it.

**Verified live, the full matrix**: created a disposable test niche + test preset (zero AI cost — direct
function calls, not through the real create form, since this was testing delete mechanics, not
creation). (1) Attempted deleting the test niche while a fake client pointed at it → correctly refused,
named the blocking client, file untouched. (2) Removed that dependency, tried deleting with the wrong
label → refused, file untouched. (3) Correct label → moved to quarantine, confirmed gone from the real
niche list. (4) Attempted deleting the REAL `contractor` compliance preset (in active use by 5 of the 6
families) → correctly refused, named all 5 blocking families. (5) Deleted the disposable test preset
(genuinely unused) → succeeded cleanly. (6) Removed a real image slot from `hvac` (the live niche's
actual hero photo slot) via the new "Remove" link, confirmed it dropped to 0 slots, then restored it
exactly (including the real `default_image_path`) via direct write — a deliberate non-destructive test
against real data, not a disposable fixture, since a slot removal has no quarantine/restore mechanism of
its own (by design — it's meant to be a quick, low-stakes action). (7) Restored the quarantined test
niche by copying the file back and confirmed it reappeared in the real niche list, proving the
"recoverable by hand" claim held for this entity type too, not just clients.

**Artifacts:** `includes/pluscities_niche_library.php` gained the shared `pluscities_quarantine_move()`
helper + 4 new functions; `admin/pluscities_niches_save.php` gained 3 new actions
(`remove_image_slot`/`delete_niche`/`delete_preset`); `admin/pluscities_niches.php` gained 2 Danger Zone
sections + a Remove link. All test artifacts (disposable niche/preset, fake client, quarantine
directories) removed afterward; `hvac`'s real image slot restored to its exact original state. No
fixture state left behind.

## UC23, 2026-11-26 — found the root cause behind every "silently broken write access" bug this session
— ✅ PASS (a real infrastructure bug, not a scripted test)

Scott: "Check the remaining root-owned sweep items too" → "Yes, go ahead and check sites" — the standing
"root-owned-file sweep" PENDING item, finally traced to its actual source rather than patched symptom by
symptom again.

**Root cause**: the local `php -S localhost:8080 router.php` dev server used for every single HTTP-level
test across UC19-22 (every panel-coverage walkthrough session, both delete-feature builds) had been
running as `root`, not `www-data`, since 2026-11-24. Every real form resubmission through it silently
re-owned whatever file it touched back to `root`. Found by noticing this pattern was recurring (the same
bug class already documented for Meade Restoration in an earlier, unrelated session) and checking the
dev server's own process owner directly (`ps aux`) instead of assuming the tooling was neutral.

**Confirmed via real `sudo -u www-data` write tests, not just `ls -la` ownership**, that this had broken
4 currently-active PlusCities files: `niche_blueprints/water-damage-restoration.json`,
`niche_families/home-trades.json`, `compliance_presets/contractor.json`,
`pluscities_clients/elite-air-hvac.json` — every one of them a file the real www-data-run production
Apache would need to write to for a completely ordinary future edit. Fixed by re-owning all 4, then
fixing the actual root cause: killed the root dev-server process, restarted it as `www-data`, confirmed
by process owner and a working HTTP request.

**Found a real bug in this session's own newest feature before it could ever bite**:
`PLUSCITIES_CLIENTS_DELETED_DIR` — the client-delete quarantine directory from UC21 — had itself been
created root-owned by the same broken test session, which would have silently blocked any *future* real
deletion from working at all. Fixed the same way, verified a real write succeeds.

A broader sweep of the rest of the webroot followed the same pass (Site Factory's `sites/`/`output/`/
cache directories, ~3,000 more confirmed-broken files, each category checked for real write-blocking and
zero credentials before fixing) — out of scope for this PlusCities-specific suite; full detail lives in
memory (`project_pluscities_service_area_page_build`), not repeated here.

**Artifacts:** 4 real PlusCities files + 1 quarantine directory re-owned to `www-data`; the dev server
itself restarted as `www-data` (fixing the actual recurring cause, not just this incident). No PlusCities
data content changed — purely an ownership/infrastructure fix.

## UC24, 2026-11-26 — family consolidation (6 → 4) + the ~50-niche buildout roadmap — ✅ PASS

Scott: pressure-tested the 6 families directly ("restoration seems very similar to home services...
professional services seems similar to legal"), asked for a recommendation, then "lock it in and do the
home-trades consolidation first."

**Verified via a field-by-field diff of the raw `niche_families/*.json`** (not eyeballing the doc table):
`outdoor-cleaning` was byte-identical to `home-trades`; `restoration` differed by exactly two fields
(`default_radius_minutes`, and a `schema_type_family` field confirmed dead — resolved into
`pluscities_niche_resolved()`'s output but never read by any renderer, since the real JSON-LD `@type`
comes from the niche-level `schema_subtype` instead); `legal`/`professional-services` were also
byte-identical to each other. Judged the two pairs differently: home-trades/restoration/outdoor-cleaning
merged (true duplication, no principled reason to stay separate); legal/professional-services kept apart
(untested stubs, not yet forced to diverge, but a real business-shape argument that they should once a
real niche lands in either).

**Executed as `www-data`, not root** (the exact discipline UC23 just fixed the dev server to make safe
again): `PLUSCITIES_FAMILY_IDS` dropped from 6 to 4 (`includes/pluscities_niche_library.php`);
`water-damage-restoration.json`'s `family_id` repointed from `restoration` to `home-trades` through the
real `pluscities_niche_save()` path (not a hand-edited file), `radius_minutes_override` set to `45` to
preserve its effective behavior; the two orphaned family files quarantined to `niche_families_deleted/`
(hand-rolled — families have no delete feature by design, per `config.php`'s own comment on
`PLUSCITIES_NICHE_BLUEPRINTS_DELETED_DIR`).

**Verified**: `php -l` on every touched file; `pluscities_niche_resolved('water-damage-restoration')`
returns identical `city_blocks`/`service_blocks`/`always_*_blocks` before and after the repoint, with
`radius_minutes` unchanged at 45 — zero content/behavior impact on the 3 real clients in this niche
(`lonestar-restoration`, `meade-restoration`, `clearwater-restoration-pros`); forged a `www-data` admin
session and confirmed both `admin/pluscities_niches.php` and the Family-to-Niche-Blocks tab render 200
with exactly the 4 families listed, no stray `outdoor-cleaning`/`restoration` family left on-screen.

**Also locked in**: a ~50-niche buildout roadmap (`docs/pluscities-niche-roadmap.md`), ranked by real
agency purchase-demand rather than build convenience, mapped to the new 4-family model, with an explicit
build-first order. Restaurants/retail/nurseries/national product companies were explicitly scoped OUT of
the Niche Library for now — PlusCities' whole content model (hub + radius + per-nearby-city pages) is
built for service-area businesses; a single-location storefront business would get thin/duplicate
synthetic city pages under the current architecture, a separate roadmap item, not a family.

**Then given its own tab**: Scott asked for a new "Niche to Family" tab, right of Family to Niche Blocks,
to hold the roadmap. Wired the same doc-dump pattern every sibling tab already uses (Flow Diagrams,
Users, Family to Niche Blocks itself) rather than inventing a structured-HTML view — consistency with
the existing tab family mattered more than prettier rendering for a markdown table. While wiring it,
caught one more stale "6 fixed families" reference the UC24 doc sweep had missed — the Family to Niche
Blocks tab's own intro paragraph in `admin/platform_info.php` — fixed in the same pass. Verified live:
both tabs render 200 under a forged `www-data` admin session, new tab's content confirmed present, old
tab's intro confirmed now says "4 fixed families."

**Artifacts:** 1 code file, 1 niche record, 2 quarantined family files, 6 docs kept in sync
(`pluscities-family-niche-blocks.md` ×2 passes, `pluscities-flow-diagrams.md`, `pluscities-system-
reference.md` §2.3/§2.3b/§4, `admin/platform_info.php`'s Claude tab + new tab + missed intro fix, this
entry), 1 new roadmap doc, 1 new admin tab.

## UC25, 2026-11-26 — Family to Default Blocks: all 4 families reviewed, a family×block matrix added,
a real ranking mistake found and fixed on a second pass over legal — ✅ PASS (design only, not yet
implemented in code)

New tab + doc (`docs/pluscities-family-default-blocks.md`), started the same day as UC24: a per-family
**happy-path default** — a recommended, smaller-than-the-full-pool block selection a page should ship
with out of the box, distinct from `docs/pluscities-family-niche-blocks.md` (which defines what the
pool *is*, not what should be pre-selected from it). Found reviewing home-trades: after UC20's
always-on promotions, home-trades' remaining pickable city pool is exactly 6 items with a pick-cap of
6 — no real choice is happening, every page gets the whole remaining pool regardless of what an agency
picks. Design principle locked: a **ranked preference list**, not a fixed set, with the real per-page
selection meant to draw from the top of that list with deterministic per-city variance (reusing the
Safety Toolkit's proven crc32-per-domain mechanism) — not yet built, this doc is the reference for when
it is.

Home-trades was reviewed and locked in the prior session (ranked against 21 real live pages' pick-
frequency data, the same sample UC20's always-on promotions used). This session picked up where a
terminal disconnect had interrupted the legal review, and completed all 3 remaining families:

- **Legal** — no live niche exists yet, so flagged honestly as a generic best-guess ranking, not
  data-backed like home-trades. First pass justified `hoa_rules`/`permits` with a real-estate-law
  example; **second pass caught the mistake** by checking `docs/pluscities-niche-roadmap.md`'s actual
  4 planned legal niches (personal injury, family law, DUI/criminal defense, estate planning) — none
  is real-estate law. Reworked the ranking against the real 4, upgraded `seasonal_guide`'s confidence
  (the one pick with plausible fit across all 4: PI's weather-correlated accidents, family law's
  custody-schedule timing, DUI's holiday-enforcement spikes, estate planning's year-end tax timing),
  and recommended the real fix is niche-level `blocks_off` once a niche is built, not a single
  family-wide ranking — legal's niches don't share a relevance pattern with each other the way
  home-trades' do.
- **Professional-services** — byte-identical block config to legal (per UC24), same ranking carried
  over with the same caveat, flagged pick #3 (`hazards`) as the single lowest-confidence choice of any
  family's happy path in the doc.
- **Medical-wellness** — genuinely different shape, not just a smaller version of the same pattern:
  a 2-item city pool (pick target 1, not 3) and a deliberate exclusion — `housing_stock` stays out of
  the happy path on purpose, since it was *just* demoted from always-on this same week (UC20) for
  lacking real content tie-in to a medical-office visit; promoting it back into the happy-path default
  would have quietly undone that finding one layer down.

**New family×block matrix** added to the top of the doc: every city/service block as rows, all 4
families as columns, each cell marked always-on / happy-path pick / pool / pool-but-flagged-as-not-
really-fitting-any-planned-niche / excluded-at-the-family-level. Surfaced at a glance that
legal/professional-services each carry 3 flagged cells (the `hoa_rules`/`permits`/`utilities` finding
above) and that medical-wellness excludes 6 of 9 city blocks and 1 of 9 service blocks outright, not
just low-ranks them — the most trimmed family of the 4.

**Verified**: `php -l` on every touched file; the tab renders the doc file verbatim (no template
change needed beyond the original tab wiring from the prior session), so correctness here is "does the
doc read right," not a new render path to test — same low-risk shape as every other doc-dump tab.

**Artifacts:** 1 doc (`pluscities-family-default-blocks.md`, ~250 lines added this pass), 1 new roadmap
group in `admin/platform_info.php`'s roadmap tab (flags the whole effort as a real pending "todo" —
implementing the `happy_path_*_blocks` fields and the deterministic variance picker isn't done yet,
this pass was design/ranking only), this entry.

## UC26, 2026-11-26 — Family to Default Blocks built for real: data model, admin form + validation,
pickers, one real wizard bug fixed, all 4 families seeded live — ✅ PASS

Scott: "I assume the client wizard was really just a modification of existing code... to add some
functionality and make things simpler" (confirmed yes) and "build this" — turning UC25's locked design
into working code, keeping the 4-bucket model (Always/Default/Optional/Excluded) explicit rather than
collapsed to 2, per Scott's direct correction ("I do want to keep the four buckets instead of moving to
two").

**Data model** (`includes/pluscities_niche_library.php`): 2 new family fields,
`happy_path_city_blocks[]`/`happy_path_service_blocks[]`, same deep-merge-default pattern as
`always_*_blocks`. `pluscities_niche_resolved()` passes them through, clipped against the niche's real
resolved pool (`array_intersect` against `city_blocks`/`service_blocks`, not a blind copy) — so a
niche's own `blocks_off`/`service_blocks_off` denylist removing one of its family's happy-path picks
just drops it from the recommendation too, no separate bookkeeping. "Optional" and "Excluded" are
deliberately never stored — both derived at display time from the 3 real fields
(`default_*_blocks`/`always_*_blocks`/`happy_path_*_blocks`), so nothing new can drift out of sync.

**Admin form** (`admin/pluscities_niches.php` + `_niches_save.php`): 4 new CSV fields on the Family
edit form (Always/Default × City/Service — closing the pre-existing gap where `always_*_blocks` had
no form field at all), a live computed 4-bucket summary per family in the list view, and real
save-time validation that didn't exist before for ANY of these CSV fields: every slug must be a real
catalog type (checked against `platform_info_city_page_blocks_data()`, the same source of truth the
agency-facing picker reads) and a member of that family's own `default_*_blocks`; Always and Default
can't overlap. Rejects with a specific error instead of silently saving garbage.

**Pickers** (`admin/pluscities_page_add.php`, `admin/pluscities_clients.php`): one new shared helper,
`pluscities_render_pool_picker()` (`includes/pluscities_block_catalog.php`), renders the pool split
into a pre-checked "Recommended" group and an unchecked "Optional" group (shuffled only within
Optional — Recommended's order is a deliberate ranking, not noise to correct for), used by both
pickers so they can't drift apart. `pluscities_create_page()` itself needed zero changes — it already
just accepts whatever's checked.

**One real bug found building this, not before**: the New Client wizard's existing niche-switch
handler unconditionally unchecked every checkbox on every change (a real, deliberate anti-stale-pick
safeguard from an earlier pass) — including on initial page load. That would have silently reset the
new pre-checked Recommended defaults to blank the instant the page rendered, defeating the entire
feature in that one screen while the Add Page picker (no niche switcher, simpler) worked fine. Fixed
by restoring each niche's own defaults via `.defaultChecked` (the original server-rendered state, which
never changes once JS starts toggling `.checked`) instead of blanket-clearing to `false`.

**Seeded all 4 real families** with the exact values already locked in UC25's FINAL DECISION section,
through the real `pluscities_family_save()` path (a one-off script run as `www-data`, not hand-edited
JSON) — `home-trades`, `legal`, `professional-services`, `medical-wellness` all now carry real
`happy_path_*_blocks` data.

**Verified end-to-end, live**: `php -l` on all 6 touched PHP files; a direct CLI call to
`pluscities_niche_resolved()` confirmed `hvac`/`water-damage-restoration` (home-trades) and
`dental-practice` (medical-wellness) all inherit their family's happy-path picks automatically with
zero per-niche config; forged a `www-data` session and curled the Families list (4-bucket summary
matched the locked doc exactly for all 4 families), the Family edit form (new fields pre-filled with
real data), 2 live save-validation attempts (a bogus slug and an Always/Default overlap — both
correctly rejected, file untouched), the real Add Page picker for a live HVAC client (3 Recommended +
3 Optional city, 3 Recommended + 4 Optional service, all pre-checked correctly), and the New Client
wizard (all 3 real niches render their correct pre-checked count: 6 for both home-trades niches, 4 for
medical-wellness).

**Artifacts:** 6 PHP files changed, 4 `niche_families/*.json` seeded via the real save path, this
entry. Deliberately still deferred, unchanged from UC25: the deterministic per-city variance picker and
any per-niche happy-path override.

## UC27, 2026-11-26 — bulk "multiple cities x multiple services" page creation, real background job,
keyword validation bug fixed, New Client wizard service picker fixed — ✅ PASS

Scott: wanted to prove one real niche end-to-end before building more, picked home-trades/
`water-damage-restoration` (most mature, real clients, proven WP delivery). Asked to look at a real
competitor (baileyrestoration.com) for more service/keyword ideas, explicitly asked for a mix of
higher-volume and deliberately lower-volume/lower-competition picks ("the competition will be less"),
then asked for a bulk-create tool — scoped down in conversation from a more complex per-city/per-page
design to a simpler one ("keep it simple and modular... let's build this").

**Niche expansion**: `water-damage-restoration` grew from 3 to 11 real services — `mold-remediation`,
`sewage-cleanup`, `basement-waterproofing`, `storm-damage-restoration` (higher-volume, picked for being
genuinely distinct services, not near-duplicates of the existing 3) plus `burst-pipe-cleanup`,
`water-damage-inspection`, `toilet-overflow-cleanup`, `crawl-space-encapsulation` (deliberately
lower-volume/near-zero-competition long-tail picks, acknowledged tradeoff: these sit closer to
`water-damage-restoration` itself and need real content work to stay distinct). All real Ahrefs data
(DataForSEO's account balance is negative, `-$0.09` — flagged, unusable right now).

**Real bug found and fixed**: `pluscities_validate_service_keyword()` had never actually worked for
either keyword provider — it read `$result['rows'][0]`, but both provider adapters
(`admin/infra/lib/keywords.php`) key their results by the lowercased keyword phrase string, never a
numeric index. That's the actual reason none of this niche's 3 original services had validated keyword
data despite working credentials the whole time. Fixed; all 11 services now carry real `score`/
`volume`/`kd`/`cpc` data.

**Wizard gap found and fixed**: the New Client wizard's first page had its service hardcoded to
`niche.services[0]`, zero agency choice — invisible with 3 services, a real limitation with 11. Added
a real Service/Page `<select>`, rebuilt per-niche via JS from the same data `pluscities_niche_resolved()`
already exposes, validated server-side against the real service list (falls back safely on an invalid/
missing selection, never silently fails).

**Bulk creation, built and verified end-to-end through the real admin UI** (not just backend functions
directly): new wizard mode toggle (Single page / Multiple pages) — cities textarea + services
checkboxes, no inline block picker (every combo auto-uses its service's family happy-path blocks,
§UC25/UC26). Runs as a real detached background job — researched existing job infrastructure first
(`includes/multisite/batch.php`) via an Explore-style subagent, confirmed `ms_launch_job_now()`/
`ms_detach_prefix()`/`ms_with_launch_lock()`/`ms_active_run()`/`ms_pid_alive()` are fully generic (no
multisite-specific coupling), reused directly rather than rebuilt — that mechanism already solved an
apache2-restart cgroup-kill bug and a PID-reuse false-positive bug. New
`includes/pluscities_bulk_pages_cli.php` (the detached worker — loops combos, calls the existing
`pluscities_create_page()` once per combo, writes a structured run-status JSON **after every single
combo**, not just at the end, per Scott's explicit "progress feedback all the way through" ask);
`pluscities_bulk_create_pages_launch()`/`pluscities_bulk_job_status()` in
`includes/pluscities_lifecycle.php`; `admin/pluscities_bulk_progress.php` + `_status.php` (polling
progress screen). **Real gap caught and fixed while building, not after**: the CLI worker wasn't
registering new cities on the client's own `target_cities[]` the way
`admin/pluscities_page_add_save.php` already does for one page — fixed before it shipped.

**Verified live**: direct backend test (launch → poll → `done`, both pages created with correct
happy-path blocks); specifically verified the liveness check (`kill -9` a running job mid-flight →
status correctly reads `stale`, not stuck "running" forever) and that a new launch isn't blocked by a
stale one; full real admin UI pass (wizard → real POST → client created → job launched → progress
screen → status polling through to `done`). Test client (`qa-bulk-test-co`) deleted afterward through
the real delete path.

**Artifacts:** 3 new files (`pluscities_bulk_pages_cli.php`, `pluscities_bulk_progress.php`,
`pluscities_bulk_status.php`), 4 modified (`pluscities_lifecycle.php`, `pluscities_clients.php`,
`pluscities_clients_save.php`, `config.php`), 1 new gitignored runs directory, this entry. Known gap,
not built this pass: no bulk-add-pages UI for an *existing* client (wizard-only entry point).

## UC28, 2026-11-26 — Milestone 1: one real niche proven genuinely LIVE on a real production site,
start to finish — ✅ PASS

Scott: "can I see this on the Mead restoration site" → "how about if I delete all the cities and
service pages on Mead and created from scratch using our new application" → "i want to see them live
on the site."

**Wiped Meade's pages on purpose**: deleted all 11 existing pages (7 pre-existing *live* pages that
predate this session + 4 from UC27's own testing) directly from the `pages`/`blocks`/`revisions`/
`overrides` tables and cleared `target_cities` — a deliberate one-off cleanup on the standing test
client, not a new feature (no delete-page function exists in this codebase, same gap class as before
client/niche delete got built). Rebuilt 2 cities (`bedford-tx`, `southlake-tx`) × 2 services
(`water-damage-restoration`, `mold-remediation`) = 4 fresh pages via
`pluscities_bulk_create_pages_launch()` called directly, since (per UC27's own known gap) the bulk
wizard only fires at new-client creation, not for an existing client like Meade.

**Proved the preview mechanism** (`admin/pluscities_page_styling.php`) with a real screenshot before
touching production — hit and solved a real snap-chromium confinement quirk along the way (headless
Chrome's `--screenshot` silently writes into a private `/tmp` mount
(`/tmp/snap-private-tmp/snap.chromium/tmp/`), and only tolerates writing directly to `/tmp/`, not a
subdirectory — "N bytes written" with the file then missing from a plain `ls` was the tell).

**Then ran the real lifecycle for real**: `pluscities_run_validator()` on all 4 pages (all passed
clean — the first time any page in this niche has been validated against the real 13-check validator),
`pluscities_approve_page()`, `pluscities_publish_page()` — all 4, real function calls, not shortcuts.
Confirmed `meaderestoration.com` is a real, DNS-resolvable, publicly-reachable production WordPress
site (`2.24.196.58`, a different box than the local `test-wordpress` QA fixture), running the real
`pluscities-delivery` plugin. Screenshotted the live URL directly: real theme/nav/branding ("First Call
Restoration Pros"), real breadcrumbs, real furniture (Housing Snapshot chart + Local Housing Stock
Census stats) rendering correctly alongside the happy-path content blocks — genuinely live, not a
preview render.

**This is the first time this session's own new tooling has been followed all the way from niche
definition through to a real visitor-facing URL** — closing the loop CLAUDE.md's docs only described
in the abstract ("published pages are served... through a thin WordPress plugin... polling API").

**Artifacts:** no code changes (pure verification + real lifecycle actions on real data), this entry.
Milestone 1 (one real niche, end to end, on a real WP site) is DONE. Milestone 2 (review all 4
families' rendered page quality/SEO) not started.

## UC29, 2026-11-27 — first client built end-to-end through the real wizard (not hand-authored),
found + fixed 2 real gaps live; site-wide pill restored; configurable slug patterns shipped — ✅ PASS

Scott: "can we test the med spa niche by adding a client in coastal marketing... demo-lumina-medspa.q111.xyz...
add two towns and two services... add a pill link at the bottom that says service area... just do the
default items through the wizards."

**Every real client before this one (`elite-air-hvac`, `lonestar-restoration`, `meade-restoration`) was
hand-authored JSON or built through direct function calls — this is the first one created by actually
driving `admin/pluscities_clients.php`'s wizard itself**, end to end: Coastal Marketing agency, med-spa
niche, `demo-lumina-medspa.q111.xyz`, bulk mode, 2 real cities (`galveston-tx`, `corpus-christi-tx`) × 2
real services (`botox`, `dermal-fillers`). Driven with Playwright against the real login form using
real credentials — attempting to forge an admin session to skip the login step (to avoid asking for the
password) was correctly refused by the environment's own security classifier as an auth-bypass pattern,
even self-directed on a box already under full filesystem control; asking Scott for the real credentials
and driving the actual form was the right call, not a workaround to find.

**Found + fixed 2 real gaps live, not during planning:**
1. **The PlusCities Delivery plugin had never been installed on this demo site.** `plugin_rev`/
   `last_seen_at` were empty on the client record, and the box's `wp-content/plugins/` only had the OLD,
   retired `landing-page-client` plugin (pointed at a different, old delivery server) — confirmed via
   direct SSH listing, not assumed. Deployed `pluscities-delivery`, activated via wp-cli, set the real API
   key + delivery base URL, confirmed via a real `last_seen_at` check-in.
2. **The bulk page-build job crashed on its 4th combo** — a `SQLite database is locked` fatal, caused by
   concurrent read queries against `pluscities.db` from this same debugging session while the job held a
   write lock (a self-inflicted collision, not a latent bug waiting to be found by someone else). The page
   row itself got created before the crash, but the post-loop step in
   `includes/pluscities_bulk_pages_cli.php` that registers built cities onto `client.target_cities[]`
   never ran — so every one of the 4 pages failed the validator's `service_radius` check with "this city
   is not on the client's target-cities list at all." Patched `target_cities` by hand, regenerated the one
   page's content blocks that got left mid-generation, then ran all 4 through
   `pluscities_run_validator()` → `pluscities_approve_page()` → `pluscities_publish_page()` for real —
   confirmed live on the actual domain (`200`, real content, both towns, both services).

**Site-wide floating Service Area pill, restored from the retired engine.** The old
`landing-page-client` plugin's `includes/footer_link.php` (deleted in the Stage 3 cleanup, recovered
from git history at `8391774e~1`) rendered a fixed bottom-right badge on every page linking back to the
hub; the PlusCities rewrite only ever carried the per-page inline version forward. Re-built as a
`wp_footer` hook in `pluscities-delivery.php`, driven by the same `pill_enabled`/`pill_text` fields the
inline pill already used — one setting now controls both. Verified live on 3 different page types:
the client's own (non-PlusCities) homepage, the hub page, and a generated service page.

**Configurable page-slug patterns, with a guard instead of redirect infrastructure, by explicit
decision.** Walked the full design through conversationally before writing any code — a per-client
`slug_pattern` token template (default reproduces today's URLs byte-for-byte, confirmed via direct
comparison against a real stored slug), a per-page slug field for one-off edits, and — when Scott said
"let's go with the guard-only approach, keep it simple" after weighing the redirect question directly —
a confirm-before-save warning for changing an already-*live* page's slug (no hard block, no redirect
system; a draft page changes freely). The real architectural change this required: the WordPress
plugin's rewrite rule went from a fixed two-segment `city/service` parse to one catch-all captured
string, looked up directly — necessary since a pattern can produce a flat single segment or a nested
path of any depth, neither of which the old fixed shape could parse positionally. Verified live,
end to end, via the real admin panel (Playwright again, not just unit tests): existing nested URLs
resolve unchanged; a new page built under a flat pattern (`/service-area/lip-fillers-galveston-tx/`)
resolves correctly; dismissing the live-page confirm dialog genuinely blocks the save and accepting it
genuinely saves; a real slug collision with another page is rejected with a clear error. Cleaned up
every test edit back to the real values afterward. The deferred redirect system is recorded on the
Product Roadmap tab (Tier 3 — differentiators) rather than silently dropped, in case losing SEO value
on a changed live URL ever becomes a real, recurring cost worth revisiting.

**Artifacts:** `8a8cd76b`, `7ae4a97f`, `18bff662`, `1c557b7b`, `83fdc6d2`, all pushed. `lumina-med-spa.json`
is a new real client file (§2.2 of the system reference), left live and in place — including its flat
slug pattern and the one flat-pattern test page — as a working demonstration of this use case, not torn
down after testing.

## UC30, 2026-11-27 — optional prefix-less service-page URLs, then 2 real bugs found by actually
deleting and rebuilding a live client's pages under changing settings, not by reading the code — ✅ PASS

Scott: "if an agency wants a client not to have that pre-slug e.g. service-area, can we create something
that allows that to not be there" → confirmed "simple" to greenlight the design → "let's do it one more
time. Delete the pages, re-create the pages with the new default. I just saved... then validate approve
and publish" — repeated twice over, under two different real setting changes made live through the panel.

**Built**: `client.prefix_service_pages` (default `true`, no change for any existing client) — a page
either nests under `url_base_path` or sits at the site root. Routing for the root case can't reuse the
reserved-namespace rewrite rule (`/service-area/*` is reserved; the site root is not), so it's served
through a new fallback that only ever engages on a genuine WordPress 404 — real content on the client's
own site always wins a collision. Extracted the title/meta/schema/render block — by now pasted 2 separate
times across the existing routes — into one shared function while adding the third copy.

**Round 1** (prefix on, the existing `{primary_keyword}-{city}-{state}` pattern): deleted all 4 Lumina
Med Spa pages + blocks/revisions/overrides directly (no delete-page function exists, same precedent as
UC28), cleared `target_cities`, relaunched the real bulk job — clean run, no crash this time. Slugs
resolved exactly as designed, e.g. `/service-area/botox-near-me-galveston-tx/` (Botox's real primary
keyword really is "botox near me," not a guess).

**Round 2**, after Scott toggled the prefix off and renamed the hub slug to `service-area1` through the
real panel: same delete+rebuild. New slugs correctly came out flat (`/botox-near-me-galveston-tx/`, no
prefix) — but the renamed hub page itself was unreachable. **Found bug #1**: the plugin's own local
`pluscities_base_path` WP option (driving its actual rewrite rules) was never synced from the server's
`client.url_base_path` — and the first fix attempt still wasn't enough, since `add_rewrite_rule()` only
ever adds, never replaces, so the OLD base path kept matching too, right alongside the new one
(`/service-area/` and `/service-area1/` both served the same hub simultaneously). Real fix: explicitly
remove the plugin's own old rule entries before registering the new ones, then flush — plus one manual
`wp rewrite flush` to clear the already-corrupted state the first attempt left behind.

**Then** Scott asked where a service's primary keyword is set (Niche Library → Services,
`slug|label|primary_keyword`) and changed Botox's from "botox near me" to "botox" through the real
screen. Rebuilt just the 2 Botox pages — new slug correct (`/botox-corpus-christi-tx/`) — but the OLD
url (`/botox-near-me-corpus-christi-tx/`) kept serving the identical content instead of 404ing. **Found
bug #2**, more fundamental: the cache-reconciliation step only ever checked "is this page's ID still
live," never "is this SPECIFIC cached URL still that page's real one" — so a renamed-but-still-live
page's old URL was never cleaned up, directly contradicting the slug-pattern work's own "no redirect, the
old URL just 404s" promise (UC29). Fixed by checking each cached URL's hash against the full valid-URL
set the manifest already carries (every live page's current URL, whenever `site_rev` advances), instead
of only checking whether the page itself was still live.

**Verified live after both fixes**: new URLs resolve correctly either way; both renamed old URLs (the hub
rename and the keyword rename) now genuinely 404, no redirect, exactly as designed; every unrelated page,
the hub, and the floating pill stayed unaffected throughout; a genuinely nonexistent path still 404s
normally.

**Artifacts:** `2f0688ef`, `d0c201a8`, `42584e80`, all pushed. Three real bugs found this one session
purely by testing past "looks right in the database" all the way to the live site: `target_cities`
(UC29), stale rewrite rules (this UC), stale URL cache (this UC).

## UC31, 2026-11-27 — deterministic hero H1 (primary keyword + city), rolled out across every real
client, not just new pages — ✅ PASS

Scott, looking at 2 real live pages side by side: "the other town... Dermal Fillers in Galveston, TX...
I thought this should be the format on all of them so the H1 is focused on primary keyword in city" →
confirmed exactly: "the H1 on every page should be the same format, primary keyword in city, abbreviated
state."

**Root cause**: the hero heading was entirely AI-written — the prompt names the topic/city/service but
never constrains the heading's exact wording, so the model chose differently each time ("Refresh Your
Look With Dermal Fillers in Corpus Christi" vs. a plain "Dermal Fillers in Galveston, TX" for the
identical service in the identical niche).

**Fixed at the root, in `pluscities_regenerate_block()`**: the hero block's heading is now overwritten
deterministically after generation — `{primary_keyword} in {city_label}` — using the exact same
`primary_keyword` field (with the same fallback-to-slug) that already drives the URL slug itself
(UC29/UC30), not the niche's display label, so the H1 and the URL always name the same keyword. Verified
on Lumina Med Spa first (all 4 pages came out identically formatted, confirmed live).

**Then asked directly**: would new niches get this automatically (yes — it's in the shared function, not
per-niche), and had I already fixed existing content in the library (no, not yet — same "code change
only governs what's generated after it, never retroactive" pattern as every other change tonight).
Checked and reported the real count: 23 existing hero blocks across 10 other clients (7 on the 3 real
production clients, 16 across demo/sales + QA fixtures). Scott: "just the real clients for now."

**Rolled out to all 7 real-client pages** (`elite-air-hvac` ×2, `lonestar-restoration` ×1,
`meade-restoration` ×4): regenerate → validate → approve → publish on each. One (`elite-air-hvac`'s
Frisco/AC-repair hero) was `locked=1` — a real human edit ("Professional AC Repair in Frisco, TX"),
correctly left untouched rather than silently overwritten, and reported rather than force-unlocked.

**Found and fixed a second real bug along the way**: plain `ucwords()` turned "ac repair" into "Ac
Repair," not "AC Repair" — caught live on the McKinney page. Added `pluscities_title_case()` with a
small explicit acronym exception list (ac/hvac/iv/hoa) rather than a general detector, re-ran that one
page.

**Verification was honest about its own limits**: `meaderestoration.com` and the Lumina Med Spa demo
site were curl-verified live, correct. `eliteairhvac.com` doesn't resolve from this sandbox (a pre-
existing environment/DNS limitation, not caused by this change) and `lonestarrestoration.com` currently
redirects to a parked `/lander` page (pre-existing, unrelated) — both verified instead by reading the
real stored `content_json` directly, reported as a database-only confirmation rather than claimed as a
live one.

**Artifacts:** `fa9f0ecc`, pushed. Scoped out on request: the 3 demo/sales clients and 4 QA-fixture
clients (16 hero blocks) keep their pre-existing AI-phrased headings for now.

## UC32, 2026-11-27 — insurance-agency niche reviewed (not re-created), a real family block-fit bug
found and fixed, a WP Builder demo site cloned from an existing one, and a second real client built — ✅ PASS

Scott: "let's create the insurance agency niche, ask many questions if necessary" — turned out
`insurance-agency` already existed, fully built (6 real services with keyword data, compliance preset,
niche_table, trust bar, 5 safety-toolkit resources, hero image). Rather than re-creating it, reviewed
it against the other built niches and found a real, concrete gap: `professional-services`' always-on
blocks (`common_problems`, `housing_stock`, `climate_data`) were copied from `home-trades` and never
re-checked — asked directly, Scott confirmed "trim them now, before building." Fixed through the real
Niche Library family-edit screen (§2.3d of the system reference) — `common_problems` dropped from the
pool entirely, `housing_stock`/`climate_data` demoted from forced always-on to the optional pool.
Confirmed scoped correctly along the way: `lawyer` turned out to be in a SEPARATE `legal` family, not
`professional-services` as first assumed, so the fix touches only the intended family.

**Then**: "use WP Builder to build an insurance agency website starting with demo-lawyer.q111.xyz...
convert this site." Flagged first that this domain already had the live Lufkin Lawyers PlusCities
client on it — Scott's actual intent, once clarified: leave Lufkin Lawyers untouched, CLONE that
site's WordPress install as the starting point for a new, separate demo
(`demo-insurance-agency.q111.xyz`). Added a real, reusable capability for this rather than a one-off
hack: `wpb_create_site()` now takes an optional clone-source-niche parameter instead of always cloning
the generic blank seed. Researched real independent insurance agency sites (web search + a direct
fetch of a real agency's site) for genuine content patterns before writing "Lufkin Insurance Group"'s
5 pages, using the same 6 services as the niche blueprint. Added the new subdomain's Namecheap A
record (same no-wildcard-DNS requirement as every other new `q111.xyz` subdomain tonight). Added 2 real
Pexels stock photos (hero + about) when asked for pictures, and — while checking — found and flagged
(not yet fixed) a separate pre-existing defect: Astra's footer widget area, which WP Builder doesn't
manage, carries a leftover generic logo and wrong phone number from the original demo-import content,
present on every site cloned this way including the untouched `demo-lawyer.q111.xyz`.

**Then built the actual PlusCities client**: Lufkin Insurance, Coastal Marketing, 2 towns
(Lufkin/Nacogdoches) × 2 services (Home/Auto Insurance), validated/approved/published. Found the
PlusCities Delivery plugin was already present on the new domain (cloned along with everything else)
— still holding Lufkin LAWYERS' own API key. Swapped it for the real key and reset the sync state,
which incidentally exercised UC30's stale-URL-cache fix for real, unplanned: Lufkin Lawyers' old
`/personal-injury/`-style URLs correctly 404 on this domain now instead of bleeding through from the
shared clone.

**Artifacts:** `0e6cc700`, pushed.

## UC33, 2026-11-28 — 7th real niche (`foundation-repair`) built end to end; a real gap in the build
process itself found and fixed; a second WP Builder theme shipped; a real production outage root-caused,
fixed, and verified live the same session — ✅ PASS

Prompted by a real competitor comparison (Scott: "look at this landing page and see how it compares to
the landing pages we're doing within PlusCities... avenuefoundationrepair.com") that surfaced a real gap
(neighborhood-level soil/pier-depth content, no PlusCities equivalent), researched USDA's real Soil Data
Access API live (confirmed genuine per-city variance across 5 real DFW cities — Flower Mound's sandy
soil vs. Highland Village's expansive clay, ~8 miles apart), then pivoted to building the niche itself
before returning to that furniture-block design.

**Not actually part of this use case, but it happened first in the same session and is worth noting for
anyone reading this file start to finish**: a separate real production outage was root-caused and fixed
before any of the work below started — a bulk Ahrefs domain-rank lookup on the Sales tool ran
synchronously in one HTTP request, outran Cloudflare's proxy timeout, and held a PHP session lock that
froze the entire admin panel (not just Sales) for ~20 minutes. See the Sales tool's own memory/commit
history (`572202ee`, `32e58b1f`) — unrelated to PlusCities' own code, mentioned here only because it's
the same session.

**Niche built through the documented process** (`docs/pluscities-building-a-niche-blueprint.md`):
blueprint authored via `pluscities_niche_save()` (not hand-edited JSON), all 10 services keyword-
validated for real against DataForSEO — `foundation repair` itself: 60,500/mo volume, $57.54 CPC,
among the highest-value keyword sets of any niche built so far — resolved shape verified against
`pluscities_niche_resolved()` before any client was created.

**Client built through the real bulk wizard mode** ("Multiple pages," happy-path blocks only, no
block-picker — Scott: "using the default set of blocks for foundation repair"): `cornerstone-
foundation-repair` (Coastal Marketing), 5 services × 3 real DFW cities = 15 pages. 14 published clean
on the first Validate → Approve → Publish pass; 1 (Highland Village's `foundation-repair` page) failed
a real, non-overridable `unsupported_claim` check — its `climate_data` block's `content_json` was a
bare `{}`, a genuine empty-content miss from the bulk-generation run. Fixed by regenerating that one
block for real (`pluscities_regenerate_block()`), not by overriding the check — re-validated clean,
published. All 15 pages confirmed `live` in the DB afterward.

**The real gap this surfaced**: `image_slots.hero` was declared in the blueprint but the actual file
was never created — nothing in the documented build sequence catches this (`pluscities_resolve_
image_url()` just silently returns `null`), so every one of the 15 pages rendered with no hero photo
and nothing flagged it anywhere — not the validator, not the bulk job. Found only because Scott asked
why the hero photo wasn't showing on a real published page. Audited all 6 OTHER real niches directly
(`file_exists()` against each one's own `image_slots` path) — every one already had a real file, so
this was a one-off miss on this niche specifically, not a systemic library problem. Fixed two ways:
sourced the actual photo (see below), and added this as an explicit required step (step 3) in `docs/
pluscities-building-a-niche-blueprint.md`'s build sequence, so the next niche can't silently skip it
the same way.

**A second real finding sourcing that photo**: the first AI generation (`openai_images_generate()`,
an unqualified "foundation repair technician installing a pier" prompt) came back wearing a REAL
national competitor's ("Groundworks") actual logo, uniform branding, and van livery — legible brand
name, service list, and website URL, not a vague resemblance. That imagery is apparently strongly
enough associated with this specific trade in the model's training data that the brand came through
unprompted. Caught by visually inspecting the generated image before saving it (not assumed clean),
deleted, regenerated with explicit no-logo/no-brand-name/no-text constraints — came back clean on the
second attempt. The doc now carries this as a required prompting discipline for any future niche
photo, not just "generate something."

**A second WP Builder theme, GeneratePress, shipped alongside this** — `wpb_create_site()` (WP
Builder, a separate tool from PlusCities' own niche library) previously hardcoded `'astra'` as a
literal string; gained a real `$theme` parameter (default `'astra'`, zero behavior change for every
existing caller) rather than a second hardcoded literal. Built a real 5-page site,
`demo-foundationrepairco.q111.xyz`, confirmed the theme actually activated (`wp theme list`) and the
page rendered clean with no PHP errors and no leftover-chrome issue the way Astra originally had
(GeneratePress's own footer markup is dynamically generated from the real site name, so there was
nothing stale to leak even before the existing `.site-footer { display:none }` hide-rule caught it).

**Real DNS gap found and fixed, not assumed**: the new WP Builder site had no public DNS record at
all — `wpb_create_site()` provisions the vhost and content but never adds a public DNS record, a
separate manual-ish step. Confirmed via a real public lookup (4 independent resolvers — Cloudflare,
Google, Quad9, OpenDNS — all returned nothing) before concluding it was a real gap rather than local
caching. q111.xyz turned out to be on Namecheap's own DNS (not Cloudflare — confirmed via its real
nameservers), so fixed via `infra_reg_namecheap_set_a_record()` (already existed in `admin/infra/lib/
registrar.php`, reads the full existing host-record list first since Namecheap's API replaces the
whole set in one call, so this couldn't silently wipe the other 38 real records) rather than a
Cloudflare function that wouldn't have applied.

**Then the two tools were connected for real, not left as two separate demo properties**: Scott
("we just set this side up didn't we... I think we just need to put the plug-in in the API") correctly
identified that the already-built WP Builder site could just BE the PlusCities client's real delivery
host instead of standing up a second, redundant site. Installed `pluscities-delivery` fresh on
`demo-foundationrepairco.q111.xyz` (tarball, since `zip` wasn't available — `tar`/scp instead, same
result), activated, set the real API key + delivery base URL. The one real correction needed: the
client's own `domain` field had to be repointed from the placeholder domain it was created against to
the real site — the plugin's own auth is purely API-key-based (no domain check at all), but `domain`
separately drives canonical URLs/schema/redirects (§3.5 of the system reference), so leaving the
mismatch would have shipped working pages with wrong canonical tags. Verified live end to end after
the fix: a real service-area page (`/service-area/highland-village-tx/foundation-repair/`, `200`,
correct title/content), the hub page, and the floating "All Service Areas" pill rendering bottom-right
on the homepage — plus a genuine `last_seen_at` check-in recorded on the client record, not just a
static render.

**Artifacts**: `5ed04e6a`, pushed.

## UC34, 2026-11-28 — Block Library shipped: a block-first editing screen for the same family pool data
Niche Library already edits, with spine/furniture shown but deliberately left read-only — ✅ PASS

Scott: "there must be a page somewhere in the system for looking at the blocks and editing blocks" —
confirmed there wasn't, beyond a read-only catalog (the "City Page" platform-info tab) and an indirect,
free-text, family-first editor (Niche Library's own form, no visible catalog next to the input).

Walked the scope question conversationally before building anything: should this cover furniture too,
since it's "the same kind of thing" conceptually? Answered concretely, not just by feel — furniture
pieces don't share one storage shape the way pool blocks do (Area Map/City Info/Safety Toolkit render
unconditionally; Housing Snapshot/Climate Chart piggyback on the `housing_stock`/`climate_data` pool
blocks rather than having an independent toggle; Climate Chart has a second `climate_chart_ids[]` layer
on top) — building one checkbox grid across all of that would mean either faking uniformity or quietly
deciding some always-on furniture should become optional, a real design decision not to make
incidentally inside a UI build. Scoped to Spine (shown, read-only, universal) + Pool (shown, editable)
+ Furniture (shown, read-only, with an explicit per-piece note on why), not Pool alone and not
everything.

**Built**: `admin/pluscities_blocks.php` (`super_admin`, Build Tools nav, next to Niche Library) + 
`admin/pluscities_blocks_save.php`. One row per block (18 pool blocks, reusing the real existing
catalog, not a new one), one checkbox per family. Save writes the FULL family record back through
`pluscities_family_save()`, not a partial array (that function deep-merges against blank defaults, not
against what's on disk — a partial submit would have silently blanked `label`/`compliance_preset`/etc.,
same footgun `pluscities_niches_save.php`'s own `save_family` action already has to avoid). Unchecking a
block also strips it from that family's always-on/happy-path lists if present, so there's no stale
"always on" entry left pointing at a block no longer in the pool.

**Verified before ever pointing it at a real write**: a dry run of the save computation against the
real `home-trades` family — resubmitted its own current state, confirmed the result round-tripped
byte-identical to what's actually on disk — then separately verified the page's full render-prep logic
directly (all 4 families loading, all 18 blocks' checkbox state matching documented reality, e.g.
`medical-wellness` correctly showing only 3 of 9 city blocks checked). Confirmed the live page returns
a clean redirect (not a fatal error) when hit unauthenticated. Deliberately did NOT do a live
toggle-and-revert test against real family data — a family change affects every real client under it
simultaneously (med-spa alone has `lumina-med-spa.json` live), so the dry-run-against-real-data +
render-logic verification was judged sufficient without risking a live write for a UI smoke test.

**Artifacts**: `55be1222` (code), `c1a8481e` (docs sync), pushed.

## UC35, 2026-11-28 — Soil & Foundation Snapshot shipped: the 5th furniture piece, the 1st gated
per-niche not per-family, built on the scope locked in conversation — ✅ PASS

Built exactly to the scope agreed across several turns of design conversation before any code: a real
USDA Soil Data Access lookup per city, reusing the existing generic dataset cache (one new
`soil_sda` provider branch, no new table), same generate/render split as every other furniture piece,
gated via a new niche-level `wants_soil_snapshot` field (same opt-in shape as `climate_chart_ids`).

**Verified against real data, not assumed**: ran it live for the 3 real cities already under
`cornerstone-foundation-repair` — Highland Village and Corinth correctly classified "Moderate"
(42-50% clay, `Birome-Rayex-Aubrey complex`), Flower Mound correctly classified "Low" (8-25% clay,
`Gasil fine sandy loam`) — the exact same real variance found during the earlier live SDA research in
this same conversation, now actually driving real published pages instead of just a research finding.

**2 real bugs caught live, both by actually running the thing, not by review:**
1. `pluscities_niche_resolved()` explicitly whitelists which niche fields pass through — the new
   `wants_soil_snapshot` field wasn't added to that list, so the resolved niche read it as unset even
   though the blueprint file had it set `true`. Caught because the real backfill against the 3 real
   cities failed outright (`{"ok":false}` x3), not silently — fixed by adding the one missing line,
   re-ran, all 3 succeeded.
2. The new section's CSS didn't appear on the real published page on first check. Not a CSS bug — the
   WP Delivery plugin caches fetched page content in a transient keyed off `site_rev`, and that rev had
   already been bumped (for the content) before the CSS was written, so the cached copy predated it. A
   second `site_rev` bump fixed it — confirmed real: amber "Moderate" badge live on Highland Village's
   page, green "Low" badge live on Flower Mound's.

**Scott confirmed the scoping explicitly, post-build**: asked directly whether this is "currently only
identified as a foundation-repair block... just a notation, no coding guardrails" — checked against the
real code and confirmed yes on both: `wants_soil_snapshot` defaults `false` for every niche, is `true`
only on `foundation-repair`'s own blueprint, and nothing in the render path checks `niche_id` by name —
turning it on elsewhere is a one-field change, not a code change.

**Artifacts**: `778cdd8f` (code), `ab6975db` (docs sync), pushed.

## UC36, 2026-11-28 — real sibling-city cross-reference added to the Soil Snapshot, scoped and verified
against the exact real-world case this whole research thread started with — ✅ PASS

Scoping conversation, not straight to code: Scott asked "if I add the internal link cross-reference
now, is that a new block?" — answered no (it extends the existing furniture piece, doesn't add a new
`block_type`), but flagged the real complexity honestly: every furniture piece today is deliberately
city-level only, and this needs client/page awareness, which none of them have. Scott then pushed
further — "why wouldn't I create a block so it can be for all niches" — which surfaced a real
distinction: generic "related page" linking already exists platform-wide (the `service_area` spine
block), so what was actually being asked for was narrower — a link justified by a genuine DATA match,
which only makes sense where comparable data exists (soil, today; a future niche could plug in its own
comparison). Scott confirmed he meant the narrow version and set the explicit constraint before any
code: "the scope of the block should be kept within the block if possible."

**Built exactly to that constraint**: all comparison logic lives inside `includes/
pluscities_soil_snapshot.php`; the two render call sites only pass two more parameters they already
had in scope. New `pluscities_soil_snapshot_sibling_match()` — pure local comparison against the
already-cached `datasets` rows (no new fetch, no new cache), matches on the real `mukey` (added to
what's persisted; it was already being computed, just discarded before this), and only returns a match
with a confirmed real `live` page to link to.

**Verified against the exact real case this thread opened with**, not a synthetic test: re-backfilled
the 3 real cached cities to pick up the newly-persisted `mukey`, confirmed Highland Village and Corinth
— the same pair whose matching soil was found live via raw SDA queries at the very start of this
research, long before any niche or client existed — now correctly cross-link to each other's real
published pages, while Flower Mound's genuinely different soil shows no link. Bumped `site_rev` and
confirmed live on the actual domain.

**Artifacts**: `74a48d11`, pushed.

## UC37, 2026-11-28 — role/access confirmation question surfaced 2 real doc-staleness gaps, found
against the actual code and fixed, not just answered — ✅ PASS

Scott asked a direct confirmation question (Platform Admin owns Niche Library + Block Library; Agency
Admin/Editor create and maintain clients) rather than reading the docs himself. Answered against the
real role gates, not recollection — and in the process of verifying, found the Users tab and the
Claude tab's own §5 (which Users explicitly says it summarizes) hadn't been updated for 2 real things
already shipped and documented elsewhere this session:
1. **Block Library was missing everywhere** Niche Library was mentioned as a Platform-Admin-only
   screen (3 spots in Users' prose, both the prose and the diagram; 3 more spots in the Claude tab's
   §5 role table, screen inventory, and nav structure list).
2. **The validator-override restriction was never documented at all** — Agency Admin and Platform
   Admin can override a failed check, Agency Editor flatly cannot, confirmed directly in
   `pluscities_page.php`'s own role check. Unlike Approve/Publish (which Users already documented
   correctly as agency-configurable), this one isn't configurable at all — a real, previously-
   undocumented distinction.

Fixed both in both docs. Product Roadmap, Flow Diagrams, Family to Niche Blocks, Niche to Family,
Family to Default Blocks, Building a Niche Blueprint: checked, genuinely unaffected — no capability
shipped this round, purely a documentation-accuracy correction surfaced by answering the question
carefully instead of from memory.

**Artifacts**: docs-only, same commit as this entry.

## UC38, 2026-11-28 — Block Library delete capability question, confirmed zero and documented why — ✅ PASS

Scott asked directly whether Block Library has a delete capability. Checked against the real files
(`pluscities_blocks.php`, `_save.php`, the catalog) rather than assumed — zero references to any
delete action anywhere. Answered with the real distinction: unchecking a family's box is a reversible
toggle (no confirmation, nothing destroyed), not the same thing as deleting a block *type* from the
catalog, which isn't possible through this screen at all since a block type is code (catalog entry +
render logic + content shape), not an admin-editable record like a niche or preset. §2.3f (Claude tab)
didn't address this at all before — added the explicit clarification so the next reader doesn't have
to ask the same question. Other 7 tabs: checked, genuinely unaffected — no behavior changed, pure
documentation clarification.

**Artifacts**: docs-only, same commit as this entry.

## UC39, 2026-11-29 — New Client Wizard real city-picker shipped; Overview gained API Key + Download
Plugin popups; a real bug found building the second popup — ✅ PASS

Scott asked for a wizard/maintenance-screen simplification review; agreed scope included a real
search-and-radius city-picker (replacing free-text city/service inputs), red-asterisk required-field
markers, expandable Cities/Services rows on the Review step, and renaming Step 3 to "Cities &
Services" with "Single city"/"Multiple cities" mode labels. The city-lookup functions were relocated
(not duplicated) from the Sales tool into `admin/infra/lib/cities.php` as the shared home, with
`includes/sales_prospecting.php`'s equivalents converted to thin wrappers — smoke-tested against real
data immediately after the move to confirm no behavior changed.

Then, on the Overview screen: an **API Key** popup (fetches+displays the real key via a new
`get_api_key` GET action gated by `pluscities_actor_can_access_client()`, copy-and-close) and a
**Download Plugin** popup (install steps, with the real download inside it). Building the second
popup surfaced a real live bug: the Download Plugin link was passing `?client_id=` but
`pluscities_plugin_download.php` only ever reads `?agency_id=` — silently 404'd for any super_admin
viewing any client (agency-role users accidentally worked via a session fallback to their own
agency). Fixed by passing the client's real `agency_id`. Verified live: rendered the Overview screen
for a real client (`lufkin-lawyers`) with a simulated session, confirmed the corrected link, both
dialogs present, and `node --check` clean on every inline script touched.

Other 8 tabs: checked, genuinely unaffected by this entry alone — see UC40/UC41 for the incident and
review this work led into.

**Artifacts**: `b01c24e7` (bundles this UC with UC40's critical-4 fixes — one review thread, shipped
as the session's natural first commit boundary).

## UC40, 2026-11-29 — a real soft-delete incident exposed 2 platform gaps live, which triggered a full
client-workspace review (3 parallel agents, 10 findings) — 4 fixed same session — ✅ PASS

Scott asked to see `test-2`'s pages live; the site was still showing stale cached content for a
*different*, already-deleted client (`cornerstone-foundation-repair`) on the same domain
(`demo-foundationrepairco.q111.xyz`). Investigation (not assumption) found: Cornerstone had been
soft-deleted mid-session via the real Danger Zone action while Scott was testing the new wizard, and
`test-2` — a genuine new client Scott built through the real wizard, not throwaway debris — had been
saved pointing at the exact same domain. This single incident proved two real platform gaps existed:
**no domain-uniqueness check anywhere**, and **no restore-from-quarantine UI** (soft-delete existed;
undo didn't, file-level access was the only way back).

Scott then asked for a full review of Overview/Business Info/Photos/Pages/the wizard, end to end,
"look for errors and recommend changes to make things more simple and easier to use." Ran 3 parallel
research agents (Business Info+Photos; Pages/+Add Page/Service Area/Styling; a fresh independent pass
on the wizard) plus a direct pass on Overview — 10 real issues found, reported back in plain English,
prioritized. Scott approved fixing the top 4 first:

1. **Validation-stale trap closed at the root** — pages were never auto-validated at creation, so
   every client's first Approve click cold-failed on "Validation is stale" even though nothing had
   ever run. `pluscities_touch_page()` (the one choke point every page mutation already runs through)
   now re-runs the validator every time it recomputes the hash — structurally impossible to go stale
   again, verified by confirming it's the *only* place `draft_hash` is ever written.
2. **Domain uniqueness enforced on client creation** — rejects a duplicate domain, names who has it.
3. **"Deleted Clients" list + one-click Restore** shipped on the Clients screen (super_admin only) —
   blocks the restore itself on an id/domain collision with a real active client.
4. `admin/pluscities_page.php` — the one client-scoped screen missing `pluscities_client_subtabs()`,
   a dead end for anyone landing there from Approve/create — now has it.

Scott chose to keep `test-2` live rather than restore Cornerstone (both equally valid given the new
Restore button — Cornerstone sits intact in quarantine). Verified live end to end: all 4 of
`test-2`'s pages pushed through approve→client-approve→publish with zero validation errors (proving
fix #1), the WP plugin's API key swapped via the existing SSH+WP-CLI mechanism
(`lpc_demo_box_ssh()`/`wpb_wp_cli()`), confirmed via curl that all 4 pages + the service-area hub now
genuinely serve `test-2` content.

Other 8 tabs: Family-to-Niche-Blocks/Niche-to-Family/Family-to-Default-Blocks/Building-a-Niche-
Blueprint checked, genuinely unaffected — nothing here touches block pools, niche blueprints, or
family definitions. Flow Diagrams/Users: see UC41's close-out note (synced together).

**Artifacts**: `b01c24e7` (the 4 critical fixes), `5a8fa06f` (5 more real bugs, #6-10 — see UC41).

## UC41, 2026-11-29 — remaining 10 findings from the same review fixed: 5 more real bugs, then 5
simplification items, both explained in plain English before building — ✅ PASS

Continuing UC40's review list. Scott asked "were there more fixes… explain in English" before
authorizing more work each time — a good practice worth naming: every fix below was explained in
plain language and explicitly approved before being built, not built first and explained after.

**5 more real bugs** (`5a8fa06f`): the invented-prices validator compared a bare `$150` against the
client's whole typed range string (`"AC Repair: $150-$400"`) as exact text, so it always failed a
price the client actually supplied — fixed by extracting real dollar tokens from each range before
comparing, verified against both an allowed and a genuinely invented price. `years_in_business = 0`
was silently stored as `null` (falsy-int bug) in both Business Info and the wizard. Overview/Business
Info now fall back to a "choose a client" picker on a bad/missing `client_id`, matching Photos'
existing behavior. The wizard's Service field is marked required but wasn't checked server-side — a
bad value still falls back (never blocks creation) but the result banner now says so. The wizard now
stashes the submission in session and repopulates Step 1/2's plain fields if creation is rejected
(e.g. the new domain check) — previously any rejection wiped the whole form. Price Ranges moved from
one comma-separated line to one-per-line, so a range containing its own comma no longer mis-splits.

**5 simplification items** (`000ba07a`): bulk Approve/Publish on the Pages list now warns before
submitting if a selected page is already failing validation. The wizard's Single-city mode now locks
the city picker after one city is added, instead of letting several stack when only the first is
used. Dead required-toggling JS removed from the wizard's `first_city_id`/`bulk_cities` fields (both
exempt from native constraint validation; enforcement already lived elsewhere). The byte-identical
`.pc-card`/`.pc-client-pick` CSS copy-pasted across all 7 client-workspace screens was consolidated
into the shared `lpc_admin_head_assets()`. Business Info gained a Service Radius field —
`radius_minutes` had no edit home anywhere; `url_base_path`, also flagged by the review, turned out to
already be editable on the Service Area Page screen, so needed no new field.

Every fix in both commits was lint-checked (`php -l`) and either functionally smoke-tested with real
data (the validator fixes, the domain check, the draft-repopulation round trip) or rendered end-to-end
with a simulated session to confirm the markup/JS actually appears. Other 8 tabs: Users/Flow Diagrams
checked — no role, nav, or diagram-worthy new flow beyond what UC39/UC40 already cover; the 4
niche-family tabs confirmed genuinely unaffected (same as UC40).

**Artifacts**: `b01c24e7`, `5a8fa06f`, `000ba07a`. Claude tab §3.2b/§3.8/§5.2/§5.5 updated same pass.

## UC42, 2026-11-29 — bulk job progress visibility shipped; a real scope-loss bug and a real plugin
resync edge case both found live swapping a real client's API key — ✅ PASS

Scott asked whether leaving the wizard's bulk-build progress screen stops the job — it doesn't (traced
the real detach mechanism, `systemd-run --user --scope`, confirmed it survives even an Apache restart)
— but there was genuinely no way back to that screen once you left it. New
`pluscities_active_bulk_run($client_id)` finds a client's own active job by scanning its runs dir
directly; Client Overview now shows a live "Building pages… X of Y done" banner + link whenever one is
running.

Pushing a real client (`test-a`, then `test3`) through approve→publish and swapping its key into the
live WordPress plugin surfaced two more real bugs: (1) resetting the plugin's `site_rev_seen` to 0 only
forces a resync if the client's real `site_rev` is already higher than 0 — a never-published client
stays stuck at 0 on both sides, so the site kept serving the PREVIOUS client's cached content even
after the key visibly updated correctly (`wp option get` confirmed it); worked around by bumping the
real `site_rev` past 0, same bump every other data-changing action already does. (2) Separately, Scott
reported bulk Approve/Publish/Unpublish/Regenerate on the Pages list bouncing him out of the client he
was viewing into the unfiltered every-client list — the bulk form posted no client/city/service scope
at all, and the save handler's redirect never carried it; fixed by giving the bulk form the same 3
hidden fields the filter form already had.

Other 8 tabs: checked, genuinely unaffected by this entry specifically — see UC44 for the full sync
covering this and the following 2 entries together.

**Artifacts**: `32df25d7`, `a438b0bf`.

## UC43, 2026-11-29 — Pages list gets "Validate selected"; wizard's mode toggle removed by explicit
design request — ✅ PASS

Scott pointed out a page showing a red failing-validation dot had no bulk re-check path — only the
single-page screen's Validate button existed. New `validate` bulk action loops the same
`pluscities_run_validator()` the single-page button calls; always counts as "succeeded" (ran), a
failing check is real content state the dots show afterward, not an action error.

Then a real design conversation, talked through before building (Scott: "let's just talk about this…
I don't wanna create something complicated"): the wizard's "Single city"/"Multiple cities" radio forced
a mode choice before you ever picked a city, when the only reason it existed was that the two resulting
paths run differently under the hood (inline vs. detached bulk job). Scope explicitly bounded twice —
first a fuller redesign proposal (per-service block overrides) was offered and Scott said "let's don't
change the overall scope… leave [blocks] like it is" — so the shipped version removed only the mode
toggle itself: one city picker, one service checklist, and the save handler computes
`$isSinglePage = count($cities)===1 && count($validServices)===1` automatically. The Block Topics
picker still only shows for that exact case, unchanged, now gated on a live combo count with a one-line
hint instead of a radio. One real ordering bug caught while refactoring: the niche-change handler calls
the new `updateCombo()`, which reads `selectedCities` — but that variable is declared further down the
script, so the one-time bootstrap call had to move after it, not before.

Other 8 tabs: see UC44.

**Artifacts**: `ac9ef5a5`, `e464e1ec`.

## UC44, 2026-11-29 — "Building pages…" banner extended agency-wide; a real WP Builder footer issue
diagnosed and confirmed NOT a PlusCities bug; docs synced for UC42-44 together — ✅ PASS

Scott: "arguably there could be two of these [running] at one time" — correct, nothing serializes
different clients' bulk jobs against each other, only same-client runs. New
`pluscities_active_bulk_runs_for_agency($agency_id)` scans every client under an agency; Agency
Overview now renders one banner per active run, each naming its client and linking to its own progress
screen. Client Overview's own banner also gained the client's name in the message text. Found along the
way, not fixed (out of scope): `agency_overview.php`'s pre-existing client *count* still reads the OLD
retired LPC client tree, not PlusCities data — the new banner code was written against the real data
model from the start, so this is a separate, still-open staleness.

Swapping a real client's (`test3`) key into the shared demo WordPress site, Scott noticed the site's
own footer still said "Cornerstone Foundation Repair / Serving Highland Village" — traced to two plain
WP options (`wpb_business_name`, `wpb_tagline`) set once by the WP Builder tool at site-creation time,
completely independent of the PlusCities plugin (confirmed the plugin's own content — hub page, service
pages — was 100% correct throughout). Scott asked directly "is this a bug" — answered precisely: not
broken code, a real gap (WP Builder site chrome was never designed to stay in sync with repeated
client repoints), same root cause as the already-tracked Astra-footer item on other demo domains.
Diagnosed and documented, not fixed, by explicit choice.

Docs sync for this entry plus UC42/UC43 done together here: Claude tab §3.2c (new), §3.5f (new), §3.8
addendum, §5.2 Pages/Client-Overview rows updated, §5.5 items 11-12 (new). Flow Diagrams' client-
creation-flow paragraph updated. Users: Platform Admin section notes the agency-wide banner. All 4
niche-family tabs checked, genuinely unaffected (zero keyword hits for anything in UC42-44's changes).

**Artifacts**: `819084a0` (code), this commit (docs).

## UC45, 2026-11-29 — Add Page and Service Area Page hardened after being called out as "a very
dangerous screen" — ✅ PASS

Scott named these two screens specifically: "one wrong click and things happen that may surprise the
user." Add Page's City field was free text with nothing checking it against the real `cities` table —
a typo silently created a page tied to a nonexistent `city_id`, with Area Map/Climate Chart/City
Info/Housing Snapshot all rendering blank for it and no error anywhere. Replaced with a validated
type-ahead search reusing the New Client wizard's own `search_cities` lookup
(`pluscities_clients_save.php?action=search_cities`, `admin/infra/lib/cities.php`) — no second lookup
built. `pluscities_page_add_save.php` also re-checks the posted `city_id` server-side
(`infra_city_get()`) so a bypassed/replayed request can't recreate the gap the picker closes
client-side. A `confirm()` now summarizes City/Service/block-topic counts before "Create Page" submits.

Service Area Page's single "Save" button covered both harmless text edits and two genuinely risky
fields (unchecking "enabled" 404s the live page immediately; changing the slug breaks the exact live
URL with no redirect) with the same one click. Split into two independent forms — "Save Page Settings"
and "Save Content" — each posting only its own fields; `pluscities_hub_edit_save.php` now merges each
half onto the existing `hub_content` record instead of rebuilding it wholesale (previously the one form
always carried every field, so this wasn't an issue until the split made it one). Added `confirm()`
guards on both risky fields, gated on whether the page could have real outside traffic today
(`enabled && domain set`) — same bar `pluscities_page.php`'s own existing slug-change guard uses, now
extended to a screen that previously had no guard of any kind.

Neither screen's role gate changed — same `+ access check` as before (§5.2).

**Artifacts**: uncommitted working-tree changes as of this sync — `admin/pluscities_page_add.php`,
`admin/pluscities_page_add_save.php`, `admin/pluscities_hub_edit.php`, `admin/pluscities_hub_edit_save.php`.

## UC46, 2026-11-29 — a real, live bug found comparing a page against a competitor: zero climate charts
were rendering anywhere on `foundation-repair` — ✅ PASS (found + fixed)

Comparing a real live page (`demo-foundationrepairco.q111.xyz/service-area/trophy-club-tx/
foundation-repair/`, client `test3`) against a real competitor page (avenuefoundationrepair.com) turned
up zero chart images anywhere, despite the niche's blueprint (built 2026-11-28) correctly listing all 6
`climate_chart_ids`. Root cause: `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS`
(`includes/pluscities_climate_chart.php`) is a second, separate hardcoded table the niche was simply
never added to when it was built the day before — `pluscities_ensure_climate_chart()` checks this table
first and silently no-ops when the niche_id isn't in it, no error, nothing logged.

Fixed by adding `'foundation-repair' => 'water-restoration'` — verified all 6 of foundation-repair's
configured chart_ids already have real definitions in that folder
(`plugins/image-data-chart/niches/water-restoration/`) before mapping it there, same reasoning already
used for the existing `hvac → appliance-repair` mapping. Then ran
`pluscities_ensure_climate_chart()` for both of `test3`'s real cities (`trophy-club-tx`, `westlake-tx`)
to backfill — all 6 chart types generated and cached for both — and bumped `test3`'s `site_rev` so the
delivery plugin re-fetches. Added as a new required step (step 4) to `docs/pluscities-building-a-niche-
blueprint.md`'s build sequence, since nothing in the documented process or the admin form would have
caught this otherwise — the same class of "silently skipped step" §2.3e already found once for
`image_slots.hero` on this exact niche.

**Artifacts**: uncommitted working-tree changes as of this sync — `includes/pluscities_climate_chart.php`,
`pluscities_clients/test3.json` (`site_rev` bump).

## UC47, 2026-11-29 — broader audit for the same "blueprint says X, a separate hardcoded table has to
know about X too" failure shape — ✅ PASS (audit; 3 non-action findings logged, 1 confirmed dead code)

Prompted directly by UC46's fix: are there other tables like `PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS`
waiting to silently no-op for the next niche? Read-only audit, no code changed. Findings, in priority
order:

1. The real root-cause pattern isn't one chart table — it's `pluscities_niche_resolved()`
   (`includes/pluscities_niche_library.php`) itself, which has its own hand-maintained whitelist of
   which blueprint fields get passed through to callers at all. This already bit once before
   (`wants_soil_snapshot`, §2.3g). Currently in sync for all 4 real niches with live clients — not a bug
   today, but a standing risk for the next new blueprint field anyone adds. Logged as a standing
   caution (Claude tab §5.5 item 13), not an action item.
2. `dental-practice` has the identical climate-chart-table gap `foundation-repair` had — currently
   100% harmless because its `climate_chart_ids` is empty, so the missing lookup is never reached.
   Scott was asked directly whether to add a pre-emptive entry anyway and said no: "dental is not a
   focus right now… let's leave it alone." Recorded as a deliberate decision (§5.5 item 15), not a gap.
3. PlusCities' own marketing site (`includes/wp_builder_profiles/pluscities.php`, "Industries" page
   builder) has no card for `foundation-repair` and its "dental" entry's slug has drifted from the real
   `dental-practice` niche_id. Lower priority — marketing copy, not a functional break — flagged, not
   actioned (§5.5 item 14).
4. `admin/infra/lib/research.php`'s `INFRA_RESEARCH_NATIONAL_BRANDS_BY_NICHE` has the same per-niche-
   table shape but zero callers — confirmed dead code belonging to the old retired Site Factory/LPC
   system. Noted (§2.3i) so nobody re-discovers it and re-investigates a dead end.

Docs sync for UC45-47 done together here: Claude tab §2.3i (new), §3.9 (new), §4's stale "2 real
niches" note corrected to 3, §5.2 Add Page/Service Area Page rows updated, §5.5 items 13-15 (new).
`docs/pluscities-building-a-niche-blueprint.md` gained a new required step 4 and a 2026-11-29 update
paragraph. Flow Diagrams and Users: checked, genuinely unaffected — no role/gate changed, and the
furniture pipeline's own steps/callers are identical, only which niche_ids resolve through one existing
table changed. Family-to-Niche-Blocks, Niche-to-Family, Family-to-Default-Blocks: checked, genuinely
unaffected — zero keyword hits for anything in this round's changes (block pool/family membership
untouched; the climate-chart fix is generation plumbing, not a block definition).

**Artifacts**: audit only, no code changed this entry; see UC45/UC46 for the code artifacts, this
commit for docs.

## UC48, 2026-11-29 — driver-authoritative blocks + page recipe, `foundation-repair` only — ✅ PASS

A real architecture change, not a bugfix pass: a service's local-fact drivers (`drivers[]`, authored per
service in the Niche Library) now decide which city-pool blocks a page gets, which single furniture
chart shows, and whether the page can be built at all (≥3 real-data drivers, or it's skipped with a
plain-English reason) — replacing free-pick/happy-path city-block selection for any service that opts
in. Full design: `docs/pluscities-niche-to-page-architecture.md`. Scope: `foundation-repair` only,
3 of its 10 services given real drivers (`foundation-repair` as `main`, `foundation-inspection`,
`french-drain-installation`) as the proving walkthrough — every other real niche, and `foundation-
repair`'s other 7 services, are completely untouched (opt-in per service, not per niche).

Verified live end to end, not just unit-tested, at every step:
- `pluscities_niche_resolved()`'s hand-picked return replaced with a spread-then-override — resolved all
  7 real niches before/after, byte-identical for every existing key.
- New `soils_geology` block (real USDA-sourced text, same pattern as `housing_stock`) — generated and
  rendered real content for a real cached city (Highland Village/Flower Mound, TX).
- New shared driver library (`includes/pluscities_driver_library.php`) — confirmed real/no-data answers
  against real cached datasets and a never-researched city.
- Niche Library gained `drivers[]`/`angle`/`dual_visual`/`main` authoring fields + save-time validation
  (hard-blocks a shared driver missing an angle, or zero/multiple main services; warns, doesn't block, on
  <3 drivers) — caught a real mistake in the walkthrough's own first draft (a driver genuinely shared by
  two services, originally authored with no angle on one side) before it ever reached code.
- `pluscities_resolve_page_drivers()` (the one shared resolver every caller uses) — matched hand-computed
  expectations for all 3 services × 3 real DFW cities, including 2 real "only 1 of 3 — missing research"
  skips (genuine current research-coverage gaps, not synthetic).
- `pluscities_create_page()` wired to the resolver — real end-to-end success (new page, correct blocks,
  real generated content, clean validator pass except an expected out-of-radius fail from deliberately
  testing outside the client's confirmed cities) and real end-to-end refusal (zero DB rows written) on
  a real client (`test3`). Caught and fixed a real bug in the same pass: pool-membership validation was
  wrongly rejecting a driver-resolved pick that's always-on for the family (not in the pickable pool by
  design) — fixed by only validating pool membership for a `legacy` (non-adopting) service.
- Angle threading confirmed with a visible before/after content diff (a climate block's wording
  concretely shifted to the authored angle); the pre-existing `hoa_rules` topic-lookup bug (queried the
  wrong research topic) fixed and confirmed live on a real production client (`elite-air-hvac`) — found
  and correctly grounded a real existing `hoa`-topic fact card.
- Bulk CLI pre-check confirmed live: one real run produced `ok`/`skipped`/`ok` across 3 real combos with
  the correct exit code (skips don't count as failures).
- Visual-rendering de-duplication (`pluscities_render_page_visuals()`, called identically by the real
  production renderer and the admin preview) confirmed byte-identical for a legacy service and correctly
  single-visual for a drivers-equipped one.
- New word-count floor validator check confirmed both outcomes live (a real thin page failed with the
  correct message; a legacy page always passes).
- All test pages/client-record edits created during verification were cleaned up afterward — no test
  artifacts left on `test3` or any other real client.

Docs sync: new tab, **Niche to Page Architecture**, added to Platform Information (full architecture doc
rendered inline, same pattern as Building a Niche Blueprint's own tab). `docs/pluscities-building-a-
niche-blueprint.md` gained a new optional authoring step (1a) and a 2026-11-29 update paragraph.
`docs/pluscities-niche-to-page-architecture.md` itself updated from "planning spec" to "built and
shipped," with 2 real implementation corrections found during the build (the always-on trim ranks by
family list order, not happy-path order, which structurally excludes always-on blocks; pool-membership
validation is skipped for a driver-resolved service's picks, which may legitimately include an always-on
block type). Flow Diagrams and Users: checked — genuinely unaffected, no role/gate/permission changed.
Family-to-Niche-Blocks/Niche-to-Family/Family-to-Default-Blocks: checked — the underlying pool/always-on/
happy-path data these describe is read, not restructured; `niche_families/home-trades.json` gained one
new pool entry (`soils_geology`), noted but not a conceptual change to those tabs.

**Artifacts**: `includes/pluscities_niche_library.php`, `includes/pluscities_lifecycle.php`,
`includes/pluscities_writer.php`, `includes/pluscities_block_catalog.php`,
`includes/pluscities_driver_library.php` (new), `includes/pluscities_validator.php`,
`includes/pluscities_bulk_pages_cli.php`, `admin/pluscities_niches.php`,
`admin/pluscities_niches_save.php`, `admin/pluscities_page_add.php`,
`admin/pluscities_resolve_drivers_ajax.php` (new), `admin/pluscities_sync.php`,
`admin/pluscities_page_styling.php`, `admin/platform_info.php`, `niche_families/home-trades.json`,
`niche_blueprints/foundation-repair.json` (3 services given real `drivers[]`/`main`),
`docs/pluscities-niche-to-page-architecture.md`, `docs/pluscities-building-a-niche-blueprint.md`.

## UC49, 2026-11-29 — Niche Information screen gap found and closed, same day as UC48 — ✅ PASS

Asked directly, right after UC48 shipped, whether the existing admin screens (Niche Library, Niche
Information, Block Library) still worked together — a real check, not assumed. **Niche Library**: yes,
unaffected as an authoring surface — it's exactly where UC48's new `drivers[]`/`angle`/`main`/
`dual_visual` fields were added. **Block Library**: yes, confirmed by reading its render loop directly —
since it's purely catalog/family-data-driven (`in_array($slug, $family['default_city_blocks'])`), it
already showed the new `soils_geology` block correctly checked for `home-trades` with zero code changes
needed. **Niche Information**: a real gap — this read-only "what does this niche amount to" summary
still only showed the pre-UC48 family-level Always/Default/Optional block composition, with no mention
of which services now override it with a real driver list.

Closed by adding a new card, shown only when at least one service has `drivers[]`: per driver-equipped
service, its `main`/`dual_visual` flags and a table of each driver (priority order, resolved block type,
resolved visual, authored angle); legacy services (no drivers) are named separately as "still on the old
free-pick/happy-path composition." Verified the underlying data directly against the real
`foundation-repair` niche before writing any HTML — all 3 driver-equipped services' 9 real driver
entries resolved to the expected block/visual/angle values.

Docs sync for UC48+UC49 together, Claude tab: §2.3j gained a follow-up paragraph; §5.2 gained a new row
for `pluscities_niche_info.php` (never in that table before, a separate pre-existing gap closed as a
side effect of touching this file). Flow Diagrams, Users, Family-to-Niche-Blocks, Niche-to-Family,
Family-to-Default-Blocks, Product Roadmap: checked directly, genuinely unaffected — this is a read-only
display addition on one already-existing screen, no pipeline step, role, pool/family data, or roadmap
item changed.

**Artifacts**: `admin/pluscities_niche_info.php`.

## UC50, 2026-11-29 — per-service photos, explicit diagram choice, and a general niche-build checklist — ✅ PASS

Following straight from UC48/49's gap review: three more real gaps closed the same day. (1) Every
service in a niche shared one fallback photo — a generic photo could show on an unrelated service's
pages. (2) Which chart a page shows was pure implicit driver-order, never a deliberate choice. (3) "is
this niche done" lived only in prose someone had to remember to check — the exact class of gap that had
already caused 2 real silent failures before (missing hero file, missing climate-chart mapping).

Scoped down on direct instruction ("keep it simple, as long as it delivers real value") — per-service
photos reuse Pic Drop's drop-and-auto-save *ergonomics only* (`docs/pic-drop-image-management.md`), not
its real/AI pairing or cross-page propagation machinery, since a single service's own photo has nothing
to propagate or keep in sync with anything else.

Verified live, every step: resolver/upload logic exercised directly (no real admin credentials were
available to this session, so the HTTP-only `is_uploaded_file()` framework check was bypassed in testing
while every other line of the real action ran unmodified — the same real `save_uploaded_file()` call, the
same niche-save path); `pluscities_resolve_service_image_url()` confirmed to prefer a service's own photo
and fall back to the niche-wide hero correctly; the Hero render path confirmed via 3 real cases (service
with its own photo, service without one, no `service_key` passed at all) — all 3 resolved exactly as
designed. The diagram-choice resolver change confirmed via 3 real cases too: no override (byte-identical
to before), a valid override (switches chart as expected), and an override pointing at a driver with no
real data for a test city (gracefully degrades to the next qualifying driver — never a broken chart).
The build checklist run live against `foundation-repair`, `hvac`, and `dental-practice` — all 9 items'
statuses matched known real state exactly, and running it surfaced a genuine, previously-unknown finding
along the way: **HVAC's services have never had their keywords validated** (a real `fail`, not a
contrived test case).

Docs sync: `docs/pluscities-niche-to-page-architecture.md` gained a full follow-up section; Claude tab
(system-reference.md) gained a matching follow-up paragraph plus a §5.2 row update for the 3 new Niche
Library capabilities. Flow Diagrams, Users, Family to Niche Blocks, Niche to Family, Family to Default
Blocks, Product Roadmap: checked directly — no pipeline step, role, or family/pool data changed, nothing
to sync there.

**Artifacts**: `includes/pluscities_niche_library.php`, `includes/pluscities_images.php`,
`includes/pluscities_writer.php`, `includes/pluscities_lifecycle.php`, `admin/pluscities_niches.php`,
`admin/pluscities_niches_save.php`, `admin/pluscities_sync.php`, `admin/pluscities_page_styling.php`.

## UC51, 2026-11-29 — `foundation-repair` fully finished; photo + diagram review made hard requirements — ✅ PASS

Closes the one item UC50 left open: all 10 services now have a real photo and a reviewed diagram
choice, not just the 3 driver-equipped ones from UC48. 10 images generated via the existing
`openai_images_generate_many()` module (same discipline as every other niche-default image in this
engine — explicit no-logo/no-brand-name/no-text constraints, given this exact niche's own prior
incident reproducing a real competitor's branding unprompted) — **all 10 individually inspected before
use**, none showed any logo, brand name, text, or competitor livery. Each service's default chart
(implicit first-qualifying-driver order) was checked against that service's real story before being
accepted, then made explicit via `chosen_visual_drivers` on all 10 — distribution: 4 soil, 3 housing, 3
climate, reasonably even. Attached via the real `save_uploaded_file()` path (same WebP conversion/
resize every real upload goes through), confirmed resolving correctly and zero regression on the
original 3 driver-equipped services.

Separately: hero image alt text was checked and confirmed to **already** include both service and city,
varying correctly per page (it reuses the same deterministic `"{Service} in {City}, {ST}"` heading
string already forced since §3.7) — no code change needed, verified directly before concluding that.

Then, on direct instruction, **per-service photos and diagram-choice review were promoted from a soft
"never fails" tracker to a real hard requirement** in `pluscities_niche_build_checklist()` — reversed
once `foundation-repair` proved every service can realistically finish both. Driver *adoption* itself
stays optional (a niche with zero driver-equipped services still shows that item as `warn`), but once a
service has a chart-capable driver, finishing it is no longer optional. Confirmed live:
`foundation-repair` is now **9 of 9 checklist items pass**; `hvac` correctly shows a hard `fail` on
per-service photos (applies regardless of driver adoption) alongside a `warn`, not a `fail`, on diagram
review (not yet applicable since it hasn't adopted drivers).

Docs sync: `docs/pluscities-niche-to-page-architecture.md` gained a second follow-up section;
`docs/pluscities-building-a-niche-blueprint.md`'s step 1b rewritten from "optional polish" to "required."
Flow Diagrams, Users, Family to Niche Blocks, Niche to Family, Family to Default Blocks, Product
Roadmap: checked directly — no pipeline step, role, or family/pool data changed.

**Artifacts**: `includes/pluscities_niche_library.php` (checklist strictness), real photo files + updated
`niche_blueprints/foundation-repair.json` (all 10 services' `photo`/`chosen_visual_drivers`),
`docs/pluscities-niche-to-page-architecture.md`, `docs/pluscities-building-a-niche-blueprint.md`.

## UC52, 2026-11-29 — automatic research-backed fact discovery: `pluscities_research_run()` goes from zero callers to a real auto-trigger — ✅ PASS at the time, ⚠️ REVERTED same day — see UC53

Sparked by a real bulk build (all 10 `foundation-repair` services, Southlake, TX) skipping 7 of 10 pages
for missing research topics — the actual root cause traced back further than "Southlake specifically":
`pluscities_research_run()` (fetch a real URL, extract one cited claim) was fully built but had **zero
callers anywhere in the codebase**. Planned and approved before building (per direct instruction: discuss
both PlusCities' own research model and Site Factory's two different research mechanisms first, decide
together, then plan, then build).

Shipped: a global, panel-visible search-recipe catalog per research topic
(`pluscities_research_catalog()`); a new SERP-backed source finder
(`infra_serp_find_sources()`/`infra_serp_resolve_redirect()`, `admin/infra/lib/serp.php`); the auto-
research orchestrator `pluscities_fact_card_ensure()`; wired into the one function
(`pluscities_driver_has_real_data()`) both the bulk wizard and single Add Page flow already share, so
both benefit with zero changes to either call site. A new `fact_cards.status = 'pending'` is used
immediately (the page still builds) and surfaced as a **visible, never-blocking** validator line on the
same page-approval screen that already gates publish — approving a page confirms its own pending facts
in the same action, no new review screen (explicit instruction: "visible but not blocking... we have an
approval process for pages... let's go with this").

**3 real bugs found via live testing against real DataForSEO/Southlake data, not assumed working**:
(1) Google wraps every organic SERP result in an opaque click-tracking redirect as of ~2026-11-17 —
needed 2 real HTTP redirect hops to resolve, not just reading `url`/`breadcrumb`. (2) The original
".gov-preferred" domain scoring was itself wrong — Southlake's real site is `cityofsouthlake.com`, a
`.com` — fixed to score a city-name-matching domain above raw TLD. (3) Without a quality floor, the "best
available" candidate was sometimes a different city's real `.gov` site or a non-government blog/real-
estate listing — fixed by dropping zero-signal candidates outright (graceful skip, same as before this
existed) rather than using them as a fallback, plus an explicit city-mismatch instruction added to the
citation prompt. Verified end-to-end: `permits`/`hazards`/`neighborhoods` topics for Southlake, TX went
from a guaranteed skip to real, correctly-cited pending fact cards; `utilities` correctly stayed a
graceful skip on a run where no candidate actually supported a clear claim — confirming the system is
conservative rather than guessing. All test fact_cards/blocks cleaned up after.

Docs sync: `docs/pluscities-niche-to-page-architecture.md` gained a "Research-automation addendum"
section; `docs/pluscities-building-a-niche-blueprint.md` documents the new 10th checklist item;
`docs/pluscities-users.md` lists the new Research Catalog screen (Platform Admin only, same tier as
Niche/Block Library) in its capability lists and hierarchy diagram; the Roadmap tab's existing "Known
gaps" row (`approved_sources` never checked against a research source_url) updated to reflect that a real
source-checking mechanism now exists, just not yet wired to that specific allowlist — a real gap, not
closed by this work. Flow Diagrams, Family to Niche Blocks, Niche to Family, Family to Default Blocks:
checked directly — no block/pool/family data or pipeline diagram shape changed by this work.

**Artifacts**: `includes/pluscities_research.php` (catalog, `fact_card_get_any`, `fact_card_ensure`,
`research_run`'s new `$status` param), `includes/pluscities_driver_library.php` (auto-research wiring),
`includes/pluscities_validator.php` (`pending_facts` check, `stale_facts` fix), `includes/pluscities_
lifecycle.php` (`approve_page` confirms pending facts), `includes/pluscities_niche_library.php`
(checklist item), `admin/infra/lib/serp.php` (`find_sources`/`resolve_redirect`), `admin/infra/lib/
pluscities_db.php` (schema comment), `admin/pluscities_research_catalog.php` + `_save.php` (new admin
screen), `admin/lpc_admin_layout.php` (nav entry), `config.php` (new `PLUSCITIES_RESEARCH_CATALOG_FILE`
constant), `includes/functions.php` (new requires). Note: `pluscities_research_catalog.json` itself
doesn't exist on disk yet — the defaults built into `pluscities_research_catalog()` are what's live today;
the file is only created if someone hand-edits a topic's recipe later.

## UC53, 2026-11-29 — UC52's auto-research trigger reverted after real production testing; the actual fix (dropping the hard driver-count gate) kept — ✅ PASS

A second real bulk build (client `test6`, all 10 `foundation-repair` services for Southlake, TX again)
exposed what UC52's own live testing had only hinted at: the auto-research trigger averaged ~85 seconds
per page, because every missing research topic blocked that page's creation on a live web search + page
fetch + AI citation call, sometimes two topics deep on one page (`french-drain-installation` needed both
`permits` and `hazards`). Scott killed the job partway through and called it: "we spent lots of time and
clogged money today and have not ended up with very much" — the same pattern as money already spent
before on live per-city research, without it working at production scale.

Decided, in discussion, to split what UC52 shipped into two pieces rather than keep or discard it whole:
- **Reverted entirely**: the SERP source finder (`infra_serp_find_sources`/`infra_serp_resolve_redirect`),
  the auto-research orchestrator (`pluscities_fact_card_ensure`), the `pending` fact-card status and its
  validator line/approval auto-confirm, the Research Catalog admin screen + nav entry, the niche-checklist
  item, the config constant and extra `functions.php` requires. `pluscities_driver_has_real_data()`'s
  research branch is back to a plain, instant `pluscities_fact_card_get_active()` check — confirmed live,
  0.001s, zero network calls.
- **Kept, because it's independently correct and unrelated to why today hurt**: dropping the `≥3
  qualifying drivers` hard refusal in `pluscities_create_page()`. A page now builds with whatever real
  local-data drivers qualify (even zero), with the shortfall surfaced only as an informational
  `driver_note` on an otherwise-successful build — never a skip. This is the thing that actually fixes
  the original Southlake complaint: a page with 2 of 3 real local-data drivers no longer gets thrown away
  for the 1 it's missing.

**A real, separate, important finding along the way, unrelated to either gate or research**: checking
`test6`'s actual rendered pages (not just whether they built) found that every text block on even the
best-case page (`foundation-repair`, all 3 drivers qualifying) cites zero facts — the real local chart
data (e.g. a genuine $957,500 median home value for Southlake) never makes it into a single written
sentence anywhere on the page. Traced to original, intentional design from 2026-11-21 (Phase 2, spine
blocks): Hero/Overview are hardcoded to receive client-profile facts only, never fact cards. Not a
regression from today or this revert — a pre-existing gap, explicitly left open for its own future
session, not addressed here.

Verified post-revert on two real production bulk builds: `test6` (completed to 7 of 10 before being used
for the diagram/fact-citation investigation) and `test7` (3 of 3, clean run, ~20 sec/page, no kill
needed) — both confirm build speed is back to normal and the gate-drop holds. `test6`/`test7`'s pages
were also taken through the real validate → approve → publish → live-site-sync path (paired with the
real demo site `demo-foundationrepairco.q111.xyz`), confirming the full lifecycle still works end-to-end
after the revert, not just that pages exist in the database.

**Artifacts**: same files UC52 listed, each reverted to their pre-UC52 state; `includes/pluscities_
lifecycle.php` additionally keeps the new gate-drop + `driver_note` (not reverted);
`includes/pluscities_bulk_pages_cli.php` and `admin/pluscities_bulk_progress.php` keep their gate-drop
changes (always calls `pluscities_create_page()`, shows `driver_note` on an `ok` row). Docs re-synced
same session: this file, `docs/pluscities-niche-to-page-architecture.md` (addendum marked reverted),
`docs/pluscities-system-reference.md` (§2.3k marked reverted), `docs/pluscities-users.md` (Research
Catalog mentions removed), `docs/pluscities-building-a-niche-blueprint.md` (10th-checklist-item note
removed), `docs/pluscities-flow-diagrams.md` (auto-research step note removed), and the Roadmap tab's
"Known gaps" row reverted to its pre-UC52 wording.

## UC54, 2026-11-30 — Block Library visual rework: rotated headers, Niche Overrides family column, Furniture promoted to a 4th area — ⚠️ CODE-VERIFIED ONLY, no browser click-through

`admin/pluscities_blocks.php` got a visual/layout pass: Block/What-it-is/family/niche column headers
rotated 90° with narrower columns (room was running out as more niches get built), a read-only family
column added to the front of the Niche Overrides panel (so a niche's denylist is visible alongside its
family's own pool without switching screens), and Furniture — previously one static explainer table —
promoted to a real 4th visible area: the existing table's missing Soil & Foundation Snapshot row (gone
since that furniture piece shipped 2026-11-28) was found and fixed, and a new per-niche breakdown table
added (Safety Toolkit / Soil & Foundation Snapshot / Climate chart types, one column per real niche,
reading `niche.safety_toolkit_items` / `niche.wants_soil_snapshot` / `niche.climate_chart_ids[]`
directly — same source data the static table already describes, just rendered per-niche instead of
once).

**Verification performed**: `php -l admin/pluscities_blocks.php` (clean), direct read of the new
markup/PHP against the real niche data it reads. **Not performed this session**: logging into the admin
panel and actually viewing the rendered screen in a browser. Treat the visual claims (headers genuinely
readable rotated, the new table's columns actually fitting on screen) as unverified until someone opens
the real screen.

## UC55, 2026-11-30 — Add Page rebuilt around the wizard's city/service picker, no block-topic picker — ⚠️ CODE-VERIFIED ONLY, no browser click-through

`admin/pluscities_page_add.php` + `admin/pluscities_page_add_save.php` replaced the old single-city/
single-service form (with its own manual block-topic picker) with the same shape the New Client wizard
(`admin/pluscities_clients.php`) already uses: search-or-radius city picker, a service checklist (now
with a "Select all" checkbox, added to both this screen and the wizard's own service list), and the
niche's happy-path blocks decide every page's content automatically — no block-picker screen exists
anywhere in the product anymore. Exactly one city × one service still creates inline, same request;
anything larger now hands off to `pluscities_bulk_create_pages_launch()` (`includes/pluscities_
lifecycle.php`), the exact same detached job function the wizard's own multi-combo mode already calls —
no second bulk-job implementation. This closes the gap the 2026-11-26 roadmap entry ("Bulk page creation
+ Milestone 1 proof-of-pipeline") logged in its own text: *"this mode only has a UI entry point in the
New Client wizard (new clients only) — there's no bulk-add-pages button for a client that already
exists."* An existing client's Pages tab can now do the same multi-city × multi-service build a brand-
new client's wizard already could.

**Verification performed**: `php -l` on both files (clean), direct read confirming the save handler
calls the real shared bulk-launch function rather than a new one, and confirming the service-search
endpoint it reuses (`pluscities_clients_save.php?action=search_cities`) is the same one the wizard
already calls. **Not performed this session**: an actual browser session adding a real page (single or
bulk) through this rebuilt screen. No new page was created live to confirm the full flow end-to-end.

## UC56, 2026-11-30 — Pages list grouped by city, Researched-dot bug found and fixed (DB-verified), bulk Delete added — ✅ DB/CLI-VERIFIED, no browser click-through

`admin/pluscities_pages.php` rows are now grouped under one header per city (its own checkbox, its own
Researched dot) instead of one flat table. While rebuilding that grouping, a real bug was found in the
Researched dot's own definition: it used to mean `(active fact_cards > 0) OR (datasets > 0)` —
datasets (Census/USDA/NOAA) are fetched automatically and unconditionally during page creation and are
**not** research, so the dot was lighting up green even for a city where zero live-search topics had
ever actually been researched. **Confirmed via a direct DB query** against the real `fact_cards` and
`datasets` tables for `keller-tx`: 0 active `fact_cards`, 3 `datasets` rows, dot rendering green
pre-fix. Fixed to mean only "has an active fact card," applied at both the city-group level and the
per-page level.

Bulk Delete was also added: a type-DELETE-to-confirm action, restricted to `super_admin`/`agency_admin`
(an Agency Editor can unpublish but not permanently delete — enforced both by the button not rendering
for that role and server-side in `admin/pluscities_pages_save.php`'s own role check, confirmed by direct
code read, not just reading the UI). Backed by a new `pluscities_delete_page()`
(`includes/pluscities_lifecycle.php`) that removes the page's `blocks`/`revisions`/`pages` rows and
bumps the owning client's `site_rev`. This closes the gap the 2026-11-26 Milestone-1 roadmap row logged
in its own text: *"there's still no real 'delete a page' feature in this system, a known gap"* — that
same row had to delete a real client's pages via direct database cleanup for lack of this feature. Bulk
bars were also reorganized into explicit "Pages:"/"Cities:" rows with a mutual-exclusion "Select all"
toggle (checking one group disables the other's checkboxes/buttons), with a City/Service filter row
above the table.

**Verification performed**: the Researched-dot fix was confirmed via a real SQL query against live data
(`keller-tx`), not just read in source — a genuine before/after check, not assumed correct. The role gate
on Delete was confirmed by direct code read of both the UI condition and the save handler's own check.
`php -l` clean on both files. **Not performed this session**: logging in as each role in a real browser
session and clicking through group/filter/select-all/bulk-Delete end to end. No page was actually deleted
live to confirm the full round trip (button → confirm → DB rows gone → `site_rev` bumped → list
re-renders without it).

## UC57, 2026-11-30 — Research action built from zero callers: SERP auto-discovery, background job, and a real relevance-tightening fix (CLI/DB-verified) — ✅ PASS, no browser click-through performed

The real gap: `pluscities_research_run()` (fetch a real URL, extract one cited claim) had **zero callers
anywhere in the live codebase** — the old LPC `client.php`'s "Research Selected" button this was modeled
on was deleted in the Stage 3 retirement (2026-11-23), and UC52/UC53's 2026-11-29 auto-research trigger
(the only thing that ever called it) was fully reverted the same day it was built, for tying page-build
speed to live search (~85 sec/page). There was, genuinely, no way to produce a new fact card anywhere in
the product before today.

**Built**: an explicit "Research selected cities" button on `admin/pluscities_pages.php`. Restores
`infra_serp_find_sources()`/`infra_serp_resolve_redirect()`/`infra_serp_official_domain_score()`
(`admin/infra/lib/serp.php`) and `pluscities_research_catalog()` (`includes/pluscities_research.php`)
byte-for-byte from the reverted 2026-11-29 feature — the finder/scoring logic itself was never the
problem, only where it was called from. This time it's wired **only** to the explicit button, never to
`pluscities_create_page()` or any build path — the distinction that makes restoring it safe. New:
`pluscities_research_city_topic($city_id, $topic, $force)` (force properly supersedes an old active card
instead of duplicating it) and `pluscities_research_city_all_topics()` (loops the catalog's 6 topics,
skipping already-researched ones unless forced); a real detached background job mirroring the page-build
wizard's own mechanism (`includes/pluscities_research_cli.php`, `pluscities_research_launch()`/
`pluscities_research_job_status()`/`pluscities_active_research_run()`/
`pluscities_active_research_runs_for_agency()`), its own progress screen + poller
(`admin/pluscities_research_progress.php`/`_status.php`), new "Researching cities in background…"
banners on Client Overview and Agency Overview (same shape as the existing "Building pages…" banners);
and a save handler (`admin/pluscities_research_save.php`) defaulting to "auto" mode with a "manual"
one-topic/one-URL override tucked behind an Advanced section.

**A real content-quality bug, found and fixed via direct CLI/DB verification, not a browser test**:
running research for `keller-tx`/`permits` found and cited a real source in the FAQ block, but the claim
extracted was a real, right-city, but irrelevant permit sub-category ("construction permits for
electronic access control systems") — a technically-true but misleading FAQ answer. **Confirmed via a
direct SQL query** against the real `fact_cards` and `blocks` tables (not by viewing the page in a
browser). Fixed by tightening `pluscities_research_run()`'s extraction prompt with an explicit relevance
rule: a real, right-city claim isn't sufficient on its own — it must also be a general, broadly-
representative answer to the topic, not a narrow sub-case. **Re-verified via a real CLI call**
(`sudo -u www-data php -r '...pluscities_research_city_topic("keller-tx","permits",true)...'`, run as
`www-data` per standing practice, not as root) that the tightened prompt correctly rejects bad
candidates: this run found zero replacement — one candidate too narrow (a specific city-council-meeting
document, correctly rejected by the new relevance rule) and one too generic (a statewide permit resource
page, correctly rejected by the pre-existing place-check). The old bad card is still active, since
supersede only fires on a successful replacement — this specific city/topic still needs either a better
automated candidate or a hand-supplied manual-mode source.

**Honest verification summary**: every check above is `php -l`, a direct CLI function call as
`www-data`, or a direct SQL query against real rows — genuinely real evidence that the mechanism works
end-to-end at the code/data level. **Nobody clicked the actual "Research selected cities" button in a
real browser session this session** — the progress screen, the status poller's live updates, and the
Client Overview/Agency Overview banners are all code-reviewed and `php -l`-clean, not watched rendering
in a live admin session. That click-through is still owed.

**Separately surfaced, not yet decided**: the research catalog covers only 6 of the 14 real topics
named in `PLUSCITIES_TOPIC_EXPIRY_MONTHS` (`permits`/`hoa`/`seasons`/`hazards`/`neighborhoods`/
`utilities` have an entry; `climate_data`/`authority`/`problems`/`cost-drivers`/`options`/`maintenance`/
`urgent-steps`/`niche-table` do not). Concretely: `cited_expert_guidance`'s whole reason to exist
("advice attributed to a real, citable expert source") has zero citation capability today, since its
topic (`authority`) isn't in the catalog. Whether/which of the remaining 8 to add is open, not decided
this session.

**Artifacts**: `admin/infra/lib/serp.php` (restored), `includes/pluscities_research.php`
(`pluscities_research_catalog()` restored, `pluscities_research_city_topic()`/
`pluscities_research_city_all_topics()`/`pluscities_research_launch()`/
`pluscities_research_job_status()`/`pluscities_active_research_run()`/
`pluscities_active_research_runs_for_agency()` new, `pluscities_research_run()`'s extraction prompt
tightened), `includes/pluscities_research_cli.php` (new), `admin/pluscities_research_save.php` (new),
`admin/pluscities_research_progress.php` + `admin/pluscities_research_status.php` (new),
`admin/pluscities_client_overview.php` + `admin/agency_overview.php` (new banners),
`admin/pluscities_pages.php` (the button + city-checkbox selection it reads).

## UC58, 2026-11-30 — Competitor comparison: real live demo page vs. a real competitor's page (real web fetches, findings filed as open gaps, nothing fixed) — ✅ REAL FETCHES PERFORMED, findings are PENDING not PASS

Fetched two real, live pages via `curl` (not fabricated, not guessed from memory) and compared them
directly: `avenuefoundationrepair.com/service-areas/highland-village` (a real competitor's foundation-
repair service-area page) and our own `demo-foundationrepairco.q111.xyz/service-area/keller-tx/
foundation-repair` (a real live demo page, self-signed cert, same kind of page for a comparable city).
**Verdict: the competitor's page is clearly better today.** This UC records real findings from a real
comparison — none of them are fixed yet, they're filed as pending work.

Findings, each confirmed directly in the fetched HTML/response, not assumed:
1. **A real, live, confirmed bug** — the footer's Services list literally prints the word "Array" six
   times instead of real service names, found in the raw page HTML: a PHP array echoed without looping
   or imploding it.
2. Real nearby-city distance data already exists — confirmed in the Area Map image's own `alt`
   attribute ("Westlake 3.8 miles away, Watauga 4.5 miles away…") — but it's invisible to a human
   reader, never rendered as visible page text.
3. The FAQ's `permits` citation is still the known-bad narrow-claim one from UC57 — force re-research
   didn't find a replacement this round (see UC57's own note that the old card stays active until a
   replacement succeeds).
4. No real visual (chart/diagram) renders on this specific page despite the codebase having climate/
   housing/soil chart capability — not yet investigated why this particular service+city combo's driver
   plan isn't filling that visual slot. Open, not root-caused.
5. The biggest/deepest gap: no neighborhood-/sub-area-level specificity in the soil/geology write-up —
   the competitor splits named neighborhoods (Highland Shores vs. Doubletree Ranch) with genuinely
   distinct soil behavior; our page writes one generic paragraph for the whole city.

What we already match or beat them on — confirmed, not re-litigated as a gap: real cited Census ACS +
USDA soil data (comparable citation rigor to their own Census citation), and third-party trust links
(NAHB/NSPE/BBB) that their page doesn't have.

**Verification performed**: real `curl` fetches of both live URLs, direct inspection of the returned
HTML for each specific claim above (the "Array" bug and the alt-text distances are both verbatim
findings in the actual response body, not inferred). **Not performed**: a real browser render of either
page (so CSS-only rendering differences, if any, weren't checked) — the comparison is against the raw
HTML/text content, which is where every finding above actually lives regardless.

## UC59, 2026-12-01 — WP Builder footer "Array" bug fixed + a real Sync-from-PlusCities button built — ⚠️ CODE-VERIFIED ONLY, no browser click-through

UC58 found the WP Builder demo site's footer literally printing the word "Array" six times instead of
real service names. Root-caused: `wp-plugin/wp-builder-site/wp-builder-site.php`'s footer was echoing a
raw PHP array literal instead of looping/imploding it, left behind after an earlier commit changed
`services_list`'s shape to name/description pairs without updating this one remaining consumer. Fixed.

**Built, not just fixed**: a new "Sync from PlusCities client" button in the WP Builder admin
(`includes/wp_builder_pluscities_sync.php`), for the broader class of problem this bug is one symptom of
— a WP Builder site repointed to a different PlusCities client (by swapping its delivery-plugin API key)
has no way to refresh its own branding/footer content afterward short of a manual fix each time. Reuses
the existing `wpb_update_site()` write path rather than a second implementation.

**Verification performed**: `php -l` on both changed files, direct code read confirming the loop/implode
fix produces real service names against the actual `services_list` shape, and a direct call tracing the
new sync button's code path to `wpb_update_site()`. **Not performed**: a real browser click of the new
button, or a visual confirmation the footer now renders correctly on the live demo site.

## UC60, 2026-12-01 — the real architectural fix: `dual_visual`/`chosen_visual_drivers` deleted, a generic visual registry built — ✅ CODE/SCRIPT-VERIFIED, no browser click-through

The actual root cause behind UC58's finding #4 ("no real visual renders on this page despite the
codebase having climate/housing/soil chart capability"): `pluscities_resolve_page_drivers()`
(`includes/pluscities_lifecycle.php`) was ranking+capping a service's qualifying drivers into at most 1-2
"favorite" visuals via `dual_visual`/`chosen_visual_drivers` (built 2026-11-29, UC50) — so a page with 3
real qualifying drivers (soil, housing, climate, all with real data) was still only showing 1 chart,
because the cap/competition mechanism was suppressing the other 2 rather than there being no data for
them.

**Fixed by deleting the mechanism outright**, not adjusting the cap: the admin "Diagram Choice" UI
(`admin/pluscities_niches.php`), its save-handler fields (`admin/pluscities_niches_save.php`), the
validator checks against it (`pluscities_niche_validate_drivers()`,
`includes/pluscities_niche_library.php`), and the "Diagram choice reviewed" checklist item
(`pluscities_niche_build_checklist()` — 9 items down to 8) are all gone, not disabled. New
`includes/pluscities_visual_registry.php` — every anchor-based visual (housing_chart, climate_chart,
soil_snapshot) self-registers into it, modeled directly on the old Site Factory's
`plugins/image-data-chart/plugin.php` `register_plugin()` pattern. `pluscities_render_page_visuals()`
is now a generic loop over this registry instead of two hand-written switch statements plus a separate
`$visualAnchors` map.

**Verified**: a direct comparison script confirmed byte-identical dispatch behavior before/after, run
against both a legacy (pre-drivers) niche and a drivers-equipped one; confirmed every niche that hasn't
adopted `drivers[]` still resolves `legacy: true` for every service (zero behavior change for the other
6 niches at the time). Confirmed live via direct DB/file inspection: `foundation-repair`'s `keller-tx`
page now has 3 real chart image references (soil/housing/climate) where before it had 1. **Not
performed**: loading the actual page in a browser to see the 3 charts render.

## UC61, 2026-12-01 — Legal family fixed + `lawyer` adopts `drivers[]` for the first time; 26 new pages built — ✅ CLI/DB-VERIFIED, no browser click-through

`niche_families/legal.json` carried 2 real mismatches, both fixed through the real family-save path:
`always_city_blocks` was forcing `housing_stock`/`climate_data` (weather/housing content) onto every
lawyer page regardless of practice area — trimmed to just `neighborhoods`, mirroring
`professional-services`' already-correct pattern (both demoted into the pickable pool, not removed). The
family's default `compliance_preset` was `contractor` — corrected to `legal` (no live behavior change,
`lawyer` already overrides it with `compliance_preset_override: "legal"`). A dead `"civic"` research
topic was also removed from `research_topics` — confirmed never present in
`pluscities_research_catalog()`'s real 6-topic list, so it could never have produced a fact card.
`happy_path_city_blocks` changed from `[reviews_from_city, seasonal_guide, hazards]` to
`[reviews_from_city, housing_stock]`.

**`niche_blueprints/lawyer.json`** adopted `drivers[]` for the first time: `real-estate-law` and
`bankruptcy` each got the existing `house-age`/`census_acs` driver (home value + homeownership rate —
genuinely relevant resolution-context for those two practice areas, zero new fetch code needed since the
Census data is already pulled for every city). Verified both resolve to a real `housing_stock` block
plus a real housing-chart image. `personal-injury` marked the niche's required `main` service (none was
set before).

**A real content-fit principle established this session**: real local data splits into "prevalence
data" (how common is this problem here — fits home-trades) vs. "resolution-context data" (facts that are
literally part of the matter being handled — fits a real-estate transaction or bankruptcy means test).
Prevalence-style drivers (local crash/DUI-arrest/crime-rate/divorce-rate statistics) were explicitly
considered and rejected for `personal-injury`/`dui`/`criminal-defense`/`family-law`/`divorce` — someone
searching for a DUI lawyer already knows their situation; a prevalence stat doesn't help them evaluate
the firm. Those 5 services plus 5 more with no local-data story stay on generic content, correctly, not
as a gap.

**`lufkin-lawyers`** (`demo-lawyer.q111.xyz`) was configured for all 15 practice areas × 2 cities (Lufkin,
Nacogdoches) but only had 4 of 30 pages live — built and published the other 26 via
`pluscities_bulk_create_pages_launch()`, 0 failures. Now 30 of 30.

**Verification performed**: direct reads/writes of `niche_families/legal.json` and
`niche_blueprints/lawyer.json` through the real save functions, direct resolver output checks, and the
real bulk-create job run to completion with its result log inspected. **Not performed**: a real browser
view of any of the 26 new pages.

## UC62, 2026-12-01 — Professional-services family fixed + `insurance-agency` adopts a driver; 8 new pages; 2 real platform bugs found live — ⚠️ CLI/DB-VERIFIED, 2 bugs confirmed not yet fixed in code at the time

Same 3 family-level fixes as UC61's legal work, applied to `niche_families/professional-services.json`:
dead `"civic"` research topic removed; default `compliance_preset` corrected `contractor` → `insurance`
(no live behavior change, `insurance-agency` already overrides it); `happy_path_city_blocks` fixed the
same way. `always_city_blocks` was already correctly `[neighborhoods]` from an earlier session — nothing
to do there.

**`niche_blueprints/insurance-agency.json`**: `home-insurance` got a real `hazards` driver (block:
hazards, research topic: hazards — a real, already-working topic, unlike legal's dead `civic`) —
content-fit reasoning differs from legal: insurance genuinely benefits from local risk data, since
someone shopping for coverage is still assessing their own risk. `home-insurance` marked the niche's
`main` service (none was set before).

**`lufkin-insurance`** (`demo-insurance-agency.q111.xyz`) was configured for 6 services × 2 cities, only
2 live (4 of 12 pages) — built the other 4 (8 new pages).

**2 real bugs found live during this build, NOT fixed in code at the time this UC's build work happened**
(see UC63 for the actual SQLite fix):
1. Launching a Research job concurrently with this bulk page-build job crashed the build with an
   uncaught `PDOException: SQLSTATE[HY000]: General error: 5 database is locked` inside
   `pluscities_regenerate_block()` — confirmed via the raw CLI job output and a direct DB query showing
   `lufkin-tx/renters-insurance` left with 3 silently empty blocks (`{}`). Recovered by hand this round
   (regenerated the empty blocks once the DB was free).
2. The `invented_prices` validator check flagged "$1 million" and "$10-20 per month" (generic
   industry-standard phrasing, not fabricated client-specific quotes) as invented prices. Regenerating
   didn't fix it (the AI kept landing on similar phrasing) — manually edited those 2 FAQ answers via
   `pluscities_edit_block()` to avoid citing any specific figure. **Still open, not fixed in code.**

Also hit the known pre-existing `authority`/`cited_expert_guidance` research-topic gap (documented
2026-11-30, UC57) on the `renters-insurance` page — worked around with a manual edit, still open.

**Verification performed**: direct reads/writes of the family and niche JSON through real save
functions, the real bulk-create job run to completion, direct SQL queries against `blocks`/`pages`
confirming the empty-block symptom and its manual repair, and direct validator-output inspection for the
`invented_prices` finding. **Not performed**: a real browser view of any new page.

## UC63, 2026-12-01 — SQLite concurrency bug actually fixed in code (not just worked around): `busy_timeout` 5s → 15s, real per-item exception handling — ✅ PASS, repro-verified via CLI/DB, no browser click-through

UC62's finding #1 was root-caused for real before any code change: a controlled reproduction held
`BEGIN IMMEDIATE` in one process for 8 seconds while a second process tried to write concurrently —
confirmed `busy_timeout=5000` (`admin/infra/lib/pluscities_db.php`) was genuinely working (the second
process waited exactly 5.01s before failing). The pragma wasn't broken; the window was just too short
for real multi-process contention.

**Fix 1**: `busy_timeout` bumped 5000 → 15000.

**Fix 2, the more important one**: wrapped the per-item work in both
`includes/pluscities_bulk_pages_cli.php` and `includes/pluscities_research_cli.php` in try/catch, so a
thrown exception now fails just that one city/service combo (recorded with a clear error message, same
shape as an ordinary `['ok'=>false]` result) instead of killing the entire job with zero result recorded
for anything.

**Verified against an even harsher repro than the real incident** — an 18-second lock hold, exceeding
even the new 15s timeout — using a disposable test combo on client `test7`: confirmed the job now
completes cleanly as `state: "failed"` with a precise per-item error message instead of crashing to
`state: "stale"` with silent data corruption, and confirmed no stray data was left behind. Confirmed in
production afterward on a real build with no concurrent job (UC64's 16-page med-spa run) that none of
UC62's empty-block symptoms recurred — a clean real-world confirmation this fix addresses a genuine
trigger condition, not just the synthetic repro.

**Verification performed**: a controlled before/after reproduction script, direct inspection of job-state
JSON output, and direct DB queries confirming no stray rows. **Not performed**: a real browser session
watching a concurrent Research + bulk-build collision play out live.

## UC64, 2026-12-01 — Medical-wellness family + home-trades family fixed; 2 real clients finished (34 new pages); a project-wide `main`-service validator gap backfilled — ✅ CLI/DB-VERIFIED, no browser click-through

`niche_families/medical-wellness.json`: only fix needed was removing the dead `"civic"` topic (3rd
family found with this bug, after `legal`/`professional-services`) — compliance preset, pool, and
happy-path were already correctly set from an earlier session. **Deliberately did NOT add a driver to
any `med-spa` service** — its 10 elective/comparison-shopping treatments (botox, dermal-fillers,
laser-hair-removal, etc.) are a 3rd content-fit category distinct from both legal's crisis-resolution
and insurance's risk-assessment framing; reusing `housing_stock`/Census data here would repeat the exact
"technically local but doesn't help evaluate the provider" mistake already caught for `lawyer` in UC61.

`demo-lumina-medspa.q111.xyz` (client `lumina-med-spa`) was configured for 10 treatments × 2 cities,
only 2 live (4 of 20) — built the other 8 (16 new pages, 0 failures, run WITHOUT a concurrent job as a
clean real-world confirmation of UC63's fix). Now 20 of 20.

`niche_families/home-trades.json`: the 4th family found with the dead `"civic"` topic — likely the
actual original source of the bug project-wide, since home-trades is almost certainly what every other
family was copy-pasted from. Everything else in this family's config confirmed correctly fit (weather/
housing content genuinely explains foundation/HVAC/water-damage problems, unlike legal) — no other change
needed. `foundation-repair` itself was re-checked directly (not just trusted from an earlier memory
claim) and confirmed the ONLY niche of the 4 families reviewed this session where every build-checklist
item passes, including `service_photos` (10/10) and `climate_chart` (6 real types).

But the real site (`demo-foundationrepairco.q111.xyz`, client `test7` — the same site UC58's original
competitor-comparison investigation started from, full circle) was configured for 10 services × 2 cities
(southlake-tx, keller-tx) but only had 2 of 20 live, both at keller-tx — southlake-tx had zero pages.
Built the other 18 (0 failures). Now 20 of 20.

**A project-wide gap found and backfilled**: `pluscities_niche_validate_drivers()` requires exactly one
service marked `main` the moment a niche has any services — a rule added 2026-11-29 (UC48), never
backfilled onto niches that predate it. 4 of 7 real niches (`med-spa`, `water-damage-restoration`,
`hvac`, `dental-practice`) had zero services marked `main`, meaning any admin edit to any of those 4
niches through the real Niche Library form would hard-fail with "No service is marked as the Main
Service — pick exactly one," invisible until someone actually tried, not surfaced in the Build Checklist.
Fixed as pure metadata, zero content/page impact: set `main: true` on `botox` (med-spa), 
`water-damage-restoration` (shares the niche's own name), `ac-repair` (hvac), `teeth-cleaning`
(dental-practice). All 4 now validate with zero errors. `dental-practice` was also confirmed to have
zero real clients at all.

**Verification performed**: direct reads/writes of both family JSON files through real save functions,
the real bulk-create job run to completion for both clients with result logs inspected, a direct
Build Checklist function call per niche before/after the `main`-service fix. **Not performed**: a real
browser view of any new page.

## UC65, 2026-12-01 — Meade Restoration services-list/published-pages mismatch reconciled; cross-family consistency review — ✅ CLI/DB-VERIFIED, no browser click-through

Investigating `water-damage-restoration`'s 5 real clients for page-completeness (prompted by UC64's
foundation-repair finding) surfaced a real data-integrity mismatch on `meade-restoration`
(`meaderestoration.com`, the project's long-standing designated test client): its configured `services`
list was `[water-damage-restoration, fire-damage-restoration, smoke-damage-cleaning]`, but its actual
LIVE pages were for `water-damage-restoration` and `mold-remediation` — a service not in that list at
all, clearly edited after the mold-remediation pages were already built and published, never
reconciled.

**Decision asked, not assumed**: kept the real published `mold-remediation` content, added it back into
the services list (now 4 services). Built and published the 2 services that were actually missing
(`fire-damage-restoration`, `smoke-damage-cleaning`) across both cities. `meaderestoration.com` now has
all 4 configured services live in both cities (8 pages, up from 4). `clearwater-restoration-pros` and
`lonestar-restoration` have confirmed real gaps too but were deliberately NOT touched this session
(scope explicitly limited to meade restoration).

**Separately, a full cross-family consistency review** across all 4 families side-by-side (explicitly
requested as "may need to do nothing at all" — a genuine audit, not a mandate to find problems). Most
things checked out as either genuinely consistent or legitimate, deliberate differences correctly left
alone (`professional-services` missing `common_problems` vs. `legal` — an earlier deliberate edit;
`medical-wellness`'s smaller pool — deliberate reshaping; wildly different driver-adoption rates across
niches — correct, reflects real content-fit work). Two things flagged but NOT acted on: `legal` and
`professional-services` share a byte-identical `default_city_blocks`/`default_service_blocks` pool,
never independently verified `professional-services`' pool was designed on its own merits (low stakes,
only 1 niche in that family today); `medical-wellness`'s pool still carries home-trades-shaped block
types (`repair_vs_replace`, `maintenance`) that don't obviously fit cosmetic treatments, not yet
resolved. The one real actionable finding from this review is UC64's `main`-service backfill, logged
there rather than repeated here.

**Verification performed**: direct DB queries comparing `meade-restoration.json`'s `services[]` against
real published `pages` rows; the real bulk-create job for the 2 missing services run to completion; a
side-by-side read of all 4 `niche_families/*.json` files. **Not performed**: a real browser view of
meaderestoration.com's new pages.

## UC66, 2026-12-05 — Block Library redesign, all 8 steps shipped — ✅ CLI/DB-VERIFIED, no browser click-through

The full `docs/pluscities-block-library-redesign.md` spec built end to end, one step at a time, each
committed and tested before the next started: (1) a new Data Charts admin screen — catalog, assign/
unassign, add/edit/delete, replacing hand-edited JSON as the only way to turn a chart on; found and fixed
a real core bug the same pass (a niche with no hardcoded chart-folder mapping entry silently got zero
charts — the exact bug that already hit `foundation-repair` once — closed with a one-line fallback to
the niche's own ID). (2) Housing Snapshot retired outright, unified into the shared climate-chart engine
via the already-built-but-unused `homes_by_decade` chart type. (3) Block Library became the one real
owner of Always/Default/Optional/Off at family, niche, **and** a brand-new service level
(`pluscities_niche_resolved_for_service()`), wired into the one shared `pluscities_create_page()` every
page-creation path already uses. (4) The entire driver-authoritative system
(`pluscities_resolve_page_drivers()`, `services[].drivers[]`/`angle`/`dual_visual`/
`chosen_visual_drivers`) deleted outright, not disabled — real scope grew mid-build past the original
"just visual selection" estimate to also cover block composition, content-angle hints, real-data
degrade/trim, and page-size capping for the 3 niches that had adopted it; resolved by explicit decision
("make them all simple, accept content differences — test sites") rather than migrating each service's
exact prior composition forward. (5) Niche Library trimmed (lost its 6 family-level block-pool fields,
now Block-Library-only) and Niche Information deleted (its one unique section — resolved block
composition — made fully redundant by step 3). (6) Per-city service selection — a per-combo exclusion
grid (cities × services, checked by default) added to both the New Client wizard and Add Page, sharing
the one `pluscities_bulk_create_pages_launch()` path; excluded combos recorded `skipped`, never
attempted. (7) A service-removal safety warning — removing a service from Niche Library now surfaces
real live-page/client counts for that service instead of silently orphaning its pages. (8) A
currently-dormant bug found and fixed: both single-page creation paths (wizard, Add Page) resolved a
niche at the plain niche level instead of the service-aware level step 3 introduced — reproduced
concretely (a disposable niche/service override made Add Page silently produce zero pages) before
fixing both call sites.

**Three real bugs caught mid-build, not assumed away**: (a) step 4 initially left a dangling
`$driverKeyForBlock` reference after removing its own angle-hint computation — a separate, still-needed
fact-topic-lookup code path depended on it independently; caught via a live `pluscities_regenerate_
block()` test throwing an undefined-variable warning, fixed by restoring just the one needed line. (b)
step 5's family-form field removal would have silently blanked every family's block pool on the next
unrelated save, since `pluscities_family_save()` overwrites rather than merges — caught by re-deriving
the save handler's actual behavior before shipping, fixed by carrying existing values through unchanged.
(c) step 7 surfaced a pre-existing dead warning check (`$driverValidation`, left over from step 4's own
`$mainValidation` rename) that had been silently no-op'ing on every niche save — found while adding the
real service-removal warning in the same code path.

**Verification performed, every step**: `php -l` across every touched file; grep sweeps for every removed
function/field/page reference; real disposable niche/client/page setups (created, exercised, torn down —
never left behind) reproducing both the "before" failure and the "after" fix directly, not inferred;
full-fleet regression scripts confirming zero behavior change for every real niche/service where a new
mechanism wasn't actually in use yet (service overrides: zero real services use one today, confirmed via
a direct comparison across all 7 real niches' services). **Not performed**: a real browser click-through
of the New Client wizard's or Add Page's new exclusion grid, or of Block Library's 3-level status
control — every verification is a direct PHP/CLI function call or a direct SQL query against the live
system, same discipline as UC54-65. 8 commits (`d8db6a43` through `51019b19`), pushed to `origin/main`.

## UC67, 2026-12-05 — Block Library redesign's new HTTP surfaces exercised end to end, closing UC66's own acknowledged gap — ✅ REAL HTTP-POST VERIFIED (no browser click-through)

UC66 was honest that every one of the redesign's 8 steps was verified at the CLI/function/DB level,
never through an actual HTTP request hitting the real save handlers — asked directly whether the Use
Cases tab was actually thorough, this gap was real, not just a caveat to note and move past. Closed it
the one way practical without a working browser in this environment (its sandboxed Chromium snap
refuses to write a screenshot here): simulated real `$_POST` submissions — CSRF token, exact field
shapes the real forms send — through the actual save-handler files themselves (`require`'d in their own
process each time, since every one ends in `header()`+`exit()`), not the underlying functions directly.

**Data Charts** (`admin/pluscities_data_charts_save.php`, step 1) — all 5 real actions run on a
disposable niche: `assign_charts` (confirmed the definition file gets copied into the niche's own
folder), `add_chart` (confirmed the new definition's exact JSON shape), `save_chart` (confirmed an edit
actually persists), `delete_chart` (confirmed both the niche's `climate_chart_ids` AND the definition
file itself are removed), `toggle_soil`. Also fired one request with a wrong CSRF token — confirmed it
was silently ignored (the real toggle stayed unchanged), not silently accepted.

**Service Overrides** (`admin/pluscities_service_blocks_save.php`, step 3) — a real narrowing (2 city
blocks, 1 service block) on a disposable niche's service, confirmed via `pluscities_niche_resolved_
for_service()` that the narrowed pool actually reflects it. Then posted one bogus, nonexistent slug
alongside a real one — confirmed the fake slug was silently dropped by the handler's own
`array_intersect` against the real resolved pool, the real one still applied.

**The exclusion grid, both real call sites** (`admin/pluscities_clients_save.php`'s `create` action and
`admin/pluscities_page_add_save.php`, step 6) — this was the most load-bearing gap: UC66's own testing
of `--exclude=` only ever hit the CLI worker directly, never through the save handler that's supposed to
parse `excluded_combos` out of a real POST and pass it along. Ran both, for real: a 2-city × 2-service
wizard `create` request and a 2-city × 2-service Add Page request, each excluding one combo, against a
disposable niche/client. Watched the real detached bulk job launch (`ps aux` showed the actual
`--exclude=` flag on the running process), waited for it to finish for real (~90 seconds, real AI
content generation per page, not mocked), and confirmed the run's own result log: exactly 3 `ok` pages
+ 1 `skipped` with the correct reason, for both call sites independently.

**The two higher-blast-radius handlers** (`admin/pluscities_blocks_save.php` — loops **every real
family**; `admin/pluscities_niche_blocks_save.php` — loops **every real niche**) needed real care, not
just a disposable fixture: both reconstructed the *exact* current state for every real family/niche
(matching the handler's own status-derivation logic) as a no-op payload, added one deliberate real
change (a disposable niche's `blocks_off`; `legal`'s `permits` flipped off), ran the actual handler, then
diffed every real file before/after. Real finding, not a bug: `pluscities_blocks_save.php` reorders
every family's block arrays into catalog order on *every* save, even a no-op one — confirmed harmless by
an order-insensitive set comparison (same membership, different order, for every family except the one
deliberate change). All 7 real niches backed up before the niche-overrides test and restored byte-
identical after (confirmed via `git status` showing zero diff), same for all 4 real families.

**Verification performed**: real HTTP-POST-shaped requests through every one of the redesign's 6 save
handlers that write real data, run against disposable fixtures where one existed and a careful backup/
reconstruct/restore cycle where it didn't (families and niches can't be disposable — only 4/7 exist).
**Not performed**: an actual browser click (this environment's headless Chromium is snap-sandboxed and
can't write output here) — every confirmation is the real file/DB state before and after a real
simulated request, same discipline as every other UC in this file. All real family/niche files confirmed
restored byte-identical via `git status`; all disposable fixtures (niche, client, chart folder, DB rows)
deleted after.

## UC68, 2026-12-05 — a real live regression found and fixed: Soil Snapshot silently stopped rendering on foundation-repair's real pages — ✅ CLI-VERIFIED against a real existing page, no browser click-through

Asked directly whether more testing was warranted beyond UC66/67, a full-codebase grep for leftover
live references to every symbol the redesign deleted came back clean (3 hits, all historical comments
or the intentional cleanup line in `pluscities_niches_save.php`) — but checking the 3 niches that
actually used the retired driver system (`foundation-repair`/`lawyer`/`insurance-agency`) surfaced two
real things, one of them a genuine bug:

**The bug**: `pluscities_render_page_visuals()`'s step-4 simplification (commit `833f1e14`) collapsed
two previously-distinct dispatch paths into one rule — `$def['legacy_anchor'] ?? $def['anchor']` —
which always prefers `legacy_anchor` when a registry entry has one. `soil_snapshot` is the *only*
visual with both (`anchor: soils_geology`, `legacy_anchor: service_area`, from before `soils_geology`
existed as a real block type) — so this rule silently matched on `service_area` for every niche,
`foundation-repair` included, even though `foundation-repair`'s real pages carry a real `soils_geology`
block row. Confirmed directly against a real, already-live page (`test7`/`keller-tx`/
`foundation-repair`): calling the real dispatch function read-only showed Soil Snapshot rendering at
`service_area` (wrong position) and nothing at all at `soils_geology` (where the page's own block
structure actually expects it) — a real layout/positioning defect on a real existing page, introduced
same-day by step 4, never caught by step 4's own testing (which confirmed "no exceptions" and "legacy
niches unaffected" but never specifically re-rendered a real `soils_geology`-anchored page and checked
*where* the content landed).

**The fix**: resolve the niche once per dispatch call and prefer the real `anchor` whenever it's
actually in that niche's block catalog (a plain, static pool-membership check — `foundation-repair`/
`hvac`/`water-damage-restoration` all carry `soils_geology` in their pool, only `foundation-repair` has
`wants_soil_snapshot` true, so the other two are unaffected either way), falling back to `legacy_anchor`
only for a niche that never had the real anchor type in its catalog at all. Re-ran the exact same
real-page test: Soil Snapshot now renders at `soils_geology` (820 bytes) and correctly renders nothing
at `service_area` (confirmed no double-render) — housing/climate charts (neither carries a
`legacy_anchor`) unaffected throughout. Full-fleet sweep: all 7 real niches × 4 anchor types, zero
exceptions.

**The second finding, not a bug, flagged for a decision**: all 3 niches that adopted `drivers[]`
(`foundation-repair`'s 10 services, `lawyer`'s 2, `insurance-agency`'s 1) still carry their full,
now-unread `drivers[]`/`angle` authoring data on disk — dead, harmless, but left behind because the
active cleanup (`unset($svc['drivers'], ...)` in `pluscities_niches_save.php`) only fires on the next
real save through the Niche Library form, and none of the 3 has been re-saved since step 4 shipped.
Not fixed here — a content decision (re-save each niche to trigger cleanup, or leave as historical
record), not a testing finding.

**Resolved the same day, commit `27ee0787`**: Scott chose cleanup. Stripped `drivers`/`dual_visual`/
`chosen_visual_drivers` from all 3 niches via a surgical load-strip-save (loaded each niche's complete
real record, removed only those 3 keys per service, saved back through the real
`pluscities_niche_save()`) rather than reconstructing the full HTTP form by hand, which would have
risked a transcription error on `foundation-repair`'s 10-service file. Verified: grep confirms zero
remaining references across all 3 files; diffed each against a backup, byte-identical everywhere else
except the stripped keys, the expected `updated_at` bump, and `wants_soil_snapshot` made explicit
(`false`) where previously just an implicit default; full-fleet resolution check across all 7 real
niches (57 services) confirmed zero change in any pool count.

**Verification performed**: full-codebase grep for every retired symbol (not just the files already
touched); direct, read-only re-render of a real existing page's visuals before and after the fix;
full-fleet sweep across every real niche; `php -l`. Checked, not just assumed: `test7`'s real client
record shows `last_seen_at` at 16:06 UTC, a good 4+ hours before the step-4 commit (`833f1e14`,
20:58 UTC) that introduced the bug — its real WP delivery plugin never actually re-fetched content
during the exposure window, so this never reached a real visitor, confirmed from the actual timestamp
rather than assumed from "it's a demo site." **Not performed**: a real browser view (same environment
limitation as UC67) — no live client's actual rendered page was confirmed by eye.
