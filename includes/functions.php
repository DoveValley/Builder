<?php
/**
 * Shared helper functions for the homepage builder.
 * This file is a loader — all functions live in the focused files below.
 */

require_once __DIR__ . '/progress.php';
require_once __DIR__ . '/static_build.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/page_starters.php';
require_once __DIR__ . '/shortcodes.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/media_lib.php';
require_once __DIR__ . '/css_critical.php';
require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/blocks.php';
require_once __DIR__ . '/layout_variations.php';
require_once __DIR__ . '/editor.php';
require_once __DIR__ . '/models.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/agencies.php';
require_once __DIR__ . '/stripe_client.php';
require_once __DIR__ . '/niche_library.php';
require_once __DIR__ . '/pluscities_niche_library.php';
require_once __DIR__ . '/../admin/infra/lib/pluscities_db.php';
require_once __DIR__ . '/../admin/infra/lib/http.php';
require_once __DIR__ . '/../admin/infra/lib/census.php';
// keywords.php (DataForSEO creds/client) + serp.php (SERP search) — needed by
// pluscities_research_city_topic()'s source-finder (pluscities_research.php).
require_once __DIR__ . '/../admin/infra/lib/keywords.php';
require_once __DIR__ . '/../admin/infra/lib/serp.php';
require_once __DIR__ . '/anthropic.php';
require_once __DIR__ . '/pluscities_color_detect.php';
require_once __DIR__ . '/pluscities_research.php';
require_once __DIR__ . '/pluscities_visual_registry.php';
require_once __DIR__ . '/pluscities_area_map.php';
// pluscities_data_chart.php (the old bespoke Housing Snapshot, Census stat
// tiles) retired 2026-12-05 — housing content now reuses the climate chart
// engine below (homes_by_decade), one mechanism for every data-driven
// chart instead of two. See docs/pluscities-block-library-redesign.md.
require_once __DIR__ . '/pluscities_climate_chart.php';
require_once __DIR__ . '/pluscities_soil_snapshot.php';
require_once __DIR__ . '/pluscities_driver_library.php';
require_once __DIR__ . '/pluscities_city_info.php';
require_once __DIR__ . '/pluscities_images.php';
require_once __DIR__ . '/pluscities_writer.php';
require_once __DIR__ . '/pluscities_validator.php';
require_once __DIR__ . '/pluscities_concurrency.php';
require_once __DIR__ . '/pluscities_lifecycle.php';
require_once __DIR__ . '/pluscities_users.php';
require_once __DIR__ . '/pluscities_schema.php';
require_once __DIR__ . '/pluscities_seo_head.php';
require_once __DIR__ . '/pluscities_engagement.php';
require_once __DIR__ . '/pluscities_block_catalog.php';
require_once __DIR__ . '/google_search_console.php';
require_once __DIR__ . '/seo-editor.php';
require_once __DIR__ . '/scripts.php';
require_once __DIR__ . '/hooks.php';
require_once __DIR__ . '/plugins.php';
require_once __DIR__ . '/ai.php';

// Auto-load all plugins. Each plugins/{id}/plugin.php calls register_plugin()
// and add_hook() to attach to the system.
foreach (glob(BASE_DIR . '/plugins/*/plugin.php') as $_pluginFile) {
    require_once $_pluginFile;
}
unset($_pluginFile);
