<?php
/**
 * includes/sales_detect_service_focus_cli.php — CLI-only detached worker, the
 * "Service Focus" check: for each SAVED lead matching $filters not yet checked,
 * fetches its homepage once and answers two questions via
 * sales_classify_service_focus() (includes/sales_prospecting.php) — does it
 * actually talk about this niche at all (service_relevance), and if so, does
 * it read like a specialist or a generalist that also does other trades
 * (service_focus). Launched via sales_launch_service_focus_job(), same
 * ms_launch_job_now() mechanism and run-status JSON shape as every other
 * Sales bulk job.
 *
 * Usage: php includes/sales_detect_service_focus_cli.php --run-id=X
 *   --filters=<json {niche?,state?,status?,is_wordpress?,ids?}>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_detect_service_focus_cli.php is CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/sales_prospecting.php';
require_once __DIR__ . '/multisite/batch.php'; // ms_pid_start_time() — liveness bookkeeping, shared not reinvented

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

$results = []; // rolling window only — the real evidence is service_relevance_detail/service_focus_detail on the updated rows
$writeStatus = function (string $state, int $done, int $total, int $foundCount) use ($statusFile, $runId, $startedAt, &$results) {
    $payload = [
        'run_id'      => $runId,
        'job_type'    => 'service_focus', // tells the shared progress banner which label set to use
        'state'       => $state,            // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'         => getmypid(),
        'pid_started' => ms_pid_start_time(getmypid()),
        'started_at'  => $startedAt,
        'finished_at' => $state === 'running' ? null : gmdate('c'),
        'done'        => $done,
        'total'       => $total,
        'found_new'   => $foundCount, // reusing the discovery job's field name: "how many were left in the useful/specialist bucket"
        'results'     => array_slice($results, -30),
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

// Only leads never run through this check yet — same "blank means not yet
// checked" convention the office/clone/DR backfills all use.
$rows = array_values(array_filter(sales_list_prospects($filters), fn($r) => $r['service_relevance'] === ''));
$total = count($rows);
$done = 0; $foundCount = 0;
$upd = sales_db()->prepare(
    'UPDATE sales_prospects SET service_relevance = :relevance, service_relevance_detail = :relevance_detail,
        service_focus = :focus, service_focus_detail = :focus_detail, last_checked_at = :checked WHERE id = :id'
);

require_once __DIR__ . '/../admin/infra/lib/http.php';

// Homepage fetches overlapped in batches (same curl_multi pattern as every
// other per-lead homepage check in this file) — each row's classification is
// fully independent of every other row, so there's no ordering constraint at
// all, unlike the Clone Detector's sibling matching.
foreach (array_chunk($rows, SALES_SITE_CHECK_CONCURRENCY) as $batch) {
    $jobs = array_map(fn($row) => [
        'method' => 'GET',
        'url'    => $row['website_url'] !== '' ? $row['website_url'] : ('https://' . $row['domain']),
        'opts'   => ['timeout' => 12, 'verify' => false, 'follow_redirects' => true],
    ], $batch);
    $homepages = infra_http_multi($jobs, SALES_SITE_CHECK_CONCURRENCY);

    foreach ($batch as $bi => $row) {
        $c = sales_classify_service_focus($row['niche'], $homepages[$bi]);

        if ($c['relevance'] === '') {
            // Couldn't classify — either a dead/errored fetch, or this niche has no
            // real service list yet (e.g. 'digital marketing agency'). Left blank
            // rather than guessed at, same convention clone_flag/is_wordpress follow.
            $done++;
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'skipped', 'msg' => 'no service data to check against'];
            $writeStatus('running', $done, $total, $foundCount);
            continue;
        }

        $upd->execute([
            ':relevance' => $c['relevance'], ':relevance_detail' => $c['relevance_detail'],
            ':focus' => $c['focus'], ':focus_detail' => $c['focus_detail'],
            ':checked' => gmdate('c'), ':id' => $row['id'],
        ]);
        if ($c['relevance'] === 'irrelevant') {
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'irrelevant', 'msg' => "doesn't mention this niche at all"];
        } elseif ($c['focus'] === 'specialist') {
            $foundCount++;
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'specialist', 'msg' => 'specialist — matched: ' . $c['relevance_detail']];
        } else {
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => $c['focus'] ?: 'related', 'msg' => $c['focus'] === 'generalist' ? 'generalist — also mentions: ' . $c['focus_detail'] : 'matched: ' . $c['relevance_detail']];
        }
        $done++;
        $writeStatus('running', $done, $total, $foundCount);
    }
}

$writeStatus('done', $done, $total, $foundCount);
exit(0);
