<?php
/**
 * admin/sales_lead_save.php — POST-only JSON endpoint for sales_lead.php
 * (SALES_CRM_SPEC.md Phase 1). Separate from admin/sales_save.php (which
 * stays scoped to the Prospecting table's own inline status/notes/refresh)
 * since this page's actions — editing CRM-only fields, logging activity,
 * status changes that carry a next-step/date — are a different surface,
 * same reasoning sales_prospecting.php's own module-boundary comment gives
 * for keeping sales_prospects single-owned: one file per concern, not one
 * save endpoint trying to cover both.
 *
 * Actions:
 *   - change_status:  status [+ next_step, next_step_date] via sales_crm_change_status()
 *   - update_details: owner_name/email/mailing fields/target_towns/price_quoted/offer
 *   - log_activity:   type, outcome, body [+ status, next_step, next_step_date
 *                      when a quick button also changes status]
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
header('Content-Type: application/json');

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); echo json_encode(['error' => 'Forbidden']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403); echo json_encode(['error' => 'Invalid request token']); exit;
}

$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0 || !sales_get_prospect($id)) { echo json_encode(['error' => 'Lead not found']); exit; }

$action = (string) ($_POST['action'] ?? '');

if ($action === 'change_status') {
    $status = (string) ($_POST['status'] ?? '');
    $nextStep = (string) ($_POST['next_step'] ?? '');
    $nextStepDate = (string) ($_POST['next_step_date'] ?? '');
    $lostReason = (string) ($_POST['lost_reason'] ?? '');
    $result = sales_crm_change_status($id, $status, $nextStep, $nextStepDate, $lostReason);
    echo json_encode($result['ok'] ? ['ok' => true] : ['error' => $result['error']]);
    exit;
}

if ($action === 'update_details') {
    $allowed = ['owner_name', 'email', 'mailing_street', 'mailing_city', 'mailing_state', 'mailing_zip',
        'target_towns', 'price_quoted', 'offer'];
    $fields = [];
    foreach ($allowed as $k) {
        if (isset($_POST[$k])) $fields[$k] = (string) $_POST[$k];
    }
    $ok = $fields ? sales_update_prospect($id, $fields) : true;
    echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
    exit;
}

if ($action === 'log_activity') {
    $type = (string) ($_POST['type'] ?? 'note');
    $outcome = (string) ($_POST['outcome'] ?? '');
    $body = (string) ($_POST['body'] ?? '');

    // A quick button like "Demo booked" both logs the call AND moves the status —
    // apply the status change (with its own next-step/date requirement) first, so
    // a rejected status change doesn't leave an activity row with no status update.
    if (isset($_POST['status']) && $_POST['status'] !== '') {
        $result = sales_crm_change_status($id, (string) $_POST['status'], (string) ($_POST['next_step'] ?? ''), (string) ($_POST['next_step_date'] ?? ''), (string) ($_POST['lost_reason'] ?? ''));
        if (!$result['ok']) { echo json_encode(['error' => $result['error']]); exit; }
    } elseif (isset($_POST['next_step'])) {
        // No status change, but the quick button still carries a next step/date (the
        // "No answer/Voicemail/Talked" buttons, per the spec, always set the next call date).
        sales_update_prospect($id, ['next_step' => (string) $_POST['next_step'], 'next_step_date' => (string) ($_POST['next_step_date'] ?? '')]);
    }

    $ok = sales_crm_log_activity($id, $type, $outcome, $body);
    echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
    exit;
}

if ($action === 'queue_demo') {
    $lead = sales_get_prospect($id);
    $service = (string) ($_POST['service'] ?? '');
    $cityName = trim((string) ($_POST['city'] ?? ''));
    $state = strtoupper(trim((string) ($_POST['state'] ?? '')));
    if ($service === '' || $cityName === '' || $state === '') { echo json_encode(['error' => 'Service, town and state are all required.']); exit; }

    $nicheId = sales_crm_pluscities_niche_id((string) $lead['niche']);
    if (!$nicheId) { echo json_encode(['error' => 'No demo support for niche "' . $lead['niche'] . '" yet.']); exit; }

    $cityId = sales_crm_resolve_city_id($cityName, $state);
    if (!$cityId) { echo json_encode(['error' => 'Could not find "' . $cityName . ', ' . $state . '" in the cities list.']); exit; }

    $result = sales_crm_queue_demo_build($id, $service, $cityId, $state);
    echo json_encode($result['ok'] ? ['ok' => true] : ['error' => $result['error']]);
    exit;
}

echo json_encode(['error' => 'Unknown action']);
