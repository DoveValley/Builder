<?php
/**
 * admin/pluscities_company_photos_save.php — save handler for admin/
 * pluscities_company_photos.php.
 *
 * Photos live at $client['company_photos_by_service'][$service_key][] =
 * {id, url, caption}. 'id' is assigned once at upload and never changes —
 * pluscities_select_top_by_id_hash() (includes/pluscities_writer.php) ranks
 * by this id, not array position, same stability guarantee Reviews already
 * has: deleting one photo never reshuffles which photos show on pages that
 * never referenced it.
 *
 * Content itself needs no backfill — service_gallery reads $client['company_
 * photos_by_service'] live at sync time. The ON/OFF TOGGLE is structural
 * (the block existing on a page at all), so it reuses the existing Backfill
 * mechanism, same split Reviews already established.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_company_photos.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_company_photos.php?msg=error:Invalid+request+token'); exit;
}

$clientId = trim((string) ($_POST['client_id'] ?? ''));
$back     = 'pluscities_company_photos.php?client_id=' . urlencode($clientId);
$actor    = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
$action   = $_POST['action'] ?? '';

if (!$clientId || !pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}
$clientFile = PLUSCITIES_CLIENTS_DIR . $clientId . '.json';
$client = json_decode((string) @file_get_contents($clientFile), true);
if (!$client) { header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit; }

if ($action === 'toggle') {
    $enabled = ($_POST['enabled'] ?? '1') === '1';
    $blocksOff = $client['blocks_off'] ?? [];
    if ($enabled) {
        $blocksOff = array_values(array_diff($blocksOff, ['service_gallery']));
    } elseif (!in_array('service_gallery', $blocksOff, true)) {
        $blocksOff[] = 'service_gallery';
    }
    $client['blocks_off'] = $blocksOff;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'gallery_toggle', 'client:' . $clientId, $enabled ? 'on' : 'off');

    $result = pluscities_backfill_client_missing_blocks($clientId, $actor);
    $msg = $enabled ? 'Photo gallery turned on' : 'Photo gallery turned off';
    if (($result['blocks_added'] ?? 0) || ($result['blocks_removed'] ?? 0)) {
        $msg .= ' — ' . $result['blocks_added'] . ' added, ' . $result['blocks_removed'] . ' removed across ' . $result['pages_touched'] . ' page(s)';
    }
    header('Location: ' . $back . '&msg=success:' . urlencode($msg)); exit;
}

if ($action === 'upload_photo') {
    $serviceKey = trim((string) ($_POST['service_key'] ?? ''));
    $niche = pluscities_niche_resolved($client['niche_id'] ?? '');
    $serviceKeys = array_column($niche['services'] ?? [], 'slug');
    if ($serviceKey === '' || !in_array($serviceKey, $serviceKeys, true)) {
        header('Location: ' . $back . '&msg=error:Unknown+service'); exit;
    }
    $upload = $_FILES['photo_file'] ?? null;
    if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
        header('Location: ' . $back . '&msg=error:Photo+upload+failed'); exit;
    }
    // Same save_uploaded_file() every other photo upload in this platform
    // already uses (admin/pluscities_photos_save.php) — resize, convert to
    // WebP, validate type/size once, in one place.
    $saved = save_uploaded_file(
        $upload['tmp_name'], $clientId . '_gallery_' . $serviceKey, $upload['name'],
        PLUSCITIES_UPLOADS_DIR . 'photos/', PLUSCITIES_UPLOADS_URL . 'photos/'
    );
    if (!$saved) {
        header('Location: ' . $back . '&msg=error:Could+not+process+that+image'); exit;
    }
    $photo = [
        'id'      => 'photo_' . bin2hex(random_bytes(6)),
        'url'     => $saved,
        'caption' => trim((string) ($_POST['caption'] ?? '')),
    ];
    $client['company_photos_by_service'][$serviceKey][] = $photo;
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'add_company_photo', 'client:' . $clientId, $serviceKey);
    header('Location: ' . $back . '&msg=success:Photo+added'); exit;
}

if ($action === 'delete_photo') {
    $serviceKey = trim((string) ($_POST['service_key'] ?? ''));
    $photoId    = trim((string) ($_POST['photo_id'] ?? ''));
    $photos     = $client['company_photos_by_service'][$serviceKey] ?? [];
    $client['company_photos_by_service'][$serviceKey] = array_values(array_filter($photos, fn($p) => ($p['id'] ?? '') !== $photoId));
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'delete_company_photo', 'client:' . $clientId, $photoId);
    header('Location: ' . $back . '&msg=success:Photo+deleted'); exit;
}

header('Location: ' . $back . '&msg=error:Unknown+action'); exit;
