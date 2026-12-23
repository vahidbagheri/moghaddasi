<?php
/** Latest series, hidden until the first public collection is published. */

defined( 'ABSPATH' ) || exit;

$collections = mm_voiceweb_home_podcasts();
if ( ! $collections ) {
	return;
}
?>
<section class="vw-store-section mm-podcast-home" aria-labelledby="home-podcasts-title">
	<div class="vw-store-heading">
		<h2 id="home-podcasts-title"><?php echo esc_html( cn_translate( 'پادکست‌ها' ) ); ?></h2>
		<?php
		voiceweb_front_link(
			array(
				'url'   => get_post_type_archive_link( 'podcast' ),
				'title' => cn_translate( 'مشاهده همه پادکست‌ها' ),
			)
		);
		?>
	</div>
	<?php get_template_part( 'template-parts/podcast/grid', null, array( 'collections' => $collections ) ); ?>
</section>
