<?php
/** Podcast archive and native category listings. */

defined( 'ABSPATH' ) || exit;

get_header();

global $wp_query;
$archive_url = get_post_type_archive_link( 'podcast' );
$filters     = mm_voiceweb_podcast_filters();
$category    = is_tax( 'podcast_category' ) ? get_queried_object_id() : $filters['category'];
$filtered    = $category || '' !== $filters['title'];
$heading     = $filtered ? cn_translate( 'نتایج جستجو' ) : cn_translate( 'همه مجموعه‌ها' );
if ( $category && '' === $filters['title'] ) {
	$term = get_term( $category, 'podcast_category' );
	if ( $term instanceof WP_Term ) {
		$heading = $term->name;
	}
}
?>
<main class="mm-podcast-page mm-podcast-archive">
	<header class="mm-podcast-banner">
		<h1><?php echo esc_html( cn_translate( 'پادکست‌ها' ) ); ?></h1>
		<form class="mm-podcast-filter" action="<?php echo esc_url( $archive_url ); ?>" method="get" role="search" aria-label="<?php echo esc_attr( cn_translate( 'جستجوی پادکست‌ها' ) ); ?>">
			<?php if ( ! get_option( 'permalink_structure' ) ) : ?>
				<input type="hidden" name="post_type" value="podcast">
			<?php endif; ?>
			<label class="mm-podcast-filter__title">
				<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
				<span class="screen-reader-text"><?php echo esc_html( cn_translate( 'عنوان پادکست' ) ); ?></span>
				<input type="search" name="podcast_title" value="<?php echo esc_attr( $filters['title'] ); ?>" maxlength="150" placeholder="<?php echo esc_attr( cn_translate( 'جستجو در عنوان پادکست‌ها' ) ); ?>">
			</label>
			<label for="podcast-category" class="screen-reader-text"><?php echo esc_html( cn_translate( 'دسته پادکست' ) ); ?></label>
			<?php
			wp_dropdown_categories(
				array(
					'taxonomy'          => 'podcast_category',
					'id'                => 'podcast-category',
					'name'              => 'podcast_cat',
					'show_option_none'  => cn_translate( 'همه دسته‌ها' ),
					'option_none_value' => '0',
					'hierarchical'      => true,
					'orderby'           => 'name',
					'selected'          => $category,
				)
			);
			?>
			<button type="submit"><?php echo esc_html( cn_translate( 'جستجو' ) ); ?></button>
		</form>
	</header>

	<div class="mm-podcast-results">
		<h2>
			<?php echo esc_html( $heading ); ?>
			<span><?php echo esc_html( number_format_i18n( $wp_query->found_posts ) ); ?></span>
		</h2>
		<?php if ( $filtered ) : ?>
			<a href="<?php echo esc_url( $archive_url ); ?>"><?php echo esc_html( cn_translate( 'پاک کردن فیلترها' ) ); ?></a>
		<?php endif; ?>
	</div>
	<?php
	if ( have_posts() ) {
		get_template_part( 'template-parts/podcast/grid', null, array( 'collections' => $wp_query->posts ) );
		the_posts_pagination(
			array(
				'mid_size'  => 1,
				'prev_text' => esc_html( cn_category_text( 'previous' ) ),
				'next_text' => esc_html( cn_category_text( 'next' ) ),
			)
		);
	} else {
		?>
		<p class="mm-podcast-empty">
			<?php echo esc_html( $filtered ? cn_translate( 'مجموعه‌ای پیدا نشد. عنوان دیگری بنویسید یا دسته را تغییر دهید.' ) : cn_translate( 'هنوز پادکستی منتشر نشده است.' ) ); ?>
		</p>
		<?php
	}
	?>
</main>
<?php get_footer(); ?>
