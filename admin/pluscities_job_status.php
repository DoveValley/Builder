<?php
/**
 * admin/pluscities_job_status.php — ONE thin JSON polling endpoint for
 * admin/pluscities_job_progress.php, shared across every background-job
 * type (research, bulk page-build, bulk validate/regenerate) instead of
 * pluscities_research_status.php/pluscities_bulk_status.php each existing as
 * a near-identical copy. Added 2026-12-23 alongside the bulk-action job type,
 * collapsing what would have been a 3rd copy into one modular screen — see
 * admin/pluscities_job_progress.php's own doc comment for the full reasoning.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
header('Content-Type: application/json');

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    http_response_code(403); echo json_encode(['error' => 'Not authenticated']); exit;
}
$clientId = $_GET['client_id'] ?? '';
$runId    = $_GET['run_id'] ?? '';
$type     = $_GET['type'] ?? '';
if (!pluscities_actor_can_access_client($clientId)) {
    http_response_code(403); echo json_encode(['error' => 'Client not found']); exit;
}

$status = match ($type) {
    'research'    => pluscities_research_job_status($clientId, $runId),
    'bulk'        => pluscities_bulk_job_status($clientId, $runId),
    'bulk_action' => pluscities_bulk_action_job_status($clientId, $runId),
    default       => null,
};
if ($status === null) {
    echo json_encode(['state' => 'pending', 'done' => 0, 'total' => 0, 'results' => []]); exit;
}
echo json_encode($status);
