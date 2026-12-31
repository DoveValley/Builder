<?php
/**
 * includes/sales_customers.php — the Customer system (CUSTOMERS_TAB_SPEC.md +
 * SIGNUP_TRACKING_SPEC.md). Genuinely separate from both Prospecting/Pipeline
 * (includes/sales_crm.php) and the page-builder's client records
 * (pluscities_clients/*.json) — the only thing shared with either is an ID:
 * `lead_id` links back to a sales_prospects row, `client_id` (once set) links
 * to a pluscities_clients/*.json file. This module never reads or writes
 * sales_prospects directly (same rule sales_crm.php itself follows) and never
 * writes pluscities_clients/*.json except through the one explicit "link an
 * existing client" helper below, which uses the same atomic writer
 * pluscities_clients_save.php itself uses — not a parallel write path.
 *
 * Tables live in the same sqlite file sales_crm_db() already owns (sales.db),
 * created lazily the same way. Assumes config.php, includes/sales_prospecting.php
 * and includes/sales_crm.php are already loaded by the caller.
 */

/**
 * Ordered stage catalog — hardcoded, same shape as sales_crm_status_labels().
 * 'awaiting_payment' is not one Scott ever picks from a dropdown (see
 * sales_customer_manual_stage_options() below) — it's the one stage the
 * Stripe webhook itself moves a customer out of, same as the spec's own
 * "the upfront payment puts them in stage 1" rule (whatever that payment amount is — tracked, not assumed).
 */
function sales_customer_stage_labels(): array
{
    return [
        'awaiting_payment' => 'Awaiting payment',
        'needs_setup'    => 'Needs setup',
        'building_pages' => 'Building pages',
        'customer_review'=> 'Customer review',
        'live_counting'  => 'Live, counting calls',
        'paying_monthly' => 'Paying monthly',
        'ended'          => 'Ended',
    ];
}

/** What actually appears in the stage dropdown — every real stage except the one the webhook itself owns. */
function sales_customer_manual_stage_options(): array
{
    $labels = sales_customer_stage_labels();
    unset($labels['awaiting_payment']);
    return $labels;
}

function sales_customers_db(): PDO
{
    static $ready = false;
    $db = sales_db();
    if ($ready) return $db;

    $db->exec('CREATE TABLE IF NOT EXISTS customers (
        id                      INTEGER PRIMARY KEY AUTOINCREMENT,
        lead_id                 INTEGER NOT NULL UNIQUE,
        client_id               TEXT DEFAULT "",
        stage                   TEXT NOT NULL DEFAULT "needs_setup",
        stage_changed_at        TEXT NOT NULL,
        monthly_price           REAL DEFAULT NULL,
        stripe_checkout_session_id TEXT DEFAULT "",
        stripe_customer_id      TEXT DEFAULT "",
        stripe_subscription_id  TEXT DEFAULT "",
        upfront_paid_at         TEXT DEFAULT "",
        upfront_amount          REAL DEFAULT NULL,
        payer_name              TEXT DEFAULT "",
        payer_email             TEXT DEFAULT "",
        terms_accepted          INTEGER NOT NULL DEFAULT 0,
        terms_version           TEXT DEFAULT "",
        setup_towns             TEXT DEFAULT "",
        setup_services          TEXT DEFAULT "",
        setup_phone             TEXT DEFAULT "",
        setup_website_access    TEXT DEFAULT "",
        setup_claims            TEXT DEFAULT "",
        setup_approver          TEXT DEFAULT "",
        pages_live_at           TEXT DEFAULT "",
        monthly_started_at      TEXT DEFAULT "",
        ended_at                TEXT DEFAULT "",
        ended_reason            TEXT DEFAULT "",
        created_at              TEXT NOT NULL,
        updated_at              TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_customers_lead_id ON customers(lead_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_customers_stage ON customers(stage)');

    $db->exec('CREATE TABLE IF NOT EXISTS customer_calls (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        lead_id         INTEGER NOT NULL,
        call_at         TEXT NOT NULL,
        duration_seconds INTEGER NOT NULL DEFAULT 0,
        caller_number   TEXT DEFAULT "",
        review_status   TEXT NOT NULL DEFAULT "needs_review",
        reviewed_at     TEXT DEFAULT "",
        created_at      TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_customer_calls_lead_id ON customer_calls(lead_id)');

    $db->exec('CREATE TABLE IF NOT EXISTS customer_files (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        lead_id         INTEGER NOT NULL,
        label           TEXT NOT NULL,
        file_path       TEXT NOT NULL,
        original_filename TEXT DEFAULT "",
        mime_type       TEXT DEFAULT "",
        uploaded_at     TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_customer_files_lead_id ON customer_files(lead_id)');

    // Dedup for the MoreTowns Stripe webhook — "ignore repeats of the same
    // event" per both specs. The agency webhook (admin/stripe_webhook.php)
    // gets away without this because every field it writes is naturally
    // idempotent (set status='active' twice, no harm); this module logs
    // activity rows and moves stages, neither of which is safe to replay.
    $db->exec('CREATE TABLE IF NOT EXISTS stripe_events_processed (
        event_id    TEXT PRIMARY KEY,
        type        TEXT NOT NULL,
        processed_at TEXT NOT NULL
    )');

    // "If it's missing or matches nobody, put it in an Unmatched payments
    // list for Scott. Never guess." — a real Stripe payment with no lead
    // match is money that came in with nowhere to file it; it must stay
    // visible until Scott resolves it by hand, not get silently dropped.
    $db->exec('CREATE TABLE IF NOT EXISTS stripe_unmatched_payments (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        stripe_session_id TEXT DEFAULT "",
        raw_reference   TEXT DEFAULT "",
        amount          REAL DEFAULT 0,
        payer_email     TEXT DEFAULT "",
        resolved_at     TEXT DEFAULT "",
        created_at      TEXT NOT NULL
    )');

    $ready = true;
    return $db;
}

/** @return array{processed:bool} processed=false means this event_id was already handled — caller should skip side effects but still 200 the webhook. */
function sales_stripe_event_claim(string $eventId, string $type): array
{
    $stmt = sales_customers_db()->prepare(
        'INSERT OR IGNORE INTO stripe_events_processed (event_id, type, processed_at) VALUES (?, ?, ?)'
    );
    $stmt->execute([$eventId, $type, gmdate('Y-m-d H:i:s')]);
    return ['processed' => $stmt->rowCount() > 0];
}

function sales_customer_log_unmatched_payment(string $sessionId, string $rawReference, float $amount, string $payerEmail): bool
{
    return sales_customers_db()->prepare(
        'INSERT INTO stripe_unmatched_payments (stripe_session_id, raw_reference, amount, payer_email, created_at) VALUES (?, ?, ?, ?, ?)'
    )->execute([$sessionId, $rawReference, $amount, $payerEmail, gmdate('Y-m-d H:i:s')]);
}

function sales_customer_list_unmatched_payments(): array
{
    $stmt = sales_customers_db()->query('SELECT * FROM stripe_unmatched_payments WHERE resolved_at = "" ORDER BY created_at DESC');
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** The next weekday after today (UTC) — Stripe payments can land any day, but "call to set up" is never scheduled for a weekend. */
function sales_customer_next_business_day(): string
{
    $d = new DateTime('tomorrow', new DateTimeZone('UTC'));
    while ((int) $d->format('N') >= 6) $d->modify('+1 day');
    return $d->format('Y-m-d');
}

function sales_customer_get(int $leadId): ?array
{
    $stmt = sales_customers_db()->prepare('SELECT * FROM customers WHERE lead_id = ?');
    $stmt->execute([$leadId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Idempotent — called both from the manual "Won" status dropdown (no
 * payment data) and from the Stripe webhook (real payment data). Either
 * path can run first: a lead marked Won by hand first still gets its row
 * filled in by a later webhook event, and a webhook that arrives first
 * doesn't get clobbered by a redundant manual status click afterward.
 */
function sales_customer_ensure_exists(int $leadId, array $payment = []): array
{
    $db = sales_customers_db();
    $existing = sales_customer_get($leadId);
    $now = gmdate('Y-m-d H:i:s');

    // "The upfront payment puts them in stage 1" (CUSTOMERS_TAB_SPEC.md's own wording was "$99," but the real amount is whatever Stripe actually collected, stored in upfront_amount, not hardcoded) — a row
    // created with real payment data already in hand (the webhook beat a
    // manual Won to it) starts straight at Needs setup; one created with no
    // payment yet (a manual Won, or the sign-up link being sent) starts at
    // Awaiting payment and is moved by the payment arriving later, never by
    // Scott picking it from the stage dropdown.
    $hasPayment = !empty($payment['upfront_paid_at']);

    if (!$existing) {
        $stmt = $db->prepare('INSERT INTO customers
            (lead_id, stage, stage_changed_at, monthly_price, stripe_checkout_session_id,
             stripe_customer_id, upfront_paid_at, upfront_amount, payer_name, payer_email, terms_accepted,
             terms_version, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $leadId, $hasPayment ? 'needs_setup' : 'awaiting_payment', $now,
            $payment['monthly_price'] ?? null,
            $payment['stripe_checkout_session_id'] ?? '',
            $payment['stripe_customer_id'] ?? '',
            $payment['upfront_paid_at'] ?? '',
            $payment['upfront_amount'] ?? null,
            $payment['payer_name'] ?? '',
            $payment['payer_email'] ?? '',
            !empty($payment['terms_accepted']) ? 1 : 0,
            $payment['terms_version'] ?? '',
            $now, $now,
        ]);
        sales_crm_log_activity($leadId, 'customer', '', 'Became a customer (stage: ' . ($hasPayment ? 'Needs setup' : 'Awaiting payment') . ')');
        return sales_customer_get($leadId);
    }

    // Already exists (e.g. created by a manual Won first) — fill in payment
    // fields the webhook knows about that aren't set yet, and this is the
    // moment it moves from Awaiting payment to Needs setup. Never overwrites
    // a field that already has a value, so a second webhook retry is a no-op.
    if ($hasPayment && $existing['upfront_paid_at'] === '') {
        $fields = [];
        $vals = [];
        foreach (['monthly_price', 'stripe_checkout_session_id', 'stripe_customer_id', 'upfront_paid_at', 'upfront_amount', 'payer_name', 'payer_email', 'terms_version'] as $k) {
            if (isset($payment[$k]) && $payment[$k] !== '') { $fields[] = "$k = ?"; $vals[] = $payment[$k]; }
        }
        if (isset($payment['terms_accepted'])) { $fields[] = 'terms_accepted = ?'; $vals[] = $payment['terms_accepted'] ? 1 : 0; }
        if ($existing['stage'] === 'awaiting_payment') { $fields[] = 'stage = ?'; $vals[] = 'needs_setup'; $fields[] = 'stage_changed_at = ?'; $vals[] = $now; }
        if ($fields) {
            $fields[] = 'updated_at = ?'; $vals[] = $now; $vals[] = $leadId;
            $db->prepare('UPDATE customers SET ' . implode(', ', $fields) . ' WHERE lead_id = ?')->execute($vals);
            sales_crm_log_activity($leadId, 'customer', '', 'Payment received — stage changed to Needs setup');
        }
    }
    return sales_customer_get($leadId);
}

function sales_customer_change_stage(int $leadId, string $stage): array
{
    $labels = sales_customer_manual_stage_options();
    if (!isset($labels[$stage])) return ['ok' => false, 'error' => 'Invalid stage'];
    if (!sales_customer_get($leadId)) return ['ok' => false, 'error' => 'Not a customer yet'];

    $now = gmdate('Y-m-d H:i:s');
    $fields = ['stage' => $stage, 'stage_changed_at' => $now, 'updated_at' => $now];
    if ($stage === 'live_counting') $fields['pages_live_at'] = $now;
    if ($stage === 'paying_monthly') $fields['monthly_started_at'] = $now;
    if ($stage === 'ended') $fields['ended_at'] = $now;

    $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
    $vals = array_values($fields);
    $vals[] = $leadId;
    sales_customers_db()->prepare("UPDATE customers SET $set WHERE lead_id = ?")->execute($vals);

    sales_crm_log_activity($leadId, 'customer', $stage, 'Customer stage changed to ' . $labels[$stage]);
    return ['ok' => true, 'error' => null];
}

function sales_customer_update_setup(int $leadId, array $fields): bool
{
    if (!sales_customer_get($leadId)) return false;
    $allowed = ['setup_towns', 'setup_services', 'setup_phone', 'setup_website_access', 'setup_claims', 'setup_approver', 'monthly_price'];
    $set = [];
    $vals = [];
    foreach ($allowed as $k) {
        if (array_key_exists($k, $fields)) { $set[] = "$k = ?"; $vals[] = $fields[$k]; }
    }
    if (!$set) return true;
    $set[] = 'updated_at = ?'; $vals[] = gmdate('Y-m-d H:i:s');
    $vals[] = $leadId;
    return sales_customers_db()->prepare('UPDATE customers SET ' . implode(', ', $set) . ' WHERE lead_id = ?')->execute($vals);
}

/** Pre-payment "I sent the link" tracking — lightweight, lives in the existing lead_activity log rather than a new table, since no customer row exists yet at this point. */
function sales_customer_mark_link_sent(int $leadId, string $priceLabel, string $link): bool
{
    return sales_crm_log_activity($leadId, 'signup_sent', $priceLabel, $link);
}

function sales_customer_latest_signup_sent(int $leadId): ?array
{
    foreach (sales_crm_list_activity($leadId) as $a) {
        if ($a['type'] === 'signup_sent') return $a;
    }
    return null;
}

/** Scott adding a call by hand — the spec's fallback until live call tracking is connected (a later step). */
function sales_customer_log_call(int $leadId, string $callAt, int $durationSeconds, string $callerNumber): bool
{
    return sales_customers_db()->prepare(
        'INSERT INTO customer_calls (lead_id, call_at, duration_seconds, caller_number, created_at) VALUES (?, ?, ?, ?, ?)'
    )->execute([$leadId, $callAt, $durationSeconds, $callerNumber, gmdate('Y-m-d H:i:s')]);
}

function sales_customer_list_calls(int $leadId): array
{
    $stmt = sales_customers_db()->prepare('SELECT * FROM customer_calls WHERE lead_id = ? ORDER BY call_at DESC, id DESC');
    $stmt->execute([$leadId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Marking a call the wrong way can be undone — this just re-applies whichever status is passed, no one-way lock. */
function sales_customer_review_call(int $callId, string $status): bool
{
    if (!in_array($status, ['needs_review', 'counts', 'does_not_count'], true)) return false;
    return sales_customers_db()->prepare(
        'UPDATE customer_calls SET review_status = ?, reviewed_at = ? WHERE id = ?'
    )->execute([$status, gmdate('Y-m-d H:i:s'), $callId]);
}

/** @return array{counted:int,reviewed:int,needs_review:int} */
function sales_customer_call_counts(int $leadId): array
{
    $counts = ['counted' => 0, 'reviewed' => 0, 'needs_review' => 0];
    foreach (sales_customer_list_calls($leadId) as $c) {
        if ($c['review_status'] === 'counts') { $counts['counted']++; $counts['reviewed']++; }
        elseif ($c['review_status'] === 'does_not_count') { $counts['reviewed']++; }
        else { $counts['needs_review']++; }
    }
    return $counts;
}

function sales_customer_add_file(int $leadId, string $label, string $tmpPath, string $originalFilename, string $mimeType): array
{
    $dir = sales_state_dir() . '/customer_files/' . $leadId;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create storage folder'];
    }
    $ext = pathinfo($originalFilename, PATHINFO_EXTENSION);
    $randomName = bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . preg_replace('/[^a-zA-Z0-9]/', '', $ext) : '');
    $dest = $dir . '/' . $randomName;
    if (!@move_uploaded_file($tmpPath, $dest) && !@rename($tmpPath, $dest)) {
        return ['ok' => false, 'error' => 'Could not save the file'];
    }
    sales_customers_db()->prepare(
        'INSERT INTO customer_files (lead_id, label, file_path, original_filename, mime_type, uploaded_at) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$leadId, $label, $dest, $originalFilename, $mimeType, gmdate('Y-m-d H:i:s')]);
    return ['ok' => true, 'error' => null];
}

function sales_customer_list_files(int $leadId): array
{
    $stmt = sales_customers_db()->prepare('SELECT * FROM customer_files WHERE lead_id = ? ORDER BY uploaded_at DESC, id DESC');
    $stmt->execute([$leadId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sales_customer_set_client_id(int $leadId, string $clientId): bool
{
    if (!sales_customer_get($leadId)) return false;
    return sales_customers_db()->prepare(
        'UPDATE customers SET client_id = ?, updated_at = ? WHERE lead_id = ?'
    )->execute([$clientId, gmdate('Y-m-d H:i:s'), $leadId]);
}

/**
 * "Link existing client" — the one, explicit, single-purpose place this
 * module is allowed to write to a pluscities_clients/*.json file, using the
 * exact same atomic writer pluscities_clients_save.php itself uses (not a
 * parallel write path). Never guesses a match — the caller already had
 * Scott pick the client_id. Refuses to relink a client that's already tied
 * to a different lead, so "one client to one lead" can't be silently broken.
 */
function sales_customer_link_existing_client(int $leadId, string $clientId): array
{
    require_once __DIR__ . '/pluscities_niche_library.php';
    $file = PLUSCITIES_CLIENTS_DIR . $clientId . '.json';
    if (!is_file($file)) return ['ok' => false, 'error' => 'Client not found'];

    $client = json_decode((string) file_get_contents($file), true);
    if (!is_array($client)) return ['ok' => false, 'error' => 'Could not read client record'];

    $existingLeadId = (int) ($client['lead_id'] ?? 0);
    if ($existingLeadId !== 0 && $existingLeadId !== $leadId) {
        return ['ok' => false, 'error' => 'That client is already linked to a different lead (MT-' . $existingLeadId . ')'];
    }

    $client['lead_id'] = $leadId;
    if (!pluscities_atomic_write_json($file, $client)) return ['ok' => false, 'error' => 'Could not save client record'];

    sales_customer_set_client_id($leadId, $clientId);
    sales_crm_log_activity($leadId, 'customer', '', 'Linked to existing client ' . $clientId);
    return ['ok' => true, 'error' => null];
}

/** Top-line numbers for the Customers tab. */
function sales_customer_summary(): array
{
    $db = sales_customers_db();
    $out = ['in_setup' => 0, 'live_counting' => 0, 'paying_monthly' => 0, 'monthly_total' => 0.0];
    $stmt = $db->query('SELECT stage, monthly_price FROM customers WHERE stage NOT IN ("ended", "awaiting_payment")');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (in_array($row['stage'], ['needs_setup', 'building_pages', 'customer_review'], true)) $out['in_setup']++;
        elseif ($row['stage'] === 'live_counting') $out['live_counting']++;
        elseif ($row['stage'] === 'paying_monthly') { $out['paying_monthly']++; $out['monthly_total'] += (float) ($row['monthly_price'] ?? 0); }
    }
    return $out;
}

/**
 * Every real customer, newest first — the Customers tab's own list reads
 * this, then joins display-only fields from the lead/client records itself.
 * Excludes Awaiting payment on purpose: per the spec, a lead only "appears
 * in Customers" once the upfront payment lands, not the moment Won creates the stub row.
 */
function sales_customer_list_all(): array
{
    $stmt = sales_customers_db()->query('SELECT * FROM customers WHERE stage != "awaiting_payment" ORDER BY updated_at DESC');
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
