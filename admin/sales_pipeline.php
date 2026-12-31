<?php
/**
 * admin/sales_pipeline.php — Phase 5's Pipeline board (SALES_CRM_SPEC.md):
 * "Board with one column per status, Qualified through Live, plus Later and
 * Lost. Cards show company, town, next step and date (red if overdue). Drag
 * to change status; dragging asks for the next step and date when the rule
 * needs it. Count at the top of each column. Niche filter."
 *
 * Status changes go through the EXACT same endpoint sales_lead.php's own
 * status dropdown uses (sales_lead_save.php action=change_status) — one
 * write path for "a lead's status changed," whether that happened by drag
 * or by picking from a select.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

// Board columns, left to right — "Qualified through Live, plus Later and
// Lost," same order sales_crm_status_labels() already uses minus new/
// qualified_has_pages/not_interested (those stay list-only filters, per
// SALES_CRM_SPEC.md's Statuses section).
$statusLabels = sales_crm_status_labels();
$boardStatuses = ['qualified', 'mailed', 'contacted', 'demo_booked', 'demo_done', 'won', 'live', 'later', 'lost'];

$nicheFilter = trim((string) ($_GET['niche'] ?? ''));
$knownNiches = sales_db()->query('SELECT DISTINCT niche FROM sales_prospects WHERE status != "new" ORDER BY niche')->fetchAll(PDO::FETCH_COLUMN);

$where = 'status IN (' . implode(',', array_fill(0, count($boardStatuses), '?')) . ')';
$params = $boardStatuses;
if ($nicheFilter !== '') { $where .= ' AND niche = ?'; $params[] = $nicheFilter; }
$stmt = sales_db()->prepare("SELECT * FROM sales_prospects WHERE $where ORDER BY next_step_date ASC");
$stmt->execute($params);
$leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

$today = gmdate('Y-m-d');
$byStatus = array_fill_keys($boardStatuses, []);
foreach ($leads as $lead) {
    $town = sales_crm_lead_primary_town($lead);
    $lead['town_label'] = $town ? ($town['city'] . ', ' . $town['state']) : '';
    $lead['overdue'] = $lead['next_step_date'] !== '' && substr($lead['next_step_date'], 0, 10) < $today;
    $byStatus[$lead['status']][] = $lead;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pipeline — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.scrm-board{display:flex;gap:10px;overflow-x:auto;padding-bottom:10px;}
.scrm-col{flex:0 0 220px;background:#f4f7fb;border-radius:8px;padding:8px;min-height:120px;}
.scrm-col.scrm-col-over{outline:2px dashed var(--pc-lime,#c8f55a);}
.scrm-col-head{font-weight:700;font-size:.82rem;margin-bottom:8px;display:flex;justify-content:space-between;}
.scrm-card{background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:6px;padding:8px;margin-bottom:8px;font-size:.78rem;cursor:grab;}
.scrm-card.scrm-dragging{opacity:.4;}
.scrm-card a{font-weight:600;}
.scrm-card .scrm-card-step{color:var(--pc-muted,#52607a);margin-top:4px;}
.scrm-card .scrm-card-step.scrm-overdue{color:#991b1b;font-weight:700;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('pipeline'); ?>

<div class="pc-card" style="margin-bottom:10px;">
    <form method="get" style="display:flex;gap:10px;align-items:center;">
        <label style="font-size:.84rem;">Niche:</label>
        <select name="niche" onchange="this.form.submit()">
            <option value="">All niches</option>
            <?php foreach ($knownNiches as $n): ?>
                <option value="<?= h($n) ?>" <?= $nicheFilter === $n ? 'selected' : '' ?>><?= h($n) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
</div>

<div class="scrm-board">
    <?php foreach ($boardStatuses as $status): ?>
        <div class="scrm-col" data-status="<?= h($status) ?>">
            <div class="scrm-col-head"><span><?= h($statusLabels[$status]) ?></span><span><?= count($byStatus[$status]) ?></span></div>
            <?php foreach ($byStatus[$status] as $lead): ?>
                <div class="scrm-card" draggable="true" data-id="<?= (int) $lead['id'] ?>">
                    <a href="sales_lead.php?id=<?= (int) $lead['id'] ?>"><?= h($lead['business_name']) ?></a>
                    <div><?= h($lead['town_label'] ?: '&mdash;') ?></div>
                    <?php if ($lead['next_step'] !== ''): ?>
                        <div class="scrm-card-step<?= $lead['overdue'] ? ' scrm-overdue' : '' ?>">
                            <?= h($lead['next_step']) ?> &mdash; <?= h(substr((string) $lead['next_step_date'], 0, 10)) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</div>

<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    var requiresNextStep = <?= json_encode(array_values(array_filter(array_keys(sales_crm_status_labels()), 'sales_crm_status_requires_next_step'))) ?>;
    var requiresLostReason = <?= json_encode(array_values(array_filter(array_keys(sales_crm_status_labels()), 'sales_crm_status_requires_lost_reason'))) ?>;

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
    function promptLostReason() {
        var reason = prompt('Why is this lead lost?');
        if (reason === null || reason.trim() === '') return null;
        return {lost_reason: reason};
    }

    var dragged = null;
    document.querySelectorAll('.scrm-card').forEach(function(card) {
        card.addEventListener('dragstart', function() { dragged = card; card.classList.add('scrm-dragging'); });
        card.addEventListener('dragend', function() { card.classList.remove('scrm-dragging'); });
    });
    document.querySelectorAll('.scrm-col').forEach(function(col) {
        col.addEventListener('dragover', function(e) { e.preventDefault(); col.classList.add('scrm-col-over'); });
        col.addEventListener('dragleave', function() { col.classList.remove('scrm-col-over'); });
        col.addEventListener('drop', function(e) {
            e.preventDefault();
            col.classList.remove('scrm-col-over');
            if (!dragged) return;
            var leadId = dragged.dataset.id;
            var newStatus = col.dataset.status;
            var oldParent = dragged.parentNode;
            var data = {id: leadId, action: 'change_status', status: newStatus};
            if (requiresNextStep.indexOf(newStatus) !== -1) {
                var ns = promptNextStep();
                if (ns === null) return; // cancelled — card stays put, nothing posted
                data.next_step = ns.next_step;
                data.next_step_date = ns.next_step_date;
            }
            if (requiresLostReason.indexOf(newStatus) !== -1) {
                var lr = promptLostReason();
                if (lr === null) return; // cancelled — card stays put, nothing posted
                data.lost_reason = lr.lost_reason;
            }
            post(data).then(function(s) {
                if (!s.ok) { alert(s.error || 'Save failed'); return; }
                window.location.reload(); // simplest correct way to pick up the new column count + sort order
            });
        });
    });
})();
</script>
