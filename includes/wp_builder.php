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

function wpb_site_dir(string $domain): string
{
    return '/home/' . LPC_DEMO_BOX_SITE_USER . '/web/' . $domain . '/public_html';
}

function wpb_wp_cli(string $domain, string $args): string
{
    return 'sudo -u ' . escapeshellarg(LPC_DEMO_BOX_SITE_USER) . ' php ' . escapeshellarg(wpb_site_dir($domain) . '/wp-cli.phar')
        . ' ' . $args . ' --path=' . escapeshellarg(wpb_site_dir($domain));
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
    return wpb_last_line($urlR['output']);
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
function wpb_deploy_profile_chrome(string $domain, array $profile): void
{
    wpb_deploy_mu_plugin_dir($domain, __DIR__ . '/../wp-plugin/wp-builder-site');
    if (!empty($profile['chrome_dir'])) {
        wpb_deploy_mu_plugin_dir($domain, $profile['chrome_dir']);
    }
    wpb_clear_astra_demo_leftovers($domain);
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
function wpb_clear_astra_demo_leftovers(string $domain): void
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

    $leftoverKeys = ['footer-html-1', 'footer-html-2', 'header-button1-text'];
    $changed = false;
    foreach ($leftoverKeys as $key) {
        if (($settings[$key] ?? '') !== '') {
            $settings[$key] = '';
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
function wpb_generate_ai_photo(string $prompt): string
{
    $r = openai_images_generate($prompt, ['size' => '1536x1024', 'quality' => 'high', 'output_format' => 'webp']);
    if (empty($r['ok']) || empty($r['bytes'])) {
        error_log('wp_builder: AI photo generation failed: ' . ($r['error'] ?? 'unknown'));
        return '';
    }
    $tmp = tempnam(sys_get_temp_dir(), 'wpb_ai_') . '.webp';
    file_put_contents($tmp, $r['bytes']);
    return $tmp;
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
            $photos[$shortKey] = wpb_upload_photo($domain, $tmpName, $files[$fieldName]['name'] ?? '', $attachmentId);
            $photos[$shortKey . '_id'] = $attachmentId ?? 0;
        } elseif (empty($existingPhotos[$shortKey]) && !empty($pCfg['ai_prompt'])) {
            $aiPath = wpb_generate_ai_photo(call_user_func($pCfg['ai_prompt'], $d));
            $photos[$shortKey] = $aiPath !== '' ? wpb_upload_photo($domain, $aiPath, $shortKey . '-ai.webp', $attachmentId) : '';
            $photos[$shortKey . '_id'] = $attachmentId ?? 0;
            if ($aiPath !== '') @unlink($aiPath);
        } else {
            $photos[$shortKey] = $existingPhotos[$shortKey] ?? '';
            $photos[$shortKey . '_id'] = $existingPhotos[$shortKey . '_id'] ?? 0;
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

    $heroId = (int) ($photos['hero_id'] ?? 0);
    $samples = !empty($pt['samples']) ? call_user_func($pt['samples'], $d) : [];
    foreach ($samples as $sample) {
        $postSlug = wpb_slug($sample['title']);
        wpb_write_single_page($domain, $helperRemote, $postSlug, $sample['title'], wpb_paragraph($sample['body']), '', '', 0, 'post', $sample['category'], $heroId);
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

        $ctx = ['photos' => $photos, 'page' => $pageKey];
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

    $d = wpb_normalize_for_profile($profile, $rawInput);
    wpb_deploy_profile_chrome($domain, $profile);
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
        $existingPhotos[$shortKey] = $existing[$shortKey . '_photo_url'] ?? '';
    }

    $d = wpb_normalize_for_profile($profile, $merged);
    wpb_deploy_profile_chrome($domain, $profile);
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
