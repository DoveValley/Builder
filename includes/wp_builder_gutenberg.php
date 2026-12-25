<?php
/**
 * includes/wp_builder_gutenberg.php — low-level Gutenberg-markup helpers.
 * Shared by every WP Builder profile's block-render functions. Not a block
 * type itself — just the plumbing for emitting valid core-block HTML so pages
 * stay editable in the normal block editor afterward.
 */

function wpb_heading(string $text, int $level = 2, string $className = ''): string
{
    $cls = $className ? ' ' . h($className) : '';
    $attrs = json_encode(array_filter(['level' => $level, 'className' => $className ?: null]));
    return "<!-- wp:heading {$attrs} -->\n<h{$level} class=\"wp-block-heading{$cls}\">" . h($text) . "</h{$level}>\n<!-- /wp:heading -->\n\n";
}

function wpb_paragraph(string $text, string $className = ''): string
{
    $cls = $className ? ' class="' . h($className) . '"' : '';
    $attrs = $className ? '{"className":"' . h($className) . '"}' : '';
    return "<!-- wp:paragraph {$attrs} -->\n<p{$cls}>" . h($text) . "</p>\n<!-- /wp:paragraph -->\n\n";
}

/**
 * $width/$height are intrinsic dimensions for the HTML attributes (not a display-size override —
 * CSS width:100%/height:auto elsewhere still controls actual rendered size) so the browser can
 * reserve the correct aspect-ratio box before the image loads. Added 2026-12-25 after PageSpeed
 * Insights flagged every photo here as an "unsized image element" causing real layout shift
 * (0.162 CLS). $extraAttrs is a raw string (e.g. 'fetchpriority="high"' for an LCP image) — small
 * enough surface that a dedicated param per attribute isn't worth it yet. $mobileUrl is the
 * smaller real file a phone should download instead (not the desktop file scaled by CSS) — same
 * 768w/1536w srcset shape and sizes string pluscities_service_photo_srcset() already uses, kept
 * in sync deliberately rather than re-deriving different numbers here.
 */
function wpb_image(string $url, string $alt, string $className = '', int $width = 0, int $height = 0, string $extraAttrs = '', string $mobileUrl = ''): string
{
    if ($url === '') return '';
    $cls = $className ? ' ' . h($className) : '';
    $attrs = $className ? '{"className":"' . h($className) . '"}' : '';
    $dims = ($width > 0 && $height > 0) ? ' width="' . $width . '" height="' . $height . '"' : '';
    $extra = $extraAttrs !== '' ? ' ' . $extraAttrs : '';
    $srcset = $mobileUrl !== ''
        ? ' srcset="' . h($mobileUrl) . ' 768w, ' . h($url) . ' 1536w" sizes="(max-width: 720px) 100vw, 50vw"'
        : '';
    return "<!-- wp:image {$attrs} -->\n<figure class=\"wp-block-image{$cls}\"><img src=\"" . h($url) . '" alt="' . h($alt) . '"' . $dims . $extra . $srcset . "/></figure>\n<!-- /wp:image -->\n\n";
}

function wpb_button(string $text, string $url, string $color): string
{
    return '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"style":{"color":{"background":"' . h($color) . '"}}} -->'
        . '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . h($url) . '" style="background-color:' . h($color) . '">'
        . h($text) . "</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->\n\n";
}

function wpb_group_open(string $className): string
{
    return '<!-- wp:group {"className":"' . h($className) . '"} --><div class="wp-block-group ' . h($className) . "\">\n";
}

function wpb_group_close(): string
{
    return "</div>\n<!-- /wp:group -->\n\n";
}

/** Wraps bespoke markup (a full custom-designed section) in a core wp:html block — a plain WordPress core block, not a page-builder plugin, so bespoke profiles can still ship rich layout without any extra dependency. */
function wpb_html(string $html): string
{
    return "<!-- wp:html -->\n{$html}\n<!-- /wp:html -->\n\n";
}
