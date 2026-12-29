<?php
/**
 * includes/pluscities_concurrency.php — shared concurrent block-regeneration
 * helper. Extracted 2026-12-29 from pluscities_bulk_action_cli.php, which is
 * CLI-only-guarded and so could not be required() from a web request. Page
 * creation (pluscities_create_page(), called from both web and CLI contexts)
 * needed this same mechanism for its own ~15-block write, so the function
 * moved here where either context can reach it.
 */

/**
 * Runs pluscities_regenerate_block_cli.php for each block id, up to
 * $concurrency real OS processes at once, instead of one block at a time in
 * this same process. Added 2026-12-26: a page's ~16-18 blocks were each a
 * separate, fully sequential Anthropic round-trip (confirmed: 23 pages took
 * ~20 minutes, 30-45s/page), with nothing in the per-block writer logic
 * actually depending on another block having run first. Real concurrency
 * against the slow part (the AI call), not a rewrite of the writer itself —
 * every block still goes through the exact same pluscities_regenerate_block()
 * (via the one-line CLI wrapper), same citation validation, same input-hash
 * cache, same everything; only how many run at once changed. Safe against
 * the shared SQLite file for the same reason concurrent DIFFERENT clients'
 * jobs already are: WAL mode + a 15s busy_timeout (admin/infra/lib/
 * pluscities_db.php) serialize concurrent writers instead of failing outright.
 *
 * Page-level concurrency (multiple whole pages at once) is NOT safe — proven
 * by a real incident where it multiplied concurrent writes far past this.
 * Only ever run this at the block level, for blocks belonging to ONE page
 * (or one client's unlocked blocks across pages, as the bulk action does).
 *
 * Returns [block_id => ['ok'=>bool,'msg'=>string]], the exact shape every
 * caller already reads off pluscities_regenerate_block()'s own return value.
 */
function pluscities_run_blocks_concurrently(array $blockIds, string $actor, bool $force, int $concurrency = 5): array
{
    $results = [];
    $queue = array_values($blockIds);
    $running = [];
    $script = __DIR__ . '/pluscities_regenerate_block_cli.php';

    $launch = function (int $blockId) use (&$running, $script, $actor, $force) {
        $cmd = [PHP_BINARY, $script, (string) $blockId, $actor];
        if ($force) $cmd[] = '--force';
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            $running[] = ['block_id' => $blockId, 'proc' => null, 'pipes' => null, 'buf' => '', 'dead' => true];
            return;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[] = ['block_id' => $blockId, 'proc' => $proc, 'pipes' => $pipes, 'buf' => '', 'dead' => false];
    };

    while (count($running) < $concurrency && $queue) $launch(array_shift($queue));

    while ($running) {
        foreach ($running as $k => &$r) {
            if ($r['dead']) {
                $results[$r['block_id']] = ['ok' => false, 'msg' => 'Could not spawn worker process.'];
                unset($running[$k]);
                if ($queue) $launch(array_shift($queue));
                continue;
            }
            // Always drain stderr too, or a child writing enough to it blocks and hangs the pool.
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
                if (!is_array($parsed)) {
                    $results[$r['block_id']] = ['ok' => false, 'msg' => 'Worker produced no usable output.'];
                } else {
                    // The worker only computed content — this parent process
                    // applies the actual write, one block at a time, so no
                    // two processes ever write concurrently (see pluscities_
                    // regenerate_block_cli.php's own doc comment for why).
                    if (!empty($parsed['ok']) && !empty($parsed['pending_write']) && !empty($parsed['page_id'])) {
                        try {
                            pluscities_apply_pending_block_write((int) $r['block_id'], $parsed['pending_write'], (string) $parsed['page_id'], $actor);
                        } catch (\Throwable $e) {
                            $parsed['ok'] = false;
                            $parsed['msg'] = 'Unexpected error applying write: ' . $e->getMessage();
                        }
                    }
                    $results[$r['block_id']] = ['ok' => (bool) ($parsed['ok'] ?? false), 'msg' => (string) ($parsed['msg'] ?? '')];
                }
                unset($running[$k]);
                if ($queue) $launch(array_shift($queue));
            }
        }
        unset($r);
        $running = array_values($running);
        if ($running) usleep(100000);
    }
    return $results;
}
