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
    // max(), not a bare count($cityIds) — the niche-wide authority-topics
    // pass below adds one synthetic row beyond the per-city ones, so a plain
    // city count would read as "13 of 12 done" right at the end.
    $total  = max(count($cityIds), count($results));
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

// Niche-wide research (niche_research_topic_catalog — covers both
// cited_expert_guidance's authority facts, picked per-service, and fixed
// block types like cost_factors/maintenance/climate_data matched by topic
// name) — once per JOB, not once per city, since none of it varies by city
// (see pluscities_research_niche_topic()'s own doc comment). There's no
// separate "research this niche" button, so this piggybacks on whichever
// city research job happens to run first for one of this niche's clients —
// idempotent either way, since an already-active topic is skipped at zero
// cost. Auto mode only; manual mode is a deliberate single city/topic/URL
// override and has nothing to do with niche-wide facts. The two catalogs
// this used to read separately (cited_expert_guidance_topic_catalog and
// niche_research_topic_catalog) were merged into one 2026-12-26 — same
// data, same lookup, just one list instead of two.
if ($mode === 'auto') {
    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $clientId . '.json'), true) ?: [];
    $nicheId = (string) ($client['niche_id'] ?? '');
    if ($nicheId !== '') {
        $nicheTopicResults = pluscities_research_niche_all_topics($nicheId, $force);
        $okT = 0; $failedT = []; $skippedT = 0;
        foreach ($nicheTopicResults as $t => $tr) {
            if (!empty($tr['skipped'])) { $skippedT++; continue; }
            if ($tr['ok']) $okT++; else $failedT[] = $t;
        }
        if ($nicheTopicResults) {
            $msg = $okT . ' niche research topic(s) researched';
            if ($skippedT) $msg .= ', ' . $skippedT . ' already done';
            if ($failedT) $msg .= ', ' . count($failedT) . ' failed (' . implode(', ', $failedT) . ')';
            $results[] = ['city_id' => '(niche-wide: ' . $nicheId . ')',
                'status' => ($failedT && !$okT) ? 'failed' : 'ok', 'msg' => $msg . '.'];
            $writeStatus('running', $results);
        }
    }
}

/**
 * Runs pluscities_research_city_cli.php for each city id, up to $concurrency
 * real OS processes at once, instead of one city after another in this same
 * process. Added 2026-12-26: a multi-city run was fully sequential, each
 * city doing up to 8 real SERP+fetch+AI round trips of its own — a real
 * 9-city run (apex-dental-institute, confirmed in this session's own
 * history) would have taken many minutes end to end. Same pattern that
 * already fixed block regeneration's speed (pluscities_run_blocks_
 * concurrently(), includes/pluscities_bulk_action_cli.php): every city
 * still goes through the exact same pluscities_research_city_all_topics(),
 * same catalog, same skip-if-already-researched cache; only how many run at
 * once changed. Writes still land exactly once each, applied serially here
 * in the parent via pluscities_apply_pending_fact_card() — never two
 * processes writing fact_cards at the same time.
 *
 * @return array<string, array{status:string,msg:string}> keyed by city_id, same shape the old sequential loop produced
 */
function pluscities_run_city_research_concurrently(array $cityIds, bool $force, int $concurrency = 5): array
{
    $results = [];
    $queue = array_values($cityIds);
    $running = [];
    $script = __DIR__ . '/pluscities_research_city_cli.php';

    $launch = function (string $cityId) use (&$running, $script, $force) {
        $cmd = [PHP_BINARY, $script, $cityId];
        if ($force) $cmd[] = '--force';
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            $running[] = ['city_id' => $cityId, 'proc' => null, 'pipes' => null, 'buf' => '', 'dead' => true];
            return;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[] = ['city_id' => $cityId, 'proc' => $proc, 'pipes' => $pipes, 'buf' => '', 'dead' => false];
    };

    while (count($running) < $concurrency && $queue) $launch(array_shift($queue));

    while ($running) {
        foreach ($running as $k => &$r) {
            if ($r['dead']) {
                $results[$r['city_id']] = ['status' => 'failed', 'msg' => 'Could not spawn worker process.'];
                unset($running[$k]);
                if ($queue) $launch(array_shift($queue));
                continue;
            }
            do { $e = @fread($r['pipes'][2], 8192); } while ($e !== false && $e !== '');
            $chunk = @fread($r['pipes'][1], 8192);
            if ($chunk !== false && $chunk !== '') $r['buf'] .= $chunk;
            $status = proc_get_status($r['proc']);
            if (!$status['running']) {
                $chunk = @fread($r['pipes'][1], 8192);
                if ($chunk !== false) $r['buf'] .= $chunk;
                fclose($r['pipes'][1]); fclose($r['pipes'][2]);
                proc_close($r['proc']);
                $parsed = json_decode(trim($r['buf']), true);
                $cityId = $r['city_id'];
                if (!is_array($parsed)) {
                    $results[$cityId] = ['status' => 'failed', 'msg' => 'Worker produced no usable output.'];
                } else {
                    $okTopics = 0; $failedTopics = []; $skippedTopics = 0;
                    foreach ((array) ($parsed['topics'] ?? []) as $t => $tr) {
                        if (!empty($tr['skipped'])) { $skippedTopics++; continue; }
                        if (!empty($tr['ok'])) {
                            if (!empty($tr['pending_card'])) {
                                try {
                                    pluscities_apply_pending_fact_card($tr['pending_card'], $tr['deactivate_ids'] ?? []);
                                    $okTopics++;
                                } catch (\Throwable $ex) {
                                    $failedTopics[] = $t . ' (write failed)';
                                }
                            } else {
                                $okTopics++;
                            }
                        } else {
                            $failedTopics[] = $t;
                        }
                    }
                    $msg = $okTopics . ' topic(s) researched';
                    if ($skippedTopics) $msg .= ', ' . $skippedTopics . ' already done';
                    if ($failedTopics) $msg .= ', ' . count($failedTopics) . ' failed (' . implode(', ', $failedTopics) . ')';
                    if (!empty($parsed['error'])) $msg .= ' — ' . $parsed['error'];
                    $results[$cityId] = ['status' => ($failedTopics && !$okTopics) ? 'failed' : 'ok', 'msg' => $msg . '.'];
                }
                unset($running[$k]);
                if ($queue) $launch(array_shift($queue));
            }
        }
        usleep(50000);
    }
    return $results;
}

if ($mode === 'manual') {
    // Manual mode is always a single city/topic/URL override — no benefit
    // from the concurrent path above, which is built for the auto, grab-
    // everything-per-city case.
    $cityId = $cityIds[0] ?? '';
    try {
        $existing = pluscities_fact_card_get_active('city', $cityId, $topic);
        $r = pluscities_research_run('city', $cityId, $topic, $sourceUrl, $claimHint);
        if ($r['ok']) {
            foreach ($existing as $old) pluscities_fact_card_deactivate($old['id'], 'superseded');
            $msg = 'Researched "' . $topic . '".';
        } else {
            $msg = $r['msg'];
        }
        $results[] = ['city_id' => $cityId, 'status' => $r['ok'] ? 'ok' : 'failed', 'msg' => $msg];
    } catch (\Throwable $e) {
        $results[] = ['city_id' => $cityId, 'status' => 'failed', 'msg' => 'Unexpected error: ' . $e->getMessage()];
    }
    pluscities_log_event($actor, 'research_run', 'city:' . $cityId, end($results)['msg']);
    $writeStatus('done', $results);
} else {
    $cityResults = pluscities_run_city_research_concurrently($cityIds, $force, 5);
    foreach ($cityIds as $cityId) {
        $r = $cityResults[$cityId] ?? ['status' => 'failed', 'msg' => 'No result returned.'];
        $results[] = ['city_id' => $cityId, 'status' => $r['status'], 'msg' => $r['msg']];
        pluscities_log_event($actor, 'research_run', 'city:' . $cityId, $r['msg']);
    }
    $writeStatus('running', $results);   // one update after the whole batch — per-city progress now comes from several processes at once, not one at a time
}

$failedCount = count(array_filter($results, fn($r) => $r['status'] === 'failed'));
$writeStatus($failedCount > 0 ? 'failed' : 'done', $results);
exit($failedCount > 0 ? 1 : 0);
