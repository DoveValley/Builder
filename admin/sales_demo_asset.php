<?php
/**
 * admin/sales_demo_asset.php — admin-only file server for a demo's own PNG/
 * PDF (the print packet), by token. Separate from prospect_preview.php
 * (public, HTML only, no auth) since these files are for Scott to review/
 * print, not something a prospect is ever sent a direct link to.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); exit('Forbidden');
}

$token = (string) ($_GET['token'] ?? '');
$file = (string) ($_GET['file'] ?? '');
if (!preg_match('/^[a-f0-9]{24}$/', $token) || !in_array($file, ['shot.png', 'packet.pdf'], true)) {
    http_response_code(400); exit('Bad request');
}

$demo = sales_crm_demo_get_by_token($token);
if (!$demo) { http_response_code(404); exit('Not found'); }

$path = sales_crm_demo_storage_dir() . '/' . $token . '/' . $file;
$real = realpath($path);
$root = realpath(sales_crm_demo_storage_dir());
if ($real === false || $root === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {
    http_response_code(404); exit('Not found');
}

header('Content-Type: ' . ($file === 'packet.pdf' ? 'application/pdf' : 'image/png'));
header('X-Robots-Tag: noindex, nofollow');
readfile($real);
