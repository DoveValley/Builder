<?php
/**
 * includes/sales_crm.php — the Sales CRM add-on (SALES_CRM_SPEC.md). Sits on
 * top of includes/sales_prospecting.php rather than beside it: that module's
 * own docblock says "nothing outside this module reads or writes
 * sales_prospects" — so this file never touches that table directly, only
 * through sales_prospecting.php's own sales_get_prospect()/
 * sales_update_prospect(). This module owns the two tables the CRM spec adds
 * (lead_activity, lead_demos) and the funnel rules (status catalog, the
 * next-step-required rule, the lead_id <-> MT- reference code).
 *
 * Phase 1 only: lead_id linking + the company detail page. lead_demos exists
 * here as a table (so Phase 2's build button has somewhere to write) but
 * nothing in this phase populates or reads it yet.
 *
 * Assumes config.php and includes/sales_prospecting.php are already loaded
 * by the caller, same convention sales_prospecting.php itself uses.
 */

/**
 * Every status the funnel recognizes, in display order. Single source of
 * truth — sales.php, sales_save.php and sales_lead.php all read this instead
 * of each keeping their own copy, which is how the old $statusLabels array
 * in sales.php came to be missing 'qualified_has_pages' from sales_save.php's
 * $allowedStatus list (two hand-kept copies, one updated and one not).
 */
function sales_crm_status_labels(): array
{
    return [
        'new'                 => 'New',
        'qualified'           => 'Qualified',
        'mailed'              => 'Mailed',
        'contacted'           => 'Calling',
        'demo_booked'         => 'Demo booked',
        'demo_done'           => 'Demo done',
        'won'                 => 'Won',
        'live'                => 'Live',
        'later'               => 'Later',
        'lost'                => 'Lost',
        'qualified_has_pages' => 'Qualified - has pages',
        'not_interested'      => 'Not interested',
    ];
}

/** A lead sitting in one of these can't be saved without next_step + next_step_date. */
function sales_crm_status_requires_next_step(string $status): bool
{
    return in_array($status, ['mailed', 'contacted', 'demo_booked', 'demo_done', 'won', 'later'], true);
}

/** Lost can't be saved without a reason — the spec's own status table: "Lost | needs a reason." */
function sales_crm_status_requires_lost_reason(string $status): bool
{
    return $status === 'lost';
}

function sales_crm_reference_code(int $leadId): string { return 'MT-' . $leadId; }

/**
 * Everything Scott edits via the admin Parameters tab (admin/sales_parameters.php)
 * rather than a code file — the mailer letter's price-by-trade, quote, calendar
 * link and sender phone. Stored as one JSON blob under a single row (one settings
 * object that's always read/written together — not worth a column-per-field
 * schema migration every time a new field is added) in the same sqlite DB
 * sales_crm_db() already owns.
 *
 * Trade keys are the real sales_prospects.niche values (sales_crm_niche_map()'s
 * keys) so a lead's own niche string looks itself up directly, no second mapping.
 */
function sales_crm_settings_defaults(): array
{
    return [
        'sender_phone'           => '214-663-3693',
        'calendar_link'          => 'calendly.com/moretowns',
        'quote_enabled'          => true,
        'quote_text'             => 'The best, most reasonable salesperson I ever hired.',
        'quote_name'             => 'Midway Press, Dallas',
        'setup_fee_waived_count' => 5,
        'trades'                 => [
            'septic_system_service'             => ['label' => 'Septic', 'price' => 300, 'setup_fee_waived' => true, 'stripe_link' => ''],
            'Foundation repair'                 => ['label' => 'Foundation repair', 'price' => 500, 'setup_fee_waived' => true, 'stripe_link' => ''],
            'water_damage_restoration_service'   => ['label' => 'Restoration', 'price' => 500, 'setup_fee_waived' => true, 'stripe_link' => ''],
            'medical_spa'                        => ['label' => 'Med spa', 'price' => 500, 'setup_fee_waived' => true, 'stripe_link' => ''],
        ],
        // SIGNUP_TRACKING_SPEC.md — Scott makes each Stripe Payment Link himself
        // in Stripe's dashboard and pastes it in above; this app only appends
        // ?client_reference_id=MT-<id> to it, never creates a Checkout Session.
        'terms_version'   => '',
        'signup_message'  => "Hi {first name}, thanks for your time today. I'm looking forward to getting you more work in {town}.\n\nHere's your link to get started: {link}\n\nIt's \$99 today, which isn't refundable. After that you pay nothing until your new pages bring you 5 counted calls. Then it's \${price} a month, and you can cancel anytime.\n\nThe page will say Stripe. They handle my card payments. It only takes a couple of minutes.\n\nAny questions, just call or text me. Scott, 214-663-3693",
        'thankyou_message' => "Got it, {first name}. Thank you, and welcome to MoreTowns! I'll call you {day} to go over your towns and services. It takes about 15 minutes, and we do the rest.",
    ];
}

/** Deep-merges the stored JSON over the defaults, same "new keys appear automatically" pattern load_data() uses for site.json. */
function sales_crm_settings_get(): array
{
    $db = sales_crm_db();
    $stmt = $db->prepare('SELECT value FROM sales_settings WHERE key = "parameters"');
    $stmt->execute();
    $stored = $stmt->fetchColumn();
    $defaults = sales_crm_settings_defaults();
    if ($stored === false) return $defaults;

    $decoded = json_decode((string) $stored, true);
    if (!is_array($decoded)) return $defaults;

    $merged = array_merge($defaults, $decoded);
    $merged['trades'] = array_replace_recursive($defaults['trades'], $decoded['trades'] ?? []);
    return $merged;
}

function sales_crm_settings_save(array $settings): bool
{
    $db = sales_crm_db();
    $stmt = $db->prepare('INSERT INTO sales_settings (key, value) VALUES ("parameters", ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    return $stmt->execute([json_encode($settings)]);
}

/** Accepts "10764", "MT-10764" or "mt-10764" — returns null if it isn't a parseable lead reference at all. */
function sales_crm_parse_reference(string $q): ?int
{
    $q = trim($q);
    if ($q === '') return null;
    if (preg_match('/^(?:MT-)?(\d+)$/i', $q, $m)) return (int) $m[1];
    return null;
}

/** This module's own tables, in the same sqlite file sales_prospecting.php already owns — not a new PDO connection. */
function sales_crm_db(): PDO
{
    static $ready = false;
    $db = sales_db();
    if ($ready) return $db;

    $db->exec('CREATE TABLE IF NOT EXISTS lead_activity (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        lead_id     INTEGER NOT NULL,
        type        TEXT NOT NULL,
        outcome     TEXT DEFAULT "",
        body        TEXT DEFAULT "",
        created_at  TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lead_activity_lead_id ON lead_activity(lead_id, created_at)');

    // Schema only in Phase 1 — Phase 2's build button is the first writer.
    $db->exec('CREATE TABLE IF NOT EXISTS lead_demos (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        lead_id         INTEGER NOT NULL,
        service         TEXT NOT NULL,
        city            TEXT NOT NULL,
        state           TEXT NOT NULL,
        token           TEXT UNIQUE NOT NULL,
        status          TEXT NOT NULL DEFAULT "queued",
        error           TEXT DEFAULT "",
        png_path        TEXT DEFAULT "",
        pdf_path        TEXT DEFAULT "",
        html_path       TEXT DEFAULT "",
        created_at      TEXT NOT NULL,
        expires_at      TEXT NOT NULL,
        open_count      INTEGER NOT NULL DEFAULT 0,
        last_opened_at  TEXT DEFAULT ""
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lead_demos_lead_id ON lead_demos(lead_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lead_demos_token ON lead_demos(token)');

    // 'clear' | 'exists' | 'unknown' — whether the prospect's own site already has a
    // page for this demo's town, checked once at build time (sales_crm_check_existing_
    // town_page() in includes/sales_crm_demo.php) so the letter's "your website
    // doesn't have a page for [Town]" claim is never printed on a guess.
    $demoCols = array_column($db->query('PRAGMA table_info(lead_demos)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('town_page_check', $demoCols, true)) {
        $db->exec('ALTER TABLE lead_demos ADD COLUMN town_page_check TEXT DEFAULT ""');
    }

    // Parameters tab (admin/sales_parameters.php) — see sales_crm_settings_get()/_save().
    $db->exec('CREATE TABLE IF NOT EXISTS sales_settings (
        key    TEXT PRIMARY KEY,
        value  TEXT NOT NULL
    )');

    $ready = true;
    return $db;
}

function sales_crm_list_activity(int $leadId): array
{
    $stmt = sales_crm_db()->prepare('SELECT * FROM lead_activity WHERE lead_id = ? ORDER BY created_at DESC, id DESC');
    $stmt->execute([$leadId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sales_crm_log_activity(int $leadId, string $type, string $outcome = '', string $body = ''): bool
{
    $stmt = sales_crm_db()->prepare(
        'INSERT INTO lead_activity (lead_id, type, outcome, body, created_at) VALUES (?, ?, ?, ?, ?)'
    );
    return $stmt->execute([$leadId, $type, $outcome, $body, gmdate('Y-m-d H:i:s')]);
}

/**
 * One-time copy of the pre-CRM Notes column into lead_activity, run lazily
 * the first time a lead's detail page is opened (not a batch migration
 * script) — the spec only requires every lead's old note become its first
 * activity entry, not that this happen before anyone looks. Idempotent: does
 * nothing once that lead already has any activity row, so re-opening the
 * page a second time can't duplicate it. The original `notes` column is
 * never cleared — this only ever adds a row.
 */
function sales_crm_migrate_notes_once(int $leadId): void
{
    $stmt = sales_crm_db()->prepare('SELECT COUNT(*) FROM lead_activity WHERE lead_id = ?');
    $stmt->execute([$leadId]);
    if ((int) $stmt->fetchColumn() > 0) return;

    $lead = sales_get_prospect($leadId);
    if (!$lead || trim((string) ($lead['notes'] ?? '')) === '') return;

    sales_crm_log_activity($leadId, 'note', '', (string) $lead['notes']);
}

/**
 * The only place a status change is written. Enforces the spec's rule
 * (Mailed/Calling/Demo booked/Demo done/Won/Later need a next step + date)
 * and logs the change, so this is the single path both the old inline
 * dropdown on sales.php's table AND the new company page must call — never
 * sales_update_prospect(['status' => ...]) directly.
 */
/**
 * Phase 5's "Create client" / "link it instead" — same linear glob scan
 * admin/pluscities_clients_save.php's own domain-uniqueness check already
 * uses for this same directory; the client count here has never made that
 * worth indexing.
 */
function sales_crm_find_client_by_lead_id(int $leadId): ?string
{
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
        $c = json_decode((string) @file_get_contents($f), true);
        if ($c && (int) ($c['lead_id'] ?? 0) === $leadId) return (string) ($c['client_id'] ?? basename($f, '.json'));
    }
    return null;
}

function sales_crm_change_status(int $leadId, string $status, string $nextStep = '', string $nextStepDate = '', string $lostReason = ''): array
{
    $labels = sales_crm_status_labels();
    if (!isset($labels[$status])) return ['ok' => false, 'error' => 'Invalid status'];

    if (sales_crm_status_requires_next_step($status) && (trim($nextStep) === '' || trim($nextStepDate) === '')) {
        return ['ok' => false, 'error' => $labels[$status] . ' needs a next step and a date before it can be saved.'];
    }
    if (sales_crm_status_requires_lost_reason($status) && trim($lostReason) === '') {
        return ['ok' => false, 'error' => $labels[$status] . ' needs a reason before it can be saved.'];
    }

    $fields = ['status' => $status];
    if (trim($nextStep) !== '') $fields['next_step'] = $nextStep;
    if (trim($nextStepDate) !== '') $fields['next_step_date'] = $nextStepDate;
    if (trim($lostReason) !== '') $fields['lost_reason'] = $lostReason;
    if ($status === 'mailed') $fields['mailed_at'] = gmdate('Y-m-d H:i:s');

    if (!sales_update_prospect($leadId, $fields)) return ['ok' => false, 'error' => 'Save failed'];

    sales_crm_log_activity($leadId, 'status', $status, 'Status changed to ' . $labels[$status] . (trim($lostReason) !== '' ? ': ' . $lostReason : ''));

    // A lead reaching Won always becomes a Customer — whether that happened
    // because the Stripe webhook already called sales_customer_ensure_exists()
    // with real payment data, or because Scott set the dropdown to Won by
    // hand (no payment data yet). Either order works: this call is a no-op
    // if a customer row already exists (see its own docblock).
    if ($status === 'won') {
        require_once __DIR__ . '/sales_customers.php';
        sales_customer_ensure_exists($leadId);
    }

    return ['ok' => true, 'error' => null];
}
