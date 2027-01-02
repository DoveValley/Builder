<?php
/**
 * admin/sales_launch.php — JSON endpoint for the New Search form, seven actions:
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
 *   - GET  action=matching_ids: every sales_prospects id matching the Filters bar
 *     above the leads table — read-only, no CSRF needed, same as search_cities.
 *     Feeds the table's "select all N matching" affordance, since the table
 *     itself only renders one page of row checkboxes.
 *   - POST action=backfill_offices: launches includes/sales_detect_offices_cli.php
 *     detached via sales_launch_office_detect_job() — backfills office_cities for
 *     every lead id in the results table's checked selection that's missing one.
 *   - POST action=rank_lookup: launches includes/sales_rank_lookup_cli.php detached
 *     via sales_launch_rank_job() — Ahrefs Domain Rating for every checked lead
 *     that doesn't have one yet. Used to run synchronously inside admin/sales_save.php's
 *     old `bulk_rank` action; moved here after a real few-hundred-domain run outran
 *     Cloudflare's proxy timeout (a live 524) while holding the request's PHP session
 *     lock, which made the entire admin panel look down, not just this one page.
 *   - POST action=verify_keyword: launches includes/sales_verify_keyword_cli.php
 *     detached via sales_launch_keyword_verify_job() — checks every checked lead
 *     for a phrase on its own homepage.
 *   - POST action=social_lookup: launches includes/sales_social_lookup_cli.php
 *     detached via sales_launch_social_lookup_job() — a BBB profile (rating +
 *     link) and Facebook page link for every checked lead missing either one.
 *   - POST action=clone_detector: launches includes/sales_detect_clone_cli.php
 *     detached via sales_launch_clone_detector_job() — the Clone Detector, flags
 *     every checked lead not yet checked that shares its site template with
 *     another saved lead.
 *   - POST action=service_focus: launches includes/sales_detect_service_focus_cli.php
 *     detached via sales_launch_service_focus_job() — for every checked lead not
 *     yet checked, does its homepage actually mention this niche at all
 *     (service_relevance), and if so, does it read as a specialist or a
 *     generalist that also does other trades (service_focus).
 *   - POST action=ad_activity: launches includes/sales_detect_ad_activity_cli.php
 *     detached via sales_launch_ad_activity_job() — for every checked lead not
 *     checked in the last 30 days, is ITS OWN domain currently running Google
 *     Ads, per Google's real Ads Transparency data (not a city/keyword search —
 *     there is no reliable way to detect this live from a simulated SERP, see
 *     sales_dataforseo_ads_search_many()'s docblock).
 *   All seven bulk actions above take `ids` (JSON array of sales_prospects ids —
 *   the results table's row checkboxes), NOT the dropdown filters above the
 *   table — a past bug here (the filters were silently dropped, see commit
 *   51730693) had these launches re-matching the FULL unfiltered table; scoping
 *   to an explicit id list instead of re-deriving "what's currently filtered"
 *   removes that whole class of mismatch.
 *   - POST preview=1: validates inputs and returns the cost estimate, nothing launched.
 *   - POST (default): validates inputs and launches includes/sales_prospecting_cli.php
 *     detached via sales_launch_job(). Mirrors admin/save.php's CSRF check exactly.
 * All folded into one file rather than one-per-action, per the plan's file-count discipline.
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

if (($_GET['action'] ?? '') === 'matching_ids') {
    // The "select all N matching leads" affordance: admin/sales.php's table only
    // renders one page of checkboxes, so selecting "every page" needs the real id
    // list from the server. Mirrors admin/sales.php's own $filters construction
    // (including the is_wordpress 'yes' default) so this selects exactly what the
    // table is showing — not some independently-drifted filter set (the same class
    // of bug as commit 51730693, just one field this time instead of the whole set).
    $filters = [
        'niche'              => trim((string) ($_GET['niche'] ?? '')),
        'state'              => trim((string) ($_GET['state'] ?? '')),
        'status'             => array_values(array_filter(array_map(fn($v) => trim((string) $v), (array) ($_GET['status'] ?? [])), fn($v) => $v !== '')),
        'is_wordpress'       => array_key_exists('is_wordpress', $_GET) ? trim((string) $_GET['is_wordpress']) : 'yes',
        'min_dr'             => trim((string) ($_GET['min_dr'] ?? '')),
        'min_reviews'        => trim((string) ($_GET['min_reviews'] ?? '')),
        'keyword_match'      => trim((string) ($_GET['keyword_match'] ?? '')),
        'domain'             => trim((string) ($_GET['domain'] ?? '')),
        'has_facebook'       => trim((string) ($_GET['has_facebook'] ?? '')),
        'has_bbb'            => trim((string) ($_GET['has_bbb'] ?? '')),
        'has_rank'           => trim((string) ($_GET['has_rank'] ?? '')),
        'clone_flag'         => trim((string) ($_GET['clone_flag'] ?? '')),
        'service_relevance'  => trim((string) ($_GET['service_relevance'] ?? '')),
        'service_focus'      => trim((string) ($_GET['service_focus'] ?? '')),
        'google_ads_flag'    => trim((string) ($_GET['google_ads_flag'] ?? '')),
    ];
    $ids = sales_list_prospect_ids(array_filter($filters, fn($v) => $v !== ''));
    echo json_encode(['ids' => $ids, 'total' => count($ids)]);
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

// Shared by all four bulk-action launches below — every one of them now scopes to
// an explicit hand-picked selection (the results table's row checkboxes), NOT the
// current dropdown filters, so a bulk action never silently runs against more leads
// than what's visibly checked. ids='' (nothing selected) is rejected below, not
// treated as "every lead" — a past bug here (fixed, see commit 51730693) had these
// launches silently re-matching the FULL unfiltered table when scoping leaked.
function sales_launch_ids_from_post(): array
{
    $ids = json_decode((string) ($_POST['ids'] ?? ''), true);
    $ids = is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
    return array_filter($ids, fn($id) => $id > 0);
}

if (($_POST['action'] ?? '') === 'backfill_offices') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    echo json_encode(sales_launch_office_detect_job(['ids' => $ids]));
    exit;
}

if (($_POST['action'] ?? '') === 'rank_lookup') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    echo json_encode(sales_launch_rank_job(['ids' => $ids]));
    exit;
}

if (($_POST['action'] ?? '') === 'verify_keyword') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    $phrase = trim((string) ($_POST['phrase'] ?? ''));
    echo json_encode(sales_launch_keyword_verify_job(['ids' => $ids], $phrase));
    exit;
}

if (($_POST['action'] ?? '') === 'social_lookup') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    echo json_encode(sales_launch_social_lookup_job(['ids' => $ids]));
    exit;
}

if (($_POST['action'] ?? '') === 'service_focus') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    echo json_encode(sales_launch_service_focus_job(['ids' => $ids]));
    exit;
}

if (($_POST['action'] ?? '') === 'clone_detector') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    echo json_encode(sales_launch_clone_detector_job(['ids' => $ids]));
    exit;
}

if (($_POST['action'] ?? '') === 'ad_activity') {
    $ids = sales_launch_ids_from_post();
    if (!$ids) { echo json_encode(['error' => 'Select at least one lead first.']); exit; }
    echo json_encode(sales_launch_ad_activity_job(['ids' => $ids]));
    exit;
}

/**
 * Shared by the default search launch below — takes the New Search
 * city-picker payload. Resolves city_id server-side, not trusted from the
 * browser — the city-picker endpoints already return a real `id` from
 * fleet.db's cities table, but this payload never asked the client to
 * round-trip it, so it's looked up fresh here for the search-coverage ledger
 * (sales_coverage_mark_searched()).
 * @return array each {city,state,ss,lat,lng,radius_km,city_id}
 */
function sales_clean_cities_from_post(array $cities): array
{
    $clean = [];
    foreach ($cities as $city) {
        $ss = strtoupper(trim((string) ($city['ss'] ?? '')));
        $name = trim((string) ($city['city'] ?? ''));
        $lat = (string) ($city['lat'] ?? '');
        $lng = (string) ($city['lng'] ?? '');
        if ($name === '' || !isset(sales_us_states()[$ss]) || $lat === '' || $lng === '') continue;
        $clean[] = [
            'city'      => $name,
            'state'     => (string) ($city['state'] ?? $ss),
            'ss'        => $ss,
            'lat'       => $lat,
            'lng'       => $lng,
            'radius_km' => max(1, min(100000, (int) ($city['radius_km'] ?? 20))),
            'city_id'   => sales_city_id_for($name, $ss) ?? '',
        ];
    }
    return $clean;
}

$nicheInput = trim((string) ($_POST['niche'] ?? ''));
$keywordInput = trim((string) ($_POST['keyword'] ?? ''));
$businessesPerCity = max(1, min(1000, (int) ($_POST['businesses_per_city'] ?? 20)));
$domainRankEnabled = !empty($_POST['domain_rank']);
$domainContains = trim((string) ($_POST['domain_contains'] ?? ''));

$cities = json_decode((string) ($_POST['cities'] ?? ''), true);
$cleanCities = sales_clean_cities_from_post(is_array($cities) ? $cities : []);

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
