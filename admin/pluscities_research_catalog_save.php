<?php
/**
 * admin/pluscities_research_catalog_save.php — save handler for
 * admin/pluscities_research_catalog.php. Just the one "run_research" action
 * (manual on-demand trigger) — the catalog itself is read-only in the panel
 * by design, see that file's own doc comment.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    header('Location: login.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_research_catalog.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_research_catalog.php?msg=error:Invalid+request+token');
    exit;
}

$action = $_POST['action'] ?? '';
if ($action !== 'run_research') {
    header('Location: pluscities_research_catalog.php?msg=error:Unknown+action');
    exit;
}

$cityId = trim((string) ($_POST['city_id'] ?? ''));
$topic  = trim((string) ($_POST['topic'] ?? ''));
$entry  = pluscities_research_catalog()[$topic] ?? null;

if ($cityId === '' || $entry === null || !function_exists('infra_city_get') || !infra_city_get($cityId)) {
    header('Location: pluscities_research_catalog.php?msg=error:Enter+a+real+city_id+and+a+known+topic');
    exit;
}

$card = pluscities_fact_card_ensure($cityId, $topic, $entry['query_template'], $entry['claim_hint'] ?? '');

$_SESSION['pc_research_run_result'] = $card !== null
    ? ['ok' => true, 'city_id' => $cityId, 'topic' => $topic, 'card' => $card]
    : ['ok' => false, 'city_id' => $cityId, 'topic' => $topic];

header('Location: pluscities_research_catalog.php?msg=' . ($card !== null ? 'success:Research+run' : 'warning:No+usable+source+found'));
exit;
