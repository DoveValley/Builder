<?php
/**
 * Static site build core.
 *
 * Extracted verbatim from admin/generate_static.php so the same build can be
 * driven two ways:
 *   - the admin SSE endpoint (session-bound, browser EventSource), and
 *   - the multisite CLI worker (config paths from MULTISITE_SITE_BASE, output
 *     redirected to a temp dir).
 *
 * The endpoint is now a thin shell that resolves paths + deploy values and calls
 * build_static_site(). Progress is emitted through includes/progress.php, so the
 * destination (SSE vs JSON-lines) is the caller's choice, not this file's.
 *
 * Paths come from the config.php constants (DATA_FILE, UPLOAD_DIR, PAGES_DIR, …),
 * which in worker mode are rooted at the ephemeral site dir — so this code is
 * identical whether it renders a real site or a cloned one.
 */

if (!function_exists('gen_write')) {
    function gen_write(string $filePath, string $html): bool {
        $dir = dirname($filePath);
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        // Rewrite multi-site upload URLs to flat /uploads/ so the static output
        // doesn't expose the internal sites/{id}/ path structure. Matched by pattern,
        // not against this request's own UPLOAD_URL — a photo field can have
        // sites/{id}/uploads/... baked into it from being saved during an admin-session
        // request (UPLOAD_URL = sites/{id}/uploads/), while THIS build runs in worker mode
        // with UPLOAD_URL = uploads/ (e.g. MULTISITE_SITE_BASE pointed straight at the real
        // site dir instead of a clone) — in that case the two never matched, so the baked-in
        // path reached production unrewritten (found live on granitepmacademy.com, all
        // images 404ing at /sites/granitepmacademy/uploads/... instead of /uploads/...).
        $html = preg_replace('#/sites/[a-z0-9][a-z0-9-]*/uploads/#', '/uploads/', $html);
        // Normalize internal links to the trailing-slash form the static host serves
        // (…/about/index.html). Without this every internal href hits a DirectorySlash
        // 301 (/about → /about/). HTML only — sitemap.xml/robots.txt/.htaccess are also
        // written through here and must not be rewritten. Idempotent: re-running is a no-op.
        if (str_ends_with($filePath, '.html')) {
            $html = preg_replace_callback('/href="(\/[^"]*)"/', function ($m) {
                $url = $m[1];
                if (isset($url[1]) && $url[1] === '/') return $m[0];          // //host — protocol-relative
                $cut  = strcspn($url, '?#');                                  // slash goes on the path, before ?/#
                $path = substr($url, 0, $cut);
                $rest = substr($url, $cut);
                if ($path === '/' || substr($path, -1) === '/') return $m[0]; // root or already slashed
                $seg = substr($path, strrpos($path, '/') + 1);
                if (strpos($seg, '.') !== false) return $m[0];               // real file (has extension)
                return 'href="' . $path . '/' . $rest . '"';
            }, $html);
        }
        return file_put_contents($filePath, $html) !== false;
    }
}

if (!function_exists('gen_reset_shortcode_globals')) {
    function gen_reset_shortcode_globals(): void {
        $GLOBALS['_csm_w1_data'] = [];
        $GLOBALS['_csm_w2_data'] = [];
    }
}

if (!function_exists('gen_clear_dir')) {
    /**
     * Delete everything under $dir (but not $dir itself). gen_copy_dir() only
     * ever adds/overwrites — it never removes a destination file whose source
     * was renamed or deleted, so output/{site}/assets and uploads/ silently
     * accumulated every stale file from every past build forever (this is how
     * long-removed logos and pre-rename image filenames ended up back on a live
     * deploy months after they'd been cleaned up in the actual site data).
     * Called right before each copy so a build is always a true clean snapshot
     * of current source, never "whatever was already there plus today's files".
     */
    function gen_clear_dir(string $dir): void {
        if (!is_dir($dir)) return;
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
    }
}

if (!function_exists('gen_copy_dir')) {
    /**
     * @param string[] $skipDirNames Directory basenames to exclude anywhere in the
     *   tree (and everything under them) — e.g. ['admin', 'src'] for the assets/
     *   copy, so admin-only tool bundles and their pre-build source never ship to
     *   a client site. Not a per-file list: any current or future admin-only
     *   bundle just needs to live under one of these folder names to be excluded,
     *   with no code change required here.
     */
    function gen_copy_dir(string $src, string $dst, array $skipDirNames = []): array {
        $copied = 0; $failed = 0;
        if (!is_dir($src)) return [$copied, $failed];
        if (!is_dir($dst)) mkdir($dst, 0755, true);
        $dirIterator = new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS);
        if ($skipDirNames) {
            $dirIterator = new RecursiveCallbackFilterIterator($dirIterator, function ($current) use ($skipDirNames) {
                return !($current->isDir() && in_array($current->getFilename(), $skipDirNames, true));
            });
        }
        $items = new RecursiveIteratorIterator($dirIterator, RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            $rel  = substr($item->getPathname(), strlen($src));
            $dest = $dst . $rel;
            if ($item->isDir()) {
                if (!is_dir($dest)) mkdir($dest, 0755, true);
            } elseif (copy($item->getPathname(), $dest)) {
                $copied++;
            } else {
                $failed++;
            }
        }
        return [$copied, $failed];
    }
}

if (!function_exists('gen_copy_referenced_uploads')) {
    /**
     * Copy only the files under $src that this build's own HTML actually references,
     * instead of the whole directory.
     *
     * $src (UPLOAD_DIR) is a clone of the MASTER's shared uploads/ folder, which
     * accumulates every photo ever generated across every build of every domain on
     * this master — nothing ever prunes it. A blind gen_copy_dir() of the whole thing
     * shipped hundreds of irrelevant files (other domains' cached photos, even the
     * master's own demo logo) to every single live domain. Measured live 2026-10-23:
     * wrenappliancerepair.com's uploads/ held 751 files — a near-exact copy of the
     * master's then-748-file uploads/ folder — for a site whose own ~115 pages need a
     * small fraction of that. A sibling built earlier, before the shared folder had
     * grown as large, only carried 161.
     *
     * Scans every .html file already written under $outputHtmlDir for the literal
     * substring "uploads/" rather than parsing tags — robust to wherever a reference
     * appears (img/picture/srcset, OG/schema meta, inline style backgrounds) without
     * needing a separate code path for each. Must run AFTER all pages are written and
     * BEFORE sitemap.xml/robots.txt (neither references uploads/, so the ordering
     * doesn't miss anything) — see call site.
     */
    function gen_copy_referenced_uploads(string $src, string $dst, string $outputHtmlDir): array {
        $copied = 0; $failed = 0;
        if (!is_dir($dst)) mkdir($dst, 0755, true);
        if (!is_dir($src)) return [$copied, $failed];

        $referenced = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outputHtmlDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'html') continue;
            $html = (string) @file_get_contents($f->getPathname());
            if (preg_match_all('~uploads/[^"\'\s)>?#]+~', $html, $m)) {
                foreach ($m[0] as $ref) $referenced[substr($ref, strlen('uploads/'))] = true;
            }
        }

        foreach (array_keys($referenced) as $rel) {
            if (strpos($rel, '..') !== false) continue; // defensive — should never appear in our own generated output
            $srcFile = rtrim($src, '/') . '/' . $rel;
            $dstFile = rtrim($dst, '/') . '/' . $rel;
            if (!is_file($srcFile)) { $failed++; continue; }
            $dstDir = dirname($dstFile);
            if (!is_dir($dstDir)) mkdir($dstDir, 0755, true);
            if (copy($srcFile, $dstFile)) $copied++; else $failed++;
        }
        return [$copied, $failed];
    }
}

if (!function_exists('contact_mail_static_php')) {
    /**
     * Source for the small, dependency-free contact-form handler dropped into every
     * static build (as contact_mail.php, alongside index.html) — deliberately NOT a
     * copy of contact_send.php, which needs config.php/functions.php/load_data() and
     * has nothing to run on a plain static export.
     *
     * $toEmail is baked directly into the file's own source, never accepted from the
     * POST — a handler that took its destination from form input would let anyone use
     * the box to relay mail to an arbitrary address. No CSRF token either: unlike a
     * PHP-rendered page, a static HTML page is written once at build time, so there is
     * no per-visit request to seed a fresh token into a session — the honeypot field is
     * the same defense the old Web3Forms path already relied on for static builds.
     */
    function contact_mail_static_php(string $toEmail, bool $requireTcpa = false): string {
        $toLiteral   = var_export($toEmail, true);
        $tcpaLiteral = var_export($requireTcpa, true);
        return <<<PHP
<?php
// Auto-generated per-domain contact handler. Self-contained on purpose — a static
// build ships no config.php/includes/, so this cannot depend on either.
session_start();
\$to          = {$toLiteral};
\$requireTcpa = {$tcpaLiteral};

if (\$_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /'); exit; }

// Where to bounce back to: this file is the same on every page of the site (one
// contact_mail.php per domain, not per page), so it has no build-time knowledge of
// which page the visitor was actually on — the Referer header is the only thing
// that knows that at request time. Falls back to the homepage if absent/off-site.
\$referer    = \$_SERVER['HTTP_REFERER'] ?? '';
\$refHost    = parse_url(\$referer, PHP_URL_HOST) ?: '';
\$returnPath = (\$refHost !== '' && \$refHost === (\$_SERVER['HTTP_HOST'] ?? '')) ? (parse_url(\$referer, PHP_URL_PATH) ?: '/') : '/';
function cf_redirect(string \$path, string \$msg): void { header('Location: ' . \$path . '?cf_msg=' . \$msg); exit; }

// Honeypot — bots fill this, humans don't.
if ((\$_POST['botcheck'] ?? '') !== '') cf_redirect(\$returnPath, 'success');

// Rate limit: 5 submissions per IP per hour.
\$ipKey = 'cf_rate_' . md5(\$_SERVER['REMOTE_ADDR'] ?? '');
\$rate  = \$_SESSION[\$ipKey] ?? ['count' => 0, 'start' => time()];
if (time() - \$rate['start'] > 3600) \$rate = ['count' => 0, 'start' => time()];
if (\$rate['count'] >= 5) cf_redirect(\$returnPath, 'limit');
\$rate['count']++; \$_SESSION[\$ipKey] = \$rate;

\$name    = trim(\$_POST['cf_name']    ?? '');
\$email   = trim(\$_POST['cf_email']   ?? '');
\$phone   = trim(\$_POST['cf_phone']   ?? '');
\$message = trim(\$_POST['cf_message'] ?? '');
if (\$name === '' || \$email === '' || \$message === '' || !filter_var(\$email, FILTER_VALIDATE_EMAIL)) {
    cf_redirect(\$returnPath, 'error');
}
if (\$requireTcpa && (\$_POST['cf_tcpa'] ?? '') !== '1') {
    cf_redirect(\$returnPath, 'error');
}
\$name    = substr(strip_tags(\$name),    0, 200);
\$email   = substr(strip_tags(\$email),   0, 200);
\$phone   = substr(strip_tags(\$phone),   0, 50);
\$message = substr(strip_tags(\$message), 0, 5000);

\$safeName  = str_replace(["\\r", "\\n"], '', \$name);
\$safeEmail = str_replace(["\\r", "\\n"], '', \$email);
\$subject   = 'New inquiry from ' . \$safeName;
\$tcpaNote  = \$requireTcpa ? ('TCPA Consent: yes (recorded ' . date('c') . ")\\n") : '';
\$body      = "Name: \$name\\nEmail: \$email\\n" . (\$phone !== '' ? "Phone: \$phone\\n" : '') . \$tcpaNote . "\\nMessage:\\n\$message\\n";
\$host      = preg_replace('/[^a-z0-9.\\\\-]/i', '', \$_SERVER['HTTP_HOST'] ?? 'localhost');
\$headers   = implode("\\r\\n", ['From: noreply@' . \$host, 'Reply-To: ' . \$safeEmail, 'Content-Type: text/plain; charset=UTF-8']);

if (!@mail(\$to, \$subject, \$body, \$headers)) cf_redirect(\$returnPath, 'error');
cf_redirect(\$returnPath, 'success');
PHP;
    }
}

/**
 * Render the whole site to static HTML under $outputBase.
 *
 * @param string $outputBase      Absolute output dir (must end in '/').
 * @param string $canonicalDomain e.g. "https://example.com" (no trailing slash); '' skips sitemap.
 * @param string $web3formsKey    Contact-form key baked into the static build ('' = none).
 * @return array Summary: pages, assets, uploads, urls.
 */
function build_static_site(string $outputBase, string $canonicalDomain = '', string $web3formsKey = ''): array {
    // The render helpers (resolve_shortcodes(), resolve_color()) read `global $data`.
    // In the original top-level endpoint $data was a global; here it must be declared
    // global so every `$data = ...` assignment below feeds those helpers, exactly as
    // before. This is the single behavioral link between this function and the
    // shortcode/theme layer — without it {business}/{phone}/… resolve empty and the
    // theme falls back to defaults.
    global $data;

    /*
     * $slug needs the exact same treatment, and never got it.
     *
     * Several plugins resolve "which page am I on" by reading `global $slug` —
     * services_links' brand="self"/appliance_type="self", and (per the warning in
     * plugins/services_links/plugin.php) error-codes, mold-materials, pest-season,
     * mold-testing and water-drying. In the original top-level endpoint $slug WAS a
     * global and they worked. Here every `$slug = …` below was function-local, so
     * $GLOBALS['slug'] stayed unset and every one of those reads saw ''.
     *
     * For services_links that failed OPEN, not closed: an unresolved "self" became an
     * empty filter, so a grid meant to list one brand's pages listed the ENTIRE
     * catalogue. Measured live before this fix — "More Repairs for This Brand" on
     * wrenappliancerepair.com's Whirlpool fridge leaf emitted 99 links instead of 9,
     * and the same on brand hubs and type hubs. That, not the nav, is the real reason
     * every page linked to every page.
     *
     * site-template.php is require'd from inside this function, so breadcrumbs and
     * canonicals always saw the local and were unaffected — which is why this stayed
     * invisible.
     */
    global $slug;

    if (!defined('STATIC_BUILD')) define('STATIC_BUILD', true);
    $GLOBALS['_static_web3forms_key'] = $web3formsKey;

    if (!is_dir($outputBase)) {
        mkdir($outputBase, 0755, true);
    }

    // Shared render variables — set before each require of site-template.php
    $assetPathPrefix = '/';
    $homeUrl         = '/';
    $slug            = '';
    $_SERVER['REQUEST_URI'] = '/';

    $siteUrls = []; // Collected for sitemap

    // Load site data once — reused for every page render; city pages merge city_vars per-iteration.
    $siteData = load_data();

    // Contact form recipient for a STATIC build (no PHP runtime, so contact_send.php's
    // config.php/load_data() dependency tree can't run on the deployed domain — see
    // contact_mail_static_php() below). Same recipient-resolution rule as
    // contact_send.php: the site's own configured email first, CONTACT_EMAIL fallback,
    // so a multisite domain's form always reaches ITS OWN inbox, never a shared one.
    $staticContactEmail = trim($siteData['site_vars']['email'] ?? '');
    if ($staticContactEmail === '' || !filter_var($staticContactEmail, FILTER_VALIDATE_EMAIL)) {
        $staticContactEmail = (defined('CONTACT_EMAIL') && CONTACT_EMAIL !== '') ? CONTACT_EMAIL : '';
    }
    $GLOBALS['_static_contact_email'] = $staticContactEmail;
    $staticRequireTcpa = !empty($siteData['site_vars']['tcpa_consent'] ?? null);

    // ── Pre-count total steps for progress tracking ───────────────────────────────
    $_prePages = array_filter($siteData['pages'] ?? [], fn($p) => ($p['slug'] ?? '') !== '' && preg_match('/^[a-z0-9][a-z0-9-]*$/', $p['slug'] ?? ''));
    $_preCityCount = 0;
    if (file_exists(PAGE_INDEX_FILE)) {
        foreach (json_decode(file_get_contents(PAGE_INDEX_FILE), true) ?: [] as $cs => $fn) {
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', (string)$cs) && file_exists(PAGES_DIR . $fn)) $_preCityCount++;
        }
    }
    $_prePosts    = array_values(array_filter($siteData['posts'] ?? [], fn($p) => ($p['status'] ?? 'draft') === 'published'));
    $_prePerPage  = max(1, (int)($siteData['blog_settings']['posts_per_page'] ?? 9));
    $_preBlogList = empty($_prePosts) ? 0 : max(1, (int)ceil(count($_prePosts) / $_prePerPage));
    // Steps: 1 homepage + landing pages + city pages + blog listing pages + blog posts + 1 404 + 3 (assets, uploads, metadata)
    $_preTotal = 1 + count($_prePages) + $_preCityCount + $_preBlogList + count($_prePosts) + 1 + 3;
    $_preDone  = 0;
    progress_tick(0, $_preTotal);

    // ── 1. Homepage ───────────────────────────────────────────────────────────────
    progress_log('Generating homepage…');
    gen_reset_shortcode_globals();
    $data = $siteData;
    $contentBlocks  = $data['content_blocks'];
    $seo            = $data['seo'];
    $pageTitle      = !empty($data['seo']['seo_title']) ? $data['seo']['seo_title'] : site_default_title($data);
    $assetPathPrefix = '/';
    $homeUrl         = '/';
    $slug            = '';

    ob_start();
    unset($bcItems, $bcSchemaItems);   // reset per-page (static build renders all pages in one process)
    require BASE_DIR . '/includes/site-template.php';
    $html = ob_get_clean();
    gen_write($outputBase . 'index.html', $html);
    $siteUrls[] = ['loc' => '/', 'priority' => '1.0'];
    progress_tick(++$_preDone, $_preTotal);

    // ── 2. Landing pages ──────────────────────────────────────────────────────────
    $pages = $siteData['pages'] ?? [];
    $pageCount = 0;
    $writtenSlugs = []; // track every slug written — used to prune stale dirs

    foreach ($pages as $pageId => $page) {
        $pageSlug = $page['slug'] ?? '';
        if ($pageSlug === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $pageSlug)) continue;

        gen_reset_shortcode_globals();
        $data = $siteData;
        $contentBlocks   = $page['content_blocks'] ?? [];
        $seo             = $page['seo'] ?? [];
        // Prefer the SEO title for the <title> tag (matches homepage + blog); fall back to page title.
        $pageTitle       = !empty($seo['seo_title']) ? $seo['seo_title'] : (($page['title'] ?? '') !== '' ? $page['title'] : site_default_title($data));
        $assetPathPrefix = '/';
        $homeUrl         = '/';
        $slug            = $pageSlug;
        $_SERVER['REQUEST_URI'] = '/' . $pageSlug;

        ob_start();
        unset($bcItems, $bcSchemaItems);   // reset per-page (static build renders all pages in one process)
        require BASE_DIR . '/includes/site-template.php';
        $html = ob_get_clean();

        gen_write($outputBase . $pageSlug . '/index.html', $html);
        // This page's OWN last-edit date, not the site-wide one — see the sitemap
        // section below for why a single date across every URL is worth avoiding.
        $siteUrls[] = ['loc' => '/' . $pageSlug . '/', 'priority' => '0.8',
                       'lastmod' => (string) ($page['last_modified'] ?? '')];
        $writtenSlugs[$pageSlug] = true;
        $pageCount++;
        progress_tick(++$_preDone, $_preTotal);
    }
    progress_log("Landing pages: {$pageCount} generated.");

    // ── 3. City pages ─────────────────────────────────────────────────────────────
    $cityCount = 0;
    if (file_exists(PAGE_INDEX_FILE)) {
        $pageIndex = json_decode(file_get_contents(PAGE_INDEX_FILE), true) ?: [];
        foreach ($pageIndex as $citySlug => $filename) {
            if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', (string)$citySlug)) continue;
            $pageFile = PAGES_DIR . $filename;
            if (!file_exists($pageFile)) continue;

            $gen = json_decode(file_get_contents($pageFile), true);
            if (!is_array($gen)) continue;

            gen_reset_shortcode_globals();
            $data = $siteData;
            // Skip blank city_var strings so empty phone/website fields don't clobber site-level values.
            $cityVarsRaw = $gen['city_vars'] ?? [];
            $cityVars    = array_filter($cityVarsRaw, fn($v) => is_array($v) || ($v !== '' && $v !== null));
            $data['site_vars'] = array_merge($data['site_vars'] ?? [], $cityVars);
            $contentBlocks   = $gen['content_blocks'] ?? [];
            $seo             = $gen['seo'] ?? [];
            // Prefer the SEO title for the <title> tag (matches homepage + blog); fall back to page title.
            $pageTitle       = !empty($seo['seo_title']) ? $seo['seo_title'] : (($gen['title'] ?? '') !== '' ? $gen['title'] : site_default_title($data));
            $assetPathPrefix = '/';
            $homeUrl         = '/';
            $slug            = $citySlug;
            $_SERVER['REQUEST_URI'] = '/' . $citySlug;

            ob_start();
            unset($bcItems, $bcSchemaItems);   // reset per-page (static build renders all pages in one process)
            require BASE_DIR . '/includes/site-template.php';
            $html = ob_get_clean();

            gen_write($outputBase . $citySlug . '/index.html', $html);
            $siteUrls[] = ['loc' => '/' . $citySlug . '/', 'priority' => '0.7'];
            $writtenSlugs[$citySlug] = true;
            $cityCount++;
            progress_tick(++$_preDone, $_preTotal);
        }
    }
    progress_log("City pages: {$cityCount} generated.");

    // ── Prune stale slug directories ──────────────────────────────────────────────
    // Directories in output/ that aren't from this run are leftovers from deleted pages/cities.
    $reserved = ['blog', 'assets', 'uploads'];
    $pruned = 0;
    foreach (glob($outputBase . '*', GLOB_ONLYDIR) ?: [] as $dir) {
        $slug = basename($dir);
        if (in_array($slug, $reserved, true)) continue;
        if (!isset($writtenSlugs[$slug])) {
            // Recursively remove stale directory
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
            $pruned++;
        }
    }
    if ($pruned > 0) progress_log("Pruned {$pruned} stale page director" . ($pruned === 1 ? 'y' : 'ies') . ' from output.', 'warn');

    // ── 4. Blog pages ─────────────────────────────────────────────────────────────
    $posts = $siteData['posts'] ?? [];
    $blogSettings = $siteData['blog_settings'] ?? [];
    $perPage = max(1, (int)($blogSettings['posts_per_page'] ?? 9));
    $writtenBlogSlugs = []; // track every post slug written — used to prune stale blog/ dirs

    $allPosts = array_values(array_filter($posts, fn($p) => ($p['status'] ?? 'draft') === 'published'));
    usort($allPosts, fn($a, $b) => strcmp($b['published_at'] ?? '', $a['published_at'] ?? ''));

    // Blog listing (page 1)
    $postCount  = 0;
    $totalPages = 0;
    if (!empty($allPosts)) {
        $totalPages = max(1, (int)ceil(count($allPosts) / $perPage));

        for ($pageNum = 1; $pageNum <= $totalPages; $pageNum++) {
            gen_reset_shortcode_globals();
            $data = $siteData;
            $pagePosts = array_slice($allPosts, ($pageNum - 1) * $perPage, $perPage);
            $cardPosts = [];
            foreach ($pagePosts as $p) {
                $cardPosts[] = [
                    'slug'               => $p['slug'] ?? '',
                    'title'              => $p['title'] ?? '',
                    'excerpt'            => $p['excerpt'] ?? '',
                    'featured_image'     => $p['featured_image'] ?? '',
                    'featured_image_alt' => $p['featured_image_alt'] ?? '',
                    'published_at'       => $p['published_at'] ?? '',
                    'tag'                => $p['tag'] ?? '',
                ];
            }
            $allTags = [];
            foreach ($allPosts as $p) {
                $t = trim($p['tag'] ?? '');
                if ($t !== '' && !in_array($t, $allTags, true)) $allTags[] = $t;
            }
            $listBlock = [
                'type'             => 'blog_list',
                'heading'          => $blogSettings['blog_heading'] ?? 'Blog',
                'intro'            => $blogSettings['blog_intro'] ?? '',
                'posts'            => $cardPosts,
                'active_tag'       => '',
                'active_tag_label' => '',
                'all_tags'         => $allTags,
                'pagination'       => ['current' => $pageNum, 'total' => $totalPages, 'base_url' => '/blog'],
            ];
            $contentBlocks   = [$listBlock];
            // Same fallback as blog.php's live-request path (includes/blocks.php has no shared
            // helper either duplicates this independently) -- blog_intro has no generation step
            // anywhere that ever fills it in, so it's blank on every domain in every niche unless
            // an admin types one in by hand. This static-build copy was the one that actually
            // mattered for every real domain (all static builds) and was missed when blog.php's
            // copy was fixed first.
            $blogIntroStatic = trim((string) ($blogSettings['blog_intro'] ?? ''));
            // Schema is the shared blog_collectionpage_schema() (includes/schema.php), not a
            // separate copy — this exact spot already drifted once before on the blog_intro
            // fallback above (blog.php's copy got fixed first, this one — the one every real
            // statically-built domain actually uses — was missed). Not doing that twice.
            $seo             = ['meta_description' => $blogIntroStatic !== '' ? $blogIntroStatic
                : trim(($blogSettings['blog_heading'] ?? 'Blog') . ' from {business} — practical tips and local guidance.'),
                'canonical_url' => '{website}/blog/',
                'schema' => blog_collectionpage_schema($cardPosts, $blogSettings['blog_heading'] ?? 'Blog', '', '')];
            $pageTitle       = $blogSettings['blog_heading'] ?? 'Blog';
            $assetPathPrefix = '/';
            $homeUrl         = '/';
            $slug            = 'blog';
            $_SERVER['REQUEST_URI'] = '/blog';

            ob_start();
            unset($bcItems, $bcSchemaItems);   // reset per-page (static build renders all pages in one process)
            require BASE_DIR . '/includes/site-template.php';
            $html = ob_get_clean();

            if ($pageNum === 1) {
                gen_write($outputBase . 'blog/index.html', $html);
                // The blog index is only as new as its newest post. $allPosts is already
                // sorted newest-first a few lines above, so [0] is that post.
                $siteUrls[] = ['loc' => '/blog/', 'priority' => '0.6',
                               'lastmod' => (string) ($allPosts[0]['updated_at'] ?? $allPosts[0]['published_at'] ?? '')];
            } else {
                gen_write($outputBase . 'blog/page/' . $pageNum . '/index.html', $html);
            }
            progress_tick(++$_preDone, $_preTotal);
        }

        // Individual blog posts
        $postCount = 0;
        foreach ($allPosts as $post) {
            $postSlug = $post['slug'] ?? '';
            if ($postSlug === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $postSlug)) continue;

            gen_reset_shortcode_globals();
            $data = $siteData;

            $metaBlock = [
                'type'               => 'post_meta',
                'title'              => $post['title'] ?? '',
                'author'             => $post['author'] ?? '',
                'published_at'       => $post['published_at'] ?? '',
                // Not rendered by the post_meta block — carried so the BlogPosting
                // projection can read dateModified/description off the same block the
                // visible byline comes from (see blogposting_from_blocks).
                'updated_at'         => $post['updated_at'] ?? '',
                'excerpt'            => $post['excerpt'] ?? '',
                'tag'                => $post['tag'] ?? '',
                'featured_image'     => $post['featured_image'] ?? '',
                'featured_image_alt' => $post['featured_image_alt'] ?? '',
            ];
            $contentBlocks   = array_merge([$metaBlock], $post['content_blocks'] ?? []);
            $seo             = $post['seo'] ?? [];
            if (empty($seo['bc_mid_label'])) {
                $seo['bc_mid_label'] = 'Blog';
                $seo['bc_mid_url']   = '/blog';
            }
            $pageTitle       = !empty($seo['seo_title']) ? $seo['seo_title'] : (($post['title'] ?? '') !== '' ? $post['title'] : site_default_title($data));
            if (empty($seo['canonical_url'])) {
                $seo['canonical_url'] = '{website}/blog/' . $postSlug . '/';
            }
            $assetPathPrefix = '/';
            $homeUrl         = '/';
            $slug            = 'blog/' . $postSlug;
            $_SERVER['REQUEST_URI'] = '/blog/' . $postSlug;

            ob_start();
            unset($bcItems, $bcSchemaItems);   // reset per-page (static build renders all pages in one process)
            require BASE_DIR . '/includes/site-template.php';
            $html = ob_get_clean();

            gen_write($outputBase . 'blog/' . $postSlug . '/index.html', $html);
            // The post's own date — these are deliberately spread across months by
            // generate.py's _blog_post_backdate_days(), and the sitemap claiming they
            // all changed on build day directly contradicted the date on the post.
            $siteUrls[] = ['loc' => '/blog/' . $postSlug . '/', 'priority' => '0.6',
                           'lastmod' => (string) ($post['updated_at'] ?? $post['published_at'] ?? '')];
            $writtenBlogSlugs[$postSlug] = true;
            $postCount++;
            progress_tick(++$_preDone, $_preTotal);
        }
        progress_log("Blog: listing ({$totalPages} page" . ($totalPages > 1 ? 's' : '') . ") + {$postCount} post" . ($postCount !== 1 ? 's' : '') . " generated.");
    } else {
        progress_log('Blog: no published posts, skipping.');
    }

    // ── Prune stale blog/ directories ─────────────────────────────────────────────
    // Mirrors the stale-slug prune above, scoped to blog/: nothing else ever cleans up
    // a deleted/unpublished/renamed post's old directory or leftover pagination pages
    // from a shrunk post count or a raised posts-per-page — both stay live indefinitely.
    $blogBase = $outputBase . 'blog/';
    if (is_dir($blogBase)) {
        $blogPruned = 0;
        foreach (glob($blogBase . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if ($name === 'page') continue; // handled separately below
            if (!isset($writtenBlogSlugs[$name])) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($files as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
                $blogPruned++;
            }
        }
        $pageBase = $blogBase . 'page/';
        if (is_dir($pageBase)) {
            foreach (glob($pageBase . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                $n = (int)basename($dir);
                if ($n < 2 || $n > $totalPages) {
                    $files = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($files as $f) {
                        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                    }
                    rmdir($dir);
                    $blogPruned++;
                }
            }
        }
        if ($blogPruned > 0) progress_log("Pruned {$blogPruned} stale blog director" . ($blogPruned === 1 ? 'y' : 'ies') . ' from output.', 'warn');
    }

    // ── 5. 404 page ───────────────────────────────────────────────────────────────
    gen_reset_shortcode_globals();
    $data = $siteData;
    $contentBlocks = [[
        'type'           => 'text',
        'heading_level'  => 'h1',
        'text'           => "Page not found.\n\nSorry, the page you're looking for doesn't exist. Use the menu above to find what you're looking for.",
        'photo'          => '',
        'photo_ratio'    => 'landscape',
        'photo_position' => 'center',
        'photo_alt'      => '',
    ]];
    $seo             = ['robots_noindex' => true];
    $pageTitle       = 'Page Not Found';
    $assetPathPrefix = '/';
    $homeUrl         = '/';
    $slug            = '';
    $_SERVER['REQUEST_URI'] = '/404';

    ob_start();
    unset($bcItems, $bcSchemaItems);   // reset per-page (static build renders all pages in one process)
    require BASE_DIR . '/includes/site-template.php';
    $html = ob_get_clean();
    gen_write($outputBase . '404.html', $html);
    progress_tick(++$_preDone, $_preTotal);

    // ── 6. Copy assets ────────────────────────────────────────────────────────────
    // Clear the destination first — gen_copy_dir() only adds/overwrites, so without
    // this a file removed or renamed from the real source would linger in every
    // build forever (see gen_clear_dir()'s docblock).
    progress_log('Copying assets…');
    gen_clear_dir($outputBase . 'assets');
    [$assetCount, $assetFailed] = gen_copy_dir(BASE_DIR . '/assets', $outputBase . 'assets', ['admin', 'src']);
    progress_log("Assets: {$assetCount} files copied." . ($assetFailed ? " ({$assetFailed} failed)" : ''), $assetFailed ? 'warn' : 'log');

    // ── 7. Copy uploads — scoped to what this build's own HTML references ─────────
    // (not a blind copy of the whole shared uploads/ folder — see
    // gen_copy_referenced_uploads()'s docblock for why that shipped hundreds of
    // irrelevant files to every live domain). Must run after every page in
    // $outputBase has been written, which by this point in the function they have.
    progress_log('Copying uploads…');
    gen_clear_dir($outputBase . 'uploads/');
    [$uploadCount, $uploadFailed] = gen_copy_referenced_uploads(UPLOAD_DIR, $outputBase . 'uploads/', $outputBase);
    progress_log("Uploads: {$uploadCount} referenced file(s) copied." . ($uploadFailed ? " ({$uploadFailed} referenced but missing)" : ''), $uploadFailed ? 'warn' : 'log');
    progress_tick(++$_preDone, $_preTotal);

    // ── 7b. favicon.ico ───────────────────────────────────────────────────────────
    // Browsers/crawlers probe this exact path regardless of what the page's own
    // <link rel="icon"> points to. This is a static host — there is no PHP route to
    // catch it and redirect, so the only fix is a real file at the output root.
    $faviconRel = trim((string) ($siteData['header']['favicon'] ?? ''));
    if ($faviconRel !== '') {
        $faviconSrc = $outputBase . 'uploads/' . basename($faviconRel);
        if (is_file($faviconSrc)) {
            copy($faviconSrc, $outputBase . 'favicon.ico');
            progress_log('Wrote favicon.ico from ' . basename($faviconRel) . '.');
        }
    }

    // ── 8. sitemap.xml ────────────────────────────────────────────────────────────
    if ($canonicalDomain !== '') {
        // Deterministic lastmod: use the site's own last_modified if set — never the
        // build-day clock — so identical content yields an identical sitemap on every
        // rebuild (reproducible multisite runs). Omitted when unknown (lastmod is optional).
        //
        // PER URL where the URL has a date of its own (a page's last_modified, a post's
        // published/updated date), falling back to the site-wide one otherwise. One
        // identical date on every URL was both untrue and conspicuous: a 35-URL sitemap
        // swearing the homepage, every service page and every blog post all changed on
        // the same day, while the posts themselves display dates spread over months.
        $lastmod = trim((string)($siteData['last_modified'] ?? ''));
        $urlLastmod = static function (array $u) use ($lastmod): string {
            $own = trim((string) ($u['lastmod'] ?? ''));
            // Only a plain Y-m-d is accepted; anything else (blank, a full timestamp, a
            // hand-typed value) falls back rather than emitting an invalid <lastmod>.
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $own) ? $own : $lastmod;
        };
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($siteUrls as $u) {
            $thisLastmod = $urlLastmod($u);
            $xml .= "  <url>\n";
            $xml .= '    <loc>' . htmlspecialchars($canonicalDomain . $u['loc'], ENT_XML1) . "</loc>\n";
            if ($thisLastmod !== '') $xml .= "    <lastmod>" . htmlspecialchars($thisLastmod, ENT_XML1) . "</lastmod>\n";
            $xml .= '    <priority>' . $u['priority'] . "</priority>\n";
            $xml .= "  </url>\n";
        }
        $xml .= '</urlset>';
        gen_write($outputBase . 'sitemap.xml', $xml);
        progress_log('Generated: sitemap.xml (' . count($siteUrls) . ' URLs).');
    } else {
        progress_log('Skipping sitemap.xml — canonical domain not set.', 'warn');
    }

    // ── 9. robots.txt ─────────────────────────────────────────────────────────────
    $robotsTxt = "User-agent: *\nAllow: /\n";
    if ($canonicalDomain !== '') {
        $robotsTxt .= "\nSitemap: {$canonicalDomain}/sitemap.xml\n";
    }
    gen_write($outputBase . 'robots.txt', $robotsTxt);
    progress_log('Generated: robots.txt.');

    // ── 10. .htaccess ─────────────────────────────────────────────────────────────
    $htaccess = <<<'HTACCESS'
Options -Indexes
DirectoryIndex index.html
ErrorDocument 404 /404.html

<IfModule mod_dir.c>
    # Apache's own automatic directory-slash redirect is scheme-naive — it reflects
    # how THIS origin was reached, not the visitor. Under Cloudflare's "Flexible" SSL
    # mode that's always plain http (Cloudflare-to-origin is never encrypted in that
    # mode, even when the visitor used https), so it always emits a Location with
    # http://, no matter the visitor's real scheme. Paired with Cloudflare's "Always
    # Use HTTPS" edge setting, that's an infinite loop: this origin drops a bare
    # directory request to http+slash, Cloudflare's edge immediately upgrades it back
    # to https but strips the slash this origin just added, repeat forever. Disabled
    # here and replaced below with a rule that goes straight to the final https+slash
    # state in one hop, so scheme confusion from the Cloudflare hop can't matter.
    DirectorySlash Off
</IfModule>

<IfModule mod_rewrite.c>
    RewriteEngine On
__HOST_CANONICAL__
    # Bare directory request (no trailing slash) -> https + slash in one hop. See the
    # mod_dir block above for why this doesn't try to detect/preserve the incoming
    # scheme the way the next rule does — for this one case we just always want https
    # anyway, so there's no "genuinely http" branch worth taking.
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteCond %{REQUEST_URI} !/$
    RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1/ [L,R=301]

    # Redirect plain http to https. Checks X-Forwarded-Proto (not just %{HTTPS}) because
    # these boxes sit behind Cloudflare: in "Flexible" SSL mode Cloudflare always connects
    # to the origin over plain HTTP even when the visitor used HTTPS, so a bare "%{HTTPS}
    # off" check alone would redirect on every request and loop forever. Cloudflare sets
    # X-Forwarded-Proto to the VISITOR's real scheme regardless of that internal hop, so
    # checking both conditions together only fires for a genuinely plain-http request.
    RewriteCond %{HTTPS} off
    RewriteCond %{HTTP:X-Forwarded-Proto} !https
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
</IfModule>

<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresByType text/html "access plus 0 seconds"
    ExpiresByType text/css "access plus 1 year"
    ExpiresByType application/javascript "access plus 1 year"
    ExpiresByType image/webp "access plus 1 year"
    ExpiresByType image/jpeg "access plus 1 year"
    ExpiresByType image/png "access plus 1 year"
    ExpiresByType image/svg+xml "access plus 1 year"
    ExpiresByType image/gif "access plus 1 year"
</IfModule>

# Belt-and-suspenders for the ExpiresByType text/html rule above: mod_expires isn't
# guaranteed to be enabled on every box in the fleet, and an IfModule wrapper fails
# SILENTLY when it isn't — the directive just never applies, with nothing on screen
# saying so, and a rebuilt page can then sit in a visitor's browser cache indefinitely
# since nothing ever told it to revalidate. mod_headers is far more commonly enabled,
# so this reaches the same "never serve stale HTML from disk" outcome through a
# second, independent mechanism. Matches the explicit Cache-Control header
# site-template.php already sends for the live-PHP preview path — this is the same
# fix for the static-deployed-output path, which has no PHP response to attach a
# header to and only ever had .htaccess to rely on.
<IfModule mod_headers.c>
    <FilesMatch "\.html$">
        Header set Cache-Control "no-cache, must-revalidate"
    </FilesMatch>
</IfModule>

<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css application/javascript
</IfModule>
HTACCESS;

    // Append 301 redirects
    if (defined('REDIRECTS_FILE') && file_exists(REDIRECTS_FILE)) {
        $redirsRaw = json_decode(file_get_contents(REDIRECTS_FILE), true) ?: [];
        if (!empty($redirsRaw)) {
            $htaccess .= "\n\n# 301 Redirects\n";
            foreach ($redirsRaw as $r) {
                $from = preg_replace('/[^\x20-\x7E]/', '', $r['from'] ?? '');
                $to   = preg_replace('/[^\x20-\x7E]/', '', $r['to']   ?? '');
                if ($from === '' || $to === '') continue;
                $htaccess .= 'Redirect 301 ' . $from . ' ' . $to . "\n";
            }
            progress_log(count($redirsRaw) . ' redirect(s) added to .htaccess.');
        }
    }

    // ── Host canonicalisation ─────────────────────────────────────────────────────
    // Serving the same page on both www and non-www makes Google track two copies of
    // every URL. On granitepmacademy.com that turned 443 sitemap entries into 895 known
    // URLs: 111 were excluded as "Alternate page with proper canonical tag" (so the
    // canonical <link> WAS working — after Google had already spent the crawl fetching
    // them), while 307 pages sat in "Discovered - currently not indexed", never fetched
    // at all. A canonical tag is a hint applied after retrieval; only the server can
    // stop the duplicate being retrieved in the first place.
    //
    // Redirects to whatever host canonical_domain names rather than hardcoding a
    // www-stripping rule, because this generator runs for every site in the fleet and a
    // site whose canonical IS the www host would be broken by the blanket version.
    //
    // Omitted entirely when there is no canonical domain: an empty host would emit
    // `RewriteRule ^ https://%{REQUEST_URI}` and 301 every request into a broken URL.
    $canonHost = $canonicalDomain !== ''
        ? (string) parse_url($canonicalDomain, PHP_URL_HOST)
        : '';
    $hostRule = '';
    if ($canonHost !== '') {
        $hostRule =
            "    # Canonical host. Both www and non-www answering 200 means Google crawls\n"
            . "    # and tracks two copies of every URL, which starves the pages it has not\n"
            . "    # reached yet. Writes the final https+host URL in one hop rather than\n"
            . "    # handing off to the http->https rule below for a second redirect.\n"
            . "    RewriteCond %{HTTP_HOST} !^" . preg_quote($canonHost) . "$ [NC]\n"
            . "    RewriteCond %{HTTP_HOST} !^$\n"
            . "    RewriteRule ^ https://" . $canonHost . "%{REQUEST_URI} [L,R=301]\n";
    }
    $htaccess = str_replace("__HOST_CANONICAL__\n", $hostRule, $htaccess);

    gen_write($outputBase . '.htaccess', $htaccess);
    progress_log('Generated: .htaccess.');
    progress_tick(++$_preDone, $_preTotal);

    // ── 11. contact_mail.php ──────────────────────────────────────────────────────
    if ($staticContactEmail !== '') {
        file_put_contents($outputBase . 'contact_mail.php', contact_mail_static_php($staticContactEmail, $staticRequireTcpa));
        progress_log("Generated: contact_mail.php (to {$staticContactEmail}).");
    } else {
        progress_log('Skipping contact_mail.php — no contact email resolved for this site.', 'warn');
    }

    // ── Done ──────────────────────────────────────────────────────────────────────
    $total = 1 + $pageCount + $cityCount + $postCount + 1; // +1 home +1 404
    progress_log("Build complete — {$total} pages written to output/" . ACTIVE_SITE_ID . "/", 'done');

    return [
        'pages'   => $total,
        'assets'  => $assetCount,
        'uploads' => $uploadCount,
        'urls'    => count($siteUrls),
    ];
}
