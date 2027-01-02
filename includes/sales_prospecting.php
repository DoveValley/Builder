<?php
/**
 * includes/sales_prospecting.php — the Sales prospecting tool's own module.
 * Standalone by design (see /root/.claude/plans/adaptive-shimmying-lark.md):
 * owns its own sqlite file (admin/infra/state/sales.db) and its own
 * sales_prospects table — nothing outside this module and its CLI worker/
 * admin pages reads or writes that table. The only things borrowed from
 * elsewhere are existing DATA, not another feature's code:
 *   - fleet.db's existing `cities` table (read-only), to resolve "state ->
 *     its biggest cities" — there's no metro/CBSA table in this codebase, so
 *     "metro area" here just means a city ranked by population within the
 *     chosen state.
 *   - the existing DataForSEO AND Ahrefs account credentials in
 *     admin/infra/config/keywords.json, via admin/infra/lib/keywords.php's
 *     infra_kw_provider()/infra_kw_dfs_post()/infra_kw_dfs_headers()/
 *     infra_kw_ahrefs_headers() — CLAUDE.md's "one module per external API"
 *     rule means a second hand-rolled client here would repeat a mistake this
 *     codebase has already made once, not avoid coupling. DataForSEO does the
 *     business search; Ahrefs does the Domain Rating lookup (swapped from
 *     DataForSEO's own backlinks/bulk_ranks/live score 2026-11-27 — that
 *     endpoint is a raw PageRank-style graph score, not the familiar 0-100 DR
 *     figure, and scored a placeholder domain with zero real content almost as
 *     high as bbc.com; Ahrefs' actual Domain Rating reads the way "domain
 *     rank" is normally meant).
 *   - admin/infra/lib/http.php's infra_http() for the plain (non-DataForSEO)
 *     fetches this feature does on its own: checking a candidate's own site
 *     for WordPress and counting its sitemap.
 *   - includes/multisite/batch.php's ms_launch_job()/ms_read_run() for
 *     detached-job launching — reused because it already found and fixed two
 *     real bugs (an apache restart silently killing a "detached" job; a
 *     recycled PID reading as "still running" forever), not because of the
 *     one-module-per-API rule.
 *
 * Assumes config.php is already loaded by the caller (same convention as
 * includes/wp_builder.php).
 */

const SALES_CATEGORIES_PER_TASK = 10;       // DataForSEO's own cap on categories[] per search task
const SALES_AHREFS_RATE_DELAY_US = 1100000; // ~1.1s between calls — Ahrefs' domain-rating endpoint takes
                                             // one target per request (no batching), stays safely under
                                             // the account's 60-requests/minute cap on a multi-domain run.

// Placeholder — confirm the real per-call price on your DataForSEO account's own
// pricing page and adjust this constant; shown in the cost estimate as a low/high
// range, not billed from here.
const SALES_COST_PER_CITY_SEARCH      = 0.01;
// Real, published price (not a placeholder like the one above) — confirmed on
// DataForSEO's own serp/google/maps/live/advanced docs 2026-11-27: billed per SERP
// containing up to 100 results.
const SALES_COST_PER_MAPS_SERP_100    = 0.002;
// Ahrefs bills domain-rating calls in its own API units, not dollars, and the
// account has no stored $/unit rate anywhere in this codebase (see sales_db()'s
// sales_cost_log table: every Ahrefs row logs unit='units', never 'usd'). This is
// confirmed, not a placeholder — 1,111 of 1,119 logged domain-rating calls cost
// exactly this many units apiece (x-api-units-cost-total header).
const SALES_AHREFS_UNITS_PER_DOMAIN_RANK_CALL = 50;

// How many of a city's new-business site checks (homepage/wp-json/sitemap) run
// at once — see sales_check_businesses_concurrent()'s own docblock for why this
// replaced one-at-a-time checking. Matches infra_http_multi()'s own guidance
// (a steady bounded flow, not a burst) rather than maxing out php-cli's single
// process.
const SALES_SITE_CHECK_CONCURRENCY = 12;

// How many cities' discovery search gets overlapped at once instead of searched
// one at a time — same conservative middle ground already proven for this exact
// API elsewhere in this app (rank_audit.php/index_audit.php cap at 8, research.php
// runs 24; 10 sits between the two since this is a different endpoint than either
// of those, not yet load-tested at their higher end).
const SALES_CITY_SEARCH_CONCURRENCY = 10;

function sales_runs_dir(): string { return BASE_DIR . '/sales_runs'; }
function sales_state_dir(): string { return BASE_DIR . '/admin/infra/state'; }
function sales_categories_cache_path(): string { return sales_state_dir() . '/sales_categories.json'; }

/* ------------------------------------------------------------- data stores */

/** This module's own sqlite file. Never written to by anything else. */
function sales_db(): PDO
{
    static $db = null;
    if ($db instanceof PDO) return $db;

    $dir = sales_state_dir();
    if (!is_dir($dir)) @mkdir($dir, 0700, true);

    $db = new PDO('sqlite:' . $dir . '/sales.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA journal_mode=WAL');
    $db->exec('PRAGMA busy_timeout=5000'); // the CLI worker writes while the admin page may be reading
    $db->exec('CREATE TABLE IF NOT EXISTS sales_prospects (
        id                      INTEGER PRIMARY KEY AUTOINCREMENT,
        domain                  TEXT UNIQUE NOT NULL,
        website_url             TEXT DEFAULT "",
        business_name           TEXT DEFAULT "",
        phone                   TEXT DEFAULT "",
        niche                   TEXT DEFAULT "",
        city                    TEXT DEFAULT "",
        state                   TEXT DEFAULT "",
        google_rating           REAL,
        google_review_count     INTEGER,
        is_wordpress            TEXT DEFAULT "unknown",
        sitemap_url_count       INTEGER,
        domain_rank             REAL,
        domain_rank_checked_at  TEXT,
        status                  TEXT DEFAULT "new",
        notes                   TEXT DEFAULT "",
        found_run_id            TEXT DEFAULT "",
        found_at                TEXT DEFAULT "",
        last_checked_at         TEXT DEFAULT ""
    )');
    // This build's SQLite doesn't support `ADD COLUMN IF NOT EXISTS` (added upstream in
    // 3.35, not present here) — guard with PRAGMA table_info instead, so a column added
    // after sales.db already had real rows in it doesn't fatal on every request.
    $existingCols = array_column($db->query('PRAGMA table_info(sales_prospects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('office_cities', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN office_cities TEXT DEFAULT ""');
    }
    // The literal keyword a keyword-GROUP search actually used to find this lead — blank
    // for category searches and for leads found before keyword groups existed. The
    // `niche` column itself stays the stable GROUP NAME (or category slug) either way, so
    // filtering/grouping by niche keeps working the same regardless of which specific
    // phrasing turned up a given business.
    if (!in_array('niche_keyword', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN niche_keyword TEXT DEFAULT ""');
    }
    // Manual QA check: "does this lead's own homepage actually say the phrase it was
    // supposedly found for" — a real need for keyword-group leads (a Maps SERP match
    // doesn't guarantee the business's own site mentions the phrase at all). Blank
    // until a verification job has run; the phrase itself is stored alongside the
    // yes/no so a later check against a DIFFERENT phrase doesn't read as stale data.
    if (!in_array('homepage_keyword', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN homepage_keyword TEXT DEFAULT ""');
    }
    if (!in_array('homepage_keyword_match', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN homepage_keyword_match TEXT DEFAULT ""');
    }
    // BBB profile (letter-grade rating, A+ through F — BBB's own scale, not a
    // 5-star rating) and Facebook page link — both backfill-only, found via
    // sales_launch_social_lookup_job(), same blank-until-checked convention as
    // office_cities above.
    if (!in_array('bbb_rating', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN bbb_rating TEXT DEFAULT ""');
    }
    if (!in_array('bbb_url', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN bbb_url TEXT DEFAULT ""');
    }
    if (!in_array('facebook_url', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN facebook_url TEXT DEFAULT ""');
    }
    // 'yes'/'no'/'' — BBB profile pages state accreditation plainly either way
    // (unlike is_wordpress's 'unknown', there's no ambiguous middle case once a
    // profile page is actually found), so blank means "no BBB profile found yet,"
    // not "checked and inconclusive."
    if (!in_array('bbb_accredited', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN bbb_accredited TEXT DEFAULT ""');
    }
    // Added for the Sales CRM add-on (SALES_CRM_SPEC.md) — this table stays the one
    // place a lead's own fields live; the CRM module (includes/sales_crm.php) only
    // ever reads/writes them through sales_get_prospect()/sales_update_prospect()
    // below, never a second ALTER TABLE of its own against this table.
    foreach ([
        'owner_name', 'email', 'mailing_street', 'mailing_city', 'mailing_state', 'mailing_zip',
        'target_towns', 'next_step', 'next_step_date', 'offer', 'lost_reason', 'mailed_at',
    ] as $col) {
        if (!in_array($col, $existingCols, true)) {
            $db->exec("ALTER TABLE sales_prospects ADD COLUMN $col TEXT DEFAULT \"\"");
        }
    }
    if (!in_array('price_quoted', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN price_quoted REAL');
    }
    // Clone Detector (see sales_clone_sketch()'s docblock) — '' = not yet
    // checked, 'clean' = fingerprinted, matches no other saved lead, 'flagged' =
    // shares its site template with at least one other saved lead. clone_detail
    // is the human-readable evidence (which other domain(s) matched); clone_fingerprint
    // is the normalized-content hash itself, kept so a later lead can match against
    // this one without re-fetching this lead's homepage again.
    if (!in_array('clone_flag', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN clone_flag TEXT DEFAULT ""');
    }
    if (!in_array('clone_detail', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN clone_detail TEXT DEFAULT ""');
    }
    if (!in_array('clone_fingerprint', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN clone_fingerprint TEXT DEFAULT ""');
    }
    // Service Focus check (see sales_classify_service_focus()'s docblock). relevance:
    // '' = not yet checked, 'related' = homepage mentions this niche's own real service
    // terms, 'irrelevant' = neither — the homepage never mentions the niche at all (a
    // mismatched search result, e.g. a roofer that matched a "foundation repair" search).
    // focus is only ever set when relevance='related': '' = not applicable/not checked,
    // 'specialist', 'generalist' (mentions other, unrelated trades too). *_detail holds
    // which terms actually matched, for a human to sanity-check the call.
    if (!in_array('service_relevance', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN service_relevance TEXT DEFAULT ""');
    }
    if (!in_array('service_relevance_detail', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN service_relevance_detail TEXT DEFAULT ""');
    }
    if (!in_array('service_focus', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN service_focus TEXT DEFAULT ""');
    }
    if (!in_array('service_focus_detail', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN service_focus_detail TEXT DEFAULT ""');
    }
    // Ad Activity check (see sales_launch_ad_activity_job()'s docblock) — is this
    // LEAD'S OWN DOMAIN currently running Google Ads, per Google's real Ads
    // Transparency data (sales_dataforseo_ads_search_many())? '' = not found running
    // any (either never checked, or checked and none on record); 'yes' = at least one
    // ad on record for this domain. google_ads_detail holds the most recent ad's
    // title + last-shown date, for a human to judge how current it still is — no
    // recency cutoff is baked into the flag itself; a lead checked long ago should be
    // re-checked (ad_activity_checked_at) rather than trusted as still accurate.
    // NOTE: an earlier version of this migration also added lsa_flag/lsa_detail
    // (Local Services Ads) — dropped from scope, no reliable data source exists for
    // it (confirmed 2027-01-02: every live-SERP method tried, old code and new,
    // came back empty even for guaranteed-LSA categories). Two harmless orphan
    // columns of that name may still exist on a database that ran the old
    // migration; nothing reads or writes them.
    if (!in_array('google_ads_flag', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN google_ads_flag TEXT DEFAULT ""');
    }
    if (!in_array('google_ads_detail', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN google_ads_detail TEXT DEFAULT ""');
    }
    if (!in_array('ad_activity_checked_at', $existingCols, true)) {
        $db->exec('ALTER TABLE sales_prospects ADD COLUMN ad_activity_checked_at TEXT DEFAULT ""');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_prospects_niche_state ON sales_prospects(niche, state)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_prospects_status ON sales_prospects(status)');
    // A saved keyword GROUP: a stable display name (e.g. "Digital Marketing Agency") plus
    // a growing list of free-text phrases that all roll up under it, for niches with no
    // real DataForSEO/GMB category (sales_category_exists() returns false for them) — the
    // keyword equivalent of a category slug, so re-running under the same name later
    // still buckets together in the leads table instead of fragmenting by exact phrasing.
    $db->exec('CREATE TABLE IF NOT EXISTS sales_keyword_groups (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT UNIQUE NOT NULL,
        keywords    TEXT NOT NULL DEFAULT "[]",
        created_at  TEXT NOT NULL,
        updated_at  TEXT NOT NULL
    )');
    // A durable ledger of REAL spend, not an estimate — DataForSEO reports its own
    // per-call dollar cost directly (infra_kw_dfs_interpret()'s 'cost'); Ahrefs
    // reports no dollar figure, only API units consumed per call (the
    // x-api-units-cost-total response header). One row per metered action, so
    // "cost of this search" and "cost over time" are both real SUM()s over this
    // table, not a pre-launch guess. run_id is '' for ad-hoc actions not tied to
    // a discovery run (a single Refresh, a filtered bulk-rank lookup).
    $db->exec('CREATE TABLE IF NOT EXISTS sales_cost_log (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        run_id      TEXT DEFAULT "",
        provider    TEXT NOT NULL,
        action      TEXT NOT NULL,
        amount      REAL NOT NULL,
        unit        TEXT NOT NULL,
        recorded_at TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_cost_log_run_id ON sales_cost_log(run_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_cost_log_recorded_at ON sales_cost_log(recorded_at)');

    // A real record of "this exact term was searched in this exact city," independent
    // of whether it found anything — closes a real gap where coverage was only ever
    // guessed from whether sales_prospects happened to have a saved lead for a
    // city/niche. search_term is the literal string sent to DataForSEO (a category
    // slug, or one specific keyword-group phrase) — NOT the niche/group display name,
    // since a keyword group can hold several phrases added at different times and each
    // one needs its own coverage, not one shared status that quietly goes stale the
    // moment a new phrase is added to an existing group (see includes/sales_prospecting_cli.php's
    // own notes on category vs. keyword-group search for why niche != search_term).
    $db->exec('CREATE TABLE IF NOT EXISTS sales_search_coverage (
        search_term TEXT NOT NULL,
        niche       TEXT NOT NULL,
        is_category INTEGER NOT NULL DEFAULT 0,
        city_id     TEXT NOT NULL,
        state       TEXT NOT NULL,
        searched_at TEXT NOT NULL,
        PRIMARY KEY (search_term, city_id)
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_search_coverage_term_state ON sales_search_coverage(search_term, state)');
    return $db;
}

/** Logs one real, metered spend event. $unit is 'usd' (DataForSEO) or 'units' (Ahrefs). */
function sales_log_cost(string $runId, string $provider, string $action, float $amount, string $unit): void
{
    if ($amount <= 0) return; // nothing charged — a failed call, or a free metadata endpoint
    sales_db()->prepare('INSERT INTO sales_cost_log (run_id, provider, action, amount, unit, recorded_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$runId, $provider, $action, $amount, $unit, gmdate('c')]);
}

/** Real spend for one discovery run, summed from the ledger — not the pre-launch estimate. */
function sales_run_cost(string $runId): array
{
    $stmt = sales_db()->prepare('SELECT provider, unit, SUM(amount) AS total FROM sales_cost_log WHERE run_id = ? GROUP BY provider, unit');
    $stmt->execute([$runId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Real spend across every run and every ad-hoc action, ever — the "accumulative cost over time" figure. */
function sales_cumulative_cost(): array
{
    return sales_db()->query('SELECT provider, unit, SUM(amount) AS total, COUNT(*) AS calls FROM sales_cost_log GROUP BY provider, unit')
        ->fetchAll(PDO::FETCH_ASSOC);
}

/** Read-only connection into the EXISTING fleet.db, for its `cities` table only. Never written to. */
function sales_fleet_db(): PDO
{
    static $db = null;
    if ($db instanceof PDO) return $db;
    $db = new PDO('sqlite:' . sales_state_dir() . '/fleet.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

/* -------------------------------------------------------- search coverage */

/** The real cities table's own id for an exact city+state match, or null — the picker endpoints already select `id`, but admin/sales_launch.php's own city payload doesn't carry it through from the browser, so it's re-resolved here server-side rather than trusting the client to round-trip a field it was never asked to keep. */
function sales_city_id_for(string $city, string $ss): ?string
{
    $stmt = sales_fleet_db()->prepare('SELECT id FROM cities WHERE city = ? AND ss = ? LIMIT 1');
    $stmt->execute([trim($city), strtoupper(trim($ss))]);
    $id = $stmt->fetchColumn();
    return $id !== false ? (string) $id : null;
}

/** Records that $searchTerm was actually searched in $cityId — idempotent, re-searching just bumps the timestamp. */
function sales_coverage_mark_searched(string $searchTerm, string $niche, bool $isCategory, string $cityId, string $state): void
{
    if ($cityId === '') return; // a city the fleet db doesn't recognize — nothing to record against
    sales_db()->prepare('INSERT INTO sales_search_coverage (search_term, niche, is_category, city_id, state, searched_at)
        VALUES (?, ?, ?, ?, ?, ?)
        ON CONFLICT(search_term, city_id) DO UPDATE SET searched_at = excluded.searched_at')
        ->execute([$searchTerm, $niche, $isCategory ? 1 : 0, $cityId, strtoupper($state), gmdate('c')]);
}

/** Every distinct term ever searched, newest first — the coverage dashboard's own row list. */
function sales_coverage_known_terms(): array
{
    return sales_db()->query('SELECT search_term, niche, is_category, COUNT(*) AS cities_searched, MAX(searched_at) AS last_searched_at
        FROM sales_search_coverage GROUP BY search_term ORDER BY last_searched_at DESC')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Per-state searched/total/percent for one search term, across all 51 — real cities
 * come from fleet.db (the same table every city-picker already reads), searched
 * counts from sales_search_coverage. Two small, separate queries combined in PHP
 * rather than one cross-database JOIN, since sales.db and fleet.db are genuinely
 * different SQLite files (no ATTACH in use here, matching sales_fleet_db()'s own
 * "read-only, never written to" boundary).
 * @return array<string,array{total:int,searched:int,percent:float}> keyed by state abbrev
 */
function sales_coverage_state_summary(string $searchTerm): array
{
    $totals = sales_fleet_db()->query('SELECT ss, COUNT(*) AS n FROM cities GROUP BY ss')->fetchAll(PDO::FETCH_KEY_PAIR);
    $stmt = sales_db()->prepare('SELECT state, COUNT(*) AS n FROM sales_search_coverage WHERE search_term = ? GROUP BY state');
    $stmt->execute([$searchTerm]);
    $searched = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $out = [];
    foreach (sales_us_states() as $ss => $label) {
        $total = (int) ($totals[$ss] ?? 0);
        $done = (int) ($searched[$ss] ?? 0);
        $out[$ss] = ['total' => $total, 'searched' => $done, 'percent' => $total > 0 ? round($done / $total * 100, 1) : 0.0];
    }
    return $out;
}

/**
 * Exactly the cities in $state not yet searched for $searchTerm — the real gap list,
 * in the same shape admin/sales_launch.php already builds for the CLI worker's
 * --cities= payload (city/state/ss/lat/lng/radius_km), so "finish this state" can
 * feed straight into the existing launch path with no new city-shape handling.
 */
function sales_coverage_missing_cities(string $searchTerm, string $state, int $radiusKm = 20): array
{
    $state = strtoupper(trim($state));
    $stmt = sales_fleet_db()->prepare('SELECT id, city, state AS state_name, ss, lat, lng FROM cities WHERE ss = ?');
    $stmt->execute([$state]);
    $all = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$all) return [];

    $stmt2 = sales_db()->prepare('SELECT city_id FROM sales_search_coverage WHERE search_term = ? AND state = ?');
    $stmt2->execute([$searchTerm, $state]);
    $done = array_flip($stmt2->fetchAll(PDO::FETCH_COLUMN));

    $out = [];
    foreach ($all as $c) {
        if (isset($done[$c['id']])) continue;
        // Same validation admin/sales_launch.php already applies to a manually-picked
        // city — a real gap found live: fleet.db has a handful of rows with no
        // coordinates at all, which would otherwise reach the CLI worker and fail
        // that one city's search instead of being skipped before ever launching.
        if ($c['lat'] === '' || $c['lng'] === '') continue;
        $out[] = [
            'city' => $c['city'], 'state' => $c['state_name'], 'ss' => $c['ss'],
            'lat' => $c['lat'], 'lng' => $c['lng'], 'radius_km' => $radiusKm,
        ];
    }
    return $out;
}

/* --------------------------------------------------------------- geography */

function sales_us_states(): array
{
    return [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas',
        'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
        'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii',
        'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
        'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland',
        'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi',
        'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada',
        'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
        'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina',
        'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah',
        'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia',
        'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];
}

/**
 * "Metro area" = a city ranked by population within the state — no CBSA table
 * exists here. Thin wrapper, 2026-11-28 — the real query now lives in
 * admin/infra/lib/cities.php's infra_cities_top_by_population() (same
 * fleet.db `cities` table either way, sales_fleet_db()/infra_state_db() are
 * two names for one file) so the PlusCities New Client wizard's city picker
 * can share it instead of a third copy of this same query.
 */
function sales_resolve_cities(array $stateAbbrevs, int $perState): array
{
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    return infra_cities_top_by_population($stateAbbrevs, $perState);
}

/**
 * Every city in a state within a population band — the "add every small town
 * in this range" quick-add, for niches where demand concentrates away from
 * the biggest cities. Thin wrapper, same reasoning as sales_resolve_cities()
 * above — the real query lives in admin/infra/lib/cities.php.
 */
function sales_cities_population_range(array $stateAbbrevs, int $minPop, int $maxPop): array
{
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    return infra_cities_population_range($stateAbbrevs, $minPop, $maxPop);
}

/**
 * Prefix-match search over the `cities` table, for the New Search form's
 * search-and-add city picker — Texas alone has 1,884 rows, far too many to
 * ever show as a checkbox grid, so cities are found by typing a few letters
 * instead. Thin wrapper, 2026-11-28 — see sales_resolve_cities() above for why.
 */
function sales_search_cities(string $query, string $state, int $limit = 20): array
{
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    return infra_cities_search($query, $state, $limit);
}

/**
 * Every niche this city has ever been searched for, with how many leads each
 * found — not scoped to whichever niche is currently typed in the form. Lets
 * the picker answer "have I searched this city, and for what" at a glance, and
 * deliberately does NOT block searching it again (e.g. a different niche, or a
 * wider radius later) — purely informational, same spirit as the overlap warning.
 * @return array<array{niche:string,cnt:int}>
 */
function sales_city_search_history(string $city, string $state): array
{
    $stmt = sales_db()->prepare(
        'SELECT niche, COUNT(*) AS cnt FROM sales_prospects WHERE city = ? AND state = ? GROUP BY niche ORDER BY cnt DESC'
    );
    $stmt->execute([$city, strtoupper(trim($state))]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The N cities nearest a given point, by real distance — the "pick an anchor city,
 * see what's around it, check some, repeat with a different anchor" workflow.
 * Thin wrapper, 2026-11-28 — see sales_resolve_cities() above for why; the real
 * query (including the real CAST(lat AS REAL)/CAST(lng AS REAL) fix for a bug
 * confirmed live here — cities.lat/lng are stored as TEXT, so an uncast BETWEEN
 * silently does a STRING comparison and once returned Louisiana towns 380km away
 * as Dallas's "nearest neighbors") now lives in admin/infra/lib/cities.php's
 * infra_cities_near().
 * @return array<array{city,state,ss,population,lat,lng,distance_km}>
 */
function sales_cities_near(float $lat, float $lng, int $limit = 10): array
{
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    return infra_cities_near($lat, $lng, $limit);
}

/* ------------------------------------------------------- category taxonomy */

/**
 * DataForSEO's business_listings/search endpoint takes `categories` from its
 * OWN fixed taxonomy (Google-My-Business-style slugs like "roofing_contractor",
 * "personal_injury_attorney") — NOT arbitrary free text. ~5,156 of them.
 * Cached to disk once (a plain GET, no task body) so the admin page can offer
 * a <datalist> instead of Scott guessing a slug blind.
 */
function sales_categories_refresh(): array
{
    require_once __DIR__ . '/../admin/infra/lib/keywords.php';
    $c = infra_kw_provider('dataforseo');
    if (empty($c['login'])) {
        return ['ok' => false, 'msg' => 'DataForSEO is not configured yet — set it up on the Cities/Niche tab first.', 'count' => 0];
    }
    $r = infra_http('GET', 'https://api.dataforseo.com/v3/business_data/business_listings/categories',
        ['headers' => infra_kw_dfs_headers($c), 'timeout' => 30]);
    $unwrapped = infra_kw_dfs_interpret($r);
    if (!$unwrapped['ok']) return ['ok' => false, 'msg' => $unwrapped['msg'], 'count' => 0];

    $rows = $unwrapped['result'];
    if (isset($rows[0]['items']) && is_array($rows[0]['items'])) $rows = $rows[0]['items']; // defensive, in case of a nested shape
    $cats = [];
    foreach ($rows as $row) {
        $name = (string) ($row['category_name'] ?? '');
        if ($name !== '') $cats[] = $name;
    }
    sort($cats);
    file_put_contents(sales_categories_cache_path(), json_encode(['fetched_at' => gmdate('c'), 'categories' => $cats]));
    return ['ok' => true, 'msg' => '', 'count' => count($cats)];
}

function sales_categories_cached(): array
{
    $path = sales_categories_cache_path();
    if (!is_file($path)) sales_categories_refresh();
    $j = json_decode((string) @file_get_contents($path), true);
    return is_array($j['categories'] ?? null) ? $j['categories'] : [];
}

function sales_category_exists(string $slug): bool
{
    $slug = strtolower(trim($slug));
    if ($slug === '') return false;
    foreach (sales_categories_cached() as $c) {
        if (strtolower($c) === $slug) return true;
    }
    return false;
}

function sales_category_label(string $slug): string
{
    return ucwords(str_replace('_', ' ', $slug));
}

/* ----------------------------------------------------------- keyword groups */

function sales_keyword_group_row_out(array $row): array
{
    $keywords = json_decode((string) $row['keywords'], true);
    $row['keywords'] = is_array($keywords) ? array_values($keywords) : [];
    return $row;
}

/**
 * Gives every PRE-EXISTING free-text niche (searches run before keyword groups
 * existed, or before this backfill was added) its own group row, so it behaves
 * like a group going forward — shows up in the datalist, accepts new keywords
 * under the same name — instead of being invisible to this feature just because
 * it predates it. Idempotent (INSERT OR IGNORE + a per-request guard), cheap
 * (one DISTINCT query over sales_prospects, not called from any hot path).
 */
function sales_keyword_groups_backfill(): void
{
    static $done = false;
    if ($done) return;
    $done = true; // set BEFORE doing the work — sales_keyword_group_find() below must not recurse into this
    $niches = sales_db()->query('SELECT DISTINCT niche FROM sales_prospects WHERE niche != ""')->fetchAll(PDO::FETCH_COLUMN);
    $now = gmdate('c');
    $ins = sales_db()->prepare('INSERT OR IGNORE INTO sales_keyword_groups (name, keywords, created_at, updated_at) VALUES (?, ?, ?, ?)');
    foreach ($niches as $n) {
        if (sales_category_exists($n)) continue;      // a real DataForSEO category, not a keyword group
        if (sales_keyword_group_find($n)) continue;    // already has a group row
        $ins->execute([$n, json_encode([$n]), $now, $now]);
    }
}

/** Every saved keyword group, for the "existing group names" datalist. */
function sales_keyword_groups_list(): array
{
    sales_keyword_groups_backfill();
    $rows = sales_db()->query('SELECT * FROM sales_keyword_groups ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    return array_map('sales_keyword_group_row_out', $rows);
}

/** Case-insensitive — group names are typed into the same free-text field as categories. */
function sales_keyword_group_find(string $name): ?array
{
    sales_keyword_groups_backfill();
    $stmt = sales_db()->prepare('SELECT * FROM sales_keyword_groups WHERE LOWER(name) = LOWER(?)');
    $stmt->execute([trim($name)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? sales_keyword_group_row_out($row) : null;
}

/**
 * Finds-or-creates a group by name, then appends $keyword to its list if it's new
 * (case-insensitive dedupe) — the "typing a new keyword under this group auto-saves
 * it for next time" behavior. Always returns the group's current full row.
 */
function sales_keyword_group_touch(string $name, string $keyword): array
{
    $name = trim($name);
    $keyword = trim($keyword);
    $db = sales_db();
    $now = gmdate('c');
    $group = sales_keyword_group_find($name);
    if (!$group) {
        $db->prepare('INSERT INTO sales_keyword_groups (name, keywords, created_at, updated_at) VALUES (?, ?, ?, ?)')
            ->execute([$name, json_encode($keyword !== '' ? [$keyword] : []), $now, $now]);
        return sales_keyword_group_find($name);
    }
    $keywords = $group['keywords'];
    $already = false;
    foreach ($keywords as $k) { if (strtolower($k) === strtolower($keyword)) { $already = true; break; } }
    if ($keyword !== '' && !$already) {
        $keywords[] = $keyword;
        $db->prepare('UPDATE sales_keyword_groups SET keywords = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($keywords), $now, $group['id']]);
        $group['keywords'] = $keywords;
        $group['updated_at'] = $now;
    }
    return $group;
}

/**
 * Resolves the New Search form's niche inputs into everything the launcher and CLI
 * worker need, in one place — category mode is unchanged from before keyword groups
 * existed; keyword-group mode finds-or-creates the named group and auto-saves the
 * typed keyword into it (sales_keyword_group_touch()).
 * @return array{is_category:bool,niche_label:string,search_term:string,niche_keyword:string,error:string}
 */
function sales_resolve_niche_selection(string $nicheInput, string $keywordInput): array
{
    $nicheInput = trim($nicheInput);
    if ($nicheInput === '') {
        return ['is_category' => false, 'niche_label' => '', 'search_term' => '', 'niche_keyword' => '', 'error' => 'Enter a business category or keyword group.'];
    }
    if (sales_category_exists($nicheInput)) {
        return ['is_category' => true, 'niche_label' => $nicheInput, 'search_term' => $nicheInput, 'niche_keyword' => '', 'error' => ''];
    }
    $keyword = trim($keywordInput) !== '' ? trim($keywordInput) : $nicheInput;
    $group = sales_keyword_group_touch($nicheInput, $keyword);
    return [
        'is_category'   => false,
        'niche_label'   => $group['name'],
        'search_term'   => $keyword,
        'niche_keyword' => $keyword,
        'error'         => '',
    ];
}

/* --------------------------------------------------------------- DataForSEO */

/** One category search near one lat/lng. $lat/$lng are the plain decimal strings fleet.db's cities table already stores. */
/**
 * $niche is EITHER a real DataForSEO category slug OR free-text to match against
 * a business's own listing name — confirmed live 2026-11-27: `title` is a genuine
 * server-side filter, not just an echoed-back label (a niche like "foundation
 * repair" has no real GMB category at all — Google's own taxonomy doesn't have
 * one either — but `title: "foundation repair"` alone, no category, correctly
 * returned Olshan Foundation Repair, Alpha Foundation Repair, JB Quality
 * Foundation Repair, etc., not generic concrete contractors). $isCategory tells
 * this which field to put it in; the caller decides via sales_category_exists().
 */
function sales_dataforseo_business_search(array $c, string $niche, bool $isCategory, string $lat, string $lng, int $radiusKm, int $limit): array
{
    $radiusKm = max(1, min(100000, $radiusKm));
    $limit    = max(1, min(1000, $limit));
    $task = [
        'location_coordinate' => $lat . ',' . $lng . ',' . $radiusKm,
        'limit'               => $limit,
    ];
    $task[$isCategory ? 'categories' : 'title'] = $isCategory ? [$niche] : $niche;
    $r = infra_kw_dfs_post($c, 'business_data/business_listings/search/live', $task);
    $cost = (float) ($r['cost'] ?? 0);
    if (!$r['ok']) return ['ok' => false, 'msg' => $r['msg'], 'items' => [], 'cost' => $cost];
    $items = $r['result'];
    if (isset($items[0]['items']) && is_array($items[0]['items'])) $items = $items[0]['items'];
    return ['ok' => true, 'msg' => '', 'items' => $items, 'cost' => $cost];
}

/**
 * Keyword-GROUP searches use THIS endpoint, not sales_dataforseo_business_search()'s
 * `title` field — confirmed against DataForSEO's own docs 2026-11-27: `title` on
 * business_listings/search is a literal filter on the business's own LISTING NAME,
 * querying DataForSEO's indexed snapshot of Maps data, not a live search. A real
 * business like "WebFX" or "SmartSites" never matches a title filter of "digital
 * marketing agency" even though Google Maps itself would surface it for that exact
 * search — which is why a keyword search was returning a small fraction of what
 * typing the same phrase into Google Maps shows. serp/google/maps/live/advanced is
 * DataForSEO's actual live Google Maps SERP scrape for a keyword — what Scott is
 * comparing against when he says "I go onto Google Maps and type X."
 *
 * This endpoint takes a zoom LEVEL (3-21), not a radius in km, for its
 * location_coordinate (unlike business_listings/search's lat,lng,radius_km) —
 * sales_radius_km_to_zoom() is a documented bucket-approximation, not an exact
 * conversion (Google's zoom-to-ground-distance relationship depends on viewport
 * size and latitude, neither of which DataForSEO's crawler publishes), same
 * "close enough for this tool's purpose" spirit as sales_resolve_cities()'s
 * population-ranked-city stand-in for a real CBSA/metro table.
 *
 * Response item field names (title/domain/url/phone/rating.value/rating.votes_count)
 * are IDENTICAL to business_listings/search's, confirmed against DataForSEO's docs —
 * the CLI worker's existing item-parsing loop needs no changes for this item shape.
 */
function sales_radius_km_to_zoom(float $radiusKm): int
{
    if ($radiusKm <= 2)   return 15;
    if ($radiusKm <= 5)   return 13;
    if ($radiusKm <= 10)  return 12;
    if ($radiusKm <= 20)  return 11;
    if ($radiusKm <= 50)  return 10;
    if ($radiusKm <= 100) return 9;
    return 8;
}

/** @return array{ok:bool,msg:string,items:array,cost:float} same shape sales_dataforseo_business_search() returns. */
function sales_dataforseo_maps_search(array $c, string $keyword, string $lat, string $lng, int $radiusKm, int $depth): array
{
    $zoom  = sales_radius_km_to_zoom($radiusKm);
    $depth = max(1, min(700, $depth));
    $task = [
        'keyword'             => $keyword,
        'location_coordinate' => $lat . ',' . $lng . ',' . $zoom . 'z',
        'language_code'       => 'en',
        'device'              => 'desktop',
        'depth'               => $depth,
    ];
    $r = infra_kw_dfs_post($c, 'serp/google/maps/live/advanced', $task);
    $cost = (float) ($r['cost'] ?? 0);
    if (!$r['ok']) return ['ok' => false, 'msg' => $r['msg'], 'items' => [], 'cost' => $cost];
    $items = $r['result'];
    if (isset($items[0]['items']) && is_array($items[0]['items'])) $items = $items[0]['items'];
    return ['ok' => true, 'msg' => '', 'items' => $items, 'cost' => $cost];
}

/**
 * Many cities' worth of the SAME search (a discovery run is always all-category or
 * all-keyword-group, never mixed) overlapped via infra_kw_dfs_post_many() instead of
 * one city at a time — same concurrency pattern already proven against this exact
 * API elsewhere in this app (admin/infra/lib/rank_audit.php, index_audit.php,
 * research.php). DataForSEO's live/advanced endpoints only ever take one task per
 * request body, so this is many separate concurrent single-task requests, not one
 * batched request — matches sales_dataforseo_business_search()/_maps_search()'s own
 * category-only call shape (the CLI worker only ever invokes the category function
 * with $isCategory=true; its 'title' mode is unused from this call site).
 * @param array $cities each needs city/ss/lat/lng/radius_km, same shape the CLI worker already carries
 * @return array same length/order as $cities, each {ok,msg,items,cost}
 */
function sales_dataforseo_search_many(array $c, array $cities, bool $isCategory, string $searchTerm, int $limit, int $concurrency): array
{
    $path = $isCategory ? 'business_data/business_listings/search/live' : 'serp/google/maps/live/advanced';
    $tasks = array_map(function ($city) use ($isCategory, $searchTerm, $limit) {
        $radiusKm = max(1, min(100000, (int) ($city['radius_km'] ?? 20)));
        if ($isCategory) {
            return [
                'location_coordinate' => $city['lat'] . ',' . $city['lng'] . ',' . $radiusKm,
                'limit'               => max(1, min(1000, $limit)),
                'categories'          => [$searchTerm],
            ];
        }
        $zoom = sales_radius_km_to_zoom($radiusKm);
        return [
            'keyword'             => $searchTerm,
            'location_coordinate' => $city['lat'] . ',' . $city['lng'] . ',' . $zoom . 'z',
            'language_code'       => 'en',
            'device'              => 'desktop',
            'depth'               => max(1, min(700, $limit)),
        ];
    }, $cities);

    $raw = infra_kw_dfs_post_many($c, $path, $tasks, $concurrency);
    return array_map(function ($r) {
        if (!$r['ok']) return ['ok' => false, 'msg' => $r['msg'], 'items' => [], 'cost' => $r['cost']];
        $items = $r['result'];
        if (isset($items[0]['items']) && is_array($items[0]['items'])) $items = $items[0]['items'];
        return ['ok' => true, 'msg' => '', 'items' => $items, 'cost' => $r['cost']];
    }, $raw);
}

/**
 * Per-DOMAIN Google Ads check via serp/google/ads_advertisers' sibling
 * endpoint, serp/google/ads_search/live/advanced — real data from Google's own
 * Ads Transparency platform (adstransparency.google.com), not a live-rendered
 * SERP. This replaces an earlier design that searched each city's organic
 * SERP for type='paid'/'local_services' items: confirmed live 2027-01-02 that
 * approach returns ZERO ad data on this DataForSEO account even for
 * guaranteed-to-be-running-ads queries ("personal injury lawyer" in Los
 * Angeles) — true of the OLD proven infra_serp_fetch() too, not just new code,
 * so it's Google suppressing ad rendering for automated/proxy traffic, not a
 * bug. ads_advertisers (keyword-based, "who's advertising for X") was also
 * tried and rejected: it only accepts NATIONAL location codes (a real city
 * code and a real state code were both rejected live), and most results carry
 * an advertiser TITLE with no domain to match against a saved lead. ads_search
 * with `target=domain` has neither problem — it answers the question this
 * tool actually needs ("is THIS domain running ads") directly, no location
 * targeting or name-matching required.
 *
 * `target` must be the bare host, no `www.` — confirmed live: www.geico.com
 * returned empty while geico.com (same site) returned 40 real ads.
 * sales_normalize_domain() already strips it.
 *
 * A domain with no ad history isn't an error, it's the single most common
 * real answer — DataForSEO reports it as task status_code 40102 "No Search
 * Results," which infra_kw_dfs_interpret() (shared by every DataForSEO caller)
 * treats as ok:false like any other failure. Re-interpreted to ok:true/empty
 * here rather than changing the shared interpreter for every other caller.
 *
 * @param string[] $domains bare hosts, no scheme/www
 * @return array<string,array{ok:bool,msg:string,items:array,cost:float}> keyed by domain, same domains as input
 */
function sales_dataforseo_ads_search_many(array $c, array $domains, int $concurrency): array
{
    $domains = array_values(array_unique(array_filter($domains)));
    $tasks = array_map(fn($domain) => ['target' => $domain, 'language_code' => 'en'], $domains);
    $raw = infra_kw_dfs_post_many($c, 'serp/google/ads_search/live/advanced', $tasks, $concurrency);

    $out = [];
    foreach ($domains as $i => $domain) {
        $r = $raw[$i];
        if (!$r['ok'] && str_contains($r['msg'], 'No Search Results')) {
            $out[$domain] = ['ok' => true, 'msg' => '', 'items' => [], 'cost' => $r['cost']];
            continue;
        }
        if (!$r['ok']) {
            $out[$domain] = ['ok' => false, 'msg' => $r['msg'], 'items' => [], 'cost' => $r['cost']];
            continue;
        }
        $items = $r['result'];
        if (isset($items[0]['items']) && is_array($items[0]['items'])) $items = $items[0]['items'];
        $out[$domain] = ['ok' => true, 'msg' => '', 'items' => $items, 'cost' => $r['cost']];
    }
    return $out;
}

/**
 * Turns one domain's raw ads_search items into the two sales_prospects columns.
 * Presence of ANY item on record = 'yes' — no recency cutoff is applied here
 * (see the google_ads_flag migration comment for why); detail carries the most
 * recently-shown ad's date and title so a human can judge currency at a glance.
 * @return array{flag:string,detail:string} flag is '' or 'yes'
 */
function sales_classify_ad_activity(array $items): array
{
    if (!$items) return ['flag' => '', 'detail' => ''];
    usort($items, fn($a, $b) => strcmp((string) ($b['last_shown'] ?? ''), (string) ($a['last_shown'] ?? '')));
    $top = $items[0];
    $shown = (string) ($top['last_shown'] ?? '');
    $title = (string) ($top['title'] ?? '');
    $detail = trim(($shown !== '' ? 'Last seen ' . substr($shown, 0, 10) : 'Seen on record') . ($title !== '' ? " — \"$title\"" : ''));
    return ['flag' => 'yes', 'detail' => $detail];
}

/**
 * Ahrefs' real Domain Rating (0-100) — confirmed live 2026-11-27 against the
 * account's real key: h-md.com (a small local med spa) came back 12.0, bbc.com
 * 93.0 — the familiar, immediately-readable scale, unlike DataForSEO's
 * backlinks/bulk_ranks/live (a raw 0-1000 PageRank-style graph score that
 * scored a content-free placeholder domain nearly as high as bbc.com).
 * One domain per request — this endpoint takes a single `target`, no batching —
 * so sales_ahrefs_bulk_rank() below paces calls to stay under the account's
 * rate limit rather than sending them all at once.
 *
 * Ahrefs reports no dollar cost in the response body — it bills in API UNITS
 * against the account's plan, reported only in the `x-api-units-cost-total`
 * response HEADER (confirmed live: a single domain-rating call cost 50 units).
 * Captured via infra_http()'s capture_headers option.
 * @return array{rank:?float,units:int}
 */
function sales_ahrefs_domain_rank(array $c, string $domain): array
{
    require_once __DIR__ . '/../admin/infra/lib/keywords.php';
    $url = 'https://api.ahrefs.com/v3/site-explorer/domain-rating?target=' . urlencode($domain)
         . '&date=' . gmdate('Y-m-d') . '&protocol=https';
    $r = infra_http('GET', $url, ['headers' => infra_kw_ahrefs_headers($c), 'timeout' => 30, 'capture_headers' => true]);
    $units = (int) ($r['headers']['x-api-units-cost-total'] ?? 0);
    if ($r['error'] !== '' || $r['code'] !== 200 || !is_array($r['json'])) return ['rank' => null, 'units' => $units];
    $dr = $r['json']['domain_rating']['domain_rating'] ?? null;
    return ['rank' => $dr !== null ? (float) $dr : null, 'units' => $units];
}

/**
 * @param string[] $domains bare hosts, no scheme/www
 * @param ?callable $onProgress called (doneCount, total, domain) after each lookup —
 *   lets a long paced run (this is N real network calls, not one batch) report live
 *   progress instead of going silent until every domain is done.
 * @return array{ranks:array<string,?float>,units_total:int} ranks only for domains Ahrefs actually answered
 */
function sales_ahrefs_bulk_rank(array $c, array $domains, ?callable $onProgress = null): array
{
    $domains = array_values(array_unique(array_filter($domains)));
    $total = count($domains);
    $ranks = []; $unitsTotal = 0;
    foreach ($domains as $i => $domain) {
        if ($i > 0) usleep(SALES_AHREFS_RATE_DELAY_US);
        $r = sales_ahrefs_domain_rank($c, $domain);
        $unitsTotal += $r['units'];
        if ($r['rank'] !== null) $ranks[$domain] = $r['rank'];
        if ($onProgress) $onProgress($i + 1, $total, $domain);
    }
    return ['ranks' => $ranks, 'units_total' => $unitsTotal];
}

/* ----------------------------------------------------- plain-site checks */

function sales_normalize_domain(string $urlOrDomain): string
{
    $s = trim($urlOrDomain);
    if ($s === '') return '';
    if (!preg_match('#^https?://#i', $s)) $s = 'https://' . $s;
    $host = (string) (parse_url($s, PHP_URL_HOST) ?: '');
    $host = strtolower($host);
    if (strncmp($host, 'www.', 4) === 0) $host = substr($host, 4);
    return $host;
}

/**
 * One GET of a business's own homepage — shared by sales_check_wordpress(),
 * sales_detect_office_cities(), and sales_clone_sketch() so each business
 * costs ONE fetch, not two or three; all of them read from the SAME downloaded
 * body instead of each re-requesting the page. follow_redirects=true because a
 * lead's saved `website_url` is whatever the ORIGINAL Maps-era discovery
 * resolved — confirmed live 2026-12-31 that a real lead's stored URL
 * (http://www.…) now 301s, and without this flag every check above silently
 * got the ~170-byte redirect stub instead of the real page.
 */
function sales_fetch_homepage(string $url): array
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    return infra_http('GET', $url, ['timeout' => 12, 'verify' => false, 'follow_redirects' => true]);
}

/**
 * The quick, no-extra-fetch WordPress signal — a business's own homepage body
 * already carries this most of the time. Pulled out so the one-at-a-time path
 * below and the concurrent discovery path (sales_check_businesses_concurrent())
 * can't drift apart on what counts as a match.
 */
function sales_wp_markers_match(string $body): bool
{
    return stripos($body, 'wp-content/') !== false
        || stripos($body, 'wp-includes/') !== false
        || (bool) preg_match('/<meta[^>]+name=["\']generator["\'][^>]+content=["\']WordPress/i', $body);
}

/**
 * Best-effort, not a guarantee — labelled as a heuristic in the results table.
 * $fetched lets a caller that already downloaded the homepage (sales_fetch_homepage())
 * pass that body in rather than triggering a second network request for it.
 */
function sales_check_wordpress(string $url, ?array $fetched = null): string
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    $r = $fetched ?? sales_fetch_homepage($url);
    if ($r['error'] === '' && $r['code'] >= 200 && $r['code'] < 400 && $r['raw'] !== '' && sales_wp_markers_match($r['raw'])) {
        return 'yes';
    }
    // Secondary check: the WP REST API root always carries a 'namespaces' array.
    $r2 = infra_http('GET', rtrim($url, '/') . '/wp-json/', ['timeout' => 10, 'verify' => false]);
    if ($r2['error'] === '' && is_array($r2['json']) && isset($r2['json']['namespaces'])) return 'yes';

    if ($r['error'] === '' && $r['code'] > 0) return 'no';   // the site answered, just not as WordPress
    return 'unknown';                                          // couldn't reach the site at all
}

/**
 * Plain case-insensitive substring check for a phrase on a business's own
 * homepage — the manual QA step for a keyword-group lead (a Maps SERP hit
 * doesn't guarantee the business's own site mentions the phrase at all).
 * $fetched reuses whatever sales_fetch_homepage() already downloaded, same
 * one-fetch-per-business pattern as sales_check_wordpress()/office detection.
 */
function sales_check_homepage_keyword(array $fetched, string $phrase): bool
{
    if ($phrase === '' || $fetched['raw'] === '') return false;
    return stripos($fetched['raw'], $phrase) !== false;
}

/**
 * Best-effort Facebook page link, parsed from a business's own already-
 * downloaded homepage body — free, no extra network call, same one-fetch-
 * per-business pattern as sales_detect_office_cities(). Picks the first match
 * (the common "Follow us" header/footer link) and strips common tracking
 * params Facebook links regularly carry. Rejects Facebook's own generic
 * share/plugin boilerplate URLs (e.g. a "Share on Facebook" button embed),
 * which are not a real business page.
 */
function sales_find_facebook_url(array $fetched): ?string
{
    $body = $fetched['raw'] ?? '';
    if ($body === '' || $fetched['error'] !== '') return null;
    if (!preg_match('~https?://(?:www\.)?facebook\.com/[^\s"\'<>]+~i', $body, $m)) return null;
    $url = rtrim($m[0], '/');
    $url = (string) preg_replace('/[?&](?:fbclid|ref|utm_[a-z]+)=[^&]*/i', '', $url);
    if (preg_match('~facebook\.com/(sharer|plugins|dialog|tr\?)~i', $url)) return null;
    return $url;
}

/**
 * Follows Google's click-tracking wrapper to the real bbb.org destination,
 * WITHOUT requiring that final page to actually load — confirmed live
 * 2026-12-20 that bbb.org sits behind a Cloudflare bot challenge (a 403 "Just a
 * moment..." page) that a plain curl GET can never pass, no matter the User-
 * Agent sent. admin/infra/lib/serp.php's shared infra_serp_resolve_redirect()
 * only accepts a chain that ends in a real 200, which is correct for ITS
 * caller (infra_serp_find_sources() wants fetchable citation pages) but wrong
 * here: the redirect chain's own Location headers already reveal the real
 * bbb.org URL (confirmed live via the 302 on google.com/goto's second hop) —
 * that destination is real and correct even though BBB's own server then
 * refuses US specifically. Stops as soon as the chain reaches a bbb.org host,
 * without fetching it.
 */
function sales_resolve_bbb_redirect(string $wrapperUrl, int $maxHops = 4): ?string
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    $current = $wrapperUrl;
    $uaHeader = ['User-Agent: Mozilla/5.0 (compatible; PlusCitiesResearchBot/1.0)'];
    for ($i = 0; $i < $maxHops; $i++) {
        $host = strtolower((string) parse_url($current, PHP_URL_HOST));
        if ($host === 'bbb.org' || str_ends_with($host, '.bbb.org')) return $current;
        $r = infra_http('GET', $current, ['timeout' => 15, 'capture_headers' => true, 'headers' => $uaHeader]);
        if (in_array($r['code'], [301, 302, 303, 307, 308], true) && !empty($r['headers']['location'])) {
            $current = $r['headers']['location'];
            continue;
        }
        return null; // never reached bbb.org and nothing left to follow
    }
    return null;
}

/**
 * Does this SERP item's own title actually name the business, not just share
 * its city/category? A BBB result's title is normally "{Business Name} | BBB
 * Business Profile" when it IS that business, and something generic like
 * "Septic Tank Contractors near Corpus Christi, TX" or another business's own
 * name entirely when Google fell back past the quoted phrase (see
 * sales_find_bbb_profile()'s caller comment). Normalizes both strings
 * (lowercase, strip the title's own boilerplate suffix, collapse punctuation
 * to spaces) and requires one to contain the other — loose enough for minor
 * punctuation/suffix differences ("A+ Septic" vs "A Plus Septic LLC"), strict
 * enough to reject an unrelated business or a bare category page.
 */
function sales_bbb_title_matches(string $businessName, string $itemTitle): bool
{
    $normalize = function (string $s): string {
        $s = strtolower($s);
        $s = preg_replace('/\|\s*bbb\s*business\s*profile\s*$/', '', $s) ?? $s;
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    };
    $name = $normalize($businessName);
    $title = $normalize($itemTitle);
    if ($name === '' || $title === '') return false;
    return str_contains($title, $name) || str_contains($name, $title);
}

/**
 * Searches for this business's BBB (Better Business Bureau) profile via a
 * DataForSEO organic SERP lookup (serp/google/organic/live/advanced — the
 * same endpoint and real per-call $ cost admin/infra/lib/serp.php already
 * uses, reused rather than a second hand-rolled SERP call per CLAUDE.md's
 * one-module-per-API rule) and, if a bbb.org result is found, fetches that
 * profile page itself for its letter-grade rating (A+ through F — BBB's own
 * scale). Best-effort, like sales_check_wordpress()/sales_detect_office_cities()
 * — BBB's page markup isn't a stable public API, so a found profile with no
 * parseable rating still saves the URL alone rather than nothing.
 * @return array{url:?string,rating:?string,accredited:?string,cost:float}
 */
function sales_find_bbb_profile(array $c, string $businessName, string $city, string $state): array
{
    require_once __DIR__ . '/../admin/infra/lib/serp.php';
    // site: restricts Google itself to bbb.org's own pages — confirmed live
    // 2026-12-20 that the earlier "{business} {city} {state} bbb.org" plain-text
    // query (bbb.org as a keyword, not a site restriction) regularly surfaced one
    // of BBB's own CATEGORY/directory pages (e.g. bbb.org/us/tx/houston/category/
    // roofing-contractors-4341) ahead of the actual business profile — those rank
    // well for generic "{category} {city} bbb" phrasing and matched the old
    // domain-only check just as well as a real profile would.
    $query = trim('site:bbb.org "' . $businessName . '" ' . $city . ' ' . $state);
    $r = infra_kw_dfs_post($c, 'serp/google/organic/live/advanced', [
        'keyword'       => $query,
        'location_code' => 2840,
        'language_code' => 'en',
        'device'        => 'desktop',
        'depth'         => 10,
    ]);
    $cost = (float) ($r['cost'] ?? 0);
    if (!$r['ok']) return ['url' => null, 'rating' => null, 'accredited' => null, 'cost' => $cost];

    $items = (array) ($r['result'][0]['items'] ?? []);
    $bbbUrl = null;
    foreach ($items as $it) {
        if (($it['type'] ?? '') !== 'organic') continue;
        // The quoted business name in the query above is a REQUEST, not a guarantee —
        // confirmed live 2026-12-20 that when BBB has no listing matching the quoted
        // phrase, Google silently drops the quote constraint and still returns bbb.org
        // category/profile pages for the surrounding city+state terms. Without this
        // check, the /profile/ path check below alone happily accepted the first
        // UNRELATED business's profile that happened to rank (confirmed live: two
        // different real businesses both got matched to the exact same third
        // business's BBB page). Checking the item's own title against the business
        // name BEFORE resolving anything is the only signal available here that
        // actually verifies identity — the resolved bbb.org page itself can't be
        // fetched to double-check (see sales_resolve_bbb_redirect()'s docblock).
        if (!sales_bbb_title_matches($businessName, (string) ($it['title'] ?? ''))) continue;
        $domain = infra_serp_organic_domain($it);
        if (strcasecmp($domain, 'bbb.org') !== 0 && !str_ends_with(strtolower($domain), '.bbb.org')) continue;
        // `url` on every organic item is Google's own click-tracking wrapper
        // (https://google.com/goto?url=<opaque-token>), NOT a real page — same
        // behavior admin/infra/lib/serp.php's own docblock documents. Resolved
        // via sales_resolve_bbb_redirect() (NOT the shared infra_serp_resolve_
        // redirect() — see that function's own doc comment for why bbb.org
        // specifically needs a different stopping rule).
        $resolved = sales_resolve_bbb_redirect((string) ($it['url'] ?? ''));
        if ($resolved === null) continue;
        // A real business profile URL always has a /profile/ path segment
        // (bbb.org/us/{st}/{city}/profile/{category}/{business-slug}-{id}) —
        // category, search, and directory pages never do. Checked on the
        // RESOLVED url, not the wrapper, since the wrapper's opaque token gives
        // no path to check at all.
        if (!str_contains(strtolower($resolved), '/profile/')) continue;
        $bbbUrl = $resolved;
        break; // first (highest-ranked) real profile match only
    }
    if ($bbbUrl === null) return ['url' => null, 'rating' => null, 'accredited' => null, 'cost' => $cost];

    // Real, correct URL at this point — but bbb.org itself sits behind a
    // Cloudflare bot challenge (confirmed live 2026-12-20: a 403 "Just a
    // moment..." page, not the real profile) that a plain curl GET can't pass
    // regardless of User-Agent. This fetch is expected to fail outright for
    // most leads — the checks below simply won't match against a challenge
    // page's HTML, so rating/accredited stay null and only $bbbUrl is saved,
    // which is still real and useful on its own (the "best-effort, URL alone
    // beats nothing" behavior this function already documents up top).
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    $page = infra_http('GET', $bbbUrl, ['timeout' => 12, 'verify' => false]);
    $rating = null;
    $accredited = null;
    if ($page['error'] === '' && $page['raw'] !== '') {
        if (preg_match('/BBB\s+Rating\s*:?\s*(?:<[^>]*>\s*)*([A-F][+-]?)\b/i', $page['raw'], $m)) {
            $rating = strtoupper($m[1]);
        }
        // Accreditation is a real signal worth surfacing on its own, not just the
        // letter grade — an accredited business paid BBB a fee to be reviewed and
        // listed, which plenty of small operators skip, so it's a rough proxy for
        // "established enough to already spend on being found." Checked for the
        // NEGATIVE phrasing first — "Not BBB Accredited" contains "BBB Accredited"
        // as a substring, so checking the positive phrase first would misread
        // every non-accredited profile as accredited.
        if (preg_match('/Not\s+BBB\s+Accredited/i', $page['raw'])) {
            $accredited = 'no';
        } elseif (preg_match('/BBB\s+Accredited/i', $page['raw'])) {
            $accredited = 'yes';
        }
    }
    return ['url' => $bbbUrl, 'rating' => $rating, 'accredited' => $accredited, 'cost' => $cost];
}

/** Exact match (case-insensitive) against the real `cities` table — guards the text-pattern fallback below from matching arbitrary capitalized words. */
function sales_city_is_real(string $city, string $ss): bool
{
    static $cache = [];
    $key = strtolower($city) . '|' . strtoupper($ss);
    if (isset($cache[$key])) return $cache[$key];
    $stmt = sales_fleet_db()->prepare('SELECT 1 FROM cities WHERE LOWER(city) = LOWER(?) AND ss = ? LIMIT 1');
    $stmt->execute([$city, strtoupper($ss)]);
    return $cache[$key] = (bool) $stmt->fetchColumn();
}

/** Recursively walks arbitrary JSON-LD data (handles @graph, nested address/department/location blocks) collecting every addressLocality+addressRegion pair found anywhere in the tree. */
function sales_extract_jsonld_addresses($data, array &$found): void
{
    if (!is_array($data)) return;
    if (isset($data['addressLocality'])) {
        $city = trim((string) $data['addressLocality']);
        $region = trim((string) ($data['addressRegion'] ?? ''));
        $ss = strtoupper($region);
        if (strlen($ss) !== 2) { // addressRegion is sometimes a full name ("Texas"), not an abbreviation
            $match = array_search(ucwords(strtolower($region)), sales_us_states(), true);
            $ss = $match !== false ? $match : '';
        }
        if ($city !== '' && isset(sales_us_states()[$ss])) {
            $found[$city . ', ' . $ss] = true;
        }
    }
    foreach ($data as $v) {
        if (is_array($v)) sales_extract_jsonld_addresses($v, $found);
    }
}

/**
 * Best-effort office location(s) from a business's own homepage — free, no paid
 * API, reusing whatever sales_fetch_homepage() already downloaded. JSON-LD
 * structured address data first (the most reliable signal when a site has it —
 * handles multi-location businesses via the recursive @graph/department walk
 * above), falling back to a plain-text "City, ST" pattern validated against the
 * real `cities` table so an arbitrary capitalized phrase can't be mistaken for one.
 * Returns every DISTINCT city found, not just the first — many real businesses
 * list more than one office.
 * @return string[] e.g. ["Dallas, TX", "Fort Worth, TX"]
 */
function sales_detect_office_cities(array $fetched): array
{
    $body = $fetched['raw'] ?? '';
    if ($body === '' || $fetched['error'] !== '') return [];
    $found = [];

    if (preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $body, $m)) {
        foreach ($m[1] as $jsonBlock) {
            $data = json_decode(trim($jsonBlock), true);
            if (is_array($data)) sales_extract_jsonld_addresses($data, $found);
        }
    }

    if (!$found) {
        $text = strip_tags($body);
        if (preg_match_all('/\b([A-Z][a-zA-Z.\'-]+(?:\s[A-Z][a-zA-Z.\'-]+){0,3}),\s*([A-Z]{2})\b/', $text, $tm, PREG_SET_ORDER)) {
            foreach ($tm as $match) {
                $cityName = trim($match[1]);
                $ss = strtoupper($match[2]);
                if (!isset(sales_us_states()[$ss]) || !sales_city_is_real($cityName, $ss)) continue;
                $found[$cityName . ', ' . $ss] = true;
            }
        }
    }
    return array_keys($found);
}

/**
 * What "it's actually a generalist, not a specialist" looks like is different
 * per trade family — a home-repair generalist (roofing/plumbing/HVAC/etc.)
 * isn't the same signal as a non-specialist medical spa (a primary-care
 * clinic or plain salon offering a treatment or two on the side). Keyed by
 * the same niche string sales_prospects.niche stores. Returns [] for any
 * niche with no family defined yet (e.g. 'digital marketing agency') — the
 * caller treats that as "focus not checkable," not as "generalist."
 * @return string[]
 */
function sales_service_focus_out_of_category_terms(string $niche): array
{
    $homeTrades = [
        'roofing', 'roof repair', 'plumbing', 'plumber', 'hvac', 'heating and air',
        'electrician', 'electrical contractor', 'landscaping', 'lawn care',
        'pest control', 'exterminator', 'siding contractor', 'window installation',
        'painting contractor', 'general contractor', 'remodeling', 'deck builder',
        'fencing', 'garage door', 'pressure washing', 'handyman',
    ];
    $medSpaAdjacent = [
        'primary care', 'family medicine', 'general dentistry', 'dental cleaning',
        'veterinary', 'hair salon', 'haircut', 'nail salon', 'manicure', 'pedicure',
        'barbershop', 'massage therapy', 'urgent care', 'walk-in clinic',
    ];
    if (in_array($niche, ['Foundation repair', 'septic_system_service', 'water_damage_restoration_service'], true)) {
        return $homeTrades;
    }
    if ($niche === 'medical_spa') {
        return $medSpaAdjacent;
    }
    return [];
}

/**
 * Two questions about a saved lead's own homepage, from ONE already-fetched
 * page (reuses $fetched exactly like sales_detect_office_cities() does — no
 * second request): does it actually talk about this niche at all (relevance),
 * and if so, does it read like a specialist or a generalist that also does
 * this trade (focus)? See includes/sales_detect_service_focus_cli.php for the
 * job that calls this at scale.
 *
 * Calibrated 2027-01-01 against 8 real "Foundation repair" leads before being
 * trusted at scale (the Clone Detector's own hash-vs-shingle lesson applies
 * here too): a random sample turned up real misses in BOTH directions —
 * floridianconcretelifting.com never once says the word "foundation" despite
 * genuinely being a specialist (concrete lifting IS foundation repair), while
 * cruzroofingandsiding.com and bradspatiosandscreenrooms.com matched the
 * "foundation repair" search yet mention none of this niche's real service
 * terms at all. That's why relevance checks the niche's WHOLE real service
 * list (sales_crm_niche_services(), the same data the site-builder uses),
 * not one hardcoded word.
 *
 * @return array{relevance:string, relevance_detail:string, focus:string, focus_detail:string}
 *   relevance: ''|'related'|'irrelevant' (blank when this niche has no real
 *   service list yet, e.g. 'digital marketing agency' — not the same as a
 *   genuine non-match). focus: ''|'specialist'|'generalist' (blank whenever
 *   relevance isn't 'related', or this niche has no out-of-category term
 *   list defined — see sales_service_focus_out_of_category_terms()).
 */
function sales_classify_service_focus(string $niche, array $fetched): array
{
    $blank = ['relevance' => '', 'relevance_detail' => '', 'focus' => '', 'focus_detail' => ''];
    $body = $fetched['raw'] ?? '';
    if ($body === '' || ($fetched['error'] ?? '') !== '') return $blank;

    require_once __DIR__ . '/sales_crm_demo.php';
    $ownTerms = array_column(sales_crm_niche_services($niche), 'label');
    if (!$ownTerms) return $blank; // no service list for this niche — not checkable, not "irrelevant"

    $text = strtolower(strip_tags($body));
    $matchedOwn = array_values(array_filter($ownTerms, fn($term) => str_contains($text, strtolower($term))));
    if (!$matchedOwn) {
        return ['relevance' => 'irrelevant', 'relevance_detail' => '', 'focus' => '', 'focus_detail' => ''];
    }

    $outOfCategory = sales_service_focus_out_of_category_terms($niche);
    $matchedOther = array_values(array_filter($outOfCategory, fn($term) => str_contains($text, strtolower($term))));

    return [
        'relevance'        => 'related',
        'relevance_detail' => implode(', ', array_slice($matchedOwn, 0, 5)),
        'focus'            => $outOfCategory ? ($matchedOther ? 'generalist' : 'specialist') : '',
        'focus_detail'     => implode(', ', array_slice($matchedOther, 0, 5)),
    ];
}

/**
 * Best-effort "is this homepage a copy of a mass-produced template" signal — real
 * rank-and-rent/lead-gen operators spin up many city-branded domains from ONE
 * shared site template, swapping the city/phone AND a few other per-instance
 * details (a "nearby towns we serve" list, a testimonial name) per domain
 * (confirmed live 2026-12-31: vicksburgconcreterepairandleveling.com's own
 * footer still read "Shreveport Concrete Repair And Leveling," a leftover from
 * the template it was cloned from — and shreveportconcreterepairandleveling.com
 * really is a saved lead in this same database). An exact full-page hash was
 * tried FIRST and confirmed, against that real pair, to miss the match — the
 * two pages are mostly identical but not byte-for-byte, because of those other
 * per-instance details. What's here instead is a "sketch": break the stripped
 * page text into overlapping 6-word shingles, hash each one, and keep the 24
 * smallest hash values (a standard cheap near-duplicate-detection trick — no
 * library, just sort-and-slice). Two pages sharing most of their wording keep
 * most of the same smallest-hashes even where a few sections differ; two
 * unrelated pages essentially never do. Calibrated live 2026-12-31: the real
 * Vicksburg/Shreveport pair shares 12 of 24 sketch values; three confirmed-
 * unrelated real leads (salinafoundationrepair.com, conroefoundationrepairpros.com,
 * foundationrepairmishawaka.com) share 0-2 of 24 with each other and with
 * Vicksburg. sales_clone_siblings() flags a match at >= 8/24 — well above that
 * noise floor, well below the one real confirmed match.
 *
 * Strips the lead's own city and every digit (phone numbers, zips, copyright
 * years) out of the visible text first. Deliberately does NOT also strip the
 * business name's other words (e.g. "concrete," "repair," "leveling") —
 * confirmed live 2026-12-31 that doing so (on a lead literally named
 * "Shreveport Concrete Repair And Leveling") gutted that exact service-type
 * wording from the ENTIRE page, which is precisely the generic template text
 * this function needs intact to prove two clones share it. Only a proper-noun
 * place name is safe to remove as "this lead's own variable"; the rest of a
 * business name is core content, not a per-clone swap.
 *
 * Returns null when there isn't enough real content left to sketch reliably
 * (a dead/parked/error page, or a page that's mostly images/script) rather
 * than risk two near-empty pages falsely "matching" each other.
 * @return int[]|null up to 24 ints, ascending
 */
function sales_clone_sketch(array $fetched, string $city): ?array
{
    $body = $fetched['raw'] ?? '';
    if ($body === '' || $fetched['error'] !== '') return null;

    $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body);
    $text = strtolower(strip_tags($html));
    $text = (string) preg_replace('/\d+/', ' ', $text); // phone numbers, years, zips — not template signal

    $cityToken = preg_quote(strtolower(trim($city)), '/');
    if ($cityToken !== '' && strlen($cityToken) >= 3) {
        $text = (string) preg_replace('/\b' . $cityToken . '\b/', ' ', $text);
    }
    $text = (string) preg_replace('/[^a-z\s]/', ' ', $text);
    $text = trim((string) preg_replace('/\s+/', ' ', $text));
    if (strlen($text) < 400) return null; // too little left to sketch reliably

    $words = explode(' ', $text);
    $shingleLen = 6;
    $hashes = [];
    for ($i = 0; $i + $shingleLen <= count($words); $i++) {
        $hashes[] = hexdec(substr(sha1(implode(' ', array_slice($words, $i, $shingleLen))), 0, 8));
    }
    sort($hashes);
    return array_slice(array_values(array_unique($hashes)), 0, 24);
}

/** How sales_clone_sketch()'s int[] is actually stored in the clone_fingerprint TEXT column. */
function sales_clone_sketch_encode(array $sketch): string
{
    return implode(',', $sketch);
}

/** @return int[] */
function sales_clone_sketch_decode(string $encoded): array
{
    if ($encoded === '') return [];
    return array_map('intval', explode(',', $encoded));
}

/**
 * Every OTHER saved lead (any niche — the same lead-gen network can run more
 * than one service template) whose own sketch shares at least 8 of 24 values
 * with $sketch — the clone's "who else is built from this same site" list,
 * via sales_clone_sketch()'s near-duplicate overlap, not exact equality (an
 * exact-hash version was tried first and missed the one real confirmed pair —
 * see that function's docblock for the live calibration numbers behind 8/24).
 * Loads every OTHER lead's stored sketch and compares in PHP, not SQL — there's
 * no way to express "array overlap count" as a single indexed WHERE clause.
 * Fine at current scale (low thousands of checked leads); would need an actual
 * near-duplicate index (e.g. LSH banding) to stay cheap at a much larger scale,
 * not attempted here as that scale doesn't exist yet. Excludes $excludeId (the
 * lead being checked right now).
 * @param int[] $sketch
 * @return array<array{id:int,domain:string}>
 */
function sales_clone_siblings(array $sketch, int $excludeId): array
{
    if (!$sketch) return [];
    $stmt = sales_db()->prepare("SELECT id, domain, clone_fingerprint FROM sales_prospects WHERE clone_fingerprint != '' AND id != ?");
    $stmt->execute([$excludeId]);
    $siblings = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $other = sales_clone_sketch_decode($row['clone_fingerprint']);
        if (count(array_intersect($sketch, $other)) >= 8) {
            $siblings[] = ['id' => (int) $row['id'], 'domain' => $row['domain']];
        }
    }
    return $siblings;
}

/**
 * Parses an already-downloaded sitemap.xml body — shared by the one-at-a-time
 * path below and the concurrent discovery path (sales_check_businesses_concurrent())
 * so the two can't drift on what counts as a url/child-sitemap. Counts
 * '//*[local-name()="url"]' wherever it appears, same as the original inline
 * logic — a non-urlset child document's url elements still count, matching
 * long-standing behavior rather than tightening it.
 * @return array{ok:bool,is_index:bool,url_count:int,locs:string[]}
 */
function sales_parse_sitemap_xml(string $raw): array
{
    $xml = @simplexml_load_string($raw);
    if ($xml === false) return ['ok' => false, 'is_index' => false, 'url_count' => 0, 'locs' => []];
    $rootName = strtolower($xml->getName());
    return [
        'ok'        => true,
        'is_index'  => $rootName === 'sitemapindex',
        'url_count' => count($xml->xpath('//*[local-name()="url"]') ?: []),
        'locs'      => $rootName === 'sitemapindex' ? array_map('strval', $xml->xpath('//*[local-name()="loc"]') ?: []) : [],
    ];
}

/** NULL = couldn't determine (no sitemap, unreachable) — distinct from 0 (a real, empty sitemap). */
function sales_count_sitemap_urls(string $domain): ?int
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    $r = infra_http('GET', 'https://' . $domain . '/sitemap.xml', ['timeout' => 12, 'verify' => false]);
    if ($r['error'] !== '' || $r['code'] < 200 || $r['code'] >= 300 || $r['raw'] === '') return null;

    $p = sales_parse_sitemap_xml($r['raw']);
    if (!$p['ok']) return null;
    if (!$p['is_index']) return $p['url_count'];

    $total = 0;
    foreach (array_slice($p['locs'], 0, 5) as $loc) { // cap child sitemaps fetched, not a full crawl
        $r2 = infra_http('GET', $loc, ['timeout' => 12, 'verify' => false]);
        if ($r2['error'] !== '' || $r2['raw'] === '') continue;
        $cp = sales_parse_sitemap_xml($r2['raw']);
        if ($cp['ok']) $total += $cp['url_count'];
        if ($total >= 5000) break; // cap the total count, not a precision claim past this point
    }
    return $total;
}

/**
 * Concurrent replacement for calling sales_check_wordpress()/
 * sales_count_sitemap_urls()/sales_detect_office_cities() on each business one
 * at a time — built for the discovery CLI worker's per-city loop. Real timing
 * pulled from a live run (2026-12-19/20, sales_cost_log's own per-city
 * timestamps) showed 21% of cities eating 74% of total elapsed time, entirely
 * from new businesses whose sites were slow or dead, each checked as a full
 * serial timeout-chain (homepage -> wp-json fallback -> sitemap -> up to 5
 * child sitemaps) before moving to the next business. Overlapping up to
 * $concurrency candidates via infra_http_multi() means one dead site's
 * timeouts no longer block the rest of the batch.
 *
 * Produces the SAME fields as the one-at-a-time functions, same detection
 * logic, just batched — with one deliberate trim: the /wp-json/ fallback is
 * skipped for a candidate whose homepage fetch couldn't reach the site at
 * all (that fallback would also fail against the same unreachable host;
 * both paths land on 'unknown' either way — this just stops paying for a
 * guaranteed-redundant request).
 *
 * @param array $candidates list of ['domain'=>string, 'website'=>string]
 * @return array same length/order as $candidates, each
 *   ['is_wordpress'=>'yes'|'no'|'unknown', 'sitemap_url_count'=>?int, 'office_cities'=>string[]]
 */
function sales_check_businesses_concurrent(array $candidates, int $concurrency = SALES_SITE_CHECK_CONCURRENCY): array
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    $n = count($candidates);
    if ($n === 0) return [];

    // Phase 1: homepage, concurrent for every candidate — shared below by the
    // WordPress check and the office-city detector, same one-fetch-per-business
    // intent as the original sequential path.
    $homepageJobs = array_map(fn($c) => [
        'method' => 'GET', 'url' => $c['website'], 'opts' => ['timeout' => 8, 'verify' => false],
    ], $candidates);
    $homepages = infra_http_multi($homepageJobs, $concurrency);

    // Phase 2: /wp-json/ fallback, concurrent, only for candidates that were
    // actually reached but didn't show WordPress markers on the homepage.
    $isWp = array_fill(0, $n, 'unknown');
    $wpJsonQueue = []; // local index => candidate index
    foreach ($homepages as $i => $r) {
        $reached = $r['error'] === '' && $r['code'] > 0;
        if ($reached && $r['code'] >= 200 && $r['code'] < 400 && $r['raw'] !== '' && sales_wp_markers_match($r['raw'])) {
            $isWp[$i] = 'yes';
        } elseif ($reached) {
            $wpJsonQueue[] = $i;
        } // else stays 'unknown' — unreachable, trying /wp-json/ too would just fail the same way
    }
    if ($wpJsonQueue) {
        $wpJsonJobs = array_map(fn($i) => [
            'method' => 'GET', 'url' => rtrim($candidates[$i]['website'], '/') . '/wp-json/',
            'opts' => ['timeout' => 6, 'verify' => false],
        ], $wpJsonQueue);
        $wpJsonResults = infra_http_multi($wpJsonJobs, $concurrency);
        foreach ($wpJsonQueue as $qi => $i) {
            $r2 = $wpJsonResults[$qi];
            $isWp[$i] = ($r2['error'] === '' && is_array($r2['json']) && isset($r2['json']['namespaces'])) ? 'yes' : 'no';
        }
    }

    // Phase 3: sitemap.xml, concurrent for every candidate — independent of
    // WordPress status, same as the one-at-a-time path.
    $sitemapJobs = array_map(fn($c) => [
        'method' => 'GET', 'url' => 'https://' . $c['domain'] . '/sitemap.xml', 'opts' => ['timeout' => 8, 'verify' => false],
    ], $candidates);
    $sitemaps = infra_http_multi($sitemapJobs, $concurrency);

    $sitemapCount = array_fill(0, $n, null);
    $childQueue = []; // list of [candidate index, child sitemap url]
    foreach ($sitemaps as $i => $r) {
        if ($r['error'] !== '' || $r['code'] < 200 || $r['code'] >= 300 || $r['raw'] === '') continue;
        $p = sales_parse_sitemap_xml($r['raw']);
        if (!$p['ok']) continue;
        if (!$p['is_index']) { $sitemapCount[$i] = $p['url_count']; continue; }
        $sitemapCount[$i] = 0; // becomes a real total once its child sitemaps resolve below
        foreach (array_slice($p['locs'], 0, 5) as $loc) { $childQueue[] = [$i, $loc]; }
    }

    // Phase 4: every sitemapindex's child sitemaps, from EVERY candidate in
    // this chunk, overlapped in one single batch rather than one-city-worth
    // of children at a time.
    if ($childQueue) {
        $childJobs = array_map(fn($q) => [
            'method' => 'GET', 'url' => $q[1], 'opts' => ['timeout' => 8, 'verify' => false],
        ], $childQueue);
        $childResults = infra_http_multi($childJobs, $concurrency);
        foreach ($childQueue as $qi => $q) {
            [$i, ] = $q;
            if ($sitemapCount[$i] >= 5000) continue; // cap the total, same as the one-at-a-time path
            $r2 = $childResults[$qi];
            if ($r2['error'] !== '' || $r2['raw'] === '') continue;
            $cp = sales_parse_sitemap_xml($r2['raw']);
            if ($cp['ok']) $sitemapCount[$i] += $cp['url_count'];
        }
    }

    // Phase 5: office-city detection — pure parsing of the already-downloaded
    // homepage, no extra fetch; WordPress-only, same as the one-at-a-time path.
    $out = [];
    foreach ($candidates as $i => $c) {
        $out[] = [
            'is_wordpress'      => $isWp[$i],
            'sitemap_url_count' => $sitemapCount[$i],
            'office_cities'     => $isWp[$i] === 'yes' ? sales_detect_office_cities($homepages[$i]) : [],
        ];
    }
    return $out;
}

/* --------------------------------------------------------------- prospects */

function sales_prospect_exists(string $domain): bool
{
    $stmt = sales_db()->prepare('SELECT 1 FROM sales_prospects WHERE domain = ?');
    $stmt->execute([$domain]);
    return (bool) $stmt->fetchColumn();
}

/** Returns false (via the UNIQUE constraint + OR IGNORE) if the domain is already tracked — never overwrites. */
function sales_insert_prospect(array $row): bool
{
    $stmt = sales_db()->prepare('INSERT OR IGNORE INTO sales_prospects
        (domain, website_url, business_name, phone, niche, niche_keyword, city, state, google_rating, google_review_count,
         is_wordpress, sitemap_url_count, office_cities, domain_rank, domain_rank_checked_at, status, found_run_id, found_at, last_checked_at)
        VALUES
        (:domain, :website_url, :business_name, :phone, :niche, :niche_keyword, :city, :state, :google_rating, :google_review_count,
         :is_wordpress, :sitemap_url_count, :office_cities, :domain_rank, :domain_rank_checked_at, \'new\', :found_run_id, :found_at, :last_checked_at)');
    $now = gmdate('c');
    $stmt->execute([
        ':domain'                 => $row['domain'],
        ':website_url'            => $row['website_url'] ?? '',
        ':business_name'          => $row['business_name'] ?? '',
        ':phone'                  => $row['phone'] ?? '',
        ':niche'                  => $row['niche'] ?? '',
        ':niche_keyword'          => $row['niche_keyword'] ?? '',
        ':city'                   => $row['city'] ?? '',
        ':state'                  => $row['state'] ?? '',
        ':google_rating'          => $row['google_rating'] ?? null,
        ':google_review_count'    => $row['google_review_count'] ?? null,
        ':is_wordpress'           => $row['is_wordpress'] ?? 'unknown',
        ':sitemap_url_count'      => $row['sitemap_url_count'] ?? null,
        ':office_cities'          => implode('; ', $row['office_cities'] ?? []),
        ':domain_rank'            => $row['domain_rank'] ?? null,
        ':domain_rank_checked_at' => $row['domain_rank_checked_at'] ?? null,
        ':found_run_id'           => $row['found_run_id'] ?? '',
        ':found_at'               => $now,
        ':last_checked_at'        => $now,
    ]);
    // INSERT OR IGNORE: rowCount() is 0 when the UNIQUE(domain) constraint silently
    // skipped it — lastInsertId() is unreliable here (SQLite only updates it on an
    // actual insert, so it would still report a PREVIOUS successful insert's id).
    return $stmt->rowCount() > 0;
}

/**
 * status/notes plus the CRM add-on's own editable fields — everything else
 * (domain, ratings, WordPress check, etc.) is written only by discovery/
 * refresh, never by an inline-edit or company-page save.
 */
function sales_update_prospect(int $id, array $fields): bool
{
    $allowed = [
        'status', 'notes',
        'owner_name', 'email', 'mailing_street', 'mailing_city', 'mailing_state', 'mailing_zip',
        'target_towns', 'next_step', 'next_step_date', 'price_quoted', 'offer', 'lost_reason', 'mailed_at',
    ];
    $sets = []; $params = [':id' => $id];
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        $sets[] = "$k = :$k";
        $params[":$k"] = $v;
    }
    if (!$sets) return false;
    return sales_db()->prepare('UPDATE sales_prospects SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
}

function sales_get_prospect(int $id): ?array
{
    $stmt = sales_db()->prepare('SELECT * FROM sales_prospects WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Shared WHERE-builder for sales_list_prospects()/sales_count_prospects() — kept
 * as one function so the two can never drift apart on what a given filter means.
 * @return array{0: string[], 1: array}
 */
function sales_prospects_where(array $filters): array
{
    $where = []; $params = [];
    foreach (['niche', 'state', 'is_wordpress', 'google_ads_flag'] as $key) {
        if (!empty($filters[$key])) { $where[] = "$key = ?"; $params[] = $filters[$key]; }
    }
    // Multi-select — one or more statuses at once (e.g. "New" + "Contacted"
    // together), not just one. Accepts a single string too (old bookmarked
    // single-status URLs, or any other caller still passing a plain string).
    if (!empty($filters['status'])) {
        $statuses = is_array($filters['status']) ? $filters['status'] : [$filters['status']];
        $statuses = array_values(array_filter($statuses, fn($v) => $v !== ''));
        if ($statuses) {
            $where[] = 'status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
            array_push($params, ...$statuses);
        }
    }
    if (isset($filters['min_dr']) && $filters['min_dr'] !== '') {
        // NULL domain_rank fails a numeric >= comparison in SQLite, same as everywhere
        // else in SQL — an unranked lead correctly drops out without a separate check.
        $where[] = 'domain_rank >= ?';
        $params[] = (float) $filters['min_dr'];
    }
    if (isset($filters['min_reviews']) && $filters['min_reviews'] !== '') {
        $where[] = 'google_review_count >= ?';
        $params[] = (int) $filters['min_reviews'];
    }
    if (!empty($filters['keyword_match'])) { $where[] = 'homepage_keyword_match = ?'; $params[] = $filters['keyword_match']; }
    if (!empty($filters['domain'])) {
        $where[] = 'domain LIKE ? ESCAPE \'\\\'';
        $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['domain']) . '%';
    }
    // Simple presence checks — "does it have X at all," not a threshold like
    // min_dr/min_reviews already cover. 'yes'/'no'; anything else (blank) means "any."
    // (Reviews had one of these too — "has_reviews" — until min_reviews >= 1 made it
    // redundant; removed 2026-12-31.)
    if (!empty($filters['has_facebook'])) {
        $where[] = $filters['has_facebook'] === 'yes' ? "facebook_url != ''" : "facebook_url = ''";
    }
    if (!empty($filters['has_bbb'])) {
        $where[] = $filters['has_bbb'] === 'yes' ? "bbb_url != ''" : "bbb_url = ''";
    }
    if (!empty($filters['has_rank'])) {
        // > 0, not just IS NOT NULL — a domain genuinely checked and scored DR 0 is
        // not a useful signal here. Confirmed live 2026-12-20: 606 real leads have
        // domain_rank = 0, and "Has rank" was wrongly including every one of them.
        $where[] = $filters['has_rank'] === 'yes' ? 'domain_rank > 0' : '(domain_rank IS NULL OR domain_rank = 0)';
    }
    // 'not_checked' means the generic equality match below would be comparing
    // against the empty string, which !empty() always treats as "no filter" —
    // so it needs its own branch rather than joining the plain niche/state/
    // is_wordpress equality loop above.
    if (!empty($filters['clone_flag'])) {
        $where[] = $filters['clone_flag'] === 'not_checked' ? "clone_flag = ''" : 'clone_flag = ?';
        if ($filters['clone_flag'] !== 'not_checked') $params[] = $filters['clone_flag'];
    }
    if (!empty($filters['service_relevance'])) {
        $where[] = $filters['service_relevance'] === 'not_checked' ? "service_relevance = ''" : 'service_relevance = ?';
        if ($filters['service_relevance'] !== 'not_checked') $params[] = $filters['service_relevance'];
    }
    if (!empty($filters['service_focus'])) {
        $where[] = $filters['service_focus'] === 'not_checked' ? "service_focus = ''" : 'service_focus = ?';
        if ($filters['service_focus'] !== 'not_checked') $params[] = $filters['service_focus'];
    }
    // Scopes to an explicit set of ids — the results table's row checkboxes, for a
    // bulk action launched against a hand-picked selection rather than "everything
    // matching the current dropdown filters."
    if (!empty($filters['ids']) && is_array($filters['ids'])) {
        $ids = array_values(array_unique(array_map('intval', $filters['ids'])));
        if ($ids) {
            $where[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
    }
    return [$where, $params];
}

/**
 * Total rows matching $filters, ignoring sort/page — for pagination controls,
 * so the page count reflects the full filtered set, not just the page shown.
 */
function sales_count_prospects(array $filters = []): int
{
    [$where, $params] = sales_prospects_where($filters);
    $sql = 'SELECT COUNT(*) FROM sales_prospects';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $stmt = sales_db()->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * $filters['limit']/['offset'] are opt-in — every existing caller (CSV export,
 * the CLI batch jobs) omits them and keeps getting the whole filtered set, which
 * is what those genuinely need. Only the interactive admin/sales.php table page
 * passes them, to avoid rendering thousands of rows into one HTML response.
 */
function sales_list_prospects(array $filters = []): array
{
    [$where, $params] = sales_prospects_where($filters);
    $sql = 'SELECT * FROM sales_prospects';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);

    $allowedSort = ['found_at', 'domain_rank', 'sitemap_url_count', 'google_rating', 'business_name', 'status', 'domain', 'office_cities', 'bbb_accredited'];
    $sort = in_array($filters['sort'] ?? '', $allowedSort, true) ? $filters['sort'] : 'found_at';
    $dir  = (($filters['dir'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';
    $sql .= " ORDER BY $sort $dir";

    if (!empty($filters['limit'])) {
        $sql .= ' LIMIT ?';
        $params[] = (int) $filters['limit'];
        if (!empty($filters['offset'])) {
            $sql .= ' OFFSET ?';
            $params[] = (int) $filters['offset'];
        }
    }

    $stmt = sales_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Just the ids matching $filters — the "select all N leads matching the
 * current filters, across every page" affordance needs every id to feed into
 * sales_launch.php's explicit-ids bulk actions, not the ~20-column row data
 * sales_list_prospects() returns for the table itself. No limit/offset: a
 * plain list of ints is cheap even at tens of thousands of rows (unlike the
 * full-row render that paginating sales.php's table was built to avoid).
 * @return int[]
 */
function sales_list_prospect_ids(array $filters): array
{
    [$where, $params] = sales_prospects_where($filters);
    $sql = 'SELECT id FROM sales_prospects';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $stmt = sales_db()->prepare($sql);
    $stmt->execute($params);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Which states have ANY saved lead for a given niche, and when each was last
 * found — answers "have I covered Texas for septic yet" at a glance. Deliberately
 * just a read over sales_prospects, no separate tracking table: "searched" already
 * means "has at least one saved lead here," which is the data that already exists.
 * @return array<string,array{count:int,last_found_at:string}> keyed by state abbrev
 */
function sales_niche_state_coverage(string $niche): array
{
    if ($niche === '') return [];
    // is_wordpress broken out per state, not just a total — WordPress is the number
    // that's actually actionable (only a WordPress lead can get the pluscities-delivery
    // plugin), so "212 leads" alone hides whether a state is mostly unusable or not.
    $stmt = sales_db()->prepare(
        "SELECT state, COUNT(*) AS cnt, MAX(found_at) AS last_found,
                SUM(CASE WHEN is_wordpress = 'yes' THEN 1 ELSE 0 END) AS wp_yes,
                SUM(CASE WHEN is_wordpress = 'no' THEN 1 ELSE 0 END) AS wp_no,
                SUM(CASE WHEN is_wordpress = 'unknown' THEN 1 ELSE 0 END) AS wp_unknown
         FROM sales_prospects WHERE niche = ? GROUP BY state"
    );
    $stmt->execute([$niche]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['state']] = [
            'count'         => (int) $row['cnt'],
            'last_found_at' => $row['last_found'],
            'wp_yes'        => (int) $row['wp_yes'],
            'wp_no'         => (int) $row['wp_no'],
            'wp_unknown'    => (int) $row['wp_unknown'],
        ];
    }
    return $out;
}

/** Re-checks one already-saved lead in-request (no background job needed for a single domain). */
function sales_refresh_prospect(int $id): bool
{
    $p = sales_get_prospect($id);
    if (!$p) return false;

    $url = $p['website_url'] !== '' ? $p['website_url'] : ('https://' . $p['domain']);
    $homepage = sales_fetch_homepage($url); // one fetch, shared by the WordPress check and the office-city detector below
    $isWp = sales_check_wordpress($url, $homepage);
    $fields = [
        'is_wordpress'      => $isWp,
        'sitemap_url_count' => sales_count_sitemap_urls($p['domain']),
        'last_checked_at'   => gmdate('c'),
    ];
    // Office-city detection is WordPress-only, by request — skip it for a lead that
    // just came back non-WP (uses this refresh's own fresh check, not the stale stored value).
    if ($isWp === 'yes') {
        $fields['office_cities'] = implode('; ', sales_detect_office_cities($homepage));
    }

    // Refresh is an explicit, one-lead-at-a-time click — always worth a rank
    // lookup too, not just when one already exists (that gate used to mean a
    // lead that never had its rank checked could never get one via Refresh;
    // see sales_launch_rank_job() for the filtered-many-at-once version).
    require_once __DIR__ . '/../admin/infra/lib/keywords.php';
    $c = infra_kw_provider('ahrefs');
    if (!empty($c['api_key'])) {
        $r = sales_ahrefs_domain_rank($c, $p['domain']);
        sales_log_cost('', 'ahrefs', 'domain_rank', (float) $r['units'], 'units');
        if ($r['rank'] !== null) {
            $fields['domain_rank'] = $r['rank'];
            $fields['domain_rank_checked_at'] = gmdate('c');
        }
    }

    $sets = []; $params = [':id' => $id];
    foreach ($fields as $k => $v) { $sets[] = "$k = :$k"; $params[":$k"] = $v; }
    return sales_db()->prepare('UPDATE sales_prospects SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
}

/* -------------------------------------------------------------- job launch */

/**
 * $cities is the exact picked list — [{city,state,ss,lat,lng,radius_km}, ...] — no
 * re-resolution needed. The two niche modes bill completely differently, so this
 * needs to know which one it's estimating: a category/keyword-title search is a flat
 * SALES_COST_PER_CITY_SEARCH regardless of how many results come back, while the
 * Maps SERP endpoint keyword-group mode uses (sales_dataforseo_maps_search()) bills
 * per 100 results — confirmed on DataForSEO's own docs 2026-11-27 ($0.002/100).
 *
 * Domain-rank lookups (Ahrefs) are reported separately in API units, not folded
 * into cost_low/cost_high — Ahrefs bills in units with no known $/unit rate (see
 * SALES_AHREFS_UNITS_PER_DOMAIN_RANK_CALL), so adding a fake dollar figure to a
 * real DataForSEO dollar estimate would understate the true cost silently.
 */
function sales_cost_estimate(array $cities, int $businessesPerCity, bool $domainRankEnabled, bool $isCategory = true): array
{
    $citiesTotal   = count($cities);
    $perCity       = max(1, $businessesPerCity);
    $businessesEst = $citiesTotal * $perCity;
    $costLow       = $isCategory
        ? $citiesTotal * SALES_COST_PER_CITY_SEARCH
        : $citiesTotal * ceil(min(700, $perCity) / 100) * SALES_COST_PER_MAPS_SERP_100;
    return [
        'cities_total'        => $citiesTotal,
        'businesses_est'      => $businessesEst,
        'cost_low'            => $costLow,
        'cost_high'           => $costLow,
        'domain_rank_units'   => $domainRankEnabled ? $businessesEst * SALES_AHREFS_UNITS_PER_DOMAIN_RANK_CALL : 0,
    ];
}

/**
 * Launches includes/sales_prospecting_cli.php detached. Reuses the multisite
 * fleet's own proven background-job mechanism (ms_launch_job_now()/
 * ms_with_launch_lock()/ms_active_run()) rather than rebuilding a second
 * detach/liveness mechanism, same reasoning as pluscities_bulk_create_pages_launch().
 * Required lazily so multisite's globals/constants aren't pulled into every
 * ordinary Sales page view, only when a search is actually launched or checked.
 *
 * $niche is the output of sales_resolve_niche_selection(), already decided
 * before launch: for a category it's a straight passthrough; for a keyword
 * group, 'niche_label' is the group's stable display name (saved into every
 * found lead's `niche` column) while 'search_term' is the literal phrase this
 * run actually sends to DataForSEO — the two differ on purpose so leads found
 * under different keywords in the same group still bucket together.
 *
 * @param array $cities exact picked list — [{city,state,ss,lat,lng,radius_km}, ...]
 * @param array $niche {is_category:bool,niche_label:string,search_term:string,niche_keyword:string}
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_job(array $niche, array $cities, int $businessesPerCity, bool $domainRankEnabled, string $domainContains = ''): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $niche, $cities, $businessesPerCity, $domainRankEnabled, $domainContains) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_prospecting_cli.php';
        // Written to a file rather than inlined as a --cities= argv string — a real
        // "Finish this state"/"search every state" run can carry well over a
        // thousand cities, and a single command-line argument that large has been
        // confirmed to fail outright ("Argument list too long") well under the
        // system's own documented ARG_MAX, in at least one real execution
        // environment this runs in. A file has no such ceiling.
        $citiesFile = $dir . '/' . $runId . '.cities.json';
        file_put_contents($citiesFile, json_encode($cities));
        $args = [
            '--run-id=' . $runId,
            '--niche=' . $niche['niche_label'],
            '--search-term=' . $niche['search_term'],
            '--is-category=' . ($niche['is_category'] ? '1' : '0'),
            '--niche-keyword=' . $niche['niche_keyword'],
            '--cities-file=' . $citiesFile,
            '--businesses-per-city=' . $businessesPerCity,
            '--domain-rank=' . ($domainRankEnabled ? '1' : '0'),
            '--domain-contains=' . $domainContains,
        ];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * Backfills office_cities for every SAVED lead matching $filters that's still
 * blank — "I have 1,373 leads already, the detector didn't exist yet for most of
 * them." Could mean a thousand-plus sequential website fetches, so this is a real
 * background job (includes/sales_detect_offices_cli.php). Shares the SAME launch
 * lock as a discovery search and the rank-lookup job below (sales_launch_job(),
 * sales_launch_rank_job()) — one background job of any kind at a time, deliberately,
 * so this doesn't pile a thousand extra concurrent fetches on top of a live search.
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_office_detect_job(array $filters): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_detect_offices_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters)];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * Looks up Ahrefs Domain Rating for every SAVED lead matching $filters that
 * doesn't already have one — the "found the WordPress ones, now rank them"
 * action. A real background job (includes/sales_rank_lookup_cli.php), NOT the
 * old synchronous button: Ahrefs has no multi-domain batch endpoint, so a few
 * hundred domains means a few hundred paced calls (~1.1s apart) — minutes, not
 * seconds, which blew past Cloudflare's own proxy timeout when it ran inside a
 * single HTTP request (a real 524 seen live) and, since nothing was written to
 * the database until the very end, lost the whole run's progress with it.
 * Shares the SAME launch lock as a discovery search and the office backfill —
 * one background job of any kind at a time, deliberately.
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_rank_job(array $filters): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_rank_lookup_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters)];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * Checks every SAVED lead matching $filters for a phrase on its own homepage —
 * manual QA for a keyword-group lead (a Maps SERP match doesn't guarantee the
 * business's own site mentions the phrase at all). A real background job
 * (includes/sales_verify_keyword_cli.php), same shape as the office backfill:
 * free (no paid API), but one real website fetch per lead, so genuinely slow
 * at real scale. Always re-checks every matching lead against $phrase, not
 * just leads never checked before — the phrase can change between runs, so
 * "already checked" isn't meaningful the way "already has a rank" is. Shares
 * the SAME launch lock as the other two jobs — one background job of any kind
 * at a time, deliberately.
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_keyword_verify_job(array $filters, string $phrase): array
{
    require_once __DIR__ . '/multisite/batch.php';
    if ($phrase === '') return ['run_id' => '', 'started' => false, 'msg' => 'Enter a word or phrase to check for.'];

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters, $phrase) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_verify_keyword_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters), '--phrase=' . $phrase];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * Finds a BBB profile (rating + link, via a real SERP search — not free, see
 * sales_find_bbb_profile()) and a Facebook page link (free, parsed from the
 * already-downloaded homepage, see sales_find_facebook_url()) for every SAVED
 * lead matching $filters still missing either one. A real background job
 * (includes/sales_social_lookup_cli.php), same shape as the other three bulk
 * actions. Shares the SAME launch lock as discovery/rank/office/keyword jobs —
 * one background job of any kind at a time, deliberately.
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_social_lookup_job(array $filters): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_social_lookup_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters)];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * Runs the Clone Detector (sales_clone_sketch()) against every SAVED lead
 * matching $filters that hasn't been checked yet (clone_flag === ''). A real
 * background job (includes/sales_detect_clone_cli.php), same shape as the
 * office backfill: free (no paid API), one real homepage fetch per lead.
 * Shares the SAME launch lock as discovery/rank/office/social/keyword-verify —
 * one background job of any kind at a time, deliberately.
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_clone_detector_job(array $filters): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_detect_clone_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters)];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/** Checks every checked lead not yet checked for whether its homepage is actually about its niche, and whether it reads as a specialist or a generalist — see sales_classify_service_focus(). */
function sales_launch_service_focus_job(array $filters): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_detect_service_focus_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters)];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * Launches includes/sales_detect_ad_activity_cli.php detached — for each
 * SAVED lead matching $filters, checks whether ITS OWN domain is running
 * Google Ads via sales_dataforseo_ads_search_many() (Google's real Ads
 * Transparency data, see that function's docblock for why this replaced an
 * earlier per-city live-SERP design that didn't work). Same shape as
 * sales_launch_service_focus_job() — a bulk check over an id/filter set, not
 * a new-lead discovery search — NOT sales_launch_job()'s cities-file pattern;
 * there is no city/niche-keyword input here, it checks leads already on file.
 * Same launch lock (one background job of any kind at a time).
 * @param array $filters sales_list_prospects()-shaped filters, normally just {ids:[...]}
 * @return array{run_id:string,started:bool,msg:string}
 */
function sales_launch_ad_activity_job(array $filters): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $filters) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_detect_ad_activity_cli.php';
        $args = ['--run-id=' . $runId, '--filters=' . json_encode($filters)];
        ms_launch_job_now($dir, '__SALES_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/** Liveness-corrected (ms_read_run() downgrades a dead 'running' to 'stale'). */
function sales_job_status(string $runId): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    if ($runId === '') return null;
    return ms_read_run(sales_runs_dir() . '/runs/' . $runId . '.json');
}

/**
 * For a given niche, the MOST RECENT discovery run that touched each state —
 * "what did I last search here, with what settings" at a glance, not a full
 * log of every run ever (that gets long fast once a niche has been searched
 * a dozen times). Reads straight from the run-status JSON files already
 * written by every search (no separate tracking table) — runs from before
 * this field existed just show up with blank characteristics, which is
 * correct, not a bug: that data was never recorded.
 * @return array<string,array> keyed by state abbrev
 */
function sales_niche_state_last_search(string $niche): array
{
    if ($niche === '') return [];
    $dir = sales_runs_dir() . '/runs';
    if (!is_dir($dir)) return [];
    $out = [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $run = json_decode((string) @file_get_contents($file), true);
        if (!is_array($run)) continue;
        if (($run['job_type'] ?? '') !== 'discovery') continue;
        if ((string) ($run['niche'] ?? '') !== $niche) continue;
        $startedAt = (string) ($run['started_at'] ?? '');
        $runStates = (array) ($run['states'] ?? []);
        foreach ($runStates as $ss) {
            if (!isset($out[$ss]) || $startedAt > $out[$ss]['started_at']) {
                $out[$ss] = [
                    'started_at'          => $startedAt,
                    'cities_total'        => (int) ($run['cities_total'] ?? 0),
                    'businesses_per_city' => $run['businesses_per_city'] ?? null,
                    'domain_contains'     => (string) ($run['domain_contains'] ?? ''),
                    'domain_rank_enabled' => !empty($run['domain_rank_enabled']),
                    'found_new'           => (int) ($run['found_new'] ?? 0),
                    'cost_dataforseo_usd' => (float) ($run['cost_dataforseo_usd'] ?? 0),
                    'run_states_count'    => count($runStates), // this run's totals span ALL these states, not just this one
                ];
            }
        }
    }
    return $out;
}

/**
 * The run_id of whatever search is genuinely still running, or null — launching a
 * detached job has no connection to the browser tab that started it, so refreshing
 * admin/sales.php used to lose the live progress view even though the search itself
 * kept running untouched. This is what lets the page notice an active run on load
 * and resume showing it, instead of silently going back to a blank New Search form.
 */
function sales_active_run_id(): ?string
{
    require_once __DIR__ . '/multisite/batch.php';
    $active = ms_active_run(sales_runs_dir() . '/runs');
    return $active['run_id'] ?? null;
}
