<?php
/**
 * admin/pluscities_niche_blocks_save.php — save handler for the "Niche
 * Overrides" section of admin/pluscities_blocks.php: per-niche denylist
 * (blocks_off/service_blocks_off) against each niche's family pool.
 *
 * Loads each niche's FULL current record first and saves it back whole —
 * pluscities_niche_save() deep-merges against blank defaults, not against
 * what's already on disk, so submitting a partial array here would silently
 * blank out services/image_slots/etc. Same reasoning admin/pluscities_blocks_
 * save.php already follows for families.
 *
 * Always-on blocks are never part of the posted checkbox set (the form
 * doesn't render a checkbox for them at all — see pluscities_blocks.php) and
 * are also excluded from the pickable pool computed here, so they can never
 * end up in blocks_off/service_blocks_off through this handler.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:The+niche+library+is+managed+by+the+platform+only');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_blocks.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_blocks.php?msg=error:Invalid+request+token');
    exit;
}

$postedCity    = (array) ($_POST['niche_city'] ?? []);
$postedService = (array) ($_POST['niche_service'] ?? []);

foreach (pluscities_niche_list() as $nicheId) {
    $niche = pluscities_niche_load($nicheId);
    if (!$niche) continue;
    $family = pluscities_family_load($niche['family_id']);
    if (!$family) continue;

    $cityPickable    = array_values(array_diff($family['default_city_blocks'] ?? [], $family['always_city_blocks'] ?? []));
    $servicePickable = array_values(array_diff($family['default_service_blocks'] ?? [], $family['always_service_blocks'] ?? []));

    $cityIncluded    = array_values(array_intersect((array) ($postedCity[$nicheId] ?? []), $cityPickable));
    $serviceIncluded = array_values(array_intersect((array) ($postedService[$nicheId] ?? []), $servicePickable));

    $niche['blocks_off']         = array_values(array_diff($cityPickable, $cityIncluded));
    $niche['service_blocks_off'] = array_values(array_diff($servicePickable, $serviceIncluded));

    pluscities_niche_save($nicheId, $niche);
}

pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_niche_block_overrides', '', '');
header('Location: pluscities_blocks.php?msg=success:Niche+block+overrides+saved');
exit;
