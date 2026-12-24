<?php
/** admin/pluscities_ctm_save.php — save/action handler for admin/pluscities_ctm.php.
 *  Standalone — no pluscities_clients/, pages, or DNI reference anywhere below. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/calltrackingmetrics.php';
require_once __DIR__ . '/../includes/pluscities_ctm_tab.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() !== 'super_admin') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_ctm.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_ctm.php?msg=error:Invalid+request+token'); exit;
}

$back = 'pluscities_ctm.php';
$rows = pluscities_ctm_numbers();

function pluscities_ctm_next_id(array $rows): int
{
    $max = 0;
    foreach ($rows as $r) $max = max($max, (int) ($r['id'] ?? 0));
    return $max + 1;
}

/**
 * City/state -> real area code, same resolution chain Site Factory's batch
 * tool already uses: an explicit override always wins (no lookup at all);
 * otherwise the free instant lookup (ctm_area_code_for_city — the manual
 * correction table + the fleet's own cities reference); only if THAT comes
 * back empty does this fall back to a real AI+web-search check, which is
 * itself cached fleet-wide so the same city is never billed twice.
 */
function pluscities_ctm_resolve_area_code(string $city, string $ss, string $override): array
{
    if ($override !== '') return ['ok' => true, 'area_code' => $override, 'source' => 'override'];
    if ($city === '' || $ss === '') return ['ok' => false, 'error' => 'City and State are required when no Area Code override is given.'];

    $known = ctm_area_code_for_city($city, $ss);
    if ($known) return ['ok' => true, 'area_code' => $known, 'source' => 'known'];

    $ai = ctm_verify_area_code_via_ai($city, $ss);
    if ($ai['checked'] && $ai['primary_code'] !== '') {
        return ['ok' => true, 'area_code' => $ai['primary_code'], 'source' => 'ai'];
    }
    return ['ok' => false, 'error' => 'Could not resolve a real area code for ' . $city . ', ' . $ss . ($ai['error'] ? ' (' . $ai['error'] . ')' : '')];
}

$action = (string) ($_POST['action'] ?? '');

if ($action === 'buy') {
    $accountId   = trim((string) ($_POST['account_id'] ?? ''));
    $city        = trim((string) ($_POST['city'] ?? ''));
    $ss          = strtoupper(trim((string) ($_POST['ss'] ?? '')));
    $override    = trim((string) ($_POST['area_code_override'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $routedTo    = trim((string) ($_POST['routed_to'] ?? ''));

    if ($accountId === '') {
        header('Location: ' . $back . '?msg=error:Account+ID+is+required'); exit;
    }
    $resolved = pluscities_ctm_resolve_area_code($city, $ss, $override);
    if (!$resolved['ok']) {
        header('Location: ' . $back . '?msg=error:' . urlencode($resolved['error'])); exit;
    }
    $areaCode = $resolved['area_code'];

    $pool = ctm_pool_numbers($accountId, $areaCode);
    if (!$pool['ok'] || !$pool['numbers']) {
        header('Location: ' . $back . '?msg=error:' . urlencode("No numbers available in area code {$areaCode}: " . ($pool['error'] ?? 'none found'))); exit;
    }
    $best = null;
    $bestScore = -1;
    foreach ($pool['numbers'] as $n) {
        $e164 = $n['phone_number'] ?? $n['number'] ?? '';
        $score = ctm_number_pattern_score($e164);
        if ($score > $bestScore) { $bestScore = $score; $best = $e164; }
    }
    if (!$best) {
        header('Location: ' . $back . '?msg=error:Could+not+pick+a+number+from+the+search+results'); exit;
    }

    $bought = ctm_buy_number($accountId, $best);
    if (!$bought['ok']) {
        header('Location: ' . $back . '?msg=error:' . urlencode('Purchase failed: ' . ($bought['error'] ?? 'unknown'))); exit;
    }
    $numberId = $bought['number']['id'];
    $phoneFormatted = $bought['number']['formatted'] ?? $bought['number']['phone_number'] ?? $best;

    // Labeling/routing don't block the row from being recorded — the number
    // is real and bought either way — but a failure is now surfaced in the
    // success message instead of silently swallowed, which is exactly what
    // let 2 of 3 real test purchases go unlabeled with zero visible error
    // 2026-12-23. One retry after a short pause on the label call
    // specifically — a newly-bought number occasionally isn't immediately
    // ready for a second API call against it yet.
    $warnings = [];
    if ($description !== '') {
        $labeled = ctm_set_number_name($accountId, $numberId, $description);
        if (!$labeled['ok']) {
            sleep(2);
            $labeled = ctm_set_number_name($accountId, $numberId, $description);
        }
        if (!$labeled['ok']) $warnings[] = 'labeling failed: ' . ($labeled['error'] ?? 'unknown');
    }
    $receivingId = '';
    $routedDisplay = '';
    if ($routedTo !== '') {
        $routed = ctm_set_routing_for_domain($accountId, $phoneFormatted, $routedTo, '');
        if ($routed['ok']) { $receivingId = $routed['receiving_id']; $routedDisplay = $routed['destination']; }
        else $warnings[] = 'routing failed: ' . ($routed['error'] ?? 'unknown');
    }

    $rows[] = [
        'id' => pluscities_ctm_next_id($rows),
        'account_id' => $accountId,
        'phone' => $phoneFormatted,
        'ctm_number_id' => $numberId,
        'description' => $description,
        'routed_to' => $routedDisplay,
        'receiving_id' => $receivingId,
        'created_at' => gmdate('c'),
    ];
    pluscities_ctm_numbers_save($rows);
    $msg = "Bought {$phoneFormatted} (area code {$areaCode}, {$resolved['source']})";
    if ($warnings) $msg .= ' — but ' . implode('; ', $warnings) . ' (number is real and recorded either way — retry from the list below)';
    header('Location: ' . $back . '?msg=' . ($warnings ? 'warning' : 'success') . ':' . urlencode($msg)); exit;
}

if ($action === 'register') {
    $accountId   = trim((string) ($_POST['account_id'] ?? ''));
    $phone       = trim((string) ($_POST['phone'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $routedTo    = trim((string) ($_POST['routed_to'] ?? ''));

    if ($accountId === '' || $phone === '') {
        header('Location: ' . $back . '?msg=error:Account+ID+and+phone+number+are+required'); exit;
    }
    $found = ctm_number_by_phone($accountId, $phone);
    if (!$found['ok']) {
        header('Location: ' . $back . '?msg=error:' . urlencode($found['error'])); exit;
    }
    $numberId = $found['number']['id'];
    $phoneFormatted = $found['number']['formatted'] ?? $phone;

    $warnings = [];
    if ($description !== '') {
        $labeled = ctm_set_number_name($accountId, $numberId, $description);
        if (!$labeled['ok']) {
            sleep(2);
            $labeled = ctm_set_number_name($accountId, $numberId, $description);
        }
        if (!$labeled['ok']) $warnings[] = 'labeling failed: ' . ($labeled['error'] ?? 'unknown');
    }
    $receivingId = '';
    $routedDisplay = '';
    if ($routedTo !== '') {
        $routed = ctm_set_routing_for_domain($accountId, $phoneFormatted, $routedTo, '');
        if ($routed['ok']) { $receivingId = $routed['receiving_id']; $routedDisplay = $routed['destination']; }
        else $warnings[] = 'routing failed: ' . ($routed['error'] ?? 'unknown');
    }

    $rows[] = [
        'id' => pluscities_ctm_next_id($rows),
        'account_id' => $accountId,
        'phone' => $phoneFormatted,
        'ctm_number_id' => $numberId,
        'description' => $description,
        'routed_to' => $routedDisplay,
        'receiving_id' => $receivingId,
        'created_at' => gmdate('c'),
    ];
    pluscities_ctm_numbers_save($rows);
    $msg = 'Registered ' . $phoneFormatted;
    if ($warnings) $msg .= ' — but ' . implode('; ', $warnings) . ' (retry from the list below)';
    header('Location: ' . $back . '?msg=' . ($warnings ? 'warning' : 'success') . ':' . urlencode($msg)); exit;
}

// Everything below acts on a checked set of rows (ids[]) — same
// checkbox-then-apply shape as the batch target-list editor's own CTM
// buttons, rather than a separate inline form per row.
$do  = (string) ($_POST['do'] ?? '');
$ids = array_map('intval', (array) ($_POST['ids'] ?? []));

if ($do !== '') {
    if (!$ids) { header('Location: ' . $back . '?msg=error:No+rows+checked'); exit; }

    if ($do === 'set_routing') {
        $newDest = trim((string) ($_POST['new_routed_to'] ?? ''));
        if ($newDest === '') { header('Location: ' . $back . '?msg=error:A+destination+number+is+required'); exit; }
        $ok = 0; $fail = 0;
        foreach ($rows as &$r) {
            if (!in_array((int) $r['id'], $ids, true)) continue;
            $routed = ctm_set_routing_for_domain($r['account_id'], $r['phone'], $newDest, $r['receiving_id'] ?? '');
            if ($routed['ok']) { $r['routed_to'] = $routed['destination']; $r['receiving_id'] = $routed['receiving_id']; $ok++; }
            else $fail++;
        }
        unset($r);
        pluscities_ctm_numbers_save($rows);
        header('Location: ' . $back . '?msg=' . ($fail ? 'warning' : 'success') . ':' . urlencode("Routed {$ok}" . ($fail ? ", {$fail} failed" : ''))); exit;
    }

    if ($do === 'set_description') {
        $newDesc = trim((string) ($_POST['new_description'] ?? ''));
        if ($newDesc === '') { header('Location: ' . $back . '?msg=error:A+description+is+required'); exit; }
        $ok = 0; $fail = 0;
        foreach ($rows as &$r) {
            if (!in_array((int) $r['id'], $ids, true)) continue;
            $labeled = ctm_set_number_name($r['account_id'], $r['ctm_number_id'], $newDesc);
            $r['description'] = $newDesc; // local list always reflects intent, even if CTM's own label call failed
            $labeled['ok'] ? $ok++ : $fail++;
        }
        unset($r);
        pluscities_ctm_numbers_save($rows);
        header('Location: ' . $back . '?msg=' . ($fail ? 'warning' : 'success') . ':' . urlencode("Updated {$ok}" . ($fail ? ", {$fail} CTM label calls failed (local list still updated)" : ''))); exit;
    }

    if ($do === 'remove') {
        $rows = array_values(array_filter($rows, fn($r) => !in_array((int) $r['id'], $ids, true)));
        pluscities_ctm_numbers_save($rows);
        header('Location: ' . $back . '?msg=success:' . urlencode(count($ids) . ' removed from this list (CTM numbers untouched)')); exit;
    }

    if ($do === 'release') {
        $ok = 0; $fail = 0;
        $remaining = [];
        foreach ($rows as $r) {
            if (!in_array((int) $r['id'], $ids, true)) { $remaining[] = $r; continue; }
            $released = ctm_release_number($r['account_id'], $r['ctm_number_id']);
            if ($released['ok']) { $ok++; } else { $fail++; $remaining[] = $r; } // keep the row if release genuinely failed
        }
        pluscities_ctm_numbers_save($remaining);
        header('Location: ' . $back . '?msg=' . ($fail ? 'warning' : 'success') . ':' . urlencode("Released {$ok}" . ($fail ? ", {$fail} failed and were kept in the list" : ''))); exit;
    }
}

header('Location: ' . $back . '?msg=error:Unknown+action'); exit;
