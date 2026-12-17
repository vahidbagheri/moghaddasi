<?php
/** CLI-only. Exercises WooCommerce notices with in-memory orders and simulated API replies. */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit( 1 ); }

define( 'WP_ADMIN', true );
define( 'WP_USE_THEMES', false );
define( 'DISABLE_WP_CRON', true );
define( 'VOICEWEB_CACHE_DISABLED', true );
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'moghaddasi-main.local';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/?wc-ajax=checkout';

require dirname( __DIR__, 2 ) . '/voiceweb-auth/tests/isolate.php';
$gateway_options = array( 'enabled' => 'yes', 'paypingToken' => 'test-only-token' );
foreach ( array(
	'query' => static fn( $sql ) => preg_match( '/^\s*(SELECT|SHOW|DESCRIBE)\b/i', $sql ) ? $sql : '',
	'enable_loading_object_cache_dropin' => '__return_false',
	'pre_option_woocommerce_logs_logging_enabled' => static fn() => 'no',
	'pre_option_active_plugins' => static fn() => array( 'woocommerce/woocommerce.php', 'woo-payping-gateway/index.php' ),
	'pre_option_woocommerce_WC_payping_settings' => static function () use ( &$gateway_options ) { return $gateway_options; },
) as $hook => $callback ) {
	$GLOBALS['wp_filter'][ $hook ][10][] = array( 'function' => $callback, 'accepted_args' => 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once WC_ABSPATH . 'includes/wc-notice-functions.php';

function assert_payping_start( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}

function payping_start_reply( int $status, array $body = array(), array $headers = array() ): array {
	return array( 'response' => array( 'code' => $status ), 'body' => wp_json_encode( $body ), 'headers' => $headers );
}

assert_payping_start( in_array( DB_HOST, array( 'localhost', '127.0.0.1' ), true ) && 'moghaddasi-main.local' === wp_parse_url( home_url(), PHP_URL_HOST ), 'The local academy installation is required.' );

$order = new class extends WC_Order {
	public function save() { return $this->get_id(); }
};
$order->set_id( 900999 );
$order->set_order_key( 'wc_order_test_only_key' );
$order->set_currency( 'IRR' );
$order->set_total( '10000' );
$order->set_payment_method( 'WC_payping' );
WC()->order_factory = new class extends WC_Order_Factory {
	public static $order;
	public static function get_order( $id = false ) {
		return (int) $id === self::$order->get_id() ? self::$order : false;
	}
};
WC()->order_factory::$order = $order;
WC()->session = new WC_Session_Handler();

$response = null;
$requests = 0;
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$response, &$requests ) {
	if ( 'https://api.payping.ir/v3/pay' !== $url ) { return $pre; }
	++$requests;
	assert_payping_start( 'Bearer test-only-token' === $args['headers']['Authorization'], 'Uses the configured token in the request.' );
	assert_payping_start( 1000 === json_decode( $args['body'], true )['Amount'], 'The order still converts Rial to Toman.' );
	return $response;
}, 10, 3 );

$gateway = WC()->payment_gateways()->payment_gateways()['WC_payping'];
$response = payping_start_reply( 401, array( 'detail' => 'Bearer test-only-token / wc_order_test_only_key', 'metaData' => array( 'code' => 123 ), 'paypingTraceId' => 'TRACE_TEST' ), array( 'x-paypingrequest-id' => 'REQ_TEST' ) );
assert_payping_start( array( 'result' => 'failure' ) === $gateway->process_payment( $order->get_id() ), 'A rejected request does not produce a redirect.' );
$notice = wc_print_notices( true );
assert_payping_start( str_contains( $notice, 'woocommerce-error' ) && str_contains( $notice, '401' ) && str_contains( $notice, 'احراز هویت فروشگاه' ), 'Classic checkout renders the specific WooCommerce error.' );
foreach ( array( 'test-only-token', 'wc_order_test_only_key', 'REQ_TEST', 'TRACE_TEST' ) as $private_text ) {
	assert_payping_start( ! str_contains( $notice, $private_text ), 'Public checkout excludes technical identifiers and credentials.' );
}
$logged_error = $order->get_meta( Payping_Order_Panel::LAST_ERROR_META );
assert_payping_start( 'TRACE_TEST' === $logged_error['trace_id'] && str_contains( $logged_error['message'], 'REQ_TEST' ) && ! str_contains( $logged_error['message'], 'test-only-token' ), 'The order keeps safe support details.' );

$operator = new WP_User( (object) array( 'ID' => 900999, 'user_login' => 'test-payping-operator' ) );
$operator->allcaps = array( 'manage_woocommerce' => true );
$GLOBALS['current_user'] = $operator;
$gateway->process_payment( $order->get_id() );
$notice = wc_print_notices( true );
assert_payping_start( str_contains( $notice, 'REQ_TEST' ) && str_contains( $notice, 'TRACE_TEST' ) && str_contains( $notice, 'IP خروجی' ) && ! str_contains( $notice, 'test-only-token' ), 'Shop managers see the diagnostic and next step without raw response data.' );

$GLOBALS['current_user'] = new WP_User();
$context = new Automattic\WooCommerce\StoreApi\Payments\PaymentContext();
$context->set_order( $order );
$context->set_payment_method( 'WC_payping' );
$payment_result = new Automattic\WooCommerce\StoreApi\Payments\PaymentResult();
try {
	( new Automattic\WooCommerce\StoreApi\Legacy() )->process_legacy_payment( $context, $payment_result );
	throw new RuntimeException( 'Block checkout did not surface the payment error.' );
} catch ( Automattic\WooCommerce\StoreApi\Exceptions\RouteException $error ) {
	assert_payping_start( str_contains( $error->getMessage(), '401' ) && ! str_contains( $error->getMessage(), 'TRACE_TEST' ), 'Block checkout exposes the same public diagnosis.' );
}

$gateway_options['failed_massage'] = 'پیام سفارشی فروشگاه';
$response = payping_start_reply( 422, array( 'errors' => array( 'ReturnUrl' => array( 'wc_order_test_only_key' ) ) ) );
$redirect = static function ( $location ) { throw new UnexpectedValueException( $location ); };
add_filter( 'wp_redirect', $redirect );
try {
	( new WC_payping() )->payment_receipt_page( $order->get_id() );
	throw new RuntimeException( 'The order payment page did not redirect.' );
} catch ( UnexpectedValueException $error ) {
	assert_payping_start( $order->get_checkout_payment_url() === $error->getMessage(), 'The legacy receipt returns to the order payment form.' );
}
remove_filter( 'wp_redirect', $redirect );
$notice = wc_print_notices( true );
assert_payping_start( str_contains( $notice, 'پیام سفارشی فروشگاه' ) && str_contains( $notice, 'نشانی بازگشت' ) && ! str_contains( $notice, 'wc_order_test_only_key' ), 'Custom notice without a placeholder still includes the safe reason.' );

$gateway_options['failed_massage'] = 'پیگیری خطا {fault}';
$response = new WP_Error( 'http_request_failed', 'cURL error 28: test-only-token' );
( new WC_payping() )->process_payment( $order->get_id() );
$notice = wc_print_notices( true );
assert_payping_start( str_contains( $notice, 'به‌موقع نرسید' ) && ! str_contains( $notice, '{fault}' ) && ! str_contains( $notice, 'test-only-token' ), 'The fault placeholder shows the timeout without exposing transport text.' );

$gateway_options['paypingToken'] = '';
$before = $requests;
( new WC_payping() )->process_payment( $order->get_id() );
assert_payping_start( $before === $requests && str_contains( wc_print_notices( true ), 'توکن پی‌پینگ' ), 'A missing token is diagnosed before sending the request.' );

foreach ( array(
	array( payping_start_reply( 403 ), 'اجازهٔ ساخت لینک پرداخت نداد' ),
	array( payping_start_reply( 429 ), 'درخواست پرداخت بیشتری نمی‌پذیرد' ),
	array( payping_start_reply( 503 ), 'سرویس پی‌پینگ هنگام ساخت لینک پرداخت خطا داد' ),
	array( payping_start_reply( 200, array( 'paymentCode' => ' ' ) ), 'کد لازم برای باز کردن درگاه را برنگرداند' ),
	array( new WP_Error( 'http_request_failed', 'cURL error 60: certificate check failed' ), 'ارتباط امن فروشگاه' ),
) as [ $response, $expected_notice ] ) {
	assert_payping_start( array( 'result' => 'failure' ) === $gateway->process_payment( $order->get_id() ) && str_contains( wc_print_notices( true ), $expected_notice ), 'Each response has its own diagnosis without a redirect.' );
}

$response = payping_start_reply( 200, array( 'paymentCode' => 'test_payment_code' ) );
$result = $gateway->process_payment( $order->get_id() );
assert_payping_start( 'success' === $result['result'] && 'https://api.payping.ir/v3/pay/start/test_payment_code' === $result['redirect'], 'A valid response still redirects to PayPing.' );
assert_payping_start( ! $order->is_paid() && '' === $order->get_meta( Payping_Order_Panel::LAST_ERROR_META ), 'Creating a payment leaves the order unpaid and clears the previous error.' );

echo "PASS: PayPing payment start, classic and block notices, existing order, and redirect\n";
