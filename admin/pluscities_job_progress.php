<?php
/**
 * admin/pluscities_job_progress.php — ONE generic progress screen for every
 * PlusCities background job type (research, bulk page-build, bulk validate/
 * regenerate), replacing pluscities_research_progress.php and pluscities_
 * bulk_progress.php (which stayed ~95% byte-identical, differing only in
 * labels and which status endpoint to poll) plus a 3rd near-copy the
 * bulk-action job type would otherwise have needed.
 *
 * Added 2026-12-23 alongside the bulk-action job type, itself added after a
 * real production incident: "Regenerate unlocked blocks" ran synchronously
 * inside the web request, a real client's page set was slow enough to hit
 * Cloudflare's upstream timeout (524), and Apache killed the PHP process
 * mid-batch when the client connection dropped — silently leaving the rest
 * of the pages untouched with no record anywhere of what had run. Every slow
 * PlusCities action now detaches into the same ms_launch_job_now() mechanism
 * and reports through this one screen, so the job survives a dropped
 * connection AND is visible/resumable, consistently, everywhere.
 *
 * Polls admin/pluscities_job_status.php (JSON, dispatches by ?type=) and
 * renders live state — queued/running/done/failed/stale — plus a running
 * list of each item's result. See includes/pluscities_research_cli.php,
 * includes/pluscities_bulk_pages_cli.php, includes/pluscities_bulk_action_
 * cli.php for what's actually doing the work per type.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php');
    exit;
}
$type     = $_GET['type'] ?? '';
$clientId = $_GET['client_id'] ?? '';
$runId    = $_GET['run_id'] ?? '';
$filterCity    = trim((string) ($_GET['city'] ?? ''));
$filterService = trim((string) ($_GET['service'] ?? ''));
$clients  = pluscities_client_ids_for_current_actor();
$client   = pluscities_actor_can_access_client($clientId) ? ($clients[$clientId] ?? null) : null;

if (!in_array($type, ['research', 'bulk', 'bulk_action'], true)) $type = '';

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$t, $text] = explode(':', $raw, 2);
        if (in_array($t, ['success', 'error', 'warning'], true)) $alert = ['type' => $t, 'text' => $text];
    }
}

// The one synchronous read needed before any JS runs — just enough to pick
// the right title/back-link, same info the old per-type screens already
// had hardcoded. The poller (JS below) takes over from here.
$initial = $client && $type && $runId !== '' ? match ($type) {
    'research'    => pluscities_research_job_status($clientId, $runId),
    'bulk'        => pluscities_bulk_job_status($clientId, $runId),
    'bulk_action' => pluscities_bulk_action_job_status($clientId, $runId),
    default       => null,
} : null;

$titles = [
    'research' => 'Researching Cities',
    'bulk'     => 'Building Pages',
    'bulk_action' => ($initial['action'] ?? '') === 'validate' ? 'Validating Pages' : 'Regenerating Blocks',
];
$title = $titles[$type] ?? 'Job Progress';

$backUrl = $type === 'bulk'
    ? 'pluscities_client_overview.php?client_id=' . urlencode($clientId)
    : 'pluscities_pages.php?' . http_build_query(array_filter(['client_id' => $clientId, 'city' => $filterCity, 'service' => $filterService]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title) ?> — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_pages', $title);
?>
<style>
.pc-bulk-bar{height:10px;border-radius:5px;background:#f1f5f9;overflow:hidden;margin:10px 0;}
.pc-bulk-bar-fill{height:100%;background:var(--pc-lime,#c8f55a);transition:width .3s;}
.pc-bulk-row{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #f1f5f9;font-size:.84rem;}
.pc-bulk-row:last-child{border-bottom:none;}
.pc-bulk-pill{font-size:.68rem;font-weight:700;text-transform:uppercase;padding:2px 8px;border-radius:10px;}
.pc-bulk-pill-ok{background:#dcfce7;color:#166534;}
.pc-bulk-pill-partial{background:#fef3c7;color:#92400e;}
.pc-bulk-pill-failed{background:#fee2e2;color:#991b1b;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if (!$client || $type === '' || $runId === ''): ?>
    <div class="lpc-empty"><h2>Nothing to show</h2><p>No client or job found.</p></div>
<?php else: ?>
<div class="pc-card">
    <h3 style="margin-top:0;"><?= h($title) ?> — <?= h($client['identity']['business_name'] ?? $clientId) ?></h3>
    <p id="pc-bulk-state" style="color:var(--pc-muted,#52607a);font-size:.88rem;">Starting…</p>
    <div class="pc-bulk-bar"><div class="pc-bulk-bar-fill" id="pc-bulk-bar-fill" style="width:0%;"></div></div>
    <div id="pc-bulk-results"></div>
    <div id="pc-bulk-done-actions" style="display:none;margin-top:14px;">
        <a href="<?= h($backUrl) ?>" class="btn-open">Back to Pages &rarr;</a>
    </div>
</div>
<script>
(function() {
    var type = <?= json_encode($type) ?>;
    var clientId = <?= json_encode($clientId) ?>;
    var runId = <?= json_encode($runId) ?>;
    var stateEl = document.getElementById('pc-bulk-state');
    var barFill = document.getElementById('pc-bulk-bar-fill');
    var resultsEl = document.getElementById('pc-bulk-results');
    var doneActions = document.getElementById('pc-bulk-done-actions');
    var terminal = {done: true, failed: true, stale: true};

    // One small per-type config — item noun, row text, and the stale-retry
    // hint — everything else (bar %, pill color, state machine) is shared.
    // bulk_action's verb/doneWord depend on which action actually ran
    // (validate vs regenerate_unlocked), read from the status payload
    // itself rather than guessed ahead of time.
    var CONFIGS = {
        research: {
            noun: 'cities', verbIng: 'Researching', doneWord: 'researched',
            rowText: function(r) { return r.city_id + (r.msg ? ' — ' + r.msg : ''); },
            staleHint: 'Safe to retry via Research selected cities.'
        },
        bulk: {
            noun: 'pages', verbIng: 'Building', doneWord: 'created',
            rowText: function(r) { return r.city_id + ' × ' + r.service_key + (r.msg ? ' — ' + r.msg : ''); },
            staleHint: 'Safe to retry via Add Page for whatever is missing.'
        },
        bulk_action: {
            noun: 'pages',
            verbIng: function(s) { return s.action === 'validate' ? 'Validating' : 'Regenerating'; },
            doneWord: function(s) { return s.action === 'validate' ? 'validated' : 'regenerated'; },
            rowText: function(r) { return r.page_id + (r.msg ? ' — ' + r.msg : ''); },
            staleHint: 'Safe to retry via Validate selected / Regenerate unlocked blocks.'
        }
    };
    var cfg = CONFIGS[type];

    function render(s) {
        var pct = s.total ? Math.round((s.done / s.total) * 100) : 0;
        barFill.style.width = pct + '%';
        var verbIng  = typeof cfg.verbIng  === 'function' ? cfg.verbIng(s)  : cfg.verbIng;
        var doneWord = typeof cfg.doneWord === 'function' ? cfg.doneWord(s) : cfg.doneWord;
        var label = {
            queued: 'Queued…',
            running: verbIng + ' ' + s.done + ' of ' + s.total + ' ' + cfg.noun + '…',
            done: 'Done — ' + s.ok + ' of ' + s.total + ' ' + cfg.noun + ' fully ' + doneWord + (s.partial ? ', ' + s.partial + ' partially (a block or two needs another look)' : '') + '.',
            failed: 'Finished with errors — ' + s.ok + ' of ' + s.total + ' ' + cfg.noun + ' fully ' + doneWord + (s.partial ? ', ' + s.partial + ' partially' : '') + ', ' + s.failed + ' had a real problem.',
            stale: 'The background job stopped unexpectedly (' + s.done + ' of ' + s.total + ' completed before it died). ' + cfg.staleHint,
            pending: 'Starting…'
        }[s.state] || s.state;
        // Real AI spend so far for this run, not an estimate — only present
        // on a regenerate_unlocked bulk_action (pluscities_bulk_action_job_
        // status() only computes it for that action, since 'validate' makes
        // no writer calls at all).
        if (typeof s.ai_cost_so_far === 'number') {
            label += ' ($' + s.ai_cost_so_far.toFixed(4) + ' in AI costs so far, ' + s.ai_calls_so_far + ' call' + (s.ai_calls_so_far === 1 ? '' : 's') + '.)';
        }
        stateEl.textContent = label;
        resultsEl.innerHTML = (s.results || []).map(function(r) {
            var pillClass = r.status === 'ok' ? 'pc-bulk-pill-ok' : (r.status === 'partial' ? 'pc-bulk-pill-partial' : 'pc-bulk-pill-failed');
            var text = cfg.rowText(r);
            return '<div class="pc-bulk-row"><span>' + text.replace(/</g, '&lt;') + '</span>'
                 + '<span class="pc-bulk-pill ' + pillClass + '">' + r.status + '</span></div>';
        }).join('');
        if (terminal[s.state]) {
            doneActions.style.display = 'block';
            return true;
        }
        return false;
    }

    function poll() {
        fetch('pluscities_job_status.php?type=' + encodeURIComponent(type) + '&client_id=' + encodeURIComponent(clientId) + '&run_id=' + encodeURIComponent(runId))
            .then(function(r) { return r.json(); })
            .then(function(s) {
                var finished = render(s);
                if (!finished) setTimeout(poll, 2000);
            })
            .catch(function() { setTimeout(poll, 3000); });
    }
    poll();
})();
</script>
<?php endif; ?>
<?php lpc_admin_close(); ?>
