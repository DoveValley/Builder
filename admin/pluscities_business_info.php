<?php
/**
 * admin/pluscities_business_info.php — edits the client-level facts the AI
 * writer and validator actually read (pluscities_client_facts_for_writer(),
 * includes/pluscities_writer.php; pluscities_check_banned_phrases()/
 * pluscities_check_invented_prices(), includes/pluscities_validator.php) and
 * the reviews that drive both the reviews_from_city block and the
 * AggregateRating schema (includes/pluscities_schema.php). None of these had
 * any admin UI before this screen — only settable at client-creation time or
 * by hand-editing pluscities_clients/{id}.json — found during the
 * panel-coverage walkthrough, 2026-11-26 (Session 3).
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

// Same "exactly one accessible client -> auto-select, otherwise a chooser"
// fallback as admin/pluscities_photos.php — added so a bare/bookmarked URL
// with no (or a bad) ?client_id= behaves the same way across every
// client-scoped screen instead of just saying "not found".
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Business Info — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Business Info');
?>
<style>
/* .fg's min-width (220px vs the shared 180px) and the textarea rule (the
   shared .pc-form-row input,select rule in admin.src.css doesn't cover
   textarea) are this page's own real differences; the rest of .pc-form-row
   is that shared rule. Found during a 2026-12-23 dedup pass. */
.pc-form-row .fg{flex:1;min-width:220px;}
.pc-form-row textarea{width:100%;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;font-family:inherit;min-height:60px;}
.pc-info-btn{background:none;border:none;color:#2563eb;font-size:1rem;cursor:pointer;padding:0 0 0 4px;vertical-align:middle;}
.pc-info-popup{background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:10px 14px;margin:6px 0 12px;font-size:.8rem;line-height:1.6;color:#1e3a5f;}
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
    pluscities_client_subtabs($clientId, 'business_info');
    $hub = $client['identity']['hubs'][0] ?? ['address' => '', 'phone' => ''];
    $hours = $client['hours'] ?? ['mon_fri' => '', 'sat' => '', 'sun' => ''];
    $niche = pluscities_niche_load($client['niche_id'] ?? '') ?? ['services' => []];
    $clientServices = $client['services'] ?? [];
?>
<p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin:0 0 14px;">
    Real facts the AI writer is allowed to state directly and the validator checks content against —
    a wrong license number or phone here is wrong on every page this client has. Only one hub/location
    is used today (the writer reads <code>hubs[0]</code> only); multiple locations aren't wired up yet.
</p>
<form method="post" action="pluscities_business_info_save.php">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
<input type="hidden" name="client_id" value="<?= h($clientId) ?>">

<div class="pc-card">
    <h3 style="margin-top:0;">Identity &amp; Hub</h3>
    <div class="pc-form-row">
        <div class="fg"><label>Business Name</label>
            <input type="text" name="business_name" value="<?= h($client['identity']['business_name'] ?? '') ?>"></div>
        <div class="fg"><label>Short Business Name <span style="color:var(--pc-muted,#52607a);font-weight:400;">— optional, page titles only</span></label>
            <input type="text" name="short_business_name" value="<?= h($client['short_business_name'] ?? '') ?>" placeholder="Leave blank to use the full Business Name above">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Only used in the &lt;title&gt; tag Google shows in search results — everywhere else
                (page content, schema, legal mentions) still uses the real Business Name above. Set
                this if the full name is long enough to get cut off in search results.
            </p>
        </div>
        <div class="fg"><label>Hub Address</label>
            <input type="text" name="hub_address" value="<?= h($hub['address'] ?? '') ?>"></div>
        <div class="fg"><label>Hub Phone</label>
            <input type="text" name="hub_phone" value="<?= h($hub['phone'] ?? '') ?>"></div>
        <div class="fg"><label>Years in Business</label>
            <input type="number" min="0" name="years_in_business" value="<?= h((string) ($client['years_in_business'] ?? '')) ?>"></div>
    </div>
    <div class="pc-form-row">
        <div class="fg" style="flex-basis:100%;"><label>Contact Us — link to the WordPress contact page</label>
            <input type="text" name="contact_us_url" placeholder="https://example.com/contact/" value="<?= h($client['contact_us_url'] ?? '') ?>">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                When set, every page's hero adds a "Send Us a Message" button next to Call Now, linking here.
                One link for the whole site, same as the phone number above — leave blank to not show the button.
            </p>
        </div>
    </div>
    <div class="pc-form-row">
        <div class="fg"><label>Service Radius (minutes)</label>
            <input type="number" min="0" name="radius_minutes" value="<?= h((string) ($client['radius_minutes'] ?? '')) ?>">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                How far a city can be from the hub (by drive time) and still validate as in-area — set once
                at client creation, editable here since then. A target city outside this radius fails the
                validator's "service radius" check unless marked confirmed by the client.
            </p>
        </div>
    </div>
    <div class="pc-form-row">
        <div class="fg"><label>Hours — Mon-Fri</label>
            <input type="text" name="hours_mon_fri" placeholder="8am-6pm" value="<?= h($hours['mon_fri'] ?? '') ?>"></div>
        <div class="fg"><label>Hours — Sat</label>
            <input type="text" name="hours_sat" placeholder="9am-2pm" value="<?= h($hours['sat'] ?? '') ?>"></div>
        <div class="fg"><label>Hours — Sun</label>
            <input type="text" name="hours_sun" placeholder="Closed" value="<?= h($hours['sun'] ?? '') ?>"></div>
    </div>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Licenses</h3>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
        One per line: <code>number|state|trade</code>. Shown as "[trade] license [number] ([state])" in
        generated content — this is a real claim the validator will fail content over if it's missing
        or wrong.
    </p>
    <textarea name="licenses_lines" placeholder="TACLB123456C|TX|HVAC Contractor"><?php
        foreach (($client['licenses'] ?? []) as $lic) {
            echo h(($lic['number'] ?? '') . '|' . ($lic['state'] ?? '') . '|' . ($lic['trade'] ?? '')) . "\n";
        }
    ?></textarea>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Content Rules &amp; Pricing</h3>
    <div class="pc-form-row">
        <div class="fg"><label>Business Voice/Tone
            <button type="button" class="pc-info-btn" onclick="pcBizToggleInfo('pc-info-voice')" title="How this works">&#9432;</button>
        </label>
            <select name="business_model">
                <option value="company" <?= ($client['business_model'] ?? 'company') === 'company' ? 'selected' : '' ?>>Direct Business ("our team," "our technicians")</option>
                <option value="referral" <?= ($client['business_model'] ?? 'company') === 'referral' ? 'selected' : '' ?>>Referral / Lead-Gen (neutral — independent providers)</option>
            </select>
        </div>
    </div>
    <div id="pc-info-voice" class="pc-info-popup" style="display:none;">
        <strong>Functionally:</strong> controls whether generated page copy can say "our team"/"our
        technicians" (Direct Business) or must stay neutral — "a qualified technician," "the professional
        handling your job" (Referral/Lead-Gen). Matters most for a referral-model site, where a hardcoded
        legal disclaimer already states independent providers do the work — AI copy saying "our technicians"
        directly contradicts that disclaimer.<br><br>
        <strong>Technically:</strong> stored as <code>business_model</code> on this client's record
        (default <code>company</code> — nothing changes for a client that never touches this). Every AI
        writer prompt already carries a small context block (city, service, keywords); this value rides
        along in that same block and is read by one shared instruction function
        (<code>pluscities_keyword_focus_instruction()</code>'s sibling in <code>includes/pluscities_writer.php</code>).
        For Direct Business it adds no instruction at all (today's behavior, unchanged). For Referral/
        Lead-Gen it tells the writer explicitly not to imply in-house staff. Only affects <em>future</em>
        AI writing — existing page content doesn't change until a block is next regenerated.
    </div>
    <div class="pc-form-row">
        <div class="fg" style="flex-basis:100%;"><label>Banned Phrases (comma-separated — on top of whatever the niche's compliance preset already bans)</label>
            <input type="text" name="banned_phrases" value="<?= h(implode(', ', $client['banned_phrases'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Price Ranges — one per line (e.g. "AC Repair: $150-$400")</label>
            <textarea name="price_ranges_lines" placeholder="AC Repair: $150-$400"><?php
                foreach (($client['price_ranges'] ?? []) as $r) {
                    echo h(is_array($r) ? implode(' ', $r) : (string) $r) . "\n";
                }
            ?></textarea>
        </div>
    </div>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Services Offered</h3>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
        Which of this niche's services does this specific business actually offer? This is separate
        from city-size tiers and from which pages already exist — it drives the "other services" links
        shown on every page (so a page never links to a treatment this client doesn't really do), and
        it's used as a second filter (alongside city population) for what gets pre-checked by default
        on the Add Page screen's city &times; service grid. Nothing here deletes an existing page or
        blocks creating one by hand — it only changes defaults and cross-links.
    </p>
    <div class="pc-form-row">
        <label style="display:block;padding:3px 0 6px;font-size:.84rem;font-weight:600;border-bottom:1px solid #f1f5f9;margin-bottom:4px;flex-basis:100%;">
            <input type="checkbox" id="pc-biz-service-select-all"> Select all
        </label>
        <?php foreach ($niche['services'] ?? [] as $svc): ?>
            <label style="display:flex;align-items:center;gap:8px;padding:4px 0;font-size:.84rem;flex-basis:33%;min-width:220px;">
                <input type="checkbox" class="pc-biz-service-cb" name="services[]" value="<?= h($svc['slug']) ?>"
                    <?= in_array($svc['slug'], $clientServices, true) ? 'checked' : '' ?>>
                <?= h($svc['label'] ?? $svc['slug']) ?>
            </label>
        <?php endforeach; ?>
    </div>
</div>
<script>
document.getElementById('pc-biz-service-select-all').addEventListener('change', function() {
    document.querySelectorAll('.pc-biz-service-cb').forEach(function(cb) { cb.checked = document.getElementById('pc-biz-service-select-all').checked; });
});
</script>

<p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:-6px 0 14px;">
    Reviews moved to their own <a href="pluscities_reviews.php?client_id=<?= h($clientId) ?>">Reviews</a> tab, 2026-12-22 —
    real table view, add/delete, CSV import/export, and the on/off switch for the <code>reviews_from_city</code> block.
</p>

<button type="submit" class="btn-open">Save Business Info</button>
</form>
<script>
function pcBizToggleInfo(id) {
    var el = document.getElementById(id);
    el.style.display = (el.style.display === 'none') ? 'block' : 'none';
}
</script>
<?php endif; ?>
<?php lpc_admin_close(); ?>
