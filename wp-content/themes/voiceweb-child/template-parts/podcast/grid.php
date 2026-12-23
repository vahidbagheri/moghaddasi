<?php
/** Reuse the same cards without replacing the global WordPress post. */

defined( 'ABSPATH' ) || exit;

$collections = $args['collections'];
mm_voiceweb_prime_podcast_media( $collections );
?>
<div class="mm-podcast-grid">
	<?php
	foreach ( $collections as $collection ) :
		$locked = post_password_required( $collection );
		$title  = get_the_title( $collection ) ?: cn_translate( 'پادکست بدون عنوان' );
		$intro  = wp_trim_words( wp_strip_all_tags( get_the_excerpt( $collection ) ), 24 );
		?>
		<article class="mm-podcast-card">
			<a href="<?php echo esc_url( get_permalink( $collection ) ); ?>" aria-labelledby="podcast-title-<?php echo (int) $collection->ID; ?>">
				<div class="mm-podcast-card__media">
					<?php get_template_part( 'template-parts/podcast/cover', null, array( 'post_id' => $collection->ID ) ); ?>
					<span class="mm-podcast-card__play" aria-hidden="true">
						<svg viewBox="0 0 24 24" fill="currentColor" focusable="false"><path d="M6 4.9a1.5 1.5 0 0 1 2.3-1.3l12 7.1a1.5 1.5 0 0 1 0 2.6l-12 7.1A1.5 1.5 0 0 1 6 19.1z"/></svg>
					</span>
				</div>
				<div class="mm-podcast-card__body">
					<h3 id="podcast-title-<?php echo (int) $collection->ID; ?>"><?php echo esc_html( $title ); ?></h3>
					<?php if ( $intro ) : ?>
						<p><?php echo esc_html( $intro ); ?></p>
					<?php endif; ?>
					<?php
					if ( ! $locked ) {
						get_template_part( 'template-parts/podcast/stats', null, mm_voiceweb_podcast_summary( $collection->ID ) );
					}
					?>
				</div>
			</a>
		</article>
	<?php endforeach; ?>
</div>
