<?php
/**
 * admin/pluscities_resolve_drivers_ajax.php — thin, read-only wrapper around
 * pluscities_resolve_page_drivers() (docs/pluscities-niche-to-page-
 * architecture.md), for the Add Page screen's live driver-qualification
 * preview. Mutates nothing, so no CSRF token required (same convention as
 * pluscities_clients_save.php?action=search_cities). The real hard gate
 * lives inside pluscities_create_page() itself (includes/pluscities_
 * lifecycle.php) — this endpoint is a preview of the SAME function's
 * output, never a second, independent answer to "does this page qualify."
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

header('Content-Type: application/json');

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Not authorized.']);
    exit;
}

$clientId  = (string) ($_GET['client_id'] ?? '');
$serviceKey = (string) ($_GET['service_key'] ?? '');
$cityId    = (string) ($_GET['city_id'] ?? '');

if (!pluscities_actor_can_access_client($clientId)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Not authorized for this client.']);
    exit;
}

$clients = pluscities_client_ids_for_current_actor();
$client  = $clients[$clientId] ?? null;
if (!$client || $serviceKey === '' || $cityId === '') {
    echo json_encode(['legacy' => true, 'ok' => true]);
    exit;
}

$plan = pluscities_resolve_page_drivers($client['niche_id'] ?? '', $serviceKey, $cityId);
echo json_encode($plan);
