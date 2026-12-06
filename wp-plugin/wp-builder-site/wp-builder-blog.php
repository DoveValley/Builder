<?php
/**
 * Routes the Blog page (WP's native page_for_posts) and its category archives
 * to a dedicated simple template, plus a small scoped CSS block for the card
 * list. is_home() is WP's own conditional tag for the designated "posts page"
 * even when it isn't the site's front page (WP Builder sites always set a
 * separate static front page via show_on_front/page_on_front) — gated on
 * page_for_posts actually being set, so this is a no-op on any site/profile
 * that never builds a Blog page.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'template_include', function ( $template ) {
	$isBlogView = ( is_home() && (int) get_option( 'page_for_posts' ) > 0 ) || is_category();
	if ( $isBlogView ) {
		$custom = __DIR__ . '/templates/blog-archive.php';
		if ( file_exists( $custom ) ) {
			return $custom;
		}
	}
	return $template;
} );

add_action( 'wp_head', function () {
	if ( ! is_home() && ! is_category() ) {
		return;
	}
	?>
	<style>
		.wpb-blog-pills { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 32px; }
		.wpb-pill { display: inline-block; padding: 6px 16px; border-radius: 999px; border: 1px solid #d1d5db; color: #374151; text-decoration: none; font-size: .85rem; }
		.wpb-pill.active, .wpb-pill:hover { background: var(--wpb-accent); border-color: var(--wpb-accent); color: #fff; }
		.wpb-blog-list { display: flex; flex-direction: column; gap: 40px; max-width: 720px; margin: 0 auto; }
		.wpb-blog-card-media { position: relative; border-radius: 10px; overflow: hidden; }
		.wpb-blog-card-media img { width: 100%; height: auto; display: block; }
		.wpb-blog-card-badge { position: absolute; top: 12px; left: 12px; background: rgba(0,0,0,.65); color: #fff; font-size: .72rem; padding: 4px 10px; border-radius: 4px; }
		.wpb-blog-card-title { margin: 16px 0 8px; font-size: 1.3rem; }
		.wpb-blog-card-title a { color: #1f2937; text-decoration: none; }
		.wpb-blog-card-excerpt { color: #4b5563; margin: 0; }
	</style>
	<?php
}, 21 );
