<?php
/**
 * admin/sales_today.php — Phase 4's "Today" dashboard (SALES_CRM_SPEC.md):
 * Overdue, Calls due today, Demos today. Read-mostly view over
 * includes/sales_crm_today.php; the only writes on this page are the same
 * quick outcome buttons already on sales_lead.php, reused here via the same
 * sales_lead_save.php endpoint so there's one save path, not two.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';
require_once __DIR__ . '/../includes/sales_crm_today.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$lists = sales_crm_today_lists();
$statusLabels = sales_crm_status_labels();

$quickButtons = [
    'no_answer'      => ['No answer', ''],
    'voicemail'      => ['Voicemail', ''],
    'talked'         => ['Talked', ''],
    'demo_booked'    => ['Demo booked', 'demo_booked'],
    'not_interested' => ['Not interested', 'not_interested'],
];

function sales_today_render_section(string $title, array $rows, array $statusLabels, array $quickButtons): void
{
    echo '<div class="pc-card">';
    echo '<h3 style="margin-top:0;">' . h($title) . ' (' . count($rows) . ')</h3>';
    if (!$rows) {
        echo '<p style="color:var(--pc-muted,#52607a);font-size:.84rem;">Nothing here.</p></div>';
        return;
    }
    echo '<table class="scrm-batch-table"><thead><tr>'
        . '<th>Company</th><th>Phone</th><th>Town</th><th>Last note</th><th>Funnel status</th><th>Next step</th><th>Preview</th><th>Quick outcome</th>'
        . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr' . ($r['opened_recently'] ? ' style="background:#f0fdf4;"' : '') . '>';
        echo '<td><a href="sales_lead.php?id=' . (int) $r['id'] . '">' . h($r['business_name']) . '</a>'
            . ($r['opened_recently'] ? ' <span class="scrm-pill scrm-pill-ready" style="margin-left:4px;">opened recently</span>' : '') . '</td>';
        echo '<td>' . ($r['phone'] !== '' ? '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $r['phone'])) . '">' . h($r['phone']) . '</a>' : '&mdash;') . '</td>';
        echo '<td>' . h($r['town_label'] ?: '&mdash;') . '</td>';
        echo '<td style="max-width:220px;font-size:.8rem;">' . h($r['last_note'] ?: '&mdash;') . '</td>';
        echo '<td>' . h($statusLabels[$r['status']] ?? $r['status']) . '</td>';
        echo '<td>' . h($r['next_step'] ?: '&mdash;') . ' <span style="color:var(--pc-muted,#52607a);">' . h(substr((string) $r['next_step_date'], 0, 10)) . '</span></td>';
        echo '<td>' . ($r['preview_token'] !== '' ? '<a href="/preview/' . h($r['preview_token']) . '" target="_blank">Open</a>' : '&mdash;') . '</td>';
        echo '<td class="scrm-quick-buttons" style="margin:0;display:flex;gap:4px;flex-wrap:wrap;">';
        foreach ($quickButtons as $label => [$btnLabel, $statusOnClick]) {
            echo '<button type="button" class="btn-sm-outline scrm-today-quick-btn" data-lead="' . (int) $r['id'] . '" data-outcome="' . h($btnLabel) . '" data-status="' . h($statusOnClick) . '">' . h($btnLabel) . '</button>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Today — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
table.scrm-batch-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.scrm-batch-table th,table.scrm-batch-table td{padding:7px 9px;border-bottom:1px solid #f1f5f9;text-align:left;vertical-align:top;}
.scrm-pill{font-size:.68rem;font-weight:700;text-transform:uppercase;padding:2px 7px;border-radius:10px;}
.scrm-pill-ready{background:#dcfce7;color:#166534;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('today'); ?>

<?php
sales_today_render_section('Overdue', $lists['overdue'], $statusLabels, $quickButtons);
sales_today_render_section('Calls due today', $lists['calls_today'], $statusLabels, $quickButtons);
sales_today_render_section('Demos today', $lists['demos_today'], $statusLabels, $quickButtons);
?>

<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    function post(data) {
        var body = new URLSearchParams(Object.assign({csrf_token: csrfToken}, data));
        return fetch('sales_lead_save.php', {method: 'POST', body: body}).then(function(r) { return r.json(); });
    }
    function promptNextStep() {
        var today = new Date();
        today.setDate(today.getDate() + 1);
        var suggested = today.toISOString().slice(0, 10);
        var step = prompt('Next step (e.g. "First call"):', 'First call');
        if (step === null) return null;
        var date = prompt('Next step date (YYYY-MM-DD):', suggested);
        if (date === null) return null;
        return {next_step: step, next_step_date: date};
    }
    document.querySelectorAll('.scrm-today-quick-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var ns = promptNextStep();
            if (ns === null) return;
            var data = {id: btn.dataset.lead, action: 'log_activity', type: 'call', outcome: btn.dataset.outcome, next_step: ns.next_step, next_step_date: ns.next_step_date};
            if (btn.dataset.status) data.status = btn.dataset.status;
            post(data).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    });
})();
</script>
