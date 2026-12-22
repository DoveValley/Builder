<?php
/**
 * admin/pluscities_reviews_export.php — GET, streams one client's reviews
 * (every city) as CSV. Read-only, no CSRF (same reasoning admin/sales_
 * export.php's own GET export uses — nothing is mutated). The 'id' column
 * round-trips through admin/pluscities_reviews_save.php's import_csv action:
 * re-uploading this same export updates reviews in place instead of
 * duplicating them, matched by that id.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    http_response_code(403); exit('Forbidden');
}

$clientId = trim((string) ($_GET['client_id'] ?? ''));
if (!$clientId || !pluscities_actor_can_access_client($clientId)) {
    http_response_code(404); exit('Client not found');
}
$client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $clientId . '.json'), true);
if (!$client) { http_response_code(404); exit('Client not found'); }

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $clientId . '_reviews_' . gmdate('Ymd_His') . '.csv"');

$out = fopen('php://output', 'w');
$columns = ['id', 'city_id', 'text', 'author', 'rating', 'source'];
fputcsv($out, $columns);
foreach (($client['reviews_by_city'] ?? []) as $cityId => $reviews) {
    foreach ($reviews as $rev) {
        $row = $rev;
        $row['city_id'] = $cityId;
        fputcsv($out, array_map(fn($c) => $row[$c] ?? '', $columns));
    }
}
fclose($out);
