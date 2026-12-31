<?php
/**
 * includes/sales_prospecting_cli.php — CLI-only detached worker for the Sales
 * prospecting tool (see admin/sales.php / admin/sales_launch.php).
 *
 * Launched via ms_launch_job_now() (includes/multisite/batch.php) — the
 * fleet's own proven background-job mechanism, reused as-is rather than
 * rebuilt (see includes/sales_prospecting.php's own docblock for why).
 *
 * Writes its own structured run-status file (sales_runs/runs/{run_id}.json),
 * same shape/intent as pluscities_bulk_pages_cli.php's: an immediate
 * 'running' marker before any real work starts, then a fresh write after
 * EVERY CITY completes — not just at the end — so progress is visible the
 * whole way through a run that can take minutes. Atomic tmp-then-rename, so
 * a poller never reads a half-written file. The `results` list in this file
 * is a short ROLLING window for the progress screen, not the real list —
 * the real list is every row in sales.db, written as soon as it's found.
 *
 * Usage: php includes/sales_prospecting_cli.php --run-id=X --niche=label
 *   --search-term=term --is-category=0|1 --niche-keyword=keyword
 *   --cities-file=<path to a JSON file of [{city,state,ss,lat,lng,radius_km}]>
 *   (or --cities=<the same JSON inline>, for a direct manual invocation —
 *   sales_launch_job() itself always uses --cities-file=, a city list large
 *   enough to carry a real "finish this state" sweep has been confirmed to
 *   outright fail as a single argv string well under the system's own
 *   documented ARG_MAX in at least one real execution environment)
 *   --businesses-per-city=20 --domain-rank=0|1 --domain-contains=septic
 *
 * --domain-contains is an optional substring filter (case-insensitive) checked
 * against each result's own domain before anything else — a business whose
 * domain doesn't match is skipped before the real homepage fetch, known-domain
 * lookup, or save, not just hidden afterward. Narrower than the category/
 * keyword search itself, which can't be constrained this way at the API level
 * (DataForSEO has no "only return businesses with X in their domain" filter).
 *
 * --niche is the stable display label saved into every found lead's `niche`
 * column (a category slug, or a keyword GROUP's name); --search-term is the
 * literal string actually sent to DataForSEO (identical to --niche for a
 * category, but the specific keyword phrase for a keyword-group run) —
 * resolved once by admin/sales_launch.php's sales_resolve_niche_selection()
 * before this worker ever launches, not re-derived here.
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "sales_prospecting_cli.php is CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/sales_prospecting.php';
require_once __DIR__ . '/multisite/batch.php'; // ms_pid_start_time() — liveness bookkeeping, shared not reinvented
require_once __DIR__ . '/../admin/infra/lib/keywords.php';

$runId = ''; $niche = ''; $searchTerm = ''; $isCategory = false; $nicheKeyword = '';
$citiesArg = ''; $citiesFile = ''; $businessesPerCity = 20; $domainRankEnabled = false; $domainContains = '';
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--run-id='))              $runId = substr($a, 9);
    if (str_starts_with($a, '--niche='))                $niche = substr($a, 8);
    if (str_starts_with($a, '--search-term='))          $searchTerm = substr($a, 14);
    if (str_starts_with($a, '--is-category='))          $isCategory = substr($a, 14) === '1';
    if (str_starts_with($a, '--niche-keyword='))        $nicheKeyword = substr($a, 16);
    if (str_starts_with($a, '--cities='))                $citiesArg = substr($a, 9);
    if (str_starts_with($a, '--cities-file='))           $citiesFile = substr($a, 14);
    if (str_starts_with($a, '--businesses-per-city='))    $businessesPerCity = (int) substr($a, 22);
    if (str_starts_with($a, '--domain-rank='))            $domainRankEnabled = substr($a, 14) === '1';
    if (str_starts_with($a, '--domain-contains='))        $domainContains = substr($a, 18);
}
if ($searchTerm === '') $searchTerm = $niche; // back-compat guard, should always be set by the launcher
if ($runId === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $runId)) {
    fwrite(STDERR, "Missing or invalid run-id\n"); exit(2);
}
// --cities-file= (sales_launch_job()'s own normal path, since Dec 2026 — a city list
// can run well past what a single argv string can safely carry) takes priority;
// --cities= stays supported for any direct CLI invocation (manual testing, an older
// caller) that still wants to pass the list inline.
if ($citiesFile !== '') {
    $citiesArg = (string) @file_get_contents($citiesFile);
}
$cities = json_decode($citiesArg, true);
$cities = is_array($cities) ? $cities : [];
$states = array_values(array_unique(array_column($cities, 'ss'))); // cosmetic only, for the status JSON's summary line

$runsDir = sales_runs_dir() . '/runs/';
if (!is_dir($runsDir)) mkdir($runsDir, 0775, true);
$statusFile = $runsDir . $runId . '.json';
$startedAt  = gmdate('c');

$results = []; // rolling window only, capped below — the real list lives in sales.db
$errorCounts = []; // EVERY distinct failure message ever seen this run, not just the last 30 —
                    // a run that fails for the same reason on every city (e.g. "HTTP 402: Payment
                    // Required") needs that reason visible as one clear line, not buried 100 times
                    // deep in a rolling window that scrolled past it long ago.
$costUsd = 0.0; $costAhrefsUnits = 0; // running REAL totals, not the pre-launch estimate — mirrored into sales_cost_log too
/**
 * $detail carries WITHIN-city / within-phase progress — which city is active right
 * now, how many businesses it returned vs. how many have been checked so far, and
 * (in the final rank phase) how many domains have been rank-checked so far. Without
 * this, a city with a large businesses-per-city cap goes silent for the entire time
 * it takes to check every business (a real WordPress + sitemap fetch each), which
 * reads as "stuck" even though it's working — this is what makes that visible.
 */
$writeStatus = function (string $state, int $citiesDone, int $citiesTotal, int $foundNew, int $skippedKnown, int $errors, array $detail = []) use (
    $statusFile, $runId, $startedAt, $niche, $states, $businessesPerCity, $domainContains, $domainRankEnabled, &$results, &$errorCounts, &$costUsd, &$costAhrefsUnits
) {
    $errorSummary = $errorCounts;
    arsort($errorSummary);
    $errorSummaryOut = [];
    foreach (array_slice($errorSummary, 0, 5, true) as $msg => $count) {
        $errorSummaryOut[] = ['msg' => $msg, 'count' => $count];
    }
    $payload = array_merge([
        'run_id'                   => $runId,
        'job_type'                  => 'discovery', // tells the shared progress banner which label set to use
        'state'                     => $state,   // running | done | failed  (ms_read_run() downgrades a dead 'running' to 'stale')
        'pid'                       => getmypid(),
        'pid_started'               => ms_pid_start_time(getmypid()),
        'started_at'                => $startedAt,
        'finished_at'               => $state === 'running' ? null : gmdate('c'),
        'niche'                     => $niche,
        'states'                    => $states,
        // Search characteristics, set once at launch — "what was this run actually
        // searching for" (admin/sales.php's per-state coverage line reads these back),
        // not progress fields, so they don't change call to call.
        'businesses_per_city'       => $businessesPerCity,
        'domain_contains'           => $domainContains,
        'domain_rank_enabled'       => $domainRankEnabled,
        'cities_done'               => $citiesDone,
        'cities_total'              => $citiesTotal,
        'done'                      => $citiesDone,   // same field names the shared progress-poll pattern expects
        'total'                     => $citiesTotal,
        'found_new'                 => $foundNew,
        'skipped_known'             => $skippedKnown,
        'errors'                    => $errors,
        'error_summary'             => $errorSummaryOut, // top 5 distinct failure messages, most frequent first
        'phase'                     => 'searching',   // searching | checking_businesses | looking_up_rank
        'current_city'              => null,
        'city_businesses_found'     => null,
        'city_businesses_checked'   => null,
        'rank_checked'              => null,
        'rank_total'                => null,
        'cost_dataforseo_usd'       => round($costUsd, 4),    // REAL spend so far this run, read straight from DataForSEO's own responses
        'cost_ahrefs_units'         => $costAhrefsUnits,       // REAL units so far this run, read from Ahrefs' response headers
        'results'                   => array_slice($results, -30), // rolling window, not the full list
    ], $detail);
    $tmp = $statusFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $statusFile);
    }
};

$writeStatus('running', 0, 0, 0, 0, 0); // immediate marker — the progress screen is already polling by the time this line runs

if ($niche === '' || !$cities) {
    $writeStatus('failed', 0, 0, 0, 0, 0);
    fwrite(STDERR, "Missing niche or cities\n");
    exit(1);
}
$c = infra_kw_provider('dataforseo');
if (empty($c['login'])) {
    $writeStatus('failed', 0, 0, 0, 0, 0);
    fwrite(STDERR, "DataForSEO is not configured\n");
    exit(1);
}

$citiesTotal = count($cities);
$citiesDone = 0; $foundNew = 0; $skippedKnown = 0; $errors = 0;
$newDomainsThisRun = [];

// Cities are searched SALES_CITY_SEARCH_CONCURRENCY at a time, not one at a time —
// the search call itself (not the per-business site checks below, already
// concurrent) was the real bottleneck: a prior real run averaged ~7.8s/city with
// every city waited on in turn. Overlapping the search requests cuts that
// proportionally; everything after a city's search result comes back (business
// filtering, site checks, saving) stays exactly as it was, per city, in order.
foreach (array_chunk($cities, SALES_CITY_SEARCH_CONCURRENCY) as $chunk) {
    $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors, [
        'phase' => 'searching', 'current_city' => $chunk[0]['city'] . ', ' . $chunk[0]['ss'] . ' (+' . (count($chunk) - 1) . ' more)',
        'niche_mode' => $isCategory ? 'category' : 'keyword',
    ]);
    $searches = sales_dataforseo_search_many($c, $chunk, $isCategory, $searchTerm, $businessesPerCity, SALES_CITY_SEARCH_CONCURRENCY);

    foreach ($chunk as $i => $city) {
    $cityLabel = $city['city'] . ', ' . $city['ss'];
    $search = $searches[$i];
    $costUsd += $search['cost'];
    sales_log_cost($runId, 'dataforseo', $isCategory ? 'business_search' : 'maps_search', $search['cost'], 'usd');
    if (!$search['ok']) {
        $errors++;
        $errorCounts[$search['msg']] = ($errorCounts[$search['msg']] ?? 0) + 1;
        $results[] = ['city' => $city['city'], 'state' => $city['ss'], 'status' => 'failed', 'msg' => $search['msg']];
        $citiesDone++;
        $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors);
        continue;
    }
    // A completed search (found something or not) is real coverage either way —
    // recorded regardless of $foundNew, so a sparse city/niche combo doesn't look
    // "never searched" forever just because nothing new turned up.
    sales_coverage_mark_searched($searchTerm, $niche, $isCategory, (string) ($city['city_id'] ?? sales_city_id_for($city['city'], $city['ss'])), $city['ss']);

    $itemsTotal = count($search['items']);
    $cityFoundNew = 0; $citySkipped = 0; $itemsChecked = 0;
    $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors, [
        'phase' => 'checking_businesses', 'current_city' => $cityLabel,
        'city_businesses_found' => $itemsTotal, 'city_businesses_checked' => 0,
    ]);

    // Cheap, no-network filtering first — collects only the businesses that
    // actually need a real site check into $candidates, same skip rules as
    // before (no website / domain-contains mismatch / already-known domain).
    $candidates = [];
    foreach ($search['items'] as $item) {
        $website = (string) ($item['url'] ?? '');
        if ($website === '') { $itemsChecked++; continue; } // no website at all — nothing to evaluate, not saved
        $domain = sales_normalize_domain((string) ($item['domain'] ?? $website));
        if ($domain === '') { $itemsChecked++; continue; }

        // Checked before the known-domain lookup or any real fetch — a free, instant
        // skip (just a substring check) rather than spending a homepage fetch on a
        // business that won't be saved anyway.
        if ($domainContains !== '' && stripos($domain, $domainContains) === false) {
            $itemsChecked++;
            continue;
        }

        if (sales_prospect_exists($domain)) {
            $citySkipped++; $skippedKnown++; $itemsChecked++;
            continue; // skip-known-domains, by design
        }

        $candidates[] = ['item' => $item, 'domain' => $domain, 'website' => $website];
    }
    $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors, [
        'phase' => 'checking_businesses', 'current_city' => $cityLabel,
        'city_businesses_found' => $itemsTotal, 'city_businesses_checked' => $itemsChecked,
    ]);

    // The real homepage/WordPress/sitemap fetches, overlapped SALES_SITE_CHECK_CONCURRENCY
    // at a time instead of one full serial timeout-chain per business — see
    // sales_check_businesses_concurrent()'s own docblock for why. Chunked (rather
    // than one giant batch for the whole city) so the progress banner still
    // updates every chunk instead of going silent until the whole city is done.
    foreach (array_chunk($candidates, SALES_SITE_CHECK_CONCURRENCY) as $chunk) {
        $checks = sales_check_businesses_concurrent($chunk);
        foreach ($chunk as $ci => $cand) {
            $check = $checks[$ci];
            $item = $cand['item'];
            $inserted = sales_insert_prospect([
                'domain'               => $cand['domain'],
                'website_url'          => $cand['website'],
                'business_name'        => (string) ($item['title'] ?? ''),
                'phone'                => (string) ($item['phone'] ?? ''),
                'niche'                => $niche,
                'niche_keyword'        => $nicheKeyword,
                'city'                 => $city['city'],
                'state'                => $city['ss'],
                'google_rating'        => $item['rating']['value'] ?? null,
                'google_review_count'  => $item['rating']['votes_count'] ?? null,
                'is_wordpress'         => $check['is_wordpress'],
                'sitemap_url_count'    => $check['sitemap_url_count'],
                'office_cities'        => $check['office_cities'],
                'found_run_id'         => $runId,
            ]);
            if ($inserted) { $cityFoundNew++; $foundNew++; $newDomainsThisRun[] = $cand['domain']; }
            $itemsChecked++;
        }
        $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors, [
            'phase' => 'checking_businesses', 'current_city' => $cityLabel,
            'city_businesses_found' => $itemsTotal, 'city_businesses_checked' => $itemsChecked,
        ]);
    }
    $results[] = [
        'city' => $city['city'], 'state' => $city['ss'], 'status' => 'ok',
        'msg' => $cityFoundNew . ' new, ' . $citySkipped . ' already known',
    ];
    $citiesDone++;
    $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors);
    } // end foreach ($chunk as $i => $city)
}

// Domain Rating comes from Ahrefs, not DataForSEO (swapped 2026-11-27 — DataForSEO's
// backlinks/bulk_ranks/live is a raw 0-1000 graph score, not the familiar 0-100 DR).
// Done after discovery, only for domains this run actually found, never re-spent on
// anything already in sales.db. Ahrefs has no multi-domain batch endpoint, so this is
// N paced calls (sales_ahrefs_bulk_rank()'s own rate-limit delay), not one.
if ($domainRankEnabled && $newDomainsThisRun) {
    $ahrefs = infra_kw_provider('ahrefs');
    if (empty($ahrefs['api_key'])) {
        fwrite(STDERR, "Domain rank requested but Ahrefs is not configured — skipping, leads are still saved\n");
    }
    if (!empty($ahrefs['api_key'])) {
        $rankTotal = count(array_unique(array_filter($newDomainsThisRun)));
        $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors, [
            'phase' => 'looking_up_rank', 'rank_checked' => 0, 'rank_total' => $rankTotal,
        ]);
        $result = sales_ahrefs_bulk_rank($ahrefs, $newDomainsThisRun, function ($done, $total) use (
            $writeStatus, $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors
        ) {
            $writeStatus('running', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors, [
                'phase' => 'looking_up_rank', 'rank_checked' => $done, 'rank_total' => $total,
            ]);
        });
        $costAhrefsUnits += $result['units_total'];
        sales_log_cost($runId, 'ahrefs', 'domain_rank', (float) $result['units_total'], 'units');
        if ($result['ranks']) {
            $upd = sales_db()->prepare('UPDATE sales_prospects SET domain_rank = :rank, domain_rank_checked_at = :checked WHERE domain = :domain');
            $checkedAt = gmdate('c');
            foreach ($result['ranks'] as $domain => $rank) {
                $upd->execute([':rank' => $rank, ':checked' => $checkedAt, ':domain' => $domain]);
            }
        }
    }
}

$failed = $errors > 0 && $foundNew === 0 && $skippedKnown === 0;
$writeStatus($failed ? 'failed' : 'done', $citiesDone, $citiesTotal, $foundNew, $skippedKnown, $errors);
// Pure input, not a record worth keeping like the status JSON is — removed once this
// run is done so these don't quietly accumulate (a full-state sweep's city list can be
// a few hundred KB each).
if ($citiesFile !== '') @unlink($citiesFile);
exit($failed ? 1 : 0);
