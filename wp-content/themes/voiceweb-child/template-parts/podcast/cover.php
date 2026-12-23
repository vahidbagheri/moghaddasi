<?php
/** The adjacent heading names the collection, including when no image is available. */

defined( 'ABSPATH' ) || exit;

$single = ! empty( $args['single'] );
$cover  = get_the_post_thumbnail(
	$args['post_id'],
	'medium_large',
	array(
		'loading'  => $single ? 'eager' : 'lazy',
		'alt'      => '',
		'decoding' => 'async',
		'sizes'    => $single ? '320px' : '(max-width: 599px) 94vw, (max-width: 991px) 46vw, 320px',
	)
);
?>
<div class="mm-podcast-cover" aria-hidden="true">
	<?php if ( $cover ) : ?>
		<?php echo $cover; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core thumbnail markup. ?>
	<?php else : ?>
		<svg class="mm-podcast-cover__art" viewBox="0 0 120 120" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" focusable="false">
			<path d="M16 70V55a44 44 0 0 1 88 0v15"/>
			<rect x="11" y="62" width="19" height="37" rx="9.5"/>
			<rect x="90" y="62" width="19" height="37" rx="9.5"/>
			<path stroke="var(--mm-leaf)" d="M42 64v10m9-22v34m9-46v58m9-40v22m9-28v34"/>
		</svg>
	<?php endif; ?>
</div>
