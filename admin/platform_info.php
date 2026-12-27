<?php
/**
 * Platform Information — super_admin-only diagnostics about the platform
 * itself, starting with "Who's Logged In" (live sessions + a daily login
 * history, both sourced from includes/platform_sessions.php). More tabs can
 * be added to $TABS below as they're needed; the tab-bar scaffold already
 * supports it.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/platform_sessions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:Platform+information+is+for+the+platform+operator+only');
    exit;
}

$TABS = [
    'who_logged_in'        => "Who's Logged In",
    'how_it_works'         => 'How This Works',
    'roadmap'              => 'PlusCities Product Roadmap',
    'content_workflow'     => 'Content Workflow',
    'client_approval_stage'=> 'Client Approval Stage',
    'content_flow'         => 'Content Flow',
    'spec_document'        => 'Spec Document',
    'city_page'            => 'City Page',
    'claude'               => 'Claude',
    'use_cases'            => 'Use Cases',
    'flow_diagrams'        => 'Flow Diagrams',
    'users'                => 'Users',
    'family_niche_blocks'  => 'Family to Niche Blocks',
    'niche_to_family'      => 'Niche to Family',
    'family_default_blocks' => 'Family to Default Blocks',
    'building_niche_blueprint' => 'Building a Niche Blueprint',
    'niche_maintenance_review_response' => 'Niche Maintenance & Review Response',
    'niche_to_page_architecture' => 'Niche to Page Architecture',
    'research'             => 'Research',
    'plugin'               => 'Plug-in',
    'service_area_page'    => 'Service Area Page',
    'temp_foundation_items' => 'Temp Foundation Items',
    'demo_sites_proof'     => 'Demo Sites – Proof',
    'demo_sites_samples'   => 'Demo Sites – Samples',
];
$tab = $_GET['tab'] ?? 'who_logged_in';
if (!isset($TABS[$tab])) $tab = 'who_logged_in';

// Purely a display grouping for the tab bar — $TABS above stays the flat
// key => label map everything else (validation, tab lookups) uses. The old
// single 'System' row (16 tabs, one flat list) was split into subject-based
// rows below (2026-12-20) so related tabs sit together instead of requiring
// a scan of 16 flat links — every tab is still its own standalone clickable
// page, nothing merged or removed.
$TAB_ROWS = [
    ['label' => 'Settings', 'tabs' => ['who_logged_in']],
    ['label' => 'PlusCities', 'tabs' => ['how_it_works', 'content_workflow', 'client_approval_stage', 'spec_document', 'city_page']],
    ['label' => 'General Niche/Page Generation', 'tabs' => ['content_flow']],
    ['label' => 'Roadmap', 'section_title' => 'System', 'tabs' => ['roadmap']],
    ['label' => 'Reference Docs', 'tabs' => ['claude', 'use_cases', 'flow_diagrams', 'users']],
    ['label' => 'Niche & Block Architecture', 'tabs' => ['family_niche_blocks', 'niche_to_family', 'family_default_blocks', 'building_niche_blueprint', 'niche_maintenance_review_response', 'niche_to_page_architecture']],
    ['label' => 'Platform Features', 'tabs' => ['research', 'plugin', 'service_area_page']],
    ['label' => 'Demo Sites', 'tabs' => ['demo_sites_proof', 'demo_sites_samples']],
    ['label' => 'Active Projects', 'tabs' => ['temp_foundation_items']],
];

function platform_info_fmt_duration(int $seconds): string {
    if ($seconds < 60) return $seconds . 's';
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    return $h > 0 ? sprintf('%dh %dm', $h, $m) : sprintf('%dm', $m);
}

/**
 * Gap analysis of the live LPC/PlusCities code against the feature/permissions
 * spec Scott supplied 2026-11-20 (5-role model: Platform Admin, Agency Admin,
 * Agency Editor, Client Approver, Client Viewer). Verified by direct code
 * read, not guessed — a point-in-time snapshot, re-check against the code
 * before trusting an old "Complete" after a big change in that area.
 *
 * Every "to be done" row also carries:
 *   - gate:   'sell' (must-have before selling to a real agency), 'retain'
 *             (matters for keeping agencies paying, not launch-blocking), or
 *             'differentiate' (nice-to-have, can wait indefinitely).
 *   - effort: 'quick' (config/copy/a field — hours), 'moderate' (a contained
 *             new feature — days), or 'major' (architecture-level — the
 *             longest pole, start it early even though it's hard).
 * Both are a judgment call made 2026-11-20, not a measured estimate — re-rank
 * if the underlying code shifts a row's actual difficulty.
 */
function platform_info_roadmap_data(): array {
    return [
        [
            'title' => 'Secondary keywords wired into the writer + City Size Tiers, picker-screen previews (2026-12-20/21)',
            'rows' => [
                ['cap' => 'Secondary keywords — dead stored-only field made real, platform-wide', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'A service\'s "secondary keywords" field existed in every niche but did nothing until now — the page-writing AI never read it. Now it does: the main keyword stays the clear focus of every section, and secondary keywords get worked in naturally where they fit, never competing with it.',
                 'detail' => "New shared prompt fragment, pluscities_keyword_focus_instruction() (includes/pluscities_writer.php), used by every AI-writer function (editable/items/FAQ blocks alike) — one place, not three separately-drifting copies. Verified live both with real secondary keywords present (correctly worked in once, without displacing the primary keyword) and with none set (a real, unrelated HVAC page regenerated as a control case — unchanged behavior). Niche Library (admin/pluscities_niches.php) gained a dedicated per-service field for this, plus split the primary keyword out of the bulk add/remove-services textarea into its own safe field — editing a keyword there now auto-clears its stale old validated score instead of silently leaving a wrong number attached to new wording. Grew out of polishing septic-services toward sell-ready, then generalized to every niche rather than left Septic-only."],
                ['cap' => 'City Size Tiers — new per-niche feature: page count scales with real city population', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'A tiny town and a major metro used to get the exact same full set of service pages by default, with no connection to how much real search demand that city actually has. Now a niche can define "Large gets every service, Medium gets a handful, Small gets just the flagship" based on real population — off by default until a niche opts in.',
                 'detail' => "New niche fields (city_tier_small_max/large_min population cutoffs, city_tier_small_services[]/medium_services[] explicit picklists) consumed by pluscities_city_tier_default_services() (includes/pluscities_niche_library.php), called from BOTH the single-client Add Page screen and the New Client Wizard's bulk grid — same logic, not two drifting copies. Still just a default: every checkbox stays fully overridable by hand. A city with no population on file defaults to Small, by explicit decision (fewer thin pages beats silent over-building). Verified live: tested all 4 outcomes (Small/Medium/Large/missing-population) against real data before saving for real. Configured with real population data for 6 niches (septic-services, water-damage-restoration, med-spa, lawyer, foundation-repair, hvac); dental-practice/insurance-agency left unconfigured — no real deployed clients yet to ground a threshold in."],
                ['cap' => 'Picker-screen previews: tier reasoning, real photo, keyword, and Main-service badge', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'The city/service picker used to show checkboxes with zero explanation of why they were checked or what they\'d actually produce. It now shows, per city, its computed size tier and the real reason ("Medium (pop. 11,805)"), plus a visual marker on any box manually changed from that default; and per service, a real thumbnail of the photo the page will actually use, its target keyword, and a badge marking the niche\'s flagship service.',
                 'detail' => "Deliberate scope limit, confirmed with Scott before building: show-only, no editing added to either picker screen — a niche-wide keyword or photo already has exactly one real screen that controls it (Niche Library, or the client's own Photos screen), and a second editable copy here would make \"where do I actually fix this\" less clear, not more. The happy path (accept every default with zero clicks) is unchanged. Real gap surfaced while building the photo preview, not fixed: no per-client PER-SERVICE photo override exists anywhere in this admin today — only a niche-wide client override does."],
                ['cap' => 'septic-services niche rebuilt from 9 to 12 real services, each backed by real keyword data', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Septic was picked as the first niche to polish to a genuinely sell-ready state. Its service list was rebuilt using real search-volume data rather than guesses: merged two near-duplicate services, dropped one with weak/wrong-market data, and added three real, validated new ones (including an umbrella "Septic System Services" page modeled on a pattern seen on real competitor sites).',
                 'detail' => "Aurora (the hub city) rebuilt to match: 2 retired pages deleted, 5 new pages built, validated, and published. Real bug caught by the validator before publish, not after: a regenerated FAQ invented a \$300–500 price the client never supplied (triggered by adding a cost-related secondary keyword) — caught, regenerated once more, came back clean. See docs/pluscities-family-niche-blocks.md's niche table and docs/pluscities-system-reference.md §2.3l for the full account."],
                ['cap' => 'Known gaps, flagged honestly', 'roles' => 'n/a', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate',
                 'simple' => "What's still open after this round.",
                 'detail' => "No per-client per-service photo override exists anywhere (noted above). Block Library's per-service 'Service Override' mechanism is confirmed completely unused across every real niche today — Scott explicitly flagged it to revisit later, not to be treated as dead. The rest of the originally-scoped 'panel simplicity' walkthrough (review → approve → publish, as a fresh user) hasn't been started — only the picker screen itself has had this pass. Septic's reviews mechanism (still a raw pipe-delimited textarea, no Google import) and the photo/review screens' end-client access question are both explicitly deferred per Scott's own instruction, not forgotten."],
            ],
        ],
        [
            'title' => 'Block Library redesign — all 8 steps shipped, driver-authoritative system fully retired (2026-12-05)',
            'rows' => [
                ['cap' => 'Data Charts screen (step 1) + Housing Snapshot unified into the shared chart engine (step 2)', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'A new Data Charts admin screen replaces hand-editing raw JSON as the only way to turn a chart on for a niche — full catalog, assign/unassign, add/edit/delete. The old one-off Housing Snapshot (its own bespoke file) is gone, folded into the same reusable chart engine every weather chart already used, via a chart type that already existed but nothing was using.',
                 'detail' => "Step 1 fixed a real core bug the same pass: a niche with no hardcoded chart-folder mapping entry silently got zero charts (the exact bug that already hit foundation-repair once) — closed with a one-line fallback to the niche's own ID in pluscities_climate_chart_folder(). Step 2 deleted includes/pluscities_data_chart.php outright and assigned the homes_by_decade chart to the 3 real niches that always showed Housing Snapshot. Both tested on disposable test niches first, zero real data touched. Commits d8db6a43, 5f88d9a1."],
                ['cap' => 'Block Library became the one real owner of block status at family, niche, AND service level (step 3); the entire driver-authoritative system deleted outright (step 4)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "Every block's status (Always/Default/Optional/Off) is now one control, edited in one screen, at all 3 levels — family, niche, and (brand new) one specific service within a niche. This made the entire drivers[]/angle/dual_visual/chosen_visual_drivers mechanism (per-service block composition, chart selection, content framing) fully redundant, so it was deleted, not just stopped-being-called — pluscities_resolve_page_drivers() no longer exists. Which chart(s) a page shows is now unconditional: every registered visual renders whenever its block is on, full stop.",
                 'detail' => "Step 3: new pluscities_niche_resolved_for_service() narrows a niche's resolved pool by one service's own Block Library override, wired into pluscities_create_page() so every page-creation path (Add Page, both wizard modes) respects it automatically with zero picker-code changes. Verified byte-identical to old behavior for every real niche/service until an override is actually set. Step 4's real scope grew mid-build past the original \"just visual selection\" estimate to also cover block composition, content-angle hints, real-data degrade/trim, and page-size capping for the 3 niches (foundation-repair, lawyer, insurance-agency) that had adopted drivers[] — resolved by Scott's explicit call (\"make them all simple, accept content differences — test sites\") rather than migrating each service's exact prior composition forward. Caught a real self-introduced bug mid-build: removing the angle-hint computation also deleted \$driverKeyForBlock, which a separate, still-needed fact-topic-lookup code path depended on independently — found via a live pluscities_regenerate_block() test throwing an undefined-variable warning, fixed by restoring just the one needed line. Commits 16d8e3cb, 833f1e14."],
                ['cap' => 'Niche Library trimmed + Niche Information deleted (step 5); a service-removal safety warning added (step 7)', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => "Niche Library's family form lost the 6 block-pool fields Block Library now owns exclusively — no more editing the same data two different ways on two different screens. The whole separate \"Niche Information\" read-only tab was deleted outright, since Block Library now shows everything it did. Removing a service from a niche now warns with real live-page/client counts for that service instead of silently letting it drop out of tracking with no notice.",
                 'detail' => "Step 5 found and fixed a real destructive-write hazard while doing this: pluscities_family_save() overwrites the whole record rather than merging, so dropping the 6 fields from the form without a save-handler fix would have silently blanked every family's block pool on the next unrelated save (e.g. just editing the label) — fixed by carrying existing stored values through unchanged. Verified via a real write-then-restore cycle on the legal family (simulating the actual save_family POST handler with no block fields posted), confirming byte-identical values after, then restoring the original file. Step 7's new pluscities_niche_service_removal_impact() counts real live pages per removed service across every client in that niche; found a pre-existing dead bug in the same code path while adding it (a \$driverValidation check referencing a variable \$mainValidation had already replaced, silently no-op'ing on every niche save since step 4 shipped) — fixed alongside the new warning. Commits 3f5ece7e, b66ff2a8."],
                ['cap' => 'Per-city service selection added to both bulk page-creation paths (step 6); a dormant wizard/Add Page bug found and fixed (step 8)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "Building pages for several cities and several services at once used to always build the full cross product — no way to say \"this city doesn't get this service\" in one step. A new exclusion grid (cities down the side, services across the top, fully checked by default) now lets an agency uncheck specific combos before building, on both the New Client wizard and Add Page. Separately, a real but currently-dormant bug was found and fixed: both of those screens' single-page creation path resolved a niche at the wrong level, which would have silently produced zero pages the first time a service-level override was actually used.",
                 'detail' => "Step 6: excluded combos post as city_id|service_key pairs, re-validated server-side against that request's own real cities/services, passed to the detached bulk worker as --exclude= and recorded status 'skipped' (never attempted, not a failure). Verified via a real disposable-client run of the actual CLI worker: 2 cities x 2 services with 1 excluded produced exactly 3 ok pages + 1 skipped with the correct reason, 0 failures; a second run confirmed the no-exclusions path is byte-identical to pre-step-6 behavior. Step 8: admin/pluscities_clients_save.php and admin/pluscities_page_add_save.php's single-page branches resolved the niche at the plain niche level instead of the service-aware level step 3 introduced — reproduced concretely on a disposable niche/service override (confirmed Add Page's automatic happy-path path silently produced zero pages) before fixing both call sites to resolve per the one real service each page is for. Full-fleet regression confirmed zero behavior change for every real niche/service today (no service overrides exist on any real niche yet). Commits b589dca5, 51019b19."],
                ['cap' => 'Post-ship verification pass (UC67/UC68): every save handler exercised via real HTTP POST, and a real live regression found and fixed', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "Asked directly whether the 8 steps' own testing was actually thorough — it wasn't, at the HTTP layer. Closed that gap by simulating real form submissions (CSRF token, real field shapes) through every one of the redesign's save handlers, including the 2 riskiest ones that loop every real family/niche. That pass then caught a real, already-live bug: Soil Snapshot had silently stopped rendering on foundation-repair's real pages since the step 4 commit, found by re-rendering an actual existing page rather than a fresh test fixture. Fixed the same day. Also cleaned up the one harmless loose end that same investigation flagged: dead drivers[]/angle authoring data still sitting on the 3 niches that ever adopted it.",
                 'detail' => "UC67: Data Charts' 5 actions, Service Overrides (plus a bogus-slug injection correctly dropped), and both real call sites of the exclusion grid (wizard create + Add Page) run end-to-end through their actual save handlers — watched the real detached bulk job launch with the correct --exclude= flag and finish for real. The family-level and niche-overrides handlers (loop ALL real families/niches) were tested via exact-state reconstruction + one deliberate change + diff + restore; one real finding, not a bug: the family handler reorders block arrays into catalog order on every save, confirmed harmless via order-insensitive comparison. UC68: pluscities_render_page_visuals()'s dispatch rule (\$def['legacy_anchor'] ?? \$def['anchor']) always preferred legacy_anchor when set — true for exactly 1 of 3 registered visuals (soil_snapshot has both a real anchor 'soils_geology' and a pre-soils_geology legacy fallback 'service_area'), so it matched on the wrong anchor for foundation-repair, the one real niche that actually uses the real one. Fixed by preferring the real anchor whenever it's in the niche's own static block catalog, falling back to legacy_anchor only when genuinely absent. Confirmed via the real existing page (content now lands at the right anchor, no double-render), full-fleet swept (7 niches x 4 anchors, zero exceptions), and checked — not assumed — that no real visitor was ever exposed: test7's own last_seen_at predates the bug-introducing commit by 4+ hours. Cleanup: stripped drivers/dual_visual/chosen_visual_drivers from foundation-repair (10 services), lawyer (2), insurance-agency (1) via a surgical load-strip-save (not HTTP-form reconstruction, to avoid transcription risk on a 10-service file) — full-fleet resolution check across all 57 real services confirmed zero functional impact. Commits 7a6e5f99 (docs sync), 7d2c0dc4 (regression fix), 27ee0787 (cleanup)."],
            ],
        ],
        [
            'title' => 'Visual-dispatch architecture fixed (dual_visual deleted) + 5 real niches\' pages finished + a real SQLite concurrency bug fixed in code (2026-12-01)',
            'rows' => [
                ['cap' => 'WP Builder footer bug fixed + a real "Sync from PlusCities client" button built', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'A WP Builder demo site that had been repointed to a different client was showing the literal word "Array" six times in its footer instead of real service names — fixed. Also built a one-click way to refresh a WP Builder site\'s branding after it gets repointed to a different client, instead of that going stale with no fix path.',
                 'detail' => "wp-plugin/wp-builder-site/wp-builder-site.php's footer was echoing a raw PHP array literal instead of looping/imploding it, after an earlier commit changed services_list's shape to name/description pairs without updating this one remaining consumer — this exact bug was already logged as an open finding on the Pages tab's 2026-11-30 roadmap row (the competitor-comparison UC). New includes/wp_builder_pluscities_sync.php adds a 'Sync from PlusCities client' button to the WP Builder admin, reusing the existing wpb_update_site() write path — built and code-verified (commit a6e8a0f6), nobody has clicked it live in a browser yet."],
                ['cap' => 'Two furniture pieces upgraded to surface real data that already existed but was invisible', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => "The soil/geology card now weaves in a real local fact about the client's named neighborhoods when one exists, instead of always writing generic whole-city copy. The Area Map's nearby-town names and distances — real data that was already being computed and stored, just only in the image's hidden alt text — are now shown as real, visible caption text under the map.",
                 'detail' => 'includes/pluscities_soil_snapshot.php now threads an active neighborhoods fact-card claim into the AI narrative when one exists. pluscities_area_map_caption() (includes/pluscities_area_map.php) now surfaces up to 3 real nearby-town names+distances as visible caption text — the haversine distance data itself was already correct and live (confirmed already present in the image\'s own alt attribute during the 2026-11-30 competitor-comparison finding), it just never reached visible page copy before. Both verified by direct script/CLI output inspection, not a browser render.'],
                ['cap' => 'The real architectural fix: dual_visual/chosen_visual_drivers deleted outright — every qualifying driver now gets its own chart, no cap', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "foundation-repair's own pages were quietly showing only one chart (a text-based soil card) even on cities where real housing-age and climate chart data both existed and simply never got a turn — a \"pick your 1-2 favorite charts\" override mechanism built 2026-11-29 was capping and competing real working data against itself. Deleted that whole mechanism: now every real local-fact driver with real data for a city shows its own chart, full stop — the same simple rule every other niche already followed by default.",
                 'detail' => "Root cause: pluscities_resolve_page_drivers() (includes/pluscities_lifecycle.php) ranked+capped qualifying drivers into at most 1-2 visuals via dual_visual/chosen_visual_drivers. Removed entirely — the admin UI (\"Diagram Choice\" picker, admin/pluscities_niches.php), the save-handler fields (admin/pluscities_niches_save.php), the validator checks (pluscities_niche_validate_drivers(), includes/pluscities_niche_library.php), and the \"Diagram choice reviewed\" checklist item (pluscities_niche_build_checklist() — 9 items down to 8) are all gone, not just disabled. New includes/pluscities_visual_registry.php — a registry every anchor-based visual (housing_chart, climate_chart, soil_snapshot) self-registers into, modeled directly on the old Site Factory's plugins/image-data-chart/plugin.php register_plugin() pattern; pluscities_render_page_visuals() (includes/pluscities_driver_library.php) is now a generic loop over this registry instead of two hand-written switch statements plus a separate \$visualAnchors map. Verified byte-identical dispatch behavior before/after via a direct script, both for legacy (pre-drivers) niches and drivers-equipped ones, and confirmed every niche that hadn't adopted drivers still resolves legacy: true for every service (zero behavior change). Confirmed live on foundation-repair's keller-tx page: 3 real chart images (soil/housing/climate) now render where before only 1 did. Commit a6e8a0f6. See docs/pluscities-niche-to-page-architecture.md's 2026-12-01 addendum."],
                ['cap' => 'Legal family fixed + lawyer niche adopts drivers for the first time — 26 new pages built', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "The legal family was forcing weather/housing content onto every lawyer page regardless of practice area, and its happy-path defaults leaned on hazard/seasonal content that doesn't fit a law firm — fixed. Lawyer's real-estate-law and bankruptcy services now show a real home-value/homeownership-rate chart, genuinely relevant context for those two practice areas, using data already being pulled for every city. A client that was only using 4 of 30 possible pages across 15 practice areas and 2 cities now has all 30 live.",
                 'detail' => "niche_families/legal.json (commit b4decebd): always_city_blocks trimmed from [housing_stock, climate_data, neighborhoods] to just [neighborhoods] (mirrors professional-services' already-correct pattern — housing_stock/climate_data demoted into the pickable pool, not removed outright); family default compliance_preset 'contractor' → 'legal' (lawyer already had compliance_preset_override: 'legal' set correctly, so not live-broken — this closes the trap for a future legal-family niche that forgets to override); dead 'civic' removed from research_topics (confirmed never in pluscities_research_catalog()'s real 6-topic list — could never produce a fact card); happy_path_city_blocks changed from [reviews_from_city, seasonal_guide, hazards] to [reviews_from_city, housing_stock]. niche_blueprints/lawyer.json: real-estate-law and bankruptcy each got the existing house-age/census_acs driver — verified both resolve to a real housing_stock block plus a real housing-chart image; personal-injury marked the niche's required main service (none was set before — the driver-validator requires exactly one). A real content-fit principle got established this session (now in memory as project_pluscities_driver_content_fit_principle): 'resolution-context' data (home value for a real-estate matter, income for a bankruptcy means test) fits a crisis-resolution business like law, vs. 'prevalence' data (crash/DUI/crime/divorce rates) which was explicitly considered and rejected for personal-injury/dui/criminal-defense/family-law/divorce — someone searching for a DUI lawyer already knows their situation; a prevalence stat doesn't help them evaluate the firm. Those 5 services plus 5 more with no local-data story (traffic-tickets/employment-law/business-law/civil-litigation/tax-law) correctly stay on generic process/why-choose-us/cost-factors/cited-expert-guidance/reviews content plus the pre-existing 5-item trust toolkit (State Bar/Avvo/Martindale-Hubbell/Super Lawyers/ABA) — a correct, complete state, not a gap. lufkin-lawyers (demo-lawyer.q111.xyz) was configured for all 15 practice areas × 2 cities (Lufkin, Nacogdoches) but only had 4 of 30 pages live — built and published the other 26 via pluscities_bulk_create_pages_launch(), 0 failures, now 30 of 30."],
                ['cap' => 'Professional-services family fixed + insurance-agency adopts a driver — 8 new pages, and 2 real platform bugs found live', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "Same 3 family-level fixes as legal (dead 'civic' research topic removed, default compliance preset trap closed, happy-path content fixed) — this family's always-on blocks were already correct from an earlier session. Home-insurance now shows a real local hazard/risk fact, genuinely useful since someone shopping for home insurance is still assessing their own risk, unlike a law firm's client who already knows their problem. Built the 4 missing services for an existing client (8 new pages) — and along the way hit two real platform bugs live: a concurrent research+build job crashed a whole batch with no error recorded, and the content validator wrongly flagged generic industry-standard pricing phrases ('\$1 million', '\$10-20 per month') as invented.",
                 'detail' => "niche_families/professional-services.json (commit 2759c78c): same 3 fixes as legal (dead 'civic' removed; default compliance_preset 'contractor' → 'insurance', insurance-agency already had its own correct override so not live-broken; happy_path_city_blocks fixed the same way) — always_city_blocks was already correctly [neighborhoods] from an earlier session, nothing to do there. niche_blueprints/insurance-agency.json: home-insurance got a real hazards driver (block: hazards, research topic: hazards — a real, already-working topic, unlike legal's dead civic) — content-fit reasoning differs from legal: insurance genuinely benefits from local risk data because someone shopping for coverage is still assessing their own risk, closer to home-trades' 'is my house at risk' than to legal's 'I already know my problem.' home-insurance marked the niche's main service (none was set before). demo-insurance-agency.q111.xyz (client lufkin-insurance) was configured for 6 services × 2 cities, only 2 live (4 of 12 pages) — built the other 4 (8 new pages). Two real bugs found live during this build, neither fixed in code at the time (see the SQLite row below for the actual fix): (a) launching a research job concurrently with the bulk page-build job crashed the build with an uncaught PDOException ('database is locked') inside pluscities_regenerate_block() — neither pluscities_bulk_pages_cli.php nor pluscities_research_cli.php caught exceptions around per-item work, so one collision killed the whole batch with zero result recorded, leaving lufkin-tx/renters-insurance with 3 silently empty blocks ({}); recovered by hand this round. (b) the invented_prices validator check flagged '\$1 million' and '\$10-20 per month' (generic industry-standard phrasing, not fabricated client-specific quotes) as invented prices — apparently truncating at the first digit group without understanding 'million'/a range as part of one figure; regenerating didn't fix it, manually edited those 2 FAQ answers to avoid citing any specific figure instead. Still open, not fixed in code — see the Known Gaps row below. Also hit the known pre-existing authority/cited_expert_guidance research-topic gap (documented 2026-11-30) on the renters-insurance page — worked around with a manual edit, still open."],
                ['cap' => 'SQLite concurrency bug actually fixed in code (busy_timeout 5s → 15s, plus real per-item exception handling)', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => "The 'database is locked' crash found live during the insurance build was root-caused for real — reproduced it on purpose in a controlled test before touching any code, confirmed the existing 5-second wait was working correctly, just too short for real contention. Fixed both the timeout and, more importantly, made one job's crash fail only that one page instead of silently killing the whole batch with nothing recorded.",
                 'detail' => "Root-caused with a controlled reproduction before any code change: a test process held BEGIN IMMEDIATE for 8 seconds while a second process tried to write concurrently — confirmed busy_timeout=5000 (admin/infra/lib/pluscities_db.php) was genuinely working (the second process waited exactly 5.01s before failing); the pragma wasn't broken, the window was just too short for real multi-process contention. Fix 1: busy_timeout bumped 5000 → 15000. Fix 2, the more important one: wrapped the per-item work in both includes/pluscities_bulk_pages_cli.php and includes/pluscities_research_cli.php in try/catch, so a thrown exception now fails just that one city/service combo (recorded with a clear error message, same shape as an ordinary ['ok'=>false] result) instead of killing the entire job with zero result recorded for anything. Verified against an even harsher repro than the real incident (18-second lock hold, exceeding the new 15s timeout) using a disposable test combo on client test7 — confirmed the job now completes cleanly as state: 'failed' with a precise per-item error message instead of crashing to state: 'stale' with silent data corruption, and confirmed no stray data was left behind. Commit b728ea31."],
                ['cap' => "medical-wellness (med-spa) and home-trades (foundation-repair) builds finished; a real meade-restoration data mismatch reconciled; a project-wide main-service validator gap backfilled", 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => "Found the same dead 'civic' research-topic bug in 2 more families (now 4 of 4 — almost certainly traces back to home-trades being the original family every other one was copy-pasted from). Built out the remaining pages for 2 real clients (16 new med-spa pages, 18 new foundation-repair pages) and fixed a real data-integrity mismatch on Meade Restoration (the project's standing test client) where its configured services list didn't match what was actually published. Also found and fixed a real, previously-invisible bug: 4 of 7 real niches had zero service marked as the 'main' one, which silently hard-fails ANY admin edit to that niche the moment someone tries — fixed as pure metadata with zero content impact.",
                 'detail' => "niche_families/medical-wellness.json (commit 093d4c9b): only fix needed was removing the dead 'civic' topic (3rd family found with this bug) — compliance preset, pool, and happy-path were already correctly set from an earlier session. Deliberately did NOT add a driver to any med-spa service — its 10 elective/comparison-shopping treatments are a 3rd content-fit category distinct from both legal's crisis-resolution and insurance's risk-assessment framing; reusing Census housing_stock data here would repeat the exact 'technically local but doesn't help evaluate the provider' mistake already caught once this session for lawyer — left as an open design question rather than forcing a bad-fit driver. demo-lumina-medspa.q111.xyz (client lumina-med-spa) was configured for 10 treatments × 2 cities, only 2 live (4 of 20) — built the other 8 (16 new pages, 0 failures, run WITHOUT a concurrent job as a clean real-world confirmation the SQLite fix above addresses a genuine trigger condition). Now 20 of 20. niche_families/home-trades.json (commit cbb6ece7): 4th family found with the dead 'civic' topic — likely the actual original source of the bug project-wide, since home-trades is almost certainly what every other family was copy-pasted from; everything else in this family's config confirmed correctly fit (weather/housing content genuinely explains foundation/HVAC/water-damage problems, unlike legal). foundation-repair itself was re-checked directly (not just trusted from an earlier memory claim) and confirmed the ONLY niche of the 4 families reviewed this session where every build-checklist item passes, including service_photos (10/10) and climate_chart (6 real types). But the real site (demo-foundationrepairco.q111.xyz, client test7 — the same site this session's original competitor-comparison investigation started from, full circle) was configured for 10 services × 2 cities (southlake-tx, keller-tx) but only had 2 of 20 live, both at keller-tx — southlake-tx had zero pages. Built the other 18 (0 failures), now 20 of 20. Meade Restoration reconciliation (commit d92a7e96): its configured services list was [water-damage-restoration, fire-damage-restoration, smoke-damage-cleaning], but its actual live pages were for water-damage-restoration and mold-remediation — a service not in the list at all, clearly edited after those pages were already published and never reconciled. Kept the real published mold-remediation content, added it back into the services list (now 4 services), built and published the 2 actually-missing services (fire-damage-restoration, smoke-damage-cleaning) across both cities — meaderestoration.com now has all 4 configured services live in both cities (8 pages, up from 4). clearwater-restoration-pros and lonestar-restoration have confirmed real gaps too, deliberately not touched this session (scope limited to meade restoration). A cross-family consistency review (commit 06275d9a) found one real actionable bug: pluscities_niche_validate_drivers() requires exactly one service marked main the moment a niche has ANY services — a rule added 2026-11-29, never backfilled onto niches that predate it. 4 of 7 real niches (med-spa, water-damage-restoration, hvac, dental-practice) had zero services marked main, meaning any admin edit to those 4 niches would hard-fail with 'No service is marked as the Main Service' — invisible until someone actually tried, not surfaced in the build checklist. Fixed as pure metadata, zero content/page impact: set main: true on botox (med-spa, already has real published pages), water-damage-restoration (shares the niche's own name), ac-repair (hvac, one of only 2 services), teeth-cleaning (dental-practice, one of only 2 services). All 4 now validate with zero errors. dental-practice was also confirmed during this work to have zero real clients at all — nothing to build out there yet. <strong>Correction, 2026-12-25: no longer true.</strong> dental-practice was taken from that 2-service stub to 9 real services (teeth-cleaning dropped; dental-implants is now the main service, not teeth-cleaning) with its first real client, apex-dental-institute, 9 Raleigh-Durham NC cities, 12 real pages (3 live). See the Building a Niche Blueprint tab's own 2026-12-25 entry for the full account."],
                ['cap' => 'Known gaps, flagged honestly', 'roles' => 'n/a', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => "The short, honest list of what this session didn't finish.",
                 'detail' => "The invented_prices validator bug (flags generic figures like '\$1 million'/'\$10-20 per month' as fabricated, apparently truncating at the first digit group) is still open — worked around on the 2 affected FAQ answers by hand, not fixed in code. The cited_expert_guidance/authority research-topic gap (documented 2026-11-30 — authority was never added to pluscities_research_catalog(), so this block type can never have a real citation) is still open, hit again live this session on insurance-agency's renters-insurance page. A Layer 2 declarative JSON chart-definition engine (modeled on the old Site Factory's plugins/image-data-chart/ pattern) was discussed and explicitly not built — no concrete new chart type exists yet to justify it (the hazards driver is a text fact-card, not an image; a floated 'court/venue data' idea for legal is a lookup table, not a chart); deciding to wait for a genuine 3rd+ chart-type need is itself the point, the same discipline that would have avoided dual_visual being built in the first place. Census Data Profile work for lawyer's estate-planning (population 65+) and immigration (foreign-born %) services — real ACS variable codes verified live (DP05_0024PE, DP02_0094PE) but wiring them up needs a second Census API dataset path (Data Profile, not Detail Tables, a different endpoint than what's currently fetched), new city_data table columns, and a ~43,900-city backfill — scoped as real future work, not done. clearwater-restoration-pros and lonestar-restoration (water-damage-restoration family, confirmed real page gaps) — not built out this session. hvac's 4 real clients (coastal-breeze-hvac-services, elite-air-hvac, lone-star-comfort-heating-air-2, qa-test-co — the last one likely another test fixture by naming convention, not confirmed) — not reviewed for page-completeness this session. The FAQ's bad permit citation on keller-tx/foundation-repair (from 2026-11-30) is still open — a force re-research attempt this session found nothing better. professional-services' pool was never independently verified as designed on its own merits (byte-identical to legal's, inherited from the original consolidation) — low stakes while only 1 niche sits in that family today. medical-wellness's pool still carries home-trades-shaped block types (repair_vs_replace, maintenance) that don't obviously fit cosmetic treatments — not yet resolved. Important honesty note, same as every other row in this entry: every verification above was a direct PHP/CLI function call or SQL query against the live system, never a real browser click-through — nothing in this entire session's work has been visually confirmed in a browser."],
            ],
        ],
        [
            'title' => 'New: the PlusCities content-engine rewrite itself (as of 2026-11-22, not yet migrated onto the live LPC engine)',
            'rows' => [
                ['cap' => 'Ground-up content engine: research → write → validate → approve → publish → sync → render, every claim traced', 'roles' => 'n/a (the engine itself)', 'status' => 'complete',
                 'simple' => 'This is a whole new way of writing these pages that\'s built to never make things up.',
                 'detail' => 'docs/PLUSCITIES_FEATURE_SPEC.md. Every specific claim in generated content must trace to a cited fact card (real web research, a real .gov-type source, a real extracted quote), a dataset (e.g. Census ACS), or the client\'s own profile — never the model\'s own knowledge. Built specifically to avoid the "scaled content abuse" doorway-page pattern search engines penalize, not as a generic nicety. Proven end-to-end multiple times, including catching and hard-failing two real model-hallucination attempts during testing (an invented second fact, and a client license number wrongly tagged as an external citation) rather than silently publishing them.'],
                ['cap' => 'Real niche library: families, compliance presets, real per-niche image slots, real keyword-validation hook', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'This is the reusable template system for each type of business (HVAC, restoration, etc.).',
                 'detail' => 'includes/pluscities_niche_library.php, admin/pluscities_niches.php. 4 families defined (home-trades, legal, medical-wellness, professional-services — consolidated 2026-11-26 from 6; outdoor-cleaning/restoration were byte-identical to home-trades), 2 populated with a real niche so far: hvac and water-damage-restoration (repointed from restoration to home-trades in the consolidation, radius preserved via radius_minutes_override). Family-level inheritance (compliance preset, approved sources, default city-pool blocks) with per-niche overrides. Real keyword validation wired to the same infra_kw_score() the fleet already uses — currently blocked by DataForSEO returning HTTP 402 (account needs funds), not a code gap.'],
                ['cap' => 'Full block pool: both city-pool and service-pool complete (18 block types)', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'This is all the different sections a page can be made of — FAQ, reviews, cost factors, etc.',
                 'detail' => 'Spec Section 5\'s full pools: 4 spine (Hero/Overview/FAQ/Service area) + all 9 city-pool types (climate data, housing stock, neighborhoods, permits, utilities, HOA rules, seasonal guide, hazards, reviews-from-city) + all 9 service-pool types (common problems, cited expert guidance, niche data table, process, cost factors, why choose us, repair-vs-replace, maintenance, before-the-tech-arrives). Most new block types needed zero new code — the generic editable-block writer/render pipeline already covers any new block_type; the one genuinely new shape (niche data table) got its own writer + a real styled <table> render.'],
                ['cap' => 'Proven at real multi-niche, multi-client, multi-city scale', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'This proves the system isn\'t just a one-off demo — it genuinely works for different businesses and cities.',
                 'detail' => '2 real niches, 2 real clients (Elite Air HVAC, Lonestar Restoration & Recovery), 3 real live pages across 2 cities for the same client (Frisco, TX + McKinney, TX) — the first time uniqueness/cannibalization/the manifest endpoint\'s page list were ever exercised against a real sibling page rather than an empty comparison set. Real research against previously-untried cities (Houston, TX; McKinney, TX), including one real finding: McKinney\'s own official city site (mckinneytexas.org) returns HTTP 403 to automated research fetches — a real WAF, not a bug — worked around by researching a different real .gov-equivalent source instead rather than skipping the citation. Count updated 2026-11-24: Meade Restoration migrated in from the old LPC engine during Stage 3 (2026-11-23), making it 3 real clients now, plus the 3 fictional demo clients built the same day for sales demos (see the Go-live operations section) — kept separate and not counted as additional proof-at-scale.'],
                ['cap' => 'Real per-niche AI images + per-client branding (logo + color)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This gives every client a professional-looking photo without needing real photography.',
                 'detail' => 'includes/pluscities_images.php, admin/pluscities_photos.php. One real AI-generated stock photo per niche image slot, shared by every client in that niche; a client\'s own logo + brand color produce a one-time branded version (AI recolor + GD-composited logo badge), cached and reused across every page for that client rather than regenerated per page. A deliberately simple, non-technical "Photos" screen for the client/agency to accept the default or upload their own real photo — no scope/cache/pair vocabulary exposed anywhere in the UI.'],
                ['cap' => 'Real schema/SEO completion: canonical URL + sitemap registered into the client\'s actual SEO plugin', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'This helps a client\'s page actually get found and ranked correctly by Google.',
                 'detail' => 'Self-canonical URL built server-side; a self-served sitemap registered into whichever real SEO plugin a client is running (Rank Math/Yoast confirmed live by reading each plugin\'s installed source and testing against it directly — found and fixed 2 real integration bugs this way, including a plugin-load-order bug that would have silently never worked in production). AIOSEO\'s hook is code-correct but not yet live-verified.'],
                ['cap' => 'Visual page design matching the fleet\'s own proven reference sites', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'This makes the generated pages actually look like a real, professional business website.',
                 'detail' => 'Real CSS (not a generic theme) built directly from studying the fleet\'s own live reference sites (baileyrestoration.com, wrenappliancerepair.com, gannmoldremediation.com): a true two-column hero (heading/body/solid CTA button on the left, photo on the right — not stacked), a dark trust-bar strip under the hero, card-styled sections throughout, a styled data table, and FAQ items with a left accent bar. Brand-color-aware (pulls each client\'s own stored color), so every client\'s pages look personalized without per-client CSS. Expanded 2026-11-22: a real FAQ accordion (native &lt;details&gt;/&lt;summary&gt;, no JS, two-column), a mid-page dark CTA band with a pill call button, and the service-area/related-links block upgraded from a plain bulleted list to an accent-colored band with pill-shaped links. A sticky mobile click-to-call bar was built, then deliberately removed — pages already render inside the client\'s own theme header/footer, and a second, platform-owned sticky bar competed with whatever call-to-action the theme already provides rather than deferring to it. Two real bugs were also found and fixed the same session: FAQ/service-area were rendering 3rd/4th on the page instead of last (contradicted this row\'s own stated rhythm), and a stale sync-revision counter on the live plugin was permanently skipping a page\'s content after publish.'],
                ['cap' => 'Modular per-site color detection (accent + dark, manual override always wins)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This can automatically pull a client\'s real brand colors from their own website, or let someone just type them in by hand.',
                 'detail' => 'includes/pluscities_color_detect.php — a deliberately small, modular detector list (meta theme-color tag, WordPress block-theme global styles, Astra, Kadence), each reading the client\'s real homepage CSS server-side (plain HTTP fetch + regex, no headless browser or hidden iframe). A manual override on the Photos screen always wins over whatever was auto-detected, and "Detect Now"/"Clear override" are both explicit actions, never silent. A real bug was caught before shipping: the first Kadence detector guessed the wrong CSS variable for the "dark" color and got white back; fixed by reading the theme\'s real rendered values directly, plus a general luminance safety check so a future wrong guess rejects itself instead of shipping unreadable white-on-white text.'],
                ['cap' => 'Known gaps, flagged honestly rather than left silent', 'roles' => 'n/a', 'status' => 'todo', 'gate' => 'sell', 'effort' => 'moderate',
                 'simple' => 'This is the short, honest list of what\'s still missing before this replaces the live engine.',
                 'detail' => "Selection-rule enforcement (spec's real rules — city blocks ≥ 50% of body words, ≤ 50% service-block overlap across a client's cities, fact-support gating, block-order variance — exist in the spec but aren't checked in code yet; only manually respected so far). pluscities_swap_block() doesn't validate pool membership. approved_sources is pure config, never actually checked against a research source_url, and the *.gov-only pattern is too narrow (McKinney's real city site is .org). (An auto-research trigger built 2026-11-29 would have touched this exact gap — it was production-tested and fully reverted the same day after averaging ~85 sec/page on a real bulk build; see the Niche to Page Architecture tab's research-automation addendum. This gap is unchanged by that work.) Page-frame polish, updated 2026-11-22: CTA band done (see the row above); still missing a quote form, in-body images + a data-chart image, and an interactive service-area map embed — a sticky mobile click-to-call bar was considered and explicitly rejected (see above), not merely deferred. 4 of 6 niche families are still empty. This is genuinely the single most load-bearing gap before scaling to more cities/niches — skipping it risks the exact templated-page pattern this whole rewrite exists to avoid."],
            ],
        ],
        [
            'title' => 'Page visual/furniture upgrades + block architecture (Phases 1-8 + mismatch sweep, 2026-11-25/26)',
            'rows' => [
                ['cap' => 'Safety Toolkit, Area Map, Housing Snapshot chart, City Info (real photo + narrative) — 4 new furniture pieces', 'roles' => 'n/a (renders on every page automatically)', 'status' => 'complete',
                 'simple' => 'City service pages now carry a real local safety checklist, a real map of the service area, a real housing-data chart, and a real city photo with a short write-up — the same content types the fleet\'s own proven reference sites all carry.',
                 'detail' => 'Prompted by comparing a real PlusCities page against baileyrestoration.com/wrenappliancerepair.com/gannmoldremediation.com and finding whole content types missing, not just styling gaps. Safety Toolkit: deterministic 3-of-5 org-card pick per client domain, ported from the old system\'s plugin, zero AI writing. Area Map: real OSM basemap + administrative boundary + a real "nearby towns served" list computed via haversine distance against the platform\'s own 43,900-row cities table (never researched/guessed). Housing Snapshot: an owner-vs-renter occupancy chart drawn from the exact same Census ACS dataset the housing_stock text block already uses, no new network dependency. City Info: a real, CC-licensed photo sourced from Wikipedia\'s own article lead image (auto-attributed) paired with an AI narrative adapted from the old system\'s proven city_spotlight prompt, grounded only in population + this platform\'s own researched neighborhoods fact. All 4 are "furniture" — rendered automatically for every page, never a checkbox anyone has to remember to pick, and never regenerated per-page (one real photo/map/chart per city, shared across every client covering that city). See docs/pluscities-system-reference.md §2.3a.'],
                ['cap' => 'Climate Chart(s) — real NOAA weather data charts, 6 chart types across both climate-relevant niches', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'Pages for HVAC and water-damage-restoration clients now show real local weather charts — rainfall, freeze days, heavy rain, flood history, average temperature — sourced from NOAA, not invented.',
                 'detail' => 'Started as one chart (Rainfall vs. State/National Average, water-damage-restoration only) and grew to 6 real chart types shared across both niches that have a climate angle: average monthly temperature, freezing days, heavy-rain days, wet days, and recorded flood events by decade (the last one sourced from a county-level NOAA Storm Events lookup, not station data — a genuinely different data shape the existing chart engine already handled with zero new code). Reuses the old system\'s proven chart-rendering engine directly rather than rebuilding a NOAA pipeline from scratch. Every chart added after the first required zero PHP changes — just a new captioned chart definition file. dental-practice (the one niche with no climate angle) correctly gets no climate chart at all, by design, not a gap.'],
                ['cap' => 'Items-shaped block styling (Tier 2): Process, Common Problems, Seasonal Guide get real visual treatments', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'Three more page sections that used to render as a plain paragraph now look like an actual numbered process, an icon grid of common problems, or a 4-season guide — the way a real company site would present them.',
                 'detail' => 'Process renders as a connected numbered-step timeline; Common Problems as an icon grid matching the Safety Toolkit\'s card style; Seasonal Guide as a 4-up Spring/Summer/Fall/Winter grid, validated directly against a real reference site\'s own "Seasonal Mitigation Guide." Built on one shared, generalized writer rather than 3 near-duplicate ones. 27 already-written blocks across 8 live clients needed an explicit one-time re-write to pick up the new look.'],
                ['cap' => 'Block architecture rework: always-on blocks that still respect each niche\'s own setup, plus a real fix for picker bias', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'The handful of page sections that almost every real page already included anyway (local housing data, neighborhood info, weather data, common problems, the service process) are now built into every new page automatically, instead of depending on someone remembering to check the right boxes out of a long list.',
                 'detail' => "Real pick-frequency data across 21 live pages showed 5 block types were being picked on 14-18 of 21 pages anyway — but still had to survive a plain, fixed-order checkbox list with a hard pick-cap, which was quietly starving whatever sat near the bottom of that list regardless of real value (one block type was picked on just 1 of 21 pages, and it happened to be listed last). Fixed properly, not with a blanket rule: a new per-family \"always included\" list extends the existing niche-library inheritance model, so a business type that genuinely doesn't need weather data (a dental practice) still doesn't get it forced on — only the 5 business types that already had it in their own setup get it promoted to automatic. The remaining optional list is now shown in randomized order each time someone builds a page, so what's left standing isn't just whatever's listed first."],
                ['cap' => 'Service block pool made family-customizable, then actually used to fix 3 real business-type mismatches', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'The optional "extra content" list used to be one single list forced on every business type, including content that made no sense for some of them — that\'s fixed now, and 3 business types already got corrected.',
                 'detail' => "Asked directly, then fixed the same day: the OPTIONAL service-block list (cost factors, why-choose-us, maintenance tips, etc.) used to be one hardcoded list shared by every business type, unlike the required-content list above which already varied per business type. Extended the exact same mechanism to the optional list, then put it to real use: a dental practice no longer gets \"before a technician arrives at your home\" content (dental care doesn't involve a home visit), and law firms/consulting-type businesses no longer get that same block plus \"repair vs. replace\" and \"maintenance tips\" — all three are contractor-specific language that doesn't fit an office visit, for any legal or professional-services business, not a guess about one specific firm. A real home/demographic-stats data chart that made sense for HVAC/restoration (older homes need more repairs) but not for a dental office was also moved from \"always shown\" to \"optional\" for medical practices, and one data topic (city utility providers) that had zero connection to dental care was dropped outright for that business type. Checked every other business type for the same kind of issue first — HVAC, restoration, and a general outdoor-maintenance-style trade were all confirmed to already fit their current content correctly, so nothing was changed for those."],
                ['cap' => 'A real data-mismatch found and fixed: a shared reference table only covered one of a business\'s several services', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'Checked the real content behind 2 live business types and found a reference chart/table that only covered one of the services that business actually offers — fixed by broadening the content.',
                 'detail' => "A reference table shown on every page of a niche (e.g. a \"common problems\" chart) is written once and shared across every service that niche offers, not customized per service. For HVAC, that table only covered air-conditioning problems even though HVAC also offers furnace repair — anyone looking at a furnace-repair page saw an AC-only table. Same issue for water-damage restoration, which also offers fire-damage and smoke-damage cleanup: its table only covered water-contamination categories, nothing about fire or smoke. Fixed by broadening both tables to genuinely cover every service each business type offers (added real furnace-troubleshooting content, including a real carbon-monoxide safety fact, and real fire/smoke-damage classification content) rather than building a more complex per-service system — the content fix was judged adequate for now. Every already-published page using these tables was refreshed immediately so the fix reached live pages right away, not just new ones."],
                ['cap' => 'Known gaps from this pass, flagged honestly', 'roles' => 'n/a', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'The short honest list of what this pass didn\'t fully close.',
                 'detail' => "A real per-service version of the shared reference tables above (so a furnace page and an AC page could each get their own dedicated table, instead of one broadened table covering both) was considered and deliberately not built yet — the cheaper content fix was judged good enough for now, revisit if a business type's services get different enough that one shared table genuinely can't cover both well. A separate prompt bug (the AI was writing \"Bedford-TX\" instead of \"Bedford, TX\" into generated text) was found and fixed at its source, but applying that fix to everything already written across the whole fleet is a bigger decision — cost and content churn — being left to Scott rather than done automatically. City Info's write-up only pulls from 2 of a possible 5 real local facts (population and neighborhood names) — deeper local economic detail (major employers, industries) isn't being researched yet, an accepted starting point rather than a silent shortfall."],
            ],
        ],
        [
            'title' => 'Panel completeness pass: "can an agency do everything through the panel?" (Sessions 1-5, 2026-11-26)',
            'rows' => [
                ['cap' => 'A guided, 5-session walkthrough of the whole niche-library → niche → client → page → block chain, checking every step is real, editable, and simple', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'Walked every screen a real agency would actually touch, start to finish, on purpose rather than waiting to find gaps by accident.',
                 'detail' => "Scott asked for a deliberate, multi-session walkthrough rather than another ad-hoc check, prompted directly by the Flow Diagrams tab making the full pipeline visible for the first time. Found and fixed 2 real bugs along the way that a casual look would have missed: resubmitting a real niche's form with its own unchanged values silently wiped 6 real climate-chart settings to nothing (found live on a real HVAC niche, fixed immediately); a brand-new admin screen's first live save attempt failed outright because a helper function only existed inside a different, unrelated file. Both fixed at the root, not patched around."],
                ['cap' => 'Every real niche-level field can now be set up through the panel, not just at first creation', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Setting up a brand-new business type (like dental practices) no longer requires anyone to hand-edit a config file.',
                 'detail' => "5 real fields — the shared reference table every page in a niche shows, the trust-bar badges, blog topic ideas, extra research questions, and extra trusted sources — previously had zero admin fields at all, settable only by directly editing a JSON file on the server. Added simple fields matching the rest of the admin's own conventions (short comma-separated lists, or one-line-per-item boxes for anything with more structure). Proven for real, not just built: created a brand-new business type from scratch through the panel alone, including a real 2-row reference table, and confirmed the system correctly used it with zero hand-editing anywhere."],
                ['cap' => 'New "Business Info" screen: licenses, hours, banned phrases, pricing, and real customer reviews are now editable after a client is created', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Fixing a typo in a client\'s license number, or adding a real review, used to be impossible once the client already existed — now it\'s a normal screen.',
                 'detail' => "These 5 real facts were only ever settable during the one-time client-creation form — any update afterward, including fixing a mistake, had no path through the panel at all, despite every one of them being something the AI writer states directly on the page and the content checker validates against. Built a new Business Info tab with the same simple field style as everywhere else. One honest limit worth remembering: changing a fact here doesn't instantly rewrite already-published pages — a page still needs to be regenerated afterward to actually pick up the correction, same as every other content edit in this system."],
                ['cap' => 'Per-page SEO title and description can now be hand-written, not just auto-generated', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'The single most SEO-relevant fix of this whole pass — every page used to share the exact same robotic title/description formula with zero way to improve it.',
                 'detail' => "Every page's search-result title and description were built from one fixed sentence template, with absolutely no way to customize either — meaning hundreds of pages across a client could show up in Google with near-identical descriptions, a real missed opportunity for the one piece of copy that most directly affects whether someone clicks a search result. Added real override fields right on the page screen, with the auto-generated version shown as a preview so leaving it blank is never confusing. A real bug was caught and fixed before it reached a live site: the first version of this feature updated the data correctly but forgot to signal the client's live website that something changed, which would have meant the fix silently never showed up for real visitors despite looking correct everywhere else — found by tracing the fix all the way to a real live page, not just testing it in isolation."],
                ['cap' => 'Fixed 3 page-editor sections that looked broken because they showed nothing at all', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'A few page sections used to show a confusing, grayed-out, empty edit box with no explanation — now they show what they actually contain.',
                 'detail' => "The shared reference table, the \"service area\" section, and the housing-data section all used one generic editor built around a shape none of them actually have, so each showed a dead, disabled control instead of an error or an explanation. The reference table now shows a real preview of its actual content plus a direct link to where it's really edited; the other two now show a plain one-line explanation instead of a confusing dead control."],
                ['cap' => 'Proved the whole chain works, start to finish, with a real example — then found and rebuilt a missing safety feature', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Built and published one entirely new real client through the panel alone to prove everything above actually works together, not just in isolation — then noticed a real safety feature was missing and rebuilt it.',
                 'detail' => "Created a brand-new dental practice client from scratch using only the panel, picked its blocks, and published a real live page — every one of the platform's built-in content-quality checks passed on the very first try. Clean-up afterward revealed the one real miss of this whole pass: a documented \"Danger Zone\" feature for permanently removing a mistakenly-created client didn't actually exist anymore, despite being recorded elsewhere as already built — most likely lost during an earlier screen redesign and never noticed. Rebuilt it for real: typing the exact business name is required before anything happens, checked twice (once for immediate feedback, once again for real where it actually matters), and deleting a client moves its record aside rather than destroying it, so a mistake is still recoverable by hand afterward. Proved this by actually deleting a test client and then successfully bringing it back."],
                ['cap' => 'The same permanent-delete safety net extended to the Niche Library itself (niches, compliance presets)', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'The same "type the name to confirm, recoverable afterward" removal now also works for a mistakenly-created business type or compliance rule set, not just a client.',
                 'detail' => "A real gap flagged back when this whole pass started (Session 1): the business-type library screen had no way to remove anything at all, for any of its 4 entity types. Built real removal for the 2 that are genuinely user-created data — business types and compliance rule sets — same type-the-exact-name-to-confirm pattern as the client version, and reusing its same underlying move-don't-destroy mechanism rather than writing a second copy of it. Added a real safety check neither the client version nor the original plan needed: a business type or compliance rule set can have other things depending on it (a real client using that business type, or another business type/compliance setup referencing that rule set) — attempting to remove one that's still in use is refused outright, naming exactly what's still using it, confirmed live against a real compliance rule set 5 different business types currently depend on. A single stock photo slot on a business type gets a much simpler plain \"Remove\" link instead, since it's one small setting, not a whole record. The 4th entity type (the fixed list of overall business categories like \"home trades\" or \"restoration\") deliberately has no removal option at all — those categories are part of how the system itself is built, not something anyone creates or should be able to remove."],
                ['cap' => 'Found and fixed the real cause behind every "it silently didn\'t save" bug found this entire pass', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'The local testing setup used to check all of the above had itself been quietly breaking real saved data the whole time — found and fixed the actual cause, not just the symptom each time it showed up.',
                 'detail' => "Every real bug this whole pass found where a save silently failed to actually take effect traced back to one shared cause: the local test server had been running under the wrong system account since before this pass started, which meant every real form test run through it quietly handed file ownership to the wrong account — the same account the real live website is never allowed to touch. That's exactly why saves kept silently not sticking throughout testing. Confirmed directly which real, currently-active records had already been affected this way — a real business type, a real company profile, a real compliance rule set, and a real client record — and restored every one of them to the correct ownership so the real site can save to them normally again. Fixed the actual cause itself, not just today's symptom, so this can't quietly recur the next time this gets tested. Also caught one more real near-miss while checking: the brand-new permanent-delete feature's own \"recycle bin\" folder had been created under the same wrong ownership, which would have silently broken the very first real deletion anyone ever tried — fixed before it could ever happen for real."],
            ],
        ],
        [
            'title' => 'Go-live operations — not a product capability, but blocks launching this at all (assembled 2026-11-23)',
            'rows' => [
                ['cap' => 'Stripe webhook secret provisioned in production', 'roles' => 'Platform Admin', 'status' => 'deferred',
                 'simple' => 'This is the missing piece that would let a real payment automatically turn a subscription on, instead of you doing it by hand.',
                 'detail' => "DEFERRED ON PURPOSE, 2026-11-24 — Scott: wants this added later, explicitly not now. Reasoning on record: doesn't want automated billing business logic (auto-suspend on a failed payment, auto-reactivate, auto-suspend on cancellation) tied to Stripe yet. The webhook code for all of that already exists and is correct (stripe_verify_webhook_signature() in includes/stripe_client.php does real HMAC verification; admin/stripe_webhook.php wires 4 events — checkout completed activates an agency, failed/succeeded invoices auto-suspend/reactivate, a canceled subscription auto-suspends), it's just not switched on: STRIPE_WEBHOOK_SECRET (config.php) is empty because .stripe_webhook_secret was never created (only the test-mode .stripe_secret_key, sk_test_, exists), so the verifier fails safe and rejects every webhook today. The near-term need, \"let someone pay,\" is solved without any of this: a Stripe Payment Link created directly in the Stripe dashboard, paid manually, agency flipped to active by hand. Revisit this row once manual activation/suspension stops scaling — at that point it also needs a live-mode secret key, not just a live webhook."],
                ['cap' => 'Admin panel reachable only by raw IP — no domain, no real SSL', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'The admin panel now has a real web address and a real certificate.',
                 'detail' => "Done 2026-11-24: app.pluscities.com is live, pointed at this server via a DNS record in the pluscities.com Cloudflare zone, with a real Cloudflare Origin CA certificate installed (replacing the old self-signed cert that was issued under a leftover niche site's name) and the zone set to Full (strict) SSL. config.php now has PLATFORM_BASE_URL. The raw IP and plain HTTP both 301-redirect to the real domain, confirmed live, so nothing is reachable on an unlisted address anymore. Note: pluscities.com itself is a separate, already-live WordPress marketing site behind Cloudflare — app.pluscities.com is the admin dashboard's own subdomain, not the marketing site."],
                ['cap' => 'Admin panel box is shared with the unrelated Site Factory fleet tool', 'roles' => 'Platform Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'major',
                 'simple' => 'This product currently lives on the same server and some of the same accounts as a completely different internal tool, so a mistake in one can break the other.',
                 'detail' => "Confirmed real, not theoretical: on 2026-11-23 a cleanup pass on the old LPC onboarding wizard (an unrelated, now-retired system) deleted files PlusCities' own includes/agencies.php still depended on, fatal-erroring every agency login until caught and fixed the same night. Anthropic/OpenAI/DataForSEO API keys and usage quotas are also shared across PlusCities, Site Factory, and the retired LPC system — a DataForSEO 402 already happened once from cross-business quota exhaustion. Tenant data itself is correctly isolated (pluscities.db is deliberately its own file, separate from Site Factory's fleet.db), so this isn't a leak risk between PlusCities customers — it's an availability risk: an unrelated change to a different product can take down a paying PlusCities customer's admin access. Not blocking a first sale, but the root cause of the only real production incident this product has had so far."],
                ['cap' => "Backup coverage for this product's own data", 'roles' => 'Platform Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => "If this server's disk failed today, a paying customer's pages and client records would be gone — nothing backs them up.",
                 'detail' => "Confirmed directly: admin/infra/cron/backup_state.sh runs a real nightly off-box backup, but it only covers Site Factory's fleet.db, infra config, and API keys — grepped for any reference to pluscities.db or pluscities_clients/*.json and found zero. PlusCities' entire client database and per-client JSON records currently have no backup mechanism at all. Needs the same nightly off-box pattern the Site Factory backup already proves works, just pointed at PlusCities' own files too."],
                ['cap' => 'Site Live/Down badge per client', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => "A quick visual check — is this client's actual website up right now?",
                 'detail' => "Built 2026-11-24. admin/infra/lib/uptime.php already existed and did real work (HTTP/HTTPS probing, cert checking, DNS-over-HTTPS resolution) for the Site Factory fleet, but had never been connected to PlusCities clients at all. Reused directly — zero new checking logic — via infra_site_check()/infra_site_verdict(), deliberately the UNCACHED functions: the cached version (infra_site_check_cached()) stores results in Site Factory's fleet.db, which would have quietly re-coupled PlusCities data into that database, the exact kind of coupling pluscities.db was built separate specifically to avoid. Decided instead: a live check on every page load, no caching, no new storage — simple, and fast enough at today's client count (6 clients, ~3s total page load). Already surfaced one real finding live: elite-air-hvac.com, one of the 3 real pilot clients, shows \"Site: Down — could not resolve host,\" worth Scott checking directly."],
                ['cap' => 'Email alert when a client site goes down or SSL is expiring', 'roles' => 'Platform Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => "If a client's site actually goes down, something should tell you — not just show it next time you happen to open the dashboard.",
                 'detail' => "Split out 2026-11-24 from the row above as a deliberately separate, deferred piece — Scott's call: build the visual badge now, hold this for later. Needs an actual scheduled check (today's badge only checks when someone loads the client list page — fine for a glance, not a real alert system) plus a real destination email address, stored somewhere visible rather than a silent config value nobody remembers exists — there's a cautionary precedent already in this codebase (an old LPC alert script that never sent anything because its destination email was never configured)."],
                ['cap' => 'A real alert-email setting on the Settings page', 'roles' => 'Platform Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => "Somewhere to actually type the email address that should receive alerts.",
                 'detail' => "Split out 2026-11-24 alongside the row above — the natural home for this is the same Settings page that already holds the cancellation grace-period/cache-TTL fields built the same day (admin/settings.php), so it's visible and obviously either set or blank, not a silent file. Small on its own; only useful once the alert-sending row above is also built."],
                ['cap' => 'Terms of service / privacy policy / signup consent for agencies', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => "There's now something real saying what an agency is agreeing to when they sign up to resell this.",
                 'detail' => "Drafted 2026-11-24: terms.php and privacy.php now exist at the repo root (reachable at /terms.php and /privacy.php), standard SaaS shape, original content — not attorney-reviewed, clearly marked as a draft, with bracketed placeholders (legal entity name, governing state, contact email, effective date) still needing Scott's real values before going live. The privacy policy honestly names the real sub-processors this platform actually uses (Stripe, Anthropic, OpenAI, Cloudflare, Google Search Console) rather than a generic boilerplate list. Still missing, scoped out on purpose for this pass: an actual signup-consent checkbox wired into the agency-creation flow (agencies_save.php) — right now these are just linkable documents, nothing forces anyone to acknowledge them before an account is created."],
                ['cap' => 'Demo agency + clients built specifically for showing a prospect', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => "There's now something real to show when pitching this.",
                 'detail' => "Built 2026-11-24, through the real admin forms, not hand-authored JSON: \"Northstar Digital Marketing (Demo)\" (client_agencies/northstar-digital-marketing-demo.json) with 3 fictional clients in real cities, 2 published pages each — Lone Star Comfort Heating & Air (Austin + Round Rock, TX), Coastal Breeze HVAC Services (Tampa + St. Petersburg, FL), ClearWater Restoration Pros (Charlotte + Concord, NC). Kept separate from both the real pilot clients (Elite Air HVAC, Lonestar Restoration) and the QA suite's fixtures, per the reminder in this row's own prior text about not conflating the two."],
                ['cap' => 'Secrets/config hygiene: stale docs, placeholder values', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'A couple of small leftover placeholder settings got cleaned up.',
                 'detail' => "Fixed 2026-11-24: config.php's comment block no longer claims admin123 is the current password — it now says the login has already been changed, with instructions for setting a new one, without asserting what the current value is. CONTACT_EMAIL deliberately left as the hello@yoursite.com placeholder: confirmed this box's own root site.json is demo/placeholder content (fake phone number, no contact_form block present), not a real live site, so nothing here actually depends on it. Each deployed fleet site has its own separate config.php — this fix doesn't touch those; whichever ones are actually live with a contact form in use should be checked individually."],
            ],
        ],
        [
            'title' => 'Niche family taxonomy + per-family default page composition (2026-11-26)',
            'rows' => [
                ['cap' => 'Niche family taxonomy consolidated 6 to 4, new ~50-niche buildout roadmap', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Two business-type categories that turned out to be true duplicates of an existing one got merged, and there\'s now a real priority-ordered list of which new business types to build next, ranked by what agencies will actually pay for rather than build convenience.',
                 'detail' => 'outdoor-cleaning (byte-identical) and restoration (differed by exactly 2 fields, one of them dead code) were merged into home-trades; legal and professional-services stayed separate as their own families since neither has a real business type built in it yet to prove they should merge. Repointed the one real niche affected (water-damage-restoration) through the real save path, radius preserved, verified zero behavior change. New docs/pluscities-niche-roadmap.md ranks ~50 future business types by real agency purchase-demand; explicitly scoped restaurants/retail/single-location storefronts out of the Niche Library entirely — this platform\'s whole page model (one hub city plus every nearby city) doesn\'t fit a business with one real location. See the "Niche to Family" and "Family to Niche Blocks" tabs.'],
                ['cap' => 'Family to Default Blocks: a recommended smaller-than-the-pool default selection, all 4 families reviewed and SHIPPED', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Right now, once the near-universal content was made automatic, whatever optional content was left over is so short a list that every page ends up including all of it anyway — there\'s no real variety page to page. Fixed: a ranked shortlist per business type, pre-checked whenever a real agency builds a new page, that they can still freely swap out — so pages lean on what\'s genuinely most valuable by default, without anyone having to remember to pick it.',
                 'detail' => "Found while reviewing home-trades: after 5 near-universal block types were promoted to automatic-include, the remaining optional pool for home-trades shrank to exactly 6 items with a pick-cap of 6 — meaning there's no real choice happening, every page already gets the whole remaining list whether anyone picks anything or not. All 4 families (home-trades, legal, professional-services, medical-wellness) got a reviewed, ranked preference list in docs/pluscities-family-default-blocks.md, plus a family-x-block matrix (4 explicit buckets — Always/Default/Optional/Excluded, kept separate rather than collapsed to 2, since Always genuinely can't be swapped out and Default can). A second pass over legal found a real mistake in the first ranking: it justified 3 pool items using a real-estate-law example, but none of the 4 legal business types actually on the roadmap (personal injury, family law, DUI defense, estate planning) is real-estate law — reworked against the real 4. Then built for real, not left as a doc: 2 new family fields (happy_path_city_blocks[]/happy_path_service_blocks[]) that every real niche under a family inherits automatically with zero extra setup; a Niche Library admin form to edit all 4 buckets with real save-time validation (a typo'd or out-of-pool slug is rejected, not silently saved); the Add Page and New Client pickers now show a pre-checked 'Recommended' group above an 'Optional' one. Seeded all 4 real families' values through the real save function, not hand-edited JSON. One real bug caught and fixed while wiring the New Client wizard: its existing niche-switch handler unconditionally unchecked every checkbox as an anti-stale-pick safeguard, which would have silently defeated the new pre-checked defaults the instant the page loaded. Deliberately still deferred: the deterministic per-city variance picker (reusing the Safety Toolkit's proven per-domain deterministic-pick approach) and any per-niche override of a family's happy-path list — neither blocks this from working correctly today."],
            ],
        ],
        [
            'title' => 'Bulk page creation + Milestone 1 proof-of-pipeline (2026-11-26)',
            'rows' => [
                ['cap' => 'Bulk "multiple cities x multiple services" page creation, as a real background job', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Building out a new client used to mean one page at a time, by hand, even for a business type with 11 real services across 5 target cities. Now an agency can pick several cities and several services at once in the New Client wizard and every page gets built in the background, with live progress, while they do something else.',
                 'detail' => "Every resulting page uses its service's family happy-path blocks automatically (the row above) — no per-combo block picker, which was a deliberate simplicity call: Scott explicitly turned down a more complex design (services differing per city, blocks picked per individual resulting page) in favor of this one. Runs as a real detached background job, not inline in the request, since each page does real AI generation and a big batch can take minutes — reused the multisite fleet's own already-proven job-launch/liveness mechanism (includes/multisite/batch.php) rather than rebuilding a second one, since it already solved the hard bugs (an apache2 restart's cgroup kill taking a plain setsid job down with it; a recycled PID misreading as \"still running\"). Progress writes after EVERY single combo completes, not just at the end, so a multi-minute run shows real movement the whole way through. One real gap found and fixed while building it: the worker wasn't registering new cities on the client's own target-cities list the way the existing single-page-add screen already does — fixed before it shipped. Known gap, not yet built: this mode only has a UI entry point in the New Client wizard (new clients only) — there's no bulk-add-pages button for a client that already exists."],
                ['cap' => 'water-damage-restoration expanded 3 to 11 real services, with real validated keyword data', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'This niche only had 3 real business services to offer (water, fire, smoke damage) despite restoration companies commonly offering a lot more. Looked at a real competitor\'s site for ideas, checked real search-volume/competition data (not guessed), and added 8 more real, genuinely distinct services an agency can now build pages for.',
                 'detail' => "Added mold remediation, sewage cleanup, basement waterproofing, storm damage restoration (higher-volume additions) plus burst pipe cleanup, water damage inspection, toilet overflow cleanup, crawl space encapsulation (deliberately lower-volume, lower-competition long-tail picks, a known tradeoff since these sit closer to the core water-damage-restoration service and need real content work to stay distinct). Found and fixed a real bug doing this: the keyword-validation function had never actually worked for either real data provider it supports — it read the wrong field (an array index instead of the real keyword-string key both providers actually use) — so none of this niche's services had real validated search data despite the credentials being there the whole time. All 11 services now do."],
                ['cap' => 'Milestone 1 proven: one real niche, built through the new tooling, genuinely LIVE on a real client site', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'Everything above was proven for real, not just tested in isolation: wiped a real client\'s pages, rebuilt 4 of them from scratch using the new bulk tool, ran them through the exact same draft -> check -> approve -> publish steps any real page goes through, and confirmed they are now actually visible on that client\'s real live website — not a preview, not a local test copy.',
                 'detail' => "Used meade-restoration (the standing internal test client) since it already had a real, working connection to its real site. Deleted its existing pages on purpose (direct database cleanup — there's still no real \"delete a page\" feature in this system, a known gap, same class of gap client/niche delete had before those got built), then rebuilt 2 cities x 2 services fresh through the new bulk tool. All 4 passed the real 13-check content validator cleanly, got approved and published through the real functions, and were confirmed live on meaderestoration.com (a real, DNS-resolvable, publicly reachable WordPress site, not the internal QA fixture) with a direct screenshot — real site theme/navigation, real breadcrumbs, the real furniture (housing data chart, local housing stats) rendering correctly next to the new happy-path content blocks."],
            ],
        ],
        [
            'title' => '7th real niche (foundation-repair) + a gap found in the niche-build process itself (2026-11-28)',
            'rows' => [
                ['cap' => 'foundation-repair niche built (7th real niche) and a real client fully live through it', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'A new business type — foundation repair — can now be sold through PlusCities. 10 real services with real search-volume/pricing data (this turned out to be one of the highest-value niches built so far — some keywords here cost over $50/click for an advertiser), and one real client is already live on it with 15 published pages across 3 cities.',
                 'detail' => "Built through the documented process (Building a Niche Blueprint tab), home-trades family. All 10 services keyword-validated for real against DataForSEO — foundation repair itself: 60,500/mo volume, \$57.54 CPC. Client cornerstone-foundation-repair (Coastal Marketing) built through the real bulk wizard mode, happy-path blocks only: 5 services x 3 real DFW cities = 15 pages, 14 published clean on the first pass, 1 caught a genuine empty furniture block (climate_data) from the bulk run and was fixed by regenerating it for real, not by overriding the validator. Connected to a real live site (an existing WP Builder GeneratePress build) as its delivery host — the PlusCities Delivery plugin installed fresh, the client's domain field repointed to match (it drives canonical URLs/schema independent of the plugin's own API-key auth, so this had to match for real, not just the plugin being present) — confirmed live: real published pages, the hub page, and the floating Service Area pill all rendering correctly, plus a genuine plugin check-in recorded."],
                ['cap' => 'Real gap found in the niche-build process itself: a declared photo that was never sourced', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Every niche needs one real photo on file for its pages to show a hero image. The documented steps for building a new niche never actually said "and make sure that photo exists" — so it was possible to fully build a niche, build a real client on it, and publish real pages with nobody and nothing catching that the photo was missing, until someone looked at a live page.',
                 'detail' => "Found live on foundation-repair's own pages: image_slots.hero pointed at a file that was never created, and nothing in the build sequence checks for this — pluscities_resolve_image_url() just silently returns null, so every page rendered with no hero photo and no error anywhere. Audited the other 6 real niches directly (file_exists() against each one's own declared path) — all 6 already had their real file, so this wasn't a systemic library problem, just a one-off miss on this niche. Fixed both ways: sourced the real photo, and added \"source the image\" as an explicit required step (not just a mentioned field) in docs/pluscities-building-a-niche-blueprint.md's build sequence, so it can't be silently skipped on the next niche the same way. One more real finding sourcing that photo: an unqualified AI prompt reproduced a real competitor's (Groundworks) actual logo and van branding, strongly enough associated with this trade in the model's training data to come through unprompted — caught by actually looking at the generated image before saving it, regenerated clean with explicit no-logo/no-brand-name constraints, now a documented requirement for any future niche photo."],
                ['cap' => 'A second WP Builder theme (GeneratePress) shipped, and a WP Builder site connected to a real PlusCities client', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'The demo-site builder tool previously only ever used one WordPress theme (Astra). It can now use a second (GeneratePress), and — new capability — an already-built demo site can be turned into a real PlusCities client\'s actual live website instead of always needing a separate site stood up just for that client.',
                 'detail' => "wpb_create_site() previously hardcoded 'astra' as a literal string; gained a real \$theme parameter (default 'astra', zero behavior change for every existing caller). Built and verified a real 5-page GeneratePress site, demo-foundationrepairco.q111.xyz — confirmed the theme actually activated and the page rendered clean with no leftover-chrome issue the way Astra originally had. Also found and fixed a real DNS gap along the way: wpb_create_site() provisions the vhost and content but never adds the site's public DNS record — confirmed via 4 independent public resolvers before concluding it was a real gap, then fixed via the existing Namecheap DNS module (q111.xyz turned out to be on Namecheap's own DNS, not Cloudflare)."],
            ],
        ],
        [
            'title' => 'Block Library: a block-first editing screen (2026-11-28)',
            'rows' => [
                ['cap' => 'Block Library — view and edit which families a block belongs to, from the block\'s own side', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Until now, the only way to change which content blocks a business type can use was a plain text box where you had to type the exact internal name of each block, with no list to check against. Now there\'s a real screen listing every block with a checkbox per business-type family — check or uncheck instead of typing.',
                 'detail' => "New admin/pluscities_blocks.php, super_admin only, Build Tools nav next to Niche Library. Not a new data model — it edits the exact same family default_city_blocks/default_service_blocks arrays Niche Library already does, just block-first instead of family-first, reading the real existing catalog (includes/pluscities_block_catalog.php, the same source the agency-facing pickers use) as its row source. Scoped deliberately to pool-block MEMBERSHIP only, not always-on/happy-path ranking (stays on Niche Library's form — a bigger decision than a simple toggle). Spine shown read-only (universal, nothing to toggle). Furniture shown read-only with an explicit per-piece reason why: Area Map/City Info/Safety Toolkit render unconditionally regardless of niche; Housing Snapshot/Climate Chart aren't independently toggled, they piggyback on the housing_stock/climate_data pool blocks (already covered indirectly); Climate Chart has a second climate_chart_ids[] layer on top. Verified via a dry run against real home-trades family data (resubmitting its current state round-tripped byte-identical) and direct render-logic checks (all 4 families, 18 blocks, matching documented pool membership) before ever pointing it at a real write — deliberately did not do a live toggle-and-revert test, since a family change affects every real client under it at once."],
            ],
        ],
        [
            'title' => 'Soil & Foundation Snapshot: 5th furniture piece, real USDA data (2026-11-28)',
            'rows' => [
                ['cap' => 'Soil & Foundation Snapshot furniture, live on foundation-repair pages', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'Foundation-repair pages now show a real card with the actual soil type and shrink-swell risk (the real cause of most foundation problems) for that specific city, pulled from a real federal government soil survey — not generic text. Two nearby Texas cities tested live came back genuinely different (one moderate risk, one low), so this is real differentiation page to page, not a templated filler.',
                 'detail' => "New admin/infra/lib/soil_data.php (USDA Soil Data Access API), new includes/pluscities_soil_snapshot.php (generate/render split, same discipline as every other furniture piece). No new caching mechanism — reuses the existing generic dataset cache (pluscities_dataset_get(), already caching Census/NOAA data) via one new provider branch, since this is a handful of real numbers, not an image to rasterize like the other 4 furniture pieces. Gated via a new wants_soil_snapshot niche field, true only on foundation-repair — the first furniture piece gated per NICHE rather than per family or via a pool-block pick. 2 real bugs caught live before reaching a real page: pluscities_niche_resolved() hadn't been updated to pass the new field through (an explicit whitelist, not a generic merge) — found because the real backfill failed outright, not silently; and the new CSS didn't show on the real site until a second site_rev bump, since the WP plugin's fetch cache had already been primed by the content-only bump that came first."],
                ['cap' => 'Soil Snapshot: real sibling-city cross-reference, scoped entirely within the one block', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'When two nearby cities a client serves genuinely sit on the same soil type, the soil card on each page now links to the other one\'s real page — a real reason-based internal link, not decoration, and only ever shown when there\'s an actual page to send someone to.',
                 'detail' => "Scoped conversationally before any code: confirmed this extends the existing furniture piece rather than needing a new block type, and that a generic \"related page\" link already exists platform-wide (the service_area spine block) — what was missing was specifically a DATA-justified link, which only a niche with real comparable city data (soil, today) can honestly produce. Built entirely inside includes/pluscities_soil_snapshot.php, by explicit instruction (\"the scope of the block should be kept within the block if possible\") — the two render call sites only pass 2 more parameters they already had in scope, no comparison logic lives anywhere else. Pure local comparison against already-cached data (no new fetch/cache/network call): matches on the real SSURGO mukey (now persisted; was already computed, previously discarded) and only links to a sibling city with a confirmed real live page for the same service. Verified against the exact real case this feature's own research started with: Highland Village and Corinth's already-confirmed matching soil now produces a real live cross-link between their two real published pages; Flower Mound's different soil correctly shows none."],
            ],
        ],
        [
            'title' => 'Client wizard + maintenance-screen simplification pass (2026-11-29)',
            'rows' => [
                ['cap' => 'New Client Wizard: real search/radius city-picker, required-field markers, expandable review rows', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Building a new client used to mean typing a city name and hoping it matched something real. Now you search for a real city (or find every city within a mile radius of one) and pick it from a real list — same tool the Sales prospecting page already used.',
                 'detail' => "admin/pluscities_clients.php's Step 3 (renamed \"Cities & Services\"; mode radios renamed \"Single city\"/\"Multiple cities\") replaced free-text first_city_id/bulk_cities inputs with a real picker: search-and-add plus \"find cities near an anchor\" with a mile-radius filter. Reused (relocated, not duplicated) the Sales tool's existing city-lookup functions into admin/infra/lib/cities.php as the shared home. Single-city mode now locks the picker once one city is added, instead of letting several stack when only the first is ever used. Review step's Cities/Services rows are click-to-expand, showing real labels instead of just counts. Every genuinely-required field now has a red asterisk + legend. A rejected submission (e.g. a duplicate domain, below) now repopulates the plain Step 1/2 fields instead of wiping the whole form."],
                ['cap' => 'Client Overview: API Key and Download Plugin popups, fixing a real bug along the way', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Getting a client\'s plugin set up used to mean knowing where the API key file lived on the server. Now there\'s a button that shows the key with one click, and a second button that walks through installing the plugin step by step.',
                 'detail' => "Two new popups on admin/pluscities_client_overview.php: API Key (fetches the real key via a new access-controlled GET endpoint, copy-and-close) and Download Plugin (install-steps walkthrough with the real download inside it). Building the second popup surfaced a real live bug: the download link had been passing ?client_id= but pluscities_plugin_download.php only ever reads ?agency_id= — silently 404'd for any Platform Admin viewing any client (agency-role users had accidentally worked via a session fallback). Fixed by passing the client's real agency_id."],
                ['cap' => 'Domain-uniqueness check on client creation, and a Restore button for deleted clients', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Two different clients could accidentally be set up pointing at the exact same website with no warning — whichever one\'s key happened to be installed in WordPress would silently win, and the other would never show up. Found this for real, not hypothetically, and fixed both the cause and the cleanup: new clients can no longer collide on a domain, and a deleted client can now be restored with one click instead of needing someone to move files on the server by hand.',
                 'detail' => "A real client (cornerstone-foundation-repair, plugin already installed+working) got soft-deleted mid-session and replaced by a different new client (test-2) pointing at the exact same domain — found only because the site kept showing the wrong client's content. Client creation (admin/pluscities_clients_save.php) now rejects a duplicate domain, naming who already has it. A new \"Deleted Clients\" list + one-click Restore (admin/pluscities_clients.php, Platform Admin only) reverses a soft-delete exactly — blocked if the id/domain would newly collide with an active client."],
                ['cap' => 'A page\'s first Approve click can no longer fail on validation that nothing ever ran', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Every brand-new page\'s very first "Approve" click was failing with a "validation is stale" error — even though nothing had actually gone wrong, the system just hadn\'t ever checked yet and didn\'t say so clearly. This is now fixed at the root: the system automatically re-checks a page every time it changes, so Approve only ever fails for a real content problem.',
                 'detail' => "pluscities_create_page() never called the validator, so a brand-new page's validation_json was NULL — pluscities_approve_page()'s guard (hash_checked_against !== draft_hash) was therefore always true for a new page. Fixed at the one real choke point: pluscities_touch_page() (called by every page mutation already) now re-runs the validator every time it recomputes the hash — confirmed it's the only place draft_hash is ever written, so this is structurally permanent, not a patch on the one path that happened to surface it. Verified live: 4 real pages pushed through approve→client-approve→publish with zero validation errors."],
                ['cap' => '10 smaller real bugs and usability fixes from the same review', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'A full review of the client-creation and client-maintenance screens (Overview, Business Info, Photos, Pages, the wizard) turned up 10 smaller real problems — all fixed the same session, each explained in plain English and approved before being built.',
                 'detail' => "Business Info: a price-validator bug that always flagged a client's own supplied price as \"invented\" (compared a bare \$150 against the client's whole typed range as exact text — fixed by extracting the real dollar amounts first); Price Ranges moved from comma-separated to one-per-line so a range containing its own comma stops mis-splitting; \"years in business = 0\" no longer silently saves as blank (both here and in the wizard); gained a Service Radius field (radius_minutes had no edit home anywhere before this). Overview/Business Info now fall back to a \"choose a client\" picker on a bad/missing client_id, matching Photos' existing behavior. Wizard: Service field's required marker is now actually enforced server-side (a bad value still falls back, but now says so instead of staying silent); dead required-toggling JS removed from 2 fields that were already exempt from that kind of check. Pages list: bulk Approve/Publish now warns before submitting if a selected row is already failing validation. The byte-identical CSS copy-pasted across all 7 client-workspace screens was consolidated into one shared location. admin/pluscities_page.php (the one client-scoped screen with no way back to Overview/Pages) gained the same subtab bar every other screen already had."],
            ],
        ],
        [
            'title' => 'Bulk-job visibility, Pages list Validate action, wizard mode toggle removed (2026-11-29)',
            'rows' => [
                ['cap' => '"Building pages in background" banner — on the client itself, and now agency-wide', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Building several pages at once happens in the background so you don\'t have to sit and wait — but there used to be no way to check on it again once you navigated away from the one-time progress screen. Now a client\'s own Overview page shows a live "building pages" banner whenever one is running, and the agency-level overview shows one for every client that has a job running at the same time.',
                 'detail' => "New pluscities_active_bulk_run(\$client_id) finds a client's own active job by scanning its runs directory directly (no run_id needed in advance). pluscities_active_bulk_runs_for_agency(\$agency_id) extends this agency-wide — more than one client really can have a job running at once, nothing serializes different clients' jobs against each other. Found along the way, not fixed (separate, pre-existing issue): Agency Overview's own client COUNT still reads the old retired LPC client list, not real PlusCities clients — the new banner code reads the real data correctly, the old count just hasn't been touched yet."],
                ['cap' => 'A real API-key-swap edge case found and fixed live', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Changing which client a demo WordPress site is connected to (by updating its API key) is supposed to force the site to refresh everything it shows. For a client that had never had a page published yet, that refresh silently never happened — the site kept showing the PREVIOUS client\'s content even though the new key was confirmed correct.',
                 'detail' => "The WordPress plugin resets its own 'last seen' counter to 0 on a key change specifically to force a resync — but that only works if the new client's real counter is already above 0. A never-published client's counter is also genuinely 0, so the comparison silently no-ops. Worked around by bumping the real client's counter past 0 by hand, the same bump every other content-changing action in this system already does automatically — confirmed live the site then correctly refreshed."],
                ['cap' => 'Bulk page actions no longer drop you out of the client you were viewing', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Approving, publishing, or unpublishing a batch of selected pages used to bounce you out to a list of every page across every client, losing whatever client/city/service you had been filtered to — reported directly: "I work on some pages, press enter, and it takes me to all the pages."',
                 'detail' => "The bulk-action form simply never submitted the client/city/service filter you were viewing, and the save handler's redirect never included it either. Fixed by giving the bulk form the same 3 hidden fields the filter dropdowns already had, and rebuilding every redirect from exactly what was submitted."],
                ['cap' => '"Validate selected" bulk action added to the Pages list', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'A page showing a red "failing" dot had no way to re-check it except opening that one page individually — now you can select several pages and re-check them all at once.',
                 'detail' => "Still useful even though pages auto-validate on every edit now (an earlier fix this session): the validator also reads client-level facts (banned phrases, price ranges, service radius) that can change via Business Info without touching any page's own content, so a page can go stale relative to new facts with no other way to catch it in bulk."],
                ['cap' => 'Wizard\'s "Single city"/"Multiple cities" choice removed', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Building a new client used to force you to decide up front whether you were building one page or several, before you\'d even picked a city. Now you just pick cities (one or many) and services (one or many) — the system figures out on its own whether that means building one page right away or several in the background.',
                 'detail' => "That choice only ever existed because the two paths genuinely work differently behind the scenes (one page builds instantly; several hand off to a background job so the browser isn't stuck waiting minutes) — not something the person creating the client should have to know or decide. The system now computes which path applies from the actual number of cities x services picked. The block-topic picker (choosing exactly which content blocks a page gets, instead of the niche's recommended defaults) still only appears for the exactly-one-page case — unchanged, by explicit request, to keep this a scoped simplification rather than a bigger redesign."],
            ],
        ],
        [
            'title' => 'Add Page / Service Area Page safety hardening; a real climate-chart niche gap found and fixed (2026-11-29)',
            'rows' => [
                ['cap' => 'Add Page: free-text City ID replaced with a validated city search, plus a create-page confirm summary', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Adding a page to an existing client used to mean typing a city name with nothing checking whether it was real — a typo silently created a page for a city that didn\'t exist, and every map/chart/info piece on it would just render blank with no error. Now you search for and pick a real city, the same way the New Client wizard already works, and you get a one-screen summary to review before the page is actually created.',
                 'detail' => "Replaced the bare City ID text input with a type-ahead search reusing the exact same lookup the New Client wizard's city picker already calls (pluscities_clients_save.php?action=search_cities, admin/infra/lib/cities.php) — no second implementation. pluscities_page_add_save.php also re-checks the posted city_id against the real cities table server-side, so a bypassed or replayed request can't recreate the same gap the picker closes on the client side. A confirm() dialog now summarizes City/Service/block-topic counts before \"Create Page\" submits."],
                ['cap' => 'Service Area Page: one risky Save button split into two, with confirm guards on the two fields that can actually break a live page', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This screen let you turn a live page off, or change its URL, with the exact same one-click Save button used for editing ordinary text — both of those can surprise a visitor immediately, with no undo. Now Page Settings and Content save independently, and the two risky changes (disabling the page, changing its URL) ask you to confirm first, but only when the page could realistically have real visitors today.',
                 'detail' => "Called out directly as \"a very dangerous screen… one wrong click and things happen that may surprise the user.\" Split into \"Save Page Settings\" (enabled/url_base_path/slug_pattern/prefix_service_pages/pill) and \"Save Content\" (top_text/footer_text/hub_city_format) — the save handler now merges each half onto the existing hub_content record instead of rebuilding it wholesale, since each form only posts its own fields. Added a confirm() when unchecking \"enabled\" (warns it 404s the page immediately) and a confirm() when changing the slug while the page is enabled AND the client has a domain set — the same live-traffic bar the per-page Slug field already used, just extended to a screen that had no guard of any kind before."],
                ['cap' => 'A real, live bug found and fixed: foundation-repair pages were silently generating zero climate charts', 'roles' => 'All', 'status' => 'complete',
                 'simple' => 'Every page on the foundation-repair niche (built the day before) was supposed to show 6 real weather/rainfall charts, and showed none — nothing errored, nothing logged, it just silently never happened. Found by comparing a real live page against a real competitor\'s page and noticing the charts were simply missing.',
                 'detail' => "includes/pluscities_climate_chart.php keeps a SEPARATE hardcoded table (PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS) mapping each niche to an old-system chart-folder name — the niche's own blueprint can list climate_chart_ids correctly and still generate nothing if this second table was never updated, which is exactly what happened to foundation-repair (only 2 entries existed before this fix: water-damage-restoration, hvac). Fixed by adding foundation-repair → water-restoration (verified all 6 of its configured chart types already have real definitions in that folder, reusing existing chart math rather than building anything new), then backfilled both of the one real client's cities and bumped its site_rev so the live site picks up the charts. Added as a new required step in the niche-building process doc, since nothing in the documented build sequence or the admin form would have caught this otherwise."],
                ['cap' => 'A broader audit for the same failure shape across the rest of the codebase', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'Since one hardcoded per-niche table silently broke a whole niche\'s charts, a read-only sweep looked for other tables with the same shape — a few real findings, none needing immediate code changes.',
                 'detail' => "4 findings: (1) the real underlying risk isn't one table, it's pluscities_niche_resolved()'s own hand-maintained whitelist of which blueprint fields get passed through at all — already bit once before (wants_soil_snapshot) and will bite again on the next new field someone adds, unless remembered; logged as a standing caution, not a bug today. (2) dental-practice has the identical climate-chart-table gap, but it's currently harmless (its climate_chart_ids is empty) — asked directly whether to pre-emptively fix it anyway, explicit answer was no, \"dental is not a focus right now.\" (3) PlusCities' own marketing site has no foundation-repair example and its \"dental\" entry's slug has drifted from the real niche_id — lower priority, not yet actioned. (4) one more hit turned out to be confirmed dead code from the old retired Site Factory/LPC system, zero callers — noted so nobody re-investigates it later."],
            ],
        ],
        [
            'title' => 'Block Library visual rework, Add Page rebuild, Pages research action (2026-11-30)',
            'rows' => [
                ['cap' => 'Block Library: rotated column headers, read-only family column on Niche Overrides, Furniture promoted to a real 4th visible area', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'The Block Library\'s big grid of blocks x families/niches was running out of horizontal room as more niches got built. Column headers now run vertically (90°) with narrower columns so more fits on screen at once, and the per-niche override panel now shows which family a niche belongs to right alongside its own denylist, instead of that only being visible on a different screen. The separate "Furniture" section (map/photo/charts, the pieces that were never checkboxes) also got a real fix: a missing Soil & Foundation Snapshot row in its static table, and a new table showing which niches actually have Safety Toolkit / Soil Snapshot / Climate chart types turned on, side by side.',
                 'detail' => "admin/pluscities_blocks.php. Column-header rotation + narrower columns is pure CSS/markup, no data model change. The Niche Overrides panel's family column is read-only — it's informational context for the niche-level denylist editor, not a second edit surface. The new per-niche Furniture breakdown table (Safety Toolkit via niche.safety_toolkit_items, Soil Snapshot via niche.wants_soil_snapshot, Climate chart types via niche.climate_chart_ids[], one column per niche, all read-only) sits below the existing static Furniture-explainer table, which itself had been missing a row for Soil & Foundation Snapshot since that furniture piece shipped 2026-11-28 — found and fixed in the same pass."],
                ['cap' => 'Add Page rebuilt: same city/service picker as the New Client wizard, no block-topic picker, closes the "no bulk-add-pages for an existing client" gap', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'Adding pages to a client that already exists used to mean one city, one service, at a time, with its own manual block-topic picker. It now works exactly like building a new client: pick cities (search, or find every city within a radius of an anchor), pick services (with the same new "Select all" checkbox the wizard also gained), and the niche\'s happy-path blocks decide the rest automatically — no block-picker screen anywhere anymore. One combo still creates inline; more hands off to the same detached bulk job the wizard already uses.',
                 'detail' => "admin/pluscities_page_add.php + admin/pluscities_page_add_save.php, reusing pluscities_bulk_create_pages_launch() (includes/pluscities_lifecycle.php) for the multi-combo case — no second bulk-job implementation. This closes the gap this roadmap itself logged on 2026-11-26 (\"Bulk page creation + Milestone 1 proof-of-pipeline\" section): \"this mode only has a UI entry point in the New Client wizard (new clients only) — there's no bulk-add-pages button for a client that already exists.\" An existing client can now build out several cities x several services at once the same way a brand-new one can. The separate, still-open \"Add service retroactively expands across every existing city\" question (Pages & content roadmap section, Platform Admin audit) is unrelated and still untested."],
                ['cap' => 'Pages list grouped by city, bulk Delete added, and a real Researched-dot bug fixed', 'roles' => 'Platform Admin, Agency Admin, Agency Editor (Delete: Platform Admin/Agency Admin only)', 'status' => 'complete',
                 'simple' => 'The Pages list now groups rows under one header per city, each with its own checkbox and its own Researched indicator, instead of one long flat table. A real bug in that indicator was found and fixed: it used to also light up green just because a city had Census/USDA/NOAA data on file — data that\'s fetched automatically for every city regardless of whether anyone has ever actually researched anything — so it was claiming "researched" for cities nobody had researched at all. It now only means a real, active fact card exists. Pages can also now be permanently deleted in bulk, with a type-DELETE-to-confirm safety step, closing a gap this system has had since before client/niche delete existed.',
                 'detail' => "admin/pluscities_pages.php. Researched-dot fix: previously (active fact_cards > 0) OR (datasets > 0) at both city-group and per-row level; now only an active fact_cards row counts, confirmed wrong-before via a direct DB query on keller-tx (0 fact_cards, 3 datasets, dot showing green pre-fix). Bulk Delete: new pluscities_delete_page() (includes/pluscities_lifecycle.php) removes a page's blocks/revisions/page row and bumps the owning client's site_rev; gated to super_admin/agency_admin both in the UI (the button simply doesn't render for agency_editor) and server-side in admin/pluscities_pages_save.php's own role check — not just hidden. Closes the gap logged in the 2026-11-26 Milestone-1 roadmap row (\"there's still no real 'delete a page' feature in this system, a known gap\") and the one example audits before this used direct DB cleanup to work around. Bulk bars reorganized into explicit \"Pages:\"/\"Cities:\" rows with a mutual-exclusion \"Select all\" toggle (checking one disables the other group), with a City/Service filter row above the table."],
                ['cap' => 'Research action built from zero callers: SERP auto-discovery + background job, restored behind an explicit button only', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'There has never been any working "go research this city" button anywhere in the current codebase — the old LPC button this is modeled on was deleted in the Stage 3 retirement, and nothing replaced it. There now is one: select cities on the Pages list, click Research, and the system automatically finds and cites a real source for whichever of 6 topics (permits, HOA, seasons, hazards, neighborhoods, utilities) that city doesn\'t already have, running in the background with its own progress screen and "Researching…" banners.',
                 'detail' => "Restores the SERP-based source-finder (infra_serp_find_sources()/infra_serp_resolve_redirect()/infra_serp_official_domain_score(), admin/infra/lib/serp.php) and research catalog (pluscities_research_catalog(), includes/pluscities_research.php) from the 2026-11-29 auto-research feature (commit 1602bc8f) that was fully reverted the same day (c0802bb7) after real production testing showed it averaging ~85 sec/page — that version called the finder automatically during page creation whenever a driver's fact was missing. This restoration wires the exact same finder to an explicit \"Research selected cities\" button ONLY, never to page creation or any build path — the distinction that makes it safe to bring back. New: pluscities_research_city_topic()/pluscities_research_city_all_topics() (force param properly supersedes an old active card instead of duplicating it), a real detached background job mirroring the page-build wizard's own mechanism (includes/pluscities_research_cli.php, pluscities_research_launch()/pluscities_research_job_status()/pluscities_active_research_run()/pluscities_active_research_runs_for_agency()), a progress screen + poller (admin/pluscities_research_progress.php/_status.php), new banners on Client Overview and Agency Overview, and a save handler (admin/pluscities_research_save.php) with an auto mode (default) and a manual one-topic/one-URL override tucked behind Advanced. A real content-quality bug was found and fixed along the way: a keller-tx/permits run cited a real, right-city, but irrelevant permit sub-category (\"construction permits for electronic access control systems\"); fixed by tightening pluscities_research_run()'s extraction prompt with an explicit relevance rule, then re-verified the tightened prompt correctly rejects bad candidates. Important honesty note: every verification this session was a php -l check, a direct CLI function call as www-data, or a direct SQL query against fact_cards/blocks — real evidence, but nobody has clicked the actual Research button in a browser yet, watched the progress screen, or confirmed the banners render live. See the new Research tab for the full writeup, including the still-open gap that only 6 of 14 real research topics have a catalog entry (cited_expert_guidance's topic, authority, is among the 8 missing)."],
                ['cap' => 'Competitor comparison: our own live demo page vs. a real competitor\'s page — several real, unfixed gaps found', 'roles' => 'n/a', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'Fetched a real competitor\'s foundation-repair service-area page and our own live demo page for the same kind of page (Keller, TX) side by side. Verdict: the competitor\'s page is clearly better today. None of the findings below are fixed yet — this is a punch list, not a changelog of work done.',
                 'detail' => "Compared avenuefoundationrepair.com/service-areas/highland-village (real competitor) against demo-foundationrepairco.q111.xyz/service-area/keller-tx/foundation-repair (our own live demo, fetched via curl). Findings, none fixed: (1) a real, live, confirmed bug — the footer's Services list literally prints the word \"Array\" six times instead of real service names, a PHP array echoed without looping/imploding, found in the raw page HTML. (2) real nearby-city distance data already exists (confirmed in the Area Map image's own alt attribute — \"Westlake 3.8 miles away, Watauga 4.5 miles away…\") but is invisible to a human reader, never rendered as visible page text. (3) the FAQ's permits citation is still the known-bad one from the Research row above — force re-research didn't find a replacement this round. (4) no real visual (chart/diagram) renders on this specific page despite the codebase having climate/housing/soil chart capability — not yet investigated why this service+city combo's driver plan isn't filling that visual slot. (5) the biggest/deepest gap: no neighborhood-/sub-area-level specificity in the soil/geology write-up — the competitor splits named neighborhoods (Highland Shores vs. Doubletree Ranch) with distinct soil behavior; our page writes one generic paragraph for the whole city. What we already match/beat them on, not a gap: real cited Census ACS + USDA soil data (comparable rigor to their Census citation), and third-party trust links (NAHB/NSPE/BBB) that they don't have."],
            ],
        ],
        [
            'title' => 'Role model & permissions',
            'rows' => [
                ['cap' => '5-role model (Platform Admin / Agency Admin / Agency Editor / Client Approver / Client Viewer)', 'roles' => 'All', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'major',
                 'simple' => 'This means giving different types of users — owner, agency staff, client — their own separate logins and permissions.',
                 'detail' => "Only 3 roles exist on the live LPC engine today: super_admin, agency_admin, end_client — no Agency Editor, no Approver/Viewer split, one shared login per agency/client. Agency Editor is now REAL on the new PlusCities content-engine rewrite (2026-11-21): genuine per-person accounts (includes/pluscities_users.php), a Team admin screen (admin/pluscities_team.php) to add/remove them and assign specific clients, a real agency-level \"can Editors publish\" toggle, and real session/auth wired through the shared agency_login.php. Client Approver/Viewer still don't exist on either engine. Retention, not launch-blocking: a single shared login can carry a first pilot agency through; this matters once agencies have their own staff to onboard."],
                ['cap' => 'Self-Managed Client (client upgraded to Editor rights on own site)', 'roles' => 'Client Approver', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate',
                 'simple' => 'This would let a client who wants more control edit their own site directly.',
                 'detail' => 'No such flag exists in the client data model. Needs a self_managed toggle plus a scoped-to-one-client version of Editor permissions. Differentiator: a nice upsell path once a client wants more control, not something a first agency sale needs.'],
                ['cap' => 'Server-side permission checks on every endpoint, not just hidden in the UI', 'roles' => 'All', 'status' => 'complete',
                 'simple' => 'This means the system double-checks who you are before letting you do anything, not just hiding buttons you shouldn\'t see.',
                 'detail' => "Fixed 2026-11-24, the real remaining gap (an earlier correction the same day found it: Agency Editor's assigned_client_ids restriction was enforced on writes but not on the list/read views in pluscities_clients.php, pluscities_pages.php, and pluscities_photos.php). Applied the exact filter pattern already proven correct on pluscities_dashboard.php (pluscities_actor_can_access_client() per client, not just the agency-level list) to all 3. Verified live with a real restricted editor, not just read in source: created a test Agency Editor assigned to exactly 1 of 3 demo clients, logged in directly (not impersonation) as that editor, and confirmed all 3 screens showed only the assigned client — plus a direct negative test, editing the URL to try to view a non-assigned client's photos, which correctly fell back to \"Choose a client\" instead of leaking anything. Test editor deleted afterward."],
            ],
        ],
        [
            'title' => 'Pages & content',
            'rows' => [
                ['cap' => 'View pages, including drafts', 'roles' => 'Platform Admin, Agency Admin, Agency Editor, Client Approver, Client Viewer', 'status' => 'complete',
                 'simple' => 'This means being able to see a page before it\'s finished, not just after it\'s already live.',
                 'detail' => "Already complete for Platform Admin/Agency Admin/Editor — full draft/published matrix in the client workspace. Fixed 2026-11-24 for the End Client role too, deliberately kept simple: client_portal.php now lists every page regardless of status (draft/approved/live/unpublished) with an honest status pill, and a new client_portal_page.php shows a page's real content, block by block, strictly read-only. Verified live, including a real security check — tried loading a different client's page_id while impersonating this one, correctly redirected away rather than leaking it. What this does NOT do, on purpose: no Approve/Reject button anywhere on it — the separate \"Client Approver\" role with real approval rights still doesn't exist (see \"Client approve / request-changes step\" below); this row was specifically about viewing, not approving."],
                ['cap' => 'Generate pages (new city × service combos)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This is the system automatically writing a new page for a city and service.',
                 'detail' => 'Adding a target city auto-drafts real AI content for every service at that city.'],
                ['cap' => 'Edit block text, titles, meta', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This is editing the actual words and images on a page by hand.',
                 'detail' => 'Full field editor per block type, plus SEO title/meta/keywords.'],
                ['cap' => 'Lock / unlock blocks or pages', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This protects a page\'s content from being accidentally changed.',
                 'detail' => "Built and verified live 2026-11-24. Block-level lock already existed (pluscities_set_block_lock(), per-block Lock/Unlock button on admin/pluscities_page.php). Added the missing whole-page convenience: Lock All / Unlock All buttons next to Publish/Unpublish, wired to a new lock_all/unlock_all action in admin/pluscities_page_save.php that loops the same proven per-block function over every block on the page — no new locking architecture. Protected by the same single access-control choke point as every other action on that endpoint (pluscities_actor_can_access_client() by page_id), confirmed with a real bad-page_id request rejected before touching this code. Verified against a real 13-block demo page: Lock All → all 13 rows locked in the blocks table; Unlock All → all 13 unlocked; buttons render correctly in the page UI."],
                ['cap' => 'Regenerate with an instruction field ("make it shorter")', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would let someone tell the system how to rewrite a page instead of it rewriting the same way every time.',
                 'detail' => 'Regenerate (single page) and bulk refresh (checked pages) both exist, but neither takes a free-text instruction — every regenerate reruns the same fixed prompt template. Retention: the fixed-prompt regenerate already produces a usable draft; a steerable instruction field is a quality-of-life upgrade, not a blocker to a first sale.'],
                ['cap' => 'Roll back to a previous version (diff view)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This lets someone undo a mistake and go back to an older version of a page — and see what actually changed before they do.',
                 'detail' => "Built and verified live 2026-11-24. Version history and rollback already existed (revisions table, pluscities_rollback_page()); added the missing piece: a read-only Compare screen (admin/pluscities_page_diff.php), linked from a new \"Compare to current\" button next to every past revision on admin/pluscities_page.php. It walks the old revision's block snapshot against the page's current blocks position by position — identical content_json is shown as a one-line \"unchanged\", a changed block shows old vs. new content side by side, and blocks added or removed since that revision are labeled as such. No new tables, no change to rollback's own behavior. Verified against a real 13-block demo page: with no changes since revision #1, all 13 showed unchanged; after editing one block's body text, 12 stayed unchanged and the edited block correctly showed \"Changed\" with the real old and new text; rolled the test edit back and re-approved to leave the demo page exactly as it was."],
                ['cap' => 'Swap / upload images with alt text', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This is adding or changing the pictures on a page.',
                 'detail' => 'Manual upload or AI-generate per service on the live LPC engine, real alt-text fields, WebP output, lazy-loading below the fold. The new PlusCities rewrite uses a different, cheaper mechanism (2026-11-21): one real AI-generated stock photo per niche image slot, shared by every client in that niche; a client\'s own logo + brand color produce a branded version once per client (AI recolor via openai_images_edit() + the real logo composited with plain GD — the edit API only takes one reference image, so it can\'t reproduce an exact logo), cached and reused on every page rather than regenerated per page. A simple non-technical "Photos" screen (admin/pluscities_photos.php) lets the client accept the branded default or upload their own real photo per slot, with no scope/cache vocabulary exposed.'],
            ],
        ],
        [
            'title' => 'Workflow',
            'rows' => [
                ['cap' => 'Agency approve step', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This is the agency\'s own sign-off before one of its pages is allowed to go live.',
                 'detail' => "Built 2026-11-24, after finding this row stale (it previously described the old LPC engine's deleted two-stage gate). Real, simpler, working gate instead: agency.requires_approval_gate (the switch on Settings, previously dead code with nothing reading it) is now actually enforced inside pluscities_approve_page() — when on, an Agency Editor can't approve their own page, only an Agency Admin or Platform Admin can, same shape as the existing editor_can_publish check on publish. Verified by direct code read (same pattern already proven live for publish); not separately re-tested via a live Editor login this session."],
                ['cap' => 'Client approve / request-changes step (per-client toggle)', 'roles' => 'Client Approver', 'status' => 'complete',
                 'simple' => 'This would let the actual client approve a page before it goes live.',
                 'detail' => "Built 2026-11-24, approve-only for v1 (no \"request changes\" yet — scoped out on purpose, see below). Real per-client toggle (client.requires_client_approval, off by default, a \"Turn On/Off Client Approval\" button on each client's row in pluscities_clients.php, Agency Admin/Platform Admin only). When on, an agency's approve action routes a page to a new pending_client_review stage instead of straight to approved — pluscities_publish_page() already refuses anything that isn't exactly \"approved,\" so this blocks publish automatically, no changes needed there. The client's own portal (client_portal.php/client_portal_page.php) shows a \"Needs Your Approval\" page with the real content and one Approve button. Verified fully live end to end on a real demo page: toggled on, agency-approved into pending_client_review, confirmed Publish correctly rejected, impersonated the client, saw the approval banner, approved it as the client, confirmed Publish then succeeded — plus two negative tests: re-approving an already-approved page is rejected, and trying to approve a different client's page while impersonating this one is blocked. Still missing, a real but smaller gap: no \"Request Changes\" action — a client who doesn't like a page today just has to contact their agency directly, there's no in-app rejection-with-a-note flow (that needs a notes/messaging concept that doesn't exist anywhere in this app yet)."],
                ['cap' => 'Publish / unpublish', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This is making a page go live, or taking it back down, one page at a time.',
                 'detail' => "This row was stale — re-verified live 2026-11-24, not just read in the source. pluscities_unpublish_page() (includes/pluscities_lifecycle.php) is real, wired to a real \"Unpublish\" button on admin/pluscities_page.php, and actually works: confirmed with a real round trip against a demo client's live WP-plugin-facing feed (admin/pluscities_sync.php) — a page disappeared from the live manifest the moment Unpublish was clicked, the client's OTHER page was unaffected, and re-publishing brought it back. Whoever wrote this roadmap row either checked before this was built, or missed it — either way, the all-or-nothing API-key kill switch was never the only option."],
                ['cap' => 'Bulk unpublish + filter the bulk list by city/service', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This lets someone handle many pages at once instead of one at a time, and narrow the list down first.',
                 'detail' => "Built and verified live 2026-11-24. Added \"Unpublish selected\" to the existing bulk bar (loops the same pluscities_unpublish_page() a single-page Unpublish already used), and two City/Service dropdowns above the table that filter which rows exist in the list server-side — options always list everything available to the current actor, and selecting a value re-submits via GET so \"select all\" and the bulk buttons act only on whatever's currently filtered, no extra JS. Also fixed a real bug found while in this file: bulk \"Approve selected\" wasn't passing the actor's role through to pluscities_approve_page(), so it silently bypassed the \"Agency Editor needs an Agency Admin to approve\" gate that the single-page Approve button already respected — now passes lpc_current_actor_role() the same way. Verified live: filtering by city correctly narrowed 23 rows to 1; bulk-unpublished a real demo page and confirmed its status flipped to unpublished, then republished it; directly exercised the fixed approve call as agency_editor (correctly blocked by the gate) and as super_admin (correctly approved) against a real draft page, then reverted it."],
                ['cap' => 'Validator / override flags (banned phrases, NAP mismatch)', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => 'This would automatically catch mistakes or forbidden wording before a page is approved.',
                 'detail' => "Doesn't exist on the live LPC engine — nothing there blocks a page for a banned phrase or a wrong phone number. Fully built and proven on the new PlusCities content-engine rewrite (2026-11-19/21): 12 real checks (unsupported claims, near-duplicate content, service radius, wrong city, client-fact consistency, banned phrases, invented prices, invented reviews, misquoted sources, stale facts, cannibalization, FAQ completeness), run for real before Approve is allowed. A real override mechanism exists for Agency Admin/Platform Admin with a hard-exception list that can never be overridden by anyone (e.g. license claims) — includes/pluscities_validator.php. Not yet migrated onto the live LPC engine's own clients."],
                ['cap' => 'Comment on pages', 'roles' => 'All', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate',
                 'simple' => 'This would let people leave notes on a page for each other.',
                 'detail' => 'No comment feature anywhere in the product. Differentiator: a collaboration nicety — approve/publish already works end to end without it.'],
            ],
        ],
        [
            'title' => 'Client setup',
            'rows' => [
                ['cap' => 'Create clients and sites', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => 'This is adding a brand-new client to the system.',
                 'detail' => "Corrected 2026-11-24 — \"5-step onboarding wizard\" was stale, a holdover from the old deleted LPC system. The real, current screen (admin/pluscities_clients.php) is a single-page create form — identity, hub address/phone, licenses, hours, and the first page's block picker all on one page, one POST — not a multi-step wizard. Verified fresh end-to-end 2026-11-26 (panel-coverage walkthrough Session 5): created a real dental-practice client from scratch through this exact form, picked real blocks, validated/approved/published the resulting page, and confirmed the real production delivery endpoint served it correctly with the right schema.org subtype — zero hand-JSON at any step."],
                ['cap' => 'Delete a client permanently', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'A real, working way to permanently remove a mistakenly-created client, with a safety net.',
                 'detail' => "Found missing 2026-11-26 (the roadmap had wrongly claimed this existed since 2026-11-22 — likely lost in the 2026-11-25 client-workspace consolidation without being re-added) and rebuilt the same day. A new \"Danger Zone\" card on the client's Overview tab, Platform Admin only, requires typing the client's exact business name before the Delete button will even submit — checked twice, once in the browser's own JS and again for real server-side (a typed name that doesn't match is rejected outright, nothing is touched). Soft delete, not a true wipe: the client's JSON record and API secret move into a gitignored quarantine folder rather than being destroyed, so a wrong deletion is recoverable by hand by moving the files back — verified live, including restoring a deleted client and confirming its existing page came back immediately with nothing needing to be regenerated. Deliberately doesn't touch the client's existing pages in the database at all; they simply become unreachable the moment the client record is gone, and reachable again the moment it's restored."],
                ['cap' => 'Client facts (NAP, licenses, hours, years in business, tone, brand terms)', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'complete',
                 'simple' => 'This is storing the real business details — like license number and hours — that should show up in the content.',
                 'detail' => 'Has phone, a free-text tone field, and always-mention/never-mention guardrails on the live LPC engine — missing a structured address, license numbers, hours, years-in-business entirely there. All of these are real, structured fields on the new PlusCities content-engine rewrite\'s client record (pluscities_clients/{id}.json): identity.hubs[] (address+phone), licenses[] (number/state/trade), hours{}, years_in_business, banned_phrases[], price_ranges — all genuinely read by the writer and checked by the validator, not just stored. Proven on 2 real clients (Elite Air HVAC, Lonestar Restoration). Not yet migrated onto the live LPC engine\'s own client records.'],
                ['cap' => 'Banned-phrases list + niche compliance presets (toggleable)', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => 'This would stop certain words or claims from ever appearing on a page.',
                 'detail' => "always_mention/never_mention on the live LPC engine is free text with no niche-default inheritance and no on/off toggle. Fully built on the new PlusCities rewrite: a real compliance-preset system (compliance_presets/{id}.json) with a banned_phrases list and validator_rule_toggles (e.g. show_license, no_unverifiable_pricing), inherited by every niche in that preset and overridable per-niche, plus a separate per-client banned_phrases list — both genuinely enforced by the validator's banned_phrases check, which distinguishes compliance-preset phrases (never overridable, real regulatory risk) from a client's own stylistic preference (overridable). Not yet migrated onto the live LPC engine."],
                ['cap' => 'Generate / rotate the API key', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => 'This is the secret code that connects a client\'s website to the system.',
                 'detail' => 'One-click regenerate.'],
                ['cap' => 'Connect Google Search Console per site', 'roles' => 'Platform Admin, Agency Admin, Client Approver', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'major',
                 'simple' => 'This connects a client\'s real Google search data so you can see how their pages are actually performing.',
                 'detail' => "Works, but isn't OAuth — it's a shared service-account key; the client adds that service-account email as a read-only user on their own GSC property by hand, then an admin pastes the property URL in. Retention: the manual service-account method already works end to end; real OAuth is a polish upgrade, not a launch blocker."],
                ['cap' => 'Connect call tracking (CallRail or agency\'s own number)', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate',
                 'simple' => 'This would give each page its own trackable phone number.',
                 'detail' => "Doesn't exist. Pages just show the hub's real phone number as a tel: link — no CallRail integration, no per-client tracking-number pool. Differentiator: the hub's real phone number already gives a client something to show for the spend; per-page tracking is a later upsell."],
            ],
        ],
        [
            'title' => 'Reporting',
            'rows' => [
                ['cap' => 'View reports', 'roles' => 'All (own scope)', 'status' => 'complete',
                 'simple' => 'This is seeing how a client\'s pages are performing.',
                 'detail' => 'Basic reporting tab (Platform Admin/Agency) and a read-only portal (Client), both working.'],
                ['cap' => 'Automated monthly white-labeled PDF reports, emailed', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would automatically email a client a performance report every month.',
                 'detail' => 'No PDF generation and no scheduled email report exist anywhere in the codebase. Retention: explicitly a Tier 2 feature in the spec — keeps agencies paying after launch, doesn\'t block the first sale.'],
                ['cap' => 'View leads, by city and by service', 'roles' => 'Platform Admin, Agency Admin, Agency Editor, Client Approver', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'major',
                 'simple' => 'This would show which cities and services are actually bringing in real leads.',
                 'detail' => '"Tried to Contact" is a raw click counter on tel:/CTA links — no name or contact info is ever captured, so there\'s no actual lead to list by city or service. Retention: needs real lead capture to exist first (see the Tier 2 CTA form row); not a launch blocker on its own.'],
                ['cap' => 'GSC dashboard: impressions, clicks, CTR, position, trend', 'roles' => 'All (own scope)', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would show a fuller picture of how a client\'s pages are doing in Google search.',
                 'detail' => 'Only a 28-day click total per page is pulled today. No impressions, no CTR, no position, no trend over time, no "impressions but no clicks" view. Retention: the existing 28-day click total is a usable stopgap for a first cohort of agencies.'],
            ],
        ],
        [
            'title' => 'SEO essentials',
            'rows' => [
                ['cap' => 'JSON-LD schema (LocalBusiness/Service/FAQPage), canonical, sitemap', 'roles' => 'n/a (built-in to every page)', 'status' => 'complete',
                 'simple' => 'This is the behind-the-scenes code that helps Google understand and rank a page.',
                 'detail' => 'Confirmed well-built on the live LPC engine: real schema per page, a self-served sitemap.xml linked via robots.txt, and real handling of the Yoast canonical-tag conflict. Independently re-built and re-verified on the new PlusCities rewrite (2026-11-21/22): real LocalBusiness-subtype/Service/FAQPage/BreadcrumbList/AggregateRating schema, a self-canonical URL built server-side, and a sitemap registered into whichever real SEO plugin is active — Rank Math\'s and Yoast\'s actual sitemap-extension hooks confirmed by reading each plugin\'s installed source (not assumed), with 2 real integration bugs found and fixed by testing live against both, plus a universal robots.txt fallback. AIOSEO\'s hook is code-correct but not yet live-verified (needs a setting the test install has never had configured).'],
                ['cap' => 'Cannibalization check, near-duplicate check, slug pattern per site, breadcrumbs', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => 'This would stop a client\'s own pages from accidentally competing with each other in search.',
                 'detail' => "Not directly confirmed either way on the live LPC engine in this audit. Fully built AND proven on the new PlusCities rewrite (2026-11-21), the first time any of this was exercised against a real sibling page rather than an empty comparison set: real word-shingle uniqueness check (2.6% similarity measured between two real same-client, same-service pages in different cities), a real cannibalization check (same client+city+service blocked outright), a per-client configurable slug pattern (url_base_path, e.g. \"service-area\"), and breadcrumbs built as two genuinely separate arrays — relative for the visible nav, absolute for BreadcrumbList schema — per this codebase's own documented past bug where reusing one array for both sent visible clicks off-site."],
            ],
        ],
        [
            'title' => 'Agency admin',
            'rows' => [
                ['cap' => 'Invite / remove users, assign roles', 'roles' => 'Agency Admin', 'status' => 'complete',
                 'simple' => 'This would let an agency add its own team members, each with their own login.',
                 'detail' => "Corrected 2026-11-24 — this contradicted another row in this same doc (the 5-role model row already correctly describes this as real). admin/pluscities_team.php is a genuine Team Members screen: add/edit/remove per-person Agency Editor accounts (includes/pluscities_users.php — real save/delete/set_password, confirmed directly), each assignable to specific clients, plus a real agency-level \"can Editors publish\" toggle. Not a shared single login — this was already built."],
                ['cap' => 'White-label: logo, colors, custom domain, plugin name — zero PlusCities/AI visible to a client', 'roles' => 'Agency Admin', 'status' => 'todo', 'gate' => 'sell', 'effort' => 'moderate',
                 'simple' => "This is making sure nothing about the product ever looks like it was built with AI, and nothing a client's site serves ever points back at PlusCities' own servers.",
                 'detail' => "Corrected 2026-11-24 — half of this row described the old WP plugin's AI-admission popup, which lived entirely in wp-plugin/landing-page-client/, deleted in the 2026-11-23 Stage 3 retirement. The current plugin (wp-plugin/pluscities-delivery/) has no popup of any kind, is named \"PlusCities Delivery,\" and admin/pluscities_plugin_download.php already text-substitutes the agency's own branding.display_name at zip time. The sidebar-branding half IS fixed now, same day: lpc_actor_branding() already existed with correct per-role logic (an agency's own display_name/logo_url, a client's own business name) but had zero callers anywhere — the sidebar (admin/lpc_admin_layout.php) was never wired to it, and its end_client branch also called the dead old-LPC lpc_load_client(). Both fixed, plus agency_editor was missing from the agency-branding check entirely (fell through to the platform default). Verified live for both Agency Admin (shows the agency's own name) and Platform Admin (still correctly shows \"PlusCities\", unaffected). What's still explicitly deferred, Scott's call 2026-11-24: the custom-domain piece (part 3 below) — every agency still logs into the same shared app.pluscities.com address, which undercuts the white-label pitch just as much as the sidebar did, but costs real money (Cloudflare for SaaS) and needs real domain-routing work this app doesn't have today, so it's being held separate rather than bundled in. The original 4-part plan, still the plan for when that's picked up: (1) the plugin/builder must download every image and the per-site CSS into the client's own uploads folder under a neutral path (e.g. /uploads/service-areas/, never anything named pluscities) with descriptive filenames, so nothing loads from PlusCities' own server and the client gets the image SEO too — this is the must-have part, closing the biggest technical leak; (2) buy one neutral operational domain with no connection to the PlusCities name, WHOIS privacy on, used for the API the plugin calls and as the fallback dashboard address for agencies without their own domain, kept entirely separate from any PlusCities marketing domain; (3) Cloudflare for SaaS for agency custom domains — an agency adds one CNAME and SSL issues automatically; the custom-domain capability is a higher-tier feature, the neutral fallback domain covers the base tier, but client-facing white-label itself (zero PlusCities branding visible) stays standard on every tier regardless of plan; (4) a leak sweep before launch — HTML comments, generator meta tags, response headers, CSS class prefixes, plugin file/folder names, email sender domains — automated into whatever validator already runs so nothing branded ships to a client site by accident."],
                ['cap' => 'Agency billing/plan/invoices + Stripe Connect rebilling to its own clients', 'roles' => 'Agency Admin', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'major',
                 'simple' => 'This would let an agency bill its own clients directly through the platform.',
                 'detail' => 'Real Stripe billing exists per agency today — checkout, webhook signatures verified with real HMAC, failed-payment handling. Agency-rebills-its-own-clients via Stripe Connect is explicitly not built; deferred on purpose, noted in the code itself. Differentiator: agencies can already bill their own clients outside the platform; this just saves them a step later.'],
                ['cap' => 'Cancel a client: 301 to their homepage, configurable grace period', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete',
                 'simple' => 'This is the proper way to shut a client\'s pages down for good.',
                 'detail' => "Built 2026-11-24, after finding the real situation was worse than this row described — there wasn't even a crude disable toggle to wire up; no cancellation mechanism of any kind existed for a PlusCities client, and the WP plugin's cache was hardcoded to literally never expire, which is exactly why a cancelled client's pages would have kept serving forever even if a toggle had existed. Built: a real Cancel/Reactivate action (super_admin/agency_admin only) on each client's row in pluscities_clients.php; a platform-wide grace period (default 14 days) and plugin cache lifetime (default 24 hours, replacing \"forever\") on the Settings page; the sync endpoint (admin/pluscities_sync.php) now tells the plugin to redirect every page to the client's own homepage once the grace period ends, reusing the plugin's existing cache-cleanup logic to also wipe the cache at the same time. 301-vs-410 was decided as 301 to the homepage, not a 410 — simpler for v1. Verified live end to end: cancelled a real demo client, confirmed pages serve normally during the grace period, backdated past the grace period and confirmed the sync endpoint correctly signals a redirect + empties the live set, confirmed direct page fetches 404, then reactivated and confirmed everything returns to normal. One real limitation, stated plainly rather than silently: this requires the UPDATED WordPress plugin. Already-live real clients (Elite Air HVAC, Lonestar Restoration, Meade Restoration) are running the old plugin version and won't get this protection until their plugin is reinstalled — this only fully protects clients going forward, not retroactively."],
                ['cap' => 'Audit log (who did what, when — filterable/exportable)', 'roles' => 'Agency Admin (read)', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would keep a record of who changed what, and when.',
                 'detail' => "Corrected 2026-11-24 — this row had it backwards. Confirmed directly: a real append-only audit log already exists (the events table, written via pluscities_log_event() in includes/pluscities_lifecycle.php) and already records ~20 distinct actions across the system — create/edit/regenerate/swap/lock/unlock/approve/publish/rollback/unpublish on pages and blocks, plus client create/toggle-approval/suspend-site/un-suspend-site, photo/branding changes, hub edits, and validator overrides. What's actually missing is a UI: nothing anywhere queries or displays this table, so the data exists but is invisible to everyone, including the Platform Admin. The one true gap this row's old text got right by accident: impersonation start/stop writes NOTHING at all, not even to the error log as previously claimed — confirmed admin/impersonate.php has zero logging calls, a real hole in exactly the action most worth logging."],
            ],
        ],
        [
            'title' => 'Platform only',
            'rows' => [
                ['cap' => 'Manage agencies, wholesale pricing, plans', 'roles' => 'Platform Admin', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This is where the Platform Admin sets up new agencies and what they pay.',
                 'detail' => "Corrected 2026-11-24 — this row undersold what's real and overstated the gap. Confirmed directly against admin/agencies.php: create/edit agency with name/login/password, a real Monthly Platform Fee wired to actual Stripe checkout links and live price updates on an active subscription, a real Monthly Spend Cap on paid API usage, real Suspend/Reactivate tied to the client grace-period flow, and real white-label display name + logo. There's no free-text plan field at all — that was wrong; a 'plan' key exists in the data default but nothing reads or writes it anywhere, a dead field. What's genuinely not built is a reusable named pricing-tier catalog (e.g. picking \"Starter/Pro/Enterprise\" instead of typing a dollar figure); not worth building at today's agency count — typing a number per agency works fine and is trivial to change later. Marked complete for what this row is actually asking: agency management + pricing + plans in the sense of \"what they pay,\" which is real and live."],
                ['cap' => 'Per-agency approval-gate toggle (on/off)', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'This lets the Platform Admin turn the approval review on or off for one specific agency, instead of it applying the same way to every agency.',
                 'detail' => "Was dead code as of earlier today (confirmed: nothing read agency.requires_approval_gate anywhere) — now wired for real as part of building the actual approval workflow the same day. pluscities_approve_page() (includes/pluscities_lifecycle.php) checks it: when on, an Agency Editor's approve action is rejected with a real message pointing them to an Agency Admin. Platform-Admin-only still, same as before — the agency itself still can't flip its own switch."],
                ['cap' => 'Edit niche presets / default banned phrases', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'This is where the Platform Admin sets the default rules every industry\'s content has to follow.',
                 'detail' => "Another stale row — this described niche_profiles.php, the old free-text \"AI guardrails\" system, which was deleted in the LPC Stage 3 retirement. The current system already does exactly what this row asked for: admin/pluscities_niches.php has a real \"Banned Phrases\" field per compliance preset (compliance_presets/*.json — contractor.json, medical.json), assigned per niche family. Verified live end to end 2026-11-24, not just read in source: added a real test phrase through the actual admin form, injected it into a real demo page's content, ran Validate, and the validator correctly blocked it — \"banned by this niche's compliance preset ... cannot be overridden — fix required\" — then cleaned up the test phrase and restored the page."],
                ['cap' => 'Impersonate any user — logged, visible banner', 'roles' => 'Platform Admin', 'status' => 'complete',
                 'simple' => 'This lets the Platform Admin see the product exactly as a specific agency or client would see it.',
                 'detail' => 'One-hop-only (no stacking), orange banner always shown, every start/stop logged.'],
                ['cap' => 'Suspend an agency/site or force-unpublish', 'roles' => 'Platform Admin', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This lets the Platform Admin shut something down immediately if something goes wrong — an abuse/non-payment kill switch, not a normal cancellation.',
                 'detail' => "Built and verified live 2026-11-24. Agency suspend/reactivate already existed. Added a platform-level \"Suspend Site\" / \"Un-suspend Site\" button on admin/pluscities_clients.php, Platform Admin only: suspending immediately unpublishes every live page for that client (loops the same pluscities_unpublish_page() a single-page Unpublish already uses) and sets a site_suspended flag; pluscities_publish_page() now checks that flag for every role including super_admin, so nothing can be republished — by the agency or by an admin mid-incident — until a Platform Admin explicitly un-suspends. Un-suspending does not auto-republish anything, matching the \"nothing auto-goes-live\" pattern used everywhere else; pages are republished manually from the Pages screen. Deliberately separate from Cancel, which is a client-relationship/billing action with a grace period — this has none, by design. Verified live end to end on a real 2-page demo client: suspend unpublished both pages immediately, a direct publish attempt (both as a raw function call and through the real HTTP save endpoint) was correctly blocked with the suspension message, un-suspend left both pages unpublished (no auto-republish), and republishing manually restored both to live."],
                ['cap' => 'Global usage, health and revenue dashboard', 'roles' => 'Platform Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would give the Platform Admin one place to see how the whole business is doing.',
                 'detail' => 'This Platform Information page currently covers login history only. No fleet-wide view of plugin versions/themes/site health, and no revenue rollup beyond reading each agency\'s row individually. Retention/ops visibility for the Platform Admin as the fleet grows; invisible to the agency or client either way.'],
            ],
        ],
        [
            'title' => 'Plugin (cross-cutting — affects every client site)',
            'rows' => [
                ['cap' => 'Pulls only live pages, via signed API-key requests', 'roles' => 'n/a', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This is the client\'s website only ever showing pages that are actually supposed to be public.',
                 'detail' => "Corrected 2026-11-24 — the \"URL parameter\" detail was wrong. Confirmed directly, including by using this exact mechanism today to test the demo clients: admin/pluscities_sync.php requires a real Authorization: Bearer header, matched against a per-client secret file (PLUSCITIES_CLIENTS_SECRETS_DIR, gitignored) via hash_equals() — the key is never in the URL. This fixes an older version of this plugin's design, per the file's own comments (\"Header auth, not URL — Section 9's fix for today's bare-key-in-URL plugin\"). What's still a fair criticism: it's a shared-secret bearer token, not an HMAC-signed request, and there's no replay protection. Retention/security hardening: matters once real client traffic and data are flowing at volume; the current bearer-token approach isn't broken, just not hardened."],
                ['cap' => 'Local cache + offline fallback if the server is down', 'roles' => 'n/a', 'status' => 'complete',
                 'simple' => 'This keeps a client\'s pages working even if our own server goes down.',
                 'detail' => 'Poll-based (not webhook-based), but genuinely verified: pages kept rendering after the delivery server was shut off entirely during testing.'],
                ['cap' => 'Reports health to server (version, theme, SEO plugin, last sync)', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This lets the Platform Admin see which clients are running an outdated version of the plugin.',
                 'detail' => "Corrected and built 2026-11-24 — the old claim was wrong in both directions: NOTHING was sent before this, not even a timestamp (last_seen_at was a dead default field, same pattern as the 'plan' field found elsewhere in this audit). Plugin version (a real new PLUSCITIES_DELIVERY_VERSION constant), active theme (wp_get_theme()), and active SEO plugin (reused the same defined(WPSEO_VERSION)/RANK_MATH_VERSION/AIOSEO_VERSION checks the sitemap registration already relied on) now ride along on the plugin's existing manifest check-in — no new HTTP call. Server-side, admin/pluscities_sync.php writes these plus a real last_seen_at onto the client record, but only when something changed or an hour has passed, since this check-in fires on every single front-end page view, not a slow poll. Shown as a line on admin/pluscities_clients.php: plugin version, theme, SEO plugin, last synced. Verified live: a simulated check-in wrote all four fields correctly; an identical repeat call within the hour correctly skipped the write (timestamp unchanged); a changed plugin version correctly forced an immediate write; the Clients screen correctly showed the real health line for the tested client and \"Plugin never synced yet\" for every other untouched demo client."],
                ['cap' => 'Clean uninstall (no orphan data left behind)', 'roles' => 'n/a', 'status' => 'complete', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => 'This makes sure nothing gets left behind if a client ever removes the plugin.',
                 'detail' => "Built and verified live 2026-11-24. Added wp-plugin/pluscities-delivery/uninstall.php — the one file WordPress automatically runs, and only on actual removal from the Plugins screen, never on deactivate. It deletes every setting the plugin ever created (API key, delivery server address, base URL path, rewrite-flush flag, synced revision number, cancellation-redirect flag) plus the dynamic per-page entries — one options-table row per page this site has ever synced, and the matching cached-content transients — using the same wildcard pattern the plugin's own reconciliation logic already relies on elsewhere. Verified live against the real local WordPress test install (not just read): seeded the exact option/transient shapes the plugin creates, confirmed 16 real rows existed first, ran uninstall.php for real through a loaded WordPress environment, and confirmed all 16 were gone afterward — which, as a side effect, also cleaned up 3 genuinely orphaned transients already sitting in that install from earlier testing."],
            ],
        ],
        [
            'title' => 'Positioning compliance — "never present as an AI product"',
            'rows' => [
                ['cap' => 'No AI/generate/regenerate/prompt language anywhere a client can see it', 'roles' => 'All', 'status' => 'wontdo',
                 'simple' => 'This means a client never sees the word "AI" or "generate" anywhere in the product.',
                 'detail' => "Re-checked 2026-11-23 and found largely stale: the worst exposure this row originally described — the WP plugin's own in-admin popup, visible on the client's own WordPress install, saying \"real AI content generation\"/\"AI-drafted pages\" — lived in wp-plugin/landing-page-client/, which was deleted outright as a side effect of the same day's unrelated LPC retirement cleanup; the current replacement plugin (wp-plugin/pluscities-delivery/) never had that popup. client.php/page_editor.php/client_save.php/client_wizard.php, also named in this row, were deleted in the same pass. What's actually left: 4 user-visible \"Regenerate\" labels in the current pluscities_*.php agency admin screens (a button, a bulk-action label, a flash message, one Settings sentence) — but those only appear inside the agency's own admin panel, not anywhere an end client ever logs in, so they're not the client-facing risk this row was written to track. Decided not to pursue: cosmetic word choice for agency staff who already know this is an AI-assisted platform isn't a sale-blocker. One real residual risk this doesn't close: any client WordPress site that already had the old plugin installed before today's deletion may still be showing that popup live — unverified, would need checking actual client installs, not this repo, to know for sure."],
            ],
        ],
        [
            'title' => 'Tier 2 — retention',
            'rows' => [
                ['cap' => 'Lead-capture CTA form (city/service attached, emailed + webhook)', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'major',
                 'simple' => 'This would let a visitor fill out a real form instead of just tapping a phone number.',
                 'detail' => "Doesn't exist. Only tel:/CTA click counters exist today — no actual form, no email-on-submit, no webhook. Retention: a stronger renewal story later, but \"Tried to Contact\" click counts are enough evidence to close a first sale."],
                ['cap' => 'Bulk expansion: "Add city" / "Add service" / CSV import', 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This is adding a new city or service to a client\'s site all at once instead of one page at a time.',
                 'detail' => '"Add city" (draft every service for a new city) works and is genuinely complete. Whether "Add service" retroactively expands across every existing city was not confirmed either way in this audit — test directly before relying on it. CSV import of cities/services doesn\'t exist for this product (it exists only for the unrelated niche-fleet system). Retention: matters once an agency is actively growing an existing client\'s page count; "Add city" already works for onboarding a new one.'],
                ['cap' => 'Plan-limit enforcement, overage -> upgrade prompt', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would stop a client from generating more pages than they\'re actually paying for.',
                 'detail' => 'Billing today is a flat rate per location, not a page-count tier — there\'s no cap and no overage/upgrade-prompt logic. Retention: becomes necessary once there are enough real agencies to need usage guardrails; nothing stops a first sale from running without it.'],
            ],
        ],
        [
            'title' => 'Tier 3 — differentiators',
            'rows' => [
                ['cap' => 'Scheduled refresh (quarterly/seasonal regeneration)', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'major',
                 'simple' => 'This would automatically freshen up old content on a regular schedule.',
                 'detail' => "Doesn't exist — the only scheduling that exists controls the plugin's own cache refresh interval, not server-side content regeneration. Differentiator: a freshness nicety well after launch, not something a prospect asks about before buying."],
                ['cap' => 'GSC-driven expansion suggestions', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'major', 'simple' => 'This would suggest new cities to add based on real search performance.',
                 'detail' => "Doesn't exist. Differentiator: a nice-to-have upsell prompt once there's real ranking data to act on."],
                ['cap' => 'Spanish /es/ version + hreflang', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate', 'simple' => 'This would offer a Spanish-language version of a client\'s pages.',
                 'detail' => "Doesn't exist for this product. Differentiator: only relevant to agencies with bilingual-market clients — a narrow vertical expansion, not a launch gap."],
                ['cap' => 'Webhooks / Zapier outbound events', 'roles' => 'Platform Admin, Agency Admin', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate',
                 'simple' => 'This would let other tools automatically react when something happens in this product.',
                 'detail' => 'Doesn\'t exist — the only webhook in the system is Stripe\'s inbound one. Differentiator: an integration nicety for technically sophisticated agencies, not something a first sale depends on.'],
                ['cap' => "301 redirects when a live page's slug changes", 'roles' => 'Platform Admin, Agency Admin, Agency Editor', 'status' => 'todo', 'gate' => 'differentiate', 'effort' => 'moderate',
                 'simple' => "This would automatically forward visitors (and Google) from a page's old URL to its new one whenever the URL changes, instead of the old one just going dead.",
                 'detail' => "Deliberately scoped out of the 2026-11-27 slug-pattern work (admin/pluscities_hub_edit.php's Slug Pattern field, admin/pluscities_page.php's per-page Slug field) by explicit decision — Scott chose a confirm-guard over redirect infrastructure to keep that feature simple: a draft page's slug changes freely, a live page's slug change requires confirming past a real warning (no redirect exists, the old URL will 404), both paths still reject a collision. A real redirect system would need: a small table (old slug -> new slug, per client), recorded automatically whenever a live page's slug actually changes; the WordPress plugin's manifest check-in extended to carry it and cache it locally, same pattern the page content/pill settings already use; the plugin checking that cached list before falling through to a real 404; and a simple admin screen to view/add/edit redirects by hand (useful beyond just slug changes — an agency sometimes wants to kill a page on purpose and point it elsewhere). Revisit if losing SEO value on a live page's old URL becomes a real, recurring cost rather than a theoretical one."],
            ],
        ],
    ];
}

// platform_info_city_page_blocks_data() moved to
// includes/pluscities_block_catalog.php (2026-11-22) — required at the top
// of this file — so the real agency-facing City Service Page picker
// (admin/client.php) and this read-only doc page share one source.

/**
 * The real content lifecycle, start to finish, as it actually works in the
 * live code today — verified by reading client_wizard.php, client.php,
 * page_editor.php, client_save.php, and includes/landing_page_clients_
 * approvals.php directly (2026-11-21), not carried over from memory. Gaps
 * (status 'needs_adding') are interleaved in the sequence at the point
 * they'd actually happen, not listed separately, so the page reads as one
 * real end-to-end flow rather than two disconnected lists.
 */
function platform_info_content_workflow_data(): array {
    return [
        [
            'title' => 'A — Create & draft',
            'rows' => [
                ['step' => 'Create the client & define scope', 'status' => 'in_place',
                 'simple' => 'This is where you set up a brand-new client in the system.',
                 'what' => 'The onboarding wizard: business identity + niche, services offered, hub metro(s), target cities per hub.',
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'client_wizard.php (5 steps)'],
                ['step' => 'Auto-draft every page', 'status' => 'in_place',
                 'simple' => 'The system automatically writes a first draft of every page for you, the moment the client is created.',
                 'what' => "Finishing the wizard immediately AI-drafts a page for every city \u{d7} service combination (real AI cost per page) — before Content Profile or Research exist yet, so this first pass is generic. Nothing publishes yet.",
                 'who' => 'System — triggered by finishing the wizard', 'where' => 'Automatic, part of the client_wizard.php submit'],
                ['step' => 'Set the Content Profile', 'status' => 'in_place',
                 'simple' => 'This is where you tell the system how the client wants to sound and what to avoid mentioning.',
                 'what' => "Tone, excluded services, and always-mention/never-mention guardrails. Doesn't retroactively change the pages already drafted in the step above — a Regenerate pass (step 6) is what actually applies it. Missing fields: structured address, license numbers, hours, years-in-business (see the Product Roadmap tab's Client Setup section).",
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'client.php → Content Profile tab'],
                ['step' => 'Research a city', 'status' => 'in_place',
                 'simple' => "This pulls in real facts about a city so the content isn't generic.",
                 'what' => 'Real Census population lookup — free, runs once per unique city among the pages checked. Same as Content Profile: existing drafts only pick this up once you Regenerate (step 6).',
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'client.php → Cities & Services tab → "Research Selected"'],
            ],
        ],
        [
            'title' => 'B — Edit, lock & regenerate',
            'rows' => [
                ['step' => 'Edit page content by hand', 'status' => 'in_place',
                 'simple' => 'This is where someone can manually change the words on a page.',
                 'what' => 'A field editor per block (hero, intro, steps, FAQ, etc.) plus SEO title/meta/keywords. Editing an already-published page flips its status to "Needs Update" rather than silently leaving it shown as current. Page-level, not block-level: it\'s one form for the whole page — hitting Save rewrites every block together in one request, there\'s no way to save just one block on its own.',
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'page_editor.php'],
                ['step' => 'Regenerate a page with AI', 'status' => 'in_place',
                 'simple' => "This tells the system to rewrite a page's content from scratch.",
                 'what' => 'Reruns the fixed AI prompt template for one page, or "Generate / Refresh Selected" for many at once — with its own checkboxes for refresh hero image, re-fetch climate data ($), regenerate text ($), and skip locked pages. Page-level, not block-level: its own confirm dialog says "replaces all current section content" (the code\'s own wording still says "section," not yet renamed) — every block on the page gets rewritten together, not one block in isolation.',
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'page_editor.php "Regenerate" button, or client.php → Cities & Services → "Generate / Refresh Selected"'],
                ['step' => 'Steer a page regenerate', 'status' => 'needs_adding',
                 'simple' => "This would let someone tell the system exactly how to change the rewrite, like \"make it shorter.\"",
                 'what' => "Doesn't exist — every regenerate reruns the identical fixed prompt, with no free-text instruction field. Would be page-level like regenerate itself is today, unless built block-by-block alongside block-level locking (see \"Lock one block within a page\" below).",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would extend the existing Regenerate control in page_editor.php'],
                ['step' => 'Lock a page', 'status' => 'in_place',
                 'simple' => "This protects a finished page so it can't be accidentally overwritten.",
                 'what' => 'Blocks Regenerate from touching that page. Page-level, not block-level — locking a page locks every block in it, there\'s no way to lock just one block.',
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'page_editor.php "Lock" toggle (also shown in the Cities & Services Status column)'],
                ['step' => 'Lock one block within a page', 'status' => 'needs_adding',
                 'simple' => 'This would let someone protect just one part of a page instead of the whole thing.',
                 'what' => "Doesn't exist — there's no way to protect just the intro while regenerating the rest of the same page.",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would extend page_editor.php'],
                ['step' => 'Roll back a page to a previous version', 'status' => 'needs_adding',
                 'simple' => 'This would let someone undo a change and go back to an earlier version of a page.',
                 'what' => "Doesn't exist — every save overwrites in place. There's no version history and nothing to roll back to. Would be page-level like every other save action today — restoring a whole page's worth of blocks at once, not a single block in isolation.",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would be a new history/diff view on page_editor.php'],
            ],
        ],
        [
            'title' => 'C — Review & approve',
            'rows' => [
                ['step' => 'Decide whether an agency requires the approval gate', 'status' => 'in_place',
                 'simple' => 'This lets the Platform Admin turn the two-stage review on or off for one specific agency.',
                 'what' => "A real per-agency on/off switch (agency.requires_approval_gate, default on). Platform-Admin-only; an agency has no way to turn this off for itself.",
                 'who' => 'Platform Admin only', 'where' => 'admin/settings.php'],
                ['step' => 'Validate a page\'s content before it can be approved', 'status' => 'needs_adding',
                 'simple' => "This would automatically check a page for mistakes or forbidden wording before it's allowed to go live.",
                 'what' => "Doesn't exist — nothing blocks a page with a banned phrase or a wrong phone number from being approved and published.",
                 'who' => 'Would run automatically at submit/approve time', 'where' => 'Would live inside the approvals.php gate'],
                ['step' => 'Submit for review', 'status' => 'in_place',
                 'simple' => 'This sends a finished page off to be checked before it goes live.',
                 'what' => "Clicking Publish. Enters the same two-stage approval queue (approval_stage: pending_platform_review) — unless the Platform Admin has turned the gate off for that specific agency (see the row above).",
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'page_editor.php "Publish" button, or client.php → Cities & Services → "Publish Selected"'],
                ['step' => 'Platform review — stage 1', 'status' => 'in_place',
                 'simple' => "This is the Platform Admin's first check on a page an agency submitted.",
                 'what' => "The Platform Admin reviews what an agency submitted. \"Approve → Agency\" advances it to pending_agency_review; \"Reject\" sends it back with a note — the page's own content is untouched, just not live. Only reached if that agency's gate is on (see the first row of this section).",
                 'who' => 'Platform Admin only', 'where' => 'approvals.php'],
                ['step' => 'Agency review — stage 2', 'status' => 'in_place',
                 'simple' => "This is the agency's final sign-off before a page goes live.",
                 'what' => '"Approve & Publish" both clears this stage and actually publishes the page in one step; "Reject" sends it back with a note.',
                 'who' => 'Agency Admin', 'where' => 'approvals.php'],
                ['step' => 'Client review / approval', 'status' => 'needs_adding',
                 'simple' => "This would let the actual business owner give the final okay before their own page goes live.",
                 'what' => "Doesn't exist — the End Client has no role in approval today at all. The gate stops at the agency; the client never sees or signs off on a page before it goes live.",
                 'who' => 'Would be: Client Approver', 'where' => 'Would be a new screen on client_portal.php'],
                ['step' => 'Bulk-approve the review queue, or filter it by city/service', 'status' => 'needs_adding',
                 'simple' => 'This would let someone approve many pages at once instead of one at a time.',
                 'what' => "Doesn't exist — approvals.php is one row at a time, with no bulk action and no city/service filter.",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would extend approvals.php'],
            ],
        ],
        [
            'title' => 'D — Publish & go live',
            'rows' => [
                ['step' => 'Page actually goes live', 'status' => 'in_place',
                 'simple' => "This is the moment a page becomes visible to real visitors on the client's website.",
                 'what' => "Writes the published page and pushes it to the delivery server the client's WordPress plugin fetches from, rendering inside the client's own theme header/footer.",
                 'who' => 'System — triggered by Publish / Approve & Publish', 'where' => 'Automatic (delivery server)'],
                ['step' => "Connect the client's WordPress site", 'status' => 'in_place',
                 'simple' => "This is how the client's website gets hooked up to actually display the pages.",
                 'what' => "Download the plugin zip and copy the API key (a built-in compose-email form). Once the client pastes the key into their plugin's settings, the Clients list badge flips to Connected.",
                 'who' => 'Platform Admin, Agency Admin send it; the client\'s own WP admin installs it', 'where' => 'client.php → Delivery tab; status shown on clients.php'],
                ['step' => "Check what's actually live", 'status' => 'in_place',
                 'simple' => "This double-checks that what's really showing on the client's site matches what it should.",
                 'what' => "Fetches each page's real public URL and compares it against what the data says it should be (hero image, area map, climate chart) — catches a stale CDN cache that a status badge alone would miss.",
                 'who' => 'Platform Admin, Agency Admin', 'where' => 'client.php → Cities & Services → "Check Live Selected"'],
                ['step' => 'Take a single page down', 'status' => 'needs_adding',
                 'simple' => 'This would let someone remove just one page without touching the rest of the site.',
                 'what' => "Doesn't exist as a per-page action — the only kill switch today deactivates the client's entire API key, taking every page down at once, not one.",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would extend page_editor.php / Cities & Services'],
            ],
        ],
        [
            'title' => 'E — Ongoing: monitor, update, cancel',
            'rows' => [
                ['step' => 'Track visitor engagement', 'status' => 'in_place',
                 'simple' => 'This counts how many people tap the phone number or call-to-action on a page.',
                 'what' => 'The plugin automatically counts taps on a page\'s phone number/CTA buttons ("Tried to Contact"), no setup required. It\'s an intent signal, not a confirmed lead.',
                 'who' => 'Automatic (plugin)', 'where' => 'client.php → Reporting tab; totals on clients.php'],
                ['step' => 'Connect Google Search Console', 'status' => 'in_place',
                 'simple' => "This connects the client's real Google data so you can see actual search traffic numbers.",
                 'what' => 'The client adds a shared service-account email as a Restricted (read-only) user on their own GSC property by hand; an admin pastes the property URL in and a real 28-day click total per page starts showing. No impressions/CTR/position/trend yet.',
                 'who' => 'Platform Admin, Agency Admin paste the URL; the client grants access', 'where' => 'client.php → Reporting tab'],
                ['step' => 'Refresh content on a schedule (quarterly/seasonal)', 'status' => 'needs_adding',
                 'simple' => 'This would automatically update page content every so often without anyone having to ask for it.',
                 'what' => "Doesn't exist — nothing regenerates content automatically; every refresh today is manually triggered.",
                 'who' => 'Would be: System, on a schedule', 'where' => 'Would be a new scheduler'],
                ['step' => 'Cancel a client properly', 'status' => 'needs_adding',
                 'simple' => "This would be the correct way to shut down a client's pages for good.",
                 'what' => "Doesn't exist as designed — today \"cancel\" just disables the API key, but the plugin's own cache keeps serving the client's last-known-good pages indefinitely regardless. Disabling a client does NOT actually take their pages down.",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would extend client.php'],
                ['step' => 'See a record of who did what, when', 'status' => 'needs_adding',
                 'simple' => 'This would keep a history log of every change anyone made and when they made it.',
                 'what' => "Doesn't exist — only impersonation start/stop is logged anywhere; content edits, publishes, and deletes leave no trail.",
                 'who' => 'Would be: Agency Admin (read), Platform Admin', 'where' => 'Would be a new audit log'],
            ],
        ],
    ];
}

/**
 * Niche-to-SEO-page pipeline — how a niche gets created and how that work
 * turns into live, ranking-ready pages, across BOTH products. Verified by
 * reading docs/landing-page-build-process-V1-20260709.md,
 * docs/niche-brief-and-research.md, docs/lpc-vs-site-factory-boundary.md,
 * and the real code they describe (2026-11-21) — not carried over from
 * memory.
 *
 * Two separate pipelines, not one shared system: Site Factory (sections
 * A-G) is the real keyword-research-driven build for niche-fleet sites
 * (water/mold/pest/appliance-style). LPC (section H) is a lighter
 * per-client content pipeline with no keyword research of its own. They
 * share exactly one thing — the Niche Library (section A) — and it's a
 * one-time copy-in, not a live link: editing the library later does not
 * retroactively change a niche that already pulled from it.
 */
function platform_info_content_flow_data(): array {
    return [
        [
            'title' => 'A — Niche Library (the one shared starting point)',
            'rows' => [
                ['step' => 'Draft a reusable niche starter kit', 'status' => 'in_place',
                 'simple' => 'This is a shared shelf of starter facts about an industry that either product can pull from.',
                 'what' => "Services/slugs/keyword-pattern catalog, trust-bar phrases, local/seasonal angle, blog topic ideas, custom research fields. Deliberately does NOT hold guardrails or business_descriptor — those stay hand-authored separately on each side, since Site Factory frames itself as a referral network (\"never say our team did the repair\") while LPC frames the client as the one actually doing the work — merging the two would produce factually wrong claims about who performs the work.",
                 'who' => 'Platform Admin only', 'where' => 'admin/niche_library.php → niche_library/{slug}.json'],
                ['step' => 'Pull starter facts into a real niche (either product)', 'status' => 'in_place',
                 'simple' => "This copies the library's starter facts into one specific niche, once.",
                 'what' => "A one-time copy-in, not a live link — a later library edit does not retroactively change a niche brief or profile that already pulled from it. Same action on both sides: a \"Pull facts from the Niche Library\" button.",
                 'who' => 'Platform Admin only', 'where' => 'admin/niche_brief_save.php (Site Factory) or admin/niche_profiles_save.php (LPC)'],
            ],
        ],
        [
            'title' => 'B — Site Factory: niche setup',
            'rows' => [
                ['step' => 'Score whether the niche is worth building at all', 'status' => 'needs_adding', 'gate' => 'sell', 'effort' => 'moderate',
                 'simple' => 'This would score whether a whole niche is worth building before any pages exist, not just which cities to expand into once you\'ve already committed.',
                 'what' => "Doesn't exist — the real keyword-scoring formula (Demand × Winnability × Lead-value) only runs once a niche is already being built, to pick cities. Nothing scores the niche's own core services for real keyword volume/competition/CPC before committing 30+ pages and real AI/image cost to it. Already part of the process: the scoring formula and its real data providers (Ahrefs/DataForSEO) exist and work — this would reuse them for a new, earlier decision point, not invent new infrastructure.",
                 'who' => 'Would be: Platform Admin', 'where' => 'Would extend admin/infra/lib/keywords.php (infra_kw_score()), as a new step before the niche brief'],
                ['step' => 'Pick a niche ID', 'status' => 'in_place',
                 'simple' => 'This is naming the industry — and it has to match exactly, or charts silently vanish.',
                 'what' => "Must exactly match the folder slug under plugins/image-data-chart/niches/{slug}/ — a mismatch doesn't error, it just quietly produces no chart at all.",
                 'who' => 'Platform Admin', 'where' => 'plugins/image-data-chart/niches/{slug}/, admin/tabs/niche_brief.php'],
                ['step' => 'Fill out the Niche Brief', 'status' => 'in_place',
                 'simple' => 'This is where you describe the industry: how it talks, what it offers, and what it can never claim.',
                 'what' => "Business descriptor, service/customer nouns, offerings, local angle, tone, guardrails (the only place licensing/advertising-rule language lives), research fields, enabled archetypes.",
                 'who' => 'Platform Admin', 'where' => 'admin/tabs/niche_brief.php → admin/niche_brief_save.php → sites/{id}/multisite/niche_brief.json'],
                ['step' => 'Compile the brief into the AI block registry', 'status' => 'in_place',
                 'simple' => 'This turns the brief into the real instructions the AI uses, automatically, every time you save.',
                 'what' => "Runs on every brief save, so the brief and the registry can never drift out of sync with each other. A shared-library edit to the archetype file does NOT auto-propagate though — each master needs its own manual \"Compile Registry Now.\"",
                 'who' => 'System — triggered by saving the brief', 'where' => 'multisite/ai/compile.php → ms_ai_compile_master() → sites/{id}/ai_block_types.json'],
                ['step' => 'Decide upfront which blocks and differentiators actually make sense for this niche', 'status' => 'needs_adding', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => "This would plan what actually makes a page win in THIS niche specifically — not just which blocks to include, since that varies a lot by industry.",
                 'what' => "Today block composition is decided ad hoc while hand-building the master template (next section), and archetypes branch off it when intent clearly differs (inspection vs. category pages) — but there's no deliberate step that asks what actually differentiates a winning page in this specific niche (real licensing/certifications for a regulated trade, real response time for an emergency service, transparent pricing for a commodity service, etc.) and which blocks support that. The niche brief already has a free-text local_angle and guardrails field, but nothing structured for \"what wins in this niche.\" Would turn an implicit choice made while building the template into a real planning step tied to the niche brief itself.",
                 'who' => 'Would be: Platform Admin', 'where' => 'Would extend admin/tabs/niche_brief.php, before the Templates tab'],
            ],
        ],
        [
            'title' => 'C — Site Factory: the keyword map (fully manual, zero AI)',
            'rows' => [
                ['step' => 'Build the keyword map', 'status' => 'in_place',
                 'simple' => "This is deciding, by hand, what every single page is actually trying to rank for.",
                 'what' => "One row per service: a primary keyword (the page's real target, drives the URL/H1/title), secondary keywords (variant phrasings woven into the copy, never given their own URL — the rank-and-rent rule), section, tier. Fully manual: no auto-seed, no auto-fill, no AI.",
                 'who' => 'Platform Admin', 'where' => 'admin/tabs/keywords.php → admin/keywords_save.php → data/keyword_map.json'],
                ['step' => 'Use tiers to actually decide build order', 'status' => 'needs_adding', 'gate' => 'retain', 'effort' => 'quick',
                 'simple' => "This would make the keyword map's existing tier field actually decide which pages get built and polished first.",
                 'what' => "Partially there already: every service in the keyword map already has a tier field, right in data/keyword_map.json — but nothing reads it to decide build order. Every service gets generated and reviewed in the same arbitrary order regardless of tier today.",
                 'who' => 'Would be: Platform Admin', 'where' => 'Would extend admin/generate.php / the AI generation queue order'],
                ['step' => 'Score candidate cities for expansion', 'status' => 'in_place',
                 'simple' => 'This is a formula that scores a city using real demand, real difficulty, and real ad value — not a guess.',
                 'what' => "Demand (search volume, log-scaled) × Winnability (1 − keyword difficulty) × Lead value (CPC), geometric mean, scaled 1-10 — a zero on any one factor sinks the whole score on purpose. Real data from Ahrefs or DataForSEO, separately calibrated per provider since they report very different absolute numbers for the same city. A human decision aid, not an automatic trigger — nothing gets built just because it scored well.",
                 'who' => 'Platform Admin (decides), System (scores)', 'where' => 'admin/infra/lib/keywords.php (infra_kw_score()), admin/infra/views/cities.php'],
                ['step' => 'Check for keyword cannibalization before generating', 'status' => 'needs_adding', 'gate' => 'sell', 'effort' => 'moderate',
                 'simple' => 'This would catch two pages competing for the same real keyword before both go live and hurt each other\'s ranking.',
                 'what' => "Doesn't exist for Site Factory — the same confirmed gap already flagged for LPC on the Product Roadmap tab. Two services' primary keywords, or a service page vs. its own city-hub page, can end up targeting the same real intent — both pages then compete with each other instead of each owning their own ranking, which actively hurts both, not just a missed opportunity. Would run against the finished keyword map before bulk generation, not after 30+ pages already exist.",
                 'who' => 'Would be: Platform Admin', 'where' => 'Would extend admin/keywords_save.php / admin/tabs/keywords.php'],
            ],
        ],
        [
            'title' => 'D — Site Factory: master template + bulk generation',
            'rows' => [
                ['step' => 'Build one master landing-page template', 'status' => 'in_place',
                 'simple' => 'This is designing the one real page that every other page gets cloned from.',
                 'what' => "The real, fully-built template for one service — every other service's page starts as a clone of this one.",
                 'who' => 'Platform Admin', 'where' => 'Templates tab'],
                ['step' => 'Bulk-generate every other service from it', 'status' => 'in_place',
                 'simple' => 'This clones the master page for every other service automatically, and double-checks its own work first.',
                 'what' => "Case-aware find/replace pairs (e.g. cockroach→termite) clone the master to every other service. A dry-run pass flags leftover subject words or missing images before anything is actually committed.",
                 'who' => 'Platform Admin', 'where' => 'admin/templates_save.php (bulk_generate action)'],
                ['step' => 'Branch off real archetypes where intent differs', 'status' => 'in_place',
                 'simple' => "This builds a genuinely different page shape for services that aren't just a word-swap of the master.",
                 'what' => "Inspection pages, category/plans pages, etc. — built directly off the master skeleton for structure, but with their own prompt logic, not forced through the same find/replace as a same-shaped service.",
                 'who' => 'Platform Admin', 'where' => 'multisite/ai/archetypes.json, enabled_archetypes[] on the niche brief'],
                ['step' => 'Sync keywords and cross-links onto every template', 'status' => 'in_place',
                 'simple' => 'This makes sure every cloned page actually got the right keywords and links, not just the master\'s.',
                 'what' => "Secondary keywords from the keyword map get synced onto every template's seo.secondary_keywords; related-service cross-links get re-synced from templates.json. Documented as a recurring drift risk if a template is added later and this step is skipped.",
                 'who' => 'Platform Admin', 'where' => 'Templates tab'],
            ],
        ],
        [
            'title' => 'E — Site Factory: cities & real research',
            'rows' => [
                ['step' => 'Add target cities', 'status' => 'in_place',
                 'simple' => 'This is picking which real towns get a page.',
                 'what' => "Geocoding (lat/lng via OpenStreetMap) always runs first regardless of niche settings — schema needs real coordinates either way.",
                 'who' => 'Platform Admin', 'where' => 'Landing Cities tab, or the Batch tab\'s multisite flow'],
                ['step' => 'Run AI research per city', 'status' => 'in_place',
                 'simple' => "This has the AI go research real facts about each city instead of inventing generic filler.",
                 'what' => "Claude researches real facts per city (industries, top employers, market blurb, local note). Self-deciding: a never-researched city gets a full pass; an already-researched city is only re-asked for what's missing, and a field declined twice is left alone for good. Stored once on the master, reused free by every domain cloned from it.",
                 'who' => 'System (Claude), triggered by Platform Admin', 'where' => 'generate.py --research-only (run_research_step())'],
                ['step' => 'Pull real government climate data', 'status' => 'in_place',
                 'simple' => "This gets real weather data from the government instead of letting the AI guess numbers.",
                 'what' => "NOAA 1991-2020 Climate Normals, fetched directly — never sent to the AI as something to guess, specifically so the model can't fabricate numbers next to a cited government source.",
                 'who' => 'System (automatic)', 'where' => 'noaa_normals.py'],
                ['step' => 'Verify neighborhood names', 'status' => 'in_place',
                 'simple' => "This double-checks real neighborhood names instead of trusting whatever the AI assumes.",
                 'what' => "OpenStreetMap first (free); a targeted Claude follow-up only for whatever OSM couldn't resolve.",
                 'who' => 'System (automatic)', 'where' => 'sync_osm_neighborhoods()'],
            ],
        ],
        [
            'title' => 'F — Site Factory: page generation (two passes, in order)',
            'rows' => [
                ['step' => 'Generate page structure (no AI, no cost)', 'status' => 'in_place',
                 'simple' => 'This creates the empty shell of every page first, before spending anything on AI.',
                 'what' => "Clones the template per city, resolves placeholders like {city}/{state}, writes one page file per city×template, rebuilds the page index.",
                 'who' => 'Platform Admin triggers; System executes', 'where' => 'includes/generation/engine.php (generate_city_pages()), admin/generate.php'],
                ['step' => 'Clean up orphan pages', 'status' => 'in_place',
                 'simple' => 'This deletes leftover page files from templates that no longer exist, before paying to fill them with content.',
                 'what' => "Stale page files from removed templates are cleared before the AI content pass, so they don't pollute the page index or waste AI spend.",
                 'who' => 'System (automatic)', 'where' => 'includes/generation/engine.php'],
                ['step' => 'Generate AI content per page', 'status' => 'in_place',
                 'simple' => 'This is the AI actually writing the real words on every page.',
                 'what' => "Fills every AI block from the niche's own prompt registry — roughly $0.20/city for a 30-page set. force_locked wipes existing content without refilling, so it's not safe to use at scale on an already-filled site.",
                 'who' => 'Platform Admin triggers; System (Claude) executes', 'where' => 'generate.py, admin/ai_generate.php'],
                ['step' => 'Generate blog posts (optional, per domain)', 'status' => 'in_place',
                 'simple' => "This writes real blog posts, but only publishes the ones that actually pass a quality check.",
                 'what' => "About 25 hand-authored topics per niche, 3 posts per domain, Haiku model (Sonnet's default thinking burned the token budget on this prompt in testing). A real quality check (word count, keyword-stuffing cap, banned-overclaim phrases) gates auto-publish — a post that fails stays a draft, never force-published.",
                 'who' => 'System (Claude), triggered by Platform Admin', 'where' => 'generate_blog_posts() in generate.py'],
            ],
        ],
        [
            'title' => 'G — Site Factory: anti-duplicate variance, SEO check, deploy',
            'rows' => [
                ['step' => 'Rotate visuals and structure fleet-wide', 'status' => 'in_place',
                 'simple' => "This makes sure a hundred domains built from the same master don't all look like obvious copies to Google.",
                 'what' => "Color/logo pool, photo variation, block-order variance, CSS class-name rotation, schema key-order reordering — all automatic on every batch build.",
                 'who' => 'System (automatic on batch builds)', 'where' => 'Gen-Visual / Gen-Image / Gen-Mod tabs'],
                ['step' => 'Run the SEO gate', 'status' => 'in_place',
                 'simple' => 'This automatically checks that every page is actually set up to rank before it goes out.',
                 'what' => "Checks: primary keyword in every H1, exactly one H1 per page, title leads with the keyword (not just contains it), titles/meta descriptions present and not duplicated, schema types unchanged, canonical points at the site's own domain. Reports only today — it flags problems, it doesn't block a bad build yet.",
                 'who' => 'System (automatic on batch builds)', 'where' => 'includes/multisite/seo_gate.php'],
                ['step' => 'Build the static site', 'status' => 'in_place',
                 'simple' => "This turns everything above into the real HTML files that actually get served.",
                 'what' => "Real static HTML generation, with schema.org JSON-LD (FAQPage/sameAs/BlogPosting) resolved fresh from the page's actual current content every time — never stale, never a fabricated rating or address.",
                 'who' => 'Platform Admin triggers; System executes', 'where' => 'includes/static_build.php, includes/schema.php'],
                ['step' => 'Deploy to the live host', 'status' => 'in_place',
                 'simple' => 'This pushes the finished site to the real server where visitors and Google actually see it.',
                 'what' => "FTP or SFTP push to the live host, driven by each site's own deploy config.",
                 'who' => 'Platform Admin', 'where' => 'includes/multisite/deploy.php, admin/batch.php'],
                ['step' => 'Real-world QA before go-live', 'status' => 'in_place',
                 'simple' => "This is a human double-checking the page actually works well in the real world, not just in our own code.",
                 'what' => "Manual, not code-enforced: PageSpeed Insights 90+, Google Rich Results Test, Mobile-Friendly check, Search Console sitemap submission + indexing request, internal link crawl. Off-page signals (backlinks, citations, Google Business Profile) are explicitly called out as outweighing everything else here for local-service ranking, and none of this tooling does anything for those.",
                 'who' => 'Platform Admin', 'where' => 'Manual — Google\'s own tools'],
            ],
        ],
        [
            'title' => 'H — LPC: one client\'s niche profile to one live page',
            'rows' => [
                ['step' => 'Create a reusable Niche Profile', 'status' => 'in_place',
                 'simple' => "This is the lighter LPC version of a niche brief: tone, rules, and what each section of a page should cover.",
                 'what' => "Tone, guardrails (industry-accuracy/safety rules — never referral-network framing, since an LPC client does their own work), six content-slot instructions, default service list, trust-bar items. Agencies can't edit this — Platform Admin only.",
                 'who' => 'Platform Admin only', 'where' => 'admin/niche_profiles.php'],
                ['step' => "Match a new client to a niche profile", 'status' => 'in_place',
                 'simple' => "This automatically figures out which industry template a new client belongs to.",
                 'what' => "Plain substring match against whatever industry category the new client typed in the onboarding wizard.",
                 'who' => 'System (automatic)', 'where' => 'lpc_match_niche_profile()'],
                ['step' => 'Pull in real per-city facts', 'status' => 'in_place',
                 'simple' => "This gets real government population/income/housing data for the client's city instead of letting the AI guess.",
                 'what' => "Real US Census data — population, median income, home value, homeownership rate, housing stock — not AI-guessed, not the same per-master research file Site Factory uses (a deliberate, separate data source).",
                 'who' => 'System (automatic)', 'where' => 'lpc_get_city_research(), admin/infra/lib/census.php'],
                ['step' => "Generate one page's content", 'status' => 'in_place',
                 'simple' => "This is the actual moment the AI writes a specific page, using the niche profile and the real city facts together.",
                 'what' => "System prompt (descriptor/guardrails/tone/a hard never-invent-a-fact rule) + user prompt (primary/secondary keywords, the real city fact block, per-slot guidance from the niche profile) sent to Claude. Phone number and image are never AI-generated — both filled from real data afterward, and the page title is forced to lead with the primary keyword.",
                 'who' => 'Platform Admin, Agency Admin trigger it; System (Claude) generates', 'where' => 'lpc_generate_page_content(), includes/landing_page_clients_ai.php'],
            ],
        ],
        [
            'title' => 'I — What actually makes any of this rank',
            'rows' => [
                ['step' => 'Real facts, never invented', 'status' => 'in_place',
                 'simple' => "Both products explicitly tell the AI to use only verified real data, or say plainly that none exists — never make something up.",
                 'what' => "Enforced as a hard rule in both AI prompts: never invent a phone number, address, review count, or statistic. Government/authoritative sources (Census, NOAA) are fetched directly rather than asked of the AI specifically so it can't fabricate a number next to a cited real source.",
                 'who' => 'n/a (built into every prompt)', 'where' => 'Both AI pipelines'],
                ['step' => 'Schema.org structured data resolved fresh, every time', 'status' => 'in_place',
                 'simple' => "The hidden markup that helps Google understand a page is rebuilt from the page's real current content, never left stale.",
                 'what' => "FAQPage/sameAs/BlogPosting schema resolved at render time from the page's actual live content — never a fabricated rating or address, and never out of sync with what a visitor actually sees.",
                 'who' => 'n/a (automatic)', 'where' => 'includes/schema.php'],
                ['step' => 'Internal links only point to pages that actually exist', 'status' => 'in_place',
                 'simple' => "A link to another page only appears if that page is actually real on this exact site — never a guess, never a dead link.",
                 'what' => "Related-service and related-city links are checked against the domain's real, currently-built page set at render time — if a page wasn't built for this domain, the link to it simply doesn't render.",
                 'who' => 'n/a (automatic)', 'where' => 'plugins/related_links, plugins/services_links'],
                ['step' => 'Real, unique images — not stock photos', 'status' => 'in_place',
                 'simple' => "Each city gets a real, correct photo of itself and its own unique data chart, not a generic stock image reused everywhere.",
                 'what' => "A real, geo-correct, freely-licensed city photo (Wikimedia Commons) plus genuinely unique per-city data visualizations — incidentally also avoids duplicate alt text across pages.",
                 'who' => 'n/a (automatic)', 'where' => 'plugins/city-image, plugins/image-data-chart, plugins/image-area-map'],
                ['step' => "Anti-duplicate-content machinery, fleet-wide", 'status' => 'in_place',
                 'simple' => "A hundred sites built from the same master don't read as obvious copies of each other to Google.",
                 'what' => "Color/logo rotation, photo treatment variance, block-order variance, CSS class-name rotation, schema key-order shuffling — all automatic across every batch build.",
                 'who' => 'n/a (automatic)', 'where' => 'Gen-Visual / Gen-Image / Gen-Mod tabs'],
            ],
        ],
        [
            'title' => 'J — Converging LPC toward Site Factory\'s rigor (recommendations from 2026-11-21 discussion, not yet decided)',
            'rows' => [
                ['step' => 'Extract keyword scoring into a shared module both products call', 'status' => 'needs_adding', 'gate' => 'sell', 'effort' => 'major',
                 'simple' => 'This would let LPC use real keyword data too, instead of reinventing its own version of something Site Factory already built.',
                 'what' => "Doesn't exist — Site Factory's real keyword-scoring formula (infra_kw_score(), Demand × Winnability × Lead-value) lives only in admin/infra/lib/keywords.php, used only for Site Factory's city-expansion decision. Recommended: extract it into a shared library both products call — matching this codebase's own \"one module per service, reused everywhere\" principle — rather than LPC building a second, separate version. Real new cost: per-client API spend (DataForSEO/Ahrefs) that doesn't exist in LPC today, so this needs to be opt-in or cost-capped per client, not automatic for every one of potentially hundreds of LPC clients. Prerequisite for the next row.",
                 'who' => 'Would be: Platform Admin (build); Agency Admin (opt in per client later)', 'where' => 'Would extend admin/infra/lib/keywords.php into a shared include'],
                ['step' => 'Give LPC a real primary keyword instead of a fill-in-the-blank pattern', 'status' => 'needs_adding', 'gate' => 'sell', 'effort' => 'moderate',
                 'simple' => "This would check that an LPC page's primary keyword is a real search term people actually use, not just an assumed pattern.",
                 'what' => "Today LPC's primary keyword is just \"{service} in {city}, {state}\" or a simple keyword_pattern substitution — no volume data, no check it's a real target at all. This is the single biggest keyword-quality gap between the two products. Depends on the shared keyword-scoring module above.",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => 'Would extend lpc_default_primary_keyword(), includes/landing_page_clients_ai.php'],
                ['step' => "Check for cannibalization across one client's own pages", 'status' => 'needs_adding', 'gate' => 'sell', 'effort' => 'moderate',
                 'simple' => "This would catch two of the SAME client's pages competing for the same keyword, before both go live.",
                 'what' => "Doesn't exist for LPC — same confirmed gap as Site Factory's version (section C), but scoped to one client's own page set instead of a whole niche fleet, which makes it a much smaller, cheaper check (a handful of pages, not 30+).",
                 'who' => 'Would be: Platform Admin, Agency Admin', 'where' => "Would extend client.php's Cities & Services tab, before Publish"],
                ['step' => 'Let a niche profile turn optional sections on/off per niche', 'status' => 'needs_adding', 'gate' => 'retain', 'effort' => 'moderate',
                 'simple' => 'This would stop giving every single LPC client the exact same page skeleton regardless of whether it actually fits that niche.',
                 'what' => "Site Factory has 39 block types + archetypes that change which blocks appear by page intent. LPC has a fixed set of sections that appear on every page, every niche, with no archetype concept at all — a plumbing client and a dog-walking client get an identical page skeleton today. Recommended as a lighter, scoped version of Site Factory's archetype idea (toggle comparison/steps/seasonal_calendar on or off per niche), not a full 39-type system — LPC's simpler one-client-at-a-time use case doesn't need that much variety.",
                 'who' => 'Would be: Platform Admin', 'where' => "Would extend the niche profile's content_slots, admin/niche_profiles.php"],
                ['step' => 'Add a shared per-(city, niche) local-flavor research layer', 'status' => 'needs_adding', 'gate' => 'retain', 'effort' => 'major',
                 'simple' => 'This would give LPC pages real local color — notable industries, a market blurb — instead of just dry Census numbers.',
                 'what' => "Site Factory has a real AI research step gathering qualitative local facts (industries, top employers, market blurb, local note), cached once per master and reused free across every cloned city. LPC only gets real Census numbers (population/income/home value) — real but dry, with no \"what's actually interesting about this place\" layer at all. Recommended cache key: per (city, niche) pair, SHARED across every LPC client in that niche serving that city — if ten different plumbing clients all serve Dallas, that's one research call, not ten, mirroring Site Factory's own per-master caching pattern exactly.",
                 'who' => 'Would be: Platform Admin (build); System (Claude) generates', 'where' => 'Would be a new shared cache + extend includes/landing_page_clients_ai.php'],
            ],
        ],
    ];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Platform Information — <?= h(SITE_TITLE) ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.lpc-status-unknown { background:#f1f5f9; color:#64748b; }
.lpc-roadmap-status { font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.03em; padding:2px 9px; border-radius:10px; white-space:nowrap; display:inline-block; }
.lpc-roadmap-status-complete { background:#dcfce7; color:#166534; }
.lpc-roadmap-status-todo { background:#fef3c7; color:#92400e; }
.lpc-roadmap-status-wontdo { background:#f1f5f9; color:#64748b; }
.lpc-roadmap-status-deferred { background:#dbeafe; color:#1e40af; }
.lpc-roadmap-table td { vertical-align:top; }
.lpc-roadmap-cap { font-weight:700; }
.lpc-roadmap-roles { font-size:.78rem; color:#6b7280; }
.lpc-roadmap-detail { font-size:.82rem; line-height:1.6; color:#374151; }
.lpc-roadmap-gate, .lpc-roadmap-effort { font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.03em; padding:2px 9px; border-radius:10px; white-space:nowrap; display:inline-block; }
.lpc-roadmap-gate-sell { background:#fee2e2; color:#991b1b; }
.lpc-roadmap-gate-retain { background:#dbeafe; color:#1e40af; }
.lpc-roadmap-gate-differentiate { background:#f1f5f9; color:#64748b; }
.lpc-roadmap-effort-quick { background:#dcfce7; color:#166534; }
.lpc-roadmap-effort-moderate { background:#fef3c7; color:#92400e; }
.lpc-roadmap-effort-major { background:#ede9fe; color:#5b21b6; }
.lpc-roadmap-na { color:#9ca3af; font-size:.8rem; }
.lpc-roadmap-filters { display:flex; gap:14px; align-items:center; flex-wrap:wrap; margin:14px 0 20px; padding:12px 16px; background:#fff; border:1px solid var(--pc-line); border-radius:12px; }
.lpc-roadmap-filters label { font-size:.78rem; font-weight:700; color:#374151; margin-right:6px; }
.lpc-roadmap-filters select { font-size:.82rem; padding:5px 8px; border-radius:8px; border:1px solid var(--pc-line); }
.lpc-roadmap-filters .lpc-roadmap-count { font-size:.78rem; color:#6b7280; margin-left:auto; }
.lpc-roadmap-section-empty { display:none; }
.lpc-roadmap-section-tag { display:block; font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.03em; color:#1e3a5f; margin-bottom:4px; }
.lpc-wf-table td { vertical-align:top; }
.lpc-wf-step { font-weight:700; }
.lpc-wf-step-n { color:#9ca3af; font-weight:400; margin-right:4px; }
.lpc-wf-who, .lpc-wf-where { font-size:.78rem; color:#6b7280; }
.lpc-wf-where code { font-size:.76rem; }
.lpc-wf-what { font-size:.82rem; line-height:1.6; color:#374151; }
.pcadmin-subtabs-row-label { font-size:.68rem; text-transform:uppercase; letter-spacing:.06em; color:var(--pc-muted); margin:10px 0 2px; }
.pcadmin-subtabs-row .pcadmin-subtabs { margin-bottom:10px; border-bottom:none; }
.pcadmin-subtabs-row:last-of-type .pcadmin-subtabs { border-bottom:1px solid var(--pc-line); margin-bottom:22px; }
.pcadmin-subtabs-section-title { font-family:'Space Grotesk',sans-serif; font-size:1.1rem; font-weight:700; color:#1e3a5f; margin:22px 0 6px; padding-top:14px; border-top:1px solid var(--pc-line); }
</style>
</head>
<?php lpc_admin_open('platform_info', 'Platform Information'); ?>
<?php foreach ($TAB_ROWS as $row): ?>
<?php if (!empty($row['section_title'])): ?>
    <div class="pcadmin-subtabs-section-title"><?= h($row['section_title']) ?></div>
<?php endif; ?>
<div class="pcadmin-subtabs-row">
    <div class="pcadmin-subtabs-row-label"><?= h($row['label']) ?></div>
    <div class="pcadmin-subtabs">
        <?php foreach ($row['tabs'] as $key): ?>
            <a class="<?= $tab === $key ? 'active' : '' ?>" href="platform_info.php?tab=<?= h($key) ?>"><?= h($TABS[$key]) ?></a>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<?php if ($tab === 'who_logged_in'):
    $sessions = platform_sessions_load();
    $now = time();

    $rows = [];
    foreach ($sessions as $sid => $s) {
        $online = empty($s['logout_at']) && ($now - ($s['last_seen'] ?? 0)) <= PLATFORM_SESSION_ONLINE_WINDOW;
        $identity = lpc_actor_identity_label($s['role'] ?? 'super_admin', $s['agency_id'] ?? null, $s['client_id'] ?? null);
        $endAt = $s['logout_at'] ?? $s['last_seen'] ?? $s['login_at'];
        $rows[] = [
            'sid'      => $sid,
            'online'   => $online,
            'role'     => $identity['role_label'],
            'name'     => $identity['name'],
            'ip'       => $s['ip'] ?? '',
            'login_at' => (int) ($s['login_at'] ?? 0),
            'last_seen'=> (int) ($s['last_seen'] ?? 0),
            'end_at'   => (int) $endAt,
            'status'   => $online ? 'Online' : (!empty($s['logout_at']) ? 'Logged out' : 'Timed out'),
            'duration' => max(0, (int) $endAt - (int) ($s['login_at'] ?? 0)),
        ];
    }
    usort($rows, fn($a, $b) => $b['login_at'] <=> $a['login_at']);
    $online = array_values(array_filter($rows, fn($r) => $r['online']));
    ?>

    <h3 style="margin-top:0;">Currently Logged In</h3>
    <?php if (!$online): ?>
        <p class="meta">Nobody's actively logged in right now.</p>
    <?php else: ?>
        <table class="lpc-table" style="margin-bottom:28px;">
            <thead><tr><th>Who</th><th>Role</th><th>Logged In Since</th><th>Last Active</th><th>IP</th></tr></thead>
            <tbody>
            <?php foreach ($online as $r): ?>
                <tr>
                    <td><strong><?= h($r['name']) ?></strong></td>
                    <td><?= h($r['role']) ?></td>
                    <td><?= h(date('M j, g:i a', $r['login_at'])) ?></td>
                    <td><?= h(platform_info_fmt_duration($now - $r['last_seen'])) ?> ago</td>
                    <td><?= h($r['ip']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h3>Login History</h3>
    <p class="meta" style="margin-bottom:12px;">
        Grouped by day, newest first. "Timed out" means the session went quiet without an explicit
        logout — its end time (and duration) is its last recorded activity, not an exact sign-off.
        Kept for 180 days.
    </p>
    <?php
    $byDay = [];
    foreach ($rows as $r) {
        $day = date('Y-m-d', $r['login_at']);
        $byDay[$day][] = $r;
    }
    krsort($byDay);
    if (!$byDay): ?>
        <p class="meta">No login history recorded yet.</p>
    <?php else: foreach ($byDay as $day => $dayRows): ?>
        <h4 style="margin:20px 0 8px;font-family:'Space Grotesk',sans-serif;"><?= h(date('l, F j, Y', strtotime($day))) ?></h4>
        <table class="lpc-table" style="margin-bottom:8px;">
            <thead><tr><th>Who</th><th>Role</th><th>Logged In</th><th>Ended</th><th>Duration</th><th>Status</th><th>IP</th></tr></thead>
            <tbody>
            <?php foreach ($dayRows as $r): ?>
                <tr>
                    <td><strong><?= h($r['name']) ?></strong></td>
                    <td><?= h($r['role']) ?></td>
                    <td><?= h(date('g:i a', $r['login_at'])) ?></td>
                    <td><?= $r['online'] ? '&mdash;' : h(date('g:i a', $r['end_at'])) ?></td>
                    <td><?= h(platform_info_fmt_duration($r['duration'])) ?></td>
                    <td>
                        <span class="lpc-status lpc-status-<?= $r['online'] ? 'running' : ($r['status'] === 'Logged out' ? 'stopped' : 'unknown') ?>">
                            <?= $r['online'] ? 'Online' : h($r['status']) ?>
                        </span>
                    </td>
                    <td><?= h($r['ip']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; endif; ?>

<?php endif; ?>

<?php if ($tab === 'how_it_works'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">What this is, how it's built, how to use it</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>This is a service that builds and sells local-SEO landing pages to other businesses,
        either directly or through agencies.</strong> A multi-city landing-page service sold to
        external businesses (plumbers, restoration companies, etc.) — each client gets one page per city
        &times; service combo (e.g. "Fire Damage Restoration in Plano, TX"), hosted on their own
        WordPress site via a small plugin we give them. Resold through agencies — an agency buys access
        and onboards its own clients, scoped to only what it owns.
    </p>
    <h4 style="margin-bottom:4px;">Roles</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.8;font-size:.88rem;">
        <li><strong>This is Scott — the one person who runs the whole platform.</strong>
            <strong>Platform Admin</strong> — approves every new agency (never self-serve),
            sets each agency's monthly fee and spend cap, owns Niche Profiles (global, shared across every
            agency — so one agency can't silently change AI output for another's clients), platform-wide
            reporting, and the first stage of content review.</li>
        <li><strong>This is an agency reselling the product to its own clients.</strong>
            <strong>Agency Admin</strong> — logs in separately (<code>agency_login.php</code>), sees only
            the clients under its own agency (not necessarily ones it personally created — Scott can set
            up a client and hand it to an agency too), pays its own platform bill via Stripe, runs
            onboarding, can save its own branding (logo/display name) on its Agencies entry — stored but
            not currently shown anywhere in this admin (the sidebar always reads "PlusCities" now), and
            gives the second/final stage of content review before a page goes live.</li>
        <li><strong>This is the actual business whose pages these are.</strong>
            <strong>End Client</strong> — the actual business. Gets a separate read-only login
            (<code>client_login.php</code> &rarr; a stripped-down reporting-only portal, never this
            screen) showing GSC clicks and "Tried to Contact" counts for just their own pages.</li>
        <li><strong>This lets Scott or an agency see the product exactly as someone else would see it,
            without ever touching their password.</strong>
            <strong>"Log in as"</strong> (the Clients list's per-row button) — Platform Admin can view the
            product as any agency or any client; Agency Admin can view it as one of its own clients only
            (never another agency's). Neither ever touches the target account's real password. One hop
            only — you can't start a second impersonation while already in one, exit back to yourself
            first — and every start/stop is written to the server error log. Note: the Who's Logged In
            tab tracks the REAL account during impersonation, not whoever's currently being viewed as.</li>
        <li><strong>Scott's own clients aren't a special case — they're just another agency in the
            system.</strong> <strong>Scott's own direct-sale work</strong> runs through "Scott's Agency,"
            a normal agency row like any other — not a separate code path. If you created a client before
            any of this existed, it already belongs to that agency and nothing changed for it.</li>
    </ul>
    <h4 style="margin-bottom:4px;">Content approval — on by default, per-agency toggle</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <strong>A page doesn't go live until two different people have signed off on it — unless the
        Platform Admin has turned that off for a specific agency.</strong> Publishing a page doesn't go
        live immediately — it queues on the <strong>Approvals</strong> screen (sidebar, with a pending
        count badge): the Platform Admin approves first, then the owning agency approves, and only then
        does it actually publish. This defaults on for every agency, including the platform's own, but
        it's a real per-agency switch on the <strong>Settings</strong> screen (sidebar) — not a hardcoded
        rule, and never something an agency can set for itself. The Pipeline column on the Clients list
        shows "N awaiting review"/"N rejected" whenever that's actually happening.
    </p>
    <h4 style="margin-bottom:4px;">Billing &amp; access</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.8;font-size:.88rem;">
        <li><strong>This is where Scott sets up a new agency and sends them a real bill.</strong> The
            <strong>Agencies</strong> screen (sidebar, Scott-only) creates agencies and generates a
            real Stripe Checkout link to send them — set a Monthly Platform Fee first. Changing that fee
            later updates an already-paying agency's real live price, not just the next link.</li>
        <li><strong>If an agency stops paying, their login is cut off right away, but their clients' pages
            get a 15-day grace period before anything actually goes down.</strong> A failed payment
            suspends the agency's login immediately (Stripe webhook &rarr;
            <code>status: suspended</code>) <em>and</em> starts a 15-day grace period before their client
            sites actually get paused — a daily cron enforces that automatically
            (<code>tools/lpc_check_grace_periods.php</code>), it isn't instant.</li>
        <li><strong>An agency can save its own logo and name, but nothing displays it anywhere right
            now.</strong> Branding fields on its Agencies entry still exist and still save correctly —
            there's just no consumer left to show them; the sidebar brand mark was changed this session
            to always read "PlusCities," which was the only place this was ever displayed.</li>
    </ul>
    <h4 style="margin-bottom:4px;">How it's built</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.8;font-size:.88rem;">
        <li><strong>The content-writing engine is the exact same one the other niche sites already
            use.</strong> Content reuses this site factory's own engine — the same AI content pipeline,
            real per-city Census research (population, income, home values, year built, etc.), a real
            NOAA climate data chart per city, and niche-specific content templates the four live niche
            sites (water/mold/pest/appliance) already use.</li>
        <li><strong>A client's pages show up on their own WordPress site, wrapped in their own
            theme.</strong> Each client's pages are stored here (<code>clients/{id}/data/</code>), then
            published to a separate delivery server their WordPress plugin fetches from — a thin,
            stateless proxy that renders inside <strong>their own theme's header/footer</strong>, so it
            inherits their real site's look with no custom CSS to fight against. A small floating badge
            the plugin injects site-wide links back to a public Service Area listing page, grouped
            City &gt; Services by default — or, optionally, Location &gt; City &gt; Services for a
            client with more than one, or fully agency-authored via Custom Layout (see the Service
            Area Page tab) — with real nearby-city cross-linking between pages.</li>
        <li><strong>Each industry has its own template for what a page should cover.</strong> A niche
            profile (Niche Profiles, sidebar) defines content slots and a default service list
            per industry vertical — a new client's wizard offers these as checkboxes, never auto-copied.</li>
    </ul>
    <h4 style="margin-bottom:4px;">How to use it</h4>
    <ol style="margin:0;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>This is where you start: entering who the client actually is.</strong>
            <strong>+ New Client</strong> — the wizard: business identity, industry (matches a niche
            profile), services offered, real hub metro(s), target cities per hub.</li>
        <li><strong>The system immediately writes a first draft of every page for you.</strong> Finishing
            the wizard immediately AI-generates a draft page for every city &times; service
            combination (real cost per page) — nothing publishes yet.</li>
        <li><strong>This is the main screen where you manage everything about a client's pages.</strong>
            In the client's workspace: set Content Profile (tone/excluded services) <em>before</em>
            reviewing drafts, then use <strong>Cities &amp; Services</strong> — a city-grouped matrix
            with a checkbox per page and four selection-based actions:
            <ul style="margin:4px 0 0;padding-left:18px;">
                <li><strong>This pulls in real facts about a city.</strong>
                    <strong>Research Selected</strong> — real Census population lookup, free, runs once
                    per unique city among the pages checked.</li>
                <li><strong>This rewrites the selected pages.</strong>
                    <strong>Generate / Refresh Selected</strong> — redraws each checked page one at a time
                    with live progress, with its own checkboxes for what to actually spend on: refresh
                    hero image, re-fetch climate data ($), regenerate text content ($), and skip locked
                    pages.</li>
                <li><strong>This makes the selected pages go live.</strong>
                    <strong>Publish Selected</strong> — makes the checked drafts live.</li>
                <li><strong>This double-checks that what's live matches what it should be.</strong>
                    <strong>Check Live Selected</strong> — fetches each page's real public URL and
                    compares what it's actually serving against what the data says it should be (hero
                    image, area map, climate chart) — the one check that catches a host's CDN still
                    serving a stale cached copy.</li>
            </ul>
        </li>
        <li><strong>The status shown is always honest about real problems, not just whether a page is
            published.</strong> The Status column is honest, not decorative — a page can say Published
            and still carry a &#9888; warning if something expected (hero image, climate data, etc.) is
            actually missing. Lock any page that's final to block it from being touched by Regenerate.</li>
        <li><strong>This is how you hand the client what they need to connect their own site.</strong>
            Once pages are published, go to the Delivery tab — download the plugin zip and copy the API
            key to email the client (built-in compose form).</li>
        <li><strong>Once the client sets it up correctly, you'll see it marked as working.</strong> Once
            they paste the key into their WordPress plugin settings, the status badge on the Clients
            list flips to Connected.</li>
        <li><strong>This automatically counts real visitor interest on a page.</strong> Once live, the
            plugin tracks taps on a page's phone number/CTA buttons automatically (no
            setup) — rolled into the "Tried to Contact" total on the Clients list and the per-page
            Reporting tab. It's an intent signal, not a confirmed call or lead, and is the best evidence
            to show a client/agency the pages are actually doing something.</li>
        <li><strong>This shows real Google search numbers once the client grants access.</strong> On the
            Reporting tab: have the client add our email as a Restricted (read-only) user on their
            real Google Search Console property, paste the property URL in, and real per-page impressions/
            clicks start showing instead of "Not Connected" — nothing on our end until they actually grant
            that access.</li>
    </ol>
    <p style="font-size:.8rem;color:#6b7280;margin:14px 0 0;">Full step-by-step checklist:
        <code>docs/landing-page-clients-onboarding.md</code>.</p>
<?php endif; ?>

<?php if ($tab === 'city_page'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">What a City Page is, and how it's put together</h3>

    <h4 style="margin-bottom:4px;">1. What it is</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>A City Page is the one page a client gets for a single city &times; service combination</strong>
        &mdash; e.g. "Water Damage Restoration in Plano, TX." It's not written as one block of text; it's
        assembled from a fixed set of smaller, independent <strong>blocks</strong> (a hero, an FAQ, a cost
        table, a neighborhoods guide, etc.), each one generated, edited, locked, and regenerated on its own.
        Every page in a client's site is built from the same shared pool of block types, so a plumbing
        client and a restoration client both get real, professional pages without either one needing
        custom code.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>The one rule underneath all of it: nothing specific is ever made up.</strong> Any claim a
        block makes that could actually be checked &mdash; a number, a place name, a rule, a quote, a
        statistic &mdash; has to trace back to a real source: a researched fact about that city, a dataset
        (like Census data), or the client's own profile. General, unverifiable statements don't need a
        source. This is the same engine described on the Spec Document tab (Section 4, "Writer contract")
        &mdash; this tab explains it in plain English; that tab has the full technical spec.
    </p>

    <h4 style="margin-bottom:4px;">2. How it works</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 8px;">
        <strong>Every page is built from three groups of blocks, in a fixed arrangement:</strong>
    </p>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.8;font-size:.88rem;">
        <li><strong>The spine &mdash; always the same 4 blocks, never swapped:</strong> Hero, a
            "[Service] in [City]" overview, an FAQ, and a Service Area block. These exist on every page
            because every page needs them, which also means they look the most similar page to page.</li>
        <li><strong>The city pool &mdash; pick 5 or 6:</strong> things that are true about the
            <em>city</em>, not the service &mdash; climate, housing stock, neighborhoods, local permits/
            rules, utilities, HOA rules, the season, local hazards, and real reviews from that city if the
            client has them. Only an actual 5-6 are used per page, chosen based on what real facts/data
            are actually available for that city.</li>
        <li><strong>The service pool &mdash; pick 3 or 4:</strong> things that are true about the
            <em>service</em> &mdash; common problems, expert guidance, a data table, the process, cost
            factors, why-choose-us, repair-vs-replace, maintenance tips, what-to-expect. These repeat
            across a client's different cities for the same service, but no more than half the choices
            repeat &mdash; they get rotated so the same service in two different cities doesn't read
            identically.</li>
    </ul>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 8px;">
        <strong>Those counts (5-6 and 3-4) are mandatory, not a suggestion</strong> &mdash; what varies is
        <em>which specific blocks</em> get chosen, never how many. That's deliberate: the city- and
        service-pool blocks are actually where most of a page's real, city-specific content lives &mdash;
        the spine is necessarily similar everywhere since it's just structure. All together, a finished
        page is 12-14 blocks and roughly 900-1,500 words.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 8px;">
        <strong>Each block is one of three types, which decides what you're allowed to do to it:</strong>
    </p>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.8;font-size:.88rem;">
        <li><strong>Editable (AI-written)</strong> &mdash; can be fully hand-edited, and Regenerate rewrites
            it from scratch using the real facts, in new wording every time (never locked phrasing).</li>
        <li><strong>Automatic (data-built)</strong> &mdash; e.g. the Census housing-stock stats or the
            niche's own pre-authored data table; you can edit its short intro text where it has one, but
            Regenerate re-fetches the real data rather than rewriting prose.</li>
        <li><strong>Client-supplied</strong> &mdash; content the client provided directly (like their own
            reviews); fully editable, but there's nothing to "regenerate" since it was never AI-written.</li>
    </ul>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 8px;">
        <strong>Locking a block freezes it completely</strong> &mdash; its content, and for a data block its
        underlying data too &mdash; until someone manually unlocks it, so a Regenerate pass can touch the
        rest of the page without disturbing a block that's already finished. Spine blocks can't be swapped
        for anything else (there's no alternative to swap to); city- and service-pool blocks can be swapped
        for a different block from the same pool as long as they're unlocked.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>The page itself also carries real SEO and conversion plumbing</strong>: a configurable URL
        pattern per client, schema markup (LocalBusiness/Service/FAQPage/breadcrumbs, plus real star-rating
        schema if the client has real reviews), a hero image plus an interactive service-area map, and two
        call-to-action banners offering both click-to-call and a short quote form. One real difference from
        the written spec worth flagging: the spec (Spec Document tab, Section 5) calls for a sticky
        mobile click-to-call bar, but it was built and then deliberately removed in the actual pages
        &mdash; pages render inside the client's own WordPress theme, and Scott's rule is that a page should
        only ever use whatever header/footer/call-to-action that theme already provides, not compete with
        it. See the Product Roadmap tab's "Visual page design" row for the full reasoning.
    </p>
    <p style="font-size:.8rem;color:#6b7280;margin:14px 0 0 0;">
        Full technical spec (pools, writer contract, lock/edit/regenerate/swap table, page-frame details):
        Spec Document tab, Sections 4-6 of <code>docs/PLUSCITIES_FEATURE_SPEC.md</code>. The visual/
        component-level design (FAQ accordion, CTA band, stat tiles, etc.) lives in
        <code>docs/PLUSCITIES_PAGE_DESIGN_SIMPLE.md</code> (not currently surfaced in this admin).
    </p>

    <h4 style="margin:28px 0 4px;">3. Every block, one row each</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 8px;">
        All 22 block types (4 spine + 9 city-pool + 9 service-pool), verified directly against the shipped
        code (<code>includes/pluscities_lifecycle.php</code>, <code>pluscities_writer.php</code>,
        <code>pluscities_research.php</code>), not the spec's prose alone &mdash; two places where the two
        actually disagree are called out in their own row's Notes column rather than silently picked one
        way.
    </p>
    <div style="display:flex;gap:14px;flex-wrap:wrap;font-size:.78rem;color:#374151;margin:0 0 10px;">
        <span><span class="lpc-city-block-pill lpc-city-block-editable">Editable</span> AI-written from facts</span>
        <span><span class="lpc-city-block-pill lpc-city-block-automatic">Automatic</span> data-built, no AI</span>
        <span><span class="lpc-city-block-pill lpc-city-block-client">Client-supplied</span> never AI-written</span>
    </div>
    <style>
        .lpc-city-block-pill { display:inline-block; padding:2px 9px; border-radius:999px; font-size:.72rem; font-weight:600; }
        .lpc-city-block-editable  { background:#e0e7ff; color:#3730a3; }
        .lpc-city-block-automatic { background:#d1fae5; color:#065f46; }
        .lpc-city-block-client    { background:#fde7f3; color:#9d174d; }
    </style>
    <?php
    $classLabels = ['editable' => 'Editable', 'automatic' => 'Automatic', 'client' => 'Client-supplied'];
    foreach (platform_info_city_page_blocks_data() as $section): ?>
        <h4 class="lpc-roadmap-section" style="margin:22px 0 8px;font-family:'Space Grotesk',sans-serif;color:#1e3a5f;"><?= h($section['title']) ?></h4>
        <table class="lpc-table" style="margin-bottom:8px;">
            <thead><tr>
                <th style="width:15%;">Block</th>
                <th style="width:10%;">Classification</th>
                <th style="width:22%;">What it is</th>
                <th style="width:28%;">How it works</th>
                <th style="width:25%;">Notes</th>
            </tr></thead>
            <tbody>
            <?php foreach ($section['rows'] as $r): ?>
                <tr>
                    <td><strong><?= h($r['block']) ?></strong></td>
                    <td><span class="lpc-city-block-pill lpc-city-block-<?= h($r['class']) ?>"><?= h($classLabels[$r['class']]) ?></span></td>
                    <td><?= h($r['what']) ?></td>
                    <td><?= h($r['how']) ?></td>
                    <td><?= $r['note'] !== '' ? h($r['note']) : '<span style="color:#9ca3af;">&mdash;</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($tab === 'roadmap'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Gap analysis: current code vs. the target feature spec</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        A role &times; capability matrix comparing what's actually built today against a full feature
        and permissions spec Scott supplied (2026-11-20), which defines a 5-role model &mdash;
        <strong>Platform Admin</strong>, <strong>Agency Admin</strong>, <strong>Agency Editor</strong>,
        <strong>Client Approver</strong>, <strong>Client Viewer</strong> &mdash; against what the live
        code today only implements as 3 roles (<code>super_admin</code>, <code>agency_admin</code>,
        <code>end_client</code>). Every row below was verified by reading the actual current code, not
        carried over from an earlier summary. Status is simplified to two states &mdash; a "To Be Done"
        row may already be partially built; the detail column says exactly what's there and what's left.
        This is a point-in-time snapshot: re-check a row against the code before trusting an old
        "Complete" after a big change in that area.
    </p>
    <?php
    $gateLabels   = ['sell' => 'Must-Have to Sell', 'retain' => 'Retention', 'differentiate' => 'Differentiator'];
    $effortLabels = ['quick' => 'Quick', 'moderate' => 'Moderate', 'major' => 'Major'];
    ?>
    <div class="lpc-roadmap-filters">
        <span><label for="rm-filter-gate">Launch gate</label>
            <select id="rm-filter-gate" onchange="lpcRoadmapFilter()">
                <option value="">All</option>
                <?php foreach ($gateLabels as $k => $label): ?>
                    <option value="<?= h($k) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span><label for="rm-filter-effort">Effort</label>
            <select id="rm-filter-effort" onchange="lpcRoadmapFilter()">
                <option value="">All</option>
                <?php foreach ($effortLabels as $k => $label): ?>
                    <option value="<?= h($k) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span><label for="rm-filter-status">Status</label>
            <select id="rm-filter-status" onchange="lpcRoadmapFilter()">
                <option value="">All</option>
                <option value="todo">To Be Done</option>
                <option value="complete">Complete</option>
                <option value="wontdo">Not Doing</option>
                <option value="deferred">Deferred</option>
            </select>
        </span>
        <span><label for="rm-sort-mode">View</label>
            <select id="rm-sort-mode" onchange="lpcRoadmapFilter()">
                <option value="section">By section (as written)</option>
                <option value="priority">By priority (sell-gated first, quick wins first)</option>
            </select>
        </span>
        <span class="lpc-roadmap-count" id="rm-filter-count"></span>
    </div>
    <table class="lpc-table lpc-roadmap-table" id="rm-priority-table" style="display:none;margin-bottom:8px;">
        <thead><tr>
            <th style="width:22%;">Capability</th>
            <th style="width:14%;">Role(s)</th>
            <th style="width:9%;">Status</th>
            <th style="width:12%;">Launch gate</th>
            <th style="width:9%;">Effort</th>
            <th>What's needed</th>
        </tr></thead>
        <tbody id="rm-priority-tbody"></tbody>
    </table>
    <?php foreach (platform_info_roadmap_data() as $section): ?>
        <h4 class="lpc-roadmap-section" style="margin:22px 0 8px;font-family:'Space Grotesk',sans-serif;color:#1e3a5f;"><?= h($section['title']) ?></h4>
        <table class="lpc-table lpc-roadmap-table" style="margin-bottom:8px;">
            <thead><tr>
                <th style="width:22%;">Capability</th>
                <th style="width:14%;">Role(s)</th>
                <th style="width:9%;">Status</th>
                <th style="width:12%;">Launch gate</th>
                <th style="width:9%;">Effort</th>
                <th>What's needed</th>
            </tr></thead>
            <tbody>
            <?php foreach ($section['rows'] as $r): ?>
                <tr data-gate="<?= h($r['gate'] ?? '') ?>" data-effort="<?= h($r['effort'] ?? '') ?>" data-status="<?= h($r['status']) ?>" data-section="<?= h($section['title']) ?>">
                    <td class="lpc-roadmap-cap"><?= h($r['cap']) ?></td>
                    <td class="lpc-roadmap-roles"><?= h($r['roles']) ?></td>
                    <td>
                        <span class="lpc-roadmap-status lpc-roadmap-status-<?= $r['status'] ?>">
                            <?php
                            $statusLabels = ['complete' => 'Complete', 'wontdo' => 'Not Doing', 'deferred' => 'Deferred'];
                            echo h($statusLabels[$r['status']] ?? 'To Be Done');
                            ?>
                        </span>
                    </td>
                    <td>
                        <?php if (isset($r['gate'])): ?>
                            <span class="lpc-roadmap-gate lpc-roadmap-gate-<?= h($r['gate']) ?>"><?= h($gateLabels[$r['gate']]) ?></span>
                        <?php else: ?>
                            <span class="lpc-roadmap-na">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (isset($r['effort'])): ?>
                            <span class="lpc-roadmap-effort lpc-roadmap-effort-<?= h($r['effort']) ?>"><?= h($effortLabels[$r['effort']]) ?></span>
                        <?php else: ?>
                            <span class="lpc-roadmap-na">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td class="lpc-roadmap-detail"><strong><?= h($r['simple']) ?></strong> <?= h($r['detail']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
    <script>
    function lpcRoadmapFilter() {
        var gate = document.getElementById('rm-filter-gate').value;
        var effort = document.getElementById('rm-filter-effort').value;
        var status = document.getElementById('rm-filter-status').value;
        var sortMode = document.getElementById('rm-sort-mode').value;
        var tables = document.querySelectorAll('.lpc-roadmap-table:not(#rm-priority-table)');
        var shown = 0, total = 0;
        var matchedRows = [];
        tables.forEach(function (table) {
            var visibleRows = 0;
            table.querySelectorAll('tbody tr').forEach(function (row) {
                total++;
                var match = (!gate || row.dataset.gate === gate)
                    && (!effort || row.dataset.effort === effort)
                    && (!status || row.dataset.status === status);
                row.style.display = (sortMode === 'priority') ? 'none' : (match ? '' : 'none');
                if (match) { visibleRows++; shown++; matchedRows.push(row); }
            });
            var heading = table.previousElementSibling;
            var show = (sortMode === 'section') && visibleRows > 0;
            table.style.display = show ? '' : 'none';
            if (heading && heading.classList.contains('lpc-roadmap-section')) {
                heading.style.display = show ? '' : 'none';
            }
        });

        var priorityTable = document.getElementById('rm-priority-table');
        var priorityBody = document.getElementById('rm-priority-tbody');
        if (sortMode === 'priority') {
            // Lower rank = higher priority. No gate/effort set (e.g. a 'complete' row) sorts last.
            var gateRank = { sell: 0, retain: 1, differentiate: 2 };
            var effortRank = { quick: 0, moderate: 1, major: 2 };
            matchedRows.sort(function (a, b) {
                var ga = gateRank.hasOwnProperty(a.dataset.gate) ? gateRank[a.dataset.gate] : 3;
                var gb = gateRank.hasOwnProperty(b.dataset.gate) ? gateRank[b.dataset.gate] : 3;
                if (ga !== gb) return ga - gb;
                var ea = effortRank.hasOwnProperty(a.dataset.effort) ? effortRank[a.dataset.effort] : 3;
                var eb = effortRank.hasOwnProperty(b.dataset.effort) ? effortRank[b.dataset.effort] : 3;
                return ea - eb;
            });
            priorityBody.innerHTML = '';
            matchedRows.forEach(function (row, i) {
                var clone = row.cloneNode(true);
                clone.style.display = '';
                var capCell = clone.querySelector('.lpc-roadmap-cap');
                if (capCell) {
                    var tag = document.createElement('span');
                    tag.className = 'lpc-roadmap-section-tag';
                    tag.textContent = '#' + (i + 1) + ' · ' + (row.dataset.section || '');
                    capCell.insertBefore(tag, capCell.firstChild);
                }
                priorityBody.appendChild(clone);
            });
            priorityTable.style.display = matchedRows.length ? '' : 'none';
        } else {
            priorityTable.style.display = 'none';
        }

        document.getElementById('rm-filter-count').textContent = shown + ' of ' + total + ' rows shown';
    }
    lpcRoadmapFilter();
    </script>
<?php endif; ?>

<?php if ($tab === 'content_workflow'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">The real content lifecycle, start to finish</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Every step needed to take a page from "doesn't exist" to "live and being monitored" &mdash;
        who does it and exactly where in the app, in the order it actually happens. Verified by
        reading <code>client_wizard.php</code>, <code>client.php</code>, <code>page_editor.php</code>,
        <code>client_save.php</code>, and <code>includes/landing_page_clients_approvals.php</code>
        directly (2026-11-21), not carried over from memory. Gaps are interleaved at the point they'd
        actually happen in the flow, each marked <strong>Needs to Be Added</strong> with what it would
        take and who'd do it once built &mdash; so this reads as one real end-to-end flow, not a
        built list and a separate wishlist.
    </p>
    <div class="lpc-roadmap-filters">
        <span><label for="wf-filter-status">Status</label>
            <select id="wf-filter-status" onchange="lpcWorkflowFilter()">
                <option value="">All</option>
                <option value="in_place">In Place</option>
                <option value="needs_adding">Needs to Be Added</option>
            </select>
        </span>
        <span class="lpc-roadmap-count" id="wf-filter-count"></span>
    </div>
    <?php $wfStepN = 0; ?>
    <?php foreach (platform_info_content_workflow_data() as $section): ?>
        <h4 class="lpc-wf-section" style="margin:22px 0 8px;font-family:'Space Grotesk',sans-serif;color:#1e3a5f;"><?= h($section['title']) ?></h4>
        <table class="lpc-table lpc-wf-table" style="margin-bottom:8px;">
            <thead><tr>
                <th style="width:3%;">#</th>
                <th style="width:20%;">Step</th>
                <th style="width:9%;">Status</th>
                <th style="width:30%;">What it is</th>
                <th style="width:17%;">Who does it</th>
                <th>Where in the app</th>
            </tr></thead>
            <tbody>
            <?php foreach ($section['rows'] as $r): $wfStepN++; ?>
                <tr data-status="<?= h($r['status']) ?>">
                    <td class="lpc-wf-step-n"><?= $wfStepN ?></td>
                    <td class="lpc-wf-step"><?= h($r['step']) ?></td>
                    <td>
                        <span class="lpc-roadmap-status lpc-roadmap-status-<?= $r['status'] === 'in_place' ? 'complete' : 'todo' ?>">
                            <?= $r['status'] === 'in_place' ? 'In Place' : 'Needs to Be Added' ?>
                        </span>
                    </td>
                    <td class="lpc-wf-what"><strong><?= h($r['simple']) ?></strong> <?= h($r['what']) ?></td>
                    <td class="lpc-wf-who"><?= h($r['who']) ?></td>
                    <td class="lpc-wf-where"><?= h($r['where']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
    <script>
    function lpcWorkflowFilter() {
        var status = document.getElementById('wf-filter-status').value;
        var tables = document.querySelectorAll('.lpc-wf-table');
        var shown = 0, total = 0;
        tables.forEach(function (table) {
            var visibleRows = 0;
            table.querySelectorAll('tbody tr').forEach(function (row) {
                total++;
                var match = !status || row.dataset.status === status;
                row.style.display = match ? '' : 'none';
                if (match) { visibleRows++; shown++; }
            });
            var heading = table.previousElementSibling;
            var show = visibleRows > 0;
            table.style.display = show ? '' : 'none';
            if (heading && heading.classList.contains('lpc-wf-section')) {
                heading.style.display = show ? '' : 'none';
            }
        });
        document.getElementById('wf-filter-count').textContent = shown + ' of ' + total + ' steps shown';
    }
    lpcWorkflowFilter();
    </script>
<?php endif; ?>

<?php if ($tab === 'content_flow'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">From "niche doesn't exist yet" to live, ranking-ready pages</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Every step needed to create a niche with real research and real keywords, and turn that into
        live pages built to actually rank &mdash; across <strong>both</strong> products. Verified by
        reading <code>docs/landing-page-build-process-V1-20260709.md</code>,
        <code>docs/niche-brief-and-research.md</code>, <code>docs/lpc-vs-site-factory-boundary.md</code>,
        and the real code they describe (2026-11-21), not carried over from memory.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>These are two separate pipelines, not one shared system.</strong> Site Factory (sections
        B-G) is the real keyword-research-driven build for niche-fleet sites. LPC (section H) is a
        lighter per-client content pipeline with no keyword research of its own. They share exactly one
        thing &mdash; the Niche Library (section A) &mdash; and it's a one-time copy-in, not a live link:
        editing the library later does not retroactively change a niche that already pulled from it.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>Four real additions surfaced 2026-11-21</strong> while reviewing this tab for what it'd
        take to build the best possible city&times;service pages for a niche, each tagged with a
        <strong>Priority</strong> (how directly it protects/improves whether pages actually rank) and
        <strong>Effort</strong>, the same two-axis approach used on the Product Roadmap tab &mdash; just
        labeled for this context instead of "sell to an agency," which doesn't apply here.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>A second round of recommendations, same day, from Scott directly asking how to bring
        LPC's keyword/content rigor up toward Site Factory's</strong> &mdash; captured in section J
        below. Deliberately scoped, not a wholesale copy: niche-viability scoring and tier-driven build
        order were discussed and explicitly <strong>not</strong> recommended for LPC, since neither
        solves a real problem LPC has today &mdash; there's no "which cities should we expand into"
        decision in LPC the way there is in Site Factory (a client is already paying, already has a
        defined footprint), and clients are built one at a time, not as a fleet needing build-order
        prioritization. Same reasoning ruled out a separate blog pipeline and AI model-tiering by task
        for LPC &mdash; neither addresses something LPC is actually missing. The five items that
        <strong>did</strong> make the cut are in section J, same Priority/Effort tagging as everything
        else on this tab. Not yet decided to build &mdash; a design discussion, not committed scope.
    </p>
    <?php
    $cfGateLabels   = ['sell' => 'Core to Ranking', 'retain' => 'Quality Improvement', 'differentiate' => 'Nice to Have'];
    $cfEffortLabels = ['quick' => 'Quick', 'moderate' => 'Moderate', 'major' => 'Major'];
    $cfAllSections  = platform_info_content_flow_data();
    $cfGaps = [];
    $cfTotalSteps = 0;
    foreach ($cfAllSections as $section) {
        foreach ($section['rows'] as $r) {
            $cfTotalSteps++;
            if ($r['status'] === 'needs_adding') $cfGaps[] = $r;
        }
    }
    ?>
    <h4 style="margin:22px 0 8px;font-family:'Space Grotesk',sans-serif;color:#1e3a5f;">Where this stands</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        <?= $cfTotalSteps - count($cfGaps) ?> of <?= $cfTotalSteps ?> steps
        are already real and built &mdash; both pipelines work end to end today, from niche research
        through live, ranking-verified pages. The <?= count($cfGaps) ?> gaps below are specifically what
        it'd take to make the pages this produces the <em>best</em> they can be, not what's needed to make
        the pipeline work at all. None of them require major new infrastructure &mdash; the two Core to
        Ranking items both reuse scoring/checking logic that's already real and built elsewhere in the
        pipeline, just not yet applied at this point.
    </p>
    <table class="lpc-table lpc-wf-table" style="margin-bottom:22px;">
        <thead><tr>
            <th style="width:24%;">Gap</th>
            <th style="width:12%;">Priority</th>
            <th style="width:10%;">Effort</th>
            <th>In one line</th>
        </tr></thead>
        <tbody>
        <?php foreach ($cfGaps as $r): ?>
            <tr>
                <td class="lpc-wf-step"><?= h($r['step']) ?></td>
                <td><span class="lpc-roadmap-gate lpc-roadmap-gate-<?= h($r['gate']) ?>"><?= h($cfGateLabels[$r['gate']]) ?></span></td>
                <td><span class="lpc-roadmap-effort lpc-roadmap-effort-<?= h($r['effort']) ?>"><?= h($cfEffortLabels[$r['effort']]) ?></span></td>
                <td class="lpc-wf-what"><?= h($r['simple']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="lpc-roadmap-filters">
        <span><label for="cf-filter-gate">Priority</label>
            <select id="cf-filter-gate" onchange="lpcContentFlowFilter()">
                <option value="">All</option>
                <?php foreach ($cfGateLabels as $k => $label): ?>
                    <option value="<?= h($k) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span><label for="cf-filter-effort">Effort</label>
            <select id="cf-filter-effort" onchange="lpcContentFlowFilter()">
                <option value="">All</option>
                <?php foreach ($cfEffortLabels as $k => $label): ?>
                    <option value="<?= h($k) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span><label for="cf-filter-status">Status</label>
            <select id="cf-filter-status" onchange="lpcContentFlowFilter()">
                <option value="">All</option>
                <option value="in_place">In Place</option>
                <option value="needs_adding">Needs to Be Added</option>
            </select>
        </span>
        <span class="lpc-roadmap-count" id="cf-filter-count"></span>
    </div>
    <?php $cfStepN = 0; ?>
    <?php foreach ($cfAllSections as $section): ?>
        <h4 class="lpc-cf-section" style="margin:22px 0 8px;font-family:'Space Grotesk',sans-serif;color:#1e3a5f;"><?= h($section['title']) ?></h4>
        <table class="lpc-table lpc-wf-table lpc-cf-table" style="margin-bottom:8px;">
            <thead><tr>
                <th style="width:3%;">#</th>
                <th style="width:16%;">Step</th>
                <th style="width:8%;">Status</th>
                <th style="width:11%;">Priority</th>
                <th style="width:8%;">Effort</th>
                <th style="width:27%;">What it is</th>
                <th style="width:14%;">Who does it</th>
                <th>Where in the app</th>
            </tr></thead>
            <tbody>
            <?php foreach ($section['rows'] as $r): $cfStepN++; ?>
                <tr data-status="<?= h($r['status']) ?>" data-gate="<?= h($r['gate'] ?? '') ?>" data-effort="<?= h($r['effort'] ?? '') ?>">
                    <td class="lpc-wf-step-n"><?= $cfStepN ?></td>
                    <td class="lpc-wf-step"><?= h($r['step']) ?></td>
                    <td>
                        <span class="lpc-roadmap-status lpc-roadmap-status-<?= $r['status'] === 'in_place' ? 'complete' : 'todo' ?>">
                            <?= $r['status'] === 'in_place' ? 'In Place' : 'Needs to Be Added' ?>
                        </span>
                    </td>
                    <td>
                        <?php if (isset($r['gate'])): ?>
                            <span class="lpc-roadmap-gate lpc-roadmap-gate-<?= h($r['gate']) ?>"><?= h($cfGateLabels[$r['gate']]) ?></span>
                        <?php else: ?>
                            <span class="lpc-roadmap-na">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (isset($r['effort'])): ?>
                            <span class="lpc-roadmap-effort lpc-roadmap-effort-<?= h($r['effort']) ?>"><?= h($cfEffortLabels[$r['effort']]) ?></span>
                        <?php else: ?>
                            <span class="lpc-roadmap-na">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td class="lpc-wf-what"><strong><?= h($r['simple']) ?></strong> <?= h($r['what']) ?></td>
                    <td class="lpc-wf-who"><?= h($r['who']) ?></td>
                    <td class="lpc-wf-where"><?= h($r['where']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
    <script>
    function lpcContentFlowFilter() {
        var gate = document.getElementById('cf-filter-gate').value;
        var effort = document.getElementById('cf-filter-effort').value;
        var status = document.getElementById('cf-filter-status').value;
        var tables = document.querySelectorAll('.lpc-cf-table');
        var shown = 0, total = 0;
        tables.forEach(function (table) {
            var visibleRows = 0;
            table.querySelectorAll('tbody tr').forEach(function (row) {
                total++;
                var match = (!gate || row.dataset.gate === gate)
                    && (!effort || row.dataset.effort === effort)
                    && (!status || row.dataset.status === status);
                row.style.display = match ? '' : 'none';
                if (match) { visibleRows++; shown++; }
            });
            var heading = table.previousElementSibling;
            var show = visibleRows > 0;
            table.style.display = show ? '' : 'none';
            if (heading && heading.classList.contains('lpc-cf-section')) {
                heading.style.display = show ? '' : 'none';
            }
        });
        document.getElementById('cf-filter-count').textContent = shown + ' of ' + total + ' steps shown';
    }
    lpcContentFlowFilter();
    </script>
<?php endif; ?>

<?php if ($tab === 'client_approval_stage'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Client Approval Stage — design reference, not yet built</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>This is the plan for a feature that doesn't exist yet: letting the actual client approve
        their own pages before they go live.</strong> A closer look at one specific gap from the Content
        Workflow tab (step 16, "Client review / approval") and the Product Roadmap tab (Workflow section,
        gate: <strong>Must-Have to Sell</strong>, effort: <strong>Major</strong>) — how it would actually
        fit into the existing review pipeline, who'd be involved, and exactly where each piece would live
        in the app. This is a design writeup to work from when it's greenlit, not a status page for
        something already shipped &mdash; nothing described below exists in the code yet.
    </p>

    <h4 style="margin-bottom:4px;">Where this fits in the flow today</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <strong>Right now, the client never gets a say before their own pages go live.</strong> Publishing
        a page goes through two stages &mdash; the Platform Admin reviews first
        (<code>pending_platform_review</code>), then the owning agency gives the final sign-off
        (<code>pending_agency_review</code> &rarr; <code>approved</code> &rarr; live), both on
        <code>approvals.php</code> &mdash; unless the Platform Admin has turned this gate off for that
        specific agency (Settings, per-agency, defaults on). Either way, whether the gate ran or not, the
        End Client never participates &mdash; they only ever see a page after it's already live, on their
        own read-only Reporting tab.
    </p>

    <h4 style="margin-bottom:4px;">The proposed design</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>This adds one more checkpoint, right before a page goes live.</strong> A third,
            optional stage &mdash; <code>pending_client_review</code> &mdash; sitting after agency
            approval and before a page actually goes live.</li>
        <li><strong>Agencies get to choose whether their own clients are involved at all.</strong>
            Per-client toggle, off by default — not every agency wants their client in
            the loop; this is a switch the Platform Admin or Agency Admin flips per client, not a rule
            forced on everyone. It stacks on top of whatever that agency's own approval-gate setting is
            (Settings) rather than assuming the platform + agency review above always ran first: if that
            agency's gate is on, client review (when turned on for a client) is a third stage after agency
            review; if the Platform Admin has turned that agency's gate off, client review would be the
            only check left before the page goes live.</li>
        <li><strong>The client never sees anything still being worked on.</strong> The client sees only
            what's waiting on them &mdash; never a draft still being worked on internally, never anything
            mid-edit.</li>
        <li><strong>The client gets exactly two choices: approve it, or send it back with a note.</strong>
            Two actions, same shape as every other stage: <em>Approve</em> (publishes
            immediately) or <em>Request Changes</em> (sends it back with a note, mirroring the existing
            Reject flow &mdash; the page's own content is untouched, just not live, until resubmitted).</li>
    </ul>

    <h4 style="margin-bottom:4px;">New pieces this would need</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Someone needs a simple on/off switch for this, set once per client.</strong> The
            toggle itself &mdash; set once per client by the Platform Admin or Agency Admin.
            Would live on <code>client.php</code>, most likely the Overview tab next to Billing, the same
            place the other per-client settings already live.</li>
        <li><strong>The client needs an actual place to go do their review.</strong> A new End Client
            screen, with its own sidebar tab &mdash; parallel to the
            client's existing Reporting tab, so the client's sidebar would go from one item to two:
            <em>Reporting</em> (what's already there) and <em>Approvals</em> (new), badge-counted the
            same way the Platform Admin/Agency sidebar already badges their own Approvals queue.</li>
        <li><strong>The system needs a safe, locked-down way to record the client's decision.</strong>
            A save handler scoped strictly to that client's own pages &mdash;
            CSRF-protected, restricted to <code>end_client</code> sessions, only able to act on pages
            already sitting at <code>pending_client_review</code> for their own <code>client_id</code>.
            Mirrors <code>approvals_save.php</code>'s existing pattern rather than inventing a new one.</li>
        <li><strong>The system needs a way to mark a page as "waiting on the client" specifically.</strong>
            One new value on the page's own approval_stage field &mdash; today's possible
            values are <code>none / pending_platform_review / pending_agency_review / approved /
            rejected</code>; this adds <code>pending_client_review</code> alongside them.</li>
    </ul>

    <h4 style="margin-bottom:4px;">The one hard constraint</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <strong>This screen can never sound like it was made by AI.</strong> It would be the single most
        client-visible screen in the entire product &mdash; the end
        client's own eyes land here directly, not an agency's. Per the positioning rule already flagged
        on the Product Roadmap tab ("never present as an AI product"), its wording has to stay completely
        clear of "AI," "regenerate," "generate," or "prompt." Just <em>Approve</em> and
        <em>Request Changes</em> &mdash; the two verbs a client already understands from ordinary
        business software, nothing that hints at how the page was actually made.
    </p>

    <h4 style="margin-bottom:4px;">Where this sits in prior planning</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>This isn't a brand-new idea &mdash; it's already written down elsewhere, just explained in
        more depth here.</strong> Same item as the Product Roadmap tab's "Client approve / request-changes step (per-client
        toggle)" row and the Content Workflow tab's step 16 ("Client review / approval") &mdash; this
        page is the detailed design for that one entry, not a new addition to scope.
    </p>
<?php endif; ?>

<?php if ($tab === 'spec_document'):
    $specPath = __DIR__ . '/../docs/PLUSCITIES_FEATURE_SPEC.md';
    $specText = is_file($specPath) ? file_get_contents($specPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">PlusCities consolidated feature spec</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        The full component-by-component specification worked through before any of the rebuild is
        built &mdash; data model, niche library, research &amp; fact cards, writer contract, block
        library, validator, page lifecycle, publishing &amp; plugin sync, roles, billing, white-label,
        and onboarding, plus the phased build order. Source file:
        <code><?= h(str_replace(__DIR__ . '/../', '', $specPath)) ?></code><?php if ($specText !== null): ?>,
        last updated <?= h(date('Y-m-d H:i', filemtime($specPath))) ?><?php endif; ?>.
    </p>
    <?php if ($specText === null): ?>
        <div class="lpc-empty"><h2>Spec file not found</h2>
            <p>Expected it at <code>docs/PLUSCITIES_FEATURE_SPEC.md</code>.</p></div>
    <?php else: ?>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($specText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'claude'):
    $claudeDocs = [
        ['path' => __DIR__ . '/../docs/pluscities-system-reference.md',
         'heading' => 'PlusCities — System Reference (as-built)',
         'intro' => 'As-built ground truth for the current PlusCities system — data model, business logic, functional scope, and user roles/menu capability — verified directly against code, the live DB, and real client files. Written for a fresh Claude session to read first.'],
    ];
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Documents for Claude</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Reference material written specifically so a fresh Claude session can get oriented on PlusCities
        quickly, without re-deriving it from scratch each time. Scott's plan: this tab also gets a set of
        long, real use-case walkthroughs (verifying the claims below against the live system) once those
        are written.
    </p>
    <?php foreach ($claudeDocs as $doc):
        $docText = is_file($doc['path']) ? file_get_contents($doc['path']) : null;
    ?>
        <h4 style="color:#1e3a5f;margin:28px 0 4px;"><?= h($doc['heading']) ?></h4>
        <p style="font-size:.88rem;line-height:1.7;">
            <?= h($doc['intro']) ?> Source file:
            <code><?= h(str_replace(__DIR__ . '/../', '', $doc['path'])) ?></code><?php if ($docText !== null): ?>,
            last updated <?= h(date('Y-m-d H:i', filemtime($doc['path']))) ?><?php endif; ?>.
        </p>
        <?php if ($docText === null): ?>
            <div class="lpc-empty"><h2>File not found</h2>
                <p>Expected it at <code><?= h(str_replace(__DIR__ . '/../', '', $doc['path'])) ?></code>.</p></div>
        <?php else: ?>
            <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                        padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                        font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                        max-height:none;color:#1C2B45;"><?= h($docText) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($tab === 'use_cases'):
    $useCaseDocs = [
        ['path' => __DIR__ . '/../docs/pluscities-use-case-tests.md',
         'heading' => 'PlusCities — Use Case Test Suite',
         'intro' => 'Long, real walkthroughs run against the live system to verify the system reference doc\'s claims, not just read them.'],
        ['path' => __DIR__ . '/../docs/pluscities-test-coverage-audit.md',
         'heading' => 'PlusCities — Test Coverage Audit',
         'intro' => 'What percentage of the real system UC1-8 actually exercise, mapped capability by capability — and which use cases to run next to close the biggest gaps.'],
    ];
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Use Case Test Suite</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Same idea as the Claude tab, one step further: instead of describing what the system should do,
        each use case is a real end-to-end run through the live admin, with the actual outcome recorded.
    </p>
    <?php foreach ($useCaseDocs as $doc):
        $docText = is_file($doc['path']) ? file_get_contents($doc['path']) : null;
    ?>
        <h4 style="color:#1e3a5f;margin:28px 0 4px;"><?= h($doc['heading']) ?></h4>
        <p style="font-size:.88rem;line-height:1.7;">
            <?= h($doc['intro']) ?> Source file:
            <code><?= h(str_replace(__DIR__ . '/../', '', $doc['path'])) ?></code><?php if ($docText !== null): ?>,
            last updated <?= h(date('Y-m-d H:i', filemtime($doc['path']))) ?><?php endif; ?>.
        </p>
        <?php if ($docText === null): ?>
            <div class="lpc-empty"><h2>Not written yet</h2>
                <p>Expected at <code><?= h(str_replace(__DIR__ . '/../', '', $doc['path'])) ?></code> once the use cases are scoped and run.</p></div>
        <?php else: ?>
            <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                        padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                        font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                        max-height:none;color:#1C2B45;"><?= h($docText) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($tab === 'flow_diagrams'):
    $flowPath = __DIR__ . '/../docs/pluscities-flow-diagrams.md';
    $flowText = is_file($flowPath) ? file_get_contents($flowPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Flow Diagrams</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Two complementary views of the niche library → niche → city → page → block pipeline: a
        component-architecture diagram (what each layer contains) and a step-by-step flow diagram (what
        happens, in order, when a real page gets built), plus a worked example tracing one real client
        through both. Every box names the real file/function it corresponds to.
    </p>
    <?php if ($flowText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-flow-diagrams.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-flow-diagrams.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($flowPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($flowText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'users'):
    $usersPath = __DIR__ . '/../docs/pluscities-users.md';
    $usersText = is_file($usersPath) ? file_get_contents($usersPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Users</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Every real user type in PlusCities today, what each one can actually do (verified against the
        real role gates, not the original design spec), and a diagram of how they relate — including
        impersonation, the one mechanism that connects all of them.
    </p>
    <?php if ($usersText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-users.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-users.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($usersPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($usersText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'family_niche_blocks'):
    $fnbPath = __DIR__ . '/../docs/pluscities-family-niche-blocks.md';
    $fnbText = is_file($fnbPath) ? file_get_contents($fnbPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Family to Niche Blocks</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        How the 4 fixed families and the niches inside them actually decide what's on a page — the
        4 layers (spine, always-on, pickable pool, furniture), the real current data for every family,
        and exactly where that decision stops being the Niche Library's job and starts being a
        client's (it never does — a client only ever picks from a pool the Niche Library already
        defined).
    </p>
    <?php if ($fnbText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-family-niche-blocks.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-family-niche-blocks.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($fnbPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($fnbText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'niche_to_family'):
    // Variable names deliberately distinct from the 'roadmap' tab's own
    // $r/$section vars above (platform_info_roadmap_data()) even though the
    // backing file is historically named pluscities-niche-roadmap.md — that
    // filename is shared by reference across 5 other docs (see its own
    // cross-references), so it's left as-is; only the risk of a future
    // reader conflating this with the Product Roadmap tab is fixed here.
    $n2fPath = __DIR__ . '/../docs/pluscities-niche-roadmap.md';
    $n2fText = is_file($n2fPath) ? file_get_contents($n2fPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Niche to Family</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        The locked ~50-niche buildout list (2026-11-26) — ranked by real agency purchase-demand, not
        build convenience — mapped to the 4 families on the Family to Niche Blocks tab, with an explicit
        build-first order. 8 are already real (<code>hvac</code>, <code>water-damage-restoration</code>,
        <code>foundation-repair</code>, <code>septic-services</code>, <code>dental-practice</code>,
        <code>med-spa</code>, <code>lawyer</code>, <code>insurance-agency</code>); the rest are planning
        only, not yet authored as real <code>niche_blueprints/*.json</code> files.
    </p>
    <?php if ($n2fText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-niche-roadmap.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-niche-roadmap.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($n2fPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($n2fText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'family_default_blocks'):
    $fdbPath = __DIR__ . '/../docs/pluscities-family-default-blocks.md';
    $fdbText = is_file($fdbPath) ? file_get_contents($fdbPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Family to Default Blocks</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        A per-family "happy-path" default block selection — smaller than the full pickable pool,
        ranked by real value, swappable the same way any pick always has been. Shipped and live in
        code since 2026-11-26 (the doc's own "FINAL DECISION" section) — this is the real behavior
        every new page inherits, not a design-only reference. Edited on <strong>Block Library</strong>
        since 2026-12-05 (Block Library redesign step 5), not the Niche Library family form the doc
        describes — the data model is unchanged, only which screen edits it moved. The old per-service
        <code>drivers[]</code> override this doc used to describe (<code>lawyer</code>,
        <code>insurance-agency</code>, <code>foundation-repair</code>) was retired the same day — see
        the Niche to Page Architecture tab for the full writeup.
    </p>
    <?php if ($fdbText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-family-default-blocks.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-family-default-blocks.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($fdbPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($fdbText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'building_niche_blueprint'):
    $bnbPath = __DIR__ . '/../docs/pluscities-building-a-niche-blueprint.md';
    $bnbText = is_file($bnbPath) ? file_get_contents($bnbPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Building a Niche Blueprint</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        What a niche blueprint actually is, field by field, how it's built, and how it fits into the
        Niche Library → client → page chain — originally written using the "Lawyer" niche as a
        worked example while it was still only planned, since legal surfaces real judgment calls a
        home-trades niche never did. Lawyer is now a real, built, live niche — it adopted
        <code>drivers[]</code> for <code>real-estate-law</code>/<code>bankruptcy</code> 2026-12-01,
        a mechanism retired 2026-12-05 (see the Niche to Page Architecture tab), and shipped 30 of 30
        pages live on <code>demo-lawyer.q111.xyz</code> — the worked example below now doubles as a
        real case study, not just a hypothetical. The doc's own 2026-12-05 update note at the top has
        the full current-state breakdown (what to actually do differently building a niche today).
        2026-12-25: <code>dental-practice</code> is the newest real case study — taken from a 2-service
        unvalidated shell to 9 real services with a first real client, and the step that surfaced a
        real Build Checklist bug (per-service photos written through the current
        <code>photos.hero</code> shape weren't recognized by a checklist still reading the legacy
        singular field) plus a new in-panel <strong>Generate AI Photo</strong> button for step 1b —
        see the doc's own 2026-12-25 update note.
    </p>
    <?php if ($bnbText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-building-a-niche-blueprint.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-building-a-niche-blueprint.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($bnbPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($bnbText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'niche_maintenance_review_response'):
    $nmrPath = __DIR__ . '/../docs/pluscities-niche-maintenance-and-review-response.md';
    $nmrText = is_file($nmrPath) ? file_get_contents($nmrPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Niche Maintenance & Review Response</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        The other half of the niche lifecycle, companion to the Building a Niche Blueprint tab —
        that doc covers authoring a niche from scratch; this one covers what to do once it's already
        built and has real clients. Two repeatable processes: bringing an existing niche's editorial
        content up to the platform's reference standard (<code>septic-services</code>, diffed
        directly against rather than a spec), and the step-by-step loop for responding to an
        external SEO/content review — verify every claim yourself first, triage platform-wide bugs
        from page-specific content before fixing anything, and push the result live. Also keeps a
        running list of recurring bug classes found doing this across <code>septic-services</code>,
        <code>water-damage-restoration</code>, and <code>foundation-repair</code> — citation
        attribution mismatches, referral-model overclaiming (two separate code paths, not one),
        phone-number reformatting, the <code>climate_data</code> dataset-vs-research-topic
        distinction, mobile image sizing, and the SERP tooling's own gaps. Written 2026-12-27.
    </p>
    <?php if ($nmrText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-niche-maintenance-and-review-response.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-niche-maintenance-and-review-response.md</code>, last
            updated <?= h(date('Y-m-d H:i', filemtime($nmrPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($nmrText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'niche_to_page_architecture'):
    $ntpaPath = __DIR__ . '/../docs/pluscities-niche-to-page-architecture.md';
    $ntpaText = is_file($ntpaPath) ? file_get_contents($ntpaPath) : null;
    ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Niche to Page Architecture</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>Retired 2026-12-05</strong> — the driver-authoritative model this doc describes (a
        service's local-fact <code>drivers[]</code> list deciding which city blocks and charts
        appear) was deleted outright, not disabled, as step 4 of the Block Library redesign. Per-
        service block control is now Block Library's Service Overrides (a plain flip-off checkbox);
        which chart(s) a page shows is now unconditional — every registered visual renders whenever
        its anchor block is on, full stop, no per-service resolution step left to run. The doc below
        is kept as historical record of the mechanism as it existed 2026-11-29 through 2026-12-05
        (built for <code>foundation-repair</code> first, adopted by <code>lawyer</code>/
        <code>insurance-agency</code> for 1 service each on 2026-12-01) — its own 2026-12-05 update
        note at the top has the full current-vs-historical breakdown. See
        <code>docs/pluscities-block-library-redesign.md</code> for what replaced it.
    </p>
    <?php if ($ntpaText === null): ?>
        <div class="lpc-empty"><h2>File not found</h2>
            <p>Expected it at <code>docs/pluscities-niche-to-page-architecture.md</code>.</p></div>
    <?php else: ?>
        <p style="font-size:.88rem;line-height:1.7;">
            Source file: <code>docs/pluscities-niche-to-page-architecture.md</code>, last updated
            <?= h(date('Y-m-d H:i', filemtime($ntpaPath))) ?>.
        </p>
        <div style="background:#fff;border:1px solid var(--pc-line, #e2e8f2);border-radius:14px;
                    padding:24px 28px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;
                    font-size:.82rem;line-height:1.6;white-space:pre-wrap;word-wrap:break-word;
                    max-height:none;color:#1C2B45;"><?= h($ntpaText) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'research'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Research — real-world facts behind a page, now with a button (2026-11-30)</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>A "fact card" is one claim, one real citation, scoped to a city, shared across every
        client/page touching that city</strong> &mdash; "research once, reuse everywhere," never
        per-client, never re-done just because a different client's page also needs a permits fact for
        the same city. Until today, the mechanism that produces one (<code>pluscities_research_run()</code>,
        includes/pluscities_research.php) was real code with <strong>zero callers anywhere in the live
        codebase</strong> &mdash; the old LPC <code>client.php</code>'s "Research Selected" button this
        was modeled on was deleted in the Stage 3 retirement (2026-11-23), and nothing replaced it. This
        session built that replacement: an explicit "Research selected cities" button on
        <code>admin/pluscities_pages.php</code>.
    </p>

    <h4 style="margin-bottom:4px;">What it does, by default</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Pick one or more cities, click Research: for each city, every catalog topic without an already-
        active fact card gets auto-discovered and cited &mdash; no source URL to find or paste by hand.
        A topic that's already researched is skipped (not re-spent) unless "force re-research" is
        checked, in which case a successful new find deactivates the old card with reason
        <code>superseded</code> instead of leaving two active cards for the same city+topic.
    </p>

    <h4 style="margin-bottom:4px;">The research catalog &mdash; 6 of 14 real topics</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 6px;">
        <code>pluscities_research_catalog()</code> defines a search-query template + claim hint per
        topic. Today it covers exactly 6:
    </p>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><code>permits</code> &mdash; building permit requirements</li>
        <li><code>hoa</code> &mdash; homeowners association rules</li>
        <li><code>seasons</code> &mdash; seasonal weather patterns</li>
        <li><code>hazards</code> &mdash; natural hazards (flood/wildfire/storm)</li>
        <li><code>neighborhoods</code> &mdash; named neighborhoods/districts</li>
        <li><code>utilities</code> &mdash; water/electric/other utility providers</li>
    </ul>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <strong>Open gap, not yet decided:</strong> <code>PLUSCITIES_TOPIC_EXPIRY_MONTHS</code> (the
        expiry-window table) names 14 topics total &mdash; the 6 above plus <code>climate_data</code>,
        <code>authority</code>, <code>problems</code>, <code>cost-drivers</code>, <code>options</code>,
        <code>maintenance</code>, <code>urgent-steps</code>, <code>niche-table</code>. The other 8 have
        no catalog entry and therefore no auto-discovery path at all. This matters concretely for the
        <code>cited_expert_guidance</code> block &mdash; its entire reason to exist is "advice attributed
        to a real, citable expert source," and its topic (<code>authority</code>) isn't in the catalog,
        so today it has zero citation capability. Whether/which of the remaining 8 to add is still open.
    </p>

    <h4 style="margin-bottom:4px;">How a source is actually found</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Restored, not reinvented: <code>infra_serp_find_sources()</code> /
        <code>infra_serp_resolve_redirect()</code> / <code>infra_serp_official_domain_score()</code>
        (<code>admin/infra/lib/serp.php</code>) are the exact SERP-based source-finder built 2026-11-29
        (commit <code>1602bc8f</code>) and then fully reverted the same day (<code>c0802bb7</code>) after
        real production testing showed it averaging ~85 sec/page &mdash; that version called this finder
        automatically during page <em>creation</em> whenever a driver's fact was missing, tying page-build
        speed to whatever Google happened to have indexed for a small city right now. The finder/scoring
        logic itself was never the problem; where it was wired in was. This time it's wired to the
        explicit Research button only, <strong>never</strong> to page creation or any build path &mdash;
        that distinction is the entire reason it was safe to restore.
    </p>

    <h4 style="margin-bottom:4px;">Runs as a real background job, with its own banners</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Several cities &times; several topics means several real SERP+fetch+AI calls in sequence &mdash;
        genuinely tens of seconds per city, so this is a detached job, same mechanism as the page-build
        wizard (<code>ms_launch_job_now()</code>/<code>ms_with_launch_lock()</code>, reused as-is):
        <code>includes/pluscities_research_cli.php</code> (new CLI worker, mirrors
        <code>pluscities_bulk_pages_cli.php</code>), <code>pluscities_research_launch()</code> /
        <code>pluscities_research_job_status()</code> / <code>pluscities_active_research_run()</code> /
        <code>pluscities_active_research_runs_for_agency()</code> (new, mirror the page-build equivalents
        in <code>includes/pluscities_lifecycle.php</code>), a new progress screen
        (<code>admin/pluscities_research_progress.php</code>) and poller
        (<code>admin/pluscities_research_status.php</code>), and new "Researching cities in
        background&hellip;" banners on both Client Overview and Agency Overview, the same shape as the
        existing "Building pages&hellip;" banners. Research itself is city-scoped, not client-owned, but
        the job/lock/banner mechanism needs an owner &mdash; each run is attributed to whichever client's
        Pages tab launched it, which is also why Research (like Add Page) can only be launched from
        inside a specific client's Pages tab, never from a page-less context.
    </p>

    <h4 style="margin-bottom:4px;">Manual override, for when auto-discovery picks a bad source</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        New save handler <code>admin/pluscities_research_save.php</code> defaults to "auto" mode (pick
        cities, click Research, it does everything). A collapsed "Advanced" section exposes "manual"
        mode &mdash; one topic, one hand-supplied source URL, one claim hint, applied to every selected
        city &mdash; the old 4-field manual form's shape, kept as a narrow escape hatch rather than the
        only option.
    </p>

    <h4 style="margin-bottom:4px;">A real content-quality finding, and how it was verified</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Running research for <code>keller-tx</code>/<code>permits</code> found and cited a real source in
        the FAQ block &mdash; but the actual claim extracted was a real, right-city, but
        <strong>irrelevant</strong> permit sub-category ("construction permits for electronic access
        control systems"), producing a stilted FAQ answer. Confirmed via a direct SQL query against the
        <code>fact_cards</code> and <code>blocks</code> tables &mdash; not a browser click-through. Fixed
        by tightening <code>pluscities_research_run()</code>'s extraction prompt with an explicit
        relevance rule: a real, right-city claim isn't enough on its own &mdash; it must also be
        generally representative of the broad topic, not a narrow edge case. Re-verified afterward
        <strong>via a real CLI call</strong>
        (<code>sudo -u www-data php -r '...pluscities_research_city_topic("keller-tx","permits",true)...'</code>)
        that the tightened prompt correctly rejects bad candidates: that run found zero replacement &mdash;
        one candidate too narrow (a specific city-council-meeting document, correctly rejected by the new
        relevance rule) and one too generic (a statewide permit resource page, correctly rejected by the
        pre-existing place-check). The old bad card is still active, since supersede only fires on
        success &mdash; this specific city/topic still needs a real source found by hand or a later
        auto-run getting lucky.
    </p>

    <h4 style="margin-bottom:4px;">A real concurrency bug this mechanism triggered — found and fixed, 2026-12-01</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Launching a Research job concurrently with the bulk page-build job against the same client
        crashed the build with an uncaught <code>PDOException: SQLSTATE[HY000]: General error: 5
        database is locked</code> inside <code>pluscities_regenerate_block()</code> — neither
        <code>includes/pluscities_bulk_pages_cli.php</code> nor this tab's own
        <code>includes/pluscities_research_cli.php</code> caught exceptions around their per-item
        work, so one collision killed the <strong>whole batch</strong> with zero result recorded,
        leaving one real page with 3 silently empty blocks (<code>{}</code>). Root-caused with a
        controlled reproduction before touching any code (one process held <code>BEGIN IMMEDIATE</code>
        for 8 seconds while a second tried to write — confirmed the existing <code>busy_timeout=5000</code>,
        <code>admin/infra/lib/pluscities_db.php</code>, was genuinely working, just too short a window
        for real multi-process contention). Fixed two ways: <code>busy_timeout</code> bumped
        5000&rarr;15000, and the per-item work in both CLI workers wrapped in try/catch so a thrown
        exception now fails only that one city/service combo (a clear error message, same shape as an
        ordinary <code>['ok'=>false]</code> result) instead of killing the entire job silently.
        Verified against an 18-second lock hold &mdash; exceeding even the new 15s timeout &mdash;
        on a disposable test combo on client <code>test7</code>: the job now completes cleanly as
        <code>state: "failed"</code> with a precise per-item error instead of crashing to
        <code>state: "stale"</code> with silent data corruption. Confirmed in production afterward on a
        real build run without a concurrent job (16 new real med-spa pages) that none of the empty-block
        symptoms recurred. See the Roadmap tab's 2026-12-01 entry for the full session this bug surfaced
        during.
    </p>

    <h4 style="margin-bottom:4px;">A real scoping gap, found running this for real on a medical-wellness niche, 2026-12-25</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Ran "Research selected cities" for real against <code>apex-dental-institute</code> (9
        Raleigh-Durham Triangle cities, <code>dental-practice</code> niche). Result: 2 of 9 cities
        (<code>garner-nc</code>, <code>holly-springs-nc</code>) got <strong>zero</strong> topics
        researched at all, and every other city still failed on most of <code>permits</code>/
        <code>hoa</code>/<code>seasons</code>/<code>hazards</code>/<code>utilities</code> &mdash; the
        same handful of the catalog's 6 topics, regardless of city. Root cause isn't a bug in this
        mechanism itself: auto-discovery researches the <strong>full 6-topic catalog for every city,
        regardless of niche</strong>, but <code>medical-wellness</code>'s own resolved city-block pool
        (<code>docs/pluscities-system-reference.md</code> &sect;2.3a) is just
        <code>housing_stock</code>/<code>reviews_from_city</code> (pickable) plus
        <code>neighborhoods</code> (always-on) &mdash; <strong>none</strong> of
        <code>permits</code>/<code>hoa</code>/<code>seasons</code>/<code>hazards</code>/
        <code>utilities</code> can ever back a real block on a <code>dental-practice</code> page. Every
        failed (and even every successful) research call against those 5 topics for this niche is
        spend with no possible payoff &mdash; not wrong, just scoped too wide. Not fixed this session
        (flagged, not silently worked around): the real fix is scoping auto-research to a niche's own
        resolved <code>city_blocks</code>, not the universal catalog, the same way
        <code>custom_research_fields</code> already works per-niche for everything outside the catalog.
    </p>

    <h4 style="margin-bottom:4px;">Honest status: nothing here has been through a real browser yet</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        Everything above is verified by <code>php -l</code>, direct CLI function calls as
        <code>www-data</code>, and direct DB queries against real rows &mdash; genuinely real evidence,
        but not the same thing as clicking the actual button in a browser, watching the progress screen
        update, and confirming the banners render. That click-through hasn't happened yet. Treat this
        tab as "built and code/DB-verified," not "walked through live," until someone actually does that
        and a Use Case entry says so.
    </p>
<?php endif; ?>

<?php if ($tab === 'plugin'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">The PlusCities Delivery Plugin</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        <code>wp-plugin/pluscities-delivery/pluscities-delivery.php</code> &mdash; a single-file
        WordPress plugin, currently <strong>v0.3.2</strong>. It is the only thing standing between
        a client's generated pages (built and stored entirely on this platform) and that client's
        own WordPress site. Deliberately a NEW plugin, not a patch to the old "Landing Page Client"
        plugin (deactivated, left installed, Stage 3 retirement 2026-11-23) &mdash; see
        <code>docs/PLUSCITIES_FEATURE_SPEC.md</code> Section 9, "thin plugin, server renders."
    </p>

    <h4 style="margin-bottom:4px;">Objective: thin client, not a renderer</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The plugin does <strong>no rendering of its own</strong>. Every page's HTML, head tags
        (title/meta/canonical), inline style, and JSON-LD schema arrive already fully assembled
        from this platform's server (<code>admin/pluscities_sync.php</code>). The plugin's entire
        job is fetch &rarr; cache &rarr; place: pull the bundle down, cache it, and drop it inside
        the site's own active theme (<code>get_header()</code> / <code>get_footer()</code> either
        side of the content). This keeps every client site's look-and-feel fully theirs (whatever
        WordPress theme they already run) while every byte of actual page content, SEO data, and
        business logic stays centralized and server-owned &mdash; a client never has page content
        that only exists on their own site, and a platform-wide content/SEO change never requires
        touching installed code on a single WordPress site.
    </p>

    <h4 style="margin-bottom:4px;">How a request is routed</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        On <code>init</code>, the plugin registers one <strong>catch-all</strong> rewrite rule per
        client &mdash; <code>^{base}/(.+)/?$</code> &rarr; <code>pluscities_slug</code> &mdash;
        not a fixed two-segment city/service pattern, since a client's slug pattern (set
        server-side) can produce either a flat single segment
        (<code>botox-corpus-christi-tx</code>) or a nested path of any depth
        (<code>lufkin-tx/bankruptcy</code>). The captured string is looked up directly against
        whatever's cached under that exact URL, never split into city/service pieces by the
        plugin itself. A second rule, the bare base path, routes to the hub/listing page
        (<code>pluscities_hub</code>) &mdash; its HTML (whether the built-in flat/Location-grouped
        render or a fully agency-authored Custom Layout, see the Service Area Page tab) is assembled
        entirely server-side; this plugin just places whatever comes back, same as any other page,
        including any third-party assets (e.g. a map library) the agency's own Custom Layout chose
        to include &mdash; that's the agency's HTML doing it, not a capability this plugin itself
        has. A third route exists for a client with "Service pages
        live under <code>/{base}/</code>" turned off (<code>prefix_service_pages=false</code>,
        set on the admin's Service Area tab) &mdash; since no rewrite rule can safely claim an
        arbitrary root-level slug without risking every real page/post on the site, this one only
        ever engages on a genuine WordPress 404, checking as a fallback whether the unmatched
        path happens to be a known PlusCities URL before letting WordPress's real 404 stand.
    </p>

    <h4 style="margin-bottom:4px;">The caching model</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Two separate pieces of WordPress state back every servable page:
    </p>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li>A <strong>persistent option</strong>, <code>pluscities_page_url_{md5(url)}</code>
            &rarr; <code>page_id</code> &mdash; "this URL belongs to this page." Written once and
            never expires on its own.</li>
        <li>A <strong>transient</strong>, <code>pluscities_page_{page_id}</code> &mdash; the
            actual rendered bundle (HTML/head/schema) for that page. This is the one that can
            expire (see the bug below).</li>
    </ul>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Content is pulled via <code>pluscities_delivery_sync_if_needed()</code>, triggered at
        request time (on every <code>template_redirect</code> for a PlusCities URL, and on every
        <code>wp_footer</code> for the footer pill &mdash; see below) rather than on a WP-cron
        schedule; a documented Phase-1 simplification, not the final design. It calls this
        client's manifest endpoint (<code>?action=manifest&amp;site_rev=...</code>), and only
        pulls new page content when the returned <code>site_rev</code> has advanced past the
        last one this install has seen &mdash; <code>site_rev</code> bumps on literally any admin
        edit to that client (business info, page content, styling, hub settings, page delete,
        etc.), so an actively-edited client's site refreshes itself promptly and automatically.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <strong>Cancellation</strong> is a separate, dedicated mechanism, not tied to the content
        cache at all: every request for a PlusCities URL checks
        <code>pluscities_cancelled_redirect</code> (an option kept current by the same manifest
        check-in) and 301s the whole site immediately if set &mdash; so a cancelled-past-grace
        client's pages actually stop being reachable on the very next request, regardless of
        whatever is still sitting in any content cache.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The <strong>footer pill</strong> (<code>pluscities_delivery_render_pill()</code>, fixed
        bottom-right, "All Service Areas" by default) is the one piece of the retired LPC plugin's
        design carried forward &mdash; fixed positioning rather than an in-flow
        <code>wp_footer()</code> link, after two failed in-flow attempts landed buried under a
        theme's own fixed-position elements. It also calls <code>sync_if_needed()</code>, since
        it's the only hook that fires on pages neither PlusCities route ever touches (a theme's
        own homepage, blog, etc.) &mdash; without it, the pill's enabled/text options and
        cancellation state would only ever update when a visitor happened to land on a
        PlusCities page first.
    </p>

    <h4 style="margin-bottom:4px;">Use cases &mdash; what actually happens, end to end</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The architecture above in the shape of concrete scenarios &mdash; what a real visitor,
        admin action, or billing event actually triggers, request by request.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>1. A visitor loads an
        already-cached service page</strong> (the common case &mdash; most traffic, most of the
        time).</p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <code>template_redirect</code> fires &rarr; <code>sync_if_needed()</code> checks the
        manifest (one small HTTP call to the platform, every request) &rarr; <code>site_rev</code>
        hasn't moved, so it returns immediately without touching page content &rarr; the URL's
        <code>page_id</code> option and its content transient are both already there &rarr; the
        cached bundle renders inside the theme. One lightweight manifest call per request; zero
        full content re-fetches unless something actually changed.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>2. An admin edits that
        client's content</strong> (business info, a page's copy, hub settings, styling &mdash;
        anything).</p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The save handler bumps <code>site_rev</code> by 1 as part of the same write. The very next
        request to that client's site &mdash; from anyone, not a special "admin preview" path
        &mdash; has its manifest call report the new, higher <code>site_rev</code>; the plugin
        re-fetches every live page listed in <code>changed_pages</code> (the full current set, not
        a true diff) and updates <code>pluscities_site_rev_seen</code>. No cache-clearing step, no
        waiting on a schedule &mdash; the first real visitor after an edit is the one who triggers
        the refresh.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>3. A page's cached content
        goes missing with nobody editing anything</strong> (today's bug, now closed by the
        self-heal added in v0.3.2).</p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <code>site_rev</code> hasn't moved, so the bulk sync path never runs &mdash; but the
        specific route handling this request now checks: is there a known <code>page_id</code> for
        this URL with no cached content behind it? If so, it fetches just that one page, live,
        right now, caches it, and serves it &mdash; the visitor never sees a 404. Before v0.3.2
        this same situation (content transient expired, nothing to re-trigger it) served a false
        404 for a page that was genuinely still live.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>4. A client's subscription
        gets cancelled</strong> (the use case specifically worth tracing through, since it's the
        one case where "stop showing this" has to actually be reliable).</p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The platform marks the client cancelled (grace period handling lives server-side, outside
        this plugin). From that point on, <strong>every single manifest response</strong> this
        client's site receives &mdash; not just the next one after a change &mdash; reports
        <code>cancelled: true</code> plus a <code>redirect_to</code> URL. The plugin checks this
        on every request, deliberately <em>before</em> the <code>site_rev</code> "did anything
        change" gate, since a cancelled client's status has to take effect on every check-in, not
        just the next time content happens to change. Once set, <code>pluscities_cancelled_redirect</code>
        is read at the very top of both PlusCities routes (before any URL lookup even happens) and
        301s the entire site to that URL &mdash; the hub page, every service page, everything.
        Belt-and-suspenders: the same sync pass also wipes every cached page (an empty
        <code>live_page_ids</code> reconciles away every cached URL/content pair), so even if the
        redirect check were somehow bypassed, there's nothing left to serve anyway.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>5. A cancelled client's
        subscription is reactivated.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The next manifest response reports <code>cancelled</code> absent/false &rarr; the plugin
        deletes <code>pluscities_cancelled_redirect</code> &rarr; the site stops redirecting on the
        very next request. Content itself comes back the normal way (use case 2 above) once
        <code>site_rev</code> reflects whatever's live.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>6. A page is unpublished or
        deleted, or its slug is renamed.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Both bump <code>site_rev</code>, so the next sync's reconciliation step runs: any cached
        <code>pluscities_page_url_*</code> option whose URL hash isn't in the current valid set
        gets deleted outright. For an unpublish/delete, the page's content transient is dropped too
        (the <code>page_id</code> itself is gone from <code>live_page_ids</code>). For a rename,
        only the stale option is dropped &mdash; the transient survives under the
        <code>page_id</code>, since that's still correct content for whatever URL <em>is</em>
        current. Deliberately <strong>no redirect</strong> from an old slug to a new one: the old
        URL just starts 404ing, by design (confirmed in a 2026-11-27 fix after the opposite bug
        &mdash; a renamed page's old URL kept serving its content forever, because the original
        reconciliation check only asked "is this page_id still live," never "is this URL still
        that page's current one").
    </p>

    <h4 style="margin-bottom:4px;">The bug found and fixed, 2026-12-05</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Surfaced by Scott reporting a 404'd city/service page on a demo site. Investigation
        (reading the plugin and <code>admin/pluscities_sync.php</code> directly, then confirmed
        live via <code>curl</code> against all 4 demo sites) found it was systemic: every single
        city/service page on <strong>every</strong> demo client 404'd, across both URL styles
        (flat and nested), while the hub/listing page and every ordinary page (homepage, about,
        contact) stayed at 200 on all of them. A competing theory &mdash; that WordPress's
        rewrite rules had simply never been flushed on these installs &mdash; was ruled out,
        since that would have broken the hub route too (registered by the exact same mechanism),
        and it hadn't.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <strong>Root cause:</strong> the page-content transient carried a finite expiry &mdash;
        the platform setting <code>plugin_cache_ttl_hours</code> (<code>admin/settings.php</code>,
        default 24h), sent on every manifest as <code>cache_ttl_seconds</code>. The persistent
        url&rarr;page_id option never expires, but the content transient behind it did &mdash;
        and nothing re-fetches that content until <code>site_rev</code> advances, which only
        happens on an admin edit. Any client left untouched in the admin for longer than the TTL
        &mdash; exactly what a "demo" site that isn't actively being worked on looks like &mdash;
        had every page's content silently time out with nothing to refill it. The hub page never
        showed the symptom because its own transient was already cached with TTL 0 (forever),
        a deliberate earlier fix (v0.3.1, 2026-11-25: "hub cache now clears on a disabled/failed
        fetch instead of serving a stale copy forever") that never got applied to individual
        page content.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The TTL's original intent was a cancellation backstop &mdash; "a finite expiry is what
        actually lets a cancelled client's content stop being servable even if this specific
        check-in is somehow missed." But cancellation already has its own dedicated,
        always-checked mechanism (the redirect described above, checked on <em>every</em>
        request independent of any cache) &mdash; so the TTL was never actually load-bearing for
        that job. It was simply the wrong tool serving two different concerns (fast/resilient
        content delivery vs. timely cancellation enforcement) with one timer, and the demo sites
        were the first clients to sit idle long enough to land on the wrong side of it.
    </p>

    <h4 style="margin-bottom:4px;">The fix &mdash; v0.3.1 &rarr; v0.3.2</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li>Page content now caches <strong>forever</strong> (TTL 0), the same way the hub page
            already did &mdash; replaced only when the real content actually changes (a
            <code>site_rev</code> advance), never on a clock.</li>
        <li>A new shared helper, <code>pluscities_delivery_fetch_page($pageId)</code>, fetches +
            caches one page by its known <code>page_id</code>; both the bulk sync loop and the
            two request-time routes now call it.</li>
        <li><strong>Cache-miss self-heal:</strong> if a URL's <code>page_id</code> is known but
            its content transient is missing for any other reason (e.g. an object-cache
            eviction), the route fetches that one page live, on the spot, instead of falling
            straight to a 404.</li>
        <li>Cancellation enforcement is untouched &mdash; it never depended on this cache in the
            first place.</li>
    </ul>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Version history, as carried in the plugin's own docblock: <strong>0.1.0</strong> "Phase 1"
        &mdash; initial fetch/cache/place implementation. <strong>0.3.0</strong> (2026-11-24) &mdash;
        plugin reports its own version, active theme, and active SEO plugin on every manifest
        check-in, so the Platform Admin can see which clients are running an outdated plugin.
        <strong>0.3.1</strong> (2026-11-25) &mdash; hub cache clears on a disabled/failed fetch
        instead of serving a stale copy forever. <strong>0.3.2</strong> (2026-12-05, today) &mdash;
        this fix. (The docblock's own history has a gap between 0.1.0 and 0.3.0 &mdash;
        the cancellation-redirect feature and the base-path rewrite-rule rename fix both landed
        in that window per inline code comments, 2026-11-24 and 2026-11-27 respectively, but
        neither was logged as its own version line.)
    </p>

    <h4 style="margin-bottom:4px;">How a new version actually reaches an installed site &mdash; there's no auto-update</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <code>admin/pluscities_plugin_download.php</code> is the only distribution mechanism: a
        super_admin/agency admin downloads a freshly-zipped copy of
        <code>wp-plugin/pluscities-delivery/</code>, with <code>"PlusCities"</code> text-replaced
        with the agency's own branding throughout the source (including the
        <code>Plugin Name:</code>/<code>Description:</code> header) for white-label resale, then
        manually uploads it via that client site's own <code>/wp-admin</code> Plugins screen.
        There is no <code>Update URI:</code> header and no <code>site_transient_update_plugins</code>
        filter anywhere in the plugin &mdash; a fixed version, once installed, stays exactly as
        installed until someone repeats that manual step. The plugin only <em>reports</em> its
        version back (visible on <code>admin/pluscities_clients.php</code>), it never receives a
        push.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The one exception: this platform's own dedicated demo-sites box
        (<code>2.24.196.58</code>, see <code>includes/lpc_demo_box.php</code>) keeps a
        narrowly-scoped provisioning SSH key for exactly this kind of WordPress-specific step. A
        near-identical function already existed for the old, retired LPC plugin
        (<code>lpc_demo_redeploy_plugin()</code>) but was itself dead code &mdash; never called
        from anywhere &mdash; and targeted the wrong plugin directory besides. Today's session
        added its sibling, <code>lpc_demo_redeploy_pluscities_plugin()</code>, which
        <code>rsync</code>s the repo's current plugin source onto a given domain's real install
        path on that box.
    </p>

    <h4 style="margin-bottom:4px;">A real gap found, 2026-12-25: no panel action for FIRST-TIME pairing at all</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Everything just above covers pushing a code <em>update</em> to a site that already has the
        plugin installed, activated, and configured. Pairing a brand-new WP Builder site to a
        brand-new PlusCities client for the <strong>first</strong> time &mdash; deploy the plugin
        files, activate it, generate/set <code>pluscities_api_key</code>, and point
        <code>pluscities_delivery_base</code> at this platform's real sync endpoint &mdash; has
        <strong>no admin action handler anywhere</strong>. Confirmed by grepping every
        <code>admin/*.php</code> file for <code>pluscities_api_key</code>: the only hit outside the
        plugin itself is this doc tab's own prose, not a working button. Done by hand for
        <code>apexdentalinstitute.com</code> &rarr; <code>apex-dental-institute</code>: ran
        <code>lpc_demo_redeploy_pluscities_plugin()</code>, then <code>wp plugin activate</code>,
        then <code>wp option update pluscities_api_key</code>/<code>pluscities_base_path</code>/
        <code>pluscities_delivery_base</code> directly over SSH &mdash; the exact same real functions
        a panel button would call, just with no button to click. Caught one real trap doing this:
        the plugin's own activation default for <code>pluscities_delivery_base</code> is
        <code>http://localhost:8130/admin/pluscities_sync.php</code> &mdash; correct for local plugin
        development, silently wrong (and never erroring) for a real client site, which needs
        <code>PLUSCITIES_PUBLIC_BASE</code> (<code>https://app.pluscities.com</code>) instead. A
        panel button for this would need to set that correctly by default, not just copy the
        plugin's own activation-hook value. Not built this session (flagged, worked around by hand);
        worth a real "Pair this site" button next to the plugin-download link on a client's own
        screen, since this is now confirmed to recur every time a WP Builder site becomes a real
        PlusCities client rather than a one-off.
    </p>

    <h4 style="margin-bottom:4px;">What actually happened today, step by step</h4>
    <ol style="margin:0 0 14px;padding-left:22px;line-height:1.85;font-size:.88rem;">
        <li><strong>Diagnosed</strong> the 404 as systemic across all 4 demo sites (Lumina Med
            Spa, Lawyer, Insurance Agency, Foundation Repair) and both URL styles, by direct
            <code>curl</code> testing plus reading the plugin/sync code &mdash; not guessed.</li>
        <li><strong>Immediate workaround:</strong> bumped <code>site_rev</code> by 1 on each of
            the 4 affected clients' JSON records, through the real write path
            (<code>pluscities_atomic_write_json()</code> + <code>pluscities_log_event()</code>,
            no content actually changed, no hand-edited JSON) &mdash; this alone forced each
            site's already-installed plugin to refetch and come back live within one request,
            confirmed by re-<code>curl</code>ing every previously-404'd URL.</li>
        <li><strong>Wrote the real fix</strong> described above, bumped the plugin to 0.3.2,
            committed + pushed (<code>0ea272be</code>).</li>
        <li><strong>Deployed it</strong> to all 4 demo sites via the new
            <code>lpc_demo_redeploy_pluscities_plugin()</code> function; confirmed the new
            version on disk and re-verified every previously-broken URL at 200 on all 4.</li>
        <li><strong>Also deployed to <code>meaderestoration.com</code></strong> (a real, live
            paying client, also hosted on this same demo box) on request. Found it was running a
            much older <strong>v0.1.0</strong> &mdash; installed 2026-11-23, predating even the
            0.3.0 version-self-report feature (its client record's <code>plugin_version</code>
            field had always been blank because of this). A 2-month version gap meant a plain
            file overwrite was a real risk &mdash; WordPress rewrite rules and options are set up
            at plugin activation and aren't automatically rebuilt by just replacing files on
            disk. Flagged this explicitly before touching it; proceeded once confirmed (low-
            traffic site). Took the safer path: recorded 3 live URLs as a before baseline,
            synced the new files, then explicitly ran <code>wp-cli plugin deactivate</code> +
            <code>activate</code> (forcing WordPress to rebuild routing/options cleanly, the same
            as a fresh install would), then re-verified all 3 original URLs still 200 and the
            on-disk version reading 0.3.2. No regression found.</li>
    </ol>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Current state:</strong> all 5 PlusCities WordPress installs reachable from the
        demo box (the 4 demo clients + meaderestoration.com) are now on v0.3.2. Any other real
        client sites live on different, unrelated hosting &mdash; those have no deploy mechanism
        built yet and would need either the manual zip-reinstall path above, or a new
        site-specific deploy mechanism written for wherever they're actually hosted.
    </p>
<?php endif; ?>

<?php if ($tab === 'service_area_page'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">The Service Area Page</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        One client-level listing page — not a block on a client's individual city/service pages, which
        is the different "Service Area block" described on the City Page tab. This is the single page
        every one of those real pages links back to: "all the places and services we offer, in one
        place." Admin screen: <code>admin/pluscities_hub_edit.php</code>
        (<code>admin/pluscities_hub_edit_save.php</code> saves it); real rendering:
        <code>pluscities_render_hub_blocks()</code> in <code>includes/pluscities_writer.php</code>, the
        exact same function whether an operator is looking at this client's live URL or the plugin is
        fetching it for real (<code>admin/pluscities_sync.php</code>'s <code>?action=hub</code>) — see
        the Plug-in tab for how a request actually reaches it.
    </p>

    <h4 style="margin-bottom:4px;">Objective</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Give every client one page that honestly lists what's actually live right now, with zero
        chance of drifting out of sync with reality. It isn't manually typed or manually kept up to
        date — the city/service list is <strong>derived automatically</strong> from whatever pages are
        currently published for that client (<code>pages</code> table, <code>status = 'live'</code>).
        Publish a new page, or unpublish one, and this listing is already correct on the very next
        request — nothing to remember to go update by hand. This screen only edits the
        <em>settings, text, and format</em> around that auto-derived list, never the list's actual
        contents.
    </p>

    <h4 style="margin-bottom:4px;">What the admin screen actually controls</h4>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Page Settings</strong> — whether the page exists at all (<code>enabled</code>; off
            404s it immediately), its URL slug (<code>url_base_path</code>, default
            <code>service-area</code>), the slug <em>pattern</em> new pages get built with
            (<code>slug_pattern</code> — only affects pages built after the change, never an existing
            one), whether new service pages nest under this page's URL or sit at the site root
            (<code>prefix_service_pages</code>), and the floating "All Service Areas" pill shown
            site-wide (on/off, and its text). Deliberately split into its own form/Save button from
            Content below — two fields here (disabling the page, changing its slug) can break a real
            live URL immediately, so each carries its own JS <code>confirm()</code> guard, and a risky
            structural change is never bundled into the same one click as a harmless text edit.</li>
        <li><strong>Content</strong> — the top intro text and footer text (plain HTML, with
            <code>{{business_name}}</code> substitution), and the City Area Format: Simple List,
            Compact Grid, Detailed Card, or fully Custom HTML (<code>{{city}}</code>/
            <code>{{services}}</code> tokens). A live, no-Save-needed JS preview mocks up one example
            city in whichever format is currently selected — not the client's real theme, just a quick
            gut-check of the text/format choice itself.</li>
        <li><strong>Locations</strong> (added 2026-12-05) — an optional extra grouping level above the
            city list, covered in full below.</li>
        <li><strong>Custom Layout</strong> (added 2026-12-05) — a third, mutually-exclusive option
            replacing Content's Format/Locations entirely with an agency's own hand-written HTML,
            covered in full further below.</li>
    </ul>

    <h4 style="margin-bottom:4px;">Locations — optional grouping above the city list</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Off by default, and every client that doesn't touch it keeps today's exact flat City &rarr;
        Services listing, byte-for-byte unchanged. A client can instead group their cities under named
        <strong>Locations</strong> &mdash; purely a display label with a name and nothing else (no
        address, no phone) &mdash; rendering as Location &rarr; City &rarr; Services instead. Built
        deliberately distinct from <code>identity.hubs</code> (a client's real physical business
        address/phone, edited on the Business Info tab) precisely because the two concepts could
        otherwise collide in an operator's head under the same word — so the word itself is editable
        (<code>location_label</code>, defaults to "Location"; each individual location also has its own
        separately-editable name) rather than hardcoded.
    </p>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li>Locations are managed as a simple add/rename/remove/reorder list; a client assigns each of
            its live cities to one from a dropdown.</li>
        <li><strong>Turning the toggle on is blocked until every live city has an assignment</strong> —
            the save handler names the specific cities still missing one rather than a generic refusal,
            and still saves everything else typed (the location list, the label, whatever assignments
            did go through) even when the toggle itself gets refused.</li>
        <li><strong>Deleting a location auto-unassigns its cities</strong> rather than blocking the
            delete or cascading anything destructive — they simply fall back to unassigned.</li>
        <li><strong>An empty location still renders its own heading</strong> on the live page (with a
            plain "No cities assigned yet" placeholder) rather than silently disappearing.</li>
        <li><strong>A city added later</strong> (via Add Page or Research, after the toggle's already
            on) lands in a generic "Unassigned" group on the live page rather than vanishing from the
            listing entirely — turning the toggle on only guarantees full coverage <em>at that
            moment</em>, not forever.</li>
    </ul>

    <h4 style="margin-bottom:4px;">Use cases</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>1. A typical single-location
        client (the common case, and every client before 2026-12-05).</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Locations toggle stays off. The page shows exactly one flat grid: every live city, each with its
        own card/row of service links, in whichever City Area Format is chosen. Nothing about this
        screen changed for these clients at all.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>2. A multi-branch client wants
        their cities grouped by branch.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The operator adds a location per branch (e.g. "North Houston," "Dallas Metro"), assigns each
        live city to one from its dropdown, confirms every city has an assignment, then turns the
        toggle on and saves. The live page now shows each branch as its own heading, with that branch's
        cities and their services underneath — in the order the locations list was arranged (reorder
        with the up/down controls, no page reload needed).
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>3. Trying to turn Locations on
        before every city is assigned.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        A fast client-side check fires an immediate <code>alert()</code> naming the unassigned cities
        before the form even submits. The server-side check is the real, authoritative one regardless
        (same check, same city names) &mdash; the toggle is force-saved back off and a warning banner
        names exactly which cities still need one, while every other edit on the form (new locations,
        renamed label, whatever assignments were made) still saves.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>4. Deleting a location that
        still has cities assigned to it.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Those cities simply become unassigned, not deleted or orphaned. If Locations is already on and
        this leaves any city with no group, the live page shows them under "Unassigned" until someone
        reassigns them &mdash; it does not quietly turn Locations back off or hide those cities.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>5. The word "Location" already
        means something else for this client.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        The operator retypes the "What do you call these?" field to "Region," "Branch," or whatever
        fits &mdash; every label on this screen (the Add button, the table column header, the toggle
        text) updates live via JS as it's typed, and the live page's own group headings were always each
        location's own individual name anyway, never the generic word.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>6. Turning the whole Service
        Area Page off entirely.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Unrelated to Locations &mdash; the Page Settings "enabled" checkbox. The page 404s immediately
        (confirmed with a JS warning first, since this can break real live traffic), and the floating
        pill linking to it disappears site-wide at the same time, since there's nothing left to send
        visitors to.
    </p>

    <h4 style="margin-bottom:4px;">Custom Layout — full HTML control for an agency, via a bounded shortcode/loop engine</h4>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        A third option, mutually exclusive with Format/Locations above (switching this on turns those
        off, since Custom Layout's own HTML replaces the whole listing body). Built for an agency with
        real HTML skill and explicit requirements who wants to control the page's <em>structure</em>,
        not just restyle one city's card &mdash; City Area Format's own "Custom HTML" option (above)
        is still just a per-city template repeated in a loop the code controls; this hands over the
        loop itself. Deliberately HTML-only &mdash; no conditionals, no expressions, no script
        execution in the engine itself &mdash; which keeps it inside the "thin plugin, server renders
        everything" design (Plug-in tab): nothing here ever reaches a client's WordPress site as
        anything but plain HTML the agency chose to write, same as any other page.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 6px;"><strong>The shortcode vocabulary</strong>
        (<code>includes/pluscities_writer.php</code>: <code>pluscities_hub_expand_loop()</code> is the
        one generic, depth-aware block extractor every loop below is built from):</p>
    <ul style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><code>{{city_loop}}...{{/city_loop}}</code> — every city, flat, wherever it's used at the
            top level.</li>
        <li><code>{{city}}</code>, <code>{{services}}</code> (the same ready-made link list every
            built-in format uses), <code>{{city_lat}}</code>/<code>{{city_lng}}</code> (real
            coordinates — the same <code>cities</code> table lookup <code>pluscities_city_label()</code>
            already relies on; added 2026-12-05 for a map example, see below) — all inside a city
            loop.</li>
        <li><code>{{service_loop}}...{{/service_loop}}</code>, <code>{{service_name}}</code>,
            <code>{{service_url}}</code> — nested inside a city loop, for restyling individual service
            links instead of taking the pre-built list.</li>
        <li><code>{{location_loop}}...{{/location_loop}}</code>, <code>{{location_name}}</code>,
            <code>{{location_index}}</code> (0-based position — added 2026-12-05, e.g. for picking a
            color from a fixed palette) — nesting a <code>{{city_loop}}</code> inside this scopes it to
            just that location's cities. <strong>Grouping is the agency's own choice, not a setting:</strong>
            both the flat city loop and this location-scoped one are always available regardless of the
            Locations toggle above — using <code>{{location_loop}}</code> gets grouping, using only a
            top-level <code>{{city_loop}}</code> doesn't, and nothing stops writing both in the same
            template.</li>
    </ul>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        Blank Custom HTML falls back to the built-in render, same safety net as City Area Format's own
        Custom option. An unclosed loop tag degrades safely too &mdash; everything from the unclosed
        tag onward is kept as literal text rather than crashing the page or silently dropping content.
        No "every city must be assigned" gate applies here, unlike turning the Locations toggle on
        &mdash; once an agency owns the whole layout, how (or whether) to handle an unassigned city is
        their own markup's call, not a rule protecting an automatic render that no longer applies.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0 0 4px;"><strong>7. Live example — a real
        interactive map, built to sell the feature.</strong></p>
    <p style="font-size:.88rem;line-height:1.7;margin:0 0 14px;">
        <code>demo-lumina-medspa.q111.xyz/service-area/</code> runs a real Leaflet.js + OpenStreetMap
        map (free, no API key or billing account) as its Custom Layout &mdash; one pin per city at its
        real coordinates, color-coded by a Location created per city (Corpus Christi Clinic / Galveston
        Clinic), click a pin for that city's real service links in a popup. City/service data is placed
        into hidden real-HTML elements and read via the DOM (<code>.innerHTML</code>) rather than
        concatenated into JS string literals &mdash; sidesteps a whole class of quote-escaping bug an
        apostrophe in a city or service name could otherwise trigger. <strong>Real lesson learned
        live:</strong> widening the map's own <code>max-width</code> had no visible effect at first
        &mdash; the Astra theme wraps page content in its own ~921px column, which was the actual
        binding constraint, not anything set on the map's own element. Fixed with a standard
        "full-bleed" wrapper (<code>position:relative; left/right:50%;</code> negative <code>50vw</code>
        margins) that escapes the parent's box model using viewport units instead &mdash; the general
        lesson: a Custom Layout's own <code>max-width</code> can never exceed whatever column the
        client's real theme already wraps it in, unless it deliberately breaks out of that column
        first.
    </p>

    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Honest status:</strong> the Locations feature is verified by direct function calls
        against real code (confirmed the no-Locations render is byte-identical to before this existed;
        confirmed the grouped render across named/empty/unassigned branches; confirmed the save
        handler's validation for all three save-time behaviors) and a disposable QA client &mdash; code-
        verified, not yet walked through live by a real client, same honesty bar as the Research tab.
        <strong>Custom Layout is different:</strong> the engine itself is code-verified the same way,
        but the Lumina map example specifically <em>is</em> live and click-through-verified right now
        &mdash; a real public URL anyone can open today, not a mockup.
    </p>
<?php endif; ?>

<?php if ($tab === 'temp_foundation_items'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Temp: Foundation Repair Keller/Southlake SEO Fix Plan</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Parking spot for the 12-step fix plan from the 2026-12-06 SEO audit of the foundation-repair
        niche's live Keller/Southlake TX city-service pages
        (<code>demo-foundationrepairco.q111.xyz</code>, client <code>test7</code>). Investigation-only
        session, zero code changed yet &mdash; delete this tab once the plan below is executed and
        verified.
    </p>

    <h4 style="margin-bottom:4px;">6 bugs found</h4>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><code>business_name</code> is literally the string <code>"test7"</code> in
            <code>pluscities_clients/test7.json</code> &mdash; a data-entry mistake, baked into cached
            AI-written text (not injected at render time).</li>
        <li>Related Services internal links have broken anchor text &mdash; renders
            "foundation-crack-repair in This City" instead of "Foundation Crack Repair in Keller, TX".
            Shared bug in <code>includes/pluscities_writer.php</code>, affects the whole fleet.</li>
        <li>Hallucinated FAQ permit answer for Keller &mdash; answers about "electronic access control
            systems," unrelated to foundation repair. Root cause: <code>permits</code> fact cards are
            scoped city+topic only, with no niche dimension.</li>
        <li>"What Clients Are Saying" testimonials block renders completely empty.</li>
        <li>Schema incomplete &mdash; no <code>aggregateRating</code>, no <code>geo</code>, no
            <code>image</code>; <code>PostalAddress</code> missing
            <code>addressLocality</code>/<code>addressRegion</code>/<code>postalCode</code>.</li>
        <li>Hero image is 329KB &mdash; heavy for an above-the-fold LCP element. Hub page also has a
            cosmetic-only issue: 10 literal <code>&lt;p&gt;&amp;nbsp;&lt;/p&gt;</code> default filler
            paragraphs when a client hasn't customized <code>hub_content.footer_text</code>.</li>
    </ol>

    <h4 style="margin-bottom:4px;">12-step plan</h4>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li>Fix <code>test7</code>'s <code>business_name</code> via the admin panel (not direct JSON
            edit) &rarr; "Cornerstone Foundation Repair" (the name the WP theme's own header/logo/footer
            already use correctly).</li>
        <li>Regenerate every block embedding the business name, via
            <code>pluscities_regenerate_block()</code> per block &mdash; never blanket Force Regen.
            Verify "test7" is gone from title/meta/body/CTA/FAQ/JSON-LD on a Keller AND a Southlake
            page.</li>
        <li>Fix the Related Services anchor-text bug in <code>pluscities_writer.php</code> (shared fix,
            fleet-wide benefit) &mdash; humanized label + real city via
            <code>pluscities_city_label()</code>.</li>
        <li>Find + fix the bad <code>permits</code> fact card for Keller; check other cities'
            <code>permits</code> cards for the same off-topic-claim class.</li>
        <li>Decide on a niche-relevance guard for fact-card acceptance generally (structural fix behind
            step 4).</li>
        <li>Fill in or remove the empty testimonials block.</li>
        <li>Enrich JSON-LD: <code>aggregateRating</code> (once real reviews exist), <code>geo</code>,
            <code>image</code>, complete <code>PostalAddress</code>.</li>
        <li>Re-check/re-export the hero image at an appropriate size for its display dimensions.</li>
        <li>Replace the hub page's 10-line <code>&amp;nbsp;</code> default footer with real copy or a
            shorter default.</li>
        <li>Re-verify all of the above on a fresh Keller AND Southlake render before calling it done
            &mdash; not assumed from the code diff.</li>
        <li>Sweep the rest of the live fleet for the same business-name-is-a-slug mistake on any other
            client.</li>
        <li><strong>Off-site, explicitly not buildable in code</strong> &mdash; a business-side item,
            not a dev task: real Google Business Profile + reviews, NAP-consistent citations,
            backlinks/domain age. Nothing in steps 1-11 moves this into the local 3-pack or past
            established competitors for head terms without this.</li>
    </ol>

    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Competitive reality check</strong> (3 real ranking competitors for "foundation repair
        Keller TX"): our page's word count (~1,700) and data-richness beat all 3 (1,200/840/1,550
        words); JSON-LD count ties the best of them. Domain age/backlinks and Google Business Profile
        signals remain the dominant factor for head-term and local-3-pack ranking &mdash; a brand-new
        demo domain has zero of either, so this page is competitive for long-tail queries once the bugs
        above are fixed, not for head terms or the map pack until step 12 happens.
    </p>
<?php endif; ?>

<?php if ($tab === 'demo_sites_proof'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Demo Sites &ndash; Proof: 5-Site WordPress Builder/Theme Diversity Matrix</h3>
    <p style="font-size:.88rem;line-height:1.7;">
        Locked 2026-12-07, <strong>SHIPPED and verified live 2026-12-07</strong>. Purpose: prove the real
        delivery plugin (<code>pluscities-delivery</code>) survives the WordPress ecosystem's actual
        builder/theme diversity, not just one clean reference install &mdash; while covering all 4 PlusCities
        Niche Library families (<code>home-trades</code>, <code>legal</code>, <code>professional-services</code>,
        <code>medical-wellness</code>) in a single 5-site sales demo. All 5 sites already existed on the LPC
        Demo Box (2.24.196.58) &mdash; this was a styling/bug-fix pass, not new builds, and cost $0 (see "Divi,
        considered and dropped" below). All 4 bugs found below are fixed and confirmed live; all 5 sites now
        carry a distinct, verified color identity.
    </p>

    <h4 style="margin-bottom:4px;">The 5-site matrix</h4>
    <table class="lpc-table">
        <tr><th>Family</th><th>Business / Site</th><th>Domain</th><th>CID</th><th>Builder / Theme</th><th>What it proves</th></tr>
        <tr><td>medical-wellness</td><td>Lufkin Medical Spa</td><td><code>demo-med-spa.q111.xyz</code></td><td>&mdash;</td><td>Twenty Twenty-Three + Elementor + Ultimate Addons (header/footer builder)</td><td>A third-party builder can fully own the header/footer, not just page content</td></tr>
        <tr><td>home-trades</td><td>First Call Restoration Pros</td><td><code>meaderestoration.com</code></td><td><code>meade-restoration</code></td><td>Kadence</td><td>Modern block-enhanced theme, classic template files</td></tr>
        <tr><td>home-trades</td><td>Lufkin Electric Co</td><td><code>demo-electrician.q111.xyz</code></td><td>&mdash;</td><td>Twenty Twenty-Five (native Full Site Editing)</td><td>The hardest case &mdash; no <code>header.php</code>/<code>footer.php</code> at all, everything is an editable block</td></tr>
        <tr><td>legal</td><td>Lufkin Injury Law</td><td><code>demo-lawyer.q111.xyz</code></td><td><code>lufkin-lawyers</code></td><td>GeneratePress + Kadence Blocks + Spectra</td><td>Plain Gutenberg + block-enhancer plugins, no independent builder</td></tr>
        <tr><td>professional-services</td><td>Lufkin Insurance Group</td><td><code>demo-insurance-agency.q111.xyz</code></td><td><code>lufkin-insurance</code></td><td>Astra + Kadence Blocks + Spectra (same stack as Lawyer)</td><td>Differentiated from Lawyer by color/style only &mdash; confirms the plugin doesn't care which theme sits on an identical plugin stack</td></tr>
    </table>

    <h4 style="margin-bottom:4px;">4 real bugs found while screenshotting these sites &mdash; all FIXED, verified live</h4>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Restoration &mdash; FIXED.</strong> Header/logo said "First Call Restoration Pros," body
            copy said "Welcome to ABS Restoration." Root cause: the text lived in a single <code>wp_options</code>
            row (leftover demo content from the original template import), not in post content &mdash; a plain
            <code>wp search-replace</code> scoped to that one phrase fixed all 14 occurrences across the site.</li>
        <li><strong><code>test7</code></strong> (a separate client, not one of the 5 above, left untouched per
            Scott): the footer's Services column prints the literal word "Array" six times. <strong>Note,
            2026-12-25:</strong> the PlusCities client record this referred to,
            <code>pluscities_clients/test7.json</code>, no longer exists — soft-deleted to
            <code>pluscities_clients_deleted/</code> (two snapshots, both 2026-12-05/06). The underlying
            WP Builder site/WordPress install this bug was about may still exist on the demo box; the
            PlusCities client pairing does not.</li>
        <li><strong>Med Spa &mdash; FIXED.</strong> The hero CTA button used mismatched default colors (gray
            background, green text). Root cause: the button is a LatePoint widget with no Elementor-level color
            settings at all &mdash; it was inheriting LatePoint's own unstyled default CSS. Fixed via WordPress's
            native <code>wp_update_custom_css_post()</code> (the site's existing Additional CSS post was
            orphaned under the old Astra theme slug, so it was never actually being output for the active
            Twenty Twenty-Three theme &mdash; a second real bug on top of the color one).</li>
        <li><strong>Insurance &mdash; FIXED.</strong> Found while verifying the styling pass: the exact same
            "Array" footer bug as <code>test7</code>, for the exact same reason &mdash; Insurance turned out to
            also be a WP Builder site under the hood. Root cause: the live site's <code>wp-builder-site.php</code>
            mu-plugin was a stale copy; the fix already existed in this repo's canonical source
            (<code>wp-plugin/wp-builder-site/wp-builder-site.php</code>) but had never been re-synced to this
            already-created site. Fixed by redeploying the existing (already-correct) source via the existing
            <code>wpb_deploy_mu_plugin_dir()</code> helper &mdash; zero new code. <code>test7</code> almost
            certainly has the identical bug for the identical reason, left untouched per Scott's instruction.</li>
    </ol>

    <h4 style="margin-bottom:4px;">Styling applied, per site &mdash; DONE, verified live via real screenshots</h4>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Med Spa</strong> &mdash; dark: near-black background (<code>#1A1A1A</code>/<code>#242424</code>),
            rose-gold accent (<code>#C9A66B</code>/<code>#D4A574</code>). Applied via the Elementor Default
            Kit's global <code>system_colors</code> (cascades to ~47 widgets that reference it) plus a targeted
            search-replace of the 7 remaining hardcoded leftover-Astra hex values in <code>_elementor_data</code>.</li>
        <li><strong>Restoration</strong> &mdash; kept the existing navy/maroon/boxed identity as planned, past
            the name-mismatch fix above. No further change needed; already the most developed of the five.</li>
        <li><strong>Electrician</strong> &mdash; was genuinely zero brand color (pure black/white/gray).
            Added safety-yellow (<code>#F5C518</code>) buttons with charcoal (<code>#1C1C1C</code>) text via
            Additional CSS targeting the core <code>.wp-block-button__link</code>/<code>.wp-element-button</code>
            classes &mdash; a real identity where there was none.</li>
        <li><strong>Lawyer</strong> &mdash; maroon fully eliminated, shifted to navy (<code>#1B3A5C</code>).
            Two parts: (1) the dominant gray <code>#444444</code> (34 occurrences) and an orphaned mobile-only
            cyan <code>#00B5E2</code> replaced via <code>wp search-replace</code> scoped to <code>wp_posts</code>
            (Kadence stores block settings inline in <code>post_content</code>, not postmeta &mdash; the first
            replace attempt against <code>wp_postmeta</code> correctly ran but matched zero rows, which is what
            surfaced this); (2) the one genuinely maroon visual element, the "MJ" logo mark, turned out to be a
            plain-text SVG file with a hardcoded <code>fill="#981E25"</code> &mdash; not page content at all, so
            no database search-replace could ever have reached it. Fixed with a 2-line <code>sed</code> against
            the uploaded SVG files directly.</li>
        <li><strong>Insurance</strong> &mdash; distinct teal identity (<code>#0F766E</code> buttons) applied via
            Additional CSS targeting Astra's real <code>.ast-custom-button-link</code> class plus the one
            hardcoded blue call-button override, kept visually separate from Lawyer's navy despite sharing the
            same underlying plugin stack.</li>
    </ol>

    <h4 style="margin-bottom:4px;">Layout/width fixes &mdash; DONE 2026-12-07, verified live</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Scott flagged several sites looked cramped at real desktop widths (content sat in a narrow boxed
        column with huge side margins, checked at 1600px not just 1400px). Both root causes confirmed real
        and fixed properly &mdash; not blanket config changes, each required finding the actual mechanism:
    </p>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Electrician.</strong> Root cause: Twenty Twenty-Five's <code>theme.json</code> ships
            <code>contentSize:645px</code> by deliberate "editorial reading width" design, and zero blocks
            opted into <code>align:wide</code>/<code>full</code>. A first attempt (just widening
            <code>contentSize</code>/<code>wideSize</code>) broke the photo gallery and caused the hero
            background to overlap the header logo &mdash; reverted immediately rather than leaving it live.
            Investigated properly: mapped every block with a negative margin (7 total, across both
            <code>kadence/rowlayout</code> <em>and</em> <code>kadence/column</code>) and found the two that
            actually mattered &mdash; the hero's <code>-50px</code> top margin (only collided with the logo
            once widening moved the hero's edge into the logo's horizontal space) and the gallery's
            <code>-120px</code> pull-up (calibrated to the hero's old, taller height; widening shortened the
            hero via less text-wrap, so the fixed pull-up overshot into it). Fixed both margins, re-applied
            the width increase (1200px/1400px), verified the ENTIRE page top to bottom this time, not just
            the hero.</li>
        <li><strong>Med Spa.</strong> The two <code>boxed_width:800px</code> containers found earlier turned
            out to be a dead end &mdash; unrelated sections further down the page, not the hero. The hero has
            no width setting of its own; the whole Elementor content area sits inside Twenty Twenty-Three's
            own theme wrapper (page template is <code>default</code>, not an Elementor-specific full-width
            template), so it was constrained by the theme's own <code>contentSize:650px</code> the whole
            time &mdash; same root-cause shape as Electrician, different path. Fixed the same proven way
            (bump <code>contentSize</code>/<code>wideSize</code> + <code>wp elementor flush_css</code>,
            since Elementor caches generated CSS separately from the raw data).</li>
        <li><strong>Med Spa's separate overlap bug.</strong> Widening exposed a pre-existing issue: the
            hero's two-column text/photo layout lets the text panel overflow into the photo because nothing
            actually constrains its width (only an ineffective <code>margin-right:50%</code>, which positions
            but doesn't clip). Tried the "correct" fix several ways &mdash; Elementor data-model width,
            direct CSS <code>flex</code>/<code>max-width</code>/<code>display:block</code> overrides with
            <code>!important</code> &mdash; none of it worked, confirmed definitively via a same-mechanism
            color sanity check (color changed instantly on the identical selector, width never did).
            Stepped back rather than keep fighting Elementor's framework CSS: darkened the hero photo with a
            CSS gradient overlay instead, so the text is fully readable regardless of exact position &mdash;
            sidesteps the layout question entirely, and reads as an intentional premium dark treatment that
            fits the site's identity anyway.</li>
    </ol>

    <h4 style="margin-bottom:4px;">Header/footer/hero visual pass &mdash; DONE 2026-12-08, verified live</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Separate from the proof-of-mechanism work above: Scott flagged that Med Spa, Lawyer, and Electrician
        still looked unfinished at a glance &mdash; thin/empty headers and footers, and Electrician's hero had
        no real photo. Fixed on all 3, verified live via real screenshots, not just saved-without-checking:
    </p>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Med Spa.</strong> Header was a plain text wordmark with no phone/CTA; footer was literally
            the theme's stock "site title + Proudly powered by WordPress," no nav, no contact info. First tried
            building this via the installed <code>header-footer-elementor</code> plugin, to actually exercise
            the "a third-party builder owns the header/footer" claim this row makes &mdash; found, from the
            plugin's own source, that it has <strong>zero support for block themes</strong> (Twenty Twenty-Three
            has no <code>header.php</code>/<code>footer.php</code> for it to hook into), so nothing built that
            way would ever render here. No prior session had actually tested this combination; the claim was
            aspirational. Fixed instead via a native <code>wp_template_part</code> DB override (the same
            mechanism WordPress's own Site Editor writes) &mdash; added a gold "Schedule a Consultation" button
            to the header, and a real 4-column footer (About/Quick Links/Services/Contact, using the site's
            own real pages and Contact-page info) matching the site's existing dark/rose-gold identity.
            <strong>Open gap, not fixed this pass:</strong> this row's "what it proves" claim about a
            third-party builder owning the header/footer is still untested anywhere in the 5-site matrix &mdash;
            would need Med Spa (or another site) switched to one of this plugin's actually-supported themes
            (Astra, GeneratePress, Kadence, etc.) to genuinely close that gap.</li>
        <li><strong>Lawyer.</strong> Footer was a single line, "&copy; 2026 Lufkin Injury Law &bull; Built with
            GeneratePress" &mdash; no columns at all, despite GeneratePress having 5 real footer widget areas
            already registered and simply empty. Populated footer-1 through footer-4 with real content (About/
            Quick Links/Practice Areas/Contact, from the site's own pages and Contact info). Two real bugs
            found and fixed along the way: (1) GeneratePress's footer-widgets area has its <em>own</em> white
            background and black title color, separate from the dark footer-bar below it &mdash; the first
            attempt wrote white-on-white body text, invisible until caught by screenshot, not just saved and
            assumed correct; (2) the theme caps visible footer columns at 3 by default
            (<code>generate_settings['footer_widget_setting']</code>) regardless of how many sidebars actually
            have widgets &mdash; the 4th column (Contact) silently never rendered until that setting was
            explicitly raised to 4.</li>
        <li><strong>Electrician.</strong> Added a header CTA (first one built for this site &mdash; same
            native template-part mechanism as Med Spa, since this is Twenty Twenty-Five, FSE, same
            architecture). Footer logo bug fixed: it showed "SPARK Electricians," a totally different
            business &mdash; leftover from the original 2017 Astra Starter Template import, set as the site's
            real <code>site_logo</code> option, not something in the footer's own content. Hero "photo" turned
            out not to be a missing-image or opacity bug as first suspected &mdash; the configured image was a
            real, loading, generic white-paint-texture stock photo from the same original import, which is why
            it looked blank at any opacity. A real, relevant, already-uploaded-but-never-used photo
            ("Lufkin Electric Co Hero," dated 2026-11-18) existed in this site's own media library; swapped it
            in and adjusted position/opacity so the headline stays legible over it.</li>
    </ol>

    <h4 style="margin-bottom:4px;">Dark header/footer pass &mdash; DONE 2026-12-08, verified live</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Scott's call: a consistent dark header/footer on every site acts as a visual "frame" so when real
        PlusCities pages get dropped in later, it's obviously still the same branded site wrapping around
        them. Audited all 5 headers+footers together first &mdash; Restoration was already fully dark on both
        ends (no change needed); the other 4 each got their header and/or footer darkened to a color already
        established on that same site, not a new one:
    </p>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Med Spa.</strong> Header matched to the footer's existing near-black (#1A1A1A); gold CTA
            needed no change, it already reads fine on dark.</li>
        <li><strong>Insurance.</strong> This site's header/footer turn out to come from the WP Builder mu-plugin
            template (<code>wp-builder-site.php</code>), not Astra's own Customizer &mdash; confirmed by reading
            the computed background color directly in a real browser rather than guessing from Astra's (empty,
            irrelevant) theme options. The header's white main row was hardcoded <code>#fff</code> in that
            template; changed to the same <code>var(--wpb-primary)</code> navy the top bar and footer already
            use. Edited only this site's own deployed copy of the file, not the shared plugin source every
            other WP Builder site runs.</li>
        <li><strong>Lawyer.</strong> Darkened the header's white title area and the footer's white widget area
            to the site's own existing dark (#222222), via GeneratePress's real Customizer color settings
            (<code>header_background_color</code>, <code>footer_widget_background_color</code>, etc.) &mdash;
            not Additional CSS. Two real bugs found and fixed along the way: (1) GeneratePress caches its
            compiled CSS (<code>generate_dynamic_css_output</code>); changing settings via <code>wp option
            update</code> directly doesn't trigger a regenerate the way the Customizer's save button does, so
            the first attempt changed the color in the database with zero visible effect until that cache was
            explicitly cleared. (2) Darkening the header revealed a real, previously-invisible bug: the site's
            actual logo image (<code>custom_logo</code> theme mod, silently pointing at an attachment ID not
            visible anywhere in the site's own saved Customizer options &mdash; resolved only by asking
            WordPress directly via <code>get_theme_mod()</code> rather than reading the options table) was a
            leftover hand-drawn vector logo reading <strong>"Mike &amp; John, Injury &amp; Accident
            Lawyers"</strong> &mdash; the original Astra "Law Firm" demo's placeholder business name, never
            updated when this site was rebranded to Lufkin Injury Law, and invisible on the old white header
            (white-on-white) for as long as the site existed. Cleared it; the correct "Lufkin Injury Law" text
            title (which also needed its own separate, previously dark-on-dark-invisible color setting fixed)
            is now the only thing shown.</li>
        <li><strong>Electrician.</strong> Both header and footer darkened to the charcoal (#1C1C1C) already
            established by this site's safety-yellow/charcoal identity &mdash; classic black-and-yellow
            electrical-trade look, and the single biggest before/after of the four since it started fully
            white.</li>
    </ol>

    <h4 style="margin-bottom:4px;">Insurance footer "Services" bug &mdash; root cause fixed, not just patched, 2026-12-08</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Flagged earlier in this initiative as a minor content oddity ("storm damage / theft / and liability"
        reading as separate list items); turned out to be a real, reproducible bug in the WP Builder tool
        itself, not bad data specific to this one site. Traced to
        <code>includes/wp_builder_profiles/local_business.php</code>'s services-field parser: it
        unconditionally ran <code>str_replace(',', "\n", ...)</code> on the raw textarea input before splitting
        into services, a backward-compat fallback for the old plain-comma-name-list format. Any real
        <code>"Name | description"</code> line whose description itself contained a comma &mdash; which is
        most natural writing &mdash; got shredded: "Home Insurance | Protect your house and belongings against
        fire, storm damage, theft, and liability, with coverage built around what your home is actually worth
        today." became <strong>5 separate fake "services"</strong> (4 with empty descriptions, each rendering a
        nonsensical auto-generated "Call ... to schedule theft in Lufkin." sentence on the live Services page,
        not just the footer). The same bug hit 5 of the site's 7 real services, turning 7 into 19.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Fixed at the source: the comma-to-newline fallback now only runs when the field contains no
        <code>|</code> at all (i.e. genuinely old-format), so a real per-line <code>Name | description</code>
        entry never has its own commas touched &mdash; closes this for every future WP Builder site, not just
        this one. The already-built live pages still needed their own fix (new sites only benefit from a source
        fix going forward, not retroactively): re-merged <code>wpb_services</code> back to the real 7 services
        with full descriptions, then regenerated the Services page's content block using the tool's own
        <code>wpb_lb_block_services_grid()</code> function with the corrected data &mdash; byte-consistent with
        how the tool actually builds this content, not hand-written HTML standing in for it &mdash; and spliced
        it back into the live page in place of the old 19-card grid, leaving the intro and CTA band untouched.
    </p>

    <h4 style="margin-bottom:4px;">Med Spa: Elementor's hidden per-element HTML cache &mdash; new finding, 2026-12-08</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Scott flagged the hero photo as "way too dark" even after an earlier fix attempt that changed the
        right-looking Kadence block attribute with zero visible effect &mdash; because Med Spa's homepage
        actually renders through <strong>Elementor</strong>, not the Kadence blocks sitting unused in
        <code>post_content</code> (confirmed by reading <code>_elementor_data</code> directly). The real
        overlay turned out to be inherited from somewhere outside the hero element's own settings entirely;
        setting an explicit override on the element and clearing Elementor's CSS cache (<code>_elementor_css</code>,
        <code>wp elementor flush_css</code>) still didn't move it. Root cause, found by diffing the raw
        element JSON before/after: <strong>every element on this page carries its own
        <code>htmlCache</code> key</strong> &mdash; a full pre-rendered HTML snapshot Elementor saves
        alongside (not derived from) <code>settings</code>, used instead of re-rendering on normal page loads.
        Editing <code>settings</code> via direct DB writes (necessary here, see "thorough" entries below)
        updates the data a human editing in Elementor's UI would see, but never touches this cache, so the
        frontend keeps serving the old snapshot indefinitely. Fix: strip <code>htmlCache</code> from every
        element on the page (60+ had one) after any direct data edit, not just flush the CSS cache. One
        stubborn element (a plain image widget) still didn't pick up a new photo even after that; shipped via
        the same Additional-CSS override technique already proven on this site's hero rather than keep
        fighting it. <strong>Applies to any future direct <code>_elementor_data</code> edit on this or any
        other Elementor-built site in the fleet</strong> &mdash; not Med-Spa-specific.
    </p>

    <h4 style="margin-bottom:4px;">Electrician: full photo overhaul &mdash; DONE 2026-12-08, verified live</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Scott's call after the earlier visual pass: "these need to have great home electrician pictures."
        Audit found this site was still running the original 2022 Astra Starter Template's own stock photos
        in two places having nothing to do with this business &mdash; a 6-photo homepage gallery of empty
        rooms, a house exterior, and an empty hallway (zero electrical content at all), and a "Why Choose Us"
        support photo of an unidentifiable torso in a paint-splattered apron (not even clearly an
        electrician). Both were external hotlinked images
        (<code>startertemplatecloud.com/g58/...</code>) embedded directly in a Kadence gallery block's
        <code>imagesDynamic</code> array and a heading block &mdash; found via the page's rendered HTML, not
        <code>post_content</code> alone, since external URLs don't match the local
        <code>wp-content/uploads/</code> pattern every other photo search this session used.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Generated 7 new real, on-brand photos (OpenAI, <code>includes/openai_images.php</code>, no
        demographic specifics per standing policy): a backup generator install, an outdoor meter/panel
        repair, in-wall conduit and wiring, a commercial panel in an office hallway, attic wiring by
        headlamp, a technician unloading a service van, and a close-up panel repair with a clearly visible
        face for the "Why Choose Us" slot. Replaced all <code>url</code>/<code>thumbUrl</code>/<code>lightUrl</code>/<code>link</code>
        references for each old external photo with the new local ones. Combined with the hero, header/footer,
        and logo fixed earlier this session, this is now the most thoroughly real-photographed site of the
        five, not the weakest.
    </p>

    <h4 style="margin-bottom:4px;">Lessons worth keeping from this pass</h4>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Check where content actually lives before writing a fix.</strong> Three different findings
            this session turned out to live somewhere other than the obvious place: a brand name in
            <code>wp_options</code> instead of post content, block colors in <code>wp_posts.post_content</code>
            instead of postmeta (theme-dependent &mdash; Elementor uses postmeta, Kadence doesn't), and a brand
            color in an uploaded SVG file instead of any database table at all. A quick <code>grep</code>/count
            check before editing caught every one of these before a blind find-and-replace would have silently
            done nothing.</li>
        <li><strong>A fix that exists in source isn't live until it's redeployed.</strong> The Insurance Array
            bug was already fixed in this repo's code before this session started &mdash; the live site just
            never got the update, because WP Builder has no mechanism that re-syncs already-created sites when
            their shared mu-plugin source changes. Worth checking whether other already-created WP Builder
            sites are running stale mu-plugin copies too.</li>
        <li><strong>If a data-model edit and a <code>!important</code> CSS override both silently no-op on
            the exact same element, stop fighting the layout math directly.</strong> Verify the mechanism is
            even working at all with a same-selector sanity check (e.g. swap in an impossible-to-miss color)
            before concluding the fix itself is wrong &mdash; then look for a fix that changes what's
            <em>behind</em> the problem (Med Spa: the photo) rather than the thing fighting the framework
            (the text box).</li>
    </ol>

    <h4 style="margin-bottom:4px;">Divi conversion &mdash; considered, dropped 2026-12-07</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Original plan converted the Insurance site from Astra to Divi + Divi Theme Builder, to close the one
        builder/theme combination with real market share (2.16M sites) and its own header/footer-override
        risk that nothing in the fleet tested. Scott declined the Divi license spend ($89/yr or $249
        lifetime, no free tier). Resolution: the Electrician site's Full Site Editing architecture is
        actually a <em>harder</em> version of the same risk (no classic template files to override at all),
        and the Med Spa site already proves the "dedicated builder plugin owns the header/footer" pattern via
        the free Ultimate Addons for Elementor plugin &mdash; so this risk class is already covered twice, at
        $0. The claim is "tested against the two real architectures that create this risk," not "tested
        against every vendor that implements them."
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Still a named, deliberate gap</strong>: WPBakery has zero representation across the whole
        16-site demo box. Not addressed here &mdash; its market share is declining (-12.5% YoY) and it
        doesn't own header/footer the way Elementor/Divi's Theme Builders do, so the risk is lower. A stretch
        6th site if this ever needs to be fully exhaustive, not a blocker today.
    </p>
<?php endif; ?>

<?php if ($tab === 'demo_sites_samples'): ?>
    <h3 style="margin-top:0;color:#1e3a5f;">Demo Sites &ndash; Samples: the 6 Dove Valley domains&rsquo; prior history</h3>

    <div style="background:#f0f6ff;border:1px solid #c7ddf7;border-radius:8px;padding:16px 20px;margin-bottom:22px;">
        <h4 style="margin:0 0 10px;color:#1e3a5f;">Fleet status as of 2026-12-18 &mdash; all 6 domains live, next-session plan</h4>
        <table class="lpc-table" style="margin-bottom:12px;">
            <tr><th>Domain</th><th>Niche</th><th>Live</th><th>Held back</th><th>Full target</th><th>Remaining</th></tr>
            <tr><td><code>precisionfoundationspecialists.com</code></td><td>foundation-repair</td><td>46</td><td>1 (Bentonville)</td><td>130 (13&times;10)</td><td>83</td></tr>
            <tr><td><code>dsiprofessionalrestoration.com</code></td><td>water-damage-restoration</td><td>21</td><td>2 (Florence, The Pinery)</td><td>143 (13&times;11)</td><td>120</td></tr>
            <tr><td><code>premiermedspas.com</code></td><td>med-spa</td><td>21</td><td>1 (Boca Raton)</td><td>130 (13&times;10)</td><td>108</td></tr>
            <tr><td><code>texseniorlaw.com</code></td><td>lawyer</td><td>9</td><td>1 (Round Rock)</td><td>24 (8&times;3)</td><td>14</td></tr>
            <tr><td><code>completebeautymedspa.com</code></td><td>med-spa</td><td>19</td><td>1 (Portland)</td><td>110 (11&times;10)</td><td>90</td></tr>
            <tr><td><code>septicpartners.com</code></td><td>septic-services</td><td>22</td><td>1 (Canton)</td><td>144 (12&times;12)</td><td>121</td></tr>
        </table>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 10px;">
            <code>septicpartners.com</code>'s row updated 2026-12-21 — the niche grew from 9 to 12 real
            services the same session (see the Niche &amp; Block Architecture tab's Family to Niche Blocks
            doc), and Aurora was rebuilt to all 12 services live/approved; every other row below is
            unchanged from the original 2026-12-18 snapshot.
        </p>
        <p style="font-size:.85rem;line-height:1.6;margin:0 0 10px;">
            <strong>138 pages live fleet-wide, ~536 remaining</strong> to reach full coverage across all 6
            sites. <strong>Watch this one:</strong> <code>texseniorlaw.com</code>'s client record lists all
            15 generic <code>lawyer</code> services (a mechanic of how the client-creation handler always
            stores every niche service regardless of which ones were actually built) &mdash; the real
            intended scope for this domain is only 3 (<code>estate-planning</code>, <code>real-estate-law</code>,
            <code>tax-law</code>), chosen deliberately to stay consistent with this domain's real elder-law
            backlink history. Finishing &ldquo;the rest of the services&rdquo; here means those 2 remaining
            services across the other 7 cities (14 pages), <strong>not</strong> all 12 unused generic ones.
        </p>
        <p style="font-size:.85rem;line-height:1.6;margin:0 0 10px;">
            <strong>Recommended plan for the next session, in order:</strong>
        </p>
        <ol style="margin:0 0 10px;padding-left:20px;font-size:.85rem;line-height:1.8;">
            <li><strong>Investigate the 7-page recurring pattern first</strong> &mdash; every held-back page
                above failed the same way: an <code>unsupported_claim</code> check bouncing to a different
                block each time it's regenerated, never converging. It's hit 6 different niches, both tiny
                towns and a major city (Portland), so it isn't explained by market size. Worth checking
                whether it's a research/fact-card coverage gap (thin or missing local data for that
                specific city, regardless of size) before writing it off as one-off AI variance again.</li>
            <li><strong>Finish each site's remaining pages</strong> (536 total) once satisfied with quality
                &mdash; same proven pattern each time: launch the bulk build for the untouched city&times;service
                combos, run the proactive phone-number block-scan before validating (catches AI phone
                hallucinations before they reach the validator), then validate &rarr; approve &rarr; publish.</li>
            <li><strong>Decide whether to invest in "finishing" any niche</strong> the way
                <code>foundation-repair</code> was finished (per-service photos, reviewed diagrams, real
                drivers) &mdash; none of the other 6 niches built this round (water-damage-restoration,
                med-spa, lawyer, septic-services) have had that pass. Not required for rank-and-rent, but
                worth a real decision rather than defaulting to "never."</li>
            <li><strong>Revisit the territory-collision risk</strong> flagged when this whole initiative
                started: PlusCities has no code-enforced lock preventing a future real paying agency client
                from landing in the same niche+city as one of these 6 rank-and-rent properties. Still just
                manual discipline today.</li>
        </ol>
        <p style="font-size:.85rem;line-height:1.6;margin:0;">
            Full build-by-build detail (city research, keyword data, every bug found and fixed) is in the
            dated write-ups below, oldest first.
        </p>
    </div>

    <p style="font-size:.88rem;line-height:1.7;">
        All 6 of Dove Valley&rsquo;s client domains were bought fresh at Namecheap on 2026-12-06 &mdash; WHOIS
        confirms a <code>Creation Date</code> of that same day for every one of them, which is normal for an
        expired/dropped domain re-registered by a new owner (ICANN resets the WHOIS creation date on
        re-registration; it does not reflect any content that existed before). What WHOIS can&rsquo;t show,
        the Wayback Machine can: every one of these 6 strings had a real, independent business on it at some
        point in the past &mdash; none were registered brand-new. Researched via direct <code>whois</code>
        lookups, the Wayback Machine CDX API + fetched snapshot content (sampled 3&ndash;10 captures per
        domain across its full history), and the existing Ahrefs Domain Rating integration
        (<code>sales_ahrefs_domain_rank()</code> in <code>includes/sales_prospecting.php</code>, reused as-is)
        plus a new Ahrefs <code>backlinks-stats</code> call alongside it. Every city/business name below came
        from actual archived page text, not inference &mdash; where coverage was too thin to confirm something,
        that&rsquo;s noted rather than guessed.
    </p>

    <table class="lpc-table">
        <tr>
            <th>Domain</th>
            <th>Last Known Business</th>
            <th>Primary City (last real content)</th>
            <th>Other Cities / Service Area</th>
            <th>Niche</th>
            <th>Domain Age</th>
            <th>Backlinks (live)</th>
            <th>Ref. Domains (live)</th>
            <th>Ahrefs DR</th>
        </tr>
        <tr>
            <td><code>precisionfoundationspecialists.com</code></td>
            <td>Precision Foundation Specialists</td>
            <td>Fayetteville/Springdale/Rogers, AR (&ldquo;NWA&rdquo;)</td>
            <td>15+ named cities across AR/MO/OK tri-state (Bentonville, Fort Smith, Joplin MO, Springfield MO, plus general OK)</td>
            <td>Foundation repair</td>
            <td>~14.9 yrs (first seen 2012-01-27)</td>
            <td>1,205 <span style="color:#888;">(2,447 all-time)</span></td>
            <td>777 <span style="color:#888;">(1,214 all-time)</span></td>
            <td>0</td>
        </tr>
        <tr>
            <td><code>dsiprofessionalrestoration.com</code></td>
            <td>DSI Professional Restoration</td>
            <td>Colorado Springs, CO</td>
            <td>Same city/brand the whole span &mdash; no service-area expansion found</td>
            <td>Water/fire/mold restoration + carpet cleaning</td>
            <td>~15.1 yrs (first seen 2011-10-22)</td>
            <td>1,527 <span style="color:#888;">(3,458 all-time)</span></td>
            <td>879 <span style="color:#888;">(1,336 all-time)</span></td>
            <td>1.7</td>
        </tr>
        <tr>
            <td><code>premiermedspas.com</code></td>
            <td>PREMIER Med Spa</td>
            <td>Hallandale Beach, FL</td>
            <td>None found &mdash; single-location IV infusion/wellness med spa</td>
            <td>Medical spa</td>
            <td>5.8+ yrs confirmed (real content as of 2021-02-17); thin Wayback coverage, likely older</td>
            <td>1,109 <span style="color:#888;">(1,753 all-time)</span></td>
            <td>929 <span style="color:#888;">(1,262 all-time)</span></td>
            <td>0.4</td>
        </tr>
        <tr>
            <td><code>completebeautymedspa.com</code></td>
            <td>Complete Beauty Medical Spa and Salon</td>
            <td>Seaside, OR</td>
            <td>None found &mdash; single-location med spa/salon</td>
            <td>Medical spa / salon</td>
            <td>~13.7 yrs (first seen 2013-03-16)</td>
            <td>954 <span style="color:#888;">(1,954 all-time)</span></td>
            <td>895 <span style="color:#888;">(1,184 all-time)</span></td>
            <td>0</td>
        </tr>
        <tr>
            <td><code>septicpartners.com</code></td>
            <td>Septic Partners, LLC (also &ldquo;Off Grid Partners&rdquo;)</td>
            <td>Garrettsville, OH <span style="color:#888;">(moved from Middlefield, OH mid-history)</span></td>
            <td>Portage/Geauga County, OH region; also offered solar energy + regulatory compliance services</td>
            <td>Septic systems / permitting / soil testing</td>
            <td>~2.6 yrs (first seen 2024-04-24) &mdash; youngest of the 6 by far</td>
            <td>1,697 <span style="color:#888;">(2,367 all-time)</span></td>
            <td>685 <span style="color:#888;">(961 all-time)</span></td>
            <td>0</td>
        </tr>
        <tr>
            <td><code>texseniorlaw.com</code></td>
            <td>Texas Senior Law &mdash; Law Offices of Richard T. Marshall, P.C.</td>
            <td>El Paso, TX</td>
            <td>Elder-law/estate-planning firm; no other cities found, but see history note &mdash; a 2021-22
                snapshot briefly showed unrelated content for a Chicago, IL bankruptcy firm before the El Paso
                branding resumed</td>
            <td>Elder law / senior estate planning</td>
            <td>~27.6 yrs (first seen 1999-04-27) &mdash; oldest of the 6 by far</td>
            <td>6,897 <span style="color:#888;">(53,385 all-time)</span></td>
            <td>929 <span style="color:#888;">(1,396 all-time)</span></td>
            <td>36</td>
        </tr>
    </table>

    <h4 style="margin-bottom:4px;">What happened to each domain between its real business and our Dec 2026 purchase</h4>
    <ol style="margin:0 0 14px;padding-left:20px;line-height:1.85;font-size:.88rem;">
        <li><strong>Precision Foundation Specialists</strong> &mdash; real content ran unbroken 2012&ndash;2024
            (same name/city/services the entire span, confirmed across 2012/2015/2019/2024 snapshots), then was
            squatted by a gambling/spam site (&ldquo;PARTAITOGEL&rdquo;) by Nov 2024, through to our purchase.</li>
        <li><strong>DSI Professional Restoration</strong> &mdash; real content ran 2011&ndash;2023 (one visual
            redesign along the way, DotNetNuke &rarr; WordPress-style theme, but same business/city/phone
            throughout), then sat as a bare parked-domain stub 2023&ndash;2025, then was squatted by unrelated
            Chinese-language spam by Apr 2026.</li>
        <li><strong>PREMIER Med Spa</strong> &mdash; real content confirmed live 2021; by the last pre-purchase
            snapshot (Mar 2025) the domain redirected to a generic archive.org-hosted &ldquo;lander&rdquo; page,
            i.e. it had lapsed into a parked/for-sale state, not active spam.</li>
        <li><strong>Complete Beauty Medical Spa and Salon</strong> &mdash; real content ran 2013&ndash;2018, then
            the domain went dormant (a 2022 snapshot shows a generic ISP error page, not even a parked page),
            then was squatted by unrelated e-commerce/affiliate spam (a fake canned-chicken product page) by
            Feb 2023.</li>
        <li><strong>Septic Partners, LLC</strong> &mdash; the shortest and most recent history of the 6: real
            content only 2024&ndash;2025 (a Google Sites build), mailing address moved from Middlefield to
            Garrettsville, OH partway through. <strong>Data-quality note:</strong> 2 of the 5 real-looking
            captures turned out to be a shared-hosting mix-up serving Complete Beauty Medical Spa&rsquo;s
            content instead (confirmed via response headers) &mdash; excluded from the figures above.</li>
        <li><strong>Texas Senior Law</strong> &mdash; the most eventful history: the original El Paso elder-law
            firm ran 1999&ndash;2011, then a gap with no captured content (2014&ndash;2015), then an anomalous
            2021&ndash;2022 stretch showing an unrelated Chicago bankruptcy-litigation firm&rsquo;s content
            (more likely a mirrored/scraped page than a genuine change of registrant), then the original El
            Paso senior-law branding resumed 2023&ndash;2025 on a fresh WordPress build, then Chinese-language
            gambling-spam squatting by Jan 2026, immediately before our purchase. Its all-time backlink count
            (53,385) dwarfing its live count (6,897) reflects that long, broken history &mdash; most of the
            links this domain ever earned point at pages that no longer exist.</li>
    </ol>

    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Reading the numbers:</strong> none of the 6 carry a meaningful Ahrefs Domain Rating today (0&ndash;1.7
        for 5 of them) despite real backlink/referring-domain counts in the hundreds-to-thousands &mdash; DR
        decays once a domain stops serving the content those links were pointing at, which is exactly what
        happened to all 6 before purchase. <code>texseniorlaw.com</code> is the one outlier (DR 36), likely a
        mix of its much longer 27-year history and the brief period its real branding was restored in
        2023&ndash;2025, closer to our own purchase. Whether any of this backlink/referring-domain profile is
        worth actively reclaiming (vs. just a side effect of picking an available exact-match domain string) is
        a judgment call Scott&rsquo;s the right person to make, not something inferable from the numbers alone.
    </p>

    <h4 style="margin:24px 0 4px;color:#1e3a5f;">First rollout, 2026-12-18 &mdash; precisionfoundationspecialists.com run as rank-and-rent through PlusCities</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Rather than onboard these 6 as real PlusCities agency clients (real NAP, Google Business Profile),
        Scott decided to run them rank-and-rent instead &mdash; same no-GBP, organic-only playbook the Site
        Factory fleet already proves out &mdash; with one deliberate twist: city targeting leverages each
        domain&rsquo;s own inherited backlink geography from the research above, instead of a cold
        keyword-scored market pick. <code>precisionfoundationspecialists.com</code> went first since
        <code>foundation-repair</code> is the one fully-finished PlusCities niche.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>Setup:</strong> PlusCities client <code>precision-foundation-specialists</code> under agency
        <code>scotts-agency</code>, hub &ldquo;Fayetteville, AR&rdquo; (no street address &mdash; schema
        degrades cleanly to <code>Service</code>/<code>areaServed</code> with none supplied, confirmed in
        code before relying on it), a real CTM tracking number <code>(479) 391-5511</code> forwarding to
        Scott&rsquo;s cell. 13 target cities: the 7 real cities from the domain&rsquo;s own Wayback history
        (Fayetteville/Springdale/Rogers/Bentonville/Fort Smith AR, Joplin/Springfield MO) plus 6 nearby
        NWA towns picked from the real city-radius picker to round out the footprint. All 10 of the
        niche&rsquo;s services.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>Staged build, not all 130 pages at once:</strong> the first bulk run was stopped early
        (after 3 full cities + part of a 4th) in favor of a cheaper QA sample &mdash; one additional
        service run covering the other 9 cities &mdash; so the whole 13-city footprint could be reviewed
        before committing to the full build. Net: 47 pages across all 13 cities, 3 of them with the full
        10-service depth.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>A real bug found and fixed along the way:</strong> after syncing the new client&rsquo;s real
        name/phone/city into the WP site, the live homepage kept showing the old placeholder
        (<code>000-000-0000</code>, &ldquo;TBD, TX&rdquo;) no matter how the page was re-fetched or
        cache-busted. Traced past WordPress and its database entirely &mdash; both were already correct
        &mdash; to Hestia&rsquo;s own per-domain <strong>nginx FastCGI microcache</strong>
        (<code>/var/cache/nginx/micro</code>), a webserver-layer cache invisible to WP-CLI/DB checks and not
        busted by query-string cache-breakers. Purged it and the site went clean immediately. Also found
        (and deactivated) a leftover <code>landing-page-client</code> plugin still installed from the
        original LPC-era clone seed &mdash; harmless here, but the same class of &ldquo;clone carries stale
        stuff forward&rdquo; risk seen before on other domains.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>Validate &rarr; approve &rarr; publish:</strong> 46 of 47 pages are live. 5 initially failed
        real validator checks (not false positives) &mdash; 3 had an AI-hallucinated wrong phone number
        baked into a block (<code>4479391511</code> instead of the real <code>4793915511</code>), 1 was
        missing a cited source, 1 had an incomplete FAQ item. Regenerating just the defective block (not the
        whole page) cleared 4 of the 5. The 5th,
        <code>bentonville-ar_foundation-inspection</code>, kept failing the &ldquo;no cited facts backing
        this claim&rdquo; check on a different block each time it was regenerated (<code>cited_expert_guidance</code>
        &rarr; <code>common_problems</code> &rarr; <code>process</code>) &mdash; a sign Bentonville genuinely
        has thin local-fact data for this specific service, not a one-off AI slip. Left in <code>draft</code>
        pending a real look, rather than forced through.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Status:</strong> PlusCities delivery plugin installed and configured on the live site; 46
        pages live and served through it. Remaining work: finish the other 9 services for the 9
        single-service cities plus the last 4 for Bentonville (85 more pages) once this sample&rsquo;s
        quality is confirmed good, then repeat the same pattern for the other 5 Dove Valley domains per
        their own niche/city mapping.
    </p>

    <h4 style="margin:24px 0 4px;color:#1e3a5f;">Second rollout, 2026-12-18 &mdash; dsiprofessionalrestoration.com</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Second of the 6, <code>water-damage-restoration</code> niche (exists, but not yet given
        foundation-repair&rsquo;s photo/diagram/driver finishing pass). Unlike site #1, DSI&rsquo;s own prior
        business was single-location (Colorado Springs only, no documented multi-city history) &mdash; no
        inherited backlink geography to target, so city selection needed a fresh market pick instead.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>City selection was screened on real Ahrefs volume/difficulty data, not population</strong>
        &mdash; Scott pushed back on an initial population-based list ("I need cities that are easy to rank
        but have enough volume"). Checked &ldquo;water damage restoration {city}&rdquo; for 34 real candidate
        towns across the wider Colorado Springs + Denver-south-metro area: only 13 showed any measurable
        search volume at all (the other 21, including several decent-population suburbs like Monument and
        Parker, came back at literally zero). Final 13, picked purely on demand &times; winnability:
        Colorado Springs (500/mo, KD 13), Florence (450/mo, KD 0 &mdash; a tiny town with an outsized
        volume-to-size ratio), Castle Rock/Centennial/Aurora (150/mo each, KD 0), Highlands Ranch (100/mo),
        Penrose (90/mo), Pueblo (70/mo, KD 28), Manitou Springs (70/mo), Salida (50/mo), Lone Tree (40/mo),
        Fountain and The Pinery (20/mo each). Deliberately spans two separate metro areas (Colorado Springs
        proper + Denver-south-metro satellites ~60-90 miles north) rather than one tidy service radius &mdash;
        accepted on purpose, since this is rank-and-rent, not a real single-storefront business.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Setup matched site #1&rsquo;s proven pattern: client <code>dsi-professional-restoration</code> under
        <code>scotts-agency</code>, hub &ldquo;Colorado Springs, CO&rdquo;, CTM number
        <code>(719) 399-9600</code> &rarr; Scott&rsquo;s cell, all 11 real services. Staged build per Scott&rsquo;s
        direct request this time (not discovered mid-build like site #1): all 11 services for Colorado Springs
        first, then just the main service across the other 12 cities &mdash; 23 pages total before committing
        to the full ~143.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>Validate &rarr; approve &rarr; publish: 21 of 23 live.</strong> Same pattern as site #1&rsquo;s
        Bentonville page &mdash; 2 of the smallest/most obscure towns (Florence, The Pinery) kept failing
        &ldquo;no cited facts backing this claim&rdquo; on a different block each time they were regenerated,
        a real local-research data gap rather than an AI slip. Left in <code>draft</code>. Worth watching as a
        pattern across both sites so far: smaller, more obscure towns are more likely to hit this than real
        mid-size cities.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>A real gap found after the fact:</strong> unlike site #1, the WP chrome sync and PlusCities
        delivery plugin install were skipped for this site &mdash; caught only when Scott asked why the
        Service Area pill wasn't showing. Fixed: chrome synced (real name/phone/city), the same leftover
        <code>landing-page-client</code> plugin from the clone deactivated, delivery plugin installed and
        configured, pill now confirmed live. One cosmetic leftover found and <strong>deliberately not chased
        further</strong> per Scott's call ("not sure what we're doing is valuable") &mdash; the homepage's About
        section still shows a placeholder phone number publicly even though the real database, and the site
        when hit directly on the box (correct SNI, bypassing the public path), are both confirmed 100% clean.
        Real cause undetermined (ruled out: DB, every PHP source file, reusable blocks, the nginx microcache
        that fixed this exact symptom on site #1) &mdash; low priority, cosmetic only, revisit if it recurs on
        a future site or someone has more time to dig into the public-vs-local discrepancy.
        Remaining work: the other 120 pages once Scott confirms quality, plus the 2 held-back pages' data gap,
        before moving to domain #3.
    </p>

    <h4 style="margin:24px 0 4px;color:#1e3a5f;">Third rollout, 2026-12-18 &mdash; premiermedspas.com</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Picked over <code>completebeautymedspa.com</code> after directly comparing the two remaining
        med-spa domains on the exact 3 criteria that matter here &mdash; and it wasn't close. <strong>Cities</strong>:
        premiermedspas.com's real anchor (Hallandale Beach, FL) sits in dense South Florida &mdash; 17 real
        cities over 20k population within 40 miles &mdash; versus completebeautymedspa.com's anchor (Seaside,
        OR), a sparse stretch of Oregon coast where even a 60-mile radius turns up almost nothing over a few
        thousand people. Confirmed with real Ahrefs data, not just population: checked &ldquo;botox {city}&rdquo;
        (the niche's main service) across both pools &mdash; 12 of 13 Florida candidates showed measurable
        demand vs. only 4 of 7 Oregon candidates, and Oregon's best city (Astoria, 100/mo) carried harder
        competition (KD 33) than Florida's best low-competition picks for a third of the volume.
        <strong>Backlinks</strong>: premiermedspas.com edges ahead (1,109 live backlinks, DR 0.4 vs.
        completebeautymedspa.com's 954, DR 0). <strong>Representation</strong>: &ldquo;premiermedspas.com&rdquo;
        is already a generic, plural brand name that reads naturally as a multi-location group; &ldquo;Complete
        Beauty Medical Spa and Salon&rdquo; is one specific named business, a harder story to stretch across a
        dozen different cities.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        13 cities picked purely on demand &times; winnability (real Ahrefs volume/KD for &ldquo;botox
        {city}&rdquo;): Hallandale Beach (real anchor), Boca Raton (500/mo, KD 29 &mdash; kept despite the
        competition purely for the volume ceiling), Aventura (300, KD 0), Pompano Beach (200, KD 0), Miami
        Beach (200, KD 3), Plantation (150, KD 0), Weston (100, KD 0), Margate (100, KD 1), Hollywood (70, KD
        0), Miramar (70), Miami Lakes (60), Boynton Beach (60, KD 4), Coconut Creek (50). Deliberately
        excluded Fort Lauderdale, Coral Springs, and Pembroke Pines despite real volume (200-450/mo) &mdash;
        all KD 30-48, meaningfully harder to rank for similar or less payoff than the picks above.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Setup: client <code>premier-med-spa</code> under <code>scotts-agency</code>, hub &ldquo;Hallandale
        Beach, FL&rdquo;, CTM number <code>(754) 255-8339</code> &rarr; Scott's cell, all 10 real med-spa
        services. Same staged build and WP chrome sync + delivery plugin install done immediately this time
        (learning from site #2's gap) &mdash; 22 pages: all 10 services for Hallandale Beach + <code>botox</code>
        across the other 12 cities.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Validate &rarr; approve &rarr; publish: 21 of 22 live.</strong> This build hit a
        <em>much</em> higher phone-mismatch rate than either prior site &mdash; 12 of 22 pages, every single
        one with the exact same wrong number (<code>754-255-5339</code> instead of the real
        <code>754-255-8339</code>, one digit swapped) rather than scattered random slips. Also surfaced a real
        mechanic worth knowing: the client-facts validator check returns on the <em>first</em> bad phone it
        finds per page, so fixing one block can just reveal another hiding behind it &mdash; caught this by
        directly scanning every block's content for the real phone number instead of whack-a-moling one
        reported failure at a time. The one still held back, <code>boca-raton-fl_botox</code>, bounced across
        3 different citation-dependent blocks on regeneration &mdash; same genuine thin-local-data signature
        as site #1's Bentonville page and site #2's Florence/The Pinery pages. Left in <code>draft</code>.
        Remaining work: the other ~108 pages once Scott confirms quality, before moving to domain #4.
    </p>

    <h4 style="margin:24px 0 4px;color:#1e3a5f;">Fourth rollout, 2026-12-18 &mdash; texseniorlaw.com</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Fourth of the 6, <code>lawyer</code> niche &mdash; but with a real mismatch worth naming: the
        <code>lawyer</code> blueprint is fully generic (15 services, &ldquo;main&rdquo; = Personal Injury),
        with nothing elder-law-specific at all, even though this exact domain's real DR-36 backlink history
        (the one domain of the 6 with genuine inherited equity, see the research above) was earned entirely
        as an elder-law/estate-planning firm. Built with only the 3 services that stay consistent with that
        real identity &mdash; <code>estate-planning</code>, <code>real-estate-law</code>, <code>tax-law</code>
        &mdash; deliberately skipping the 12 unrelated generic ones (personal injury, DUI, criminal defense,
        family law, immigration, etc.), since using them would work against the whole point of leveraging
        inherited backlinks earned under a different topic.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>A genuinely thinner, more spread-out market than the first 3 sites.</strong> El Paso is huge
        (678k) but geographically isolated &mdash; West Texas has almost no nearby population centers, and
        what little volume exists near it carries real competition (El Paso &ldquo;estate planning
        attorney&rdquo;: 100/mo but KD 31; Las Cruces, NM: KD 57 for a third the volume). Screening widened
        twice: first to the Permian Basin/Eastern NM region, then &mdash; at Scott's direct request
        (&ldquo;pick cities across Texas that have good value, but are easy to rank&rdquo;) &mdash; to a
        36-city sweep of the whole state (every major metro plus mid-size cities). Confirmed real demand
        across all 3 chosen services, not just one: El Paso's real-estate-law and tax-law pages both came
        back at <strong>KD 0</strong> despite real volume. Final 8 cities, picked on value + winnability, not
        population: El Paso (anchor), Round Rock (150/mo, no KD), Plano (KD 28-30 across services), Frisco
        (KD 24-31), Sugar Land, Tyler, Lubbock (real-estate-law KD 20, tax-law KD 0), Waco. Deliberately
        excluded Houston/Dallas/Austin/San Antonio/Fort Worth despite much higher raw volume (250-450/mo)
        &mdash; all KD 48-64, the same &ldquo;real volume, too competitive&rdquo; pattern already seen and
        rejected on sites #2 and #3.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Setup: client <code>texas-senior-law</code> under <code>scotts-agency</code>, hub &ldquo;El Paso,
        TX&rdquo;, CTM number <code>(915) 455-4465</code> &rarr; Scott's cell. WP chrome sync + delivery
        plugin install done immediately as part of the same pass this time (no gap, unlike site #2).
        Staged build: all 3 services for El Paso + <code>estate-planning</code> across the other 7 cities
        &mdash; 10 pages total, a smaller first sample than the other 3 sites since this niche's real volume
        is thinner overall.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Validate &rarr; approve &rarr; publish: 9 of 10 live.</strong> Applied the lesson from site
        #3 proactively this time &mdash; scanned every block's content directly for the real phone number
        <em>before</em> validating, instead of reacting to the validator one reported failure at a time.
        Zero phone-mismatch issues this build. One page held back,
        <code>round-rock-tx_estate-planning</code>, bounced from its <code>hero</code> block to its
        <code>overview</code> block on regeneration &mdash; same thin-local-data signature as the 4 prior
        held-back pages across all 3 other sites (now 5 total, a confirmed recurring pattern worth a real
        look eventually). Left in <code>draft</code>. Remaining work: the other 14 pages (2 more services
        &times; 7 single-service cities) once Scott confirms quality, before moving to domain #5
        (<code>septicpartners.com</code> or <code>completebeautymedspa.com</code>).
    </p>

    <h4 style="margin:24px 0 4px;color:#1e3a5f;">Fifth rollout &mdash; completebeautymedspa.com</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        Fifth of the 6, <code>med-spa</code> niche &mdash; the domain that lost the earlier
        cities/backlinks/representation comparison to <code>premiermedspas.com</code> (both are med-spa, see
        site #3's writeup), built anyway since Scott wants all 6 live eventually. Its own real anchor
        (Seaside, OR) had already been screened and confirmed thin when that comparison was first made
        &mdash; only 4 of 7 nearby Oregon-coast towns showed any <code>botox</code> search volume at all, and
        the best one (Astoria, 100/mo) carried real competition (KD 33). Unlike <code>texseniorlaw.com</code>,
        this domain has <strong>no inherited multi-city backlink history to protect</strong> (DR 0, always
        single-location) &mdash; so there was no reason to stay anchored to a thin market just because that's
        where the domain's own history happened to sit.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Widened statewide (plus a little into SW Washington), same method as site #4's Texas sweep: screened
        23 real Oregon/Washington cities on <code>botox {city}</code> demand. Best finds, near-zero
        competition with real volume: Salem (150/mo, KD 2 &mdash; picked as the new nominal hub, more central
        and credible than Seaside), Albany (90/mo, KD 1), Grants Pass (70/mo, KD 0), Gresham (50/mo, KD 0),
        Camas, WA (70/mo, no KD), Corvallis (40/mo, KD 1). Higher-ceiling anchors kept despite moderate
        competition: Portland (500/mo, KD 34), Medford (200/mo, KD 31), Eugene (100/mo, KD 33), Bend (100/mo,
        KD 17). Skipped Portland's affluent west-side suburbs (Beaverton, Tigard, Hillsboro, Lake Oswego)
        despite real volume &mdash; all KD 45-62, the same "not worth it" call made on every prior site.
        Before finalizing, Scott asked whether these are real markets, not just keyword data &mdash; a live
        web search confirmed genuine, multiple med spas operating in all 11 cities (Vancouver, WA alone has
        33 verified providers per one directory), so the data wasn't a volume mirage.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Final 11 cities span 228 miles (Vancouver, WA to Medford) &mdash; wider than any prior site's spread
        &mdash; but 7 of 11 sit within 60 miles of Salem, a genuinely coherent Willamette Valley/Portland-metro
        core with two real outlier picks (Medford/Grants Pass, Southern Oregon) kept purely because the data
        justified it. Setup: client <code>complete-beauty-medical-spa-and-salon</code> under
        <code>scotts-agency</code>, hub &ldquo;Salem, OR&rdquo;, CTM number <code>(503) 354-1977</code> &rarr;
        Scott's cell, all 10 med-spa services. WP chrome sync + delivery plugin install done in the same pass
        (no gap). Staged build: all 10 services for Salem + <code>botox</code> across the other 10 cities
        &mdash; 20 pages.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Validate &rarr; approve &rarr; publish: 19 of 20 live.</strong> Zero phone-mismatch issues
        again (the proactive block-scan is now standard practice). One page held back,
        <code>portland-or_botox</code> &mdash; bounced hero&rarr;overview on regeneration, the same
        unsupported-claim signature as the 5 prior held-back pages. <strong>Notably different this time:
        Portland is a major city</strong>, not a small/obscure town like every previous instance (Bentonville,
        Florence, The Pinery, Boca Raton, Round Rock) &mdash; this breaks the working theory that the pattern
        is purely about thin markets, and is worth factoring in once this gets a real investigation. Now 6
        held-back pages across 5 sites. Remaining work: the other ~90 pages (9 more services &times; 10
        single-service cities) once Scott confirms quality, before the last domain
        (<code>septicpartners.com</code>).
    </p>

    <h4 style="margin:24px 0 4px;color:#1e3a5f;">Sixth rollout, 2026-12-18 &mdash; septicpartners.com (all 6 domains now have an initial build)</h4>
    <p style="font-size:.88rem;line-height:1.7;">
        The last of the 6, and the only one with <strong>no matching PlusCities niche at all</strong> going
        in &mdash; checked <code>niche_blueprints/</code> directly and confirmed septic had never been built.
        Created a new niche, <code>septic-services</code> (home-trades family), with 9 real services through
        the actual niche-editor save path, then validated each one's real keyword data the same way the real
        UI's &ldquo;Validate&rdquo; button does. National demand turned out unusually strong for this niche
        &mdash; &ldquo;septic tank pumping&rdquo; alone is 76,000/mo at KD 5, with several related terms at
        30-60k/mo and KD 0-1, a notably stronger national baseline than most niches built so far.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        <strong>City-level demand told a very different story than national.</strong> The domain's own
        documented history (Garrettsville, OH, moved from Middlefield &mdash; &ldquo;Portage/Geauga County,
        OH region&rdquo;) showed <em>zero</em> measurable city-level search volume for any service or
        phrasing tested. Confirmed via county lookup that Aurora and Kent genuinely sit inside the real
        documented Portage County area (both showed real volume), while the rest of the final list &mdash;
        Canton, Salem, Cuyahoga Falls, Akron, Medina, Geneva, Hiram, Massillon, Ravenna, Tallmadge &mdash;
        sits outside the documented history, added purely because multiple phrasings ("septic tank pumping,"
        "septic pumping," "septic tank cleaning") surfaced real volume there. Final 12 cities span only 76
        miles (Geneva&harr;Massillon) &mdash; a genuinely tight regional cluster, smaller than Texas or
        Oregon's spread, consistent with Scott's read that septic companies cover a real but bounded service
        radius rather than a whole state.
    </p>
    <p style="font-size:.88rem;line-height:1.7;">
        Setup: client <code>septic-partners-llc</code> under <code>scotts-agency</code>, hub &ldquo;Aurora,
        OH&rdquo; (the best real-volume city, not the domain's own un-measurable historical anchor), CTM
        number <code>(330) 366-8873</code> &rarr; Scott's cell (area code required a manual override after
        the automatic lookup refused to guess on an unverified match &mdash; confirmed 330 via a live search
        before overriding). WP chrome sync + delivery plugin install done in the same pass. Staged build:
        all 9 services for Aurora + <code>septic-tank-pumping</code> across the other 11 cities &mdash; 20
        pages.
    </p>
    <p style="font-size:.88rem;line-height:1.7;margin:0;">
        <strong>Validate &rarr; approve &rarr; publish: 19 of 20 live.</strong> Zero phone-mismatch issues.
        One page held back, <code>canton-oh_septic-tank-pumping</code> &mdash; bounced hazards&rarr;
        seasonal_guide on regeneration, the same unsupported-claim signature as all 6 prior held-back pages.
        <strong>Now 7 held-back pages across all 6 sites</strong> &mdash; a genuinely confirmed, recurring
        pattern spanning every niche built so far (foundation-repair, water-damage-restoration, med-spa
        &times;2, lawyer, septic), hitting both small towns and at least one major city (Portland). Worth a
        real dedicated investigation rather than continued one-off regeneration. <strong>All 6 Dove Valley
        domains now have an initial live PlusCities build</strong> &mdash; remaining work across the fleet:
        finish each site's full page set (87 more here, plus the other 5 sites' remaining pages), and
        investigate the 7 held-back pages.
    </p>
<?php endif; ?>

<?php lpc_admin_close(); ?>
