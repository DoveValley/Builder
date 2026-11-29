<?php
/**
 * admin/pluscities_page_add.php — adds a page to an EXISTING client. Did not
 * exist anywhere before 2026-11-22: `pluscities_create_page()` had exactly
 * one call site in the whole admin tree (client creation's hardcoded first
 * page) — there was no way to add city #2, #3, #4+ for a real agency at all.
 * See project_lpc_to_pluscities_migration in memory for the full context.
 *
 * Simpler than the client-creation form's picker: this client's niche is
 * already fixed, so only ONE real city-pool is ever resolved/shown here, no
 * multi-niche JS toggling needed the way the create-client form requires.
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

$clientId = $_GET['client_id'] ?? '';
$clients  = pluscities_client_ids_for_current_actor();
$client   = pluscities_actor_can_access_client($clientId) ? ($clients[$clientId] ?? null) : null;

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Add Page — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Add Page');
?>
<style>
.pc-form-row{display:flex;gap:12px;flex-wrap:wrap;margin-top:10px;}
.pc-form-row .fg{flex:1;min-width:180px;}
.pc-form-row label{font-size:.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;}
.pc-form-row input,.pc-form-row select{width:100%;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;font-family:inherit;}
.pc-section-label{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:var(--pc-muted,#52607a);margin:18px 0 2px;}
.pc-city-dropdown{position:absolute;z-index:20;left:0;right:0;top:100%;background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.08);max-height:220px;overflow-y:auto;display:none;}
.pc-city-dropdown.is-open{display:block;}
.pc-city-dropdown-row{padding:7px 10px;font-size:.82rem;cursor:pointer;border-bottom:1px solid #f1f5f9;}
.pc-city-dropdown-row:last-child{border-bottom:none;}
.pc-city-dropdown-row:hover{background:var(--pc-mist,#f4f7fb);}
.pc-city-dropdown-row small{color:var(--pc-muted,#52607a);}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if (!$client): ?>
    <div class="lpc-empty"><h2>Client not found</h2><p>No client with id <code><?= h($clientId) ?></code> (or you don't have access to it).</p></div>
<?php else:
    $niche = pluscities_niche_resolved($client['niche_id'] ?? '');
    if (!$niche) {
        echo '<div class="alert alert-error">This client\'s niche ("' . h($client['niche_id'] ?? '') . '") has no real blueprint — cannot add a page until one exists.</div>';
        lpc_admin_close();
        exit;
    }
    // Both $niche['city_blocks'] and $niche['service_blocks'] already
    // exclude their family's always-on blocks — pluscities_niche_resolved()
    // subtracts them before this ever sees the pool
    // (includes/pluscities_niche_library.php).
    $cityPool    = $niche['city_blocks'] ?? [];
    $servicePool = $niche['service_blocks'] ?? [];
    $alwaysBlocks = array_merge($niche['always_city_blocks'] ?? [], $niche['always_service_blocks'] ?? []);

    $pcCatalog = [];
    foreach (platform_info_city_page_blocks_data() as $pcCatSection) {
        foreach ($pcCatSection['rows'] as $pcCatRow) {
            if (!empty($pcCatRow['slug'])) $pcCatalog[$pcCatRow['slug']] = $pcCatRow;
        }
    }

    // Pick order: Recommended (the family's happy-path picks, pre-checked)
    // first, then Optional — shuffled within Optional only, so a fixed
    // catalog order plus a hard pick-cap doesn't starve whatever sits near
    // the end of a long list regardless of real value (confirmed live:
    // before_the_tech_arrives picked on just 1 of 21 real pages).
    // pluscities_render_pool_picker() (includes/pluscities_block_catalog.php)
    // does the actual grouping/shuffling/rendering, shared with the New
    // Client wizard below so the two pickers can't drift apart.
    $happyPathCityBlocks    = $niche['happy_path_city_blocks'] ?? [];
    $happyPathServiceBlocks = $niche['happy_path_service_blocks'] ?? [];
?>
<?php pluscities_client_subtabs($clientId, 'page_add'); ?>
<div class="pc-card">
    <h3 style="margin-top:0;">Add Page — <?= h($client['identity']['business_name'] ?? $clientId) ?></h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">Niche: <?= h($client['niche_id']) ?></p>

    <form method="post" action="pluscities_page_add_save.php" class="pc-form-row" id="pc-page-add-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="hidden" name="city_id" id="pc-page-add-city-id">

        <div class="pc-section-label" style="flex-basis:100%;">Where</div>
        <div class="fg" style="position:relative;">
            <label>City</label>
            <input type="text" id="pc-page-add-city-search" placeholder="Start typing a city name…" autocomplete="off">
            <div id="pc-page-add-city-results" class="pc-city-dropdown"></div>
            <p id="pc-page-add-city-picked" style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;"><em>No city picked yet.</em></p>
        </div>
        <div class="fg"><label>Drive minutes from hub</label><input type="number" name="drive_minutes" min="0" value="15"></div>
        <div class="fg"><label>Service</label>
            <select name="service_key" required>
                <?php foreach ($niche['services'] ?? [] as $svc): ?>
                    <option value="<?= h($svc['slug']) ?>"><?= h($svc['label'] ?? $svc['slug']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php if ($alwaysBlocks): ?>
        <div class="pc-section-label" style="flex-basis:100%;">Always included</div>
        <p style="flex-basis:100%;color:#6b7280;font-size:.8rem;margin:0 0 4px;">
            <?= h(implode(', ', array_map(fn($s) => $pcCatalog[$s]['block'] ?? $s, $alwaysBlocks))) ?>
            — every page gets these automatically, no pick needed.
        </p>
        <?php endif; ?>

        <!-- Driver-authoritative services (docs/pluscities-niche-to-page-architecture.md)
             replace this picker with a read-only qualify/skip summary via JS below —
             both stay in the DOM; only one is ever visible at a time. -->
        <div id="pc-driver-summary" style="flex-basis:100%;display:none;">
            <div class="pc-section-label">Local data drivers for this service</div>
            <div id="pc-driver-summary-body" style="font-size:.86rem;"></div>
        </div>
        <div id="pc-city-pool-picker" style="flex-basis:100%;">
            <div class="pc-section-label">City topics — choose up to <?= (int) min(6, count($cityPool)) ?> of <?= count($cityPool) ?></div>
            <div style="flex-basis:100%;">
                <?= pluscities_render_pool_picker($cityPool, $happyPathCityBlocks, $pcCatalog, 'pc-city-cb', 'city_block_picks') ?>
            </div>
        </div>

        <div class="pc-section-label" style="flex-basis:100%;">Service topics — choose up to <?= (int) min(4, count($servicePool)) ?> of <?= count($servicePool) ?></div>
        <div style="flex-basis:100%;">
            <?= pluscities_render_pool_picker($servicePool, $happyPathServiceBlocks, $pcCatalog, 'pc-service-cb', 'service_block_picks') ?>
        </div>

        <div style="flex-basis:100%;">
            <button type="submit" class="btn-open">Create Page</button>
        </div>
    </form>
</div>
<script>
(function() {
    function enforceMax(selector, max) {
        var boxes = Array.prototype.slice.call(document.querySelectorAll(selector));
        var checkedCount = boxes.filter(function(b) { return b.checked; }).length;
        boxes.forEach(function(b) { if (!b.checked) b.disabled = (checkedCount >= max); });
    }
    var cityBoxes = document.querySelectorAll('.pc-city-cb');
    var cityMax = Math.min(6, cityBoxes.length);
    cityBoxes.forEach(function(b) { b.addEventListener('change', function() { enforceMax('.pc-city-cb', cityMax); }); });

    var serviceBoxes = document.querySelectorAll('.pc-service-cb');
    var serviceMax = Math.min(4, serviceBoxes.length);
    serviceBoxes.forEach(function(b) { b.addEventListener('change', function() { enforceMax('.pc-service-cb', serviceMax); }); });

    // Recommended picks now start pre-checked, so run once on load too —
    // otherwise a family whose happy-path count ever reaches the cap would
    // leave Optional boxes clickable-but-silently-rejected until the first
    // manual toggle.
    enforceMax('.pc-city-cb', cityMax);
    enforceMax('.pc-service-cb', serviceMax);
})();

// City search — was a bare free-text "City ID" field with nothing checking
// it against the real cities table, so a typo created a page tied to a
// nonexistent city_id with no error: Area Map/Climate Chart/City Info/
// Housing Snapshot all silently render blank for it, and the H1 falls back
// to showing the raw slug. This picker only lets you choose a city the
// `cities` table actually has, via the same read-only search endpoint the
// New Client wizard's own city picker already uses
// (pluscities_clients_save.php?action=search_cities, admin/infra/lib/
// cities.php) — no second implementation of the lookup.
(function() {
    var cityIdField = document.getElementById('pc-page-add-city-id');
    var searchInput = document.getElementById('pc-page-add-city-search');
    var resultsEl    = document.getElementById('pc-page-add-city-results');
    var pickedEl     = document.getElementById('pc-page-add-city-picked');
    var pickedLabel  = '';
    var timer = null;

    searchInput.addEventListener('input', function() {
        clearTimeout(timer);
        cityIdField.value = '';
        pickedEl.innerHTML = '<em>No city picked yet.</em>';
        var q = searchInput.value.trim();
        if (q.length < 2) { resultsEl.classList.remove('is-open'); resultsEl.innerHTML = ''; return; }
        timer = setTimeout(function() {
            fetch('pluscities_clients_save.php?action=search_cities&q=' + encodeURIComponent(q) + '&limit=10')
                .then(function(r) { return r.json(); })
                .then(function(rows) {
                    resultsEl.innerHTML = '';
                    if (!rows || !rows.length) { resultsEl.classList.remove('is-open'); return; }
                    rows.forEach(function(row) {
                        var rowEl = document.createElement('div');
                        rowEl.className = 'pc-city-dropdown-row';
                        rowEl.innerHTML = row.city + ', ' + row.ss + ' <small>pop. ' + Number(row.population).toLocaleString() + '</small>';
                        rowEl.addEventListener('click', function() {
                            cityIdField.value = row.id;
                            pickedLabel = row.city + ', ' + row.ss;
                            pickedEl.textContent = 'Picked: ' + pickedLabel;
                            searchInput.value = pickedLabel;
                            resultsEl.classList.remove('is-open');
                            resultsEl.innerHTML = '';
                        });
                        resultsEl.appendChild(rowEl);
                    });
                    resultsEl.classList.add('is-open');
                }).catch(function() {});
        }, 250);
    });
    document.addEventListener('click', function(e) {
        if (e.target !== searchInput) resultsEl.classList.remove('is-open');
    });

    // Driver-authoritative preview (docs/pluscities-niche-to-page-
    // architecture.md) — once both a real city and a service are picked,
    // ask the SAME function pluscities_create_page() itself will consult
    // whether this service's local-fact drivers actually qualify for this
    // city. A LEGACY service (no drivers[] authored for it) shows the
    // normal checkbox picker, unchanged — this only ever replaces it for a
    // service that's opted into the driver model.
    var summaryBox   = document.getElementById('pc-driver-summary');
    var summaryBody  = document.getElementById('pc-driver-summary-body');
    var pickerBox    = document.getElementById('pc-city-pool-picker');
    var serviceSelectEl = document.querySelector('select[name="service_key"]');
    var clientId = <?= json_encode($clientId) ?>;

    function refreshDriverSummary() {
        var svc = serviceSelectEl.value;
        if (!cityIdField.value || !svc) { summaryBox.style.display = 'none'; pickerBox.style.display = ''; return; }
        fetch('pluscities_resolve_drivers_ajax.php?client_id=' + encodeURIComponent(clientId)
            + '&service_key=' + encodeURIComponent(svc) + '&city_id=' + encodeURIComponent(cityIdField.value))
            .then(function(r) { return r.json(); })
            .then(function(plan) {
                if (!plan || plan.legacy) { summaryBox.style.display = 'none'; pickerBox.style.display = ''; return; }
                pickerBox.style.display = 'none';
                summaryBox.style.display = '';
                var html = '';
                (plan.qualifying_drivers || []).forEach(function(k) {
                    html += '<div style="color:#1a7f37;">✓ ' + k + ' — real data found</div>';
                });
                Object.keys(plan.skipped_drivers || {}).forEach(function(k) {
                    html += '<div style="color:#b42318;">✗ ' + k + ' — ' + plan.skipped_drivers[k] + '</div>';
                });
                html += '<p style="margin:8px 0 0;font-weight:600;color:' + (plan.ok ? '#1a7f37' : '#b42318') + ';">'
                    + (plan.ok ? 'This page can be built.' : 'This page cannot be built yet: ' + plan.msg) + '</p>';
                summaryBody.innerHTML = html;
            }).catch(function() {});
    }
    serviceSelectEl.addEventListener('change', refreshDriverSummary);
    var originalCityClickRefresh = refreshDriverSummary;
    resultsEl.addEventListener('click', function() { setTimeout(originalCityClickRefresh, 0); });

    // Confirm before creating — a brief summary so a wrong pick is caught
    // before the page exists, not after. The page itself still lands as a
    // draft (not live), but this is the one chance to catch "wrong city" or
    // "wrong service" before you've got a page to clean up.
    document.getElementById('pc-page-add-form').addEventListener('submit', function (e) {
        if (!cityIdField.value) {
            e.preventDefault();
            searchInput.setCustomValidity('Pick a real city from the dropdown.');
            searchInput.reportValidity();
            return;
        }
        searchInput.setCustomValidity('');
        var serviceSelect = document.querySelector('select[name="service_key"]');
        var serviceLabel = serviceSelect.options[serviceSelect.selectedIndex] ? serviceSelect.options[serviceSelect.selectedIndex].text : serviceSelect.value;
        var cityCount = document.querySelectorAll('.pc-city-cb:checked').length;
        var serviceCount = document.querySelectorAll('.pc-service-cb:checked').length;
        var msg = 'Create this page?\n\n'
            + 'City: ' + pickedLabel + '\n'
            + 'Service: ' + serviceLabel + '\n'
            + 'City topics picked: ' + cityCount + '\n'
            + 'Service topics picked: ' + serviceCount;
        if (!confirm(msg)) e.preventDefault();
    });
})();
</script>
<?php endif; ?>
<?php lpc_admin_close(); ?>
