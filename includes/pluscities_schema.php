<?php
/**
 * includes/pluscities_schema.php — real JSON-LD assembly for a published
 * page, spec Section 5: "LocalBusiness or niche subtype, Service
 * (areaServed), BreadcrumbList, FAQPage" plus AggregateRating where the
 * client has real reviews.
 *
 * CRITICAL, per this codebase's own documented past bug (CLAUDE.md
 * "Breadcrumbs" section — includes/site-template.php's $bcItems vs
 * $bcSchemaItems): the VISIBLE breadcrumb nav (relative URLs) and the
 * BreadcrumbList schema (absolute URLs) are built as two SEPARATE arrays
 * here, never one reused for the other. Reusing an absolute-URL array for
 * the visible nav once sent real clicks off-site in the old engine; this
 * file exists specifically so that mistake doesn't happen a second time in
 * the new one.
 */

/** Full state name -> 2-letter abbreviation, for "Frisco, TX" style labels.
 *  No existing helper in this codebase did this — confirmed before adding. */
const PLUSCITIES_STATE_ABBR = [
    'Alabama' => 'AL', 'Alaska' => 'AK', 'Arizona' => 'AZ', 'Arkansas' => 'AR',
    'California' => 'CA', 'Colorado' => 'CO', 'Connecticut' => 'CT', 'Delaware' => 'DE',
    'District of Columbia' => 'DC', 'Florida' => 'FL', 'Georgia' => 'GA', 'Hawaii' => 'HI',
    'Idaho' => 'ID', 'Illinois' => 'IL', 'Indiana' => 'IN', 'Iowa' => 'IA', 'Kansas' => 'KS',
    'Kentucky' => 'KY', 'Louisiana' => 'LA', 'Maine' => 'ME', 'Maryland' => 'MD',
    'Massachusetts' => 'MA', 'Michigan' => 'MI', 'Minnesota' => 'MN', 'Mississippi' => 'MS',
    'Missouri' => 'MO', 'Montana' => 'MT', 'Nebraska' => 'NE', 'Nevada' => 'NV',
    'New Hampshire' => 'NH', 'New Jersey' => 'NJ', 'New Mexico' => 'NM', 'New York' => 'NY',
    'North Carolina' => 'NC', 'North Dakota' => 'ND', 'Ohio' => 'OH', 'Oklahoma' => 'OK',
    'Oregon' => 'OR', 'Pennsylvania' => 'PA', 'Rhode Island' => 'RI', 'South Carolina' => 'SC',
    'South Dakota' => 'SD', 'Tennessee' => 'TN', 'Texas' => 'TX', 'Utah' => 'UT',
    'Vermont' => 'VT', 'Virginia' => 'VA', 'Washington' => 'WA', 'West Virginia' => 'WV',
    'Wisconsin' => 'WI', 'Wyoming' => 'WY',
];

/** Real "Frisco, TX" style label — city_id is an internal slug, never shown
 *  to anyone; this is what title/H1/schema/breadcrumbs actually display. */
function pluscities_city_label(string $city_id): string
{
    if (!function_exists('infra_city_get')) return $city_id; // caller forgot to require cities.php
    $city = infra_city_get($city_id);
    if (!$city) return $city_id;
    $abbr = PLUSCITIES_STATE_ABBR[$city['state']] ?? $city['state'];
    return $city['city'] . ', ' . $abbr;
}

/**
 * Splits the hub's free-text address into real schema.org PostalAddress
 * fields. Two real shapes exist across the fleet (checked against every
 * live client before writing this, 2026-12-23): a full "{street}, {city},
 * {ST} {ZIP}" for businesses with a real storefront, and a bare "{city},
 * {ST}" for Service-Area Businesses that deliberately don't publish a street
 * address (septic/plumbing/HVAC-style — no walk-in location, only a service
 * area). Returns only the components actually present; never invents a
 * missing street, city, state, or zip. An address that matches neither known
 * shape falls back to the old behavior (whole string as streetAddress) so an
 * unanticipated format still shows something instead of silently vanishing.
 */
function pluscities_parse_hub_address(string $address): array
{
    $parts = array_map('trim', explode(',', $address));
    if (count($parts) === 3 && preg_match('/^([A-Z]{2})\s+(\d{5})$/', $parts[2], $m)) {
        return ['street' => $parts[0], 'city' => $parts[1], 'state' => $m[1], 'zip' => $m[2]];
    }
    if (count($parts) === 2 && preg_match('/^[A-Z]{2}$/', $parts[1])) {
        return ['street' => null, 'city' => $parts[0], 'state' => $parts[1], 'zip' => null];
    }
    return ['street' => $address, 'city' => null, 'state' => null, 'zip' => null];
}

/**
 * Parses one real "7:00-19:00" / "0:00-24:00" / "closed" hours string (the
 * format client['hours'] is actually stored in — checked against every live
 * client with real hours on file before writing this) into opens/closes
 * times, or null for "closed"/blank/anything unparseable (never invents
 * hours a client never entered). "24:00" normalizes to "23:59" — schema.org
 * technically allows "24:00" but it's inconsistently accepted by real
 * structured-data validators, where "23:59" always is.
 */
function pluscities_parse_hours_range(string $range): ?array
{
    $range = trim($range);
    if ($range === '' || strtolower($range) === 'closed') return null;
    if (!preg_match('/^(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})$/', $range, $m)) return null;
    $closesH = min(23, (int) $m[3]);
    $closesM = ((int) $m[3] >= 24) ? 59 : (int) $m[4];
    return [
        'opens'  => sprintf('%02d:%02d', (int) $m[1], (int) $m[2]),
        'closes' => sprintf('%02d:%02d', $closesH, $closesM),
    ];
}

/**
 * Assembles everything schema.org-facing for one page. $blocks is the full
 * ordered block row set — FAQPage is read directly from the faq block's own
 * stored content, never a second copy, so schema can never drift from what's
 * actually visible on the page. $imageUrl is the same already-resolved hero
 * photo admin/pluscities_sync.php builds og:image from — passed in rather
 * than re-resolved here, so there's one real photo-resolution call per
 * request, not two.
 */
function pluscities_assemble_schema(array $page, array $client, ?array $niche, array $blocks, string $pageUrl, ?string $imageUrl = null): array
{
    $city         = infra_city_get($page['city_id']);
    $cityLabel    = pluscities_city_label($page['city_id']);
    $businessName = $client['identity']['business_name'] ?? '';
    $hub          = $client['identity']['hubs'][0] ?? [];
    $schemaType   = $niche['schema_subtype'] ?: 'LocalBusiness';
    $domain       = rtrim((string) ($client['domain'] ?? ''), '/');
    // Stable @id for the business entity, referenced (not duplicated) by the
    // Service object below — tells Google these two schema blocks describe
    // the SAME entity instead of leaving it to guess from matching names.
    $businessId = 'https://' . $domain . $pageUrl . '#business';

    $serviceLabel = $page['service_key'];
    foreach (($niche['services'] ?? []) as $svc) {
        if ($svc['slug'] === $page['service_key']) { $serviceLabel = $svc['label']; break; }
    }

    $business = [
        '@type' => $schemaType,
        '@id'   => $businessId,
        'name'  => $businessName,
        'url'   => 'https://' . $domain . $pageUrl,
    ];
    if (!empty($hub['phone'])) $business['telephone'] = $hub['phone'];
    if (!empty($hub['address'])) {
        $addr = pluscities_parse_hub_address($hub['address']);
        $postal = ['@type' => 'PostalAddress'];
        if ($addr['street']) $postal['streetAddress'] = $addr['street'];
        if ($addr['city'])   $postal['addressLocality'] = $addr['city'];
        if ($addr['state'])  $postal['addressRegion'] = $addr['state'];
        if ($addr['zip'])    $postal['postalCode'] = $addr['zip'];
        if ($addr['city'] || $addr['state'] || $addr['zip']) $postal['addressCountry'] = 'US';
        $business['address'] = $postal;
    }
    $business['areaServed'] = ['@type' => 'City', 'name' => $cityLabel];
    // Real city centroid (same table the area-map feature already draws
    // from) — a genuine local-relevance/map-pack signal, not a guess.
    if ($city && isset($city['lat'], $city['lng'])) {
        $business['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $city['lat'], 'longitude' => (float) $city['lng']];
    }
    if ($imageUrl) $business['image'] = $imageUrl;

    // openingHoursSpecification — only the days the client actually has real
    // hours on file; a day left blank or marked "closed" is simply absent,
    // never backfilled with invented hours.
    $openingSpecs = [];
    $dayGroups = ['mon_fri' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'sat' => ['Saturday'], 'sun' => ['Sunday']];
    foreach ($dayGroups as $key => $days) {
        $parsed = pluscities_parse_hours_range((string) ($client['hours'][$key] ?? ''));
        if ($parsed) {
            $openingSpecs[] = array_merge(['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $days], $parsed);
        }
    }
    if ($openingSpecs) $business['openingHoursSpecification'] = $openingSpecs;

    // AggregateRating — spec Section 5: built directly from reviews_by_city,
    // never invented, since structured rating data is what actually earns a
    // star-rating snippet in search results.
    $reviews = $client['reviews_by_city'][$page['city_id']] ?? [];
    if ($reviews) {
        $ratings = array_column($reviews, 'rating');
        $business['aggregateRating'] = [
            '@type'       => 'AggregateRating',
            'ratingValue' => round(array_sum($ratings) / count($ratings), 1),
            'reviewCount' => count($reviews),
        ];
    }

    $service = [
        '@type'      => 'Service',
        'serviceType' => $serviceLabel,
        'provider'   => ['@id' => $businessId],
        'areaServed' => ['@type' => 'City', 'name' => $cityLabel],
        'url'        => $pageUrl,
    ];
    if ($imageUrl) $service['image'] = $imageUrl;

    $schema = [
        array_merge(['@context' => 'https://schema.org'], $business),
        array_merge(['@context' => 'https://schema.org'], $service),
    ];

    // FAQPage — read straight from the faq block's own content, same source
    // the renderer uses, so this can never say something the visible page
    // doesn't (a real Google FAQPage rich-result requirement, not just good
    // practice).
    foreach ($blocks as $b) {
        if ($b['block_type'] !== 'faq') continue;
        $content = json_decode($b['content_json'], true) ?: [];
        $mainEntity = [];
        foreach ($content['faqs'] ?? [] as $faq) {
            $answer = pluscities_strip_fact_tags((string) ($faq['answer'] ?? ''));
            $mainEntity[] = [
                '@type' => 'Question',
                'name'  => (string) ($faq['question'] ?? ''),
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
            ];
        }
        if ($mainEntity) {
            $schema[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $mainEntity];
        }
        break;
    }

    // BreadcrumbList — ABSOLUTE urls only, for schema. The visible nav
    // (relative urls) is built separately by pluscities_breadcrumb_nav_html()
    // — never derived from this array. See file docblock.
    $basePath = '/' . trim($client['url_base_path'] ?? 'service-area', '/');
    $domain   = rtrim((string) ($client['domain'] ?? ''), '/');
    $cityItem = ['@type' => 'ListItem', 'position' => 2, 'name' => $cityLabel];
    $cityPageSlug = pluscities_city_representative_slug($client, $niche, $page);
    if ($cityPageSlug !== null) $cityItem['item'] = 'https://' . $domain . $cityPageSlug;
    $schema[] = [
        '@context' => 'https://schema.org', '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Service Area', 'item' => 'https://' . $domain . $basePath . '/'],
            $cityItem,
            ['@type' => 'ListItem', 'position' => 3, 'name' => $serviceLabel, 'item' => 'https://' . $domain . $pageUrl],
        ],
    ];

    return $schema;
}

/**
 * No real "city hub" page type exists in this engine — every page is a
 * specific city+service combination, confirmed against the pages table
 * (2026-12-28). The breadcrumb's middle crumb previously linked to a path
 * that was NEVER a real page even before the URL-pattern change
 * (/service-area/{city}/ — hand-built, not looked up), just less
 * obviously broken under the old nested pattern. Rather than link
 * nowhere, this resolves to the SAME city's niche-designated MAIN service
 * page (its real, currently-live slug — pluscities_city_page_slugs() is
 * the single source of truth, never a hand-built path) when one exists,
 * giving the crumb real internal-link value instead of a 404. Returns null
 * — render the crumb as plain text, not a link — only for the edge case
 * where that city's main-service page itself doesn't exist yet.
 */
function pluscities_city_representative_slug(array $client, ?array $niche, array $page): ?string
{
    $mainSlug = null;
    foreach (($niche['services'] ?? []) as $svc) {
        if (!empty($svc['main'])) { $mainSlug = $svc['slug']; break; }
    }
    if ($mainSlug === null) return null;
    $slugs = pluscities_city_page_slugs((string) ($client['client_id'] ?? ''), $page['city_id']);
    return $slugs[$mainSlug] ?? null;
}

/**
 * The VISIBLE breadcrumb nav — relative urls, built independently of the
 * schema array above (see file docblock for why this separation is
 * non-negotiable, not a style preference).
 */
function pluscities_breadcrumb_nav_html(array $page, array $client, ?array $niche, string $cityLabel, string $serviceLabel): string
{
    $basePath = '/' . trim($client['url_base_path'] ?? 'service-area', '/');
    $cityPageSlug = pluscities_city_representative_slug($client, $niche, $page);
    $cityCrumb = $cityPageSlug !== null
        ? '<a href="' . htmlspecialchars($cityPageSlug) . '">' . htmlspecialchars($cityLabel) . '</a>'
        : '<span>' . htmlspecialchars($cityLabel) . '</span>';
    return '<nav class="lpc-breadcrumbs">'
        . '<a href="' . htmlspecialchars($basePath . '/') . '">Service Area</a> &rsaquo; '
        . $cityCrumb . ' &rsaquo; '
        . '<span>' . htmlspecialchars($serviceLabel) . '</span>'
        . '</nav>';
}
