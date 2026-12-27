<?php
/**
 * admin/pluscities_page_add.php — adds page(s) to an EXISTING client. Did not
 * exist anywhere before 2026-11-22: `pluscities_create_page()` had exactly
 * one call site in the whole admin tree (client creation's hardcoded first
 * page) — there was no way to add city #2, #3, #4+ for a real agency at all.
 * See project_lpc_to_pluscities_migration in memory for the full context.
 *
 * Rebuilt 2026-11-30 to match the New Client wizard's own "one unified
 * city/service picker, defaults decide the blocks" shape (admin/
 * pluscities_clients.php) instead of a single-city/single-service form with
 * its own manual block-topic checkboxes — this screen was the one place
 * still asking "which blocks" page by page. Pick cities (search or "find
 * near an anchor"), pick services, done: every resulting page uses its
 * service's family happy-path blocks automatically, exactly like the bulk
 * wizard path already does for a brand-new client. 1 city x 1 service still
 * creates inline and lands on the page; anything more launches the same
 * detached bulk job + progress screen (admin/pluscities_bulk_progress.php)
 * the wizard already uses — same dispatch rule, same code path
 * (pluscities_bulk_create_pages_launch()), not a second implementation.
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
.pc-city-dropdown{position:absolute;z-index:20;left:0;right:0;top:100%;background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.08);max-height:220px;overflow-y:auto;display:none;}
.pc-city-dropdown.is-open{display:block;}
.pc-city-dropdown-row{padding:7px 10px;font-size:.82rem;cursor:pointer;border-bottom:1px solid #f1f5f9;}
.pc-city-dropdown-row:last-child{border-bottom:none;}
.pc-city-dropdown-row:hover{background:var(--pc-mist,#f4f7fb);}
.pc-city-dropdown-row small{color:var(--pc-muted,#52607a);}
.pc-near-row{display:block;padding:4px 0;font-size:.82rem;}
.pc-near-row small{color:var(--pc-muted,#52607a);}
.pc-selected-chip{display:inline-flex;align-items:center;gap:6px;background:#eef2f7;border-radius:999px;padding:4px 6px 4px 12px;font-size:.82rem;margin:0 6px 6px 0;}
.pc-selected-chip button{border:none;background:#d1d9e6;color:#334155;border-radius:50%;width:18px;height:18px;line-height:1;cursor:pointer;font-size:.74rem;}
#pc-combo-grid-table{border-collapse:collapse;}
#pc-combo-grid-table th,#pc-combo-grid-table td{border:1px solid var(--pc-line,#e2e8f2);padding:6px 10px;font-size:.82rem;text-align:center;}
#pc-combo-grid-table th{background:#f8fafc;font-weight:600;}
#pc-combo-grid-table td.pc-combo-city{text-align:left;font-weight:600;white-space:nowrap;}
#pc-combo-grid-table input[type=checkbox]{accent-color:#16a34a;}
#pc-combo-grid-table .pc-combo-tier{font-weight:400;font-size:.76rem;color:var(--pc-muted,#52607a);}
#pc-combo-grid-table td.pc-combo-overridden{background:#fff7ed;}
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
    $alwaysBlocks = array_merge($niche['always_city_blocks'] ?? [], $niche['always_service_blocks'] ?? []);
    $happyBlocks  = array_merge($niche['happy_path_city_blocks'] ?? [], $niche['happy_path_service_blocks'] ?? []);

    $pcCatalog = [];
    foreach (platform_info_city_page_blocks_data() as $pcCatSection) {
        foreach ($pcCatSection['rows'] as $pcCatRow) {
            if (!empty($pcCatRow['slug'])) $pcCatalog[$pcCatRow['slug']] = $pcCatRow;
        }
    }
?>
<?php pluscities_client_subtabs($clientId, 'page_add'); ?>
<div class="pc-card">
    <h3 style="margin-top:0;">Add Page — <?= h($client['identity']['business_name'] ?? $clientId) ?></h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">Niche: <?= h($client['niche_id']) ?></p>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        <?php if ($alwaysBlocks): ?>Always included: <?= h(implode(', ', array_map(fn($s) => $pcCatalog[$s]['block'] ?? $s, $alwaysBlocks))) ?>.<?php endif; ?>
        <?php if ($happyBlocks): ?> Plus the recommended default topics: <?= h(implode(', ', array_map(fn($s) => $pcCatalog[$s]['block'] ?? $s, $happyBlocks))) ?>.<?php endif; ?>
        Every page this creates uses this same set automatically — pick cities and services below, nothing else to choose.
    </p>

    <script>
    // City-size tier defaults for this niche — see includes/pluscities_niche_
    // library.php's pluscities_city_tier_default_services() for the server-
    // side source of truth this mirrors (kept in sync by hand; no shared
    // runtime between PHP and this inline script). smallMax/largeMin null
    // means tiering is off for this niche — every service stays checked by
    // default, unchanged from before this existed.
    var pcCityTiers = <?= json_encode([
        'smallMax' => $niche['city_tier_small_max'] ?? null,
        'largeMin' => $niche['city_tier_large_min'] ?? null,
        'smallServices' => $niche['city_tier_small_services'] ?? [],
        'mediumServices' => $niche['city_tier_medium_services'] ?? [],
    ]) ?>;
    // Services Offered (admin/pluscities_business_info.php) — a second,
    // independent filter on top of the city-tier default above: this
    // specific client's real offerings, same list regardless of city size.
    // Empty means "never configured yet" (every existing client defaults to
    // offering everything, see admin/pluscities_clients_save.php) — treated
    // as "no filter" rather than "offers nothing," so this never silently
    // hides every checkbox for a client nobody's curated this for yet.
    var pcClientServices = <?= json_encode($client['services'] ?? []) ?>;
    // Single source of truth for both "what's checked by default" and "why,
    // in plain words" — the grid label and the actual default-service logic
    // below must never describe two different reasons for the same city.
    function pcCityTierInfo(population) {
        if (pcCityTiers.smallMax == null && pcCityTiers.largeMin == null) return null; // tiering off for this niche
        if (population == null) return { tier: 'Small', reason: 'no population on file' };
        if (pcCityTiers.smallMax != null && population <= pcCityTiers.smallMax) return { tier: 'Small', reason: 'pop. ' + population.toLocaleString() };
        if (pcCityTiers.largeMin != null && population >= pcCityTiers.largeMin) return { tier: 'Large', reason: 'pop. ' + population.toLocaleString() };
        return { tier: 'Medium', reason: 'pop. ' + population.toLocaleString() };
    }
    function pcCityTierDefaultServices(population, allSlugs) {
        var info = pcCityTierInfo(population);
        var tierPicked = (!info || info.tier === 'Large') ? allSlugs
            : allSlugs.filter(function(s) {
                var picked = info.tier === 'Small' ? pcCityTiers.smallServices : pcCityTiers.mediumServices;
                return picked.indexOf(s) !== -1;
            });
        // Second filter: this client's real offered services, same for every
        // city regardless of tier. Empty list = not configured yet = no filter.
        if (!pcClientServices.length) return tierPicked;
        return tierPicked.filter(function(s) { return pcClientServices.indexOf(s) !== -1; });
    }
    </script>

    <form method="post" action="pluscities_page_add_save.php" class="pc-form-row" id="pc-page-add-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">

        <div class="fg"><label>Drive minutes from hub</label><input type="number" name="drive_minutes" min="0" value="15"></div>

        <div class="pc-section-label" style="flex-basis:100%;">Pick cities <span style="color:#dc2626;">*</span></div>
        <div style="flex-basis:100%;background:#f8fafc;border:1px solid var(--pc-line,#e2e8f2);border-radius:10px;padding:14px 16px;margin-bottom:4px;">
            <div class="fg" style="max-width:320px;position:relative;">
                <label>Search for a city</label>
                <input type="text" id="pc-city-search" placeholder="Start typing a city name…" autocomplete="off">
                <div id="pc-city-search-results" class="pc-city-dropdown"></div>
            </div>

            <details style="margin-top:12px;">
                <summary style="cursor:pointer;font-size:.84rem;font-weight:600;">Find cities near an anchor</summary>
                <div style="margin-top:8px;">
                    <div class="fg" style="max-width:320px;position:relative;">
                        <label>Anchor city</label>
                        <input type="text" id="pc-anchor-search" placeholder="Start typing a city name…" autocomplete="off">
                        <div id="pc-anchor-search-results" class="pc-city-dropdown"></div>
                    </div>
                    <div id="pc-anchor-selected" style="font-size:.84rem;margin:6px 0;color:var(--pc-muted,#52607a);"></div>
                    <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
                        <div class="fg" style="max-width:140px;"><label>Within (miles)</label>
                            <input type="number" id="pc-anchor-radius" value="25" min="1" max="200"></div>
                        <button type="button" class="btn-sm-outline" id="pc-anchor-find-btn" disabled>Find nearby cities</button>
                    </div>
                    <div id="pc-anchor-results" style="margin-top:10px;max-height:260px;overflow-y:auto;"></div>
                    <button type="button" class="btn-sm-outline" id="pc-anchor-add-btn" style="margin-top:8px;display:none;">Add checked cities</button>
                </div>
            </details>

            <div style="font-size:.74rem;text-transform:uppercase;letter-spacing:.04em;color:#52607a;margin:14px 0 4px;">Selected cities</div>
            <div id="pc-selected-cities"></div>
            <p id="pc-no-cities" style="color:var(--pc-muted,#52607a);font-size:.82rem;margin:4px 0 0;">No cities added yet.</p>
        </div>
        <textarea name="cities" id="pc-bulk-cities" style="display:none;"></textarea>

        <div class="pc-section-label" style="flex-basis:100%;">Pick services <span style="color:#dc2626;">*</span></div>
        <div style="flex-basis:100%;margin-bottom:4px;">
            <label style="display:block;padding:3px 0 6px;font-size:.84rem;font-weight:600;border-bottom:1px solid #f1f5f9;margin-bottom:4px;">
                <input type="checkbox" id="pc-service-select-all">
                Select all
            </label>
            <?php foreach ($niche['services'] ?? [] as $svc):
                // Real resolved photo this client's page will actually get — same
                // priority chain the page itself renders with (pluscities_resolve_
                // service_image_url() first, pluscities_resolve_image_url()'s
                // niche-wide 'hero' slot as the fallback a caller is responsible
                // for, per that function's own doc comment). Preview only — no
                // upload/override here, by design: a client's own upload already
                // has a real screen (Photos), and the per-service/niche-wide
                // defaults already have one too (Niche Library) — a third place to
                // upload would make "where do I actually fix this" less clear, not
                // more. The link below always points to whichever of those two
                // screens actually controls the photo being shown — there is NO
                // per-client per-service upload anywhere in this admin today (only
                // niche-wide slots get a client override), so a per-service photo
                // is only ever fixable in Niche Library, never here.
                $svcPhoto = pluscities_resolve_service_image_url($client, $niche, $svc['slug']);
                if ($svcPhoto !== null) {
                    $photoUrl = $svcPhoto;
                    $changeUrl = 'pluscities_niches.php?edit_niche=' . urlencode($client['niche_id'] ?? '');
                    $changeLabel = "Change this service's photo (affects every client in this niche) →";
                } else {
                    $photoUrl = pluscities_resolve_image_url($client, $niche, 'hero');
                    $changeUrl = !empty($client['images']['hero']['uploaded_path']) ? null : 'pluscities_photos.php?client_id=' . urlencode($clientId);
                    $changeLabel = "Change this client's photo →";
                }
            ?>
                <label style="display:flex;align-items:center;gap:8px;padding:4px 0;font-size:.84rem;">
                    <input type="checkbox" class="pc-service-cb" name="services[]" value="<?= h($svc['slug']) ?>" data-label="<?= h($svc['label'] ?? $svc['slug']) ?>">
                    <?php if ($photoUrl): ?>
                        <img src="<?= h($photoUrl) ?>" alt="" style="width:32px;height:24px;object-fit:cover;border-radius:4px;border:1px solid var(--pc-line,#e2e8f2);flex-shrink:0;">
                    <?php else: ?>
                        <span style="width:32px;height:24px;border-radius:4px;background:#f1f5f9;flex-shrink:0;" title="No photo set anywhere for this service yet"></span>
                    <?php endif; ?>
                    <span style="flex:1;">
                        <?= h($svc['label'] ?? $svc['slug']) ?>
                        <?php if (!empty($svc['main'])): ?>
                            <span style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;color:#1e3a5f;background:#eef2f7;border-radius:8px;padding:1px 6px;margin-left:4px;" title="The niche's flagship service — gets a larger page recipe (more blocks, more words) than every other service">Main</span>
                        <?php endif; ?>
                        <?php if (!empty($svc['primary_keyword'])): ?>
                            <div style="font-size:.74rem;color:var(--pc-muted,#52607a);font-weight:400;">
                                target: &quot;<?= h($svc['primary_keyword']) ?>&quot;
                                — <a href="pluscities_niches.php?edit_niche=<?= h(urlencode($client['niche_id'] ?? '')) ?>" target="_blank">change →</a>
                            </div>
                        <?php endif; ?>
                    </span>
                    <?php if ($changeUrl): ?>
                        <a href="<?= h($changeUrl) ?>" target="_blank" style="font-size:.74rem;color:var(--pc-muted,#52607a);white-space:nowrap;"><?= h($changeLabel) ?></a>
                    <?php endif; ?>
                </label>
            <?php endforeach; ?>
        </div>

        <div id="pc-combo-grid-wrap" style="flex-basis:100%;display:none;margin-bottom:10px;">
            <div class="pc-section-label" style="margin:0 0 4px;">Fine-tune which city × service combinations to build</div>
            <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
                Pre-checked by the niche's City Size Tiers when it has them configured (see each city's
                label above), otherwise fully checked — every box stays yours to change by hand either way.
            </p>
            <div style="overflow-x:auto;"><table id="pc-combo-grid-table"></table></div>
        </div>
        <textarea name="excluded_combos" id="pc-excluded-combos" style="display:none;"></textarea>

        <div id="pc-combo-hint" style="flex-basis:100%;font-size:.78rem;color:#6b7280;margin:0 0 8px;"></div>

        <div style="flex-basis:100%;">
            <button type="submit" class="btn-open">Create Page(s)</button>
        </div>
    </form>
</div>
<script>
(function() {
    var comboHintEl = document.getElementById('pc-combo-hint');
    // Per-combo exclusion grid (step 6, docs/pluscities-block-library-
    // redesign.md) — keyed "cityId|serviceSlug", only ever holds combos a
    // human explicitly unchecked. Starts empty (today's full-cross-product
    // behavior, unchanged) and is pruned to currently-selected city/service
    // pairs on every rebuild so a removed city/service can never leave a
    // stale exclusion silently affecting a future, unrelated combo.
    var excludedCombos = new Set();
    // Every combo this function has ever assigned a city-size-tier default
    // to, mapped to what that default actually was (true = tier default
    // excludes it) — so a later rebuild (triggered by picking another city/
    // service) never re-decides, and silently overwrites, a combo a human
    // already toggled by hand (the Map's keys double as "already decided").
    // Also doubles as the baseline for the "manually changed from the
    // default" marker below — a tier default is a one-time starting point
    // per combo, not something recomputed every rebuild.
    var tierDefaultExcluded = new Map();
    var gridWrapEl   = document.getElementById('pc-combo-grid-wrap');
    var gridTableEl  = document.getElementById('pc-combo-grid-table');
    var excludedField = document.getElementById('pc-excluded-combos');

    function comboKey(cityId, svcSlug) { return cityId + '|' + svcSlug; }
    function syncExcludedField() { excludedField.value = Array.from(excludedCombos).join('\n'); }

    function checkedServices() {
        return Array.prototype.slice.call(document.querySelectorAll('.pc-service-cb:checked'))
            .map(function(cb) { return { slug: cb.value, label: cb.dataset.label }; });
    }

    function rebuildComboGrid() {
        var services = checkedServices();
        var cities = selectedCities;
        var validKeys = new Set();
        cities.forEach(function(c) { services.forEach(function(s) { validKeys.add(comboKey(c.id, s.slug)); }); });

        // Seed each genuinely-new combo's starting state from the niche's city-
        // size tiers before the table renders — still just a default; the
        // checkbox below remains fully togglable, same as any manually-set
        // exclusion. Never touches a combo already decided once (see
        // tierDefaultExcluded's own comment above).
        var allServiceSlugs = services.map(function(s) { return s.slug; });
        cities.forEach(function(c) {
            var defaultSlugs = pcCityTierDefaultServices(c.population, allServiceSlugs);
            services.forEach(function(s) {
                var key = comboKey(c.id, s.slug);
                if (tierDefaultExcluded.has(key)) return;
                var isExcludedByDefault = defaultSlugs.indexOf(s.slug) === -1;
                tierDefaultExcluded.set(key, isExcludedByDefault);
                if (isExcludedByDefault) excludedCombos.add(key);
            });
        });
        Array.from(excludedCombos).forEach(function(k) { if (!validKeys.has(k)) excludedCombos.delete(k); });
        // A removed-then-re-added city/service must get a FRESH tier default,
        // not inherit whatever its combo happened to be decided as last time
        // (e.g. excluded while part of an earlier, different selection) —
        // pruned the same way excludedCombos is, for the same reason.
        Array.from(tierDefaultExcluded.keys()).forEach(function(k) { if (!validKeys.has(k)) tierDefaultExcluded.delete(k); });

        if (cities.length < 1 || services.length < 1 || cities.length * services.length <= 1) {
            gridWrapEl.style.display = 'none';
            gridTableEl.innerHTML = '';
            return;
        }
        gridWrapEl.style.display = 'block';
        var html = '<thead><tr><th></th>' + services.map(function(s) { return '<th>' + s.label.replace(/</g, '&lt;') + '</th>'; }).join('') + '</tr></thead><tbody>';
        cities.forEach(function(c) {
            var tierInfo = pcCityTierInfo(c.population);
            var tierLabel = tierInfo ? ' <span class="pc-combo-tier">— ' + tierInfo.tier + ' (' + tierInfo.reason + ')</span>' : '';
            html += '<tr><td class="pc-combo-city">' + (c.city + ', ' + c.ss).replace(/</g, '&lt;') + tierLabel + '</td>';
            services.forEach(function(s) {
                var key = comboKey(c.id, s.slug);
                var checked = !excludedCombos.has(key);
                var defaultChecked = !tierDefaultExcluded.get(key);
                var overridden = checked !== defaultChecked;
                html += '<td' + (overridden ? ' class="pc-combo-overridden" title="Manually changed from the default"' : '') + '>'
                    + '<input type="checkbox" class="pc-combo-cb" data-key="' + key + '" ' + (checked ? 'checked' : '') + '></td>';
            });
            html += '</tr>';
        });
        html += '</tbody>';
        gridTableEl.innerHTML = html;
        gridTableEl.querySelectorAll('.pc-combo-cb').forEach(function(cb) {
            cb.addEventListener('change', function() {
                var key = cb.dataset.key;
                if (cb.checked) excludedCombos.delete(key); else excludedCombos.add(key);
                // Live-update the "manually changed" marker on this one cell —
                // no full rebuild needed, same comparison rebuildComboGrid()
                // itself does at render time.
                var cell = cb.closest('td');
                var overridden = cb.checked === tierDefaultExcluded.get(key);
                cell.classList.toggle('pc-combo-overridden', overridden);
                cell.title = overridden ? 'Manually changed from the default' : '';
                syncExcludedField();
                refreshComboCountText();
            });
        });
        syncExcludedField();
    }

    function refreshComboCountText() {
        var serviceCount = document.querySelectorAll('.pc-service-cb:checked').length;
        var cityCount = selectedCities.length;
        if (!cityCount || !serviceCount) {
            comboHintEl.textContent = '';
            return;
        }
        var raw = cityCount * serviceCount;
        var n = raw - excludedCombos.size;
        comboHintEl.textContent = 'This creates ' + n + ' page' + (n === 1 ? '' : 's')
            + (excludedCombos.size ? ' (' + raw + ' minus ' + excludedCombos.size + ' excluded combo' + (excludedCombos.size === 1 ? '' : 's') + ')' : ' (' + cityCount + ' cit' + (cityCount === 1 ? 'y' : 'ies') + ' × ' + serviceCount + ' service' + (serviceCount === 1 ? '' : 's') + ')')
            + ', each using the default blocks above' + (raw === 1 ? '.' : ' — built as a background job with live progress.');
    }

    function updateCombo() {
        rebuildComboGrid();
        refreshComboCountText();
    }
    var serviceBoxes = document.querySelectorAll('.pc-service-cb');
    serviceBoxes.forEach(function(b) { b.addEventListener('change', updateCombo); });

    var selectAllEl = document.getElementById('pc-service-select-all');
    selectAllEl.addEventListener('change', function() {
        serviceBoxes.forEach(function(b) { b.checked = selectAllEl.checked; });
        updateCombo();
    });
    serviceBoxes.forEach(function(b) {
        b.addEventListener('change', function() {
            selectAllEl.checked = Array.prototype.every.call(serviceBoxes, function(x) { return x.checked; });
        });
    });

    // ---- City picker: search-and-add, or "find cities near an anchor" ----
    // Same mechanism as the New Client wizard's own city picker (admin/
    // pluscities_clients.php) — one hidden `cities` field, same two read-only
    // GET actions on pluscities_clients_save.php (search_cities/cities_near),
    // not a second implementation of the lookup.
    var selectedCities = []; // [{id, city, ss}]
    var citiesField      = document.getElementById('pc-bulk-cities');
    var selectedCitiesEl = document.getElementById('pc-selected-cities');
    var noCitiesEl       = document.getElementById('pc-no-cities');

    function syncHiddenFields() {
        citiesField.value = selectedCities.map(function(c) { return c.id; }).join('\n');
    }
    function renderSelected() {
        selectedCitiesEl.innerHTML = '';
        selectedCities.forEach(function(c) {
            var chip = document.createElement('span');
            chip.className = 'pc-selected-chip';
            chip.textContent = c.city + ', ' + c.ss + ' ';
            var rm = document.createElement('button');
            rm.type = 'button'; rm.textContent = '×'; rm.title = 'Remove';
            rm.addEventListener('click', function() { removeCity(c.id); });
            chip.appendChild(rm);
            selectedCitiesEl.appendChild(chip);
        });
        noCitiesEl.style.display = selectedCities.length ? 'none' : 'block';
        syncHiddenFields();
        updateCombo();
    }
    function addCity(c) {
        if (selectedCities.some(function(s) { return s.id === c.id; })) return;
        selectedCities.push({id: c.id, city: c.city, ss: c.ss, population: c.population != null ? Number(c.population) : null});
        renderSelected();
    }
    function removeCity(id) {
        selectedCities = selectedCities.filter(function(c) { return c.id !== id; });
        renderSelected();
    }

    function citySearchDropdown(inputEl, dropdownEl, onPick) {
        var timer = null;
        inputEl.addEventListener('input', function() {
            clearTimeout(timer);
            var q = inputEl.value.trim();
            if (q.length < 2) { dropdownEl.classList.remove('is-open'); dropdownEl.innerHTML = ''; return; }
            timer = setTimeout(function() {
                fetch('pluscities_clients_save.php?action=search_cities&q=' + encodeURIComponent(q) + '&limit=10')
                    .then(function(r) { return r.json(); })
                    .then(function(rows) {
                        dropdownEl.innerHTML = '';
                        if (!rows || !rows.length) { dropdownEl.classList.remove('is-open'); return; }
                        rows.forEach(function(row) {
                            var rowEl = document.createElement('div');
                            rowEl.className = 'pc-city-dropdown-row';
                            rowEl.innerHTML = row.city + ', ' + row.ss + ' <small>pop. ' + Number(row.population).toLocaleString() + '</small>';
                            rowEl.addEventListener('click', function() {
                                onPick(row);
                                dropdownEl.classList.remove('is-open');
                                dropdownEl.innerHTML = '';
                            });
                            dropdownEl.appendChild(rowEl);
                        });
                        dropdownEl.classList.add('is-open');
                    }).catch(function() {});
            }, 250);
        });
        document.addEventListener('click', function(e) {
            if (e.target !== inputEl) { dropdownEl.classList.remove('is-open'); }
        });
    }

    citySearchDropdown(
        document.getElementById('pc-city-search'),
        document.getElementById('pc-city-search-results'),
        function(row) {
            addCity(row);
            document.getElementById('pc-city-search').value = '';
        }
    );

    var anchor = null; // {id, city, ss, lat, lng}
    var anchorFindBtn = document.getElementById('pc-anchor-find-btn');
    var anchorAddBtn  = document.getElementById('pc-anchor-add-btn');
    var anchorResults = document.getElementById('pc-anchor-results');
    citySearchDropdown(
        document.getElementById('pc-anchor-search'),
        document.getElementById('pc-anchor-search-results'),
        function(row) {
            anchor = row;
            document.getElementById('pc-anchor-search').value = '';
            document.getElementById('pc-anchor-selected').textContent = 'Anchor: ' + row.city + ', ' + row.ss;
            anchorFindBtn.disabled = false;
        }
    );
    anchorFindBtn.addEventListener('click', function() {
        if (!anchor) return;
        anchorFindBtn.disabled = true; anchorFindBtn.textContent = 'Finding…';
        fetch('pluscities_clients_save.php?action=cities_near&lat=' + encodeURIComponent(anchor.lat)
            + '&lng=' + encodeURIComponent(anchor.lng) + '&limit=50')
            .then(function(r) { return r.json(); })
            .then(function(rows) {
                anchorFindBtn.disabled = false; anchorFindBtn.textContent = 'Find nearby cities';
                var miles = parseFloat(document.getElementById('pc-anchor-radius').value) || 25;
                var within = (rows || []).filter(function(row) { return row.distance_km <= miles * 1.60934; });
                anchorResults.innerHTML = '';
                if (!within.length) {
                    anchorResults.innerHTML = '<p style="font-size:.82rem;color:var(--pc-muted,#52607a);">No cities found within ' + miles + ' miles.</p>';
                    anchorAddBtn.style.display = 'none';
                    return;
                }
                within.forEach(function(row) {
                    var label = document.createElement('label');
                    label.className = 'pc-near-row';
                    var alreadyIn = selectedCities.some(function(s) { return s.id === row.id; });
                    label.innerHTML = '<input type="checkbox" class="pc-near-cb" ' + (alreadyIn ? 'checked disabled' : '') + '> '
                        + row.city + ', ' + row.ss + ' <small>' + (Math.round(row.distance_km * 0.621371 * 10) / 10) + ' mi, pop. ' + Number(row.population).toLocaleString() + '</small>';
                    label.querySelector('input').dataset.cityJson = JSON.stringify(row);
                    anchorResults.appendChild(label);
                });
                anchorAddBtn.style.display = 'inline-block';
            }).catch(function() {
                anchorFindBtn.disabled = false; anchorFindBtn.textContent = 'Find nearby cities';
            });
    });
    anchorAddBtn.addEventListener('click', function() {
        anchorResults.querySelectorAll('.pc-near-cb:checked:not(:disabled)').forEach(function(cb) {
            addCity(JSON.parse(cb.dataset.cityJson));
        });
    });

    // Confirm before creating — a brief summary so a wrong pick is caught
    // before any page exists, not after.
    document.getElementById('pc-page-add-form').addEventListener('submit', function (e) {
        var citySearchInput = document.getElementById('pc-city-search');
        if (!selectedCities.length) {
            e.preventDefault();
            citySearchInput.setCustomValidity('Pick at least one city.');
            citySearchInput.reportValidity();
            return;
        }
        citySearchInput.setCustomValidity('');
        var serviceCount = document.querySelectorAll('.pc-service-cb:checked').length;
        if (!serviceCount) {
            e.preventDefault();
            var anchorCb = document.querySelector('.pc-service-cb');
            if (anchorCb) { anchorCb.setCustomValidity('Pick at least one service.'); anchorCb.reportValidity(); }
            return;
        }
        var n = selectedCities.length * serviceCount - excludedCombos.size;
        if (!confirm('Create ' + n + ' page' + (n === 1 ? '' : 's') + ' using the default blocks?')) e.preventDefault();
    });
})();
</script>
<?php endif; ?>
<?php lpc_admin_close(); ?>
