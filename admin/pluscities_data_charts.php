<?php
/**
 * admin/pluscities_data_charts.php — Data Charts: the one real catalog of
 * every data-driven chart/visual piece in PlusCities, and the one real place
 * to assign one to a niche. Before this screen existed, the only way to turn
 * a climate chart on for a niche was hand-editing a JSON file directly — see
 * docs/pluscities-block-library-redesign.md for the full redesign this is
 * step 1 of.
 *
 * Climate charts (11 types) live as JSON definitions under
 * plugins/image-data-chart/niches/{folder}/{chart_id}.json — one folder per
 * niche (pluscities_climate_chart_folder($niche_id), includes/pluscities_
 * climate_chart.php). The SAME chart_id can have differently-worded captions
 * in different niches' folders — this screen edits a niche's own copy, never
 * a shared global definition, so tailoring one niche's wording never affects
 * another's.
 *
 * Housing Snapshot and Soil & Foundation Snapshot are shown in the catalog
 * for a complete picture, but aren't part of the climate-chart assignment
 * grid: Housing Snapshot has no niche-level toggle at all today (it shows
 * automatically whenever a niche's pool includes the Housing Stock block —
 * see docs/pluscities-block-library-redesign.md on why that's a later,
 * separate piece of work, not this screen); Soil Snapshot has its own
 * existing on/off field (wants_soil_snapshot), handled by a small switch of
 * its own next to the climate-chart grid.
 *
 * Deliberately does NOT trigger regeneration of already-live pages — saving
 * here changes what NEW pages get, and what the niche's own resolved data
 * says going forward; a page already built needs the existing Regenerate/
 * Refresh mechanism (a client's Pages tab) to actually pick up a
 * newly-assigned chart. Said plainly in the UI rather than implied.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:Data+Charts+is+managed+by+the+platform+only');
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

/** Every chart-definition JSON on disk, deduped by chart_id — one canonical
 *  copy per id for the catalog display (prefers a copy already used by a
 *  real, live niche, so the shown captions/wording are the real ones an
 *  operator would actually see, not an orphaned leftover). */
function pluscities_data_charts_catalog(array $allNiches): array
{
    $files = glob(BASE_DIR . '/plugins/image-data-chart/niches/*/*.json') ?: [];
    $liveFolders = [];
    foreach ($allNiches as $n) {
        $folder = pluscities_climate_chart_folder($n['niche_id']);
        foreach ((array) ($n['climate_chart_ids'] ?? []) as $cid) {
            $liveFolders[$folder . '/' . trim((string) $cid)] = $n['niche_id'];
        }
    }
    $byId = [];
    foreach ($files as $f) {
        $chartId = basename($f, '.json');
        $folder  = basename(dirname($f));
        $json    = json_decode((string) file_get_contents($f), true);
        if (!is_array($json)) continue;
        $isLive = isset($liveFolders[$folder . '/' . $chartId]);
        if (!isset($byId[$chartId]) || $isLive) {
            $byId[$chartId] = ['def' => $json, 'folder' => $folder, 'canonical_is_live' => $isLive];
        }
    }
    ksort($byId);
    return $byId;
}

/** Which niches currently have this chart_id in their climate_chart_ids. */
function pluscities_data_charts_niches_using(string $chartId, array $allNiches): array
{
    $out = [];
    foreach ($allNiches as $n) {
        if (in_array($chartId, (array) ($n['climate_chart_ids'] ?? []), true)) $out[] = $n['label'] ?: $n['niche_id'];
    }
    return $out;
}

$allNiches = array_values(array_filter(array_map('pluscities_niche_load', pluscities_niche_list())));
$catalog   = pluscities_data_charts_catalog($allNiches);

$nicheId = trim((string) ($_GET['niche_id'] ?? ''));
$niche   = $nicheId !== '' ? pluscities_niche_load($nicheId) : null;
$folder  = $niche ? pluscities_climate_chart_folder($nicheId) : '';
$assignedIds = $niche ? array_filter((array) ($niche['climate_chart_ids'] ?? [])) : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Data Charts — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php lpc_admin_open('pluscities_data_charts', 'Data Charts'); ?>
<style>
.pdc-table{width:100%;border-collapse:collapse;font-size:.86rem;margin-bottom:10px;}
.pdc-table th{text-align:left;padding:8px;border-bottom:2px solid #e2e8f2;}
.pdc-table td{padding:8px;border-bottom:1px solid #f1f3f6;vertical-align:top;}
.pdc-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.74rem;font-weight:600;}
.pdc-badge-live{background:#dcfce7;color:#166534;}
.pdc-badge-unused{background:#f1f3f6;color:#6b7f95;}
.pdc-badge-fixed{background:#fef3c7;color:#92400e;}
.pdc-chart-row{border:1px solid #e2e8f2;border-radius:10px;padding:10px 14px;margin-bottom:8px;}
.pdc-chart-row label{display:flex;align-items:center;gap:8px;font-weight:600;}
.pdc-edit-panel{display:none;margin-top:10px;padding-top:10px;border-top:1px dashed #e2e8f2;}
.pdc-edit-panel textarea,.pdc-edit-panel input[type=text]{width:100%;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.82rem;margin-bottom:6px;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<div class="pc-card">
    <strong style="font-size:.88rem;">What this page is</strong>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;margin:4px 0 0;">
        Every real data-driven chart in PlusCities, in one place — what each one shows, where its
        real data comes from, and which niches use it today. Turning a chart on for a niche here
        changes what <em>new</em> pages get right away; an already-built page needs that client's
        normal Regenerate/Refresh step (on their Pages tab) to pick up a chart just turned on here —
        this screen doesn't rebuild existing pages by itself.
    </p>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">The full catalog — 13 pieces</h3>
    <table class="pdc-table">
        <thead><tr><th>Chart</th><th>Shows</th><th>Real data source</th><th>Used by</th></tr></thead>
        <tbody>
        <?php foreach ($catalog as $chartId => $row):
            $def = $row['def'];
            $usedBy = pluscities_data_charts_niches_using($chartId, $allNiches);
            $fetch = $def['fetch'] ?? [];
            $source = match ($fetch['provider'] ?? '') {
                'noaa_normals_monthly', 'noaa_normals_annual' => 'NOAA Climate Normals (' . h($fetch['data_type'] ?? '') . ')',
                'noaa_storm_events' => 'NOAA Storm Events (county lookup)',
                'census_acs_homes' => 'Census ACS (housing stock)',
                default => h($fetch['provider'] ?? 'AI-researched'),
            };
        ?>
            <tr>
                <td><strong><?= h($def['name'] ?? $chartId) ?></strong><br><code style="font-size:.76rem;color:#9ca3af;"><?= h($chartId) ?></code></td>
                <td><?= h($def['title'] ?? '') ?></td>
                <td><?= $source ?></td>
                <td><?= $usedBy ? h(implode(', ', $usedBy)) : '<span class="pdc-badge pdc-badge-unused">Not assigned anywhere</span>' ?></td>
            </tr>
        <?php endforeach; ?>
            <tr>
                <td><strong>Housing Snapshot</strong><br><code style="font-size:.76rem;color:#9ca3af;">housing_stock</code></td>
                <td>Home values, income, year built (stat tiles)</td>
                <td>Census ACS</td>
                <td><span class="pdc-badge pdc-badge-fixed">Automatic — shows whenever a niche includes the Housing Stock block, no separate toggle</span></td>
            </tr>
            <tr>
                <td><strong>Soil &amp; Foundation Snapshot</strong><br><code style="font-size:.76rem;color:#9ca3af;">wants_soil_snapshot</code></td>
                <td>Shrink-swell risk badge + narrative</td>
                <td>USDA Soil Data Access</td>
                <td><?php
                    $soilNiches = array_filter($allNiches, fn($n) => !empty($n['wants_soil_snapshot']));
                    echo $soilNiches ? h(implode(', ', array_map(fn($n) => $n['label'] ?: $n['niche_id'], $soilNiches))) : '<span class="pdc-badge pdc-badge-unused">Not turned on for any niche</span>';
                ?> — toggle below, per niche</td>
            </tr>
        </tbody>
    </table>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Assign charts to a niche</h3>
    <form method="get" style="margin-bottom:14px;">
        <label style="font-size:.84rem;font-weight:600;">Niche</label>
        <select name="niche_id" onchange="this.form.submit()" style="padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.86rem;">
            <option value="">— Choose a niche —</option>
            <?php foreach ($allNiches as $n): ?>
                <option value="<?= h($n['niche_id']) ?>" <?= $nicheId === $n['niche_id'] ? 'selected' : '' ?>><?= h($n['label'] ?: $n['niche_id']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>

    <?php if (!$niche): ?>
        <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">Pick a niche above to assign charts to it.</p>
    <?php else: ?>

    <form method="post" action="pluscities_data_charts_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="niche_id" value="<?= h($nicheId) ?>">
        <input type="hidden" name="which" value="toggle_soil">
        <label style="display:flex;align-items:center;gap:8px;font-weight:600;font-size:.86rem;margin-bottom:14px;">
            <input type="hidden" name="wants_soil_snapshot" value="0">
            <input type="checkbox" name="wants_soil_snapshot" value="1" <?= !empty($niche['wants_soil_snapshot']) ? 'checked' : '' ?> style="width:auto;" onchange="this.form.submit()">
            Soil &amp; Foundation Snapshot turned on for this niche
        </label>
    </form>

    <form method="post" action="pluscities_data_charts_save.php" id="pdc-assign-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="niche_id" value="<?= h($nicheId) ?>">
        <input type="hidden" name="which" value="assign_charts">
        <strong style="font-size:.84rem;display:block;margin-bottom:8px;">Climate charts — chart folder: <code><?= h($folder) ?></code></strong>
        <?php foreach ($catalog as $chartId => $row):
            $def = $row['def'];
            $isAssigned = in_array($chartId, $assignedIds, true);
            $defFile = BASE_DIR . "/plugins/image-data-chart/niches/$folder/$chartId.json";
            $ownCopy = $isAssigned && is_file($defFile) ? json_decode((string) file_get_contents($defFile), true) : $def;
        ?>
            <div class="pdc-chart-row">
                <label>
                    <input type="checkbox" name="chart_ids[]" value="<?= h($chartId) ?>" <?= $isAssigned ? 'checked' : '' ?> style="width:auto;">
                    <?= h($def['name'] ?? $chartId) ?>
                    <?php if ($isAssigned): ?>
                        <button type="button" class="btn-sm-outline" style="margin-left:auto;" onclick="pdcToggleEdit('<?= h($chartId) ?>')">Edit</button>
                        <button type="submit" form="pdc-delete-<?= h($chartId) ?>" class="btn-sm-outline">Delete</button>
                    <?php endif; ?>
                </label>
                <?php if ($isAssigned): ?>
                <div class="pdc-edit-panel" id="pdc-edit-<?= h($chartId) ?>">
                    <form method="post" action="pluscities_data_charts_save.php">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="niche_id" value="<?= h($nicheId) ?>">
                        <input type="hidden" name="which" value="save_chart">
                        <input type="hidden" name="chart_id" value="<?= h($chartId) ?>">
                        <label style="font-size:.78rem;font-weight:600;">Title</label>
                        <input type="text" name="title" value="<?= h($ownCopy['title'] ?? '') ?>">
                        <label style="font-size:.78rem;font-weight:600;">Unit</label>
                        <input type="text" name="unit" value="<?= h($ownCopy['unit'] ?? '') ?>">
                        <label style="font-size:.78rem;font-weight:600;">Captions (one per line — rotated per client, so 2-4 is good)</label>
                        <textarea name="captions_lines" rows="4"><?= h(implode("\n", $ownCopy['captions'] ?? [])) ?></textarea>
                        <label style="font-size:.78rem;font-weight:600;">Per-service captions — one per line: <code>slug|caption</code> (what THIS chart's data means for that specific service; a service left off just shows the chart with no caption)</label>
                        <textarea name="service_captions_lines" rows="<?= max(4, count($niche['services'] ?? [])) ?>"><?php
                            foreach (($niche['services'] ?? []) as $svc) {
                                $cap = $niche['climate_chart_service_captions'][$chartId][$svc['slug']] ?? '';
                                if ($cap !== '') echo h($svc['slug'] . '|' . $cap) . "\n";
                            }
                        ?></textarea>
                        <button type="submit" class="btn-sm-outline">Save this chart</button>
                    </form>
                </div>
                <form method="post" action="pluscities_data_charts_save.php" id="pdc-delete-<?= h($chartId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="niche_id" value="<?= h($nicheId) ?>">
                    <input type="hidden" name="which" value="delete_chart">
                    <input type="hidden" name="chart_id" value="<?= h($chartId) ?>">
                </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <button type="submit" class="btn-open" style="margin-top:10px;">Save Assigned Charts</button>
    </form>

    <div class="pc-card" style="margin-top:16px;background:#fafafa;">
        <button type="button" class="btn-sm-outline" onclick="pdcToggleEdit('new')">+ Add a new chart</button>
        <div class="pdc-edit-panel" id="pdc-edit-new">
            <form method="post" action="pluscities_data_charts_save.php">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="niche_id" value="<?= h($nicheId) ?>">
                <input type="hidden" name="which" value="add_chart">
                <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:4px 0 10px;">
                    Only for ideas backed by a real NOAA Climate Normals data element — check
                    <a href="https://www.ncei.noaa.gov/products/land-based-station/us-climate-normals" target="_blank" rel="noopener">NOAA's documented element codes</a>
                    first. Not every weather idea has public data behind it — a monthly humidity
                    chart was tried once and had to be reverted for exactly this reason.
                </p>
                <label style="font-size:.78rem;font-weight:600;">Chart ID (short, lowercase, e.g. <code>days_above_90</code>)</label>
                <input type="text" name="chart_id" placeholder="days_above_90">
                <label style="font-size:.78rem;font-weight:600;">Name (shown in the catalog)</label>
                <input type="text" name="name" placeholder="Days above 90°F by month">
                <label style="font-size:.78rem;font-weight:600;">NOAA data type code</label>
                <input type="text" name="data_type" placeholder="MLY-TMAX-AVGNDS-GRTH090">
                <label style="font-size:.78rem;font-weight:600;">
                    <input type="checkbox" name="annual" value="1" style="width:auto;"> This is an annual figure, not monthly
                </label>
                <label style="font-size:.78rem;font-weight:600;">Unit</label>
                <input type="text" name="unit" placeholder="days">
                <label style="font-size:.78rem;font-weight:600;">Title (page heading; <code>{city}</code>/<code>{SS}</code> substitute)</label>
                <input type="text" name="title" placeholder="Days above 90°F by month in {city}, {SS}">
                <label style="font-size:.78rem;font-weight:600;">Captions (one per line, 2-4 recommended)</label>
                <textarea name="captions_lines" rows="4"></textarea>
                <button type="submit" class="btn-open">Add &amp; Assign Chart</button>
            </form>
        </div>
    </div>

    <?php endif; ?>
</div>

<script>
function pdcToggleEdit(id) {
    var el = document.getElementById('pdc-edit-' + id);
    el.style.display = (el.style.display === 'none' || !el.style.display) ? 'block' : 'none';
}
</script>
<?php lpc_admin_close(); ?>
