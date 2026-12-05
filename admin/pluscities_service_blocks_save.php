<?php
/**
 * admin/pluscities_service_blocks_save.php — save handler for the "Service
 * Overrides" section of admin/pluscities_blocks.php (added 2026-12-05, Block
 * Library redesign step 3): one service's own blocks_off/service_blocks_off,
 * narrowing its niche's resolved pool for that service only. Flip-off-only —
 * never promotes a block between Default/Optional, never touches an
 * Always-on block (those aren't posted as checkboxes at all, see the form).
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
    header('Location: pluscities_blocks.php?msg=error:Invalid+request+token'); exit;
}

$nicheId = trim((string) ($_POST['niche_id'] ?? ''));
$serviceKey = trim((string) ($_POST['service_key'] ?? ''));
$back = 'pluscities_blocks.php?ov_niche=' . urlencode($nicheId) . '&ov_service=' . urlencode($serviceKey);

$niche = pluscities_niche_load($nicheId);
if (!$niche) { header('Location: pluscities_blocks.php?msg=error:Niche+not+found'); exit; }
$resolved = pluscities_niche_resolved($nicheId);

// Real pool slugs only, not trusted blindly from posted checkboxes — same
// discipline every other save handler on this page already follows.
$cityOff    = array_values(array_intersect((array) ($_POST['city_off'] ?? []), $resolved['city_blocks'] ?? []));
$serviceOff = array_values(array_intersect((array) ($_POST['service_off'] ?? []), $resolved['service_blocks'] ?? []));

$found = false;
foreach ($niche['services'] as &$svc) {
    if (($svc['slug'] ?? '') === $serviceKey) {
        $svc['blocks_off'] = $cityOff;
        $svc['service_blocks_off'] = $serviceOff;
        $found = true;
        break;
    }
}
unset($svc);

if (!$found) { header('Location: pluscities_blocks.php?msg=error:Service+not+found'); exit; }

pluscities_niche_save($nicheId, $niche);
pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_service_block_overrides', "niche:$nicheId/service:$serviceKey", '');
header('Location: ' . $back . '&msg=success:Service+overrides+saved');
exit;
