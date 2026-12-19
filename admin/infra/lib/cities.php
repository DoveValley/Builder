<?php
/**
 * lib/cities.php — the Cities/Niche tab's data layer.
 *
 * Three tables in fleet.db, and the split between them is the point:
 *
 *   cities      reference data, seeded from data/us_cities.csv (Census 2024
 *               population, rank 1 = largest). Read-only; re-seeding refreshes
 *               the facts without touching anything you chose.
 *   niches      the tab row across the top. Add/rename as the network grows.
 *   city_niche  what we know and what we plan, per city per niche: the Ahrefs
 *               figure, the score, the area code, the phone, the domain.
 *
 * A row here does NOT mean the city is selected — `selected` does. Ahrefs is
 * INFORMATIONAL and comes first in the workflow: you record it while browsing,
 * to decide whether the city is worth picking at all. Selecting is a later,
 * separate act. Nothing here is a receipt: a city can be re-scored, a domain
 * re-pointed, a selection dropped. Ownership receipts stay on the domains table
 * where they are sticky.
 */

require_once __DIR__ . '/state.php'; // infra_state_db() — bootstrap.php loads this for the web
                                      // path, but the CLI research_tick.php cron entrypoint
                                      // never touches bootstrap.php, so this file must be
                                      // self-sufficient rather than relying on the caller.
require_once __DIR__ . '/keywords.php'; // infra_kw_types(), used unconditionally by
                                         // infra_cn_cols() below. Found missing 2026-11-23:
                                         // includes/pluscities_schema.php calls into this file
                                         // directly (the documented cross-boundary pattern,
                                         // CLAUDE.md "admin/infra/lib/* is deliberately
                                         // self-contained") without ever loading keywords.php
                                         // first — a real pre-existing gap, first actually
                                         // triggered by a live pluscities_sync.php hub request.

const INFRA_CITY_COLS  = ['id', 'rank', 'city', 'state', 'ss', 'population', 'lat', 'lng', 'area_codes', 'ac_source'];

/** Metrics are stored PER PROVIDER, never merged into one set of columns.
 *  Ahrefs and DataForSEO do not share a scale — Ahrefs KD 50 comes back as 23
 *  from DataForSEO, and its volumes run several times higher. Averaging or
 *  overwriting one with the other would rank cities by which provider happened
 *  to be used that day. So: one column group each, and a per-niche choice of
 *  which group the score is computed from. */
function infra_cn_metric_cols(string $type): array
{
    return [$type . '_volume', $type . '_kd', $type . '_cpc', $type . '_at'];
}

function infra_cn_cols(): array
{
    $cols = ['niche', 'city_id', 'selected'];
    foreach (array_keys(infra_kw_types()) as $type) {
        foreach (infra_cn_metric_cols($type) as $c) $cols[] = $c;
    }
    // volume/kd/cpc/metrics_* are the pre-split columns, kept so old rows survive
    // the migration below; nothing writes them any more.
    return array_merge($cols, [
        // What the first page looks like — kept apart from the keyword metrics
        // because it answers a different question and comes from a different call.
        'serp_map', 'serp_ads', 'serp_dirs', 'serp_first', 'serp_top', 'serp_score', 'serp_at',
        'volume', 'kd', 'cpc', 'metrics_at', 'metrics_src', 'ahrefs',
        'score', 'score_src', 'area_code', 'phone', 'domain', 'note',
        'created_at', 'updated_at']);
}

/** slug => [label, keyword template]. The template is what gets looked up per city. */
const INFRA_NICHE_SEED = [
    'appliance'   => ['Appliance',   'appliance repair {city}'],
    'mold'        => ['Mold',        'mold remediation {city}'],
    'pest'        => ['Pest',        'pest control {city}'],
    'restoration' => ['Restoration', 'water damage restoration {city}'],
];

/** Create the three tables (idempotent) and seed niches on first run. */
function infra_cities_init(): PDO
{
    static $done = false;
    $db = infra_state_db();
    if ($done) return $db;

    $db->exec('CREATE TABLE IF NOT EXISTS cities (
        id         TEXT PRIMARY KEY,
        rank       INTEGER,
        city       TEXT DEFAULT "",
        state      TEXT DEFAULT "",
        ss         TEXT DEFAULT "",
        population INTEGER DEFAULT 0,
        lat        TEXT DEFAULT "",
        lng        TEXT DEFAULT "",
        area_codes TEXT DEFAULT "",
        ac_source  TEXT DEFAULT ""
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS cities_rank ON cities (rank)');

    $db->exec('CREATE TABLE IF NOT EXISTS niches (
        slug     TEXT PRIMARY KEY,
        label    TEXT DEFAULT "",
        sort     INTEGER DEFAULT 0,
        template TEXT DEFAULT ""
    )');
    $nhave = $db->query('PRAGMA table_info(niches)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('template', $nhave, true)) {
        $db->exec('ALTER TABLE niches ADD COLUMN template TEXT DEFAULT ""');
    }
    // Which provider's numbers the score is computed from. Not a display setting:
    // scores from different providers are not comparable, so a niche commits to one.
    if (!in_array('source', $nhave, true)) {
        $db->exec('ALTER TABLE niches ADD COLUMN source TEXT DEFAULT ""');
        $db->exec('UPDATE niches SET source = "ahrefs"');
    }
    // Adding the column is not enough — niches seeded before templates existed
    // would each have an empty one, and an empty template means nothing can be
    // looked up. Backfill from the seed where the slug is known, otherwise from
    // the slug itself.
    foreach ($db->query('SELECT slug FROM niches WHERE template = "" OR template IS NULL')->fetchAll(PDO::FETCH_COLUMN, 0) as $slug) {
        $t = INFRA_NICHE_SEED[$slug][1] ?? (str_replace('-', ' ', $slug) . ' {city}');
        $db->prepare('UPDATE niches SET template = ? WHERE slug = ?')->execute([$t, $slug]);
    }

    $db->exec('CREATE TABLE IF NOT EXISTS city_niche (
        niche      TEXT NOT NULL,
        city_id    TEXT NOT NULL,
        selected   TEXT DEFAULT "",
        ahrefs     TEXT DEFAULT "",
        score      TEXT DEFAULT "",
        score_src  TEXT DEFAULT "",
        area_code  TEXT DEFAULT "",
        phone      TEXT DEFAULT "",
        domain     TEXT DEFAULT "",
        note       TEXT DEFAULT "",
        created_at TEXT DEFAULT "",
        updated_at TEXT DEFAULT "",
        PRIMARY KEY (niche, city_id)
    )');
    // Additive migration, same idea as the domains table: a column added later
    // lands on an existing install without a bespoke migration step.
    $have = $db->query('PRAGMA table_info(city_niche)')->fetchAll(PDO::FETCH_COLUMN, 1);
    $added = [];
    foreach (infra_cn_cols() as $col) {
        if (!in_array($col, $have, true)) {
            $db->exec('ALTER TABLE city_niche ADD COLUMN ' . $col . ' TEXT DEFAULT ""');
            $added[] = $col;
            // Rows that predate `selected` were only ever created by selecting.
            if ($col === 'selected') $db->exec('UPDATE city_niche SET selected = "yes"');
        }
    }
    // Carry pre-split metrics into their provider's own columns. metrics_src says
    // who they came from, so nothing has to be guessed; rows without one are left
    // alone rather than assigned to a provider that may not have produced them.
    if (in_array('ahrefs_volume', $added, true)) {
        foreach (array_keys(infra_kw_types()) as $type) {
            $db->prepare('UPDATE city_niche SET ' . $type . '_volume = volume, ' . $type . '_kd = kd, '
                       . $type . '_cpc = cpc, ' . $type . '_at = metrics_at
                          WHERE metrics_src = ? AND metrics_at <> ""')->execute([$type]);
        }
    }
    // One domain serves one city. Enforced by the database, not just by the form —
    // a partial unique index so the many un-assigned rows do not collide with
    // each other on "".
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS city_niche_domain
               ON city_niche (domain) WHERE domain <> ""');

    if (!$db->query('SELECT COUNT(*) FROM niches')->fetchColumn()) {
        $i = 0;
        foreach (INFRA_NICHE_SEED as $slug => [$label, $template]) {
            infra_niche_save($slug, $label, $i += 10, $template);
        }
    }
    $done = true;
    return $db;
}

/* ------------------------------------------------------------------ niches */

function infra_niche_slug(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

/** @return array slug => ['slug'=>,'label'=>,'sort'=>] in display order */
function infra_niches(): array
{
    $rows = infra_cities_init()->query('SELECT * FROM niches ORDER BY sort, slug')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) $out[$r['slug']] = $r;
    return $out;
}

function infra_niche_save(string $slug, string $label = '', ?int $sort = null, ?string $template = null): string
{
    $slug = infra_niche_slug($slug);
    if ($slug === '') return '';
    $db = infra_state_db();
    if ($sort === null) {
        $sort = (int) $db->query('SELECT COALESCE(MAX(sort),0) + 10 FROM niches')->fetchColumn();
    }
    // A niche with no template still looks up something sensible: the service
    // words from its own name plus the city.
    if ($template === null) $template = str_replace('-', ' ', $slug) . ' {city}';

    $st = $db->prepare('INSERT INTO niches (slug,label,sort,template) VALUES (?,?,?,?)
                        ON CONFLICT(slug) DO UPDATE SET label=excluded.label, sort=excluded.sort, template=excluded.template');
    $st->execute([$slug, trim($label) !== '' ? trim($label) : ucfirst($slug), $sort, trim($template)]);
    return $slug;
}

/** Change only the keyword template, leaving label and order alone. */
function infra_niche_set_template(string $slug, string $template): void
{
    infra_cities_init()->prepare('UPDATE niches SET template = ? WHERE slug = ?')
        ->execute([trim($template), infra_niche_slug($slug)]);
}

/** The provider a niche scores from. Falls back to the first declared provider. */
function infra_niche_source(string $slug): string
{
    $s = infra_niches()[$slug]['source'] ?? '';
    return isset(infra_kw_types()[$s]) ? $s : (string) array_key_first(infra_kw_types());
}

/** Switch a niche's scoring source and re-score every row it already holds. */
function infra_niche_set_source(string $slug, string $source): int
{
    $slug = infra_niche_slug($slug);
    if (!isset(infra_kw_types()[$source])) return 0;
    infra_cities_init()->prepare('UPDATE niches SET source = ? WHERE slug = ?')->execute([$source, $slug]);
    return infra_cn_rescore($slug);
}

/**
 * Recompute every auto score in a niche against its current source.
 * Hand-set scores are left alone, as everywhere else.
 */
function infra_cn_rescore(string $niche): int
{
    require_once __DIR__ . '/keywords.php';
    $db  = infra_cities_init();
    $src = infra_niche_source($niche);
    $st  = $db->prepare('SELECT * FROM city_niche WHERE niche = ?');
    $st->execute([$niche]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (($r['score_src'] ?? '') === 'hand') continue;
        $score = infra_kw_score(infra_cn_metrics($r, $src), $src);
        $db->prepare('UPDATE city_niche SET score = ?, score_src = ? WHERE niche = ? AND city_id = ?')
           ->execute([$score === null ? '' : (string) $score, $score === null ? '' : 'auto', $niche, $r['city_id']]);
        $n++;
    }
    return $n;
}

/** Store one city's SERP reading. Never touches the keyword metrics or the score. */
function infra_cn_store_serp(string $niche, string $cityId, array $d): void
{
    require_once __DIR__ . '/serp.php';
    $db = infra_cities_init();
    $st = $db->prepare('SELECT 1 FROM city_niche WHERE niche = ? AND city_id = ?');
    $st->execute([$niche, $cityId]);
    if (!$st->fetchColumn()) {
        $db->prepare('INSERT INTO city_niche (niche,city_id,selected,created_at,updated_at) VALUES (?,?,"",?,?)')
           ->execute([$niche, $cityId, infra_now(), infra_now()]);
    }
    $score = infra_serp_score($d);
    $db->prepare('UPDATE city_niche SET serp_map = ?, serp_ads = ?, serp_dirs = ?, serp_first = ?,
                  serp_top = ?, serp_score = ?, serp_at = ?, updated_at = ? WHERE niche = ? AND city_id = ?')
       ->execute([$d['map'] ?? '', $d['ads'] ?? '', $d['dirs'] ?? '', $d['first'] ?? '',
                  $d['top'] ?? '', $score === null ? '' : (string) $score,
                  infra_now(), infra_now(), $niche, $cityId]);
}

/** Cities still needing a SERP reading, best keyword-score first. */
function infra_cn_needs_serp(string $niche, array $cityIds = [], int $staleDays = 30, int $limit = 0): array
{
    $db = infra_cities_init();
    $fresh = ''; $p = [$niche]; $freshP = [];
    if ($staleDays === 0) {
        $fresh = ' AND (n.serp_at IS NULL OR n.serp_at = "")';
    } else {
        $fresh = ' AND (n.serp_at IS NULL OR n.serp_at = "" OR substr(n.serp_at,1,10) < ?)';
        $freshP[] = $staleDays > 0 ? infra_date_plus(-$staleDays) : infra_today();
    }
    $idIn = '';
    if ($cityIds) $idIn = ' AND c.id IN (' . implode(',', array_fill(0, count($cityIds), '?')) . ')';

    // Ordered by keyword score: a SERP costs a call each, so the cities worth
    // winning get looked at first and a truncated run still answers the question.
    $sql = 'SELECT c.* FROM city_niche n JOIN cities c ON c.id = n.city_id
             WHERE n.niche = ?' . $idIn . $fresh . '
             ORDER BY CAST(NULLIF(n.score,"") AS INTEGER) DESC, c.rank'
          . ($limit > 0 ? ' LIMIT ' . (int) $limit : '');
    $st = $db->prepare($sql);
    $st->execute(array_merge($p, $cityIds, $freshP));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Pull one provider's metric set out of a city_niche row. */
function infra_cn_metrics(array $row, string $type): array
{
    return [
        'volume' => (string) ($row[$type . '_volume'] ?? ''),
        'kd'     => (string) ($row[$type . '_kd'] ?? ''),
        'cpc'    => (string) ($row[$type . '_cpc'] ?? ''),
        'at'     => (string) ($row[$type . '_at'] ?? ''),
    ];
}

/** Deleting a niche drops its selections; the cities themselves are untouched. */
function infra_niche_delete(string $slug): int
{
    $db = infra_cities_init();
    $n = (int) $db->query('SELECT COUNT(*) FROM city_niche WHERE niche = ' . $db->quote($slug))->fetchColumn();
    $db->prepare('DELETE FROM city_niche WHERE niche = ?')->execute([$slug]);
    $db->prepare('DELETE FROM niches WHERE slug = ?')->execute([$slug]);
    return $n;
}

/* ------------------------------------------------------------------ cities */

function infra_cities_csv_path(): string
{
    return dirname(__DIR__) . '/data/us_cities.csv';
}

/**
 * Load data/us_cities.csv into the cities table.
 *
 * Rows are keyed by slug (`plano-tx`), NOT by rank — rank is a fact that moves
 * with every Census release, and a selection must not follow it onto a different
 * city. Same name twice in one state gets the rank appended.
 *
 * @return array{loaded:int,updated:int,error:string}
 */
function infra_cities_seed(): array
{
    $db = infra_cities_init();
    $path = infra_cities_csv_path();
    if (!is_readable($path)) {
        return ['loaded' => 0, 'updated' => 0, 'error' => 'Not readable: ' . $path];
    }
    $fh = fopen($path, 'r');
    if (!$fh) return ['loaded' => 0, 'updated' => 0, 'error' => 'Could not open ' . $path];

    $head = fgetcsv($fh);
    if (!$head || $head[0] !== 'rank') {
        fclose($fh);
        return ['loaded' => 0, 'updated' => 0, 'error' => 'Unexpected header — rebuild with data/build_cities.py'];
    }
    $before = (int) $db->query('SELECT COUNT(*) FROM cities')->fetchColumn();

    $st = $db->prepare('REPLACE INTO cities (id,rank,city,state,ss,population,lat,lng,area_codes,ac_source)
                        VALUES (?,?,?,?,?,?,?,?,?,?)');
    $seen = [];
    $db->beginTransaction();
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) < 9) continue;
        [$rank, $city, $state, $ss, $pop, $lat, $lng, $codes, $src] = $r;
        $id = infra_niche_slug($city) . '-' . strtolower($ss ?: 'us');
        if (isset($seen[$id])) $id .= '-' . (int) $rank;
        $seen[$id] = true;
        $st->execute([$id, (int) $rank, $city, $state, $ss, (int) $pop, $lat, $lng, $codes, $src]);
    }
    $db->commit();
    fclose($fh);

    $after = (int) $db->query('SELECT COUNT(*) FROM cities')->fetchColumn();
    return ['loaded' => $after, 'updated' => count($seen) - ($after - $before), 'error' => ''];
}

function infra_cities_count(): int
{
    return (int) infra_cities_init()->query('SELECT COUNT(*) FROM cities')->fetchColumn();
}

function infra_city_get(string $id): ?array
{
    $st = infra_cities_init()->prepare('SELECT * FROM cities WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Top N cities by population per state — "add the biggest cities in this
 * state" quick-add. Relocated here 2026-11-28 from includes/sales_prospecting.
 * php's sales_resolve_cities() (same function, same fleet.db `cities` table —
 * sales_fleet_db() and infra_state_db() were already two names for the same
 * file) so the PlusCities New Client wizard's city picker can share it
 * instead of re-querying the same table a third way; sales_resolve_cities()
 * is now a thin wrapper over this.
 */
function infra_cities_top_by_population(array $stateAbbrevs, int $perState): array
{
    $perState = max(1, min(50, $perState));
    $out = [];
    $stmt = infra_cities_init()->prepare(
        'SELECT id, city, state, ss, population, lat, lng FROM cities WHERE ss = ? ORDER BY population DESC LIMIT ?'
    );
    foreach ($stateAbbrevs as $ss) {
        $ss = strtoupper(trim((string) $ss));
        if ($ss === '' || strlen($ss) !== 2) continue;
        $stmt->bindValue(1, $ss, PDO::PARAM_STR);
        $stmt->bindValue(2, $perState, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[] = $row;
    }
    return $out;
}

/**
 * Every city in a state whose population falls in [$minPop, $maxPop] — "add
 * every small town in this band" quick-add, for niches like septic (demand
 * concentrates where there's no municipal sewer, which "top N by population"
 * can never reach: it's capped at 50 and even the 50th-biggest Texas city is
 * ~83k people, nowhere near the under-15k range most Texas towns actually
 * fall in). Capped at 1,000 rows per state as a sanity bound, not a real
 * expected ceiling — the cost-estimate step before "Start search" is the real
 * safeguard against an oversized run, same as infra_cities_top_by_population().
 */
function infra_cities_population_range(array $stateAbbrevs, int $minPop, int $maxPop, int $limit = 1000): array
{
    $minPop = max(0, $minPop);
    $maxPop = max($minPop, $maxPop);
    $limit  = max(1, min(1000, $limit));
    $out = [];
    $stmt = infra_cities_init()->prepare(
        'SELECT id, city, state, ss, population, lat, lng FROM cities WHERE ss = ? AND population BETWEEN ? AND ? ORDER BY population DESC LIMIT ?'
    );
    foreach ($stateAbbrevs as $ss) {
        $ss = strtoupper(trim((string) $ss));
        if ($ss === '' || strlen($ss) !== 2) continue;
        $stmt->bindValue(1, $ss, PDO::PARAM_STR);
        $stmt->bindValue(2, $minPop, PDO::PARAM_INT);
        $stmt->bindValue(3, $maxPop, PDO::PARAM_INT);
        $stmt->bindValue(4, $limit, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[] = $row;
    }
    return $out;
}

/**
 * Prefix-match city search — the search-and-add picker's type-ahead. Always
 * population DESC (exact-prefix matches first) so the biggest, most likely
 * match is always at the top. $state is an optional `ss` filter; '' searches
 * every state. Relocated here 2026-11-28, see infra_cities_top_by_population()'s
 * docblock for why.
 */
function infra_cities_search(string $query, string $state = '', int $limit = 20): array
{
    $query = trim($query);
    if ($query === '') return [];
    $limit = max(1, min(50, $limit));
    $state = strtoupper(trim($state));

    $where = ['city LIKE :prefix'];
    $params = [':prefix' => $query . '%', ':exact' => $query];
    if ($state !== '' && strlen($state) === 2) {
        $where[] = 'ss = :ss';
        $params[':ss'] = $state;
    }
    $sql = 'SELECT id, city, state, ss, population, lat, lng FROM cities WHERE ' . implode(' AND ', $where)
         . ' ORDER BY (LOWER(city) = LOWER(:exact)) DESC, population DESC LIMIT ' . $limit;
    $stmt = infra_cities_init()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function infra_haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * The N cities nearest a given point, by real distance — "pick an anchor
 * city, see what's around it." Not scoped to one state (a metro can straddle
 * a state line). Includes the anchor point's own city if it's in the results
 * (distance ~0). Relocated here 2026-11-28, see infra_cities_top_by_population()'s
 * docblock for why — including the real `CAST(lat AS REAL)`/`CAST(lng AS REAL)`
 * fix: `cities.lat`/`lng` are stored as TEXT, so an uncast BETWEEN silently
 * does a STRING comparison against these numeric bind params and returns
 * nonsense (confirmed live: Louisiana towns 380km away as Dallas's "nearest
 * neighbors" before this fix).
 * @return array<array{id,city,state,ss,population,lat,lng,distance_km}>
 */
function infra_cities_near(float $lat, float $lng, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));
    $deltaDeg = 2.0; // ≈220km half-width box to start
    $rows = [];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $stmt = infra_cities_init()->prepare(
            'SELECT id, city, state, ss, population, lat, lng FROM cities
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
        $row['distance_km'] = round(infra_haversine_km($lat, $lng, (float) $row['lat'], (float) $row['lng']), 1);
    }
    unset($row);
    usort($rows, fn($a, $b) => $a['distance_km'] <=> $b['distance_km']);
    return array_slice($rows, 0, $limit);
}

/** Area codes for a city as a list, best suggestion first. */
function infra_city_area_codes(array $city): array
{
    $s = trim($city['area_codes'] ?? '');
    return $s === '' ? [] : preg_split('/\s+/', $s);
}

/**
 * Sortable columns, mapped to SQL. A whitelist, so a sort key from the query
 * string can never reach the statement as anything but one of these.
 *
 * Blanks always sort last whichever direction you pick — a city nobody has
 * fetched yet is not the best or the worst, it is unknown, and floating unknowns
 * to the top of a descending sort would bury the answer.
 */
function infra_cities_sorts(): array
{
    $s = [
        'rank'  => 'c.rank',
        'city'  => 'LOWER(c.city)',
        'ss'    => 'c.ss',
        'pop'   => 'c.population',
        'score' => 'CAST(NULLIF(n.score,"") AS INTEGER)',
        'serp'  => 'CAST(NULLIF(n.serp_score,"") AS INTEGER)',
    ];
    foreach (array_keys(infra_kw_types()) as $t) {
        $s[$t . '_volume'] = 'CAST(NULLIF(n.' . $t . '_volume,"") AS INTEGER)';
        $s[$t . '_kd']     = 'CAST(NULLIF(n.' . $t . '_kd,"") AS INTEGER)';
        $s[$t . '_cpc']    = 'CAST(NULLIF(n.' . $t . '_cpc,"") AS REAL)';
    }
    return $s;
}

function infra_cities_order_sql(string $sort, string $dir): string
{
    $cols = infra_cities_sorts();
    $expr = $cols[$sort] ?? $cols['rank'];
    $dir  = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
    return ' ORDER BY (' . $expr . ') IS NULL, ' . $expr . ' ' . $dir . ', c.rank';
}

/**
 * Browse the city pool.
 *
 * @param array $f  q, state, min_pop, max_rank, limit, offset, niche, sort, dir
 * @return array{rows:array,total:int}
 */
function infra_cities_browse(array $f = []): array
{
    $db = infra_cities_init();
    $w = [];
    $p = [];
    if (trim($f['q'] ?? '') !== '') {
        $w[] = '(LOWER(city) LIKE ? OR LOWER(state) LIKE ? OR ss = ?)';
        $q = '%' . strtolower(trim($f['q'])) . '%';
        $p[] = $q; $p[] = $q; $p[] = strtoupper(trim($f['q']));
    }
    if (trim($f['state'] ?? '') !== '') { $w[] = 'ss = ?';          $p[] = strtoupper(trim($f['state'])); }
    if ((int) ($f['min_pop']  ?? 0))    { $w[] = 'population >= ?'; $p[] = (int) $f['min_pop']; }
    if ((int) ($f['max_rank'] ?? 0))    { $w[] = 'rank <= ?';       $p[] = (int) $f['max_rank']; }
    $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';

    $st = $db->prepare('SELECT COUNT(*) FROM cities c' . $where);
    $st->execute($p);
    $total = (int) $st->fetchColumn();

    // Sorting by a metric means sorting by a column on city_niche, so the browse
    // query joins it. LEFT, because most cities have no row there at all and an
    // inner join would quietly shrink the pool to whatever has been fetched.
    $limit  = max(1, min(500, (int) ($f['limit'] ?? 100)));
    $offset = max(0, (int) ($f['offset'] ?? 0));
    $order  = infra_cities_order_sql((string) ($f['sort'] ?? 'rank'), (string) ($f['dir'] ?? 'asc'));
    $st = $db->prepare('SELECT c.* FROM cities c
                        LEFT JOIN city_niche n ON n.city_id = c.id AND n.niche = ?'
                        . $where . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset);
    $st->execute(array_merge([(string) ($f['niche'] ?? '')], $p));
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
}

/**
 * Every city id matching a filter, ranked — no page limit.
 *
 * infra_cities_browse() caps its limit at 500 for the table's sake; a sweep needs
 * the whole set, so it asks separately rather than paging.
 */
function infra_cities_filtered_ids(array $f): array
{
    $db = infra_cities_init();
    $w = []; $p = [];
    if (trim($f['q'] ?? '') !== '') {
        $w[] = '(LOWER(city) LIKE ? OR LOWER(state) LIKE ? OR ss = ?)';
        $q = '%' . strtolower(trim($f['q'])) . '%';
        $p[] = $q; $p[] = $q; $p[] = strtoupper(trim($f['q']));
    }
    if (trim($f['state'] ?? '') !== '') { $w[] = 'ss = ?';          $p[] = strtoupper(trim($f['state'])); }
    if ((int) ($f['min_pop'] ?? 0))     { $w[] = 'population >= ?'; $p[] = (int) $f['min_pop']; }
    $st = $db->prepare('SELECT id FROM cities' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY rank');
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_COLUMN, 0);
}

/**
 * Cities whose searchable name is shared with another city.
 *
 * 385 of the 1,923 cities over 20,000 people share a name with at least one
 * other: five Columbuses, three Jacksonvilles, two Palm Springs. A keyword built
 * from the name alone asks about all of them at once and gets back the numbers
 * of whichever one the search engine considers "the" Columbus — so the small
 * namesake inherits the big one's volume and looks far better than it is.
 *
 * The biggest by population is taken as the one the figures really describe.
 * That is a heuristic, which is why this flags rather than corrects: the numbers
 * are shown with a warning instead of being quietly adjusted or hidden.
 *
 * A template carrying {ss} or {state} disambiguates by itself, so there are no
 * collisions to report.
 *
 * @return array normalised name => ['cities' => [...], 'primary' => city_id]
 */
function infra_city_name_groups(string $template = '{city}'): array
{
    require_once __DIR__ . '/keywords.php';
    static $cache = [];
    if (strpos($template, '{ss}') !== false || strpos($template, '{state}') !== false) return [];
    if (isset($cache['x'])) return $cache['x'];

    $rows = infra_cities_init()
        ->query('SELECT id, city, ss, population FROM cities')->fetchAll(PDO::FETCH_ASSOC);
    $byName = [];
    foreach ($rows as $r) {
        $byName[strtolower(infra_kw_city_name($r))][] = $r;
    }
    $out = [];
    foreach ($byName as $name => $list) {
        if (count($list) < 2) continue;
        usort($list, fn($a, $b) => (int) $b['population'] <=> (int) $a['population']);
        $out[$name] = ['cities' => $list, 'primary' => $list[0]['id']];
    }
    return $cache['x'] = $out;
}

/** The collision a city is caught in, or null. */
function infra_city_shared(array $city, array $groups): ?array
{
    require_once __DIR__ . '/keywords.php';
    $g = $groups[strtolower(infra_kw_city_name($city))] ?? null;
    if (!$g) return null;
    $others = array_values(array_filter($g['cities'], fn($c) => $c['id'] !== ($city['id'] ?? '')));
    return ['others' => $others, 'is_primary' => ($g['primary'] === ($city['id'] ?? '')),
            'primary' => $g['cities'][0]];
}

function infra_states_list(): array
{
    return infra_cities_init()
        ->query('SELECT DISTINCT ss FROM cities WHERE ss <> "" ORDER BY ss')
        ->fetchAll(PDO::FETCH_COLUMN, 0);
}

/* ------------------------------------------------------- selections (plan) */

/** @return array city_id => row, for one niche */
function infra_cn_all(string $niche): array
{
    $st = infra_cities_init()->prepare('SELECT * FROM city_niche WHERE niche = ?');
    $st->execute([$niche]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['city_id']] = $r;
    return $out;
}

/** Selected cities for a niche, joined to their city facts. */
function infra_cn_selected(string $niche, string $sort = 'rank', string $dir = 'asc'): array
{
    $st = infra_cities_init()->prepare(
        'SELECT n.*, c.* FROM city_niche n JOIN cities c ON c.id = n.city_id
          WHERE n.niche = ? AND n.selected = "yes"' . infra_cities_order_sql($sort, $dir));
    $st->execute([$niche]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Record what we know about a city without picking it. This is the informational
 * step that comes BEFORE selecting — a number jotted against a city you are still
 * thinking about must not add it to the niche.
 */
function infra_cn_note_metric(string $niche, string $cityId, array $in): string
{
    $db = infra_cities_init();
    if (!infra_city_get($cityId)) return 'unknown city';
    $db->prepare('INSERT OR IGNORE INTO city_niche (niche,city_id,selected,created_at,updated_at) VALUES (?,?,"",?,?)')
       ->execute([$niche, $cityId, infra_now(), infra_now()]);
    return infra_cn_update($niche, $cityId, $in);
}

/** Every domain already spoken for, across all niches: domain => "niche/city". */
function infra_cn_domains_taken(): array
{
    $rows = infra_cities_init()
        ->query('SELECT n.domain, n.niche, c.city, c.ss FROM city_niche n
                   LEFT JOIN cities c ON c.id = n.city_id
                  WHERE n.domain <> ""')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[strtolower($r['domain'])] = $r['niche'] . ' / ' . ($r['city'] ?: '?') . ', ' . ($r['ss'] ?: '?');
    }
    return $out;
}

/** Add a city to a niche. Anything already recorded against it is kept. */
function infra_cn_select(string $niche, string $cityId): bool
{
    $db = infra_cities_init();
    if (!infra_city_get($cityId)) return false;
    $st = $db->prepare('SELECT selected FROM city_niche WHERE niche = ? AND city_id = ?');
    $st->execute([$niche, $cityId]);
    $cur = $st->fetch(PDO::FETCH_ASSOC);
    if ($cur && $cur['selected'] === 'yes') return false;

    if ($cur) {
        $db->prepare('UPDATE city_niche SET selected = "yes", updated_at = ? WHERE niche = ? AND city_id = ?')
           ->execute([infra_now(), $niche, $cityId]);
    } else {
        $db->prepare('INSERT INTO city_niche (niche,city_id,selected,created_at,updated_at) VALUES (?,?,"yes",?,?)')
           ->execute([$niche, $cityId, infra_now(), infra_now()]);
    }
    return true;
}

/**
 * Drop a city from the plan but keep what we learned about it. The domain link
 * is released — a domain must not stay bound to a city nobody is building — and
 * the Ahrefs figure stays, because it is research, not a decision.
 */
function infra_cn_unselect(string $niche, string $cityId): void
{
    infra_cities_init()->prepare(
        'UPDATE city_niche SET selected = "", domain = "", updated_at = ? WHERE niche = ? AND city_id = ?')
        ->execute([infra_now(), $niche, $cityId]);
}

/**
 * Update one selection. Only supplied fields move.
 * @return string '' on success, otherwise why it was refused
 */
function infra_cn_update(string $niche, string $cityId, array $in): string
{
    $db = infra_cities_init();
    $st = $db->prepare('SELECT * FROM city_niche WHERE niche = ? AND city_id = ?');
    $st->execute([$niche, $cityId]);
    $cur = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cur) return 'nothing recorded for this city';

    $set = [];
    $p   = [];
    // Metrics are not hand-editable any more: they belong to a provider and a
    // fetch date, and a typed number in a provider's column would be a fact
    // attributed to a source that never said it.
    foreach (['score', 'area_code', 'phone', 'domain', 'note'] as $col) {
        if (!array_key_exists($col, $in)) continue;
        $v = trim((string) $in[$col]);

        if ($col === 'score') {
            if ($v !== '') {
                if (!is_numeric($v) || $v < 1 || $v > 10) return 'score must be 1-10';
                $v = (string) (int) round((float) $v);
            }
            // A hand-typed score is marked as such, the same way a hand-set
            // availability verdict is — so a guess never reads as a measurement.
            if ($v !== ($cur['score'] ?? '')) {
                $set[] = 'score_src = ?';
                $p[]   = $v === '' ? '' : 'hand';
            }
        }
        if ($col === 'domain' && $v !== '') {
            $v = strtolower($v);
            if (!infra_state_get_domain($v)) return 'unknown domain: ' . $v;
            $taken = $db->prepare('SELECT niche, city_id FROM city_niche
                                    WHERE domain = ? AND NOT (niche = ? AND city_id = ?)');
            $taken->execute([$v, $niche, $cityId]);
            if ($row = $taken->fetch(PDO::FETCH_ASSOC)) {
                return $v . ' is already on ' . $row['niche'] . ' / ' . $row['city_id'];
            }
        }
        $set[] = $col . ' = ?';
        $p[]   = $v;
    }
    if (!$set) return '';

    $set[] = 'updated_at = ?';
    $p[]   = infra_now();
    $p[]   = $niche;
    $p[]   = $cityId;
    $db->prepare('UPDATE city_niche SET ' . implode(', ', $set) . ' WHERE niche = ? AND city_id = ?')->execute($p);
    return '';
}

/**
 * Write fetched metrics for one city and re-score it.
 *
 * The score is recomputed from the new numbers UNLESS it was set by hand — a
 * typed judgement outranks the formula, and a fetch must not silently overwrite
 * it. Same rule as a hand-set availability verdict surviving a re-check.
 */
function infra_cn_store_metrics(string $niche, string $cityId, array $m, string $src = 'ahrefs'): void
{
    require_once __DIR__ . '/keywords.php';
    $db = infra_cities_init();
    if (!isset(infra_kw_types()[$src])) return;

    $st = $db->prepare('SELECT * FROM city_niche WHERE niche = ? AND city_id = ?');
    $st->execute([$niche, $cityId]);
    $cur = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cur) {
        $db->prepare('INSERT INTO city_niche (niche,city_id,selected,created_at,updated_at) VALUES (?,?,"",?,?)')
           ->execute([$niche, $cityId, infra_now(), infra_now()]);
        $cur = [];
    }

    // Only this provider's own columns are touched. Fetching from one provider
    // must never disturb what the other one said about the same city.
    $set = [$src . '_volume = ?', $src . '_kd = ?', $src . '_cpc = ?', $src . '_at = ?', 'updated_at = ?'];
    $p   = [(string) ($m['volume'] ?? ''), (string) ($m['kd'] ?? ''), (string) ($m['cpc'] ?? ''),
            infra_now(), infra_now()];

    // The score follows the niche's chosen source, so fetching from the other
    // provider records its numbers without moving the score.
    $primary = infra_niche_source($niche);
    if (($cur['score_src'] ?? '') !== 'hand' && $src === $primary) {
        $score = infra_kw_score($m, $src);
        $set[] = 'score = ?';     $p[] = $score === null ? '' : (string) $score;
        $set[] = 'score_src = ?'; $p[] = $score === null ? '' : 'auto';
    }
    $p[] = $niche; $p[] = $cityId;
    $db->prepare('UPDATE city_niche SET ' . implode(', ', $set) . ' WHERE niche = ? AND city_id = ?')->execute($p);
}

/**
 * Cities needing a metrics fetch for this niche, oldest first.
 *
 * @param string $scope 'selected' | 'all-known' | 'missing'
 * @param int    $staleDays  re-fetch anything older than this; 0 = only blanks
 */
/**
 * Cities still needing a fetch from one provider, ranked.
 *
 * $staleDays: -1 everything not already fetched TODAY · 0 only cities never
 *             fetched · N > 0 anything older than N days.
 *
 * -1 deliberately means "not today" rather than "literally everything". A sweep
 * bigger than the time budget stops partway and asks to be run again; if the
 * second run re-included what the first had just fetched, it would loop over the
 * same opening rows for ever and never reach the end. It also stops a double
 * click paying twice.
 *
 * Staleness is PER PROVIDER — numbers from Ahrefs say nothing about whether
 * DataForSEO has ever been asked about the same city.
 *
 * @param array $cityIds  limit to these cities (a filter sweep or ticked rows);
 *                        empty means every selected city in the niche
 */
function infra_cn_needs_metrics(string $niche, array $cityIds = [], int $staleDays = 30, string $type = 'ahrefs'): array
{
    $db = infra_cities_init();
    if (!isset(infra_kw_types()[$type])) return [];

    // The freshness test lives on city_niche, which may have no row for a city
    // yet — so the join is LEFT and a missing row counts as never fetched.
    $fresh = '';
    $freshP = [];
    if ($staleDays === 0) {
        $fresh = ' AND (n.' . $type . '_at IS NULL OR n.' . $type . '_at = "")';
    } else {
        // -1 ("everything again") uses today as the cutoff so a resumed sweep
        // moves forward instead of restarting on the rows it just paid for.
        $fresh = ' AND (n.' . $type . '_at IS NULL OR n.' . $type . '_at = "" OR substr(n.' . $type . '_at,1,10) < ?)';
        $freshP[] = $staleDays > 0 ? infra_date_plus(-$staleDays) : infra_today();
    }

    if ($cityIds) {
        $in = implode(',', array_fill(0, count($cityIds), '?'));
        $st = $db->prepare('SELECT c.* FROM cities c
                            LEFT JOIN city_niche n ON n.city_id = c.id AND n.niche = ?
                             WHERE c.id IN (' . $in . ')' . $fresh . ' ORDER BY c.rank');
        // Bound in the order the placeholders appear: niche, then the ids, then
        // the staleness date.
        $st->execute(array_merge([$niche], $cityIds, $freshP));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $st = $db->prepare('SELECT c.* FROM city_niche n JOIN cities c ON c.id = n.city_id
                         WHERE n.niche = ? AND n.selected = "yes"' . $fresh . ' ORDER BY c.rank');
    $st->execute(array_merge([$niche], $freshP));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Counts per niche for the tab strip: selected, and how many have a domain. */
function infra_cn_counts(): array
{
    $rows = infra_cities_init()->query(
        'SELECT niche, COUNT(*) n, SUM(CASE WHEN domain <> "" THEN 1 ELSE 0 END) d
           FROM city_niche WHERE selected = "yes" GROUP BY niche')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) $out[$r['niche']] = ['selected' => (int) $r['n'], 'linked' => (int) $r['d']];
    return $out;
}
