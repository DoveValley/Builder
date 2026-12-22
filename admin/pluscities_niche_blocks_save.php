<?php
/**
 * admin/pluscities_niche_blocks_save.php — save handler for the "Niche
 * Overrides" section of admin/pluscities_blocks.php: per-niche Off/Optional/
 * Default status (blocks_off/service_blocks_off + happy_path_*_blocks
 * override) against each niche's family pool.
 *
 * Loads each niche's FULL current record first and saves it back whole —
 * pluscities_niche_save() deep-merges against blank defaults, not against
 * what's already on disk, so submitting a partial array here would silently
 * blank out services/image_slots/etc. Same reasoning admin/pluscities_blocks_
 * save.php already follows for families.
 *
 * Always-on blocks are never part of the posted status set (the form doesn't
 * render a dropdown for them at all — see pluscities_blocks.php) and are also
 * excluded from the pickable pool computed here, so they can never end up in
 * blocks_off/service_blocks_off/happy_path_*_blocks through this handler.
 *
 * Added 2026-12-22 (Scott: "simple and maintainable via the panel"): every
 * niche's happy_path_*_blocks gets explicitly (re)written on every save here,
 * same discipline blocks_off already followed — a niche that was previously
 * inheriting its family's Default list (null) just has that same effective
 * state locked in as an explicit list the first time anyone saves this form,
 * not silently changed. A niche's dropdowns always render its CURRENT
 * effective status (its own override if set, else the family's), so an
 * untouched niche round-trips to the same state it started in.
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

$postedCityStatus    = (array) ($_POST['niche_city_status'] ?? []);
$postedServiceStatus = (array) ($_POST['niche_service_status'] ?? []);

foreach (pluscities_niche_list() as $nicheId) {
    $niche = pluscities_niche_load($nicheId);
    if (!$niche) continue;
    $family = pluscities_family_load($niche['family_id']);
    if (!$family) continue;

    $cityPickable    = array_values(array_diff($family['default_city_blocks'] ?? [], $family['always_city_blocks'] ?? []));
    $servicePickable = array_values(array_diff($family['default_service_blocks'] ?? [], $family['always_service_blocks'] ?? []));

    $cityStatus    = (array) ($postedCityStatus[$nicheId] ?? []);
    $serviceStatus = (array) ($postedServiceStatus[$nicheId] ?? []);

    $cityOff = $cityDefault = [];
    foreach ($cityPickable as $slug) {
        $val = $cityStatus[$slug] ?? 'optional';
        if ($val === 'off') $cityOff[] = $slug;
        elseif ($val === 'default') $cityDefault[] = $slug;
    }
    $serviceOff = $serviceDefault = [];
    foreach ($servicePickable as $slug) {
        $val = $serviceStatus[$slug] ?? 'optional';
        if ($val === 'off') $serviceOff[] = $slug;
        elseif ($val === 'default') $serviceDefault[] = $slug;
    }

    $niche['blocks_off']                = $cityOff;
    $niche['service_blocks_off']        = $serviceOff;
    $niche['happy_path_city_blocks']    = $cityDefault;
    $niche['happy_path_service_blocks'] = $serviceDefault;

    pluscities_niche_save($nicheId, $niche);
}

pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_niche_block_overrides', '', '');
header('Location: pluscities_blocks.php?msg=success:Niche+block+overrides+saved');
exit;
