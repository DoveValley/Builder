<?php
if (PHP_SAPI !== 'cli') { exit(2); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/wp_builder.php';

$domain = 'apexdentalinstitute.com';

$services = implode("\n", [
    'Dental Implants | A permanent, natural-looking replacement for a missing tooth, with a titanium post that fuses to the jawbone for a stable, long-term result.',
    'All-on-4 Dental Implants | A full arch of replacement teeth supported by as few as four implants per jaw, restoring a full smile without a removable denture.',
    'Implant-Supported Dentures | A denture that snaps securely onto dental implants, ending the slipping and discomfort of a traditional removable denture.',
    'Emergency Dental Care | Same-week care for a broken tooth, lost filling, or sudden toothache, so a dental emergency does not have to mean a long wait.',
]);

$whyUs = implode("\n", [
    'Experienced Implant & Restorative Dentists | Every patient is seen by a dentist experienced in implant and restorative procedures, not just general cleanings.',
    'Modern 3D Imaging & Planning | Treatment is planned using modern imaging, so you know what to expect before any procedure begins.',
    'Flexible Financing Available | Payment plans and financing options are available, so cost does not have to be the reason you wait.',
]);

$commonProblems = implode("\n", [
    'Missing or Failing Tooth | A missing tooth does more than affect your smile -- the surrounding teeth can shift and the jawbone beneath it can begin to shrink over time. A dental implant replaces both the root and the crown, stopping that process before it starts.',
    'Loose or Uncomfortable Dentures | Traditional dentures can slip, click, or rub sore spots, especially after the jawbone has changed shape over the years. Implant-supported dentures anchor securely in place, restoring confidence when eating and speaking.',
    'Sudden Tooth Pain or a Broken Tooth | A cracked tooth or sudden toothache rarely waits for a convenient time. Same-week emergency appointments mean you are not stuck waiting in pain.',
]);

$faqs = implode("\n", [
    'Do dental implants hurt? | Most patients report the procedure itself is far more comfortable than they expected, with local anesthesia and sedation options available. Some mild soreness during healing is normal and typically manageable with over-the-counter pain relief.',
    'How long do dental implants last? | With proper care, a dental implant can last 15 years or longer, and many last a lifetime. Regular checkups and good oral hygiene are the biggest factors in how long it lasts.',
    'Am I a candidate for All-on-4 implants? | Candidacy depends on your bone density and overall oral health, which is why a consultation and imaging are the first step rather than a one-size-fits-all answer.',
    'Will my dental insurance cover implants? | Coverage varies widely by plan and procedure. We will help you understand your specific coverage and financing options before any treatment begins.',
]);

$serviceAreaCities = implode("\n", [
    'Raleigh', 'Durham', 'Cary', 'Apex', 'Chapel Hill', 'Wake Forest', 'Garner', 'Holly Springs', 'Morrisville',
]);

$aboutExtra = 'Apex Dental Institute focuses specifically on tooth replacement and restoration -- dental implants, '
    . 'All-on-4 full-arch restoration, and implant-supported dentures -- rather than treating it as one service among '
    . 'many. That focus means more experience with the specific imaging, planning, and placement techniques these '
    . 'procedures require.';

$heroIntro = 'The Raleigh-Durham Triangle is one of the fastest-growing metro areas in the country, adding new '
    . 'residents every year who are looking for a dentist they can trust close to home. Many arrive with dental work '
    . "they've put off, a missing tooth they've lived with for years, or a cracked tooth that finally needs real "
    . 'attention -- and are often surprised at how comfortable and efficient modern implants, All-on-4 full-arch '
    . 'restoration, and implant-supported dentures can be.';

$rawInput = [
    'business_name' => 'Apex Dental Institute',
    'niche' => 'Dental Implants',
    'phone' => '555-0100', // placeholder -- needs a real (ideally CTM-tracked) number before go-live
    'city' => 'Raleigh',
    'state' => 'NC',
    'tagline' => 'Serving the Raleigh-Durham Triangle',
    'hero_headline' => 'Dental Implants & Full-Arch Restoration in the Raleigh-Durham Triangle',
    'hero_intro' => $heroIntro,
    'services' => $services,
    'why_us_points' => $whyUs,
    'service_area_region' => 'The Raleigh-Durham Triangle, including Cary, Apex, Chapel Hill, Wake Forest, Garner, Holly Springs, and Morrisville',
    'service_area_cities' => $serviceAreaCities,
    'service_area_link' => '/service-area/', // ties to the paired PlusCities client's pages once built
    'common_problems' => $commonProblems,
    'faqs' => $faqs,
    'about_extra' => $aboutExtra,
    'primary_color' => '#163a4d',
    'accent_color' => '#2f9e82',
];

$result = wpb_create_site('local-business', $domain, $rawInput, []);
echo $result['ok'] ? "OK: {$result['message']}\n" : "FAILED: {$result['message']}\n";
