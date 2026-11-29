<?php
/**
 * admin/pluscities_niches.php — the real Niche Library admin screen from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 2/10: Platform-Owner-only
 * management of families, niche blueprints, and compliance presets.
 *
 * Modeled directly on admin/niche_profiles.php's list+form pattern (same
 * CSRF/role gate), extended with the new field set — family inheritance,
 * compliance presets, and real per-service keyword validation — rather than
 * inventing a new screen pattern.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:The+niche+library+is+managed+by+the+platform+only');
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

$editingFamily = !empty($_GET['edit_family']) ? pluscities_family_load($_GET['edit_family']) : null;
$editingNiche  = !empty($_GET['edit_niche'])  ? pluscities_niche_load($_GET['edit_niche'])   : null;
$editingPreset = !empty($_GET['edit_preset']) ? pluscities_preset_load($_GET['edit_preset']) : null;

$families = array_filter(array_map('pluscities_family_load', pluscities_family_list()));

// Flat catalog maps used only to compute the "Excluded" bucket (catalog
// slugs this family's pool doesn't include at all) — spine is deliberately
// left out, it's never a family-configurable concept.
$pcCityCatalogSlugs = $pcServiceCatalogSlugs = [];
foreach (platform_info_city_page_blocks_data() as $pcSection) {
    foreach ($pcSection['rows'] as $pcRow) {
        if (empty($pcRow['slug'])) continue;
        if (stripos($pcSection['title'], 'City pool') !== false) $pcCityCatalogSlugs[] = $pcRow['slug'];
        if (stripos($pcSection['title'], 'Service pool') !== false) $pcServiceCatalogSlugs[] = $pcRow['slug'];
    }
}
/**
 * The 4 real buckets a block can be in for a given family/pool — Always and
 * Default are stored fields, Optional and Excluded are both derived so
 * there's nothing extra to keep in sync. See includes/pluscities_niche_
 * library.php's happy_path_*_blocks comment for why Optional isn't stored.
 */
function pluscities_bucket_summary(array $default, array $always, array $happy, array $catalogUniverse): array
{
    return [
        'always'   => $always,
        'default'  => array_values(array_intersect($happy, $default)),
        'optional' => array_values(array_diff($default, $always, $happy)),
        'excluded' => array_values(array_diff($catalogUniverse, $default)),
    ];
}
$niches   = array_filter(array_map('pluscities_niche_load', pluscities_niche_list()));
$presets  = array_filter(array_map('pluscities_preset_load', array_map(
    fn($f) => basename($f, '.json'),
    glob(PLUSCITIES_COMPLIANCE_PRESETS_DIR . '*.json') ?: []
)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Niche Library — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_niches', 'Niche Library');
?>
<style>
.pc-card{background:#fff;border:1px solid var(--pc-line,#e2e8f2);border-radius:14px;padding:18px 20px;margin-bottom:16px;}
.pc-form-row{display:flex;gap:12px;flex-wrap:wrap;margin-top:10px;}
.pc-form-row .fg{flex:1;min-width:160px;}
.pc-form-row label{font-size:.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;}
.pc-form-row input,.pc-form-row select,.pc-form-row textarea{width:100%;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;font-family:inherit;}
.pc-row{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--pc-line,#e2e8f2);}
.pc-row:last-child{border-bottom:none;}
.pc-photo-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:18px;}
.pc-photo-tile img{width:100%;aspect-ratio:3/2;object-fit:cover;border-radius:10px;border:1px solid var(--pc-line,#e2e8f2);background:var(--pc-mist,#f4f7fb);}
.pc-photo-tile .caption{font-size:.78rem;color:var(--pc-muted,#52607a);margin:8px 0 6px;}
.pc-photo-tile .actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap;}
.pc-dropzone{border:2px dashed var(--pc-line,#d1d5db);border-radius:10px;padding:16px;text-align:center;font-size:.78rem;color:var(--pc-muted,#52607a);cursor:pointer;transition:border-color .15s,background .15s;}
.pc-dropzone:hover,.pc-dropzone.is-dragover{border-color:var(--pc-lime,#c8f55a);background:#fafdf2;}
.pc-dropzone.is-uploading{opacity:.6;pointer-events:none;}
.pc-check-badge{display:inline-block;min-width:46px;text-align:center;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.02em;padding:2px 8px;border-radius:10px;margin-right:8px;}
.pc-check-pass{background:#dcfce7;color:#166534;}
.pc-check-warn{background:#fef3c7;color:#92400e;}
.pc-check-fail{background:#fee2e2;color:#991b1b;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<div class="pc-card">
    <h3 style="margin-top:0;">Compliance Presets</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Named, reusable banned-phrase lists + validator-rule toggles — referenced by a family, swappable
        per niche if one is a genuine outlier.
    </p>
    <?php foreach ($presets as $p): ?>
        <div class="pc-row">
            <div><strong><?= h($p['label'] ?: $p['preset_id']) ?></strong>
                <div style="font-size:.78rem;color:var(--pc-muted,#52607a);"><?= h($p['preset_id']) ?></div></div>
            <a href="?edit_preset=<?= h($p['preset_id']) ?>" class="btn-sm-outline">Edit</a>
        </div>
    <?php endforeach; ?>
    <form method="post" action="pluscities_niches_save.php" class="pc-form-row" style="margin-top:14px;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="save_preset">
        <?php if ($editingPreset): ?><input type="hidden" name="existing_preset_id" value="<?= h($editingPreset['preset_id']) ?>"><?php endif; ?>
        <div class="fg"><label>Preset ID</label><input type="text" name="preset_id" required placeholder="e.g. contractor"
            value="<?= h($editingPreset['preset_id'] ?? '') ?>" <?= $editingPreset ? 'readonly' : '' ?>></div>
        <div class="fg"><label>Label</label><input type="text" name="label" value="<?= h($editingPreset['label'] ?? '') ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Banned Phrases (comma-separated)</label>
            <input type="text" name="banned_phrases" value="<?= h(implode(', ', $editingPreset['banned_phrases'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Validator Rule Toggles (comma-separated keys, e.g. show_license, no_unverifiable_pricing)</label>
            <input type="text" name="validator_rule_toggles" value="<?= h(implode(', ', array_keys($editingPreset['validator_rule_toggles'] ?? []))) ?>"></div>
        <div style="flex-basis:100%;"><button type="submit" class="btn-open"><?= $editingPreset ? 'Save Preset' : 'Add Preset' ?></button></div>
    </form>
    <?php if ($editingPreset): ?>
    <div style="margin-top:18px;padding-top:14px;border-top:1px solid #fecaca;">
        <h4 style="margin:0 0 6px;color:#991b1b;">Danger Zone</h4>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
            Refused if any family or niche still references this preset. Soft delete — recoverable by
            hand from the file quarantine. Type the exact label to confirm.
        </p>
        <form method="post" action="pluscities_niches_save.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;"
              onsubmit="return pcConfirmDeleteNamed(this, <?= json_encode($editingPreset['label'] ?: $editingPreset['preset_id']) ?>, 'preset');">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="delete_preset">
            <input type="hidden" name="preset_id" value="<?= h($editingPreset['preset_id']) ?>">
            <input type="text" name="confirm_label" placeholder="Type &quot;<?= h($editingPreset['label'] ?: $editingPreset['preset_id']) ?>&quot; to confirm" style="font-size:.84rem;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;min-width:240px;">
            <button type="submit" class="btn-sm-danger">Delete Preset</button>
        </form>
    </div>
    <?php endif; ?>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Families</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Sets defaults every niche in it inherits — schema type, default city-block pool, compliance
        preset, approved sources, radius, which research topics are relevant.
    </p>
    <?php foreach ($families as $f):
        $pcCityBuckets    = pluscities_bucket_summary($f['default_city_blocks'] ?? [], $f['always_city_blocks'] ?? [], $f['happy_path_city_blocks'] ?? [], $pcCityCatalogSlugs);
        $pcServiceBuckets = pluscities_bucket_summary($f['default_service_blocks'] ?? [], $f['always_service_blocks'] ?? [], $f['happy_path_service_blocks'] ?? [], $pcServiceCatalogSlugs);
    ?>
        <div class="pc-row" style="align-items:flex-start;">
            <div style="flex:1;">
                <strong><?= h($f['label'] ?: $f['family_id']) ?></strong>
                <div style="font-size:.78rem;color:var(--pc-muted,#52607a);"><?= h($f['family_id']) ?> — preset: <?= h($f['compliance_preset'] ?: '—') ?></div>
                <div style="font-size:.76rem;margin-top:6px;line-height:1.6;">
                    <strong>City</strong> —
                    Always: <?= h($pcCityBuckets['always'] ? implode(', ', $pcCityBuckets['always']) : '—') ?> ·
                    Default: <?= h($pcCityBuckets['default'] ? implode(', ', $pcCityBuckets['default']) : '—') ?> ·
                    Optional: <?= h($pcCityBuckets['optional'] ? implode(', ', $pcCityBuckets['optional']) : '—') ?> ·
                    Excluded: <?= h($pcCityBuckets['excluded'] ? implode(', ', $pcCityBuckets['excluded']) : '—') ?>
                </div>
                <div style="font-size:.76rem;margin-top:2px;line-height:1.6;">
                    <strong>Service</strong> —
                    Always: <?= h($pcServiceBuckets['always'] ? implode(', ', $pcServiceBuckets['always']) : '—') ?> ·
                    Default: <?= h($pcServiceBuckets['default'] ? implode(', ', $pcServiceBuckets['default']) : '—') ?> ·
                    Optional: <?= h($pcServiceBuckets['optional'] ? implode(', ', $pcServiceBuckets['optional']) : '—') ?> ·
                    Excluded: <?= h($pcServiceBuckets['excluded'] ? implode(', ', $pcServiceBuckets['excluded']) : '—') ?>
                </div>
            </div>
            <a href="?edit_family=<?= h($f['family_id']) ?>" class="btn-sm-outline">Edit</a>
        </div>
    <?php endforeach; ?>
    <form method="post" action="pluscities_niches_save.php" class="pc-form-row" style="margin-top:14px;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="save_family">
        <?php if ($editingFamily): ?><input type="hidden" name="existing_family_id" value="<?= h($editingFamily['family_id']) ?>"><?php endif; ?>
        <div class="fg"><label>Family ID</label>
            <select name="family_id" required <?= $editingFamily ? 'disabled' : '' ?>>
                <?php foreach (PLUSCITIES_FAMILY_IDS as $fid): ?>
                    <option value="<?= h($fid) ?>" <?= ($editingFamily['family_id'] ?? '') === $fid ? 'selected' : '' ?>><?= h($fid) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($editingFamily): ?><input type="hidden" name="family_id" value="<?= h($editingFamily['family_id']) ?>"><?php endif; ?>
        </div>
        <div class="fg"><label>Label</label><input type="text" name="label" value="<?= h($editingFamily['label'] ?? '') ?>"></div>
        <div class="fg"><label>Schema Type Family</label><input type="text" name="schema_type_family" placeholder="e.g. LocalBusiness" value="<?= h($editingFamily['schema_type_family'] ?? '') ?>"></div>
        <div class="fg"><label>Compliance Preset</label>
            <select name="compliance_preset">
                <option value="">—</option>
                <?php foreach ($presets as $p): ?>
                    <option value="<?= h($p['preset_id']) ?>" <?= ($editingFamily['compliance_preset'] ?? '') === $p['preset_id'] ? 'selected' : '' ?>><?= h($p['label'] ?: $p['preset_id']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="fg"><label>Default Radius (minutes)</label><input type="number" name="default_radius_minutes" value="<?= h($editingFamily['default_radius_minutes'] ?? 25) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Default City Blocks — the full pool (comma-separated)</label>
            <input type="text" name="default_city_blocks" placeholder="climate_data, housing_stock, neighborhoods, permits, utilities, hoa_rules, seasonal_guide, hazards, reviews_from_city"
                value="<?= h(implode(', ', $editingFamily['default_city_blocks'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Always City Blocks — auto-included, never swappable out (comma-separated, must be in the pool above)</label>
            <input type="text" name="always_city_blocks" placeholder="housing_stock, neighborhoods, climate_data"
                value="<?= h(implode(', ', $editingFamily['always_city_blocks'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Default (Happy-Path) City Blocks — pre-selected but swappable (comma-separated, must be in the pool above, not in Always)</label>
            <input type="text" name="happy_path_city_blocks" placeholder="reviews_from_city, hazards, seasonal_guide"
                value="<?= h(implode(', ', $editingFamily['happy_path_city_blocks'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Default Service Blocks — the full pool (comma-separated)</label>
            <input type="text" name="default_service_blocks" placeholder="common_problems, cited_expert_guidance, niche_data_table, process, cost_factors, why_choose_us, repair_vs_replace, maintenance, before_the_tech_arrives"
                value="<?= h(implode(', ', $editingFamily['default_service_blocks'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Always Service Blocks — auto-included, never swappable out (comma-separated, must be in the pool above)</label>
            <input type="text" name="always_service_blocks" placeholder="common_problems, process"
                value="<?= h(implode(', ', $editingFamily['always_service_blocks'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Default (Happy-Path) Service Blocks — pre-selected but swappable (comma-separated, must be in the pool above, not in Always)</label>
            <input type="text" name="happy_path_service_blocks" placeholder="why_choose_us, cost_factors, cited_expert_guidance"
                value="<?= h(implode(', ', $editingFamily['happy_path_service_blocks'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Approved Sources (comma-separated domains)</label>
            <input type="text" name="approved_sources" value="<?= h(implode(', ', $editingFamily['approved_sources'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Research Topics (comma-separated)</label>
            <input type="text" name="research_topics" placeholder="neighborhoods, permits, utilities, hoa, hazards, seasons, civic"
                value="<?= h(implode(', ', $editingFamily['research_topics'] ?? [])) ?>"></div>
        <div style="flex-basis:100%;"><button type="submit" class="btn-open"><?= $editingFamily ? 'Save Family' : 'Add Family' ?></button></div>
    </form>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Niche Blueprints</h3>
    <p style="color:var(--pc-muted,#52607a);font-size:.84rem;">
        Inherits a family's defaults and adds what's actually niche-specific — services with real,
        validated keywords; a denylist against the family's block pool; extra approved sources.
    </p>
    <?php foreach ($niches as $n): ?>
        <div class="pc-row">
            <div><strong><?= h($n['label'] ?: $n['niche_id']) ?></strong>
                <div style="font-size:.78rem;color:var(--pc-muted,#52607a);"><?= h($n['niche_id']) ?> — family: <?= h($n['family_id']) ?> — <?= count($n['services']) ?> service(s)</div></div>
            <a href="?edit_niche=<?= h($n['niche_id']) ?>" class="btn-sm-outline">Edit</a>
        </div>
    <?php endforeach; ?>

    <?php if ($editingNiche):
        $pcChecklist = pluscities_niche_build_checklist(pluscities_niche_resolved($editingNiche['niche_id']));
    ?>
    <div style="margin-top:18px;padding-top:14px;border-top:1px solid var(--pc-line,#e2e8f2);">
        <h4 style="margin:0 0 8px;">Build Checklist — <?= h($editingNiche['label'] ?: $editingNiche['niche_id']) ?></h4>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 10px;">
            Applies the same way to every real niche — a niche that hasn't adopted the newer driver
            system shows those items as a real warning, not hidden.
        </p>
        <?php foreach ($pcChecklist as $pcItem): ?>
            <div class="pc-row">
                <div>
                    <span class="pc-check-badge pc-check-<?= h($pcItem['status']) ?>"><?= h($pcItem['status']) ?></span>
                    <strong><?= h($pcItem['label']) ?></strong>
                    <div style="font-size:.78rem;color:var(--pc-muted,#52607a);margin-top:2px;"><?= h($pcItem['detail']) ?></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <form method="post" action="pluscities_niches_save.php" class="pc-form-row" style="margin-top:14px;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="save_niche">
        <?php if ($editingNiche): ?><input type="hidden" name="existing_niche_id" value="<?= h($editingNiche['niche_id']) ?>"><?php endif; ?>
        <div class="fg"><label>Niche ID</label><input type="text" name="niche_id" required placeholder="e.g. hvac"
            value="<?= h($editingNiche['niche_id'] ?? '') ?>" <?= $editingNiche ? 'readonly' : '' ?>></div>
        <div class="fg"><label>Label</label><input type="text" name="label" value="<?= h($editingNiche['label'] ?? '') ?>"></div>
        <div class="fg"><label>Family</label>
            <select name="family_id" required>
                <?php foreach (PLUSCITIES_FAMILY_IDS as $fid): ?>
                    <option value="<?= h($fid) ?>" <?= ($editingNiche['family_id'] ?? '') === $fid ? 'selected' : '' ?>><?= h($fid) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="fg"><label>Schema Subtype</label><input type="text" name="schema_subtype" placeholder="e.g. HVACBusiness" value="<?= h($editingNiche['schema_subtype'] ?? '') ?>"></div>
        <div class="fg"><label>Service Noun</label><input type="text" name="service_noun" value="<?= h($editingNiche['service_noun'] ?? '') ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Local Angle</label><input type="text" name="local_angle" value="<?= h($editingNiche['local_angle'] ?? '') ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Seasonal Calendar</label><input type="text" name="seasonal_calendar" value="<?= h($editingNiche['seasonal_calendar'] ?? '') ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Blocks Off (denylist against family's city pool, comma-separated)</label>
            <input type="text" name="blocks_off" value="<?= h(implode(', ', $editingNiche['blocks_off'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Service Blocks Off (denylist against family's service pool, comma-separated)</label>
            <input type="text" name="service_blocks_off" value="<?= h(implode(', ', $editingNiche['service_blocks_off'] ?? [])) ?>"></div>

        <h4 style="flex-basis:100%;margin:10px 0 0;">Services</h4>
        <p style="flex-basis:100%;font-size:.78rem;color:var(--pc-muted,#52607a);margin:0;">
            One per line: <code>slug|label|primary_keyword</code>. Secondary keywords and real keyword
            data are managed once a service exists (Validate Keyword button appears after saving).
        </p>
        <div class="fg" style="flex-basis:100%;">
            <textarea name="services_lines" style="min-height:70px;" placeholder="ac-repair|AC Repair|ac repair"><?php
                foreach (($editingNiche['services'] ?? []) as $svc) {
                    echo h(($svc['slug'] ?? '') . '|' . ($svc['label'] ?? '') . '|' . ($svc['primary_keyword'] ?? '')) . "\n";
                }
            ?></textarea>
        </div>

        <h4 style="flex-basis:100%;margin:10px 0 0;">Main Service</h4>
        <p style="flex-basis:100%;font-size:.78rem;color:var(--pc-muted,#52607a);margin:0;">
            Exactly one service is the niche's flagship — it gets the larger page-recipe target
            (more blocks, more words) than every other ("secondary") service.
        </p>
        <div class="fg" style="flex-basis:100%;">
            <select name="main_service_slug">
                <option value="">— none yet —</option>
                <?php foreach (($editingNiche['services'] ?? []) as $svc): ?>
                    <option value="<?= h($svc['slug']) ?>" <?= !empty($svc['main']) ? 'selected' : '' ?>><?= h($svc['label'] ?? $svc['slug']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <h4 style="flex-basis:100%;margin:10px 0 0;">Service Drivers</h4>
        <p style="flex-basis:100%;font-size:.78rem;color:var(--pc-muted,#52607a);margin:0;">
            For each service, list 3+ local-fact drivers that actually explain that service's problem —
            in order (first qualifying driver with a chart wins the page's one visual; see the "Niche to
            Page Architecture" tab). One per line: <code>service_slug|driver_key|angle</code> — angle is
            optional, but required whenever two services share the same driver key (so the two don't read
            identically). Driver keys: soil, climate, house-age, permits, hoa, seasons, hazards,
            neighborhoods, utilities.
        </p>
        <div class="fg" style="flex-basis:100%;">
            <textarea name="service_drivers_lines" style="min-height:100px;" placeholder="foundation-repair|soil|general shrink-swell clay movement as the root cause of most calls"><?php
                foreach (($editingNiche['services'] ?? []) as $svc) {
                    foreach (($svc['drivers'] ?? []) as $d) {
                        echo h(($svc['slug'] ?? '') . '|' . ($d['key'] ?? '') . '|' . ($d['angle'] ?? '')) . "\n";
                    }
                }
            ?></textarea>
        </div>
        <div class="fg" style="flex-basis:100%;"><label>Dual-Visual Services (comma-separated service slugs — allow 2 charts instead of 1 for these, only where the content genuinely supports it)</label>
            <input type="text" name="dual_visual_services" value="<?= h(implode(', ', array_values(array_map(
                fn($svc) => $svc['slug'],
                array_filter($editingNiche['services'] ?? [], fn($svc) => !empty($svc['dual_visual']))
            )))) ?>"></div>

        <?php
        $pcDriverLib = pluscities_driver_library();
        $pcServicesWithChartDrivers = array_filter($editingNiche['services'] ?? [], function ($svc) use ($pcDriverLib) {
            foreach (($svc['drivers'] ?? []) as $d) { if (!empty($pcDriverLib[$d['key'] ?? '']['visual'])) return true; }
            return false;
        });
        ?>
        <?php if ($pcServicesWithChartDrivers): ?>
        <h4 style="flex-basis:100%;margin:10px 0 0;">Diagram Choice</h4>
        <p style="flex-basis:100%;font-size:.78rem;color:var(--pc-muted,#52607a);margin:0;">
            Which chart each service deliberately shows — defaults to the first qualifying driver above if
            left as "Default (first qualifying)". Only lists this service's own drivers that actually have
            a chart. If the chosen one has no real data for a given city, it falls back automatically —
            never a broken or empty chart.
        </p>
        <?php foreach ($pcServicesWithChartDrivers as $svc):
            $chartDrivers = array_values(array_filter($svc['drivers'] ?? [], fn($d) => !empty($pcDriverLib[$d['key'] ?? '']['visual'])));
            $slots = !empty($svc['dual_visual']) ? 2 : 1;
            $chosen = $svc['chosen_visual_drivers'] ?? [];
        ?>
            <div class="fg" style="flex-basis:100%;max-width:320px;"><label><?= h($svc['label'] ?: $svc['slug']) ?></label>
                <?php for ($i = 0; $i < $slots; $i++): ?>
                <select name="chosen_visual_drivers[<?= h($svc['slug']) ?>][]" style="margin-bottom:4px;">
                    <option value="">Default (first qualifying)</option>
                    <?php foreach ($chartDrivers as $d): ?>
                        <option value="<?= h($d['key']) ?>" <?= ($chosen[$i] ?? '') === $d['key'] ? 'selected' : '' ?>>
                            <?= h($d['key']) ?> (<?= h($pcDriverLib[$d['key']]['visual']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php endfor; ?>
            </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <div class="fg" style="flex-basis:100%;"><label>Trust Bar Items (comma-separated)</label>
            <input type="text" name="trust_bar_items" placeholder="Licensed HVAC Technicians, Locally Owned &amp; Operated, Same-Day Service Available, Real Customer Reviews"
                value="<?= h(implode(', ', $editingNiche['trust_bar_items'] ?? [])) ?>"></div>
        <div class="fg" style="flex-basis:100%;"><label>Approved Sources — Extra (comma-separated domains, on top of the family's own)</label>
            <input type="text" name="approved_sources_extra" value="<?= h(implode(', ', $editingNiche['approved_sources_extra'] ?? [])) ?>"></div>

        <h4 style="flex-basis:100%;margin:10px 0 0;">Reference Table (the shared table every page in this niche shows — niche_data_table block)</h4>
        <div class="fg" style="flex-basis:100%;"><label>Table Title</label>
            <input type="text" name="niche_table_title" value="<?= h($editingNiche['niche_table']['title'] ?? '') ?>"></div>
        <div class="fg" style="flex-basis:100%;">
            <label>Table rows — first line is the column headers, then one row per line, pipe-separated</label>
            <textarea name="niche_table_lines" style="min-height:90px;" placeholder="Issue|Likely Cause|Urgency"><?php
                if (!empty($editingNiche['niche_table']['columns'])) {
                    echo h(implode('|', $editingNiche['niche_table']['columns'])) . "\n";
                }
                foreach (($editingNiche['niche_table']['rows'] ?? []) as $row) {
                    echo h(implode('|', $row)) . "\n";
                }
            ?></textarea>
        </div>

        <h4 style="flex-basis:100%;margin:10px 0 0;">Custom Research Fields</h4>
        <p style="flex-basis:100%;font-size:.78rem;color:var(--pc-muted,#52607a);margin:0;">
            One per line: <code>key|what to research/ask</code> — extra per-city facts beyond the standard
            topics, read by <code>generate.py</code>'s research step.
        </p>
        <div class="fg" style="flex-basis:100%;">
            <textarea name="custom_research_fields_lines" style="min-height:50px;" placeholder="top_employers|The 3 largest employers in this city"><?php
                foreach (($editingNiche['custom_research_fields'] ?? []) as $f) {
                    echo h(($f['key'] ?? '') . '|' . ($f['ask'] ?? '')) . "\n";
                }
            ?></textarea>
        </div>

        <h4 style="flex-basis:100%;margin:10px 0 0;">Blog Topics</h4>
        <p style="flex-basis:100%;font-size:.78rem;color:var(--pc-muted,#52607a);margin:0;">
            One per line: <code>slug|title|focus keyword|tag|related slugs (comma-separated, optional)</code>
        </p>
        <div class="fg" style="flex-basis:100%;">
            <textarea name="blog_topics_lines" style="min-height:70px;" placeholder="seasonal-ac-maintenance|5 AC Maintenance Tips Before Summer|ac maintenance tips|maintenance"><?php
                foreach (($editingNiche['blog_topics'] ?? []) as $bt) {
                    echo h(($bt['slug'] ?? '') . '|' . ($bt['title'] ?? '') . '|' . ($bt['focus_keyword'] ?? '') . '|'
                        . ($bt['tag'] ?? '') . '|' . implode(',', $bt['related_topics'] ?? [])) . "\n";
                }
            ?></textarea>
        </div>

        <div style="flex-basis:100%;"><button type="submit" class="btn-open"><?= $editingNiche ? 'Save Niche' : 'Add Niche' ?></button></div>
    </form>

    <?php if ($editingNiche): ?>
        <h4 style="margin-top:18px;">Images</h4>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
            The default photo every client in this niche gets until they upload their own (see
            <code>pluscities_resolve_image_url()</code>) — same slot concept as a client's own Photos screen,
            one level up.
        </p>
        <?php if (!$editingNiche['image_slots']): ?>
            <p style="font-size:.84rem;color:var(--pc-muted,#52607a);">No image slots yet — add one below.</p>
        <?php else: ?>
        <div class="pc-photo-grid" style="margin-bottom:14px;">
            <?php foreach ($editingNiche['image_slots'] as $slot):
                $imgPath = $slot['default_image_path'] ?? '';
                $imgUrl  = $imgPath ? '/' . ltrim($imgPath, '/') : '';
            ?>
            <div class="pc-photo-tile">
                <?php if ($imgUrl): ?><img src="<?= h($imgUrl) ?>" alt="<?= h($slot['label']) ?>"><?php endif; ?>
                <div class="caption"><strong><?= h($slot['label']) ?></strong> — <?= $imgUrl ? 'default set' : 'no image yet' ?></div>
                <div class="actions">
                    <form method="post" action="pluscities_niches_save.php" enctype="multipart/form-data" style="display:flex;gap:6px;">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="upload_niche_image">
                        <input type="hidden" name="niche_id" value="<?= h($editingNiche['niche_id']) ?>">
                        <input type="hidden" name="slot_id" value="<?= h($slot['slot_id']) ?>">
                        <input type="file" name="image_file" accept="image/png,image/jpeg,image/webp" required style="font-size:.76rem;max-width:140px;">
                        <button type="submit" class="btn-sm-outline">Upload</button>
                    </form>
                    <form method="post" action="pluscities_niches_save.php" onsubmit="return confirm('Remove this image slot? The uploaded photo file itself is left in place, just no longer used.');">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="remove_image_slot">
                        <input type="hidden" name="niche_id" value="<?= h($editingNiche['niche_id']) ?>">
                        <input type="hidden" name="slot_id" value="<?= h($slot['slot_id']) ?>">
                        <button type="submit" class="btn-sm-danger">Remove</button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php
            // Tied to a real block type, not a free-text name — a slot only
            // ever gets used by pluscities_resolve_image_url() because some
            // block's render code looks up its own block_type as the slot_id
            // (today, only Hero does), so "add a slot" really means "pick
            // which block this niche's clients will get a default photo for."
            $usedSlotIds  = array_column($editingNiche['image_slots'], 'slot_id');
            $blockOptions = [];
            foreach (platform_info_city_page_blocks_data() as $section) {
                foreach ($section['rows'] as $r) {
                    if (!in_array($r['slug'], $usedSlotIds, true)) $blockOptions[$r['slug']] = $r['block'];
                }
            }
        ?>
        <?php if ($blockOptions): ?>
        <form method="post" action="pluscities_niches_save.php" class="pc-form-row">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="add_image_slot">
            <input type="hidden" name="niche_id" value="<?= h($editingNiche['niche_id']) ?>">
            <div class="fg"><label>Add a default photo for block</label>
                <select name="slot_id" required>
                    <?php foreach ($blockOptions as $slug => $label): ?>
                        <option value="<?= h($slug) ?>"><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="align-self:flex-end;"><button type="submit" class="btn-sm-outline">Add Image Slot</button></div>
        </form>
        <?php endif; ?>

        <h4 style="margin-top:18px;">Per-Service Photos</h4>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
            One photo per service, used instead of the shared default above for that service's own
            pages — e.g. a real helical-pier photo for Helical Pier Installation rather than the
            generic hero shot. Drop a photo on a service's box, or click it to choose one; it saves
            immediately, no separate upload step. A service with no photo here just keeps using the
            shared default above.
        </p>
        <div class="pc-photo-grid" id="pc-service-photo-grid">
            <?php foreach ($editingNiche['services'] as $svc):
                $svcImgPath = $svc['photo']['default_image_path'] ?? '';
                $svcImgUrl  = $svcImgPath ? '/' . ltrim($svcImgPath, '/') : '';
            ?>
            <div class="pc-photo-tile" data-service-slug="<?= h($svc['slug']) ?>">
                <div class="pc-dropzone" style="<?= $svcImgUrl ? 'padding:0;border-style:solid;' : '' ?>">
                    <?php if ($svcImgUrl): ?>
                        <img src="<?= h($svcImgUrl) ?>" alt="<?= h($svc['label']) ?>">
                    <?php else: ?>
                        Drop a photo here or click to choose
                    <?php endif; ?>
                </div>
                <div class="caption"><strong><?= h($svc['label']) ?></strong> — <?= $svcImgUrl ? 'own photo set' : 'using shared default' ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <script>
        (function() {
            var grid = document.getElementById('pc-service-photo-grid');
            if (!grid) return;
            var nicheId = <?= json_encode($editingNiche['niche_id']) ?>;
            var csrf = <?= json_encode($csrf) ?>;

            function upload(zone, file) {
                zone.classList.add('is-uploading');
                var fd = new FormData();
                fd.append('csrf_token', csrf);
                fd.append('action', 'upload_service_photo');
                fd.append('niche_id', nicheId);
                fd.append('service_slug', zone.closest('.pc-photo-tile').dataset.serviceSlug);
                fd.append('image_file', file);
                fetch('pluscities_niches_save.php', { method: 'POST', body: fd })
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        zone.classList.remove('is-uploading');
                        if (!data || !data.ok) {
                            alert((data && data.msg) || 'Could not save that photo — try again.');
                            return;
                        }
                        zone.style.padding = '0';
                        zone.style.borderStyle = 'solid';
                        zone.innerHTML = '<img src="' + data.path + '" alt="">';
                        var caption = zone.closest('.pc-photo-tile').querySelector('.caption');
                        if (caption) caption.innerHTML = caption.querySelector('strong').outerHTML + ' — own photo set';
                    })
                    .catch(function() {
                        zone.classList.remove('is-uploading');
                        alert('Could not save that photo — try again.');
                    });
            }

            grid.querySelectorAll('.pc-dropzone').forEach(function(zone) {
                var input = document.createElement('input');
                input.type = 'file';
                input.accept = 'image/png,image/jpeg,image/webp';
                input.style.display = 'none';
                zone.appendChild(input);

                zone.addEventListener('click', function() { input.click(); });
                input.addEventListener('change', function() {
                    if (input.files && input.files[0]) upload(zone, input.files[0]);
                });
                ['dragenter', 'dragover'].forEach(function(ev) {
                    zone.addEventListener(ev, function(e) { e.preventDefault(); zone.classList.add('is-dragover'); });
                });
                ['dragleave', 'drop'].forEach(function(ev) {
                    zone.addEventListener(ev, function(e) { e.preventDefault(); zone.classList.remove('is-dragover'); });
                });
                zone.addEventListener('drop', function(e) {
                    var f = e.dataTransfer.files && e.dataTransfer.files[0];
                    if (f) upload(zone, f);
                });
            });
        })();
        </script>

        <h4 style="margin-top:18px;">Validate a service's keyword</h4>
        <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
            Runs once, against real search data, using the same shared keyword-scoring module the fleet
            already uses (<code>infra_kw_score()</code>) — not a per-page cost.
        </p>
        <?php foreach ($editingNiche['services'] as $svc): ?>
            <form method="post" action="pluscities_niches_save.php" style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="validate_keyword">
                <input type="hidden" name="niche_id" value="<?= h($editingNiche['niche_id']) ?>">
                <input type="hidden" name="service_slug" value="<?= h($svc['slug']) ?>">
                <span style="min-width:160px;"><?= h($svc['label']) ?></span>
                <span style="font-size:.78rem;color:var(--pc-muted,#52607a);">
                    <?= !empty($svc['primary_keyword_data'])
                        ? 'score ' . h((string) $svc['primary_keyword_data']['score']) . '/10 (checked ' . h($svc['primary_keyword_data']['checked_at']) . ')'
                        : 'not yet validated' ?>
                </span>
                <button type="submit" class="btn-sm-outline">Validate Keyword</button>
            </form>
        <?php endforeach; ?>

        <div style="margin-top:18px;padding-top:14px;border-top:1px solid #fecaca;">
            <h4 style="margin:0 0 6px;color:#991b1b;">Danger Zone</h4>
            <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:0 0 8px;">
                Refused if any real client still points at this niche. Soft delete — recoverable by hand
                from the file quarantine. Type the exact label to confirm.
            </p>
            <form method="post" action="pluscities_niches_save.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;"
                  onsubmit="return pcConfirmDeleteNamed(this, <?= json_encode($editingNiche['label'] ?: $editingNiche['niche_id']) ?>, 'niche');">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="delete_niche">
                <input type="hidden" name="niche_id" value="<?= h($editingNiche['niche_id']) ?>">
                <input type="text" name="confirm_label" placeholder="Type &quot;<?= h($editingNiche['label'] ?: $editingNiche['niche_id']) ?>&quot; to confirm" style="font-size:.84rem;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;min-width:240px;">
                <button type="submit" class="btn-sm-danger">Delete Niche</button>
            </form>
        </div>
    <?php endif; ?>
</div>
<script>
function pcConfirmDeleteNamed(form, expectedName, kind) {
    var typed = form.querySelector('[name="confirm_label"]').value.trim();
    if (typed !== expectedName) {
        alert('Type the exact label ("' + expectedName + '") to confirm deletion.');
        return false;
    }
    return confirm('Permanently remove this ' + kind + ' ("' + expectedName + '")? It can only be restored by hand from the file quarantine afterward.');
}
</script>

<?php lpc_admin_close(); ?>
