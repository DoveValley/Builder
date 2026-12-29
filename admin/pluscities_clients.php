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

// Sales CRM add-on (SALES_CRM_SPEC.md), Phase 5: "Create client" on a Won
// lead opens this same wizard with name/phone/domain/niche filled in —
// reuses the existing $wd()/wizardDraft field-prefill mechanism (normally
// error-recovery only) rather than adding a second prefill path, since the
// two can never be active at once (?from_lead= is only set on a normal,
// non-error page view). $fromLeadId rides along as a hidden field so
// pluscities_clients_save.php's 'create' action can save it onto the new
// client record.
$fromLeadId = 0;
if ($wizardDraft === null && !empty($_GET['from_lead'])) {
    require_once __DIR__ . '/../includes/sales_prospecting.php';
    require_once __DIR__ . '/../includes/sales_crm_demo.php';
    $fromLead = sales_get_prospect((int) $_GET['from_lead']);
    if ($fromLead) {
        $fromLeadId = (int) $fromLead['id'];
        $wizardDraft = [
            'business_name' => $fromLead['business_name'],
            'domain'        => $fromLead['domain'],
            'hub_phone'     => $fromLead['phone'],
            'niche_id'      => sales_crm_pluscities_niche_id((string) $fromLead['niche']) ?? '',
        ];
    }
}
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

/**
 * One client row in the list above — factored out 2026-12-23 so the list
 * loop and the wizard aren't both sitting in one long run of markup. Only
 * ever called from this file today; promote to a shared include if a second
 * screen ever needs the exact same row.
 */
function pluscities_clients_row_html(string $cid, array $c, array $siteCheck, int $graceDays): string
{
    if (!empty($siteCheck['up']) && !empty($siteCheck['cert_ok'])) {
        $siteBadgeClass = 'pc-site-badge-live'; $siteBadgeText = 'Site: Live';
    } elseif (!empty($siteCheck['up'])) {
        $siteBadgeClass = 'pc-site-badge-warn'; $siteBadgeText = 'Site: Live (SSL issue)';
    } else {
        $siteBadgeClass = 'pc-site-badge-down'; $siteBadgeText = 'Site: Down';
    }

    $syncLine = '';
    if (!empty($c['last_seen_at'])) {
        $secsAgo = max(0, time() - strtotime($c['last_seen_at']));
        $agoText = $secsAgo < 3600 ? max(1, (int) ($secsAgo / 60)) . 'm ago'
            : ($secsAgo < 86400 ? (int) ($secsAgo / 3600) . 'h ago' : (int) ($secsAgo / 86400) . 'd ago');
        $syncLine = '<div style="font-size:.76rem;color:var(--pc-muted,#52607a);margin-top:2px;">'
            . 'Plugin ' . h($c['plugin_version'] ?: '?') . ' &middot; Theme: ' . h($c['theme'] ?: '?')
            . ' &middot; SEO: ' . h($c['seo_plugin'] ?: 'none') . ' &middot; last synced ' . h($agoText) . '</div>';
    } else {
        $syncLine = '<div style="font-size:.76rem;color:var(--pc-muted,#52607a);margin-top:2px;">Plugin never synced yet</div>';
    }

    $statusLine = '';
    if (($c['status'] ?? 'active') === 'canceled') {
        $daysLeft = $graceDays - (int) floor((time() - strtotime($c['canceled_at'])) / 86400);
        $statusLine .= ' &middot; <strong style="color:#991b1b;">'
            . ($daysLeft > 0 ? 'Cancelled — ' . $daysLeft . ' day(s) left in grace period' : 'Cancelled — grace period ended, redirecting now')
            . '</strong>';
    }
    if (!empty($c['site_suspended'])) {
        $statusLine .= ' &middot; <strong style="color:#991b1b;">Suspended by platform admin</strong>';
    }

    // Same "don't silently lose a detached job on reload" indicator as
    // admin/pluscities_pages.php — a client created via the "Multiple
    // pages" wizard path launches its bulk build from here, so this is
    // exactly where someone would otherwise lose track of it.
    $activeJobsHtml = pluscities_render_active_jobs_html(pluscities_active_jobs_for_client($cid));

    return '<div class="pc-row"><div>'
        . '<a href="pluscities_client_overview.php?client_id=' . h($cid) . '" class="pc-client-name">' . h($c['identity']['business_name'] ?? $cid) . '</a>'
        . '<span class="pc-site-badge ' . $siteBadgeClass . '" title="' . h($siteCheck['error'] ?: ('HTTP ' . $siteCheck['code'])) . '">' . h($siteBadgeText) . '</span>'
        . $activeJobsHtml
        . '<div style="font-size:.78rem;color:var(--pc-muted,#52607a);">'
        . h($c['domain']) . ' &middot; ' . h($c['niche_id']) . ' &middot; ' . (int) count($c['target_cities'] ?? []) . ' cit(y/ies)'
        . ' &middot; Client approval: ' . (!empty($c['requires_client_approval']) ? '<strong>On</strong>' : 'Off')
        . $statusLine
        . '</div>'
        . $syncLine
        . '</div><div><a href="pluscities_client_overview.php?client_id=' . h($cid) . '" class="btn-open">Open &rarr;</a></div></div>';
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

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if ($filterAgency): pluscities_agency_subtabs($agencyIdFilter, 'clients'); endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;"><?= $filterAgency ? h('Clients — ' . ($filterAgency['name'] ?: $agencyIdFilter)) : 'Clients' ?></h3>
    <?php
    // All clients' site-up checks run concurrently, not one per row in a
    // straight loop — measured live, 2026-12-23: the old per-row
    // infra_site_check() loop was ~3.9s of this page's ~3.9s total load
    // against the real 17-client fleet (everything else combined: ~12ms),
    // and that scales linearly with client count. infra_sites_check_
    // concurrent() instead scales with the slowest domain per round. Keyed
    // by client_id (not domain) so two clients that happen to share a
    // domain string still each get their own real result.
    $siteChecksByClient = infra_sites_check_concurrent(
        array_combine(array_keys($clients), array_map(fn($c) => $c['domain'] ?? '', $clients))
    );
    ?>
    <?php foreach ($clients as $cid => $c): ?>
        <?= pluscities_clients_row_html($cid, $c, $siteChecksByClient[$cid], $graceDays) ?>
    <?php endforeach; ?>
    <?php if (!$clients): ?><p style="color:var(--pc-muted,#52607a);font-size:.84rem;">No clients yet.</p><?php endif; ?>
</div>

<?php if (lpc_current_actor_role() === 'super_admin'):
    $deletedClients = pluscities_deleted_clients();
    if ($deletedClients): ?>
<div class="pc-card">
    <details>
        <summary style="cursor:pointer;font-weight:700;">Deleted Clients (<?= count($deletedClients) ?>)</summary>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:8px 0 10px;">Soft-deleted clients, newest first. Restoring puts the record (and its API key, and its pages) back exactly as it was. Purging permanently deletes the record and every one of its pages — use it for a client that's never coming back.</p>
        <?php foreach ($deletedClients as $dc): ?>
            <div class="pc-row">
                <div>
                    <strong><?= h($dc['business_name']) ?></strong>
                    <div style="font-size:.78rem;color:var(--pc-muted,#52607a);">
                        <?= h($dc['domain'] ?: 'no domain on file') ?> &middot; deleted <?= h($dc['deleted_at']) ?>
                    </div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <form method="post" action="pluscities_clients_save.php" style="margin:0;" onsubmit="return confirm('Restore &quot;<?= h(addslashes($dc['business_name'])) ?>&quot;? It will reappear in the Clients list above exactly as it was when deleted.');">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="restore_client">
                        <input type="hidden" name="client_id" value="<?= h($dc['client_id']) ?>">
                        <input type="hidden" name="stamp" value="<?= h($dc['stamp']) ?>">
                        <button type="submit" class="btn-sm-outline">Restore</button>
                    </form>
                    <form method="post" action="pluscities_clients_save.php" style="margin:0;display:flex;gap:6px;align-items:center;"
                          onsubmit="return pcConfirmPurgeClient(this, <?= json_encode($dc['business_name']) ?>);">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="purge_client">
                        <input type="hidden" name="client_id" value="<?= h($dc['client_id']) ?>">
                        <input type="hidden" name="stamp" value="<?= h($dc['stamp']) ?>">
                        <input type="text" name="confirm_name" placeholder="Type &quot;<?= h($dc['business_name']) ?>&quot; to confirm" style="font-size:.78rem;padding:5px 8px;border:1px solid #d1d5db;border-radius:6px;min-width:200px;">
                        <button type="submit" class="btn-sm-danger">Purge</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </details>
</div>
<script>
function pcConfirmPurgeClient(form, expectedName) {
    var typed = form.querySelector('[name="confirm_name"]').value.trim();
    if (typed !== expectedName) {
        alert('Type the exact business name ("' + expectedName + '") to confirm.');
        return false;
    }
    return confirm('Permanently delete "' + expectedName + '" and every one of its pages from the database? This cannot be undone — Restore will no longer bring anything back.');
}
</script>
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
        <?php if ($fromLeadId): ?><input type="hidden" name="lead_id" value="<?= (int) $fromLeadId ?>"><?php endif; ?>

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
                                <strong style="font-size:.84rem;">City topics for "<?= h($pcNicheLabels[$pcNicheId] ?? $pcNicheId) ?>" — choose up to <?= (int) min(6, count($pcCityPool)) ?> of <?= count($pcCityPool) ?></strong>
                                <?= pluscities_render_pool_picker($pcCityPool, $pcNicheHappyCity[$pcNicheId] ?? [], $pcCatalog, 'pc-city-cb', 'city_block_picks', $pcNicheId) ?>

                                <?php $pcServicePool = $pcNicheServicePools[$pcNicheId] ?? []; ?>
                                <strong style="font-size:.84rem;display:block;margin-top:10px;">Service topics for "<?= h($pcNicheLabels[$pcNicheId] ?? $pcNicheId) ?>" — choose up to <?= (int) min(4, count($pcServicePool)) ?> of <?= count($pcServicePool) ?></strong>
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
    <script>var pcCityTiersByNiche = <?= json_encode($pcNicheCityTiers) ?>;</script>
    <script src="../assets/js/pluscities-client-wizard.js"></script>
</div>

<?php lpc_admin_close(); ?>
