<?php
/**
 * admin/infra/lib/soil_data.php — USDA-NRCS Soil Data Access (SDA), the real
 * free government API behind the foundation-repair "Soil & Foundation
 * Snapshot" furniture piece (includes/pluscities_soil_snapshot.php). One
 * module per external service, per CLAUDE.md — no other caller should hit
 * sdmdataaccess.nrcs.usda.gov directly.
 *
 * Two real calls, confirmed live 2026-11-28 against real DFW coordinates
 * before this was wired into anything: a point (lng, lat — WKT order, not
 * lat/lng) resolves to a map-unit key (mukey) via SDA_Get_Mukey_from_
 * intersection_with_WktWgs84, then the mukey's dominant component/horizon
 * data (clay %, linear extensibility) is queried directly. Confirmed real
 * variance across nearby cities: Highland Village/Corinth (expansive clay,
 * LEP up to 4.5%, 42-50% clay) vs. Flower Mound (sandy loam, LEP 0.5-1.8%,
 * 8-25% clay), ~8 miles apart.
 */
require_once __DIR__ . '/http.php';

const SOIL_DATA_SDA_ENDPOINT = 'https://sdmdataaccess.nrcs.usda.gov/Tabular/post.rest';

/** One raw T-SQL query against SDA, same transport every caller below shares. */
function soil_data_sda_query(string $sql): ?array
{
    $r = infra_http('POST', SOIL_DATA_SDA_ENDPOINT, [
        'headers' => ['Content-Type' => 'application/json'],
        'body'    => json_encode(['format' => 'JSON', 'query' => $sql]),
        'timeout' => 20,
    ]);
    if ($r['error'] !== '' || $r['code'] !== 200 || !is_array($r['json'])) return null;
    return $r['json']['Table'] ?? null;
}

/** The map unit (soil polygon) covering one exact point. */
function soil_data_lookup_mukey(float $lat, float $lng): ?array
{
    $point = 'POINT(' . $lng . ' ' . $lat . ')'; // WKT is lng-then-lat, not lat-then-lng
    $sql = "SELECT TOP 1 mu.mukey, mu.muname FROM mapunit mu WHERE mu.mukey IN "
         . "(SELECT * FROM SDA_Get_Mukey_from_intersection_with_WktWgs84('" . $point . "'))";
    $rows = soil_data_sda_query($sql);
    if (!$rows || !isset($rows[0])) return null;
    return ['mukey' => (string) $rows[0][0], 'muname' => (string) $rows[0][1]];
}

/**
 * Every major component's (comppct_r >= 15%, the same "ignore minor
 * inclusions" convention SSURGO's own engineering interpretations use) real
 * clay %/linear-extensibility by horizon, for one map unit.
 * @return array<array{compname:string,comppct:int,depth_top:int,depth_bottom:int,lep:?float,clay:?float}>
 */
function soil_data_lookup_properties(string $mukey): array
{
    $sql = "SELECT c.compname, c.comppct_r, ch.hzdept_r, ch.hzdepb_r, ch.lep_r, ch.claytotal_r "
         . "FROM component c INNER JOIN chorizon ch ON c.cokey = ch.cokey "
         . "WHERE c.mukey = '" . $mukey . "' AND c.majcompflag = 'Yes' AND c.comppct_r >= 15 "
         . "ORDER BY c.comppct_r DESC, ch.hzdept_r ASC";
    $rows = soil_data_sda_query($sql) ?? [];
    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            'compname'     => (string) $row[0],
            'comppct'      => (int) $row[1],
            'depth_top'    => (int) $row[2],
            'depth_bottom' => (int) $row[3],
            'lep'          => is_numeric($row[4]) ? (float) $row[4] : null,
            'clay'         => is_numeric($row[5]) ? (float) $row[5] : null,
        ];
    }
    return $out;
}

/**
 * The one real call this feature actually needs: point in, a classified
 * shrink-swell read-out out. Thresholds are the standard NRCS linear-
 * extensibility bucketing (not invented): LEP < 3% low, 3-6% moderate,
 * > 6% high. Uses the SUBSOIL horizon (the deepest one with real LEP data,
 * typically where shrink-swell clay actually sits, not the thin topsoil) —
 * confirmed live this matches the horizon pattern seen across real DFW
 * lookups (e.g. Highland Village's Birome component: topsoil LEP 1.5%,
 * subsoil LEP 4.5% — the subsoil number is the one that actually matters for
 * a foundation sitting below grade).
 *
 * @return array{ok:bool,mukey:?string,soil_name:?string,clay_pct:?float,lep:?float,risk:?string,msg:string}
 */
function soil_data_shrink_swell_snapshot(float $lat, float $lng): array
{
    $fail = fn(string $msg) => ['ok' => false, 'mukey' => null, 'soil_name' => null, 'clay_pct' => null, 'lep' => null, 'risk' => null, 'msg' => $msg];

    $mu = soil_data_lookup_mukey($lat, $lng);
    if (!$mu) return $fail('No SSURGO map unit found for this location.');

    $components = soil_data_lookup_properties($mu['mukey']);
    if (!$components) return $fail('No component/horizon data for this map unit.');

    // The dominant (highest comppct) component's deepest horizon that actually
    // carries a real LEP value — later/deeper horizons over 20" are where
    // expansive clay typically shows up, not the thin topsoil.
    $dominant = $components[0]['compname'];
    $best = null;
    foreach ($components as $row) {
        if ($row['compname'] !== $dominant || $row['lep'] === null) continue;
        if ($best === null || $row['depth_top'] > $best['depth_top']) $best = $row;
    }
    if ($best === null) return $fail('Dominant component has no linear-extensibility data.');

    $lep = $best['lep'];
    $risk = $lep < 3.0 ? 'low' : ($lep <= 6.0 ? 'moderate' : 'high');

    return [
        'ok' => true, 'mukey' => $mu['mukey'], 'soil_name' => $mu['muname'],
        'clay_pct' => $best['clay'], 'lep' => $lep, 'risk' => $risk, 'msg' => '',
    ];
}
