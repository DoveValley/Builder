<?php
/**
 * admin/sales_customer_save.php — POST-only JSON endpoint for the Customer
 * system (CUSTOMERS_TAB_SPEC.md + SIGNUP_TRACKING_SPEC.md), called from the
 * Sign-up/Order/Setup boxes on sales_lead.php. Separate from
 * admin/sales_lead_save.php on purpose — same reasoning that file's own
 * docblock gives for being its own endpoint: a different surface, not a
 * second save handler bolted onto the Pipeline one.
 *
 * Actions: mark_link_sent, update_setup, change_stage, log_call, review_call,
 * link_existing_client.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_customers.php';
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

if ($action === 'mark_link_sent') {
    $priceLabel = (string) ($_POST['price_label'] ?? '');
    $link = (string) ($_POST['link'] ?? '');
    if ($link === '') { echo json_encode(['error' => 'No link to save']); exit; }
    $ok = sales_customer_mark_link_sent($id, $priceLabel, $link);
    echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
    exit;
}

if ($action === 'update_setup') {
    if (!sales_customer_get($id)) { echo json_encode(['error' => 'Not a customer yet']); exit; }
    $allowed = ['setup_towns', 'setup_services', 'setup_phone', 'setup_website_access', 'setup_claims', 'setup_approver', 'monthly_price'];
    $fields = [];
    foreach ($allowed as $k) { if (isset($_POST[$k])) $fields[$k] = (string) $_POST[$k]; }
    $ok = sales_customer_update_setup($id, $fields);
    echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
    exit;
}

if ($action === 'change_stage') {
    $stage = (string) ($_POST['stage'] ?? '');
    $result = sales_customer_change_stage($id, $stage);
    echo json_encode($result['ok'] ? ['ok' => true] : ['error' => $result['error']]);
    exit;
}

if ($action === 'log_call') {
    if (!sales_customer_get($id)) { echo json_encode(['error' => 'Not a customer yet']); exit; }
    $callAt = (string) ($_POST['call_at'] ?? gmdate('Y-m-d H:i:s'));
    $duration = max(0, (int) ($_POST['duration_seconds'] ?? 0));
    $caller = (string) ($_POST['caller_number'] ?? '');
    $ok = sales_customer_log_call($id, $callAt, $duration, $caller);
    echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
    exit;
}

if ($action === 'review_call') {
    $callId = (int) ($_POST['call_id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');
    $ok = $callId > 0 && sales_customer_review_call($callId, $status);
    echo json_encode($ok ? ['ok' => true] : ['error' => 'Save failed']);
    exit;
}

if ($action === 'link_existing_client') {
    $clientId = (string) ($_POST['client_id'] ?? '');
    if ($clientId === '') { echo json_encode(['error' => 'Pick a client first']); exit; }
    $result = sales_customer_link_existing_client($id, $clientId);
    echo json_encode($result['ok'] ? ['ok' => true] : ['error' => $result['error']]);
    exit;
}

echo json_encode(['error' => 'Unknown action']);
