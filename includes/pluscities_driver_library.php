<?php
/**
 * includes/pluscities_driver_library.php — the shared, platform-wide list of
 * "drivers" (docs/pluscities-niche-to-page-architecture.md). A driver is one
 * local-fact source, reusable by any niche: one city-pool block type, one
 * real data source (a dataset provider or a research topic), and optionally
 * one furniture "visual" it can produce.
 *
 * This is the one place that previously lived as 3 separate, niche-flag-
 * shaped mechanisms (wants_soil_snapshot, climate_chart_ids +
 * PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS, "housing_stock block present ->
 * Housing Snapshot furniture renders") — those still exist underneath
 * (pluscities_ensure_X()/pluscities_render_X() per piece, unchanged), but a
 * niche's own driver list (services[].drivers[]) now decides which single
 * visual actually shows, instead of each piece deciding independently.
 *
 * Pure, side-effect-free functions — no DB writes, safe to call from
 * anywhere (preview UI, the hard gate in pluscities_create_page(), the bulk
 * CLI's pre-check). Never add a driver for one niche only — see
 * docs/pluscities-niche-to-page-architecture.md.
 */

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
        'neighborhoods' => ['block' => 'neighborhoods', 'source' => ['type' => 'research', 'topic' => 'neighborhoods'],  'visual' => null],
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
            $oldSlug = PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS[$niche_id] ?? null;
            if ($oldSlug === null) return false; // niche not mapped to an old-system chart folder yet
            $provider = 'noaa_climate:' . $oldSlug;
        } elseif ($provider === 'soil_sda') {
            require_once __DIR__ . '/../admin/infra/lib/soil_data.php';
        }
        return (bool) pluscities_dataset_get($city_id, $provider);
    }

    // Research-type driver: an active OR pending card already answers this
    // (pending = auto-researched but not yet confirmed via page approval —
    // still usable to build the page, see docs/pluscities-niche-to-page-
    // architecture.md's research-automation addendum). If nothing exists yet
    // at all, try to auto-research it live right now rather than skipping —
    // the one change that fixes every page-build path at once, since both
    // the bulk wizard and the single Add Page flow already resolve through
    // this function. Every failure inside pluscities_fact_card_ensure()
    // degrades to null, i.e. the exact same skip behavior as before this
    // existed.
    $topic = $row['source']['topic'];
    if (pluscities_fact_card_get_any('city', $city_id, $topic)) return true;
    $entry = pluscities_research_catalog()[$topic] ?? null;
    if (empty($entry['query_template'])) return false; // not wired for automation yet — same as today
    return pluscities_fact_card_ensure($city_id, $topic, $entry['query_template'], $entry['claim_hint'] ?? '') !== null;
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
 * the climate chart AND the soil snapshot simultaneously. For a LEGACY
 * service (no drivers[] authored), this falls back to that exact old
 * independent-gating behavior, unchanged — every non-adopting niche's
 * render output is provably identical to before this function existed. For
 * a drivers-equipped service, only the visual(s) in the resolved
 * visual_plan render, at most 1 (or 2 if the service is flagged
 * dual_visual) — see pluscities_resolve_page_drivers().
 */
function pluscities_render_page_visuals(string $anchor_block_type, string $niche_id, string $service_key, string $city_id, array $client): string
{
    $plan = pluscities_resolve_page_drivers($niche_id, $service_key, $city_id);
    if ($plan['legacy']) {
        $html = '';
        if ($anchor_block_type === 'housing_stock') $html .= pluscities_render_housing_chart($city_id, $client['domain'] ?? '');
        if ($anchor_block_type === 'climate_data')  $html .= pluscities_render_climate_chart($city_id, $niche_id, $client['domain'] ?? '');
        if ($anchor_block_type === 'service_area')  $html .= pluscities_render_soil_snapshot($city_id, $niche_id, $client, $service_key);
        return $html;
    }

    // Visual key -> the block type it's anchored to for a drivers-equipped
    // service. soil_snapshot moves from 'service_area' (the legacy anchor)
    // to 'soils_geology', since that's now a real pickable block rather than
    // furniture-only — same "housing_stock anchors housing_chart" pattern
    // the other two visuals already use.
    $visualAnchors = ['housing_chart' => 'housing_stock', 'climate_chart' => 'climate_data', 'soil_snapshot' => 'soils_geology'];
    $html = '';
    foreach ($plan['visual_plan'] as $visualKey) {
        if (($visualAnchors[$visualKey] ?? null) !== $anchor_block_type) continue;
        switch ($visualKey) {
            case 'housing_chart': $html .= pluscities_render_housing_chart($city_id, $client['domain'] ?? ''); break;
            case 'climate_chart': $html .= pluscities_render_climate_chart($city_id, $niche_id, $client['domain'] ?? ''); break;
            case 'soil_snapshot': $html .= pluscities_render_soil_snapshot($city_id, $niche_id, $client, $service_key); break;
        }
    }
    return $html;
}
