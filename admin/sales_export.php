<?php
/**
 * admin/sales_export.php — GET, streams the currently-filtered sales_prospects
 * rows as CSV. Read-only, no CSRF needed (same reasoning admin's other GET
 * exports use — nothing is mutated).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    http_response_code(403); exit('Forbidden');
}

$filters = [
    'niche'         => trim((string) ($_GET['niche'] ?? '')),
    'state'         => trim((string) ($_GET['state'] ?? '')),
    'status'        => array_values(array_filter(array_map(fn($v) => trim((string) $v), (array) ($_GET['status'] ?? [])), fn($v) => $v !== '')),
    'is_wordpress'  => trim((string) ($_GET['is_wordpress'] ?? '')),
    'min_dr'        => trim((string) ($_GET['min_dr'] ?? '')),
    'min_reviews'   => trim((string) ($_GET['min_reviews'] ?? '')),
    'keyword_match' => trim((string) ($_GET['keyword_match'] ?? '')),
    'domain'        => trim((string) ($_GET['domain'] ?? '')),
    'has_facebook'  => trim((string) ($_GET['has_facebook'] ?? '')),
    'has_bbb'       => trim((string) ($_GET['has_bbb'] ?? '')),
    'has_rank'      => trim((string) ($_GET['has_rank'] ?? '')),
    'clone_flag'    => trim((string) ($_GET['clone_flag'] ?? '')),
    'service_relevance' => trim((string) ($_GET['service_relevance'] ?? '')),
    'service_focus' => trim((string) ($_GET['service_focus'] ?? '')),
    'google_ads_flag' => trim((string) ($_GET['google_ads_flag'] ?? '')),
    'sort'          => trim((string) ($_GET['sort'] ?? '')),
    'dir'           => trim((string) ($_GET['dir'] ?? '')),
];
$rows = sales_list_prospects(array_filter($filters));

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="sales_prospects_' . gmdate('Ymd_His') . '.csv"');

$out = fopen('php://output', 'w');
$columns = ['id', 'business_name', 'phone', 'domain', 'website_url', 'niche', 'niche_keyword', 'city', 'state',
    'office_cities', 'google_rating', 'google_review_count', 'is_wordpress', 'sitemap_url_count', 'domain_rank',
    'bbb_rating', 'bbb_url', 'bbb_accredited', 'facebook_url',
    'homepage_keyword', 'homepage_keyword_match', 'clone_flag', 'clone_detail',
    'service_relevance', 'service_relevance_detail', 'service_focus', 'service_focus_detail',
    'google_ads_flag', 'google_ads_detail',
    'status', 'notes', 'found_at', 'last_checked_at'];
fputcsv($out, $columns);
foreach ($rows as $row) {
    fputcsv($out, array_map(fn($c) => $row[$c] ?? '', $columns));
}
fclose($out);
