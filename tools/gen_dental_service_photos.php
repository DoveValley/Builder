<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/openai_images.php';

$nicheId = 'dental-practice';
$dir = BASE_DIR . '/niche_default_images/' . $nicheId . '/';
if (!is_dir($dir)) mkdir($dir, 0775, true);

$noBrand = 'No logos, no brand names, no text or signage of any kind, no visible uniform branding. No people in the frame.';

$prompts = [
    'dental-implants' => "A realistic, softly lit close-up photo of a titanium dental implant model (post, abutment, and crown) displayed on a clean surface in a modern dental office. Professional, clinical, calm atmosphere. $noBrand",
    'all-on-4-dental-implants' => "A realistic, softly lit photo of a full dental arch implant model (all-on-4 style full-arch prosthetic) displayed on a clean surface in a modern dental office. Professional, clinical atmosphere. $noBrand",
    'implant-supported-dentures' => "A realistic, softly lit photo of an implant-supported denture (snap-in overdenture) prosthetic displayed on a clean surface in a modern dental office. Professional, clinical atmosphere. $noBrand",
    'emergency-dental' => "A realistic, softly lit photo of a clean, modern dental treatment room with equipment ready, conveying prompt availability for urgent care. Professional, calm, reassuring atmosphere. $noBrand",
];

$niche = pluscities_niche_load($nicheId);
if (!$niche) { fwrite(STDERR, "Niche not found.\n"); exit(1); }

foreach ($niche['services'] as &$svc) {
    $slug = $svc['slug'];
    if (!isset($prompts[$slug])) continue;

    $r = openai_images_generate($prompts[$slug], [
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
echo "Saved niche with updated service photos.\n";
