<?php
/**
 * includes/wp_builder.php — the "WP Builder" tool: creates and updates a
 * real, plain, plugin-free (besides landing-page-client) WordPress site on
 * the LPC demo box from a small set of inputs, for use as an "existing
 * customer site" demo in the LPC product — or, via a profile with its own
 * custom header/footer/blocks, a fully bespoke build.
 *
 * Deliberately NOT a page-builder import (that's what caused nearly every bug
 * found rehearsing the original 12 demo sites — mismatched plugin versions,
 * leftover placeholder content, dead block types). Every page here is plain
 * core WordPress blocks, so it renders correctly on any theme with zero
 * page-builder plugin dependency, and stays editable in the normal block
 * editor afterward.
 *
 * This file is shared plumbing only — vhost creation, Gutenberg-safe content
 * writing, photo upload, the sites registry. What gets built (which pages,
 * which blocks, which header/footer) is defined per "profile" — see
 * wp_builder_registry.php and wp_builder_profiles/*.php. Reuses
 * lpc_demo_box.php's already-proven vhost+clone+search-replace mechanism by
 * cloning a dedicated blank seed site (demo-wpbuilder-seed, Hello Elementor
 * theme — confirmed to render NO header/footer of its own).
 *
 * wpb_create_site() and wpb_update_site() are both thin orchestrators over
 * the same handful of steps below (normalize, resolve photos, apply site
 * options, deploy chrome, write pages, set the home page) — there is
 * deliberately only one implementation of each step, used by both, not two
 * parallel copies that could drift apart.
 */
require_once __DIR__ . '/lpc_demo_box.php';
require_once __DIR__ . '/wp_builder_registry.php';
require_once __DIR__ . '/wp_builder_gutenberg.php';
require_once __DIR__ . '/../admin/infra/lib/registrar.php'; // reused for wpb_point_dns_at_box() — the one module for registrar API calls, see CLAUDE.md
require_once __DIR__ . '/openai_images.php'; // reused for wpb_generate_ai_photo() — the one module for Anthropic/OpenAI calls, see CLAUDE.md

const WPB_SEED_NICHE = 'wpbuilder-seed';

function wpb_registry_file(): string
{
    return BASE_DIR . '/.wp_builder_sites.json';
}

function wpb_registry(): array
{
    return json_decode((string) @file_get_contents(wpb_registry_file()), true) ?: [];
}

function wpb_registry_save(string $domain, array $inputs): void
{
    $all = wpb_registry();
    $all[$domain] = $inputs + ['created_at' => $all[$domain]['created_at'] ?? date('c')];
    @file_put_contents(wpb_registry_file(), json_encode($all, JSON_PRETTY_PRINT));
}

function wpb_registry_delete(string $domain): void
{
    $all = wpb_registry();
    unset($all[$domain]);
    @file_put_contents(wpb_registry_file(), json_encode($all, JSON_PRETTY_PRINT));
}

/** List of sites this tool built, newest first, with a live running-check (same lightweight curl HEAD lpc_demo_list_sites uses). */
function wpb_list_sites(): array
{
    $all = wpb_registry();
    $out = [];
    foreach ($all as $domain => $data) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => 'http://' . LPC_DEMO_BOX_HOST . '/',
            CURLOPT_HTTPHEADER => ['Host: ' . $domain],
            CURLOPT_NOBODY => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $out[] = $data + ['domain' => $domain, 'running' => in_array($code, [200, 301, 302], true)];
    }
    usort($out, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
    return $out;
}

/** SSH output is often prefixed with a one-time "Permanently added ... to the list of known hosts" line (UserKnownHostsFile=/dev/null never persists one) — the real result is always the last non-empty line. */
function wpb_last_line(string $output): string
{
    $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn($l) => $l !== ''));
    return $lines ? end($lines) : '';
}

function wpb_slug(string $text): string
{
    $s = strtolower(trim($text));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

/** Normalizes a phone number to "NNN-NNN-NNNN" for display — handles plain 10-digit strings
 *  (e.g. from a PlusCities hub synced without its own dashes) and 11-digit strings with a leading
 *  US country code 1. Anything else (extensions, non-US numbers, already-formatted input) is
 *  returned trimmed but otherwise untouched rather than mangled by a format this function doesn't
 *  actually understand. Called once in wpb_lb_normalize() so every block/site_option/schema field
 *  that reads $d['phone'] gets the formatted value for free, rather than reformatting at each
 *  call site. */
function wpb_format_phone(string $raw): string
{
    $raw = trim($raw);
    $digits = preg_replace('/[^0-9]/', '', $raw);
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) === 10) {
        return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6);
    }
    return $raw;
}

function wpb_site_dir(string $domain): string
{
    return '/home/' . LPC_DEMO_BOX_SITE_USER . '/web/' . $domain . '/public_html';
}

function wpb_wp_cli(string $domain, string $args): string
{
    return 'sudo -u ' . escapeshellarg(LPC_DEMO_BOX_SITE_USER) . ' php ' . escapeshellarg(wpb_site_dir($domain) . '/wp-cli.phar')
        . ' ' . $args . ' --path=' . escapeshellarg(wpb_site_dir($domain));
}

/**
 * The golden seed's siteurl/home options are stored as plain http://, and WP
 * stamps that scheme onto every new attachment's guid at upload time — found
 * 2026-12-25 across all 15 WP Builder sites (not a septicpartners.com-only
 * bug), the hard way: Chrome auto-upgrades a plain http:// <img src> to https
 * silently, but does NOT do that for a srcset candidate, so adding the new
 * mobile-photo srcset just exposed it as an actual blocked image. Run before
 * photos are (re)generated on both create and update, so this same call's
 * own uploads already get a correct https guid instead of needing a second
 * pass. Idempotent — safe to run on every update, same as the badge strip.
 */
function wpb_ensure_https_siteurl(string $domain): void
{
    $https = 'https://' . $domain;
    lpc_demo_box_ssh(wpb_wp_cli($domain, 'option update siteurl ' . escapeshellarg($https)) . ' 2>&1');
    lpc_demo_box_ssh(wpb_wp_cli($domain, 'option update home ' . escapeshellarg($https)) . ' 2>&1');
}

/**
 * Found 2026-12-25 on every one of the 6 real Dove Valley sites: a frozen, placeholder-era copy of
 * the About page's raw Gutenberg markup sitting inside WordPress's native Additional-CSS slot
 * (`<style id="wp-custom-css">` in every page's head). Each site's copy is unique and dated from
 * before real business data was filled in ("TBD, TX", "000-000-0000") — almost certainly a one-off
 * debug script from each site's original build session that passed rendered HTML to
 * `wp_update_custom_css_post()` by mistake, not anything this codebase's current code path writes
 * (confirmed: zero references anywhere in includes/, and the seed site this tool clones from has
 * none). Harmless to browsers (invalid CSS just gets ignored) but real dead weight on every page
 * and an unprofessional thing to find via "view source." Cleared unconditionally on every
 * create/update, same self-healing pattern as the badge/HTTPS fixes above, since the exact
 * mechanism that wrote it isn't in any code path we can disable at the source.
 */
function wpb_clear_stray_custom_css(string $domain): void
{
    lpc_demo_box_ssh(wpb_wp_cli($domain, "eval \"wp_update_custom_css_post('', ['stylesheet' => get_stylesheet()]);\"") . ' 2>&1');
}

/** A photo URL stored before wpb_ensure_https_siteurl() existed still carries the old http:// guid scheme — rewrite it on the way back out rather than requiring every such slot to be re-uploaded. */
function wpb_force_https(string $url): string
{
    return $url !== '' ? preg_replace('#^http://#', 'https://', $url) : $url;
}

/** Copy a local file onto the box over scp, returning the remote path it landed at. */
function wpb_scp_to_box(string $localPath, string $remotePath): void
{
    shell_exec(sprintf(
        'scp -i %s -o UserKnownHostsFile=/dev/null -o StrictHostKeyChecking=no %s %s@%s:%s 2>&1',
        escapeshellarg(LPC_DEMO_BOX_SSH_KEY), escapeshellarg($localPath),
        escapeshellarg(LPC_DEMO_BOX_SSH_USER), escapeshellarg(LPC_DEMO_BOX_HOST), escapeshellarg($remotePath)
    ));
}

/** Stage a local file onto the box and import it into that site's media library. Returns the attachment URL, or '' on failure. $outId (if passed) receives the attachment's post ID — used to reuse the hero photo as the Blog's sample-post featured images. */
function wpb_upload_photo(string $domain, string $localTmpPath, string $origName, ?int &$outId = null): string
{
    if ($localTmpPath === '' || !is_file($localTmpPath)) return '';
    $dir = wpb_site_dir($domain);
    $remoteStage = '/tmp/wpb_photo_' . bin2hex(random_bytes(6)) . '_' . preg_replace('/[^a-zA-Z0-9.\-]/', '', $origName);
    wpb_scp_to_box($localTmpPath, $remoteStage);

    // media import (run as the site user) leaves new files owned demo:demo —
    // unlike the clone step's files, which are explicitly chowned demo:www-data,
    // so without this nginx (www-data) can't read them and every uploaded photo
    // 403s on the front end despite a perfectly valid <img> tag pointing at it.
    $cmd = wpb_wp_cli($domain, 'media import ' . escapeshellarg($remoteStage) . ' --porcelain') . ' 2>&1'
         . ' ; rm -f ' . escapeshellarg($remoteStage)
         . ' ; chown -R ' . escapeshellarg(LPC_DEMO_BOX_SITE_USER . ':www-data') . ' ' . escapeshellarg($dir . '/wp-content/uploads')
         . ' ; find ' . escapeshellarg($dir . '/wp-content/uploads') . ' -type f -exec chmod 640 {} \;'
         . ' ; find ' . escapeshellarg($dir . '/wp-content/uploads') . ' -type d -exec chmod 750 {} \;';
    $r = lpc_demo_box_ssh($cmd);
    $id = wpb_last_line($r['output']);
    if (!ctype_digit($id)) return '';
    $outId = (int) $id;

    $urlR = lpc_demo_box_ssh(wpb_wp_cli($domain, 'post get ' . escapeshellarg($id) . ' --field=guid') . ' 2>&1');
    return wpb_force_https(wpb_last_line($urlR['output']));
}

/**
 * Rsync a local mu-plugin folder onto a site, as an ADDITION to whatever's
 * already in wp-content/mu-plugins (not a replacement) — called once for the
 * shared base chrome, and again for a profile's own chrome_dir if it has one.
 * Safe to re-run on an existing site: rsync just overwrites with the current
 * source, so an update picks up any chrome code changes too.
 */
function wpb_deploy_mu_plugin_dir(string $domain, string $localDir): void
{
    $chromeDest = wpb_site_dir($domain) . '/wp-content/mu-plugins';
    $stageTag = 'wpb_chrome_stage_' . bin2hex(random_bytes(4));

    $stage = sprintf(
        'rsync -az -e %s %s %s@%s:/tmp/%s/',
        escapeshellarg('ssh -i ' . LPC_DEMO_BOX_SSH_KEY . ' -o UserKnownHostsFile=/dev/null -o StrictHostKeyChecking=no'),
        escapeshellarg(rtrim($localDir, '/') . '/'),
        escapeshellarg(LPC_DEMO_BOX_SSH_USER),
        escapeshellarg(LPC_DEMO_BOX_HOST),
        $stageTag
    );
    shell_exec($stage . ' 2>&1');
    lpc_demo_box_ssh(
        'mkdir -p ' . escapeshellarg($chromeDest)
        . ' && rsync -a /tmp/' . $stageTag . '/ ' . escapeshellarg($chromeDest . '/')
        . ' && rm -rf ' . escapeshellarg('/tmp/' . $stageTag)
        . ' && chown -R ' . escapeshellarg(LPC_DEMO_BOX_SITE_USER . ':www-data') . ' ' . escapeshellarg($chromeDest)
    );
}

/** Deploys the shared base chrome plus a profile's own chrome_dir override, if it has one. Idempotent — safe on both create and update. */
function wpb_deploy_profile_chrome(string $domain, array $profile, string $phone = ''): void
{
    wpb_deploy_mu_plugin_dir($domain, __DIR__ . '/../wp-plugin/wp-builder-site');
    if (!empty($profile['chrome_dir'])) {
        wpb_deploy_mu_plugin_dir($domain, $profile['chrome_dir']);
    }
    wpb_clear_astra_demo_leftovers($domain, $phone);
}

/**
 * Astra's own native Footer/Header Builder sections carry real leftover
 * content from whichever Astra starter-template demo was originally
 * imported onto a site (found live 2026-11-27: demo-lawyer.q111.xyz's
 * "injury-accident-lawyer" import left a stale logo image hotlinked to
 * websitedemos.net, a wrong phone number, and sample working hours — none
 * of it this client's real info, none of it something any WP Builder
 * profile field ever set or manages). Not every site has this (confirmed
 * clean on demo-lumina-medspa.q111.xyz, a different starter template), but
 * nothing distinguishes "clean" from "affected" cheaply, so this just
 * clears the known leftover keys unconditionally on every site — a no-op
 * on a site that never had them. The mu-plugin chrome (.wpb-footer) is the
 * only footer that should show real business info, same reasoning as the
 * CSS reset above that hides Astra's native .site-footer/.site-header —
 * these Astra-native HTML zones should render nothing, not something stale.
 */
function wpb_clear_astra_demo_leftovers(string $domain, string $phone = ''): void
{
    $dir = wpb_site_dir($domain);
    $getCmd = wpb_wp_cli($domain, 'option get astra-settings --format=json') . ' 2>/dev/null';
    $r = lpc_demo_box_ssh($getCmd);
    // lpc_demo_box_ssh() merges the local ssh client's own stderr (a real,
    // unconditional "Warning: Permanently added..." host-key line every
    // call, not just the first — StrictHostKeyChecking=no + a null known-
    // hosts file) ahead of the remote command's actual output — found live
    // 2026-11-27 silently breaking this exact json_decode(). Skip to the
    // first '{' rather than trusting $r['output'] is clean JSON on its own.
    $jsonStart = strpos($r['output'], '{');
    $settings = $jsonStart !== false ? json_decode(substr($r['output'], $jsonStart), true) : null;
    if (!is_array($settings)) return; // no astra-settings option at all — nothing to clean

    // footer-copyright-editor added 2026-12-26 — found live carrying a
    // starter-template's own business name/brand ("...Powered by Dental
    // Clinic") on an unrelated real client's site. Already sitting inside
    // .site-footer (hidden via the CSS reset below), but still wrong text
    // sitting in the page source — same "shouldn't exist at all" reasoning
    // as the other three keys, not just a cosmetic quirk.
    $leftoverKeys = ['footer-html-1', 'footer-html-2', 'header-button1-text', 'footer-copyright-editor'];
    $changed = false;
    foreach ($leftoverKeys as $key) {
        if (($settings[$key] ?? '') !== '') {
            $settings[$key] = '';
            $changed = true;
        }
    }

    // header-button1-link-option carries the starter-template's own call
    // button href (found live 2026-12-28 on precisionfoundationspecialists.com:
    // a stale Arkansas number, "tel:4793915511", left over from the original
    // import, sitting in the Astra header builder's mobile-menu call button —
    // completely independent of wpb_phone/the mu-plugin chrome's own phone
    // display, so no amount of updating the registry's `phone` field ever
    // touched it). Unlike the text leftovers above, blanking this would turn
    // a wrong-but-dialable button into a dead one — it's corrected to the
    // real client phone instead, every time this runs, not just cleared.
    if ($phone !== '') {
        $digits = preg_replace('/\D/', '', $phone);
        $wantUrl = 'tel:' . $digits;
        $current = $settings['header-button1-link-option']['url'] ?? '';
        if ($digits !== '' && $current !== $wantUrl) {
            $settings['header-button1-link-option'] = array_merge(
                is_array($settings['header-button1-link-option'] ?? null) ? $settings['header-button1-link-option'] : [],
                ['url' => $wantUrl]
            );
            $changed = true;
        }
    }

    if (!$changed) return;

    // Staged through a file, not inlined as a shell argument — the full
    // option is 200KB+ of nested serialized Customizer data, the same
    // "transfer the bytes, don't fight shell-escaping them" reasoning
    // wpb_upload_photo() already uses for binary uploads.
    $localTmp = tempnam(sys_get_temp_dir(), 'wpb_astra_');
    file_put_contents($localTmp, json_encode($settings));
    $remoteStage = '/tmp/wpb_astra_' . bin2hex(random_bytes(6)) . '.json';
    wpb_scp_to_box($localTmp, $remoteStage);
    unlink($localTmp);

    // Two real bugs found live getting this far, 2026-11-27:
    // 1. scp (as root, lpc_demo_box_ssh()'s own user) lands the staged file
    //    owned root:root, mode 600 — unreadable by `demo`, the user the
    //    wp-cli call runs as via sudo, so without this chmod `cat` fails
    //    (permission denied on stderr) and the update silently no-ops.
    // 2. The full ~215KB value can't go through as a literal command-line
    //    argument via `"$(cat file)"` — `sudo` itself rejects it with
    //    "Argument list too long" before wp-cli ever runs. Piped through
    //    stdin instead (wp-cli reads the value from stdin when none is
    //    given positionally) — stdin has no such size limit.
    $setCmd = 'chmod 644 ' . escapeshellarg($remoteStage) . ' && cat ' . escapeshellarg($remoteStage) . ' | '
            . wpb_wp_cli($domain, 'option update astra-settings --format=json')
            . ' ; rm -f ' . escapeshellarg($remoteStage);
    lpc_demo_box_ssh($setCmd);
}

/** Normalizes raw input through a profile's own normalize callback, then fills in any field defaults it left blank. */
function wpb_normalize_for_profile(array $profile, array $rawInput): array
{
    $d = call_user_func($profile['normalize'], $rawInput);
    foreach ($profile['fields'] as $key => $cfg) {
        if (($d[$key] ?? '') === '' && isset($cfg['default'])) {
            $d[$key] = $cfg['default'];
        }
    }
    return $d;
}

/**
 * Generates one photo via openai_images_generate() and writes it to a local
 * temp file — same bytes-to-file pattern admin/openai_image_generate.php and
 * includes/multisite/image_ai.php already use, just pointed at a fresh temp
 * path instead of a static-site media directory. Returns '' on failure (never
 * fatal — a missing AI photo just means that slot stays empty, same as a
 * site built before this existed).
 */
/**
 * Generation quality/compression/mobile-variant values all reused directly from
 * pluscities_images.php's own proven constants (not re-derived here) — found live, 2026-12-25
 * (PageSpeed Insights): this profile's own old 'high' quality + no mobile variant shipped
 * ~1.3-1.5MB per photo, displayed at ~574px, which alone accounted for ~2.9MB of a ~3.1MB page
 * and was the dominant cause of a 65 Performance score (9.4s LCP). PlusCities' own pipeline
 * already solved this (medium generation quality, a real separate smaller mobile file instead of
 * CSS-scaling one large file down) — reusing it is the real fix, not re-tuning numbers from
 * scratch. Returns [desktopPath, mobilePath] — mobilePath is '' if the source wasn't wide enough
 * to need one.
 */
function wpb_generate_ai_photo(string $prompt): array
{
    require_once __DIR__ . '/pluscities_images.php';
    // 'low' quality, not PLUSCITIES_SERVICE_PHOTO_GEN_QUALITY ('medium') — explicit request
    // 2026-12-25 ("make all these pictures low resolution"/"these can be low quality pictures,
    // they still look good"). Deliberately NOT changed in the shared pluscities_images.php
    // constants: that file is reused fleet-wide by the separate PlusCities system, and this
    // request was specifically about WP Builder's own photos, not every live PlusCities site's.
    // Same $size (dimensions), ~4x cheaper per image, same aspect ratio/srcset pipeline.
    $r = openai_images_generate($prompt, [
        'size' => PLUSCITIES_SERVICE_PHOTO_GEN_SIZE, 'quality' => 'low', 'output_format' => 'webp',
    ]);
    if (empty($r['ok']) || empty($r['bytes'])) {
        error_log('wp_builder: AI photo generation failed: ' . ($r['error'] ?? 'unknown'));
        return ['', ''];
    }
    $raw = tempnam(sys_get_temp_dir(), 'wpb_ai_raw_') . '.webp';
    file_put_contents($raw, $r['bytes']);
    $img = pluscities_load_image_any($raw);
    @unlink($raw);
    if (!$img) return ['', ''];

    $desktop = tempnam(sys_get_temp_dir(), 'wpb_ai_') . '.webp';
    imagewebp($img, $desktop, PLUSCITIES_SERVICE_PHOTO_DESKTOP_QUALITY);

    $mobile = '';
    $w = imagesx($img);
    $h = imagesy($img);
    if ($w > PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH) {
        $mobileW = PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH;
        $mobileH = (int) round($h * ($mobileW / $w));
        $resized = imagescale($img, $mobileW, $mobileH);
        if ($resized) {
            $mobile = tempnam(sys_get_temp_dir(), 'wpb_ai_m_') . '.webp';
            imagewebp($resized, $mobile, PLUSCITIES_SERVICE_PHOTO_MOBILE_QUALITY);
            imagedestroy($resized);
        }
    }
    imagedestroy($img);
    return [$desktop, $mobile];
}

/**
 * Resizes + recompresses an image file in place — found live, 2026-12-25 (PageSpeed Insights):
 * OpenAI's own "high quality" 1536x1024 output was shipping at ~1.3-1.5MB per photo, displayed at
 * only ~574px wide, which alone accounted for ~2.9MB of a ~3.1MB total page weight and was the
 * dominant cause of a 65 Performance score (9.4s LCP). No UI ever displays these above roughly
 * 700px wide on this profile's layouts, so resizing to a max of 1000px (comfortably covers
 * standard + retina at that display width) and recompressing is a real fix, not a quality
 * compromise anyone will actually see. Handles jpeg/png/webp (gif deliberately skipped — animated
 * GIFs break under single-frame resample, and this profile never generates/expects one) and keeps
 * the original format rather than force-converting, so an uploaded PNG logo keeps its
 * transparency. GD only (no Imagick on this box, confirmed before writing this) — silently no-ops
 * if GD or the needed format support isn't available, leaving the original file untouched rather
 * than failing the whole upload over an optimization step.
 */
/** Real on-disk pixel size of a local image file, or [0, 0] if it can't be read — used to reserve the correct aspect-ratio box instead of assuming every photo is the AI pipeline's fixed 1536x1024. */
function wpb_photo_dims(string $path): array
{
    $info = @getimagesize($path);
    return $info ? [(int) $info[0], (int) $info[1]] : [0, 0];
}

function wpb_shrink_photo_in_place(string $path, int $maxWidth = 1000, int $quality = 78): void
{
    $info = @getimagesize($path);
    if (!$info) return;
    $mime = $info['mime'] ?? '';
    $src = match ($mime) {
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
        'image/png'  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
        default => false,
    };
    if (!$src) return;
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w <= $maxWidth) {
        imagedestroy($src);
        return;
    }
    $newW = $maxWidth;
    $newH = (int) round($h * ($maxWidth / $w));
    $dst = imagecreatetruecolor($newW, $newH);
    if ($mime === 'image/png') {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
    match ($mime) {
        'image/webp' => imagewebp($dst, $path, $quality),
        'image/jpeg' => imagejpeg($dst, $path, $quality),
        'image/png'  => imagepng($dst, $path, 6),
        default => null,
    };
    imagedestroy($src);
    imagedestroy($dst);
}

/**
 * Resolves every photo a profile declares: uploads a new file if one was
 * submitted for that slot, else falls back to whatever's already on record
 * (passed in as $existingPhotos — empty on create, since nothing exists yet)
 * — this is what lets an update leave untouched photos alone instead of
 * requiring them to be re-uploaded every time. If neither applies AND the
 * profile's photo config declares an 'ai_prompt' callable, generates one
 * automatically instead of leaving a placeholder site with no photo at all
 * (opt-in per profile/slot — a profile that never sets 'ai_prompt', like
 * pluscities, is completely unaffected).
 */
function wpb_resolve_photos(array $profile, string $domain, array $files, array $d, array $existingPhotos = []): array
{
    $photos = [];
    foreach ($profile['photos'] ?? [] as $shortKey => $pCfg) {
        $fieldName = $pCfg['field'];
        $tmpName = $files[$fieldName]['tmp_name'] ?? '';
        $attachmentId = null;
        if ($tmpName !== '' && is_file($tmpName)) {
            wpb_shrink_photo_in_place($tmpName);
            // A real upload can be any aspect ratio (shrink only caps width, it doesn't crop to
            // 3:2) — probe its actual final size rather than assuming the AI-generated 1536x1024
            // every block used to hardcode, which reserved the wrong aspect-ratio box (a real CLS
            // regression) for any site using its own photos instead of AI generation.
            [$photos[$shortKey . '_w'], $photos[$shortKey . '_h']] = wpb_photo_dims($tmpName);
            $photos[$shortKey] = wpb_upload_photo($domain, $tmpName, $files[$fieldName]['name'] ?? '', $attachmentId);
            $photos[$shortKey . '_id'] = $attachmentId ?? 0;
        } elseif (empty($existingPhotos[$shortKey]) && !empty($pCfg['ai_prompt'])) {
            [$aiPath, $aiMobilePath] = wpb_generate_ai_photo(call_user_func($pCfg['ai_prompt'], $d));
            [$photos[$shortKey . '_w'], $photos[$shortKey . '_h']] = $aiPath !== '' ? wpb_photo_dims($aiPath) : [0, 0];
            $photos[$shortKey] = $aiPath !== '' ? wpb_upload_photo($domain, $aiPath, $shortKey . '-ai.webp', $attachmentId) : '';
            $photos[$shortKey . '_id'] = $attachmentId ?? 0;
            $mobileAttachmentId = null;
            $photos[$shortKey . '_mobile'] = $aiMobilePath !== '' ? wpb_upload_photo($domain, $aiMobilePath, $shortKey . '-ai-mobile.webp', $mobileAttachmentId) : '';
            if ($aiPath !== '') @unlink($aiPath);
            if ($aiMobilePath !== '') @unlink($aiMobilePath);
        } else {
            $photos[$shortKey] = $existingPhotos[$shortKey] ?? '';
            $photos[$shortKey . '_id'] = $existingPhotos[$shortKey . '_id'] ?? 0;
            $photos[$shortKey . '_mobile'] = $existingPhotos[$shortKey . '_mobile'] ?? '';
            $photos[$shortKey . '_w'] = $existingPhotos[$shortKey . '_w'] ?? 0;
            $photos[$shortKey . '_h'] = $existingPhotos[$shortKey . '_h'] ?? 0;
        }
    }
    return $photos;
}

/** Sets blogname plus every wp_option a profile's site_options callback declares. Safe to re-run — every value is just overwritten. */
function wpb_apply_site_options(string $domain, array $profile, array $d, array $photos): string
{
    $siteTitle = isset($profile['site_title']) ? call_user_func($profile['site_title'], $d) : $domain;
    $cmds = [wpb_wp_cli($domain, 'option update blogname ' . escapeshellarg($siteTitle))];
    $siteOptions = isset($profile['site_options']) ? call_user_func($profile['site_options'], $d, $photos) : [];
    foreach ($siteOptions as $k => $v) {
        $cmds[] = is_array($v)
            ? wpb_wp_cli($domain, 'option update ' . escapeshellarg($k) . ' --format=json ' . escapeshellarg(json_encode($v)))
            : wpb_wp_cli($domain, 'option update ' . escapeshellarg($k) . ' ' . escapeshellarg((string) $v));
    }
    lpc_demo_box_ssh(implode(' && ', $cmds));
    return $siteTitle;
}

/**
 * Writes (or rewrites) every page a profile's page_types describe, via the
 * shared insert-or-update-by-slug helper — safe to call repeatedly, which is
 * exactly what makes this one function usable by both create and update.
 * Returns pageKey => post ID.
 */
/**
 * Writes (or updates) one real WP post/page via wp_builder_create_page.php's
 * insert-or-update-by-slug helper — the one place generated content actually
 * crosses onto the box, shared by every static page_type AND the Blog page
 * type's own page + sample posts, so there's exactly one "stage content,
 * scp it, run eval-file, parse the resulting post ID" implementation.
 */
function wpb_write_single_page(string $domain, string $helperRemote, string $slug, string $pageTitle, string $content, string $metaDesc, string $seoTitle, int $parentId, string $postType = 'page', string $category = '', int $thumbnailId = 0): int
{
    $tmpFile = sys_get_temp_dir() . '/wpb_content_' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($tmpFile, $content);
    $remoteTmp = '/tmp/' . basename($tmpFile);
    wpb_scp_to_box($tmpFile, $remoteTmp);
    @unlink($tmpFile);

    $cmd = wpb_wp_cli($domain, 'eval-file ' . escapeshellarg($helperRemote)
            . ' ' . escapeshellarg($slug) . ' ' . escapeshellarg($pageTitle) . ' ' . escapeshellarg($remoteTmp) . ' ' . escapeshellarg($metaDesc) . ' ' . escapeshellarg($seoTitle) . ' ' . escapeshellarg((string) $parentId)
            . ' ' . escapeshellarg($postType) . ' ' . escapeshellarg($category) . ' ' . escapeshellarg((string) $thumbnailId))
        . ' 2>&1 ; rm -f ' . escapeshellarg($remoteTmp);
    $r = lpc_demo_box_ssh($cmd);
    $id = wpb_last_line($r['output']);
    return ctype_digit($id) ? (int) $id : 0;
}

/**
 * Builds the dynamic Blog page: a blank page_for_posts page, plus one seeded
 * sample post per category declared in the page_type's 'samples' callback —
 * reuses the site's own hero photo as every sample post's featured image, so
 * the archive isn't empty-looking at launch without a new upload step.
 */
/**
 * A real post's already-generated photo, if one exists — looked up fresh from WordPress itself
 * (blog posts have no entry in the WP Builder registry the way hero/about/problems photos do).
 * Added 2026-12-25 after a plain heading-text edit silently re-generated (and re-billed) both of
 * a site's real blog-post photos — wpb_write_blog_page() previously had no way to tell "this post
 * already has a real photo" from "this is the first time," so every update regenerated every real
 * post's photo regardless of what actually changed. Returns ['', '', 0, 0, 0] if nothing usable is
 * on record yet. The desktop/mobile dims are hardcoded to the AI pipeline's fixed output size
 * (1536x1024 / 768-wide) rather than probed remotely — true for every photo this function would
 * ever find, since this path only ever reuses a prior AI generation, never a user upload.
 */
function wpb_existing_post_photo(string $domain, string $postSlug): array
{
    $postIdR = lpc_demo_box_ssh(wpb_wp_cli($domain, 'post list --post_type=post --name=' . escapeshellarg($postSlug) . ' --field=ID') . ' 2>&1');
    $postId = wpb_last_line($postIdR['output']);
    if (!ctype_digit($postId) || (int) $postId === 0) return ['', '', 0, 0, 0];

    $thumbR = lpc_demo_box_ssh(wpb_wp_cli($domain, 'post meta get ' . (int) $postId . ' _thumbnail_id') . ' 2>&1');
    $thumbId = wpb_last_line($thumbR['output']);
    if (!ctype_digit($thumbId) || (int) $thumbId === 0) return ['', '', 0, 0, 0];

    $urlR = lpc_demo_box_ssh(wpb_wp_cli($domain, 'post get ' . (int) $thumbId . ' --field=guid') . ' 2>&1');
    $url = wpb_force_https(wpb_last_line($urlR['output']));
    if ($url === '') return ['', '', 0, 0, 0];

    // Can't look this up by an exact --name= match: wpb_upload_photo() stages every file as
    // wpb_photo_{random-hex}_{filename}, and wp media import derives the attachment's own slug
    // from that staged name — so the real post_name is wpb_photo_{hash}_{postSlug}-ai-mobile, a
    // different random hash every upload, not a predictable slug. List and match by suffix instead.
    $mobR = lpc_demo_box_ssh(wpb_wp_cli($domain, 'post list --post_type=attachment --fields=post_name,guid --format=csv') . ' 2>&1');
    $mobileUrl = '';
    foreach (explode("\n", trim($mobR['output'])) as $line) {
        $cols = str_getcsv($line);
        if (count($cols) === 2 && str_ends_with($cols[0], $postSlug . '-ai-mobile')) {
            $mobileUrl = wpb_force_https($cols[1]);
            break;
        }
    }

    return [$url, $mobileUrl, (int) $thumbId, 1536, 1024];
}

function wpb_write_blog_page(string $domain, string $helperRemote, array $pt, array $d, array $photos): int
{
    $slug = $pt['slug'] ?? 'blog';
    $pageTitle = $pt['title'] ?? 'Blog';
    $seoFn = $pt['seo'] ?? null;
    [$seoTitle, $metaDesc] = $seoFn ? call_user_func($seoFn, $d) : [$pageTitle, ''];

    $pageId = wpb_write_single_page($domain, $helperRemote, $slug, $pageTitle, '', $metaDesc, $seoTitle, 0);
    if (!$pageId) {
        error_log('wp_builder: blog page write failed on ' . $domain);
        return 0;
    }
    lpc_demo_box_ssh(wpb_wp_cli($domain, 'option update page_for_posts ' . $pageId));

    // A sample can name an existing site-wide photo slot (e.g. the generic placeholder posts all
    // say 'hero', since there's nothing real to illustrate yet). A REAL post — one with no 'photo'
    // key at all — gets its own fresh AI photo generated from its own title instead, so a hail-
    // damage post doesn't show the generic about-page team photo just because that's what the
    // hero/about/problems cycle happened to land on (found 2026-12-25).
    $samples = !empty($pt['samples']) ? call_user_func($pt['samples'], $d) : [];
    foreach ($samples as $sample) {
        $postSlug = wpb_slug($sample['title']);
        if (!empty($sample['photo'])) {
            $photoKey = $sample['photo'];
            $photoUrl = $photos[$photoKey] ?? ($photos['hero'] ?? '');
            $photoMobileUrl = $photos[$photoKey . '_mobile'] ?? ($photos['hero_mobile'] ?? '');
            $thumbnailId = (int) ($photos[$photoKey . '_id'] ?? $photos['hero_id'] ?? 0);
            $photoW = (int) ($photos[$photoKey . '_w'] ?? $photos['hero_w'] ?? 0);
            $photoH = (int) ($photos[$photoKey . '_h'] ?? $photos['hero_h'] ?? 0);
        } else {
            [$photoUrl, $photoMobileUrl, $thumbnailId, $photoW, $photoH] = wpb_existing_post_photo($domain, $postSlug);
            if ($photoUrl === '') {
                // "Depict the specific scenario" (not just "illustrate the title" generically) added
                // 2026-12-25 after a storm/hail-damage post came back as a generic water-extraction
                // photo with no hail, storm, or damage visible at all -- technically "about" the right
                // niche but not actually recognizable as that post's own topic. Naming the concrete
                // visual elements a reader would expect (the damage itself, not just a technician)
                // gets a much closer match than leaving that inference to the model.
                $prompt = 'Photorealistic professional photograph depicting the specific scenario described by '
                    . 'this blog post title: "' . $sample['title'] . '" (a ' . strtolower($d['niche']) . ' topic). '
                    . 'Show the actual damage, condition, or situation the title refers to, not just a generic '
                    . 'technician at work -- a reader should recognize this exact topic from the image alone. '
                    . 'A technician may be present performing hands-on work, no visible text, logos, or '
                    . 'signage, natural lighting, high quality commercial photography style, 3:2 landscape '
                    . 'composition.';
                [$aiPath, $aiMobilePath] = wpb_generate_ai_photo($prompt);
                [$photoW, $photoH] = $aiPath !== '' ? wpb_photo_dims($aiPath) : [0, 0];
                $attachmentId = null;
                $photoUrl = $aiPath !== '' ? wpb_upload_photo($domain, $aiPath, $postSlug . '-ai.webp', $attachmentId) : ($photos['hero'] ?? '');
                $thumbnailId = (int) ($attachmentId ?? ($photos['hero_id'] ?? 0));
                $mobileAttachmentId = null;
                $photoMobileUrl = $aiMobilePath !== '' ? wpb_upload_photo($domain, $aiMobilePath, $postSlug . '-ai-mobile.webp', $mobileAttachmentId) : ($photos['hero_mobile'] ?? '');
                if ($aiPath !== '') @unlink($aiPath);
                if ($aiMobilePath !== '') @unlink($aiMobilePath);
            }
        }
        // Embedded directly in the post body (not just set as the featured-image attachment)
        // so the photo is guaranteed visible in the post content itself regardless of whether
        // the active theme/template even renders a featured image above the content.
        $body = $photoUrl !== '' ? wpb_image($photoUrl, $sample['title'], '', $photoW, $photoH, '', $photoMobileUrl) : '';
        foreach ((array) ($sample['paragraphs'] ?? [$sample['body'] ?? '']) as $para) {
            if ($para !== '') $body .= wpb_paragraph($para);
        }
        // Every post was previously written with a blank SEO title/meta description (found
        // 2026-12-25 auditing real pages) — fell back to WordPress's own raw "{title} – {site}"
        // title format and no description at all, unlike every other page this tool writes.
        // Derived from the post's own first real paragraph rather than left blank or guessed.
        $firstPara = (string) (($sample['paragraphs'] ?? [$sample['body'] ?? ''])[0] ?? '');
        $metaDesc = strlen($firstPara) > 155 ? rtrim(substr($firstPara, 0, 155), " \t\n") . '...' : $firstPara;
        $seoTitle = $sample['title'] . ' | ' . $d['business_name'];
        wpb_write_single_page($domain, $helperRemote, $postSlug, $sample['title'], $body, $metaDesc, $seoTitle, 0, 'post', $sample['category'], $thumbnailId);
    }

    return $pageId;
}

function wpb_write_profile_pages(string $profileKey, array $profile, string $domain, array $d, array $photos): array
{
    $helperRemote = '/tmp/wpb_page_helper_' . bin2hex(random_bytes(6)) . '.php';
    wpb_scp_to_box(__DIR__ . '/wp_builder_create_page.php', $helperRemote);

    $pageIds = [];
    foreach ($profile['page_types'] as $pageKey => $pt) {
        if (!empty($pt['dynamic'])) {
            $id = wpb_write_blog_page($domain, $helperRemote, $pt, $d, $photos);
            if ($id) $pageIds[$pageKey] = $id;
            continue;
        }

        $ctx = ['photos' => $photos, 'page' => $pageKey, 'domain' => $domain];
        $content = '';
        foreach ($pt['blocks'] as $blockKey) {
            $fn = wpb_get_block($profileKey, $blockKey);
            if ($fn) {
                $content .= call_user_func($fn, $d, $ctx);
            }
        }
        $seoFn = $pt['seo'] ?? null;
        [$title, $metaDesc] = $seoFn ? call_user_func($seoFn, $d) : [$pt['title'] ?? $pageKey, ''];
        $slug = $pt['slug'] ?? $pageKey;
        $pageTitle = $pt['title'] ?? ucfirst($pageKey);
        // A page_type can nest under another by naming its page_type key as 'parent'
        // (e.g. a niche page under 'industries') — resolved from pages already
        // written this same run, so the parent must be declared earlier in
        // page_types than its children.
        $parentId = !empty($pt['parent']) ? ($pageIds[$pt['parent']] ?? 0) : 0;

        $id = wpb_write_single_page($domain, $helperRemote, $slug, $pageTitle, $content, $metaDesc, $title, $parentId);
        if ($id) {
            $pageIds[$pageKey] = $id;
        } else {
            error_log('wp_builder: page write failed for ' . $pageKey . ' on ' . $domain);
        }
    }

    lpc_demo_box_ssh('rm -f ' . escapeshellarg($helperRemote));
    return $pageIds;
}

/** Makes a profile's declared home_page the site's static front page. Cheap and idempotent, so it's run after every write, not just the first. */
function wpb_set_home_page(string $domain, array $profile, array $pageIds): void
{
    if (empty($profile['home_page']) || empty($pageIds[$profile['home_page']])) {
        return;
    }
    $homeId = $pageIds[$profile['home_page']];
    lpc_demo_box_ssh(
        wpb_wp_cli($domain, 'option update show_on_front page')
        . ' && ' . wpb_wp_cli($domain, 'option update page_on_front ' . (int) $homeId)
    );
}

/**
 * The create flow: clone the blank seed (reusing lpc_demo_create_site's
 * proven vhost+clone+search-replace steps), then run through the same
 * shared steps wpb_update_site() uses.
 */
function wpb_create_site(string $profileKey, string $domain, array $rawInput, array $files, string $cloneFromNiche = '', string $theme = 'astra'): array
{
    $profile = wpb_get_profile($profileKey);
    if (!$profile) {
        return ['ok' => false, 'message' => "Unknown profile: $profileKey"];
    }
    foreach ($profile['fields'] as $key => $cfg) {
        if (!empty($cfg['required']) && trim((string) ($rawInput[$key] ?? '')) === '' && empty($cfg['default'])) {
            return ['ok' => false, 'message' => "Missing required field: $key"];
        }
    }

    // Astra, 2026-11-26: the most common free WP theme among real agencies,
    // already sitting in the golden image's wp-content/themes/ (confirmed via
    // `wp theme list` before wiring this — lpc_demo_create_site()'s $theme
    // param already did a real `wp theme activate`, it just never had a
    // caller pass anything). Every WP Builder site gets real theme chrome
    // instead of whatever the seed happened to have active, not just this one.
    // $theme defaults to 'astra' so every existing caller is unaffected;
    // 2026-11-28 added a real param (rather than a second hardcoded literal)
    // once a second theme (GeneratePress) was needed for genuine template
    // diversity across the fleet — both already sit in the golden image's
    // wp-content/themes/ alongside Kadence/OceanWP/Blocksy/Neve, confirmed
    // live via `wp theme list` before reusing this, same as Astra originally.
    //
    // $cloneFromNiche lets a caller start from an existing demo site's WP
    // install instead of the generic blank seed (added 2026-11-27, converting
    // demo-lawyer.q111.xyz into the starting point for a new insurance-agency
    // demo) — same clone mechanism either way, just a different source.
    $create = lpc_demo_create_site($domain, $cloneFromNiche !== '' ? $cloneFromNiche : WPB_SEED_NICHE, $theme);
    if (!$create['ok']) {
        return $create;
    }

    // The seed clone carries the "Demo Site Back Link" badge (internal-only,
    // its own docblock says "Never ship this on a real client site") — any
    // profile building something real, not an internal rehearsal site, opts
    // out of it here.
    if (!empty($profile['strip_internal_badges'])) {
        lpc_demo_box_ssh('rm -f ' . escapeshellarg(wpb_site_dir($domain) . '/wp-content/mu-plugins/demo-site-back-link.php'));
    }

    // Wipe the seed's own leftover pages before writing this profile's own.
    lpc_demo_box_ssh(wpb_wp_cli($domain, 'post delete $(' . wpb_wp_cli($domain, 'post list --post_type=page --format=ids') . ') --force') . ' 2>&1');

    wpb_ensure_https_siteurl($domain);
    wpb_clear_stray_custom_css($domain);
    $d = wpb_normalize_for_profile($profile, $rawInput);
    wpb_deploy_profile_chrome($domain, $profile, (string) ($d['phone'] ?? ''));
    $photos = wpb_resolve_photos($profile, $domain, $files, $d);
    $siteTitle = wpb_apply_site_options($domain, $profile, $d, $photos);
    $pageIds = wpb_write_profile_pages($profileKey, $profile, $domain, $d, $photos);
    wpb_set_home_page($domain, $profile, $pageIds);

    $registryEntry = $rawInput;
    $registryEntry['profile'] = $profileKey;
    $registryEntry['business_name'] = $d['business_name'] ?? $siteTitle;
    foreach ($photos as $shortKey => $url) {
        $registryEntry[$shortKey . '_photo_url'] = $url;
    }
    wpb_registry_save($domain, $registryEntry);

    return ['ok' => true, 'message' => 'Created ' . $domain . ' with ' . count($pageIds) . ' of ' . count($profile['page_types']) . ' pages'];
}

/**
 * The update flow: regenerate an existing site's pages/options/chrome from
 * its stored profile and merged inputs, writing everything IN PLACE — no
 * vhost touch, no fresh clone, no photo re-upload unless a new file is
 * actually submitted. This is the exact same set of steps wpb_create_site()
 * uses after its own clone step, just pointed at a site that already exists.
 */
function wpb_update_site(string $domain, array $rawInput, array $files): array
{
    $existing = wpb_registry()[$domain] ?? null;
    if (!$existing) {
        return ['ok' => false, 'message' => "No WP Builder record for $domain — use Create instead."];
    }
    $profileKey = $existing['profile'] ?? 'local-business';
    $profile = wpb_get_profile($profileKey);
    if (!$profile) {
        return ['ok' => false, 'message' => "Unknown profile: $profileKey"];
    }

    // Blank fields in the submitted form keep whatever was already on record.
    $merged = $existing;
    foreach (array_keys($profile['fields']) as $key) {
        if (trim((string) ($rawInput[$key] ?? '')) !== '') {
            $merged[$key] = $rawInput[$key];
        }
    }

    $existingPhotos = [];
    foreach (array_keys($profile['photos'] ?? []) as $shortKey) {
        $existingPhotos[$shortKey] = wpb_force_https($existing[$shortKey . '_photo_url'] ?? '');
        $existingPhotos[$shortKey . '_mobile'] = wpb_force_https($existing[$shortKey . '_mobile_photo_url'] ?? '');
        // Legacy sites updated before this field existed have no stored dims — (int) on null/''
        // from the ?? '' default is still a safe 0, same "unknown, omit the attribute" meaning
        // wpb_image() already gives a [0,0] pair.
        $existingPhotos[$shortKey . '_w'] = (int) ($existing[$shortKey . '_w_photo_url'] ?? 0);
        $existingPhotos[$shortKey . '_h'] = (int) ($existing[$shortKey . '_h_photo_url'] ?? 0);
    }

    $d = wpb_normalize_for_profile($profile, $merged);
    wpb_deploy_profile_chrome($domain, $profile, (string) ($d['phone'] ?? ''));
    // Same strip_internal_badges check wpb_create_site() runs — but that one only ever fires at
    // clone time, so any site created before this check existed (or before its profile opted in)
    // never got cleaned up. Found 2026-12-25: this exact badge, linking to the real internal admin
    // host, was live on multiple real production domains, not just rehearsal ones. Re-checked on
    // every update now, not just creation, so an existing site fixes itself the next time it's
    // touched instead of needing a separate one-off cleanup pass.
    if (!empty($profile['strip_internal_badges'])) {
        lpc_demo_box_ssh('rm -f ' . escapeshellarg(wpb_site_dir($domain) . '/wp-content/mu-plugins/demo-site-back-link.php'));
    }
    // Same http:// siteurl/guid bug as the badge above — re-run unconditionally (not gated by a
    // profile flag, since every profile is affected) so any site fixes itself on its next touch.
    wpb_ensure_https_siteurl($domain);
    wpb_clear_stray_custom_css($domain);
    $photos = wpb_resolve_photos($profile, $domain, $files, $d, $existingPhotos);
    $siteTitle = wpb_apply_site_options($domain, $profile, $d, $photos);
    $pageIds = wpb_write_profile_pages($profileKey, $profile, $domain, $d, $photos);
    wpb_set_home_page($domain, $profile, $pageIds);

    $registryEntry = $merged;
    $registryEntry['profile'] = $profileKey;
    $registryEntry['business_name'] = $d['business_name'] ?? $siteTitle;
    foreach ($photos as $shortKey => $url) {
        $registryEntry[$shortKey . '_photo_url'] = $url;
    }
    wpb_registry_save($domain, $registryEntry);

    return ['ok' => true, 'message' => 'Updated ' . $domain . ' (' . count($pageIds) . ' of ' . count($profile['page_types']) . ' pages)'];
}

function wpb_delete_site(string $domain): array
{
    $r = lpc_demo_delete_site($domain);
    if ($r['ok']) {
        wpb_registry_delete($domain);
    }
    return $r;
}

/**
 * Points a real custom domain's own DNS (not Cloudflare) at this demo box, via
 * the same Namecheap module Site Factory already uses for its own fleet
 * (admin/infra/lib/registrar.php) — a thin wrapper, not a second
 * implementation, so this stays the one place WP Builder talks to a
 * registrar. A manual, explicit action (a button on the site's own row), not
 * run automatically on create — repointing a real domain's DNS shouldn't be
 * a side effect of just building a placeholder site.
 */
function wpb_point_dns_at_box(string $domain): array
{
    $cfg = infra_registrar_config('namecheap');
    if (empty($cfg['api_key'])) {
        return ['ok' => false, 'message' => 'No Namecheap API credentials configured'];
    }
    $root = infra_reg_namecheap_set_a_record($domain, '@', LPC_DEMO_BOX_HOST, $cfg);
    $www = infra_reg_namecheap_set_a_record($domain, 'www', LPC_DEMO_BOX_HOST, $cfg);
    $ok = $root['ok'] && $www['ok'];
    return ['ok' => $ok, 'message' => $root['message'] . '; ' . $www['message']];
}

/**
 * Issues a real Let's Encrypt cert for a custom domain already pointed at
 * this box — via Hestia's own v-add-letsencrypt-domain, the same API this
 * tool already uses for every other Hestia action (lpc_demo_box_hestia_server()/
 * hestia_api(), see includes/lpc_demo_box.php). No Cloudflare involved, since
 * these domains use Namecheap's own DNS directly (wpb_point_dns_at_box()),
 * not a Cloudflare-proxied setup — so a real HTTP-01 challenge against this
 * box is the right fit here, not the Origin-CA pattern Site Factory uses for
 * its Cloudflare-fronted fleet.
 *
 * Checks DNS is actually resolving here FIRST — Let's Encrypt's HTTP-01
 * challenge fails outright if it isn't, and this is a single attempt with no
 * retry, so it's cheap to avoid a guaranteed failed call.
 */
function wpb_issue_ssl_cert(string $domain): array
{
    $resolved = gethostbyname($domain);
    if ($resolved !== LPC_DEMO_BOX_HOST) {
        return ['ok' => false, 'message' => "DNS for $domain doesn't point here yet (currently resolves to $resolved) — point DNS first and wait for it to propagate."];
    }

    $server = lpc_demo_box_hestia_server();
    $r = hestia_api($server, 'v-add-letsencrypt-domain', [LPC_DEMO_BOX_SITE_USER, $domain]);
    if (!$r['ok']) {
        return ['ok' => false, 'message' => 'v-add-letsencrypt-domain: ' . $r['message']];
    }
    hestia_api($server, 'v-restart-web');
    return ['ok' => true, 'message' => "SSL certificate issued for $domain"];
}

// Every profile registers itself on include — new ones just need a new file here.
foreach (glob(__DIR__ . '/wp_builder_profiles/*.php') as $profileFile) {
    require_once $profileFile;
}
