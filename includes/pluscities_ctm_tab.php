<?php
/**
 * includes/pluscities_ctm_tab.php — storage for the standalone CTM tab
 * (admin/pluscities_ctm.php). Deliberately NOT part of pluscities_clients/
 * or the PlusCities SQLite DB (pages/blocks/revisions/clicks) — Scott's
 * explicit call, 2026-12-23: this tool buys/labels/routes real CTM numbers
 * and keeps a simple local list of them, but doesn't cross-reference any
 * other PlusCities data. "What client" is a free-text label here, not a real
 * pluscities_clients/*.json foreign key — moving a number into a client's
 * actual Dynamic Number Insertion config (admin/pluscities_engagement.php)
 * is a manual copy-paste step the admin does on purpose, not automated.
 *
 * One flat JSON file (array of rows), same pattern as the LPC demo box's own
 * .lpc_demo_niche_overrides.json/.lpc_demo_display.json — low volume,
 * human-managed, no query pattern beyond "list them all."
 */

function pluscities_ctm_numbers_file(): string
{
    return BASE_DIR . '/.pluscities_ctm_numbers.json';
}

function pluscities_ctm_numbers(): array
{
    return json_decode((string) @file_get_contents(pluscities_ctm_numbers_file()), true) ?: [];
}

function pluscities_ctm_numbers_save(array $rows): void
{
    file_put_contents(pluscities_ctm_numbers_file(), json_encode(array_values($rows), JSON_PRETTY_PRINT));
}
