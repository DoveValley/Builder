<?php
/**
 * admin/sales.php — the Sales prospecting tool. One page, three stacked
 * sections: a New Search form, an active-run progress banner, and the saved
 * leads table. See includes/sales_prospecting.php for the module this page
 * is a thin view over, and /root/.claude/plans/adaptive-shimmying-lark.md
 * for the full design.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

if (!empty($_GET['refresh_categories'])) {
    sales_categories_refresh();
    header('Location: sales.php');
    exit;
}

// A filter as broad as "Foundation repair" + the default WordPress=yes view
// matches 10,000+ leads — rendering that as one HTML table was 44MB/request
// and effectively hung the page. Paginated here only; CSV export and the CLI
// batch jobs call sales_list_prospects() directly and still get the whole set.
const SALES_LIST_PAGE_SIZE = 200;

$categories = sales_categories_cached();
$keywordGroups = sales_keyword_groups_list();
$states = sales_us_states();
$activeRunId = sales_active_run_id(); // a search started in another tab/session, or before a refresh, is still live — resume showing it

$filters = [
    'niche'         => trim((string) ($_GET['niche'] ?? '')),
    'state'         => trim((string) ($_GET['state'] ?? '')),
    // Multi-select — one or more statuses at once. (array) handles both the
    // normal status[]=a&status[]=b submission and an old bookmarked ?status=x
    // single-value URL the same way.
    'status'        => array_values(array_filter(array_map(fn($v) => trim((string) $v), (array) ($_GET['status'] ?? [])), fn($v) => $v !== '')),
    // Defaults to 'yes' on first load (no is_wordpress param at all) — only a
    // WordPress lead can get the pluscities-delivery plugin, so that's the
    // useful default view. Explicitly picking "WordPress: any" still works,
    // since that submits is_wordpress='' which IS present in $_GET (just empty),
    // not missing — the ?? only falls back to 'yes' when the key is absent.
    'is_wordpress'  => array_key_exists('is_wordpress', $_GET) ? trim((string) $_GET['is_wordpress']) : 'yes',
    'min_dr'        => trim((string) ($_GET['min_dr'] ?? '')),
    'min_reviews'   => trim((string) ($_GET['min_reviews'] ?? '')),
    'keyword_match' => trim((string) ($_GET['keyword_match'] ?? '')),
    'domain'        => trim((string) ($_GET['domain'] ?? '')),
    'has_facebook'  => trim((string) ($_GET['has_facebook'] ?? '')),
    'has_bbb'       => trim((string) ($_GET['has_bbb'] ?? '')),
    'has_rank'      => trim((string) ($_GET['has_rank'] ?? '')),
    'clone_flag'    => trim((string) ($_GET['clone_flag'] ?? '')),
    'service_relevance' => trim((string) ($_GET['service_relevance'] ?? '')),
    'service_focus' => trim((string) ($_GET['service_focus'] ?? '')),
    'google_ads_flag' => trim((string) ($_GET['google_ads_flag'] ?? '')),
    'sort'          => trim((string) ($_GET['sort'] ?? 'found_at')),
    'dir'           => trim((string) ($_GET['dir'] ?? 'desc')),
];
$cleanFilters = array_filter($filters, fn($v) => $v !== '');
$totalRows  = sales_count_prospects($cleanFilters);
$totalPages = max(1, (int) ceil($totalRows / SALES_LIST_PAGE_SIZE));
$page       = max(1, min($totalPages, (int) ($_GET['page'] ?? 1)));
$rows = sales_list_prospects($cleanFilters + ['limit' => SALES_LIST_PAGE_SIZE, 'offset' => ($page - 1) * SALES_LIST_PAGE_SIZE]);

$knownNiches = sales_db()->query('SELECT DISTINCT niche FROM sales_prospects ORDER BY niche')->fetchAll(PDO::FETCH_COLUMN);
require_once __DIR__ . '/../includes/sales_crm_demo.php';
require_once __DIR__ . '/../includes/sales_crm_batch.php';
$nicheServicesMap = [];
foreach ($knownNiches as $n) $nicheServicesMap[$n] = sales_crm_niche_services($n);
$knownStates = sales_db()->query('SELECT DISTINCT state FROM sales_prospects ORDER BY state')->fetchAll(PDO::FETCH_COLUMN);

// Single source of truth, shared with sales_save.php and sales_lead.php —
// see includes/sales_crm.php's docblock for why this used to be three
// independently hand-kept copies.
$statusLabels = sales_crm_status_labels();

$jumpLeadId = isset($_GET['jump']) ? sales_crm_parse_reference((string) $_GET['jump']) : null;
if ($jumpLeadId !== null) {
    header('Location: sales_lead.php?id=' . $jumpLeadId);
    exit;
}

function sales_sort_link(string $col, string $label, array $filters): string
{
    $dir = ($filters['sort'] === $col && $filters['dir'] === 'desc') ? 'asc' : 'desc';
    $q = $filters;
    $q['sort'] = $col; $q['dir'] = $dir;
    $arrow = $filters['sort'] === $col ? ($filters['dir'] === 'desc' ? ' &darr;' : ' &uarr;') : '';
    return '<a href="sales.php?' . h(http_build_query(array_filter($q, fn($v) => $v !== ''))) . '">' . h($label) . $arrow . '</a>';
}

/** Same filter querystring as sales_sort_link(), with an explicit page number instead of sort/dir. */
function sales_page_link(int $targetPage, string $label, array $filters, bool $disabled): string
{
    if ($disabled) return '<span class="btn-sm-outline" style="opacity:.4;pointer-events:none;">' . h($label) . '</span>';
    $q = $filters; $q['page'] = $targetPage;
    return '<a class="btn-sm-outline" href="sales.php?' . h(http_build_query(array_filter($q, fn($v) => $v !== ''))) . '">' . h($label) . '</a>';
}

/** A small circular (eye) info button next to a header/label that toggles open a bullet-point explainer popover. */
function sales_info_popover(string $id, array $bullets): string
{
    $items = implode('', array_map(fn($b) => '<li>' . $b . '</li>', $bullets));
    return '<span class="sales-info-wrap">'
        . '<button type="button" class="sales-info-btn" onclick="document.getElementById(\'' . h($id) . '\').classList.toggle(\'open\')" title="What do these do?">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        . '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"/><circle cx="12" cy="12" r="3"/></svg>'
        . '</button>'
        . '<div class="sales-popover" id="' . h($id) . '"><ul>' . $items . '</ul></div>'
        . '</span>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('prospecting'); ?>
<form method="get" action="sales.php" style="display:flex;gap:6px;align-items:center;margin:0 0 12px;">
    <label for="sales-jump-input" style="font-size:.82rem;color:var(--pc-muted,#52607a);">Open lead:</label>
    <input type="text" id="sales-jump-input" name="jump" placeholder="10764 or MT-10764" style="width:150px;">
    <button type="submit" class="btn-sm-outline">Open</button>
</form>
<style>
.sales-suggestions{position:absolute;left:0;right:0;z-index:20;border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;margin-top:4px;max-height:240px;overflow-y:auto;background:#fff;box-shadow:0 4px 14px rgba(0,0,0,.12);}
.sales-suggestions div{padding:7px 10px;font-size:.82rem;cursor:pointer;border-bottom:1px solid #f1f5f9;}
.sales-suggestions div:last-child{border-bottom:none;}
.sales-suggestions div:hover{background:#f4f7fb;}
.sales-suggestion-history{color:var(--pc-muted,#52607a);font-size:.74rem;}
.sales-selected-cities{display:flex;flex-direction:column;gap:6px;margin-top:10px;}
.sales-city-row{display:flex;align-items:center;gap:12px;border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;padding:8px 10px;font-size:.84rem;}
.sales-city-row.overlap{border-color:#f59e0b;background:#fffbeb;}
.sales-city-row .sales-city-name{flex:1;}
.sales-city-row .sales-city-history,.sales-city-row .sales-city-overlap{color:var(--pc-muted,#52607a);font-size:.76rem;}
.sales-city-row .sales-city-overlap{color:#b45309;}
.sales-city-row label{font-size:.76rem;font-weight:400;color:var(--pc-muted,#52607a);display:flex;align-items:center;gap:4px;}
.sales-city-row input[type=number]{width:70px;}
.sales-city-remove{background:none;border:none;color:#991b1b;cursor:pointer;font-weight:700;font-size:1rem;line-height:1;padding:2px 6px;}
.sales-form-row{display:flex;gap:16px;flex-wrap:wrap;margin:10px 0;}
.sales-form-row > div{display:flex;flex-direction:column;gap:4px;}
.sales-form-row label{font-size:.8rem;font-weight:600;color:var(--pc-muted,#52607a);}
#sales-cost-estimate{font-size:.84rem;color:var(--pc-muted,#52607a);margin-top:8px;}
.pc-bulk-bar{height:10px;border-radius:5px;background:#f1f5f9;overflow:hidden;margin:10px 0;}
.pc-bulk-bar-fill{height:100%;background:var(--pc-lime,#c8f55a);transition:width .3s;}
table.sales-table{width:100%;border-collapse:collapse;font-size:.84rem;}
table.sales-table th,table.sales-table td{padding:7px 9px;border-bottom:1px solid #f1f5f9;text-align:left;vertical-align:top;}
table.sales-table th a{color:inherit;text-decoration:none;}
/* Vertical column headers — a growing column count (16 now) ate too much width
   as plain horizontal labels; rotated text takes only as much width as the data
   cells below it need. writing-mode + rotate(180deg) reads bottom-to-top. */
table.sales-table thead th{writing-mode:vertical-rl;transform:rotate(180deg);height:120px;padding:8px 4px;white-space:nowrap;vertical-align:bottom;}
table.sales-table th.sales-check-col,table.sales-table td.sales-check-col{writing-mode:horizontal-tb;transform:none;height:auto;vertical-align:middle;text-align:center;padding:7px 4px;}
.sales-filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;}
.sales-filters-row2{padding-top:10px;border-top:1px dashed var(--pc-line,#e2e8f2);}
.sales-filters-row-label{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:var(--pc-muted,#52607a);align-self:center;margin-right:2px;}
.sales-notes-input{width:160px;font-size:.8rem;}
.sales-pill{font-size:.68rem;font-weight:700;text-transform:uppercase;padding:2px 7px;border-radius:10px;}
.sales-pill-yes{background:#dcfce7;color:#166534;}
.sales-pill-no{background:#fee2e2;color:#991b1b;}
.sales-pill-unknown{background:#f1f5f9;color:#52607a;}
.sales-near-anchor{border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;padding:8px 12px;margin:10px 0;background:#fafbfc;}
.sales-near-anchor .sales-city-row{background:#fff;}
.sales-near-anchor .sales-city-row label.sales-city-pick{display:flex;align-items:center;gap:6px;font-weight:400;}
.sales-bar-label{font-weight:700;font-size:.82rem;color:var(--pc-ink,#1b2433);margin:4px 0 6px;}
.sales-info-wrap{position:relative;display:inline-block;}
.sales-info-btn{display:inline-flex;align-items:center;justify-content:center;width:17px;height:17px;border-radius:50%;
    border:1px solid var(--pc-line,#cbd5e1);background:#fff;color:var(--pc-muted,#52607a);cursor:pointer;padding:0;
    margin-left:6px;vertical-align:middle;}
.sales-info-btn:hover{background:#f1f5f9;color:var(--pc-ink,#1b2433);}
.sales-info-btn svg{width:10px;height:10px;}
.sales-popover{display:none;position:absolute;top:22px;left:0;z-index:50;background:#fff;border:1px solid var(--pc-line,#e2e8f2);
    border-radius:10px;box-shadow:0 8px 24px rgba(11,27,51,.15);padding:10px 14px;min-width:260px;max-width:360px;
    font-size:.78rem;font-weight:400;font-style:normal;text-transform:none;letter-spacing:normal;color:var(--pc-ink,#1b2433);}
.sales-popover.open{display:block;}
.sales-popover ul{margin:0;padding-left:18px;}
.sales-popover li{margin:4px 0;}
.sales-popover li strong{color:var(--pc-ink,#1b2433);}
.sales-actions-bar button:disabled{opacity:.5;cursor:not-allowed;}
#sales-selected-count{font-weight:600;align-self:center;}
</style>

<div class="pc-card">
    <details <?= (empty($_GET['run_id']) && !$activeRunId) ? 'open' : '' ?>>
        <summary style="cursor:pointer;font-weight:700;">New Search</summary>
        <div style="margin:10px 0;padding:10px 14px;background:#f4f7fb;border-radius:8px;font-size:.84rem;color:var(--pc-muted,#52607a);">
            <strong>How this works:</strong> type a business category or niche, add the cities you want
            searched, then hit Start search. Two common cases:
            <ul style="margin:6px 0 0;padding-left:20px;">
                <li><strong>Dense, big-city businesses</strong> (medical spas, digital marketing agencies) —
                    use <em>"Add top N by population"</em>. These businesses cluster in major metros, so the
                    biggest cities in a state are exactly where to look.</li>
                <li><strong>Small-town / rural trades</strong> (septic, foundation repair, water damage) —
                    use <em>"Add every city with population between&hellip;"</em> instead. These businesses
                    concentrate in small towns that don't have city sewer or other big-city infrastructure —
                    "top N by population" can't reach them, since it's capped at 50 cities and always starts
                    from the biggest.</li>
            </ul>
        </div>
        <form id="sales-search-form" style="margin-top:12px;">
            <div class="sales-form-row">
                <div style="flex:1;min-width:260px;">
                    <label for="sales-niche">Business category or keyword group</label>
                    <input type="text" id="sales-niche" name="niche" list="sales-categories" autocomplete="off"
                        placeholder="e.g. roofing_contractor, or a group name like Digital Marketing Agency" required>
                    <datalist id="sales-categories">
                        <?php foreach ($categories as $slug): ?>
                            <option value="<?= h($slug) ?>" label="<?= h(sales_category_label($slug)) ?>">
                        <?php endforeach; ?>
                        <?php foreach ($keywordGroups as $g): ?>
                            <option value="<?= h($g['name']) ?>" label="keyword group, <?= count($g['keywords']) ?> keyword(s)">
                        <?php endforeach; ?>
                    </datalist>
                    <small id="sales-niche-help" style="color:var(--pc-muted,#52607a);">
                        If this matches one of <?= count($categories) ?> real DataForSEO categories, it searches by
                        category (<a href="sales.php?refresh_categories=1">refresh list</a>). Otherwise it's a
                        <strong>keyword group</strong> — a saved name (new or existing) that every keyword search
                        under it rolls up under, same as a category does.
                    </small>
                </div>
                <div id="sales-keyword-wrap" style="flex:1;min-width:220px;display:none;">
                    <label for="sales-keyword">Keyword to search</label>
                    <input type="text" id="sales-keyword" name="keyword" list="sales-keyword-options" autocomplete="off"
                        placeholder="e.g. digital marketing agency">
                    <datalist id="sales-keyword-options"></datalist>
                    <small id="sales-keyword-help" style="color:var(--pc-muted,#52607a);"></small>
                </div>
            </div>
            <label style="font-size:.8rem;font-weight:600;color:var(--pc-muted,#52607a);">Cities to search</label>
            <div class="sales-form-row" style="margin:6px 0;">
                <div>
                    <label for="sales-state-select">State</label>
                    <select id="sales-state-select">
                        <option value="">Any state</option>
                        <?php foreach ($states as $ss => $name): ?>
                            <option value="<?= h($ss) ?>"><?= h($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="sales-quick-add-n">Add top N by population</label>
                    <div style="display:flex;gap:6px;">
                        <input type="number" id="sales-quick-add-n" value="5" min="1" max="50" style="width:70px;">
                        <button type="button" id="sales-quick-add-btn" class="btn-sm-outline">Add</button>
                    </div>
                </div>
                <div style="flex:1;min-width:220px;position:relative;">
                    <label for="sales-city-search">Search for a city</label>
                    <input type="text" id="sales-city-search" autocomplete="off" placeholder="Start typing a city name&hellip;">
                    <div id="sales-city-suggestions" class="sales-suggestions" style="display:none;"></div>
                </div>
            </div>
            <div class="sales-form-row" style="margin:6px 0;">
                <div>
                    <label for="sales-pop-range-min">Add every city with population between&hellip;</label>
                    <div style="display:flex;gap:6px;align-items:center;">
                        <input type="number" id="sales-pop-range-min" value="2000" min="0" step="500" style="width:90px;">
                        <span>and</span>
                        <input type="number" id="sales-pop-range-max" value="25000" min="0" step="500" style="width:90px;">
                        <button type="button" id="sales-pop-range-btn" class="btn-sm-outline">Add</button>
                    </div>
                    <small style="color:var(--pc-muted,#52607a);">
                        For niches where demand concentrates in small towns, not the biggest cities (e.g. septic —
                        "top N by population" can't reach that range, it's capped at 50 and starts from the largest).
                    </small>
                </div>
            </div>

            <details class="sales-near-anchor">
                <summary style="cursor:pointer;font-weight:600;font-size:.82rem;color:var(--pc-muted,#52607a);">
                    Find cities near an anchor &mdash; pick a city, see what's around it, check the ones you want, repeat
                </summary>
                <div class="sales-form-row" style="margin:8px 0;">
                    <div style="flex:1;min-width:220px;position:relative;">
                        <label for="sales-anchor-search">Anchor city</label>
                        <input type="text" id="sales-anchor-search" autocomplete="off" placeholder="Start typing a city name&hellip;">
                        <div id="sales-anchor-suggestions" class="sales-suggestions" style="display:none;"></div>
                    </div>
                    <div><label for="sales-anchor-n">Nearest N cities</label>
                        <input type="number" id="sales-anchor-n" value="10" min="1" max="50" style="width:70px;"></div>
                    <div style="justify-content:flex-end;">
                        <button type="button" id="sales-anchor-find-btn" class="btn-sm-outline" disabled>Find nearby</button>
                    </div>
                </div>
                <p id="sales-anchor-current" style="font-size:.8rem;color:var(--pc-muted,#52607a);"></p>
                <div id="sales-anchor-results" style="display:none;">
                    <div style="display:flex;gap:10px;align-items:center;margin-bottom:6px;">
                        <a href="#" id="sales-anchor-select-all" style="font-size:.78rem;">Select all</a>
                        <a href="#" id="sales-anchor-select-none" style="font-size:.78rem;">Select none</a>
                    </div>
                    <div id="sales-anchor-list" class="sales-selected-cities"></div>
                    <button type="button" id="sales-anchor-add-btn" class="btn-open" style="margin-top:8px;">Add checked cities</button>
                </div>
            </details>

            <div id="sales-selected-cities" class="sales-selected-cities"></div>
            <p id="sales-no-cities" style="color:var(--pc-muted,#52607a);font-size:.82rem;">No cities added yet.</p>
            <input type="hidden" name="cities" id="sales-cities-json" value="[]">
            <div class="sales-form-row">
                <div><label for="sales-businesses-per-city" id="sales-businesses-per-city-label">Businesses per city</label>
                    <input type="number" id="sales-businesses-per-city" name="businesses_per_city" value="20" min="1" max="1000"></div>
                <div>
                    <label for="sales-domain-contains">Domain must contain (optional)</label>
                    <input type="text" id="sales-domain-contains" name="domain_contains" placeholder="e.g. septic" style="width:160px;"
                        title="Skip any result whose domain doesn't contain this text, before it's even checked — saves time and cost on obvious non-matches.">
                </div>
                <div style="justify-content:flex-end;">
                    <label><input type="checkbox" id="sales-domain-rank" name="domain_rank" value="1">
                        Also look up Ahrefs Domain Rating (costs extra)</label>
                </div>
            </div>
            <div id="sales-cost-estimate">Add a city and a business category to see a cost estimate.</div>
            <div style="margin-top:12px;">
                <button type="submit" class="btn-open">Start search</button>
            </div>
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        </form>
    </details>
</div>

<div class="pc-card" id="sales-progress-card" style="display:none;">
    <h3 style="margin-top:0;">Search in progress</h3>
    <p id="sales-progress-state" style="color:var(--pc-muted,#52607a);font-size:.88rem;">Starting&hellip;</p>
    <div class="pc-bulk-bar"><div class="pc-bulk-bar-fill" id="sales-progress-bar-fill" style="width:0%;"></div></div>
    <p id="sales-progress-activity" style="color:var(--pc-ink,#1b2433);font-size:.84rem;font-weight:600;min-height:1.2em;"></p>
    <div class="pc-bulk-bar" id="sales-progress-activity-bar-wrap" style="display:none;">
        <div class="pc-bulk-bar-fill" id="sales-progress-activity-bar-fill" style="width:0%;background:var(--pc-navy-2,#12264A);"></div>
    </div>
    <p id="sales-progress-cost" style="color:var(--pc-muted,#52607a);font-size:.82rem;"></p>
    <p id="sales-progress-eta" style="color:var(--pc-muted,#52607a);font-size:.82rem;"></p>
    <div id="sales-progress-errors" style="display:none;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:8px 12px;margin:8px 0;font-size:.82rem;color:#991b1b;"></div>
    <div id="sales-progress-results" style="font-size:.82rem;"></div>
    <button type="button" id="sales-progress-dismiss" class="btn-sm-outline" style="display:none;margin-top:8px;">Dismiss and refresh</button>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Spend</h3>
    <p style="font-size:.88rem;margin:0;">
        <?php
        $cum = []; foreach (sales_cumulative_cost() as $row) $cum[$row['provider'] . '_' . $row['unit']] = $row;
        $dfsTotal = $cum['dataforseo_usd']['total'] ?? 0;
        $dfsCalls = $cum['dataforseo_usd']['calls'] ?? 0;
        $ahrefsUnits = $cum['ahrefs_units']['total'] ?? 0;
        $ahrefsCalls = $cum['ahrefs_units']['calls'] ?? 0;
        ?>
        All-time, real (not estimated): <strong>$<?= number_format($dfsTotal, 2) ?></strong> on DataForSEO
        (<?= (int) $dfsCalls ?> calls) &middot; <strong><?= number_format($ahrefsUnits) ?> units</strong> on Ahrefs
        (<?= (int) $ahrefsCalls ?> calls) — confirm Ahrefs' $/unit rate on your plan to convert that to dollars.
    </p>
</div>

<div class="pc-card">
    <h3 style="margin-top:0;">Saved leads (<?= number_format($totalRows) ?>)</h3>
    <?php if ($filters['niche'] !== ''): ?>
        <?php
        $coverage = sales_niche_state_coverage($filters['niche']);
        $lastSearch = sales_niche_state_last_search($filters['niche']);
        $coveredAbbrevs = array_keys($coverage);
        sort($coveredAbbrevs);
        $notCovered = array_diff(array_keys($states), $coveredAbbrevs);
        sort($notCovered);
        ?>
        <div style="font-size:.82rem;color:var(--pc-muted,#52607a);margin:0 0 10px;">
            <strong>State coverage for <?= h(sales_category_label($filters['niche'])) ?>:</strong>
            <?php if ($coveredAbbrevs): ?>
                searched <?= count($coveredAbbrevs) ?> of <?= count($states) ?> states.
                <ul style="margin:4px 0;padding-left:20px;">
                    <?php foreach ($coveredAbbrevs as $ss): ?>
                        <?php $c = $coverage[$ss]; $ls = $lastSearch[$ss] ?? null; ?>
                        <li>
                            <strong><?= h($ss) ?></strong> — <?= (int) $c['count'] ?> leads
                            (<?= (int) $c['wp_yes'] ?> WP, <?= (int) $c['wp_no'] ?> non-WP<?php if ($c['wp_unknown']): ?>, <?= (int) $c['wp_unknown'] ?> unknown<?php endif; ?>)
                            <?php if ($ls): ?>
                                <br><span style="font-size:.76rem;">
                                    last search: <?= h(substr($ls['started_at'], 0, 10)) ?> —
                                    <?= (int) $ls['cities_total'] ?> cities,
                                    <?= $ls['domain_contains'] !== '' ? 'domain contains "' . h($ls['domain_contains']) . '"' : 'no domain filter' ?>,
                                    <?= $ls['domain_rank_enabled'] ? 'Ahrefs DR on' : 'Ahrefs DR off' ?>,
                                    $<?= number_format($ls['cost_dataforseo_usd'], 2) ?> spent
                                    <?php if ($ls['run_states_count'] > 1): ?>
                                        (totals for that run, which also covered <?= (int) $ls['run_states_count'] - 1 ?> other state<?= $ls['run_states_count'] > 2 ? 's' : '' ?>)
                                    <?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                not searched anywhere yet.
            <?php endif; ?>
            <?php if ($notCovered): ?>
                Not yet searched: <?= h(implode(', ', $notCovered)) ?>.
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="sales-bar-label">Filters<?= sales_info_popover('sales-pop-filters', [
        'Most fields apply the instant you change them — no separate "Apply" button.',
        '<strong>Primary</strong> narrows to the big, common things (category, state, domain text).',
        '<strong>More</strong> filters on detail/QA data gathered by the action buttons below (WordPress, BBB, clone check, service focus, etc.).',
        '<strong>Export CSV</strong> and page links keep whatever is currently set here.',
        '<strong>Clear filters</strong> resets everything, including the default WordPress: Yes.',
    ]) ?></div>
    <form method="get">
        <div class="sales-filters">
            <span class="sales-filters-row-label">Primary<?= sales_info_popover('sales-pop-primary', [
                '<strong>All categories</strong> — narrow to one saved niche/category.',
                '<strong>All states</strong> — narrow to one US state.',
                '<strong>WordPress</strong> — is the site built on WordPress? Yes / No / Unknown.',
                '<strong>Clone check</strong> — flagged as sharing its site template with another saved lead (rank-and-rent networks).',
                '<strong>Domain contains</strong> — only show leads whose domain name contains this text.',
                '<strong>Min DR</strong> — only show leads with an Ahrefs Domain Rating at or above this.',
                '<strong>Min reviews</strong> — only show leads with at least this many Google reviews.',
                '<strong>Relevance</strong> — does the homepage actually mention this niche at all (Related), or is it a mismatched result (Irrelevant)?',
                '<strong>Focus</strong> — reads as a Specialist in this niche, or a Generalist that also does other trades?',
                '<strong>Google Ads</strong> — is this lead\'s own domain currently running Google Ads, per Google\'s real Ads Transparency data? Checked via the "Check Google Ads" button below the results table.',
            ]) ?></span>
            <select name="niche" onchange="this.form.submit()">
                <option value="">All categories</option>
                <?php foreach ($knownNiches as $n): ?>
                    <option value="<?= h($n) ?>" <?= $filters['niche'] === $n ? 'selected' : '' ?>><?= h(sales_category_label($n)) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="state" onchange="this.form.submit()">
                <option value="">All states</option>
                <?php foreach ($knownStates as $s): ?>
                    <option value="<?= h($s) ?>" <?= $filters['state'] === $s ? 'selected' : '' ?>><?= h($s) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="is_wordpress" onchange="this.form.submit()">
                <option value="">WordPress: any</option>
                <option value="yes" <?= $filters['is_wordpress'] === 'yes' ? 'selected' : '' ?>>Yes</option>
                <option value="no" <?= $filters['is_wordpress'] === 'no' ? 'selected' : '' ?>>No</option>
                <option value="unknown" <?= $filters['is_wordpress'] === 'unknown' ? 'selected' : '' ?>>Unknown</option>
            </select>
            <select name="clone_flag" onchange="this.form.submit()" title="Flagged as sharing its site template with another saved lead?">
                <option value="">Clone check: any</option>
                <option value="not_checked" <?= $filters['clone_flag'] === 'not_checked' ? 'selected' : '' ?>>Not checked</option>
                <option value="clean" <?= $filters['clone_flag'] === 'clean' ? 'selected' : '' ?>>Clean</option>
                <option value="flagged" <?= $filters['clone_flag'] === 'flagged' ? 'selected' : '' ?>>Flagged</option>
            </select>
            <input type="text" name="domain" placeholder="Domain contains, e.g. foundation" style="min-width:200px;"
                value="<?= h($filters['domain']) ?>" onchange="this.form.submit()" title="Only show leads whose domain name contains this text">
            <input type="number" name="min_dr" placeholder="Min DR" step="0.1" min="0" style="width:90px;"
                value="<?= h($filters['min_dr']) ?>" onchange="this.form.submit()" title="Only show leads with an Ahrefs DR of at least this">
            <input type="number" name="min_reviews" placeholder="Min reviews" step="1" min="0" style="width:100px;"
                value="<?= h($filters['min_reviews']) ?>" onchange="this.form.submit()" title="Only show leads with at least this many Google reviews">
            <select name="service_relevance" onchange="this.form.submit()" title="Does the homepage actually mention this niche at all?">
                <option value="">Relevance: any</option>
                <option value="not_checked" <?= $filters['service_relevance'] === 'not_checked' ? 'selected' : '' ?>>Not checked</option>
                <option value="related" <?= $filters['service_relevance'] === 'related' ? 'selected' : '' ?>>Related</option>
                <option value="irrelevant" <?= $filters['service_relevance'] === 'irrelevant' ? 'selected' : '' ?>>Irrelevant</option>
            </select>
            <select name="service_focus" onchange="this.form.submit()" title="Specialist in this niche, or a generalist that also does other trades?">
                <option value="">Focus: any</option>
                <option value="not_checked" <?= $filters['service_focus'] === 'not_checked' ? 'selected' : '' ?>>Not checked / N/A</option>
                <option value="specialist" <?= $filters['service_focus'] === 'specialist' ? 'selected' : '' ?>>Specialist</option>
                <option value="generalist" <?= $filters['service_focus'] === 'generalist' ? 'selected' : '' ?>>Generalist</option>
            </select>
            <select name="google_ads_flag" onchange="this.form.submit()" title="Is this lead's own domain currently running Google Ads?">
                <option value="">Google Ads: any</option>
                <option value="yes" <?= $filters['google_ads_flag'] === 'yes' ? 'selected' : '' ?>>Yes</option>
            </select>
        </div>
        <div class="sales-filters sales-filters-row2">
            <span class="sales-filters-row-label">More<?= sales_info_popover('sales-pop-more', [
                '<strong>Status</strong> — check any number of lead statuses; none checked means any status.',
                '<strong>Keyword check</strong> — passed/failed the homepage phrase verification you ran.',
                '<strong>Facebook</strong> — does it have a Facebook page found?',
                '<strong>BBB</strong> — does it have a BBB profile found?',
                '<strong>Rank</strong> — does it have an Ahrefs domain rank recorded?',
            ]) ?></span>
            <span style="font-size:.82rem;color:var(--pc-muted,#52607a);align-self:center;">Status:</span>
            <?php foreach ($statusLabels as $k => $label): ?>
                <label style="font-weight:400;display:flex;align-items:center;gap:4px;font-size:.82rem;" title="Check any number of statuses — none checked means any status">
                    <input type="checkbox" name="status[]" value="<?= h($k) ?>" onchange="this.form.submit()" <?= in_array($k, $filters['status'], true) ? 'checked' : '' ?>>
                    <?= h($label) ?>
                </label>
            <?php endforeach; ?>
            <select name="keyword_match" onchange="this.form.submit()">
                <option value="">Keyword check: any</option>
                <option value="yes" <?= $filters['keyword_match'] === 'yes' ? 'selected' : '' ?>>Passed</option>
                <option value="no" <?= $filters['keyword_match'] === 'no' ? 'selected' : '' ?>>Failed</option>
            </select>
            <select name="has_facebook" onchange="this.form.submit()" title="Does it have a Facebook page?">
                <option value="">Facebook: any</option>
                <option value="yes" <?= $filters['has_facebook'] === 'yes' ? 'selected' : '' ?>>Has Facebook</option>
                <option value="no" <?= $filters['has_facebook'] === 'no' ? 'selected' : '' ?>>No Facebook</option>
            </select>
            <select name="has_bbb" onchange="this.form.submit()" title="Does it have a BBB profile?">
                <option value="">BBB: any</option>
                <option value="yes" <?= $filters['has_bbb'] === 'yes' ? 'selected' : '' ?>>Has BBB</option>
                <option value="no" <?= $filters['has_bbb'] === 'no' ? 'selected' : '' ?>>No BBB</option>
            </select>
            <select name="has_rank" onchange="this.form.submit()" title="Does it have an Ahrefs domain rank?">
                <option value="">Rank: any</option>
                <option value="yes" <?= $filters['has_rank'] === 'yes' ? 'selected' : '' ?>>Has rank</option>
                <option value="no" <?= $filters['has_rank'] === 'no' ? 'selected' : '' ?>>No rank</option>
            </select>
        </div>
        <input type="hidden" name="sort" value="<?= h($filters['sort']) ?>">
        <input type="hidden" name="dir" value="<?= h($filters['dir']) ?>">
        <div class="sales-filters sales-filters-row2">
            <a class="btn-sm-outline" href="sales_export.php?<?= h(http_build_query(array_filter($filters, fn($v) => $v !== ''))) ?>">Export CSV</a>
            <a class="btn-sm-outline" href="sales.php?is_wordpress=" title="Resets every filter, including the WordPress:Yes default">Clear filters</a>
            <a class="btn-sm-outline" href="sales_add_lead.php">+ Add a lead</a>
            <a class="btn-sm-outline" href="sales_coverage.php">Search Coverage</a>
            <a class="btn-sm-outline" href="sales_jobs.php">Search Jobs</a>
        </div>
    </form>

    <div class="sales-bar-label" style="margin-top:14px;">Actions on selected leads<?= sales_info_popover('sales-pop-actions', [
        '<strong>Look up domain rank</strong> — Ahrefs Domain Rating for each selected lead that doesn\'t have one yet.',
        '<strong>Backfill office cities (WordPress only)</strong> — finds the city a WordPress lead\'s site content is actually anchored to, for leads missing one.',
        '<strong>Find BBB + Facebook</strong> — looks up a BBB profile (rating + link) and Facebook page for leads missing either.',
        '<strong>Check for clones</strong> — flags leads sharing a mass-produced site template with another saved lead (rank-and-rent networks).',
        '<strong>Check service focus</strong> — does the homepage actually mention this niche, and does it read as a specialist or a generalist that also does other trades?',
        '<strong>Check Google Ads</strong> — is the lead\'s own domain currently running Google Ads, per Google\'s real Ads Transparency data? Skips leads checked in the last 30 days; real DataForSEO cost per lead checked.',
        '<strong>Verify homepage contains phrase</strong> — checks each selected lead\'s homepage for the phrase typed into the box.',
        '<strong>Build demos + printouts</strong> — builds a preview demo site and a printout for each selected lead.',
        'All of these run as a background job scoped only to the leads you\'ve checked — either on this page, or, via "Select all N matching leads" once every row on the page is checked, every lead matching the Filters bar across every page.',
    ]) ?></div>
    <div class="sales-filters sales-actions-bar">
        <span id="sales-selected-count">0 selected</span>
        <span id="sales-select-all-match" style="display:none;">
            · <a href="#" id="sales-select-all-match-link">Select all <?= number_format($totalRows) ?> matching leads</a>
        </span>
        <span id="sales-select-all-clear" style="display:none;">
            · <a href="#" id="sales-select-all-clear-link">Clear selection</a>
        </span>
        <button type="button" id="sales-bulk-rank-btn" class="btn-sm-outline" disabled>Look up domain rank</button>
        <button type="button" id="sales-backfill-offices-btn" class="btn-sm-outline" disabled>Backfill office cities (WordPress only)</button>
        <button type="button" id="sales-bulk-social-btn" class="btn-sm-outline" disabled>Find BBB + Facebook</button>
        <button type="button" id="sales-clone-detector-btn" class="btn-sm-outline" disabled>Check for clones</button>
        <button type="button" id="sales-service-focus-btn" class="btn-sm-outline" disabled title="Does the homepage actually mention this niche, and is it a specialist or a generalist?">Check service focus</button>
        <button type="button" id="sales-google-ads-btn" class="btn-sm-outline" disabled title="Is this lead's own domain currently running Google Ads, per Google's real Ads Transparency data?">Check Google Ads</button>
        <input type="text" id="sales-verify-phrase" placeholder="Phrase to check for, e.g. foundation repair" style="min-width:220px;">
        <button type="button" id="sales-verify-keyword-btn" class="btn-sm-outline" disabled>Verify homepage contains phrase</button>
        <button type="button" id="sales-build-demos-btn" class="btn-sm-outline" disabled>Build demos + printouts</button>
    </div>
    <small style="color:var(--pc-muted,#52607a);display:block;margin:4px 0 10px;">
        Check leads in the table below (or use the header checkbox to select all currently shown), then
        click an action — each one only touches the leads you've checked, not the whole filtered list.
    </small>

    <div class="sales-filters" style="align-items:center;">
        <span><?= number_format($totalRows) ?> lead<?= $totalRows === 1 ? '' : 's' ?> match<?= $totalRows > 0 ? ', showing ' . number_format(($page - 1) * SALES_LIST_PAGE_SIZE + 1) . '-' . number_format(min($totalRows, $page * SALES_LIST_PAGE_SIZE)) : '' ?></span>
        <?= sales_page_link($page - 1, '« Prev', $filters, $page <= 1) ?>
        <span>Page <?= $page ?> of <?= $totalPages ?></span>
        <?= sales_page_link($page + 1, 'Next »', $filters, $page >= $totalPages) ?>
    </div>

    <table class="sales-table">
        <thead><tr>
            <th class="sales-check-col"><input type="checkbox" id="sales-select-all" title="Select all shown"></th>
            <th><?= sales_sort_link('business_name', 'Business', $filters) ?></th>
            <th>Niche</th>
            <th>Phone</th>
            <th>Domain</th>
            <th>City / State</th>
            <th><?= sales_sort_link('office_cities', 'Office City', $filters) ?></th>
            <th><?= sales_sort_link('google_rating', 'Rating', $filters) ?></th>
            <th>WordPress</th>
            <th><?= sales_sort_link('sitemap_url_count', 'Sitemap pages', $filters) ?></th>
            <th><?= sales_sort_link('domain_rank', 'Ahrefs DR', $filters) ?></th>
            <th>BBB Rating</th>
            <th><?= sales_sort_link('bbb_accredited', 'BBB Accredited', $filters) ?></th>
            <th>Facebook</th>
            <th>Keyword Check</th>
            <th>Clone Check</th>
            <th>Relevance</th>
            <th>Focus</th>
            <th>Google Ads</th>
            <th>Status</th>
            <th>Notes</th>
            <th></th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?>
            <tr><td colspan="22" style="text-align:center;color:var(--pc-muted,#52607a);">No leads yet — run a search above.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
            <tr data-id="<?= (int) $r['id'] ?>">
                <td class="sales-check-col">
                    <input type="checkbox" class="sales-row-check" data-id="<?= (int) $r['id'] ?>"
                        data-niche="<?= h($r['niche']) ?>"
                        data-domain-rank-missing="<?= $r['domain_rank'] === null ? '1' : '0' ?>"
                        data-is-wordpress="<?= h($r['is_wordpress']) ?>"
                        data-office-missing="<?= ($r['office_cities'] === '' && $r['is_wordpress'] === 'yes') ? '1' : '0' ?>"
                        data-bbb-missing="<?= $r['bbb_url'] === '' ? '1' : '0' ?>"
                        data-facebook-missing="<?= $r['facebook_url'] === '' ? '1' : '0' ?>"
                        data-clone-missing="<?= $r['clone_flag'] === '' ? '1' : '0' ?>"
                        data-focus-missing="<?= $r['service_relevance'] === '' ? '1' : '0' ?>"
                        data-ads-missing="<?= $r['ad_activity_checked_at'] === '' ? '1' : '0' ?>">
                </td>
                <td><a href="sales_lead.php?id=<?= (int) $r['id'] ?>"><?= h($r['business_name']) ?></a></td>
                <td><?= h(sales_category_label($r['niche'])) ?><?php if ($r['niche_keyword'] !== ''): ?>
                    <div style="color:var(--pc-muted,#52607a);font-size:.74rem;">via "<?= h($r['niche_keyword']) ?>"</div>
                <?php endif; ?></td>
                <td><?= h($r['phone']) ?></td>
                <td><a href="<?= h($r['website_url'] ?: ('https://' . $r['domain'])) ?>" target="_blank" rel="noopener"><?= h($r['domain']) ?></a></td>
                <td><?= h($r['city']) ?>, <?= h($r['state']) ?></td>
                <td><?= $r['office_cities'] !== '' ? h($r['office_cities']) : '&mdash;' ?></td>
                <td><?= $r['google_rating'] !== null ? h((string) $r['google_rating']) . ' (' . (int) $r['google_review_count'] . ')' : '&mdash;' ?></td>
                <td><span class="sales-pill sales-pill-<?= h($r['is_wordpress']) ?>"><?= h($r['is_wordpress']) ?></span></td>
                <td><?= $r['sitemap_url_count'] !== null ? (int) $r['sitemap_url_count'] : '&mdash;' ?></td>
                <td><?= $r['domain_rank'] !== null ? h((string) $r['domain_rank']) : '&mdash;' ?></td>
                <td><?php if ($r['bbb_url'] !== ''): ?>
                    <a href="<?= h($r['bbb_url']) ?>" target="_blank" rel="noopener"><?= $r['bbb_rating'] !== '' ? h($r['bbb_rating']) : 'BBB' ?></a>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td><?php if ($r['bbb_accredited'] !== ''): ?>
                    <span class="sales-pill sales-pill-<?= $r['bbb_accredited'] === 'yes' ? 'yes' : 'no' ?>"><?= $r['bbb_accredited'] === 'yes' ? 'Yes' : 'No' ?></span>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td><?php if ($r['facebook_url'] !== ''): ?>
                    <a href="<?= h($r['facebook_url']) ?>" target="_blank" rel="noopener" title="Facebook">f</a>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td><?php if ($r['homepage_keyword_match'] === ''): ?>&mdash;<?php else: ?>
                    <span class="sales-pill sales-pill-<?= $r['homepage_keyword_match'] === 'yes' ? 'yes' : 'no' ?>">
                        <?= $r['homepage_keyword_match'] === 'yes' ? 'Pass' : 'Fail' ?>
                    </span>
                    <div style="color:var(--pc-muted,#52607a);font-size:.74rem;">"<?= h($r['homepage_keyword']) ?>"</div>
                <?php endif; ?></td>
                <td><?php if ($r['clone_flag'] === 'flagged'): ?>
                    <span class="sales-pill sales-pill-no" title="<?= h($r['clone_detail']) ?>">Flagged</span>
                <?php elseif ($r['clone_flag'] === 'clean'): ?>
                    <span class="sales-pill sales-pill-yes">Clean</span>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td><?php if ($r['service_relevance'] === 'related'): ?>
                    <span class="sales-pill sales-pill-yes" title="<?= h($r['service_relevance_detail']) ?>">Related</span>
                <?php elseif ($r['service_relevance'] === 'irrelevant'): ?>
                    <span class="sales-pill sales-pill-no">Irrelevant</span>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td><?php if ($r['service_focus'] === 'specialist'): ?>
                    <span class="sales-pill sales-pill-yes" title="<?= h($r['service_relevance_detail']) ?>">Specialist</span>
                <?php elseif ($r['service_focus'] === 'generalist'): ?>
                    <span class="sales-pill sales-pill-unknown" title="<?= h($r['service_focus_detail']) ?>">Generalist</span>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td><?php if ($r['google_ads_flag'] === 'yes'): ?>
                    <span class="sales-pill sales-pill-yes" title="<?= h($r['google_ads_detail']) ?>">&#10003;</span>
                <?php else: ?>&mdash;<?php endif; ?></td>
                <td>
                    <select class="sales-status-select" data-id="<?= (int) $r['id'] ?>">
                        <?php foreach ($statusLabels as $k => $label): ?>
                            <option value="<?= h($k) ?>" <?= $r['status'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td><input type="text" class="sales-notes-input" data-id="<?= (int) $r['id'] ?>" value="<?= h($r['notes']) ?>"></td>
                <td><button type="button" class="btn-sm-outline sales-refresh-btn" data-id="<?= (int) $r['id'] ?>">Refresh</button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
(function() {
    var csrfToken = <?= json_encode($csrfToken) ?>;
    var knownCategories = <?= json_encode(array_map('strtolower', $categories)) ?>;

    /* ---- niche field: category vs keyword-group mode ---- */
    var nicheInput = document.getElementById('sales-niche');
    var nicheHelp = document.getElementById('sales-niche-help');
    var keywordWrap = document.getElementById('sales-keyword-wrap');
    var keywordInput = document.getElementById('sales-keyword');
    var keywordHelp = document.getElementById('sales-keyword-help');
    var keywordOptionsEl = document.getElementById('sales-keyword-options');
    var businessesPerCityInput = document.getElementById('sales-businesses-per-city');
    var businessesPerCityLabel = document.getElementById('sales-businesses-per-city-label');
    var nicheModeTimer = null;
    var lastNicheMode = null; // 'category' | 'keyword' | null — only adjust defaults on an actual mode CHANGE

    function isKnownCategory(v) { return knownCategories.indexOf(v.trim().toLowerCase()) !== -1; }

    function refreshNicheMode() {
        var v = nicheInput.value.trim();
        var isCategory = v === '' || isKnownCategory(v);
        var mode = isCategory ? 'category' : 'keyword';
        var modeChanged = lastNicheMode !== null && lastNicheMode !== mode;
        lastNicheMode = mode;

        if (isCategory) {
            keywordWrap.style.display = 'none';
            keywordInput.required = false;
            businessesPerCityLabel.textContent = 'Businesses per city';
            businessesPerCityInput.max = 1000;
            // Switching BACK from keyword mode restores the category default, but only if
            // nothing else changed it meanwhile — never clobbers a value Scott typed on purpose.
            if (modeChanged && businessesPerCityInput.value === '300') businessesPerCityInput.value = '20';
            return;
        }
        keywordWrap.style.display = 'block';
        keywordInput.required = false; // falls back to the group name itself if left blank
        businessesPerCityLabel.textContent = 'Maps results per city (depth, max 700)';
        businessesPerCityInput.max = 700;
        // This endpoint bills per 100 results and is usually far more complete than the
        // old title-filter search — 300 is a reasonable default depth, not the old
        // 20-businesses default which was tuned for the OTHER endpoint entirely.
        if (modeChanged && businessesPerCityInput.value === '20') businessesPerCityInput.value = '300';
        fetch('sales_launch.php?action=keyword_group&name=' + encodeURIComponent(v))
            .then(function(r) { return r.json(); })
            .then(function(s) {
                keywordOptionsEl.innerHTML = (s.keywords || []).map(function(k) {
                    return '<option value="' + k.replace(/"/g, '&quot;') + '">';
                }).join('');
                keywordHelp.textContent = s.exists
                    ? ('Existing keyword group — ' + s.keywords.length + ' keyword(s) saved. Pick one or type a new one to add it.')
                    : ('New keyword group — will be created. Leave blank to search "' + v + '" itself.');
            }).catch(function() {});
    }
    nicheInput.addEventListener('input', function() {
        clearTimeout(nicheModeTimer);
        nicheModeTimer = setTimeout(refreshNicheMode, 300);
    });
    lastNicheMode = nicheInput.value.trim() === '' || isKnownCategory(nicheInput.value) ? 'category' : 'keyword'; // initial state, no default-swap on first load
    if (nicheInput.value.trim() !== '' && lastNicheMode === 'keyword') refreshNicheMode(); // populate keyword suggestions if the field was pre-filled

    function post(url, data) {
        var body = new URLSearchParams(data);
        body.append('csrf_token', csrfToken);
        return fetch(url, {method: 'POST', body: body}).then(function(r) { return r.json(); });
    }

    /* ---- city picker: search-and-add, per-city radius, client-side overlap check ---- */
    var stateSelect = document.getElementById('sales-state-select');
    var citySearchInput = document.getElementById('sales-city-search');
    var suggestionsEl = document.getElementById('sales-city-suggestions');
    var selectedCitiesEl = document.getElementById('sales-selected-cities');
    var noCitiesEl = document.getElementById('sales-no-cities');
    var citiesJsonInput = document.getElementById('sales-cities-json');
    var quickAddN = document.getElementById('sales-quick-add-n');
    var quickAddBtn = document.getElementById('sales-quick-add-btn');
    var selectedCities = []; // {city, state, ss, lat, lng, population, radius_km, history}

    function historyText(history) {
        if (!history || !history.length) return '';
        return 'already searched: ' + history.map(function(h) { return h.niche + ' (' + h.cnt + ')'; }).join(', ');
    }

    // Plain Haversine — every selected city already carries lat/lng from the search
    // endpoint, so this is a pure client-side calc, no server round-trip needed.
    function haversineKm(lat1, lng1, lat2, lng2) {
        var R = 6371;
        var dLat = (lat2 - lat1) * Math.PI / 180, dLng = (lng2 - lng1) * Math.PI / 180;
        var a = Math.sin(dLat / 2) * Math.sin(dLat / 2)
            + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    function computeOverlaps() {
        var overlaps = {};
        for (var i = 0; i < selectedCities.length; i++) {
            for (var j = i + 1; j < selectedCities.length; j++) {
                var a = selectedCities[i], b = selectedCities[j];
                var dist = haversineKm(parseFloat(a.lat), parseFloat(a.lng), parseFloat(b.lat), parseFloat(b.lng));
                var combined = (parseFloat(a.radius_km) || 0) + (parseFloat(b.radius_km) || 0);
                if (dist < combined) {
                    (overlaps[i] = overlaps[i] || []).push(b.city + ', ' + b.ss + ' (~' + Math.round(dist) + 'km apart)');
                    (overlaps[j] = overlaps[j] || []).push(a.city + ', ' + a.ss + ' (~' + Math.round(dist) + 'km apart)');
                }
            }
        }
        return overlaps;
    }

    function renderSelectedCities() {
        noCitiesEl.style.display = selectedCities.length ? 'none' : 'block';
        var overlaps = computeOverlaps();
        selectedCitiesEl.innerHTML = selectedCities.map(function(c, i) {
            var hist = historyText(c.history);
            return '<div class="sales-city-row' + (overlaps[i] ? ' overlap' : '') + '">'
                + '<div class="sales-city-name">' + c.city + ', ' + c.ss + ' — pop ' + Number(c.population).toLocaleString()
                + (hist ? '<div class="sales-city-history">' + hist + '</div>' : '')
                + (overlaps[i] ? '<div class="sales-city-overlap">overlaps with ' + overlaps[i].join('; ') + '</div>' : '')
                + '</div>'
                + '<label>radius km <input type="number" min="1" max="100000" value="' + c.radius_km + '" class="sales-city-radius" data-index="' + i + '"></label>'
                + '<button type="button" class="sales-city-remove" data-index="' + i + '" title="Remove">&times;</button>'
                + '</div>';
        }).join('');
        citiesJsonInput.value = JSON.stringify(selectedCities.map(function(c) {
            return {city: c.city, state: c.state, ss: c.ss, lat: c.lat, lng: c.lng, radius_km: c.radius_km};
        }));
        selectedCitiesEl.querySelectorAll('.sales-city-radius').forEach(function(el) {
            el.addEventListener('change', function() {
                selectedCities[parseInt(el.dataset.index, 10)].radius_km = Math.max(1, Math.min(100000, parseInt(el.value, 10) || 20));
                renderSelectedCities();
                updateEstimate();
            });
        });
        selectedCitiesEl.querySelectorAll('.sales-city-remove').forEach(function(el) {
            el.addEventListener('click', function() {
                selectedCities.splice(parseInt(el.dataset.index, 10), 1);
                renderSelectedCities();
                updateEstimate();
            });
        });
        updateEstimate();
    }

    // skipRender lets a bulk-add loop (top-N, population-range, anchor's checked
    // batch) push every city first and render ONCE at the end — rendering (and its
    // O(n^2) overlap check) on every single push turned a 600-city add into an
    // effectively O(n^3) freeze, confirmed live once the population-range tool made
    // additions that large possible (prior bulk-adds topped out at 50).
    function addCity(c, skipRender) {
        if (selectedCities.some(function(x) { return x.city === c.city && x.ss === c.ss; })) return;
        selectedCities.push({
            city: c.city, state: c.state, ss: c.ss, lat: c.lat, lng: c.lng,
            population: c.population, radius_km: 20, history: c.history || []
        });
        if (!skipRender) renderSelectedCities();
    }

    var citySearchTimer = null;
    citySearchInput.addEventListener('input', function() {
        clearTimeout(citySearchTimer);
        var q = citySearchInput.value.trim();
        if (q.length < 2) { suggestionsEl.style.display = 'none'; return; }
        citySearchTimer = setTimeout(function() {
            var url = 'sales_launch.php?action=search_cities&q=' + encodeURIComponent(q) + '&state=' + encodeURIComponent(stateSelect.value);
            fetch(url).then(function(r) { return r.json(); }).then(function(rows) {
                if (!rows || !rows.length) { suggestionsEl.innerHTML = '<div>No matching cities.</div>'; suggestionsEl.style.display = 'block'; return; }
                suggestionsEl.innerHTML = rows.map(function(r, i) {
                    var hist = historyText(r.history);
                    return '<div data-i="' + i + '">' + r.city + ', ' + r.ss + ' — pop ' + Number(r.population).toLocaleString()
                        + (hist ? '<div class="sales-suggestion-history">' + hist + '</div>' : '') + '</div>';
                }).join('');
                suggestionsEl.style.display = 'block';
                suggestionsEl.querySelectorAll('[data-i]').forEach(function(el) {
                    el.addEventListener('click', function() {
                        addCity(rows[parseInt(el.dataset.i, 10)]);
                        citySearchInput.value = '';
                        suggestionsEl.style.display = 'none';
                    });
                });
            }).catch(function() {});
        }, 300);
    });
    document.addEventListener('click', function(e) {
        if (e.target !== citySearchInput && !suggestionsEl.contains(e.target)) suggestionsEl.style.display = 'none';
    });

    quickAddBtn.addEventListener('click', function() {
        var state = stateSelect.value;
        if (!state) { alert('Pick a state first.'); return; }
        var n = Math.max(1, Math.min(50, parseInt(quickAddN.value, 10) || 5));
        fetch('sales_launch.php?action=search_cities&q=&state=' + encodeURIComponent(state) + '&limit=' + n)
            .then(function(r) { return r.json(); })
            .then(function(rows) { (rows || []).forEach(function(c) { addCity(c, true); }); renderSelectedCities(); })
            .catch(function() {});
    });

    /* ---- "add every city in this population band" bulk-add — reaches small towns top-N can't ---- */
    var popRangeMin = document.getElementById('sales-pop-range-min');
    var popRangeMax = document.getElementById('sales-pop-range-max');
    var popRangeBtn = document.getElementById('sales-pop-range-btn');
    popRangeBtn.addEventListener('click', function() {
        var state = stateSelect.value;
        if (!state) { alert('Pick a state first.'); return; }
        var minPop = Math.max(0, parseInt(popRangeMin.value, 10) || 0);
        var maxPop = Math.max(0, parseInt(popRangeMax.value, 10) || 0);
        if (maxPop <= 0 || maxPop < minPop) { alert('Enter a valid population range.'); return; }
        popRangeBtn.disabled = true; popRangeBtn.textContent = 'Finding…';
        fetch('sales_launch.php?action=cities_population_range&state=' + encodeURIComponent(state)
            + '&min_pop=' + minPop + '&max_pop=' + maxPop)
            .then(function(r) { return r.json(); })
            .then(function(rows) {
                popRangeBtn.disabled = false; popRangeBtn.textContent = 'Add';
                if (rows && rows.error) { alert(rows.error); return; }
                rows = rows || [];
                if (!rows.length) { alert('No cities in that population range for this state.'); return; }
                if (!confirm('Found ' + rows.length + ' cities with population ' + minPop.toLocaleString()
                    + '–' + maxPop.toLocaleString() + '. Add all of them to the search list?')) return;
                rows.forEach(function(c) { addCity(c, true); });
                renderSelectedCities();
            })
            .catch(function() { popRangeBtn.disabled = false; popRangeBtn.textContent = 'Add'; alert('Could not reach the server.'); });
    });

    /* ---- "find cities near an anchor" round-trip: pick anchor, check some nearby, repeat ---- */
    var anchorSearchInput = document.getElementById('sales-anchor-search');
    var anchorSuggestionsEl = document.getElementById('sales-anchor-suggestions');
    var anchorCurrentEl = document.getElementById('sales-anchor-current');
    var anchorN = document.getElementById('sales-anchor-n');
    var anchorFindBtn = document.getElementById('sales-anchor-find-btn');
    var anchorResultsEl = document.getElementById('sales-anchor-results');
    var anchorListEl = document.getElementById('sales-anchor-list');
    var anchorAddBtn = document.getElementById('sales-anchor-add-btn');
    var currentAnchor = null;
    var nearbyResults = [];

    function resetAnchorPicker() {
        currentAnchor = null;
        anchorSearchInput.value = '';
        anchorCurrentEl.textContent = '';
        anchorFindBtn.disabled = true;
        anchorResultsEl.style.display = 'none';
        anchorListEl.innerHTML = '';
        nearbyResults = [];
    }

    var anchorSearchTimer = null;
    anchorSearchInput.addEventListener('input', function() {
        clearTimeout(anchorSearchTimer);
        var q = anchorSearchInput.value.trim();
        if (q.length < 2) { anchorSuggestionsEl.style.display = 'none'; return; }
        anchorSearchTimer = setTimeout(function() {
            fetch('sales_launch.php?action=search_cities&q=' + encodeURIComponent(q) + '&state=' + encodeURIComponent(stateSelect.value))
                .then(function(r) { return r.json(); })
                .then(function(rows) {
                    if (!rows || !rows.length) { anchorSuggestionsEl.innerHTML = '<div>No matching cities.</div>'; anchorSuggestionsEl.style.display = 'block'; return; }
                    anchorSuggestionsEl.innerHTML = rows.map(function(r, i) {
                        return '<div data-i="' + i + '">' + r.city + ', ' + r.ss + ' — pop ' + Number(r.population).toLocaleString() + '</div>';
                    }).join('');
                    anchorSuggestionsEl.style.display = 'block';
                    anchorSuggestionsEl.querySelectorAll('[data-i]').forEach(function(el) {
                        el.addEventListener('click', function() {
                            currentAnchor = rows[parseInt(el.dataset.i, 10)];
                            anchorSearchInput.value = '';
                            anchorSuggestionsEl.style.display = 'none';
                            anchorCurrentEl.textContent = 'Anchor: ' + currentAnchor.city + ', ' + currentAnchor.ss;
                            anchorFindBtn.disabled = false;
                            anchorResultsEl.style.display = 'none';
                        });
                    });
                }).catch(function() {});
        }, 300);
    });
    document.addEventListener('click', function(e) {
        if (e.target !== anchorSearchInput && !anchorSuggestionsEl.contains(e.target)) anchorSuggestionsEl.style.display = 'none';
    });

    anchorFindBtn.addEventListener('click', function() {
        if (!currentAnchor) return;
        var n = Math.max(1, Math.min(50, parseInt(anchorN.value, 10) || 10));
        fetch('sales_launch.php?action=cities_near&lat=' + encodeURIComponent(currentAnchor.lat)
            + '&lng=' + encodeURIComponent(currentAnchor.lng) + '&limit=' + n)
            .then(function(r) { return r.json(); })
            .then(function(rows) {
                nearbyResults = rows || [];
                anchorListEl.innerHTML = nearbyResults.map(function(r, i) {
                    var hist = historyText(r.history);
                    return '<div class="sales-city-row">'
                        + '<label class="sales-city-pick"><input type="checkbox" class="sales-anchor-check" data-i="' + i + '"'
                        + (r.distance_km === 0 ? ' checked' : '') + '>'
                        + '<span class="sales-city-name">' + r.city + ', ' + r.ss + ' — ' + r.distance_km + 'km away — pop '
                        + Number(r.population).toLocaleString() + (hist ? '<div class="sales-city-history">' + hist + '</div>' : '') + '</span>'
                        + '</label></div>';
                }).join('');
                anchorResultsEl.style.display = 'block';
            }).catch(function() {});
    });

    document.getElementById('sales-anchor-select-all').addEventListener('click', function(e) {
        e.preventDefault();
        anchorListEl.querySelectorAll('.sales-anchor-check').forEach(function(el) { el.checked = true; });
    });
    document.getElementById('sales-anchor-select-none').addEventListener('click', function(e) {
        e.preventDefault();
        anchorListEl.querySelectorAll('.sales-anchor-check').forEach(function(el) { el.checked = false; });
    });

    anchorAddBtn.addEventListener('click', function() {
        anchorListEl.querySelectorAll('.sales-anchor-check:checked').forEach(function(el) {
            addCity(nearbyResults[parseInt(el.dataset.i, 10)], true);
        });
        renderSelectedCities();
        resetAnchorPicker(); // one round done — ready to pick a new anchor and repeat
    });

    renderSelectedCities(); // initial render: empty-state message

    /* ---- cost estimate + launch ---- */
    var form = document.getElementById('sales-search-form');
    var estimateEl = document.getElementById('sales-cost-estimate');
    var estimateTimer = null;

    function formData() {
        var fd = new FormData(form);
        return fd;
    }

    function updateEstimate() {
        clearTimeout(estimateTimer);
        estimateTimer = setTimeout(function() {
            var data = new URLSearchParams(formData());
            data.set('preview', '1');
            data.append('csrf_token', csrfToken);
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { estimateEl.textContent = s.error; return; }
                var text = s.cities_total + ' cities, ~' + s.businesses_est + ' businesses — estimated cost $'
                    + s.cost_low.toFixed(2) + ' to $' + s.cost_high.toFixed(2);
                if (s.domain_rank_units > 0) { text += ' + ' + s.domain_rank_units + ' Ahrefs API units (domain rank, no known $/unit rate)'; }
                estimateEl.textContent = text + '.';
            }).catch(function() {});
        }, 400);
    }
    form.addEventListener('input', updateEstimate);
    form.addEventListener('change', updateEstimate);

    var progressCard = document.getElementById('sales-progress-card');
    var progressState = document.getElementById('sales-progress-state');
    var progressBar = document.getElementById('sales-progress-bar-fill');
    var progressActivity = document.getElementById('sales-progress-activity');
    var progressActivityBarWrap = document.getElementById('sales-progress-activity-bar-wrap');
    var progressActivityBar = document.getElementById('sales-progress-activity-bar-fill');
    var progressCost = document.getElementById('sales-progress-cost');
    var progressEta = document.getElementById('sales-progress-eta');
    var progressErrors = document.getElementById('sales-progress-errors');
    var progressResults = document.getElementById('sales-progress-results');
    var progressDismiss = document.getElementById('sales-progress-dismiss');
    progressDismiss.addEventListener('click', function() { window.location.href = 'sales.php'; });

    // Elapsed-so-far / done-so-far, projected across what's left — the only honest
    // way to estimate this without a stored per-city timing history, and it gets more
    // accurate as the run progresses (early estimates off a handful of cities are
    // rough on purpose, not hidden, via the "still estimating" wording below).
    function formatDuration(seconds) {
        if (seconds < 60) return Math.round(seconds) + 's';
        var mins = Math.round(seconds / 60);
        if (mins < 60) return mins + ' min';
        var hrs = Math.floor(mins / 60), remMins = mins % 60;
        return hrs + 'h ' + remMins + 'm';
    }
    function renderEta(s) {
        if (!s.started_at || !s.done || !s.total || s.done >= s.total) { progressEta.textContent = ''; return; }
        var elapsedMs = Date.now() - new Date(s.started_at).getTime();
        if (elapsedMs <= 0) { progressEta.textContent = ''; return; }
        var secPerCity = (elapsedMs / 1000) / s.done;
        var remainingSec = secPerCity * (s.total - s.done);
        var prefix = s.done < 5 ? 'Still estimating — roughly ' : 'About ';
        progressEta.textContent = prefix + formatDuration(remainingSec) + ' remaining, at the current pace.';
    }
    var terminal = {done: true, failed: true, stale: true};

    function renderProgress(s) {
        var pct = s.total ? Math.round((s.done / s.total) * 100) : 0;
        progressBar.style.width = pct + '%';
        var label = s.job_type === 'office_backfill' ? ({
            running: 'Checking ' + s.done + ' of ' + s.total + ' websites for office locations&hellip; (' + s.found_new + ' found so far)',
            done: 'Done — found an office city for ' + s.found_new + ' of ' + s.total + ' leads.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far found an office city.',
            stale: 'The backfill stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : s.job_type === 'rank_lookup' ? ({
            running: 'Looking up ' + s.done + ' of ' + s.total + ' domains&hellip; (' + s.found_new + ' ranked so far)',
            done: 'Done — found a rank for ' + s.found_new + ' of ' + s.total + ' leads.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far got a rank.',
            stale: 'The lookup stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : s.job_type === 'keyword_verify' ? ({
            running: 'Checking ' + s.done + ' of ' + s.total + ' homepages&hellip; (' + s.found_new + ' passed so far)',
            done: 'Done — ' + s.found_new + ' of ' + s.total + ' leads passed.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far passed.',
            stale: 'The check stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : s.job_type === 'social_lookup' ? ({
            running: 'Checking ' + s.done + ' of ' + s.total + ' leads for BBB + Facebook&hellip; (' + s.found_new + ' found so far)',
            done: 'Done — found a BBB profile and/or Facebook page for ' + s.found_new + ' of ' + s.total + ' leads.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far found something.',
            stale: 'The lookup stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : s.job_type === 'clone_detector' ? ({
            running: 'Checking ' + s.done + ' of ' + s.total + ' sites for a shared template&hellip; (' + s.found_new + ' flagged so far)',
            done: 'Done — flagged ' + s.found_new + ' of ' + s.total + ' leads as sharing a template with another saved lead.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far were flagged.',
            stale: 'The check stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : s.job_type === 'service_focus' ? ({
            running: 'Checking ' + s.done + ' of ' + s.total + ' homepages for service focus&hellip; (' + s.found_new + ' specialists so far)',
            done: 'Done — ' + s.found_new + ' of ' + s.total + ' leads came back as specialists.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far were specialists.',
            stale: 'The check stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : s.job_type === 'ad_activity' ? ({
            running: 'Checking ' + s.done + ' of ' + s.total + ' leads for Google Ads&hellip; (' + s.found_new + ' running ads so far)',
            done: 'Done — ' + s.found_new + ' of ' + s.total + ' leads are currently running Google Ads.',
            failed: 'Finished with errors — ' + s.found_new + ' of ' + s.done + ' checked so far were running ads.',
            stale: 'The check stopped unexpectedly (' + s.done + ' of ' + s.total + ' checked). Safe to start a new one.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state) : ({
            running: 'Searching ' + s.done + ' of ' + s.total + ' cities&hellip; (' + s.found_new + ' new, ' + s.skipped_known + ' already known)',
            done: 'Done — ' + s.found_new + ' new leads found, ' + s.skipped_known + ' already known.',
            failed: 'Finished with errors — ' + s.found_new + ' new leads found before the problem.',
            stale: 'The search stopped unexpectedly (' + s.done + ' of ' + s.total + ' cities completed). Safe to start a new search.',
            pending: 'Starting&hellip;'
        }[s.state] || s.state);
        progressState.innerHTML = label;

        // What's actually happening right now, within the current city/phase — without
        // this a city with a big businesses-per-city cap goes silent for minutes while
        // every business gets a real WordPress + sitemap check, which reads as stuck.
        var activity = '';
        var activityPct = null;
        if (s.phase === 'searching' && s.current_city) {
            var modeNote = s.niche_mode === 'keyword' ? ' (as a keyword, not a category)' : '';
            activity = 'Searching ' + s.current_city + ' for ' + (s.niche || 'businesses') + modeNote + '&hellip;';
        } else if (s.phase === 'checking_businesses' && s.current_city) {
            activity = 'Checking businesses in ' + s.current_city + ': ' + (s.city_businesses_checked || 0)
                + ' of ' + (s.city_businesses_found || 0) + ' (WordPress + sitemap)';
            if (s.city_businesses_found) activityPct = Math.round((s.city_businesses_checked / s.city_businesses_found) * 100);
        } else if (s.phase === 'looking_up_rank') {
            activity = 'Looking up Ahrefs Domain Rating: ' + (s.rank_checked || 0) + ' of ' + (s.rank_total || 0) + ' domains';
            if (s.rank_total) activityPct = Math.round((s.rank_checked / s.rank_total) * 100);
        }
        progressActivity.textContent = activity;
        if (activityPct !== null) {
            progressActivityBarWrap.style.display = 'block';
            progressActivityBar.style.width = activityPct + '%';
        } else {
            progressActivityBarWrap.style.display = 'none';
        }

        if (typeof s.cost_dataforseo_usd === 'number') {
            var costLine = 'Real cost so far: $' + s.cost_dataforseo_usd.toFixed(4) + ' on DataForSEO';
            if (s.cost_ahrefs_units) costLine += ' + ' + s.cost_ahrefs_units + ' Ahrefs units';
            progressCost.textContent = costLine;
        } else if (s.cost_ahrefs_units) {
            progressCost.textContent = 'Real cost so far: ' + s.cost_ahrefs_units + ' Ahrefs units';
        }
        renderEta(s);
        progressResults.innerHTML = (s.results || []).map(function(r) {
            return '<div>' + (r.city || '') + ', ' + (r.state || '') + ' — ' + (r.msg || r.status || '') + '</div>';
        }).join('');

        // A run that fails for the same reason over and over (a bad API key, an
        // out-of-funds account) needs that reason stated plainly once, not buried
        // as 100 identical lines in the rolling results list below.
        if (s.error_summary && s.error_summary.length) {
            progressErrors.style.display = 'block';
            progressErrors.innerHTML = '<strong>' + (s.errors || 0) + ' error(s) — most common:</strong><br>'
                + s.error_summary.map(function(e) {
                    return (e.count > 1 ? e.count + 'x: ' : '') + e.msg;
                }).join('<br>');
        } else {
            progressErrors.style.display = 'none';
        }

        if (terminal[s.state]) {
            progressActivity.textContent = '';
            progressActivityBarWrap.style.display = 'none';
            // A clean finish (no errors) still auto-returns to the normal page after a
            // moment — nothing to read. A run with errors stays on screen instead of
            // redirecting after 1.5s, since that gave no real chance to read what went
            // wrong before DataForSEO's "Payment Required" was still buried in results.
            if (s.errors) {
                progressDismiss.style.display = 'inline-block';
            } else {
                setTimeout(function() { window.location.href = 'sales.php'; }, 1500);
            }
            return true;
        }
        return false;
    }

    function poll(runId) {
        fetch('sales_status.php?run_id=' + encodeURIComponent(runId))
            .then(function(r) { return r.json(); })
            .then(function(s) {
                var finished = renderProgress(s);
                if (!finished) setTimeout(function() { poll(runId); }, 2000);
            })
            .catch(function() { setTimeout(function() { poll(runId); }, 3000); });
    }

    // Auto-resume: a search is a detached background job with no connection to the
    // browser tab that launched it, so without this, reloading the page (or opening
    // it in a second tab) while a search is running silently lost the live progress
    // view even though the search itself kept working untouched.
    var activeRunId = <?= json_encode($activeRunId) ?>;
    if (activeRunId) {
        progressCard.style.display = 'block';
        poll(activeRunId);
    }

    var submitBtn = form.querySelector('button[type=submit]');
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        if (!selectedCities.length) { alert('Add at least one city.'); return; }
        // Overlap is advisory, not a hard block — each overlapping city row already shows
        // its own inline warning (renderSelectedCities()'s .overlap styling), so launch
        // proceeds without a SECOND blocking native confirm() here. A blocking dialog with
        // dozens of overlapping city names in it (common on a dense metro sweep) is easy to
        // dismiss as Cancel by accident — which silently aborted the ENTIRE launch with no
        // visible explanation, reading as "I clicked Start search and nothing happened."

        // Instant feedback the moment the button is pressed — resolving the niche
        // (finding/creating a keyword group) and launching the detached worker is a
        // real round-trip that can take a few seconds, and until this, the button gave
        // no sign anything had happened at all until that request came back.
        submitBtn.disabled = true;
        submitBtn.textContent = 'Starting search…';
        progressCard.style.display = 'block';
        progressState.textContent = 'Starting search…';
        progressBar.style.width = '0%';
        progressActivity.textContent = '';
        progressActivityBarWrap.style.display = 'none';
        progressCost.textContent = '';
        progressEta.textContent = '';
        progressErrors.style.display = 'none';
        progressDismiss.style.display = 'none';
        progressResults.innerHTML = '';

        var data = new URLSearchParams(formData());
        data.append('csrf_token', csrfToken);
        fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
            if (s.error) {
                alert(s.error); progressCard.style.display = 'none';
                submitBtn.disabled = false; submitBtn.textContent = 'Start search';
                return;
            }
            // sales_launch_job() uses started/msg, NOT error, for an "already running" rejection —
            // this used to fall through silently and quietly start polling whatever job WAS
            // running as if it were the one just launched, with no visible explanation at all.
            if (s.started === false) {
                alert(s.msg || 'Could not start the search.'); progressCard.style.display = 'none';
                submitBtn.disabled = false; submitBtn.textContent = 'Start search';
                return;
            }
            poll(s.run_id);
        }).catch(function(err) {
            alert('Could not reach the server to start the search: ' + err); progressCard.style.display = 'none';
            submitBtn.disabled = false; submitBtn.textContent = 'Start search';
        });
    });


    /* ---- inline status/notes/refresh on the results table ---- */
    document.querySelectorAll('.sales-status-select').forEach(function(el) {
        var prevValue = el.value;
        el.addEventListener('change', function() {
            var newValue = el.value;
            post('sales_save.php', {id: el.dataset.id, action: 'update', status: newValue}).then(function(s) {
                // Some statuses (Mailed, Calling, Demo booked, Demo done, Won, Later) need a
                // next step + date, which this inline dropdown has no field for — open the
                // company page to finish the change instead of failing silently.
                if (s.error) {
                    alert(s.error + ' Opening the company page to set it there.');
                    el.value = prevValue;
                    window.location.href = 'sales_lead.php?id=' + el.dataset.id;
                    return;
                }
                prevValue = newValue;
            });
        });
    });
    document.querySelectorAll('.sales-notes-input').forEach(function(el) {
        el.addEventListener('blur', function() {
            post('sales_save.php', {id: el.dataset.id, action: 'update', notes: el.value});
        });
    });
    document.querySelectorAll('.sales-refresh-btn').forEach(function(el) {
        el.addEventListener('click', function() {
            el.disabled = true; el.textContent = 'Refreshing…';
            post('sales_save.php', {id: el.dataset.id, action: 'refresh'}).then(function(s) {
                if (s.ok) { window.location.reload(); } else { alert(s.error || 'Refresh failed'); el.disabled = false; el.textContent = 'Refresh'; }
            });
        });
    });

    /* ---- row selection: header "select all" + per-row checkboxes feed every bulk action below.
       The table is paginated (SALES_LIST_PAGE_SIZE per page), so the header checkbox only ever
       reaches the rows actually rendered on THIS page — "allMatchingIds" below is the separate,
       explicit opt-in for "every lead matching the Filters bar, across every page." ---- */
    var ahrefsUnitsPerCall = <?= (int) SALES_AHREFS_UNITS_PER_DOMAIN_RANK_CALL ?>;
    var totalMatchingRows = <?= (int) $totalRows ?>;
    var selectAllCheckbox = document.getElementById('sales-select-all');
    var rowCheckboxes = Array.prototype.slice.call(document.querySelectorAll('.sales-row-check'));
    var selectedCountEl = document.getElementById('sales-selected-count');
    var selectAllMatchWrap = document.getElementById('sales-select-all-match');
    var selectAllMatchLink = document.getElementById('sales-select-all-match-link');
    var selectAllClearWrap = document.getElementById('sales-select-all-clear');
    var selectAllClearLink = document.getElementById('sales-select-all-clear-link');
    var bulkRankBtn = document.getElementById('sales-bulk-rank-btn');
    var backfillBtn = document.getElementById('sales-backfill-offices-btn');
    var bulkSocialBtn = document.getElementById('sales-bulk-social-btn');
    var cloneBtn = document.getElementById('sales-clone-detector-btn');
    var serviceFocusBtn = document.getElementById('sales-service-focus-btn');
    var googleAdsBtn = document.getElementById('sales-google-ads-btn');
    var verifyBtn = document.getElementById('sales-verify-keyword-btn');
    var verifyPhraseInput = document.getElementById('sales-verify-phrase');
    var buildDemosBtn = document.getElementById('sales-build-demos-btn');
    var actionButtons = [bulkRankBtn, backfillBtn, bulkSocialBtn, cloneBtn, serviceFocusBtn, googleAdsBtn, verifyBtn, buildDemosBtn].filter(Boolean);

    // Non-null = "every id matching the current filters," fetched once from the server —
    // not just what's checked on this page. Cleared by unchecking anything, changing page,
    // or the explicit "Clear selection" link.
    var allMatchingIds = null;

    function selectedRows() { return rowCheckboxes.filter(function(cb) { return cb.checked; }); }
    // Used by the bulk-action handlers below: the real id list to act on, whichever
    // selection mode is active. currentCount() avoids re-fetching allMatchingIds.length
    // all over the place.
    function currentIds() { return allMatchingIds ? allMatchingIds.slice() : selectedRows().map(function(cb) { return parseInt(cb.dataset.id, 10); }); }
    function currentCount() { return allMatchingIds ? allMatchingIds.length : selectedRows().length; }

    function updateSelectionUI() {
        var n = currentCount();
        selectedCountEl.textContent = allMatchingIds
            ? n.toLocaleString() + ' selected (every lead matching the filters above, all pages)'
            : n + ' selected';
        actionButtons.forEach(function(btn) { btn.disabled = n === 0; });
        if (selectAllCheckbox) {
            var checkedOnPage = selectedRows().length;
            selectAllCheckbox.checked = !allMatchingIds && checkedOnPage > 0 && checkedOnPage === rowCheckboxes.length;
            selectAllCheckbox.indeterminate = !allMatchingIds && checkedOnPage > 0 && checkedOnPage < rowCheckboxes.length;
        }
        // Offer "select every matching lead" only once the whole page is checked (the
        // natural next step after the header checkbox) and there's actually more to get.
        var showOffer = !allMatchingIds && rowCheckboxes.length > 0 && selectedRows().length === rowCheckboxes.length
            && totalMatchingRows > rowCheckboxes.length;
        if (selectAllMatchWrap) selectAllMatchWrap.style.display = showOffer ? '' : 'none';
        if (selectAllClearWrap) selectAllClearWrap.style.display = allMatchingIds ? '' : 'none';
    }
    rowCheckboxes.forEach(function(cb) { cb.addEventListener('change', function() { allMatchingIds = null; updateSelectionUI(); }); });
    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', function() {
            allMatchingIds = null;
            rowCheckboxes.forEach(function(cb) { cb.checked = selectAllCheckbox.checked; });
            updateSelectionUI();
        });
    }
    if (selectAllMatchLink) {
        selectAllMatchLink.addEventListener('click', function(ev) {
            ev.preventDefault();
            var originalText = selectAllMatchLink.textContent;
            selectAllMatchLink.textContent = 'Loading…';
            var qs = window.location.search ? window.location.search.slice(1) : '';
            fetch('sales_launch.php?action=matching_ids' + (qs ? '&' + qs : '')).then(function(r) { return r.json(); }).then(function(s) {
                selectAllMatchLink.textContent = originalText;
                if (s.error) { alert(s.error); return; }
                allMatchingIds = s.ids;
                updateSelectionUI();
            }).catch(function(err) {
                selectAllMatchLink.textContent = originalText;
                alert('Could not reach the server to select every matching lead: ' + err);
            });
        });
    }
    if (selectAllClearLink) {
        selectAllClearLink.addEventListener('click', function(ev) {
            ev.preventDefault();
            allMatchingIds = null;
            rowCheckboxes.forEach(function(cb) { cb.checked = false; });
            updateSelectionUI();
        });
    }
    updateSelectionUI(); // initial: 0 selected, every action button disabled

    function idsParam(ids) { return JSON.stringify(ids); }

    /* ---- bulk domain-rank lookup, scoped to the checked selection — a real background job ---- */
    if (bulkRankBtn) {
        bulkRankBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var msg;
            if (allMatchingIds) {
                var maxUnits = ids.length * ahrefsUnitsPerCall;
                msg = 'Look up domain rank for up to ' + ids.length.toLocaleString() + ' matching lead(s) — leads that already have a rank '
                    + 'are skipped automatically, so the real number checked may be lower (up to ' + maxUnits.toLocaleString() + ' Ahrefs API '
                    + 'units at the top end; no known $/unit rate for this account — check your Ahrefs plan to convert). Ahrefs allows one '
                    + 'domain per request, paced about 1 second apart, so this can take a long time for a large list. Continue?';
            } else {
                var rows = selectedRows();
                var missing = rows.filter(function(cb) { return cb.dataset.domainRankMissing === '1'; });
                if (!missing.length) { alert('All ' + rows.length + ' selected lead(s) already have a domain rank.'); return; }
                var units = missing.length * ahrefsUnitsPerCall;
                msg = 'Look up domain rank for ' + missing.length + ' of ' + rows.length + ' selected lead(s) missing one — '
                    + units + ' Ahrefs API units (no known $/unit rate for this account — check your Ahrefs plan to convert). '
                    + 'Ahrefs allows one domain per request, paced about 1 second apart, so this can take a while for a large list. Continue?';
            }
            if (!confirm(msg)) return;
            bulkRankBtn.disabled = true; bulkRankBtn.textContent = 'Starting…';
            var resetBtn = function() { bulkRankBtn.textContent = 'Look up domain rank'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'rank_lookup', ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                // sales_launch_rank_job() uses started/msg, NOT error, for an "already
                // running" rejection — matches the other two launchers on this page.
                if (s.started === false) { alert(s.msg || 'Could not start the lookup.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the lookup: ' + err); resetBtn(); });
        });
    }

    /* ---- bulk office-city backfill, scoped to the checked selection — a real background job ---- */
    if (backfillBtn) {
        backfillBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var msg;
            if (allMatchingIds) {
                msg = 'Check up to ' + ids.length.toLocaleString() + ' matching lead(s) for their office city — leads that aren\'t WordPress, '
                    + 'or already have one, are skipped automatically. This is free but checks one site at a time, so it may take a long time '
                    + 'for a large list. Continue?';
            } else {
                var rows = selectedRows();
                var missing = rows.filter(function(cb) { return cb.dataset.officeMissing === '1'; });
                if (!missing.length) { alert('None of the ' + rows.length + ' selected lead(s) are WordPress leads still missing an office city.'); return; }
                msg = 'Check ' + missing.length + ' of ' + rows.length + ' selected WordPress website(s) for their office city. '
                    + 'This is free but checks one site at a time, so it may take a while for a large list. Continue?';
            }
            if (!confirm(msg)) return;
            backfillBtn.disabled = true; backfillBtn.textContent = 'Starting…';
            var resetBtn = function() { backfillBtn.textContent = 'Backfill office cities (WordPress only)'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'backfill_offices', ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                // sales_launch_office_detect_job() uses started/msg, NOT error, for an "already
                // running" rejection — this used to fall through silently as if it had launched.
                if (s.started === false) { alert(s.msg || 'Could not start the backfill.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the backfill: ' + err); resetBtn(); });
        });
    }

    /* ---- bulk BBB + Facebook lookup, scoped to the checked selection — a real background job ---- */
    if (bulkSocialBtn) {
        bulkSocialBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var msg;
            if (allMatchingIds) {
                var maxCost = (ids.length * 0.002).toFixed(2);
                msg = 'Check up to ' + ids.length.toLocaleString() + ' matching lead(s) for a BBB profile and Facebook page — leads that '
                    + 'already have both are skipped automatically. Facebook is free; BBB needs a real search per lead still missing one, up '
                    + 'to about $' + maxCost + ' at DataForSEO\'s documented $0.002/call rate (less if many already have one). Continue?';
            } else {
                var rows = selectedRows();
                var missing = rows.filter(function(cb) { return cb.dataset.bbbMissing === '1' || cb.dataset.facebookMissing === '1'; });
                if (!missing.length) { alert('All ' + rows.length + ' selected lead(s) already have both a BBB profile and a Facebook page.'); return; }
                var missingBbb = rows.filter(function(cb) { return cb.dataset.bbbMissing === '1'; }).length;
                var estCost = (missingBbb * 0.002).toFixed(2);
                msg = 'Check ' + missing.length + ' of ' + rows.length + ' selected lead(s) for a BBB profile and Facebook page. '
                    + 'Facebook is free (parsed from their own homepage). BBB needs a real search for each lead still missing one ('
                    + missingBbb + ' of them) — about $' + estCost + ' at DataForSEO\'s documented $0.002/call rate. Continue?';
            }
            if (!confirm(msg)) return;
            bulkSocialBtn.disabled = true; bulkSocialBtn.textContent = 'Starting…';
            var resetBtn = function() { bulkSocialBtn.textContent = 'Find BBB + Facebook'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'social_lookup', ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                if (s.started === false) { alert(s.msg || 'Could not start the lookup.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the lookup: ' + err); resetBtn(); });
        });
    }

    /* ---- Clone Detector, scoped to the checked selection — a real background job ---- */
    if (cloneBtn) {
        cloneBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var msg;
            if (allMatchingIds) {
                msg = 'Check up to ' + ids.length.toLocaleString() + ' matching lead(s) for a shared site template with another saved lead — '
                    + 'leads already checked are skipped automatically. This is free but checks one site at a time, so it may take a long '
                    + 'time for a large list. Continue?';
            } else {
                var rows = selectedRows();
                var missing = rows.filter(function(cb) { return cb.dataset.cloneMissing === '1'; });
                if (!missing.length) { alert('All ' + rows.length + ' selected lead(s) have already been checked for clones.'); return; }
                msg = 'Check ' + missing.length + ' of ' + rows.length + ' selected lead(s) for a shared site template with another saved lead. '
                    + 'This is free but checks one site at a time, so it may take a while for a large list. Continue?';
            }
            if (!confirm(msg)) return;
            cloneBtn.disabled = true; cloneBtn.textContent = 'Starting…';
            var resetBtn = function() { cloneBtn.textContent = 'Check for clones'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'clone_detector', ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                if (s.started === false) { alert(s.msg || 'Could not start the check.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the check: ' + err); resetBtn(); });
        });
    }

    /* ---- Service Focus check, scoped to the checked selection — a real background job ---- */
    if (serviceFocusBtn) {
        serviceFocusBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var msg;
            if (allMatchingIds) {
                msg = 'Check up to ' + ids.length.toLocaleString() + ' matching lead(s) for whether their homepage actually mentions this '
                    + 'niche, and whether they read as a specialist or a generalist — leads already checked are skipped automatically. This '
                    + 'is free but checks one site at a time, so it may take a long time for a large list. Continue?';
            } else {
                var rows = selectedRows();
                var missing = rows.filter(function(cb) { return cb.dataset.focusMissing === '1'; });
                if (!missing.length) { alert('All ' + rows.length + ' selected lead(s) have already been checked for service focus.'); return; }
                msg = 'Check ' + missing.length + ' of ' + rows.length + ' selected lead(s) for whether their homepage actually mentions '
                    + 'this niche, and whether they read as a specialist or a generalist. This is free but checks one site at a time, so it may '
                    + 'take a while for a large list. Continue?';
            }
            if (!confirm(msg)) return;
            serviceFocusBtn.disabled = true; serviceFocusBtn.textContent = 'Starting…';
            var resetBtn = function() { serviceFocusBtn.textContent = 'Check service focus'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'service_focus', ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                if (s.started === false) { alert(s.msg || 'Could not start the check.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the check: ' + err); resetBtn(); });
        });
    }

    /* ---- Google Ads check, scoped to the checked selection — a real background job, real DataForSEO cost ---- */
    if (googleAdsBtn) {
        googleAdsBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var msg;
            if (allMatchingIds) {
                var maxCost = (ids.length * 0.002).toFixed(2);
                msg = 'Check up to ' + ids.length.toLocaleString() + ' matching lead(s) for whether their own domain is currently running '
                    + 'Google Ads — leads checked in the last 30 days are skipped automatically. Up to $' + maxCost + ' at DataForSEO\'s '
                    + 'documented $0.002/call rate (less if many were checked recently). Continue?';
            } else {
                var rows = selectedRows();
                var missing = rows.filter(function(cb) { return cb.dataset.adsMissing === '1'; });
                if (!missing.length) { alert('All ' + rows.length + ' selected lead(s) were checked for Google Ads in the last 30 days.'); return; }
                var estCost = (missing.length * 0.002).toFixed(2);
                msg = 'Check ' + missing.length + ' of ' + rows.length + ' selected lead(s) for whether their own domain is currently running '
                    + 'Google Ads — about $' + estCost + ' at DataForSEO\'s documented $0.002/call rate. Continue?';
            }
            if (!confirm(msg)) return;
            googleAdsBtn.disabled = true; googleAdsBtn.textContent = 'Starting…';
            var resetBtn = function() { googleAdsBtn.textContent = 'Check Google Ads'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'ad_activity', ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                if (s.started === false) { alert(s.msg || 'Could not start the check.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the check: ' + err); resetBtn(); });
        });
    }

    /* ---- bulk homepage-keyword verification, scoped to the checked selection — a real background job ---- */
    if (verifyBtn) {
        verifyBtn.addEventListener('click', function() {
            var ids = currentIds();
            if (!ids.length) { alert('Select at least one lead first.'); return; }
            var phrase = verifyPhraseInput.value.trim();
            if (!phrase) { alert('Enter a word or phrase to check for first.'); return; }
            if (!confirm('Check ' + ids.length.toLocaleString() + (allMatchingIds ? ' matching' : ' selected') + ' lead(s) for "' + phrase
                + '" on their homepage. This always re-checks every selected lead (the phrase can change between runs) and is free, but '
                + 'checks one site at a time, so it may take a while for a large selection. Continue?')) return;
            verifyBtn.disabled = true; verifyBtn.textContent = 'Starting…';
            var resetBtn = function() { verifyBtn.textContent = 'Verify homepage contains phrase'; updateSelectionUI(); };
            var data = new URLSearchParams({ action: 'verify_keyword', phrase: phrase, ids: idsParam(ids), csrf_token: csrfToken });
            fetch('sales_launch.php', {method: 'POST', body: data}).then(function(r) { return r.json(); }).then(function(s) {
                if (s.error) { alert(s.error); resetBtn(); return; }
                // sales_launch_keyword_verify_job() uses started/msg, NOT error, for an "already
                // running" rejection — matches the other two launchers on this page.
                if (s.started === false) { alert(s.msg || 'Could not start the check.'); resetBtn(); return; }
                progressCard.style.display = 'block';
                poll(s.run_id);
            }).catch(function(err) { alert('Could not reach the server to start the check: ' + err); resetBtn(); });
        });
    }

    /* ---- Phase 3: batch "Build demos + printouts" ---- */
    var nicheServicesMap = <?= json_encode($nicheServicesMap) ?>;
    var batchLimit = <?= (int) SALES_CRM_BATCH_LIMIT ?>;
    function isFixableSkipReason(reason) {
        return reason === 'Missing mailing address' || reason === 'Missing target town' || reason.indexOf('Town "') === 0;
    }

    function goToBatch(ids, service, finishBtn) {
        post('sales_batch_save.php', { action: 'queue_batch', service: service, 'ids[]': ids }).then(function(s) {
            if (finishBtn) { finishBtn.disabled = false; finishBtn.textContent = 'Build demos + printouts'; updateSelectionUI(); }
            if (s.error) { alert(s.error); return; }
            window.location.href = 'sales_batch.php?ids=' + s.demo_ids.join(',');
        });
    }

    // "Fill in what's missing" popup — only ever SAVES the exact text typed into
    // a field; a blank field is left alone (never guessed, never defaulted).
    // Only shown for leads missing something fixable here (a town or a mailing
    // address) — a lead skipped for an unfixable reason (no niche support, lead
    // deleted) is just listed, not given input fields that couldn't help anyway.
    function showMissingFieldsModal(skipped, ids, service, readyIds) {
        var fixable = skipped.filter(function(sk) { return isFixableSkipReason(sk.reason); });
        var unfixable = skipped.filter(function(sk) { return !isFixableSkipReason(sk.reason); });

        var overlay = document.createElement('div');
        overlay.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:1000;display:flex;align-items:center;justify-content:center;';
        var box = document.createElement('div');
        box.style.cssText = 'background:#fff;border-radius:10px;padding:20px 24px;max-width:640px;width:92%;max-height:84vh;overflow-y:auto;';
        var rowsHtml = fixable.map(function(sk, i) {
            return '<div style="border:1px solid var(--pc-line,#e2e8f2);border-radius:8px;padding:10px 12px;margin-bottom:10px;">'
                + '<strong>' + sk.business_name + '</strong> <span style="color:var(--pc-muted,#52607a);font-size:.8rem;">(' + sk.reason + ')</span>'
                + '<div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap;">'
                + '<input type="text" placeholder="Target town" data-lead="' + sk.lead_id + '" data-field="target_towns" style="flex:1;min-width:120px;">'
                + '<input type="text" placeholder="Mailing street" data-lead="' + sk.lead_id + '" data-field="mailing_street" style="flex:2;min-width:140px;">'
                + '<input type="text" placeholder="City" data-lead="' + sk.lead_id + '" data-field="mailing_city" style="flex:1;min-width:90px;">'
                + '<input type="text" placeholder="ST" maxlength="2" data-lead="' + sk.lead_id + '" data-field="mailing_state" style="width:45px;">'
                + '<input type="text" placeholder="Zip" data-lead="' + sk.lead_id + '" data-field="mailing_zip" style="width:70px;">'
                + '</div></div>';
        }).join('');
        var unfixableHtml = unfixable.length
            ? '<p style="font-size:.84rem;color:var(--pc-muted,#52607a);">Can\'t be included (not fixable here): '
                + unfixable.map(function(sk) { return sk.business_name + ' — ' + sk.reason; }).join('; ') + '</p>'
            : '';
        box.innerHTML = '<h3 style="margin-top:0;">Fill in what\'s missing</h3>'
            + '<p style="font-size:.84rem;color:var(--pc-muted,#52607a);">Leave a field blank to leave that lead out of this batch — nothing is guessed or auto-filled.</p>'
            + rowsHtml + unfixableHtml
            + '<div style="display:flex;gap:10px;margin-top:10px;flex-wrap:wrap;">'
            + '<button type="button" class="btn-open" id="scrm-missing-save">Save &amp; build</button>'
            + (readyIds && readyIds.length ? '<button type="button" class="btn-sm-outline" id="scrm-missing-build-ready">Build the ' + readyIds.length + ' ready now, skip the rest</button>' : '')
            + '<button type="button" class="btn-sm-outline" id="scrm-missing-cancel">Cancel</button>'
            + '</div>';
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        box.querySelector('#scrm-missing-cancel').addEventListener('click', function() {
            document.body.removeChild(overlay);
            buildDemosBtn.disabled = false; buildDemosBtn.textContent = 'Build demos + printouts'; updateSelectionUI();
        });
        var buildReadyBtn = box.querySelector('#scrm-missing-build-ready');
        if (buildReadyBtn) {
            buildReadyBtn.addEventListener('click', function() {
                document.body.removeChild(overlay);
                goToBatch(readyIds, service, buildDemosBtn);
            });
        }
        box.querySelector('#scrm-missing-save').addEventListener('click', function() {
            var fills = {};
            box.querySelectorAll('input[data-lead]').forEach(function(inp) {
                var val = inp.value.trim();
                if (!val) return;
                var leadId = inp.dataset.lead;
                fills[leadId] = fills[leadId] || {};
                fills[leadId][inp.dataset.field] = val;
            });
            var saveBtn = box.querySelector('#scrm-missing-save');
            saveBtn.disabled = true; saveBtn.textContent = 'Saving…';
            post('sales_batch_save.php', { action: 'fill_missing_and_queue', service: service, 'ids[]': ids, fills: JSON.stringify(fills) }).then(function(s) {
                document.body.removeChild(overlay);
                if (s.error) {
                    alert(s.error + (s.skipped && s.skipped.length ? '\n\nStill skipped:\n' + s.skipped.map(function(sk) { return sk.business_name + ': ' + sk.reason; }).join('\n') : ''));
                    buildDemosBtn.disabled = false; buildDemosBtn.textContent = 'Build demos + printouts'; updateSelectionUI();
                    return;
                }
                window.location.href = 'sales_batch.php?ids=' + s.demo_ids.join(',');
            });
        });
    }

    buildDemosBtn.addEventListener('click', function() {
        var rows = selectedRows();
        if (!rows.length) { alert('Select at least one lead first.'); return; }
        if (rows.length > batchLimit) { alert('Limit ' + batchLimit + ' per batch — ' + rows.length + ' selected. Pick fewer.'); return; }
        var niches = Array.from(new Set(rows.map(function(cb) { return cb.dataset.niche; })));
        if (niches.length > 1) { alert('Selected leads must all be the same niche to build in one batch (found: ' + niches.join(', ') + ').'); return; }
        var services = nicheServicesMap[niches[0]] || [];
        if (!services.length) { alert('No demo support for niche "' + niches[0] + '" yet.'); return; }
        var labels = services.map(function(s, i) { return (i + 1) + ') ' + s.label; }).join('\n');
        var pick = prompt('Pick a service for this batch:\n' + labels + '\n\nType the number:', '1');
        if (pick === null) return;
        var idx = parseInt(pick, 10) - 1;
        if (!services[idx]) { alert('Not a valid choice.'); return; }
        var service = services[idx].slug;
        var ids = rows.map(function(cb) { return cb.dataset.id; });

        buildDemosBtn.disabled = true; buildDemosBtn.textContent = 'Checking…';
        post('sales_batch_save.php', { action: 'validate_batch', service: service, 'ids[]': ids }).then(function(s) {
            if (s.error) { alert(s.error); buildDemosBtn.disabled = false; buildDemosBtn.textContent = 'Build demos + printouts'; updateSelectionUI(); return; }
            if (!s.skipped || !s.skipped.length) { goToBatch(ids, service, buildDemosBtn); return; }
            if (!s.valid || !s.valid.length) {
                // Nobody in this selection is buildable yet — still worth offering the
                // popup if any of the skips are fixable, instead of a dead-end alert.
                if (s.skipped.some(function(sk) { return isFixableSkipReason(sk.reason); })) {
                    showMissingFieldsModal(s.skipped, ids, service, []);
                } else {
                    alert('Nothing to build:\n' + s.skipped.map(function(sk) { return sk.business_name + ': ' + sk.reason; }).join('\n'));
                    buildDemosBtn.disabled = false; buildDemosBtn.textContent = 'Build demos + printouts'; updateSelectionUI();
                }
                return;
            }
            showMissingFieldsModal(s.skipped, ids, service, s.valid.map(String));
        });
    });
})();
</script>

<?php lpc_admin_close(); ?>
