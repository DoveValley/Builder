<?php
function photo_ratio_options() {
    return ['landscape' => 'Horizontal rectangle', 'square' => 'Square', 'portrait' => 'Vertical rectangle', 'auto' => 'Original size (no cropping)'];
}

function photo_ratio_to_padding($ratio) {
    if ($ratio === 'auto')      return null;
    if ($ratio === 'square')    return 100;
    if ($ratio === 'portrait')  return 133;
    if ($ratio === 'landscape') return 50;
    if (is_numeric($ratio))     return (float) $ratio;
    return 50;
}

function photo_position_options() {
    return ['center' => 'Center', 'top' => 'Top', 'bottom' => 'Bottom', 'left' => 'Left', 'right' => 'Right'];
}

/**
 * Resolve a stored image path to a src attribute.
 *
 * Most stored paths are relative ("uploads/media/x.webp") and need the page's prefix. Three
 * kinds must be left alone: absolute URLs, protocol-relative URLs, and ROOT-ABSOLUTE paths
 * ("/uploads/media/x.webp").
 *
 * That last case is the one this exists for. Fifteen blocks each open-coded the check and every
 * one of them tested only for 'http' and '//', so a root-absolute path got the prefix glued on
 * and became "//uploads/…" — which a browser reads as protocol-relative and resolves to
 * http://uploads/…, i.e. a silently broken image. The plugin image tokens ({city_map},
 * {chart_*}) return root-absolute paths because they also go into raw HTML fields, where a
 * relative path would resolve against the page's own directory instead.
 */
function photo_src($photo, $pathPrefix = '') {
    $photo = (string) $photo;
    if ($photo === '') return '';
    if ($photo[0] === '/' || preg_match('#^https?://#i', $photo)) return $photo;
    $src = $pathPrefix . $photo;
    // Content-block photos keep the same public filename forever (see
    // image_ai.php's $publicFilename — hashed from the slot, not the content), so a
    // swapped/regenerated photo is served from a browser or CDN cache showing the OLD
    // image until this busts it. Logos/favicons already do this via
    // admin_upload_url_v(); this is the same technique for every other photo, from the
    // one place they all render through.
    if (function_exists('upload_fs_path')) {
        $fs = upload_fs_path($photo);
        $mt = ($fs !== '' && is_file($fs)) ? @filemtime($fs) : 0;
        if ($mt) $src .= (strpos($src, '?') !== false ? '&' : '?') . 'v=' . $mt;
    }
    return $src;
}

/**
 * Is this image too wide to sit beside a column of text?
 *
 * A general rule, not a plugin special case: anything past about 2:1 leaves a band of dead space
 * next to a tall paragraph, which is exactly the fault that had to be fixed by hand twice. The
 * plugin charts are 900x520, 900x344 and 900x300, and with per-domain rotation the shape is not
 * known when the page is authored — so the page must not have to know it.
 *
 * Returns false when the file cannot be measured, which keeps the authored layout.
 */
function photo_is_wide($photo): bool {
    $fs = function_exists('upload_fs_path') ? upload_fs_path((string) $photo) : '';
    if ($fs === '' || !is_file($fs)) return false;
    $sz = @getimagesize($fs);
    if (!$sz || empty($sz[0]) || empty($sz[1])) return false;
    return ($sz[0] / $sz[1]) >= 2.0;
}

function render_content_photo($photo, $ratio, $position, $alt = '', $pathPrefix = '', $caption = '') {
    $position = array_key_exists((string) $position, photo_position_options()) ? (string) $position : 'center';
    $padding  = photo_ratio_to_padding((string) $ratio);
    $class = 'content-photo';
    $style = '';
    if ($padding === null) {
        $class .= ' content-photo-auto';
    } else {
        $style = 'padding-top:' . $padding . '%;';
    }
    $altAttr = h($alt ?: '');
    $src = photo_src($photo, $pathPrefix);
    $html  = '<div class="' . $class . '"' . ($style !== '' ? ' style="' . h($style) . '"' : '') . '>';
    $html .= '<img src="' . h($src) . '" alt="' . $altAttr . '" ' . img_intrinsic_attrs($photo) . img_srcset($photo, $pathPrefix) . 'loading="lazy" style="object-position:' . h($position) . ';">';
    $html .= '</div>';
    // A data chart carries a table of its own numbers + a source line right under it — the
    // pixels are decorative once the numbers exist as real, indexable text. function_exists()
    // guards this the way the rest of the codebase treats an optional plugin: this function
    // never requires image-data-chart to exist, and does nothing for a non-chart photo.
    $chartExtra = function_exists('city_chart_table_for_photo') ? city_chart_table_for_photo($photo) : '';
    // A <figcaption> belongs to its image, which is what makes the text and the picture read as
    // one thing to a person and to a crawler.
    if (trim((string) $caption) !== '' || $chartExtra !== '') {
        $html = '<figure class="content-figure">' . $html
              . (trim((string) $caption) !== '' ? '<figcaption class="content-figcaption">' . h(trim((string) $caption)) . '</figcaption>' : '')
              . $chartExtra
              . '</figure>';
    }
    return $html;
}

function _media_focal_index(): array {
    static $index = null;
    if ($index === null) {
        $siteDir = (defined('ACTIVE_SITE_DIR') && ACTIVE_SITE_DIR !== '') ? ACTIVE_SITE_DIR : (defined('BASE_DIR') ? BASE_DIR : '');
        $path  = $siteDir ? $siteDir . '/data/media.json' : '';
        $items = ($path && file_exists($path)) ? (json_decode(file_get_contents($path), true) ?? []) : [];
        $index = [];
        foreach ($items as $item) {
            if (!empty($item['url'])) $index[$item['url']] = $item;
        }
    }
    return $index;
}

function get_focal_point(string $url): string {
    $item = _media_focal_index()[$url] ?? null;
    // Default anchors the top edge, not the center — an unset focal point is most often
    // a photo of a person, and a centered crop clips heads far more often than it clips
    // anything from the top.
    if (!$item || !isset($item['focal_x'])) return '50% 0%';
    return round($item['focal_x'], 1) . '% ' . round($item['focal_y'], 1) . '%';
}

/** Optional per-image override for narrow viewports, set via the Focal tool's Mobile
 *  toggle. Null (not just '50% 50%') means "no override" so callers can tell that
 *  apart from a deliberate center point and skip emitting --opm entirely. */
function get_focal_point_mobile(string $url): ?string {
    $item = _media_focal_index()[$url] ?? null;
    if (!$item || !isset($item['focal_x_mobile'], $item['focal_y_mobile'])) return null;
    return round($item['focal_x_mobile'], 1) . '% ' . round($item['focal_y_mobile'], 1) . '%';
}

/**
 * CSS custom properties for an <img> using object-position — desktop value always,
 * mobile only when it's been set to something different. Pair with
 * `object-position:var(--op)` on the element and the one global
 * `@media(max-width:768px){ ... object-position:var(--opm,var(--op)) }` rule in
 * style.src.css that actually applies the override.
 */
function img_focal_vars(string $photo): string {
    $css = '--op:' . h(get_focal_point($photo)) . ';';
    $mobile = get_focal_point_mobile($photo);
    if ($mobile !== null) $css .= '--opm:' . h($mobile) . ';';
    return $css;
}

/**
 * Same idea for a CSS background-image block (hero, wide_banner, hero_grid's left
 * panel, hero_split's alt background-photo mode): --bg/--bgm carry the url()s so the
 * SAME global mobile media-query rule can swap both the focal point AND the smaller
 * "-mobile" file (see img_write_mobile_variant()) with nothing per-block-type to add.
 * Pair with `background-image:var(--bg);background-position:var(--op)`.
 */
function bg_style_vars(string $photo, string $pathPrefix = ''): string {
    if ($photo === '') return '';
    $css = '--bg:url(' . h(photo_src($photo, $pathPrefix)) . ');';
    $fs = function_exists('upload_fs_path') ? upload_fs_path($photo) : '';
    if ($fs !== '' && is_file($fs)) {
        $mobilePath = preg_replace('/\.(webp|jpe?g|png|gif)$/i', '-mobile.$1', $photo);
        if ($mobilePath !== null && $mobilePath !== $photo) {
            $mobileFs = upload_fs_path($mobilePath);
            if ($mobileFs !== '' && is_file($mobileFs)) {
                $css .= '--bgm:url(' . h(photo_src($mobilePath, $pathPrefix)) . ');';
            }
        }
    }
    $css .= '--op:' . h(get_focal_point($photo)) . ';';
    $mobileFocal = get_focal_point_mobile($photo);
    if ($mobileFocal !== null) $css .= '--opm:' . h($mobileFocal) . ';';
    return $css;
}

/**
 * srcset/sizes for an <img> whose stored path has a "-mobile" sibling on disk (written
 * by img_write_mobile_variant() at upload/crop/generate time — see media_lib.php). No
 * sibling yet (old file, or the source was already narrow) just returns '', so the
 * <img> renders exactly as it always has — nothing to migrate, this only kicks in as
 * images get uploaded/re-cropped/regenerated going forward.
 */
function img_srcset(string $photo, string $pathPrefix = '', string $sizes = '(max-width: 768px) 100vw, 50vw'): string {
    if ($photo === '' || !function_exists('upload_fs_path')) return '';
    $fs = upload_fs_path($photo);
    if ($fs === '' || !is_file($fs)) return '';
    $sz = @getimagesize($fs);
    if (!$sz || empty($sz[0])) return '';

    $mobilePath = preg_replace('/\.(webp|jpe?g|png|gif)$/i', '-mobile.$1', $photo);
    if ($mobilePath === null || $mobilePath === $photo) return '';
    $mobileFs = upload_fs_path($mobilePath);
    if ($mobileFs === '' || !is_file($mobileFs)) return '';
    $mSz = @getimagesize($mobileFs);
    if (!$mSz || empty($mSz[0])) return '';

    $mainSrc   = photo_src($photo, $pathPrefix);
    $mobileSrc = photo_src($mobilePath, $pathPrefix);
    return 'srcset="' . h($mobileSrc) . ' ' . (int) $mSz[0] . 'w, ' . h($mainSrc) . ' ' . (int) $sz[0] . 'w" sizes="' . h($sizes) . '" ';
}

/**
 * The field name that holds a hero-family block type's H1, or null for any other
 * type. One shared lookup so "which field is the H1" has a single answer —
 * used both by the multisite page-generation engine (which forces this field to
 * track the page's primary keyword) and by the single-site save path (which
 * checks it did).
 */
function block_heading_field(string $type): ?string {
    return ['hero' => 'hero_heading', 'hero_split' => 'hs_heading', 'hero_grid' => 'hg_heading'][$type] ?? null;
}

/* ============================================================
   BLOCK TYPES
   ============================================================ */
function allowed_block_types() {
    return [
        'text'            => 'Text only',
        'hero'            => 'Hero (full-width headline + CTA over background image)',
        'image_right'     => 'Image + Text (choose side)',
        'image_left'      => 'Image + Text (image left)',
        'image_text'      => 'Image + Text + Button',
        'faq'             => 'FAQ (single-column accordion)',
        'html_two_col'    => 'HTML Two Column (raw HTML left + right)',
        'buttons_grid'    => 'Buttons Grid (row of button links)',
        'hero_split'      => 'Hero Split (default image right)',
        'feature_split'   => 'Feature Split (default image left, icon grid right)',
        'split_cta'       => 'Split CTA (colored left panel + phone right panel)',
        'tab_services'    => 'Tab Services (vertical tabs left, image right)',
        'hero_grid'       => 'Hero Grid (image left, icon grid right)',
        'service_cards'   => 'Service Cards Grid (icon + heading + text, centered)',
        'wide_banner'     => 'Wide Banner (full-width bg image, heading left, button right)',
        'image_features'  => 'Image + Feature List (photo left, checklist + phone right)',
        'faq_two_col'     => 'FAQ Two Column (2-col accordion with icon, heading)',
        'cta_banner'      => 'CTA Banner (solid color, centered text)',
        'links_grid'      => 'Links Grid (bg image, heading, link buttons grid)',
        'cta_card'        => 'CTA Card (colored box, heading left, phone button right)',
        'map_info'        => 'Map + Info (map, photo & text — map left/right + optional AI City Spotlight)',
        'feature_columns' => 'Feature Columns (icon + heading + text)',
        'custom_html'     => 'Custom HTML',
        'steps'           => 'Process Steps (Step 1, 2, 3…)',
        'stats'           => 'Stats / Counters',
        'cards'           => 'Cards Grid (image + heading + text + link)',
        'gallery'         => 'Photo Gallery / Image Grid',
        'cta_button'      => 'CTA Button',
        'testimonials'    => 'Testimonials (customer reviews)',
        'team'            => 'Team / People (photo + name + title + bio grid)',
        'video'           => 'Video embed (YouTube / Vimeo)',
        'pricing_cards'   => 'Pricing / Course Cards (badge, checklist, CTA)',
        'logo_bar'        => 'Logo / Trust Bar (partner logos with optional links)',
        'trust_bar'       => 'Trust Bar (row of icon + label badges)',
        'stage_cards'     => 'Stage / Career Path Cards (numbered columns with item lists)',
        'email_banner'    => 'Email Capture Banner (split: heading left, email form right)',
        'contact_form'    => 'Contact Form (name, email, phone, message)',
        'related_links'   => 'Related Links (curated internal links, real pages only)',
        'error_codes'     => 'Error Codes (manufacturer fault-code lookup for this page\'s appliance)',
        'comparison_table'=> 'Comparison Table (feature vs. competitor)',
        'ai_block'        => 'AI Block (city & service content)',
        'sticky_cta'      => 'Sticky CTA Bar (fixed, slides in on scroll)',
    ];
}

function grouped_block_types(): array {
    return [
        'Hero / Banner' => [
            'hero'        => 'Full width',
            'hero_split'  => 'Split (image right)',
            'hero_grid'   => 'Grid (image left, icon grid right)',
            'wide_banner' => 'Wide (full-width bg image)',
        ],
        'Content' => [
            'text'          => 'Text only',
            'image_right'   => 'Image + Text (choose side)',
            'video'         => 'Video embed',
            'custom_html'   => 'Custom HTML',
        ],
        'Features' => [
            'feature_split'   => 'Feature split (image left, icon grid right)',
            'feature_columns' => 'Feature columns',
            'service_cards'   => 'Service cards grid',
            'tab_services'    => 'Tabbed services',
            'steps'           => 'Process steps',
            'stats'           => 'Stats / counters',
            'image_features'  => 'Image + feature checklist',
            'pricing_cards'   => 'Pricing / course cards',
            'stage_cards'     => 'Stage / career path',
            'comparison_table'=> 'Comparison table',
        ],
        'Social Proof' => [
            'testimonials' => 'Customer reviews',
            'team'         => 'Team / people grid',
            'logo_bar'     => 'Logo / trust bar',
            'trust_bar'    => 'Trust bar (icon + label badges)',
            'cards'        => 'Cards grid',
            'gallery'      => 'Photo gallery',
        ],
        'FAQ & CTA' => [
            'faq_two_col'  => 'FAQ (2-col accordion)',
            'links_grid'   => 'Links grid',
            'cta_banner'   => 'Solid color banner',
            'cta_card'     => 'CTA card',
            'split_cta'    => 'Split CTA',
            'email_banner' => 'Email capture banner',
            'cta_button'   => 'CTA button',
            'sticky_cta'   => 'Sticky CTA bar (fixed, on scroll)',
        ],
        'Utility' => [
            'map_info'         => 'Map + info',
            'contact_form'     => 'Contact form',
            'related_links'    => 'Related links',
            'error_codes'      => 'Error codes',
        ],
        'AI Generation' => [
            'ai_block' => 'AI Block (city & service content)',
        ],
    ];
}

function block_descriptions(): array {
    return [
        'hero'             => 'Full-width headline, subtext & CTA over a background image',
        'hero_split'       => 'Large headline on left, photo on right, with CTA button',
        'hero_grid'        => 'Headline left + icon grid right + background image',
        'wide_banner'      => 'Edge-to-edge image with text overlay',
        'text'             => 'Rich text — paragraphs, headings & inline formatting',
        'image_right'      => 'Photo beside a text block; choose left or right side',
        'video'            => 'YouTube or Vimeo embed with optional caption',
        'custom_html'      => 'Paste raw HTML for full control over markup',
        'feature_split'    => 'Large image left, icon + text feature list right',
        'feature_columns'  => '3–4 column icon + headline + text layout',
        'service_cards'    => 'Grid of cards with icon, title & short description',
        'tab_services'     => 'Tabbed panel — one tab per service or topic',
        'steps'            => 'Numbered step-by-step process list',
        'stats'            => 'Big-number stat counters in a row',
        'image_features'   => 'Photo with a checkmark feature list alongside',
        'pricing_cards'    => 'Side-by-side pricing or course offering cards',
        'stage_cards'      => 'Sequential stage or career path cards',
        'comparison_table' => 'Feature comparison table across two or more plans',
        'testimonials'     => 'Review cards with quote, name & avatar',
        'team'             => 'Grid of team members with photo, title & bio',
        'logo_bar'         => 'Horizontal row of trust or partner logos',
        'trust_bar'        => 'Full-width strip of icon + short-label trust badges',
        'cards'            => 'Generic cards grid with image, heading & text',
        'gallery'          => 'Grid photo gallery with lightbox',
        'faq_two_col'      => 'Accordion FAQ laid out in two columns',
        'links_grid'       => 'Grid of text links — useful for city landing pages',
        'cta_banner'       => 'Solid color strip with headline & button',
        'cta_card'         => 'Centered card with headline, text & button',
        'split_cta'        => 'Two-column CTA: text left, button or form right',
        'email_banner'     => 'Email capture strip with input & submit button',
        'cta_button'       => 'Single centered button link',
        'map_info'         => 'Embedded Google map beside a photo + info panel. Pick which side the map sits on, and optionally let AI write the city info text (City Spotlight).',
        'contact_form'     => 'Name / email / message form with spam protection',
        'related_links'    => 'Curated list of related-page links — each one checked against this domain\'s real built pages before it renders, so it never points at a page that doesn\'t exist here.',
        'error_codes'      => 'Manufacturer fault-code lookup for this page\'s appliance brand/type — sourced only from official manufacturer documentation. Renders nothing when no researched data exists for the combo.',
        'ai_block'         => 'Placeholder filled by the AI generator — renders as any block type once generated',
        'sticky_cta'       => 'Slim bar fixed to the top of the viewport, slides in after the visitor scrolls past a threshold, dismissible',
    ];
}

function block_thumbnails(): array {
    return [
        'hero'            => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#1e3a5f" rx="3"/><rect x="25" y="17" width="70" height="8" rx="2" fill="#fff" opacity=".85"/><rect x="35" y="29" width="50" height="5" rx="2" fill="#fff" opacity=".45"/><rect x="40" y="40" width="40" height="11" rx="3" fill="#fd783b"/></svg>',
        'hero_split'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f3f6f7" rx="3"/><rect x="5" y="14" width="55" height="8" rx="2" fill="#1e3a5f"/><rect x="5" y="26" width="45" height="4" rx="2" fill="#94a3b8"/><rect x="5" y="34" width="40" height="4" rx="2" fill="#94a3b8"/><rect x="5" y="44" width="32" height="10" rx="3" fill="#fd783b"/><rect x="65" y="5" width="50" height="66" rx="6" fill="#dde3ef"/></svg>',
        'hero_grid'       => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="58" height="76" fill="#1e3a5f" rx="3"/><rect x="4" y="20" width="48" height="7" rx="2" fill="#fff" opacity=".8"/><rect x="4" y="31" width="36" height="4" rx="2" fill="#fff" opacity=".4"/><rect x="4" y="40" width="28" height="9" rx="2" fill="#fd783b"/><rect x="61" y="2" width="27" height="23" rx="2" fill="#fd783b"/><rect x="90" y="2" width="28" height="23" rx="2" fill="#1e3a5f"/><rect x="61" y="27" width="27" height="23" rx="2" fill="#475569"/><rect x="90" y="27" width="28" height="23" rx="2" fill="#fd783b"/><rect x="61" y="52" width="27" height="22" rx="2" fill="#1e3a5f"/><rect x="90" y="52" width="28" height="22" rx="2" fill="#475569"/></svg>',
        'wide_banner'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#1e3a5f" rx="3"/><rect x="8" y="23" width="55" height="8" rx="2" fill="#fff" opacity=".85"/><rect x="8" y="35" width="40" height="4" rx="2" fill="#fff" opacity=".4"/><rect x="76" y="25" width="36" height="12" rx="3" fill="#fd783b"/></svg>',
        'text'            => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="20" y="13" width="80" height="8" rx="2" fill="#475569"/><rect x="10" y="28" width="100" height="4" rx="2" fill="#cbd5e1"/><rect x="10" y="36" width="95" height="4" rx="2" fill="#cbd5e1"/><rect x="10" y="44" width="80" height="4" rx="2" fill="#cbd5e1"/><rect x="10" y="52" width="60" height="4" rx="2" fill="#cbd5e1"/></svg>',
        'image_left'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="8" width="50" height="60" rx="3" fill="#dde3ef"/><rect x="62" y="14" width="52" height="7" rx="2" fill="#475569"/><rect x="62" y="26" width="50" height="4" rx="2" fill="#cbd5e1"/><rect x="62" y="34" width="45" height="4" rx="2" fill="#cbd5e1"/><rect x="62" y="42" width="48" height="4" rx="2" fill="#cbd5e1"/><rect x="62" y="50" width="35" height="4" rx="2" fill="#cbd5e1"/></svg>',
        'image_right'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="14" width="52" height="7" rx="2" fill="#475569"/><rect x="5" y="26" width="50" height="4" rx="2" fill="#cbd5e1"/><rect x="5" y="34" width="45" height="4" rx="2" fill="#cbd5e1"/><rect x="5" y="42" width="48" height="4" rx="2" fill="#cbd5e1"/><rect x="5" y="50" width="35" height="4" rx="2" fill="#cbd5e1"/><rect x="65" y="8" width="50" height="60" rx="3" fill="#dde3ef"/></svg>',
        'image_text'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="8" width="50" height="60" rx="3" fill="#dde3ef"/><rect x="62" y="14" width="52" height="7" rx="2" fill="#475569"/><rect x="62" y="26" width="50" height="4" rx="2" fill="#cbd5e1"/><rect x="62" y="34" width="45" height="4" rx="2" fill="#cbd5e1"/><rect x="62" y="46" width="32" height="9" rx="3" fill="#fd783b"/></svg>',
        'feature_split'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f3f6f7" rx="3"/><rect x="5" y="8" width="58" height="7" rx="2" fill="#475569"/><rect x="5" y="24" width="27" height="18" rx="3" fill="#e2e8f0"/><rect x="36" y="24" width="27" height="18" rx="3" fill="#e2e8f0"/><rect x="5" y="46" width="27" height="18" rx="3" fill="#e2e8f0"/><rect x="36" y="46" width="27" height="18" rx="3" fill="#e2e8f0"/><rect x="70" y="4" width="45" height="68" rx="22" fill="#dde3ef"/></svg>',
        'video'           => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#1a1a2e" rx="3"/><circle cx="60" cy="38" r="18" fill="#fd783b" opacity=".9"/><polygon points="54,29 54,47 72,38" fill="#fff"/></svg>',
        'service_cards'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="8" width="34" height="60" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="21" cy="23" r="8" fill="#fef0e7"/><rect x="9" y="35" width="22" height="5" rx="2" fill="#475569"/><rect x="9" y="44" width="22" height="3" rx="2" fill="#cbd5e1"/><rect x="9" y="51" width="18" height="3" rx="2" fill="#cbd5e1"/><rect x="43" y="8" width="34" height="60" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="60" cy="23" r="8" fill="#fef0e7"/><rect x="48" y="35" width="22" height="5" rx="2" fill="#475569"/><rect x="48" y="44" width="22" height="3" rx="2" fill="#cbd5e1"/><rect x="48" y="51" width="18" height="3" rx="2" fill="#cbd5e1"/><rect x="82" y="8" width="34" height="60" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="99" cy="23" r="8" fill="#fef0e7"/><rect x="87" y="35" width="22" height="5" rx="2" fill="#475569"/><rect x="87" y="44" width="22" height="3" rx="2" fill="#cbd5e1"/><rect x="87" y="51" width="18" height="3" rx="2" fill="#cbd5e1"/></svg>',
        'tab_services'    => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="6" width="38" height="13" rx="2" fill="#1e3a5f"/><rect x="4" y="22" width="38" height="13" rx="2" fill="#e2e8f0"/><rect x="4" y="38" width="38" height="13" rx="2" fill="#e2e8f0"/><rect x="4" y="54" width="38" height="13" rx="2" fill="#e2e8f0"/><rect x="47" y="6" width="69" height="61" rx="3" fill="#dde3ef"/></svg>',
        'feature_columns' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><circle cx="22" cy="20" r="10" fill="#e2e8f0"/><rect x="8" y="34" width="28" height="5" rx="2" fill="#475569"/><rect x="8" y="43" width="28" height="3" rx="2" fill="#cbd5e1"/><rect x="8" y="50" width="22" height="3" rx="2" fill="#cbd5e1"/><circle cx="60" cy="20" r="10" fill="#e2e8f0"/><rect x="46" y="34" width="28" height="5" rx="2" fill="#475569"/><rect x="46" y="43" width="28" height="3" rx="2" fill="#cbd5e1"/><rect x="46" y="50" width="22" height="3" rx="2" fill="#cbd5e1"/><circle cx="98" cy="20" r="10" fill="#e2e8f0"/><rect x="84" y="34" width="28" height="5" rx="2" fill="#475569"/><rect x="84" y="43" width="28" height="3" rx="2" fill="#cbd5e1"/><rect x="84" y="50" width="22" height="3" rx="2" fill="#cbd5e1"/></svg>',
        'image_features'  => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f3f6f7" rx="3"/><rect x="5" y="8" width="50" height="60" rx="3" fill="#dde3ef"/><circle cx="67" cy="21" r="5" fill="#fd783b"/><rect x="76" y="18" width="38" height="4" rx="2" fill="#475569"/><circle cx="67" cy="36" r="5" fill="#fd783b"/><rect x="76" y="33" width="34" height="4" rx="2" fill="#475569"/><circle cx="67" cy="51" r="5" fill="#fd783b"/><rect x="76" y="48" width="38" height="4" rx="2" fill="#475569"/></svg>',
        'steps'           => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><circle cx="22" cy="20" r="11" fill="#fd783b"/><rect x="8" y="36" width="28" height="5" rx="2" fill="#475569"/><rect x="8" y="45" width="28" height="3" rx="2" fill="#cbd5e1"/><rect x="8" y="52" width="22" height="3" rx="2" fill="#cbd5e1"/><circle cx="60" cy="20" r="11" fill="#fd783b"/><rect x="46" y="36" width="28" height="5" rx="2" fill="#475569"/><rect x="46" y="45" width="28" height="3" rx="2" fill="#cbd5e1"/><rect x="46" y="52" width="22" height="3" rx="2" fill="#cbd5e1"/><circle cx="98" cy="20" r="11" fill="#fd783b"/><rect x="84" y="36" width="28" height="5" rx="2" fill="#475569"/><rect x="84" y="45" width="28" height="3" rx="2" fill="#cbd5e1"/><rect x="84" y="52" width="22" height="3" rx="2" fill="#cbd5e1"/></svg>',
        'stats'           => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="8" y="14" width="28" height="22" rx="3" fill="#fd783b" opacity=".8"/><rect x="8" y="44" width="28" height="5" rx="2" fill="#cbd5e1"/><rect x="46" y="14" width="28" height="22" rx="3" fill="#fd783b" opacity=".8"/><rect x="46" y="44" width="28" height="5" rx="2" fill="#cbd5e1"/><rect x="84" y="14" width="28" height="22" rx="3" fill="#fd783b" opacity=".8"/><rect x="84" y="44" width="28" height="5" rx="2" fill="#cbd5e1"/></svg>',
        'cards'           => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="4" width="34" height="68" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="4" y="4" width="34" height="28" rx="3" fill="#dde3ef"/><rect x="8" y="36" width="26" height="5" rx="2" fill="#475569"/><rect x="8" y="45" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="8" y="52" width="20" height="3" rx="2" fill="#cbd5e1"/><rect x="43" y="4" width="34" height="68" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="43" y="4" width="34" height="28" rx="3" fill="#dde3ef"/><rect x="47" y="36" width="26" height="5" rx="2" fill="#475569"/><rect x="47" y="45" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="47" y="52" width="20" height="3" rx="2" fill="#cbd5e1"/><rect x="82" y="4" width="34" height="68" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="82" y="4" width="34" height="28" rx="3" fill="#dde3ef"/><rect x="86" y="36" width="26" height="5" rx="2" fill="#475569"/><rect x="86" y="45" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="86" y="52" width="20" height="3" rx="2" fill="#cbd5e1"/></svg>',
        'gallery'         => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="4" width="35" height="32" rx="2" fill="#dde3ef"/><rect x="43" y="4" width="35" height="32" rx="2" fill="#cbd5e1"/><rect x="82" y="4" width="34" height="32" rx="2" fill="#dde3ef"/><rect x="4" y="40" width="35" height="32" rx="2" fill="#cbd5e1"/><rect x="43" y="40" width="35" height="32" rx="2" fill="#dde3ef"/><rect x="82" y="40" width="34" height="32" rx="2" fill="#cbd5e1"/></svg>',
        'team'            => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><circle cx="22" cy="24" r="10" fill="#dde3ef"/><rect x="10" y="38" width="24" height="4" rx="2" fill="#475569"/><rect x="13" y="46" width="18" height="3" rx="2" fill="#fd783b"/><rect x="10" y="53" width="24" height="3" rx="2" fill="#cbd5e1"/><circle cx="60" cy="24" r="10" fill="#dde3ef"/><rect x="48" y="38" width="24" height="4" rx="2" fill="#475569"/><rect x="51" y="46" width="18" height="3" rx="2" fill="#fd783b"/><rect x="48" y="53" width="24" height="3" rx="2" fill="#cbd5e1"/><circle cx="98" cy="24" r="10" fill="#dde3ef"/><rect x="86" y="38" width="24" height="4" rx="2" fill="#475569"/><rect x="89" y="46" width="18" height="3" rx="2" fill="#fd783b"/><rect x="86" y="53" width="24" height="3" rx="2" fill="#cbd5e1"/></svg>',
        'testimonials'    => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="6" width="34" height="64" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="8" y="13" width="26" height="5" rx="2" fill="#fd783b" opacity=".8"/><rect x="8" y="23" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="8" y="30" width="23" height="3" rx="2" fill="#cbd5e1"/><rect x="8" y="37" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="8" y="52" width="18" height="4" rx="2" fill="#94a3b8"/><rect x="43" y="6" width="34" height="64" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="47" y="13" width="26" height="5" rx="2" fill="#fd783b" opacity=".8"/><rect x="47" y="23" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="47" y="30" width="23" height="3" rx="2" fill="#cbd5e1"/><rect x="47" y="37" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="47" y="52" width="18" height="4" rx="2" fill="#94a3b8"/><rect x="82" y="6" width="34" height="64" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="86" y="13" width="26" height="5" rx="2" fill="#fd783b" opacity=".8"/><rect x="86" y="23" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="86" y="30" width="23" height="3" rx="2" fill="#cbd5e1"/><rect x="86" y="37" width="26" height="3" rx="2" fill="#cbd5e1"/><rect x="86" y="52" width="18" height="4" rx="2" fill="#94a3b8"/></svg>',
        'faq'             => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="8" width="110" height="16" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="10" y="13" width="65" height="4" rx="2" fill="#475569"/><rect x="107" y="11" width="4" height="12" rx="1" fill="#fd783b"/><rect x="103" y="15" width="12" height="4" rx="1" fill="#fd783b"/><rect x="5" y="28" width="110" height="16" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="10" y="33" width="55" height="4" rx="2" fill="#475569"/><rect x="107" y="31" width="4" height="12" rx="1" fill="#fd783b"/><rect x="103" y="35" width="12" height="4" rx="1" fill="#fd783b"/><rect x="5" y="48" width="110" height="16" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="10" y="53" width="60" height="4" rx="2" fill="#475569"/><rect x="107" y="51" width="4" height="12" rx="1" fill="#fd783b"/><rect x="103" y="55" width="12" height="4" rx="1" fill="#fd783b"/></svg>',
        'faq_two_col'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="8" width="52" height="14" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="13" cy="15" r="5" fill="#fd783b"/><rect x="22" y="12" width="30" height="3" rx="2" fill="#475569"/><rect x="5" y="26" width="52" height="14" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="13" cy="33" r="5" fill="#fd783b"/><rect x="22" y="30" width="28" height="3" rx="2" fill="#475569"/><rect x="5" y="44" width="52" height="14" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="13" cy="51" r="5" fill="#fd783b"/><rect x="22" y="48" width="30" height="3" rx="2" fill="#475569"/><rect x="63" y="8" width="52" height="14" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="71" cy="15" r="5" fill="#fd783b"/><rect x="80" y="12" width="30" height="3" rx="2" fill="#475569"/><rect x="63" y="26" width="52" height="14" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="71" cy="33" r="5" fill="#fd783b"/><rect x="80" y="30" width="28" height="3" rx="2" fill="#475569"/><rect x="63" y="44" width="52" height="14" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><circle cx="71" cy="51" r="5" fill="#fd783b"/><rect x="80" y="48" width="30" height="3" rx="2" fill="#475569"/></svg>',
        'links_grid'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#1e3a5f" rx="3"/><rect x="30" y="8" width="60" height="7" rx="2" fill="#fff" opacity=".8"/><rect x="7" y="22" width="24" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="35" y="22" width="24" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="63" y="22" width="24" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="91" y="22" width="22" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="7" y="36" width="24" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="35" y="36" width="24" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="63" y="36" width="24" height="10" rx="3" fill="#fff" opacity=".25"/><rect x="91" y="36" width="22" height="10" rx="3" fill="#fff" opacity=".25"/></svg>',
        'buttons_grid'    => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="25" y="8" width="70" height="7" rx="2" fill="#475569"/><rect x="5" y="22" width="34" height="12" rx="3" fill="#fd783b"/><rect x="43" y="22" width="34" height="12" rx="3" fill="#fd783b"/><rect x="81" y="22" width="34" height="12" rx="3" fill="#fd783b"/><rect x="5" y="38" width="34" height="12" rx="3" fill="#fd783b"/><rect x="43" y="38" width="34" height="12" rx="3" fill="#fd783b"/><rect x="81" y="38" width="34" height="12" rx="3" fill="#fd783b"/></svg>',
        'cta_banner'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#fd783b" rx="3"/><rect x="25" y="15" width="70" height="8" rx="2" fill="#fff" opacity=".9"/><rect x="35" y="27" width="50" height="4" rx="2" fill="#fff" opacity=".5"/><rect x="38" y="37" width="44" height="12" rx="3" fill="none" stroke="#fff" stroke-width="2"/></svg>',
        'cta_button'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="25" y="28" width="70" height="20" rx="4" fill="#fd783b"/></svg>',
        'cta_card'        => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="10" width="110" height="56" rx="6" fill="#1e3a5f"/><rect x="14" y="20" width="55" height="8" rx="2" fill="#fff" opacity=".85"/><rect x="14" y="32" width="45" height="4" rx="2" fill="#fff" opacity=".45"/><rect x="78" y="24" width="28" height="14" rx="3" fill="#fd783b"/></svg>',
        'split_cta'       => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="60" height="76" fill="#fd783b" rx="3"/><rect x="5" y="22" width="48" height="7" rx="2" fill="#fff" opacity=".9"/><rect x="5" y="33" width="38" height="4" rx="2" fill="#fff" opacity=".55"/><rect x="62" y="0" width="58" height="76" fill="#1e3a5f" rx="3"/><rect x="68" y="28" width="44" height="8" rx="2" fill="#fff" opacity=".5"/><rect x="68" y="42" width="44" height="12" rx="3" fill="#fd783b"/></svg>',
        'map_info'        => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="8" width="52" height="60" rx="3" fill="#e8eff5"/><line x1="5" y1="28" x2="57" y2="28" stroke="#c8d8e8" stroke-width="1"/><line x1="5" y1="48" x2="57" y2="48" stroke="#c8d8e8" stroke-width="1"/><line x1="25" y1="8" x2="25" y2="68" stroke="#c8d8e8" stroke-width="1"/><line x1="42" y1="8" x2="42" y2="68" stroke="#c8d8e8" stroke-width="1"/><circle cx="33" cy="38" r="6" fill="#fd783b"/><rect x="63" y="12" width="52" height="7" rx="2" fill="#475569"/><rect x="63" y="24" width="48" height="3" rx="2" fill="#cbd5e1"/><rect x="63" y="31" width="44" height="3" rx="2" fill="#cbd5e1"/><rect x="63" y="44" width="50" height="18" rx="3" fill="#dde3ef"/></svg>',
        'custom_html'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#1e293b" rx="3"/><rect x="8" y="11" width="36" height="4" rx="1" fill="#7dd3fc"/><rect x="8" y="20" width="18" height="4" rx="1" fill="#86efac"/><rect x="20" y="29" width="60" height="4" rx="1" fill="#fde68a"/><rect x="20" y="38" width="50" height="4" rx="1" fill="#fde68a"/><rect x="8" y="47" width="22" height="4" rx="1" fill="#7dd3fc"/><rect x="8" y="56" width="32" height="4" rx="1" fill="#94a3b8" opacity=".5"/></svg>',
        'html_two_col'    => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#1e293b" rx="3"/><rect x="4" y="6" width="54" height="64" rx="2" fill="#0f172a"/><rect x="8" y="11" width="26" height="3" rx="1" fill="#7dd3fc"/><rect x="8" y="19" width="18" height="3" rx="1" fill="#86efac"/><rect x="16" y="27" width="38" height="3" rx="1" fill="#fde68a"/><rect x="16" y="35" width="32" height="3" rx="1" fill="#fde68a"/><rect x="8" y="43" width="22" height="3" rx="1" fill="#7dd3fc"/><rect x="62" y="6" width="54" height="64" rx="2" fill="#0f172a"/><rect x="66" y="11" width="26" height="3" rx="1" fill="#7dd3fc"/><rect x="66" y="19" width="18" height="3" rx="1" fill="#86efac"/><rect x="74" y="27" width="38" height="3" rx="1" fill="#fde68a"/><rect x="74" y="35" width="32" height="3" rx="1" fill="#fde68a"/><rect x="66" y="43" width="22" height="3" rx="1" fill="#7dd3fc"/></svg>',
        'pricing_cards'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="4" width="34" height="68" rx="3" fill="#fff" stroke="#fd783b" stroke-width="1.5"/><rect x="4" y="4" width="34" height="10" rx="3" fill="#fd783b"/><rect x="8" y="18" width="26" height="4" rx="2" fill="#1e3a5f"/><rect x="8" y="26" width="5" height="3" rx="1" fill="#fd783b"/><rect x="15" y="26" width="18" height="3" rx="1" fill="#cbd5e1"/><rect x="8" y="33" width="5" height="3" rx="1" fill="#fd783b"/><rect x="15" y="33" width="16" height="3" rx="1" fill="#cbd5e1"/><rect x="8" y="40" width="5" height="3" rx="1" fill="#fd783b"/><rect x="15" y="40" width="18" height="3" rx="1" fill="#cbd5e1"/><rect x="8" y="60" width="26" height="8" rx="2" fill="#fd783b"/><rect x="43" y="4" width="34" height="68" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="43" y="4" width="34" height="10" rx="3" fill="#475569"/><rect x="47" y="18" width="26" height="4" rx="2" fill="#1e3a5f"/><rect x="47" y="26" width="5" height="3" rx="1" fill="#fd783b"/><rect x="54" y="26" width="18" height="3" rx="1" fill="#cbd5e1"/><rect x="47" y="33" width="5" height="3" rx="1" fill="#fd783b"/><rect x="54" y="33" width="16" height="3" rx="1" fill="#cbd5e1"/><rect x="47" y="40" width="5" height="3" rx="1" fill="#fd783b"/><rect x="54" y="40" width="18" height="3" rx="1" fill="#cbd5e1"/><rect x="47" y="60" width="26" height="8" rx="2" fill="#475569"/><rect x="82" y="4" width="34" height="68" rx="3" fill="#fff" stroke="#e2e8f0" stroke-width="1"/><rect x="82" y="4" width="34" height="10" rx="3" fill="#475569"/><rect x="86" y="18" width="26" height="4" rx="2" fill="#1e3a5f"/><rect x="86" y="26" width="5" height="3" rx="1" fill="#fd783b"/><rect x="93" y="26" width="18" height="3" rx="1" fill="#cbd5e1"/><rect x="86" y="33" width="5" height="3" rx="1" fill="#fd783b"/><rect x="93" y="33" width="16" height="3" rx="1" fill="#cbd5e1"/><rect x="86" y="40" width="5" height="3" rx="1" fill="#fd783b"/><rect x="93" y="40" width="18" height="3" rx="1" fill="#cbd5e1"/><rect x="86" y="60" width="26" height="8" rx="2" fill="#475569"/></svg>',
        'logo_bar'        => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="30" y="14" width="60" height="4" rx="2" fill="#cbd5e1"/><rect x="6" y="26" width="23" height="18" rx="3" fill="#e2e8f0"/><rect x="35" y="26" width="23" height="18" rx="3" fill="#e2e8f0"/><rect x="64" y="26" width="23" height="18" rx="3" fill="#e2e8f0"/><rect x="93" y="26" width="21" height="18" rx="3" fill="#e2e8f0"/><rect x="10" y="31" width="15" height="8" rx="1" fill="#94a3b8"/><rect x="39" y="31" width="15" height="8" rx="1" fill="#94a3b8"/><rect x="68" y="31" width="15" height="8" rx="1" fill="#94a3b8"/><rect x="96" y="31" width="14" height="8" rx="1" fill="#94a3b8"/><rect x="20" y="54" width="80" height="3" rx="1" fill="#e2e8f0"/></svg>',
        'trust_bar'       => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="0" y="26" width="120" height="24" fill="#f3f6f7"/><line x1="0" y1="26" x2="120" y2="26" stroke="#e2e8f0" stroke-width="1"/><line x1="0" y1="50" x2="120" y2="50" stroke="#e2e8f0" stroke-width="1"/><circle cx="12" cy="38" r="4" fill="#fd783b"/><rect x="20" y="36" width="18" height="4" rx="2" fill="#475569"/><circle cx="47" cy="38" r="4" fill="#fd783b"/><rect x="55" y="36" width="18" height="4" rx="2" fill="#475569"/><circle cx="82" cy="38" r="4" fill="#fd783b"/><rect x="90" y="36" width="18" height="4" rx="2" fill="#475569"/></svg>',
        'contact_form'    => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="10" y="10" width="100" height="8" rx="2" fill="#475569"/><rect x="10" y="25" width="100" height="10" rx="2" fill="#e2e8f0"/><rect x="10" y="39" width="100" height="10" rx="2" fill="#e2e8f0"/><rect x="10" y="53" width="100" height="10" rx="2" fill="#e2e8f0"/><rect x="10" y="67" width="40" height="8" rx="2" fill="#fd783b"/></svg>',
        'related_links'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="10" y="12" width="60" height="6" rx="2" fill="#475569"/><circle cx="16" cy="34" r="3" fill="#fd783b"/><rect x="26" y="31" width="70" height="6" rx="2" fill="#2563eb" text-decoration="underline"/><circle cx="16" cy="50" r="3" fill="#fd783b"/><rect x="26" y="47" width="55" height="6" rx="2" fill="#2563eb"/><circle cx="16" cy="66" r="3" fill="#fd783b"/><rect x="26" y="63" width="60" height="6" rx="2" fill="#2563eb"/></svg>',
        'error_codes'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><path d="M14 10 L24 10 L24 20 L14 20 Z" fill="#fd783b"/><rect x="18" y="12.5" width="2" height="5" fill="#fff"/><rect x="18" y="18.2" width="2" height="1.6" fill="#fff"/><rect x="30" y="12" width="40" height="5" rx="2" fill="#475569"/><rect x="10" y="28" width="100" height="14" rx="2" fill="#e2e8f0"/><rect x="14" y="32" width="20" height="6" rx="1.5" fill="#fd783b"/><rect x="40" y="33" width="60" height="4" rx="2" fill="#94a3b8"/><rect x="10" y="46" width="100" height="14" rx="2" fill="#f1f5f9"/><rect x="14" y="50" width="20" height="6" rx="1.5" fill="#fd783b"/><rect x="40" y="51" width="55" height="4" rx="2" fill="#cbd5e1"/><rect x="10" y="64" width="70" height="4" rx="2" fill="#cbd5e1"/></svg>',
        'comparison_table'=> '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="5" y="5" width="40" height="8" rx="2" fill="#475569"/><rect x="48" y="5" width="30" height="8" rx="2" fill="#e2e8f0"/><rect x="82" y="5" width="33" height="8" rx="2" fill="#fd783b"/><rect x="5" y="16" width="40" height="7" rx="1" fill="#cbd5e1"/><rect x="48" y="16" width="30" height="7" rx="1" fill="#f1f5f9"/><rect x="82" y="16" width="33" height="7" rx="1" fill="#dcfce7"/><rect x="5" y="26" width="40" height="7" rx="1" fill="#cbd5e1"/><rect x="48" y="26" width="30" height="7" rx="1" fill="#f8fafc"/><rect x="82" y="26" width="33" height="7" rx="1" fill="#dcfce7"/><rect x="5" y="36" width="40" height="7" rx="1" fill="#cbd5e1"/><rect x="48" y="36" width="30" height="7" rx="1" fill="#f1f5f9"/><rect x="82" y="36" width="33" height="7" rx="1" fill="#dcfce7"/><rect x="5" y="46" width="40" height="7" rx="1" fill="#cbd5e1"/><rect x="48" y="46" width="30" height="7" rx="1" fill="#f8fafc"/><rect x="82" y="46" width="33" height="7" rx="1" fill="#dcfce7"/><rect x="5" y="57" width="40" height="7" rx="1" fill="#cbd5e1"/><rect x="48" y="57" width="30" height="7" rx="1" fill="#f1f5f9"/><rect x="82" y="57" width="33" height="7" rx="1" fill="#dcfce7"/></svg>',
        'stage_cards'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 76"><rect width="120" height="76" fill="#f8fafc" rx="3"/><rect x="4" y="6" width="12" height="7" rx="2" fill="#fd783b"/><rect x="4" y="17" width="22" height="3" rx="1" fill="#64748b"/><rect x="4" y="24" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="11" y="24" width="15" height="2" rx="1" fill="#cbd5e1"/><rect x="4" y="29" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="11" y="29" width="13" height="2" rx="1" fill="#cbd5e1"/><rect x="4" y="34" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="11" y="34" width="15" height="2" rx="1" fill="#cbd5e1"/><rect x="33" y="6" width="12" height="7" rx="2" fill="#fd783b"/><rect x="33" y="17" width="22" height="3" rx="1" fill="#64748b"/><rect x="33" y="24" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="40" y="24" width="15" height="2" rx="1" fill="#cbd5e1"/><rect x="33" y="29" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="40" y="29" width="13" height="2" rx="1" fill="#cbd5e1"/><rect x="33" y="34" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="40" y="34" width="15" height="2" rx="1" fill="#cbd5e1"/><rect x="62" y="6" width="12" height="7" rx="2" fill="#fd783b"/><rect x="62" y="17" width="22" height="3" rx="1" fill="#64748b"/><rect x="62" y="24" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="69" y="24" width="15" height="2" rx="1" fill="#cbd5e1"/><rect x="62" y="29" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="69" y="29" width="13" height="2" rx="1" fill="#cbd5e1"/><rect x="91" y="6" width="12" height="7" rx="2" fill="#fd783b"/><rect x="91" y="17" width="22" height="3" rx="1" fill="#64748b"/><rect x="91" y="24" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="98" y="24" width="15" height="2" rx="1" fill="#cbd5e1"/><rect x="91" y="29" width="5" height="2" rx="1" fill="#fd783b" opacity=".5"/><rect x="98" y="29" width="13" height="2" rx="1" fill="#cbd5e1"/></svg>',
    ];
}

function parse_video_embed_url(string $url): string {
    $url = trim($url);
    if (preg_match('/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|v\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $url, $m)) {
        return 'https://www.youtube-nocookie.com/embed/' . $m[1];
    }
    if (preg_match('/vimeo\.com\/(\d+)/', $url, $m)) {
        return 'https://player.vimeo.com/video/' . $m[1];
    }
    return '';
}

function heading_level_options() {
    return ['h1' => 'H1 (Page title — use once)', 'h2' => 'H2 (Section heading)', 'h3' => 'H3 (Sub-section)', 'p' => 'Paragraph (no heading)'];
}

/**
 * The one, shared, niche-neutral set of trust_bar badges every referral-network site is
 * safe to show. A `trust_bar` block's `tb_items` may be the literal sentinel string
 * '@safe_trust_badges' instead of an item array — resolved here, same pattern as
 * '@services_links' (plugins/services_links/plugin.php) and '@appliance_services_menu'
 * (plugins/appliance_services_menu/plugin.php).
 *
 * Why this exists: every niche's own templates.json/site.json used to hand-type its own
 * badge wording independently — "Free Estimates," "Trained Technicians," "Certified
 * Technicians" — none of which this business can actually promise, since it never performs
 * the work and doesn't set the independent local providers' pricing (see any niche_brief.json's
 * `guardrails` field). Fixing that per-niche, per-template text is a one-time patch that a
 * newly built 5th niche would silently repeat. Routing every niche through ONE shared function
 * instead means the wording only has to be right once, here, and every niche — present and
 * future — inherits it automatically.
 *
 * Each phrase below describes something this business genuinely controls and can prove (its
 * own referral/connection service), never the independent provider's work or pricing.
 */
function trust_bar_safe_badges(): array {
    return [
        ['label' => 'Fast Local Response',     'icon' => ''],
        ['label' => '24/7 Response Line',      'icon' => ''],
        ['label' => 'Local Provider Network', 'icon' => ''],
        ['label' => 'No-Cost To Connect',      'icon' => ''],
    ];
}

/* ============================================================
   FRONTEND: render a single block
   ============================================================ */
function render_content_block($block, $pathPrefix = '', $isBlogPost = false) {
    $block = apply_shortcodes_to_block($block);
    $type  = $block['type'] ?? 'text';
    $text  = $block['text'] ?? '';
    $photo = $block['photo'] ?? '';
    $ratio    = $block['photo_ratio']    ?? 'landscape';
    $position = $block['photo_position'] ?? 'center';
    $alt      = $block['photo_alt']      ?? '';
    $headingLevel = $block['heading_level'] ?? 'h2';
    if (!array_key_exists($headingLevel, heading_level_options())) $headingLevel = 'h2';

    // Anchor ID — output as id attribute if set, with scroll offset for sticky header
    $anchorAttr = '';
    if (!empty($block['anchor'])) {
        $anchorAttr = ' id="' . h($block['anchor']) . '"';
    }

    switch ($type) {

        /* ---- TEXT ONLY ---- */
        case 'text':
            echo '<div class="content-block text-only"' . $anchorAttr . '>';
            echo '<div class="content-text">';
            // New data has explicit heading_text; old data extracts first line of plain text.
            // Only the FIRST LINE needs to be HTML-free for this — a heading line followed
            // by fully-HTML body paragraphs (e.g. AI-authored legal pages: "Privacy Policy\n
            // <p>...</p>") used to fail this check against the WHOLE text, silently losing
            // the heading (no <h1> at all, just the title floating as unstyled plain text).
            $headingText = '';
            if (array_key_exists('heading_text', $block)) {
                $headingText = $block['heading_text'];
            } elseif ($headingLevel !== 'p' && $text !== '') {
                $lines = explode("\n", trim($text));
                $firstLine = $lines[0] ?? '';
                if ($firstLine !== '' && !preg_match('/<[a-z]/i', $firstLine)) {
                    $headingText = array_shift($lines);
                    $text = implode("\n", $lines);
                }
            }
            if ($headingText !== '' && $headingLevel !== 'p') {
                echo '<' . h($headingLevel) . ' class="block-heading">' . h($headingText) . '</' . h($headingLevel) . '>';
            }
            if ($text !== '') echo text_to_html($text);
            echo '</div></div>';
            break;

        /* ---- IMAGE LEFT / RIGHT ---- */
        case 'image_left':
        case 'image_right':
            // image_left uses image_side field; legacy image_right blocks default to right
            $imgSide  = ($type === 'image_right') ? 'right' : ($block['image_side'] ?? 'left');
            $layout   = ($imgSide === 'right') ? 'image-right' : 'image-left';
            $irLayout = $block['ir_layout'] ?? 'side';
            $extraClass = ($irLayout === 'stacked') ? ' layout-stacked' : '';
            echo '<div class="content-block ' . $layout . $extraClass . '"' . $anchorAttr . '>';
            if ($imgSide === 'left' && $photo && $irLayout !== 'stacked') echo render_content_photo($photo, $ratio, $position, $alt, $pathPrefix);
            echo '<div class="content-text">' . text_to_html($text) . '</div>';
            if ($photo && ($imgSide === 'right' || $irLayout === 'stacked')) echo render_content_photo($photo, $ratio, $position, $alt, $pathPrefix);
            echo '</div>';
            break;

        /* ---- HERO / BANNER ---- */
        case 'hero':
            $heading    = $block['hero_heading']    ?? '';
            $subtext    = $block['hero_subtext']    ?? '';
            $btnText    = $block['hero_btn_text']   ?? '';
            $btnUrl     = $block['hero_btn_url']    ?? '';
            $bgImage    = $block['hero_bg_image']   ?? '';
            $bgColor    = $block['hero_bg_color']   ?? '';
            $textColor  = $block['hero_text_color'] ?? '#ffffff';
            $style = '';
            if ($bgImage) $style .= bg_style_vars($bgImage, $pathPrefix) . 'background-image:var(--bg);background-size:cover;background-position:var(--op);';
            if ($bgColor) $style .= 'background-color:' . h($bgColor) . ';';
            echo '<div class="content-block block-hero" style="' . $style . 'color:' . h($textColor) . ';"' . $anchorAttr . '>';
            echo '<div class="hero-inner">';
            if ($heading) echo '<h1 class="hero-heading">' . h($heading) . '</h1>';
            if ($subtext) echo '<p class="hero-subtext">' . h($subtext) . '</p>';
            if ($btnText) echo '<a href="' . h($btnUrl ?: '#') . '" class="hero-btn">' . h($btnText) . '</a>';
            echo '</div></div>';
            break;

        /* ---- HERO SPLIT (text left, image right with caption) ---- */
        case 'hero_split':
            $heading    = $block['hs_heading']     ?? '';
            $subtext    = $block['hs_subtext']     ?? '';
            $btnText    = $block['hs_btn_text']    ?? '';
            $btnUrl     = $block['hs_btn_url']     ?? '#';
            $photo      = $block['hs_photo']       ?? '';
            $photoAlt   = $block['hs_photo_alt']   ?? '';
            $caption1   = $block['hs_caption1']    ?? '';
            $caption2   = $block['hs_caption2']    ?? '';
            $bgColor    = resolve_color($block['hs_bg_color'] ?? '#f3f6f7', $block['hs_bg_color'] ?? '#f3f6f7');
            $bgPhoto    = $block['hs_bg_photo']    ?? '';
            $imgSide      = $block['hs_image_side']    ?? 'right';
            $mobileOrder  = $block['hs_mobile_order']  ?? '';
            $anchorOut    = $anchorAttr;
            $textColor = '#fff';
            if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $bgColor, $bgm)) {
                $lum = (hexdec($bgm[1]) * 299 + hexdec($bgm[2]) * 587 + hexdec($bgm[3]) * 114) / 255000;
                $textColor = $lum < 0.5 ? '#fff' : 'var(--color-heading,#111)';
            }
            if ($bgPhoto) {
                $bgPhotoSrc = photo_src($bgPhoto, $pathPrefix);
                $bgStyle = 'background:'.h($bgColor).';'.bg_style_vars($bgPhoto, $pathPrefix).'background-image:var(--bg);background-size:cover;background-position:var(--op);color:'.$textColor.';';
            } else {
                $bgStyle = 'background:'.h($bgColor).';color:'.$textColor.';';
            }
            $hsExtraClass = $mobileOrder === 'img_first' ? ' hs-mobile-img-first' : ($mobileOrder === 'text_first' ? ' hs-mobile-text-first' : '');
            echo '<div class="content-block block-hero-split"'.$anchorOut.' style="'.$bgStyle.'">';
            echo '<div class="container hs-inner'.$hsExtraClass.'">';
            // Build image column HTML
            $hsImgCol = '';
            if ($photo) {
                $photoSrc = photo_src($photo, $pathPrefix);
                // Mirrors site-template.php's <link rel=preload fetchpriority=high> for this
                // same image (only preloaded when this block is the page's lead AND there's
                // no hs_bg_photo competing for the LCP slot — see that file's comment). PSI's
                // "LCP request discovery" insight checks the <img> tag's own fetchpriority
                // attribute directly, not just the preload link, so both need to agree —
                // found via a real granitepmacademy.com pmp-bootcamp report flagging this
                // exact image as the LCP element without it.
                $hsIsLead = !$bgPhoto && !empty($GLOBALS['firstBlockHero']) && ($GLOBALS['firstBlockType'] ?? '') === 'hero_split';
                $hsImgCol .= '<div class="hs-image-wrap">';
                $hsImgCol .= '<img src="'.h($photoSrc).'" alt="'.h(resolve_shortcodes($photoAlt)).'" class="hs-image" '.img_ratio_attrs($photo, 4, 3).img_srcset($photo, $pathPrefix).($hsIsLead ? 'fetchpriority="high" ' : '').'style="'.img_focal_vars($photo).'object-position:var(--op);">';
                if ($caption1 || $caption2) {
                    $hsImgCol .= '<div class="hs-caption">';
                    if ($caption1) $hsImgCol .= '<div class="hs-caption-title">'.h($caption1).'</div>';
                    if ($caption2) $hsImgCol .= '<div class="hs-caption-sub">'.h($caption2).'</div>';
                    $hsImgCol .= '</div>';
                }
                $hsImgCol .= '</div>';
            }
            if ($imgSide === 'left') echo $hsImgCol;
            // Text column
            echo '<div class="hs-text">';
            $tagline = $block['hs_tagline'] ?? '';
            if ($heading) echo '<h1 class="hs-heading">'.resolve_shortcodes($heading).'</h1>';
            if ($tagline) echo '<div class="hs-tagline">'.resolve_shortcodes($tagline).'</div>';
            if ($subtext) echo '<div class="hs-subtext">'.text_to_html(resolve_shortcodes($subtext)).'</div>';
            $btn2Text = $block['hs_btn2_text'] ?? '';
            $btn2Url  = $block['hs_btn2_url']  ?? '#';
            if ($btnText || $btn2Text) {
                echo '<div class="hs-btn-row">';
                if ($btnText) echo '<a href="'.h($btnUrl).'" class="hs-btn">'.h($btnText).'</a>';
                if ($btn2Text) echo '<a href="'.h($btn2Url).'" class="hs-btn2">'.h($btn2Text).'</a>';
                echo '</div>';
            }
            echo '</div>';
            if ($imgSide !== 'left') echo $hsImgCol;
            echo '</div></div>';
            break;

        /* ---- FEATURE SPLIT (icon grid left, arched image right) ---- */
        case 'feature_split':
            $heading     = $block['fs_heading']    ?? '';
            $subtext     = $block['fs_subtext']    ?? '';
            $photo       = $block['fs_photo']      ?? '';
            $photoAlt    = $block['fs_photo_alt']  ?? '';
            $starText    = $block['fs_star_text']  ?? '';
            $bgColor     = $block['fs_bg_color']   ?? '#f3f6f7';
            $accentColor = $block['fs_accent']     ?? '#fd783b';
            if ($accentColor === 'highlight') $accentColor = 'var(--color-highlight)';
            if ($accentColor === 'accent')    $accentColor = 'var(--color-accent)';
            $items       = $block['fs_items']      ?? [];
            $imgSide     = $block['fs_image_side']   ?? 'right';
            $fsMobOrder  = $block['fs_mobile_order'] ?? '';
            $photoSrc    = '';
            if ($photo) {
                $photoSrc = photo_src($photo, $pathPrefix);
            }
            $hasIcons = !empty(array_filter($items, fn($i) => !empty($i['icon'])));

            $imgCol = '<div class="fs-right">';
            if ($photoSrc) $imgCol .= '<div class="fs-arch-wrap"><img src="'.h($photoSrc).'" alt="'.h($photoAlt).'" class="fs-arch-img" '.img_ratio_attrs($photo, 4, 3).img_srcset($photo, $pathPrefix).'loading="lazy" style="'.img_focal_vars($photo).'object-position:var(--op);"></div>';
            if ($starText) $imgCol .= '<div class="fs-star-badge"><span class="fs-stars">★★★★★</span><span class="fs-star-text">'.h($starText).'</span></div>';
            $imgCol .= '</div>';

            $fsMobClass = $fsMobOrder === 'img_first' ? ' fs-mobile-img-first' : ($fsMobOrder === 'text_first' ? ' fs-mobile-text-first' : '');
            $wrapClass = ($imgSide === 'left' ? 'fs-inner fs-img-left' : 'fs-inner') . $fsMobClass;
            echo '<div class="content-block block-feature-split"'.$anchorAttr.' style="background:'.h($bgColor).';">';
            echo '<div class="container '.$wrapClass.'">';

            if ($imgSide === 'left') echo $imgCol;

            // Content column
            echo '<div class="fs-left">';
            if ($heading) echo '<h2 class="fs-heading block-heading">'.h($heading).'</h2>';
            if ($subtext) echo '<p class="fs-subtext">'.h($subtext).'</p>';

            if ($hasIcons) {
                // Icon card grid
                echo '<div class="fs-grid">';
                foreach ($items as $item) {
                    $iIcon = $item['icon'] ?? ''; $iHead = $item['heading'] ?? '';
                    $iText = $item['text'] ?? ''; $iAlt  = $item['alt'] ?? '';
                    $iIconSrc = $iIcon ? (photo_src($iIcon, $pathPrefix)) : '';
                    echo '<div class="fs-item">';
                    if ($iIconSrc) echo '<img class="fs-item-icon" src="'.h($iIconSrc).'" alt="'.h($iAlt).'" '.img_intrinsic_attrs($iIcon).'loading="lazy">';
                    echo '<div class="fs-item-body">';
                    if ($iHead) echo '<h3 class="fs-item-heading" style="color:'.h($accentColor).';">'.h($iHead).'</h3>';
                    if ($iText) echo '<p class="fs-item-text">'.h($iText).'</p>';
                    echo '</div></div>';
                }
                echo '</div>';
            } else {
                // Bullet list (no icons)
                echo '<ul class="fs-bullet-list">';
                foreach ($items as $item) {
                    $iHead = $item['heading'] ?? ''; $iText = $item['text'] ?? '';
                    echo '<li>';
                    if ($iHead) echo '<strong>'.h($iHead).'</strong>';
                    if ($iHead && $iText) echo ' – ';
                    if ($iText) echo h($iText);
                    echo '</li>';
                }
                echo '</ul>';
            }


            echo '</div>';

            if ($imgSide !== 'left') echo $imgCol;

            echo '</div></div>';
            break;

        case 'feature_columns':
            $heading    = $block['fc_heading']    ?? '';
            $fcHeadTag  = in_array($block['fc_heading_level'] ?? '', ['h2','h3','h4']) ? $block['fc_heading_level'] : 'h2';
            $subheading = $block['fc_subheading'] ?? '';
            $cols       = $block['columns']       ?? [];
            $numCols    = max(2, min(4, (int)($block['fc_num_cols'] ?? 3)));
            $fcBg       = $block['fc_bg_color']   ?? '#f3f6f7';
            echo '<div class="content-block block-feature-columns"' . $anchorAttr . ' style="background:'.h($fcBg).';">';
            if ($heading) echo '<'.$fcHeadTag.' class="section-heading">' . h($heading) . '</'.$fcHeadTag.'>';
            if ($subheading) echo '<p class="section-subheading">' . h($subheading) . '</p>';
            echo '<div class="feature-grid feature-grid-' . $numCols . '">';
            foreach ($cols as $col) {
                $colIcon = $col['icon']    ?? '';
                $colImg  = $col['image']   ?? '';
                $colHead = $col['heading'] ?? '';
                $colText = $col['text']    ?? '';
                $colAlt  = $col['alt']     ?? '';
                echo '<div class="feature-col">';
                if ($colIcon) { $svg = sanitize_svg($colIcon); echo '<div class="feature-col-icon">' . ($svg !== false ? $svg : '') . '</div>'; }
                elseif ($colImg) echo '<img class="feature-icon" src="' . h($pathPrefix . $colImg) . '" alt="' . h($colAlt) . '" ' . img_intrinsic_attrs($colImg) . 'loading="lazy">';
                if ($colHead) echo '<h3 class="feature-col-heading">' . h($colHead) . '</h3>';
                if ($colText) echo '<div class="feature-col-text">' . text_to_html($colText) . '</div>';
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- SPLIT CTA (two panels side by side) ---- */
        case 'split_cta':
            $leftHeading  = $block['sc_left_heading']  ?? '';
            $leftText     = $block['sc_left_text']     ?? '';
            $leftBg       = $block['sc_left_bg']       ?? 'accent';   // 'accent' | 'header' | 'custom'
            $leftBgCustom = $block['sc_left_bg_custom']?? '#fd783b';
            $rightLabel   = $block['sc_right_label']   ?? '';
            $rightPhone   = $block['sc_right_phone']   ?? '';
            $rightPhoneUrl= $block['sc_right_phone_url']?? '';
            $rightBg      = $block['sc_right_bg']      ?? 'header';
            $rightBgCustom= $block['sc_right_bg_custom']?? '#120575';

            // Resolve background colors — use concrete hex values
            $leftBgHex  = resolve_color($leftBg,  $leftBgCustom);
            $rightBgHex = resolve_color($rightBg, $rightBgCustom);
            $leftStyle  = 'background:' . $leftBgHex  . ';';
            $rightStyle = 'background:' . $rightBgHex . ';';
            // .sc-heading/.sc-text/.sc-right-label/.sc-phone (style.src.css) hardcode white —
            // both panels' backgrounds are independently admin-configurable per side (accent/
            // header/footer/custom), so a fixed color can't be safe for every combination.
            $leftTextStyle  = 'color:' . contrast_text_color($leftBgHex)  . ';';
            $rightTextStyle = 'color:' . contrast_text_color($rightBgHex) . ';';

            echo '<div class="content-block block-split-cta"'.$anchorAttr.'>';
            // Left panel
            echo '<div class="sc-panel sc-left" style="'.$leftStyle.'">';
            if ($leftHeading) echo '<h2 class="sc-heading" style="'.$leftTextStyle.'">'.h($leftHeading).'</h2>';
            if ($leftText)    echo '<p class="sc-text" style="'.$leftTextStyle.'">'.h($leftText).'</p>';
            echo '</div>';
            // Right panel
            echo '<div class="sc-panel sc-right" style="'.$rightStyle.'">';
            if ($rightLabel) echo '<div class="sc-right-label" style="'.$rightTextStyle.'">'.h($rightLabel).'</div>';
            if ($rightPhone) {
                $tel = $rightPhoneUrl ?: 'tel:'.preg_replace('/[^0-9+]/', '', $rightPhone);
                echo '<a href="'.h($tel).'" class="sc-phone" style="'.$rightTextStyle.'">'.h($rightPhone).'</a>';
            }
            echo '</div>';
            echo '</div>';
            break;

        /* ---- CTA BUTTON ---- */
        case 'cta_button':
            $btnText    = $block['cta_text']       ?? 'Contact Us';
            $btnUrl     = $block['cta_url']        ?? '#';
            $subtext    = $block['cta_subtext']    ?? '';
            $align      = $block['cta_align']      ?? 'center';
            echo '<div class="content-block block-cta" style="text-align:' . h($align) . ';"' . $anchorAttr . '>';
            if ($subtext) echo '<p class="cta-subtext">' . h($subtext) . '</p>';
            echo '<a href="' . h($btnUrl) . '" class="cta-btn">' . h($btnText) . '</a>';
            echo '</div>';
            break;

        /* ---- IMAGE & TEXT SIDE BY SIDE ---- */
        case 'image_text':
            $imgSide  = $block['it_image_side'] ?? 'left';
            $itPhoto  = $block['it_photo']      ?? '';
            // The caption carries the picture's facts as TEXT, because everything inside the
            // image is pixels a crawler cannot read.
            $itCaption = trim((string) ($block['it_caption'] ?? ''));
            $itAlt    = $block['it_alt']        ?? '';
            $itRatio  = $block['it_ratio']      ?? 'landscape';
            $itPos    = $block['it_position']   ?? 'center';
            // Fall back to the generic AI-block fields (heading_text / text / heading_level)
            // when the it_* fields are empty, so an ai_block with ai_render_as="image_text"
            // renders its AI-written copy (which lands in heading_text/text). it_* still wins.
            $itHead   = ($block['it_heading'] ?? '') !== '' ? $block['it_heading'] : ($block['heading_text'] ?? '');
            $itLevel  = $block['it_heading_level'] ?? ($block['heading_level'] ?? 'h2');
            $itText   = ($block['it_text'] ?? '') !== '' ? $block['it_text'] : ($block['text'] ?? '');
            $itBtn    = $block['it_btn_text']   ?? '';
            $itBtnUrl = $block['it_btn_url']    ?? '';
            $layout   = ($imgSide === 'right') ? 'image-right' : 'image-left';
            // Stacked: text across the full width, image beneath. Same option image_left and
            // image_right already have, and the same layout-stacked class — a wide image (a
            // chart, a diagram) squeezed into half the width shrinks BOTH halves, so the text
            // becomes a narrow column and the picture becomes unreadable.
            $itStacked = ($block['it_layout'] ?? 'side') === 'stacked';
            // A wide image stacks itself, whatever the page asked for. With charts rotating per
            // domain the shape is unknown at authoring time, so this has to be decided here.
            if (!$itStacked && $itPhoto && photo_is_wide($itPhoto)) $itStacked = true;
            echo '<div class="content-block ' . $layout . ($itStacked ? ' layout-stacked' : '') . '"' . $anchorAttr . '>';
            if ($imgSide === 'left' && $itPhoto && !$itStacked) echo render_content_photo($itPhoto, $itRatio, $itPos, $itAlt, $pathPrefix, $itCaption);
            echo '<div class="content-text">';
            if ($itHead) echo '<' . h($itLevel) . ' class="block-heading">' . h($itHead) . '</' . h($itLevel) . '>';
            if ($itText) echo text_to_html($itText);
            if ($itBtn)  echo '<a href="' . h($itBtnUrl ?: '#') . '" class="cta-btn cta-btn-sm">' . h($itBtn) . '</a>';
            echo '</div>';
            if ($itPhoto && ($itStacked || $imgSide === 'right')) echo render_content_photo($itPhoto, $itRatio, $itPos, $itAlt, $pathPrefix, $itCaption);
            echo '</div>';
            break;

        /* ---- FAQ / ACCORDION ---- */
        case 'faq':
            $heading = $block['faq_heading'] ?? '';
            $items   = $block['faq_items']   ?? [];
            $faqCols = (int)($block['faq_cols'] ?? 1);
            $faqId   = 'faq_' . substr(md5(serialize($block)), 0, 6);
            echo '<div class="content-block block-faq"' . $anchorAttr . '>';
            if ($heading) echo '<h2 class="section-heading">' . h($heading) . '</h2>';
            $listClass = $faqCols === 2 ? 'faq-list faq-two-col' : 'faq-list';
            echo '<div class="' . $listClass . '" id="' . $faqId . '">';
            foreach ($items as $idx => $item) {
                $q = $item['question'] ?? '';
                $a = $item['answer']   ?? '';
                if ($q === '' && $a === '') continue;
                $uid = $faqId . '_' . $idx;
                echo '<div class="faq-item">';
                echo '<button class="faq-question" onclick="toggleFaq(\'' . $uid . '\')" aria-expanded="false">';
                echo h($q) . '<span class="faq-icon">+</span></button>';
                echo '<div class="faq-answer" id="' . $uid . '" hidden>' . text_to_html($a) . '</div>';
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- CUSTOM HTML ---- */
        case 'custom_html':
            $html = apply_course_shortcodes($block['html'] ?? '');
            $html = filter_hook('shortcode_content', $html, $pathPrefix);
            if ($html !== '') {
                // If a plugin returned a full content-block, echo it raw to avoid wrapper nesting.
                if (preg_match('/^\s*<div[^>]*class="[^"]*\bcontent-block\b/', $html)) {
                    // Raw path skips the wrapper (and thus $anchorAttr) — inject the anchor id
                    // into that first div so in-page links (e.g. nav "#services") still work.
                    //
                    // ONLY when that div has no id of its own. Injecting unconditionally put a
                    // SECOND id on the same element:
                    //
                    //   <div id="pest_services" class="content-block block-links-grid" id="water_services">
                    //
                    // HTML keeps the first id and discards the rest, so the anchor the nav
                    // actually points at silently stopped existing. grep found it in the file,
                    // the browser's DOM did not have it, and the link did nothing. It hit every
                    // page whose shortcode emits its own id — which is all of them for
                    // [services_links]. The homepage worked only because its block carries no
                    // stale anchor to collide with.
                    if (!empty($block['anchor'])
                        && !preg_match('/^\s*<div[^>]*\sid\s*=/i', $html)) {
                        $html = preg_replace('/<div/', '<div id="' . h($block['anchor']) . '"', $html, 1);
                    }
                    echo $html;
                } else {
                    echo '<div class="content-block block-custom-html"' . $anchorAttr . '>';
                    echo $html;
                    echo '</div>';
                }
            }
            break;

        /* ---- TWO-COLUMN HTML ---- */
        case 'html_two_col':
            $leftHtml  = $block['htc_left']  ?? '';
            $rightHtml = $block['htc_right'] ?? '';
            $htcBg     = $block['htc_bg']    ?? '';
            $bgStyle   = $htcBg ? ' style="background:' . h($htcBg) . ';"' : '';
            echo '<div class="content-block block-html-two-col"' . $anchorAttr . $bgStyle . '>';
            echo '<div class="htc-grid">';
            echo '<div class="htc-col">' . $leftHtml . '</div>';
            echo '<div class="htc-col">' . $rightHtml . '</div>';
            echo '</div></div>';
            break;

        /* ---- CTA CARD ---- */
        case 'cta_card':
            $heading   = $block['cc_heading']   ?? '';
            $text      = $block['cc_text']      ?? '';
            $checklist = $block['cc_checklist'] ?? '';
            $btnText   = $block['cc_btn_text']  ?? '';
            $btnUrl    = $block['cc_btn_url']   ?? '#';
            $btnStyle  = $block['cc_btn_style'] ?? 'outline';
            $bg        = $block['cc_bg']        ?? 'accent';
            $bgCustom  = $block['cc_bg_custom'] ?? '#fd783b';
            $radius    = $block['cc_radius']    ?? '12';
            $align     = $block['cc_align']     ?? 'split'; // split | center

            $ccSkin  = $block['skin'] ?? '';
            $bgStyle = $ccSkin !== '' ? "var(--skin-{$ccSkin}-bg)" : resolve_color($bg, $bgCustom);

            $ccChecklistHtml = '';
            if ($checklist) {
                $ccItems = array_filter(array_map('trim', explode("\n", $checklist)));
                if ($ccItems) {
                    $ccChecklistHtml = '<ul style="list-style:none;padding:0;margin:16px 0 0;text-align:left;">';
                    foreach ($ccItems as $ccItem) {
                        $ccChecklistHtml .= '<li style="display:flex;align-items:flex-start;gap:10px;margin-bottom:10px;">'
                            . '<span style="color:var(--color-success);font-size:1.15rem;flex-shrink:0;line-height:1.4;">✓</span>'
                            . '<span>' . h($ccItem) . '</span>'
                            . '</li>';
                    }
                    $ccChecklistHtml .= '</ul>';
                }
            }

            if ($align === 'center') {
                echo '<div class="content-block block-cta-card"'.$anchorAttr.'>';
                echo '<div class="cc-box cc-centered" style="background:'.$bgStyle.';border-radius:'.h($radius).'px;text-align:center;">';
                if ($heading) echo '<h2 class="cc-heading">'.h($heading).'</h2>';
                if ($text)    echo '<p class="cc-text" style="max-width:860px;margin:0 auto;">'.h($text).'</p>';
                if ($ccChecklistHtml) echo '<div style="max-width:560px;margin:0 auto;">'.$ccChecklistHtml.'</div>';
                if ($btnText) echo '<a href="'.h($btnUrl).'" class="cc-btn cc-btn-'.h($btnStyle).'" style="margin-top:20px;">'.h($btnText).'</a>';
                echo '</div></div>';
            } else {
                echo '<div class="content-block block-cta-card"'.$anchorAttr.'>';
                echo '<div class="container">';
                echo '<div class="cc-box" style="background:'.$bgStyle.';border-radius:'.h($radius).'px;">';
                echo '<div class="cc-left">';
                if ($heading) echo '<h2 class="cc-heading">'.h($heading).'</h2>';
                if ($text)    echo '<p class="cc-text">'.h($text).'</p>';
                if ($ccChecklistHtml) echo $ccChecklistHtml;
                echo '</div>';
                if ($btnText) {
                    $btnClass = $btnStyle === 'filled' ? 'cc-btn cc-btn-filled' : 'cc-btn cc-btn-outline';
                    echo '<div class="cc-right"><a href="'.h($btnUrl).'" class="'.$btnClass.'">'.h($btnText).'</a></div>';
                }
                echo '</div></div></div>';
            }
            break;

        /* ---- MAP + INFO ---- */
        case 'map_info':
            $mapHeading  = $block['mi_map_heading']  ?? '';
            $mapEmbed    = $block['mi_map_embed']     ?? '';
            $infoHeading = $block['mi_info_heading']  ?? '';
            $infoText    = $block['mi_info_text']     ?? '';
            $infoPhoto   = $block['mi_info_photo']    ?? '';
            $infoAlt     = $block['mi_info_alt']      ?? '';
            $infoCredit  = $block['mi_info_credit']   ?? '';
            $headColor   = $block['mi_head_color']    ?? 'header';
            $headColorC  = $block['mi_head_color_custom'] ?? '#120575';
            // Which side the map sits on — 'left' (default), 'right', or 'top'.
            //
            // 'top' exists for the Area Map plugin's diagram, which is a WIDE image (a diagram
            // plus a column of nearby towns). Squeezed into a half-width panel the town list
            // becomes unreadable, so this runs it full width across the top and puts the city
            // text and photo side by side underneath.
            $mapSide = in_array($block['mi_map_side'] ?? 'left', ['left', 'right', 'top'], true)
                ? $block['mi_map_side'] : 'left';
            $stacked = ($mapSide === 'top');

            $headStyle = resolve_color($headColor, $headColorC);

            $infoPhotoSrc = '';
            if ($infoPhoto) {
                $infoPhotoSrc = photo_src($infoPhoto, $pathPrefix);
            }

            // Build each panel, then emit in the order dictated by $mapSide.
            $mapPanel = '<div class="mi-panel mi-map-panel">';
            if ($mapHeading) $mapPanel .= '<h2 class="mi-heading" style="color:'.$headStyle.';">'.h($mapHeading).'</h2>';
            if ($mapEmbed)   $mapPanel .= '<div class="mi-map-wrap">'.$mapEmbed.'</div>';
            $mapCaption = trim((string) ($block['mi_map_caption'] ?? ''));
            if ($mapEmbed && $mapCaption !== '') {
                $mapPanel .= '<p class="mi-map-caption">'.h($mapCaption).'</p>';
            }
            // A trust/UX link to the real Google Maps listing — opens in a new tab so it
            // doesn't carry the visitor off the page they were reading.
            $mapLink = trim((string) ($block['mi_map_link'] ?? ''));
            $mapLinkText = trim((string) ($block['mi_map_link_text'] ?? '')) ?: 'View on Google Maps ↗';
            if ($mapEmbed && $mapLink !== '') {
                $mapPanel .= '<p class="mi-map-link"><a href="'.h($mapLink).'" target="_blank" rel="noopener noreferrer">'.h($mapLinkText).'</a></p>';
            }
            $mapPanel .= '</div>';

            $photoHtml = '';
            if ($infoPhotoSrc) {
                $photoHtml .= '<img src="'.h($infoPhotoSrc).'" alt="'.h($infoAlt).'" class="mi-photo" '.img_intrinsic_attrs($infoPhoto).img_srcset($infoPhoto, $pathPrefix).'loading="lazy">';
                // #999 measured 2.84:1 against white (fails AA's 4.5:1 at this 11px size) —
                // confirmed live on gannmoldremediation.com. #666 clears it (5.74:1) while
                // still reading as a muted, secondary caption.
                if ($infoCredit) $photoHtml .= '<p class="mi-credit" style="font-size:11px;color:#666;margin-top:6px;">'.h($infoCredit).'</p>';
            }

            $infoPanel = '<div class="mi-panel mi-info-panel">';
            if ($infoHeading) $infoPanel .= '<h2 class="mi-heading" style="color:'.$headStyle.';">'.h($infoHeading).'</h2>';
            // text_to_html renders multi-paragraph plain text (and passes through AI <p> HTML)
            $textHtml = $infoText ? '<div class="mi-text">'.text_to_html($infoText).'</div>' : '';
            if ($stacked && $textHtml && $photoHtml) {
                // Text left, photo right — the panel is full width here, so stacking them
                // would leave a very long column of prose above a lone picture.
                $infoPanel .= '<div class="mi-info-split">'.$textHtml.'<div>'.$photoHtml.'</div></div>';
            } else {
                $infoPanel .= $textHtml.$photoHtml;
            }
            $infoPanel .= '</div>';

            echo '<div class="content-block block-map-info"'.$anchorAttr.'>';
            echo '<div class="container mi-grid'.($stacked ? ' mi-stacked' : '').'">';
            echo $mapSide === 'right' ? $infoPanel.$mapPanel : $mapPanel.$infoPanel;
            echo '</div></div>';
            break;

        /* ---- LINKS GRID ---- */
        case 'links_grid':
            $heading  = $block['lg_heading']  ?? '';
            $subtext  = $block['lg_subtext']  ?? '';
            $subLabel = $block['lg_sublabel'] ?? '';
            $photo    = $block['lg_photo']    ?? '';
            $photoAlt = $block['lg_photo_alt']?? '';
            $cols     = max(2, min(6, (int)($block['lg_cols'] ?? 5)));
            $overlay  = $block['lg_overlay']  ?? '0.6';
            $links    = $block['lg_links']    ?? [];
            $style    = $block['lg_style']    ?? 'dark'; // dark | light
            $bgColor  = $block['lg_bg_color'] ?? '#ffffff';
            $accentC  = $block['lg_accent']   ?? 'accent';
            $accentCC = $block['lg_accent_custom'] ?? '#fd783b';

            $accentStyle = resolve_color($accentC, $accentCC);

            $photoSrc = '';
            if ($photo) {
                $photoSrc = photo_src($photo, $pathPrefix);
            }

            if ($style === 'light') {
                // Light style: white bg, dark text, gray bordered boxes
                echo '<div class="content-block block-links-grid block-links-light"'.$anchorAttr.' style="background:'.h($bgColor).';">';
                echo '<div class="container">';
                if ($subLabel || $heading) {
                    echo '<div class="lg-light-header">';
                    if ($subLabel) echo '<div class="lg-sublabel" style="color:'.$accentStyle.';">'.h($subLabel).'</div>';
                    if ($heading)  echo '<h2 class="lg-light-heading">'.h($heading).'</h2>';
                    echo '</div>';
                }
                echo '<div class="lg-grid lg-light-grid lg-cols-'.$cols.'">';
                foreach ($links as $link) {
                    $label = $link['label'] ?? ''; $url = $link['url'] ?? '#';
                    if (!$label) continue;
                    echo '<a href="'.h($url).'" class="lg-light-link">'.h($label).'</a>';
                }
                echo '</div></div></div>';
            } else {
                // Dark style: bg image with overlay
                $bgStyle = $photoSrc
                    ? 'background-image:url('.h($photoSrc).');background-size:cover;background-position:center;'
                    : 'background:var(--color-media-fallback);';
                echo '<div class="content-block block-links-grid"'.$anchorAttr.' style="'.$bgStyle.'">';
                echo '<div class="lg-overlay" style="background:rgba(0,0,0,'.h($overlay).');">';
                if ($heading || $subtext) {
                    echo '<div class="lg-header container">';
                    if ($heading) echo '<h2 class="lg-heading">'.h($heading).'</h2>';
                    if ($subtext) echo '<p class="lg-subtext">'.h($subtext).'</p>';
                    echo '</div>';
                }
                echo '<div class="lg-grid-wrap container">';
                echo '<div class="lg-grid lg-cols-'.$cols.'">';
                foreach ($links as $link) {
                    $label = $link['label'] ?? ''; $url = $link['url'] ?? '#';
                    if (!$label) continue;
                    echo '<a href="'.h($url).'" class="lg-link">'.h($label).'</a>';
                }
                echo '</div></div>';
                echo '</div></div>';
            }
            break;

        /* ---- CTA BANNER ---- */
        case 'email_banner':
            $ebHeading     = $block['eb_heading']       ?? '';
            $ebSubtext     = $block['eb_subtext']       ?? '';
            $ebBg          = $block['eb_bg']            ?? '#2563eb';
            $ebPlaceholder = $block['eb_placeholder']   ?? 'Enter your email';
            $ebBtnText     = $block['eb_btn_text']      ?? 'Get My Free Exam →';
            $ebBtnUrl      = $block['eb_btn_url']       ?? '#';
            $ebFormAction  = $block['eb_form_action']   ?? '';
            $ebBadgeImg    = $block['eb_badge_image']   ?? '';
            $ebBadgeText   = $block['eb_badge_text']    ?? '';
            $ebSkin  = $block['skin'] ?? '';
            $ebBgOut = $ebSkin !== '' ? "var(--skin-{$ebSkin}-bg)" : h($ebBg);
            echo '<div class="content-block block-email-banner"'.$anchorAttr.' style="background:'.$ebBgOut.';">';
            echo '<div class="container">';
            echo '<div class="eb-inner">';
            echo '<div class="eb-left">';
            if ($ebHeading) echo '<h2 class="eb-heading">'.h(resolve_shortcodes($ebHeading)).'</h2>';
            if ($ebSubtext) echo '<p class="eb-subtext">'.h($ebSubtext).'</p>';
            echo '</div>';
            echo '<div class="eb-right">';
            $formAction = $ebFormAction ?: h($ebBtnUrl);
            echo '<form class="eb-form" action="'.h($ebFormAction).'" method="post" target="_blank">';
            echo '<input class="eb-input" type="email" name="email" placeholder="'.h($ebPlaceholder).'" required>';
            echo '<a href="'.h($ebBtnUrl).'" class="eb-btn">'.h($ebBtnText).'</a>';
            echo '</form>';
            if ($ebBadgeImg || $ebBadgeText) {
                echo '<div class="eb-trust">';
                if ($ebBadgeImg) echo '<img class="eb-badge-img" src="'.h($pathPrefix.$ebBadgeImg).'" alt="PMI badge" '.img_intrinsic_attrs($ebBadgeImg).'loading="lazy">';
                if ($ebBadgeText) echo '<span class="eb-badge-text">'.h($ebBadgeText).'</span>';
                echo '</div>';
            }
            echo '</div></div></div></div>';
            break;

        case 'cta_banner':
            $text      = $block['cb_text']       ?? '';
            $cbHeadTag = in_array($block['cb_heading_level'] ?? '', ['h2','h3','h4']) ? $block['cb_heading_level'] : 'h2';
            $subtext   = $block['cb_subtext']    ?? '';
            $btnText   = $block['cb_btn_text']   ?? '';
            $btnUrl    = $block['cb_btn_url']    ?? '#';
            $bg        = $block['cb_bg']         ?? 'accent';
            $bgCustom  = $block['cb_bg_custom']  ?? '#fd783b';
            $textColor = $block['cb_text_color'] ?? '#ffffff';
            $padding   = $block['cb_padding']    ?? 'normal'; // compact | normal | large

            // Defaults to 'dark', not '' — every cta_banner, on every niche present or future,
            // renders dark-bg/white-heading/white-button/dark-button-text unless a specific
            // block instance explicitly overrides 'skin'. A per-site data edit (setting
            // "skin": "accent" or similar in one master) would have fixed only that one
            // instance; this is the block's own default, so it never needs repeating.
            $cbSkin = $block['skin'] ?? 'dark';
            if ($cbSkin !== '') {
                $bgStyle   = "var(--skin-{$cbSkin}-bg)";
                $textColor = "var(--skin-{$cbSkin}-text)";
                // Button text normally reuses the section's own background as its
                // color — correct for light/subtle/dark, where "heading" (the
                // button's bg) sits at the OPPOSITE pole from "bg" (light section
                // gets a dark button, dark section gets a light button), so the
                // section's bg color reads fine as text on top of it.
                //
                // Accent is its own case, and not just because its "heading" reads
                // muddy as button text — since the WCAG heading-contrast fix
                // (ms_derive_skin_colors), accent's "heading" is WCAG-conditional and
                // can legitimately BE white on some domains (correct for real heading
                // TEXT sitting on a bright accent background). Reusing that same value
                // as THIS button's own background assumed it was always dark; paired
                // with the button's white text, a domain where heading resolved to
                // white produced an invisible white-on-white button — confirmed live
                // on baileyrestoration.com (Santa Clarita, CA, accent #E02020). Use
                // the always-dark, unconditional dark-skin background instead — it
                // isn't derived from the accent heading pick at all, so it can't
                // collide with this button's white text on any domain.
                //
                // $btnFg for 'accent' must pair with THIS button's own background
                // ($btnBg, --skin-dark-bg) — NOT with --skin-accent-text, which is
                // contrast-safe against the ACCENT color, a different background
                // entirely. Reusing it here was a second instance of the same mistake
                // this comment already walked through once for $btnBg: it only read
                // as correct while --skin-accent-text was unconditionally white (safe
                // on dark either way). Since the WCAG accent-text fix made it
                // domain-conditional (ms_derive_skin_colors), a domain where it
                // resolves dark produces dark-on-dark here — confirmed live on
                // gannmoldremediation.com. --skin-dark-heading is unconditionally
                // white (ms_derive_skin_colors hardcodes skins.dark.heading), so it
                // always contrasts against --skin-dark-bg regardless of domain.
                $btnBg = $cbSkin === 'accent' ? 'var(--skin-dark-bg)' : "var(--skin-{$cbSkin}-heading)";
                $btnFg = $cbSkin === 'accent' ? 'var(--skin-dark-heading)' : "var(--skin-{$cbSkin}-bg)";
            } else {
                $bgStyle = resolve_color($bg, $bgCustom);
                $btnBg   = $textColor;
                $btnFg   = $bgStyle;
            }

            $paddingMap = ['compact' => '20px 0', 'normal' => '32px 0', 'large' => '56px 0'];
            $paddingStyle = $paddingMap[$padding] ?? '32px 0';

            echo '<div class="content-block block-cta-banner"'.$anchorAttr
                .' style="background:'.$bgStyle.';padding:'.$paddingStyle.';text-align:center;">';
            echo '<div class="container">';
            // !important on both: a generic rule styles every h1-h4 inside a
            // .skin-accent/.skin-dark/etc section from that skin's own "heading"
            // color (assets/css/style.src.css), meant for blocks that don't pick
            // their own heading color. This block already computes $textColor
            // deliberately per skin above — for the 'accent' skin specifically,
            // "heading" is now a dark brand color (see the cta_banner skins fix)
            // while $textColor is the section's own light text, so without
            // !important here the generic rule silently wins and the text goes
            // dark-on-dark instead of the light color this block actually chose.
            if ($text)    echo '<'.$cbHeadTag.' class="cb-text" style="color:'.h($textColor).' !important;">'.h($text).'</'.$cbHeadTag.'>';
            if ($subtext) echo '<p class="cb-subtext" style="color:'.h($textColor).' !important;">'.h($subtext).'</p>';
            if ($btnText) echo '<a href="'.h($btnUrl).'" class="cb-btn" style="color:'.h($btnFg).';background:'.h($btnBg).';">'.h($btnText).'</a>';
            echo '</div></div>';
            break;

        /* ---- STICKY CTA BAR ---- */
        case 'sticky_cta':
            $scText     = $block['sc_text']       ?? '';
            $scBtnText  = $block['sc_btn_text']   ?? '';
            $scBtnUrl   = sanitize_url($block['sc_btn_url'] ?? '#');
            $scBg       = $block['sc_bg']         ?? 'accent';
            $scBgCustom = $block['sc_bg_custom']  ?? '#fd783b';
            $scTextColor = $block['sc_text_color'] ?? '#ffffff';
            if ($scText === '' && $scBtnText === '') break;

            $scBgStyle = resolve_color($scBg, $scBgCustom);
            echo '<div class="sticky-cta-bar" style="background:'.h($scBgStyle).';color:'.h($scTextColor).';">';
            echo '<div class="sticky-cta-inner">';
            if ($scText !== '') echo '<span class="sticky-cta-text">'.h($scText).'</span>';
            if ($scBtnText !== '') echo '<a class="sticky-cta-btn" href="'.h($scBtnUrl).'" style="color:'.h($scBgStyle).';">'.h($scBtnText).'</a>';
            echo '<button type="button" class="sticky-cta-close" aria-label="Dismiss" onclick="dismissStickyCta(this)">&times;</button>';
            echo '</div></div>';
            break;

        /* ---- FAQ TWO COLUMN ---- */
        case 'faq_two_col':
            $heading     = $block['fq_heading']    ?? '';
            $fqHeadTag   = in_array($block['fq_heading_level'] ?? '', ['h2','h3','h4']) ? $block['fq_heading_level'] : 'h2';
            $items       = $block['fq_items']      ?? [];
            $bgColor     = $block['fq_bg_color']   ?? '#ffffff';
            $headColor   = $block['fq_head_color'] ?? 'header';
            $headColorC  = $block['fq_head_color_custom'] ?? '#120575';
            $iconBg      = $block['fq_icon_bg']    ?? 'accent';
            $iconBgC     = $block['fq_icon_bg_custom'] ?? '#fd783b';
            $itemBg      = $block['fq_item_bg']    ?? '#f0f2f8';

            $headStyle = resolve_color($headColor, $headColorC);
            $iconStyle = resolve_color($iconBg, $iconBgC);

            $uid = 'fq_'.substr(md5(serialize($block)),0,6);

            $fqSkin   = $block['skin'] ?? '';
            $fqOpen   = !empty($block['fq_open']);   // start expanded (answers visible, no click)
            $fqBgOut  = $fqSkin !== '' ? "var(--skin-{$fqSkin}-bg)" : h($bgColor);
            echo '<div class="content-block block-faq-two-col"'.$anchorAttr.' style="background:'.$fqBgOut.';">';
            echo '<div class="container">';
            if ($heading) echo '<'.$fqHeadTag.' class="fq-heading" style="color:'.$headStyle.';">'.h($heading).'</'.$fqHeadTag.'>';
            echo '<div class="fq-grid" id="'.$uid.'">';
            foreach ($items as $qi => $item) {
                $q = $item['question'] ?? '';
                $a = $item['answer']   ?? '';
                if (!$q) continue;
                $iid = $uid.'_'.$qi;
                echo '<div class="fq-item" style="background:'.h($itemBg).';">';
                echo '<button class="fq-btn" onclick="toggleFq(\''.$iid.'\')" aria-expanded="'.($fqOpen ? 'true' : 'false').'">';
                echo '<span class="fq-icon" style="background:'.$iconStyle.';">'.($fqOpen ? '&#8722;' : '+').'</span>';
                echo '<span class="fq-question">'.h($q).'</span>';
                echo '</button>';
                echo '<div class="fq-answer" id="'.$iid.'"'.($fqOpen ? '' : ' hidden').'>'.text_to_html($a).'</div>';
                echo '</div>';
            }
            echo '</div></div></div>';
            break;

        /* ---- IMAGE FEATURES ---- */
        case 'image_features':
            $heading     = $block['if_heading']     ?? '';
            $intro       = $block['if_intro']       ?? '';
            $closing     = $block['if_closing']     ?? '';
            $photo       = $block['if_photo']       ?? '';
            $photoAlt    = $block['if_photo_alt']   ?? '';
            $phoneLabel  = $block['if_phone_label'] ?? '';
            $phone       = $block['if_phone']       ?? '';
            $phoneUrl    = $block['if_phone_url']   ?? '';
            $features    = $block['if_features']    ?? [];
            $bgColor     = $block['if_bg_color']    ?? '#f3f6f7';
            $checkColor  = $block['if_check_color'] ?? 'accent';
            $checkColorC = $block['if_check_color_custom'] ?? '#fd783b';
            $headColor   = $block['if_head_color']  ?? 'header';
            $headColorC  = $block['if_head_color_custom']  ?? '#120575';

            $checkBg   = resolve_color($checkColor, $checkColorC);
            $headStyle = resolve_color($headColor,  $headColorC);

            $photoSrc = '';
            if ($photo) {
                $photoSrc = photo_src($photo, $pathPrefix);
            }
            $tel = $phoneUrl ?: ('tel:'.preg_replace('/[^0-9+]/', '', $phone));
            $ifMobOrder  = $block['if_mobile_order'] ?? '';
            $ifMobClass  = $ifMobOrder === 'img_first' ? ' if-mobile-img-first' : ($ifMobOrder === 'text_first' ? ' if-mobile-text-first' : '');

            echo '<div class="content-block block-image-features"'.$anchorAttr.' style="background:'.h($bgColor).';">';
            echo '<div class="container if-inner'.$ifMobClass.'">';

            // LEFT: photo
            if ($photoSrc) {
                echo '<div class="if-photo-wrap">';
                echo '<img src="'.h($photoSrc).'" alt="'.h(resolve_shortcodes($photoAlt)).'" class="if-photo" '.img_ratio_attrs($photo, 4, 3).img_srcset($photo, $pathPrefix).'loading="lazy" style="'.img_focal_vars($photo).'object-position:var(--op);">';
                echo '</div>';
            }

            // RIGHT: content
            echo '<div class="if-content">';
            if ($heading) echo '<h2 class="if-heading" style="color:'.$headStyle.';">'.h($heading).'</h2>';
            if ($intro)   echo '<div class="if-intro">'.h(resolve_shortcodes($intro)).'</div>';

            // 2×2 feature grid
            if (!empty($features)) {
                echo '<div class="if-features-grid">';
                foreach ($features as $feat) {
                    echo '<div class="if-feature-box">';
                    echo '<span class="if-check" style="background:'.$checkBg.';">✓</span>';
                    echo '<span class="if-feat-text" style="color:'.$headStyle.';">'.h($feat).'</span>';
                    echo '</div>';
                }
                echo '</div>';
            }

            if ($closing) echo '<p class="if-closing">'.h(resolve_shortcodes($closing)).'</p>';

            // Phone CTA row
            if ($phone) {
                echo '<div class="if-phone-row">';
                echo '<a href="'.h($tel).'" class="if-phone-icon" style="background:'.$checkBg.';">📞</a>';
                echo '<div class="if-phone-info">';
                if ($phoneLabel) echo '<div class="if-phone-label">'.h($phoneLabel).'</div>';
                echo '<a href="'.h($tel).'" class="if-phone-number" style="color:'.$headStyle.';">'.h($phone).'</a>';
                echo '</div></div>';
            }

            echo '</div></div></div>';
            break;

        /* ---- WIDE BANNER ---- */
        case 'wide_banner':
            $badge      = $block['wb_badge']      ?? '';
            $heading    = $block['wb_heading']    ?? '';
            $wbHeadTag  = in_array($block['wb_heading_level'] ?? '', ['h2','h3','h4']) ? $block['wb_heading_level'] : 'h2';
            $subtext    = $block['wb_subtext']    ?? '';
            $btnText    = $block['wb_btn_text']   ?? '';
            $btnUrl     = $block['wb_btn_url']    ?? '#';
            $photo      = $block['wb_photo']      ?? '';
            $photoAlt   = $block['wb_photo_alt']  ?? '';
            $overlayOpacity = $block['wb_overlay'] ?? '0.55';
            $badgeBg    = $block['wb_badge_bg']   ?? 'accent';
            $badgeBgC   = $block['wb_badge_bg_custom'] ?? '#fd783b';
            $btnStyle   = $block['wb_btn_style']  ?? 'filled';

            $badgeBgStyle = resolve_color($badgeBg, $badgeBgC);
            $badgeTextStyle = contrast_text_color($badgeBgStyle);

            // 'custom' (the default, for backward compatibility with blocks saved before
            // wb_bg_mode existed) uses wb_bg_color literally, same as always. Any other mode
            // tracks the theme via resolve_color(), same as the badge above — otherwise a
            // block set to look like a "dark themed" banner freezes at whatever the theme's
            // dark color happened to be on the day it was picked, and visibly clashes the
            // next time the theme changes (this was a real, live bug: pest-template and
            // water-site both had this literal hex frozen from an old navy-blue theme, still
            // showing navy after both sites switched to a green/blue theme).
            $bgMode  = $block['wb_bg_mode']  ?? 'custom';
            $bgColor = ($bgMode !== 'custom') ? resolve_color($bgMode, $block['wb_bg_color'] ?? '') : ($block['wb_bg_color'] ?? '');

            $photoSrc = '';
            if ($photo) {
                $photoSrc = photo_src($photo, $pathPrefix);
            }

            // wide_banner is never this page's lead block (site-template.php's
            // $firstBlockHero list is hero/hero_split/hero_grid/hero_video only), so its
            // background photo is always safe to defer — see the data-bg-lazy comment
            // on hero_grid below for why this matters and how the deferral works.
            $wbBgLazyAttr = '';
            if ($photoSrc) {
                $bgStyle = bg_style_vars($photo, $pathPrefix).'background-size:cover;background-position:var(--op);';
                $wbBgLazyAttr = ' data-bg-lazy="1"';
                $overlayStyle = 'background:rgba(0,0,0,'.h($overlayOpacity).');';
            } elseif ($bgColor) {
                $bgStyle = 'background:'.h($bgColor).';';
                $overlayStyle = '';
            } else {
                $bgStyle = 'background:var(--color-media-fallback);';
                $overlayStyle = 'background:rgba(0,0,0,'.h($overlayOpacity).');';
            }

            $wbCentered = ($block['wb_centered'] ?? false) || !$btnText;
            echo '<div class="content-block block-wide-banner"'.$anchorAttr.$wbBgLazyAttr.' style="'.$bgStyle.'">';
            echo '<div class="wb-overlay"'.($overlayStyle ? ' style="'.$overlayStyle.'"' : '').'>';

            if ($wbCentered) {
                // Centered layout: single column, all content centered
                echo '<div class="container" style="text-align:center;">';
                if ($badge)   echo '<span class="wb-badge" style="display:inline-block;margin-bottom:12px;background:'.$badgeBgStyle.';color:'.$badgeTextStyle.';">'.h($badge).'</span>';
                if ($heading) echo '<'.$wbHeadTag.' class="wb-heading" style="text-align:center;">'.h($heading).'</'.$wbHeadTag.'>';
                if ($subtext) echo '<p class="wb-subtext" style="max-width:780px;margin:0 auto;text-align:center;">'.h($subtext).'</p>';
                if ($btnText) {
                    $btnClass = $btnStyle === 'filled' ? 'wb-btn wb-btn-filled' : 'wb-btn wb-btn-outline';
                    $btnInlineStyle = $btnStyle === 'filled' ? 'background:'.h($badgeBgStyle).';color:'.$badgeTextStyle.';' : '';
                    echo '<div style="margin-top:24px;text-align:center;"><a href="'.h($btnUrl).'" class="'.$btnClass.'" style="display:inline-block;'.$btnInlineStyle.'">'.h($btnText).'</a></div>';
                }
                echo '</div>';
            } else {
                // Split layout: text left, button right
                echo '<div class="container wb-inner">';
                echo '<div class="wb-left">';
                if ($badge)   echo '<span class="wb-badge" style="background:'.$badgeBgStyle.';color:'.$badgeTextStyle.';">'.h($badge).'</span>';
                if ($heading) echo '<h2 class="wb-heading">'.h($heading).'</h2>';
                if ($subtext) echo '<p class="wb-subtext">'.h($subtext).'</p>';
                echo '</div>';
                if ($btnText) {
                    $btnClass = $btnStyle === 'filled' ? 'wb-btn wb-btn-filled' : 'wb-btn wb-btn-outline';
                    $btnInlineStyle = $btnStyle === 'filled' ? 'background:'.h($badgeBgStyle).';color:'.$badgeTextStyle.';' : '';
                    echo '<div class="wb-right"><a href="'.h($btnUrl).'" class="'.$btnClass.'" style="'.$btnInlineStyle.'">'.h($btnText).'</a></div>';
                }
                echo '</div>';
            }

            echo '</div></div>';
            break;

        /* ---- SERVICE CARDS GRID ---- */
        case 'service_cards':
            $badge      = $block['sc_badge']      ?? '';
            $heading    = $block['sc_heading']    ?? '';
            $cols       = max(2, min(4, (int)($block['sc_cols'] ?? 3)));
            $items      = $block['sc_items']      ?? [];
            $badgeBg    = $block['sc_badge_bg']   ?? 'accent';
            $badgeBgC   = $block['sc_badge_bg_custom'] ?? '#fd783b';
            $headColor  = $block['sc_head_color'] ?? 'header';
            $headColorC = $block['sc_head_color_custom'] ?? '#120575';
            $iconBg     = $block['sc_icon_bg']    ?? '#fef0e7';

            $badgeBgStyle   = resolve_color($badgeBg,   $badgeBgC);
            $badgeTextStyle = contrast_text_color($badgeBgStyle);
            $headColorStyle = resolve_color($headColor, $headColorC);

            echo '<div class="content-block block-service-cards"'.$anchorAttr.'>';
            echo '<div class="container">';
            if ($badge)   echo '<div class="svc-badge-wrap"><span class="svc-badge" style="background:'.$badgeBgStyle.';color:'.$badgeTextStyle.';">'.h($badge).'</span></div>';
            // !important: a generic rule (assets/css/style.src.css) colors every heading
            // inside a skin-accent/dark/etc section from that skin's own "heading" color,
            // for blocks that don't pick their own — this block DOES (sc_head_color, a real
            // panel field), so its own choice must win over the generic one rather than
            // silently losing to it when the panel's Block-skin picker is set to Accent/Dark.
            if ($heading) echo '<h2 class="svc-heading" style="color:'.$headColorStyle.' !important;">'.h($heading).'</h2>';
            echo '<div class="svc-grid svc-grid-'.$cols.'">';
            foreach ($items as $item) {
                $iIcon  = $item['icon']    ?? '';
                $iAlt   = $item['alt']     ?? '';
                $iHead  = $item['heading'] ?? '';
                $iText  = $item['text']    ?? '';
                $iUrl   = $item['url']     ?? '';
                $iIconSrc = '';
                if ($iIcon) $iIconSrc = photo_src($iIcon, $pathPrefix);
                $tag    = $iUrl ? 'a' : 'div';
                $tagAttr = $iUrl ? ' href="'.h($iUrl).'"' : '';
                echo '<'.$tag.' class="svc-card"'.$tagAttr.'>';
                if ($iIconSrc) {
                    echo '<div class="svc-icon-wrap" style="background:'.h($iconBg).';"><img src="'.h($iIconSrc).'" alt="'.h($iAlt).'" class="svc-icon" '.img_intrinsic_attrs($iIcon).'loading="lazy"></div>';
                }
                if ($iHead) echo '<h3 class="svc-card-heading">'.h($iHead).'</h3>';
                if ($iText) echo '<p class="svc-card-text">'.h($iText).'</p>';
                echo '</'.$tag.'>';
            }
            echo '</div></div></div>';
            break;

        /* ---- HERO GRID (image left with overlay, icon grid right) ---- */
        case 'hero_grid':
            $label      = $block['hg_label']      ?? '';
            $heading    = $block['hg_heading']    ?? '';
            $body       = $block['hg_body']       ?? '';
            $btnText    = $block['hg_btn_text']   ?? '';
            $btnUrl     = $block['hg_btn_url']    ?? '#';
            $photo      = $block['hg_photo']      ?? '';
            $photoAlt   = $block['hg_photo_alt']  ?? '';
            $gridItems  = $block['hg_items']      ?? [];
            $color1     = $block['hg_color1']     ?? 'accent';   // odd tiles
            $color1c    = $block['hg_color1_custom'] ?? '#fd783b';
            $color2     = $block['hg_color2']     ?? 'header';   // even tiles
            $color2c    = $block['hg_color2_custom'] ?? '#120575';

            // Was a private inline closure emitting var(--color-header-bg, #120575) instead
            // of calling the shared resolve_color() every other mode-based color field uses.
            // Real, live bug: pest-template's header CSS var actually resolves to amber (its
            // nav bar tracks the theme's accent color, which overrides --color-header-bg —
            // see site-template.php's "header-bg follows nav-bg" logic), but these tiles
            // still showed old-palette navy — meaning the var wasn't reaching this element as
            // expected and the hardcoded #120575 fallback was winning instead. resolve_color()
            // computes the real hex server-side, so there's no CSS-var/fallback chain to break.
            $c1 = h(resolve_color($color1, $color1c));
            $c2 = h(resolve_color($color2, $color2c));

            $photoSrc = '';
            if ($photo) {
                $photoSrc = photo_src($photo, $pathPrefix);
            }

            echo '<div class="content-block block-hero-grid"'.$anchorAttr.'>';

            // Real, measured cause of a residual CLS hunted all day on baileyrestoration.com:
            // a below-the-fold background-image block was loading at the SAME "High"
            // network priority as the render-blocking stylesheet and the actual hero photo,
            // competing with them for bandwidth right when it matters most — CSS
            // background-images have no native loading="lazy". hero_grid CAN legitimately be
            // this page's lead block (site-template.php's $firstBlockHero list includes it),
            // so only defer when it genuinely isn't — $firstBlockHero/$firstBlockType are
            // site-template.php script-level variables, reachable here via $GLOBALS without
            // changing this function's signature or any of its many call sites.
            $hgIsLead = !empty($GLOBALS['firstBlockHero']) && ($GLOBALS['firstBlockType'] ?? '') === 'hero_grid';
            $hgLazyAttr = '';
            if ($photoSrc) {
                $hgBgStyle = bg_style_vars($photo, $pathPrefix) . 'background-size:cover;background-position:var(--op);';
                if ($hgIsLead) {
                    $hgBgStyle .= 'background-image:var(--bg);';
                } else {
                    $hgLazyAttr = ' data-bg-lazy="1"';
                }
            } else {
                $hgBgStyle = 'background:var(--color-media-fallback);';
            }
            // LEFT: image with overlay + text
            echo '<div class="hg-left"'.$hgLazyAttr.' style="'.$hgBgStyle.'">';
            echo '<div class="hg-overlay">';
            if ($label)   echo '<div class="hg-label">'.h($label).'</div>';
            if ($heading) echo '<h2 class="hg-heading">'.h($heading).'</h2>';
            if ($body)    echo '<div class="hg-body">'.text_to_html($body).'</div>';
            if ($btnText) echo '<a href="'.h($btnUrl).'" class="hg-btn">'.h($btnText).'</a>';
            echo '</div></div>';

            // RIGHT: 3×2 icon grid (optionally flip cards: front icon+label -> back description)
            $hgFlip = !empty($block['hg_flip']);
            $bugSvg = '<svg class="flip-icon" viewBox="0 0 512 512" fill="currentColor" aria-hidden="true"><path d="M511.988 288.9c-.478 17.43-15.217 31.1-32.653 31.1H424v16c0 21.864-4.882 42.586-13.6 61.145l60.228 60.228c12.496 12.497 12.496 32.758 0 45.255-12.498 12.497-32.759 12.496-45.256 0l-54.736-54.736C345.886 522.4 292.16 512 256 512s-89.886 10.4-114.636-27.463l-54.736 54.736c-12.498 12.497-32.759 12.496-45.256 0-12.496-12.497-12.496-32.758 0-45.255l60.228-60.228C92.882 434.586 88 413.864 88 392v-16H32.666C15.23 320 .491 306.33.013 288.9-.484 270.816 14.028 256 32 256h56v-58.745l-46.628-46.628c-12.496-12.497-12.496-32.758 0-45.255 12.498-12.497 32.758-12.497 45.256 0L141.255 160h229.489l54.627-54.627c12.498-12.497 32.758-12.497 45.256 0 12.496 12.497 12.496 32.758 0 45.255L424 197.255V256h56c17.972 0 32.484 14.816 31.988 32.9zM257 0c-61.856 0-112 50.144-112 112h224C369 50.144 318.856 0 257 0z"/></svg>';
            echo '<div class="hg-grid'.($hgFlip ? ' hg-grid-flip' : '').'">';
            foreach ($gridItems as $gi => $item) {
                $iIcon    = $item['icon']    ?? '';
                $iLabel   = $item['label']   ?? '';
                $iAlt     = $item['alt']     ?? $iLabel;
                $iDesc    = $item['desc']    ?? '';
                $iIconSrc = '';
                if ($iIcon) {
                    $iIconSrc = photo_src($iIcon, $pathPrefix);
                }
                if ($hgFlip) {
                    // Icon: inline a white silhouette from the brand icon library when the
                    // item names one (e.g. "ant", "spider"); else an uploaded img; else bug.
                    $iconOut = $bugSvg;
                    if ($iIcon !== '') {
                        $ib = basename($iIcon);
                        if (substr($ib, -4) !== '.svg') $ib .= '.svg';
                        $ipath = ACTIVE_SITE_DIR . '/multisite/icons/' . $ib;
                        if (is_file($ipath)) {
                            $svg = (string) file_get_contents($ipath);
                            $svg = preg_replace('/<\?xml.*?\?>/s', '', $svg);
                            $svg = preg_replace('/<!--.*?-->/s', '', $svg);
                            $svg = preg_replace('/fill\s*:\s*#[0-9a-fA-F]{3,6}/i', 'fill:#ffffff', $svg);
                            $svg = preg_replace('/fill\s*=\s*"#[0-9a-fA-F]{3,6}"/i', 'fill="#ffffff"', $svg);
                            $iconOut = preg_replace('/<svg /', '<svg class="flip-icon" ', $svg, 1);
                        } elseif ($iIconSrc) {
                            $iconOut = '<img src="'.h($iIconSrc).'" alt="'.h($iAlt).'" class="flip-icon-img" '.img_intrinsic_attrs($iIcon).'loading="lazy">';
                        }
                    }
                    // Checkerboard, front/back swapped per tile — uses the same $c1/$c2 the
                    // non-flip layout below resolves from hg_color1/hg_color2 (line ~1273).
                    // Used to hardcode var(--color-accent)/var(--color-heading) instead: looked
                    // plausible while heading_color happened to be a dark navy, but ignored
                    // whatever the block was actually configured with (e.g. hg_color2="header"),
                    // and broke outright once heading_color was set to true black.
                    $fFront = ($gi % 2 === 0) ? $c1 : $c2;
                    $fBack  = ($gi % 2 === 0) ? $c2 : $c1;
                    echo '<div class="hg-tile flip-card">';
                    echo '<div class="flip-inner">';
                    echo '<div class="flip-front" style="background:'.$fFront.';">'.$iconOut.'<span class="flip-label">'.h($iLabel).'</span></div>';
                    echo '<div class="flip-back" style="background:'.$fBack.';">';
                    echo $iDesc ? '<p class="flip-desc">'.h($iDesc).'</p>' : '<span class="flip-label">'.h($iLabel).'</span>';
                    echo '</div></div></div>';
                    continue;
                }
                $tileBg = ($gi % 2 === 0) ? $c1 : $c2;
                echo '<div class="hg-tile" style="background:'.$tileBg.';">';
                if ($iIconSrc) {
                    echo '<img src="'.h($iIconSrc).'" alt="'.h($iAlt).'" class="hg-tile-icon" '.img_intrinsic_attrs($iIcon).'loading="lazy">';
                }
                if ($iLabel) echo '<span class="hg-tile-label">'.h($iLabel).'</span>';
                echo '</div>';
            }
            echo '</div>';

            echo '</div>';
            break;

        /* ---- TAB SERVICES ---- */
        case 'tab_services':
            $badge1      = $block['ts_badge1']      ?? '';
            $badge2      = $block['ts_badge2']      ?? '';
            $heading     = $block['ts_heading']     ?? '';
            $tabs        = $block['ts_tabs']        ?? [];
            $activeBg    = $block['ts_active_bg']   ?? 'header'; // header | accent | custom
            $activeBgCustom = $block['ts_active_bg_custom'] ?? '#120575';
            $uid = 'ts_' . substr(md5(serialize($block)), 0, 6);

            $activeBgStyle = resolve_color($activeBg, $activeBgCustom);
            $activeTextStyle = contrast_text_color($activeBgStyle);
            // .ts-tab-active .ts-tab-icon inverts the icon to white via CSS (style.src.css),
            // which assumes the active tab's text is also white — not true once a light/vivid
            // active-bg picks dark text above. Override with an inline filter on the one
            // server-rendered active tab (ti===0); switchTab() in site.src.js mirrors this for
            // tabs activated by a later click.
            $activeIconFilterOff = $activeTextStyle !== '#ffffff' ? ' style="filter:none"' : '';

            echo '<div class="content-block block-tab-services"'.$anchorAttr.'>';
            echo '<div class="container">';
            // Badges + heading
            if ($badge1 || $badge2) {
                echo '<div class="ts-badges">';
                if ($badge1) echo '<span class="ts-badge ts-badge-filled" style="background:'.$activeBgStyle.';color:'.$activeTextStyle.';">'.h($badge1).'</span>';
                if ($badge2) echo '<span class="ts-badge ts-badge-outline" style="border-color:'.$activeBgStyle.';color:'.$activeBgStyle.';">'.h($badge2).'</span>';
                echo '</div>';
            }
            if ($heading) echo '<h2 class="ts-heading">'.h($heading).'</h2>';

            echo '<div class="ts-layout" id="'.$uid.'">';
            // Left: tab list
            echo '<div class="ts-tabs">';
            foreach ($tabs as $ti => $tab) {
                $label   = $tab['label']   ?? '';
                $icon    = $tab['icon']    ?? '';
                $iconSrc = '';
                if ($icon) {
                    $iconSrc = photo_src($icon, $pathPrefix);
                }
                $isActive = $ti === 0 ? 'ts-tab-active' : '';
                $activeInlineStyle = $ti === 0 ? 'background:'.$activeBgStyle.';color:'.$activeTextStyle.';' : '';
                echo '<button class="ts-tab '.$isActive.'" data-tab="'.$ti.'" data-uid="'.$uid.'"'
                     .' onclick="switchTab(this)"'
                     .($activeInlineStyle ? ' style="'.$activeInlineStyle.'"' : '')
                     .' data-active-bg="'.$activeBgStyle.'" data-active-text="'.$activeTextStyle.'">';
                if ($iconSrc) echo '<img src="'.h($iconSrc).'" class="ts-tab-icon" alt="'.h($label).'"'.($ti === 0 ? $activeIconFilterOff : '').' '.img_intrinsic_attrs($icon).'loading="lazy">';
                echo '<span>'.h($label).'</span>';
                echo '</button>';
            }
            echo '</div>';
            // Right: panels
            echo '<div class="ts-panels">';
            foreach ($tabs as $ti => $tab) {
                $photo   = $tab['photo'] ?? '';
                $alt     = $tab['alt']   ?? ($tab['label'] ?? '');
                $desc    = $tab['desc']  ?? '';
                $photoSrc = '';
                if ($photo) {
                    $photoSrc = photo_src($photo, $pathPrefix);
                }
                $hidden = $ti === 0 ? '' : ' hidden';
                echo '<div class="ts-panel" data-panel="'.$ti.'"'.$hidden.'>';
                if ($photoSrc) echo '<img src="'.h($photoSrc).'" alt="'.h($alt).'" class="ts-photo" '.img_intrinsic_attrs($photo).img_srcset($photo, $pathPrefix).'loading="lazy">';
                if ($desc)     echo '<div class="ts-desc">'.h($desc).'</div>';
                echo '</div>';
            }
            echo '</div>';
            echo '</div></div></div>';
            break;

        /* ---- PHOTO GALLERY ---- */
        case 'gallery':
            $heading  = $block['gallery_heading'] ?? '';
            $cols     = max(2, min(4, (int)($block['gallery_cols'] ?? 3)));
            $images   = $block['gallery_images'] ?? [];
            echo '<div class="content-block block-gallery"' . $anchorAttr . '>';
            if ($heading) echo '<h2 class="section-heading">' . h($heading) . '</h2>';
            echo '<div class="gallery-grid gallery-grid-' . $cols . '">';
            foreach ($images as $img) {
                $src = $img['photo'] ?? '';
                $alt = $img['alt']   ?? '';
                if (!$src) continue;
                echo '<div class="gallery-item">';
                echo '<img src="' . h($pathPrefix . $src) . '" alt="' . h($alt) . '" ' . img_intrinsic_attrs($src) . img_srcset($src, $pathPrefix, '(max-width: 768px) 50vw, 33vw') . 'loading="lazy">';
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- PROCESS STEPS ---- */
        case 'steps':
            $heading    = $block['steps_heading'] ?? '';
            $stHeadTag  = in_array($block['steps_heading_level'] ?? '', ['h2','h3','h4']) ? $block['steps_heading_level'] : 'h2';
            $subtext    = $block['steps_subtext'] ?? '';
            $stepsStyle = ($block['steps_style'] ?? '') === 'card' ? 'card' : 'plain';
            $items   = $block['steps_items']   ?? [];
            // NOTE: HowTo JSON-LD used to be emitted here, but Google deprecated HowTo
            // rich results (2023) — the markup produced no SERP feature, so it was removed
            // to keep output lean. The visible steps UI below is unaffected.
            echo '<div class="content-block block-steps"' . $anchorAttr . '>';
            if ($heading) echo '<'.$stHeadTag.' class="section-heading">' . h($heading) . '</'.$stHeadTag.'>';
            if ($subtext) echo '<p class="section-subheading">' . h($subtext) . '</p>';
            echo '<div class="steps-grid' . ($stepsStyle === 'card' ? ' steps-grid-card' : '') . '">';
            foreach ($items as $n => $step) {
                $stepImg  = $step['image']   ?? '';
                $stepHead = $step['heading'] ?? '';
                $stepText = $step['text']    ?? '';
                $stepAlt  = $step['alt']     ?? '';
                echo '<div class="step-item">';
                if ($stepImg) {
                    echo '<img class="step-icon" src="' . h($pathPrefix . $stepImg) . '" alt="' . h($stepAlt) . '" ' . img_intrinsic_attrs($stepImg) . 'loading="lazy">';
                } else {
                    echo '<div class="step-number">' . ($n + 1) . '</div>';
                }
                echo '<div class="step-body">';
                if ($stepHead) echo '<h3 class="step-heading">' . h($stepHead) . '</h3>';
                if ($stepText) echo '<div class="step-text">' . text_to_html($stepText) . '</div>';
                echo '</div>';
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- STATS / COUNTERS ---- */
        case 'stats':
            $heading      = $block['stats_heading']      ?? '';
            $saHeadTag    = in_array($block['stats_heading_level'] ?? '', ['h2','h3','h4']) ? $block['stats_heading_level'] : 'h2';
            $items     = $block['stats_items']     ?? [];
            $bgMode    = $block['stats_bg_color']  ?? 'custom';
            $bgCustom  = $block['stats_bg_custom'] ?? '#1e3a5f';
            $textColor = $block['stats_text_color'] ?? '#ffffff';
            $statsSkin = $block['skin'] ?? '';
            if ($statsSkin !== '') {
                $style = "background:var(--skin-{$statsSkin}-bg);color:var(--skin-{$statsSkin}-text);";
            } else {
                $bgColor = resolve_color($bgMode, $bgCustom);
                $style   = 'background:' . h($bgColor) . ';color:' . h($textColor) . ';';
            }
            echo '<div class="content-block block-stats" style="' . $style . '"' . $anchorAttr . '>';
            echo '<div class="container">';
            if ($heading) echo '<'.$saHeadTag.' class="section-heading">' . h($heading) . '</'.$saHeadTag.'>';
            echo '<div class="stats-grid">';
            foreach ($items as $stat) {
                $number = $stat['number'] ?? '';
                $label  = $stat['label']  ?? '';
                if (!$number && !$label) continue;
                echo '<div class="stat-item">';
                if ($number) echo '<div class="stat-number">' . h($number) . '</div>';
                if ($label)  echo '<div class="stat-label">'  . h($label)  . '</div>';
                echo '</div>';
            }
            echo '</div></div></div>';
            break;

        /* ---- CARDS GRID (image + heading + text + link) ---- */
        case 'cards':
            $cardLabel    = $block['cards_label']                 ?? '';
            $heading      = $block['cards_heading']               ?? '';
            $caHeadTag    = in_array($block['cards_heading_level'] ?? '', ['h2','h3','h4']) ? $block['cards_heading_level'] : 'h2';
            $cardSubhead  = $block['cards_subhead']               ?? '';
            $cardSubtext  = $block['cards_subtext']               ?? '';
            $cols         = max(2, min(4, (int)($block['cards_cols'] ?? 3)));
            $items        = $block['cards_items']                 ?? [];
            // A niche-specific plugin (e.g. plugins/safety_toolkit) may supply cards_items as
            // the sentinel '@safety_toolkit_default' instead of a real array — same pattern as
            // trust_bar's '@safe_trust_badges'. Resolves to [] (not a crash) when the plugin or
            // this domain's niche data isn't available, same as any other empty cards_items.
            if ($items === '@safety_toolkit_default') {
                $items = function_exists('safety_toolkit_default_items') ? safety_toolkit_default_items() : [];
            }
            $bgColor      = $block['cards_bg']                    ?? '';
            $headColor    = $block['cards_head_color']            ?? '';
            $headColorC   = $block['cards_head_color_custom']     ?? '#1a1a2e';
            $cardBg       = $block['cards_card_bg']               ?? '';
            $cardBorder   = $block['cards_border']                ?? '';
            $itemHeadC    = $block['cards_item_head_color']       ?? '';
            $itemHeadCC   = $block['cards_item_head_color_custom'] ?? '#1a1a2e';
            $textColor    = $block['cards_text_color']            ?? '';
            $accentMode       = $block['cards_accent']              ?? 'accent';
            $accentCustom     = $block['cards_accent_custom']      ?? '';
            $accentColor      = resolve_color($accentMode, $accentCustom);
            $badgeAccentMode  = $block['cards_badge_accent']       ?? $accentMode;
            $badgeAccentC     = $block['cards_badge_accent_custom']?? $accentCustom;
            $badgeColor       = resolve_color($badgeAccentMode, $badgeAccentC);
            $isCentered       = !empty($block['cards_centered']);

            $blockStyle    = $bgColor    ? ' style="background:'.resolve_color($bgColor, $bgColor).';"' : '';
            $headStyle     = $headColor  ? ' style="color:'.resolve_color($headColor, $headColorC).';"' : '';
            $itemHeadStyle = $itemHeadC  ? ' style="color:'.resolve_color($itemHeadC, $itemHeadCC).';"' : '';
            $textStyle     = $textColor  ? ' style="color:'.h($textColor).';"' : '';
            $cardStyles    = [];
            if ($cardBg)     $cardStyles[] = 'background:'.resolve_color($cardBg, $cardBg);
            if ($cardBorder) $cardStyles[] = 'border-color:'.h($cardBorder);
            $cardBgStyle   = $cardStyles ? ' style="'.implode(';', $cardStyles).'"' : '';

            echo '<div class="content-block block-cards"' . $anchorAttr . $blockStyle . '>';
            echo '<div class="container">';
            if ($cardLabel || $heading || $cardSubhead || $cardSubtext) {
                echo '<div class="cards-intro">';
                if ($cardLabel)   echo '<p class="cards-label" style="color:'.h($accentColor).';">' . h($cardLabel) . '</p>';
                if ($heading)     echo '<'.$caHeadTag.' class="cards-main-heading"' . $headStyle . '>' . resolve_shortcodes($heading) . '</'.$caHeadTag.'>';
                if ($cardSubhead) echo '<p class="cards-subhead" style="color:'.h($accentColor).';">' . h($cardSubhead) . '</p>';
                if ($cardSubtext) echo '<p class="cards-subtext"' . $textStyle . '>' . h($cardSubtext) . '</p>';
                echo '</div>';
            }
            $centeredClass = $isCentered ? ' cards-centered' : '';
            echo '<div class="cards-grid cards-grid-' . $cols . $centeredClass . '">';
            foreach ($items as $card) {
                $cardIcon  = $card['icon']     ?? '';
                $cardImg   = $card['image']    ?? '';
                $cardAlt   = $card['alt']      ?? '';
                $cardHead  = $card['heading']  ?? '';
                $cardText  = $card['text']     ?? '';
                $cardBadge = $card['badge']    ?? '';
                $cardLink  = $card['link']     ?? '';
                $cardBtn   = $card['btn_text'] ?? 'Read More';
                echo '<div class="card-item' . ($isCentered ? ' card-item-centered' : '') . '"' . $cardBgStyle . '>';
                if ($cardIcon) {
                    $isSvg = strpos(trim($cardIcon), '<svg') === 0;
                    if ($isSvg) {
                        echo '<div class="card-icon" style="background:'.h($accentColor).';">' . sanitize_svg($cardIcon) . '</div>';
                    } else {
                        echo '<div class="card-icon-plain">' . h($cardIcon) . '</div>';
                    }
                } elseif ($cardImg) {
                    echo '<img class="card-image" src="' . h($pathPrefix . $cardImg) . '" alt="' . h($cardAlt) . '" ' . img_ratio_attrs($cardImg, 16, 9) . img_srcset($cardImg, $pathPrefix, '(max-width: 768px) 50vw, ' . round(100 / max(1, $cols)) . 'vw') . 'loading="lazy">';
                }
                echo '<div class="card-body">';
                if ($cardHead)  echo '<h3 class="card-heading"' . $itemHeadStyle . '>' . h($cardHead) . '</h3>';
                if ($cardText)  echo '<p class="card-text"' . $textStyle . '>' . h($cardText) . '</p>';
                if ($cardBadge) {
                    echo '<div class="card-badges">';
                    foreach (array_filter(array_map('trim', explode("\n", $cardBadge))) as $badge) {
                        echo '<span class="card-badge" style="border-color:'.h($badgeColor).';color:'.h($badgeColor).';">' . h($badge) . '</span>';
                    }
                    echo '</div>';
                }
                if ($cardLink)  echo '<a href="' . h($cardLink) . '" class="card-link">' . h($cardBtn) . '</a>';
                echo '</div></div>';
            }
            echo '</div></div></div>';
            break;

        /* ---- PRICING / COURSE CARDS ---- */
        case 'pricing_cards':
            $pcLabel   = $block['pc_label']      ?? '';
            $pcHeading = $block['pc_heading']     ?? '';
            $pcSubhead = $block['pc_subheading']  ?? '';
            $pcCols    = max(2, min(4, (int)($block['pc_cols'] ?? 3)));
            $pcBg      = $block['pc_bg']          ?? '';
            $pcItems   = $block['pc_items']       ?? [];
            $blockStyle = $pcBg ? ' style="background:' . h($pcBg) . ';"' : '';
            echo '<div class="content-block block-pricing-cards"' . $anchorAttr . $blockStyle . '>';
            if ($pcLabel || $pcHeading || $pcSubhead) {
                echo '<div class="pc-intro">';
                if ($pcLabel)   echo '<p class="pc-label">'    . h($pcLabel)   . '</p>';
                if ($pcHeading) echo '<h2 class="pc-heading">' . resolve_shortcodes($pcHeading) . '</h2>';
                if ($pcSubhead) echo '<p class="pc-subhead">'  . h($pcSubhead) . '</p>';
                echo '</div>';
            }
            echo '<div class="pc-grid pc-grid-' . $pcCols . '">';
            foreach ($pcItems as $card) {
                $featured   = !empty($card['featured']);
                $badge      = $card['badge']       ?? '';
                $badgeColor = $card['badge_color'] ?? '';
                if ($badgeColor === 'highlight') $badgeColor = 'var(--color-highlight)';
                if ($badgeColor === 'accent')    $badgeColor = 'var(--color-accent)';
                $innerBadge = $card['inner_badge'] ?? '';
                $sublabel   = $card['sublabel']    ?? '';
                $name       = $card['name']        ?? '';
                $desc       = $card['desc']        ?? '';
                $features   = $card['features']    ?? '';
                $meta       = $card['meta']        ?? '';
                $meta2      = $card['meta2']       ?? '';
                $btnText    = $card['btn_text']    ?? 'Enroll →';
                $btnUrl     = $card['btn_url']     ?? '#';
                $badgeStyle = $badgeColor ? ' style="background:' . h($badgeColor) . ';"' : '';
                echo '<div class="pc-card' . ($featured ? ' pc-card--featured' : '') . '">';
                if ($badge)      echo '<span class="pc-badge"' . $badgeStyle . '>' . h($badge) . '</span>';
                if ($innerBadge) echo '<span class="pc-inner-badge">' . h($innerBadge) . '</span>';
                if ($name)       echo '<h3 class="pc-name">' . h($name) . '</h3>';
                if ($sublabel)   echo '<p class="pc-sublabel">' . h($sublabel) . '</p>';
                if ($desc)       echo '<p class="pc-desc">' . h($desc) . '</p>';
                if ($features) {
                    echo '<ul class="pc-features">';
                    foreach (array_filter(array_map('trim', explode("\n", $features))) as $f) {
                        echo '<li>' . h($f) . '</li>';
                    }
                    echo '</ul>';
                }
                echo '<div class="pc-card-footer">';
                if ($meta || $meta2) {
                    echo '<div class="pc-meta-wrap">';
                    if ($meta)  echo '<p class="pc-meta">'  . h($meta)  . '</p>';
                    if ($meta2) echo '<p class="pc-meta2">' . h($meta2) . '</p>';
                    echo '</div>';
                }
                echo '<a href="' . h($btnUrl) . '" class="pc-btn">' . h($btnText) . '</a>';
                echo '</div>';
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- POST META (byline / date / tag / featured image — blog posts only) ---- */
        case 'post_meta':
            $postHeading = $block['title']      ?? '';
            $author      = $block['author']     ?? '';
            $publishedAt = $block['published_at'] ?? '';
            $tag         = $block['tag']        ?? '';
            $featImg     = $block['featured_image'] ?? '';
            $featAlt     = $block['featured_image_alt'] ?? '';
            echo '<div class="content-block block-post-meta">';
            if ($postHeading) echo '<h1 class="post-meta-heading">' . h($postHeading) . '</h1>';
            echo '<div class="post-meta-row">';
            if ($publishedAt) echo '<span class="post-meta-date">' . h($publishedAt) . '</span>';
            if ($author)      echo '<span class="post-meta-author">By ' . h($author) . '</span>';
            if ($tag)         echo '<a class="post-meta-tag" href="/blog?tag=' . h(slugify($tag)) . '">' . h($tag) . '</a>';
            echo '</div>';
            if ($featImg) {
                $featSrc = photo_src($featImg, $pathPrefix);
                // post_meta is blog.php's synthetic LEAD block on every post (see CLAUDE.md
                // "Blog system") and site-template.php's hero-preload scan already treats this
                // image as the page's LCP element — loading="lazy" here directly contradicted
                // that, telling the browser to defer the exact image already being preloaded
                // at fetchpriority=high. Found via the same PSI audit that caught hero_split's
                // missing fetchpriority above.
                echo '<img class="post-meta-image" src="' . h($featSrc) . '" alt="' . h($featAlt) . '" ' . img_intrinsic_attrs($featImg) . img_srcset($featImg, $pathPrefix, '100vw') . 'fetchpriority="high">';
            }
            echo '</div>';
            break;

        /* ---- BLOG LIST (post cards grid + tag filter + pagination) ---- */
        case 'blog_list':
            $blHeading  = $block['heading']  ?? '';
            $blIntro    = $block['intro']    ?? '';
            $blPosts    = $block['posts']    ?? [];
            $activeTag      = $block['active_tag']       ?? '';
            $activeTagLabel = $block['active_tag_label'] ?? '';
            $allTags        = $block['all_tags']          ?? [];
            $pagination     = $block['pagination']        ?? null;
            echo '<div class="content-block block-blog-list"><div class="container">';
            if ($blHeading) echo '<h1 class="blog-list-heading">' . h($blHeading) . '</h1>';
            if ($blIntro)   echo '<p class="blog-list-intro">' . h($blIntro) . '</p>';
            if (!empty($allTags)) {
                echo '<div class="blog-tags-bar">';
                echo '<a class="blog-tag-pill' . ($activeTag === '' ? ' is-active' : '') . '" href="/blog">All</a>';
                foreach ($allTags as $t) {
                    $tSlug = slugify($t);
                    $isActive = ($activeTag !== '' && slugify($activeTag) === $tSlug);
                    echo '<a class="blog-tag-pill' . ($isActive ? ' is-active' : '') . '" href="/blog?tag=' . h($tSlug) . '">' . h($t) . '</a>';
                }
                echo '</div>';
            }
            if (empty($blPosts)) {
                echo '<p class="blog-empty">No posts yet.</p>';
            } else {
                echo '<div class="blog-card-grid">';
                foreach ($blPosts as $bp) {
                    $bpImg = $bp['featured_image'] ?? '';
                    echo '<a class="blog-card" href="/blog/' . h($bp['slug'] ?? '') . '">';
                    if ($bpImg) {
                        $bpSrc = photo_src($bpImg, $pathPrefix);
                        echo '<img class="blog-card-image" src="' . h($bpSrc) . '" alt="' . h($bp['featured_image_alt'] ?? '') . '" ' . img_ratio_attrs($bpImg, 16, 9) . img_srcset($bpImg, $pathPrefix) . 'loading="lazy">';
                    }
                    echo '<div class="blog-card-body">';
                    if (!empty($bp['published_at']) || !empty($bp['tag'])) {
                        echo '<div class="blog-card-meta-row">';
                        if (!empty($bp['published_at'])) echo '<span class="blog-card-date">' . h($bp['published_at']) . '</span>';
                        if (!empty($bp['tag']))          echo '<span class="blog-card-tag">' . h($bp['tag']) . '</span>';
                        echo '</div>';
                    }
                    echo '<h2 class="blog-card-heading">' . h($bp['title'] ?? '') . '</h2>';
                    if (!empty($bp['excerpt'])) echo '<p class="blog-card-excerpt">' . h($bp['excerpt']) . '</p>';
                    echo '</div></a>';
                }
                echo '</div>';
            }
            if ($pagination && (int)$pagination['total'] > 1) {
                echo '<div class="blog-pagination">';
                for ($pg = 1; $pg <= (int)$pagination['total']; $pg++) {
                    $sep = str_contains($pagination['base_url'], '?') ? '&' : '?';
                    $url = $pg > 1 ? $pagination['base_url'] . $sep . 'p=' . $pg : $pagination['base_url'];
                    $cls = $pg === (int)$pagination['current'] ? ' blog-page-active' : '';
                    echo '<a class="blog-page-link' . $cls . '" href="' . h($url) . '">' . $pg . '</a>';
                }
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- BUTTONS GRID ---- */
        case 'buttons_grid':
            $bgHeading  = $block['bg_heading']      ?? '';
            $bgBg       = $block['bg_bg_color']     ?? '#ffffff';
            $bgCols     = max(2, min(4, (int)($block['bg_cols'] ?? 3)));
            $bgStyle    = ($block['bg_style']       ?? 'filled') === 'outline' ? 'outline' : 'filled';
            $bgColor    = $block['bg_color']        ?? 'accent';
            $bgColorC   = $block['bg_color_custom'] ?? '#fd783b';
            $bgItems    = $block['bg_items']        ?? [];
            $colorStyle = resolve_color($bgColor, $bgColorC);
            $colorTextStyle = contrast_text_color($colorStyle);
            echo '<div class="content-block block-buttons-grid"'.$anchorAttr.' style="background:'.h($bgBg).';">';
            echo '<div class="container">';
            if ($bgHeading) echo '<h2 class="bg-heading">'.h($bgHeading).'</h2>';
            echo '<div class="bg-grid bg-grid-'.$bgCols.'">';
            foreach ($bgItems as $item) {
                $label = $item['label'] ?? '';
                $url   = $item['url']   ?? '#';
                if (!$label) continue;
                if ($bgStyle === 'filled') {
                    $btnStyle = 'background:'.$colorStyle.';color:'.$colorTextStyle.';border:2px solid '.$colorStyle.';';
                } else {
                    $btnStyle = 'background:transparent;color:'.$colorStyle.';border:2px solid '.$colorStyle.';';
                }
                echo '<a href="'.h($url).'" class="bg-btn bg-btn-'.$bgStyle.'" style="'.$btnStyle.'">'.h($label).'</a>';
            }
            echo '</div></div></div>';
            break;

        /* ---- TESTIMONIALS ---- */
        case 'testimonials':
            $heading     = $block['tm_heading']       ?? '';
            $tmHeadTag   = in_array($block['tm_heading_level'] ?? '', ['h2','h3','h4']) ? $block['tm_heading_level'] : 'h2';
            $tmLabel     = $block['tm_label']         ?? '';
            $tmMainHead  = $block['tm_main_heading']  ?? '';
            $tmSubtext   = $block['tm_subtext']       ?? '';
            $bgColor     = $block['tm_bg_color']      ?? '#f8fafc';
            $textColor   = $block['tm_text_color']    ?? '#374151';
            $accent      = $block['tm_accent']        ?? 'accent';
            $accentC     = $block['tm_accent_custom'] ?? '#f59e0b';
            $badgeAccent = $block['tm_badge_accent']  ?? 'accent';
            $badgeAccentC= $block['tm_badge_accent_custom'] ?? '#10b981';
            $cols        = max(2, min(3, (int)($block['tm_cols'] ?? 3)));
            $items       = $block['tm_items']         ?? [];
            $accentStyle = resolve_color($accent, $accentC);
            $badgeStyle  = resolve_color($badgeAccent, $badgeAccentC);
            echo '<div class="content-block block-testimonials"'.$anchorAttr.' style="background:'.h($bgColor).';">';
            echo '<div class="container">';
            if ($tmLabel || $tmMainHead || $tmSubtext || $heading) {
                echo '<div class="tm-intro">';
                if ($tmLabel)   echo '<p class="tm-label" style="color:'.h($accentStyle).';">'.h($tmLabel).'</p>';
                if ($tmMainHead) echo '<h2 class="tm-main-heading" style="color:'.h($textColor).';">'.h($tmMainHead).'</h2>';
                if ($heading)   echo '<'.$tmHeadTag.' class="tm-heading" style="color:'.h($textColor).';">'.h($heading).'</'.$tmHeadTag.'>';
                if ($tmSubtext) echo '<p class="tm-subtext" style="color:'.h($textColor).';">'.h($tmSubtext).'</p>';
                echo '</div>';
            }
            echo '<div class="tm-grid tm-grid-'.$cols.'">';
            foreach ($items as $item) {
                $quote       = $item['quote']        ?? '';
                $name        = $item['name']         ?? '';
                $location    = $item['location']     ?? '';
                $initials    = strtoupper(substr(trim($item['initials'] ?? ''), 0, 2));
                $avatarColor = $item['avatar_color'] ?? 'var(--color-header-bg)';
                if ($avatarColor === 'highlight') $avatarColor = 'var(--color-highlight)';
                if ($avatarColor === 'accent')    $avatarColor = 'var(--color-accent)';
                $resultBadge = trim($item['result_badge'] ?? '');
                if (!$quote && !$name) continue;
                echo '<div class="tm-card">';
                echo '<div class="tm-stars" style="color:'.$accentStyle.';">&#9733;&#9733;&#9733;&#9733;&#9733;</div>';
                if ($quote) echo '<p class="tm-quote" style="color:'.h($textColor).';">&ldquo;'.h($quote).'&rdquo;</p>';
                echo '<div class="tm-author">';
                if ($initials) echo '<span class="tm-avatar" style="background:'.h($avatarColor).';">'.h($initials).'</span>';
                echo '<span class="tm-author-text">';
                if ($name)     echo '<span class="tm-name" style="color:'.h($textColor).';">'.h($name).'</span>';
                if ($location) echo '<span class="tm-location">'.h($location).'</span>';
                echo '</span>';
                echo '</div>';
                if ($resultBadge) echo '<div class="tm-result-badge" style="border-color:'.h($badgeStyle).';color:'.h($badgeStyle).';">'.h($resultBadge).'</div>';
                echo '</div>';
            }
            echo '</div></div></div>';
            break;

        /* ---- STAGE / CAREER PATH CARDS ---- */
        case 'stage_cards':
            $scSectionLabel = $block['sc_section_label'] ?? '';
            $scHeading  = $block['sc_heading']       ?? '';
            $scSubhead  = $block['sc_subhead']       ?? '';
            $scSubtext  = $block['sc_subtext']       ?? '';
            $scBg       = $block['sc_bg']            ?? '#f8fafc';
            $scCols     = max(2, min(5, (int)($block['sc_cols'] ?? 4)));
            $scAccent   = $block['sc_accent']        ?? 'accent';
            $scAccentC  = $block['sc_accent_custom'] ?? '';
            $scStages   = $block['sc_stages']        ?? [];
            $scColor    = resolve_color($scAccent, $scAccentC);
            echo '<div class="content-block block-stage-cards"'.$anchorAttr.' style="background:'.h($scBg).';">';
            echo '<div class="container">';
            if ($scSectionLabel || $scHeading || $scSubhead || $scSubtext) {
                echo '<div class="sc-section-intro">';
                if ($scSectionLabel) echo '<p class="sc-section-label">'.h($scSectionLabel).'</p>';
                if ($scHeading) echo '<h2 class="sc-section-heading">'.h(resolve_shortcodes($scHeading)).'</h2>';
                if ($scSubhead) echo '<p class="sc-section-subhead">'.h($scSubhead).'</p>';
                if ($scSubtext) echo '<p class="sc-section-subtext">'.h($scSubtext).'</p>';
                echo '</div>';
            }
            echo '<div class="sc-grid-container"><div class="sc-stages-grid sc-cols-'.$scCols.'">';
            foreach ($scStages as $stage) {
                $stNum   = $stage['number']  ?? '';
                $stLabel = $stage['label']   ?? '';
                $stHead  = $stage['heading'] ?? '';
                $stItems = $stage['items']   ?? '';
                echo '<div class="sc-stage-col">';
                if ($stNum)   echo '<div class="sc-stage-num" style="color:'.h($scColor).';">'.h($stNum).'</div>';
                if ($stLabel) echo '<div class="sc-stage-label">'.h($stLabel).'</div>';
                if ($stHead)  echo '<h3 class="sc-stage-heading">'.h($stHead).'</h3>';
                if ($stItems) {
                    echo '<ul class="sc-items-list">';
                    foreach (array_filter(array_map('trim', explode("\n", $stItems))) as $line) {
                        $urlParts  = explode('|', $line, 2);
                        $mainPart  = trim($urlParts[0]);
                        $itemUrl   = isset($urlParts[1]) ? sanitize_url(trim($urlParts[1])) : '';
                        $descParts = explode('::', $mainPart, 2);
                        $itemTitle = h(trim($descParts[0]));
                        $itemDesc  = isset($descParts[1]) ? h(trim($descParts[1])) : '';
                        if (!$itemTitle) continue;
                        echo '<li class="sc-item">';
                        $tag = $itemUrl ? 'a href="'.h($itemUrl).'"' : 'div';
                        $closeTag = $itemUrl ? 'a' : 'div';
                        echo '<'.$tag.' class="sc-item-inner">';
                        echo '<span class="sc-item-title">'.$itemTitle.'</span>';
                        if ($itemDesc) echo '<span class="sc-item-desc">'.$itemDesc.'</span>';
                        echo '</'.$closeTag.'></li>';
                    }
                    echo '</ul>';
                }
                echo '</div>';
            }
            echo '</div></div></div></div>';
            break;

        /* ---- LOGO / TRUST BAR ---- */
        case 'logo_bar':
            $lbHeading   = $block['lb_heading']   ?? '';
            $lbBg        = $block['lb_bg']        ?? '#ffffff';
            $lbHeight    = max(30, min(160, (int)($block['lb_height'] ?? 60)));
            $lbGrayscale = !empty($block['lb_grayscale']);
            $lbItems     = $block['lb_items']     ?? [];
            $imgStyle    = 'max-height:'.h($lbHeight).'px;width:auto;'.($lbGrayscale ? 'filter:grayscale(100%);opacity:.7;' : '');
            echo '<div class="content-block block-logo-bar"'.$anchorAttr.' style="background:'.h($lbBg).';">';
            echo '<div class="container">';
            if ($lbHeading) echo '<p class="lb-label">'.h($lbHeading).'</p>';
            echo '<div class="lb-grid">';
            foreach ($lbItems as $item) {
                $img = $item['image'] ?? '';
                $alt = $item['alt']   ?? '';
                $url = $item['url']   ?? '';
                if (!$img) continue;
                $imgTag = '<img src="'.h($pathPrefix.$img).'" alt="'.h($alt).'" class="lb-logo" '.img_dim_attrs($img, $lbHeight).'style="'.h($imgStyle).'" loading="lazy">';
                if ($url) {
                    echo '<a href="'.h($url).'" class="lb-item" target="_blank" rel="noopener noreferrer">'.$imgTag.'</a>';
                } else {
                    echo '<span class="lb-item">'.$imgTag.'</span>';
                }
            }
            echo '</div></div></div>';
            break;

        /* ---- TRUST BAR (icon + label badges) ---- */
        case 'trust_bar':
            // Defaults to 'dark', not 'subtle' — every trust_bar, on every niche present or
            // future, renders a dark bar with white text/checks unless a specific block
            // instance explicitly overrides 'tb_bg'. The block's own default, not a per-site
            // data edit, so it never needs repeating per master.
            $tbBg       = $block['tb_bg']        ?? 'dark';
            $tbBgCustom = $block['tb_bg_custom'] ?? '#f3f6f7';
            $tbItems    = $block['tb_items']     ?? [];
            if ($tbItems === '@safe_trust_badges') $tbItems = trust_bar_safe_badges();
            $tbShowIcons = $block['tb_show_icons'] ?? true;   // false = text-only badges
            // Text/check colors adapt to the bar background: light bars (subtle/light) ->
            // heading color + accent checks. Colored bars (accent/header/footer/custom) used to
            // reach for the theme-wide --color-btn-text (or --skin-accent-heading for the accent
            // case specifically) — both unconditional/single-case, so header/footer/custom bars
            // still had no real contrast guarantee. tb_bg is admin-selectable to any of the four,
            // each resolving to a different literal color, so the safe text color has to be
            // computed from whichever one THIS bar actually resolved to, not assumed from a
            // theme-wide default or a different color's fix.
            //
            // 'dark' is special-cased rather than run through that same computation:
            // resolve_color('dark', ...) returns the unresolved string "var(--skin-dark-bg)",
            // not a literal hex, and contrast_text_color() can't parse that — it would silently
            // fall into its own regex-fail fallback instead of a real contrast check. Use
            // var(--skin-dark-heading) directly instead: the same unconditionally-white
            // variable cta_banner's button already relies on for the identical reason
            // (includes/blocks.php's cta_banner case has the full history on why the
            // WCAG-conditional alternative broke live on two domains).
            $tbLight       = in_array($tbBg, ['subtle', 'light'], true);
            $tbOnColorText = $tbBg === 'dark' ? 'var(--skin-dark-heading)' : contrast_text_color(resolve_color($tbBg, $tbBgCustom));
            $tbTextColor   = $tbLight ? 'var(--color-heading)' : $tbOnColorText;
            $tbCheckStroke = $tbLight ? 'var(--color-accent)'  : $tbOnColorText;
            $tbCheck    = '<svg width="1.35em" height="1.35em" viewBox="0 0 24 24" fill="none" aria-hidden="true" style="flex-shrink:0;"><path d="M20 6 9 17l-5-5" stroke="'.$tbCheckStroke.'" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';
            $tbRows = '';
            foreach ($tbItems as $tbItem) {
                $tbLabel = trim($tbItem['label'] ?? '');
                if ($tbLabel === '') continue;
                $tbIconOut = '';
                if ($tbShowIcons) {
                    $tbIcon = trim($tbItem['icon'] ?? '');
                    $tbIconOut = $tbIcon !== '' ? $tbIcon : $tbCheck;
                }
                $tbRows .= '<div style="display:flex;align-items:center;gap:10px;font-size:var(--font-size-h4);">'.$tbIconOut
                    .'<span style="font-weight:700;color:'.$tbTextColor.';white-space:nowrap;">'
                    .h(resolve_shortcodes($tbLabel)).'</span></div>';
            }
            if ($tbRows === '') break;
            $tbBgVal  = $tbBg === 'subtle' ? 'var(--skin-subtle-bg,#f3f6f7)' : resolve_color($tbBg, $tbBgCustom);
            $tbBorder = $tbLight ? 'border-top:1px solid rgba(0,0,0,0.06);border-bottom:1px solid rgba(0,0,0,0.06);' : '';
            echo '<div class="content-block block-trust-bar"'.$anchorAttr.' style="padding:0;margin:0;"><div style="width:100%;box-sizing:border-box;background:'.$tbBgVal.';'.$tbBorder.'padding:36px 0;"><div style="max-width:1600px;margin:0 auto;padding:0 24px;display:flex;flex-wrap:wrap;justify-content:center;align-items:center;gap:14px 30px;">'.$tbRows.'</div></div></div>';
            break;

        /* ---- VIDEO EMBED ---- */
        case 'video':
            $heading  = $block['vid_heading'] ?? '';
            $url      = $block['vid_url']     ?? '';
            $caption  = $block['vid_caption'] ?? '';
            $width    = ($block['vid_width']  ?? 'contained') === 'full' ? 'full' : 'contained';
            $embedUrl = parse_video_embed_url($url);
            if (!$embedUrl) break;
            echo '<div class="content-block block-video"'.$anchorAttr.'>';
            echo '<div class="container">';
            if ($heading) echo '<h2 class="vid-heading">'.h($heading).'</h2>';
            echo '<div class="vid-'.$width.'">';
            echo '<div class="vid-wrap">';
            echo '<iframe src="'.h($embedUrl).'" allowfullscreen loading="lazy" title="'.h(strip_tags($heading) ?: 'Video').'"></iframe>';
            echo '</div>';
            if ($caption) echo '<p class="vid-caption">'.h($caption).'</p>';
            echo '</div></div></div>';
            break;

        /* ---- CONTACT FORM ---- */
        case 'contact_form':
            global $data;
            $cfHeading   = resolve_shortcodes($block['cf_heading']  ?? '');
            $cfSubtext   = resolve_shortcodes($block['cf_subtext']  ?? '');
            $cfBtnText   = $block['cf_btn_text']  ?? 'Send Message';
            $cfShowPhone = !empty($block['cf_show_phone']);
            // Per-domain compliance fact, not block/master config — same channel as
            // phone/email (site_vars via params.csv), so turning it on for one domain
            // never affects siblings built from the same niche master.
            $cfRequireTcpa = !empty($data['site_vars']['tcpa_consent'] ?? null);
            $cfBusiness    = $data['site_vars']['business'] ?? '';

            echo '<div class="content-block block-contact-form"' . $anchorAttr . '>';
            echo '<div class="container">';
            if ($cfHeading) echo '<h2 class="section-heading">' . h($cfHeading) . '</h2>';
            if ($cfSubtext) echo '<p class="section-subtext">' . h($cfSubtext) . '</p>';

            if (defined('STATIC_BUILD') && STATIC_BUILD) {
                // Client-side only: a static page is written once at build time, so
                // there is no server-side request to read ?cf_msg= from and print a
                // notice into the HTML — same reason contact_mail.php carries no CSRF
                // token. Mirrors the wording/classes the non-static branch below uses.
                echo '<div class="cf-notice cf-static-notice" style="display:none;"></div>';
                echo '<script>(function(){var p=new URLSearchParams(location.search),m=p.get("cf_msg");if(!m)return;var n=document.currentScript.previousElementSibling,msgs={success:"Thank you! Your message has been sent — we\'ll be in touch shortly.",limit:"Too many submissions. Please try again in an hour.",error:"Something went wrong. Please check your details and try again."},txt=msgs[m];if(!txt)return;if(m==="success"){n.classList.add("cf-success");}else{n.classList.add("cf-error");}n.textContent=txt;n.style.display="";})();</script>';

                $staticEmail = $GLOBALS['_static_contact_email'] ?? '';
                $w3fKey      = $GLOBALS['_static_web3forms_key'] ?? '';
                if ($staticEmail !== '') {
                    echo '<form class="cf-form" method="post" action="contact_mail.php">';
                    echo '<div style="display:none;"><input type="text" name="botcheck" tabindex="-1" autocomplete="off"></div>';
                } elseif ($w3fKey !== '') {
                    echo '<form class="cf-form" method="post" action="https://api.web3forms.com/submit">';
                    echo '<input type="hidden" name="access_key" value="' . h($w3fKey) . '">';
                    echo '<input type="hidden" name="redirect" value="' . h(resolve_shortcodes('{website}')) . '?submitted=1">';
                    echo '<input type="checkbox" name="botcheck" style="display:none;" tabindex="-1">';
                } else {
                    echo '<p style="color:#9ca3af;font-style:italic;">Contact form is not yet configured for this site.</p>';
                }
            } else {
                if (empty($_SESSION['cf_csrf_token'])) {
                    $_SESSION['cf_csrf_token'] = bin2hex(random_bytes(32));
                }
                $cfCsrf    = $_SESSION['cf_csrf_token'];
                $cfMsg     = $_GET['cf_msg'] ?? '';
                $returnUrl = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');

                if ($cfMsg === 'success') {
                    echo '<div class="cf-notice cf-success">Thank you! Your message has been sent — we\'ll be in touch shortly.</div>';
                } elseif ($cfMsg === 'limit') {
                    echo '<div class="cf-notice cf-error">Too many submissions. Please try again in an hour.</div>';
                } elseif ($cfMsg === 'error') {
                    echo '<div class="cf-notice cf-error">Something went wrong. Please check your details and try again.</div>';
                }

                echo '<form class="cf-form" method="post" action="' . h($pathPrefix) . 'contact_send.php">';
                echo '<input type="hidden" name="cf_csrf" value="' . h($cfCsrf) . '">';
                echo '<input type="hidden" name="return_url" value="' . h($returnUrl) . '">';
                echo '<div style="display:none;"><input type="text" name="cf_hp" tabindex="-1" autocomplete="off"></div>';
            }

            echo '<div class="cf-row">';
            echo '<div class="form-group cf-field"><label>Name <span class="cf-req">*</span></label><input type="text" name="cf_name" required placeholder="Your name"></div>';
            echo '<div class="form-group cf-field"><label>Email <span class="cf-req">*</span></label><input type="email" name="cf_email" required placeholder="your@email.com"></div>';
            echo '</div>';
            if ($cfShowPhone) {
                echo '<div class="form-group cf-field"><label>Phone</label><input type="tel" name="cf_phone" placeholder="(555) 000-0000"></div>';
            }
            echo '<div class="form-group cf-field"><label>Message <span class="cf-req">*</span></label><textarea name="cf_message" rows="5" required placeholder="How can we help?"></textarea></div>';
            if ($cfRequireTcpa) {
                echo '<div class="form-group cf-field cf-tcpa"><label class="cf-tcpa-label"><input type="checkbox" name="cf_tcpa" value="1" required> '
                    . 'By submitting this form, you consent to receive calls, texts, and emails from '
                    . h($cfBusiness) . ' regarding your inquiry, including by automated means. Message and data rates may apply. Consent is not a condition of purchase.</label></div>';
            }

            // A self-hosted static build (contact_mail.php) and a Web3Forms-configured
            // static build both open a real <form> above and need this closed — only the
            // "not configured" static branch (neither set) opens no form at all. Checking
            // just $w3fKey here used to also skip the self-hosted case, so every
            // self-hosted static site rendered a dead form with no submit button at all —
            // real bug, found live on gannmoldremediation.com/baileyrestoration.com/
            // dobbspestcontrol.com/wrenappliancerepair.com (and ~800 other fleet domains).
            if (!(defined('STATIC_BUILD') && STATIC_BUILD) || $staticEmail !== '' || $w3fKey !== '') {
                echo '<button type="submit" class="cta-btn">' . h($cfBtnText) . '</button>';
                echo '</form>';
            }

            echo '</div></div>';
            break;

        /* ---- RELATED LINKS (curated internal links, real pages only) ---- */
        case 'related_links':
            $rlHeading = resolve_shortcodes($block['rl_heading'] ?? '');
            $rlMax     = (int) ($block['rl_max'] ?? 3);
            if ($rlMax <= 0) $rlMax = 3;
            // Soft-guarded like every other plugin-backed block (@services_links,
            // @appliance_services_menu) — a site missing the plugin renders nothing here,
            // never a broken block. The candidate list is intentionally MORE than $rlMax
            // items (editorial slack) — Page Pool means not every candidate exists on every
            // domain, so the resolver returns only the ones that are real, in order.
            $rlLinks = function_exists('related_links_resolve')
                ? related_links_resolve($block['rl_items'] ?? [], $rlMax)
                : [];
            // Fewer than 2 real matches isn't worth a whole section — same "disappear
            // rather than show thin/broken" rule used elsewhere (fake ratings, safe badges).
            // Blog posts are the one exception: a single relevant internal link is the
            // whole point of the feature there (Page Pool often leaves a topic with only
            // one real candidate on a given domain), not a thin/incomplete-looking list —
            // unlike ratings/badges, "Related: one link" doesn't read as broken.
            if (count($rlLinks) < ($isBlogPost ? 1 : 2)) break;
            echo '<div class="content-block block-related-links"' . $anchorAttr . '><div class="container">';
            if ($rlHeading) echo '<h2 class="section-heading">' . h($rlHeading) . '</h2>';
            echo '<ul class="related-links-list">';
            foreach ($rlLinks as [$rlText, $rlUrl]) {
                echo '<li><a href="' . h($rlUrl) . '">' . h($rlText) . '</a></li>';
            }
            echo '</ul>';
            echo '</div></div>';
            break;

        /* ---- ERROR CODES (manufacturer fault-code lookup, official sources only) ---- */
        case 'error_codes':
            $ecMax = (int) ($block['ec_max'] ?? 12);
            if ($ecMax <= 0) $ecMax = 12;
            // Soft-guarded like every other plugin-backed block — a site with no
            // error_codes.json (or missing the plugin) renders nothing here, never a
            // broken block. ec_brand/ec_type default to 'auto', which derives both
            // from THIS page's own slug (error_codes_resolve() -> appliance_derive_slug()).
            $ec = function_exists('error_codes_resolve')
                ? error_codes_resolve($block['ec_brand'] ?? 'auto', $block['ec_type'] ?? 'auto', $ecMax)
                : null;
            if (!$ec) break; // no researched data for this brand/type combo — disappear, never guess

            $ecHeading = resolve_shortcodes($block['ec_heading'] ?? '');
            if ($ecHeading === '') {
                if (!empty($ec['hub'])) {
                    $ecHeading = 'Common ' . $ec['brand_label'] . ' Error Codes by Appliance';
                } elseif (!empty($ec['cross_brand'])) {
                    // Mirrors the brand hub's "by Appliance" — this one walks the other axis.
                    $ecHeading = 'Common ' . $ec['type_label'] . ' Error Codes by Brand';
                } else {
                    $ecHeading = $ec['brand_explicit']
                        ? 'Common ' . $ec['brand_label'] . ' ' . $ec['type_label'] . ' Error Codes'
                        : 'Common ' . $ec['type_label'] . ' Error Codes';
                }
            }
            // Seeded on the site's own domain so each site keeps one voice across all
            // its error-code pages (error_codes_lane()), while the numbers in the
            // sentence come from this combo's own data.
            $ecDomain = resolve_shortcodes('{business_domain}');
            $ecIntro = resolve_shortcodes($block['ec_intro'] ?? '');
            if ($ecIntro === '') $ecIntro = error_codes_intro($ec, $ecDomain);
            $ecCtaText = resolve_shortcodes($block['ec_cta_text'] ?? '');
            $ecCtaUrl  = resolve_shortcodes($block['ec_cta_url']  ?? '');

            echo '<div class="content-block block-error-codes"' . $anchorAttr . '><div class="container">';
            echo '<h2 class="section-heading">' . h($ecHeading) . '</h2>';
            if ($ecIntro) echo '<p class="ec-intro">' . h($ecIntro) . '</p>';

            // ── Featured codes: the ones people search for by name ────────────────
            // Above the table, because for the visitor who typed "bosch dishwasher e15"
            // this IS the page's answer and the table is reference material behind it.
            // An <h3> per code is the point: the code previously appeared in no heading
            // at all, so nothing on the page matched the query it was eligible for.
            // Everything here is plain data from the plugin's brand files -- a code with
            // no `detail` written for it simply stays an ordinary table row below.
            $ecFeatured = function_exists('error_codes_featured') ? error_codes_featured($ec) : [];
            if ($ecFeatured) {
                $ecParts = error_codes_detail_parts();
                echo '<div class="ec-featured">';
                foreach ($ecFeatured as $fc) {
                    // Heading mirrors the search phrase: "<Brand> <Appliance> <Code>".
                    // Brand and appliance each come from the ROW when the table varies
                    // along that axis — a brand hub varies appliance, a type hub varies
                    // brand — and from the block otherwise. Taking either from $ec alone
                    // would label a cross-brand row with an empty brand.
                    $fcType  = $fc['type_label']  !== '' ? $fc['type_label']  : (string) ($ec['type_label'] ?? '');
                    $fcBrand = $fc['brand_label'] !== '' ? $fc['brand_label'] : (string) ($ec['brand_label'] ?? '');
                    $fcTitle = trim($fcBrand . ' ' . $fcType . ' ' . $fc['code']);
                    echo '<div class="ec-featured-item">';
                    echo '<h3 class="ec-featured-code">' . h($fcTitle) . '</h3>';
                    // The self-clearable flag is the one thing a visitor wants first:
                    // am I fixing this myself or calling someone? Shown as a badge so it
                    // reads before the prose does.
                    echo '<p class="ec-featured-flag ' . ($fc['self_clearable'] ? 'is-diy' : 'is-service') . '">'
                        . ($fc['self_clearable']
                            ? 'Often clearable without a technician'
                            : 'Usually needs a technician')
                        . '</p>';
                    foreach ($ecParts as $key => $label) {
                        $val = trim((string) ($fc['detail'][$key] ?? ''));
                        if ($val === '') continue;   // a part nobody wrote is simply absent
                        echo '<p class="ec-featured-part"><strong>' . h($label) . ':</strong> '
                            . h(resolve_shortcodes($val)) . '</p>';
                    }
                    if ($fc['source_url'] !== '') {
                        echo '<p class="ec-featured-src"><a href="' . h($fc['source_url'])
                            . '" target="_blank" rel="noopener">'
                            . h(($ec['brand_label'] ?? '') . "'s official documentation") . ' &#8599;</a></p>';
                    }
                    echo '</div>';
                }
                echo '</div>';
            }

            // Collect first so a combo whose rows are all malformed disappears entirely
            // rather than printing a header row over an empty table -- same "render
            // nothing before you render something broken" rule as the resolve() guard.
            //
            // A FEATURED CODE IS NOT REPEATED IN THE TABLE. The table is the reference
            // list for codes that have no write-up; a row for a code already answered in
            // full a few hundred pixels above is the same content twice, more briefly the
            // second time. Measured on the Samsung washer page before this: 18 featured
            // answers over a 12-row table in which every row was an already-answered code.
            //
            // Dropped only when EVERY display code in the row has a write-up — an entry
            // like "4C / 4E / nF" with detail for 4C alone must stay, or nF loses its only
            // listing. As detail coverage grows the table shrinks to nothing on its own,
            // which is the correct end state rather than something to special-case.
            $ecRows = [];
            foreach ($ec['codes'] as $row) {
                $code = trim((string) ($row['code'] ?? ''));
                $meaning = trim((string) ($row['meaning'] ?? ''));
                if ($code === '' || $meaning === '') continue;
                $rowDetail = is_array($row['detail'] ?? null) ? $row['detail'] : [];
                if ($rowDetail) {
                    $display = array_filter(array_map('trim', preg_split('#\s*/\s*#', $code) ?: []));
                    $unanswered = array_filter($display, fn($one) => !isset($rowDetail[$one]));
                    if (!$unanswered) continue;   // every code in this row is featured above
                }
                $ecRows[] = [
                    'code'       => $code,
                    'meaning'    => $meaning,
                    'type_label' => trim((string) ($row['type_label'] ?? '')),
                    'brand_label'=> trim((string) ($row['brand_label'] ?? '')),
                    'source_url' => trim((string) ($row['source_url'] ?? '')),
                ];
            }
            if (!$ecRows) break;

            // A real <table>, not the former <dl>: this is two labelled columns of
            // repeated data, so a screen reader navigating cells announces "Code /
            // What it means" per row, which a definition list cannot express.
            //
            // THREE SHAPES, ONE TABLE. A leaf names a single brand and appliance, so its
            // rows need no label. A brand hub walks appliances for one brand; a type hub
            // walks brands for one appliance. Both of those carry a per-row label, and
            // both keep the SAME two columns rather than adding a third -- three columns
            // of prose do not survive a 375px screen. The label becomes a small line
            // above its code, which reads the same and costs no horizontal room.
            $ecIsHub   = !empty($ec['hub']);          // brand hub: label = appliance
            $ecIsCross = !empty($ec['cross_brand']);  // type hub:  label = brand
            $ecLabelHead = $ecIsHub ? 'Appliance &amp; code' : ($ecIsCross ? 'Brand &amp; code' : 'Code');
            // tabindex+role: .ec-tablewrap is overflow-x:auto, and a scroll container is
            // unreachable by keyboard unless it is focusable. A named region is required --
            // an unnamed role="region" announces "region" and tells the user nothing -- so
            // it borrows the <h2> printed just above, which is also unique on the page.
            echo '<div class="ec-tablewrap" role="region" tabindex="0" aria-label="'
                . h($ecHeading) . '"><table class="ec-table">';
            echo '<thead><tr><th scope="col">' . $ecLabelHead
                . '</th><th scope="col">What it means</th></tr></thead><tbody>';
            foreach ($ecRows as $r) {
                $rowLabel = $ecIsHub ? $r['type_label'] : ($ecIsCross ? $r['brand_label'] : '');
                echo '<tr><th scope="row" class="ec-code">';
                if ($rowLabel !== '') {
                    // Each label links to ITS OWN manufacturer document: these rows come
                    // from several sources, so one shared "Source:" line at the foot could
                    // not say which claim came from where.
                    $lbl = h($rowLabel);
                    echo '<span class="ec-appliance">'
                        . ($r['source_url'] !== ''
                            ? '<a href="' . h($r['source_url']) . '" target="_blank" rel="noopener">' . $lbl . '</a>'
                            : $lbl)
                        . '</span>';
                }
                echo h($r['code']) . '</th><td class="ec-meaning">' . h($r['meaning']) . '</td></tr>';
            }
            echo '</tbody></table></div>';

            // "Your code isn't here" -- roughly the tail of visitors arrive with a code
            // outside the researched set, and without this the page is a dead end for
            // them. ABSENT key => default text (so the 100+ blocks saved before this
            // existed get it too); present-but-empty => the editor deliberately turned
            // it off. Only emits when every shortcode in it resolved, so a site with no
            // phone number on file never prints a half-rendered sentence.
            $ecMissRaw = array_key_exists('ec_miss_text', $block)
                ? (string) $block['ec_miss_text']
                : error_codes_miss_default();
            $ecMiss = trim(resolve_shortcodes($ecMissRaw));
            if ($ecMiss !== '' && strpos($ecMiss, '{') === false) {
                $ecMissHtml = h($ecMiss);
                $ecPhone = trim(resolve_shortcodes('{phone}'));
                $ecTel   = trim(resolve_shortcodes('{tel}'));
                // Make the number tappable where it appears -- this block's whole
                // audience is on a phone next to a broken appliance.
                if ($ecPhone !== '' && $ecTel !== '' && strpos($ecTel, '{') === false) {
                    $ecMissHtml = str_replace(
                        h($ecPhone),
                        '<a href="tel:' . h($ecTel) . '">' . h($ecPhone) . '</a>',
                        $ecMissHtml
                    );
                }
                echo '<p class="ec-miss">' . $ecMissHtml . '</p>';
            }

            if ($ecIsHub) {
                echo '<p class="ec-source">Each appliance above links to ' . h($ec['brand_label'])
                    . '\'s own support documentation for that product.</p>';
            } elseif ($ec['source_url']) {
                // Deliberately FOLLOWED (noopener only, no nofollow). This citation is the
                // whole point of the block -- every code here traces to the manufacturer's
                // own documentation -- so suppressing it would hide the page's strongest
                // trust signal. nofollow does not conserve PageRank for other links; it
                // only discards the credit for citing an authority. Reserve nofollow for
                // untrusted links, sponsored for paid ones, ugc for user-submitted ones.
                echo '<p class="ec-source">Source: <a href="' . h($ec['source_url']) . '" target="_blank" rel="noopener">'
                    . h($ec['brand_label']) . '\'s official support documentation &#8599;</a></p>';
            }
            if ($ecCtaText && $ecCtaUrl) {
                echo '<a class="cta-btn ec-cta" href="' . h($ecCtaUrl) . '">' . h($ecCtaText) . '</a>';
            }
            echo '</div></div>';
            break;

        /* ---- COMPARISON TABLE ---- */
        case 'comparison_table':
            $ctHeading  = $block['ct_heading']       ?? '';
            $ctHeadingTag = in_array($block['ct_heading_level'] ?? '', ['h2','h3','h4']) ? $block['ct_heading_level'] : 'h2';
            $ctLabel    = $block['ct_label']         ?? '';
            $ctCol1Head = $block['ct_col1_header']   ?? '';
            $ctCol2Head = $block['ct_col2_header']   ?? '';
            $ctRowsRaw  = $block['ct_rows_raw']      ?? '';
            $ctCallout  = $block['ct_callout']       ?? '';
            $ctBg       = $block['ct_bg']            ?? '#ffffff';

            $ctAccent = resolve_color('accent', '#fd783b');
            $ctAccentText = contrast_text_color($ctAccent);
            $ctHeader = resolve_color('header', '#1e3a5f');

            $ctRows = [];
            foreach (explode("\n", $ctRowsRaw) as $ctLine) {
                $ctLine = trim($ctLine);
                if ($ctLine === '') continue;
                $ctParts = array_map('trim', explode('|', $ctLine, 3));
                if (count($ctParts) < 2) continue;
                $ctRows[] = ['feature' => $ctParts[0], 'col1' => $ctParts[1] ?? '', 'col2' => $ctParts[2] ?? ''];
            }
            if (empty($ctRows) && $ctHeading === '' && $ctLabel === '' && $ctCallout === '') break;

            echo '<div class="content-block block-comparison-table"'.$anchorAttr.'>';
            echo '<div class="container">';
            echo '<div style="background:'.h($ctBg).';border-radius:12px;padding:48px 0;">';
            if ($ctLabel)   echo '<p style="text-transform:uppercase;letter-spacing:.12em;font-size:.8rem;color:'.h($ctAccent).';font-weight:700;margin:0 0 8px;">' . h($ctLabel) . '</p>';
            if ($ctHeading) echo '<'.$ctHeadingTag.' class="section-heading" style="color:'.h($ctHeader).';margin:0 0 32px;">' . h($ctHeading) . '</'.$ctHeadingTag.'>';

            if (!empty($ctRows)) {
                echo '<div style="overflow-x:auto;">';
                echo '<table style="width:100%;border-collapse:collapse;font-size:0.95rem;">';
                echo '<thead><tr>';
                echo '<th style="text-align:left;padding:12px 16px;border-bottom:2px solid var(--color-border);width:34%;color:var(--color-muted);font-weight:600;font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;"></th>';
                echo '<th style="text-align:center;padding:12px 16px;border-bottom:2px solid var(--color-border);background:#f9fafb;color:var(--color-muted);font-weight:600;font-size:.9rem;">' . h($ctCol1Head) . '</th>';
                echo '<th style="text-align:center;padding:12px 16px;background:'.h($ctAccent).';color:'.h($ctAccentText).';font-weight:700;font-size:.95rem;border-radius:8px 8px 0 0;">' . h($ctCol2Head) . '</th>';
                echo '</tr></thead><tbody>';
                foreach ($ctRows as $ri => $ctRow) {
                    $rowBg   = $ri % 2 === 0 ? '#ffffff' : '#f9fafb';
                    $col2Bg  = $ri % 2 === 0 ? 'color-mix(in srgb, var(--color-success) 7%, #ffffff)' : 'color-mix(in srgb, var(--color-success) 14%, #ffffff)';
                    echo '<tr>';
                    echo '<td style="padding:14px 16px;color:#374151;font-weight:600;border-bottom:1px solid var(--color-border);background:'.$rowBg.';">' . h($ctRow['feature']) . '</td>';
                    echo '<td style="padding:14px 16px;text-align:center;color:var(--color-muted);border-bottom:1px solid var(--color-border);background:'.($ri % 2 === 0 ? '#f9fafb' : '#f3f4f6').';">' . h($ctRow['col1']) . '</td>';
                    echo '<td style="padding:14px 16px;text-align:center;color:var(--color-success);font-weight:600;border-bottom:1px solid color-mix(in srgb, var(--color-success) 25%, #ffffff);background:'.$col2Bg.';">' . h($ctRow['col2']) . '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            }

            if ($ctCallout) {
                echo '<p style="margin:24px 0 0;padding:16px 20px;background:color-mix(in srgb, var(--color-success) 8%, #ffffff);border-left:4px solid '.h($ctAccent).';color:#374151;font-size:.92rem;border-radius:0 6px 6px 0;">' . h($ctCallout) . '</p>';
            }
            echo '</div></div></div>';
            break;

        /* ---- TEAM / PEOPLE ---- */
        case 'team':
            $teamHeading = $block['team_heading']    ?? '';
            $teamSub     = $block['team_subheading'] ?? '';
            $teamCols    = max(2, min(4, (int)($block['team_cols'] ?? 3)));
            $teamMembers = $block['team_members']    ?? [];
            echo '<div class="content-block block-team"' . $anchorAttr . '>';
            if ($teamHeading) echo '<h2 class="section-heading">' . h($teamHeading) . '</h2>';
            if ($teamSub)     echo '<p class="section-subheading">' . h($teamSub) . '</p>';
            echo '<div class="team-grid team-grid-' . $teamCols . '">';
            foreach ($teamMembers as $member) {
                $mPhoto = $member['photo']     ?? '';
                $mAlt   = $member['photo_alt'] ?? '';
                $mName  = $member['name']      ?? '';
                $mTitle = $member['title']     ?? '';
                $mBio   = $member['bio']       ?? '';
                if (!$mName && !$mPhoto) continue;
                echo '<div class="team-member">';
                echo '<div class="team-member-photo">';
                if ($mPhoto) echo '<img src="' . h($pathPrefix . $mPhoto) . '" alt="' . h($mAlt ?: $mName) . '" ' . img_intrinsic_attrs($mPhoto) . img_srcset($mPhoto, $pathPrefix, '140px') . 'loading="lazy">';
                echo '</div>';
                if ($mName)  echo '<h3 class="team-member-name">'  . h($mName)  . '</h3>';
                if ($mTitle) echo '<p class="team-member-title">'   . h($mTitle) . '</p>';
                if ($mBio)   echo '<p class="team-member-bio">'     . h($mBio)   . '</p>';
                echo '</div>';
            }
            echo '</div></div>';
            break;

        /* ---- AI BLOCK ---- */
        case 'ai_block':
            if (!empty($block['_ai_generated']) && !empty($block['ai_render_as'])) {
                $proxyBlock = $block;
                $proxyBlock['type'] = $block['ai_render_as'];
                render_content_block($proxyBlock, $pathPrefix);
            }
            break;

        default:
            break;
    }
}
