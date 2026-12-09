<?php
/** Native course editor regression; CLI and isolated localhost only. */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_file( rtrim( $argv[1], '/' ) . '/wp-load.php' ) ) { exit( "Provide a local WordPress root.\n" ); }
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST'] = '127.0.0.1:8088';
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
require rtrim( $argv[1], '/' ) . '/wp-load.php';
if ( ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) || ! function_exists( 'mm_academy_quote' ) ) { exit( "Only an isolated local site is allowed.\n" ); }
if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) { require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php'; }
// Exercise this plugin's native editor hook without submitting the unrelated
// core product/thumbnail panels in this synthetic request.
remove_action( 'woocommerce_process_product_meta', array( 'WC_Meta_Box_Product_Data', 'save' ), 10 );
remove_action( 'woocommerce_process_product_meta', array( 'WC_Meta_Box_Product_Images', 'save' ), 20 );
$checks = 0; $user_id = 0; $product_id = 0; $orders = array(); $failed = false;
function mm_editor_check( $condition, string $label ): void { global $checks; ++$checks; if ( ! $condition ) { throw new RuntimeException( $label ); } }
try {
	add_filter( 'pre_wp_mail', '__return_true' );
	$user_id = wp_insert_user( array( 'user_login'=>'mm-editor-' . wp_generate_password( 10, false ), 'user_pass'=>wp_generate_password( 32 ), 'user_email'=>'mm-editor-' . wp_generate_password( 10, false ) . '@example.invalid', 'role'=>'administrator' ) );
	if ( is_wp_error( $user_id ) ) { throw new RuntimeException( 'Editor fixture could not be created.' ); }
	wp_set_current_user( $user_id );
	$product = new WC_Product_Simple(); $product->set_name( 'MM-TEST-Editor' ); $product->set_status( 'draft' );
	$product_id = $product->save();
	$initial = array(
		array_merge( mm_academy_admin_default_row(), array( 'id'=>'stable_one', 'title'=>'بخش یک', 'price_irr'=>'1000', 'price_usd'=>'4.75', 'spot_indices'=>'0' ) ),
		array_merge( mm_academy_admin_default_row(), array( 'id'=>'stable_two', 'title'=>'بخش دو', 'price_irr'=>'2500', 'price_usd'=>'7.25', 'spot_indices'=>'1-3' ) ),
	);
	update_post_meta( $product_id, '_mm_academy_enabled', 'yes' );
	update_post_meta( $product_id, '_mm_academy_full_irr', '3000' );
	update_post_meta( $product_id, '_mm_academy_full_usd', '10.50' );
	update_post_meta( $product_id, '_mm_academy_sections', $initial );
	$_POST = array( 'mm_academy_product_nonce'=>wp_create_nonce( 'mm_academy_product' ), '_mm_academy_enabled'=>'yes', '_mm_academy_full_irr'=>'1', 'mm_sections'=>array( $initial[0] ) );
	$_POST['mm_sections'][0]['title'] = 'متن ناقص';
	do_action( 'woocommerce_process_product_meta', $product_id );
	mm_editor_check( mm_academy_sections( $product_id ) === $initial, 'Truncated form cannot archive or change stored sections' );
	mm_editor_check( get_post_meta( $product_id, '_mm_academy_full_irr', true ) === '3000', 'Truncated form cannot change independent full price' );
	mm_editor_check( count( WC_Admin_Meta_Boxes::$meta_box_errors ) === 1, 'Truncated form produces an actionable admin error' );
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST = array( 'mm_academy_product_nonce'=>wp_create_nonce( 'mm_academy_product' ), 'mm_sections_complete'=>'1', '_mm_academy_enabled'=>'yes', '_mm_academy_full_irr'=>'۳۰۰۰', '_mm_academy_full_usd'=>'10.50', '_mm_spot_course_id'=>'aaaaaaaaaaaaaaaaaaaaaaaa', 'mm_sections'=>$initial, '_mm_academy_delivery_mode'=>'single', 'mm_license_policy_complete'=>'1', 'mm_license_policy'=>array( 'included'=>2, 'platforms'=>array_fill_keys( array_keys( mm_academy_platforms() ), 2 ), 'price_irr'=>'', 'price_usd'=>'' ) );
	$_POST['mm_sections'][0]['title'] = 'بخش یک اصلاح‌شده';
	do_action( 'woocommerce_process_product_meta', $product_id );
	$saved = mm_academy_sections( $product_id );
	mm_editor_check( $saved[0]['id']==='stable_one' && $saved[0]['title']==='بخش یک اصلاح‌شده', 'Complete form updates the title and preserves immutable identity' );
	mm_editor_check( $saved[1]['id']==='stable_two' && empty( $saved[1]['archived'] ), 'Complete form keeps subsequent sections available' );
	mm_editor_check( get_post_meta( $product_id, '_mm_academy_full_irr', true )==='3000' && get_post_meta( $product_id, '_mm_academy_full_usd', true )==='10.50', 'Editor normalizes Persian digits and retains independent currencies' );
	mm_editor_check( empty( WC_Admin_Meta_Boxes::$meta_box_errors ), 'Valid form has no editor errors' );
	$_POST['mm_sections'][0]['spot_indices'] = '0-90000';
	do_action( 'woocommerce_process_product_meta', $product_id );
	mm_editor_check( mm_academy_sections( $product_id ) === $saved, 'Undeliverable SpotPlayer ranges cannot partially overwrite the catalogue' );
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST['mm_sections'] = array( $initial[0] );
	do_action( 'woocommerce_process_product_meta', $product_id );
	$saved = mm_academy_sections( $product_id );
	mm_editor_check( count( $saved )===2 && $saved[1]['id']==='stable_two' && $saved[1]['archived'] && !$saved[1]['enabled'], 'Removing a complete row archives it and preserves its identity' );
	$_POST['mm_sections'] = array( array_merge( $initial[0], array( 'id'=>'', 'title'=>'بخش تازه' ) ) );
	do_action( 'woocommerce_process_product_meta', $product_id );
	$new = mm_academy_sections( $product_id );
	mm_editor_check( preg_match( '/^s_[a-f0-9]{32}$/D', $new[0]['id'] ) && $new[0]['id']!=='stable_one', 'New rows receive non-reused stable identities within the DB limit' );
	// Persist an incomplete mode selection through the real native editor hook.
	$_POST['_mm_academy_delivery_mode'] = 'bundle';
	$_POST['mm_sections'] = $new;
	foreach ( $_POST['mm_sections'] as &$row ) { $row['spot_indices'] = $row['single_indices'] ?? $row['spot_indices']; } unset( $row );
	do_action( 'woocommerce_process_product_meta', $product_id );
	mm_editor_check( mm_academy_is_bundle( $product_id ), 'Incomplete bundle mode is saved in real product metadata' );
	mm_editor_check( mm_academy_bundle_setup_pending( $product_id ), 'Incomplete saved bundle is not ready for enrolment' );
	mm_editor_check( empty( WC_Admin_Meta_Boxes::$meta_box_errors ), 'Missing bundle mappings are not editor save errors' );
	$_POST['mm_sections'] = array_values( array_filter( mm_academy_sections( $product_id ), static fn( $row ) => ! empty( $row['enabled'] ) && empty( $row['archived'] ) ) );
	$_POST['mm_sections'][0]['spot_indices'] = $_POST['mm_sections'][0]['single_indices'] ?? '';
	$_POST['mm_sections'][0]['spot_course_id'] = str_repeat( 'a', 24 );
	$_POST['mm_sections'][] = array_merge( mm_academy_admin_default_row(), array( 'title'=>'Independent course', 'spot_course_id'=>str_repeat( 'b', 24 ), 'price_irr'=>'1500', 'price_usd'=>'5.25' ) );
	do_action( 'woocommerce_process_product_meta', $product_id );
	mm_editor_check( mm_academy_is_bundle( $product_id ) && ! mm_academy_bundle_setup_pending( $product_id ), 'Completing two distinct components opens catalogue setup' );
	// Match Woo's real admin refund formatting before wc_create_refund. The
	// manager is browsing IRR; the historical USD order must retain two decimals.
	$order = wc_create_order( array( 'customer_id'=>$user_id ) ); $orders[] = $order->get_id();
	$order->set_currency( 'USD' ); $order->set_total( '30.90' ); $order->save();
	if ( WC()->session ) { WC()->session->set( 'mm_academy_currency', 'IRR' ); }
	$_COOKIE['mm_academy_currency'] = 'IRR';
	add_filter( 'wp_doing_ajax', '__return_true' );
	$_REQUEST['action'] = 'woocommerce_refund_line_items';
	$_POST = array( 'order_id'=>$order->get_id(), 'refund_amount'=>'4.75' );
	mm_editor_check( get_woocommerce_currency()==='USD' && wc_get_price_decimals()===2, 'Admin refund uses the historical order currency, independent of the manager session' );
	$refund_amount = wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['refund_amount'] ) ), wc_get_price_decimals() );
	mm_editor_check( $refund_amount==='4.75', 'Woo admin refund amount preserves USD cents before order processing' );
	$refund = wc_create_refund( array( 'order_id'=>$order->get_id(), 'amount'=>$refund_amount, 'refund_payment'=>false ) );
	mm_editor_check( !is_wp_error( $refund ) && (float)$refund->get_amount()===4.75 && $refund->get_currency()==='USD', 'Real Woo refund persists its exact dollar amount and currency' );
	if ( !is_wp_error( $refund ) ) { $orders[]=$refund->get_id(); }
	$order->set_currency( 'IRR' ); $order->save();
	mm_editor_check( wc_get_price_decimals()===0, 'Admin Rial orders retain integer precision' );
	remove_filter( 'wp_doing_ajax', '__return_true' ); unset( $_REQUEST['action'] );
	echo 'PASS: ' . $checks . " real course editor assertions\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" ); $failed = true;
} finally {
	$_POST = array();
	foreach ( array_reverse( $orders ) as $order_id ) { $order=wc_get_order( $order_id ); if ( $order ) { $order->delete( true ); } }
	if ( $product_id ) { $product = wc_get_product( $product_id ); if ( $product ) { $product->delete( true ); } }
	if ( $user_id && ! is_wp_error( $user_id ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $user_id ); }
}
exit( $failed ? 1 : 0 );
