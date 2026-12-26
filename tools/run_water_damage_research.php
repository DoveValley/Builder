<?php
/**
 * One-off driver: "Research selected cities" for every real client in the
 * water-damage-restoration niche (0/19 target cities had any researched fact
 * card at all — Niche Library audit, 2026-12-26). Same
 * pluscities_research_launch() the admin panel's own button calls, just
 * invoked directly for all 4 real clients in one go. qa-test-co-b/
 * qa-test-co-2 (carrollton-tx/allen-tx) are QA fixtures, not real clients —
 * deliberately excluded, no real business behind them to spend real research
 * calls on.
 */
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$clients = [
    'meade-restoration',
    'clearwater-restoration-pros',
    'dsi-professional-restoration',
    'lonestar-restoration',
];

foreach ($clients as $clientId) {
    $client = json_decode(file_get_contents(BASE_DIR . "/pluscities_clients/$clientId.json"), true);
    $cityIds = array_column($client['target_cities'] ?? [], 'city_id');
    if (!$cityIds) {
        echo "$clientId: no target cities, skipping\n";
        continue;
    }
    $r = pluscities_research_launch($clientId, $cityIds, 'auto', false, 'system:research');
    echo "$clientId: " . count($cityIds) . " cities -> " . ($r['started'] ? "started run {$r['run_id']}" : "NOT started — {$r['msg']}") . "\n";
}
