<?php
/**
 * The mass-caller filter — phone numbers flagged by calls_audit_mass_callers() on
 * either of two rules (see that function's docblock for the full detail and the real
 * numbers behind each): SPREAD (calling mass_caller_domain_threshold+ DIFFERENT fleet
 * domains, default 5 — a scanner working through the fleet) or BURST (mass_caller_
 * burst_min_calls+ calls, default 5, every one under mass_caller_burst_max_seconds,
 * default 20s — hammering one site repeatedly instead of spreading). Confirmed live
 * 2026-12-31: SPREAD alone caught 110 numbers (~62% of all calls fleet-wide, including
 * a 237-domain SMS marketing bot); BURST caught 3 more SPREAD missed entirely (one
 * calling a single domain 8 times over a month at exactly 0s each, two others redial-
 * bursting one domain 5-7 times within a single minute).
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
$fmcBurstMinCalls = (int) infra_audit_setting('mass_caller_burst_min_calls');
$fmcBurstMaxSeconds = (int) infra_audit_setting('mass_caller_burst_max_seconds');
$fmcRows = calls_audit_mass_callers($faScope ?? null);
$fmcCalls = array_sum(array_column($fmcRows, 'calls'));
$fmcTotalCalls = (int) calls_audit_db()->query('SELECT COUNT(*) FROM ctm_call')->fetchColumn();
$fmcColour = $fmcRows ? '#b45309' : '#94a3b8';
$fmcCsrf = $csrf ?? ($csrfToken ?? ($_SESSION['csrf_token'] ?? ''));
$fmcReasonLabel = ['spread' => 'Spread', 'burst' => 'Burst', 'spread+burst' => 'Spread + Burst'];
?>
<div id="fmc" class="card" style="margin:0 0 16px;padding:12px 14px;border-left:3px solid <?= $fmcColour ?>">
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <strong style="font-size:.92rem">Mass caller filter</strong>
        <a href="#" onclick="fmcInfo();return false;" title="What this flags, and what the button does"
           style="text-decoration:none;color:#94a3b8;font-size:1.05rem">&#9432;</a>
        <span style="font-size:.85rem">
            <?php if (!$fmcRows): ?>
                <span style="color:#64748b">No numbers flagged in this view.</span>
            <?php else: ?>
                <strong><?= count($fmcRows) ?></strong>
                <span style="color:#64748b">number<?= count($fmcRows) === 1 ? '' : 's' ?> flagged (spread across <?= $fmcThreshold ?>+ sites, or bursting <?= $fmcBurstMinCalls ?>+ calls under <?= $fmcBurstMaxSeconds ?>s)</span>
                <span class="fa-warn">&middot; <?= (int) $fmcCalls ?> calls (<?= $fmcTotalCalls ? round(100 * $fmcCalls / $fmcTotalCalls) : 0 ?>% of all <?= (int) $fmcTotalCalls ?> calls fleet-wide)</span>
            <?php endif; ?>
        </span>
        <span style="font-size:.78rem;color:#94a3b8;margin-left:auto">Thresholds set on Fleet audit settings</span>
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
                <th title="Which rule flagged this number — see the card's own docblock for what each means">Why</th>
                <th title="How many different fleet domains this number has called, all-time">Domains hit</th>
                <th>Calls</th>
                <th title="Ring-to-hangup, averaged">Avg duration</th>
                <th title="The LONGEST single call — what the Burst rule actually checks">Max duration</th>
                <th>Last call</th>
            </tr></thead>
            <tbody>
                <?php foreach ($fmcRows as $r): ?>
                <tr>
                    <td><?= h($r['caller_number']) ?></td>
                    <td><?= h($fmcReasonLabel[$r['reason']] ?? $r['reason']) ?></td>
                    <td><?= (int) $r['domains_hit'] ?></td>
                    <td><?= (int) $r['calls'] ?></td>
                    <td><?= round((float) $r['avg_duration'], 1) ?>s</td>
                    <td><?= (int) $r['max_duration'] ?>s</td>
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

<div id="fmc-modal-bg" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:60;
     align-items:center;justify-content:center" onclick="fmcInfoClose(event)">
    <div style="background:#fff;border-radius:8px;padding:18px 22px;max-width:720px;width:92%;max-height:84vh;
         overflow:auto;box-shadow:0 10px 30px rgba(0,0,0,.2);line-height:1.6;font-size:.86rem;color:#334155">
        <h3 style="margin:0 0 4px;font-size:1.05rem;color:#1e3a5f">Mass caller filter</h3>
        <p style="margin:0 0 10px;color:#64748b">
            Which phone numbers calling your fleet's tracking numbers are probably NOT real customers.
        </p>
        <p style="margin:0 0 14px;padding:8px 10px;background:#fef3c7;border-radius:6px;color:#78350f">
            <strong>CTM account(s) in scope right now: <?= h(infra_audit_setting('ctm_account_ids')) ?></strong> —
            only calls synced from THESE account(s) are checked by anything on this card. Other CTM accounts
            can be added on the <strong>CTM sub-account IDs</strong> field (Fleet audit settings, below), but
            an account only actually counts for anything here once its own tracking labels can be matched
            back to a fleet domain — confirmed live 2026-12-31 that two other real, active CTM accounts on
            this estate (one legacy-labelled, one PlusCities' own per-client tracking) produced zero usable
            matches when tried, so they were taken back out rather than left configured for no benefit.
        </p>

        <h4 style="margin:0 0 4px;font-size:.9rem">Rule 1 — Spread</h4>
        <p style="margin:0 0 14px">
            A number gets flagged if it has called at least <strong><?= $fmcThreshold ?></strong> DIFFERENT
            fleet domains (all-time) AND has made at least <strong><?= (int) infra_audit_setting('mass_caller_min_calls') ?></strong>
            call(s) total. A real person doesn't call dozens of unrelated appliance/pest/mold/restoration
            businesses — this catches scanners and spam bots working through the fleet's numbers one by
            one. Confirmed live 2026-12-31: at the default threshold of 5, 110 numbers accounted for ~62%
            of all calls fleet-wide, including one number that had texted 237 different domains the moment
            each one went live (an SMS marketing bot, not a phone scanner).
        </p>

        <h4 style="margin:0 0 4px;font-size:.9rem">Rule 2 — Burst</h4>
        <p style="margin:0 0 14px">
            A number gets flagged if it has made at least <strong><?= $fmcBurstMinCalls ?></strong> calls
            total AND every single one of them was under <strong><?= $fmcBurstMaxSeconds ?></strong> seconds
            (checked against the LONGEST call it ever made, not the average — one real answered call is
            enough to clear a number of this rule). This is the opposite shape from Spread: hammering ONE
            or two sites repeatedly instead of spreading across many. Confirmed live 2026-12-31 against 3
            real numbers Spread missed entirely: one called the same domain 8 times over a month, every
            call exactly 0 seconds (looks like an automated line-check on a schedule); two others called a
            single domain 5-7 times within ONE MINUTE (a redial burst).
        </p>

        <p style="margin:0 0 14px">
            A number only needs to trip ONE of the two rules to be flagged — the "Why" column in the table
            shows which. Both rules' numbers (how many domains, how many calls, how many seconds) are
            adjustable on the <strong>Fleet audit settings</strong> card below, and take effect immediately.
        </p>

        <h4 style="margin:0 0 4px;font-size:.9rem">What the button actually does</h4>
        <p style="margin:0 0 14px">
            Flagging here is reporting only — nothing is blocked automatically. Clicking
            <strong>Block these now</strong> checks the current flagged list against CTM's real Do Not Call
            list, skips any number already on it, and adds the rest — from that point on, that caller gets
            a busy signal instead of ringing through to any tracking number on the account, and you're not
            charged for the attempt. Deliberately no cron — this only ever runs when you click it, and it's
            safe to click again later; it only ever adds what's newly flagged and not yet blocked.
        </p>
        <div style="text-align:right"><button type="button" class="btn-sm-outline" onclick="fmcInfoClose()">Close</button></div>
    </div>
</div>

<script>
function fmcInfo() { document.getElementById('fmc-modal-bg').style.display = 'flex'; }
function fmcInfoClose(e) {
    if (e && e.type === 'click' && e.target && e.target.id !== 'fmc-modal-bg') return;
    document.getElementById('fmc-modal-bg').style.display = 'none';
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') fmcInfoClose(); });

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
