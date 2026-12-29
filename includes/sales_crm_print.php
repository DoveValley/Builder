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
function sales_crm_image_file_to_pdf(string $pngPath, string $outPdfPath): bool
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
    $pagesHtml = '';
    foreach ($pages as $i => $imgBytes) {
        $fname = "shot-page-$i.png";
        $extraFiles[$fname] = $imgBytes;
        $isLast = $i === count($pages) - 1;
        $caption = $i === 0
            ? '<div class="scrm-shot-caption">Sample: your website with a new city landing page</div>'
            : '';
        $pagesHtml .= '<div class="scrm-shot-page"' . ($isLast ? '' : ' style="page-break-after:always"') . '>'
            . $caption
            . '<div class="scrm-shot-frame"><img src="' . $fname . '"></div>'
            . '</div>';
    }

    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
        . '@page { size: letter; margin: 0; } body { margin: 0; }'
        . '.scrm-shot-page { width: 8.5in; box-sizing: border-box; padding: 0.3in 0.25in; }'
        . '.scrm-shot-caption { font-family: Arial, Helvetica, sans-serif; font-size: 11pt; color: #52607a; margin: 0 0 0.12in; }'
        . '.scrm-shot-frame { border: 2px solid #000; box-sizing: border-box; }'
        . '.scrm-shot-frame img { width: 100%; display: block; }'
        . '</style></head><body>' . $pagesHtml . '</body></html>';
    return sales_crm_pdf_from_html($html, $outPdfPath, $extraFiles);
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
 * Page 1 reserves extra room at the top for the "Sample:" caption line so
 * its image chunk is shorter than the rest.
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
    $firstContentPx = (int) round(($usableIn - 0.4 /* caption line */) * $dpi);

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

const SALES_CRM_LETTER_CSS = '
    @page { size: letter; margin: 0.85in; }
    body { font-family: Georgia, "Times New Roman", serif; color: #1b2433; font-size: 12.5pt; line-height: 1.55; }
    .scrm-letter-qr { text-align: right; margin-bottom: 18pt; }
    .scrm-letter-qr img { width: 1in; height: 1in; }
    .scrm-letter-qr div { font-family: Arial, Helvetica, sans-serif; font-size: 8.5pt; color: #52607a; margin-top: 4pt; }
    .scrm-letter-teaser { font-family: Arial, Helvetica, sans-serif; font-weight: bold; font-size: 12.5pt; margin: 0 0 18pt; }
    .scrm-letter-body p { margin: 0 0 13pt; }
    .scrm-letter-body ol { margin: 0 0 13pt; padding-left: 20pt; }
    .scrm-letter-body ol li { margin-bottom: 6pt; }
    .scrm-letter-sign-space { height: 36pt; }
    .scrm-letter-ps { margin-top: 18pt; }
    .scrm-letter-ref { text-align: right; margin-top: 18pt; font-family: monospace; color: #8793a6; font-size: 8.5pt; }
';

/**
 * One page, Scott's own exact wording (only the bracketed fields are
 * substituted — never paraphrased): QR to the live preview, a teaser line,
 * a salutation that falls back to "To the owner of [Company]," when there's
 * no owner name on file, the pitch, a 3-step "how it works" list, the call
 * date, blank space for a HAND-signed signature (never a rendered
 * signature image — Scott signs each printed letter himself), and the
 * reference code tucked in the bottom corner.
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

    $business = (string) $lead['business_name'];
    $cityLabel = function_exists('pluscities_city_label') ? pluscities_city_label((string) $demo['city']) : $demo['city'];
    $ref = sales_crm_reference_code((int) $lead['id']);
    $previewUrl = rtrim(MORETOWNS_PREVIEW_BASE_URL, '/') . '/preview/' . $demo['token'];

    $ownerFirst = trim((string) ($lead['owner_name'] ?? ''));
    $ownerFirst = $ownerFirst !== '' ? trim(explode(' ', $ownerFirst)[0]) : '';
    $salutation = $ownerFirst !== '' ? 'Hi ' . h($ownerFirst) . ',' : 'To the owner of ' . h($business) . ',';

    $serviceLabel = (string) $demo['service'];
    foreach (sales_crm_niche_services((string) $lead['niche']) as $svc) {
        if ($svc['slug'] === $demo['service']) { $serviceLabel = $svc['label']; break; }
    }

    $callDate = gmdate('l, F j', strtotime('+' . SALES_CRM_DAYS_TO_FIRST_CALL . ' days'));

    $scratch = sales_crm_chromium_scratch_dir();
    $previewQrB64 = sales_crm_qr_data_uri($previewUrl, $scratch . '/qr-preview.png');
    sales_crm_rrmdir($scratch);

    return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . SALES_CRM_LETTER_CSS . '</style></head><body>'
        . ($previewQrB64 !== '' ? '<div class="scrm-letter-qr"><img src="' . $previewQrB64 . '"><div>Scan to see your page</div></div>' : '')
        . '<p class="scrm-letter-teaser">We built ' . h($business) . ' a page for ' . h($cityLabel) . '. It\'s in this envelope.</p>'
        . '<div class="scrm-letter-body">'
        . '<p>' . $salutation . '</p>'
        . '<p>When someone in ' . h($cityLabel) . ' searches for ' . h($serviceLabel) . ', they look for a company '
        . 'that works in their town. Your website doesn\'t have a page for ' . h($cityLabel) . ', so I built you one.</p>'
        . '<p>The printed sample is behind this letter. To see it on your phone, scan the code above. It\'s a private '
        . 'preview, and nothing on your website has changed.</p>'
        . '<p>Here\'s how it works:</p>'
        . '<ol>'
        . '<li>You pick the towns where you want more work.</li>'
        . '<li>We build the pages for each town and service, matched to your website.</li>'
        . '<li>We add them to your site. You keep the website you have, and the calls go straight to you.</li>'
        . '</ol>'
        . '<p>I\'ll call you on ' . h($callDate) . ' to see what you think. If you\'d like to talk sooner, call or '
        . 'text me at ' . h(SALES_CRM_SENDER_PHONE) . '.</p>'
        . '<div class="scrm-letter-sign-space"></div>'
        . '<p>' . h(SALES_CRM_SENDER_FULL_NAME) . '<br>' . h(MORETOWNS_BRAND_NAME) . '</p>'
        . '<p class="scrm-letter-ps">P.S. Which town would you like more jobs from? Tell me when I call, and I\'ll '
        . 'show you what that page could look like.</p>'
        . '</div>'
        . '<div class="scrm-letter-ref">' . h($ref) . '</div>'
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
