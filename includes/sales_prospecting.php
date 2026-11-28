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

// Placeholders — confirm the real per-call prices on your DataForSEO / Ahrefs
// account's own pricing pages and adjust these two constants; shown in the
// cost estimate as a low/high range, not billed from here.
const SALES_COST_PER_CITY_SEARCH      = 0.01;
const SALES_COST_PER_DOMAIN_RANK_CALL = 0.0005;
// Real, published price (not a placeholder like the two above) — confirmed on
// DataForSEO's own serp/google/maps/live/advanced docs 2026-11-27: billed per SERP
// containing up to 100 results.
const SALES_COST_PER_MAPS_SERP_100    = 0.002;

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

/** "Metro area" = a city ranked by population within the state — no CBSA table exists here. */
function sales_resolve_cities(array $stateAbbrevs, int $perState): array
{
    $perState = max(1, min(50, $perState));
    $out = [];
    $stmt = sales_fleet_db()->prepare(
        'SELECT city, state, ss, population, lat, lng FROM cities WHERE ss = ? ORDER BY population DESC LIMIT ?'
    );
    foreach ($stateAbbrevs as $ss) {
        $ss = strtoupper(trim((string) $ss));
        if ($ss === '' || !isset(sales_us_states()[$ss])) continue;
        $stmt->bindValue(1, $ss, PDO::PARAM_STR);
        $stmt->bindValue(2, $perState, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[] = $row;
    }
    return $out;
}

/**
 * Prefix-match search over fleet.db's `cities` table, for the New Search form's
 * search-and-add city picker — Texas alone has 1,884 rows, far too many to ever
 * show as a checkbox grid, so cities are found by typing a few letters instead.
 * Always population DESC (exact-prefix matches first) so the biggest, most likely
 * match is always at the top. $state is an optional `ss` filter; '' searches
 * every state.
 */
function sales_search_cities(string $query, string $state, int $limit = 20): array
{
    $query = trim($query);
    if ($query === '') return [];
    $limit = max(1, min(50, $limit));
    $state = strtoupper(trim($state));

    $where = ['city LIKE :prefix'];
    $params = [':prefix' => $query . '%', ':exact' => $query];
    if ($state !== '' && isset(sales_us_states()[$state])) {
        $where[] = 'ss = :ss';
        $params[':ss'] = $state;
    }
    $sql = 'SELECT city, state, ss, population, lat, lng FROM cities WHERE ' . implode(' AND ', $where)
         . ' ORDER BY (LOWER(city) = LOWER(:exact)) DESC, population DESC LIMIT ' . $limit;
    $stmt = sales_fleet_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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

function sales_haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * The N cities nearest a given point, by real distance — the "pick an anchor city,
 * see what's around it, check some, repeat with a different anchor" workflow. Not
 * scoped to one state (a metro can straddle a state line — Texarkana, Kansas City).
 * Includes the anchor point's own city if it's in the results (distance ~0), so it
 * can be picked like any other result rather than being silently excluded.
 *
 * SQLite has no built-in trig functions to rank by real distance in SQL directly,
 * so this pre-filters with a cheap lat/lng bounding box (~1 degree latitude is
 * ~111km) then computes real Haversine distance in PHP only over that smaller
 * candidate set — full Haversine over all 43,901 rows every call would work too,
 * but the box avoids it. Widens the box and retries if too few candidates turn up
 * (a rural anchor needs a bigger box to find its nearest neighbors at all).
 * @return array<array{city,state,ss,population,lat,lng,distance_km}>
 */
function sales_cities_near(float $lat, float $lng, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));
    $deltaDeg = 2.0; // ≈220km half-width box to start
    $rows = [];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        // `cities.lat`/`lng` are stored as TEXT — without the explicit CAST, SQLite's
        // type-affinity rules make BETWEEN compare them as STRINGS against these
        // numeric bind params ("9.5" > "32.79" lexicographically), silently returning
        // nonsense results instead of an error. Confirmed live: an uncast version of
        // this query returned Louisiana towns 380km away as Dallas's "nearest neighbors."
        $stmt = sales_fleet_db()->prepare(
            'SELECT city, state, ss, population, lat, lng FROM cities
             WHERE CAST(lat AS REAL) BETWEEN :latMin AND :latMax AND CAST(lng AS REAL) BETWEEN :lngMin AND :lngMax'
        );
        $stmt->execute([
            ':latMin' => $lat - $deltaDeg, ':latMax' => $lat + $deltaDeg,
            ':lngMin' => $lng - $deltaDeg, ':lngMax' => $lng + $deltaDeg,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) >= $limit * 3 || $deltaDeg >= 45) break; // enough candidates to rank confidently, or box already huge
        $deltaDeg *= 2;
    }
    foreach ($rows as &$row) {
        $row['distance_km'] = round(sales_haversine_km($lat, $lng, (float) $row['lat'], (float) $row['lng']), 1);
    }
    unset($row);
    usort($rows, fn($a, $b) => $a['distance_km'] <=> $b['distance_km']);
    return array_slice($rows, 0, $limit);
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
 * One GET of a business's own homepage — shared by sales_check_wordpress() and
 * sales_detect_office_cities() so each business costs ONE fetch, not two; both
 * read from the SAME downloaded body instead of each re-requesting the page.
 */
function sales_fetch_homepage(string $url): array
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    return infra_http('GET', $url, ['timeout' => 12, 'verify' => false]);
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
    if ($r['error'] === '' && $r['code'] >= 200 && $r['code'] < 400 && $r['raw'] !== '') {
        $body = $r['raw'];
        if (stripos($body, 'wp-content/') !== false
            || stripos($body, 'wp-includes/') !== false
            || preg_match('/<meta[^>]+name=["\']generator["\'][^>]+content=["\']WordPress/i', $body)) {
            return 'yes';
        }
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

/** NULL = couldn't determine (no sitemap, unreachable) — distinct from 0 (a real, empty sitemap). */
function sales_count_sitemap_urls(string $domain): ?int
{
    require_once __DIR__ . '/../admin/infra/lib/http.php';
    $r = infra_http('GET', 'https://' . $domain . '/sitemap.xml', ['timeout' => 12, 'verify' => false]);
    if ($r['error'] !== '' || $r['code'] < 200 || $r['code'] >= 300 || $r['raw'] === '') return null;

    $xml = @simplexml_load_string($r['raw']);
    if ($xml === false) return null;
    $rootName = strtolower($xml->getName());

    if ($rootName === 'urlset') {
        return count($xml->xpath('//*[local-name()="url"]') ?: []);
    }
    if ($rootName === 'sitemapindex') {
        $locs  = $xml->xpath('//*[local-name()="loc"]') ?: [];
        $total = 0;
        foreach (array_slice($locs, 0, 5) as $loc) { // cap child sitemaps fetched, not a full crawl
            $r2 = infra_http('GET', (string) $loc, ['timeout' => 12, 'verify' => false]);
            if ($r2['error'] !== '' || $r2['raw'] === '') continue;
            $cx = @simplexml_load_string($r2['raw']);
            if ($cx !== false) $total += count($cx->xpath('//*[local-name()="url"]') ?: []);
            if ($total >= 5000) break; // cap the total count, not a precision claim past this point
        }
        return $total;
    }
    return null;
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

/** Only status/notes — everything else is written by discovery/refresh, never by the inline-edit endpoint. */
function sales_update_prospect(int $id, array $fields): bool
{
    $allowed = ['status', 'notes'];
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

function sales_list_prospects(array $filters = []): array
{
    $where = []; $params = [];
    foreach (['niche', 'state', 'status', 'is_wordpress'] as $key) {
        if (!empty($filters[$key])) { $where[] = "$key = ?"; $params[] = $filters[$key]; }
    }
    if (isset($filters['min_dr']) && $filters['min_dr'] !== '') {
        // NULL domain_rank fails a numeric >= comparison in SQLite, same as everywhere
        // else in SQL — an unranked lead correctly drops out without a separate check.
        $where[] = 'domain_rank >= ?';
        $params[] = (float) $filters['min_dr'];
    }
    if (!empty($filters['keyword_match'])) { $where[] = 'homepage_keyword_match = ?'; $params[] = $filters['keyword_match']; }
    $sql = 'SELECT * FROM sales_prospects';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);

    $allowedSort = ['found_at', 'domain_rank', 'sitemap_url_count', 'google_rating', 'business_name', 'status', 'domain', 'office_cities'];
    $sort = in_array($filters['sort'] ?? '', $allowedSort, true) ? $filters['sort'] : 'found_at';
    $dir  = (($filters['dir'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';
    $sql .= " ORDER BY $sort $dir";

    $stmt = sales_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
 */
function sales_cost_estimate(array $cities, int $businessesPerCity, bool $domainRankEnabled, bool $isCategory = true): array
{
    $citiesTotal   = count($cities);
    $perCity       = max(1, $businessesPerCity);
    $businessesEst = $citiesTotal * $perCity;
    $costLow       = $isCategory
        ? $citiesTotal * SALES_COST_PER_CITY_SEARCH
        : $citiesTotal * ceil(min(700, $perCity) / 100) * SALES_COST_PER_MAPS_SERP_100;
    $costHigh      = $costLow + ($domainRankEnabled ? $businessesEst * SALES_COST_PER_DOMAIN_RANK_CALL : 0);
    return [
        'cities_total'   => $citiesTotal,
        'businesses_est' => $businessesEst,
        'cost_low'       => $costLow,
        'cost_high'      => $costHigh,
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
function sales_launch_job(array $niche, array $cities, int $businessesPerCity, bool $domainRankEnabled): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = sales_runs_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $niche, $cities, $businessesPerCity, $domainRankEnabled) {
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A search or backfill is already running.'];
        }
        $runId  = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/sales_prospecting_cli.php';
        $args = [
            '--run-id=' . $runId,
            '--niche=' . $niche['niche_label'],
            '--search-term=' . $niche['search_term'],
            '--is-category=' . ($niche['is_category'] ? '1' : '0'),
            '--niche-keyword=' . $niche['niche_keyword'],
            // Each picked city carries its OWN radius now — a single JSON arg rather than
            // --states=/--cities-per-state=/--radius-km=. Safe as one escapeshellarg()'d
            // string: even a few dozen cities is a couple KB, far under any shell limit.
            '--cities=' . json_encode($cities),
            '--businesses-per-city=' . $businessesPerCity,
            '--domain-rank=' . ($domainRankEnabled ? '1' : '0'),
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

/** Liveness-corrected (ms_read_run() downgrades a dead 'running' to 'stale'). */
function sales_job_status(string $runId): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    if ($runId === '') return null;
    return ms_read_run(sales_runs_dir() . '/runs/' . $runId . '.json');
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
