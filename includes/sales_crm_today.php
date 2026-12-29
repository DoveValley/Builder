<?php
/**
 * includes/sales_crm_today.php — Phase 4's "Today" dashboard
 * (SALES_CRM_SPEC.md): Overdue / Calls due today / Demos today. Pure
 * read/query module over data Phases 1-3 already created (next_step/
 * next_step_date on sales_prospects, lead_activity, lead_demos) — no new
 * schema, no new write paths.
 */

/**
 * @return array{overdue:array,calls_today:array,demos_today:array}
 */
function sales_crm_today_lists(): array
{
    $today = gmdate('Y-m-d');
    $db = sales_db();
    $stmt = $db->query("SELECT * FROM sales_prospects WHERE next_step_date != ''");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $overdue = [];
    $callsToday = [];
    $demosToday = [];
    foreach ($rows as $r) {
        $date = substr((string) $r['next_step_date'], 0, 10);
        if ($date >= $today && $date !== $today) continue; // future — not Today's concern
        $enriched = sales_crm_today_enrich($r);
        if ($date < $today) { $overdue[] = $enriched; continue; }
        // Spec: "Demos today" is its own list, separate from a plain call —
        // a lead in demo_booked has an actual appointment today, not just a
        // follow-up call.
        if ($r['status'] === 'demo_booked') $demosToday[] = $enriched;
        else $callsToday[] = $enriched;
    }

    // Spec: "Mark leads whose preview was opened in the last 7 days and sort
    // them first" — within each list, not instead of date order.
    $sortFn = fn($a, $b) => ($b['opened_recently'] <=> $a['opened_recently']) ?: strcmp((string) $a['next_step_date'], (string) $b['next_step_date']);
    usort($overdue, $sortFn);
    usort($callsToday, $sortFn);
    usort($demosToday, $sortFn);

    return ['overdue' => $overdue, 'calls_today' => $callsToday, 'demos_today' => $demosToday];
}

/** Adds last_note, preview_token, opened_recently, town_label to one lead row. */
function sales_crm_today_enrich(array $lead): array
{
    $leadId = (int) $lead['id'];
    $db = sales_crm_db();

    $stmt = $db->prepare('SELECT outcome, body, type FROM lead_activity WHERE lead_id = ? ORDER BY created_at DESC, id DESC LIMIT 1');
    $stmt->execute([$leadId]);
    $lastActivity = $stmt->fetch(PDO::FETCH_ASSOC);
    $lead['last_note'] = $lastActivity
        ? trim(($lastActivity['outcome'] !== '' ? $lastActivity['outcome'] : ucfirst($lastActivity['type'])) . ($lastActivity['body'] !== '' ? ': ' . $lastActivity['body'] : ''))
        : '';

    $stmt = $db->prepare('SELECT token FROM lead_demos WHERE lead_id = ? AND status = "ready" ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([$leadId]);
    $lead['preview_token'] = (string) ($stmt->fetchColumn() ?: '');

    $stmt = $db->prepare('SELECT MAX(last_opened_at) FROM lead_demos WHERE lead_id = ?');
    $stmt->execute([$leadId]);
    $lastOpened = (string) ($stmt->fetchColumn() ?: '');
    $lead['opened_recently'] = $lastOpened !== '' && $lastOpened >= gmdate('Y-m-d H:i:s', strtotime('-7 days'));

    $town = sales_crm_lead_primary_town($lead);
    $lead['town_label'] = $town ? ($town['city'] . ', ' . $town['state']) : '';

    return $lead;
}
