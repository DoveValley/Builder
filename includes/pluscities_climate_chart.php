<?php
/**
 * includes/pluscities_climate_chart.php — "Rainfall vs. Average", Phase 4 of
 * the bland-vs-reference-sites plan (see /root/.claude/plans/crispy-napping-
 * meerkat.md at the time this was built — Safety Toolkit/Area Map/Data Chart
 * were Phases 1-3). A real NOAA-sourced chart comparing one city's annual
 * rainfall against its state and the US average — the exact chart
 * baileyrestoration.com's homepage shows with real validated numbers
 * (Provo, UT: 17.2in vs 13.5in state vs 30.3in US).
 *
 * This is ONE bespoke chart ported from the old site-building system's
 * generic bars/compare/timeline engine (plugins/image-data-chart/), not a
 * generic multi-chart-type engine in PlusCities — same "one bespoke thing"
 * discipline as includes/pluscities_data_chart.php's Housing Snapshot.
 *
 * Reuses the old engine directly rather than re-deriving its logic —
 * docs/lpc-vs-site-factory-boundary.md §3 already blesses plugins/image-
 * data-chart/* as "pure data-in/image-out rendering engines, zero
 * dependency on fleet.db or any fleet session state," already reused
 * directly by LPC's own code the same way:
 *   - plugins/image-data-chart/charts.php's city_chart_compare_series() /
 *     city_chart_compare_summary() / city_chart_text() / city_chart_article()
 *     — pure functions, no side effects, required directly below.
 *   - plugins/image-data-chart/providers/datasets.py (via lpc_bridge.py) —
 *     stdlib-only Python, fetches NOAA Climate Normals + Climate-at-a-Glance
 *     statewide averages, each independently cached under cache/.
 *   - plugins/image-data-chart/draw.php's city_chart_svg_compare() — ported
 *     below as pluscities_climate_chart_svg() rather than required directly,
 *     since it needs PlusCities' own theme, not the old system's $data
 *     global.
 *
 * The ONE new piece of old-system coupling here: pluscities_ensure_climate_
 * chart() reads one chart's definition JSON (plugins/image-data-chart/
 * niches/{old_slug}/{chart_id}.json) directly, at GENERATION time only
 * (never at serve time — pluscities_render_climate_chart() only ever reads
 * PlusCities' own cache). This is read-only static config, generation-time
 * only, same risk class as the already-blessed engine-file reuse above —
 * not copied into the niche blueprint, because copying would duplicate the
 * exact kind of tuned 'fetch' declaration that datasets.py's own
 * chart_fetch_decls() comment documents breaking once already (silently
 * dropping the 'benchmark' sub-block).
 *
 * City-level furniture, keyed on (city_id, chart_id) — NOT shared across
 * niches the way Area Map is, since different niches may pick different
 * chart_ids for the same city. See pluscities_dataset_get()'s
 * 'noaa_climate:{old_niche_slug}' provider branch (includes/pluscities_
 * research.php) for the matching cache-collision reasoning on the
 * datasets-table side.
 */

require_once __DIR__ . '/pluscities_area_map.php'; // pluscities_area_map_rasterise(), ..._convert_bin()
require_once BASE_DIR . '/plugins/image-data-chart/charts.php'; // city_chart_compare_series() etc — pure functions, already blessed for direct reuse

const PLUSCITIES_CLIMATE_CHART_THEME = ['bg' => '#f4f7fa', 'ink' => '#12314f', 'accent' => '#1f78d1', 'muted' => '#6b7f95'];

/** PlusCities niche_id -> the old system's niche-folder slug. These strings
 *  were never meant to match 1:1 (e.g. "water-damage-restoration" vs
 *  "water-restoration") — hand-authored, one niche at a time, same rollout
 *  discipline as Safety Toolkit. */
const PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS = [
    'water-damage-restoration' => 'water-restoration',
    // HVAC has no exact-named old-system folder (the old system never built
    // one) — mapped to appliance-repair, the closest existing niche: AC
    // strain in extreme heat (hot_days) is at least as relevant to an HVAC
    // business as to generic appliance repair. appliance-repair's only
    // 'compare'-type chart (water_hardness) uses a low-coverage AI-research
    // mechanism incompatible with this NOAA/Census automated pipeline, so
    // 'hot_days' ('bars' type) is used instead — see pluscities_climate_
    // chart_svg_bars().
    'hvac' => 'appliance-repair',
    // Foundation-repair has no old-system folder of its own either — mapped
    // to water-restoration, since foundation movement is driven by the same
    // soil-moisture cycles (clay shrink-swell from rain/drought) that
    // water-restoration's chart set already covers, and every one of
    // foundation-repair's configured climate_chart_ids (rainfall_vs_average,
    // avg_temp_monthly, freeze_days, wet_days, heavy_rain_days,
    // flood_decades) already has a definition in that folder — found missing
    // 2026-11-29, the niche was built 2026-11-28 without this entry added.
    'foundation-repair' => 'water-restoration',
];

/**
 * Which chart-definition folder a niche's charts actually live in. Falls
 * back to the niche's own id (added 2026-12-05, for the Data Charts admin
 * screen) rather than null, so assigning a chart to any niche NOT in the
 * table above just works — it gets its own dedicated folder on first use
 * instead of silently rendering nothing (the exact bug this table caused
 * for foundation-repair once already, see platform_info.php's Roadmap tab,
 * 2026-11-29). The hand-mapped entries above are untouched and still take
 * priority, so nothing changes for the 3 niches already using them.
 */
function pluscities_climate_chart_folder(string $niche_id): string
{
    return PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS[$niche_id] ?? $niche_id;
}

/**
 * Which chart_id(s) render at the housing_stock anchor instead of the
 * usual climate_data one — added 2026-12-05 (Block Library redesign step
 * 2) when the old bespoke Housing Snapshot (Census stat tiles,
 * includes/pluscities_data_chart.php, now deleted) was retired in favor of
 * reusing this same shared chart engine for housing content too, so there
 * is genuinely one mechanism for every data-driven chart, not two. Still
 * just an entry in a niche's ordinary climate_chart_ids list — this
 * constant only decides WHERE on the page it renders, same split
 * pluscities_render_climate_chart()/pluscities_render_housing_chart()
 * below implement.
 */
const PLUSCITIES_HOUSING_ANCHORED_CHART_IDS = ['homes_by_decade'];

function pluscities_climate_chart_paths(string $city_id, string $chart_id): array
{
    $base = PLUSCITIES_UPLOADS_DIR . 'climate_charts/' . $city_id . '_' . $chart_id;
    return [
        'svg'  => $base . '.svg',
        'webp' => $base . '.webp',
        'json' => $base . '.json',
        'url'  => PLUSCITIES_UPLOADS_URL . 'climate_charts/' . $city_id . '_' . $chart_id,
    ];
}

/**
 * Shells out to the old system's lpc_bridge.py for ONE city's full set of
 * NOAA-backed figures for a niche (every chart that niche declares, not
 * just one — chart_fetch_decls() already batches them, so a second chart
 * type added later needs zero new fetch). Wrapped in a hard `timeout` and
 * set_time_limit(0): datasets.py's own _get() retries each URL 3x with
 * backoff (worst case ~155s for ONE url), and this chart needs two
 * independent provider calls — far beyond Area Map's 15s cURL timeout,
 * which isn't a reusable precedent for this subprocess's real worst case.
 * A timeout is a normal "couldn't fetch this time" failure, same as Area
 * Map's "no converter, no network — no chart" rule, never fatal.
 *
 * @return array{updates:array,problems:array}|null
 */
function pluscities_climate_chart_shell_fetch(array $city, string $old_niche_slug): ?array
{
    $lat = $city['lat'] ?? null;
    $lng = $city['lng'] ?? null;
    if (!is_numeric($lat) || !is_numeric($lng)) return null;

    $cityPayload = [
        'lat'   => (float) $lat,
        'lng'   => (float) $lng,
        'state' => (string) ($city['state'] ?? ''),
        'city'  => (string) ($city['city'] ?? ''),
        'SS'    => (string) ($city['ss'] ?? ''),
    ];
    $req = json_encode(['city' => $cityPayload, 'niche' => $old_niche_slug]);
    if ($req === false) return null;

    $bridgePath = BASE_DIR . '/plugins/image-data-chart/providers/lpc_bridge.py';
    if (!is_file($bridgePath)) return null;

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $prevLimit = (int) ini_get('max_execution_time');
    // This runs only from page-creation/backfill, never the public sync
    // endpoint — a long-running subprocess here is the same tradeoff
    // admin/new_niche_rewrite.php and admin/multisite_api.php already make
    // for their own long python3 calls.
    set_time_limit(0);

    $proc = @proc_open('timeout 90 python3 ' . escapeshellarg($bridgePath), $descriptors, $pipes);
    if (!is_resource($proc)) {
        set_time_limit($prevLimit);
        return null;
    }

    fwrite($pipes[0], $req);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    stream_get_contents($pipes[2]); // drain stderr, discard — problems[] already carries user-facing failures
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    set_time_limit($prevLimit);

    if ($exitCode !== 0 || $out === false || trim($out) === '') return null;
    $decoded = json_decode($out, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Direct port of plugins/image-data-chart/draw.php's city_chart_svg_compare()
 * — same geometry, same horizontal-bar-with-track layout — with PlusCities'
 * own fixed neutral theme instead of a per-site $theme (this image is shared
 * platform-wide by city+chart_id, not branded per client, same reasoning as
 * Area Map's fixed palette).
 *
 * @param array $series ['values'=>float[],'labels'=>string[],'source'=>string,'highlight'=>int]
 */
/**
 * Wraps a (possibly multi-source, " · "-joined) citation across lines
 * instead of letting it run off a fixed-width SVG canvas — confirmed live:
 * a compare chart's combined sources ran to 113 characters for a real city
 * (Bedford, TX), clipped off the right edge of the card before this existed.
 * Shared by both chart-type renderers below.
 *
 * @return string[] each already prefixed "Source: " on the first line
 */
function pluscities_climate_chart_wrap_source(string $src, int $maxLen = 95): array
{
    $src = trim($src);
    if ($src === '') return [];
    $lines = [];
    $cur = '';
    foreach (explode(' · ', $src) as $seg) {
        $candidate = $cur === '' ? $seg : $cur . ' · ' . $seg;
        if (strlen($candidate) > $maxLen && $cur !== '') {
            $lines[] = $cur;
            $cur = $seg;
        } else {
            $cur = $candidate;
        }
    }
    if ($cur !== '') $lines[] = $cur;
    $lines[0] = 'Source: ' . $lines[0];
    return $lines;
}

function pluscities_climate_chart_svg_compare(string $title, array $series, array $def): string
{
    $vals = $series['values'];
    $labels = $series['labels'];
    if (count($vals) < 2) return '';

    $theme  = PLUSCITIES_CLIMATE_CHART_THEME;
    $bg = $theme['bg']; $ink = $theme['ink']; $accent = $theme['accent']; $muted = $theme['muted'];
    $unit = (string) ($def['unit'] ?? '');
    $hl   = (int) ($series['highlight'] ?? 0);

    $n = count($vals);
    $rowH = 62;
    $W = 900;
    $padL = 34; $padR = 34; $padT = 96;

    $srcLines = pluscities_climate_chart_wrap_source((string) ($series['source'] ?? ''));
    $srcBlockH = $srcLines ? (count($srcLines) * 20 + 16) : 0;
    $H = $padT + $n * $rowH + 40 + $srcBlockH;
    $labelW = 250;
    $trackX = $padL + $labelW;
    $trackW = $W - $trackX - $padR - 110;
    $max = max(max($vals), 0.0001);

    $esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $fmt = fn($x) => rtrim(rtrim(number_format($x, 1), '0'), '.');

    $o = [];
    $o[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $W . ' ' . $H . '" width="' . $W . '" height="' . $H . '" role="img">';
    $o[] = '<defs>'
         . '<linearGradient id="cbg2" x1="0" y1="0" x2="0" y2="1">'
         . '<stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="' . $esc($bg) . '"/></linearGradient>'
         . '<linearGradient id="hbar" x1="0" y1="0" x2="1" y2="0">'
         . '<stop offset="0" stop-color="' . $esc($ink) . '"/><stop offset="1" stop-color="' . $esc($accent) . '"/></linearGradient>'
         . '</defs>';
    $o[] = '<rect width="' . $W . '" height="' . $H . '" fill="url(#cbg2)"/>';
    $o[] = '<rect x="0" y="0" width="' . $W . '" height="6" fill="' . $esc($accent) . '" fill-opacity=".9"/>';
    $o[] = '<text x="' . $padL . '" y="46" font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="25" font-weight="700" fill="'
         . $esc($ink) . '">' . $esc($title) . '</text>';

    $summary = city_chart_compare_summary($series, $def);
    if ($summary !== '') {
        $o[] = '<text x="' . $padL . '" y="74" font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="18" font-weight="600" fill="'
             . $esc($accent) . '">' . $esc($summary) . '</text>';
    }

    foreach ($vals as $i => $v) {
        $y = $padT + $i * $rowH;
        $bw = max(($v / $max) * $trackW, 3);
        $isSelf = $i === $hl;

        $o[] = '<text x="' . ($trackX - 16) . '" y="' . ($y + 30) . '" text-anchor="end"'
             . ' font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="18" font-weight="'
             . ($isSelf ? '700' : '500') . '" fill="' . $esc($isSelf ? $ink : $muted) . '">'
             . $esc($labels[$i] ?? '') . '</text>';

        $o[] = '<rect x="' . $trackX . '" y="' . ($y + 10) . '" width="' . $trackW . '" height="30" rx="15" fill="'
             . $esc($muted) . '" fill-opacity=".10"/>';
        $o[] = '<rect x="' . $trackX . '" y="' . ($y + 10) . '" width="' . round($bw, 1) . '" height="30" rx="15" fill="'
             . ($isSelf ? 'url(#hbar)' : $esc($muted)) . '"' . ($isSelf ? '' : ' fill-opacity=".42"') . '/>';
        $o[] = '<text x="' . round($trackX + $bw + 14, 1) . '" y="' . ($y + 31) . '"'
             . ' font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="19" font-weight="700" fill="'
             . $esc($isSelf ? $ink : $muted) . '">' . $esc($fmt($v) . ($unit !== '' ? ' ' . $unit : '')) . '</text>';
    }

    foreach ($srcLines as $li => $line) {
        $ly = $H - 22 - (count($srcLines) - 1 - $li) * 20;
        $o[] = '<text x="' . $padL . '" y="' . $ly . '" font-family="system-ui,-apple-system,Segoe UI,sans-serif"'
             . ' font-size="14" fill="' . $esc($muted) . '">' . $esc($line) . '</text>';
    }
    $o[] = '<rect x="2" y="2" width="' . ($W - 4) . '" height="' . ($H - 4) . '" rx="16" fill="none" stroke="'
         . $esc($accent) . '" stroke-opacity=".55" stroke-width="4"/>';
    $o[] = '</svg>';
    return implode("\n", $o);
}

/**
 * A direct port of plugins/image-data-chart/draw.php's city_chart_svg()
 * (the plain-bars branch) — a month-by-month (or decade-by-decade) bar
 * chart, e.g. "Days above 90°F each month". Covers niches whose only
 * NOAA-backed chart isn't a 'compare' type (e.g. HVAC's hot_days) — most of
 * plugins/image-data-chart's own niche folders only have 'bars' charts;
 * 'compare' (what rainfall_vs_average uses) is the exception, not the rule.
 */
function pluscities_climate_chart_svg_bars(string $title, array $series, array $def): string
{
    $vals = $series['values'];
    $labels = $series['labels'];
    if (!$vals) return '';

    $theme  = PLUSCITIES_CLIMATE_CHART_THEME;
    $bg = $theme['bg']; $ink = $theme['ink']; $accent = $theme['accent']; $muted = $theme['muted'];
    $unit = (string) ($def['unit'] ?? '');

    $W = 900;
    $padL = 62; $padR = 34; $padT = 74;
    $plotW = $W - $padL - $padR;

    $max = max($vals);
    $min = min(0, min($vals));
    $span = max($max - $min, 0.0001);
    $step = pow(10, floor(log10($span))) / 2;
    $top  = ceil($max / $step) * $step;
    if ($top <= $min) $top = $min + $step;

    $n = count($vals);
    $slot = $plotW / $n;
    $barW = min($slot * 0.62, 58);

    $srcLines = pluscities_climate_chart_wrap_source((string) ($series['source'] ?? ''));
    $padB = 76 + ($srcLines ? (count($srcLines) - 1) * 20 : 0);
    $H = $padT + 446 + $padB; // 446 = original fixed plotH (520 total - 74 padT - 76 padB — see old draw.php)
    $plotH = $H - $padT - $padB;

    $esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $fmt = fn($x) => rtrim(rtrim(number_format($x, 1), '0'), '.');
    $y = fn($v) => $padT + $plotH - (($v - $min) / ($top - $min)) * $plotH;

    $o = [];
    $o[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $W . ' ' . $H . '" width="' . $W . '" height="' . $H . '" role="img">';
    $o[] = '<defs>'
         . '<linearGradient id="cbg" x1="0" y1="0" x2="0" y2="1">'
         . '<stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="' . $esc($bg) . '"/></linearGradient>'
         . '<linearGradient id="barg" x1="0" y1="0" x2="0" y2="1">'
         . '<stop offset="0" stop-color="' . $esc($accent) . '" stop-opacity=".95"/>'
         . '<stop offset="1" stop-color="' . $esc($accent) . '" stop-opacity=".45"/></linearGradient>'
         . '<linearGradient id="barp" x1="0" y1="0" x2="0" y2="1">'
         . '<stop offset="0" stop-color="' . $esc($ink) . '"/>'
         . '<stop offset="1" stop-color="' . $esc($accent) . '"/></linearGradient>'
         . '</defs>';
    $o[] = '<rect width="' . $W . '" height="' . $H . '" fill="url(#cbg)"/>';
    $o[] = '<rect x="0" y="0" width="' . $W . '" height="6" fill="' . $esc($accent) . '" fill-opacity=".9"/>';
    $o[] = '<text x="' . $padL . '" y="46" font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="25" font-weight="700" fill="'
         . $esc($ink) . '">' . $esc($title) . '</text>';

    for ($i = 0; $i <= 4; $i++) {
        $v = $min + ($top - $min) * $i / 4;
        $yy = round($y($v), 1);
        $o[] = '<line x1="' . $padL . '" y1="' . $yy . '" x2="' . ($W - $padR) . '" y2="' . $yy
             . '" stroke="' . $esc($muted) . '" stroke-opacity=".22" stroke-width="1"/>';
        $o[] = '<text x="' . ($padL - 12) . '" y="' . ($yy + 5) . '" text-anchor="end" font-family="system-ui,-apple-system,Segoe UI,sans-serif"'
             . ' font-size="15" fill="' . $esc($muted) . '">' . $esc($fmt($v)) . '</text>';
    }

    $maxI = array_keys($vals, max($vals))[0];
    foreach ($vals as $i => $v) {
        $cx = $padL + $slot * $i + $slot / 2;
        $bx = $cx - $barW / 2;
        $by = $y($v);
        $bh = max($y($min) - $by, 1);
        $o[] = '<rect x="' . round($bx, 1) . '" y="' . round($by, 1) . '" width="' . round($barW, 1) . '" height="' . round($bh, 1)
             . '" rx="6" fill="url(#' . ($i === $maxI ? 'barp' : 'barg') . ')"/>';
        if ($labels) {
            $o[] = '<text x="' . round($cx, 1) . '" y="' . ($padT + $plotH + 26) . '" text-anchor="middle"'
                 . ' font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="15" fill="' . $esc($muted) . '">'
                 . $esc($labels[$i]) . '</text>';
        }
    }

    $peakTxt = $fmt($vals[$maxI]) . ($unit === '' ? '' : ($unit === '%' ? '%' : ' ' . $unit));
    $chW = 10.2 * mb_strlen($peakTxt) + 22;
    $chX = $padL + $slot * $maxI + $slot / 2 - $chW / 2;
    $chY = $y($vals[$maxI]) - 40;
    if ($chY < $padT + 4) $chY = $y($vals[$maxI]) + 8;
    $o[] = '<rect x="' . round($chX, 1) . '" y="' . round($chY, 1) . '" width="' . round($chW, 1) . '" height="28" rx="14" fill="'
         . $esc($ink) . '"/>';
    $o[] = '<text x="' . round($chX + $chW / 2, 1) . '" y="' . round($chY + 19, 1) . '" text-anchor="middle"'
         . ' font-family="system-ui,-apple-system,Segoe UI,sans-serif" font-size="16" font-weight="700" fill="#ffffff">'
         . $esc($peakTxt) . '</text>';

    $o[] = '<line x1="' . $padL . '" y1="' . round($y($min), 1) . '" x2="' . ($W - $padR) . '" y2="' . round($y($min), 1)
         . '" stroke="' . $esc($ink) . '" stroke-opacity=".45" stroke-width="1.5"/>';

    foreach ($srcLines as $li => $line) {
        $ly = $H - 20 - (count($srcLines) - 1 - $li) * 20;
        $o[] = '<text x="' . $padL . '" y="' . $ly . '" font-family="system-ui,-apple-system,Segoe UI,sans-serif"'
             . ' font-size="14" fill="' . $esc($muted) . '">' . $esc($line) . '</text>';
    }
    $o[] = '<rect x="2" y="2" width="' . ($W - 4) . '" height="' . ($H - 4) . '" rx="16" fill="none" stroke="'
         . $esc($accent) . '" stroke-opacity=".55" stroke-width="4"/>';
    $o[] = '</svg>';
    return implode("\n", $o);
}

/** Dispatches to the right renderer by chart type — same split as the old
 *  system's own city_chart_svg(). Only 'bars' and 'compare' are wired;
 *  'timeline' (flood_decades) isn't ported — no niche currently configured
 *  needs it. */
function pluscities_climate_chart_svg(string $title, array $series, array $def): string
{
    $type = $def['type'] ?? 'bars';
    if ($type === 'compare') return pluscities_climate_chart_svg_compare($title, $series, $def);
    if ($type === 'bars')    return pluscities_climate_chart_svg_bars($title, $series, $def);
    return ''; // unsupported type (e.g. timeline) — no chart rather than a wrong one
}

/**
 * Generates (or refreshes) ONE specific chart for one city. Internal helper
 * — pluscities_ensure_climate_chart() loops this over every chart_id a
 * niche configures, so a niche can carry more than one climate chart (e.g.
 * a rainfall comparison AND a monthly temperature curve) sharing the same
 * already-fetched NOAA dataset.
 *
 * @return array{ok:bool,drawn:bool}
 */
function pluscities_ensure_one_climate_chart(string $city_id, string $old_slug, string $chart_id, bool $force): array
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $chart_id)) return ['ok' => false, 'drawn' => false];

    $city = infra_city_get($city_id);
    if (!$city) return ['ok' => false, 'drawn' => false];

    $defPath = BASE_DIR . "/plugins/image-data-chart/niches/{$old_slug}/{$chart_id}.json";
    $def = json_decode((string) @file_get_contents($defPath), true);
    if (!is_array($def)) return ['ok' => false, 'drawn' => false];

    $dataset = pluscities_dataset_get($city_id, 'noaa_climate:' . $old_slug, $force);
    if (!$dataset) return ['ok' => false, 'drawn' => false];

    // charts.php's pure functions expect one flat row (city/SS/state plus
    // every fetched field) — the same shape the old system's cities.json
    // rows always were. Rebuilt here from infra_city_get() + the cached
    // dataset values rather than carried through disk anywhere.
    $cityRow = array_merge(
        ['city' => $city['city'], 'SS' => $city['ss'], 'state' => $city['state']],
        $dataset['values']
    );

    // city_chart_series() is charts.php's own top-level dispatcher — it
    // branches on $def['type'] (bars/compare/timeline) internally, so this
    // works for any chart type without this file needing its own type
    // switch on the SERIES side (only the SVG-drawing side needs one, since
    // that's where PlusCities' own theme/layout lives).
    $series = city_chart_series($def, $cityRow);
    if (!$series) return ['ok' => false, 'drawn' => false]; // no figure for this city — never a filled-in guess

    $title = city_chart_text((string) ($def['title'] ?? ''), $cityRow, $def, $series);
    $svg = pluscities_climate_chart_svg($title, $series, $def);
    if ($svg === '') return ['ok' => false, 'drawn' => false];

    $p = pluscities_climate_chart_paths($city_id, $chart_id);
    if (!$force && is_file($p['webp']) && is_file($p['svg']) && @file_get_contents($p['svg']) === $svg) {
        return ['ok' => true, 'drawn' => false];
    }

    if (!is_dir(dirname($p['svg'])) && !@mkdir(dirname($p['svg']), 0775, true) && !is_dir(dirname($p['svg']))) {
        return ['ok' => false, 'drawn' => false];
    }
    if (@file_put_contents($p['svg'], $svg) === false) return ['ok' => false, 'drawn' => false];

    if (!pluscities_area_map_rasterise($p['svg'], $p['webp'])) {
        @unlink($p['svg']);
        return ['ok' => false, 'drawn' => false];
    }

    $alt = city_chart_text((string) ($def['alt'] ?? ''), $cityRow, $def, $series);
    @file_put_contents($p['json'], json_encode([
        'alt'        => $alt,
        'updated_at' => gmdate('c'),
    ]));

    return ['ok' => true, 'drawn' => true];
}

/**
 * Generates (or refreshes) every climate chart a niche configures for one
 * city. Called from pluscities_create_page() and a one-time backfill —
 * NEVER from the public sync endpoint. Graceful no-op (same "no data means
 * no image" rule as everywhere else) if the niche has no climate_chart_ids
 * configured at all; each individual chart_id degrades independently
 * (one chart failing — no station data, bad definition — never blocks the
 * others).
 *
 * @return array{ok:bool,drawn:bool} ok=true if at least one chart
 *   succeeded; drawn=true if at least one was freshly (re)drawn.
 */
function pluscities_ensure_climate_chart(string $city_id, string $niche_id, bool $force = false): array
{
    $oldSlug = pluscities_climate_chart_folder($niche_id);
    $niche = pluscities_niche_resolved($niche_id);
    $chartIds = array_filter((array) ($niche['climate_chart_ids'] ?? []));
    if (!$chartIds) return ['ok' => false, 'drawn' => false];

    $anyOk = false; $anyDrawn = false;
    foreach ($chartIds as $chartId) {
        $r = pluscities_ensure_one_climate_chart($city_id, $oldSlug, trim((string) $chartId), $force);
        if ($r['ok']) $anyOk = true;
        if ($r['drawn']) $anyDrawn = true;
    }
    return ['ok' => $anyOk, 'drawn' => $anyDrawn];
}

/**
 * Renders a niche's configured charts as one shared section — cache READ
 * only, never triggers generation (same split as every other chart this
 * engine draws). Each chart_id degrades independently; returns '' only if
 * NONE of the relevant ones have been generated yet.
 *
 * $onlyIds, added 2026-12-05: null (the climate_data anchor's own call,
 * below) means "every configured chart EXCEPT the housing-anchored ones" —
 * exactly today's behavior, unchanged, since no real niche has a housing-
 * anchored chart_id yet. An explicit list (pluscities_render_housing_chart()
 * passes PLUSCITIES_HOUSING_ANCHORED_CHART_IDS) restricts to just those —
 * same cache, same images, just placed at a different anchor on the page.
 */
function pluscities_render_climate_chart(string $city_id, string $niche_id, string $domain = '', ?array $onlyIds = null, string $eyebrow = 'Local Climate Data', string $service_key = ''): string
{
    $oldSlug = pluscities_climate_chart_folder($niche_id);
    $niche = pluscities_niche_resolved($niche_id);
    $chartIds = array_filter((array) ($niche['climate_chart_ids'] ?? []));
    $chartIds = $onlyIds === null
        ? array_diff($chartIds, PLUSCITIES_HOUSING_ANCHORED_CHART_IDS)
        : array_intersect($chartIds, $onlyIds);
    if (!$chartIds) return '';

    // Per-service caption (2026-12-22) — a short, hand-authored line under
    // the image explaining what THIS chart's data means for THIS specific
    // service, distinct from the chart's own baked-in-the-image `captions`
    // (those are per-CLIENT rotated, generically true of the whole niche;
    // this is per-SERVICE, same image reused across every city but a
    // different real angle depending which service page it's on).
    $serviceCaptions = $niche['climate_chart_service_captions'] ?? [];

    $images = '';
    foreach ($chartIds as $chartId) {
        $chartId = trim((string) $chartId);
        if ($chartId === '') continue;
        $p = pluscities_climate_chart_paths($city_id, $chartId);
        if (!is_file($p['webp']) || !is_file($p['json'])) continue;
        $meta = json_decode((string) @file_get_contents($p['json']), true);
        if (!is_array($meta)) continue;
        $imgUrl = PLUSCITIES_PUBLIC_BASE . $p['url'] . '.webp?v=' . filemtime($p['webp']);
        $images .= '<figure class="lpc-climate-chart-fig"><img class="lpc-climate-chart-img" src="' . htmlspecialchars($imgUrl) . '" alt="'
            . htmlspecialchars((string) ($meta['alt'] ?? '')) . '" loading="lazy">';
        $caption = $service_key !== '' ? trim((string) ($serviceCaptions[$chartId][$service_key] ?? '')) : '';
        if ($caption !== '') {
            $images .= '<figcaption class="lpc-climate-chart-caption">' . htmlspecialchars($caption) . '</figcaption>';
        }
        $images .= '</figure>';
    }
    if ($images === '') return '';

    return '<section class="lpc-climate-chart lpc-fullbleed"><div class="lpc-band-inner">'
        . '<p class="lpc-eyebrow">' . htmlspecialchars($eyebrow) . '</p>'
        . '<div class="lpc-climate-chart-grid">' . $images . '</div>'
        . '</div></section>';
}

/**
 * Renders just the housing-anchored chart(s) (homes_by_decade) at the
 * housing_stock anchor — same shared engine/cache pluscities_render_
 * climate_chart() uses above, just filtered and placed differently (and
 * labeled differently — "Local Housing Data", not "Local Climate Data"), so
 * the retired bespoke Housing Snapshot's old page position/framing doesn't
 * shift.
 */
function pluscities_render_housing_chart(string $city_id, string $niche_id, string $domain = ''): string
{
    return pluscities_render_climate_chart($city_id, $niche_id, $domain, PLUSCITIES_HOUSING_ANCHORED_CHART_IDS, 'Local Housing Data');
}

require_once __DIR__ . '/pluscities_visual_registry.php';
pluscities_register_visual('climate_chart', [
    'anchor' => 'climate_data',
    'render' => fn(string $city_id, string $niche_id, string $service_key, array $client): string =>
        pluscities_render_climate_chart($city_id, $niche_id, $client['domain'] ?? '', null, 'Local Climate Data', $service_key),
]);
pluscities_register_visual('housing_chart', [
    'anchor' => 'housing_stock',
    'render' => fn(string $city_id, string $niche_id, string $service_key, array $client): string =>
        pluscities_render_housing_chart($city_id, $niche_id, $client['domain'] ?? ''),
]);
