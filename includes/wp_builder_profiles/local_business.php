<?php
/**
 * includes/wp_builder_profiles/local_business.php — the original WP Builder
 * recipe: a plain 5-page local-service-business site (Home/About/Services/
 * Testimonials/Contact). Extracted unchanged from the pre-profile
 * includes/wp_builder.php so this refactor produces byte-identical sites —
 * every block body below is the same code that was already live.
 */

const WPB_LB = 'local-business';

function wpb_lb_default_services(string $niche): array
{
    $n = ucwords($niche);
    return [
        "General $n Services",
        "Emergency $n Service",
        "Residential $n",
        "Commercial $n",
    ];
}

function wpb_lb_default_testimonials(array $d): array
{
    $biz = $d['business_name'];
    $city = $d['city'];
    return [
        ['quote' => "$biz did great work and explained everything clearly before they started.", 'name' => 'Sample Customer', 'city' => $city],
        ['quote' => "Showed up on time, fair price, no surprises on the invoice. Would call them again.", 'name' => 'Sample Customer', 'city' => $city],
        ['quote' => "Everyone we've dealt with at $biz has been professional and easy to reach.", 'name' => 'Sample Customer', 'city' => $city],
    ];
}

/** The 3 "why us" points shown unless the why_us_points field overrides them — kept as the
 * fallback for any niche that doesn't bother filling that field in, same as default_services/
 * default_testimonials above. */
function wpb_lb_default_why_us(): array
{
    return [
        ['title' => 'Licensed & Insured', 'body' => "Every provider we connect you with is fully licensed, insured, and background-checked."],
        ['title' => 'Fast Response', 'body' => "We answer the phone and get back to you quickly, not days later."],
        ['title' => 'Upfront Pricing', 'body' => "You'll know the price before any work starts. No surprises on the invoice."],
    ];
}

/** Parses the inputs collected from the form into the normalized shape every block/seo/site_options callback expects. */
function wpb_lb_normalize(array $post): array
{
    $d = [];
    foreach (['business_name', 'niche', 'phone', 'city', 'state', 'primary_color', 'accent_color', 'tagline', 'email', 'services', 'testimonials', 'why_us_points', 'service_area_region', 'service_area_cities', 'service_area_link', 'common_problems', 'faqs', 'hero_intro', 'blog_posts', 'about_extra', 'logo_icon', 'hero_headline'] as $key) {
        $d[$key] = trim((string) ($post[$key] ?? ''));
    }
    if ($d['tagline'] === '') {
        $d['tagline'] = 'Serving ' . $d['city'] . ' and the surrounding area';
    }
    // Mirrors the tagline's own fallback above — same "{city}, {state} and
    // the surrounding area" wording every site already shows today, so a
    // site that never fills this field in looks byte-identical to before
    // this feature existed. Cities/Link stay blank (no silent default) so
    // wpb_lb_block_service_areas() can tell "not set up yet" from "set,
    // just no cities listed" and hide the whole section accordingly.
    if ($d['service_area_region'] === '') {
        $d['service_area_region'] = $d['city'] . ', ' . $d['state'] . ' and the surrounding area';
    }
    if ($d['email'] === '') {
        $d['email'] = 'info@' . wpb_slug($d['business_name']) . '.com';
    }
    // Normalizes a plain-digit phone (e.g. synced from a PlusCities hub that stores it without
    // dashes) to "NNN-NNN-NNNN" everywhere this field is read — hero CTA, header/footer, Contact
    // page, schema telephone, site_options — one fix point instead of one per call site.
    $d['phone'] = wpb_format_phone($d['phone']);
    // One service per line now (was comma-separated) so a real description can
    // follow a "|", same line-based pattern testimonials already used below —
    // a plain comma list still works fine as long as nobody's description
    // itself contains a "|". A line with no "|" falls back to the generic
    // boilerplate sentence wpb_lb_block_services_grid() always used to
    // generate for every niche; this is purely additive.
    //
    // The comma->newline fallback below is ONLY for the old plain-comma-list
    // format (names only, no descriptions) — applying it unconditionally was
    // a real bug: any "Name | description" line whose description itself
    // contained a comma got shredded into several bogus extra "services"
    // with empty descriptions (found live on demo-insurance-agency.q111.xyz,
    // 2026-12-08 — "Home Insurance | Protect your house ... against fire,
    // storm damage, theft, and liability, ..." became 5 separate services).
    // Any "|" anywhere in the field means the new per-line format is in use,
    // so commas must be left alone.
    if ($d['services'] !== '') {
        $raw = str_contains($d['services'], '|') ? $d['services'] : str_replace(',', "\n", $d['services']);
        $parsed = [];
        foreach (array_filter(array_map('trim', explode("\n", $raw))) as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if ($parts[0] ?? '') $parsed[] = ['name' => $parts[0], 'description' => $parts[1] ?? ''];
        }
        $d['services_list'] = $parsed;
    } else {
        $d['services_list'] = array_map(fn($n) => ['name' => $n, 'description' => ''], wpb_lb_default_services($d['niche']));
    }

    if ($d['testimonials'] !== '') {
        $lines = array_filter(array_map('trim', explode("\n", $d['testimonials'])));
        $parsed = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line));
            if ($parts[0] ?? '') {
                $parsed[] = ['quote' => $parts[0], 'name' => $parts[1] ?? 'Customer', 'city' => $parts[2] ?? $d['city']];
            }
        }
        $d['testimonials_list'] = $parsed ?: wpb_lb_default_testimonials($d);
    } else {
        $d['testimonials_list'] = wpb_lb_default_testimonials($d);
    }

    // "Title | Description" per line, same line-based pattern as above —
    // blank = the 3 generic contractor-flavored points every niche got before
    // this field existed (home-trades-appropriate, but a real mismatch for
    // e.g. a med spa or law firm, found 2026-11-26 trying to build one).
    if ($d['why_us_points'] !== '') {
        $lines = array_filter(array_map('trim', explode("\n", $d['why_us_points'])));
        $parsed = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if ($parts[0] ?? '') $parsed[] = ['title' => $parts[0], 'body' => $parts[1] ?? ''];
        }
        $d['why_us_points_list'] = $parsed ?: wpb_lb_default_why_us();
    } else {
        $d['why_us_points_list'] = wpb_lb_default_why_us();
    }

    // "Symptom | Explanation" per line — unlike services/why-us-points, blank
    // stays an empty list rather than falling back to generic boilerplate:
    // a made-up "common problem" would be a real false claim about what this
    // specific business sees, not just generic filler. The whole block hides
    // itself when this list is empty (see wpb_lb_block_common_problems()).
    if ($d['common_problems'] !== '') {
        $lines = array_filter(array_map('trim', explode("\n", $d['common_problems'])));
        $parsed = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if ($parts[0] ?? '') $parsed[] = ['name' => $parts[0], 'description' => $parts[1] ?? ''];
        }
        $d['common_problems_list'] = $parsed;
    } else {
        $d['common_problems_list'] = [];
    }

    // "Question | Answer" per line — same no-fallback reasoning as Common
    // Problems above (a made-up FAQ answer would be a false claim, not
    // generic filler), so blank means the FAQ block (and its FAQPage schema)
    // simply don't render.
    if ($d['faqs'] !== '') {
        $lines = array_filter(array_map('trim', explode("\n", $d['faqs'])));
        $parsed = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if (($parts[0] ?? '') && ($parts[1] ?? '') !== '') $parsed[] = ['question' => $parts[0], 'answer' => $parts[1]];
        }
        $d['faqs_list'] = $parsed;
    } else {
        $d['faqs_list'] = [];
    }

    // Real blog posts, separated by a line containing only "---" — each post's first line is
    // "Title | Category", the rest is one or more paragraphs (blank-line separated). Blank falls
    // back to the 3 generic placeholder posts wpb_lb_blog_sample_posts() already generated before
    // this field existed, so every site that hasn't filled this in looks exactly as it did
    // before. Unlike Common Problems/FAQs, there's no safe generic content to fall back to for a
    // *specific* post, so blank-per-post isn't a thing here — the whole field is blank or filled.
    if ($d['blog_posts'] !== '') {
        $chunks = preg_split('/^---$/m', $d['blog_posts']);
        $parsed = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') continue;
            // The title/category line is split off by its own single newline, not the blank-line
            // paragraph splitter below — found 2026-12-25: content written with no blank line
            // between "Title | Category" and the first paragraph (an easy mistake, not an
            // unreasonable format) merged the entire first paragraph into $category, which then
            // corrupted the shell argument that carries it to wp_builder_create_page.php and
            // crashed the script before it reached set_post_thumbnail(). Splitting on the first
            // "\n" here instead means both styles of input parse correctly.
            [$first, $rest] = array_pad(explode("\n", $chunk, 2), 2, '');
            $parts = array_map('trim', explode('|', $first, 2));
            $title = $parts[0] ?? '';
            $category = $parts[1] ?? 'Tips & Guides';
            // Belt-and-suspenders: $category becomes a raw shell argument downstream, so a
            // newline in it must never reach that call regardless of how it got there.
            if ($category === '' || str_contains($category, "\n")) {
                $category = 'Tips & Guides';
            }
            $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', trim($rest)))));
            if ($title !== '' && $paragraphs) {
                $parsed[] = ['title' => $title, 'category' => $category, 'paragraphs' => $paragraphs];
            }
        }
        $d['blog_posts_list'] = $parsed;
    } else {
        $d['blog_posts_list'] = [];
    }

    if ($d['primary_color'] === '') $d['primary_color'] = '#16324f';
    // #e2762e (the original default) was only 3.06:1 against the white button/link text every
    // block puts on it — fails WCAG AA's 4.5:1 for normal text. This darker version of the same
    // hue measures 5.05:1, confirmed 2026-12-25 against septicpartners.com's real Lighthouse
    // contrast failures (Contact Us/Call/avatar/CTA-band text all share this one CSS var).
    if ($d['accent_color'] === '') $d['accent_color'] = '#aa5923';

    return $d;
}

// ---- Blocks — plain core blocks only, styled via className hooks into wp-builder-site.php's one stylesheet. ----

/** Split hero — text + CTAs on one side, a real framed photo on the other, instead of the old
 *  full-bleed background-image-with-overlay treatment. Reuses the same wp:columns raw-markup
 *  pattern wpb_lb_block_about() already established (not a new layout mechanism). hero_intro is
 *  the one new piece of real content this adds — a real local-context paragraph, the same role
 *  Wren Appliance Repair's hero paragraph plays (2026-12-25 reference site) — blank leaves the
 *  hero exactly as informative as it was before this existed (business name + tagline + CTAs).
 *  Degrades to a solid primary-color photo placeholder when there's no hero photo, same as the
 *  old version did. */
function wpb_lb_block_hero(array $d, array $ctx): string
{
    $heroPhotoUrl = $ctx['photos']['hero'] ?? '';
    $phoneDigits = preg_replace('/[^0-9+]/', '', $d['phone']);

    $out = wpb_group_open('wpb-hero-split');
    $out .= '<!-- wp:columns --><div class="wp-block-columns wpb-hero-split-cols">';
    $out .= '<!-- wp:column --><div class="wp-block-column wpb-hero-split-text">';
    // H1 defaults to the business name (byte-identical to before this field existed), but a
    // keyword-rich override reads better for SEO — the brand name alone carries no service/location
    // signal, the strongest single on-page relevance signal a page has. For a multi-city site,
    // this should name the SERVICE + REGION, not one specific city — each city already has its own
    // PlusCities page competing for that exact intent; echoing one city here would just cannibalize
    // it rather than reinforce it. Single-city sites don't have that conflict and can safely name
    // the city directly (see Wren Appliance Repair, this session's own reference site).
    $out .= wpb_heading($d['hero_headline'] !== '' ? $d['hero_headline'] : $d['business_name'], 1);
    $out .= wpb_paragraph($d['tagline'], 'wpb-hero-tagline');
    if ($d['hero_intro'] !== '') {
        $out .= wpb_paragraph($d['hero_intro']);
    }
    $out .= '<!-- wp:html --><div class="wpb-hero-ctas">'
        . '<a class="wpb-btn" href="tel:' . h($phoneDigits) . '">Call ' . h($d['phone']) . '</a>'
        . '<a class="wpb-btn" href="/contact/">Contact Us</a>'
        . '</div><!-- /wp:html -->' . "\n\n";
    $out .= "</div><!-- /wp:column -->\n";
    $out .= '<!-- wp:column --><div class="wp-block-column wpb-hero-split-photo">';
    // Image-specific alt text (not just the business name repeated on every photo site-wide) —
    // describes what each photo actually shows, matching its own ai_prompt.
    $out .= $heroPhotoUrl !== ''
        // Hero photo is the LCP element on every page that shows it (confirmed via PageSpeed
        // Insights) — fetchpriority="high" plus explicit dimensions here, unlike the other photo
        // slots below, which aren't the largest-contentful element.
        ? wpb_image($heroPhotoUrl, strtolower($d['niche']) . ' service job site for ' . $d['business_name'] . ' in ' . $d['city'] . ', ' . $d['state'], '', (int) ($ctx['photos']['hero_w'] ?? 0), (int) ($ctx['photos']['hero_h'] ?? 0), 'fetchpriority="high"', $ctx['photos']['hero_mobile'] ?? '')
        : '<div class="wpb-hero-split-placeholder"></div>';
    $out .= "</div><!-- /wp:column -->\n";
    $out .= "</div><!-- /wp:columns -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

/** Condensed checkmark band right under the hero — reuses why_us_points_list verbatim (no new
 *  field) so sites that never touch the new blocks still show exactly 3 real, already-configured
 *  trust points instead of made-up ones. Titles only (no body text), same checkmark icon the
 *  Services grid already uses. */
function wpb_lb_block_trust_bar(array $d, array $ctx): string
{
    $icon = '<span class="wpb-trust-icon"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" '
        . 'stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">'
        . '<polyline points="20 6 9 17 4 12"></polyline></svg></span>';
    $out = '<!-- wp:group {"className":"wpb-trust-bar"} --><div class="wp-block-group wpb-trust-bar">';
    foreach ($d['why_us_points_list'] as $point) {
        $out .= '<span class="wpb-trust-item">' . $icon . h($point['title']) . '</span>';
    }
    $out .= "</div>\n<!-- /wp:group -->\n\n";
    return $out;
}

function wpb_lb_block_why_us(array $d, array $ctx): string
{
    // Plain "Why Choose Us" (not "Why {city} Chooses Us") — every site in this profile serves a
    // multi-city region, not just its one hub city, so naming a single city here was the same
    // overreach the hero headline already avoids (found 2026-12-25 on premiermedspas.com).
    $out = wpb_group_open('wpb-section wpb-section-alt');
    $out .= wpb_heading('Why Choose Us', 2);
    $out .= '<!-- wp:group {"className":"wpb-grid3"} --><div class="wp-block-group wpb-grid3">';
    foreach ($d['why_us_points_list'] as $point) {
        $out .= '<div>' . wpb_heading($point['title'], 3) . wpb_paragraph($point['body']) . '</div>';
    }
    $out .= "</div>\n<!-- /wp:group -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

function wpb_lb_block_cta_band(array $d, array $ctx): string
{
    $out = '<!-- wp:group {"className":"wpb-cta-band"} --><div class="wp-block-group wpb-cta-band">';
    $out .= wpb_heading('Ready to get started?', 2);
    $out .= wpb_paragraph('Call ' . $d['business_name'] . ' now at ' . $d['phone']);
    $out .= "</div>\n<!-- /wp:group -->\n\n";
    return $out;
}

function wpb_lb_block_services_intro(array $d, array $ctx): string
{
    // Anchor target for the footer's per-service links, now that there's no standalone /services/
    // page for them to point at — they link to Home + #services instead.
    $out = '<span id="services"></span>';
    $out .= wpb_group_open('wpb-section');
    $out .= wpb_heading('What We Do', 2);
    $out .= wpb_paragraph($d['business_name'] . ' connects homes and businesses throughout ' . $d['city'] . ', ' . $d['state'] . ' with local ' . strtolower($d['niche']) . ' providers. Call ' . $d['phone'] . ' for a clear price before any work begins.');
    $out .= wpb_group_close();
    return $out;
}

/** One reused checkmark-in-circle icon per card (not a per-service icon library — keeps this
 * simple), plus a "Learn More" link to Contact, since there's no per-service page in this
 * architecture to link to. */
function wpb_lb_block_services_grid(array $d, array $ctx): string
{
    $icon = '<span class="wpb-service-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" '
        . 'stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">'
        . '<polyline points="20 6 9 17 4 12"></polyline></svg></span>';
    // No more generic "Call {phone} to schedule {service} in {city}" filler, and no more
    // "Learn More" link (it only ever pointed at /contact/ generically, not a real per-service
    // page) — found 2026-12-25 reading too much like placeholder text once a real homepage
    // surrounded it. A card with a real description still shows it; a blank one is just icon +
    // name now, same "say nothing rather than filler" rule Common Problems/FAQ already follow.
    $out = wpb_group_open('wpb-section wpb-section-alt');
    $out .= '<!-- wp:group {"className":"wpb-grid3"} --><div class="wp-block-group wpb-grid3">';
    foreach ($d['services_list'] as $service) {
        // Icon + name side by side (2026-12-25), not stacked — the real description sentence
        // (when there is one) goes below this row, same structure Common Problems already uses.
        $out .= '<div class="wpb-card"><div class="wpb-card-row">' . $icon . wpb_heading($service['name'], 3) . '</div>';
        if ($service['description'] !== '') {
            $out .= wpb_paragraph($service['description']);
        }
        $out .= '</div>';
    }
    $out .= "</div>\n<!-- /wp:group -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

/** Symptom-style card grid ("Common Problems We Fix") — reuses the existing .wpb-card/.wpb-grid3
 *  styling the Services grid already established, so it reads as part of the same visual system
 *  rather than a bolted-on new component. Hides entirely when Common Problems is blank — no
 *  generic fallback, since a made-up symptom list would be a false claim about this specific
 *  business, unlike the Services grid's safe generic boilerplate. */
function wpb_lb_block_common_problems(array $d, array $ctx): string
{
    if (!$d['common_problems_list']) return '';
    // Deliberately not interpolating niche into this heading (unlike
    // Services Intro above) — niche is free text (e.g. "Septic Services"),
    // and "Common Septic Services Problems We Fix" reads badly; a plain
    // heading works for every niche without a grammar gamble.
    // Photo on the left (its own dedicated "problems" photo slot, same framed treatment as the
    // hero block), with up to 2 cards stacked beside it in a real CSS grid (not a float — a grid
    // lets the photo stretch via object-fit:cover to exactly match the height those 2 cards need,
    // instead of hoping text height happens to match a fixed-aspect photo). Replaced the earlier
    // float layout (2026-12-25) once more than 2 cards made it visibly lopsided — remaining cards
    // go in the same reusable .wpb-grid3 every other card section already uses, so they come out
    // evenly spread and symmetric rather than wrapping awkwardly around the image.
    $problemsPhotoUrl = $ctx['photos']['problems'] ?? '';
    $problemsPhotoMobileUrl = $ctx['photos']['problems_mobile'] ?? '';
    $problemsPhotoW = (int) ($ctx['photos']['problems_w'] ?? 0);
    $problemsPhotoH = (int) ($ctx['photos']['problems_h'] ?? 0);
    $problems = $d['common_problems_list'];
    $besideCount = $problemsPhotoUrl !== '' ? min(2, count($problems)) : 0;
    $beside = array_slice($problems, 0, $besideCount);
    $rest = array_slice($problems, $besideCount);

    $out = wpb_group_open('wpb-section');
    $out .= wpb_heading('Common Problems We Fix', 2);

    if ($besideCount > 0) {
        $html = '<div class="wpb-problems-top" style="--wpb-problems-rows:' . $besideCount . '">';
        $srcset = $problemsPhotoMobileUrl !== ''
            ? ' srcset="' . h($problemsPhotoMobileUrl) . ' 768w, ' . h($problemsPhotoUrl) . ' 1536w" sizes="(max-width: 720px) 100vw, 50vw"'
            : '';
        $dims = ($problemsPhotoW > 0 && $problemsPhotoH > 0) ? ' width="' . $problemsPhotoW . '" height="' . $problemsPhotoH . '"' : '';
        $html .= '<div class="wpb-problems-photo"><img src="' . h($problemsPhotoUrl) . '" alt="' . h(strtolower($d['niche']) . ' technician helping a satisfied customer, ' . $d['business_name']) . '"' . $dims . $srcset . '></div>';
        foreach ($beside as $problem) {
            $html .= '<div class="wpb-card"><h3>' . h($problem['name']) . '</h3><p>' . h($problem['description']) . '</p></div>';
        }
        $html .= '</div>';
        $out .= wpb_html($html);
    }

    if ($rest) {
        $out .= '<!-- wp:group {"className":"wpb-grid3"} --><div class="wp-block-group wpb-grid3">';
        foreach ($rest as $problem) {
            $out .= '<div class="wpb-card">' . wpb_heading($problem['name'], 3) . wpb_paragraph($problem['description']) . '</div>';
        }
        $out .= "</div>\n<!-- /wp:group -->\n\n";
    }

    $out .= wpb_group_close();
    return $out;
}

/** Plain <details>/<summary> accordion — no JS, matching the same no-JS FAQ convention the
 *  PlusCities profile's own FAQ block already uses elsewhere in this codebase, rather than a
 *  second pattern. First item open by default, same convention. Hides entirely when FAQs is
 *  blank, same no-fallback reasoning as Common Problems above. FAQPage schema is emitted
 *  separately from wpb_faqs (see wp-builder-site.php) so it only ever matches what's actually
 *  visible on the page. */
function wpb_lb_block_faq(array $d, array $ctx): string
{
    if (!$d['faqs_list']) return '';
    $out = wpb_group_open('wpb-section wpb-section-alt');
    $out .= wpb_heading('Frequently Asked Questions', 2);
    $out .= '<!-- wp:html --><div class="wpb-faq">';
    foreach ($d['faqs_list'] as $i => $faq) {
        $open = $i === 0 ? ' open' : '';
        $out .= '<details' . $open . '><summary>' . h($faq['question']) . '</summary><p>' . h($faq['answer']) . '</p></details>';
    }
    $out .= '</div><!-- /wp:html -->' . "\n\n";
    $out .= wpb_group_close();
    return $out;
}

/**
 * "Where we do it" section — pairs the services list above it with the real
 * cities served. Reusable by any profile, not local-business-specific logic
 * (no PlusCities/service-area-page awareness here at all, just a region
 * name + a plain city list + a link the site owner typed in) — the WP site
 * never needs to know what's on the other end of that link, only that it
 * has one. Hides itself completely when Service Area Link is blank, so a
 * site with no paired service-area system renders nothing extra.
 */
function wpb_lb_block_service_areas(array $d, array $ctx): string
{
    if ($d['service_area_link'] === '') return '';
    $cities = array_values(array_filter(array_map('trim', explode("\n", $d['service_area_cities'] ?? ''))));
    $out = wpb_group_open('wpb-section wpb-service-areas-section');
    $out .= wpb_heading('Proudly Serving ' . $d['service_area_region'], 2);
    $out .= wpb_paragraph($d['business_name'] . ' connects homeowners across ' . $d['service_area_region'] . ' with local ' . strtolower($d['niche']) . ' providers.');
    // Plain sentence instead of a pill grid (2026-12-25) — reads as real content rather than a
    // tag cloud, while still naming every real city for the same geo-relevance reason the pills
    // existed for in the first place.
    if ($cities) {
        $last = array_pop($cities);
        $sentence = $cities ? implode(', ', $cities) . ', and ' . $last : $last;
        $out .= wpb_paragraph('We proudly serve ' . $sentence . '.');
    }
    $out .= wpb_button('View All Service Areas', $d['service_area_link'], $d['accent_color']);
    $out .= wpb_group_close();
    return $out;
}

/** Small bottom-of-page CTA band pointing at the same Service Area Link — reused on the Services
 *  page so the one deliberate crossover link shows up anywhere a visitor is actively comparing
 *  services, not just on the homepage. Same hide-if-blank rule as wpb_lb_block_service_areas(). */
function wpb_lb_block_service_areas_cta(array $d, array $ctx): string
{
    if ($d['service_area_link'] === '') return '';
    // Plain section (not .wpb-cta-band's accent background) specifically so
    // wpb_button()'s own accent-color background stays visible against it —
    // .wpb-cta-band's white link-text rule would otherwise collide with a
    // same-color button background.
    $out = wpb_group_open('wpb-section wpb-section-alt');
    $out .= wpb_heading('See Availability In Your City', 2);
    $out .= wpb_paragraph('Check which of our services are offered near you.');
    $out .= wpb_button('View Service Areas', $d['service_area_link'], $d['accent_color']);
    $out .= wpb_group_close();
    return $out;
}

function wpb_lb_block_about(array $d, array $ctx): string
{
    $aboutPhotoUrl = $ctx['photos']['about'] ?? ($ctx['photos']['hero'] ?? '');
    $aboutPhotoMobileUrl = $ctx['photos']['about'] ?? false
        ? ($ctx['photos']['about_mobile'] ?? '')
        : ($ctx['photos']['hero_mobile'] ?? '');
    $out = wpb_group_open('wpb-section');
    $out .= '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">';
    $out .= wpb_heading('About ' . $d['business_name'], 1);
    $out .= wpb_paragraph($d['business_name'] . ' is a free local referral service connecting homeowners across ' . $d['service_area_region'] . ' with independent, experienced ' . strtolower($d['niche']) . ' providers. We make it simple to find help that shows up on time and explains the work in plain language before it begins.');
    // Real, site-specific substance beyond the generic paragraph above — blank = no extra
    // paragraph (same no-fallback reasoning as Common Problems/FAQs: a made-up claim about this
    // specific business would be worse than saying nothing).
    if ($d['about_extra'] !== '') {
        $out .= wpb_paragraph($d['about_extra']);
    }
    $out .= wpb_paragraph('Call us at ' . $d['phone'] . ' or email ' . $d['email'] . ' to get started.');
    $out .= "</div><!-- /wp:column --><!-- wp:column --><div class=\"wp-block-column\">";
    $out .= wpb_image($aboutPhotoUrl, 'Team of ' . strtolower($d['niche']) . ' professionals at ' . $d['business_name'], '', (int) ($ctx['photos']['about_w'] ?? 0), (int) ($ctx['photos']['about_h'] ?? 0), '', $aboutPhotoMobileUrl);
    $out .= "</div><!-- /wp:column --></div><!-- /wp:columns -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

/** Terms and Privacy — original copy (not copied from any reference site), written for the
 *  referral-service model every WP Builder local-business site actually represents (connects
 *  homeowners to independent third-party providers; doesn't perform the work itself). Uses the
 *  live domain (via $ctx['domain'], threaded through by wpb_write_profile_pages()) rather than the
 *  business name as the subject throughout, matching how the footer disclaimer refers to itself,
 *  and generalizes "septic" to $d[niche] so this reads correctly for every niche, not just this
 *  one. Added 2026-12-25 alongside the footer disclaimer these pages are linked from. */
/** Lettered-section structure (A-N / A-K) matches the depth real lead-gen sites in this space
 *  carry (checked a live reference site's Terms/Privacy before writing these, 2026-12-25) — but
 *  every sentence here is original wording, not copied, per this repo's own rule against
 *  reproducing another site's text verbatim even when adapting a real reference page. Dynamic via
 *  $domain/$niche/$d so the same template is correct for every niche this profile builds, not
 *  just one. No owning-company name or mailing address is asserted anywhere (unlike some real
 *  reference sites) — this profile's data model has no such field, and inventing one would be a
 *  false legal statement, worse than omitting it. */
function wpb_lb_block_terms(array $d, array $ctx): string
{
    $domain = $ctx['domain'] ?? $d['business_name'];
    $niche = strtolower($d['niche']);
    $out = wpb_group_open('wpb-section');
    $out .= wpb_heading('Terms and Conditions', 1);
    $out .= wpb_paragraph("These Terms and Conditions (the \"Terms\") govern your use of $domain (the \"Site\"). By accessing or using the Site, you agree to be bound by these Terms. If you do not agree, please do not use the Site.");

    $out .= wpb_heading('A. What We Are', 3);
    $out .= wpb_paragraph("$domain is a free referral service that helps homeowners connect with independent local $niche providers. We do not own, operate, or control any $niche business, and we do not perform $niche work ourselves. Photos and videos of technicians or providers shown on the Site are for illustration only and may depict models or stock imagery rather than an actual provider.");

    $out .= wpb_heading('B. Eligibility', 3);
    $out .= wpb_paragraph('The Site is intended for use by individuals 18 years of age or older located in the United States. By using the Site, you confirm that you meet this requirement and agree to these Terms.');

    $out .= wpb_heading('C. Content Is Informational Only', 3);
    $out .= wpb_paragraph("Information on the Site, including service descriptions and pricing references, is provided for general informational purposes only and is not a substitute for advice from a licensed $niche professional. We make reasonable efforts to keep information accurate, but it may not always reflect current pricing, availability, or local requirements. Confirm details directly with any provider before hiring them.");

    $out .= wpb_heading('D. Connecting You With Providers', 3);
    $out .= wpb_paragraph("When you call a number listed on the Site or submit a request, you authorize us to share your information with one or more $niche providers so they can contact you about your request. $domain may receive compensation from providers for these introductions. This compensation does not affect the price you pay or the quality of service you receive, and using the Site is always free to you.");
    $out .= wpb_paragraph("We make no guarantee about the suitability, licensing, insurance, or quality of any provider. It is your responsibility to verify a provider's license and insurance before hiring them. $domain is not a party to any agreement between you and a provider and is not responsible for work a provider performs or fails to perform.");

    $out .= wpb_heading('E. Prohibited Conduct', 3);
    $out .= wpb_paragraph('When using the Site, you agree not to:');
    $out .= wpb_html('<ul><li>Use the Site for an unlawful, fraudulent, or misleading purpose</li>'
        . '<li>Post or submit fake reviews, or exchange payment for reviews</li>'
        . '<li>Interfere with, disable, or attempt unauthorized access to the Site</li>'
        . '<li>Use automated tools to scrape or copy content from the Site without permission</li>'
        . '<li>Upload viruses, malicious code, or content that infringes another person\'s rights</li>'
        . '<li>Impersonate any person or misrepresent your affiliation with any person or entity</li></ul>');
    $out .= wpb_paragraph("We may suspend or terminate your access to the Site if we reasonably believe you have violated these Terms.");

    $out .= wpb_heading('F. Disclaimer of Warranties', 3);
    $out .= wpb_paragraph('The Site is provided "as is" and "as available," without warranties of any kind, express or implied. We do not warrant that the Site will be uninterrupted or error-free, or that information on it is complete or accurate. Use of the Site is at your own risk.');

    $out .= wpb_heading('G. Limitation of Liability', 3);
    $out .= wpb_paragraph("To the fullest extent permitted by law, $domain and its owners, employees, and affiliates are not liable for indirect, incidental, special, or consequential damages arising from your use of the Site, or from the acts or omissions of any provider you connect with through the Site. Our total liability for any claim relating to the Site is limited to \$150. Any claim must be brought within one year of the event giving rise to it.");

    $out .= wpb_heading('H. Indemnification', 3);
    $out .= wpb_paragraph("You agree to defend and hold $domain harmless from claims, losses, or damages arising from your misuse of the Site, your violation of these Terms, or content you submit through the Site.");

    $out .= wpb_heading('I. Intellectual Property', 3);
    $out .= wpb_paragraph("Content on the Site, including text, graphics, and images, belongs to $domain or its licensors and is protected by copyright and trademark law. You may view and print pages for personal, non-commercial use. You may not copy, republish, modify, create derivative works from the Site, or use it commercially, without our prior written consent.");

    $out .= wpb_heading('J. Relationship to Our Privacy Policy', 3);
    $out .= wpb_paragraph('Your use of the Site is also governed by our Privacy Policy, which explains how we collect, use, and share information about you.');

    $out .= wpb_heading('K. Governing Law', 3);
    $out .= wpb_paragraph("These Terms are governed by the laws of the state in which the Site's operator is primarily located, without regard to conflict-of-law rules that would apply the law of any other jurisdiction.");

    $out .= wpb_heading('L. Dispute Resolution', 3);
    $out .= wpb_paragraph("If a dispute arises from your use of the Site, contact us first using the information on our Contact page so we can try to resolve it informally. If it cannot be resolved informally within 45 days, you and $domain agree that it will be resolved by binding individual arbitration rather than in court, except that either party may bring a qualifying claim in small claims court. You and $domain each waive the right to a jury trial and to participate in a class, mass, or representative action against the other.");

    $out .= wpb_heading('M. Changes to These Terms', 3);
    $out .= wpb_paragraph('We may update these Terms from time to time by posting a revised version on the Site. Continued use of the Site after a revision is posted means you accept the updated Terms. If any part of these Terms is found unenforceable, the remaining provisions remain in effect.');

    $out .= wpb_heading('N. Contact Us', 3);
    $out .= wpb_paragraph('Questions about these Terms can be directed to ' . $d['email'] . ' or by calling ' . $d['phone'] . '.');

    $out .= wpb_group_close();
    return $out;
}

function wpb_lb_block_privacy(array $d, array $ctx): string
{
    $domain = $ctx['domain'] ?? $d['business_name'];
    $niche = strtolower($d['niche']);
    $out = wpb_group_open('wpb-section');
    $out .= wpb_heading('Privacy Policy', 1);
    $out .= wpb_paragraph("This Privacy Policy explains what information $domain (the \"Site\") collects when you use it, how that information is used and shared, and the choices available to you. The Site connects homeowners with independent local $niche providers and does not perform $niche work itself.");
    $out .= wpb_paragraph('By using the Site, you agree to the practices described in this policy. We may revise this policy from time to time; continued use of the Site after a revision is posted means you accept the updated policy.');

    $out .= wpb_heading('A. Information We Collect', 3);
    $out .= wpb_paragraph('We collect information in a few ways: information you provide directly, information collected automatically as you browse, and information generated when you call a number listed on the Site.');
    $out .= wpb_html('<ul>'
        . '<li><strong>Information you provide:</strong> name, phone number, address, email, and any details you submit through a form or request.</li>'
        . '<li><strong>Automatically collected information:</strong> browser and device type, IP address, approximate location, pages viewed, and the date and time of your visit.</li>'
        . '<li><strong>Call information:</strong> if you call a number listed on the Site, we and our call-tracking partners may record the date, time, duration, and content of the call for quality assurance and to route you to an appropriate provider.</li></ul>');

    $out .= wpb_heading('B. How We Use Information', 3);
    $out .= wpb_paragraph('We use the information we collect to operate and improve the Site, connect you with relevant local providers, respond to your inquiries, measure and improve our advertising, detect and prevent fraud or abuse, and comply with legal obligations.');

    $out .= wpb_heading('C. Cookies and Similar Technologies', 3);
    $out .= wpb_paragraph('The Site uses cookies and similar technologies for functionality (remembering your preferences), security (detecting fraudulent activity), analytics (understanding how visitors use the Site), and advertising (showing relevant ads and measuring their performance). Most browsers let you block or delete cookies through their settings; doing so may limit some features of the Site.');

    $out .= wpb_heading('D. How We Share Information', 3);
    $out .= wpb_paragraph('We may share information about you with local providers so they can respond to your request, service vendors who host the Site or support our advertising and call routing, advertising partners who may use cookies to show relevant ads, a successor business in the event of a merger or sale, and legal authorities when required by law. We do not sell your personal information to third parties for their own unrelated marketing without your consent.');

    $out .= wpb_heading('E. Data Security', 3);
    $out .= wpb_paragraph('We use reasonable administrative and technical safeguards to protect the information we collect. No method of transmitting or storing data over the internet is completely secure, and we cannot guarantee absolute security.');

    $out .= wpb_heading('F. Data Retention', 3);
    $out .= wpb_paragraph('We keep information for as long as needed to operate the Site, fulfill the purposes described in this policy, and meet legal obligations, after which we take reasonable steps to delete or anonymize it.');

    $out .= wpb_heading("G. Children's Privacy", 3);
    $out .= wpb_paragraph('The Site is intended for adults and is not directed to children under 18. We do not knowingly collect personal information from anyone under 18. If you believe a child has provided us with personal information, contact us so we can remove it.');

    $out .= wpb_heading('H. International Visitors', 3);
    $out .= wpb_paragraph('The Site is intended for use by residents of the United States. If you access it from elsewhere, your information may be transferred to and processed in the United States. By using the Site, you consent to this transfer.');

    $out .= wpb_heading('I. Your Privacy Rights', 3);
    $out .= wpb_paragraph('Depending on where you live, you may have the right to know what personal information we hold about you, request a copy of it, ask us to correct or delete it, and opt out of certain uses such as targeted advertising. To exercise these rights, contact us using the information below.');

    $out .= wpb_heading('J. Contact Us', 3);
    $out .= wpb_paragraph('Questions about this Privacy Policy can be directed to ' . $d['email'] . ' or by calling ' . $d['phone'] . '.');

    $out .= wpb_heading('K. Changes to This Policy', 3);
    $out .= wpb_paragraph('We may revise this Privacy Policy periodically. The version posted on the Site is always the most current, and changes take effect as soon as they are posted.');

    $out .= wpb_group_close();
    return $out;
}

/** Short homepage teaser (photo + 1-2 sentences + a button to the full About page) — not a
 * duplicate of wpb_lb_block_about()'s full content, just an intro pointing there. */
function wpb_lb_block_about_teaser(array $d, array $ctx): string
{
    $photoUrl = $ctx['photos']['about'] ?? ($ctx['photos']['hero'] ?? '');
    $usingAbout = $ctx['photos']['about'] ?? false;
    $photoMobileUrl = $usingAbout ? ($ctx['photos']['about_mobile'] ?? '') : ($ctx['photos']['hero_mobile'] ?? '');
    $photoW = $usingAbout ? ($ctx['photos']['about_w'] ?? 0) : ($ctx['photos']['hero_w'] ?? 0);
    $photoH = $usingAbout ? ($ctx['photos']['about_h'] ?? 0) : ($ctx['photos']['hero_h'] ?? 0);
    $out = wpb_group_open('wpb-section');
    $out .= '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">';
    $out .= wpb_image($photoUrl, 'Team of ' . strtolower($d['niche']) . ' professionals at ' . $d['business_name'], '', (int) $photoW, (int) $photoH, '', $photoMobileUrl);
    $out .= "</div><!-- /wp:column --><!-- wp:column --><div class=\"wp-block-column\">";
    $out .= wpb_heading('About ' . $d['business_name'], 2);
    $out .= wpb_paragraph($d['business_name'] . ' is a locally owned ' . strtolower($d['niche']) . ' business proudly serving ' . $d['service_area_region'] . '.');
    $out .= wpb_button('Learn More About Us', '/about/', $d['accent_color']);
    $out .= "</div><!-- /wp:column --></div><!-- /wp:columns -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

function wpb_lb_block_contact(array $d, array $ctx): string
{
    $mapQuery = rawurlencode($d['city'] . ', ' . $d['state']);
    $out = wpb_group_open('wpb-section');
    $out .= wpb_heading('Contact ' . $d['business_name'], 1);
    $out .= '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">';
    $out .= wpb_paragraph('Phone: ' . $d['phone']);
    $out .= wpb_paragraph('Email: ' . $d['email']);
    $out .= wpb_paragraph('Serving ' . $d['city'] . ', ' . $d['state']);
    $out .= "</div><!-- /wp:column --><!-- wp:column --><div class=\"wp-block-column\">";
    $out .= '<!-- wp:html --><iframe src="https://www.google.com/maps?q=' . $mapQuery . '&output=embed" width="100%" height="320" style="border:0;border-radius:8px;" loading="lazy"></iframe><!-- /wp:html -->' . "\n\n";
    $out .= "</div><!-- /wp:column --></div><!-- /wp:columns -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

function wpb_lb_block_testimonials(array $d, array $ctx): string
{
    // Was level 1 — the only section heading on the page using h1 instead of h2 (every other
    // section: What We Do, Why {city} Chooses Us, Common Problems, Service Areas, FAQ, all use
    // h2), which is both why it rendered oversized and a duplicate-H1 issue on Home (the hero's
    // business name is the page's real H1). Found 2026-12-25 from a direct screenshot comparison.
    $out = wpb_group_open('wpb-section wpb-section-alt');
    $out .= wpb_heading('What Our Customers Say', 2);
    $out .= '<!-- wp:group {"className":"wpb-grid3"} --><div class="wp-block-group wpb-grid3">';
    foreach ($d['testimonials_list'] as $t) {
        $initials = strtoupper(substr($t['name'], 0, 1) . substr(strrchr(' ' . $t['name'], ' '), 1, 1));
        $out .= '<div class="wpb-card">'
            . wpb_paragraph('"' . $t['quote'] . '"')
            . '<div style="display:flex;align-items:center;gap:10px;margin-top:12px;">'
            . '<div class="wpb-avatar">' . h($initials) . '</div>'
            . '<div><strong>' . h($t['name']) . '</strong><br><span style="font-size:.85rem;color:#6b7280;">' . h($t['city']) . '</span></div>'
            . '</div></div>';
    }
    $out .= "</div>\n<!-- /wp:group -->\n\n";
    $out .= wpb_group_close();
    return $out;
}

/** Per-page title + meta description — no SEO plugin needed, read by wp-builder-site.php's wp_head hook. */
function wpb_lb_seo(array $d, string $page): array
{
    $biz = $d['business_name'];
    $loc = $d['city'] . ', ' . $d['state'];
    $niche = $d['niche'];
    switch ($page) {
        case 'home':
            // Uses the region (always set — defaults to "{city}, {state} and the surrounding
            // area" when never configured), not the bare hub city — found 2026-12-25 still
            // reading "Aurora, OH" here after the hero H1 was deliberately widened to the whole
            // region, which would have undercut the exact positioning change that was just made.
            $homeLoc = $d['service_area_region'];
            return [$biz . ' | ' . ucwords($niche) . ' in ' . $homeLoc, "$biz provides $niche services in $homeLoc. Call $d[phone] for honest pricing and fast response."];
        case 'about':
            return ['About Us | ' . $biz, "Learn about $biz, a locally owned $niche business serving $loc."];
        case 'services':
            return ['Services | ' . $biz, "$biz offers " . implode(', ', array_slice(array_column($d['services_list'], 'name'), 0, 3)) . " and more in $loc."];
        case 'contact':
            return ['Contact Us | ' . $biz, "Contact $biz at $d[phone] or $d[email]. Serving $loc."];
        case 'testimonials':
            return ['Testimonials | ' . $biz, "See what customers in $loc say about $biz."];
        case 'blog':
            // Region, not bare hub city — same reasoning as 'home' above.
            return ['Blog | ' . $biz, "News, tips, and recent projects from $biz in {$d['service_area_region']}."];
    }
    return [$biz, ''];
}

/** 3 fixed, niche-agnostic categories with one clearly-placeholder sample post each, so the
 * Blog page isn't empty at launch and its category filter pills have something real to show. */
/** Real posts (Blog Posts field) cycle through the photo/about/hero slots for a featured image —
 *  not niche-specific here, so no single slot is "the right one" for every post; cycling just
 *  avoids every post on a site using the exact same photo. Blank field falls back to the original
 *  3 generic placeholder posts, byte-identical to before this field existed. */
function wpb_lb_blog_sample_posts(array $d): array
{
    if (!empty($d['blog_posts_list'])) {
        $out = [];
        foreach ($d['blog_posts_list'] as $post) {
            $out[] = [
                'title'      => $post['title'],
                'category'   => $post['category'],
                'paragraphs' => $post['paragraphs'],
                // No 'photo' key here on purpose — wpb_write_blog_page() generates a real photo
                // tied to THIS post's own title instead of cycling through site-wide hero/about/
                // problems slots. Found 2026-12-25: a hail-damage post showing the generic
                // about-page team photo reads as unrelated stock art, not a real illustration of
                // what the post is actually about.
            ];
        }
        return $out;
    }
    $biz = $d['business_name'];
    return [
        ['title' => 'Welcome to the ' . $biz . ' Blog', 'category' => 'Company News', 'paragraphs' => ["This is a sample post. Replace it with real company news and updates for $biz."], 'photo' => 'hero'],
        ['title' => 'A Few Tips Before You Call', 'category' => 'Tips & Guides', 'paragraphs' => ['This is a sample post. Replace it with a real how-to or FAQ-style article your customers would find useful.'], 'photo' => 'hero'],
        ['title' => 'Recent Project Spotlight', 'category' => 'Projects', 'paragraphs' => ["This is a sample post. Replace it with a real recent job $biz completed."], 'photo' => 'hero'],
    ];
}

function wpb_lb_site_options(array $d, array $photos = []): array
{
    return [
        'wpb_business_name' => $d['business_name'],
        'wpb_niche'         => $d['niche'],
        'wpb_tagline'       => $d['tagline'],
        'wpb_phone'         => $d['phone'],
        'wpb_email'         => $d['email'],
        'wpb_city'          => $d['city'],
        'wpb_state'         => $d['state'],
        'wpb_primary_color' => $d['primary_color'],
        'wpb_accent_color'  => $d['accent_color'],
        'wpb_created_year'  => date('Y'),
        'wpb_services'      => $d['services_list'],
        'wpb_schema_type'   => 'LocalBusiness',
        // Fallback social-share image for any page without its own featured image.
        'wpb_og_image'      => $photos['hero'] ?? '',
        'wpb_service_area_region' => $d['service_area_region'],
        'wpb_service_area_cities' => array_values(array_filter(array_map('trim', explode("\n", $d['service_area_cities'] ?? '')))),
        'wpb_service_area_link'   => $d['service_area_link'],
        // Read by wp-builder-site.php's schema hook to emit FAQPage JSON-LD
        // on the front page only — kept as its own option (not derived from
        // page content at render time) since schema output happens in
        // wp_head, separate from wherever the FAQ block's own HTML lives.
        'wpb_faqs' => $d['faqs_list'],
        'wpb_logo_icon' => $d['logo_icon'],
        'wpb_logo_url' => $photos['logo'] ?? '',
    ];
}

foreach ([
    'hero'            => 'wpb_lb_block_hero',
    'trust_bar'       => 'wpb_lb_block_trust_bar',
    'why_us'          => 'wpb_lb_block_why_us',
    'cta_band'        => 'wpb_lb_block_cta_band',
    'services_intro'  => 'wpb_lb_block_services_intro',
    'services_grid'   => 'wpb_lb_block_services_grid',
    'common_problems'   => 'wpb_lb_block_common_problems',
    'service_areas'     => 'wpb_lb_block_service_areas',
    'service_areas_cta' => 'wpb_lb_block_service_areas_cta',
    'about'           => 'wpb_lb_block_about',
    'about_teaser'    => 'wpb_lb_block_about_teaser',
    'contact'         => 'wpb_lb_block_contact',
    'testimonials'    => 'wpb_lb_block_testimonials',
    'faq'             => 'wpb_lb_block_faq',
    'terms'           => 'wpb_lb_block_terms',
    'privacy'         => 'wpb_lb_block_privacy',
] as $blockKey => $fn) {
    wpb_register_block(WPB_LB, $blockKey, $fn);
}

wpb_register_profile(WPB_LB, [
    'label' => 'Local Business (referral-service site)',
    'description' => 'Builds a lean WordPress site (Home, About, Contact, Blog, Terms, Privacy) on '
        . 'the demo box from the fields below — no page-builder plugin, no imported template, just '
        . 'real core-block content with a simple header/footer, split hero, and basic on-page SEO. '
        . 'Framed as a free referral service connecting homeowners with independent local providers '
        . '(footer disclaimer + Terms/Privacy reflect this automatically) rather than a direct-service '
        . 'business. Optional fields (Common Problems, FAQs, Service Area link/cities, real Blog '
        . 'posts) only render once filled in — leave any of them blank and that section simply does '
        . "not appear, same as it won't until you fill it in here. Edit further in that site's own "
        . 'WordPress admin afterward.',
    'fields' => [
        'business_name' => ['required' => true, 'label' => 'Business Name'],
        'niche'         => ['required' => true, 'label' => 'Niche / Industry', 'placeholder' => 'e.g. plumbing'],
        'phone'         => ['required' => true, 'label' => 'Phone'],
        'city'          => ['required' => true, 'label' => 'City'],
        'state'         => ['required' => true, 'label' => 'State', 'maxlength' => 2, 'placeholder' => 'TX'],
        'tagline'       => ['required' => false, 'label' => 'Tagline', 'hint' => 'blank = auto'],
        'hero_headline' => ['required' => false, 'label' => 'Hero Headline (H1)', 'placeholder' => 'e.g. Local Septic Service Provider in Northeast Ohio', 'hint' => 'blank = your business name (today\'s default). For a multi-city site, name the SERVICE + REGION, not one city — each city already has its own page competing for that exact search; a single-city site can safely name its one city directly instead.'],
        'hero_intro'    => ['required' => false, 'label' => 'Hero Intro Paragraph', 'type' => 'textarea', 'rows' => 3, 'placeholder' => 'A 2-4 sentence paragraph connecting a real local condition to your services (see Wren Appliance Repair for the reference pattern).', 'hint' => 'blank = hero shows just the tagline, same as before this field existed'],
        'email'         => ['required' => false, 'label' => 'Email', 'hint' => 'blank = auto'],
        'services'      => ['required' => false, 'label' => 'Services', 'type' => 'textarea', 'rows' => 4, 'placeholder' => "Drain Cleaning | Fast response for clogged or slow drains...\nWater Heaters", 'hint' => 'one per line: Name, or Name | real description — blank line description = generic boilerplate, blank field = auto from niche'],
        'testimonials'  => ['required' => false, 'label' => 'Testimonials', 'type' => 'textarea', 'rows' => 3, 'placeholder' => 'Fixed our water heater same day. | Donald Hunter | Downtown Lufkin', 'hint' => 'one per line: Quote | Name | City — blank = sample quotes'],
        'why_us_points' => ['required' => false, 'label' => '"Why Us" Points', 'type' => 'textarea', 'rows' => 3, 'placeholder' => "Licensed Medical Staff | Every treatment is performed or supervised by a licensed provider.", 'hint' => 'one per line: Title | Description — blank = generic contractor-style points (Licensed & Insured, Fast Response, Upfront Pricing)'],
        'service_area_region' => ['required' => false, 'label' => 'Service Area Region', 'placeholder' => 'e.g. Northeast Ohio', 'hint' => 'blank = auto "{city}, {state} and the surrounding area"'],
        'service_area_cities' => ['required' => false, 'label' => 'Service Area Cities', 'type' => 'textarea', 'rows' => 4, 'placeholder' => "Aurora\nKent\nAkron\nCanton", 'hint' => 'one city per line, shown as plain tags — blank = no city list shown'],
        'service_area_link'   => ['required' => false, 'label' => 'Service Area Link', 'placeholder' => '/service-area/', 'hint' => 'URL to your city/service landing pages (e.g. a paired PlusCities client) — blank hides the whole Service Areas section, nav link, footer link, and schema areaServed'],
        'common_problems' => ['required' => false, 'label' => 'Common Problems We Fix', 'type' => 'textarea', 'rows' => 4, 'placeholder' => "Septic Tank Overflowing | Standing water or sewage backing up into the yard usually means...\nSewage Odor in Yard", 'hint' => 'one per line: Symptom | real explanation — blank = section hidden entirely (no generic filler)'],
        'faqs' => ['required' => false, 'label' => 'FAQs', 'type' => 'textarea', 'rows' => 4, 'placeholder' => "How often should I pump my septic tank? | Most residential tanks need pumping every 3-5 years...", 'hint' => 'one per line: Question | Answer — blank = section hidden entirely, also drives FAQPage schema'],
        'blog_posts' => ['required' => false, 'label' => 'Blog Posts', 'type' => 'textarea', 'rows' => 10, 'placeholder' => "Post Title | Category\nFirst paragraph.\n\nSecond paragraph.\n---\nSecond Post Title | Category\nFirst paragraph.", 'hint' => 'posts separated by a line with just ---; each post starts with "Title | Category" then one or more paragraphs (blank line between) — blank = 3 generic placeholder posts'],
        'about_extra' => ['required' => false, 'label' => 'About Page — Extra Paragraph', 'type' => 'textarea', 'rows' => 3, 'hint' => 'a real paragraph of substance for the About page (experience, what sets you apart, etc.) — blank = no extra paragraph'],
        'primary_color' => ['required' => true, 'default' => '#16324f', 'label' => 'Primary Color (footer)', 'type' => 'color'],
        'accent_color'  => ['required' => true, 'default' => '#aa5923', 'label' => 'Accent Color (buttons/links)', 'type' => 'color'],
        'logo_icon'     => ['required' => false, 'label' => 'Header Logo Icon', 'placeholder' => 'truck', 'hint' => 'small icon shown next to the business name in the header — currently supports: truck — blank = text-only logo, same as before this field existed'],
    ],
    'photos' => [
        'hero'  => ['field' => 'hero_photo', 'label' => 'Hero / Home Photo', 'required_ui' => false, 'hint' => 'blank = AI-generated',
            'ai_prompt' => fn(array $d) => "Photorealistic professional photograph representing a $d[niche] business exterior or job site in $d[city], $d[state]. Natural daylight, clean and trustworthy composition, no visible text or logos, no close-up faces, high quality commercial photography style."],
        'about' => ['field' => 'about_photo', 'label' => 'About Photo', 'required_ui' => false, 'hint' => 'blank = AI-generated',
            // "professional and friendly but not physically affectionate" added 2026-12-25 after
            // the default came back posed arm-in-arm, pally rather than professional.
            'ai_prompt' => fn(array $d) => "Photorealistic professional photograph of a small team of $d[niche] technicians standing together, smiling, at a job site representing $d[business_name] in $d[city], $d[state]. Professional and friendly but not physically affectionate with each other -- no arms around shoulders, no hugging, each person in their own space. Natural lighting, trustworthy team feel, high quality commercial photography style, no visible text or logos."],
        'problems' => ['field' => 'problems_photo', 'label' => 'Common Problems Photo', 'required_ui' => false, 'hint' => 'blank = AI-generated',
            // Same "not touching" note as the about photo above, plus "talking" so the pose reads
            // as a real conversation rather than a static posed photo.
            'ai_prompt' => fn(array $d) => "Photorealistic professional photograph of a $d[niche] technician and a customer standing apart and talking with each other at a residential property in $d[city], $d[state], not touching, both looking satisfied with the completed work. Natural daylight, warm and trustworthy mood, high quality commercial photography style, no visible text or logos."],
        // No 'ai_prompt' — a logo is a precise brand mark, not something to auto-generate; blank
        // just means no uploaded logo, and the header falls back to logo_icon/text-only, same as
        // before this slot existed.
        'logo' => ['field' => 'logo_photo', 'label' => 'Header Logo Image', 'required_ui' => false, 'hint' => 'optional — a real uploaded logo/mark, shown instead of the Header Logo Icon when set'],
    ],
    'tabs' => [
        ['label' => 'Business Info', 'fields' => ['business_name', 'niche', 'phone', 'city', 'state', 'tagline', 'hero_headline', 'hero_intro', 'email', 'services', 'why_us_points', 'testimonials', 'service_area_region', 'service_area_cities', 'service_area_link', 'common_problems', 'faqs', 'blog_posts', 'about_extra']],
        ['label' => 'Design', 'fields' => ['primary_color', 'accent_color', 'logo_icon', 'logo', 'hero', 'about', 'problems']],
    ],
    'normalize' => 'wpb_lb_normalize',
    'site_title' => fn(array $d): string => $d['business_name'],
    'home_page' => 'home',
    // Services and Testimonials page types removed 2026-12-25 — both were pure duplicates of
    // content Home already shows in full (services_intro/services_grid, testimonials), adding
    // nothing unique while diluting crawl budget/internal links away from the one link that
    // actually matters (Service Areas). See project memory for the fuller reasoning.
    'page_types' => [
        'home'         => ['slug' => 'home', 'title' => 'Home', 'blocks' => ['hero', 'trust_bar', 'services_intro', 'services_grid', 'common_problems', 'service_areas', 'why_us', 'testimonials', 'cta_band', 'faq'], 'seo' => fn(array $d) => wpb_lb_seo($d, 'home')],
        'about'        => ['slug' => 'about', 'title' => 'About', 'blocks' => ['about'], 'seo' => fn(array $d) => wpb_lb_seo($d, 'about')],
        'contact'      => ['slug' => 'contact', 'title' => 'Contact', 'blocks' => ['contact'], 'seo' => fn(array $d) => wpb_lb_seo($d, 'contact')],
        'blog'         => ['slug' => 'blog', 'title' => 'Blog', 'dynamic' => true, 'samples' => 'wpb_lb_blog_sample_posts', 'seo' => fn(array $d) => wpb_lb_seo($d, 'blog')],
        'terms'        => ['slug' => 'terms-and-conditions', 'title' => 'Terms and Conditions', 'blocks' => ['terms'], 'seo' => fn(array $d) => ['Terms and Conditions | ' . $d['business_name'], '']],
        'privacy'      => ['slug' => 'privacy-policy', 'title' => 'Privacy Policy', 'blocks' => ['privacy'], 'seo' => fn(array $d) => ['Privacy Policy | ' . $d['business_name'], '']],
    ],
    'site_options' => 'wpb_lb_site_options',
    'chrome_dir' => null,
    // This profile now builds real, publicly-facing rank-and-rent/referral sites (confirmed
    // 2026-12-25 — septicpartners.com and its siblings are real live domains, not internal
    // rehearsal sites), so the "Demo Site Back Link" badge (linking to the real internal admin
    // host) must never ship. Found live on multiple real production domains before this was set.
    'strip_internal_badges' => true,
]);
