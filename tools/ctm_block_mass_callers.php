<?php
/**
 * Adds every currently-flagged mass caller (calls_audit_mass_callers() — a phone
 * number that's called 5+ different fleet domains, almost certainly a scanner/spam
 * operation rather than a customer) to CTM's real Do Not Call list, so it stops
 * reaching tracking numbers going forward.
 *
 * Real mechanism, confirmed live 2026-12-31 (CTM's own docs weren't reachable to
 * verify up front — found via a third-party API reference, then confirmed by
 * actually adding a number and reading it back on the real account):
 *   GET  /accounts/{id}/do_not_calls.json          — list
 *   POST /accounts/{id}/do_not_calls.json {number}  — add
 * Account-scoped only — the documented `agency` param did NOT propagate a block to a
 * second sub-account under the same real agency when tested live. This tool loops
 * every account in infra_audit_ctm_account_ids() (today: just 151459 — the only
 * account the Fleet calls check actually syncs; the other configured CTM credential
 * files on disk aren't in that setting, so there's no call data for them yet and
 * nothing to block there until they're added to that setting and synced first).
 *
 * Skips any (number, account) pair already on that account's list — safe to re-run
 * as new numbers get flagged later, won't re-add ones already blocked.
 *
 * Defaults to a DRY RUN — prints exactly what would be added, nothing is written.
 *
 * Usage:
 *   php tools/ctm_block_mass_callers.php
 *   php tools/ctm_block_mass_callers.php --apply
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../admin/infra/lib/calls_audit.php';
require_once __DIR__ . '/../admin/infra/lib/audit_settings.php';
require_once __DIR__ . '/../includes/calltrackingmetrics.php';

$apply = isset(getopt('', ['apply'])['apply']);

$accountIds = infra_audit_ctm_account_ids();
if (!$accountIds) {
    fwrite(STDERR, "No CTM account configured (ctm_account_ids is empty — see Fleet audit settings).\n");
    exit(1);
}

$flagged = calls_audit_mass_callers(null);
if (!$flagged) {
    echo "No numbers currently cross the mass-caller threshold. Nothing to do.\n";
    exit(0);
}

/** CTM stores Do Not Call numbers digits-only (no leading +) — normalize both sides to compare safely. */
function ctm_bare_digits(string $n): string
{
    return preg_replace('/\D+/', '', $n) ?? '';
}

// Pull each account's existing list ONCE, not once per number.
$existing = []; // accountId => [bareDigits => true]
foreach ($accountIds as $accountId) {
    $list = ctm_list_do_not_calls($accountId);
    if (!$list['ok']) {
        fwrite(STDERR, "Could not read account {$accountId}'s Do Not Call list: {$list['error']}\n");
        exit(1);
    }
    $existing[$accountId] = array_fill_keys(array_map('ctm_bare_digits', $list['numbers']), true);
}

$toAdd = []; // [['number' => '+1...', 'account_id' => '...', 'domains_hit' => N, 'calls' => N], ...]
foreach ($flagged as $f) {
    $bare = ctm_bare_digits($f['caller_number']);
    if ($bare === '') continue;
    foreach ($accountIds as $accountId) {
        if (isset($existing[$accountId][$bare])) continue; // already blocked there
        $toAdd[] = [
            'number'      => $f['caller_number'],
            'account_id'  => $accountId,
            'domains_hit' => (int) $f['domains_hit'],
            'calls'       => (int) $f['calls'],
        ];
    }
}

if (!$toAdd) {
    echo "All " . count($flagged) . " flagged number(s) are already on the Do Not Call list for every configured account. Nothing to do.\n";
    exit(0);
}

echo ($apply ? "APPLYING" : "DRY RUN") . " — " . count($toAdd) . " (number, account) pair(s) to add"
    . " across " . count($flagged) . " flagged number(s) and " . count($accountIds) . " account(s):\n\n";
printf("%-18s %-10s %-12s %-6s\n", "Number", "Account", "Domains hit", "Calls");
foreach ($toAdd as $row) {
    printf("%-18s %-10s %-12d %-6d\n", $row['number'], $row['account_id'], $row['domains_hit'], $row['calls']);
}

if (!$apply) {
    echo "\nDry run only — nothing written. Re-run with --apply to actually add these.\n";
    exit(0);
}

echo "\nApplying...\n";
$done = 0; $failed = 0;
foreach ($toAdd as $row) {
    $r = ctm_add_do_not_call($row['account_id'], $row['number']);
    if ($r['ok']) {
        $done++;
        echo "  OK    {$row['number']} -> account {$row['account_id']}\n";
    } else {
        $failed++;
        echo "  FAIL  {$row['number']} -> account {$row['account_id']}: {$r['error']}\n";
    }
}
echo "\nDone: {$done} added, {$failed} failed, of " . count($toAdd) . " attempted.\n";
exit($failed > 0 ? 1 : 0);
