<?php
/**
 * Re-issue a Cloudflare zone for a domain whose zone was deleted outright — found
 * 2026-12-16 via the fleet fingerprint check: 21 'live' domains with zero DNS
 * resolution at all, because their cf_zone_id is in NONE of the configured accounts.
 *
 * DIFFERENT FAULT FROM tools/repair_stale_cf_zone.php. That script fixes a zone that
 * still exists but under the WRONG account (a box move without a matching zone move) —
 * it explicitly SKIPS a zone id found in zero accounts ("may have been deleted at
 * Cloudflare") because re-creating one is a different, riskier operation it was never
 * built for. This script is that other half: every domain here already has the RIGHT
 * account on record, correctly bound to the box it's actually on — the account was
 * never wrong, the zone is just gone. The fix is narrower: create a fresh zone under
 * the account already on file, not hunt for a different one.
 *
 * SAFETY. Every domain here is already fully down (zero DNS resolution — verified by
 * hand on 7 of 21 before writing this) and already marked 'live' with a registrar on
 * file, so this always does the NS switch; there is no non-live path. That also means
 * there is no "leave the old zone as a working fallback" case repair_stale_cf_zone.php
 * has — the old zone doesn't exist, so there is nothing to protect by holding back.
 *
 * Usage:
 *   php tools/repair_deleted_cf_zone.php                  # dry run
 *   php tools/repair_deleted_cf_zone.php --domain=foo.com  # dry run, one domain
 *   php tools/repair_deleted_cf_zone.php --apply           # write for real
 *
 * Defaults to a DRY RUN. Nothing is created or changed at Cloudflare or the registrar
 * without --apply.
 */

$base = dirname(__DIR__);
require_once $base . '/admin/infra/lib/store.php';
require_once $base . '/admin/infra/lib/state.php';
require_once $base . '/admin/infra/lib/http.php';
require_once $base . '/admin/infra/lib/cache.php';
require_once $base . '/admin/infra/lib/cloudflare.php';
require_once $base . '/admin/infra/lib/hestia_fleet.php';
require_once $base . '/admin/infra/lib/cf_alloc.php';
require_once $base . '/admin/infra/lib/pipeline.php';
require_once $base . '/admin/infra/lib/registrar.php';

$opt   = getopt('', ['domain::', 'apply']);
$apply = isset($opt['apply']);
$only  = strtolower(trim((string) ($opt['domain'] ?? '')));

function say(string $s = ''): void { echo $s, "\n"; }

$sql = "SELECT domain, server_id, cf_zone_id, cf_account_id, status, registrar
         FROM domains WHERE status = 'live' AND cf_zone_id != '' ORDER BY domain";
$rows = infra_state_db()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
if ($only) $rows = array_values(array_filter($rows, fn($r) => $r['domain'] === $only));

$accounts = infra_cf_accounts();
$byAcctId = [];
foreach ($accounts as $a) $byAcctId[(string) ($a['id'] ?? '')] = $a;
$zoneOwner = [];
foreach ($accounts as $a) {
    foreach (cf_list_zones($a) as $z) $zoneOwner[$z['id']][] = $a;
}

say(($apply ? 'APPLYING' : 'DRY RUN — nothing will be written') . '. Checking ' . count($rows) . ' live domain(s).');
say(str_repeat('─', 78));

$done = 0; $skipped = 0; $checked = 0;
foreach ($rows as $rec) {
    $domain = $rec['domain'];
    $owners = $zoneOwner[$rec['cf_zone_id']] ?? [];
    if (count($owners) !== 0) continue; // not this fault — repair_stale_cf_zone.php's territory, or nothing wrong
    $checked++;

    say('');
    say($domain);
    $skip = function (string $why) use (&$skipped) { say('   ⏭  SKIPPED — ' . $why); $skipped++; };

    $acct = $byAcctId[$rec['cf_account_id']] ?? null;
    if (!$acct) { $skip('its recorded account ' . $rec['cf_account_id'] . ' is not configured — resolve by hand'); continue; }

    $target = infra_hestia_server((string) $rec['server_id']);
    if (!$target) { $skip('its box, ' . $rec['server_id'] . ', is not in the box registry'); continue; }

    $bound = trim((string) ($acct['server_id'] ?? ''));
    if ($bound !== (string) $rec['server_id']) {
        $skip('its account is bound to ' . $bound . ', not its own box ' . $rec['server_id']
            . ' — that is repair_stale_cf_zone.php\'s fault, not this one');
        continue;
    }

    $ip = $target['default_ip'] ?? ($target['host'] ?? '');
    if ($ip === '') { $skip('its box has no known IP on record'); continue; }

    if (trim((string) $rec['registrar']) === '') { $skip('live but no registrar on record — cannot switch NS'); continue; }

    say('   account ' . $acct['label'] . '  (already correctly bound to ' . ($target['label'] ?? $rec['server_id']) . ')');
    say('   old zone ' . substr($rec['cf_zone_id'], 0, 12) . '…  — confirmed in 0 configured accounts, i.e. gone');
    say('   plan     create a new zone under ' . $acct['label'] . ' → A records → ' . $ip
        . ' → SSL full + HSTS → switch ' . $rec['registrar'] . ' NS to the new zone');

    if (!$apply) { $done++; continue; }

    $z = cf_create_zone($acct, $domain);
    if (!$z['ok']) { say('   zone    ✗ ' . $z['message']); $skipped++; continue; }
    $newZoneId = $z['zone_id'];
    $newNs     = $z['name_servers'];
    say('   zone    ✓ created ' . substr($newZoneId, 0, 12) . '…');

    $a1 = cf_upsert_a_record($acct, $newZoneId, $domain, $ip, true);
    say('   A @     ' . ($a1['ok'] ? '✓ ' . $a1['message'] : '✗ ' . $a1['message']));
    $a2 = cf_upsert_a_record($acct, $newZoneId, 'www.' . $domain, $ip, true);
    say('   A www   ' . ($a2['ok'] ? '✓ ' . $a2['message'] : '✗ ' . $a2['message']));

    $ssl = cf_set_ssl_mode($acct, $newZoneId, 'full');
    say('   SSL     ' . ($ssl['ok'] ? '✓ full' : '✗ ' . $ssl['message']));
    $hsts = cf_set_hsts($acct, $newZoneId);
    say('   HSTS    ' . ($hsts['ok'] ? '✓ on' : '✗ ' . $hsts['message']));

    $sw = infra_registrar_set_ns($domain, $newNs, (string) $rec['registrar']);
    say('   NS switch ' . ($sw['ok'] ? '✓ ' . $sw['message'] : '✗ ' . $sw['message']));

    infra_state_upsert_domain([
        'domain'        => $domain,
        'cf_zone_id'    => $newZoneId,
        'cf_account_id' => (string) $acct['id'],
        'nameservers'   => implode(',', $newNs),
    ]);
    infra_pipeline_set($domain, 'zone', INFRA_STEP_TODO, 'repair: new zone issued after the old one was found deleted');
    infra_pipeline_set($domain, 'assign', INFRA_STEP_TODO, 'repair: re-deriving after zone correction');

    $done++;
}

say('');
say(str_repeat('─', 78));
say(($apply ? 'DONE' : 'WOULD PROCESS') . ' — ' . $done . ' of ' . $checked . ' matching this fault (' . $skipped . ' skipped).'
    . ($only === '' && $checked === 0 ? ' Nothing matched — re-check with the fingerprint card first.' : ''));
