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
 * The print PDF (packet.pdf) is a SEPARATE, shorter swap from the public
 * preview page — PROSPECT_PREVIEW_SPEC.md's "One sheet per demo page:
 * header, hero and first two sections," not the whole page (confirmed live
 * in Phase 3: printing the full page ran 10+ physical pages per lead, which
 * is wasteful for a real mailer). Both swaps reuse the SAME already-fetched
 * homepage HTML — no second fetch.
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

// Print PDF: a second, shorter swap (header, hero, first two sections only),
// rendered straight from a local file:// page, not the public preview URL —
// it needs none of the public routing, and this avoids a redundant HTTP round
// trip through this box's own DNS/vhost for something only this process reads.
// Spec: "One sheet per demo page... with 'Preview for [Company]' at the bottom."
// A compacting stylesheet on TOP of the client's own real CSS — print-only,
// never applied to the public preview page — since the real header/nav plus
// a full hero plus two body sections, at the prospect's own normal web font
// sizing, ran well past one physical page even after the section-count crop
// (confirmed live: 4 pages). Shrinking type/spacing specifically for print
// is the other half of "one sheet," not just picking fewer sections.
$printCompactCss = '<style>@media print { body { font-size: 65% !important; line-height: 1.3 !important; }
    .pluscities-page img { max-height: 220px !important; width: auto !important; }
    .pluscities-page { padding: 0 !important; margin: 0 !important; } }</style>';
$printHtmlWithFooter = $rendered['print_html']
    . '<p style="text-align:center;color:#94a3b8;font-size:9px;margin:10px 0;">Preview for ' . htmlspecialchars($lead['business_name']) . '</p>'
    . $printCompactCss;
$swappedPrint = sales_crm_swap_homepage_content((string) $resp['raw'], $printHtmlWithFooter, $rendered['css'], rtrim($finalUrl, '/') . '/');
$pdfOk = $swappedPrint['ok'] && sales_crm_pdf_from_html($swappedPrint['html'], $dir . '/packet.pdf');

if (!$pngOk && !$pdfOk) {
    sales_crm_demo_mark_failed($demoId, 'Screenshot and PDF both failed — chromium could not render the preview URL.');
    exit(1);
}

sales_crm_demo_mark_ready(
    $demoId,
    $dir . '/index.html',
    $pngOk ? $dir . '/shot.png' : '',
    $pdfOk ? $dir . '/packet.pdf' : ''
);
exit(0);
