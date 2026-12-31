<?php
/**
 * infra/lib/audit_settings.php — the judgement calls behind the fleet audit boxes.
 *
 * ── WHY ITS OWN FILE AND NOT fleet_settings.php ──────────────────────────────────
 * Same pattern deliberately (defaults → clean → read → save, clamped on every read,
 * so a hand-edited or half-written file cannot produce nonsense) but its own storage,
 * so the audit feature stays removable whole. fleet_settings.json holds things the
 * FACTORY needs to operate — when a domain goes live, how many zones an account takes.
 * These are reporting thresholds. Mixing them would mean deleting the audits later
 * required surgery on the file that decides go-live times.
 *
 * ── WHAT BELONGS HERE, AND WHAT DOES NOT ─────────────────────────────────────────
 * Everything here is POLICY — a reasonable person could choose differently, and the
 * right value changes as the fleet matures. What is deliberately NOT here:
 *
 *   · the Googlebot IP ranges and the verify-by-IP rule — 30 of 78 claimed Googlebot
 *     hits were fake; that is not a preference
 *   · the -1 ≠ 0 conventions
 *   · rank depth 100 — depth 20 would have called a site at #72 "not ranking"
 *   · the crawl cron cadence against the ~3.5-day log window — a hard constraint
 *
 * A wrong value for any of those is a silently wrong answer, not a different opinion.
 *
 * ⚠ CHANGING A THRESHOLD CHANGES WHAT A NUMBER MEANS. Move stale_crawl_days from 7 to
 * 14 and the crawl box goes green without one thing improving. So every panel shows
 * the thresholds in force next to its verdict — the same reason a rank row stores the
 * location and depth it was measured at.
 */
require_once __DIR__ . '/store.php';

function infra_audit_settings_defaults(): array
{
    return [
        // Under this many days since go-live, "not indexed"/"not ranking" is just new.
        // 21 because the measured curve on 2026-10-21 showed ~21-day sites at 26-81%
        // indexed while 7-day sites had a single page each.
        'too_new_days'          => 21,
        // How long Google's silence is worth flagging on the crawl box.
        'stale_crawl_days'      => 7,
        // Google's site: count swings (62, 10, NULL for one query ninety seconds
        // apart), so a one-sweep fall is recorded but not alarmed on.
        'index_drop_sweeps'     => 2,
        // Which keyword tiers the rank sweep pays for. Drives the bill directly:
        // home+high-1 = 567 keywords = $6.18; adding high-2 roughly doubles it.
        'rank_tiers'            => 'high-1',
        // DataForSEO throttles; more is not faster past a point. See the backoff note
        // in rank_audit.php — 2 was not better than 4 in testing.
        'probe_concurrency'     => 4,
        // How often the UNATTENDED rank sweep fires (rank_tick.php, cron-driven).
        // Weekly by default; the button on the panel still runs one on demand any time.
        'rank_cadence_weeks'    => 1,
        // The ON/OFF switch for the unattended sweep. Pausing this does NOT touch
        // /etc/cron.d/infra-rank — the cron keeps ticking daily, it just finds
        // nothing due and spends nothing. See rank_audit_due().
        'rank_cadence_enabled'  => true,
        // Measured 2026-10-21 ($70.3400 → $70.2206 over 11 probes). Shown in the
        // confirm dialog, so it being wrong means being lied to about the spend.
        'cost_per_probe'        => 0.0109,
        // Lines of access log pulled per domain. Bailey's whole file was 3,320 lines
        // spanning 3.5 days; a busier site holds less, so bigger is safer.
        'crawl_tail_lines'      => 5000,
        // CallTrackingMetrics sub-account IDs to sweep, comma-separated. Scott confirmed
        // 2026-10-21 this is "151459 for now" with more expected later — plural from day
        // one so adding a second account is a settings edit, not a code change.
        'ctm_account_ids'       => '151459',
        // A call under this many seconds of ACTUAL TALK TIME doesn't count as a real
        // contact — the "money call" bar. Measured 2026-10-21: 14 of the last 15 calls
        // on the one configured account were 0-3s talk time (rang briefly, never
        // connected) — a bare call count would have reported noise as leads. Raised
        // from the original 30s starting guess to 90s on 2026-11-10 (Scott: a short
        // "hi, do you do X" exchange can clear 30s without being a real lead) — still a
        // judgement call, not a validated figure; revisit as more volume comes in.
        'calls_engaged_seconds' => 90,
        // How far back the FIRST sync for a newly-added account reaches. After that,
        // sync is incremental from its own cursor. The one account checked has call
        // history back to 2021 for OTHER businesses sharing it — see the warning in
        // ctm_list_calls() — so this is deliberately not "all of it."
        'calls_backfill_days'   => 180,
        // calls_audit_mass_callers()'s flagging bar — a caller_number touching this
        // many or more DIFFERENT fleet domains is a scanner/spam network, not a
        // customer. Confirmed live 2026-12-31: at 5+, 110 numbers accounted for ~62%
        // of all calls fleet-wide, including a 237-domain SMS bot at 0s every time.
        // Scott may want this lower (3-4) to catch more — the 3-4 domain band showed
        // the same short, uniform-duration signature as the confirmed 5+ bots when
        // checked live, not an obviously different (i.e. real-customer-shopping-
        // around) pattern, but a real person comparing 2-3 repair quotes is also
        // plausible at the low end, so this is a judgement call, not a measured fact.
        'mass_caller_domain_threshold' => 5,
        // An additional, optional floor — require this many total calls too, not just
        // domain spread. Default 1 means "no extra filter" (every flagged number
        // already has at least 1 call by definition).
        'mass_caller_min_calls' => 1,
        // A SECOND, independent flagging rule — catches the opposite shape from the
        // domain-spread rule above: a number hammering ONE or TWO sites repeatedly,
        // every call too short to be a real conversation, rather than spreading across
        // many sites. Confirmed live 2026-12-31 against 3 real numbers the spread rule
        // missed entirely: one called the same domain 8 times over a month, every call
        // exactly 0 seconds (looks like an automated line-check on a schedule); two
        // others called a single domain 5-7 times within one minute, 0-2s each (a
        // redial burst). A number is flagged if it trips EITHER rule.
        'mass_caller_burst_min_calls'    => 5,
        'mass_caller_burst_max_seconds'  => 20,
    ];
}

function infra_audit_settings_clean(array $raw): array
{
    $d = infra_audit_settings_defaults();
    $int = function ($v, int $lo, int $hi, int $def) {
        return is_numeric($v) ? max($lo, min($hi, (int) $v)) : $def;
    };
    $tier = strtolower(trim((string) ($raw['rank_tiers'] ?? '')));
    return [
        'too_new_days'      => $int($raw['too_new_days']      ?? null, 0,   180,   $d['too_new_days']),
        'stale_crawl_days'  => $int($raw['stale_crawl_days']  ?? null, 1,    90,   $d['stale_crawl_days']),
        // 1 would alarm on a single noisy probe, which is the thing it exists to stop.
        'index_drop_sweeps' => $int($raw['index_drop_sweeps'] ?? null, 2,    10,   $d['index_drop_sweeps']),
        'rank_tiers'        => in_array($tier, ['high-1', 'high-2', 'high-3'], true) ? $tier : $d['rank_tiers'],
        // Hard ceiling of 8: the shared HTTP helper will not usefully go beyond it and
        // DataForSEO starts failing probes, which this estate then has to retry.
        'probe_concurrency' => $int($raw['probe_concurrency'] ?? null, 1,     8,   $d['probe_concurrency']),
        // 1-12 weeks: below weekly is paying DataForSEO for noise (see
        // RANK_MIN_SWEEP_GAP_HOURS); past a quarter the panel is effectively unattended.
        'rank_cadence_weeks' => $int($raw['rank_cadence_weeks'] ?? null, 1,    12,   $d['rank_cadence_weeks']),
        'rank_cadence_enabled' => array_key_exists('rank_cadence_enabled', $raw)
                                ? filter_var($raw['rank_cadence_enabled'], FILTER_VALIDATE_BOOLEAN)
                                : $d['rank_cadence_enabled'],
        'cost_per_probe'    => is_numeric($raw['cost_per_probe'] ?? null)
                                ? max(0.0, min(1.0, round((float) $raw['cost_per_probe'], 4)))
                                : $d['cost_per_probe'],
        'crawl_tail_lines'  => $int($raw['crawl_tail_lines']  ?? null, 500, 50000, $d['crawl_tail_lines']),
        // Free-text, parsed by calls_audit_accounts() — comma/whitespace separated,
        // non-numeric entries dropped rather than rejecting the whole field (so a typo
        // in a second ID can't silently zero out the first, already-working one).
        'ctm_account_ids'   => (static function ($v) use ($d) {
            $ids = array_values(array_unique(array_filter(
                preg_split('/[\s,]+/', (string) $v) ?: [],
                fn($id) => $id !== '' && ctype_digit($id)
            )));
            return $ids ? implode(',', $ids) : $d['ctm_account_ids'];
        })($raw['ctm_account_ids'] ?? null),
        'calls_engaged_seconds' => $int($raw['calls_engaged_seconds'] ?? null, 5,  300, $d['calls_engaged_seconds']),
        'calls_backfill_days'   => $int($raw['calls_backfill_days']   ?? null, 7,  730, $d['calls_backfill_days']),
        // 2 is the floor, not 1 — a number touching just 1 OTHER domain besides its
        // own first call is not "many domains" by any reading of the word.
        'mass_caller_domain_threshold' => $int($raw['mass_caller_domain_threshold'] ?? null, 2, 50, $d['mass_caller_domain_threshold']),
        'mass_caller_min_calls'        => $int($raw['mass_caller_min_calls']        ?? null, 1, 100, $d['mass_caller_min_calls']),
        'mass_caller_burst_min_calls'   => $int($raw['mass_caller_burst_min_calls']   ?? null, 2,  100, $d['mass_caller_burst_min_calls']),
        'mass_caller_burst_max_seconds' => $int($raw['mass_caller_burst_max_seconds'] ?? null, 1,  300, $d['mass_caller_burst_max_seconds']),
    ];
}

/** Always clamped, so no caller has to defend itself against the stored file. */
function infra_audit_settings(): array
{
    return infra_audit_settings_clean(infra_load_json(infra_config_path('audit_settings.json'), []));
}

/** One setting, clamped. */
function infra_audit_setting(string $key)
{
    $s = infra_audit_settings();
    return $s[$key] ?? null;
}

/** Merge $changes over the current settings, clamp, save. @return array the saved settings */
function infra_audit_settings_save(array $changes): array
{
    $merged = array_merge(infra_audit_settings(),
        array_filter($changes, fn($v) => $v !== '' && $v !== null));
    $s = infra_audit_settings_clean($merged);
    infra_save_json(infra_config_path('audit_settings.json'), $s);
    return $s;
}

/**
 * Which keyword tiers a rank sweep covers, as the list rank_audit.php filters on.
 *
 * The homepage term carries an EMPTY tier in keyword_map.json, so it is always
 * included — a rank report that silently omitted the main keyword would be worse than
 * no report. Choosing "high-2" means high-1 AND high-2, not high-2 alone: the setting
 * reads as a depth, which is how a person thinks about it.
 */
function infra_audit_rank_tier_list(): array
{
    $want = (string) infra_audit_setting('rank_tiers');
    $tiers = [''];
    foreach (['high-1', 'high-2', 'high-3'] as $t) {
        $tiers[] = $t;
        if ($t === $want) break;
    }
    return $tiers;
}

/** The configured CTM sub-account IDs as a plain array, already clamped/deduped. */
function infra_audit_ctm_account_ids(): array
{
    return array_values(array_filter(explode(',', (string) infra_audit_setting('ctm_account_ids'))));
}
