<?php
/**
 * The mass-caller filter — phone numbers that have called 5+ DIFFERENT fleet domains,
 * almost certainly a scanner/robocall network rather than real customers. Confirmed
 * live 2026-12-31 while reviewing which domains were "getting real calls": 96 such
 * numbers account for 62% of all 3,191 calls stored at the time, including one number
 * that hit 237 different domains at exactly 0 seconds every time.
 *
 * ⚠ ONE PLACE ONLY, same reasoning as the other fleet boxes — do not add this to
 * batch.php or rollout.php.
 *
 * Reporting/visibility ONLY — this does not block, flag, or alter anything in CTM.
 * It exists so a mass caller can be spotted before trusting a domain's call count,
 * not to act on it automatically.
 */

require_once __DIR__ . '/infra/lib/calls_audit.php';

$fmcRows = calls_audit_mass_callers($faScope ?? null);
$fmcCalls = array_sum(array_column($fmcRows, 'calls'));
$fmcTotalCalls = (int) calls_audit_db()->query('SELECT COUNT(*) FROM ctm_call')->fetchColumn();
$fmcColour = $fmcRows ? '#b45309' : '#94a3b8';
?>
<div id="fmc" class="card" style="margin:0 0 16px;padding:12px 14px;border-left:3px solid <?= $fmcColour ?>">
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <strong style="font-size:.92rem">Mass caller filter</strong>
        <span style="font-size:.85rem">
            <?php if (!$fmcRows): ?>
                <span style="color:#64748b">No numbers crossing <?= (int) CALLS_AUDIT_MASS_CALLER_DOMAIN_THRESHOLD ?>+ domains in this view.</span>
            <?php else: ?>
                <strong><?= count($fmcRows) ?></strong>
                <span style="color:#64748b">number<?= count($fmcRows) === 1 ? '' : 's' ?> each calling <?= (int) CALLS_AUDIT_MASS_CALLER_DOMAIN_THRESHOLD ?>+ different sites</span>
                <span class="fa-warn">&middot; <?= (int) $fmcCalls ?> calls (<?= $fmcTotalCalls ? round(100 * $fmcCalls / $fmcTotalCalls) : 0 ?>% of all <?= (int) $fmcTotalCalls ?> calls fleet-wide)</span>
            <?php endif; ?>
        </span>
    </div>
    <div style="margin-top:6px;font-size:.78rem;color:#64748b">
        Not a customer — a real person doesn't call dozens of unrelated repair/pest/mold businesses. These
        numbers are excluded from nothing automatically; this is visibility only, so a domain's raw call
        count isn't trusted at face value before checking who's actually calling.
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
</div>
