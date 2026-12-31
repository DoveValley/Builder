<?php
/**
 * admin/pluscities_clients_save.php — save handler for admin/pluscities_clients.php.
 *
 *   - GET  action=search_cities: read-only city-picker lookup for the New Client
 *     wizard's Step 3 (type-ahead search, or a blank query + a real state for
 *     "add top N by population") — no CSRF needed, same reasoning the Sales
 *     tool's own city-picker GETs already use (admin/sales_launch.php).
 *   - GET  action=cities_near: the N nearest cities to a given lat/lng — the
 *     "pick an anchor, see what's around it" round-trip, same pattern.
 *   - GET  action=get_api_key: returns one client's real delivery-plugin API
 *     key (PLUSCITIES_CLIENTS_SECRETS_DIR), for the Overview tab's "API Key"
 *     popup — gated by pluscities_actor_can_access_client(), not just auth,
 *     since this one actually returns a secret rather than reference data.
 *   - POST (everything else below): the real save handler, unchanged.
 *
 * Both GET actions call the real shared city-lookup functions in
 * admin/infra/lib/cities.php — the exact same ones the Sales tool's picker
 * uses, not a second copy (see that file's own docblock, 2026-11-28).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!lpc_actor_is_authenticated() || lpc_current_actor_role() === 'end_client') {
    header('Location: login.php'); exit;
}

if (($_GET['action'] ?? '') === 'search_cities') {
    require_once __DIR__ . '/infra/lib/cities.php';
    header('Content-Type: application/json');
    $query = trim((string) ($_GET['q'] ?? ''));
    $state = trim((string) ($_GET['state'] ?? ''));
    $limit = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
    // A blank query + a real state is the "add top N by population" quick-add —
    // same dual-purpose endpoint shape the Sales tool's own picker already uses.
    echo json_encode($query === '' && strlen($state) === 2
        ? infra_cities_top_by_population([$state], $limit)
        : infra_cities_search($query, $state, $limit));
    exit;
}

if (($_GET['action'] ?? '') === 'cities_near') {
    require_once __DIR__ . '/infra/lib/cities.php';
    header('Content-Type: application/json');
    $lat = (float) ($_GET['lat'] ?? 0);
    $lng = (float) ($_GET['lng'] ?? 0);
    $limit = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
    if ($lat === 0.0 && $lng === 0.0) { echo json_encode(['error' => 'Missing anchor coordinates']); exit; }
    echo json_encode(infra_cities_near($lat, $lng, $limit));
    exit;
}

if (($_GET['action'] ?? '') === 'get_api_key') {
    header('Content-Type: application/json');
    $clientId = trim((string) ($_GET['client_id'] ?? ''));
    if (!pluscities_actor_can_access_client($clientId)) { echo json_encode(['error' => 'Not authorized']); exit; }
    $secretFile = PLUSCITIES_CLIENTS_SECRETS_DIR . $clientId . '.txt';
    if (!is_file($secretFile)) { echo json_encode(['error' => 'No API key on file for this client yet']); exit; }
    // Pre-bump site_rev off 0 here, at the moment someone's about to copy
    // this key into a real WP site — see docs/pluscities-system-reference.md
    // §3.5f: the plugin's own "key changed -> reset seen-rev to 0" logic
    // only forces a resync if the NEW client's real site_rev is already
    // ABOVE 0. A client that's never published anything stays at 0 forever,
    // so swapping its key into a site silently never refreshes that site's
    // cached content — confirmed live, no error anywhere. This is the
    // documented fix: whoever fetches the key is the one about to trigger a
    // swap, so this is the one reliable moment to guarantee it works.
    $client = pluscities_client_load($clientId);
    if ($client && (int) ($client['site_rev'] ?? 0) === 0) {
        $client['site_rev'] = 1;
        pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
    }
    echo json_encode(['api_key' => trim((string) file_get_contents($secretFile))]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_clients.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_clients.php?msg=error:Invalid+request+token'); exit;
}

$actor  = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
$action = $_POST['action'] ?? '';

/**
 * Shared "Agency Admin+ making a business decision about one of their own
 * clients" guard — role check, ownership check, load — identical across
 * toggle_client_approval/cancel/reactivate below. Factored out 2026-12-23
 * (found during a review of this file); never returns on failure, same
 * redirect+message every other check here uses.
 */
function pc_require_agency_admin_client(string $clientId): array
{
    if (!in_array(lpc_current_actor_role(), ['super_admin', 'agency_admin'], true)) {
        header('Location: pluscities_clients.php?msg=error:Not+authorized'); exit;
    }
    if (!pluscities_actor_can_access_client($clientId)) {
        header('Location: pluscities_clients.php?msg=error:Not+authorized'); exit;
    }
    $client = pluscities_client_load($clientId);
    if (!$client) {
        header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
    }
    return $client;
}

if ($action === 'create') {
    // Stashed so the wizard can repopulate Step 1/2's plain fields if any
    // check below rejects the submission — cleared the moment the client
    // record is actually written (the real point of no return), so a
    // genuine failure never leaves retyping the whole form as the only
    // option. City/service picks (step 3) aren't restored — restoring that
    // JS-driven state would need much more than this simple field-level
    // fallback, and these early checks are the realistic failure point.
    $_SESSION['pc_wizard_draft'] = $_POST;

    $businessName = trim((string) ($_POST['business_name'] ?? ''));
    $domain       = trim((string) ($_POST['domain'] ?? ''));
    $agencyId     = trim((string) ($_POST['agency_id'] ?? ''));
    $nicheId      = trim((string) ($_POST['niche_id'] ?? ''));
    $hubAddress   = trim((string) ($_POST['hub_address'] ?? ''));
    $hubPhone     = pluscities_format_phone((string) ($_POST['hub_phone'] ?? ''));
    // One unified city/service picker, 2026-11-29 — previously a "Single
    // city"/"Multiple cities" radio chose between two different code paths
    // up front. Now there's just one list of cities and one list of
    // services; whether this runs as one inline page-create or a detached
    // bulk job (see includes/pluscities_bulk_pages_cli.php) is decided below
    // from how many city x service combinations that actually adds up to —
    // never a choice the agency has to make themselves.
    $cities = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['cities'] ?? ''))), fn($v) => $v !== ''));
    $services = (array) ($_POST['services'] ?? []);
    // Per-combo exclusion grid (step 6, docs/pluscities-block-library-
    // redesign.md) — "city_id|service_slug" pairs, one per line, from the
    // wizard's own grid. Validated below once $cities/$validServices are
    // known, same "never trust blindly" discipline as everything else here.
    $excludedComboLines = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['excluded_combos'] ?? ''))), fn($v) => $v !== ''));
    // Sales CRM add-on (SALES_CRM_SPEC.md), Phase 5: "Create client" from a
    // Won lead — optional, absent for every other caller of this same action.
    $leadId = (int) ($_POST['lead_id'] ?? 0) ?: null;

    if ($businessName === '' || $domain === '' || $agencyId === '' || $nicheId === '' || $hubAddress === '' || $hubPhone === ''
        || !$cities || !$services) {
        header('Location: pluscities_clients.php?msg=error:Missing+required+fields'); exit;
    }
    // Agency scoping — an Agency Admin/Editor can only create a client under
    // their own agency, same choke point as everywhere else in this engine.
    if (lpc_current_actor_role() !== 'super_admin' && $agencyId !== lpc_current_actor_agency_id()) {
        header('Location: pluscities_clients.php?msg=error:Not+your+agency'); exit;
    }
    $niche = pluscities_niche_resolved($nicheId);
    if (!$niche) {
        header('Location: pluscities_clients.php?msg=error:Unknown+niche'); exit;
    }
    // Validated against this niche's real service list, not trusted blindly
    // — same discipline the block picks below already use. Checked before
    // the client is ever written, not after, so a request with nothing real
    // selected never creates an orphan client with no services.
    $validServices = array_values(array_intersect($services, array_column($niche['services'] ?? [], 'slug')));
    if (!$validServices) {
        header('Location: pluscities_clients.php?msg=error:No+valid+services+selected'); exit;
    }
    // Drop any exclusion pair whose city or service isn't actually part of
    // this request — a stale/tampered pair just silently doesn't exclude
    // anything, rather than being trusted at face value.
    $excludedCombos = [];
    foreach ($excludedComboLines as $line) {
        if (!str_contains($line, '|')) continue;
        [$exCity, $exService] = explode('|', $line, 2);
        if (in_array($exCity, $cities, true) && in_array($exService, $validServices, true)) {
            $excludedCombos[] = $exCity . '|' . $exService;
        }
    }

    // Domain uniqueness — checked against every active client, not just this
    // agency's, since two clients serving the same domain means whichever
    // one's API key is configured in the WordPress plugin silently wins and
    // the other's content never reaches it. Quarantined (deleted) clients
    // don't count: their domain is free to reuse.
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
        $existing = json_decode((string) file_get_contents($f), true);
        if ($existing && strcasecmp(trim((string) ($existing['domain'] ?? '')), $domain) === 0) {
            $name = $existing['identity']['business_name'] ?? $existing['client_id'];
            // Spec: "If a client already exists, link it instead" — only when
            // this came from a lead (a plain domain collision from the normal
            // wizard still correctly rejects below, same as always).
            if ($leadId !== null) {
                $existing['lead_id'] = $leadId;
                pluscities_atomic_write_json($f, $existing);
                unset($_SESSION['pc_wizard_draft']);
                require_once __DIR__ . '/../includes/sales_prospecting.php';
                require_once __DIR__ . '/../includes/sales_crm.php';
                sales_crm_log_activity($leadId, 'status', '', 'Linked to existing client: ' . ($existing['client_id'] ?? basename($f, '.json')));
                header('Location: pluscities_clients.php?msg=success:' . urlencode('Linked lead to existing client "' . $name . '" (same domain).')); exit;
            }
            header('Location: pluscities_clients.php?msg=error:' . urlencode('That domain is already used by "' . $name . '" — pick a different domain.')); exit;
        }
    }

    $clientId = slugify($businessName) ?: 'client';
    $base = $clientId; $i = 2;
    while (file_exists(PLUSCITIES_CLIENTS_DIR . $clientId . '.json')) { $clientId = $base . '-' . $i; $i++; }

    $licenses = [];
    if (trim((string) ($_POST['license_number'] ?? '')) !== '') {
        $licenses[] = [
            'number' => trim((string) $_POST['license_number']),
            'state'  => strtoupper(trim((string) ($_POST['license_state'] ?? ''))),
            'trade'  => trim((string) ($_POST['license_trade'] ?? '')),
        ];
    }

    // Exactly one page to build -> create it inline and land on it directly;
    // anything more -> the detached bulk job + progress screen. The ONLY
    // thing that decides this now is the actual combo count, not a choice
    // made earlier in the form.
    $isSinglePage = count($cities) === 1 && count($validServices) === 1;

    $client = [
        'client_id'      => $clientId,
        'lead_id'        => $leadId, // Sales CRM add-on — null for every client not created from a Won lead
        'agency_id'      => $agencyId,
        'niche_id'       => $nicheId,
        'domain'         => $domain,
        'site_rev'       => 0,
        'plugin_rev'     => 0,
        'plugin_version' => '',
        'last_seen_at'   => '',
        'class_prefix'   => 'lpc-' . preg_replace('/[^a-z0-9]/', '', strtolower($clientId)),
        'radius_minutes' => (int) ($_POST['radius_minutes'] ?? 30),
        'identity'       => [
            'business_name' => $businessName,
            'hubs'          => [['address' => $hubAddress, 'phone' => $hubPhone]],
        ],
        'licenses'          => $licenses,
        'years_in_business' => trim((string) ($_POST['years_in_business'] ?? '')) === '' ? null : (int) $_POST['years_in_business'],
        'hours' => [
            'mon_fri' => trim((string) ($_POST['hours_mon_fri'] ?? '')),
            'sat'     => trim((string) ($_POST['hours_sat'] ?? '')),
            'sun'     => trim((string) ($_POST['hours_sun'] ?? '')),
        ],
        'banned_phrases'  => [],
        'photos_by_city'  => [],
        'reviews_by_city' => [],
        'price_ranges'    => null,
        'billing'         => ['tier' => '50', 'custom_override' => null],
        'requires_client_approval' => false,
        'status'      => 'active',
        'canceled_at' => null,
        // The real services actually picked in the wizard's own "Pick
        // services" step, not every service the niche happens to offer —
        // this used to silently discard that answer and save "offers
        // everything" regardless of what was checked, found 2026-12-27
        // while wiring Business Info's own Services Offered editor.
        'services' => $validServices,
        // The bulk job path seeds no city here at all — includes/pluscities_
        // bulk_pages_cli.php adds each real city to this list itself as it
        // successfully creates that city's first page, same shape, same
        // dedup-against-what's-already-tracked logic admin/pluscities_
        // page_add_save.php already uses for city #2 onward.
        'target_cities' => $isSinglePage ? [[
            'city_id' => $cities[0],
            'drive_minutes' => (int) ($_POST['first_city_drive_minutes'] ?? 15),
            'confirmed_by_client' => false,
        ]] : [],
        'url_base_path' => trim((string) ($_POST['url_base_path'] ?? 'service-area')) ?: 'service-area',
        // accent/dark: resolved at render by pluscities_client_colors() —
        // override wins if set, else detected_*, else the fixed fallback.
        // Nothing here calls pluscities_detect_colors() yet — that only runs
        // from the branding screen's explicit "Detect Now" action, same
        // "never guess silently" rule as everything else in this engine.
        'branding' => [
            'logo_url'        => '',
            'brand_color'     => '',
            'accent_override' => null,
            'dark_override'   => null,
            'detected_accent' => null,
            'detected_dark'   => null,
            'colors_detected_at' => null,
        ],
        'images'   => [],
        // Both top_text and footer_text fall back to a runtime default when
        // blank (pluscities_render_hub_blocks()) — nothing to pre-fill here.
        'hub_content' => [
            'top_text'               => '',
            'footer_text'            => '',
            'hub_city_format'        => 'simple',
            'hub_city_format_custom' => '',
        ],
    ];
    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
    unset($_SESSION['pc_wizard_draft']);
    if ($leadId !== null) {
        require_once __DIR__ . '/../includes/sales_prospecting.php';
        require_once __DIR__ . '/../includes/sales_crm.php';
        sales_crm_log_activity($leadId, 'status', '', 'Client created: ' . $clientId);
    }

    if (!is_dir(PLUSCITIES_CLIENTS_SECRETS_DIR)) mkdir(PLUSCITIES_CLIENTS_SECRETS_DIR, 0775, true);
    file_put_contents(PLUSCITIES_CLIENTS_SECRETS_DIR . $clientId . '.txt', bin2hex(random_bytes(20)));

    pluscities_log_event($actor, 'create_client', 'client:' . $clientId, '');

    if (!$isSinglePage) {
        // More than one page — launches the background job (includes/
        // pluscities_bulk_pages_cli.php via pluscities_bulk_create_pages_
        // launch()) instead of creating each one inline, then sends the
        // agency to a progress screen rather than a finished page_id (there
        // isn't one single page to land on). Every combo uses its service's
        // family happy-path blocks automatically — no block-picker in this
        // path (see below for why single-page mode still gets one).
        $launch = pluscities_bulk_create_pages_launch(
            $clientId, $cities, $validServices,
            (int) ($_POST['first_city_drive_minutes'] ?? 15), $actor, $excludedCombos
        );
        header('Location: pluscities_job_progress.php?type=bulk&client_id=' . urlencode($clientId) . '&run_id=' . urlencode($launch['run_id'])
            . '&msg=' . urlencode(($launch['started'] ? 'success:' : 'warning:') . 'Client "' . $businessName . '" created. ' . ($launch['msg'] ?: 'Building ' . count($cities) . ' x ' . count($validServices) . ' pages in the background…'))
        ); exit;
    }

    // Exactly one page — real agency-chosen block picks, 2026-11-22
    // (previously a hardcoded array_slice with no human choice at all — see
    // project_lpc_to_pluscities_migration in memory). Falls back to the old
    // hardcoded slice ONLY if the form submitted zero picks (e.g. JS
    // disabled) — client creation must never silently fail to produce a
    // working first page just because the picker didn't run client-side.
    // Service-aware (fixed 2026-12-05, Block Library redesign step 8) — a
    // real, previously-live bug: $niche above is the plain niche-level
    // resolve, so a block this one service has excluded via its own Service
    // Override (step 3) could pass validation here (niche-level pool still
    // contains it) only for pluscities_create_page() — which IS service-
    // aware internally — to reject the whole page, leaving a freshly-
    // created client with zero working pages. Re-resolving per the one real
    // service this first page is actually for closes the gap at the source.
    $pageNiche = pluscities_niche_resolved_for_service($nicheId, $validServices[0]) ?? $niche;
    $picks = pluscities_validate_block_picks(
        $pageNiche,
        (array) ($_POST['city_block_picks'] ?? []),
        (array) ($_POST['service_block_picks'] ?? [])
    );
    $cityPicks    = $picks['city']    ?: array_slice($pageNiche['city_blocks'] ?? [], 0, 6);
    $servicePicks = $picks['service'] ?: array_slice($pageNiche['service_blocks'] ?? [], 0, 4);
    $result = pluscities_create_page($clientId, $cities[0], $validServices[0], $cityPicks, $servicePicks, $actor);
    if (!$result['ok']) {
        header('Location: pluscities_clients.php?msg=warning:' . urlencode('Client created, but the first page failed: ' . $result['msg'])); exit;
    }
    header('Location: pluscities_page.php?page_id=' . urlencode($result['page_id']) . '&msg=success:' . urlencode('Client "' . $businessName . '" created')); exit;
}

if ($action === 'delete') {
    // Platform Admin only, deliberately — same reasoning as suspend_site:
    // an Agency Admin can't permanently remove its own client without
    // platform oversight. Added 2026-11-26, closing the gap found during
    // the panel-coverage walkthrough's Session 5 (the roadmap had claimed
    // this existed; it didn't).
    if (lpc_current_actor_role() !== 'super_admin') {
        header('Location: pluscities_clients.php?msg=error:Not+authorized'); exit;
    }
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $confirmName = (string) ($_POST['confirm_name'] ?? '');
    $result = pluscities_delete_client($clientId, $confirmName, $actor);
    header('Location: pluscities_clients.php?msg=' . ($result['ok'] ? 'success:' : 'error:') . urlencode($result['msg']));
    exit;
}

if ($action === 'restore_client') {
    // Platform Admin only — same reasoning as delete: undoing a removal is
    // the mirror image of the same trust boundary.
    if (lpc_current_actor_role() !== 'super_admin') {
        header('Location: pluscities_clients.php?msg=error:Not+authorized'); exit;
    }
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $stamp    = trim((string) ($_POST['stamp'] ?? ''));
    $result = pluscities_restore_client($clientId, $stamp, $actor);
    header('Location: pluscities_clients.php?msg=' . ($result['ok'] ? 'success:' : 'error:') . urlencode($result['msg']));
    exit;
}

if ($action === 'purge_client') {
    // Platform Admin only, same trust boundary as delete/restore — this one
    // has no undo at all, unlike either of those.
    if (lpc_current_actor_role() !== 'super_admin') {
        header('Location: pluscities_clients.php?msg=error:Not+authorized'); exit;
    }
    $clientId    = trim((string) ($_POST['client_id'] ?? ''));
    $stamp       = trim((string) ($_POST['stamp'] ?? ''));
    $confirmName = (string) ($_POST['confirm_name'] ?? '');
    $result = pluscities_purge_client($clientId, $stamp, $confirmName, $actor);
    header('Location: pluscities_clients.php?msg=' . ($result['ok'] ? 'success:' : 'error:') . urlencode($result['msg']));
    exit;
}

if ($action === 'push_live') {
    // Added 2026-12-27 after repeatedly needing to force a client's
    // WordPress plugin to refetch when nothing about the EDIT itself
    // happened to bump site_rev — a plain block Regenerate, a Backfill,
    // or a platform-wide code/CSS change all leave content correct in
    // PlusCities' own database but invisible on the live site until
    // something bumps site_rev, since the plugin only ever checks that
    // counter, never the content itself. No side effects beyond the bump.
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $client = pc_require_agency_admin_client($clientId);
    $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
    pluscities_log_event($actor, 'push_live', 'client:' . $clientId, 'site_rev -> ' . $client['site_rev']);
    header('Location: pluscities_client_overview.php?client_id=' . urlencode($clientId)
        . '&msg=' . urlencode('success:Pushed live — the plugin will pick it up on its next check-in'));
    exit;
}

if ($action === 'set_client_login') {
    // Agency Admin territory, same as toggle_client_approval — giving a
    // client real portal access is a trust decision about that relationship.
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $client = pc_require_agency_admin_client($clientId);
    $username = trim((string) ($_POST['login_username'] ?? ''));
    $password = (string) ($_POST['login_password'] ?? '');

    if ($username === '') {
        header('Location: pluscities_client_overview.php?client_id=' . urlencode($clientId) . '&msg=error:Username+is+required');
        exit;
    }
    $existing = pluscities_client_find_by_username($username);
    if ($existing && ($existing['client_id'] ?? '') !== $clientId) {
        header('Location: pluscities_client_overview.php?client_id=' . urlencode($clientId) . '&msg=error:That+username+is+already+in+use');
        exit;
    }

    $client['login']['username'] = $username;
    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

    // A blank password field means "keep the existing one" — same rule the
    // Stripe-key form uses, so re-saving the username alone can't wipe it.
    if ($password !== '') {
        pluscities_client_set_password($clientId, $password);
    }

    pluscities_log_event($actor, 'set_client_login', 'client:' . $clientId, 'username -> ' . $username);
    header('Location: pluscities_client_overview.php?client_id=' . urlencode($clientId) . '&msg=success:Login+saved');
    exit;
}

if ($action === 'toggle_client_approval') {
    // Agency Admin territory, not Agency Editor — this is a trust-level
    // decision about how much the client is involved, same spirit as other
    // agency-level settings (editor_can_publish) living one role up from
    // Editor. pluscities_actor_can_access_client() still applies underneath,
    // so an Agency Admin can only flip this for their own agency's clients.
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $client = pc_require_agency_admin_client($clientId);
    $client['requires_client_approval'] = empty($client['requires_client_approval']);
    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
    pluscities_log_event($actor, 'toggle_client_approval', 'client:' . $clientId, $client['requires_client_approval'] ? 'on' : 'off');
    $msg = $client['requires_client_approval'] ? 'success:Client+approval+turned+on' : 'success:Client+approval+turned+off';
    header('Location: pluscities_clients.php?msg=' . $msg);
    exit;
}

if ($action === 'cancel' || $action === 'reactivate') {
    // Agency Admin territory, same as toggle_client_approval — a real
    // business decision about an agency's own client relationship, not
    // something an Agency Editor should be able to trigger.
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $client = pc_require_agency_admin_client($clientId);
    if ($action === 'cancel') {
        $client['status'] = 'canceled';
        $client['canceled_at'] = gmdate('c');
        $logAction = 'cancel_client';
        $msg = 'success:Client+cancelled+-+pages+will+redirect+to+their+homepage+after+the+grace+period';
    } else {
        $client['status'] = 'active';
        $client['canceled_at'] = null;
        $logAction = 'reactivate_client';
        $msg = 'success:Client+reactivated';
    }
    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
    pluscities_log_event($actor, $logAction, 'client:' . $clientId, '');
    header('Location: pluscities_clients.php?msg=' . $msg);
    exit;
}

if ($action === 'suspend_site' || $action === 'unsuspend_site') {
    // Platform Admin only, deliberately — unlike Cancel (an agency's own
    // business decision about its client), this is the platform's kill
    // switch for abuse/non-payment and has no grace period: pages go dark
    // immediately. Added 2026-11-24.
    if (lpc_current_actor_role() !== 'super_admin') {
        header('Location: pluscities_clients.php?msg=error:Not+authorized'); exit;
    }
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $client = pluscities_client_load($clientId);
    if (!$client) {
        header('Location: pluscities_clients.php?msg=error:Client+not+found'); exit;
    }
    if ($action === 'suspend_site') {
        $client['site_suspended'] = true;
        $client['site_suspended_at'] = gmdate('c');
        pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);

        $db = pluscities_db();
        $st = $db->prepare('SELECT page_id FROM pages WHERE client_id = ? AND status = "live"');
        $st->execute([$clientId]);
        $count = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pageId) {
            pluscities_unpublish_page($pageId, $actor);
            $count++;
        }
        pluscities_log_event($actor, 'suspend_site', 'client:' . $clientId, $count . ' page(s) unpublished');
        header('Location: pluscities_clients.php?msg=' . urlencode('success:Site suspended — ' . $count . ' page(s) unpublished')); exit;
    } else {
        $client['site_suspended'] = false;
        $client['site_suspended_at'] = null;
        pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $clientId . '.json', $client);
        pluscities_log_event($actor, 'unsuspend_site', 'client:' . $clientId, '');
        header('Location: pluscities_clients.php?msg=' . urlencode('success:Site un-suspended — republish pages from the Pages screen to bring them back live')); exit;
    }
}

header('Location: pluscities_clients.php?msg=error:Unknown+action');
