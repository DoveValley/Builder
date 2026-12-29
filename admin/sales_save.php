<?php
/**
 * admin/sales_save.php — POST-only JSON endpoint, by a posted `action` field:
 *   - update:  save one row's status/notes (inline edit on the results table)
 *   - refresh: re-check WordPress/sitemap/domain-rank for one row, in-request
 * Folded into one file rather than several, per the plan's file-count discipline.
 * (The bulk domain-rank lookup used to live here as a synchronous `bulk_rank`
 * action — moved to admin/sales_launch.php's `rank_lookup` background job after
 * a real few-hundred-domain run outran Cloudflare's proxy timeout, see
 * sales_launch_rank_job()'s docblock in includes/sales_prospecting.php.)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
header('Content-Type: application/json');

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); echo json_encode(['error' => 'Forbidden']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403); echo json_encode(['error' => 'Invalid request token']); exit;
}

$action = $_POST['action'] ?? 'update';

$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0 || !sales_get_prospect($id)) { echo json_encode(['error' => 'Lead not found']); exit; }

if ($action === 'refresh') {
    $ok = sales_refresh_prospect($id);
    echo json_encode($ok ? ['ok' => true, 'prospect' => sales_get_prospect($id)] : ['error' => 'Refresh failed']);
    exit;
}

$status = (string) ($_POST['status'] ?? '');
if ($status !== '') {
    // Inline dropdown on the results table has no next-step/date fields of its own —
    // this only succeeds for statuses that don't require them (see sales_crm_change_
    // status()'s docblock); the company page is where the rest get set.
    $result = sales_crm_change_status($id, $status);
    echo json_encode($result['ok'] ? ['ok' => true] : ['error' => $result['error']]);
    exit;
}

$fields = [];
if (isset($_POST['notes'])) $fields['notes'] = (string) $_POST['notes'];

$ok = $fields ? sales_update_prospect($id, $fields) : true;
echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
