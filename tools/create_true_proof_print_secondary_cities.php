<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$clientId = 'true-proof-print';
$nicheId = 'commercial-printing';
$mainService = 'commercial-printing';
$actor = 'cli:build_script';

$cities = ['broken-arrow-ok', 'owasso-ok', 'jenks-ok', 'bixby-ok', 'sand-springs-ok', 'sapulpa-ok', 'claremore-ok', 'glenpool-ok'];

$niche = pluscities_niche_resolved($nicheId);
$cityPicks = $niche['happy_path_city_blocks'] ?? [];
$servicePicks = $niche['happy_path_service_blocks'] ?? [];

foreach ($cities as $cityId) {
    $r = pluscities_create_page($clientId, $cityId, $mainService, $cityPicks, $servicePicks, $actor);
    echo "$cityId: " . json_encode($r) . "\n";
}
