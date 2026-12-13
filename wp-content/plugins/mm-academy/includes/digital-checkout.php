<?php
/** Reversible checkout-only address policy; never delete address fields or stored records. */
defined( 'ABSPATH' ) || exit;

function mm_academy_digital_checkout(): bool {
    if ( ! function_exists( 'WC' ) || ! WC()->cart || ! did_action( 'wp_loaded' ) || WC()->cart->is_empty() ) { return false; }
    foreach ( WC()->cart->get_cart() as $item ) {
        if ( ! mm_academy_is_course( (int) $item['product_id'] ) || ! $item['data']->is_virtual() ) { return false; }
    }
    return (bool) apply_filters( 'mm_academy_disable_checkout_addresses', true );
}
function mm_academy_location_fields(): array {
    return array( 'company', 'country', 'state', 'city', 'address_1', 'address_2', 'postcode' );
}
function mm_academy_hide_address_fields( array $fields ): array {
    foreach ( array_diff( mm_academy_location_fields(), array( 'country' ) ) as $key ) {
        $fields[$key] = array_merge( $fields[$key] ?? array(), array( 'required' => false, 'hidden' => true ) );
    }
    return $fields;
}
// Locale is also consumed by Blocks/Store API. Do not change account/profile locale.
function mm_academy_digital_address_context(): bool {
    if ( ! mm_academy_digital_checkout() ) { return false; }
    if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) { return mm_academy_store_request(); }
    if ( wp_doing_ajax() || ( defined( 'WC_DOING_AJAX' ) && WC_DOING_AJAX ) ) { return in_array( $_GET['wc-ajax'] ?? '', array( 'checkout', 'update_order_review' ), true ); }
    return function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) && ! is_order_received_page();
}
/** Disable only the optional Persian WooCommerce hook that unsets virtual checkout fields. */
function mm_academy_preserve_checkout_fields(): void {
    if ( ! mm_academy_digital_address_context() ) { return; }
    if ( function_exists( 'PW' ) && isset( PW()->tools->checkout ) ) {
        remove_filter( 'woocommerce_checkout_fields', array( PW()->tools->checkout, 'remove_extra_field_physical' ) );
    }
    WC()->countries->locale = array();
}
// WooCommerce caches country locales per request; rebuild once checkout context is known.
add_action( 'wp', 'mm_academy_preserve_checkout_fields', 5 );
add_action( 'woocommerce_checkout_init', 'mm_academy_preserve_checkout_fields', 1 );
add_filter( 'woocommerce_default_address_fields', static function ( $fields ) {
    return mm_academy_digital_address_context() ? mm_academy_hide_address_fields( $fields ) : $fields;
}, 999 );
add_filter( 'woocommerce_get_country_locale', static function ( $locale ) {
    if ( mm_academy_digital_address_context() ) { foreach ( $locale as &$fields ) { $fields = mm_academy_hide_address_fields( $fields ); } unset( $fields ); }
    return $locale;
}, 999 );
foreach ( array( 'woocommerce_get_country_locale_default', 'woocommerce_get_country_locale_base' ) as $hook ) {
    add_filter( $hook, static function ( $fields ) { return mm_academy_digital_address_context() ? mm_academy_hide_address_fields( $fields ) : $fields; }, 999 );
}
add_filter( 'woocommerce_checkout_fields', static function ( $fields ) {
    if ( ! mm_academy_digital_address_context() ) { return $fields; }
    foreach ( array( 'billing', 'shipping' ) as $type ) {
        foreach ( mm_academy_location_fields() as $name ) {
            $key = $type . '_' . $name;
            if ( ! isset( $fields[$type][$key] ) ) { continue; }
            // WooCommerce uses a remaining placeholder as an accessibility label.
            $fields[$type][$key] = array_merge( $fields[$type][$key], array(
                'required'                   => false,
                'hidden'                     => true,
                'type'                       => 'hidden',
                'validate'                   => array(),
                'label'                      => '',
                'placeholder'                => '',
                'description'                => '',
                'mm_academy_hidden_location' => true,
            ) );
        }
    }
    return $fields;
}, 999 );
// WooCommerce still renders a form-row wrapper for hidden inputs.
add_filter( 'woocommerce_form_field_hidden', static function ( $html, $key, $args ) {
    if ( empty( $args['mm_academy_hidden_location'] ) ) { return $html; }

    $field = new WP_HTML_Tag_Processor( $html );
    if ( $field->next_tag( 'p' ) ) {
        $field->set_attribute( 'hidden', true );
    }
    return $field->get_updated_html();
}, 10, 3 );
/** Use saved native WC values rather than trusting hidden inputs; keep country for gateway/tax. */
function mm_academy_existing_location( string $type ): array {
    $customer = get_current_user_id() ? new WC_Customer( get_current_user_id() ) : null;
    $data = array();
    foreach ( mm_academy_location_fields() as $name ) {
        $method = 'get_' . $type . '_' . $name;
        $data[$name] = $customer ? (string) $customer->$method( 'edit' ) : '';
    }
    if ( $data['country'] === '' ) { $data['country'] = WC()->countries->get_base_country(); }
    return $data;
}
add_filter( 'woocommerce_checkout_get_value', static function ( $value, $key ) {
    if ( ! mm_academy_digital_address_context() ) { return $value; }
    if ( in_array( $key, array( 'billing_country', 'shipping_country' ), true ) ) { return mm_academy_existing_location( explode( '_', $key, 2 )[0] )['country']; }
    return $value;
}, 999, 2 );
add_filter( 'woocommerce_checkout_posted_data', static function ( $data ) {
    if ( ! mm_academy_digital_address_context() ) { return $data; }
    foreach ( array( 'billing', 'shipping' ) as $type ) {
        foreach ( mm_academy_existing_location( $type ) as $key => $value ) { $data[$type . '_' . $key] = $value; }
    }
    $data['ship_to_different_address'] = false;
    return $data;
}, 999 );
add_filter( 'rest_request_before_callbacks', static function ( $response, $handler, $request ) {
    if ( $response !== null || ! preg_match( '#^/wc/store/v[0-9]+/(checkout|cart/update-customer)$#', $request->get_route() ) || ! in_array( $request->get_method(), array( 'POST','PUT','PATCH' ), true ) || ! mm_academy_digital_address_context() ) { return $response; }
    foreach ( array( 'billing', 'shipping' ) as $type ) {
        $key = $type . '_address';
        $request->set_param( $key, array_merge( (array) $request[$key], mm_academy_existing_location( $type ) ) );
    }
    return $response;
}, 999, 3 );
/** Native Store API callbacks run after the cart/session (including Cart-Token) is loaded. */
function mm_academy_restore_store_location( $object ): void {
    if ( ! mm_academy_digital_address_context() ) { return; }
    foreach ( array( 'billing', 'shipping' ) as $type ) {
        foreach ( mm_academy_existing_location( $type ) as $key => $value ) {
            $method = 'set_' . $type . '_' . $key;
            $object->$method( $value );
        }
    }
    WC()->countries->locale = array();
}
add_action( 'woocommerce_store_api_cart_update_customer_from_request', 'mm_academy_restore_store_location', 999 );
add_action( 'woocommerce_store_api_checkout_update_customer_from_request', 'mm_academy_restore_store_location', 999 );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'mm_academy_restore_store_location', 999 );
add_filter( 'voiceweb/woocommerce/checkout-address-enabled', static function ( $enabled, $order = null ) {
    if ( $order instanceof WC_Order ) { return mm_academy_order_has_course( $order ) && ! $order->needs_shipping() && apply_filters( 'mm_academy_disable_checkout_addresses', true ) ? false : $enabled; }
    return mm_academy_digital_address_context() ? false : $enabled;
}, 20, 2 );
