<?php
/**
 * One-off photo build for the water-damage-restoration niche (0/11 services
 * had a photo before this ran — found during the Niche Library audit,
 * 2026-12-26). Two photos per service, same split Scott asked for going
 * forward: 'hero' = a technician performing the work the service's own
 * primary keyword describes; 'overview' = a technician and a customer in a
 * friendly conversation, shown on the live "Overview" block
 * (pluscities_writer.php already calls pluscities_render_block_photo_html()
 * with block_type='overview' for every service page — this just gives it
 * real content instead of falling back to the niche-wide generic default).
 * Both saved at quality 'low' per explicit instruction — same $ per image
 * regardless of size, and plenty good for this use.
 */
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/openai_images.php';

$nicheId = 'water-damage-restoration';
$niche = pluscities_niche_load($nicheId);
if (!$niche) { fwrite(STDERR, "Niche not found.\n"); exit(1); }

// No demographic specification (race/ethnicity/gender/age) in any prompt —
// standing rule. "Natural, unposed" matches the recent WP Builder photo
// style decision (less-posed AI people shots).
$noBrand = 'No logos, no brand names, no text or signage of any kind, no visible uniform branding.';
$style   = 'Natural, unposed, candid-feeling — not a staged photo-op. Do not specify or imply the race, ethnicity, gender, or age of anyone in the photo.';

$heroAction = [
    'water-damage-restoration'  => 'using a water extraction wand and portable extractor on a soaked carpet or floor',
    'fire-damage-restoration'   => 'assessing and clearing charred, fire-damaged debris from a room',
    'smoke-damage-cleaning'     => 'wiping soot and smoke residue from a wall or ceiling with cleaning equipment',
    'mold-remediation'          => 'in protective coveralls and a respirator, treating a mold-affected wall with remediation equipment',
    'sewage-cleanup'            => 'in full protective gear, cleaning up a sewage-affected area with specialized equipment',
    'basement-waterproofing'    => 'applying waterproofing sealant to a basement wall',
    'storm-damage-restoration'  => 'inspecting and tarping storm-damaged roofing or exterior siding',
    'burst-pipe-cleanup'        => 'shutting off a water valve and cleaning up water from a burst pipe',
    'water-damage-inspection'   => 'using a moisture meter to inspect a wall or floor for water damage',
    'toilet-overflow-cleanup'   => 'cleaning up and sanitizing a bathroom floor after a toilet overflow',
    'crawl-space-encapsulation' => 'installing a vapor barrier in a crawl space',
];

$dir = BASE_DIR . '/niche_default_images/' . $nicheId . '/';
if (!is_dir($dir)) mkdir($dir, 0775, true);

$opts = ['size' => '1536x1024', 'quality' => 'low', 'output_format' => 'webp', 'n' => 1];

foreach ($niche['services'] as &$svc) {
    $slug = $svc['slug'];
    $action = $heroAction[$slug] ?? ('performing ' . $svc['label']);

    $jobs = [
        'hero' => "A realistic, softly lit photo of a restoration technician $action, in a professional "
            . "setting appropriate to a water damage restoration business. $style $noBrand",
        'overview' => "A realistic, softly lit photo of a restoration technician and a homeowner customer having "
            . "a friendly, reassuring conversation about the {$svc['label']} work being done in their home. "
            . "$style $noBrand",
    ];

    foreach ($jobs as $blockType => $prompt) {
        $r = openai_images_generate($prompt, $opts);
        if (!$r['ok']) {
            fwrite(STDERR, "FAILED [$slug/$blockType]: {$r['error']}\n");
            continue;
        }
        $filename = $nicheId . '_svc_' . $blockType . '_' . $slug . '_' . substr(md5($slug . $blockType . microtime()), 0, 6) . '.webp';
        $path = $dir . $filename;
        if (file_put_contents($path, $r['bytes']) === false) {
            fwrite(STDERR, "Generated OK but could not save file for [$slug/$blockType]\n");
            continue;
        }
        $svc['photos'][$blockType]['default_image_path'] = 'niche_default_images/' . $nicheId . '/' . $filename;
        echo "OK [$slug/$blockType] -> $path\n";
    }
}
unset($svc);

pluscities_niche_save($nicheId, $niche);
echo "Saved niche with updated service photos.\n";
