<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/openai_images.php';

$nicheId = 'commercial-printing';
$dir = BASE_DIR . '/niche_default_images/' . $nicheId . '/';
if (!is_dir($dir)) mkdir($dir, 0775, true);

$noBrand = 'No logos, no brand names, no visible text or signage of any kind. No people in the frame. Photorealistic, professional commercial photography style, natural lighting, clean and trustworthy composition.';

$heroPrompt = "A realistic photo of a modern commercial printing press floor -- a large offset printing press mid-run with clean printed sheets visible, in a well-lit, orderly industrial print shop. $noBrand";

$servicePrompts = [
    'commercial-printing' => "A realistic photo of a modern commercial printing press floor with printed sheets stacked neatly, conveying a professional large-scale print shop. $noBrand",
    'brochure-printing' => "A realistic photo of a neat stack of tri-fold brochures with blank/abstract placeholder graphic patterns (no real text or logos) fanned out on a clean table in a print shop. $noBrand",
    'flyer-printing' => "A realistic photo of a crisp stack of single-sheet flyers with blank/abstract placeholder graphic patterns (no real text or logos) coming off a printer, in a clean print shop. $noBrand",
    'catalog-printing' => "A realistic photo of a few thick, bound product catalogs with blank/abstract placeholder covers stacked on a table in a print shop. $noBrand",
    'direct-mail-printing' => "A realistic photo of a direct mail processing area -- postcards and envelopes with blank/abstract placeholder designs organized in trays, ready for mail sorting. $noBrand",
    'magazine-printing' => "A realistic photo of a few glossy, saddle-stitched magazines with blank/abstract placeholder covers fanned out on a table in a print shop. $noBrand",
    'bindery-finishing' => "A realistic photo of commercial bindery equipment -- a saddle-stitcher or perfect binder mid-operation with bound booklets visible, in a clean industrial print shop. $noBrand",
];

$niche = pluscities_niche_load($nicheId);
if (!$niche) { fwrite(STDERR, "Niche not found.\n"); exit(1); }

// Hero image slot (niche-level, shared fallback across every client until they upload their own).
$r = openai_images_generate($heroPrompt, ['size' => '1536x1024', 'quality' => 'medium', 'output_format' => 'webp', 'n' => 1]);
if (!$r['ok']) {
    fwrite(STDERR, "FAILED [hero]: {$r['error']}\n");
} else {
    $filename = $nicheId . '_hero_' . substr(md5('hero' . microtime()), 0, 6) . '.webp';
    $path = $dir . $filename;
    file_put_contents($path, $r['bytes']);
    $niche['image_slots'] = [[
        'slot_id' => 'hero',
        'label' => 'Hero',
        'width' => 1536,
        'height' => 1024,
        'default_image_path' => 'niche_default_images/' . $nicheId . '/' . $filename,
    ]];
    echo "OK [hero] -> $path\n";
}

foreach ($niche['services'] as &$svc) {
    $slug = $svc['slug'];
    if (!isset($servicePrompts[$slug])) continue;

    $r = openai_images_generate($servicePrompts[$slug], [
        'size' => '1536x1024',
        'quality' => 'medium',
        'output_format' => 'webp',
        'n' => 1,
    ]);

    if (!$r['ok']) {
        fwrite(STDERR, "FAILED [$slug]: {$r['error']}\n");
        continue;
    }

    $filename = $nicheId . '_svc_' . $slug . '_' . substr(md5($slug . microtime()), 0, 6) . '.webp';
    $path = $dir . $filename;
    if (file_put_contents($path, $r['bytes']) === false) {
        fwrite(STDERR, "Generated OK but could not save file for [$slug]\n");
        continue;
    }

    $svc['photo'] = ['default_image_path' => 'niche_default_images/' . $nicheId . '/' . $filename];
    echo "OK [$slug] -> $path\n";
}
unset($svc);

pluscities_niche_save($nicheId, $niche);
echo "Saved niche with updated images.\n";
