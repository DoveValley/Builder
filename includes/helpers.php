<?php
/** "a, b , c" -> ['a','b','c'], blanks dropped. Shared by every admin save
 *  handler that takes a comma-separated text field (PlusCities' Niche
 *  Library, Business Info, etc.) — moved here 2026-11-26 after it was found
 *  defined only locally in admin/pluscities_niches_save.php, making it
 *  unavailable to a second file that needed the same parsing. */
function pluscities_split_csv_field(string $raw): array
{
    return array_values(array_filter(array_map('trim', explode(',', $raw)), fn($v) => $v !== ''));
}

/**
 * The admin textarea format for a compliance preset's phrase_replacements —
 * one rule per line, "banned phrase => replacement". Paired with
 * pluscities_format_phrase_replacements_field() below (the reverse), so the
 * Compliance Presets screen can show/edit this the same simple way
 * banned_phrases' comma list already works, instead of needing a JSON
 * textarea. Added 2026-12-28 alongside pluscities_apply_phrase_
 * replacements() (includes/pluscities_validator.php) specifically so this
 * stays visible and editable in the panel — not a file someone has to
 * remember exists.
 */
function pluscities_parse_phrase_replacements_field(string $raw): array
{
    $out = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '=>')) continue;
        [$phrase, $replacement] = array_map('trim', explode('=>', $line, 2));
        if ($phrase !== '' && $replacement !== '') $out[$phrase] = $replacement;
    }
    return $out;
}

function pluscities_format_phrase_replacements_field(array $replacements): string
{
    $lines = [];
    foreach ($replacements as $phrase => $replacement) $lines[] = "$phrase => $replacement";
    return implode("\n", $lines);
}

/**
 * Sanitize a user-supplied URL (button links, menu links, canonical URLs, etc.)
 * Only allows http(s), tel, mailto, in-page anchors, and relative/site-internal paths.
 * Blocks javascript:, data:, vbscript:, and other dangerous schemes.
 */
function sanitize_url(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    // Allow https/http, tel, mailto, absolute paths, anchors, and relative upload paths
    return preg_match('/^(https?:\/\/|tel:|mailto:|\/|#|uploads\/)/i', $raw) ? $raw : '';
}

/**
 * Strip executable content from an uploaded SVG before saving it. Returns false
 * if the file doesn't parse as valid XML (rejects rather than saving unverified).
 *
 * Removes: <script>, <use>, <image>, <foreignObject>, <animate>, <set>, <animateTransform>
 * Removes: on* handlers, href/xlink:href/src with javascript:/data:/vbscript:,
 *          style attributes containing url(javascript:), expression()
 * Does NOT use LIBXML_NOENT (avoids XXE via SYSTEM entity expansion).
 */
function sanitize_svg(string $svg): string|false {
    if (trim($svg) === '') return false;
    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $ok  = $doc->loadXML($svg, LIBXML_NONET);
    libxml_clear_errors();
    if (!$ok) return false;

    $xpath = new DOMXPath($doc);

    // Collect dangerous elements first to avoid modifying the tree while iterating
    $dangerousTags = ['script', 'use', 'image', 'foreignobject', 'animate',
                      'set', 'animatetransform', 'animatemotion', 'discard', 'handler'];
    $toRemove = [];
    foreach ($xpath->query('//*') as $node) {
        if (in_array(strtolower($node->localName ?? ''), $dangerousTags, true)) {
            $toRemove[] = $node;
        }
    }
    foreach ($toRemove as $node) {
        if ($node->parentNode) $node->parentNode->removeChild($node);
    }

    // Collect dangerous attributes before removing them
    $hrefAttrs   = ['href', 'xlink:href', 'src', 'action'];
    $dangerScheme = '/^\s*(javascript|data|vbscript)\s*:/i';
    $toRemoveAttrs = [];
    foreach ($xpath->query('//@*') as $attr) {
        $name  = strtolower($attr->nodeName);
        $value = trim($attr->nodeValue);
        $remove = false;
        if (str_starts_with($name, 'on')) {
            $remove = true;
        } elseif (in_array($name, $hrefAttrs, true)) {
            if (preg_match($dangerScheme, $value)) $remove = true;
        } elseif ($name === 'style') {
            if (preg_match('/url\s*\(\s*["\']?\s*(javascript|data|vbscript)\s*:/i', $value)) $remove = true;
            if (stripos($value, 'expression(') !== false) $remove = true;
        }
        if ($remove) $toRemoveAttrs[] = $attr;
    }
    foreach ($toRemoveAttrs as $attr) {
        $attr->ownerElement->removeAttribute($attr->nodeName);
    }

    return $doc->saveXML();
}

function slugify($text) {
    $text = strtolower((string) $text);
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

/**
 * Does a stored upload-path field (og_image, a block's photo field, etc.) actually point
 * at a real file? Stored values come in two shapes depending on how they were last
 * written — BASE_DIR-relative ("sites/{id}/uploads/media/x.webp", the single-site-data
 * format a domain's own admin edits use) or already-flattened ACTIVE_SITE_DIR-relative
 * ("uploads/media/x.webp", what a multisite build's cloned data uses after
 * ms_flatten_upload_paths()). Both resolve the same way: take everything from the
 * "uploads/" segment onward and check it against UPLOAD_DIR, which already points at the
 * right uploads/ folder for whichever mode (single site, active multisite site, or
 * worker/static-build) is currently running.
 */
function uploaded_file_exists(string $path): bool {
    if ($path === '') return false;
    $pos = strpos($path, 'uploads/');
    if ($pos === false) return false;
    return is_file(rtrim(UPLOAD_DIR, '/') . '/' . substr($path, $pos + strlen('uploads/')));
}

/**
 * Hard cap for a hero-type block's intro text (hero_subtext, hs_subtext, fs_subtext,
 * hg_body) — these render as the first thing in a narrow flex column whose box HEIGHT
 * depends entirely on how many lines the text wraps to. A long paragraph here is a real,
 * if narrow, CLS risk: a tiny width difference (anything from a rounding difference to a
 * scrollbar) can tip one word onto a new line and reflow the whole box. Found live on
 * gannmoldremediation.com — PSI's CLS report, traced through class_vocab's reverse lookup,
 * pointed at exactly this kind of field (a 601-character, 3-sentence paragraph where a
 * one-sentence tagline belonged); the same oversized pattern turned up on 3 of 4 niche
 * masters once checked, all shortened the same night. The matching textarea's `maxlength`
 * in includes/editor.php should catch this before a save ever reaches here — this is the
 * backstop for anything that bypasses the admin form (AI generation, a direct JSON edit).
 * Truncates at the last word boundary so it never cuts a word in half.
 */
function cap_hero_text(string $text, int $max = 300): string {
    if (mb_strlen($text) <= $max) return $text;
    $cut = mb_substr($text, 0, $max);
    $lastSpace = mb_strrpos($cut, ' ');
    return $lastSpace !== false ? mb_substr($cut, 0, $lastSpace) : $cut;
}

/**
 * Does a page with this slug actually exist for the CURRENT site/domain?
 *
 * The one place in the codebase that answers "will linking to this slug 404?" — reads
 * PAGE_INDEX_FILE, the authoritative per-domain build output (Page Pool means every
 * domain ships a different subset of pages, so no fixed list is ever safe to assume).
 * Extracted from plugins/services_links/plugin.php's inline check so a THIRD consumer
 * (plugins/related_links/plugin.php) doesn't duplicate it — same "one module, reused
 * everywhere" rule CLAUDE.md states for external API calls, applied to this internal one.
 * Missing/unreadable PAGE_INDEX_FILE (single-site mode, no page pool) → assume it exists,
 * matching services_links_resolve()'s own original fallback behavior.
 *
 * PAGE_INDEX_FILE only ever covers Page-Pool-variable LANDING pages, never CORE pages
 * (About Us, Contact Us, Privacy Policy, …) — those are the same for every domain, not
 * something Page Pool varies, so nothing ever wrote them into that index. A candidate
 * link pointing at a real core page slug was therefore always reported as "doesn't
 * exist," found live when a `related_links` candidate pointing at `/about-us` never
 * rendered on any domain. Check `$data['pages']` for a slug match too, before falling
 * back to the landing-page index.
 */
function ms_page_slug_exists(string $slug): bool {
    global $data;
    foreach (($data['pages'] ?? []) as $page) {
        if (is_array($page) && ($page['slug'] ?? '') === $slug) return true;
    }

    static $existSlugs = null;
    if ($existSlugs === null) {
        $existSlugs = [];
        if (defined('PAGE_INDEX_FILE') && file_exists(PAGE_INDEX_FILE)) {
            $pi = json_decode((string) file_get_contents(PAGE_INDEX_FILE), true);
            $existSlugs = is_array($pi) ? $pi : [];
        } else {
            $existSlugs = false; // no index at all — nothing to check against
        }
    }
    if ($existSlugs === false) return true;
    return isset($existSlugs[$slug]);
}

/**
 * Does THIS domain have a real, published blog post at this slug? The sibling check
 * to ms_page_slug_exists() above, for the one URL shape that function can never see —
 * a blog post lives in $data['posts'], not $data['pages']/the page index, so a
 * related_links candidate pointing at blog/{slug} used to be silently unresolvable
 * regardless of whether the post actually existed (found via a real audit: service
 * pages had zero real links into any blog post, even topically relevant ones).
 */
function ms_blog_post_slug_exists(string $slug): bool {
    global $data;
    foreach (($data['posts'] ?? []) as $post) {
        if (is_array($post) && ($post['slug'] ?? '') === $slug && ($post['status'] ?? 'draft') === 'published') {
            return true;
        }
    }
    return false;
}

function reserved_slugs() {
    return ['', 'admin', 'assets', 'data', 'includes', 'uploads', 'index', 'page', 'home', 'blog'];
}

function unique_slug($slug, $pages, $excludeId = null, $skipReserved = false) {
    $slug = slugify($slug);
    // Blog posts live at /blog/{slug}, not top-level, so reserved top-level route names
    // don't conflict with them. Pass $skipReserved=true for post slugs.
    if (!$skipReserved && ($slug === '' || in_array($slug, reserved_slugs(), true))) $slug = 'page';
    if ($skipReserved && $slug === '') $slug = 'post';
    $base = $slug; $i = 2;
    while (true) {
        $collision = false;
        foreach ($pages as $pid => $page) {
            if ($excludeId !== null && $pid === $excludeId) continue;
            if (($page['slug'] ?? '') === $slug) { $collision = true; break; }
        }
        if (!$collision) return $slug;
        $slug = $base . '-' . $i; $i++;
    }
}

function find_page_by_slug($pages, $slug) {
    foreach ($pages as $pid => $page) {
        if (($page['slug'] ?? '') === $slug) return [$pid, $page];
    }
    return [null, null];
}

function find_post_by_slug($posts, $slug) {
    foreach ($posts as $pid => $post) {
        if (($post['slug'] ?? '') === $slug) return [$pid, $post];
    }
    return [null, null];
}

function upload_image($fieldName, $prefix) {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) return false;
    return save_uploaded_file($_FILES[$fieldName]['tmp_name'], $prefix, $_FILES[$fieldName]['name'] ?? '');
}

function upload_image_indexed($fieldName, $index, $prefix) {
    if (!isset($_FILES[$fieldName]['error'][$index]) || $_FILES[$fieldName]['error'][$index] === UPLOAD_ERR_NO_FILE) return null;
    if ($_FILES[$fieldName]['error'][$index] !== UPLOAD_ERR_OK) return false;
    return save_uploaded_file($_FILES[$fieldName]['tmp_name'][$index], $prefix, $_FILES[$fieldName]['name'][$index] ?? '');
}

/**
 * $uploadDir/$uploadUrl default to the active site's own constants (every
 * existing caller's exact prior behavior, unchanged) — only a caller that
 * explicitly needs a DIFFERENT destination (the old LPC and real PlusCities
 * admins' own per-client image dirs, neither part of the site-selection/
 * ACTIVE_SITE_DIR model at all) passes its own. Reuses this function's real
 * validation/conversion logic (size cap, MIME sniffing, WebP conversion, SVG
 * sanitization) rather than risking a second, drifting copy of
 * security-relevant code.
 */
function save_uploaded_file($tmpPath, $prefix, $origName = '', $uploadDir = null, $uploadUrl = null) {
    $uploadDir ??= UPLOAD_DIR;
    $uploadUrl ??= UPLOAD_URL;

    // Raster types get converted → WebP. GIF and SVG are passed through unchanged.
    $raster    = ['image/jpeg', 'image/png', 'image/webp'];
    $passthru  = ['image/gif' => 'gif', 'image/svg+xml' => 'svg'];

    $maxBytes = 8 * 1024 * 1024;
    if (filesize($tmpPath) > $maxBytes) return false;

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $tmpPath);
    finfo_close($finfo);
    if (!in_array($mime, $raster) && !isset($passthru[$mime])) return false;

    if (!is_dir($uploadDir)) mkdir($uploadDir, 0775, true);

    // Whatever the uploader's own file was named carries real local-SEO signal when
    // it's descriptive (e.g. "dallas-water-damage.jpg") — same reasoning the AI photo
    // pipeline already uses for its public filenames (see includes/multisite/image_ai.php).
    // Previously this was thrown away entirely: every manual upload got a bare
    // {prefix}_{time}_{hash} name no matter what the person called their own file.
    // '' when it reduces to nothing usable (e.g. the original was just "IMG_4521" after
    // stripping punctuation — not wrong, just not descriptive — or no name was passed at
    // all by an older caller), so the filename falls back to exactly today's pattern.
    $stem = $origName !== '' ? slugify(pathinfo($origName, PATHINFO_FILENAME)) : '';
    $mid  = $stem !== '' ? $stem . '_' : '';

    // GIF — move as-is, no processing
    if ($mime === 'image/gif') {
        $filename = $prefix . '_' . $mid . time() . '_' . substr(md5(mt_rand()), 0, 6) . '.gif';
        return move_uploaded_file($tmpPath, $uploadDir . $filename) ? $uploadUrl . $filename : false;
    }

    // SVG — strip scripts/event handlers before saving (SVGs can carry embedded JS)
    if ($mime === 'image/svg+xml') {
        $svg = sanitize_svg(file_get_contents($tmpPath));
        if ($svg === false) return false;
        $filename = $prefix . '_' . $mid . time() . '_' . substr(md5(mt_rand()), 0, 6) . '.svg';
        return file_put_contents($uploadDir . $filename, $svg) !== false ? $uploadUrl . $filename : false;
    }

    // Raster — resize to max 1800px wide and convert to WebP via GD
    $filename = $prefix . '_' . $mid . time() . '_' . substr(md5(mt_rand()), 0, 6) . '.webp';
    $dest     = $uploadDir . $filename;

    if (extension_loaded('gd') && function_exists('imagewebp')) {
        $src = match($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmpPath),
            'image/png'  => @imagecreatefrompng($tmpPath),
            'image/webp' => @imagecreatefromwebp($tmpPath),
            default      => false,
        };
        if ($src) {
            $ow = imagesx($src); $oh = imagesy($src);
            if ($ow > 1800) {
                $nw  = 1800;
                $nh  = (int) round($oh * 1800 / $ow);
                $dst = imagecreatetruecolor($nw, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $ow, $oh);
                imagedestroy($src);
                $src = $dst;
            }
            $ok = imagewebp($src, $dest, 82);
            imagedestroy($src);
            if ($ok) return $uploadUrl . $filename;
        }
    }

    // GD fallback — move original file without processing
    $origExt  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
    $fallback = $prefix . '_' . $mid . time() . '_' . substr(md5(mt_rand()), 0, 6) . '.' . $origExt;
    return move_uploaded_file($tmpPath, $uploadDir . $fallback) ? $uploadUrl . $fallback : false;
}

/**
 * Is a generate.py pass for this site ALREADY running -- started by ANY launcher,
 * for ANY action ($requireArg narrows to a specific one, e.g. '--research-only')?
 *
 * Multiple entry points can run generate.py for the same site: admin/ai_generate.php
 * (Cities/AI tabs, --site <id>) and the Batch tab's own launchers (--site-dir
 * <path>/sites/<id>). The process table is the only place all of them are visible --
 * a lock file taken in one would not see a run started by another, which is precisely
 * the case that bit (see research_in_flight() below, and the v254 incident where
 * ai_generate.php's content-fill action had no guard at all and let a double-click
 * start a second generate.py writing the same data/pages/*.json files).
 *
 * Returns ['pid'=>int,'secs'=>int] for the live run, or null.
 *
 * Fails OPEN on purpose: if ps cannot be read we return null and let the run proceed. A
 * missed detection costs the old behaviour; a false positive costs a button that never works.
 */
function generate_py_in_flight(string $siteId, ?string $requireArg = null): ?array
{
    if ($siteId === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $siteId)) return null;
    $ps = @shell_exec('ps -eo pid=,etimes=,args= 2>/dev/null');
    if (!is_string($ps) || trim($ps) === '') return null;
    $me = getmypid();
    $q  = preg_quote($siteId, '#');
    foreach (explode("\n", $ps) as $ln) {
        if (!preg_match('/^\s*(\d+)\s+(\d+)\s+(.+)$/', $ln, $m)) continue;
        $pid = (int) $m[1];
        $secs = (int) $m[2];
        $args = $m[3];
        if ($pid === $me) continue;
        if (strpos($args, 'generate.py') === false) continue;
        if ($requireArg !== null && strpos($args, $requireArg) === false) continue;
        // sh -c wrappers carry the same args, so the child and its shell both match;
        // either one is proof a pass is live, and we only report the first.
        if (!preg_match('#--site\s+\x27?' . $q . '\x27?(\s|$)#', $args)
            && !preg_match('#--site-dir\s+\x27?[^\s\x27]*/sites/' . $q . '\x27?(\s|$)#', $args)) {
            continue;
        }
        return ['pid' => $pid, 'secs' => $secs];
    }
    return null;
}

/** research_in_flight() narrows generate_py_in_flight() to research passes specifically --
 * this is what admin/tabs/cities.php's "research already running" banner checks for. */
function research_in_flight(string $siteId): ?array
{
    return generate_py_in_flight($siteId, '--research-only');
}


function h($string) {
    return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function sanitize_rich_html(string $html): string {
    $html = trim($html);
    if ($html === '') return '';
    $html = strip_tags($html, '<p><br><strong><b><em><i><ul><ol><li><a><span><blockquote><h2><h3>');
    // Strip all attributes from block-level tags
    $html = preg_replace('/<(p|br|strong|b|em|i|ul|ol|li|blockquote|h2|h3)\b[^>]*>/i', '<$1>', $html);
    // Sanitize <a> — keep only href + target, validate URL
    $html = preg_replace_callback('/<a\b([^>]*)>/i', function($m) {
        if (preg_match('/\bhref=["\']([^"\']*)["\']/', $m[1], $href)) {
            $url = sanitize_url(html_entity_decode($href[1], ENT_QUOTES, 'UTF-8'));
            $ext = $url && preg_match('/^https?:\/\//i', $url) ? ' rel="noopener"' : '';
            return $url ? '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"' . $ext . '>' : '<a>';
        }
        return '<a>';
    }, $html);
    // Sanitize <span> — keep only safe inline style properties (color, background-color, font-weight, font-style, text-decoration)
    $html = preg_replace_callback('/<span\b([^>]*)>/i', function($m) {
        if (preg_match('/\bstyle=["\']([^"\']*)["\']/', $m[1], $sm)) {
            $safe = [];
            foreach (explode(';', $sm[1]) as $decl) {
                $decl = trim($decl);
                if ($decl !== '' && preg_match('/^(color|background-color|font-weight|font-style|text-decoration)\s*:\s*[^;<>]{1,80}$/i', $decl)) {
                    $safe[] = $decl;
                }
            }
            if ($safe) return '<span style="' . htmlspecialchars(implode(';', $safe), ENT_QUOTES) . '">';
        }
        return '<span>';
    }, $html);
    return $html;
}

function text_to_html($text) {
    $text = trim((string) $text);
    if ($text === '') return '';
    // If it already contains HTML tags, output as-is (rich editor content)
    if (preg_match('/<[a-z][\s\S]*>/i', $text)) {
        return $text;
    }
    // Plain text — wrap paragraphs
    $blocks = preg_split('/\n\s*\n/', $text);
    $html = '';
    foreach ($blocks as $block) {
        $block = trim($block);
        if ($block === '') continue;
        $html .= '<p>' . nl2br(h($block)) . "</p>\n";
    }
    return $html;
}

function tab_header(string $title, string $description, string $docAnchor): void {
    echo '<div style="display:flex;align-items:flex-start;gap:12px;margin-bottom:20px;">';
    echo '<div style="flex:1;">';
    echo '<h2 style="margin:0 0 5px;font-size:1.15rem;font-weight:700;color:#1e3a5f;">' . h($title) . '</h2>';
    echo '<p style="margin:0;font-size:0.875rem;color:#475569;line-height:1.5;">' . h($description) . '</p>';
    echo '</div>';
    echo '<a href="/admin/docs.php#' . h($docAnchor) . '" target="_blank" '
       . 'style="flex-shrink:0;width:24px;height:24px;border-radius:50%;background:#1e40af;color:#fff;'
       . 'font-size:0.78rem;font-weight:700;text-decoration:none;display:flex;align-items:center;'
       . 'justify-content:center;margin-top:2px;" title="View documentation">?</a>';
    echo '</div>';
}

/* Browser URL for an active-site upload (site-relative path like "uploads/x.png").
   Maps to the site's real web path — sites/{id}/uploads/... on multisite,
   /uploads/... on a root single-site — so admin thumbnails actually resolve. */
function admin_upload_url(string $path): string {
    $path = ltrim($path, '/');
    if ($path === '') return '';
    if (defined('UPLOAD_URL') && strncmp($path, 'uploads/', 8) === 0) {
        return '/' . preg_replace('#^uploads/#', UPLOAD_URL, $path);
    }
    return '/' . $path;
}

/* Browser URL for an upload with a cache-busting ?v=<mtime> appended. Regenerated
   logos/favicons reuse the same filename, so without this browsers keep serving the
   stale cached image after a rebrand + redeploy. mtime changes when the file is
   regenerated, so the URL changes and caches bust. Falls back to the plain URL when
   the file can't be stat'd. */
function admin_upload_url_v(string $path): string {
    $url = admin_upload_url($path);
    if ($url === '') return '';
    $fs = upload_fs_path($path);
    $mt = ($fs !== '' && is_file($fs)) ? @filemtime($fs) : 0;
    return $mt ? $url . (strpos($url, '?') !== false ? '&' : '?') . 'v=' . $mt : $url;
}

/* Filesystem path for a stored upload path ("uploads/x.png"), so the file can be
   inspected server-side (e.g. getimagesize). Mirrors admin_upload_url's mapping.
   Strips a trailing "?v=..." cache-buster first (chart/map tokens carry one — see
   plugins/image-data-chart/render.php) so it can't be mistaken for part of the
   filename and make is_file() miss a real, existing file. */
function upload_fs_path(string $path): string {
    $path = ltrim($path, '/');
    $qPos = strpos($path, '?');
    if ($qPos !== false) $path = substr($path, 0, $qPos);
    if ($path === '') return '';
    if (defined('UPLOAD_DIR') && strncmp($path, 'uploads/', 8) === 0) {
        return rtrim(UPLOAD_DIR, '/') . '/' . substr($path, 8);
    }
    return (defined('BASE_DIR') ? BASE_DIR . '/' : '') . $path;
}

/* The intrinsic [width, height] of an image file, or null if it can't be determined.
   getimagesize() handles every raster format directly; it returns false for SVG (no
   bitmap header to read), so SVG gets its own path — the root <svg>'s width/height
   attributes if present (may carry units like "120px", stripped down to the number),
   else the viewBox's own width/height (its last two numbers), matching how a browser
   itself falls back through the same two sources for an unstyled SVG's intrinsic size.
   Returns null (not [0,0]) on anything unreadable so callers can tell "unknown" apart
   from "zero-sized", and floats rather than ints — a viewBox ratio like "0 0 120 31.5"
   is real and shouldn't be truncated before it's turned into a ratio. */
function img_dimensions(string $storedPath): ?array {
    if ($storedPath === '') return null;
    $fs = upload_fs_path($storedPath);
    if ($fs === '' || !is_file($fs)) return null;
    $sz = @getimagesize($fs);
    if ($sz && !empty($sz[0]) && !empty($sz[1])) return [(float) $sz[0], (float) $sz[1]];
    if (strtolower((string) pathinfo($fs, PATHINFO_EXTENSION)) !== 'svg') return null;

    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $ok  = @$doc->load($fs, LIBXML_NONET);
    libxml_clear_errors();
    if (!$ok) return null;
    $svg = $doc->getElementsByTagName('svg')->item(0);
    if (!$svg) return null;

    $w = (float) preg_replace('/[^0-9.]/', '', (string) $svg->getAttribute('width'));
    $h = (float) preg_replace('/[^0-9.]/', '', (string) $svg->getAttribute('height'));
    if ($w > 0 && $h > 0) return [$w, $h];

    $parts = preg_split('/[\s,]+/', trim((string) $svg->getAttribute('viewBox')));
    if (count($parts) === 4 && (float) $parts[2] > 0 && (float) $parts[3] > 0) {
        return [(float) $parts[2], (float) $parts[3]];
    }
    return null;
}

/* Shared by img_dim_attrs() and img_fixed_size_css() — scales a file's intrinsic
   dimensions down to fit $displayHeight px, never upscaling past the file's own size.
   Returns [w, h] ints, or null if the file can't be measured. */
function img_capped_dims(string $storedPath, int $displayHeight): ?array {
    if ($displayHeight <= 0) return null;
    $dim = img_dimensions($storedPath);
    if (!$dim) return null;
    [$iw, $ih] = $dim;
    $h = min($displayHeight, (int) round($ih));
    $w = (int) round($h * $iw / $ih);
    if ($w <= 0 || $h <= 0) return null;
    return [$w, max($h, 1)];
}

/* Reserve an image's box to prevent layout shift when it loads late (throttled mobile).
   Reads the file's intrinsic dimensions and scales them to $displayHeight px, returning
   ready-to-print `width="W" height="H"` attributes (with a trailing space) so the browser
   knows the aspect ratio before the bytes arrive. Returns '' if the file can't be measured
   (missing file, or a broken SVG with no width/height/viewBox) — callers keep their CSS
   sizing and simply don't get the hint. */
function img_dim_attrs(string $storedPath, int $displayHeight): string {
    $d = img_capped_dims($storedPath, $displayHeight);
    if (!$d) return '';
    return 'width="' . $d[0] . '" height="' . $d[1] . '" ';
}

/* Companion to img_dim_attrs() for the specific "max-height:Npx;height:auto;width:auto"
   logo pattern (header/footer logos) — that pattern left BOTH width and height as
   `auto`, relying on the browser deriving the aspect ratio from the width/height HTML
   attributes before the image loads. In practice this derivation isn't reliably
   immediate for a replaced element sized by two `auto` axes plus a max-height clamp — a
   real, measured layout shift (confirmed via a live PerformanceObserver capture: the logo
   renders narrow, then jumps to its full width once the image decodes, shoving every
   sibling in the header's top row sideways). A CSS `aspect-ratio` hint cut the failure
   rate on live PSI runs but didn't eliminate it — some residual race remained even with
   both axes still nominally `auto`.
   This prints both axes as literal pixel values instead, computed the same way as
   img_dim_attrs() — nothing is left for the browser to derive from the image at all, at
   any point in the load. `max-width`/`max-height:100%` plus `object-fit:contain` are a
   narrow-viewport safety net (a business name crowding the header this tight is the
   uncommon case, and letterboxing beats distorting the logo). Falls back to the old
   auto/aspect-ratio CSS if the file can't be measured, so the logo isn't left unstyled. */
function img_fixed_size_css(string $storedPath, int $displayHeight): string {
    $d = img_capped_dims($storedPath, $displayHeight);
    if (!$d) {
        return 'max-height:' . max($displayHeight, 0) . 'px;height:auto;width:auto;max-width:100%;' . img_aspect_ratio_css($storedPath);
    }
    return 'width:' . $d[0] . 'px;height:' . $d[1] . 'px;max-width:100%;max-height:100%;object-fit:contain;';
}

/* Used only as img_fixed_size_css()'s unmeasurable-file fallback now — kept standalone
   since that fallback still needs the old auto-axis + aspect-ratio CSS. Returns
   "aspect-ratio:W/H;" or '' if the file can't be measured. */
function img_aspect_ratio_css(string $storedPath): string {
    $dim = img_dimensions($storedPath);
    if (!$dim) return '';
    return 'aspect-ratio:' . $dim[0] . '/' . $dim[1] . ';';
}

/* Same CLS-prevention purpose as img_dim_attrs(), for content images that scale via
   CSS (width:100%, object-fit, etc.) rather than a fixed display height — the browser
   only needs the real aspect ratio, not a specific pixel size, to reserve the right box
   before the bytes arrive. Returns the file's own intrinsic width/height unscaled, or ''
   if it can't be measured (SVG, missing file) — callers keep their existing CSS sizing
   either way. */
function img_intrinsic_attrs(string $storedPath): string {
    if ($storedPath === '') return '';
    $fs = upload_fs_path($storedPath);
    if ($fs === '' || !is_file($fs)) return '';
    $sz = @getimagesize($fs);
    if (!$sz || empty($sz[0]) || empty($sz[1])) return '';
    return 'width="' . (int) $sz[0] . '" height="' . (int) $sz[1] . '" ';
}

/* For the object-fit:cover + fixed CSS aspect-ratio pattern (hero_split, feature_split,
   image_features, cards, blog cards) — CSS crops any source photo to a fixed ratio
   regardless of its own real proportions, so img_intrinsic_attrs()'s file-derived
   width/height is worse than useless here: it hands the browser a DIFFERENT ratio than
   the one CSS is about to enforce (e.g. a 886x491 photo, ratio 1.80, inside a box CSS
   declares 4/3 = 1.33). CSS aspect-ratio wins once its stylesheet has loaded, but that
   stylesheet is a render-blocking request — before it arrives, the attribute ratio is
   all the browser has, so there's a real window where it paints at the WRONG ratio and
   snaps once the stylesheet applies. Confirmed live via PageSpeed Insights' own "layout
   shift culprits" on baileyrestoration.com: the hero photo carried width="886"
   height="491" against its own aspect-ratio:4/3 CSS. Printing the DISPLAY ratio directly
   removes the conflict outright, regardless of source photo or stylesheet timing.
   $baseWidth is arbitrary (the box always resolves to 100% width via CSS) — it only
   gives the two numbers a sensible pixel scale. */
function img_ratio_attrs(string $storedPath, float $ratioW, float $ratioH, int $baseWidth = 1200): string {
    if ($storedPath === '' || $ratioW <= 0 || $ratioH <= 0) return '';
    $h = (int) round($baseWidth * $ratioH / $ratioW);
    return 'width="' . $baseWidth . '" height="' . max($h, 1) . '" ';
}

/**
 * Deliberately conservative CSS minifier: strips comments, then collapses any run of
 * whitespace that spans a line break down to one space. Never touches an in-line
 * single space, so calc(100% - 32px)-style expressions (space required around the
 * operator, or the browser rejects the whole declaration) survive untouched — a
 * "collapse everything" minifier would silently break those. Costs some of the
 * achievable byte savings; a single corrupted declaration across the whole site is a
 * far worse outcome than a few extra bytes.
 *
 * Quoted strings (content: "...") are pulled out before the punctuation pass and
 * restored after — content values can legitimately contain a comma or semicolon
 * (e.g. a bullet or time string), and those must survive byte-for-byte. Only `{`
 * `}` `;` `,` get their surrounding whitespace stripped (never `:`, which calc()
 * doesn't use but a space-sensitive selector like ".foo :hover" does — leaving it
 * alone costs nothing meaningful and avoids that ambiguity entirely).
 */
function css_minify(string $css): string {
    $css = preg_replace('#/\*.*?\*/#s', '', $css);

    $strings = [];
    $css = preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/', function ($m) use (&$strings) {
        $strings[] = $m[0];
        return "\x01" . (count($strings) - 1) . "\x02";
    }, (string) $css);

    $css = preg_replace('/[ \t]*[\r\n]+[ \t]*/', ' ', (string) $css);
    $css = preg_replace('/[ \t]*([{};,])[ \t]*/', '$1', (string) $css);
    $css = str_replace(';}', '}', $css);

    foreach ($strings as $i => $s) {
        $css = str_replace("\x01{$i}\x02", $s, $css);
    }
    return trim($css);
}

/**
 * Regenerate a minified CSS file from its hand-edited source, whenever the source is
 * newer — the same self-healing-on-stale pattern used elsewhere in this codebase
 * (cache-busting, research top-up), so there's no separate build step to remember and
 * no way for the two to drift.
 *
 * $outPath is deliberately the SAME name every other system already expects
 * (assets/css/style.css) — not a differently-named sibling. Both the multisite
 * cache-busting fix (ms_cache_bust_apply(), includes/multisite/cache_bust.php) and any
 * direct request for that URL depend on that exact filename existing; renaming what
 * ships would silently break the cache-busting fix's hardcoded path and reopen the
 * exact bug it was written to close. Only the human-edited SOURCE moves (to
 * style.src.css) — what everything else looks for stays put.
 *
 * Falls back to leaving the existing output file in place if minification or the write
 * ever fails for any reason — a failed regeneration must never delete a working,
 * already-styled site.
 *
 * @return int mtime to use for cache-busting (the output file's own, or the source's as
 *             a last resort if the output doesn't exist yet and regeneration failed)
 */
function css_minify_to(string $srcPath, string $outPath): int {
    // Always recompute and overwrite rather than trusting outPath's mtime against
    // srcPath's — same fix, same reason, as css_critical_for_types() in
    // includes/css_critical.php: this runs once per batch build, not per request,
    // so the cost of always rewriting is trivial, and the old staleness check was
    // found serving a stale outPath with no source change to explain it.
    //
    // Every admin page calls this on every single request, so concurrent requests
    // (two tabs, a double-click, rapid nav clicks) genuinely overlap. A direct
    // file_put_contents($outPath, ...) truncates the file before writing, so any
    // concurrent reader (Apache serving this exact path as a static asset to
    // another request's <link>) can land in that window and get a 0-byte
    // stylesheet, which reads to the browser as the whole admin UI silently
    // losing its layout CSS — confirmed: 101 of 4,000 reads during a 15-writer
    // race landed on a 0-byte file. Writing to a sibling temp file and
    // rename()-ing over the target avoids the window entirely — rename() on the
    // same filesystem/directory is atomic, so a reader always sees either the
    // complete old file or the complete new one, never a partial one.
    $srcMtime = @filemtime($srcPath);
    $outMtime = @filemtime($outPath);
    $raw = @file_get_contents($srcPath);
    if ($raw !== false) {
        $minified = css_minify($raw);
        if ($minified !== '') {
            $tmpPath = $outPath . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmpPath, $minified) !== false && @rename($tmpPath, $outPath)) {
                $outMtime = @filemtime($outPath);
            } else {
                @unlink($tmpPath);
            }
        }
    }
    return $outMtime !== false ? $outMtime : (int) ($srcMtime ?: time());
}

/**
 * Deliberately conservative JS minifier, same philosophy as css_minify(): strips
 * comments and blank/indentation whitespace, never reorders or joins statement
 * lines — keeping every line break intact means Automatic Semicolon Insertion
 * can never be affected by this. A real minifier would also collapse same-line
 * whitespace and shorten names, but that needs a real JS parser to not break a
 * regex literal or a template string — not worth building for one inline script.
 *
 * A hand-rolled character scanner, not regex-with-strings-pulled-out-first (what
 * css_minify() does) — tried that approach first and it corrupted real code: this
 * codebase's comments are prose, full of contractions ("doesn't", "browser's"),
 * and a regex matching 'quoted strings' has no way to know an apostrophe inside a
 * `//` comment isn't a string's opening quote. It matched from that apostrophe to
 * the NEXT one anywhere later in the file — sometimes lines away — and silently
 * deleted every real line of code in between (confirmed: broke actual JS,
 * `node --check` caught it before this shipped). Tracking state char-by-char
 * means a `//` or a quote character occurring INSIDE a comment is just inert
 * comment text, never mistaken for anything else.
 *
 * Known gap, accepted: doesn't track template literals (`...${}`) or regex
 * literals — a `/` that's actually a regex delimiter, or a `//`/quote inside a
 * `` `template` ``, would be misread. This codebase's inline script has neither
 * (confirmed by hand), and this function is only ever called on that one file.
 */
function js_minify(string $js): string {
    $len = strlen($js);
    $out = '';
    $i = 0;
    $state = 'code';   // code | line_comment | block_comment | sq_string | dq_string
    while ($i < $len) {
        $ch = $js[$i];
        $next = ($i + 1 < $len) ? $js[$i + 1] : '';
        if ($state === 'code') {
            if ($ch === '/' && $next === '/') { $state = 'line_comment'; $i += 2; continue; }
            if ($ch === '/' && $next === '*') { $state = 'block_comment'; $i += 2; continue; }
            if ($ch === "'") { $state = 'sq_string'; $out .= $ch; $i++; continue; }
            if ($ch === '"') { $state = 'dq_string'; $out .= $ch; $i++; continue; }
            $out .= $ch; $i++; continue;
        }
        if ($state === 'line_comment') {
            if ($ch === "\n") { $state = 'code'; $out .= $ch; }
            $i++; continue;
        }
        if ($state === 'block_comment') {
            if ($ch === '*' && $next === '/') { $state = 'code'; $i += 2; continue; }
            if ($ch === "\n") $out .= $ch;   // preserve line count through a multi-line comment
            $i++; continue;
        }
        // sq_string / dq_string: copy verbatim, including any "//", "/*", or the
        // OTHER quote character — only an escaped-or-not matching quote ends it.
        $quote = $state === 'sq_string' ? "'" : '"';
        if ($ch === '\\' && $next !== '') { $out .= $ch . $next; $i += 2; continue; }
        $out .= $ch;
        if ($ch === $quote) $state = 'code';
        $i++;
    }

    $lines = [];
    foreach (explode("\n", $out) as $line) {
        $line = trim($line);
        if ($line !== '') $lines[] = $line;
    }
    return implode("\n", $lines);
}

/** Always regenerates from source — see css_minify_to()'s comment for why the
 *  old staleness-check version of this was removed. */
function js_minify_to(string $srcPath, string $outPath): int {
    $srcMtime = @filemtime($srcPath);
    $outMtime = @filemtime($outPath);
    $raw = @file_get_contents($srcPath);
    if ($raw !== false) {
        $minified = js_minify($raw);
        if ($minified !== '' && @file_put_contents($outPath, $minified) !== false) {
            $outMtime = @filemtime($outPath);
        }
    }
    return $outMtime !== false ? $outMtime : (int) ($srcMtime ?: time());
}

/**
 * The actual woff2 file URLs behind a Google Fonts css2 request — so the browser
 * can preload the font BYTES, not just the CSS.
 *
 * Why this exists: font-display:optional still measurably shifts layout on this
 * fleet (confirmed: 0.287 CLS on a real page, dropping to 0.000 with Google Fonts
 * blocked entirely — a controlled block/unblock test, not a guess). optional gives
 * the browser a very short window (~100ms) to decide whether the real font is
 * "already available"; without this, that window starts only once the CSS request
 * finishes and the browser discovers the @font-face it needs — a full extra round
 * trip. Preloading the font file directly starts that download in parallel with
 * everything else, so it's far more likely to already be in cache by the time the
 * decision is made, instead of arriving mid-window and causing a visible swap.
 *
 * @font-face src urls are UA-dependent (Google serves woff2 to modern browsers,
 * older formats to others) — fetched here with an explicit modern desktop UA so
 * every visitor gets a woff2 preload hint, which is a safe no-op for a browser
 * that would have fetched something else anyway.
 *
 * Cached indefinitely, keyed by the exact query string — the same family+weight
 * request always resolves to the same files, and this is one cheap outbound
 * fetch per NEW font combination the fleet ever uses (a handful of entries even
 * across every niche), not one per page view.
 */
function gf_preload_urls(string $cssHref, array $onlyWeights = []): array {
    $cacheFile = (defined('BASE_DIR') ? BASE_DIR : __DIR__ . '/..') . '/data/gf_preload_cache.json';
    $cache = is_file($cacheFile) ? (json_decode((string) @file_get_contents($cacheFile), true) ?: []) : [];
    $entries = null;
    if (array_key_exists($cssHref, $cache)) {
        $cached = (array) $cache[$cssHref];
        // Old cache format was a flat list of URL strings (pre-weight-filtering) --
        // detect and treat as a miss so it recomputes in the new [weight,url] shape
        // instead of crashing the filter below on a plain string.
        if ($cached === [] || isset($cached[0]['weight'])) $entries = $cached;
    }

    if ($entries === null) {
        $entries = [];
        $ch = curl_init($cssHref);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        ]);
        $css = curl_exec($ch);
        $ok  = $css !== false && (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);

        // Google returns one @font-face per (weight × unicode-range subset) — for a
        // family requesting 5 weights that's ~35 blocks, most of which (cyrillic,
        // greek, vietnamese, ...) this fleet's English-language sites never render a
        // single character from. Keep only latin + latin-ext (covers English plus
        // accented characters) — every family Google Fonts serves labels its blocks
        // with a leading "/* subset */" comment, which is what this filters on.
        // font-weight is captured too (not just the URL) so the caller can preload
        // only the weight(s) actually visible above the fold instead of every weight
        // the page uses anywhere — found 10 high-priority preloads on one real page
        // (5 weights × 2 subsets) competing with the hero image for bandwidth before
        // LCP, when only the heading weight is on screen at first paint.
        if ($ok && preg_match_all('/\/\*\s*(?:latin|latin-ext)\s*\*\/\s*@font-face\s*\{([^}]*)\}/', (string) $css, $blocks)) {
            foreach ($blocks[1] as $block) {
                if (preg_match('/font-weight:\s*(\d+)/', $block, $wm)
                    && preg_match('/url\((https:\/\/fonts\.gstatic\.com\/[^)]+\.woff2)\)/', $block, $um)) {
                    $entries[] = ['weight' => (int) $wm[1], 'url' => $um[1]];
                }
            }
            // Dedup by URL (same file can satisfy latin + latin-ext in some subsets).
            $seen = [];
            $entries = array_values(array_filter($entries, function ($e) use (&$seen) {
                if (isset($seen[$e['url']])) return false;
                $seen[$e['url']] = true;
                return true;
            }));
        }

        // Cache the outcome either way (including empty) so a fetch failure doesn't
        // retry on every single page load — worst case, preloading is a missed
        // optimization, never a correctness problem.
        $cache[$cssHref] = $entries;
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        @file_put_contents($cacheFile, json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    if ($onlyWeights) {
        $entries = array_values(array_filter($entries, fn($e) => in_array($e['weight'], $onlyWeights, true)));
    }
    return array_map(fn($e) => $e['url'], $entries);
}

/**
 * Deep-merge $defaults into $data for any key missing from $data, recursing into
 * associative sub-arrays (not lists, so hubs[]/sections[]-style arrays are never
 * merged item-by-item against a skeleton). Used by includes/agencies.php and
 * includes/niche_library.php — moved here from includes/landing_page_clients.php
 * (deleted 2026-11-23, LPC Stage 3) since it was never LPC-specific logic.
 */
function lpc_deep_merge_defaults($defaults, $data) {
    foreach ($defaults as $key => $value) {
        if (!array_key_exists($key, $data)) {
            $data[$key] = $value;
        } elseif (is_array($value) && is_array($data[$key]) && !isset($value[0])) {
            $data[$key] = lpc_deep_merge_defaults($value, $data[$key]);
        }
    }
    return $data;
}
