<?php
// Multisite admin API (batch intake + runs). JSON responses.
// Wraps the params intake cores (includes/multisite/params.php). Works on the batch
// currently open (session), whose master is the active site. All POSTs require CSRF.

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/multisite/params.php';
require_once __DIR__ . '/../includes/multisite/batch.php';
require_once __DIR__ . '/../includes/multisite/master_lint.php';
require_once __DIR__ . '/../includes/multisite/deploy.php';
require_once __DIR__ . '/../includes/multisite/page_pool.php'; // ms_page_pool_status()/_reset() — row_list/pool_reset
require_once __DIR__ . '/../includes/multisite/content_check.php'; // cc_run() — content_check_run
require_once __DIR__ . '/infra/lib/state.php'; // infra_niche() — domain_buy_bulk's registrar dropdown/dedupe
require_once __DIR__ . '/infra/lib/registrar.php'; // infra_registrar_buyable()/_config() — domain_buy_bulk

header('Content-Type: application/json');

// ── Auth ──────────────────────────────────────────────────────────────────────
if (empty($_SESSION['admin_logged_in'])) { http_response_code(403); echo json_encode(['error' => 'Not authenticated.']); exit; }
if (lpc_current_actor_role() !== 'super_admin') { http_response_code(403); exit('Forbidden: platform-operator access only.'); }
if (!ACTIVE_SITE_ID)                      { http_response_code(400); echo json_encode(['error' => 'No active site selected.']); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    http_response_code(403); echo json_encode(['error' => 'Invalid security token.']); exit;
}

$action   = $_REQUEST['action'] ?? '';
$masterId = ACTIVE_SITE_ID;

// ── Which batch ───────────────────────────────────────────────────────────────
// Everything except the master-level actions below operates on the open batch.
const MS_MASTER_ONLY_ACTIONS = ['sample_csv', 'lint_master', 'test_deploy_get', 'test_deploy_save', 'content_check_run'];

/** Fields the per-row editor (row_save/row_correct/row_add) may touch. Deliberately
 *  excludes ftp_* (Create Host's job, not a hand edit) and 'domain' itself (renaming
 *  a row is delete+add, not an edit — a domain never changes identity in place). */
const MS_ROW_EDITABLE_COLS = [
    'business', 'business_short', 'phone', 'area_code', 'tel', 'email', 'address', 'city', 'state', 'SS', 'zip',
    'lat', 'lng', 'logo', 'analytics_id', 'gsc_verification', 'rating', 'review_count',
    'years_in_business', 'mission_statement',
    'landing_cities', 'theme_preset', 'web3forms_key', 'registrar', 'box', 'cf_account',
    'tcpa_consent',
];

$batchId = ''; $batchDir = ''; $paramsPath = ''; $runsDir = '';
$active  = ms_active_batch();
if ($active) {
    $batchId    = $active['batch_id'];
    $batchDir   = ms_batch_dir($masterId, $batchId);
    $paramsPath = $batchDir . '/params.csv';
    $runsDir    = $batchDir . '/runs';
} elseif (!in_array($action, MS_MASTER_ONLY_ACTIONS, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'No batch open. Open a batch from the Site Factory panel first.']);
    exit;
}

// PHP holds an exclusive lock on the session file for the whole of a request, so
// without this close, every action on this page queues behind whichever one is
// slowest (e.g. 'servers' sweeping the fleet) — see admin/infra/actions/fleet_refresh.php
// for the same fix on the Infra console. Nothing below writes to $_SESSION.
session_write_close();

/** host IP => box label, from the static server registry — naming only, no live
 *  network check, so this is cheap enough to call from the CSV-validation path.
 *  Shared by ms_rows_for_ui() and the 'servers' action below. */
function ms_host_label_map(): array {
    require_once __DIR__ . '/infra/lib/hestia_fleet.php';
    $map = [];
    foreach (infra_hestia_servers() as $s) {
        $host = trim((string) ($s['host'] ?? ''));
        if ($host !== '') $map[$host] = (string) ($s['label'] ?? $s['id'] ?? '');
    }
    return $map;
}

/** Build browser-safe display rows — never sends ftp_pass to the client. */
function ms_rows_for_ui(array $v): array {
    $hostLabels = ms_host_label_map();
    $out = [];
    foreach ($v['rows'] as $r) {
        $d = $r['data'];
        $host = trim((string) ($d['ftp_host'] ?? ''));
        $out[] = [
            'line'     => $r['line'],
            'domain'   => $r['domain'],
            'business' => $d['business'] ?? '',
            'city'     => trim(($d['city'] ?? '') . (($d['SS'] ?? '') !== '' ? ', ' . $d['SS'] : '')),
            'has_ftp'  => $host !== '' && ($d['ftp_user'] ?? '') !== '',
            // The box this row's FTP host resolves to, if it matches a known server —
            // falls back to the raw host for a manually-entered/non-fleet FTP target,
            // so it's still informative rather than silently blank.
            'box'      => $host !== '' ? ($hostLabels[$host] ?? $host) : '',
            'status'   => $r['errors'] ? 'error' : ($r['warnings'] ? 'warn' : 'ok'),
            'errors'   => $r['errors'],
            'warnings' => $r['warnings'],
        ];
    }
    return $out;
}

function ms_validation_payload(array $v): array {
    return [
        'summary'         => ['total' => count($v['rows']), 'ok' => $v['ok'], 'warn' => $v['warn'], 'error' => $v['error']],
        'unknown_columns' => $v['unknown_columns'],
        'rows'            => ms_rows_for_ui($v),
    ];
}

// ms_rows_by_domain() / ms_write_rows_by_domain() / ms_write_rows_by_domain_live()
// moved to includes/multisite/params.php (required above) so the CTM bulk CLI
// script (multisite/ctm_bulk.php) can save rows through the exact same path this
// file's own row editor uses — verbatim move, no behavior change.

// ── Fixed "test server" (card 4) ──────────────────────────────────────────────
// One reusable, always-overwritten deploy target OUTSIDE the fleet — a real host
// + real domain + real HTTPS the operator already owns, so "does this look right
// as an actual live page" can be checked without ever touching a fleet box or
// Hestia. Gitignored like every other credential file under admin/infra/config/.

function ms_test_deploy_path(): string { return BASE_DIR . '/admin/infra/config/test_deploy.json'; }

function ms_test_deploy_config(): array {
    $p = ms_test_deploy_path();
    if (!is_file($p)) return [];
    return json_decode((string) @file_get_contents($p), true) ?: [];
}

// ms_pid_alive() / ms_latest_run_file() / ms_read_run() / ms_active_run() live in
// includes/multisite/batch.php — the home panel reads runs too, so they are shared.

/**
 * Prune runs/ to the newest $keep run-id pairs (.json + .out) — mirrors
 * ms_snapshot_params_version()'s cap on params_versions/, which this directory never
 * had: every run/retry ever launched left a permanent .json+.out pair with nothing
 * bounding growth over a batch's life.
 */
function ms_prune_runs(string $runsDir, int $keep = 30): void {
    $files = glob($runsDir . '/*.json') ?: [];
    if (count($files) <= $keep) return;
    rsort($files); // timestamp-prefixed names sort chronologically
    foreach (array_slice($files, $keep) as $old) {
        @unlink($old);
        @unlink(preg_replace('/\.json$/', '.out', $old));
    }
}

/** Launch run_campaign for one batch as a detached background process. Returns the run_id. */
function ms_launch_campaign(string $masterId, string $batchId, string $runsDir, string $flags): string {
    if (!is_dir($runsDir)) mkdir($runsDir, 0775, true);
    ms_prune_runs($runsDir);
    $runId = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $out   = $runsDir . '/' . $runId . '.out';
    $cmd = ms_detach_prefix() . ' ' . escapeshellarg(ms_php_cli()) . ' ' . escapeshellarg(BASE_DIR . '/multisite/run_campaign.php')
         . ' ' . escapeshellarg($masterId) . ' --batch=' . escapeshellarg($batchId)
         . ' --run-id=' . escapeshellarg($runId) . ' --no-preflight' . $flags
         . ' > ' . escapeshellarg($out) . ' 2>&1 &';
    exec($cmd);
    return $runId;
}

/** Build run_campaign flags from a set of options. */
function ms_run_flags(array $o): string {
    $flags = ' --jobs=' . max(1, min(16, (int)($o['jobs'] ?? 1)));
    $rtr = max(0, min(5, (int)($o['retries'] ?? 0))); if ($rtr > 0) $flags .= ' --retries=' . $rtr;
    $lim = max(0, (int)($o['limit'] ?? 0));            if ($lim > 0) $flags .= ' --limit=' . $lim;
    if (!empty($o['no_ai']))     $flags .= ' --no-ai';
    if (!empty($o['force']))     $flags .= ' --force';
    // Generate keeps its builds instead of uploading them; step 5 sends them.
    if (!empty($o['no_deploy'])) $flags .= ' --no-deploy';
    // Optional steps turned off for this run. Whitelisted here as well as in
    // build_one.php so a hand-crafted POST cannot ask to skip the structural ones.
    if (!empty($o['skip'])) {
        // Two shapes are allowed: a whole step ("images"), or one piece inside a step
        // ("images.metadata"). The parent must still be a real step either way, so a
        // hand-crafted POST cannot ask to skip the structural ones or invent a key.
        $steps = ['landing', 'visual', 'ai', 'images', 'tags', 'structure', 'pagepool'];
        $skip = [];
        foreach ((array) $o['skip'] as $k) {
            $k = (string) $k;
            $parent = explode('.', $k, 2)[0];
            if (!in_array($parent, $steps, true)) continue;
            if (!preg_match('/^[a-z]+(\.[a-z_]+)?$/', $k)) continue;
            $skip[] = $k;
        }
        $skip = array_values(array_unique($skip));
        if ($skip) $flags .= ' --skip=' . escapeshellarg(implode(',', $skip));
    }
    if (!empty($o['only']))  $flags .= ' --only=' . escapeshellarg(implode(',', (array)$o['only']));
    // Section-order rotation pin counts (see build_one.php's --rot-*= parsing and
    // ms_differentiate_working_dir()'s $rotation param). Clamped 0-20 — a hand-crafted POST
    // can't ask for a negative count or something absurd; omitted entirely (not even '0') when
    // blank so build_one.php's own default (1/1) decides, same as never having asked.
    $rotFlag = function (string $flagName, $val) {
        if ($val === null || $val === '') return '';
        return ' --' . $flagName . '=' . max(0, min(20, (int) $val));
    };
    $flags .= $rotFlag('rot-home-top',       $o['rot_home_top']       ?? null);
    $flags .= $rotFlag('rot-home-bottom',    $o['rot_home_bottom']    ?? null);
    $flags .= $rotFlag('rot-landing-top',    $o['rot_landing_top']    ?? null);
    $flags .= $rotFlag('rot-landing-bottom', $o['rot_landing_bottom'] ?? null);
    return $flags;
}

// ── The four CTM bulk actions (below, in the switch) are thin launchers — the
// actual per-domain logic (unchanged, verbatim) lives in multisite/ctm_bulk.php,
// run as ONE detached background job instead of inline in this request. Found
// live 2026-10-27: the old synchronous version left every one of these silent
// until the whole batch finished (or Apache's ~30s timeout cut it off mid-batch),
// the same complaint that drove the area-code button's rework. Deliberately
// still SEQUENTIAL inside that job, same order as before — see ctm_bulk.php's
// own docblock for why these are not parallelized like the area-code lookups
// were (CTM's search endpoint is not reliably deterministic; concurrent buys
// risk two domains colliding on the same number).
// Defined here, OUTSIDE the switch below — a function declared directly inside a
// switch body only runs if control flow passes through that line, and switch
// jumps straight to the matching case, skipping everything above it even within
// the same block. Declaring it before the switch is what makes it callable from
// every case.
function ctmb_launch(string $action, string $batchDir, string $masterId, string $batchId, array $args): array
{
    $result = ms_launch_job($batchDir . '/ctm_bulk', '__MS_CTMBULK_DONE__',
        'A CTM action is already running for this batch — wait for it to finish.',
        BASE_DIR . '/multisite/ctm_bulk.php', array_merge([$masterId, '--batch=' . $batchId, '--action=' . $action], $args));
    // Which of the 4 cards a page-load resume belongs to isn't knowable from the .out
    // log alone, and the report (which does carry 'action') is only written once the
    // job finishes — so resuming a STILL-RUNNING job would have nothing to show it in
    // the right card. This sidecar is the only thing that answers "which action" while
    // one is still in flight; ctm_bulk_status below reads it.
    if (!empty($result['started'])) {
        @file_put_contents($batchDir . '/ctm_bulk/' . $result['run_id'] . '.action', $action);
    }
    return $result;
}

/**
 * Same shape as ctmb_launch() above, deliberately a SEPARATE directory/lock —
 * buying domains and CTM phone-number actions are unrelated operations with no
 * real resource conflict, so one running never has to block the other.
 */
function domainbuy_launch(string $batchDir, string $masterId, string $batchId, array $args): array
{
    return ms_launch_job($batchDir . '/domain_buy', '__MS_DOMAINBUY_DONE__',
        'A domain purchase run is already in progress for this batch — wait for it to finish.',
        BASE_DIR . '/multisite/domain_buy_bulk.php', array_merge([$masterId, '--batch=' . $batchId], $args));
}

switch ($action) {

    // Mint a short-lived, single-use token for the FTP pre-flight SSE endpoint.
    // EventSource can't send a header or a POST body, so its auth has to travel in
    // the URL — putting the REAL session-wide csrf_token there (as this used to)
    // meant a leaked URL (server access logs, an intermediate proxy) exposed the
    // same secret every other admin POST trusts, not just this one read-only check.
    // This one is single-use, expires in 60s, and is good for nothing else.
    case 'preflight_token':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $pfToken = bin2hex(random_bytes(16));
        session_start();
        $_SESSION['ms_pf_token']     = $pfToken;
        $_SESSION['ms_pf_token_exp'] = time() + 60;
        session_write_close();
        echo json_encode(['token' => $pfToken]);
        break;

    // Download a ready-to-edit sample CSV (all columns, 5 example cities).
    case 'sample_csv':
        header_remove('Content-Type');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="multisite-sample.csv"');
        $cols = ['domain', 'business', 'phone', 'tel', 'email', 'address', 'city', 'state', 'SS', 'zip',
                 'lat', 'lng', 'rating', 'review_count', 'analytics_id', 'logo',
                 'ftp_host', 'ftp_port', 'ftp_user', 'ftp_pass', 'ftp_path', 'ftp_passive'];
        // Example rows — realistic format, obvious placeholders (replace before a real run).
        $sample = [
            ['pmtraining-dallas.com',    'Dallas PM Academy',      '214-555-0100', '+12145550100', 'info@pmtraining-dallas.com',    '100 Main St, Suite 400', 'Dallas',      'Texas',          'TX', '75201', '32.7767',  '-96.7970', '4.8', '126', 'G-XXXXXXXXX1', '', 'ftp.pmtraining-dallas.com',    '21', 'deploy@pmtraining-dallas.com',    'CHANGEME', '/public_html', '1'],
            ['pmtraining-austin.com',    'Austin PM Academy',      '512-555-0100', '+15125550100', 'info@pmtraining-austin.com',    '200 Congress Ave',       'Austin',      'Texas',          'TX', '78701', '30.2672',  '-97.7431', '4.9', '203', 'G-XXXXXXXXX2', '', 'sftp.pmtraining-austin.com',   '22', 'deploy@pmtraining-austin.com',    'CHANGEME', '/public_html', '1'],
            ['pmtraining-charlotte.com', 'Charlotte PM Academy',   '704-555-0100', '+17045550100', 'info@pmtraining-charlotte.com', '300 Tryon St',           'Charlotte',   'North Carolina', 'NC', '28202', '35.2271',  '-80.8431', '4.7', '88',  'G-XXXXXXXXX3', '', 'ftp.pmtraining-charlotte.com', '21', 'deploy@pmtraining-charlotte.com', 'CHANGEME', '/public_html', '1'],
            ['pmtraining-tampa.com',     'Tampa PM Academy',       '813-555-0100', '+18135550100', 'info@pmtraining-tampa.com',     '400 Ashley Dr',          'Tampa',       'Florida',        'FL', '33602', '27.9506',  '-82.4572', '4.8', '154', 'G-XXXXXXXXX4', '', 'ftp.pmtraining-tampa.com',     '21', 'deploy@pmtraining-tampa.com',     'CHANGEME', '/public_html', '1'],
            ['pmtraining-phoenix.com',   'Phoenix PM Academy',     '602-555-0100', '+16025550100', 'info@pmtraining-phoenix.com',   '500 Central Ave',        'Phoenix',     'Arizona',        'AZ', '85004', '33.4484',  '-112.0740','4.6', '71',  'G-XXXXXXXXX5', '', 'ftp.pmtraining-phoenix.com',   '21', 'deploy@pmtraining-phoenix.com',   'CHANGEME', '/public_html', '1'],
        ];
        // Optional landing_cities column — service landing pages this deploy also gets.
        // Format: "City, ST; City, ST". Blank = none (home + core pages only).
        $cols[] = 'landing_cities';
        $landingExamples = ['Plano, TX; Irving, TX; Frisco, TX', 'Round Rock, TX; Cedar Park, TX', '', '', ''];
        foreach ($sample as $i => &$row) { $row[] = $landingExamples[$i] ?? ''; }
        unset($row);
        // Optional gsc_verification — Google Search Console token per site (blank = no tag).
        // Paste each site's token from Search Console → the <meta google-site-verification> tag.
        $cols[] = 'gsc_verification';
        foreach ($sample as &$row) { $row[] = ''; }
        unset($row);
        // Optional theme_preset — visual palette per site (preset id or name from the master's
        // theme_presets.json). Blank = auto-spread by domain hash so every site still differs.
        $cols[] = 'theme_preset';
        $presetExamples = ['1', 'Bold', '', '', 'Classic'];
        foreach ($sample as $i => &$row) { $row[] = $presetExamples[$i] ?? ''; }
        unset($row);
        // Optional ftp_protocol — "ftp" (default) or "sftp" (upload over SSH, port 22).
        // Blank = ftp. When sftp, ftp_path is relative to the login user's home dir.
        $cols[] = 'ftp_protocol';
        $protoExamples = ['ftp', 'sftp', '', '', 'ftp'];
        foreach ($sample as $i => &$row) { $row[] = $protoExamples[$i] ?? ''; }
        unset($row);
        // Optional years_in_business / mission_statement — real, operator-entered trust
        // facts for THIS domain's actual business (About Us page; admin/tabs/header.php's
        // "Trust facts" card). Blank on purpose for most rows: the AI is instructed to
        // write around a blank fact, never invent one — do not fill these in with a
        // guess or with another site's numbers just to avoid a blank cell.
        $cols[] = 'years_in_business';
        $yearsExamples = ['12', '', '', '', '8'];
        foreach ($sample as $i => &$row) { $row[] = $yearsExamples[$i] ?? ''; }
        unset($row);
        $cols[] = 'mission_statement';
        $missionExamples = ['Connecting Dallas homeowners with responsive, quality local providers.', '', '', '', ''];
        foreach ($sample as $i => &$row) { $row[] = $missionExamples[$i] ?? ''; }
        unset($row);
        // Optional business_short — a shorter brand form for space-constrained fields like
        // <title> (e.g. "Bailey Restoration" instead of "Bailey Water Damage Restoration").
        // Blank = falls back to the full 'business' name at render time.
        $cols[] = 'business_short';
        foreach ($sample as &$row) { $row[] = ''; }
        unset($row);
        // Star the columns that must be filled on every row. Purely a hint for whoever
        // fills the sheet in — ms_parse_csv() strips the star on the way back, so the
        // sample can be edited and re-uploaded untouched.
        $starred = array_map(fn($c) => in_array($c, MS_REQUIRED_COLS, true) ? $c . '*' : $c, $cols);

        $out = fopen('php://output', 'w');
        fputcsv($out, $starred);
        foreach ($sample as $row) fputcsv($out, $row);
        fclose($out);
        exit;

    // Current stored params.csv state (tab load).
    /* The live fleet, plus this batch's plan for it.
     *
     * Reads the Infrastructure console's registry and per-box discovery directly —
     * NOT through admin/infra/bootstrap.php, which redirects when it cannot see a
     * session and would turn this JSON endpoint into a 302. The libraries under
     * admin/infra/lib are self-contained by design; this is what that buys.
     *
     * "sites" is what is ON the box right now, read from the box. The plan says
     * where sites are MEANT to go. They are reported separately because the case
     * worth seeing is when they disagree. */
    case 'servers':
        // Reads the Infrastructure console's fleet reader directly — NOT through
        // admin/infra/bootstrap.php, which redirects when it cannot see a session and
        // would turn this JSON endpoint into a 302. The libraries under
        // admin/infra/lib are self-contained by design; this is what that buys.
        require_once __DIR__ . '/infra/lib/hestia_fleet.php';
        // Plain page loads render the last stored answer only — never touch the
        // network (infra_hestia_fleet() is TTL-gated, not cache-only, so a page
        // load landing after any box's 180s cache expired was doing a live sweep
        // here on every batch.php open). The explicit "Re-read fleet" button sends
        // refresh=1 to force a real look, same as the Infra console's Refresh.
        $fleetRows = !empty($_GET['refresh']) ? infra_hestia_fleet(0) : infra_hestia_fleet_cached();

        // How many of THIS BATCH's own rows currently point at each box — distinct
        // from 'sites' below (that box's real global count, unrelated to this batch).
        // Read fresh from params.csv every time, same source create_hosts.php itself
        // uses to decide what each box still needs — so this always matches reality,
        // including mid-way through a staged run (test 2, then a few more, then the rest).
        $battAssigned = [];
        foreach (ms_rows_by_domain($paramsPath) as $row) {
            $h = trim((string) ($row['ftp_host'] ?? ''));
            if ($h !== '') $battAssigned[$h] = ($battAssigned[$h] ?? 0) + 1;
        }

        $fleet = [];
        foreach ($fleetRows as $b) {
            $fleet[] = [
                'server_id' => $b['id'],   'label'   => $b['label'],
                'host'      => $b['host'], 'notes'   => $b['server']['notes'] ?? '',
                'up'        => $b['ok'],   'pending' => $b['pending'],
                'error'     => $b['error'],
                // What is ON the box, read from the box. The plan below says where
                // sites are MEANT to go; they are reported apart because the case
                // worth seeing is when they disagree.
                'sites'       => $b['deployed'],
                'batch_sites' => $battAssigned[$b['host']] ?? 0,
            ];
        }
        echo json_encode([
            'fleet'   => $fleet,
            'plan'    => ms_batch_servers($masterId, $batchId),
            'targets' => ms_batch_target_count($masterId, $batchId),
        ]);
        break;

    /* Phase 2 — create the host area + FTP account for every row that lacks one.
     *
     * Detached like 'run' and 'research': provisioning fifty domains is minutes of
     * work, and a synchronous request would time out somewhere in the middle with
     * half the boxes done and nothing written back. */
    case 'create_hosts':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (!is_file($paramsPath)) { echo json_encode(['error' => 'No target list stored — upload it first.']); break; }
        if (!ms_batch_servers($masterId, $batchId)) { echo json_encode(['error' => 'No deployment servers picked — choose them above first.']); break; }
        $hArgs = [$masterId, '--batch=' . $batchId];
        if (!empty($_POST['force'])) $hArgs[] = '--force';
        $hOnly = trim((string) ($_POST['only'] ?? ''));
        if ($hOnly !== '') $hArgs[] = '--only=' . $hOnly;
        echo json_encode(ms_launch_job($batchDir . '/hosts', '__MS_HOSTS_DONE__', 'Host creation is already running.',
            BASE_DIR . '/multisite/create_hosts.php', $hArgs));
        break;

    /* A manual override of a single row's box — "Create host" above spreads the whole
     * batch round-robin across the plan; this calls the same engine
     * (infra_provision_one(), via the locked wrapper create_hosts.php itself uses) for
     * one named domain on one named box, then writes its FTP credentials back into
     * that row the same way, so Generate/Upload/Go Live see it as already hosted.
     * Synchronous, not a detached job like 'create_hosts' — a single vhost + restart is
     * seconds of work, the same cost the Infra console's own per-cell Host button pays
     * inline. */
    case 'create_host_one':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (!is_file($paramsPath)) { echo json_encode(['error' => 'No target list stored — upload it first.']); break; }
        require_once __DIR__ . '/infra/lib/hestia_fleet.php';
        require_once __DIR__ . '/infra/lib/provision.php';
        require_once __DIR__ . '/infra/lib/pipeline.php';

        $domain   = strtolower(trim((string) ($_POST['domain'] ?? '')));
        $serverId = trim((string) ($_POST['server_id'] ?? ''));
        $force    = !empty($_POST['force']);
        if ($domain === '')   { echo json_encode(['error' => 'No domain given.']); break; }
        if ($serverId === '') { echo json_encode(['error' => 'No box given.']); break; }

        $parsed = ms_parse_csv($paramsPath);
        $rows   = $parsed['rows'];
        $header = $parsed['header'];
        $idx = null;
        foreach ($rows as $i => $r) {
            if (strtolower(trim((string) ($r['domain'] ?? ''))) === $domain) { $idx = $i; break; }
        }
        if ($idx === null) { echo json_encode(['error' => "{$domain} is not in this batch's target list."]); break; }

        $box = infra_hestia_server($serverId);
        if (!$box) { echo json_encode(['error' => 'That box is not in the server registry.']); break; }

        // Same live-guard as create_hosts.php/upload_sites.php — a live site's host is
        // never touched from a batch tool; Correct & Regenerate is the only path for that.
        $rec = infra_state_get_domain($domain);
        if ($rec && ($rec['status'] ?? '') === 'live') {
            echo json_encode(['error' => "{$domain} is LIVE — use Correct & Regenerate to change its infrastructure."]);
            break;
        }

        $hasHost = trim((string) ($rows[$idx]['ftp_host'] ?? '')) !== '' && trim((string) ($rows[$idx]['ftp_user'] ?? '')) !== '';
        if ($hasHost && !$force) {
            echo json_encode(['error' => "{$domain} already has a host — check Force to recreate it on a different box."]);
            break;
        }

        // Tag it into the Infra console's registry under this batch, same as
        // create_hosts.php does for every row — otherwise the go-live pipeline has
        // nothing to show for it.
        infra_state_upsert_domain(['domain' => $domain, 'batch' => $masterId . '/' . $batchId]);

        $res  = infra_provision_locked($domain, $box, null, ['site' => true, 'cf' => false, 'restart' => true]);
        $rec2 = infra_state_get_domain($domain);
        $user = (string) ($rec2['ftp_user'] ?? '');
        $pass = (string) ($rec2['ftp_pass'] ?? '');
        $ok   = $res['ok'] && $user !== '' && $pass !== '';

        if ($ok) {
            foreach (['ftp_host', 'ftp_user', 'ftp_pass', 'ftp_path', 'box'] as $c) {
                if (!in_array($c, $header, true)) $header[] = $c;
            }
            $rows[$idx]['ftp_host'] = (string) ($box['host'] ?? '');
            $rows[$idx]['ftp_user'] = $user;
            $rows[$idx]['ftp_pass'] = $pass;
            $rows[$idx]['ftp_path'] = '/home/' . $user;
            // Keep `box` in sync with where the domain actually just got provisioned —
            // this is a manual override of whatever Auto-fill Box / CF Acct wrote, and
            // without this the stored column silently disagrees with the real host,
            // which Check Distribution and anything else trusting that column (Create
            // Host's own strict-mode read, the fingerprint checks) would never see.
            $boxNum = infra_hestia_server_number((string) ($box['id'] ?? ''));
            if ($boxNum !== null) $rows[$idx]['box'] = (string) $boxNum;
            ms_write_csv($paramsPath, $header, $rows);
            @chown($paramsPath, 'www-data'); @chgrp($paramsPath, 'www-data');
        }

        $tag = $masterId . '/' . $batchId;
        infra_pipeline_refresh('assign', $tag);
        infra_pipeline_refresh('host', $tag);

        echo json_encode([
            'ok'      => $ok,
            'box'     => $box['label'] ?? $serverId,
            'message' => implode(' · ', $res['lines'] ?? []),
        ]);
        break;

    /* Phase 5 — upload what has already been generated. Detached like the others. */
    case 'upload':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (!ms_batch_built($masterId, $batchId)) { echo json_encode(['error' => 'Nothing generated yet — run Generate sites first.']); break; }
        // Each domain uploads to its own distinct remote host — pure network wait,
        // not CPU, so concurrency here isn't bounded by this box's core count the
        // way Generate's build step is. upload_sites.php clamps to 16 regardless.
        $uArgs = [$masterId, '--batch=' . $batchId, '--jobs=8'];
        if (!empty($_POST['force'])) $uArgs[] = '--force';
        $ulim = max(0, (int) ($_POST['limit'] ?? 0)); if ($ulim > 0) $uArgs[] = '--limit=' . $ulim;
        $uOnly = trim((string) ($_POST['only'] ?? ''));
        if ($uOnly !== '') $uArgs[] = '--only=' . $uOnly;
        // Wipe is refused here too, not just in upload_sites.php's own check — a batch-
        // wide wipe should never be one unchecked box away, panel or CLI.
        if (!empty($_POST['wipe'])) {
            if ($uOnly === '') { echo json_encode(['error' => 'Wipe requires "Only this domain" — it never runs against the whole batch.']); break; }
            $uArgs[] = '--wipe';
        }
        echo json_encode(ms_launch_job($batchDir . '/uploads', '__MS_UPLOAD_DONE__', 'An upload is already running.',
            BASE_DIR . '/multisite/upload_sites.php', $uArgs));
        break;

    case 'upload_status':
        $run = ms_job_resolve_run($batchDir . '/uploads', (string) ($_REQUEST['run_id'] ?? ''));
        if (!$run) { echo json_encode(['none' => true]); break; }
        $j = ms_job_read_out($run['path'], '__MS_UPLOAD_DONE__');
        // Progress comes from parsing upload_sites.php's own printed lines — it has no
        // separate machine-readable channel, so the header count and the per-domain
        // ✓/✗ markers ARE the source of truth for "how far along is this".
        //
        // The "file(s) … " prompt and its ✓/✗ result are printed by two separate
        // statements (upload_sites.php prints the prompt, deploy_site() reports the
        // outcome), with nothing guaranteeing they land on the same line — a Force
        // run has deploy_site() log a "~ Force push …" warning line in between, and
        // a real, fully successful upload would show up here as an unmatched row
        // (counted as a failure below) because \s* cannot cross that non-whitespace
        // text. Match across whatever comes between, not just whitespace.
        $total = 0;
        if (preg_match('/(\d+) ready to upload/', $j['raw'], $m)) $total = (int) $m[1];
        preg_match_all('/file\(s\)\s*…[\s\S]*?(✓|✗)/u', $j['raw'], $mm);
        $marks  = $mm[1] ?? [];
        $ok     = count(array_filter($marks, fn($c) => $c === '✓'));
        $failed = count($marks) - $ok;
        // A row with no ✓/✗ mark at all once the run is actually done (marker
        // present) is exactly as much a failure as an explicit ✗ — without this,
        // 8 of 10 domains never uploaded because the process died could still show
        // a partial bar with "0 failed" and no error at all.
        if ($j['done'] && $total > count($marks)) $failed += ($total - count($marks));
        echo json_encode([
            'run_id'    => $run['run_id'],
            'done'      => $j['done'],
            'exit'      => $j['exit'],
            'dead'      => $j['dead'],
            'total'     => $total,
            'processed' => count($marks),
            'ok'        => $ok,
            'failed'    => $failed,
            'log'       => $j['log'],
        ]);
        break;

    /* What is generated and waiting, so the upload panel can say so before you press. */
    case 'built':
        $rows = ms_parse_csv($paramsPath)['rows'] ?? [];
        $built = ms_batch_built($masterId, $batchId);
        $n = ['ready' => 0, 'no_build' => 0, 'no_creds' => 0];
        foreach ($rows as $r) {
            $d = strtolower(trim((string) ($r['domain'] ?? ''))); if ($d === '') continue;
            // Must match ms_batch_output_dir()'s own derivation (ms_domain_slug()).
            $slug = ms_domain_slug($d);
            if (!isset($built[$slug]))                          { $n['no_build']++; continue; }
            if (trim((string) ($r['ftp_host'] ?? '')) === ''
                || trim((string) ($r['ftp_user'] ?? '')) === '') { $n['no_creds']++; continue; }
            $n['ready']++;
        }
        echo json_encode($n + ['total' => count($rows)]);
        break;

    // The target list's domains, for the "Only this domain"/"Only these domains" pickers
    // on Generate/Upload — so naming a domain to override the live-skip is a select, not
    // remembering to type it exactly right. 'live' rides along so the picker can flag
    // which ones actually need to be named to be touched at all.
    case 'domains':
        require_once __DIR__ . '/infra/lib/state.php';
        $rows = ms_parse_csv($paramsPath)['rows'] ?? [];
        $out = [];
        foreach ($rows as $r) {
            $d = trim((string) ($r['domain'] ?? '')); if ($d === '') continue;
            $rec = infra_state_get_domain($d);
            $out[] = ['domain' => $d, 'live' => ($rec && ($rec['status'] ?? '') === 'live')];
        }
        echo json_encode(['domains' => $out]);
        break;

    /* Phase 6 — go live. Wraps the Infra console's own per-domain pipeline
     * (admin/infra/lib/pipeline.php / golive.php) rather than re-implementing any
     * Cloudflare or registrar logic here — the "batch" tag written by create_hosts.php
     * is what lets infra_pipeline_rows() find exactly this batch's domains. These
     * actions call the pipeline library directly (not admin/infra/actions/pipeline_golive.php,
     * which is built to redirect back to the Bulk tab's own page) and ride this file's
     * own CSRF gate above, same as every other POST action here. */
    /* Rollout — the simple view (admin/rollout.php). Thin calls into the core modules:
     * infra/lib/fleet_view.php (status rows), golive.php (schedule/unschedule — the same
     * scheduler golive_schedule below uses), fleet_settings.php (go-live time, CF cap). */
    case 'rollout_rows':
        require_once __DIR__ . '/infra/lib/fleet_view.php';
        require_once __DIR__ . '/infra/lib/fleet_settings.php';
        require_once __DIR__ . '/infra/lib/state.php';
        require_once __DIR__ . '/infra/lib/cf_alloc.php';
        require_once __DIR__ . '/../includes/multisite/geocode.php';
        $rtTargets = ms_parse_csv($paramsPath)['rows'] ?? [];
        $rtCity = []; $rtHosted = []; $rtPhone = []; $rtOther = []; $rtCityKey = []; $rtLine = []; $rtN = [];
        $rtCount = 0;
        foreach ($rtTargets as $t) {
            $rtDom = strtolower(trim((string) ($t['domain'] ?? '')));
            if ($rtDom === '') continue;
            // Two different numbers, both real: $rtN is plain domain count (1 for the
            // first domain, matching "how many domains do I have") — the main visible
            // number. $rtLine is the exact params.csv line (header counts as line 1, so
            // it's always one ahead) — kept as a secondary reference because it's the
            // same number build/upload/create-host job logs print (e.g. "SKIP (invalid)
            // line 74 ..."), so a log line can still be traced straight to a row.
            $rtN[$rtDom]      = ++$rtCount;
            $rtLine[$rtDom]   = (int) ($t['_line'] ?? 0);
            $rtCity[$rtDom]   = trim(($t['city'] ?? '') . (($t['SS'] ?? '') !== '' ? ', ' . $t['SS'] : ''));
            $rtHosted[$rtDom] = trim((string) ($t['ftp_host'] ?? '')) !== '' && trim((string) ($t['ftp_user'] ?? '')) !== '';
            $rtPhone[$rtDom]  = trim((string) ($t['phone'] ?? ''));
            // Business is city/state's natural companion field in params.csv — city and
            // state are already their own column (the City column already appends SS),
            // so this is whatever else identifies the row without repeating that.
            $rtOther[$rtDom]  = trim((string) ($t['business'] ?? ''));
            // Same city|SS match key research.php/geocode.php already use against cities.json.
            $rtCityKey[$rtDom] = strtolower(trim((string) ($t['city'] ?? ''))) . '|' . strtolower(trim((string) ($t['SS'] ?? '')));
        }
        // Research status/date lives per CITY (cities.json), not per domain — several
        // domains in a batch can share one city. "_researched" is the flag generate.py
        // sets; the newest of the per-source *_fetched_at dates is the closest thing to
        // a single "when" (there's no one unified research timestamp field).
        $rtCities = json_decode((string) @file_get_contents(BASE_DIR . '/sites/' . $masterId . '/data/cities.json'), true) ?: [];
        $rtCityResearch = [];
        $rtCityPop = []; $rtCityNM = [];
        foreach ($rtCities as $c) {
            if (!is_array($c)) continue;
            $key = strtolower(trim((string) ($c['city'] ?? ''))) . '|' . strtolower(trim((string) ($c['SS'] ?? '')));
            $dates = array_filter([$c['noaa_fetched_at'] ?? '', $c['figures_fetched_at'] ?? '',
                                    $c['flood_fetched_at'] ?? '', $c['acs_fetched_at'] ?? '']);
            $rtCityResearch[$key] = ['researched' => !empty($c['_researched']), 'at' => $dates ? max($dates) : ''];
            $rtCityPop[$key] = $c['population'] ?? null;
            $lat = (float) ($c['lat'] ?? 0); $lng = (float) ($c['lng'] ?? 0);
            if ($lat !== 0.0 && $lng !== 0.0) {
                $nm = ms_nearest_major_city($lat, $lng, (string) ($c['city'] ?? ''), (string) ($c['SS'] ?? ''));
                if ($nm !== null) $rtCityNM[$key] = $nm['city'] . ', ' . $nm['SS'] . ' (' . $nm['miles'] . ' mi)';
            }
        }
        $rtRows = infra_fleet_view_rows(array_keys($rtCity));
        // Which position (1st/2nd/3rd/4th) a domain's assigned CF account sits at on its
        // own box — same ordering rollout_set_cf_slot's dropdown uses
        // (infra_cf_accounts_for_server()), computed once per box and reused per row.
        $rtStateAll   = infra_state_all_domains();
        $rtSlotByBox  = [];
        foreach ($rtRows as &$rr) {
            $rr['n']     = $rtN[$rr['domain']] ?? 0;
            $rr['line']  = $rtLine[$rr['domain']] ?? 0;
            $rr['city']  = $rtCity[$rr['domain']] ?? '';
            $rr['phone'] = $rtPhone[$rr['domain']] ?? '';
            $rr['other'] = $rtOther[$rr['domain']] ?? '';
            $rr['pop']     = $rtCityPop[$rtCityKey[$rr['domain']] ?? ''] ?? null;
            $rr['nm_city'] = $rtCityNM[$rtCityKey[$rr['domain']] ?? ''] ?? '';
            $rtRec = $rtStateAll[$rr['domain']] ?? null;
            $rtSid = (string) ($rtRec['server_id'] ?? '');
            $rtAid = (string) ($rtRec['cf_account_id'] ?? '');
            $rr['cf_slot'] = null;
            if ($rtSid !== '' && $rtAid !== '') {
                if (!array_key_exists($rtSid, $rtSlotByBox)) $rtSlotByBox[$rtSid] = infra_cf_accounts_for_server($rtSid);
                foreach ($rtSlotByBox[$rtSid] as $rtIdx => $rtAcct) {
                    if ((string) ($rtAcct['id'] ?? '') === $rtAid) { $rr['cf_slot'] = $rtIdx + 1; break; }
                }
            }
            $rtRes = $rtCityResearch[$rtCityKey[$rr['domain']] ?? ''] ?? ['researched' => false, 'at' => ''];
            $rr['steps']['research'] = $rtRes['researched'] ? INFRA_STEP_OK : '';
            $rr['research_at'] = $rtRes['at'];
            // Override the generic fleet-wide host check with THIS BATCH's own target
            // list. infra_fleet_view_rows()'s 'host' answers "does a vhost exist
            // anywhere in the fleet" (what the Bulk grid and Detailed go-live card both
            // need) — but Upload reads credentials from params.csv, a separate copy
            // that create_hosts.php writes in. A domain can have a real host from an
            // earlier, unrelated provisioning run and still show blank credentials
            // here, which is exactly what made Upload fail while this column read
            // "done". This column means "ready for Upload", so it has to check the
            // thing Upload itself checks, not the fleet-wide fact.
            $rr['steps']['host'] = !empty($rtHosted[$rr['domain']]) ? INFRA_STEP_OK : '';
            // Keep the detail popup telling the same story as the dot — otherwise it'd
            // show the fleet-wide "ok" right next to a dot that says the opposite.
            $rr['detail']['host'] = ['state' => $rr['steps']['host'],
                'note' => $rr['steps']['host'] === INFRA_STEP_OK
                    ? 'FTP credentials present in this batch\'s target list'
                    : 'no FTP credentials in this batch\'s target list yet — run Create host',
                'at' => 0];
        }
        unset($rr);
        echo json_encode(['rows' => $rtRows, 'settings' => infra_fleet_settings(), 'batch' => $masterId . '/' . $batchId,
                          'today' => infra_today(), 'tomorrow' => date('Y-m-d', strtotime(infra_today() . ' +1 day'))]);
        break;

    case 'rollout_schedule':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/golive.php';
        require_once __DIR__ . '/infra/lib/fleet_settings.php';
        $rtDoms  = json_decode((string) ($_POST['domains'] ?? '[]'), true);
        $rtStart = trim((string) ($_POST['start'] ?? ''));
        if (!is_array($rtDoms) || !$rtDoms) { echo json_encode(['error' => 'Tick at least one domain.']); break; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rtStart) || $rtStart < infra_today()) { echo json_encode(['error' => 'Pick a start date from today on.']); break; }
        echo json_encode(infra_golive_schedule((int) ($_POST['per_day'] ?? 5), $rtStart, [
            'batch' => $masterId . '/' . $batchId, 'gate' => true, 'domains' => $rtDoms, 'continue' => true,
            'time'       => infra_fleet_settings()['golive_time'],
            'start_time' => trim((string) ($_POST['start_time'] ?? '')),
            'interval'   => (int) ($_POST['interval'] ?? 0),
        ]));
        break;

    case 'rollout_unschedule':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/golive.php';
        $rtDoms = json_decode((string) ($_POST['domains'] ?? '[]'), true);
        if (!is_array($rtDoms) || !$rtDoms) { echo json_encode(['error' => 'Tick at least one domain.']); break; }
        echo json_encode(infra_golive_unschedule($rtDoms, $masterId . '/' . $batchId));
        break;

    // Release the ticked domains right now — the exact same call the go-live cron and
    // the Detailed view's Go Live button make (infra_golive_release() under the same
    // infra_pipeline_lock(), so this can never race either of them touching the same
    // domain). No new release logic here; this is only a UI for the existing one.
    case 'rollout_golive_now':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/golive.php';
        require_once __DIR__ . '/infra/lib/pipeline.php';
        require_once __DIR__ . '/infra/lib/cache.php';
        $gnDoms = json_decode((string) ($_POST['domains'] ?? '[]'), true);
        if (!is_array($gnDoms) || !$gnDoms) { echo json_encode(['error' => 'Tick at least one domain.']); break; }
        $gnOk = 0; $gnWhy = []; $gnReleased = [];
        foreach ($gnDoms as $gnD) {
            $gnD = strtolower(trim((string) $gnD));
            $rec = infra_state_get_domain($gnD);
            // Only a domain this batch actually tagged — same ownership check golive_save_date uses.
            if (!$rec || (string) ($rec['batch'] ?? '') !== ($masterId . '/' . $batchId)) {
                $gnWhy[] = [$gnD, 'not a domain in this batch']; continue;
            }
            if (($rec['status'] ?? '') === 'live') { $gnWhy[] = [$gnD, 'already live']; continue; }
            $r = infra_pipeline_lock($gnD, 'golive', fn() => infra_golive_release($gnD));
            if (!empty($r['ok'])) { $gnOk++; $gnReleased[] = $gnD; }
            else $gnWhy[] = [$gnD, (string) ($r['message'] ?? 'failed')];
        }
        // Confirm right away whether any of THESE just went live — scoped to only the
        // domains this request released, not infra_golive_refresh_live()'s normal
        // full-fleet sweep (that one's for cron; this is a few domains, not hundreds).
        // Expect 0 here often: DNS propagation and Cloudflare noticing it both take
        // real time, so "released but not confirmed yet" is the common, normal case,
        // not a failure — that's why this is a separate 'confirmed' count, not folded
        // into 'released'.
        $gnConfirmed = 0;
        if ($gnReleased) {
            infra_cache_force(true);
            $gnConfirmed = infra_golive_refresh_live($gnReleased);
        }
        echo json_encode(['released' => $gnOk, 'confirmed' => $gnConfirmed, 'why' => $gnWhy]);
        break;

    // Run selected steps (any mix of Create host / Build / Upload) for the ticked
    // domains as one background job (multisite/build_upload.php — see its own docblock
    // for why a step not selected doesn't count against the job's success).
    case 'rollout_build':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $rtDoms = json_decode((string) ($_POST['domains'] ?? '[]'), true);
        $rtIn = [];
        foreach (ms_parse_csv($paramsPath)['rows'] ?? [] as $t) $rtIn[strtolower(trim((string) ($t['domain'] ?? '')))] = true;
        $rtDoms = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), is_array($rtDoms) ? $rtDoms : []), fn($d) => isset($rtIn[$d])));
        if (!$rtDoms) { echo json_encode(['error' => 'Tick at least one domain from this batch.']); break; }
        // Default true for each — an old client that never sends these (or a hand-made
        // POST) still gets the original "do everything" behavior.
        $rtDo = [];
        foreach (['host', 'build', 'upload'] as $k) if (($_POST['do_' . $k] ?? '1') !== '0') $rtDo[] = $k;
        if (!$rtDo) { echo json_encode(['error' => 'Pick at least one step — Create host, Build, or Upload.']); break; }

        // RESEARCH BEFORE BUILD, and this is the only place it can be caught.
        //
        // A build with no research does not fail. generate.py gets bare city rows, every
        // research-grounded block falls back to generic copy, and the run reports success
        // — see ms_merge_research_into_landing(). So the cost of skipping this check is
        // not an error message, it is a batch of plausible-looking pages that quietly say
        // nothing local. Refuse by default; `allow_unresearched` is there for the case
        // where somebody genuinely wants placeholder copy and has said so.
        if (in_array('build', $rtDo, true) && empty($_POST['allow_unresearched'])) {
            require_once __DIR__ . '/infra/lib/pipeline.php';
            $rtUnres = [];
            foreach ($rtDoms as $d) {
                $c = infra_pipeline_research_cell($d);
                if (($c['state'] ?? '') === INFRA_STEP_TODO) $rtUnres[$d] = $c['note'];
            }
            if ($rtUnres) {
                echo json_encode([
                    // No UI sends allow_unresearched today, so this message must not
                    // promise a "re-submit with build anyway" option that doesn't
                    // exist anywhere to click — direct the operator at the one real
                    // path instead (the Research bar on this same page).
                    'error' => 'No city research for ' . count($rtUnres) . ' of the ' . count($rtDoms)
                             . ' ticked domain(s). Building now would succeed and write generic copy for them.'
                             . ' Tick the same domains in the Research bar above and run that first.',
                    'needs_research' => $rtUnres,
                ]);
                break;
            }
        }
        // Opt-in, unchecked by default — every AI photo slot on a ticked domain gets
        // regenerated from the MASTER's own photo (not from whatever's there now), real
        // OpenAI cost per slot. See ms_generate_ai_images_for_domain()'s $force param.
        $rtForcePhotos = !empty($_POST['force_photos']);
        // Opt-in, one-off — builds with everything but 'visual' skipped (logo/icon/favicon
        // only), without touching this batch's own saved Generate settings. See
        // build_upload.php's --logo-only for the exact skip list.
        $rtLogoOnly = !empty($_POST['logo_only']);
        // Wipe deletes every file already on a domain's remote host before uploading
        // fresh — only safe when this same run also does a full Build (never
        // --logo-only, which skips landing/pagepool and would delete a live domain's
        // real pages without regenerating them). Refused here too, not just by the UI
        // greying the checkbox out and not just by build_upload.php's own check below —
        // a destructive flag must refuse itself at every layer that can reach it.
        // Capped at a handful of EXPLICITLY ticked domains (never "however many happen
        // to be selected"), the same spirit as upload_sites.php's own "--wipe requires
        // --only, never a batch-wide wipe" rule, one level more conservative.
        $rtWipe = !empty($_POST['wipe']);
        // Quality tier for any AI photo generated this run (new or forced) — defaults to
        // 'low' (changed 2026-11-07; was 'medium' before). Validated against the real
        // OpenAI tiers openai_images_estimate_cost() knows how to price
        // (includes/openai_images.php); anything else falls back to 'low' rather than
        // reaching the API with junk.
        $rtImageQuality = (string) ($_POST['image_quality'] ?? 'low');
        if (!in_array($rtImageQuality, ['low', 'medium', 'high'], true)) $rtImageQuality = 'low';
        // Opt-in, one-off — turns off every AI photo category for this run only (no OpenAI
        // call, no cost), without touching this batch's own saved Generate settings. The
        // opposite of force_photos: a slot with no AI photo yet still gets the master's own
        // photo, just run through the normal free per-domain uniqueness pass instead of an
        // OpenAI edit — see build_upload.php for exactly which skip keys this adds.
        $rtSkipAiPhotos = !empty($_POST['skip_ai_photos']);
        if ($rtForcePhotos && $rtSkipAiPhotos) {
            echo json_encode(['error' => 'Force-regenerate photos and Skip AI photos this run are opposites — pick one.']);
            break;
        }
        // Opt-in — turns off the WHOLE Images step (build_upload.php's --skip-images),
        // not just the AI-photo categories skip_ai_photos leaves alone: the cosmetic
        // hero-stamp/crop-jitter/metadata-strip pass, safe to skip since it's
        // deterministic per domain. Used by the row-level Correct & Regenerate button —
        // a phone-number/identity fix has no reason to spend time reprocessing photos.
        // Does NOT touch the upload half, which stays fully normal (incremental by
        // hash) — an earlier version also blocked uploading anything under
        // uploads/media/ here, on the wrong assumption that skipping Images left local
        // photos stale. That broke a real page needing a brand-new photo for the first
        // time (found live 2026-10-27); the normal incremental upload already sends
        // exactly what changed, nothing more needed on top of it.
        $rtSkipImages = !empty($_POST['skip_images']);
        if ($rtForcePhotos && $rtSkipImages) {
            echo json_encode(['error' => 'Force-regenerate photos and Skip images entirely are opposites — pick one.']);
            break;
        }
        if ($rtWipe) {
            if (!in_array('build', $rtDo, true) || !in_array('upload', $rtDo, true) || $rtLogoOnly) {
                echo json_encode(['error' => 'Wipe requires a full Build AND Upload in this same run — turn off "Colors, fonts, logo & favicon only" and make sure both Build and Upload are ticked.']);
                break;
            }
            if (count($rtDoms) > 5) {
                echo json_encode(['error' => 'Wipe is limited to 5 domains at a time — tick fewer, or run it again for the rest.']);
                break;
            }
        }
        $rtArgs = [$masterId, '--batch=' . $batchId, '--only=' . implode(',', $rtDoms), '--do=' . implode(',', $rtDo)];
        if ($rtForcePhotos) $rtArgs[] = '--force-photos';
        if ($rtSkipAiPhotos) $rtArgs[] = '--skip-ai-photos';
        if ($rtSkipImages) $rtArgs[] = '--skip-images';
        if ($rtImageQuality !== 'medium') $rtArgs[] = '--image-quality=' . $rtImageQuality;
        if ($rtLogoOnly) $rtArgs[] = '--logo-only';
        if ($rtWipe) $rtArgs[] = '--wipe';
        // A batch that's already busy QUEUES this instead of refusing it outright —
        // see ms_build_queue_launch_or_queue()'s docblock. Found 2026-10-28: the old
        // flat refusal silently dropped a Correct & Regenerate click three separate
        // times across three sessions whenever it landed while something else in the
        // same batch was still building.
        echo json_encode(ms_build_queue_launch_or_queue($batchDir . '/buildupload', '__MS_BUILDUP_DONE__',
            BASE_DIR . '/multisite/build_upload.php', $rtArgs, $rtDoms));
        break;

    // Poll one domain's build-queue state — queued/running/done/none. Used by the
    // row progress cell while a Correct & Regenerate (or a "Run selected" covering
    // this domain) is sitting queued, before it has a real run_id to poll via
    // rollout_build_status.
    case 'rollout_build_queue_status':
        $bqDom = strtolower(trim((string) ($_GET['domain'] ?? '')));
        if ($bqDom === '') { echo json_encode(['error' => 'domain required.']); break; }
        echo json_encode(ms_build_queue_status_for($batchDir . '/buildupload', '__MS_BUILDUP_DONE__', $bqDom));
        break;

    // Everything currently queued/running for this whole batch, one call — used on
    // page load to resume showing in-flight rows without a request per row.
    case 'rollout_build_queue_list':
        echo json_encode(['entries' => ms_build_queue_list($batchDir . '/buildupload', '__MS_BUILDUP_DONE__')]);
        break;

    // Manually confirm one domain right now instead of waiting for the hourly go-live
    // cron — a click on "Switching DNS". Scoped to this one domain (infra_golive_refresh_live()'s
    // $only param, added for rollout_golive_now) so it costs the same ~10s as the cron's
    // own per-domain cost, not a full-fleet sweep.
    case 'rollout_confirm_live':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/golive.php';
        require_once __DIR__ . '/infra/lib/cache.php';
        $clDom = strtolower(trim((string) ($_POST['domain'] ?? '')));
        $rec = infra_state_get_domain($clDom);
        if (!$rec || (string) ($rec['batch'] ?? '') !== ($masterId . '/' . $batchId)) {
            echo json_encode(['error' => 'Not a domain in this batch.']); break;
        }
        infra_cache_force(true);
        // Judge success from the actual resulting status, not the return count — the
        // count can under-report if something else (the hourly cron, a concurrent
        // click) wrote 'live' for this same domain in the same window; the record
        // itself is always the truth regardless of who got credit for the write.
        infra_golive_refresh_live([$clDom]);
        $rec = infra_state_get_domain($clDom);
        echo json_encode(['confirmed' => ($rec['status'] ?? '') === 'live', 'status' => (string) ($rec['status'] ?? '')]);
        break;

    // One domain's most recent build cost — looked up on demand (info popup only),
    // not joined into rollout_rows for every row on every load: scanning every run.json
    // in the batch is cheap for one domain but would multiply by row count otherwise.
    case 'rollout_last_cost':
        $lcDom = strtolower(trim((string) ($_GET['domain'] ?? '')));
        $lcIn = [];
        foreach (ms_parse_csv($paramsPath)['rows'] ?? [] as $t) $lcIn[strtolower(trim((string) ($t['domain'] ?? '')))] = true;
        if ($lcDom === '' || !isset($lcIn[$lcDom])) { echo json_encode(['error' => 'Not a domain in this batch.']); break; }
        $lcFiles = glob($runsDir . '/*.json') ?: [];
        rsort($lcFiles); // run_id is time-prefixed, so lexicographic desc = newest first
        $lcCost = null; $lcAt = '';
        foreach ($lcFiles as $lcFile) {
            $lcRun = json_decode((string) @file_get_contents($lcFile), true);
            if (!is_array($lcRun)) continue;
            foreach (($lcRun['results'] ?? []) as $lcR) {
                if (strtolower((string) ($lcR['domain'] ?? '')) === $lcDom && isset($lcR['cost'])) {
                    $lcCost = (float) $lcR['cost']; $lcAt = (string) ($lcRun['finished_at'] ?? '');
                    break 2;
                }
            }
        }
        echo json_encode(['cost' => $lcCost, 'at' => $lcAt]);
        break;

    case 'rollout_build_status':
        $rtRun = ms_job_resolve_run($batchDir . '/buildupload', (string) ($_GET['run_id'] ?? ''));
        if (!$rtRun) { echo json_encode(['none' => true]); break; }
        $rtOut = ms_job_read_out($rtRun['path'], '__MS_BUILDUP_DONE__');

        // The job's own "== N/4 ..." headings (build_upload.php) are the simplest
        // possible macro-progress readout — no need to re-parse anything for this part.
        $rtStageLabels = [1 => 'Create host', 2 => 'Build', 3 => 'Upload', 4 => 'Check Built & Uploaded'];
        $rtStage = 0;
        if (preg_match_all('/^== (\d)\/4 /m', $rtOut['log'], $rtSm)) $rtStage = (int) end($rtSm[1]);

        // While stage 2 (Build) is running, the sub-run it launched (run_campaign.php)
        // writes its OWN run.json live, per domain, with the exact step build_one.php is
        // on right now — the same data the Detailed view's progress already reads (see
        // includes/multisite/steps.php). Surfacing it here too turns stage 2 — which
        // can run for minutes with nothing else printed — from a silent wait into
        // "building X — step 6 of 8: Images". Stage 1 (Create host) has no such sub-run;
        // its own per-domain lines are already in the raw log tail below, so this simply
        // finds no RUN_ID yet and leaves $rtDetail blank while stage 1 is in progress.
        $rtDetail = '';
        if ($rtStage <= 2 && !$rtOut['done'] && preg_match('/^RUN_ID=(\S+)/m', $rtOut['log'], $rtIdM)) {
            require_once __DIR__ . '/../includes/multisite/steps.php';
            $rtSub = ms_read_run($runsDir . '/' . $rtIdM[1] . '.json');
            if ($rtSub) {
                $rtKeys    = ms_step_keys();
                // Last key is 'deploy' — never reached here, build_upload.php always
                // runs this sub-run with --no-deploy and uploads separately in stage 2.
                $rtStepMax = count($rtKeys) - 1;
                $rtResults = $rtSub['results'] ?? [];
                $rtRunning = array_values(array_filter($rtResults, fn($r) => ($r['status'] ?? '') === 'running'));
                $rtDoneN   = count($rtResults) - count($rtRunning);
                if (count($rtRunning) === 1) {
                    $idx = array_search($rtRunning[0]['step'] ?? '', $rtKeys, true);
                    $rtDetail = 'Building ' . $rtRunning[0]['domain'] . ' — step '
                              . ($idx !== false ? ($idx + 1) . ' of ' . $rtStepMax . ': ' . ms_step_label($rtRunning[0]['step']) : '…');
                } elseif ($rtResults) {
                    $rtDetail = 'Building — ' . $rtDoneN . ' of ' . count($rtResults) . ' done';
                }
            }
        }

        echo json_encode(['run_id' => $rtRun['run_id'], 'done' => $rtOut['done'], 'exit' => $rtOut['exit'],
                          'dead' => $rtOut['dead'],
                          'stage' => $rtStage, 'stage_total' => 4, 'stage_label' => $rtStageLabels[$rtStage] ?? '',
                          'detail' => $rtDetail,
                          'log' => implode("\n", array_slice(explode("\n", $rtOut['log']), -40))]);
        break;

    // Bulk "put the Nth account on this box onto every ticked domain" — a human override
    // of infra_cf_account_for_server()'s first-open pick, one domain at a time under the
    // hood (infra_cf_account_at_slot(), infra/lib/cf_alloc.php) because a batch's domains
    // can sit on different boxes, so "2nd" means a different literal account per box.
    case 'rollout_set_cf_slot':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/state.php';
        require_once __DIR__ . '/infra/lib/cf_alloc.php';
        $csDoms = json_decode((string) ($_POST['domains'] ?? '[]'), true);
        $csSlot = (int) ($_POST['slot'] ?? 0);
        $csIn = [];
        foreach (ms_parse_csv($paramsPath)['rows'] ?? [] as $t) $csIn[strtolower(trim((string) ($t['domain'] ?? '')))] = true;
        $csDoms = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), is_array($csDoms) ? $csDoms : []), fn($d) => isset($csIn[$d])));
        if (!$csDoms) { echo json_encode(['error' => 'Tick at least one domain from this batch.']); break; }
        $csSet = 0; $csCleared = 0; $csWhy = [];
        foreach ($csDoms as $d) {
            $rec = infra_state_get_domain($d);
            if (!$rec) { $csWhy[] = [$d, 'not in fleet state']; continue; }
            if ((string) ($rec['cf_zone_id'] ?? '') !== '') { $csWhy[] = [$d, 'zone already created — locked to its account']; continue; }
            $sid = (string) ($rec['server_id'] ?? '');
            if ($sid === '') { $csWhy[] = [$d, 'no box assigned yet']; continue; }
            if ($csSlot <= 0) {
                infra_state_upsert_domain(['domain' => $d, 'cf_account_id' => '']);
                $csCleared++; continue;
            }
            $acct = infra_cf_account_at_slot($sid, $csSlot);
            if (!$acct) {
                infra_state_upsert_domain(['domain' => $d, 'cf_account_id' => '']);
                $csCleared++; $csWhy[] = [$d, 'its box has no account in that slot — cleared'];
                continue;
            }
            infra_state_upsert_domain(['domain' => $d, 'cf_account_id' => (string) $acct['id']]);
            $csSet++;
        }
        echo json_encode(['set' => $csSet, 'cleared' => $csCleared, 'why' => $csWhy]);
        break;

    // Bulk "create the zone now" for the ticked domains — the same per-domain 'zone' step
    // the Detailed view's Go Live card runs one at a time, looped here so Rollout's
    // simpler screen does not need that card at all.
    case 'rollout_create_zones':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/pipeline.php';
        $czDoms = json_decode((string) ($_POST['domains'] ?? '[]'), true);
        $czIn = [];
        foreach (ms_parse_csv($paramsPath)['rows'] ?? [] as $t) $czIn[strtolower(trim((string) ($t['domain'] ?? '')))] = true;
        $czDoms = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), is_array($czDoms) ? $czDoms : []), fn($d) => isset($czIn[$d])));
        if (!$czDoms) { echo json_encode(['error' => 'Tick at least one domain from this batch.']); break; }
        set_time_limit(0);
        $czOk = 0; $czWhy = [];
        foreach ($czDoms as $d) {
            $r = infra_pipeline_do('zone', $d, $masterId . '/' . $batchId);
            if (!empty($r['ok'])) $czOk++; else $czWhy[] = [$d, (string) ($r['msg'] ?? 'failed')];
        }
        echo json_encode(['ok' => $czOk, 'why' => $czWhy]);
        break;

    case 'rollout_settings':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/fleet_settings.php';
        echo json_encode(['settings' => infra_fleet_settings_save([
            'golive_time' => (string) ($_POST['golive_time'] ?? ''), 'cf_max_per_account' => (string) ($_POST['cf_max_per_account'] ?? ''),
        ])]);
        break;

    case 'golive_status':
        require_once __DIR__ . '/infra/lib/pipeline.php';
        $tag = $masterId . '/' . $batchId;
        $out = [];
        foreach (infra_pipeline_rows($tag) as $r) {
            $c = $r['cells'];
            $cell = fn(string $k) => ['state' => $c[$k]['state'] ?? '', 'note' => $c[$k]['note'] ?? '', 'at' => (int) ($c[$k]['at'] ?? 0)];
            $rec = infra_state_get_domain($r['domain']) ?: [];
            $out[] = [
                'domain'    => $r['domain'],
                'zone'      => $cell('zone'),
                'golive'    => $cell('golive'),
                'dns'       => $cell('dns'),
                'live'      => $cell('live'),
                // Go Live's own gate reads the Upload cell — surfaced here so the button
                // can explain itself instead of just failing when pressed.
                'upload_ok'    => ($c['upload']['state'] ?? '') === INFRA_STEP_OK,
                'go_live_at'   => (string) ($rec['go_live_at'] ?? ''),
                'go_live_time' => (string) ($rec['go_live_time'] ?? ''),
            ];
        }
        echo json_encode(['rows' => $out]);
        break;

    // One row's own release date/time, set right from the batch card — the same
    // fields Infra → Bulk's per-row date/time inputs write, so either screen can
    // schedule a domain and the other sees it immediately. Kept separate from
    // 'golive_schedule' (the bulk N/day spreader): that one assigns a computed date
    // to every eligible domain in the batch at once and never touches time-of-day;
    // this one is a single domain's own explicit date+time, typed by hand.
    case 'golive_save_date':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/state.php';
        $sDom  = strtolower(trim((string) ($_POST['domain'] ?? '')));
        $sDate = trim((string) ($_POST['date'] ?? ''));
        $sTime = trim((string) ($_POST['time'] ?? ''));
        if ($sDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDate)) { echo json_encode(['error' => 'Invalid date.']); break; }
        // Same "a time only means something paired with a date" rule save_dates uses.
        if ($sDate === '' || !preg_match('/^\d{2}:\d{2}$/', $sTime)) $sTime = '';
        $rec = infra_state_get_domain($sDom);
        // Only a domain this batch actually tagged — a hand-crafted POST must not be
        // able to reach into another batch's (or another master's) domains.
        if (!$rec || (string) ($rec['batch'] ?? '') !== ($masterId . '/' . $batchId)) {
            echo json_encode(['error' => 'Not a domain in this batch.']); break;
        }
        infra_state_upsert_domain(['domain' => $sDom, 'go_live_at' => $sDate, 'go_live_time' => $sTime,
                                   'status' => $sDate === '' ? ($rec['status'] ?: '') : 'queued']);
        echo json_encode(['success' => true]);
        break;

    // One step, one domain: 'zone' (stage/restore the Cloudflare zone) or 'golive'
    // (switch the nameservers — the real public cutover).
    case 'golive_do':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/pipeline.php';
        $gStep = (string) ($_POST['step'] ?? '');
        $gDom  = strtolower(trim((string) ($_POST['domain'] ?? '')));
        if (!in_array($gStep, ['zone', 'golive'], true)) { echo json_encode(['error' => 'Unknown step.']); break; }
        if ($gDom === '') { echo json_encode(['error' => 'Missing domain.']); break; }
        set_time_limit(0);
        echo json_encode(infra_pipeline_do($gStep, $gDom, $masterId . '/' . $batchId));
        break;

    // Spread this batch's not-yet-live domains into daily releases (N/day from a
    // start date) for the nightly cron to pick up — the one thing card 6 could not
    // do without leaving for the Bulk tab's pipeline grid, which has had this
    // since the grid was built. Same underlying call, same gate.
    case 'golive_schedule':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/golive.php';
        $gPerDay = max(1, (int) ($_POST['per_day'] ?? 10));
        $gStart  = trim((string) ($_POST['start_date'] ?? ''));
        $r = infra_golive_schedule($gPerDay, $gStart, ['batch' => $masterId . '/' . $batchId, 'gate' => true]);
        echo json_encode($r);
        break;

    // The same step for every row in this batch that still needs it — the "▶ run
    // all" header buttons. Greens are skipped; safe (and how you resume) to press twice.
    //
    // Detached like create_hosts/upload, not run in-request: this can mean a registrar
    // NS-switch call per domain, and a slow registrar or a proxy timeout used to be able
    // to kill the whole batch mid-run with no record of which domains it got through —
    // the one bulk action on this page that still had that gap.
    case 'golive_run':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $gStep = (string) ($_POST['step'] ?? '');
        if (!in_array($gStep, ['zone', 'golive'], true)) { echo json_encode(['error' => 'Unknown step.']); break; }
        echo json_encode(ms_launch_job($batchDir . '/golive', '__MS_GOLIVE_DONE__', 'A "run all" for this batch is already in progress.',
            BASE_DIR . '/multisite/golive_run.php', [$masterId, '--batch=' . $batchId, '--step=' . $gStep]));
        break;

    case 'golive_run_status':
        $run = ms_job_resolve_run($batchDir . '/golive', (string) ($_REQUEST['run_id'] ?? ''));
        if (!$run) { echo json_encode(['none' => true]); break; }
        $j = ms_job_read_out($run['path'], '__MS_GOLIVE_DONE__');
        // One line per domain, printed by golive_run.php as it goes: "  ✓ domain msg",
        // "  ✗ domain msg", or "  ⧗ domain msg" (blocked on an earlier step) — parsed
        // here so a partial or crashed run still shows exactly which domains it reached
        // and which of those failed, not just a final count that never arrives.
        preg_match_all('/^ {2}(✓|✗|⧗) (\S+)/mu', $j['raw'], $mm, PREG_SET_ORDER);
        $failedDomains = [];
        foreach ($mm as $m) if ($m[1] !== '✓') $failedDomains[] = $m[2];
        echo json_encode([
            'run_id'         => $run['run_id'],
            'done'           => $j['done'],
            'exit'           => $j['exit'],
            'dead'           => $j['dead'],
            'processed'      => count($mm),
            'failed_domains' => $failedDomains,
            'log'            => $j['log'],
        ]);
        break;

    // "Take offline" — removes the domain's Cloudflare A record (fast, and does not
    // touch nameservers), so a live site can be pulled back without hours of DNS
    // propagation. Re-running the zone step above restores the same record.
    case 'golive_offline':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/golive.php';
        require_once __DIR__ . '/infra/lib/pipeline.php';
        $gDom = strtolower(trim((string) ($_POST['domain'] ?? '')));
        if ($gDom === '') { echo json_encode(['error' => 'Missing domain.']); break; }
        set_time_limit(0);
        // Locked against the 'zone' step — take-offline and Create zone both write
        // the same Cloudflare A record, and this was the one golive_* mutation left
        // unlocked when the others were closed (v58): a near-simultaneous click of
        // both on the same domain could interleave delete-then-create in either order.
        echo json_encode(infra_pipeline_lock($gDom, 'zone', fn() => infra_golive_take_offline($gDom)));
        break;

    // Re-check one cell without acting — the per-column ↻, mainly for 'live' since
    // nothing else writes that cell on its own. Still a real state-mutating write
    // (infra_pipeline_refresh persists the fresh check to domain_step), so this needs
    // the same POST-required guard every sibling golive_* action has above — without
    // it, this was the one action here that never reached the file's CSRF check
    // (which only fires on POST), reachable via a plain GET/CSRF-forgeable request.
    case 'golive_refresh':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/pipeline.php';
        $gStep = (string) ($_POST['step'] ?? 'live');
        $gDom  = strtolower(trim((string) ($_POST['domain'] ?? '')));
        if (!in_array($gStep, infra_pipeline_step_keys(), true)) { echo json_encode(['error' => 'Unknown step.']); break; }
        set_time_limit(0);
        // The 'zone' cell reads infra_cf_zone_index(), a cached fleet-wide Cloudflare
        // sweep — without forcing it fresh here, a manual "check now" on this one
        // domain kept reporting the cached answer and the button's "0s ago" timestamp
        // was true of the CHECK, not of what it found. 'live' never had this problem
        // (infra_site_check_run() is a real per-domain HTTP request, no cache to
        // bypass) which is why the bug stayed invisible until 'zone' got a refresh
        // button too. Same bracketing infra_pipeline_do() already uses around its own
        // post-action refresh.
        require_once __DIR__ . '/infra/lib/cache.php';
        infra_cache_force(true);
        $result = infra_pipeline_refresh($gStep, $masterId . '/' . $batchId, $gDom);
        infra_cache_force(false);
        echo json_encode($result);
        break;

    case 'create_hosts_status':
        $run = ms_job_resolve_run($batchDir . '/hosts', (string) ($_REQUEST['run_id'] ?? ''));
        if (!$run) { echo json_encode(['none' => true]); break; }
        $j = ms_job_read_out($run['path'], '__MS_HOSTS_DONE__');
        echo json_encode(['run_id' => $run['run_id'], 'done' => $j['done'], 'exit' => $j['exit'],
                          'dead' => $j['dead'], 'log' => $j['log']]);
        break;

    case 'save_servers':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $plan = json_decode((string) ($_POST['plan'] ?? '[]'), true);
        if (!is_array($plan)) { echo json_encode(['error' => 'Bad plan.']); break; }
        echo json_encode(ms_save_batch_servers($masterId, $batchId, $plan));
        break;

    // Research completeness — read-only, synchronous, no API key and no cost, so it needs
    // none of the detached-job machinery the research/run steps use. GET: the CSRF guard
    // above only covers POST, and this writes nothing.
    //
    // generate.py owns the field list (research_fields() assembles it at runtime from the
    // niche's charts, the installed plugins and the brief), which is exactly why this
    // shells out instead of counting fields in PHP — a second copy of that list would
    // drift the moment anyone adds a chart.
    case 'research_report':
        $siteDir = BASE_DIR . '/sites/' . $masterId;
        if (!is_dir($siteDir . '/data')) {
            echo json_encode(['error' => 'No data directory for ' . $masterId]);
            break;
        }
        $cmd = 'python3 ' . escapeshellarg(BASE_DIR . '/generate.py')
             . ' --site-dir ' . escapeshellarg($siteDir)
             . ' --research-report 2>&1';
        $out = (string) shell_exec($cmd);
        echo json_encode(['ok' => trim($out) !== '', 'output' => $out, 'master' => $masterId]);
        break;

    case 'status':
        if (!is_file($paramsPath)) { echo json_encode(['stored' => false]); break; }
        $parsed = ms_parse_csv($paramsPath);
        if ($parsed['error']) { echo json_encode(['stored' => true, 'error' => $parsed['error']]); break; }
        $v = ms_validate_rows($parsed['rows'], $parsed['header']);
        echo json_encode(['stored' => true] + ms_validation_payload($v));
        break;

    // "Preview test" (card 1) — stores the same one-row placeholder already used by
    // preview_titles, so a batch can go 1 → 4 → view with no real business data typed
    // in. Same parse/validate/store path as upload_csv, so it can't drift from it.
    case 'load_test_csv':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $cols = ['domain', 'business', 'phone', 'tel', 'email', 'address', 'city', 'state', 'SS', 'zip',
                 'lat', 'lng', 'rating', 'review_count', 'analytics_id', 'logo',
                 'ftp_host', 'ftp_port', 'ftp_user', 'ftp_pass', 'ftp_path', 'ftp_passive',
                 'landing_cities', 'gsc_verification', 'theme_preset', 'ftp_protocol'];
        $testRow = [
            'domain' => 'example-city.com', 'business' => 'Example City Pros',
            'phone' => '214-555-0100', 'tel' => '+12145550100', 'email' => 'info@example-city.com',
            'address' => '100 Main St, Suite 400', 'city' => 'Dallas', 'state' => 'Texas', 'SS' => 'TX',
            'zip' => '75201', 'lat' => '32.7767', 'lng' => '-96.7970', 'rating' => '4.8', 'review_count' => '126',
        ];
        // One city only, deliberately — landing_cities stays blank. An earlier version
        // paired Dallas (primary) with the master's own unrelated city as landing_cities,
        // meant to prove one city's data can't leak into another's. It worked, but the
        // result made no business sense (a Dallas company "serving" a city 150 miles away)
        // and the second city wasn't reachable from nav anyway — every test session ended
        // up confused about a page nobody could find a reason for. A single city is what
        // someone actually looks at when they click through the site.
        $tmp = tempnam(sys_get_temp_dir(), 'mstestcsv');
        ms_write_csv($tmp, $cols, [$testRow]);

        $parsed = ms_parse_csv($tmp);
        @unlink($tmp);
        if ($parsed['error']) { echo json_encode(['error' => 'CSV error: ' . $parsed['error']]); break; }
        $v = ms_validate_rows($parsed['rows'], $parsed['header']);

        $stored = false;
        if ($v['error'] === 0 && count($v['rows']) > 0) {
            $rehydrated = tempnam(sys_get_temp_dir(), 'mstestcsv2');
            ms_write_csv($rehydrated, $parsed['header'], $parsed['rows']);
            ms_store_params_csv($batchDir, $rehydrated);
            @unlink($rehydrated);
            $stored = true;
        }
        echo json_encode(['stored' => $stored, 'filename' => 'preview-test.csv'] + ms_validation_payload($v));
        break;

    // Read the stored test-server FTP config. Password never leaves the server —
    // only whether one is set, same pattern as the target-list CSV's __KEEP__ mask.
    case 'test_deploy_get':
        $c = ms_test_deploy_config();
        echo json_encode([
            'ftp_host' => $c['ftp_host'] ?? '', 'ftp_protocol' => $c['ftp_protocol'] ?? 'ftp',
            'ftp_port' => $c['ftp_port'] ?? '', 'ftp_user' => $c['ftp_user'] ?? '',
            'ftp_path' => $c['ftp_path'] ?? '', 'ftp_passive' => $c['ftp_passive'] ?? true,
            'view_url' => $c['view_url'] ?? '', 'has_password' => ($c['ftp_pass'] ?? '') !== '',
        ]);
        break;

    // Save the test-server FTP config. An empty ftp_pass means "leave the stored
    // password alone" — the form never carries the real one back down to fill in.
    case 'test_deploy_save':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $existing = ms_test_deploy_config();
        $newPass  = (string) ($_POST['ftp_pass'] ?? '');
        $cfg = [
            'ftp_host'     => trim((string) ($_POST['ftp_host'] ?? '')),
            'ftp_protocol' => (($_POST['ftp_protocol'] ?? 'ftp') === 'sftp') ? 'sftp' : 'ftp',
            'ftp_port'     => trim((string) ($_POST['ftp_port'] ?? '')),
            'ftp_user'     => trim((string) ($_POST['ftp_user'] ?? '')),
            'ftp_pass'     => $newPass !== '' ? $newPass : ($existing['ftp_pass'] ?? ''),
            'ftp_path'     => trim((string) ($_POST['ftp_path'] ?? '')),
            'ftp_passive'  => !empty($_POST['ftp_passive']),
            'view_url'     => sanitize_url((string) ($_POST['view_url'] ?? '')),
        ];
        $ok = @file_put_contents(ms_test_deploy_path(), json_encode($cfg, JSON_PRETTY_PRINT)) !== false;
        if ($ok) @chmod(ms_test_deploy_path(), 0600);
        echo json_encode(['ok' => $ok, 'has_password' => $cfg['ftp_pass'] !== '']);
        break;

    // Push whatever "4. Generate sites" already built for one domain to the fixed
    // test server — same deploy_site() the real Upload step uses, just pointed at
    // credentials read from disk instead of the target list's ftp_* columns. Always
    // forces a full upload: the slot is reused across totally different sites, so a
    // manifest from the LAST site there would wrongly skip files as "unchanged".
    case 'deploy_test_server':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $domain = trim((string) ($_POST['domain'] ?? ''));
        if ($domain === '') { echo json_encode(['error' => 'No domain given.']); break; }

        $cfg = ms_test_deploy_config();
        if (($cfg['ftp_host'] ?? '') === '' || ($cfg['ftp_user'] ?? '') === '' || ($cfg['ftp_pass'] ?? '') === '') {
            echo json_encode(['error' => 'Test server not configured yet — fill in its FTP details first.']);
            break;
        }

        $outputDir = ms_batch_output_dir($masterId, $batchId, $domain);
        if (!is_dir($outputDir)) {
            echo json_encode(['error' => 'Nothing generated yet for this domain — run "4. Generate sites" first.']);
            break;
        }

        $log = [];
        progress_set_sink(function ($payload) use (&$log) { $log[] = $payload; });
        // Wipe first, always — this target is reused across whatever domain was tested
        // last, so a leftover page from a PAST test (e.g. a city no longer in this
        // build) would otherwise just sit there forever; nothing ever deletes what a
        // plain upload doesn't overwrite. Safe here specifically because this is a
        // disposable, always-overwritten test target, not a real client site — the
        // brief window where it's empty mid-redeploy costs nothing. force=true below
        // already bypasses the manifest, so the wipe doesn't need to clear it too.
        $wipe = ms_wipe_remote($cfg);
        $manifestFile = ms_test_deploy_path() . '.manifest.json';
        $dep = deploy_site($cfg, rtrim($outputDir, '/') . '/', $manifestFile, true);
        progress_set_sink(null);

        echo json_encode(['result' => $dep, 'wipe' => $wipe, 'log' => $log, 'view_url' => $cfg['view_url'] ?? '']);
        break;

    // Upload a CSV → validate → store only if error-free.
    case 'upload_csv':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (empty($_FILES['csv']) || ($_FILES['csv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file($_FILES['csv']['tmp_name'])) {
            echo json_encode(['error' => 'No file uploaded.']); break;
        }
        $tmp = $_FILES['csv']['tmp_name'];
        if (filesize($tmp) > 2 * 1024 * 1024) { echo json_encode(['error' => 'File too large (max 2 MB).']); break; }

        $parsed = ms_parse_csv($tmp);
        if ($parsed['error']) { echo json_encode(['error' => 'CSV error: ' . $parsed['error']]); break; }
        // Swap any masked (__KEEP__) passwords back to the stored real ones before validating.
        $rows = ms_rehydrate_ftp_pass($parsed['rows'], $paramsPath);
        // A city swap with no matching area_code update leaves the OLD city's code
        // behind — see ms_scrub_stale_area_code().
        $rows = ms_scrub_stale_area_code($rows, $paramsPath);
        $v = ms_validate_rows($rows, $parsed['header']);

        $stored = false;
        $liveDropped = [];
        if ($v['error'] === 0 && count($v['rows']) > 0) {
            // A re-upload REPLACES the whole target list — a domain simply absent from
            // this file just disappears from the batch, business data and all, with no
            // diff shown. Harmless for a staged/never-built row, but silently dropping a
            // domain fleet.db knows is LIVE is the same class of gap #2/#4 already closed
            // for Generate/Upload/Danger-Zone. Blocked unless explicitly confirmed.
            if (is_file($paramsPath)) {
                $old = ms_parse_csv($paramsPath);
                if (!$old['error']) {
                    $newDomains = array_map(fn($r) => strtolower(trim((string) ($r['domain'] ?? ''))), $v['rows']);
                    $oldDomains = array_map(fn($r) => strtolower(trim((string) ($r['domain'] ?? ''))), $old['rows']);
                    $dropped = array_diff(array_filter($oldDomains), $newDomains);
                    if ($dropped) {
                        require_once __DIR__ . '/infra/lib/state.php';
                        foreach ($dropped as $dom) {
                            $rec = infra_state_get_domain($dom);
                            if ($rec && ($rec['status'] ?? '') === 'live') $liveDropped[] = $dom;
                        }
                    }
                }
            }
            $confirmDropLive = !empty($_POST['confirm_drop_live']);
            if ($liveDropped && !$confirmDropLive) {
                echo json_encode(['stored' => false, 'live_domains_dropped' => $liveDropped,
                    'error' => 'This file would remove ' . count($liveDropped) . ' LIVE domain(s) from this batch: '
                             . implode(', ', $liveDropped) . '. Confirm to proceed anyway.']
                             + ms_validation_payload($v));
                break;
            }
            $rehydrated = tempnam(sys_get_temp_dir(), 'mscsv');
            ms_write_csv($rehydrated, $parsed['header'], $rows);
            ms_store_params_csv($batchDir, $rehydrated);
            @unlink($rehydrated);
            $stored = true;
        }
        echo json_encode(['stored' => $stored, 'filename' => basename($_FILES['csv']['name'] ?? 'upload.csv')] + ms_validation_payload($v));
        break;

    // Download the current stored params.csv with FTP passwords masked (__KEEP__).
    // Re-uploading the file preserves the real passwords (matched by domain).
    case 'download_csv':
        if (!is_file($paramsPath)) { http_response_code(404); echo json_encode(['error' => 'No params.csv stored — upload it first.']); break; }
        $parsed = ms_parse_csv($paramsPath);
        if ($parsed['error']) { http_response_code(400); echo json_encode(['error' => $parsed['error']]); break; }
        header_remove('Content-Type');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="params-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $masterId) . '.csv"');
        ms_write_csv('php://output', $parsed['header'], ms_mask_ftp_pass($parsed['rows']));
        exit;

    // Verification preview: resolve the MASTER's actual page titles against a sample params
    // row — so the operator sees exactly what the cloned sites will publish. Read-only; the
    // titles live in each page's SEO panel (single source of truth), not here.
    case 'preview_titles':
        // Sample row: first error-free params row, else a placeholder.
        $row = null;
        if (is_file($paramsPath)) {
            $p = ms_parse_csv($paramsPath);
            if (!$p['error']) {
                $v = ms_validate_rows($p['rows'], $p['header']);
                foreach ($v['rows'] as $r) { if (!$r['errors']) { $row = $r['data']; break; } }
            }
        }
        $placeholder = $row === null;
        if ($row === null) $row = ['domain' => 'example-city.com', 'business' => 'Example City Pros', 'city' => 'Dallas', 'SS' => 'TX', 'state' => 'Texas'];

        $mf = ACTIVE_SITE_DIR . '/data/site.json';
        $md = is_file($mf) ? json_decode(file_get_contents($mf), true) : null;
        if (!is_array($md)) { echo json_encode(['error' => 'Could not read the master site.']); break; }

        $resolve = function (array $seo, string $label) use ($row) {
            $raw = trim($seo['seo_title'] ?? '');
            $pk  = trim($seo['primary_keyword'] ?? '');
            return [
                'label'     => $label,
                'has_title' => $raw !== '',
                'resolved'  => $raw !== '' ? ms_render_pattern($raw, $row, $pk) : ('(no title set — will use the site name)'),
            ];
        };

        $titles = [];
        $titles[] = $resolve($md['seo'] ?? [], 'Homepage');
        foreach (($md['pages'] ?? []) as $pg) {
            $label = trim($pg['title'] ?? '') !== '' ? $pg['title'] : ('/' . ($pg['slug'] ?? '?'));
            $titles[] = $resolve($pg['seo'] ?? [], $label);
        }

        echo json_encode(['sample_domain' => $row['domain'] ?? '', 'is_placeholder' => $placeholder, 'titles' => $titles]);
        break;

    // List saved upload versions (last 15), newest first.
    case 'list_versions':
        echo json_encode(['versions' => ms_list_params_versions($batchDir)]);
        break;

    // Download one saved version, FTP masked.
    case 'download_version':
        $id = (string)($_GET['id'] ?? '');
        if (!ms_valid_version_id($id)) { http_response_code(400); echo json_encode(['error' => 'Invalid version id.']); break; }
        $vf = $batchDir . '/params_versions/' . $id . '.csv';
        if (!is_file($vf)) { http_response_code(404); echo json_encode(['error' => 'Version not found.']); break; }
        $parsed = ms_parse_csv($vf);
        header_remove('Content-Type');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="params-' . $id . '.csv"');
        ms_write_csv('php://output', $parsed['header'], ms_mask_ftp_pass($parsed['rows']));
        exit;

    // Restore a saved version as the current params.csv (real passwords, re-validated).
    case 'restore_version':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $id = (string)($_POST['id'] ?? '');
        if (!ms_valid_version_id($id)) { echo json_encode(['error' => 'Invalid version id.']); break; }
        $vf = $batchDir . '/params_versions/' . $id . '.csv';
        if (!is_file($vf)) { echo json_encode(['error' => 'Version not found.']); break; }
        $parsed = ms_parse_csv($vf);
        if ($parsed['error']) { echo json_encode(['error' => $parsed['error']]); break; }
        $v = ms_validate_rows($parsed['rows'], $parsed['header']);
        if ($v['error'] > 0) { echo json_encode(['error' => 'That version has validation errors and was not restored.'] + ms_validation_payload($v)); break; }
        ms_store_params_csv($batchDir, $vf);
        echo json_encode(['restored' => true, 'stored' => true] + ms_validation_payload($v));
        break;

    // Read-only counts for the pre-flight confirmation shown before a run actually
    // starts — how much real work is pending, not whether a step is turned on (the
    // confirmation UI already knows that from its own live checkboxes).
    case 'preflight_summary':
        require_once __DIR__ . '/../includes/multisite/image_ai.php';
        require_once __DIR__ . '/../includes/multisite/steps.php';
        $pfOnly  = trim((string) ($_POST['only'] ?? $_GET['only'] ?? ''));
        $pfLimit = (int) ($_POST['limit'] ?? $_GET['limit'] ?? 0);
        echo json_encode(ms_batch_pending_summary($masterId, $batchId, $pfOnly, $pfLimit));
        break;

    // Launch a batch run as a detached background process.
    case 'run':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (!is_file($paramsPath)) { echo json_encode(['error' => 'No target list stored — upload it first.']); break; }
        $rres = ms_with_launch_lock($runsDir . '/.lock', function () use ($runsDir, $masterId, $batchId) {
            if ($running = ms_active_run($runsDir)) return ['error' => 'This batch is already running.', 'run_id' => $running['run_id'] ?? null];
            $flags = ms_run_flags([
                'jobs' => $_POST['jobs'] ?? 1, 'retries' => $_POST['retries'] ?? 1, 'limit' => $_POST['limit'] ?? 0,
                'no_ai' => !empty($_POST['no_ai']), 'force' => !empty($_POST['force']),
                'skip'  => array_filter(array_map('trim', explode(',', (string) ($_POST['skip'] ?? '')))),
                'no_deploy' => !empty($_POST['no_deploy']),
                'only'  => trim((string) ($_POST['only'] ?? '')),
                'rot_home_top' => $_POST['rot_home_top'] ?? null, 'rot_home_bottom' => $_POST['rot_home_bottom'] ?? null,
                'rot_landing_top' => $_POST['rot_landing_top'] ?? null, 'rot_landing_bottom' => $_POST['rot_landing_bottom'] ?? null,
            ]);
            return ['started' => true, 'run_id' => ms_launch_campaign($masterId, $batchId, $runsDir, $flags)];
        });
        echo json_encode($rres);
        break;

    // Poll the latest run (or a specific run_id) for live progress.
    case 'run_status':
        $rid = $_GET['run_id'] ?? '';
        $file = ($rid !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $rid))
            ? $runsDir . '/' . $rid . '.json'
            : ms_latest_run_file($runsDir);
        $d = $file ? ms_read_run($file) : null;
        // Add each result's folder/manifest slug so the panel's "public preview" link
        // can use the real slug instead of recomputing it client-side in JS — JS has
        // no built-in MD5, and ms_domain_slug() includes one specifically so two
        // distinct domains can't collide onto the same folder (see its docblock).
        if (is_array($d['results'] ?? null)) {
            foreach ($d['results'] as &$r) {
                if (!empty($r['domain'])) $r['slug'] = ms_domain_slug($r['domain']);
            }
            unset($r);
        }
        // Live log tail — the run's raw .out file carries detail no per-domain result
        // captures yet (e.g. the auto-research step, which runs before any domain
        // starts) so the panel has something to show during that otherwise-silent time.
        if ($d && $file) {
            $outFile = preg_replace('/\.json$/', '.out', $file);
            if (is_file($outFile)) {
                $lines = file($outFile, FILE_IGNORE_NEW_LINES) ?: [];
                $d['log_tail'] = implode("\n", array_slice($lines, -20));
            }
        }
        echo json_encode($d ?: ['none' => true]);
        break;

    // List recent runs (history).
    case 'list_runs':
        $files = glob($runsDir . '/*.json') ?: [];
        usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
        $runs = [];
        foreach (array_slice($files, 0, 30) as $f) {
            $d = ms_read_run($f);
            if (!$d) continue;
            $runs[] = [
                'run_id'      => $d['run_id'] ?? basename($f, '.json'),
                'params_version' => $d['params_version'] ?? '',
                'state'       => $d['state'] ?? '?',
                'started_at'  => $d['started_at'] ?? null,
                'finished_at' => $d['finished_at'] ?? null,
                'total'       => $d['total'] ?? 0, 'ok' => $d['ok'] ?? 0, 'failed' => $d['failed'] ?? 0,
                'cost'        => $d['totals']['cost_usd'] ?? 0,
            ];
        }
        echo json_encode(['runs' => $runs]);
        break;

    // Re-run only the failed rows of a past run (carrying its options forward).
    case 'retry_failed':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $rid = $_POST['run_id'] ?? '';
        if ($rid === '' || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $rid)) { echo json_encode(['error' => 'Invalid run id.']); break; }
        $d = ms_read_run($runsDir . '/' . $rid . '.json');
        if (!$d) { echo json_encode(['error' => 'Run not found.']); break; }
        $failed = array_values(array_unique(array_map(fn($r) => $r['domain'], array_filter($d['results'] ?? [], fn($r) => ($r['status'] ?? '') === 'failed'))));
        if (!$failed) { echo json_encode(['error' => 'No failed rows to retry.']); break; }
        $fres = ms_with_launch_lock($runsDir . '/.lock', function () use ($runsDir, $masterId, $batchId, $d, $failed) {
            if ($running = ms_active_run($runsDir)) return ['error' => 'This batch is already running.', 'run_id' => $running['run_id'] ?? null];
            $o = $d['options'] ?? [];
            $o['only'] = $failed;   // scope the new run to just the failed domains
            return ['started' => true, 'run_id' => ms_launch_campaign($masterId, $batchId, $runsDir, ms_run_flags($o)), 'retrying' => count($failed)];
        });
        echo json_encode($fres);
        break;

    // ── Research step (item 1e): seed cities.json from params + niche-aware lookup.
    // Detached (research can be slow / many API calls); poll with research_status.
    case 'research':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (!is_file($paramsPath)) { echo json_encode(['error' => 'No target list stored — upload it first.']); break; }
        $rArgs = [$masterId, '--batch=' . $batchId];
        if (!empty($_POST['dry_run'])) $rArgs[] = '--dry-run';
        if (!empty($_POST['force']))   $rArgs[] = '--force';
        // Optional scope: only these domains' own city + landing_cities — Batch Simple's
        // "Research selected" button sends its ticked rows here so a quick preview/top-up
        // doesn't touch (or, under Force, re-bill) every city in the whole batch. Live
        // domains are skipped outright: the point of this button is grounding content
        // BEFORE go-live, and a live domain's research already ran as part of its build.
        $rSkippedLive = [];
        $rDomainsIn = json_decode((string) ($_POST['domains'] ?? ''), true);
        if (is_array($rDomainsIn) && $rDomainsIn) {
            require_once __DIR__ . '/infra/lib/state.php';
            $rByDomain = ms_rows_by_domain($paramsPath);
            $rCityIds = [];
            foreach ($rDomainsIn as $rDom) {
                $rDom = strtolower(trim((string) $rDom));
                if (!isset($rByDomain[$rDom])) continue;
                $rRec = infra_state_get_domain($rDom);
                if ($rRec && ($rRec['status'] ?? '') === 'live') { $rSkippedLive[] = $rDom; continue; }
                $rCity = trim((string) ($rByDomain[$rDom]['city'] ?? ''));
                $rSS   = trim((string) ($rByDomain[$rDom]['SS'] ?? ''));
                if ($rCity !== '' && $rSS !== '') $rCityIds[slugify("{$rCity}-{$rSS}")] = true;
                // Same "City, ST" ; / newline-separated parsing infra_pipeline_research_index()
                // uses, restated here rather than required for the same self-contained reason.
                foreach (preg_split('/[;\r\n]+/', (string) ($rByDomain[$rDom]['landing_cities'] ?? '')) ?: [] as $rEntry) {
                    $rParts = array_map('trim', explode(',', trim($rEntry)));
                    if (count($rParts) < 2) continue;
                    $rLss   = strtoupper(array_pop($rParts));
                    $rLcity = implode(', ', $rParts);
                    if ($rLcity === '' || !preg_match('/^[A-Z]{2}$/', $rLss)) continue;
                    $rCityIds[slugify("{$rLcity}-{$rLss}")] = true;
                }
            }
            if (!$rCityIds) {
                echo json_encode(['error' => $rSkippedLive
                    ? 'Every selected domain is already live — nothing to research before go-live.'
                    : 'None of the selected domains have a city on file yet.']);
                break;
            }
            $rArgs[] = '--cities=' . implode(',', array_keys($rCityIds));
        }
        $rResult = ms_launch_job($batchDir . '/research', '__MS_RESEARCH_DONE__', 'Research is already running.',
            BASE_DIR . '/multisite/research_cities.php', $rArgs);
        if ($rSkippedLive) $rResult['skipped_live'] = $rSkippedLive;
        echo json_encode($rResult);
        break;

    case 'research_status':
        $run = ms_job_resolve_run($batchDir . '/research', (string) ($_GET['run_id'] ?? ''));
        if (!$run) { echo json_encode(['none' => true]); break; }
        $j = ms_job_read_out($run['path'], '__MS_RESEARCH_DONE__');
        echo json_encode(['output' => $j['log'], 'done' => $j['done'], 'exit' => $j['exit'],
                          'dead' => $j['dead'], 'run_id' => $run['run_id']]);
        break;

    // "Check primary area code" — Batch Simple. Real AI-plus-web-search verification,
    // scoped to ticked rows, same shape as Research selected above. Detached (a real
    // billed call per city not already cached, so this can run for a while); poll
    // with check_area_codes_status. Read-only — never touches params.csv.
    case 'check_area_codes':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        if (!is_file($paramsPath)) { echo json_encode(['error' => 'No target list stored — upload it first.']); break; }
        // Accepts either shape: a JSON-encoded string (Batch Simple's ticked-row Set,
        // like 'research'/'rollout_build' above) or a plain repeated domains[] field
        // (Batch Detailed's msCtmSelected, like every other CTM action in this file).
        $cacDomsIn = $_POST['domains'] ?? [];
        $cacDoms = is_array($cacDomsIn) ? $cacDomsIn : (json_decode((string) $cacDomsIn, true) ?: []);
        $cacDoms = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), is_array($cacDoms) ? $cacDoms : [])));
        if (!$cacDoms) { echo json_encode(['error' => 'Tick at least one domain first.']); break; }
        $cacArgs = [$masterId, '--batch=' . $batchId, '--only=' . implode(',', $cacDoms)];
        echo json_encode(ms_launch_job($batchDir . '/check_area_codes', '__MS_AREACODE_DONE__',
            'An area-code check is already running for this batch.',
            BASE_DIR . '/multisite/check_area_codes.php', $cacArgs));
        break;

    case 'check_area_codes_status':
        $run = ms_job_resolve_run($batchDir . '/check_area_codes', (string) ($_GET['run_id'] ?? ''));
        if (!$run) { echo json_encode(['none' => true]); break; }
        $j = ms_job_read_out($run['path'], '__MS_AREACODE_DONE__');
        $report = null;
        if ($j['done']) {
            $rp = json_decode((string) @file_get_contents($batchDir . '/area_code_check_report.json'), true);
            if (is_array($rp)) $report = $rp;
        }
        echo json_encode(['output' => $j['log'], 'done' => $j['done'], 'exit' => $j['exit'],
                          'dead' => $j['dead'], 'run_id' => $run['run_id'], 'report' => $report]);
        break;

    // Master lint — flag authoring leaks (literal city/state/zip; master-domain URLs).
    case 'lint_master':
        echo json_encode(ms_lint_master($masterId));
        break;

    // Site Final Check — fast, local, file/text-only checks against this master's own
    // template pages. See includes/multisite/content_check.php's docblock for why this is
    // synchronous (no job/poll needed) and why seo_gate isn't wrapped into it.
    case 'content_check_run':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $ccMode = (string) ($_POST['mode'] ?? 'template');
        if (!in_array($ccMode, ['template', 'built', 'live'], true)) $ccMode = 'template';
        $checkedAt = gmdate('Y-m-d H:i:s') . ' UTC';
        // Template mode needs no open batch (it only ever reads the master's own
        // pages/), but built/live mode genuinely can't run without one — the batch is
        // where "first built domain" / "first live domain" comes from.
        if ($ccMode !== 'template' && $batchId === '') {
            echo json_encode(['error' => 'Open a batch first — this mode checks a domain from the open batch\'s target list.']);
            break;
        }
        if ($ccMode === 'built') {
            $run     = cc_run_built($masterId, $batchId);
            $payload = ['checked_at' => $checkedAt, 'domain' => $run['domain'], 'results' => $run['results']];
        } elseif ($ccMode === 'live') {
            $run     = cc_run_live($masterId, $batchId);
            $payload = ['checked_at' => $checkedAt, 'domain' => $run['domain'], 'results' => $run['results']];
        } else {
            $payload = ['checked_at' => $checkedAt, 'domain' => null, 'results' => cc_run($masterId)];
        }
        $payload['checklist_version'] = CC_CHECKLIST_VERSION;
        ms_atomic_write_json(ms_master_dir($masterId) . "/content_check_{$ccMode}.json", $payload);
        echo json_encode($payload);
        break;

    // Last stored report for the requested mode, if any — so reopening the panel shows
    // the last run instead of nothing, same spirit as the fleet-audit cards' stored
    // state. Cached per mode (three separate files) so switching the toggle shows that
    // mode's own last result, not whichever mode happened to run most recently.
    case 'content_check_last':
        $ccMode = (string) ($_REQUEST['mode'] ?? 'template');
        if (!in_array($ccMode, ['template', 'built', 'live'], true)) $ccMode = 'template';
        $cacheFile = ms_master_dir($masterId) . "/content_check_{$ccMode}.json";
        $stored = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
        // A report saved under an older cc_master_checklist() shape (different items/
        // numbering) is worse than no report — it would render with today's labels against
        // yesterday's row count/order. Treat it as if nothing's been run yet rather than
        // show something that looks broken but is just stale.
        if (is_array($stored) && (int) ($stored['checklist_version'] ?? 0) !== CC_CHECKLIST_VERSION) $stored = null;
        echo json_encode(is_array($stored) ? $stored : ['checked_at' => null, 'domain' => null, 'results' => []]);
        break;

    // ── Per-row target-list editing — day-to-day edits without a full CSV round-trip.
    // Every action here reads/writes ONE row via ms_rows_by_domain()/ms_write_rows_by_domain(),
    // never the whole file, so an edit can never silently drop an unrelated row.

    // List the batch's rows with each domain's live/staged/not-started status from
    // fleet.db folded in — the one thing the CSV itself can never know.
    case 'row_list':
        require_once __DIR__ . '/infra/lib/state.php';
        // Page-pool staleness check — see project_page_pool_manifest_lock in memory for
        // why this exists: a domain's page selection locks in on first build and silently
        // ignores every later pool-config change otherwise, with nothing in the panel ever
        // saying so. Read-only (ms_page_pool_status() never writes a manifest), cheap (two
        // small local JSON reads per row, no network/AI calls), so safe to compute on
        // every row_list poll.
        $kwFile = ACTIVE_SITE_DIR . '/data/keyword_map.json';
        $out = [];
        // Keyed by ms_rows_by_key() (domain, or a synthetic per-line key for a row
        // that has no domain yet) so a city-only row is listed and editable too —
        // ms_rows_by_domain() would silently collapse every blank-domain row onto
        // one '' entry instead. A blank-domain row can never be live or have a page
        // pool yet, so those lookups are only done once a real domain exists.
        foreach (ms_rows_by_key($paramsPath) as $key => $r) {
            $dom = strtolower(trim((string) ($r['domain'] ?? '')));
            $rec = $dom !== '' ? infra_state_get_domain($dom) : null;
            unset($r['ftp_pass'], $r['_line']);
            $out[] = [
                'key'        => $key,
                'domain'     => $dom,
                'fields'     => $r,
                'status'     => $rec['status'] ?? '',
                'owned'      => ($rec['owned'] ?? '') === 'yes',
                'pool'       => $dom !== '' ? ms_page_pool_status($masterId, $kwFile, $dom) : null,
            ];
        }
        echo json_encode(['rows' => $out]);
        break;

    // Delete one domain's locked page-pool manifest so the next build recomputes its
    // page selection from current config. Pure cache removal, not a rebuild — the panel
    // chains msLoadRows() to refresh the status, then a human decides when to actually
    // regenerate. See project_page_pool_manifest_lock in memory.
    case 'pool_reset':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $dom = strtolower(trim((string) ($_POST['domain'] ?? '')));
        $byDomain = ms_rows_by_domain($paramsPath);
        if (!isset($byDomain[$dom])) { echo json_encode(['error' => "Not in this batch's target list: {$dom}"]); break; }
        $removed = ms_page_pool_reset($masterId, $dom);
        echo json_encode(['ok' => true, 'removed' => $removed]);
        break;

    // Edit one NON-LIVE row. Refuses a live domain on purpose — row_correct is the
    // only path for a live row's data, and it requires the typed-domain confirm a
    // live site's data deserves.
    case 'row_save':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator below
        require_once __DIR__ . '/infra/lib/state.php';
        // Identified by key, not bare domain — a row with no domain yet (seeded
        // city-only, see ms_rows_by_key()) has no domain to identify it by. Still
        // accepts a plain 'domain' as the key for any older caller/bookmarked flow,
        // since key === domain for any row that already has one.
        $rowKey = trim((string) ($_POST['key'] ?? $_POST['domain'] ?? ''));
        $byKey = ms_rows_by_key($paramsPath);
        if (!isset($byKey[$rowKey])) { echo json_encode(['error' => "Not in this batch's target list: {$rowKey}"]); break; }
        $curDom = strtolower(trim((string) ($byKey[$rowKey]['domain'] ?? '')));
        if ($curDom !== '') {
            $rec = infra_state_get_domain($curDom);
            if ($rec && ($rec['status'] ?? '') === 'live') {
                echo json_encode(['error' => "{$curDom} is LIVE — use Correct & Regenerate for live rows."]);
                break;
            }
        }
        // Domain itself isn't in MS_ROW_EDITABLE_COLS (changing an EXISTING domain
        // is a bigger, separate operation elsewhere) — but a row with no domain yet
        // needs exactly one way to get its first one, so that one case is handled
        // here explicitly: only when the row is currently domain-less, and only
        // after the same format + duplicate checks upload_csv/row_add already apply.
        if ($curDom === '' && array_key_exists('domain', $_POST)) {
            $newDom = strtolower(trim((string) $_POST['domain']));
            if ($newDom !== '') {
                if (!ms_valid_domain($newDom)) { echo json_encode(['error' => "Not saved — invalid domain '{$_POST['domain']}'"]); break; }
                foreach (ms_rows_by_key($paramsPath) as $k => $r) {
                    if ($k === $rowKey) continue;
                    if (strtolower(trim((string) ($r['domain'] ?? ''))) === $newDom) {
                        echo json_encode(['error' => "Not saved — '{$newDom}' is already used by another row in this batch"]);
                        break 2;
                    }
                }
                $byKey[$rowKey]['domain'] = $newDom;
            }
        }
        foreach (MS_ROW_EDITABLE_COLS as $c) if (array_key_exists($c, $_POST)) $byKey[$rowKey][$c] = trim((string) $_POST[$c]);
        $byKey[$rowKey] = ms_scrub_stale_area_code([$byKey[$rowKey]], $paramsPath)[0];
        $rv = ms_validate_rows([$byKey[$rowKey]]);
        // An edit here is filling a row in incrementally, not finishing it - a row
        // still missing OTHER fields you're not touching right now must still be
        // saveable. Completeness is what the real pre-build Validation step
        // already re-checks right before anything actually generates; this used to
        // duplicate that same hard gate too early, blocking a save over fields the
        // user wasn't even editing. Anything that's not a missing-field complaint
        // (bad domain format, a duplicate, non-numeric lat/lng, half-entered FTP
        // creds) still blocks the save - row_correct (LIVE rows) keeps the full
        // gate, since a live row should already be complete.
        $blocking = array_values(array_filter(
            $rv['rows'][0]['errors'],
            fn($e) => strpos($e, 'missing required') !== 0
        ));
        if ($blocking) { echo json_encode(['error' => 'Not saved — ' . implode('; ', $blocking)]); break; }
        ms_write_rows_by_key($batchDir, $paramsPath, $byKey);
        echo json_encode(['saved' => true]);
        break;

    // Edit a LIVE row's data — the one place a live domain's business data can change
    // from here. Gated by a typed-domain confirm, lighter than the Danger Zone's
    // "+ live" phrase (#4) since this only rewrites fields: no infrastructure touched,
    // no build triggered on its own. The panel chains a Generate+Upload run (scoped
    // to just this domain, via --only) after a successful save — see batch page JS.
    case 'row_correct':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator in this file
        require_once __DIR__ . '/infra/lib/state.php';
        require_once __DIR__ . '/../includes/calltrackingmetrics.php';
        $dom = strtolower(trim((string) ($_POST['domain'] ?? '')));
        if (strtolower(trim((string) ($_POST['confirm'] ?? ''))) !== $dom) {
            echo json_encode(['error' => 'Confirmation did not match the domain — nothing changed.']); break;
        }
        $byDomain = ms_rows_by_domain($paramsPath);
        if (!isset($byDomain[$dom])) { echo json_encode(['error' => "Not in this batch's target list: {$dom}"]); break; }
        $rec = infra_state_get_domain($dom);
        if (!$rec || ($rec['status'] ?? '') !== 'live') {
            echo json_encode(['error' => "{$dom} is not live — use the regular row editor instead."]); break;
        }
        // Row position BEFORE any mutation — ctm_build_label()'s row number means
        // "this domain's place in the target list", same meaning ctm_bulk.php's
        // $rowOrder uses, and mutating values below never reorders $byDomain's keys.
        $rcRowNum = array_search($dom, array_keys($byDomain), true);
        $rcRowNum = $rcRowNum === false ? 0 : $rcRowNum + 1;
        $rcOldPhone = trim((string) ($byDomain[$dom]['phone'] ?? ''));
        foreach (MS_ROW_EDITABLE_COLS as $c) if (array_key_exists($c, $_POST)) $byDomain[$dom][$c] = trim((string) $_POST[$c]);
        $byDomain[$dom] = ms_scrub_stale_area_code([$byDomain[$dom]], $paramsPath)[0];
        $rv = ms_validate_rows([$byDomain[$dom]]);
        if ($rv['error'] > 0) { echo json_encode(['error' => 'Not saved — ' . implode('; ', $rv['rows'][0]['errors'])]); break; }
        // Correcting the phone number here used to be the end of it — CTM itself was
        // never touched, which is exactly how 30 live numbers ended up with a blank
        // CTM label: the new number got typed in here, but nothing told CTM's
        // dashboard which domain/city it now belongs to. Auto-resync whenever the
        // phone actually changed, using the same ctm_resync_domain() "Resync from
        // CTM" already uses — best-effort: a resync failure (or no account_id typed
        // into the CTM toolbar) still lets the row save, it just skips this step.
        $rcNewPhone = trim((string) ($byDomain[$dom]['phone'] ?? ''));
        $rcAccountId = trim((string) ($_POST['account_id'] ?? ''));
        $rcResync = null;
        if ($rcNewPhone !== '' && $rcNewPhone !== $rcOldPhone && $rcAccountId !== '') {
            $rcNicheCode = strtoupper(substr($masterId, 0, 3));
            $rcBatchSeq  = (int) (ms_batch_meta($masterId, $batchId)['seq'] ?? 0);
            $r = ctm_resync_domain($rcAccountId, $dom, $byDomain[$dom], $rcNicheCode, $rcBatchSeq, $rcRowNum);
            if ($r['ok']) {
                $byDomain[$dom] = $r['row'];
                $rcResync = ['relabeled' => $r['relabeled'], 'area_synced' => $r['area_synced'],
                             'routing' => $r['routing'], 'warning' => $r['warning']];
            } else {
                $rcResync = ['error' => $r['error']];
            }
        }
        ms_write_rows_by_domain($batchDir, $paramsPath, $byDomain);
        echo json_encode(['saved' => true, 'ctm_resync' => $rcResync]);
        break;

    // Append ONE new domain — no CSV round-trip for a single addition.
    case 'row_add':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator in this file
        $dom = strtolower(trim((string) ($_POST['domain'] ?? '')));
        $byDomain = ms_rows_by_domain($paramsPath);
        if (isset($byDomain[$dom])) { echo json_encode(['error' => "{$dom} is already in this batch's target list."]); break; }
        $new = ['domain' => $dom];
        foreach (MS_ROW_EDITABLE_COLS as $c) if (array_key_exists($c, $_POST)) $new[$c] = trim((string) $_POST[$c]);
        $rv = ms_validate_rows([$new]);
        if ($rv['error'] > 0) { echo json_encode(['error' => 'Not added — ' . implode('; ', $rv['rows'][0]['errors'])]); break; }
        $byDomain[$dom] = $new;
        ms_write_rows_by_domain($batchDir, $paramsPath, $byDomain);
        echo json_encode(['added' => true]);
        break;

    // Remove a NON-LIVE row. A live domain doesn't leave the target list from here —
    // that's unclaim/teardown in the Infra console, on purpose (see #4 above).
    case 'row_delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator in this file
        require_once __DIR__ . '/infra/lib/state.php';
        require_once __DIR__ . '/infra/lib/claim.php';
        // Identified by key, not bare domain — same reason as row_save: a city-only
        // row with no domain yet still needs to be deletable one at a time.
        $rowKey = trim((string) ($_POST['key'] ?? $_POST['domain'] ?? ''));
        $byKey = ms_rows_by_key($paramsPath);
        if (!isset($byKey[$rowKey])) { echo json_encode(['error' => "Not in this batch's target list: {$rowKey}"]); break; }
        $dom = strtolower(trim((string) ($byKey[$rowKey]['domain'] ?? '')));
        if ($dom !== '') {
            $rec = infra_state_get_domain($dom);
            if ($rec && ($rec['status'] ?? '') === 'live') {
                echo json_encode(['error' => "{$dom} is LIVE — remove it via unclaim/teardown in the Infra console instead."]);
                break;
            }
        }
        unset($byKey[$rowKey]);
        ms_write_rows_by_key($batchDir, $paramsPath, $byKey);
        // Without this, D.Buy still shows the domain claimed by this batch even
        // though its row is gone — it silently drops out of the "available" pool
        // (the oldest-unclaimed picker, and D.Finder's own Claim for Batch) with
        // no sign anything is wrong. Found by cross-checking after a real delete.
        // Only meaningful once a row actually has a domain — nothing to unclaim
        // for one that never got that far.
        if ($dom !== '') infra_unclaim_from_batch($dom);
        echo json_encode(['deleted' => true]);
        break;

    // Recompute `box` and `cf_account` for EVERY row in this batch from its current
    // position in the target list — strict positional assignment (includes/multisite/
    // box_assignment.php): box 1-20, then 1-20 again; cf_account is the 0-indexed
    // Cloudflare account (".0"-".3") for that round, blank past round 3 (no 5th
    // account exists per box yet — left for a human to decide, not guessed).
    // Overwrites whatever was there before, including manual edits — confirmed
    // client-side (see msBoxAutofill in _batch_panels.php) since this is meant to be
    // the authoritative recompute, not a fill-blanks-only pass.
    case 'box_autofill':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator in this file
        require_once __DIR__ . '/../includes/multisite/box_assignment.php';
        // Past round 3 (position 81+) there's no 5th account per box to assign — left
        // blank by default. A human can instead name one of the 4 real accounts (0-3)
        // here to reuse for every row past that point, rather than leaving them all
        // blank; invalid/out-of-range input is treated the same as "not provided".
        $overflow = null;
        if (array_key_exists('overflow_cf_account', $_POST) && trim((string) $_POST['overflow_cf_account']) !== '') {
            $ov = (int) $_POST['overflow_cf_account'];
            if ($ov >= 0 && $ov <= 3) $overflow = $ov;
        }
        $parsed = ms_parse_csv($paramsPath);
        if ($parsed['error'] || !$parsed['rows']) { echo json_encode(['error' => $parsed['error'] ?: 'Target list is empty.']); break; }
        $byKey = [];
        foreach ($parsed['rows'] as $i => $r) {
            $pos = $i + 1;
            $r['box'] = (string) ms_strict_box_number_for_position($pos);
            $round = ms_strict_cf_account_for_position($pos, $overflow);
            $r['cf_account'] = $round === null ? '' : (string) $round;
            $dom = strtolower(trim((string) ($r['domain'] ?? '')));
            $byKey[$dom !== '' ? $dom : '_line' . (int) ($r['_line'] ?? 0)] = $r;
        }
        ms_write_rows_by_key($batchDir, $paramsPath, $byKey);
        echo json_encode(['ok' => true, 'rows' => count($byKey)]);
        break;

    // Read-only: box/account totals (sanity) plus registrar/state concentration
    // hotspots on THIS batch's current target list — run after Auto-fill, before
    // Buy Domains, while row order can still be adjusted. See
    // includes/multisite/distribution_check.php for why this exists and what
    // counts as a hotspot. Changes nothing; no CSRF needed, same as the other
    // read-only *_status actions.
    case 'box_distribution_check':
        require_once __DIR__ . '/../includes/multisite/distribution_check.php';
        $parsed = ms_parse_csv($paramsPath);
        if ($parsed['error']) { echo json_encode(['error' => $parsed['error']]); break; }
        echo json_encode(['ok' => true] + ms_box_distribution_report($parsed['rows']));
        break;

    // Recompute `registrar` for EVERY row from its (box, round, this batch's own
    // sequence number) — box-aware assignment (includes/multisite/
    // registrar_schedule.php), built after a per-batch rotation offset turned out
    // to only halfway fix the box x account "island" purity problem (see that
    // file's docblock for the full story). Requires `box`/`cf_account` to already
    // be filled in (Auto-fill Box / CF Acct first) — registrar depends on box.
    // No manual seed to pick: uses this batch's own `seq` (ms_batch_meta()),
    // assigned automatically when the batch was created, so running this again
    // on a future batch reproduces the same good spread with zero input.
    // Overwrites any manual registrar edits — confirmed client-side.
    case 'registrar_autofill':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator in this file
        require_once __DIR__ . '/../includes/multisite/registrar_schedule.php';
        require_once __DIR__ . '/infra/lib/registrar.php';
        $meta = ms_batch_meta($masterId, $batchId);
        $seq = (int) ($meta['seq'] ?? 0);
        $registrars = infra_registrar_buyable_for_new_purchases();
        if (!$registrars) { echo json_encode(['error' => 'No buy-wired registrar has saved credentials.']); break; }
        $parsed = ms_parse_csv($paramsPath);
        if ($parsed['error'] || !$parsed['rows']) { echo json_encode(['error' => $parsed['error'] ?: 'Target list is empty.']); break; }
        $noBox = 0;
        $byKey = [];
        foreach ($parsed['rows'] as $i => $r) {
            $pos = $i + 1;
            if ((int) ($r['box'] ?? 0) < 1) { $noBox++; }
            else { $r['registrar'] = ms_registrar_for_position($registrars, $pos, $seq); }
            $dom = strtolower(trim((string) ($r['domain'] ?? '')));
            $byKey[$dom !== '' ? $dom : '_line' . (int) ($r['_line'] ?? 0)] = $r;
        }
        ms_write_rows_by_key($batchDir, $paramsPath, $byKey);
        echo json_encode(['ok' => true, 'rows' => count($byKey) - $noBox, 'skipped_no_box' => $noBox, 'seq' => $seq]);
        break;

    // Minimal-disruption fix for a state hotspot (box_distribution_check's
    // state_hotspots): swaps each over-represented row's full content with a
    // row from a different, safe box — see ms_suggest_state_swaps()
    // (includes/multisite/distribution_check.php) for how a swap is chosen.
    // box/cf_account/registrar are deliberately NOT swapped — they're derived
    // from POSITION, which never moves, only which row's identity occupies it.
    // Run this, then re-run Check Distribution to confirm; a hotspot with no
    // safe donor row is left unresolved, not forced.
    case 'box_fix_state_clustering':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        ms_params_lock($batchDir);   // see ms_params_lock() — serializes against every other params.csv mutator in this file
        require_once __DIR__ . '/../includes/multisite/distribution_check.php';
        $parsed = ms_parse_csv($paramsPath);
        if ($parsed['error'] || !$parsed['rows']) { echo json_encode(['error' => $parsed['error'] ?: 'Target list is empty.']); break; }

        $before = ms_box_distribution_report($parsed['rows']);
        if (!$before['state_hotspots']) { echo json_encode(['ok' => true, 'swaps' => 0, 'before' => 0, 'after' => 0]); break; }

        $suggestions = ms_suggest_state_swaps($parsed['rows'], $before['state_hotspots']);
        if (!$suggestions) {
            echo json_encode(['ok' => true, 'swaps' => 0, 'before' => count($before['state_hotspots']),
                               'after' => count($before['state_hotspots']), 'unresolved' => true]);
            break;
        }

        $rows = $parsed['rows'];
        $preserve = ['box' => true, 'cf_account' => true, 'registrar' => true, '_line' => true];
        foreach ($suggestions as $s) {
            $i = $s['from_pos'] - 1; $j = $s['to_pos'] - 1;
            $keys = array_unique(array_merge(array_keys($rows[$i]), array_keys($rows[$j])));
            foreach ($keys as $k) {
                if (isset($preserve[$k])) continue;
                $tmp = $rows[$i][$k] ?? '';
                $rows[$i][$k] = $rows[$j][$k] ?? '';
                $rows[$j][$k] = $tmp;
            }
        }

        $byKey = [];
        foreach ($rows as $i => $r) {
            $dom = strtolower(trim((string) ($r['domain'] ?? '')));
            $byKey[$dom !== '' ? $dom : '_line' . (int) ($r['_line'] ?? 0)] = $r;
        }
        ms_write_rows_by_key($batchDir, $paramsPath, $byKey);

        $after = ms_box_distribution_report($rows);
        echo json_encode(['ok' => true, 'swaps' => count($suggestions),
                           'before' => count($before['state_hotspots']), 'after' => count($after['state_hotspots']),
                           'suggestions' => $suggestions]);
        break;

    // Bridges a master's own id to the niche slug fleet.db's domains.niche column
    // actually uses — the two vocabularies genuinely differ (water-site's own niche
    // is fleet-tracked as "restoration", not "water") and nothing else in the
    // codebase already maps between them, so "+ Add X Domains" (below) is the one
    // place that does. Only the masters with a real per-city fleet.db acquisition
    // pipeline are listed; others (Granite, Recovery, Elk) aren't part of it.
    case 'oldest_unclaimed_domains':
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); echo json_encode(['error' => 'GET required.']); break; }
        require_once __DIR__ . '/infra/lib/state.php';
        $fleetNiche = [
            'mold-site'      => 'mold',
            'water-site'     => 'restoration',
            'appliance-site' => 'appliance',
            'pest-template'  => 'pest',
        ][$masterId] ?? '';
        if ($fleetNiche === '') { echo json_encode(['error' => "No D.Buy niche mapping for master '{$masterId}'."]); break; }
        $count = max(1, min(500, (int) ($_GET['count'] ?? 0)));
        $st = infra_state_db()->prepare(
            "SELECT domain, owned_at, registrar FROM domains
             WHERE niche = ? AND owned = 'yes' AND (batch IS NULL OR batch = '')
               AND owned_at IS NOT NULL AND owned_at != ''
             ORDER BY owned_at ASC LIMIT ?"
        );
        $st->bindValue(1, $fleetNiche, PDO::PARAM_STR);
        $st->bindValue(2, $count, PDO::PARAM_INT);
        $st->execute();
        echo json_encode(['domains' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        break;

    // Claims exactly the domains the popup's Accept button sent — whatever survived
    // unchecking, not necessarily the original X. Reuses infra_claim_for_batch(),
    // the same gate "Claim for Batch" on the Infra console's Domains page goes
    // through, so this can't add anything that gate would refuse.
    case 'claim_domains':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        require_once __DIR__ . '/infra/lib/claim.php';
        $list = array_filter(array_map('trim', explode(',', (string) ($_POST['domains'] ?? ''))));
        if (!$list) { echo json_encode(['error' => 'No domains selected.']); break; }
        $added = []; $failed = [];
        foreach ($list as $dom) {
            $r = infra_claim_for_batch(strtolower($dom), $masterId, $batchId);
            if ($r['ok']) $added[] = $dom; else $failed[] = ['domain' => $dom, 'reason' => $r['reason']];
        }
        echo json_encode(['added' => $added, 'failed' => $failed]);
        break;

    // Isolated capability, not part of the site factory pipeline — see
    // includes/calltrackingmetrics.php. For each selected row: real area code from
    // its already-saved city/state, search+buy a CTM number in that area code under
    // the typed-in sub-account id, label it with the domain, write the number back
    // into this row's phone column. Same LIVE guard and same writer as row_save, so
    // a live domain's phone still only changes through Correct & Regenerate.
    case 'ctm_get_numbers':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $accountId = trim((string) ($_POST['account_id'] ?? ''));
        $domainsIn = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), (array) ($_POST['domains'] ?? []))));
        if ($accountId === '') { echo json_encode(['error' => 'A CTM sub-account ID is required.']); break; }
        if (!$domainsIn) { echo json_encode(['error' => 'No domains selected.']); break; }
        echo json_encode(ctmb_launch('get_numbers', $batchDir, $masterId, $batchId,
            ['--domains=' . implode(',', $domainsIn), '--account=' . $accountId]));
        break;

    // Call routing — where a domain's tracking number forwards to. Isolated
    // capability, same reasoning as ctm_get_numbers above. Deliberately NOT gated on
    // LIVE: unlike the tracking number itself, this never touches the generated site
    // (CTM forwards the same printed number to a different destination), so it is
    // safe to change on an already-live domain with no rebuild. Also NOT gated on
    // having a tracking number yet — a domain with none gets its destination staged
    // locally and applied automatically once ctm_get_numbers buys one.
    case 'ctm_set_routing':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $accountId   = trim((string) ($_POST['account_id'] ?? ''));
        $destination = trim((string) ($_POST['destination'] ?? ''));
        $domainsIn   = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), (array) ($_POST['domains'] ?? []))));
        if ($accountId === '') { echo json_encode(['error' => 'A CTM sub-account ID is required.']); break; }
        if ($destination === '') { echo json_encode(['error' => 'A destination phone number is required.']); break; }
        if (!$domainsIn) { echo json_encode(['error' => 'No domains selected.']); break; }
        echo json_encode(ctmb_launch('set_routing', $batchDir, $masterId, $batchId,
            ['--domains=' . implode(',', $domainsIn), '--account=' . $accountId, '--destination=' . $destination]));
        break;

    // Release each checked row's CTM tracking number back to the sub-account's pool and
    // clear Phone/Area Code — the inverse of ctm_get_numbers above, for rows that turned
    // out not to need a number yet (e.g. overflow rows added ahead of their real go-live).
    // Same isolated capability, see includes/calltrackingmetrics.php. Refuses a live row
    // for the same reason ctm_get_numbers does: clearing Phone is a site-content change
    // that needs a rebuild to actually stop showing the old number, and this never
    // triggers one.
    case 'ctm_release_numbers':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $crAccountId = trim((string) ($_POST['account_id'] ?? ''));
        $crDomainsIn = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), (array) ($_POST['domains'] ?? []))));
        if ($crAccountId === '') { echo json_encode(['error' => 'A CTM sub-account ID is required.']); break; }
        if (!$crDomainsIn) { echo json_encode(['error' => 'No domains selected.']); break; }
        echo json_encode(ctmb_launch('release_numbers', $batchDir, $masterId, $batchId,
            ['--domains=' . implode(',', $crDomainsIn), '--account=' . $crAccountId]));
        break;

    // For a number bought by hand directly in CTM (inventory the search API won't
    // surface) rather than through Get CTM Phone Numbers above: once its phone is
    // pasted into this row, nothing else lines up the way an automated purchase does —
    // not the CTM dashboard label, not area_code, not call routing. For each checked
    // row, find the REAL CTM number behind its Phone (same lookup Release uses — this
    // is also how a stale/wrong-account phone on file gets caught, same as
    // poolerestoration.com turning out not to exist under this account at all), then
    // bring CTM's label, area_code, and routing back into agreement with it. No LIVE
    // guard: unlike Get/Release this never writes Phone — label is CTM-side only,
    // area_code isn't rendered anywhere on the generated site, and routing changes
    // nothing there either (same reasoning Set Call Routing above already relies on).
    case 'ctm_resync_numbers':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $rsAccountId = trim((string) ($_POST['account_id'] ?? ''));
        $rsDomainsIn = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), (array) ($_POST['domains'] ?? []))));
        if ($rsAccountId === '') { echo json_encode(['error' => 'A CTM sub-account ID is required.']); break; }
        if (!$rsDomainsIn) { echo json_encode(['error' => 'No domains selected.']); break; }
        echo json_encode(ctmb_launch('resync_numbers', $batchDir, $masterId, $batchId,
            ['--domains=' . implode(',', $rsDomainsIn), '--account=' . $rsAccountId]));
        break;

    // Shared poll endpoint for all four actions above — same shape as
    // check_area_codes_status. 'action' in the report tells the panel which
    // card's result renderer to feed (ctm_get_numbers/ctm_set_routing/etc. each
    // expect slightly different fields per result row — relabeled/pending/etc.).
    case 'ctm_bulk_status':
        $run = ms_job_resolve_run($batchDir . '/ctm_bulk', (string) ($_GET['run_id'] ?? ''));
        if (!$run) { echo json_encode(['none' => true]); break; }
        $j = ms_job_read_out($run['path'], '__MS_CTMBULK_DONE__');
        $report = null;
        if ($j['done']) {
            $rp = json_decode((string) @file_get_contents($batchDir . '/ctm_bulk_report.json'), true);
            if (is_array($rp)) $report = $rp;
        }
        // Sidecar written at launch (see ctmb_launch) covers the still-running case;
        // the finished report's own 'action' field covers a run from before this
        // sidecar existed.
        $cbAction = trim((string) @file_get_contents($batchDir . '/ctm_bulk/' . $run['run_id'] . '.action'));
        if ($cbAction === '' && $report) $cbAction = (string) ($report['action'] ?? '');
        echo json_encode(['output' => $j['log'], 'done' => $j['done'], 'exit' => $j['exit'], 'dead' => $j['dead'],
                          'run_id' => $run['run_id'], 'action' => $cbAction, 'report' => $report]);
        break;

    // Read-only pre-flight for Buy Domains: for the checked domains, resolve
    // which registrar each would actually buy through (override if one's picked,
    // else that row's own `registrar` column — same resolution
    // multisite/domain_buy_bulk.php itself uses), tally how many land on each,
    // and check that registrar's REAL balance against a conservative flat
    // estimate. Not exact pricing — the real price is re-checked per domain at
    // buy time regardless, same as it always was; this just catches "this
    // registrar obviously doesn't have enough" before a mixed-registrar run
    // buys its way through some rows and then starts failing on others.
    // Three of six registrars (Porkbun, Spaceship, Gandi) have no balance API
    // at all — reported as 'unknown', not assumed fine.
    case 'buy_funding_check':
        require_once __DIR__ . '/infra/lib/registrar.php';
        $bfDomains = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), (array) ($_POST['domains'] ?? []))));
        $bfOverride = strtolower(trim((string) ($_POST['registrar'] ?? '')));
        if (!$bfDomains) { echo json_encode(['error' => 'No domains selected.']); break; }

        $byDomain = ms_rows_by_domain($paramsPath);
        $countByReg = []; $unresolved = 0;
        foreach ($bfDomains as $d) {
            $row = $byDomain[$d] ?? [];
            $reg = $bfOverride !== '' ? $bfOverride : strtolower(trim((string) ($row['registrar'] ?? '')));
            if ($reg === '') { $unresolved++; continue; }
            $countByReg[$reg] = ($countByReg[$reg] ?? 0) + 1;
        }

        $estPerDomain = 15.00;   // deliberately a little above every real registrar's own .com price seen so far
        $out = [];
        foreach ($countByReg as $reg => $count) {
            $v = infra_registrar_verify($reg);
            $estCost = round($count * $estPerDomain, 2);
            $balance = ($v['balance'] !== null && $v['balance'] !== '') ? (float) $v['balance'] : null;
            $out[] = [
                'registrar'      => $reg,
                'count'          => $count,
                'estimated_cost' => $estCost,
                'balance'        => $balance,
                'currency'       => $v['currency'] ?? '',
                'verify_ok'      => (bool) $v['ok'],
                'sufficient'     => $balance === null ? null : ($balance >= $estCost),
            ];
        }
        echo json_encode(['ok' => true, 'registrars' => $out, 'unresolved' => $unresolved, 'est_per_domain' => $estPerDomain]);
        break;

    // Buy a real domain for each checked row via the registrar dropdown. 100%
    // infra_domain_buy() (admin/infra/lib/acquire.php) underneath — same function
    // the Infra console's own single-domain buy already uses, so availability
    // re-checking, pending/async-registrar confirmation, and receipt-writing are
    // not reimplemented here. Real money, not reversible — confirmed client-side
    // before this fires (see msDomainBuy in _batch_panels.php).
    // registrar is OPTIONAL — blank means each domain buys through its OWN
    // params.csv `registrar` column (domain_buy_bulk.php resolves + validates that
    // per domain); a non-blank value overrides every checked row to that one
    // registrar, same as this action's original single-registrar behavior.
    case 'domain_buy_bulk':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); break; }
        $dbRegistrar = strtolower(trim((string) ($_POST['registrar'] ?? '')));
        $dbDomainsIn = array_values(array_filter(array_map(fn($d) => strtolower(trim((string) $d)), (array) ($_POST['domains'] ?? []))));
        if ($dbRegistrar !== '') {
            if (!in_array($dbRegistrar, infra_registrar_buyable_for_new_purchases(), true)) { echo json_encode(['error' => 'Choose a configured, buy-wired registrar first.']); break; }
            if (!infra_registrar_config($dbRegistrar)) { echo json_encode(['error' => "No saved credentials for '{$dbRegistrar}'."]); break; }
        }
        if (!$dbDomainsIn) { echo json_encode(['error' => 'No domains selected.']); break; }
        $dbArgs = ['--domains=' . implode(',', $dbDomainsIn)];
        if ($dbRegistrar !== '') $dbArgs[] = '--registrar=' . $dbRegistrar;
        echo json_encode(domainbuy_launch($batchDir, $masterId, $batchId, $dbArgs));
        break;

    // Own poll endpoint — same shape as ctm_bulk_status, separate directory/report
    // file since this runs under its own lock (domainbuy_launch), independent of
    // the 4 CTM actions above.
    case 'domain_buy_bulk_status':
        $dbRun = ms_job_resolve_run($batchDir . '/domain_buy', (string) ($_GET['run_id'] ?? ''));
        if (!$dbRun) { echo json_encode(['none' => true]); break; }
        $dbJ = ms_job_read_out($dbRun['path'], '__MS_DOMAINBUY_DONE__');
        $dbReport = null;
        if ($dbJ['done']) {
            $dbRp = json_decode((string) @file_get_contents($batchDir . '/domain_buy_report.json'), true);
            if (is_array($dbRp)) $dbReport = $dbRp;
        }
        echo json_encode(['output' => $dbJ['log'], 'done' => $dbJ['done'], 'exit' => $dbJ['exit'], 'dead' => $dbJ['dead'],
                          'run_id' => $dbRun['run_id'], 'action' => 'buy_domains', 'report' => $dbReport]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action.']);
}
