<?php
/** Shared count and complete running time. */

defined( 'ABSPATH' ) || exit;
?>
<div class="mm-podcast-stats">
	<span>
		<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 10v4m4-8v12m5-15v18m5-14v10m4-7v4"/></svg>
		<?php echo esc_html( sprintf( cn_translate( '%s قسمت' ), number_format_i18n( $args['count'] ) ) ); ?>
	</span>
	<?php if ( $args['duration'] ) : ?>
		<span>
			<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
			<span class="screen-reader-text"><?php echo esc_html( cn_translate( 'مدت کل' ) ); ?></span>
			<bdi dir="ltr"><?php echo esc_html( mm_voiceweb_podcast_clock( $args['duration'] ) ); ?></bdi>
		</span>
	<?php endif; ?>
</div>
