<?php
/**
 * admin/sales_niche_research.php — one sub-tab per niche, holding the
 * market research behind a go/no-go sell-into-this-niche decision:
 * Industry Background, Product Fit, Market Numbers, Competitive Landscape,
 * GTM Notes. Added 2026-12-24 alongside the septic-services research pass,
 * so this doesn't only live in a chat transcript.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/pluscities_niche_research.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}

// '_ranking' lives in the same JSON file as a sibling key, never a real
// niche slug (niche keys are always derived from a typed label via
// pluscities_niche_slug(), which can't produce a leading underscore) — kept
// out of every niche-listing loop below so it never renders as a bogus tab.
$allNiches = array_diff_key(pluscities_niche_research_all(), ['_ranking' => true]);
$rankingRows = pluscities_niche_ranking();
$activeKey = trim((string) ($_GET['niche'] ?? ''));
if ($activeKey === '' || !isset($allNiches[$activeKey])) {
    $activeKey = array_key_first($allNiches) ?? '';
}
$active = $allNiches[$activeKey] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Niche Research — Sales</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('niche_research'); ?>
<style>
.pc-niche-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:14px 0;}
.pc-niche-tabs a{padding:6px 14px;border-radius:999px;background:#f1f5f9;color:#334155;text-decoration:none;font-size:.86rem;font-weight:600;}
.pc-niche-tabs a.active{background:var(--pc-lime,#c8f55a);color:#1a1a2e;}
.pc-niche-field textarea{width:100%;min-height:160px;padding:10px;border:1px solid #d1d5db;border-radius:6px;font-size:.86rem;font-family:inherit;line-height:1.5;}
.pc-niche-field label{display:block;font-weight:700;margin:16px 0 6px;}
table.pc-rank-table{width:100%;border-collapse:collapse;}
table.pc-rank-table th{text-align:left;font-size:.78rem;text-transform:uppercase;color:var(--pc-muted,#52607a);padding:4px 8px;}
table.pc-rank-table td{padding:4px 8px;vertical-align:top;border-bottom:1px solid #f1f5f9;}
table.pc-rank-table textarea{width:100%;min-height:64px;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;font-family:inherit;line-height:1.4;resize:vertical;}
table.pc-rank-table input[type=text]{width:100%;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;}
.pc-rank-move{display:flex;flex-direction:column;gap:2px;}
.pc-rank-move button{border:1px solid #d1d5db;background:#fff;border-radius:4px;cursor:pointer;font-size:.78rem;padding:2px 6px;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;">Ranking</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;margin:0 0 14px;">
        Freeform tracker for which niche to go after, and why — reorder with the arrows, edit any field directly,
        nothing here is derived/automated.
    </p>
    <form method="post" action="sales_niche_research_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="form" value="ranking_update">
        <table class="pc-rank-table">
            <tr><th style="width:10%;">Niche</th><th style="width:5%;">Overall Rank</th><th style="width:11%;">Receptiveness Rank</th><th style="width:30%;">Revenue Rank (Total / MRR @ mo.6 / Customers / Avg per customer)</th><th>Rationale</th><th style="width:70px;"></th></tr>
            <?php foreach ($rankingRows as $i => $row): ?>
                <tr>
                    <td><textarea name="rows[<?= (int) $i ?>][niche]"><?= h($row['niche'] ?? '') ?></textarea></td>
                    <td><input type="text" name="rows[<?= (int) $i ?>][rank]" value="<?= h($row['rank'] ?? '') ?>"></td>
                    <td><textarea name="rows[<?= (int) $i ?>][receptiveness]"><?= h($row['receptiveness'] ?? '') ?></textarea></td>
                    <td><textarea name="rows[<?= (int) $i ?>][revenue]"><?= h($row['revenue'] ?? '') ?></textarea></td>
                    <td><textarea name="rows[<?= (int) $i ?>][rationale]"><?= h($row['rationale'] ?? '') ?></textarea></td>
                    <td>
                        <div class="pc-rank-move">
                            <button type="submit" name="action" value="move_up:<?= (int) $i ?>" title="Move up">&uarr;</button>
                            <button type="submit" name="action" value="move_down:<?= (int) $i ?>" title="Move down">&darr;</button>
                            <button type="submit" name="action" value="remove:<?= (int) $i ?>" title="Remove row" style="color:#b91c1c;">&times;</button>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <div style="margin-top:12px;display:flex;gap:10px;">
            <button type="submit" name="action" value="save" class="btn-open">Save</button>
            <button type="submit" name="action" value="add_row">+ Add Row</button>
        </div>
    </form>
</div>

<div class="pc-card">
    <div class="pc-niche-tabs">
        <?php foreach ($allNiches as $key => $n): ?>
            <a href="?niche=<?= h($key) ?>" class="<?= $key === $activeKey ? 'active' : '' ?>"><?= h($n['label'] ?? $key) ?></a>
        <?php endforeach; ?>
    </div>
    <form method="post" action="sales_niche_research_save.php" style="display:flex;gap:8px;align-items:flex-end;max-width:420px;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="form" value="add_niche">
        <div class="fg" style="flex:1;"><label>Add a niche</label>
            <input type="text" name="label" placeholder="e.g. Plumbing"></div>
        <button type="submit" class="btn-open">Add</button>
    </form>
</div>

<?php if ($active): ?>
<div class="pc-card">
    <h3 style="margin-top:0;"><?= h($active['label'] ?? $activeKey) ?> — Research</h3>
    <form method="post" action="sales_niche_research_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="form" value="update_niche">
        <input type="hidden" name="niche_key" value="<?= h($activeKey) ?>">

        <div class="pc-niche-field">
            <label>Why Buy &amp; Key Numbers</label>
            <textarea name="why_buy" style="min-height:90px;"><?= h($active['why_buy'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>Revenue in 6 Months</label>
            <textarea name="revenue_6mo" style="min-height:90px;"><?= h($active['revenue_6mo'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>Industry Background</label>
            <textarea name="background"><?= h($active['background'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>Product Fit</label>
            <textarea name="product_fit"><?= h($active['product_fit'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>Market Numbers</label>
            <textarea name="market_numbers"><?= h($active['market_numbers'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>Sales Approach</label>
            <textarea name="sales_approach"><?= h($active['sales_approach'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>Competitive Landscape</label>
            <textarea name="competitive_landscape"><?= h($active['competitive_landscape'] ?? '') ?></textarea>
        </div>
        <div class="pc-niche-field">
            <label>GTM Notes</label>
            <textarea name="gtm_notes"><?= h($active['gtm_notes'] ?? '') ?></textarea>
        </div>

        <div style="margin-top:18px;display:flex;justify-content:space-between;align-items:center;">
            <button type="submit" class="btn-open">Save</button>
        </div>
    </form>
    <form method="post" action="sales_niche_research_save.php" style="margin-top:10px;" onsubmit="return confirm('Remove this niche\'s research?');">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="form" value="remove_niche">
        <input type="hidden" name="niche_key" value="<?= h($activeKey) ?>">
        <button type="submit" style="border:none;background:none;color:#b91c1c;cursor:pointer;padding:0;font-size:.82rem;">Remove this niche</button>
    </form>
</div>
<?php else: ?>
<div class="pc-card"><p style="color:var(--pc-muted,#52607a);">No niches yet — add one above.</p></div>
<?php endif; ?>

<?php lpc_admin_close(); ?>
