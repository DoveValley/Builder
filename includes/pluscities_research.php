<?php
/**
 * includes/pluscities_research.php — the research module from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 3: two distinct input types, fact
 * cards (cited, per claim) and datasets (flat provider values, no citation).
 *
 * Callers must require_once admin/infra/lib/pluscities_db.php and
 * admin/infra/lib/http.php first (self-contained libs, not loaded via
 * includes/functions.php — same convention as admin/infra/lib/keywords.php).
 */

// ── Datasets — flat, cached, no citation (the provider IS the source) ──────

/**
 * Read-through cache against the `datasets` table. Phase 1 wires exactly one
 * provider, census_acs, reusing the EXISTING Census fetch/cache in
 * admin/infra/lib/census.php rather than re-implementing the API call — that
 * data is already backfilled for ~43,900 cities (infra_census_lookup()), so
 * this just copies it into the new shape instead of re-fetching.
 */
function pluscities_dataset_get(string $city_id, string $provider, bool $force = false): ?array
{
    $db = pluscities_db();
    if (!$force) {
        $st = $db->prepare('SELECT * FROM datasets WHERE city_id = ? AND provider = ?');
        $st->execute([$city_id, $provider]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return ['city_id' => $row['city_id'], 'provider' => $row['provider'],
                'fetched_at' => $row['fetched_at'], 'values' => json_decode($row['values_json'], true) ?: []];
        }
    }
    // $force bypasses the cache-hit path above and re-fetches — needed when
    // a provider's own source gains a new field after a city was already
    // cached (confirmed live: adding avg_temp_monthly to an existing niche
    // folder left already-cached cities without it, since chart_fetch_
    // decls() only returns what the niche folder declared AT FETCH TIME).
    // The INSERT below's ON CONFLICT already overwrites the row either way.

    $values = null;
    if ($provider === 'census_acs') {
        if (!function_exists('infra_census_lookup')) return null; // caller forgot to require census.php
        $c = infra_census_lookup($city_id);
        if ($c === null) return null;
        $values = [
            'income_median'     => $c['income_median'],
            'home_value_median' => $c['home_value_median'],
            'year_built_median' => $c['year_built_median'],
            'homeownership_pct' => $c['homeownership_pct'],
        ];
    } elseif (str_starts_with($provider, 'noaa_climate:')) {
        // Keyed per OLD-SYSTEM NICHE SLUG, not a bare 'noaa_climate' — two
        // different niches picking different charts for the same city must
        // not share or overwrite one cached row (see includes/pluscities_
        // climate_chart.php's own docblock). chart_fetch_decls() (the old
        // system's own function, called via the shell bridge) returns every
        // chart a niche declares in one call, so this single cached row
        // already holds fields for every future chart that niche might add.
        if (!function_exists('pluscities_climate_chart_shell_fetch')) return null; // caller forgot to require pluscities_climate_chart.php
        if (!function_exists('infra_city_get')) return null; // caller forgot to require cities.php
        $oldNicheSlug = substr($provider, strlen('noaa_climate:'));
        $city = infra_city_get($city_id);
        if (!$city) return null;
        $result = pluscities_climate_chart_shell_fetch($city, $oldNicheSlug);
        if ($result === null || empty($result['updates'])) return null;
        $values = $result['updates'];
    } elseif ($provider === 'zip_codes') {
        // Deterministic, not AI-researched — includes/pluscities_writer.php's
        // 'neighborhoods' block treats these as precise strings that must
        // render verbatim, same trust tier it already gives a phone number.
        // A government-sourced reverse lookup (admin/infra/lib/zippopotam.php)
        // gives that guarantee for free; a SERP+AI claim never could.
        if (!function_exists('infra_zippopotam_zips_for_city')) return null; // caller forgot to require zippopotam.php
        if (!function_exists('infra_city_get')) return null; // caller forgot to require cities.php
        $city = infra_city_get($city_id);
        if (!$city) return null;
        $zips = infra_zippopotam_zips_for_city((string) $city['city'], (string) $city['ss']);
        if ($zips === null) return null;
        $values = ['zip_codes' => $zips];
    } elseif ($provider === 'soil_sda') {
        // includes/pluscities_soil_snapshot.php — real USDA Soil Data Access
        // lookup (admin/infra/lib/soil_data.php), one point per city. Unlike
        // census_acs/noaa_climate above, this is the ONLY place that calls
        // soil_data_shrink_swell_snapshot() — no separate per-feature fetch
        // function needed, the generic dataset cache IS the whole cache layer
        // for this provider (no image to rasterize, just a few real numbers).
        if (!function_exists('soil_data_shrink_swell_snapshot')) return null; // caller forgot to require soil_data.php
        if (!function_exists('infra_city_get')) return null; // caller forgot to require cities.php
        $city = infra_city_get($city_id);
        if (!$city) return null;
        $r = soil_data_shrink_swell_snapshot((float) $city['lat'], (float) $city['lng']);
        if (!$r['ok']) return null;
        $values = [
            'mukey' => $r['mukey'], 'soil_name' => $r['soil_name'], 'clay_pct' => $r['clay_pct'],
            'lep' => $r['lep'], 'risk' => $r['risk'],
        ];
    }
    if ($values === null) return null; // unknown provider or no data available yet

    $fetchedAt = gmdate('c');
    $db->prepare('INSERT INTO datasets (city_id, provider, fetched_at, values_json) VALUES (?, ?, ?, ?)
        ON CONFLICT(city_id, provider) DO UPDATE SET fetched_at = excluded.fetched_at, values_json = excluded.values_json')
       ->execute([$city_id, $provider, $fetchedAt, json_encode($values)]);
    return ['city_id' => $city_id, 'provider' => $provider, 'fetched_at' => $fetchedAt, 'values' => $values];
}

// ── Fact cards — one claim, one real citation, shared across clients ───────

/** Expiry windows per topic, spec Section 3. */
const PLUSCITIES_TOPIC_EXPIRY_MONTHS = [
    'neighborhoods' => 24, 'permits' => 6, 'utilities' => 12, 'hoa' => 12,
    'hazards' => 12, 'seasons' => 24, 'civic' => 24,
    'climate_data' => 60, // official climate normals (1991-2020 period) barely move year to year
    'authority' => 12, 'problems' => 24, 'cost-drivers' => 12, 'options' => 24,
    'maintenance' => 24, 'urgent-steps' => 24, 'niche-table' => 12,
];

/**
 * Per-topic search query template + claim hint — the knowledge that used to
 * live only in an admin's head when filling out the old 4-field manual
 * research form (city/topic/source URL/claim hint) by hand. Restored
 * 2026-11-30 from the 2026-11-29 auto-research feature (commit 1602bc8f)
 * after it was fully reverted the same day (c0802bb7) for a different
 * reason — see pluscities_research_city_all_topics()'s own doc comment.
 * {city}/{state} are substituted from the real cities table at call time.
 */
function pluscities_research_catalog(): array
{
    // Quoted city name, no `site:` operator — confirmed live 2026-11-29 that
    // `site:*.gov` is not valid Google syntax (Google's `site:` only matches
    // an exact domain, not a TLD wildcard) and measurably hurt relevance,
    // surfacing unrelated same-state cities' .gov pages over the real city's
    // own site. A quoted exact-phrase city name ranks the real city's own
    // page far more reliably; infra_serp_official_domain_score() handles
    // preferring official-looking domains among what comes back.
    return [
        'permits' => [
            'query_template' => '"{city}, {state}" building permit requirements',
            'claim_hint' => 'What permits or inspections are required for home repair/construction work in this city?',
        ],
        'hoa' => [
            'query_template' => '"{city}, {state}" homeowners association rules',
            'claim_hint' => 'How common are HOAs in this city, and what do they typically require of homeowners?',
        ],
        'seasons' => [
            'query_template' => '"{city}, {state}" seasonal weather patterns',
            'claim_hint' => 'What seasonal weather patterns affect homes in this city throughout the year?',
        ],
        'hazards' => [
            'query_template' => '"{city}, {state}" natural hazards flood wildfire risk',
            'claim_hint' => 'What natural hazards (flooding, wildfire, severe storms, etc.) affect this city?',
        ],
        'neighborhoods' => [
            'query_template' => '"{city}, {state}" neighborhoods list',
            'claim_hint' => 'What are the named neighborhoods or districts within this city?',
        ],
        'utilities' => [
            'query_template' => '"{city}, {state}" water electric utility provider',
            'claim_hint' => 'Who provides water, electric, or other utilities in this city?',
        ],
    ];
}

/**
 * Checks for an active card first (shared across every client — spec's
 * "research once, reuse everywhere"); only calls out for new research if
 * missing/stale/flagged/rejected. Never runs speculatively.
 */
function pluscities_fact_card_get_active(string $scope, string $scope_key, string $topic): array
{
    $st = pluscities_db()->prepare(
        'SELECT * FROM fact_cards WHERE scope = ? AND scope_key = ? AND topic = ? AND status = "active"'
    );
    $st->execute([$scope, $scope_key, $topic]);
    return array_map('pluscities_fact_card_row_decode', $st->fetchAll(PDO::FETCH_ASSOC));
}

function pluscities_fact_card_row_decode(array $row): array
{
    $row['value'] = json_decode($row['value_json'] ?? '', true);
    unset($row['value_json']);
    return $row;
}

/**
 * Fact cards that are superseded or past their own expires_at, together with
 * which currently-LIVE pages (if any) cite them. A stale/expired citation
 * sitting in a draft is low-urgency — the validator already blocks that
 * draft from publishing. The same citation already published, and possibly
 * already indexed by Google, is the real risk this exists to surface —
 * nothing anywhere else lists this fleet-wide (found 2026-12-28 while
 * tracing a "superseded" fact that only ever showed up buried in one page's
 * own validation_json).
 *
 * Scoped to the calling actor's own accessible clients, same as the rest of
 * the Pages screen — this is a "what's yours to fix" list, not a fleet-wide
 * inventory.
 *
 * @return array<int, array{fact_id:string,scope:string,scope_key:string,
 *   topic:string,reason:string,live_pages:array<int,array{page_id:string,client_id:string}>}>
 */
function pluscities_fact_cards_at_risk(): array
{
    $db = pluscities_db();
    $today = gmdate('Y-m-d');
    $st = $db->prepare(
        'SELECT id, scope, scope_key, topic, status, expires_at FROM fact_cards
         WHERE status != "active" OR (expires_at IS NOT NULL AND expires_at != "" AND expires_at < ?)'
    );
    $st->execute([$today]);
    $atRisk = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$atRisk) return [];

    $accessible = [];
    foreach (pluscities_client_ids_for_current_actor() as $cid => $c) {
        if (pluscities_actor_can_access_client($cid)) $accessible[$cid] = true;
    }

    $pageStmt = $db->prepare(
        'SELECT p.page_id, p.client_id FROM blocks b JOIN pages p ON p.page_id = b.page_id
         WHERE p.status = "live" AND b.fact_ids LIKE ?'
    );

    $out = [];
    foreach ($atRisk as $fc) {
        $pageStmt->execute(['%"' . $fc['id'] . '"%']);
        $livePages = [];
        foreach ($pageStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (isset($accessible[$p['client_id']])) $livePages[] = $p;
        }
        if (!$livePages) continue; // not this actor's concern right now — no live page of theirs cites it

        $out[] = [
            'fact_id' => $fc['id'],
            'scope' => $fc['scope'],
            'scope_key' => $fc['scope_key'],
            'topic' => $fc['topic'],
            'reason' => $fc['status'] !== 'active' ? ('Marked "' . $fc['status'] . '"') : ('Expired ' . $fc['expires_at']),
            'live_pages' => $livePages,
        ];
    }
    return $out;
}

/**
 * Extracts plain text from a fetched PDF via `pdftotext` (poppler-utils) —
 * shelling out to an available system tool, same spirit as the fleet's own
 * NOAA python3 subprocess bridge, rather than pulling in a PHP PDF library
 * for one conversion. @return array{0:?string,1:string} [text, source title]
 */
function pluscities_extract_pdf_text(string $pdfBytes, string $sourceUrl): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'pcpdf_');
    file_put_contents($tmp, $pdfBytes);
    $text = shell_exec('pdftotext -layout ' . escapeshellarg($tmp) . ' - 2>/dev/null');
    // PDF metadata title, if set — falls back to the URL's filename otherwise,
    // since PDFs often lack a meaningful <title>-equivalent.
    $infoRaw = shell_exec('pdfinfo ' . escapeshellarg($tmp) . ' 2>/dev/null');
    unlink($tmp);

    $title = basename(parse_url($sourceUrl, PHP_URL_PATH) ?: $sourceUrl);
    if ($infoRaw && preg_match('/^Title:\s*(.+)$/m', $infoRaw, $m) && trim($m[1]) !== '') {
        $title = trim($m[1]);
    }
    if (!is_string($text) || trim($text) === '') return [null, $title];
    return [trim(preg_replace('/\s+/', ' ', $text)), $title];
}

/**
 * Fetches one candidate source page and reduces it to plain, bounded text —
 * the one real HTTP-fetch-and-extract step every research path needs
 * (originally only pluscities_research_run()'s own inline logic; factored
 * out 2026-12-23 so pluscities_research_city_landmarks() below could reuse
 * it instead of a second copy). Never returns anything from the model's own
 * knowledge — this is purely "what's actually on the page," the one thing
 * every caller grounds its AI extraction step in.
 *
 * @return array{ok:bool,text:?string,title:string,msg:string}
 */
function pluscities_fetch_page_text(string $sourceUrl): array
{
    // infra_http() is built for JSON APIs and doesn't follow redirects — real
    // city/county sites redirect their own pages often enough that one hop
    // needs handling here rather than growing that shared, generic client for
    // this one caller's need. A real User-Agent is also required — confirmed
    // in testing that energy.gov (and likely other government CDN-fronted
    // sites) returns a flat 403 to a request with no UA at all.
    $uaHeader = ['User-Agent: Mozilla/5.0 (compatible; PlusCitiesResearchBot/1.0)'];
    $fetch = infra_http('GET', $sourceUrl, ['timeout' => 20, 'capture_headers' => true, 'headers' => $uaHeader]);
    if (in_array($fetch['code'], [301, 302, 303, 307, 308], true) && !empty($fetch['headers']['location'])) {
        $redirectUrl = $fetch['headers']['location'];
        if (!preg_match('#^https?://#i', $redirectUrl)) {
            $parts = parse_url($sourceUrl);
            $redirectUrl = $parts['scheme'] . '://' . $parts['host'] . '/' . ltrim($redirectUrl, '/');
        }
        $fetch = infra_http('GET', $redirectUrl, ['timeout' => 20, 'headers' => $uaHeader]);
    }
    if ($fetch['code'] !== 200 || $fetch['raw'] === '') {
        return ['ok' => false, 'text' => null, 'title' => '', 'msg' => 'Could not fetch ' . $sourceUrl . ' (HTTP ' . $fetch['code'] . ')'];
    }

    // Official city/county sources publish exactly this kind of informational
    // content (planning flyers, zoning/hazard documents) as PDFs at least as
    // often as HTML — detected by magic bytes, not just Content-Type, since
    // municipal servers don't always set that header correctly.
    if (str_starts_with($fetch['raw'], '%PDF')) {
        [$text, $sourceTitle] = pluscities_extract_pdf_text($fetch['raw'], $sourceUrl);
        if ($text === null) return ['ok' => false, 'text' => null, 'title' => $sourceTitle, 'msg' => 'Could not extract text from PDF at ' . $sourceUrl];
    } else {
        // Strip tags/scripts to plain text — the model is grounded in this
        // text only, per the writer/research contract's "nothing from the
        // model's own knowledge" rule.
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $fetch['raw']);
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($text)));
        $titleMatch = null;
        preg_match('/<title[^>]*>(.*?)<\/title>/is', $fetch['raw'], $titleMatch);
        $sourceTitle = $titleMatch ? trim(html_entity_decode($titleMatch[1])) : $sourceUrl;
    }
    $text = mb_substr($text, 0, 60000); // keep the prompt bounded — real municipal pages/documents run long
    return ['ok' => true, 'text' => $text, 'title' => $sourceTitle, 'msg' => ''];
}

/**
 * Researches ONE fact card from a real, already-fetched source page — never
 * from the model's own knowledge. $sourceUrl is the candidate page to fetch;
 * Phase 1 passes one known-good URL per topic by hand (finding the right
 * official source automatically is a real but separate Phase 2 capability —
 * see spec Section 3's source-priority rule, which this still enforces, it
 * just doesn't yet choose the URL on its own).
 *
 * $deferWrite=true skips the INSERT and returns the computed card instead —
 * added 2026-12-26 for pluscities_research_city_cli.php's parallel workers,
 * same "compute here, write once in the parent" split that already fixed
 * block regeneration's SQLite write collisions (see pluscities_regenerate_
 * block_cli.php's own doc comment for the full history). The slow part
 * here (page fetch + AI extraction) is exactly what parallelizing helps;
 * the actual INSERT is one line and stays serial, applied by
 * pluscities_apply_pending_fact_card() in the parent process.
 *
 * @return array{ok:bool,msg:string,card:?array}
 */
function pluscities_research_run(string $scope, string $scope_key, string $topic, string $sourceUrl, string $claimHint, bool $deferWrite = false): array
{
    $page = pluscities_fetch_page_text($sourceUrl);
    if (!$page['ok']) return ['ok' => false, 'msg' => $page['msg'], 'card' => null];
    $text = $page['text'];
    $sourceTitle = $page['title'];

    $prompt = "You are extracting ONE factual claim from the page text below, for the topic \"$topic\" "
        . "about \"$scope_key\". What we're looking for: $claimHint\n\n"
        . "Rules: use ONLY what's actually in the page text — never add anything from your own general "
        . "knowledge. If the page text doesn't actually support a clear claim about this, say so.\n\n"
        . "Relevance rule — this is the part that's easy to get wrong: a real, verbatim, right-city fact "
        . "is NOT enough on its own. The claim must also be a GENERAL, COMMONLY-APPLICABLE answer to what "
        . "we're looking for above, not a narrow specialty case. Municipal permit/rule pages often list "
        . "dozens of sub-categories (e.g. \"permits for pools,\" \"permits for electronic access control "
        . "systems,\" \"permits for signage\") — picking one of those just because it's the first clear "
        . "real claim on the page produces a technically-true but misleading answer when it isn't actually "
        . "representative of the broad topic asked about. If the page only supports a narrow/unusual sub-"
        . "case rather than something broadly true of the general topic, treat this as NOT a clear claim: "
        . "set found to false, so a different source can be tried instead of citing a misleading narrow "
        . "match.\n\n"
        . "Reply as JSON only: {\"found\": true|false, \"claim\": \"one plain sentence\", "
        . "\"quote\": \"a verbatim substring from the page text, under 15 words, or empty string\", "
        . "\"value\": {}}\n\nPAGE TEXT:\n" . $text;

    // ANTHROPIC_SMART, not the default fast tier — this is the one judgment
    // call PlusCities' whole grounding model rests on (is this claim real,
    // right-city, AND generally representative rather than a misleading
    // narrow sub-case per the relevance rule above), worth the stronger
    // model same as Site Factory already does for its own research step.
    $res = anthropic_message($prompt, ['max_tokens' => 400, 'model' => ANTHROPIC_SMART]);
    if (!($res['ok'] ?? false)) return ['ok' => false, 'msg' => $res['error'] ?? 'Research call failed.', 'card' => null];

    // Claude wraps JSON in a ```json fence more often than not despite being
    // asked for "JSON only" — strip it rather than fighting the model on it.
    $raw  = trim((string) $res['text']);
    $raw  = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $raw);
    $json = json_decode(trim($raw), true);
    if (!is_array($json) || empty($json['found'])) {
        return ['ok' => false, 'msg' => 'The source page did not support a clear claim for this topic.', 'card' => null];
    }
    // Quote rule, spec Section 3: verbatim (must actually appear in the
    // fetched text, not just be plausible-sounding) AND under 15 words —
    // models readily return both a true substring AND one well over length,
    // so both checks are needed, not just the verbatim one.
    $quote = (string) ($json['quote'] ?? '');
    if ($quote !== '' && (stripos($text, $quote) === false || str_word_count($quote) >= 15)) $quote = '';

    $months    = PLUSCITIES_TOPIC_EXPIRY_MONTHS[$topic] ?? 12;
    $checkedAt = gmdate('Y-m-d');
    $expiresAt = gmdate('Y-m-d', strtotime("+$months months"));
    $id        = 'fc_' . $scope_key . '_' . $topic . '_' . substr(md5($sourceUrl . $checkedAt), 0, 8);

    $card = [
        'id' => $id, 'scope' => $scope, 'scope_key' => $scope_key, 'topic' => $topic,
        'claim' => (string) $json['claim'], 'value' => $json['value'] ?? [],
        'source_url' => $sourceUrl, 'source_title' => $sourceTitle, 'quote' => $quote,
        'checked_at' => $checkedAt, 'expires_at' => $expiresAt, 'status' => 'active',
    ];
    if (!$deferWrite) {
        pluscities_apply_pending_fact_card($card);
    }
    return ['ok' => true, 'msg' => '', 'card' => $card];
}

/** The actual write pluscities_research_run() above does inline when not
 *  deferred — pulled into its own function so a parallel worker's parent
 *  process can call exactly this, once per result, after every worker has
 *  finished computing. $deactivateIds (old cards this new one supersedes)
 *  applied in the SAME call so the two writes for one topic never interleave
 *  with another worker's. */
function pluscities_apply_pending_fact_card(array $card, array $deactivateIds = []): void
{
    pluscities_db()->prepare(
        'INSERT INTO fact_cards (id, scope, scope_key, topic, claim, value_json, source_url, source_title,
                                   quote, checked_at, expires_at, status)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $card['id'], $card['scope'], $card['scope_key'], $card['topic'], $card['claim'],
        json_encode($card['value']), $card['source_url'], $card['source_title'], $card['quote'],
        $card['checked_at'], $card['expires_at'], $card['status'],
    ]);
    foreach ($deactivateIds as $oldId) {
        pluscities_fact_card_deactivate($oldId, 'superseded');
    }
}

/** Marks a card inactive — expiry, Platform Owner rejection, or an agency
 *  flag all funnel through here, per spec Section 3's "one mechanism, three
 *  reasons" rule. $reason is stored as the new status for human review. */
function pluscities_fact_card_deactivate(string $card_id, string $reason): void
{
    pluscities_db()->prepare('UPDATE fact_cards SET status = ? WHERE id = ?')->execute([$reason, $card_id]);
}

/**
 * Researches ONE topic for ONE city with no manual input beyond city_id/
 * topic — auto-discovers a real official source via SERP (admin/infra/lib/
 * serp.php's infra_serp_find_sources(), restored 2026-11-30 alongside this
 * function) and uses the catalog's pre-written claim hint, trying candidates
 * in ranked order until one actually supports a clear claim. Writes straight
 * to 'active' (today's pluscities_research_run() default) — no 'pending'
 * status or approval-confirmation step, unlike the 2026-11-29 version this
 * was restored from, since that whole mechanism was reverted together with
 * the automatic build-time trigger and isn't needed for an explicit,
 * synchronous admin action.
 *
 * Deliberately only ever called from an explicit "Research" admin action
 * (admin/pluscities_research_save.php) — NEVER from page creation or any
 * build path. That distinction is the entire reason this is safe to restore:
 * the 2026-11-29 revert was about tying page-build speed to live search
 * reliability (~85 sec/page), not about this search/ranking logic being
 * wrong. An explicit click-and-wait action has no such constraint.
 *
 * $force re-runs even when an active card already exists for this city/
 * topic — on success, the OLD card(s) are deactivated with reason
 * 'superseded' so there's never more than one active card per city+topic at
 * once. Without $force, an existing active card is returned as-is with no
 * new search/fetch/AI call spent.
 *
 * @return array{ok:bool,msg:string,card:?array}
 */
/**
 * Niche-wide equivalent of pluscities_research_city_topic() below — same
 * pipeline (SERP find-source, fetch, Sonnet claim extraction via the same
 * pluscities_research_run(), which already took scope as a parameter and
 * needed no change), just scope='niche' instead of 'city', and no
 * {city}/{state} substitution since this guidance (EPA/FTC/FDA/CDC-type
 * national authority) genuinely doesn't vary by city — the same reasoning
 * pluscities_expert_guidance_fact_cards()'s own doc comment already gives
 * for why this is a niche fact, not a per-city one.
 *
 * Generic across every niche, not septic-specific: the query/claim-hint
 * come from the niche blueprint's OWN 'cited_expert_guidance_topic_catalog'
 * (parallel to pluscities_research_catalog() above, just defined per-niche
 * instead of globally — each niche's real authoritative source differs by
 * subject matter, so a single global catalog wouldn't fit). Before this,
 * cited_expert_guidance could only ever cite something real via a one-time
 * hand-written SQL insert (septic-services' 4 EPA facts, commit 06dec772) —
 * every other niche (7 of 8) had the block in its pool with zero mechanism
 * to ever populate it.
 *
 * @return array{ok:bool,msg:string,card:?array}
 */
function pluscities_research_niche_topic(string $niche_id, string $topic, bool $force = false): array
{
    $niche = pluscities_niche_resolved($niche_id) ?: [];
    $entry = $niche['niche_research_topic_catalog'][$topic] ?? null;
    if ($entry === null) {
        return ['ok' => false, 'msg' => "No query/claim hint configured for topic \"$topic\" in this niche's niche_research_topic_catalog.", 'card' => null];
    }

    $existing = pluscities_fact_card_get_active('niche', $niche_id, $topic);
    if ($existing && !$force) {
        return ['ok' => true, 'msg' => 'Already researched — use force re-research to redo it.', 'card' => $existing[0]];
    }
    if (!function_exists('infra_kw_has_creds') || !infra_kw_has_creds('dataforseo')) {
        return ['ok' => false, 'msg' => 'DataForSEO isn\'t configured — can\'t search for a source.', 'card' => null];
    }

    $creds = infra_kw_provider('dataforseo');
    // No city to anchor relevance against — infra_serp_find_sources()'s
    // domain-score filter still passes real authority sources through on
    // the .gov/.us checks alone (score > 0 with no city-token match), same
    // as every EPA/FTC/FDA/CDC source this function is actually meant to find.
    $candidates = infra_serp_find_sources($creds, $entry['query'], '', 5);
    if (!$candidates) return ['ok' => false, 'msg' => 'No official-looking source found for this topic.', 'card' => null];

    $lastMsg = 'No candidate source actually supported a clear claim.';
    foreach ($candidates as $candidate) {
        $resolved = infra_serp_resolve_redirect($candidate['url']);
        if ($resolved['url'] === null) { $lastMsg = $resolved['reason'] ?? $lastMsg; continue; }
        $res = pluscities_research_run('niche', $niche_id, $topic, $resolved['url'], $entry['claim_hint']);
        if ($res['ok']) {
            foreach ($existing as $old) pluscities_fact_card_deactivate($old['id'], 'superseded');
            return $res;
        }
        $lastMsg = $res['msg'];
    }
    return ['ok' => false, 'msg' => $lastMsg, 'card' => null];
}

/**
 * Every cited_expert_guidance_topic_catalog topic configured for one niche —
 * same "grab it all" shape as pluscities_research_city_all_topics(), just at
 * niche scope. Used by the research CLI once per job (niche-wide, not once
 * per city) since these facts don't vary by city.
 *
 * @return array<string, array{ok:bool,msg:string,skipped:bool}> keyed by topic
 */
function pluscities_research_niche_all_topics(string $niche_id, bool $force = false): array
{
    $niche = pluscities_niche_resolved($niche_id) ?: [];
    $results = [];
    foreach (array_keys($niche['niche_research_topic_catalog'] ?? []) as $topic) {
        if (!$force && pluscities_fact_card_get_active('niche', $niche_id, $topic)) {
            $results[$topic] = ['ok' => true, 'msg' => 'Already researched.', 'skipped' => true];
            continue;
        }
        $r = pluscities_research_niche_topic($niche_id, $topic, $force);
        $results[$topic] = ['ok' => $r['ok'], 'msg' => $r['msg'], 'skipped' => false];
    }
    return $results;
}

function pluscities_research_city_topic(string $city_id, string $topic, bool $force = false, bool $deferWrite = false): array
{
    $catalog = pluscities_research_catalog();
    $entry = $catalog[$topic] ?? null;
    if ($entry === null) return ['ok' => false, 'msg' => "Unknown topic \"$topic\".", 'card' => null];

    $existing = pluscities_fact_card_get_active('city', $city_id, $topic);
    if ($existing && !$force) {
        return ['ok' => true, 'msg' => 'Already researched — use force re-research to redo it.', 'card' => $existing[0]];
    }
    if (!function_exists('infra_kw_has_creds') || !infra_kw_has_creds('dataforseo')) {
        return ['ok' => false, 'msg' => 'DataForSEO isn\'t configured — can\'t search for a source.', 'card' => null];
    }

    $cityRow = function_exists('infra_city_get') ? infra_city_get($city_id) : null;
    $cityName = $cityRow['city'] ?? $city_id;
    $stateAbbr = $cityRow['ss'] ?? '';
    $query = strtr($entry['query_template'], ['{city}' => $cityName, '{state}' => $stateAbbr]);

    $creds = infra_kw_provider('dataforseo');
    $candidates = infra_serp_find_sources($creds, $query, $cityName, 5);
    if (!$candidates) return ['ok' => false, 'msg' => 'No official-looking source found for this topic/city.', 'card' => null];

    // Confirmed live 2026-11-29: without an explicit city check, the writer
    // prompt can be satisfied by a real, well-written page about the WRONG
    // city (e.g. a nearby same-state city's own permit guidelines) and never
    // notice. Naming the real city/state directly in the hint turns "does
    // this page support a claim" into "does this page support a claim about
    // THIS city" — same existing refusal path (pluscities_research_run()'s
    // "found: false" handling), just given something concrete to check.
    $placeCheckedHint = $entry['claim_hint'] . " This must specifically be about $cityName"
        . ($stateAbbr !== '' ? ", $stateAbbr" : '') . " — if the page is actually about a different city or "
        . "county, treat it as not supporting a claim here.";

    $lastMsg = 'No candidate source actually supported a clear claim.';
    foreach ($candidates as $candidate) {
        $resolved = infra_serp_resolve_redirect($candidate['url']);
        if ($resolved['url'] === null) { $lastMsg = $resolved['reason'] ?? $lastMsg; continue; }
        $res = pluscities_research_run('city', $city_id, $topic, $resolved['url'], $placeCheckedHint, $deferWrite);
        if ($res['ok']) {
            if ($deferWrite) {
                $res['deactivate_ids'] = array_column($existing, 'id');
            } else {
                foreach ($existing as $old) pluscities_fact_card_deactivate($old['id'], 'superseded');
            }
            return $res;
        }
        $lastMsg = $res['msg'];
    }
    return ['ok' => false, 'msg' => $lastMsg, 'card' => null];
}

/**
 * Real named neighborhoods + notable landmarks for one city — SERP+AI
 * extraction, same pipeline discipline as pluscities_research_city_topic()
 * above, just returning a flat list instead of one cited claim+quote (a
 * city's real neighborhoods/landmarks are naturally a SET, not a single
 * sentence). Stored as a 'landmarks' dataset row (pluscities_dataset_get()
 * only ever READS this provider, never fetches it — same cache-read
 * contract as the dataset table's other rows; this function is the only
 * writer), kept deliberately separate from the 'zip_codes' provider (pure
 * government data, no AI, no SERP — see admin/infra/lib/zippopotam.php) so a
 * bad extraction here can never touch a ZIP list that's never wrong.
 *
 * includes/pluscities_writer.php's pluscities_local_area_client_facts()
 * merges this with zip_codes at read time — the 'neighborhoods' editable
 * block was previously only ever populated by a one-time manual seed (12
 * Septic cities, commit 9d4bdabd) with no way to extend it to any other
 * city; this is that missing repeatable path.
 *
 * Deliberately only ever called from an explicit admin "Research" action —
 * never from page creation or any build path, same discipline as
 * pluscities_research_city_topic().
 *
 * @return array{ok:bool,msg:string,values:?array}
 */
function pluscities_research_city_landmarks(string $city_id, bool $force = false): array
{
    if (!$force) {
        $existing = pluscities_dataset_get($city_id, 'landmarks');
        if ($existing) return ['ok' => true, 'msg' => 'Already researched — use force re-research to redo it.', 'values' => $existing['values']];
    }
    if (!function_exists('infra_kw_has_creds') || !infra_kw_has_creds('dataforseo')) {
        return ['ok' => false, 'msg' => 'DataForSEO isn\'t configured — can\'t search for a source.', 'values' => null];
    }

    $cityRow = function_exists('infra_city_get') ? infra_city_get($city_id) : null;
    $cityName = $cityRow['city'] ?? $city_id;
    $stateAbbr = $cityRow['ss'] ?? '';
    $query = '"' . $cityName . ', ' . $stateAbbr . '" neighborhoods landmarks';

    $creds = infra_kw_provider('dataforseo');
    $candidates = infra_serp_find_sources($creds, $query, $cityName, 5);
    if (!$candidates) return ['ok' => false, 'msg' => 'No official-looking source found for neighborhoods/landmarks.', 'values' => null];

    $lastMsg = 'No candidate source actually supported a real list.';
    foreach ($candidates as $candidate) {
        $resolved = infra_serp_resolve_redirect($candidate['url']);
        if ($resolved['url'] === null) { $lastMsg = $resolved['reason'] ?? $lastMsg; continue; }

        $page = pluscities_fetch_page_text($resolved['url']);
        if (!$page['ok']) { $lastMsg = $page['msg']; continue; }

        $prompt = "Extract real named neighborhoods/districts AND real notable landmarks (parks, downtown "
            . "squares, well-known buildings, historic districts — NOT businesses) for \"$cityName, "
            . "$stateAbbr\" from the page text below. Use ONLY names that actually appear in the page text — "
            . "never add anything from your own general knowledge, and never include a name for a different "
            . "city or county. If the page doesn't actually name any real neighborhoods or landmarks for this "
            . "specific city, say so.\n\n"
            . "Reply as JSON only: {\"found\": true|false, \"neighborhoods\": [\"...\"], \"landmarks\": [\"...\"]}"
            . "\n\nPAGE TEXT:\n" . $page['text'];

        $res = anthropic_message($prompt, ['max_tokens' => 400, 'model' => ANTHROPIC_SMART]);
        if (!($res['ok'] ?? false)) { $lastMsg = $res['error'] ?? 'Research call failed.'; continue; }

        $raw  = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $res['text']));
        $json = json_decode(trim($raw), true);
        if (!is_array($json) || empty($json['found'])) {
            $lastMsg = 'The source page did not name real neighborhoods or landmarks for this city.';
            continue;
        }
        $neighborhoods = array_values(array_filter(array_map('trim', (array) ($json['neighborhoods'] ?? []))));
        $landmarks     = array_values(array_filter(array_map('trim', (array) ($json['landmarks'] ?? []))));
        if (!$neighborhoods && !$landmarks) { $lastMsg = 'The source page named nothing usable.'; continue; }

        $values = ['neighborhoods' => $neighborhoods, 'landmarks' => $landmarks,
            'source_url' => $resolved['url'], 'source_title' => $page['title']];
        pluscities_db()->prepare('INSERT INTO datasets (city_id, provider, fetched_at, values_json) VALUES (?, ?, ?, ?)
            ON CONFLICT(city_id, provider) DO UPDATE SET fetched_at = excluded.fetched_at, values_json = excluded.values_json')
           ->execute([$city_id, 'landmarks', gmdate('c'), json_encode($values)]);
        return ['ok' => true, 'msg' => '', 'values' => $values];
    }
    return ['ok' => false, 'msg' => $lastMsg, 'values' => null];
}

/**
 * The "grab it all" entry point — every catalog topic for one city. Without
 * $force, a topic that already has an active fact card is skipped outright
 * (research is "once, reuse everywhere," not "redo every time someone clicks
 * the button") — spends nothing on it. With $force, every topic re-runs
 * regardless, superseding whatever was already active (see
 * pluscities_research_city_topic()'s own $force doc comment). Several real
 * SERP+fetch+AI calls in sequence, so this genuinely takes tens of seconds
 * per city — acceptable for an explicit action with its own progress
 * feedback, which is exactly why this is never called from a build path.
 *
 * $deferWrite=true skips the fact_cards write for each of the 6 catalog
 * topics (used by pluscities_research_city_cli.php's parallel workers — see
 * pluscities_research_run()'s own doc comment for why), returning
 * 'pending_card'/'deactivate_ids' instead of writing directly. zip_codes/
 * landmarks write directly either way: zip_codes is a single upsert to a
 * different table with no AI cost at all, and landmarks' one upsert per city
 * is low enough collision risk on its own not to need the same treatment as
 * 6 topics' worth of fact_cards inserts.
 *
 * @return array<string, array{ok:bool,msg:string,skipped:bool}> keyed by topic
 */
function pluscities_research_city_all_topics(string $city_id, bool $force = false, bool $deferWrite = false): array
{
    $results = [];
    foreach (array_keys(pluscities_research_catalog()) as $topic) {
        if (!$force && pluscities_fact_card_get_active('city', $city_id, $topic)) {
            $results[$topic] = ['ok' => true, 'msg' => 'Already researched.', 'skipped' => true];
            continue;
        }
        $r = pluscities_research_city_topic($city_id, $topic, $force, $deferWrite);
        // A failed attempt previously left no trace anywhere — "never tried"
        // and "tried, genuinely nothing findable" were indistinguishable in
        // the data itself, not just the display. Found live 2026-12-29:
        // the Researched dot's popover reassured "these just don't have a
        // findable source" for topics that, in several real cases, had
        // simply never been attempted at all — one logged event here is
        // what pluscities_city_research_coverage() now checks to tell the
        // two apart, reusing the same events table every other action
        // already logs to, not a new table.
        if (!$r['ok']) {
            pluscities_log_event('system:research', 'research_topic_failed', 'city:' . $city_id, $topic . ': ' . $r['msg']);
        }
        $results[$topic] = $deferWrite
            ? ['ok' => $r['ok'], 'msg' => $r['msg'], 'skipped' => false,
               'pending_card' => $r['card'] ?? null, 'deactivate_ids' => $r['deactivate_ids'] ?? []]
            : ['ok' => $r['ok'], 'msg' => $r['msg'], 'skipped' => false];
    }

    // zip_codes: deterministic government data, no SERP/AI cost — a single
    // read-through call either hits cache or fetches, same as census_acs/
    // soil_sda already behave everywhere else; $force re-fetches in case the
    // city was renamed/corrected since the last (possibly empty) attempt.
    // landmarks: real SERP+AI cost, so it follows the exact same
    // already-researched/$force skip rule as every catalog topic above.
    $zipCached = !$force && pluscities_dataset_get($city_id, 'zip_codes');
    $zipResult = $zipCached ?: pluscities_dataset_get($city_id, 'zip_codes', $force);
    $results['zip_codes'] = $zipCached
        ? ['ok' => true, 'msg' => 'Already researched.', 'skipped' => true]
        : ['ok' => (bool) $zipResult, 'msg' => $zipResult ? '' : 'No ZIP codes found for this city name.', 'skipped' => false];
    if (!$force && pluscities_dataset_get($city_id, 'landmarks')) {
        $results['landmarks'] = ['ok' => true, 'msg' => 'Already researched.', 'skipped' => true];
    } else {
        $r = pluscities_research_city_landmarks($city_id, $force);
        $results['landmarks'] = ['ok' => $r['ok'], 'msg' => $r['msg'], 'skipped' => false];
    }
    return $results;
}

// ── Background job (same shape as pluscities_bulk_create_pages_launch()) ───

/**
 * Launches a detached "research these cities" job — same background-job
 * mechanism as pluscities_bulk_create_pages_launch() (includes/pluscities_
 * lifecycle.php, page creation): ms_launch_job_now()/ms_with_launch_lock()
 * (includes/multisite/batch.php), reused as-is rather than rebuilt.
 *
 * Research itself is city-scoped, not client-scoped (see this file's own
 * "research once, reuse everywhere" note) — but the job/lock/progress
 * mechanism needs SOME owner to nest its runs dir under and attribute a
 * "Researching in background" banner to, so this attributes the job to
 * whichever client's Pages tab it was launched from, in its own `research/`
 * subfolder — separate from that same client's page-build job dir
 * (`PLUSCITIES_BULK_RUNS_DIR/{client_id}/runs/`), so a research job and a
 * page-build job for the same client never fight over one lock.
 *
 * The actual work (looping cities, calling pluscities_research_city_all_
 * topics() or the manual override, writing structured progress) happens in
 * the detached script, includes/pluscities_research_cli.php.
 *
 * @return array{run_id:string,started:bool,msg:string}
 */
function pluscities_research_launch(
    string $client_id, array $city_ids, string $mode, bool $force, string $actor,
    string $topic = '', string $source_url = '', string $claim_hint = ''
): array {
    require_once __DIR__ . '/multisite/batch.php';

    $dir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/research';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $client_id, $city_ids, $mode, $force, $actor, $topic, $source_url, $claim_hint) {
        // One research job at a time per client — same "is one already
        // running" guard every other detached job in this codebase uses.
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A research job is already running for this client.'];
        }
        $runId = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/pluscities_research_cli.php';
        $args = [
            $client_id,
            '--run-id=' . $runId,
            '--city-ids=' . implode(',', $city_ids),
            '--mode=' . $mode,
            '--actor=' . $actor,
        ];
        if ($force) $args[] = '--force';
        if ($mode === 'manual') {
            $args[] = '--topic=' . $topic;
            $args[] = '--source-url=' . $source_url;
            $args[] = '--claim-hint=' . $claim_hint;
        }
        ms_launch_job_now($dir, '__PC_RESEARCH_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * One research job's current status, liveness-corrected — same contract as
 * pluscities_bulk_job_status() (includes/pluscities_lifecycle.php).
 */
function pluscities_research_job_status(string $client_id, string $run_id): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $run_id)) return null;
    $file = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/research/runs/' . $run_id . '.json';
    return ms_read_run($file);
}

/**
 * The client's own currently-running research job, if any — same shape as
 * pluscities_active_bulk_run(), backs a "Researching cities…" banner on the
 * client's own Overview screen.
 */
function pluscities_active_research_run(string $client_id): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    $runsDir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/research/runs';
    return ms_active_run($runsDir);
}

/**
 * Every currently-active research job across one agency's clients — same
 * shape as pluscities_active_bulk_runs_for_agency(), backs the same banner
 * on Agency Overview.
 *
 * @return array<array{client_id:string,business_name:string,run:array}>
 */
function pluscities_active_research_runs_for_agency(string $agency_id): array
{
    $out = [];
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (!$c || ($c['agency_id'] ?? '') !== $agency_id) continue;
        $run = pluscities_active_research_run($c['client_id']);
        if ($run) {
            $out[] = ['client_id' => $c['client_id'], 'business_name' => $c['identity']['business_name'] ?? $c['client_id'], 'run' => $run];
        }
    }
    return $out;
}

