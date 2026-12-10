<?php
/** Local WordPress/Woo database, fake API and payment. php -d mysqli.default_port=PORT FILE WP_ROOT hpos|legacy */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_file( $argv[1] . '/wp-load.php' ) || ! in_array( $argv[2] ?? '', array( 'hpos', 'legacy' ), true ) ) {
	exit( "Provide a local WordPress root and hpos or legacy.\n" );
}
define( 'WP_USE_THEMES', false );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
$_SERVER['HTTP_HOST'] = 'moghaddasi-wordpress.local';
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$GLOBALS['wp_filter']['pre_option_woocommerce_custom_orders_table_enabled'][10][] = array(
	'function' => static fn() => $argv[2] === 'hpos' ? 'yes' : 'no', 'accepted_args' => 3,
);
$GLOBALS['wp_filter']['pre_wp_mail'][10][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_option_woocommerce_logs_logging_enabled'][10][] = array( 'function' => static fn() => 'no', 'accepted_args' => 1 );
require $argv[1] . '/wp-load.php';
if ( ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1', 'moghaddasi-wordpress.local' ), true )
	|| ! mm_academy_operations_ready() || ! class_exists( 'WooCommerce' ) ) {
	exit( "Only a local initialized WooCommerce instance is supported.\n" );
}

$checks = 0;
function mm_replace_check( $result, string $label ): void {
	global $checks;
	if ( ! $result || is_wp_error( $result ) ) {
		throw new RuntimeException( $label . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) );
	}
	++$checks;
}

function mm_replace_fixture_user( string $role ): int {
	$login = 'mm-device-fixture-' . strtolower( wp_generate_password( 12, false ) );
	$user = wp_insert_user( array( 'user_login' => $login, 'user_email' => $login . '@example.invalid', 'user_pass' => wp_generate_password( 32 ), 'role' => $role ) );
	mm_replace_check( $user, 'Create isolated user' );
	return (int) $user;
}

function mm_replace_fixture_order( int $user_id, int $product_id, string $spot, string $section = 'alpha', string $indices = '0-2' ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $user_id, 'created_via' => 'mm-replacement-fixture' ) );
	mm_replace_check( $order, 'Create isolated order' );
	$item = new WC_Order_Item_Product();
	$item->set_product( wc_get_product( $product_id ) );
	$item->set_quantity( 1 );
	$item->set_total( '10' );
	$item->set_subtotal( '10' );
	$item->add_meta_data( '_mm_purchase', array(
		'version' => 1, 'course_id' => $product_id, 'spot_course_id' => $spot, 'mode' => 'selected', 'currency' => 'USD',
		'sections' => array( array( 'id' => $section, 'title' => 'Fixture chapter', 'spot_indices' => $indices ) ),
	), true );
	$order->add_item( $item );
	$order->set_currency( 'USD' );
	$order->set_total( '10' );
	$order->save();
	return $order;
}

function mm_replace_fixture_license( int $user_id, int $course_id ): array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d", $user_id, $course_id ), ARRAY_A ) ?: array();
}

$requests = array();
$queued = array();
$response = 'ok';
$during_request = null;
$settings = array(
	'spot_api_key' => 'fixture-only', 'spot_test' => true,
	'replace_enabled' => true, 'replace_payment' => true, 'replace_free' => 1, 'replace_max' => 2,
	'replace_days' => 0, 'replace_price_usd' => '7.25', 'replace_price_irr' => '150000',
	'gateways_usd' => array( 'bacs' ), 'gateways_irr' => array( 'bacs' ),
);
add_filter( 'pre_option_mm_academy_settings', static function () use ( &$settings ) { return $settings; } );
add_filter( 'pre_as_enqueue_async_action', static function ( $pre, $hook ) use ( &$queued ) { $queued[] = $hook; return 12345; }, 10, 2 );
add_filter( 'pre_as_schedule_single_action', static function ( $pre, $time, $hook ) use ( &$queued ) { $queued[] = array( $hook, $time ); return 12346; }, 10, 3 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$response, &$requests, &$during_request ) {
	if ( ! str_starts_with( $url, 'https://panel.spotplayer.ir/license/edit/' ) ) {
		return new WP_Error( 'blocked', 'External requests are blocked in this test.' );
	}
	$body = json_decode( $args['body'], true );
	$requests[] = array( 'url' => $url, 'body' => $body );
	if ( $during_request ) { $during_request(); }
	if ( 'timeout' === $response ) { return new WP_Error( 'timeout', 'Mock transport timeout' ); }
	if ( 'credit' === $response ) {
		return array( 'response' => array( 'code' => 400 ), 'body' => wp_json_encode( array( 'ex' => array( 'msg' => 'insufficient credit fixture-sensitive-data' ) ) ) );
	}
	$created = empty( $body['course'] ) ? array() : array( '_id' => substr( hash( 'sha256', $body['payload'] ), 0, 24 ), 'key' => str_repeat( 'f', 64 ) );
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $created ) );
}, 10, 3 );
$_COOKIE['mm_academy_currency'] = 'USD';

global $wpdb;
if ( false === $wpdb->query( 'START TRANSACTION' ) ) { exit( "Could not isolate the database test.\n" ); }
$exit = 0;
try {
	mm_replace_check( ( 'hpos' === $argv[2] ) === \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'Actual Woo storage mode' );
	mm_replace_check( isset( wc_get_account_menu_items()['manage-devices'] ), 'Device management account endpoint in menu' );
	$manager = mm_replace_fixture_user( 'shop_manager' );
	$user = mm_replace_fixture_user( 'customer' );
	$other = mm_replace_fixture_user( 'customer' );
	wp_set_current_user( $manager );
	$product = new WC_Product_Simple();
	$product->set_name( 'MM replacement isolated fixture' );
	$product->set_regular_price( '10' );
	$product->set_virtual( true );
	$product->update_meta_data( '_mm_academy_enabled', 'yes' );
	$course = $product->save();
	$spot = str_repeat( 'a', 24 );
	$order = mm_replace_fixture_order( $user, $course, $spot );
	mm_academy_reconcile_order( $order->get_id() );
	mm_academy_sync_license( $user, $course );
	mm_replace_check( ! $requests, 'Unpaid order never calls API' );
	$cod = mm_replace_fixture_order( $other, $course, $spot, 'unpaid-cod' );
	$cod->set_payment_method( 'cod' );
	$cod->set_status( 'processing' );
	$cod->save();
	mm_academy_reconcile_order( $cod->get_id() );
	mm_academy_sync_license( $other, $course );
	mm_replace_check( ! $requests && ! mm_academy_owned_sections( $other, $course ), 'Cash-on-delivery processing is unpaid for enrollment' );

	$order->payment_complete( 'fixture-transaction' );
	$license_id = (int) mm_replace_fixture_license( $user, $course )['id'];
	$response = 'timeout';
	$during_request = static function () use ( $user, $course, $license_id ) {
		mm_academy_sync_license( $user, $course );
		$result = mm_academy_access_admin_operation( $license_id, 'retry-create', array( 'confirmed_absent' => '1' ) );
		mm_replace_check( is_wp_error( $result ) && 'busy' === $result->get_error_code(), 'Parallel administrator loses to worker lease' );
	};
	mm_academy_sync_license( $user, $course );
	$during_request = null;
	mm_academy_reconcile_order( $order->get_id() );
	mm_academy_sync_license( $user, $course );
	mm_replace_check( count( $requests ) === 1 && 'needs_review' === mm_replace_fixture_license( $user, $course )['state'], 'Unknown create outcome persists and replay sends no second request' );
	mm_replace_check( wc_get_order( $order->get_id() )->is_paid(), 'API timeout leaves paid order intact' );
	$response = 'credit';
	mm_replace_check( mm_academy_access_admin_operation( $license_id, 'retry-create', array( 'confirmed_absent' => '1' ) ), 'Manual confirmed-absent retry' );
	mm_academy_sync_license( $user, $course );
	mm_replace_check( str_contains( mm_replace_fixture_license( $user, $course )['last_error'], 'کمبود اعتبار' ), 'Missing credit diagnostic' );
	mm_replace_check( ! str_contains( mm_replace_fixture_license( $user, $course )['last_error'], 'fixture-sensitive-data' ), 'API body excluded from logs' );
	$response = 'ok';
	mm_replace_check( mm_academy_access_admin_operation( $license_id, 'retry-create', array( 'confirmed_absent' => '1' ) ), 'Operator may reconcile after fixing credit' );
	mm_academy_sync_license( $user, $course );
	$license = mm_replace_fixture_license( $user, $course );
	mm_replace_check( count( $requests ) === 3 && 'active' === $license['state'] && $requests[2]['body']['device']['p0'] === 2, 'One issued license allows two devices' );

	$key = wp_generate_uuid4();
	mm_replace_check( is_wp_error( mm_academy_replacement_submit( $other, $license_id, 1, 'Cross-account', $key ) ), 'Nonowner denied' );
	$settings['replace_phone'] = true;
	mm_replace_check( is_wp_error( mm_academy_replacement_submit( $user, $license_id, 1, 'New phone', $key ) ), 'Phone requirement enforced' );
	update_user_meta( $user, '_voiceweb_verified_phone', '09120000000' );
	$id = mm_academy_replacement_submit( $user, $license_id, 1, 'New phone', $key );
	mm_replace_check( is_int( $id ), 'Free replacement request' );
	mm_replace_check( $id === mm_academy_replacement_submit( $user, $license_id, 1, 'New phone', $key ), 'Idempotent form replay' );
	mm_replace_check( is_wp_error( mm_academy_replacement_submit( $user, $license_id, 1, 'Another open request', wp_generate_uuid4() ) ), 'Unique open request' );
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'review', array() ), 'Start review' );
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'approve', array() ), 'Approve free replacement' );
	mm_replace_check( is_wp_error( mm_academy_replacement_admin_operation( $id, 'proof', array() ) ) && count( $requests ) === 3, 'Proof before quota change' );
	$proof = array( 'confirmed_revocation' => '1', 'device_ref' => array( 'phone-001' ), 'platform' => array( 'p4' ) );
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'proof', $proof ), 'Confirm one revoked device' );
	$response = 'timeout';
	mm_academy_sync_license( $user, $course );
	mm_replace_check( mm_academy_replacement_row( $id )['state'] === 'applying' && $requests[3]['body']['device']['p0'] === 3, 'Transient edit schedules retry at capacity three' );
	$response = 'ok';
	mm_academy_sync_license( $user, $course );
	mm_replace_check( count( $requests ) === 4 && (int) mm_replace_fixture_license( $user, $course )['retry_after'] > time(), 'Duplicate event cannot bypass retry delay' );
	$wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'retry_after' => time() - 1 ), array( 'id' => $license_id ) );
	mm_academy_sync_license( $user, $course );
	mm_replace_check( $requests[3] === $requests[4] && array_keys( $requests[4]['body'] ) === array( 'device' ), 'Retry sends identical device-only edit to same license' );
	mm_replace_check( mm_academy_replacement_row( $id )['state'] === 'completed', 'Free replacement completed once' );
	$settings['replace_days'] = 90;
	mm_replace_check( is_wp_error( mm_academy_replacement_submit( $user, $license_id, 2, 'Too soon', wp_generate_uuid4() ) ), 'Per-student cooldown enforced' );
	update_user_meta( $user, '_mm_replacement_policy', array( 'days' => 0 ) );
	$id = mm_academy_replacement_submit( $user, $license_id, 2, 'New office and laptop', wp_generate_uuid4() );
	mm_replace_check( is_int( $id ), 'Per-student exception permits another request' );
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'review', array() ), 'Review paid replacement' );
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'approve', array() ), 'Create paid Woo invoice' );
	$request = mm_academy_replacement_row( $id );
	$payment = wc_get_order( $request['payment_order_id'] );
	mm_replace_check( mm_academy_replacement_order_matches( $request, $payment ) && (float) $payment->get_total() === 14.5 && $payment->needs_payment(), 'Woo invoice has exact USD amount and permits payment' );
	mm_academy_replacement_order_paid( $payment->get_id() );
	mm_replace_check( 'awaiting_payment' === mm_academy_replacement_row( $id )['state'], 'Unpaid replacement does not authorize revocation' );
	$payment->payment_complete( 'fixture-payment' );
	mm_academy_replacement_order_paid( $payment->get_id() );
	mm_replace_check( 'awaiting_revocation' === mm_academy_replacement_row( $id )['state'], 'Paid callback and replay' );
	$proof['device_ref'] = array( 'phone-001', 'laptop-002' );
	$proof['platform'] = array( 'p4', 'p1' );
	mm_replace_check( is_wp_error( mm_academy_replacement_admin_operation( $id, 'proof', $proof ) ), 'Previously revoked device cannot be credited again' );
	$proof['device_ref'][0] = 'phone-002';
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'proof', $proof ), 'Confirm two additional devices' );
	$response = 'credit';
	mm_academy_sync_license( $user, $course );
	mm_replace_check( mm_academy_replacement_row( $id )['state'] === 'sync_error' && wc_get_order( $payment->get_id() )->is_paid(), 'Rejected edit leaves payment and proof intact' );
	$response = 'ok';
	mm_replace_check( mm_academy_replacement_admin_operation( $id, 'retry', array() ), 'Retry confirmed replacement' );
	mm_academy_sync_license( $user, $course );
	$after = mm_replace_fixture_license( $user, $course );
	mm_replace_check( $after['remote_id'] === $license['remote_id'] && $after['license_key'] === $license['license_key'], 'Same remote ID and license key preserved' );
	mm_replace_check( end( $requests )['body']['device']['p0'] === 5 && mm_academy_device_quota( $user, $course, $after )['p0'] === 2, 'Cumulative five and active allowance two' );
	$count = count( $requests );
	mm_academy_sync_license( $user, $course );
	mm_replace_check( count( $requests ) === $count && mm_academy_owned_sections( $user, $course ) === array( 'alpha' ), 'Replay does not add capacity or change original access' );
	$second = mm_replace_fixture_order( $user, $course, $spot, 'beta', '3-4' );
	$second->payment_complete( 'fixture-new-chapter' );
	mm_academy_sync_license( $user, $course );
	mm_replace_check( end( $requests )['body']['data']['limit'][$spot] === '0-4' && end( $requests )['body']['device']['p0'] === 5, 'Later course purchase retains replacement capacity' );
	$other_order = mm_replace_fixture_order( $other, $course, $spot );
	$other_order->payment_complete( 'fixture-other' );
	$response = 'timeout';
	mm_academy_sync_license( $other, $course );
	$other_id = (int) mm_replace_fixture_license( $other, $course )['id'];
	$remote = str_repeat( 'e', 24 );
	mm_replace_check( mm_academy_access_admin_operation( $other_id, 'link', array( 'confirmed_owner' => '1', 'remote_id' => $remote, 'remote_key' => str_repeat( 'd', 64 ) ) ), 'Link an existing license after uncertain create' );
	$response = 'ok';
	mm_academy_sync_license( $other, $course );
	mm_replace_check( str_ends_with( end( $requests )['url'], $remote ) && empty( end( $requests )['body']['course'] ), 'Link recovery edits the existing license and never issues it again' );
	update_user_meta( $other, '_voiceweb_verified_phone', '09120000001' );
	update_user_meta( $other, '_mm_replacement_policy', array( 'days' => 0, 'free' => 2 ) );
	$two = mm_academy_replacement_submit( $other, $other_id, 2, 'Replace both devices', wp_generate_uuid4() );
	mm_replace_check( is_int( $two ), 'Two devices for an original quota of two' );
	mm_replace_check( mm_academy_replacement_admin_operation( $two, 'review', array() ) && mm_academy_replacement_admin_operation( $two, 'approve', array() ), 'Approve both under per-user free allowance' );
	$proof['device_ref'] = array( 'other-phone', 'other-laptop' );
	mm_replace_check( mm_academy_replacement_admin_operation( $two, 'proof', $proof ), 'Confirm both old devices' );
	mm_academy_sync_license( $other, $course );
	mm_replace_check( end( $requests )['body']['device']['p0'] === 4 && mm_academy_replacement_row( $two )['state'] === 'completed', 'Two revoked devices yield cumulative four on existing license' );
	$refund_request = mm_academy_replacement_submit( $other, $other_id, 1, 'Refunded before revocation', wp_generate_uuid4() );
	mm_replace_check( is_int( $refund_request ), 'New paid request after using free entitlement' );
	mm_replace_check( mm_academy_replacement_admin_operation( $refund_request, 'review', array() ) && mm_academy_replacement_admin_operation( $refund_request, 'approve', array() ), 'Review request before testing refund' );
	$refund_invoice = wc_get_order( mm_academy_replacement_row( $refund_request )['payment_order_id'] );
	$refund_invoice->payment_complete( 'fixture-refund' );
	$refund = wc_create_refund( array( 'order_id' => $refund_invoice->get_id(), 'amount' => 7.25, 'refund_payment' => false ) );
	mm_replace_check( $refund, 'Local Woo refund without gateway' );
	mm_replace_check( mm_academy_replacement_row( $refund_request )['state'] === 'payment_review' && is_wp_error( mm_academy_replacement_admin_operation( $refund_request, 'proof', $proof ) ), 'Refund before proof blocks device capacity' );
	ob_start();
	mm_academy_spot_guide();
	mm_academy_replacement_admin_page();
	$manager_html = ob_get_clean();
	mm_replace_check( str_contains( $manager_html, 'mm-guide-replacement' ) && str_contains( $manager_html, 'تاریخچهٔ عملیات' ), 'Admin guide and request audit render' );
	wp_set_current_user( $user );
	ob_start();
	mm_academy_replacement_account();
	$student_html = ob_get_clean();
	mm_replace_check( str_contains( $student_html, 'مدیریت دستگاه‌ها' ) && str_contains( $student_html, 'تکمیل‌شده' ), 'Student guide and history render' );
	echo "PASS: $checks checks on {$argv[2]}, real Woo CRUD and SQL, mocked payments/API/mail.\n";
} catch ( Throwable $exception ) {
	fwrite( STDERR, $exception->getMessage() . "\n" . $exception->getTraceAsString() . "\n" );
	$exit = 1;
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_set_current_user( 0 );
}
exit( $exit );
