<?php
/** admin/sales_niche_research_save.php — save handler for admin/sales_niche_research.php. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/pluscities_niche_research.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: sales_niche_research.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: sales_niche_research.php?msg=error:Invalid+request+token'); exit;
}

$form = (string) ($_POST['form'] ?? '');
$all = pluscities_niche_research_all();

function pluscities_niche_slug(string $label): string
{
    $slug = strtolower(trim($label));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    return trim($slug, '-');
}

if ($form === 'add_niche') {
    $label = trim((string) ($_POST['label'] ?? ''));
    if ($label === '') { header('Location: sales_niche_research.php?msg=error:A+niche+name+is+required'); exit; }
    $key = pluscities_niche_slug($label);
    if ($key === '') { header('Location: sales_niche_research.php?msg=error:Invalid+niche+name'); exit; }
    if (!isset($all[$key])) {
        $all[$key] = ['label' => $label, 'why_buy' => '', 'revenue_6mo' => '', 'background' => '', 'product_fit' => '', 'market_numbers' => '', 'sales_approach' => '', 'competitive_landscape' => '', 'gtm_notes' => ''];
        pluscities_niche_research_save($all);
    }
    header('Location: sales_niche_research.php?niche=' . urlencode($key) . '&msg=success:Added'); exit;
}

if ($form === 'update_niche') {
    $key = trim((string) ($_POST['niche_key'] ?? ''));
    if ($key === '' || !isset($all[$key])) { header('Location: sales_niche_research.php?msg=error:Niche+not+found'); exit; }
    foreach (['why_buy', 'revenue_6mo', 'background', 'product_fit', 'market_numbers', 'sales_approach', 'competitive_landscape', 'gtm_notes'] as $field) {
        $all[$key][$field] = trim((string) ($_POST[$field] ?? ''));
    }
    pluscities_niche_research_save($all);
    header('Location: sales_niche_research.php?niche=' . urlencode($key) . '&msg=success:Saved'); exit;
}

if ($form === 'remove_niche') {
    $key = trim((string) ($_POST['niche_key'] ?? ''));
    unset($all[$key]);
    pluscities_niche_research_save($all);
    header('Location: sales_niche_research.php?msg=success:Removed'); exit;
}

if ($form === 'ranking_update') {
    // Save whatever text is currently in every row first — regardless of
    // which button was clicked — so a move/remove click never silently
    // discards an in-progress edit to a DIFFERENT row on the same page.
    $posted = (array) ($_POST['rows'] ?? []);
    ksort($posted, SORT_NUMERIC);
    $rows = [];
    foreach ($posted as $r) {
        $rows[] = [
            'niche'         => trim((string) ($r['niche'] ?? '')),
            'rank'          => trim((string) ($r['rank'] ?? '')),
            'receptiveness' => trim((string) ($r['receptiveness'] ?? '')),
            'revenue'       => trim((string) ($r['revenue'] ?? '')),
            'rationale'     => trim((string) ($r['rationale'] ?? '')),
        ];
    }

    $action = (string) ($_POST['action'] ?? 'save');
    [$verb, $idxStr] = array_pad(explode(':', $action, 2), 2, '');
    $idx = (int) $idxStr;

    if ($verb === 'move_up' && $idx > 0 && $idx < count($rows)) {
        [$rows[$idx - 1], $rows[$idx]] = [$rows[$idx], $rows[$idx - 1]];
    } elseif ($verb === 'move_down' && $idx >= 0 && $idx < count($rows) - 1) {
        [$rows[$idx + 1], $rows[$idx]] = [$rows[$idx], $rows[$idx + 1]];
    } elseif ($verb === 'remove' && isset($rows[$idx])) {
        array_splice($rows, $idx, 1);
    } elseif ($action === 'add_row') {
        $rows[] = ['niche' => '', 'rank' => '', 'rationale' => ''];
    }
    // $action === 'save' needs no extra step beyond the text save above.

    pluscities_niche_ranking_save($rows);
    header('Location: sales_niche_research.php?msg=success:Saved'); exit;
}

header('Location: sales_niche_research.php?msg=error:Unknown+form'); exit;
