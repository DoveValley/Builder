<?php
/**
 * prospect_preview.php — public router for a Sales CRM prospect preview
 * (PROSPECT_PREVIEW_SPEC.md). No admin auth — this is the link mailed to a
 * prospect and the URL chromium hits to screenshot/print the same page, so
 * it must render identically for both. Never indexed (X-Robots-Tag below);
 * never linked from anywhere public.
 *
 * Reached at /preview/<token> via the .htaccess rewrite to
 * prospect_preview.php?t=<token>; also works directly as ?t=<token>.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/sales_prospecting.php';
require_once __DIR__ . '/includes/sales_crm.php';
require_once __DIR__ . '/includes/sales_crm_demo.php';

header('X-Robots-Tag: noindex, nofollow');

$token = (string) ($_GET['t'] ?? '');
if (!preg_match('/^[a-f0-9]{24}$/', $token)) { http_response_code(404); header('Content-Type: text/plain'); echo 'Not found.'; exit; }

// Gated on html_path existing, NOT on status === 'ready' — the build job
// itself (includes/sales_crm_demo_build_cli.php) fetches this same URL via
// chromium to produce the screenshot/PDF, before status ever reaches
// "ready". Gating on status here would make that fetch 404 on every build.
// A "failed" demo with no html_path (e.g. the homepage itself never loaded)
// still correctly 404s below either way.
$demo = sales_crm_demo_get_by_token($token);
if (!$demo || $demo['html_path'] === '') {
    http_response_code(404); header('Content-Type: text/plain'); echo 'This preview is not available.'; exit;
}
if ($demo['expires_at'] !== '' && $demo['expires_at'] < gmdate('Y-m-d H:i:s')) {
    http_response_code(410); header('Content-Type: text/plain'); echo 'This preview has expired.'; exit;
}
// ?print=1 serves the shorter, print-packet variant (header+hero+first two
// sections, see includes/sales_crm_demo_build_cli.php) from the SAME token
// dir — a sibling file, not a separate demo/token. Added after confirming
// live that rendering that variant from a local file:// page (the original
// approach) produced completely broken CSS/layout, while this exact real
// HTTPS route already renders the full page perfectly — routing the print
// PDF through here too, instead of a local file, is what actually works.
$htmlPath = $demo['html_path'];
if (!empty($_GET['print'])) {
    $printPath = dirname($htmlPath) . '/print.html';
    if (is_file($printPath)) $htmlPath = $printPath;
}

if (!is_file($htmlPath)) {
    http_response_code(404); header('Content-Type: text/plain'); echo 'This preview is not available.'; exit;
}

// "Opened" means a real visit, not chromium's own screenshot/PDF pass (same
// process, same code path) and not an already-logged-in admin checking their
// own work — per the spec, log an opening but don't claim it as proof the
// owner read it either way.
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$isAdmin = !empty($_SESSION['admin_logged_in']);
$isBotOrChromiumScreenshot = $ua === '' || preg_match('/bot|crawl|spider|headlesschrome|lighthouse|pagespeed/i', $ua);
if (!$isAdmin && !$isBotOrChromiumScreenshot) {
    $db = sales_crm_db();
    $db->prepare('UPDATE lead_demos SET open_count = open_count + 1, last_opened_at = ? WHERE id = ?')
        ->execute([gmdate('Y-m-d H:i:s'), $demo['id']]);
    sales_crm_log_activity((int) $demo['lead_id'], 'preview_open', '', 'Preview opened (' . $demo['service'] . ', ' . $demo['city'] . ')');
}

header('Content-Type: text/html; charset=utf-8');
readfile($htmlPath);
