<?php
/**
 * includes/sales_crm_demo_build_cli.php — Phase 2's "Build demo + printout"
 * background worker, launched detached by sales_crm_queue_demo_build() via
 * the same ms_launch_job_now() mechanism Sales prospecting's own jobs use.
 * One demo (one lead, one city, one service) per invocation — Phase 3 adds
 * a bounded worker POOL of these processes running at once; this file's job
 * is just "do the work for one," same reasoning pluscities_concurrency.php's
 * own CLI worker (pluscities_regenerate_block_cli.php) is split out.
 *
 * The print PDF (packet.pdf) is built from the EXACT SAME screenshot as the
 * "View image" link (shot.png) — Scott's explicit call after reviewing a
 * cropped version: the mailer must look exactly like the online page, not
 * a shortened one. Reusing the one already-taken image (rather than a
 * second screenshot, or chromium's own --print-to-pdf) both saves a
 * redundant render and guarantees the two can never visually drift apart.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_crm_render.php';
require_once __DIR__ . '/../includes/sales_crm_print.php';
require_once __DIR__ . '/../admin/infra/lib/http.php';

$demoId = 0;
foreach ($argv as $arg) {
    if (strpos($arg, '--demo-id=') === 0) $demoId = (int) substr($arg, 10);
}
if ($demoId <= 0) { fwrite(STDERR, "Missing --demo-id\n"); exit(1); }

$demo = sales_crm_demo_get($demoId);
if (!$demo) { fwrite(STDERR, "Demo $demoId not found\n"); exit(1); }

$lead = sales_get_prospect((int) $demo['lead_id']);
if (!$lead) { sales_crm_demo_mark_failed($demoId, 'Lead no longer exists.'); exit(1); }

sales_crm_db()->prepare('UPDATE lead_demos SET status = "building" WHERE id = ?')->execute([$demoId]);

$costRunId = 'demo-' . $demoId;
$logCosts = function (array $events) use ($costRunId) {
    foreach ($events as $e) {
        sales_log_cost($costRunId, $e['provider'] ?? 'unknown', $e['action'] ?? 'unknown', (float) ($e['amount'] ?? 0), $e['unit'] ?? 'usd');
    }
};

$nicheId = sales_crm_pluscities_niche_id((string) $lead['niche']);
if (!$nicheId) {
    sales_crm_demo_mark_failed($demoId, 'No PlusCities niche mapped for "' . $lead['niche'] . '" yet.');
    exit(1);
}

$rendered = sales_crm_render_prospect_page($lead, $nicheId, (string) $demo['service'], (string) $demo['city']);
$logCosts($rendered['cost_events'] ?? []);
if (!($rendered['ok'] ?? false)) {
    sales_crm_demo_mark_failed($demoId, 'Content generation failed: ' . ($rendered['msg'] ?? 'unknown error'));
    exit(1);
}

$homepageUrl = $lead['website_url'] !== '' ? $lead['website_url'] : ('https://' . $lead['domain']);
// follow_redirects: confirmed live that an ordinary http->https or no-www->www
// 301/302 (common, not actually "blocked") was failing here — the redirect
// response itself has an empty body, which the old code read as a dead site.
$resp = infra_http('GET', $homepageUrl, ['timeout' => 20, 'follow_redirects' => true]);
if ($resp['code'] < 200 || $resp['code'] >= 400 || trim((string) $resp['raw']) === '') {
    sales_crm_demo_mark_failed($demoId, 'failed: blocked (homepage returned HTTP ' . $resp['code'] . ')');
    exit(1);
}
// The final URL after following any redirects — base href must match where the
// page actually ended up, not where it was originally requested, or the
// prospect's own relative asset paths (css/images) would resolve against the
// wrong origin.
$finalUrl = $resp['effective_url'] !== '' ? $resp['effective_url'] : $homepageUrl;

$swapped = sales_crm_swap_homepage_content((string) $resp['raw'], $rendered['html'], $rendered['css'], rtrim($finalUrl, '/') . '/');
if (!$swapped['ok']) {
    sales_crm_demo_mark_failed($demoId, 'failed: blocked (' . $swapped['msg'] . ')');
    exit(1);
}

$townPageCheck = sales_crm_check_existing_town_page((string) $lead['domain'], (string) $resp['raw'], pluscities_city_label((string) $demo['city']));
if ($townPageCheck !== 'clear') {
    sales_crm_log_activity((int) $lead['id'], 'note', '', 'Letter check: ' . ($townPageCheck === 'exists'
        ? 'this site already appears to have a page for ' . pluscities_city_label((string) $demo['city']) . ' — verify before mailing.'
        : 'could not verify whether a page for ' . pluscities_city_label((string) $demo['city']) . ' already exists on this site — verify before mailing.'));
}

$dir = sales_crm_demo_storage_dir() . '/' . $demo['token'];
if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
    sales_crm_demo_mark_failed($demoId, 'Could not create storage directory.');
    exit(1);
}
file_put_contents($dir . '/index.html', $swapped['html']);
// Saved to the DB immediately, before the chromium calls below — the public
// router (prospect_preview.php) serves by html_path, not by overall status,
// specifically so chromium itself can fetch this same URL to screenshot/PDF
// it. Gating the router on status="ready" instead (set only after a
// successful screenshot) was a real chicken-and-egg bug: chromium would 404
// on every single build, screenshot that 404 page instead of the real
// content, and "succeed" at capturing the wrong thing.
sales_crm_db()->prepare('UPDATE lead_demos SET html_path = ? WHERE id = ?')->execute([$dir . '/index.html', $demoId]);

// MORETOWNS_PREVIEW_BASE_URL, never PLATFORM_BASE_URL — a prospect-facing
// link must never say pluscities.com (see config.php's own comment on this).
$previewUrl = rtrim(MORETOWNS_PREVIEW_BASE_URL, '/') . '/preview/' . $demo['token'];
$pngOk = sales_crm_chromium_screenshot($previewUrl, $dir . '/shot.png');

// Page 1's overview box: the exact same H1 the sample page itself uses, a
// real sample of nearby towns (same haversine lookup the Area Map block
// uses — never invented), and this niche's real service list. Best-effort —
// a missing lat/lng or unmapped niche just falls back to generic wording
// (sales_crm_shot_caption_html()), never blocks the PDF build.
$cityRow = infra_city_get((string) $demo['city']);
$nearbyTowns = $cityRow ? array_column(pluscities_area_map_nearby_towns($cityRow, 10), 'name') : [];
$serviceLabels = array_column(sales_crm_niche_services((string) $lead['niche']), 'label');

// packet.pdf: the SAME shot.png wrapped into a US-Letter PDF — not a second
// screenshot, not chromium's own --print-to-pdf (confirmed live that real
// print-mode rendering can make a prospect's own "save ink" print
// stylesheet turn a colored header invisible — see sales_crm_print.php's
// own docblock). Only built if the screenshot itself succeeded, by
// definition, since it's the same file.
$pdfOk = $pngOk && sales_crm_image_file_to_pdf($dir . '/shot.png', $dir . '/packet.pdf', (string) ($rendered['h1'] ?? ''), $nearbyTowns, $serviceLabels);

if (!$pngOk && !$pdfOk) {
    sales_crm_demo_mark_failed($demoId, 'Screenshot and PDF both failed — chromium could not render the preview URL.');
    exit(1);
}

sales_crm_demo_mark_ready(
    $demoId,
    $dir . '/index.html',
    $pngOk ? $dir . '/shot.png' : '',
    $pdfOk ? $dir . '/packet.pdf' : '',
    $townPageCheck
);
exit(0);
