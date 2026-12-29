<?php
/**
 * includes/sales_crm_batch_build_cli.php — Phase 3's batch coordinator,
 * launched detached by sales_crm_batch_queue(). Runs up to
 * SALES_CRM_BATCH_CONCURRENCY (includes/sales_crm_batch.php) copies of
 * includes/sales_crm_demo_build_cli.php at once, bounded, instead of either
 * one-at-a-time (Scott waiting 25x longer than necessary) or all-at-once
 * (25 simultaneous chromium instances — real memory/CPU risk on this box,
 * see SALES_CRM_SPEC.md's own note on this, and the proven precedent in
 * includes/pluscities_concurrency.php for why unbounded concurrency here is
 * the wrong call).
 *
 * Unlike that file's own pool (which defers each worker's DB write back to
 * ONE parent process to serialize them), each demo build here is already
 * fully self-contained — its own lead_demos row, own token, own files, no
 * cross-row aggregation step — so every child process safely writes its own
 * result directly (sales.db's existing WAL + busy_timeout already handles
 * concurrent writers, same as the admin page reading while a CLI job writes).
 * This pool just bounds how many run at once; it doesn't need to touch
 * anything a child already does.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';

$demoIds = [];
foreach ($argv as $arg) {
    if (strpos($arg, '--demo-ids=') === 0) {
        $demoIds = array_values(array_filter(array_map('intval', explode(',', substr($arg, 11)))));
    }
}
if (!$demoIds) { fwrite(STDERR, "Missing --demo-ids\n"); exit(1); }

$script = __DIR__ . '/sales_crm_demo_build_cli.php';
$queue = $demoIds;
$running = []; // demoId => ['proc' => resource, 'pipes' => array]

$launch = function (int $demoId) use (&$running, $script) {
    $proc = proc_open([PHP_BINARY, $script, '--demo-id=' . $demoId], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) { $running[$demoId] = ['proc' => null, 'pipes' => null, 'dead' => true]; return; }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $running[$demoId] = ['proc' => $proc, 'pipes' => $pipes, 'dead' => false];
};

while (count($running) < SALES_CRM_BATCH_CONCURRENCY && $queue) $launch(array_shift($queue));

while ($running) {
    foreach ($running as $demoId => $r) {
        if ($r['dead']) { unset($running[$demoId]); if ($queue) $launch(array_shift($queue)); continue; }
        // Drain both pipes so a child writing enough output doesn't block waiting
        // for a reader — same drain pattern as includes/pluscities_concurrency.php's
        // own proven pool (fread returns '' with nothing available yet, false on a
        // real EOF/error; either one ends the drain for this tick).
        do { $o = @fread($r['pipes'][1], 8192); } while ($o !== false && $o !== '');
        do { $e = @fread($r['pipes'][2], 8192); } while ($e !== false && $e !== '');
        $status = proc_get_status($r['proc']);
        if (!$status['running']) {
            fclose($r['pipes'][1]); fclose($r['pipes'][2]); proc_close($r['proc']);
            unset($running[$demoId]);
            if ($queue) $launch(array_shift($queue));
        }
    }
    if ($running) usleep(200000);
}
