<?php
/**
 * includes/pluscities_niche_research.php — storage for the Sales section's
 * "Niche Research" tab (admin/sales_niche_research.php): one sub-tab per
 * niche, each holding Industry Background / Product Fit / Market Numbers /
 * Competitive Landscape / GTM Notes — a durable place for the market
 * research done before deciding whether/how to sell into a niche, so it
 * doesn't only live in a chat transcript.
 *
 * One flat JSON file (map of niche_key => fields), same low-volume/human-
 * managed pattern as .pluscities_ctm_numbers.json.
 */

function pluscities_niche_research_file(): string
{
    return BASE_DIR . '/.pluscities_niche_research.json';
}

function pluscities_niche_research_all(): array
{
    return json_decode((string) @file_get_contents(pluscities_niche_research_file()), true) ?: [];
}

function pluscities_niche_research_save(array $data): void
{
    file_put_contents(pluscities_niche_research_file(), json_encode($data, JSON_PRETTY_PRINT));
}

/**
 * Ranking table — Scott's own freeform tracker for "which niche is best to
 * go after, and why," separate from the per-niche research cards above.
 * Stored as its own ordered list (array position = display order) inside
 * the same JSON file, under a key ('_ranking') that can never collide with
 * a real niche slug since niche keys never start with an underscore.
 * Every field (niche/rank/rationale) is plain freeform text on purpose —
 * no attempt to auto-derive "rank" from row position, since Scott
 * explicitly wants to move rows around without that forcing a renumber.
 */
function pluscities_niche_ranking(): array
{
    $all = pluscities_niche_research_all();
    return $all['_ranking'] ?? [];
}

function pluscities_niche_ranking_save(array $rows): void
{
    $all = pluscities_niche_research_all();
    $all['_ranking'] = array_values($rows);
    pluscities_niche_research_save($all);
}
