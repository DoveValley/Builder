<?php
/**
 * admin/sales_lead.php — Sales CRM add-on's company detail page
 * (SALES_CRM_SPEC.md). Thin view: all data access goes through
 * includes/sales_prospecting.php (the lead itself) and includes/sales_crm.php
 * (statuses, activity, the MT- reference code). Phase 1 only — no demo
 * build button yet (Phase 2) and no Pipeline/Today lists linking here yet
 * (Phases 4-5); reached today by sales.php's business-name links and its
 * "Open lead" jump box.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$id = isset($_GET['id']) ? (int) $_GET['id'] : (isset($_GET['ref']) ? sales_crm_parse_reference((string) $_GET['ref']) : null);
$lead = $id ? sales_get_prospect($id) : null;
if (!$lead) {
    header('Location: sales.php?msg=error:Lead+not+found');
    exit;
}
$id = (int) $lead['id'];
sales_crm_migrate_notes_once($id);

$statusLabels = sales_crm_status_labels();
$activity = sales_crm_list_activity($id);

$linkedClientId = $lead['status'] === 'won' ? sales_crm_find_client_by_lead_id($id) : null;
$demoServices = sales_crm_niche_services((string) $lead['niche']);
$demos = sales_crm_list_demos($id);
$suggestedTowns = array_values(array_filter(array_map('trim', explode(';', (string) ($lead['office_cities'] ?? ''))), fn($v) => $v !== ''));
foreach (explode(',', (string) $lead['target_towns']) as $t) {
    $t = trim($t);
    if ($t !== '' && !in_array($t, $suggestedTowns, true)) $suggestedTowns[] = $t;
}

$quickButtons = [
    'no_answer'      => ['No answer', ''],
    'voicemail'      => ['Voicemail', ''],
    'talked'         => ['Talked', ''],
    'demo_booked'    => ['Demo booked', 'demo_booked'],
    'not_interested' => ['Not interested', 'not_interested'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($lead['business_name'] ?: $lead['domain']) ?> — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.scrm-grid{display:grid;grid-template-columns:1.1fr 1fr;gap:16px;align-items:start;}
.scrm-field{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;}
.scrm-field label{font-size:.78rem;font-weight:600;color:var(--pc-muted,#52607a);}
.scrm-activity-item{border-bottom:1px solid #f1f5f9;padding:8px 0;font-size:.84rem;}
.scrm-activity-meta{color:var(--pc-muted,#52607a);font-size:.74rem;}
.scrm-quick-buttons{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0;}
.scrm-top{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;}
.scrm-ref{font-family:monospace;color:var(--pc-muted,#52607a);}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>

<div class="pc-card">
    <div class="scrm-top">
        <div>
            <h2 style="margin:0 0 4px;"><?= h($lead['business_name'] ?: $lead['domain']) ?></h2>
            <span class="scrm-ref"><?= h(sales_crm_reference_code($id)) ?></span>
            &middot; <a href="<?= h($lead['website_url'] ?: ('https://' . $lead['domain'])) ?>" target="_blank" rel="noopener"><?= h($lead['domain']) ?></a>
            <?php if ($lead['phone'] !== ''): ?> &middot; <a href="tel:<?= h(preg_replace('/[^0-9+]/', '', $lead['phone'])) ?>"><?= h($lead['phone']) ?></a><?php endif; ?>
        </div>
        <div>
            <select id="scrm-status-select">
                <?php foreach ($statusLabels as $k => $label): ?>
                    <option value="<?= h($k) ?>" <?= $lead['status'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin:8px 0 0;">
        Next step: <strong id="scrm-next-step-display"><?= $lead['next_step'] !== '' ? h($lead['next_step']) : '—' ?></strong>
        <?php if ($lead['next_step_date'] !== ''): ?> on <strong><?= h($lead['next_step_date']) ?></strong><?php endif; ?>
    </p>
    <?php if ($lead['status'] === 'won'): ?>
        <p style="margin:10px 0 0;">
            <?php if ($linkedClientId): ?>
                <a class="btn-sm-outline" href="pluscities_clients.php?client_id=<?= h($linkedClientId) ?>">View client &mdash; <?= h($linkedClientId) ?></a>
            <?php else: ?>
                <a class="btn-open" href="pluscities_clients.php?from_lead=<?= (int) $id ?>">Create client</a>
            <?php endif; ?>
        </p>
    <?php endif; ?>
</div>

<div class="scrm-grid">
    <div class="pc-card">
        <h3 style="margin-top:0;">Details</h3>
        <form id="scrm-details-form">
            <div class="scrm-field"><label>Owner</label><input type="text" name="owner_name" value="<?= h($lead['owner_name']) ?>"></div>
            <div class="scrm-field"><label>Email</label><input type="email" name="email" value="<?= h($lead['email']) ?>"></div>
            <div class="scrm-field"><label>Mailing street</label><input type="text" name="mailing_street" value="<?= h($lead['mailing_street']) ?>"></div>
            <div style="display:flex;gap:8px;">
                <div class="scrm-field" style="flex:2;"><label>City</label><input type="text" name="mailing_city" value="<?= h($lead['mailing_city']) ?>"></div>
                <div class="scrm-field" style="flex:1;"><label>State</label><input type="text" name="mailing_state" value="<?= h($lead['mailing_state']) ?>" maxlength="2"></div>
                <div class="scrm-field" style="flex:1;"><label>Zip</label><input type="text" name="mailing_zip" value="<?= h($lead['mailing_zip']) ?>"></div>
            </div>
            <div class="scrm-field"><label>Target towns (comma-separated)</label><input type="text" name="target_towns" value="<?= h($lead['target_towns']) ?>"></div>
            <div style="display:flex;gap:8px;">
                <div class="scrm-field" style="flex:1;"><label>Price quoted</label><input type="number" step="0.01" name="price_quoted" value="<?= h((string) $lead['price_quoted']) ?>"></div>
                <div class="scrm-field" style="flex:2;"><label>Offer</label><input type="text" name="offer" value="<?= h($lead['offer']) ?>"></div>
            </div>
            <button type="submit" class="btn-open">Save details</button>
            <span id="scrm-details-saved" style="display:none;color:#166534;font-size:.82rem;margin-left:8px;">Saved</span>
        </form>
    </div>

    <div class="pc-card">
        <h3 style="margin-top:0;">Demos</h3>
        <?php if (!$demoServices): ?>
            <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">No demo support for niche "<?= h($lead['niche']) ?>" yet — add it to sales_crm_niche_map() in includes/sales_crm_demo.php first.</p>
        <?php else: ?>
            <form id="scrm-demo-form">
                <div class="scrm-field">
                    <label>Service</label>
                    <select name="service">
                        <?php foreach ($demoServices as $svc): ?>
                            <option value="<?= h($svc['slug']) ?>"><?= h($svc['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:flex;gap:8px;">
                    <div class="scrm-field" style="flex:2;"><label>Town</label><input type="text" name="city" placeholder="e.g. Keller" required></div>
                    <div class="scrm-field" style="flex:1;"><label>State</label><input type="text" name="state" maxlength="2" placeholder="TX" required></div>
                </div>
                <?php if ($suggestedTowns): ?>
                    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
                        Suggested: <?php foreach ($suggestedTowns as $t): ?><a href="#" class="scrm-town-suggest" data-town="<?= h($t) ?>"><?= h($t) ?></a> <?php endforeach; ?>
                    </p>
                <?php endif; ?>
                <button type="submit" class="btn-open">Build demo + printout</button>
            </form>
        <?php endif; ?>
        <div id="scrm-demo-list" style="margin-top:12px;">
            <?php foreach ($demos as $d): ?>
                <div class="scrm-activity-item" data-demo-id="<?= (int) $d['id'] ?>" data-demo-status="<?= h($d['status']) ?>">
                    <strong><?= h($d['service']) ?> — <?= h($d['city']) ?>, <?= h($d['state']) ?></strong>
                    &middot; <span class="scrm-demo-status-label"><?= h(ucfirst($d['status'])) ?></span>
                    <?php if ($d['status'] === 'ready'): ?>
                        &middot; <a href="/preview/<?= h($d['token']) ?>" target="_blank">Open</a>
                        &middot; <a href="#" class="scrm-copy-link" data-url="<?= h(rtrim(MORETOWNS_PREVIEW_BASE_URL, '/')) ?>/preview/<?= h($d['token']) ?>">Copy link</a>
                        <?php if ($d['png_path'] !== ''): ?> &middot; <a href="sales_demo_asset.php?token=<?= h($d['token']) ?>&file=shot.png" target="_blank">View image</a><?php endif; ?>
                        <?php if ($d['pdf_path'] !== ''): ?> &middot; <a href="sales_demo_asset.php?token=<?= h($d['token']) ?>&file=packet.pdf" target="_blank">Print</a><?php endif; ?>
                    <?php elseif ($d['status'] === 'failed'): ?>
                        &middot; <span style="color:#991b1b;"><?= h($d['error']) ?></span>
                        &middot; <a href="#" class="scrm-rebuild-btn" data-service="<?= h($d['service']) ?>" data-city="<?= h($d['city']) ?>" data-state="<?= h($d['state']) ?>">Rebuild</a>
                    <?php endif; ?>
                    <div class="scrm-activity-meta"><?= h($d['created_at']) ?> UTC &middot; opened <?= (int) $d['open_count'] ?>×</div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Activity</h3>
    <div class="scrm-quick-buttons">
        <?php foreach ($quickButtons as $key => [$label, $statusOnClick]): ?>
            <button type="button" class="btn-sm-outline scrm-quick-btn" data-outcome="<?= h($label) ?>" data-status="<?= h($statusOnClick) ?>"><?= h($label) ?></button>
        <?php endforeach; ?>
    </div>
    <form id="scrm-note-form" style="display:flex;gap:8px;margin:8px 0;">
        <input type="text" name="body" placeholder="Add a note…" style="flex:1;">
        <button type="submit" class="btn-sm-outline">Add note</button>
    </form>
    <div id="scrm-activity-list">
        <?php if (!$activity): ?>
            <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">No activity logged yet.</p>
        <?php endif; ?>
        <?php foreach ($activity as $a): ?>
            <div class="scrm-activity-item">
                <div><?= h($a['outcome'] !== '' ? $a['outcome'] : ucfirst($a['type'])) ?><?= $a['body'] !== '' ? ': ' . h($a['body']) : '' ?></div>
                <div class="scrm-activity-meta"><?= h($a['created_at']) ?> UTC</div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    var leadId = <?= (int) $id ?>;
    var requiresNextStep = <?= json_encode(array_values(array_filter(array_keys($statusLabels), 'sales_crm_status_requires_next_step'))) ?>;

    function post(data) {
        var body = new URLSearchParams(Object.assign({id: leadId, csrf_token: csrfToken}, data));
        return fetch('sales_lead_save.php', {method: 'POST', body: body}).then(function(r) { return r.json(); });
    }

    function promptNextStep() {
        var today = new Date();
        today.setDate(today.getDate() + 1);
        var suggested = today.toISOString().slice(0, 10);
        var step = prompt('Next step (e.g. "First call"):', 'First call');
        if (step === null) return null;
        var date = prompt('Next step date (YYYY-MM-DD):', suggested);
        if (date === null) return null;
        return {next_step: step, next_step_date: date};
    }

    var statusSelect = document.getElementById('scrm-status-select');
    var prevStatus = statusSelect.value;
    statusSelect.addEventListener('change', function() {
        var status = statusSelect.value;
        var extra = {};
        if (requiresNextStep.indexOf(status) !== -1) {
            var ns = promptNextStep();
            if (ns === null) { statusSelect.value = prevStatus; return; }
            extra = ns;
        }
        post(Object.assign({action: 'change_status', status: status}, extra)).then(function(s) {
            if (!s.ok) { alert(s.error || 'Save failed'); statusSelect.value = prevStatus; return; }
            prevStatus = status;
            window.location.reload();
        });
    });

    document.getElementById('scrm-details-form').addEventListener('submit', function(e) {
        e.preventDefault();
        var data = Object.fromEntries(new FormData(e.target).entries());
        data.action = 'update_details';
        post(data).then(function(s) {
            var saved = document.getElementById('scrm-details-saved');
            if (s.ok) { saved.style.display = 'inline'; setTimeout(function() { saved.style.display = 'none'; }, 2000); }
            else { alert(s.error || 'Save failed'); }
        });
    });

    document.getElementById('scrm-note-form').addEventListener('submit', function(e) {
        e.preventDefault();
        var input = e.target.querySelector('[name=body]');
        if (!input.value.trim()) return;
        post({action: 'log_activity', type: 'note', body: input.value}).then(function(s) {
            if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
        });
    });

    var demoForm = document.getElementById('scrm-demo-form');
    if (demoForm) {
        document.querySelectorAll('.scrm-town-suggest').forEach(function(a) {
            a.addEventListener('click', function(e) {
                e.preventDefault();
                var parts = a.dataset.town.split(',');
                demoForm.querySelector('[name=city]').value = (parts[0] || '').trim();
                demoForm.querySelector('[name=state]').value = (parts[1] || '').trim();
            });
        });
        demoForm.addEventListener('submit', function(e) {
            e.preventDefault();
            var data = Object.fromEntries(new FormData(demoForm).entries());
            data.action = 'queue_demo';
            post(data).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Could not start the build');
            });
        });
    }

    document.querySelectorAll('.scrm-rebuild-btn').forEach(function(a) {
        a.addEventListener('click', function(e) {
            e.preventDefault();
            post({action: 'queue_demo', service: a.dataset.service, city: a.dataset.city, state: a.dataset.state}).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Could not start the rebuild');
            });
        });
    });

    document.querySelectorAll('.scrm-copy-link').forEach(function(a) {
        a.addEventListener('click', function(e) {
            e.preventDefault();
            navigator.clipboard.writeText(a.dataset.url).then(function() {
                var old = a.textContent; a.textContent = 'Copied!'; setTimeout(function() { a.textContent = old; }, 1500);
            });
        });
    });

    // Background job per the spec — Scott can leave the page; while anything
    // here is still queued/building, poll for it to finish instead of making
    // him manually refresh.
    if (document.querySelector('[data-demo-status="queued"], [data-demo-status="building"]')) {
        setTimeout(function() { window.location.reload(); }, 8000);
    }

    document.querySelectorAll('.scrm-quick-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var outcome = btn.dataset.outcome;
            var status = btn.dataset.status;
            var extra = {action: 'log_activity', type: 'call', outcome: outcome};
            if (status) {
                var ns = promptNextStep();
                if (ns === null) return;
                extra.status = status;
                extra.next_step = ns.next_step;
                extra.next_step_date = ns.next_step_date;
            } else {
                var ns2 = promptNextStep();
                if (ns2 === null) return;
                extra.next_step = ns2.next_step;
                extra.next_step_date = ns2.next_step_date;
            }
            post(extra).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    });
})();
</script>
