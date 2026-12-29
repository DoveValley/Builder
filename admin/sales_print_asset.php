<?php
/**
 * admin/sales_print_asset.php — admin-only file server for a print job's
 * combined/labels PDF, by job directory name. Same reasoning as
 * admin/sales_demo_asset.php: these are for Scott to download/print, not
 * something sent directly to a prospect.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); exit('Forbidden');
}

$job = (string) ($_GET['job'] ?? '');
$file = (string) ($_GET['file'] ?? '');
if (!preg_match('/^[a-f0-9]{16}$/', $job) || !in_array($file, ['combined.pdf', 'labels.pdf'], true)) {
    http_response_code(400); exit('Bad request');
}

$root = realpath(sales_state_dir() . '/sales_crm_print_jobs');
$path = $root . '/' . $job . '/' . $file;
$real = realpath($path);
if ($real === false || $root === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {
    http_response_code(404); exit('Not found');
}

header('Content-Type: application/pdf');
header('X-Robots-Tag: noindex, nofollow');
readfile($real);
