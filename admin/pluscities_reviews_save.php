<?php
/**
 * admin/pluscities_reviews_save.php — save handler for admin/pluscities_reviews.php.
 *
 * Reviews live at $client['reviews_by_city'][$city_id][] = {id, text, author,
 * rating, source}. 'id' is assigned once, here, at creation (add_review or
 * import_csv) and never changes — pluscities_select_top_reviews() (includes/
 * pluscities_writer.php) ranks by this id, not by array position, so editing
 * one review never reshuffles which reviews show on pages for any OTHER
 * review (Scott, 2026-12-22).
 *
 * Reviews content itself needs no backfill step — reviews_from_city reads
 * $client['reviews_by_city'] live at sync time, nothing stored to go stale.
 * The ON/OFF TOGGLE is different: it's a structural change (the block
 * existing on a page at all), so it reuses the same Backfill mechanism
 * already built for the niche-level `hazards` cut, not a new auto-push.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_reviews.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_reviews.php?msg=error:Invalid+request+token'); exit;
}

$clientId = trim((string) ($_POST['client_id'] ?? ''));
$back     = 'pluscities_reviews.php?client_id=' . urlencode($clientId);
$actor    = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
$action   = $_POST['action'] ?? '';

if (!$clientId || !pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}
$clientFile = PLUSCITIES_CLIENTS_DIR . $clientId . '.json';
$client = json_decode((string) @file_get_contents($clientFile), true);
if (!$client) { header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit; }

function pluscities_new_review_id(): string
{
    return 'rev_' . bin2hex(random_bytes(6));
}

function pluscities_valid_review_source(string $s): string
{
    return in_array($s, ['google', 'facebook'], true) ? $s : 'other';
}

if ($action === 'toggle') {
    $enabled = ($_POST['enabled'] ?? '1') === '1';
    $blocksOff = $client['blocks_off'] ?? [];
    if ($enabled) {
        $blocksOff = array_values(array_diff($blocksOff, ['reviews_from_city']));
    } elseif (!in_array('reviews_from_city', $blocksOff, true)) {
        $blocksOff[] = 'reviews_from_city';
    }
    $client['blocks_off'] = $blocksOff;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'reviews_toggle', 'client:' . $clientId, $enabled ? 'on' : 'off');

    // Structural change — reaches already-built pages via the same Backfill
    // mechanism the niche-level `hazards` cut used, not a silent auto-push.
    $result = pluscities_backfill_client_missing_blocks($clientId, $actor);
    $msg = $enabled ? 'Reviews turned on' : 'Reviews turned off';
    if (($result['blocks_added'] ?? 0) || ($result['blocks_removed'] ?? 0)) {
        $msg .= ' — ' . $result['blocks_added'] . ' added, ' . $result['blocks_removed'] . ' removed across ' . $result['pages_touched'] . ' page(s)';
    }
    header('Location: ' . $back . '&msg=success:' . urlencode($msg)); exit;
}

if ($action === 'add_review') {
    $cityId = trim((string) ($_POST['city_id'] ?? ''));
    $text   = trim((string) ($_POST['text'] ?? ''));
    $cityIds = array_column($client['target_cities'] ?? [], 'city_id');
    if ($cityId === '' || !in_array($cityId, $cityIds, true) || $text === '') {
        header('Location: ' . $back . '&msg=error:City+and+review+text+are+required'); exit;
    }
    $review = [
        'id'     => pluscities_new_review_id(),
        'text'   => $text,
        'author' => trim((string) ($_POST['author'] ?? '')),
        'rating' => max(1, min(5, (int) ($_POST['rating'] ?? 5))),
        'source' => pluscities_valid_review_source((string) ($_POST['source'] ?? 'other')),
    ];
    $client['reviews_by_city'][$cityId][] = $review;
    // Reviews are live-read, not a stored block snapshot, so there's no
    // regenerate step — but the plugin that fetches/caches each page's HTML
    // only re-fetches when site_rev moves past what it last saw (admin/
    // pluscities_sync.php's $changed gate). Missing this bump was a real bug
    // found live, 2026-12-22: reviews were added correctly, rendered
    // correctly in every direct test, and were STILL invisible on the
    // actual site because the plugin had no signal anything changed.
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'add_review', 'client:' . $clientId, $cityId);
    header('Location: ' . $back . '&msg=success:Review+added'); exit;
}

if ($action === 'edit_review') {
    $cityId   = trim((string) ($_POST['city_id'] ?? ''));
    $reviewId = trim((string) ($_POST['review_id'] ?? ''));
    $text     = trim((string) ($_POST['text'] ?? ''));
    if ($reviewId === '' || $text === '') {
        header('Location: ' . $back . '&msg=error:Review+text+is+required'); exit;
    }
    $reviews = $client['reviews_by_city'][$cityId] ?? [];
    $found = false;
    foreach ($reviews as &$r) {
        if (($r['id'] ?? '') !== $reviewId) continue;
        // 'id' is never touched — same review identity, same rotation rank
        // on every page, before and after this edit (pluscities_select_top_
        // reviews() ranks by id, not by these other fields).
        $r['text']   = $text;
        $r['author'] = trim((string) ($_POST['author'] ?? ''));
        $r['rating'] = max(1, min(5, (int) ($_POST['rating'] ?? 5)));
        $r['source'] = pluscities_valid_review_source((string) ($_POST['source'] ?? 'other'));
        $found = true;
        break;
    }
    unset($r);
    if (!$found) {
        header('Location: ' . $back . '&msg=error:Review+not+found'); exit;
    }
    $client['reviews_by_city'][$cityId] = $reviews;
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'edit_review', 'client:' . $clientId, $reviewId);
    header('Location: ' . $back . '&msg=success:Review+updated'); exit;
}

if ($action === 'delete_review') {
    $cityId   = trim((string) ($_POST['city_id'] ?? ''));
    $reviewId = trim((string) ($_POST['review_id'] ?? ''));
    $reviews  = $client['reviews_by_city'][$cityId] ?? [];
    $client['reviews_by_city'][$cityId] = array_values(array_filter($reviews, fn($r) => ($r['id'] ?? '') !== $reviewId));
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'delete_review', 'client:' . $clientId, $reviewId);
    header('Location: ' . $back . '&msg=success:Review+deleted'); exit;
}

if ($action === 'import_csv') {
    $upload = $_FILES['csv_file'] ?? null;
    if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
        header('Location: ' . $back . '&msg=error:CSV+upload+failed'); exit;
    }
    $mime = mime_content_type($upload['tmp_name']);
    $ext  = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'txt'], true) || !in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/octet-stream'], true)) {
        header('Location: ' . $back . '&msg=error:Please+upload+a+CSV+file'); exit;
    }
    $handle = fopen($upload['tmp_name'], 'r');
    if (!$handle) {
        header('Location: ' . $back . '&msg=error:Could+not+read+CSV+file'); exit;
    }
    $headers = array_map('trim', fgetcsv($handle) ?: []);
    foreach (['city_id', 'text'] as $r) {
        if (!in_array($r, $headers, true)) {
            fclose($handle);
            header('Location: ' . $back . '&msg=error:CSV+must+have+city_id+and+text+columns'); exit;
        }
    }
    $cityIds = array_column($client['target_cities'] ?? [], 'city_id');
    $reviewsByCity = $client['reviews_by_city'] ?? [];
    $added = 0; $skipped = 0;
    while (($row = fgetcsv($handle)) !== false) {
        $data = [];
        foreach ($headers as $i => $h) $data[$h] = trim((string) ($row[$i] ?? ''));
        $cityId = $data['city_id'] ?? '';
        $text   = $data['text'] ?? '';
        if ($cityId === '' || $text === '' || !in_array($cityId, $cityIds, true)) { $skipped++; continue; }
        // Existing review (matched by id, if the CSV is a re-import of an
        // earlier export) gets updated in place rather than duplicated —
        // a fresh row with no id (or an id that's not already on file) is
        // treated as new and gets assigned one.
        $id = trim($data['id'] ?? '');
        $existingIds = array_column($reviewsByCity[$cityId] ?? [], 'id');
        if ($id === '' || !in_array($id, $existingIds, true)) $id = pluscities_new_review_id();
        $review = [
            'id'     => $id,
            'text'   => $text,
            'author' => $data['author'] ?? '',
            'rating' => max(1, min(5, (int) ($data['rating'] ?? 5))),
            'source' => pluscities_valid_review_source((string) ($data['source'] ?? 'other')),
        ];
        $reviewsByCity[$cityId] = array_values(array_filter($reviewsByCity[$cityId] ?? [], fn($r) => ($r['id'] ?? '') !== $id));
        $reviewsByCity[$cityId][] = $review;
        $added++;
    }
    fclose($handle);
    $client['reviews_by_city'] = $reviewsByCity;
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json($clientFile, $client);
    pluscities_log_event($actor, 'import_reviews_csv', 'client:' . $clientId, "added=$added skipped=$skipped");
    header('Location: ' . $back . '&msg=success:' . urlencode("$added review(s) imported" . ($skipped ? ", $skipped row(s) skipped" : ''))); exit;
}

header('Location: ' . $back . '&msg=error:Unknown+action'); exit;
