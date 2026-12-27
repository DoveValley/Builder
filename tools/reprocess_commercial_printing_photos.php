<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/pluscities_images.php';

$dir = BASE_DIR . '/niche_default_images/commercial-printing/';
$files = glob($dir . '*.webp');

foreach ($files as $path) {
    if (str_ends_with($path, '-mobile.webp')) continue; // don't reprocess an already-derived mobile file

    $before = filesize($path);
    $img = pluscities_load_image_any($path);
    if (!$img) { echo basename($path) . ": could not load, skipped\n"; continue; }

    $w = imagesx($img); $h = imagesy($img);
    imagewebp($img, $path, PLUSCITIES_SERVICE_PHOTO_DESKTOP_QUALITY);
    $after = filesize($path);

    $mobileOk = pluscities_write_mobile_photo_variant($path);
    imagedestroy($img);

    echo basename($path) . ": {$w}x{$h}, " . round($before/1024) . "KB -> " . round($after/1024) . "KB"
        . ($mobileOk ? " (+ mobile variant)" : " (no mobile variant needed)") . "\n";
}
