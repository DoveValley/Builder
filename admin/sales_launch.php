<?php
/**
 * admin/sales_launch.php — JSON endpoint for the New Search form, six actions:
 *   - GET  action=search_cities: read-only city-picker lookup (no CSRF needed,
 *     same reasoning admin/sales_export.php's GET already uses).
 *   - GET  action=cities_near: the N nearest cities to a given lat/lng — the
 *     "pick an anchor, see what's around it, pick some, repeat with a new
 *     anchor" round-trip for building up one big multi-city search.
 *   - GET  action=cities_population_range: every city in a state within a
 *     population band — "top N by population" can never reach small towns
 *     (capped at 50, biggest-first), which is where demand actually lives for
 *     niches like septic services that need no municipal sewer nearby.
 *   - GET  action=keyword_group: looks up one saved keyword group by name (for
 *     the New Search form's "keyword to search" suggestions once a non-category
 *     niche name is typed) — read-only, no CSRF needed, same as search_cities.
 *   - POST action=backfill_offices: launches includes/sales_detect_offices_cli.php
 *     detached via sales_launch_office_detect_job() — backfills office_cities for
 *     every saved lead matching the current results-table filters that's missing one.
 *   - POST action=rank_lookup: launches includes/sales_rank_lookup_cli.php detached
 *     via sales_launch_rank_job() — Ahrefs Domain Rating for every saved lead
 *     matching the current results-table filters that doesn't have one yet. Used
 *     to run synchronously inside admin/sales_save.php's old `bulk_rank` action;
 *     moved here after a real few-hundred-domain run outran Cloudflare's proxy
 *     timeout (a live 524) while holding the request's PHP session lock, which
 *     made the entire admin panel look down, not just this one page.
 *   - POST action=verify_keyword: launches includes/sales_verify_keyword_cli.php
 *     detached via sales_launch_keyword_verify_job() — checks every saved lead
 *     matching the current results-table filters for a phrase on its own homepage.
 *   - POST preview=1: validates inputs and returns the cost estimate, nothing launched.
 *   - POST (default): validates inputs and launches includes/sales_prospecting_cli.php
 *     detached via sales_launch_job(). Mirrors admin/save.php's CSRF check exactly.
 * All seven folded into one file rather than seven, per the plan's file-count discipline.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
header('Content-Type: application/json');

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); echo json_encode(['error' => 'Forbidden']); exit;
}

if (($_GET['action'] ?? '') === 'search_cities') {
    $query = trim((string) ($_GET['q'] ?? ''));
    $state = trim((string) ($_GET['state'] ?? ''));
    $limit = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
    // A blank query + a real state is the "Add top N by population" quick-add button,
    // not a text search — same underlying data (sales_resolve_cities()), reused rather
    // than adding a second endpoint for what's really the same "list some cities" need.
    if ($query === '' && $state !== '' && isset(sales_us_states()[strtoupper($state)])) {
        $rows = sales_resolve_cities([$state], $limit);
    } else {
        $rows = sales_search_cities($query, $state, $limit);
    }
    foreach ($rows as &$row) {
        $row['history'] = sales_city_search_history($row['city'], $row['ss']);
    }
    unset($row);
    echo json_encode($rows);
    exit;
}

if (($_GET['action'] ?? '') === 'cities_population_range') {
    $state = strtoupper(trim((string) ($_GET['state'] ?? '')));
    $minPop = (int) ($_GET['min_pop'] ?? 0);
    $maxPop = (int) ($_GET['max_pop'] ?? 0);
    if ($state === '' || !isset(sales_us_states()[$state])) { echo json_encode(['error' => 'Pick a state first.']); exit; }
    if ($maxPop <= 0 || $maxPop < $minPop) { echo json_encode(['error' => 'Enter a valid population range.']); exit; }
    $rows = sales_cities_population_range([$state], $minPop, $maxPop);
    foreach ($rows as &$row) {
        $row['history'] = sales_city_search_history($row['city'], $row['ss']);
    }
    unset($row);
    echo json_encode($rows);
    exit;
}

if (($_GET['action'] ?? '') === 'keyword_group') {
    $name = trim((string) ($_GET['name'] ?? ''));
    if ($name === '' || sales_category_exists($name)) { echo json_encode(['exists' => false, 'keywords' => []]); exit; }
    $group = sales_keyword_group_find($name);
    echo json_encode($group ? ['exists' => true, 'keywords' => $group['keywords']] : ['exists' => false, 'keywords' => []]);
    exit;
}

if (($_GET['action'] ?? '') === 'cities_near') {
    $lat = (float) ($_GET['lat'] ?? 0);
    $lng = (float) ($_GET['lng'] ?? 0);
    $limit = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
    if ($lat === 0.0 && $lng === 0.0) { echo json_encode(['error' => 'Missing anchor coordinates']); exit; }
    $rows = sales_cities_near($lat, $lng, $limit);
    foreach ($rows as &$row) {
        $row['history'] = sales_city_search_history($row['city'], $row['ss']);
    }
    unset($row);
    echo json_encode($rows);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403); echo json_encode(['error' => 'Invalid request token']); exit;
}

// Shared by all three bulk-action launches below — must mirror every filter the
// results table itself supports (admin/sales.php's $filters) and that sales_list_prospects()
// knows how to apply. min_dr/min_reviews/keyword_match/domain were missing here until a
// real run narrowed to 61 leads by filter but the launched job silently re-matched
// the full unfiltered set (2,117) because this array dropped those four keys before
// ever reaching sales_launch_rank_job()/sales_launch_office_detect_job().
function sales_launch_filters_from_post(): array
{
    return [
        'niche'         => trim((string) ($_POST['niche'] ?? '')),
        'state'         => trim((string) ($_POST['state'] ?? '')),
        'status'        => trim((string) ($_POST['status'] ?? '')),
        'is_wordpress'  => trim((string) ($_POST['is_wordpress'] ?? '')),
        'min_dr'        => trim((string) ($_POST['min_dr'] ?? '')),
        'min_reviews'   => trim((string) ($_POST['min_reviews'] ?? '')),
        'keyword_match' => trim((string) ($_POST['keyword_match'] ?? '')),
        'domain'        => trim((string) ($_POST['domain'] ?? '')),
    ];
}

if (($_POST['action'] ?? '') === 'backfill_offices') {
    $filters = sales_launch_filters_from_post();
    echo json_encode(sales_launch_office_detect_job(array_filter($filters, fn($v) => $v !== '')));
    exit;
}

if (($_POST['action'] ?? '') === 'rank_lookup') {
    $filters = sales_launch_filters_from_post();
    echo json_encode(sales_launch_rank_job(array_filter($filters, fn($v) => $v !== '')));
    exit;
}

if (($_POST['action'] ?? '') === 'verify_keyword') {
    $filters = sales_launch_filters_from_post();
    $phrase = trim((string) ($_POST['phrase'] ?? ''));
    echo json_encode(sales_launch_keyword_verify_job(array_filter($filters, fn($v) => $v !== ''), $phrase));
    exit;
}

$nicheInput = trim((string) ($_POST['niche'] ?? ''));
$keywordInput = trim((string) ($_POST['keyword'] ?? ''));
$businessesPerCity = max(1, min(1000, (int) ($_POST['businesses_per_city'] ?? 20)));
$domainRankEnabled = !empty($_POST['domain_rank']);
$domainContains = trim((string) ($_POST['domain_contains'] ?? ''));

$cities = json_decode((string) ($_POST['cities'] ?? ''), true);
$cities = is_array($cities) ? $cities : [];
$cleanCities = [];
foreach ($cities as $city) {
    $ss = strtoupper(trim((string) ($city['ss'] ?? '')));
    $name = trim((string) ($city['city'] ?? ''));
    $lat = (string) ($city['lat'] ?? '');
    $lng = (string) ($city['lng'] ?? '');
    if ($name === '' || !isset(sales_us_states()[$ss]) || $lat === '' || $lng === '') continue;
    $cleanCities[] = [
        'city'      => $name,
        'state'     => (string) ($city['state'] ?? $ss),
        'ss'        => $ss,
        'lat'       => $lat,
        'lng'       => $lng,
        'radius_km' => max(1, min(100000, (int) ($city['radius_km'] ?? 20))),
    ];
}

if ($nicheInput === '') { echo json_encode(['error' => 'Enter a business category or keyword group.']); exit; }
if (!$cleanCities) { echo json_encode(['error' => 'Add at least one city.']); exit; }

if (!empty($_POST['preview'])) {
    // Read-only existence check, no group created/touched — sales_resolve_niche_selection()
    // (which DOES create/touch a group) only runs at actual launch, below, not on every
    // debounced keystroke this preview fires on.
    $isCategory = sales_category_exists($nicheInput);
    echo json_encode(sales_cost_estimate($cleanCities, $businessesPerCity, $domainRankEnabled, $isCategory));
    exit;
}

// Not every real niche has a matching DataForSEO category (confirmed live:
// "foundation repair" has none, Google's own taxonomy doesn't either) — if it
// doesn't match a real category slug, sales_resolve_niche_selection() treats it
// as a keyword-GROUP search instead, finding-or-creating the named group and
// auto-saving $keywordInput (or $nicheInput itself, for a brand new group) into it.
$niche = sales_resolve_niche_selection($nicheInput, $keywordInput);
if ($niche['error'] !== '') { echo json_encode(['error' => $niche['error']]); exit; }

$result = sales_launch_job($niche, $cleanCities, $businessesPerCity, $domainRankEnabled, $domainContains);
echo json_encode($result);
