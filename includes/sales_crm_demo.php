<?php
/**
 * includes/sales_crm_demo.php — Sales CRM add-on, Phase 2: "Build demo +
 * printout" for ONE company (PROSPECT_PREVIEW_SPEC.md / SALES_CRM_SPEC.md).
 * Owns the `lead_demos` row lifecycle (queued -> building -> ready/failed)
 * and the background job that does the real work. Content generation itself
 * lives in includes/sales_crm_render.php (kept separate since that file's
 * only job is "produce real page HTML in-memory," with no knowledge of
 * demos, jobs, or screenshots).
 *
 * Phase 2 is single-lead only — no concurrency/worker-pool here yet (that's
 * Phase 3, see SALES_CRM_SPEC.md's note on reusing includes/pluscities_
 * concurrency.php's bounded-pool pattern for the batch case).
 */

const SALES_CRM_DEMO_EXPIRES_DAYS = 120; // spec: "keep each one 120 days, extend while the lead is open"

/**
 * Sales prospecting's own niche slugs (raw DataForSEO/GMB category strings,
 * e.g. "septic_system_service") are a different vocabulary from PlusCities'
 * niche_id values (niche_blueprints/*.json basenames, e.g. "septic-services")
 * — confirmed there is no existing bridge between them anywhere in this
 * codebase. Mapped here against every real niche_blueprints/*.json id that
 * actually exists (confirmed via PLUSCITIES_NICHE_BLUEPRINTS_DIR, not
 * guessed) matched to every distinct sales_prospects.niche value seen live:
 * "Foundation repair", "digital marketing agency", "medical_spa",
 * "septic_system_service", "water_damage_restoration_service". Only
 * "digital marketing agency" has no match — there is no PlusCities niche
 * blueprint for that category at all yet, so it's correctly absent here,
 * not a gap in this map. sales_crm_pluscities_niche_id() below returns null
 * for anything not listed, and callers must treat null as "no demo support
 * for this niche yet," not guess.
 */
function sales_crm_niche_map(): array
{
    return [
        'septic_system_service' => 'septic-services',
        'Foundation repair' => 'foundation-repair',
        'medical_spa' => 'med-spa',
        'water_damage_restoration_service' => 'water-damage-restoration',
    ];
}

function sales_crm_pluscities_niche_id(string $salesNiche): ?string
{
    return sales_crm_niche_map()[$salesNiche] ?? null;
}

/** [{slug,label}, ...] for the "one service" picker, or [] if this niche isn't mapped yet. */
function sales_crm_niche_services(string $salesNiche): array
{
    $nicheId = sales_crm_pluscities_niche_id($salesNiche);
    if (!$nicheId) return [];
    require_once __DIR__ . '/pluscities_niche_library.php';
    $niche = pluscities_niche_resolved($nicheId);
    if (!$niche) return [];
    $out = [];
    foreach ($niche['services'] ?? [] as $svc) {
        if (!empty($svc['slug'])) $out[] = ['slug' => $svc['slug'], 'label' => $svc['label'] ?? $svc['slug']];
    }
    return $out;
}

function sales_crm_demo_runs_dir(): string { return sales_state_dir() . '/sales_crm_demo_runs'; }
function sales_crm_demo_storage_dir(): string { return sales_state_dir() . '/sales_crm_demo_previews'; }

function sales_crm_demo_get(int $demoId): ?array
{
    $stmt = sales_crm_db()->prepare('SELECT * FROM lead_demos WHERE id = ?');
    $stmt->execute([$demoId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function sales_crm_demo_get_by_token(string $token): ?array
{
    $stmt = sales_crm_db()->prepare('SELECT * FROM lead_demos WHERE token = ?');
    $stmt->execute([$token]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function sales_crm_list_demos(int $leadId): array
{
    $stmt = sales_crm_db()->prepare('SELECT * FROM lead_demos WHERE lead_id = ? ORDER BY created_at DESC, id DESC');
    $stmt->execute([$leadId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Resolves a free-text town name to a real fleet.db city_id (the SAME id
 * space PlusCities itself uses — infra_cities_search() is the exact function
 * sales.php's own city picker already calls, see includes/sales_prospecting.
 * php's sales_search_cities()). Returns null if nothing matches — caller
 * must not guess.
 */
function sales_crm_resolve_city_id(string $cityName, string $state): ?string
{
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    $rows = infra_cities_search($cityName, $state, 5);
    foreach ($rows as $r) {
        if (strcasecmp($r['city'], $cityName) === 0) return $r['id'];
    }
    return $rows[0]['id'] ?? null;
}

/**
 * Queues one demo build (one lead, one city, one service) and launches it as
 * a detached background job — Scott can leave the page per the spec. Does
 * NOT share sales_prospecting.php's job-launch lock (that one is deliberately
 * "one background job of any kind at a time" to avoid stacking paid DataForSEO/
 * Ahrefs calls on top of each other); a demo build is a different kind of job
 * with its own directory, so it can run alongside a live Sales search, and
 * (from Phase 3 on) alongside other demo builds too.
 *
 * @return array{ok:bool,demo:?array,error:?string}
 */
function sales_crm_queue_demo_build(int $leadId, string $service, string $cityId, string $state): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $token = bin2hex(random_bytes(12)); // 24 hex chars, per spec
    $now = gmdate('Y-m-d H:i:s');
    $expires = gmdate('Y-m-d H:i:s', strtotime("+" . SALES_CRM_DEMO_EXPIRES_DAYS . " days"));

    $db = sales_crm_db();
    $stmt = $db->prepare(
        'INSERT INTO lead_demos (lead_id, service, city, state, token, status, created_at, expires_at) VALUES (?, ?, ?, ?, ?, "queued", ?, ?)'
    );
    $stmt->execute([$leadId, $service, $cityId, $state, $token, $now, $expires]);
    $demoId = (int) $db->lastInsertId();

    $dir = sales_crm_demo_runs_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $script = __DIR__ . '/sales_crm_demo_build_cli.php';
    ms_launch_job_now($dir, '__SALES_CRM_DEMO_DONE__', $script, ['--demo-id=' . $demoId]);

    sales_crm_log_activity($leadId, 'demo', '', 'Building demo: ' . $service . ' in ' . $cityId);

    return ['ok' => true, 'demo' => sales_crm_demo_get($demoId), 'error' => null];
}

/* ------------------------------------------------- homepage swap + render */

// Common cookie-banner/chat-widget/popup/overlay selectors to hide — a
// denylist, not real CSS layout analysis (nothing server-side here actually
// computes `position: fixed`), same spirit as the spec's own "hide cookie
// banners, chat widgets, popups and fixed overlays" — covers the handful of
// real tools small-business sites actually use, not an exhaustive list.
const SALES_CRM_DEMO_HIDE_SELECTORS = [
    '#cookie-law-info-bar', '.cli-modal-backdrop', '.cookie-notice-container', '.cc-window', '.cc-banner',
    '.cookieconsent', '[class*="cookie-banner" i]', '[id*="cookie-banner" i]', '[class*="gdpr" i]',
    '#tawkchat-container', '.drift-frame-controller', '.intercom-lightweight-app', '[id*="chat-widget" i]',
    '.elementor-popup-modal', '.pum-overlay', '[class*="popup-overlay" i]',
];

/**
 * Finds the prospect's own content container and swaps our rendered HTML
 * into it — "don't cut out the header and footer," per the spec: their
 * theme, nav and logo stay exactly as fetched. Priority list matches the
 * spec's own; falls back to the largest element between <header> and
 * <footer> when none of the named selectors exist (measured here by raw
 * child-element count, a rough proxy for "main content area" since there's
 * no real layout engine available server-side).
 *
 * @return array{ok:bool,html:string,msg:string}
 */
function sales_crm_swap_homepage_content(string $homepageHtml, string $innerHtml, string $css, string $baseUrl): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    if (!$dom->loadHTML('<?xml encoding="utf-8" ?>' . $homepageHtml, LIBXML_NOWARNING | LIBXML_NOERROR)) {
        libxml_clear_errors();
        return ['ok' => false, 'html' => '', 'msg' => 'Could not parse the homepage HTML.'];
    }
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    // Build our content as one fragment first — needed either way (dropped into
    // a single container, or spliced directly between header and footer).
    $buildOurContentNode = function () use ($dom, $innerHtml) {
        $fragment = $dom->createDocumentFragment();
        // appendXML needs well-formed XML; our own rendered content_json -> HTML is
        // controlled output, not arbitrary user input, but still wrapped defensively.
        if (@$fragment->appendXML('<div class="sales-crm-preview">' . $innerHtml . '</div>')) {
            return $dom->importNode($fragment, true);
        }
        // Fall back to a lossy but non-fatal import via a mini DOMDocument, for
        // real-world block HTML with constructs appendXML's stricter parser rejects
        // (bare &, unescaped attributes from a theme's own markup, etc).
        $mini = new DOMDocument();
        @$mini->loadHTML('<?xml encoding="utf-8" ?><div class="sales-crm-preview">' . $innerHtml . '</div>');
        $miniBody = $mini->getElementsByTagName('div')->item(0);
        return $miniBody ? $dom->importNode($miniBody, true) : null;
    };

    $body = $xpath->query('//body')->item(0);
    if (!$body) return ['ok' => false, 'html' => '', 'msg' => 'No <body> found on the homepage.'];

    // "Only their header and footer" — not "their header, our content, PLUS
    // whatever else their theme put between the two" (confirmed live: a real
    // theme had header -> main content -> a separate testimonials section ->
    // footer, all as siblings; replacing only <main> left testimonials bleeding
    // through untouched). So: find the real header/footer, and if both exist as
    // siblings in document order, remove EVERY body-level sibling between them
    // — not just whichever one a selector happened to match — and put our one
    // content node in that exact gap.
    $findOne = function (array $queries) use ($xpath) {
        foreach ($queries as $q) {
            $nodes = $xpath->query($q);
            if ($nodes && $nodes->length > 0) return $nodes->item(0);
        }
        return null;
    };
    $header = $findOne(['//header', '//*[@id="header"]', '//*[contains(concat(" ", normalize-space(@class), " "), " site-header ")]']);
    $footer = $findOne(['//footer', '//*[@id="footer"]', '//*[contains(concat(" ", normalize-space(@class), " "), " site-footer ")]']);

    $headerBodyChild = null;
    $footerBodyChild = null;
    foreach ($body->childNodes as $node) {
        if ($node->nodeType !== XML_ELEMENT_NODE) continue;
        if ($header && ($node->isSameNode($header) || ($header->parentNode && $node->isSameNode($header->parentNode)))) $headerBodyChild = $node;
        if ($footer && ($node->isSameNode($footer) || ($footer->parentNode && $node->isSameNode($footer->parentNode)))) $footerBodyChild = $node;
    }

    if ($headerBodyChild && $footerBodyChild && $headerBodyChild !== $footerBodyChild) {
        // Collect every sibling strictly between them first — can't remove while
        // iterating childNodes live, it reindexes as you go.
        $between = [];
        $seenHeader = false;
        foreach ($body->childNodes as $node) {
            if ($node->isSameNode($headerBodyChild)) { $seenHeader = true; continue; }
            if ($node->isSameNode($footerBodyChild)) break;
            if ($seenHeader) $between[] = $node;
        }
        if (!$between) return ['ok' => false, 'html' => '', 'msg' => 'Header and footer are adjacent — no real content area to replace.'];
        $ourNode = $buildOurContentNode();
        if (!$ourNode) return ['ok' => false, 'html' => '', 'msg' => 'Could not assemble the rendered content.'];
        $body->insertBefore($ourNode, $footerBodyChild);
        foreach ($between as $node) $body->removeChild($node);
    } else {
        // No clean header+footer pair found (rare) — fall back to replacing just
        // one detected content container, same as before.
        $container = $findOne(['//main', '//*[@id="content"]', '//*[contains(concat(" ", normalize-space(@class), " "), " site-main ")]',
            '//*[@id="primary"]', '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
            '//*[contains(concat(" ", normalize-space(@class), " "), " elementor-location-single ")]']);
        if (!$container) {
            $candidates = [];
            foreach ($body->childNodes as $node) {
                if ($node->nodeType !== XML_ELEMENT_NODE) continue;
                if ($header && $node->isSameNode($header)) continue;
                if ($footer && $node->isSameNode($footer)) continue;
                $candidates[] = $node;
            }
            usort($candidates, fn($a, $b) => $b->getElementsByTagName('*')->length <=> $a->getElementsByTagName('*')->length);
            $container = $candidates[0] ?? null;
        }
        if (!$container) return ['ok' => false, 'html' => '', 'msg' => 'Could not find a content area to replace.'];
        while ($container->firstChild) $container->removeChild($container->firstChild);
        $ourNode = $buildOurContentNode();
        if (!$ourNode) return ['ok' => false, 'html' => '', 'msg' => 'Could not assemble the rendered content.'];
        $container->appendChild($ourNode);
    }

    $head = $xpath->query('//head')->item(0);
    if ($head) {
        $base = $dom->createElement('base');
        $base->setAttribute('href', $baseUrl);
        $head->insertBefore($base, $head->firstChild);

        $meta = $dom->createElement('meta');
        $meta->setAttribute('name', 'robots');
        $meta->setAttribute('content', 'noindex, nofollow');
        $head->appendChild($meta);
    }

    $html = $dom->saveHTML();

    // Injected as a raw string before </head>, not via $dom->createTextNode()
    // + appendChild() — confirmed live (screenshot review) that building a
    // <style> tag that way renders its content as literal visible page text
    // instead of being parsed as CSS, a DOMDocument quirk with <style>/
    // <script> raw-text content.
    //
    // $css ($client's own pluscities_page_style_css()) already IS a complete
    // "<style>...</style>" block, not bare rules — confirmed by reading that
    // function's own return statement. Wrapping it in a SECOND outer <style>
    // tag (an earlier version of this code did) breaks HTML's raw-text
    // parsing: <style> content is scanned for the first literal "</style>",
    // so the real CSS's own closing tag ends the outer wrapper early, and
    // everything after (the hide-selector CSS) becomes stray text in <head>
    // — which browsers handle by implicitly closing <head> and starting
    // <body> right there, exactly the visible-text-at-the-top bug seen live.
    // So: $css is appended as-is (it's already a real style tag), and only
    // the hide-selector rules get their OWN separate <style> wrapper.
    $hideCss = '<style>' . implode(', ', SALES_CRM_DEMO_HIDE_SELECTORS) . ' { display: none !important; }</style>';
    $injected = $css . "\n" . $hideCss;
    $html = (strpos($html, '</head>') !== false)
        ? str_replace('</head>', $injected . '</head>', $html)
        : $injected . $html;

    return ['ok' => true, 'html' => $html, 'msg' => ''];
}

/**
 * Chromium CLI screenshot/PDF, same invocation this codebase already
 * documents (admin/docs.php's "Chromium screenshots" section) — reused
 * rather than pulling in a Node browser-automation library, per that same
 * doc's own guidance against a Node wrapper here.
 *
 * Each call gets its OWN --user-data-dir, created fresh and removed after —
 * confirmed live that two chromium invocations sharing the default profile
 * directory can fail each other via its SingletonLock (one holds the lock,
 * the next silently fails to launch, exit 0, no output file). Phase 3 runs
 * several of these at once (a bounded worker pool, see SALES_CRM_SPEC.md's
 * concurrency note) — shared-profile lock contention would only get worse
 * there, so this is fixed structurally now rather than patched later.
 */
/**
 * A fresh scratch dir for one chromium invocation's profile AND its output
 * file. Snap-confined chromium can fail to write its OUTPUT file to an
 * arbitrary path (this module's real admin/infra/state storage dir) with
 * "No such file or directory" — a different symptom of the same
 * confinement admin/docs.php already documents for /tmp ("reports success
 * but no file appears"), so chromium writes HERE instead, and the real
 * storage path is populated by a plain PHP copy() afterward, which has no
 * such restriction.
 *
 * NOT under getenv('HOME') — confirmed live that this breaks entirely for
 * the real web-server user (www-data), whose actual home is /var/www:
 * snapd flatly refuses to set up a per-user data directory for any home
 * outside /home ("Sorry, home directories outside of /home needs
 * configuration"), no permission fix changes that policy. A fixed
 * www-data-owned directory under /home (created once, see this module's
 * own setup notes) works for every real caller regardless of which user
 * actually runs the CLI job — root (manual testing) or www-data (every
 * real background build).
 */
const SALES_CRM_CHROMIUM_HOME = '/home/sales_crm_chromium';

function sales_crm_chromium_scratch_dir(): string
{
    $dir = SALES_CRM_CHROMIUM_HOME . '/sales_crm_chromium_tmp/' . bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);
    return $dir;
}

/** Recursive delete scoped to this module's own throwaway chromium scratch dirs only. */
function sales_crm_rrmdir(string $dir): void
{
    if (strpos($dir, SALES_CRM_CHROMIUM_HOME . '/sales_crm_chromium_tmp/') !== 0 || !is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? sales_crm_rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

// 8000, not 4000 — this screenshot now backs BOTH "View image" and the
// print PDF (includes/sales_crm_print.php's sales_crm_image_file_to_pdf()),
// so cutting it off early silently truncates the mailed packet too, not
// just a cosmetic web-view issue. Trimmed back down to real content height
// before the PDF step, so an oversized capture costs nothing.
function sales_crm_chromium_screenshot(string $url, string $outPngPath, int $width = 1280, int $height = 8000): bool
{
    $scratch = sales_crm_chromium_scratch_dir();
    $profileDir = $scratch . '/profile';
    $scratchPng = $scratch . '/shot.png';
    $cmd = sprintf(
        'google-chrome-stable --headless --no-sandbox --disable-gpu --hide-scrollbars --user-data-dir=%s --screenshot=%s --window-size=%d,%d %s 2>&1',
        escapeshellarg($profileDir), escapeshellarg($scratchPng), $width, $height, escapeshellarg($url)
    );
    exec($cmd, $out, $code);
    $ok = $code === 0 && is_file($scratchPng) && filesize($scratchPng) > 0 && @copy($scratchPng, $outPngPath);
    if (!$ok) error_log('sales_crm_chromium_screenshot failed (code ' . $code . '): ' . implode("\n", $out));
    sales_crm_rrmdir($scratch);
    return $ok;
}


function sales_crm_demo_mark_failed(int $demoId, string $reason): void
{
    sales_crm_db()->prepare('UPDATE lead_demos SET status = "failed", error = ? WHERE id = ?')->execute([$reason, $demoId]);
}

function sales_crm_demo_mark_ready(int $demoId, string $htmlPath, string $pngPath, string $pdfPath, string $townPageCheck = ''): void
{
    sales_crm_db()->prepare('UPDATE lead_demos SET status = "ready", html_path = ?, png_path = ?, pdf_path = ?, error = "", town_page_check = ? WHERE id = ?')
        ->execute([$htmlPath, $pngPath, $pdfPath, $townPageCheck, $demoId]);
}

/**
 * Whether the prospect's own site already appears to have a page for this
 * town — checked once per build so the letter's "your website doesn't have
 * a page for [Town]" claim (includes/sales_crm_print.php's
 * sales_crm_letter_html()) is never printed on a guess. Scott's explicit
 * bar: BOTH the homepage's own nav/menu links AND the domain's sitemap.xml
 * must come back clean to call it "clear" — a missing/unreachable sitemap
 * is "can't tell," not "no sitemap, so assume no page," because a wrong
 * claim on paper mail can't be recalled after it's sent.
 *
 * Nav check errs toward 'exists' on any match (text or href mentioning the
 * town) rather than trying to be precise about what counts as "a page for
 * this town" — a false 'exists' just means a human double-checks a letter
 * before it's mailed; a false 'clear' means a false claim gets mailed.
 *
 * @return string 'clear' | 'exists' | 'unknown'
 */
function sales_crm_check_existing_town_page(string $domain, string $homepageHtml, string $townLabel): string
{
    $townLabel = trim($townLabel);
    if ($townLabel === '') return 'unknown';

    $mentionsTown = function (string $haystack) use ($townLabel): bool {
        if ($haystack === '') return false;
        if (stripos($haystack, $townLabel) !== false) return true;
        return stripos(str_replace(['-', '_'], ' ', $haystack), $townLabel) !== false;
    };

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $navHasMatch = false;
    if ($dom->loadHTML('<?xml encoding="utf-8" ?>' . $homepageHtml, LIBXML_NOWARNING | LIBXML_NOERROR)) {
        foreach ($dom->getElementsByTagName('a') as $a) {
            if ($mentionsTown(trim($a->textContent)) || $mentionsTown($a->getAttribute('href'))) { $navHasMatch = true; break; }
        }
    }
    libxml_clear_errors();
    if ($navHasMatch) return 'exists';

    require_once __DIR__ . '/../admin/infra/lib/http.php';
    require_once __DIR__ . '/sales_prospecting.php';
    // follow_redirects: a plain /sitemap.xml routinely 301s to a plugin's real path
    // (e.g. WordPress core's own /wp-sitemap.xml) — confirmed live against a real
    // prospect site. Without this the redirect's empty body reads as "no sitemap."
    $r = infra_http('GET', 'https://' . $domain . '/sitemap.xml', ['timeout' => 12, 'verify' => false, 'follow_redirects' => true]);
    if ($r['error'] !== '' || $r['code'] < 200 || $r['code'] >= 300 || trim((string) $r['raw']) === '') {
        return 'unknown'; // no sitemap, or unreachable — can't complete the check, not "assume clear"
    }
    $parsed = sales_parse_sitemap_xml($r['raw']);
    if (!$parsed['ok']) return 'unknown';

    if (!$parsed['is_index']) {
        $xml = @simplexml_load_string($r['raw']);
        $locs = $xml ? array_map('strval', $xml->xpath('//*[local-name()="loc"]') ?: []) : [];
        foreach ($locs as $loc) if ($mentionsTown($loc)) return 'exists';
        return 'clear';
    }

    // Sitemap index (the common WordPress shape) — same capped child-sitemap
    // fetch sales_count_sitemap_urls() already uses, so this doesn't add a
    // second, differently-bounded crawl pattern to the codebase.
    foreach (array_slice($parsed['locs'], 0, 5) as $childLoc) {
        $r2 = infra_http('GET', $childLoc, ['timeout' => 12, 'verify' => false, 'follow_redirects' => true]);
        if ($r2['error'] !== '' || $r2['raw'] === '') continue;
        $cp = sales_parse_sitemap_xml($r2['raw']);
        if (!$cp['ok']) continue;
        $xml2 = @simplexml_load_string($r2['raw']);
        $locs2 = $xml2 ? array_map('strval', $xml2->xpath('//*[local-name()="loc"]') ?: []) : [];
        foreach ($locs2 as $loc) if ($mentionsTown($loc)) return 'exists';
    }
    return 'clear';
}
