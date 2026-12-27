<?php
/**
 * includes/pluscities_service_photo_cli.php — one-photo worker process,
 * launched N-at-once by pluscities_generate_service_photos_concurrently()
 * (includes/pluscities_images.php). Calls pluscities_generate_service_photo_
 * file() only — generates the image and saves it under niche_default_images/
 * with its own unique filename, never touches the niche blueprint. The
 * parent applies every resulting path to the niche in one serial save
 * afterward, same reasoning as every other "workers compute, parent writes"
 * split this session (block regeneration, research) — except this one is
 * simpler, since there's no shared database row at risk, only the niche
 * blueprint's own single JSON file if workers tried to update it directly.
 *
 * Usage: php pluscities_service_photo_cli.php <niche_id> <service_slug> <block_type> <base64_prompt>
 * (prompt is base64-encoded to avoid shell-escaping free text through proc_open args)
 * Prints exactly one line of JSON: {"service_slug":"...","block_type":"...","ok":bool,"msg":"...","path":"..."}
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$nicheId    = (string) ($argv[1] ?? '');
$serviceSlug = (string) ($argv[2] ?? '');
$blockType  = (string) ($argv[3] ?? '');
$promptB64  = (string) ($argv[4] ?? '');
$prompt     = base64_decode($promptB64, true) ?: '';

if ($nicheId === '' || $serviceSlug === '' || $blockType === '' || $prompt === '') {
    echo json_encode(['service_slug' => $serviceSlug, 'block_type' => $blockType, 'ok' => false, 'msg' => 'Missing argument.', 'path' => '']) . "\n";
    exit(1);
}

try {
    $result = pluscities_generate_service_photo_file($nicheId, $serviceSlug, $blockType, $prompt);
    echo json_encode([
        'service_slug' => $serviceSlug, 'block_type' => $blockType,
        'ok' => $result['ok'], 'msg' => $result['msg'], 'path' => $result['path'],
    ]) . "\n";
} catch (\Throwable $e) {
    echo json_encode(['service_slug' => $serviceSlug, 'block_type' => $blockType, 'ok' => false, 'msg' => 'Unexpected error: ' . $e->getMessage(), 'path' => '']) . "\n";
}
