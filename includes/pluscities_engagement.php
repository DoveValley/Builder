<?php
/**
 * includes/pluscities_engagement.php — click tracking for the phone/contact
 * CTAs PlusCities itself renders (not general pageview/session analytics —
 * specifically "did one of our pages produce a phone click or a contact
 * click, and on which page"). One generic `clicks` table (admin/infra/lib/
 * pluscities_db.php), not one per event type, so a third tracked element
 * later is just a new event_type value, not a schema change.
 *
 * Three pieces read/write this: admin/pluscities_track.php (the public
 * beacon endpoint the plugin's JS posts to), admin/pluscities_engagement.php
 * (the per-client Setup + Reporting tab), and admin/pluscities_sync.php
 * (computes the per-page track_token every page's manifest payload carries).
 */

/**
 * The Reporting card's actual content — clicks table + the last 30 days of
 * calls (with recordings) — pulled out of admin/pluscities_engagement.php so
 * the client-facing admin/client_portal_reporting.php can show a client their
 * OWN results through the exact same code, not a second copy that could
 * drift. Read-only by design: no Setup/DNI-configuration controls here,
 * since a client should only ever see their results, not manage tracking-
 * number setup. Assumes includes/calltrackingmetrics.php is already loaded
 * by the caller, same convention as every other cross-file call in this app.
 */
function pluscities_render_reporting_card(array $client, string $clientId): void
{
    $niche = $client['niche_id'] ? pluscities_niche_resolved($client['niche_id']) : null;
    ?>
    <div class="pc-card">
        <h3 style="margin-top:0;">Reporting</h3>

        <h4 style="margin:0 0 8px;">Clicks</h4>
        <?php if (empty($client['engagement_enabled'])): ?>
            <p style="color:var(--pc-muted,#52607a);">Click tracking isn't set up yet — nothing to show here.</p>
        <?php else:
            $counts = pluscities_click_counts($clientId);
        ?>
            <?php if (!$counts): ?>
                <p style="color:var(--pc-muted,#52607a);">No clicks recorded yet.</p>
            <?php else: ?>
                <table class="pc-engage-table">
                    <tr><th>Page</th><th>Phone clicks</th><th>Contact Us clicks</th></tr>
                    <?php foreach ($counts as $pageId => $row):
                        $label = trim(
                            pluscities_service_label($niche, $row['service_key'] ?? null) . ' — ' .
                            ($row['city_id'] ? pluscities_city_label($row['city_id']) : ''),
                            ' —'
                        );
                    ?>
                        <tr>
                            <td><?= h($label !== '' ? $label : $pageId) ?></td>
                            <td><?= (int) $row['phone_click'] ?></td>
                            <td><?= (int) $row['contact_click'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        <?php endif; ?>

        <h4 style="margin:22px 0 8px;">Calls (last 30 days)</h4>
        <?php
            $ctmAccountId = trim((string) ($client['ctm_account_id'] ?? ''));
            $bareNumbers  = array_values(array_filter(array_map(
                fn($n) => preg_replace('/[^0-9]/', '', $n['number'] ?? ''),
                $client['dni_numbers'] ?? []
            )));
            $bareNumbers = array_map(fn($n) => (strlen($n) === 11 && $n[0] === '1') ? substr($n, 1) : $n, $bareNumbers);
        ?>
        <?php if ($ctmAccountId === '' || !$bareNumbers): ?>
            <p style="color:var(--pc-muted,#52607a);">No tracking numbers set up yet — nothing to show here.</p>
        <?php else:
            $callsResult = ctm_calls_for_numbers($ctmAccountId, $bareNumbers, date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));
        ?>
            <?php if (!$callsResult['ok']): ?>
                <p style="color:#b91c1c;">Couldn't load call data right now.</p>
            <?php elseif (!$callsResult['calls']): ?>
                <p style="color:var(--pc-muted,#52607a);">No calls to these numbers in the last 30 days.</p>
            <?php else: ?>
                <table class="pc-engage-table">
                    <tr><th>When</th><th>Duration</th><th>Number</th><th>Caller</th><th>Status</th><th>Recording</th></tr>
                    <?php foreach ($callsResult['calls'] as $call): ?>
                        <tr>
                            <td><?= h($call['called_at']) ?></td>
                            <td><?= (int) $call['duration'] ?>s</td>
                            <td><?= h($call['tracking_number_format']) ?></td>
                            <td><?= h($call['caller_number_format']) ?></td>
                            <td><?= h($call['status']) ?></td>
                            <td><?php if ($call['audio_url']): ?><a href="<?= h($call['audio_url']) ?>" target="_blank">Play</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * HMAC token a page's tracking beacon must present to log a click for that
 * exact page_id — scoped to ONE page, never the client's real API key. The
 * token necessarily ships in public page source (it has to run in the
 * visitor's browser), so keeping it narrow matters: a leaked token only lets
 * someone spam that one page's click counter, never read client data, sync
 * pages, or touch CTM — unlike the real bearer key admin/pluscities_sync.php
 * already uses for everything else.
 */
function pluscities_track_token(string $pageId, string $clientSecret): string
{
    return hash_hmac('sha256', $pageId, $clientSecret);
}

/** Appends one click event. Called only after admin/pluscities_track.php has
 *  already verified the token, so no further trust decision happens here.
 *  $numberShown is only meaningful for phone_click (which number the
 *  visitor's browser actually had on screen — the static default, or a DNI
 *  swap) — blank for contact_click, which has no number concept at all. */
function pluscities_log_click(string $clientId, string $pageId, string $eventType, string $numberShown = ''): void
{
    $db = pluscities_db();
    $st = $db->prepare('INSERT INTO clicks (client_id, page_id, event_type, number_shown, created_at) VALUES (?, ?, ?, ?, ?)');
    $st->execute([$clientId, $pageId, $eventType, $numberShown, gmdate('c')]);
}

/**
 * Per-page click counts for one client's Engagement reporting card. Joined
 * to `pages` for city_id/service_key so the caller can build a real label
 * ("Septic Tank Pumping — Aurora, OH") without a second query per row.
 * Returns page_id => ['city_id' => ..., 'service_key' => ..., 'phone_click' => int, 'contact_click' => int].
 */
function pluscities_click_counts(string $clientId): array
{
    $db = pluscities_db();
    $st = $db->prepare(
        'SELECT c.page_id, p.city_id, p.service_key, c.event_type, COUNT(*) AS n
         FROM clicks c LEFT JOIN pages p ON p.page_id = c.page_id
         WHERE c.client_id = ? GROUP BY c.page_id, c.event_type'
    );
    $st->execute([$clientId]);
    $byPage = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pid = $r['page_id'];
        if (!isset($byPage[$pid])) {
            $byPage[$pid] = ['city_id' => $r['city_id'], 'service_key' => $r['service_key'], 'phone_click' => 0, 'contact_click' => 0];
        }
        $byPage[$pid][$r['event_type']] = (int) $r['n'];
    }
    return $byPage;
}

/** Most recent click for this client, across any page — the Setup card's
 *  real end-to-end test: "go click a real button, then check here." */
function pluscities_last_click(string $clientId): ?array
{
    $db = pluscities_db();
    // ORDER BY id, not created_at — gmdate('c') is only second-resolution,
    // so two clicks landing in the same second would otherwise tie and the
    // real most-recent one wouldn't be guaranteed to win.
    $st = $db->prepare('SELECT page_id, event_type, number_shown, created_at FROM clicks WHERE client_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$clientId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** The number a given page SHOULD show right now, per the city->number
 *  mapping — same resolution admin/pluscities_sync.php does at render time,
 *  reused here so the Setup card's "does the last click match" check reads
 *  the identical rule rather than a second copy that could drift. Null
 *  means "no mapping for this page's city" (static default is correct). */
function pluscities_dni_resolve(array $client, string $cityId): ?string
{
    foreach (($client['dni_numbers'] ?? []) as $n) {
        if (in_array($cityId, $n['city_ids'] ?? [], true)) return $n['number'];
    }
    return null;
}
