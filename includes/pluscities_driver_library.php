<?php
/**
 * includes/pluscities_driver_library.php — the shared, platform-wide map of
 * "drivers": one city-pool block type, tied to one real data source (a
 * dataset provider or a research topic), and optionally one furniture
 * "visual" it can produce.
 *
 * Narrowed 2026-12-05 (Block Library redesign step 4): this used to ALSO
 * back a per-service override system (services[].drivers[]) that let 3
 * niches pick which single visual shows and override block composition —
 * retired once Block Library's Service Overrides gave every niche that
 * same precision the plain way. What's left is just the one real job every
 * niche still needs: pluscities_block_has_real_data() — "does real data
 * actually exist for this city, for this block" — the safety net that
 * stops an always-on block from showing empty/invented content. This isn't
 * a ranking or selection decision, just basic content honesty, so it
 * stayed when the rest of the mechanism didn't.
 *
 * Pure, side-effect-free functions — no DB writes, safe to call from
 * anywhere.
 */

require_once __DIR__ . '/pluscities_visual_registry.php';

function pluscities_driver_library(): array
{
    return [
        'soil'          => ['block' => 'soils_geology', 'source' => ['type' => 'dataset',  'provider' => 'soil_sda'],       'visual' => 'soil_snapshot'],
        // 'noaa_climate' here is a placeholder the function below resolves
        // to the real, niche-specific cache key (noaa_climate:{old_slug}) —
        // the NOAA dataset is cached per (city, old-system niche slug), not
        // a flat per-city value, same as pluscities_ensure_climate_chart()
        // already has to account for.
        'climate'       => ['block' => 'climate_data',  'source' => ['type' => 'dataset',  'provider' => 'noaa_climate'],  'visual' => 'climate_chart'],
        'house-age'     => ['block' => 'housing_stock', 'source' => ['type' => 'dataset',  'provider' => 'census_acs'],    'visual' => 'housing_chart'],
        // Research-type drivers use the REAL topic name the research system
        // expects (PLUSCITIES_TOPIC_EXPIRY_MONTHS in includes/pluscities_
        // research.php) — note 'hoa' and 'seasons', not the block's own type
        // name ('hoa_rules'/'seasonal_guide'). That mismatch is a real,
        // pre-existing bug in pluscities_regenerate_block() (see Step 7 of
        // the architecture doc) — this library intentionally carries the
        // CORRECT topic so fixing that lookup can reuse this same map.
        'permits'       => ['block' => 'permits',       'source' => ['type' => 'research', 'topic' => 'permits'],        'visual' => null],
        'hoa'           => ['block' => 'hoa_rules',     'source' => ['type' => 'research', 'topic' => 'hoa'],            'visual' => null],
        'seasons'       => ['block' => 'seasonal_guide','source'  => ['type' => 'research', 'topic' => 'seasons'],        'visual' => null],
        'hazards'       => ['block' => 'hazards',       'source' => ['type' => 'research', 'topic' => 'hazards'],        'visual' => null],
        // 'dataset', not 'research' — the real neighborhoods block stopped
        // reading the 'neighborhoods' fact-card topic 2026-12-22 (commit
        // 9d4bdabd) in favor of real per-city ZIP/landmark data
        // (includes/pluscities_writer.php's pluscities_local_area_client_
        // facts(), 'landmarks' + 'zip_codes' providers) — this entry was left
        // pointed at the abandoned path until fixed 2026-12-23. 'landmarks'
        // specifically (not 'zip_codes'): pluscities_dataset_get() never
        // live-fetches 'landmarks' on a cache miss (only an explicit research
        // action writes it), matching this function's own "cache READ ONLY,
        // never triggers new research" contract; 'zip_codes' DOES live-fetch
        // on a miss (admin/infra/lib/zippopotam.php), which would violate it.
        'neighborhoods' => ['block' => 'neighborhoods', 'source' => ['type' => 'dataset', 'provider' => 'landmarks'],  'visual' => null],
        'utilities'     => ['block' => 'utilities',     'source' => ['type' => 'research', 'topic' => 'utilities'],      'visual' => null],
    ];
}

/**
 * Reverse map, block_type -> driver_key. Two driver keys claiming the same
 * block_type is a real authoring hazard (ambiguous which angle/visual
 * wins) — logged loudly rather than silently letting the last one win, same
 * "don't paper over a real conflict" discipline as pluscities_niche_
 * resolved()'s own whitelist caution.
 */
function pluscities_driver_block_type_index(): array
{
    $out = [];
    foreach (pluscities_driver_library() as $key => $row) {
        if (isset($out[$row['block']])) {
            error_log("pluscities_driver_library(): block '{$row['block']}' claimed by both '{$out[$row['block']]}' and '$key'");
            continue;
        }
        $out[$row['block']] = $key;
    }
    return $out;
}

/**
 * Does real data exist for this driver, for this city, today? Dataset type:
 * a real cache-read-or-fetch (pluscities_dataset_get() — same function every
 * dataset-backed block/furniture piece already uses). Research type: cache
 * READ ONLY (pluscities_fact_card_get_active()) — a topic with no active
 * card just means research hasn't run yet for this city, same as today;
 * this function never triggers new research.
 *
 * $niche_id is only consulted for the 'climate' driver (its dataset cache
 * key is niche-specific — see PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS); every
 * other driver ignores it.
 */
function pluscities_driver_has_real_data(string $driver_key, string $city_id, string $niche_id = ''): bool
{
    $row = pluscities_driver_library()[$driver_key] ?? null;
    if ($row === null) return false; // unknown driver key — author error, treat as no data

    if ($row['source']['type'] === 'dataset') {
        $provider = $row['source']['provider'];
        if ($provider === 'noaa_climate') {
            $provider = 'noaa_climate:' . pluscities_climate_chart_folder($niche_id);
        } elseif ($provider === 'soil_sda') {
            require_once __DIR__ . '/../admin/infra/lib/soil_data.php';
        }
        return (bool) pluscities_dataset_get($city_id, $provider);
    }

    return (bool) pluscities_fact_card_get_active('city', $city_id, $row['source']['topic']);
}

/**
 * Same question, asked by block_type instead of driver_key — used by the
 * always-on-block degrade (pluscities_create_page()) and the render-loop
 * de-duplication (pluscities_render_page_visuals()). A block type with no
 * driver-library mapping fails OPEN (true, unconditional) — this is what
 * makes the always-on degrade safe to add: nothing changes for a block type
 * nobody's mapped yet.
 */
function pluscities_block_has_real_data(string $block_type, string $city_id, string $niche_id = ''): bool
{
    $driverKey = pluscities_driver_block_type_index()[$block_type] ?? null;
    if ($driverKey === null) return true;
    return pluscities_driver_has_real_data($driverKey, $city_id, $niche_id);
}

/**
 * The ONE place that decides which furniture visual renders at a given
 * anchor block, called identically from both admin/pluscities_sync.php (the
 * real production renderer) and admin/pluscities_page_styling.php (the
 * admin preview) — previously each hardcoded its own 3 independent
 * per-visual-type conditions, so a page could show the housing chart AND
 * the climate chart AND the soil snapshot simultaneously, with no single
 * place deciding that on purpose.
 *
 * Simplified 2026-12-05 (Block Library redesign step 4): every registered
 * visual is independently gated (each checks its own niche/city data
 * internally) and dispatched purely by matching this anchor — the same
 * behavior every niche has always had. A separate "driver-authoritative"
 * mode used to let 3 niches' services pick a different, capped subset of
 * visuals per service; retired once step 3's Service Overrides (Block
 * Library) made that same per-service precision available the plain way
 * every other niche already gets it — by simply not including the anchor
 * block on that service's pages at all, rather than a second visual-
 * selection layer on top. See docs/pluscities-block-library-redesign.md.
 *
 * Bug found+fixed 2026-12-05, same day: soil_snapshot is the one visual
 * with BOTH a real anchor ('soils_geology') and a legacy_anchor
 * ('service_area', from before 'soils_geology' existed as a real block
 * type) — an initial version of this simplification always preferred
 * legacy_anchor whenever it was set, which matched on 'service_area' for
 * EVERY niche regardless and silently stopped rendering Soil Snapshot
 * entirely on foundation-repair's real, already-live pages (the one niche
 * that actually uses 'soils_geology'). Fixed by resolving the niche once
 * and preferring the real anchor whenever it's actually in that niche's
 * block catalog — a plain, static pool-membership check, not a per-service
 * resolution step — falling back to legacy_anchor only for a niche whose
 * catalog never had the real anchor type at all. Confirmed against a real
 * existing page (test7/keller-tx/foundation-repair): Soil Snapshot renders
 * again at 'soils_geology', climate/housing charts unaffected (neither
 * carries a legacy_anchor, so this fix changes nothing for them).
 */
function pluscities_render_page_visuals(string $anchor_block_type, string $niche_id, string $service_key, string $city_id, array $client): string
{
    $registry = pluscities_visual_registry();
    $niche = pluscities_niche_resolved($niche_id);
    $nicheCatalog = array_merge($niche['city_blocks'] ?? [], $niche['always_city_blocks'] ?? []);
    $html = '';
    foreach ($registry as $def) {
        $effectiveAnchor = $def['anchor'];
        if (!empty($def['legacy_anchor']) && !in_array($def['anchor'], $nicheCatalog, true)) {
            $effectiveAnchor = $def['legacy_anchor'];
        }
        if ($effectiveAnchor !== $anchor_block_type) continue;
        $html .= ($def['render'])($city_id, $niche_id, $service_key, $client);
    }
    return $html;
}
