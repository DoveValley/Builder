<?php
/**
 * Plugin Name: WP Builder Site Chrome
 * Description: Renders the simple header, footer, color theme, and basic SEO tags (title, meta description, LocalBusiness schema) for sites created by the WP Builder tool. Reads everything from wp_options set at creation time — no page-builder plugin, no theme customizer, works on any theme since it hooks wp_body_open/wp_footer/wp_head directly.
 * Author: Site Factory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One place to read every WP Builder setting, with sane fallbacks. */
function wpb_settings(): array {
	return [
		'business_name' => get_option( 'wpb_business_name', get_bloginfo( 'name' ) ),
		'niche'         => get_option( 'wpb_niche', 'service' ),
		'tagline'       => get_option( 'wpb_tagline', '' ),
		'phone'         => get_option( 'wpb_phone', '' ),
		'email'         => get_option( 'wpb_email', '' ),
		'city'          => get_option( 'wpb_city', '' ),
		'state'         => get_option( 'wpb_state', '' ),
		'services'      => get_option( 'wpb_services', [] ),
		'primary_color' => get_option( 'wpb_primary_color', '#1a2b49' ),
		'accent_color'  => get_option( 'wpb_accent_color', '#2563eb' ),
		'service_area_region' => get_option( 'wpb_service_area_region', '' ),
		'service_area_cities' => get_option( 'wpb_service_area_cities', [] ),
		'service_area_link'   => get_option( 'wpb_service_area_link', '' ),
		'faqs'                => get_option( 'wpb_faqs', [] ),
		'logo_icon'           => get_option( 'wpb_logo_icon', '' ),
		'logo_url'            => get_option( 'wpb_logo_url', '' ),
		'logo_height'         => (int) get_option( 'wpb_logo_height', 66 ),
		'logo_height_mobile'  => (int) get_option( 'wpb_logo_height_mobile', 28 ),
	];
}

/** The 5 standard pages, in nav order — every site built by this tool uses these exact slugs. */
function wpb_nav_pages(): array {
	return [
		'home'  => 'Home',
		'about' => 'About',
		'blog'  => 'Blog',
		'contact' => 'Contact',
	];
}

/**
 * Nav links as [url, label] pairs, in order — the 6 standard pages plus one
 * conditional "Service Areas" link straight to whatever external (or
 * internal) URL Service Area Link holds, appended only when that field is
 * actually set. This is the one deliberate crossover point into a paired
 * system like PlusCities; everything else in this file stays unaware it
 * might exist. A blank Service Area Link means this link simply doesn't
 * appear, same hide-if-blank rule the Service Areas block itself uses.
 */
function wpb_nav_links( array $s ): array {
	$links = [];
	foreach ( wpb_nav_pages() as $slug => $label ) {
		$links[] = [ wpb_page_url( $slug ), $label ];
	}
	if ( $s['service_area_link'] !== '' ) {
		$links[] = [ $s['service_area_link'], 'Service Areas' ];
	}
	return $links;
}

/** One simple flat-icon SVG per supported keyword — a header logo renders too small for a real
 *  photo to read as a mark, so this is intentionally icon-style (currentColor, single path), not
 *  an upload slot. Unrecognized/blank values render nothing, same as before this field existed.
 *  Add more keywords here as other niches want their own icon — no speculative set built ahead of
 *  actual need. */
function wpb_logo_icon_svg( string $icon ): string {
	if ( $icon === 'truck' ) {
		return '<svg class="wpb-logo-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			. '<rect x="1" y="3" width="15" height="13"></rect>'
			. '<polygon points="16 8 20 8 23 11 23 16 16 16 16 8"></polygon>'
			. '<circle cx="5.5" cy="18.5" r="2.5"></circle>'
			. '<circle cx="18.5" cy="18.5" r="2.5"></circle>'
			. '</svg>';
	}
	return '';
}

function wpb_page_url( string $slug ): string {
	if ( $slug === 'home' ) {
		return home_url( '/' );
	}
	$page = get_page_by_path( $slug );
	return $page ? get_permalink( $page ) : home_url( '/' . $slug . '/' );
}

add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
} );

/** Colors + base typography/layout — one small stylesheet, no separate file to manage. */
add_action( 'wp_head', function () {
	$s = wpb_settings();
	?>
	<style>
		:root { --wpb-primary: <?php echo esc_html( $s['primary_color'] ); ?>; --wpb-accent: <?php echo esc_html( $s['accent_color'] ); ?>; }
		body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Helvetica, Arial, sans-serif; color: #1f2937; line-height: 1.6; margin: 0; }
		.wpb-wrap { max-width: 1100px; margin: 0 auto; padding: 0 24px; }
		.wpb-topbar { display: flex; align-items: center; justify-content: flex-end; gap: 18px; padding: 10px 24px; background: var(--wpb-primary); color: rgba(255,255,255,.9); font-size: 1.05rem; font-weight: 700; }
		.wpb-topbar a { color: #fff; text-decoration: none; }
		.wpb-topbar-cta { background: var(--wpb-accent); padding: 8px 18px; border-radius: 5px; font-weight: 700; font-size: 1.05rem; }
		.wpb-header { display: flex; align-items: center; justify-content: space-between; padding: 6px 24px; background: #fff; border-bottom: 1px solid #e5e7eb; }
		/* Sticky header, desktop only — deliberately NOT applied on mobile (see the max-width:640px
		   block), where a phone's limited vertical space makes a permanently-visible header too
		   costly; the mobile sticky bottom call bar covers the same "always-visible CTA" need
		   there instead. On desktop there's room to keep phone/CTA/nav visible through a long
		   homepage without it costing much of the viewport. Topbar and header stack correctly
		   (header's top offset = topbar's real measured height, confirmed live, 2026-12-25) since
		   sticky elements reserve their own layout space — no extra body padding needed the way a
		   position:fixed element would require. */
		@media (min-width: 641px) {
			.wpb-topbar { position: sticky; top: 0; z-index: 1000; }
			.wpb-header { position: sticky; top: 63px; z-index: 999; }
		}
		.wpb-logo { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 1.7rem; color: #1f2937; text-decoration: none; }
		.wpb-logo-icon { width: 28px; height: 28px; flex-shrink: 0; color: var(--wpb-accent); }
		.wpb-logo-img { height: <?php echo (int) $s['logo_height']; ?>px; width: auto; flex-shrink: 0; display: block; }
		.wpb-nav a { color: #374151; text-decoration: none; margin-left: 22px; font-size: 1.1rem; font-weight: 700; }
		.wpb-nav a:hover { color: var(--wpb-accent); }
		.wpb-nav-toggle { display: none; background: none; border: none; cursor: pointer; padding: 8px; color: #1f2937; }
		.wpb-section { padding: 56px 24px; }
		.wpb-section-alt { background: #f8fafc; }
		.wpb-cols { display: flex; gap: 40px; align-items: center; max-width: 1100px; margin: 0 auto; flex-wrap: wrap; }
		.wpb-cols > div { flex: 1 1 360px; }
		.wpb-cols img { width: 100%; height: auto; border-radius: 8px; display: block; }
		.wpb-grid3 { display: flex; gap: 28px; max-width: 1100px; margin: 24px auto 0; flex-wrap: wrap; }
		.wpb-grid3 > div { flex: 1 1 280px; }
		/* WordPress's default "is-layout-flow" adds margin-block-start to every child but the
		   first inside a wp:group — misaligns item 1 against items 2+ in every section built on
		   this grid (Why Us was the latest one found this way, 2026-12-25). One rule here covers
		   Why Us, Services, Common Problems, and Testimonials at once instead of patching each
		   grid's own item class individually. */
		.wpb-grid3 > * { margin: 0 !important; }
		/* margin reset for the same reason .wpb-trust-item needed one — WordPress's default
		   "is-layout-flow" margin-block-start on every child but the first would otherwise
		   misalign row 1's cards against rows 2+ in a wrapped flex grid like this one. */
		.wpb-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px; flex: 1 1 280px; margin: 0 !important; }
		/* Same WordPress auto-layout margin behavior as the sibling-spacing fixes above, but this
		   time landing INSIDE a single card — WP occasionally tags one card's own div with
		   is-layout-flow/wp-block-group-is-layout-flow classes (found live, 2026-12-25: only the
		   first card in a given .wpb-grid3 group, not its siblings), which adds margin-block-start
		   to that card's 2nd child, pushing its paragraph away from its own heading. Reset
		   generically on any card's children rather than chasing which specific class triggers it. */
		.wpb-card > *:not(:first-child) { margin-top: 0 !important; }
		.wpb-service-icon { display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 50%; background: var(--wpb-accent); color: #fff; margin-bottom: 14px; flex-shrink: 0; }
		.wpb-card-row { display: flex; align-items: center; gap: 16px; margin-bottom: 12px; }
		.wpb-card-row .wpb-service-icon { margin-bottom: 0; }
		.wpb-card-row h3 { margin: 0; }
		/* Common Problems: photo + up to 2 cards as a real 2-column grid (not a float — lets the
		   photo stretch via object-fit:cover to match whatever height those 2 cards need, instead
		   of hoping text height happens to match a fixed-aspect photo). Any cards beyond 2 render
		   separately in .wpb-grid3 below, not fighting for columns with the photo. */
		.wpb-problems-top { display: grid; grid-template-columns: 500px 1fr; grid-auto-rows: 1fr; gap: 24px 40px; max-width: 1100px; margin: 24px auto 0; }
		.wpb-problems-photo { grid-column: 1; grid-row: 1 / span var(--wpb-problems-rows, 2); }
		.wpb-problems-photo img { width: 100%; height: 100%; object-fit: cover; border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,.12); display: block; }
		.wpb-problems-top .wpb-card { grid-column: 2; margin: 0 !important; }
		.wpb-problems-top .wpb-card h3 { margin: 0 0 8px; }
		.wpb-problems-top .wpb-card p { margin: 0; }
		@media (max-width: 880px) {
			/* Switched to plain block stacking rather than trying to patch the grid's row-span
			   (grid-auto-rows:1fr + the photo's grid-row:span var(--wpb-problems-rows,2) left a
			   real empty gap on mobile, found 2026-12-25 from a real screenshot — overriding just
			   grid-template-columns wasn't enough since the row-span and auto-rows sizing were
			   still active). display:block makes every grid-row/-column property a no-op, so
			   children just stack in document order with no leftover grid math to fight. */
			.wpb-problems-top { display: block; }
			.wpb-problems-photo { margin: 0 0 20px; }
			.wpb-problems-photo img { height: auto; }
			.wpb-problems-top .wpb-card { margin: 0 0 16px !important; }
		}
		.wpb-learn-more { display: inline-block; margin-top: 10px; font-size: .85rem; font-weight: 600; color: var(--wpb-accent); text-decoration: none; }
		.wpb-learn-more:hover { text-decoration: underline; }
		.wpb-hero { position: relative; min-height: 460px; background-size: cover; background-position: center; display: flex; align-items: center; justify-content: center; text-align: center; color: #fff; }
		.wpb-hero-overlay { position: absolute; inset: 0; background: rgba(15,36,58,.55); }
		.wpb-hero-inner { position: relative; z-index: 1; max-width: 720px; padding: 24px; }
		.wpb-hero-inner h1 { font-size: 2.4rem; margin: 0 0 12px; color: #fff; }
		.wpb-hero-ctas { display: flex; gap: 14px; justify-content: center; flex-wrap: wrap; }
		/* Split hero (2026-12-25) — replaces the full-bleed .wpb-hero treatment above, which is
		   kept in place only because it's shared stylesheet; nothing in local-business still emits
		   those classes. */
		.wpb-hero-split { padding: 56px 24px; background: #f8fafc; }
		.wpb-hero-split-cols { max-width: 1100px; margin: 0 auto; align-items: center; gap: 40px; }
		/* Photo is the second column in markup (text reads first in the DOM, which is what
		   matters for SEO/accessibility) — reversed to show on TOP on mobile via column-reverse,
		   not by reordering the markup itself. Breakpoint matches core Gutenberg's own
		   columns-stack threshold so there's no gap where neither rule has applied yet. */
		@media (max-width: 781px) {
			.wpb-hero-split-cols { flex-direction: column-reverse; }
			.wpb-hero-split-text, .wpb-hero-split-photo { flex-basis: 100% !important; }
		}
		.wpb-hero-split-text h1 { font-size: 2.6rem; margin: 0 0 14px; }
		.wpb-hero-tagline { font-size: 1.15rem; margin: 0 0 10px; font-weight: 600; color: var(--wpb-primary); }
		.wpb-hero-split-photo img { width: 100%; height: auto; border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,.12); display: block; }
		.wpb-hero-split-placeholder { width: 100%; aspect-ratio: 4 / 3; border-radius: 10px; background: var(--wpb-primary); }
		.wpb-btn-outline { background: transparent; border: 2px solid #fff; }
		.wpb-btn { display: inline-block; background: var(--wpb-accent); color: #fff !important; padding: 12px 26px; border-radius: 6px; text-decoration: none; font-weight: 600; }
		.wpb-cta-band { background: var(--wpb-accent); color: #fff; text-align: center; padding: 48px 24px; }
		.wpb-cta-band h2 { margin: 0 0 8px; }
		.wpb-cta-band a { color: #fff; }
		.wpb-avatar { width: 52px; height: 52px; border-radius: 50%; background: var(--wpb-accent); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700; flex-shrink: 0; }
		.wpb-service-areas-section { background: #dde3ea; }
		.wpb-trust-bar { background: var(--wpb-primary); display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 56px; padding: 8px 24px; margin: 0 !important; }
		/* WordPress's own "is-layout-flow" default (applied automatically to every
		   wp:group that doesn't declare a layout type) adds margin-block-start to
		   every child but the first — made item 1 sit visibly higher than items
		   2/3 (found 2026-12-25 from a real screenshot, not theoretical). Flex
		   alignment on the parent can't fix a per-child margin, so it's reset
		   directly here instead. */
		.wpb-trust-item { display: flex; align-items: center; gap: 12px; color: #fff; font-weight: 700; font-size: 1.2rem; line-height: 1; white-space: nowrap; margin: 0 !important; }
		.wpb-trust-icon { display: flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 50%; background: var(--wpb-accent); color: #fff; flex-shrink: 0; }
		.wpb-faq { max-width: 900px; margin: 24px auto 0; }
		.wpb-faq details { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px 20px; margin-bottom: 12px; }
		.wpb-faq summary { font-weight: 600; cursor: pointer; }
		.wpb-faq p { margin: 12px 0 0; color: #374151; }
		.wpb-footer { background: var(--wpb-primary); color: rgba(255,255,255,.85); padding: 48px 24px 24px; }
		/* h3, not h5 — the deepest heading any profile's main content ever reaches is h3 (see
		   wpb_heading() callers), so an h5 here was skipping straight past h4 right after the
		   page's last h2, a real heading-order a11y failure (found 2026-12-25 via Lighthouse on
		   septicpartners.com, not a theoretical nitpick). Visual size is controlled by this rule,
		   not the tag, so dropping to h3 doesn't change how it looks. */
		.wpb-footer h3 { color: #fff; margin: 0 0 12px; font-size: 1rem; }
		.wpb-footer a { color: rgba(255,255,255,.85); text-decoration: none; }
		.wpb-footer-cols { display: flex; gap: 32px; max-width: 1100px; margin: 0 auto; flex-wrap: wrap; }
		.wpb-footer-cols > div { flex: 1 1 220px; }
		.wpb-footer-bottom { max-width: 1100px; margin: 32px auto 0; padding-top: 16px; border-top: 1px solid rgba(255,255,255,.15); font-size: .82rem; display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; }
		/* Padding+negative-margin keeps the visual row the same height while giving each link a
		   real >=24px tap target — Lighthouse flagged Privacy Policy/Blog here as too small/close
		   together, 2026-12-25. */
		.wpb-footer-bottom nav a { display: inline-block; padding: 7px 3px; margin: -7px -3px 0 7px; }
		.wpb-footer-disclaimer { max-width: 1100px; margin: 16px auto 0; font-size: .72rem; line-height: 1.6; color: rgba(255,255,255,.55); }
		/* The inline link shares its color with the surrounding disclaimer text, so without a
		   non-color cue it fails "links must be distinguishable from body text" — flagged
		   2026-12-25 on the Terms and Conditions link inside this exact paragraph. */
		.wpb-footer-disclaimer a { text-decoration: underline; }
		/* Base/hidden state defined BEFORE the mobile media query on purpose — a later unconditional
		   rule of equal specificity always wins the cascade regardless of a media query appearing
		   earlier, so this must come first or the media query's display:flex below gets overridden
		   right back to none (found live, 2026-12-25 — the bar was in the HTML and the media query
		   matched, but never actually appeared, purely from this ordering mistake). */
		.wpb-sticky-bar {
			display: none; position: fixed; left: 0; right: 0; bottom: 0; z-index: 999997;
			background: var(--wpb-accent); align-items: stretch; box-shadow: 0 -2px 10px rgba(0,0,0,.15);
		}
		.wpb-sticky-bar a {
			flex: 1; display: flex; align-items: center; justify-content: center; gap: 8px;
			color: #fff; text-decoration: none; font-weight: 700; font-size: 1rem; padding: 14px 8px;
		}
		.wpb-sticky-bar svg { width: 18px; height: 18px; flex-shrink: 0; }
		@media (max-width: 640px) {
			.wpb-nav-toggle { display: block; }
			/* Real collapsible drawer, not the old "just wrap onto more lines" behavior — nav is
			   hidden until toggled open, then stacks full-width below the header row. */
			.wpb-nav { display: none; flex-basis: 100%; flex-direction: column; margin-top: 12px; }
			.wpb-nav.wpb-nav-open { display: flex; }
			.wpb-nav a { margin: 0; padding: 10px 0; border-top: 1px solid #e5e7eb; }
			.wpb-header { flex-wrap: wrap; }
			/* Logo shrunk specifically so it fits on the SAME line as the hamburger button instead
			   of pushing it down to its own row — at the desktop size (110px image, 1.7rem text)
			   the two together were wider than a phone screen. */
			.wpb-logo-img { height: <?php echo (int) $s['logo_height_mobile']; ?>px; }
			.wpb-logo-icon { width: 22px; height: 22px; }
			.wpb-logo { font-size: 1.15rem; gap: 6px; }
			/* Trust bar: the desktop 56px gap became a huge vertical gap once items wrap to their
			   own line each (found from a real mobile screenshot — three lines with ~230px of
			   total dead space between them). Stacked and left-aligned reads as a compact list
			   instead of three lonely centered lines. */
			.wpb-trust-bar { flex-direction: column; align-items: flex-start; gap: 14px; }
			/* PlusCities' own floating "All Service Areas" pill now duplicates the Service Areas
			   link already folded into the new sticky call bar below — hidden on mobile rather
			   than having two separate fixed bottom elements compete for the same corner. Desktop
			   is unaffected; this is scoped to the same breakpoint as the sticky bar itself. */
			.pluscities-footer-pill { display: none !important; }
			/* Sticky bottom call bar — the single highest-value mobile conversion element for a
			   phone-first local-service site (same pattern Wren Appliance Repair, this session's
			   own reference site, already uses). Body gets matching bottom padding so the bar
			   never covers the last bit of real content/footer. */
			body { padding-bottom: 60px; }
			.wpb-sticky-bar { display: flex; }
		}
		/* Hello Elementor's own header (site title) and page-title both duplicate what our hero block + wpb-header already show — hide both, ours is the only header/title that should render.
		   Astra (2026-11-26) additionally ships its own real Footer Builder output (.site-footer/#colophon) with its own
		   leftover customizer content — hide it too, ours is the only footer that should render.
		   Astra's own entry-header/entry-title (2026-12-25) is a THIRD duplicate-title source .page-header
		   above never caught — it prints the raw page title ("Home", "About", "Services"...) above our hero/
		   about/etc. blocks, which already provide the real H1. Scoped to .page only (not .single-post) since
		   individual blog posts have no other title anywhere — their entry-title is the only one that should
		   stay visible. */
		.site-header, .page-header, .site-footer { display: none; }
		.page .entry-header { display: none; }
	</style>
	<?php
}, 20 );

/**
 * Simple header: business name + nav to the 5 pages. Works on any theme since
 * it's not a template part. A profile with its own custom header ships a
 * second mu-plugin file (its "chrome_dir") defining wpb_custom_header() —
 * when that function exists, it wins and this generic one never runs. This is
 * the only local-business-specific chrome in this file; every other hook
 * below (title, meta description, schema, Settings page) is shared by every
 * profile regardless of which header/footer it uses.
 */
add_action( 'wp_body_open', function () {
	if ( function_exists( 'wpb_custom_header' ) ) {
		wpb_custom_header();
		return;
	}
	$s = wpb_settings();
	$phoneDigits = preg_replace( '/[^0-9+]/', '', $s['phone'] );
	if ( $s['phone'] !== '' ) {
		echo '<div class="wpb-topbar"><a href="tel:' . esc_attr( $phoneDigits ) . '">' . esc_html( $s['phone'] ) . '</a>'
			. '<a class="wpb-topbar-cta" href="' . esc_url( wpb_page_url( 'contact' ) ) . '">Contact Us</a></div>';
	}
	$logoMark = $s['logo_url'] !== ''
		? '<img class="wpb-logo-img" src="' . esc_url( $s['logo_url'] ) . '" alt="">'
		: wpb_logo_icon_svg( $s['logo_icon'] );
	echo '<header class="wpb-header"><a class="wpb-logo" href="' . esc_url( home_url( '/' ) ) . '">' . $logoMark . esc_html( $s['business_name'] ) . '</a>';
	// Real mobile hamburger menu (2026-12-25) — below ~640px the nav previously just wrapped onto
	// extra lines inline in the header (found from a real mobile screenshot: 5 links wrapping
	// into a cramped two-line mess above the fold). Plain vanilla JS toggle, no build step/
	// dependency — Google's mobile-friendliness check renders JS fine, this is a completely
	// standard pattern. CSS alone hides/shows it; the button is hidden above the breakpoint so
	// desktop is untouched.
	echo '<button class="wpb-nav-toggle" aria-label="Toggle menu" aria-expanded="false" aria-controls="wpb-nav">'
		. '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>'
		. '</button>';
	echo '<nav class="wpb-nav" id="wpb-nav">';
	foreach ( wpb_nav_links( $s ) as [ $url, $label ] ) {
		echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</nav></header>';
	echo '<script>(function(){var b=document.querySelector(".wpb-nav-toggle"),n=document.getElementById("wpb-nav");if(b&&n){b.addEventListener("click",function(){var open=n.classList.toggle("wpb-nav-open");b.setAttribute("aria-expanded",open?"true":"false");});}})();</script>';
} );

/** Simple 4-column footer, same pattern already proven on the restoration demo site. See the header hook above for how a profile overrides this. */
add_action( 'wp_footer', function () {
	if ( function_exists( 'wpb_custom_footer' ) ) {
		wpb_custom_footer();
		return;
	}
	$s = wpb_settings();
	$year = get_option( 'wpb_created_year', gmdate( 'Y' ) );
	?>
	<footer class="wpb-footer">
		<div class="wpb-footer-cols">
			<div>
				<h3><?php echo esc_html( $s['business_name'] ); ?></h3>
				<p><?php echo esc_html( $s['tagline'] ); ?></p>
			</div>
			<div>
				<h3>Services</h3>
				<?php foreach ( array_slice( (array) $s['services'], 0, 6 ) as $service ) : ?>
					<?php $service_name = is_array( $service ) ? ( $service['name'] ?? '' ) : $service; ?>
					<?php if ( $service_name !== '' ) : ?>
						<div><a href="<?php echo esc_url( wpb_page_url( 'home' ) . '#services' ); ?>"><?php echo esc_html( $service_name ); ?></a></div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<div>
				<h3>Contact</h3>
				<p>
					<?php echo esc_html( $s['city'] . ', ' . $s['state'] ); ?><br>
					<?php echo esc_html( $s['phone'] ); ?><br>
					<?php echo esc_html( $s['email'] ); ?>
				</p>
			</div>
			<div>
				<h3>Service Area</h3>
				<p><?php echo esc_html( $s['service_area_region'] !== '' ? $s['service_area_region'] : $s['city'] . ' and the surrounding area' ); ?></p>
				<?php if ( $s['service_area_link'] !== '' ) : ?>
					<p><a href="<?php echo esc_url( $s['service_area_link'] ); ?>">View All Service Areas &rarr;</a></p>
				<?php endif; ?>
			</div>
		</div>
		<?php $domainName = preg_replace( '#^https?://(www\.)?#', '', home_url( '/' ) ); $domainName = rtrim( $domainName, '/' ); ?>
		<div class="wpb-footer-bottom">
			<span>&copy; <?php echo esc_html( $year ); ?> <?php echo esc_html( $s['business_name'] ); ?></span>
			<nav>
				<?php foreach ( wpb_nav_links( $s ) as [ $url, $label ] ) : ?>
					<a href="<?php echo esc_url( $url ); ?>" style="margin-left:14px;"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
				<a href="<?php echo esc_url( wpb_page_url( 'terms-and-conditions' ) ); ?>" style="margin-left:14px;">Terms and Conditions</a>
				<a href="<?php echo esc_url( wpb_page_url( 'privacy-policy' ) ); ?>" style="margin-left:14px;">Privacy Policy</a>
			</nav>
		</div>
		<p class="wpb-footer-disclaimer">
			<?php echo esc_html( $domainName ); ?> provides a free referral service connecting homeowners with independent local <?php echo esc_html( strtolower( $s['niche'] ) ); ?> providers. These providers operate independently, and <?php echo esc_html( $domainName ); ?> does not guarantee the quality or outcome of their work. Homeowners should verify that any provider they hire carries proper licensing and insurance, and should confirm the scope of work and any materials needed before it begins. Photos and videos on this site depict models, not the actual providers who may perform your service. Any advertiser relationships are identified with a &ldquo;Sponsored&rdquo; or &ldquo;Ad&rdquo; label. See our <a href="<?php echo esc_url( wpb_page_url( 'terms-and-conditions' ) ); ?>">Terms and Conditions</a> for additional details.
		</p>
	</footer>
	<?php
} );

/**
 * Sticky bottom call bar — mobile only (CSS hides it above the 640px breakpoint, same as the
 * hamburger toggle). Own hook, not folded into the footer one above, since it should render
 * regardless of whether a profile overrides the footer via wpb_custom_footer() — this is a
 * site-wide conversion element, not part of "the footer" as a design unit. Service Areas link
 * folded in here (rather than running alongside PlusCities' own floating pill) so there's one
 * bottom bar on mobile, not two competing for the same corner — see the CSS hiding that pill
 * on mobile for the other half of this.
 */
add_action( 'wp_footer', function () {
	$s = wpb_settings();
	if ( $s['phone'] === '' ) {
		return;
	}
	$phoneDigits = preg_replace( '/[^0-9+]/', '', $s['phone'] );
	echo '<div class="wpb-sticky-bar">';
	echo '<a href="tel:' . esc_attr( $phoneDigits ) . '"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M6.6 10.8c1.4 2.8 3.8 5.1 6.6 6.6l2.2-2.2c.3-.3.7-.4 1-.2 1.1.4 2.3.6 3.6.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1-9.4 0-17-7.6-17-17 0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.5.6 3.6.1.3 0 .7-.2 1z"></path></svg>Call ' . esc_html( $s['phone'] ) . '</a>';
	echo '</div>';
} );

/**
 * Simple Settings page (Settings → Site Settings) so the business name, phone,
 * tagline, colors, and services that drive the header/footer/SEO can be edited
 * right here in this site's own wp-admin — no need to go back to the tool that
 * created the site.
 */
add_action( 'admin_menu', function () {
	add_options_page( 'Site Settings', 'Site Settings', 'manage_options', 'wpb-site-settings', 'wpb_render_settings_page' );
} );

function wpb_settings_fields(): array {
	return [
		'wpb_business_name' => 'Business Name',
		'wpb_tagline'       => 'Tagline',
		'wpb_phone'         => 'Phone',
		'wpb_email'         => 'Email',
		'wpb_city'          => 'City',
		'wpb_state'         => 'State',
		'wpb_primary_color' => 'Primary Color (footer background)',
		'wpb_accent_color'  => 'Accent Color (buttons, links)',
		'wpb_service_area_region' => 'Service Area Region',
		'wpb_service_area_link'   => 'Service Area Link (blank hides the whole Service Areas section)',
	];
}

function wpb_render_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( isset( $_POST['wpb_settings_nonce'] ) && wp_verify_nonce( $_POST['wpb_settings_nonce'], 'wpb_save_settings' ) ) {
		foreach ( wpb_settings_fields() as $key => $label ) {
			if ( isset( $_POST[ $key ] ) ) {
				update_option( $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			}
		}
		if ( isset( $_POST['wpb_services'] ) ) {
			$services = array_values( array_filter( array_map( 'trim', explode( "\n", wp_unslash( $_POST['wpb_services'] ) ) ) ) );
			update_option( 'wpb_services', $services );
		}
		if ( isset( $_POST['wpb_service_area_cities'] ) ) {
			$cities = array_values( array_filter( array_map( 'trim', explode( "\n", wp_unslash( $_POST['wpb_service_area_cities'] ) ) ) ) );
			update_option( 'wpb_service_area_cities', $cities );
		}
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	$s = wpb_settings();
	?>
	<div class="wrap">
		<h1>Site Settings</h1>
		<p>These fields drive the header, footer, and SEO tags on every page — editing them here updates the whole site at once.</p>
		<form method="post">
			<?php wp_nonce_field( 'wpb_save_settings', 'wpb_settings_nonce' ); ?>
			<table class="form-table">
				<?php foreach ( wpb_settings_fields() as $key => $label ) : ?>
					<tr>
						<th><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<?php if ( strpos( $key, 'color' ) !== false ) : ?>
								<input type="color" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( get_option( $key, '' ) ); ?>">
							<?php else : ?>
								<input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( get_option( $key, '' ) ); ?>">
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th><label for="wpb_services">Services (one per line)</label></th>
					<td><textarea name="wpb_services" id="wpb_services" rows="6" class="large-text"><?php echo esc_textarea( implode( "\n", (array) $s['services'] ) ); ?></textarea></td>
				</tr>
				<tr>
					<th><label for="wpb_service_area_cities">Service Area Cities (one per line)</label></th>
					<td><textarea name="wpb_service_area_cities" id="wpb_service_area_cities" rows="6" class="large-text"><?php echo esc_textarea( implode( "\n", (array) $s['service_area_cities'] ) ); ?></textarea></td>
				</tr>
			</table>
			<?php submit_button( 'Save Settings' ); ?>
		</form>
	</div>
	<?php
}

/**
 * Our own per-page title, saved at creation time — WordPress's default
 * title-tag logic shows just the site name on the static front page
 * regardless of that page's post_title, which left every WP Builder site
 * showing the same title on every page. This overrides it everywhere a
 * custom title was actually saved, front page included.
 */
add_filter( 'pre_get_document_title', function ( $title ) {
	// A PlusCities URL (city/service page, hub page) isn't a real registered
	// post/page, so WordPress's main query falls through to is_home() === true
	// (nothing else to query by) — which made this function treat it as the
	// Blog page and return THAT page's title here, before PlusCities' own
	// later-priority title filter even ran. Found live 2026-12-26 on a real
	// client site. get_query_var() is free/safe to call even if PlusCities'
	// plugin isn't installed on a given site — it just returns ''/false.
	if ( get_query_var( 'pluscities_slug' ) || get_query_var( 'pluscities_hub' ) ) {
		return $title;
	}
	// The designated posts/blog page is NOT is_singular() (it's treated as a
	// home/archive context even though it's a real 'page' with its own saved
	// title/description) — found 2026-12-25 checking why /blog/ showed WordPress's
	// raw default title and no meta description despite wpb_lb_seo() saving both
	// for it same as every other page.
	$id = is_singular() ? get_queried_object_id() : ( is_home() ? (int) get_option( 'page_for_posts' ) : 0 );
	if ( $id ) {
		$custom = get_post_meta( $id, '_wpb_seo_title', true );
		if ( $custom ) {
			return $custom;
		}
	}
	return $title;
}, 20 );

/**
 * Builds the site's JSON-LD schema object. Which shape to build is profile
 * data (the `wpb_schema_type` option, set once at creation time from the
 * profile's own site_options — see wpb_lb_site_options() for local-business),
 * not hardcoded here. A future profile just needs a new case, not a new
 * mechanism: adding e.g. `SoftwareApplication` for a SaaS marketing site
 * means one more branch below, nothing structural.
 */
function wpb_build_schema( array $s ): array {
	$type = get_option( 'wpb_schema_type', 'LocalBusiness' );
	switch ( $type ) {
		case 'SoftwareApplication':
			return [
				'@context'      => 'https://schema.org',
				'@type'         => 'SoftwareApplication',
				'name'          => $s['business_name'] ?: get_bloginfo( 'name' ),
				'applicationCategory' => 'BusinessApplication',
				'url'           => home_url( '/' ),
			];
		case 'LocalBusiness':
		default:
			$schema = [
				'@context'  => 'https://schema.org',
				'@type'     => 'LocalBusiness',
				'name'      => $s['business_name'],
				'telephone' => $s['phone'],
				'email'     => $s['email'],
				'url'       => home_url( '/' ),
				'address'   => [
					'@type'           => 'PostalAddress',
					'addressLocality' => $s['city'],
					'addressRegion'   => $s['state'],
				],
			];
			// Reflects the real multi-city footprint named in the Service Areas
			// block — omitted entirely when that field is blank, same as the
			// block itself, rather than asserting a single-city area every
			// other live service-area page (on a paired system) contradicts.
			if ( ! empty( $s['service_area_cities'] ) ) {
				$schema['areaServed'] = array_map(
					fn( $city ) => [ '@type' => 'City', 'name' => $city ],
					(array) $s['service_area_cities']
				);
			}
			return $schema;
	}
}

/**
 * Meta description, canonical URL, Open Graph/Twitter tags, and schema — no
 * SEO plugin needed. Entirely generic (reads whatever title/description was
 * saved per-page plus a couple of site-wide options) so every profile gets
 * this for free; nothing here is local-business-specific.
 */
add_action( 'wp_head', function () {
	// Same PlusCities-route guard as the title filter above — without it,
	// this echoed a second, WRONG meta description/og:title/og:url/schema
	// block (the Blog page's) right after PlusCities' own correct ones on
	// every city/service page, since is_home() resolves true here too. Found
	// live 2026-12-26 via an SEO audit: a crawler read the second (wrong) set.
	if ( get_query_var( 'pluscities_slug' ) || get_query_var( 'pluscities_hub' ) ) {
		return;
	}
	// Same posts-page exception as the title filter above — is_singular() is
	// false there, but it's a real page with its own saved SEO meta that
	// should render here too, not just plain WP defaults.
	$id = is_singular() ? get_the_ID() : ( is_home() ? (int) get_option( 'page_for_posts' ) : 0 );
	if ( ! $id ) {
		return;
	}
	$s = wpb_settings();

	$desc = get_post_meta( $id, '_wpb_meta_description', true );
	if ( $desc ) {
		echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
	}

	// Canonical URL is NOT added here — WordPress core already outputs one via
	// its own rel_canonical() hook on wp_head (confirmed live: adding a second
	// one here produced a visible duplicate <link rel="canonical"> tag).
	$permalink = get_permalink( $id );

	$ogTitle = get_post_meta( $id, '_wpb_seo_title', true ) ?: get_the_title( $id );
	$ogImage = has_post_thumbnail( $id )
		? get_the_post_thumbnail_url( $id, 'large' )
		: get_option( 'wpb_og_image', '' );

	echo '<meta property="og:type" content="website">' . "\n";
	echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '">' . "\n";
	echo '<meta property="og:title" content="' . esc_attr( $ogTitle ) . '">' . "\n";
	if ( $desc ) {
		echo '<meta property="og:description" content="' . esc_attr( $desc ) . '">' . "\n";
	}
	echo '<meta property="og:url" content="' . esc_url( $permalink ) . '">' . "\n";
	if ( $ogImage ) {
		echo '<meta property="og:image" content="' . esc_url( $ogImage ) . '">' . "\n";
	}
	echo '<meta name="twitter:card" content="' . ( $ogImage ? 'summary_large_image' : 'summary' ) . '">' . "\n";

	$schema = wpb_build_schema( $s );
	echo '<script type="application/ld+json">' . wp_json_encode( $schema ) . '</script>' . "\n";

	// FAQPage, gated to the front page only — the FAQ block (local-business
	// profile's 'home' page_type) only ever renders there, and a Google
	// FAQPage rich-result requires the schema to match what's actually
	// visible on that exact page, not just exist somewhere on the site.
	if ( is_front_page() && ! empty( $s['faqs'] ) ) {
		$faqSchema = [
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => array_map( fn( $faq ) => [
				'@type'          => 'Question',
				'name'           => $faq['question'],
				'acceptedAnswer' => [ '@type' => 'Answer', 'text' => $faq['answer'] ],
			], (array) $s['faqs'] ),
		];
		echo '<script type="application/ld+json">' . wp_json_encode( $faqSchema ) . '</script>' . "\n";
	}
}, 25 );
