<?php
/**
 * admin/pluscities_niches_save.php — save handler for admin/pluscities_niches.php.
 * Same CSRF/role gate as admin/niche_profiles_save.php.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/infra/lib/keywords.php'; // infra_kw_fetch()/infra_kw_score() — validate_keyword action
require_once __DIR__ . '/../includes/openai_images.php'; // openai_images_generate() — generate_service_photo action

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: clients.php?msg=error:The+niche+library+is+managed+by+the+platform+only');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: pluscities_niches.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: pluscities_niches.php?msg=error:Invalid+request+token');
    exit;
}

$action = $_POST['action'] ?? '';

if ($action === 'save_preset') {
    $presetId = trim($_POST['existing_preset_id'] ?? '') ?: trim($_POST['preset_id'] ?? '');
    if (!pluscities_valid_id($presetId)) {
        header('Location: pluscities_niches.php?msg=error:Invalid+preset+ID'); exit;
    }
    $toggles = [];
    foreach (pluscities_split_csv_field((string) ($_POST['validator_rule_toggles'] ?? '')) as $key) {
        $toggles[$key] = true;
    }
    pluscities_preset_save($presetId, [
        'label'                  => trim($_POST['label'] ?? ''),
        'banned_phrases'         => pluscities_split_csv_field((string) ($_POST['banned_phrases'] ?? '')),
        'validator_rule_toggles' => $toggles,
    ]);
    header('Location: pluscities_niches.php?msg=success:Preset+saved'); exit;
}

if ($action === 'save_family') {
    $familyId = trim($_POST['existing_family_id'] ?? '') ?: trim($_POST['family_id'] ?? '');
    if (!in_array($familyId, PLUSCITIES_FAMILY_IDS, true)) {
        header('Location: pluscities_niches.php?msg=error:Invalid+family+ID'); exit;
    }

    // Block pool fields (default/always/happy-path, city+service) are no
    // longer posted by this form (docs/pluscities-block-library-redesign.md
    // step 5, 2026-12-05) — Block Library (pluscities_blocks_save.php) is
    // the only writer of these now. Carried through unchanged from the
    // existing stored record so a plain label/preset edit here can never
    // blank out a family's block pool — pluscities_family_save() does a
    // full-record overwrite, not a merge, so leaving these out of $data
    // entirely would silently reset them to pluscities_family_defaults()'s
    // empty-array defaults.
    $existingFamily = pluscities_family_load($familyId) ?: pluscities_family_defaults();

    pluscities_family_save($familyId, [
        'label'                  => trim($_POST['label'] ?? ''),
        'schema_type_family'     => trim($_POST['schema_type_family'] ?? ''),
        'compliance_preset'      => trim($_POST['compliance_preset'] ?? ''),
        'default_radius_minutes' => max(1, (int) ($_POST['default_radius_minutes'] ?? 25)),
        'default_city_blocks'    => $existingFamily['default_city_blocks'] ?? [],
        'default_service_blocks' => $existingFamily['default_service_blocks'] ?? [],
        'approved_sources'       => pluscities_split_csv_field((string) ($_POST['approved_sources'] ?? '')),
        'research_topics'        => pluscities_split_csv_field((string) ($_POST['research_topics'] ?? '')),
        'always_city_blocks'        => $existingFamily['always_city_blocks'] ?? [],
        'always_service_blocks'     => $existingFamily['always_service_blocks'] ?? [],
        'happy_path_city_blocks'    => $existingFamily['happy_path_city_blocks'] ?? [],
        'happy_path_service_blocks' => $existingFamily['happy_path_service_blocks'] ?? [],
    ]);
    header('Location: pluscities_niches.php?msg=success:Family+saved&edit_family=' . urlencode($familyId)); exit;
}

if ($action === 'save_niche') {
    $nicheId = trim($_POST['existing_niche_id'] ?? '') ?: trim($_POST['niche_id'] ?? '');
    if (!pluscities_valid_id($nicheId)) {
        header('Location: pluscities_niches.php?msg=error:Invalid+niche+ID'); exit;
    }
    $existing = pluscities_niche_load($nicheId);

    // Services: "slug|label|primary_keyword" per line. Every OTHER per-service
    // field (primary_keyword_data, secondary_keywords, photo/photos written by
    // upload_service_photo/generate_service_photo, blocks_off/
    // service_blocks_off written by pluscities_service_blocks_save.php, and
    // anything added later) is carried forward from the existing record by
    // merging onto it rather than cherry-picking fields — editing the niche's
    // other fields here must never silently wipe per-service data this form
    // doesn't even expose. (A prior version of this code only preserved
    // primary_keyword_data/secondary_keywords explicitly, which silently
    // wiped every service's photo and Block Library overrides on every save.)
    $existingBySlug = [];
    foreach (($existing['services'] ?? []) as $svc) $existingBySlug[$svc['slug']] = $svc;
    $services = [];
    foreach (explode("\n", (string) ($_POST['services_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 3));
        $slug  = $parts[0] ?? '';
        if ($slug === '') continue;
        $services[] = array_merge($existingBySlug[$slug] ?? [], [
            'slug'            => $slug,
            'label'           => $parts[1] ?? $slug,
            'primary_keyword' => $parts[2] ?? '',
        ]);
    }

    // Per-service "drivers" (block/visual override + content-angle hints)
    // removed 2026-12-05 — see docs/pluscities-block-library-redesign.md
    // step 4. Actively cleared (not just stopped-writing) on every save, so
    // a niche's stale driver data gets cleaned up the next time someone
    // edits it here, rather than lingering as unread, confusing leftovers.
    $mainServiceSlug = trim((string) ($_POST['main_service_slug'] ?? ''));
    foreach ($services as &$svc) {
        $svc['main'] = $svc['slug'] === $mainServiceSlug;
        unset($svc['drivers'], $svc['dual_visual'], $svc['chosen_visual_drivers']);
    }
    unset($svc);

    // Service-removal safety check (docs/pluscities-block-library-redesign.md
    // step 7) — a slug present in the niche's existing services but dropped
    // from this save's posted list. Computed here, before pluscities_niche_
    // save() overwrites the stored list, since $existingBySlug is the only
    // place the "before" state still exists.
    $removedServiceSlugs = array_values(array_diff(array_keys($existingBySlug), array_column($services, 'slug')));
    $removedServiceLabels = [];
    foreach ($removedServiceSlugs as $slug) {
        $removedServiceLabels[$slug] = $existingBySlug[$slug]['label'] ?? $slug;
    }

    $mainValidation = pluscities_niche_validate_main_service($services);
    if ($mainValidation['errors']) {
        header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:' . urlencode(implode('; ', $mainValidation['errors'])));
        exit;
    }

    // Custom research fields: "key|ask" per line.
    $customResearchFields = [];
    foreach (explode("\n", (string) ($_POST['custom_research_fields_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 2));
        if (($parts[0] ?? '') === '') continue;
        $customResearchFields[] = ['key' => $parts[0], 'ask' => $parts[1] ?? ''];
    }

    // Blog topics: "slug|title|focus_keyword|tag|related,slugs" per line — the
    // 5th segment is optional and comma-separated within itself.
    $blogTopics = [];
    foreach (explode("\n", (string) ($_POST['blog_topics_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 5));
        $slug  = $parts[0] ?? '';
        if ($slug === '') continue;
        $blogTopics[] = [
            'slug' => $slug, 'title' => $parts[1] ?? '', 'focus_keyword' => $parts[2] ?? '',
            'tag' => $parts[3] ?? '', 'related_topics' => pluscities_split_csv_field($parts[4] ?? ''),
        ];
    }

    // Safety toolkit: "id|heading|text|btn_text|link" per line. icon is
    // deliberately not a form field (it's trusted, UNESCAPED SVG at render
    // time — pluscities_writer.php's pluscities_render_safety_toolkit() —
    // so it stays script-only rather than becoming a raw-HTML admin input)
    // and is carried forward from the existing record by matching id, same
    // "don't silently wipe what this form doesn't expose" rule every other
    // field on this screen already follows.
    $existingSafetyById = [];
    foreach (($existing['safety_toolkit_items'] ?? []) as $sti) {
        if (($sti['id'] ?? '') !== '') $existingSafetyById[$sti['id']] = $sti;
    }
    $safetyToolkitItems = [];
    foreach (explode("\n", (string) ($_POST['safety_toolkit_items_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 5));
        $id = $parts[0] ?? '';
        if ($id === '') continue;
        $safetyToolkitItems[] = [
            'id' => $id,
            'icon' => $existingSafetyById[$id]['icon'] ?? '',
            'heading' => $parts[1] ?? '',
            'text' => $parts[2] ?? '',
            'btn_text' => $parts[3] ?? '',
            'link' => sanitize_url($parts[4] ?? ''),
        ];
    }

    // Reference table: first non-blank line is the column headers, every line
    // after it is one row, both pipe-separated. An empty textarea means "no
    // table for this niche" (null), same as before any table was ever authored.
    $nicheTableLines = array_values(array_filter(
        array_map('rtrim', explode("\n", (string) ($_POST['niche_table_lines'] ?? ''))),
        fn($l) => trim($l) !== ''
    ));
    $nicheTable = null;
    if ($nicheTableLines) {
        $columns = array_map('trim', explode('|', array_shift($nicheTableLines)));
        $rows = array_map(fn($line) => array_map('trim', explode('|', $line)), $nicheTableLines);
        $nicheTable = ['title' => trim($_POST['niche_table_title'] ?? ''), 'columns' => $columns, 'rows' => $rows, 'source_topic' => null];
    }

    // Authority guidance: "topic_key|query|claim_hint" per line -> the
    // catalog; a plain select for the default; one select per service
    // (posted as service_topic[slug]=topic_key, '' means "use Default").
    // Real catalog keys only, not trusted blindly from the per-service
    // selects — a stale option value from a half-submitted form could
    // otherwise point a service at a topic that no longer exists.
    $authorityTopicCatalog = [];
    foreach (explode("\n", (string) ($_POST['authority_topics_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 3));
        $key = $parts[0] ?? '';
        if ($key === '') continue;
        $authorityTopicCatalog[$key] = ['query' => $parts[1] ?? '', 'claim_hint' => $parts[2] ?? ''];
    }
    $defaultAuthorityTopic = trim((string) ($_POST['default_authority_topic'] ?? ''));
    if (!isset($authorityTopicCatalog[$defaultAuthorityTopic])) $defaultAuthorityTopic = '';
    $serviceTopics = [];
    foreach ((array) ($_POST['service_topic'] ?? []) as $slug => $topic) {
        $topic = trim((string) $topic);
        if ($topic !== '' && isset($authorityTopicCatalog[$topic])) $serviceTopics[$slug] = $topic;
    }

    // Niche Research Topics: same "topic_key|query|claim_hint" shape as
    // Authority Guidance above, for citation-style block types (cost_factors,
    // maintenance, climate_data) outside the universal 6-topic city catalog.
    $nicheResearchTopicCatalog = [];
    foreach (explode("\n", (string) ($_POST['niche_research_topics_lines'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 3));
        $key = $parts[0] ?? '';
        if ($key === '') continue;
        $nicheResearchTopicCatalog[$key] = ['query' => $parts[1] ?? '', 'claim_hint' => $parts[2] ?? ''];
    }

    pluscities_niche_save($nicheId, [
        'family_id'         => trim($_POST['family_id'] ?? ''),
        'label'              => trim($_POST['label'] ?? ''),
        'schema_subtype'     => trim($_POST['schema_subtype'] ?? ''),
        'service_noun'       => trim($_POST['service_noun'] ?? ''),
        'local_angle'        => trim($_POST['local_angle'] ?? ''),
        'seasonal_calendar'  => trim($_POST['seasonal_calendar'] ?? ''),
        // blocks_off/service_blocks_off removed from this form 2026-12-26 —
        // Block Library's Niche Overrides screen was already the real editor
        // for these (validates against the real pool, consistent with
        // happy_path_*_blocks above), and having two separate editors for the
        // same field meant whichever was saved more recently silently won.
        'blocks_off'         => $existing['blocks_off'] ?? [],
        'service_blocks_off' => $existing['service_blocks_off'] ?? [],
        'services'           => $services,
        'trust_bar_items'         => pluscities_split_csv_field((string) ($_POST['trust_bar_items'] ?? '')),
        'approved_sources_extra'  => pluscities_split_csv_field((string) ($_POST['approved_sources_extra'] ?? '')),
        'custom_research_fields'  => $customResearchFields,
        'blog_topics'             => $blogTopics,
        'niche_table'             => $nicheTable,
        'cited_expert_guidance_topic_catalog' => $authorityTopicCatalog,
        'cited_expert_guidance_default_topic' => $defaultAuthorityTopic,
        'cited_expert_guidance_topics'        => $serviceTopics,
        'niche_research_topic_catalog'        => $nicheResearchTopicCatalog,
        'safety_toolkit_items'    => $safetyToolkitItems,
        // Fields still not exposed in the form keep their existing value
        // rather than getting silently cleared on every save. (climate_chart_
        // service_captions added here 2026-12-26 — it has its own form on
        // Data Charts, same reasoning as every other field in this list; it
        // was missing entirely before, meaning Save Niche here silently wiped
        // it same as the services[] photo bug fixed earlier today.)
        'research_topics'            => $existing['research_topics'] ?? [],
        'radius_minutes_override'    => $existing['radius_minutes_override'] ?? null,
        'compliance_preset_override' => $existing['compliance_preset_override'] ?? null,
        'match_keywords'             => $existing['match_keywords'] ?? [],
        'image_slots'                => $existing['image_slots'] ?? [],
        'climate_chart_ids'          => $existing['climate_chart_ids'] ?? [],
        'climate_chart_service_captions' => $existing['climate_chart_service_captions'] ?? [],
        // happy_path_city_blocks/happy_path_service_blocks added here
        // 2026-12-26 — missing entirely before, meaning Save Niche here
        // silently reset a niche's own happy-path block selection back to
        // null (falling through to the family's generic default at
        // pluscities_niche_resolved() — includes/pluscities_niche_library.php
        // ~line 875) on every save. Block Library's Niche Overrides screen
        // is the real editor for this field; this form doesn't expose it at
        // all, same reasoning as the other preserved fields above.
        'happy_path_city_blocks'    => $existing['happy_path_city_blocks'] ?? null,
        'happy_path_service_blocks' => $existing['happy_path_service_blocks'] ?? null,
    ]);

    $removalImpact = pluscities_niche_service_removal_impact($nicheId, $removedServiceSlugs, $removedServiceLabels);
    if ($removalImpact) {
        $parts = array_map(function ($i) {
            return '"' . $i['label'] . '" (' . $i['page_count'] . ' live page' . ($i['page_count'] === 1 ? '' : 's')
                . ' across ' . $i['client_count'] . ' client' . ($i['client_count'] === 1 ? '' : 's') . ')';
        }, $removalImpact);
        $warning = 'Niche saved. Removed ' . implode(', ', $parts) . ' — not deleted, still live, just no longer tracked on this screen.';
        header('Location: pluscities_niches.php?msg=warning:' . urlencode($warning) . '&edit_niche=' . urlencode($nicheId)); exit;
    }
    header('Location: pluscities_niches.php?msg=success:Niche+saved&edit_niche=' . urlencode($nicheId)); exit;
}

if ($action === 'upload_niche_image') {
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $slotId  = trim((string) ($_POST['slot_id'] ?? ''));
    // slot_id becomes part of a filename below (save_uploaded_file() does not
    // sanitize its $prefix) — reject anything that isn't a plain slug BEFORE
    // it ever reaches a path, same rule pluscities_valid_id() already
    // enforces for niche/preset/family IDs.
    if (!pluscities_valid_id($slotId)) {
        header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:Invalid+slot'); exit;
    }
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { header('Location: pluscities_niches.php?msg=error:Niche+not+found'); exit; }

    // Check the slot actually exists before touching the filesystem at all —
    // a typo'd slot_id used to still write a file to disk that nothing would
    // ever reference.
    $slotExists = false;
    foreach ($niche['image_slots'] as $slot) { if ($slot['slot_id'] === $slotId) { $slotExists = true; break; } }
    if (!$slotExists) {
        header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:Slot+not+found'); exit;
    }

    if (empty($_FILES['image_file']['tmp_name']) || !is_uploaded_file($_FILES['image_file']['tmp_name'])) {
        header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:No+image+selected'); exit;
    }

    // Same helper admin/pluscities_photos_save.php's upload_photo action uses
    // for a client's own images — one level up, same mechanics (validate,
    // resize, convert to WebP), just a different destination directory and no
    // client record to touch.
    $saved = save_uploaded_file(
        $_FILES['image_file']['tmp_name'], $nicheId . '_' . $slotId, $_FILES['image_file']['name'],
        BASE_DIR . '/niche_default_images/' . $nicheId . '/', 'niche_default_images/' . $nicheId . '/'
    );
    if (!$saved) {
        header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:Could+not+save+that+image'); exit;
    }

    foreach ($niche['image_slots'] as &$slot) {
        if ($slot['slot_id'] === $slotId) { $slot['default_image_path'] = $saved; break; }
    }
    unset($slot);

    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'upload_niche_image', 'niche:' . $nicheId . ' / ' . $slotId, '');
    header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=success:Image+saved'); exit;
}

/**
 * Per-service photo (docs/pluscities-niche-to-page-architecture.md) — same
 * save_uploaded_file() mechanics as upload_niche_image above, writing into
 * services[].photo instead of image_slots[]. Returns JSON, not a redirect —
 * the one real difference from every other action in this file — so the
 * drag-and-drop zone (admin/pluscities_niches.php) can swap in the new
 * thumbnail immediately without a page reload. Scoped down from Pic Drop's
 * full drop-zone system on purpose: no real/AI pairing, no propagation, no
 * media library — a service's photo is fully self-contained, nothing to
 * keep in sync.
 */
if ($action === 'upload_service_photo') {
    header('Content-Type: application/json');
    $nicheId   = trim((string) ($_POST['niche_id'] ?? ''));
    $svcSlug   = trim((string) ($_POST['service_slug'] ?? ''));
    // block_type generalized 2026-12-22 alongside the how_it_works diagram
    // slot — includes/pluscities_images.php's resolution already supported
    // any block_type, this handler was the one place still hardcoded to
    // 'hero'. Validated against a plain slug pattern (not checked against
    // the real block catalog) since this is a trusted super_admin-only
    // screen and the slot id only ever becomes part of a filename/array key,
    // never executed — same trust level every other admin-only input here.
    $blockType = (string) ($_POST['block_type'] ?? 'hero');
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $blockType)) $blockType = 'hero';
    // service_slug becomes part of a filename below — same rule as block_type
    // above, enforced here too (this one wasn't, until this slug reached
    // save_uploaded_file()'s unsanitized $prefix unchecked).
    if (!pluscities_valid_id($svcSlug)) {
        echo json_encode(['ok' => false, 'msg' => 'Invalid service.']); exit;
    }
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { echo json_encode(['ok' => false, 'msg' => 'Niche not found.']); exit; }
    if (empty($_FILES['image_file']['tmp_name']) || !is_uploaded_file($_FILES['image_file']['tmp_name'])) {
        echo json_encode(['ok' => false, 'msg' => 'No image selected.']); exit;
    }

    $saved = save_uploaded_file(
        $_FILES['image_file']['tmp_name'], $nicheId . '_svc_' . $blockType . '_' . $svcSlug, $_FILES['image_file']['name'],
        BASE_DIR . '/niche_default_images/' . $nicheId . '/', 'niche_default_images/' . $nicheId . '/'
    );
    if (!$saved) {
        echo json_encode(['ok' => false, 'msg' => 'Could not save that image.']); exit;
    }
    // save_uploaded_file() is the general-purpose upload helper shared across
    // the whole platform (client photos, logos, etc.) — not touching its own
    // behavior, just adding the same responsive-mobile-variant step here that
    // pluscities_ensure_service_photo() does for the AI-generate path, so a
    // manually-uploaded service photo gets the same real smaller mobile file
    // (not just the desktop image scaled down by CSS) instead of silently
    // missing it.
    pluscities_write_mobile_photo_variant(BASE_DIR . '/' . ltrim($saved, '/'));

    $found = false;
    foreach ($niche['services'] as &$svc) {
        if ($svc['slug'] === $svcSlug) { $svc['photos'][$blockType]['default_image_path'] = $saved; $found = true; break; }
    }
    unset($svc);
    if (!$found) {
        echo json_encode(['ok' => false, 'msg' => 'Service not found.']); exit;
    }

    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'upload_service_photo', 'niche:' . $nicheId . ' / ' . $blockType . ' / ' . $svcSlug, '');
    echo json_encode(['ok' => true, 'path' => '/' . ltrim($saved, '/'), 'msg' => '']); exit;
}

/**
 * AI-generate a service's photo/diagram in place of the manual-upload-only
 * flow above — same destination shape (services[].photos[blockType].
 * default_image_path), same niche_default_images/{niche_id}/ directory, same
 * JSON response contract (so the front-end swap is identical either way).
 * No free-text prompt field on purpose: the prompt is built from the
 * service's own label + the niche's service_noun, with the same explicit
 * no-logo/no-brand-name/no-text/no-people constraint every other AI image in
 * this engine uses (docs/pluscities-building-a-niche-blueprint.md step 3 —
 * an unqualified prompt once reproduced a real competitor's logo/livery).
 */
if ($action === 'generate_service_photo') {
    header('Content-Type: application/json');
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $svcSlug = trim((string) ($_POST['service_slug'] ?? ''));
    $blockType = (string) ($_POST['block_type'] ?? 'hero');
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $blockType)) $blockType = 'hero';
    // service_slug becomes part of a filename below — reject anything that
    // isn't a plain slug before it reaches file_put_contents().
    if (!pluscities_valid_id($svcSlug)) {
        echo json_encode(['ok' => false, 'msg' => 'Invalid service.']); exit;
    }

    $niche = pluscities_niche_load($nicheId);
    if (!$niche) { echo json_encode(['ok' => false, 'msg' => 'Niche not found.']); exit; }

    $svc = null;
    foreach ($niche['services'] as $s) { if ($s['slug'] === $svcSlug) { $svc = $s; break; } }
    if (!$svc) { echo json_encode(['ok' => false, 'msg' => 'Service not found.']); exit; }

    $ready = openai_images_ready();
    if (!$ready['ok']) { echo json_encode(['ok' => false, 'msg' => $ready['error']]); exit; }

    $noBrand = 'No logos, no brand names, no text or signage of any kind, no visible uniform branding. No people in the frame.';
    $serviceNoun = trim((string) ($niche['service_noun'] ?? '')) ?: 'service';
    if ($blockType === 'how_it_works') {
        $prompt = "A simple, clean explanatory diagram or illustration showing how {$svc['label']} works, "
            . "in a professional style appropriate to a {$serviceNoun} business. $noBrand";
    } else {
        $prompt = "A realistic, softly lit photo representing {$svc['label']} for a {$serviceNoun} business, "
            . "in a clean, professional setting appropriate to the industry. $noBrand";
    }

    // pluscities_ensure_service_photo() (includes/pluscities_images.php) is
    // the one real, standardized photo pipeline — generate, recompress the
    // desktop file to quality 82 (GD re-encodes regardless of whatever
    // quality the AI provider returned), write a genuine separate mobile
    // file, and update the niche record, all in one place. This action used
    // to reinvent the generate+save step inline, which meant every photo
    // made through this button (any niche, not just one) skipped both the
    // recompression and the mobile variant entirely — confirmed live
    // 2026-12-26: a real page was shipping 1.3-1.4MB hero/overview photos
    // with no responsive srcset, a top PageSpeed finding (Est. 2.8MB
    // savings). pluscities_service_photo_srcset() (same file) already
    // checks for a mobile sibling automatically, so this fix alone makes
    // every future photo made here responsive with no render-code change.
    $r = pluscities_ensure_service_photo($nicheId, $svcSlug, $blockType, $prompt);
    if (!$r['ok']) { echo json_encode(['ok' => false, 'msg' => $r['msg']]); exit; }

    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'generate_service_photo', 'niche:' . $nicheId . ' / ' . $blockType . ' / ' . $svcSlug, '');
    echo json_encode(['ok' => true, 'path' => '/' . ltrim($r['path'], '/'), 'msg' => '']); exit;
}

if ($action === 'add_image_slot') {
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { header('Location: pluscities_niches.php?msg=error:Niche+not+found'); exit; }

    $slotId = trim((string) ($_POST['slot_id'] ?? ''));
    // slot_id must be a REAL block type, not an arbitrary name — a slot only
    // ever gets used because some block's render code looks up its own
    // block_type as the slot_id (pluscities_resolve_image_url()), so the
    // label is derived from the same shared catalog the picker itself reads
    // from rather than trusted from the form, and anything not in that
    // catalog is rejected outright.
    $label = null;
    foreach (platform_info_city_page_blocks_data() as $section) {
        foreach ($section['rows'] as $r) {
            if ($r['slug'] === $slotId) { $label = $r['block']; break 2; }
        }
    }
    if ($label === null) {
        header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:Unknown+block+type'); exit;
    }
    foreach ($niche['image_slots'] as $slot) {
        if ($slot['slot_id'] === $slotId) {
            header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:That+slot+ID+already+exists'); exit;
        }
    }

    // Fixed 1536x1024 — matches every image slot built so far; not something
    // worth asking an admin to pick pixel dimensions for.
    $niche['image_slots'][] = [
        'slot_id' => $slotId, 'label' => $label, 'width' => 1536, 'height' => 1024, 'default_image_path' => '',
    ];
    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'add_image_slot', 'niche:' . $nicheId . ' / ' . $slotId, '');
    header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=success:Slot+added'); exit;
}

if ($action === 'validate_keyword') {
    $nicheId = trim($_POST['niche_id'] ?? '');
    $slug    = trim($_POST['service_slug'] ?? '');
    $result  = pluscities_validate_service_keyword($nicheId, $slug);
    $type    = $result['ok'] ? 'success' : 'error';
    header('Location: pluscities_niches.php?msg=' . $type . ':' . urlencode($result['msg']) . '&edit_niche=' . urlencode($nicheId));
    exit;
}

if ($action === 'save_primary_keyword') {
    // Deliberately separate from the Services textarea above (which only adds/
    // removes whole services, matched by slug) — editing a keyword's wording
    // there risked a slug mismatch silently reading as "service deleted, new
    // one created," wiping its validated score/secondary keywords. This path
    // can't do that: it's matched by slug, never re-parsed from free text.
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $slug    = trim((string) ($_POST['service_slug'] ?? ''));
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { header('Location: pluscities_niches.php?msg=error:Niche+not+found'); exit; }

    $newKeyword = trim((string) ($_POST['primary_keyword'] ?? ''));
    $found = false;
    foreach ($niche['services'] as $i => $svc) {
        if (($svc['slug'] ?? '') === $slug) {
            // A changed keyword invalidates its old score — that score was
            // measured against the PREVIOUS wording, and silently keeping it
            // attached to new wording would show a confident-looking number
            // that no longer means anything. Unchanged wording keeps its score.
            if (($svc['primary_keyword'] ?? '') !== $newKeyword) {
                $niche['services'][$i]['primary_keyword_data'] = null;
            }
            $niche['services'][$i]['primary_keyword'] = $newKeyword;
            $found = true;
            break;
        }
    }
    if (!$found) { header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:Service+not+found'); exit; }

    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_primary_keyword', 'niche:' . $nicheId . ' / ' . $slug, '');
    header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=success:Primary+keyword+saved'); exit;
}

if ($action === 'save_city_tiers') {
    // City-size defaults for the Add Page / New Client combo grid — see
    // includes/pluscities_niche_library.php's pluscities_city_tier_default_
    // services() for how a real city's population + these settings combine
    // into "what's pre-checked." Both population fields blank means tiering
    // is off for this niche (0 is a real, valid cutoff; blank/null is not the
    // same as 0) — every city then starts fully checked, unchanged from
    // before this feature existed.
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { header('Location: pluscities_niches.php?msg=error:Niche+not+found'); exit; }

    $smallMax = trim((string) ($_POST['city_tier_small_max'] ?? ''));
    $largeMin = trim((string) ($_POST['city_tier_large_min'] ?? ''));
    $niche['city_tier_small_max'] = $smallMax === '' ? null : (int) $smallMax;
    $niche['city_tier_large_min'] = $largeMin === '' ? null : (int) $largeMin;

    $validSlugs = array_column($niche['services'], 'slug');
    $niche['city_tier_medium_services'] = array_values(array_intersect((array) ($_POST['tier_medium'] ?? []), $validSlugs));
    $niche['city_tier_small_services']  = array_values(array_intersect((array) ($_POST['tier_small'] ?? []), $validSlugs));

    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_city_tiers', 'niche:' . $nicheId, '');
    header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=success:City+size+tiers+saved'); exit;
}

if ($action === 'save_secondary_keywords') {
    // Secondary keywords exist to give the AI writer (includes/pluscities_
    // writer.php's pluscities_keyword_focus_instruction()) real related terms
    // it may work in naturally — NEVER meant to compete with or dilute the
    // service's own primary_keyword, which stays the one thing every section
    // is told to stay centered on. Comma-separated here (not pipe-delimited
    // like the Services textarea above) since a keyword phrase itself can
    // contain neither character safely, and commas read naturally for a list
    // of short phrases.
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $slug    = trim((string) ($_POST['service_slug'] ?? ''));
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { header('Location: pluscities_niches.php?msg=error:Niche+not+found'); exit; }

    $keywords = array_values(array_filter(array_map('trim', explode(',', (string) ($_POST['secondary_keywords'] ?? '')))));
    $found = false;
    foreach ($niche['services'] as $i => $svc) {
        if (($svc['slug'] ?? '') === $slug) {
            $niche['services'][$i]['secondary_keywords'] = $keywords;
            $found = true;
            break;
        }
    }
    if (!$found) { header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=error:Service+not+found'); exit; }

    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'save_secondary_keywords', 'niche:' . $nicheId . ' / ' . $slug, '');
    header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=success:Secondary+keywords+saved'); exit;
}

if ($action === 'remove_image_slot') {
    // Low-risk by comparison to the whole-entity deletes below — one array
    // entry, not a file — so no type-to-confirm needed. The uploaded image
    // file itself is left on disk untouched (cheap, harmless, and another
    // slot could plausibly reuse the same block_type's photo later).
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $slotId  = trim((string) ($_POST['slot_id'] ?? ''));
    $niche   = pluscities_niche_load($nicheId);
    if (!$niche) { header('Location: pluscities_niches.php?msg=error:Niche+not+found'); exit; }
    $niche['image_slots'] = array_values(array_filter($niche['image_slots'], fn($s) => $s['slot_id'] !== $slotId));
    pluscities_niche_save($nicheId, $niche);
    pluscities_log_event(lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown'), 'remove_image_slot', 'niche:' . $nicheId . ' / ' . $slotId, '');
    header('Location: pluscities_niches.php?edit_niche=' . urlencode($nicheId) . '&msg=success:Slot+removed'); exit;
}

if ($action === 'delete_niche') {
    $nicheId = trim((string) ($_POST['niche_id'] ?? ''));
    $confirmLabel = (string) ($_POST['confirm_label'] ?? '');
    $actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
    $result = pluscities_delete_niche($nicheId, $confirmLabel, $actor);
    header('Location: pluscities_niches.php?msg=' . ($result['ok'] ? 'success:' : 'error:') . urlencode($result['msg']));
    exit;
}

if ($action === 'delete_preset') {
    $presetId = trim((string) ($_POST['preset_id'] ?? ''));
    $confirmLabel = (string) ($_POST['confirm_label'] ?? '');
    $actor = lpc_current_actor_role() . ':' . (lpc_current_actor_identity()['name'] ?? 'unknown');
    $result = pluscities_delete_preset($presetId, $confirmLabel, $actor);
    header('Location: pluscities_niches.php?msg=' . ($result['ok'] ? 'success:' : 'error:') . urlencode($result['msg']));
    exit;
}

header('Location: pluscities_niches.php?msg=error:Unknown+action');
