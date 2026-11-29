<?php
/**
 * admin/pluscities_research_catalog.php — read-only view of the 6 research
 * topics' search recipes (includes/pluscities_research.php's
 * pluscities_research_catalog(), panel-editable only via hand-editing
 * pluscities_research_catalog.json directly — deliberately no edit form
 * here, since this is rarely-touched, syntax-heavy platform config
 * (`site:*.gov` operators), closer to code than a business setting), plus
 * the one thing with real standalone value: a manual "Run research now"
 * trigger, exercising the exact same pluscities_fact_card_ensure() code path
 * the automatic build-time trigger uses, for on-demand/retry use and to see
 * a real result before trusting the automation at scale.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:The+research+catalog+is+managed+by+the+platform+only');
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

$catalog = pluscities_research_catalog();

$runResult = null;
if (!empty($_SESSION['pc_research_run_result'])) {
    $runResult = $_SESSION['pc_research_run_result'];
    unset($_SESSION['pc_research_run_result']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Research Catalog — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php lpc_admin_open('pluscities_research_catalog', 'Research Catalog'); ?>

    <?php if ($alert): ?>
        <div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div>
    <?php endif; ?>

    <h3 style="margin-top:0;">Run Research Now</h3>
    <p style="color:#6b7280;font-size:.85rem;">
        Normally this runs automatically the first time a page build needs a topic a city doesn't have
        research for yet (see docs/pluscities-niche-to-page-architecture.md). Use this to force it for a
        specific city/topic on demand — to retry one that failed, or just to see a real result before
        trusting the automation at scale. The result lands as a "pending" fact card, same as the
        automatic trigger — it's confirmed the next time a page using it gets approved.
    </p>
    <form method="post" action="pluscities_research_catalog_save.php" class="lpc-row" style="flex-direction:column;align-items:stretch;">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="run_research">
        <div style="display:flex;gap:20px;flex-wrap:wrap;align-items:flex-end;">
            <div class="fg">
                <label style="font-size:.8rem;font-weight:600;display:block;margin-bottom:4px;">City ID</label>
                <input type="text" name="city_id" placeholder="southlake-tx" required style="width:180px;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;">
                <div class="meta">The {city-slug}-{2-letter-state} form, e.g. "southlake-tx".</div>
            </div>
            <div class="fg">
                <label style="font-size:.8rem;font-weight:600;display:block;margin-bottom:4px;">Topic</label>
                <select name="topic" required style="padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;">
                    <?php foreach ($catalog as $topic => $entry): ?>
                        <option value="<?= h($topic) ?>"><?= h($topic) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <button type="submit" class="btn-open">Run Research</button>
            </div>
        </div>
    </form>

    <?php if ($runResult): ?>
        <div class="lpc-row" style="flex-direction:column;align-items:stretch;margin-top:8px;">
            <?php if ($runResult['ok']): ?>
                <strong style="color:#15803d;">Found a card for "<?= h($runResult['city_id']) ?>" / "<?= h($runResult['topic']) ?>":</strong>
                <div style="margin-top:6px;"><strong>Claim:</strong> <?= h($runResult['card']['claim']) ?></div>
                <div><strong>Source:</strong> <a href="<?= h($runResult['card']['source_url']) ?>" target="_blank" rel="noopener"><?= h($runResult['card']['source_url']) ?></a></div>
                <div><strong>Status:</strong> <?= h($runResult['card']['status']) ?></div>
            <?php else: ?>
                <strong style="color:#b91c1c;">No usable source found for "<?= h($runResult['city_id']) ?>" / "<?= h($runResult['topic']) ?>".</strong>
                <div class="meta">Either DataForSEO credentials aren't configured, no candidate source was found, or the candidates found didn't actually support a clear claim about this topic — same graceful-skip behavior a page build would see.</div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <h3 style="margin-top:28px;">Search Recipes (per topic)</h3>
    <p style="color:#6b7280;font-size:.85rem;">
        Read-only here — shared, global config used by every niche that has a research-type driver for
        a given topic. Edit directly in <code>pluscities_research_catalog.json</code> (project root) if
        a recipe genuinely needs tuning; defaults apply for anything not in that file.
    </p>
    <?php foreach ($catalog as $topic => $entry): ?>
        <div class="lpc-row" style="flex-direction:column;align-items:stretch;">
            <strong><?= h($topic) ?></strong>
            <div class="meta"><strong>Query:</strong> <?= h($entry['query_template'] ?? '') ?></div>
            <div class="meta"><strong>Looking for:</strong> <?= h($entry['claim_hint'] ?? '') ?></div>
        </div>
    <?php endforeach; ?>

<?php lpc_admin_close(); ?>
