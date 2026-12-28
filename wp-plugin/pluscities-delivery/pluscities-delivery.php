<?php
/**
 * Plugin Name: PlusCities Delivery
 * Description: Fetches, caches, and places PlusCities-generated pages inside this site's own theme. Does no rendering of its own — see docs/PLUSCITIES_FEATURE_SPEC.md Section 9 ("thin plugin, server renders").
 * Version: 0.3.8 (DNI's swap now also matches the plain-digit form of the
 * static number, not just its exact stored display format — AI-written body
 * content sometimes states the number in plain digits regardless of how
 * it's formatted elsewhere, and those occurrences were silently not
 * swapping — 2026-12-24; 0.3.7 real bug fix — the click-tracking beacon sent its JSON
 * body as Content-Type application/json, which isn't CORS-safelisted; cross-
 * origin browsers silently dropped every beacon after the resulting
 * preflight OPTIONS request got a 405 back, so NO real click was ever
 * actually counted despite every direct-to-endpoint test looking fine (curl
 * doesn't enforce CORS, so the bug was invisible to every test run so far).
 * Switched to text/plain, which needs no preflight — 2026-12-23; 0.3.6 Dynamic Number Insertion — the same click-tracking footer
 * script now also swaps the static phone number for a city-assigned tracking
 * number (or whatever an earlier page's touch left in a cookie), exact-string
 * match only, never the JSON-LD telephone field — 2026-12-23; 0.3.5 click
 * tracking — prints a small sendBeacon script that logs
 * a phone-click or Contact-Us-click back to the server, per page, when the
 * Platform Admin has turned it on for this client — same day; 0.3.4 self-served sitemap now carries a real <lastmod> per URL
 * and lists the hub/service-area page too — previously no lastmod at all
 * and the hub page relied on internal links alone for discovery —
 * 2026-12-23; 0.3.3 places Open Graph + Twitter Card meta tags the server now
 * sends — previously absent sitewide, so a social share showed a blank or
 * generic preview on every client's page — same day; 0.3.2 page content no
 * longer expires on a timer — a quiet client
 * with no admin edit in 24h+ had every one of its pages silently 404 even
 * though they were still live, because the url->page_id mapping never
 * expired but the content behind it did; cancellation already has its own
 * always-checked redirect, so the content cache doesn't need to double as a
 * backstop for it. A cache miss for any other reason now self-heals with
 * one live fetch instead of serving a false 404 — 2026-12-05; 0.3.1 hub
 * cache now clears on a disabled/failed fetch instead of serving a stale
 * cached copy forever — 2026-11-25; 0.3.0 reports its own version, active
 * theme, and active SEO plugin back to the server on every manifest
 * check-in, so the Platform Admin can see which clients are running an
 * outdated plugin — 2026-11-24)
 *
 * Deliberately a NEW plugin, not a patch to the old "Landing Page Client"
 * plugin — Section 9 changes the plugin's fundamental job from renderer (the
 * old plugin's includes/renderer.php) to thin fetch-cache-place client. The
 * old plugin stays installed, deactivated, for whatever still depends on it.
 *
 * Phase 1 simplification, noted so Phase 2 doesn't mistake it for the final
 * design: fetches at request time with a transient cache, rather than
 * WP-cron polling the manifest on a schedule. The contract (poll-based sync,
 * offline-cache fallback) is unchanged; only the trigger timing is simpler
 * for now — see spec Section 9's "internal implementation choices... up to
 * the builder" note.
 */

if (!defined('ABSPATH')) exit;

// Kept in sync with the "Version:" header above by hand — a real constant so
// the health check-in below can report it, rather than parsing our own
// docblock at runtime.
const PLUSCITIES_DELIVERY_VERSION = '0.3.8';

// A real option, not a hardcoded constant — this plugin now runs on more than
// one install (the local test-wordpress site AND a real remote client site),
// and each needs a different address for the PlusCities server: the test
// site reaches it via localhost, a real remote site needs the platform's own
// real public address. Settable on this plugin's own settings page.
function pluscities_delivery_base() {
    return get_option('pluscities_delivery_base', 'http://localhost:8130/admin/pluscities_sync.php');
}

register_activation_hook(__FILE__, 'pluscities_delivery_activate');
function pluscities_delivery_activate() {
    add_option('pluscities_api_key', '');
    add_option('pluscities_delivery_base', 'http://localhost:8130/admin/pluscities_sync.php');
    add_option('pluscities_site_rev_seen', 0);
    // Per-client, agency-set at onboarding (spec Section 1/15) — same option
    // the old "Landing Page Client" plugin already has as lpc_base_path
    // (default /locations). Configurable here for the same reason: fixing
    // this platform-wide would be a real regression from what agencies can
    // already do today.
    add_option('pluscities_base_path', 'service-area');
    // Sensible defaults until the first manifest sync overwrites them —
    // see pluscities_delivery_render_pill() below for where these are read.
    add_option('pluscities_pill_enabled', 1);
    add_option('pluscities_pill_text', 'All Service Areas');
    add_option('pluscities_prefix_service_pages', 1);
    pluscities_delivery_add_rewrite_rules();
    flush_rewrite_rules();
}

register_deactivation_hook(__FILE__, function () { flush_rewrite_rules(); });

add_action('init', 'pluscities_delivery_add_rewrite_rules');
function pluscities_delivery_add_rewrite_rules() {
    $base = trim(get_option('pluscities_base_path', 'service-area'), '/');
    if ($base === '') return;
    // One catch-all, not a fixed city/service two-segment pattern — a slug
    // pattern (set server-side, per client) can produce a flat single
    // segment ("botox-corpus-christi-tx") or a nested path of any depth, so
    // positional parsing can't work generally. The captured string is looked
    // up directly against the page cached under that exact URL (see
    // pluscities_delivery_sync_if_needed()'s pluscities_page_url_* options)
    // rather than being split into city/service here.
    add_rewrite_rule(
        '^' . $base . '/(.+)/?$',
        'index.php?pluscities_slug=$matches[1]',
        'top'
    );
    // Bare base path — the hub/listing page. (.+) above requires at least
    // one character past "$base/", so this never overlaps with it regardless
    // of rule order.
    add_rewrite_rule('^' . $base . '/?$', 'index.php?pluscities_hub=1', 'top');
    add_rewrite_rule('^pluscities-sitemap\.xml$', 'index.php?pluscities_sitemap=1', 'top');
}

add_filter('query_vars', function ($vars) {
    $vars[] = 'pluscities_slug';
    $vars[] = 'pluscities_hub';
    $vars[] = 'pluscities_sitemap';
    return $vars;
});

/**
 * Every currently-live page on this site — reused by the self-served sitemap
 * and by every SEO-plugin registration below, so there's one real source of
 * truth instead of each integration tracking its own stale copy. Always asks
 * the server fresh (site_rev=0 forces the FULL live list, not just what
 * changed since last sync) rather than trusting the locally-accumulated
 * pluscities_page_url_* options, which never get an explicit removal signal
 * today when a page is unpublished.
 *
 * Each entry is ['loc' => absolute URL, 'lastmod' => real ISO8601 string or
 * null]. The hub/service-area listing page (added 2026-12-23, alongside
 * lastmod) is listed first when enabled — it has no page revision of its
 * own to pull a real lastmod from, so it's null, never a guessed/fabricated
 * one.
 */
function pluscities_delivery_live_urls() {
    $key = get_option('pluscities_api_key', '');
    if ($key === '') return [];
    $resp = wp_remote_get(pluscities_delivery_base() . '?action=manifest&site_rev=0', [
        'headers' => ['Authorization' => 'Bearer ' . $key],
        'timeout' => 10,
    ]);
    if (is_wp_error($resp)) return [];
    $manifest = json_decode(wp_remote_retrieve_body($resp), true);
    if (!is_array($manifest)) return [];
    $urls = [];
    if (!empty($manifest['hub_url'])) {
        $urls[] = ['loc' => home_url($manifest['hub_url']), 'lastmod' => null];
    }
    foreach ($manifest['changed_pages'] ?? [] as $p) {
        $urls[] = ['loc' => home_url($p['url']), 'lastmod' => $p['lastmod'] ?? null];
    }
    return $urls;
}

// Priority 5 — ahead of WordPress's own redirect_canonical() (priority 10 on
// this same hook), which otherwise 301s this file-extension URL to a
// trailing-slash version before our handler ever runs.
add_action('template_redirect', function () {
    if (!get_query_var('pluscities_sitemap')) return;
    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach (pluscities_delivery_live_urls() as $entry) {
        echo '<url><loc>' . esc_url($entry['loc']) . '</loc>';
        if (!empty($entry['lastmod'])) echo '<lastmod>' . esc_html($entry['lastmod']) . '</lastmod>';
        echo '</url>' . "\n";
    }
    echo '</urlset>';
    exit;
}, 5);

/**
 * Sitemap inclusion, spec Section 5 — respect whichever SEO plugin the
 * client is already running rather than fighting it or generating a
 * competing, undiscoverable sitemap of our own. Each plugin's hook was
 * confirmed by reading its actual installed source (not assumed from
 * memory). get_index_links() returning one entry pointing at our own
 * self-served XML above is all either needs — we never need their internal
 * per-type routing to dispatch back to us, so handles_type() and
 * get_sitemap_links() are correctly-shaped no-ops, not partial work.
 *
 * Two near-identical classes, not one shared one: Yoast's own merge loop
 * does `$provider instanceof WPSEO_Sitemap_Provider` — a real interface
 * check, not duck typing — confirmed by reading inc/sitemaps/class-sitemaps.php
 * directly after a plain, non-implementing class silently vanished from its
 * output with no error. Rank Math's equivalent check is only
 * `is_object($provider)` (confirmed the same way), so it never needed this,
 * but giving it the same explicit-interface treatment costs nothing.
 */
function pluscities_delivery_sitemap_index_links() {
    if (!pluscities_delivery_live_urls()) return [];
    return [['loc' => home_url('/pluscities-sitemap.xml'), 'lastmod' => gmdate('c'), 'mod' => gmdate('c')]];
}

/** Same defined() checks the sitemap registration above already uses to tell
 *  SEO plugins apart, reused here for the health check-in rather than
 *  duplicating the detection logic. Safe to call anytime after plugins_loaded
 *  (always true by the time a front-end request reaches template_redirect). */
function pluscities_delivery_detected_seo_plugin() {
    if (defined('WPSEO_VERSION')) return 'Yoast SEO';
    if (defined('RANK_MATH_VERSION')) return 'Rank Math';
    if (defined('AIOSEO_VERSION')) return 'All in One SEO';
    return 'none';
}

// Deferred to plugins_loaded, not run at top-level file-load time — plugins
// load in their active_plugins option order (alphabetical by default), which
// put this plugin BEFORE seo-by-rank-math/wordpress-seo in that list. A
// top-level defined('RANK_MATH_VERSION') check here saw false every time,
// regardless of which was actually active, since Rank Math's own file hadn't
// run yet. plugins_loaded fires once every active plugin has been included,
// and it's also where each conditional provider class below gets declared —
// WPSEO_Sitemap_Provider only exists to implement against once Yoast's own
// file has actually loaded.
add_action('plugins_loaded', function () {
    if (defined('WPSEO_VERSION') && interface_exists('WPSEO_Sitemap_Provider')) {
        class PlusCities_Sitemap_Provider_Yoast implements WPSEO_Sitemap_Provider {
            public function handles_type($type) { return false; }
            public function get_sitemap_links($type, $max_entries, $current_page) { return []; }
            public function get_index_links($max_entries) { return pluscities_delivery_sitemap_index_links(); }
        }
        add_filter('wpseo_sitemaps_providers', function ($providers) {
            $providers[] = new PlusCities_Sitemap_Provider_Yoast();
            return $providers;
        });
    }
    if (defined('RANK_MATH_VERSION')) {
        class PlusCities_Sitemap_Provider_RankMath {
            public function handles_type($type) { return false; }
            public function get_sitemap_links($type, $max_entries, $current_page) { return []; }
            public function get_index_links($max_entries) { return pluscities_delivery_sitemap_index_links(); }
        }
        add_filter('rank_math/sitemap/providers', function ($providers) {
            $providers[] = new PlusCities_Sitemap_Provider_RankMath();
            return $providers;
        });
    }
    if (defined('AIOSEO_VERSION')) {
        // AIOSEO's shape is genuinely different, confirmed by reading
        // app/Common/Sitemap/Root.php directly: this filter runs on entries
        // AIOSEO already transformed to plain ['loc','lastmod'] arrays (not
        // the raw stored additionalPage objects), and folds them into
        // AIOSEO's OWN "additional pages" sub-sitemap rather than linking out
        // to a separate one of ours — so the array shape has to match
        // exactly, not just "some object with a URL on it." Also only runs
        // when the client has their own "Additional Pages" setting turned
        // on — a real constraint of that hook, not something forceable from
        // the outside.
        add_filter('aioseo_sitemap_additional_pages', function ($entries) {
            // Real per-page lastmod now that pluscities_delivery_live_urls()
            // carries one (2026-12-23) — gmdate('c') (page fetched
            // moments ago) only for the rare entry with none (the hub page),
            // since AIOSEO's own shape requires some lastmod value.
            foreach (pluscities_delivery_live_urls() as $entry) {
                $entries[] = ['loc' => $entry['loc'], 'lastmod' => $entry['lastmod'] ?: gmdate('c')];
            }
            return $entries;
        });
    }
});

// Universal fallback regardless of which SEO plugin (if any) is active —
// spec Section 5's "the plugin's own sitemap as a fallback when the client
// has none of those installed," plus a harmless, additive courtesy line
// even when one is: a Sitemap: directive is additive, not exclusive, so
// listing ours alongside an active plugin's own line doesn't conflict with it.
add_filter('robots_txt', function ($output) {
    return $output . "Sitemap: " . home_url('/pluscities-sitemap.xml') . "\n";
});

/** Settings page — just the API key and delivery base, same minimal shape as
 *  the old plugin's one-setting admin page. */
add_action('admin_menu', function () {
    add_options_page('PlusCities Delivery', 'PlusCities Delivery', 'manage_options', 'pluscities-delivery', 'pluscities_delivery_settings_page');
});
function pluscities_delivery_settings_page() {
    if (!empty($_POST['pluscities_api_key']) && check_admin_referer('pluscities_delivery_save')) {
        update_option('pluscities_api_key', sanitize_text_field($_POST['pluscities_api_key']));
        update_option('pluscities_site_rev_seen', 0); // force a full re-sync after a key change
        $newBase = trim(sanitize_text_field($_POST['pluscities_base_path'] ?? 'service-area'), '/');
        if ($newBase !== '' && $newBase !== get_option('pluscities_base_path')) {
            update_option('pluscities_base_path', $newBase);
            update_option('pluscities_rewrite_flush_needed', 1); // same pattern as the old plugin's lpc_rewrite_flush_needed
        }
        $newDeliveryBase = esc_url_raw(trim((string) ($_POST['pluscities_delivery_base'] ?? '')));
        if ($newDeliveryBase !== '') update_option('pluscities_delivery_base', $newDeliveryBase);
        echo '<div class="notice notice-success"><p>Saved.</p></div>';
    }
    if (get_option('pluscities_rewrite_flush_needed')) {
        flush_rewrite_rules();
        delete_option('pluscities_rewrite_flush_needed');
    }
    $key  = get_option('pluscities_api_key', '');
    $base = get_option('pluscities_base_path', 'service-area');
    $deliveryBase = pluscities_delivery_base();
    ?>
    <div class="wrap"><h1>PlusCities Delivery</h1>
    <form method="post">
        <?php wp_nonce_field('pluscities_delivery_save'); ?>
        <table class="form-table">
        <tr><th>API Key</th>
            <td><input type="text" name="pluscities_api_key" value="<?php echo esc_attr($key); ?>" style="width:400px;"></td>
        </tr>
        <tr><th>URL Base Path</th>
            <td><input type="text" name="pluscities_base_path" value="<?php echo esc_attr($base); ?>" style="width:200px;">
            <p class="description">e.g. "service-area" or "locations" — set once per client at onboarding, matching the agency's choice.</p></td>
        </tr>
        <tr><th>Delivery Server Address</th>
            <td><input type="text" name="pluscities_delivery_base" value="<?php echo esc_attr($deliveryBase); ?>" style="width:400px;">
            <p class="description">The PlusCities platform's own sync endpoint — different per install (a local test site reaches it via localhost; a real remote site needs the platform's real public address).</p></td>
        </tr>
        </table>
        <?php submit_button(); ?>
    </form>
    </div>
    <?php
}

/**
 * Fetches and caches ONE page's rendered bundle by its already-known page_id.
 * Shared by the bulk sync loop below and, as of 2026-12-05, by the two
 * request-time routes as a cache-miss self-heal: a page's content transient
 * used to carry a finite expiry (manifest's cache_ttl_seconds, default 24h)
 * so that a client with no admin edit (no site_rev bump) in longer than that
 * window had every one of its pages silently 404 — the url->page_id option
 * that pointed at it never expires, but the content behind it had quietly
 * timed out, and nothing re-fetched it since sync_if_needed() only pulls
 * page content on a site_rev advance. Cancellation already has its own
 * dedicated, always-checked mechanism (pluscities_cancelled_redirect, read
 * on every request below) — the content cache no longer needs to double as
 * a weak backstop for that, so it's now cached forever, same as the hub
 * page already was, and replaced only when the real content actually
 * changes. A miss here (expired some other way — e.g. an object-cache
 * eviction) heals itself with one live fetch instead of serving a false 404.
 */
function pluscities_delivery_fetch_page($pageId) {
    $key = get_option('pluscities_api_key', '');
    if ($key === '') return false;
    $resp = wp_remote_get(pluscities_delivery_base() . '?action=page&page_id=' . urlencode($pageId), [
        'headers' => ['Authorization' => 'Bearer ' . $key],
        'timeout' => 10,
    ]);
    if (is_wp_error($resp)) return false;
    $page = json_decode(wp_remote_retrieve_body($resp), true);
    if (!is_array($page) || empty($page['html'])) return false;
    set_transient('pluscities_page_' . $pageId, $page, 0);
    return $page;
}

/** Fetches the manifest + any changed pages, caching each page's rendered
 *  bundle as a transient keyed by page_id. Real poll-based contract (spec
 *  Section 9) — Phase 1 just triggers it at request time instead of WP-cron. */
function pluscities_delivery_sync_if_needed() {
    $key = get_option('pluscities_api_key', '');
    if ($key === '') return;

    $seenRev = (int) get_option('pluscities_site_rev_seen', 0);
    // Health info appended here, not on pluscities_delivery_live_urls()'s own
    // manifest call — this is the one real recurring heartbeat (spec Section
    // 9's poll-based contract), the other is a one-off sitemap-building fetch.
    $resp = wp_remote_get(pluscities_delivery_base() . '?action=manifest&site_rev=' . $seenRev
        . '&plugin_version=' . urlencode(PLUSCITIES_DELIVERY_VERSION)
        . '&theme=' . urlencode(wp_get_theme()->get('Name'))
        . '&seo_plugin=' . urlencode(pluscities_delivery_detected_seo_plugin()), [
        'headers' => ['Authorization' => 'Bearer ' . $key],
        'timeout' => 10,
    ]);
    if (is_wp_error($resp)) return; // offline — serve whatever's already cached, per the fallback below
    $manifest = json_decode(wp_remote_retrieve_body($resp), true);
    if (!is_array($manifest) || !isset($manifest['site_rev'])) return;

    // Site-wide footer pill settings — persisted on EVERY successful manifest
    // fetch, unconditionally, not gated on the site_rev check below. These
    // change independently of page content (the Platform Admin can flip the
    // pill on/off or reword it without touching a single page), so gating
    // them on "did a page change" would mean a pill edit silently waits for
    // the next unrelated content change to actually show up site-wide.
    update_option('pluscities_pill_enabled', !empty($manifest['pill_enabled']) ? 1 : 0);
    update_option('pluscities_pill_text', (string) ($manifest['pill_text'] ?? 'All Service Areas'));
    update_option('pluscities_prefix_service_pages', array_key_exists('prefix_service_pages', $manifest) && !$manifest['prefix_service_pages'] ? 0 : 1);

    // Old-slug -> current-slug 301 redirects — same unconditional-every-
    // manifest treatment as the pill settings above. Added 2026-12-28 after
    // a live SEO review found a real, already-ranked page 404ing on its
    // pre-migration URL with no redirect in place. One option per old slug
    // (pluscities_redirect_<md5>), checked in the main route below before
    // giving up and letting WordPress 404.
    foreach ((array) ($manifest['redirects'] ?? []) as $oldUrl => $newUrl) {
        update_option('pluscities_redirect_' . md5((string) $oldUrl), (string) $newUrl);
    }

    // base_path drives the actual REGISTERED rewrite rules (hub route +
    // prefixed-service-page catch-all), not just an option value read fresh
    // each request the way the two above are — a real bug found live
    // 2026-11-27: changing the Service Area URL slug on the admin panel's
    // Service Area tab updated client.url_base_path server-side (and every
    // NEW page's slug used it correctly), but this plugin's own rewrite
    // rules kept matching the OLD value until something explicitly
    // regenerated + flushed them, which nothing did — the hub page went
    // unreachable at its new URL while the stale old URL kept half-working.
    // Only flush on an actual change, not every sync — flush_rewrite_rules()
    // rewrites a real DB option and shouldn't run on every single pageview.
    $newBasePath = trim((string) ($manifest['base_path'] ?? ''), '/');
    $oldBasePath = get_option('pluscities_base_path', 'service-area');
    if ($newBasePath !== '' && $newBasePath !== $oldBasePath) {
        // add_rewrite_rule() only ever ADDS — it has no concept of "replace
        // the rule this plugin registered last time," so without explicitly
        // removing the two old base-path-specific patterns first, the OLD
        // base path keeps matching forever alongside the new one (found
        // live 2026-11-27: both /service-area/ and /service-area1/ served
        // the same hub page after a rename, instead of the old one 404ing).
        global $wp_rewrite;
        unset(
            $wp_rewrite->extra_rules_top['^' . $oldBasePath . '/(.+)/?$'],
            $wp_rewrite->extra_rules_top['^' . $oldBasePath . '/?$']
        );
        update_option('pluscities_base_path', $newBasePath);
        pluscities_delivery_add_rewrite_rules();
        flush_rewrite_rules();
    }

    // Cancellation, added 2026-11-24 — checked before the site_rev gate
    // below, since a cancelled-past-grace manifest always reports
    // site_rev=0/unchanged live_page_ids but still needs the redirect flag
    // to take effect every single request, not just the next time something
    // changes. Clearing the option on an un-cancelled manifest handles
    // reactivation the same way.
    if (!empty($manifest['cancelled'])) {
        update_option('pluscities_cancelled_redirect', $manifest['redirect_to'] ?? '');
    } else {
        delete_option('pluscities_cancelled_redirect');
    }

    // Gate on site_rev advancing, not on changed_pages being non-empty —
    // if a client unpublishes their LAST remaining live page, changed_pages
    // comes back empty even though site_rev genuinely moved; gating on
    // changed_pages would skip updating site_rev_seen forever AND skip the
    // reconciliation below, leaking that page's cache indefinitely. Also
    // never short-circuit here while cancelled — site_rev alone wouldn't
    // move just because the grace period ended, but the reconciliation
    // below (wiping every cached page via an empty live_page_ids) still
    // needs to run every single check-in until this client is reactivated.
    if ((int) $manifest['site_rev'] <= $seenRev && empty($manifest['cancelled'])) return;

    foreach ($manifest['changed_pages'] ?? [] as $cp) {
        // cache_ttl_seconds (manifest/platform setting) no longer governs
        // page content — see pluscities_delivery_fetch_page()'s docblock for
        // why a finite expiry here was the actual bug, not a safety net.
        if (pluscities_delivery_fetch_page($cp['page_id'])) {
            update_option('pluscities_page_url_' . md5($cp['url']), $cp['page_id']);
        }
    }

    // Reconciliation — delete anything cached earlier that's no longer
    // correct. Two distinct stale cases, not one:
    //   1. A page that got unpublished — its page_id is no longer in
    //      live_page_ids at all.
    //   2. A page that got RENAMED (its slug changed, e.g. the Slug field
    //      or a Niche Library keyword edit) — its page_id is still live,
    //      but THIS url hash isn't its current one any more. A real bug
    //      found live 2026-11-27: the old check only ever looked at whether
    //      the page_id was still live, never whether a given cached URL was
    //      still that page's real one — so a renamed page's OLD url kept
    //      serving its content forever, directly contradicting the "no
    //      redirect, the old URL just 404s" design the admin panel's own
    //      confirm-before-rename warning promises.
    // changed_pages is the full live set's current urls whenever site_rev
    // advances (Phase 1 returns every live page, not a true diff — see the
    // comment on $changed in pluscities_sync.php), so it's a complete valid
    // set to check hashes against, not a partial one.
    $liveSet = array_flip($manifest['live_page_ids'] ?? []);
    $validUrlHashes = array_flip(array_map(fn($cp) => md5($cp['url']), $manifest['changed_pages'] ?? []));
    global $wpdb;
    $cachedUrlOptions = $wpdb->get_results(
        "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'pluscities_page_url_%'"
    );
    foreach ($cachedUrlOptions as $opt) {
        $hash = substr($opt->option_name, strlen('pluscities_page_url_'));
        $cachedPageId = $opt->option_value;
        if (!isset($validUrlHashes[$hash])) {
            delete_option($opt->option_name);
            // Only drop the page's own content cache if the page_id itself
            // is gone too — if it's still live, this was just its OLD url;
            // the transient under this same page_id is still correct
            // content for whichever url (plural, potentially) IS still
            // valid for it, cached above moments earlier in this same pass.
            if (!isset($liveSet[$cachedPageId])) {
                delete_transient('pluscities_page_' . $cachedPageId);
            }
        }
    }

    // The hub/listing page is a client-level aggregate, not one of the pages
    // in changed_pages above — refetched once per sync pass (same trigger:
    // only runs when the manifest shows the client's site_rev moved), rather
    // than on a separate polling schedule of its own.
    $hubResp = wp_remote_get(pluscities_delivery_base() . '?action=hub', [
        'headers' => ['Authorization' => 'Bearer ' . $key],
        'timeout' => 10,
    ]);
    if (!is_wp_error($hubResp)) {
        $hub = json_decode(wp_remote_retrieve_body($hubResp), true);
        if (is_array($hub) && !empty($hub['html'])) {
            set_transient('pluscities_hub_content', $hub, 0);
        } else {
            // The hub page was turned off (or the fetch errored) server-side.
            // This transient has no TTL (0 = never expires), so without this
            // the route would keep serving whatever was cached before,
            // forever — explicitly clear it so the route starts 404ing.
            delete_transient('pluscities_hub_content');
        }
    }

    update_option('pluscities_site_rev_seen', (int) $manifest['site_rev']);
}

/**
 * Site-wide floating footer pill — the one piece of the retired "Landing
 * Page Client" plugin's design (includes/footer_link.php, removed in the
 * Stage 3 cleanup) carried forward into this one: a fixed bottom-right link
 * back to the hub page, on EVERY page of the site, not just the PlusCities
 * routes this plugin itself renders. Same reasoning Scott landed on for the
 * old plugin after two failed attempts at an in-flow version (2026-11-15):
 * an in-flow wp_footer() link lands wherever a given theme happens to fire
 * wp_footer(), which on at least one real theme put it buried under that
 * theme's own fixed-position elements. Fixed positioning sidesteps DOM
 * placement entirely instead of fighting each theme's markup.
 *
 * Calls the sync check itself, same as the two template_redirect handlers
 * below — this is the only hook that fires on pages neither of those two
 * ever touch (the theme's own homepage, blog, etc.), so without this call
 * here the pill's enabled/text options would only ever update when a
 * visitor happened to land on a PlusCities page first.
 */
add_action('wp_footer', 'pluscities_delivery_render_pill');
function pluscities_delivery_render_pill() {
    if (get_option('pluscities_api_key', '') === '') return;
    pluscities_delivery_sync_if_needed();
    if (!get_option('pluscities_pill_enabled', 1)) return;
    // A cancelled-past-grace client already 301s every PlusCities route to
    // their homepage (see the two template_redirect handlers below) — the
    // pill would otherwise keep linking to a hub page that no longer serves
    // anything.
    if (get_option('pluscities_cancelled_redirect', '') !== '') return;

    $base  = trim(get_option('pluscities_base_path', 'service-area'), '/');
    $label = get_option('pluscities_pill_text', 'All Service Areas');
    echo '<a href="' . esc_url(home_url('/' . $base . '/')) . '" class="pluscities-footer-pill" style="position:fixed;right:16px;bottom:16px;z-index:999999;background:#1a1a2e;color:#fff;padding:10px 18px;border-radius:999px;font-weight:600;font-size:14px;line-height:1.2;text-decoration:none;box-shadow:0 2px 10px rgba(0,0,0,.25);">'
        . esc_html($label) . '</a>';
}

/**
 * Shared "place this already-rendered page" output — title/meta/canonical/
 * schema/style in <head>, HTML inside the theme's own header/footer, thin
 * placement only (spec Section 9). $page false/null renders a real 404.
 * Used by every route that can reach a PlusCities page: the city/service
 * route, the hub route, and the root-level fallback below. Always exits.
 */
function pluscities_delivery_output_page($page) {
    if (!$page) {
        status_header(404);
        get_header();
        echo '<p>Page not found.</p>';
        get_footer();
        exit;
    }
    add_filter('document_title_parts', function ($parts) use ($page) {
        // Our own title is already a complete, self-contained title (service +
        // city + business name) — WordPress's default behavior still appends
        // " – {site name}" on top of it, which reads as a real duplicate
        // whenever a client's blogname happens to be their own business name
        // (not a coincidence specific to one client — any client could hit
        // this). Clearing 'site'/'tagline' here, not just setting 'title'.
        $parts = ['title' => $page['head']['title'] ?? $parts['title']];
        return $parts;
    });
    // wp-builder-site.php (the sibling mu-plugin every WP Builder site also
    // ships) answers the EARLIER 'pre_get_document_title' filter at priority
    // 20 — since a PlusCities URL isn't a real registered post/page, its
    // is_home()-fallback lookup resolves to the site's Blog page and returns
    // THAT page's saved title, short-circuiting wp_get_document_title()
    // before document_title_parts above is ever consulted. Found live
    // 2026-12-26: a real service page showed "Blog | {business}" in the
    // <title> tag while meta description/OG were correct (those come from
    // the wp_head echo below, unaffected by this). Hooking the same filter
    // at a later priority — not editing wp-builder-site.php — keeps each
    // plugin answering only for requests it actually owns.
    add_filter('pre_get_document_title', function ($title) use ($page) {
        return $page['head']['title'] ?? $title;
    }, 30);
    add_action('wp_head', function () use ($page) {
        if (!empty($page['head']['meta_description'])) {
            echo '<meta name="description" content="' . esc_attr($page['head']['meta_description']) . '">' . "\n";
        }
        if (!empty($page['head']['canonical'])) {
            echo '<link rel="canonical" href="' . esc_url($page['head']['canonical']) . '">' . "\n";
        }
        // Open Graph + Twitter Card, added 2026-12-23 — previously absent
        // sitewide (social shares showed blank/generic previews). Thin
        // placement only, same rule as everything else here: the server
        // (admin/pluscities_sync.php, via pluscities_assemble_seo_head())
        // already decided which tags exist and what they say; a key that's
        // absent (e.g. og_image when no photo resolved) is just skipped.
        $ogProps = ['og_title' => 'og:title', 'og_description' => 'og:description', 'og_url' => 'og:url',
            'og_type' => 'og:type', 'og_site_name' => 'og:site_name', 'og_image' => 'og:image'];
        foreach ($ogProps as $key => $property) {
            if (!empty($page['head'][$key])) {
                echo '<meta property="' . esc_attr($property) . '" content="' . esc_attr($page['head'][$key]) . '">' . "\n";
            }
        }
        $twitterNames = ['twitter_card' => 'twitter:card', 'twitter_title' => 'twitter:title',
            'twitter_description' => 'twitter:description', 'twitter_image' => 'twitter:image'];
        foreach ($twitterNames as $key => $name) {
            if (!empty($page['head'][$key])) {
                echo '<meta name="' . esc_attr($name) . '" content="' . esc_attr($page['head'][$key]) . '">' . "\n";
            }
        }
        if (!empty($page['style'])) echo $page['style'] . "\n";
        // Schema arrived already-assembled from the server (spec Section 5) —
        // the plugin's only job is placing it, same "thin plugin" rule as the
        // HTML itself. One <script> tag per schema object, not one array,
        // since that's the format Google's own rich-results tooling expects.
        foreach ($page['head']['schema'] ?? [] as $schemaObject) {
            echo '<script type="application/ld+json">' . wp_json_encode($schemaObject) . '</script>' . "\n";
        }
    });
    // Engagement: click tracking (2026-12-23) + Dynamic Number Insertion
    // (same day) — one shared script, since both act on the exact same
    // phone element and DNI's swap has to happen before a click-tracking
    // listener can know what number was actually on screen. Printed only
    // when at least one of the two is turned on for this client (manifest's
    // 'tracking'.'enabled' / 'tracking'.'dni'.'enabled'); omitted entirely
    // otherwise, so a client who hasn't set either up sees zero change.
    if (!empty($page['tracking']['enabled']) || !empty($page['tracking']['dni']['enabled'])) {
        add_action('wp_footer', function () use ($page) {
            $cfg = $page['tracking'];
            $dni = $cfg['dni'] ?? [];
            ?>
<script>
(function(){
    var cfg = <?php echo wp_json_encode([
        'pageId' => $cfg['page_id'], 'token' => $cfg['token'], 'endpoint' => $cfg['endpoint'],
        'dniEnabled' => !empty($dni['enabled']), 'dniNumber' => $dni['number'] ?? null,
        'staticNumber' => $dni['static'] ?? '', 'cookieDays' => (int) ($dni['cookie_days'] ?? 90),
    ]); ?>;

    // ---- Dynamic Number Insertion: swap the static number for this page's
    // assigned one, or whatever an earlier page's touch left in the cookie
    // — runs before click tracking below so a phone click already knows
    // which number was really on screen. Exact-string match only (never a
    // phone-shaped regex) on both the tel: href and the visible text, which
    // is what lets this reach the theme's own header/footer (not PlusCities'
    // to own) without risking an unrelated number elsewhere on the page. ----
    var COOKIE = 'pc_dni_number';
    function getCookie(name) {
        var m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : null;
    }
    function setCookie(name, value, days) {
        var d = new Date();
        d.setTime(d.getTime() + days * 86400000);
        document.cookie = name + '=' + encodeURIComponent(value) + ';expires=' + d.toUTCString() + ';path=/';
    }
    function digits(s) { return (s || '').replace(/[^0-9+]/g, ''); }
    // Visible text nodes only — explicitly skips <script>/<style>, so the
    // JSON-LD schema's own telephone field (which has to stay the real
    // business number for NAP consistency) is never touched.
    function replaceTextNodes(fromDisplay, toDisplay) {
        if (!fromDisplay || !toDisplay || fromDisplay === toDisplay) return;
        var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                var p = node.parentNode;
                return (p && (p.nodeName === 'SCRIPT' || p.nodeName === 'STYLE'))
                    ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
            }
        });
        var node, toFix = [];
        while ((node = walker.nextNode())) { if (node.nodeValue.indexOf(fromDisplay) !== -1) toFix.push(node); }
        for (var j = 0; j < toFix.length; j++) toFix[j].nodeValue = toFix[j].nodeValue.split(fromDisplay).join(toDisplay);
    }
    function swapNumber(fromDisplay, toDisplay) {
        if (!fromDisplay || !toDisplay || fromDisplay === toDisplay) return;
        var fromTel = 'tel:' + digits(fromDisplay), toTel = 'tel:' + digits(toDisplay);
        var links = document.querySelectorAll('a[href="' + fromTel + '"]');
        for (var i = 0; i < links.length; i++) links[i].setAttribute('href', toTel);
        replaceTextNodes(fromDisplay, toDisplay);
        // AI-written body content (FAQ answers, process steps, etc.) isn't
        // read live the way the deterministic CTA buttons are — it's
        // whatever text the writer generated at the time, which sometimes
        // states the number in plain digits ("3303668873") rather than the
        // client's exact stored display format. A real page found 21 such
        // occurrences going unswapped (2026-12-24) while the 4 formatted
        // ones worked fine. Second pass, same style the sentence already
        // used (plain digits -> plain digits), so a swap never mixes an
        // unformatted sentence with a suddenly-parenthesized number.
        replaceTextNodes(digits(fromDisplay), digits(toDisplay));
    }
    var shownNumber = cfg.staticNumber;
    if (cfg.dniEnabled) {
        var active = cfg.dniNumber;
        if (active) { setCookie(COOKIE, active, cfg.cookieDays); } else { active = getCookie(COOKIE); }
        if (active) { swapNumber(cfg.staticNumber, active); shownNumber = active; }
    }

    // ---- Click tracking ----
    if (!cfg.endpoint || !navigator.sendBeacon) return;
    function send(eventType, numberShown) {
        var body = JSON.stringify({page_id: cfg.pageId, event_type: eventType, token: cfg.token, number_shown: numberShown || ''});
        // text/plain, not application/json — this is a CROSS-ORIGIN request
        // (the client's own domain posting to app.pluscities.com), and
        // application/json isn't one of the browser's CORS-safelisted
        // "simple" content types. That forces a preflight OPTIONS request
        // first, which admin/pluscities_track.php doesn't handle (it only
        // answers POST) — the browser silently drops the real beacon when
        // that preflight fails, so clicks never actually reached the server.
        // text/plain avoids the preflight entirely; the server already
        // json_decode()s the raw body regardless of what Content-Type says.
        navigator.sendBeacon(cfg.endpoint, new Blob([body], {type: 'text/plain'}));
    }
    document.addEventListener('click', function(e) {
        var el = e.target.closest ? e.target.closest('a[href^="tel:"]') : null;
        if (el) { send('phone_click', shownNumber); return; }
        el = e.target.closest ? e.target.closest('a.lpc-cta-button-secondary') : null;
        if (el) { send('contact_click'); }
    }, true);
})();
</script>
            <?php
        });
    }
    get_header();
    // Real <main> landmark, not a plain <div> — confirmed live via a
    // PageSpeed/Lighthouse report (2026-12-26) that this theme's own
    // template never provides one anywhere on the page, failing the
    // "Document does not have a main landmark" accessibility check. Same
    // class kept for any existing CSS targeting .pluscities-page.
    echo '<main class="pluscities-page">' . $page['html'] . '</main>';
    get_footer();
    exit;
}

add_action('template_redirect', function () {
    $slug = get_query_var('pluscities_slug');
    if (!$slug) return;

    pluscities_delivery_sync_if_needed();

    // Cancellation redirect, added 2026-11-24 — checked on every request for
    // a PlusCities URL, not just when the cache happens to be empty, so a
    // cancelled client's pages actually stop being reachable rather than
    // relying on the cache wipe alone (belt and suspenders: the cache gets
    // wiped too, via pluscities_delivery_sync_if_needed()'s reconciliation).
    $cancelledRedirect = get_option('pluscities_cancelled_redirect', '');
    if ($cancelledRedirect !== '') {
        wp_redirect($cancelledRedirect, 301);
        exit;
    }

    // Captured raw from the rewrite rule, so this is the exact same string
    // the server computed as this page's slug (flat, nested, whatever the
    // client's slug pattern produced) — looked up directly, not reassembled
    // from separate city/service pieces the way a fixed two-segment URL
    // shape would have allowed.
    $base   = trim(get_option('pluscities_base_path', 'service-area'), '/');
    $url    = '/' . $base . '/' . trim($slug, '/') . '/';
    $pageId = get_option('pluscities_page_url_' . md5($url));
    $page   = $pageId ? get_transient('pluscities_page_' . $pageId) : false;
    if ($pageId && !$page) $page = pluscities_delivery_fetch_page($pageId);

    // No current page at this exact URL — check whether it's a page that
    // moved (re-slugged) rather than one that never existed, before falling
    // through to pluscities_delivery_output_page()'s own 404. A real 301
    // here, not a client-side redirect, so a search engine that already has
    // this URL indexed transfers ranking signal to the new one instead of
    // losing it to a hard 404.
    if (!$pageId) {
        $redirectTo = get_option('pluscities_redirect_' . md5($url));
        if ($redirectTo) {
            wp_redirect($redirectTo, 301);
            exit;
        }
    }

    pluscities_delivery_output_page($page);
});

// Separate closure, not folded into the one above — different query var, and
// the existing closure's own early-return (`if (!$city || !$service) return;`)
// would otherwise need restructuring, which risks the already-working page
// route for no benefit.
add_action('template_redirect', function () {
    if (!get_query_var('pluscities_hub')) return;

    pluscities_delivery_sync_if_needed();

    pluscities_delivery_output_page(get_transient('pluscities_hub_content'));
});

/**
 * Root-level fallback for a client with "Service pages live under /{base}/"
 * turned off (admin/pluscities_hub_edit.php's prefix_service_pages) — a
 * service page's slug then sits at the site root instead of under the
 * reserved base-path namespace, so there's no rewrite rule that can safely
 * claim it the way the city/service route above does (a root catch-all
 * would try to intercept every real page/post on the site, not just
 * PlusCities ones). Only ever engages on a genuine WordPress 404 — real
 * content on this client's site always wins a collision; a PlusCities page
 * that happens to share a slug with real content just stays unreachable,
 * same disclosed tradeoff as the admin screen's own warning text.
 * Priority 20 (after the two routes above, which run at the default 10) so
 * if a request somehow matched both, the real route always wins outright.
 */
add_action('template_redirect', function () {
    if (!is_404()) return;
    if (get_option('pluscities_api_key', '') === '') return;
    if (get_option('pluscities_prefix_service_pages', 1)) return;

    // The other two routes already 301 a cancelled-past-grace client's whole
    // site; nothing left for this fallback to do once that's in effect.
    if (get_option('pluscities_cancelled_redirect', '') !== '') return;

    $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if ($path === '') return; // never hijack the homepage itself

    pluscities_delivery_sync_if_needed();

    $url    = '/' . $path . '/';
    $pageId = get_option('pluscities_page_url_' . md5($url));
    $page   = $pageId ? get_transient('pluscities_page_' . $pageId) : false;
    if ($pageId && !$page) $page = pluscities_delivery_fetch_page($pageId);
    if (!$pageId) {
        $redirectTo = get_option('pluscities_redirect_' . md5($url));
        if ($redirectTo) { wp_redirect($redirectTo, 301); exit; }
    }
    if (!$page) return; // genuinely not ours either — leave WordPress's real 404 alone

    // WordPress already flagged this request 404 (that's the only reason
    // we're here) and will send that status unless overridden — found a
    // real page, so this needs a real 200, not real content behind a 404
    // status (which Google would never index).
    status_header(200);
    pluscities_delivery_output_page($page);
}, 20);
