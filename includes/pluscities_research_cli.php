<?php
/**
 * includes/pluscities_research_cli.php — CLI-only worker for the "Research
 * selected cities" action on admin/pluscities_pages.php. Same detached-job
 * shape as includes/pluscities_bulk_pages_cli.php (page creation): launched
 * via ms_launch_job_now(), writes its own structured run-status file after
 * EVERY city (not just at the end) so a poller sees live progress through a
 * run that can take minutes — several real SERP+fetch+AI calls per city, not
 * one quick call. See pluscities_research_launch() in includes/pluscities_
 * research.php for the launch side; pluscities_research_city_all_topics()/
 * pluscities_research_run() (same file) do the actual research.
 *
 * Usage: php includes/pluscities_research_cli.php <client_id> --run-id=X
 *   --city-ids=city1,city2 --mode=auto|manual [--force] --actor=foo
 *   [--topic=X --source-url=Y --claim-hint=Z]   (manual mode only)
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "pluscities_research_cli.php is CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/multisite/batch.php'; // ms_pid_start_time() — liveness bookkeeping, shared not reinvented
require_once __DIR__ . '/../admin/infra/lib/cities.php'; // infra_city_get() — used by the SERP source-finder
require_once __DIR__ . '/../admin/infra/lib/zippopotam.php'; // infra_zippopotam_zips_for_city() — the zip_codes dataset provider

$clientId = $argv[1] ?? '';
$runId = ''; $cityIdsArg = ''; $mode = 'auto'; $force = false; $actor = 'system:research';
$topic = ''; $sourceUrl = ''; $claimHint = '';
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, '--run-id='))     $runId = substr($a, 9);
    if (str_starts_with($a, '--city-ids='))   $cityIdsArg = substr($a, 11);
    if (str_starts_with($a, '--mode='))       $mode = substr($a, 7);
    if ($a === '--force')                     $force = true;
    if (str_starts_with($a, '--actor='))      $actor = substr($a, 8);
    if (str_starts_with($a, '--topic='))      $topic = substr($a, 8);
    if (str_starts_with($a, '--source-url=')) $sourceUrl = substr($a, 13);
    if (str_starts_with($a, '--claim-hint=')) $claimHint = substr($a, 13);
}
if ($clientId === '' || $runId === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $runId)) {
    fwrite(STDERR, "Missing or invalid client_id/run-id\n"); exit(2);
}
$cityIds = array_values(array_filter(array_map('trim', explode(',', $cityIdsArg))));
$mode = $mode === 'manual' ? 'manual' : 'auto';

// Own runs dir, separate from the page-build job's (PLUSCITIES_BULK_RUNS_DIR
// . $client_id . '/runs/') — a research job and a page-build job for the
// same client can run at the same time without fighting over one lock.
$runsDir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $clientId . '/research/runs/';
if (!is_dir($runsDir)) mkdir($runsDir, 0775, true);
$statusFile = $runsDir . $runId . '.json';
$startedAt  = gmdate('c');

$writeStatus = function (string $state, array $results) use ($statusFile, $runId, $clientId, $startedAt, $cityIds, $mode) {
    $total  = count($cityIds);
    $done   = count($results);
    $ok     = count(array_filter($results, fn($r) => $r['status'] === 'ok'));
    $payload = [
        'run_id'      => $runId,
        'client_id'   => $clientId,
        'mode'        => $mode,
        'state'       => $state,   // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'         => getmypid(),
        'pid_started' => ms_pid_start_time(getmypid()),
        'started_at'  => $startedAt,
        'finished_at' => $state === 'running' ? null : gmdate('c'),
        'city_ids'    => $cityIds,
        'total'       => $total,
        'done'        => $done,
        'ok'          => $ok,
        'failed'      => count(array_filter($results, fn($r) => $r['status'] === 'failed')),
        'results'     => $results,   // [{city_id, status: ok|failed, msg}]
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', []);   // immediate marker — the progress screen is already polling by the time this line runs

if (!$cityIds) {
    $writeStatus('failed', []);
    fwrite(STDERR, "No cities given\n");
    exit(1);
}
if ($mode === 'manual' && ($topic === '' || $sourceUrl === '' || $claimHint === '')) {
    $writeStatus('failed', []);
    fwrite(STDERR, "Manual mode needs --topic/--source-url/--claim-hint\n");
    exit(1);
}

$results = [];
foreach ($cityIds as $cityId) {
  try {
    if ($mode === 'manual') {
        // Manual mode is always a deliberate override — supersede whatever
        // was already active rather than leaving two active rows for the
        // same city/topic, same discipline pluscities_research_city_topic()'s
        // own $force path uses in auto mode.
        $existing = pluscities_fact_card_get_active('city', $cityId, $topic);
        $r = pluscities_research_run('city', $cityId, $topic, $sourceUrl, $claimHint);
        if ($r['ok']) {
            foreach ($existing as $old) pluscities_fact_card_deactivate($old['id'], 'superseded');
            $msg = 'Researched "' . $topic . '".';
        } else {
            $msg = $r['msg'];
        }
        $results[] = ['city_id' => $cityId, 'status' => $r['ok'] ? 'ok' : 'failed', 'msg' => $msg];
    } else {
        $topicResults = pluscities_research_city_all_topics($cityId, $force);
        $okTopics = 0; $failedTopics = []; $skippedTopics = 0;
        foreach ($topicResults as $t => $tr) {
            if (!empty($tr['skipped'])) { $skippedTopics++; continue; }
            if ($tr['ok']) $okTopics++; else $failedTopics[] = $t;
        }
        $msg = $okTopics . ' topic(s) researched';
        if ($skippedTopics) $msg .= ', ' . $skippedTopics . ' already done';
        if ($failedTopics) $msg .= ', ' . count($failedTopics) . ' failed (' . implode(', ', $failedTopics) . ')';
        $status = ($failedTopics && !$okTopics) ? 'failed' : 'ok';
        $results[] = ['city_id' => $cityId, 'status' => $status, 'msg' => $msg . '.'];
    }
  } catch (\Throwable $e) {
      // Same reasoning as pluscities_bulk_pages_cli.php's matching catch,
      // 2026-12-01 — a concurrent build job for the same client can collide
      // on the shared SQLite file long enough to throw; this city fails, the
      // rest of the run continues instead of the whole job dying silently.
      $results[] = ['city_id' => $cityId, 'status' => 'failed', 'msg' => 'Unexpected error: ' . $e->getMessage()];
  }
    pluscities_log_event($actor, 'research_run', 'city:' . $cityId, end($results)['msg']);
    $writeStatus('running', $results);   // after EVERY city, not just at the end
}

$failedCount = count(array_filter($results, fn($r) => $r['status'] === 'failed'));
$writeStatus($failedCount > 0 ? 'failed' : 'done', $results);
exit($failedCount > 0 ? 1 : 0);
