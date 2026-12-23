<?php
/**
 * An episode player with native controls until JavaScript takes over.
 *
 * @package voiceweb-child
 */

defined( 'ABSPATH' ) || exit;

$url      = $args['url'] ?? '';
$duration = absint( $args['duration'] ?? 0 );
/* translators: 1: episode number, 2: episode title. */
$label = sprintf( cn_translate( 'پخش‌کنندهٔ قسمت %1$s، %2$s' ), cn_localize_digits( $args['number'] ), $args['title'] );
?>
<div class="mm-podcast-player" role="group" aria-label="<?php echo esc_attr( $label ); ?>">
	<audio controls preload="none" src="<?php echo esc_url( $url ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
		<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( cn_translate( 'باز کردن فایل صوتی' ) ); ?></a>
	</audio>
	<?php if ( $duration ) : ?>
		<noscript><?php echo esc_html( cn_translate( 'مدت قسمت' ) ); ?> <bdi dir="ltr"><?php echo esc_html( mm_voiceweb_podcast_clock( $duration ) ); ?></bdi></noscript>
	<?php endif; ?>
	<div class="mm-podcast-player__controls" hidden>
		<button type="button" class="mm-podcast-player__play"
			data-play="<?php echo esc_attr( cn_translate( 'پخش' ) ); ?>"
			data-pause="<?php echo esc_attr( cn_translate( 'مکث' ) ); ?>">
			<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false">
				<path d="M6 4.9a1.5 1.5 0 0 1 2.3-1.3l12 7.1a1.5 1.5 0 0 1 0 2.6l-12 7.1A1.5 1.5 0 0 1 6 19.1z"/>
				<path d="M5 4h5v16H5zm9 0h5v16h-5z"/>
			</svg>
		</button>
		<div class="mm-podcast-player__timeline" dir="ltr">
			<span data-elapsed><?php echo esc_html( mm_voiceweb_podcast_clock( 0 ) ); ?></span>
			<input type="range" min="0" max="<?php echo (int) $duration; ?>" step="1" value="0"
				aria-label="<?php echo esc_attr( cn_translate( 'زمان پخش' ) ); ?>">
			<span data-duration><?php echo $duration ? esc_html( mm_voiceweb_podcast_clock( $duration ) ) : '--:--'; ?></span>
		</div>
		<div class="mm-podcast-player__options">
			<select dir="ltr" aria-label="<?php echo esc_attr( cn_translate( 'سرعت پخش' ) ); ?>">
				<?php foreach ( array( '0.5', '0.75', '1', '1.25', '1.5', '1.75', '2' ) as $rate ) : ?>
					<option value="<?php echo esc_attr( $rate ); ?>" <?php selected( '1', $rate ); ?>><?php echo esc_html( cn_localize_digits( $rate ) ); ?>×</option>
				<?php endforeach; ?>
			</select>
			<button type="button" class="mm-podcast-player__mute"
				data-mute="<?php echo esc_attr( cn_translate( 'قطع صدا' ) ); ?>"
				data-unmute="<?php echo esc_attr( cn_translate( 'وصل صدا' ) ); ?>">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
					<polygon points="2,9 6,9 12,4 12,20 6,15 2,15"/>
					<path d="M16 8a6 6 0 0 1 0 8m3-11a10 10 0 0 1 0 14"/>
					<path d="m16 9 6 6m0-6-6 6"/>
				</svg>
			</button>
			<input type="range" dir="ltr" min="0" max="100" step="1" value="100"
				aria-label="<?php echo esc_attr( cn_translate( 'بلندی صدا' ) ); ?>">
		</div>
	</div>
	<div class="mm-podcast-player__error" role="alert" hidden>
		<?php echo esc_html( cn_translate( 'پخش ممکن نشد. دوباره تلاش کنید یا فایل را مستقیم باز کنید.' ) ); ?>
		<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( cn_translate( 'باز کردن فایل صوتی' ) ); ?></a>
	</div>
</div>
