<?php
/**
 * includes/pluscities_visual_registry.php — the single registry every
 * anchor-based "visual" (Housing Snapshot chart, Climate Chart, Soil &
 * Foundation Snapshot, and any future one) registers itself into, instead
 * of being hand-wired into pluscities_render_page_visuals()'s switch
 * statements and a separate $visualAnchors map that duplicated the same
 * key->block_type mapping a second time. Modeled on Site Factory's
 * plugins/image-data-chart/plugin.php register_plugin() pattern — adding a
 * 4th visual means writing its own ensure()/render() file and calling
 * pluscities_register_visual() at the bottom of it, not touching this file
 * or pluscities_driver_library.php.
 *
 * Scope note: this is only for the 3 visuals anchored to a specific
 * pickable block type — each one renders whenever its anchor block is on
 * the page (no further gating; the 2026-12-05 driver-plan ranking/capping
 * that used to sit in front of this was retired, see pluscities_driver_
 * library.php's docblock). Area Map and City Info are a different
 * category — always-on city furniture called directly from the page
 * renderer, not anchor-gated at all — so they don't belong in this
 * registry; there's no switch-statement duplication to fix for those two.
 *
 * Every render callable takes the SAME four arguments (string $city_id,
 * string $niche_id, string $service_key, array $client) regardless of what
 * the underlying piece actually needs — a uniform call signature is what
 * lets the dispatcher in pluscities_render_page_visuals() stay a generic
 * loop instead of a switch; a visual that doesn't need $service_key or
 * $client just ignores them.
 *
 * Registry entry shape:
 *   'anchor'        block_type this visual renders at for a drivers-
 *                   equipped service (required)
 *   'legacy_anchor' only set when a visual's pre-drivers anchor differs
 *                   from its current one (optional)
 *   'render'        callable(city_id, niche_id, service_key, client): string
 */

/** Real storage — a static local array returned by reference so both
 *  functions below share the same instance for the life of the request. */
function &pluscities_visual_registry_store(): array
{
    static $registry = [];
    return $registry;
}

/** Called once, at the bottom of each visual's own file — never from here,
 *  so this file never needs to know what visuals exist. */
function pluscities_register_visual(string $key, array $def): void
{
    $store = &pluscities_visual_registry_store();
    $store[$key] = $def;
}

function pluscities_visual_registry(): array
{
    return pluscities_visual_registry_store();
}
