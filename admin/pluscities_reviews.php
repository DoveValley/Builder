<?php
/**
 * admin/pluscities_reviews.php — the Reviews tab (added 2026-12-22,
 * replacing the old pipe-delimited textarea on Business Info). Real reviews
 * this client has actually received, per city — never written by the AI,
 * read LIVE by the reviews_from_city block and the page's AggregateRating
 * schema straight off $client['reviews_by_city'] (includes/pluscities_
 * writer.php / includes/pluscities_schema.php) — there's no stored snapshot
 * for an edit here to ever go stale against.
 *
 * On/off switch at the top controls $client['blocks_off'] (the per-client
 * block denylist, same shape as the niche-level one) — a structural change,
 * so it pushes through the existing Backfill mechanism, same as every other
 * block add/remove this platform already does.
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
<title>Reviews — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Reviews');
?>
<style>
.pc-reviews-table{width:100%;border-collapse:collapse;font-size:.84rem;margin-top:10px;}
.pc-reviews-table th,.pc-reviews-table td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--pc-line,#e2e8f2);vertical-align:top;}
.pc-reviews-table th{font-size:.72rem;text-transform:uppercase;letter-spacing:.03em;color:#52607a;}
.pc-review-source-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.72rem;font-weight:600;background:#f1f5f9;color:#334155;}
.pc-add-review-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin:10px 0 18px;}
.pc-add-review-row .fg{min-width:140px;}
.pc-add-review-row .fg.grow{flex:1;min-width:220px;}
.pc-add-review-row label{font-size:.76rem;font-weight:600;color:#374151;display:block;margin-bottom:3px;}
.pc-add-review-row input,.pc-add-review-row select{width:100%;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:.84rem;}
.pc-toggle-card{display:flex;align-items:center;justify-content:space-between;gap:16px;}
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
    pluscities_client_subtabs($clientId, 'reviews');
    $cities = $client['target_cities'] ?? [];
    $reviewsByCity = $client['reviews_by_city'] ?? [];
    $enabled = !in_array('reviews_from_city', $client['blocks_off'] ?? [], true);
    $totalReviews = array_sum(array_map('count', $reviewsByCity));
    $editId = trim((string) ($_GET['edit'] ?? ''));
?>

<div class="pc-card pc-toggle-card">
    <div>
        <h3 style="margin:0 0 4px;">Reviews Block</h3>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);margin:0;">
            <?= $enabled ? 'On — the reviews_from_city block shows on this client\'s pages.' : 'Off — no reviews block on any page for this client.' ?>
            <?= $totalReviews ?> review(s) on file across <?= count($cities) ?> cit<?= count($cities) === 1 ? 'y' : 'ies' ?>.
        </p>
    </div>
    <form method="post" action="pluscities_reviews_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="hidden" name="action" value="toggle">
        <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
        <button type="submit" class="btn-open"><?= $enabled ? 'Turn Off' : 'Turn On' ?></button>
    </form>
</div>

<?php if ($enabled): ?>

<div class="pc-card">
    <h3 style="margin-top:0;">Add a Review</h3>
    <form method="post" action="pluscities_reviews_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="hidden" name="action" value="add_review">
        <div class="pc-add-review-row">
            <div class="fg">
                <label>City</label>
                <select name="city_id" required>
                    <?php foreach ($cities as $tc): ?>
                        <option value="<?= h($tc['city_id']) ?>"><?= h($tc['city_id']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg grow">
                <label>Review text</label>
                <input type="text" name="text" placeholder="Fast, professional service." required>
            </div>
            <div class="fg">
                <label>Author</label>
                <input type="text" name="author" placeholder="Jane D.">
            </div>
            <div class="fg">
                <label>Rating</label>
                <select name="rating">
                    <?php for ($i = 5; $i >= 1; $i--): ?><option value="<?= $i ?>"<?= $i === 5 ? ' selected' : '' ?>><?= $i ?>/5</option><?php endfor; ?>
                </select>
            </div>
            <div class="fg">
                <label>Source</label>
                <select name="source">
                    <option value="google">Google</option>
                    <option value="facebook">Facebook</option>
                    <option value="other" selected>Other / Direct</option>
                </select>
            </div>
            <div class="fg"><button type="submit" class="btn-open">Add</button></div>
        </div>
    </form>

    <div style="display:flex;gap:10px;flex-wrap:wrap;margin:4px 0 14px;">
        <a class="btn-sm-outline" href="pluscities_reviews_export.php?client_id=<?= h($clientId) ?>">Download CSV</a>
        <form method="post" action="pluscities_reviews_save.php" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <input type="hidden" name="action" value="import_csv">
            <input type="file" name="csv_file" accept=".csv" required>
            <button type="submit" class="btn-sm-outline">Upload CSV</button>
        </form>
    </div>

    <?php if (empty($cities)): ?>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);">No target cities yet — add one from the
            <a href="pluscities_page_add.php?client_id=<?= h($clientId) ?>">+ Add Page</a> tab first.</p>
    <?php elseif ($totalReviews === 0): ?>
        <p style="font-size:.84rem;color:var(--pc-muted,#52607a);">No reviews on file yet — add one above, or upload a CSV.</p>
    <?php else: ?>
        <?php if ($editId !== ''): ?>
            <!-- Standards note: a <form> can't legally wrap <tr>/<td> as a direct
                 child of a table — browsers silently break that association.
                 This one empty form lives OUTSIDE the table; every input in the
                 editing row below points back to it via the form="..." attribute,
                 the standard way to associate table-cell inputs with a form. -->
            <form id="pc-edit-review-form" method="post" action="pluscities_reviews_save.php"></form>
        <?php endif; ?>
        <table class="pc-reviews-table">
            <thead><tr><th>City</th><th>Review</th><th>Author</th><th>Rating</th><th>Source</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($cities as $tc): $cid = $tc['city_id']; foreach (($reviewsByCity[$cid] ?? []) as $rev):
                $isEditing = $editId !== '' && ($rev['id'] ?? '') === $editId;
            ?>
                <?php if ($isEditing): ?>
                <tr class="pc-review-row-editing">
                    <input type="hidden" form="pc-edit-review-form" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" form="pc-edit-review-form" name="client_id" value="<?= h($clientId) ?>">
                    <input type="hidden" form="pc-edit-review-form" name="action" value="edit_review">
                    <input type="hidden" form="pc-edit-review-form" name="city_id" value="<?= h($cid) ?>">
                    <input type="hidden" form="pc-edit-review-form" name="review_id" value="<?= h($rev['id'] ?? '') ?>">
                    <td><?= h($cid) ?></td>
                    <td><input type="text" form="pc-edit-review-form" name="text" value="<?= h($rev['text'] ?? '') ?>" required></td>
                    <td><input type="text" form="pc-edit-review-form" name="author" value="<?= h($rev['author'] ?? '') ?>"></td>
                    <td>
                        <select form="pc-edit-review-form" name="rating">
                            <?php for ($i = 5; $i >= 1; $i--): ?><option value="<?= $i ?>"<?= $i === (int) ($rev['rating'] ?? 5) ? ' selected' : '' ?>><?= $i ?>/5</option><?php endfor; ?>
                        </select>
                    </td>
                    <td>
                        <select form="pc-edit-review-form" name="source">
                            <?php foreach (['google' => 'Google', 'facebook' => 'Facebook', 'other' => 'Other / Direct'] as $val => $lbl): ?>
                                <option value="<?= $val ?>"<?= ($rev['source'] ?? 'other') === $val ? ' selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td style="white-space:nowrap;">
                        <button type="submit" form="pc-edit-review-form" class="btn-open">Save</button>
                        <a class="btn-sm-outline" href="pluscities_reviews.php?client_id=<?= h($clientId) ?>">Cancel</a>
                    </td>
                </tr>
                <?php else: ?>
                <tr>
                    <td><?= h($cid) ?></td>
                    <td><?= h($rev['text'] ?? '') ?></td>
                    <td><?= h($rev['author'] ?? '') ?></td>
                    <td><?= (int) ($rev['rating'] ?? 0) ?>/5</td>
                    <td><span class="pc-review-source-pill"><?= h(ucfirst($rev['source'] ?? 'other')) ?></span></td>
                    <td style="white-space:nowrap;">
                        <a class="btn-sm-outline" href="pluscities_reviews.php?client_id=<?= h($clientId) ?>&edit=<?= h($rev['id'] ?? '') ?>">Edit</a>
                        <form method="post" action="pluscities_reviews_save.php" style="display:inline;" onsubmit="return confirm('Delete this review?');">
                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
                            <input type="hidden" name="action" value="delete_review">
                            <input type="hidden" name="city_id" value="<?= h($cid) ?>">
                            <input type="hidden" name="review_id" value="<?= h($rev['id'] ?? '') ?>">
                            <button type="submit" class="btn-sm-outline">Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endif; ?>
            <?php endforeach; endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php endif; ?>
<?php endif; ?>
<?php lpc_admin_close(); ?>
