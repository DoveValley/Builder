<?php
/**
 * admin/pluscities_ctm.php — standalone CTM phone-number tool. Buy a real
 * number (city/state resolved to an area code the same way Site Factory's
 * batch tool does) or register one bought elsewhere, then operate on
 * checked rows with a shared action bar (set routing, set description,
 * remove from list, release from CTM) — same checkbox-then-apply shape as
 * the batch target-list editor's own CTM buttons.
 *
 * Deliberately standalone, 2026-12-23, Scott's explicit call: no client_id,
 * no page_id, no DNI config read or written here — "Description" is a
 * free-text label (also pushed to CTM's own number label, since CTM only
 * has the one such field), not a real pluscities_clients/*.json reference.
 * Getting a number from here into a client's actual Dynamic Number
 * Insertion setup (admin/pluscities_engagement.php) is a manual copy-paste,
 * on purpose.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/calltrackingmetrics.php';
require_once __DIR__ . '/../includes/pluscities_ctm_tab.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() !== 'super_admin') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}
$numbers = pluscities_ctm_numbers();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>CTM — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php lpc_admin_open('pluscities_ctm', 'CTM'); ?>
<style>
table.pc-ctm-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.pc-ctm-table th,table.pc-ctm-table td{text-align:left;padding:8px 10px;border-bottom:1px solid #e5e7eb;vertical-align:top;}
table.pc-ctm-table th{color:var(--pc-muted,#52607a);font-weight:700;font-size:.78rem;text-transform:uppercase;}
.pc-ctm-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:14px;padding-top:14px;border-top:1px solid #e5e7eb;}
.pc-ctm-toolbar input[type=text]{padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;">Buy a new number</h3>
    <form method="post" action="pluscities_ctm_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="buy">
        <div class="pc-form-row">
            <div class="fg" style="max-width:160px;"><label>CTM Account ID</label>
                <input type="text" name="account_id" value="152479"></div>
            <div class="fg" style="max-width:200px;"><label>City</label>
                <input type="text" name="city" placeholder="Aurora"></div>
            <div class="fg" style="max-width:90px;"><label>State</label>
                <input type="text" name="ss" placeholder="OH" maxlength="2"></div>
            <div class="fg" style="max-width:140px;"><label>Area Code (override)</label>
                <input type="text" name="area_code_override" placeholder="optional"></div>
        </div>
        <div class="pc-form-row">
            <div class="fg"><label>Description</label>
                <input type="text" name="description" placeholder="Septic Partners — Cuyahoga County"></div>
            <div class="fg" style="max-width:220px;"><label>Route calls to (optional)</label>
                <input type="text" name="routed_to" placeholder="330-366-8873"></div>
        </div>
        <p style="color:var(--pc-muted,#52607a);font-size:.82rem;margin:4px 0 14px;">
            Resolves City/State to a real area code the same way the Site Factory batch tool does (instant lookup
            first, a real AI+web-search check — cached fleet-wide — only if that comes back empty), then picks the
            most memorable available number in that area code and buys it for real. An Area Code override skips
            the lookup entirely. This spends real money.
        </p>
        <button type="submit" class="btn-open">Buy Number</button>
    </form>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Register a number bought elsewhere</h3>
    <form method="post" action="pluscities_ctm_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="register">
        <div class="pc-form-row">
            <div class="fg" style="max-width:160px;"><label>CTM Account ID</label>
                <input type="text" name="account_id" value="152479"></div>
            <div class="fg" style="max-width:200px;"><label>Phone Number</label>
                <input type="text" name="phone" placeholder="(216) 555-1234"></div>
            <div class="fg"><label>Description</label>
                <input type="text" name="description"></div>
        </div>
        <div class="pc-form-row">
            <div class="fg" style="max-width:220px;"><label>Route calls to (optional)</label>
                <input type="text" name="routed_to"></div>
        </div>
        <button type="submit" class="btn-open">Add to list</button>
    </form>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Numbers (<?= count($numbers) ?>)</h3>
    <?php if (!$numbers): ?>
        <p style="color:var(--pc-muted,#52607a);">None yet.</p>
    <?php else: ?>
    <form method="post" action="pluscities_ctm_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <table class="pc-ctm-table">
            <tr><th></th><th>Phone</th><th>Account</th><th>Description</th><th>Routed To</th></tr>
            <?php foreach ($numbers as $row): ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= h($row['id']) ?>"></td>
                    <td><?= h($row['phone'] ?? '') ?></td>
                    <td><?= h($row['account_id'] ?? '') ?></td>
                    <td><?= h($row['description'] ?? '') ?></td>
                    <td><?= h($row['routed_to'] ?? '') ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <div class="pc-ctm-toolbar">
            <input type="text" name="new_routed_to" placeholder="new destination number">
            <button type="submit" name="do" value="set_routing">Set Routing</button>
            <span style="color:#d1d5db;">|</span>
            <input type="text" name="new_description" placeholder="new description">
            <button type="submit" name="do" value="set_description">Set Description</button>
            <span style="color:#d1d5db;">|</span>
            <button type="submit" name="do" value="remove">Remove from list</button>
            <button type="submit" name="do" value="release" style="color:#b91c1c;"
                onclick="return confirm('Release every checked number from CTM for real? This is permanent and CTM does not guarantee it can be reclaimed.');">
                Release from CTM
            </button>
        </div>
        <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:8px 0 0;">
            Check one or more rows above, then pick a function — applies to every row checked.
        </p>
    </form>
    <?php endif; ?>
</div>
<?php lpc_admin_close(); ?>
