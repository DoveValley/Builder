<?php
/**
 * admin/pluscities_track.php — public click-tracking beacon endpoint. The
 * visitor's own browser posts here (via navigator.sendBeacon) when they
 * click the phone number or the Contact Us button on a live PlusCities
 * page — see wp-plugin/pluscities-delivery/pluscities-delivery.php's
 * wp_footer script.
 *
 * Deliberately NOT authenticated with the client's real API key (the bearer
 * token admin/pluscities_sync.php uses) — that key can read/sync a client's
 * whole site, and it would have to ship in public page source for a
 * visitor's browser to use it, which defeats the point of it being secret.
 * Instead each page carries its own narrowly-scoped token (see
 * pluscities_track_token() / includes/pluscities_engagement.php) that's
 * only valid for logging a click against that ONE page_id. Leaking it only
 * lets someone spam that page's click counter, nothing else.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json');
// Called cross-origin from the client's own WordPress domain, not
// app.pluscities.com — sendBeacon doesn't read the response anyway, but a
// permissive header avoids console-level CORS noise for anyone debugging it.
header('Access-Control-Allow-Origin: *');

function pluscities_track_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') pluscities_track_fail(405, 'POST only.');

// sendBeacon with a Blob({type:'application/json'}) arrives as a raw JSON
// body, not $_POST — read it directly.
$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) $body = $_POST;

$pageId      = trim((string) ($body['page_id'] ?? ''));
$eventType   = trim((string) ($body['event_type'] ?? ''));
$token       = trim((string) ($body['token'] ?? ''));
$numberShown = trim((string) ($body['number_shown'] ?? ''));

if ($pageId === '' || $token === '' || !in_array($eventType, ['phone_click', 'contact_click'], true)) {
    pluscities_track_fail(400, 'Missing or invalid fields.');
}

$db = pluscities_db();
$st = $db->prepare('SELECT client_id FROM pages WHERE page_id = ?');
$st->execute([$pageId]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) pluscities_track_fail(404, 'Unknown page.');
$clientId = $row['client_id'];

$secretFile = PLUSCITIES_CLIENTS_SECRETS_DIR . $clientId . '.txt';
if (!is_file($secretFile)) pluscities_track_fail(401, 'Invalid token.');
$secret   = trim((string) file_get_contents($secretFile));
$expected = pluscities_track_token($pageId, $secret);
if (!hash_equals($expected, $token)) pluscities_track_fail(401, 'Invalid token.');

$client = json_decode((string) file_get_contents(PLUSCITIES_CLIENTS_DIR . $clientId . '.json'), true);
if (empty($client['engagement_enabled'])) {
    // Accept-but-ignore, not an error — a client who just flipped tracking
    // off shouldn't make their visitor's browser log a failed network call
    // for whatever page is still cached with the old script on it.
    echo json_encode(['ok' => true, 'logged' => false]);
    exit;
}

pluscities_log_click($clientId, $pageId, $eventType, $numberShown);
echo json_encode(['ok' => true, 'logged' => true]);
