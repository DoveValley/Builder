<?php
/**
 * includes/sales_social_lookup_cli.php — CLI-only detached worker that finds a
 * BBB profile (rating + link) and a Facebook page link for every SAVED lead
 * matching a filter that's still missing either one. Launched via
 * sales_launch_social_lookup_job() (includes/sales_prospecting.php), same
 * ms_launch_job_now() mechanism and run-status JSON shape as the other three
 * workers (sales_rank_lookup_cli.php, sales_detect_offices_cli.php,
 * sales_verify_keyword_cli.php).
 *
 * Facebook: free, parsed from the business's own homepage (sales_find_facebook_url())
 * — this worker fetches it fresh here since it's running over EXISTING saved
 * leads, same as sales_detect_offices_cli.php. BBB: a real paid DataForSEO SERP
 * search (sales_find_bbb_profile()) per lead still missing a BBB URL — logged
 * to sales_cost_log the moment each call returns, not batched, same
 * incremental-write reasoning as sales_rank_lookup_cli.php.
 *
 * Usage: php includes/sales_social_lookup_cli.php --run-id=X
 *   --filters=<json {niche?,state?,status?,is_wordpress?}>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_social_lookup_cli.php is CLI only\n"); exit(2); }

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
$costDataforseoUsd = 0.0; // running REAL total, mirrored into sales_cost_log per call
$writeStatus = function (string $state, int $done, int $total, int $foundCount) use ($statusFile, $runId, $startedAt, &$results, &$costDataforseoUsd) {
    $payload = [
        'run_id'              => $runId,
        'job_type'            => 'social_lookup', // tells the shared progress banner which label set to use
        'state'               => $state,          // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'                 => getmypid(),
        'pid_started'         => ms_pid_start_time(getmypid()),
        'started_at'          => $startedAt,
        'finished_at'         => $state === 'running' ? null : gmdate('c'),
        'done'                => $done,
        'total'               => $total,
        'found_new'           => $foundCount,
        'cost_dataforseo_usd' => $costDataforseoUsd,
        'results'             => array_slice($results, -30),
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

$c = infra_kw_provider('dataforseo');
$dfsReady = !empty($c['login']); // not configured just means the BBB half is skipped — Facebook is still free and still runs

$rows = array_values(array_filter(
    sales_list_prospects($filters),
    fn($r) => $r['bbb_url'] === '' || $r['facebook_url'] === ''
));
$total = count($rows);
$done = 0; $foundCount = 0;
$upd = sales_db()->prepare('UPDATE sales_prospects SET bbb_rating = :bbb_rating, bbb_url = :bbb_url, bbb_accredited = :bbb_accredited, facebook_url = :facebook_url, last_checked_at = :checked WHERE id = :id');

require_once __DIR__ . '/../admin/infra/lib/http.php';

// Only the free Facebook homepage fetch is batched concurrently (same pattern
// as the Clone Detector/office backfill/keyword verify). The paid DataForSEO
// BBB lookup below stays exactly as it was — one call at a time, in order,
// logged to sales_cost_log the moment each returns — since there's no bulk
// BBB-lookup helper yet and DataForSEO's SERP endpoints have their own
// documented burst-vs-steady-rate behavior (see infra_http_multi()'s docblock).
foreach (array_chunk($rows, SALES_SITE_CHECK_CONCURRENCY) as $batch) {
    $jobs = []; $jobBatchIndex = []; // local job index => index within $batch
    foreach ($batch as $bi => $row) {
        if ($row['facebook_url'] === '') {
            $jobs[] = [
                'method' => 'GET',
                'url'    => $row['website_url'] !== '' ? $row['website_url'] : ('https://' . $row['domain']),
                'opts'   => ['timeout' => 12, 'verify' => false, 'follow_redirects' => true],
            ];
            $jobBatchIndex[] = $bi;
        }
    }
    $homepages = $jobs ? infra_http_multi($jobs, SALES_SITE_CHECK_CONCURRENCY) : [];
    $homepageByBatchIndex = array_combine($jobBatchIndex, $homepages);

    foreach ($batch as $bi => $row) {
        $fbUrl = $row['facebook_url'];
        if ($fbUrl === '') {
            $fbUrl = sales_find_facebook_url($homepageByBatchIndex[$bi]) ?? '';
        }

        $bbbUrl = $row['bbb_url'];
        $bbbRating = $row['bbb_rating'];
        $bbbAccredited = $row['bbb_accredited'];
        if ($bbbUrl === '' && $dfsReady) {
            $bbb = sales_find_bbb_profile($c, $row['business_name'], $row['city'], $row['state']);
            $costDataforseoUsd += $bbb['cost'];
            sales_log_cost($runId, 'dataforseo', 'bbb_lookup', $bbb['cost'], 'usd');
            if ($bbb['url'] !== null) {
                $bbbUrl = $bbb['url'];
                $bbbRating = $bbb['rating'] ?? '';
                $bbbAccredited = $bbb['accredited'] ?? '';
            }
        }

        $upd->execute([
            ':bbb_rating' => $bbbRating, ':bbb_url' => $bbbUrl, ':bbb_accredited' => $bbbAccredited, ':facebook_url' => $fbUrl,
            ':checked' => gmdate('c'), ':id' => $row['id'],
        ]);
        if ($bbbUrl !== '' || $fbUrl !== '') {
            $foundCount++;
            $parts = [];
            if ($bbbUrl !== '') {
                $bbbNote = trim($bbbRating . ($bbbAccredited === 'yes' ? ' accredited' : ($bbbAccredited === 'no' ? ' not accredited' : '')));
                $parts[] = 'BBB' . ($bbbNote !== '' ? " ($bbbNote)" : '');
            }
            if ($fbUrl !== '') $parts[] = 'Facebook';
            $results[] = ['city' => $row['domain'], 'state' => '', 'status' => 'ok', 'msg' => implode(' + ', $parts) . ' found'];
        }
        $done++;
        $writeStatus('running', $done, $total, $foundCount);
    }
}

$writeStatus('done', $done, $total, $foundCount);
exit(0);
