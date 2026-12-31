<?php
/**
 * admin/sales_lead.php — Sales CRM add-on's company detail page
 * (SALES_CRM_SPEC.md). Thin view: all data access goes through
 * includes/sales_prospecting.php (the lead itself) and includes/sales_crm.php
 * (statuses, activity, the MT- reference code). Reached by sales.php's
 * business-name links and its "Open lead" jump box, and from the Today
 * and Pipeline tabs.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_customers.php';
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

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = (string) $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}

$statusLabels = sales_crm_status_labels();
$activity = sales_crm_list_activity($id);

$linkedClientId = $lead['status'] === 'won' ? sales_crm_find_client_by_lead_id($id) : null;
$customer = sales_customer_get($id);
// A customer row can exist before any payment has landed — Won (manual or
// otherwise) auto-creates an empty one so Pipeline and Customers never drift
// apart (see sales_crm_change_status()). "Actually paid" is its own check,
// separate from "a row exists," and is what decides which half of the
// Sign-up & Customer card below renders.
$customerPaid = $customer && $customer['upfront_paid_at'] !== '';
$customerStageLabels = sales_customer_stage_labels();
$signupSettings = sales_crm_settings_get();
$latestSignupSent = $customerPaid ? null : sales_customer_latest_signup_sent($id);
$customerCalls = $customerPaid ? sales_customer_list_calls($id) : [];
$customerCallCounts = $customerPaid ? sales_customer_call_counts($id) : null;
$customerFiles = $customerPaid ? sales_customer_list_files($id) : [];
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

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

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
    <?php if ($lead['status'] === 'lost' && $lead['lost_reason'] !== ''): ?>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin:4px 0 0;">Lost reason: <strong><?= h($lead['lost_reason']) ?></strong></p>
    <?php endif; ?>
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

<div class="pc-card">
    <h3 style="margin-top:0;">Sign-up &amp; Customer</h3>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin-top:-8px;">
        A separate system from the status above &mdash; linked only by this lead's ID. Nothing here
        is created until the upfront payment actually lands.
    </p>

    <?php if (!$customerPaid): ?>
        <div class="scrm-field" style="max-width:320px;">
            <label>Price tier to send</label>
            <select id="scrm-signup-trade">
                <?php foreach ($signupSettings['trades'] as $nicheKey => $trade): ?>
                    <option value="<?= h($nicheKey) ?>" data-price="<?= (int) $trade['price'] ?>" data-link="<?= h($trade['stripe_link']) ?>" <?= $nicheKey === $lead['niche'] ? 'selected' : '' ?>>
                        <?= h($trade['label']) ?> &mdash; $<?= (int) $trade['price'] ?>/mo<?= $trade['stripe_link'] === '' ? ' (no Stripe link set in Parameters)' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <p style="margin:10px 0;">
            <button type="button" class="btn-sm-outline" id="scrm-copy-signup-btn">Copy message</button>
            <button type="button" class="btn-sm-outline" id="scrm-mark-sent-btn">Mark as sent</button>
        </p>
        <?php if ($latestSignupSent): ?>
            <p style="font-size:.84rem;color:var(--pc-muted,#52607a);">Link sent <?= h($latestSignupSent['created_at']) ?> UTC &mdash; <?= h($latestSignupSent['outcome']) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <div class="scrm-grid">
            <div>
                <h4 style="margin:0 0 6px;">Order</h4>
                <p style="font-size:.84rem;margin:2px 0;">Stage: <strong><?= h($customerStageLabels[$customer['stage']] ?? $customer['stage']) ?></strong>
                    <select id="scrm-stage-select" style="margin-left:8px;">
                        <?php foreach (sales_customer_manual_stage_options() as $k => $label): ?>
                            <option value="<?= h($k) ?>" <?= $customer['stage'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p style="font-size:.84rem;margin:2px 0;">Payment collected: <strong><?= $customer['upfront_amount'] !== null ? '$' . number_format((float) $customer['upfront_amount'], 2) : '&mdash;' ?></strong><?= $customer['upfront_paid_at'] !== '' ? ' on ' . h($customer['upfront_paid_at']) . ' UTC' : '' ?></p>
                <p style="font-size:.84rem;margin:2px 0;">Monthly price: <strong><?= $customer['monthly_price'] !== null ? '$' . number_format((float) $customer['monthly_price'], 0) : '&mdash;' ?></strong></p>
                <p style="font-size:.84rem;margin:2px 0;">Terms: <strong><?= $customer['terms_accepted'] ? 'Accepted' : 'Not confirmed' ?></strong><?= $customer['terms_version'] !== '' ? ' (v' . h($customer['terms_version']) . ')' : '' ?></p>
                <?php if (!$customer['terms_accepted']): ?><p style="color:#991b1b;font-size:.82rem;">Stripe didn't show the terms as accepted for this payment — check manually.</p><?php endif; ?>
                <?php if ($customer['stripe_customer_id'] !== ''): ?><p style="font-size:.84rem;margin:2px 0;"><a href="https://dashboard.stripe.com/customers/<?= h($customer['stripe_customer_id']) ?>" target="_blank" rel="noopener">View in Stripe &rarr;</a></p><?php endif; ?>
                <?php if ($customer['monthly_started_at'] !== ''): ?><p style="font-size:.84rem;margin:2px 0;">Monthly started: <strong><?= h($customer['monthly_started_at']) ?> UTC</strong></p><?php endif; ?>

                <p style="margin:10px 0 2px;">
                    <?php if ($customer['client_id'] !== ''): ?>
                        <a class="btn-sm-outline" href="pluscities_clients.php?client_id=<?= h($customer['client_id']) ?>">View client &mdash; <?= h($customer['client_id']) ?></a>
                    <?php else: ?>
                        <a class="btn-open" href="pluscities_clients.php?from_lead=<?= (int) $id ?>">Create client</a>
                        <button type="button" class="btn-sm-outline" id="scrm-link-client-btn">Link existing client</button>
                    <?php endif; ?>
                    <button type="button" class="btn-sm-outline" id="scrm-copy-thankyou-btn">Copy thank-you message</button>
                </p>
            </div>
            <div>
                <h4 style="margin:0 0 6px;">Setup form</h4>
                <form id="scrm-setup-form">
                    <div class="scrm-field"><label>Towns bought</label><input type="text" name="setup_towns" value="<?= h($customer['setup_towns']) ?>"></div>
                    <div class="scrm-field"><label>Services bought</label><input type="text" name="setup_services" value="<?= h($customer['setup_services']) ?>"></div>
                    <div class="scrm-field"><label>Phone calls should ring to</label><input type="text" name="setup_phone" value="<?= h($customer['setup_phone']) ?>"></div>
                    <div class="scrm-field"><label>Website access</label><input type="text" name="setup_website_access" value="<?= h($customer['setup_website_access']) ?>"></div>
                    <div class="scrm-field"><label>Claims confirmed (licensed/insured, etc.)</label><input type="text" name="setup_claims" value="<?= h($customer['setup_claims']) ?>"></div>
                    <div class="scrm-field"><label>Who approves the pages</label><input type="text" name="setup_approver" value="<?= h($customer['setup_approver']) ?>"></div>
                    <button type="submit" class="btn-open">Save setup</button>
                    <span id="scrm-setup-saved" style="display:none;color:#166534;font-size:.82rem;margin-left:8px;">Saved</span>
                </form>
            </div>
        </div>

        <h4 style="margin:16px 0 6px;">Calls — <?= (int) $customerCallCounts['counted'] ?> of 5</h4>
        <form id="scrm-call-form" style="display:flex;gap:8px;margin:8px 0;flex-wrap:wrap;">
            <input type="text" name="caller_number" placeholder="Caller's number" style="flex:1;min-width:140px;">
            <input type="number" name="duration_seconds" placeholder="Seconds" style="width:100px;">
            <button type="submit" class="btn-sm-outline">Add call</button>
        </form>
        <div id="scrm-calls-list">
            <?php foreach ($customerCalls as $c): ?>
                <div class="scrm-activity-item" data-call-id="<?= (int) $c['id'] ?>">
                    <?= h($c['call_at']) ?> UTC &middot; <?= h($c['caller_number'] ?: 'unknown number') ?> &middot; <?= (int) $c['duration_seconds'] ?>s
                    &middot; <span class="scrm-call-status"><?= h(str_replace('_', ' ', $c['review_status'])) ?></span>
                    <?php if ($c['review_status'] === 'needs_review'): ?>
                        &middot; <a href="#" class="scrm-call-review" data-call-id="<?= (int) $c['id'] ?>" data-status="counts">Counts</a>
                        &middot; <a href="#" class="scrm-call-review" data-call-id="<?= (int) $c['id'] ?>" data-status="does_not_count">Doesn't count</a>
                    <?php else: ?>
                        &middot; <a href="#" class="scrm-call-review" data-call-id="<?= (int) $c['id'] ?>" data-status="needs_review">Undo</a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <h4 style="margin:16px 0 6px;">Files</h4>
        <div id="scrm-files-list">
            <?php if (!$customerFiles): ?><p style="color:var(--pc-muted,#52607a);font-size:.84rem;">No files yet.</p><?php endif; ?>
            <?php foreach ($customerFiles as $f): ?>
                <div class="scrm-activity-item"><?= h($f['label']) ?> &middot; <?= h($f['original_filename']) ?> &middot; <?= h($f['uploaded_at']) ?> UTC</div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    var leadId = <?= (int) $id ?>;
    var requiresNextStep = <?= json_encode(array_values(array_filter(array_keys($statusLabels), 'sales_crm_status_requires_next_step'))) ?>;
    var requiresLostReason = <?= json_encode(array_values(array_filter(array_keys($statusLabels), 'sales_crm_status_requires_lost_reason'))) ?>;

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

    function promptLostReason() {
        var reason = prompt('Why is this lead lost?');
        if (reason === null || reason.trim() === '') return null;
        return {lost_reason: reason};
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
        if (requiresLostReason.indexOf(status) !== -1) {
            var lr = promptLostReason();
            if (lr === null) { statusSelect.value = prevStatus; return; }
            extra = Object.assign(extra, lr);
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

    /* ---- Sign-up & Customer ---- */
    function postCustomer(data) {
        var body = new URLSearchParams(Object.assign({id: leadId, csrf_token: csrfToken}, data));
        return fetch('sales_customer_save.php', {method: 'POST', body: body}).then(function(r) { return r.json(); });
    }

    var ownerFirstName = <?= json_encode($lead['owner_name'] !== '' ? explode(' ', $lead['owner_name'])[0] : '') ?>;
    var leadTown = <?= json_encode($suggestedTowns[0] ?? '') ?>;
    var signupTemplate = <?= json_encode($signupSettings['signup_message']) ?>;
    var thankyouTemplate = <?= json_encode($signupSettings['thankyou_message']) ?>;
    var refCode = <?= json_encode(sales_crm_reference_code($id)) ?>;

    function fillTemplate(tpl, vars) {
        var out = tpl;
        Object.keys(vars).forEach(function(k) { out = out.split('{' + k + '}').join(vars[k]); });
        return out;
    }

    var signupTradeSelect = document.getElementById('scrm-signup-trade');
    function signupLink() {
        if (!signupTradeSelect) return '';
        var opt = signupTradeSelect.options[signupTradeSelect.selectedIndex];
        var base = opt.dataset.link || '';
        if (base === '') return '';
        return base + (base.indexOf('?') === -1 ? '?' : '&') + 'client_reference_id=' + encodeURIComponent(refCode);
    }

    var copySignupBtn = document.getElementById('scrm-copy-signup-btn');
    if (copySignupBtn) {
        copySignupBtn.addEventListener('click', function() {
            var opt = signupTradeSelect.options[signupTradeSelect.selectedIndex];
            var link = signupLink();
            if (link === '') { alert('No Stripe payment link set for this trade yet — add one in Parameters first.'); return; }
            var text = fillTemplate(signupTemplate, {
                'first name': ownerFirstName, 'town': leadTown, 'link': link, 'price': opt.dataset.price,
            });
            navigator.clipboard.writeText(text).then(function() {
                copySignupBtn.textContent = 'Copied!'; setTimeout(function() { copySignupBtn.textContent = 'Copy message'; }, 1500);
            });
        });
    }

    var markSentBtn = document.getElementById('scrm-mark-sent-btn');
    if (markSentBtn) {
        markSentBtn.addEventListener('click', function() {
            var opt = signupTradeSelect.options[signupTradeSelect.selectedIndex];
            var link = signupLink();
            if (link === '') { alert('No Stripe payment link set for this trade yet — add one in Parameters first.'); return; }
            postCustomer({action: 'mark_link_sent', price_label: opt.textContent.trim(), link: link}).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    }

    var copyThankyouBtn = document.getElementById('scrm-copy-thankyou-btn');
    if (copyThankyouBtn) {
        copyThankyouBtn.addEventListener('click', function() {
            var tomorrow = new Date(); tomorrow.setDate(tomorrow.getDate() + 1);
            var day = tomorrow.toLocaleDateString('en-US', {weekday: 'long'});
            var text = fillTemplate(thankyouTemplate, {'first name': ownerFirstName, 'day': day});
            navigator.clipboard.writeText(text).then(function() {
                copyThankyouBtn.textContent = 'Copied!'; setTimeout(function() { copyThankyouBtn.textContent = 'Copy thank-you message'; }, 1500);
            });
        });
    }

    var stageSelect = document.getElementById('scrm-stage-select');
    if (stageSelect) {
        stageSelect.addEventListener('change', function() {
            postCustomer({action: 'change_stage', stage: stageSelect.value}).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    }

    var setupForm = document.getElementById('scrm-setup-form');
    if (setupForm) {
        setupForm.addEventListener('submit', function(e) {
            e.preventDefault();
            var data = Object.fromEntries(new FormData(setupForm).entries());
            data.action = 'update_setup';
            postCustomer(data).then(function(s) {
                var saved = document.getElementById('scrm-setup-saved');
                if (s.ok) { saved.style.display = 'inline'; setTimeout(function() { saved.style.display = 'none'; }, 2000); }
                else alert(s.error || 'Save failed');
            });
        });
    }

    var callForm = document.getElementById('scrm-call-form');
    if (callForm) {
        callForm.addEventListener('submit', function(e) {
            e.preventDefault();
            var data = Object.fromEntries(new FormData(callForm).entries());
            data.action = 'log_call';
            postCustomer(data).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    }

    document.querySelectorAll('.scrm-call-review').forEach(function(a) {
        a.addEventListener('click', function(e) {
            e.preventDefault();
            postCustomer({action: 'review_call', call_id: a.dataset.callId, status: a.dataset.status}).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    });

    var linkClientBtn = document.getElementById('scrm-link-client-btn');
    if (linkClientBtn) {
        linkClientBtn.addEventListener('click', function() {
            var clientId = prompt('Client ID to link (as shown in its JSON filename, e.g. "apex-dental-institute"):');
            if (!clientId) return;
            postCustomer({action: 'link_existing_client', client_id: clientId.trim()}).then(function(s) {
                if (s.ok) window.location.reload(); else alert(s.error || 'Save failed');
            });
        });
    }
})();
</script>
