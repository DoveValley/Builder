<?php
/**
 * admin/pluscities_blocks_save.php — save handler for admin/pluscities_blocks.php.
 * Writes to the exact same family fields admin/pluscities_niches_save.php's
 * save_family action does (default_city_blocks/default_service_blocks), just
 * computed from a checkbox grid instead of a comma-separated text field.
 *
 * Loads each family's FULL current record first and saves it back whole —
 * pluscities_family_save() deep-merges against blank defaults, not against
 * what's already on disk, so submitting a partial array here would silently
 * blank out label/compliance_preset/radius/etc. Same reasoning save_family
 * already follows.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:The+block+library+is+managed+by+the+platform+only');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_blocks.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_blocks.php?msg=error:Invalid+request+token');
    exit;
}

// Real catalog slugs, not trusted blindly from the posted checkboxes — same
// discipline save_family uses, just applied per-pool instead of per-field.
$cityCatalogSlugs = $serviceCatalogSlugs = [];
foreach (platform_info_city_page_blocks_data() as $section) {
    foreach ($section['rows'] as $row) {
        if (empty($row['slug'])) continue;
        if (stripos($section['title'], 'City pool') !== false) $cityCatalogSlugs[] = $row['slug'];
        if (stripos($section['title'], 'Service pool') !== false) $serviceCatalogSlugs[] = $row['slug'];
    }
}

/** Turns the posted {slug: 'off'|'optional'|'default'|'always'} map for one
 *  family into the 3 arrays pluscities_family_save() actually stores —
 *  single control in, 3 real fields out (added 2026-12-05, step 3: this
 *  used to be a plain pool checkbox here plus separate Always/Default
 *  text-field edits on a different page entirely). */
function pcb_status_map_to_arrays(array $statusMap, array $catalogSlugs): array
{
    $pool = $always = $happy = [];
    foreach ($catalogSlugs as $slug) {
        $status = $statusMap[$slug] ?? 'off';
        if (!in_array($status, ['off', 'optional', 'default', 'always'], true)) $status = 'off';
        if ($status === 'off') continue;
        $pool[] = $slug;
        if ($status === 'always') $always[] = $slug;
        if ($status === 'default') $happy[] = $slug;
    }
    return [$pool, $always, $happy];
}

$postedCityStatus    = (array) ($_POST['city_status'] ?? []);
$postedServiceStatus = (array) ($_POST['service_status'] ?? []);

foreach (PLUSCITIES_FAMILY_IDS as $familyId) {
    $family = pluscities_family_load($familyId);
    if (!$family) continue;

    [$cityPool, $cityAlways, $cityHappy] = pcb_status_map_to_arrays((array) ($postedCityStatus[$familyId] ?? []), $cityCatalogSlugs);
    [$servicePool, $serviceAlways, $serviceHappy] = pcb_status_map_to_arrays((array) ($postedServiceStatus[$familyId] ?? []), $serviceCatalogSlugs);

    $family['default_city_blocks']       = $cityPool;
    $family['always_city_blocks']        = $cityAlways;
    $family['happy_path_city_blocks']    = $cityHappy;
    $family['default_service_blocks']    = $servicePool;
    $family['always_service_blocks']     = $serviceAlways;
    $family['happy_path_service_blocks'] = $serviceHappy;

    pluscities_family_save($familyId, $family);
}

pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_block_library', '', '');
header('Location: pluscities_blocks.php?msg=success:Block+library+saved');
exit;
