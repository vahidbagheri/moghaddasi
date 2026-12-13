<?php
/** Academy presentation for the shared WooCommerce product card. */
defined( 'ABSPATH' ) || exit;

$card_product = $args['product'] ?? ( $GLOBALS['product'] ?? null );
if ( ! $card_product instanceof WC_Product || ! $card_product->is_visible() ) {
	return;
}

$card_id = $card_product->get_id();
$card_tag = empty( $args['standalone'] ) ? 'li' : 'article';
$card_class = voiceweb_wc_product_is_inquiry( $card_product ) ? 'vw-product-card--inquiry' : 'vw-product-card--icon';
$category_name = '';
$category_terms = get_the_terms( $card_id, 'product_cat' );
if ( is_array( $category_terms ) ) {
	$current_category = is_tax( 'product_cat' ) ? get_queried_object_id() : 0;
	$generic_names = array_map( 'strtolower', array(
		'Uncategorized',
		__( 'Uncategorized' ),
		__( 'Uncategorized', 'woocommerce' ),
		'بدون دسته‌بندی',
		'بدون دسته بندی',
	) );
	foreach ( $category_terms as $category ) {
		if ( 'uncategorized' === $category->slug || in_array( strtolower( trim( $category->name ) ), $generic_names, true ) ) {
			continue;
		}
		if ( '' === $category_name || $category->term_id === $current_category ) {
			$category_name = $category->name;
		}
		if ( $category->term_id === $current_category ) {
			break;
		}
	}
}

$is_academy_course = function_exists( 'mm_academy_is_course' ) && mm_academy_is_course( $card_id );
$course_has_cover = $is_academy_course && $card_product->get_image_id();
$cover_size = static fn() => 'medium_large';
if ( $course_has_cover ) {
	$card_class .= ' mm-catalog-card--course-cover';
}

$card_image_filter = null;
if ( $is_academy_course && 'publish' === $card_product->get_status() && ! $card_product->get_image_id() ) {
	$cover_url = mm_voiceweb_course_editorial_cover( $card_product->get_slug() );
	if ( $cover_url ) {
		$card_image_filter = static function ( $image, $product ) use ( $card_id, $cover_url ) {
			if ( $product->get_id() !== $card_id || ! is_string( $image ) ) {
				return $image;
			}
			$tag = new WP_HTML_Tag_Processor( $image );
			if ( ! $tag->next_tag( array( 'tag_name' => 'IMG', 'class_name' => 'woocommerce-placeholder' ) ) ) {
				return $image;
			}
			$tag->add_class( 'mm-catalog-card__editorial-image' );
			$tag->set_attribute( 'src', $cover_url );
			$tag->set_attribute( 'width', '720' );
			$tag->set_attribute( 'height', '510' );
			$tag->set_attribute( 'alt', '' );
			$tag->set_attribute( 'loading', 'lazy' );
			$tag->set_attribute( 'decoding', 'async' );
			$tag->remove_attribute( 'srcset' );
			$tag->remove_attribute( 'sizes' );
			return $tag->get_updated_html();
		};
	}
}

$card_action_filter = static function ( $html, $product ) use ( $card_id, $is_academy_course ) {
	if ( $product->get_id() !== $card_id || ! is_string( $html ) ) {
		return $html;
	}

	$tag = new WP_HTML_Tag_Processor( $html );
	if ( ! $tag->next_tag( 'A' ) || ! $tag->has_class( 'vw-product-card__buy' ) ) {
		return $html;
	}

	// Course checkout needs an explicit section selection from the course page.
	if ( $is_academy_course && $tag->has_class( 'ajax_add_to_cart' ) && $tag->has_class( 'add_to_cart_button' )
		&& $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock() ) {
		$label = voiceweb_wc_display_text( 'Choose sections', 'انتخاب سرفصل‌ها' );
		$description = voiceweb_wc_display_text( 'Choose sections for %s', 'انتخاب سرفصل‌های %s' );
		return sprintf(
			'<a class="button vw-product-card__buy vw-product-card__buy--options mm-catalog-card__enroll" href="%s" aria-label="%s">%s<span class="mm-catalog-card__action-label">%s</span></a>',
			esc_url( $product->get_permalink() . '#course-sections' ),
			esc_attr( sprintf( $description, $product->get_name() ) ),
			voiceweb_wc_icon( 'arrow' ),
			esc_html( $label )
		);
	}

	while ( $tag->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
		if ( $tag->is_tag_closer() && 'A' === $tag->get_tag() ) {
			break;
		}
		if ( 'SPAN' === $tag->get_tag() && $tag->has_class( 'screen-reader-text' ) ) {
			$tag->remove_class( 'screen-reader-text' );
			$tag->add_class( 'mm-catalog-card__action-label' );
			return $tag->get_updated_html();
		}
	}
	return $html;
};

$previous_product = $GLOBALS['product'] ?? null;
$previous_post = $GLOBALS['post'] ?? null;
$GLOBALS['post'] = get_post( $card_id );
setup_postdata( $GLOBALS['post'] );
$GLOBALS['product'] = $card_product;
?>
<<?php echo esc_html( $card_tag ); ?> <?php wc_product_class( 'vw-product-card mm-catalog-card ' . $card_class, $card_product ); ?> data-vw-product-id="<?php echo esc_attr( $card_id ); ?>">
	<?php do_action( 'woocommerce_before_shop_loop_item' ); ?>
	<div class="vw-product-card__media">
		<?php
		if ( $course_has_cover ) {
			// Keep the original composition for the card's landscape frame.
			add_filter( 'single_product_archive_thumbnail_size', $cover_size, 20 );
		}
		if ( $card_image_filter ) {
			add_filter( 'woocommerce_product_get_image', $card_image_filter, 20, 2 );
		}
		do_action( 'woocommerce_before_shop_loop_item_title' );
		if ( $card_image_filter ) {
			remove_filter( 'woocommerce_product_get_image', $card_image_filter, 20 );
		}
		if ( $course_has_cover ) {
			remove_filter( 'single_product_archive_thumbnail_size', $cover_size, 20 );
		}
		?>
	</div>
	<div class="vw-product-card__body">
		<?php if ( '' !== $category_name ) : ?>
			<p class="mm-catalog-card__category"><?php echo esc_html( $category_name ); ?></p>
		<?php endif; ?>
		<?php do_action( 'woocommerce_shop_loop_item_title' ); ?>
		<?php do_action( 'woocommerce_after_shop_loop_item_title' ); ?>
	</div>
	<?php
	add_filter( 'woocommerce_loop_add_to_cart_link', $card_action_filter, 45, 2 );
	do_action( 'woocommerce_after_shop_loop_item' );
	remove_filter( 'woocommerce_loop_add_to_cart_link', $card_action_filter, 45 );
	?>
	<?php voiceweb_wc_custom_order_link( true ); ?>
	<?php voiceweb_wc_product_card_wishlist( $card_product ); ?>
	<p class="vw-wishlist-feedback screen-reader-text" role="status" aria-live="polite" hidden></p>
</<?php echo esc_html( $card_tag ); ?>>
<?php
$GLOBALS['post'] = $previous_post;
if ( $previous_post instanceof WP_Post ) {
	setup_postdata( $previous_post );
}
$GLOBALS['product'] = $previous_product;
