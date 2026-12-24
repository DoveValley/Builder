<?php
/** admin/pluscities_engagement_save.php — save handler for admin/pluscities_engagement.php. */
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
$back     = 'pluscities_engagement.php?client_id=' . urlencode($clientId);
if (!pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}
$clients = pluscities_client_ids_for_current_actor();
$client  = $clients[$clientId];

// Three separate <form>s land on this one handler (Click Tracking's toggle,
// DNI's toggle+cookie-days, and each row's inline Remove) — each only sends
// its own fields, so branching on which form posted avoids one form's
// submission silently clobbering another's setting back to unchecked/blank.
$form = (string) ($_POST['form'] ?? '');
$detail = '';

if ($form === 'click_tracking') {
    $client['engagement_enabled'] = !empty($_POST['engagement_enabled']);
    $detail = 'click_tracking:' . ($client['engagement_enabled'] ? 'on' : 'off');
} elseif ($form === 'dni_toggle') {
    $client['dni_enabled'] = !empty($_POST['dni_enabled']);
    $days = trim((string) ($_POST['dni_cookie_days'] ?? ''));
    $client['dni_cookie_days'] = $days !== '' ? max(1, (int) $days) : 90;
    $client['ctm_account_id'] = trim((string) ($_POST['ctm_account_id'] ?? ''));
    $detail = 'dni:' . ($client['dni_enabled'] ? 'on' : 'off') . ' cookie_days:' . $client['dni_cookie_days'];
} elseif ($form === 'dni_remove') {
    $removeNumber = trim((string) ($_POST['remove_number'] ?? ''));
    $client['dni_numbers'] = array_values(array_filter(
        $client['dni_numbers'] ?? [],
        fn($n) => $n['number'] !== $removeNumber
    ));
    $detail = 'dni_remove:' . $removeNumber;
} else {
    header('Location: ' . $back . '&msg=error:Unknown+form'); exit;
}

// Takes effect on the next page fetch, not a regenerate — same "flip a
// client-level toggle, bump site_rev so the plugin re-pulls" pattern as
// Business Info's contact_us_url.
$client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;

pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
pluscities_log_event($actor, 'edit_engagement_settings', 'client:' . $clientId, $detail);

header('Location: ' . $back . '&msg=success:Saved'); exit;
