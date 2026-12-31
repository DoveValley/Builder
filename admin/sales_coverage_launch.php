<?php
/**
 * admin/sales_coverage_launch.php — "Finish this state" / "Search every state"
 * actions for the Search Coverage dashboard (admin/sales_coverage.php).
 * Computes the real gap (sales_coverage_missing_cities()) and launches it
 * through the exact same sales_launch_job() every manual search already
 * uses — no second launch path, no new background-job mechanism. A "search
 * every state" request is just every state's gap merged into one list; the
 * shared single-job-at-a-time lock (ms_with_launch_lock, inside
 * sales_launch_job() itself) is what actually prevents two of these from
 * overlapping each other or a manual search, same as always.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); echo json_encode(['error' => 'Forbidden']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403); echo json_encode(['error' => 'Invalid request token']); exit;
}

$searchTerm = trim((string) ($_POST['search_term'] ?? ''));
$niche = trim((string) ($_POST['niche'] ?? ''));
$isCategory = !empty($_POST['is_category']);
$businessesPerCity = max(1, min(1000, (int) ($_POST['businesses_per_city'] ?? 20)));
$domainRankEnabled = !empty($_POST['domain_rank']);
$domainContains = trim((string) ($_POST['domain_contains'] ?? ''));
$action = (string) ($_POST['action'] ?? '');

if ($searchTerm === '' || $niche === '') { echo json_encode(['error' => 'Missing search term']); exit; }

if ($action === 'finish_state') {
    $state = strtoupper(trim((string) ($_POST['state'] ?? '')));
    if (!isset(sales_us_states()[$state])) { echo json_encode(['error' => 'Invalid state']); exit; }
    $cities = sales_coverage_missing_cities($searchTerm, $state);
} elseif ($action === 'finish_all_states') {
    $cities = [];
    foreach (array_keys(sales_us_states()) as $state) {
        $cities = array_merge($cities, sales_coverage_missing_cities($searchTerm, $state));
    }
} else {
    echo json_encode(['error' => 'Unknown action']); exit;
}

if (!$cities) { echo json_encode(['error' => 'Nothing left to search — already fully covered.']); exit; }

$nicheArr = [
    'is_category'   => $isCategory,
    'niche_label'   => $niche,
    'search_term'   => $searchTerm,
    'niche_keyword' => $isCategory ? '' : $searchTerm,
    'error'         => '',
];
$result = sales_launch_job($nicheArr, $cities, $businessesPerCity, $domainRankEnabled, $domainContains);
echo json_encode($result);
