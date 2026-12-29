<?php
/**
 * admin/sales_batch_save.php — POST-only JSON endpoint for Phase 3's batch
 * build/print/mail actions (SALES_CRM_SPEC.md). Separate from sales_lead_
 * save.php (one lead's own actions) and sales_save.php (the Prospecting
 * table's inline edits) — this one's actions always take a LIST of leads.
 *
 * Actions:
 *   - validate_batch:       ids[], service -> {valid:[...], skipped:[...]} (no writes)
 *   - queue_batch:          ids[], service -> queues + launches the batch build
 *   - fill_missing_and_queue: ids[], service, fills (JSON: {lead_id: {mailing_street,
 *     mailing_city, mailing_state, mailing_zip, target_towns}}) -> saves whatever
 *     fields were typed into the "fill in what's missing" popup, then re-validates
 *     and queues the same way queue_batch does. A lead still missing something
 *     after this (e.g. left blank, or a town that still doesn't resolve) comes
 *     back in 'skipped' same as before — never silently guessed.
 *   - mark_mailed:          ids[] -> bulk "Mark as mailed"
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';
header('Content-Type: application/json');

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); echo json_encode(['error' => 'Forbidden']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403); echo json_encode(['error' => 'Invalid request token']); exit;
}

$action = (string) ($_POST['action'] ?? '');
$ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));

if ($action === 'validate_batch' || $action === 'queue_batch') {
    if (!$ids) { echo json_encode(['error' => 'No leads selected']); exit; }
    if (count($ids) > SALES_CRM_BATCH_LIMIT) {
        echo json_encode(['error' => 'Limit ' . SALES_CRM_BATCH_LIMIT . ' per batch — ' . count($ids) . ' selected. Pick fewer.']);
        exit;
    }
    $service = (string) ($_POST['service'] ?? '');
    if ($service === '') { echo json_encode(['error' => 'Pick a service first']); exit; }

    $result = sales_crm_batch_validate($ids, $service);
    if ($action === 'validate_batch') {
        echo json_encode(['ok' => true, 'valid' => array_column($result['valid'], 'lead_id'), 'skipped' => $result['skipped']]);
        exit;
    }
    if (!$result['valid']) { echo json_encode(['error' => 'Every selected lead was skipped — nothing to build.', 'skipped' => $result['skipped']]); exit; }

    $queued = sales_crm_batch_queue($result['valid'], $service);
    echo json_encode(['ok' => true, 'demo_ids' => $queued['demo_ids'], 'skipped' => $result['skipped']]);
    exit;
}

if ($action === 'fill_missing_and_queue') {
    if (!$ids) { echo json_encode(['error' => 'No leads selected']); exit; }
    if (count($ids) > SALES_CRM_BATCH_LIMIT) {
        echo json_encode(['error' => 'Limit ' . SALES_CRM_BATCH_LIMIT . ' per batch — ' . count($ids) . ' selected. Pick fewer.']);
        exit;
    }
    $service = (string) ($_POST['service'] ?? '');
    if ($service === '') { echo json_encode(['error' => 'Pick a service first']); exit; }

    $fills = json_decode((string) ($_POST['fills'] ?? '{}'), true);
    if (!is_array($fills)) $fills = [];
    $allowed = ['mailing_street', 'mailing_city', 'mailing_state', 'mailing_zip', 'target_towns'];
    foreach ($fills as $leadId => $fields) {
        $leadId = (int) $leadId;
        if ($leadId <= 0 || !is_array($fields)) continue;
        $toSave = [];
        foreach ($allowed as $k) {
            if (isset($fields[$k]) && trim((string) $fields[$k]) !== '') $toSave[$k] = trim((string) $fields[$k]);
        }
        if ($toSave) sales_update_prospect($leadId, $toSave);
    }

    $result = sales_crm_batch_validate($ids, $service);
    if (!$result['valid']) { echo json_encode(['error' => 'Still nothing to build — check what was entered.', 'skipped' => $result['skipped']]); exit; }

    $queued = sales_crm_batch_queue($result['valid'], $service);
    echo json_encode(['ok' => true, 'demo_ids' => $queued['demo_ids'], 'skipped' => $result['skipped']]);
    exit;
}

if ($action === 'mark_mailed') {
    if (!$ids) { echo json_encode(['error' => 'No leads selected']); exit; }
    $result = sales_crm_batch_mark_mailed($ids);
    echo json_encode(['ok' => true, 'marked' => $result['ok_ids'], 'errors' => $result['errors']]);
    exit;
}

echo json_encode(['error' => 'Unknown action']);
