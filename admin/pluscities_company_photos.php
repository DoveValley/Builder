<?php
/**
 * admin/pluscities_company_photos.php — the Company Photos tab (added
 * 2026-12-22, same day and same shape as the Reviews tab). Real photos of
 * the client's own trucks/team/job sites, tagged to a specific SERVICE (not
 * city, unlike reviews — the same real equipment/people do the same real
 * work regardless of which city's page it's on). Read LIVE by the
 * service_gallery block straight off $client['company_photos_by_service']
 * (includes/pluscities_writer.php) — never a stored snapshot, never AI.
 *
 * Laid out as a per-SERVICE matrix (Scott, 2026-12-22: "a list of all the
 * service pages... yes there's images for this, no there's not"), not a
 * flat table of photos — a flat list hides the thing that actually matters
 * here, which services still have NO coverage. One row per service: a
 * clear has/doesn't-have status, thumbnails of whatever's already there,
 * and an upload control built into that same row (no separate "pick a
 * service" dropdown needed, since the row already identifies it).
 *
 * On/off switch controls $client['blocks_off'] — the same per-client block
 * denylist the Reviews tab's toggle already uses (built modular on purpose,
 * reused here rather than a second bespoke toggle).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$allClients = pluscities_client_ids_for_current_actor();
$clients = [];
foreach ($allClients as $cid => $c) {
    if (pluscities_actor_can_access_client($cid)) $clients[$cid] = $c;
}
$clientId = $_GET['client_id'] ?? (count($clients) === 1 ? array_key_first($clients) : '');
$client   = ($clientId && isset($clients[$clientId])) ? $clients[$clientId] : null;

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error', 'warning'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Company Photos — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Company Photos');
?>
<style>
.pc-toggle-card{display:flex;align-items:center;justify-content:space-between;gap:16px;}
.pc-gallery-matrix{display:flex;flex-direction:column;gap:2px;margin-top:10px;}
.pc-gallery-row{border:1px solid var(--pc-line,#e2e8f2);border-radius:10px;padding:14px 16px;margin-bottom:10px;}
.pc-gallery-row-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;}
.pc-gallery-service-name{font-weight:700;font-size:.92rem;flex:1;min-width:160px;}
.pc-gallery-status{font-size:.76rem;font-weight:600;padding:3px 10px;border-radius:999px;white-space:nowrap;}
.pc-gallery-status.has{background:#dcfce7;color:#166534;}
.pc-gallery-status.none{background:#fef2f2;color:#991b1b;}
.pc-gallery-thumbs{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px;}
.pc-gallery-thumb-wrap{position:relative;width:96px;}
.pc-gallery-thumb{width:96px;height:72px;object-fit:cover;border-radius:6px;display:block;border:1px solid var(--pc-line,#e2e8f2);}
.pc-gallery-thumb-caption{width:96px;font-size:.5rem;}
.pc-gallery-upload-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
.pc-gallery-upload-row input[type=text]{flex:1;min-width:160px;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;}
.pc-gallery-upload-row input[type=file]{font-size:.8rem;}
</style>

<?php if ($alert): ?><div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div><?php endif; ?>

<?php if (!$client): ?>
    <?php if (!$clients): ?>
        <div class="lpc-empty"><h2>No clients yet</h2></div>
    <?php elseif ($clientId !== ''): ?>
        <div class="lpc-empty"><h2>Client not found</h2><p>No client with id <code><?= h($clientId) ?></code> (or you don't have access to it).</p></div>
    <?php else: ?>
        <div class="pc-card">
            <h3 style="margin-top:0;">Choose a client</h3>
            <?php foreach ($clients as $cid => $c): ?>
                <a class="pc-client-pick" href="?client_id=<?= h($cid) ?>"><?= h($c['identity']['business_name'] ?? $cid) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php else:
    pluscities_client_subtabs($clientId, 'company_photos');
    $niche = pluscities_niche_resolved($client['niche_id'] ?? '');
    $services = $niche['services'] ?? [];
    $photosByService = $client['company_photos_by_service'] ?? [];
    $enabled = !in_array('service_gallery', $client['blocks_off'] ?? [], true);
    $totalPhotos = array_sum(array_map('count', $photosByService));
    $coveredCount = 0;
    foreach ($services as $svc) if (!empty($photosByService[$svc['slug']])) $coveredCount++;
?>

<div class="pc-card pc-toggle-card">
    <div>
        <h3 style="margin:0 0 4px;">Photo Gallery Block</h3>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin:0;">
            <?= $enabled ? 'On — the service_gallery block shows on this client\'s service pages.' : 'Off — no gallery block on any page for this client.' ?>
            <?= $coveredCount ?> of <?= count($services) ?> service(s) have at least one real photo (<?= $totalPhotos ?> total).
        </p>
    </div>
    <form method="post" action="pluscities_company_photos_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="hidden" name="action" value="toggle">
        <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
        <button type="submit" class="btn-open"><?= $enabled ? 'Turn Off' : 'Turn On' ?></button>
    </form>
</div>

<?php if ($enabled): ?>
<div class="pc-card">
    <h3 style="margin-top:0;">Services</h3>
    <?php if (empty($services)): ?>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);">This niche has no services configured yet.</p>
    <?php else: ?>
    <div class="pc-gallery-matrix">
        <?php foreach ($services as $svc): $svcKey = $svc['slug']; $photos = $photosByService[$svcKey] ?? []; ?>
        <div class="pc-gallery-row">
            <div class="pc-gallery-row-head">
                <span class="pc-gallery-service-name"><?= h($svc['label'] ?: $svcKey) ?></span>
                <?php if ($photos): ?>
                    <span class="pc-gallery-status has">&#10003; <?= count($photos) ?> photo<?= count($photos) === 1 ? '' : 's' ?></span>
                <?php else: ?>
                    <span class="pc-gallery-status none">No photos yet</span>
                <?php endif; ?>
            </div>

            <?php if ($photos): ?>
            <div class="pc-gallery-thumbs">
                <?php foreach ($photos as $photo): ?>
                    <div class="pc-gallery-thumb-wrap">
                        <img class="pc-gallery-thumb" src="<?= h($photo['url'] ?? '') ?>" alt="">
                        <div class="pc-gallery-thumb-caption"><?= h($photo['caption'] ?? '') ?></div>
                        <form method="post" action="pluscities_company_photos_save.php" onsubmit="return confirm('Delete this photo?');">
                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
                            <input type="hidden" name="action" value="delete_photo">
                            <input type="hidden" name="service_key" value="<?= h($svcKey) ?>">
                            <input type="hidden" name="photo_id" value="<?= h($photo['id'] ?? '') ?>">
                            <button type="submit" class="btn-sm-outline" style="width:100%;margin-top:3px;">Delete</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <form method="post" action="pluscities_company_photos_save.php" enctype="multipart/form-data" class="pc-gallery-upload-row">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
                <input type="hidden" name="action" value="upload_photo">
                <input type="hidden" name="service_key" value="<?= h($svcKey) ?>">
                <input type="file" name="photo_file" accept="image/*" required>
                <input type="text" name="caption" placeholder="Caption (optional)">
                <button type="submit" class="btn-sm-outline">Add Photo</button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<?php lpc_admin_close(); ?>
