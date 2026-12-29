<?php
/**
 * admin/pluscities_pages.php — the real table-of-pages UI from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 11: one row per page, checkbox
 * bulk-select, and a stage-dot matrix (Researched/Written/Validated/
 * Approved/Published/Live) instead of one collapsed status — modeled
 * directly on the fleet's own Go-Live grid (admin/rollout.php).
 *
 * Validated is the one dot with real sub-detail (up to 12 checks behind it,
 * spec Section 7) — clicking it expands a popover with the per-check
 * breakdown, same behavior Section 11 already specifies. The rest are plain
 * dots, nothing to click through.
 *
 * Client-grouped, 2026-12-23 — previously one flat table of every accessible
 * page across every client, grouped only by city. An agency's real mental
 * model is "how are MY CLIENTS doing", not the city-level grouping that only
 * matters for PlusCities' own shared-research mechanic — so each client now
 * collapses to one summary line (traffic-light dot + live/pending/failing
 * counts), sorted red-then-yellow-then-green so whatever needs attention is
 * always at the top regardless of client name. Every client starts
 * collapsed, including a failing one — a click always opens it, no
 * surprise pre-expanded sections on page load.
 * City/Service filtering and the per-city Research action are unchanged in
 * behavior, just now living inside each client's own expanded section.
 * Deliberately NOT a toggle between city/client views — one good default,
 * not two to keep in sync.
 *
 * Bulk actions that are a judgment call about ONE client's content (Approve/
 * Publish/Unpublish/Delete) stay scoped to that client's own expanded
 * section — cross-client selection for these never made sense anyway, they
 * were always really "is this client's page ready," not a fleet concept.
 * Validate and Regenerate-unlocked-blocks are different — genuine fleet-wide
 * maintenance sweeps (e.g. "did a platform-wide content-template change
 * break anything, anywhere") — so those get their own top-level action that
 * acts on every currently-visible page with no checkboxes needed at all.
 *
 * Row click drills into admin/pluscities_page.php's block-level detail view.
 * Gated the same as that screen: any authenticated actor except end_client,
 * since Agency Admin/Editor both need to work this screen day to day.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}

// Optional single-client view, reached via the per-client sub-tab bar
// (pluscities_client_subtabs() in lpc_admin_layout.php) — narrows the SQL
// query itself, not just what's displayed, same principle agency-level
// scoping already uses. Absent entirely, behaves exactly as before (every
// page across every accessible client, grouped by client below).
$clientIdFilter = trim((string) ($_GET['client_id'] ?? ''));
$filterClient = null;
if ($clientIdFilter !== '') {
    $c = pluscities_client_load($clientIdFilter);
    if ($c && pluscities_actor_can_access_client($clientIdFilter)) $filterClient = $c;
}

// Unfiltered-by-city/service (pluscities_pages_rows_for_actor() itself
// already scopes to this actor's accessible clients, optionally narrowed to
// $clientIdFilter) — kept around so the City/Service dropdowns below always
// offer every option actually present, not just what survives the current
// filter.
$allRows = pluscities_pages_rows_for_actor($clientIdFilter);

$cityOptions = [];
$serviceOptions = [];
foreach ($allRows as $r) {
    $cityOptions[$r['page']['city_id']] = true;
    $serviceOptions[$r['page']['service_key']] = true;
}
ksort($cityOptions);
ksort($serviceOptions);

$filterCity = trim((string) ($_GET['city'] ?? ''));
$filterService = trim((string) ($_GET['service'] ?? ''));
$rows = pluscities_pages_rows_filter($allRows, $filterCity, $filterService);

$fleetSummary = pluscities_pages_summarize($rows);

// Page ids whose live content cites a now-stale/expired fact — a one-time
// lookup set, not recomputed per row. Scoped to this actor's own accessible
// clients already, same as everything else on this screen.
$pcAtRiskPageIds = [];
foreach (pluscities_fact_cards_at_risk() as $atRisk) {
    foreach ($atRisk['live_pages'] as $lp) $pcAtRiskPageIds[$lp['page_id']] = $atRisk['reason'];
}

// Grouped by client, each with its own traffic-light summary — sorted red
// (failing) first, then yellow (pending), then green (all live), and
// alphabetically by business name within each group, so whatever needs
// attention is always at the top regardless of client name.
$rowsByClient = [];
foreach ($rows as $r) $rowsByClient[$r['page']['client_id']][] = $r;
$clientList = [];
foreach ($rowsByClient as $cid => $clientRows) {
    // Oldest-stuck-first within each client — the page that's been silently
    // sitting longest is the one costing the most lost indexing time, so it
    // should be the first thing seen on open, not buried alphabetically by
    // city. Rows with no age (never generated a revision) sort last, not
    // first — a null isn't "oldest."
    usort($clientRows, fn($a, $b) => ($b['age_days'] ?? -1) <=> ($a['age_days'] ?? -1));
    $byCity = [];
    foreach ($clientRows as $r) $byCity[$r['page']['city_id']][] = $r;
    ksort($byCity);
    $clientList[] = [
        'client_id' => $cid,
        'business_name' => $clientRows[0]['client']['identity']['business_name'] ?? $cid,
        'summary' => pluscities_pages_summarize($clientRows),
        'breakdown' => pluscities_pages_status_breakdown($clientRows),
        'rows_by_city' => $byCity,
    ];
}
$pcStatusOrder = ['red' => 0, 'yellow' => 1, 'green' => 2];
usort($clientList, function ($a, $b) use ($pcStatusOrder) {
    $sa = $pcStatusOrder[$a['summary']['status']];
    $sb = $pcStatusOrder[$b['summary']['status']];
    if ($sa !== $sb) return $sa <=> $sb;
    return strcasecmp($a['business_name'], $b['business_name']);
});
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $filterClient ? h('Pages — ' . ($filterClient['identity']['business_name'] ?? $clientIdFilter)) : 'PlusCities Pages — PlusCities' ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open($filterClient ? 'pluscities_clients' : 'pluscities_pages', $filterClient ? 'Pages' : 'PlusCities Pages');
?>
<style>
.pc-pages-table{width:100%;border-collapse:collapse;background:#fff;}
.pc-pages-table th{text-align:center;font-size:.68rem;text-transform:uppercase;letter-spacing:.03em;color:var(--pc-muted,#52607a);padding:10px 8px;background:var(--pc-mist,#f4f7fb);border-bottom:1px solid var(--pc-line,#e2e8f2);}
.pc-pages-table th.pc-th-left{text-align:left;}
.pc-col-summary-row td{text-align:center;padding:5px 8px;background:#fff;border-bottom:2px solid var(--pc-line,#e2e8f2);font-size:.82rem;}
.pc-pages-table td{padding:10px 8px;border-bottom:1px solid var(--pc-mist,#f4f7fb);font-size:.85rem;text-align:center;vertical-align:middle;}
.pc-pages-table td.pc-td-left{text-align:left;}
.pc-pages-table tr:last-child td{border-bottom:none;}
.pc-pages-table tr:hover td{background:var(--pc-mist,#f4f7fb);}
.pc-city-group-row td{background:var(--pc-mist,#f4f7fb);border-bottom:1px solid var(--pc-line,#e2e8f2);}
.pc-city-group-row:hover td{background:var(--pc-mist,#f4f7fb);}
.pc-dot{display:inline-block;width:12px;height:12px;border-radius:50%;background:#d1d5db;}
.pc-dot.on{background:#15803d;}
.pc-dot.fail{background:#dc2626;cursor:pointer;}
.pc-dot.pending{background:#d97706;}
.pc-dot.info{background:#1d4ed8;cursor:pointer;}
.pc-dot-btn{background:none;border:none;padding:4px;cursor:pointer;}
.pc-page-link{font-weight:700;color:var(--pc-ink,#1c2b45);text-decoration:none;}
.pc-page-link:hover{text-decoration:underline;}
.pc-unpublished-pill{display:inline-block;margin-left:8px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;padding:2px 8px;border-radius:10px;background:#fee2e2;color:#991b1b;}
.pc-pending-pill{display:inline-block;margin-left:8px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;padding:2px 8px;border-radius:10px;background:#fef3c7;color:#92400e;}
.pc-status-pill{display:inline-block;font-size:.7rem;font-weight:700;padding:2px 9px;border-radius:10px;cursor:default;}
.pc-status-pill-red{background:#fee2e2;color:#991b1b;}
.pc-status-pill-amber{background:#fef3c7;color:#92400e;}
.pc-status-pill-gray{background:#eef1f6;color:#52607a;}
.pc-stale-pill{display:inline-block;margin-left:8px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;padding:2px 8px;border-radius:10px;background:#fde68a;color:#78350f;}
.pc-lock-dot{display:inline-block;width:13px;height:13px;border-radius:50%;border:1.5px solid #1e293b;background:#fff;box-sizing:border-box;}
.pc-lock-dot.partial{background:linear-gradient(90deg,#1e293b 50%,#fff 50%);}
.pc-lock-dot.full{background:#1e293b;}
.pc-date-code{display:block;font-size:.62rem;color:var(--pc-muted,#52607a);white-space:nowrap;}
.pc-action-line{display:inline-block;margin-top:3px;font-size:.72rem;color:var(--pc-ink,#1c2b45);max-width:380px;}
.pc-legend{display:flex;flex-wrap:wrap;gap:18px;align-items:center;font-size:.78rem;color:var(--pc-muted,#52607a);margin:4px 0 14px;padding:8px 12px;background:var(--pc-mist,#f4f7fb);border-radius:8px;}
.pc-legend span{display:inline-flex;align-items:center;gap:6px;}
.pc-popover{display:none;position:absolute;z-index:50;background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:10px;box-shadow:0 8px 24px rgba(11,27,51,.15);padding:12px 14px;min-width:280px;text-align:left;font-size:.8rem;}
.pc-popover.open{display:block;}
.pc-popover .pc-check-row{display:flex;gap:6px;padding:3px 0;}
.pc-bulk-bar{display:flex;gap:8px;align-items:center;margin-bottom:12px;flex-wrap:wrap;}
.pc-fleet-summary{font-size:.86rem;color:var(--pc-ink,#1c2b45);margin-bottom:10px;}
.pc-fleet-summary strong{font-weight:700;}
.pc-status-dot{display:inline-block;width:11px;height:11px;border-radius:50%;flex-shrink:0;}
.pc-status-dot.red{background:#dc2626;}
.pc-status-dot.yellow{background:#d97706;}
.pc-status-dot.green{background:#15803d;}
.pc-client-summary{display:flex;align-items:center;gap:10px;cursor:pointer;list-style:none;padding:4px 0;}
.pc-client-summary::-webkit-details-marker{display:none;}
.pc-client-summary-name{font-weight:700;color:var(--pc-ink,#1c2b45);font-size:.92rem;}
.pc-client-summary-counts{color:var(--pc-muted,#52607a);font-size:.82rem;}
.pc-client-details{border:1px solid var(--pc-line,#e2e8f2);border-radius:14px;padding:14px 18px;margin-bottom:12px;background:#fff;}
.pc-client-details[open]{padding-bottom:18px;}
.pc-client-body{margin-top:12px;}
.pc-client-view-link{font-size:.78rem;color:var(--pc-muted,#52607a);text-decoration:none;margin-left:auto;}
.pc-client-view-link:hover{text-decoration:underline;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if ($filterClient): pluscities_client_subtabs($clientIdFilter, 'pages'); endif; ?>

<?php
// Plugin download — per-agency branded copy (spec Section 14: the client's
// own WP admin must show the agency's name, never "PlusCities"). Agency
// Admin/Editor see their own agency's download; Platform Owner can fetch any
// agency's via ?agency_id= on the download endpoint directly for now — a
// per-agency picker here is a reasonable later addition, not blocking.
$downloadAgencyId = in_array(lpc_current_actor_role(), ['agency_admin', 'agency_editor'], true) ? lpc_current_actor_agency_id() : null;
if ($downloadAgencyId): ?>
    <p style="margin:0 0 14px;"><a class="btn-sm-outline" href="pluscities_plugin_download.php?agency_id=<?= h($downloadAgencyId) ?>">Download Delivery Plugin</a></p>
<?php endif; ?>

<?php if (!$cityOptions): ?>
    <div class="lpc-empty"><h2>No pages yet</h2><p>Pages appear here once a client has cities and services added.</p></div>
<?php else: ?>

<p class="pc-fleet-summary">
    <strong><?= count($clientList) ?></strong> client<?= count($clientList) === 1 ? '' : 's' ?> ·
    <strong><?= $fleetSummary['total'] ?></strong> page<?= $fleetSummary['total'] === 1 ? '' : 's' ?>:
    <?= $fleetSummary['live'] ?> live
    <?php if ($fleetSummary['pending']): ?>· <?= $fleetSummary['pending'] ?> pending<?php endif; ?>
    <?php if ($fleetSummary['failing']): ?>· <span style="color:#991b1b;font-weight:700;"><?= $fleetSummary['failing'] ?> failing</span><?php endif; ?>
</p>

<p class="pc-legend">
    <span><span class="pc-status-dot red"></span> Red — broken, needs real work (not a click)</span>
    <span><span class="pc-status-dot yellow"></span> Amber — your turn, one click away (approve/publish/regenerate)</span>
    <span><span class="pc-dot" style="width:11px;height:11px;"></span> Gray — not started yet, nothing wrong</span>
    <span><span class="pc-status-dot green"></span> Green — done</span>
    <span><span style="display:inline-block;width:11px;height:11px;border-radius:50%;background:#1d4ed8;"></span> Blue (client summary line only) — FYI only, nothing to fix</span>
</p>

<form method="post" action="pluscities_pages_save.php" id="pc-fleet-form" class="pc-bulk-bar">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="client_id" value="<?= h($clientIdFilter) ?>">
    <input type="hidden" name="city" value="<?= h($filterCity) ?>">
    <input type="hidden" name="service" value="<?= h($filterService) ?>">
    <strong style="font-size:.82rem;">Everything shown below (<?= $fleetSummary['total'] ?> page<?= $fleetSummary['total'] === 1 ? '' : 's' ?>):</strong>
    <button type="submit" name="action" value="validate_all" class="btn-sm-outline">Validate all</button>
    <button type="submit" name="action" value="regenerate_unlocked_all" class="btn-sm-outline" id="pc-regen-all-btn">Regenerate unlocked (all filtered pages)</button>
    <label style="font-size:.78rem;color:var(--pc-muted,#52607a);display:flex;align-items:center;gap:4px;" title="Regenerate every block even if its research/client facts haven't changed — otherwise unchanged blocks are skipped automatically">
        <input type="checkbox" name="force_regen" id="pc-fleet-force-regen" value="1"> Force (ignore cache)
    </label>
</form>
<p style="color:var(--pc-muted,#52607a);font-size:.76rem;margin:0 0 14px;">
    These two run across every page currently visible below, regardless of which clients are expanded — the right way
    to sweep the fleet after a platform-wide content change, not a per-client action.
</p>

<?php if (!$rows): ?>
    <div class="lpc-empty"><h2>No pages match this filter</h2><p><a href="pluscities_pages.php<?= $clientIdFilter !== '' ? '?client_id=' . h($clientIdFilter) : '' ?>">Clear the filter</a> to see all pages.</p></div>
<?php else: ?>

<?php
// Topic labels are purely presentation — the real list a submission is
// validated against is PLUSCITIES_TOPIC_EXPIRY_MONTHS itself (includes/
// pluscities_research.php), read directly rather than kept as a second,
// driftable copy. A topic with no label below still renders fine via its
// raw key, it just won't look as polished.
$pcResearchTopicLabels = [
    'permits' => 'Permits', 'hoa' => 'HOA rules', 'seasons' => 'Seasonal guide',
    'hazards' => 'Local hazards', 'neighborhoods' => 'Neighborhoods', 'utilities' => 'Utilities',
    'civic' => 'Civic', 'climate_data' => 'Climate data', 'authority' => 'Cited expert guidance',
    'problems' => 'Common problems', 'cost-drivers' => 'Cost factors', 'options' => 'Repair vs. replace',
    'maintenance' => 'Maintenance tips', 'urgent-steps' => 'Before the tech arrives', 'niche-table' => 'Niche reference table',
];
foreach (array_keys(PLUSCITIES_TOPIC_EXPIRY_MONTHS) as $pcTopicKey) {
    if (!isset($pcResearchTopicLabels[$pcTopicKey])) $pcResearchTopicLabels[$pcTopicKey] = ucfirst(str_replace(['-', '_'], ' ', $pcTopicKey));
}
?>

<form method="get" action="pluscities_pages.php" class="pc-bulk-bar" style="margin-bottom:16px;">
    <input type="hidden" name="client_id" value="<?= h($clientIdFilter) ?>">
    <label style="font-size:.8rem;">City
        <select name="city" onchange="this.form.submit()">
            <option value="">All cities</option>
            <?php foreach (array_keys($cityOptions) as $cid): ?>
                <option value="<?= h($cid) ?>" <?= $filterCity === $cid ? 'selected' : '' ?>><?= h($cid) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label style="font-size:.8rem;">Service
        <select name="service" onchange="this.form.submit()">
            <option value="">All services</option>
            <?php foreach (array_keys($serviceOptions) as $svc): ?>
                <option value="<?= h($svc) ?>" <?= $filterService === $svc ? 'selected' : '' ?>><?= h($svc) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php if ($filterCity !== '' || $filterService !== ''): ?>
        <a href="pluscities_pages.php<?= $clientIdFilter !== '' ? '?client_id=' . h($clientIdFilter) : '' ?>" style="font-size:.8rem;">Clear filter</a>
    <?php endif; ?>
</form>

<?php $i = 0; foreach ($clientList as $entry): $cid = $entry['client_id']; $s = $entry['summary']; $activeJobs = pluscities_active_jobs_for_client($cid); ?>
<details class="pc-client-details" data-client-id="<?= h($cid) ?>" <?= ($clientIdFilter !== '' && $clientIdFilter === $cid) ? 'open' : '' ?>>
    <summary class="pc-client-summary">
        <span class="pc-status-dot <?= $s['status'] ?>"></span>
        <span class="pc-client-summary-name"><?= h($entry['business_name']) ?></span>
        <span class="pc-client-summary-counts">
            <?= $s['total'] ?> page<?= $s['total'] === 1 ? '' : 's' ?>: <?= $s['live'] ?> live
            <?php foreach ($entry['breakdown'] as $b): ?>
                <?php
                $bColor = ['red' => '#991b1b', 'amber' => '#92400e', 'gray' => '#52607a', 'info' => '#1d4ed8'][$b['severity']] ?? '#52607a';
                // 'info' (optional, nothing actually wrong) deliberately NOT
                // bold — bold is reserved for the real-problem/next-step
                // entries so it stays the visual priority at a glance.
                $bWeight = $b['severity'] === 'info' ? '400' : '700';
                ?>
                · <span style="color:<?= $bColor ?>;font-weight:<?= $bWeight ?>;"><?= (int) $b['count'] ?> <?= h(lcfirst($b['label'])) ?></span>
            <?php endforeach; ?>
            <?php $pcAiCost = pluscities_client_ai_cost_total($cid); ?>
            <?php if ($pcAiCost['count'] > 0): ?>
                · <span style="color:var(--pc-muted,#52607a);" title="Real logged AI spend since 2026-12-29, when cost tracking started — not this client's full lifetime cost">$<?= number_format($pcAiCost['cost'], 2) ?> in AI costs (<?= $pcAiCost['count'] ?> calls)</span>
            <?php endif; ?>
        </span>
        <?= pluscities_render_active_jobs_html($activeJobs) ?>
        <a class="pc-client-view-link" href="pluscities_client_overview.php?client_id=<?= h($cid) ?>">View client &rarr;</a>
    </summary>
    <div class="pc-client-body">
    <!-- Two sibling forms (HTML forbids nesting) — the table below belongs to
         NEITHER of them in the DOM; every checkbox inside it associates with the
         right one via its own form="..." attribute (HTML5). -->
    <form method="post" action="pluscities_pages_save.php" id="pc-pages-form-<?= h($cid) ?>" class="pc-pages-form">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="client_id" value="<?= h($cid) ?>">
    <input type="hidden" name="city" value="<?= h($filterCity) ?>">
    <input type="hidden" name="service" value="<?= h($filterService) ?>">
    <div class="pc-bulk-bar">
        <strong style="font-size:.82rem;">Pages:</strong>
        <span class="pc-pages-selected-count" style="font-size:.8rem;color:var(--pc-muted,#52607a);"><span class="pc-pages-selected-n">0</span> selected</span>
        <button type="submit" name="action" value="validate" class="btn-sm-outline pc-pages-action-btn">Validate selected</button>
        <button type="submit" name="action" value="approve" class="btn-sm-outline pc-pages-action-btn">Approve selected</button>
        <button type="submit" name="action" value="publish" class="btn-open pc-pages-action-btn">Publish selected</button>
        <button type="submit" name="action" value="unpublish" class="btn-sm-danger pc-pages-action-btn pc-unpublish-btn">Unpublish selected</button>
        <button type="submit" name="action" value="regenerate_unlocked" class="btn-sm-outline pc-pages-action-btn">Regenerate unlocked (selected pages)</button>
        <label style="font-size:.78rem;color:var(--pc-muted,#52607a);display:flex;align-items:center;gap:4px;" title="Regenerate every selected block even if its research/client facts haven't changed — otherwise unchanged blocks are skipped automatically">
            <input type="checkbox" name="force_regen" value="1"> Force
        </label>
        <button type="submit" name="action" value="lock" class="btn-sm-outline pc-pages-action-btn" title="Lock every block on each selected page — locked blocks are skipped by Regenerate and future batch rewrites">Lock selected</button>
        <button type="submit" name="action" value="unlock" class="btn-sm-outline pc-pages-action-btn" title="Unlock every block on each selected page">Unlock selected</button>
        <span class="pc-pages-disabled-hint" style="display:none;font-size:.78rem;color:#991b1b;">Uncheck the city checkbox(es) below first — Pages and Cities selections can't be used at the same time.</span>
        <?php if (in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)): ?>
            <button type="button" class="btn-sm-danger pc-pages-action-btn pc-delete-btn">Delete selected</button>
            <span class="pc-delete-confirm" style="display:none;align-items:center;gap:6px;">
                <span style="font-size:.78rem;color:#991b1b;">Type <strong>DELETE</strong> to permanently remove the selected page(s), their blocks, and their revision history — this can't be undone:</span>
                <input type="text" class="pc-delete-confirm-input" autocomplete="off" style="width:90px;">
                <button type="submit" name="action" value="delete" class="btn-sm-danger pc-delete-confirm-btn" disabled>Confirm Delete</button>
                <button type="button" class="btn-sm-outline pc-delete-cancel-btn">Cancel</button>
            </span>
        <?php endif; ?>
    </div>
    </form>

    <form method="post" action="pluscities_research_save.php" id="pc-research-form-<?= h($cid) ?>" class="pc-research-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($cid) ?>">
        <input type="hidden" name="city" value="<?= h($filterCity) ?>">
        <input type="hidden" name="service" value="<?= h($filterService) ?>">
        <input type="hidden" name="mode" class="pc-research-mode" value="auto">
        <div class="pc-bulk-bar" style="flex-wrap:wrap;margin-bottom:4px;">
            <strong style="font-size:.82rem;">Cities:</strong>
            <button type="submit" class="btn-sm-outline pc-cities-action-btn pc-research-submit-btn" disabled>Research (<span class="pc-research-count">0</span>)</button>
            <label style="font-size:.78rem;color:var(--pc-muted,#52607a);display:flex;align-items:center;gap:4px;">
                <input type="checkbox" name="force" value="1" class="pc-cities-action-btn"> Re-research even if already done
            </label>
            <span class="pc-cities-disabled-hint" style="display:none;font-size:.78rem;color:#991b1b;">Uncheck the page checkbox(es) below first — Pages and Cities selections can't be used at the same time.</span>
            <?php if (in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)): ?>
                <button type="button" class="btn-sm-danger pc-cities-action-btn pc-remove-city-btn" disabled title="Takes the selected city off this client's target list and unpublishes its live pages">Remove city</button>
                <span class="pc-remove-city-confirm" style="display:none;align-items:center;gap:6px;">
                    <span style="font-size:.78rem;color:#991b1b;">Type <strong>REMOVE</strong> to take the selected city off this client's target list and unpublish its live pages:</span>
                    <input type="text" class="pc-remove-city-confirm-input" autocomplete="off" style="width:90px;">
                    <button type="submit" name="action" value="remove_city" formaction="pluscities_pages_save.php" class="btn-sm-danger pc-remove-city-confirm-btn" disabled>Confirm Remove</button>
                    <button type="button" class="btn-sm-outline pc-remove-city-cancel-btn">Cancel</button>
                </span>
            <?php endif; ?>
        </div>
        <p style="color:var(--pc-muted,#52607a);font-size:.76rem;margin:0 0 6px;">
            Check one or more cities below (not pages), click Research — it auto-finds an official source for every
            topic and skips whatever's already researched. Research is city-scoped and shared: once a city's topic is
            researched, every client/page for that city benefits, not just this one.
        </p>
        <details style="margin-bottom:12px;">
            <summary style="cursor:pointer;font-size:.78rem;color:var(--pc-muted,#52607a);">Advanced: research one specific topic with my own source</summary>
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px;">
                <select name="topic" class="pc-research-topic" style="font-size:.82rem;padding:5px 8px;">
                    <?php foreach ($pcResearchTopicLabels as $topicKey => $topicLabel): ?>
                        <option value="<?= h($topicKey) ?>"><?= h($topicLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="url" name="source_url" class="pc-research-source-url" placeholder="Official source URL" style="font-size:.82rem;padding:5px 8px;min-width:240px;">
                <input type="text" name="claim_hint" class="pc-research-hint" placeholder="What claim are we looking for?" style="font-size:.82rem;padding:5px 8px;min-width:220px;flex:1;">
            </div>
            <p style="color:var(--pc-muted,#52607a);font-size:.74rem;margin:6px 0 0;">
                Filling these in and clicking Research above uses this exact topic/source/claim for every city checked,
                instead of auto-finding a source for every topic. Leave blank to use the simple auto mode.
            </p>
        </details>
    </form>

    <div class="pc-bulk-bar" style="margin-bottom:6px;">
        <strong style="font-size:.82rem;">Select all:</strong>
        <label style="font-size:.84rem;"><input type="checkbox" class="pc-select-all-pages"> Pages</label>
        <label style="font-size:.84rem;"><input type="checkbox" class="pc-select-all-cities"> Cities</label>
        <label style="font-size:.84rem;" title="Everything except Live/Unpublished, plus live pages with stale research — the same set the 'Needs attention' row above counts"><input type="checkbox" class="pc-select-all-needs-update"> Pages that need update</label>
        <label style="font-size:.84rem;" title="Not a problem — the page is live and valid, but newer research exists than what it was generated from"><input type="checkbox" class="pc-select-all-needs" data-needs-field="staleResearch" data-needs-match="1"> Newer research available</label>
        <label style="font-size:.84rem;" title="Pages with at least one locked block (partial or full) — useful for reviewing or bulk-unlocking"><input type="checkbox" class="pc-select-all-needs" data-needs-field="locked" data-needs-match="1"> Locked</label>
        <details style="display:inline-block;" open>
            <summary style="display:inline;cursor:pointer;font-size:.84rem;color:var(--pc-muted,#52607a);">Select by one pipeline step</summary>
            <span style="display:inline-flex;gap:8px;margin-left:8px;">
                <label style="font-size:.84rem;" title="The Validated dot isn't green yet"><input type="checkbox" class="pc-select-all-needs" data-needs-field="validated"> Needs validated</label>
                <label style="font-size:.84rem;" title="The Approved dot isn't green yet"><input type="checkbox" class="pc-select-all-needs" data-needs-field="approved"> Needs approved</label>
                <label style="font-size:.84rem;" title="The Published dot isn't green yet"><input type="checkbox" class="pc-select-all-needs" data-needs-field="published"> Needs published</label>
            </span>
        </details>
    </div>

    <?php
    // One number per column, not per row — a glance at the whole client's
    // table without reading every row. Added 2026-12-29, Scott: "a checkmark
    // means everything in that column is green... a number means there's N
    // problems." Scoped to red+amber only, by Scott's own choice — gray
    // ("not started yet") and blue ("optional, nothing to fix") are
    // deliberately NOT problems, matching every color-meaning fix earlier
    // this session. Researched/Up to Date/Live have no red or amber dot
    // state at all under today's design (confirmed by reading their render
    // code, not assumed) — they always show a checkmark, which is correct,
    // not a gap: there's nothing in those 3 columns this summary could ever
    // need to surface.
    // 'uptodate' added 2026-12-29 — Scott chose to make the stale-research
    // dot amber again (was blue/"info", not counted here) specifically so
    // it's easier to see, understanding that folds it back in with genuine
    // "your turn" items rather than keeping it visually separate as FYI-only.
    $pcColProblems = ['uptodate' => 0, 'written' => 0, 'validated' => 0, 'approved' => 0, 'published' => 0];
    $pcInvalidCities = 0;
    $pcLockedCount = 0;
    foreach ($entry['rows_by_city'] as $cityId => $cityRows) {
        $cityCheck = pluscities_check_service_radius(['city_id' => $cityId], $cityRows[0]['client']);
        if ($cityCheck['result'] !== 'pass') $pcInvalidCities++;
        foreach ($cityRows as $r) {
            $d = $r['dots'];
            if ($d['researched'] === 'stale') $pcColProblems['uptodate']++;
            if (!$d['written'] && $d['pending_change']) $pcColProblems['written']++;
            if (!$d['validated']) $pcColProblems['validated']++;
            if (!$d['approved'] && $d['pending_change']) $pcColProblems['approved']++;
            if (!$d['published'] && $d['pending_change']) $pcColProblems['published']++;
            if (($d['lock_state'] ?? 'none') !== 'none') $pcLockedCount++;
        }
    }
    $pcColCell = function ($n) {
        return $n ? '<span style="color:#991b1b;font-weight:700;">' . (int) $n . '</span>' : '<span style="color:#15803d;" title="Nothing in this column needs attention">&#10003;</span>';
    };
    // Locked isn't a problem the way the other columns' counts are — a
    // locked page is a deliberate choice, not something wrong — so this
    // reuses the same "one number per column" shape but in neutral gray,
    // never red, and a plain dash (not a green checkmark) when zero, since
    // "zero locked" isn't an achievement to celebrate either.
    $pcLockedCell = $pcLockedCount
        ? '<span style="color:#52607a;font-weight:700;" title="' . (int) $pcLockedCount . ' page(s) have at least one locked block">' . (int) $pcLockedCount . '</span>'
        : '<span style="color:var(--pc-muted,#52607a);" title="Nothing locked in this table">&mdash;</span>';
    ?>
    <table class="pc-pages-table">
    <thead><tr>
        <th style="width:28px;"></th>
        <th style="width:50px;" title="Empty circle — nothing locked. Half-filled — some blocks locked. Fully filled — every block locked, Regenerate skips the whole page.">Locked</th>
        <th class="pc-th-left">City/Page</th>
        <th>Researched</th><th>Up to Date</th><th>Written</th><th>Validated</th><th>Approved</th><th>Published</th><th>Live</th>
    </tr>
    <tr class="pc-col-summary-row" title="One number per column — how many pages in this table need real attention there. A checkmark means that column is entirely clear.">
        <td></td>
        <td style="text-align:center;"><?= $pcLockedCell ?></td>
        <td class="pc-td-left" style="font-size:.72rem;color:var(--pc-muted,#52607a);">
            Needs attention:
            <br>Cities: <?= $pcColCell($pcInvalidCities) ?>
        </td>
        <td><span style="color:#15803d;">&#10003;</span></td>
        <td><?= $pcColCell($pcColProblems['uptodate']) ?></td>
        <td><?= $pcColCell($pcColProblems['written']) ?></td>
        <td><?= $pcColCell($pcColProblems['validated']) ?></td>
        <td><?= $pcColCell($pcColProblems['approved']) ?></td>
        <td><?= $pcColCell($pcColProblems['published']) ?></td>
        <td><span style="color:#15803d;">&#10003;</span></td>
    </tr>
    </thead>
    <tbody>
    <?php $pcClientNiche = pluscities_niche_resolved($entry['rows_by_city'] ? (reset($entry['rows_by_city'])[0]['client']['niche_id'] ?? '') : '') ?: []; ?>
    <?php foreach ($entry['rows_by_city'] as $cityId => $cityRows): $cityResearch = pluscities_city_research_coverage($cityId, $pcClientNiche); ?>
        <?php
        // Valid-city check — added 2026-12-29, Scott: "a lot of time tonight
        // was spent because there weren't valid cities identified in the
        // list." Reuses pluscities_check_service_radius() exactly as-is (it
        // only ever reads $page['city_id'], so a synthetic one-key array is
        // a real reuse, not a second copy of this logic) — the same check
        // that was previously only ever discoverable buried inside a failing
        // page's Validated popover, now surfaced once per city instead of
        // once per page under it.
        $pcCityValid = pluscities_check_service_radius(['city_id' => $cityId], $cityRows[0]['client']);
        ?>
        <tr class="pc-city-group-row">
            <td><input type="checkbox" name="city_ids[]" value="<?= h($cityId) ?>" form="pc-research-form-<?= h($cid) ?>" class="pc-city-check"></td>
            <td></td>
            <td class="pc-td-left" style="font-weight:700;">
                <?= h($cityId) ?>
                <?php if ($pcCityValid['result'] === 'pass'): ?>
                    <span style="color:#15803d;" title="This city is on the client's real service area list">&#10003;</span>
                <?php else: ?>
                    <span style="color:#991b1b;font-weight:700;" title="<?= h($pcCityValid['detail']) ?>">&#10007; Not a valid city</span>
                    <?php if (in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)): ?>
                        <form method="post" action="pluscities_pages_save.php" style="display:inline;" onsubmit="return confirm('Add <?= h($cityId) ?> to this client\'s service area? This is a real claim that the client serves this city.');">
                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="client_id" value="<?= h($cid) ?>">
                            <input type="hidden" name="city" value="<?= h($filterCity) ?>">
                            <input type="hidden" name="service" value="<?= h($filterService) ?>">
                            <input type="hidden" name="city_id" value="<?= h($cityId) ?>">
                            <button type="submit" name="action" value="add_service_area" class="btn-sm-outline" style="font-size:.68rem;padding:1px 6px;">Add to service area</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
            <td style="position:relative;">
                <?php if ($cityResearch['status'] === 'current' && $cityResearch['researched'] === $cityResearch['total']): ?>
                    <span class="pc-dot on" title="Every research topic this niche needs has been researched for this city"></span>
                    <?php if ($cityResearch['last_at']): ?><span class="pc-date-code"><?= h(pluscities_short_datetime($cityResearch['last_at'], false)) ?></span><?php endif; ?>
                <?php elseif ($cityResearch['status'] === 'current'): ?>
                    <!-- Green, not red — research has genuinely run; the count
                         is information, not a problem to fix. Some topics
                         (e.g. HOA rules) have no findable public source in
                         most cities at all, so "every single one" isn't a
                         realistic bar — "we researched what's findable" is
                         the real done state. -->
                    <button type="button" class="pc-dot-btn" onclick="document.getElementById('pc-city-research-pop-<?= h($cityId) ?>').classList.toggle('open')" style="display:inline-flex;flex-direction:column;align-items:center;">
                        <span class="pc-dot on" title="Researched what's findable for this city"></span>
                        <span class="pc-date-code"><?= (int) $cityResearch['researched'] ?>/<?= (int) $cityResearch['total'] ?><?php if ($cityResearch['last_at']): ?> · <?= h(pluscities_short_datetime($cityResearch['last_at'], false)) ?><?php endif; ?></span>
                    </button>
                    <div class="pc-popover" id="pc-city-research-pop-<?= h($cityId) ?>">
                        <?php if ($cityResearch['never_attempted']): ?>
                            <div>Never attempted: <strong><?= h(implode(', ', $cityResearch['never_attempted'])) ?></strong></div>
                            <div style="margin-top:4px;color:var(--pc-muted,#52607a);">Worth a real attempt — click "Research" below.</div>
                        <?php endif; ?>
                        <?php if ($cityResearch['tried_not_found']): ?>
                            <div style="margin-top:<?= $cityResearch['never_attempted'] ? '10px' : '0' ?>;">Tried, nothing found: <strong><?= h(implode(', ', $cityResearch['tried_not_found'])) ?></strong></div>
                            <div style="margin-top:4px;color:var(--pc-muted,#52607a);">This city is done on these — no public source exists. "Research" below will retry if you want another attempt anyway.</div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <span class="pc-dot" title="This city has never been researched"></span>
                <?php endif; ?>
            </td>
            <td colspan="6"></td>
        </tr>
        <?php
        // A live page with ONLY stale research is still "live" by category,
        // but 2026-12-29's amber-stale-research change (5d26c2de) folded it
        // into the per-column "Needs attention" counter above — this
        // checkbox's own definition had been left out of that change, so on
        // a client where every page is already live (just with stale
        // research), it silently matched zero rows and looked broken. Now
        // matches what the counter and the row's own amber dot both already
        // call out.
        foreach ($cityRows as $r): $p = $r['page']; $d = $r['dots']; $i++; $pcStatus = pluscities_page_status($r);
        $pcNeedsUpdate = $pcStatus['category'] !== 'unpublished' && ($pcStatus['category'] !== 'live' || $d['researched'] === 'stale');
        ?>
        <tr>
            <td><input type="checkbox" name="page_ids[]" form="pc-pages-form-<?= h($cid) ?>" value="<?= h($p['page_id']) ?>" class="pc-row-check" data-validated="<?= $d['validated'] ? '1' : '0' ?>" data-approved="<?= $d['approved'] ? '1' : '0' ?>" data-published="<?= $d['published'] ? '1' : '0' ?>" data-needs-update="<?= $pcNeedsUpdate ? '1' : '0' ?>" data-stale-research="<?= $d['researched'] === 'stale' ? '1' : '0' ?>" data-locked="<?= ($d['lock_state'] ?? 'none') !== 'none' ? '1' : '0' ?>"></td>
            <td>
                <?php if ($d['lock_state'] === 'full'): ?>
                    <span class="pc-lock-dot full" title="Every block on this page is locked — Regenerate and batch rewrites skip it entirely"></span>
                <?php elseif ($d['lock_state'] === 'partial'): ?>
                    <span class="pc-lock-dot partial" title="Some blocks on this page are locked — Regenerate skips those, still touches the rest"></span>
                <?php else: ?>
                    <span class="pc-lock-dot" title="Nothing on this page is locked"></span>
                <?php endif; ?>
            </td>
            <td class="pc-td-left" style="padding-left:24px;">
                <a class="pc-page-link" href="pluscities_page.php?page_id=<?= h($p['page_id']) ?>"><?= h($p['service_key']) ?></a>
                <br>
                <?php
                $pcSeverity = pluscities_page_status_severity($pcStatus['category']);
                $pcStatusClass = $pcSeverity === 'none' ? '' : 'pc-status-pill-' . $pcSeverity;
                ?>
                <?php if ($pcStatusClass): ?>
                    <span class="pc-status-pill <?= $pcStatusClass ?>" <?= !empty($pcStatus['detail']) ? 'title="' . h($pcStatus['detail']) . '"' : '' ?>><?= h($pcStatus['label']) ?></span>
                    <?php if (($r['age_days'] ?? null) !== null): ?><span class="pc-date-code"><?= (int) $r['age_days'] ?>d old</span><?php endif; ?>
                    <?php $pcAction = pluscities_page_status_action($pcStatus['category']); ?>
                    <?php if ($pcAction !== ''): ?><br><span class="pc-action-line"><?= h($pcAction) ?></span><?php endif; ?>
                    <?php if ($pcStatus['category'] === 'blocked_service_radius' && in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)): ?>
                        <form method="post" action="pluscities_pages_save.php" style="display:inline;" onsubmit="return confirm('Add <?= h($p['city_id']) ?> to this client\'s service area? This is a real claim that the client serves this city.');">
                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="client_id" value="<?= h($cid) ?>">
                            <input type="hidden" name="city" value="<?= h($filterCity) ?>">
                            <input type="hidden" name="service" value="<?= h($filterService) ?>">
                            <input type="hidden" name="city_id" value="<?= h($p['city_id']) ?>">
                            <button type="submit" name="action" value="add_service_area" class="btn-sm-outline" style="font-size:.72rem;padding:2px 7px;margin-top:3px;">Add <?= h($p['city_id']) ?> to service area</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($d['unpublished']): ?><span class="pc-unpublished-pill">Unpublished</span><?php endif; ?>
                <?php if ($d['pending_change'] && !$pcStatusClass): ?><span class="pc-pending-pill" title="Live page is unaffected — a newer draft exists and needs Validate/Approve/Publish again before it replaces what's live">Update pending</span><?php endif; ?>
                <?php if (isset($pcAtRiskPageIds[$p['page_id']])): ?>
                    <span class="pc-stale-pill" title="<?= h($pcAtRiskPageIds[$p['page_id']]) ?>">Stale citation — live</span>
                <?php endif; ?>
            </td>
            <td><!-- Researched is a per-CITY fact, shown once on the city row above, not repeated per page --></td>
            <td style="position:relative;">
                <?php if ($d['researched'] === 'current'): ?>
                    <span class="pc-dot on" title="This page's content has been generated from today's research"></span>
                    <?php if ($d['written_at']): ?><span class="pc-date-code"><?= h($d['written_at']) ?></span><?php endif; ?>
                <?php elseif ($d['researched'] === 'stale'): ?>
                    <?php
                    // Back to amber 2026-12-29 (Scott, explicit call): was
                    // blue/"info" specifically to avoid conflating with
                    // amber's "your turn, one click away" meaning (see the
                    // medical-weight-loss incident this same session) — but
                    // the blue read as too easy to miss across a long table,
                    // so Scott chose amber anyway, understanding this folds
                    // it back in with genuine next-step items for the new
                    // per-column "Needs attention" counter above. Text stays
                    // "Not a problem" so it's still honestly labeled even
                    // though the color no longer carries that distinction.
                    ?>
                    <button type="button" class="pc-dot-btn" onclick="document.getElementById('pc-research-pop-<?= $i ?>').classList.toggle('open')">
                        <span class="pc-dot pending" title="Not a problem — newer research is available for this page, only if you want it"></span>
                    </button>
                    <span class="pc-date-code" style="color:#92400e;">Not a problem — newer research available</span>
                    <div class="pc-popover" id="pc-research-pop-<?= $i ?>">
                        <div style="font-weight:700;margin-bottom:4px;">Not a problem — nothing to fix here.</div>
                        <div>Newer research now exists for: <strong><?= h(implode(', ', $r['research']['stale_topics'])) ?></strong></div>
                        <div style="margin-top:6px;color:var(--pc-muted,#52607a);">This page is still live and valid right now. Regenerate unlocked blocks only if you want to pick up the newer research — there's no requirement to.</div>
                    </div>
                <?php else: ?>
                    <span class="pc-dot" title="No usable research exists yet for this page's own topics"></span>
                <?php endif; ?>
            </td>
            <td><span class="pc-dot <?= $d['written'] ? 'on' : ($d['pending_change'] ? 'pending' : '') ?>" <?= (!$d['written'] && $d['pending_change']) ? 'title="Live page is unaffected — a newer draft needs this step before it can replace what\'s live"' : '' ?>></span><?php if ($d['written_at']): ?><span class="pc-date-code"><?= h($d['written_at']) ?></span><?php endif; ?></td>
            <td style="position:relative;">
                <?php if ($d['validated']): ?>
                    <span class="pc-dot on"></span><?php if ($d['validated_at']): ?><span class="pc-date-code"><?= h($d['validated_at']) ?></span><?php endif; ?>
                <?php else: ?>
                    <?php
                    // Amber (pending re-check), not red, when nothing has
                    // actually failed yet — the content just changed and
                    // hasn't been re-validated against it. Found 2026-12-28,
                    // same audit that fixed the stale-research dot: this dot
                    // was showing the identical alarming red for "hasn't run
                    // yet" and "genuinely failing a hard check," distinguishable
                    // only by clicking it open. Red now means only the latter.
                    ?>
                    <button type="button" class="pc-dot-btn" onclick="document.getElementById('pc-pop-<?= $i ?>').classList.toggle('open')">
                        <span class="pc-dot <?= $r['validation_current'] ? 'fail' : 'pending' ?>"></span>
                    </button>
                    <div class="pc-popover" id="pc-pop-<?= $i ?>">
                        <?php if (!$r['validation_current']): ?>
                            <div>Pending re-check — content changed since validation last ran. Not a failure yet.</div>
                        <?php else: ?>
                            <?php foreach ($r['validation']['results'] ?? [] as $check): ?>
                                <div class="pc-check-row">
                                    <strong style="color:<?= $check['result'] === 'pass' ? '#15803d' : '#dc2626' ?>;"><?= $check['result'] === 'pass' ? '✓' : '✗' ?></strong>
                                    <span><?= h($check['check']) ?><?= $check['detail'] ? ' — ' . h($check['detail']) : '' ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <div style="margin-top:8px;"><a href="pluscities_page.php?page_id=<?= h($p['page_id']) ?>">Open page →</a></div>
                    </div>
                <?php endif; ?>
            </td>
            <td><span class="pc-dot <?= $d['approved'] ? 'on' : ($d['pending_change'] ? 'pending' : '') ?>" <?= (!$d['approved'] && $d['pending_change']) ? 'title="Live page is unaffected — a newer draft needs to be approved before it can replace what\'s live"' : '' ?>></span><?php if ($d['approved_at']): ?><span class="pc-date-code"><?= h($d['approved_at']) ?></span><?php endif; ?></td>
            <td><span class="pc-dot <?= $d['published'] ? 'on' : ($d['pending_change'] ? 'pending' : '') ?>" <?= (!$d['published'] && $d['pending_change']) ? 'title="Live page is unaffected — a newer draft needs to be published to replace what\'s live"' : '' ?>></span><?php if ($d['published_at']): ?><span class="pc-date-code"><?= h($d['published_at']) ?></span><?php endif; ?></td>
            <?php
            // Plain gray for unpublished, not red — a status, not a failure
            // (precision-foundation-specialists' deliberately-retired Arkansas
            // pages). pluscities_page_status_severity() already treats
            // 'unpublished' as severity 'none'; this dot used to disagree
            // with its own status pill by showing red anyway. Fixed
            // 2026-12-28, same pass that caught the Validated dot above.
            ?>
            <td><span class="pc-dot <?= $d['live'] ? 'on' : '' ?>" <?= $d['unpublished'] ? 'title="Unpublished — was live, pulled down"' : '' ?>></span><?php if ($d['live'] && $d['published_at']): ?><span class="pc-date-code"><?= h($d['published_at']) ?></span><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
    </table>
    </div>
</details>
<?php endforeach; ?>

<script>
(function () {
    // Re-check whichever rows a just-completed bulk action acted on, and
    // open their client section — added 2026-12-29, Scott: "leave that row
    // selected... that way I know what I just did." Originally carried the
    // acted-on page_ids back as a ?selected[]=... redirect param, but a real
    // 66-page Publish produced a URL long enough to hit Apache's "414
    // Request-URI Too Long" (page_ids are long strings; 60+ of them blows
    // past the ~8KB request-line limit). sessionStorage has no such ceiling
    // and needs no server round-trip at all — the write side is in the
    // pagesForm submit listener further down.
    try {
        var pcReselect = JSON.parse(sessionStorage.getItem('pcReselect') || '[]');
        sessionStorage.removeItem('pcReselect');
    } catch (e) { var pcReselect = []; }
    if (pcReselect.length) {
        pcReselect.forEach(function (id) {
            document.querySelectorAll('.pc-row-check[value="' + (window.CSS && CSS.escape ? CSS.escape(id) : id) + '"]').forEach(function (cb) {
                cb.checked = true;
                var details = cb.closest('.pc-client-details');
                if (details) details.open = true;
            });
        });
    }

    var regenAllBtn = document.getElementById('pc-regen-all-btn');
    var forceRegenEl = document.getElementById('pc-fleet-force-regen');
    if (regenAllBtn) {
        document.getElementById('pc-fleet-form').addEventListener('submit', function (e) {
            if (e.submitter !== regenAllBtn) return;
            var n = <?= (int) $fleetSummary['total'] ?>;
            var scope = forceRegenEl && forceRegenEl.checked
                ? 'Regenerate every unlocked block on all ' + n + ' page(s) currently shown, across every client, even ones with nothing new to reflect'
                : 'Regenerate every unlocked block on all ' + n + ' page(s) currently shown, across every client (blocks with no real change since last time are skipped automatically)';
            if (!confirm(scope + '? This runs real AI generation on each one that isn\'t skipped — can take a while and isn\'t free.')) {
                e.preventDefault();
            }
        });
    }

    // Light default claim-hint per topic, for the 6 topics real pages
    // actually use today — editable afterward, never overwrites something
    // you already typed yourself. Shared across every client's research
    // panel since the topic list itself is the same everywhere.
    var hintDefaults = {
        permits: 'What permit or inspection is required for this kind of work in this city?',
        hoa: 'What HOA or homeowner-association rules commonly apply to this kind of work here?',
        seasons: 'What seasonal pattern (weather, timing) affects this kind of work in this city?',
        hazards: 'What real local hazard or risk factor is relevant to this kind of work here?',
        neighborhoods: 'What real neighborhood or area fact is relevant to this kind of work here?',
        utilities: 'What utility provider or setup fact is relevant to this kind of work here?'
    };

    // One real setup per client's expanded section — scoped entirely by
    // querySelector/closest within that one <details>, not global ids, so
    // any number of clients can render on the same page with zero collision
    // between their checkboxes/forms/popovers. Each client's own pages/
    // cities selections never need to interact with any other client's.
    document.querySelectorAll('.pc-client-details').forEach(function (details) {
        var pagesForm    = details.querySelector('.pc-pages-form');
        var researchForm = details.querySelector('.pc-research-form');
        var rowBoxes     = details.querySelectorAll('.pc-row-check');
        var cityBoxes    = details.querySelectorAll('.pc-city-check');
        var selectAllPages  = details.querySelector('.pc-select-all-pages');
        var selectAllCities = details.querySelector('.pc-select-all-cities');
        var selectAllNeedsUpdate = details.querySelector('.pc-select-all-needs-update');
        var selectAllNeedsEls = details.querySelectorAll('.pc-select-all-needs');
        var pagesActionEls  = details.querySelectorAll('.pc-pages-action-btn');
        var citiesActionEls = details.querySelectorAll('.pc-cities-action-btn');
        var countEl   = details.querySelector('.pc-research-count');
        var submitBtn = details.querySelector('.pc-research-submit-btn');
        var pagesSelectedN = details.querySelector('.pc-pages-selected-n');
        var pagesDisabledHint  = details.querySelector('.pc-pages-disabled-hint');
        var citiesDisabledHint = details.querySelector('.pc-cities-disabled-hint');

        function refreshResearchCount() {
            var n = details.querySelectorAll('.pc-city-check:checked').length;
            countEl.textContent = n;
            submitBtn.disabled = (n === 0);
            if (removeCityBtn) removeCityBtn.disabled = (n === 0);
        }

        // Pages and Cities are mutually exclusive selections — checking any
        // page row disables every city checkbox (and the Cities: bar) until
        // every page is unchecked again, and vice versa. Prevents the
        // confusing case of having both a page and a city selected at once.
        function refreshMode() {
            var anyPages = Array.prototype.some.call(rowBoxes, function (b) { return b.checked; });
            var anyCities = Array.prototype.some.call(cityBoxes, function (b) { return b.checked; });
            var mode = anyPages ? 'pages' : (anyCities ? 'cities' : 'none');

            cityBoxes.forEach(function (b) { b.disabled = (mode === 'pages'); });
            rowBoxes.forEach(function (b) { b.disabled = (mode === 'cities'); });
            selectAllCities.disabled = (mode === 'pages');
            selectAllPages.disabled = (mode === 'cities');
            selectAllNeedsUpdate.disabled = (mode === 'cities');
            selectAllNeedsEls.forEach(function (el) { el.disabled = (mode === 'cities'); });
            if (mode !== 'cities') selectAllCities.checked = false;
            if (mode !== 'pages') selectAllPages.checked = false;
            if (mode !== 'pages') selectAllNeedsUpdate.checked = false;
            if (mode !== 'pages') selectAllNeedsEls.forEach(function (el) { el.checked = false; });
            pagesActionEls.forEach(function (el) { el.disabled = (mode === 'cities'); });
            citiesActionEls.forEach(function (el) { el.disabled = (mode === 'pages'); });
            pagesDisabledHint.style.display  = (mode === 'cities') ? '' : 'none';
            citiesDisabledHint.style.display = (mode === 'pages')  ? '' : 'none';
            pagesSelectedN.textContent = Array.prototype.filter.call(rowBoxes, function (b) { return b.checked; }).length;
            refreshResearchCount();
        }
        rowBoxes.forEach(function (b) { b.addEventListener('change', refreshMode); });
        cityBoxes.forEach(function (b) { b.addEventListener('change', refreshMode); });
        selectAllPages.addEventListener('change', function () {
            rowBoxes.forEach(function (b) { b.checked = selectAllPages.checked; });
            refreshMode();
        });
        selectAllCities.addEventListener('change', function () {
            cityBoxes.forEach(function (b) { b.checked = selectAllCities.checked; });
            refreshMode();
        });
        // Checks exactly the rows flagged data-needs-update="1" (everything
        // except Live/Unpublished, plus live-but-stale-research — see the
        // $pcNeedsUpdate comment above) and clears every other page row,
        // same all-or-nothing behavior as the plain "Pages" select-all.
        selectAllNeedsUpdate.addEventListener('change', function () {
            rowBoxes.forEach(function (b) {
                b.checked = selectAllNeedsUpdate.checked && b.dataset.needsUpdate === '1';
            });
            refreshMode();
        });
        // "Needs validated/approved/published" — each checks exactly the
        // rows where that specific dot isn't green yet (data-validated/
        // -approved/-published, already written per row for the dot
        // rendering itself), same all-or-nothing behavior as the others.
        // Lets a batch be worked stage by stage (e.g. Regenerate a mixed
        // set, then re-select only "Needs validated" to Validate just
        // those, then "Needs approved" for whichever of those passed).
        selectAllNeedsEls.forEach(function (checkbox) {
            checkbox.addEventListener('change', function () {
                var field = checkbox.dataset.needsField;
                // Default '0' ("this pipeline step isn't done yet") for
                // Validated/Approved/Published; "Newer research available"
                // sets data-needs-match="1" to select the OPPOSITE sense —
                // rows where data-stale-research genuinely IS '1', not '0'.
                var match = checkbox.dataset.needsMatch || '0';
                rowBoxes.forEach(function (b) {
                    b.checked = checkbox.checked && b.dataset[field] === match;
                });
                refreshMode();
            });
        });
        refreshMode();

        var topicSelect = details.querySelector('.pc-research-topic');
        var hintInput = details.querySelector('.pc-research-hint');
        topicSelect.addEventListener('change', function () {
            if (hintInput.value.trim() === '' && hintDefaults[topicSelect.value]) {
                hintInput.value = hintDefaults[topicSelect.value];
            }
        });

        var sourceUrlInput = details.querySelector('.pc-research-source-url');
        var modeField = details.querySelector('.pc-research-mode');
        researchForm.addEventListener('submit', function (e) {
            // Remove-city's confirm button lives in this same <form> (so it
            // can reuse the city checkboxes) via formaction, not a second
            // form — so this handler, built for Research, must get out of
            // the way for it. Its own confirm/validation lives separately,
            // wired below alongside the type-to-confirm UI.
            if (e.submitter && e.submitter.value === 'remove_city') return;
            var n = details.querySelectorAll('.pc-city-check:checked').length;
            var manual = sourceUrlInput.value.trim() !== '';
            if (manual && hintInput.value.trim() === '') {
                e.preventDefault();
                hintInput.setCustomValidity('Describe what claim you\'re looking for.');
                hintInput.reportValidity();
                return;
            }
            hintInput.setCustomValidity('');
            modeField.value = manual ? 'manual' : 'auto';
            var msg = manual
                ? 'Research "' + topicSelect.options[topicSelect.selectedIndex].text + '" for ' + n + ' cit' + (n === 1 ? 'y' : 'ies') + ' using this one source URL? Runs in the background — you\'ll see live progress on the next screen.'
                : 'Auto-research every topic for ' + n + ' cit' + (n === 1 ? 'y' : 'ies') + '? Runs in the background (several real searches per city, can take a while) — you\'ll see live progress on the next screen.';
            if (!confirm(msg)) e.preventDefault();
        });

        var deleteBtn = details.querySelector('.pc-delete-btn');
        var deleteConfirm = details.querySelector('.pc-delete-confirm');
        var deleteInput = details.querySelector('.pc-delete-confirm-input');
        var deleteConfirmBtn = details.querySelector('.pc-delete-confirm-btn');
        if (deleteBtn) {
            deleteBtn.addEventListener('click', function () {
                if (!details.querySelectorAll('.pc-row-check:checked').length) {
                    alert('Select at least one page first.');
                    return;
                }
                deleteBtn.style.display = 'none';
                deleteConfirm.style.display = 'inline-flex';
            });
            deleteInput.addEventListener('input', function () {
                deleteConfirmBtn.disabled = (deleteInput.value !== 'DELETE');
            });
            details.querySelector('.pc-delete-cancel-btn').addEventListener('click', function () {
                deleteConfirm.style.display = 'none';
                deleteBtn.style.display = 'inline-block';
                deleteInput.value = '';
                deleteConfirmBtn.disabled = true;
            });
        }

        // Remove city — same type-to-confirm shape as Delete above, just
        // scoped to .pc-city-check instead of .pc-row-check and living in
        // the research form (via formaction) so it can reuse those same
        // checkboxes rather than a second set.
        var removeCityBtn = details.querySelector('.pc-remove-city-btn');
        var removeCityConfirm = details.querySelector('.pc-remove-city-confirm');
        var removeCityInput = details.querySelector('.pc-remove-city-confirm-input');
        var removeCityConfirmBtn = details.querySelector('.pc-remove-city-confirm-btn');
        if (removeCityBtn) {
            removeCityBtn.addEventListener('click', function () {
                if (!details.querySelectorAll('.pc-city-check:checked').length) {
                    alert('Select at least one city first.');
                    return;
                }
                removeCityBtn.style.display = 'none';
                removeCityConfirm.style.display = 'inline-flex';
            });
            removeCityInput.addEventListener('input', function () {
                removeCityConfirmBtn.disabled = (removeCityInput.value !== 'REMOVE');
            });
            details.querySelector('.pc-remove-city-cancel-btn').addEventListener('click', function () {
                removeCityConfirm.style.display = 'none';
                removeCityBtn.style.display = 'inline-block';
                removeCityInput.value = '';
                removeCityConfirmBtn.disabled = true;
            });
            researchForm.addEventListener('submit', function (e) {
                if (!e.submitter || e.submitter.value !== 'remove_city') return;
                if (removeCityInput.value !== 'REMOVE') { e.preventDefault(); return; }
                var n = details.querySelectorAll('.pc-city-check:checked').length;
                var names = Array.prototype.map.call(details.querySelectorAll('.pc-city-check:checked'), function (cb) {
                    return cb.value;
                }).join(', ');
                if (!confirm('Remove ' + n + ' cit' + (n === 1 ? 'y' : 'ies') + ' (' + names + ') from this client\'s target list and unpublish their live pages? This can be undone later only by re-adding the city and republishing.')) {
                    e.preventDefault();
                }
            });
        }

        pagesForm.addEventListener('submit', function (e) {
            // Write side of the sessionStorage reselect mechanism — see this
            // file's own DOMContentLoaded block (top of this script) for the
            // read side and why this isn't a ?selected[]= URL param anymore.
            try {
                var checkedIds = Array.prototype.map.call(details.querySelectorAll('.pc-row-check:checked'), function (cb) { return cb.value; });
                sessionStorage.setItem('pcReselect', JSON.stringify(checkedIds));
            } catch (err) { /* sessionStorage unavailable — reselect just won't happen, not fatal */ }
            var action = e.submitter ? e.submitter.value : '';
            if (action === 'delete') {
                if (!deleteInput || deleteInput.value !== 'DELETE') { e.preventDefault(); return; }
                var n = details.querySelectorAll('.pc-row-check:checked').length;
                if (!confirm('Permanently delete ' + n + ' page(s)? This cannot be undone.')) e.preventDefault();
                return;
            }
            if (action === 'unpublish') {
                if (!confirm('Unpublish all selected pages? They will stop showing on their live sites immediately.')) e.preventDefault();
                return;
            }
            if (action !== 'approve' && action !== 'publish') return;
            var failing = 0;
            details.querySelectorAll('.pc-row-check:checked').forEach(function (cb) {
                if (cb.dataset.validated === '0') failing++;
            });
            if (failing > 0) {
                var verb = action === 'approve' ? 'Approve' : 'Publish';
                var ok = confirm(failing + ' of the selected page(s) are currently failing validation and will be skipped — ' + verb + ' the rest anyway?');
                if (!ok) e.preventDefault();
            }
        });
    });
})();
</script>

<?php endif; ?>
<?php endif; ?>
