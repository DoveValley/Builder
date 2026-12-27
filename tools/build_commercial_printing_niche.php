<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$nicheId = 'commercial-printing';
$niche = pluscities_niche_load($nicheId) ?? pluscities_niche_defaults();

$niche['family_id'] = 'professional-services';
$niche['label'] = 'Commercial Printing';
$niche['schema_subtype'] = 'LocalBusiness';
$niche['service_noun'] = 'commercial printing services';
$niche['local_angle'] = 'Fast, accurate turnaround for businesses that need brochures, catalogs, direct mail, or publications printed right and delivered on schedule.';
$niche['seasonal_calendar'] = 'Direct mail and catalog volume typically rises ahead of major holiday retail seasons and at fiscal year-end business-reporting cycles; brochure and flyer demand is steadier year-round, driven by trade shows and ongoing marketing campaigns rather than a single season.';
$niche['compliance_preset_override'] = 'printing';
$niche['radius_minutes_override'] = null;
$niche['wants_soil_snapshot'] = false;
$niche['climate_chart_ids'] = [];
$niche['climate_chart_service_captions'] = [];
$niche['research_topics'] = [];
$niche['custom_research_fields'] = [];
$niche['approved_sources_extra'] = ['usps.com'];

$existingBySlug = [];
foreach (($niche['services'] ?? []) as $s) {
    $existingBySlug[$s['slug']] = $s;
}
function carry_photo(array $existingBySlug, string $slug): ?array
{
    return $existingBySlug[$slug]['photo'] ?? null;
}

$niche['cited_expert_guidance_default_topic'] = 'print_quality_standards';
$niche['niche_research_topic_catalog'] = [
    'print_quality_standards' => [
        'query' => 'printing industry production quality standards guidance',
        'claim_hint' => 'What do recognized industry or government sources say about print quality, color accuracy, or production standards for commercial printing?',
    ],
    'direct_mail_regulations' => [
        'query' => 'usps.com direct mail bulk mail preparation requirements guidance',
        'claim_hint' => 'What does the USPS (a federal authority) require or recommend for preparing and mailing direct mail or bulk mail?',
    ],
    'cost_factors' => [
        'query' => 'commercial printing cost factors pricing run size paper stock',
        'claim_hint' => 'What factors (paper stock, run size, color, finishing) typically affect pricing for a commercial print job?',
    ],
];
$niche['cited_expert_guidance_topics'] = [
    'direct-mail-printing' => 'direct_mail_regulations',
];

$niche['services'] = [
    [
        'slug' => 'commercial-printing',
        'label' => 'Commercial Printing',
        'primary_keyword' => 'commercial printing services',
        'primary_keyword_data' => $existingBySlug['commercial-printing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['commercial printer', 'commercial printing company', 'local print shop', 'printing company near me'],
        'main' => true,
        'photo' => carry_photo($existingBySlug, 'commercial-printing'),
    ],
    [
        'slug' => 'brochure-printing',
        'label' => 'Brochure Printing',
        'primary_keyword' => 'brochure printing services',
        'primary_keyword_data' => $existingBySlug['brochure-printing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['tri-fold brochure printing', 'brochure printing near me', 'marketing brochure printing'],
        'photo' => carry_photo($existingBySlug, 'brochure-printing'),
    ],
    [
        'slug' => 'flyer-printing',
        'label' => 'Flyer Printing',
        'primary_keyword' => 'flyer printing',
        'primary_keyword_data' => $existingBySlug['flyer-printing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['flyer printing near me', 'same day flyer printing', 'bulk flyer printing'],
        'photo' => carry_photo($existingBySlug, 'flyer-printing'),
    ],
    [
        'slug' => 'catalog-printing',
        'label' => 'Catalog Printing',
        'primary_keyword' => 'catalog printing',
        'primary_keyword_data' => $existingBySlug['catalog-printing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['catalog printing services', 'product catalog printing', 'catalog printing company'],
        'photo' => carry_photo($existingBySlug, 'catalog-printing'),
    ],
    [
        'slug' => 'direct-mail-printing',
        'label' => 'Direct Mail Printing',
        'primary_keyword' => 'direct mail services',
        'primary_keyword_data' => $existingBySlug['direct-mail-printing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['direct mail printing', 'direct mail printing services', 'direct mail marketing printing'],
        'photo' => carry_photo($existingBySlug, 'direct-mail-printing'),
    ],
    [
        'slug' => 'magazine-printing',
        'label' => 'Magazine & Publication Printing',
        'primary_keyword' => 'magazine printing services',
        'primary_keyword_data' => $existingBySlug['magazine-printing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['magazine printer', 'publication printing', 'booklet printing'],
        'photo' => carry_photo($existingBySlug, 'magazine-printing'),
    ],
    [
        'slug' => 'bindery-finishing',
        'label' => 'Bindery & Finishing',
        'primary_keyword' => 'bindery services',
        'primary_keyword_data' => $existingBySlug['bindery-finishing']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['print finishing services', 'saddle stitch binding', 'perfect binding services'],
        'photo' => carry_photo($existingBySlug, 'bindery-finishing'),
    ],
];

$check = pluscities_niche_validate_main_service($niche['services']);
if (!empty($check['errors'])) {
    fwrite(STDERR, "Main-service validation failed: " . implode('; ', $check['errors']) . "\n");
    exit(1);
}

$niche['niche_table'] = [
    'title' => 'Typical Turnaround & Minimum Order by Print Type',
    'columns' => ['Print Type', 'Typical Turnaround', 'Typical Minimum Order'],
    'rows' => [
        ['Flyers', '1-3 business days for standard stock', 'Often as low as 25-50 pieces'],
        ['Brochures', '3-5 business days, longer with folding or special finishing', 'Typically 100-250 pieces'],
        ['Catalogs', '5-10 business days depending on page count', 'Usually 250+ pieces due to binding setup'],
        ['Direct Mail', '5-7 business days plus mail-prep and list processing time', 'Varies by list size, often 500+ pieces for cost efficiency'],
        ['Magazines & Publications', '7-14 business days depending on binding method', 'Usually several hundred copies due to press setup'],
        ['Bindery & Finishing Only', '1-3 business days as an add-on to an existing job', 'No separate minimum -- tied to the print job itself'],
    ],
    'source_topic' => null,
];

$niche['trust_bar_items'] = [
    'Accurate Proofing on Every Job',
    'In-House Bindery & Mailing',
    'Offset & Digital Press Capability',
    'Local, Responsive Service',
];

// Safety Toolkit is a home-trades-shaped concept ("verify this provider before
// you hire them") that doesn't map cleanly onto a print-order business the
// same way it doesn't map onto a law firm (see docs/pluscities-building-a-
// niche-blueprint.md's own "questionable fit" note for `legal`) -- left empty
// rather than forcing a reach for 5 cards that don't mean anything here.
$niche['safety_toolkit_items'] = [];

pluscities_niche_save($nicheId, $niche);

echo "Saved '$nicheId'. Services: " . implode(', ', array_column($niche['services'], 'slug')) . "\n";

$resolved = pluscities_niche_resolved($nicheId);
$checklist = pluscities_niche_build_checklist($resolved);
foreach ($checklist as $item) {
    echo "[{$item['status']}] {$item['label']}: {$item['detail']}\n";
}
