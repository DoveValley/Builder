<?php
/**
 * includes/pluscities_bulk_action_cli.php — CLI-only worker for the
 * "Validate"/"Regenerate unlocked" bulk actions on admin/pluscities_pages.php
 * (both the per-client, checkbox-selected form and the fleet-wide,
 * filter-scoped one). Same detached-job shape as pluscities_research_cli.php/
 * pluscities_bulk_pages_cli.php: launched via ms_launch_job_now(), writes its
 * own structured run-status file after EVERY page, not just at the end.
 *
 * Added 2026-12-23 after a real production incident: the previous version of
 * these two actions ran synchronously inside the web request itself. For a
 * client with enough unlocked, un-cached blocks, that request ran long enough
 * for Cloudflare to time it out (524) — and Apache, seeing the client
 * connection drop, killed the PHP process mid-batch, silently leaving the
 * rest of the pages untouched with no record anywhere of what had and hadn't
 * run. Detaching this into the same background-job mechanism every other
 * slow PlusCities action already uses fixes both problems at once: the job
 * keeps running regardless of what the browser/Cloudflare does, and its
 * progress is visible and resumable from the same generic progress screen
 * (admin/pluscities_job_progress.php) every job type now shares.
 *
 * Usage: php includes/pluscities_bulk_action_cli.php <client_id> --run-id=X
 *   --page-ids=pg1,pg2 --action=validate|regenerate_unlocked [--force] --actor=foo
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "pluscities_bulk_action_cli.php is CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/multisite/batch.php'; // ms_pid_start_time() — liveness bookkeeping, shared not reinvented
// pluscities_run_blocks_concurrently() moved to pluscities_concurrency.php
// 2026-12-29 (already loaded via functions.php) so pluscities_create_page()
// can call it too — this file's CLI-only guard above meant nothing else
// could ever require() it from here.

$clientId = $argv[1] ?? '';
$runId = ''; $pageIdsArg = ''; $action = ''; $force = false; $actor = 'system:bulk_action';
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, '--run-id='))   $runId = substr($a, 9);
    if (str_starts_with($a, '--page-ids=')) $pageIdsArg = substr($a, 11);
    if (str_starts_with($a, '--action='))   $action = substr($a, 9);
    if ($a === '--force')                   $force = true;
    if (str_starts_with($a, '--actor='))    $actor = substr($a, 8);
}
if ($clientId === '' || $runId === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $runId)) {
    fwrite(STDERR, "Missing or invalid client_id/run-id\n"); exit(2);
}
if (!in_array($action, ['validate', 'regenerate_unlocked'], true)) {
    fwrite(STDERR, "action must be validate or regenerate_unlocked\n"); exit(2);
}
$pageIds = array_values(array_filter(array_map('trim', explode(',', $pageIdsArg))));

// Own runs dir, separate from the page-build and research jobs' — a bulk
// action, a page-build, and a research run for the same client can all be
// in flight at once without fighting over one lock.
$runsDir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $clientId . '/bulk_action/runs/';
if (!is_dir($runsDir)) mkdir($runsDir, 0775, true);
$statusFile = $runsDir . $runId . '.json';
$startedAt  = gmdate('c');

$writeStatus = function (string $state, array $results) use ($statusFile, $runId, $clientId, $startedAt, $pageIds, $action) {
    $total  = count($pageIds);
    $done   = count($results);
    $ok     = count(array_filter($results, fn($r) => $r['status'] === 'ok'));
    $payload = [
        'run_id'      => $runId,
        'client_id'   => $clientId,
        'action'      => $action,
        'state'       => $state,   // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'         => getmypid(),
        'pid_started' => ms_pid_start_time(getmypid()),
        'started_at'  => $startedAt,
        'finished_at' => $state === 'running' ? null : gmdate('c'),
        'page_ids'    => $pageIds,
        'total'       => $total,
        'done'        => $done,
        'ok'          => $ok,
        'partial'     => count(array_filter($results, fn($r) => $r['status'] === 'partial')),
        'failed'      => count(array_filter($results, fn($r) => $r['status'] === 'failed')),
        'results'     => $results,   // [{page_id, status: ok|partial|failed, msg}]
    ];
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', []);   // immediate marker — the progress screen is already polling by the time this line runs

if (!$pageIds) {
    $writeStatus('failed', []);
    fwrite(STDERR, "No pages given\n");
    exit(1);
}

$db = pluscities_db();
$results = [];
foreach ($pageIds as $pageId) {
  try {
    if ($action === 'validate') {
        // Always "succeeds" (ran) — a failing check isn't an error in the
        // ACTION, it's the real content state the dots show afterward, same
        // reasoning admin/pluscities_pages_save.php's own 'validate' branch
        // already uses for the synchronous single-page action.
        pluscities_run_validator($pageId);
        $results[] = ['page_id' => $pageId, 'status' => 'ok', 'msg' => 'Validated.'];
    } else {
        $blocksStmt = $db->prepare('SELECT id, block_type FROM blocks WHERE page_id = ? AND locked = 0');
        $blocksStmt->execute([$pageId]);
        $blockRows = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);
        $blockTypeById = [];
        foreach ($blockRows as $b) $blockTypeById[(int) $b['id']] = $b['block_type'];
        $blockResults = pluscities_run_blocks_concurrently(array_keys($blockTypeById), $actor, $force);
        $okBlocks = 0; $failedBlocks = []; $skippedBlocks = 0;
        foreach ($blockTypeById as $blockId => $blockType) {
            $r = $blockResults[$blockId] ?? ['ok' => false, 'msg' => 'No result from worker process.'];
            if (!$r['ok']) { $failedBlocks[] = $blockType . ': ' . $r['msg']; continue; }
            if (str_contains($r['msg'], 'skipped')) $skippedBlocks++; else $okBlocks++;
        }
        $msg = $okBlocks . ' block(s) regenerated';
        if ($skippedBlocks) $msg .= ', ' . $skippedBlocks . ' unchanged (skipped)';
        // The actual block type + real error, not a bare count — added
        // 2026-12-23, Scott's own ask: "how do I even find out what the
        // real issues are" when a page shows partial/failed. Capped at 3 so
        // a page with many real failures doesn't produce an unreadable wall
        // of text in the progress screen's one-line-per-page list.
        if ($failedBlocks) {
            $shown = array_slice($failedBlocks, 0, 3);
            $remaining = count($failedBlocks) - count($shown);
            $msg .= ', failed: ' . implode(' | ', $shown) . ($remaining > 0 ? ' (+' . $remaining . ' more)' : '');
        }
        // 'partial', not a blanket 'failed' — added 2026-12-23 after a real
        // run showed every single page in a 12-page job marked red because
        // ONE block out of 16-18 had an issue (first the client-supplied
        // false-positive, now visible as genuine occasional transient
        // errors like a SQLite lock collision). 'failed' is reserved for
        // "nothing on this page worked at all" — the actual signal worth
        // alarming on; a handful of blocks out of many is the real content
        // state to look at per-block, not a reason to paint the whole page
        // red.
        $pageStatus = !$failedBlocks ? 'ok' : (($okBlocks || $skippedBlocks) ? 'partial' : 'failed');
        $results[] = ['page_id' => $pageId, 'status' => $pageStatus, 'msg' => $msg . '.'];
    }
  } catch (\Throwable $e) {
      // Same reasoning as pluscities_bulk_pages_cli.php's matching catch,
      // 2026-12-01 — a concurrent job for the same client can collide on the
      // shared SQLite file long enough to throw; this page fails, the rest
      // of the run continues instead of the whole job dying silently.
      $results[] = ['page_id' => $pageId, 'status' => 'failed', 'msg' => 'Unexpected error: ' . $e->getMessage()];
  }
    pluscities_log_event($actor, 'bulk_' . $action, 'page:' . $pageId, end($results)['msg']);
    $writeStatus('running', $results);   // after EVERY page, not just at the end
}

$failedCount = count(array_filter($results, fn($r) => $r['status'] === 'failed'));
$writeStatus($failedCount > 0 ? 'failed' : 'done', $results);
exit($failedCount > 0 ? 1 : 0);
