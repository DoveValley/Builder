<?php
/**
 * lib/serp.php — what the first page actually looks like for a city keyword.
 *
 * Keyword difficulty is a backlink measure, and for local service terms the
 * pages ranking have almost no backlinks — which is why half the cities come
 * back KD 0 from Ahrefs and nearly all of them from DataForSEO. It is not that
 * the metric is broken; it is measuring the wrong barrier.
 *
 * For a site with no Google Business Profile and no address, the real barriers
 * are: a map pack pushing organic below the fold, ads stacked above it, and
 * directories (Yelp, Angi, Thumbtack) holding the organic slots. This asks the
 * search engine directly and records those three facts.
 *
 * One call per keyword — SERPs cannot be batched — at about $0.002 each, so a
 * top-50-per-niche pass is well under a dollar. DataForSEO allows 2,000 calls a
 * minute here, unlike the 12 on its keyword endpoints, so throughput is not the
 * constraint.
 */

require_once __DIR__ . '/http.php';
require_once __DIR__ . '/keywords.php';

/**
 * Domains that are somebody else's directory rather than a local business.
 * Each one holding an organic slot is a slot you cannot take with a rank-and-rent
 * site, and they rank on domain authority you will never out-link.
 *
 * 'google.com' belongs here even though it isn't a directory: DataForSEO reports
 * Google's own Maps/Business-Profile cards as type=organic with domain=google.com
 * (confirmed live, 2026-10-30 — 6-7 of a 10-result page for "appliance repair
 * {city}" were google.com on multiple real markets). Before this fix those fell
 * through to the LOCAL bucket in infra_research_classify(), overstating how many
 * real small-business competitors a market has. It belongs in this bucket, not
 * folded into "local" or "national" — and arguably it's a HARDER slot than a
 * real directory: this module's own docstring says "a well-built page can
 * outrank" a directory, which is never true against a Google-owned SERP feature.
 *
 * ── THIS WENT FROM "SOME" TO "EVERY" RESULT, SILENTLY ────────────────────────────
 * Confirmed live 2026-11-17: domain=google.com is no longer 6-7 of 10 — it's
 * 100% of organic items, on every keyword tested. Google is now wrapping EVERY
 * organic link behind a click-tracking redirect (url="https://google.com/goto?
 * url=..."), not just its own Maps/Business-Profile cards. Treating every one of
 * those as "google.com, therefore a directory slot" is no longer "overstating
 * how hard the market is" — it's reporting every market as 100% Google-owned,
 * which broke two different downstream consumers that both trusted domain=
 * google.com literally: the fleet rank sweep (every site read as not-ranking,
 * see rank_audit.php) and this file's own open_slots scoring (every city read
 * as wide open). infra_serp_organic_domain() below resolves the real target
 * from `breadcrumb` when one is present — a genuine Google-owned card has no
 * breadcrumb to resolve, so it still correctly falls through to 'google.com'
 * and stays classified here.
 */
function infra_serp_directories(): array
{
    return [
        'yelp.com', 'angi.com', 'angieslist.com', 'homeadvisor.com', 'thumbtack.com',
        'bbb.org', 'porch.com', 'networx.com', 'houzz.com', 'yellowpages.com',
        'mapquest.com', 'facebook.com', 'nextdoor.com', 'tripadvisor.com',
        'expertise.com', 'threebestrated.com', 'bark.com', 'buildzoom.com',
        'trustedpros.com', 'manta.com', 'chamberofcommerce.com', 'superpages.com',
        'yellowbook.com', 'local.com', 'citysearch.com', 'alignable.com',
        'indeed.com', 'reddit.com', 'amazon.com', 'homeguide.com', 'wikipedia.org',
        'google.com',
    ];
}

function infra_serp_is_directory(string $domain): bool
{
    $d = strtolower(preg_replace('/^www\./', '', trim($domain)));
    foreach (infra_serp_directories() as $dir) {
        if ($d === $dir || substr($d, -strlen('.' . $dir)) === '.' . $dir) return true;
    }
    return false;
}

/**
 * The real target of one SERP item — undoing the google.com click-tracking
 * wrapper described above. Every caller that needs "which domain is this
 * result" (rank matching, directory classification, "top" domain) should go
 * through this instead of reading `domain` directly, or it will silently match
 * nothing/everything the next time Google changes how it wraps a link.
 *
 * `breadcrumb` is a display string ("https://real-site.com › path › path"), not
 * a URL — this takes the host up to the first '/' or whitespace, which is where
 * the path segments begin. Items with no breadcrumb (a genuine Google-owned
 * card, or a non-web result like a YouTube "3 views · 2 weeks ago" line) fall
 * through to the raw `domain` field unchanged.
 */
function infra_serp_organic_domain(array $it): string
{
    $d = (string) ($it['domain'] ?? '');
    if ($d !== '' && strcasecmp($d, 'google.com') !== 0) return $d;
    $bc = (string) ($it['breadcrumb'] ?? '');
    if (preg_match('~^https?://([^/\s]+)~i', $bc, $m)) return $m[1];
    return $d;
}

/**
 * Read one SERP.
 *
 * @return array{ok:bool,msg:string,data:array}
 *   data: map (yes/no) · ads (int) · dirs (int of top 10) · first (absolute rank
 *   of the first organic result) · top (first organic domain)
 */
function infra_serp_fetch(array $c, string $keyword): array
{
    $loc  = (int) ($c['location'] ?? 2840) ?: 2840;
    $lang = trim((string) ($c['language'] ?? 'en')) ?: 'en';

    $r = infra_kw_dfs_post($c, 'serp/google/organic/live/advanced', [
        'keyword'       => $keyword,
        'location_code' => $loc,
        'language_code' => $lang,
        'device'        => 'desktop',
        'depth'         => 10,
    ]);
    if (!$r['ok']) return ['ok' => false, 'msg' => $r['msg'], 'data' => []];

    $items = (array) ($r['result'][0]['items'] ?? []);
    $map = 'no'; $ads = 0; $dirs = 0; $first = null; $top = '';

    foreach ($items as $it) {
        $type = (string) ($it['type'] ?? '');
        $abs  = (int) ($it['rank_absolute'] ?? 0);

        if ($type === 'local_pack' || $type === 'local_services' || $type === 'map') {
            $map = 'yes';
        } elseif ($type === 'paid') {
            // Only ads ABOVE the organic results push you down the page; the ones
            // at the foot of the page cost nothing.
            if ($first === null) $ads++;
        } elseif ($type === 'organic') {
            $dom = infra_serp_organic_domain($it);
            if ($first === null) { $first = $abs; $top = $dom; }
            if (infra_serp_is_directory($dom)) $dirs++;
        }
    }
    return ['ok' => true, 'msg' => '', 'data' => [
        'map'   => $map,
        'ads'   => (string) $ads,
        'dirs'  => (string) $dirs,
        'first' => $first === null ? '' : (string) $first,
        'top'   => $top,
    ]];
}

/**
 * How open the first page is, 1-10, from what the SERP looks like.
 *
 * Deliberately separate from the keyword score. That one answers "is this worth
 * winning"; this one answers "can it be won by a site with no map presence".
 * Multiplying them into a single number would hide which of the two killed a
 * city, and they are acted on differently — a low keyword score means skip, a
 * low SERP score means this niche needs a different approach in that city.
 */
function infra_serp_score(array $d): ?int
{
    if (($d['map'] ?? '') === '' && ($d['first'] ?? '') === '') return null;

    $s = 10.0;
    if (($d['map'] ?? 'no') === 'yes') $s -= 3.0;   // a map pack takes the top of the page
    $s -= min(3.0, (int) ($d['ads'] ?? 0) * 1.0);   // each ad above organic pushes further down
    $s -= min(4.0, (int) ($d['dirs'] ?? 0) * 0.8);  // every directory slot is one you cannot take
    return (int) max(1, min(10, round($s)));
}

function infra_serp_verdict(array $d): string
{
    $s = infra_serp_score($d);
    if ($s === null) return '';
    if ($s >= 8) return 'open';
    if ($s >= 5) return 'tight';
    return 'crowded';
}

/**
 * Candidate real-world sources for a query — unlike infra_serp_fetch() above
 * (which collapses a SERP into a difficulty summary), this returns the
 * organic results themselves, ranked to prefer official-looking domains
 * first. Built for PlusCities' explicit "Research selected cities" action
 * (admin/pluscities_pages.php / pluscities_research_save.php): "search for
 * an official source on this topic for this city, then fetch and cite the
 * best one." Restored 2026-11-30 from the 2026-11-29 auto-research feature
 * (commit 1602bc8f) after it was fully reverted the same day (c0802bb7) —
 * that revert was about an AUTOMATIC trigger adding ~85 sec/page to bulk
 * page builds, not a problem with this search/ranking logic itself. This
 * version is deliberately NOT wired into page creation or any build path —
 * only an explicit, one-at-a-time admin action calls it.
 *
 * Directory domains (infra_serp_is_directory() — Yelp, HomeAdvisor, etc.,
 * which also catches the google.com Maps/Business-Profile card quirk
 * documented on infra_serp_directories() above) are dropped outright: never
 * a legitimate "official source" for a government-fact citation.
 *
 * `url` in the returned rows is still Google's opaque click-tracking wrapper
 * (confirmed live 2026-11-29: every organic `url` is now `https://google.com/
 * goto?url=<opaque-token>`, not a real page — breadcrumb is a truncated
 * display string, not a usable path either). Resolving it to the real,
 * fetchable destination is a separate, lazy step — see
 * infra_serp_resolve_redirect() below — deliberately NOT done here, since
 * most returned candidates are never used and resolution costs 2 real HTTP
 * round trips each.
 *
 * $cityNameHint (e.g. "Southlake") is used only for ranking, not the search
 * itself — confirmed live 2026-11-29 that a city's own official site is
 * often NOT on a .gov TLD at all (Southlake's real site is cityofsouthlake.
 * com), so scoring by TLD alone regularly outranks the city's own real page
 * with an unrelated, generic .gov result. A domain containing the city's own
 * name is a stronger, more direct signal than TLD and is scored above it.
 *
 * @return array<int, array{url:string, domain:string, title:string, rank:int}>
 */
function infra_serp_find_sources(array $c, string $query, string $cityNameHint = '', int $limit = 5): array
{
    $loc  = (int) ($c['location'] ?? 2840) ?: 2840;
    $lang = trim((string) ($c['language'] ?? 'en')) ?: 'en';

    $r = infra_kw_dfs_post($c, 'serp/google/organic/live/advanced', [
        'keyword'       => $query,
        'location_code' => $loc,
        'language_code' => $lang,
        'device'        => 'desktop',
        'depth'         => 10,
    ]);
    if (!$r['ok']) return [];

    $items = (array) ($r['result'][0]['items'] ?? []);
    $candidates = [];
    foreach ($items as $it) {
        if (($it['type'] ?? '') !== 'organic') continue;
        $domain = infra_serp_organic_domain($it);
        if (infra_serp_is_directory($domain)) continue;
        // breadcrumb's leading domain is the real target domain even when
        // `domain` itself is still the google.com wrapper — same resolution
        // infra_serp_organic_domain() already does, repeated here because
        // that function returns `domain` (singular use), not the breadcrumb
        // match itself.
        $breadcrumbDomain = '';
        if (preg_match('~^https?://([^/\s\x{203A}]+)~u', (string) ($it['breadcrumb'] ?? ''), $m)) {
            $breadcrumbDomain = $m[1];
        }
        $candidates[] = [
            'url'    => (string) ($it['url'] ?? ''),
            'domain' => $breadcrumbDomain !== '' ? $breadcrumbDomain : $domain,
            'title'  => (string) ($it['title'] ?? ''),
            'rank'   => (int) ($it['rank_absolute'] ?? 0),
        ];
    }

    // Score 0 (no city-name match, not .gov/.us, no city/county/municipal
    // wording) is dropped outright, not just deprioritized — confirmed live
    // 2026-11-29 that without this, a generic real-estate blog or property-
    // listing site (never government, never verifiably about the right
    // city) regularly won simply for being the least-bad option left after
    // directories were excluded. Better to return zero candidates (the
    // caller then gracefully skips, same as today) than hand back a source
    // with no real signal it's official or even about the right place.
    $candidates = array_values(array_filter($candidates, fn($c) => infra_serp_official_domain_score($c['domain'], $cityNameHint) > 0));
    usort($candidates, fn($a, $b) => infra_serp_official_domain_score($b['domain'], $cityNameHint) <=> infra_serp_official_domain_score($a['domain'], $cityNameHint));
    return array_slice($candidates, 0, $limit);
}

/**
 * Higher = more likely an official, CORRECT-CITY source. City-name match
 * beats TLD — see infra_serp_find_sources()'s doc comment for why a bare
 * .gov/.us preference alone isn't trustworthy on its own.
 */
// Reputable home-improvement/consumer-guidance publishers — added
// 2026-12-27 after cost_factors/maintenance-style research topics (which
// have no government angle at all, e.g. "average foundation repair cost")
// kept returning zero candidates: every real source for that kind of
// question is a publisher like this, never a .gov/county site, so the
// government-flavored checks below always scored them 0 and dropped them.
// A short, well-known allowlist rather than any blog that shows up in the
// SERP — same "better zero candidates than a low-signal one" caution this
// function's own doc comment already follows for city/county matching.
const PLUSCITIES_REPUTABLE_CONSUMER_PUBLISHERS = [
    'thisoldhouse.com', 'angi.com', 'homeadvisor.com', 'bobvila.com', 'familyhandyman.com',
];

// Reputable legal-reference publishers — added 2026-12-29 after lawyer's
// immigration_process_basics found real uscis.gov/travel.state.gov sources
// that this server simply can't fetch (confirmed live: both return a flat
// 403 on their own homepage, not just one page — a network-level block on
// their end, not a code bug). A direct government source is still preferred
// when it's reachable — this is a fallback, not a replacement — but every
// lawyer "basics" topic needs SOME source that actually works, same
// reasoning as the consumer-publisher list above.
const PLUSCITIES_REPUTABLE_LEGAL_PUBLISHERS = [
    'law.cornell.edu', 'justia.com', 'nolo.com',
];

// Official federal domains that aren't under .gov for historical/structural reasons (USPS is an
// independent federal establishment, not a cabinet agency, and has used usps.com as its real public
// domain since before .gov conventions existed) — added 2026-12-27 researching commercial-printing's
// direct-mail topic, where usps.com is the ONLY correct authority for bulk-mail/direct-mail
// requirements and a bare .gov check would otherwise drop it to zero same as any random blog.
const PLUSCITIES_OFFICIAL_NONGOV_DOMAINS = [
    'usps.com',
];

function infra_serp_official_domain_score(string $domain, string $cityNameHint = ''): int
{
    $d = strtolower($domain);
    $cityToken = strtolower(str_replace(' ', '', $cityNameHint));
    if ($cityToken !== '' && str_contains(str_replace('-', '', str_replace('.', '', $d)), $cityToken)) return 4;
    if (str_ends_with($d, '.gov')) return 3;
    foreach (PLUSCITIES_OFFICIAL_NONGOV_DOMAINS as $pub) {
        if ($d === $pub || str_ends_with($d, '.' . $pub)) return 3;
    }
    if (str_ends_with($d, '.us')) return 2;
    if (preg_match('/city|county|township|municipal/', $d)) return 1;
    foreach (PLUSCITIES_REPUTABLE_CONSUMER_PUBLISHERS as $pub) {
        if ($d === $pub || str_ends_with($d, '.' . $pub)) return 2;
    }
    foreach (PLUSCITIES_REPUTABLE_LEGAL_PUBLISHERS as $pub) {
        if ($d === $pub || str_ends_with($d, '.' . $pub)) return 2;
    }
    return 0;
}

/**
 * Follows Google's click-tracking wrapper (see infra_serp_find_sources()
 * above) through to the real destination. Confirmed live: 2 hops in
 * practice (bare domain -> www -> real page), both plain 301/302s with no
 * cookie/session requirement — same one-hop techique pluscities_research_
 * run() already uses for real city/county redirects, just as a short loop
 * instead of a single `if` since Google's wrapper itself adds a hop on top
 * of whatever the destination site's own redirect chain needs.
 *
 * Returns 'reason' alongside a null 'url' — added 2026-12-29. Before this,
 * every caller's loop did `if ($resolvedUrl === null) continue;` with no
 * record of why, so a site that actively BLOCKS this server (confirmed live:
 * uscis.gov/travel.state.gov both return a flat 403, even on their own
 * homepage) looked byte-for-byte identical to "page just didn't support a
 * claim" in the final error message — cost a real multi-step investigation
 * to even learn that distinction once, see this session's immigration_
 * process_basics research notes. Now the caller can tell the two apart
 * without reinventing this per call site.
 *
 * @return array{url: ?string, reason: ?string} reason is set only when url is null
 */
function infra_serp_resolve_redirect(string $url, int $maxHops = 4): array
{
    $current = $url;
    $uaHeader = ['User-Agent: Mozilla/5.0 (compatible; PlusCitiesResearchBot/1.0)'];
    for ($i = 0; $i < $maxHops; $i++) {
        $r = infra_http('GET', $current, ['timeout' => 15, 'capture_headers' => true, 'headers' => $uaHeader]);
        if (in_array($r['code'], [301, 302, 303, 307, 308], true) && !empty($r['headers']['location'])) {
            $current = $r['headers']['location'];
            continue;
        }
        // A 200 landing back on google.com itself is Google's own "you're
        // leaving Google" interstitial, not the real destination — it shows
        // up whenever Google's goto?url= wrapper doesn't issue a real 3xx
        // (confirmed live 2026-12-27 researching Lowell/Prairie Grove, AR:
        // several candidates "resolved" to 200 while the host was still
        // google.com, and the caller then wasted an AI claim-extraction
        // call on Google's own boilerplate instead of ever reaching the
        // source). Treat this the same as a failed resolve.
        if ($r['code'] === 200 && preg_match('~^https?://([^/]+)~i', $current, $m)
            && preg_match('~(^|\.)google\.[a-z.]+$~i', $m[1])) {
            return ['url' => null, 'reason' => 'Google\'s redirect never left google.com — the real destination never resolved.'];
        }
        if ($r['code'] === 200) return ['url' => $current, 'reason' => null];
        return ['url' => null, 'reason' => 'Source blocked the request (HTTP ' . $r['code'] . ') — this is the site itself refusing access, not a search or extraction failure.'];
    }
    return ['url' => null, 'reason' => 'Redirect chain never landed on a real page after ' . $maxHops . ' hops.'];
}
