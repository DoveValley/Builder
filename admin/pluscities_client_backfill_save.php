<?php
/**
 * admin/pluscities_client_backfill_save.php — save handler for the "Backfill
 * now" button on the client Overview health card (admin/pluscities_client_
 * overview.php). Thin wrapper over pluscities_backfill_client_missing_
 * blocks() (includes/pluscities_lifecycle.php) — catches every one of this
 * client's pages up to its niche's current block set (adds whatever's
 * missing AND removes whatever's no longer wanted) — same mechanism used
 * by hand for Septic's 23 pages, 2026-12-22, later generalized the same day
 * to also handle a block being cut (Septic's `seasonal_guide`), not just added.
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
$back = 'pluscities_client_overview.php?client_id=' . urlencode($clientId);
if ($clientId === '' || !pluscities_actor_can_access_client($clientId)) {
    header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
}

$actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
$result = pluscities_backfill_client_missing_blocks($clientId, $actor);

if (!$result['ok']) {
    header('Location: ' . $back . '&msg=error:' . urlencode(implode(' ', $result['errors']) ?: 'Backfill failed')); exit;
}

$parts = [];
if ($result['blocks_added'] > 0) $parts[] = $result['blocks_added'] . ' block(s) added';
if ($result['blocks_removed'] > 0) $parts[] = $result['blocks_removed'] . ' block(s) removed';
$msg = $parts
    ? implode(', ', $parts) . ' across ' . $result['pages_touched'] . ' page(s)'
    : 'Every page already matched what the niche expects';
if ($result['pages_skipped_locked'] > 0) $msg .= ' (' . $result['pages_skipped_locked'] . ' locked page(s) skipped)';
if ($result['errors']) $msg .= ' — ' . count($result['errors']) . ' error(s), see log';

header('Location: ' . $back . '&msg=' . ($result['errors'] ? 'warning:' : 'success:') . urlencode($msg));
