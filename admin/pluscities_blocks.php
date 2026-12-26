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
 * Note: always-on/happy-path status for a FAMILY is a single 4-state dropdown
 * per block right here (Off/Optional/Default/Always), not a separate toggle —
 * admin/pluscities_niches.php's family form no longer has any block-pool
 * fields at all (removed in the step-3 block-library redesign); this screen
 * is the only writer of default_city_blocks/always_city_blocks/happy_path_
 * city_blocks (and their service-pool equivalents) for every family. Saving
 * here also keeps the always-on and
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

$familiesById = [];
foreach ($families as $f) $familiesById[$f['family_id']] = $f;

$allNiches = array_filter(array_map('pluscities_niche_load', pluscities_niche_list()));
$nichesByFamily = [];
foreach ($allNiches as $n) $nichesByFamily[$n['family_id']][] = $n;

// ?family=X deep-links straight to that family's tab (added so the Niche
// Library screen can link here scoped to the niche someone's actually
// working on, instead of always landing on whichever family happens to be
// the hardcoded default below). Falls through to the old default when
// absent or invalid.
$requestedFamily = trim((string) ($_GET['family'] ?? ''));
$defaultActiveFamily = isset($nichesByFamily[$requestedFamily]) ? $requestedFamily : null;

// Land on whichever family has foundation-repair (the one fully-built niche)
// if present, otherwise just the first family that actually has niches.
if ($defaultActiveFamily === null) {
    foreach ($allNiches as $n) {
        if ($n['niche_id'] === 'foundation-repair') { $defaultActiveFamily = $n['family_id']; break; }
    }
}
if ($defaultActiveFamily === null) {
    $famIdsWithNiches = array_keys($nichesByFamily);
    $defaultActiveFamily = $famIdsWithNiches[0] ?? null;
}

// Service Overrides (added 2026-12-05, step 3) — GET-based niche/service
// picker, same simple reload pattern as the Data Charts screen, rather than
// a third pill-bar/panel JS system to maintain.
$ovNicheId = trim((string) ($_GET['ov_niche'] ?? ''));
$ovNiche = $ovNicheId !== '' ? pluscities_niche_resolved($ovNicheId) : null;
$ovServiceKey = trim((string) ($_GET['ov_service'] ?? ''));
$ovService = null;
if ($ovNiche) {
    foreach ($ovNiche['services'] ?? [] as $s) {
        if ($s['slug'] === $ovServiceKey) { $ovService = $s; break; }
    }
}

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

/** The one 4-state status a block has for a family — off/optional/default/
 *  always, always derivable from the 3 existing arrays (added 2026-12-05,
 *  Block Library redesign step 3, so there's one control instead of a pool
 *  checkbox here plus Always/Default text fields on a different page). */
function pcb_block_status(string $slug, array $pool, array $always, array $happyPath): string
{
    if (!in_array($slug, $pool, true)) return 'off';
    if (in_array($slug, $always, true)) return 'always';
    if (in_array($slug, $happyPath, true)) return 'default';
    return 'optional';
}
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
table.pcb-table{width:100%;border-collapse:collapse;font-size:.84rem;}
table.pcb-table th,table.pcb-table td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--pc-line,#e2e8f2);vertical-align:top;}
table.pcb-table th{font-size:.74rem;text-transform:uppercase;letter-spacing:.03em;color:#52607a;}
table.pcb-table thead th{text-align:center;vertical-align:bottom;padding:8px 4px;}
table.pcb-table thead th .pcb-vert{writing-mode:vertical-rl;transform:rotate(180deg);display:inline-block;white-space:nowrap;}
table.pcb-table th.pcb-fam,table.pcb-table td.pcb-fam{width:30px;min-width:30px;}
table.pcb-table td.pcb-fam{text-align:center;}
.pcb-what{color:#6b7280;font-size:.78rem;margin-top:2px;}
.pcb-class{display:inline-block;font-size:.68rem;background:#f1f5f9;color:#52607a;border-radius:4px;padding:2px 6px;margin-top:4px;}
table.pcb-table input[type=checkbox]{accent-color:#16a34a;}
table.pcb-table input[type=checkbox]:disabled{cursor:not-allowed;}
table.pcb-table input[type=checkbox]:disabled:not(:checked){opacity:.4;}
table.pcb-table td.pcb-fam.pcb-checked{background:#dcfce7;border-radius:6px;}
#pcb-lock-bar{display:flex;align-items:center;gap:12px;}
#pcb-lock-status{font-size:.84rem;color:var(--pc-muted,#52607a);}
#pcb-lock-status.pcb-unlocked{color:#92400e;font-weight:600;}
.pcb-badge{display:block;font-size:.6rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;
    padding:1px 5px;border-radius:8px;margin-top:3px;}
.pcb-badge-always{background:#fef3c7;color:#92400e;}
.pcb-badge-default{background:#dbeafe;color:#1e40af;}
.pcb-pill-bar{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;}
.pcb-pill{padding:7px 16px;border-radius:999px;border:1px solid var(--pc-line,#e2e8f2);background:#fff;
    font-size:.82rem;font-weight:600;color:#374151;cursor:pointer;}
.pcb-pill.active{background:#1a1a2e;border-color:#1a1a2e;color:#fff;}
.pcb-niche-panel{display:none;}
.pcb-niche-panel.active{display:block;}
.pcb-scroll{overflow-x:auto;}
.pcb-scroll table.pcb-table{min-width:max-content;}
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
        <thead><tr><th style="width:96px;"><span class="pcb-vert">Block</span></th><th style="width:192px;"><span class="pcb-vert">What it is</span></th></tr></thead>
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

<form method="post" action="pluscities_blocks_save.php" id="pcb-form">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">

<div class="pc-card" id="pcb-lock-bar">
    <span id="pcb-lock-status">🔒 Locked — checkboxes below are disabled so a stray click can't change a family's
        pool by accident.</span>
    <button type="button" id="pcb-unlock-btn" class="btn-sm-outline">Unlock to edit</button>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">City pool <span style="font-weight:400;color:var(--pc-muted,#52607a);font-size:.78rem;">— primary (hub/city) pages</span></h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        One status per family, set here — the only place this is edited now. <strong>Off</strong>:
        not available to this family at all. <strong>Optional</strong>: in the pool, not pre-checked.
        <strong>Default</strong>: in the pool, pre-checked when building pages in bulk.
        <strong>Always</strong>: forced onto every page in this family, not swappable or excludable by
        any niche or service under it.
    </p>
    <table class="pcb-table">
        <thead><tr>
            <th style="width:96px;"><span class="pcb-vert">Block</span></th><th style="width:192px;"><span class="pcb-vert">What it is</span></th>
            <?php foreach ($families as $f): ?><th class="pcb-fam"><span class="pcb-vert"><?= h(pcb_family_label($f)) ?></span></th><?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($cityPoolRows as $r): ?>
            <tr>
                <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                <td class="pcb-what"><?= h($r['what']) ?></td>
                <?php foreach ($families as $f):
                    $pcbStatus = pcb_block_status($r['slug'], $f['default_city_blocks'] ?? [], $f['always_city_blocks'] ?? [], $f['happy_path_city_blocks'] ?? []);
                ?>
                    <td class="pcb-fam<?= $pcbStatus !== 'off' ? ' pcb-checked' : '' ?>">
                        <select name="city_status[<?= h($f['family_id']) ?>][<?= h($r['slug']) ?>]" disabled class="pcb-status-select">
                            <?php foreach (['off' => 'Off', 'optional' => 'Optional', 'default' => 'Default', 'always' => 'Always'] as $val => $lbl): ?>
                                <option value="<?= $val ?>" <?= $pcbStatus === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Service pool <span style="font-weight:400;color:var(--pc-muted,#52607a);font-size:.78rem;">— secondary (service) pages</span></h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Same Off/Optional/Default/Always control as the City pool above, scored against this
        family's own <strong>service</strong>-page settings instead (a block can be Always on one page
        type and Off on the other).
    </p>
    <table class="pcb-table">
        <thead><tr>
            <th style="width:96px;"><span class="pcb-vert">Block</span></th><th style="width:192px;"><span class="pcb-vert">What it is</span></th>
            <?php foreach ($families as $f): ?><th class="pcb-fam"><span class="pcb-vert"><?= h(pcb_family_label($f)) ?></span></th><?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($servicePoolRows as $r): ?>
            <tr>
                <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                <td class="pcb-what"><?= h($r['what']) ?></td>
                <?php foreach ($families as $f):
                    $pcbStatus = pcb_block_status($r['slug'], $f['default_service_blocks'] ?? [], $f['always_service_blocks'] ?? [], $f['happy_path_service_blocks'] ?? []);
                ?>
                    <td class="pcb-fam<?= $pcbStatus !== 'off' ? ' pcb-checked' : '' ?>">
                        <select name="service_status[<?= h($f['family_id']) ?>][<?= h($r['slug']) ?>]" disabled class="pcb-status-select">
                            <?php foreach (['off' => 'Off', 'optional' => 'Optional', 'default' => 'Default', 'always' => 'Always'] as $val => $lbl): ?>
                                <option value="<?= $val ?>" <?= $pcbStatus === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <button type="submit" class="btn-open" id="pcb-save-btn" style="margin-top:14px;" disabled>Save Block Library</button>
</div>
</form>
<script>
(function () {
    var form = document.getElementById('pcb-form');
    var unlockBtn = document.getElementById('pcb-unlock-btn');
    var status = document.getElementById('pcb-lock-status');
    var saveBtn = document.getElementById('pcb-save-btn');
    var boxes = form.querySelectorAll('select.pcb-status-select');
    var unlocked = false;

    boxes.forEach(function (b) {
        b.addEventListener('change', function () { b.closest('td').classList.toggle('pcb-checked', b.value !== 'off'); });
    });

    function setLocked(locked) {
        unlocked = !locked;
        boxes.forEach(function (b) { b.disabled = locked; });
        saveBtn.disabled = locked;
        if (locked) {
            status.textContent = '🔒 Locked — the status dropdowns below are disabled so a stray click can\'t change a family\'s pool by accident.';
            status.classList.remove('pcb-unlocked');
            unlockBtn.textContent = 'Unlock to edit';
        } else {
            status.textContent = '🔓 Unlocked — changes are live. Lock it back when you\'re done to avoid accidental edits.';
            status.classList.add('pcb-unlocked');
            unlockBtn.textContent = 'Lock';
        }
    }

    unlockBtn.addEventListener('click', function () {
        if (unlocked) {
            setLocked(true);
        } else {
            setLocked(false);
        }
    });

    saveBtn.addEventListener('click', function (e) {
        if (!confirm('Save these block-library changes? This updates every family\'s pool at once.')) {
            e.preventDefault();
        }
    });

    window.addEventListener('beforeunload', function (e) {
        if (unlocked) { e.preventDefault(); e.returnValue = ''; }
    });
})();
</script>

<div class="pc-card">
    <h3 style="margin-top:0;">Niche Overrides</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Pick a family below to see the niches inside it, one column per niche. Each niche picks
        <strong>Off / Optional / Default</strong> for every block in its family's pool — same control as
        the family-level tables above, one level deeper. A niche can never add a block the family doesn't
        already carry (anything outside the family's pool shows disabled), and can't touch an
        <strong>Always</strong>-on block either — those render on every page regardless of any niche's
        settings, so there's nothing to pick. Leaving every niche's dropdowns untouched keeps it
        inheriting its family's own Default list exactly as before.
    </p>

    <div class="pcb-pill-bar">
        <?php foreach ($families as $f): if (empty($nichesByFamily[$f['family_id']])) continue; ?>
            <button type="button" class="pcb-pill<?= $f['family_id'] === $defaultActiveFamily ? ' active' : '' ?>"
                data-family="<?= h($f['family_id']) ?>"><?= h(pcb_family_label($f)) ?></button>
        <?php endforeach; ?>
    </div>

    <form method="post" action="pluscities_niche_blocks_save.php" id="pcb-niche-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">

        <div class="pc-card" id="pcb-niche-lock-bar" style="display:flex;align-items:center;gap:12px;">
            <span id="pcb-niche-lock-status">🔒 Locked — checkboxes below are disabled so a stray click can't change a niche's overrides by accident.</span>
            <button type="button" id="pcb-niche-unlock-btn" class="btn-sm-outline">Unlock to edit</button>
        </div>

        <?php foreach ($families as $f):
            $famId = $f['family_id'];
            if (empty($nichesByFamily[$famId])) continue;
            $niches = $nichesByFamily[$famId];
        ?>
        <div class="pcb-niche-panel<?= $famId === $defaultActiveFamily ? ' active' : '' ?>" data-family="<?= h($famId) ?>">
            <h4 style="margin:12px 0 6px;"><?= h(pcb_family_label($f)) ?> — City pool <span style="font-weight:400;color:var(--pc-muted,#52607a);font-size:.78rem;">(primary/hub pages)</span></h4>
            <div class="pcb-scroll">
                <table class="pcb-table">
                    <thead><tr>
                        <th style="width:96px;"><span class="pcb-vert">Block</span></th><th style="width:192px;"><span class="pcb-vert">What it is</span></th>
                        <th class="pcb-fam"><span class="pcb-vert"><?= h(pcb_family_label($f)) ?></span></th>
                        <?php foreach ($niches as $n): ?><th class="pcb-fam"><span class="pcb-vert"><?= h($n['label'] ?: $n['niche_id']) ?></span></th><?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($cityPoolRows as $r):
                        $isAlways = in_array($r['slug'], $f['always_city_blocks'] ?? [], true);
                        $inPool   = in_array($r['slug'], $f['default_city_blocks'] ?? [], true);
                        $isHappy  = in_array($r['slug'], $f['happy_path_city_blocks'] ?? [], true);
                        $famChecked = $isAlways || $inPool;
                    ?>
                        <tr>
                            <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                            <td class="pcb-what"><?= h($r['what']) ?></td>
                            <td class="pcb-fam<?= $famChecked ? ' pcb-checked' : '' ?>">
                                <input type="checkbox" disabled <?= $famChecked ? 'checked' : '' ?> title="Family-level pool state — edited on the Block Library tables above">
                                <?php if ($isAlways): ?>
                                    <span class="pcb-badge pcb-badge-always">Always</span>
                                <?php elseif ($isHappy): ?>
                                    <span class="pcb-badge pcb-badge-default">Default</span>
                                <?php endif; ?>
                            </td>
                            <?php foreach ($niches as $n):
                                $nicheHappySource = $n['happy_path_city_blocks'] ?? ($f['happy_path_city_blocks'] ?? []);
                                $isOff = $inPool && in_array($r['slug'], $n['blocks_off'] ?? [], true);
                                $nicheIsHappy = $inPool && !$isOff && in_array($r['slug'], $nicheHappySource, true);
                                $pcbChecked = $isAlways || ($inPool && !$isOff);
                            ?>
                                <td class="pcb-fam<?= $pcbChecked ? ' pcb-checked' : '' ?>">
                                <?php if ($isAlways): ?>
                                    <input type="checkbox" checked disabled title="Always-on for this family — can't be denylisted per niche">
                                    <span class="pcb-badge pcb-badge-always">Always</span>
                                <?php elseif (!$inPool): ?>
                                    <input type="checkbox" disabled title="Not in <?= h(pcb_family_label($f)) ?>'s pool">
                                <?php else:
                                    $nicheStatus = $isOff ? 'off' : ($nicheIsHappy ? 'default' : 'optional');
                                ?>
                                    <select class="pcb-niche-cb pcb-status-select" disabled
                                        name="niche_city_status[<?= h($n['niche_id']) ?>][<?= h($r['slug']) ?>]">
                                        <?php foreach (['off' => 'Off', 'optional' => 'Optional', 'default' => 'Default'] as $val => $lbl): ?>
                                            <option value="<?= $val ?>" <?= $nicheStatus === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h4 style="margin:18px 0 6px;"><?= h(pcb_family_label($f)) ?> — Service pool <span style="font-weight:400;color:var(--pc-muted,#52607a);font-size:.78rem;">(secondary/service pages)</span></h4>
            <div class="pcb-scroll">
                <table class="pcb-table">
                    <thead><tr>
                        <th style="width:96px;"><span class="pcb-vert">Block</span></th><th style="width:192px;"><span class="pcb-vert">What it is</span></th>
                        <th class="pcb-fam"><span class="pcb-vert"><?= h(pcb_family_label($f)) ?></span></th>
                        <?php foreach ($niches as $n): ?><th class="pcb-fam"><span class="pcb-vert"><?= h($n['label'] ?: $n['niche_id']) ?></span></th><?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($servicePoolRows as $r):
                        $isAlways = in_array($r['slug'], $f['always_service_blocks'] ?? [], true);
                        $inPool   = in_array($r['slug'], $f['default_service_blocks'] ?? [], true);
                        $isHappy  = in_array($r['slug'], $f['happy_path_service_blocks'] ?? [], true);
                        $famChecked = $isAlways || $inPool;
                    ?>
                        <tr>
                            <td><strong><?= h($r['block']) ?></strong><div class="pcb-class"><?= h(pluscities_block_class_label($r['class'])) ?></div></td>
                            <td class="pcb-what"><?= h($r['what']) ?></td>
                            <td class="pcb-fam<?= $famChecked ? ' pcb-checked' : '' ?>">
                                <input type="checkbox" disabled <?= $famChecked ? 'checked' : '' ?> title="Family-level pool state — edited on the Block Library tables above">
                                <?php if ($isAlways): ?>
                                    <span class="pcb-badge pcb-badge-always">Always</span>
                                <?php elseif ($isHappy): ?>
                                    <span class="pcb-badge pcb-badge-default">Default</span>
                                <?php endif; ?>
                            </td>
                            <?php foreach ($niches as $n):
                                $nicheHappySource = $n['happy_path_service_blocks'] ?? ($f['happy_path_service_blocks'] ?? []);
                                $isOff = $inPool && in_array($r['slug'], $n['service_blocks_off'] ?? [], true);
                                $nicheIsHappy = $inPool && !$isOff && in_array($r['slug'], $nicheHappySource, true);
                                $pcbChecked = $isAlways || ($inPool && !$isOff);
                            ?>
                                <td class="pcb-fam<?= $pcbChecked ? ' pcb-checked' : '' ?>">
                                <?php if ($isAlways): ?>
                                    <input type="checkbox" checked disabled title="Always-on for this family — can't be denylisted per niche">
                                    <span class="pcb-badge pcb-badge-always">Always</span>
                                <?php elseif (!$inPool): ?>
                                    <input type="checkbox" disabled title="Not in <?= h(pcb_family_label($f)) ?>'s pool">
                                <?php else:
                                    $nicheStatus = $isOff ? 'off' : ($nicheIsHappy ? 'default' : 'optional');
                                ?>
                                    <select class="pcb-niche-cb pcb-status-select" disabled
                                        name="niche_service_status[<?= h($n['niche_id']) ?>][<?= h($r['slug']) ?>]">
                                        <?php foreach (['off' => 'Off', 'optional' => 'Optional', 'default' => 'Default'] as $val => $lbl): ?>
                                            <option value="<?= $val ?>" <?= $nicheStatus === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endforeach; ?>

        <button type="submit" class="btn-open" id="pcb-niche-save-btn" style="margin-top:14px;" disabled>Save Niche Overrides</button>
    </form>
</div>
<script>
(function () {
    var pills = document.querySelectorAll('.pcb-pill');
    var panels = document.querySelectorAll('.pcb-niche-panel');
    pills.forEach(function (pill) {
        pill.addEventListener('click', function () {
            var fam = pill.getAttribute('data-family');
            pills.forEach(function (p) { p.classList.toggle('active', p === pill); });
            panels.forEach(function (p) { p.classList.toggle('active', p.getAttribute('data-family') === fam); });
        });
    });

    var form = document.getElementById('pcb-niche-form');
    var unlockBtn = document.getElementById('pcb-niche-unlock-btn');
    var status = document.getElementById('pcb-niche-lock-status');
    var saveBtn = document.getElementById('pcb-niche-save-btn');
    var boxes = form.querySelectorAll('.pcb-niche-cb');
    var unlocked = false;

    boxes.forEach(function (b) {
        b.addEventListener('change', function () {
            var isOn = b.tagName === 'SELECT' ? b.value !== 'off' : b.checked;
            b.closest('td').classList.toggle('pcb-checked', isOn);
        });
    });

    function setLocked(locked) {
        unlocked = !locked;
        boxes.forEach(function (b) { b.disabled = locked; });
        saveBtn.disabled = locked;
        if (locked) {
            status.textContent = '🔒 Locked — checkboxes below are disabled so a stray click can\'t change a niche\'s overrides by accident.';
            status.classList.remove('pcb-unlocked');
            unlockBtn.textContent = 'Unlock to edit';
        } else {
            status.textContent = '🔓 Unlocked — changes are live. Lock it back when you\'re done to avoid accidental edits.';
            status.classList.add('pcb-unlocked');
            unlockBtn.textContent = 'Lock';
        }
    }

    unlockBtn.addEventListener('click', function () {
        setLocked(unlocked);
    });

    saveBtn.addEventListener('click', function (e) {
        if (!confirm('Save these niche overrides? This updates every niche\'s block status at once.')) {
            e.preventDefault();
        }
    });

    window.addEventListener('beforeunload', function (e) {
        if (unlocked) { e.preventDefault(); e.returnValue = ''; }
    });
})();
</script>

<div class="pc-card">
    <h3 style="margin-top:0;">Service Overrides</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Same idea one level deeper — a single service can <strong>narrow</strong> its niche's pool
        further, for itself only. Same flip-off-only rule as Niche Overrides above: a service can
        never add a block the niche doesn't already carry, and can't touch an Always-on block either.
    </p>
    <form method="get" style="margin-bottom:14px;display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
        <div>
            <label style="font-size:.78rem;font-weight:600;display:block;">Niche</label>
            <select name="ov_niche" onchange="this.form.submit()" style="padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.86rem;">
                <option value="">— Choose a niche —</option>
                <?php foreach ($allNiches as $n): ?>
                    <option value="<?= h($n['niche_id']) ?>" <?= $ovNicheId === $n['niche_id'] ? 'selected' : '' ?>><?= h($n['label'] ?: $n['niche_id']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($ovNiche): ?>
        <div>
            <label style="font-size:.78rem;font-weight:600;display:block;">Service</label>
            <select name="ov_service" onchange="this.form.submit()" style="padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.86rem;">
                <option value="">— Choose a service —</option>
                <?php foreach ($ovNiche['services'] ?? [] as $s): ?>
                    <option value="<?= h($s['slug']) ?>" <?= $ovServiceKey === $s['slug'] ? 'selected' : '' ?>><?= h($s['label'] ?: $s['slug']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <input type="hidden" name="ov_niche" value="<?= h($ovNicheId) ?>">
        <?php endif; ?>
    </form>

    <?php if ($ovNiche && $ovService):
        $svcCityOff = $ovService['blocks_off'] ?? [];
        $svcServiceOff = $ovService['service_blocks_off'] ?? [];
    ?>
    <form method="post" action="pluscities_service_blocks_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="niche_id" value="<?= h($ovNicheId) ?>">
        <input type="hidden" name="service_key" value="<?= h($ovServiceKey) ?>">
        <strong style="font-size:.84rem;display:block;margin:10px 0 6px;">City pool blocks — for <?= h($ovService['label'] ?: $ovServiceKey) ?> only</strong>
        <?php foreach ($ovNiche['city_blocks'] as $slug): $off = in_array($slug, $svcCityOff, true); ?>
            <label style="display:inline-flex;align-items:center;gap:6px;margin:0 16px 8px 0;font-size:.84rem;">
                <input type="checkbox" name="city_off[]" value="<?= h($slug) ?>" <?= $off ? 'checked' : '' ?> style="width:auto;">
                Turn off <strong><?= h($slug) ?></strong>
                <?php if (in_array($slug, $ovNiche['happy_path_city_blocks'] ?? [], true)): ?><span class="pcb-badge pcb-badge-default" style="display:inline-block;">Default</span><?php endif; ?>
            </label>
        <?php endforeach; ?>
        <?php if (!$ovNiche['city_blocks']): ?><p style="color:var(--pc-muted,#52607a);font-size:.82rem;">No pickable city blocks for this niche.</p><?php endif; ?>

        <strong style="font-size:.84rem;display:block;margin:14px 0 6px;">Service pool blocks — for <?= h($ovService['label'] ?: $ovServiceKey) ?> only</strong>
        <?php foreach ($ovNiche['service_blocks'] as $slug): $off = in_array($slug, $svcServiceOff, true); ?>
            <label style="display:inline-flex;align-items:center;gap:6px;margin:0 16px 8px 0;font-size:.84rem;">
                <input type="checkbox" name="service_off[]" value="<?= h($slug) ?>" <?= $off ? 'checked' : '' ?> style="width:auto;">
                Turn off <strong><?= h($slug) ?></strong>
                <?php if (in_array($slug, $ovNiche['happy_path_service_blocks'] ?? [], true)): ?><span class="pcb-badge pcb-badge-default" style="display:inline-block;">Default</span><?php endif; ?>
            </label>
        <?php endforeach; ?>
        <?php if (!$ovNiche['service_blocks']): ?><p style="color:var(--pc-muted,#52607a);font-size:.82rem;">No pickable service blocks for this niche.</p><?php endif; ?>

        <button type="submit" class="btn-open" style="display:block;margin-top:14px;">Save Service Overrides</button>
    </form>
    <?php endif; ?>
</div>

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
            <tr><td><strong>Soil &amp; Foundation Snapshot</strong></td>
                <td>Real USDA soil/shrink-swell data card.</td>
                <td>Gated purely per niche via <code>wants_soil_snapshot</code> — not shared by family, not a pool checkbox (added 2026-11-28, <code>foundation-repair</code> only so far).</td></tr>
            <tr><td><strong>Climate Chart(s)</strong></td>
                <td>Real NOAA-backed charts (rainfall, temperature, freeze days, etc).</td>
                <td>Two layers: tied to the <code>climate_data</code> pool block above, THEN further filtered by a per-niche <code>climate_chart_ids[]</code> list (which specific chart types) — a second mechanism this screen doesn't manage yet.</td></tr>
        </tbody>
    </table>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Furniture — in or not in, by niche</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Area Map, City Info, and Housing Snapshot aren't listed below — the first two render
        unconditionally for every niche (nothing varies), and Housing Snapshot just follows the
        <code>housing_stock</code> pool block already shown above. These 3 pieces are the ones that
        actually differ niche to niche.
    </p>
    <div class="pcb-scroll">
    <table class="pcb-table">
        <thead><tr>
            <th style="width:96px;"><span class="pcb-vert">Piece</span></th>
            <th style="width:192px;"><span class="pcb-vert">What it is</span></th>
            <?php foreach ($allNiches as $n): ?><th class="pcb-fam"><span class="pcb-vert"><?= h($n['label'] ?: $n['niche_id']) ?></span></th><?php endforeach; ?>
        </tr></thead>
        <tbody>
            <tr>
                <td><strong>Safety Toolkit</strong></td>
                <td class="pcb-what">3-of-5 deterministic trust/verification org cards, hand-curated per niche.</td>
                <?php foreach ($allNiches as $n):
                    $hasSafety = !empty($n['safety_toolkit_items']);
                ?>
                    <td class="pcb-fam<?= $hasSafety ? ' pcb-checked' : '' ?>">
                        <input type="checkbox" disabled <?= $hasSafety ? 'checked' : '' ?>>
                        <?php if ($hasSafety): ?><span class="pcb-badge pcb-badge-default"><?= count($n['safety_toolkit_items']) ?> items</span><?php endif; ?>
                    </td>
                <?php endforeach; ?>
            </tr>
            <tr>
                <td><strong>Soil &amp; Foundation Snapshot</strong></td>
                <td class="pcb-what">Real USDA soil/shrink-swell data card.</td>
                <?php foreach ($allNiches as $n):
                    $hasSoil = !empty($n['wants_soil_snapshot']);
                ?>
                    <td class="pcb-fam<?= $hasSoil ? ' pcb-checked' : '' ?>">
                        <input type="checkbox" disabled <?= $hasSoil ? 'checked' : '' ?>>
                    </td>
                <?php endforeach; ?>
            </tr>
            <tr>
                <td><strong>Climate chart types</strong></td>
                <td class="pcb-what">Real NOAA-backed charts (rainfall, temperature, freeze days, etc), gated by a per-niche <code>climate_chart_ids[]</code> list.</td>
                <?php foreach ($allNiches as $n):
                    $chartIds = $n['climate_chart_ids'] ?? [];
                    $hasChart = !empty($chartIds);
                    $chartList = implode(', ', array_map(fn($id) => str_replace('_', ' ', $id), $chartIds));
                ?>
                    <td class="pcb-fam<?= $hasChart ? ' pcb-checked' : '' ?>">
                        <input type="checkbox" disabled <?= $hasChart ? 'checked' : '' ?>
                            title="<?= $hasChart ? h($chartList) : 'No climate_chart_ids set' ?>">
                        <?php if ($hasChart): ?><span class="pcb-badge pcb-badge-default"><?= count($chartIds) ?> types</span><?php endif; ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        </tbody>
    </table>
    </div>
    <p style="color:var(--pc-muted,#52607a);font-size:.78rem;margin-top:8px;">
        Hover a checked Climate chart cell to see which chart types are configured for that niche.
    </p>
</div>

<?php lpc_admin_close(); ?>
