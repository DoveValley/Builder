<?php
/**
 * The mass-caller filter — phone numbers that have called mass_caller_domain_threshold+
 * DIFFERENT fleet domains (a Fleet audit settings knob, default 5), almost certainly a
 * scanner/robocall network rather than real customers. Confirmed live 2026-12-31 while
 * reviewing which domains were "getting real calls": at the default threshold, 110
 * such numbers account for ~62% of all calls stored at the time, including one number
 * that hit 237 different domains at exactly 0 seconds every time (turned out on
 * inspection to be an SMS marketing bot, not a call scanner).
 *
 * ⚠ ONE PLACE ONLY, same reasoning as the other fleet boxes — do not add this to
 * batch.php or rollout.php.
 *
 * Reporting PLUS an on-demand action, deliberately no cron — Scott: "I don't wanna
 * make it self maintaining with a cron... can I put a button I periodically push."
 * The button runs tools/ctm_block_mass_callers.php --apply (same script the CLI uses,
 * via fleet_audit_api.php's 'mass_caller_block' audit entry) — adds every currently-
 * flagged number to CTM's real Do Not Call list, skipping ones already blocked. See
 * includes/calltrackingmetrics.php's ctm_add_do_not_call() for the confirmed-live API
 * mechanics (account-scoped only — the documented `agency` param did not propagate
 * across sub-accounts when tested).
 */

require_once __DIR__ . '/infra/lib/calls_audit.php';

$fmcThreshold = (int) infra_audit_setting('mass_caller_domain_threshold');
$fmcRows = calls_audit_mass_callers($faScope ?? null);
$fmcCalls = array_sum(array_column($fmcRows, 'calls'));
$fmcTotalCalls = (int) calls_audit_db()->query('SELECT COUNT(*) FROM ctm_call')->fetchColumn();
$fmcColour = $fmcRows ? '#b45309' : '#94a3b8';
$fmcCsrf = $csrf ?? ($csrfToken ?? ($_SESSION['csrf_token'] ?? ''));
?>
<div id="fmc" class="card" style="margin:0 0 16px;padding:12px 14px;border-left:3px solid <?= $fmcColour ?>">
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <strong style="font-size:.92rem">Mass caller filter</strong>
        <span style="font-size:.85rem">
            <?php if (!$fmcRows): ?>
                <span style="color:#64748b">No numbers crossing <?= $fmcThreshold ?>+ domains in this view.</span>
            <?php else: ?>
                <strong><?= count($fmcRows) ?></strong>
                <span style="color:#64748b">number<?= count($fmcRows) === 1 ? '' : 's' ?> each calling <?= $fmcThreshold ?>+ different sites</span>
                <span class="fa-warn">&middot; <?= (int) $fmcCalls ?> calls (<?= $fmcTotalCalls ? round(100 * $fmcCalls / $fmcTotalCalls) : 0 ?>% of all <?= (int) $fmcTotalCalls ?> calls fleet-wide)</span>
            <?php endif; ?>
        </span>
        <span style="font-size:.78rem;color:#94a3b8;margin-left:auto">Threshold: <?= $fmcThreshold ?>+ domains &middot; <?= (int) infra_audit_setting('mass_caller_min_calls') ?>+ calls (Fleet audit settings)</span>
        <button type="button" class="btn-sm-outline" id="fmcb-run" onclick="fmcbRun()" <?= $fmcRows ? '' : 'disabled' ?>>Block these now</button>
    </div>
    <div style="margin-top:6px;font-size:.78rem;color:#64748b">
        Not a customer — a real person doesn't call dozens of unrelated repair/pest/mold businesses. Listing
        here doesn't block anything by itself; click <strong>Block these now</strong> to actually add them to
        CTM's real Do Not Call list (skips any already blocked — safe to run again later as new numbers
        get flagged).
    </div>

    <?php if ($fmcRows): ?>
    <details style="margin-top:8px">
        <summary class="fa-sum">Flagged numbers (<?= count($fmcRows) ?>)</summary>
        <table class="fa-t">
            <thead><tr>
                <th>Caller</th>
                <th title="How many different fleet domains this number has called, all-time">Domains hit</th>
                <th>Calls</th>
                <th title="Ring-to-hangup, averaged">Avg duration</th>
                <th>Last call</th>
            </tr></thead>
            <tbody>
                <?php foreach ($fmcRows as $r): ?>
                <tr>
                    <td><?= h($r['caller_number']) ?></td>
                    <td><?= (int) $r['domains_hit'] ?></td>
                    <td><?= (int) $r['calls'] ?></td>
                    <td><?= round((float) $r['avg_duration'], 1) ?>s</td>
                    <td><?= h($r['last_called_at']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </details>
    <?php endif; ?>
    <div id="fmcb-log" style="display:none;margin-top:8px;font:.78rem/1.5 ui-monospace,monospace;
         white-space:pre-wrap;color:#475569;max-height:200px;overflow:auto"></div>
</div>

<script>
var FMCB_CSRF = <?= json_encode($fmcCsrf) ?>;
function fmcbRun() {
    var btn = document.getElementById('fmcb-run'), log = document.getElementById('fmcb-log');
    btn.disabled = true; btn.textContent = 'Blocking…';
    log.style.display = 'block';
    log.textContent = 'Checking the flagged list against CTM and adding any that are missing…';
    var fd = new FormData();
    fd.append('csrf_token', FMCB_CSRF);
    fetch('fleet_audit_api.php?action=run&audit=mass_caller_block', {method: 'POST', body: fd})
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (d.error) { log.textContent = d.error; btn.disabled = false; btn.textContent = 'Block these now'; return; }
            fmcbPoll();
        })
        .catch(function (e) { log.textContent = 'Could not start: ' + e; btn.disabled = false; btn.textContent = 'Block these now'; });
}
function fmcbPoll() {
    fetch('fleet_audit_api.php?action=status&audit=mass_caller_block')
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (d.log) document.getElementById('fmcb-log').textContent = d.log;
            if (d.running) { setTimeout(fmcbPoll, 3000); return; }
            location.reload();
        })
        .catch(function () { setTimeout(fmcbPoll, 5000); });
}
</script>
