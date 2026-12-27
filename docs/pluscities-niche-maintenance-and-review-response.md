# Niche Maintenance & Review Response

Companion to `docs/pluscities-building-a-niche-blueprint.md`, which covers authoring a niche's
blueprint from scratch. This doc is the other half of the lifecycle: what to do once a niche is
already built and has real clients — bringing its editorial content up to the platform's reference
standard, and the repeatable process for responding to an external SEO/content review. Written
2026-12-27, after three real niches (`septic-services`, `water-damage-restoration`,
`foundation-repair`, all `home-trades`) went through this same loop.

## The reference standard

`septic-services` is the platform's best-curated niche — not because its block *types* differ from
any other niche (every `home-trades` niche shares the same pool), but because its editorial choices
are tighter: 2 climate charts with a real per-service caption each (not 6-7 generic ones), most
service blocks promoted to the happy path (including its reference table and how-it-works
diagrams), and authority-guidance topics scoped correctly per service variant. When bringing another
niche up to standard, Septic is the thing to diff against — not a spec, a real example.

## Bringing an existing niche up to standard (editorial curation pass)

This is distinct from `pluscities-building-a-niche-blueprint.md`'s steps 1-7 — those produce a niche
that's *structurally* complete (keywords validated, photos exist, charts mapped). This pass is about
whether the content that structure produces is actually *good*, which nothing in the Build Checklist
measures. Same sequence used for `water-damage-restoration` and `foundation-repair`:

1. **Diff against Septic directly** — `happy_path_service_blocks`, `climate_chart_ids`,
   `cited_expert_guidance_topics`/`niche_research_topic_catalog`, `trust_bar_items`. Compare real
   field values (`pluscities_niche_resolved($niche_id)` — see the warning below), not just whether a
   field exists.
2. **Trim climate charts to the ones with a real per-service story**, write real captions for every
   chart × service combination (`climate_chart_service_captions`) — a generic "here's the weather"
   chart with no service tie-in is worse than no chart; Septic's 2 charts each have 9-24 real
   captions, not a blanket one.
3. **Promote the right blocks to the happy path** — Septic's recipe for most services:
   `cited_expert_guidance, niche_data_table, cost_factors, why_choose_us, maintenance,
   service_gallery, how_it_works`. Not a copy-paste default — a niche can deliberately diverge where
   it's actually right (e.g. `water-damage-restoration` keeps `hazards`/`seasonal_guide` happy-path
   because storm/freeze genuinely is the story there, unlike septic).
4. **Author real, correctly-scoped authority-research topics.** The single most expensive mistake
   this session: `foundation-repair`'s `foundation_repair_engineering_standards` topic was authored
   narrowly around helical piers, then assigned to 6 services that aren't about piers at all
   (crack repair, slab leveling, …). The topic researched real content about pile-installation
   torque standards; the writer then had to stretch a citation to fit crack repair, and it covered
   the gap by inventing "the American Society of Civil Engineers" as the attributed source — a
   citation that was both the wrong org AND not what was actually researched. A topic assigned to N
   services needs a query/claim_hint general enough to genuinely fit all N, or it needs splitting
   (keep the narrow one for the 1 service it's actually about, write a new general one for the
   rest) — see the git history around 2026-12-27 for the real before/after.
5. **Generate how-it-works diagrams for every service** — same "Generate AI Photo" mechanism as
   step 1b of the blueprint doc, just for the `how_it_works` slot specifically.
6. **Populate real reviews** (`client['reviews_by_city']`) — every review needs `source` set to
   literally `google` or `facebook`; anything else (including the literal string `other`, or a
   missing field) renders with **no source badge at all**, which reads as fake on a live page. This
   bug recurred twice this session (DSI, then a stray couple of rows in a Foundation reviews
   script) — grep for it explicitly after any bulk review-authoring pass:
   ```php
   foreach ($client['reviews_by_city'] as $cityId => $reviews) {
       foreach ($reviews as $r) {
           if (!in_array($r['source'] ?? '', ['google', 'facebook'], true)) { /* fix it */ }
       }
   }
   ```
7. **Re-run the Build Checklist** (`pluscities_niche_build_checklist()`) to confirm nothing
   regressed, then **regenerate the affected blocks on real already-built pages** — none of the
   above retroactively updates stored page content; see "Pushing changes live" below.

**Load-bearing warning**: always call `pluscities_niche_resolved($niche_id)`, never
`pluscities_niche_load($niche_id)`, when checking a niche's actual effective shape. `_load()`
returns the raw, un-merged blueprint JSON — family-inherited fields (`service_blocks`,
`always_service_blocks`, `city_blocks`, etc.) are simply absent from it, which makes the Build
Checklist (and any ad-hoc check) report false failures that look like real gaps but aren't.

## Responding to an external SEO/content review

The loop used repeatedly this session, each time a graded review of a live page came back:

1. **Verify every claim yourself before fixing anything.** A review's own counts can be wrong — two
   false alarms this session: a "25-30 keyword mentions" finding that a direct count on the live
   page's visible text showed was really 8 (the review was likely counting meta/schema tags, not
   visible text); a "says 12 communities but names 8" finding that was actually `pluscities_
   area_map_caption()`'s deliberate design (state a real total, name a few by example, don't
   enumerate the whole list) — not a bug, just unfamiliar restraint reading as suspicious to an
   outside reviewer. Don't spend a fix on something that isn't actually broken.
2. **Triage every real finding into three buckets** before touching anything:
   - **Platform-wide bug** — a code or prompt defect that will recur on every niche/client it
     touches, not just the page under review. Fix these first, even though the review only saw one
     page; they're usually the highest-leverage items.
   - **Page/niche-specific content** — local detail, a missing comparison table, a real price
     figure. Worth doing, but scope it explicitly (which page? which cities?) rather than assuming
     it generalizes automatically — "just update Fayetteville" before "update all 13 cities" is the
     established pattern.
   - **Low-value nitpick** — skip it. Matches the standing instruction to keep fixes simple and
     valuable rather than chasing every item a review lists.
3. **For a genuinely new citation**, if `infra_serp_find_sources()` comes back empty (common for
   topics with no government angle — cost/pricing, maintenance-tips style questions — or for
   national/regional authorities with an acronym domain the scorer can't recognize), use `WebSearch`/
   `WebFetch` to find a real, fetchable, non-PDF source by hand, verify it actually supports the
   claim, then push it through `pluscities_research_run($scope, $scope_key, $topic, $sourceUrl,
   $claimHint, false)` directly — same manual-override path used for Pikes Peak's `pprbd.org`, ICC-ES's
   PDF substitute, and `foundation-repair`'s `cost_factors`/`maintenance` topics this session. Remember
   to deactivate the old wrong fact card afterward if one exists (`pluscities_fact_card_deactivate()`)
   — `pluscities_research_run()` called directly does NOT do this for you; only its `pluscities_
   research_city_topic()`/`pluscities_research_niche_topic()` wrapper functions do.
4. **Regenerate the specific blocks affected** via `pluscities_regenerate_block($block_id, $actor,
   $force = true)` — call this function directly, not `includes/pluscities_regenerate_block_cli.php`,
   unless you're actually running several in parallel (the CLI script defers the write for
   concurrent safety and needs a separate `pluscities_apply_pending_block_write()` call afterward).
5. **Push the change live.** PlusCities' own database updates immediately, but every real client site
   is served through a WordPress plugin that caches the ENTIRE rendered page, keyed by that client's
   `site_rev` — nothing reaches the live site, no matter how correct the database now is, until
   `site_rev` advances. Use the **Push Live** button on that client's Overview page
   (`admin/pluscities_client_overview.php`, added 2026-12-27) — it does nothing but bump `site_rev`
   by one. Don't hand-roll a script for this; that's exactly the gap the button closes.
6. **Verify the fix against the REAL live site, not an isolated test.** A layout change that looks
   perfect in a bare HTML test page can still break on an actual client site, because the shared WP
   theme (Astra) ships its own CSS that can conflict with PlusCities' inline styles. Confirmed live
   2026-12-27: Astra's universal `h1,h2,h3,h4,h5,h6{clear:both}` reset silently broke a float-based
   text-wrap layout that rendered correctly in isolation — only caught by fetching the actual client
   URL and screenshotting it (headless Chromium: `chromium-browser --headless --disable-gpu
   --no-sandbox --screenshot=out.png --window-size=W,H url`). When diagnosing a "looks wrong on the
   real site" report, always pull the REAL page's actual loaded stylesheets
   (`wp-content/themes/.../main.min.css`) and grep them before concluding the bug is in PlusCities'
   own code.

## Known recurring bug classes — check for these in any niche

A running list, add to it as new ones are found:

- **Fabricated/mismatched citation attribution.** The writer prompt forbids naming an organization
  unless a tagged fact genuinely supports it, but it previously had no check that the NAMED org
  actually matches what the cited fact's claim text says — it could tag a real fact_id correctly and
  still invent a different, more-recognizable-sounding organization next to it. Now guarded in the
  prompt (`pluscities_write_editable_block()`'s instruction set, `includes/pluscities_writer.php`),
  but still worth spot-checking a live page's citations against the actual fact_card row
  (`SELECT claim, source_url FROM fact_cards WHERE id = '...'`).
- **Referral-model (`business_model=referral`) overclaiming** exists in TWO separate code paths with
  their own independent blind spots — fixing one does not fix the other: `pluscities_render_trust_bar()`
  (the niche-wide trust bar furniture) and `pluscities_voice_tone_instruction()` (every AI-written
  editable block's prose). Both need the same rule: never promise anything that depends on which
  independent provider takes the lead — licensed/insured, warranty, guarantee, certification,
  engineer-backed, or anything "free" (inspection/assessment/consultation/quote/estimate).
- **Phone-number reformatting.** The client's phone fact is passed to the writer already correctly
  formatted ("479-391-5511"), but the model can still strip the punctuation when it writes a
  sentence mentioning it. Needs an explicit "reproduce character-for-character, never reformat"
  instruction in the prompt — grep a live page for 10 bare digits in visible text (not inside a
  `tel:` href, where bare digits are correct) to check.
- **`climate_data` block type is dataset-sourced (NOAA), not fact-card-sourced.** A niche-wide guard
  added 2026-12-26 required every citation-style block to have a real researched fact card before
  regenerating — but no fact card for `climate_data` was ever meant to exist (its real numbers come
  from the chart + per-service caption, a separate system). Already exempted in
  `pluscities_regenerate_block()`'s guard (`includes/pluscities_lifecycle.php`) alongside
  `hero`/`overview`/`neighborhoods`/`before_the_tech_arrives` — if a future block type hits the same
  "no researched fact available, and never will" wall, check whether it's actually dataset-sourced
  before assuming it needs a new research topic.
- **Mobile image sizing.** The mobile photo variant needs to be wide enough for a high-DPR phone
  rendering the image at `100vw` (roughly 2.5-3x the CSS viewport width) — too narrow, and the
  `srcset`'s own density math correctly rejects it and falls back to the full desktop file,
  defeating the point of having a mobile variant at all (`PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH`,
  `includes/pluscities_images.php`).
- **Google's own redirect interstitial.** `infra_serp_resolve_redirect()` can land on a 200 response
  that's still on a `google.*` host (Google's "you're leaving Google" page) instead of a real 3xx to
  the destination — now explicitly rejected, but a reminder that SERP tooling needs to verify the
  FINAL landed host, not just the HTTP status code.
- **The SERP official-domain scorer is still narrow.** It recognizes `.gov`/`.us`, city/county/
  municipal wording, a city-name-in-domain match, and (as of 2026-12-27) a short allowlist of
  reputable consumer-guidance publishers (This Old House, Bob Vila, Family Handyman — NOT Angi/
  HomeAdvisor, which are excluded as directories). A genuinely good source — a national/regional
  authority with an acronym domain, or any publisher not on that list — can still return zero
  candidates. Known workaround: research it by hand (see step 3 above), not a scorer fix every time.
- **Keyword density is a two-sided risk, not just over-stuffing.** A cap tuned to fix one niche's
  75-mentions problem can overcorrect into under-use elsewhere. The "section heading must be
  genuinely different from the H1" instruction is about TOPIC, not vocabulary — a cost section
  heading like "[Service] Cost in [City]" is a different, more specific topic than the main
  headline and should still use the keyword's real words, not a vaguer paraphrase that avoids them
  entirely.
- **A stated total that doesn't match a short named sample is a deliberate design pattern, not a
  bug** — `pluscities_area_map_caption()` states a real count (e.g. "12 communities") then names
  only 2-3 by example on purpose, to avoid reading like generic boilerplate. Don't "fix" this just
  because an outside reviewer flags the gap between the number and the list length.

## Tools and mechanisms this depends on

- `pluscities_niche_resolved($niche_id)` vs `pluscities_niche_load($niche_id)` — always use
  `_resolved()` for anything checking the niche's actual effective (family-merged) shape.
- `pluscities_regenerate_block($block_id, $actor, $force)` — the direct, synchronous, immediate-write
  call. `includes/pluscities_regenerate_block_cli.php` is the CONCURRENT-safe variant (deferred
  write) — only reach for it when actually running several regenerations in parallel.
- `pluscities_research_run($scope, $scope_key, $topic, $sourceUrl, $claimHint, $deferWrite)` — the
  manual-source override, for when automated SERP search can't find a candidate.
- `site_rev` + the **Push Live** button (`admin/pluscities_client_overview.php`) — the only way any
  change (content or platform code) actually reaches a real client's live WordPress site.
- CLI jobs run as `www-data`, never `root` — a root-run job leaves root-owned files that silently
  break the next real www-data-run job against the same client/batch. If this happens anyway, it's a
  metadata-only `chown www-data:www-data` fix, safe to run even mid-session.
