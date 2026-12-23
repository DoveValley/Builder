<?php
/**
 * admin/pluscities_research_save.php — save handler for the "Research
 * selected cities" control on admin/pluscities_pages.php. Launches a
 * detached background job, same shape as the New Client wizard's bulk
 * page-build path (pluscities_bulk_create_pages_launch()) — this click
 * doesn't block waiting for several real SERP+fetch+AI calls per city, it
 * redirects to a progress screen and the job runs behind it. See
 * pluscities_research_launch() (includes/pluscities_research.php) for the
 * launch side, includes/pluscities_research_cli.php for the actual worker.
 *
 * Default mode ("auto"): every catalog topic for every selected city,
 * auto-discovering an official source via SERP, skipping anything already
 * researched unless "force re-research" is checked.
 *
 * "manual" mode is the narrow override for when auto-discovery picks a bad
 * source for one specific topic — one topic, one hand-supplied source URL,
 * applied to every selected city.
 *
 * Research itself is city-scoped, not client-scoped (see docs/pluscities-
 * family-niche-blocks.md's "research once, reuse everywhere") — the job is
 * attributed to whichever client's Pages tab it was launched from purely so
 * it has somewhere to nest its run/lock files and a "Researching…" banner to
 * attach to, same as pluscities_research_launch()'s own doc comment explains.
 * A client context is required for exactly that reason.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/infra/lib/cities.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_pages.php'); exit; }

$backParams = array_filter([
    'client_id' => trim((string) ($_POST['client_id'] ?? '')),
    'city'      => trim((string) ($_POST['city'] ?? '')),
    'service'   => trim((string) ($_POST['service'] ?? '')),
]);
$redirectTo = function (string $msg) use ($backParams): string {
    return 'pluscities_pages.php?' . http_build_query($backParams + ['msg' => $msg]);
};

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: ' . $redirectTo('error:Invalid request token')); exit;
}

$clientId = trim((string) ($_POST['client_id'] ?? ''));
if ($clientId === '' || !pluscities_actor_can_access_client($clientId)) {
    header('Location: ' . $redirectTo('error:' . urlencode('Research needs a specific client context — open Research from a client\'s own Pages tab.'))); exit;
}

$cityIds = (array) ($_POST['city_ids'] ?? []);
$mode    = ($_POST['mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
$force   = !empty($_POST['force']);

if (!$cityIds) {
    header('Location: ' . $redirectTo('error:No cities selected')); exit;
}

// Only real cities this actor's pages actually use — the checkboxes only
// ever render for cities already shown on this list (scoped to accessible
// clients), but a bypassed/replayed request shouldn't be able to launch a
// job against an arbitrary scope_key the submitter typed by hand.
$allClients = pluscities_client_ids_for_current_actor();
$accessibleClients = [];
foreach ($allClients as $cid => $c) {
    if (pluscities_actor_can_access_client($cid)) $accessibleClients[$cid] = true;
}
$db = pluscities_db();
$validCityIds = [];
if ($accessibleClients) {
    $placeholders = implode(',', array_fill(0, count($accessibleClients), '?'));
    $st = $db->prepare("SELECT DISTINCT city_id FROM pages WHERE client_id IN ($placeholders)");
    $st->execute(array_keys($accessibleClients));
    $knownCityIds = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    foreach ($cityIds as $cityId) {
        $cityId = (string) $cityId;
        if (isset($knownCityIds[$cityId])) $validCityIds[] = $cityId;
    }
}
if (!$validCityIds) {
    header('Location: ' . $redirectTo('error:None of the selected cities are valid')); exit;
}

$topic = ''; $sourceUrl = ''; $claimHint = '';
if ($mode === 'manual') {
    $topic     = trim((string) ($_POST['topic'] ?? ''));
    $sourceUrl = trim((string) ($_POST['source_url'] ?? ''));
    $claimHint = trim((string) ($_POST['claim_hint'] ?? ''));
    if ($topic === '' || !array_key_exists($topic, PLUSCITIES_TOPIC_EXPIRY_MONTHS)) {
        header('Location: ' . $redirectTo('error:Pick a real topic')); exit;
    }
    if ($sourceUrl === '' || !preg_match('#^https?://#i', $sourceUrl)) {
        header('Location: ' . $redirectTo('error:Source URL must be a real http(s) link')); exit;
    }
    if ($claimHint === '') {
        header('Location: ' . $redirectTo('error:Describe what claim you\'re looking for')); exit;
    }
}

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
$launch = pluscities_research_launch($clientId, $validCityIds, $mode, $force, $actor, $topic, $sourceUrl, $claimHint);

$progressParams = $backParams + [
    'type'   => 'research',
    'run_id' => $launch['run_id'],
    'msg'    => ($launch['started'] ? 'success:' : 'warning:')
        . ($launch['msg'] ?: 'Researching ' . count($validCityIds) . ' cit' . (count($validCityIds) === 1 ? 'y' : 'ies') . ' in the background…'),
];
header('Location: pluscities_job_progress.php?' . http_build_query($progressParams)); exit;
