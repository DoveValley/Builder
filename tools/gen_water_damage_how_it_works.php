<?php
/**
 * How-it-works diagrams for all 11 water-damage-restoration services (0/11
 * before this ran) — the last piece of the septic-parity pass (see
 * tools/gen_water_damage_service_photos.php and tools/build_water_damage_
 * block_quality.php, same session). 'how_it_works' is now in this niche's
 * happy_path_service_blocks, so these actually render on every page instead
 * of silently never showing. Same no-demographic-specification /
 * low-quality-is-fine discipline as the hero/overview photos.
 */
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/openai_images.php';

$nicheId = 'water-damage-restoration';
$niche = pluscities_niche_load($nicheId);
if (!$niche) { fwrite(STDERR, "Niche not found.\n"); exit(1); }

$noBrand = 'No logos, no brand names, no text or signage of any kind, no visible uniform branding. No people in the frame.';
$dir = BASE_DIR . '/niche_default_images/' . $nicheId . '/';
if (!is_dir($dir)) mkdir($dir, 0775, true);

foreach ($niche['services'] as &$svc) {
    $prompt = "A simple, clean explanatory diagram or illustration showing how {$svc['label']} works, "
        . "in a professional style appropriate to a water damage restoration business. $noBrand";

    $r = openai_images_generate($prompt, ['size' => '1536x1024', 'quality' => 'low', 'output_format' => 'webp', 'n' => 1]);
    if (!$r['ok']) {
        fwrite(STDERR, "FAILED [{$svc['slug']}]: {$r['error']}\n");
        continue;
    }
    $filename = $nicheId . '_svc_how_it_works_' . $svc['slug'] . '_' . substr(md5($svc['slug'] . microtime()), 0, 6) . '.webp';
    $path = $dir . $filename;
    if (file_put_contents($path, $r['bytes']) === false) {
        fwrite(STDERR, "Generated OK but could not save file for [{$svc['slug']}]\n");
        continue;
    }
    $svc['photos']['how_it_works']['default_image_path'] = 'niche_default_images/' . $nicheId . '/' . $filename;
    echo "OK [{$svc['slug']}] -> $path\n";
}
unset($svc);

pluscities_niche_save($nicheId, $niche);
echo "Saved niche with how_it_works diagrams.\n";
