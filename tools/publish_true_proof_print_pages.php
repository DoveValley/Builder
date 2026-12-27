<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$clientId = 'true-proof-print';
$actor = 'cli:build_script';

$db = pluscities_db();
$pageIds = array_column(
    $db->query("SELECT page_id FROM pages WHERE client_id = " . $db->quote($clientId) . " ORDER BY city_id, service_key")->fetchAll(PDO::FETCH_ASSOC),
    'page_id'
);

foreach ($pageIds as $pageId) {
    pluscities_run_validator($pageId);
    $a = pluscities_approve_page($pageId, $actor, 'super_admin');
    if (empty($a['ok'])) {
        echo "$pageId: APPROVE FAIL -- " . json_encode($a) . "\n";
        continue;
    }
    $p = pluscities_publish_page($pageId, $actor, 'super_admin');
    echo "$pageId: " . (!empty($p['ok']) ? 'LIVE' : 'PUBLISH FAIL -- ' . json_encode($p)) . "\n";
}
