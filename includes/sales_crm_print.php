<?php
/**
 * includes/sales_crm_print.php — Phase 3's print packet (SALES_CRM_SPEC.md):
 * the one-page letter (owner, company, town, Scott's name/phone, QR code,
 * reference code), the mailing-label sheet, and combining a batch's letters
 * + demo-page sheets into one PDF "in lead order," plus a matching labels
 * PDF in the same order.
 *
 * Letters/labels are rendered via chromium hitting a local file:// HTML
 * file under a plain (non-hidden) $HOME scratch path, same proven-safe
 * pattern includes/sales_crm_demo.php's screenshot/PDF functions already
 * use for their OUTPUT files — confirmed live that file:// reads also work
 * from that same kind of path (unlike /tmp, which snap-confined chromium
 * silently can't read), so no new HTTP-serving route was needed just for
 * these two.
 */

/**
 * Wraps an existing screenshot PNG into a US-Letter PDF — not chromium's own
 * --print-to-pdf (which emulates @media print). Confirmed live against a
 * real prospect's homepage: their own theme's print stylesheet ("save ink"
 * resets like `@media print{*{background:transparent!important;color:#000
 * !important}}` — a common pattern, not a bug on their end) made a colored
 * header's white text turn invisible white-on-transparent under real print
 * rendering, while the exact same page in normal screen mode (what this PNG
 * already is) renders correctly. We don't know a given prospect's real
 * brand colors to override their print CSS individually, so sidestepping
 * print-media emulation entirely is the reliable fix — works for ANY site's
 * print stylesheet, not just this one.
 *
 * Takes an EXISTING PNG (the demo build's own shot.png, the same image
 * "View image" links to) rather than taking a second screenshot — Scott's
 * explicit call that the print PDF must be "exactly like the online" page;
 * reusing the identical image guarantees that, rather than two
 * independently-taken screenshots that could in principle drift.
 */
function sales_crm_image_file_to_pdf(string $pngPath, string $outPdfPath, string $h1 = '', array $nearbyTowns = [], array $serviceLabels = []): bool
{
    // The screenshot's own height is a generous fixed guess (real content is
    // usually shorter) — trimmed to where the content actually ends so the
    // PDF doesn't waste a near-blank trailing page. Scans from the bottom
    // for the first row that isn't solid near-white, same idea a manual
    // "crop to content" would use, just automated.
    $trimmedPath = sales_crm_trim_screenshot_whitespace($pngPath);
    $sourcePath = $trimmedPath ?: $pngPath;

    $pages = sales_crm_slice_screenshot_into_framed_pages($sourcePath);
    if ($trimmedPath) @unlink($trimmedPath);
    if (!$pages) return false;

    $extraFiles = [];
    // The FAQ + overview live together alone on page 1 — the sample screenshot
    // starts fresh on page 2 (Scott's explicit call: he was "about halfway down
    // the page" under the old layout where the image shared page 1 with the
    // intro; separating them means the sample now always starts at the top of
    // its own page, not partway down whatever's left after the intro's real
    // rendered height). The FAQ (sales_crm_letter_faq_html(), same copy as
    // moretowns.com's own "How it works / Results / Pricing" FAQ) comes FIRST
    // on this page — Scott's explicit call — with the overview/sample-preview
    // box below it, rather than as a whole extra page, to answer "why trust
    // this" objections before the prospect even reaches the letter's own "owe
    // me nothing" close — without growing the packet's total page count.
    $pagesHtml = '<div class="scrm-shot-page" style="page-break-after:always">'
        . sales_crm_letter_faq_html()
        . '<div class="scrm-shot-overview">' . sales_crm_shot_caption_html($h1, $nearbyTowns, $serviceLabels) . '</div>'
        . '</div>';
    foreach ($pages as $i => $imgBytes) {
        $fname = "shot-page-$i.png";
        $extraFiles[$fname] = $imgBytes;
        $isLast = $i === count($pages) - 1;
        $frameClass = $i === 0 ? 'scrm-shot-frame scrm-shot-frame-first' : 'scrm-shot-frame';
        $pagesHtml .= '<div class="scrm-shot-page"' . ($isLast ? '' : ' style="page-break-after:always"') . '>'
            . '<div class="' . $frameClass . '"><img src="' . $fname . '"></div>'
            . '</div>';
    }

    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
        . '@page { size: letter; margin: 0; } body { margin: 0; }'
        . '.scrm-shot-page { width: 8.5in; box-sizing: border-box; padding: 0.3in 0.25in; }'
        . SALES_CRM_SHOT_CAPTION_CSS
        . SALES_CRM_FAQ_CSS
        . '.scrm-shot-overview { margin-top: 0.22in; padding-top: 0.14in; border-top: 1pt solid #ccc; }'
        . '.scrm-shot-frame { border: 2px solid #000; box-sizing: border-box; }'
        . '.scrm-shot-frame-first { margin-top: ' . SALES_CRM_SHOT_FIRST_PAGE_GAP_IN . 'in; }'
        . '.scrm-shot-frame img { width: 100%; display: block; }'
        . '</style></head><body>' . $pagesHtml . '</body></html>';
    return sales_crm_pdf_from_html($html, $outPdfPath, $extraFiles);
}

/**
 * Small breathing gap above the sample screenshot's framed box ON ITS OWN
 * PAGE ONLY (the first slice, which now opens page 2 — the overview text is
 * alone on page 1, see sales_crm_image_file_to_pdf()) rather than starting
 * flush against the page's own 0.3in top padding. Kept in sync with
 * sales_crm_slice_screenshot_into_framed_pages()'s $firstContentPx reserve
 * below, which crops that one slice shorter by exactly this much so the
 * frame + gap still fits inside the physical page instead of overflowing
 * onto an unplanned extra page.
 */
const SALES_CRM_SHOT_FIRST_PAGE_GAP_IN = 0.4;

const SALES_CRM_SHOT_CAPTION_CSS = '
    .scrm-shot-caption{font-family:Arial,Helvetica,sans-serif;color:#14264f;background:#f3f6fc;
        border-left:4pt solid #d7262b;border-radius:0 6pt 6pt 0;box-sizing:border-box;
        padding:.14in .18in}
    .scrm-shot-caption-title{font-size:14.5pt;font-weight:800;margin:0 0 .06in}
    .scrm-shot-caption-title b{color:#d7262b}
    .scrm-shot-caption-sub{font-size:10pt;margin:0 0 .05in}
    .scrm-shot-caption-sub b{color:#d7262b}
    .scrm-shot-caption-list{margin:0;padding-left:.2in;font-size:9.5pt;line-height:1.3}
    .scrm-shot-caption-list li{margin-bottom:.035in}
    .scrm-shot-caption-list li::marker{color:#d7262b}
    .scrm-shot-caption-list b{color:#14264f}
    .scrm-shot-caption-list .em{color:#d7262b;font-weight:700}
    .scrm-shot-caption-list li.result{font-size:11pt;margin:.05in 0}
    .scrm-shot-caption-list li.result b{color:#14264f}
';

/**
 * Fills page 1 alone — same navy/red brand colors as the letter
 * (SALES_CRM_LETTER_CSS). $h1 is the exact same "Primary Keyword in City, ST"
 * string the real sample page's own hero H1 uses (sales_crm_render_prospect_
 * page()'s 'h1' key) — never re-derived separately, so the two can't drift.
 * $nearbyTowns/$serviceLabels are real data (pluscities_area_map_nearby_
 * towns(), sales_crm_niche_services()) — plain names, never invented; each
 * bullet falls back to the original generic wording if its list is empty
 * (e.g. a city with no lat/lng on file yet) rather than printing an empty list.
 */
function sales_crm_shot_caption_html(string $h1 = '', array $nearbyTowns = [], array $serviceLabels = []): string
{
    $title = $h1 !== '' ? h($h1) : 'your new city page';

    $townsBullet = $nearbyTowns
        ? '<b>The towns</b> you want more work from &mdash; here&rsquo;s a sample list to start: '
            . h(implode(', ', array_slice($nearbyTowns, 0, 10))) . ', and there are plenty more where that came from.'
        : '<b>The towns</b> you want more work from &mdash; here&rsquo;s a sample list to start, and there are plenty more where that came from.';

    // Explicit about the mechanism (a page per town, per service) — Scott's
    // call after reviewing the first draft: "this is not clear" that what's
    // being offered is additional pages on the prospect's own site, one for
    // each town/service combination, not just a vague "we'll discuss services."
    $servicesBullet = $serviceLabels
        ? '<b>The services</b> you offer (for each town, we can build <span class="em">a page for each of these services</span>) &mdash; '
            . h(implode(', ', $serviceLabels)) . ' &mdash; and which ones make sense to pair together on the same page.'
        : '<b>The services</b> you offer (for each town, we can build <span class="em">a page for each service</span>) &mdash; and which ones make sense to pair together on the same page.';

    return '<div class="scrm-shot-caption">'
        . '<div class="scrm-shot-caption-title">Sample: <b>' . $title . '</b></div>'
        . '<div class="scrm-shot-caption-sub">On our <b>15-minute call</b>, we&rsquo;ll go over:</div>'
        . '<ul class="scrm-shot-caption-list">'
        . '<li>' . $townsBullet . '</li>'
        . '<li>' . $servicesBullet . '</li>'
        . '<li class="result"><b>The result</b> &mdash; <span class="em">significantly more coverage</span>: dedicated pages for your services, across every town you want more work from.</li>'
        . '<li><b>The sample page below</b>, so you see exactly what you&rsquo;d be getting before you say yes.</li>'
        . '</ul>'
        . '</div>';
}

/**
 * Splits one tall screenshot into US-Letter-page-sized chunks so each
 * printed sheet gets its own quarter-inch side margin + full black border
 * ("looks like a page"), rather than relying on chromium to fragment one
 * continuous bordered box across page breaks — confirmed live that border
 * slicing across chromium's print pagination is unreliable (border showed
 * on some pages, not others, for the same single flowed element). Slicing
 * the image ourselves and giving each page its own independent bordered box
 * sidesteps that entirely.
 *
 * The first slice (which opens its own page, right after the overview page)
 * reserves extra room at the top for a small breathing gap
 * (SALES_CRM_SHOT_FIRST_PAGE_GAP_IN) so that chunk is shorter than the rest.
 *
 * @return string[] PNG bytes, one per page, in top-to-bottom order — empty on failure.
 */
function sales_crm_slice_screenshot_into_framed_pages(string $pngPath): array
{
    if (!function_exists('imagecreatefrompng')) return [];
    $im = @imagecreatefrompng($pngPath);
    if (!$im) return [];
    $w = imagesx($im); $h = imagesy($im);

    $frameWidthIn = 8.0; // 8.5in page - 0.25in margin each side
    $dpi = $w / $frameWidthIn;

    $usableIn = 11 - 0.3 /* top padding */ - 0.3 /* bottom padding */ - 0.06 /* border stroke, both edges */;
    $normalContentPx = (int) round($usableIn * $dpi);
    $firstContentPx = (int) round(($usableIn - SALES_CRM_SHOT_FIRST_PAGE_GAP_IN) * $dpi);

    $pages = [];
    $y = 0;
    while ($y < $h) {
        $chunkH = min($y === 0 ? $firstContentPx : $normalContentPx, $h - $y);
        if ($chunkH <= 0) break;
        $chunk = imagecreatetruecolor($w, $chunkH);
        imagecopy($chunk, $im, 0, 0, 0, $y, $w, $chunkH);
        ob_start();
        imagepng($chunk);
        $pages[] = (string) ob_get_clean();
        imagedestroy($chunk);
        $y += $chunkH;
    }
    imagedestroy($im);
    return $pages;
}

/**
 * Crops a PNG screenshot down to where the real content ends (bottom
 * whitespace removed), returning a new path alongside the original, or null
 * on any failure (caller falls back to the untrimmed image — a wasted blank
 * page is a cosmetic issue, not worth failing the whole build over).
 * Samples every 8th pixel per row rather than every pixel — this only needs
 * a "basically white" signal, not pixel-perfect precision.
 */
function sales_crm_trim_screenshot_whitespace(string $pngPath): ?string
{
    if (!function_exists('imagecreatefrompng')) return null;
    $im = @imagecreatefrompng($pngPath);
    if (!$im) return null;
    $w = imagesx($im); $h = imagesy($im);

    $isRowWhite = function (int $y) use ($im, $w): bool {
        for ($x = 0; $x < $w; $x += 8) {
            $rgb = imagecolorat($im, $x, $y);
            $r = ($rgb >> 16) & 0xFF; $g = ($rgb >> 8) & 0xFF; $b = $rgb & 0xFF;
            if ($r < 250 || $g < 250 || $b < 250) return false;
        }
        return true;
    };

    $lastContentRow = 0;
    for ($y = $h - 1; $y >= 0; $y--) {
        if (!$isRowWhite($y)) { $lastContentRow = $y; break; }
    }
    $newHeight = min($h, $lastContentRow + 40); // small bottom margin, not a hard crop right at the last pixel
    if ($newHeight >= $h - 5) { imagedestroy($im); return null; } // nothing worth trimming

    $cropped = imagecreatetruecolor($w, $newHeight);
    imagecopy($cropped, $im, 0, 0, 0, 0, $w, $newHeight);
    $outPath = dirname($pngPath) . '/trimmed.png';
    $ok = imagepng($cropped, $outPath);
    imagedestroy($im); imagedestroy($cropped);
    return $ok ? $outPath : null;
}

function sales_crm_generate_qr(string $data, string $outPngPath): bool
{
    $cmd = sprintf('qrencode -o %s -s 8 -m 2 %s 2>&1', escapeshellarg($outPngPath), escapeshellarg($data));
    exec($cmd, $out, $code);
    return $code === 0 && is_file($outPngPath) && filesize($outPngPath) > 0;
}

/** Renders raw HTML to a PDF via chromium + a local file:// page, reusing sales_crm_demo.php's scratch-dir/cleanup helpers. */
function sales_crm_pdf_from_html(string $html, string $outPdfPath, array $extraFiles = []): bool
{
    $scratch = sales_crm_chromium_scratch_dir();
    $htmlPath = $scratch . '/page.html';
    file_put_contents($htmlPath, $html);
    foreach ($extraFiles as $name => $bytes) file_put_contents($scratch . '/' . $name, $bytes);

    $profileDir = $scratch . '/profile';
    $scratchPdf = $scratch . '/out.pdf';
    $cmd = sprintf(
        'google-chrome-stable --headless --no-sandbox --disable-gpu --user-data-dir=%s --print-to-pdf=%s --no-pdf-header-footer --no-margins %s 2>&1',
        escapeshellarg($profileDir), escapeshellarg($scratchPdf), escapeshellarg('file://' . $htmlPath)
    );
    exec($cmd, $out, $code);
    $ok = $code === 0 && is_file($scratchPdf) && filesize($scratchPdf) > 0 && @copy($scratchPdf, $outPdfPath);
    if (!$ok) error_log('sales_crm_pdf_from_html failed (code ' . $code . '): ' . implode("\n", $out));
    sales_crm_rrmdir($scratch);
    return $ok;
}

// Transcribed verbatim from the MoreTowns-letter-package's letter-template.html
// (Scott's exact design — "don't redesign it"). Only the logo SVG moved into
// its own constant since it's identical on every letter.
const SALES_CRM_LETTER_CSS = '
    @page{size:Letter;margin:0}*{box-sizing:border-box;margin:0;padding:0;-webkit-print-color-adjust:exact;print-color-adjust:exact}
    body{font:11.5pt/1.4 "Liberation Sans",Arial,sans-serif;color:#14264f;background:#fff}
    .letter-page{width:8.5in;height:11in;padding:.4in .7in .3in;position:relative}
    .top{display:flex;justify-content:space-between;align-items:flex-start}
    .logo svg{width:4.487in;height:auto;display:block;margin-left:-.03in}
    .tag{margin-left:-.03in;font-size:17pt;font-weight:800;letter-spacing:-.2pt;line-height:1.15;margin-top:8pt}em{font-style:normal;color:#d7262b}
    .qr{text-align:center;font-size:10pt;font-weight:700;line-height:1.3}.qr img{width:1.02in;display:block;margin:0 auto 3pt}
    .body{margin-top:9pt}.body p{margin-bottom:7pt}
    .ask{font-size:20pt;font-weight:800;line-height:1.2;margin:9pt 0 3pt}
    h2{font-size:15pt;margin:9pt 0 7pt}
    .s{display:flex;gap:.17in;align-items:center;margin-bottom:4pt}.s b{font-size:12.5pt;display:block}
    .n{flex:none;width:.44in;height:.44in;border-radius:50%;background:#14264f;color:#fff;font-size:20pt;font-weight:800;display:flex;align-items:center;justify-content:center;line-height:1}
    .offer{margin:9pt 0 8pt;background:#e9edf7;border-top:3pt solid #d7262b;padding:7pt 10pt 8pt}
    .offer h2{margin:0;font-size:15.5pt;line-height:1.2;font-weight:800;letter-spacing:-.2pt}
    .offer h2 em{font-style:normal;color:#d7262b}
    .offer p{margin-top:4pt;font-size:10.5pt}
    .say{text-align:center;margin:8pt 0 9pt}.say i{display:block}.say b{display:block;font-size:11pt;line-height:1.3;margin-top:1pt}.say i{font:italic 17pt/1.2 "Liberation Serif",Georgia,serif}
    .cta{background:#14264f;color:#fff;padding:7pt 16pt 7pt 8pt;display:flex;align-items:center;gap:.2in}
    .cta img{width:1.15in;display:block}.cta .m{flex:1}.cta .big{font-size:19pt;font-weight:800;line-height:1.15;margin-bottom:3pt}
    .cta .r{text-align:right}.cta .ph{font-size:18pt;font-weight:800;white-space:nowrap}
    .call{margin-top:8pt}.sign{margin-top:.4in;font-weight:700}.ti{font-weight:400;line-height:1.25}.ps{margin-top:6pt}
    .sign{position:relative}.ref{position:absolute;right:0;bottom:2pt;font:9pt "Liberation Mono",monospace;color:#667}
';

/**
 * Shared with the overview/caption page (sales_crm_image_file_to_pdf()) —
 * both the letter and the sample-PDF pipeline render this same FAQ block,
 * on different pages depending on which packet layout is in use, so the
 * CSS lives standalone rather than nested in one or the other's constant.
 */
const SALES_CRM_FAQ_CSS = '
    .faq-eyebrow{font-size:9pt;font-weight:800;letter-spacing:.5pt;text-transform:uppercase;color:#d7262b;margin-bottom:3pt}
    .faq-title{font-size:16pt;font-weight:800;margin-bottom:8pt}
    .faq-cols{display:flex;gap:.25in}
    .faq-col{flex:1}
    .faq-cat{font-size:8.5pt;font-weight:800;letter-spacing:.3pt;text-transform:uppercase;color:#14264f;text-decoration:underline;margin:8pt 0 4pt}
    .faq-cat:first-child{margin-top:0}
    .faq-q{font-size:9pt;font-weight:700;margin-bottom:1pt}
    .faq-a{font-size:8pt;line-height:1.3;margin-bottom:6pt;color:#333}
';

/**
 * Letter page 2 — a general "why trust this" FAQ, not the per-city niche
 * FAQ already baked into the sample screenshot (sales_crm_render.php's
 * pluscities_write_faq_block(), e.g. "septic pumping FAQs for Keller" —
 * a completely different, unrelated block). Content transcribed verbatim
 * from moretowns.com's own live 3-category FAQ (How it works / Results /
 * Pricing), not reworded, so the mailer and the site a prospect lands on
 * never say two different things about the same offer.
 */
function sales_crm_letter_faq_html(): string
{
    $cols = [
        'How it works' => [
            ['Do I need a new website?', 'No. Your website stays the way it is. We add the town pages to it.'],
            ['What changes on my site?', 'One link in your footer, called Service Area. It opens a page that lists all your town pages.'],
            ['Does it work with my website?', 'It works with WordPress, which many small companies use. Not sure what you have? Send us your web address and we&rsquo;ll check.'],
            ['Who gets the calls?', 'You do. Your pages use a tracking number that rings your phone, so you can see every call.'],
        ],
        'Results' => [
            ['How soon will I see calls?', 'It depends on the town and the trade, and nobody can honestly promise you a spot on Google. Your dashboard shows you exactly what comes in.'],
        ],
        'Pricing' => [
            ['When does my monthly fee start?', 'Not until you&rsquo;ve gotten 5 counted calls lasting 60 seconds or more. The $99 to get started is the only cost before that.'],
            ['What makes a call count?', 'A counted call is one from your town pages that lasts 60 seconds or more. Spam and wrong numbers don&rsquo;t count.'],
            ['Can I cancel anytime?', 'Yes. There&rsquo;s no long-term contract &mdash; cancel whenever you want.'],
            ['What happens to my pages if I cancel?', 'You can buy out the pages to keep them permanently. Otherwise, they come down.'],
            ['What if I want more towns, or I&rsquo;m in a different trade?', 'Your price depends on how many towns you want covered and your industry. Just ask.'],
        ],
    ];

    $colsHtml = '';
    foreach ($cols as $cat => $items) {
        $colsHtml .= '<div class="faq-col"><div class="faq-cat">' . h($cat) . '</div>';
        foreach ($items as [$q, $a]) {
            $colsHtml .= '<div class="faq-q">' . $q . '</div><div class="faq-a">' . $a . '</div>';
        }
        $colsHtml .= '</div>';
    }

    return '<div class="faq-eyebrow">What owners ask us</div>'
        . '<div class="faq-title">FAQ</div>'
        . '<div class="faq-cols">' . $colsHtml . '</div>';
}

const SALES_CRM_LETTER_LOGO_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 675 94" width="675" height="94" role="img" aria-label="MoreTowns"><g transform="scale(.74)"><defs><mask id="g1" maskUnits="userSpaceOnUse" x="-20" y="-20" width="900" height="200"><rect x="-20" y="-20" width="900" height="200" fill="#fff"/><path transform="translate(8.00 10.72) scale(0.44)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="19.9" stroke-linejoin="round"/><path transform="translate(104.00 7.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="18.0" stroke-linejoin="round"/><path transform="translate(142.00 42.96) scale(0.42)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="20.7" stroke-linejoin="round"/><path transform="translate(94.00 64.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="18.0" stroke-linejoin="round"/><path transform="translate(34.00 9.20) scale(0.9)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="11.8" stroke-linejoin="round"/></mask><mask id="g2" maskUnits="userSpaceOnUse" x="-20" y="-20" width="900" height="200"><rect x="-20" y="-20" width="900" height="200" fill="#fff"/><path transform="translate(104.00 7.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="18.0" stroke-linejoin="round"/><path transform="translate(142.00 42.96) scale(0.42)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="20.7" stroke-linejoin="round"/><path transform="translate(94.00 64.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="18.0" stroke-linejoin="round"/><path transform="translate(34.00 9.20) scale(0.9)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="11.8" stroke-linejoin="round"/></mask><mask id="g3" maskUnits="userSpaceOnUse" x="-20" y="-20" width="900" height="200"><rect x="-20" y="-20" width="900" height="200" fill="#fff"/><path transform="translate(142.00 42.96) scale(0.42)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="20.7" stroke-linejoin="round"/><path transform="translate(94.00 64.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="18.0" stroke-linejoin="round"/><path transform="translate(34.00 9.20) scale(0.9)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="11.8" stroke-linejoin="round"/></mask><mask id="g4" maskUnits="userSpaceOnUse" x="-20" y="-20" width="900" height="200"><rect x="-20" y="-20" width="900" height="200" fill="#fff"/><path transform="translate(94.00 64.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="18.0" stroke-linejoin="round"/><path transform="translate(34.00 9.20) scale(0.9)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="11.8" stroke-linejoin="round"/></mask><mask id="g5" maskUnits="userSpaceOnUse" x="-20" y="-20" width="900" height="200"><rect x="-20" y="-20" width="900" height="200" fill="#fff"/><path transform="translate(34.00 9.20) scale(0.9)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7Z" fill="#000" stroke="#000" stroke-width="11.8" stroke-linejoin="round"/></mask></defs><g mask="url(#g1)"><path transform="translate(0.50 66.60) scale(0.45)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7ZM50 30A16 16 0 1 0 50 62A16 16 0 1 0 50 30Z" fill="#14264f" fill-rule="evenodd"/></g><g mask="url(#g2)"><path transform="translate(8.00 10.72) scale(0.44)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7ZM50 30A16 16 0 1 0 50 62A16 16 0 1 0 50 30Z" fill="#14264f" fill-rule="evenodd"/></g><g mask="url(#g3)"><path transform="translate(104.00 7.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7ZM50 30A16 16 0 1 0 50 62A16 16 0 1 0 50 30Z" fill="#14264f" fill-rule="evenodd"/></g><g mask="url(#g4)"><path transform="translate(142.00 42.96) scale(0.42)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7ZM50 30A16 16 0 1 0 50 62A16 16 0 1 0 50 30Z" fill="#14264f" fill-rule="evenodd"/></g><g mask="url(#g5)"><path transform="translate(94.00 64.00) scale(0.5)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7ZM50 30A16 16 0 1 0 50 62A16 16 0 1 0 50 30Z" fill="#14264f" fill-rule="evenodd"/></g><g><path transform="translate(34.00 9.20) scale(0.9)" d="M50 112L17.6 72.7A42 42 0 1 1 82.4 72.7ZM50 30A16 16 0 1 0 50 62A16 16 0 1 0 50 30Z" fill="#d7262b" fill-rule="evenodd"/></g></g><path d="M146.76 71V22H159.15L172.17 41.32L185.26 22H197.65V71H186.38V39.5L172.24 60.22L158.03 39.5V71ZM221.52 71.84Q215.99 71.84 211.79 69.5Q207.59 67.15 205.18 63.02Q202.76 58.89 202.76 53.5Q202.76 48.11 205.1 43.98Q207.45 39.85 211.69 37.5Q215.92 35.16 221.31 35.16Q226.84 35.16 231.07 37.5Q235.31 39.85 237.66 43.98Q240 48.11 240 53.5Q240 58.89 237.66 63.02Q235.31 67.15 231.11 69.5Q226.91 71.84 221.52 71.84ZM221.52 61.76Q223.62 61.76 225.26 60.71Q226.91 59.66 227.85 57.8Q228.8 55.95 228.8 53.5Q228.8 51.05 227.85 49.19Q226.91 47.34 225.23 46.29Q223.55 45.24 221.38 45.24Q219.21 45.24 217.53 46.29Q215.85 47.34 214.9 49.19Q213.96 51.05 213.96 53.5Q213.96 55.95 214.9 57.8Q215.85 59.66 217.56 60.71Q219.28 61.76 221.52 61.76ZM243.92 71V36H254.84V42.51Q257.01 39.22 260.37 37.54Q263.73 35.86 267.23 35.86V46.5Q264.01 46.5 261.17 47.2Q258.34 47.9 256.59 49.33Q254.84 50.77 254.84 53.01V71ZM287.18 71.84Q281.72 71.84 277.52 69.5Q273.32 67.15 270.94 63.02Q268.56 58.89 268.56 53.5Q268.56 48.04 270.98 43.91Q273.39 39.78 277.59 37.47Q281.79 35.16 287.32 35.16Q292.29 35.16 296.28 37.54Q300.27 39.92 302.62 44.61Q304.96 49.3 304.96 56.3H279.9Q280.25 59.31 282.38 61.09Q284.52 62.88 287.46 62.88Q290.05 62.88 291.84 61.72Q293.62 60.57 294.32 58.82L303.98 62.11Q302.58 65.4 300.02 67.57Q297.47 69.74 294.18 70.79Q290.89 71.84 287.18 71.84ZM280.18 49.02H293.55Q293.27 46.92 292.22 45.7Q291.17 44.47 289.77 43.95Q288.37 43.42 286.97 43.42Q285.64 43.42 284.17 43.95Q282.7 44.47 281.62 45.7Q280.53 46.92 280.18 49.02Z" fill="#14264f"/><path d="M320.01 71V32.36H305.73V22H345.49V32.36H331.21V71ZM365.65 71.84Q360.12 71.84 355.92 69.5Q351.72 67.15 349.31 63.02Q346.89 58.89 346.89 53.5Q346.89 48.11 349.24 43.98Q351.58 39.85 355.82 37.5Q360.05 35.16 365.44 35.16Q370.97 35.16 375.21 37.5Q379.44 39.85 381.79 43.98Q384.13 48.11 384.13 53.5Q384.13 58.89 381.79 63.02Q379.44 67.15 375.24 69.5Q371.04 71.84 365.65 71.84ZM365.65 61.76Q367.75 61.76 369.4 60.71Q371.04 59.66 371.99 57.8Q372.93 55.95 372.93 53.5Q372.93 51.05 371.99 49.19Q371.04 47.34 369.36 46.29Q367.68 45.24 365.51 45.24Q363.34 45.24 361.66 46.29Q359.98 47.34 359.04 49.19Q358.09 51.05 358.09 53.5Q358.09 55.95 359.04 57.8Q359.98 59.66 361.7 60.71Q363.41 61.76 365.65 61.76ZM397.08 71 385.18 36H396.31L402.75 56.44L409.19 36H419.97L426.2 55.95L432.78 36H443.91L431.94 71H421.23L414.51 49.09L407.79 71ZM446.78 71V36H457.07L457.49 40.48Q459.24 37.96 461.76 36.56Q464.28 35.16 467.43 35.16Q471.63 35.16 474.5 36.88Q477.37 38.59 478.81 42.09Q480.24 45.59 480.24 51.05V71H469.32V53.08Q469.32 50.28 468.69 48.63Q468.06 46.99 466.91 46.22Q465.75 45.45 464.07 45.38Q460.92 45.31 459.31 47.09Q457.7 48.88 457.7 52.52V71ZM498.65 71.84Q495.22 71.84 492.25 70.83Q489.27 69.81 487.1 67.95Q484.93 66.1 483.88 63.44L492.84 59.66Q493.75 61.48 495.36 62.35Q496.97 63.23 498.65 63.23Q500.4 63.23 501.38 62.63Q502.36 62.04 502.36 60.99Q502.36 59.87 501.35 59.24Q500.33 58.61 498.44 58.12L495.43 57.35Q490.53 56.09 487.91 53.19Q485.28 50.28 485.28 46.43Q485.28 41.04 488.99 38.1Q492.7 35.16 499.28 35.16Q502.99 35.16 505.83 36.14Q508.66 37.12 510.59 38.91Q512.51 40.69 513.35 43.07L504.67 46.64Q504.18 45.24 502.68 44.5Q501.17 43.77 499.35 43.77Q497.81 43.77 496.97 44.43Q496.13 45.1 496.13 46.22Q496.13 47.06 497.15 47.66Q498.16 48.25 500.12 48.74L503.83 49.65Q507.12 50.49 509.36 52.2Q511.6 53.92 512.72 56.2Q513.84 58.47 513.84 61.06Q513.84 64.35 511.92 66.77Q509.99 69.18 506.56 70.51Q503.13 71.84 498.65 71.84Z" fill="#14264f"/><path d="M523.43 72.05Q520.77 72.05 518.88 70.16Q516.99 68.27 516.99 65.61Q516.99 63.02 518.88 61.13Q520.77 59.24 523.43 59.24Q526.02 59.24 527.91 61.13Q529.8 63.02 529.8 65.61Q529.8 68.27 527.91 70.16Q526.02 72.05 523.43 72.05ZM552.34 71.84Q546.74 71.84 542.37 69.5Q537.99 67.15 535.54 62.98Q533.09 58.82 533.09 53.5Q533.09 48.11 535.54 43.98Q537.99 39.85 542.3 37.5Q546.6 35.16 552.2 35.16Q557.59 35.16 562.07 37.89Q566.55 40.62 568.51 45.8L558.15 49.3Q557.38 47.62 555.6 46.53Q553.81 45.45 551.64 45.45Q549.47 45.45 547.83 46.47Q546.18 47.48 545.24 49.3Q544.29 51.12 544.29 53.5Q544.29 55.88 545.24 57.66Q546.18 59.45 547.89 60.5Q549.61 61.55 551.78 61.55Q553.95 61.55 555.7 60.43Q557.45 59.31 558.29 57.49L568.65 60.99Q566.62 66.24 562.17 69.04Q557.73 71.84 552.34 71.84ZM588.81 71.84Q583.28 71.84 579.08 69.5Q574.88 67.15 572.47 63.02Q570.05 58.89 570.05 53.5Q570.05 48.11 572.4 43.98Q574.74 39.85 578.98 37.5Q583.21 35.16 588.6 35.16Q594.13 35.16 598.37 37.5Q602.6 39.85 604.95 43.98Q607.29 48.11 607.29 53.5Q607.29 58.89 604.95 63.02Q602.6 67.15 598.4 69.5Q594.2 71.84 588.81 71.84ZM588.81 61.76Q590.91 61.76 592.56 60.71Q594.2 59.66 595.14 57.8Q596.09 55.95 596.09 53.5Q596.09 51.05 595.14 49.19Q594.2 47.34 592.52 46.29Q590.84 45.24 588.67 45.24Q586.5 45.24 584.82 46.29Q583.14 47.34 582.2 49.19Q581.25 51.05 581.25 53.5Q581.25 55.95 582.2 57.8Q583.14 59.66 584.86 60.71Q586.57 61.76 588.81 61.76ZM611.21 71V36H621.5L621.92 40.41Q623.6 37.82 626.09 36.49Q628.57 35.16 631.58 35.16Q635.92 35.16 638.76 36.94Q641.59 38.73 642.92 42.37Q644.53 38.87 647.33 37.02Q650.13 35.16 653.63 35.16Q659.93 35.16 663.12 39.01Q666.3 42.86 666.23 50.98V71H655.31V53.08Q655.31 50.28 654.72 48.63Q654.12 46.99 653 46.22Q651.88 45.45 650.34 45.38Q647.33 45.31 645.76 47.09Q644.18 48.88 644.18 52.52V71H633.26V53.08Q633.26 50.28 632.67 48.63Q632.07 46.99 630.95 46.22Q629.83 45.45 628.29 45.38Q625.28 45.31 623.71 47.09Q622.13 48.88 622.13 52.52V71Z" fill="#14264f"/></svg>';

/** Spells 1-10 for the "first [N] companies" sentence — digits otherwise (never expected in practice). */
function sales_crm_number_word(int $n): string
{
    $words = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten'];
    return $words[$n] ?? (string) $n;
}

/** "Septic tank pumping" -> "septic tank pumping", but "HVAC repair" -> "HVAC repair" — preserves any word that's already an all-caps acronym (2+ letters). */
function sales_crm_lowercase_service_label(string $label): string
{
    $words = preg_split('/(\s+)/', $label, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$label];
    foreach ($words as &$w) {
        $bare = rtrim($w, ',.');
        $isAcronym = $bare !== '' && $bare === strtoupper($bare) && preg_match('/[A-Z]{2,}/', $bare);
        if (!$isAcronym) $w = strtolower($w);
    }
    return implode('', $words);
}

/** "Planned mail date" (today, since the letter is built at mail time) + the configured days-to-first-call, moved to the following Monday if it lands on a weekend. */
function sales_crm_call_date(): string
{
    $ts = strtotime('+' . SALES_CRM_DAYS_TO_FIRST_CALL . ' days');
    $dow = (int) gmdate('N', $ts); // 1=Mon ... 7=Sun
    if ($dow === 6) $ts = strtotime('+2 days', $ts);
    elseif ($dow === 7) $ts = strtotime('+1 day', $ts);
    return gmdate('l, F j', $ts);
}

/**
 * One page, Scott's MoreTowns-branded design (MoreTowns-letter-package,
 * 2026-12-30 — "don't redesign it," only the bracketed fields are filled
 * in): logo + QR to the live preview, the pitch, a numbered "how it works,"
 * the per-trade cost line and optional quote (both from the Parameters
 * tab), a calendar-QR call-to-action band, the call date, and the
 * reference code tucked under the (hand-signed — never a rendered
 * signature image) sign-off.
 *
 * Returns null when the "your website doesn't have a page for [Town]"
 * claim can't be honestly made — sales_crm_check_existing_town_page()
 * (includes/sales_crm_demo.php) already ran at build time and the result is
 * on the demo row. Per Scott's own bar, only a 'clear' result mails this
 * letter at all; 'exists' or 'unknown' means the caller must skip and flag
 * the lead instead of guessing or inventing alternate copy.
 */
function sales_crm_letter_html(array $lead, array $demo): ?string
{
    if (($demo['town_page_check'] ?? '') !== 'clear') return null;

    $settings = sales_crm_settings_get();
    $business = (string) $lead['business_name'];
    require_once __DIR__ . '/../admin/infra/lib/cities.php';
    $cityRow = function_exists('infra_city_get') ? infra_city_get((string) $demo['city']) : null;
    $town = $cityRow['city'] ?? (string) $demo['city']; // town only, no state
    $ref = sales_crm_reference_code((int) $lead['id']);
    $previewUrl = rtrim(MORETOWNS_PREVIEW_BASE_URL, '/') . '/preview/' . $demo['token'];

    $ownerFirst = trim((string) ($lead['owner_name'] ?? ''));
    $ownerFirst = $ownerFirst !== '' ? trim(explode(' ', $ownerFirst)[0]) : '';
    $greeting = $ownerFirst !== '' ? 'Hi ' . h($ownerFirst) . ',' : 'To the owner of ' . h($business) . ',';

    $serviceLabel = (string) $demo['service'];
    foreach (sales_crm_niche_services((string) $lead['niche']) as $svc) {
        if ($svc['slug'] === $demo['service']) { $serviceLabel = $svc['label']; break; }
    }
    $serviceLabel = sales_crm_lowercase_service_label($serviceLabel);

    $trade = $settings['trades'][(string) $lead['niche']] ?? null;
    $monthlyPrice = $trade ? '$' . number_format((float) $trade['price'], 0) : '';
    $callDate = sales_crm_call_date();
    $phone = (string) $settings['sender_phone'];
    $calendarLink = (string) $settings['calendar_link'];
    $calendarUrl = preg_match('#^https?://#i', $calendarLink) ? $calendarLink : 'https://' . $calendarLink;

    $scratch = sales_crm_chromium_scratch_dir();
    $previewQrB64 = sales_crm_qr_data_uri($previewUrl, $scratch . '/qr-preview.png');
    $calendarQrB64 = sales_crm_qr_data_uri($calendarUrl, $scratch . '/qr-calendar.png');
    sales_crm_rrmdir($scratch);

    $quoteHtml = '';
    if (!empty($settings['quote_enabled'])) {
        $quoteHtml = '<div class="say"><i>&ldquo;' . h((string) $settings['quote_text']) . '&rdquo;</i><b>' . h((string) $settings['quote_name']) . '</b></div>';
    }

    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>MoreTowns letter</title><style>' . SALES_CRM_LETTER_CSS . '</style></head><body>'
        . '<div class="letter-page">'
        . '<div class="top"><div><div class="logo">' . SALES_CRM_LETTER_LOGO_SVG . '</div>'
        . '<div class="tag">More towns.<br>More customers.<br><em>More jobs.</em></div></div>'
        . '<div class="qr">' . ($previewQrB64 !== '' ? '<img src="' . $previewQrB64 . '" alt="QR code">' : '') . 'See your<br>' . h($town) . ' page</div></div>'
        . '<div class="body"><p>' . $greeting . '</p>'
        . '<p>When someone in ' . h($town) . ' needs ' . h($serviceLabel) . ', they go online and look for a company that works in '
        . h($town) . '. Your website doesn&rsquo;t have a page for that, so you&rsquo;re easy to miss.</p>'
        . '<p><b>So I built you one.</b> It&rsquo;s right behind this letter, with your name and phone number on it.</p>'
        . '<div class="ask">Give me <em>15 minutes</em> to show you how it works.</div>'
        . '<p>If you like it, we can do the same for the other towns you want. If you don&rsquo;t, you owe me nothing.</p></div>'
        . '<h2>Here&rsquo;s how easy it is</h2>'
        . '<div class="s"><div class="n">1</div><div><b>You pick the towns and the services.</b>Tell me where you want more work, and what kind.</div></div>'
        . '<div class="s"><div class="n">2</div><div><b>We do all the work.</b>We tailor the pages to your towns, host them and keep them updated for Google and AI.</div></div>'
        . '<div class="s"><div class="n">3</div><div><b>We connect them to your site.</b>One small plugin and they&rsquo;re on. No rebuild, no downtime, and the calls go straight to you.</div></div>'
        . '<div class="s"><div class="n">4</div><div><b>You see the results.</b>Your dashboard shows the calls your pages bring in, so you know what you&rsquo;re paying for.</div></div>'
        . '<div class="offer"><h2>$99 to start. <em>No monthly fee</em> until you get 5 counted calls.</h2>'
        . '<p>A counted call lasts a minute or more.' . ($monthlyPrice !== '' ? ' After five, plans start at ' . h($monthlyPrice) . ' a month.' : '') . ' Cancel anytime.</p></div>'
        . $quoteHtml
        . '<div class="cta">' . ($calendarQrB64 !== '' ? '<img src="' . $calendarQrB64 . '" alt="Calendar QR code">' : '')
        . '<div class="m"><div class="big">Let&rsquo;s set up our 15 minutes.</div>Scan to pick a time, or go to<br><b>' . h($calendarLink) . '</b></div>'
        . '<div class="r">Or call or text me<div class="ph">' . h($phone) . '</div></div></div>'
        . '<p class="call">If I don&rsquo;t hear from you first, I&rsquo;ll call you ' . h($callDate) . ' to set it up.</p>'
        . '<div class="sign">' . h(SALES_CRM_SENDER_FULL_NAME) . '<div class="ti">Co-Founder</div><div class="ref">' . h($ref) . '</div></div>'
        . '<p class="ps"><b>P.S.</b> Your ' . h($town) . ' page is a private preview. Nothing on your website has changed.</p>'
        . '</div>'
        . '</body></html>';
}

/** Generates a QR PNG and returns it as a data: URI, or '' on failure — shared by both QR codes on the letter. */
function sales_crm_qr_data_uri(string $data, string $outPngPath): string
{
    if (!sales_crm_generate_qr($data, $outPngPath)) return '';
    return 'data:image/png;base64,' . base64_encode((string) file_get_contents($outPngPath));
}

const SALES_CRM_LABELS_CSS = '
    @page { size: letter; margin: 0; }
    body { margin: 0; }
    .scrm-labels-page {
        width: 8.5in; height: 11in; box-sizing: border-box;
        padding: 0.5in 0.1875in; /* Avery 5160: 0.5in top/bottom, 0.1875in sides */
        display: grid; grid-template-columns: repeat(3, 2.625in); column-gap: 0.125in;
        grid-auto-rows: 1in; row-gap: 0;
    }
    .scrm-label {
        width: 2.625in; height: 1in; box-sizing: border-box; padding: 0.12in 0.18in;
        font-family: Arial, Helvetica, sans-serif; font-size: 10pt; line-height: 1.35; overflow: hidden;
    }
';

/** One Avery-5160-layout sheet per 30 leads, in the same order as the combined packet. */
function sales_crm_labels_html(array $leads): string
{
    $cells = '';
    $i = 0;
    foreach ($leads as $lead) {
        if ($i > 0 && $i % 30 === 0) $cells .= '</div><div class="scrm-labels-page">'; // 30 labels/page (Avery 5160) — start a new page
        $name = trim((string) $lead['owner_name']) !== '' ? $lead['owner_name'] : (string) $lead['business_name'];
        $cells .= '<div class="scrm-label">'
            . h($name) . '<br>'
            . h((string) $lead['mailing_street']) . '<br>'
            . h((string) $lead['mailing_city']) . ', ' . h((string) $lead['mailing_state']) . ' ' . h((string) $lead['mailing_zip'])
            . '</div>';
        $i++;
    }
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . SALES_CRM_LABELS_CSS . '</style></head><body>'
        . '<div class="scrm-labels-page">' . $cells . '</div>'
        . '</body></html>';
}

/**
 * Builds the whole batch print packet: for each lead (in order) a letter +
 * its own demo page sheet(s), all pdfunite'd into one combined PDF "in lead
 * order" per the spec, plus a separate matching labels PDF in the same
 * order — so packet #1 and label #1 are the same lead when Scott prints
 * both and pairs them up by hand.
 *
 * Only demos with status="ready" are included — a batch member that failed
 * never silently gets an empty/placeholder page in its place.
 *
 * @return array{ok:bool,combined_pdf:?string,labels_pdf:?string,msg:string,included:int,skipped:array}
 */
function sales_crm_build_batch_packet(array $demoIds): array
{
    $demos = sales_crm_batch_status($demoIds);
    $perLeadPdfs = [];
    $leadsInOrder = [];
    $skipped = [];

    $outDir = sales_state_dir() . '/sales_crm_print_jobs/' . bin2hex(random_bytes(8));
    mkdir($outDir, 0775, true);

    foreach ($demos as $demo) {
        if ($demo['status'] !== 'ready' || $demo['pdf_path'] === '') {
            $skipped[] = ['lead_id' => (int) $demo['lead_id'], 'reason' => 'Demo not ready (' . $demo['status'] . ')'];
            continue;
        }
        $lead = sales_get_prospect((int) $demo['lead_id']);
        if (!$lead) { $skipped[] = ['lead_id' => (int) $demo['lead_id'], 'reason' => 'Lead no longer exists']; continue; }

        $letterHtml = sales_crm_letter_html($lead, $demo);
        if ($letterHtml === null) {
            $reason = ($demo['town_page_check'] ?? '') === 'exists'
                ? 'Needs manual check: ' . $lead['domain'] . ' already appears to have a page for this town'
                : 'Needs manual check: could not verify whether a page for this town already exists on ' . $lead['domain'];
            $skipped[] = ['lead_id' => (int) $demo['lead_id'], 'reason' => $reason];
            continue;
        }

        $letterPdf = $outDir . '/' . $demo['id'] . '_letter.pdf';
        if (!sales_crm_pdf_from_html($letterHtml, $letterPdf)) {
            $skipped[] = ['lead_id' => (int) $demo['lead_id'], 'reason' => 'Letter generation failed'];
            continue;
        }

        $leadPdf = $outDir . '/' . $demo['id'] . '_combined.pdf';
        $cmd = sprintf('pdfunite %s %s %s 2>&1', escapeshellarg($letterPdf), escapeshellarg($demo['pdf_path']), escapeshellarg($leadPdf));
        exec($cmd, $out, $code);
        if ($code !== 0 || !is_file($leadPdf)) {
            $skipped[] = ['lead_id' => (int) $demo['lead_id'], 'reason' => 'Could not combine letter + page sheet'];
            continue;
        }

        $perLeadPdfs[] = $leadPdf;
        $leadsInOrder[] = $lead;
    }

    if (!$perLeadPdfs) {
        return ['ok' => false, 'combined_pdf' => null, 'labels_pdf' => null, 'msg' => 'Nothing ready to print.', 'included' => 0, 'skipped' => $skipped];
    }

    $combinedPdf = $outDir . '/combined.pdf';
    $cmd = 'pdfunite ' . implode(' ', array_map('escapeshellarg', $perLeadPdfs)) . ' ' . escapeshellarg($combinedPdf) . ' 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0 || !is_file($combinedPdf)) {
        return ['ok' => false, 'combined_pdf' => null, 'labels_pdf' => null, 'msg' => 'Could not assemble the combined PDF.', 'included' => 0, 'skipped' => $skipped];
    }

    $labelsPdf = $outDir . '/labels.pdf';
    if (!sales_crm_pdf_from_html(sales_crm_labels_html($leadsInOrder), $labelsPdf)) {
        return ['ok' => true, 'combined_pdf' => $combinedPdf, 'labels_pdf' => null, 'msg' => 'Combined PDF ready; labels PDF failed.', 'included' => count($perLeadPdfs), 'skipped' => $skipped];
    }

    return ['ok' => true, 'combined_pdf' => $combinedPdf, 'labels_pdf' => $labelsPdf, 'msg' => '', 'included' => count($perLeadPdfs), 'skipped' => $skipped];
}
