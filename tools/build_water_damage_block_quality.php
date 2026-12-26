<?php
/**
 * One-off content pass bringing water-damage-restoration's editorial
 * curation in line with septic-services (the platform's best niche) — see
 * docs/pluscities-system-reference.md's 2026-12-26 update and the Niche
 * Library audit it describes. Two fields with no admin-panel form for
 * EITHER niche (confirmed: pluscities_niches_save.php's save_niche never
 * writes climate_chart_service_captions or cited_expert_guidance_topics/
 * _topic_catalog) — script/direct-write is the established pattern, same as
 * tools/build_high_value_dental_niche.php.
 *
 * Climate charts cut from 7 to the 3 with a genuine per-service story
 * (freeze_days, heavy_rain_days, flood_decades); captions only written where
 * the tie is real, not forced onto all 11 services for all 3 charts — a
 * caption is optional at render time (pluscities_render_climate_chart()),
 * so skipping a weak pairing just means that chart shows without a caption
 * for that service, not a broken page.
 *
 * cited_expert_guidance: water-damage-restoration had a catalog with only
 * ONE topic (mold_prevention) and NO cited_expert_guidance_topics map at
 * all, meaning every single one of its 11 services was silently falling
 * back to the mold-prevention citation via cited_expert_guidance_default_
 * topic (includes/pluscities_writer.php:434-436) — fire-damage-restoration's
 * page was citing EPA mold guidance. Fixed with a real per-service map
 * across 5 topics, same shape as septic's cited_expert_guidance_topics.
 */
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$nicheId = 'water-damage-restoration';
$niche = pluscities_niche_load($nicheId);
if (!$niche) { fwrite(STDERR, "Niche not found.\n"); exit(1); }

// --- Climate charts: 7 -> 3, each with a genuine per-service story ---
$niche['climate_chart_ids'] = ['freeze_days', 'heavy_rain_days', 'flood_decades'];

$niche['climate_chart_service_captions'] = [
    'freeze_days' => [
        'water-damage-restoration'  => 'A hard freeze is one of the most common triggers for sudden water damage — a frozen supply line or fitting can split without warning the moment it thaws, often while no one is home to catch it early.',
        'fire-damage-restoration'   => "Freeze days don't cause fires directly, but they do raise the odds of one indirectly — more space heaters and heating systems running hard through the coldest stretch of the year, often unattended overnight.",
        'smoke-damage-cleaning'     => 'The same cold-weather heater and fireplace use that raises fire risk also raises smoke-damage risk — more days a heating appliance runs, more days smoke residue can spread through a home\'s HVAC system.',
        'mold-remediation'          => 'A freeze followed by a thaw is a classic setup for hidden water intrusion — and mold needs only 24-48 hours of dampness in a wall cavity to start growing, often before anyone notices a problem.',
        'sewage-cleanup'            => "Frozen ground movement can crack or shift an aging sewer lateral, and the backup it causes often isn't discovered until well after the ground has thawed.",
        'basement-waterproofing'    => 'Repeated freeze-thaw cycles are one of the main ways small cracks in a foundation wall widen over time, turning a dry basement into one that lets water in with the next heavy rain.',
        'storm-damage-restoration'  => 'A winter storm that drops freezing rain or ice is its own category of storm damage — ice-loaded tree limbs and roofing are a real local risk during the coldest stretch of the year.',
        'burst-pipe-cleanup'        => 'This is the single biggest reason burst pipes happen — water expands as it freezes, and an unprotected pipe in an exterior wall or crawl space is the most common point of failure.',
        'water-damage-inspection'   => 'An inspection timed before the hardest freeze days of the year can catch an unprotected pipe or an insulation gap before it becomes an emergency call.',
        'toilet-overflow-cleanup'   => 'Frozen or partially blocked vent stacks and lines are a less obvious cause of toilet backups during the coldest stretch of the year.',
        'crawl-space-encapsulation' => 'An unencapsulated crawl space gives cold air direct access to the pipes running through it — sealing that space off is one of the most effective ways to prevent a freeze-related burst.',
    ],
    'heavy_rain_days' => [
        'water-damage-restoration'  => 'Heavy rain is one of the most common real-world triggers for a water damage call — a roof, window, or foundation that was barely holding on often fails during the heaviest rain events of the year.',
        'mold-remediation'          => "Heavy rain is the single biggest driver of the hidden moisture that leads to mold — a roof or foundation leak often isn't obvious until mold has already started.",
        'sewage-cleanup'            => 'Heavy rain can overwhelm a municipal or septic system faster than it can drain, which is one of the most common real causes of a sewage backup into a home.',
        'basement-waterproofing'    => 'This is the exact condition a basement waterproofing system is built to handle — the heaviest rain days of the year are the real stress test for any existing or new system.',
        'storm-damage-restoration'  => 'Heavy rain days are effectively a proxy for storm frequency in this area — more of them generally means more real storm-damage risk to a roof, siding, or windows.',
        'burst-pipe-cleanup'        => 'Less of a direct cause than a hard freeze, but saturated ground during a heavy rain stretch can shift or stress a buried supply line enough to start a leak.',
        'water-damage-inspection'   => 'An inspection after a heavy rain stretch shows how a home actually performs under real stress, not just on a dry day.',
        'toilet-overflow-cleanup'   => "Heavy rain can raise groundwater and strain a home's drain line faster than it can clear, making a backup more likely right after the heaviest rain days.",
        'crawl-space-encapsulation' => 'Heavy rain is the most common way water finds its way into an unencapsulated crawl space — the standing water and humidity it creates are exactly what a vapor barrier is built to stop.',
    ],
    'flood_decades' => [
        'water-damage-restoration'  => "A home's real flood history over the decades is one of the clearest signals of its actual water-damage risk — more telling than any single year's weather.",
        'mold-remediation'          => 'An area with a real history of flooding also has a real history of the widespread mold problems that follow a flood — this is long-run risk, not a one-time event.',
        'sewage-cleanup'            => "A neighborhood's flood history often tracks its sewage-backup history too — the same storms that flood a street can overwhelm the sewer lines underneath it.",
        'basement-waterproofing'    => 'This is the single most relevant data point for whether a basement needs real waterproofing — a home in an area with a real flood history is a home that will see water again.',
        'storm-damage-restoration'  => "An area's real flood history is the clearest long-run evidence of how much storm risk it actually carries, beyond what any one season suggests.",
        'water-damage-inspection'   => "A home's flood history is exactly the kind of long-run risk an inspection is meant to catch before it becomes an emergency.",
        'crawl-space-encapsulation' => 'A crawl space in an area with a real flood history is a crawl space that will take on water again without a real vapor barrier in place.',
    ],
];

// --- cited_expert_guidance: 1 topic (and no per-service map at all, meaning
// every service was silently citing mold-prevention guidance) -> 5 topics,
// each mapped to the services it's actually true for ---
$niche['cited_expert_guidance_topic_catalog'] = [
    'water_damage_restoration_standard' => [
        'query' => 'IICRC S500 water damage restoration standard guidance',
        'claim_hint' => 'What does a recognized industry standard (e.g. the IICRC S500) recommend or require for inspecting, drying, and restoring a water-damaged structure?',
    ],
    'fire_smoke_restoration_guidance' => [
        'query' => 'IICRC fire and smoke damage restoration guidance NFPA',
        'claim_hint' => 'What does a recognized authority (e.g. the IICRC or NFPA) recommend regarding the safe cleanup and restoration of fire or smoke damage?',
    ],
    'sewage_biohazard_cleanup_guidance' => [
        'query' => 'EPA IICRC S540 sewage biohazard cleanup guidance',
        'claim_hint' => 'What does a recognized authority (e.g. the EPA or the IICRC S540 standard) recommend for safely cleaning up sewage or category 3 contaminated water?',
    ],
    'storm_flood_preparedness_guidance' => [
        'query' => 'FEMA NOAA storm flood damage preparedness guidance homeowners',
        'claim_hint' => 'What does a recognized authority (e.g. FEMA or NOAA) recommend to homeowners regarding storm or flood damage preparedness and response?',
    ],
    'mold_prevention' => [
        'query' => 'EPA mold prevention moisture control after water damage',
        'claim_hint' => 'What does a recognized authority (e.g. the EPA) recommend for preventing mold growth after water damage or flooding?',
    ],
];
$niche['cited_expert_guidance_default_topic'] = 'water_damage_restoration_standard';
$niche['cited_expert_guidance_topics'] = [
    'water-damage-restoration'  => 'water_damage_restoration_standard',
    'burst-pipe-cleanup'        => 'water_damage_restoration_standard',
    'water-damage-inspection'   => 'water_damage_restoration_standard',
    'toilet-overflow-cleanup'   => 'water_damage_restoration_standard',
    'fire-damage-restoration'   => 'fire_smoke_restoration_guidance',
    'smoke-damage-cleaning'     => 'fire_smoke_restoration_guidance',
    'sewage-cleanup'            => 'sewage_biohazard_cleanup_guidance',
    'storm-damage-restoration'  => 'storm_flood_preparedness_guidance',
    'basement-waterproofing'    => 'storm_flood_preparedness_guidance',
    'crawl-space-encapsulation' => 'storm_flood_preparedness_guidance',
    'mold-remediation'          => 'mold_prevention',
];

pluscities_niche_save($nicheId, $niche);
echo "Saved water-damage-restoration: 3 climate charts with captions, 5 authority topics mapped across 11 services.\n";
