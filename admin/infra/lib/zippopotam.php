<?php
/**
 * admin/infra/lib/zippopotam.php — reverse city->ZIP lookup via Zippopotam.us
 * (api.zippopotam.us), a free, no-key, no-rate-limit public API built from
 * GeoNames' public-domain US postal code dataset. Deterministic, government-
 * sourced data, not a search result or an AI claim — same trust tier as
 * census_acs/soil_sda's own dataset providers, none of which need a fact-card
 * citation because the provider itself IS the citation.
 *
 * Confirmed live 2026-12-23: /us/{state}/{city} returns every real ZIP
 * assigned to that place name (Akron, OH -> 30+ codes; Aurora, OH -> the
 * single real 44202), not a point/radius guess around a centroid — the
 * right shape for "every ZIP in this city," not "ZIPs near this city."
 *
 * Known quirk, also confirmed live: GeoNames' underlying place names are
 * inconsistent for "Mc"-prefixed cities — McKinney, TX only resolves as
 * "Mc Kinney" (with a space), while McAllen, TX resolves fine with no space
 * at all. Not a predictable rule either way, so this is handled as a single
 * literal retry on a 404, not a general spelling-normalization layer.
 */

require_once __DIR__ . '/http.php';

function infra_zippopotam_fetch(string $city, string $state_abbr): ?array
{
    $url = 'https://api.zippopotam.us/us/' . rawurlencode(strtolower($state_abbr))
        . '/' . rawurlencode($city);
    $res = infra_http('GET', $url, ['timeout' => 10]);
    if ($res['code'] !== 200 || $res['raw'] === '') return null;
    $json = json_decode($res['raw'], true);
    return (is_array($json) && !empty($json['places'])) ? $json : null;
}

/**
 * All real USPS ZIP codes assigned to one city, by place name — not a
 * geographic point/radius guess, so a city with ZIPs spread unevenly around
 * its centroid still gets its own real set. Returns null on any failure
 * (network, non-200, no match, zero codes) so pluscities_dataset_get() never
 * caches a false negative — same contract every other dataset fetch branch
 * already follows.
 */
function infra_zippopotam_zips_for_city(string $city, string $state_abbr): ?array
{
    if ($city === '' || $state_abbr === '') return null;

    $json = infra_zippopotam_fetch($city, $state_abbr);
    if ($json === null && preg_match('/^(Mc|Mac)([A-Z].*)$/', $city, $m)) {
        // The one retry this function makes — see the file-level doc comment.
        $json = infra_zippopotam_fetch($m[1] . ' ' . $m[2], $state_abbr);
    }
    if ($json === null) return null;

    $zips = [];
    foreach ($json['places'] as $place) {
        $zip = trim((string) ($place['post code'] ?? ''));
        if ($zip !== '') $zips[] = $zip;
    }
    $zips = array_values(array_unique($zips));
    sort($zips);
    return $zips ?: null;
}
