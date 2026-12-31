<?php
/**
 * admin/sales_add_lead.php — manually add one lead directly, bypassing the
 * search/discovery flow (admin/sales_launch.php). Covers two real cases with
 * one simple form instead of two: working a prospect found outside the
 * normal search (status stays early, e.g. New), or a company that wants to
 * buy right now with no prospecting at all (status set straight to Won,
 * same next-step rule as everywhere else — picking Won here immediately
 * creates a real Customer record via sales_crm_change_status()'s own hook,
 * no separate "create a customer" path to maintain).
 *
 * Inserts the base row as a plain, brand-new lead first (status 'new', no
 * next-step requirement), then — only if a different status was actually
 * picked — moves it with sales_crm_change_status(), reusing the exact same
 * validation (next-step/date, lost-reason) every other status change in the
 * app already goes through. Never duplicates that logic here.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$statusLabels = sales_crm_status_labels();
$categories = sales_categories_cached();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired — please try again.';
    } else {
        $businessName = trim((string) ($_POST['business_name'] ?? ''));
        $domain       = trim((string) ($_POST['domain'] ?? ''));
        if ($businessName === '' || $domain === '') {
            $error = 'Business name and website are both required.';
        } else {
            $domain = preg_replace('#^https?://#i', '', $domain);
            $domain = rtrim($domain, '/');

            $db = sales_db();
            $stmt = $db->prepare('INSERT INTO sales_prospects
                (domain, website_url, business_name, phone, niche, city, state, status, notes,
                 found_run_id, found_at, mailing_street, mailing_city, mailing_state, mailing_zip,
                 target_towns)
                VALUES (?, ?, ?, ?, ?, ?, ?, "new", "", "manual", ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $domain,
                'https://' . $domain,
                $businessName,
                trim((string) ($_POST['phone'] ?? '')),
                trim((string) ($_POST['niche'] ?? '')),
                trim((string) ($_POST['city'] ?? '')),
                strtoupper(trim((string) ($_POST['state'] ?? ''))),
                gmdate('c'),
                trim((string) ($_POST['mailing_street'] ?? '')),
                trim((string) ($_POST['mailing_city'] ?? '')),
                strtoupper(trim((string) ($_POST['mailing_state'] ?? ''))),
                trim((string) ($_POST['mailing_zip'] ?? '')),
                trim((string) ($_POST['target_towns'] ?? '')),
            ]);
            $id = (int) $db->lastInsertId();
            sales_crm_log_activity($id, 'note', '', 'Added manually, not from a search.');

            $status = (string) ($_POST['status'] ?? 'new');
            if ($status !== 'new' && isset($statusLabels[$status])) {
                $result = sales_crm_change_status(
                    $id, $status,
                    (string) ($_POST['next_step'] ?? ''),
                    (string) ($_POST['next_step_date'] ?? ''),
                    (string) ($_POST['lost_reason'] ?? '')
                );
                if (!$result['ok']) {
                    // The lead itself is already saved as New — just couldn't also
                    // apply the requested status change (e.g. forgot a next step).
                    // Send them to the company page to finish it there rather than
                    // losing the lead entirely over one missing field.
                    header('Location: sales_lead.php?id=' . $id . '&msg=' . rawurlencode('error:Lead created, but: ' . $result['error']));
                    exit;
                }
            }

            header('Location: sales_lead.php?id=' . $id . '&msg=success:Lead+added');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Add a lead — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.scrm-field{display:flex;flex-direction:column;gap:4px;margin-bottom:12px;max-width:420px;}
.scrm-field label{font-size:.78rem;font-weight:600;color:var(--pc-muted,#52607a);}
.scrm-row{display:flex;gap:10px;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>

<div class="pc-card" style="max-width:480px;">
    <h2 style="margin-top:0;">Add a lead</h2>
    <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin-top:0;">
        For a company that didn't come up in a search — someone you're already working, or someone
        who wants to buy right now. Pick a status below; anything past New will ask for whatever that
        status already requires elsewhere (a next step and date, or a reason for Lost).
    </p>

    <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

    <form method="post" id="scrm-add-lead-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

        <div class="scrm-field"><label>Business name</label><input type="text" name="business_name" required></div>
        <div class="scrm-field"><label>Website</label><input type="text" name="domain" placeholder="example.com" required></div>
        <div class="scrm-field"><label>Phone</label><input type="text" name="phone"></div>
        <div class="scrm-field">
            <label>Niche</label>
            <input type="text" name="niche" list="sales-add-lead-categories" autocomplete="off">
            <datalist id="sales-add-lead-categories">
                <?php foreach ($categories as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?>
            </datalist>
        </div>
        <div class="scrm-row">
            <div class="scrm-field" style="flex:2;"><label>City</label><input type="text" name="city"></div>
            <div class="scrm-field" style="flex:1;"><label>State</label><input type="text" name="state" maxlength="2"></div>
        </div>

        <div class="scrm-field"><label>Mailing street</label><input type="text" name="mailing_street"></div>
        <div class="scrm-row">
            <div class="scrm-field" style="flex:2;"><label>Mailing city</label><input type="text" name="mailing_city"></div>
            <div class="scrm-field" style="flex:1;"><label>Mailing state</label><input type="text" name="mailing_state" maxlength="2"></div>
            <div class="scrm-field" style="flex:1;"><label>Mailing zip</label><input type="text" name="mailing_zip"></div>
        </div>
        <div class="scrm-field"><label>Target towns (comma-separated)</label><input type="text" name="target_towns"></div>

        <div class="scrm-field">
            <label>Starting status</label>
            <select name="status" id="scrm-add-lead-status">
                <?php foreach ($statusLabels as $k => $label): ?>
                    <option value="<?= h($k) ?>" <?= $k === 'new' ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="scrm-add-lead-nextstep" style="display:none;">
            <div class="scrm-row">
                <div class="scrm-field" style="flex:1;"><label>Next step</label><input type="text" name="next_step" placeholder="e.g. First call"></div>
                <div class="scrm-field" style="flex:1;"><label>Next step date</label><input type="date" name="next_step_date"></div>
            </div>
        </div>
        <div id="scrm-add-lead-lostreason" style="display:none;">
            <div class="scrm-field"><label>Lost reason</label><input type="text" name="lost_reason"></div>
        </div>

        <button type="submit" class="pc-btn pc-btn-lime">Add lead</button>
        <a href="sales.php" style="margin-left:10px;">Cancel</a>
    </form>
</div>

<script>
(function() {
    var requiresNextStep = <?= json_encode(array_values(array_filter(array_keys($statusLabels), 'sales_crm_status_requires_next_step'))) ?>;
    var requiresLostReason = <?= json_encode(array_values(array_filter(array_keys($statusLabels), 'sales_crm_status_requires_lost_reason'))) ?>;
    var statusSelect = document.getElementById('scrm-add-lead-status');
    var nextStepBox = document.getElementById('scrm-add-lead-nextstep');
    var lostReasonBox = document.getElementById('scrm-add-lead-lostreason');
    function update() {
        nextStepBox.style.display = requiresNextStep.indexOf(statusSelect.value) !== -1 ? 'block' : 'none';
        lostReasonBox.style.display = requiresLostReason.indexOf(statusSelect.value) !== -1 ? 'block' : 'none';
    }
    statusSelect.addEventListener('change', update);
    update();
})();
</script>
