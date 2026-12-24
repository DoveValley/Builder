<?php
/**
 * admin/pluscities_engagement.php — Setup + Reporting tab for click tracking
 * on the phone/Contact-Us CTAs PlusCities itself renders. Built 2026-12-23 as
 * the first of two planned "Engagement" pieces (click tracking now, Dynamic
 * Number Insertion's call log next) — designed to share this one tab rather
 * than each getting its own page: DNI's setup becomes a second Setup card
 * here, its call log a second Reporting table, same shape.
 *
 * Setup card shows whether this client's live plugin is even new enough to
 * have the tracking script at all (plugin_version vs
 * PLUSCITIES_ENGAGEMENT_MIN_PLUGIN_VERSION) — added after the OG-tag episode
 * the same day showed a client's plugin can silently lag behind what the
 * server can send. The "test" is deliberately not a synthetic server-side
 * ping — go click a real button on a live page, then reload this tab; only
 * that proves the real path (plugin -> browser -> beacon -> endpoint -> db)
 * end to end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/calltrackingmetrics.php';
require_once __DIR__ . '/lpc_admin_layout.php';

const PLUSCITIES_ENGAGEMENT_MIN_PLUGIN_VERSION = '0.3.8'; // 0.3.5 click tracking, 0.3.6 DNI swap, 0.3.7 fixed the beacon's CORS-preflight bug, 0.3.8 swap also matches the plain-digit form of the number

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// Same "exactly one accessible client -> auto-select, otherwise a chooser"
// fallback as the other client-scoped screens.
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
<title>Engagement — <?= h($client['identity']['business_name'] ?? 'PlusCities') ?></title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php
lpc_admin_open('pluscities_clients', 'Engagement');
?>
<style>
.pc-engage-status{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.78rem;font-weight:700;}
.pc-engage-status-ok{background:#dcfce7;color:#166534;}
.pc-engage-status-warn{background:#fef3c7;color:#92400e;}
table.pc-engage-table{width:100%;border-collapse:collapse;font-size:.86rem;}
table.pc-engage-table th,table.pc-engage-table td{text-align:left;padding:8px 10px;border-bottom:1px solid #e5e7eb;}
table.pc-engage-table th{color:var(--pc-muted,#52607a);font-weight:700;font-size:.78rem;text-transform:uppercase;}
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
    pluscities_client_subtabs($clientId, 'engagement');

    $pluginOk = version_compare((string) ($client['plugin_version'] ?? '0.0.0'), PLUSCITIES_ENGAGEMENT_MIN_PLUGIN_VERSION, '>=');
    $lastClick = pluscities_last_click($clientId);
?>

<div class="pc-card">
    <h3 style="margin-top:0;">Setup</h3>
    <form method="post" action="pluscities_engagement_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="hidden" name="form" value="click_tracking">
        <label style="display:flex;align-items:center;gap:8px;font-weight:600;">
            <input type="checkbox" name="engagement_enabled" value="1" <?= !empty($client['engagement_enabled']) ? 'checked' : '' ?>>
            Click Tracking — on
        </label>
        <p style="color:var(--pc-muted,#52607a);font-size:.84rem;margin:8px 0 14px;">
            Tracks clicks on the phone number/call button and the Contact Us button, per page.
            Nothing else is tracked — no pageviews, no sessions.
        </p>
        <button type="submit" class="btn-open">Save</button>
    </form>

    <div style="margin-top:18px;padding-top:14px;border-top:1px solid #e5e7eb;">
        <p style="margin:0 0 8px;">
            Plugin version:
            <?php if ($pluginOk): ?>
                <span class="pc-engage-status pc-engage-status-ok"><?= h($client['plugin_version'] ?? '?') ?> — up to date</span>
            <?php else: ?>
                <span class="pc-engage-status pc-engage-status-warn"><?= h($client['plugin_version'] ?: 'unknown') ?> — needs <?= h(PLUSCITIES_ENGAGEMENT_MIN_PLUGIN_VERSION) ?>+</span>
                <p style="color:var(--pc-muted,#52607a);font-size:.82rem;margin:6px 0 0;">
                    Click tracking and Dynamic Number Insertion can't work until this site's plugin is redeployed/updated — see Business Info's
                    plugin version line for the same check.
                </p>
            <?php endif; ?>
        </p>
        <p style="margin:0;">
            Test: go click the phone or Contact Us button on a real live page, then reload this tab.
            <?php if ($lastClick): ?>
                <br>Last real click received: <strong><?= h($lastClick['event_type']) ?></strong> on
                <code><?= h($lastClick['page_id']) ?></code> —
                <?php
                    $ago = time() - strtotime($lastClick['created_at']);
                    echo $ago < 90 ? h($ago) . 's ago' : h((int) round($ago / 60)) . 'm ago';
                ?>
                <?php if ($lastClick['event_type'] === 'phone_click' && !empty($client['dni_enabled'])):
                    // Same resolution rule admin/pluscities_sync.php uses to decide
                    // what a page should show — reused here, not duplicated, so
                    // this check can never disagree with what actually rendered.
                    $pst = pluscities_db()->prepare('SELECT city_id FROM pages WHERE page_id = ?');
                    $pst->execute([$lastClick['page_id']]);
                    $pageCity = $pst->fetchColumn();
                    $expected = $pageCity ? pluscities_dni_resolve($client, $pageCity) : null;
                    $shown = $lastClick['number_shown'] ?? '';
                ?>
                    <br>Number shown at that click: <code><?= h($shown ?: '(not reported)') ?></code>
                    <?php if ($expected && $shown === $expected): ?>
                        <span class="pc-engage-status pc-engage-status-ok">✓ matches this page's assignment</span>
                    <?php elseif ($expected): ?>
                        <span class="pc-engage-status pc-engage-status-warn">⚠ expected <?= h($expected) ?></span>
                    <?php endif; ?>
                <?php endif; ?>
            <?php else: ?>
                <br>No click received yet.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php
    $dniNumbers    = $client['dni_numbers'] ?? [];
    $targetCities  = $client['target_cities'] ?? [];
    $assignedCities = [];
    foreach ($dniNumbers as $n) foreach (($n['city_ids'] ?? []) as $cid) $assignedCities[$cid] = true;
    $unassigned = [];
    foreach ($targetCities as $tc) {
        if (empty($assignedCities[$tc['city_id']])) $unassigned[] = $tc['city_id'];
    }
    $editNumber = trim((string) ($_GET['edit_number'] ?? ''));
    $editingRow = null;
    foreach ($dniNumbers as $n) {
        if ($editNumber !== '' && $n['number'] === $editNumber) { $editingRow = $n; break; }
    }
?>
<div class="pc-card">
    <h3 style="margin-top:0;">Dynamic Number Insertion — Setup</h3>
    <form method="post" action="pluscities_engagement_save.php">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
        <input type="hidden" name="form" value="dni_toggle">
        <label style="display:flex;align-items:center;gap:8px;font-weight:600;">
            <input type="checkbox" name="dni_enabled" value="1" <?= !empty($client['dni_enabled']) ? 'checked' : '' ?>>
            Dynamic Number Insertion — on
        </label>
        <div class="pc-form-row" style="margin-top:10px;">
            <div class="fg" style="max-width:200px;"><label>Cookie window (days)</label>
                <input type="number" min="1" name="dni_cookie_days" value="<?= h((string) ($client['dni_cookie_days'] ?? 90)) ?>"></div>
            <div class="fg" style="max-width:200px;"><label>CTM sub-account ID</label>
                <input type="text" name="ctm_account_id" placeholder="151459" value="<?= h($client['ctm_account_id'] ?? '') ?>"></div>
        </div>
        <p style="color:var(--pc-muted,#52607a);font-size:.84rem;margin:8px 0 14px;">
            A visitor who lands on a city's page sees that city's assigned number; it follows them to the rest of the
            site (home, contact, etc.) for this many days. Cities with no number assigned always show the static
            default number. The CTM sub-account ID is whichever account these tracking numbers were actually
            purchased under — needed for the Reporting section below to pull call data.
        </p>
        <button type="submit" class="btn-open">Save</button>
    </form>

    <?php if ($dniNumbers): ?>
    <table class="pc-engage-table" style="margin-top:16px;">
        <tr><th>Number</th><th>Cities covered</th><th></th></tr>
        <?php foreach ($dniNumbers as $n):
            $cityLabels = array_map('pluscities_city_label', $n['city_ids'] ?? []);
        ?>
            <tr>
                <td><?= h($n['number']) ?></td>
                <td><?= h(implode(', ', $cityLabels)) ?></td>
                <td>
                    <a href="?client_id=<?= h($clientId) ?>&edit_number=<?= urlencode($n['number']) ?>#dni-form">Edit</a>
                    &nbsp;
                    <form method="post" action="pluscities_engagement_save.php" style="display:inline;" onsubmit="return confirm('Remove this tracking number?');">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
                        <input type="hidden" name="form" value="dni_remove">
                        <input type="hidden" name="remove_number" value="<?= h($n['number']) ?>">
                        <button type="submit" style="border:none;background:none;color:#b91c1c;cursor:pointer;padding:0;font-size:.84rem;">Remove</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

    <?php if ($unassigned): ?>
        <p style="color:var(--pc-muted,#52607a);font-size:.84rem;margin:12px 0 0;">
            Still showing the static default number:
            <?= h(implode(', ', array_map('pluscities_city_label', $unassigned))) ?>
        </p>
    <?php endif; ?>

    <div id="dni-form" style="margin-top:18px;padding-top:14px;border-top:1px solid #e5e7eb;">
        <h4 style="margin:0 0 8px;"><?= $editingRow ? 'Update tracking number' : 'Add a tracking number' ?></h4>
        <form method="post" action="pluscities_dni_numbers_save.php">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="client_id" value="<?= h($clientId) ?>">
            <?php if ($editingRow): ?><input type="hidden" name="original_number" value="<?= h($editingRow['number']) ?>"><?php endif; ?>
            <div class="pc-form-row">
                <div class="fg" style="max-width:260px;"><label>Phone number</label>
                    <input type="text" name="number" placeholder="(818) 555-1234" value="<?= h($editingRow['number'] ?? '') ?>"></div>
            </div>
            <label style="font-weight:600;display:block;margin:10px 0 6px;">Cities covered</label>
            <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:4px 14px;max-width:720px;">
                <?php foreach ($targetCities as $tc):
                    $cid = $tc['city_id'];
                    $checked = $editingRow ? in_array($cid, $editingRow['city_ids'] ?? [], true) : false;
                ?>
                    <label style="font-weight:400;font-size:.86rem;display:flex;align-items:center;gap:6px;">
                        <input type="checkbox" name="city_ids[]" value="<?= h($cid) ?>" <?= $checked ? 'checked' : '' ?>>
                        <?= h(pluscities_city_label($cid)) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <p style="color:var(--pc-muted,#52607a);font-size:.8rem;margin:8px 0;">
                A city already assigned to another number moves here instead if you check it — a city only ever
                belongs to one number at a time.
            </p>
            <button type="submit" class="btn-open"><?= $editingRow ? 'Update' : 'Add Number' ?></button>
            <?php if ($editingRow): ?><a href="?client_id=<?= h($clientId) ?>" style="margin-left:10px;">Cancel</a><?php endif; ?>
        </form>
    </div>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Reporting</h3>
    <?php
        $counts = pluscities_click_counts($clientId);
        $niche  = $client['niche_id'] ? pluscities_niche_resolved($client['niche_id']) : null;
    ?>
    <?php if (!$counts): ?>
        <p style="color:var(--pc-muted,#52607a);">No clicks recorded yet.</p>
    <?php else: ?>
        <table class="pc-engage-table">
            <tr><th>Page</th><th>Phone clicks</th><th>Contact Us clicks</th></tr>
            <?php foreach ($counts as $pageId => $row):
                $label = trim(
                    pluscities_service_label($niche, $row['service_key'] ?? null) . ' — ' .
                    ($row['city_id'] ? pluscities_city_label($row['city_id']) : ''),
                    ' —'
                );
            ?>
                <tr>
                    <td><?= h($label !== '' ? $label : $pageId) ?></td>
                    <td><?= (int) $row['phone_click'] ?></td>
                    <td><?= (int) $row['contact_click'] ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <h4 style="margin:22px 0 8px;">Calls (last 30 days)</h4>
    <?php
        $ctmAccountId  = trim((string) ($client['ctm_account_id'] ?? ''));
        $bareNumbers   = array_values(array_filter(array_map(
            fn($n) => preg_replace('/[^0-9]/', '', $n['number'] ?? ''),
            $client['dni_numbers'] ?? []
        )));
        // CTM's own tracking_number_bare drops a leading country-code 1 —
        // an 11-digit admin-entered number needs the same trim to ever match.
        $bareNumbers = array_map(fn($n) => (strlen($n) === 11 && $n[0] === '1') ? substr($n, 1) : $n, $bareNumbers);
    ?>
    <?php if ($ctmAccountId === '' || !$bareNumbers): ?>
        <p style="color:var(--pc-muted,#52607a);">
            Set a CTM sub-account ID above and at least one tracking number in the table to see call data here.
        </p>
    <?php else:
        $callsResult = ctm_calls_for_numbers($ctmAccountId, $bareNumbers, date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));
    ?>
        <?php if (!$callsResult['ok']): ?>
            <p style="color:#b91c1c;">Couldn't reach CTM: <?= h($callsResult['error']) ?></p>
        <?php elseif (!$callsResult['calls']): ?>
            <p style="color:var(--pc-muted,#52607a);">No calls to these numbers in the last 30 days.</p>
        <?php else: ?>
            <table class="pc-engage-table">
                <tr><th>When</th><th>Duration</th><th>Number</th><th>Caller</th><th>Status</th><th>Recording</th></tr>
                <?php foreach ($callsResult['calls'] as $call): ?>
                    <tr>
                        <td><?= h($call['called_at']) ?></td>
                        <td><?= (int) $call['duration'] ?>s</td>
                        <td><?= h($call['tracking_number_format']) ?></td>
                        <td><?= h($call['caller_number_format']) ?></td>
                        <td><?= h($call['status']) ?></td>
                        <td><?php if ($call['audio_url']): ?><a href="<?= h($call['audio_url']) ?>" target="_blank">Play</a><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php lpc_admin_close(); ?>
