<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/multisite/batch.php';
require_once __DIR__ . '/infra/lib/summary.php';

if (empty($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
if (lpc_current_actor_role() !== 'super_admin') { http_response_code(403); exit('Forbidden: platform-operator access only.'); }
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// Detect legacy site
$hasLegacy = file_exists(BASE_DIR . '/data/site.json')
    && trim((string) file_get_contents(BASE_DIR . '/data/site.json')) !== '';

// Load site list
function get_sites(): array {
    $dir = BASE_DIR . '/sites/';
    if (!is_dir($dir)) return [];
    $sites = [];
    foreach (scandir($dir) as $entry) {
        if ($entry[0] === '.') continue;
        if (!is_dir($dir . $entry)) continue;
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $entry)) continue;
        $metaFile = $dir . $entry . '/meta.json';
        $meta = file_exists($metaFile)
            ? (json_decode(file_get_contents($metaFile), true) ?? [])
            : [];
        $dataFile = $dir . $entry . '/data/site.json';
        $siteData = [];
        if (file_exists($dataFile)) {
            $siteData = json_decode(file_get_contents($dataFile), true) ?? [];
        }
        $updated = $meta['updated_at'] ?? '';
        if (!$updated && file_exists($dataFile)) $updated = date('c', filemtime($dataFile));
        // Pages live in two disjoint stores: site.json['pages'] is the hand-built core
        // set, and generated landing pages are one file each under data/pages/, indexed
        // by page-index.json. Counting only the first reports 3 for a site with 156.
        $pageIndex = json_decode((string) @file_get_contents($dir . $entry . '/data/page-index.json'), true);
        $sites[] = [
            'id'         => $entry,
            'name'       => $meta['name'] ?? $entry,
            'created_at' => $meta['created_at'] ?? '',
            'updated_at' => $updated,
            'page_count' => count($siteData['pages'] ?? []) + (is_array($pageIndex) ? count($pageIndex) : 0),
            'post_count' => count($siteData['posts'] ?? []),
            'business'   => $siteData['local_business']['lb_name'] ?? '',
        ];
    }
    usort($sites, fn($a, $b) => strcmp($b['updated_at'], $a['updated_at']));
    return $sites;
}

$sites = get_sites();
$sitesExist = !empty($sites);

// Fold any pre-batch target list into an auto-created "Batch 1" so nothing is orphaned.
// No-op once migrated (and on a factory that never stored one).
ms_migrate_all_legacy_batches();

$batches   = ms_all_batches();
// Displayed by batch number, newest (highest #) first — this page's own default;
// other callers of ms_all_batches() (e.g. the D.Buy "Claim for Batch" picker) are
// untouched by this and keep whatever order they already had.
usort($batches, fn($a, $b) => ((int) ($b['seq'] ?? 0)) <=> ((int) ($a['seq'] ?? 0)));
$siteNames = array_column($sites, 'name', 'id');

// One pass up front: each batch's status/cumulative/go-live numbers, keyed by
// "master_id/id" — computed once, read by both the fleet-wide totals banner below and
// the per-batch cards further down, so the two can never drift apart from running the
// same math twice.
$batchStats = [];
$fleetTotals = ['targets' => 0, 'built' => 0, 'live' => 0, 'failed' => 0, 'spent' => 0.0,
                'live_today' => 0, 'scheduled_today' => 0, 'ready' => 0, 'scheduled_total' => 0];
foreach ($batches as $b) {
    $key = $b['master_id'] . '/' . $b['id'];
    $st  = ms_batch_status($b['master_id'], $b['id']);
    $cum = ms_batch_cumulative_stats($b['master_id'], $b['id']);
    $gl  = ms_batch_golive_summary($b['master_id'], $b['id']);
    $batchStats[$key] = ['st' => $st, 'cum' => $cum, 'gl' => $gl];
    $fleetTotals['targets']         += (int) $st['targets'];
    $fleetTotals['built']           += (int) $cum['built_total'];
    $fleetTotals['live']            += (int) $gl['live_total'];
    $fleetTotals['failed']          += (int) $cum['failed_total'];
    $fleetTotals['spent']           += (float) $cum['spent_total'];
    $fleetTotals['live_today']      += (int) $gl['live_today'];
    $fleetTotals['scheduled_today'] += (int) $gl['scheduled_today'];
    $fleetTotals['ready']           += (int) $gl['ready'];
    $fleetTotals['scheduled_total'] += (int) $gl['scheduled_total'];
}

// How many batches each site owns — deleting a site takes its batches with it, so the
// confirm dialog has to say so out loud.
$batchCounts = [];
foreach ($batches as $b) {
    $batchCounts[$b['master_id']] = ($batchCounts[$b['master_id']] ?? 0) + 1;
}

$fleet = infra_fleet_summary();

function fmt_date(string $iso): string {
    if (!$iso) return '—';
    $ts = strtotime($iso);
    return $ts ? date('M j, Y', $ts) : '—';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Site Manager — <?= h(SITE_TITLE) ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<style>
.sm-wrap        { max-width: 1100px; margin: 0 auto; padding: 32px 24px 64px; }
.sm-topbar      { display:flex; align-items:center; justify-content:space-between; margin-bottom:32px; flex-wrap:wrap; gap:12px; }
.sm-topbar h1   { font-size:1.4rem; font-weight:700; margin:0; }
.sm-grid        { display:grid; grid-template-columns:repeat(auto-fill,minmax(300px,1fr)); gap:20px; }
.site-card      { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:22px 22px 18px; display:flex; flex-direction:column; gap:12px; transition:box-shadow .15s; }
.site-card:hover{ box-shadow:0 4px 18px rgba(0,0,0,.09); }
.site-card-name { font-size:1.1rem; font-weight:700; color:#111; margin:0; line-height:1.3; }
.site-card-biz  { font-size:.82rem; color:#6b7280; margin:0; }
.site-card-meta { display:flex; gap:16px; font-size:.78rem; color:#9ca3af; }
.site-card-meta span strong { color:#374151; }
.site-card-actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:4px; }
.btn-open       { background:var(--color-accent,#fd783b); color:#fff; border:none; padding:7px 16px; border-radius:6px; font-size:.82rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-block; }
.btn-open:hover { opacity:.88; }
.btn-sm-outline { background:#fff; border:1px solid #d1d5db; color:#374151; padding:6px 12px; border-radius:6px; font-size:.8rem; font-weight:500; cursor:pointer; text-decoration:none; display:inline-block; }
.btn-sm-outline:hover { border-color:#9ca3af; background:#f9fafb; }
.btn-sm-danger  { background:#fff; border:1px solid #fca5a5; color:#dc2626; padding:6px 12px; border-radius:6px; font-size:.8rem; font-weight:500; cursor:pointer; }
.btn-sm-danger:hover { background:#fef2f2; }
.sm-empty       { text-align:center; padding:64px 24px; background:#fff; border:2px dashed #e5e7eb; border-radius:12px; }
.sm-empty h2    { font-size:1.3rem; margin:0 0 8px; color:#111; }
.sm-empty p     { color:#6b7280; margin:0 0 24px; }
/* New site form card */
.new-site-card  { background:#f8fafc; border:2px dashed #cbd5e1; border-radius:10px; padding:22px; display:none; }
.new-site-card.open { display:block; }
.new-site-card h3 { margin:0 0 16px; font-size:1rem; font-weight:700; }
.sm-form-row    { display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; }
.sm-form-row .form-group { margin:0; flex:1; min-width:180px; }
.sm-form-row label { font-size:.82rem; font-weight:600; color:#374151; display:block; margin-bottom:4px; }
.sm-form-row input, .sm-form-row select { width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:.85rem; }
/* Legacy import banner */
.legacy-banner  { background:#fffbeb; border:1px solid #fbbf24; border-radius:8px; padding:14px 18px; display:flex; align-items:center; gap:16px; margin-bottom:24px; flex-wrap:wrap; }
.legacy-banner p { margin:0; font-size:.87rem; color:#92400e; flex:1; }
/* Rename inline */
.rename-form    { display:none; align-items:center; gap:8px; }
.rename-form.open { display:flex; }
.rename-form input { padding:5px 8px; border:1px solid #d1d5db; border-radius:5px; font-size:.85rem; width:160px; }
/* Sections */
.sm-section     { margin-top:52px; }
.sm-section-head{ display:flex; align-items:center; justify-content:space-between; margin-bottom:18px; flex-wrap:wrap; gap:12px; }
.sm-section-head h2 { font-size:1.15rem; font-weight:700; margin:0; }
.sm-section-head p  { margin:2px 0 0; font-size:.82rem; color:#6b7280; }
/* Batch rows */
.batch-row      { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:16px 20px; display:flex; align-items:center; gap:20px; flex-wrap:wrap; margin-bottom:10px; transition:box-shadow .15s; }
.batch-row:hover{ box-shadow:0 3px 14px rgba(0,0,0,.07); }
.batch-main     { flex:1; min-width:220px; }
.batch-name     { font-size:1rem; font-weight:700; color:#111; margin:0 0 3px; }
.batch-master   { font-size:.78rem; color:#6b7280; margin:0; }
.batch-golive   { font-size:.78rem; color:#166534; margin:2px 0 0; }
.batch-nums     { display:flex; gap:18px; font-size:.8rem; color:#6b7280; flex-wrap:wrap; }
.batch-nums b   { display:block; color:#374151; font-size:.95rem; }
.batch-acts     { display:flex; gap:7px; flex-wrap:wrap; }
.batch-state    { font-size:.72rem; font-weight:700; padding:2px 8px; border-radius:4px; }
.sm-empty-sm    { text-align:center; padding:34px 20px; background:#fff; border:2px dashed #e5e7eb; border-radius:10px; color:#6b7280; font-size:.88rem; }
/* Infrastructure card */
.infra-card     { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:20px 22px; display:flex; align-items:center; gap:24px; flex-wrap:wrap; }
.infra-warn     { background:#fffbeb; border:1px solid #fcd34d; color:#92400e; border-radius:7px; padding:9px 13px; font-size:.83rem; font-weight:600; }
/* Help button */
.sm-topbar-actions { display:flex; align-items:center; gap:10px; }
.btn-help { width:32px; height:32px; flex-shrink:0; display:inline-flex; align-items:center; justify-content:center; border-radius:50%; background:#fff; border:1px solid #d1d5db; color:#374151; font-size:1rem; font-weight:700; text-decoration:none; line-height:1; transition:all .15s; }
.btn-help:hover { border-color:#9ca3af; background:#f9fafb; color:#111; }
</style>
</head>
<body class="admin-body">
<div style="background:#1e293b; color:#fff; padding:14px 24px; display:flex; align-items:center; justify-content:space-between;">
    <div style="font-weight:700; font-size:1rem; letter-spacing:.01em;">&#9776; Site Factory</div>
    <a href="logout.php" style="color:#94a3b8; font-size:.82rem; text-decoration:none;">Log out</a>
</div>

<div class="sm-wrap">

    <?php if ($hasLegacy && !$sitesExist): ?>
    <div class="legacy-banner">
        <p><strong>Existing site found.</strong> You have a site in the legacy location. Import it to manage it here.</p>
        <button class="btn-open" onclick="showImport()">Import existing site &rarr;</button>
    </div>
    <div id="import-form" class="new-site-card" style="margin-bottom:24px;">
        <h3>Import existing site</h3>
        <div class="sm-form-row">
            <div class="form-group">
                <label>Site Name</label>
                <input type="text" id="import-name" value="My Site" placeholder="e.g. Katy Pest Pros">
            </div>
            <button class="btn-open" onclick="doImport()">Import</button>
            <button class="btn-sm-outline" onclick="cancelImport()">Cancel</button>
        </div>
    </div>
    <?php endif; ?>

    <div class="sm-topbar">
        <h1>Your Sites</h1>
        <div class="sm-topbar-actions">
            <a href="docs.php" target="_blank" class="btn-help" title="Open documentation" aria-label="Open documentation">?</a>
            <button class="btn-open" onclick="showNewSite()">+ New Site</button>
            <a href="infra/index.php?view=map" class="btn-sm-outline">&#128506; Map</a>
            <a href="pluscities_clients.php" class="btn-sm-outline">&#127970; PlusCities</a>
        </div>
    </div>

    <!-- New site form -->
    <div id="new-site-card" class="new-site-card" style="margin-bottom:24px;">
        <h3>New Site</h3>
        <div class="sm-form-row">
            <div class="form-group">
                <label>Site Name</label>
                <input type="text" id="new-name" placeholder="e.g. Sugar Land Pest Pros" oninput="clearNewErr()">
            </div>
            <?php if ($sitesExist): ?>
            <div class="form-group">
                <label>Start from</label>
                <select id="new-clone">
                    <option value="">Blank site</option>
                    <?php foreach ($sites as $s): ?>
                    <option value="<?= h($s['id']) ?>"><?= h($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <button class="btn-open" onclick="doCreate()">Create</button>
            <button class="btn-sm-outline" onclick="cancelNewSite()">Cancel</button>
        </div>
        <div id="new-err" style="color:#dc2626;font-size:.82rem;margin-top:8px;display:none;"></div>
    </div>

    <?php if (empty($sites)): ?>
    <div class="sm-empty">
        <h2>No sites yet</h2>
        <p>Create your first site to get started.</p>
        <button class="btn-open" onclick="showNewSite()">Create your first site</button>
    </div>
    <?php else: ?>
    <div class="sm-grid" id="sites-grid">
        <?php foreach ($sites as $s): ?>
        <div class="site-card" id="card-<?= h($s['id']) ?>">
            <div>
                <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:8px;">
                    <p class="site-card-name" id="name-label-<?= h($s['id']) ?>"><?= h($s['name']) ?></p>
                    <button class="btn-sm-outline" style="flex-shrink:0;font-size:.75rem;padding:3px 8px;" onclick="startRename('<?= h($s['id']) ?>', '<?= h(addslashes($s['name'])) ?>')">Rename</button>
                </div>
                <div class="rename-form" id="rename-form-<?= h($s['id']) ?>">
                    <input type="text" id="rename-input-<?= h($s['id']) ?>" value="<?= h($s['name']) ?>">
                    <button class="btn-open" style="padding:5px 10px;font-size:.8rem;" onclick="doRename('<?= h($s['id']) ?>')">Save</button>
                    <button class="btn-sm-outline" style="padding:5px 8px;font-size:.8rem;" onclick="cancelRename('<?= h($s['id']) ?>')">Cancel</button>
                </div>
                <?php if ($s['business'] && $s['business'] !== $s['name']): ?>
                <p class="site-card-biz"><?= h($s['business']) ?></p>
                <?php endif; ?>
            </div>
            <div class="site-card-meta">
                <span><strong><?= $s['page_count'] ?></strong> pages</span>
                <?php if ($s['post_count']): ?><span><strong><?= $s['post_count'] ?></strong> posts</span><?php endif; ?>
                <span>Updated <?= h(fmt_date($s['updated_at'])) ?></span>
            </div>
            <div class="site-card-actions">
                <button class="btn-open" onclick="openSite('<?= h($s['id']) ?>')">Open &rarr;</button>
                <form method="post" action="site_api.php" style="display:contents;">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="export">
                    <input type="hidden" name="site_id" value="<?= h($s['id']) ?>">
                    <button type="submit" class="btn-sm-outline">Export</button>
                </form>
                <button class="btn-sm-outline" onclick="cloneSite('<?= h($s['id']) ?>', '<?= h(addslashes($s['name'])) ?>')">Clone</button>
                <button class="btn-sm-danger" onclick="deleteSite('<?= h($s['id']) ?>', '<?= h(addslashes($s['name'])) ?>')">Delete</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ===================== MULTISITE BATCHES ===================== -->
    <div class="sm-section">
        <div class="sm-section-head">
            <div>
                <h2>Your Multisite Batches</h2>
                <p>Stamp out many separate sites at once, all copied from one master site.</p>
            </div>
            <?php if ($sitesExist): ?>
            <button class="btn-sm-outline" onclick="toggleBatchSteps()">New Batch Steps &#9432;</button>
            <button class="btn-open" onclick="showNewBatch()">+ New Batch</button>
            <?php endif; ?>
        </div>

        <div id="batch-steps-card" class="card" style="display:none;background:#f8fafc;border-left:3px solid #7c3aed;margin-bottom:18px;">
            <h3 style="margin-top:0;color:#1e3a5f;">New Batch — all the steps</h3>
            <ol style="margin:0;padding-left:20px;line-height:1.85;font-size:.88rem;">
                <li>The master site this batch copies from must already exist and be ready — built via the
                    <a href="index.php?tab=new_niche">New Niche/Site Steps</a> checklist, not this page.</li>
                <li><em>Optional:</em> acquire the domains first in Infrastructure — buy/own on <strong>D.Buy</strong>, then
                    <strong>"Claim for Batch"</strong> to add them to this batch's target list. Skipped entirely if you're
                    uploading a CSV with your own domains in step 4.</li>
                <li>Click <strong>+ New Batch</strong> above — name it, pick the master, Create.</li>
                <li>Open the batch, then run its six phases in order: <strong>Upload target list (CSV)</strong> &rarr;
                    <strong>Pick deployment servers</strong> &rarr; <strong>Create host</strong> &rarr;
                    <strong>Generate sites</strong> &rarr; <strong>Upload sites</strong> &rarr; <strong>Go Live (DNS)</strong>.
                    Full detail on what each button does and where it runs is in "How a batch works" at the top of the
                    open batch page — not repeated here, so there's one place it can't drift from.</li>
                <li>If this niche uses research fields, research runs once, master-wide, before Generate Sites —
                    every domain in the batch reuses it, nothing re-researches per-domain.</li>
                <li>After Generate Sites and before Go Live, run every domain through the New Niche/Site Steps tab's
                    <strong>QA before go-live</strong> section (Page Pool/Color Pool/Logo Pool variation, PageSpeed
                    Insights, the SEO gate, the off-page caveat) — Go Live is DNS, not a quality gate.</li>
            </ol>
        </div>

        <div id="new-batch-card" class="new-site-card" style="margin-bottom:18px;">
            <h3>New Batch</h3>
            <div class="sm-form-row">
                <div class="form-group">
                    <label>Batch name</label>
                    <input type="text" id="nb-name" placeholder="e.g. Pest &mdash; Colorado" oninput="clearBatchErr()">
                </div>
                <div class="form-group">
                    <label>Master site &mdash; what it copies</label>
                    <select id="nb-master" onchange="checkMaster()">
                        <?php foreach ($sites as $s): ?>
                        <option value="<?= h($s['id']) ?>"><?= h($s['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn-open" onclick="doCreateBatch()">Create</button>
                <button class="btn-sm-outline" onclick="cancelNewBatch()">Cancel</button>
            </div>
            <div id="nb-lint" style="margin-top:10px;font-size:.82rem;"></div>
            <div id="nb-err" style="color:#dc2626;font-size:.82rem;margin-top:8px;display:none;"></div>
        </div>

        <?php if (empty($batches)): ?>
        <div class="sm-empty-sm">
            No batches yet. A batch is one master site plus a list of places to build it &mdash; make one when you're ready to build many sites at once.
        </div>
        <?php else: ?>
        <div style="display:flex;gap:10px;align-items:center;margin-bottom:12px;flex-wrap:wrap">
            <input type="search" id="batch-search" placeholder="Search batches&hellip;" oninput="filterBatches()"
                   style="padding:7px 10px;border:1px solid #d1d5db;border-radius:8px;font-size:.85rem;min-width:220px">
            <button type="button" class="btn-sm-outline" id="batch-sort-btn" onclick="toggleBatchSort()">Sort by # &#8645;</button>
            <span id="batch-search-count" style="font-size:.82rem;color:#6b7280"></span>
        </div>
        <div class="batch-row" style="background:#f8fafc;">
            <div class="batch-main">
                <p class="batch-name">All batches</p>
                <?php
                $fleetGlBits = [];
                if ($fleetTotals['live_today'])      $fleetGlBits[] = $fleetTotals['live_today'] . ' live today';
                if ($fleetTotals['scheduled_today']) $fleetGlBits[] = $fleetTotals['scheduled_today'] . ' scheduled today';
                if ($fleetTotals['ready'])           $fleetGlBits[] = $fleetTotals['ready'] . ' ready';
                ?>
                <?php if ($fleetGlBits): ?>
                <p class="batch-golive" title="Go-live snapshot across every batch"><?= implode(' &middot; ', array_map('h', $fleetGlBits)) ?></p>
                <?php endif; ?>
            </div>
            <div class="batch-nums">
                <span title="Target domains across every batch"><b><?= (int) $fleetTotals['targets'] ?></b> targets</span>
                <span title="Domains currently built, across every batch's whole run history"><b><?= (int) $fleetTotals['built'] ?></b> built</span>
                <span title="Domains built and ready to go live, not yet scheduled"><b><?= (int) $fleetTotals['ready'] ?></b> ready</span>
                <span title="Domains scheduled to go live on a future date"><b><?= (int) $fleetTotals['scheduled_total'] ?></b> scheduled</span>
                <span title="Domains currently live" style="color:#166534;"><b style="color:#166534;"><?= (int) $fleetTotals['live'] ?></b> live</span>
                <?php if ($fleetTotals['failed']): ?><span title="Domains whose most recent attempt failed"><b style="color:#991b1b;"><?= (int) $fleetTotals['failed'] ?></b> failed</span><?php endif; ?>
                <?php if ($fleetTotals['spent'] > 0): ?><span title="Total AI/build cost across every batch, ever"><b>$<?= number_format((float) $fleetTotals['spent'], 2) ?></b> spent</span><?php endif; ?>
            </div>
        </div>
        <div id="batch-list">
        <?php foreach ($batches as $b):
            $bs   = $batchStats[$b['master_id'] . '/' . $b['id']];
            $st   = $bs['st']; $cum = $bs['cum']; $gl = $bs['gl'];
            $col = ['running' => ['#1d4ed8', '#dbeafe'], 'done' => ['#166534', '#dcfce7'],
                    'failed'  => ['#991b1b', '#fee2e2'], 'stale' => ['#92400e', '#fef3c7']][$st['state']] ?? ['#475569', '#f1f5f9'];
        ?>
        <div class="batch-row" id="batch-<?= h($b['master_id']) ?>-<?= h($b['id']) ?>" data-name="<?= h(strtolower((string) ($b['name'] ?? $b['id']))) ?>" data-seq="<?= (int) ($b['seq'] ?? 0) ?>">
            <div class="batch-main">
                <p class="batch-name" id="bname-<?= h($b['master_id']) ?>-<?= h($b['id']) ?>"><?= isset($b['seq']) ? '<span style="color:#94a3b8;font-weight:400">#' . (int) $b['seq'] . '</span> ' : '' ?><?= h($b['name'] ?? $b['id']) ?></p>
                <p class="batch-master">copies from Master site <strong><?= h($siteNames[$b['master_id']] ?? $b['master_id']) ?></strong></p>
                <?php
                $glBits = [];
                if ($gl['live_today'])       $glBits[] = $gl['live_today'] . ' live today';
                if ($gl['scheduled_today'])  $glBits[] = $gl['scheduled_today'] . ' scheduled today';
                if ($gl['ready'])            $glBits[] = $gl['ready'] . ' ready';
                if ($gl['scheduled_next2'])  $glBits[] = $gl['scheduled_next2'] . ' scheduled in next 2 days';
                ?>
                <?php if ($glBits): ?>
                <p class="batch-golive" title="Go-live snapshot for this batch's domains"><?= implode(' &middot; ', array_map('h', $glBits)) ?></p>
                <?php endif; ?>
            </div>
            <div class="batch-nums">
                <span title="Target domains in this batch's list"><b><?= (int) $st['targets'] ?></b> targets</span>
                <?php if ($st['has_run']): ?>
                <span title="Domains currently built, across this batch's whole run history (not just the last run)"><b><?= (int) $cum['built_total'] ?></b> built</span>
                <span title="Domains built and ready to go live, not yet scheduled"><b><?= (int) $gl['ready'] ?></b> ready</span>
                <span title="Domains scheduled to go live on a future date"><b><?= (int) $gl['scheduled_total'] ?></b> scheduled</span>
                <span title="Domains currently live" style="color:#166534;"><b style="color:#166534;"><?= (int) $gl['live_total'] ?></b> live</span>
                <?php if ($cum['failed_total']): ?><span title="Domains whose most recent attempt failed"><b style="color:#991b1b;"><?= (int) $cum['failed_total'] ?></b> failed</span><?php endif; ?>
                <?php if ($cum['spent_total'] > 0): ?><span title="Total AI/build cost across all <?= (int) $cum['runs_count'] ?> run(s) of this batch, ever"><b>$<?= number_format((float) $cum['spent_total'], 2) ?></b> spent</span><?php endif; ?>
                <span class="batch-state" style="color:<?= $col[0] ?>;background:<?= $col[1] ?>;align-self:center;" title="Status of the most recent run"><?= h($st['state']) ?></span>
                <?php else: ?>
                <span style="align-self:center;color:#9ca3af;">never run</span>
                <?php endif; ?>
            </div>
            <div class="batch-acts">
                <button class="btn-open" onclick="openBatch('<?= h($b['master_id']) ?>','<?= h($b['id']) ?>')">Open &rarr;</button>
                <button class="btn-sm-outline" onclick="renameBatch('<?= h($b['master_id']) ?>','<?= h($b['id']) ?>','<?= h(addslashes($b['name'] ?? '')) ?>')">Rename</button>
                <?php if ((int) $st['targets'] === 0): ?>
                <button class="btn-sm-outline" title="Only available with no domains in the target list yet"
                        onclick="changeBatchMaster('<?= h($b['master_id']) ?>','<?= h($b['id']) ?>')">Change Master</button>
                <?php endif; ?>
                <button class="btn-sm-outline" onclick="copyBatch('<?= h($b['master_id']) ?>','<?= h($b['id']) ?>','<?= h(addslashes($b['name'] ?? '')) ?>')">Copy</button>
                <button class="btn-sm-danger" onclick="deleteBatch('<?= h($b['master_id']) ?>','<?= h($b['id']) ?>','<?= h(addslashes($b['name'] ?? '')) ?>')">Delete</button>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <div id="batch-empty-search" class="sm-empty-sm" style="display:none">No batches match that search.</div>
        <div id="batch-pagination" style="display:flex;gap:6px;align-items:center;margin-top:14px;flex-wrap:wrap"></div>
        <?php endif; ?>
    </div>
    <script>
    (function () {
        var PAGE_SIZE = 10;
        var sortAsc = false;  // page already renders newest-first (descending #); this is what the next click flips
        var page = 1;

        function visibleRows() {
            // "visible" = passes the search filter, independent of which page is currently shown
            return Array.prototype.filter.call(
                document.querySelectorAll('#batch-list .batch-row'),
                function (r) { return r.dataset.searchHit !== '0'; }
            );
        }

        function renderPage() {
            var rows = Array.prototype.slice.call(document.querySelectorAll('#batch-list .batch-row'));
            var matches = visibleRows();
            var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
            if (page > totalPages) page = totalPages;
            var start = (page - 1) * PAGE_SIZE, end = start + PAGE_SIZE;
            rows.forEach(function (r) {
                if (r.dataset.searchHit === '0') { r.style.display = 'none'; return; }
                var i = matches.indexOf(r);
                r.style.display = (i >= start && i < end) ? '' : 'none';
            });

            var pag = document.getElementById('batch-pagination');
            if (totalPages <= 1) { pag.innerHTML = ''; return; }
            var html = '';
            html += '<button type="button" class="btn-sm-outline" ' + (page === 1 ? 'disabled' : '') +
                    ' onclick="batchGoToPage(' + (page - 1) + ')">&larr; Prev</button>';
            for (var p = 1; p <= totalPages; p++) {
                html += '<button type="button" class="btn-sm-outline" style="' +
                        (p === page ? 'background:var(--color-accent,#fd783b);color:#fff;border-color:transparent;' : '') +
                        '" onclick="batchGoToPage(' + p + ')">' + p + '</button>';
            }
            html += '<button type="button" class="btn-sm-outline" ' + (page === totalPages ? 'disabled' : '') +
                    ' onclick="batchGoToPage(' + (page + 1) + ')">Next &rarr;</button>';
            pag.innerHTML = html;
        }
        window.batchGoToPage = function (p) { page = p; renderPage(); };

        window.filterBatches = function () {
            var q = document.getElementById('batch-search').value.trim().toLowerCase();
            var rows = document.querySelectorAll('#batch-list .batch-row');
            var shown = 0;
            rows.forEach(function (r) {
                var hit = q === '' || (r.dataset.name || '').indexOf(q) !== -1;
                r.dataset.searchHit = hit ? '1' : '0';
                if (hit) shown++;
            });
            document.getElementById('batch-search-count').textContent =
                q === '' ? '' : (shown + ' of ' + rows.length);
            document.getElementById('batch-empty-search').style.display = (shown === 0 && q !== '') ? '' : 'none';
            page = 1;
            renderPage();
        };
        window.toggleBatchSort = function () {
            sortAsc = !sortAsc;
            var list = document.getElementById('batch-list');
            var rows = Array.prototype.slice.call(list.querySelectorAll('.batch-row'));
            rows.sort(function (a, b) {
                var c = (parseInt(a.dataset.seq, 10) || 0) - (parseInt(b.dataset.seq, 10) || 0);
                return sortAsc ? c : -c;
            });
            rows.forEach(function (r) { list.appendChild(r); });
            document.getElementById('batch-sort-btn').textContent = 'Sort by # ' + (sortAsc ? '↑' : '↓');
            page = 1;
            renderPage();
        };

        renderPage();
    })();
    </script>

    <!-- ===================== INFRASTRUCTURE ===================== -->
    <!-- Its own console (admin/infra/) — it was only ever reachable through the site
         tab bar, which meant opening an arbitrary site to get to something that has
         nothing to do with sites. The door lives here now. -->
    <div class="sm-section">
        <div class="sm-section-head">
            <div>
                <h2>Infrastructure</h2>
                <p>Buy the domains, set up DNS and the servers, take sites live.</p>
                <a href="infra/index.php" class="btn-open" style="text-decoration:none;display:inline-block;margin-top:10px;">Open Infrastructure &rarr;</a>
            </div>
        </div>

        <div class="infra-card">
            <?php if ($fleet['ok']): ?>
            <div class="batch-nums" style="flex:1;">
                <span><b><?= (int) $fleet['total'] ?></b> domains</span>
                <span><b><?= (int) $fleet['owned'] ?></b> owned</span>
                <span><b><?= (int) $fleet['ready'] ?></b> ready to buy</span>
                <span><b><?= (int) $fleet['begin'] ?></b> to check</span>
            </div>
            <?php if ($fleet['renew_unconfirmed'] > 0): ?>
            <div class="infra-warn">
                &#9888; <?= (int) $fleet['renew_unconfirmed'] ?> owned domain<?= $fleet['renew_unconfirmed'] === 1 ? '' : 's' ?>
                with no confirmed auto-renew
            </div>
            <?php endif; ?>
            <?php else: ?>
            <p class="hint" style="margin:0;">Fleet database not readable yet &mdash; open Infrastructure to set it up.</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- ===================== REPORTING (fleet fingerprint/crawl/index/rank/calls/
         revenue + audit settings) — collapsed by default so it doesn't take up space
         on every visit to this page; the scope-filter bar below (_fleet_audit_filter.php)
         still round-trips to "sites.php#fleet-audit", so the id lives on this <details>
         now and the inline script below force-opens it on arrival so that link still
         actually shows the thing it's jumping to, not a closed section. -->
    <div class="sm-section">
        <details id="fleet-audit">
            <summary style="cursor:pointer;font-size:1.15rem;font-weight:700;color:#111827;">Reporting</summary>
            <div style="margin-top:18px;">
                <?php include __DIR__ . '/_fleet_fingerprint.php'; ?>
                <?php include __DIR__ . '/_fleet_audit_filter.php'; ?>
                <?php include __DIR__ . '/_fleet_sites.php'; ?>
                <?php include __DIR__ . '/_fleet_scorecard.php'; ?>
                <?php include __DIR__ . '/_fleet_crawl.php'; ?>
                <?php include __DIR__ . '/_fleet_index.php'; ?>
                <?php include __DIR__ . '/_fleet_rank.php'; ?>
                <?php include __DIR__ . '/_fleet_calls.php'; ?>
                <?php include __DIR__ . '/_fleet_mass_callers.php'; ?>
                <?php include __DIR__ . '/_fleet_revenue.php'; ?>
                <?php include __DIR__ . '/_fleet_audit_settings.php'; ?>
            </div>
        </details>
    </div>
    <script>
        if (location.hash === '#fleet-audit') {
            var fa = document.getElementById('fleet-audit');
            if (fa) fa.open = true;
        }
    </script>

</div>

<script>
const CSRF = <?= json_encode($csrf) ?>;
const SITE_NAMES = <?= json_encode($siteNames) ?>;

async function post(data) {
    const fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (const [k,v] of Object.entries(data)) fd.append(k, v);
    const r = await fetch('site_api.php', {method:'POST', body:fd});
    return r.json();
}

function showNewSite() {
    document.getElementById('new-site-card').classList.add('open');
    document.getElementById('new-name').focus();
}
function cancelNewSite() { document.getElementById('new-site-card').classList.remove('open'); }
function clearNewErr()   { document.getElementById('new-err').style.display='none'; }

async function doCreate() {
    const name = document.getElementById('new-name').value.trim();
    if (!name) { showErr('Site name is required'); return; }
    const cloneFrom = document.getElementById('new-clone')?.value ?? '';
    const res = await post({action:'create', name, clone_from: cloneFrom});
    if (res.error) { showErr(res.error); return; }
    window.location.reload();
}

function showErr(msg) {
    const el = document.getElementById('new-err');
    el.textContent = msg;
    el.style.display = 'block';
}

async function openSite(id) {
    const res = await post({action:'select', site_id: id});
    if (res.redirect) window.location.href = res.redirect;
}

async function cloneSite(id, name) {
    const newName = prompt('Name for the cloned site:', 'Copy of ' + name);
    if (!newName) return;
    const res = await post({action:'create', name: newName, clone_from: id});
    if (res.error) { alert('Error: ' + res.error); return; }
    window.location.reload();
}

const BATCH_COUNTS = <?= json_encode($batchCounts) ?>;

async function deleteSite(id, name) {
    const n = BATCH_COUNTS[id] || 0;
    // A batch lives inside its master, so deleting the site takes its batches too.
    const batchNote = n
        ? '\n\nThis site is the master for ' + n + ' batch' + (n === 1 ? '' : 'es') +
          '. Deleting it ALSO deletes ' + (n === 1 ? 'that batch' : 'those batches') +
          ' and all of their run history.\n(Sites those batches already built stay live.)'
        : '';
    const typed = prompt('Delete "' + name + '"?\n\nThis removes all pages, posts and uploaded images for this site.' + batchNote + '\n\nThis cannot be undone. Type the site name to confirm:\n\n' + name);
    if (typed === null) return;
    if (typed.trim().toLowerCase() !== name.trim().toLowerCase()) { alert('Name did not match — nothing was deleted.'); return; }
    const res = await post({action:'delete', site_id: id});
    if (res.error) { alert('Error: ' + res.error); return; }
    document.getElementById('card-' + id)?.remove();
    // Show empty state if grid is now empty
    if (!document.querySelector('.site-card')) window.location.reload();
}

function startRename(id, currentName) {
    document.getElementById('name-label-' + id).style.display = 'none';
    document.getElementById('rename-form-' + id).classList.add('open');
    document.getElementById('rename-input-' + id).focus();
}
function cancelRename(id) {
    document.getElementById('name-label-' + id).style.display = '';
    document.getElementById('rename-form-' + id).classList.remove('open');
}
async function doRename(id) {
    const name = document.getElementById('rename-input-' + id).value.trim();
    if (!name) return;
    const res = await post({action:'rename', site_id: id, name});
    if (res.error) { alert('Error: ' + res.error); return; }
    document.getElementById('name-label-' + id).textContent = name;
    cancelRename(id);
}

/* ===================== MULTISITE BATCHES ===================== */

async function batchPost(data) {
    const fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (const [k, v] of Object.entries(data)) fd.append(k, v);
    const r = await fetch('batch_api.php', { method: 'POST', body: fd });
    return r.json();
}

function toggleBatchSteps() {
    const el = document.getElementById('batch-steps-card');
    el.style.display = (el.style.display === 'none') ? '' : 'none';
}
function showNewBatch() {
    document.getElementById('new-batch-card').classList.add('open');
    document.getElementById('nb-name').focus();
    checkMaster();
}
function cancelNewBatch() {
    document.getElementById('new-batch-card').classList.remove('open');
    document.getElementById('nb-lint').innerHTML = '';
}
function clearBatchErr() { document.getElementById('nb-err').style.display = 'none'; }
function showBatchErr(msg) {
    const el = document.getElementById('nb-err');
    el.textContent = msg;
    el.style.display = 'block';
}

// Health-check the chosen master as soon as it is picked. A master with authoring
// leaks clones 50 sites that all say the master's own city — cheaper to catch here
// than after the batch exists.
async function checkMaster() {
    const box = document.getElementById('nb-lint');
    const master = document.getElementById('nb-master').value;
    if (!master) { box.innerHTML = ''; return; }
    box.innerHTML = '<span style="color:#6b7280;">Checking this master…</span>';
    try {
        const r = await fetch('batch_api.php?action=lint_master&master_id=' + encodeURIComponent(master));
        const d = await r.json();
        if (d.error) { box.innerHTML = '<span style="color:#6b7280;">Could not check this master.</span>'; return; }
        const n = (d.findings || []).length;
        box.innerHTML = n
            ? '<span style="color:#92400e;">&#9888; ' + n + ' thing(s) on this master may not localize &mdash; open the site and run the master check before a real run. You can still create the batch.</span>'
            : '<span style="color:#166534;">&#10003; This master localizes cleanly.</span>';
    } catch (e) { box.innerHTML = ''; }
}

async function doCreateBatch() {
    const name = document.getElementById('nb-name').value.trim();
    const master = document.getElementById('nb-master').value;
    if (!name) { showBatchErr('Batch name is required'); return; }
    if (!master) { showBatchErr('Pick a master site'); return; }
    const res = await batchPost({ action: 'create', name, master_id: master });
    if (res.error) { showBatchErr(res.error); return; }
    window.location.reload();
}

async function openBatch(master, id) {
    const res = await batchPost({ action: 'select', master_id: master, batch_id: id });
    if (res.error) { alert('Error: ' + res.error); return; }
    if (res.redirect) window.location.href = res.redirect;
}

async function renameBatch(master, id, current) {
    const name = prompt('Rename this batch:', current);
    if (!name) return;
    const res = await batchPost({ action: 'rename', master_id: master, batch_id: id, name });
    if (res.error) { alert('Error: ' + res.error); return; }
    document.getElementById('bname-' + master + '-' + id).textContent = name;
}

// Only shown for a batch with 0 targets (see the PHP loop above) - the actual safety
// (live sites, niche mismatch, missing theme presets) still lives in batch_api.php's
// swap_master_check/set_master, same as the fuller picker on the batch's own page
// (admin/batch.php's bpChangeMaster) - this just surfaces the empty-batch case here
// too, so picking the wrong master doesn't require a delete-and-redo.
async function changeBatchMaster(master, id) {
    const ids = Object.keys(SITE_NAMES).filter(sid => sid !== master);
    if (!ids.length) { alert('There is no other site to use as a master.'); return; }
    const list = ids.map((sid, i) => (i + 1) + '. ' + SITE_NAMES[sid] + '  (' + sid + ')').join('\n');
    const pick = prompt('Change this batch\'s master.\n\n' + list + '\n\nType the number:');
    if (!pick) return;
    const target = ids[parseInt(pick, 10) - 1];
    if (!target) { alert('No master picked.'); return; }

    const chk = await batchPost({ action: 'swap_master_check', master_id: master, batch_id: id, new_master_id: target });
    if (chk.error) { alert(chk.error); return; }
    if ((chk.warnings || []).length && !confirm(chk.warnings.join('\n\n') + '\n\nChange the master anyway?')) return;

    const res = await batchPost({ action: 'set_master', master_id: master, batch_id: id, new_master_id: target });
    if (res.error) { alert(res.error); return; }
    window.location.reload();
}

// Copies the target list and any research; the run history stays with the
// original, so the copy honestly reads "never run".
async function copyBatch(master, id, current) {
    const name = prompt('Name for the copy:', current + ' (copy)');
    if (!name) return;
    const res = await batchPost({ action: 'copy', master_id: master, batch_id: id, name });
    if (res.error) { alert('Error: ' + res.error); return; }
    window.location.reload();
}

async function deleteBatch(master, id, name) {
    const typed = prompt('Delete the batch "' + name + '"?\n\nThis removes its target list and all of its run history. The sites it already built stay live — this only deletes the batch.\n\nThis cannot be undone. Type the batch name to confirm:\n\n' + name);
    if (typed === null) return;
    if (typed.trim().toLowerCase() !== name.trim().toLowerCase()) { alert('Name did not match — nothing was deleted.'); return; }
    const res = await batchPost({ action: 'delete', master_id: master, batch_id: id });
    if (res.error) { alert('Error: ' + res.error); return; }
    document.getElementById('batch-' + master + '-' + id)?.remove();
    if (!document.querySelector('.batch-row')) window.location.reload();
}

function showImport() { document.getElementById('import-form').classList.add('open'); }
function cancelImport() { document.getElementById('import-form').classList.remove('open'); }
async function doImport() {
    const name = document.getElementById('import-name').value.trim() || 'My Site';
    const res = await post({action:'import', name});
    if (res.error) { alert('Error: ' + res.error); return; }
    window.location.reload();
}
</script>
</body>
</html>
