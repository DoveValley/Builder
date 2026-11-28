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

$postedCity    = (array) ($_POST['city'] ?? []);
$postedService = (array) ($_POST['service'] ?? []);

foreach (PLUSCITIES_FAMILY_IDS as $familyId) {
    $family = pluscities_family_load($familyId);
    if (!$family) continue;

    $newCityBlocks    = array_values(array_intersect((array) ($postedCity[$familyId] ?? []), $cityCatalogSlugs));
    $newServiceBlocks = array_values(array_intersect((array) ($postedService[$familyId] ?? []), $serviceCatalogSlugs));

    // Strip anything from always-on/happy-path that's no longer in the pool
    // at all, so unchecking a block here can't leave a stale "always on"
    // entry pointing at a block this family no longer offers.
    $family['default_city_blocks']       = $newCityBlocks;
    $family['default_service_blocks']    = $newServiceBlocks;
    $family['always_city_blocks']        = array_values(array_intersect($family['always_city_blocks'] ?? [], $newCityBlocks));
    $family['always_service_blocks']     = array_values(array_intersect($family['always_service_blocks'] ?? [], $newServiceBlocks));
    $family['happy_path_city_blocks']    = array_values(array_intersect($family['happy_path_city_blocks'] ?? [], $newCityBlocks));
    $family['happy_path_service_blocks'] = array_values(array_intersect($family['happy_path_service_blocks'] ?? [], $newServiceBlocks));

    pluscities_family_save($familyId, $family);
}

pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_block_library', '', '');
header('Location: pluscities_blocks.php?msg=success:Block+library+saved');
exit;
