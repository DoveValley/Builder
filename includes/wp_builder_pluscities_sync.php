<?php
/**
 * includes/wp_builder_pluscities_sync.php — keeps a WP Builder site's own
 * chrome (wpb_business_name/wpb_city/wpb_services and the generic pages
 * that reference them inline) in sync with whichever PlusCities client is
 * actually delivered to that domain.
 *
 * A WP Builder site's identity fields are only ever set once, at creation —
 * repointing the site to a different PlusCities client today means pasting
 * a new API key into the delivery plugin's settings page, which has no way
 * to reach back into this site's wp_options. That's why a repointed demo
 * can show one business's name in the delivery-plugin content and a
 * different one in the WP Builder chrome around it (confirmed live on
 * demo-foundationrepairco.q111.xyz: footer said "Cornerstone Foundation
 * Repair" / "Highland Village" while the PlusCities-delivered page content
 * was for client "test7" / Keller, TX — see
 * docs/pluscities-system-reference.md §5). A domain is the only thing the
 * two systems already have in common (a PlusCities client record carries
 * its own `domain` field) so that's what this keys off of.
 *
 * Reuses wpb_update_site() rather than writing a second apply-options path —
 * that function already merges blank fields against the existing registry
 * entry, so only the fields the client record actually has an opinion on
 * (business_name, phone, city, state, services, niche label) are passed
 * here; tagline/colors/testimonials/why_us_points stay whatever was set in
 * WP Builder. One function, usable by any WP Builder profile/niche/domain —
 * not a per-site patch.
 */
require_once __DIR__ . '/wp_builder.php';
require_once __DIR__ . '/pluscities_niche_library.php';
require_once __DIR__ . '/pluscities_schema.php'; // PLUSCITIES_STATE_ABBR
require_once __DIR__ . '/../admin/infra/lib/cities.php'; // infra_city_get()

/** First PlusCities client record whose own `domain` field matches, or null. */
function pluscities_client_find_by_domain(string $domain): ?array
{
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') ?: [] as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (is_array($c) && ($c['domain'] ?? '') === $domain) {
            return $c;
        }
    }
    return null;
}

/**
 * Maps a PlusCities client record onto the subset of WP Builder "local
 * business" profile fields the client data actually carries an opinion on.
 * Service slugs are resolved to their niche's real display labels (falling
 * back to a title-cased slug for anything not found) rather than shown raw.
 */
function wpb_pluscities_sync_input(array $client): array
{
    $hub = $client['identity']['hubs'][0] ?? [];
    $cityId = $client['target_cities'][0]['city_id'] ?? '';
    $city = $cityId !== '' ? infra_city_get($cityId) : null;
    $state = $city ? (PLUSCITIES_STATE_ABBR[$city['state']] ?? $city['state']) : '';

    $niche = pluscities_niche_load((string) ($client['niche_id'] ?? '')) ?: [];
    $labels = [];
    foreach ($niche['services'] ?? [] as $svc) {
        if (!empty($svc['slug'])) $labels[$svc['slug']] = $svc['label'] ?? $svc['slug'];
    }
    $services = array_map(
        fn($slug) => $labels[$slug] ?? ucwords(str_replace('-', ' ', $slug)),
        $client['services'] ?? []
    );

    return [
        'business_name' => trim((string) ($client['identity']['business_name'] ?? '')),
        'phone'         => trim((string) ($hub['phone'] ?? '')),
        'city'          => trim((string) ($city['city'] ?? '')),
        'state'         => trim((string) $state),
        'services'      => implode("\n", $services),
        'niche'         => trim((string) ($niche['label'] ?? ($client['niche_id'] ?? ''))),
    ];
}

/**
 * The actual "repoint this site to a client" action: finds the client
 * pointed at $domain, builds its sync input, and runs it through the same
 * wpb_update_site() path the WP Builder admin's own Save Changes button
 * uses — an already-proven, idempotent write, not a new one.
 *
 * @return array{ok:bool,message:string}
 */
function wpb_sync_site_from_pluscities_client(string $domain): array
{
    $client = pluscities_client_find_by_domain($domain);
    if (!$client) {
        return ['ok' => false, 'message' => 'No PlusCities client is pointed at this domain.'];
    }
    if (!isset(wpb_registry()[$domain])) {
        return ['ok' => false, 'message' => 'This domain has no WP Builder registry entry.'];
    }

    return wpb_update_site($domain, wpb_pluscities_sync_input($client), []);
}
