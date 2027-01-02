<?php
/**
 * includes/sales_detect_ad_activity_cli.php — CLI-only detached worker, the
 * Ad Activity check: for each SAVED lead matching $filters whose own domain
 * hasn't been checked in the last 30 days, asks Google's real Ads
 * Transparency data (via sales_dataforseo_ads_search_many(), see its docblock
 * in includes/sales_prospecting.php for why this is a per-domain lookup, not
 * a per-city search) whether that domain is currently running Google Ads.
 * Launched via sales_launch_ad_activity_job(), same ms_launch_job_now()
 * mechanism and run-status JSON shape as every other Sales bulk job.
 *
 * Usage: php includes/sales_detect_ad_activity_cli.php --run-id=X
 *   --filters=<json {niche?,state?,status?,is_wordpress?,ids?}>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_detect_ad_activity_cli.php is CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/sales_prospecting.php';
require_once __DIR__ . '/multisite/batch.php'; // ms_pid_start_time() — liveness bookkeeping, shared not reinvented
require_once __DIR__ . '/../admin/infra/lib/keywords.php';

$runId = ''; $filtersArg = '';
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--run-id='))  $runId = substr($a, 9);
    if (str_starts_with($a, '--filters=')) $filtersArg = substr($a, 10);
}
if ($runId === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $runId)) {
    fwrite(STDERR, "Missing or invalid run-id\n"); exit(2);
}
$filters = json_decode($filtersArg, true);
$filters = is_array($filters) ? array_filter($filters, fn($v) => $v !== '') : [];

$runsDir = sales_runs_dir() . '/runs/';
if (!is_dir($runsDir)) mkdir($runsDir, 0775, true);
$statusFile = $runsDir . $runId . '.json';
$startedAt  = gmdate('c');

$results = []; // rolling window only — the real evidence is google_ads_flag/google_ads_detail on the updated rows
$costUsd = 0.0;
$writeStatus = function (string $state, int $done, int $total, int $foundCount, int $errors) use (
    $statusFile, $runId, $startedAt, &$results, &$costUsd
) {
    $payload = [
        'run_id'              => $runId,
        'job_type'             => 'ad_activity', // tells the shared progress banner which label set to use
        'state'                => $state, // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'                  => getmypid(),
        'pid_started'          => ms_pid_start_time(getmypid()),
        'started_at'           => $startedAt,
        'finished_at'          => $state === 'running' ? null : gmdate('c'),
        'done'                 => $done,
        'total'                => $total,
        'found_new'            => $foundCount, // "found running Google Ads," reusing the shared field name every other bulk-job banner reads
        'errors'               => $errors,
        'cost_dataforseo_usd'  => round($costUsd, 4),
        'results'              => array_slice($results, -30),
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

$c = infra_kw_provider('dataforseo');
if (empty($c['login'])) {
    $writeStatus('failed', 0, 0, 0, 0);
    fwrite(STDERR, "DataForSEO is not configured\n");
    exit(1);
}

// Never-checked OR checked more than 30 days ago — unlike service_focus/clone_flag
// (facts that don't change), ad spend is a live, time-sensitive signal: a lead
// checked months ago and found clean could be running ads today. 30 days is a
// judgment call, not a hard requirement from any API limit.
$staleCutoff = gmdate('c', time() - 30 * 86400);
$rows = array_values(array_filter(
    sales_list_prospects($filters),
    fn($r) => $r['ad_activity_checked_at'] === '' || $r['ad_activity_checked_at'] < $staleCutoff
));
$total = count($rows);
$done = 0; $foundCount = 0; $errors = 0;
$upd = sales_db()->prepare(
    'UPDATE sales_prospects SET google_ads_flag = :flag, google_ads_detail = :detail, ad_activity_checked_at = :checked WHERE id = :id'
);

// One task per domain, overlapped via infra_kw_dfs_post_many() — same
// concurrency pattern as every other DataForSEO bulk check in this file.
foreach (array_chunk($rows, SALES_CITY_SEARCH_CONCURRENCY) as $batch) {
    $domains = array_map(fn($r) => $r['domain'], $batch);
    $searches = sales_dataforseo_ads_search_many($c, $domains, SALES_CITY_SEARCH_CONCURRENCY);

    foreach ($batch as $row) {
        $search = $searches[$row['domain']] ?? ['ok' => false, 'msg' => 'no result returned', 'items' => [], 'cost' => 0.0];
        $costUsd += $search['cost'];
        sales_log_cost($runId, 'dataforseo', 'ad_activity_search', $search['cost'], 'usd');

        if (!$search['ok']) {
            $errors++;
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'failed', 'msg' => $search['msg']];
            $done++;
            $writeStatus('running', $done, $total, $foundCount, $errors);
            continue;
        }

        $cls = sales_classify_ad_activity($search['items']);
        $upd->execute([':flag' => $cls['flag'], ':detail' => $cls['detail'], ':checked' => gmdate('c'), ':id' => $row['id']]);
        if ($cls['flag'] === 'yes') {
            $foundCount++;
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'running ads', 'msg' => $cls['detail']];
        } else {
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'clean', 'msg' => 'no ad activity on record'];
        }
        $done++;
        $writeStatus('running', $done, $total, $foundCount, $errors);
    }
}

$failed = $errors > 0 && $errors === $total && $total > 0;
$writeStatus($failed ? 'failed' : 'done', $done, $total, $foundCount, $errors);
exit($failed ? 1 : 0);
