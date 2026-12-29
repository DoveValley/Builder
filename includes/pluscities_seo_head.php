<?php
/**
 * includes/pluscities_seo_head.php — assembles ONE page's full <head> SEO
 * payload: title, meta description, canonical, JSON-LD schema (passed
 * through, already built by includes/pluscities_schema.php), and the Open
 * Graph / Twitter Card tags derived from that SAME title/description/image —
 * so a social share can never read differently than the page's own meta
 * tags. One function, called by every route in admin/pluscities_sync.php
 * that returns a 'head' payload (the page route and the hub route), so
 * "what does this page's head look like" has exactly one answer — added
 * 2026-12-23 after a live audit found OG tags entirely absent sitewide.
 */

/**
 * The real title every city/service page falls back to when the admin
 * hasn't typed a per-page override (admin/pluscities_page.php's SEO fields)
 * — never stored, so a future copy tweak here reaches every page still on
 * the default. Keyword-first ("{service} in {city}") ahead of the brand
 * name, so a long business name that pushes the title past what Google
 * displays only truncates the lower-priority brand suffix, not the part a
 * search is actually matching on.
 */
function pluscities_default_seo_title(string $serviceLabel, string $cityLabel, string $businessName, bool $isNearbyCity = false): string
{
    // $isNearbyCity added 2026-12-29 — before this, every office-mode
    // nearby-city page's <title> tag said "{service} in {city}" even though
    // the business isn't actually in that city, directly contradicting the
    // page's own body copy and URL (both already correctly say "near"). The
    // title tag is one of the highest-weight on-page signals, so this was a
    // real, higher-impact gap than any hero-text wording. Kept tight on
    // purpose, per Scott's call: just the keyword + city, no added claim.
    $preposition = $isNearbyCity ? 'near' : 'in';
    return $serviceLabel . ' ' . $preposition . ' ' . $cityLabel . ' | ' . $businessName;
}

/**
 * The real default meta description — grounded only in facts the page
 * itself actually represents (service, city, business, "this is the area
 * served"), never an invented differentiator (licensed/rated/pricing claims)
 * a specific client might not be able to back up. Adds a plain call-to-
 * action, not a factual claim, which is the one lever the 2026-12-22 live
 * audit flagged as missing from the original flat template.
 */
function pluscities_default_meta_description(string $serviceLabel, string $cityLabel, string $businessName, bool $isNearbyCity = false): string
{
    // Same office-mode fix as the title above — "Serving {city}" is simply
    // false for a nearby-city page (the business doesn't serve that city,
    // it's a short drive away), so the nearby version drops that claim
    // entirely rather than repeat it inaccurately.
    if ($isNearbyCity) {
        return $serviceLabel . ' near ' . $cityLabel . ' from ' . $businessName . ' — call today to get started.';
    }
    return $serviceLabel . ' in ' . $cityLabel . ' from ' . $businessName
        . '. Serving ' . $cityLabel . ' and nearby areas — call today to get started.';
}

/**
 * Full head payload: title/meta_description/canonical/schema plus the
 * Open Graph and Twitter Card tags every one of those same values implies.
 * $imageUrl is already-absolute (cross-origin — renders on the client's own
 * WordPress domain) or null; a page with no resolvable photo just omits the
 * image tags rather than pointing at a guessed/broken URL.
 */
function pluscities_assemble_seo_head(string $title, string $description, string $canonical, array $schema = [], ?string $imageUrl = null, string $siteName = ''): array
{
    $head = [
        'title'            => $title,
        'meta_description' => $description,
        'schema'           => $schema,
        'canonical'        => $canonical,
        'og_title'         => $title,
        'og_description'   => $description,
        'og_url'           => $canonical,
        'og_type'          => 'website',
        'twitter_card'      => $imageUrl ? 'summary_large_image' : 'summary',
        'twitter_title'       => $title,
        'twitter_description' => $description,
    ];
    if ($siteName !== '') $head['og_site_name'] = $siteName;
    if ($imageUrl) {
        $head['og_image'] = $imageUrl;
        $head['twitter_image'] = $imageUrl;
    }
    return $head;
}
