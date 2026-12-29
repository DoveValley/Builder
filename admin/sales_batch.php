<?php
/**
 * admin/sales_batch.php — Phase 3's batch build/print progress page
 * (SALES_CRM_SPEC.md). Reached after queuing a batch build from sales.php;
 * shows each lead's demo-build progress (queued/building/ready/failed) AND
 * its own funnel status side by side — these are two different things
 * (Scott asked for status to be unambiguous): "is the demo built yet" is
 * NOT "where is this lead in my sales funnel," and conflating them would
 * make Pipeline/Today confusing once those exist (Phases 4-5).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') { http_response_code(403); exit('Forbidden'); }
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$demoIds = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))));
$demos = sales_crm_batch_status($demoIds);
$statusLabels = sales_crm_status_labels();

$demoStatusLabels = ['queued' => 'Queued', 'building' => 'Building', 'ready' => 'Ready', 'failed' => 'Failed'];
$readyCount = count(array_filter($demos, fn($d) => $d['status'] === 'ready'));
$doneCount = count(array_filter($demos, fn($d) => in_array($d['status'], ['ready', 'failed'], true)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Batch build — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.scrm-batch-bar{height:14px;border-radius:7px;background:#f1f5f9;overflow:hidden;margin:10px 0;}
.scrm-batch-bar-fill{height:100%;background:var(--pc-lime,#c8f55a);transition:width .3s;}
table.scrm-batch-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.scrm-batch-table th,table.scrm-batch-table td{padding:7px 9px;border-bottom:1px solid #f1f5f9;text-align:left;}
.scrm-pill{font-size:.7rem;font-weight:700;text-transform:uppercase;padding:2px 8px;border-radius:10px;}
.scrm-pill-queued{background:#f1f5f9;color:#52607a;}
.scrm-pill-building{background:#fef3c7;color:#92400e;}
.scrm-pill-ready{background:#dcfce7;color:#166534;}
.scrm-pill-failed{background:#fee2e2;color:#991b1b;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>

<div class="pc-card">
    <h2 style="margin-top:0;">Batch build</h2>
    <p><?= $readyCount ?> of <?= count($demos) ?> ready<?php if ($doneCount < count($demos)): ?> — building&hellip;<?php endif; ?></p>
    <div class="scrm-batch-bar"><div class="scrm-batch-bar-fill" style="width:<?= count($demos) ? round($doneCount / count($demos) * 100) : 0 ?>%;"></div></div>

    <table class="scrm-batch-table">
        <thead><tr><th><input type="checkbox" id="scrm-batch-select-all"></th><th>Company</th><th>Town</th><th>Demo status</th><th>Funnel status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($demos as $d): $lead = sales_get_prospect((int) $d['lead_id']); if (!$lead) continue; ?>
            <tr data-demo-id="<?= (int) $d['id'] ?>" data-demo-status="<?= h($d['status']) ?>">
                <td><input type="checkbox" class="scrm-batch-row-check" data-lead-id="<?= (int) $lead['id'] ?>"></td>
                <td><a href="sales_lead.php?id=<?= (int) $lead['id'] ?>"><?= h($lead['business_name']) ?></a></td>
                <td><?= h($d['city']) ?>, <?= h($d['state']) ?></td>
                <td><span class="scrm-pill scrm-pill-<?= h($d['status']) ?>"><?= h($demoStatusLabels[$d['status']] ?? $d['status']) ?></span>
                    <?php if ($d['status'] === 'failed'): ?><div style="color:#991b1b;font-size:.76rem;"><?= h($d['error']) ?></div><?php endif; ?>
                </td>
                <td><?= h($statusLabels[$lead['status']] ?? $lead['status']) ?></td>
                <td><?php if ($d['status'] === 'ready'): ?><a href="/preview/<?= h($d['token']) ?>" target="_blank">Open</a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <div style="margin-top:14px;display:flex;gap:10px;align-items:center;">
        <button type="button" id="scrm-print-all-btn" class="btn-open" <?= $readyCount === 0 ? 'disabled' : '' ?>>Print all (<?= $readyCount ?> ready)</button>
        <button type="button" id="scrm-mark-mailed-btn" class="btn-sm-outline" disabled>Mark selected as mailed</button>
        <span id="scrm-batch-selected-count" style="font-size:.84rem;color:var(--pc-muted,#52607a);">0 selected</span>
    </div>
</div>

<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    var demoIds = <?= json_encode($demoIds) ?>;

    function post(url, data) {
        var body = new URLSearchParams(data);
        body.append('csrf_token', csrfToken);
        return fetch(url, {method: 'POST', body: body}).then(function(r) { return r.json(); });
    }

    var anyPending = document.querySelector('[data-demo-status="queued"], [data-demo-status="building"]');
    if (anyPending) setTimeout(function() { window.location.reload(); }, 6000);

    document.getElementById('scrm-print-all-btn').addEventListener('click', function() {
        window.open('sales_batch_print.php?ids=' + demoIds.join(','), '_blank');
    });

    var rowChecks = Array.prototype.slice.call(document.querySelectorAll('.scrm-batch-row-check'));
    var markBtn = document.getElementById('scrm-mark-mailed-btn');
    var countEl = document.getElementById('scrm-batch-selected-count');
    function updateCount() {
        var n = rowChecks.filter(function(cb) { return cb.checked; }).length;
        countEl.textContent = n + ' selected';
        markBtn.disabled = n === 0;
    }
    rowChecks.forEach(function(cb) { cb.addEventListener('change', updateCount); });
    document.getElementById('scrm-batch-select-all').addEventListener('change', function(e) {
        rowChecks.forEach(function(cb) { cb.checked = e.target.checked; });
        updateCount();
    });

    markBtn.addEventListener('click', function() {
        var leadIds = rowChecks.filter(function(cb) { return cb.checked; }).map(function(cb) { return cb.dataset.leadId; });
        if (!leadIds.length) return;
        if (!confirm('Mark ' + leadIds.length + ' lead(s) as Mailed? This sets the next call date automatically.')) return;
        post('sales_batch_save.php', {action: 'mark_mailed', 'ids[]': leadIds}).then(function(s) {
            if (s.ok) { alert(s.marked.length + ' marked mailed.' + (s.errors.length ? ' ' + s.errors.length + ' failed.' : '')); window.location.reload(); }
            else alert(s.error || 'Failed');
        });
    });
})();
</script>
