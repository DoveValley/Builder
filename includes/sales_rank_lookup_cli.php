<?php
/**
 * includes/sales_rank_lookup_cli.php — CLI-only detached worker that looks up
 * Ahrefs Domain Rating for every SAVED lead matching a filter that doesn't
 * have one yet. Launched via sales_launch_rank_job() (includes/sales_prospecting.php),
 * same ms_launch_job_now() mechanism and run-status JSON shape as the other two
 * workers (sales_prospecting_cli.php, sales_detect_offices_cli.php).
 *
 * Replaces the old synchronous admin/sales_save.php `bulk_rank` action, which ran
 * all N paced Ahrefs calls inside a single HTTP request and only wrote to the
 * database in one batch at the very end — fine at the dozen-domain scale it was
 * tested at, but a real 506-domain run (~15-17 min at Ahrefs' ~1.1s/call rate
 * limit) blew well past Cloudflare's own proxy timeout (a real 524 seen live),
 * and because nothing was written incrementally, the whole run's progress was
 * lost with it. This worker writes each domain's rank to sales.db and logs its
 * cost THE MOMENT that one lookup returns, not at the end, so a crash partway
 * through still leaves every rank found so far saved for real.
 *
 * Usage: php includes/sales_rank_lookup_cli.php --run-id=X
 *   --filters=<json {niche?,state?,status?,is_wordpress?}>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_rank_lookup_cli.php is CLI only\n"); exit(2); }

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

$results = []; // rolling window only — the real list is the updated rows in sales.db
$costAhrefsUnits = 0; // running REAL total, mirrored into sales_cost_log per call
$writeStatus = function (string $state, int $done, int $total, int $foundCount) use ($statusFile, $runId, $startedAt, &$results, &$costAhrefsUnits) {
    $payload = [
        'run_id'            => $runId,
        'job_type'          => 'rank_lookup', // tells the shared progress banner which label set to use
        'state'             => $state,        // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'               => getmypid(),
        'pid_started'       => ms_pid_start_time(getmypid()),
        'started_at'        => $startedAt,
        'finished_at'       => $state === 'running' ? null : gmdate('c'),
        'done'              => $done,
        'total'             => $total,
        'found_new'         => $foundCount, // reusing the other jobs' field name: "how many got a real answer"
        'phase'             => 'looking_up_rank',
        'rank_checked'      => $done,
        'rank_total'        => $total,
        'cost_ahrefs_units' => $costAhrefsUnits,
        'results'           => array_slice($results, -30),
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

$c = infra_kw_provider('ahrefs');
if (empty($c['api_key'])) {
    $writeStatus('failed', 0, 0, 0);
    fwrite(STDERR, "Ahrefs is not configured\n"); exit(1);
}

$rows = sales_list_prospects($filters);
$domains = array_values(array_unique(array_column(
    array_filter($rows, fn($r) => $r['domain_rank'] === null), 'domain'
)));
$total = count($domains);
$done = 0; $foundCount = 0;
$upd = sales_db()->prepare('UPDATE sales_prospects SET domain_rank = :rank, domain_rank_checked_at = :checked WHERE domain = :domain');

foreach ($domains as $domain) {
    if ($done > 0) usleep(SALES_AHREFS_RATE_DELAY_US); // Ahrefs' domain-rating endpoint takes one target per call, paced to stay under the account's rate cap
    $r = sales_ahrefs_domain_rank($c, $domain);
    $costAhrefsUnits += $r['units'];
    sales_log_cost($runId, 'ahrefs', 'domain_rank', (float) $r['units'], 'units');
    if ($r['rank'] !== null) {
        $upd->execute([':rank' => $r['rank'], ':checked' => gmdate('c'), ':domain' => $domain]);
        $foundCount++;
        $results[] = ['city' => $domain, 'state' => '', 'status' => 'ok', 'msg' => 'DR ' . $r['rank']];
    } else {
        $results[] = ['city' => $domain, 'state' => '', 'status' => 'failed', 'msg' => 'no rank returned'];
    }
    $done++;
    $writeStatus('running', $done, $total, $foundCount);
}

$writeStatus('done', $done, $total, $foundCount);
exit(0);
