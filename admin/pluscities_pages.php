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

// pluscities_client_ids_for_current_actor() lives in
// includes/pluscities_lifecycle.php — shared with pluscities_pages_save.php
// so the scoping rule exists exactly once. Further filtered through
// pluscities_actor_can_access_client(), fixed 2026-11-24 — an Agency Editor
// with a real assigned_client_ids list was seeing every page in the agency
// here, not just their assigned clients'; the SQL below only ever queries
// $clients' keys, so narrowing this array also narrows the query itself,
// not just what's displayed afterward.
$allClients = pluscities_client_ids_for_current_actor();
$clients = [];
foreach ($allClients as $cid => $c) {
    if (pluscities_actor_can_access_client($cid)) $clients[$cid] = $c;
}

// Optional single-client view, reached via the per-client sub-tab bar
// (pluscities_client_subtabs() in lpc_admin_layout.php) — narrows the SQL
// query itself, not just what's displayed, same principle the agency-level
// scoping above already uses. Absent entirely, behaves exactly as before
// (every page across every accessible client).
$clientIdFilter = trim((string) ($_GET['client_id'] ?? ''));
if ($clientIdFilter !== '') {
    $clients = isset($clients[$clientIdFilter]) ? [$clientIdFilter => $clients[$clientIdFilter]] : [];
}
$filterClient = $clientIdFilter !== '' && isset($clients[$clientIdFilter]) ? $clients[$clientIdFilter] : null;

$db = pluscities_db();

$rows = [];
$cityResearched = []; // city_id => bool, batch-computed below — real research only, not "has any dataset"
if ($clients) {
    $placeholders = implode(',', array_fill(0, count($clients), '?'));
    $st = $db->prepare("SELECT * FROM pages WHERE client_id IN ($placeholders) ORDER BY page_id");
    $st->execute(array_keys($clients));
    $pages = $st->fetchAll(PDO::FETCH_ASSOC);

    // Researched means a real, active fact card exists for that city — NOT
    // "this city has any dataset at all" (the old per-row definition below
    // used to OR the two together, which meant Housing stock/Soils/Climate
    // data auto-fetching during page creation — unconditional, not research
    // — silently lit the dot green even when zero live-search topics
    // (permits/hazards/seasonal_guide/etc.) had ever actually been
    // researched for that city — found live 2026-11-30 comparing this dot
    // against the real fact_cards table). One batched query, not one query
    // per row — research is city-scoped (see docs/pluscities-family-niche-
    // blocks.md's "research once, reuse everywhere"), so every page sharing
    // a city shares the same answer.
    $cityIds = array_values(array_unique(array_column($pages, 'city_id')));
    if ($cityIds) {
        $cityPlaceholders = implode(',', array_fill(0, count($cityIds), '?'));
        $factStmt = $db->prepare("SELECT scope_key, COUNT(*) AS n FROM fact_cards WHERE scope = 'city' AND status = 'active' AND scope_key IN ($cityPlaceholders) GROUP BY scope_key");
        $factStmt->execute($cityIds);
        foreach ($factStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cityResearched[$row['scope_key']] = (int) $row['n'] > 0;
        }
    }

    foreach ($pages as $page) {
        $client = $clients[$page['client_id']];

        $blockCountStmt = $db->prepare('SELECT COUNT(*) FROM blocks WHERE page_id = ?');
        $blockCountStmt->execute([$page['page_id']]);
        $written = (int) $blockCountStmt->fetchColumn() > 0;

        $researched = $cityResearched[$page['city_id']] ?? false;

        $validation = json_decode($page['validation_json'] ?: '[]', true) ?: [];
        $validationCurrent = ($validation['hash_checked_against'] ?? null) === $page['draft_hash'];
        $validated = $validationCurrent && pluscities_validation_all_pass($validation);

        $rows[] = [
            'page' => $page,
            'client' => $client,
            'dots' => [
                'researched' => $researched,
                'written'    => $written,
                'validated'  => $validated,
                'approved'   => $page['approval_stage'] === 'approved',
                'published'  => $page['live_revision_id'] !== null,
                'live'       => $page['status'] === 'live',
                'unpublished' => $page['status'] === 'unpublished',
            ],
            'validation' => $validation,
            'validation_current' => $validationCurrent,
        ];
    }
}

// Filter dropdowns added 2026-11-24 — options built from the full unfiltered
// $rows before narrowing, so the dropdowns always offer every city/service
// actually present for this actor, not just what's currently shown.
$cityOptions = [];
$serviceOptions = [];
foreach ($rows as $r) {
    $cityOptions[$r['page']['city_id']] = true;
    $serviceOptions[$r['page']['service_key']] = true;
}
ksort($cityOptions);
ksort($serviceOptions);

$filterCity = trim((string) ($_GET['city'] ?? ''));
$filterService = trim((string) ($_GET['service'] ?? ''));
if ($filterCity !== '' || $filterService !== '') {
    $rows = array_values(array_filter($rows, function ($r) use ($filterCity, $filterService) {
        if ($filterCity !== '' && $r['page']['city_id'] !== $filterCity) return false;
        if ($filterService !== '' && $r['page']['service_key'] !== $filterService) return false;
        return true;
    }));
}

// Grouped by city, one group header per city (with its own Researched dot —
// research is city-scoped, so every page under a city shares one real
// answer) followed by that city's own page rows, in their original page_id
// order. Groups ordered alphabetically by city_id, same order the City
// filter dropdown above already uses.
$rowsByCity = [];
foreach ($rows as $r) $rowsByCity[$r['page']['city_id']][] = $r;
ksort($rowsByCity);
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
.pc-pages-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:14px;overflow:hidden;}
.pc-pages-table th{text-align:center;font-size:.68rem;text-transform:uppercase;letter-spacing:.03em;color:var(--pc-muted,#52607a);padding:10px 8px;background:var(--pc-mist,#f4f7fb);border-bottom:1px solid var(--pc-line,#e2e8f2);}
.pc-pages-table th.pc-th-left{text-align:left;}
.pc-pages-table td{padding:10px 8px;border-bottom:1px solid var(--pc-mist,#f4f7fb);font-size:.85rem;text-align:center;vertical-align:middle;}
.pc-pages-table td.pc-td-left{text-align:left;}
.pc-pages-table tr:last-child td{border-bottom:none;}
.pc-pages-table tr:hover td{background:var(--pc-mist,#f4f7fb);}
.pc-city-group-row td{background:var(--pc-mist,#f4f7fb);border-bottom:1px solid var(--pc-line,#e2e8f2);}
.pc-city-group-row:hover td{background:var(--pc-mist,#f4f7fb);}
.pc-dot{display:inline-block;width:12px;height:12px;border-radius:50%;background:#d1d5db;}
.pc-dot.on{background:#15803d;}
.pc-dot.fail{background:#dc2626;cursor:pointer;}
.pc-dot-btn{background:none;border:none;padding:4px;cursor:pointer;}
.pc-page-link{font-weight:700;color:var(--pc-ink,#1c2b45);text-decoration:none;}
.pc-page-link:hover{text-decoration:underline;}
.pc-unpublished-pill{display:inline-block;margin-left:8px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;padding:2px 8px;border-radius:10px;background:#fee2e2;color:#991b1b;}
.pc-popover{display:none;position:absolute;z-index:50;background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:10px;box-shadow:0 8px 24px rgba(11,27,51,.15);padding:12px 14px;min-width:280px;text-align:left;font-size:.8rem;}
.pc-popover.open{display:block;}
.pc-popover .pc-check-row{display:flex;gap:6px;padding:3px 0;}
.pc-bulk-bar{display:flex;gap:8px;align-items:center;margin-bottom:12px;}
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

<div class="pc-bulk-bar" style="margin-bottom:6px;">
    <strong style="font-size:.82rem;">Select all:</strong>
    <label style="font-size:.84rem;"><input type="checkbox" id="pc-select-all-pages"> Pages</label>
    <label style="font-size:.84rem;"><input type="checkbox" id="pc-select-all-cities"> Cities</label>
</div>

<form method="get" action="pluscities_pages.php" class="pc-bulk-bar" style="margin-bottom:10px;">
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
<!-- Two sibling forms (HTML forbids nesting) — the table below belongs to
     NEITHER of them in the DOM; every checkbox inside it associates with the
     right one via its own form="..." attribute (HTML5), which is also what
     lets "Pages:" render before "Cities:" while the table (with both
     checkbox kinds) still renders after both. -->
<form method="post" action="pluscities_pages_save.php" id="pc-pages-form">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
<input type="hidden" name="client_id" value="<?= h($clientIdFilter) ?>">
<input type="hidden" name="city" value="<?= h($filterCity) ?>">
<input type="hidden" name="service" value="<?= h($filterService) ?>">
<div class="pc-bulk-bar">
    <strong style="font-size:.82rem;">Pages:</strong>
    <button type="submit" name="action" value="validate" class="btn-sm-outline pc-pages-action-btn">Validate selected</button>
    <button type="submit" name="action" value="approve" class="btn-sm-outline pc-pages-action-btn">Approve selected</button>
    <button type="submit" name="action" value="publish" class="btn-open pc-pages-action-btn">Publish selected</button>
    <button type="submit" name="action" value="unpublish" class="btn-sm-danger pc-pages-action-btn" onclick="return confirm('Unpublish all selected pages? They will stop showing on their live sites immediately.');">Unpublish selected</button>
    <button type="submit" name="action" value="regenerate_unlocked" class="btn-sm-outline pc-pages-action-btn">Regenerate unlocked blocks</button>
    <?php if (in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)): ?>
        <button type="button" id="pc-delete-btn" class="btn-sm-danger pc-pages-action-btn" onclick="pcOpenDeleteConfirm()">Delete selected</button>
        <span id="pc-delete-confirm" style="display:none;align-items:center;gap:6px;">
            <span style="font-size:.78rem;color:#991b1b;">Type <strong>DELETE</strong> to permanently remove the selected page(s), their blocks, and their revision history — this can't be undone:</span>
            <input type="text" id="pc-delete-confirm-input" autocomplete="off" style="width:90px;">
            <button type="submit" name="action" value="delete" class="btn-sm-danger" id="pc-delete-confirm-btn" disabled>Confirm Delete</button>
            <button type="button" class="btn-sm-outline" onclick="pcCancelDeleteConfirm()">Cancel</button>
        </span>
    <?php endif; ?>
</div>
</form>

<form method="post" action="pluscities_research_save.php" id="pc-research-form">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="client_id" value="<?= h($clientIdFilter) ?>">
    <input type="hidden" name="city" value="<?= h($filterCity) ?>">
    <input type="hidden" name="service" value="<?= h($filterService) ?>">
    <input type="hidden" name="mode" id="pc-research-mode" value="auto">
    <div class="pc-bulk-bar" style="flex-wrap:wrap;background:#f8fafc;border:1px solid var(--pc-line,#e2e8f2);border-radius:10px;padding:10px 12px;margin-bottom:4px;">
        <strong style="font-size:.82rem;">Cities:</strong>
        <button type="submit" class="btn-sm-outline pc-cities-action-btn" id="pc-research-submit-btn" disabled>Research (<span id="pc-research-count">0</span>)</button>
        <label style="font-size:.78rem;color:var(--pc-muted,#52607a);display:flex;align-items:center;gap:4px;">
            <input type="checkbox" name="force" value="1" class="pc-cities-action-btn"> Re-research even if already done
        </label>
    </div>
    <p style="color:var(--pc-muted,#52607a);font-size:.76rem;margin:0 0 6px;">
        Check one or more cities below (not pages), click Research — it auto-finds an official source for every
        topic and skips whatever's already researched. Research is city-scoped and shared: once a city's topic is
        researched, every client/page for that city benefits, not just the ones shown here.
    </p>
    <details style="margin-bottom:12px;">
        <summary style="cursor:pointer;font-size:.78rem;color:var(--pc-muted,#52607a);">Advanced: research one specific topic with my own source</summary>
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px;">
            <select name="topic" id="pc-research-topic" style="font-size:.82rem;padding:5px 8px;">
                <?php foreach ($pcResearchTopicLabels as $topicKey => $topicLabel): ?>
                    <option value="<?= h($topicKey) ?>"><?= h($topicLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="url" name="source_url" id="pc-research-source-url" placeholder="Official source URL" style="font-size:.82rem;padding:5px 8px;min-width:240px;">
            <input type="text" name="claim_hint" id="pc-research-hint" placeholder="What claim are we looking for?" style="font-size:.82rem;padding:5px 8px;min-width:220px;flex:1;">
        </div>
        <p style="color:var(--pc-muted,#52607a);font-size:.74rem;margin:6px 0 0;">
            Filling these in and clicking Research above uses this exact topic/source/claim for every city checked,
            instead of auto-finding a source for every topic. Leave blank to use the simple auto mode.
        </p>
    </details>
</form>

<table class="pc-pages-table">
<thead><tr>
    <th style="width:28px;"></th>
    <th class="pc-th-left">Page</th>
    <th>Researched</th><th>Written</th><th>Validated</th><th>Approved</th><th>Published</th><th>Live</th>
</tr></thead>
<tbody>
<?php $i = 0; foreach ($rowsByCity as $cityId => $cityRows): ?>
    <tr class="pc-city-group-row">
        <td><input type="checkbox" name="city_ids[]" value="<?= h($cityId) ?>" form="pc-research-form" class="pc-city-check"></td>
        <td class="pc-td-left" style="font-weight:700;"><?= h($cityId) ?></td>
        <td><span class="pc-dot <?= ($cityResearched[$cityId] ?? false) ? 'on' : '' ?>" title="Researched means a real active fact card exists for this city — not just that it has some dataset."></span></td>
        <td colspan="5"></td>
    </tr>
    <?php foreach ($cityRows as $r): $p = $r['page']; $d = $r['dots']; $i++; ?>
    <tr>
        <td><input type="checkbox" name="page_ids[]" form="pc-pages-form" value="<?= h($p['page_id']) ?>" class="pc-row-check" data-validated="<?= $d['validated'] ? '1' : '0' ?>"></td>
        <td class="pc-td-left" style="padding-left:24px;">
            <a class="pc-page-link" href="pluscities_page.php?page_id=<?= h($p['page_id']) ?>"><?= h($r['client']['identity']['business_name'] ?? $p['client_id']) ?> — <?= h($p['service_key']) ?></a>
            <?php if ($d['unpublished']): ?><span class="pc-unpublished-pill">Unpublished</span><?php endif; ?>
        </td>
        <td><span class="pc-dot <?= $d['researched'] ? 'on' : '' ?>"></span></td>
        <td><span class="pc-dot <?= $d['written'] ? 'on' : '' ?>"></span></td>
        <td style="position:relative;">
            <?php if ($d['validated']): ?>
                <span class="pc-dot on"></span>
            <?php else: ?>
                <button type="button" class="pc-dot-btn" onclick="document.getElementById('pc-pop-<?= $i ?>').classList.toggle('open')">
                    <span class="pc-dot fail"></span>
                </button>
                <div class="pc-popover" id="pc-pop-<?= $i ?>">
                    <?php if (!$r['validation_current']): ?>
                        <div>Validation is stale — content changed since it last ran.</div>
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
        <td><span class="pc-dot <?= $d['approved'] ? 'on' : '' ?>"></span></td>
        <td><span class="pc-dot <?= $d['published'] ? 'on' : '' ?>"></span></td>
        <td><span class="pc-dot <?= $d['live'] ? 'on' : ($d['unpublished'] ? 'fail' : '') ?>" <?= $d['unpublished'] ? 'title="Unpublished — was live, pulled down"' : '' ?>></span></td>
    </tr>
    <?php endforeach; ?>
<?php endforeach; ?>
</tbody>
</table>

<script>
(function () {
    var cityBoxes = document.querySelectorAll('.pc-city-check');
    var countEl = document.getElementById('pc-research-count');
    var submitBtn = document.getElementById('pc-research-submit-btn');
    function refreshResearchCount() {
        var n = document.querySelectorAll('.pc-city-check:checked').length;
        countEl.textContent = n;
        submitBtn.disabled = (n === 0);
    }
    cityBoxes.forEach(function (b) { b.addEventListener('change', refreshResearchCount); });
    refreshResearchCount();

    // Pages and Cities are mutually exclusive selections — checking any page
    // row disables every city checkbox (and the Cities: bar) until every
    // page is unchecked again, and vice versa. Prevents the confusing case
    // of having both a page and a city selected at once, which used to be
    // technically possible (each submits to its own separate form) but never
    // made sense as a combined action.
    var rowBoxes = document.querySelectorAll('.pc-row-check');
    var selectAllPages = document.getElementById('pc-select-all-pages');
    var selectAllCities = document.getElementById('pc-select-all-cities');
    var pagesActionEls = document.querySelectorAll('.pc-pages-action-btn');
    var citiesActionEls = document.querySelectorAll('.pc-cities-action-btn');

    function refreshMode() {
        var anyPages = Array.prototype.some.call(rowBoxes, function (b) { return b.checked; });
        var anyCities = Array.prototype.some.call(cityBoxes, function (b) { return b.checked; });
        var mode = anyPages ? 'pages' : (anyCities ? 'cities' : 'none');

        cityBoxes.forEach(function (b) { b.disabled = (mode === 'pages'); });
        rowBoxes.forEach(function (b) { b.disabled = (mode === 'cities'); });
        selectAllCities.disabled = (mode === 'pages');
        selectAllPages.disabled = (mode === 'cities');
        if (mode !== 'cities') selectAllCities.checked = false;
        if (mode !== 'pages') selectAllPages.checked = false;
        pagesActionEls.forEach(function (el) { el.disabled = (mode === 'cities'); });
        citiesActionEls.forEach(function (el) { el.disabled = (mode === 'pages'); });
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
    refreshMode();

    // Light default claim-hint per topic, for the 6 topics real pages
    // actually use today — editable afterward, never overwrites something
    // you already typed yourself.
    var hintDefaults = {
        permits: 'What permit or inspection is required for this kind of work in this city?',
        hoa: 'What HOA or homeowner-association rules commonly apply to this kind of work here?',
        seasons: 'What seasonal pattern (weather, timing) affects this kind of work in this city?',
        hazards: 'What real local hazard or risk factor is relevant to this kind of work here?',
        neighborhoods: 'What real neighborhood or area fact is relevant to this kind of work here?',
        utilities: 'What utility provider or setup fact is relevant to this kind of work here?'
    };
    var topicSelect = document.getElementById('pc-research-topic');
    var hintInput = document.getElementById('pc-research-hint');
    topicSelect.addEventListener('change', function () {
        if (hintInput.value.trim() === '' && hintDefaults[topicSelect.value]) {
            hintInput.value = hintDefaults[topicSelect.value];
        }
    });

    var sourceUrlInput = document.getElementById('pc-research-source-url');
    var modeField = document.getElementById('pc-research-mode');
    document.getElementById('pc-research-form').addEventListener('submit', function (e) {
        var n = document.querySelectorAll('.pc-city-check:checked').length;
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
})();
function pcOpenDeleteConfirm() {
    if (!document.querySelectorAll('.pc-row-check:checked').length) {
        alert('Select at least one page first.');
        return;
    }
    document.getElementById('pc-delete-btn').style.display = 'none';
    document.getElementById('pc-delete-confirm').style.display = 'inline-flex';
}
function pcCancelDeleteConfirm() {
    document.getElementById('pc-delete-confirm').style.display = 'none';
    document.getElementById('pc-delete-btn').style.display = 'inline-block';
    document.getElementById('pc-delete-confirm-input').value = '';
    document.getElementById('pc-delete-confirm-btn').disabled = true;
}
(function () {
    var form = document.getElementById('pc-pages-form');
    if (!form) return;

    var deleteInput = document.getElementById('pc-delete-confirm-input');
    if (deleteInput) {
        deleteInput.addEventListener('input', function () {
            document.getElementById('pc-delete-confirm-btn').disabled = (deleteInput.value !== 'DELETE');
        });
    }

    form.addEventListener('submit', function (e) {
        var action = e.submitter ? e.submitter.value : '';
        if (action === 'delete') {
            if (!deleteInput || deleteInput.value !== 'DELETE') { e.preventDefault(); return; }
            var n = document.querySelectorAll('.pc-row-check:checked').length;
            if (!confirm('Permanently delete ' + n + ' page(s)? This cannot be undone.')) e.preventDefault();
            return;
        }
        if (action !== 'approve' && action !== 'publish') return;
        var failing = 0;
        document.querySelectorAll('.pc-row-check:checked').forEach(function (cb) {
            if (cb.dataset.validated === '0') failing++;
        });
        if (failing > 0) {
            var verb = action === 'approve' ? 'Approve' : 'Publish';
            var ok = confirm(failing + ' of the selected page(s) are currently failing validation and will be skipped — ' + verb + ' the rest anyway?');
            if (!ok) e.preventDefault();
        }
    });
})();
</script>

<?php endif; ?>
<?php endif; ?>
<?php lpc_admin_close(); ?>
