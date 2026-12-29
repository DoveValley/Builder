<?php
/**
 * includes/pluscities_writer.php — the writer contract from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 4: one rule — every specific,
 * checkable claim traces to a fact card, a dataset, or the client's profile.
 * General statements need no reference. Nothing from the model's own
 * knowledge, ever.
 *
 * Fact references are written inline as [[fact_id]] tags during generation,
 * extracted from the actual body text (not a separate, possibly-inconsistent
 * list the model could get out of sync with what it actually cited), then
 * stripped at render — pluscities_render_block() is the one function both the
 * publish step and any preview screen call, so the stripping logic exists
 * exactly once.
 */

/**
 * Logs one real, metered Anthropic call to the ai_usage table — added
 * 2026-12-29 after reconstructing a cost estimate by hand for a 68-page
 * regenerate run with no real usage data anywhere to just read. Called
 * right after every anthropic_message() below, including a rejected retry
 * attempt (each one is a real billed call whether or not its content gets
 * kept). No-ops silently on a missing client_id or a failed API call (no
 * 'usage' key at all) — same "don't log zero-cost noise" rule sales_
 * prospecting.php's own cost log already follows.
 *
 * cost_usd uses ANTHROPIC_FAST's published rate directly — every writer
 * call below uses the default model (nothing here overrides to
 * ANTHROPIC_SMART); if that ever changes, thread the real model string
 * through instead of hardcoding the rate here.
 */
function pluscities_log_ai_usage(string $client_id, string $action, array $usage): void
{
    $inTok = (int) ($usage['input_tokens'] ?? 0);
    $outTok = (int) ($usage['output_tokens'] ?? 0);
    if ($client_id === '' || ($inTok === 0 && $outTok === 0)) return;
    $cost = ($inTok / 1_000_000) * 1.0 + ($outTok / 1_000_000) * 5.0;
    // Best-effort only, never allowed to fail the real content it's logging
    // for — found live 2026-12-29: a concurrent bulk regenerate's heavy write
    // volume hit "database is locked" on this INSERT, and with no guard here
    // that exception propagated straight up through the writer function,
    // discarding content that had already been successfully (and expensively)
    // generated, just because the bookkeeping write afterward failed. Cost
    // tracking is a nice-to-have; a lost regeneration is a real, paid-for
    // loss. Never let the former cause the latter again.
    try {
        pluscities_db()->prepare('INSERT INTO ai_usage (client_id, action, model, input_tokens, output_tokens, cost_usd, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$client_id, $action, ANTHROPIC_FAST, $inTok, $outTok, $cost, gmdate('c')]);
    } catch (\Throwable $e) {
        error_log('pluscities_log_ai_usage failed (non-fatal): ' . $e->getMessage());
    }
}

/**
 * Lifetime real AI spend for one client — a plain SUM() over ai_usage, the
 * read-side counterpart to pluscities_log_ai_usage() above. "Lifetime" means
 * since 2026-12-29 (when logging started), not since the client's real
 * first page — there's no way to recover cost for calls made before this
 * existed, and this never pretends otherwise.
 *
 * @return array{count:int, cost:float}
 */
function pluscities_client_ai_cost_total(string $client_id): array
{
    $st = pluscities_db()->prepare('SELECT COUNT(*) n, SUM(cost_usd) total FROM ai_usage WHERE client_id = ?');
    $st->execute([$client_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return ['count' => (int) ($row['n'] ?? 0), 'cost' => round((float) ($row['total'] ?? 0), 4)];
}

/**
 * Shared prompt fragment, used by every AI-writer function below — states
 * the page's real primary keyword as the section's required central subject
 * and, if the niche service has any, offers secondary keywords as optional
 * natural mentions only. Standing rule: a page must always read as being
 * about its primary keyword first ([[feedback_seo_primary_keyword_focus]]) —
 * secondary keywords are for incremental search coverage, never allowed to
 * dilute or compete with that focus. Returns '' when $context carries no
 * primary_keyword at all (e.g. a caller that hasn't threaded it through yet)
 * rather than emitting an empty/confusing instruction.
 */
function pluscities_keyword_focus_instruction(array $context): string
{
    $primary = trim((string) ($context['primary_keyword'] ?? ''));
    if ($primary === '') return '';
    // Tightened 2026-12-26 — a live page was found repeating the exact
    // primary-keyword phrase ~75 times across its ~17 blocks (a reviewer's
    // 10-15/page guideline), because "central subject throughout" had no cap
    // on literal repetition. The same pressure also produced an ungrammatical
    // opening sentence ("A failing septic system repair isn't something you
    // can postpone") — forcing the literal phrase into a sentence slot built
    // for the thing that breaks, when the phrase itself already names the fix
    // (repair/cleanup/installation), reads backwards. Both bugs share one
    // cause, so one instruction fixes both: stay on-topic, but say so like a
    // person would, not by repeating the keyword.
    $instruction = " This section's subject is \"$primary\" — stay focused on it throughout, but use "
        . "that exact phrase sparingly: once near the start of the section is usually enough, and "
        . "never more than twice. Everywhere else, refer to it naturally — a shorter form, a pronoun "
        . "(\"it\", \"this\"), or a generic noun that genuinely fits THIS business (e.g. \"the repair\" for "
        . "a home-trades service, \"the procedure\" or \"the treatment\" for a medical/dental one, \"the "
        . "filing\" for a legal one — pick whichever actually matches, never default to a home-repair word "
        . "for a non-home-trades business) the way a real person would talk about it, not a repeated "
        . "keyword. Never force the exact phrase into a sentence where it reads awkwardly or backwards "
        . "(e.g. treating a repair/cleanup/installation-type keyword as if it were the thing that breaks, "
        . "rather than the fix for what breaks) — rephrase naturally instead.";
    $secondary = array_values(array_filter(array_map('trim', (array) ($context['secondary_keywords'] ?? []))));
    if ($secondary) {
        // Tightened 2026-12-22 — real pages were independently stuffing the
        // SAME secondary keyword into multiple unrelated blocks (e.g.
        // "septic tank pumping cost" appearing in both the Permits and
        // Maintenance sections of one page), because every block generates
        // blind to what every other block on the page already wrote and the
        // old wording ("you may naturally work in") gave no real reason to
        // hold back. Default is now none, not "whatever fits" — a real
        // keyword mention should be rare and deliberate, not reflexive.
        $instruction .= " Related terms that may be relevant ELSEWHERE on this page: "
            . implode(', ', $secondary) . " — use NONE of them unless one is genuinely the specific "
            . "subject of THIS section (e.g. only mention a cost-related term in a section actually "
            . "about cost). Most sections should use zero of these. Never use more than one, and "
            . "never let it compete with or dilute the primary keyword's focus.";
    }
    return $instruction;
}

/**
 * Sibling of pluscities_keyword_focus_instruction() — same $context, same
 * call sites, same "empty string when there's nothing to say" contract. Added
 * 2026-12-26 after a live audit found a client's AI-written copy saying "our
 * technicians"/"our team" on a site whose own legal disclaimer (hardcoded in
 * the WP Builder template) says it's a referral service connecting customers
 * to INDEPENDENT providers — a direct, visible contradiction on the same
 * site. $context['business_model'] defaults to 'company' (today's behavior,
 * unchanged) via the two call sites below; only 'referral' adds an
 * instruction at all.
 *
 * Originally hardcoded "homeowners" and "a qualified technician" — written
 * with a home-trades niche in mind but applied to EVERY referral-model
 * niche verbatim. Found live 2026-12-28 on a real dental-practice page: its
 * FAQ called patients "homeowners" and the dentist "a qualified technician"
 * — wrong on both counts for a dental site, and would be equally wrong for
 * lawyer ("clients"), commercial-printing ("customers"), insurance-agency
 * ("clients"), etc. Rewritten to be genuinely niche-neutral — no noun here
 * assumes what kind of business or customer this is.
 */
function pluscities_voice_tone_instruction(array $context): string
{
    if (($context['business_model'] ?? 'company') !== 'referral') return '';
    return " This business connects customers with independent local providers — it does not perform "
        . "the work itself. Never say \"our technicians\", \"our team performs\", \"our crew\", or anything "
        . "implying in-house staff. Use neutral phrasing instead: \"the professional handling this\", \"your "
        . "service provider\", \"the independent provider\", or just describe what gets done without naming "
        . "who does it — never invent a specific job title or role (e.g. never say \"technician\", "
        . "\"specialist\", or similar) unless one is given as a client fact. Also never promise something "
        . "FREE (a free inspection, free assessment, free quote/estimate, free consultation) — that depends "
        . "on whether the independent provider who takes the lead has agreed to it, which this business "
        . "can't guarantee. Describe the same step without the word \"free\" (e.g. \"Assessment\" or "
        . "\"Initial Visit\" instead of \"Free Assessment\") unless a client fact explicitly says pricing/"
        . "cost for that step.";
}

/**
 * The banned-phrases instruction every writer prompt below includes, as its
 * own clearly-marked paragraph — NOT appended as a trailing clause onto an
 * unrelated instruction. Added 2026-12-28: the previous version was a single
 * clause glued onto the end of a 300+ word paragraph about fact-citation
 * rules, with no emphasis or separation — confirmed live, "no downtime"
 * survived two regenerate attempts in a row on the same page, and a
 * fleet-wide scan found 31 live pages across 3 med-spa clients already
 * carrying it. One shared function so this can't quietly drift out of
 * position in one of the three writer functions without the other two, and
 * so a future reader can find the ONE place this rule is worded, not three
 * near-copies. Paired with pluscities_apply_phrase_replacements()
 * (includes/pluscities_validator.php), which deterministically removes any
 * compliance-preset phrase that slips through anyway — this prompt wording
 * is the first layer, not the only one.
 */
function pluscities_banned_phrases_instruction(array $bannedList): string
{
    if (!$bannedList) return '';
    return "\n\nCOMPLIANCE REQUIREMENT — do not use any of these exact words or phrases anywhere in your "
        . "response, under any circumstance: " . implode(', ', $bannedList) . ". This is a hard legal/"
        . "compliance rule, not a style preference — it overrides how natural the sentence would otherwise "
        . "sound. If a sentence would need one of these to make its point, rewrite the sentence instead.\n\n";
}

/**
 * Narrows the "commonly-known industry figure" carve-out that appears just
 * before this call in both pluscities_write_editable_block() and
 * pluscities_write_items_block() — that carve-out exists for genuinely safe
 * generic claims (a typical DURATION, "the procedure takes 10-15 minutes"),
 * but its wording was loose enough that the writer applied it to PRICES too,
 * which have their own separate, zero-tolerance, non-overridable rule
 * (pluscities_check_invented_prices()). Found live 2026-12-28: a med-spa
 * cost_factors fact card with NO real number in it at all ("Pricing is
 * influenced by provider experience, location, demand" — no dollar figure)
 * still got a confident, specific "$200 and $600" invented into the body —
 * exactly the shape of claim this carve-out was (wrongly) read as permitting.
 * One shared function, called from both writer functions, so the scope-down
 * can't drift out of sync between them the way the banned-phrases
 * instruction once did.
 */
function pluscities_price_discipline_instruction(): string
{
    return " That \"commonly-known figure\" allowance above is for a typical DURATION or TIMEFRAME only "
        . "(e.g. \"the procedure typically takes 10-15 minutes\") — it does NOT extend to prices or dollar "
        . "amounts of any kind. Never state a specific price, price range, or dollar figure unless it is "
        . "either copied from the client's own facts above, or comes with its own [[fact_id]] tag from a "
        . "fact in list 1 whose own claim text actually contains that number. If neither source has a real "
        . "number, discuss what influences cost in general terms and state no number at all — this is a "
        . "hard rule with no exception.";
}

/**
 * The standard client-profile facts a spine block may state directly (per
 * spec Section 4's "client profile" allowed source) — one place, so every
 * block that needs them builds the same list the same way.
 */
function pluscities_client_facts_for_writer(array $client, array $niche = []): array
{
    $licenses = array_map(fn($l) => ($l['trade'] ?? '') . ' license ' . ($l['number'] ?? '') . ' (' . ($l['state'] ?? '') . ')', $client['licenses'] ?? []);
    $priceRanges = [];
    foreach ($client['price_ranges'] ?? [] as $range) {
        $priceRanges[] = is_array($range) ? implode(' ', $range) : (string) $range;
    }
    // Found live 2026-12-28: the writer prompt only ever saw the CLIENT's own
    // custom banned_phrases (empty for most clients) — the niche's
    // compliance_preset banned_phrases (e.g. med-spa's "no downtime",
    // "guaranteed results") were only ever checked by the VALIDATOR, after
    // generation. The model had no way to know these were forbidden, so it
    // kept writing "requires no downtime" on a Botox page, failing
    // validation, getting regenerated, and writing it again — prevention
    // and detection were silently reading from two different lists. Merged
    // here so the writer is told up front, same list the validator checks.
    $presetBanned = $niche['compliance_preset']['banned_phrases'] ?? [];
    return [
        'years_in_business' => $client['years_in_business'] ?? null,
        'licenses'          => $licenses ? implode('; ', $licenses) : null,
        'phone'             => $client['identity']['hubs'][0]['phone'] ?? null,
        // Only a client fact when the client actually supplied one — the
        // generic writer prompt already forbids stating anything outside
        // this list, so cost_factors (the one block type that discusses
        // pricing) naturally stays qualitative-only unless real figures
        // exist here; pluscities_check_invented_prices() fails any other
        // dollar amount regardless.
        'price_ranges'      => $priceRanges ? implode('; ', $priceRanges) : null,
        '_banned_phrases'   => array_values(array_unique(array_merge($client['banned_phrases'] ?? [], $presetBanned))),
    ];
}

/** Pulls every [[fact_id]] tag that's actually present in a body of text. */
function pluscities_extract_fact_ids(string $body): array
{
    // Broadened 2026-12-22 — a well-formed-id-only pattern (letters/digits/
    // underscore/hyphen) meant a malformed tag the model wrote (e.g.
    // "[[fact_id: some_topic]]", with a space and colon neither a real fact
    // id nor the model's own real id format ever has) wasn't recognized as
    // a citation attempt AT ALL, so pluscities_find_invented_tag() below
    // never saw it to reject — a real citation-looking string slipped
    // straight through validation and into rendered content. Matching any
    // bracket content means a malformed tag is correctly treated as an
    // invented citation (not in $validIds) instead of invisible to the check.
    preg_match_all('/\[\[([^\[\]]+)\]\]/u', $body, $m);
    return array_values(array_unique(array_map('trim', $m[1])));
}

/**
 * Strips any [[...]] citation tag from rendered text — the one place this
 * happens, reused everywhere a block's body is rendered (previously this
 * exact regex was copy-pasted at 8 separate call sites, the same
 * duplication risk CLAUDE.md's API-module rule warns about applied to
 * regex instead of a service client). Deliberately the SAME broad match as
 * pluscities_extract_fact_ids() above, not the old narrow one — a
 * malformed tag that somehow still reaches render time must never show up
 * as literal bracket text on a live page, defense in depth on top of the
 * validation fix above, not a replacement for it.
 */
function pluscities_strip_fact_tags(string $text): string
{
    return preg_replace('/\s*\[\[[^\[\]]*\]\]/u', '', $text);
}

/**
 * The visible "Source: <a>, <a>" trust-signal line for a block's cited fact
 * ids — de-duped by source (two cited facts from the same page show one
 * link, not two). Empty string if nothing was actually cited. Shared by
 * every block renderer in pluscities_render_block_html() — previously only
 * the generic editable-block branch built this line; the 5 "items"-shaped
 * blocks (why_choose_us/process/how_it_works/common_problems/seasonal_guide)
 * stripped the same [[fact_id]] tags at render but never printed a source
 * line, silently discarding a real citation (e.g. seasonal_guide's "seasons"
 * research) that Google and the reader never saw. Found 2026-12-23 while
 * reviewing the research pipeline for SEO/content-quality, not a new feature.
 */
function pluscities_fact_source_line(array $factIds): string
{
    if (!$factIds) return '';
    $sources = [];
    $st = pluscities_db()->prepare('SELECT source_title, source_url FROM fact_cards WHERE id = ?');
    foreach ($factIds as $fid) {
        $st->execute([$fid]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $key = $row['source_title'] . '|' . $row['source_url'];
            $sources[$key] = $row; // de-duped by source, not by fact
        }
    }
    if (!$sources) return '';
    $parts = [];
    foreach ($sources as $s) {
        $parts[] = '<a href="' . htmlspecialchars($s['source_url']) . '">' . htmlspecialchars($s['source_title']) . '</a>';
    }
    return '<p class="lpc-source">Source: ' . implode(', ', $parts) . '</p>';
}

/**
 * A tag citing a fact that was never offered is a model-invented citation —
 * real failure mode, confirmed in testing (the model fabricated a plausible
 * second fact, with a fake id, rather than leaving it out). Silently
 * stripping the bad tag and keeping the surrounding sentence would leave an
 * ungrounded claim in the rendered prose once the tag disappears at render,
 * exactly what the writer contract exists to prevent — so this is checked as
 * a hard failure, not cleaned up quietly.
 *
 * @return string|null null if every cited tag is valid; otherwise the first invalid id found
 */
function pluscities_find_invented_tag(string $body, array $validIds): ?string
{
    foreach (pluscities_extract_fact_ids($body) as $tag) {
        if (!in_array($tag, $validIds, true)) return $tag;
    }
    return null;
}

/**
 * A real tag can still sit next to a fabricated NUMBER — found live
 * 2026-12-28: the model tagged a real ADA fact card (which only says
 * implants are "popular and effective") but wrote "success rates typically
 * exceeding 95%" right next to the tag, making an invented statistic read
 * as sourced. pluscities_find_invented_tag() only checks that the TAG
 * itself is real; it says nothing about whether the surrounding sentence's
 * claim actually matches. Scoped to percentages and dollar amounts
 * specifically (the two concrete fabrication patterns actually seen) rather
 * than every digit in a sentence, to keep false positives low (a zip code
 * or a plain count like "3 visits" isn't the risk this guards against).
 *
 * @return string|null null if every tagged sentence's numbers check out; otherwise a description of the first mismatch
 */
function pluscities_find_fabricated_number(string $body, array $fact_cards): ?string
{
    $factById = [];
    foreach ($fact_cards as $fc) $factById[$fc['id']] = $fc;

    // A character window around the tag, not a sentence split — confirmed
    // live the model often places a tag as its own trailing fragment right
    // AFTER the sentence it's citing ("...exceeding 95%... [[fc_x]] More
    // text."), which a sentence-boundary split puts in a different
    // "sentence" than the number it's meant to support, missing it
    // entirely. 220 chars back covers a realistic one-to-two-sentence claim
    // before the tag; 40 forward catches a trailing qualifier after it.
    if (!preg_match_all('/\[\[([a-zA-Z0-9_]+)\]\]/', $body, $all, PREG_OFFSET_CAPTURE)) return null;
    foreach ($all[1] as [$tag, $pos]) {
        if (!isset($factById[$tag])) continue; // pluscities_find_invented_tag() already covers this case

        $start = max(0, $pos - 220);
        $window = substr($body, $start, ($pos - $start) + 40);

        preg_match_all('/\d+(?:\.\d+)?%|\$\d[\d,]*(?:\.\d+)?/', $window, $nums);
        if (!$nums[0]) continue;

        $factText = preg_replace('/[,$]/', '', (string) ($factById[$tag]['claim'] ?? '') . ' ' . (string) ($factById[$tag]['quote'] ?? ''));
        foreach ($nums[0] as $num) {
            $digits = preg_replace('/[,$]/', '', $num);
            if (strpos($factText, $digits) === false) {
                return "\"$num\" appears next to [[$tag]] but isn't in that fact's own claim/quote text";
            }
        }
    }
    return null;
}

/**
 * Writes one AI-authored (editable) block, grounded in up to two allowed
 * sources per spec Section 4: fact cards (need a [[fact_id]] tag on every
 * specific claim) and the client's own profile (stated directly, no tag —
 * there's no external source_url to cite, it's the client's own stated fact).
 * General, non-specific statements need neither. $fact_cards may be empty if
 * the block is grounded entirely in client facts (e.g. Hero, which makes no
 * externally-sourced claims at all).
 *
 * @param array $fact_cards   rows from pluscities_fact_card_get_active()
 * @param array $client_facts plain label => value pairs from the client's own
 *              profile (years in business, license, banned phrases to avoid)
 * @param array $context      ['city_label','service_label','business_name']
 * @return array{ok:bool,msg:string,content:?array,fact_ids:array}
 */
/**
 * A real, specific topical anchor per block type for the generic editable
 * writer above — added 2026-12-22 alongside the heading-duplication fix.
 * Before this, every call passed the block's own slug as its "Section
 * topic" (e.g. "Section topic: permits"), which gave the model nothing
 * concrete to write TOWARD, so it kept defaulting back to the one thing it
 * WAS told to focus on — the primary keyword + city — producing the same
 * heading as Hero/Overview/every other under-specified block on the same
 * page. Covers every block_type that currently routes through the generic
 * writer (see pluscities_regenerate_block()'s dispatch); an unlisted type
 * falls back to its own slug with spaces, same as before this existed —
 * never a hard failure, just a softer hint for a new block type.
 */
function pluscities_editable_block_topic_hint(string $block_type): string
{
    $hints = [
        'hero'                  => 'a brief, compelling hook introducing the business for this exact service and city',
        'overview'               => 'a practical, informational explanation of what this specific service actually involves and who typically needs it — NOT a second sales pitch or a repeat of the page\'s opening hook',
        'hazards'                => 'real risks or problems that develop specifically when this need goes unaddressed in this city',
        'neighborhoods'          => 'this specific service, genuinely tied to the real ZIP code(s), landmarks, and/or '
            . 'named neighborhoods provided below as client facts — mention them specifically and explain why THIS '
            . 'service matters for people in that real area, rather than describing the city in general terms. '
            . 'Never assume the audience are homeowners/business owners specifically — this niche might not be '
            . 'home-trades at all (e.g. medical, legal, retail clients)',
        'climate_data'           => 'how this city\'s climate or seasonal weather patterns specifically affect this service',
        'permits'                => 'local permitting or regulatory requirements that apply to this specific type of work in this city',
        'hoa_rules'              => 'homeowner-association rules or considerations relevant to this specific service',
        'utilities'              => 'how this service relates to the city\'s utility providers or infrastructure',
        'cost_factors'           => 'the specific factors that drive price up or down for this exact service — not a sales pitch, just what affects cost. '
            . 'If a cited fact includes an actual number (a price range, percentage, etc.), state that number directly in the '
            . 'text rather than describing cost only in vague terms like "varies" — a real figure is more useful to a reader '
            . 'than a generality, as long as it\'s the exact number the cited fact actually gives',
        // Reworded 2026-12-29 — found live across 2 niches regardless of
        // correct topic mapping (precision-foundation-specialists AND
        // dsi-professional-restoration, 28 real hallucinated-citation
        // events): the old wording ("must actually reference a real
        // external authority, not generic reassurance") explicitly forbade
        // this ONE block type from using the normal "nothing real fits —
        // write it in plain general terms with no attribution" fallback
        // every other block already has above. When the one real cited
        // fact is a technical standard or statistic rather than something
        // that reads naturally as "advice," the model had nowhere safe to
        // go and invented a better-fitting fake citation instead. Now it
        // explicitly points back at the SAME fallback rule instead of
        // blocking it.
        'cited_expert_guidance'  => 'a real finding, standard, or recommendation from the one cited external source provided below — restate what that source actually says and its real-world implication for this service, in plain language. Do not reach for a different-sounding "expert advice" framing than what the cited fact actually supports. If that one real fact genuinely doesn\'t fit what this section needs to say, follow the normal rule above: write it in plain general terms with no attribution rather than invent a better-sounding citation',
        'maintenance'            => 'ongoing upkeep or care the customer can do BETWEEN professional visits for this specific service',
        'before_the_tech_arrives' => 'concrete, immediate safety steps a homeowner should take RIGHT NOW while waiting for help to arrive for this specific service — e.g. how to shut off the relevant utility (water main, breaker), what areas to stay away from, and what to photograph/document for an insurance claim before anything gets cleaned up or moved',
    ];
    return $hints[$block_type] ?? str_replace('_', ' ', $block_type);
}

function pluscities_write_editable_block(string $block_type, string $heading_hint, array $fact_cards, array $client_facts, array $context): array
{
    if (!$fact_cards && !$client_facts) {
        return ['ok' => false, 'msg' => 'No fact cards or client facts to write from.', 'content' => null, 'fact_ids' => []];
    }

    $factList = '';
    foreach ($fact_cards as $fc) {
        $factList .= '- [[' . $fc['id'] . ']]: ' . $fc['claim'] . "\n";
    }
    $bannedList = $client_facts['_banned_phrases'] ?? [];
    $clientFactList = '';
    foreach ($client_facts as $label => $value) {
        if ($label === '_banned_phrases' || $value === '' || $value === null) continue;
        $clientFactList .= "- $label: $value\n";
    }

    $prompt = "Write one short section (heading + 1-2 short paragraphs) for a local-service landing page. "
        . "Section topic: $heading_hint. City: {$context['city_label']}. Service: {$context['service_label']}. "
        . "Business performing the work: {$context['business_name']}. "
        . "This page's main headline already reads \"" . pluscities_title_case((string) ($context['primary_keyword'] ?? $context['service_label'])) . " in {$context['city_label']}\" — "
        . "this section's own heading must be genuinely different and specific to ITS OWN topic above, "
        . "not a restatement of that headline or of what another section on this same page would say. "
        . "That rule is about the TOPIC being different, not about avoiding the primary keyword's words — "
        . "a heading like \"[Service] Cost in [City]\" for a cost section is a different, more specific "
        . "topic than the main headline and should still use the real words, not a vaguer paraphrase."
        . pluscities_keyword_focus_instruction($context)
        . pluscities_voice_tone_instruction($context)
        . (($context['angle'] ?? '') !== '' ? ' Local angle to emphasize for THIS specific service: ' . $context['angle'] . '.' : '')
        . "\n\n"
        . "Two kinds of facts are available, used differently:\n"
        . "1) Externally-sourced facts — EVERY specific claim (a number, a rule, a name, a date, a "
        . "requirement) you state from these must be immediately followed by its [[fact_id]] tag, copied "
        . "exactly as shown:\n$factList\n"
        . "2) The client's own facts about themselves — state these directly, in plain text, NEVER inside "
        . "[[ ]] brackets (that bracket syntax is reserved only for the externally-sourced fact_ids in "
        . "list 1 above, nothing else — do not bracket a license number, a phone number, or any other "
        . "client fact), and reproduce any phone number exactly character-for-character as given — never "
        . "strip or reformat its punctuation. If one of these facts says it's a SAMPLE of a larger real set (e.g. \"all ZIP "
        . "codes in X, including A, B, C\"), keep that framing — never reword it into what reads like "
        . "the complete list, since that changes the actual claim being made:\n$clientFactList\n"
        . "Do not state any specific fact that isn't in one of these two lists — if something relevant "
        . "isn't in either list, leave it out entirely rather than adding a plausible-sounding fact of "
        . "your own. Only tag ids copied exactly from the list above are ever accepted; a tag naming "
        . "anything else fails this generation outright. General, non-specific sentences (e.g. \"our "
        . "technicians can help\") need no tag. This includes a commonly-known industry range or figure "
        . "(e.g. a typical interval or timeframe) — if you mention one, state it in plain text with NO "
        . "bracket tag at all; never invent a tag (of any format, even one that merely LOOKS like a real "
        . "id) for a claim that isn't word-for-word backed by list 1."
        . pluscities_price_discipline_instruction()
        . " The same discipline applies with NO "
        . "tag involved at all: do NOT name any specific agency, organization, standards body, or "
        . "authority anywhere in BODY text — not \"the EPA,\" not a state agency, not an invented-sounding "
        . "trade association, nothing — UNLESS that exact sentence is immediately followed by one of list "
        . "1's [[fact_id]] tags. The HEADING is stricter still: NEVER name a specific agency, organization, "
        . "standards body, or legal code in the heading, even one that IS correctly tagged in the body — "
        . "write \"What Legal Experts Say About X\" / \"What the Law Says About X\" / a plain topical "
        . "heading instead. This is a real, repeated failure mode: confirmed live inventing \"the Texas "
        . "Property Code\" and, on retry, \"the State Bar of Texas\" in a heading where the only tagged "
        . "fact was a general legal-encyclopedia definition naming neither. If none of list 1's facts genuinely fit what this section needs to say, "
        . "write it in plain general terms with no named source at all rather than naming one anyway — "
        . "inventing an attribution in plain prose is just as much a fabrication as inventing a bracket tag. "
        . "When you do name an organization/standards body next to a tagged claim, it must be the one that "
        . "claim's own text actually names (e.g. if the claim mentions \"ICC-ES\" or \"IICRC,\" say that — "
        . "never substitute a different, more familiar-sounding authority the claim never mentions)."
        . pluscities_banned_phrases_instruction($bannedList)
        // The [[fact_id]] in this example is a FORMAT illustration, not literal
        // text to copy — confirmed in testing that with an empty fact list the
        // model sometimes echoes the placeholder itself. Show a format with no
        // bracket at all when there's nothing to cite, so there's no
        // placeholder for it to latch onto.
        . ($fact_cards
            ? "Reply as JSON only, no markdown fences: {\"heading\": \"...\", \"body\": \"... [[an id copied from list 1]] ...\"}"
            : "Reply as JSON only, no markdown fences: {\"heading\": \"...\", \"body\": \"...\"} — the body must not contain the characters [[ or ]] anywhere, there's nothing to cite.");

    $validIds = array_column($fact_cards, 'id');
    // One retry: a model hallucinating a second, plausible-sounding fact is
    // confirmed in testing, not hypothetical — silently stripping the bad tag
    // would leave the surrounding ungrounded sentence in the rendered prose
    // once the tag disappears at render, so this is a hard failure + retry,
    // not a cleanup.
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $res = anthropic_message($prompt, ['max_tokens' => 500]);
        pluscities_log_ai_usage((string) ($context['client_id'] ?? ''), $block_type, $res['usage'] ?? []);
        if (!($res['ok'] ?? false)) {
            return ['ok' => false, 'msg' => $res['error'] ?? 'Writer call failed.', 'content' => null, 'fact_ids' => []];
        }
        $raw  = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $res['text']));
        $json = json_decode(trim($raw), true);
        if (!is_array($json) || empty($json['body'])) {
            return ['ok' => false, 'msg' => 'Writer did not return usable content.', 'content' => null, 'fact_ids' => []];
        }
        $invented = pluscities_find_invented_tag((string) $json['body'], $validIds);
        $fabricatedNumber = $invented === null ? pluscities_find_fabricated_number((string) $json['body'], $fact_cards) : null;
        if ($invented === null && $fabricatedNumber === null) {
            $factIds = array_values(array_intersect(pluscities_extract_fact_ids((string) $json['body']), $validIds));
            return ['ok' => true, 'msg' => '', 'content' => ['heading' => (string) $json['heading'], 'body' => (string) $json['body']], 'fact_ids' => $factIds];
        }
    }
    return $invented !== null
        ? ['ok' => false, 'msg' => 'The writer cited a fact it was never given (' . $invented . ') twice in a row — refusing to accept it rather than silently dropping the claim.', 'content' => null, 'fact_ids' => []]
        : ['ok' => false, 'msg' => 'The writer attached a fabricated number to a real citation twice in a row (' . $fabricatedNumber . ') — refusing to accept it.', 'content' => null, 'fact_ids' => []];
}

/**
 * Writes a block as a list of {heading, body} items, not one heading+body —
 * the fleet's own reference sites render several sections this way (a 3-4
 * column grid of reasons, a numbered list of process steps, a grid of common
 * problems), which needs real discrete items to render, not one paragraph
 * split visually. Same shape/validation pattern as pluscities_write_faq_
 * block() below ("items" instead of "faqs"). $items_instruction is the one
 * thing that differs per block type — what the items ARE (reasons, steps,
 * problems) — everything else (fact-citation rules, retry-on-invented-tag)
 * is shared, so a new items-shaped block type is one new instruction string,
 * not a new writer function.
 */
function pluscities_write_items_block(string $items_instruction, array $fact_cards, array $client_facts, array $context): array
{
    $factList = '';
    foreach ($fact_cards as $fc) $factList .= '- [[' . $fc['id'] . ']]: ' . $fc['claim'] . "\n";
    $clientFactList = '';
    foreach ($client_facts as $label => $value) {
        if ($label === '_banned_phrases' || $value === '' || $value === null) continue;
        $clientFactList .= "- $label: $value\n";
    }
    $bannedList = $client_facts['_banned_phrases'] ?? [];

    $prompt = "$items_instruction "
        . "City: {$context['city_label']}. Service: {$context['service_label']}. Business: {$context['business_name']}."
        . pluscities_keyword_focus_instruction($context)
        . pluscities_voice_tone_instruction($context)
        . (($context['angle'] ?? '') !== '' ? ' Local angle to emphasize for THIS specific service: ' . $context['angle'] . '.' : '')
        . "\n\n"
        . "Two kinds of facts are available, used differently:\n"
        . "1) Externally-sourced facts — EVERY specific claim (a number, a rule, a name, a date, a "
        . "requirement) you state from these must be immediately followed by its [[fact_id]] tag, copied "
        . "exactly as shown:\n$factList\n"
        . "2) The client's own facts about themselves — state these directly, in plain text, NEVER inside "
        . "[[ ]] brackets (that bracket syntax is reserved only for the externally-sourced fact_ids in "
        . "list 1 above, nothing else — do not bracket a license number, a phone number, or any other "
        . "client fact), and reproduce any phone number exactly character-for-character as given — never "
        . "strip or reformat its punctuation. If one of these facts says it's a SAMPLE of a larger real set (e.g. \"all ZIP "
        . "codes in X, including A, B, C\"), keep that framing — never reword it into what reads like "
        . "the complete list, since that changes the actual claim being made:\n$clientFactList\n"
        . "Do not state any specific fact that isn't in one of these two lists — if something relevant "
        . "isn't in either list, leave it out entirely rather than adding a plausible-sounding fact of "
        . "your own. Only tag ids copied exactly from the list above are ever accepted; a tag naming "
        . "anything else fails this generation outright. General, non-specific sentences (e.g. \"our "
        . "technicians can help\") need no tag. This includes a commonly-known industry range or figure "
        . "(e.g. a typical interval or timeframe) — if you mention one, state it in plain text with NO "
        . "bracket tag at all; never invent a tag (of any format, even one that merely LOOKS like a real "
        . "id) for a claim that isn't word-for-word backed by list 1."
        . pluscities_price_discipline_instruction()
        . " The same discipline applies with NO "
        . "tag involved at all: do NOT name any specific agency, organization, standards body, or "
        . "authority anywhere in BODY text — not \"the EPA,\" not a state agency, not an invented-sounding "
        . "trade association, nothing — UNLESS that exact sentence is immediately followed by one of list "
        . "1's [[fact_id]] tags. The HEADING is stricter still: NEVER name a specific agency, organization, "
        . "standards body, or legal code in the heading, even one that IS correctly tagged in the body — "
        . "write \"What Legal Experts Say About X\" / \"What the Law Says About X\" / a plain topical "
        . "heading instead. This is a real, repeated failure mode: confirmed live inventing \"the Texas "
        . "Property Code\" and, on retry, \"the State Bar of Texas\" in a heading where the only tagged "
        . "fact was a general legal-encyclopedia definition naming neither. If none of list 1's facts genuinely fit what this section needs to say, "
        . "write it in plain general terms with no named source at all rather than naming one anyway — "
        . "inventing an attribution in plain prose is just as much a fabrication as inventing a bracket tag. "
        . "When you do name an organization/standards body next to a tagged claim, it must be the one that "
        . "claim's own text actually names (e.g. if the claim mentions \"ICC-ES\" or \"IICRC,\" say that — "
        . "never substitute a different, more familiar-sounding authority the claim never mentions)."
        . pluscities_banned_phrases_instruction($bannedList)
        . ($fact_cards
            ? "Reply as JSON only, no markdown fences: {\"items\": [{\"heading\": \"...\", \"body\": \"... [[an id copied from list 1]] ...\"}]}"
            : "Reply as JSON only, no markdown fences: {\"items\": [{\"heading\": \"...\", \"body\": \"...\"}]} — the body must not contain the characters [[ or ]] anywhere, there's nothing to cite.");

    $validIds = array_column($fact_cards, 'id');
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $res = anthropic_message($prompt, ['max_tokens' => 600]);
        pluscities_log_ai_usage((string) ($context['client_id'] ?? ''), 'items', $res['usage'] ?? []);
        if (!($res['ok'] ?? false)) return ['ok' => false, 'msg' => $res['error'] ?? 'Writer call failed.', 'content' => null, 'fact_ids' => []];
        $raw  = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $res['text']));
        $json = json_decode(trim($raw), true);
        if (!is_array($json) || empty($json['items'])) return ['ok' => false, 'msg' => 'Writer did not return usable content.', 'content' => null, 'fact_ids' => []];

        $invented = null;
        $fabricatedNumber = null;
        foreach ($json['items'] as $item) {
            $invented = pluscities_find_invented_tag((string) ($item['body'] ?? ''), $validIds);
            if ($invented !== null) break;
            $fabricatedNumber = pluscities_find_fabricated_number((string) ($item['body'] ?? ''), $fact_cards);
            if ($fabricatedNumber !== null) break;
        }
        if ($invented === null && $fabricatedNumber === null) {
            $allFactIds = [];
            foreach ($json['items'] as $item) {
                $allFactIds = array_merge($allFactIds, array_intersect(pluscities_extract_fact_ids((string) ($item['body'] ?? '')), $validIds));
            }
            return ['ok' => true, 'msg' => '', 'content' => ['items' => $json['items']], 'fact_ids' => array_values(array_unique($allFactIds))];
        }
    }
    return $invented !== null
        ? ['ok' => false, 'msg' => 'The writer cited a fact it was never given (' . $invented . ') twice in a row — refusing to accept it rather than silently dropping the claim.', 'content' => null, 'fact_ids' => []]
        : ['ok' => false, 'msg' => 'The writer attached a fabricated number to a real citation twice in a row (' . $fabricatedNumber . ') — refusing to accept it.', 'content' => null, 'fact_ids' => []];
}

/**
 * Real, already-fetched city-level data a FAQ answer can state directly, no
 * [[fact_id]] tag needed (same trust level the housing_stock/climate_data
 * blocks already use to state this same data plainly) — added 2026-12-22 to
 * replace FAQ's old hardcoded "must cite a permits fact" requirement, which
 * almost never matched what people actually ask and only ever worked for
 * cities with real permits research (hit-or-miss). Census housing data and
 * NOAA climate charts exist reliably for virtually every US city, which is
 * what makes a question genuinely specific to THIS city rather than generic
 * text with the city name swapped in.
 *
 * @return string[] plain-text real facts; empty array if neither source has
 *   anything cached yet for this city (FAQ still generates fine without it —
 *   same graceful-degrade convention as every other optional input here)
 */
function pluscities_faq_real_data_facts(string $city_id, string $niche_id): array
{
    $facts = [];
    $niche = pluscities_niche_resolved($niche_id);

    // Housing-stock Census data (home value/age/homeownership) used to be
    // included for EVERY niche's FAQ unconditionally — found live 2026-12-28
    // on a real dental-practice page, whose FAQ answered "Raleigh's median
    // home was built in 1996, many residents are replacing older dental
    // work" (a nonsensical stretch, dental care has nothing to do with home
    // age). Gated on the niche's OWN `happy_path_city_blocks` — the same
    // signal the rest of this engine already uses to mean "this data is
    // actually part of this niche's real story" (lawyer/commercial-printing/
    // insurance-agency have it there; dental-practice/med-spa only have
    // housing_stock in their general pool, available but never promoted,
    // which is exactly the niches this bug hit).
    if (in_array('housing_stock', $niche['happy_path_city_blocks'] ?? [], true)) {
        $housing = pluscities_dataset_get($city_id, 'census_acs')['values'] ?? null;
        if ($housing) {
            $parts = [];
            if (!empty($housing['home_value_median'])) $parts[] = 'median home value $' . number_format((float) $housing['home_value_median']);
            if (!empty($housing['year_built_median'])) $parts[] = 'median year built ' . (int) $housing['year_built_median'];
            if (!empty($housing['homeownership_pct'])) $parts[] = 'homeownership rate ' . number_format((float) $housing['homeownership_pct'], 1) . '%';
            if ($parts) $facts[] = 'Real Census housing data for this city: ' . implode(', ', $parts) . '.';
        }
    }

    foreach (($niche['climate_chart_ids'] ?? []) as $chartId) {
        $p = pluscities_climate_chart_paths($city_id, (string) $chartId);
        if (!is_file($p['json'])) continue;
        $meta = json_decode((string) @file_get_contents($p['json']), true);
        if (!empty($meta['alt'])) $facts[] = 'Real NOAA climate data: ' . $meta['alt'];
    }

    return $facts;
}

/**
 * Fact cards for the 'cited_expert_guidance' block — added 2026-12-22. This
 * block was structurally incapable of citing anything real: it has no entry
 * in the driver library, so its city-research fact lookup always resolved to
 * an empty list (confirmed: 258 live blocks platform-wide, 1 real citation).
 * Fixed not by giving it a city-research topic (this kind of guidance — EPA/
 * state agency recommendations — genuinely doesn't vary by city, so forcing
 * per-city research would be pointless busywork, same reasoning that sank
 * seasonal_guide) but by a NICHE-wide fact card (scope='niche', same
 * fact_cards table, just a different scope the function already supports),
 * paired with a service->topic map in the niche blueprint
 * ('cited_expert_guidance_topics') so different service clusters genuinely
 * cite different real facts instead of all 12 services converging on one
 * fact reworded — same "service determines WHICH real thing gets shown"
 * principle climate_chart_service_captions already uses.
 */
function pluscities_expert_guidance_fact_cards(string $niche_id, array $niche, string $service_key): array
{
    $topic = $niche['cited_expert_guidance_topics'][$service_key]
        ?? $niche['cited_expert_guidance_default_topic']
        ?? '';
    if ($topic === '') return [];
    return pluscities_fact_card_get_active('niche', $niche_id, $topic);
}

/**
 * Deterministic subset picker — same real pool, different pages draw a
 * different slice of it, with no randomness (a regenerate of the SAME page
 * must pick the SAME subset, only a different city/service combination
 * picks differently). Returns the whole pool unchanged whenever it's at or
 * under $max — most of these small Ohio towns only have 2-3 real landmarks
 * total, and there's nothing to rotate; forcing a smaller subset there would
 * just be hiding real facts for no reason.
 */
function pluscities_pick_rotating_subset(array $pool, int $max, string $seed_key): array
{
    if (count($pool) <= $max) return $pool;
    $start = crc32($seed_key) % count($pool);
    $picked = [];
    for ($i = 0; $i < $max; $i++) $picked[] = $pool[($start + $i) % count($pool)];
    return $picked;
}

/**
 * Real per-city ZIP/landmark/neighborhood facts for the 'neighborhoods'
 * block — added 2026-12-22 alongside cited_expert_guidance's fix, same
 * underlying problem (a block with no real driver-library-backed source, so
 * it always rendered as generic filler: "whether you're in an established
 * residential area or a newer development..."). Unlike cited_expert_
 * guidance, this data is a property of the CITY, not the niche — Aurora's
 * real ZIP/landmarks are the same no matter which niche's client serves it
 * — so it's a plain dataset (pluscities_dataset_get(), same table as Census/
 * NOAA), not a niche-scoped fact card. Returned as client_facts-shaped
 * label=>value pairs: these are PRECISE strings (a ZIP code, a proper noun)
 * that must render exactly as researched, not be paraphrased by the writer
 * — the client_facts channel already carries that exact guarantee for phone
 * numbers and license numbers all session, reused here rather than building
 * a second, separate "state this verbatim" mechanism.
 *
 * Reads two SEPARATE providers (2026-12-23, replacing the original single
 * 'city_landmarks' row): 'zip_codes' is deterministic government data
 * (admin/infra/lib/zippopotam.php, no SERP/AI involved, never wrong),
 * 'landmarks' is SERP+AI-extracted (pluscities_research_city_landmarks()).
 * Splitting them means a bad landmarks extraction can never taint a ZIP
 * list, and either can be (re)researched independently. The original single
 * row only ever existed for 12 Septic cities (a one-time manual seed, no
 * repeatable research path) — migrated into these two providers rather than
 * kept as a second permanent read path.
 */
function pluscities_local_area_client_facts(string $city_id, string $service_key, string $city_label = ''): array
{
    $zipDs  = pluscities_dataset_get($city_id, 'zip_codes');
    $landDs = pluscities_dataset_get($city_id, 'landmarks');
    $zips          = $zipDs['values']['zip_codes'] ?? [];
    $landmarksAll  = $landDs['values']['landmarks'] ?? [];
    $neighborhoodsAll = $landDs['values']['neighborhoods'] ?? [];
    if (!$zips && !$landmarksAll && !$neighborhoodsAll) return [];

    $seed = $city_id . '|' . $service_key;
    $landmarks = pluscities_pick_rotating_subset($landmarksAll, 3, $seed . '|landmarks');
    $neighborhoods = pluscities_pick_rotating_subset($neighborhoodsAll, 3, $seed . '|neighborhoods');

    $facts = [];
    if ($zips) {
        // Same "all ZIP codes in {City}, including {sample}" phrasing
        // regardless of city size (Scott, 2026-12-22) — not just past a
        // large-city threshold. A small pool's "sample" IS the full list
        // (nothing left to round out), so this degrades naturally: Aurora's
        // one real ZIP reads "all ZIP codes in Aurora, OH, including
        // 44202," Akron's eight read "...including 44301, 44302, 44303,
        // 44304" (a real rotating subset, not the full eight), Dallas's 40+
        // read the same shape. One phrasing, one code path, every city size.
        $sample = pluscities_pick_rotating_subset($zips, 4, $seed . '|zips');
        $cityPhrase = $city_label !== '' ? $city_label : 'this city';
        $facts['ZIP code(s) in this service area'] = "all ZIP codes in $cityPhrase, including " . implode(', ', $sample);
    }
    if ($landmarks) $facts['Real local landmarks in this area'] = implode(', ', $landmarks);
    if ($neighborhoods) $facts['Real named neighborhoods in this area'] = implode(', ', $neighborhoods);
    return $facts;
}

/**
 * Writes the FAQ spine block — a list of {question, answer, fact_ids}, not
 * heading+body, since its schema (FAQPage JSON-LD) needs discrete Q&A pairs.
 * Grounded in whatever real data is available: Census/NOAA facts
 * ($real_data_facts, reliable for nearly every city) first, externally-
 * sourced research fact cards second (only when genuinely relevant — no
 * longer a forced requirement, see pluscities_faq_real_data_facts()'s own
 * comment for why that forcing was removed).
 */
function pluscities_write_faq_block(array $fact_cards, array $client_facts, array $context, array $real_data_facts = []): array
{
    $factList = '';
    foreach ($fact_cards as $fc) $factList .= '- [[' . $fc['id'] . ']]: ' . $fc['claim'] . "\n";
    $clientFactList = '';
    foreach ($client_facts as $label => $value) {
        if ($label === '_banned_phrases' || $value === '' || $value === null) continue;
        $clientFactList .= "- $label: $value\n";
    }
    $bannedList = $client_facts['_banned_phrases'] ?? [];
    // Real Census/NOAA data already on this page (housing_stock, the climate
    // charts) — added 2026-12-22 to replace the old hardcoded "must cite a
    // permits fact" requirement, which almost never matched what people
    // actually ask (pumping frequency, cost, warning signs have nothing to
    // do with permits) and left every real FAQ ungrounded regardless of
    // research coverage. These numbers exist reliably for virtually every
    // US city (unlike SERP-researched permits facts, which only succeed for
    // some), so leaning on them is what makes a question genuinely specific
    // to THIS city instead of generic text with the city name swapped in.
    $realDataList = $real_data_facts ? "- " . implode("\n- ", $real_data_facts) . "\n" : '';
    // Skip this whole instruction when there's genuinely nothing real to
    // offer (e.g. a niche with no happy-path housing data and no climate
    // charts, like dental-practice) — found live 2026-12-28: even with an
    // empty $realDataList, the example phrase below ("housing age affect
    // this service") still nudged the model toward inventing a housing-age
    // angle out of nothing for a niche it has zero relevance to, rather
    // than being read as "no real data available, skip this."
    $realDataInstruction = $real_data_facts
        ? "Real city-specific data already on this page — state this directly in plain text, NEVER "
            . "inside [[ ]] brackets, and use at least one of these where it genuinely fits a question "
            . "(e.g. how local rainfall/freeze patterns or housing age affect this service):\n$realDataList\n"
        : '';

    $prompt = "Write 3 short FAQ question/answer pairs for a local-service landing page. "
        . "City: {$context['city_label']}. Service: {$context['service_label']}. Business: {$context['business_name']}."
        . pluscities_keyword_focus_instruction($context)
        . pluscities_voice_tone_instruction($context) . "\n\n"
        . "These questions must read as genuinely specific to THIS city and THIS service — not generic "
        . "text that could apply to any city or any service with just the name swapped in. This page "
        . "already has dedicated sections covering cost factors, the step-by-step process, and common "
        . "warning signs in depth — do NOT re-answer those same topics here; ask about things only an "
        . "FAQ naturally covers well instead (licensing/credentials, service area or response time, "
        . "permits when real data supports it, guarantees, scheduling/payment).\n\n"
        . $realDataInstruction
        . "Externally-sourced facts you may ALSO cite if one is genuinely relevant — tag the claim with "
        . "its [[fact_id]], copied exactly:\n$factList\n"
        . "The client's own facts, stated directly in plain text, NEVER inside [[ ]] brackets (that "
        . "bracket syntax is reserved only for the externally-sourced fact_ids in the list above, nothing "
        . "else — do not bracket a license number, a phone number, a client fact's label, or any other "
        . "client fact), and reproduce any phone number exactly character-for-character as given — never "
        . "strip or reformat its punctuation:\n$clientFactList\n"
        . "Never state a specific fact that isn't in one of these lists — if nothing relevant is "
        . "available, leave it out rather than adding a plausible-sounding fact of your own. Only tag "
        . "ids copied exactly from the externally-sourced list are ever accepted; any other tag, or a "
        . "tag on a real-data or client fact, fails this generation outright."
        . pluscities_banned_phrases_instruction($bannedList)
        . "Reply as JSON only, no markdown fences: {\"faqs\": [{\"question\": \"...\", \"answer\": \"...\"}]} — "
        . "only include a [[fact_id]] tag in an answer that actually cites one of the externally-sourced "
        . "facts above, never in an answer using real data or client facts.";

    $validIds = array_column($fact_cards, 'id');
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $res = anthropic_message($prompt, ['max_tokens' => 600]);
        pluscities_log_ai_usage((string) ($context['client_id'] ?? ''), 'faq', $res['usage'] ?? []);
        if (!($res['ok'] ?? false)) return ['ok' => false, 'msg' => $res['error'] ?? 'Writer call failed.', 'content' => null, 'fact_ids' => []];
        $raw  = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $res['text']));
        $json = json_decode(trim($raw), true);
        if (!is_array($json) || empty($json['faqs'])) return ['ok' => false, 'msg' => 'Writer did not return usable FAQ content.', 'content' => null, 'fact_ids' => []];

        $invented = null;
        $fabricatedNumber = null;
        foreach ($json['faqs'] as $faq) {
            $invented = pluscities_find_invented_tag((string) ($faq['answer'] ?? ''), $validIds);
            if ($invented !== null) break;
            $fabricatedNumber = pluscities_find_fabricated_number((string) ($faq['answer'] ?? ''), $fact_cards);
            if ($fabricatedNumber !== null) break;
        }
        if ($invented === null && $fabricatedNumber === null) {
            $allFactIds = [];
            foreach ($json['faqs'] as $faq) {
                $allFactIds = array_merge($allFactIds, array_intersect(pluscities_extract_fact_ids((string) ($faq['answer'] ?? '')), $validIds));
            }
            return ['ok' => true, 'msg' => '', 'content' => ['faqs' => $json['faqs']], 'fact_ids' => array_values(array_unique($allFactIds))];
        }
    }
    return $invented !== null
        ? ['ok' => false, 'msg' => 'The writer cited a fact it was never given (' . $invented . ') twice in a row — refusing to accept it rather than silently dropping the claim.', 'content' => null, 'fact_ids' => []]
        : ['ok' => false, 'msg' => 'The writer attached a fabricated number to a real citation twice in a row (' . $fabricatedNumber . ') — refusing to accept it.', 'content' => null, 'fact_ids' => []];
}

/**
 * Service area + links — Automatic, not AI-written at all: it's purely
 * structural data (drive time, internal links), with no specific claim that
 * isn't already a client-profile/page-record fact, so there's nothing for a
 * model to add. Per spec Section 5's spine description.
 */
function pluscities_write_service_area_block(array $client, array $page, array $niche): array
{
    $target = null;
    foreach ($client['target_cities'] ?? [] as $tc) {
        if (($tc['city_id'] ?? '') === $page['city_id']) { $target = $tc; break; }
    }
    $hub = $client['identity']['hubs'][0] ?? [];
    // Per-client, configurable — never hardcoded, per spec Section 5/15 (the
    // existing WP plugin already has this as lpc_base_path; fixing it
    // platform-wide here would be a real regression from what agencies can
    // already do today).
    $basePath = '/' . trim($client['url_base_path'] ?? 'service-area', '/') . '/';

    // Real label, not the raw slug — found live 2026-12-27 showing literally
    // "water-damage-restoration in Colorado Springs, CO" as link text on a
    // real page. $svcLabels falls back to the slug only if a service was
    // somehow removed from the niche's own list since the client picked it.
    $svcLabels = [];
    foreach ($niche['services'] ?? [] as $svc) { $svcLabels[$svc['slug']] = $svc['label'] ?? $svc['slug']; }
    // Real stored slugs for THIS city, not a hand-built path — found live
    // 2026-12-28, same SEO review that caught the breadcrumb bug: this used
    // to hand-build {base}/{city}/{service}/, the old nested pattern, broken
    // on every page platform-wide since the URL pattern changed to flat.
    // pluscities_city_page_slugs() is the single source of truth (the slug
    // a page was actually resolved into at creation) — using it also means
    // a service the client offers but that has no page built yet for this
    // city is simply absent from the map, so it naturally stops being
    // linked instead of 404ing for an unrelated reason.
    $cityPageSlugs = pluscities_city_page_slugs((string) ($client['client_id'] ?? ''), $page['city_id']);
    $otherServiceLinks = [];
    foreach ($client['services'] ?? [] as $svcSlug) {
        if ($svcSlug === $page['service_key']) continue;
        if (!isset($cityPageSlugs[$svcSlug])) continue;
        $otherServiceLinks[] = ['label' => $svcLabels[$svcSlug] ?? $svcSlug, 'url' => $cityPageSlugs[$svcSlug]];
    }

    return ['ok' => true, 'msg' => '', 'content' => [
        'drive_minutes'   => $target['drive_minutes'] ?? null,
        'hub_address'     => $hub['address'] ?? '',
        // 'main_service_url' removed 2026-12-28 -- confirmed via a live SEO
        // review across both med-spa clients: this always pointed at
        // https://{domain}/{service_key}/, a page type that has NEVER
        // existed anywhere in this engine (every page is a specific
        // city+service combo, no generic "about this service" page) --
        // "More About This Service" 404'd on literally every page, every
        // client, every time it was checked. No real target to point to
        // instead, so the link is just gone rather than kept dead.
        'other_services_this_city' => $otherServiceLinks,
        'service_area_url' => $basePath,
    ], 'fact_ids' => []];
}

/**
 * Hero for a nearby-city page on a client with a real core location
 * (office mode — uploads/convo/OFFICE_MODE_SPEC_FINAL.md) — Automatic, not
 * AI-written at all, same discipline as pluscities_write_service_area_block()
 * above: the one real number this needs (drive time) already lives on the
 * client's own target_cities record, so there's nothing for a model to
 * invent. Tone splits at 20 minutes — casual/"easy to fit in" under that,
 * "clients make the trip" framing beyond it — same distinction a real
 * competitor's own near-city pages draw between a close suburb and a
 * farther one (confirmed live, 2026-12-29, reviewing leuniqueskin.com's
 * near-Grapevine vs. near-Dallas pages). Only ever used when
 * pluscities_resolve_spine_block_type() picks 'hero_nearby' for this page —
 * never called directly from a travel client or a core-city page.
 */
/**
 * "15 minutes" / "1 hour 45 minutes" / "4 hours" — plain duration phrasing,
 * no leading qualifier word (the caller supplies "Just"/"About" so there's
 * one place deciding that tone, not two). Added 2026-12-29: found live
 * testing real drive-time data for lumina-med-spa (Corpus Christi is
 * genuinely ~225 minutes from the Galveston office) that the original
 * "$driveMinutes minutes" literal would have rendered as the absurd-sounding
 * "About 225 minutes" — real data exposed a real wording gap before any
 * page actually shipped with it.
 */
function pluscities_format_drive_time(int $minutes): string
{
    if ($minutes < 60) return "$minutes minutes";
    $hours = intdiv($minutes, 60);
    $rem = $minutes % 60;
    if ($rem < 15) return $hours === 1 ? '1 hour' : "$hours hours";
    return $hours === 1 ? "1 hour $rem minutes" : "$hours hours $rem minutes";
}

function pluscities_write_hero_nearby_block(array $client, array $page, array $niche): array
{
    $target = null;
    foreach ($client['target_cities'] ?? [] as $tc) {
        if (($tc['city_id'] ?? '') === $page['city_id']) { $target = $tc; break; }
    }
    $driveMinutes = $target['drive_minutes'] ?? null;

    $primaryKeyword = $page['service_key'];
    foreach ($niche['services'] ?? [] as $svc) {
        if (($svc['slug'] ?? '') === $page['service_key']) {
            $primaryKeyword = trim((string) ($svc['primary_keyword'] ?? '')) ?: $svc['slug'];
            break;
        }
    }

    $cityLabel     = pluscities_city_label($page['city_id']);
    $coreCityLabel = pluscities_city_label((string) ($client['core_city_id'] ?? ''));
    $heading       = pluscities_title_case($primaryKeyword) . ' Near ' . $cityLabel;
    // Bare city name, no state — the state's already established once in the
    // drive-time sentence below; repeating "City, ST's" in a possessive reads
    // awkwardly ("Aumsville, OR's community"), so the second sentence uses
    // just the plain name.
    $cityNameOnly     = pluscities_title_case(pluscities_split_city_state($page['city_id'])['city']);
    $coreCityNameOnly = pluscities_title_case(pluscities_split_city_state((string) ($client['core_city_id'] ?? ''))['city']);

    if ($driveMinutes !== null && (int) $driveMinutes <= 20) {
        $body = 'Just ' . pluscities_format_drive_time((int) $driveMinutes) . " from $cityLabel, our $coreCityLabel location makes $primaryKeyword easy to fit into your day.";
    } elseif ($driveMinutes !== null) {
        $body = 'About ' . pluscities_format_drive_time((int) $driveMinutes) . " from $cityLabel, clients regularly make the trip to our $coreCityLabel location for $primaryKeyword.";
    } else {
        // No drive_minutes on file for this city yet — still a real,
        // honest sentence, just without a number we don't actually have.
        $body = "Our $coreCityLabel location proudly serves $cityLabel for $primaryKeyword.";
    }

    // Second sentence, added 2026-12-29 per Scott's "needs some good Google
    // ranking context" — a bare drive-time sentence is the same shape on
    // every city page, differing only by the city name swapped in; that's
    // real thin-template risk at scale. This city's actual population
    // (genuinely different on every page, unlike the drive-time tone which
    // repeats across the ~20-min tier) closes that gap with zero AI/
    // invention. Deliberately does NOT name other services — Scott's call:
    // "keep it focused on the primary keyword," since cross-selling 2-3
    // other treatments on a page whose whole point is ranking for ONE
    // service dilutes exactly the focus that's supposed to win it.
    $population = null;
    if (function_exists('infra_city_get')) {
        $cityRow = infra_city_get($page['city_id']);
        $population = $cityRow['population'] ?? null;
    }
    if ($population) {
        $body .= " $cityNameOnly's community of about " . number_format((int) $population)
            . " residents is part of the greater $coreCityNameOnly area we're proud to serve.";
    }

    // Real address, Maps-linked "Get Directions" — added 2026-12-29 per a
    // real competitor's own near-city page (leuniqueskin.com), which shows
    // the real address with a direct Maps link rather than just a phone
    // number. No new data or dependency: the address already lives on the
    // client record, and a plain Google Maps search URL lets Maps itself
    // compute the actual route on the visitor's device — never a turn-by-
    // turn direction we'd have to invent or maintain.
    $hub = $client['identity']['hubs'][0] ?? [];
    $hubAddress = (string) ($hub['address'] ?? '');

    return ['ok' => true, 'msg' => '', 'content' => [
        'heading' => $heading,
        'body' => $body,
        'drive_minutes' => $driveMinutes,
        'hub_address' => $hubAddress,
    ], 'fact_ids' => []];
}

/**
 * Writes the niche data table block — Automatic, and unlike every other
 * automatic block, not per-city at all: the niche blueprint's own
 * niche_table (editorially authored once, shared by every client/city in the
 * niche, same "research once, reuse everywhere" pattern as image_slots) IS
 * the content. No AI call — there's no per-page variation to write, just the
 * niche's current table.
 */
function pluscities_write_niche_data_table_block(array $niche): array
{
    $table = $niche['niche_table'] ?? null;
    if (!$table || empty($table['rows'])) {
        return ['ok' => false, 'msg' => 'No reference table is set up for this niche yet.', 'content' => null, 'fact_ids' => []];
    }
    return ['ok' => true, 'msg' => '', 'content' => [
        'title'   => $table['title'] ?? '',
        'columns' => $table['columns'] ?? [],
        'rows'    => $table['rows'],
    ], 'fact_ids' => []];
}

/**
 * Renders the trust bar strip, spec-adjacent polish matching the fleet's own
 * reference sites' hero-adjacent checkmark row. Niche-level content
 * (generically true for any real client in the niche, e.g. "Licensed &
 * Insured") — never a specific number like years-in-business or a review
 * count, since those vary per client and this one bar is shared by every
 * client in the niche.
 *
 * $client, added 2026-12-26, is used only to DROP items that "generically
 * true for any client" turns out not to actually be for every client:
 * - A "licensed"/"insured"-type claim is the business's own claim about
 *   itself — wrong on a referral-model client (business_model=referral),
 *   where independent providers hold the license, not the site itself. Found
 *   live on a real client: a "Licensed & Insured" badge sitting directly
 *   above a footer disclaimer saying the site is a referral service.
 * - A "reviews"-type claim with zero real reviews on file is an empty
 *   promise, not a fact — found live on the same client (zero rows in
 *   reviews_by_city across every city).
 * - Broadened 2026-12-27 past just licensed/insured: a referral site also
 *   can't promise a WARRANTY, a GUARANTEE, "engineer-backed" work, a
 *   certification, or a FREE service visit (inspection/consultation/review)
 *   — any commitment that depends on which independent provider actually
 *   takes the lead, same root problem as licensed/insured. Found live on a
 *   different referral client's trust bar ("Engineer-Backed Repairs",
 *   "Transferable Warranty", "Free Foundation Inspection") that the original
 *   licensed/insured-only filter didn't catch; the same "Free ___" pattern
 *   also exists in 3 other niches' trust bars (insurance-agency, lawyer,
 *   med-spa), so this isn't specific to one niche's wording.
 * - Broadened again same day for med-spa's own build-out: "FDA-Approved
 *   Treatments" is the same class of claim (a specific provider's device/
 *   treatment regulatory status, not something the referral site itself can
 *   vouch for) but didn't match any existing keyword.
 * Every other item (niche-wide, not a claim about THIS business specifically
 * — "Rapid Emergency Response", "Locally Owned & Operated") is untouched;
 * $client === null (the two admin-preview callers that don't have one handy)
 * falls back to the old unconditional behavior.
 */
function pluscities_render_trust_bar(array $items, ?array $client = null): string
{
    if ($client !== null) {
        $isReferral = ($client['business_model'] ?? 'company') === 'referral';
        $hasReviews = false;
        foreach (($client['reviews_by_city'] ?? []) as $cityReviews) {
            if (!empty($cityReviews)) { $hasReviews = true; break; }
        }
        $referralUnsafe = ['licens', 'insur', 'warrant', 'guarant', 'engineer', 'certif', 'free ', 'fda'];
        $items = array_values(array_filter($items, function ($item) use ($isReferral, $hasReviews, $referralUnsafe) {
            $lower = strtolower($item);
            if ($isReferral) {
                foreach ($referralUnsafe as $kw) if (str_contains($lower, $kw)) return false;
            }
            if (!$hasReviews && str_contains($lower, 'review')) return false;
            return true;
        }));
    }
    if (!$items) return '';
    $html = '<div class="lpc-trust-bar lpc-fullbleed"><div class="lpc-band-inner"><ul>';
    foreach ($items as $item) {
        $html .= '<li>&#10003; ' . htmlspecialchars($item) . '</li>';
    }
    return $html . '</ul></div></div>';
}

/**
 * "Homeowner Safety Toolkit" — 3-of-5 trust/verification org cards, ported
 * from plugins/safety_toolkit/plugin.php (the OLD site-building system,
 * proven on the fleet's own reference sites — Wren/Bailey/Gann all have
 * this exact section). Same algorithm as the original: deterministic per
 * CLIENT DOMAIN (not random, not per-page) via a crc32-seeded sort, so a
 * given client always shows the same 3 of their niche's 5 — stable across
 * rebuilds/re-renders, no state to store. Zero AI writing — niche-level
 * furniture like trust_bar/cta_band, not a pickable page block.
 */
function pluscities_render_safety_toolkit(array $niche, string $domain): string
{
    $items = $niche['safety_toolkit_items'] ?? [];
    if (!$items) return '';

    $domain = strtolower(trim($domain));
    usort($items, function ($a, $b) use ($domain) {
        $ka = crc32('safety-toolkit|' . $domain . '|' . ($a['id'] ?? $a['heading'] ?? ''));
        $kb = crc32('safety-toolkit|' . $domain . '|' . ($b['id'] ?? $b['heading'] ?? ''));
        return $ka <=> $kb;
    });
    $picked = array_slice($items, 0, 3);

    $html = '<section class="lpc-safety-toolkit lpc-fullbleed"><div class="lpc-band-inner">'
        . '<p class="lpc-eyebrow">Safety Toolkit</p>'
        . '<h2>Before You Hire, Check This</h2>'
        . '<div class="lpc-safety-toolkit-grid">';
    foreach ($picked as $org) {
        // Icon is trusted niche-authored SVG (same trust level as every other
        // niche-blueprint field), not user input — not escaped, same as the
        // old plugin's own handling.
        $html .= '<div><div class="lpc-safety-toolkit-icon">' . ($org['icon'] ?? '') . '</div>'
            . '<h3 class="lpc-item-heading">' . htmlspecialchars((string) ($org['heading'] ?? '')) . '</h3>'
            . '<p>' . htmlspecialchars((string) ($org['text'] ?? '')) . '</p>';
        if (!empty($org['link'])) {
            $html .= '<a class="lpc-safety-toolkit-button" href="' . htmlspecialchars($org['link']) . '" target="_blank" rel="noopener noreferrer">'
                . htmlspecialchars((string) ($org['btn_text'] ?? 'Learn More')) . '</a>';
        }
        $html .= '</div>';
    }
    return $html . '</div></div></section>';
}

/** Mid-page CTA band — solid dark band, bold headline, pill-shaped call
 *  button. Fixed position (right before the FAQ block) rather than a rhythm
 *  engine deciding placement — matches the fleet's own reference sites. */
function pluscities_render_cta_band(array $client): string
{
    $business = htmlspecialchars((string) ($client['identity']['business_name'] ?? ''));
    $phone    = $client['identity']['hubs'][0]['phone'] ?? '';
    if ($phone === '') return '';
    $telHref  = preg_replace('/[^0-9+]/', '', $phone);
    return '<section class="lpc-cta-band lpc-fullbleed"><div class="lpc-band-inner"><h2>Need ' . $business . '? Get fast, professional help.</h2>'
        . '<a class="lpc-cta-band-button" href="tel:' . htmlspecialchars($telHref) . '">Call Now &mdash; ' . htmlspecialchars($phone) . '</a></div></section>';
}

/**
 * Mirrors what WordPress's wpautop()/wp_kses_post() did for the old hub page's
 * Top/Bottom text fields, without needing WordPress: a blank line marks a real
 * paragraph break, a single newline becomes <br>, and a line containing only
 * "&nbsp;" is a deliberate spacer (real visible height) rather than collapsing
 * to nothing the way a genuinely blank line does. Runs through
 * sanitize_rich_html() first since this is admin-typed HTML, same trust level
 * as the Custom HTML city format.
 */
function pluscities_hub_format_text(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $clean = sanitize_rich_html($raw);

    $html = '';
    foreach (preg_split('/\n\s*\n/', $clean) as $chunk) {
        $chunk = trim($chunk);
        if ($chunk === '') continue;
        if (strcasecmp($chunk, '&nbsp;') === 0) {
            $html .= '<p>&nbsp;</p>';
        } elseif (preg_match('/^<(h2|h3|ul|ol|blockquote)\b/i', $chunk)) {
            // Already a block-level element the admin typed on purpose —
            // don't nest it inside a <p>.
            $html .= $chunk;
        } else {
            $html .= '<p>' . nl2br($chunk) . '</p>';
        }
    }
    return $html;
}

/**
 * 10 real spacer lines, blank-line-separated so each becomes its own
 * <p>&nbsp;</p> under pluscities_hub_format_text(). A genuinely blank footer
 * has no visible height on the live page, so this is the runtime default for
 * every client that hasn't typed footer text of its own — not just a
 * one-time prefill at client creation.
 */
function pluscities_hub_default_footer_text(): string
{
    return implode("\n\n", array_fill(0, 10, '&nbsp;'));
}

/**
 * <h2>Service Area</h2> is this page's one and only heading — there's no
 * separate page-level <h1> (admin/pluscities_sync.php deliberately doesn't
 * print one). A spacer line above and below gives it real breathing room on
 * the live page without the admin having to add that themselves. Same
 * runtime-default pattern as pluscities_hub_default_footer_text() — applies
 * to every client with no top text of its own, pre-filled into the editable
 * textarea rather than just an invisible fallback, so it's a real starting
 * point to edit, not a hidden assumption.
 */
function pluscities_hub_default_top_text(): string
{
    return implode("\n\n", [
        '&nbsp;',
        '<h2>Service Area</h2>',
        '{{business_name}} proudly serves the following areas:',
        '&nbsp;',
    ]);
}

/** The ready-made "<ul><li><a>" service-links list for one city — shared by
 *  every built-in City Area Format AND the Custom Layout engine's
 *  {{services}} token, so there is exactly one place that decides what a
 *  service link actually looks like. */
function pluscities_hub_services_list_html(array $cityPages, array $serviceLabels): string
{
    $links = [];
    foreach ($cityPages as $p) {
        $label = $serviceLabels[$p['service_key']] ?? $p['service_key'];
        $links[] = '<a href="' . htmlspecialchars($p['slug']) . '">' . htmlspecialchars($label) . '</a>';
    }
    return '<ul><li>' . implode('</li><li>', $links) . '</li></ul>';
}

/** One city's card/row, in whichever City Area Format is active. Shared by
 *  the flat (no-locations) render and the grouped-by-location render below,
 *  so the two can never silently drift apart on a format's actual markup. */
function pluscities_render_hub_city_block(string $cityId, array $cityPages, string $cityFormat, string $cityFormatCustom, array $serviceLabels): string
{
    $cityLabel = htmlspecialchars(pluscities_city_label($cityId));
    $links = [];
    foreach ($cityPages as $p) {
        $label = $serviceLabels[$p['service_key']] ?? $p['service_key'];
        $links[] = '<a href="' . htmlspecialchars($p['slug']) . '">' . htmlspecialchars($label) . '</a>';
    }
    $servicesList = pluscities_hub_services_list_html($cityPages, $serviceLabels);

    switch ($cityFormat) {
        case 'compact':
            return '<div class="lpc-hub-compact-row"><span class="lpc-hub-compact-city">' . $cityLabel
                . '</span><span class="lpc-hub-compact-services">' . implode(' &nbsp;&middot;&nbsp; ', $links) . '</span></div>';
        case 'detailed':
            $count = count($cityPages);
            return '<div class="lpc-hub-card"><h3>' . $cityLabel . '</h3>'
                . '<p class="lpc-hub-card-count">' . $count . ' service' . ($count === 1 ? '' : 's') . ' available</p>'
                . $servicesList . '</div>';
        case 'custom':
            $filled = str_replace(['{{city}}', '{{services}}'], [$cityLabel, $servicesList], $cityFormatCustom);
            return '<div class="lpc-hub-custom">' . $filled . '</div>';
        default: // simple
            return '<div class="lpc-hub-card"><h3>' . $cityLabel . '</h3>' . $servicesList . '</div>';
    }
}

/** The grid/compact-list wrapper around a given ordered subset of city ids —
 *  a subset so the grouped-by-location render can call this once per
 *  location, passing just that location's cities, instead of every city. */
function pluscities_render_hub_city_grid(array $cityIds, array $byCity, string $cityFormat, string $cityFormatCustom, array $serviceLabels): string
{
    $html = $cityFormat === 'compact' ? '<div class="lpc-hub-compact-list">' : '<div class="lpc-hub-grid">';
    foreach ($cityIds as $cityId) {
        $html .= pluscities_render_hub_city_block($cityId, $byCity[$cityId], $cityFormat, $cityFormatCustom, $serviceLabels);
    }
    return $html . '</div>';
}

/**
 * Custom Layout engine (added 2026-12-05) — lets an agency write their own
 * HTML for the Service Area Page body, using loop shortcodes instead of
 * being limited to one of the built-in City Area Formats. Deliberately a
 * small, bounded template language, not a general one: exactly two loop
 * tags (location_loop, city_loop, each with a matching {{/tag}} close) plus
 * a handful of plain tokens — no conditionals, no arbitrary expressions, no
 * script execution. That's enough to control structure/layout fully while
 * staying inside the "thin plugin, server renders everything" design (see
 * the Plug-in tab) — nothing here ever reaches a client's WordPress site as
 * anything but plain HTML.
 *
 * Finds the FIRST top-level `{{$tag}}...{{/$tag}}` pair in $template,
 * correctly skipping past any NESTED pair with the same tag name (depth-
 * counted, not a naive first-open/first-close match), and calls $fillFn once
 * per item in $items with that pair's inner template. Repeats for every
 * further occurrence of the same tag later in $template. A tag opened but
 * never closed is the one malformed case this has to survive without
 * crashing the page: everything from that unclosed tag onward is appended
 * back literally, same spirit as the existing "blank Custom HTML falls back
 * to Simple List" safety net on the per-city format above.
 */
function pluscities_hub_expand_loop(string $template, string $tag, array $items, callable $fillFn): string
{
    $openTag  = '{{' . $tag . '}}';
    $closeTag = '{{/' . $tag . '}}';
    $result = '';
    $pos = 0;
    while (($start = strpos($template, $openTag, $pos)) !== false) {
        $result .= substr($template, $pos, $start - $pos);
        $cursor = $start + strlen($openTag);
        $depth = 1;
        while ($depth > 0) {
            $nextOpen  = strpos($template, $openTag, $cursor);
            $nextClose = strpos($template, $closeTag, $cursor);
            if ($nextClose === false) {
                // Unclosed — nothing safe to loop over past this point. Keep
                // everything from the opening tag onward as literal text
                // rather than silently dropping the rest of the page.
                return $result . substr($template, $start);
            }
            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $depth++;
                $cursor = $nextOpen + strlen($openTag);
            } else {
                $depth--;
                $cursor = $nextClose + strlen($closeTag);
            }
        }
        $innerStart = $start + strlen($openTag);
        $inner = substr($template, $innerStart, $cursor - strlen($closeTag) - $innerStart);
        $i = 0;
        foreach ($items as $item) {
            // $i passed as a 3rd arg — ignored by closures that don't declare
            // it (e.g. city_loop/service_loop), used by location_loop below
            // for {{location_index}} (map-pin colors, alternating styles).
            $result .= $fillFn($item, $inner, $i);
            $i++;
        }
        $pos = $cursor;
    }
    return $result . substr($template, $pos);
}

/** Expands {{city_loop}}...{{/city_loop}} over exactly the given city ids —
 *  ALL of them for a flat/top-level loop, or just one location's cities when
 *  called from inside {{location_loop}} below. Inside the loop:
 *  {{city}}, {{services}} (the same ready-made list every built-in format
 *  uses), {{city_lat}}/{{city_lng}} (real coordinates, same `cities` table
 *  lookup pluscities_city_label() itself already relies on — added
 *  2026-12-05 for a map example; plain numbers, not escaped, since they're
 *  never placed as HTML text, only JS/attribute numeric literals), and a
 *  nested {{service_loop}}...{{/service_loop}} for anyone who wants to
 *  restyle individual service links from scratch rather than take the
 *  pre-built list. */
function pluscities_hub_render_city_loop(string $template, array $cityIds, array $byCity, array $serviceLabels): string
{
    return pluscities_hub_expand_loop($template, 'city_loop', $cityIds, function ($cityId, $inner) use ($byCity, $serviceLabels) {
        $cityPages = $byCity[$cityId] ?? [];
        $withServiceLoop = pluscities_hub_expand_loop($inner, 'service_loop', $cityPages, function ($page, $svcInner) use ($serviceLabels) {
            $label = $serviceLabels[$page['service_key']] ?? $page['service_key'];
            return str_replace(
                ['{{service_name}}', '{{service_url}}'],
                [htmlspecialchars($label), htmlspecialchars($page['slug'])],
                $svcInner
            );
        });
        $cityRecord = function_exists('infra_city_get') ? infra_city_get($cityId) : null;
        return str_replace(
            ['{{city}}', '{{services}}', '{{city_lat}}', '{{city_lng}}'],
            [
                htmlspecialchars(pluscities_city_label($cityId)),
                pluscities_hub_services_list_html($cityPages, $serviceLabels),
                (string) ($cityRecord['lat'] ?? ''),
                (string) ($cityRecord['lng'] ?? ''),
            ],
            $withServiceLoop
        );
    });
}

/** Expands {{location_loop}}...{{/location_loop}}, each iteration getting
 *  {{location_name}}, {{location_index}} (0-based position — added
 *  2026-12-05, e.g. for picking a map-pin color from a fixed palette) plus
 *  its OWN nested {{city_loop}} scoped to just that location's cities (via
 *  pluscities_hub_render_city_loop above) — the mechanism that makes
 *  grouping "a shortcode you choose to use" instead of a setting this
 *  engine has to coordinate with the use_locations toggle. */
function pluscities_hub_render_location_loop(string $template, array $locations, array $byLocation, array $byCity, array $serviceLabels): string
{
    return pluscities_hub_expand_loop($template, 'location_loop', $locations, function ($loc, $inner, $index) use ($byLocation, $byCity, $serviceLabels) {
        $cityIds = $byLocation[$loc['id']] ?? [];
        $filled = pluscities_hub_render_city_loop($inner, $cityIds, $byCity, $serviceLabels);
        return str_replace(
            ['{{location_name}}', '{{location_index}}'],
            [htmlspecialchars((string) $loc['name']), (string) $index],
            $filled
        );
    });
}

/**
 * Entry point: renders a client's Custom Layout template against their real
 * data. Processes {{location_loop}} first — which, via
 * pluscities_hub_render_city_loop(), fills in any NESTED {{city_loop}} using
 * just that location's cities — then processes any remaining TOP-LEVEL
 * {{city_loop}} (outside any location_loop) against every city. An agency
 * that only ever writes a flat {{city_loop}} gets a flat page; one that
 * writes {{location_loop}} gets grouping; nothing stops them writing both.
 * Locations that exist but carry no cities, and cities with no location,
 * are intentionally NOT filtered out of either loop's input here — the
 * built-in render's own rules about that (always show an empty location,
 * show unassigned cities somewhere) are that render's choice, not a rule
 * this engine enforces on someone else's markup.
 */
function pluscities_render_hub_custom_template(string $template, array $byCity, array $locations, array $cityLocations, array $serviceLabels): string
{
    $byLocation = [];
    foreach ($locations as $loc) $byLocation[$loc['id']] = [];
    foreach (array_keys($byCity) as $cityId) {
        $locId = (string) ($cityLocations[$cityId] ?? '');
        if ($locId !== '' && isset($byLocation[$locId])) $byLocation[$locId][] = $cityId;
    }

    $html = pluscities_hub_render_location_loop($template, $locations, $byLocation, $byCity, $serviceLabels);
    $html = pluscities_hub_render_city_loop($html, array_keys($byCity), $byCity, $serviceLabels);
    return $html;
}

/**
 * Renders the hub/listing page body: every one of this client's LIVE pages,
 * grouped by city, linking out to each. This is a client-level aggregate (no
 * page_id, no blocks table row of its own) — see project_lpc_to_pluscities_
 * migration in memory for why this page didn't exist in PlusCities until now.
 * A client with zero live pages yet (freshly onboarded) gets a "coming soon"
 * state rather than an empty or broken page.
 *
 * Optional extra grouping level, added 2026-12-05: a client with
 * hub_content.use_locations on gets its cities grouped under named
 * "Locations" (hub_content.locations[] + a city_id->location_id map in
 * hub_content.city_locations) — purely a display grouping, no relation to
 * identity.hubs (a client's real physical address). A city with no
 * assignment (added after the toggle was turned on, since turning it on
 * requires every city assigned AT THAT MOMENT — see admin/
 * pluscities_hub_edit_save.php) lands in a plain "Unassigned" group rather
 * than silently vanishing from the page. Off (the default, and every
 * existing client) renders byte-identical to before this feature existed.
 */
function pluscities_render_hub_blocks(array $client, ?array $niche): string
{
    $hub = $client['hub_content'] ?? [];
    $businessName = (string) ($client['identity']['business_name'] ?? '');
    $topTextRaw = trim((string) ($hub['top_text'] ?? ''));
    if ($topTextRaw === '') $topTextRaw = pluscities_hub_default_top_text();
    $topText    = pluscities_hub_format_text(str_replace('{{business_name}}', $businessName, $topTextRaw));
    $footerTextRaw = trim((string) ($hub['footer_text'] ?? ''));
    if ($footerTextRaw === '') $footerTextRaw = pluscities_hub_default_footer_text();
    $footerText = pluscities_hub_format_text(str_replace('{{business_name}}', $businessName, $footerTextRaw));
    $cityFormat = (string) ($hub['hub_city_format'] ?? 'simple');
    if (!in_array($cityFormat, ['simple', 'compact', 'detailed', 'custom'], true)) $cityFormat = 'simple';
    $cityFormatCustom = (string) ($hub['hub_city_format_custom'] ?? '');
    // Custom with nothing typed falls back to Simple List rather than
    // rendering an empty per-city block.
    if ($cityFormat === 'custom' && trim($cityFormatCustom) === '') $cityFormat = 'simple';

    $stmt = pluscities_db()->prepare(
        'SELECT * FROM pages WHERE client_id = ? AND status = "live" ORDER BY city_id, service_key'
    );
    $stmt->execute([$client['client_id']]);
    $pages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $serviceLabels = [];
    foreach (($niche['services'] ?? []) as $svc) {
        $serviceLabels[$svc['slug']] = $svc['label'] ?? $svc['slug'];
    }

    $byCity = [];
    foreach ($pages as $p) {
        $byCity[$p['city_id']][] = $p;
    }

    $locations   = is_array($hub['locations'] ?? null) ? $hub['locations'] : [];
    $useLocations = !empty($hub['use_locations']) && $locations;
    $cityLocationsAll = is_array($hub['city_locations'] ?? null) ? $hub['city_locations'] : [];

    // Custom Layout (added 2026-12-05) replaces the whole built-in Format/
    // Locations render below with an agency's own HTML — but only once
    // there's actually a template to use; blank falls back to the built-in
    // render, same safety net as City Area Format's own Custom option above.
    $layoutMode = (string) ($hub['layout_mode'] ?? 'builtin');
    $customHtml = (string) ($hub['custom_html'] ?? '');
    $useCustomLayout = $layoutMode === 'custom' && trim($customHtml) !== '';

    $html = '<section class="lpc-hub">';
    if ($topText !== '') $html .= '<div class="lpc-hub-intro">' . $topText . '</div>';

    if (!$byCity) {
        $html .= '<p class="lpc-hub-empty">Service areas coming soon.</p>';
    } elseif ($useCustomLayout) {
        $html .= pluscities_render_hub_custom_template($customHtml, $byCity, $locations, $cityLocationsAll, $serviceLabels);
    } elseif ($useLocations) {
        $cityLocations = $cityLocationsAll;
        $byLocation = [];
        foreach ($locations as $loc) $byLocation[$loc['id']] = [];
        $unassigned = [];
        foreach (array_keys($byCity) as $cityId) {
            $locId = (string) ($cityLocations[$cityId] ?? '');
            if ($locId !== '' && isset($byLocation[$locId])) {
                $byLocation[$locId][] = $cityId;
            } else {
                $unassigned[] = $cityId;
            }
        }
        foreach ($locations as $loc) {
            $cityIds = $byLocation[$loc['id']];
            $html .= '<section class="lpc-hub-location"><h2 class="lpc-hub-location-heading">'
                . htmlspecialchars((string) $loc['name']) . '</h2>';
            $html .= $cityIds
                ? pluscities_render_hub_city_grid($cityIds, $byCity, $cityFormat, $cityFormatCustom, $serviceLabels)
                : '<p class="lpc-hub-location-empty">No cities assigned yet.</p>';
            $html .= '</section>';
        }
        // Only a city added after the toggle went on lands here — turning the
        // toggle on itself requires every city already assigned at that
        // moment (admin/pluscities_hub_edit_save.php) — so this group is
        // absent entirely on the common path, not a permanent fixture.
        if ($unassigned) {
            $html .= '<section class="lpc-hub-location lpc-hub-location-unassigned"><h2 class="lpc-hub-location-heading">Unassigned</h2>'
                . pluscities_render_hub_city_grid($unassigned, $byCity, $cityFormat, $cityFormatCustom, $serviceLabels)
                . '</section>';
        }
    } else {
        $html .= pluscities_render_hub_city_grid(array_keys($byCity), $byCity, $cityFormat, $cityFormatCustom, $serviceLabels);
    }

    if ($footerText !== '') $html .= '<div class="lpc-hub-footer">' . $footerText . '</div>';
    return $html . '</section>';
}

/**
 * Writes one Automatic (data-built) block. The "writer" here is a template
 * filling in real dataset values plus one short, non-specific AI intro
 * sentence — not a citation-heavy block, since there's no claim to cite, just
 * numbers from the dataset itself (the provider IS the source, spec Section 3).
 */
function pluscities_write_automatic_block(string $block_type, array $dataset, array $context): array
{
    // Same shape for every automatic/dataset-templated block: one general,
    // non-specific AI-written intro sentence + the real values verbatim —
    // the model never touches the actual numbers. Only the intro's SUBJECT
    // (and, for soils_geology, the risk-tier copy it borrows from the
    // existing furniture card so the two don't read inconsistently) differs
    // per block type.
    if ($block_type === 'soils_geology') {
        $prompt = "Write ONE short, general sentence (no specific numbers, no specific claims) introducing "
            . "a local soil and ground-geology data section for {$context['city_label']}, for a "
            . $context['service_label'] . " business's landing page. Reply as plain text, one sentence "
            . "only, no JSON, no quotes.";
        $res = anthropic_message($prompt, ['max_tokens' => 80]);
        pluscities_log_ai_usage((string) ($context['client_id'] ?? ''), 'soils_geology', $res['usage'] ?? []);
        $intro = ($res['ok'] ?? false) ? trim((string) $res['text']) : '';
        $values = $dataset['values'] ?? [];
        $riskCopy = isset($values['risk']) ? pluscities_soil_snapshot_copy((string) $values['risk']) : null;

        return ['ok' => true, 'msg' => '', 'content' => [
            'intro' => $intro,
            'dataset_values' => $values,
            'risk_label' => $riskCopy['label'] ?? null,
            'risk_text'  => $riskCopy['text'] ?? null,
        ], 'fact_ids' => []];
    }

    $prompt = "Write ONE short, general sentence (no specific numbers, no specific claims) introducing a "
        . "local housing-stock data section for {$context['city_label']}, for a " . $context['service_label']
        . " business's landing page. Reply as plain text, one sentence only, no JSON, no quotes.";
    $res = anthropic_message($prompt, ['max_tokens' => 80]);
    pluscities_log_ai_usage((string) ($context['client_id'] ?? ''), 'housing_stock', $res['usage'] ?? []);
    $intro = ($res['ok'] ?? false) ? trim((string) $res['text']) : '';

    return ['ok' => true, 'msg' => '', 'content' => [
        'intro' => $intro,
        'dataset_values' => $dataset['values'] ?? [],
    ], 'fact_ids' => []];
}

/**
 * The full page stylesheet, factored out of admin/pluscities_sync.php's
 * action=page handler (2026-11-23) so the real delivery endpoint and any
 * admin-side preview screen (Platform Information's Page Styling tab) render
 * from the exact same CSS — the same "one function, not a drifting second
 * copy" rule pluscities_render_block()'s own doc comment already states for
 * HTML. Resolved colors come from pluscities_client_colors() either way
 * (manual override > detected from the client's live site > fixed fallback).
 */
function pluscities_page_style_css(array $client): string
{
    $resolvedColors = pluscities_client_colors($client);
    $brandColor = $resolvedColors['accent'];
    $darkColor  = $resolvedColors['dark'];
    // Hex -> "r,g,b" for the full-bleed Hero's overlay gradient, which needs
    // alpha stops (rgba) built from the client's own dark color rather than a
    // fixed black, so the overlay still reads as "this client's brand" even
    // on a photo-heavy hero.
    $darkRgb = sscanf(ltrim($darkColor, '#'), '%02x%02x%02x') ?: [31, 31, 37];
    $darkRgbCsv = implode(',', array_map('intval', $darkRgb));
    // Same conversion, for the alternating-band tint below — a light wash of
    // the client's own accent color, not a fixed gray, so the banding still
    // reads as "this client's brand" (same reasoning as the Hero overlay).
    $brandRgb = sscanf(ltrim($brandColor, '#'), '%02x%02x%02x') ?: [20, 32, 178];
    $brandRgbCsv = implode(',', array_map('intval', $brandRgb));
    return '<style>'
        // Safety net for the full-bleed bands below: breaking an element out
        // to 100vw can overflow by a few pixels on some browsers (100vw
        // includes the scrollbar's own width, a well-known quirk) — hidden
        // horizontal overflow at the body level is harmless and standard
        // practice, whereas overflow-x:hidden on .pluscities-page itself
        // would clip the intentional breakout and defeat the whole feature.
        . 'body{overflow-x:hidden;}'
        . '.lpc-' . htmlspecialchars($client['class_prefix']) . '{color:' . htmlspecialchars($darkColor) . ';}'
        . '.lpc-breadcrumbs{font-size:.82rem;color:#52607a;margin:0 0 14px;}'
        . '.lpc-breadcrumbs a{color:#52607a;}'
        // aspect-ratio lives on the WRAPPER, object-fit:cover on the <img>
        // itself — not the reverse. Borrowed directly from Pic Drop's own
        // post-mortem (docs/pic-drop-image-management.md): aspect-ratio
        // on the img element collapsed to 0-height mid-load there; the
        // wrapper box reserves real space immediately, so there's no
        // layout jump regardless of how long the image takes to arrive,
        // and a photo of any actual source ratio (a client's own odd-
        // shaped upload, not just our own 3:2 generated ones) still
        // displays at the same standardized box instead of distorting it.
        . '.lpc-hero-media,.lpc-block-media{aspect-ratio:3/2;overflow:hidden;border-radius:10px;}'
        . '.lpc-hero-photo,.lpc-block-photo{width:100%;height:100%;object-fit:cover;display:block;}'
        . '.pluscities-page{max-width:1000px;margin:0 auto;}'
        . '.pluscities-page section[class^="lpc-"]{background:#fff;border:1px solid #9ca3af;border-radius:12px;padding:24px 28px;margin:0 0 20px;box-shadow:0 1px 3px rgba(0,0,0,.04);}'
        . '.pluscities-page section.lpc-hero{background:transparent;border:none;box-shadow:none;padding:0 0 8px;}'
        . '.pluscities-page section.lpc-hero-fullbleed{position:relative;background-size:cover;background-position:center;background-repeat:no-repeat;border-radius:14px;overflow:hidden;min-height:420px;display:flex;align-items:center;padding:0;}'
        // A directional gradient alone depends on each photo happening to be
        // dark where the text sits — real fleet photos won't reliably
        // cooperate (confirmed live: with this client's actual photo, body
        // text drifted into a light area and became unreadable). A solid
        // card behind the text guarantees contrast regardless of what's in
        // the photo; the light overall wash keeps the rest of the photo
        // still readable as a photo instead of fully darkened.
        . '.lpc-hero-overlay{position:absolute;inset:0;background:rgba(' . $darkRgbCsv . ',.25);}'
        . '.lpc-hero-fb-text{position:relative;z-index:1;margin:32px;padding:32px 36px;max-width:520px;background:rgba(' . $darkRgbCsv . ',.74);border-radius:14px;}'
        // Matches BOTH classes the real element carries (class="lpc-hero
        // lpc-hero-fullbleed"), not just one, so this is strictly MORE
        // specific than the generic ".pluscities-page section[class^="lpc-"]
        // p" paragraph-color rule below (tied specificity + later source
        // order was silently winning and reverting this text back to dark
        // gray on a dark card — found by pixel-sampling a live render, not
        // visible from the markup alone).
        . '.pluscities-page section.lpc-hero.lpc-hero-fullbleed h1{color:#fff;}'
        . '.pluscities-page section.lpc-hero.lpc-hero-fullbleed p{color:#e2e8f2;}'
        // Mobile-first (matches this file's own convention elsewhere — base
        // rules are the narrow-screen layout, @media(min-width:720px)
        // overrides to the desktop one) — rebuilt 2026-12-22, Scott's direct
        // layout spec: Hero's photo stays on the right on desktop (DOM order
        // already text-then-media, kept for H1-before-image SEO/
        // accessibility — see that block's own comment) but must show
        // ABOVE the text on mobile; a plain flex-wrap had no real control
        // over mobile ordering, just whatever wrapping happened to produce.
        . '.lpc-hero-row{display:flex;flex-direction:column;gap:24px;}'
        . '.lpc-hero-text{flex:1 1 360px;}'
        . '.lpc-hero-media{flex:1 1 360px;order:-1;}' // mobile: photo first/top despite being 2nd in the DOM
        . '@media(min-width:720px){.lpc-hero-row{flex-direction:row;align-items:center;gap:36px;}.lpc-hero-media{order:0;}}' // desktop: back to real DOM order — text left, photo right
        // Generic two-column text+photo layout, added 2026-12-22 for any
        // non-Hero block that resolves its own photo (Overview) — same
        // mobile-first shape as Hero above, under its own class names so
        // it isn't tied to Hero's CTA-button/full-bleed-style machinery.
        // Overview's photo is DOM-first (see its own render branch) rather
        // than using an `order` override like Hero — simpler, and gives
        // left-on-desktop/top-on-mobile for free from plain DOM order.
        . '.lpc-block-row{display:flex;flex-direction:column;gap:24px;}'
        . '.lpc-block-text{flex:1 1 360px;}'
        . '.lpc-block-media{flex:1 1 360px;}'
        . '@media(min-width:720px){.lpc-block-row{flex-direction:row;align-items:center;gap:36px;}}'
        // Process's own layout — revised again 2026-12-22 (Scott: text left,
        // photo right, photo top-justified, text wraps FULL WIDTH under the
        // photo once it runs longer) — this specific effect (content flows
        // normally and only narrows beside the image for as long as the
        // image is tall, not for the whole column) is a real CSS `float`
        // case, not a flex/grid one: a flex/grid column reserves its own
        // track for the full height of the row regardless of content length,
        // which is exactly the cramped-narrow-column-the-whole-way-down
        // problem that prompted this change in the first place. Mobile/base
        // stays plain stacked (float:none, full width) — a reduced-width
        // floated image with text squeezed beside it reads cramped on a
        // narrow phone screen; the row layout is a desktop-only enhancement.
        . '.lpc-process-photo-wrap{overflow:auto;}' // clearfix — keeps the section's own border/background from collapsing past the float
        . '.lpc-process-float{float:none;width:100%;margin:0 0 16px;}'
        . '@media(min-width:720px){.lpc-process-float{float:right;width:42%;max-width:420px;margin:0 0 16px 28px;}}'
        // how_it_works gets its OWN float class (mirrored side from Process's
        // lpc-process-float above) — Scott's ask, 2026-12-27: image top-left,
        // text starts beside it on the right and wraps under once it runs
        // past the image's height, filling the space below. Mobile unchanged
        // (heading, then image, then stacked text) — same mobile-first base,
        // just the desktop float side/margin mirrored.
        . '.lpc-how-it-works-float{float:none;width:100%;margin:0 0 16px;}'
        . '@media(min-width:720px){.lpc-how-it-works-float{float:left;width:42%;max-width:420px;margin:0 28px 16px 0;}}'
        // Astra (the WP theme every client site runs) ships a universal
        // `h1,h2,h3,h4,h5,h6{clear:both}` reset — our per-item h3 inside this
        // float wrap matches that, so it (and its paragraph) got forced below
        // the image entirely instead of wrapping beside it, same specificity
        // tier so load order decided the winner. Process's own h4 headings
        // are accidentally immune (nested inside a flex item — clear has no
        // effect there), which is why only how_it_works, built with plain
        // divs, showed this. Confirmed live 2026-12-27 against Astra's real
        // shipped CSS, not just this file's own inline styles.
        . '.lpc-process-photo-wrap h3.lpc-item-heading{clear:none;}'
        . '.lpc-cta-button{display:inline-block;background:' . htmlspecialchars($brandColor) . ';color:#fff;font-weight:700;text-decoration:none;padding:14px 28px;border-radius:8px;margin-top:8px;}'
        . '.lpc-cta-button-secondary{display:inline-block;background:transparent;border:2px solid ' . htmlspecialchars($brandColor) . ';color:' . htmlspecialchars($brandColor) . ';font-weight:700;text-decoration:none;padding:12px 26px;border-radius:8px;margin-top:8px;margin-left:12px;}'
        . '.pluscities-page h1{font-size:2.1rem;font-weight:800;color:' . htmlspecialchars($darkColor) . ';line-height:1.2;margin:0 0 14px;}'
        // Bleeds edge-to-edge (Scott's call, 2026-11-25 — matches the fleet's
        // own reference sites, where every band-style section runs full
        // browser width, not just text blocks) via the classic breakout:
        // left:50%/margin-left:-50vw re-centers a 100vw-wide box regardless
        // of how deep it sits inside the client's real WP theme markup,
        // without needing to know that theme's container width. padding/
        // border-radius are forced to 0 with !important so this utility
        // always wins regardless of how a specific band's own rule orders
        // relative to it — the lesson from the Hero specificity bug earlier
        // this session, applied up front instead of after finding the bug
        // live. The actual visual padding/max-width lives on the inner
        // ".lpc-band-inner" wrapper instead, one level in.
        // Confirmed broken on the real live theme (not just caught in
        // preview this time): "position:relative;left:50%;margin-left:-50vw"
        // mixes two different reference frames — "left" resolves against the
        // PARENT's width, "-50vw" against the true viewport width. Those only
        // agree when the parent happens to BE the viewport's full width;
        // Meade's real theme content column is narrower, so the band rendered
        // shifted right with text overflowing off-screen. Margin-only
        // (calc(50% - 50vw) on both sides, no position/left/right at all)
        // keeps every value in ONE consistent frame — percentages here and
        // vw there are combined inside the same calc() per side instead of
        // fighting each other as two separate properties.
        // All 5 properties need !important, not just border-radius/padding —
        // found live: the generic card rule above is a <section> element
        // selector with HIGHER specificity than this class-only rule, and
        // its "margin:0 0 20px" shorthand silently won on margin-left/
        // margin-right for every <section>-based band (alt-0/alt-1, CTA
        // band, service area), leaving width:100vw unopposed — the element
        // extended 100vw to the RIGHT of its normal position with no
        // compensating negative margin, flush on the right edge but nowhere
        // near the left one. Trust bar (a <div>, not a <section>) never
        // matched that generic rule at all, which is exactly why it alone
        // kept testing as correct.
        . '.pluscities-page .lpc-fullbleed{width:100vw !important;margin-left:calc(50% - 50vw) !important;margin-right:calc(50% - 50vw) !important;border-radius:0 !important;padding:0 !important;}'
        . '.lpc-band-inner{max-width:1000px;margin:0 auto;}'
        . '.lpc-trust-bar .lpc-band-inner{padding:18px 24px;}'
        . '.lpc-trust-bar{background:' . htmlspecialchars($darkColor) . ';margin:0 0 20px;}'
        . '.lpc-trust-bar ul{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:12px 32px;justify-content:center;}'
        . '.lpc-trust-bar li{color:#fff;font-weight:600;font-size:.92rem;white-space:nowrap;}'
        // Section-level heading rule — was h2,h3 together before 2026-12-26's
        // heading-order fix (every block's own section title used h3, with
        // item-level sub-headings at h4, skipping h2 entirely platform-wide —
        // a real WCAG/Lighthouse failure, confirmed live). Section titles are
        // now consistently h2; item-level sub-headings moved to h3 so the
        // levels run H1->H2->H3 with nothing skipped, and get their own
        // .lpc-item-heading rule below instead of this one, so they keep
        // looking like a small item label, not a full section title, despite
        // the tag name change.
        . '.pluscities-page section[class^="lpc-"] h2{font-size:1.25rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 14px;padding-bottom:10px;border-bottom:2px solid ' . htmlspecialchars($brandColor) . ';display:inline-block;}'
        . '.pluscities-page section[class^="lpc-"] h3.lpc-item-heading{font-size:1rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 4px;}'
        . '.pluscities-page section[class^="lpc-"] p{line-height:1.65;color:#334155;margin:0 0 12px;}'
        . '.pluscities-page section[class^="lpc-"] ul{padding-left:20px;line-height:1.7;color:#334155;}'
        // Found while reading this function: the citation line had no
        // dedicated rule at all, so it rendered identical to normal body
        // text — selector matches the generic paragraph rule's own
        // specificity plus one class so it reliably wins (the lesson from
        // the Hero specificity bug earlier this session: a plain ".lpc-
        // source" rule here would lose to the rule above on specificity,
        // regardless of source order).
        // #64748b measured as a real WCAG AA contrast failure (confirmed via
        // a live PageSpeed/Lighthouse report, 2026-12-26) against this
        // section's own near-white alt-band background (lpc-alt-1, below) —
        // #475569 is the same slate family, one step darker, comfortably
        // passing (~7:1) instead of borderline. The citation's own <a> link
        // (fact-card source URLs) had NO explicit color at all, silently
        // inheriting whatever the WordPress theme's own link color happens
        // to be — also flagged failing on the same report. Both rules fix
        // every niche at once, not just the one page the report was run
        // against, since this CSS is shared across the whole engine.
        . '.pluscities-page section[class^="lpc-"] p.lpc-source{font-size:.82rem;font-style:italic;color:#475569;margin-top:-4px;}'
        . '.pluscities-page section[class^="lpc-"] p.lpc-source a{color:#1d4ed8;}'
        // Every block that falls through to the generic card look (reviews,
        // housing stock, the niche data table, and the ~16 plain editable
        // block types) reads as a wall of identical bordered boxes once a
        // real page stacks 8-10 of them — confirmed against this fleet's own
        // reference sites (wrenappliancerepair.com, baileyrestoration.com,
        // gannmoldremediation.com), none of which box a single block of text
        // at all. Alternating bands instead, no border/shadow — Hero/Trust
        // bar/FAQ/CTA band/Service area already have their own more-specific
        // rules above and are untouched by this.
        . '.pluscities-page section.lpc-alt-0{background:transparent;border:none;box-shadow:none;}'
        . '.pluscities-page section.lpc-alt-1{background:rgba(' . $brandRgbCsv . ',.06);border:none;box-shadow:none;}'
        . '.lpc-alt-0 .lpc-band-inner,.lpc-alt-1 .lpc-band-inner{padding:24px 28px;}'
        // Whitespace separates grid items, not a border per cell — matches
        // the fleet's own reference sites, where "why choose us" reads as
        // columns of plain text, not boxed tiles.
        . '.lpc-why-choose-us-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:28px;margin-top:4px;}'
        . '.lpc-why-choose-us-grid h4{font-size:1.05rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 8px;}'
        // Qualified with the section class too (not just the grid class), so
        // this ties-or-beats the generic ".pluscities-page section[class^=
        // lpc-] p" paragraph rule's own specificity on their one shared
        // property (margin) — same fix as the Hero specificity bug earlier
        // this session, applied up front this time instead of after finding
        // it live.
        . '.pluscities-page section.lpc-why-choose-us .lpc-why-choose-us-grid p{font-size:.92rem;line-height:1.6;color:#334155;margin:0;}'
        // Process — a vertical connected step list: a continuous line behind
        // the number badges (the ::before on the list itself, positioned
        // through the badge column) so the steps read as one sequence, not a
        // set of separate cards like why-choose-us/common-problems.
        . '.lpc-process-list{list-style:none;margin:4px 0 0;padding:0;position:relative;}'
        . '.lpc-process-list li{display:flex;gap:20px;padding-bottom:28px;position:relative;}'
        . '.lpc-process-list li:last-child{padding-bottom:0;}'
        . '.lpc-process-list li:not(:last-child)::after{content:"";position:absolute;left:19px;top:40px;bottom:0;width:2px;background:' . htmlspecialchars($brandColor) . ';opacity:.25;}'
        . '.lpc-process-num{flex:0 0 40px;width:40px;height:40px;border-radius:50%;background:' . htmlspecialchars($brandColor) . ';color:#fff;font-weight:800;font-size:1.05rem;display:flex;align-items:center;justify-content:center;z-index:1;}'
        . '.lpc-process-list h4{font-size:1.05rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:6px 0 6px;}'
        . '.pluscities-page section.lpc-process .lpc-process-list p{font-size:.92rem;line-height:1.6;color:#334155;margin:0;}'
        // Common problems — same card-grid pattern as Safety Toolkit, minus
        // the outbound link button (there's nothing to link to here).
        . '.lpc-common-problems-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:28px;margin-top:4px;}'
        . '.lpc-common-problems-icon{width:40px;height:40px;border-radius:10px;background:' . htmlspecialchars($brandColor) . ';display:flex;align-items:center;justify-content:center;margin-bottom:10px;}'
        . '.lpc-common-problems-icon svg{width:20px;height:20px;stroke:#fff;}'
        . '.lpc-common-problems-grid h4{font-size:1.05rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 8px;}'
        . '.pluscities-page section.lpc-common-problems .lpc-common-problems-grid p{font-size:.92rem;line-height:1.6;color:#334155;margin:0;}'
        // Seasonal guide — same numbered-badge look as Process's circles,
        // just not connected by a line (parallel cards, not a sequence).
        . '.lpc-seasonal-guide-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:28px;margin-top:4px;}'
        . '.lpc-seasonal-guide-num{display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%;background:' . htmlspecialchars($brandColor) . ';color:#fff;font-weight:800;font-size:.95rem;margin-bottom:10px;}'
        . '.lpc-seasonal-guide-grid h4{font-size:1.05rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 8px;}'
        . '.pluscities-page section.lpc-seasonal-guide .lpc-seasonal-guide-grid p{font-size:.92rem;line-height:1.6;color:#334155;margin:0;}'
        // Safety Toolkit — same grid shape as why-choose-us, plus an icon
        // badge and an outbound verification-link button per card (matching
        // the reference sites' own treatment, not a bare text grid).
        // Real bug found 2026-12-22: this section is `lpc-fullbleed` (padding:0
        // !important on the outer <section>, by design — see that rule's own
        // comment) but, unlike every OTHER fullbleed section (trust_bar,
        // cta_band), never had its OWN .lpc-band-inner padding rule — it was
        // never assigned the alt-0/alt-1 class that's what actually supplies
        // padding to a normal content block, so this section had rendered
        // with ZERO top/bottom padding this entire time, on every niche, not
        // just Septic. Matches cta_band's own generous spacing since this is
        // the page's closing section.
        . '.lpc-safety-toolkit .lpc-band-inner{padding:36px 28px;}'
        . '.pluscities-page section.lpc-safety-toolkit .lpc-eyebrow{font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:' . htmlspecialchars($brandColor) . ';margin:0 0 6px;}'
        . '.lpc-safety-toolkit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:28px;margin-top:4px;}'
        . '.lpc-safety-toolkit-icon{width:40px;height:40px;border-radius:10px;background:' . htmlspecialchars($brandColor) . ';display:flex;align-items:center;justify-content:center;margin-bottom:10px;}'
        . '.lpc-safety-toolkit-icon svg{width:20px;height:20px;stroke:#fff;}'
        . '.lpc-safety-toolkit-grid h4{font-size:1.05rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';margin:0 0 8px;}'
        . '.pluscities-page section.lpc-safety-toolkit .lpc-safety-toolkit-grid p{font-size:.92rem;line-height:1.6;color:#334155;margin:0 0 12px;}'
        . '.lpc-safety-toolkit-button{display:inline-block;background:' . htmlspecialchars($brandColor) . ';color:#fff;font-weight:700;font-size:.84rem;text-decoration:none;padding:8px 18px;border-radius:999px;}'
        // Area Map — a real photo-like image (not a bare text grid), so it
        // gets a two-column layout on wider screens (image left, caption +
        // outbound Google Maps link right) and stacks on mobile.
        . '.pluscities-page section.lpc-area-map .lpc-eyebrow{font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:' . htmlspecialchars($brandColor) . ';margin:0 0 6px;}'
        . '.lpc-area-map-grid{display:grid;grid-template-columns:1fr;gap:24px;margin-top:4px;align-items:start;}'
        . '@media(min-width:720px){.lpc-area-map-grid{grid-template-columns:3fr 2fr;}}'
        . '.lpc-area-map-img{width:100%;height:auto;border-radius:10px;display:block;}'
        . '.pluscities-page section.lpc-area-map .lpc-area-map-side p{font-size:.95rem;line-height:1.65;color:#334155;margin:0 0 14px;}'
        . '.lpc-area-map-link{display:inline-block;font-weight:700;font-size:.9rem;color:' . htmlspecialchars($brandColor) . ';text-decoration:none;}'
        // Soil & Foundation Snapshot — a text/table card, not an image (the
        // one furniture piece with nothing to rasterize), so this is just a
        // bordered card with a colored risk badge (semantic green/amber/red,
        // not brand-colored — this is a real risk level, not decoration).
        . '.pluscities-page section.lpc-soil-snapshot .lpc-eyebrow{font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:' . htmlspecialchars($brandColor) . ';margin:0 0 6px;}'
        . '.lpc-soil-snapshot-card{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:20px 22px;margin-top:4px;}'
        . '.lpc-soil-risk-badge{display:inline-block;font-size:.76rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;padding:4px 12px;border-radius:999px;margin-bottom:10px;}'
        . '.lpc-soil-risk-low{background:#dcfce7;color:#166534;}'
        . '.lpc-soil-risk-moderate{background:#fef3c7;color:#92400e;}'
        . '.lpc-soil-risk-high{background:#fee2e2;color:#991b1b;}'
        . '.pluscities-page section.lpc-soil-snapshot .lpc-soil-snapshot-card p{font-size:.95rem;line-height:1.65;color:#334155;margin:0 0 10px;}'
        . '.lpc-soil-snapshot-source{font-size:.78rem;color:#6b7280;margin-top:10px;}'
        . '.lpc-soil-snapshot-disclaimer{font-size:.76rem;color:#94a3b8;font-style:italic;margin-top:4px;}'
        // Housing Snapshot chart — the image already carries its own card
        // styling (drawn in white/neutral tones, includes/pluscities_data_
        // chart.php), so this just centers it and styles the caption below.
        . '.pluscities-page section.lpc-data-chart .lpc-eyebrow{font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:' . htmlspecialchars($brandColor) . ';margin:0 0 6px;}'
        . '.lpc-data-chart-img{width:100%;max-width:100%;height:auto;border-radius:12px;display:block;margin-top:4px;}'
        . '.pluscities-page section.lpc-data-chart .lpc-data-chart-caption{font-size:.95rem;line-height:1.65;color:#334155;margin:14px 0 0;}'
        // Climate chart — the image is self-contained (title/figures/source
        // drawn into the SVG itself, includes/pluscities_climate_chart.php),
        // so this just styles the eyebrow and centers the image.
        . '.pluscities-page section.lpc-climate-chart .lpc-eyebrow{font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:' . htmlspecialchars($brandColor) . ';margin:0 0 6px;}'
        // Multiple climate charts (e.g. rainfall comparison + monthly
        // temperature curve) stack full-width on mobile, side by side on
        // wider screens — each image is already a complete, self-captioned
        // card (title/figures/source drawn into the SVG itself), so this
        // just lays them out.
        . '.lpc-climate-chart-grid{display:grid;grid-template-columns:1fr;gap:20px;margin-top:4px;}'
        . '@media(min-width:900px){.lpc-climate-chart-grid{grid-template-columns:repeat(auto-fit,minmax(380px,1fr));}}'
        . '.lpc-climate-chart-img{width:100%;max-width:100%;height:auto;border-radius:12px;display:block;}'
        . '.lpc-climate-chart-fig{margin:0;}'
        . '.lpc-climate-chart-caption{font-size:.86rem;line-height:1.55;color:#52607a;margin:10px 0 0;}'
        // City Info — photo left, narrative right on wider screens (same
        // 2-column split Area Map already uses), stacks on mobile.
        . '.lpc-city-info-grid{display:grid;grid-template-columns:1fr;gap:24px;margin-top:4px;align-items:start;}'
        . '@media(min-width:720px){.lpc-city-info-grid{grid-template-columns:2fr 3fr;}}'
        . '.lpc-city-info-figure{margin:0;}'
        . '.lpc-city-info-img{width:100%;height:auto;border-radius:10px;display:block;}'
        . '.lpc-city-info-credit{font-size:.78rem;color:#6b7280;margin-top:6px;}'
        . '.pluscities-page section.lpc-city-info .lpc-city-info-text p{font-size:.95rem;line-height:1.65;color:#334155;margin:0 0 12px;}'
        . '.lpc-reviews-grid{display:grid;grid-template-columns:1fr;gap:16px;margin-top:8px;}'
        . '@media(min-width:720px){.lpc-reviews-grid{grid-template-columns:repeat(3,1fr);}}'
        . '.lpc-review-card{background:#fff;border:1px solid #e2e8f2;border-radius:12px;padding:20px 22px;margin:0;box-shadow:0 1px 3px rgba(15,23,42,.06);text-align:center;}'
        . '.lpc-review-head{display:flex;align-items:center;gap:10px;text-align:left;margin-bottom:12px;}'
        . '.lpc-review-avatar{flex:0 0 auto;width:36px;height:36px;border-radius:50%;color:#fff;font-weight:700;font-size:.9rem;display:flex;align-items:center;justify-content:center;}'
        . '.lpc-review-name{flex:1;font-size:.9rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}'
        . '.lpc-review-source-logo{flex:0 0 auto;display:inline-flex;width:22px;height:22px;}'
        . '.lpc-review-source-logo svg{width:100%;height:100%;}'
        . '.lpc-review-stars{margin:0 0 12px;}'
        . '.lpc-review-star{color:#dbe2ea;font-size:1.1rem;letter-spacing:1px;}'
        . '.lpc-review-star.is-filled{color:#fbbc05;}'
        . '.lpc-review-card p{font-size:.92rem;line-height:1.6;color:#334155;margin:0;}'
        . '.lpc-gallery-grid{display:grid;grid-template-columns:1fr;gap:16px;margin-top:8px;}'
        . '@media(min-width:720px){.lpc-gallery-grid{grid-template-columns:repeat(3,1fr);}}'
        . '.lpc-gallery-item{margin:0;border-radius:12px;overflow:hidden;background:#fff;border:1px solid #e2e8f2;box-shadow:0 1px 3px rgba(15,23,42,.06);}'
        . '.lpc-gallery-item img{width:100%;aspect-ratio:4/3;object-fit:cover;display:block;}'
        . '.lpc-gallery-item figcaption{font-size:.84rem;color:#334155;padding:10px 14px;}'
        . '.lpc-faq-grid{display:grid;grid-template-columns:1fr;gap:12px;}'
        . '@media(min-width:720px){.lpc-faq-grid{grid-template-columns:1fr 1fr;}}'
        . '.pluscities-page .lpc-faq-item{background:#f1f5f9;border-radius:10px;padding:16px 18px;margin:0;}'
        . '.pluscities-page .lpc-faq-item summary{font-size:1.02rem;font-weight:700;color:' . htmlspecialchars($darkColor) . ';cursor:pointer;list-style:none;}'
        . '.pluscities-page .lpc-faq-item summary::-webkit-details-marker{display:none;}'
        . '.pluscities-page .lpc-faq-item summary::before{content:"+";display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;background:' . htmlspecialchars($brandColor) . ';color:#fff;font-weight:700;margin-right:10px;}'
        . '.pluscities-page .lpc-faq-item[open] summary::before{content:"\\2212";}'
        . '.pluscities-page .lpc-faq-item p{margin:10px 0 0 32px;}'
        . '.pluscities-page section.lpc-service-area{background:' . htmlspecialchars($brandColor) . ';text-align:center;}'
        . '.lpc-service-area .lpc-band-inner{padding:24px 28px;}'
        . '.pluscities-page section.lpc-service-area h2{color:#fff;border-bottom:none;padding-bottom:0;}'
        . '.pluscities-page section.lpc-service-area p{color:#fff;opacity:.9;}'
        . '.lpc-service-area-links{display:flex;flex-wrap:wrap;gap:10px;justify-content:center;margin-top:12px;}'
        . '.lpc-service-area-links a{background:#fff;color:' . htmlspecialchars($brandColor) . ';font-weight:700;text-decoration:none;padding:10px 20px;border-radius:999px;font-size:.9rem;}'
        . '.pluscities-page section.lpc-cta-band{background:' . htmlspecialchars($darkColor) . ';text-align:center;}'
        . '.lpc-cta-band .lpc-band-inner{padding:36px 28px;}'
        . '.pluscities-page section.lpc-cta-band h2{color:#fff;border-bottom:none;padding-bottom:0;font-size:1.5rem;}'
        . '.lpc-cta-band-button{display:inline-block;background:transparent;border:2px solid #fff;color:#fff;font-weight:700;text-decoration:none;padding:12px 28px;border-radius:999px;margin-top:8px;}'
        . '.pluscities-page table{width:100%;border-collapse:collapse;margin-top:4px;}'
        . '.pluscities-page table th,.pluscities-page table td{padding:10px 14px;border:1px solid #e5e7eb;text-align:left;font-size:.92rem;}'
        . '.pluscities-page table th{background:#f8fafc;font-weight:700;color:' . htmlspecialchars($darkColor) . ';}'
        . '.pluscities-page table tbody tr:nth-child(even){background:#fafbfc;}'
        . '</style>';
}

/**
 * Real "Septic Tank Pumping" style label for a service slug — never shows
 * the raw slug when the niche has a readable one on file. Was duplicated as
 * the same 4-line lookup in admin/pluscities_sync.php and this file's own
 * photo helper below; factored out once both needed it a third time (hero's
 * own image alt, 2026-12-23 SEO pass).
 */
function pluscities_service_label(?array $niche, ?string $service_key): string
{
    if (!$service_key) return '';
    foreach (($niche['services'] ?? []) as $svc) {
        if (($svc['slug'] ?? '') === $service_key) return (string) ($svc['label'] ?: $service_key);
    }
    return $service_key;
}

/**
 * Resolves this block's own photo (if one exists for this block_type +
 * service) into a ready-to-use <div> — same priority chain Hero uses
 * (client upload > client's AI-branded version > niche's per-service
 * default), generalized to any block type via the "{block_type}__
 * {service_key}" slot convention (includes/pluscities_images.php). Added
 * 2026-12-22 alongside Overview/Process photos — before this, only Hero
 * ever rendered a photo at all. Returns '' when nothing resolves (or when
 * $client/$niche/$service_key aren't available, e.g. a demo/preview caller)
 * so every caller degrades to its photo-less layout exactly as it already
 * did before this existed.
 */
function pluscities_render_block_photo_html(?array $client, ?array $niche, string $block_type, ?string $service_key, string $extra_media_class = ''): string
{
    if (!$client || !$niche || !$service_key) return '';
    $url = pluscities_resolve_service_image_url($client, $niche, $service_key, $block_type);
    if (!$url) return '';
    $mediaClass = 'lpc-block-media' . ($extra_media_class !== '' ? ' ' . $extra_media_class : '');
    // Absolute, same reason Hero's own render does this (see its own
    // comment above): every path pluscities_resolve_service_image_url()/
    // pluscities_resolve_image_url() return is root-relative to THIS
    // platform (confirmed — PLUSCITIES_UPLOADS_URL and a niche's own
    // default_image_path are both site-root paths, never a full domain),
    // but this HTML renders on the client's own WordPress domain, a
    // different origin — a bare relative path 404s there. Missed on the
    // first pass (2026-12-22), caught live: the image slot rendered but
    // the photo itself came up broken on the real site.
    // Real, separate smaller file for mobile where one exists
    // (pluscities_write_mobile_photo_variant()) — a phone gets genuinely
    // less data downloaded, not the same desktop image just shown smaller.
    $srcset = pluscities_service_photo_srcset($url);
    $srcsetAttr = $srcset['srcset'] ? ' srcset="' . htmlspecialchars($srcset['srcset']) . '" sizes="' . htmlspecialchars($srcset['sizes']) . '"' : '';

    // Real, descriptive alt text — found live, 2026-12-22, during an SEO
    // audit: every photo here rendered with alt="", a genuine image-SEO/
    // accessibility gap, not a design choice. Derived from the niche's own
    // real service label (already in scope via $niche), not a generic
    // placeholder — different phrasing per block_type since "a photo of X"
    // and "a diagram of how X works" are different claims about the image.
    $serviceLabel = pluscities_service_label($niche, $service_key);
    $altPhrases = [
        'hero'          => $serviceLabel,
        'overview'      => $serviceLabel . ' overview',
        'process'       => $serviceLabel . ' process',
        'how_it_works'  => 'Diagram of how ' . $serviceLabel . ' works',
    ];
    $alt = $altPhrases[$block_type] ?? $serviceLabel;

    return '<div class="' . htmlspecialchars($mediaClass) . '"><img class="lpc-block-photo" src="' . htmlspecialchars(PLUSCITIES_PUBLIC_BASE . $url) . '"' . $srcsetAttr . ' alt="' . htmlspecialchars($alt) . '"></div>';
}

/**
 * Small, standard, unaltered brand marks used purely as source attribution
 * ("this review came from Google/Facebook") — not an affiliation or
 * endorsement claim, same nominative-fair-use category as any review-widget
 * plugin's "via Google" badge. Read from the static SVG files (one source of
 * truth, not duplicated inline here) and cached per-request since a sync
 * fetch renders many pages/blocks in one call. 'other' gets no logo at all —
 * deliberately not trying to source/maintain a logo for every possible
 * review platform (Yelp, Angi, Nextdoor, a direct testimonial...); three
 * source types only, two with real logos, one plain.
 */
function pluscities_review_source_logo_svg(string $source): string
{
    static $cache = [];
    if (!in_array($source, ['google', 'facebook'], true)) return '';
    if (isset($cache[$source])) return $cache[$source];
    $file = __DIR__ . '/../assets/img/review-logos/' . $source . '.svg';
    return $cache[$source] = is_file($file) ? (string) file_get_contents($file) : '';
}

/**
 * Stable, ID-based selection — NOT a position-based window like landmarks/
 * neighborhoods use (Scott, 2026-12-22: reviews get added/deleted through a
 * live table, so a position-based window would reshuffle unrelated pages
 * every time someone edits a review elsewhere in the list). Each review's
 * rank for THIS page depends only on its own id + this city + this service —
 * never on its position in the array or how many other reviews exist — so
 * deleting review A never changes review B's or C's rank on any page.
 * Pool at or under $max is returned whole (nothing to rank away); legacy
 * reviews with no 'id' (shouldn't exist going forward) fall back to a hash
 * of their own text+author so they still rank stably rather than crash.
 */
/**
 * Generalized 2026-12-22 (Scott: "make it modular") when the Company Photos
 * gallery needed the exact same stability guarantee reviews already had —
 * a review's/photo's selection must depend only on its own id + the page,
 * never on array position or pool size, so deleting one item never
 * reshuffles what shows on pages that never referenced it. One shared
 * function, two callers (pluscities_select_top_reviews() below,
 * service_gallery's render branch), instead of a near-duplicate.
 */
function pluscities_select_top_by_id_hash(array $items, string $seed, int $max): array
{
    if (count($items) <= $max) return $items;
    usort($items, function ($a, $b) use ($seed) {
        $scoreOf = fn($i) => crc32((string) ($i['id'] ?? '') . '|' . $seed);
        return $scoreOf($b) <=> $scoreOf($a);
    });
    return array_slice($items, 0, $max);
}

function pluscities_select_top_reviews(array $reviews, string $city_id, string $service_key, int $max): array
{
    return pluscities_select_top_by_id_hash($reviews, $city_id . '|' . $service_key, $max);
}

/**
 * Renders one stored block row to display HTML — fact-id tags stripped, a
 * source line built from the cards actually cited. The ONE function both
 * publish and any preview screen call (spec Section 4's "fact references are
 * removed at render" rule, kept in one place).
 */
function pluscities_render_block(array $block_row, ?array $client = null, ?array $niche = null, int $altIndex = 0, ?string $service_key = null, ?string $city_id = null): string
{
    // Which of 2 background bands this block gets (see pluscities_page_
    // style_css()'s ".lpc-alt-0"/".lpc-alt-1" rules) — a caller rendering a
    // real page in sequence passes its own running position; any caller that
    // doesn't care (single-block previews, diffs) gets the default 0, same
    // look every time, no regression.
    $altClass = ' lpc-alt-' . ($altIndex % 2) . ' lpc-fullbleed';
    $content = json_decode($block_row['content_json'], true) ?: [];
    $factIds = json_decode($block_row['fact_ids'], true) ?: [];

    if ($block_row['block_type'] === 'reviews_from_city') {
        // Live-read from the client record, NOT $content/content_json —
        // added 2026-12-22 alongside the Reviews tab. Reviews get added and
        // deleted through a live table, so storing a snapshot at page-build
        // time meant edits never reached already-built pages without an
        // explicit backfill. Reading live here means there's nothing to ever
        // go stale, and nothing an AI could ever fabricate (no AI step
        // touches this at all) — the whole 'invented_reviews' validator
        // failure mode this block used to guard against is now structurally
        // impossible, not just checked for.
        $reviews = ($client && $city_id) ? ($client['reviews_by_city'][$city_id] ?? []) : [];
        if (!$reviews) return ''; // no real reviews for this city — no empty shell block
        $shown = pluscities_select_top_reviews($reviews, (string) $city_id, (string) $service_key, 3);

        $html = '<section class="lpc-reviews' . $altClass . '"><div class="lpc-band-inner"><h2>What Clients Are Saying</h2><div class="lpc-reviews-grid">';
        foreach ($shown as $rev) {
            $logo = pluscities_review_source_logo_svg((string) ($rev['source'] ?? 'other'));
            $author = (string) ($rev['author'] ?? '');
            $rating = max(0, min(5, (int) ($rev['rating'] ?? 0)));
            // Google-style fallback avatar — a colored initial circle, same
            // thing Google itself shows for a reviewer with no profile photo
            // (not a fabricated headshot standing in for a real one).
            $initial = $author !== '' ? strtoupper(mb_substr($author, 0, 1)) : '?';
            $palette = ['#4285F4', '#EA4335', '#34A853', '#FBBC05', '#8E44AD', '#16A085'];
            $avatarColor = $palette[crc32($author) % count($palette)];

            $stars = '';
            for ($i = 1; $i <= 5; $i++) $stars .= '<span class="lpc-review-star' . ($i <= $rating ? ' is-filled' : '') . '">&#9733;</span>';

            $html .= '<blockquote class="lpc-review-card">'
                . '<div class="lpc-review-head">'
                . '<span class="lpc-review-avatar" style="background:' . htmlspecialchars($avatarColor) . ';">' . htmlspecialchars($initial) . '</span>'
                . '<span class="lpc-review-name">' . htmlspecialchars($author) . '</span>'
                . ($logo !== '' ? '<span class="lpc-review-source-logo">' . $logo . '</span>' : '')
                . '</div>'
                . '<div class="lpc-review-stars">' . $stars . '</div>'
                . '<p>' . htmlspecialchars($rev['text'] ?? '') . '</p>'
                . '</blockquote>';
        }
        return $html . '</div></div></section>';
    }

    if ($block_row['block_type'] === 'service_gallery') {
        // Same live-read design as reviews_from_city — real company photos,
        // never an AI-touched or stale stored snapshot. Keyed by SERVICE
        // only (not city), since these are the same real trucks/team/work
        // regardless of which city's page it's on — but the seed still
        // includes $city_id so two different cities' pages for the same
        // service don't show the literal identical 3-of-N subset when a
        // service has more real photos than the cap.
        $photos = ($client && $service_key) ? ($client['company_photos_by_service'][$service_key] ?? []) : [];
        if (!$photos) return ''; // no real photos for this service — no empty shell block
        $shown = pluscities_select_top_by_id_hash($photos, (string) $city_id . '|' . (string) $service_key, 3);
        // Falls back to the real service label, not a bare "Photo" — these
        // are real company photos (trucks/team/work), so "Photo" described
        // nothing Google or a screen reader could use; the label at least
        // says what the work actually is.
        $galleryAltFallback = pluscities_service_label($niche, $service_key) ?: 'Photo';

        $html = '<section class="lpc-gallery' . $altClass . '"><div class="lpc-band-inner"><h2>See Our Work</h2><div class="lpc-gallery-grid">';
        foreach ($shown as $photo) {
            $url = (string) ($photo['url'] ?? '');
            if ($url === '') continue;
            $caption = (string) ($photo['caption'] ?? '');
            $absUrl = str_starts_with($url, 'http') ? $url : PLUSCITIES_PUBLIC_BASE . $url;
            $html .= '<figure class="lpc-gallery-item">'
                . '<img src="' . htmlspecialchars($absUrl) . '" alt="' . htmlspecialchars($caption !== '' ? $caption : $galleryAltFallback) . '" loading="lazy">'
                . ($caption !== '' ? '<figcaption>' . htmlspecialchars($caption) . '</figcaption>' : '')
                . '</figure>';
        }
        return $html . '</div></div></section>';
    }

    if ($block_row['block_type'] === 'niche_data_table') {
        $html = '<section class="lpc-niche-data-table' . $altClass . '"><div class="lpc-band-inner">';
        if (!empty($content['title'])) $html .= '<h2>' . htmlspecialchars($content['title']) . '</h2>';
        $html .= '<table><thead><tr>';
        foreach ($content['columns'] ?? [] as $col) $html .= '<th>' . htmlspecialchars($col) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($content['rows'] ?? [] as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) $html .= '<td>' . htmlspecialchars($cell) . '</td>';
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div></section>';
    }

    if ($block_row['block_type'] === 'housing_stock') {
        // Human-readable labels, not raw field names — "income_median: 146158"
        // reads as a debug dump, not content; real SEO value comes from
        // genuine local specificity read as a sentence, not a key/value list.
        $labels = [
            'income_median'     => 'Median household income',
            'home_value_median' => 'Median home value',
            'year_built_median' => 'Median year homes were built',
            'homeownership_pct' => 'Homeownership rate',
        ];
        $html = '<section class="lpc-housing-stock' . $altClass . '"><div class="lpc-band-inner"><h2>Local Housing Stock</h2>';
        if (!empty($content['intro'])) $html .= '<p>' . htmlspecialchars($content['intro']) . '</p>';
        $html .= '<ul>';
        foreach ($content['dataset_values'] ?? [] as $k => $v) {
            if ($v === null) continue;
            $label = $labels[$k] ?? $k;
            $display = $k === 'income_median' || $k === 'home_value_median' ? '$' . number_format((float) $v)
                : ($k === 'homeownership_pct' ? number_format((float) $v, 1) . '%' : (string) $v);
            $html .= '<li>' . htmlspecialchars($label) . ': ' . htmlspecialchars($display) . '</li>';
        }
        return $html . '</ul><p class="lpc-source">Source: US Census ACS 5-Year Estimates</p></div></section>';
    }

    if ($block_row['block_type'] === 'soils_geology') {
        // Same risk-tier copy as the Soil & Foundation Snapshot furniture
        // card (pluscities_soil_snapshot_copy()) — written once at generate
        // time, stored on the block, never recomputed here, so the two
        // never drift even if the copy mapping changes later.
        $values = $content['dataset_values'] ?? [];
        $html = '<section class="lpc-soils-geology' . $altClass . '"><div class="lpc-band-inner"><h2>Local Soil &amp; Geology</h2>';
        if (!empty($content['intro'])) $html .= '<p>' . htmlspecialchars($content['intro']) . '</p>';
        if (!empty($content['risk_label'])) {
            $html .= '<p><strong>Shrink-swell risk: ' . htmlspecialchars((string) $content['risk_label']) . '.</strong> '
                . htmlspecialchars((string) ($content['risk_text'] ?? '')) . '</p>';
        }
        $html .= '<ul>';
        if (!empty($values['soil_name'])) $html .= '<li>Dominant soil: ' . htmlspecialchars((string) $values['soil_name']) . '</li>';
        if (isset($values['clay_pct'])) $html .= '<li>Clay content: ' . htmlspecialchars((string) $values['clay_pct']) . '%</li>';
        return $html . '</ul><p class="lpc-source">Source: USDA NRCS Soil Survey (Soil Data Access)</p></div></section>';
    }

    if ($block_row['block_type'] === 'faq') {
        // <details>/<summary> — no JS required (design doc rule #5), answer
        // text stays in the DOM even while collapsed so it's still present
        // for schema/crawlers either way. First item open by default, same
        // convention the design doc calls for. Two-column grid, matching the
        // fleet's own reference sites (Bailey) rather than a single stacked
        // list — reads as a distinct, designed section instead of more
        // generic heading+paragraph blocks.
        $html = '<section class="lpc-faq"><h2>Frequently Asked Questions</h2><div class="lpc-faq-grid">';
        $i = 0;
        foreach ($content['faqs'] ?? [] as $faq) {
            $answer = pluscities_strip_fact_tags((string) ($faq['answer'] ?? ''));
            $open = $i === 0 ? ' open' : '';
            $html .= '<details class="lpc-faq-item"' . $open . '><summary>' . htmlspecialchars((string) ($faq['question'] ?? '')) . '</summary>'
                . '<p>' . htmlspecialchars($answer) . '</p></details>';
            $i++;
        }
        return $html . '</div></section>';
    }

    if ($block_row['block_type'] === 'service_area') {
        // Full-width accent-colored band with pill-shaped white links —
        // matches the fleet's own reference sites' "Related Services" band,
        // not a plain bulleted list. Links that have nothing to point to
        // (e.g. other_services_this_city with an empty label/url) are
        // skipped rather than rendered as a blank pill.
        $links = [];
        // 'in This City' was a literal, never-substituted placeholder — found
        // live 2026-12-26 via an SEO audit reading as exactly that on a real
        // page ("septic-tank-pumping in This City"). $city_id is already a
        // param of this function; falls back to the old literal text only
        // if it's somehow unavailable, rather than rendering an empty suffix.
        $cityLabelForLinks = $city_id ? pluscities_city_label($city_id) : 'This City';
        foreach ($content['other_services_this_city'] ?? [] as $link) {
            if (empty($link['url']) || empty($link['label'])) continue;
            $links[] = ['url' => $link['url'], 'label' => $link['label'] . ' in ' . $cityLabelForLinks];
        }
        // Whether this link shows at all, its URL, and its label are all
        // decided fresh here from the client's LIVE settings — not from
        // $content['service_area_url'], which was only ever a snapshot of
        // url_base_path at generation time. Doing it this way means turning
        // the Service Area Page on/off, changing its slug, or editing the
        // pill text all take effect on every already-live page immediately,
        // with no regenerate/republish step needed.
        if (!empty($content['service_area_url']) && $client) {
            $hub = $client['hub_content'] ?? [];
            $hubEnabled  = $hub['enabled'] ?? true;
            $pillEnabled = $hub['pill_enabled'] ?? true;
            if ($hubEnabled && $pillEnabled) {
                $pillText = trim((string) ($hub['pill_text'] ?? ''));
                $livePath = '/' . trim($client['url_base_path'] ?? 'service-area', '/') . '/';
                $links[] = ['url' => $livePath, 'label' => $pillText !== '' ? $pillText : 'All Service Areas'];
            }
        } elseif (!empty($content['service_area_url'])) {
            // No $client in scope (shouldn't happen on a real render — kept
            // as a safe fallback for any future caller that omits it).
            $links[] = ['url' => $content['service_area_url'], 'label' => 'All Service Areas'];
        }

        $html = '<section class="lpc-service-area lpc-fullbleed"><div class="lpc-band-inner"><h2>Related Services</h2>';
        if (!empty($content['hub_address'])) {
            // Found live 2026-12-28: this page's own city can BE the hub's
            // home city (every target city gets the same configured drive-
            // time default, including the hub's own) — rendering "about 20
            // min from our Raleigh location" ON the Raleigh page itself is
            // nonsensical self-reference. A simple substring match against
            // the hub address catches this without needing a dedicated
            // "is this the home city" flag on the client record.
            $isHomeCity = $city_id && stripos($content['hub_address'], pluscities_city_label($city_id)) !== false;
            if ($isHomeCity) {
                // Found live 2026-12-28: "our home base" implies a real
                // physical office, which a referral-model business doesn't
                // have (it connects customers to INDEPENDENT providers) —
                // same overclaiming rule pluscities_voice_tone_instruction()
                // already enforces for AI-written prose, applied here too
                // since this sentence is hardcoded, not AI-written.
                $isReferral = (($client ?? [])['business_model'] ?? 'company') === 'referral';
                $html .= $isReferral
                    ? '<p>Serving ' . htmlspecialchars($content['hub_address']) . ' directly.</p>'
                    : '<p>This is our home base in ' . htmlspecialchars($content['hub_address']) . '.</p>';
            } else {
                $html .= '<p>Serving this area' . (!empty($content['drive_minutes']) ? ' — about ' . (int) $content['drive_minutes'] . ' min from our ' . htmlspecialchars($content['hub_address']) . ' location' : '') . '.</p>';
            }
        }
        if ($links) {
            $html .= '<div class="lpc-service-area-links">';
            foreach ($links as $link) {
                $html .= '<a href="' . htmlspecialchars($link['url']) . '">' . htmlspecialchars($link['label']) . '</a>';
            }
            $html .= '</div>';
        }
        return $html . '</div></section>';
    }

    // Hero — a real two-column layout (text left, photo right), matching
    // the fleet's own proven reference sites (Bailey/Wren/Gann), not the
    // generic stacked heading+paragraph+image every other editable block
    // uses. Text comes first in the DOM (H1 before the image — better for
    // accessibility/SEO) with CSS putting it visually on the left.
    // hero_nearby shares this exact layout — it only ever differs in
    // content (heading/body text), never in display, so there's no new
    // markup to maintain for it.
    if ($block_row['block_type'] === 'hero' || $block_row['block_type'] === 'hero_nearby') {
        $heading = htmlspecialchars((string) ($content['heading'] ?? ''));
        $body    = htmlspecialchars(pluscities_strip_fact_tags((string) ($content['body'] ?? '')));
        $phone   = $client['identity']['hubs'][0]['phone'] ?? '';
        $ctaHtml = '';
        if ($phone) {
            $telHref = preg_replace('/[^0-9+]/', '', $phone);
            $ctaHtml = '<a class="lpc-cta-button" href="tel:' . htmlspecialchars($telHref) . '">Call ' . htmlspecialchars($phone) . '</a>';
        }
        // Second CTA, next to Call Now — a client-level setting (same tier as
        // the phone number itself), not per-page: every page points at the
        // same one contact page, set once in Business Info. Omitted entirely
        // when no URL is on file, so a client who hasn't set this up yet sees
        // no change at all.
        $contactUrl = trim((string) ($client['contact_us_url'] ?? ''));
        if ($contactUrl !== '') {
            $ctaHtml .= '<a class="lpc-cta-button-secondary" href="' . htmlspecialchars($contactUrl) . '">Send Us a Message</a>';
        }
        // "Get Directions" — hero_nearby only, never the regular hero (a
        // core-city page has no reason to tell visitors how to find the
        // city they're already in). Plain Google Maps search URL built from
        // the real address already on file — Maps computes the actual route
        // on the visitor's own device, so this is never a turn-by-turn
        // direction we'd have to invent or keep up to date ourselves.
        if ($block_row['block_type'] === 'hero_nearby' && !empty($content['hub_address'])) {
            $mapsUrl = 'https://www.google.com/maps/search/?api=1&query=' . urlencode((string) $content['hub_address']);
            $ctaHtml .= '<a class="lpc-cta-button-secondary" href="' . htmlspecialchars($mapsUrl) . '" target="_blank" rel="noopener">Get Directions</a>';
        }
        // The hero's photo — resolved per spec (client's own upload > their
        // branded niche default > the plain niche default), same function
        // the Photos screen itself shows, so what the client picks there is
        // exactly what renders here. $client/$niche are optional because
        // most callers (e.g. the admin block-list preview) only need text.
        // Per-service photo (docs/pluscities-niche-to-page-architecture.md)
        // tried FIRST when a real $service_key was passed — falls through to
        // the niche-wide default below when this service has no photo of
        // its own, or when no service_key is available at all (same demo/
        // preview callers that never had $client/$niche either).
        $heroImg = null;
        if ($client && $niche) {
            if ($service_key) $heroImg = pluscities_resolve_service_image_url($client, $niche, $service_key);
            if (!$heroImg) $heroImg = pluscities_resolve_image_url($client, $niche, 'hero');
        }

        // One of two Hero styles (Page Styling screen, 2026-11-25) — a
        // CLIENT-level setting, not a per-page one: nothing about a block's
        // STYLE varies by city or service in this engine, only its content
        // does (same reasoning as color/logo). Falls back to the two-column
        // layout if full_bleed is picked but no photo actually resolved — a
        // full-bleed hero with no photo is just an empty dark box.
        $heroStyle = 'two_column';
        if (is_array($client) && !empty($client['block_styles']['hero'])) {
            $heroStyle = $client['block_styles']['hero'];
        }
        if ($heroStyle === 'full_bleed' && $heroImg) {
            // Absolute — a client's WordPress site is a different origin
            // than this platform, so the root-relative path
            // pluscities_resolve_image_url() returns (correct for
            // same-origin admin screens) would 404 there.
            return '<section class="lpc-hero lpc-hero-fullbleed" style="background-image:url(\''
                . htmlspecialchars(PLUSCITIES_PUBLIC_BASE . $heroImg) . '\')">'
                . '<div class="lpc-hero-overlay"></div>'
                . '<div class="lpc-hero-fb-text"><h1>' . $heading . '</h1><p>' . $body . '</p>' . $ctaHtml . '</div>'
                . '</section>';
        }

        $html = '<section class="lpc-hero"><div class="lpc-hero-row"><div class="lpc-hero-text">'
            . '<h1>' . $heading . '</h1><p>' . $body . '</p>' . $ctaHtml . '</div>';
        if ($heroImg) {
            $heroSrcset = pluscities_service_photo_srcset($heroImg);
            $heroSrcsetAttr = $heroSrcset['srcset'] ? ' srcset="' . htmlspecialchars($heroSrcset['srcset']) . '" sizes="' . htmlspecialchars($heroSrcset['sizes']) . '"' : '';
            // Describes the photo itself, not a repeat of the H1 next to it —
            // the two said different things even before this fix (the H1 is
            // the page's whole AI-written heading; this is just "what's the
            // picture of"), but the alt text used to paste the H1 in verbatim.
            $heroAlt = pluscities_service_label($niche, $service_key) ?: $heading;
            $html .= '<div class="lpc-hero-media"><img class="lpc-hero-photo" src="'
                . htmlspecialchars(PLUSCITIES_PUBLIC_BASE . $heroImg) . '"' . $heroSrcsetAttr . ' alt="' . htmlspecialchars($heroAlt) . '"></div>';
        }
        return $html . '</div></section>';
    }

    // Why choose us — a 3-4 column grid of short reasons (Tier 2 pilot,
    // 2026-11-25), matching the fleet's own reference sites instead of one
    // stacked paragraph. Only renders the grid if this block has actually
    // been regenerated since the shape changed — a real client's
    // not-yet-regenerated why_choose_us block is still the OLD {heading,
    // body} shape in the database, and falls through to the exact same
    // generic rendering every other editable block uses below, unchanged.
    if ($block_row['block_type'] === 'why_choose_us' && !empty($content['items'])) {
        $html = '<section class="lpc-why-choose-us' . $altClass . '"><div class="lpc-band-inner"><h2>Why Choose Us</h2><div class="lpc-why-choose-us-grid">';
        foreach ($content['items'] as $item) {
            $itemBody = pluscities_strip_fact_tags((string) ($item['body'] ?? ''));
            $html .= '<div><h3 class="lpc-item-heading">' . htmlspecialchars((string) ($item['heading'] ?? '')) . '</h3>'
                . '<p>' . htmlspecialchars($itemBody) . '</p></div>';
        }
        $html .= '</div>' . pluscities_fact_source_line($factIds);
        return $html . '</div></section>';
    }

    // Process — a numbered, connected step list (Tier 2, 2026-11-26), matching
    // the fleet's own reference sites instead of one stacked paragraph
    // describing steps a reader can't visually follow. Same not-yet-
    // regenerated-block fallback as why_choose_us above.
    if ($block_row['block_type'] === 'process' && !empty($content['items'])) {
        // Photo floats top-right on desktop, text (heading + numbered list)
        // flows normally beside it and wraps to full width once it runs
        // longer than the photo (Scott, 2026-12-22, revised from the
        // earlier always-stacked version) — real CSS float, not a flex/grid
        // column, specifically because a flex/grid track stays the row's
        // full height regardless of content length; float is what makes
        // text continue past the image's bottom edge instead of trailing
        // on in a narrow lane the whole way down. Mobile stays plain
        // stacked (see .lpc-process-float's own CSS comment).
        $photoHtml = pluscities_render_block_photo_html($client, $niche, 'process', $service_key, 'lpc-process-float');
        $html = '<section class="lpc-process' . $altClass . '"><div class="lpc-band-inner"><div class="lpc-process-photo-wrap">';
        $html .= $photoHtml;
        $html .= '<h2>Our Process</h2><ol class="lpc-process-list">';
        foreach ($content['items'] as $i => $item) {
            $itemBody = pluscities_strip_fact_tags((string) ($item['body'] ?? ''));
            $html .= '<li><span class="lpc-process-num">' . ($i + 1) . '</span><div><h3 class="lpc-item-heading">'
                . htmlspecialchars((string) ($item['heading'] ?? '')) . '</h3>'
                . '<p>' . htmlspecialchars($itemBody) . '</p></div></li>';
        }
        $html .= '</ol></div>' . pluscities_fact_source_line($factIds);
        return $html . '</div></section>';
    }

    // How it works — a diagram (niche-wide default, authored once per
    // service in the Niche Library, never per-client) plus AI-written
    // bullet points explaining the underlying mechanism (added 2026-12-22,
    // Scott's ask). Same float-photo layout as Process, but the photo slot
    // is 'how_it_works' — a completely separate niche-default image from
    // Process's own real-job photo, resolved the exact same way (client
    // override > niche default), just a different slot id under the hood.
    if ($block_row['block_type'] === 'how_it_works' && !empty($content['items'])) {
        // Heading sits OUTSIDE the float wrapper (unlike Process, which
        // deliberately wraps its heading into the float too) — Scott's ask,
        // 2026-12-27: heading always full-width on its own line first, THEN
        // the photo+text unit below it. Desktop: photo floats LEFT (flipped
        // 2026-12-27, was right — see .lpc-how-it-works-float's own CSS
        // comment), text starts beside it on the right and wraps under once
        // it runs past the photo's height, filling the space below. Mobile:
        // photo sits right after the heading (still first in the wrapper,
        // just no longer first on the whole section), then text stacked
        // below — unchanged by the flip.
        $photoHtml = pluscities_render_block_photo_html($client, $niche, 'how_it_works', $service_key, 'lpc-how-it-works-float');
        $html = '<section class="lpc-how-it-works' . $altClass . '"><div class="lpc-band-inner"><h2>How It Works</h2><div class="lpc-process-photo-wrap">';
        $html .= $photoHtml;
        foreach ($content['items'] as $item) {
            $itemBody = pluscities_strip_fact_tags((string) ($item['body'] ?? ''));
            $html .= '<div><h3 class="lpc-item-heading">' . htmlspecialchars((string) ($item['heading'] ?? '')) . '</h3>'
                . '<p>' . htmlspecialchars($itemBody) . '</p></div>';
        }
        $html .= '</div>' . pluscities_fact_source_line($factIds);
        return $html . '</div></section>';
    }

    // Common problems — an icon grid (Tier 2, 2026-11-26), same card pattern
    // as Safety Toolkit's trust-org cards. Same not-yet-regenerated-block
    // fallback as why_choose_us above.
    if ($block_row['block_type'] === 'common_problems' && !empty($content['items'])) {
        $html = '<section class="lpc-common-problems' . $altClass . '"><div class="lpc-band-inner"><h2>Common Problems</h2><div class="lpc-common-problems-grid">';
        foreach ($content['items'] as $item) {
            $itemBody = pluscities_strip_fact_tags((string) ($item['body'] ?? ''));
            $html .= '<div><div class="lpc-common-problems-icon">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" stroke-linecap="round" stroke-linejoin="round"/></svg>'
                . '</div><h3 class="lpc-item-heading">' . htmlspecialchars((string) ($item['heading'] ?? '')) . '</h3>'
                . '<p>' . htmlspecialchars($itemBody) . '</p></div>';
        }
        $html .= '</div>' . pluscities_fact_source_line($factIds);
        return $html . '</div></section>';
    }

    // Seasonal guide — a 4-up numbered grid (Tier 2, 2026-11-26), matching
    // the fleet's own reference sites (Bailey/Gann both have this exact
    // section, numbered 1-4). Numbered circle badges like Process, but laid
    // out as a parallel grid rather than a connected vertical timeline —
    // seasons cycle, they don't happen in sequence. Same not-yet-
    // regenerated-block fallback as why_choose_us above.
    if ($block_row['block_type'] === 'seasonal_guide' && !empty($content['items'])) {
        $html = '<section class="lpc-seasonal-guide' . $altClass . '"><div class="lpc-band-inner"><h2>Seasonal Guide</h2><div class="lpc-seasonal-guide-grid">';
        foreach ($content['items'] as $i => $item) {
            $itemBody = pluscities_strip_fact_tags((string) ($item['body'] ?? ''));
            $html .= '<div><span class="lpc-seasonal-guide-num">' . ($i + 1) . '</span><h3 class="lpc-item-heading">'
                . htmlspecialchars((string) ($item['heading'] ?? '')) . '</h3>'
                . '<p>' . htmlspecialchars($itemBody) . '</p></div>';
        }
        $html .= '</div>' . pluscities_fact_source_line($factIds);
        return $html . '</div></section>';
    }

    // Overview — pulled into its own branch 2026-12-22 (same reason the
    // Tier 2 blocks above were) purely to add its own photo (a friendly
    // technician/customer rapport shot, distinct from Hero's general
    // service-in-action photo) — everything else about it stays the exact
    // plain heading+paragraph shape the generic branch below already used.
    if ($block_row['block_type'] === 'overview') {
        // Photo DOM-first, not text-first like Hero (Scott, 2026-12-22):
        // Overview has no H1 to keep structurally ahead of the image, so
        // the simplest route to "left on desktop, top on mobile" is just
        // putting the photo div first in the markup — plain flexbox gives
        // both for free, no `order` override needed (unlike Hero, which
        // keeps its H1 first in the DOM for SEO and uses `order` instead).
        $photoHtml = pluscities_render_block_photo_html($client, $niche, 'overview', $service_key);
        $body = pluscities_strip_fact_tags((string) ($content['body'] ?? ''));
        $html = '<section class="lpc-overview' . $altClass . '"><div class="lpc-band-inner">';
        if ($photoHtml) $html .= '<div class="lpc-block-row">' . $photoHtml . '<div class="lpc-block-text">';
        $html .= '<h2>' . htmlspecialchars((string) ($content['heading'] ?? '')) . '</h2>'
            . '<p>' . htmlspecialchars($body) . '</p>';
        if ($photoHtml) $html .= '</div></div>';
        return $html . '</div></section>';
    }

    // Editable blocks: strip [[fact_id]] tags, build the source line from the
    // cards actually cited.
    $body = pluscities_strip_fact_tags((string) ($content['body'] ?? ''));
    $heading = (string) ($content['heading'] ?? '');
    // A block whose content generation never succeeded (no fact to cite yet,
    // e.g. pluscities_add_missing_block() leaving a placeholder row) has
    // $content === [] — same "nothing to show" case service_gallery already
    // guards above, missing here. Found live 2026-12-27: a real page showed
    // an empty <h2></h2><p></p> maintenance section after the block was
    // added ahead of its content ever being generated.
    if ($heading === '' && $body === '') return '';
    $html = '<section class="lpc-' . htmlspecialchars($block_row['block_type']) . $altClass . '"><div class="lpc-band-inner">';
    $html .= '<h2>' . htmlspecialchars($heading) . '</h2>'
        . '<p>' . htmlspecialchars($body) . '</p>'
        . pluscities_fact_source_line($factIds);
    return $html . '</div></section>';
}
