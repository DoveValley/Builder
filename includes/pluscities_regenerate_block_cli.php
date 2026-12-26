<?php
/**
 * includes/pluscities_regenerate_block_cli.php — one-block worker process,
 * launched N-at-once by the concurrent runner in
 * includes/pluscities_bulk_action_cli.php (see pluscities_run_blocks_concurrently()
 * there). Calls pluscities_regenerate_block() with $defer_write=true — this
 * worker computes content (the slow AI call + citation validation) and
 * NEVER touches the database itself. The parent process applies the actual
 * write afterward via pluscities_apply_pending_block_write(), one at a time.
 *
 * Why: earlier versions of this file had workers write directly, protected
 * by a per-client flock(). That reduced but never eliminated real "database
 * is locked" collisions under full concurrent load (confirmed across
 * several rounds of hardening — retry+backoff, the flock itself, pre-
 * creating the lock file, try/finally release) — some other write path was
 * still colliding. Deferring every write to a single process removes the
 * possibility of a write collision entirely, by construction, instead of
 * reducing its probability.
 *
 * Usage: php pluscities_regenerate_block_cli.php <block_id> <actor> [--force]
 * Prints exactly one line of JSON to stdout:
 *   {"block_id":N,"ok":bool,"msg":"...","pending_write":{...}|null,"page_id":"..."|null}
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/functions.php';

$blockId = (int) ($argv[1] ?? 0);
$actor   = (string) ($argv[2] ?? 'system:regenerate');
$force   = in_array('--force', $argv, true);

if ($blockId <= 0) {
    echo json_encode(['block_id' => $blockId, 'ok' => false, 'msg' => 'Invalid block id.', 'pending_write' => null, 'page_id' => null]) . "\n";
    exit(1);
}

try {
    $result = pluscities_regenerate_block($blockId, $actor, $force, true);
    echo json_encode([
        'block_id' => $blockId,
        'ok' => (bool) ($result['ok'] ?? false),
        'msg' => (string) ($result['msg'] ?? ''),
        'pending_write' => $result['pending_write'] ?? null,
        'page_id' => $result['page_id'] ?? null,
    ]) . "\n";
} catch (\Throwable $e) {
    // No writes happen in this process (defer_write=true), so this can only
    // be a genuine compute-side error (a bad read, an AI call failure) —
    // never a write collision, since this process never attempts a write.
    echo json_encode(['block_id' => $blockId, 'ok' => false, 'msg' => 'Unexpected error: ' . $e->getMessage(), 'pending_write' => null, 'page_id' => null]) . "\n";
}
