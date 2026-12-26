<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$businessName = 'Apex Dental Institute';
$domain       = 'apexdentalinstitute.com';
$agencyId     = 'scotts-agency';
$nicheId      = 'dental-practice';
$hubAddress   = 'Raleigh, NC'; // no real office -- city-level only, confirmed with Scott, never a fabricated street address
$hubPhone     = '555-0100'; // placeholder, matches the WP Builder site -- needs a real/CTM number before go-live

$cities = ['raleigh-nc', 'durham-nc', 'cary-nc', 'apex-nc', 'chapel-hill-nc', 'wake-forest-nc', 'garner-nc', 'holly-springs-nc', 'morrisville-nc'];

$niche = pluscities_niche_resolved($nicheId);
if (!$niche) { fwrite(STDERR, "Unknown niche: $nicheId\n"); exit(1); }
$services = array_column($niche['services'] ?? [], 'slug');
if (!$services) { fwrite(STDERR, "Niche has no services.\n"); exit(1); }

foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
    $existing = json_decode((string) file_get_contents($f), true);
    if ($existing && strcasecmp(trim((string) ($existing['domain'] ?? '')), $domain) === 0) {
        fwrite(STDERR, "Domain already used by client: " . ($existing['client_id'] ?? '?') . "\n");
        exit(1);
    }
}

$clientId = slugify($businessName) ?: 'client';
$base = $clientId; $i = 2;
while (file_exists(PLUSCITIES_CLIENTS_DIR . $clientId . '.json')) { $clientId = $base . '-' . $i; $i++; }

$client = [
    'client_id'      => $clientId,
    'agency_id'      => $agencyId,
    'niche_id'       => $nicheId,
    'domain'         => $domain,
    'site_rev'       => 0,
    'plugin_rev'     => 0,
    'plugin_version' => '',
    'last_seen_at'   => '',
    'class_prefix'   => 'lpc-' . preg_replace('/[^a-z0-9]/', '', strtolower($clientId)),
    'radius_minutes' => 30,
    'identity' => [
        'business_name' => $businessName,
        'hubs' => [['address' => $hubAddress, 'phone' => $hubPhone]],
    ],
    'licenses' => [],
    'years_in_business' => null,
    'hours' => ['mon_fri' => '', 'sat' => '', 'sun' => ''],
    'banned_phrases'  => [],
    'photos_by_city'  => [],
    'reviews_by_city' => [],
    'price_ranges'    => null,
    'billing' => ['tier' => '50', 'custom_override' => null],
    'requires_client_approval' => false,
    'status' => 'active',
    'canceled_at' => null,
    'services' => $services,
    'target_cities' => [], // bulk job below populates this as each city's first page is created
    'url_base_path' => 'service-area',
    'branding' => [
        'logo_url' => '', 'brand_color' => '',
        'accent_override' => null, 'dark_override' => null,
        'detected_accent' => null, 'detected_dark' => null, 'colors_detected_at' => null,
    ],
    'images' => [],
    'hub_content' => [
        'top_text' => '', 'footer_text' => '',
        'hub_city_format' => 'simple', 'hub_city_format_custom' => '',
    ],
];

pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

if (!is_dir(PLUSCITIES_CLIENTS_SECRETS_DIR)) mkdir(PLUSCITIES_CLIENTS_SECRETS_DIR, 0775, true);
$apiKey = bin2hex(random_bytes(20));
file_put_contents(PLUSCITIES_CLIENTS_SECRETS_DIR . $clientId . '.txt', $apiKey);

pluscities_log_event('cli:build_script', 'create_client', 'client:' . $clientId, '');

echo "Created client '$clientId' for domain $domain, niche $nicheId, " . count($cities) . " cities x " . count($services) . " services.\n";
echo "API key: $apiKey\n";

$launch = pluscities_bulk_create_pages_launch($clientId, $cities, $services, 20, 'cli:build_script', []);
echo "Bulk page build launched: " . json_encode($launch) . "\n";
