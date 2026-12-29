<?php
/**
 * admin/pluscities_hub_edit.php — edits a client's hub/listing page: whether
 * it exists at all (`hub_content.enabled`), where it lives (top-level
 * `url_base_path`), whether/what the "All Service Areas" pill link on other
 * pages says (`hub_content.pill_enabled`/`pill_text`), and its own text/format
 * (`hub_content.top_text`/`footer_text`/`hub_city_format*`). The hub page's
 * city list itself is derived automatically from the client's live pages —
 * this screen only edits the settings/text/format around that list. New
 * 2026-11-22, see project_lpc_to_pluscities_migration in memory ("Project
 * B"); City Area Format + whole-page layout restored 2026-11-24; Page
 * Settings (enabled/slug/pill) added 2026-11-25.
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
<title>Service Area Page — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Service Area Page');
?>
<style>
/* .fg's min-width (280px, the widest of any screen — these are long-text
   fields) and the textarea rule (own padding/min-height, and the shared
   .pc-form-row input,select rule in admin.src.css doesn't cover textarea
   anyway) are this page's own real differences; the rest of .pc-form-row
   is that shared rule. Found during a 2026-12-23 dedup pass. */
.pc-form-row .fg{flex:1;min-width:280px;}
.pc-form-row textarea{width:100%;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;font-family:inherit;min-height:90px;}
.pc-info-btn{background:none;border:none;color:#2563eb;font-size:1rem;cursor:pointer;padding:0 0 0 4px;vertical-align:middle;}
.pc-info-popup{background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:10px 14px;margin:6px 0 12px;font-size:.8rem;line-height:1.6;color:#1e3a5f;}
.pc-info-popup pre{background:#1e293b;color:#e2e8f0;border-radius:6px;padding:10px 12px;font-size:.76rem;overflow-x:auto;margin:6px 0;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if (!$client): ?>
    <div class="lpc-empty"><h2>Client not found</h2><p>No client with id <code><?= h($clientId) ?></code> (or you don't have access to it).</p></div>
<?php else:
    $hub = $client['hub_content'] ?? ['top_text' => '', 'footer_text' => '', 'hub_city_format' => 'simple', 'hub_city_format_custom' => ''];
    $businessName = (string) ($client['identity']['business_name'] ?? $clientId);

    $db = pluscities_db();
    $stmt = $db->prepare('SELECT city_id FROM pages WHERE client_id = ? AND status = "live" GROUP BY city_id ORDER BY city_id');
    $stmt->execute([$clientId]);
    $liveCities = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'city_id');

    $topTextVal    = trim((string) ($hub['top_text'] ?? '')) !== '' ? $hub['top_text'] : pluscities_hub_default_top_text();
    $footerTextVal = trim((string) ($hub['footer_text'] ?? '')) !== '' ? $hub['footer_text'] : pluscities_hub_default_footer_text();
    $cityFormat    = $hub['hub_city_format'] ?? 'simple';
    $cityFormatCustomVal = (string) ($hub['hub_city_format_custom'] ?? '');
    $enabled       = $hub['enabled'] ?? true;
    $pillEnabled   = $hub['pill_enabled'] ?? true;
    $pillTextVal   = (string) ($hub['pill_text'] ?? '');
    $urlBasePath   = (string) ($client['url_base_path'] ?? 'service-area');
    $liveUrl       = 'https://' . trim((string) ($client['domain'] ?? '')) . '/' . trim($urlBasePath, '/') . '/';
    $slugPattern   = (string) ($client['slug_pattern'] ?? '');
    $prefixServicePages = $client['prefix_service_pages'] ?? true;
    $coreCityId    = (string) ($client['core_city_id'] ?? '');
    $coreSlugPattern = (string) ($client['core_slug_pattern'] ?? '');
    $targetCityIds = array_column((array) ($client['target_cities'] ?? []), 'city_id');

    $useLocations  = !empty($hub['use_locations']);
    $locationLabel = trim((string) ($hub['location_label'] ?? '')) !== '' ? (string) $hub['location_label'] : 'Location';
    $locations     = is_array($hub['locations'] ?? null) ? $hub['locations'] : [];
    $cityLocations = is_array($hub['city_locations'] ?? null) ? $hub['city_locations'] : [];

    $layoutMode    = (string) ($hub['layout_mode'] ?? 'builtin');
    $customHtmlVal = (string) ($hub['custom_html'] ?? '');

    pluscities_client_subtabs($clientId, 'hub_edit');
    // "Live" here means someone could actually be looking at this page or
    // have it indexed/bookmarked today — same bar pluscities_page.php uses
    // for its own slug-change guard. A disabled page or a client with no
    // domain configured yet can't have real outside traffic, so those two
    // risky fields below are safe to change freely in that case.
    $hubIsLive = $enabled && trim((string) ($client['domain'] ?? '')) !== '';
?>
<div class="pc-card">
    <strong style="font-size:.88rem;">How this page works</strong>
    <ol style="margin:8px 0 0;padding-left:20px;line-height:1.85;font-size:.84rem;">
        <li>The city and service list below is automatic — it's built from whatever pages are actually
            live. You don't type it in.</li>
        <li>Want to group cities under named locations (branches, regions, whatever fits)? Add locations
            and assign cities to them further down. This is optional and always available, whether or
            not you use it yet.</li>
        <li>By default, the page uses the <strong>Built-in Layout</strong> — pick a format (Simple List,
            Compact Grid, etc.), and if you've set up locations, they'll be grouped automatically.</li>
        <li>Need something the built-in layout can't do? Switch to <strong>Custom Layout</strong> — write
            your own HTML, using shortcodes for cities, services, and locations to pull in the real
            data.</li>
        <li>Only one applies at a time: Built-in or Custom — not both. Switching to Custom turns off the
            Format and Location-grouping settings, since your own HTML replaces them.</li>
        <li>In Custom Layout, grouping by location is your choice, not a setting — use the location
            shortcode if you want grouping, or the plain city shortcode if you don't.</li>
        <li>Don't need any of this? Leave everything at its defaults — the page looks exactly like a
            simple list of cities and services, no setup required.</li>
    </ol>
</div>

<form method="post" action="pluscities_hub_edit_save.php" id="pc-settings-form">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
<input type="hidden" name="client_id" value="<?= h($clientId) ?>">
<input type="hidden" name="which" value="settings">

<div class="pc-card">
    <strong style="font-size:.88rem;">Page Settings</strong>
    <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
        Whether this page exists at all, where it lives, and whether other pages link to it. Turning the
        page off also stops showing the pill link below (nothing left to send visitors to); the pill link
        itself can also be turned off independently while keeping the page live.
    </p>
    <div class="pc-form-row">
        <div class="fg" style="min-width:260px;">
            <label>
                <input type="hidden" name="enabled" value="0">
                <input type="checkbox" name="enabled" value="1" id="pc-hub-enabled" data-original="<?= $enabled ? '1' : '0' ?>" data-live="<?= $hubIsLive ? '1' : '0' ?>" <?= $enabled ? 'checked' : '' ?> style="width:auto;margin-right:6px;vertical-align:middle;">
                Service Area Page enabled
            </label>
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Off means the page stops serving entirely (visitors get a 404) — use this if the page isn't
                ready yet, or you'd rather not expose a hub page for this client at all.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>URL slug</label>
            <input type="text" name="url_base_path" id="pc-hub-slug-input" value="<?= h($urlBasePath) ?>" data-original="<?= h($urlBasePath) ?>" data-live="<?= $hubIsLive ? '1' : '0' ?>" data-live-url="<?= h($liveUrl) ?>" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;width:100%;">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                e.g. <code>service-area</code> → the page lives at <code>/service-area/</code>. Changing this
                takes effect on every already-live page's link to this page immediately — nothing to
                regenerate or republish.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>Slug pattern — new pages only</label>
            <input type="text" name="slug_pattern" value="<?= h($slugPattern) ?>" placeholder="{city}-{state}/{service} (default)" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;width:100%;">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Tokens: <code>{primary_keyword}</code>, <code>{city}</code>, <code>{state}</code>,
                <code>{service}</code> — e.g. <code>{primary_keyword}-{city}-{state}</code> →
                <code>botox-corpus-christi-tx</code>. Only applies to pages built <strong>after</strong> you
                change this — it never changes a page that already exists. To change one existing page's URL,
                edit its Slug field directly on that page.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>
                <input type="hidden" name="prefix_service_pages" value="0">
                <input type="checkbox" name="prefix_service_pages" value="1" <?= $prefixServicePages ? 'checked' : '' ?> style="width:auto;margin-right:6px;vertical-align:middle;">
                Service pages live under <code>/<?= h($urlBasePath) ?>/</code>
            </label>
            <p style="font-size:.86rem;margin:4px 0 0;">
                <strong>Checked = YES, nest it under <code>/<?= h($urlBasePath) ?>/</code></strong>
                (default) — a service page's URL is <code>/<?= h($urlBasePath) ?>/botox-corpus-christi-tx/</code>.<br>
                <strong>Unchecked = NO, drop straight to the root</strong> — a service page's URL is
                <code>/botox-corpus-christi-tx/</code> instead.
            </p>
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:8px 0 0;">
                Only turn this off if you're sure nothing else on this client's real site already uses that
                exact URL — there's no automatic collision check against the rest of their site. Only applies
                to pages built <strong>after</strong> you change this, same as the Slug Pattern above. The
                Service Area hub page itself always keeps its own URL slug (above), regardless of this setting.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>Core city <span style="color:var(--pc-muted,#52607a);font-weight:400;">— optional</span></label>
            <select name="core_city_id" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;width:100%;">
                <option value="">&mdash; None (pure service-area client) &mdash;</option>
                <?php foreach ($targetCityIds as $tcid): ?>
                    <option value="<?= h($tcid) ?>" <?= $coreCityId === $tcid ? 'selected' : '' ?>><?= h(pluscities_city_label($tcid)) ?></option>
                <?php endforeach; ?>
            </select>
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Set this only if the client has a real location customers visit, and that city is the one
                it's in. Leave it on "None" for a service-area-only client — nothing else on this screen
                behaves any differently either way.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>Core city slug pattern — new pages only</label>
            <input type="text" name="core_slug_pattern" value="<?= h($coreSlugPattern) ?>" placeholder="{primary_keyword}-{city}-{state} (default, no prefix)" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;width:100%;">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Only used for the one city picked above, and only if it's set. That page never gets nested
                under <code>/<?= h($urlBasePath) ?>/</code>, regardless of the setting above — e.g.
                <code>botox-hallandale-beach-fl</code> at the site root, not
                <code>/<?= h($urlBasePath) ?>/botox-hallandale-beach-fl/</code>.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>
                <input type="hidden" name="pill_enabled" value="0">
                <input type="checkbox" name="pill_enabled" value="1" <?= $pillEnabled ? 'checked' : '' ?> style="width:auto;margin-right:6px;vertical-align:middle;">
                Show the pill link on other pages
            </label>
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Shows a floating pill in the bottom-right corner of every page on the site, linking back to
                this page — plus a matching link in each city/service page's own "Related Services" band.
                Turn it off here if you'd rather not show either.
            </p>
        </div>
        <div class="fg" style="min-width:260px;">
            <label>Pill text</label>
            <input type="text" name="pill_text" value="<?= h($pillTextVal) ?>" placeholder="All Service Areas (default)" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;width:100%;">
        </div>
    </div>
    <button type="submit" class="btn-open" style="margin-top:14px;">Save Page Settings</button>
</div>
</form>

<div class="pc-card">
    <h3 style="margin-top:0;">Service Area Page — <?= h($businessName) ?></h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        The list of cities below is automatic — it's every page currently published for this client.
        This screen only edits the text and format around that list. Currently live: <?php
            if ($liveCities) {
                echo h(implode(', ', array_map('pluscities_city_label', $liveCities)));
            } else {
                echo '<em>none yet</em>';
            }
        ?>
        &middot;
        <?php if (!$enabled): ?>
            <strong style="color:#991b1b;">Page is currently disabled</strong>
        <?php elseif (trim((string) ($client['domain'] ?? '')) !== ''): ?>
            <a href="<?= h($liveUrl) ?>" target="_blank" rel="noopener">View the live page &#8599;</a>
        <?php else: ?>
            <em>No domain set for this client yet</em>
        <?php endif; ?>
    </p>

    <button type="button" class="btn-sm-outline" onclick="pcHubTogglePreview()" style="margin-bottom:10px;">Show Live Preview</button>
    <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:-6px 0 10px;">
        Updates instantly as you type below — no Save needed. This is NOT the client's real theme (no real
        header/footer/CSS), just a quick check of your actual text and city format choice.
    </p>
    <div id="pc-hub-preview" style="display:none;border:1px solid #e5e7eb;border-radius:10px;padding:20px;margin-bottom:16px;background:#fafafa;">
        <p style="text-align:center;color:#9ca3af;font-size:.72rem;letter-spacing:.05em;text-transform:uppercase;margin:0 0 16px;border-top:1px dashed #d1d5db;padding-top:8px;">&mdash; Top of Page &mdash;</p>
        <div id="pc-hub-preview-top" style="margin:0 0 20px;"></div>
        <div id="pc-hub-preview-cities" style="display:flex;gap:16px;flex-wrap:wrap;margin:0 0 16px;">
            <div id="pc-hub-preview-simple" style="border:1px solid rgba(0,0,0,.1);border-left:4px solid #2563eb;border-radius:10px;padding:14px 16px;min-width:200px;">
                <div style="font-weight:600;margin:0 0 8px;">Example City</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;">Service One</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;margin-top:4px;">Service Two</div>
            </div>
            <div id="pc-hub-preview-compact" style="display:none;border-bottom:1px solid rgba(0,0,0,.08);padding:8px 0;align-items:baseline;gap:10px;min-width:200px;">
                <span style="font-weight:600;">Example City</span>
                <span style="color:#2563eb;font-weight:600;font-size:.88rem;">Service One</span>
                <span style="color:#2563eb;font-weight:600;font-size:.88rem;">Service Two</span>
            </div>
            <div id="pc-hub-preview-detailed" style="display:none;border:1px solid rgba(0,0,0,.1);border-left:4px solid #2563eb;border-radius:10px;padding:14px 16px;min-width:200px;">
                <div style="font-weight:600;margin:0 0 8px;">Example City</div>
                <div style="font-size:.78rem;opacity:.7;margin:0 0 8px;">2 services available</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;">Service One</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;margin-top:4px;">Service Two</div>
            </div>
            <div id="pc-hub-preview-custom" style="display:none;min-width:200px;"></div>
        </div>
        <p style="text-align:center;color:#9ca3af;font-size:.72rem;letter-spacing:.05em;text-transform:uppercase;margin:0 0 16px;border-top:1px dashed #d1d5db;padding-top:8px;">&mdash; Bottom of Page &mdash;</p>
        <div id="pc-hub-preview-footer"></div>
    </div>
</div>

<form method="post" action="pluscities_hub_edit_save.php" id="pc-content-form">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
<input type="hidden" name="client_id" value="<?= h($clientId) ?>">
<input type="hidden" name="which" value="content">

<div class="pc-card">
    <strong style="font-size:.88rem;">1. Top Text</strong>
    <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
        One box for the whole top of the page — type real HTML directly. This page has no heading of its
        own, so put a heading tag around your title to make it bold and sized like a real one
        (<code>&lt;h2&gt;Service Area&lt;/h2&gt;</code> is the default). Leave a blank line between chunks
        for a real paragraph break, and the same basic tags as Footer Text work here too
        (<code>&lt;strong&gt;</code>, <code>&lt;em&gt;</code>, <code>&lt;a href="..."&gt;</code>,
        <code>&lt;ul&gt;&lt;li&gt;</code>), and <code>{{business_name}}</code> always substitutes the current
        business name instead of going stale if it's ever renamed. A plain blank line has no visible height
        on its own — put <code>&amp;nbsp;</code> on its own line instead if you want real vertical space. A
        client with no top text of its own starts with the heading plus a spacer line above and below it,
        already filled in — delete or edit any part of it, same as Footer Text.
    </p>
    <div class="form-group" style="margin-bottom:10px;">
        <textarea id="pc-hub-top-text" name="top_text" rows="6" style="width:100%;font-family:inherit;font-size:.85rem;"
        ><?= h($topTextVal) ?></textarea>
    </div>
</div>

<div class="pc-card">
    <strong style="font-size:.88rem;">2. City Area Format (Built-in Layout)</strong>
    <button type="button" class="pc-info-btn" onclick="pcHubToggleInfo('pc-info-builtin')" title="Example">&#9432;</button>
    <div id="pc-info-builtin" class="pc-info-popup" style="display:none;">
        <strong>No setup needed.</strong> Example: live pages for Dallas, Austin, and Houston
        automatically show up as a plain list — no steps required to get this.
    </div>
    <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
        Controls how each city is shown in the grid below the intro text. <strong>Simple List</strong>
        (the default) is a card per city with its name and a plain list of service links.
        <strong>Compact Grid</strong> packs every city into a single dense row instead of a card, with its
        services running inline — reads better once there are a lot of cities. <strong>Detailed Card</strong>
        is the same card as Simple List, plus a one-line "N services available" count above the links.
        <strong>Custom HTML</strong> lets you write your own markup for the card instead of picking one of
        the three above. (This is per-city only — see Custom Layout further down for control over the
        whole page's structure.)
    </p>

    <button type="button" class="btn-sm-outline" onclick="pcHubToggleExamples()" style="margin-bottom:10px;">Show Format Examples</button>
    <div id="pc-hub-format-examples" style="display:none;margin-bottom:14px;gap:16px;flex-wrap:wrap;">
        <div style="flex:1;min-width:200px;">
            <p style="font-size:.75rem;font-weight:600;color:#374151;margin:0 0 6px;">Simple List</p>
            <div style="border:1px solid rgba(0,0,0,.1);border-left:4px solid #2563eb;border-radius:10px;padding:14px 16px;">
                <div style="font-weight:600;margin:0 0 8px;">Example City</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;">Service One</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;margin-top:4px;">Service Two</div>
            </div>
        </div>
        <div style="flex:1;min-width:200px;">
            <p style="font-size:.75rem;font-weight:600;color:#374151;margin:0 0 6px;">Compact Grid</p>
            <div style="border-bottom:1px solid rgba(0,0,0,.08);padding:8px 0;display:flex;align-items:baseline;gap:10px;">
                <span style="font-weight:600;">Example City</span>
                <span style="color:#2563eb;font-weight:600;font-size:.88rem;">Service One</span>
                <span style="color:#2563eb;font-weight:600;font-size:.88rem;">Service Two</span>
            </div>
        </div>
        <div style="flex:1;min-width:200px;">
            <p style="font-size:.75rem;font-weight:600;color:#374151;margin:0 0 6px;">Detailed Card</p>
            <div style="border:1px solid rgba(0,0,0,.1);border-left:4px solid #2563eb;border-radius:10px;padding:14px 16px;">
                <div style="font-weight:600;margin:0 0 8px;">Example City</div>
                <div style="font-size:.78rem;opacity:.7;margin:0 0 8px;">2 services available</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;">Service One</div>
                <div style="color:#2563eb;font-weight:600;font-size:.88rem;margin-top:4px;">Service Two</div>
            </div>
        </div>
    </div>

    <div class="pc-form-row">
        <div class="form-group">
            <label>Format</label>
            <select id="pc-hub-format" name="hub_city_format" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;">
                <?php foreach (['simple' => 'Simple List (default)', 'compact' => 'Compact Grid', 'detailed' => 'Detailed Card', 'custom' => 'Custom HTML'] as $val => $lbl): ?>
                    <option value="<?= h($val) ?>" <?= $cityFormat === $val ? 'selected' : '' ?>><?= h($lbl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group" style="flex:1;min-width:100%;margin-top:10px;">
            <label>Custom HTML (only used when "Custom HTML" is selected above)</label>
            <textarea id="pc-hub-format-custom" name="hub_city_format_custom" rows="4" style="width:100%;font-family:monospace;font-size:.82rem;" placeholder="<div>{{city}}{{services}}</div>"><?= h($cityFormatCustomVal) ?></textarea>
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:6px 0 0;">
                Write real HTML here. Two placeholders get swapped in for each city when the page renders:
                <code>{{city}}</code> becomes that city's name, and <code>{{services}}</code> becomes the
                ready-made list of service links (you don't have to build the links yourself — just put
                <code>{{services}}</code> wherever you want that list to appear). Left blank, Custom HTML
                falls back to the Simple List layout.
            </p>
        </div>
    </div>
</div>

<div class="pc-card">
    <strong style="font-size:.88rem;">3. Footer Text</strong>
    <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
        Freeform text rendered below the city grid, at the very bottom of the page. Leave a blank line
        between chunks of text for a real paragraph break, and the same basic tags as Top Text work here
        too (<code>&lt;strong&gt;</code>, <code>&lt;em&gt;</code>, <code>&lt;a href="..."&gt;</code>,
        <code>&lt;ul&gt;&lt;li&gt;</code>, and <code>{{business_name}}</code> instead of typing the name
        directly) if you want them. A plain blank line has no visible height on its own — if you actually
        want vertical space here, put <code>&amp;nbsp;</code> on its own line instead of leaving it truly
        empty. A client with no footer text of its own starts with 10 of those spacer lines already in
        place, each with real visible height on the live page — delete any you don't want, or add more the
        same way.
    </p>
    <div class="form-group" style="margin-bottom:10px;">
        <textarea id="pc-hub-footer-text" name="footer_text" rows="8" style="width:100%;font-family:inherit;"><?= h($footerTextVal) ?></textarea>
    </div>
</div>

<div class="pc-card">
    <button type="submit" class="btn-open">Save Content</button>
</div>
</form>

<form method="post" action="pluscities_hub_edit_save.php" id="pc-locations-form">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
<input type="hidden" name="client_id" value="<?= h($clientId) ?>">
<input type="hidden" name="which" value="locations">

<div class="pc-card">
    <strong style="font-size:.88rem;">Locations</strong>
    <button type="button" class="pc-info-btn" onclick="pcHubToggleInfo('pc-info-locations')" title="Example">&#9432;</button>
    <div id="pc-info-locations" class="pc-info-popup" style="display:none;">
        <strong>Setup:</strong> add locations "North Texas" and "Coastal," assign Dallas + Austin to
        North Texas, Houston to Coastal.<br>
        <strong>Result:</strong> the page shows two headings — "North Texas" with Dallas and Austin
        under it, "Coastal" with Houston under it — instead of one flat list.
    </div>
    <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
        An optional extra grouping level above the city list — purely how the page displays, nothing
        else changes. Off by default; every client with the toggle off keeps today's exact page. This
        list stays available and editable even if you end up using Custom Layout below instead of the
        toggle here. Full steps are in "How this page works" at the top of this screen.
    </p>

    <div class="pc-form-row">
        <div class="fg" style="min-width:260px;">
            <label>What do you call these?</label>
            <input type="text" id="pc-loc-label-input" name="location_label" value="<?= h($locationLabel) ?>"
                   style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;width:100%;">
            <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:4px 0 0;">
                Defaults to "Location" — rename it if that word already means something else for this
                client (e.g. a real physical address on the Business Info tab).
            </p>
        </div>
    </div>

    <strong style="font-size:.84rem;display:block;margin:16px 0 8px;">Manage locations</strong>
    <div id="pc-loc-rows">
        <?php foreach ($locations as $loc): ?>
            <div class="pc-loc-row" style="display:flex;gap:8px;align-items:center;margin-bottom:8px;">
                <input type="hidden" name="loc_id[]" value="<?= h($loc['id']) ?>">
                <input type="text" name="loc_name[]" value="<?= h($loc['name']) ?>" class="pc-loc-name-input"
                       oninput="pcLocNameChanged(this)"
                       style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;flex:1;min-width:160px;">
                <button type="button" class="btn-sm-outline" onclick="pcLocMove(this,-1)" title="Move up">&uarr;</button>
                <button type="button" class="btn-sm-outline" onclick="pcLocMove(this,1)" title="Move down">&darr;</button>
                <button type="button" class="btn-sm-outline" onclick="pcLocRemove(this)">Remove</button>
            </div>
        <?php endforeach; ?>
    </div>
    <p id="pc-loc-empty-note" style="color:var(--pc-muted,#52607a);font-size:.8rem;" <?= $locations ? 'hidden' : '' ?>>
        No locations yet — add one below.
    </p>
    <button type="button" class="btn-sm-outline" id="pc-loc-add-btn" onclick="pcLocAdd()" style="margin:4px 0 20px;">+ Add <?= h($locationLabel) ?></button>

    <strong style="font-size:.84rem;display:block;margin:0 0 8px;">Assign cities</strong>
    <?php if (!$liveCities): ?>
        <p style="color:var(--pc-muted,#52607a);font-size:.8rem;">
            No live pages yet — there's nothing to assign until this client has at least one live city.
        </p>
    <?php else: ?>
        <table style="width:100%;border-collapse:collapse;font-size:.84rem;margin-bottom:16px;">
            <thead>
                <tr style="text-align:left;border-bottom:1px solid #e5e7eb;">
                    <th style="padding:6px 8px;">City</th>
                    <th style="padding:6px 8px;" id="pc-loc-table-header"><?= h($locationLabel) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($liveCities as $cityId):
                    $cityLabel = pluscities_city_label($cityId);
                    $assigned  = (string) ($cityLocations[$cityId] ?? '');
                ?>
                    <tr style="border-bottom:1px solid #f1f3f6;">
                        <td style="padding:6px 8px;"><?= h($cityLabel) ?></td>
                        <td style="padding:6px 8px;">
                            <select name="city_location[<?= h($cityId) ?>]" class="pc-loc-city-select"
                                    data-city-label="<?= h($cityLabel) ?>"
                                    style="padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;">
                                <option value="" <?= $assigned === '' ? 'selected' : '' ?>>Unassigned</option>
                                <?php foreach ($locations as $loc): ?>
                                    <option value="<?= h($loc['id']) ?>" <?= $assigned === $loc['id'] ? 'selected' : '' ?>><?= h($loc['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <label style="display:block;margin-bottom:14px;">
        <input type="hidden" name="use_locations" value="0">
        <input type="checkbox" name="use_locations" value="1" id="pc-loc-toggle" <?= $useLocations ? 'checked' : '' ?> style="width:auto;margin-right:6px;vertical-align:middle;">
        Group cities under <span id="pc-loc-toggle-label"><?= h($locationLabel) ?>s</span>
    </label>

    <button type="submit" class="btn-open">Save Locations</button>
</div>
</form>

<script>
var pcLocCounter = 0;
function pcLocNewId() {
    pcLocCounter++;
    return 'loc_' + Date.now().toString(16) + '_' + pcLocCounter;
}
function pcLocCurrentLabel() {
    var v = document.getElementById('pc-loc-label-input').value.trim();
    return v || 'Location';
}
function pcLocRefreshLabelText() {
    var label = pcLocCurrentLabel();
    document.getElementById('pc-loc-add-btn').textContent = '+ Add ' + label;
    document.getElementById('pc-loc-table-header').textContent = label;
    document.getElementById('pc-loc-toggle-label').textContent = label + 's';
}
document.getElementById('pc-loc-label-input').addEventListener('input', pcLocRefreshLabelText);

function pcLocAdd() {
    var id = pcLocNewId();
    var row = document.createElement('div');
    row.className = 'pc-loc-row';
    row.style.cssText = 'display:flex;gap:8px;align-items:center;margin-bottom:8px;';
    row.innerHTML = '<input type="hidden" name="loc_id[]" value="' + id + '">'
        + '<input type="text" name="loc_name[]" value="" class="pc-loc-name-input" oninput="pcLocNameChanged(this)" '
        + 'style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;flex:1;min-width:160px;" placeholder="Location name">'
        + '<button type="button" class="btn-sm-outline" onclick="pcLocMove(this,-1)" title="Move up">&uarr;</button>'
        + '<button type="button" class="btn-sm-outline" onclick="pcLocMove(this,1)" title="Move down">&darr;</button>'
        + '<button type="button" class="btn-sm-outline" onclick="pcLocRemove(this)">Remove</button>';
    document.getElementById('pc-loc-rows').appendChild(row);
    document.getElementById('pc-loc-empty-note').hidden = true;

    document.querySelectorAll('.pc-loc-city-select').forEach(function (sel) {
        var opt = document.createElement('option');
        opt.value = id;
        opt.textContent = '(new, unsaved name)';
        opt.dataset.locOption = id;
        sel.appendChild(opt);
    });
    row.querySelector('.pc-loc-name-input').focus();
}
function pcLocNameChanged(input) {
    var row = input.closest('.pc-loc-row');
    var id = row.querySelector('input[name="loc_id[]"]').value;
    var name = input.value.trim() || '(unnamed)';
    document.querySelectorAll('option[data-loc-option="' + id + '"]').forEach(function (opt) {
        opt.textContent = name;
    });
}
function pcLocRemove(btn) {
    var row = btn.closest('.pc-loc-row');
    var id = row.querySelector('input[name="loc_id[]"]').value;
    row.remove();
    document.querySelectorAll('.pc-loc-city-select').forEach(function (sel) {
        if (sel.value === id) sel.value = '';
        var opt = sel.querySelector('option[data-loc-option="' + id + '"]');
        if (opt) opt.remove();
    });
    if (!document.querySelector('.pc-loc-row')) document.getElementById('pc-loc-empty-note').hidden = false;
}
function pcLocMove(btn, dir) {
    var row = btn.closest('.pc-loc-row');
    if (dir < 0 && row.previousElementSibling) {
        row.parentNode.insertBefore(row, row.previousElementSibling);
    } else if (dir > 0 && row.nextElementSibling) {
        row.parentNode.insertBefore(row.nextElementSibling, row);
    }
}
// Fast, non-authoritative check — the real gate is server-side
// (admin/pluscities_hub_edit_save.php), which names the same cities back if
// this check is ever bypassed.
document.getElementById('pc-locations-form').addEventListener('submit', function (e) {
    if (!document.getElementById('pc-loc-toggle').checked) return;
    var missing = [];
    document.querySelectorAll('.pc-loc-city-select').forEach(function (sel) {
        if (!sel.value) missing.push(sel.dataset.cityLabel);
    });
    if (missing.length) {
        alert('These cities still need a ' + pcLocCurrentLabel().toLowerCase() + ' before you can turn this on: ' + missing.join(', '));
        e.preventDefault();
    }
});
// Mark every existing <option> so pcLocNameChanged()/pcLocRemove() above can
// find them by id the same way for rows rendered server-side as for ones
// added by pcLocAdd() — the inline PHP loop above has no reason to set this
// itself, this is purely a JS-side lookup convenience.
document.querySelectorAll('.pc-loc-city-select option').forEach(function (opt) {
    if (opt.value) opt.dataset.locOption = opt.value;
});
</script>

<form method="post" action="pluscities_hub_edit_save.php" id="pc-custom-layout-form">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
<input type="hidden" name="client_id" value="<?= h($clientId) ?>">
<input type="hidden" name="which" value="custom_layout">

<div class="pc-card">
    <strong style="font-size:.88rem;">Custom Layout</strong>
    <button type="button" class="pc-info-btn" onclick="pcHubToggleInfo('pc-info-custom')" title="Example">&#9432;</button>
    <div id="pc-info-custom" class="pc-info-popup" style="display:none;">
        <strong>Setup</strong> — you type something like:
        <pre>{{city_loop}}
&lt;div class="my-city"&gt;&lt;h3&gt;{{city}}&lt;/h3&gt;{{services}}&lt;/div&gt;
{{/city_loop}}</pre>
        <strong>Result</strong> — the real data fills in:
        <pre>&lt;div class="my-city"&gt;&lt;h3&gt;Dallas, TX&lt;/h3&gt;&lt;ul&gt;&lt;li&gt;&lt;a href="..."&gt;Water Damage Restoration&lt;/a&gt;&lt;/li&gt;&lt;/ul&gt;&lt;/div&gt;
&lt;div class="my-city"&gt;&lt;h3&gt;Austin, TX&lt;/h3&gt;...&lt;/div&gt;</pre>
        Your markup and classes stay exactly as you wrote them — only the shortcodes get replaced.
    </div>
    <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
        For an agency with explicit requirements who wants full control over the page's structure, not
        just a per-city card. Off by default — switching this on replaces the City Area Format and any
        automatic Location-grouping above with your own HTML. The Locations list itself (names and city
        assignments) stays exactly as you set it up and is still available to use below; it's just no
        longer applied automatically.
    </p>

    <label style="display:block;margin-bottom:12px;">
        <input type="hidden" name="layout_mode" value="builtin">
        <input type="checkbox" name="layout_mode" value="custom" id="pc-custom-toggle" <?= $layoutMode === 'custom' ? 'checked' : '' ?> style="width:auto;margin-right:6px;vertical-align:middle;">
        Use Custom Layout instead of the Format/Locations above
    </label>

    <div class="form-group" style="margin-bottom:10px;">
        <label style="font-size:.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;">Custom HTML</label>
        <textarea id="pc-custom-html" name="custom_html" rows="10" style="width:100%;font-family:monospace;font-size:.82rem;" placeholder="{{city_loop}}<div>{{city}}{{services}}</div>{{/city_loop}}"><?= h($customHtmlVal) ?></textarea>
        <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin:6px 0 0;">
            Left blank, Custom Layout falls back to the Built-in Layout above, same as leaving City Area
            Format's own Custom HTML blank falls back to Simple List.
        </p>
    </div>

    <div class="pc-info-popup" style="margin-top:4px;">
        <strong>Available shortcodes</strong>
        <ul style="margin:6px 0 0;padding-left:18px;line-height:1.8;">
            <li><code>{{city_loop}}...{{/city_loop}}</code> — repeats once per city. Use at the top
                level for every city, flat.</li>
            <li><code>{{city}}</code> — that city's name (inside a city loop).</li>
            <li><code>{{services}}</code> — the ready-made service-link list for that city (inside a
                city loop) — the quick option if you don't need to restyle each link individually.</li>
            <li><code>{{service_loop}}...{{/service_loop}}</code> — repeats once per service, nested
                inside a city loop, for full control over each individual service link.</li>
            <li><code>{{service_name}}</code>, <code>{{service_url}}</code> — inside a service loop.</li>
            <li><code>{{location_loop}}...{{/location_loop}}</code> — repeats once per Location. Put a
                <code>{{city_loop}}</code> inside it to get that location's cities grouped underneath —
                leave it out entirely if you don't want location grouping at all.</li>
            <li><code>{{location_name}}</code> — that location's name (inside a location loop).</li>
        </ul>
    </div>

    <button type="submit" class="btn-open" style="margin-top:14px;">Save Custom Layout</button>
</div>
</form>

<script>
function pcHubToggleInfo(id) {
    var el = document.getElementById(id);
    el.style.display = (el.style.display === 'none') ? 'block' : 'none';
}
</script>

<script>
function pcHubToggleExamples() {
    var el = document.getElementById('pc-hub-format-examples');
    el.style.display = (el.style.display === 'none') ? 'flex' : 'none';
}
function pcHubTogglePreview() {
    var el = document.getElementById('pc-hub-preview');
    el.style.display = (el.style.display === 'none') ? 'block' : 'none';
    if (el.style.display === 'block') pcHubUpdatePreview();
}
function pcHubFormatText(raw) {
    if (!raw) return '';
    // A paragraph that's only "&nbsp;" (a spacer line) renders as real but
    // invisible height on the real live page — matched here by leaving it
    // out as a bare blank line and showing its own <p>&nbsp;</p> instead.
    return raw.split(/\n\s*\n/).map(function (p) { return p.trim(); }).filter(function (p) { return p !== ''; })
        .map(function (p) {
            if (p.toLowerCase() === '&nbsp;') return '<p>&nbsp;</p>';
            if (/^<(h2|h3|ul|ol|blockquote)\b/i.test(p)) return p;
            return '<p>' + p.replace(/\n/g, '<br>') + '</p>';
        }).join('');
}
function pcHubUpdatePreview() {
    // Same token the real server substitutes — matches its behavior here so
    // the preview doesn't show the literal "{{business_name}}" text.
    var businessName = <?= json_encode(h($businessName)) ?>;

    var topRaw = document.getElementById('pc-hub-top-text').value.trim();
    if (!topRaw) topRaw = <?= json_encode(pluscities_hub_default_top_text()) ?>;
    document.getElementById('pc-hub-preview-top').innerHTML = pcHubFormatText(topRaw.split('{{business_name}}').join(businessName));

    var format = document.getElementById('pc-hub-format').value;
    ['simple', 'compact', 'detailed', 'custom'].forEach(function (f) {
        var el = document.getElementById('pc-hub-preview-' + f);
        el.style.display = (f !== format) ? 'none' : (f === 'compact' ? 'flex' : 'block');
    });
    if (format === 'custom') {
        var tpl = document.getElementById('pc-hub-format-custom').value;
        var filled = tpl.replace(/\{\{city\}\}/g, 'Example City').replace(/\{\{services\}\}/g, '<ul><li>Service One</li><li>Service Two</li></ul>');
        document.getElementById('pc-hub-preview-custom').innerHTML = filled || '<em>(blank — falls back to Simple List)</em>';
    }

    var footerRaw = document.getElementById('pc-hub-footer-text').value.trim();
    if (!footerRaw) footerRaw = <?= json_encode(pluscities_hub_default_footer_text()) ?>;
    document.getElementById('pc-hub-preview-footer').innerHTML = pcHubFormatText(footerRaw.split('{{business_name}}').join(businessName));
}
// Attached here, after every field above has actually been parsed into the
// DOM — this script sits below all three cards for that reason, even though
// the preview panel itself displays up near the top of the tab.
['pc-hub-top-text', 'pc-hub-format', 'pc-hub-format-custom', 'pc-hub-footer-text'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) { el.addEventListener('input', pcHubUpdatePreview); el.addEventListener('change', pcHubUpdatePreview); }
});

// Page Settings guards — same "only warn when it's actually risky" shape as
// the per-page Slug field's own confirm (admin/pluscities_page.php): only
// fire when the field actually changed AND this hub page could have real
// outside traffic today (data-live, computed server-side from enabled +
// domain-set). Unchecking "enabled" back on, or editing the slug back to
// its original value, needs no confirm either way.
document.getElementById('pc-settings-form').addEventListener('submit', function (e) {
    var enabledBox = document.getElementById('pc-hub-enabled');
    if (enabledBox.dataset.original === '1' && !enabledBox.checked) {
        if (!confirm('Turning this off takes the Service Area page offline immediately — visitors will get a 404. Turn it off anyway?')) {
            e.preventDefault();
            return;
        }
    }
    var slugInput = document.getElementById('pc-hub-slug-input');
    if (slugInput.value !== slugInput.dataset.original && slugInput.dataset.live === '1') {
        if (!confirm('This Service Area page is already live at ' + slugInput.dataset.liveUrl + ' — changing the slug breaks that exact URL immediately, with no redirect, and changes the link every other live page already points to. Change it anyway?')) {
            e.preventDefault();
            return;
        }
    }
});
</script>
<?php endif; ?>
<?php lpc_admin_close(); ?>
