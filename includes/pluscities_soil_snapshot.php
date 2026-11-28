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
 * Cache-read only — reads the `datasets` row directly rather than calling
 * pluscities_dataset_get() (which would fetch on a miss). Returns '' for a
 * niche that hasn't opted in or a city with nothing generated yet, same
 * graceful no-op every other furniture piece uses.
 */
function pluscities_render_soil_snapshot(string $city_id, string $niche_id): string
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

    return '<section class="lpc-soil-snapshot lpc-fullbleed"><div class="lpc-band-inner">'
        . '<p class="lpc-eyebrow">Local Soil &amp; Foundation Risk</p>'
        . '<h3>What\'s Under ' . htmlspecialchars($cityLabel) . '</h3>'
        . '<div class="lpc-soil-snapshot-card">'
        . '<span class="lpc-soil-risk-badge lpc-soil-risk-' . htmlspecialchars((string) $values['risk']) . '">' . htmlspecialchars($copy['label']) . ' Shrink-Swell Risk</span>'
        . '<p>' . htmlspecialchars($copy['text']) . htmlspecialchars($claySentence) . '</p>'
        . '<p class="lpc-soil-snapshot-source">Source: USDA NRCS Soil Survey (Web Soil Survey / Soil Data Access)'
        . (!empty($values['soil_name']) ? ' — ' . htmlspecialchars((string) $values['soil_name']) : '') . '</p>'
        . '<p class="lpc-soil-snapshot-disclaimer">General public soil-survey data, not a substitute for a licensed on-site foundation inspection.</p>'
        . '</div></div></section>';
}
