<?php
/** admin/pluscities_hub_edit_save.php — save handler for admin/pluscities_hub_edit.php. */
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
$back     = 'pluscities_hub_edit.php?client_id=' . urlencode($clientId);
if (!pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}
$clients = pluscities_client_ids_for_current_actor();
$client  = $clients[$clientId];

// The form is now split in two (Page Settings vs Content — 2026-11-29, so a
// risky structural change like disabling the page or changing its slug
// isn't bundled into the same one-click Save as a harmless text edit, and
// each half can carry its own confirm() guard client-side). Each POST only
// carries its own half's fields, so merge onto the EXISTING hub_content
// instead of rebuilding the whole array — otherwise saving one half would
// silently blank out the other.
$hub = $client['hub_content'] ?? [];
$which = (string) ($_POST['which'] ?? '');
$alertOverride = null;

if ($which === 'content') {
    $cityFormat = (string) ($_POST['hub_city_format'] ?? 'simple');
    if (!in_array($cityFormat, ['simple', 'compact', 'detailed', 'custom'], true)) $cityFormat = 'simple';
    $hub['top_text']               = (string) ($_POST['top_text'] ?? '');
    $hub['footer_text']            = (string) ($_POST['footer_text'] ?? '');
    $hub['hub_city_format']        = $cityFormat;
    $hub['hub_city_format_custom'] = (string) ($_POST['hub_city_format_custom'] ?? '');
} elseif ($which === 'locations') {
    // Locations are a pure display-grouping label, deliberately NOT the same
    // thing as identity.hubs (a client's real physical address/phone) —
    // location_label is the one editable word choice for the overall concept
    // (default "Location"); each individual location's own name is separate.
    $ids   = (array) ($_POST['loc_id'] ?? []);
    $names = (array) ($_POST['loc_name'] ?? []);
    $locations = [];
    $validIds  = [];
    foreach ($ids as $i => $id) {
        $id   = trim((string) $id);
        $name = trim((string) ($names[$i] ?? ''));
        if ($id === '' || $name === '') continue; // a row added client-side and left blank
        $locations[] = ['id' => $id, 'name' => $name];
        $validIds[$id] = true;
    }
    $hub['locations'] = $locations;

    $label = trim((string) ($_POST['location_label'] ?? ''));
    $hub['location_label'] = $label !== '' ? $label : 'Location';

    // Only this client's real live pages' cities — the exact set the hub page
    // itself groups, same source $liveCities on the edit screen already uses.
    // Never silently drop an assignment for a city this screen doesn't show.
    $stmt = pluscities_db()->prepare('SELECT city_id FROM pages WHERE client_id = ? AND status = "live" GROUP BY city_id');
    $stmt->execute([$clientId]);
    $liveCityIds = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'city_id');

    $submitted = (array) ($_POST['city_location'] ?? []);
    $cityLocations = [];
    $unassigned = [];
    foreach ($liveCityIds as $cityId) {
        $locId = trim((string) ($submitted[$cityId] ?? ''));
        // A stale browser tab could still submit a now-deleted location's id —
        // treat that exactly like no assignment, not a dangling reference.
        if ($locId !== '' && !isset($validIds[$locId])) $locId = '';
        $cityLocations[$cityId] = $locId;
        if ($locId === '') $unassigned[] = $cityId;
    }
    $hub['city_locations'] = $cityLocations;

    $wantsOn = ($_POST['use_locations'] ?? '0') === '1';
    if ($wantsOn && $unassigned) {
        // Save everything else the operator just did (locations, label,
        // whatever assignments DID go through) — only the toggle itself gets
        // force-refused, named, so nothing typed is lost over one missed city.
        $hub['use_locations'] = false;
        $cityNames = array_map('pluscities_city_label', $unassigned);
        $alertOverride = 'warning:' . rawurlencode(
            'Not turned on — these cities still need a location: ' . implode(', ', $cityNames)
        );
    } else {
        $hub['use_locations'] = $wantsOn;
    }
} elseif ($which === 'custom_layout') {
    // Deliberately no "every city must be assigned" style gate here, unlike
    // Locations above — once an agency owns the whole layout, how (or
    // whether) to handle an unassigned city is their own markup's choice,
    // not a rule the built-in render needs to protect itself with.
    $mode = (string) ($_POST['layout_mode'] ?? 'builtin');
    $hub['layout_mode'] = $mode === 'custom' ? 'custom' : 'builtin';
    $hub['custom_html'] = (string) ($_POST['custom_html'] ?? '');
} else {
    // enabled/pill_enabled arrive as '0'/'1' from a hidden+checkbox pair so an
    // unchecked box is still distinguishable from "this form didn't touch it".
    $hub['enabled']      = ($_POST['enabled'] ?? '1') === '1';
    $hub['pill_enabled'] = ($_POST['pill_enabled'] ?? '1') === '1';
    $hub['pill_text']    = (string) ($_POST['pill_text'] ?? '');

    $client['url_base_path'] = trim((string) ($_POST['url_base_path'] ?? 'service-area')) ?: 'service-area';
    $client['slug_pattern']  = trim((string) ($_POST['slug_pattern'] ?? ''));
    $client['prefix_service_pages'] = ($_POST['prefix_service_pages'] ?? '1') === '1';

    // Must be one of this client's own real target cities, or blank — same
    // stale-tab-submission guard as city_locations above, so a leftover form
    // value from before a city was removed can't silently mark the wrong city
    // as the core location.
    $submittedCoreCityId = trim((string) ($_POST['core_city_id'] ?? ''));
    $realTargetCityIds = array_column((array) ($client['target_cities'] ?? []), 'city_id');
    $client['core_city_id'] = in_array($submittedCoreCityId, $realTargetCityIds, true) ? $submittedCoreCityId : '';
    $client['core_slug_pattern'] = trim((string) ($_POST['core_slug_pattern'] ?? ''));
}
$client['hub_content'] = $hub;

// Bump site_rev — same signal pluscities_publish_page()/unpublish_page() use
// (includes/pluscities_lifecycle.php) to tell the delivery plugin's poll loop
// something changed and it needs to re-fetch.
$client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;

pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
$detail = in_array($which, ['content', 'locations', 'custom_layout'], true) ? $which : 'settings';
pluscities_log_event($actor, 'edit_hub_content', 'client:' . $clientId, $detail);

header('Location: ' . $back . '&msg=' . ($alertOverride ?? 'success:Saved')); exit;
