<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$nicheId = 'dental-practice';
$niche = pluscities_niche_load($nicheId);
if (!$niche) {
    fwrite(STDERR, "Niche '$nicheId' not found.\n");
    exit(1);
}

$existingBySlug = [];
foreach ($niche['services'] as $s) {
    $existingBySlug[$s['slug']] = $s;
}

function carry_photo(array $existingBySlug, string $slug): ?array
{
    return $existingBySlug[$slug]['photo'] ?? null;
}

$niche['label'] = 'High-Value Dental (Implants, Emergency, Dentures)';
$niche['service_noun'] = 'implant and restorative dental care';
$niche['local_angle'] = 'Same-week consultations for new implant and emergency patients in the area.';
$niche['seasonal_calendar'] = 'Year-end insurance-maximum resets and FSA/HSA spend-downs (Nov-Dec) often drive timing decisions for larger elective procedures like implants and all-on-4; emergency dental demand is not seasonal.';

$niche['cited_expert_guidance_default_topic'] = 'dental_implant_guidance';
$niche['cited_expert_guidance_topic_catalog'] = [
    'dental_implant_guidance' => [
        'query' => 'ADA American Dental Association dental implant guidance recommendation',
        'claim_hint' => 'What does a recognized authority (e.g. the ADA) say about dental implants as a tooth-replacement option — safety, candidacy, or best practice?',
    ],
    'oral_health_guidance' => [
        'query' => 'CDC oral health care guidance recommendation',
        'claim_hint' => 'What does a recognized authority (e.g. the CDC) recommend regarding oral health and regular dental care?',
    ],
];

$niche['services'] = [
    [
        'slug' => 'dental-implants',
        'label' => 'Dental Implants',
        'primary_keyword' => 'dental implants',
        'primary_keyword_data' => $existingBySlug['dental-implants']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['dental implant dentist', 'affordable dental implants', 'same day dental implants', 'single tooth implant', 'best dental implants near me'],
        'main' => true,
        'photo' => carry_photo($existingBySlug, 'dental-implants'),
    ],
    [
        'slug' => 'all-on-4-dental-implants',
        'label' => 'All-on-4 Dental Implants',
        'primary_keyword' => 'all on 4 dental implants',
        'primary_keyword_data' => $existingBySlug['all-on-4-dental-implants']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['all on 4 dentures', 'full mouth dental implants', 'full arch implants', 'all on 4 cost'],
        'photo' => carry_photo($existingBySlug, 'all-on-4-dental-implants'),
    ],
    [
        'slug' => 'implant-supported-dentures',
        'label' => 'Implant-Supported Dentures',
        'primary_keyword' => 'implant supported dentures',
        'primary_keyword_data' => $existingBySlug['implant-supported-dentures']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['snap-in dentures', 'implant dentures', 'permanent dentures', 'overdenture'],
        'photo' => carry_photo($existingBySlug, 'implant-supported-dentures'),
    ],
    [
        'slug' => 'emergency-dental',
        'label' => 'Emergency Dental Care',
        'primary_keyword' => 'emergency dentist',
        'primary_keyword_data' => $existingBySlug['emergency-dental']['primary_keyword_data'] ?? null,
        'secondary_keywords' => ['emergency tooth extraction', 'same day emergency dentist', 'dental emergency near me', 'broken tooth repair'],
        'photo' => carry_photo($existingBySlug, 'emergency-dental'),
    ],
];

$check = pluscities_niche_validate_main_service($niche['services']);
if (!empty($check['errors'])) {
    fwrite(STDERR, "Main-service validation failed: " . implode('; ', $check['errors']) . "\n");
    exit(1);
}

$niche['niche_table'] = [
    'title' => 'Tooth Replacement & Restoration Options Compared',
    'columns' => ['Treatment', 'Typical Longevity', 'Recovery / Downtime'],
    'rows' => [
        ['Single-Tooth Dental Implant', 'Can last 15+ years, often decades, with proper care', 'Mild soreness for a few days; full bone integration takes several months'],
        ['All-on-4 Full-Arch Implants', 'Long-term, often decades, with routine maintenance', 'Days to roughly two weeks of swelling and soreness during initial healing'],
        ['Implant-Supported / Snap-In Dentures', 'Typically 10+ years before a reline or replacement is needed', 'A short adjustment period, typically days to a few weeks, while learning to wear them'],
        ['Emergency Dental Care', 'Addresses an urgent, acute problem rather than a long-term restoration', 'Varies by issue, from same-day relief for a toothache to a longer recovery after an extraction'],
    ],
    'source_topic' => null,
];

$niche['trust_bar_items'] = [
    'Board-Certified Implant & Restorative Dentists',
    'Advanced 3D Imaging & Guided Implant Surgery',
    'Sedation Options Available',
    'Flexible Financing Available',
];

$niche['safety_toolkit_items'] = [
    [
        'id' => 'ada',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>',
        'heading' => 'American Dental Association',
        'text' => 'The national professional association for dentists, setting real clinical and ethical standards for the field.',
        'btn_text' => 'Find a Dentist',
        'link' => 'https://www.ada.org/',
    ],
    [
        'id' => 'aaid',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>',
        'heading' => 'American Academy of Implant Dentistry',
        'text' => 'A real credentialing and education body specifically for dental implant practice -- a relevant credential to ask about before an implant procedure.',
        'btn_text' => 'Learn More',
        'link' => 'https://www.aaid.com/',
    ],
    [
        'id' => 'icoi',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l2.4 7.4H22l-6 4.4 2.3 7.2L12 16.6l-6.3 4.4 2.3-7.2-6-4.4h7.6z"/></svg>',
        'heading' => 'International Congress of Oral Implantologists',
        'text' => 'A real professional organization specifically for implant dentistry, offering its own fellowship and diplomate credentials.',
        'btn_text' => 'Visit ICOI',
        'link' => 'https://www.icoi.org/',
    ],
    [
        'id' => 'aaoms',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18"/></svg>',
        'heading' => 'American Association of Oral and Maxillofacial Surgeons',
        'text' => 'The real professional association for oral surgeons -- relevant for full-arch or more involved implant and extraction cases.',
        'btn_text' => 'Visit AAOMS',
        'link' => 'https://www.aaoms.org/',
    ],
    [
        'id' => 'healthgrades',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.6l-1-1a5.5 5.5 0 0 0-7.8 7.8l1 1L12 21l7.8-7.6 1-1a5.5 5.5 0 0 0 0-7.8z"/></svg>',
        'heading' => 'Healthgrades',
        'text' => 'A real platform for verified patient reviews and provider backgrounds -- a genuine way to check a dentist out before booking.',
        'btn_text' => 'Read Reviews',
        'link' => 'https://www.healthgrades.com/',
    ],
];

pluscities_niche_save($nicheId, $niche);

echo "Saved '$nicheId'. Services: " . implode(', ', array_column($niche['services'], 'slug')) . "\n";

$resolved = pluscities_niche_resolved($nicheId);
$checklist = pluscities_niche_build_checklist($resolved);
foreach ($checklist as $item) {
    echo "[{$item['status']}] {$item['label']}: {$item['detail']}\n";
}
