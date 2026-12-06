<?php
/**
 * The Blog page and its category archives. A real full-document template
 * (get_header()/get_footer()) so wp-builder-site.php's wp_body_open/wp_footer
 * hooks fire exactly as on every other page — not a parallel header/footer.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
get_header();
$postsPageId = (int) get_option( 'page_for_posts' );
?>
<main class="wpb-wrap wpb-blog-archive">
	<h1><?php echo is_category() ? esc_html( single_cat_title( '', false ) ) : 'Blog'; ?></h1>

	<nav class="wpb-blog-pills">
		<a class="wpb-pill<?php echo ! is_category() ? ' active' : ''; ?>" href="<?php echo esc_url( $postsPageId ? get_permalink( $postsPageId ) : home_url( '/' ) ); ?>">All</a>
		<?php foreach ( get_categories( [ 'hide_empty' => true ] ) as $cat ) : ?>
			<a class="wpb-pill<?php echo ( is_category() && get_queried_object_id() === $cat->term_id ) ? ' active' : ''; ?>" href="<?php echo esc_url( get_category_link( $cat ) ); ?>"><?php echo esc_html( $cat->name ); ?></a>
		<?php endforeach; ?>
	</nav>

	<div class="wpb-blog-list">
		<?php if ( have_posts() ) : while ( have_posts() ) : the_post();
			$cats = get_the_category();
			$catName = $cats[0]->name ?? '';
			?>
			<article class="wpb-blog-card">
				<div class="wpb-blog-card-media">
					<?php if ( has_post_thumbnail() ) : ?>
						<a href="<?php the_permalink(); ?>"><?php the_post_thumbnail( 'large' ); ?></a>
					<?php endif; ?>
					<span class="wpb-blog-card-badge"><?php echo esc_html( get_the_date() ); ?><?php echo $catName ? ' &middot; ' . esc_html( $catName ) : ''; ?></span>
				</div>
				<h2 class="wpb-blog-card-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
				<p class="wpb-blog-card-excerpt"><?php echo esc_html( get_the_excerpt() ); ?></p>
			</article>
		<?php endwhile; else : ?>
			<p>No posts yet.</p>
		<?php endif; ?>
	</div>

	<?php the_posts_pagination(); ?>
</main>
<?php get_footer(); ?>
