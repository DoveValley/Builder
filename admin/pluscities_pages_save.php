<?php
/**
 * admin/pluscities_pages_save.php — bulk action handler for
 * admin/pluscities_pages.php. Each selected page gets the same lifecycle
 * function (includes/pluscities_lifecycle.php) a single-page action would
 * use — bulk is just "loop and call the same verb," per spec Section 11's
 * "bulk actions use the same checkbox-row pattern throughout."
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_pages.php'); exit; }

// Carries the list's own client_id/city/service scope back through every
// redirect below — previously every bulk action (even just a single-client
// "Approve selected") bounced you to the unfiltered, every-client pages
// list, since the bulk form posted none of this and the redirect never
// included it. Built from whatever was actually on the hidden fields the
// form just submitted, not re-derived, so it reflects exactly what the
// user was looking at when they clicked the button.
$backParams = array_filter([
    'client_id' => trim((string) ($_POST['client_id'] ?? '')),
    'city'      => trim((string) ($_POST['city'] ?? '')),
    'service'   => trim((string) ($_POST['service'] ?? '')),
]);
$redirectTo = function (string $msg) use ($backParams): string {
    return 'pluscities_pages.php?' . http_build_query($backParams + ['msg' => $msg]);
};

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: ' . $redirectTo('error:Invalid request token')); exit;
}

$pageIds = $_POST['page_ids'] ?? [];
$action  = $_POST['action'] ?? '';
$actor   = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
// Bypasses pluscities_regenerate_block()'s own input-hash cache — real
// escape hatch for "nothing in the real data changed but I want a fresh
// attempt anyway" (a weak rewrite, or a reworded prompt that the cache
// deliberately doesn't auto-invalidate on its own). Added 2026-12-23
// alongside that cache, same day — Scott's own call that a cache with no
// override would be a real workflow gap.
$forceRegen = !empty($_POST['force_regen']);

// Remove city — city-scoped (city_ids[], like the Research form this button
// sits next to), not page-scoped, so it's handled standalone here rather
// than falling into the page_ids[] loop below. See pluscities_remove_
// target_city()'s own doc comment for why this exists: a city could be
// auto-ADDED to target_cities (Add Page) but nothing could ever remove one.
if ($action === 'remove_city') {
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    if (!$clientId || !pluscities_actor_can_access_client($clientId)) {
        header('Location: ' . $redirectTo('error:Client not found')); exit;
    }
    $cityIds = $_POST['city_ids'] ?? [];
    if (!$cityIds) {
        header('Location: ' . $redirectTo('error:No cities selected')); exit;
    }
    $removed = 0;
    $totalUnpublished = 0;
    $cityFailMsgs = [];
    foreach ($cityIds as $cityId) {
        $r = pluscities_remove_target_city($clientId, (string) $cityId, $actor, lpc_current_actor_role());
        if ($r['ok']) { $removed++; $totalUnpublished += $r['unpublished']; }
        else $cityFailMsgs[] = "$cityId: {$r['msg']}";
    }
    $msg = $removed
        ? 'success:Removed ' . $removed . ' cit' . ($removed === 1 ? 'y' : 'ies') . ', unpublished ' . $totalUnpublished . ' live page(s)'
            . ($cityFailMsgs ? ' — ' . implode('; ', $cityFailMsgs) : '')
        : 'error:' . implode('; ', $cityFailMsgs ?: ['Nothing removed']);
    header('Location: ' . $redirectTo($msg)); exit;
}

// Add to service area — the one-click fix for a page blocked on
// service_radius because its city was never added to target_cities at all
// (found live 2026-12-29, dsi-professional-restoration/florence-co). Single
// city, triggered from that one blocked row rather than the city checkboxes,
// since this is "fix this specific page's problem," not a city-wide sweep.
if ($action === 'add_service_area') {
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $cityId = trim((string) ($_POST['city_id'] ?? ''));
    if (!$clientId || !pluscities_actor_can_access_client($clientId) || !$cityId) {
        header('Location: ' . $redirectTo('error:Client or city not found')); exit;
    }
    $r = pluscities_add_target_city($clientId, $cityId, $actor, lpc_current_actor_role());
    header('Location: ' . $redirectTo($r['ok'] ? 'success:Added ' . $cityId . ' to the service area' : 'error:' . $r['msg'])); exit;
}

// Fleet-wide actions (2026-12-23, the Pages screen's client-grouped
// redesign) — act on every page this actor can see under the CURRENT city/
// service/client_id filter, not on submitted checkboxes at all. Reuses the
// exact same scoping+filter functions the list page itself uses to decide
// what to show, so "which pages does this sweep touch" can never drift from
// "which pages does the list display" — and derives the id list fresh at
// submit time, so it acts on the real current state, not a page load that
// might be stale by now. Once derived, folds straight into the same
// per-page loop below as a plain 'validate'/'regenerate_unlocked' run.
if ($action === 'validate_all' || $action === 'regenerate_unlocked_all') {
    $rows = pluscities_pages_rows_filter(
        pluscities_pages_rows_for_actor(trim((string) ($_POST['client_id'] ?? ''))),
        trim((string) ($_POST['city'] ?? '')), trim((string) ($_POST['service'] ?? ''))
    );
    $pageIds = array_column(array_column($rows, 'page'), 'page_id');
    $action = $action === 'validate_all' ? 'validate' : 'regenerate_unlocked';
}

if (!$pageIds) {
    header('Location: ' . $redirectTo('error:No pages selected')); exit;
}

$db = pluscities_db();

// validate/regenerate_unlocked detach into a background job instead of
// running inline — added 2026-12-23 after a real production incident: this
// loop used to run synchronously inside the web request, and for a client
// with enough unlocked/un-cached blocks it ran long enough for Cloudflare to
// time out (524). Apache then saw the client connection drop and killed the
// PHP process mid-batch, silently leaving the rest of the pages untouched
// with no record anywhere of what had run. See includes/pluscities_bulk_
// action_cli.php's own doc comment for the full incident.
//
// Scoped to a SINGLE client (one background-job directory per client, same
// as every other detached job here) — first resolve which client(s) the
// authorized subset of $pageIds actually belongs to. The checkbox form and
// the filtered "all" action are both normally single-client already (the
// checkbox table only ever renders one expanded client's own pages; the
// "all filtered" button carries whatever client_id filter was active); only
// a genuinely unfiltered, cross-client fleet sweep can still span more than
// one, and that rare case intentionally falls through to the old
// synchronous loop below rather than invent a multi-job tracking screen for
// a case this action was never really meant for.
if ($action === 'validate' || $action === 'regenerate_unlocked') {
    $authorizedIds = [];
    $clientIdsSeen = [];
    $clientLookup = $db->prepare('SELECT client_id FROM pages WHERE page_id = ?');
    foreach ($pageIds as $pageId) {
        $pageId = (string) $pageId;
        $clientLookup->execute([$pageId]);
        $cid = $clientLookup->fetchColumn();
        if (!$cid || !pluscities_actor_can_access_client($cid)) continue;
        $authorizedIds[] = $pageId;
        $clientIdsSeen[$cid] = true;
    }
    if (!$authorizedIds) {
        header('Location: ' . $redirectTo('error:No pages selected')); exit;
    }
    if (count($clientIdsSeen) === 1) {
        $launch = pluscities_bulk_action_launch(array_key_first($clientIdsSeen), $authorizedIds, $action, $forceRegen, $actor);
        $progressParams = $backParams + [
            'type'   => 'bulk_action',
            'run_id' => $launch['run_id'],
            'msg'    => ($launch['started'] ? 'success:' : 'warning:')
                . ($launch['msg'] ?: ucfirst($action === 'validate' ? 'validating' : 'regenerating') . ' ' . count($authorizedIds) . ' page(s) in the background…'),
        ];
        header('Location: pluscities_job_progress.php?' . http_build_query($progressParams)); exit;
    }
    // Multi-client fleet sweep — falls through to the synchronous loop below
    // unchanged, scoped to $authorizedIds (already access-checked) instead
    // of re-deriving/re-checking $pageIds a second time down there.
    $pageIds = $authorizedIds;
}

$okCount = 0;
$failMsgs = [];

foreach ($pageIds as $pageId) {
    $pageId = (string) $pageId;
    $st = $db->prepare('SELECT client_id FROM pages WHERE page_id = ?');
    $st->execute([$pageId]);
    $clientId = $st->fetchColumn();
    // Same authorization check as pluscities_page_save.php — agency scope
    // AND, for an Agency Editor, their own assigned-clients restriction, not
    // just agency-level scope. A page outside either silently doesn't
    // participate in the bulk action, same as it wouldn't appear as a row.
    if (!$clientId || !pluscities_actor_can_access_client($clientId)) continue;

    if ($action === 'validate') {
        // Always "succeeds" (ran), same as the single-page Validate button —
        // a failing check isn't an error in the ACTION, it's the real
        // content state the dots show afterward. Only ever reached here for
        // the rare multi-client fleet sweep — the common single-client case
        // detaches into a background job above and never falls through.
        pluscities_run_validator($pageId);
        $okCount++;
    } elseif ($action === 'approve') {
        // Was missing the actor's role, fixed 2026-11-24 — meant bulk
        // approve silently skipped the "Agency Editor needs an Agency Admin"
        // gate that the single-page Approve button already respects.
        $r = pluscities_approve_page($pageId, $actor, lpc_current_actor_role());
        if ($r['ok']) $okCount++; else $failMsgs[] = "$pageId: {$r['msg']}";
    } elseif ($action === 'publish') {
        $r = pluscities_publish_page($pageId, $actor, lpc_current_actor_role());
        if ($r['ok']) $okCount++; else $failMsgs[] = "$pageId: {$r['msg']}";
    } elseif ($action === 'unpublish') {
        $ok = pluscities_unpublish_page($pageId, $actor);
        if ($ok) $okCount++; else $failMsgs[] = "$pageId: not found";
    } elseif ($action === 'delete') {
        // Permanent — gated to super_admin/agency_admin here (an Agency
        // Editor can unpublish but not permanently delete), and the page
        // itself only submits this action after the type-to-confirm input
        // matched, so a stray click can't trigger it either.
        if (!in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)) {
            $failMsgs[] = "$pageId: only an Agency Admin or Platform Admin can delete pages";
            continue;
        }
        $ok = pluscities_delete_page($pageId, $actor);
        if ($ok) $okCount++; else $failMsgs[] = "$pageId: not found";
    } elseif ($action === 'regenerate_unlocked') {
        $blocksStmt = $db->prepare('SELECT id FROM blocks WHERE page_id = ? AND locked = 0');
        $blocksStmt->execute([$pageId]);
        $anyFail = false;
        foreach ($blocksStmt->fetchAll(PDO::FETCH_COLUMN) as $blockId) {
            $r = pluscities_regenerate_block((int) $blockId, $actor, $forceRegen);
            if (!$r['ok']) { $anyFail = true; $failMsgs[] = "$pageId block $blockId: {$r['msg']}"; }
        }
        if (!$anyFail) $okCount++;
    } elseif ($action === 'lock' || $action === 'unlock') {
        // Bulk version of admin/pluscities_page.php's existing single-page
        // Lock All/Unlock All — same per-block pluscities_set_block_lock()
        // call, just looped over every selected page's blocks instead of one
        // page's. Added 2026-12-29, Scott: working through a 133-page client
        // row by row on the single-page editor was the actual bottleneck.
        $lock = $action === 'lock';
        $blocksStmt = $db->prepare('SELECT id FROM blocks WHERE page_id = ?');
        $blocksStmt->execute([$pageId]);
        foreach ($blocksStmt->fetchAll(PDO::FETCH_COLUMN) as $blockId) {
            pluscities_set_block_lock((int) $blockId, $lock, $actor);
        }
        $okCount++;
    }
}

$msg = $okCount . ' page(s) updated.';
if ($failMsgs) {
    $shown = array_slice($failMsgs, 0, 3);
    $remaining = count($failMsgs) - count($shown);
    $msg .= ' Issues: ' . implode('; ', $shown) . ($remaining > 0 ? ' (+' . $remaining . ' more)' : '');
}
// Re-checking the acted-on rows after reload is handled client-side via
// sessionStorage (admin/pluscities_pages.php's submit handler), NOT a
// 'selected' redirect param — found live 2026-12-29: a real 66-page Publish
// produced a URL long enough to hit Apache's "414 Request-URI Too Long"
// (page_ids are long strings; 60+ of them in a query string blows past the
// ~8KB request-line limit). sessionStorage has no such ceiling and needs no
// server round-trip for this at all.
header('Location: ' . $redirectTo(($failMsgs ? 'warning:' : 'success:') . $msg));
