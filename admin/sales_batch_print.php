<?php
/**
 * admin/sales_batch_print.php — Phase 3's "Print all" (SALES_CRM_SPEC.md):
 * builds the combined packet PDF + matching labels PDF for a batch of
 * already-ready demos, synchronously (a handful of chromium/pdfunite calls
 * per lead — seconds, not a background job), then shows download links.
 * Reads ?ids=1,2,3 (lead_demos ids, same order the batch was built in).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';
require_once __DIR__ . '/../includes/sales_crm_print.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') { http_response_code(403); exit('Forbidden'); }

$demoIds = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))));
if (!$demoIds) { header('Location: sales.php?msg=error:No+demos+selected+to+print'); exit; }

$result = sales_crm_build_batch_packet($demoIds);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Print packet — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>

<div class="pc-card">
    <h2 style="margin-top:0;">Print packet</h2>
    <?php if (!$result['ok']): ?>
        <p style="color:#991b1b;"><?= h($result['msg']) ?></p>
    <?php else: ?>
        <p><?= (int) $result['included'] ?> lead(s) included, in order.</p>
        <p>
            <a class="btn-open" href="sales_print_asset.php?job=<?= h(basename(dirname($result['combined_pdf']))) ?>&file=combined.pdf" target="_blank">Download combined packet PDF</a>
            <?php if ($result['labels_pdf']): ?>
                &nbsp; <a class="btn-sm-outline" href="sales_print_asset.php?job=<?= h(basename(dirname($result['labels_pdf']))) ?>&file=labels.pdf" target="_blank">Download mailing labels PDF</a>
            <?php else: ?>
                <span style="color:#991b1b;"> — labels PDF failed to generate.</span>
            <?php endif; ?>
        </p>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);">Print both in the same order and they'll line up: packet #1 goes in label #1's envelope, and so on.</p>
    <?php endif; ?>

    <?php if (!empty($result['skipped'])): ?>
        <h3>Skipped</h3>
        <ul>
            <?php foreach ($result['skipped'] as $s): ?>
                <li>Lead <?= h(sales_crm_reference_code((int) $s['lead_id'])) ?> — <?= h($s['reason']) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <p><a href="sales.php">&larr; Back to Prospecting</a></p>
</div>
