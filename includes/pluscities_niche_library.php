<?php
/**
 * includes/pluscities_niche_library.php — the real niche library from
 * docs/PLUSCITIES_FEATURE_SPEC.md Section 2, replacing includes/niche_library.php's
 * schema outright rather than sitting alongside it as a second, richer config.
 *
 * Supersedes niche_library.php: that file was deliberately narrow (copy-in
 * only, business-model-agnostic, no real keyword data — "costs money, goes
 * stale, only matters for the fleet's own domain-buying decision"). That
 * restriction only made sense while the library was narrow by design. Now
 * that this IS the real shared asset the architecture note in the spec
 * describes — sitting above both PlusCities and the Site Factory — excluding
 * real keyword data would be the half-measure, not keeping it. Real keyword
 * validation lives here, shared, validated once per niche via the same
 * infra_kw_score() formula the fleet already uses (admin/infra/lib/keywords.php).
 *
 * Two levels: Family sets defaults, Niche inherits and overrides — spec
 * Section 2. A third, separate shape — Compliance Preset — is a named,
 * reusable config referenced by family and swappable per niche.
 *
 * Same conventions as every other entity loader in this codebase: atomic
 * tmp-file-then-rename writes, deep-merge-against-defaults on every load so a
 * field added later never breaks a file written before it existed.
 */

function pluscities_valid_id($id)
{
    return is_string($id) && preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $id) === 1;
}

function pluscities_atomic_write_json(string $file, array $data): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) return false;
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $tmp = $file . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $json) === false) return false;
    return rename($tmp, $file);
}

function pluscities_deep_merge_defaults(array $data, array $defaults): array
{
    foreach ($defaults as $key => $value) {
        if (!array_key_exists($key, $data)) $data[$key] = $value;
    }
    return $data;
}

/**
 * Shared soft-delete mechanics — moves a real file into a quarantine
 * directory rather than destroying it, timestamped so deleting-recreating-
 * deleting the same id never clobbers an earlier quarantined copy. One copy
 * of this logic, reused by every "delete" action in PlusCities (clients,
 * niches, compliance presets) instead of each one re-implementing its own
 * move/rename — added 2026-11-26 when the niche/preset delete actions were
 * built right after the client one, rather than duplicating what
 * pluscities_delete_client() already did inline.
 */
function pluscities_quarantine_move(string $src_file, string $dest_dir, string $id): bool
{
    if (!file_exists($src_file)) return false;
    if (!is_dir($dest_dir) && !mkdir($dest_dir, 0775, true) && !is_dir($dest_dir)) return false;
    $ext = pathinfo($src_file, PATHINFO_EXTENSION);
    $dest = $dest_dir . $id . '.' . gmdate('Ymd-His') . ($ext !== '' ? '.' . $ext : '');
    return rename($src_file, $dest);
}

// ── Families ────────────────────────────────────────────────────────────

/**
 * The 4 fixed families — not user-creatable, hand-authored. Consolidated
 * 2026-11-26 from an original 6: `outdoor-cleaning` and `restoration` were
 * byte-identical to `home-trades` in every field but label/schema_type_family
 * (itself dead — never read by any renderer; the real schema @type comes from
 * the niche-level `schema_subtype`) and `default_radius_minutes`, which is
 * already expressible per-niche via `radius_minutes_override`. No niche ever
 * existed in `outdoor-cleaning`; `restoration`'s one niche
 * (`water-damage-restoration`) was repointed to `home-trades` with its radius
 * preserved via that override. See docs/pluscities-family-niche-blocks.md.
 */
const PLUSCITIES_FAMILY_IDS = [
    'home-trades', 'legal', 'medical-wellness', 'professional-services',
];

function pluscities_family_defaults(): array
{
    return [
        'family_id'              => '',
        'label'                  => '',
        'schema_type_family'     => '',
        'default_city_blocks'    => [],   // baseline pool, before a niche's blocks_off denylist
        // City blocks real usage has already converged on as "every good
        // page has this" for this family — auto-included on every page,
        // never a pool pick, never pickable (subtracted from the regular
        // pool below so a block is either always-on or pickable, never
        // both). Distinct from default_city_blocks rather than just always
        // picking everything in the pool: a family's pool can still carry
        // genuinely optional blocks alongside its always-on ones.
        'always_city_blocks'     => [],
        // Service-pool equivalent of the two fields above, added 2026-11-26 —
        // until then PLUSCITIES_SERVICE_POOL was one hardcoded global array
        // shared by every family regardless of business type (a real
        // structural gap vs. the city pool, which was already
        // family-customizable). Same shape, same subtraction rule in
        // pluscities_niche_resolved() below.
        'default_service_blocks' => [],
        'always_service_blocks'  => [],
        // The "happy path": a ranked, pre-selected subset of the pickable
        // pool (default_*_blocks minus always_*_blocks) that a new page
        // starts with checked, instead of starting blank — see
        // docs/pluscities-family-default-blocks.md for the per-family
        // rationale behind each pick. Added 2026-11-26. Deliberately NOT a
        // 4th independent list: pluscities_niche_resolved() below clips
        // this against the real resolved pool, so a niche denylisting one
        // of its family's happy-path picks just drops it, same as any
        // other pool member — no separate bookkeeping needed. "Optional"
        // and "excluded" are never stored at all; both are derived at
        // display time (optional = pool minus this list, excluded = full
        // catalog minus default_*_blocks) so there's nothing here that can
        // drift out of sync with default_*_blocks/always_*_blocks.
        'happy_path_city_blocks'    => [],
        'happy_path_service_blocks' => [],
        'compliance_preset'      => '',   // preset_id, this family's default
        'approved_sources'       => [],   // baseline trusted domains
        'default_radius_minutes' => 25,
        'research_topics'        => [],   // which of the standard city/service topics apply
    ];
}

function pluscities_family_file(string $family_id): ?string
{
    if (!pluscities_valid_id($family_id)) return null;
    return PLUSCITIES_NICHE_FAMILIES_DIR . $family_id . '.json';
}

function pluscities_family_load(string $family_id): ?array
{
    $file = pluscities_family_file($family_id);
    if ($file === null || !file_exists($file)) return null;
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) return null;
    return pluscities_deep_merge_defaults($data, pluscities_family_defaults());
}

function pluscities_family_save(string $family_id, array $data): bool
{
    $file = pluscities_family_file($family_id);
    if ($file === null) return false;
    $data['family_id'] = $family_id;
    return pluscities_atomic_write_json($file, pluscities_deep_merge_defaults($data, pluscities_family_defaults()));
}

function pluscities_family_list(): array
{
    if (!is_dir(PLUSCITIES_NICHE_FAMILIES_DIR)) return [];
    $ids = [];
    foreach (glob(PLUSCITIES_NICHE_FAMILIES_DIR . '*.json') as $f) $ids[] = basename($f, '.json');
    sort($ids);
    return $ids;
}

// ── Compliance presets ──────────────────────────────────────────────────

function pluscities_preset_defaults(): array
{
    return [
        'preset_id'             => '',
        'label'                 => '',
        'banned_phrases'        => [],
        // phrase => its pre-approved safe replacement — the deterministic
        // half of keeping a banned_phrases entry out of saved content
        // (pluscities_apply_phrase_replacements(), includes/pluscities_
        // writer.php). Added 2026-12-28 after a fleet-wide scan found 31
        // live pages across 3 med-spa clients already carrying "no
        // downtime" despite the writer being told not to use it — a soft
        // prompt instruction alone doesn't reliably hold. Not every banned
        // phrase needs an entry here; one with none just falls back to the
        // prompt instruction + one automatic retry.
        'phrase_replacements'   => [],
        'validator_rule_toggles' => [],   // e.g. {show_license: true, no_unverifiable_pricing: true, no_outcome_claims: true}
    ];
}

function pluscities_preset_file(string $preset_id): ?string
{
    if (!pluscities_valid_id($preset_id)) return null;
    return PLUSCITIES_COMPLIANCE_PRESETS_DIR . $preset_id . '.json';
}

function pluscities_preset_load(string $preset_id): ?array
{
    $file = pluscities_preset_file($preset_id);
    if ($file === null || !file_exists($file)) return null;
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) return null;
    return pluscities_deep_merge_defaults($data, pluscities_preset_defaults());
}

function pluscities_preset_save(string $preset_id, array $data): bool
{
    $file = pluscities_preset_file($preset_id);
    if ($file === null) return false;
    $data['preset_id'] = $preset_id;
    return pluscities_atomic_write_json($file, pluscities_deep_merge_defaults($data, pluscities_preset_defaults()));
}

/** Which families/niches currently reference this preset — a family's own
 *  compliance_preset, or a niche's compliance_preset_override. Same reasoning
 *  as pluscities_niche_clients_using(): a preset has downstream dependents a
 *  client never does, so this has to be checked before deleting one, not
 *  just the niche_id-in-use case. */
function pluscities_preset_usages(string $preset_id): array
{
    $usages = [];
    foreach (pluscities_family_list() as $fid) {
        $f = pluscities_family_load($fid);
        if ($f && ($f['compliance_preset'] ?? '') === $preset_id) $usages[] = 'family: ' . ($f['label'] ?: $fid);
    }
    foreach (pluscities_niche_list() as $nid) {
        $n = pluscities_niche_load($nid);
        if ($n && ($n['compliance_preset_override'] ?? '') === $preset_id) $usages[] = 'niche: ' . ($n['label'] ?: $nid);
    }
    return $usages;
}

/**
 * Soft-deletes a compliance preset — same quarantine mechanics as niche/
 * client delete. Refuses outright if any family or niche still references
 * it (see pluscities_preset_usages()).
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_delete_preset(string $preset_id, string $confirm_label, string $actor): array
{
    $preset = pluscities_preset_load($preset_id);
    if (!$preset) return ['ok' => false, 'msg' => 'Compliance preset not found.'];

    $inUse = pluscities_preset_usages($preset_id);
    if ($inUse) {
        return ['ok' => false, 'msg' => 'Cannot delete — still used by: ' . implode(', ', $inUse) . '.'];
    }

    $realLabel = trim((string) ($preset['label'] ?: $preset['preset_id']));
    if (trim($confirm_label) !== $realLabel) {
        return ['ok' => false, 'msg' => 'Typed name did not match this preset\'s exact label — nothing was deleted.'];
    }

    $file = pluscities_preset_file($preset_id);
    if ($file === null || !pluscities_quarantine_move($file, PLUSCITIES_COMPLIANCE_PRESETS_DELETED_DIR, $preset_id)) {
        return ['ok' => false, 'msg' => 'Could not move the preset record — check file permissions.'];
    }

    pluscities_log_event($actor, 'delete_preset', 'preset:' . $preset_id, 'label=' . $realLabel);
    return ['ok' => true, 'msg' => '"' . $realLabel . '" was deleted.'];
}

// ── Niche blueprints ────────────────────────────────────────────────────

function pluscities_niche_defaults(): array
{
    return [
        'niche_id'       => '',
        'family_id'      => '',
        'label'          => '',
        'schema_subtype' => '',   // real schema.org vocabulary, e.g. HVACBusiness

        // Kept from the old niche_library.php shape — genuinely shared,
        // business-model-agnostic facts, still true regardless of who's
        // consuming them.
        'service_noun'      => '',
        'local_angle'       => '',
        'seasonal_calendar' => '',

        // Keyword-validated service list — spec Section 2's "each service
        // carries a real keyword profile, not a fill-in-the-blank pattern".
        // [{slug, label, primary_keyword, primary_keyword_data:{volume,kd,cpc,score,checked_at}, secondary_keywords:[]}]
        // (A per-service "drivers" field — block/visual override + content-
        // angle hints — used to live here too; retired 2026-12-05 once Block
        // Library's Service Overrides gave every niche the same per-service
        // precision the plain way. See docs/pluscities-block-library-
        // redesign.md step 4.)
        //   main: bool                        — exactly one per niche
        //   photo: {default_image_path}       — this service's OWN fallback photo (distinct from the
        //                                        niche-wide image_slots[] 'hero' — see
        //                                        pluscities_resolve_service_image_url())
        'services' => [],

        'blocks_off'             => [],   // denylist against the family's default_city_blocks
        'service_blocks_off'     => [],   // denylist against the family's default_service_blocks

        // Per-niche override of the family's happy-path (Default) picks.
        // null = not configured yet, inherit the family's happy_path_*_blocks
        // unchanged (today's behavior for every existing niche until this is
        // explicitly set — zero behavior change on upgrade). When set (even
        // to an empty array), REPLACES the family's happy-path list for this
        // niche's resolution — lets a niche both promote a family-Optional
        // block to Default-for-this-niche and demote a family-Default block
        // back to Optional-for-this-niche. Same Off/Optional/Default control
        // Block Library's family-level table already offers, one level
        // deeper (Scott, 2026-12-22: "simple and maintainable via the
        // panel" — closes the gap where 4 niches shared one home-trades
        // happy-path list with no way for one of them, e.g. septic, to
        // diverge without changing it for the other 3). Always-on blocks
        // are untouched either way — forced family-wide, never part of
        // this list, never shown as an editable option.
        'happy_path_city_blocks'    => null,
        'happy_path_service_blocks' => null,
        'approved_sources_extra' => [],   // on top of the family baseline
        'research_topics'        => [],   // subset of the family's relevant topics this niche actually uses
        // {topic: {query, claim_hint}} — every niche-wide (not per-city)
        // researchable fact this niche has: both cited_expert_guidance's
        // authority topics (picked per-service via cited_expert_guidance_
        // default_topic/cited_expert_guidance_topics below) and facts for
        // citation-style block types outside the 6 universal city-research
        // topics (cost_factors, maintenance, climate_data, etc. — these vary
        // by niche, not safely shared as a generic city fact; a dental crown
        // and a septic repair don't cost the same thing). One catalog, two
        // ways a topic gets picked: exact block-type-name match, or the
        // per-service assignment below. Was two separate catalogs
        // (cited_expert_guidance_topic_catalog + this field) until merged
        // 2026-12-26 — same data, same lookup, the split added a UI section
        // with no real behavioral difference.
        'niche_research_topic_catalog' => [],
        'custom_research_fields' => [],   // [{key, ask}] — same shape generate.py's niche_research_fields() already reads
        'niche_table'            => null, // {columns:[...], rows:[[...]], source_topic: null} or null — one real reference table per niche, shared by every page (spec Section 5's "niche data table" service-pool block)
        'radius_minutes_override' => null,
        'compliance_preset_override' => null, // null = inherit the family's preset

        'trust_bar_items' => [],
        'blog_topics'     => [],   // [{slug, title, focus_keyword, tag, related_topics:[]}]
        'match_keywords'  => [],   // LPC-only: auto-matches a new client's typed industry to this niche

        // One real stock photo per image slot a page actually has, shared by
        // every client in this niche — "research once, reuse everywhere"
        // applied to photos instead of facts. A client's own real upload or
        // branded version (includes/pluscities_images.php) always takes
        // priority over this; this is only the bottom-of-the-chain default.
        // [{slot_id, label, width, height, default_image_path}]
        'image_slots' => [],

        // "Homeowner Safety Toolkit" — 3-of-5 trust/verification org cards,
        // ported from plugins/safety_toolkit/, ONE real set per niche shared
        // by every client (hand-researched, not AI-written — same "research
        // once, reuse everywhere" reasoning as image_slots above, applied to
        // trust content instead of photos). [{id, icon, heading, text,
        // btn_text, link}], 5 entries; which 3 show is picked deterministically
        // per client domain at render time (pluscities_render_safety_toolkit()).
        'safety_toolkit_items' => [],

        // Which real NOAA-backed charts this niche shows (includes/
        // pluscities_climate_chart.php) — chart_ids matching the old
        // system's plugins/image-data-chart/niches/{old_slug}/*.json file
        // names, via PLUSCITIES_CLIMATE_CHART_NICHE_SLUGS' niche_id->
        // old_slug mapping. A niche can carry more than one (e.g. a
        // rainfall comparison AND a monthly temperature curve) — each
        // chart_id is generated/rendered independently, sharing the same
        // already-fetched NOAA dataset. Empty means no climate chart at
        // all — opt-in per niche, same rollout discipline as
        // safety_toolkit_items.
        'climate_chart_ids' => [],

        // A short, hand-authored line per (chart_id, service) explaining what
        // the chart's data actually means for THAT service specifically —
        // added 2026-12-22 (Scott: "a few brief comments on how that data
        // within the image affects the service"). Separate from a chart
        // definition's own `captions` array (JSON files under plugins/
        // image-data-chart/niches/{folder}/) — those are baked into the
        // generated image itself, rotated per CLIENT, and say something
        // generically true of the whole niche; this is live HTML text
        // rendered under the image, written once per SERVICE and reused
        // across every city — same chart image, different real angle on it
        // depending which service page it's showing on. Shape:
        // {chart_id: {service_slug: caption_text}}. Missing/empty means no
        // caption shows for that chart+service — same graceful-empty
        // convention as every other optional niche field.
        'climate_chart_service_captions' => [],

        // Whether this niche shows the Soil & Foundation Snapshot furniture
        // (includes/pluscities_soil_snapshot.php) — a real USDA Soil Data
        // Access lookup per city (shrink-swell risk classification), same
        // opt-in discipline as climate_chart_ids/safety_toolkit_items.
        // Default false; true only for foundation-repair to start — this is
        // niche-specific content (soil behavior directly causes foundation
        // movement), not a universal furniture piece like Area Map.
        'wants_soil_snapshot' => false,

        // City-size defaults for the Add Page / New Client combo grid — see
        // pluscities_city_tier_default_services() below. Both population
        // fields null (the default for every niche until someone opts in on
        // the Niche Library screen) means tiering is off for this niche:
        // every city starts fully checked, same as before this existed.
        'city_tier_small_max'       => null, // population AT OR BELOW this = Small
        'city_tier_large_min'       => null, // population AT OR ABOVE this = Large; between the two = Medium
        'city_tier_small_services'  => [],   // service slugs pre-checked for a Small-tier city
        'city_tier_medium_services' => [],   // service slugs pre-checked for a Medium-tier city

        // Bumped on every save (includes/pluscities_niche_library.php's
        // pluscities_niche_save()) — a plain counter, same idea as
        // client.site_rev, one level up. Deliberately coarse: ANY change to
        // this niche bumps it, even one that doesn't affect every page (e.g.
        // editing one service's keyword). A page whose own built_rev falls
        // behind this number is flagged "may need a refresh" — a false
        // "maybe check this" is a far safer failure mode than a page
        // silently going stale and nobody noticing, which is exactly what
        // happened to Septic before this existed (2026-12-22).
        'niche_rev' => 0,

        'created_at' => '',
        'updated_at' => '',
    ];
}

/**
 * Given a real city's population (or null if unknown) and a resolved niche's
 * city-tier settings, returns which service slugs should start CHECKED on the
 * city x service combo grid (Add Page, New Client wizard) — a default, never
 * a hard rule; every slot on that grid stays individually overridable by hand
 * exactly as it already was. Tiering is OFF (every real service slug
 * returned, i.e. today's unchanged "starts fully checked" behavior) whenever
 * a niche hasn't set EITHER population cutoff yet — opt-in per niche, not a
 * platform-wide default every niche suddenly inherits.
 *
 * A missing population (null) is treated as Small, not Large — the safer
 * default when a city's real size isn't on file at all, by explicit decision
 * (favors fewer thin pages over silently over-building).
 */
function pluscities_city_tier_default_services(?int $population, array $resolvedNiche): array
{
    $allSlugs = array_column($resolvedNiche['services'] ?? [], 'slug');
    $smallMax = $resolvedNiche['city_tier_small_max'] ?? null;
    $largeMin = $resolvedNiche['city_tier_large_min'] ?? null;
    if ($smallMax === null && $largeMin === null) return $allSlugs;

    if ($population === null) {
        $tier = 'small';
    } elseif ($smallMax !== null && $population <= $smallMax) {
        $tier = 'small';
    } elseif ($largeMin !== null && $population >= $largeMin) {
        $tier = 'large';
    } else {
        $tier = 'medium';
    }

    if ($tier === 'large') return $allSlugs;
    $picked = $tier === 'small' ? ($resolvedNiche['city_tier_small_services'] ?? []) : ($resolvedNiche['city_tier_medium_services'] ?? []);
    return array_values(array_intersect($picked, $allSlugs));
}

function pluscities_niche_file(string $niche_id): ?string
{
    if (!pluscities_valid_id($niche_id)) return null;
    return PLUSCITIES_NICHE_BLUEPRINTS_DIR . $niche_id . '.json';
}

function pluscities_niche_load(string $niche_id): ?array
{
    $file = pluscities_niche_file($niche_id);
    if ($file === null || !file_exists($file)) return null;
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) return null;
    return pluscities_deep_merge_defaults($data, pluscities_niche_defaults());
}

/**
 * Save-time validation for a niche's service list — reduced 2026-12-05
 * (Block Library redesign step 4) to just the one rule that survives the
 * "driver" system's retirement: exactly one service must be marked Main
 * (bigger page-recipe target). The driver-specific checks this function
 * used to also run (a shared driver needing a disambiguating angle, 3+
 * drivers recommended per service) are gone along with the system they
 * validated — see docs/pluscities-block-library-redesign.md.
 *
 * Errors block the save outright (shown as msg=error:, nothing written).
 *
 * @return array{errors: string[], warnings: string[]}
 */
function pluscities_niche_validate_main_service(array $services): array
{
    $errors = [];
    $mainCount = 0;
    foreach ($services as $svc) {
        if (!empty($svc['main'])) $mainCount++;
    }
    if ($services) {
        if ($mainCount === 0) $errors[] = 'No service is marked as the Main Service — pick exactly one.';
        if ($mainCount > 1) $errors[] = 'More than one service is marked as the Main Service — pick exactly one.';
    }
    return ['errors' => $errors, 'warnings' => []];
}

/**
 * Service-removal safety check (docs/pluscities-block-library-redesign.md
 * section 3a/step 7). Confirmed by direct code read, 2026-11-29/2026-12-05:
 * removing a service from this screen's textarea has never warned about or
 * blocked on its already-built pages — the service just quietly stops being
 * tracked by the niche's own screens (keyword scoring, pickers) while any
 * real pages for it keep rendering untouched, just orphaned from
 * management. Deliberately non-blocking (informs, doesn't prevent) — the
 * removal itself is still allowed unconditionally, same as today.
 *
 * @param string[] $removed_slugs Service slugs present before this save but
 *   not in the newly-posted services list.
 * @return array<int, array{slug:string, label:string, page_count:int, client_count:int}>
 *   One entry per removed slug that still has at least one real live page —
 *   slugs with zero live pages are left out entirely, nothing to warn about.
 */
function pluscities_niche_service_removal_impact(string $niche_id, array $removed_slugs, array $labels_by_slug = []): array
{
    if (!$removed_slugs) return [];

    $clientIds = [];
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') ?: [] as $f) {
        $c = json_decode((string) @file_get_contents($f), true);
        if (($c['niche_id'] ?? '') === $niche_id && !empty($c['client_id'])) $clientIds[] = $c['client_id'];
    }
    if (!$clientIds) return [];

    $db = pluscities_db();
    $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
    $impact = [];
    foreach ($removed_slugs as $slug) {
        $stmt = $db->prepare(
            "SELECT COUNT(*) AS page_count, COUNT(DISTINCT client_id) AS client_count FROM pages "
            . "WHERE service_key = ? AND status = 'live' AND client_id IN ($placeholders)"
        );
        $stmt->execute(array_merge([$slug], $clientIds));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ((int) ($row['page_count'] ?? 0) > 0) {
            $impact[] = [
                'slug'         => $slug,
                'label'        => $labels_by_slug[$slug] ?? $slug,
                'page_count'   => (int) $row['page_count'],
                'client_count' => (int) $row['client_count'],
            ];
        }
    }
    return $impact;
}

/**
 * The real, general "does this niche have what it needs" standard —
 * docs/pluscities-building-a-niche-blueprint.md's prose sequence, made live
 * and auto-checked instead of something someone has to remember to follow
 * by hand (two of these items have each already caused a real, silent
 * production failure once: a missing hero image file, a missing climate-
 * chart niche mapping). Applies identically to every real niche, not just
 * one that's adopted the newer driver system — a niche with zero driver-
 * equipped services shows the driver/diagram items as a real, visible
 * WARNING ("recommended for every niche"), never a silent pass.
 *
 * Pure except for 2 real filesystem/DB reads (file_exists, a pages count) —
 * no writes, safe to call on every page load.
 *
 * @return array<int, array{id:string, label:string, status:string, detail:string}>
 */
function pluscities_niche_build_checklist(?array $resolved_niche): array
{
    if ($resolved_niche === null) {
        return [['id' => 'blueprint', 'label' => 'Blueprint authored', 'status' => 'fail', 'detail' => "Niche doesn't resolve — check family_id."]];
    }
    $n = $resolved_niche;
    $items = [];

    $items[] = ['id' => 'blueprint', 'label' => 'Blueprint authored',
        'status' => ($n['niche_id'] && $n['family_id'] && $n['schema_subtype']) ? 'pass' : 'fail',
        'detail' => ($n['niche_id'] && $n['family_id'] && $n['schema_subtype'])
            ? 'niche_id, family_id, schema_subtype all set.' : 'One or more of niche_id/family_id/schema_subtype is empty.'];

    // "Drivers + angles + main service" reduced to just "Main service"
    // 2026-12-05 — the driver system this checklist item used to also
    // validate was retired (see docs/pluscities-block-library-redesign.md
    // step 4); exactly-one-Main-Service is the one rule that survives it.
    $mainValidation = pluscities_niche_validate_main_service($n['services']);
    $items[] = $mainValidation['errors']
        ? ['id' => 'main_service', 'label' => 'Main service', 'status' => 'fail', 'detail' => implode(' ', $mainValidation['errors'])]
        : ['id' => 'main_service', 'label' => 'Main service', 'status' => 'pass', 'detail' => 'Exactly one service marked Main.'];


    $noKeyword = array_filter($n['services'], fn($s) => empty($s['primary_keyword_data']));
    if (!$n['services']) {
        $items[] = ['id' => 'keywords', 'label' => 'Keywords validated', 'status' => 'fail', 'detail' => 'No services at all.'];
    } elseif (!$noKeyword) {
        $items[] = ['id' => 'keywords', 'label' => 'Keywords validated', 'status' => 'pass', 'detail' => 'All ' . count($n['services']) . ' services validated.'];
    } elseif (count($noKeyword) === count($n['services'])) {
        $items[] = ['id' => 'keywords', 'label' => 'Keywords validated', 'status' => 'fail', 'detail' => 'No services have a validated keyword yet.'];
    } else {
        $items[] = ['id' => 'keywords', 'label' => 'Keywords validated', 'status' => 'warn', 'detail' => count($noKeyword) . ' of ' . count($n['services']) . ' services not yet validated: ' . implode(', ', array_column($noKeyword, 'slug')) . '.'];
    }

    $missingImage = null;
    foreach (($n['image_slots'] ?? []) as $slot) {
        $p = $slot['default_image_path'] ?? '';
        if ($p === '' || !file_exists(BASE_DIR . '/' . ltrim($p, '/'))) { $missingImage = $slot['slot_id'] . ' (' . ($p ?: 'no path declared') . ')'; break; }
    }
    if (!($n['image_slots'] ?? [])) {
        $items[] = ['id' => 'images', 'label' => 'Image files exist', 'status' => 'warn', 'detail' => 'No image slots declared yet.'];
    } elseif ($missingImage !== null) {
        $items[] = ['id' => 'images', 'label' => 'Image files exist', 'status' => 'fail', 'detail' => "Missing file for slot \"$missingImage\"."];
    } else {
        $items[] = ['id' => 'images', 'label' => 'Image files exist', 'status' => 'pass', 'detail' => count($n['image_slots']) . ' slot(s), all present on disk.'];
    }

    // Required, not a soft tracker (reversed 2026-11-29 after foundation-repair proved every
    // service can realistically have its own real photo — see docs/pluscities-niche-to-page-
    // architecture.md). A service still falls back to the niche-wide default at render time if
    // its own photo is missing, so this is a completeness gate, not a rendering requirement.
    // Checks both shapes a service's hero photo can live in: the current
    // services[].photos.hero.default_image_path (what upload_service_photo/
    // generate_service_photo both write) and the legacy singular
    // services[].photo.default_image_path a few older niches still carry —
    // same precedence the admin UI's own render already uses (admin/
    // pluscities_niches.php), so this check never disagrees with what a
    // human actually sees on the page.
    $withPhoto = array_filter($n['services'], function ($s) {
        $path = $s['photos']['hero']['default_image_path'] ?? $s['photo']['default_image_path'] ?? '';
        return $path !== '' && file_exists(BASE_DIR . '/' . ltrim($path, '/'));
    });
    $items[] = ['id' => 'service_photos', 'label' => 'Per-service photos', 'status' => ($n['services'] && count($withPhoto) === count($n['services'])) ? 'pass' : 'fail',
        'detail' => count($withPhoto) . ' of ' . count($n['services']) . ' services have their own photo (required — the niche-wide default is a page-render fallback, not an acceptable finished state).'];

    if (empty($n['climate_chart_ids'])) {
        $items[] = ['id' => 'climate_chart', 'label' => 'Climate chart mapping', 'status' => 'pass', 'detail' => 'N/A — no climate charts configured for this niche.'];
    } else {
        // pluscities_climate_chart_folder() always resolves to something now
        // (falls back to the niche's own id) — the "niche not mapped at all"
        // failure this used to check for can no longer happen; only a
        // genuinely missing chart-definition file still can.
        $oldSlug = pluscities_climate_chart_folder($n['niche_id']);
        $missingChart = null;
        foreach ($n['climate_chart_ids'] as $chartId) {
            $defFile = BASE_DIR . "/plugins/image-data-chart/niches/$oldSlug/$chartId.json";
            if (!file_exists($defFile)) { $missingChart = "$chartId (expected at niches/$oldSlug/$chartId.json)"; break; }
        }
        $items[] = $missingChart === null
            ? ['id' => 'climate_chart', 'label' => 'Climate chart mapping', 'status' => 'pass', 'detail' => count($n['climate_chart_ids']) . " chart type(s), mapped to \"$oldSlug\", all definitions present."]
            : ['id' => 'climate_chart', 'label' => 'Climate chart mapping', 'status' => 'fail', 'detail' => "No chart definition for $missingChart."];
    }

    // "Diagram choice reviewed" item removed 2026-12-01 along with
    // chosen_visual_drivers/dual_visual — there's no longer a deliberate
    // per-service chart pick to review; every chart-capable driver with real
    // data for a city just shows its chart, so nothing here needs sign-off.

    $defaultKeys = array_keys(pluscities_niche_defaults());
    $missingKeys = array_values(array_diff($defaultKeys, array_keys($n)));
    $items[] = ['id' => 'resolved_shape', 'label' => 'Resolved shape sanity', 'status' => $missingKeys ? 'fail' : 'pass',
        'detail' => $missingKeys ? 'Missing from the resolved result: ' . implode(', ', $missingKeys) . '.' : 'Every blueprint field survives resolution.'];

    $clientIds = [];
    $nicheClients = [];
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') ?: [] as $f) {
        $c = json_decode((string) @file_get_contents($f), true);
        if (is_array($c) && ($c['niche_id'] ?? '') === $n['niche_id']) {
            $clientIds[] = $c['client_id'] ?? basename($f, '.json');
            $nicheClients[] = $c;
        }
    }
    if (!$clientIds) {
        $items[] = ['id' => 'real_client', 'label' => 'Real client built', 'status' => 'fail', 'detail' => 'No clients exist in this niche yet.'];
    } else {
        $liveCount = 0;
        $db = pluscities_db();
        $st = $db->prepare('SELECT COUNT(*) FROM pages WHERE client_id = ? AND status = "live"');
        foreach ($clientIds as $cid) { $st->execute([$cid]); if ((int) $st->fetchColumn() > 0) $liveCount++; }
        $items[] = $liveCount > 0
            ? ['id' => 'real_client', 'label' => 'Real client built', 'status' => 'pass', 'detail' => "$liveCount of " . count($clientIds) . ' client(s) in this niche have 1+ live page.']
            : ['id' => 'real_client', 'label' => 'Real client built', 'status' => 'warn', 'detail' => count($clientIds) . ' client(s) exist but none have a live page yet.'];
    }

    // City research run — added 2026-12-22 after a real, silent gap: Septic
    // had 23 live pages across 2 real clients, every permits/hazards/
    // neighborhoods/seasonal block writing with ZERO real local grounding,
    // because the research step (pluscities_research_city_all_topics()) was
    // simply never run for this niche's cities — nothing else in this
    // checklist would have caught it, since 'real_client' above only checks
    // a page exists, not whether it's grounded in real research. 'fail' only
    // when NONE of this niche's real target cities have any fact card at
    // all (the exact Septic case) — a mixed bag (some cities researched,
    // some not) is 'warn', not 'fail', since partial coverage is normal and
    // expected (not every city has a clean official source for every
    // topic — see that function's own real hit-rate), not a sign the step
    // was skipped entirely.
    $targetCityIds = [];
    foreach ($nicheClients as $c) {
        foreach ($c['target_cities'] ?? [] as $tc) {
            if (!empty($tc['city_id'])) $targetCityIds[$tc['city_id']] = true;
        }
    }
    $targetCityIds = array_keys($targetCityIds);
    if (!$targetCityIds) {
        $items[] = ['id' => 'research_coverage', 'label' => 'City research run', 'status' => 'warn',
            'detail' => 'No target cities on record for this niche\'s clients yet.'];
    } else {
        $db = pluscities_db();
        $placeholders = implode(',', array_fill(0, count($targetCityIds), '?'));
        $st = $db->prepare("SELECT COUNT(DISTINCT scope_key) FROM fact_cards WHERE scope = 'city' AND scope_key IN ($placeholders)");
        $st->execute($targetCityIds);
        $researchedCount = (int) $st->fetchColumn();
        if ($researchedCount === 0) {
            $items[] = ['id' => 'research_coverage', 'label' => 'City research run', 'status' => 'fail',
                'detail' => 'None of ' . count($targetCityIds) . ' target cities have ANY real researched fact card — every permits/hazards/neighborhoods/seasonal block is writing with zero local grounding. Run research for these cities before trusting this niche\'s content quality.'];
        } else {
            $items[] = ['id' => 'research_coverage', 'label' => 'City research run',
                'status' => $researchedCount < count($targetCityIds) ? 'warn' : 'pass',
                'detail' => "$researchedCount of " . count($targetCityIds) . ' target cities have at least one real researched fact card.'];
        }
    }

    // Authority research run — added 2026-12-23, same shape and same real
    // failure mode as 'research_coverage' above: cited_expert_guidance is in
    // every niche's block pool by default, but before this checklist item
    // existed, nothing ever caught a niche where the block was structurally
    // incapable of citing anything real (no 'cited_expert_guidance_topic_
    // catalog' entry at all — confirmed true of 7 of this platform's first 8
    // niches; only septic-services had real facts, and those came from a
    // one-time hand-written SQL insert, not a repeatable step this checklist
    // could have verified either way). pluscities_niche_save() below now
    // researches any newly-configured topic automatically, but a niche
    // authored before that existed, or whose catalog was hand-edited outside
    // the save path, still needs this to actually catch it.
    // Only the topics cited_expert_guidance can actually reach (its own
    // default + any per-service assignment) — niche_research_topic_catalog
    // also holds OTHER niches' cost_factors/maintenance-style topics since
    // the two catalogs merged 2026-12-26, which have nothing to do with this
    // block and would falsely count as "configured" if checked directly.
    $usesExpertGuidance = in_array('cited_expert_guidance', array_merge($n['city_blocks'] ?? [], $n['service_blocks'] ?? [], $n['always_city_blocks'] ?? [], $n['always_service_blocks'] ?? []), true);
    $assignedTopics = array_values(array_unique(array_filter(array_merge(
        [(string) ($n['cited_expert_guidance_default_topic'] ?? '')],
        array_values($n['cited_expert_guidance_topics'] ?? [])
    ))));
    $catalogTopics = array_values(array_intersect($assignedTopics, array_keys($n['niche_research_topic_catalog'] ?? [])));
    if (!$usesExpertGuidance) {
        $items[] = ['id' => 'authority_research', 'label' => 'Authority research run', 'status' => 'pass',
            'detail' => 'N/A — cited_expert_guidance is not in this niche\'s resolved block pool.'];
    } elseif (!$catalogTopics) {
        $items[] = ['id' => 'authority_research', 'label' => 'Authority research run', 'status' => 'fail',
            'detail' => 'cited_expert_guidance is in this niche\'s pool but has no assigned topic configured in niche_research_topic_catalog — the block can never cite a real source until this is configured (query + claim_hint per topic, assigned as the Default Topic or a per-service pick).'];
    } else {
        $st = pluscities_db()->prepare('SELECT COUNT(*) FROM fact_cards WHERE scope = "niche" AND scope_key = ? AND status = "active" AND topic = ?');
        $researchedTopics = 0;
        foreach ($catalogTopics as $t) { $st->execute([$n['niche_id'], $t]); if ((int) $st->fetchColumn() > 0) $researchedTopics++; }
        if ($researchedTopics === 0) {
            $items[] = ['id' => 'authority_research', 'label' => 'Authority research run', 'status' => 'fail',
                'detail' => 'None of ' . count($catalogTopics) . ' configured authority topic(s) have a real researched fact card yet — cited_expert_guidance is writing with zero citation.'];
        } else {
            $items[] = ['id' => 'authority_research', 'label' => 'Authority research run',
                'status' => $researchedTopics < count($catalogTopics) ? 'warn' : 'pass',
                'detail' => "$researchedTopics of " . count($catalogTopics) . ' configured authority topic(s) have a real researched fact card.'];
        }
    }

    // Other catalog topics researched — added 2026-12-28 after a real, silent
    // gap: dental-practice's cost_factors had a real niche_research_topic_
    // catalog entry (query + claim_hint both set) but ZERO fact cards ever,
    // for any city — every cost_factors block across every dental-practice
    // client silently stayed on stale/placeholder content and nothing in
    // this checklist caught it, because 'authority_research' above only
    // checks the subset of catalog topics cited_expert_guidance can reach,
    // not the whole catalog. Found by accident, responding to a live SEO
    // review, not by this checklist — exactly the gap this item closes.
    // Scoped to topics NOT already covered by 'authority_research' (no
    // double-reporting the same gap twice under two different labels).
    // 'climate_data' excluded even if a catalog entry exists for it (found
    // live on septic-services) — that block type is dataset-sourced (NOAA
    // charts), not fact-card-sourced, by design (see pluscities_regenerate_
    // block()'s own exemption list) — a catalog entry for it is structurally
    // unreachable, not a real research gap, so flagging it here would be a
    // false alarm.
    $otherCatalogTopics = array_values(array_diff(array_keys($n['niche_research_topic_catalog'] ?? []), $catalogTopics, ['climate_data']));
    if (!$otherCatalogTopics) {
        $items[] = ['id' => 'other_topics_research', 'label' => 'Other catalog topics researched', 'status' => 'pass',
            'detail' => 'N/A — no other niche_research_topic_catalog entries beyond cited_expert_guidance\'s own.'];
    } else {
        $st = pluscities_db()->prepare('SELECT COUNT(*) FROM fact_cards WHERE scope = "niche" AND scope_key = ? AND status = "active" AND topic = ?');
        $neverResearched = [];
        foreach ($otherCatalogTopics as $t) {
            $st->execute([$n['niche_id'], $t]);
            if ((int) $st->fetchColumn() === 0) $neverResearched[] = $t;
        }
        $items[] = $neverResearched
            ? ['id' => 'other_topics_research', 'label' => 'Other catalog topics researched', 'status' => 'fail',
                'detail' => 'Has a catalog entry (query + claim_hint) but ZERO fact cards, ever: ' . implode(', ', $neverResearched)
                    . ' — any block using this topic silently writes with no real citation until this is researched (pluscities_research_niche_topic() or a manual pluscities_research_run() override).']
            : ['id' => 'other_topics_research', 'label' => 'Other catalog topics researched', 'status' => 'pass',
                'detail' => 'All ' . count($otherCatalogTopics) . ' other catalog topic(s) have at least one real fact card.'];
    }

    // Opt-in, not required — a niche with no real deployed clients yet
    // (nothing to ground a real population cutoff in) correctly stays 'warn'
    // rather than 'fail'; see pluscities_city_tier_default_services()'s own
    // doc comment for why "unset" means "every city starts fully checked,"
    // not a broken/incomplete niche.
    if ($n['city_tier_small_max'] === null && $n['city_tier_large_min'] === null) {
        $items[] = ['id' => 'city_tiers', 'label' => 'City size tiers', 'status' => 'warn',
            'detail' => 'Not configured yet — every city defaults to the full service list on Add Page / New Client (optional, not required to ship).'];
    } else {
        $items[] = ['id' => 'city_tiers', 'label' => 'City size tiers', 'status' => 'pass',
            'detail' => 'Small ≤ ' . number_format((int) ($n['city_tier_small_max'] ?? 0)) . ', Large ≥ ' . number_format((int) ($n['city_tier_large_min'] ?? 0))
                . ' — Medium gets ' . count($n['city_tier_medium_services'] ?? []) . ' service(s), Small gets ' . count($n['city_tier_small_services'] ?? []) . '.'];
    }

    return $items;
}

function pluscities_niche_save(string $niche_id, array $data): bool
{
    $file = pluscities_niche_file($niche_id);
    if ($file === null) return false;
    $data['niche_id']   = $niche_id;
    $data['updated_at'] = gmdate('c');
    $existing = pluscities_niche_load($niche_id);
    if (empty($data['created_at'])) {
        $data['created_at'] = $existing['created_at'] ?? gmdate('c');
    }
    // Always derived from what's actually on disk, never trusted from the
    // caller — every save bumps it by exactly one, regardless of which
    // screen/field triggered the save. See pluscities_niche_defaults()'s own
    // comment on niche_rev for why this is deliberately coarse.
    $data['niche_rev'] = (int) ($existing['niche_rev'] ?? 0) + 1;
    $saved = pluscities_atomic_write_json($file, pluscities_deep_merge_defaults($data, pluscities_niche_defaults()));

    // Authority research, every save, not just niche creation — added
    // 2026-12-23 so a configured cited_expert_guidance_topic_catalog topic
    // can never again go unresearched the way all 7 non-septic niches did
    // (no mechanism existed before this session; see 'authority_research' in
    // pluscities_niche_build_checklist() for the same gap's audit trail).
    // Safe to run on EVERY save, not just the topic-catalog-editing one,
    // because pluscities_research_niche_all_topics() already skips any topic
    // with an active fact card at zero cost (one DB read) — only a
    // genuinely new/never-researched topic ever triggers a real SERP+AI
    // call here. That's a deliberate exception to "never a live call from a
    // build path": a niche save is a rare, explicit, already-slow admin
    // action (unlike per-page/per-city bulk builds), the same reasoning
    // septic's own per-city research button already rests on.
    if ($saved) {
        try {
            require_once __DIR__ . '/pluscities_research.php';
            pluscities_research_niche_all_topics($niche_id, false);
        } catch (\Throwable $e) {
            // A flaky external API must never un-save a niche that already
            // wrote to disk successfully — this is best-effort backfill, not
            // part of the save's own correctness. The 'authority_research'
            // checklist item is what actually catches a persistently-failed
            // topic, not this call's return value.
            error_log('pluscities_niche_save(): authority research failed for ' . $niche_id . ': ' . $e->getMessage());
        }
    }
    return $saved;
}

function pluscities_niche_list(): array
{
    if (!is_dir(PLUSCITIES_NICHE_BLUEPRINTS_DIR)) return [];
    $ids = [];
    foreach (glob(PLUSCITIES_NICHE_BLUEPRINTS_DIR . '*.json') as $f) $ids[] = basename($f, '.json');
    sort($ids);
    return $ids;
}

/** Which real clients currently point at this niche — the real safety check
 *  a niche delete needs that a client delete never did (a client has no
 *  downstream dependents; a niche can have many). Scans the same directory
 *  pluscities_client_ids_for_current_actor() does, platform-wide (every
 *  agency), since a niche being deleted is a platform-level decision. */
function pluscities_niche_clients_using(string $niche_id): array
{
    $clients = [];
    foreach (glob(PLUSCITIES_CLIENTS_DIR . '*.json') as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (is_array($c) && ($c['niche_id'] ?? '') === $niche_id) {
            $clients[] = $c['identity']['business_name'] ?? $c['client_id'] ?? basename($f, '.json');
        }
    }
    return $clients;
}

/**
 * Soft-deletes a niche blueprint — moves it to PLUSCITIES_NICHE_BLUEPRINTS_
 * DELETED_DIR via the same pluscities_quarantine_move() helper the client
 * delete uses, rather than destroying it. Refuses outright if any real
 * client still points at this niche (a niche has downstream dependents a
 * client never does — leaving one orphaned would silently empty out every
 * page that client has, not just make the niche itself unreachable).
 *
 * @return array{ok:bool,msg:string}
 */
function pluscities_delete_niche(string $niche_id, string $confirm_label, string $actor): array
{
    $niche = pluscities_niche_load($niche_id);
    if (!$niche) return ['ok' => false, 'msg' => 'Niche not found.'];

    $inUse = pluscities_niche_clients_using($niche_id);
    if ($inUse) {
        return ['ok' => false, 'msg' => 'Cannot delete — still in use by: ' . implode(', ', $inUse) . '.'];
    }

    $realLabel = trim((string) ($niche['label'] ?: $niche['niche_id']));
    if (trim($confirm_label) !== $realLabel) {
        return ['ok' => false, 'msg' => 'Typed name did not match this niche\'s exact label — nothing was deleted.'];
    }

    $file = pluscities_niche_file($niche_id);
    if ($file === null || !pluscities_quarantine_move($file, PLUSCITIES_NICHE_BLUEPRINTS_DELETED_DIR, $niche_id)) {
        return ['ok' => false, 'msg' => 'Could not move the niche record — check file permissions.'];
    }

    pluscities_log_event($actor, 'delete_niche', 'niche:' . $niche_id, 'label=' . $realLabel);
    return ['ok' => true, 'msg' => '"' . $realLabel . '" was deleted.'];
}

/**
 * The one function everything else in the engine calls — never the raw
 * family/niche files directly. Resolves a niche against its family's
 * defaults (family fields first, niche fields override), per spec Section 2:
 * "Family sets defaults; Niche inherits and overrides."
 *
 * @return array|null null if the niche or its family doesn't exist
 */
function pluscities_niche_resolved(string $niche_id): ?array
{
    $niche = pluscities_niche_load($niche_id);
    if ($niche === null) return null;
    $family = pluscities_family_load($niche['family_id']);
    if ($family === null) return null;

    // City blocks: family's default pool, minus the niche's denylist, minus
    // whatever the family marks always-on (always-on blocks are never
    // pickable — see pluscities_family_defaults()'s own comment).
    $alwaysCityBlocks = $family['always_city_blocks'];
    $cityBlocks = array_values(array_diff($family['default_city_blocks'], $niche['blocks_off'], $alwaysCityBlocks));

    // Service blocks: same rule as city blocks above, added 2026-11-26.
    $alwaysServiceBlocks = $family['always_service_blocks'];
    $serviceBlocks = array_values(array_diff($family['default_service_blocks'], $niche['service_blocks_off'] ?? [], $alwaysServiceBlocks));

    // Happy-path picks: this niche's own override if it's set one (not
    // null), otherwise the family's list unchanged — then, either way,
    // clipped against the REAL resolved pool, not just copied through. If
    // this niche's own blocks_off/service_blocks_off denylist (or a stale
    // override saved before a block left the family's pool) removed one of
    // these picks, it should simply disappear from the recommended list
    // too, not dangle as a pick that was never actually in this niche's pool.
    $happyPathCitySource = $niche['happy_path_city_blocks'] ?? $family['happy_path_city_blocks'] ?? [];
    $happyPathServiceSource = $niche['happy_path_service_blocks'] ?? $family['happy_path_service_blocks'] ?? [];
    $happyPathCityBlocks = array_values(array_intersect($happyPathCitySource, $cityBlocks));
    $happyPathServiceBlocks = array_values(array_intersect($happyPathServiceSource, $serviceBlocks));

    // Spread the raw (already defaults-merged) blueprint through first, THEN
    // layer the derived/computed fields on top with the exact same keys this
    // function has always returned. This is a deliberate fix, not a
    // refactor-for-its-own-sake: the old version copied fields one by one,
    // by name, and has already silently dropped two different blueprint
    // fields in production (wants_soil_snapshot, then climate_chart_ids'
    // second hardcoded table) because nobody remembered to add a line here —
    // both went unnoticed until someone checked a live page. A new field
    // added to pluscities_niche_defaults() now survives automatically; raw
    // pre-resolution fields (blocks_off, radius_minutes_override, etc.) ride
    // along unused alongside their resolved versions below — confirmed
    // harmless, no secrets live in the blueprint shape.
    return array_merge($niche, [
        'family_id'      => $family['family_id'],
        'schema_type_family' => $family['schema_type_family'],
        'city_blocks'       => $cityBlocks,
        'always_city_blocks' => $alwaysCityBlocks,
        'service_blocks'       => $serviceBlocks,
        'always_service_blocks' => $alwaysServiceBlocks,
        'happy_path_city_blocks'    => $happyPathCityBlocks,
        'happy_path_service_blocks' => $happyPathServiceBlocks,
        'approved_sources'  => array_values(array_unique(array_merge(
            $family['approved_sources'], $niche['approved_sources_extra']
        ))),
        'research_topics'   => $niche['research_topics'] ?: $family['research_topics'],
        'radius_minutes'    => $niche['radius_minutes_override'] ?? $family['default_radius_minutes'],
        'compliance_preset' => pluscities_preset_load(
            $niche['compliance_preset_override'] ?: $family['compliance_preset']
        ),
    ]);
}

/**
 * Same as pluscities_niche_resolved() above, narrowed one level further for
 * one specific service — added 2026-12-05 (Block Library redesign step 3).
 * A service can only NARROW its niche's resolved pool (its own blocks_off/
 * service_blocks_off, set on its own services[] entry), the exact same
 * subtract-only relationship a niche already has to its family — never add
 * a block the niche doesn't already carry, and never touch an Always-on
 * block (those are family-only and immutable at every level below it, by
 * design — see docs/pluscities-block-library-redesign.md).
 *
 * Deliberately flip-off-only, not a full Always/Default/Optional/Off
 * override: a service's own blocks_off/service_blocks_off can only remove a
 * block from the niche's pool, never promote one between Default and
 * Optional — a real, deliberate scope decision (Scott: option 1, "flip-off
 * only"), not an oversight.
 */
function pluscities_niche_resolved_for_service(string $niche_id, string $service_key): ?array
{
    $niche = pluscities_niche_resolved($niche_id);
    if ($niche === null) return null;

    $svc = null;
    foreach ($niche['services'] ?? [] as $s) {
        if (($s['slug'] ?? '') === $service_key) { $svc = $s; break; }
    }
    if ($svc === null) return $niche; // unknown service — nothing to narrow, same as today

    $cityBlocks    = array_values(array_diff($niche['city_blocks'], $svc['blocks_off'] ?? []));
    $serviceBlocks = array_values(array_diff($niche['service_blocks'], $svc['service_blocks_off'] ?? []));

    return array_merge($niche, [
        'city_blocks'    => $cityBlocks,
        'service_blocks' => $serviceBlocks,
        'happy_path_city_blocks'    => array_values(array_intersect($niche['happy_path_city_blocks'], $cityBlocks)),
        'happy_path_service_blocks' => array_values(array_intersect($niche['happy_path_service_blocks'], $serviceBlocks)),
    ]);
}

/**
 * Validates one service's primary keyword against real search data, using
 * the SAME shared module the fleet already uses for its own city-expansion
 * decisions (admin/infra/lib/keywords.php) — per CLAUDE.md's "one module per
 * service, reused everywhere" rule, not a second parallel keyword system
 * built just for PlusCities.
 *
 * Runs ONCE per niche-service when authored, not per page — writes the
 * result into that niche blueprint's services[].primary_keyword_data. Every
 * client's city pages for that service then reuse this validated keyword,
 * with the city name appended at generation time (spec Section 2).
 *
 * @return array{ok:bool,msg:string} — ok=false (e.g. no provider credentials
 *         configured) is a real, expected outcome in a fresh environment,
 *         not an error to crash on; the service keeps its label as a
 *         fallback until this is re-run once credentials exist.
 */
function pluscities_validate_service_keyword(string $niche_id, string $service_slug, string $provider = 'dataforseo'): array
{
    $niche = pluscities_niche_load($niche_id);
    if ($niche === null) return ['ok' => false, 'msg' => 'Niche not found.'];

    $idx = null;
    foreach ($niche['services'] as $i => $svc) {
        if (($svc['slug'] ?? '') === $service_slug) { $idx = $i; break; }
    }
    if ($idx === null) return ['ok' => false, 'msg' => 'Service not found on this niche.'];

    $phrase = $niche['services'][$idx]['primary_keyword'] ?: $niche['services'][$idx]['label'];
    if (!function_exists('infra_kw_fetch')) return ['ok' => false, 'msg' => 'Keyword module not loaded.'];

    $result = infra_kw_fetch($provider, [$phrase]);
    if (!($result['ok'] ?? false) || empty($result['rows'])) {
        return ['ok' => false, 'msg' => $result['msg'] ?? 'No data returned for "' . $phrase . '".'];
    }
    // Both provider adapters (admin/infra/lib/keywords.php) key their rows by
    // the lowercased, trimmed phrase — never a numeric index. This function
    // had never actually worked for either provider until this fix (found
    // 2026-11-26 trying to validate real keywords for the first time): it
    // read rows[0], which only ever existed by coincidence for a phrase that
    // happened to lowercase-trim to the literal string "0".
    $row = $result['rows'][strtolower(trim($phrase))] ?? null;
    if ($row === null) {
        return ['ok' => false, 'msg' => $result['msg'] ?: 'No data returned for "' . $phrase . '".'];
    }
    $score = infra_kw_score($row, $provider);

    $niche['services'][$idx]['primary_keyword_data'] = [
        'volume'     => $row['volume'] ?? null,
        'kd'         => $row['kd'] ?? null,
        'cpc'        => $row['cpc'] ?? null,
        'score'      => $score,
        'provider'   => $provider,
        'checked_at' => gmdate('c'),
    ];
    pluscities_niche_save($niche_id, $niche);
    return ['ok' => true, 'msg' => 'Validated "' . $phrase . '" — score ' . ($score ?? 'n/a') . '/10.'];
}
