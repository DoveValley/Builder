<?php
/**
 * includes/sales_crm_batch.php — Sales CRM add-on, Phase 3: batch "Build
 * demos + printouts," the combined print packet, and Mark as mailed
 * (SALES_CRM_SPEC.md). Builds on Phase 2's single-lead pipeline
 * (includes/sales_crm_demo.php) — a batch is just many single builds,
 * queued together and run through a bounded concurrent pool instead of
 * Scott waiting on each one in turn.
 */

const SALES_CRM_BATCH_LIMIT = 25; // spec: "Limit 25 per batch."
const SALES_CRM_BATCH_CONCURRENCY = 5; // same default already proven for bulk block regen, see includes/pluscities_concurrency.php

/**
 * First usable town for a lead — target_towns (Phase 1's own editable
 * field, a plain comma-separated town-name list, e.g. "Keller, Southlake")
 * wins over office_cities (semicolon-separated "City, ST" pairs, filled in
 * automatically by discovery), since target_towns is what Scott actually
 * picked as a sales target; office_cities is only a fallback for leads
 * nobody's reviewed yet. State always comes from the lead's own `state`
 * column — confirmed reliable fleet-wide (unlike `city`, which the spec
 * warns is just whatever city was SEARCHED, every real qualified lead's own
 * `state` matched its real location). Never sales_prospects.city as a town.
 */
function sales_crm_lead_primary_town(array $lead): ?array
{
    $state = strtoupper(trim((string) ($lead['state'] ?? '')));

    foreach (explode(',', (string) ($lead['target_towns'] ?? '')) as $town) {
        $town = trim($town);
        if ($town !== '' && $state !== '') return ['city' => $town, 'state' => $state];
    }
    foreach (explode(';', (string) ($lead['office_cities'] ?? '')) as $pair) {
        $pair = trim($pair);
        if ($pair === '' || strpos($pair, ',') === false) continue;
        [$city, $ss] = array_map('trim', explode(',', $pair, 2) + ['', '']);
        if ($city !== '') return ['city' => $city, 'state' => $ss !== '' ? strtoupper($ss) : $state];
    }
    return null;
}

/**
 * Splits leadIds into buildable vs skipped, per the spec: "Leads missing a
 * town or mailing address are listed first and skipped, not guessed." Every
 * reason here is something sales_lead.php's Details form already collects
 * in Phase 1 — this never invents a town or address.
 *
 * @return array{valid: array<array{lead_id:int,city_id:string,state:string}>, skipped: array<array{lead_id:int,business_name:string,reason:string}>}
 */
function sales_crm_batch_validate(array $leadIds, string $service): array
{
    $valid = [];
    $skipped = [];
    foreach ($leadIds as $leadId) {
        $lead = sales_get_prospect((int) $leadId);
        if (!$lead) { $skipped[] = ['lead_id' => (int) $leadId, 'business_name' => '(not found)', 'reason' => 'Lead no longer exists']; continue; }

        $nicheId = sales_crm_pluscities_niche_id((string) $lead['niche']);
        if (!$nicheId) { $skipped[] = ['lead_id' => (int) $leadId, 'business_name' => $lead['business_name'], 'reason' => 'No demo support for niche "' . $lead['niche'] . '" yet']; continue; }

        $hasAddress = trim((string) $lead['mailing_street']) !== '' && trim((string) $lead['mailing_city']) !== ''
            && trim((string) $lead['mailing_state']) !== '' && trim((string) $lead['mailing_zip']) !== '';
        if (!$hasAddress) { $skipped[] = ['lead_id' => (int) $leadId, 'business_name' => $lead['business_name'], 'reason' => 'Missing mailing address']; continue; }

        $town = sales_crm_lead_primary_town($lead);
        if (!$town) { $skipped[] = ['lead_id' => (int) $leadId, 'business_name' => $lead['business_name'], 'reason' => 'Missing target town']; continue; }

        $cityId = sales_crm_resolve_city_id($town['city'], $town['state']);
        if (!$cityId) { $skipped[] = ['lead_id' => (int) $leadId, 'business_name' => $lead['business_name'], 'reason' => 'Town "' . $town['city'] . ', ' . $town['state'] . '" not found']; continue; }

        $valid[] = ['lead_id' => (int) $leadId, 'city_id' => $cityId, 'state' => $town['state']];
    }
    return ['valid' => $valid, 'skipped' => $skipped];
}

/**
 * Queues one lead_demos row per valid lead (all "queued" immediately — the
 * spec's own requirement: "Scott can leave the page," not wait on each one
 * in turn) and launches ONE detached batch coordinator
 * (sales_crm_batch_build_cli.php) that runs them through a bounded
 * concurrent pool. Returns the demo ids in the SAME order as $valid, so the
 * caller (and the later print step) can always recover "lead order."
 *
 * @param array $valid  sales_crm_batch_validate()'s own 'valid' list
 * @return array{demo_ids:int[]}
 */
function sales_crm_batch_queue(array $valid, string $service): array
{
    require_once __DIR__ . '/multisite/batch.php';

    $demoIds = [];
    $now = gmdate('Y-m-d H:i:s');
    $expires = gmdate('Y-m-d H:i:s', strtotime('+' . SALES_CRM_DEMO_EXPIRES_DAYS . ' days'));
    $db = sales_crm_db();
    foreach ($valid as $v) {
        $token = bin2hex(random_bytes(12));
        $stmt = $db->prepare(
            'INSERT INTO lead_demos (lead_id, service, city, state, token, status, created_at, expires_at) VALUES (?, ?, ?, ?, ?, "queued", ?, ?)'
        );
        $stmt->execute([$v['lead_id'], $service, $v['city_id'], $v['state'], $token, $now, $expires]);
        $demoIds[] = (int) $db->lastInsertId();
        sales_crm_log_activity($v['lead_id'], 'demo', '', 'Building demo (batch): ' . $service . ' in ' . $v['city_id']);
    }

    if ($demoIds) {
        $dir = sales_crm_demo_runs_dir();
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $script = __DIR__ . '/sales_crm_batch_build_cli.php';
        ms_launch_job_now($dir, '__SALES_CRM_BATCH_DONE__', $script, ['--demo-ids=' . implode(',', $demoIds)]);
    }

    return ['demo_ids' => $demoIds];
}

/**
 * Bulk "Mark as mailed" — one or many leads. Each one still goes through
 * sales_crm_change_status()'s own rule (never a direct write), so this
 * can't silently skip the next-step/date requirement; the date itself is
 * computed here from the spec's own setting (config.php's
 * SALES_CRM_DAYS_TO_FIRST_CALL), not left for the caller to guess.
 *
 * @return array{ok_ids:int[], errors: array<array{lead_id:int,error:string}>}
 */
function sales_crm_batch_mark_mailed(array $leadIds): array
{
    $nextDate = gmdate('Y-m-d', strtotime('+' . SALES_CRM_DAYS_TO_FIRST_CALL . ' days'));
    $okIds = [];
    $errors = [];
    foreach ($leadIds as $leadId) {
        $result = sales_crm_change_status((int) $leadId, 'mailed', 'First call', $nextDate);
        if ($result['ok']) $okIds[] = (int) $leadId;
        else $errors[] = ['lead_id' => (int) $leadId, 'error' => $result['error']];
    }
    return ['ok_ids' => $okIds, 'errors' => $errors];
}

/** Current status of every demo in a batch, in the order given — what the progress page polls. */
function sales_crm_batch_status(array $demoIds): array
{
    if (!$demoIds) return [];
    $db = sales_crm_db();
    $placeholders = implode(',', array_fill(0, count($demoIds), '?'));
    $stmt = $db->prepare("SELECT * FROM lead_demos WHERE id IN ($placeholders)");
    $stmt->execute($demoIds);
    $byId = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $byId[(int) $row['id']] = $row;
    $out = [];
    foreach ($demoIds as $id) if (isset($byId[$id])) $out[] = $byId[$id];
    return $out;
}
