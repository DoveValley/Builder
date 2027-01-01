<?php
/**
 * includes/sales_detect_clone_cli.php — CLI-only detached worker, the "Clone
 * Detector": flags SAVED leads matching $filters that are built from the same
 * mass-produced site template as another saved lead (any niche), rather than
 * being an independent business's own site. See includes/sales_prospecting.php's
 * sales_clone_sketch() docblock for the actual signal and its real-world
 * origin (a left-over footer city). Launched via sales_launch_clone_detector_job(),
 * same ms_launch_job_now() mechanism and run-status JSON shape as every other
 * Sales bulk job — a poller doesn't need to know which kind of job it's
 * watching, just `job_type` to label it correctly.
 *
 * Usage: php includes/sales_detect_clone_cli.php --run-id=X
 *   --filters=<json {niche?,state?,status?,is_wordpress?,ids?}>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_detect_clone_cli.php is CLI only\n"); exit(2); }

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

$results = []; // rolling window only — the real evidence is clone_detail on the updated rows
$writeStatus = function (string $state, int $done, int $total, int $foundCount) use ($statusFile, $runId, $startedAt, &$results) {
    $payload = [
        'run_id'      => $runId,
        'job_type'    => 'clone_detector', // tells the shared progress banner which label set to use
        'state'       => $state,            // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'         => getmypid(),
        'pid_started' => ms_pid_start_time(getmypid()),
        'started_at'  => $startedAt,
        'finished_at' => $state === 'running' ? null : gmdate('c'),
        'done'        => $done,
        'total'       => $total,
        'found_new'   => $foundCount, // reusing the discovery job's field name: "how many got flagged"
        'results'     => array_slice($results, -30),
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

// Only leads never run through the Clone Detector yet — re-checking an already
// clean/flagged lead on every batch would mean re-fetching its homepage for no
// new information, same "still missing" convention the office/DR backfills use.
$rows = array_values(array_filter(sales_list_prospects($filters), fn($r) => $r['clone_flag'] === ''));
$total = count($rows);
$done = 0; $foundCount = 0;
$updSelf    = sales_db()->prepare('UPDATE sales_prospects SET clone_flag = :flag, clone_detail = :detail, clone_fingerprint = :fp, last_checked_at = :checked WHERE id = :id');
$updSibling = sales_db()->prepare('UPDATE sales_prospects SET clone_flag = :flag, clone_detail = :detail WHERE id = :id');

require_once __DIR__ . '/../admin/infra/lib/http.php';

// Homepage fetches are overlapped in batches (same curl_multi pattern as
// sales_check_businesses_concurrent()) since that network round-trip is what
// actually dominates this job's wall-clock time — the sibling match/DB-write
// step per row stays sequential *within* a batch, in original order, so a pair
// of mutual siblings fetched in the same batch still always sees the earlier
// one's fingerprint already written before the later one is compared.
foreach (array_chunk($rows, SALES_SITE_CHECK_CONCURRENCY) as $batch) {
    $jobs = array_map(fn($row) => [
        'method' => 'GET',
        'url'    => $row['website_url'] !== '' ? $row['website_url'] : ('https://' . $row['domain']),
        'opts'   => ['timeout' => 12, 'verify' => false, 'follow_redirects' => true],
    ], $batch);
    $homepages = infra_http_multi($jobs, SALES_SITE_CHECK_CONCURRENCY);

    foreach ($batch as $bi => $row) {
        $homepage = $homepages[$bi];
        $sketch = sales_clone_sketch($homepage, $row['city']);

        if ($sketch === null) {
            // Couldn't sketch it (dead page, parked domain, too little content) —
            // left blank (clone_flag stays '') rather than guessed at, so it's still
            // eligible to retry later, same "blank means not yet checked" convention
            // is_wordpress's own 'unknown' state follows elsewhere.
            $done++;
            $writeStatus('running', $done, $total, $foundCount);
            continue;
        }
        $fp = sales_clone_sketch_encode($sketch);

        $siblings = sales_clone_siblings($sketch, (int) $row['id']);
        if ($siblings) {
            $allDomains = array_merge([$row['domain']], array_column($siblings, 'domain'));
            $detail = 'Matches template with: ' . implode(', ', array_diff($allDomains, [$row['domain']]));
            $updSelf->execute([':flag' => 'flagged', ':detail' => $detail, ':fp' => $fp, ':checked' => gmdate('c'), ':id' => $row['id']]);
            // Back-fill every sibling's own detail too, so each one's row lists its
            // siblings too — approximate when overlap isn't transitive (A~B, B~C but
            // not necessarily A~C), but still correct for the pairwise match that got
            // each sibling flagged in the first place, and purely advisory text either way.
            foreach ($siblings as $sib) {
                $sibDomains = array_diff($allDomains, [$sib['domain']]);
                $updSibling->execute([':flag' => 'flagged', ':detail' => 'Matches template with: ' . implode(', ', $sibDomains), ':id' => $sib['id']]);
            }
            $foundCount++;
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'flagged', 'msg' => $detail];
        } else {
            $updSelf->execute([':flag' => 'clean', ':detail' => '', ':fp' => $fp, ':checked' => gmdate('c'), ':id' => $row['id']]);
        }
        $done++;
        $writeStatus('running', $done, $total, $foundCount);
    }
}

$writeStatus('done', $done, $total, $foundCount);
exit(0);
