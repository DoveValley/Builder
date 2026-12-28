<?php
/**
 * admin/infra/lib/pluscities_db.php — self-contained SQLite store for the
 * PlusCities content-engine rewrite (docs/PLUSCITIES_FEATURE_SPEC.md).
 *
 * Deliberately its OWN file, never admin/infra/state/fleet.db — per
 * docs/lpc-vs-site-factory-boundary.md §2, LPC/PlusCities sharing the fleet's
 * own database was flagged as the one real cross-business coupling worth
 * fixing. This file starts clean instead of repeating that mistake.
 *
 * Holds the higher-volume, queried-by-key, frequently-written relational
 * entities from spec Section 1 (fact_cards, datasets, pages, blocks,
 * revisions, events). Agencies/clients/users and the niche library stay as
 * JSON-per-entity files (see includes/pluscities_niche_library.php) — low
 * volume, human-authored, no real query pattern beyond "load by id".
 *
 * Same shape as admin/infra/lib/state.php::infra_state_db() on purpose: lazy
 * static PDO, WAL mode, a busy timeout so a concurrent write never throws
 * "database is locked" under normal load.
 */

function pluscities_db(): PDO
{
    static $db = null;
    if ($db instanceof PDO) return $db;

    $dir = dirname(PLUSCITIES_DB_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);

    $db = new PDO('sqlite:' . PLUSCITIES_DB_FILE);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA journal_mode=WAL');
    // 2026-12-01: bumped from 5000 — confirmed live that a research job and a
    // bulk page-build job running concurrently against the same client can
    // collide for longer than 5s under sustained write contention (verified
    // directly: busy_timeout genuinely works, a second writer waits exactly
    // the configured window before giving up — the window itself was just
    // too short). 15s is a generous margin without masking a truly stuck
    // process for long before the job's own progress reporting would show it.
    $db->exec('PRAGMA busy_timeout=15000');

    $db->exec('CREATE TABLE IF NOT EXISTS fact_cards (
        id          TEXT PRIMARY KEY,
        scope       TEXT NOT NULL,   -- city | service | niche
        scope_key   TEXT NOT NULL,
        topic       TEXT NOT NULL,
        claim       TEXT DEFAULT "",
        value_json  TEXT DEFAULT "",
        source_url  TEXT DEFAULT "",
        source_title TEXT DEFAULT "",
        quote       TEXT DEFAULT "",
        checked_at  TEXT DEFAULT "",
        expires_at  TEXT DEFAULT "",
        status      TEXT DEFAULT "active"   -- active | stale | rejected
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_fact_cards_lookup
        ON fact_cards(scope, scope_key, topic, status)');

    // One row per (city, provider) — flat cached dataset values, no citation:
    // the provider itself is the source. See spec Section 3.
    $db->exec('CREATE TABLE IF NOT EXISTS datasets (
        city_id     TEXT NOT NULL,
        provider    TEXT NOT NULL,
        fetched_at  TEXT DEFAULT "",
        values_json TEXT DEFAULT "",
        PRIMARY KEY (city_id, provider)
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS pages (
        page_id         TEXT PRIMARY KEY,
        client_id       TEXT NOT NULL,
        city_id         TEXT NOT NULL,
        service_key     TEXT NOT NULL,
        slug            TEXT DEFAULT "",
        status          TEXT DEFAULT "draft",   -- draft | approved | live | unpublished — highest stage ever reached
        approval_stage  TEXT DEFAULT "none",    -- none | pending_platform_review | pending_agency_review | approved | rejected
        live_revision_id INTEGER DEFAULT NULL,
        draft_hash      TEXT DEFAULT "",
        validation_json TEXT DEFAULT "",
        index_status    TEXT DEFAULT ""
    )');

    // Additive migration, same convention as blocks.client_grounded below —
    // per-page SEO title/meta description overrides, added 2026-11-26
    // (panel-coverage walkthrough Session 4). Blank means "use the
    // auto-generated template" (admin/pluscities_sync.php) — these were
    // 100% hardcoded with zero per-page override before this, so every
    // client's every page shared the exact same templated meta description
    // sentence shape.
    $pagesCols = $db->query('PRAGMA table_info(pages)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('seo_title', $pagesCols, true)) {
        $db->exec('ALTER TABLE pages ADD COLUMN seo_title TEXT DEFAULT ""');
    }
    if (!in_array('seo_description', $pagesCols, true)) {
        $db->exec('ALTER TABLE pages ADD COLUMN seo_description TEXT DEFAULT ""');
    }
    // built_rev — added 2026-12-22 (client health dashboard): stamped with
    // the niche's niche_rev (includes/pluscities_niche_library.php) at
    // creation time, and whenever a bulk "catch this page up" pass touches
    // it. A page whose built_rev is behind its niche's CURRENT niche_rev is
    // "stale" — the niche's blueprint changed (a block was added, research
    // landed, a table was authored) since this page was last brought
    // current. Same comparison idea as client.site_rev/the delivery
    // plugin's since_rev, one level down.
    if (!in_array('built_rev', $pagesCols, true)) {
        $db->exec('ALTER TABLE pages ADD COLUMN built_rev INTEGER DEFAULT 0');
    }
    // approved_at — added 2026-12-23 so the Approved dot can show a short
    // date/time, not just a bare dot. Set once, in pluscities_approve_page(),
    // same moment approval_stage itself changes.
    if (!in_array('approved_at', $pagesCols, true)) {
        $db->exec('ALTER TABLE pages ADD COLUMN approved_at TEXT DEFAULT ""');
    }

    $db->exec('CREATE TABLE IF NOT EXISTS blocks (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        page_id        TEXT NOT NULL,
        block_type     TEXT NOT NULL,
        position       INTEGER DEFAULT 0,
        pool           TEXT DEFAULT "",          -- spine | city | service
        classification TEXT DEFAULT "",          -- editable | automatic | client-supplied
        content_json   TEXT DEFAULT "",
        fact_ids       TEXT DEFAULT "[]",        -- JSON array
        dataset_refs   TEXT DEFAULT "[]",        -- JSON array
        locked         INTEGER DEFAULT 0,
        origin         TEXT DEFAULT "",          -- generated | edited | data
        client_grounded INTEGER DEFAULT 0        -- 1 if written using client-profile facts (spec Section 4) —
                                                  -- distinguishes "legitimately has zero fact_ids" (Hero/Overview)
                                                  -- from "actually ungrounded" for the Unsupported Claim check
    )');
    // Additive migration — same convention as admin/infra/lib/state.php's
    // infra_state_db(): a column added after a table already exists gets
    // backfilled onto it rather than requiring a destructive recreate.
    $blocksCols = $db->query('PRAGMA table_info(blocks)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('client_grounded', $blocksCols, true)) {
        $db->exec('ALTER TABLE blocks ADD COLUMN client_grounded INTEGER DEFAULT 0');
    }
    // A hash of whatever real data (research facts, client profile facts,
    // city/service identity) actually fed this block's last real generation
    // — pluscities_regenerate_block() skips the real AI call when none of
    // that has changed since, so a fleet-wide sweep doesn't re-pay for every
    // block regardless of whether anything's actually different. Added
    // 2026-12-23 after comparing against Site Factory's own input-hash
    // cache (includes/multisite/ai_cache.php), which PlusCities had no
    // equivalent of.
    if (!in_array('input_hash', $blocksCols, true)) {
        $db->exec('ALTER TABLE blocks ADD COLUMN input_hash TEXT DEFAULT ""');
    }
    // generated_at — added 2026-12-23 alongside the same dot/date-code ask:
    // when a block's content was last actually written (not touched on a
    // skipped no-op regenerate), so the Up to Date dot can show a short
    // date/time instead of just a bare dot.
    if (!in_array('generated_at', $blocksCols, true)) {
        $db->exec('ALTER TABLE blocks ADD COLUMN generated_at TEXT DEFAULT ""');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_blocks_page ON blocks(page_id)');

    // Immutable — a revision row is never UPDATEd once written, only inserted.
    $db->exec('CREATE TABLE IF NOT EXISTS revisions (
        page_id       TEXT NOT NULL,
        number        INTEGER NOT NULL,
        snapshot_json TEXT DEFAULT "",
        hash          TEXT DEFAULT "",
        author        TEXT DEFAULT "",
        created_at    TEXT DEFAULT "",
        PRIMARY KEY (page_id, number)
    )');

    // The audit log — every override, publish, rollback. See spec Section 7/8.
    $db->exec('CREATE TABLE IF NOT EXISTS events (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        actor     TEXT DEFAULT "",
        action    TEXT DEFAULT "",
        target    TEXT DEFAULT "",
        detail    TEXT DEFAULT "",
        timestamp TEXT DEFAULT ""
    )');

    // One override mechanism (spec Section 7/9, design rule #9) — keyed to the
    // exact draft_hash it was granted against, so any further edit silently
    // stops it applying rather than needing to be explicitly revoked. Agency
    // Admin only, reason required, enforced at the call site
    // (pluscities_override_validator_check()), not here.
    $db->exec('CREATE TABLE IF NOT EXISTS overrides (
        page_id    TEXT NOT NULL,
        check_name TEXT NOT NULL,
        draft_hash TEXT NOT NULL,
        reason     TEXT DEFAULT "",
        actor      TEXT DEFAULT "",
        created_at TEXT DEFAULT "",
        PRIMARY KEY (page_id, check_name, draft_hash)
    )');

    // End-visitor click tracking (Engagement tab, 2026-12-23) — one generic
    // table, not one per event type, so a third tracked element later is
    // just a new event_type value rather than a schema change. Separate from
    // `events` above on purpose: that's the admin-action audit log (actor/
    // action/target), this is anonymous visitor click data with no actor.
    $db->exec('CREATE TABLE IF NOT EXISTS clicks (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id  TEXT NOT NULL,
        page_id    TEXT NOT NULL,
        event_type TEXT NOT NULL,
        created_at TEXT DEFAULT ""
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_clicks_client ON clicks(client_id)');
    // number_shown — added same day for Dynamic Number Insertion's own
    // verification check: which phone number was actually on screen at the
    // moment of a phone_click, so the Setup card can confirm a real swap
    // happened ("last click used X — matches this page's assignment") the
    // same way click tracking's own test already proves the beacon path
    // works, instead of needing a second, separate test mechanism.
    $clicksCols = $db->query('PRAGMA table_info(clicks)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('number_shown', $clicksCols, true)) {
        $db->exec('ALTER TABLE clicks ADD COLUMN number_shown TEXT DEFAULT ""');
    }

    // Real per-call AI spend, not an estimate — added 2026-12-29 after
    // reconstructing a cost estimate by hand for a 68-page regenerate run
    // (no usage data existed anywhere to just read). Same shape as
    // sales_prospecting.php's sales_cost_log: one row per metered call, so
    // "cost of this run" and "lifetime cost of this client" are both real
    // SUM()s over this table. cost_usd is computed at log time from
    // ANTHROPIC_FAST's own published rate, not recomputed on every read.
    $db->exec('CREATE TABLE IF NOT EXISTS ai_usage (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id     TEXT NOT NULL,
        action        TEXT NOT NULL,
        model         TEXT NOT NULL,
        input_tokens  INTEGER NOT NULL,
        output_tokens INTEGER NOT NULL,
        cost_usd      REAL NOT NULL,
        created_at    TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ai_usage_client ON ai_usage(client_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ai_usage_created_at ON ai_usage(created_at)');

    return $db;
}

/** Appends one row to the audit log. Every override/publish/rollback calls this. */
function pluscities_log_event(string $actor, string $action, string $target, string $detail = ''): void
{
    pluscities_db()
        ->prepare('INSERT INTO events (actor, action, target, detail, timestamp) VALUES (?, ?, ?, ?, ?)')
        ->execute([$actor, $action, $target, $detail, gmdate('c')]);
}
