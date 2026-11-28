<?php
/**
 * admin/pluscities_blocks.php — Block Library: a block-first view of PlusCities'
 * city/service pool blocks, alongside admin/pluscities_niches.php's family-first
 * editor for the exact same underlying data (a family's default_city_blocks/
 * default_service_blocks arrays). Reads the real catalog (includes/pluscities_
 * block_catalog.php) as its row source — the same source of truth the agency-
 * facing Add Page/New Client pickers already use — so this can't drift into
 * showing a block that doesn't really exist.
 *
 * Deliberately scoped to pool-block MEMBERSHIP only (is this block available to
 * this family at all) — NOT always-on/happy-path status, which stays edited on
 * the Niche Library's own family form, since changing those carries more
 * weight (always-on is forced on every page in the family) than a simple
 * available/not-available toggle. Saving here also keeps the always-on and
 * happy-path lists consistent: if a block is unchecked for a family, it's
 * removed from that family's always-on/happy-path lists too, so there's never
 * a stale "always on" entry for a block no longer in the pool at all.
 *
 * Spine and furniture are shown for a complete picture but are NOT editable
 * here — see the notes in each of their own sections for why.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:The+block+library+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_token'];

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}

$families = array_filter(array_map('pluscities_family_load', pluscities_family_list()));
$catalog = platform_info_city_page_blocks_data();

// Split the catalog into the 3 sections this page treats differently —
// Spine (informational only), the two pool sections (editable here), and a
// hand-written Furniture list below (no catalog entry exists for furniture
// at all today — it isn't a `blocks` row type, see each note below).
$spineRows = $cityPoolRows = $servicePoolRows = [];
foreach ($catalog as $section) {
    if (stripos($section['title'], 'Spine') !== false) $spineRows = $section['rows'];
    elseif (stripos($section['title'], 'City pool') !== false) $cityPoolRows = $section['rows'];
    elseif (stripos($section['title'], 'Service pool') !== false) $servicePoolRows = $section['rows'];
}

function pcb_family_label(array $f): string { return $f['label'] ?: $f['family_id']; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Block Library — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_blocks', 'Block Library');
?>
<style>
.pc-card{background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:14px;padding:18px 20px;margin-bottom:16px;}
table.pcb-table{width:100%;border-collapse:collapse;font-size:.84rem;}
table.pcb-table th,table.pcb-table td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--pc-line,#e2e8f2);vertical-align:top;}
table.pcb-table th{font-size:.74rem;text-transform:uppercase;letter-spacing:.03em;color:#52607a;}
table.pcb-table td.pcb-fam{text-align:center;}
.pcb-what{color:#6b7280;font-size:.78rem;margin-top:2px;}
.pcb-class{display:inline-block;font-size:.68rem;background:#f1f5f9;color:#52607a;border-radius:4px;padding:2px 6px;margin-top:4px;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;">Spine (4 blocks, every niche, not configurable)</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        These 4 are hardcoded directly into page creation — every page in every niche gets all 4, in
        the same positions. Shown here for a complete picture of the block library; there's nothing to
        toggle.
    </p>
    <table class="pcb-table">
        <thead><tr><th style="width:22%;">Block</th><th>What it is</th></tr></thead>
        <tbody>
        <?php foreach ($spineRows as $r): ?>
            <tr>
                <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                <td><?= h($r['what']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<form method="post" action="pluscities_blocks_save.php">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">

<div class="pc-card">
    <h3 style="margin-top:0;">City pool</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Check a family to make this block available to its pool (pickable, or always-on/happy-path if
        set that way on the Niche Library's family form — this only controls whether it's available at
        all). Unchecking removes it from the family's pool entirely, including always-on/happy-path
        status if it had any.
    </p>
    <table class="pcb-table">
        <thead><tr>
            <th style="width:22%;">Block</th><th>What it is</th>
            <?php foreach ($families as $f): ?><th class="pcb-fam"><?= h(pcb_family_label($f)) ?></th><?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($cityPoolRows as $r): ?>
            <tr>
                <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                <td class="pcb-what"><?= h($r['what']) ?></td>
                <?php foreach ($families as $f): ?>
                    <td class="pcb-fam">
                        <input type="checkbox" name="city[<?= h($f['family_id']) ?>][]" value="<?= h($r['slug']) ?>"
                            <?= in_array($r['slug'], $f['default_city_blocks'] ?? [], true) ? 'checked' : '' ?>>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Service pool</h3>
    <table class="pcb-table">
        <thead><tr>
            <th style="width:22%;">Block</th><th>What it is</th>
            <?php foreach ($families as $f): ?><th class="pcb-fam"><?= h(pcb_family_label($f)) ?></th><?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($servicePoolRows as $r): ?>
            <tr>
                <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                <td class="pcb-what"><?= h($r['what']) ?></td>
                <?php foreach ($families as $f): ?>
                    <td class="pcb-fam">
                        <input type="checkbox" name="service[<?= h($f['family_id']) ?>][]" value="<?= h($r['slug']) ?>"
                            <?= in_array($r['slug'], $f['default_service_blocks'] ?? [], true) ? 'checked' : '' ?>>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <button type="submit" class="btn-open" style="margin-top:14px;">Save Block Library</button>
</div>
</form>

<div class="pc-card">
    <h3 style="margin-top:0;">Furniture — not editable here</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Furniture pieces aren't rows in the <code>blocks</code> table the way Spine/Pool blocks are —
        they're rendered directly by the production loop, and each one is wired up differently, so
        there's no single toggle mechanism to build a checkbox grid against yet (see each row's own
        note). Listed here for a complete picture; editing capability for these is a future expansion,
        not part of this screen.
    </p>
    <table class="pcb-table">
        <thead><tr><th style="width:20%;">Piece</th><th>What it is</th><th style="width:30%;">Why it's not editable here</th></tr></thead>
        <tbody>
            <tr><td><strong>Area Map</strong></td>
                <td>Real OSM map + administrative boundary + nearby-towns list for the page's city.</td>
                <td>Renders unconditionally on every page, every niche — not a per-niche choice today.</td></tr>
            <tr><td><strong>City Info</strong></td>
                <td>A real Wikipedia-sourced city photo + AI narrative grounded in population/neighborhoods facts.</td>
                <td>Same as Area Map — unconditional, not niche-gated.</td></tr>
            <tr><td><strong>Safety Toolkit</strong></td>
                <td>3-of-5 deterministic trust/verification org cards, hand-curated per niche.</td>
                <td>Always renders if the niche has <code>safety_toolkit_items</code> set — the CONTENT is per-niche, but whether the piece itself shows isn't a toggle.</td></tr>
            <tr><td><strong>Housing Snapshot</strong></td>
                <td>Census ACS owner/renter occupancy chart.</td>
                <td>Not independently toggled — it piggybacks on whether the <code>housing_stock</code> pool block above is in the family's pool, so it's already covered indirectly.</td></tr>
            <tr><td><strong>Climate Chart(s)</strong></td>
                <td>Real NOAA-backed charts (rainfall, temperature, freeze days, etc).</td>
                <td>Two layers: tied to the <code>climate_data</code> pool block above, THEN further filtered by a per-niche <code>climate_chart_ids[]</code> list (which specific chart types) — a second mechanism this screen doesn't manage yet.</td></tr>
        </tbody>
    </table>
</div>

<?php lpc_admin_close(); ?>
