<?php
/**
 * admin/sales_coverage.php — Search Coverage dashboard. One row per search
 * term ever actually run (a category slug, or one specific keyword-group
 * phrase — never just the niche's display name, since a group can hold
 * several phrases with their own separate coverage, see
 * sales_search_coverage's own table comment in includes/sales_prospecting.php).
 * Click a term to see all 51 states' real searched/total/percent, each with
 * a "Finish this state" button that queues exactly the missing cities —
 * never re-searches what's already covered.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$terms = sales_coverage_known_terms();
$activeTerm = trim((string) ($_GET['term'] ?? ''));
$activeTermRow = null;
$stateSummary = [];
if ($activeTerm !== '') {
    foreach ($terms as $t) { if ($t['search_term'] === $activeTerm) { $activeTermRow = $t; break; } }
    if ($activeTermRow) $stateSummary = sales_coverage_state_summary($activeTerm);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Search Coverage — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
table.sc-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.sc-table th,table.sc-table td{padding:8px 10px;border-bottom:1px solid #f1f5f9;text-align:left;}
table.sc-table th{color:var(--pc-muted,#52607a);font-weight:700;font-size:.74rem;text-transform:uppercase;}
.sc-bar{height:8px;border-radius:4px;background:#f1f5f9;overflow:hidden;width:100px;display:inline-block;vertical-align:middle;margin-right:8px;}
.sc-bar-fill{height:100%;background:var(--pc-lime,#c8f55a);}
.sc-pct-done{color:#166534;font-weight:700;}
.sc-pct-partial{color:#92400e;font-weight:700;}
.sc-pct-none{color:var(--pc-muted,#52607a);}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>

<div class="pc-card">
    <h2 style="margin-top:0;">Search Coverage</h2>
    <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin-top:0;">
        Every term actually searched, and how much of the country is real, tracked coverage — not
        a guess based on whether leads happen to exist. A category niche has one term; a keyword
        group can have several, each tracked separately.
    </p>

    <table class="sc-table">
        <thead><tr><th>Term</th><th>Niche</th><th>Type</th><th>Cities searched</th><th>Last searched</th><th></th></tr></thead>
        <tbody>
        <?php if (!$terms): ?>
            <tr><td colspan="6" style="text-align:center;color:var(--pc-muted,#52607a);">No searches tracked yet — run one and it'll show up here.</td></tr>
        <?php endif; ?>
        <?php foreach ($terms as $t): ?>
            <tr>
                <td><strong><?= h($t['search_term']) ?></strong></td>
                <td><?= h($t['niche']) ?></td>
                <td><?= $t['is_category'] ? 'Category' : 'Keyword' ?></td>
                <td><?= (int) $t['cities_searched'] ?></td>
                <td><?= h($t['last_searched_at']) ?></td>
                <td><a href="?term=<?= urlencode($t['search_term']) ?>">View states &rarr;</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php if ($activeTermRow): ?>
<div class="pc-card">
    <h3 style="margin-top:0;">"<?= h($activeTerm) ?>" — state by state</h3>
    <p style="margin:0 0 12px;">
        <button type="button" class="pc-btn pc-btn-lime" id="sc-finish-all-btn">Search every incomplete state</button>
        <span id="sc-action-status" style="font-size:.84rem;margin-left:10px;"></span>
    </p>
    <table class="sc-table">
        <thead><tr><th>State</th><th>Coverage</th><th>Cities</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($stateSummary as $ss => $row):
            $pctClass = $row['percent'] >= 100 ? 'sc-pct-done' : ($row['percent'] > 0 ? 'sc-pct-partial' : 'sc-pct-none');
        ?>
            <tr>
                <td><?= h(sales_us_states()[$ss]) ?> (<?= h($ss) ?>)</td>
                <td>
                    <span class="sc-bar"><span class="sc-bar-fill" style="width:<?= min(100, $row['percent']) ?>%;"></span></span>
                    <span class="<?= $pctClass ?>"><?= $row['percent'] ?>%</span>
                </td>
                <td><?= (int) $row['searched'] ?> of <?= (int) $row['total'] ?></td>
                <td>
                    <?php if ($row['percent'] < 100 && $row['total'] > 0): ?>
                        <button type="button" class="btn-sm-outline sc-finish-state-btn" data-state="<?= h($ss) ?>">Finish this state</button>
                    <?php elseif ($row['total'] > 0): ?>
                        <span style="color:#166534;">Done</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($activeTermRow): ?>
<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    var searchTerm = <?= json_encode($activeTerm) ?>;
    var niche = <?= json_encode($activeTermRow['niche']) ?>;
    var isCategory = <?= json_encode((bool) $activeTermRow['is_category']) ?>;
    var statusEl = document.getElementById('sc-action-status');

    function launch(action, state) {
        statusEl.textContent = 'Starting…';
        var body = new URLSearchParams({
            csrf_token: csrfToken, action: action, search_term: searchTerm, niche: niche,
            is_category: isCategory ? '1' : '0', state: state || '',
        });
        fetch('sales_coverage_launch.php', {method: 'POST', body: body}).then(function(r) { return r.json(); }).then(function(s) {
            if (s.started) { statusEl.textContent = 'Started — run_id ' + s.run_id + '. Check Prospecting for progress.'; }
            else { statusEl.textContent = s.msg || s.error || 'Could not start.'; }
        });
    }

    document.getElementById('sc-finish-all-btn').addEventListener('click', function() {
        if (!confirm('Search every state that isn\'t already fully covered for "' + searchTerm + '"? This can take a while — it runs in the background.')) return;
        launch('finish_all_states');
    });
    document.querySelectorAll('.sc-finish-state-btn').forEach(function(btn) {
        btn.addEventListener('click', function() { launch('finish_state', btn.dataset.state); });
    });
})();
</script>
<?php endif; ?>
