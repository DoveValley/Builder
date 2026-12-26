<?php
/** admin/pluscities_data_charts_save.php — save handler for admin/pluscities_data_charts.php. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:Data+Charts+is+managed+by+the+platform+only'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_data_charts.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_data_charts.php?msg=error:Invalid+request+token'); exit;
}

$nicheId = trim((string) ($_POST['niche_id'] ?? ''));
$back = 'pluscities_data_charts.php?niche_id=' . urlencode($nicheId);
if (!pluscities_valid_id($nicheId)) {
    header('Location: pluscities_data_charts.php?msg=error:Invalid+niche'); exit;
}
$niche = pluscities_niche_load($nicheId);
if (!$niche) { header('Location: pluscities_data_charts.php?msg=error:Niche+not+found'); exit; }

$which = (string) ($_POST['which'] ?? '');
$folder = pluscities_climate_chart_folder($nicheId);
$folderDir = BASE_DIR . "/plugins/image-data-chart/niches/$folder";

/** Every known chart_id, mapped to one canonical definition to copy from —
 *  same source the admin screen's catalog reads, kept consistent here so a
 *  newly-assigned chart starts from real, already-written captions rather
 *  than a blank one. */
function pluscities_data_charts_canonical_def(string $chartId): ?array
{
    foreach (glob(BASE_DIR . '/plugins/image-data-chart/niches/*/' . basename($chartId) . '.json') ?: [] as $f) {
        $json = json_decode((string) file_get_contents($f), true);
        if (is_array($json)) return $json;
    }
    return null;
}

if ($which === 'toggle_soil') {
    $niche['wants_soil_snapshot'] = ($_POST['wants_soil_snapshot'] ?? '0') === '1';
    pluscities_niche_save($nicheId, $niche);
    header('Location: ' . $back . '&msg=success:Saved'); exit;
}

if ($which === 'assign_charts') {
    $chosen = array_values(array_filter(array_map('trim', (array) ($_POST['chart_ids'] ?? []))));
    if (!is_dir($folderDir)) @mkdir($folderDir, 0775, true);

    // A newly-checked chart that has no file yet in THIS niche's own folder
    // gets one, copied from whichever other niche already defined it — same
    // captions to start, independently editable from here on, same as any
    // niche's own copy of a shared block type's content.
    foreach ($chosen as $chartId) {
        if (!preg_match('/^[a-z0-9_-]{2,60}$/', $chartId)) continue;
        $defFile = "$folderDir/$chartId.json";
        if (is_file($defFile)) continue;
        $canonical = pluscities_data_charts_canonical_def($chartId);
        if ($canonical) file_put_contents($defFile, json_encode($canonical, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    $niche['climate_chart_ids'] = $chosen;
    pluscities_niche_save($nicheId, $niche);
    header('Location: ' . $back . '&msg=success:Charts+saved'); exit;
}

if ($which === 'save_chart' || $which === 'delete_chart') {
    $chartId = trim((string) ($_POST['chart_id'] ?? ''));
    if (!preg_match('/^[a-z0-9_-]{2,60}$/', $chartId)) {
        header('Location: ' . $back . '&msg=error:Invalid+chart+id'); exit;
    }
    $defFile = "$folderDir/$chartId.json";

    if ($which === 'delete_chart') {
        @unlink($defFile);
        $niche['climate_chart_ids'] = array_values(array_diff((array) ($niche['climate_chart_ids'] ?? []), [$chartId]));
        pluscities_niche_save($nicheId, $niche);
        header('Location: ' . $back . '&msg=success:Chart+removed+from+this+niche'); exit;
    }

    // save_chart
    $existing = is_file($defFile) ? (json_decode((string) file_get_contents($defFile), true) ?: []) : [];
    $existing['title'] = (string) ($_POST['title'] ?? ($existing['title'] ?? ''));
    $existing['unit']  = (string) ($_POST['unit'] ?? ($existing['unit'] ?? ''));
    $captions = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['captions_lines'] ?? '')))));
    if ($captions) $existing['captions'] = $captions;
    if (!is_dir($folderDir)) @mkdir($folderDir, 0775, true);
    file_put_contents($defFile, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // Per-service captions: "slug|caption" per line -> niche['climate_chart_
    // service_captions'][$chartId] — lives on the niche blueprint, not the
    // chart definition file, since the same chart_id means something
    // different per service (pluscities_render_climate_chart()'s own doc
    // comment). Rebuilt from scratch each save, same discipline every other
    // line-format field in this codebase uses — a service left off this
    // textarea simply has no caption for this chart, same as it never having
    // had one (the chart image itself still renders either way).
    $serviceCaptions = [];
    foreach (explode("\n", (string) ($_POST['service_captions_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 2));
        $slug = $parts[0] ?? '';
        if ($slug === '' || ($parts[1] ?? '') === '') continue;
        $serviceCaptions[$slug] = $parts[1];
    }
    $niche['climate_chart_service_captions'][$chartId] = $serviceCaptions;
    pluscities_niche_save($nicheId, $niche);

    header('Location: ' . $back . '&msg=success:Chart+updated'); exit;
}

if ($which === 'add_chart') {
    $chartId = trim((string) ($_POST['chart_id'] ?? ''));
    $name    = trim((string) ($_POST['name'] ?? ''));
    $dataType = trim((string) ($_POST['data_type'] ?? ''));
    if (!preg_match('/^[a-z0-9_-]{2,60}$/', $chartId) || $name === '' || $dataType === '') {
        header('Location: ' . $back . '&msg=error:Chart+ID,+name,+and+NOAA+data+type+are+all+required'); exit;
    }
    if (!is_dir($folderDir)) @mkdir($folderDir, 0775, true);
    $defFile = "$folderDir/$chartId.json";
    if (is_file($defFile)) {
        header('Location: ' . $back . '&msg=error:A+chart+with+that+ID+already+exists+in+this+niche'); exit;
    }
    $captions = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['captions_lines'] ?? '')))));
    $def = [
        'id'    => $chartId,
        'name'  => $name,
        'type'  => 'bars',
        'unit'  => (string) ($_POST['unit'] ?? ''),
        'title' => (string) ($_POST['title'] ?? ($name . ' in {city}, {SS}')),
        'alt'   => 'Chart of ' . $name . ' in {city}, {SS}. {summary}',
        'fetch' => [
            'provider'  => ($_POST['annual'] ?? '') === '1' ? 'noaa_normals_annual' : 'noaa_normals_monthly',
            'data_type' => $dataType,
        ],
        'captions' => $captions ?: [$name . ' in {city}, {SS}.'],
        'groups'   => [],
    ];
    file_put_contents($defFile, json_encode($def, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $chosen = (array) ($niche['climate_chart_ids'] ?? []);
    if (!in_array($chartId, $chosen, true)) $chosen[] = $chartId;
    $niche['climate_chart_ids'] = array_values($chosen);
    pluscities_niche_save($nicheId, $niche);
    header('Location: ' . $back . '&msg=success:New+chart+added+and+assigned'); exit;
}

header('Location: ' . $back . '&msg=error:Unknown+action'); exit;
