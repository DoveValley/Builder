<?php
/**
 * admin/pluscities_clients.php — real client create/list for the PlusCities
 * engine. Every client so far (Elite Air HVAC, Lonestar Restoration) was
 * hand-authored as JSON through direct function calls — this is the one
 * missing panel screen that replaces that with a real form, matching
 * everything else in the engine already being driven through the panel
 * (Niche Library, Team, Pages, Photos).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';
// Self-contained lib, safe to require directly per CLAUDE.md's infra/lib/*
// convention — only infra_site_check()/infra_site_verdict() are used below
// (the live, uncached checks), deliberately NOT infra_site_check_cached(),
// which stores results in Site Factory's fleet.db. A live check per page
// load keeps PlusCities' own data out of that database, same separation
// principle pluscities.db itself was already built around.
require_once __DIR__ . '/infra/lib/uptime.php';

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

// Repopulates Step 1/2's plain fields after a rejected submission (see
// admin/pluscities_clients_save.php's 'create' action) — only on an actual
// error, never on a normal page view, so a stale draft can't silently leak
// into an unrelated later visit.
$wizardDraft = ($alert && $alert['type'] === 'error') ? ($_SESSION['pc_wizard_draft'] ?? null) : null;
$wd = fn($name) => h((string) ($wizardDraft[$name] ?? ''));

// Filtered through pluscities_actor_can_access_client(), not just the
// agency-level list, fixed 2026-11-24 — an Agency Editor with a real
// assigned_client_ids list was seeing every client in the agency here, not
// just their own, even though every write action already correctly blocked
// them from touching the ones they weren't assigned. Same pattern already
// proven correct on pluscities_dashboard.php since it was first built.
$allClients = pluscities_client_ids_for_current_actor();
$clients = [];
foreach ($allClients as $cid => $c) {
    if (pluscities_actor_can_access_client($cid)) $clients[$cid] = $c;
}

// Optional single-agency view, reached via the agency workspace's Clients
// tab (pluscities_agency_subtabs() in lpc_admin_layout.php) — super_admin
// only, since an agency_admin/editor is already scoped to their own agency
// regardless. Absent entirely, behaves exactly as before.
$agencyIdFilter = lpc_current_actor_role() === 'super_admin' ? trim((string) ($_GET['agency_id'] ?? '')) : '';
$filterAgency = null;
if ($agencyIdFilter !== '') {
    $filterAgency = lpc_load_agency($agencyIdFilter);
    $clients = array_filter($clients, function ($c) use ($agencyIdFilter) {
        return ($c['agency_id'] ?? '') === $agencyIdFilter;
    });
}

$agencies = lpc_current_actor_role() === 'super_admin' ? lpc_list_agencies() : [lpc_current_actor_agency_id()];
$agencyLabels = [];
foreach ($agencies as $aid) {
    $a = lpc_load_agency($aid);
    $agencyLabels[$aid] = ($a['name'] ?? '') !== '' ? $a['name'] : $aid;
}
$niches   = pluscities_niche_list();
$graceDays = pluscities_platform_settings()['cancellation_grace_days'];

// Block Topics catalog — same single source platform_info.php's own
// documentation page reads, so this real picker and that internal doc page
// can never drift into describing a block differently (2026-11-22, moved
// here from the old LPC admin's picker — see project_lpc_to_pluscities_
// migration in memory for why).
$pcCatalog = [];
foreach (platform_info_city_page_blocks_data() as $pcCatSection) {
    foreach ($pcCatSection['rows'] as $pcCatRow) {
        if (!empty($pcCatRow['slug'])) $pcCatalog[$pcCatRow['slug']] = $pcCatRow;
    }
}
// Both pools are real per-niche data (vary by family) — the niche isn't
// chosen until the agency picks it in the form below, so every real niche's
// pools are resolved up front here (cheap at today's scale) and all of them
// render as hidden groups; JS shows only the one matching the current
// selection. Both $pcNiche['city_blocks'] and $pcNiche['service_blocks']
// already exclude their family's always-on blocks (pluscities_niche_
// resolved() does this) — service pool became family-customizable 2026-11-26,
// same mechanism as city blocks, replacing one global constant shared by
// every niche regardless of business type. Each pool is shuffled so a fixed
// catalog order + hard pick-cap stops starving whatever sits near the end of
// a long list (confirmed live: before_the_tech_arrives picked on just 1 of 21
// real pages).
$pcNichePools = [];
$pcNicheServicePools = [];
$pcNicheAlways = [];
$pcNicheHappyCity = [];
$pcNicheHappyService = [];
$pcNicheServices = [];
$pcNicheCityTiers = [];
$pcNicheLabels = [];
foreach ($niches as $pcNicheId) {
    $pcNiche = pluscities_niche_resolved($pcNicheId);
    if (!$pcNiche) continue;
    $pcNicheLabels[$pcNicheId] = $pcNiche['label'] ?: $pcNicheId;
    $pcNichePools[$pcNicheId] = $pcNiche['city_blocks'] ?? [];
    $pcNicheServicePools[$pcNicheId] = $pcNiche['service_blocks'] ?? [];
    $pcNicheAlways[$pcNicheId] = array_merge($pcNiche['always_city_blocks'] ?? [], $pcNiche['always_service_blocks'] ?? []);
    $pcNicheHappyCity[$pcNicheId] = $pcNiche['happy_path_city_blocks'] ?? [];
    $pcNicheHappyService[$pcNicheId] = $pcNiche['happy_path_service_blocks'] ?? [];
    // Which real page/keyword the first page targets — added 2026-11-26, was
    // previously always hardcoded to services[0] with no agency choice at all.
    // 'photo' resolved against an empty client ([]) since this wizard creates
    // a brand-new client that doesn't exist yet — correctly falls through to
    // the niche-level photo only (service-level, else niche-wide default);
    // there's nothing client-specific to resolve yet. Preview only, same
    // "no third upload location" reasoning as admin/pluscities_page_add.php.
    $pcNicheServices[$pcNicheId] = array_map(
        fn($s) => [
            'slug' => $s['slug'],
            'label' => $s['label'] ?: $s['slug'],
            'photo' => pluscities_resolve_service_image_url([], $pcNiche, $s['slug']) ?? pluscities_resolve_image_url([], $pcNiche, 'hero'),
            'primary_keyword' => $s['primary_keyword'] ?? '',
            'main' => !empty($s['main']),
        ],
        $pcNiche['services'] ?? []
    );
    // City-size tier defaults — see includes/pluscities_niche_library.php's
    // pluscities_city_tier_default_services() for the server-side source of
    // truth this mirrors, and admin/pluscities_page_add.php for the identical
    // mechanism on the single-client Add Page screen (kept in sync by hand;
    // no shared runtime between PHP and either inline script).
    $pcNicheCityTiers[$pcNicheId] = [
        'smallMax' => $pcNiche['city_tier_small_max'] ?? null,
        'largeMin' => $pcNiche['city_tier_large_min'] ?? null,
        'smallServices' => $pcNiche['city_tier_small_services'] ?? [],
        'mediumServices' => $pcNiche['city_tier_medium_services'] ?? [],
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $filterAgency ? h('Clients — ' . ($filterAgency['name'] ?: $agencyIdFilter)) : 'Clients — PlusCities' ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open($filterAgency ? 'agencies' : 'pluscities_clients', 'Clients');
?>
<style>
.pc-card{background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:14px;padding:18px 20px;margin-bottom:16px;}
.pc-form-row{display:flex;gap:12px;flex-wrap:wrap;margin-top:10px;}
.pc-form-row .fg{flex:1;min-width:180px;}
.pc-form-row label{font-size:.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;}
.pc-form-row input,.pc-form-row select{width:100%;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;font-family:inherit;}
.pc-row{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--pc-line,#e2e8f2);}
.pc-row:last-child{border-bottom:none;}
.pc-section-label{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:var(--pc-muted,#52607a);margin:18px 0 2px;}
.pc-site-badge{display:inline-block;margin-left:8px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;padding:2px 8px;border-radius:10px;}
.pc-site-badge-live{background:#dcfce7;color:#166534;}
.pc-site-badge-warn{background:#fef3c7;color:#92400e;}
.pc-site-badge-down{background:#fee2e2;color:#991b1b;}
.pc-client-name{font-weight:700;color:var(--pc-ink,#1c2b45);text-decoration:none;font-size:.95rem;}
.pc-client-name:hover{color:var(--pc-lime-ink,#3d6b0e);text-decoration:underline;}
.pc-steps{display:flex;gap:4px;margin-bottom:18px;flex-wrap:wrap;}
.pc-step-pill{flex:1;min-width:120px;text-align:center;padding:8px 6px;border-radius:8px;font-size:.76rem;font-weight:700;color:var(--pc-muted,#52607a);background:var(--pc-mist,#f4f7fb);border:1px solid var(--pc-line,#e2e8f2);}
.pc-step-pill.is-active{background:var(--pc-lime,#c8f55a);color:var(--pc-navy,#0b1b33);border-color:var(--pc-lime,#c8f55a);}
.pc-step-pill.is-done{background:#fff;border-color:var(--pc-lime-ink,#3d6b0e);color:var(--pc-lime-ink,#3d6b0e);}
.pc-step-panel{display:none;}
.pc-step-panel.is-active{display:block;}
.pc-step-nav{display:flex;justify-content:space-between;margin-top:18px;flex-basis:100%;}
.pc-review-row{display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--pc-line,#e2e8f2);font-size:.85rem;}
.pc-review-row:last-child{border-bottom:none;}
.pc-review-row span:first-child{color:var(--pc-muted,#52607a);}
.pc-review-row span:last-child{font-weight:600;text-align:right;}
.pc-review-expandable{padding:0;display:block;}
.pc-review-expandable summary{display:flex;justify-content:space-between;padding:8px 0;cursor:pointer;list-style:none;}
.pc-review-expandable summary::-webkit-details-marker{display:none;}
.pc-review-expandable summary span:first-child{color:var(--pc-muted,#52607a);}
.pc-review-expandable summary span:last-child{font-weight:600;}
.pc-review-expandable[open] summary span:last-child{color:var(--pc-lime-ink,#3d6b0e);}
.pc-review-expand-list{padding:2px 0 10px 12px;font-size:.84rem;color:#334155;}
.pc-review-expand-list div{padding:2px 0;}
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

<?php if ($filterAgency): pluscities_agency_subtabs($agencyIdFilter, 'clients'); endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;"><?= $filterAgency ? h('Clients — ' . ($filterAgency['name'] ?: $agencyIdFilter)) : 'Clients' ?></h3>
    <?php foreach ($clients as $cid => $c): ?>
        <div class="pc-row">
            <div>
                <a href="pluscities_client_overview.php?client_id=<?= h($cid) ?>" class="pc-client-name"><?= h($c['identity']['business_name'] ?? $cid) ?></a>
                <?php
                $siteCheck = infra_site_check($c['domain'] ?? '');
                if (!empty($siteCheck['up']) && !empty($siteCheck['cert_ok'])) {
                    $siteBadgeClass = 'pc-site-badge-live'; $siteBadgeText = 'Site: Live';
                } elseif (!empty($siteCheck['up'])) {
                    $siteBadgeClass = 'pc-site-badge-warn'; $siteBadgeText = 'Site: Live (SSL issue)';
                } else {
                    $siteBadgeClass = 'pc-site-badge-down'; $siteBadgeText = 'Site: Down';
                }
                ?>
                <span class="pc-site-badge <?= $siteBadgeClass ?>" title="<?= h($siteCheck['error'] ?: ('HTTP ' . $siteCheck['code'])) ?>"><?= h($siteBadgeText) ?></span>
                <div style="font-size:.78rem;color:var(--pc-muted,#52607a);">
                    <?= h($c['domain']) ?> &middot; <?= h($c['niche_id']) ?> &middot; <?= (int) count($c['target_cities'] ?? []) ?> cit(y/ies)
                    &middot; Client approval: <?= !empty($c['requires_client_approval']) ? '<strong>On</strong>' : 'Off' ?>
                    <?php if (($c['status'] ?? 'active') === 'canceled'):
                        $daysLeft = $graceDays - (int) floor((time() - strtotime($c['canceled_at'])) / 86400);
                    ?>
                        &middot; <strong style="color:#991b1b;">
                            <?= $daysLeft > 0 ? 'Cancelled — ' . $daysLeft . ' day(s) left in grace period' : 'Cancelled — grace period ended, redirecting now' ?>
                        </strong>
                    <?php endif; ?>
                    <?php if (!empty($c['site_suspended'])): ?>
                        &middot; <strong style="color:#991b1b;">Suspended by platform admin</strong>
                    <?php endif; ?>
                </div>
                <?php if (!empty($c['last_seen_at'])):
                    $secsAgo = max(0, time() - strtotime($c['last_seen_at']));
                    $agoText = $secsAgo < 3600 ? max(1, (int) ($secsAgo / 60)) . 'm ago'
                        : ($secsAgo < 86400 ? (int) ($secsAgo / 3600) . 'h ago' : (int) ($secsAgo / 86400) . 'd ago');
                ?>
                <div style="font-size:.76rem;color:var(--pc-muted,#52607a);margin-top:2px;">
                    Plugin <?= h($c['plugin_version'] ?: '?') ?> &middot; Theme: <?= h($c['theme'] ?: '?') ?> &middot; SEO: <?= h($c['seo_plugin'] ?: 'none') ?> &middot; last synced <?= h($agoText) ?>
                </div>
                <?php else: ?>
                <div style="font-size:.76rem;color:var(--pc-muted,#52607a);margin-top:2px;">Plugin never synced yet</div>
                <?php endif; ?>
            </div>
            <div>
                <a href="pluscities_client_overview.php?client_id=<?= h($cid) ?>" class="btn-open">Open &rarr;</a>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if (!$clients): ?><p style="color:var(--pc-muted,#52607a);font-size:.84rem;">No clients yet.</p><?php endif; ?>
</div>

<?php if (lpc_current_actor_role() === 'super_admin'):
    $deletedClients = pluscities_deleted_clients();
    if ($deletedClients): ?>
<div class="pc-card">
    <details>
        <summary style="cursor:pointer;font-weight:700;">Deleted Clients (<?= count($deletedClients) ?>)</summary>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:8px 0 10px;">Soft-deleted clients, newest first. Restoring puts the record (and its API key) back exactly as it was.</p>
        <?php foreach ($deletedClients as $dc): ?>
            <div class="pc-row">
                <div>
                    <strong><?= h($dc['business_name']) ?></strong>
                    <div style="font-size:.78rem;color:var(--pc-muted,#52607a);">
                        <?= h($dc['domain'] ?: 'no domain on file') ?> &middot; deleted <?= h($dc['deleted_at']) ?>
                    </div>
                </div>
                <div>
                    <form method="post" action="pluscities_clients_save.php" style="margin:0;" onsubmit="return confirm('Restore &quot;<?= h(addslashes($dc['business_name'])) ?>&quot;? It will reappear in the Clients list above exactly as it was when deleted.');">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="restore_client">
                        <input type="hidden" name="client_id" value="<?= h($dc['client_id']) ?>">
                        <input type="hidden" name="stamp" value="<?= h($dc['stamp']) ?>">
                        <button type="submit" class="btn-sm-outline">Restore</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </details>
</div>
<?php endif; endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;">+ New Client Wizard</h3>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 10px;"><span style="color:#dc2626;">*</span> required</p>
    <div class="pc-steps">
        <div class="pc-step-pill is-active" data-step-pill="1">1. Business &amp; Niche</div>
        <div class="pc-step-pill" data-step-pill="2">2. Hub &amp; Hours</div>
        <div class="pc-step-pill" data-step-pill="3">3. Cities &amp; Services</div>
        <div class="pc-step-pill" data-step-pill="4">4. Review &amp; Create</div>
    </div>
    <form method="post" action="pluscities_clients_save.php" id="pc-new-client-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="create">

        <div class="pc-step-panel is-active" data-step-panel="1">
            <div class="pc-form-row">
                <div class="pc-section-label" style="flex-basis:100%;">Identity</div>
                <div class="fg"><label>Business name <span style="color:#dc2626;">*</span></label><input type="text" name="business_name" value="<?= $wd('business_name') ?>" required></div>
                <div class="fg"><label>Domain (their real site) <span style="color:#dc2626;">*</span></label><input type="text" name="domain" placeholder="example.com" value="<?= $wd('domain') ?>" required></div>
                <div class="fg"><label>Agency <span style="color:#dc2626;">*</span></label>
                    <select name="agency_id" required>
                        <?php foreach ($agencies as $aid): $aidSelected = $wizardDraft ? (($wizardDraft['agency_id'] ?? '') === $aid) : ($agencyIdFilter === $aid); ?><option value="<?= h($aid) ?>" <?= $aidSelected ? 'selected' : '' ?>><?= h($agencyLabels[$aid]) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="fg"><label>Niche <span style="color:#dc2626;">*</span></label>
                    <select name="niche_id" required>
                        <option value="">— choose —</option>
                        <?php foreach ($niches as $nid): ?><option value="<?= h($nid) ?>" <?= ($wizardDraft['niche_id'] ?? '') === $nid ? 'selected' : '' ?>><?= h($pcNicheLabels[$nid] ?? $nid) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="pc-step-nav">
                <span></span>
                <button type="button" class="btn-open" data-step-next>Next &rarr;</button>
            </div>
        </div>

        <div class="pc-step-panel" data-step-panel="2">
            <div class="pc-form-row">
                <div class="pc-section-label" style="flex-basis:100%;">Hub location</div>
                <div class="fg"><label>Address <span style="color:#dc2626;">*</span></label><input type="text" name="hub_address" required placeholder="123 Main St, City, ST 00000" value="<?= $wd('hub_address') ?>"></div>
                <div class="fg"><label>Phone <span style="color:#dc2626;">*</span></label><input type="text" name="hub_phone" required placeholder="(555) 555-0100" value="<?= $wd('hub_phone') ?>"></div>

                <div class="pc-section-label" style="flex-basis:100%;">Credentials &amp; history</div>
                <div class="fg"><label>License number</label><input type="text" name="license_number" value="<?= $wd('license_number') ?>"></div>
                <div class="fg"><label>License state</label><input type="text" name="license_state" maxlength="2" placeholder="TX" value="<?= $wd('license_state') ?>"></div>
                <div class="fg"><label>License trade</label><input type="text" name="license_trade" placeholder="General Contractor" value="<?= $wd('license_trade') ?>"></div>
                <div class="fg"><label>Years in business</label><input type="number" name="years_in_business" min="0" value="<?= $wd('years_in_business') ?>"></div>

                <div class="pc-section-label" style="flex-basis:100%;">Hours</div>
                <div class="fg"><label>Mon–Fri</label><input type="text" name="hours_mon_fri" placeholder="7:00-19:00" value="<?= $wd('hours_mon_fri') ?>"></div>
                <div class="fg"><label>Sat</label><input type="text" name="hours_sat" placeholder="8:00-14:00" value="<?= $wd('hours_sat') ?>"></div>
                <div class="fg"><label>Sun</label><input type="text" name="hours_sun" placeholder="closed" value="<?= $wd('hours_sun') ?>"></div>
            </div>
            <div class="pc-step-nav">
                <button type="button" class="btn-sm-outline" data-step-back>&larr; Back</button>
                <button type="button" class="btn-open" data-step-next>Next &rarr;</button>
            </div>
        </div>

        <div class="pc-step-panel" data-step-panel="3">
            <div class="pc-form-row">
                <div class="fg"><label>Drive time for the cities you're adding now (minutes)</label>
                    <input type="number" name="first_city_drive_minutes" min="0" value="15" title="Applied to every city you pick below in this wizard run"></div>
                <div class="fg"><label>Default service radius for this client going forward (minutes)</label>
                    <input type="number" name="radius_minutes" min="0" value="30" title="Saved on the client record as the default for any city added later, e.g. via Add Page"></div>
                <div class="fg"><label>URL base path</label><input type="text" name="url_base_path" value="service-area"></div>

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
                    <?php foreach ($niches as $pcNicheId): $pcSvcList = $pcNicheServices[$pcNicheId] ?? []; ?>
                        <div class="pc-niche-bulk-services" data-niche="<?= h($pcNicheId) ?>" style="display:none;">
                            <?php foreach ($pcSvcList as $pcSvc): ?>
                                <label style="display:flex;align-items:center;gap:8px;padding:3px 0;font-size:.84rem;">
                                    <input type="checkbox" class="pc-bulk-service-cb" name="services[]" value="<?= h($pcSvc['slug']) ?>" data-niche="<?= h($pcNicheId) ?>" data-label="<?= h($pcSvc['label']) ?>">
                                    <?php if ($pcSvc['photo']): ?>
                                        <img src="<?= h($pcSvc['photo']) ?>" alt="" style="width:32px;height:24px;object-fit:cover;border-radius:4px;border:1px solid var(--pc-line,#e2e8f2);flex-shrink:0;">
                                    <?php else: ?>
                                        <span style="width:32px;height:24px;border-radius:4px;background:#f1f5f9;flex-shrink:0;" title="No photo set anywhere for this service yet"></span>
                                    <?php endif; ?>
                                    <span style="flex:1;">
                                        <?= h($pcSvc['label']) ?>
                                        <?php if ($pcSvc['main']): ?>
                                            <span style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;color:#1e3a5f;background:#eef2f7;border-radius:8px;padding:1px 6px;margin-left:4px;" title="The niche's flagship service — gets a larger page recipe (more blocks, more words) than every other service">Main</span>
                                        <?php endif; ?>
                                        <?php if ($pcSvc['primary_keyword'] !== ''): ?>
                                            <div style="font-size:.74rem;color:var(--pc-muted,#52607a);font-weight:400;">target: &quot;<?= h($pcSvc['primary_keyword']) ?>&quot;</div>
                                        <?php endif; ?>
                                    </span>
                                    <a href="pluscities_niches.php?edit_niche=<?= h($pcNicheId) ?>" target="_blank" style="font-size:.74rem;color:var(--pc-muted,#52607a);white-space:nowrap;">Niche defaults — change after creating this client →</a>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div id="pc-combo-grid-wrap" style="flex-basis:100%;display:none;margin-bottom:10px;">
                    <div class="pc-section-label" style="margin:0 0 4px;">Fine-tune which city × service combinations to build</div>
                    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
                        Pre-checked by the niche's City Size Tiers when it has them configured (see each
                        city's label above), otherwise fully checked — every box stays yours to change by
                        hand either way.
                    </p>
                    <div style="overflow-x:auto;"><table id="pc-combo-grid-table"></table></div>
                </div>
                <textarea name="excluded_combos" id="pc-excluded-combos" style="display:none;"></textarea>

                <div id="pc-combo-hint" style="flex-basis:100%;font-size:.78rem;color:#6b7280;margin:0 0 8px;"></div>

                <div id="pc-block-picker" style="flex-basis:100%;display:none;">
                    <div class="pc-section-label" style="flex-basis:100%;">Block Topics — this page's content (defaults to the recommended set; override if you like)</div>
                    <div style="flex-basis:100%;">
                        <?php foreach ($pcNichePools as $pcNicheId => $pcCityPool): ?>
                            <div class="pc-niche-topics" data-niche="<?= h($pcNicheId) ?>" style="display:none;">
                                <?php if (!empty($pcNicheAlways[$pcNicheId])): ?>
                                <p style="color:#6b7280;font-size:.78rem;margin:0 0 6px;">
                                    Always included: <?= h(implode(', ', array_map(fn($s) => $pcCatalog[$s]['block'] ?? $s, $pcNicheAlways[$pcNicheId]))) ?>
                                    — no pick needed.
                                </p>
                                <?php endif; ?>
                                <strong style="font-size:.84rem;">City topics for "<?= h($pcNicheId) ?>" — choose up to <?= (int) min(6, count($pcCityPool)) ?> of <?= count($pcCityPool) ?></strong>
                                <?= pluscities_render_pool_picker($pcCityPool, $pcNicheHappyCity[$pcNicheId] ?? [], $pcCatalog, 'pc-city-cb', 'city_block_picks', $pcNicheId) ?>

                                <?php $pcServicePool = $pcNicheServicePools[$pcNicheId] ?? []; ?>
                                <strong style="font-size:.84rem;display:block;margin-top:10px;">Service topics for "<?= h($pcNicheId) ?>" — choose up to <?= (int) min(4, count($pcServicePool)) ?> of <?= count($pcServicePool) ?></strong>
                                <?= pluscities_render_pool_picker($pcServicePool, $pcNicheHappyService[$pcNicheId] ?? [], $pcCatalog, 'pc-service-cb', 'service_block_picks', $pcNicheId) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="pc-step-nav">
                <button type="button" class="btn-sm-outline" data-step-back>&larr; Back</button>
                <button type="button" class="btn-open" data-step-next>Next &rarr;</button>
            </div>
        </div>

        <div class="pc-step-panel" data-step-panel="4">
            <div class="pc-card" style="margin:0 0 14px;">
                <h4 style="margin-top:0;">Review</h4>
                <div id="pc-review-body"></div>
            </div>
            <div class="pc-step-nav">
                <button type="button" class="btn-sm-outline" data-step-back>&larr; Back</button>
                <button type="submit" class="btn-open">Create Client</button>
            </div>
        </div>
    </form>
    <script>
    (function() {
        var form = document.getElementById('pc-new-client-form');
        var nicheSelect = document.querySelector('select[name="niche_id"]');
        var nicheGroups = document.querySelectorAll('.pc-niche-topics');
        var bulkServiceGroups = document.querySelectorAll('.pc-niche-bulk-services');

        function enforceMax(selector, max) {
            var boxes = Array.prototype.slice.call(document.querySelectorAll(selector));
            var checkedCount = boxes.filter(function(b) { return b.checked; }).length;
            boxes.forEach(function(b) { if (!b.checked) b.disabled = (checkedCount >= max); });
        }
        function refreshCityEnforcement() {
            var activeNiche = nicheSelect.value;
            var visibleBoxes = document.querySelectorAll('.pc-city-cb[data-niche="' + activeNiche + '"]');
            var max = Math.min(6, visibleBoxes.length);
            enforceMax('.pc-city-cb[data-niche="' + activeNiche + '"]', max);
        }
        function refreshServiceEnforcement() {
            var activeNiche = nicheSelect.value;
            var visibleBoxes = document.querySelectorAll('.pc-service-cb[data-niche="' + activeNiche + '"]');
            var max = Math.min(4, visibleBoxes.length);
            enforceMax('.pc-service-cb[data-niche="' + activeNiche + '"]', max);
        }
        function onNicheChange() {
            var activeNiche = nicheSelect.value;
            // Reset every box first, not just the ones being hidden —
            // switching niches must never let a different niche's stale
            // picks ride along in the submission (a real bug caught before
            // shipping: hiding a group doesn't uncheck its boxes on its own,
            // and some block slugs exist in more than one niche's pool, so a
            // stray checked box could silently survive the whitelist
            // filter). Service pool joined this same per-niche scoping
            // 2026-11-26 once it became family-customizable.
            //
            // The newly-active niche's own boxes reset to b.defaultChecked
            // (the server-rendered `checked` attribute — happy-path picks
            // render pre-checked, 2026-11-26), not to false — otherwise
            // every niche would always start from a blank picker and this
            // whole feature would silently do nothing in this wizard.
            // .defaultChecked reflects the original markup and never
            // changes once JS starts toggling .checked, so this is safe to
            // call repeatedly as the niche selection changes back and forth.
            document.querySelectorAll('.pc-city-cb, .pc-service-cb').forEach(function(b) {
                b.disabled = false;
                b.checked = (b.getAttribute('data-niche') === activeNiche) ? b.defaultChecked : false;
            });
            nicheGroups.forEach(function(g) {
                g.style.display = (g.getAttribute('data-niche') === activeNiche) ? 'block' : 'none';
            });
            // Service checkboxes don't need the defaultChecked/stale-pick
            // handling above (nothing pre-checks them; a happy-path concept
            // only applies to the block-topic pickers, not this layer) —
            // just show the right niche's list and clear the others so a
            // hidden niche's checked boxes can't silently ride along in
            // services[].
            document.querySelectorAll('.pc-bulk-service-cb').forEach(function(b) {
                if (b.getAttribute('data-niche') !== activeNiche) b.checked = false;
            });
            bulkServiceGroups.forEach(function(g) {
                g.style.display = (g.getAttribute('data-niche') === activeNiche) ? 'block' : 'none';
            });
            refreshCityEnforcement();
            refreshServiceEnforcement();
            syncSelectAll();
            updateCombo();
        }
        nicheSelect.addEventListener('change', onNicheChange);
        document.querySelectorAll('.pc-city-cb').forEach(function(b) { b.addEventListener('change', refreshCityEnforcement); });
        document.querySelectorAll('.pc-service-cb').forEach(function(b) { b.addEventListener('change', refreshServiceEnforcement); });
        document.querySelectorAll('.pc-bulk-service-cb').forEach(function(b) { b.addEventListener('change', updateCombo); });

        // "Select all" only ever acts on the currently active niche's visible
        // service checkboxes — a hidden niche's boxes staying unchecked is
        // the same "no stale picks ride along" rule onNicheChange() already
        // enforces above.
        var selectAllEl = document.getElementById('pc-service-select-all');
        function activeServiceBoxes() {
            return document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]');
        }
        function syncSelectAll() {
            var boxes = Array.prototype.slice.call(activeServiceBoxes());
            selectAllEl.checked = boxes.length > 0 && boxes.every(function(b) { return b.checked; });
        }
        selectAllEl.addEventListener('change', function() {
            activeServiceBoxes().forEach(function(b) { b.checked = selectAllEl.checked; });
            updateCombo();
        });
        document.querySelectorAll('.pc-bulk-service-cb').forEach(function(b) { b.addEventListener('change', syncSelectAll); });

        // No more "Single city"/"Multiple cities" mode to pick — one city
        // list, one service checklist. Whether this becomes one inline page
        // or a background bulk job is the save handler's call (based on the
        // real combo count), not something chosen here. The one thing that
        // DOES depend on the combo count client-side: the Block Topics
        // picker only makes sense (and only ever existed) for the exactly-
        // one-page case, so it shows/hides based on the live count below.
        var comboHintEl   = document.getElementById('pc-combo-hint');
        var blockPickerEl = document.getElementById('pc-block-picker');

        // Per-combo exclusion grid (step 6, docs/pluscities-block-library-
        // redesign.md) — keyed "cityId|serviceSlug", only ever holds combos a
        // human explicitly unchecked. Starts empty (today's full-cross-
        // product behavior, unchanged) and is pruned to the active niche's
        // currently-selected city/service pairs on every rebuild, same
        // "no stale pick rides along" discipline onNicheChange() already
        // applies to the block-topic pickers above.
        var excludedCombos = new Set();
        // Every combo this function has ever assigned a city-size-tier default
        // to, mapped to what that default actually was — a tier default is a
        // one-time starting point per combo, never recomputed on a later
        // rebuild, so it can't silently overwrite a combo a human already
        // toggled by hand. Also the baseline for the "manually changed from
        // the default" marker below. Same mechanism as admin/pluscities_page_
        // add.php's own tierDefaultExcluded.
        var tierDefaultExcluded = new Map();
        var gridWrapEl    = document.getElementById('pc-combo-grid-wrap');
        var gridTableEl   = document.getElementById('pc-combo-grid-table');
        var excludedField = document.getElementById('pc-excluded-combos');

        function comboKey(cityId, svcSlug) { return cityId + '|' + svcSlug; }
        function syncExcludedField() { excludedField.value = Array.from(excludedCombos).join('\n'); }
        function activeCheckedServices() {
            return Array.prototype.slice.call(document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]:checked'))
                .map(function(cb) { return { slug: cb.value, label: cb.dataset.label }; });
        }

        function rebuildComboGrid(isSinglePage) {
            var services = activeCheckedServices();
            var cities = selectedCities;
            var validKeys = new Set();
            cities.forEach(function(c) { services.forEach(function(s) { validKeys.add(comboKey(c.id, s.slug)); }); });

            var activeNicheId = nicheSelect.value;
            var allServiceSlugs = services.map(function(s) { return s.slug; });
            cities.forEach(function(c) {
                var defaultSlugs = pcCityTierDefaultServices(c.population, allServiceSlugs, activeNicheId);
                services.forEach(function(s) {
                    var key = comboKey(c.id, s.slug);
                    if (tierDefaultExcluded.has(key)) return;
                    var isExcludedByDefault = defaultSlugs.indexOf(s.slug) === -1;
                    tierDefaultExcluded.set(key, isExcludedByDefault);
                    if (isExcludedByDefault) excludedCombos.add(key);
                });
            });
            Array.from(excludedCombos).forEach(function(k) { if (!validKeys.has(k)) excludedCombos.delete(k); });
            Array.from(tierDefaultExcluded.keys()).forEach(function(k) { if (!validKeys.has(k)) tierDefaultExcluded.delete(k); });

            if (isSinglePage || cities.length < 1 || services.length < 1 || cities.length * services.length <= 1) {
                gridWrapEl.style.display = 'none';
                gridTableEl.innerHTML = '';
                return;
            }
            gridWrapEl.style.display = 'block';
            var html = '<thead><tr><th></th>' + services.map(function(s) { return '<th>' + s.label.replace(/</g, '&lt;') + '</th>'; }).join('') + '</tr></thead><tbody>';
            cities.forEach(function(c) {
                var tierInfo = pcCityTierInfo(c.population, activeNicheId);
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

        function refreshComboCountText(isSinglePage) {
            var serviceCount = document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]:checked').length;
            var cityCount = selectedCities.length;
            if (!cityCount || !serviceCount) {
                comboHintEl.textContent = '';
            } else if (isSinglePage) {
                comboHintEl.textContent = 'This creates 1 page — pick its blocks below if you want something other than the defaults.';
            } else {
                var raw = cityCount * serviceCount;
                var n = raw - excludedCombos.size;
                comboHintEl.textContent = 'This creates ' + n + ' page' + (n === 1 ? '' : 's')
                    + (excludedCombos.size ? ' (' + raw + ' minus ' + excludedCombos.size + ' excluded combo' + (excludedCombos.size === 1 ? '' : 's') + ')' : ' (' + cityCount + ' cit' + (cityCount === 1 ? 'y' : 'ies') + ' × ' + serviceCount + ' service' + (serviceCount === 1 ? '' : 's') + ')')
                    + ', each using its service\'s recommended default blocks — built as a background job with live progress.';
            }
        }

        function updateCombo() {
            var activeNiche = nicheSelect.value;
            var serviceCount = document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + activeNiche + '"]:checked').length;
            var cityCount = selectedCities.length;
            var isSinglePage = cityCount === 1 && serviceCount === 1;
            blockPickerEl.style.display = isSinglePage ? 'block' : 'none';
            rebuildComboGrid(isSinglePage);
            refreshComboCountText(isSinglePage);
        }

        // ---- City picker: search-and-add, or "find cities near an anchor" ----
        // Fills the hidden `cities` field the save handler reads — one list,
        // one or many, no separate "first city" field anymore. Reuses
        // admin/infra/lib/cities.php's real city-lookup functions via the 2
        // read-only GET actions on this page's own save handler
        // (pluscities_clients_save.php?action=search_cities / cities_near) —
        // the exact same functions the Sales tool's own picker already uses,
        // not a second implementation (see cities.php's docblock, 2026-11-28).
        var selectedCities = []; // [{id, city, ss}]
        var citiesField      = document.getElementById('pc-bulk-cities');
        var selectedCitiesEl = document.getElementById('pc-selected-cities');
        var noCitiesEl       = document.getElementById('pc-no-cities');
        var citySearchEl     = document.getElementById('pc-city-search');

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
        var pcCityTiersByNiche = <?= json_encode($pcNicheCityTiers) ?>;
        // Single source of truth for both "what's checked by default" and
        // "why, in plain words" — same split as admin/pluscities_page_add.php's
        // own pcCityTierInfo()/pcCityTierDefaultServices(), just keyed per
        // niche here since this screen can switch niches mid-form.
        function pcCityTierInfo(population, nicheId) {
            var tiers = pcCityTiersByNiche[nicheId];
            if (!tiers || (tiers.smallMax == null && tiers.largeMin == null)) return null;
            if (population == null) return { tier: 'Small', reason: 'no population on file' };
            if (tiers.smallMax != null && population <= tiers.smallMax) return { tier: 'Small', reason: 'pop. ' + population.toLocaleString() };
            if (tiers.largeMin != null && population >= tiers.largeMin) return { tier: 'Large', reason: 'pop. ' + population.toLocaleString() };
            return { tier: 'Medium', reason: 'pop. ' + population.toLocaleString() };
        }
        function pcCityTierDefaultServices(population, allSlugs, nicheId) {
            var info = pcCityTierInfo(population, nicheId);
            if (!info || info.tier === 'Large') return allSlugs;
            var tiers = pcCityTiersByNiche[nicheId];
            var picked = info.tier === 'Small' ? tiers.smallServices : tiers.mediumServices;
            return allSlugs.filter(function(s) { return picked.indexOf(s) !== -1; });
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

        // Plain search-and-add — already know which city you want.
        citySearchDropdown(
            document.getElementById('pc-city-search'),
            document.getElementById('pc-city-search-results'),
            function(row) {
                addCity(row);
                document.getElementById('pc-city-search').value = '';
            }
        );

        // "Find cities near an anchor" — pick an anchor, see what's nearby, check some, add.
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

        onNicheChange();

        // Step UI — purely client-side, one plain form submitted once (same
        // backend as before). No session state to go stale, no server round
        // trips between steps — just show/hide + native reportValidity() for
        // per-step gating, reusing the browser's own validation UI instead of
        // hand-rolled error messages.
        var panels = Array.prototype.slice.call(document.querySelectorAll('.pc-step-panel'));
        var pills  = Array.prototype.slice.call(document.querySelectorAll('.pc-step-pill'));
        var currentStep = 1;

        function escapeHtml(s) {
            var d = document.createElement('div');
            d.textContent = s;
            return d.innerHTML;
        }
        function showStep(n) {
            currentStep = n;
            panels.forEach(function(p) { p.classList.toggle('is-active', p.getAttribute('data-step-panel') === String(n)); });
            pills.forEach(function(p) {
                var s = parseInt(p.getAttribute('data-step-pill'), 10);
                p.classList.toggle('is-active', s === n);
                p.classList.toggle('is-done', s < n);
            });
            if (n === 3) {
                var nicheLabel = (nicheSelect.options[nicheSelect.selectedIndex] && nicheSelect.value) ? nicheSelect.options[nicheSelect.selectedIndex].text : '(none picked in step 1)';
                document.getElementById('pc-topics-niche-hint').textContent = 'City topics for "' + nicheLabel + '" (picked in step 1).';
            }
            if (n === 4) buildReview();
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        function validateStep(n) {
            var panel = document.querySelector('.pc-step-panel[data-step-panel="' + n + '"]');
            var fields = Array.prototype.slice.call(panel.querySelectorAll('input, select'));
            for (var i = 0; i < fields.length; i++) {
                if (!fields[i].reportValidity()) return false;
            }
            // "At least one city picked" has no native HTML constraint either,
            // now that the cities list is a hidden field the picker fills in
            // (CSS-hidden textarea with no visible anchor for
            // reportValidity() to use) — same anchor-on-a-real-visible-field
            // pattern as the service checkbox check right below.
            if (n === 3) {
                var citySearchInput = document.getElementById('pc-city-search');
                citySearchInput.setCustomValidity(selectedCities.length ? '' : 'Pick at least one city.');
                if (!citySearchInput.reportValidity()) return false;
            }
            // "At least one service checked" has no native HTML constraint —
            // anchor a custom validity message on one real checkbox in the
            // active niche's group rather than a hand-rolled alert(), so this
            // still uses the browser's own validation UI like everything else.
            if (n === 3) {
                var activeNiche = nicheSelect.value;
                var checkedAny = document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + activeNiche + '"]:checked').length > 0;
                var anchor = document.querySelector('.pc-bulk-service-cb[data-niche="' + activeNiche + '"]');
                if (anchor) {
                    anchor.setCustomValidity(checkedAny ? '' : 'Pick at least one service.');
                    if (!anchor.reportValidity()) return false;
                }
            }
            return true;
        }
        function reviewRow(label, value) {
            return '<div class="pc-review-row"><span>' + escapeHtml(label) + '</span><span>' + escapeHtml(value || '—') + '</span></div>';
        }
        // Click-to-expand review row — the count alone ("Cities: 3") doesn't say
        // WHICH 3, so this lets you check before actually creating the client
        // without having to step back to step 3. Falls back to a plain row
        // (no expand arrow) when there's nothing to list yet.
        function reviewExpandableRow(label, items) {
            if (!items.length) return reviewRow(label, '0');
            return '<details class="pc-review-row pc-review-expandable">'
                + '<summary><span>' + escapeHtml(label) + '</span><span>' + items.length + ' &#8250;</span></summary>'
                + '<div class="pc-review-expand-list">' + items.map(function(i) { return '<div>' + escapeHtml(i) + '</div>'; }).join('') + '</div>'
                + '</details>';
        }
        function buildReview() {
            var cityLabels = selectedCities.map(function(c) { return c.city + ', ' + c.ss; });
            var checkedServiceLabels = Array.prototype.slice.call(
                document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]:checked')
            ).map(function(cb) { return cb.dataset.label; });
            var isSinglePage = cityLabels.length === 1 && checkedServiceLabels.length === 1;

            var agencySelect = form.querySelector('[name="agency_id"]');
            var val = function(name) { var el = form.querySelector('[name="' + name + '"]'); return el ? el.value : ''; };

            var html = reviewRow('Business name', val('business_name'))
                + reviewRow('Domain', val('domain'))
                + reviewRow('Agency', agencySelect.options[agencySelect.selectedIndex] ? agencySelect.options[agencySelect.selectedIndex].text : '')
                + reviewRow('Niche', nicheSelect.options[nicheSelect.selectedIndex] ? nicheSelect.options[nicheSelect.selectedIndex].text : '');
            // Hub & Hours (step 2) and the radius/path settings at the top of
            // step 3 were missing from this review entirely until now — the
            // one screen meant to let someone catch a typo before an
            // irreversible Create Client action didn't show the fields most
            // likely to actually have one (a hand-typed address/phone).
            html += reviewRow('Hub address', val('hub_address'))
                + reviewRow('Hub phone', val('hub_phone'))
                + reviewRow('License', [val('license_trade'), val('license_number'), val('license_state')].filter(function(v) { return v; }).join(' / '))
                + reviewRow('Years in business', val('years_in_business'))
                + reviewRow('Hours', 'Mon-Fri ' + (val('hours_mon_fri') || '—') + ', Sat ' + (val('hours_sat') || '—') + ', Sun ' + (val('hours_sun') || '—'))
                + reviewRow('Drive time for new cities', val('first_city_drive_minutes') + ' min')
                + reviewRow('Default service radius', val('radius_minutes') + ' min')
                + reviewRow('URL base path', val('url_base_path'));
            html += reviewExpandableRow('Cities', cityLabels);
            html += reviewExpandableRow('Services', checkedServiceLabels);
            html += reviewRow('Pages to create', String(cityLabels.length * checkedServiceLabels.length - excludedCombos.size)
                + (excludedCombos.size ? ' (' + excludedCombos.size + ' combo' + (excludedCombos.size === 1 ? '' : 's') + ' excluded)' : ''));
            if (isSinglePage) {
                html += reviewRow('City topics picked', String(document.querySelectorAll('.pc-city-cb:checked').length));
                html += reviewRow('Service topics picked', String(document.querySelectorAll('.pc-service-cb:checked').length));
            }
            document.getElementById('pc-review-body').innerHTML = html;
        }
        document.querySelectorAll('[data-step-next]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                if (!validateStep(currentStep)) return;
                showStep(currentStep + 1);
            });
        });
        document.querySelectorAll('[data-step-back]').forEach(function(btn) {
            btn.addEventListener('click', function() { showStep(currentStep - 1); });
        });
    })();
    </script>
</div>

<?php lpc_admin_close(); ?>
