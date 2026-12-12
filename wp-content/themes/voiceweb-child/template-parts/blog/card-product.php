<?php
/** A WooCommerce product in the mixed-content search grid. */
defined( 'ABSPATH' ) || exit;

$search_product = wc_get_product( $args['post_id'] ?? get_the_ID() );
get_template_part( 'template-parts/woocommerce/product-card', null, array(
	'product'    => $search_product,
	'standalone' => true,
) );
