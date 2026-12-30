<?php
/**
 * includes/sales_crm_render.php — renders ONE real, AI-written page body for
 * a sales PROSPECT (a row from sales_prospects — includes/sales_prospecting.
 * php's sales_db()), using the exact same writer/validator/render functions
 * every real PlusCities client page uses, WITHOUT ever creating a real
 * client, page, or block row.
 *
 * Why this file exists rather than just calling pluscities_create_page(): a
 * prospect is not a client — it has no client_id, no row in the `pages`/
 * `blocks` tables, and no PLUSCITIES_CLIENTS_DIR JSON file, and must never
 * get one (the real client/page system here is audited by exact page count
 * and fleet-wide validator sweeps; a phantom "client" would corrupt both).
 * admin/pluscities_page_styling.php already solved this exact problem for
 * its own "demo page" preview mode — real writer/render functions, called
 * directly against an in-memory ("ephemeral") $client array instead of one
 * loaded from PLUSCITIES_CLIENTS_DIR — this file follows the same pattern,
 * one level further (that screen's demo page uses canned placeholder block
 * content; this generates the real thing).
 *
 * The one thing this file deliberately does NOT reuse directly:
 * admin/pluscities_page_styling.php's own pluscities_page_styling_build_
 * sections() is a plain function, but it sits inside an ADMIN PAGE script —
 * requiring that file executes its auth-gate (header('Location: login.php');
 * exit;) before the function definition is even reached, which would kill
 * whatever process calls this. sales_crm_render_build_sections() below is
 * that function's assembly logic, copied verbatim (same order: hero -> trust
 * bar, FAQ -> CTA band -> safety toolkit, service_area -> city info -> area
 * map, housing/climate/soil visuals) rather than reinvented — it calls the
 * exact same underlying pluscities_render_*() primitives that file does, so
 * the two can never visually drift apart even though they're not literally
 * the same function reference.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/sales_prospecting.php';
require_once __DIR__ . '/../admin/infra/lib/cities.php';

/**
 * Real per-city fact cards for one research topic, researching on the spot
 * (without ever writing the result to the shared fact_cards table) when the
 * topic has never been researched for this city — spec's explicit
 * preference: an honest, fact-grounded block beats a thin one, and a
 * never-built prospect preview is exactly the "cold cache" case that's
 * normal/expected here, not an error.
 *
 * Only ever attempts this for a topic that's actually in pluscities_
 * research_catalog() — topics like 'climate_data' (dataset-sourced, not
 * research-sourced — see pluscities_block_research_topic()'s own doc
 * comment) or a block's own name with no catalog entry at all (e.g.
 * 'common_problems') correctly fail the catalog lookup and fall straight
 * through to "no facts", exactly like pluscities_regenerate_block()'s real
 * dispatch treats them — no hardcoded exemption list needed here, it falls
 * out of the same catalog check the real pipeline already uses.
 *
 * Known, documented gap: pluscities_research_city_topic()/pluscities_
 * research_run() (includes/pluscities_research.php) make a real DataForSEO
 * search + a real ANTHROPIC_SMART call, but — unlike every writer function
 * in pluscities_writer.php — neither one calls pluscities_log_ai_usage() or
 * returns a 'usage' key; there is no cost-capture hook on this path at all
 * today. Modifying those functions to add one is out of scope here (this
 * file only adds a new file, per its own ground rules), and reimplementing
 * the research call a second time just to read its token usage would be
 * exactly the "invent a different approach" this was told not to do. So a
 * real call genuinely happens and its real (uncaptured) cost is disclosed
 * via a clearly-flagged cost_events row — amount 0.0, unit 'untracked' —
 * rather than silently showing $0 as if the call were free, or inventing a
 * plausible-looking dollar figure for it.
 */
function sales_crm_render_facts_for_topic(string $cityId, string $topic, array &$costEvents): array
{
    $existing = pluscities_fact_card_get_active('city', $cityId, $topic);
    if ($existing) return $existing;

    $catalog = pluscities_research_catalog();
    if (!isset($catalog[$topic])) return [];

    $res = pluscities_research_city_topic($cityId, $topic, false, true);
    $costEvents[] = [
        'provider' => 'anthropic+dataforseo',
        'action'   => 'research_topic:' . $topic,
        'amount'   => 0.0,
        'unit'     => 'untracked', // see this function's doc comment — the research pipeline has no cost-capture hook to read a real figure from
    ];
    if (!($res['ok'] ?? false) || !($res['card'] ?? null)) return [];
    return [$res['card']];
}

/**
 * Drains (reads, then deletes) whatever rows pluscities_log_ai_usage() wrote
 * to the real ai_usage table under one throwaway, single-use client_id —
 * every writer function this file calls (pluscities_write_editable_block(),
 * _write_items_block(), _write_faq_block(), _write_automatic_block()) already
 * logs its own real Anthropic token usage there, keyed by whatever client_id
 * sits in $context['client_id'] — there is no way to read that usage back out
 * of the writer functions' own return values (they only return content/
 * fact_ids/ok/msg), so this is the one place real cost data for those calls
 * is actually obtainable without modifying those functions.
 *
 * A real, random, never-reused id (never a real client_id, never written to
 * PLUSCITIES_CLIENTS_DIR) means pluscities_log_ai_usage()'s own cost math
 * runs normally and writes real rows — this function immediately reads them
 * back into $cost_events form and deletes them in the same call, so nothing
 * about this prospect ever persists in the real ai_usage ledger once this
 * function returns.
 */
function sales_crm_render_drain_tmp_usage(string $tmpClientId): array
{
    $events = [];
    try {
        $db = pluscities_db();
        $st = $db->prepare('SELECT action, cost_usd FROM ai_usage WHERE client_id = ? ORDER BY id');
        $st->execute([$tmpClientId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $events[] = ['provider' => 'anthropic', 'action' => (string) $row['action'], 'amount' => (float) $row['cost_usd'], 'unit' => 'usd'];
        }
        $db->prepare('DELETE FROM ai_usage WHERE client_id = ?')->execute([$tmpClientId]);
    } catch (\Throwable $e) {
        error_log('sales_crm_render_drain_tmp_usage failed (non-fatal): ' . $e->getMessage());
    }
    return $events;
}

/**
 * Writes ONE block's content, replicating pluscities_regenerate_block()'s
 * (includes/pluscities_lifecycle.php:1220) real per-block-type dispatch,
 * fact-sourcing, phrase-replacement, and one-retry-on-invented-fact/price/
 * client-fact discipline — just returning a plain block-row array instead of
 * UPDATE-ing a `blocks` table row that doesn't exist here. Returns null when
 * this one block genuinely has nothing honest to say yet (no researched fact
 * and no client fact to write from) — the caller skips it silently, exactly
 * like a real client's page would for the same reason.
 *
 * @return array{block_type:string,content_json:string,fact_ids:string}|null
 */
function sales_crm_render_write_block(string $blockType, array $client, array $niche, array $context, array $clientFacts, string $cityId, string $serviceKey, array &$costEvents): ?array
{
    $asRow = function (array $content, array $factIds = []) use ($blockType): array {
        return ['block_type' => $blockType, 'content_json' => json_encode($content), 'fact_ids' => json_encode($factIds)];
    };
    // Shared retry discipline — identical to pluscities_regenerate_block()'s
    // own inline retry loops for faq/items/editable, pulled out once here
    // since all three follow the exact same shape.
    $applyAndMaybeRetry = function (array $result, callable $rewrite) use ($client, $niche, $blockType, $cityId): array {
        if (!($result['ok'] ?? false)) return $result;
        $result['content'] = pluscities_apply_phrase_replacements($result['content'], $niche);
        if (pluscities_content_needs_retry($result['content'], $result['fact_ids'], $blockType, $client, $niche, $cityId)) {
            $retry = $rewrite();
            if ($retry['ok'] ?? false) {
                $retry['content'] = pluscities_apply_phrase_replacements($retry['content'], $niche);
                $result = $retry;
            }
        }
        return $result;
    };

    $itemsInstructions = [
        'why_choose_us' => 'Write 3-4 short, distinct reasons a customer should choose this business, for a '
            . 'local-service landing page\'s "Why choose us" section. Each reason needs its own short '
            . 'heading (2-5 words) and a 1-2 sentence body.',
        'process' => 'Write 3-5 sequential steps describing what actually happens when this business comes '
            . 'to do the work, in the order they happen (e.g. inspection, then the work itself, then '
            . 'follow-up), for a local-service landing page\'s "Our Process" section. Each step needs its '
            . 'own short heading (2-4 words, e.g. "Initial Inspection") and a 1-2 sentence body.',
        'common_problems' => 'Write 3-4 distinct, common problems or issues this service addresses, for a '
            . 'local-service landing page\'s "Common Problems" section. Each problem needs its own short '
            . 'heading (2-5 words naming the problem) and a 1-2 sentence body describing it.',
        'seasonal_guide' => 'Write exactly 4 items, one for each season (Spring, Summer, Fall, Winter in that '
            . 'order), describing what this service actually looks like in that season for this city, for a '
            . 'local-service landing page\'s "Seasonal Guide" section. Each item\'s heading must be the '
            . 'season name (e.g. "Spring") and the body is a 1-2 sentence description of that season\'s '
            . 'specific risk/need and how this business addresses it.',
        'how_it_works' => 'Write 3-4 short bullet points explaining HOW this service or system actually works '
            . 'mechanically — the underlying process itself (e.g. what physically happens inside the system, '
            . 'not what the business\'s technicians do when they show up — that is a DIFFERENT section on this '
            . 'same page, never repeat it here). Written for a homeowner with no technical background, for a '
            . 'local-service landing page\'s "How It Works" section. Each item needs its own short heading '
            . '(2-5 words) and a 1-2 sentence body. Tie this to the specific city only where it is genuinely '
            . 'relevant (e.g. a real local factor that actually changes how this works here) — never force a '
            . 'city connection that would not naturally belong in a plain explanation of how something works.',
    ];

    // ── Spine: service_area — automatic, no AI call ────────────────────────
    if ($blockType === 'service_area') {
        $page = ['city_id' => $cityId, 'service_key' => $serviceKey];
        $result = pluscities_write_service_area_block($client, $page, $niche);
        return $result['ok'] ? $asRow($result['content']) : null;
    }

    // hero_nearby never applies here — this ephemeral client has no real
    // core_city_id (a prospect has no "core location" of its own), so
    // pluscities_resolve_spine_block_type() would always keep 'hero' as-is;
    // this file just renders 'hero' directly rather than calling that
    // resolver for a single, always-the-same answer.

    // ── FAQ ──────────────────────────────────────────────────────────────
    if ($blockType === 'faq') {
        $facts    = sales_crm_render_facts_for_topic($cityId, 'permits', $costEvents);
        $realData = pluscities_faq_real_data_facts($cityId, (string) ($client['niche_id'] ?? ''));
        $result = $applyAndMaybeRetry(
            pluscities_write_faq_block($facts, $clientFacts, $context, $realData),
            fn() => pluscities_write_faq_block($facts, $clientFacts, $context, $realData)
        );
        return ($result['ok'] ?? false) ? $asRow($result['content'], $result['fact_ids']) : null;
    }

    // ── Items-shaped blocks ──────────────────────────────────────────────
    if (isset($itemsInstructions[$blockType])) {
        $factTopic = pluscities_block_research_topic($blockType) ?? $blockType;
        $facts = sales_crm_render_facts_for_topic($cityId, $factTopic, $costEvents);
        $instruction = $itemsInstructions[$blockType];
        $result = $applyAndMaybeRetry(
            pluscities_write_items_block($instruction, $facts, $clientFacts, $context),
            fn() => pluscities_write_items_block($instruction, $facts, $clientFacts, $context)
        );
        return ($result['ok'] ?? false) ? $asRow($result['content'], $result['fact_ids']) : null;
    }

    // ── Automatic/dataset-templated blocks ───────────────────────────────
    if ($blockType === 'housing_stock' || $blockType === 'soils_geology') {
        if ($blockType === 'soils_geology') {
            require_once __DIR__ . '/../admin/infra/lib/soil_data.php';
        }
        $provider = $blockType === 'housing_stock' ? 'census_acs' : 'soil_sda';
        $dataset = pluscities_dataset_get($cityId, $provider);
        if (!$dataset || !($dataset['values'] ?? [])) return null; // no real data for this city yet — skip, never fabricate
        $result = pluscities_write_automatic_block($blockType, $dataset, $context);
        return ($result['ok'] ?? false) ? $asRow($result['content']) : null;
    }

    if ($blockType === 'niche_data_table') {
        $result = pluscities_write_niche_data_table_block($niche);
        return ($result['ok'] ?? false) ? $asRow($result['content']) : null;
    }

    // ── Everything else: the generic editable branch ────────────────────
    // Mirrors pluscities_regenerate_block()'s own editable dispatch
    // (includes/pluscities_lifecycle.php ~1442-1548): cited_expert_guidance's
    // niche-wide fact, neighborhoods' real local-area client facts, a
    // niche-specific research-catalog topic falling back to a niche-wide
    // fact, and the "no fact yet for a citation-style block" skip — except
    // hero/overview/neighborhoods/before_the_tech_arrives/climate_data,
    // which never had (and never will have) a fact-card topic backing them
    // at all, so they're exempt from that skip, same exemption list as the
    // real dispatch.
    $factTopic = pluscities_block_research_topic($blockType) ?? $blockType;
    $editableClientFacts = $clientFacts;
    if ($blockType === 'cited_expert_guidance') {
        $facts = pluscities_expert_guidance_fact_cards((string) ($client['niche_id'] ?? ''), $niche, $serviceKey);
    } elseif ($blockType === 'neighborhoods') {
        require_once __DIR__ . '/../admin/infra/lib/zippopotam.php';
        $facts = [];
        $editableClientFacts = array_merge($clientFacts, pluscities_local_area_client_facts($cityId, $serviceKey, $context['city_label']));
    } elseif (isset($niche['niche_research_topic_catalog'][$factTopic])) {
        $facts = pluscities_fact_card_get_active('city', $cityId, $factTopic)
            ?: pluscities_fact_card_get_active('niche', (string) ($client['niche_id'] ?? ''), $factTopic);
    } else {
        $facts = in_array($blockType, ['hero', 'overview', 'before_the_tech_arrives'], true)
            ? [] : sales_crm_render_facts_for_topic($cityId, $factTopic, $costEvents);
    }

    if (!$facts && !in_array($blockType, ['hero', 'overview', 'neighborhoods', 'before_the_tech_arrives', 'climate_data'], true)) {
        return null; // no researched fact available for this topic yet — skip rather than ask the writer to cite something that doesn't exist
    }

    $result = $applyAndMaybeRetry(
        pluscities_write_editable_block($blockType, pluscities_editable_block_topic_hint($blockType), $facts, $editableClientFacts, $context),
        fn() => pluscities_write_editable_block($blockType, pluscities_editable_block_topic_hint($blockType), $facts, $editableClientFacts, $context)
    );
    if (!($result['ok'] ?? false)) return null;

    // Same deterministic hero H1 override as the real dispatch — not
    // re-prompted, since a prompt instruction is a request, not a guarantee.
    if ($blockType === 'hero' && is_array($result['content'])) {
        $result['content']['heading'] = pluscities_title_case((string) ($context['primary_keyword'] ?? $context['service_label'])) . ' in ' . $context['city_label'];
    }
    return $asRow($result['content'], $result['fact_ids']);
}

/**
 * Copy of admin/pluscities_page_styling.php's pluscities_page_styling_build_
 * sections() — see this file's own top doc comment for why this is a literal
 * copy rather than a require_once of that function: the source file runs an
 * auth-gate (header()+exit) ahead of the function definition, so requiring
 * it from a non-admin-request context would kill the caller outright. Logic
 * here is intentionally unchanged from the original (same section order:
 * hero -> trust bar, faq -> CTA band -> safety toolkit, service_area -> city
 * info -> area map, housing/climate/soil visuals) — if that file's own
 * version changes, this one should be checked against it too.
 */
function sales_crm_render_build_sections(array $blockRows, array $client, ?array $niche, array $slugLabels, string $cityId, string $serviceKey): array
{
    $sections = [];
    $i = 0;
    foreach ($blockRows as $row) {
        if ($row['block_type'] === 'faq') {
            $sections[] = ['id' => 'blk-' . $i++, 'label' => 'CTA band', 'html' => pluscities_render_cta_band($client)];
        }
        $label = $slugLabels[$row['block_type']] ?? ucwords(str_replace('_', ' ', $row['block_type']));
        $sections[] = ['id' => 'blk-' . $i++, 'label' => $label, 'html' => pluscities_render_block($row, $client, $niche, $i, $serviceKey, $cityId)];
        if ($row['block_type'] === 'faq') {
            $safetyToolkitHtml = pluscities_render_safety_toolkit($niche ?? [], $client['domain'] ?? '');
            if ($safetyToolkitHtml !== '') {
                $sections[] = ['id' => 'blk-' . $i++, 'label' => 'Safety Toolkit', 'html' => $safetyToolkitHtml];
            }
        }
        if ($row['block_type'] === 'hero' && !empty($niche['trust_bar_items'])) {
            $sections[] = ['id' => 'blk-' . $i++, 'label' => 'Trust bar', 'html' => pluscities_render_trust_bar($niche['trust_bar_items'], $client)];
        }
        if ($row['block_type'] === 'service_area' && $cityId) {
            $cityInfoHtml = pluscities_render_city_info($cityId);
            if ($cityInfoHtml !== '') {
                $sections[] = ['id' => 'blk-' . $i++, 'label' => 'City Info', 'html' => $cityInfoHtml];
            }
            $areaMapHtml = pluscities_render_area_map($cityId, $client['domain'] ?? '');
            if ($areaMapHtml !== '') {
                $sections[] = ['id' => 'blk-' . $i++, 'label' => 'Area Map', 'html' => $areaMapHtml];
            }
        }
        if ($cityId && $serviceKey) {
            $visualHtml = pluscities_render_page_visuals($row['block_type'], $client['niche_id'] ?? '', $serviceKey, $cityId, $client);
            if ($visualHtml !== '') {
                $visualLabels = ['housing_stock' => 'Housing Chart', 'climate_data' => 'Climate Chart', 'soils_geology' => 'Soil & Foundation Snapshot', 'service_area' => 'Soil & Foundation Snapshot'];
                $sections[] = ['id' => 'blk-' . $i++, 'label' => $visualLabels[$row['block_type']] ?? 'Visual', 'html' => $visualHtml];
            }
        }
    }
    return $sections;
}

/**
 * Renders one full, real, AI-written prospect preview page body — hero,
 * overview, this niche's always-on city/service blocks, FAQ, and service
 * area, in the niche's normal spine order — for a sales_prospects row,
 * WITHOUT ever creating a real client, page, or block.
 *
 * @param array  $lead               one row from sales_prospects (sales_db())
 * @param string $pluscitiesNicheId  a real niche id (e.g. 'septic-services')
 * @param string $serviceSlug        a real service slug from that niche's blueprint
 * @param string $cityId             a real fleet.db cities.id
 * @return array{ok:bool,html:string,css:string,cost_events:array,msg:string,h1:string}
 */
function sales_crm_render_prospect_page(array $lead, string $pluscitiesNicheId, string $serviceSlug, string $cityId): array
{
    $fail = fn(string $msg, array $costEvents = []) => ['ok' => false, 'html' => '', 'css' => '', 'cost_events' => $costEvents, 'msg' => $msg];
    $costEvents = [];

    $niche = pluscities_niche_resolved_for_service($pluscitiesNicheId, $serviceSlug);
    if (!$niche) return $fail("Niche \"$pluscitiesNicheId\" not found.");

    $svc = null;
    foreach ($niche['services'] ?? [] as $s) {
        if (($s['slug'] ?? '') === $serviceSlug) { $svc = $s; break; }
    }
    if ($svc === null) return $fail("Service \"$serviceSlug\" isn't in niche \"$pluscitiesNicheId\"'s blueprint.");

    $cityLabel = pluscities_city_label($cityId);
    if (!function_exists('infra_city_get') || !infra_city_get($cityId)) {
        return $fail("City \"$cityId\" isn't a real fleet.db city.");
    }

    $businessName = trim((string) ($lead['business_name'] ?? ''));
    $phone        = trim((string) ($lead['phone'] ?? ''));
    $domain       = trim((string) ($lead['domain'] ?? ''));
    if ($businessName === '') return $fail('This lead has no business_name on file.');

    $serviceLabel      = (string) ($svc['label'] ?? $serviceSlug);
    $primaryKeyword    = trim((string) ($svc['primary_keyword'] ?? '')) ?: $svc['slug'];
    $secondaryKeywords = $svc['secondary_keywords'] ?? [];

    // The ephemeral ("in-memory only, never written anywhere") client array —
    // mirrors the real client JSON shape (includes/pluscities_lifecycle.php
    // ~1255-1294, includes/pluscities_writer.php's pluscities_client_facts_
    // for_writer()) just populated from the lead's row instead of a file on
    // disk. class_prefix follows the exact same convention real clients get
    // (admin/pluscities_clients_save.php: 'lpc-' + a sanitized id) so
    // pluscities_page_style_css()'s '.lpc-{prefix}' rule has something real
    // to scope to. No branding/logo/reviews/company-photos/target_cities/
    // core_city_id fields at all — every real function that reads one of
    // those already degrades gracefully on a missing key (confirmed while
    // reading pluscities_client_colors(), pluscities_render_block(),
    // pluscities_render_trust_bar(), pluscities_write_service_area_block()),
    // same as a brand-new real client that hasn't configured them yet.
    $classPrefix = 'lpc-prospect-' . substr(preg_replace('/[^a-z0-9]/', '', strtolower($domain ?: $businessName)), 0, 40);
    $client = [
        'identity'   => ['business_name' => $businessName, 'hubs' => [['phone' => $phone, 'address' => '']]],
        'niche_id'   => $pluscitiesNicheId,
        'domain'     => $domain,
        'licenses'   => [], 'price_ranges' => [], 'banned_phrases' => [], 'years_in_business' => null,
        'business_model' => 'company',
        'class_prefix'   => $classPrefix,
        'client_id'      => '', // never a real client id — every DB lookup keyed on this (pluscities_city_page_slugs, etc.) safely returns "nothing" for it
    ];

    $context = [
        'city_label'         => $cityLabel,
        'service_label'      => $serviceLabel,
        'business_name'      => $businessName,
        'primary_keyword'    => $primaryKeyword,
        'secondary_keywords' => $secondaryKeywords,
        'business_model'     => 'company',
    ];
    $clientFacts = pluscities_client_facts_for_writer($client, $niche);

    // One throwaway client_id for this render only — see sales_crm_render_
    // drain_tmp_usage()'s own doc comment for why. Never persisted past the
    // end of this function.
    $tmpId = 'sales_tmp_' . bin2hex(random_bytes(10));
    $context['client_id'] = $tmpId;

    // Default block list for a brand-new page — mirrors pluscities_create_
    // page()'s own merge order (includes/pluscities_lifecycle.php ~573-662):
    // spine hero/overview first, then this niche's always-on city/service
    // blocks, then faq/service_area last. Deliberately just the ALWAYS-on
    // blocks, not the full optional pool — a prospect preview is one
    // representative real page, not every possible block this niche could
    // ever show.
    $blockTypes = array_values(array_unique(array_merge(
        ['hero', 'overview'],
        $niche['always_city_blocks'] ?? [],
        $niche['always_service_blocks'] ?? [],
        ['faq', 'service_area']
    )));

    $blockRows = [];
    $skipped = [];
    foreach ($blockTypes as $blockType) {
        $row = sales_crm_render_write_block($blockType, $client, $niche, $context, $clientFacts, $cityId, $serviceSlug, $costEvents);
        if ($row === null) { $skipped[] = $blockType; continue; }
        $blockRows[] = $row;
    }

    $costEvents = array_merge($costEvents, sales_crm_render_drain_tmp_usage($tmpId));

    if (!$blockRows) {
        return $fail('Every block for this city/service skipped (no researched facts and no client facts to write from) — nothing to preview.', $costEvents);
    }

    $catalog = platform_info_city_page_blocks_data();
    $slugLabels = [];
    foreach ($catalog as $section) {
        foreach ($section['rows'] as $r) { $slugLabels[$r['slug']] = $r['block']; }
    }

    $sections = sales_crm_render_build_sections($blockRows, $client, $niche, $slugLabels, $cityId, $serviceSlug);

    $bodyHtml = '<div class="pluscities-page ' . htmlspecialchars($classPrefix) . '">';
    foreach ($sections as $s) {
        $bodyHtml .= $s['html'];
    }
    $bodyHtml .= '</div>';

    $css = pluscities_page_style_css($client);

    // The print packet reuses this SAME html/css (via the already-swapped
    // page's own screenshot, see includes/sales_crm_demo_build_cli.php) —
    // Scott's explicit call after reviewing a real cropped packet: the
    // mailer must look exactly like the online page, not a shortened
    // version. An earlier version returned a separate, cropped 'print_html'
    // (hero + two sections, per the spec's original "one sheet" wording)
    // — removed, both per that instruction and because it had its own real
    // bug (slicing $sections by raw index let an interspersed furniture
    // item like the hero's trust bar silently eat one of the content
    // slots) that a single shared output can't have.
    $msg = $skipped ? ('Rendered — skipped: ' . implode(', ', $skipped) . ' (no researched fact and no client fact to write from yet).') : '';
    // Same deterministic "Primary Keyword in City, ST" construction as the
    // hero block's own H1 override above (sales_crm_render_write_block()) —
    // not re-derived differently here, so the print packet's title always
    // reads exactly as the real page's H1 does.
    $h1 = pluscities_title_case($primaryKeyword) . ' in ' . $cityLabel;
    return ['ok' => true, 'html' => $bodyHtml, 'css' => $css, 'cost_events' => $costEvents, 'msg' => $msg, 'h1' => $h1];
}
