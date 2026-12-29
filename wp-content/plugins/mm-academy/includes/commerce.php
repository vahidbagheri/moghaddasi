<?php
/** WooCommerce bridge: one product/line per course, immutable order snapshots. */
defined( 'ABSPATH' ) || exit;

function mm_academy_currency(): string {
	static $resolved = null;
	if ( function_exists( 'WC' ) && WC()->session ) {
		$value = WC()->session->get( 'mm_academy_currency' );
		if ( mm_academy_valid_currency( $value ) ) { $resolved = $value; return $value; }
	}
	// WooCommerce replaces the guest session when creating an account during
	// checkout. Keep its selected currency through that transition (and rounding).
	if ( mm_academy_valid_currency( $resolved ) ) { return $resolved; }
	$value = isset( $_COOKIE['mm_academy_currency'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['mm_academy_currency'] ) ) : '';
	if ( mm_academy_valid_currency( $value ) ) { $resolved = $value; return $value; }
	return 'IRR';
}

add_action( 'shutdown', static function () {
	if ( mm_academy_store_request() && WC()->session ) { WC()->session->set( 'mm_academy_currency', mm_academy_currency() ); }
}, 5 );

function mm_academy_store_request(): bool {
	if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) { return false; }
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		return false !== strpos( $uri, '/wc/store/' ) || false !== strpos( rawurldecode( $uri ), 'rest_route=/wc/store/' );
	}
	$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	return ! is_admin() || wp_doing_ajax() || in_array( $action, array( 'mm_academy_add', 'mm_academy_currency' ), true );
}

function mm_academy_cart_has_course(): bool {
	if ( ! WC()->cart || ! did_action( 'wp_loaded' ) ) { return false; }
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( mm_academy_is_course( (int) $item['product_id'] ) ) { return true; }
	}
	return false;
}

function mm_academy_order_has_course( $order ): bool {
	if ( ! $order instanceof WC_Order ) { return false; }
	if ( $order->get_meta( '_mm_replacement_request', true ) ) { return true; }
	if ( is_array( $order->get_meta( '_mm_activation_upgrade', true ) ) && $order->get_meta( '_mm_activation_upgrade', true ) ) { return true; }
	foreach ( $order->get_items() as $item ) {
		if ( is_array( $item->get_meta( '_mm_purchase', true ) ) && $item->get_meta( '_mm_purchase', true ) ) { return true; }
	}
	return false;
}

/** COD enters processing before money is collected. Old delivered COD orders remain valid. */
function mm_academy_order_payment_confirmed( $order ): bool {
	if ( ! $order || ! $order->is_paid() ) { return false; }
	return $order->get_payment_method() !== 'cod' || (float) $order->get_total() === 0.0 || $order->has_status( 'completed' );
}

/** Order constructors ask for the store currency; avoid recursive resolution. */
function mm_academy_context_order( int $order_id ) {
	static $loading = false;
	if ( $loading || $order_id < 1 ) { return null; }
	$loading = true;
	try { $order = wc_get_order( $order_id ); return $order instanceof WC_Order ? $order : null; }
	finally { $loading = false; }
}

/** Old orders keep their own currency, including payment links and refunds. */
function mm_academy_payment_order() {
	if ( ( is_admin() || wp_doing_ajax() ) && current_user_can( 'edit_shop_orders' ) ) {
		$order_id = 0;
		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			// Woo formats refund_amount before loading the order. Obtain its own
			// precision here instead of inheriting the manager's storefront cookie.
			if ( in_array( $action, array( 'woocommerce_refund_line_items', 'woocommerce_save_order_items', 'woocommerce_calc_line_taxes', 'woocommerce_load_order_items' ), true ) ) {
				$order_id = absint( $_POST['order_id'] ?? 0 );
			}
		} elseif ( 'edit' === ( $_GET['action'] ?? '' ) ) {
			if ( 'wc-orders' === ( $_GET['page'] ?? '' ) ) { $order_id = absint( $_GET['id'] ?? 0 ); }
			elseif ( isset( $_GET['post'] ) ) { $order_id = absint( $_GET['post'] ); }
		}
		if ( $order_id ) { $order = mm_academy_context_order( $order_id ); if ( $order ) { return $order; } }
	}
	if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
		$order = mm_academy_context_order( absint( get_query_var( 'order-pay' ) ) );
		if ( $order && isset( $_GET['key'] ) && hash_equals( $order->get_order_key(), sanitize_text_field( wp_unslash( $_GET['key'] ) ) ) ) { return $order; }
	}
	return null;
}

add_filter( 'woocommerce_currency', static function ( $currency ) {
	$order = mm_academy_payment_order();
	if ( $order ) { return $order->get_currency(); }
	if ( ! mm_academy_store_request() ) { return $currency; }
	// Other product types may remain for historical orders, but are not converted.
	if ( WC()->cart && did_action( 'wp_loaded' ) ) {
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! mm_academy_is_course( (int) $item['product_id'] ) ) { return $currency; }
		}
	}
	return mm_academy_currency();
}, 40 );

add_filter( 'wc_get_price_decimals', static function ( $decimals ) {
	$order = mm_academy_payment_order();
	if ( ! $order && ! mm_academy_store_request() ) { return $decimals; }
	$currency = $order ? $order->get_currency() : mm_academy_currency();
	return 'IRR' === $currency ? 0 : ( 'USD' === $currency ? 2 : $decimals );
}, 40 );

add_filter( 'wc_price_args', static function ( $args ) {
	$currency = $args['currency'] ?: get_woocommerce_currency();
	if ( mm_academy_valid_currency( $currency ) ) { $args['decimals'] = 'USD' === $currency ? 2 : 0; }
	return $args;
}, 40 );

/** Public Woo widgets/Store API must not relabel a legacy Rial price as dollars. */
function mm_academy_catalog_price( int $product_id, string $currency ): string {
	if ( mm_academy_bundle_setup_pending( $product_id ) ) { return ''; }
	$full = mm_academy_minor_units( get_post_meta( $product_id, '_mm_academy_full_' . strtolower( $currency ), true ), $currency );
	if ( null !== $full ) { return mm_academy_decimal( $full, $currency ); }
	$prices = array();
	foreach ( mm_academy_available_sections( $product_id ) as $row ) {
		$value = mm_academy_minor_units( $row[ 'price_' . strtolower( $currency ) ] ?? '', $currency );
		if ( null !== $value ) { $prices[] = $value; }
	}
	return $prices ? mm_academy_decimal( min( $prices ), $currency ) : '';
}
foreach ( array( 'price', 'regular_price' ) as $property ) {
	add_filter( 'woocommerce_product_get_' . $property, static function ( $price, $product ) {
		if ( ! mm_academy_store_request() || ! mm_academy_is_course( $product->get_id() ) || $product->get_meta( '_mm_runtime_quote_price', true, 'edit' ) ) { return $price; }
		return mm_academy_catalog_price( $product->get_id(), mm_academy_currency() );
	}, 40, 2 );
}
add_filter( 'woocommerce_product_get_sale_price', static function ( $price, $product ) {
	return mm_academy_store_request() && mm_academy_is_course( $product->get_id() ) ? '' : $price;
}, 40, 2 );
add_filter( 'woocommerce_get_price_html', static function ( $html, $product ) {
	if ( ! mm_academy_store_request() || ! mm_academy_is_course( $product->get_id() ) || $product->get_meta( '_mm_runtime_quote_price', true, 'edit' ) ) { return $html; }
	$currency = mm_academy_currency(); $price = mm_academy_catalog_price( $product->get_id(), $currency );
	if ( '' === $price ) { return '<span class="mm-enrollment-soon">ثبت‌نام به‌زودی</span>'; }
	$full = mm_academy_minor_units( get_post_meta( $product->get_id(), '_mm_academy_full_' . strtolower( $currency ), true ), $currency );
	return ( null === $full ? '<span class="mm-price-from">از </span>' : '' ) . mm_academy_money( $price, $currency );
}, 40, 2 );

add_filter( 'woocommerce_is_purchasable', static function ( $valid, $product ) {
	if ( ! mm_academy_is_course( $product->get_id() ) ) { return $valid; }
	if ( 'publish' !== $product->get_status() || ! $product->is_type( 'simple' ) || mm_academy_bundle_setup_pending( $product->get_id() ) ) { return false; }
	$currency = mm_academy_currency();
	if ( null !== mm_academy_minor_units( get_post_meta( $product->get_id(), '_mm_academy_full_' . strtolower( $currency ), true ), $currency ) ) { return true; }
	foreach ( mm_academy_available_sections( $product->get_id() ) as $row ) {
		if ( null !== mm_academy_minor_units( $row[ 'price_' . strtolower( $currency ) ] ?? '', $currency ) ) { return true; }
	}
	return false;
}, 40, 2 );

add_filter( 'woocommerce_is_sold_individually', static fn( $value, $product ) => mm_academy_is_course( $product->get_id() ) ? true : $value, 40, 2 );
add_filter( 'woocommerce_is_virtual', static fn( $value, $product ) => mm_academy_is_course( $product->get_id() ) ? true : $value, 40, 2 );

function mm_academy_bundle_cart_changed( array $old, array $new ): bool {
	$was = ( $old['delivery_mode'] ?? '' ) === 'bundle';
	$is = ( $new['delivery_mode'] ?? '' ) === 'bundle';
	if ( $was !== $is ) { return true; }
	if ( ! $is ) { return false; }
	if ( (int) ( $old['version'] ?? 0 ) !== (int) ( $new['version'] ?? 0 ) ) { return true; }
	$old_sections = $old['sections'] ?? array(); $new_sections = $new['sections'] ?? array();
	if ( is_wp_error( mm_academy_bundle_snapshot_limits( $old_sections, (int) ( $old['version'] ?? 0 ) === 3 ? 1 : 2 ) ) || is_wp_error( mm_academy_bundle_snapshot_limits( $new_sections, (int) ( $new['version'] ?? 0 ) === 3 ? 1 : 2 ) ) ) { return true; }
	$map = static fn( $sections ) => array_map( static fn( $s ) => array( $s['id'], $s['spot_course_id'], $s['spot_indices'] ), $sections );
	return $map( $old_sections ) !== $map( $new_sections );
}

function mm_academy_purchase_ready( array $quote, ?int $customer_id = null ) {
	if ( ( $quote['delivery_mode'] ?? '' ) === 'bundle' ) {
		$version = (int) ( $quote['version'] ?? 0 );
		if ( ! in_array( $version, array( 2, 3 ), true ) || ! in_array( $quote['mode'] ?? '', $version === 2 ? array( 'full' ) : array( 'full', 'selected' ), true ) ) { return new WP_Error( 'mm_bundle_mapping', 'نوع خرید مجموعه معتبر نیست.' ); }
		$limits = mm_academy_bundle_snapshot_limits( $quote['sections'] ?? array(), $version === 3 ? 1 : 2 );
		if ( is_wp_error( $limits ) ) { return $limits; }
	} else {
	if ( ! preg_match( '/^[a-f0-9]{24}$/iD', $quote['spot_course_id'] ?? '' ) ) {
		return new WP_Error( 'mm_course_not_ready', 'ثبت‌نام این آموزش هنوز باز نشده است.' );
	}
	foreach ( $quote['sections'] as $section ) {
		if ( '' === (string) ( $section['spot_indices'] ?? '' ) || ! mm_academy_valid_indices( $section['spot_indices'] ) ) {
			return new WP_Error( 'mm_content_not_ready', 'ثبت‌نام یکی از سرفصل‌های انتخابی هنوز باز نشده است.' );
		}
	}
	if ( function_exists( 'mm_academy_access_indices' ) && is_wp_error( mm_academy_access_indices( array_column( $quote['sections'], 'spot_indices' ) ) ) ) {
		return new WP_Error( 'mm_mapping_limit', 'محدوده محتوای این انتخاب نیازمند بازبینی است؛ با پشتیبانی تماس بگیرید.' );
	}
	}
	$result = apply_filters( 'mm_academy_purchase_ready', true, $quote, $customer_id );
	return is_wp_error( $result ) ? $result : ( $result ? true : new WP_Error( 'mm_course_not_ready', 'ثبت‌نام این آموزش فعلاً در دسترس نیست.' ) );
}

function mm_academy_boot_cart(): void {
	if ( ! WC()->cart || ! WC()->session ) { wc_load_cart(); }
}

function mm_academy_request_selection( array $input ): array {
	$ids = $input['mm_sections'] ?? array();
	if ( is_string( $ids ) ) { $ids = explode( ',', $ids ); }
	return array(
		'id' => absint( $input['product_id'] ?? $input['add-to-cart'] ?? 0 ),
		'mode' => sanitize_key( $input['mm_mode'] ?? 'selected' ),
		'ids' => array_slice( array_map( 'sanitize_key', is_array( $ids ) ? $ids : array() ), 0, 201 ),
	);
}

function mm_academy_quote_from_selection( array $selection ) {
	return mm_academy_quote( (int) $selection['id'], (array) $selection['ids'], (string) $selection['mode'], mm_academy_currency(), get_current_user_id() );
}

function mm_academy_cart_conflict( int $product_id ): ?string {
	if ( ! WC()->cart ) { return null; }
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( ! mm_academy_is_course( (int) $item['product_id'] ) ) { return 'آموزش‌ها را در یک سفارش جدا از محصولات دیگر خریداری کنید.'; }
		if ( (int) $item['product_id'] === $product_id ) { return 'این آموزش در سبد خرید است؛ برای تغییر سرفصل‌ها ابتدا آن را از سبد حذف کنید.'; }
	}
	return null;
}

function mm_academy_ajax_quote(): void {
	check_ajax_referer( 'mm_academy_shop', 'nonce' );
	mm_academy_boot_cart();
	$selection = mm_academy_request_selection( wp_unslash( $_POST ) );
	$quote = mm_academy_quote_from_selection( $selection );
	if ( is_wp_error( $quote ) ) { wp_send_json_error( array( 'message' => $quote->get_error_message() ), 400 ); }
	$ready = mm_academy_purchase_ready( $quote );
	wp_send_json_success( array(
		'total' => $quote['total'], 'currency' => $quote['currency'], 'total_html' => mm_academy_money( $quote['total'], $quote['currency'] ),
		'count' => count( $quote['sections'] ), 'fingerprint' => mm_academy_quote_fingerprint( $quote ),
		'can_purchase' => ! is_wp_error( $ready ), 'message' => is_wp_error( $ready ) ? $ready->get_error_message() : '',
	) );
}
add_action( 'wp_ajax_mm_academy_quote', 'mm_academy_ajax_quote' );
add_action( 'wp_ajax_nopriv_mm_academy_quote', 'mm_academy_ajax_quote' );

function mm_academy_add_course(): void {
	check_admin_referer( 'mm_academy_shop', 'nonce' );
	mm_academy_boot_cart();
	$input = wp_unslash( $_POST );
	$selection = mm_academy_request_selection( $input );
	$quote = mm_academy_quote_from_selection( $selection );
	$error = is_wp_error( $quote ) ? $quote : mm_academy_purchase_ready( $quote );
	if ( ! is_wp_error( $error ) && ! empty( $input['catalog_version'] ) && ! hash_equals( $quote['catalog_version'], sanitize_text_field( $input['catalog_version'] ) ) ) {
		$error = new WP_Error( 'mm_price_changed', 'اطلاعات دوره تغییر کرده است؛ قیمت و انتخاب خود را دوباره بررسی کنید.' );
	}
	if ( ! is_wp_error( $error ) && ! empty( $input['quote_fingerprint'] ) && ! hash_equals( mm_academy_quote_fingerprint( $quote ), sanitize_text_field( $input['quote_fingerprint'] ) ) ) {
		$error = new WP_Error( 'mm_price_changed', 'قیمت یا دسترسی شما تغییر کرده است؛ انتخاب خود را دوباره بررسی کنید.' );
	}
	$conflict = mm_academy_cart_conflict( $selection['id'] );
	if ( ! is_wp_error( $error ) && $conflict ) { $error = new WP_Error( 'mm_cart_conflict', $conflict ); }
	if ( is_wp_error( $error ) ) {
		wc_add_notice( $error->get_error_message(), 'error' );
		wp_safe_redirect( get_permalink( $selection['id'] ) ?: wc_get_page_permalink( 'shop' ) ); exit;
	}
	try {
		$key = WC()->cart->add_to_cart( $selection['id'], 1, 0, array(), array( '_mm_purchase' => $quote ) );
		if ( ! $key ) { throw new Exception( 'افزودن آموزش انجام نشد؛ دوباره تلاش کنید.' ); }
		WC()->cart->calculate_totals();
		wc_add_notice( 'آموزش با سرفصل‌های انتخاب‌شده به سبد خرید اضافه شد.', 'success' );
		wp_safe_redirect( wc_get_cart_url() ); exit;
	} catch ( Exception $exception ) {
		wc_add_notice( $exception->getMessage(), 'error' );
		wp_safe_redirect( get_permalink( $selection['id'] ) ); exit;
	}
}
add_action( 'admin_post_mm_academy_add', 'mm_academy_add_course' );
add_action( 'admin_post_nopriv_mm_academy_add', 'mm_academy_add_course' );

function mm_academy_set_currency(): void {
	check_admin_referer( 'mm_academy_currency', 'nonce' );
	mm_academy_boot_cart();
	$currency = sanitize_text_field( wp_unslash( $_POST['currency'] ?? '' ) );
	$redirect = wp_validate_redirect( wp_unslash( $_POST['redirect_to'] ?? '' ), home_url( '/' ) );
	if ( ! mm_academy_valid_currency( $currency ) ) { wc_add_notice( 'واحد پرداخت معتبر نیست.', 'error' ); wp_safe_redirect( $redirect ); exit; }
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( ! mm_academy_is_course( (int) $item['product_id'] ) ) {
			wc_add_notice( 'تغییر ارز برای سبدی که محصول غیرآموزشی دارد فعال نیست.', 'error' ); wp_safe_redirect( $redirect ); exit;
		}
		$old = $item['_mm_purchase'] ?? array();
		$quote = mm_academy_quote( (int) $item['product_id'], array_column( $old['sections'] ?? array(), 'id' ), $old['mode'] ?? 'selected', $currency, get_current_user_id() );
		if ( is_wp_error( $quote ) ) { wc_add_notice( $quote->get_error_message() . ' ارز سبد تغییر نکرد.', 'error' ); wp_safe_redirect( $redirect ); exit; }
	}
	WC()->session->set( 'mm_academy_currency', $currency );
	wc_setcookie( 'mm_academy_currency', $currency, time() + MONTH_IN_SECONDS, is_ssl(), true );
	$_COOKIE['mm_academy_currency'] = $currency;
	WC()->cart->calculate_totals();
	wc_add_notice( 'واحد پرداخت تغییر کرد و قیمت سبد دوباره محاسبه شد.', 'notice' );
	wp_safe_redirect( $redirect ); exit;
}
add_action( 'admin_post_mm_academy_currency', 'mm_academy_set_currency' );
add_action( 'admin_post_nopriv_mm_academy_currency', 'mm_academy_set_currency' );

/** Validate Store API payload before it reaches the cart; clients supply IDs only. */
add_filter( 'woocommerce_store_api_add_to_cart_data', static function ( $data, $request ) {
	if ( ! mm_academy_is_course( (int) $data['id'] ) ) { return $data; }
	$extension = $request->get_param( 'mm_academy' );
	if ( ! is_array( $extension ) ) { $extension = ( $request->get_param( 'extensions' ) ?? array() )['mm-academy'] ?? array(); }
	$quote = mm_academy_quote( (int) $data['id'], is_array( $extension['sections'] ?? null ) ? $extension['sections'] : array(), sanitize_key( $extension['mode'] ?? 'selected' ), mm_academy_currency(), get_current_user_id() );
	$error = is_wp_error( $quote ) ? $quote : mm_academy_purchase_ready( $quote );
	if ( ! is_wp_error( $error ) && ( $conflict = mm_academy_cart_conflict( (int) $data['id'] ) ) ) { $error = new WP_Error( 'mm_cart_conflict', $conflict ); }
	if ( is_wp_error( $error ) ) { throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( $error->get_error_code(), $error->get_error_message(), 400 ); }
	$data['quantity'] = 1;
	$data['cart_item_data']['_mm_purchase'] = $quote;
	return $data;
}, 40, 2 );

add_filter( 'woocommerce_add_to_cart_validation', static function ( $valid, $product_id, $quantity, $variation_id = 0, $variations = array(), $data = array() ) {
	$is_course = mm_academy_is_course( (int) $product_id );
	if ( ! $is_course ) {
		if ( mm_academy_cart_has_course() || 'USD' === mm_academy_currency() ) { wc_add_notice( 'محصول غیرآموزشی را در سبد جدا و با واحد پایه فروشگاه خریداری کنید.', 'error' ); return false; }
		return $valid;
	}
	if ( ! is_array( $data['_mm_purchase'] ?? null ) ) { wc_add_notice( 'سرفصل‌های موردنظر را از صفحه آموزش انتخاب کنید.', 'error' ); return false; }
	if ( (float) $quantity !== 1.0 || ( $conflict = mm_academy_cart_conflict( (int) $product_id ) ) ) {
		wc_add_notice( $conflict ?? 'هر آموزش فقط یک بار در سبد قرار می‌گیرد.', 'error' ); return false;
	}
	return $valid;
}, 40, 6 );

/** Protect direct/programmatic add-to-cart too; never accept a supplied price. */
add_filter( 'woocommerce_add_cart_item_data', static function ( $data, $product_id, $variation_id, $quantity ) {
	if ( ! mm_academy_is_course( (int) $product_id ) ) { return $data; }
	if ( $conflict = mm_academy_cart_conflict( (int) $product_id ) ) { throw new Exception( $conflict ); }
	$provided = $data['_mm_purchase'] ?? null;
	if ( ! is_array( $provided ) || (float) $quantity !== 1.0 ) { throw new Exception( 'سرفصل‌های آموزش را از صفحه دوره انتخاب کنید.' ); }
	$quote = mm_academy_quote( (int) $product_id, array_column( $provided['sections'] ?? array(), 'id' ), $provided['mode'] ?? '', mm_academy_currency(), get_current_user_id() );
	$error = is_wp_error( $quote ) ? $quote : mm_academy_purchase_ready( $quote );
	if ( is_wp_error( $error ) ) { throw new Exception( $error->get_error_message() ); }
	$data['_mm_purchase'] = $quote;
	return $data;
}, 40, 4 );

add_action( 'woocommerce_before_calculate_totals', static function ( $cart ) {
	if ( is_admin() && ! mm_academy_store_request() ) { return; }
	foreach ( $cart->get_cart() as $key => $item ) {
		if ( ! mm_academy_is_course( (int) $item['product_id'] ) ) { continue; }
		$old = $item['_mm_purchase'] ?? array();
		$quote = mm_academy_quote( (int) $item['product_id'], array_column( $old['sections'] ?? array(), 'id' ), $old['mode'] ?? 'selected', mm_academy_currency(), get_current_user_id() );
		if ( is_wp_error( $quote ) ) { $cart->cart_contents[ $key ]['_mm_error'] = $quote->get_error_message(); continue; }
		if ( mm_academy_bundle_cart_changed( $old, $quote ) ) { $cart->cart_contents[ $key ]['_mm_error'] = 'ترکیب مجموعه تغییر کرده است؛ آن را از سبد حذف کنید و دوباره انتخاب کنید.'; continue; }
		$ready = mm_academy_purchase_ready( $quote );
		if ( is_wp_error( $ready ) ) { $cart->cart_contents[ $key ]['_mm_error'] = $ready->get_error_message(); continue; }
		unset( $cart->cart_contents[ $key ]['_mm_error'] );
		$cart->cart_contents[ $key ]['_mm_purchase'] = $quote;
		$cart->cart_contents[ $key ]['quantity'] = 1;
		$cart->cart_contents[ $key ]['data'] = clone $item['data'];
		$cart->cart_contents[ $key ]['data']->update_meta_data( '_mm_runtime_quote_price', 'yes' );
		$cart->cart_contents[ $key ]['data']->set_regular_price( $quote['total'] );
		$cart->cart_contents[ $key ]['data']->set_sale_price( '' );
		$cart->cart_contents[ $key ]['data']->set_price( $quote['total'] );
		$cart->cart_contents[ $key ]['data']->set_virtual( true );
	}
}, 100 );

function mm_academy_cart_errors(): array {
	$errors = array(); $seen = array(); $has_other = false;
	if ( ! WC()->cart ) { return $errors; }
	foreach ( WC()->cart->get_cart() as $item ) {
		$id = (int) $item['product_id'];
		if ( ! mm_academy_is_course( $id ) ) { $has_other = true; continue; }
		if ( isset( $seen[ $id ] ) ) { $errors[] = 'برای هر دوره فقط یک انتخاب در سبد نگه دارید.'; }
		$seen[ $id ] = true;
		$old = $item['_mm_purchase'] ?? array();
		$quote = mm_academy_quote( $id, array_column( $old['sections'] ?? array(), 'id' ), $old['mode'] ?? 'selected', mm_academy_currency(), get_current_user_id() );
		if ( is_wp_error( $quote ) ) { $errors[] = $quote->get_error_message(); continue; }
		if ( mm_academy_bundle_cart_changed( $old, $quote ) ) { $errors[] = 'ترکیب مجموعه تغییر کرده است؛ آن را از سبد حذف کنید و دوباره انتخاب کنید.'; }
		$ready = mm_academy_purchase_ready( $quote );
		if ( is_wp_error( $ready ) ) { $errors[] = $ready->get_error_message(); }
		if ( ! empty( $item['_mm_error'] ) ) { $errors[] = $item['_mm_error']; }
		if ( (float) $item['quantity'] !== 1.0 || $quote['currency'] !== ( $old['currency'] ?? '' ) || $quote['total'] !== ( $old['total'] ?? '' ) || array_column( $quote['sections'], 'id' ) !== array_column( $old['sections'] ?? array(), 'id' ) ) {
			$errors[] = 'سبد تغییر کرده است؛ آن را تازه کنید و مبلغ نهایی را بررسی کنید.';
		}
	}
	if ( $seen && $has_other ) { $errors[] = 'آموزش‌ها و محصولات دیگر باید در سفارش‌های جدا باشند.'; }
	return array_values( array_unique( $errors ) );
}

add_action( 'woocommerce_check_cart_items', static function () {
	foreach ( mm_academy_cart_errors() as $error ) { if ( ! wc_has_notice( $error, 'error' ) ) { wc_add_notice( $error, 'error' ); } }
} );
add_action( 'woocommerce_store_api_cart_errors', static function ( $errors ) {
	foreach ( mm_academy_cart_errors() as $index => $message ) { $errors->add( 'mm_cart_' . $index, $message ); }
} );

add_filter( 'woocommerce_get_item_data', static function ( $data, $item ) {
	if ( ! empty( $item['_mm_purchase']['sections'] ) ) {
		$data[] = array( 'key' => ( $item['_mm_purchase']['delivery_mode'] ?? '' ) === 'bundle' ? 'دوره‌های مجموعه' : 'سرفصل‌های انتخابی', 'value' => implode( '، ', array_column( $item['_mm_purchase']['sections'], 'title' ) ) );
		$data[] = array( 'key' => 'نوع ثبت‌نام', 'value' => ( $item['_mm_purchase']['delivery_mode'] ?? '' ) === 'bundle' ? ( 'full' === $item['_mm_purchase']['mode'] ? 'مجموعه کامل / تکمیل مجموعه' : 'دوره‌های انتخابی' ) : ( 'full' === $item['_mm_purchase']['mode'] ? 'دوره کامل / تکمیل دوره' : 'سرفصل‌های انتخابی' ) );
	}
	return $data;
}, 30, 2 );

add_action( 'woocommerce_checkout_create_order_line_item', static function ( $item, $key, $values, $order ) {
	if ( empty( $values['_mm_purchase'] ) ) { return; }
	$quote = $values['_mm_purchase'];
	// Blocks builds line items before setting the draft order currency. Validate
	// the live cart here; final persisted order currency is checked before payment.
	if ( $quote['currency'] !== get_woocommerce_currency() ) { throw new Exception( 'واحد پرداخت سفارش با سبد خرید هماهنگ نیست؛ سبد را تازه کنید.' ); }
	// Payment and fulfillment can both arrive after a product was edited or deleted.
	$quote['device_policy'] = mm_academy_device_policy( (int) $quote['course_id'] );
	$item->add_meta_data( '_mm_purchase', $quote, true );
	$item->add_meta_data( ( $quote['delivery_mode'] ?? '' ) === 'bundle' ? 'دوره‌های مجموعه' : 'سرفصل‌های انتخابی', implode( '، ', array_column( $quote['sections'], 'title' ) ), true );
	$item->add_meta_data( 'نوع ثبت‌نام', ( $quote['delivery_mode'] ?? '' ) === 'bundle' ? ( 'full' === $quote['mode'] ? 'مجموعه کامل / تکمیل مجموعه' : 'دوره‌های انتخابی' ) : ( 'full' === $quote['mode'] ? 'دوره کامل / تکمیل دوره' : 'سرفصل‌های انتخابی' ), true );
}, 40, 4 );

add_filter( 'woocommerce_checkout_registration_required', static fn( $required ) => mm_academy_cart_has_course() ? true : $required, 40 );
add_filter( 'woocommerce_checkout_registration_enabled', static fn( $enabled ) => mm_academy_cart_has_course() ? true : $enabled, 40 );

function mm_academy_validate_course_order( $order, $errors ): void {
	if ( ! mm_academy_order_has_course( $order ) ) { return; }
	if ( ! $order->get_customer_id() ) { $errors->add( 'mm_account_required', 'برای نگهداری دسترسی دوره‌ها، وارد حساب خود شوید یا هنگام خرید حساب بسازید.' ); }
	foreach ( $order->get_items() as $item ) {
		$snapshot = $item->get_meta( '_mm_purchase', true );
		if ( ! is_array( $snapshot ) || empty( $snapshot['sections'] ) ) { continue; }
		if ( ( $snapshot['currency'] ?? '' ) !== $order->get_currency() || $item->get_quantity() !== 1 ) { $errors->add( 'mm_order_invalid', 'اطلاعات انتخاب دوره معتبر نیست.' ); }
		$ready = mm_academy_purchase_ready( $snapshot, (int) $order->get_customer_id() );
		if ( is_wp_error( $ready ) ) { $errors->add( $ready->get_error_code(), $ready->get_error_message() ); }
		$owned = function_exists( 'mm_academy_owned_sections' ) ? mm_academy_owned_sections( (int) $order->get_customer_id(), (int) $snapshot['course_id'] ) : array();
		if ( ( ( $snapshot['delivery_mode'] ?? '' ) === 'bundle' && (int) ( $snapshot['version'] ?? 0 ) === 2 && $owned ) || array_intersect( array_column( $snapshot['sections'], 'id' ), $owned ) ) { $errors->add( 'mm_already_owned', 'یکی از سرفصل‌های این سفارش قبلاً برای حساب شما فعال شده است. سبد را بازبینی کنید.' ); }
	}
}
add_action( 'woocommerce_checkout_validate_order_before_payment', 'mm_academy_validate_course_order', 40, 2 );
// The separate Woo order-pay form can be opened long after a previous checkout.
// Woo's form handler checks error notices before invoking the gateway.
add_action( 'woocommerce_before_pay_action', static function ( $order ) {
    $errors = new WP_Error(); mm_academy_validate_course_order( $order, $errors );
    foreach ( $errors->get_error_messages() as $message ) { wc_add_notice( $message, 'error' ); }
    if ( $errors->has_errors() ) { wp_safe_redirect( $order->get_view_order_url() ); exit; }
}, 40 );
add_action( 'woocommerce_checkout_order_processed', static function ( $id, $posted, $order ) {
	$errors = new WP_Error(); mm_academy_validate_course_order( $order, $errors );
	if ( $errors->has_errors() ) { throw new Exception( implode( ' ', $errors->get_error_messages() ) ); }
}, 40, 3 );
// This hook runs after the Store API has created the customer's account. The
// earlier update_order_meta hook must not reject a guest before registration.
add_action( 'woocommerce_store_api_checkout_order_processed', static function ( $order ) {
	$errors = new WP_Error(); mm_academy_validate_course_order( $order, $errors );
	if ( $errors->has_errors() ) { throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'mm_checkout_invalid', implode( ' ', $errors->get_error_messages() ), 400 ); }
}, 40 );

add_filter( 'woocommerce_available_payment_gateways', static function ( $gateways ) {
	if ( is_admin() && ! wp_doing_ajax() ) { return $gateways; }
	$order = mm_academy_payment_order();
	if ( ! mm_academy_cart_has_course() && ! ( $order && mm_academy_order_has_course( $order ) ) ) { return $gateways; }
	$currency = $order ? $order->get_currency() : mm_academy_currency();
	$settings = mm_academy_settings();
	$allowed = $settings[ 'gateways_' . strtolower( $currency ) ] ?? array();
	unset( $gateways['cod'] );
	return array_intersect_key( $gateways, array_flip( is_array( $allowed ) ? $allowed : array() ) );
}, 100 );

function mm_academy_notify_paid_order( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( mm_academy_order_payment_confirmed( $order ) && mm_academy_order_has_course( $order ) ) { do_action( 'mm_academy_paid_order', (int) $order_id ); }
}
add_action( 'woocommerce_payment_complete', 'mm_academy_notify_paid_order', 40 );
add_action( 'woocommerce_order_status_processing', 'mm_academy_notify_paid_order', 40 );
add_action( 'woocommerce_order_status_completed', 'mm_academy_notify_paid_order', 40 );

// Fixed coupons must have an explicitly configured amount for the current currency.
add_filter( 'woocommerce_coupon_is_valid', static function ( $valid, $coupon ) {
	if ( ! mm_academy_cart_has_course() ) { return $valid; }
	$currency = mm_academy_currency();
	$subtotal = mm_academy_minor_units( number_format( (float) WC()->cart->get_subtotal(), 'USD' === $currency ? 2 : 0, '.', '' ), $currency ) ?? 0;
	foreach ( array( 'min'=>'minimum_amount', 'max'=>'maximum_amount' ) as $short => $property ) {
		$raw = $coupon->get_meta( '_mm_coupon_' . $short . '_' . strtolower( $currency ) );
		$threshold = mm_academy_minor_units( $raw, $currency );
		$getter = 'get_' . $property;
		if ( null === $threshold && (float) $coupon->$getter( 'edit' ) > 0 ) { throw new Exception( 'محدوده مبلغ این کد تخفیف برای واحد پرداخت انتخاب‌شده تنظیم نشده است.' ); }
		if ( null !== $threshold && ( ( 'min' === $short && $subtotal < $threshold ) || ( 'max' === $short && $threshold > 0 && $subtotal > $threshold ) ) ) {
			throw new Exception( 'مبلغ سبد با محدوده مجاز این کد تخفیف در واحد پرداخت انتخاب‌شده سازگار نیست.' );
		}
	}
	if ( 'percent' === $coupon->get_discount_type() ) { return $valid; }
	if ( null === mm_academy_minor_units( $coupon->get_meta( '_mm_coupon_' . strtolower( mm_academy_currency() ) ), mm_academy_currency() ) ) {
		throw new Exception( 'این کد تخفیف برای واحد پرداخت انتخاب‌شده فعال نیست.' );
	}
	return $valid;
}, 40, 2 );
foreach ( array( 'minimum_amount', 'maximum_amount' ) as $property ) {
	add_filter( 'woocommerce_coupon_get_' . $property, static function ( $amount ) { return mm_academy_store_request() && mm_academy_cart_has_course() ? 0 : $amount; }, 40 );
}
add_filter( 'woocommerce_coupon_get_amount', static function ( $amount, $coupon ) {
	if ( ! mm_academy_store_request() || ! mm_academy_cart_has_course() || 'percent' === $coupon->get_discount_type() ) { return $amount; }
	$value = mm_academy_minor_units( $coupon->get_meta( '_mm_coupon_' . strtolower( mm_academy_currency() ) ), mm_academy_currency() );
	return null === $value ? 0 : mm_academy_decimal( $value, mm_academy_currency() );
}, 40, 2 );

// Prevent page caches from sharing account-dependent course pricing and currency state.
add_action( 'template_redirect', static function () {
	if ( isset( $_COOKIE['mm_academy_currency'] ) || ( is_singular( 'product' ) && mm_academy_is_course( get_queried_object_id() ) ) ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
		nocache_headers();
	}
}, 1 );
