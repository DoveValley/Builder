<?php
/**
 * includes/pluscities_validator.php — the validator from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 7. Phase 1 builds the 3 checks the
 * spec's own Phase 1 note calls for (Unsupported claim, Uniqueness, and
 * Service radius substituting for Block mix, which is deferred — see Section
 * 7's severity triage). One file for now; splits into one-file-per-check once
 * there are enough checks to make that worthwhile (Phase 2).
 *
 * Every check returns {check, result: pass|fail, detail} — plain language in
 * `detail`, since spec Section 11 requires the page-status popover to explain
 * a failure in plain language, not a raw check name.
 */

/**
 * Unsupported claim: every `editable` block on the page must have at least
 * one fact_id. Re-checks the STORED state independently of what the writer
 * claimed at generation time — the validator doesn't trust the writer, it
 * verifies it.
 */
function pluscities_check_unsupported_claim(array $blocks): array
{
    foreach ($blocks as $b) {
        if ($b['classification'] !== 'editable') continue;
        $factIds = json_decode($b['fact_ids'] ?? '[]', true) ?: [];
        // Zero fact_ids is only a problem if the block ALSO wasn't grounded in
        // client-profile facts — spec Section 4 allows a block (Hero,
        // Overview) to be entirely client-facts-grounded with no external
        // citation at all. client_grounded distinguishes that legitimate case
        // from a block that genuinely has nothing backing it.
        if (!$factIds && !(int) ($b['client_grounded'] ?? 0)) {
            return ['check' => 'unsupported_claim', 'result' => 'fail', 'topic' => (string) $b['block_type'],
                'detail' => 'The "' . $b['block_type'] . '" block has no cited facts or client facts backing it.'];
        }
    }
    return ['check' => 'unsupported_claim', 'result' => 'pass', 'detail' => ''];
}

/** Word-shingle Jaccard similarity between two bodies of text — the real
 *  comparison function, exercised once a second page exists (Phase 2). */
function pluscities_shingle_similarity(string $a, string $b, int $shingleSize = 5): float
{
    $shingles = function (string $s) use ($shingleSize): array {
        $words = preg_split('/\s+/', strtolower(trim($s)));
        $out = [];
        for ($i = 0; $i + $shingleSize <= count($words); $i++) {
            $out[implode(' ', array_slice($words, $i, $shingleSize))] = true;
        }
        return $out;
    };
    $sa = $shingles($a);
    $sb = $shingles($b);
    if (!$sa && !$sb) return 1.0; // both too short to shingle — nothing to disagree about
    $intersect = count(array_intersect_key($sa, $sb));
    $union     = count($sa) + count($sb) - $intersect;
    return $union > 0 ? $intersect / $union : 1.0;
}

/**
 * Uniqueness: this page's editable-block text must be <50% similar (shingle
 * overlap) to the SAME service's pages on OTHER cities for the same client.
 * Phase 1 has exactly one page for this client/service, so there's nothing to
 * compare against yet — the real function still runs, it just has an empty
 * comparison set, which is a pass by definition, not a special case.
 */
function pluscities_check_uniqueness(array $page, array $blocks, PDO $db): array
{
    $otherPages = $db->prepare(
        'SELECT page_id FROM pages WHERE client_id = ? AND service_key = ? AND page_id != ?'
    );
    $otherPages->execute([$page['client_id'], $page['service_key'], $page['page_id']]);
    $otherIds = $otherPages->fetchAll(PDO::FETCH_COLUMN);
    if (!$otherIds) return ['check' => 'uniqueness', 'result' => 'pass', 'detail' => ''];

    $thisText = pluscities_page_editable_text($blocks);
    $blocksStmt = $db->prepare('SELECT * FROM blocks WHERE page_id = ?');
    foreach ($otherIds as $otherId) {
        $blocksStmt->execute([$otherId]);
        $otherText = pluscities_page_editable_text($blocksStmt->fetchAll(PDO::FETCH_ASSOC));
        if (pluscities_shingle_similarity($thisText, $otherText) >= 0.5) {
            return ['check' => 'uniqueness', 'result' => 'fail',
                'detail' => 'Over 50% similar to this client\'s "' . $page['service_key'] . '" page for another city (' . $otherId . ').'];
        }
    }
    return ['check' => 'uniqueness', 'result' => 'pass', 'detail' => ''];
}

function pluscities_page_editable_text(array $blocks): string
{
    $parts = [];
    foreach ($blocks as $b) {
        if ($b['classification'] !== 'editable') continue;
        $content = json_decode($b['content_json'], true) ?: [];
        $parts[] = (string) ($content['body'] ?? '');
    }
    return implode(' ', $parts);
}

/**
 * Service radius: the page's city must be within the client's radius, or
 * explicitly confirmed by the client (spec's doorway safeguard — never claim
 * service to a city further than the client actually serves).
 */
function pluscities_check_service_radius(array $page, array $client): array
{
    $target = null;
    foreach ($client['target_cities'] ?? [] as $tc) {
        if (($tc['city_id'] ?? '') === $page['city_id']) { $target = $tc; break; }
    }
    if ($target === null) {
        return ['check' => 'service_radius', 'result' => 'fail', 'detail' => 'This city is not on the client\'s target-cities list at all.'];
    }
    $withinRadius = ($target['drive_minutes'] ?? PHP_INT_MAX) <= ($client['radius_minutes'] ?? 0);
    $confirmed    = !empty($target['confirmed_by_client']);
    if (!$withinRadius && !$confirmed) {
        return ['check' => 'service_radius', 'result' => 'fail',
            'detail' => 'This city is ' . $target['drive_minutes'] . ' min away, outside the ' . $client['radius_minutes'] . ' min radius, and not confirmed by the client.'];
    }
    return ['check' => 'service_radius', 'result' => 'pass', 'detail' => ''];
}

/**
 * Wrong city: mechanical, per spec Section 4's writer-contract payoff — every
 * cited fact's scope must actually belong to this page's city. Service-scope
 * facts (shared across every city for the niche) are fine regardless; only a
 * city-scope fact citing a DIFFERENT city is a real error.
 */
function pluscities_check_wrong_city(array $blocks, string $city_id, PDO $db): array
{
    $allFactIds = [];
    foreach ($blocks as $b) $allFactIds = array_merge($allFactIds, json_decode($b['fact_ids'] ?? '[]', true) ?: []);
    if (!$allFactIds) return ['check' => 'wrong_city', 'result' => 'pass', 'detail' => ''];

    $placeholders = implode(',', array_fill(0, count($allFactIds), '?'));
    $st = $db->prepare("SELECT id, scope, scope_key FROM fact_cards WHERE id IN ($placeholders)");
    $st->execute(array_values(array_unique($allFactIds)));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $fc) {
        if ($fc['scope'] === 'city' && $fc['scope_key'] !== $city_id) {
            return ['check' => 'wrong_city', 'result' => 'fail',
                'detail' => 'Fact ' . $fc['id'] . ' belongs to "' . $fc['scope_key'] . '", not this page\'s city.'];
        }
    }
    return ['check' => 'wrong_city', 'result' => 'pass', 'detail' => ''];
}

/**
 * Client facts: any phone number or license number pattern appearing in
 * rendered content must match the client's real profile values — catches a
 * stale edit or a copy/paste error, not just AI-asserted content (edited
 * blocks are grounding-exempt for Unsupported Claim, but a WRONG phone
 * number is a factual error regardless of who typed it).
 */
function pluscities_check_client_facts(array $blocks, array $client): array
{
    $realPhonesDisplay = array_values(array_filter(array_map(fn($h) => $h['phone'] ?? '', $client['identity']['hubs'] ?? [])));
    $realPhones = array_map(fn($h) => preg_replace('/\D/', '', $h['phone'] ?? ''), $client['identity']['hubs'] ?? []);
    $realLicenses = array_map(fn($l) => $l['number'] ?? '', $client['licenses'] ?? []);

    foreach ($blocks as $b) {
        $text = pluscities_block_body_text($b);
        if (preg_match_all('/\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}/', $text, $m)) {
            foreach ($m[0] as $found) {
                $digits = preg_replace('/\D/', '', $found);
                if ($realPhones && !in_array($digits, $realPhones, true)) {
                    // Real value included, not just "it's wrong" — added
                    // 2026-12-29, Scott: having to ask what the real number
                    // actually is defeats the point of a self-serve action
                    // line. Same reasoning as the detail text everywhere else
                    // on this check — the fix is "use the real one," so show it.
                    return ['check' => 'client_facts', 'result' => 'fail',
                        'detail' => 'The "' . $b['block_type'] . '" block shows "' . $found . '", which doesn\'t match the client\'s real number'
                            . ($realPhonesDisplay ? ' (' . implode(', ', $realPhonesDisplay) . ')' : '') . '.'];
                }
            }
        }
        if (preg_match_all('/\b[A-Z]{2,6}\d{4,}[A-Z]?\b/', $text, $m)) {
            foreach ($m[0] as $found) {
                if ($realLicenses && !in_array($found, $realLicenses, true)) {
                    return ['check' => 'client_facts', 'result' => 'fail',
                        'detail' => 'The "' . $b['block_type'] . '" block shows "' . $found . '", which doesn\'t match any of the client\'s real licenses'
                            . ($realLicenses ? ' (' . implode(', ', $realLicenses) . ')' : '') . '.'];
                }
            }
        }
    }
    return ['check' => 'client_facts', 'result' => 'pass', 'detail' => ''];
}

function pluscities_block_body_text(array $b): string
{
    $content = json_decode($b['content_json'], true) ?: [];
    if (isset($content['faqs'])) {
        return implode(' ', array_map(fn($f) => ($f['question'] ?? '') . ' ' . ($f['answer'] ?? ''), $content['faqs']));
    }
    if (isset($content['items'])) {
        return implode(' ', array_map(fn($i) => ($i['heading'] ?? '') . ' ' . ($i['body'] ?? ''), $content['items']));
    }
    // The plain heading+body shape was missing its own heading here — found
    // 2026-12-28 while testing the banned-phrases auto-retry: a simple
    // editable block's heading is real, rendered, visible text (confirmed
    // live, e.g. "What Affects the Cost of This Procedure"), but every
    // caller of this function (the banned_phrases check included) was only
    // ever scanning the body, so a violation sitting in a plain block's
    // heading specifically would have passed undetected.
    return (string) ($content['heading'] ?? '') . ' ' . (string) ($content['body'] ?? $content['intro'] ?? '');
}

/**
 * The ONE place "does this text contain this banned phrase" is decided —
 * pluscities_check_banned_phrases() (the real validator),
 * pluscities_content_has_banned_phrase() (the pre-save retry trigger below),
 * and pluscities_apply_phrase_replacements()'s own matching all call this,
 * so the three can never quietly disagree on what counts as a match. Added
 * 2026-12-28 after finding exactly that disagreement live: the substitution
 * function already knew "semi-permanent results" is the correctly-hedged,
 * SAFE form of "permanent results" (left-boundary guard — not preceded by a
 * letter or hyphen), but both of the two check functions still used a bare
 * substring match and flagged it as banned anyway, triggering a pointless
 * retry (wasted AI call) over content that wasn't actually a violation.
 */
function pluscities_text_contains_banned_phrase(string $text, string $phrase): bool
{
    if ($phrase === '') return false;
    return (bool) preg_match('/(?<![a-zA-Z-])' . preg_quote($phrase, '/') . '/i', $text);
}

/**
 * One not-yet-saved block's content against the same two banned-phrase
 * sources pluscities_check_banned_phrases() checks on stored blocks —
 * pluscities_regenerate_block() calls this right after writing, before
 * ever saving, to retry once automatically. Added 2026-12-28: the writer's
 * "never use these phrases" prompt instruction already existed in every
 * block type, but confirmed live that a soft instruction doesn't reliably
 * hold against an idiomatic phrase ("no downtime" survived on the same
 * page twice in a row) — a fleet-wide scan found 31 live pages across 3
 * med-spa clients already carrying a banned phrase as a result. This
 * doesn't replace the validator (which still catches a second failed
 * attempt, same as before), it just closes the common case automatically
 * instead of requiring a human to notice and click Regenerate again.
 */
function pluscities_content_has_banned_phrase(array $content, array $client, ?array $nicheResolved): bool
{
    $phrases = array_merge($nicheResolved['compliance_preset']['banned_phrases'] ?? [], $client['banned_phrases'] ?? []);
    if (!$phrases) return false;
    $text = pluscities_block_body_text(['content_json' => json_encode($content)]);
    foreach ($phrases as $phrase) {
        if (pluscities_text_contains_banned_phrase($text, $phrase)) return true;
    }
    return false;
}

/**
 * The general pre-save retry trigger — reuses the REAL, stored-block
 * validator check functions directly against not-yet-saved content (wrapped
 * into the one shape they all expect), rather than keeping a second,
 * parallel copy of each check's logic. Added 2026-12-28 alongside the
 * invented_prices case specifically, generalized from the banned_phrases-
 * only version built hours earlier the same day: Scott's framing was "we'll
 * have many [clients], they'll all run into this" — true of banned phrases,
 * then immediately true again of invented prices (a med-spa cost_factors
 * fact with no real number in it, the writer inventing "$200 and $600"
 * anyway). Add another check's function call here if a future one earns the
 * same treatment — this is the one place that decision lives, not
 * re-derived per call site.
 *
 * Only covers checks that can be evaluated from ONE block's own content +
 * the client/niche/city context (banned_phrases, invented_prices) — a check
 * that needs OTHER pages/blocks to evaluate (cannibalization, wrong_city)
 * doesn't fit this shape and isn't attempted here.
 */
function pluscities_content_needs_retry(array $content, array $factIds, string $blockType, array $client, ?array $nicheResolved, string $city_id): bool
{
    if (pluscities_content_has_banned_phrase($content, $client, $nicheResolved)) return true;

    $fakeBlock = [
        'block_type' => $blockType,
        'classification' => 'editable',
        'content_json' => json_encode($content),
        'fact_ids' => json_encode($factIds),
    ];
    $priceCheck = pluscities_check_invented_prices([$fakeBlock], $client, $city_id);
    if ($priceCheck['result'] !== 'pass') return true;

    // Catches a fabricated phone/license number before it's ever saved —
    // added 2026-12-29 after a real one slipped through on dsi-professional-
    // restoration (two pages each cited a different invented phone number,
    // neither the client's real one). Same reuse pattern as the price check
    // above: the real validator function, not a second copy of its logic.
    $factsCheck = pluscities_check_client_facts([$fakeBlock], $client);
    if ($factsCheck['result'] !== 'pass') return true;

    return false;
}

/**
 * The deterministic half of keeping a banned phrase out — applied to a
 * just-generated block's content right after writing, before it's ever
 * saved. Unlike pluscities_content_has_banned_phrase()'s retry trigger
 * (probabilistic — asks the writer to try again and hopes), this swaps in
 * the compliance preset's own pre-authored, human-reviewed replacement for
 * each phrase it finds — the phrase literally cannot survive into saved
 * content, regardless of whether the writer "listens." Only covers
 * compliance-preset phrases (every one SHOULD have a generic, pre-approved
 * replacement authored once in the preset file, e.g. "no downtime" ->
 * "minimal recovery time") — a CLIENT's own custom banned_phrases has no
 * such generic replacement (it's whatever one client doesn't like the
 * sound of), so that half still relies on the retry-once fallback.
 *
 * Word-boundary aware on the LEFT side only (a letter or hyphen immediately
 * before the match is excluded) — found live 2026-12-28: a blind replace on
 * "permanent results" would also corrupt "semi-permanent results" (laser
 * hair removal's own correctly-hedged claim) into "semi-long-lasting
 * results". No right-side guard needed for any of today's real phrases,
 * but the same reasoning would apply there too if a future phrase needed it.
 */
function pluscities_apply_phrase_replacements(array $content, ?array $nicheResolved): array
{
    $replacements = $nicheResolved['compliance_preset']['phrase_replacements'] ?? [];
    if (!$replacements) return $content;

    // $isHeading title-cases the replacement text itself — every
    // replacement is authored lowercase (it's written to drop into the
    // middle of a sentence, e.g. "requires minimal recovery time"), but a
    // heading is Title Case. Found live 2026-12-28: without this, "No
    // Downtime Required" became "minimal recovery time Required" — correct
    // phrase, wrong case, reads as an obvious bug the moment anyone looks.
    $rewrite = function (string $text, bool $isHeading) use ($replacements): string {
        foreach ($replacements as $phrase => $replacement) {
            if ($phrase === '') continue;
            $sub = $isHeading ? pluscities_title_case($replacement) : $replacement;
            $text = preg_replace('/(?<![a-zA-Z-])' . preg_quote($phrase, '/') . '/i', $sub, $text);
        }
        return $text;
    };

    if (isset($content['heading'])) $content['heading'] = $rewrite($content['heading'], true);
    if (isset($content['body'])) $content['body'] = $rewrite($content['body'], false);
    if (isset($content['intro'])) $content['intro'] = $rewrite($content['intro'], false);
    if (isset($content['items'])) {
        foreach ($content['items'] as &$item) {
            if (isset($item['heading'])) $item['heading'] = $rewrite($item['heading'], true);
            if (isset($item['body'])) $item['body'] = $rewrite($item['body'], false);
        }
        unset($item);
    }
    if (isset($content['faqs'])) {
        foreach ($content['faqs'] as &$faq) {
            if (isset($faq['question'])) $faq['question'] = $rewrite($faq['question'], false);
            if (isset($faq['answer'])) $faq['answer'] = $rewrite($faq['answer'], false);
        }
        unset($faq);
    }
    return $content;
}

/**
 * Banned phrases: two sources, checked the same way but with different
 * override eligibility — a niche's compliance preset is never overridable
 * (real regulatory risk), a client's own stylistic preference is (spec
 * Section 7's hard-exception list applies to the phrase's SOURCE, not the
 * check name alone).
 */
function pluscities_check_banned_phrases(array $blocks, array $client, ?array $nicheResolved): array
{
    $compliancePhrases = $nicheResolved['compliance_preset']['banned_phrases'] ?? [];
    $clientPhrases = $client['banned_phrases'] ?? [];

    foreach ($blocks as $b) {
        $text = pluscities_block_body_text($b);
        foreach ($compliancePhrases as $phrase) {
            if (pluscities_text_contains_banned_phrase($text, $phrase)) {
                return ['check' => 'banned_phrases', 'result' => 'fail', 'overridable' => false,
                    'detail' => 'The "' . $b['block_type'] . '" block uses "' . $phrase . '" — banned by this niche\'s compliance preset.'];
            }
        }
        foreach ($clientPhrases as $phrase) {
            if (pluscities_text_contains_banned_phrase($text, $phrase)) {
                return ['check' => 'banned_phrases', 'result' => 'fail', 'overridable' => true,
                    'detail' => 'The "' . $b['block_type'] . '" block uses "' . $phrase . '" — on this client\'s own banned-phrase list.'];
            }
        }
    }
    return ['check' => 'banned_phrases', 'result' => 'pass', 'detail' => ''];
}

/** Invented prices: a dollar figure in rendered content must come from the
 *  client's own price_ranges, or be a real Census dollar figure (home value,
 *  median income) already on this page — never a model-asserted number. */
function pluscities_check_invented_prices(array $blocks, array $client, string $city_id = ''): array
{
    // $allowed must be bare dollar tokens ("$150"), not the raw range string
    // ("AC Repair: $150-$400") — the client enters a labeled range, but
    // generated content states a single bare amount, so each range is
    // re-parsed with the same token pattern checked against content below.
    $allowed = [];
    foreach ($client['price_ranges'] ?? [] as $range) {
        $rangeText = is_array($range) ? implode(' ', array_map('strval', $range)) : (string) $range;
        if (preg_match_all('/\$\d{1,3}(?:,\d{3})*(?:\.\d{2})?/', $rangeText, $rm)) {
            $allowed = array_merge($allowed, $rm[0]);
        }
    }
    // Real-data dollar figures (home value, median income) — the SAME two
    // Census fields pluscities_faq_real_data_facts() already tells the
    // writer it's fine to state in plain text with no [[fact_id]] tag (they
    // aren't a fact-card claim, the provider itself is the citation, same
    // tier as a phone number). Confirmed false-positive 2026-12-23: Aurora,
    // OH's real $371,400 median home value, legitimately stated in a FAQ
    // answer per that exact allowed pattern, failed this check anyway
    // because it only ever checked against price_ranges — formatted
    // identically to pluscities_write_faq_block()'s own real_data_facts
    // list (number_format(), no decimals) so the token actually matches.
    if ($city_id !== '') {
        $census = pluscities_dataset_get($city_id, 'census_acs')['values'] ?? [];
        foreach (['home_value_median', 'income_median'] as $field) {
            if (!empty($census[$field])) $allowed[] = '$' . number_format((float) $census[$field]);
        }
    }
    $db = pluscities_db();
    foreach ($blocks as $b) {
        if ($b['classification'] === 'client-supplied') continue; // the client's own words, not a claim to check
        $text = pluscities_block_body_text($b);
        if (preg_match_all('/\$\d{1,3}(?:,\d{3})*(?:\.\d{2})?/', $text, $m)) {
            // A dollar figure that comes from the block's own cited fact
            // card (e.g. "average insurance claim was $17,240" tagged
            // [[fact_id]]) isn't invented — it's a researched statistic,
            // same tier as the price_ranges/census allowances above. Found
            // live 2026-12-28: a real III claim-cost fact failed this check
            // even though pluscities_check_unsupported_claim() already
            // confirmed the tag itself is real and the number matches the
            // fact's own quote.
            $blockAllowed = $allowed;
            $factIds = json_decode((string) ($b['fact_ids'] ?? '[]'), true) ?: [];
            if ($factIds) {
                $fcStmt = $db->prepare('SELECT claim, quote FROM fact_cards WHERE id IN (' . implode(',', array_fill(0, count($factIds), '?')) . ')');
                $fcStmt->execute($factIds);
                foreach ($fcStmt->fetchAll(PDO::FETCH_ASSOC) as $fc) {
                    $factText = ($fc['claim'] ?? '') . ' ' . ($fc['quote'] ?? '');
                    if (preg_match_all('/\$\d{1,3}(?:,\d{3})*(?:\.\d{2})?/', $factText, $fm)) {
                        $blockAllowed = array_merge($blockAllowed, $fm[0]);
                    }
                }
            }
            foreach ($m[0] as $found) {
                if (!in_array($found, $blockAllowed, true)) {
                    return ['check' => 'invented_prices', 'result' => 'fail',
                        'detail' => 'The "' . $b['block_type'] . '" block states a price (' . $found . ') the client never supplied.'];
                }
            }
        }
    }
    return ['check' => 'invented_prices', 'result' => 'pass', 'detail' => ''];
}


/**
 * Quotes: a verbatim quote from a fact card's own `quote` field, if it
 * appears in rendered content at all, must (a) actually match the card's
 * stored quote and (b) not be reused from the same source twice on one page.
 * Today's writer contract never injects the raw quote field into prose (it
 * paraphrases the claim instead) — this check is the real, correct logic for
 * if/when a future block type does quote directly, not a stub; it simply has
 * nothing to flag against the current content shape.
 */
function pluscities_check_quotes(array $blocks, PDO $db): array
{
    $allFactIds = [];
    foreach ($blocks as $b) $allFactIds = array_merge($allFactIds, json_decode($b['fact_ids'] ?? '[]', true) ?: []);
    if (!$allFactIds) return ['check' => 'quotes', 'result' => 'pass', 'detail' => ''];

    $placeholders = implode(',', array_fill(0, count($allFactIds), '?'));
    $st = $db->prepare("SELECT id, quote, source_url FROM fact_cards WHERE id IN ($placeholders) AND quote != ''");
    $st->execute(array_values(array_unique($allFactIds)));
    $cardsWithQuotes = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$cardsWithQuotes) return ['check' => 'quotes', 'result' => 'pass', 'detail' => ''];

    $fullText = implode(' ', array_map('pluscities_block_body_text', $blocks));
    $sourcesQuoted = [];
    foreach ($cardsWithQuotes as $fc) {
        if (!str_contains($fullText, $fc['quote'])) continue; // not actually rendered verbatim — nothing to check
        if (isset($sourcesQuoted[$fc['source_url']])) {
            return ['check' => 'quotes', 'result' => 'fail',
                'detail' => 'The same source (' . $fc['source_url'] . ') is quoted more than once on this page.'];
        }
        $sourcesQuoted[$fc['source_url']] = true;
    }
    return ['check' => 'quotes', 'result' => 'pass', 'detail' => ''];
}

/** Stale facts: any fact_id a block cites must still be active — a card
 *  expiring/flagged/rejected after a page was built flags it for refresh. */
function pluscities_check_stale_facts(array $blocks, PDO $db): array
{
    $allFactIds = [];
    foreach ($blocks as $b) $allFactIds = array_merge($allFactIds, json_decode($b['fact_ids'] ?? '[]', true) ?: []);
    if (!$allFactIds) return ['check' => 'stale_facts', 'result' => 'pass', 'detail' => ''];

    $placeholders = implode(',', array_fill(0, count($allFactIds), '?'));
    $st = $db->prepare("SELECT id, topic, status, expires_at FROM fact_cards WHERE id IN ($placeholders)");
    $st->execute(array_values(array_unique($allFactIds)));
    $today = gmdate('Y-m-d');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $fc) {
        if ($fc['status'] !== 'active') {
            return ['check' => 'stale_facts', 'result' => 'fail', 'topic' => $fc['topic'],
                'detail' => 'Fact ' . $fc['id'] . ' (topic: ' . $fc['topic'] . ') is now "' . $fc['status'] . '" — needs re-research before this page should rely on it.'];
        }
        if (!empty($fc['expires_at']) && $fc['expires_at'] < $today) {
            return ['check' => 'stale_facts', 'result' => 'fail', 'topic' => $fc['topic'],
                'detail' => 'Fact ' . $fc['id'] . ' (topic: ' . $fc['topic'] . ') expired on ' . $fc['expires_at'] . ' — needs re-research before this page should rely on it.'];
        }
    }
    return ['check' => 'stale_facts', 'result' => 'pass', 'detail' => ''];
}

/** Cannibalization: more than one page for the same client targeting the
 *  same city+service. Structurally can't happen via normal page creation
 *  (page_id is built from client+city+service, so a duplicate insert is the
 *  same row) — this is the real safety-net check for whenever a future path
 *  (e.g. an alternate slug) makes a true duplicate possible, not a stub. */
function pluscities_check_cannibalization(array $page, PDO $db): array
{
    $st = $db->prepare('SELECT COUNT(*) FROM pages WHERE client_id = ? AND city_id = ? AND service_key = ? AND page_id != ?');
    $st->execute([$page['client_id'], $page['city_id'], $page['service_key'], $page['page_id']]);
    if ((int) $st->fetchColumn() > 0) {
        return ['check' => 'cannibalization', 'result' => 'fail',
            'detail' => 'Another page already targets the same city and service for this client.'];
    }
    return ['check' => 'cannibalization', 'result' => 'pass', 'detail' => ''];
}

/** FAQ: every question must have a non-empty answer — the mechanical part of
 *  "answer missing from HTML." Full cross-check against emitted JSON-LD is
 *  deferred until schema assembly itself is built (Phase 2 SEO-completion
 *  item, spec Section 5) — nothing to diverge from yet. */
function pluscities_check_faq(array $blocks): array
{
    foreach ($blocks as $b) {
        if ($b['block_type'] !== 'faq') continue;
        $content = json_decode($b['content_json'], true) ?: [];
        foreach ($content['faqs'] ?? [] as $faq) {
            if (trim((string) ($faq['question'] ?? '')) === '' || trim((string) ($faq['answer'] ?? '')) === '') {
                return ['check' => 'faq', 'result' => 'fail', 'detail' => 'One of the FAQ entries is missing a question or an answer.'];
            }
        }
    }
    return ['check' => 'faq', 'result' => 'pass', 'detail' => ''];
}

/** Same shape of check as pluscities_check_faq() above, for every items-
 *  shaped block type's "items" list (why_choose_us, process, common_problems
 *  — all written by pluscities_write_items_block()) — a regenerated block
 *  missing a heading or body on any item would render as a blank grid cell
 *  or step. An un-regenerated block (still the old {heading, body} shape, no
 *  "items" key at all) has nothing for this check to look at and passes
 *  trivially — that's the generic editable-block path, already covered by
 *  the body-text checks elsewhere. */
function pluscities_check_items(array $blocks): array
{
    $itemsShapedTypes = ['why_choose_us', 'process', 'common_problems', 'seasonal_guide'];
    foreach ($blocks as $b) {
        if (!in_array($b['block_type'], $itemsShapedTypes, true)) continue;
        $content = json_decode($b['content_json'], true) ?: [];
        foreach ($content['items'] ?? [] as $item) {
            if (trim((string) ($item['heading'] ?? '')) === '' || trim((string) ($item['body'] ?? '')) === '') {
                return ['check' => 'items', 'result' => 'fail', 'detail' => 'One of the "' . $b['block_type'] . '" items is missing a heading or a body.'];
            }
        }
    }
    return ['check' => 'items', 'result' => 'pass', 'detail' => ''];
}

/**
 * Page recipe word-count floor (docs/pluscities-niche-to-page-architecture.md
 * §6) — retired 2026-12-05 (Block Library redesign step 4) along with the
 * "driver-authoritative" mechanism this check only ever engaged for. It
 * only ever ran for the 3 niches on that system, never for anything else —
 * removing that system without ALSO extending this floor to every niche
 * (a real behavior change for niches that never had it, not a pure removal)
 * means this now always passes, the exact same as it already did for every
 * other niche. Kept as a function (not deleted outright) since the
 * aggregator below still calls it positionally — a real word-count floor
 * for every page, if wanted later, is a separate, deliberate ask.
 */
function pluscities_check_word_count(array $page, array $blocks, array $client): array
{
    return ['check' => 'word_count', 'result' => 'pass', 'detail' => ''];
}

/**
 * Runs all Phase 1 checks and writes the combined result into
 * pages.validation_json, keyed against the page's current draft_hash — any
 * further edit invalidates this result, per spec Section 7/8.
 *
 * @return array the validation result that was written
 */
/**
 * The checks that can NEVER be overridden by anyone, regardless of role —
 * spec Section 7: there's no legitimate reason to want to publish past these,
 * since doing so means the content is actively false, not just lower
 * quality. banned_phrases is a partial case — its own result carries an
 * 'overridable' key when the match came from a client preference rather than
 * the niche's compliance preset; this list is the default when a check
 * doesn't say otherwise.
 */
const PLUSCITIES_VALIDATOR_HARD_EXCEPTIONS = [
    'unsupported_claim', 'invented_prices',
    'wrong_city', 'client_facts', 'quotes',
];

function pluscities_run_validator(string $page_id): array
{
    $db = pluscities_db();
    $pageStmt = $db->prepare('SELECT * FROM pages WHERE page_id = ?');
    $pageStmt->execute([$page_id]);
    $page = $pageStmt->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['hash_checked_against' => '', 'results' => [], 'error' => 'Page not found'];

    $blocksStmt = $db->prepare('SELECT * FROM blocks WHERE page_id = ? ORDER BY position');
    $blocksStmt->execute([$page_id]);
    $blocks = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);

    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $page['client_id'] . '.json'), true) ?: [];
    $niche  = pluscities_niche_resolved($client['niche_id'] ?? '');

    $results = [
        pluscities_check_unsupported_claim($blocks),
        pluscities_check_uniqueness($page, $blocks, $db),
        pluscities_check_service_radius($page, $client),
        pluscities_check_wrong_city($blocks, $page['city_id'], $db),
        pluscities_check_client_facts($blocks, $client),
        pluscities_check_banned_phrases($blocks, $client, $niche),
        pluscities_check_invented_prices($blocks, $client, $page['city_id']),
        pluscities_check_quotes($blocks, $db),
        pluscities_check_stale_facts($blocks, $db),
        pluscities_check_cannibalization($page, $db),
        pluscities_check_faq($blocks),
        pluscities_check_items($blocks),
        pluscities_check_word_count($page, $blocks, $client),
    ];

    // Annotate any failing, overridable check with an override already on
    // file for this exact draft_hash — a prior override never silently
    // survives a later edit, since a new edit means a new hash that has no
    // matching row here.
    $overrideStmt = $db->prepare('SELECT reason, actor, created_at FROM overrides WHERE page_id = ? AND check_name = ? AND draft_hash = ?');
    foreach ($results as &$r) {
        if ($r['result'] !== 'fail') continue;
        $overridable = $r['overridable'] ?? !in_array($r['check'], PLUSCITIES_VALIDATOR_HARD_EXCEPTIONS, true);
        $r['overridable'] = $overridable;
        if (!$overridable) continue;
        $overrideStmt->execute([$page_id, $r['check'], $page['draft_hash']]);
        if ($row = $overrideStmt->fetch(PDO::FETCH_ASSOC)) {
            $r['overridden'] = true;
            $r['override_reason'] = $row['reason'];
            $r['override_by'] = $row['actor'];
        }
    }
    unset($r);

    $validation = ['hash_checked_against' => $page['draft_hash'], 'checked_at' => gmdate('c'), 'results' => $results];
    $db->prepare('UPDATE pages SET validation_json = ? WHERE page_id = ?')
       ->execute([json_encode($validation), $page_id]);
    return $validation;
}

/** True if every check passed, or every failure is overridden. */
function pluscities_validation_all_pass(array $validation): bool
{
    foreach ($validation['results'] ?? [] as $r) {
        if (($r['result'] ?? '') === 'pass') continue;
        if (!empty($r['overridden'])) continue;
        return false;
    }
    return true;
}

/**
 * The override action itself — Agency Admin (or Platform Owner) only, a
 * reason required, refused outright for the hard-exception checks or an
 * un-overridable banned-phrases hit, since there's no legitimate reason to
 * want to publish past those regardless of who's asking.
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_override_validator_check(string $page_id, string $check_name, string $reason, string $actor_role, string $actor): array
{
    if (!in_array($actor_role, ['agency_admin', 'super_admin'], true)) {
        return ['ok' => false, 'msg' => 'Only an Agency Admin can override a validator check.'];
    }
    if (trim($reason) === '') {
        return ['ok' => false, 'msg' => 'A reason is required to override a check.'];
    }

    $db = pluscities_db();
    $pageStmt = $db->prepare('SELECT draft_hash, validation_json FROM pages WHERE page_id = ?');
    $pageStmt->execute([$page_id]);
    $page = $pageStmt->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['ok' => false, 'msg' => 'Page not found.'];

    $validation = json_decode($page['validation_json'] ?: '[]', true) ?: [];
    $target = null;
    foreach ($validation['results'] ?? [] as $r) {
        if ($r['check'] === $check_name) { $target = $r; break; }
    }
    if ($target === null || $target['result'] !== 'fail') {
        return ['ok' => false, 'msg' => 'That check isn\'t currently failing — nothing to override.'];
    }
    $overridable = $target['overridable'] ?? !in_array($check_name, PLUSCITIES_VALIDATOR_HARD_EXCEPTIONS, true);
    if (!$overridable) {
        return ['ok' => false, 'msg' => 'This check can never be overridden — the content needs to actually be fixed.'];
    }

    $db->prepare('INSERT INTO overrides (page_id, check_name, draft_hash, reason, actor, created_at) VALUES (?,?,?,?,?,?)
        ON CONFLICT(page_id, check_name, draft_hash) DO UPDATE SET reason = excluded.reason, actor = excluded.actor, created_at = excluded.created_at')
       ->execute([$page_id, $check_name, $page['draft_hash'], $reason, $actor, gmdate('c')]);
    pluscities_log_event($actor, 'override_validator_check', $page_id . ' / ' . $check_name, $reason);

    pluscities_run_validator($page_id); // refresh validation_json with the override now applied
    return ['ok' => true, 'msg' => ''];
}
