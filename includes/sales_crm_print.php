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
 * Renders a URL to PDF via a full-size SCREEN-mode screenshot embedded in a
 * trivial local wrapper page, instead of chromium's own --print-to-pdf
 * (which emulates @media print). Confirmed live against a real prospect's
 * homepage: their own theme's print stylesheet ("save ink" resets like
 * `@media print{*{background:transparent!important;color:#000!important}}`
 * — a common pattern, not a bug on their end) made a colored header's white
 * text turn invisible white-on-transparent under real print rendering,
 * while the exact same page in normal screen mode (this function, and the
 * PNG screenshot alongside it) renders correctly. We don't know a given
 * prospect's real brand colors to override their print CSS individually,
 * so sidestepping print-media emulation entirely is the reliable fix —
 * works for ANY site's print stylesheet, not just this one.
 */
function sales_crm_screenshot_url_to_pdf(string $url, string $outPdfPath, int $width = 1280, int $height = 3500): bool
{
    $scratch = sales_crm_chromium_scratch_dir();
    $shotPath = $scratch . '/shot_for_pdf.png';
    $ok = sales_crm_chromium_screenshot($url, $shotPath, $width, $height);
    if (!$ok) { sales_crm_rrmdir($scratch); return false; }

    // $height is a generous fixed guess (real content is usually shorter) —
    // trimmed to where the content actually ends so the PDF doesn't waste a
    // near-blank trailing page. Scans from the bottom for the first row
    // that isn't solid near-white, same idea a manual "crop to content"
    // would use, just automated.
    $trimmedPath = sales_crm_trim_screenshot_whitespace($shotPath);
    $imgBytes = (string) file_get_contents($trimmedPath ?: $shotPath);
    sales_crm_rrmdir($scratch); // the screenshot's own scratch dir — the wrapper below gets a fresh one via sales_crm_pdf_from_html()

    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
        . '@page { size: letter; margin: 0; } body { margin: 0; } img { width: 8.5in; display: block; }'
        . '</style></head><body><img src="shot.png"></body></html>';
    return sales_crm_pdf_from_html($html, $outPdfPath, ['shot.png' => $imgBytes]);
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
    @page { size: letter; margin: 1in; }
    body { font-family: Georgia, "Times New Roman", serif; color: #1b2433; font-size: 13pt; line-height: 1.5; }
    .scrm-letter-head { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 36pt; }
    .scrm-letter-ref { font-family: monospace; color: #52607a; font-size: 10pt; }
    .scrm-letter-qr { text-align: center; }
    .scrm-letter-qr img { width: 1.1in; height: 1.1in; }
    .scrm-letter-qr div { font-size: 9pt; color: #52607a; margin-top: 4pt; }
    .scrm-letter-body p { margin: 0 0 14pt; }
    .scrm-letter-sign { margin-top: 28pt; }
';

/** One page: owner (or "Owner"), company, town, sender name/phone, QR to the preview, reference code. */
function sales_crm_letter_html(array $lead, array $demo): string
{
    $owner = trim((string) $lead['owner_name']) !== '' ? $lead['owner_name'] : 'Owner';
    $business = (string) $lead['business_name'];
    $cityLabel = function_exists('pluscities_city_label') ? pluscities_city_label((string) $demo['city']) : $demo['city'];
    $ref = sales_crm_reference_code((int) $lead['id']);
    $previewUrl = rtrim(MORETOWNS_PREVIEW_BASE_URL, '/') . '/preview/' . $demo['token'];

    $qrPngB64 = '';
    $scratch = sales_crm_chromium_scratch_dir();
    $qrPath = $scratch . '/qr.png';
    if (sales_crm_generate_qr($previewUrl, $qrPath)) $qrPngB64 = base64_encode((string) file_get_contents($qrPath));
    sales_crm_rrmdir($scratch);

    $senderName = h(SALES_CRM_SENDER_NAME);
    $senderPhone = h(SALES_CRM_SENDER_PHONE);
    $brand = h(MORETOWNS_BRAND_NAME);

    return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . SALES_CRM_LETTER_CSS . '</style></head><body>'
        . '<div class="scrm-letter-head">'
        . '<div><strong>' . $brand . '</strong><br><span class="scrm-letter-ref">' . h($ref) . '</span></div>'
        . ($qrPngB64 !== '' ? '<div class="scrm-letter-qr"><img src="data:image/png;base64,' . $qrPngB64 . '"><div>Scan to view your page</div></div>' : '')
        . '</div>'
        . '<div class="scrm-letter-body">'
        . '<p>Dear ' . h($owner) . ',</p>'
        . '<p>We built ' . h($business) . ' a page for ' . h($cityLabel) . '. It\'s inside this packet — and you can also '
        . 'scan the code above to see it live on your phone right now.</p>'
        . '<p>We think it could help bring in new customers searching for your services in ' . h($cityLabel) . '. '
        . 'Take a look, and give us a call if you\'d like to talk about putting it on your real website.</p>'
        . '<div class="scrm-letter-sign"><p>' . $senderName . ($senderPhone !== '' ? '<br>' . $senderPhone : '') . '</p></div>'
        . '</div></body></html>';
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

        $letterPdf = $outDir . '/' . $demo['id'] . '_letter.pdf';
        if (!sales_crm_pdf_from_html(sales_crm_letter_html($lead, $demo), $letterPdf)) {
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
