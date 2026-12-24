<?php
/**
 * admin/pluscities_dni_numbers_save.php — add/update one tracking-number ->
 * cities mapping for Dynamic Number Insertion. Separate from
 * admin/pluscities_engagement_save.php (which handles the flat on/off +
 * cookie-days settings) since this is list CRUD, not a settings flip.
 *
 * Keyed by the number string itself, not an array index — editing means
 * "find the row whose number was originally this value and replace it"
 * (original_number), so the admin UI never has to track index positions
 * across page reloads.
 */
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

$number         = trim((string) ($_POST['number'] ?? ''));
$originalNumber = trim((string) ($_POST['original_number'] ?? ''));
$cityIds        = array_values(array_unique(array_filter((array) ($_POST['city_ids'] ?? []), fn($v) => is_string($v) && $v !== '')));

if ($number === '') {
    header('Location: ' . $back . '&msg=error:A+phone+number+is+required'); exit;
}

$numbers = $client['dni_numbers'] ?? [];

// One city only ever belongs to one number — pull these cities out of every
// OTHER number's list first, so a reassignment here can't leave the same
// city double-booked. Matches what the Setup card's own copy tells the admin.
foreach ($numbers as &$n) {
    if ($n['number'] === $originalNumber) continue;
    $n['city_ids'] = array_values(array_diff($n['city_ids'] ?? [], $cityIds));
}
unset($n);

$found = false;
foreach ($numbers as &$n) {
    if ($originalNumber !== '' && $n['number'] === $originalNumber) {
        $n = ['number' => $number, 'city_ids' => $cityIds];
        $found = true;
        break;
    }
}
unset($n);
if (!$found) {
    // Adding fresh, or the original number was renamed and no longer
    // matches anything on file — append either way rather than silently
    // dropping the edit.
    $numbers[] = ['number' => $number, 'city_ids' => $cityIds];
}

// Drop any number left with zero cities after the reassignment above, except
// the one just being saved (which is allowed to start empty — a number can
// be added before its cities are decided).
$numbers = array_values(array_filter(
    $numbers,
    fn($n) => $n['number'] === $number || !empty($n['city_ids'])
));

$client['dni_numbers'] = $numbers;
$client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;

pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
pluscities_log_event($actor, 'edit_dni_number', 'client:' . $clientId, $number . ' -> ' . implode(',', $cityIds));

header('Location: ' . $back . '&msg=success:Saved'); exit;
