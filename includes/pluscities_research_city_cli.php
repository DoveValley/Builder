<?php
/**
 * includes/pluscities_research_city_cli.php — one-city worker process,
 * launched N-at-once by the concurrent runner in pluscities_research_cli.php
 * (see pluscities_run_city_research_concurrently() there). Calls
 * pluscities_research_city_all_topics() with $deferWrite=true for the 6
 * catalog topics — this worker computes (the slow SERP+fetch+AI calls) and
 * never writes a fact_cards row itself. The parent process applies every
 * pending write afterward via pluscities_apply_pending_fact_card(), one at a
 * time, same reasoning pluscities_regenerate_block_cli.php already
 * established for block regeneration's own SQLite write collisions.
 *
 * zip_codes/landmarks still write directly inside this worker (see
 * pluscities_research_city_all_topics()'s own doc comment for why those two
 * don't need the same deferral) — only the 6 catalog topics' fact_cards
 * writes are deferred to the parent.
 *
 * Usage: php pluscities_research_city_cli.php <city_id> [--force]
 * Prints exactly one line of JSON to stdout:
 *   {"city_id":"...","topics":{topic: {ok,msg,pending_card,deactivate_ids}}}
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../admin/infra/lib/cities.php';
require_once __DIR__ . '/../admin/infra/lib/zippopotam.php';

$cityId = (string) ($argv[1] ?? '');
$force  = in_array('--force', $argv, true);

if ($cityId === '') {
    echo json_encode(['city_id' => $cityId, 'topics' => [], 'error' => 'Invalid city id.']) . "\n";
    exit(1);
}

try {
    $topics = pluscities_research_city_all_topics($cityId, $force, true);
    echo json_encode(['city_id' => $cityId, 'topics' => $topics]) . "\n";
} catch (\Throwable $e) {
    // No fact_cards writes happen in this process (deferred), so this can
    // only be a genuine compute-side error — never a write collision.
    echo json_encode(['city_id' => $cityId, 'topics' => [], 'error' => 'Unexpected error: ' . $e->getMessage()]) . "\n";
}
