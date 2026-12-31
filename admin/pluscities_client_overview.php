<?php
/**
 * admin/pluscities_client_overview.php — the landing page when you click into
 * a client from pluscities_clients.php's list. New 2026-11-25: PlusCities
 * never had a single per-client "workspace" the way the old (deleted)
 * client.php did — every action (Photos, Pages, Service Area Page, etc.) was
 * its own separate full page, so the list row grew 6 content buttons + 4
 * admin-action buttons per client, all inline. This page is that workspace's
 * home tab: status summary (moved from the list row) + admin-only actions
 * (moved from the list row) + the shared sub-tab bar
 * (pluscities_client_subtabs() in lpc_admin_layout.php) that now appears on
 * every client-scoped screen. The list row itself was decluttered down to
 * just a link into here plus a one-line status summary.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';
require_once __DIR__ . '/infra/lib/uptime.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// Same "exactly one accessible client -> auto-select, otherwise a chooser"
// fallback as admin/pluscities_photos.php, for a bare/bookmarked URL with no
// (or a bad) ?client_id=.
$allClients = pluscities_client_ids_for_current_actor();
$clients = [];
foreach ($allClients as $cid => $c) {
    if (pluscities_actor_can_access_client($cid)) $clients[$cid] = $c;
}
$clientId = $_GET['client_id'] ?? (count($clients) === 1 ? array_key_first($clients) : '');
$client   = ($clientId && isset($clients[$clientId])) ? $clients[$clientId] : null;

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}

$graceDays = pluscities_platform_settings()['cancellation_grace_days'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Overview — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Overview');
?>
<style>
.pc-dialog{border:1px solid var(--pc-line,#e2e8f2);border-radius:14px;padding:20px 22px;max-width:420px;width:90%;box-shadow:0 10px 40px rgba(0,0,0,.15);}
.pc-dialog::backdrop{background:rgba(15,23,42,.45);}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if (!$client): ?>
    <?php if (!$clients): ?>
        <div class="lpc-empty"><h2>No clients yet</h2></div>
    <?php elseif ($clientId !== ''): ?>
        <div class="lpc-empty"><h2>Client not found</h2><p>No client with id <code><?= h($clientId) ?></code> (or you don't have access to it).</p></div>
    <?php else: ?>
        <div class="pc-card">
            <h3 style="margin-top:0;">Choose a client</h3>
            <?php foreach ($clients as $cid => $c): ?>
                <a class="pc-client-pick" href="?client_id=<?= h($cid) ?>"><?= h($c['identity']['business_name'] ?? $cid) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php else:
    pluscities_client_subtabs($clientId, 'overview');
    $businessName = $client['identity']['business_name'] ?? $clientId;
    $siteCheck = infra_site_check($client['domain'] ?? '');
    if (!empty($siteCheck['up']) && !empty($siteCheck['cert_ok'])) {
        $siteBadgeClass = 'pc-site-badge-live'; $siteBadgeText = 'Site: Live';
    } elseif (!empty($siteCheck['up'])) {
        $siteBadgeClass = 'pc-site-badge-warn'; $siteBadgeText = 'Site: Live (SSL issue)';
    } else {
        $siteBadgeClass = 'pc-site-badge-down'; $siteBadgeText = 'Site: Down';
    }
    $canManage   = in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true);
    $isSuperAdmin = lpc_current_actor_role() === 'super_admin';
    $isCanceled  = ($client['status'] ?? 'active') === 'canceled';
    $isSuspended = !empty($client['site_suspended']);
    $domain      = trim((string) ($client['domain'] ?? ''));
    $hubEnabled  = $client['hub_content']['enabled'] ?? true;
    $urlBasePath = (string) ($client['url_base_path'] ?? 'service-area');
    $serviceAreaUrl = 'https://' . $domain . '/' . trim($urlBasePath, '/') . '/';
    $activeBulkRun = pluscities_active_bulk_run($clientId);
    $activeResearchRun = pluscities_active_research_run($clientId);
    $activeBulkActionRun = pluscities_active_bulk_action_run($clientId);
?>
<?php if ($activeBulkRun): ?>
<div class="alert alert-warning">
    Building pages in background — <?= h($businessName) ?>: <?= (int) ($activeBulkRun['done'] ?? 0) ?> of
    <?= (int) ($activeBulkRun['total'] ?? 0) ?> done.
    <a href="pluscities_job_progress.php?type=bulk&client_id=<?= h($clientId) ?>&run_id=<?= h($activeBulkRun['run_id']) ?>">Watch progress &rarr;</a>
</div>
<?php endif; ?>
<?php if ($activeResearchRun): ?>
<div class="alert alert-warning">
    Researching cities in background — <?= h($businessName) ?>: <?= (int) ($activeResearchRun['done'] ?? 0) ?> of
    <?= (int) ($activeResearchRun['total'] ?? 0) ?> done.
    <a href="pluscities_job_progress.php?type=research&client_id=<?= h($clientId) ?>&run_id=<?= h($activeResearchRun['run_id']) ?>">Watch progress &rarr;</a>
</div>
<?php endif; ?>
<?php if ($activeBulkActionRun): ?>
<div class="alert alert-warning">
    <?= h(($activeBulkActionRun['action'] ?? '') === 'validate' ? 'Validating' : 'Regenerating') ?> pages in background —
    <?= h($businessName) ?>: <?= (int) ($activeBulkActionRun['done'] ?? 0) ?> of
    <?= (int) ($activeBulkActionRun['total'] ?? 0) ?> done.
    <a href="pluscities_job_progress.php?type=bulk_action&client_id=<?= h($clientId) ?>&run_id=<?= h($activeBulkActionRun['run_id']) ?>">Watch progress &rarr;</a>
</div>
<?php endif; ?>
<div class="pc-card">
    <h3 style="margin-top:0;">
        <?= h($businessName) ?>
        <span class="pc-site-badge <?= $siteBadgeClass ?>" title="<?= h($siteCheck['error'] ?: ('HTTP ' . $siteCheck['code'])) ?>"><?= h($siteBadgeText) ?></span>
    </h3>
    <div style="font-size:.84rem;color:var(--pc-muted,#52607a);">
        <?php if ($domain !== ''): ?>
            <a href="https://<?= h($domain) ?>" target="_blank" rel="noopener"><?= h($domain) ?></a>
            &middot;
            <?php if ($hubEnabled): ?>
                <a href="<?= h($serviceAreaUrl) ?>" target="_blank" rel="noopener">Service Area Page &#8599;</a>
            <?php else: ?>
                <em>Service Area Page (disabled)</em>
            <?php endif; ?>
        <?php else: ?>
            <em>No domain set</em>
        <?php endif; ?>
        &middot; <?= h($client['niche_id']) ?> &middot; <?= (int) count($client['target_cities'] ?? []) ?> cit(y/ies)
        &middot; Client approval: <?= !empty($client['requires_client_approval']) ? '<strong>On</strong>' : 'Off' ?>
        <?php if ($isCanceled):
            $daysLeft = $graceDays - (int) floor((time() - strtotime($client['canceled_at'])) / 86400);
        ?>
            &middot; <strong style="color:#991b1b;">
                <?= $daysLeft > 0 ? 'Cancelled — ' . $daysLeft . ' day(s) left in grace period' : 'Cancelled — grace period ended, redirecting now' ?>
            </strong>
        <?php endif; ?>
        <?php if ($isSuspended): ?>
            &middot; <strong style="color:#991b1b;">Suspended by platform admin</strong>
        <?php endif; ?>
    </div>
    <?php if (!empty($client['last_seen_at'])):
        $secsAgo = max(0, time() - strtotime($client['last_seen_at']));
        $agoText = $secsAgo < 3600 ? max(1, (int) ($secsAgo / 60)) . 'm ago'
            : ($secsAgo < 86400 ? (int) ($secsAgo / 3600) . 'h ago' : (int) ($secsAgo / 86400) . 'd ago');
    ?>
    <div style="font-size:.8rem;color:var(--pc-muted,#52607a);margin-top:4px;">
        Plugin <?= h($client['plugin_version'] ?: '?') ?> &middot; Theme: <?= h($client['theme'] ?: '?') ?> &middot; SEO: <?= h($client['seo_plugin'] ?: 'none') ?> &middot; last synced <?= h($agoText) ?>
    </div>
    <?php else: ?>
    <div style="font-size:.8rem;color:var(--pc-muted,#52607a);margin-top:4px;">Plugin never synced yet</div>
    <?php endif; ?>
</div>

<?php
// Health — a plain mechanical rollup (2026-12-22), not a quality judgment.
// Every number here reads off data that already exists elsewhere
// (pluscities_client_health_summary(), includes/pluscities_lifecycle.php);
// this card is just the one place to see it all at a glance, with a direct
// action next to each gap instead of a report you still have to act on by
// hand. Built after Septic's own pages sat with zero real research for
// weeks with nothing anywhere surfacing it.
$health = pluscities_client_health_summary($clientId);
?>
<?php if ($health['ok']): ?>
<div class="pc-card">
    <h3 style="margin-top:0;">Health</h3>
    <ul style="margin:0 0 12px;padding-left:20px;font-size:.86rem;line-height:1.9;">
        <li>
            <?= (int) $health['researched_city_count'] ?> of <?= (int) $health['target_city_count'] ?> cit(y/ies) researched
            <?php if ($health['unresearched_city_ids']): ?>
                <form method="post" action="pluscities_research_save.php" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
                    <input type="hidden" name="mode" value="auto">
                    <?php foreach ($health['unresearched_city_ids'] as $cid): ?>
                        <input type="hidden" name="city_ids[]" value="<?= h($cid) ?>">
                    <?php endforeach; ?>
                    <button type="submit" class="btn-sm-outline">Research the other <?= count($health['unresearched_city_ids']) ?></button>
                </form>
            <?php endif; ?>
        </li>
        <li>
            <?= (int) $health['page_count'] ?> page(s) &mdash; <?= (int) $health['live_count'] ?> live, <?= (int) $health['draft_count'] ?> draft
        </li>
        <li>
            <?= (int) $health['page_count'] - count($health['stale_page_ids']) ?> of <?= (int) $health['page_count'] ?> page(s) match what the niche currently expects
            <?php if ($health['stale_page_ids']): ?>
                <form method="post" action="pluscities_client_backfill_save.php" style="display:inline;" onsubmit="return confirm('Backfill <?= count($health['stale_page_ids']) ?> page(s) to match the niche\'s current block set — adds whatever\'s missing and removes whatever\'s no longer wanted? Locked pages are skipped automatically.');">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
                    <button type="submit" class="btn-sm-outline">Backfill <?= count($health['stale_page_ids']) ?> page(s)</button>
                </form>
            <?php endif; ?>
        </li>
        <?php if ($health['locked_page_count'] > 0): ?>
        <li><?= (int) $health['locked_page_count'] ?> page(s) fully locked &mdash; never touched by backfill</li>
        <?php endif; ?>
    </ul>
    <p style="margin:0;font-size:.78rem;color:var(--pc-muted,#52607a);">
        This is mechanical status only (researched / current / live) — it doesn't judge whether the content is
        actually good. See the Pages tab for per-page detail.
    </p>
</div>
<?php endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;">Actions</h3>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button type="button" class="btn-sm-outline" id="pc-download-plugin-btn">Download Plugin</button>
        <button type="button" class="btn-sm-outline" id="pc-api-key-btn">API Key</button>
        <a href="pluscities_plugin_download.php?agency_id=<?= h($client['agency_id'] ?? '') ?>" id="pc-download-plugin-link" download style="display:none;"></a>
        <?php if ($canManage): ?>
        <span style="display:inline-flex;align-items:center;gap:0;">
        <form method="post" action="pluscities_clients_save.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="push_live">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <button type="submit" class="btn-sm-outline">Push Live</button>
        </form>
        <span title="Advances this client's site_rev by one, with no other change — the WordPress plugin on their site checks this on its next request and refetches anything that changed. Most edits (SEO, reviews, business info, etc.) already do this for you automatically; use this button after a block Regenerate, a Backfill, or a platform-wide code change, none of which bump it on their own." style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;border-radius:50%;background:#64748b;color:#fff;font-size:.68rem;font-weight:700;font-style:italic;font-family:Georgia,serif;cursor:help;margin-left:4px;">i</span>
        </span>
        <form method="post" action="impersonate.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="start">
            <input type="hidden" name="type" value="client">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <button type="submit" class="btn-sm-outline">Log in as</button>
        </form>
        <form method="post" action="pluscities_clients_save.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="toggle_client_approval">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <button type="submit" class="btn-sm-outline"><?= !empty($client['requires_client_approval']) ? 'Turn Off' : 'Turn On' ?> Client Approval</button>
        </form>
        <form method="post" action="pluscities_clients_save.php" style="margin:0;" onsubmit="return confirm('<?= $isCanceled ? 'Reactivate this client? Their pages will stop redirecting and serve normally again.' : 'Cancel this client? After the ' . $graceDays . '-day grace period, all their pages will redirect to their own homepage instead of serving content.' ?>');">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="<?= $isCanceled ? 'reactivate' : 'cancel' ?>">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <button type="submit" class="<?= $isCanceled ? 'btn-sm-outline' : 'btn-sm-danger' ?>"><?= $isCanceled ? 'Reactivate' : 'Cancel Client' ?></button>
        </form>
        <?php endif; ?>
        <?php if ($isSuperAdmin): ?>
        <form method="post" action="pluscities_clients_save.php" style="margin:0;" onsubmit="return confirm('<?= $isSuspended ? 'Un-suspend this site? Pages stay unpublished until manually republished from the Pages screen.' : 'Suspend this site immediately? Every live page for this client is unpublished right away, no grace period.' ?>');">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="<?= $isSuspended ? 'unsuspend_site' : 'suspend_site' ?>">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <button type="submit" class="<?= $isSuspended ? 'btn-sm-outline' : 'btn-sm-danger' ?>"><?= $isSuspended ? 'Un-suspend Site' : 'Suspend Site' ?></button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($canManage): ?>
<div class="pc-card">
    <h3 style="margin-top:0;">Client portal login</h3>
    <p style="font-size:.82rem;color:var(--pc-muted,#52607a);margin-top:0;">
        Lets this client log into their own portal directly, without you impersonating them.
        <?= !empty($client['login']['username']) ? 'Current username: <strong>' . h($client['login']['username']) . '</strong>.' : 'No login set up yet.' ?>
        Leave the password blank to change only the username.
    </p>
    <form method="post" action="pluscities_clients_save.php" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="set_client_login">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <div class="scrm-params-field" style="margin-bottom:0;">
            <label>Username</label>
            <input type="text" name="login_username" value="<?= h($client['login']['username'] ?? '') ?>" autocomplete="off">
        </div>
        <div class="scrm-params-field" style="margin-bottom:0;">
            <label>New password</label>
            <input type="password" name="login_password" autocomplete="new-password" placeholder="Leave blank to keep current">
        </div>
        <button type="submit" class="btn-sm-outline">Save login</button>
    </form>
</div>
<?php endif; ?>

<dialog id="pc-install-dialog" class="pc-dialog">
    <h3 style="margin-top:0;">Install the Plugin</h3>
    <ol style="font-size:.88rem;line-height:1.7;padding-left:20px;margin:0 0 16px;">
        <li>Click <strong>Download Plugin</strong> below to get the plugin's zip file.</li>
        <li>In your WordPress site's admin, go to <strong>Plugins &rarr; Add New &rarr; Upload Plugin</strong>.</li>
        <li>Choose the zip file you downloaded, click <strong>Install Now</strong>, then <strong>Activate</strong>.</li>
        <li>Open the plugin's settings page and paste in your <strong>API Key</strong> (use the <strong>API Key</strong> button on this page to get it).</li>
    </ol>
    <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="btn-sm-outline" id="pc-install-dialog-close">Close</button>
        <button type="button" class="btn-open" id="pc-install-dialog-download">Download Plugin</button>
    </div>
</dialog>

<dialog id="pc-api-key-dialog" class="pc-dialog">
    <h3 style="margin-top:0;">API Key</h3>
    <p id="pc-api-key-status" style="font-size:.84rem;color:var(--pc-muted,#52607a);">Loading&hellip;</p>
    <div id="pc-api-key-body" style="display:none;">
        <input type="text" id="pc-api-key-value" readonly style="width:100%;font-family:monospace;font-size:.84rem;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;box-sizing:border-box;margin-bottom:14px;" onclick="this.select();">
        <div style="display:flex;gap:8px;justify-content:flex-end;">
            <button type="button" class="btn-sm-outline" id="pc-api-key-dialog-close">Close</button>
            <button type="button" class="btn-open" id="pc-api-key-copy">Copy</button>
        </div>
    </div>
</dialog>

<?php if ($isSuperAdmin): ?>
<div class="pc-card" style="border-color:#fecaca;">
    <h3 style="margin-top:0;color:#991b1b;">Danger Zone</h3>
    <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin:0 0 10px;">
        Removes this client from every list — soft delete, not a true wipe: the record moves to a
        quarantine folder and can be restored by hand. Type the exact business name to confirm.
    </p>
    <form method="post" action="pluscities_clients_save.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;"
          onsubmit="return pcConfirmDeleteClient(this, <?= json_encode($businessName) ?>);">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="text" name="confirm_name" placeholder="Type &quot;<?= h($businessName) ?>&quot; to confirm" style="font-size:.84rem;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;min-width:260px;">
        <button type="submit" class="btn-sm-danger">Delete Client</button>
    </form>
</div>
<script>
function pcConfirmDeleteClient(form, expectedName) {
    var typed = form.querySelector('[name="confirm_name"]').value.trim();
    if (typed !== expectedName) {
        alert('Type the exact business name ("' + expectedName + '") to confirm deletion.');
        return false;
    }
    return confirm('Permanently remove "' + expectedName + '" from every list? It can only be restored by hand from the file quarantine afterward.');
}
</script>
<?php endif; ?>
<script>
(function () {
    var installDialog = document.getElementById('pc-install-dialog');
    var downloadBtn = document.getElementById('pc-download-plugin-btn');
    var downloadLink = document.getElementById('pc-download-plugin-link');
    if (downloadBtn && installDialog) {
        downloadBtn.addEventListener('click', function () { installDialog.showModal(); });
    }
    var installClose = document.getElementById('pc-install-dialog-close');
    if (installClose) installClose.addEventListener('click', function () { installDialog.close(); });
    var installDownload = document.getElementById('pc-install-dialog-download');
    if (installDownload && downloadLink) {
        installDownload.addEventListener('click', function () { downloadLink.click(); });
    }

    var apiKeyDialog = document.getElementById('pc-api-key-dialog');
    var apiKeyBtn = document.getElementById('pc-api-key-btn');
    var apiKeyStatus = document.getElementById('pc-api-key-status');
    var apiKeyBody = document.getElementById('pc-api-key-body');
    var apiKeyValue = document.getElementById('pc-api-key-value');
    if (apiKeyBtn && apiKeyDialog) {
        apiKeyBtn.addEventListener('click', function () {
            apiKeyStatus.style.display = '';
            apiKeyStatus.textContent = 'Loading…';
            apiKeyBody.style.display = 'none';
            apiKeyDialog.showModal();
            fetch('pluscities_clients_save.php?action=get_api_key&client_id=<?= rawurlencode($clientId) ?>')
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.error) {
                        apiKeyStatus.textContent = data.error;
                        return;
                    }
                    apiKeyStatus.style.display = 'none';
                    apiKeyBody.style.display = '';
                    apiKeyValue.value = data.api_key;
                })
                .catch(function () { apiKeyStatus.textContent = 'Could not load the API key.'; });
        });
    }
    var apiKeyClose = document.getElementById('pc-api-key-dialog-close');
    if (apiKeyClose) apiKeyClose.addEventListener('click', function () { apiKeyDialog.close(); });
    var apiKeyCopy = document.getElementById('pc-api-key-copy');
    if (apiKeyCopy) {
        apiKeyCopy.addEventListener('click', function () {
            navigator.clipboard.writeText(apiKeyValue.value).then(function () {
                apiKeyDialog.close();
            });
        });
    }
})();
</script>
<?php endif; ?>
<?php lpc_admin_close(); ?>
