<?php
/**
 * includes/pluscities_images.php — image resolution and client-branding for
 * one niche image slot (e.g. "hero"). Mirrors Pic Drop's proven slot/pair
 * pattern (docs/pic-drop-image-management.md), adapted to this engine's
 * client-reused-everywhere model rather than Site Factory's per-domain one,
 * and deliberately simplified for a customer-facing screen (no scopes/pairs/
 * propagation vocabulary exposed anywhere — see admin/pluscities_photos.php).
 *
 * Resolution order per slot, simple on purpose: the client's own real upload
 * (if set) > a client-branded version of the niche default (generated once,
 * cached, reused on every page for that client — logo/color come from the
 * client's own branding fields) > the plain niche default (no branding
 * input set yet). Never a byte-identical-match propagation across clients —
 * the exact incident Pic Drop's own docs warn about; this engine doesn't
 * have that mechanism at all, so it can't recur here.
 *
 * Branding mechanism, chosen after checking what the shared OpenAI module
 * actually supports: openai_images_edit() takes ONE reference image + a text
 * prompt — it can't reliably reproduce an exact uploaded logo file painted
 * onto a photo (the model redraws from a text description, not a second
 * reference image). So color comes from the AI edit (a text-promptable,
 * plausible task); the real logo is composited afterward via plain GD as a
 * small corner badge — pixel-perfect, cheap, no reproduction risk.
 */

require_once __DIR__ . '/openai_images.php';

/**
 * The one standard spec for every AI-generated service photo, platform-wide
 * — added 2026-12-22 after Scott asked to standardize size/resolution/
 * mobile handling, same request Site Factory's Pic Drop system already
 * solved once (docs/pic-drop-image-management.md). Borrowed directly from
 * its proven lessons rather than re-deriving them: declare a fixed ratio up
 * front (Pic Drop's own post-mortem — 196/218 slots went off-ratio from
 * inferring "whatever's already there" instead), desktop webp quality 82 /
 * mobile 80 (its already-tuned numbers, not a new guess), and a REAL
 * separate smaller file for mobile — not just CSS scaling the same large
 * file down, which still downloads the full desktop payload on a phone.
 * Every niche/block/service combo uses these same 3 constants; nothing
 * about a specific niche should ever override them — that's the point.
 */
const PLUSCITIES_SERVICE_PHOTO_GEN_SIZE = '1536x1024'; // 3:2, OpenAI's own landscape option closest to this ratio
const PLUSCITIES_SERVICE_PHOTO_GEN_QUALITY = 'medium';
const PLUSCITIES_SERVICE_PHOTO_STYLE_SUFFIX = ' Photorealistic, professional stock photography style, natural '
    . 'daylight, clean and trustworthy presentation, no visible text, logos, or writing anywhere in the image, '
    . '3:2 landscape composition.';
const PLUSCITIES_SERVICE_PHOTO_DESKTOP_QUALITY = 82; // matches Pic Drop's own already-tuned desktop webp quality
const PLUSCITIES_SERVICE_PHOTO_MOBILE_QUALITY = 80;  // matches Pic Drop's own already-tuned mobile webp quality
const PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH = 1080;  // real separate file, not the desktop file scaled by CSS
// was 768 until 2026-12-27: on a high-DPR phone a 100vw hero needs
// ~1050-1100 real px, so 768 made the srcset's density math reject the
// mobile candidate and silently fall back to the full 1536w desktop file.

/** The client's own real URL for a slot, if they've uploaded one — the
 *  top of the resolution order, checked first. Stored exactly as
 *  save_uploaded_file() returned it: a full site-root-relative URL
 *  (e.g. "/pluscities_uploads/xxx.webp"), ready to use as-is. */
function pluscities_client_image_url(array $client, string $slot_id): ?string
{
    return $client['images'][$slot_id]['uploaded_path'] ?? null;
}

/**
 * Resolves the final image URL for one slot — the only function a renderer
 * should ever call; it never needs to know whether that's the client's own
 * photo, a branded default, or the plain niche default.
 */
function pluscities_resolve_image_url(array $client, array $niche, string $slot_id): ?string
{
    $uploaded = pluscities_client_image_url($client, $slot_id);
    if ($uploaded) return $uploaded;

    $brandedPath = $client['images'][$slot_id]['branded_cache_path'] ?? null;
    if ($brandedPath && file_exists(PLUSCITIES_UPLOADS_DIR . $brandedPath)) {
        return PLUSCITIES_UPLOADS_URL . $brandedPath;
    }

    foreach ($niche['image_slots'] ?? [] as $slot) {
        if ($slot['slot_id'] === $slot_id) {
            return $slot['default_image_path'] ? '/' . ltrim($slot['default_image_path'], '/') : null;
        }
    }
    return null;
}

/**
 * Same priority chain as pluscities_resolve_image_url() above, but scoped to
 * one SERVICE's own photo (docs/pluscities-niche-to-page-architecture.md)
 * instead of a niche-wide image_slots[] entry — a completely separate,
 * parallel mechanism (one service's photo has nothing to propagate or stay
 * in sync with; no pairs, no scopes). A client's own upload/branding for
 * this service uses the synthetic slot id "{block_type}__{service_key}" so
 * it never collides with a real niche-wide slot of the same name.
 *
 * Generalized 2026-12-22 from a Hero-only mechanism (the slot id used to be
 * hardcoded "hero__{service_key}") so any future block that wants a per-
 * service photo reuses this exact same function/storage instead of a new
 * parallel one being built each time — $block_type defaults to 'hero' so
 * every existing call site keeps working unchanged. The niche-side default
 * still reads the ORIGINAL singular services[].photo field for 'hero'
 * specifically (real data already exists there for foundation-repair's 10
 * services) — a new block type's default would live under
 * services[].photos[block_type] instead, checked first, so existing hero
 * data is never silently orphaned by this change.
 *
 * Returns null — NOT the niche-wide default — when nothing service-specific
 * is set; the niche-wide fallback is the CALLER's job (see the Hero block's
 * render case), so this function's contract stays a clean, single-purpose
 * "does this exact service have its own photo for this block" lookup.
 */
function pluscities_resolve_service_image_url(array $client, array $niche, string $service_key, string $block_type = 'hero'): ?string
{
    $slotId = $block_type . '__' . $service_key;
    $uploaded = pluscities_client_image_url($client, $slotId);
    if ($uploaded) return $uploaded;

    $brandedPath = $client['images'][$slotId]['branded_cache_path'] ?? null;
    if ($brandedPath && file_exists(PLUSCITIES_UPLOADS_DIR . $brandedPath)) {
        return PLUSCITIES_UPLOADS_URL . $brandedPath;
    }

    foreach ($niche['services'] ?? [] as $svc) {
        if (($svc['slug'] ?? '') === $service_key) {
            $p = $svc['photos'][$block_type]['default_image_path'] ?? '';
            if ($p === '' && $block_type === 'hero') $p = $svc['photo']['default_image_path'] ?? '';
            return $p ? '/' . ltrim($p, '/') : null;
        }
    }
    return null;
}

/**
 * The real default photo PATH for one service's block (no client/upload/
 * branding layered on top) — the plain niche-authored default, same backward-
 * compatible lookup pluscities_resolve_service_image_url() uses internally.
 * Factored out so the Photos tab and pluscities_generate_branded_image() both
 * ask "what's the niche's own default for this service+block" the same way,
 * without duplicating the legacy-fallback rule in two places.
 */
function pluscities_service_default_image_path(array $niche, string $service_key, string $block_type = 'hero'): string
{
    foreach ($niche['services'] ?? [] as $svc) {
        if (($svc['slug'] ?? '') !== $service_key) continue;
        $p = $svc['photos'][$block_type]['default_image_path'] ?? '';
        if ($p === '' && $block_type === 'hero') $p = $svc['photo']['default_image_path'] ?? '';
        return $p;
    }
    return '';
}

/**
 * Generates (or regenerates) the client-branded version of one slot's niche
 * default — recolor via AI edit, then composite the client's real logo as a
 * corner badge. Runs ONCE per client per slot, cached; callers check the
 * cache file via pluscities_resolve_image_url() first so this never re-runs
 * on every page view.
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_generate_branded_image(string $client_id, array $niche, string $slot_id): array
{
    $clientFile = PLUSCITIES_CLIENTS_DIR . $client_id . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if (!$client) return ['ok' => false, 'msg' => 'Client not found.'];

    // A per-service slot id ("{block_type}__{service_key}", see
    // pluscities_resolve_service_image_url()'s own doc comment) reads its
    // default a different way than a plain niche-wide image_slots entry —
    // same two sources pluscities_service_default_image_path() already
    // reconciles for the render path, reused here so branding never drifts
    // from what actually renders.
    if (str_contains($slot_id, '__')) {
        [$blockType, $serviceKey] = explode('__', $slot_id, 2);
        $defaultRelPath = pluscities_service_default_image_path($niche, $serviceKey, $blockType);
        if ($defaultRelPath === '') return ['ok' => false, 'msg' => 'This service has no default image for that block yet.'];
    } else {
        $slot = null;
        foreach ($niche['image_slots'] ?? [] as $s) if ($s['slot_id'] === $slot_id) { $slot = $s; break; }
        if (!$slot || !$slot['default_image_path']) return ['ok' => false, 'msg' => 'This niche has no default image for that slot.'];
        $defaultRelPath = $slot['default_image_path'];
    }

    $defaultPath = BASE_DIR . '/' . ltrim($defaultRelPath, '/');
    if (!file_exists($defaultPath)) return ['ok' => false, 'msg' => 'Niche default image file is missing.'];

    $brandColor = trim((string) ($client['branding']['brand_color'] ?? ''));
    $workingPath = $defaultPath;
    $tmpRecolor = null;

    // Step 1 — AI recolor, only if a brand color was actually set. No color
    // set means there's nothing useful to ask the model to change, so this
    // step is skipped rather than running a pointless (and billed) edit.
    if ($brandColor !== '') {
        $prompt = 'Change the color of the technician\'s uniform/shirt to ' . $brandColor
            . '. Keep everything else in the photo exactly the same — same pose, background, '
            . 'equipment, lighting. Do not add any text or logos.';
        $result = openai_images_edit($prompt, $defaultPath, ['size' => '1536x1024', 'quality' => 'medium']);
        if ($result['ok']) {
            $tmpRecolor = tempnam(sys_get_temp_dir(), 'pcimg_') . '.' . ($result['format'] ?: 'png');
            file_put_contents($tmpRecolor, $result['bytes']);
            $workingPath = $tmpRecolor;
        }
        // A failed recolor falls through to the plain default rather than
        // failing the whole branding pass — a logo badge on the unbranded
        // default is still better than nothing.
    }

    // Step 2 — composite the real logo as a corner badge, if one exists.
    // logo_url is stored exactly as save_uploaded_file() returned it — a full
    // site-root-relative URL — so the disk path is just BASE_DIR + that URL.
    $logoPath = trim((string) ($client['branding']['logo_url'] ?? ''));
    $finalPath = $workingPath;
    if ($logoPath !== '') {
        $realLogoPath = BASE_DIR . $logoPath;
        if (file_exists($realLogoPath)) {
            $composited = pluscities_composite_logo_badge($workingPath, $realLogoPath);
            if ($composited) $finalPath = $composited;
        }
    }

    if (!is_dir(PLUSCITIES_UPLOADS_DIR)) mkdir(PLUSCITIES_UPLOADS_DIR, 0775, true);
    $cacheRel = 'branded/' . $client_id . '_' . $slot_id . '_' . substr(md5($brandColor . $logoPath), 0, 8) . '.webp';
    $cacheAbs = PLUSCITIES_UPLOADS_DIR . $cacheRel;
    if (!is_dir(dirname($cacheAbs))) mkdir(dirname($cacheAbs), 0775, true);

    $img = pluscities_load_image_any($finalPath);
    if (!$img) return ['ok' => false, 'msg' => 'Could not process the branded image.'];
    imagewebp($img, $cacheAbs, 85);
    imagedestroy($img);

    if ($tmpRecolor && file_exists($tmpRecolor)) unlink($tmpRecolor);
    if ($finalPath !== $workingPath && file_exists($finalPath)) unlink($finalPath);

    $client['images'][$slot_id]['branded_cache_path'] = $cacheRel;
    pluscities_atomic_write_json($clientFile, $client);
    return ['ok' => true, 'msg' => ''];
}

/** Loads a JPEG/PNG/WebP file into a GD resource regardless of which one it is. */
function pluscities_load_image_any(string $path)
{
    $info = @getimagesize($path);
    if (!$info) return false;
    return match ($info['mime']) {
        'image/png'  => imagecreatefrompng($path),
        'image/webp' => imagecreatefromwebp($path),
        'image/jpeg' => imagecreatefromjpeg($path),
        default => false,
    };
}

/** Composites a real logo file onto the bottom-right corner of a photo —
 *  plain GD, no AI involved, so the logo is always pixel-accurate. Returns a
 *  temp file path, or null on failure (caller falls back to the unbadged photo). */
function pluscities_composite_logo_badge(string $photoPath, string $logoPath): ?string
{
    $photo = pluscities_load_image_any($photoPath);
    $logo  = pluscities_load_image_any($logoPath);
    if (!$photo || !$logo) return null;

    $photoW = imagesx($photo); $photoH = imagesy($photo);
    $logoW  = imagesx($logo);  $logoH  = imagesy($logo);

    // Logo badge is sized relative to the photo — about 18% of the photo's
    // width, never larger, so a huge uploaded logo file doesn't dominate the
    // photo it's supposed to just be a mark on.
    $targetW = (int) round($photoW * 0.18);
    $targetH = (int) round($targetW * ($logoH / $logoW));
    $padding = (int) round($photoW * 0.03);

    imagesavealpha($logo, true);
    imagecopyresampled(
        $photo, $logo,
        $photoW - $targetW - $padding, $photoH - $targetH - $padding, 0, 0,
        $targetW, $targetH, $logoW, $logoH
    );

    $tmp = tempnam(sys_get_temp_dir(), 'pcbadge_') . '.png';
    imagepng($photo, $tmp);
    imagedestroy($photo);
    imagedestroy($logo);
    return $tmp;
}

/**
 * Writes a real, separate, smaller sibling file next to an already-saved
 * photo — same purpose as Pic Drop's img_write_mobile_variant(), reused
 * here rather than re-invented: a phone should download a genuinely
 * smaller file, not the same desktop-sized image merely scaled down by
 * CSS. Naming convention: "{name}.webp" -> "{name}-mobile.webp", sitting
 * right next to the original so pluscities_service_photo_srcset() below
 * can find it with a plain string check, no extra lookup/registry needed.
 * Skips writing (returns false) if the source is already narrower than the
 * target — never upscale, same rule Pic Drop's own version follows.
 */
function pluscities_write_mobile_photo_variant(string $absPath): bool
{
    $img = pluscities_load_image_any($absPath);
    if (!$img) return false;
    $w = imagesx($img); $h = imagesy($img);
    if ($w <= PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH) { imagedestroy($img); return false; }

    $mobileW = PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH;
    $mobileH = (int) round($h * ($mobileW / $w));
    $resized = imagescale($img, $mobileW, $mobileH);
    imagedestroy($img);
    if (!$resized) return false;

    $mobilePath = preg_replace('/\.webp$/i', '-mobile.webp', $absPath);
    $ok = imagewebp($resized, $mobilePath, PLUSCITIES_SERVICE_PHOTO_MOBILE_QUALITY);
    imagedestroy($resized);
    return (bool) $ok;
}

/**
 * Builds the srcset/sizes attribute pair for an already-resolved photo URL,
 * if a mobile variant sibling exists on disk — same auto-detect-by-sibling
 * approach as Pic Drop's img_srcset() (zero migration cost: a photo with no
 * mobile sibling yet just renders as a plain src, no error). $relPath is
 * the SITE-RELATIVE path (e.g. "niche_default_images/x/y.webp") so the
 * disk check and the URL stay in sync without a second resolve step.
 *
 * @return array{srcset:string, sizes:string} both '' when no sibling exists
 */
function pluscities_service_photo_srcset(string $relPath): array
{
    $absPath = BASE_DIR . '/' . ltrim($relPath, '/');
    $mobileAbs = preg_replace('/\.webp$/i', '-mobile.webp', $absPath);
    if (!file_exists($mobileAbs)) return ['srcset' => '', 'sizes' => ''];

    $mobileRel = preg_replace('/\.webp$/i', '-mobile.webp', $relPath);
    $desktopUrl = PLUSCITIES_PUBLIC_BASE . '/' . ltrim($relPath, '/');
    $mobileUrl  = PLUSCITIES_PUBLIC_BASE . '/' . ltrim($mobileRel, '/');
    return [
        'srcset' => $mobileUrl . ' ' . PLUSCITIES_SERVICE_PHOTO_MOBILE_WIDTH . 'w, ' . $desktopUrl . ' 1536w',
        'sizes'  => '(max-width: 720px) 100vw, 50vw',
    ];
}

/**
 * The one real, standardized way to generate a service's default photo —
 * consolidates two ad-hoc one-off scripts written earlier the same session
 * into a single reusable function, so every future niche/block/service
 * uses the exact same size/quality/style/mobile-variant pipeline instead of
 * someone hand-typing the same constants again (and inevitably drifting).
 * Saves the desktop file, writes its mobile sibling, and updates the
 * niche's own blueprint — the one write path admin/pluscities_niches.php's
 * upload grid and any future "AI-generate a niche default" admin action
 * should both call, rather than each re-implementing this.
 *
 * For block_type 'hero' specifically, also mirrors the path into the
 * legacy singular services[].photo field (not just services[].photos.hero)
 * — the older per-service upload grid on the Niche Library screen still
 * reads/writes that field directly; keeping both in sync means that screen
 * stays accurate rather than silently going stale once this function
 * becomes the normal way new hero photos get set.
 *
 * @return array{ok:bool,msg:string,path:string}
 */
/**
 * The generate+save-file half of pluscities_ensure_service_photo() below,
 * pulled out on its own 2026-12-27 for pluscities_service_photo_cli.php's
 * parallel workers — this part is safe to run concurrently (every call
 * writes its own uniquely-named file, nothing shared to collide on). What
 * ISN'T safe to run concurrently is the OTHER half (updating the niche
 * blueprint's services[] array and saving the whole niche file back) — that
 * does a full read-modify-write of one shared JSON file, so N workers each
 * doing their own load-modify-save would silently lose all but the last
 * writer's update. Callers that generate many photos at once should call
 * THIS function in parallel, then apply every resulting path to the niche
 * in ONE serial pass (see pluscities_generate_service_photos_concurrently()).
 */
function pluscities_generate_service_photo_file(string $niche_id, string $service_slug, string $block_type, string $scene_prompt): array
{
    $result = openai_images_generate($scene_prompt . PLUSCITIES_SERVICE_PHOTO_STYLE_SUFFIX, [
        'size' => PLUSCITIES_SERVICE_PHOTO_GEN_SIZE, 'quality' => PLUSCITIES_SERVICE_PHOTO_GEN_QUALITY,
    ]);
    if (!$result['ok']) return ['ok' => false, 'msg' => $result['error'], 'path' => ''];

    $tmp = tempnam(sys_get_temp_dir(), 'pcimg_') . '.' . ($result['format'] ?: 'png');
    file_put_contents($tmp, $result['bytes']);
    $img = pluscities_load_image_any($tmp);
    if (!$img) { unlink($tmp); return ['ok' => false, 'msg' => 'Could not process the generated image.', 'path' => '']; }

    $destDir = BASE_DIR . "/niche_default_images/$niche_id/";
    if (!is_dir($destDir)) mkdir($destDir, 0775, true);
    $fname = "{$niche_id}_svc_{$service_slug}_{$block_type}_" . time() . '_' . substr(md5($block_type . $service_slug . microtime()), 0, 6) . '.webp';
    $absPath = $destDir . $fname;
    imagewebp($img, $absPath, PLUSCITIES_SERVICE_PHOTO_DESKTOP_QUALITY);
    imagedestroy($img);
    unlink($tmp);

    pluscities_write_mobile_photo_variant($absPath);

    return ['ok' => true, 'msg' => '', 'path' => "niche_default_images/$niche_id/$fname"];
}

function pluscities_ensure_service_photo(string $niche_id, string $service_slug, string $block_type, string $scene_prompt): array
{
    $niche = pluscities_niche_load($niche_id);
    if (!$niche) return ['ok' => false, 'msg' => 'Niche not found.', 'path' => ''];

    $found = false;
    foreach ($niche['services'] as $svc) if (($svc['slug'] ?? '') === $service_slug) { $found = true; break; }
    if (!$found) return ['ok' => false, 'msg' => 'Service not found in this niche.', 'path' => ''];

    $result = pluscities_generate_service_photo_file($niche_id, $service_slug, $block_type, $scene_prompt);
    if (!$result['ok']) return $result;
    $relPath = $result['path'];

    foreach ($niche['services'] as &$svc) {
        if ($svc['slug'] === $service_slug) {
            $svc['photos'][$block_type]['default_image_path'] = $relPath;
            if ($block_type === 'hero') $svc['photo']['default_image_path'] = $relPath;
            break;
        }
    }
    unset($svc);
    pluscities_niche_save($niche_id, $niche);
    return ['ok' => true, 'msg' => '', 'path' => $relPath];
}

/**
 * Generates several service photos/diagrams at once, up to $concurrency real
 * OS processes in parallel, instead of one after another — added 2026-12-27
 * after a 10-image foundation-repair diagram batch took several minutes
 * run sequentially. Same "workers compute, parent writes" split proven for
 * block regeneration and research: each worker only generates+saves its own
 * image file (nothing shared, zero collision risk there), and this function
 * applies every resulting path to the niche blueprint in ONE load-modify-
 * save at the end — doing that part per-worker would risk N concurrent
 * read-modify-writes to the same niche JSON file silently losing all but
 * the last one's update.
 *
 * $jobs: array of ['service_slug' => string, 'block_type' => string, 'prompt' => string]
 * @return array<string, array{ok:bool,msg:string,path:string}> keyed by "service_slug:block_type"
 */
function pluscities_generate_service_photos_concurrently(string $niche_id, array $jobs, int $concurrency = 5): array
{
    $results = [];
    $queue = array_values($jobs);
    $running = [];
    $script = __DIR__ . '/pluscities_service_photo_cli.php';

    $launch = function (array $job) use (&$running, $script, $niche_id) {
        $cmd = [PHP_BINARY, $script, $niche_id, $job['service_slug'], $job['block_type'], base64_encode($job['prompt'])];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            $running[] = ['job' => $job, 'proc' => null, 'pipes' => null, 'buf' => '', 'dead' => true];
            return;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[] = ['job' => $job, 'proc' => $proc, 'pipes' => $pipes, 'buf' => '', 'dead' => false];
    };

    while (count($running) < $concurrency && $queue) $launch(array_shift($queue));

    while ($running) {
        foreach ($running as $k => &$r) {
            $key = $r['job']['service_slug'] . ':' . $r['job']['block_type'];
            if ($r['dead']) {
                $results[$key] = ['ok' => false, 'msg' => 'Could not spawn worker process.', 'path' => ''];
                unset($running[$k]);
                if ($queue) $launch(array_shift($queue));
                continue;
            }
            do { $e = @fread($r['pipes'][2], 8192); } while ($e !== false && $e !== '');
            $chunk = @fread($r['pipes'][1], 8192);
            if ($chunk !== false && $chunk !== '') $r['buf'] .= $chunk;
            $status = proc_get_status($r['proc']);
            if (!$status['running']) {
                $chunk = @fread($r['pipes'][1], 8192);
                if ($chunk !== false) $r['buf'] .= $chunk;
                fclose($r['pipes'][1]); fclose($r['pipes'][2]);
                proc_close($r['proc']);
                $parsed = json_decode(trim($r['buf']), true);
                $results[$key] = is_array($parsed)
                    ? ['ok' => (bool) ($parsed['ok'] ?? false), 'msg' => (string) ($parsed['msg'] ?? ''), 'path' => (string) ($parsed['path'] ?? '')]
                    : ['ok' => false, 'msg' => 'Worker produced no usable output.', 'path' => ''];
                unset($running[$k]);
                if ($queue) $launch(array_shift($queue));
            }
        }
        usleep(50000);
    }

    // One serial load-modify-save applying every successful result — see
    // this function's own doc comment for why this can't happen per-worker.
    $niche = pluscities_niche_load($niche_id);
    if ($niche) {
        $changed = false;
        foreach ($jobs as $job) {
            $key = $job['service_slug'] . ':' . $job['block_type'];
            $r = $results[$key] ?? null;
            if (!$r || !$r['ok']) continue;
            foreach ($niche['services'] as &$svc) {
                if ($svc['slug'] === $job['service_slug']) {
                    $svc['photos'][$job['block_type']]['default_image_path'] = $r['path'];
                    if ($job['block_type'] === 'hero') $svc['photo']['default_image_path'] = $r['path'];
                    $changed = true;
                    break;
                }
            }
            unset($svc);
        }
        if ($changed) pluscities_niche_save($niche_id, $niche);
    }

    return $results;
}
