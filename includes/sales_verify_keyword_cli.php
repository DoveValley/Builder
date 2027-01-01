<?php
/**
 * includes/sales_verify_keyword_cli.php — CLI-only detached worker that checks
 * every SAVED lead matching a filter for a phrase on its own homepage. Launched
 * via sales_launch_keyword_verify_job() (includes/sales_prospecting.php), same
 * ms_launch_job_now() mechanism and run-status JSON shape as the other two
 * workers (sales_prospecting_cli.php, sales_detect_offices_cli.php,
 * sales_rank_lookup_cli.php).
 *
 * Manual QA step for a keyword-group lead: DataForSEO's Maps SERP match doesn't
 * guarantee the business's own site actually mentions the phrase it was found
 * for. Free (no paid API), one real website fetch per lead, so genuinely slow
 * at real scale — same reason the office-city backfill is a background job.
 *
 * Usage: php includes/sales_verify_keyword_cli.php --run-id=X --phrase=term
 *   --filters=<json {niche?,state?,status?,is_wordpress?}>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_verify_keyword_cli.php is CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/sales_prospecting.php';
require_once __DIR__ . '/multisite/batch.php'; // ms_pid_start_time() — liveness bookkeeping, shared not reinvented

$runId = ''; $filtersArg = ''; $phrase = '';
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--run-id='))  $runId = substr($a, 9);
    if (str_starts_with($a, '--filters=')) $filtersArg = substr($a, 10);
    if (str_starts_with($a, '--phrase='))  $phrase = substr($a, 9);
}
if ($runId === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $runId)) {
    fwrite(STDERR, "Missing or invalid run-id\n"); exit(2);
}
if ($phrase === '') { fwrite(STDERR, "Missing phrase\n"); exit(2); }
$filters = json_decode($filtersArg, true);
$filters = is_array($filters) ? array_filter($filters, fn($v) => $v !== '') : [];

$runsDir = sales_runs_dir() . '/runs/';
if (!is_dir($runsDir)) mkdir($runsDir, 0775, true);
$statusFile = $runsDir . $runId . '.json';
$startedAt  = gmdate('c');

$results = []; // rolling window only — the real list is the updated rows in sales.db
$writeStatus = function (string $state, int $done, int $total, int $foundCount) use ($statusFile, $runId, $startedAt, &$results) {
    $payload = [
        'run_id'      => $runId,
        'job_type'    => 'keyword_verify', // tells the shared progress banner which label set to use
        'state'       => $state,           // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'         => getmypid(),
        'pid_started' => ms_pid_start_time(getmypid()),
        'started_at'  => $startedAt,
        'finished_at' => $state === 'running' ? null : gmdate('c'),
        'done'        => $done,
        'total'       => $total,
        'found_new'   => $foundCount, // reusing the other jobs' field name: "how many got a real pass"
        'results'     => array_slice($results, -30),
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

$rows = sales_list_prospects($filters); // always re-checks the whole filtered set — see function docblock
$total = count($rows);
$done = 0; $foundCount = 0;
$upd = sales_db()->prepare('UPDATE sales_prospects SET homepage_keyword = :phrase, homepage_keyword_match = :match, last_checked_at = :checked WHERE id = :id');

require_once __DIR__ . '/../admin/infra/lib/http.php';

// Homepage fetches overlapped in batches (same curl_multi pattern as
// sales_check_businesses_concurrent()/the Clone Detector) — each row's write
// is fully independent of every other row here, no ordering constraint.
foreach (array_chunk($rows, SALES_SITE_CHECK_CONCURRENCY) as $batch) {
    $jobs = array_map(fn($row) => [
        'method' => 'GET',
        'url'    => $row['website_url'] !== '' ? $row['website_url'] : ('https://' . $row['domain']),
        'opts'   => ['timeout' => 12, 'verify' => false, 'follow_redirects' => true],
    ], $batch);
    $homepages = infra_http_multi($jobs, SALES_SITE_CHECK_CONCURRENCY);

    foreach ($batch as $bi => $row) {
        $match = sales_check_homepage_keyword($homepages[$bi], $phrase) ? 'yes' : 'no';
        $upd->execute([':phrase' => $phrase, ':match' => $match, ':checked' => gmdate('c'), ':id' => $row['id']]);
        if ($match === 'yes') {
            $foundCount++;
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'ok', 'msg' => 'found "' . $phrase . '"'];
        } else {
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'failed', 'msg' => 'not found'];
        }
        $done++;
        $writeStatus('running', $done, $total, $foundCount);
    }
}

$writeStatus('done', $done, $total, $foundCount);
exit(0);
