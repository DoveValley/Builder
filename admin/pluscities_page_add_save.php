<?php
/**
 * admin/pluscities_page_add_save.php — save handler for admin/pluscities_
 * page_add.php. Rebuilt 2026-11-30 alongside that form: no more per-page
 * block picks posted here (city_block_picks/service_block_picks are gone) —
 * every combo always uses the niche's happy-path blocks, same as the New
 * Client wizard's own bulk path. 1 city x 1 service creates inline and lands
 * on the page; anything more launches the same detached bulk job + progress
 * screen the wizard already uses (pluscities_bulk_create_pages_launch()),
 * not a second implementation of that dispatch.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_clients.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_clients.php?msg=error:Invalid+request+token'); exit;
}

$clientId = trim((string) ($_POST['client_id'] ?? ''));
if (!pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}
$clients = pluscities_client_ids_for_current_actor();
$client  = $clients[$clientId];

$niche = pluscities_niche_resolved($client['niche_id'] ?? '');
if (!$niche) {
    header('Location: pluscities_page_add.php?client_id=' . urlencode($clientId) . '&msg=error:Niche+has+no+real+blueprint'); exit;
}

$cities   = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['cities'] ?? ''))), fn($v) => $v !== ''));
$services = (array) ($_POST['services'] ?? []);
$driveMinutes = (int) ($_POST['drive_minutes'] ?? 15);

if (!$cities || !$services) {
    header('Location: pluscities_page_add.php?client_id=' . urlencode($clientId) . '&msg=error:Pick+at+least+one+city+and+one+service'); exit;
}

// Validated against this niche's real service list, not trusted blindly —
// same discipline the New Client wizard's bulk path already uses.
$validServices = array_values(array_intersect($services, array_column($niche['services'] ?? [], 'slug')));
if (!$validServices) {
    header('Location: pluscities_page_add.php?client_id=' . urlencode($clientId) . '&msg=error:No+valid+services+selected'); exit;
}

// The form's own picker only offers real cities (search_cities/cities_near,
// same lookup as the wizard's), but that's a client-side control — re-check
// here so a bypassed/replayed request can't create a page tied to a city_id
// the `cities` table has never heard of. Without this, every piece that
// depends on a real city lookup (Area Map, Climate Chart, City Info, Housing
// Snapshot) silently renders blank for that page, with no error anywhere.
require_once __DIR__ . '/infra/lib/cities.php';
$validCities = [];
foreach ($cities as $cityId) {
    if (infra_city_get($cityId)) $validCities[] = $cityId;
}
if (!$validCities) {
    header('Location: pluscities_page_add.php?client_id=' . urlencode($clientId) . '&msg=error:' . urlencode('None of the picked cities are real — pick from the search dropdown.')); exit;
}

// Per-combo exclusion grid (step 6, docs/pluscities-block-library-redesign.md)
// — "city_id|service_slug" pairs, one per line, from the form's own grid.
// Dropped if the city or service isn't actually part of this request — a
// stale/tampered pair just silently doesn't exclude anything.
$excludedCombos = [];
foreach (array_filter(array_map('trim', explode("\n", (string) ($_POST['excluded_combos'] ?? '')))) as $line) {
    if (!str_contains($line, '|')) continue;
    [$exCity, $exService] = explode('|', $line, 2);
    if (in_array($exCity, $validCities, true) && in_array($exService, $validServices, true)) {
        $excludedCombos[] = $exCity . '|' . $exService;
    }
}

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');

// Exactly one page to build -> create it inline and land on it directly;
// anything more -> the same detached bulk job + progress screen the New
// Client wizard uses. Only the real combo count decides this, not a choice
// made on the form.
if (count($validCities) === 1 && count($validServices) === 1) {
    // Service-aware (fixed 2026-12-05, Block Library redesign step 8) — a
    // real, previously-live bug: $niche above is the plain niche-level
    // resolve, so a happy-path block this one service has excluded via its
    // own Service Override (step 3) would still get picked here, then
    // pluscities_create_page() — which IS service-aware internally — would
    // reject it outright, leaving a freshly-added page silently never
    // created. Re-resolving per the one real service this page is actually
    // for closes the gap at the source instead of just catching the reject.
    $pageNiche = pluscities_niche_resolved_for_service($client['niche_id'] ?? '', $validServices[0]) ?? $niche;
    $cityPicks    = $pageNiche['happy_path_city_blocks'] ?? [];
    $servicePicks = $pageNiche['happy_path_service_blocks'] ?? [];
    $result = pluscities_create_page($clientId, $validCities[0], $validServices[0], $cityPicks, $servicePicks, $actor);
    if (!$result['ok']) {
        header('Location: pluscities_page_add.php?client_id=' . urlencode($clientId) . '&msg=' . urlencode('error:' . $result['msg'])); exit;
    }

    // Target-city tracking lives on the client record itself (target_cities[])
    // — add this city if it's genuinely new, same shape client creation
    // already writes (city_id, drive_minutes, confirmed_by_client).
    $alreadyTracked = false;
    foreach ($client['target_cities'] ?? [] as $tc) {
        if (($tc['city_id'] ?? '') === $validCities[0]) { $alreadyTracked = true; break; }
    }
    if (!$alreadyTracked) {
        $client['target_cities'][] = [
            'city_id' => $validCities[0],
            'drive_minutes' => $driveMinutes,
            'confirmed_by_client' => false,
        ];
        pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
    }

    header('Location: pluscities_page.php?page_id=' . urlencode($result['page_id']) . '&msg=success:' . urlencode('Page created')); exit;
}

// More than one combo — launches the background job (includes/pluscities_
// bulk_pages_cli.php via pluscities_bulk_create_pages_launch()) instead of
// creating each one inline. Every combo uses its service's family
// happy-path blocks automatically, same as the wizard's own bulk path; the
// CLI job adds each real city to target_cities itself as it goes.
$launch = pluscities_bulk_create_pages_launch($clientId, $validCities, $validServices, $driveMinutes, $actor, $excludedCombos);
header('Location: pluscities_job_progress.php?type=bulk&client_id=' . urlencode($clientId) . '&run_id=' . urlencode($launch['run_id'])
    . '&msg=' . urlencode(($launch['started'] ? 'success:' : 'warning:') . ($launch['msg'] ?: 'Building ' . count($validCities) . ' x ' . count($validServices) . ' pages in the background…'))
); exit;
