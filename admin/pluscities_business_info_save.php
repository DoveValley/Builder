<?php
/** admin/pluscities_business_info_save.php — save handler for admin/pluscities_business_info.php. */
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
$back     = 'pluscities_business_info.php?client_id=' . urlencode($clientId);
if (!pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}
$clients = pluscities_client_ids_for_current_actor();
$client  = $clients[$clientId];

$client['identity']['business_name'] = trim((string) ($_POST['business_name'] ?? ''));
$client['short_business_name'] = trim((string) ($_POST['short_business_name'] ?? ''));
$client['identity']['hubs'][0] = [
    'address' => trim((string) ($_POST['hub_address'] ?? '')),
    'phone'   => pluscities_format_phone((string) ($_POST['hub_phone'] ?? '')),
];
$client['years_in_business'] = trim((string) ($_POST['years_in_business'] ?? '')) === '' ? null : (int) $_POST['years_in_business'];
$client['business_model'] = in_array($_POST['business_model'] ?? '', ['company', 'referral'], true) ? $_POST['business_model'] : 'company';
$client['contact_us_url'] = sanitize_url(trim((string) ($_POST['contact_us_url'] ?? '')));
if (trim((string) ($_POST['radius_minutes'] ?? '')) !== '') {
    $client['radius_minutes'] = max(0, (int) $_POST['radius_minutes']);
}
$client['hours'] = [
    'mon_fri' => trim((string) ($_POST['hours_mon_fri'] ?? '')),
    'sat'     => trim((string) ($_POST['hours_sat'] ?? '')),
    'sun'     => trim((string) ($_POST['hours_sun'] ?? '')),
];

// Licenses: "number|state|trade" per line.
$licenses = [];
foreach (explode("\n", (string) ($_POST['licenses_lines'] ?? '')) as $line) {
    $line = trim($line);
    if ($line === '') continue;
    $parts = array_map('trim', explode('|', $line, 3));
    if (($parts[0] ?? '') === '') continue;
    $licenses[] = ['number' => $parts[0], 'state' => strtoupper($parts[1] ?? ''), 'trade' => $parts[2] ?? ''];
}
$client['licenses'] = $licenses;

$client['banned_phrases'] = pluscities_split_csv_field((string) ($_POST['banned_phrases'] ?? ''));

// One range per line, not comma-separated — a comma inside a range itself
// ("AC Repair: $150-$400") used to collide with the comma delimiter and
// silently mis-split. Matches the Licenses/Reviews fields' own "one per
// line" convention below.
$client['price_ranges'] = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['price_ranges_lines'] ?? ''))), fn($v) => $v !== ''));

// Services Offered — which of the niche's services this specific business
// really does, independent of which pages happen to exist today. Filtered
// against the niche's real service list so a stray/old slug (a service
// since removed from the niche) can't linger here forever.
$niche = pluscities_niche_load($client['niche_id'] ?? '');
$validServiceSlugs = array_column($niche['services'] ?? [], 'slug');
$postedServices = array_map('strval', (array) ($_POST['services'] ?? []));
$client['services'] = array_values(array_intersect($postedServices, $validServiceSlugs));

// Reviews moved to their own tab/save handler, 2026-12-22 — see
// admin/pluscities_reviews.php / admin/pluscities_reviews_save.php.

// These facts feed directly into every regenerated block's content (client
// profile grounding) and the invented_prices/banned_phrases validator checks
// — bump site_rev same as every other client-data edit, so the delivery
// plugin knows to re-fetch once pages are actually regenerated against them.
$client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;

pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
pluscities_log_event($actor, 'edit_business_info', 'client:' . $clientId, '');

header('Location: ' . $back . '&msg=success:Saved'); exit;
