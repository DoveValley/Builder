<?php
/**
 * includes/pluscities_lifecycle.php — the page/content lifecycle from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 8: one function per verb.
 *
 * status tracks the highest stage ever reached (draft|approved|live|
 * unpublished) and never regresses on its own. approval_stage is the
 * separate, resettable axis — any block mutation invalidates the approval
 * already granted against the old draft_hash, per Section 8's "editing an
 * already-live page follows the exact same rules as a brand-new page" rule,
 * so it resets to 'none' on every edit/regenerate/swap/rollback, requiring
 * Validate -> Approve -> Publish again regardless of how many times before.
 */

/**
 * Load one pluscities_clients/*.json record by id, with no actor-scoping —
 * callers that already know which client they want (impersonation, the
 * portal the impersonated session lands on) just need the record, not the
 * filtered list. Every other reader of this directory inlines this same
 * json_decode(file_get_contents(...)) one-off; pulled out here so the two
 * new 2026-11-24 callers (admin/impersonate.php, admin/client_portal.php)
 * share one copy instead of adding a third inline version.
 */
/**
 * Platform-wide settings (grace period before a cancelled client's pages
 * actually redirect; how long the WP plugin's cache lives) — Platform-Admin-
 * only, not per-agency or per-client, added 2026-11-24 for real client
 * cancellation. Defaults apply whenever the file doesn't exist yet or is
 * missing a key, same "never crash on a field that isn't there yet" pattern
 * as every other optional setting in this engine.
 */
function pluscities_platform_settings(): array
{
    $defaults = ['cancellation_grace_days' => 14, 'plugin_cache_ttl_hours' => 24];
    if (!file_exists(PLUSCITIES_PLATFORM_SETTINGS_FILE)) return $defaults;
    $saved = json_decode((string) file_get_contents(PLUSCITIES_PLATFORM_SETTINGS_FILE), true);
    return array_merge($defaults, is_array($saved) ? $saved : []);
}

function pluscities_client_load(string $client_id): ?array
{
    $file = PLUSCITIES_CLIENTS_DIR . $client_id . '.json';
    if (!file_exists($file)) return null;
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

/**
 * A client's own portal login — the piece `end_client` never had until now
 * (every prior use of that role was Scott/an agency impersonating, never a
 * client typing in their own password; see `client_logged_in` in
 * lpc_actor_is_authenticated(), a flag that existed with nothing to set it).
 * Same shape as pluscities_user_set_password()/_verify_password(): the hash
 * lives in a sibling secrets file, never in the tracked client JSON.
 */
function pluscities_client_login_secret_file(string $client_id): ?string
{
    if (!pluscities_valid_id($client_id)) return null;
    return PLUSCITIES_CLIENT_LOGIN_SECRETS_DIR . $client_id . '.txt';
}

function pluscities_client_set_password(string $client_id, string $password): bool
{
    $file = pluscities_client_login_secret_file($client_id);
    if ($file === null) return false;
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) return false;
    return file_put_contents($file, password_hash($password, PASSWORD_DEFAULT)) !== false;
}

function pluscities_client_verify_password(string $client_id, string $password): bool
{
    $file = pluscities_client_login_secret_file($client_id);
    if ($file === null || !file_exists($file)) return false;
    return password_verify($password, (string) file_get_contents($file));
}

/** Scans every client for a matching login.username — same linear-glob shape sales_crm_find_client_by_lead_id() already uses for this same directory. */
function pluscities_client_find_by_username(string $username): ?array
{
    $username = trim($username);
    if ($username === '') return null;
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') ?: [] as $f) {
        $client = json_decode((string) file_get_contents($f), true);
        if (is_array($client) && strcasecmp((string) ($client['login']['username'] ?? ''), $username) === 0) {
            return $client;
        }
    }
    return null;
}

/**
 * service_key => real stored slug, for every page that actually exists for
 * this client/city — the single source of truth a page's slug was already
 * resolved into once, at creation (pluscities_resolve_slug()), respecting
 * whatever pattern that client actually uses (platform default, a not-yet-
 * migrated old page, or a per-client slug_pattern override). Added
 * 2026-12-28 after a live SEO review found THREE separate call sites
 * (breadcrumb nav/schema, "Related Services" links) each hand-building a
 * path with the OLD hardcoded nested pattern — broken on every single page
 * platform-wide since the URL pattern changed to flat, not just the one
 * page under review. Callers also get a real existence check for free: a
 * service the client offers but that has no page built yet for this city
 * simply isn't in the returned map, so a caller naturally stops linking to
 * a combo that would 404 for a reason that has nothing to do with slugs.
 *
 * @return array<string,string> service_key => slug
 */
function pluscities_city_page_slugs(string $client_id, string $city_id): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT service_key, slug FROM pages WHERE client_id = ? AND city_id = ? AND status = "live"');
    $st->execute([$client_id, $city_id]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['service_key']] = $r['slug'];
    return $out;
}

/**
 * Canonical "XXX-XXX-XXXX" display format for a US phone number — found live
 * 2026-12-26: a client's hub phone is stored and used completely raw
 * (whatever an admin typed, e.g. "7193999600") everywhere across this
 * engine — the AI writer states it verbatim as a client fact, the hero/CTA-
 * band buttons print it unformatted, and the plugin-sync DNI fallback
 * forwards the same raw string. Nothing anywhere ever formatted it; the
 * live site's nicely-formatted header number comes from a completely
 * separate WordPress-side setting, not from this value at all — hence the
 * same business showing two different-looking phone numbers on one page.
 * Applied at SAVE time (not at every render site) so the stored value
 * itself is always the canonical display string and every consumer — new
 * or already-written — just works without remembering to format anything.
 * A non-US-shaped input (not exactly 10 digits, or 11 digits not starting
 * with a US '1') is returned trimmed but otherwise untouched rather than
 * mangled — this engine has no real international clients today, but
 * guessing at a format that doesn't apply would be worse than leaving it.
 */
function pluscities_format_phone(string $raw): string
{
    $raw = trim($raw);
    $digits = preg_replace('/\D/', '', $raw);
    if (strlen($digits) === 11 && $digits[0] === '1') $digits = substr($digits, 1);
    if (strlen($digits) !== 10) return $raw;
    return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
}

/**
 * Permanently removes a client from every list/access-check — but soft,
 * not a true wipe (added 2026-11-26, closing the gap found during the
 * panel-coverage walkthrough's Session 5). Moves pluscities_clients/{id}.json
 * and its API secret into PLUSCITIES_CLIENTS_DELETED_DIR rather than
 * destroying them: pluscities_client_ids_for_current_actor() and
 * pluscities_actor_can_access_client() both work by globbing/checking
 * PLUSCITIES_CLIENTS_DIR, so pulling the file out is sufficient on its own to
 * make the client vanish everywhere — no second "is_deleted" flag to keep in
 * sync. Page/block rows in pluscities.db are deliberately left untouched:
 * they become unreachable the moment the client file is gone, and moving the
 * file back out of quarantine restores full access to them with nothing to
 * regenerate or re-create.
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_delete_client(string $client_id, string $confirm_name, string $actor): array
{
    $client = pluscities_client_load($client_id);
    if (!$client) return ['ok' => false, 'msg' => 'Client not found.'];

    $realName = trim((string) ($client['identity']['business_name'] ?? ''));
    if ($realName === '' || trim($confirm_name) !== $realName) {
        return ['ok' => false, 'msg' => 'Typed name did not match this client\'s exact business name — nothing was deleted.'];
    }

    if (!is_dir(PLUSCITIES_CLIENTS_DELETED_DIR) && !mkdir(PLUSCITIES_CLIENTS_DELETED_DIR, 0775, true) && !is_dir(PLUSCITIES_CLIENTS_DELETED_DIR)) {
        return ['ok' => false, 'msg' => 'Could not create the quarantine directory.'];
    }

    // Timestamped, not overwritten — deleting, recreating, and deleting the
    // same client_id again must never clobber an earlier quarantined copy.
    $stamp = gmdate('Ymd-His');
    $clientFile = PLUSCITIES_CLIENTS_DIR . $client_id . '.json';
    $destFile   = PLUSCITIES_CLIENTS_DELETED_DIR . $client_id . '.' . $stamp . '.json';
    if (!rename($clientFile, $destFile)) {
        return ['ok' => false, 'msg' => 'Could not move the client record — check file permissions.'];
    }

    $secretFile = PLUSCITIES_CLIENTS_SECRETS_DIR . $client_id . '.txt';
    if (file_exists($secretFile)) {
        @rename($secretFile, PLUSCITIES_CLIENTS_DELETED_DIR . $client_id . '.' . $stamp . '.secret.txt');
    }

    pluscities_log_event($actor, 'delete_client', 'client:' . $client_id, 'business_name=' . $realName);
    return ['ok' => true, 'msg' => '"' . $realName . '" was deleted.'];
}

/**
 * Every quarantined client record, newest first — backs the "Deleted
 * Clients" list so a client can be found again without anyone needing file
 * access to PLUSCITIES_CLIENTS_DELETED_DIR.
 *
 * @return array<array{client_id:string,stamp:string,business_name:string,domain:string,deleted_at:string}>
 */
function pluscities_deleted_clients(): array
{
    $out = [];
    foreach (glob(PLUSCITIES_CLIENTS_DELETED_DIR . '*.json') as $f) {
        if (!preg_match('/^(.+)\.(\d{8}-\d{6})\.json$/', basename($f), $m)) continue;
        $record = json_decode((string) file_get_contents($f), true);
        if (!is_array($record)) continue;
        $out[] = [
            'client_id'     => $m[1],
            'stamp'         => $m[2],
            'business_name' => $record['identity']['business_name'] ?? $m[1],
            'domain'        => $record['domain'] ?? '',
            'deleted_at'    => substr($m[2], 0, 4) . '-' . substr($m[2], 4, 2) . '-' . substr($m[2], 6, 2)
                . ' ' . substr($m[2], 9, 2) . ':' . substr($m[2], 11, 2) . ' UTC',
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['stamp'], $a['stamp']));
    return $out;
}

/**
 * Reverses pluscities_delete_client() — moves a quarantined client's json
 * (and secret, if present) back out of PLUSCITIES_CLIENTS_DELETED_DIR. Blocks
 * on either collision a silent restore could cause: another client already
 * holding that id, or another ACTIVE client already holding that domain
 * (the exact two-clients-one-domain situation pluscities_clients_save.php's
 * create action now also guards against).
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_restore_client(string $client_id, string $stamp, string $actor): array
{
    $srcFile = PLUSCITIES_CLIENTS_DELETED_DIR . $client_id . '.' . $stamp . '.json';
    if (!is_file($srcFile)) return ['ok' => false, 'msg' => 'Quarantined record not found.'];

    $destFile = PLUSCITIES_CLIENTS_DIR . $client_id . '.json';
    if (file_exists($destFile)) {
        return ['ok' => false, 'msg' => 'A client with this id already exists — remove or rename it before restoring.'];
    }

    $record = json_decode((string) file_get_contents($srcFile), true);
    $domain = trim((string) ($record['domain'] ?? ''));
    if ($domain !== '') {
        foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
            $existing = json_decode((string) file_get_contents($f), true);
            if ($existing && strcasecmp(trim((string) ($existing['domain'] ?? '')), $domain) === 0) {
                $name = $existing['identity']['business_name'] ?? $existing['client_id'];
                return ['ok' => false, 'msg' => 'Domain "' . $domain . '" is already used by "' . $name . '" — resolve that first.'];
            }
        }
    }

    if (!rename($srcFile, $destFile)) {
        return ['ok' => false, 'msg' => 'Could not move the client record — check file permissions.'];
    }
    $secretSrc = PLUSCITIES_CLIENTS_DELETED_DIR . $client_id . '.' . $stamp . '.secret.txt';
    if (file_exists($secretSrc)) {
        @rename($secretSrc, PLUSCITIES_CLIENTS_SECRETS_DIR . $client_id . '.txt');
    }

    $realName = trim((string) ($record['identity']['business_name'] ?? $client_id));
    pluscities_log_event($actor, 'restore_client', 'client:' . $client_id, 'business_name=' . $realName);
    return ['ok' => true, 'msg' => '"' . $realName . '" was restored.'];
}

/**
 * Irreversibly finishes what pluscities_delete_client() deliberately leaves
 * undone — added 2026-12-28 after a quarantined client (cornerstone-
 * foundation-repair, deleted over a month earlier with no restore in sight)
 * left 15 live/approved/published pages, 225 blocks, and 15 revisions
 * sitting in pluscities.db with no client record pointing to them anymore.
 * Unreachable, not gone: real dead rows a cascade-on-delete would have
 * avoided, but cascading delete_client itself would break the restore
 * path's whole point (an un-quarantined client coming back exactly as it
 * was, nothing to rebuild) — so this is a separate, explicit action instead
 * of a change to delete's own behavior.
 *
 * Requires the exact business name, same as pluscities_delete_client() —
 * this is the one action in the pair with no way back afterward.
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_purge_client(string $client_id, string $stamp, string $confirm_name, string $actor): array
{
    $jsonFile = PLUSCITIES_CLIENTS_DELETED_DIR . $client_id . '.' . $stamp . '.json';
    if (!is_file($jsonFile)) return ['ok' => false, 'msg' => 'Quarantined record not found.'];

    $record = json_decode((string) file_get_contents($jsonFile), true);
    $realName = trim((string) ($record['identity']['business_name'] ?? ''));
    if ($realName === '' || trim($confirm_name) !== $realName) {
        return ['ok' => false, 'msg' => 'Typed name did not match this client\'s exact business name — nothing was purged.'];
    }

    $db = pluscities_db();
    $pageIds = $db->prepare('SELECT page_id FROM pages WHERE client_id = ?');
    $pageIds->execute([$client_id]);
    $pageIds = $pageIds->fetchAll(PDO::FETCH_COLUMN);

    $db->beginTransaction();
    if ($pageIds) {
        $placeholders = implode(',', array_fill(0, count($pageIds), '?'));
        foreach (['blocks', 'revisions', 'overrides', 'clicks'] as $table) {
            $db->prepare("DELETE FROM $table WHERE page_id IN ($placeholders)")->execute($pageIds);
        }
    }
    $db->prepare('DELETE FROM pages WHERE client_id = ?')->execute([$client_id]);
    $db->commit();

    @unlink($jsonFile);
    @unlink(PLUSCITIES_CLIENTS_DELETED_DIR . $client_id . '.' . $stamp . '.secret.txt');

    // events is the audit trail, not state to clean up -- left untouched on
    // purpose, same as the manual cleanup this codifies.
    pluscities_log_event($actor, 'purge_client', 'client:' . $client_id,
        'business_name=' . $realName . ' pages_removed=' . count($pageIds));
    return ['ok' => true, 'msg' => '"' . $realName . '" and its ' . count($pageIds) . ' page(s) were permanently purged.'];
}

/**
 * Which pluscities_clients/*.json ids the current actor may see — Platform
 * Owner sees all, Agency Admin/Editor see only their own agency's. Shared by
 * admin/pluscities_pages.php (listing) and admin/pluscities_pages_save.php
 * (scope-checking a bulk action), so the rule only lives once.
 *
 * @return array client_id => client record
 */
function pluscities_client_ids_for_current_actor(): array
{
    $role     = lpc_current_actor_role();
    $agencyId = lpc_current_actor_agency_id();
    $ids = [];
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (!$c) continue;
        if ($role !== 'super_admin' && ($c['agency_id'] ?? '') !== $agencyId) continue;
        $ids[$c['client_id']] = $c;
    }
    return $ids;
}

/**
 * Whether the current actor may view/act on a given client at all — beyond
 * pluscities_client_ids_for_current_actor()'s agency-level scoping, an
 * Agency Editor with a non-empty assigned_client_ids list is further
 * restricted to just those. Called at a single choke point in
 * admin/pluscities_page.php and admin/pluscities_page_save.php rather than
 * per-action, since every action there already carries page_id (and
 * therefore client_id) regardless of which specific verb it is.
 */
function pluscities_actor_can_access_client(string $client_id): bool
{
    $allowed = pluscities_client_ids_for_current_actor();
    if (!isset($allowed[$client_id])) return false;

    if (lpc_current_actor_role() === 'agency_editor') {
        $userId = $_SESSION['pluscities_user_id'] ?? '';
        $user = $userId ? pluscities_user_load($userId) : null;
        if ($user && !empty($user['assigned_client_ids']) && !in_array($client_id, $user['assigned_client_ids'], true)) {
            return false;
        }
    }
    return true;
}

/**
 * Validates a caller's raw city/service block picks against a niche's real
 * pools and caps each at the real count limit (5-6 of 9 city, 3-4 of 9
 * service — here enforced as the upper bound, 6/4, same "agency picks the
 * approved pool" convention the admin picker UI uses). Shared by every real
 * caller that takes human-submitted picks (client creation's first page,
 * the Add Page screen) so the whitelist-and-cap logic lives in exactly one
 * place, not copy-pasted per form. Silently drops anything not in the pool
 * rather than erroring — a stale/crafted pick is simply not honored, same
 * "never trust client input blindly" rule every other save handler in this
 * codebase follows.
 */
function pluscities_validate_block_picks(array $niche, array $cityPicksRaw, array $servicePicksRaw): array
{
    // Both pools are already the correct pickable subset — pluscities_niche_
    // resolved() subtracts each family's always-on blocks before this ever
    // sees them (city_blocks since 2026-11-26's always-blocks mechanism,
    // service_blocks the same way since the service pool became
    // family-customizable the same day) — a block is either always-on or
    // pickable, never both, and never double-counted in the "choose up to N
    // of M" math.
    $cityPool    = $niche['city_blocks'] ?? [];
    $servicePool = $niche['service_blocks'] ?? [];

    $cityPicks    = array_values(array_intersect($cityPicksRaw, $cityPool));
    $servicePicks = array_values(array_intersect($servicePicksRaw, $servicePool));

    return [
        'city'    => array_slice($cityPicks, 0, min(6, count($cityPool))),
        'service' => array_slice($servicePicks, 0, min(4, count($servicePool))),
    ];
}

/**
 * city_id is always "{city-slug}-{2-letter state}" (e.g. "corpus-christi-tx")
 * per the cities table convention — splitting the state off the end is what
 * lets a slug pattern use {city} and {state} as two separate tokens rather
 * than just re-exposing the raw city_id.
 */
function pluscities_split_city_state(string $city_id): array
{
    $lastDash = strrpos($city_id, '-');
    if ($lastDash === false) return ['city' => $city_id, 'state' => ''];
    $maybeState = substr($city_id, $lastDash + 1);
    if (strlen($maybeState) !== 2 || !ctype_alpha($maybeState)) return ['city' => $city_id, 'state' => ''];
    return ['city' => substr($city_id, 0, $lastDash), 'state' => $maybeState];
}

/**
 * Safe to put directly into a URL path: lowercase letters/digits/hyphens,
 * '/' kept as a real segment separator (a slug pattern is allowed to nest
 * into real sub-paths; a flat pattern just never produces one). Collapses
 * whatever a token substitution could leave behind (an empty
 * {state} leaving a trailing "-", two tokens colliding into "--" or "//")
 * rather than storing a visibly broken URL.
 */
function pluscities_sanitize_slug(string $s): string
{
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9\-\/]+/', '-', $s);  // anything unsafe -> hyphen
    $s = preg_replace('/[\-\/]*\/[\-\/]*/', '/', $s); // any run touching a slash (incl. "//") -> one slash
    $s = preg_replace('/-{2,}/', '-', $s);           // remaining repeated hyphens -> one
    return trim($s, '-/');
}

/** A real primary_keyword ("ac repair") title-cased for display ("AC Repair"), not a slug —
 *  plain ucwords() alone gives "Ac Repair" for an acronym, a real bug found live 2026-11-27 on
 *  the hvac niche's own "ac repair" keyword. Small explicit exception list, not a general acronym
 *  detector — this codebase's real keyword set is small enough that this is simpler and more
 *  reliable than guessing. Extend the list as a real case turns up, not preemptively. */
function pluscities_title_case(string $s): string
{
    $acronyms = ['ac', 'hvac', 'iv', 'hoa'];
    $words = explode(' ', str_replace('-', ' ', $s));
    $words = array_map(
        fn($w) => in_array(strtolower($w), $acronyms, true) ? strtoupper($w) : ucfirst($w),
        $words
    );
    return implode(' ', $words);
}

/**
 * Pattern -> real slug, e.g. "{primary_keyword}-{city}-{state}" with
 * city_id "corpus-christi-tx" and the botox service -> "botox-corpus-
 * christi-tx". This is now the platform default (changed 2026-12-27) for
 * every client that doesn't set its own override -- only affects pages
 * created from here on; any page already live keeps its stored slug
 * unchanged regardless of this default (see pluscities_create_page(),
 * which resolves and stores the slug once, at creation time, never
 * recomputed later). The old default ("{city}-{state}/{service}",
 * city_id's full "corpus-christi-tx" form nested under the service) is
 * still available by setting slug_pattern explicitly to that string.
 */
function pluscities_resolve_slug(array $client, array $niche, string $city_id, string $service_key): string
{
    // A client with a real visited location picks one of its own target
    // cities as `core_city_id` (manually, in admin/pluscities_hub_edit.php —
    // never auto-detected). That one city's pages use `core_slug_pattern` and
    // never nest under `url_base_path`, since the whole point is a plain
    // "we're really here" URL, not a locational one. Every other client
    // simply never has `core_city_id` set, so this branch is never taken and
    // behavior is identical to before.
    $isCoreCity = $city_id !== '' && $city_id === (string) ($client['core_city_id'] ?? '');
    if ($isCoreCity) {
        $pattern = trim((string) ($client['core_slug_pattern'] ?? '')) ?: '{primary_keyword}-{city}-{state}';
        $split = pluscities_split_city_state($city_id);
        $service = $service_key;
        $primaryKeyword = $service_key;
        foreach ($niche['services'] ?? [] as $svc) {
            if (($svc['slug'] ?? '') === $service_key) {
                $service = $svc['slug'];
                $primaryKeyword = trim((string) ($svc['primary_keyword'] ?? '')) ?: $svc['slug'];
                break;
            }
        }
        $resolved = strtr($pattern, [
            '{primary_keyword}' => $primaryKeyword,
            '{city}'            => $split['city'],
            '{state}'           => $split['state'],
            '{service}'         => $service,
        ]);
        return '/' . pluscities_sanitize_slug($resolved) . '/';
    }

    $pattern = trim((string) ($client['slug_pattern'] ?? '')) ?: '{primary_keyword}-{city}-{state}';
    $split = pluscities_split_city_state($city_id);

    $service = $service_key;
    $primaryKeyword = $service_key;
    foreach ($niche['services'] ?? [] as $svc) {
        if (($svc['slug'] ?? '') === $service_key) {
            $service = $svc['slug'];
            $primaryKeyword = trim((string) ($svc['primary_keyword'] ?? '')) ?: $svc['slug'];
            break;
        }
    }

    $resolved = strtr($pattern, [
        '{primary_keyword}' => $primaryKeyword,
        '{city}'            => $split['city'],
        '{state}'           => $split['state'],
        '{service}'         => $service,
    ]);

    // Off by default (every existing client keeps today's behavior). The hub
    // page's own URL is a SEPARATE concept and always keeps url_base_path —
    // this only controls whether a SERVICE page's slug is nested under it.
    $prefixed = $client['prefix_service_pages'] ?? true;
    $basePath = $prefixed ? '/' . trim($client['url_base_path'] ?? 'service-area', '/') . '/' : '/';
    return $basePath . pluscities_sanitize_slug($resolved) . '/';
}

/**
 * The ONE place any current or future per-client/per-page spine-block
 * variant swap gets decided — added 2026-12-29 for office mode's
 * `hero_nearby` (uploads/convo/OFFICE_MODE_SPEC_FINAL.md). $baseType is a
 * spine slot's normal/default block type (e.g. 'hero'); returns the real
 * type that slot should actually use for this page.
 *
 * Deliberately keyed off the client's own `core_city_id` field, not
 * `visit_type` or the niche_id — a client with a core city gets this
 * treatment regardless of which niche it's in, and a future niche with
 * real client locations (not just med-spa/dental) gets it automatically
 * too, with no new code here. Today this function has exactly one rule;
 * a future similar swap is one more rule added here, not a new hardcoded
 * check somewhere else in the page-building code.
 */
function pluscities_resolve_spine_block_type(string $baseType, array $client, string $city_id): string
{
    if ($baseType === 'hero') {
        $coreCityId = (string) ($client['core_city_id'] ?? '');
        if ($coreCityId !== '' && $city_id !== $coreCityId) {
            return 'hero_nearby';
        }
    }
    return $baseType;
}

/** Two pages for the SAME client landing on the identical final slug would
 *  have one silently shadow the other at request time — checked wherever a
 *  slug is about to be written, not just at creation. */
function pluscities_slug_is_unique(string $client_id, string $slug, string $excludePageId = ''): bool
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT 1 FROM pages WHERE client_id = ? AND slug = ? AND page_id != ?');
    $st->execute([$client_id, $slug, $excludePageId]);
    return !$st->fetchColumn();
}

/**
 * Creates a new page with its full real block set — the 4 spine blocks
 * (always present) plus the caller's chosen city/service blocks — and
 * generates real content for every one via the same pluscities_regenerate_block()
 * every edit already uses, so there's no second, parallel content-generation
 * path to keep in sync.
 *
 * $city_block_picks/$service_block_picks are the caller's explicit choices,
 * validated against the niche's resolved pool and merged with its always-on
 * blocks below — the real selection rules (spec Section 5 — city blocks
 * ≥50% of body words, ≤50% service-block overlap across a client's cities,
 * varied order) still aren't built for that path. (A separate, older
 * per-service "driver" override mechanism used to live in this file —
 * retired 2026-12-05, see docs/pluscities-block-library-redesign.md step 4.)
 *
 * @return array{ok:bool,msg:string,page_id:?string}
 */
function pluscities_create_page(string $client_id, string $city_id, string $service_key, array $city_block_picks, array $service_block_picks, string $actor): array
{
    $clientFile = PLUSCITIES_CLIENTS_DIR . $client_id . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if (!$client) return ['ok' => false, 'msg' => 'Client not found.', 'page_id' => null];
    // Service-aware (added 2026-12-05) — narrows the niche's resolved pool by
    // this one service's own blocks_off/service_blocks_off, if it has any
    // (every existing service has none yet, so this is a no-op everywhere
    // until an operator actually sets one via Block Library's new Service
    // Overrides section). Every caller (Add Page, the bulk wizard, the New
    // Client wizard) already funnels through this one function, so a
    // service-level exclusion is enforced here once, not re-checked in each
    // picker's own UI code.
    $niche = pluscities_niche_resolved_for_service($client['niche_id'] ?? '', $service_key);
    if (!$niche) return ['ok' => false, 'msg' => 'Niche not found.', 'page_id' => null];

    // The old "driver-authoritative" system (docs/pluscities-niche-to-page-
    // architecture.md) — a separate, per-service-authored mechanism that let
    // 3 niches override city block composition, apply a real-data degrade +
    // main/secondary trim to always-on blocks, and cap page size — was
    // retired 2026-12-05 (Block Library redesign step 4) once step 3 made
    // the same per-service precision available through the simple mechanism
    // everyone else already uses (Block Library's Service Overrides).
    // Deliberately NOT extended to every niche as part of this retirement —
    // every page everywhere now gets exactly the plain behavior every
    // non-drivers niche already had (unconditional pool validation, always-
    // on blocks merged in uncapped) rather than silently picking up a new
    // constraint (degrade/trim/size-cap) it never had before.
    foreach ($city_block_picks as $bt) {
        if (!in_array($bt, $niche['city_blocks'] ?? [], true)) {
            return ['ok' => false, 'msg' => "\"$bt\" is not in this niche's city block pool.", 'page_id' => null];
        }
    }
    foreach ($service_block_picks as $bt) {
        if (!in_array($bt, $niche['service_blocks'] ?? [], true)) {
            return ['ok' => false, 'msg' => "\"$bt\" is not in this niche's service block pool.", 'page_id' => null];
        }
    }

    // Always-on blocks join the validated picks AFTER validation (they're
    // deliberately NOT in the pickable pool any more — pluscities_niche_
    // resolved() already subtracted them — so validating them against that
    // same pool would wrongly reject them). Merged in, not a separate
    // insertion path, so each type's existing special-casing below
    // (housing_stock's 'automatic' classification, reviews_from_city's
    // client-supplied content) still applies for free.
    $city_block_picks = array_values(array_unique(array_merge($city_block_picks, $niche['always_city_blocks'] ?? [])));
    $service_block_picks = array_values(array_unique(array_merge($service_block_picks, $niche['always_service_blocks'] ?? [])));

    // Per-CLIENT block denylist (added 2026-12-22, alongside the Reviews
    // tab's on/off switch) — same shape and same name as the niche-level
    // $niche['blocks_off'] array, just one scope narrower, so this is
    // reusable for any future block a specific client needs to turn off,
    // not a one-off boolean built just for 'reviews_from_city'. Whether a
    // SPECIFIC client wants a block shown has nothing to do with what the
    // niche recommends, so this sits on top of (never replaces) the niche's
    // own resolution. Defaults to empty (inherits the niche's normal pool
    // membership) so an untouched client behaves exactly as before this
    // existed. Enforced here, centrally, since every page-creation caller
    // already funnels through this one function (same reasoning as the
    // service-level narrowing above) — pluscities_page_missing_blocks()/
    // pluscities_page_extra_blocks() apply the same check for already-built
    // pages.
    $clientBlocksOff = $client['blocks_off'] ?? [];
    if ($clientBlocksOff) {
        $city_block_picks = array_values(array_diff($city_block_picks, $clientBlocksOff));
        $service_block_picks = array_values(array_diff($service_block_picks, $clientBlocksOff));
    }

    $pageId = 'pg_' . str_replace('-', '', $client_id) . '_' . $city_id . '_' . $service_key;
    $slug   = pluscities_resolve_slug($client, $niche, $city_id, $service_key);

    $db = pluscities_db();
    $existing = $db->prepare('SELECT 1 FROM pages WHERE page_id = ?');
    $existing->execute([$pageId]);
    if ($existing->fetchColumn()) return ['ok' => false, 'msg' => 'This page already exists.', 'page_id' => null];
    if (!pluscities_slug_is_unique($client_id, $slug)) {
        return ['ok' => false, 'msg' => "Another page already has the slug \"$slug\" — check the client's Slug Pattern.", 'page_id' => null];
    }

    $db->prepare('INSERT INTO pages (page_id, client_id, city_id, service_key, slug, status, approval_stage, built_rev) VALUES (?,?,?,?,?,?,?,?)')
       ->execute([$pageId, $client_id, $city_id, $service_key, $slug, 'draft', 'none', (int) ($niche['niche_rev'] ?? 0)]);

    $ins = $db->prepare('INSERT INTO blocks (page_id, block_type, position, pool, classification, content_json, fact_ids, dataset_refs, locked, origin) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $position  = 0;
    $blockIds  = [];

    // Spine splits front/back — "faq"/"service_area" are a spine concept
    // (always present) but render LAST, after every city/service block, per
    // the design doc's rhythm rule #1 (hero, overview first; FAQ and service
    // area + links last) and matching the fleet's own reference sites
    // (Bailey/Wren/Gann), which answer objections and confirm service area
    // right before the final CTA, not immediately after the opener.
    foreach (['hero', 'overview'] as $bt) {
        // hero may resolve to 'hero_nearby' for a nearby-city page on a
        // client with a core location set — see pluscities_resolve_spine_
        // block_type()'s own doc comment. 'automatic'/'data' matches
        // service_area below: no AI call, deterministic from real client/
        // target-city data only.
        $realBt = pluscities_resolve_spine_block_type($bt, $client, $city_id);
        $classification = $realBt === 'hero_nearby' ? 'automatic' : 'editable';
        $origin = $realBt === 'hero_nearby' ? 'data' : 'generated';
        $ins->execute([$pageId, $realBt, $position++, 'spine', $classification, '{}', '[]', '[]', 0, $origin]);
        $blockIds[] = (int) $db->lastInsertId();
    }
    foreach ($city_block_picks as $bt) {
        if ($bt === 'reviews_from_city') {
            // Client-supplied, and — as of the Reviews tab, 2026-12-22 —
            // live-read at render time straight off $client['reviews_by_
            // city'], never through the AI writer, never a stored snapshot
            // here (content_json stays empty; nothing ever reads it for
            // this block type anymore, same convention 'automatic' blocks
            // like service_area already follow for content that's rebuilt
            // from the current record rather than cached).
            $ins->execute([$pageId, $bt, $position++, 'city', 'client-supplied', '{}', '[]', '[]', 0, 'client']);
            continue;
        }
        $classification = in_array($bt, ['housing_stock', 'soils_geology'], true) ? 'automatic' : 'editable';
        $ins->execute([$pageId, $bt, $position++, 'city', $classification, '{}', '[]', '[]', 0, 'generated']);
        $blockIds[] = (int) $db->lastInsertId();
    }
    foreach ($service_block_picks as $bt) {
        if ($bt === 'service_gallery') {
            // Client-supplied, live-read — same pattern as reviews_from_city
            // above (added 2026-12-22, same day as the Company Photos tab),
            // just service-scoped instead of city-scoped. content_json stays
            // empty; nothing ever reads it, the block reads $client['company_
            // photos_by_service'][$service_key] live at render time.
            $ins->execute([$pageId, $bt, $position++, 'service', 'client-supplied', '{}', '[]', '[]', 0, 'client']);
            continue;
        }
        $classification = $bt === 'niche_data_table' ? 'automatic' : 'editable';
        $ins->execute([$pageId, $bt, $position++, 'service', $classification, '{}', '[]', '[]', 0, 'generated']);
        $blockIds[] = (int) $db->lastInsertId();
    }
    foreach (['faq', 'service_area'] as $bt) {
        $classification = $bt === 'service_area' ? 'automatic' : 'editable';
        $origin = $bt === 'service_area' ? 'data' : 'generated'; // matches the regenerate branch that never rewrites origin for this one type
        $ins->execute([$pageId, $bt, $position++, 'spine', $classification, '{}', '[]', '[]', 0, $origin]);
        $blockIds[] = (int) $db->lastInsertId();
    }

    // housing_stock needs its Census dataset fetched once per city before the
    // automatic-block writer has anything to template — the same real
    // pluscities_dataset_get() every city already uses, not a special path.
    // Its own chart (homes_by_decade, if this niche has it in climate_chart_
    // ids) is generated by the unconditional pluscities_ensure_climate_chart()
    // call below, alongside every other configured chart — retired 2026-12-05
    // the separate pluscities_ensure_housing_chart() call this used to make,
    // once the bespoke Housing Snapshot it generated was retired in favor of
    // reusing that same engine (see includes/pluscities_climate_chart.php's
    // PLUSCITIES_HOUSING_ANCHORED_CHART_IDS).
    if (in_array('housing_stock', $city_block_picks, true)) {
        if (pluscities_dataset_get($city_id, 'census_acs')) {
            $st = $db->prepare('SELECT id FROM blocks WHERE page_id = ? AND block_type = "housing_stock"');
            $st->execute([$pageId]);
            if ($hsId = $st->fetchColumn()) {
                $db->prepare('UPDATE blocks SET dataset_refs = ? WHERE id = ?')
                   ->execute([json_encode([['city_id' => $city_id, 'provider' => 'census_acs']]), $hsId]);
            }
        }
    }

    // soils_geology — same prefetch pattern as housing_stock above, but its
    // own dataset (soil_sda). Deliberately NOT gated on the niche's
    // wants_soil_snapshot flag — that flag only controls the separate Soil &
    // Foundation Snapshot FURNITURE card; this is a real, independently
    // picked city-pool BLOCK, available to any niche whose driver list (or
    // manual pick) includes it, regardless of the furniture setting.
    if (in_array('soils_geology', $city_block_picks, true)) {
        require_once __DIR__ . '/../admin/infra/lib/soil_data.php';
        require_once __DIR__ . '/../admin/infra/lib/cities.php';
        if (pluscities_dataset_get($city_id, 'soil_sda')) {
            $st = $db->prepare('SELECT id FROM blocks WHERE page_id = ? AND block_type = "soils_geology"');
            $st->execute([$pageId]);
            if ($sgId = $st->fetchColumn()) {
                $db->prepare('UPDATE blocks SET dataset_refs = ? WHERE id = ?')
                   ->execute([json_encode([['city_id' => $city_id, 'provider' => 'soil_sda']]), $sgId]);
            }
        }
    }

    // Concurrent, not one-at-a-time — same mechanism the "Regenerate
    // unlocked" bulk action already proved safe at the block level (2026-12-
    // 26), moved to a shared file (pluscities_concurrency.php) 2026-12-29 so
    // page creation could reach it too. New-page block writes have no
    // cross-block dependency, same as regeneration's.
    pluscities_run_blocks_concurrently($blockIds, $actor, false);

    // Area Map — city-level furniture, drawn once per city_id and shared by
    // every client's pages for that city (includes/pluscities_area_map.php).
    // Best-effort: a city with no coordinates/nearby towns on record, or no
    // SVG converter on this box, just means no map renders later — never
    // blocks page creation.
    pluscities_ensure_city_map($city_id);

    // City Info — real Wikipedia photo + AI-written narrative, city-level
    // furniture (includes/pluscities_city_info.php). Best-effort: a city
    // Wikipedia has no lead image for still gets its narrative (and vice
    // versa) — never blocks page creation.
    pluscities_ensure_city_info($city_id);

    // Climate chart (includes/pluscities_climate_chart.php) — real NOAA
    // data, city+niche-level furniture (different niches may pick different
    // charts for the same city). Best-effort: a niche with no
    // climate_chart_id configured, or a city with no NOAA station data,
    // just means no chart renders later — never blocks page creation.
    pluscities_ensure_climate_chart($city_id, $client['niche_id'] ?? '');

    // Soil & Foundation Snapshot (includes/pluscities_soil_snapshot.php) —
    // real USDA Soil Data Access lookup, city+niche-level furniture (gated
    // on wants_soil_snapshot, same opt-in shape as climate_chart_ids).
    // Best-effort: a niche that hasn't opted in, or a point SSURGO has no
    // coverage for, just means no snapshot renders later — never blocks
    // page creation.
    pluscities_ensure_soil_snapshot($city_id, $client['niche_id'] ?? '');

    pluscities_touch_page($pageId);
    pluscities_log_event($actor, 'create_page', 'page:' . $pageId, '');
    return ['ok' => true, 'msg' => '', 'page_id' => $pageId];
}

/**
 * Launches a detached "multiple cities x multiple services" page-creation
 * job for one client — the New Client wizard's "Multiple pages" mode
 * (2026-11-26). Reuses the multisite fleet's own proven background-job
 * mechanism (includes/multisite/batch.php: ms_launch_job_now(), ms_with_
 * launch_lock(), ms_active_run()) rather than rebuilding a second detach/
 * liveness mechanism — it already solved the hard bugs (surviving an
 * apache2 restart that would otherwise SIGKILL a plain setsid child; not
 * misreading a recycled PID as "still running"). Required lazily so
 * multisite's globals/constants aren't pulled into every ordinary PlusCities
 * page view, only when a bulk job is actually launched or checked.
 *
 * The actual work (looping combos, calling pluscities_create_page() per one
 * with each service's family happy-path blocks, writing structured progress)
 * happens in the detached script, includes/pluscities_bulk_pages_cli.php —
 * this function only launches it and hands back the run_id to poll.
 *
 * $excluded_combos (added 2026-12-05, Block Library redesign step 6): a flat
 * list of "city_id|service_key" pairs to skip — the per-combo exclusion grid
 * on the New Client wizard / Add Page screens. Empty by default, same full
 * cross-product behavior as before this existed.
 *
 * @return array{run_id:string,started:bool,msg:string}
 */
function pluscities_bulk_create_pages_launch(string $client_id, array $cities, array $services, int $drive_minutes, string $actor, array $excluded_combos = []): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $client_id, $cities, $services, $drive_minutes, $actor, $excluded_combos) {
        // One bulk job at a time per client — same "is one already running"
        // guard every other detached job in this codebase uses, scoped to
        // this client's own runs dir rather than a shared one.
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A bulk job is already running for this client.'];
        }
        $runId = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/pluscities_bulk_pages_cli.php';
        $args = [
            $client_id,
            '--run-id=' . $runId,
            '--cities=' . implode(',', $cities),
            '--services=' . implode(',', $services),
            '--drive-minutes=' . $drive_minutes,
            '--actor=' . $actor,
        ];
        if ($excluded_combos) $args[] = '--exclude=' . implode(',', $excluded_combos);
        ms_launch_job_now($dir, '__PC_BULK_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/**
 * One bulk job's current status, liveness-corrected (ms_read_run() downgrades
 * a dead process still marked 'running' to 'stale' rather than leaving a
 * poller believing a killed job is still working — the exact bug this
 * project already hit once on the multisite side).
 */
function pluscities_bulk_job_status(string $client_id, string $run_id): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $run_id)) return null;
    $file = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/runs/' . $run_id . '.json';
    return ms_read_run($file);
}

/**
 * The client's own currently-running bulk job, if any — found by run_id
 * alone (not known in advance), unlike pluscities_bulk_job_status() above.
 * Backs a "Building pages…" banner on the client's own Overview screen
 * (added 2026-11-29): leaving the one-time progress-screen link before
 * bookmarking it previously meant no way back to it anywhere in the panel.
 */
function pluscities_active_bulk_run(string $client_id): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    $runsDir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/runs';
    return ms_active_run($runsDir);
}

/**
 * Launches a detached "validate"/"regenerate unlocked blocks" job — same
 * background-job mechanism as pluscities_bulk_create_pages_launch()/
 * pluscities_research_launch() above, reused as-is. Added 2026-12-23 after
 * the previous synchronous version of these two actions got killed mid-batch
 * by a Cloudflare timeout on a real client's page set, silently leaving the
 * rest of the pages unprocessed with no record of what had run — see
 * includes/pluscities_bulk_action_cli.php's own doc comment for the full
 * incident. $page_ids is whatever the caller already resolved (a checkbox
 * selection, or every page matching the current city/service filter) —
 * this function doesn't re-derive or re-authorize that list, same contract
 * admin/pluscities_pages_save.php's synchronous version already had.
 *
 * @return array{run_id:string,started:bool,msg:string}
 */
function pluscities_bulk_action_launch(string $client_id, array $page_ids, string $action, bool $force, string $actor): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $dir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/bulk_action';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['run_id' => '', 'started' => false, 'msg' => 'Could not create the job directory.'];
    }

    return ms_with_launch_lock($dir . '/.lock', function () use ($dir, $client_id, $page_ids, $action, $force, $actor) {
        // One bulk-action job at a time per client — same "is one already
        // running" guard every other detached job in this codebase uses.
        $active = ms_active_run($dir . '/runs');
        if ($active) {
            return ['run_id' => $active['run_id'], 'started' => false, 'msg' => 'A validate/regenerate job is already running for this client.'];
        }
        $runId = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $script = __DIR__ . '/pluscities_bulk_action_cli.php';
        $args = [
            $client_id,
            '--run-id=' . $runId,
            '--page-ids=' . implode(',', $page_ids),
            '--action=' . $action,
            '--actor=' . $actor,
        ];
        if ($force) $args[] = '--force';
        ms_launch_job_now($dir, '__PC_BULK_ACTION_DONE__', $script, $args);
        return ['run_id' => $runId, 'started' => true, 'msg' => ''];
    });
}

/** Same liveness-corrected status read as pluscities_bulk_job_status()/
 *  pluscities_research_job_status(), for a bulk-action (validate/regenerate)
 *  run. */
function pluscities_bulk_action_job_status(string $client_id, string $run_id): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $run_id)) return null;
    $file = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/bulk_action/runs/' . $run_id . '.json';
    $run = ms_read_run($file);
    // Real spend so far for THIS run, not an estimate — added 2026-12-29.
    // ai_usage has no run_id column (a regenerate call has no concept of
    // "which bulk run" at the point it logs), so this scopes by the one
    // thing it does have: every row for this client timestamped at or after
    // the run's own started_at. Good enough for "what is this run costing
    // me" without threading a run_id through 5 writer call sites for it.
    if ($run && ($run['action'] ?? '') === 'regenerate_unlocked' && !empty($run['started_at'])) {
        $st = pluscities_db()->prepare('SELECT COUNT(*) n, SUM(cost_usd) total FROM ai_usage WHERE client_id = ? AND created_at >= ?');
        $st->execute([$client_id, $run['started_at']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $run['ai_cost_so_far'] = round((float) ($row['total'] ?? 0), 4);
        $run['ai_calls_so_far'] = (int) ($row['n'] ?? 0);
    }
    return $run;
}

/** The client's own currently-running bulk-action job, if any — same shape
 *  as pluscities_active_bulk_run()/pluscities_active_research_run(). */
function pluscities_active_bulk_action_run(string $client_id): ?array
{
    require_once __DIR__ . '/multisite/batch.php';
    $runsDir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/bulk_action/runs';
    return ms_active_run($runsDir);
}

/**
 * Every currently-active bulk job across one agency's clients — more than
 * one really can be running at once (nothing serializes different clients'
 * jobs against each other, only same-client runs are locked one-at-a-time),
 * so this is a list, not a single result. Backs the same "Building pages…"
 * banner as pluscities_active_bulk_run() above, just agency-wide instead of
 * scoped to one client (added 2026-11-29 for Agency Overview).
 *
 * @return array<array{client_id:string,business_name:string,run:array}>
 */
function pluscities_active_bulk_runs_for_agency(string $agency_id): array
{
    $out = [];
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (!$c || ($c['agency_id'] ?? '') !== $agency_id) continue;
        $run = pluscities_active_bulk_run($c['client_id']);
        if ($run) {
            $out[] = ['client_id' => $c['client_id'], 'business_name' => $c['identity']['business_name'] ?? $c['client_id'], 'run' => $run];
        }
    }
    return $out;
}

function pluscities_compute_draft_hash(string $page_id): string
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT content_json FROM blocks WHERE page_id = ? ORDER BY position');
    $st->execute([$page_id]);
    return hash('sha256', implode('', $st->fetchAll(PDO::FETCH_COLUMN)));
}

/** Recomputes and stores the page's draft_hash, resets approval_stage, and
 *  re-runs the validator against the new hash — called by every mutation
 *  below, so a page's validation is never stale: "Approve" fails only for a
 *  genuine content problem, never because nobody clicked Validate first. */
function pluscities_touch_page(string $page_id): void
{
    $hash = pluscities_compute_draft_hash($page_id);
    pluscities_db()->prepare('UPDATE pages SET draft_hash = ?, approval_stage = "none", approved_at = "" WHERE page_id = ?')
        ->execute([$hash, $page_id]);
    pluscities_run_validator($page_id);
}

/**
 * Changes a page's own slug/URL. Draft pages change freely — nothing's
 * indexed yet, nothing to protect. A LIVE page needs $confirmed=true, since
 * there's deliberately no redirect from the old URL to the new one (see
 * project discussion, 2026-11-27) — changing a live page's slug without
 * confirming would silently 404 whatever Google already has indexed.
 */
function pluscities_set_page_slug(string $page_id, string $new_slug, string $actor, bool $confirmed): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT client_id, slug, status FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['ok' => false, 'msg' => 'Page not found.', 'needs_confirm' => false];

    $new_slug = pluscities_sanitize_slug($new_slug);
    $new_slug = '/' . trim($new_slug, '/') . '/';
    if ($new_slug === $page['slug']) return ['ok' => true, 'msg' => '', 'needs_confirm' => false];

    if (!pluscities_slug_is_unique($page['client_id'], $new_slug, $page_id)) {
        return ['ok' => false, 'msg' => "Another page already has the slug \"$new_slug\".", 'needs_confirm' => false];
    }
    if ($page['status'] === 'live' && !$confirmed) {
        return [
            'ok' => false, 'needs_confirm' => true,
            'msg' => "This page is already live at {$page['slug']} — changing this will break that exact URL "
                . "(no redirect gets created). Confirm to change it anyway.",
        ];
    }

    $db->prepare('UPDATE pages SET slug = ? WHERE page_id = ?')->execute([$new_slug, $page_id]);
    pluscities_log_event($actor, 'edit_slug', 'page:' . $page_id, "{$page['slug']} -> $new_slug");

    // Bump the client's site_rev — the plugin's manifest check compares
    // against this (pluscities_delivery_sync_if_needed(), wp-plugin/
    // pluscities-delivery/pluscities-delivery.php). Missing here until
    // 2026-12-27: a slug change alone never advanced site_rev, so the live
    // WordPress site had no signal to ever re-fetch the new URL — found live
    // re-slugging 184 real pages to the new URL pattern, every one of which
    // would have silently never reached the actual site otherwise.
    $clientFile = PLUSCITIES_CLIENTS_DIR . $page['client_id'] . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if ($client) {
        $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
        pluscities_atomic_write_json($clientFile, $client);
    }
    return ['ok' => true, 'msg' => '', 'needs_confirm' => false];
}

/**
 * Every real old slug a client's pages have ever had, mapped to each page's
 * CURRENT live slug — built from the events log (pluscities_set_page_slug()
 * already logs every 'edit_slug' as "old -> new"), not a separate table.
 * Added 2026-12-28 after a live SEO review found a real, Google-ranked page
 * (a page-10 ranking) 404ing on its pre-migration URL: the 2026-12-27 URL-
 * pattern change (see pluscities_resolve_slug()) was applied retroactively
 * to several real clients with NO redirect from old to new — accepted at
 * the time because those clients' pages were verified not yet indexed, but
 * this client's weren't checked the same way and turned out to already
 * rank. A page edited more than once collects every distinct old slug it
 * ever had (not just the immediately-prior one), since any of them could be
 * the one a search engine actually has on file; slugs containing "test"
 * (scratch/experimental edits unrelated to the real migration) are excluded.
 *
 * @return array<string,string> old slug => current slug, both leading/
 *   trailing-slash-normalized exactly as stored
 */
function pluscities_client_slug_redirects(string $client_id): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT page_id, slug FROM pages WHERE client_id = ?');
    $st->execute([$client_id]);
    $currentSlugs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $currentSlugs[$p['page_id']] = $p['slug'];
    if (!$currentSlugs) return [];

    $placeholders = implode(',', array_fill(0, count($currentSlugs), '?'));
    $targets = array_map(fn($pid) => 'page:' . $pid, array_keys($currentSlugs));
    $st2 = $db->prepare("SELECT target, detail FROM events WHERE action = 'edit_slug' AND target IN ($placeholders) ORDER BY id ASC");
    $st2->execute($targets);

    $redirects = [];
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $pageId = substr($e['target'], strlen('page:'));
        if (!preg_match('/^(.*?) -> (.*)$/', $e['detail'], $m)) continue;
        $old = $m[1];
        $current = $currentSlugs[$pageId] ?? null;
        if ($current === null || $old === $current || strpos($old, 'test') !== false) continue;
        $redirects[$old] = $current;
    }
    return $redirects;
}

/** Edit: saves content, auto-locks the block (protects a human edit from a
 *  future Regenerate silently overwriting it), origin=edited. */
function pluscities_edit_block(int $block_id, array $content, string $actor): bool
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT page_id FROM blocks WHERE id = ?');
    $st->execute([$block_id]);
    $pageId = $st->fetchColumn();
    if (!$pageId) return false;

    // A human edit is implicitly trusted for the Unsupported Claim check —
    // the validator can't mechanically verify freeform human text traces to
    // a fact the way it can an AI-generated [[fact_id]] tag, and the person
    // editing is accountable for what they write in a way raw AI output
    // isn't, so it's treated as grounded rather than falsely failing.
    $db->prepare('UPDATE blocks SET content_json = ?, locked = 1, origin = "edited", client_grounded = 1 WHERE id = ?')
       ->execute([json_encode($content), $block_id]);
    pluscities_touch_page($pageId);
    pluscities_log_event($actor, 'edit_block', 'block:' . $block_id, '');
    return true;
}

/**
 * What a block's input hash WOULD be if regenerated right now — the exact
 * same facts/clientFacts/context pluscities_regenerate_block() itself
 * computes per block type, extracted here so there is exactly ONE place
 * that answers "would a regenerate actually change anything," reused by
 * both the real regenerate skip-check and pluscities_page_research_status()
 * below. Added 2026-12-23: that status check used to ask a DIFFERENT
 * question — "does the rendered prose happen to cite every active fact" —
 * which depends on the AI's phrasing choice on a given generation, not on
 * whether the content actually reflects current research. A block
 * regenerated with up-to-date facts that simply chose not to mention one of
 * them showed as "stale" (red) even though nothing was actually wrong,
 * confirmed live on 3 of Septic Partners LLC's pages. Comparing hashes
 * instead is deterministic: either this block's content was produced from
 * today's research, or it wasn't — no dependence on what the model wrote.
 *
 * Mirrors pluscities_regenerate_block()'s own per-branch fact-sourcing
 * exactly (faq/items-shaped/editable, including cited_expert_guidance's
 * niche-wide lookup and neighborhoods' client-facts-merged dataset) — a
 * second hand-written copy of that branching would drift the moment either
 * one changed, the same anti-pattern already fixed once for driver-topic
 * resolution.
 *
 * @return array{hash:?string,has_facts:bool} hash is null for a block type
 *   with no research dimension at all (hero/overview/service_area/
 *   client-supplied/automatic/niche_data_table) — nothing to compare for
 *   those. has_facts is false when a real topic/lookup exists but nothing
 *   is currently active for it (a city/niche that's simply never been
 *   researched) — the caller's signal to report 'none', not 'stale'.
 */
function pluscities_block_current_input_hash(array $block, array $client, array $niche, array $context, array $clientFacts): array
{
    $factTopic = pluscities_block_research_topic($block['block_type']) ?? $block['block_type'];

    if ($block['block_type'] === 'faq') {
        $facts    = pluscities_fact_card_get_active('city', $block['city_id'], pluscities_block_research_topic('faq'));
        $realData = pluscities_faq_real_data_facts($block['city_id'], $client['niche_id'] ?? '');
        return ['hash' => pluscities_block_input_hash($facts, $clientFacts, $context, ['real_data' => $realData]), 'has_facts' => (bool) $facts];
    }

    $itemsShapedTypes = ['why_choose_us', 'process', 'common_problems', 'seasonal_guide', 'how_it_works'];
    if (in_array($block['block_type'], $itemsShapedTypes, true)) {
        $facts = pluscities_fact_card_get_active('city', $block['city_id'], $factTopic);
        return ['hash' => pluscities_block_input_hash($facts, $clientFacts, $context), 'has_facts' => (bool) $facts];
    }

    if ($block['classification'] === 'editable') {
        $editableClientFacts = $clientFacts;
        if ($block['block_type'] === 'cited_expert_guidance') {
            $facts = pluscities_expert_guidance_fact_cards((string) ($client['niche_id'] ?? ''), $niche, (string) $block['service_key']);
            $hasFacts = (bool) $facts;
        } elseif ($block['block_type'] === 'neighborhoods') {
            require_once __DIR__ . '/../admin/infra/lib/zippopotam.php';
            require_once __DIR__ . '/../admin/infra/lib/cities.php';
            $facts = [];
            $localAreaFacts = pluscities_local_area_client_facts($block['city_id'], (string) $block['service_key'], $context['city_label']);
            $editableClientFacts = array_merge($clientFacts, $localAreaFacts);
            $hasFacts = (bool) $localAreaFacts;
        } elseif (in_array($block['block_type'], ['hero', 'overview'], true)) {
            // No external research dimension at all — grounded entirely in
            // client facts, same as pluscities_regenerate_block()'s own
            // ternary. Still returns a real hash (so Regenerate's own skip-
            // cache keeps working for these), but has_facts is always false:
            // there is no RESEARCH freshness question to ask about a hero or
            // overview block, so the status check must never count it.
            $facts = [];
            $hasFacts = false;
        } else {
            $facts = pluscities_fact_card_get_active('city', $block['city_id'], $factTopic);
            $hasFacts = (bool) $facts;
        }
        return ['hash' => pluscities_block_input_hash($facts, $editableClientFacts, $context), 'has_facts' => $hasFacts];
    }

    return ['hash' => null, 'has_facts' => false]; // client-supplied, service_area, automatic, niche_data_table
}

/**
 * Real mutual exclusion (an OS file lock), not a timing-based retry — added
 * 2026-12-26 after confirming live that several blocks for the SAME client
 * regenerating concurrently (includes/pluscities_bulk_action_cli.php's
 * pluscities_run_blocks_concurrently(), new as of the same session) can hit
 * SQLite "database is locked" even with a few retry attempts and jitter:
 * the 15s busy_timeout pragma (admin/infra/lib/pluscities_db.php) didn't
 * reliably prevent it under this specific same-process-set write pattern.
 * A flock() held only around the actual write (never around the slow AI
 * call that produces the content) serializes just the brief moment that
 * needed it, so concurrent workers still get the real speedup — they just
 * take turns, briefly, when writing.
 */
function pluscities_acquire_client_write_lock(string $client_id)
{
    $dir = rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $fh = fopen($dir . '/.block_write.lock', 'c');
    if ($fh) flock($fh, LOCK_EX);
    return $fh;
}

function pluscities_release_client_write_lock($fh): void
{
    if ($fh) { flock($fh, LOCK_UN); fclose($fh); }
}

/**
 * Runs $fn with the client's write lock held, guaranteed released even if
 * $fn throws — found live 2026-12-26: the original acquire-write-release
 * call sequence had no try/finally, so a write that itself threw (the exact
 * "database is locked" case this lock exists to prevent) left that lock
 * UNRELEASED. The outer worker's own retry loop (includes/pluscities_
 * regenerate_block_cli.php) then called pluscities_regenerate_block() again
 * in the SAME process, which tried to acquire a lock that process itself
 * was still silently holding via a leaked file handle — fighting its own
 * earlier failure instead of cleanly retrying.
 */
function pluscities_with_client_write_lock(string $client_id, callable $fn)
{
    $fh = pluscities_acquire_client_write_lock($client_id);
    try {
        return $fn();
    } finally {
        pluscities_release_client_write_lock($fh);
    }
}

/**
 * Applies one block's write that pluscities_regenerate_block() computed but
 * didn't perform (called with $defer_write=true) — the content/citation work
 * (the slow part) already happened in a worker process; this just runs the
 * actual UPDATE/touch/log, meant to be called ONLY from the single parent
 * process that owns a bulk job, one pending write at a time. No locking
 * needed here: a single process doing its own writes serially can't collide
 * with itself, which is the whole point of deferring writes to it instead of
 * letting N worker processes write concurrently.
 */
function pluscities_apply_pending_block_write(int $block_id, array $pending, string $page_id, string $actor): void
{
    pluscities_db()->prepare($pending['sql'])->execute($pending['params']);
    pluscities_touch_page($page_id);
    pluscities_log_event($actor, 'regenerate_block', 'block:' . $block_id, '');
}

/** Regenerate: unlocked blocks only, re-runs the writer against the block's
 *  current fact cards/dataset. $defer_write=true (bulk CLI concurrent path
 *  only) returns the write descriptor instead of performing it — see
 *  pluscities_apply_pending_block_write(). Default false preserves today's
 *  exact behavior for every other caller (single-page regenerate, etc). */
function pluscities_regenerate_block(int $block_id, string $actor, bool $force = false, bool $defer_write = false): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT b.*, p.city_id, p.service_key, p.client_id FROM blocks b JOIN pages p ON p.page_id = b.page_id WHERE b.id = ?');
    $st->execute([$block_id]);
    $block = $st->fetch(PDO::FETCH_ASSOC);
    if (!$block) return ['ok' => false, 'msg' => 'Block not found.'];
    if ((int) $block['locked'] === 1) return ['ok' => false, 'msg' => 'This block is locked — unlock it first.'];

    // Every write site below goes through this instead of writing directly —
    // $defer_write=true (the concurrent bulk CLI path) hands the write back
    // as a plain descriptor instead of performing it, so N worker processes
    // never touch the database at all; $defer_write=false (every other
    // caller, unchanged) performs it immediately, same as always.
    $doWrite = function (string $sql, array $params) use ($defer_write, $block, $actor, $block_id) {
        if ($defer_write) {
            return ['ok' => true, 'msg' => '', 'pending_write' => ['sql' => $sql, 'params' => $params], 'page_id' => $block['page_id']];
        }
        pluscities_with_client_write_lock($block['client_id'], function () use ($sql, $params, $block, $actor, $block_id) {
            pluscities_db()->prepare($sql)->execute($params);
            pluscities_touch_page($block['page_id']);
            pluscities_log_event($actor, 'regenerate_block', 'block:' . $block_id, '');
        });
        return ['ok' => true, 'msg' => ''];
    };
    // ok => true, not false — this isn't an error, it's the correct outcome
    // for this block type (reviews_from_city/service_gallery read live data,
    // never AI-written). Confirmed live 2026-12-23: a bulk regenerate across
    // every unlocked block counted this as a real "failed" block on every
    // single page that has one, with no way to tell it apart from a genuine
    // problem. 'skipped' in the message (not just 'nothing to regenerate')
    // so the same str_contains() check every caller already uses to detect
    // a no-op treats this the same way as an unchanged cache-skip.
    if ($block['classification'] === 'client-supplied') return ['ok' => true, 'msg' => 'Nothing to regenerate — this block is the client\'s own content (skipped).'];

    $client  = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $block['client_id'] . '.json'), true) ?: [];
    $niche   = pluscities_niche_resolved($client['niche_id'] ?? '') ?: [];
    // Real "Dermal Fillers", not the internal service_key slug — same
    // "normalize before it ever reaches a prompt" reasoning as city_label
    // below, found live 2026-11-27: every hero/overview prompt was passing
    // the raw slug (e.g. "dermal-fillers") into "Service: ..." instead of
    // the niche's own real label.
    //
    // $primaryKeyword is the SAME field (and the same slug/fallback) that
    // drives {primary_keyword} in pluscities_resolve_slug() — used below for
    // the hero H1 specifically, deliberately not $serviceLabel, per Scott's
    // direct ask: the H1 should read "{primary keyword} in {City}, {ST}" on
    // every page, same keyword the URL itself is built from, not whichever
    // wording the niche's display label happens to use.
    $serviceLabel = $block['service_key'];
    $primaryKeyword = $block['service_key'];
    $secondaryKeywords = [];
    foreach ($niche['services'] ?? [] as $svc) {
        if (($svc['slug'] ?? '') === $block['service_key']) {
            $serviceLabel = $svc['label'];
            $primaryKeyword = trim((string) ($svc['primary_keyword'] ?? '')) ?: $svc['slug'];
            $secondaryKeywords = $svc['secondary_keywords'] ?? [];
            break;
        }
    }
    // Real "Frisco, TX" label, not the internal city_id slug — every AI
    // writer prompt below says "City: {$context['city_label']}" and a model
    // fed "bedford-tx" verbatim sometimes echoed it back uncorrected (e.g.
    // "Bedford-TX" in generated body text) instead of reliably normalizing
    // it itself. Same function pluscities_sync.php/pluscities_schema.php
    // already use for the real visible city name.
    $context = [
        'client_id' => $block['client_id'],
        'city_label' => pluscities_city_label($block['city_id']),
        'service_label' => $serviceLabel,
        'business_name' => $client['identity']['business_name'] ?? '',
        'primary_keyword' => $primaryKeyword,
        'secondary_keywords' => $secondaryKeywords,
        'business_model' => $client['business_model'] ?? 'company',
    ];
    // A per-service "angle" content-writing hint used to be set here, sourced
    // from the retired driver system's authored angles (docs/pluscities-
    // niche-to-page-architecture.md) — removed 2026-12-05 along with it.
    // Every writer prompt below already treats a missing 'angle' key as "no
    // change from today," same as every non-adopting niche already experienced.
    $clientFacts = pluscities_client_facts_for_writer($client, $niche);

    // Service area + links is pure structural data — no writer call, nothing
    // to regenerate in the AI sense, just rebuilt from the current record.
    // Skip-if-unchanged added 2026-12-23: this (and the two branches below)
    // used to write and pluscities_touch_page() unconditionally on every
    // regenerate, with no cache at all — confirmed live, this is why a page
    // whose Researched/Up to Date dots were already green could still show
    // "N regenerated" and flip Approved/Published back to pending: this
    // block touched the page regardless of whether its own output had
    // actually changed. Deterministic/no-AI blocks compare their freshly
    // computed output directly against what's stored instead of a separate
    // input hash — simpler and exactly as reliable, since there's no AI
    // non-determinism to account for.
    if ($block['block_type'] === 'service_area') {
        $pageStmt = $db->prepare('SELECT * FROM pages WHERE page_id = ?');
        $pageStmt->execute([$block['page_id']]);
        $page   = $pageStmt->fetch(PDO::FETCH_ASSOC);
        $niche  = pluscities_niche_resolved($client['niche_id'] ?? '') ?? [];
        $result = pluscities_write_service_area_block($client, $page, $niche);
        $newJson = json_encode($result['content']);
        if (!$force && $newJson === $block['content_json']) {
            return ['ok' => true, 'msg' => 'No change since the last generation — skipped.'];
        }
        return $doWrite('UPDATE blocks SET content_json = ? WHERE id = ?', [$newJson, $block_id]);
    }

    // Automatic, same discipline as service_area above — no AI call, every
    // real number (distance, which city is "core") already lives on the
    // client record, nothing for a model to add. See pluscities_resolve_
    // spine_block_type()'s doc comment for how a page ends up with this
    // instead of a regular hero.
    if ($block['block_type'] === 'hero_nearby') {
        $pageStmt = $db->prepare('SELECT * FROM pages WHERE page_id = ?');
        $pageStmt->execute([$block['page_id']]);
        $page   = $pageStmt->fetch(PDO::FETCH_ASSOC);
        $niche  = pluscities_niche_resolved($client['niche_id'] ?? '') ?? [];
        $result = pluscities_write_hero_nearby_block($client, $page, $niche);
        $newJson = json_encode($result['content']);
        if (!$force && $newJson === $block['content_json']) {
            return ['ok' => true, 'msg' => 'No change since the last generation — skipped.'];
        }
        return $doWrite('UPDATE blocks SET content_json = ? WHERE id = ?', [$newJson, $block_id]);
    }

    if ($block['block_type'] === 'faq') {
        $facts    = pluscities_fact_card_get_active('city', $block['city_id'], pluscities_block_research_topic('faq'));
        $realData = pluscities_faq_real_data_facts($block['city_id'], $client['niche_id'] ?? '');
        $inputHash = pluscities_block_current_input_hash($block, $client, $niche, $context, $clientFacts)['hash'];
        if (!$force && $inputHash === ($block['input_hash'] ?? '')) {
            return ['ok' => true, 'msg' => 'No change in research or client facts since the last generation — skipped.'];
        }
        $result   = pluscities_write_faq_block($facts, $clientFacts, $context, $realData);
        if ($result['ok']) $result['content'] = pluscities_apply_phrase_replacements($result['content'], $niche);
        if ($result['ok'] && pluscities_content_needs_retry($result['content'], $result['fact_ids'], $block['block_type'], $client, $niche, $block['city_id'])) {
            $retry = pluscities_write_faq_block($facts, $clientFacts, $context, $realData);
            if ($retry['ok']) {
                $retry['content'] = pluscities_apply_phrase_replacements($retry['content'], $niche);
                $result = $retry;
            }
        }
        if (!$result['ok']) return ['ok' => false, 'msg' => $result['msg']];
        return $doWrite(
            'UPDATE blocks SET content_json = ?, fact_ids = ?, input_hash = ?, generated_at = ?, origin = "generated", client_grounded = 1 WHERE id = ?',
            [json_encode($result['content']), json_encode($result['fact_ids']), $inputHash, gmdate('c'), $block_id]
        );
    }

    // Items-shaped blocks (Tier 2, 2026-11-25/26): a list of {heading, body}
    // items instead of one heading+body — why_choose_us was the pilot;
    // process (numbered steps) and common_problems (an icon grid) are the
    // same shape/validation pattern, just a different instruction to
    // pluscities_write_items_block(). Same fact-sourcing call every other
    // editable city block already uses — only the writer and the returned
    // shape change, not where its facts come from.
    $itemsInstructions = [
        'why_choose_us' => 'Write 3-4 short, distinct reasons a customer should choose this business, for a '
            . 'local-service landing page\'s "Why choose us" section. Each reason needs its own short '
            . 'heading (2-5 words) and a 1-2 sentence body.',
        'process' => 'Write 3-5 sequential steps describing what actually happens when this business comes '
            . 'to do the work, in the order they happen (e.g. inspection, then the work itself, then '
            . 'follow-up), for a local-service landing page\'s "Our Process" section. Each step needs its '
            . 'own short heading (2-4 words, e.g. "Initial Inspection") and a 1-2 sentence body.',
        'common_problems' => 'Write 3-4 distinct, common problems or issues this service addresses, for a '
            . 'local-service landing page\'s "Common Problems" section. Each problem needs its own short '
            . 'heading (2-5 words naming the problem) and a 1-2 sentence body describing it.',
        'seasonal_guide' => 'Write exactly 4 items, one for each season (Spring, Summer, Fall, Winter in that '
            . 'order), describing what this service actually looks like in that season for this city, for a '
            . 'local-service landing page\'s "Seasonal Guide" section. Each item\'s heading must be the '
            . 'season name (e.g. "Spring") and the body is a 1-2 sentence description of that season\'s '
            . 'specific risk/need and how this business addresses it.',
        // Added 2026-12-22 alongside the niche-wide diagram slot, Scott's
        // explicit ask: a diagram + bullets explaining HOW the service
        // works, with the text tied to the city. Deliberately scoped apart
        // from 'process' (which is about what the BUSINESS does when they
        // arrive) — this is about the underlying mechanism/system itself,
        // so the two blocks can sit on the same page without repeating each
        // other. The "tie it to the city" part needs no new mechanism: the
        // shared prompt below already injects the real local angle/keyword
        // instruction for every items-block, same as process/common_problems.
        'how_it_works' => 'Write 3-4 short bullet points explaining HOW this service or system actually works '
            . 'mechanically — the underlying process itself (e.g. what physically happens inside the system, '
            . 'not what the business\'s technicians do when they show up — that is a DIFFERENT section on this '
            . 'same page, never repeat it here). Written for a homeowner with no technical background, for a '
            . 'local-service landing page\'s "How It Works" section. Each item needs its own short heading '
            . '(2-5 words) and a 1-2 sentence body. Tie this to the specific city only where it is genuinely '
            . 'relevant (e.g. a real local factor that actually changes how this works here) — never force a '
            . 'city connection that would not naturally belong in a plain explanation of how something works.',
    ];
    // Fact-topic lookups are the block's own type name by convention —
    // except where the driver library (includes/pluscities_driver_library.php)
    // names a different REAL research topic for this block type (e.g.
    // seasonal_guide's real topic is "seasons", hoa_rules' is "hoa") — a
    // real, previously-silent bug: the block's own name was used as the
    // topic key regardless, so these two block types never found the fact
    // cards their own research was meant to attach to. Fixed once, here,
    // generalized from the driver library rather than a hand-maintained
    // override map (the exact anti-pattern already fixed once in
    // pluscities_niche_resolved() — no reason to reintroduce it here).
    $factTopic = pluscities_block_research_topic($block['block_type']) ?? $block['block_type'];
    if (isset($itemsInstructions[$block['block_type']])) {
        $facts  = pluscities_fact_card_get_active('city', $block['city_id'], $factTopic);
        $inputHash = pluscities_block_current_input_hash($block, $client, $niche, $context, $clientFacts)['hash'];
        if (!$force && $inputHash === ($block['input_hash'] ?? '')) {
            return ['ok' => true, 'msg' => 'No change in research or client facts since the last generation — skipped.'];
        }
        $result = pluscities_write_items_block($itemsInstructions[$block['block_type']], $facts, $clientFacts, $context);
        if ($result['ok']) $result['content'] = pluscities_apply_phrase_replacements($result['content'], $niche);
        if ($result['ok'] && pluscities_content_needs_retry($result['content'], $result['fact_ids'], $block['block_type'], $client, $niche, $block['city_id'])) {
            $retry = pluscities_write_items_block($itemsInstructions[$block['block_type']], $facts, $clientFacts, $context);
            if ($retry['ok']) {
                $retry['content'] = pluscities_apply_phrase_replacements($retry['content'], $niche);
                $result = $retry;
            }
        }
        if (!$result['ok']) return ['ok' => false, 'msg' => $result['msg']];
        return $doWrite(
            'UPDATE blocks SET content_json = ?, fact_ids = ?, input_hash = ?, generated_at = ?, origin = "generated", client_grounded = 1 WHERE id = ?',
            [json_encode($result['content']), json_encode($result['fact_ids']), $inputHash, gmdate('c'), $block_id]
        );
    }

    if ($block['classification'] === 'editable') {
        // hero/overview make no externally-sourced claims (client facts
        // only); permits-style city blocks are grounded in the matching
        // fact-card topic — $factTopic above already resolves the real
        // topic name via the driver library where one differs from the
        // block's own type name (e.g. hoa_rules -> "hoa"). cited_expert_
        // guidance is its own case, added 2026-12-22: it has no driver-
        // library entry (national-agency guidance isn't a per-city research
        // topic), so it's grounded in a niche-wide fact instead, picked by
        // this page's service via pluscities_expert_guidance_fact_cards().
        $editableClientFacts = $clientFacts;
        if ($block['block_type'] === 'cited_expert_guidance') {
            $facts = pluscities_expert_guidance_fact_cards((string) ($client['niche_id'] ?? ''), $niche, (string) $block['service_key']);
        } elseif ($block['block_type'] === 'neighborhoods') {
            // A plain city dataset, not a fact-card topic — real ZIP/landmark/
            // neighborhood names are a property of the CITY, not researched
            // per niche, so there's nothing to look up by $factTopic here.
            // Merged into client_facts (not $facts) because these are precise
            // strings (a ZIP code, a proper noun) that must render verbatim,
            // same trust tier client_facts already gives a phone number.
            // zip_codes is a live-fetch-capable dataset provider (unlike
            // landmarks, which is cache-read only here) — same require-before-
            // first-read pattern soils_geology already needs (line ~524),
            // without it pluscities_dataset_get()'s function_exists guard
            // silently no-ops on a cold cache instead of ever fetching.
            require_once __DIR__ . '/../admin/infra/lib/zippopotam.php';
            require_once __DIR__ . '/../admin/infra/lib/cities.php';
            $facts = [];
            $editableClientFacts = array_merge($clientFacts, pluscities_local_area_client_facts($block['city_id'], (string) $block['service_key'], $context['city_label']));
        } elseif (isset($niche['niche_research_topic_catalog'][$factTopic])) {
            // Same reasoning as cited_expert_guidance above: a topic the niche
            // has configured in its OWN research catalog (cost_factors,
            // maintenance, climate_data, etc.) is niche-wide, not a per-city
            // fact — the 6 universal city topics (permits, hoa, seasons,
            // hazards, neighborhoods, utilities) are the only ones safe to
            // share across every niche as a generic city fact. Added
            // 2026-12-26 after these block types were found permanently
            // skipping regeneration with no mechanism to ever populate them.
            //
            // A city CAN still have its own more-specific fact that overrides
            // the niche-wide default — checked first, same 'city' scope every
            // universal topic already uses, just keyed by this niche-specific
            // topic name. Found live 2026-12-26: a niche-wide "maintenance"
            // fact (a South Carolina agency's pumping-interval guidance)
            // showed up on an Ohio client's page whose own city actually has a
            // real, different local rule (Aurora's own cleaning-reimbursement
            // ordinance) — this lets that one city get researched with its
            // real local fact while every other city still gets the
            // niche-wide default, same mechanism, no per-niche special case.
            $facts = pluscities_fact_card_get_active('city', $block['city_id'], $factTopic)
                ?: pluscities_fact_card_get_active('niche', (string) ($client['niche_id'] ?? ''), $factTopic);
        } else {
            $facts  = in_array($block['block_type'], ['hero', 'overview', 'before_the_tech_arrives'], true)
                ? [] : pluscities_fact_card_get_active('city', $block['city_id'], $factTopic);
        }
        // Citation-style blocks whose whole point is restating a real
        // researched fact (hazards/permits/hoa_rules/utilities/cost_factors/
        // maintenance/cited_expert_guidance) have nothing honest to say once
        // $facts is empty — client facts alone (a phone number, a business
        // name) don't justify a "what does research say" section.
        // hero/overview/neighborhoods are excluded: those are ALWAYS fact-
        // card-empty by design (client-facts-only sections above), not "not
        // yet researched." Found live 2026-12-26: without this, the writer
        // was asked to write "an authority says X" (or "this city's climate
        // affects X") with zero real facts to cite — the prompt already
        // tells it to fall back to plain, unattributed text in that case,
        // but it sometimes invents a plausible-looking fact_id instead, which
        // then burns a second retry call before failing anyway with a less
        // honest "the writer hallucinated" message instead of the real
        // "nothing researched yet" one.
        // before_the_tech_arrives joined this exempt list 2026-12-26 — its
        // whole content (shut off the water main, stay clear of wet
        // electrical areas, photograph damage for insurance) is universal
        // homeowner safety advice, not a location-specific claim needing
        // attribution, same category as hero/overview rather than permits/
        // cost_factors. Found live: adding the block to a real page failed
        // outright with "no researched fact available" and no way to ever
        // populate one, since nothing in this niche's catalogs was ever
        // meant to back this block type.
        // climate_data joined this exempt list 2026-12-27 — the original
        // version of this comment listed it as needing a fact card too, but
        // that was wrong: its driver entry marks it 'dataset'-sourced (NOAA),
        // not 'research'-sourced, so a 'climate_data'-topic fact card was
        // never populated by anything and never will be. Its real cited
        // numbers already live in the climate chart + per-service caption
        // (a separate system), not this prose section, which was always
        // general knowledge, not a location-specific claim needing
        // attribution. Found live: this block got permanently stuck on
        // stale pre-2026-12-26 content (including a since-fixed phone-
        // formatting bug) with no way to ever regenerate it.
        if (!$facts && !in_array($block['block_type'], ['hero', 'overview', 'neighborhoods', 'before_the_tech_arrives', 'climate_data'], true)) {
            return ['ok' => false, 'msg' => 'No researched fact available for this topic yet — skipped rather than asking the writer to cite something that does not exist.'];
        }
        $inputHash = pluscities_block_current_input_hash($block, $client, $niche, $context, $clientFacts)['hash'];
        if (!$force && $inputHash === ($block['input_hash'] ?? '')) {
            return ['ok' => true, 'msg' => 'No change in research or client facts since the last generation — skipped.'];
        }
        $result = pluscities_write_editable_block($block['block_type'], pluscities_editable_block_topic_hint($block['block_type']), $facts, $editableClientFacts, $context);
        if ($result['ok']) $result['content'] = pluscities_apply_phrase_replacements($result['content'], $niche);
        if ($result['ok'] && pluscities_content_needs_retry($result['content'], $result['fact_ids'], $block['block_type'], $client, $niche, $block['city_id'])) {
            $retry = pluscities_write_editable_block($block['block_type'], pluscities_editable_block_topic_hint($block['block_type']), $facts, $editableClientFacts, $context);
            if ($retry['ok']) {
                $retry['content'] = pluscities_apply_phrase_replacements($retry['content'], $niche);
                $result = $retry;
            }
        }
        if (!$result['ok']) return ['ok' => false, 'msg' => $result['msg']];
        // The hero H1 is the one real keyword-match moment on the page — the
        // AI writes a fine BODY paragraph, but left to its own phrasing it's
        // inconsistent page to page (one real example found live 2026-11-27:
        // "Dermal Fillers in Galveston, TX" on one city, "Refresh Your Look
        // With Dermal Fillers in Corpus Christi" on another, same service,
        // same niche). Forced deterministic here, same "don't trust the model
        // for something that needs to be exactly right" reasoning as the SEO
        // title in pluscities_sync.php — not re-prompted, since a prompt
        // instruction is a request, not a guarantee.
        if ($block['block_type'] === 'hero' && is_array($result['content'])) {
            // primary_keyword is stored lowercase (it's SEO text, not display
            // text — see Niche Library) — title-cased only here, for the H1.
            $result['content']['heading'] = pluscities_title_case($primaryKeyword) . ' in ' . $context['city_label'];
        }
        return $doWrite(
            'UPDATE blocks SET content_json = ?, fact_ids = ?, input_hash = ?, generated_at = ?, origin = "generated", client_grounded = 1 WHERE id = ?',
            [json_encode($result['content']), json_encode($result['fact_ids']), $inputHash, gmdate('c'), $block_id]
        );
    } elseif ($block['block_type'] === 'niche_data_table') {
        // Niche-wide, not city-specific — the same reference table every
        // client in this niche shares, so there's no per-city dataset to
        // re-fetch, just the niche blueprint's own current content.
        $niche  = pluscities_niche_resolved($client['niche_id'] ?? '') ?: [];
        $result = pluscities_write_niche_data_table_block($niche);
        if (!$result['ok']) return ['ok' => false, 'msg' => $result['msg']];
        $newJson = json_encode($result['content']);
        if (!$force && $newJson === $block['content_json']) {
            return ['ok' => true, 'msg' => 'No change since the last generation — skipped.'];
        }
        return $doWrite('UPDATE blocks SET content_json = ?, origin = "data" WHERE id = ?', [$newJson, $block_id]);
    } else { // automatic
        $refs    = json_decode($block['dataset_refs'], true) ?: [];
        $dataset = $refs ? pluscities_dataset_get($refs[0]['city_id'], $refs[0]['provider']) : null;
        // Input hash, checked BEFORE calling the writer — not an output
        // comparison like service_area/niche_data_table above. This writer
        // calls Anthropic for one general intro sentence (soils_geology/
        // housing_stock/utilities all share that "AI sentence + verbatim
        // data" shape), so its own OUTPUT genuinely varies call to call even
        // when the underlying dataset hasn't changed at all — confirmed
        // live: housing_stock kept showing "regenerated" on every single
        // run while its 17 siblings correctly settled into "skipped."
        // Hashing the dataset+context instead means the real input is what
        // decides staleness, the same principle the editable/faq/items
        // branches already use, and the AI call itself is skipped too, not
        // just the DB write.
        $inputHash = pluscities_block_input_hash($dataset ?? [], [], $context);
        if (!$force && $inputHash === ($block['input_hash'] ?? '')) {
            return ['ok' => true, 'msg' => 'No change since the last generation — skipped.'];
        }
        $result  = pluscities_write_automatic_block($block['block_type'], $dataset ?? [], $context);
        return $doWrite('UPDATE blocks SET content_json = ?, input_hash = ?, origin = "data" WHERE id = ?', [json_encode($result['content']), $inputHash, $block_id]);
    }
}

/** Swap: unlocked blocks only, changes block_type within the same pool.
 *  Real pool-membership validation added 2026-11-22 — this previously had
 *  NONE at all (the doc comment claimed "Phase 1 only checks the pool
 *  matches," but the actual code never did; a real gap, not a stale
 *  comment to just reword). Regenerates content for the new type
 *  immediately so the block is never left showing stale content for a type
 *  it no longer is. */
function pluscities_swap_block(int $block_id, string $new_block_type, string $actor): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT b.*, p.client_id FROM blocks b JOIN pages p ON p.page_id = b.page_id WHERE b.id = ?');
    $st->execute([$block_id]);
    $block = $st->fetch(PDO::FETCH_ASSOC);
    if (!$block) return ['ok' => false, 'msg' => 'Block not found.'];
    if ((int) $block['locked'] === 1) return ['ok' => false, 'msg' => 'This block is locked — unlock it first.'];

    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $block['client_id'] . '.json'), true) ?: [];
    $niche  = pluscities_niche_resolved($client['niche_id'] ?? '') ?? [];
    // Pickable subsets only — swapping INTO an always-on type (whatever a
    // niche's family marks always_city_blocks/always_service_blocks) would
    // create a duplicate block_type on the page, since pluscities_create_
    // page() already always-includes them. Both $niche['city_blocks'] and
    // $niche['service_blocks'] already have their family's always-on blocks
    // subtracted by pluscities_niche_resolved().
    $pool = $block['pool'] === 'service'
        ? ($niche['service_blocks'] ?? [])
        : ($niche['city_blocks'] ?? []);
    if (!in_array($new_block_type, $pool, true)) {
        return ['ok' => false, 'msg' => '"' . $new_block_type . '" is not in this block\'s pool.'];
    }

    $db->prepare('UPDATE blocks SET block_type = ? WHERE id = ?')->execute([$new_block_type, $block_id]);
    pluscities_log_event($actor, 'swap_block', 'block:' . $block_id, 'to ' . $new_block_type);
    return pluscities_regenerate_block($block_id, $actor);
}

/**
 * Adds a block type the page's niche/service pool carries but the page
 * itself was never built with — the missing counterpart to pluscities_swap_
 * block() above (which only replaces a block already on the page) and
 * pluscities_create_page() (which only ever builds whatever happy-path set
 * was in effect at creation time). Added 2026-12-22 to backfill septic's
 * already-live pages after permits/niche_data_table/maintenance were
 * promoted into septic's own happy-path override — existing pages don't
 * pick up a niche's happy-path change retroactively, same as every other
 * furniture/content piece in this engine (see docs/pluscities-niche-to-
 * page-architecture.md's backfill discipline).
 *
 * Idempotent — returns ok=false (not an error) if the page already has this
 * block type. Inserts at the END of its own pool section (right before
 * whatever already comes next in that section), not at a specific planned
 * position — a safer default than reordering a live, already-approved
 * page's existing blocks to match some ideal sequence exactly.
 *
 * Not wired for housing_stock/soils_geology — those need their dataset_refs
 * prefetched the same way pluscities_create_page() does separately after
 * insertion; out of scope until this path is actually used for either.
 *
 * @return array{ok:bool,msg:string,block_id:?int}
 */
function pluscities_add_missing_block(string $page_id, string $block_type, string $actor): array
{
    $db = pluscities_db();
    $pageStmt = $db->prepare('SELECT * FROM pages WHERE page_id = ?');
    $pageStmt->execute([$page_id]);
    $page = $pageStmt->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['ok' => false, 'msg' => 'Page not found.', 'block_id' => null];

    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $page['client_id'] . '.json'), true);
    if (!$client) return ['ok' => false, 'msg' => 'Client not found.', 'block_id' => null];
    $niche = pluscities_niche_resolved_for_service($client['niche_id'] ?? '', $page['service_key']);
    if (!$niche) return ['ok' => false, 'msg' => 'Niche not found.', 'block_id' => null];

    $existing = $db->prepare('SELECT id FROM blocks WHERE page_id = ? AND block_type = ?');
    $existing->execute([$page_id, $block_type]);
    if ($existing->fetchColumn()) return ['ok' => false, 'msg' => 'This page already has that block.', 'block_id' => null];

    $isCity          = in_array($block_type, $niche['city_blocks'] ?? [], true);
    $isService       = in_array($block_type, $niche['service_blocks'] ?? [], true);
    $isAlwaysCity    = in_array($block_type, $niche['always_city_blocks'] ?? [], true);
    $isAlwaysService = in_array($block_type, $niche['always_service_blocks'] ?? [], true);
    if (!$isCity && !$isService && !$isAlwaysCity && !$isAlwaysService) {
        return ['ok' => false, 'msg' => '"' . $block_type . '" is not in this niche\'s resolved pool.', 'block_id' => null];
    }
    $pool = ($isCity || $isAlwaysCity) ? 'city' : 'service';

    $rowsStmt = $db->prepare('SELECT id, block_type, position, pool FROM blocks WHERE page_id = ? ORDER BY position');
    $rowsStmt->execute([$page_id]);
    $blocks = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Insert right after the last existing row of the SAME pool section; if
    // this page has none yet, right after 'overview' (city) or right after
    // the last city-pool row (service) — mirrors pluscities_create_page()'s
    // own front-to-back ordering: spine-front, city, service, spine-back.
    $insertAfter = -1;
    foreach ($blocks as $b) {
        if ($b['pool'] === $pool) $insertAfter = (int) $b['position'];
    }
    if ($insertAfter === -1) {
        foreach ($blocks as $b) {
            if ($pool === 'city' && $b['block_type'] === 'overview') $insertAfter = (int) $b['position'];
            if ($pool === 'service' && $b['pool'] === 'city') $insertAfter = max($insertAfter, (int) $b['position']);
        }
    }
    $insertPosition = $insertAfter + 1;

    $db->prepare('UPDATE blocks SET position = position + 1 WHERE page_id = ? AND position >= ?')
       ->execute([$page_id, $insertPosition]);

    if (in_array($block_type, ['reviews_from_city', 'service_gallery'], true)) {
        // Live-read at render time (see pluscities_create_page()'s own
        // comment) — nothing to snapshot here either.
        $ins = $db->prepare('INSERT INTO blocks (page_id, block_type, position, pool, classification, content_json, fact_ids, dataset_refs, locked, origin) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $ins->execute([$page_id, $block_type, $insertPosition, $pool, 'client-supplied', '{}', '[]', '[]', 0, 'client']);
        $blockId = (int) $db->lastInsertId();
        pluscities_touch_page($page_id);
        pluscities_log_event($actor, 'add_missing_block', 'block:' . $blockId, 'page:' . $page_id . ' type:' . $block_type);
        return ['ok' => true, 'msg' => '', 'block_id' => $blockId];
    }

    $classification = in_array($block_type, ['housing_stock', 'soils_geology', 'niche_data_table'], true) ? 'automatic' : 'editable';
    $ins = $db->prepare('INSERT INTO blocks (page_id, block_type, position, pool, classification, content_json, fact_ids, dataset_refs, locked, origin) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $ins->execute([$page_id, $block_type, $insertPosition, $pool, $classification, '{}', '[]', '[]', 0, 'generated']);
    $blockId = (int) $db->lastInsertId();

    $result = pluscities_regenerate_block($blockId, $actor);
    if (!$result['ok']) {
        // Leave the block in place with empty content rather than silently
        // removing it — same "surfaces as an informational note, not a
        // skip" discipline pluscities_create_page() already follows; an
        // operator can see and retry it from the page editor same as any
        // other failed regeneration.
        return ['ok' => true, 'msg' => 'Block added, but content generation failed: ' . $result['msg'], 'block_id' => $blockId];
    }

    pluscities_touch_page($page_id);
    pluscities_log_event($actor, 'add_missing_block', 'block:' . $blockId, 'page:' . $page_id . ' type:' . $block_type);
    return ['ok' => true, 'msg' => '', 'block_id' => $blockId];
}

/**
 * Which block types this page's niche/service pool currently expects
 * (always-on + happy-path, both pools) that this specific page doesn't
 * already have — the same comparison pluscities_add_missing_block() exists
 * to act on, factored out so the client health summary and the backfill
 * batch below can both ask "is this page behind" without duplicating the
 * expected-set logic. Returns [] for a page/client/niche that can't be
 * resolved, same graceful-empty convention as this file's other read helpers.
 *
 * @return string[] block_type slugs this page is missing
 */
function pluscities_page_missing_blocks(string $page_id): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT client_id, service_key FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) return [];

    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $page['client_id'] . '.json'), true);
    if (!$client) return [];
    $niche = pluscities_niche_resolved_for_service($client['niche_id'] ?? '', $page['service_key']);
    if (!$niche) return [];

    $expected = array_values(array_unique(array_merge(
        $niche['happy_path_city_blocks'] ?? [], $niche['always_city_blocks'] ?? [],
        $niche['happy_path_service_blocks'] ?? [], $niche['always_service_blocks'] ?? []
    )));
    // Per-client denylist (see pluscities_create_page()'s own comment on
    // $client['blocks_off']) narrows the niche's expected set the same way
    // at backfill time as it does at creation time — otherwise a client who
    // turned a block off would just get it silently re-added the next time
    // someone clicks Backfill.
    if (!empty($client['blocks_off'])) $expected = array_values(array_diff($expected, $client['blocks_off']));

    $haveStmt = $db->prepare('SELECT block_type FROM blocks WHERE page_id = ?');
    $haveStmt->execute([$page_id]);
    $have = $haveStmt->fetchAll(PDO::FETCH_COLUMN);

    return array_values(array_diff($expected, $have));
}

/**
 * The reverse of pluscities_page_missing_blocks() — city/service-pool
 * blocks a page currently HAS that the niche no longer expects (e.g. a
 * block demoted out of the happy-path, or denylisted outright), added
 * 2026-12-22 when Septic's `seasonal_guide` was cut after being found
 * structurally ungroundable and redundant with the real NOAA charts.
 * Never touches spine blocks (hero/overview/faq/service_area always stay)
 * and never touches a LOCKED block — a lock is a deliberate human decision
 * that this mechanism must not silently override, same discipline
 * pluscities_backfill_client_missing_blocks() already applies at the whole-
 * page level, just extended to the individual-block level here.
 *
 * @return string[] block_type slugs this page has that should be removed
 */
function pluscities_page_extra_blocks(string $page_id): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT client_id, service_key FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) return [];

    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $page['client_id'] . '.json'), true);
    if (!$client) return [];
    $niche = pluscities_niche_resolved_for_service($client['niche_id'] ?? '', $page['service_key']);
    if (!$niche) return [];

    $expected = array_values(array_unique(array_merge(
        $niche['happy_path_city_blocks'] ?? [], $niche['always_city_blocks'] ?? [],
        $niche['happy_path_service_blocks'] ?? [], $niche['always_service_blocks'] ?? []
    )));
    // Per-client denylist — see pluscities_create_page()'s comment on
    // $client['blocks_off']. A block the client turned off is "extra" here
    // the same way a niche-level cut already is, not left alone.
    if (!empty($client['blocks_off'])) $expected = array_values(array_diff($expected, $client['blocks_off']));

    $rowsStmt = $db->prepare("SELECT block_type, locked FROM blocks WHERE page_id = ? AND pool IN ('city','service')");
    $rowsStmt->execute([$page_id]);
    $extra = [];
    foreach ($rowsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((int) $row['locked'] === 1) continue;
        if (!in_array($row['block_type'], $expected, true)) $extra[] = $row['block_type'];
    }
    return $extra;
}

/**
 * Removes one block from one page outright — the missing counterpart to
 * pluscities_add_missing_block() (added 2026-12-22, same day, for the exact
 * same reason: a niche-level block decision needs a real way to reach
 * already-built pages, not just new ones). Re-numbers the remaining
 * positions so no gap is left behind, same discipline the add path already
 * follows in reverse.
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_remove_block_from_page(string $page_id, string $block_type, string $actor): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT id, position FROM blocks WHERE page_id = ? AND block_type = ?');
    $st->execute([$page_id, $block_type]);
    $block = $st->fetch(PDO::FETCH_ASSOC);
    if (!$block) return ['ok' => false, 'msg' => 'This page does not have that block.'];

    $db->prepare('DELETE FROM blocks WHERE id = ?')->execute([(int) $block['id']]);
    $db->prepare('UPDATE blocks SET position = position - 1 WHERE page_id = ? AND position > ?')
       ->execute([$page_id, (int) $block['position']]);

    pluscities_touch_page($page_id);
    pluscities_log_event($actor, 'remove_block', 'block:' . $block['id'], 'page:' . $page_id . ' type:' . $block_type);
    return ['ok' => true, 'msg' => ''];
}

/** True only when the page has at least one block AND every one of them is
 *  locked — the plain-English "this whole page is locked" state the
 *  existing "Lock All" page action (admin/pluscities_page_save.php's
 *  lock_all, 2026-11-24) already produces by looping pluscities_set_block_
 *  lock() over every block. A page with zero blocks is never considered
 *  locked (nothing to protect yet). */
function pluscities_page_is_fully_locked(string $page_id): bool
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT COUNT(*) AS total, SUM(locked) AS locked_count FROM blocks WHERE page_id = ?');
    $st->execute([$page_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $total = (int) ($row['total'] ?? 0);
    return $total > 0 && (int) ($row['locked_count'] ?? 0) === $total;
}

/**
 * Catches every one of a client's pages up to its niche's CURRENT state —
 * the generalized, repeatable version of the by-hand backfill run for
 * Septic's 23 pages (2026-12-22): adds whatever blocks pluscities_page_
 * missing_blocks() finds missing, removes whatever pluscities_page_extra_
 * blocks() finds no longer wanted (added same day, when Septic's
 * `seasonal_guide` was cut — "catch this page up with the niche" always
 * meant both directions, not just adding), then stamps built_rev so the
 * page stops showing as stale. A fully-locked page
 * (pluscities_page_is_fully_locked()) is skipped entirely — not touched,
 * not re-stamped — since "locked" means "don't touch this page," full
 * stop, not "touch it except for new/removed blocks."
 *
 * One site_rev bump for the whole pass, not per-page — same discipline
 * pluscities_bulk_create_pages_launch() already follows for a batch of new
 * pages, applied here to a batch of updates instead.
 *
 * @return array{ok:bool,pages_touched:int,pages_skipped_locked:int,blocks_added:int,blocks_removed:int,errors:string[]}
 */
function pluscities_backfill_client_missing_blocks(string $client_id, string $actor): array
{
    $clientFile = PLUSCITIES_CLIENTS_DIR . $client_id . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if (!$client) return ['ok' => false, 'pages_touched' => 0, 'pages_skipped_locked' => 0, 'blocks_added' => 0, 'blocks_removed' => 0, 'errors' => ['Client not found.']];

    $niche = pluscities_niche_resolved($client['niche_id'] ?? '');
    $currentRev = (int) ($niche['niche_rev'] ?? 0);

    $db = pluscities_db();
    $st = $db->prepare('SELECT page_id FROM pages WHERE client_id = ?');
    $st->execute([$client_id]);
    $pageIds = $st->fetchAll(PDO::FETCH_COLUMN);

    $added = 0; $removed = 0; $pagesTouched = 0; $pagesSkippedLocked = 0; $errors = [];
    foreach ($pageIds as $pid) {
        if (pluscities_page_is_fully_locked($pid)) { $pagesSkippedLocked++; continue; }

        $touched = false;
        $missing = pluscities_page_missing_blocks($pid);
        foreach ($missing as $bt) {
            $r = pluscities_add_missing_block($pid, $bt, $actor);
            if ($r['ok']) { $added++; $touched = true; }
            else $errors[] = "$pid / $bt: " . $r['msg'];
        }
        $extra = pluscities_page_extra_blocks($pid);
        foreach ($extra as $bt) {
            $r = pluscities_remove_block_from_page($pid, $bt, $actor);
            if ($r['ok']) { $removed++; $touched = true; }
            else $errors[] = "$pid / $bt: " . $r['msg'];
        }
        if ($touched) $pagesTouched++;
        // Stamped even when nothing changed — a page already current
        // against an OLDER niche_rev (e.g. built before this mechanism
        // existed) should stop showing as stale once it's been checked and
        // confirmed to genuinely match what's expected.
        $db->prepare('UPDATE pages SET built_rev = ? WHERE page_id = ?')->execute([$currentRev, $pid]);
    }

    if ($added > 0 || $removed > 0) {
        $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
        pluscities_atomic_write_json($clientFile, $client);
    }
    pluscities_log_event($actor, 'backfill_missing_blocks', 'client:' . $client_id,
        "$added block(s) added, $removed removed, across $pagesTouched page(s), $pagesSkippedLocked skipped (locked)");
    return ['ok' => true, 'pages_touched' => $pagesTouched, 'pages_skipped_locked' => $pagesSkippedLocked, 'blocks_added' => $added, 'blocks_removed' => $removed, 'errors' => $errors];
}

/**
 * The client-scoped "how's this client doing" rollup behind the Overview
 * tab's health card (2026-12-22) — purely read-only, no logic of its own:
 * every number here is a plain count or comparison against data that already
 * exists elsewhere (fact_cards, pages.built_rev vs. the niche's niche_rev).
 * Deliberately NOT a judgment of content quality — just mechanical status
 * (researched / current / live), same distinction drawn when this was
 * designed: this tells you WHERE to look, a human still decides if the
 * content itself is actually good.
 *
 * @return array{ok:bool, target_city_count:int, researched_city_count:int,
 *   unresearched_city_ids:string[], page_count:int, live_count:int,
 *   draft_count:int, stale_page_ids:string[], locked_page_count:int}
 */
function pluscities_client_health_summary(string $client_id): array
{
    $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $client_id . '.json'), true);
    if (!$client) return ['ok' => false];
    $niche = pluscities_niche_resolved($client['niche_id'] ?? '');
    $currentRev = (int) ($niche['niche_rev'] ?? 0);

    $db = pluscities_db();
    $st = $db->prepare('SELECT page_id, status, built_rev FROM pages WHERE client_id = ?');
    $st->execute([$client_id]);
    $pages = $st->fetchAll(PDO::FETCH_ASSOC);

    // Research coverage is scoped to cities this client actually has pages
    // in — the same set admin/pluscities_research_save.php's own validation
    // already requires a city to belong to before it'll launch research for
    // it, so "research the rest" always lines up with what that handler can
    // actually accept.
    $cityStmt = $db->prepare('SELECT DISTINCT city_id FROM pages WHERE client_id = ?');
    $cityStmt->execute([$client_id]);
    $cityIds = $cityStmt->fetchAll(PDO::FETCH_COLUMN);

    $researchedCityIds = [];
    if ($cityIds) {
        $placeholders = implode(',', array_fill(0, count($cityIds), '?'));
        $factStmt = $db->prepare("SELECT DISTINCT scope_key FROM fact_cards WHERE scope = 'city' AND status = 'active' AND scope_key IN ($placeholders)");
        $factStmt->execute($cityIds);
        $researchedCityIds = $factStmt->fetchAll(PDO::FETCH_COLUMN);
    }
    $unresearchedCityIds = array_values(array_diff($cityIds, $researchedCityIds));

    $liveCount = 0; $stalePageIds = []; $lockedPageCount = 0;
    foreach ($pages as $p) {
        if ($p['status'] === 'live') $liveCount++;
        if ((int) ($p['built_rev'] ?? 0) < $currentRev) $stalePageIds[] = $p['page_id'];
        if (pluscities_page_is_fully_locked($p['page_id'])) $lockedPageCount++;
    }

    return [
        'ok' => true,
        'target_city_count'     => count($cityIds),
        'researched_city_count' => count($researchedCityIds),
        'unresearched_city_ids' => $unresearchedCityIds,
        'page_count'            => count($pages),
        'live_count'            => $liveCount,
        'draft_count'           => count($pages) - $liveCount,
        'stale_page_ids'        => $stalePageIds,
        'locked_page_count'     => $lockedPageCount,
    ];
}

/** Lock / unlock — independent of edit, since the UI exposes this as its own
 *  action per spec Section 6's action matrix. */
function pluscities_set_block_lock(int $block_id, bool $locked, string $actor): void
{
    pluscities_db()->prepare('UPDATE blocks SET locked = ? WHERE id = ?')->execute([$locked ? 1 : 0, $block_id]);
    pluscities_log_event($actor, $locked ? 'lock_block' : 'unlock_block', 'block:' . $block_id, '');
}

/**
 * Approve: requires validation current (checked against the page's current
 * draft_hash) and all checks passing. Two independent, optional gates, added
 * 2026-11-24 — each off by default so no existing agency/client's workflow
 * changes unless explicitly turned on:
 *
 * - Agency-level (agency.requires_approval_gate — the switch already existed
 *   on Settings but was never actually read anywhere until now): when on, an
 *   agency_editor cannot approve their own page, same shape as the existing
 *   editor_can_publish gate on pluscities_publish_page() below.
 * - Client-level (client.requires_client_approval, per-client not
 *   per-agency, since different clients of the same agency can have
 *   different trust levels): when on, approving doesn't go straight to
 *   "approved" — it goes to the new pending_client_review stage first, which
 *   pluscities_publish_page() already refuses to publish from (it only
 *   checks for the literal string "approved"), so this blocks publish for
 *   free without touching that function. The client approves their own way,
 *   via pluscities_client_approve_page() below.
 */
function pluscities_approve_page(string $page_id, string $actor, string $actor_role = 'super_admin'): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT * FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['ok' => false, 'msg' => 'Page not found.'];

    $client = pluscities_client_load($page['client_id']) ?? [];

    if ($actor_role === 'agency_editor') {
        $agency = lpc_load_agency($client['agency_id'] ?? '');
        if ($agency && !empty($agency['requires_approval_gate'])) {
            return ['ok' => false, 'msg' => 'This agency requires an Agency Admin to approve — ask one to approve this page.'];
        }
    }

    $validation = json_decode($page['validation_json'] ?: '[]', true) ?: [];
    if (($validation['hash_checked_against'] ?? null) !== $page['draft_hash']) {
        return ['ok' => false, 'msg' => 'Validation is stale — re-run it before approving.'];
    }
    if (!pluscities_validation_all_pass($validation)) {
        return ['ok' => false, 'msg' => 'One or more checks are still failing.'];
    }

    $nextStage = !empty($client['requires_client_approval']) ? 'pending_client_review' : 'approved';
    $db->prepare('UPDATE pages SET status = CASE WHEN status = "draft" THEN "approved" ELSE status END, approval_stage = ?, approved_at = ? WHERE page_id = ?')
       ->execute([$nextStage, $nextStage === 'approved' ? gmdate('c') : '', $page_id]);

    pluscities_log_event($actor, 'approve_page', 'page:' . $page_id, $nextStage === 'pending_client_review' ? 'sent to client for review' : '');
    return ['ok' => true, 'msg' => '', 'stage' => $nextStage];
}

/**
 * Client approves their own page — the one write action on the otherwise
 * read-only End Client portal. Only moves a page that's genuinely waiting
 * on this specific client (pending_client_review AND the right client_id,
 * checked by the caller before this is reached) — a client can't approve a
 * page that isn't theirs or that isn't actually waiting on them.
 */
function pluscities_client_approve_page(string $page_id, string $client_id, string $actor): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT * FROM pages WHERE page_id = ? AND client_id = ?');
    $st->execute([$page_id, $client_id]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['ok' => false, 'msg' => 'Page not found.'];
    if ($page['approval_stage'] !== 'pending_client_review') {
        return ['ok' => false, 'msg' => 'This page isn\'t waiting on your approval.'];
    }

    $db->prepare('UPDATE pages SET approval_stage = "approved", approved_at = ? WHERE page_id = ?')->execute([gmdate('c'), $page_id]);
    pluscities_log_event($actor, 'client_approve_page', 'page:' . $page_id, '');
    return ['ok' => true, 'msg' => ''];
}

/**
 * Publish: only from an approved page. Snapshots the current blocks into a
 * new immutable revision, updates live_revision_id, bumps the client's
 * site_rev (for plugin sync), status -> live.
 */
/**
 * $actor_role gates "Agency Editor can publish only if the agency allows it"
 * (spec Section 10) — checked here, not just at the call site, for the same
 * reason the validator's override function checks role internally: a
 * capability enforced only in the UI is not actually enforced.
 */
function pluscities_publish_page(string $page_id, string $actor, string $actor_role = 'super_admin'): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT * FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $page = $st->fetch(PDO::FETCH_ASSOC);
    if (!$page) return ['ok' => false, 'msg' => 'Page not found.'];
    if ($page['approval_stage'] !== 'approved') return ['ok' => false, 'msg' => 'This page hasn\'t been approved yet.'];

    // Checked for every role, including super_admin — "suspended" means
    // nothing goes live until a Platform Admin explicitly un-suspends, not a
    // soft block an agency (or the same admin, mid-incident) can route
    // around by publishing again. Added 2026-11-24 alongside "Suspend Site".
    $client = pluscities_client_load($page['client_id']);
    if ($client && !empty($client['site_suspended'])) {
        return ['ok' => false, 'msg' => 'This client\'s site has been suspended by the platform admin — un-suspend it before publishing.'];
    }

    if ($actor_role === 'agency_editor') {
        $agency = lpc_load_agency($client['agency_id'] ?? '');
        if (!$agency || empty($agency['editor_can_publish'])) {
            return ['ok' => false, 'msg' => 'This agency hasn\'t enabled Editor publishing — ask an Agency Admin to publish this page.'];
        }
    }

    $blocksStmt = $db->prepare('SELECT * FROM blocks WHERE page_id = ? ORDER BY position');
    $blocksStmt->execute([$page_id]);
    $blocks = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);

    $numStmt = $db->prepare('SELECT COALESCE(MAX(number), 0) FROM revisions WHERE page_id = ?');
    $numStmt->execute([$page_id]);
    $number = (int) $numStmt->fetchColumn() + 1;

    $snapshot = ['blocks' => $blocks, 'slug' => $page['slug']];
    $db->prepare('INSERT INTO revisions (page_id, number, snapshot_json, hash, author, created_at) VALUES (?,?,?,?,?,?)')
       ->execute([$page_id, $number, json_encode($snapshot), $page['draft_hash'], $actor, gmdate('c')]);

    $db->prepare('UPDATE pages SET live_revision_id = ?, status = "live" WHERE page_id = ?')
       ->execute([$number, $page_id]);

    // Bump the client's site_rev — the plugin's manifest check compares against this.
    $clientFile = PLUSCITIES_CLIENTS_DIR . $page['client_id'] . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if ($client) {
        $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
        pluscities_atomic_write_json($clientFile, $client);
    }

    pluscities_log_event($actor, 'publish_page', 'page:' . $page_id, 'revision ' . $number);
    return ['ok' => true, 'msg' => '', 'revision' => $number];
}

/**
 * Roll back: copies an old revision's blocks into the draft. Never an instant
 * revert — the restored draft still has to go through Validate -> Approve ->
 * Publish again, same as any other edit, so there's no path to live that
 * skips validation, not even through history.
 */
function pluscities_rollback_page(string $page_id, int $revision_number, string $actor): array
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT snapshot_json FROM revisions WHERE page_id = ? AND number = ?');
    $st->execute([$page_id, $revision_number]);
    $snapshotJson = $st->fetchColumn();
    if (!$snapshotJson) return ['ok' => false, 'msg' => 'Revision not found.'];

    $snapshot = json_decode($snapshotJson, true);
    $db->prepare('DELETE FROM blocks WHERE page_id = ?')->execute([$page_id]);
    $ins = $db->prepare('INSERT INTO blocks (page_id, block_type, position, pool, classification, content_json, fact_ids, dataset_refs, locked, origin, client_grounded) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($snapshot['blocks'] as $b) {
        $ins->execute([$page_id, $b['block_type'], $b['position'], $b['pool'], $b['classification'],
            $b['content_json'], $b['fact_ids'], $b['dataset_refs'], $b['locked'], 'edited', $b['client_grounded'] ?? 0]);
    }
    pluscities_touch_page($page_id);
    pluscities_log_event($actor, 'rollback_page', 'page:' . $page_id, 'to revision ' . $revision_number);
    return ['ok' => true, 'msg' => ''];
}

/** Unpublish: status -> unpublished, site_rev bumped so the plugin's next
 *  sync stops serving it. Nothing is deleted. */
function pluscities_unpublish_page(string $page_id, string $actor): bool
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT client_id FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $clientId = $st->fetchColumn();
    if (!$clientId) return false;

    $db->prepare('UPDATE pages SET status = "unpublished" WHERE page_id = ?')->execute([$page_id]);
    $clientFile = PLUSCITIES_CLIENTS_DIR . $clientId . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if ($client) {
        $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
        pluscities_atomic_write_json($clientFile, $client);
    }
    pluscities_log_event($actor, 'unpublish_page', 'page:' . $page_id, '');
    return true;
}

/**
 * Removes a city from a client's target_cities list and unpublishes any
 * currently-live pages for that client+city — the two things that need to
 * happen together so a dropped city doesn't leave orphaned live pages
 * serving an area the client no longer targets. Built 2026-12-28: a city
 * can get ADDED to target_cities automatically (Add Page / the bulk-create
 * job both do this, admin/pluscities_page_add_save.php), but nothing in the
 * panel could ever remove one — confirmed live, camas-wa/botox on
 * complete-beauty-medical-spa-and-salon was live and failing the
 * service_radius check with no clean way to take it off the list at all.
 *
 * Does NOT delete the pages — same precedent as the Oklahoma relocation's
 * old Arkansas pages (soft, reversible: unpublish, not purge). Re-adding the
 * city later would need those pages re-approved/republished, which is the
 * correct friction for bringing a dropped market back rather than silently
 * resurrecting old content.
 *
 * Role check lives HERE, not just at the UI's confirm step — a capability
 * enforced only in the UI is not actually enforced (same reasoning as
 * pluscities_publish_page()'s own $actor_role gate).
 *
 * @return array{ok:bool, msg:string, unpublished:int}
 */
function pluscities_remove_target_city(string $client_id, string $city_id, string $actor, string $actor_role = 'super_admin'): array
{
    if (!in_array($actor_role, ['super_admin', 'agency_admin'], true)) {
        return ['ok' => false, 'msg' => 'Only an Agency Admin or Platform Admin can remove a target city.', 'unpublished' => 0];
    }
    $client = pluscities_client_load($client_id);
    if (!$client) return ['ok' => false, 'msg' => 'Client not found.', 'unpublished' => 0];

    $found = false;
    $client['target_cities'] = array_values(array_filter($client['target_cities'] ?? [], function ($tc) use ($city_id, &$found) {
        if (($tc['city_id'] ?? '') === $city_id) { $found = true; return false; }
        return true;
    }));
    if (!$found) return ['ok' => false, 'msg' => 'This city is not on the client\'s target-cities list.', 'unpublished' => 0];

    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $client_id . '.json', $client);

    $db = pluscities_db();
    $st = $db->prepare('SELECT page_id FROM pages WHERE client_id = ? AND city_id = ? AND status = "live"');
    $st->execute([$client_id, $city_id]);
    $unpublished = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pageId) {
        if (pluscities_unpublish_page((string) $pageId, $actor)) $unpublished++;
    }

    pluscities_log_event($actor, 'remove_target_city', 'client:' . $client_id,
        'removed city "' . $city_id . '" — unpublished ' . $unpublished . ' live page(s)');
    return ['ok' => true, 'msg' => '', 'unpublished' => $unpublished];
}

/**
 * Add a target city — the counterpart to pluscities_remove_target_city()
 * above, closing the gap found 2026-12-29: an EXISTING page can be blocked
 * on service_radius because its city was simply never added to
 * target_cities in the first place (dsi-professional-restoration's
 * florence-co — a real next-door neighbor of an already-targeted city,
 * just never formally listed). Before this, the only way to fix that page
 * was editing the client's JSON directly.
 *
 * Marks confirmed_by_client true rather than trying to guess a real
 * drive_minutes figure — clicking this button on an already-live,
 * already-blocked page IS the human confirmation pluscities_check_
 * service_radius() asks for; a guessed number would just be theater.
 *
 * Same role gate as remove — this is a trust-relevant list (which cities
 * this client claims to serve), not a cosmetic setting.
 *
 * @return array{ok:bool, msg:string}
 */
function pluscities_add_target_city(string $client_id, string $city_id, string $actor, string $actor_role = 'super_admin'): array
{
    if (!in_array($actor_role, ['super_admin', 'agency_admin'], true)) {
        return ['ok' => false, 'msg' => 'Only an Agency Admin or Platform Admin can add a target city.'];
    }
    $client = pluscities_client_load($client_id);
    if (!$client) return ['ok' => false, 'msg' => 'Client not found.'];

    foreach ($client['target_cities'] ?? [] as $tc) {
        if (($tc['city_id'] ?? '') === $city_id) return ['ok' => false, 'msg' => 'This city is already on the target-cities list.'];
    }

    $client['target_cities'][] = [
        'city_id' => $city_id,
        'drive_minutes' => $client['radius_minutes'] ?? 45,
        'confirmed_by_client' => true,
    ];
    pluscities_atomic_write_json(PLUSCITIES_CLIENTS_DIR . $client_id . '.json', $client);
    pluscities_log_event($actor, 'add_target_city', 'client:' . $client_id, 'added city "' . $city_id . '"');
    return ['ok' => true, 'msg' => ''];
}

/**
 * Delete: a real, permanent removal (pages row + its blocks + its revision
 * history) — unlike pluscities_unpublish_page() above, nothing is kept and
 * nothing can restore it. Reserved for a page that should never have
 * existed (wrong city/service picked, a test build, a bad bulk run), not
 * for taking a live page down — unpublish already covers that reversibly.
 * Caller (admin/pluscities_pages_save.php) enforces the type-to-confirm
 * safety step and the super_admin/agency_admin role restriction; this
 * function only re-checks client access, same as every other bulk action.
 */
function pluscities_delete_page(string $page_id, string $actor): bool
{
    $db = pluscities_db();
    $st = $db->prepare('SELECT client_id FROM pages WHERE page_id = ?');
    $st->execute([$page_id]);
    $clientId = $st->fetchColumn();
    if (!$clientId) return false;

    $db->prepare('DELETE FROM revisions WHERE page_id = ?')->execute([$page_id]);
    $db->prepare('DELETE FROM blocks WHERE page_id = ?')->execute([$page_id]);
    // overrides (manual validator-check overrides) and clicks (call/analytics
    // tracking) both carry their own page_id column and were being left
    // orphaned here — found 2026-12-28 while building the city-removal
    // cleanup and asking the same question of this existing function.
    // Matters beyond tidiness: page_id is built deterministically from
    // client_id+city_id+service_key, so if the same city+service combo is
    // ever re-created after a delete, the new page would get the identical
    // page_id and could inherit these old rows.
    $db->prepare('DELETE FROM overrides WHERE page_id = ?')->execute([$page_id]);
    $db->prepare('DELETE FROM clicks WHERE page_id = ?')->execute([$page_id]);
    $db->prepare('DELETE FROM pages WHERE page_id = ?')->execute([$page_id]);

    $clientFile = PLUSCITIES_CLIENTS_DIR . $clientId . '.json';
    $client = json_decode((string) @file_get_contents($clientFile), true);
    if ($client) {
        $client['site_rev'] = (int) ($client['site_rev'] ?? 0) + 1;
        pluscities_atomic_write_json($clientFile, $client);
    }
    pluscities_log_event($actor, 'delete_page', 'page:' . $page_id, '');
    return true;
}

/**
 * Every page this actor can access (optionally narrowed to one client), in
 * the same {page,client,dots,validation,validation_current} shape
 * admin/pluscities_pages.php has always built inline — factored out
 * 2026-12-23 alongside that screen's client-grouped redesign so its save
 * handler's fleet-wide actions (Validate all / Regenerate all unlocked) can
 * compute the exact same row set the list just showed, not a second
 * hand-rolled copy that could quietly drift from what the screen displays.
 * Deliberately does NOT apply the city/service filter — see
 * pluscities_pages_rows_filter() below — so a caller building the City/
 * Service filter dropdowns can still see every option actually present.
 *
 * @return array<int, array{page:array,client:array,dots:array,validation:array,validation_current:bool}>
 */
function pluscities_pages_rows_for_actor(string $clientIdFilter = ''): array
{
    $allClients = pluscities_client_ids_for_current_actor();
    $clients = [];
    foreach ($allClients as $cid => $c) {
        if (pluscities_actor_can_access_client($cid)) $clients[$cid] = $c;
    }
    if ($clientIdFilter !== '') {
        $clients = isset($clients[$clientIdFilter]) ? [$clientIdFilter => $clients[$clientIdFilter]] : [];
    }
    if (!$clients) return [];

    $db = pluscities_db();
    $placeholders = implode(',', array_fill(0, count($clients), '?'));
    $st = $db->prepare("SELECT * FROM pages WHERE client_id IN ($placeholders) ORDER BY page_id");
    $st->execute(array_keys($clients));
    $pages = $st->fetchAll(PDO::FETCH_ASSOC);

    // Age in days — pages has no created_at of its own. revisions.created_at
    // is NOT a usable proxy (confirmed live, 2026-12-28): a revision row is
    // only ever inserted on PUBLISH, so every still-draft page — exactly the
    // ones an age most needs to flag — would show no age at all. The
    // events log's own create_page entry exists regardless of publish state
    // and is the real creation timestamp. One batch query across every page
    // here rather than one per row.
    $firstRevAt = [];
    if ($pages) {
        $targets = array_map(fn($p) => 'page:' . $p['page_id'], $pages);
        $pagePlaceholders = implode(',', array_fill(0, count($targets), '?'));
        $evSt = $db->prepare("SELECT target, MIN(timestamp) AS first_at FROM events WHERE action = 'create_page' AND target IN ($pagePlaceholders) GROUP BY target");
        $evSt->execute($targets);
        foreach ($evSt->fetchAll(PDO::FETCH_ASSOC) as $r) $firstRevAt[substr($r['target'], 5)] = $r['first_at'];
    }

    $rows = [];
    foreach ($pages as $page) {
        $client = $clients[$page['client_id']];

        // Full block rows, not just a count — the same read now also drives
        // the Researched dot's real per-page status (pluscities_page_
        // research_status()), so this is one query doing both jobs instead
        // of two separate reads of the same table. classification/input_hash
        // added 2026-12-23 alongside that check's redefinition to a hash
        // comparison — a column this function reads but the original
        // fact_ids-based version never needed, so the query predated it.
        // content_json added the same day for the Written fix below.
        // generated_at added alongside the per-dot date-code ask.
        $blocksStmt = $db->prepare('SELECT block_type, classification, locked, fact_ids, input_hash, content_json, generated_at FROM blocks WHERE page_id = ?');
        $blocksStmt->execute([$page['page_id']]);
        $pageBlocks = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);

        // Written: every AI-generated ('editable') block has real content,
        // not just "do block rows exist" — redefined 2026-12-23 alongside
        // the Researched/Up to Date split. The old version showed green for
        // a page whose blocks were scaffolded but never actually written
        // (content_json = "{}"), confirmed live earlier the same day (the 6
        // genuinely-empty blocks the unsupported_claim validator check
        // caught). 'automatic'/'client-supplied' blocks are excluded — an
        // empty service_gallery or housing_stock just means no photos were
        // uploaded / no Census data exists yet for this city, a legitimate
        // "nothing to show" state, not a block someone forgot to write.
        $written = true;
        $writtenAt = null;
        foreach ($pageBlocks as $b) {
            if ($b['classification'] !== 'editable') continue;
            $c = trim((string) ($b['content_json'] ?? ''));
            if ($c === '' || $c === '{}') { $written = false; continue; }
            if ($b['generated_at'] > $writtenAt) $writtenAt = $b['generated_at'];
        }

        $research = pluscities_page_research_status($page, $pageBlocks);

        // Lock state — added 2026-12-29, Scott: the Pages list had no way to
        // SEE which pages were locked after the bulk Lock/Unlock buttons were
        // added, only the single-page editor did. $pageBlocks is already
        // loaded above for Written/Researched, so this is just a count, not
        // a new query. Three real states, not a severity color — locked is a
        // deliberate choice, not a problem, so it gets its own pill rather
        // than reusing red/amber/green/blue (each of which already has a
        // defined meaning on this page).
        $lockedBlockCount = 0;
        foreach ($pageBlocks as $b) { if ((int) $b['locked'] === 1) $lockedBlockCount++; }
        $lockState = $pageBlocks === [] ? 'none'
            : ($lockedBlockCount === count($pageBlocks) ? 'full'
            : ($lockedBlockCount > 0 ? 'partial' : 'none'));

        $validation = json_decode($page['validation_json'] ?: '[]', true) ?: [];
        $validationCurrent = ($validation['hash_checked_against'] ?? null) === $page['draft_hash'];
        $validated = $validationCurrent && pluscities_validation_all_pass($validation);
        $approved  = $page['approval_stage'] === 'approved';

        // Has the CURRENT draft actually diverged from what's live — added
        // 2026-12-23. Before this, a live page that was later edited or
        // regenerated showed Approved/Validated flip back to red even
        // though nothing about the live site itself had changed, because
        // approval_stage resets to 'none' on every edit regardless of
        // whether the page is already live. Confirmed live: 59 of 258 live
        // pages were in exactly this state, including one from this
        // session's own testing. revisions.hash stores the exact draft_hash
        // that WAS live at publish time, so comparing it to the CURRENT
        // draft_hash is a real, cheap "is there a pending change" check —
        // not a guess.
        $isLive = $page['status'] === 'live';
        $hasPendingChange = true; // default for a page that was never published at all
        $publishedAt = null;
        if ($isLive && $page['live_revision_id'] !== null) {
            $revStmt = $db->prepare('SELECT hash, created_at FROM revisions WHERE page_id = ? AND number = ?');
            $revStmt->execute([$page['page_id'], $page['live_revision_id']]);
            $revRow = $revStmt->fetch(PDO::FETCH_ASSOC);
            $liveHash = $revRow['hash'] ?? false;
            $publishedAt = $revRow['created_at'] ?? null;
            $hasPendingChange = ($liveHash === false) || ($liveHash !== $page['draft_hash']);
        }
        // Live with nothing pending: Written/Validated/Approved describe the
        // SAME content that's already live and already went through the
        // whole pipeline once — show them satisfied rather than replaying
        // approval_stage's "reset on every edit" machinery for content that
        // hasn't actually changed since.
        if ($isLive && !$hasPendingChange) {
            $written = true;
            $validated = true;
            $approved = true;
        }

        // Date codes per dot (2026-12-23, Scott's ask: every dot that has a
        // real timestamp behind it should show one, short). Falls back to
        // $publishedAt for Written/Validated/Approved on an already-live,
        // nothing-pending page whose OWN timestamp is blank — true for any
        // page approved before this column existed, or whose approval_stage
        // got reset by a later no-op touch. Still an honest date: the live
        // content really was written/validated/approved by publish time.
        $writtenAtShown = $writtenAt ?: ($isLive && !$hasPendingChange ? $publishedAt : null);
        $validatedAtShown = ($validation['checked_at'] ?? null) ?: ($isLive && !$hasPendingChange ? $publishedAt : null);
        $approvedAtShown = ($page['approved_at'] ?: null) ?: ($isLive && !$hasPendingChange ? $publishedAt : null);

        $rows[] = [
            'page' => $page,
            'client' => $client,
            'research' => $research,
            'dots' => [
                'researched' => $research['status'],
                'written'    => $written,
                'validated'  => $validated,
                'approved'   => $approved,
                // "Is the CURRENT draft the one that's actually live" — not
                // "has this page ever been published," which only ever moved
                // from false to true once and stayed true forever regardless
                // of later edits. Redefined 2026-12-23: Scott's own framing —
                // Live can stay green on its own (the site really is live),
                // but Published/Approved should go red together once there's
                // a pending, unpublished change, since the CURRENT draft
                // genuinely hasn't been through either step yet.
                'published'  => $isLive && !$hasPendingChange,
                'live'       => $isLive,
                'unpublished' => $page['status'] === 'unpublished',
                'pending_change' => $isLive && $hasPendingChange,
                'lock_state' => $lockState,
                'written_at'   => pluscities_short_datetime($writtenAtShown),
                'validated_at' => pluscities_short_datetime($validatedAtShown),
                'approved_at'  => pluscities_short_datetime($approvedAtShown),
                'published_at' => pluscities_short_datetime($publishedAt),
            ],
            'validation' => $validation,
            'validation_current' => $validationCurrent,
            'age_days' => isset($firstRevAt[$page['page_id']])
                ? (int) floor((time() - strtotime($firstRevAt[$page['page_id']])) / 86400)
                : null,
        ];
    }
    return $rows;
}

/** The City/Service filter, as one real function — same rule
 *  admin/pluscities_pages.php's display filter and its save handler's
 *  fleet-wide actions both need, so "which pages does this filter actually
 *  match" has exactly one answer. */
function pluscities_pages_rows_filter(array $rows, string $filterCity, string $filterService): array
{
    if ($filterCity === '' && $filterService === '') return $rows;
    return array_values(array_filter($rows, function ($r) use ($filterCity, $filterService) {
        if ($filterCity !== '' && $r['page']['city_id'] !== $filterCity) return false;
        if ($filterService !== '' && $r['page']['service_key'] !== $filterService) return false;
        return true;
    }));
}

/**
 * One page's real triage bucket — live / failing / pending — the three
 * buckets the Pages screen's 2026-12-23 client-grouped redesign summarizes
 * each client by. Rewritten 2026-12-28 to derive from pluscities_page_
 * status() instead of its own separate logic — confirmed live the two had
 * quietly drifted apart: this function checked `$d['live']` BEFORE
 * `$d['unpublished']`/validation, so a live page with a blocked pending
 * draft bucketed as "live" (green dot) while the same row's status pill
 * correctly showed "Blocked — missing citation" (red). One client could
 * show a green traffic-light dot next to a breakdown line listing real
 * failures. Now there is exactly one classifier; this just reads its
 * verdict.
 *
 * "Unpublished" also moved from "failing" to "pending" here — the original
 * 2026-12-23 reasoning (a page that was live and got pulled down is a
 * regression worth a red flag) assumed unpublish always means something
 * broke. The Oklahoma relocation (2026-12-28) established the opposite
 * real case: unpublished is often a deliberate, intentional retirement
 * (precision-foundation-specialists' old Arkansas pages), not a problem to
 * fix. pluscities_page_status() already treats it as a neutral status, not
 * a failure — this just stops disagreeing with it.
 */
function pluscities_page_row_bucket(array $row): string
{
    $category = pluscities_page_status($row)['category'];
    if ($category === 'live') return 'live';
    if (str_starts_with($category, 'blocked_')) return 'failing';
    return 'pending';
}

/**
 * One clear, plain-English status per page — the single answer a glance at
 * the Pages screen should give, replacing "read 7 dots and click the red one
 * to find out why" (Scott's own framing, 2026-12-28, after apex-dental-
 * institute's 20 stuck pages turned out to look "researched" and "up to
 * date" while actually blocked on a missing niche-level citation). The dot
 * matrix itself isn't removed — this sits alongside it as the primary read.
 *
 * Priority order matters: a live page with a pending draft change is still
 * "Live" first and foremost (the site itself is fine right now) with the
 * draft's own state folded in as a qualifier, never the reverse.
 *
 * @return array{category:string,label:string,detail:string}
 */
function pluscities_page_status(array $row): array
{
    $d = $row['dots'];

    if ($d['unpublished']) {
        return ['category' => 'unpublished', 'label' => 'Unpublished', 'detail' => ''];
    }

    // The CURRENT draft's own blocking reason, if any — shared by both a
    // never-published page and a live page with a pending change, so the
    // two cases don't need two copies of the same failure-reading logic.
    //
    // Validation is checked BEFORE "written" on purpose, confirmed live
    // against apex-dental-institute's own stuck pages (2026-12-28): a block
    // with no citable fact and content_json left genuinely empty fails BOTH
    // the written check AND unsupported_claim for the exact same root cause
    // (the writer had nothing to write from). Checking "written" first
    // reported the generic "Needs content" and silently hid the real,
    // actionable reason — the missing citation — behind a less useful label.
    $draftBlock = null;
    if ($row['validation_current'] && !pluscities_validation_all_pass($row['validation'])) {
        $fail = null;
        foreach ($row['validation']['results'] ?? [] as $check) {
            if (($check['result'] ?? '') !== 'pass') { $fail = $check; break; }
        }
        $checkName = $fail['check'] ?? '';
        $topic = $fail['topic'] ?? null;
        $suffix = $topic ? ' for "' . $topic . '"' : '';
        if ($checkName === 'unsupported_claim') {
            $draftBlock = ['category' => 'blocked_missing_citation', 'label' => 'Blocked — missing citation' . $suffix, 'detail' => $fail['detail'] ?? ''];
        } elseif ($checkName === 'stale_facts') {
            $draftBlock = ['category' => 'blocked_needs_regenerate', 'label' => 'Blocked — needs regenerate' . $suffix, 'detail' => $fail['detail'] ?? ''];
        } else {
            // Keyed by the REAL check name, not one shared "blocked_other"
            // bucket — confirmed live, 2026-12-28: lumping banned_phrases,
            // client_facts, and service_radius failures into one category
            // made the per-client breakdown report "5 blocked on banned
            // phrases" when it was actually 3 different, unrelated problems
            // (a label collision, since only the last-seen page's label
            // survived the breakdown's per-category dictionary). Each real
            // check name is now its own category, so every distinct problem
            // gets its own accurate count and label.
            $niceCheckName = str_replace('_', ' ', $checkName);
            $draftBlock = ['category' => 'blocked_' . $checkName, 'label' => 'Blocked — ' . $niceCheckName . $suffix, 'detail' => $fail['detail'] ?? ''];
        }
    } elseif (!$d['written']) {
        // Reached only when validation either passed or hasn't caught this
        // yet — a genuinely fresh, never-attempted block, not the same
        // missing-citation case the branch above already handles.
        $draftBlock = ['category' => 'needs_content', 'label' => 'Needs content'];
    } elseif (!$row['validation_current']) {
        $draftBlock = $d['researched'] === 'none'
            ? ['category' => 'not_researched', 'label' => 'Not researched yet']
            : ['category' => 'needs_validation', 'label' => 'Needs validation'];
    } elseif (!$d['approved']) {
        $draftBlock = ['category' => 'ready_to_approve', 'label' => 'Ready to approve'];
    } elseif (!$d['live']) {
        $draftBlock = ['category' => 'ready_to_publish', 'label' => 'Ready to publish'];
    }

    if ($d['live'] && $d['pending_change']) {
        if ($draftBlock === null) return ['category' => 'live_update_pending', 'label' => 'Live — update pending', 'detail' => ''];
        return ['category' => $draftBlock['category'], 'label' => 'Live — update pending (' . lcfirst($draftBlock['label']) . ')', 'detail' => $draftBlock['detail'] ?? ''];
    }

    if ($d['live']) {
        return ['category' => 'live', 'label' => 'Live', 'detail' => ''];
    }

    // Unreachable in practice — the elseif chain above covers every case
    // where $d['live'] is false — but never surface a null status over a
    // defensible unknown one if the dots data is ever in a shape this
    // function didn't anticipate.
    if ($draftBlock === null) return ['category' => 'unknown', 'label' => 'Status unclear — open the page', 'detail' => ''];

    return $draftBlock + ['detail' => $draftBlock['detail'] ?? ''];
}

/**
 * Per-client status breakdown for the collapsed summary row — e.g.
 * "17 blocked on missing citations · 3 ready to approve" instead of a bare
 * "20 failing" count, so the SHAPE of what's wrong is visible without
 * opening the client. Ordered by urgency: content gaps (real work) before
 * one-click fixes (approve/publish) before informational states.
 *
 * @return array<int, array{label:string, count:int, severity:string}>
 */
function pluscities_pages_status_breakdown(array $rows): array
{
    // The two named-up-front categories first, then every OTHER real check
    // name's own "blocked_<check>" category (each check now gets its own
    // category — see pluscities_page_status()'s 2026-12-28 fix — so none of
    // these collide or overwrite each other's label), then the rest in
    // priority order.
    $leadOrder = ['blocked_missing_citation', 'blocked_needs_regenerate'];
    $trailOrder = ['not_researched', 'needs_content', 'needs_validation', 'ready_to_approve', 'ready_to_publish', 'live_update_pending'];

    $counts = [];
    $labels = [];
    foreach ($rows as $r) {
        $status = pluscities_page_status($r);
        $cat = $status['category'];
        if ($cat === 'live' || $cat === 'unpublished') continue; // not "wrong" — not part of this breakdown
        $counts[$cat] = ($counts[$cat] ?? 0) + 1;
        $labels[$cat] = $status['label'];
    }

    $otherBlocked = array_filter(array_keys($counts), fn($cat) => str_starts_with($cat, 'blocked_') && !in_array($cat, $leadOrder, true));
    sort($otherBlocked);

    $out = [];
    foreach (array_merge($leadOrder, $otherBlocked, $trailOrder) as $cat) {
        if (!empty($counts[$cat])) {
            $out[] = ['label' => $labels[$cat], 'count' => $counts[$cat], 'severity' => pluscities_page_status_severity($cat)];
        }
    }

    // Separate from the category breakdown above on purpose — "newer
    // research exists" (dots.researched === 'stale') is orthogonal to a
    // page's main status, not a replacement for it: a page can be fully
    // 'live' and still have this. Added 2026-12-28, Scott: "where does it
    // explain the red dots... how do I get communication as to what the
    // problem is" — this was previously visible only by opening a client
    // and scanning every row; now it's in the one place everything else
    // already is. Its own 'info' severity (neither red/amber/gray) is
    // deliberate — it isn't a problem at all, just an available upgrade,
    // and conflating it with "amber = a real next step" would blur the
    // exact distinction Scott asked for.
    $staleResearchCount = 0;
    foreach ($rows as $r) {
        if (($r['dots']['researched'] ?? '') === 'stale') $staleResearchCount++;
    }
    if ($staleResearchCount > 0) {
        $out[] = ['label' => 'optional — newer research available', 'count' => $staleResearchCount, 'severity' => 'info'];
    }

    return $out;
}

/**
 * The ONE place a status category maps to a severity color — used for both
 * the per-page status pill (admin/pluscities_pages.php) and the per-client
 * breakdown line above, so they can't visually disagree. Added 2026-12-28:
 * before this, the breakdown line rendered every entry in the same alarming
 * red regardless of category, so "3 ready to approve" (routine, one click)
 * looked exactly as urgent as "17 blocked on missing citations" (a real
 * content gap) — no way to tell at a glance which of a client's problems
 * actually needs new work versus just needs a button pressed.
 */
function pluscities_page_status_severity(string $category): string
{
    if ($category === 'live' || $category === 'unpublished') return 'none'; // each already has its own display
    if (str_starts_with($category, 'blocked_')) return 'red';
    if (in_array($category, ['ready_to_approve', 'ready_to_publish', 'live_update_pending'], true)) return 'amber';
    // 'not_researched'/'needs_content'/'needs_validation', and the defensive
    // 'unknown' fallback — all a real pill, not nothing. 'unknown' matters
    // here specifically: pluscities_page_status()'s own comment calls it
    // "unreachable in practice," and silently rendering no pill at all for
    // an unreachable-in-theory case is exactly how it would go unnoticed if
    // it ever did happen — gray + its real label is the honest fallback.
    return 'gray';
}

/**
 * The ONE place a status category maps to a plain-English next step, shown
 * inline under the status pill (admin/pluscities_pages.php). Added
 * 2026-12-28 per Scott's follow-up to the status-pill work: naming the
 * problem ("Blocked — missing citation") still left "so what do I actually
 * click?" unanswered. The two named-up-front 'blocked_*' categories need
 * genuinely different actions — one is real research work, the other is a
 * single Regenerate click — so collapsing them into one generic "fix this"
 * line would recreate the exact confusion the status-pill work removed.
 */
function pluscities_page_status_action(string $category): string
{
    switch ($category) {
        case 'live':
        case 'unpublished':
            return '';
        case 'blocked_missing_citation':
            return 'Needs real research for this topic before it can move forward — Regenerate won\'t fix it until the research exists.';
        case 'blocked_needs_regenerate':
            return 'Click Regenerate on this block — research moved on, the content just needs to catch up.';
        case 'blocked_banned_phrases':
            return 'Click Regenerate to rewrite around the flagged phrase, or edit the block by hand.';
        case 'blocked_invented_prices':
            return 'A price was written with nothing backing it — Regenerate, or confirm real pricing data exists before writing one in.';
        case 'blocked_client_facts':
            return 'A client-specific fact looks wrong or missing — check the client\'s own facts, then Regenerate.';
        case 'blocked_service_radius':
            return 'This city isn\'t really in the client\'s service area — fix the target-cities list or remove this page.';
        case 'blocked_wrong_city':
            return 'Content is citing the wrong city — Regenerate, or edit the block by hand.';
        case 'blocked_cannibalization':
            return 'Another page is already targeting this same keyword — needs a manual content or keyword decision.';
        case 'blocked_quotes':
            return 'A quote is missing a valid source — Regenerate, or edit the block by hand.';
        case 'blocked_uniqueness':
            return 'This content is too similar to another page — Regenerate, or edit the block by hand.';
        case 'blocked_faq':
        case 'blocked_items':
            return 'An entry is missing a heading or a body — Regenerate, or edit the block by hand.';
        case 'blocked_word_count':
            return 'This block is too short — Regenerate, or add to it by hand.';
        case 'needs_content':
            return 'Hasn\'t been written yet — click Regenerate.';
        case 'not_researched':
            return 'Needs research for this city before it can be written — use Research above.';
        case 'needs_validation':
            return 'Content changed since the last check — open the page to re-run validation.';
        case 'ready_to_approve':
            return 'Click Approve to move this forward.';
        case 'ready_to_publish':
            return 'Click Publish to make this live.';
        case 'live_update_pending':
            return 'A newer draft is approved and ready — click Publish to update the live page.';
        default:
            // Any other validator check name added later, or the defensive
            // 'unknown' fallback — still an honest answer, not a blank line.
            return str_starts_with($category, 'blocked_')
                ? 'Regenerate, or open the page to fix it by hand.'
                : 'Open the page to see what it needs.';
    }
}

/**
 * Aggregates a list of rows (pluscities_pages_rows_for_actor()'s shape) into
 * per-bucket counts plus an overall traffic-light status — the same
 * aggregation used for both the whole-fleet summary line and each
 * individual client's collapsed summary row, so the two can never describe
 * the same pages inconsistently.
 *
 * @return array{total:int,live:int,pending:int,failing:int,status:string}
 */
function pluscities_pages_summarize(array $rows): array
{
    $counts = ['total' => count($rows), 'live' => 0, 'pending' => 0, 'failing' => 0];
    foreach ($rows as $r) $counts[pluscities_page_row_bucket($r)]++;
    $counts['status'] = $counts['failing'] > 0 ? 'red' : ($counts['pending'] > 0 ? 'yellow' : 'green');
    return $counts;
}

/**
 * Any detached background job currently running for one client — the two
 * types a PlusCities client can have in flight (bulk page creation,
 * includes/pluscities_bulk_pages_cli.php; research,
 * includes/pluscities_research_cli.php). Mirrors Sales's own
 * sales_active_run_id() (includes/sales_prospecting.php) — same real bug
 * that function's own docblock describes: a detached job has no connection
 * to the browser tab that launched it, so navigating away (or just
 * reloading) used to make it look like nothing was happening even though
 * the job kept running untouched, with no way back in except an exact URL
 * someone happened to still have. Added 2026-12-23 after Scott hit exactly
 * this on a research run and asked whether every job type had the same gap
 * — Sales already had the fix, PlusCities' two job types just never got it.
 *
 * @return array<int, array{type:string,run_id:string,label:string,progress_url:string}>
 */
function pluscities_active_jobs_for_client(string $client_id): array
{
    require_once __DIR__ . '/multisite/batch.php';
    $jobs = [];

    $bulkRun = ms_active_run(rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/runs');
    if ($bulkRun) {
        $jobs[] = [
            'type' => 'bulk', 'run_id' => $bulkRun['run_id'], 'label' => 'Building pages',
            'progress_url' => 'pluscities_job_progress.php?type=bulk&client_id=' . urlencode($client_id) . '&run_id=' . urlencode($bulkRun['run_id']),
        ];
    }

    $researchRun = ms_active_run(rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/research/runs');
    if ($researchRun) {
        $jobs[] = [
            'type' => 'research', 'run_id' => $researchRun['run_id'], 'label' => 'Researching cities',
            'progress_url' => 'pluscities_job_progress.php?type=research&client_id=' . urlencode($client_id) . '&run_id=' . urlencode($researchRun['run_id']),
        ];
    }

    // Same modular job-progress screen as the other two (2026-12-23) — see
    // pluscities_bulk_action_launch()'s own doc comment for why this job
    // type exists at all (a real Cloudflare-timeout production incident).
    $bulkActionRun = ms_active_run(rtrim(PLUSCITIES_BULK_RUNS_DIR, '/') . '/' . $client_id . '/bulk_action/runs');
    if ($bulkActionRun) {
        $label = ($bulkActionRun['action'] ?? '') === 'validate' ? 'Validating pages' : 'Regenerating blocks';
        $jobs[] = [
            'type' => 'bulk_action', 'run_id' => $bulkActionRun['run_id'], 'label' => $label,
            'progress_url' => 'pluscities_job_progress.php?type=bulk_action&client_id=' . urlencode($client_id) . '&run_id=' . urlencode($bulkActionRun['run_id']),
        ];
    }

    return $jobs;
}

/**
 * The visible "still running, here's where to watch it" pill(s) for
 * pluscities_active_jobs_for_client()'s own return shape — one real
 * rendering, reused by every client-listing screen (admin/pluscities_pages.
 * php, admin/pluscities_clients.php) instead of each screen formatting its
 * own copy of the same link. '' when there's nothing running, so a caller
 * can echo the result unconditionally.
 */
function pluscities_render_active_jobs_html(array $jobs): string
{
    $html = '';
    foreach ($jobs as $job) {
        $html .= '<a class="pc-active-job-pill" href="' . htmlspecialchars($job['progress_url']) . '" onclick="event.stopPropagation();">'
            . htmlspecialchars($job['label']) . ' &middot; view progress &rarr;</a>';
    }
    return $html;
}

/**
 * Which research topic (fact_cards.topic) a block type is actually grounded
 * in — or null if it isn't grounded in per-city research fact cards at all.
 * Extracted 2026-12-23 from pluscities_regenerate_block()'s own inline
 * resolution (same exact rules, not a second hand-written copy) so the new
 * research-staleness check below can never disagree with what regeneration
 * itself would actually fetch:
 *   - hero/overview: client facts only, no externally-sourced claims.
 *   - service_area: pure structural, no AI writing at all.
 *   - cited_expert_guidance: a niche-wide lookup
 *     (pluscities_expert_guidance_fact_cards()), not a per-city topic.
 *   - neighborhoods: a plain city dataset (real ZIP/landmark names), not a
 *     researched fact-card topic.
 *   - faq: hardcoded to "permits" regardless of its own name.
 *   - everything else: the block's own type name, UNLESS the driver library
 *     names a different real topic for it (e.g. seasonal_guide -> "seasons",
 *     hoa_rules -> "hoa") — the exact bug already fixed once in
 *     pluscities_regenerate_block(), not reintroduced here as a hand-
 *     maintained override map.
 */
function pluscities_block_research_topic(string $block_type): ?string
{
    if (in_array($block_type, ['hero', 'hero_nearby', 'overview', 'service_area', 'cited_expert_guidance', 'neighborhoods'], true)) {
        return null;
    }
    if ($block_type === 'faq') return 'permits';

    $driverKey = pluscities_driver_block_type_index()[$block_type] ?? null;
    $driverRow = $driverKey !== null ? (pluscities_driver_library()[$driverKey] ?? null) : null;
    return ($driverRow !== null && $driverRow['source']['type'] === 'research')
        ? $driverRow['source']['topic'] : $block_type;
}

/**
 * A stable hash of whatever REAL DATA actually fed one block's last
 * generation — research facts, client profile facts, city/service identity,
 * plus whatever else a specific block type folds in (FAQ's real-data facts,
 * neighborhoods' local-area facts, etc., passed via $extra). Deliberately
 * does NOT include the block's own prompt/instruction wording — a reworded
 * instruction is a deliberate human change (e.g. 2026-12-23's meta-
 * description rewording), not something this cache should silently
 * invalidate on its own; an explicit Regenerate (or Force) is the real
 * trigger for that, same as it already was before this existed.
 *
 * pluscities_regenerate_block() skips the real AI call when this hasn't
 * changed since the block's last real generation — added 2026-12-23 after
 * comparing against Site Factory's own input-hash cache (includes/
 * multisite/ai_cache.php), which PlusCities had no equivalent of: a fleet-
 * wide "Regenerate all unlocked blocks" sweep was re-paying for every block
 * regardless of whether its real inputs had actually changed.
 */
function pluscities_block_input_hash(array $facts, array $clientFacts, array $context, array $extra = []): string
{
    // 'client_id' is logging metadata (added to $context 2026-12-29 so the
    // writer functions could attribute an AI cost-log row to the right
    // client), never a real content input — found live 2026-12-29: it broke
    // staleness detection fleet-wide the moment it was added, because this
    // function is fed by TWO separately hand-written $context builders
    // (pluscities_regenerate_block() and pluscities_page_research_status(),
    // whose own doc comment explicitly warns they must "mirror exactly, field
    // for field") and only one of them got the new key. A page regenerated
    // after that change would show "stale" again immediately, forever — the
    // write-time hash included client_id, the check-time hash never did.
    // Stripped here, once, so neither builder has to carry this field for
    // the comparison to work, and no future metadata-only addition to
    // $context can silently break this again the same way.
    unset($context['client_id']);
    return hash('sha256', json_encode([$facts, $clientFacts, $context, $extra]));
}

/**
 * One page's research status — a 3-state refinement of what the old
 * per-city "Researched" dot approximated, added 2026-12-23 after a live
 * case showed it could be wrong: a city whose only successful research was
 * a topic this niche doesn't even use (e.g. "hazards", cut from Septic's
 * block pool a while back) showed as "Researched" even though nothing on
 * the page actually benefited.
 *
 * Redefined the same day, hours later: the original version compared what a
 * block actually CITED ($fact_ids) against what's currently active for its
 * topic — which meant the dot's answer depended on the AI's phrasing choice
 * on a given generation (whether it happened to work a fact into the
 * sentence), not on whether the content was actually produced from current
 * research. A block regenerated with up-to-date facts that simply chose not
 * to mention one of them showed as "stale" (red) even though nothing was
 * wrong — confirmed live on 3 of Septic Partners LLC's pages, and flagged
 * directly: "red means bad" to anyone looking at it, so a check that goes
 * red over a legitimate editorial choice is actively misleading, not just
 * imprecise. Now compares pluscities_block_current_input_hash() (the SAME
 * computation pluscities_regenerate_block() uses to decide whether to skip)
 * against the block's stored input_hash — deterministic: either this
 * block's content was generated knowing about today's research, or it
 * wasn't, independent of what the model chose to write.
 *
 * Checks only this page's own UNLOCKED blocks (a locked block was
 * deliberately hand-edited — not this check's business).
 *
 * - 'none'    — no block on this page has a research dimension with
 *               anything currently active for it (nothing to act on; may
 *               just mean no source was ever findable for this city/niche).
 * - 'stale'   — at least one unlocked block's current hash no longer
 *               matches what's stored — real, actionable: Regenerate would
 *               pick it up.
 * - 'current' — every unlocked block with a research dimension was already
 *               generated from exactly today's research.
 *
 * @return array{status:string, stale_topics:array<string>}
 */
/**
 * Has this CITY ITSELF been researched — a different question from
 * pluscities_page_research_status() below, which asks "has this PAGE's
 * content absorbed it." Research is city-scoped and shared (spec's
 * "research once, reuse everywhere"): one city needs researching exactly
 * once, regardless of how many pages/services/clients serve it, so this
 * belongs on the Pages screen's city-group row, not repeated per page.
 *
 * Cache-read only — every lookup here is a plain SELECT against fact_cards/
 * datasets, never a live SERP/AI/Zippopotam call, so this is always safe to
 * compute on every Pages screen render regardless of how many cities are
 * shown. Checks the fixed 6-topic city research catalog
 * (pluscities_research_catalog()) plus the two dataset providers backing
 * the 'neighborhoods' block (zip_codes, landmarks) — the same 8 things
 * "Research this city" itself tries.
 *
 * @return array{status:string,researched:int,total:int,missing:array<string>}
 */
function pluscities_city_research_coverage(string $city_id, array $niche): array
{
    $db = pluscities_db();
    $catalog = pluscities_research_catalog();

    // Scoped to what THIS niche actually needs, same discipline as the
    // page-level check (pluscities_block_current_input_hash()'s has_facts)
    // — checking a topic no block in this niche's pool ever reads (e.g.
    // "hazards" for med-spa) would mean no city could ever show fully
    // researched, the exact false-red problem already fixed once today.
    // 'permits' is always included regardless of pool: the FAQ block
    // hardcodes that topic (pluscities_block_research_topic('faq')) and
    // every niche has an FAQ.
    $neededTopics = ['permits' => true];
    // Niche-scoped topics (e.g. dental-practice's cost_factors) live in the
    // niche's OWN catalog, keyed by niche_id not city_id, and are a disjoint
    // set from $catalog above — a topic can be in one or the other, never
    // both. Split here so each gets looked up against the right scope below;
    // mixing them into one city-scoped query is the bug that let a city show
    // fully "Researched" while a niche-wide fact every one of its pages
    // actually needs was never found at all (confirmed live,
    // apex-dental-institute's cost_factors gap, 2026-12-28).
    $neededNicheTopics = [];
    $needsNeighborhoods = false;
    $pool = array_merge($niche['city_blocks'] ?? [], $niche['always_city_blocks'] ?? [],
        $niche['service_blocks'] ?? [], $niche['always_service_blocks'] ?? []);
    foreach (array_unique($pool) as $blockType) {
        if ($blockType === 'neighborhoods') { $needsNeighborhoods = true; continue; }
        $topic = pluscities_block_research_topic((string) $blockType);
        if ($topic === null) continue;
        if (isset($catalog[$topic])) $neededTopics[$topic] = true;
        elseif (isset($niche['niche_research_topic_catalog'][$topic])) $neededNicheTopics[$topic] = true;
    }

    $missing = [];
    $researched = 0;
    $lastAt = null;
    $factStmt = $db->prepare('SELECT checked_at FROM fact_cards WHERE scope = "city" AND scope_key = ? AND topic = ? AND status = "active"');
    foreach (array_keys($neededTopics) as $topic) {
        $factStmt->execute([$city_id, $topic]);
        $checkedAt = $factStmt->fetchColumn();
        if ($checkedAt !== false) { $researched++; if ($checkedAt > $lastAt) $lastAt = $checkedAt; } else { $missing[] = $topic; }
    }

    $nicheFactStmt = $db->prepare('SELECT checked_at FROM fact_cards WHERE scope = "niche" AND scope_key = ? AND topic = ? AND status = "active"');
    foreach (array_keys($neededNicheTopics) as $topic) {
        $nicheFactStmt->execute([(string) ($niche['niche_id'] ?? ''), $topic]);
        $checkedAt = $nicheFactStmt->fetchColumn();
        if ($checkedAt !== false) { $researched++; if ($checkedAt > $lastAt) $lastAt = $checkedAt; } else { $missing[] = $topic; }
    }

    if ($needsNeighborhoods) {
        $dataStmt = $db->prepare('SELECT fetched_at FROM datasets WHERE city_id = ? AND provider = ?');
        foreach (['zip_codes', 'landmarks'] as $provider) {
            $dataStmt->execute([$city_id, $provider]);
            $fetchedAt = $dataStmt->fetchColumn();
            if ($fetchedAt !== false) { $researched++; if ($fetchedAt > $lastAt) $lastAt = $fetchedAt; } else { $missing[] = $provider; }
        }
    }

    // "Never attempted" vs "tried, genuinely nothing findable" — added
    // 2026-12-29. Found live: Scott asking why the dot didn't show "research
    // not run" for 9 towns whose 'hazards' topic turned out to have simply
    // never been attempted — the popover's one blanket "these just don't
    // have a findable source" message couldn't tell the two apart, because
    // nothing recorded a failed attempt anywhere before today
    // (pluscities_research_city_all_topics() now logs one 'research_topic_
    // failed' event per real failure). A topic with no such event for this
    // city genuinely has never been tried; this just reads that back.
    $attemptedTopics = [];
    if ($missing) {
        $evStmt = $db->prepare('SELECT detail FROM events WHERE action = "research_topic_failed" AND target = ?');
        $evStmt->execute(['city:' . $city_id]);
        foreach ($evStmt->fetchAll(PDO::FETCH_COLUMN) as $detail) {
            $attemptedTopics[strtok((string) $detail, ':')] = true;
        }
    }
    $neverAttempted = array_values(array_filter($missing, fn($t) => !isset($attemptedTopics[$t])));
    $triedNotFound = array_values(array_filter($missing, fn($t) => isset($attemptedTopics[$t])));

    // Green once ANYTHING has been found, not only at 100% — added 2026-12-23
    // after Scott's own call: some topics (HOA rules specifically) have no
    // findable public source in most cities at all (private neighborhood
    // associations, not a city department — confirmed live trying real
    // searches for Akron, OH), so requiring every topic would mean a city
    // can NEVER go green no matter how many times Research is re-run. "We
    // ran the research, we got what we got" is the actual done state —
    // 'missing'/the X-of-Y count stays available for the popover, it's just
    // no longer treated as a reason to show red.
    $status = $researched === 0 ? 'none' : 'current';
    $total = count($neededTopics) + count($neededNicheTopics) + ($needsNeighborhoods ? 2 : 0);
    return ['status' => $status, 'researched' => $researched, 'total' => $total, 'missing' => $missing,
            'never_attempted' => $neverAttempted, 'tried_not_found' => $triedNotFound, 'last_at' => $lastAt];
}

/** Compact date code for a status dot — e.g. "12/23 8:11pm", or just
 *  "12/23" with $with_time=false. '' in, '' out, so a caller can always
 *  echo the result unconditionally. Added 2026-12-23: Scott's ask for every
 *  dot that has a real timestamp behind it to show one, short. */
function pluscities_short_datetime(?string $iso, bool $with_time = true): string
{
    if (!$iso) return '';
    $ts = strtotime($iso);
    if ($ts === false) return '';
    if (!$with_time) return date('n/j', $ts);
    // Single-letter A/P instead of am/pm — Scott's ask, keep it as short as
    // possible. PHP's date() has no one-letter token for this, so it's
    // built from the two-letter one.
    return date('n/j g:i', $ts) . strtoupper(date('a', $ts)[0]);
}

function pluscities_page_research_status(array $page, array $blocks): array
{
    static $clientCache = [];
    $clientId = $page['client_id'];
    if (!isset($clientCache[$clientId])) {
        $client = json_decode((string) @file_get_contents(PLUSCITIES_CLIENTS_DIR . $clientId . '.json'), true) ?: [];
        $clientCache[$clientId] = [
            'client' => $client,
            'niche'  => pluscities_niche_resolved($client['niche_id'] ?? '') ?: [],
        ];
    }
    $client = $clientCache[$clientId]['client'];
    $niche  = $clientCache[$clientId]['niche'];

    // Exactly pluscities_regenerate_block()'s own context-building, field for
    // field — $context feeds a hash comparison, so even a well-intentioned
    // approximation here (e.g. reusing $serviceLabel for primary_keyword)
    // silently never matches the real stored hash and reads every block as
    // stale. Confirmed live: that exact mistake briefly made every page on
    // the fleet show red.
    $serviceLabel = $page['service_key'];
    $primaryKeyword = $page['service_key'];
    $secondaryKeywords = [];
    foreach ($niche['services'] ?? [] as $svc) {
        if (($svc['slug'] ?? '') === $page['service_key']) {
            $serviceLabel = $svc['label'];
            $primaryKeyword = trim((string) ($svc['primary_keyword'] ?? '')) ?: $svc['slug'];
            $secondaryKeywords = $svc['secondary_keywords'] ?? [];
            break;
        }
    }
    $context = [
        'city_label' => pluscities_city_label($page['city_id']),
        'service_label' => $serviceLabel,
        'business_name' => $client['identity']['business_name'] ?? '',
        'primary_keyword' => $primaryKeyword,
        'secondary_keywords' => $secondaryKeywords,
        'business_model' => $client['business_model'] ?? 'company',
    ];
    $clientFacts = pluscities_client_facts_for_writer($client, $niche);

    $everHadTopic = false;
    $staleTopics = [];

    foreach ($blocks as $block) {
        if (!empty($block['locked'])) continue;
        $block['city_id'] = $page['city_id'];
        $block['service_key'] = $page['service_key'];
        $current = pluscities_block_current_input_hash($block, $client, $niche, $context, $clientFacts);
        if ($current['hash'] === null || !$current['has_facts']) continue; // no research dimension, or nothing researched yet — not this check's concern

        $everHadTopic = true;
        if ($current['hash'] !== ($block['input_hash'] ?? '')) {
            $topic = pluscities_block_research_topic((string) $block['block_type']) ?? (string) $block['block_type'];
            if (!in_array($topic, $staleTopics, true)) $staleTopics[] = $topic;
        }
    }

    if ($staleTopics) return ['status' => 'stale', 'stale_topics' => $staleTopics];
    return ['status' => $everHadTopic ? 'current' : 'none', 'stale_topics' => []];
}
