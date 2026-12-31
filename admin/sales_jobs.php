<?php
/**
 * admin/sales_jobs.php — a real log of every search job ever run, newest
 * first. The data already existed (one JSON file per run in
 * sales_runs/runs/*.json, written by includes/sales_prospecting_cli.php) —
 * this is just the first screen that actually lists them, rather than only
 * ever being read one at a time by the live-progress poller or the
 * per-state "last search" summary on Prospecting.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/multisite/batch.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}

$runsDir = sales_runs_dir() . '/runs/';
$jobs = [];
foreach (glob($runsDir . '*.json') ?: [] as $file) {
    // ms_read_run() marks a dead 'running' run as 'stale' (crashed/killed
    // process) — without it, a few abandoned runs from past sessions would
    // show as "Running" forever.
    $d = ms_read_run($file);
    if (!is_array($d)) continue;
    // Other job types (rank_lookup, social_lookup, office_backfill, keyword_verify)
    // share this same runs directory but aren't lead-search jobs — leave them out.
    if (($d['job_type'] ?? '') !== 'discovery') continue;
    $duration = null;
    if (!empty($d['started_at']) && !empty($d['finished_at'])) {
        $duration = strtotime($d['finished_at']) - strtotime($d['started_at']);
    }
    $jobs[] = [
        'run_id'      => $d['run_id'] ?? basename($file, '.json'),
        'niche'       => $d['niche'] ?? '',
        'states'      => $d['states'] ?? [],
        'state'       => $d['state'] ?? 'unknown',
        'cities_done' => (int) ($d['cities_done'] ?? 0),
        'cities_total'=> (int) ($d['cities_total'] ?? 0),
        'found_new'   => (int) ($d['found_new'] ?? 0),
        'errors'      => (int) ($d['errors'] ?? 0),
        'cost_usd'    => (float) ($d['cost_dataforseo_usd'] ?? 0),
        'ahrefs_units'=> (int) ($d['cost_ahrefs_units'] ?? 0),
        'started_at'  => $d['started_at'] ?? '',
        'duration'    => $duration,
    ];
}
usort($jobs, fn($a, $b) => strcmp($b['started_at'], $a['started_at']));

$totalCost = array_sum(array_column($jobs, 'cost_usd'));
$totalCities = array_sum(array_column($jobs, 'cities_done'));
$totalFound = array_sum(array_column($jobs, 'found_new'));

function sales_jobs_format_duration(?int $seconds): string
{
    if ($seconds === null) return '—';
    if ($seconds < 60) return $seconds . 's';
    return round($seconds / 60, 1) . 'm';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Search Jobs — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
table.sj-table{width:100%;border-collapse:collapse;font-size:.85rem;}
table.sj-table th,table.sj-table td{padding:7px 9px;border-bottom:1px solid #f1f5f9;text-align:left;}
table.sj-table th{color:var(--pc-muted,#52607a);font-weight:700;font-size:.72rem;text-transform:uppercase;}
.sj-pill{font-size:.7rem;font-weight:700;text-transform:uppercase;padding:2px 8px;border-radius:10px;}
.sj-pill-done{background:#dcfce7;color:#166534;}
.sj-pill-running{background:#fef3c7;color:#92400e;}
.sj-pill-failed{background:#fee2e2;color:#991b1b;}
.sj-pill-stale{background:#f1f5f9;color:#52607a;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>

<div class="pc-card">
    <h2 style="margin-top:0;">Search Jobs</h2>
    <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin-top:0;">
        Every search job ever run, newest first — <?= count($jobs) ?> total, $<?= number_format($totalCost, 2) ?>
        in real DataForSEO cost, <?= number_format($totalCities) ?> cities searched, <?= number_format($totalFound) ?> new leads found.
    </p>
    <table class="sj-table">
        <thead><tr><th>When</th><th>Term</th><th>States</th><th>Cities</th><th>New</th><th>Cost</th><th>Duration</th><th>Status</th></tr></thead>
        <tbody>
        <?php if (!$jobs): ?>
            <tr><td colspan="8" style="text-align:center;color:var(--pc-muted,#52607a);">No search jobs yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($jobs as $j): ?>
            <tr>
                <td><?= h($j['started_at']) ?></td>
                <td><?= h($j['niche']) ?></td>
                <td><?= h(implode(', ', $j['states'])) ?></td>
                <td><?= (int) $j['cities_done'] ?> / <?= (int) $j['cities_total'] ?></td>
                <td><?= (int) $j['found_new'] ?><?= $j['errors'] > 0 ? ' <span style="color:#991b1b;">(' . (int) $j['errors'] . ' err)</span>' : '' ?></td>
                <td>$<?= number_format($j['cost_usd'], 3) ?><?= $j['ahrefs_units'] > 0 ? ' + ' . (int) $j['ahrefs_units'] . ' Ahrefs units' : '' ?></td>
                <td><?= h(sales_jobs_format_duration($j['duration'])) ?></td>
                <td><span class="sj-pill sj-pill-<?= h($j['state']) ?>"><?= h(ucfirst($j['state'])) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
