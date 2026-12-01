<?php
/**
 * includes/pluscities_soil_snapshot.php — "Soil & Foundation Snapshot" city
 * furniture, the 5th generated piece in this engine (alongside Area Map,
 * Housing Snapshot, Climate Chart, City Info) and the first that needed NO
 * new caching mechanism at all: unlike the others, there's no image to
 * rasterize — just a few real numbers from USDA's Soil Data Access API
 * (admin/infra/lib/soil_data.php), so the existing generic dataset cache
 * (pluscities_dataset_get(), includes/pluscities_research.php) already is
 * the whole cache layer for this piece.
 *
 * Same generate/render split every other furniture piece uses: ensure() is
 * allowed to fetch (called only from page creation + backfill), render() is
 * a cache READ ONLY (safe to call from the public sync endpoint) — it does
 * NOT call pluscities_dataset_get() directly, since that function fetches
 * on a cache miss; it reads the `datasets` row straight, same discipline
 * Area Map/Housing Snapshot's render functions use reading their own cache
 * files directly instead of re-deriving.
 *
 * Niche-gated like Climate Chart (climate_chart_ids) — a niche opts in via
 * wants_soil_snapshot, not global; starts true only for foundation-repair.
 */

/**
 * Real lookup (or cache hit), called only from page creation / backfill.
 * Gated on the niche's own wants_soil_snapshot flag, same as climate chart's
 * ensure function is gated on climate_chart_ids — a niche that hasn't opted
 * in shouldn't trigger a real SDA lookup for every city it touches.
 */
function pluscities_ensure_soil_snapshot(string $city_id, string $niche_id): array
{
    $niche = pluscities_niche_resolved($niche_id);
    if (empty($niche['wants_soil_snapshot'])) return ['ok' => false];

    require_once __DIR__ . '/../admin/infra/lib/soil_data.php';
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    $dataset = pluscities_dataset_get($city_id, 'soil_sda');
    return ['ok' => $dataset !== null];
}

/** Plain-English risk label + the one-line explanation, grounded only in the real classification. */
function pluscities_soil_snapshot_copy(string $risk): array
{
    switch ($risk) {
        case 'low':
            return ['label' => 'Low', 'text' => "This area's native soil has relatively low shrink-swell potential — it holds its volume fairly consistently through wet and dry seasons."];
        case 'high':
            return ['label' => 'High', 'text' => "This area's native soil has significant shrink-swell potential — it expands noticeably when wet and contracts when dry, a common driver of foundation movement over time."];
        default:
            return ['label' => 'Moderate', 'text' => "This area's native soil has moderate shrink-swell potential — real but less pronounced seasonal volume changes than the most expansive clay soils."];
    }
}

/**
 * A real sibling-city cross-reference, scoped entirely within this file per
 * explicit decision (2026-11-28): "the scope of the block should be kept
 * within the block if possible." Pure local comparison against already-
 * cached data — no new fetch, no new cache, no network call of its own.
 * Only returns a match when there's a genuinely live page to send a visitor
 * to; a soil match to a city with no real page (or only a draft) isn't
 * worth a dead/pointless link.
 *
 * @param array $client the full client record (needs target_cities + client_id)
 * @return array{city_id:string,city_label:string,url:string}|null
 */
function pluscities_soil_snapshot_sibling_match(array $client, string $city_id, string $service_key): ?array
{
    $st = pluscities_db()->prepare('SELECT values_json FROM datasets WHERE city_id = ? AND provider = ?');
    $st->execute([$city_id, 'soil_sda']);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $mukey = $row ? (json_decode((string) $row['values_json'], true)['mukey'] ?? null) : null;
    if (!$mukey) return null;

    $pageStmt = pluscities_db()->prepare(
        'SELECT slug FROM pages WHERE client_id = ? AND city_id = ? AND service_key = ? AND status = "live"'
    );
    $siblingStmt = pluscities_db()->prepare('SELECT values_json FROM datasets WHERE city_id = ? AND provider = ?');

    foreach (($client['target_cities'] ?? []) as $target) {
        $siblingId = $target['city_id'] ?? '';
        if ($siblingId === '' || $siblingId === $city_id) continue;

        $siblingStmt->execute([$siblingId, 'soil_sda']);
        $siblingRow = $siblingStmt->fetch(PDO::FETCH_ASSOC);
        if (!$siblingRow) continue;
        $siblingMukey = json_decode((string) $siblingRow['values_json'], true)['mukey'] ?? null;
        if ($siblingMukey !== $mukey) continue;

        $pageStmt->execute([$client['client_id'] ?? '', $siblingId, $service_key]);
        $slug = $pageStmt->fetchColumn();
        if (!$slug) continue; // real soil match, but no live page there to send anyone to

        $siblingLabel = function_exists('pluscities_city_label') ? pluscities_city_label($siblingId) : $siblingId;
        return ['city_id' => $siblingId, 'city_label' => $siblingLabel, 'url' => 'https://' . $client['domain'] . $slug];
    }
    return null;
}

/**
 * Cache-read only — reads the `datasets` row directly rather than calling
 * pluscities_dataset_get() (which would fetch on a miss). Returns '' for a
 * niche that hasn't opted in or a city with nothing generated yet, same
 * graceful no-op every other furniture piece uses.
 */
function pluscities_render_soil_snapshot(string $city_id, string $niche_id, array $client = [], string $service_key = ''): string
{
    if ($city_id === '' || $niche_id === '') return '';
    $niche = pluscities_niche_resolved($niche_id);
    if (empty($niche['wants_soil_snapshot'])) return '';

    $st = pluscities_db()->prepare('SELECT values_json FROM datasets WHERE city_id = ? AND provider = ?');
    $st->execute([$city_id, 'soil_sda']);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return '';
    $values = json_decode((string) $row['values_json'], true);
    if (!is_array($values) || empty($values['risk'])) return '';

    $copy = pluscities_soil_snapshot_copy((string) $values['risk']);
    $cityLabel = function_exists('pluscities_city_label') ? pluscities_city_label($city_id) : $city_id;

    $claySentence = is_numeric($values['clay_pct'] ?? null)
        ? ' Subsoil samples in this area run around ' . (int) round((float) $values['clay_pct']) . '% clay.'
        : '';

    $siblingSentence = '';
    if ($client && $service_key !== '') {
        $match = pluscities_soil_snapshot_sibling_match($client, $city_id, $service_key);
        if ($match) {
            $siblingSentence = ' <a href="' . htmlspecialchars($match['url']) . '">' . htmlspecialchars($match['city_label'])
                . '</a> sits on this same soil type, if you\'re comparing notes with a neighboring area.';
        }
    }

    // Neighborhood-level grounding (2026-12-01): the generated soil/geology
    // narrative was always single whole-city copy even though named
    // neighborhoods are already researched and cached for the same city (the
    // 'neighborhoods' fact-card topic, consumed elsewhere by City Info) — a
    // real content-depth gap found comparing against a competitor page that
    // splits its soil narrative by named neighborhood. No new fetch here
    // (same cache-read-only discipline as the sibling match above): we don't
    // have per-neighborhood soil data, so this only names real neighborhoods
    // honestly, rather than inventing per-neighborhood risk differences we
    // can't ground in anything.
    $neighborhoodSentence = '';
    $neighborhoodFacts = pluscities_fact_card_get_active('city', $city_id, 'neighborhoods');
    $neighborhoodClaim = $neighborhoodFacts ? trim((string) ($neighborhoodFacts[0]['claim'] ?? '')) : '';
    if ($neighborhoodClaim !== '') {
        $neighborhoodSentence = ' Soil behavior isn\'t perfectly uniform citywide: ' . rtrim($neighborhoodClaim, '.') . '.';
    }

    return '<section class="lpc-soil-snapshot lpc-fullbleed"><div class="lpc-band-inner">'
        . '<p class="lpc-eyebrow">Local Soil &amp; Foundation Risk</p>'
        . '<h3>What\'s Under ' . htmlspecialchars($cityLabel) . '</h3>'
        . '<div class="lpc-soil-snapshot-card">'
        . '<span class="lpc-soil-risk-badge lpc-soil-risk-' . htmlspecialchars((string) $values['risk']) . '">' . htmlspecialchars($copy['label']) . ' Shrink-Swell Risk</span>'
        . '<p>' . htmlspecialchars($copy['text']) . htmlspecialchars($claySentence) . htmlspecialchars($neighborhoodSentence) . $siblingSentence . '</p>'
        . '<p class="lpc-soil-snapshot-source">Source: USDA NRCS Soil Survey (Web Soil Survey / Soil Data Access)'
        . (!empty($values['soil_name']) ? ' — ' . htmlspecialchars((string) $values['soil_name']) : '') . '</p>'
        . '<p class="lpc-soil-snapshot-disclaimer">General public soil-survey data, not a substitute for a licensed on-site foundation inspection.</p>'
        . '</div></div></section>';
}

require_once __DIR__ . '/pluscities_visual_registry.php';
pluscities_register_visual('soil_snapshot', [
    // Drivers-equipped services anchor this at 'soils_geology' (a real
    // pickable block); legacy (pre-drivers) niches anchor it at
    // 'service_area' instead — see pluscities_render_page_visuals()'s
    // dispatch for how both are honored from one registration.
    'anchor' => 'soils_geology',
    'legacy_anchor' => 'service_area',
    'render' => fn(string $city_id, string $niche_id, string $service_key, array $client): string =>
        pluscities_render_soil_snapshot($city_id, $niche_id, $client, $service_key),
]);
