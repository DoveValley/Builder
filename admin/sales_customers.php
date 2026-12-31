<?php
/**
 * admin/sales_customers.php — the Customers tab (CUSTOMERS_TAB_SPEC.md Part 1,
 * items 1-3: the list, the stages, the four numbers so far — monthly billing
 * events, the real "needs attention" set and the off switch are Part 2, not
 * built yet). A genuinely separate screen from Pipeline/Prospecting: it reads
 * includes/sales_customers.php's own tables, joining in a few display-only
 * fields (business name, trade, domain, next step) from the lead record via
 * lead_id — never the other way around, and never pluscities_clients/*.json
 * directly.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_customers.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}

$stageLabels = sales_customer_stage_labels();
$stageFilter = (string) ($_GET['stage'] ?? '');
$tradeFilter = (string) ($_GET['trade'] ?? '');

$rows = [];
foreach (sales_customer_list_all() as $c) {
    $lead = sales_get_prospect((int) $c['lead_id']);
    if (!$lead) continue; // orphaned row — lead was deleted elsewhere; nothing to show
    if ($stageFilter !== '' && $c['stage'] !== $stageFilter) continue;
    if ($tradeFilter !== '' && $lead['niche'] !== $tradeFilter) continue;

    $calls = sales_customer_call_counts((int) $c['lead_id']);
    $daysLive = $c['pages_live_at'] !== '' ? (int) floor((time() - strtotime($c['pages_live_at'])) / 86400) : null;

    $rows[] = [
        'lead_id'     => (int) $c['lead_id'],
        'business_name' => $lead['business_name'] ?: $lead['domain'],
        'niche'       => $lead['niche'],
        'domain'      => $lead['domain'],
        'monthly_price' => $c['monthly_price'],
        'stage'       => $c['stage'],
        'calls'       => $calls,
        'days_live'   => $daysLive,
        'next_step'   => $lead['next_step'],
        'next_step_date' => $lead['next_step_date'],
        'stage_changed_at' => $c['stage_changed_at'],
    ];
}

$summary = sales_customer_summary();
$unmatched = sales_customer_list_unmatched_payments();

$attention = [];
foreach ($rows as $r) {
    if ($r['stage'] === 'live_counting' && $r['calls']['counted'] >= 5) {
        $attention[] = ['lead_id' => $r['lead_id'], 'name' => $r['business_name'], 'why' => '5 calls reached — ready to start monthly'];
    }
    if ($r['stage'] !== 'ended' && (time() - strtotime($r['stage_changed_at'])) > 5 * 86400) {
        $attention[] = ['lead_id' => $r['lead_id'], 'name' => $r['business_name'], 'why' => 'Stuck in ' . ($stageLabels[$r['stage']] ?? $r['stage']) . ' for more than 5 days'];
    }
    if ($r['days_live'] !== null && $r['days_live'] >= 90 && $r['calls']['counted'] < 5 && $r['stage'] !== 'ended') {
        $attention[] = ['lead_id' => $r['lead_id'], 'name' => $r['business_name'], 'why' => '90 days reached with fewer than 5 calls'];
    }
}

$allTrades = [];
foreach (sales_customer_list_all() as $c) {
    $lead = sales_get_prospect((int) $c['lead_id']);
    if ($lead && !in_array($lead['niche'], $allTrades, true)) $allTrades[] = $lead['niche'];
}
sort($allTrades);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customers — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.sc-numbers{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:14px;}
.sc-number{background:#f8fafc;border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;padding:12px 14px;}
.sc-number .n{font-size:1.5rem;font-weight:700;color:#1e3a5f;}
.sc-number .l{font-size:.76rem;color:var(--pc-muted,#52607a);}
.sc-attention{background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:10px 14px;margin-bottom:14px;}
.sc-attention-row{font-size:.86rem;padding:4px 0;}
table.sc-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.sc-table th,table.sc-table td{padding:8px 10px;border-bottom:1px solid #f1f5f9;text-align:left;}
.sc-stage-pill{font-size:.7rem;font-weight:700;text-transform:uppercase;padding:2px 8px;border-radius:10px;background:#eef2ff;color:#3730a3;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('customers'); ?>

<div class="sc-numbers">
    <div class="sc-number"><div class="n"><?= (int) $summary['in_setup'] ?></div><div class="l">In setup</div></div>
    <div class="sc-number"><div class="n"><?= (int) $summary['live_counting'] ?></div><div class="l">Live, counting calls</div></div>
    <div class="sc-number"><div class="n"><?= (int) $summary['paying_monthly'] ?></div><div class="l">Paying monthly</div></div>
    <div class="sc-number"><div class="n">$<?= number_format($summary['monthly_total'], 0) ?></div><div class="l">Total monthly fees</div></div>
</div>

<?php if ($attention || $unmatched): ?>
<div class="sc-attention">
    <strong style="color:#991b1b;">Needs attention</strong>
    <?php foreach ($attention as $a): ?>
        <div class="sc-attention-row"><a href="sales_lead.php?id=<?= (int) $a['lead_id'] ?>"><?= h($a['name']) ?></a> &mdash; <?= h($a['why']) ?></div>
    <?php endforeach; ?>
    <?php foreach ($unmatched as $u): ?>
        <div class="sc-attention-row">Unmatched payment: $<?= number_format((float) $u['amount'], 2) ?> from <?= h($u['payer_email'] ?: 'unknown email') ?> &mdash; reference "<?= h($u['raw_reference']) ?>" didn't match any lead</div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="pc-card">
    <form method="get" class="sales-filters" style="margin-bottom:12px;">
        <select name="stage" onchange="this.form.submit()">
            <option value="">Stage: any</option>
            <?php foreach (sales_customer_manual_stage_options() as $k => $label): ?>
                <option value="<?= h($k) ?>" <?= $stageFilter === $k ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="trade" onchange="this.form.submit()">
            <option value="">Trade: any</option>
            <?php foreach ($allTrades as $t): ?>
                <option value="<?= h($t) ?>" <?= $tradeFilter === $t ? 'selected' : '' ?>><?= h(sales_category_label($t)) ?></option>
            <?php endforeach; ?>
        </select>
    </form>

    <table class="sc-table">
        <thead><tr><th>Company</th><th>Trade</th><th>Monthly price</th><th>Stage</th><th>Calls</th><th>Days live</th><th>Next step</th></tr></thead>
        <tbody>
        <?php if (!$rows): ?>
            <tr><td colspan="7" style="text-align:center;color:var(--pc-muted,#52607a);">No customers yet — they'll show up here as soon as the first upfront payment comes in.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><a href="sales_lead.php?id=<?= (int) $r['lead_id'] ?>"><?= h($r['business_name']) ?></a></td>
                <td><?= h(sales_category_label($r['niche'])) ?></td>
                <td><?= $r['monthly_price'] !== null ? '$' . number_format((float) $r['monthly_price'], 0) : '&mdash;' ?></td>
                <td><span class="sc-stage-pill"><?= h($stageLabels[$r['stage']] ?? $r['stage']) ?></span></td>
                <td><?= (int) $r['calls']['counted'] ?> of 5<?php if ($r['calls']['needs_review']): ?> <span style="color:#92400e;">(<?= (int) $r['calls']['needs_review'] ?> to review)</span><?php endif; ?></td>
                <td><?= $r['days_live'] !== null ? (int) $r['days_live'] : '&mdash;' ?></td>
                <td><?= $r['next_step'] !== '' ? h($r['next_step']) . ($r['next_step_date'] !== '' ? ' on ' . h($r['next_step_date']) : '') : '&mdash;' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>
