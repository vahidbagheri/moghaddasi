<?php
/** Academy introduction and a live preview of the course catalogue. */
defined( 'ABSPATH' ) || exit;

$editorial = $args['slides'] ?? array();
$intro = $editorial[0] ?? array();
$title = $intro['title'] ?? "پرسش‌های عمیق،\nیادگیری آگاهانه";
$title_lines = preg_split( '/\R/u', trim( $title ), 2 );
$description = ( $intro['description'] ?? '' ) ?: 'دوره‌ها و مسیرهای آموزشی برای فهم بهتر خود، روابط و انتخاب‌های زندگی.';
$eyebrow = ( $intro['eyebrow'] ?? '' ) ?: 'یادگیری با محمود مقدسی';
$portrait_id = absint( $intro['image'] ?? 0 );
$mobile_id = absint( $intro['mobile_image'] ?? 0 );
$portrait_sizes = '(max-width: 539px) 49vw, (max-width: 767px) 240px, (max-width: 1100px) 26vw, 305px';
$portrait_attrs = array( 'alt' => '', 'loading' => 'eager', 'fetchpriority' => 'high', 'decoding' => 'async', 'sizes' => $portrait_sizes );
$portrait = $portrait_id ? wp_get_attachment_image( $portrait_id, 'large', false, $portrait_attrs ) : '';
$mobile_src = $mobile_id ? wp_get_attachment_image_url( $mobile_id, 'medium_large' ) : '';
$links = array(
	'primary'   => ! empty( $intro['primary']['url'] ) ? $intro['primary'] : array( 'url' => $args['shop'], 'title' => 'مشاهدهٔ دوره‌ها' ),
	'secondary' => $intro['secondary'] ?? array(),
);
if ( empty( $links['secondary']['url'] ) && shortcode_exists( 'mm_academy_advisor' ) ) {
	$links['secondary'] = array( 'url' => '#learning-guide', 'title' => 'راهنمای انتخاب آموزش' );
}

$showcase = array();
foreach ( $args['products'] ?? array() as $product ) {
	if ( function_exists( 'mm_academy_is_course' ) && ! mm_academy_is_course( $product->get_id() ) ) {
		continue;
	}
	$showcase[] = array(
		'title' => $product->get_name(),
		'label' => 'از دوره‌های آکادمی',
		'link'  => array( 'url' => $product->get_permalink() ),
		'image' => $product->get_image_id(),
		'cover' => mm_voiceweb_course_editorial_cover( $product->get_slug() ),
	);
	if ( count( $showcase ) === 5 ) {
		break;
	}
}
$course_count = count( $showcase );
foreach ( array_slice( $editorial, 1 ) as $slide ) {
	$showcase[] = array(
		'title' => $slide['title'],
		'label' => ( $slide['eyebrow'] ?? '' ) ?: 'از آکادمی',
		'link'  => $slide['primary'] ?? array(),
		'image' => ( $slide['image'] ?? 0 ) ?: ( $slide['floating_images'][0]['image'] ?? 0 ),
		'cover' => '',
	);
}

$count = count( $showcase );
$interval = max( 5, min( 20, (int) voiceweb_front_value( 'interval', 6 ) ) );
$autoplay = $course_count > 1 || voiceweb_front_value( 'autoplay', false );
$tone = in_array( $intro['tone'] ?? '', array( 'ink', 'rose' ), true ) ? $intro['tone'] : 'ice';
?>
<section class="mm-showcase" data-tone="<?php echo esc_attr( $tone ); ?>" aria-labelledby="mm-showcase-title">
	<div class="mm-showcase__intro">
		<p class="mm-showcase__eyebrow"><bdi><?php echo esc_html( $eyebrow ); ?></bdi></p>
		<h1 id="mm-showcase-title"><?php echo esc_html( $title_lines[0] ); ?><?php if ( ! empty( $title_lines[1] ) ) : ?>
			<span><?php echo esc_html( $title_lines[1] ); ?></span>
		<?php endif; ?></h1>
		<p class="mm-showcase__description"><?php echo esc_html( $description ); ?></p>
		<div class="mm-showcase__actions">
			<?php foreach ( $links as $kind => $link ) : ?>
				<?php if ( ! empty( $link['url'] ) && ! empty( $link['title'] ) ) : ?>
					<a class="mm-showcase__action mm-showcase__action--<?php echo esc_attr( $kind ); ?>" href="<?php echo esc_url( $link['url'] ); ?>"<?php if ( ( $link['target'] ?? '' ) === '_blank' ) : ?> target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html( $link['title'] ); ?></a>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
	</div>

	<div class="mm-showcase__stage<?php echo $count > 1 ? ' mm-showcase__stage--carousel' : ''; ?>"
		<?php if ( $count > 1 ) : ?>
			data-vw-hero-carousel data-autoplay="<?php echo $autoplay ? '1' : '0'; ?>" data-interval="<?php echo esc_attr( $interval ); ?>"
			role="region" aria-roledescription="گردونه" aria-label="نمایش دوره‌ها و معرفی‌های آکادمی"
		<?php endif; ?>>
		<div class="mm-showcase__surface" data-vw-hero-gesture>
			<div class="mm-showcase__rings" aria-hidden="true"></div>
			<figure class="mm-showcase__portrait">
				<picture>
					<?php if ( $mobile_src ) : ?>
						<source media="(max-width: 767px)" srcset="<?php echo esc_attr( wp_get_attachment_image_srcset( $mobile_id, 'medium_large' ) ?: $mobile_src ); ?>" sizes="<?php echo esc_attr( $portrait_sizes ); ?>">
					<?php endif; ?>
					<?php if ( $portrait ) : ?>
						<?php echo $portrait; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core attachment markup. ?>
					<?php else : ?>
						<img src="<?php echo esc_url( get_theme_file_uri( 'assets/images/mahmoud-moghaddasi.jpg' ) ); ?>" alt="" width="640" height="640" decoding="async" fetchpriority="high">
					<?php endif; ?>
				</picture>
				<figcaption class="mm-showcase__name">محمود مقدسی</figcaption>
			</figure>
			<?php if ( $count ) : ?>
				<div class="mm-showcase__deck">
					<?php foreach ( $showcase as $index => $item ) : ?>
						<article class="mm-showcase__slide<?php echo $index === 0 ? ' is-active' : ''; ?>" data-vw-hero-slide data-hero-title="<?php echo esc_attr( $item['title'] ); ?>"
							<?php if ( $count > 1 ) : ?>
								role="group" aria-roledescription="اسلاید" aria-label="<?php echo esc_attr( sprintf( '%s از %s', number_format_i18n( $index + 1 ), number_format_i18n( $count ) ) ); ?>"
							<?php endif; ?>
							<?php echo $index === 0 ? 'aria-hidden="false"' : 'aria-hidden="true" inert'; ?>>
							<div class="mm-showcase__books" aria-hidden="true">
								<div class="mm-showcase__book mm-showcase__book--back"></div>
								<div class="mm-showcase__book mm-showcase__book--cover">
									<?php
									$book_image = $item['image'] ? wp_get_attachment_image( $item['image'], 'medium', false, array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async', 'sizes' => '(max-width: 539px) 31vw, 180px' ) ) : '';
									if ( $book_image ) {
										echo $book_image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core attachment markup.
									} elseif ( $item['cover'] ) {
										?>
										<img src="<?php echo esc_url( $item['cover'] ); ?>" width="720" height="510" alt="" loading="lazy" decoding="async">
										<?php
									}
									?>
								</div>
							</div>
							<div class="mm-showcase__selection">
								<p class="mm-showcase__selection-label"><?php echo esc_html( $item['label'] ); ?></p>
								<h2 class="mm-showcase__selection-title">
									<?php if ( ! empty( $item['link']['url'] ) ) : ?>
										<a href="<?php echo esc_url( $item['link']['url'] ); ?>"<?php if ( ( $item['link']['target'] ?? '' ) === '_blank' ) : ?> target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html( $item['title'] ); ?></a>
									<?php else : ?>
										<?php echo esc_html( $item['title'] ); ?>
									<?php endif; ?>
								</h2>
							</div>
						</article>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>

		<?php if ( $count > 1 ) : ?>
			<div class="mm-showcase__controls" data-vw-hero-controls hidden>
				<button type="button" data-vw-hero-prev aria-label="نمایش قبلی"><?php echo voiceweb_front_icon( is_rtl() ? 'right' : 'left' ); ?></button>
				<span class="mm-showcase__count" aria-hidden="true"><b data-vw-hero-index><?php echo esc_html( number_format_i18n( 1 ) ); ?></b><span>/</span><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
				<button type="button" data-vw-hero-next aria-label="نمایش بعدی"><?php echo voiceweb_front_icon( is_rtl() ? 'left' : 'right' ); ?></button>
				<button class="mm-showcase__toggle" type="button" data-vw-hero-toggle data-pause-label="توقف پخش خودکار" data-play-label="شروع پخش خودکار" aria-label="توقف پخش خودکار">
					<span data-vw-hero-pause-icon><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M9 6v12m6-12v12"/></svg></span>
					<span data-vw-hero-play-icon hidden><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M8 5.8a.8.8 0 0 1 1.24-.67l9.14 6.2a.8.8 0 0 1 0 1.34l-9.14 6.2A.8.8 0 0 1 8 18.2z"/></svg></span>
				</button>
			</div>
			<p class="vw-store-sr" data-vw-hero-status role="status" aria-live="polite" aria-atomic="true"></p>
		<?php endif; ?>
	</div>
</section>
