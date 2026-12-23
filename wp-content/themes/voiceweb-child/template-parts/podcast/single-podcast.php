<?php
/** Collection detail, routed by VoiceWeb's single.php. */

defined( 'ABSPATH' ) || exit;

$podcast_id = get_the_ID();
$locked     = post_password_required( $podcast_id );
$summary    = $locked ? array() : mm_voiceweb_podcast_summary( $podcast_id );
$terms      = get_the_term_list( $podcast_id, 'podcast_category', '', ' ' );
?>
<main class="mm-podcast-page mm-podcast-single">
	<a class="mm-podcast-back" href="<?php echo esc_url( get_post_type_archive_link( 'podcast' ) ); ?>">
		<?php echo voiceweb_front_icon( 'arrow' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static theme SVG. ?>
		<?php echo esc_html( cn_translate( 'همه پادکست‌ها' ) ); ?>
	</a>
	<header class="mm-podcast-banner">
		<?php get_template_part( 'template-parts/podcast/cover', null, array( 'post_id' => $podcast_id, 'single' => true ) ); ?>
		<div class="mm-podcast-intro">
			<?php if ( $terms && ! is_wp_error( $terms ) ) : ?>
				<div class="mm-podcast-terms"><?php echo wp_kses_post( $terms ); ?></div>
			<?php endif; ?>
			<h1><?php echo esc_html( get_the_title() ?: cn_translate( 'پادکست بدون عنوان' ) ); ?></h1>
			<?php
			if ( ! $locked ) {
				get_template_part( 'template-parts/podcast/stats', null, $summary );
			}
			?>
		</div>
	</header>

	<?php if ( $locked || '' !== trim( get_the_content() ) ) : ?>
		<div class="mm-podcast-copy">
			<?php
			the_content();
			wp_link_pages();
			?>
		</div>
	<?php elseif ( has_excerpt() ) : ?>
		<div class="mm-podcast-copy"><?php the_excerpt(); ?></div>
	<?php endif; ?>

	<?php if ( ! $locked ) : ?>
		<section aria-labelledby="podcast-episodes-title" class="mm-podcast-episodes">
			<h2 id="podcast-episodes-title"><?php echo esc_html( cn_translate( 'قسمت‌ها' ) ); ?></h2>
			<?php if ( $summary['count'] ) : ?>
				<ol role="list">
					<?php
					foreach ( mm_voiceweb_podcast_episodes( $podcast_id ) as $index => $row ) :
						$number = $index + 1;
						$title  = trim( (string) $row['title'] ) ?: cn_translate( 'بدون عنوان' );
						$audio  = absint( $row['audio'] );
						$url    = mm_voiceweb_podcast_is_audio( $audio ) ? wp_get_attachment_url( $audio ) : '';
						?>
						<li id="episode-<?php echo (int) $number; ?>">
							<h3>
								<span><?php echo esc_html( sprintf( cn_translate( 'قسمت %s' ), cn_localize_digits( $number ) ) ); ?></span>
								<?php echo esc_html( $title ); ?>
							</h3>
							<?php if ( ! empty( $row['description'] ) ) : ?>
								<div class="mm-podcast-copy"><?php echo wp_kses_post( $row['description'] ); ?></div>
							<?php endif; ?>
							<?php
							if ( $url ) {
								get_template_part(
									'template-parts/podcast/player',
									null,
									array(
										'number'   => $number,
										'title'    => $title,
										'url'      => $url,
										'duration' => $summary['durations'][ $audio ] ?? 0,
									)
								);
							} else {
								?>
								<p class="mm-podcast-unavailable"><?php echo esc_html( cn_translate( 'فایل صوتی این قسمت در دسترس نیست.' ) ); ?></p>
								<?php
							}
							?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php else : ?>
				<p class="mm-podcast-empty"><?php echo esc_html( cn_translate( 'هنوز قسمتی برای این مجموعه منتشر نشده است.' ) ); ?></p>
			<?php endif; ?>
		</section>
	<?php endif; ?>
</main>
