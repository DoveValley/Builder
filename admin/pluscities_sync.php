<?php
/**
 * admin/pluscities_sync.php — the publish/plugin sync endpoint from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 9: a public, API-key-authenticated
 * endpoint (not session-based — the caller is a WordPress plugin on a
 * client's own site, never a logged-in admin).
 *
 * Rendering lives on THIS side, server-side (the architecture reversal from
 * Section 9) — the plugin only fetches, caches, and places finished HTML. Key
 * goes in a request header, not the URL, per Section 9's auth fix.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json');

function pluscities_sync_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

// Header auth, not URL — Section 9's fix for today's bare-key-in-URL plugin.
$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
    pluscities_sync_fail(401, 'Missing or malformed Authorization header.');
}
$apiKey = $m[1];

// API keys live outside client.json (PLUSCITIES_CLIENTS_SECRETS_DIR, gitignored)
// — see config.php's comment. Match by client_id, not by scanning key content
// across every secret file, so a key collision can't accidentally authenticate
// as the wrong client.
$client = null;
foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
    $clientId   = basename($f, '.json');
    $secretFile = PLUSCITIES_CLIENTS_SECRETS_DIR . $clientId . '.txt';
    if (!is_file($secretFile)) continue;
    if (hash_equals(trim((string) file_get_contents($secretFile)), $apiKey)) {
        $client = json_decode((string) file_get_contents($f), true);
        break;
    }
}
if ($client === null) pluscities_sync_fail(401, 'Invalid API key.');

// Cancellation, added 2026-11-24. Kept here, before either action, so both
// "manifest" and "page" agree on the same cancelled state instead of
// duplicating this check. Past the grace period, the plugin is told to
// redirect everything to the client's own homepage rather than served
// normal content — see wp-plugin/pluscities-delivery/pluscities-delivery.php
// for the side that actually acts on this.
$platformSettings = pluscities_platform_settings();
$cancelledPastGrace = false;
if (($client['status'] ?? 'active') === 'canceled' && !empty($client['canceled_at'])) {
    $graceSeconds = $platformSettings['cancellation_grace_days'] * 86400;
    $cancelledPastGrace = (time() - strtotime($client['canceled_at'])) > $graceSeconds;
}

$action = $_GET['action'] ?? '';
$db     = pluscities_db();

if ($action === 'manifest') {
    // Health check-in, added 2026-11-24 — the plugin now reports its own
    // version, active theme, and active SEO plugin on every manifest call.
    // Only written to disk when something changed or an hour has passed,
    // since this runs on every single front-end page view (see
    // pluscities_delivery_sync_if_needed()), not on a slower poll schedule.
    // pluscities_delivery_live_urls() hits this same action=manifest endpoint
    // for a one-off sitemap fetch but sends none of these params — fall back
    // to the stored value when a param is absent so that call doesn't blank
    // out real health data (found 2026-12-23: it had done exactly that to a
    // live client).
    $healthNow = [
        'plugin_version' => isset($_GET['plugin_version']) ? (string) $_GET['plugin_version'] : ($client['plugin_version'] ?? ''),
        'theme'          => isset($_GET['theme']) ? (string) $_GET['theme'] : ($client['theme'] ?? ''),
        'seo_plugin'     => isset($_GET['seo_plugin']) ? (string) $_GET['seo_plugin'] : ($client['seo_plugin'] ?? ''),
    ];
    $healthChanged = $healthNow['plugin_version'] !== ($client['plugin_version'] ?? '')
        || $healthNow['theme'] !== ($client['theme'] ?? '')
        || $healthNow['seo_plugin'] !== ($client['seo_plugin'] ?? '')
        || empty($client['last_seen_at'])
        || (time() - strtotime($client['last_seen_at'])) > 3600;
    if ($healthChanged) {
        $client = array_merge($client, $healthNow, ['last_seen_at' => gmdate('c')]);
        pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $client['client_id'] . '.json', $client);
    }

    if ($cancelledPastGrace) {
        // Empty live_page_ids reuses the plugin's EXISTING cache-reconciliation
        // logic (already deletes anything cached that isn't in this list) to
        // wipe every cached page, no separate cache-clearing mechanism needed.
        echo json_encode([
            'site_rev' => (int) $client['site_rev'], 'changed_pages' => [], 'live_page_ids' => [],
            'cancelled' => true, 'redirect_to' => 'https://' . $client['domain'] . '/',
            'cache_ttl_seconds' => $platformSettings['plugin_cache_ttl_hours'] * 3600,
            'pill_enabled' => false, 'pill_text' => '',
            'prefix_service_pages' => true,
        ]);
        exit;
    }

    $sinceRev = (int) ($_GET['site_rev'] ?? 0);
    $changed  = [];
    $livePageIds = [];
    // Phase 1 has one client/page, so "changed since rev N" is simply "is the
    // client's current site_rev ahead of what the plugin already has" — the
    // real per-page diff (Phase 2) would instead track which revision each
    // page's live_revision_id moved to since the plugin's last-seen rev.
    if ((int) $client['site_rev'] > $sinceRev) {
        // Joined to the live revision's own real created_at — added
        // 2026-12-23 so the self-served sitemap can carry a real <lastmod>
        // per URL instead of none at all. Never a fabricated "just checked
        // in" timestamp: null (and the sitemap just omits <lastmod> for that
        // one URL) if that revision row is somehow missing.
        $st = $db->prepare(
            'SELECT p.page_id, p.live_revision_id, p.slug, r.created_at
             FROM pages p LEFT JOIN revisions r ON r.page_id = p.page_id AND r.number = p.live_revision_id
             WHERE p.client_id = ? AND p.status = "live"'
        );
        $st->execute([$client['client_id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $changed[] = ['page_id' => $p['page_id'], 'revision' => (int) $p['live_revision_id'], 'url' => $p['slug'], 'lastmod' => $p['created_at']];
            $livePageIds[] = $p['page_id'];
        }
    }
    // live_page_ids is the full current live set (not just what changed) --
    // the plugin's ground truth for reconciling away anything it cached
    // earlier that's no longer live (e.g. unpublished), since nothing else
    // in this protocol ever signals a removal.
    //
    // Site-wide footer pill settings, sent on every manifest regardless of
    // whether site_rev moved (the plugin persists these unconditionally,
    // not gated on the site_rev check below) — same "takes effect
    // immediately, no regenerate/republish step" intent as the per-page
    // Related Services pill in pluscities_render_block().
    $hubContent  = $client['hub_content'] ?? [];
    $hubEnabled  = $hubContent['enabled'] ?? true;
    $pillEnabled = $hubEnabled && ($hubContent['pill_enabled'] ?? true);
    $pillText    = trim((string) ($hubContent['pill_text'] ?? '')) ?: 'All Service Areas';
    $basePath    = trim((string) ($client['url_base_path'] ?? 'service-area'), '/');
    echo json_encode([
        'site_rev' => (int) $client['site_rev'], 'changed_pages' => $changed, 'live_page_ids' => $livePageIds,
        'cancelled' => false,
        'cache_ttl_seconds' => $platformSettings['plugin_cache_ttl_hours'] * 3600,
        'pill_enabled' => $pillEnabled, 'pill_text' => $pillText,
        'base_path' => $basePath,
        // Whether NEW service pages get nested under base_path, or sit at the
        // site root instead — see includes/pluscities_lifecycle.php's
        // pluscities_resolve_slug(). Tells the plugin whether its root-level
        // 404-fallback lookup needs to engage at all for this client.
        'prefix_service_pages' => $client['prefix_service_pages'] ?? true,
        // The hub/service-area listing page's own URL — added 2026-12-23 so
        // the self-served sitemap can declare it explicitly instead of
        // relying on internal links (breadcrumbs/footer pill) alone for
        // discovery. Null when the client has disabled the hub page
        // entirely (same flag that 404s the real hub route).
        'hub_url' => $hubEnabled ? '/' . $basePath . '/' : null,
        // Old slug -> current slug, every page that's ever been re-slugged
        // (pluscities_client_slug_redirects()) — sent on every manifest
        // regardless of site_rev, same "takes effect immediately" reasoning
        // as pill_enabled/pill_text above, since a missing 301 on an already-
        // indexed page is urgent in a way a content tweak isn't.
        'redirects' => pluscities_client_slug_redirects($client['client_id']),
    ]);
    exit;
}

if ($action === 'page') {
    if ($cancelledPastGrace) pluscities_sync_fail(404, 'This client has been cancelled.');
    $pageId = $_GET['page_id'] ?? '';
    $st = $db->prepare('SELECT * FROM pages WHERE page_id = ? AND client_id = ? AND status = "live"');
    $st->execute([$pageId, $client['client_id']]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) pluscities_sync_fail(404, 'Page not found or not live.');

    $niche = pluscities_niche_resolved($client['niche_id']);

    $blocksStmt = $db->prepare('SELECT * FROM blocks WHERE page_id = ? ORDER BY position');
    $blocksStmt->execute([$pageId]);
    $blocks = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);
    $html = '';
    foreach ($blocks as $i => $b) {
        // CTA band sits right before FAQ — design doc rhythm rule, fixed
        // position rather than a rhythm engine deciding where to put it.
        if ($b['block_type'] === 'faq') {
            $html .= pluscities_render_cta_band($client);
        }
        $html .= pluscities_render_block($b, $client, $niche, $i, $page['service_key'], $page['city_id']);
        // Safety Toolkit sits right after FAQ (Scott, 2026-12-22 — moved up
        // from the very end of the page, after Service Area/City Info/Area
        // Map, to directly under the FAQ instead).
        if ($b['block_type'] === 'faq') {
            $html .= pluscities_render_safety_toolkit($niche, $client['domain'] ?? '');
        }
        // Trust bar sits right under the hero, same position as the fleet's
        // own reference sites (Bailey/Wren/Gann) — niche-level content
        // (generically true for any real client in the niche), not a page
        // block of its own.
        if ($b['block_type'] === 'hero' && !empty($niche['trust_bar_items'])) {
            $html .= pluscities_render_trust_bar($niche['trust_bar_items'], $client);
        }
        // City Info (real photo + narrative) and Area Map both sit right
        // after the Service Area block — City Info first, matching the
        // fleet's own reference sites' observed ordering (City Information
        // + photo, THEN the Service Area Map). Both city-level furniture,
        // cache read only; a city with nothing generated yet just renders
        // nothing here.
        if ($b['block_type'] === 'service_area') {
            $html .= pluscities_render_city_info($page['city_id']);
            $html .= pluscities_render_area_map($page['city_id'], $client['domain'] ?? '');
        }
        // Housing chart, climate chart, and (for a legacy/non-adopting
        // niche) the soil snapshot all funnel through ONE function now —
        // pluscities_render_page_visuals() (includes/pluscities_driver_
        // library.php) — so this real production renderer and the admin
        // preview (admin/pluscities_page_styling.php) can never drift into
        // answering "which visual shows here" differently. See that
        // function's own doc comment for the legacy-vs-driver-equipped split.
        $html .= pluscities_render_page_visuals($b['block_type'], $client['niche_id'] ?? '', $page['service_key'], $page['city_id'], $client);
    }

    $businessName = $client['identity']['business_name'] ?? '';
    $serviceLabel = pluscities_service_label($niche, $page['service_key']);
    // Real "Frisco, TX" label — city_id is an internal slug, never shown to
    // anyone (spec Section 5's Title/H1/schema all need the real name).
    $cityLabel = pluscities_city_label($page['city_id']);
    // Optional short name, title tag ONLY — added 2026-12-29 after a real
    // long business name ("Complete Beauty Medical Spa and Salon") pushed a
    // "{service} near {city}, {state} | {business}" title past Google's
    // ~60-char safe display length. $businessName (the full, legally
    // accurate name) is untouched everywhere else — schema, meta
    // description, page body — only the title falls back to this when set.
    $titleBusinessName = trim((string) ($client['short_business_name'] ?? '')) ?: $businessName;

    // Factored into pluscities_page_style_css() (includes/pluscities_writer.
    // php, 2026-11-23) so this endpoint and any admin-side preview render
    // from the exact same CSS, not a drifting second copy.
    $style = pluscities_page_style_css($client);

    // Resolved once here (client's own upload > client's branded niche
    // default > plain niche default) and reused by both the schema's
    // image/Service.image and og:image/twitter:image below, so there's one
    // real photo-resolution call per request, not a second copy that could
    // answer "what's this page's photo" differently.
    $pageImage = null;
    if ($page['service_key']) {
        $pageImagePath = pluscities_resolve_service_image_url($client, $niche, $page['service_key'])
            ?: pluscities_resolve_image_url($client, $niche, 'hero');
        if ($pageImagePath) $pageImage = PLUSCITIES_PUBLIC_BASE . $pageImagePath;
    }

    $schema = pluscities_assemble_schema($page, $client, $niche, $blocks, $page['slug'], $pageImage);
    $breadcrumbHtml = pluscities_breadcrumb_nav_html($page, $client, $niche, $cityLabel, $serviceLabel);

    // A non-empty per-page override (admin/pluscities_page.php's SEO fields,
    // added 2026-11-26) always wins; blank falls back to the same
    // auto-generated template every page used before this — never store the
    // template text itself, so a future copy tweak still reaches every page
    // that never overrode it.
    // A client with a real core location (office mode) has nearby-city
    // pages that are NOT the core city — "in {city}" is simply false there,
    // same distinction pluscities_resolve_spine_block_type() already makes
    // for the hero block. A travel client never has core_city_id set, so
    // this is always false for them — unchanged behavior, zero special case.
    $isNearbyCity = !empty($client['core_city_id']) && $page['city_id'] !== $client['core_city_id'];
    $seoTitle = trim((string) ($page['seo_title'] ?? '')) !== ''
        ? $page['seo_title']
        : pluscities_default_seo_title($serviceLabel, $cityLabel, $titleBusinessName, $isNearbyCity);
    $seoDescription = trim((string) ($page['seo_description'] ?? '')) !== ''
        ? $page['seo_description']
        : pluscities_default_meta_description($serviceLabel, $cityLabel, $businessName, $isNearbyCity);
    // Built here, not on the plugin side — the client's own domain is
    // already known server-side (same source BreadcrumbList's absolute
    // URLs already use), and per Section 9 the plugin only places what it's
    // given rather than deriving URLs itself.
    $canonical = 'https://' . $client['domain'] . $page['slug'];

    // Engagement click tracking (2026-12-23) — token scoped to this one
    // page_id (pluscities_track_token()/includes/pluscities_engagement.php),
    // never the real bearer key above, since this rides in public page
    // source for the visitor's own browser to post with. 'enabled' is read
    // fresh from the live client record on every sync, same as every other
    // client-level toggle here (pill_enabled, prefix_service_pages) — no
    // regenerate needed for a flip to take effect, just the next fetch.
    $clientSecret = trim((string) @file_get_contents(PLUSCITIES_CLIENTS_SECRETS_DIR . $client['client_id'] . '.txt'));
    $tracking = [
        'enabled'  => !empty($client['engagement_enabled']),
        'page_id'  => $pageId,
        'token'    => $clientSecret !== '' ? pluscities_track_token($pageId, $clientSecret) : '',
        'endpoint' => PLUSCITIES_PUBLIC_BASE . '/admin/pluscities_track.php',
        // Dynamic Number Insertion — resolved per THIS page's city against
        // the client's city->number mapping (pluscities_dni_resolve(), same
        // rule the Engagement tab's own verification check reuses). null
        // means this city has no number assigned; the plugin falls back to
        // whatever its own DNI cookie says, or the static default if
        // neither applies — all client-side, since the server has no
        // visibility into which cookie a given visitor is carrying.
        'dni' => [
            'enabled'     => !empty($client['dni_enabled']),
            'number'      => pluscities_dni_resolve($client, $page['city_id']),
            'static'      => $client['identity']['hubs'][0]['phone'] ?? '',
            'cookie_days' => (int) ($client['dni_cookie_days'] ?? 90),
        ],
    ];

    echo json_encode([
        'html'  => $breadcrumbHtml . $html,
        'style' => $style,
        'head'  => pluscities_assemble_seo_head($seoTitle, $seoDescription, $canonical, $schema, $pageImage, $businessName),
        'tracking' => $tracking,
    ]);
    exit;
}

if ($action === 'hub') {
    if (!($client['hub_content']['enabled'] ?? true)) {
        pluscities_sync_fail(404, 'Service area page is disabled.');
    }
    $niche = pluscities_niche_resolved($client['niche_id']);
    $businessName = $client['identity']['business_name'] ?? '';
    $resolvedColors = pluscities_client_colors($client);
    $brandColor = $resolvedColors['accent'];
    $darkColor  = $resolvedColors['dark'];

    // Deliberately a small, dedicated stylesheet — not the full page style
    // string from `action=page`, which carries ~70 lines of FAQ/trust-bar/
    // table CSS the hub never uses.
    $style = '<style>'
        . '.pluscities-page{max-width:1000px;margin:0 auto;}'
        . '.lpc-hub-intro h2{font-size:1.6rem;font-weight:800;color:' . htmlspecialchars($darkColor) . ';line-height:1.2;margin:0 0 14px;}'
        . '.lpc-hub-intro{line-height:1.65;color:#334155;margin:0 0 20px;}'
        . '.lpc-hub-intro p,.lpc-hub-footer p{margin:0 0 14px;}'
        . '.lpc-hub-intro p:last-child,.lpc-hub-footer p:last-child{margin-bottom:0;}'
        . '.lpc-hub-empty{color:#6b7280;font-style:italic;}'
        . '.lpc-hub-grid{display:grid;grid-template-columns:1fr;gap:16px;}'
        . '@media(min-width:720px){.lpc-hub-grid{grid-template-columns:1fr 1fr 1fr;}}'
        . '.lpc-hub-card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:20px 22px;box-shadow:0 1px 3px rgba(0,0,0,.04);}'
        . '.lpc-hub-card h3{font-size:1.1rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 10px;padding-bottom:8px;border-bottom:2px solid ' . htmlspecialchars($brandColor) . ';}'
        . '.lpc-hub-card ul{list-style:none;margin:0;padding:0;}'
        . '.lpc-hub-card li{margin:0 0 6px;}'
        . '.lpc-hub-card a{color:' . htmlspecialchars($brandColor) . ';font-weight:600;text-decoration:none;}'
        . '.lpc-hub-card-count{font-size:.78rem;opacity:.7;margin:0 0 8px;}'
        . '.lpc-hub-compact-list{display:flex;flex-direction:column;}'
        . '.lpc-hub-compact-row{display:flex;flex-wrap:wrap;align-items:baseline;gap:10px;padding:10px 0;border-bottom:1px solid #e5e7eb;}'
        . '.lpc-hub-compact-city{font-weight:600;}'
        . '.lpc-hub-compact-services a{color:' . htmlspecialchars($brandColor) . ';font-weight:600;text-decoration:none;margin-right:4px;}'
        . '.lpc-hub-footer{margin-top:24px;color:#52607a;font-size:.9rem;}'
        . '</style>';

    $basePath = '/' . trim($client['url_base_path'] ?? 'service-area', '/') . '/';

    echo json_encode([
        // No page-level <h1> of its own — the hub's Top Text default
        // (<h2>Service Area</h2>) is the page's one and only heading, same as
        // the old system; the plugin's own theme header supplies site chrome.
        'html'  => pluscities_render_hub_blocks($client, $niche),
        'style' => $style,
        'head'  => pluscities_assemble_seo_head(
            'Service Areas | ' . $businessName,
            $businessName . ' serves the following areas.',
            'https://' . $client['domain'] . $basePath,
            [],
            null, // no single representative photo for a hub listing every city
            $businessName
        ),
    ]);
    exit;
}

pluscities_sync_fail(400, 'Unknown action.');
