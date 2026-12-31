<?php
/**
 * admin/client_portal_reporting.php — the End Client's Reporting screen:
 * their own clicks + calls (with recordings), read-only. Calls
 * pluscities_render_reporting_card() (includes/pluscities_engagement.php),
 * the exact same function admin/pluscities_engagement.php's own Reporting
 * card uses for agency/admin — one copy of the real logic, not a second one
 * that could drift. No Setup/DNI-configuration controls here on purpose: a
 * client sees results, never manages tracking-number setup.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/calltrackingmetrics.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() !== 'end_client') {
    header('Location: login.php');
    exit;
}

$clientId = lpc_current_actor_client_id();
$client = $clientId ? pluscities_client_load($clientId) : null;
if (!$client) {
    header('Location: login.php');
    exit;
}

$businessName = $client['identity']['business_name'] ?? $clientId;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reporting — <?= h($businessName) ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
table.pc-engage-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.pc-engage-table th,table.pc-engage-table td{text-align:left;padding:8px 10px;border-bottom:1px solid #e5e7eb;}
table.pc-engage-table th{color:var(--pc-muted,#52607a);font-weight:700;font-size:.78rem;text-transform:uppercase;}
</style>
</head>
<?php lpc_admin_open('reporting', 'Reporting'); ?>

<?php pluscities_render_reporting_card($client, $clientId); ?>

<?php lpc_admin_close(); ?>
