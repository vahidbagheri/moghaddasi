<?php
/** php -d mysqli.default_port=10137 tests/license-retention-integration.php
 * Local WP/Woo hooks, temporary MySQL tables, simulated SpotPlayer and payments.
 */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit; }
$argv = array( __FILE__, 'page=mm-academy', 'admin', 'integration' );
require __DIR__ . '/desk-fixture.php';
// Keep the temporary product changes out of the theme's activity files.
remove_action( 'wp_after_insert_post', 'cn_log_post_saved' );
remove_action( 'deleted_post', 'cn_log_post_deleted' );
$wpdb->order_itemmeta = $desk_prefix . 'woocommerce_order_itemmeta';
$checks = 0;
function retention_check( $ok, string $test ): void {
	global $checks;
	if ( ! $ok ) { throw new RuntimeException( $test ); }
	++$checks;
}
function retention_view( string $hook, ...$args ): string {
	ob_start();
	do_action( $hook, ...$args );
	return ob_get_clean();
}

$requests = array();
add_filter( 'pre_as_enqueue_async_action', static fn() => 10001 );
add_filter( 'pre_as_schedule_single_action', static fn() => 10002 );
add_filter( 'pre_option_mm_academy_settings', static fn() => array( 'spot_api_key' => 'fixture', 'spot_test' => true ), 20 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$requests ) {
	if ( 'https://panel.spotplayer.ir/license/edit/' !== $url ) { return new WP_Error( 'blocked' ); }
	$requests[] = json_decode( $args['body'], true );
	return array(
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode( count( $requests ) === 1
			? array( '_id' => str_repeat( 'd', 24 ), 'key' => str_repeat( 'k', 64 ) )
			: array( '_id' => str_repeat( '9', 24 ), 'key' => str_repeat( 'z', 64 ) ) ),
	);
}, 10, 3 );

// Checkout precedes a catalog policy change. Payment reaches the site after deletion.
$product_id = 90102;
$product_title = get_the_title( $product_id );
$student = 900119;
$order_id = 90206;
$spot = str_repeat( 'e', 24 );
$meta = array( 'post_id' => $product_id, 'meta_key' => '_mm_license_policy' );
retention_check( $wpdb->insert( $wpdb->postmeta, $meta + array( 'meta_value' => serialize( array( 'included' => 7 ) ) ) ), 'Set original allowance' );
wp_cache_delete( $product_id, 'post_meta' );
$purchase = array(
	'version' => 1, 'course_id' => $product_id, 'course_title' => $product_title,
	'spot_course_id' => $spot, 'mode' => 'selected', 'currency' => get_woocommerce_currency(),
	'sections' => array( array( 'id' => 'original', 'title' => 'فصل خریداری‌شده', 'spot_indices' => '1-4' ) ),
);
$line = new WC_Order_Item_Product();
do_action( 'woocommerce_checkout_create_order_line_item', $line, '', array( '_mm_purchase' => $purchase ), new WC_Order() );
$saved = $line->get_meta( '_mm_purchase', true );
retention_check( 7 === ( $saved['device_policy']['included'] ?? null ), 'Policy frozen on checkout' );
foreach ( array( 1503 => 90203, 2800 => $order_id ) as $item_id => $order ) {
	retention_check( $wpdb->insert( $desk_prefix . 'woocommerce_order_items', array(
		'order_item_id' => $item_id, 'order_id' => $order, 'order_item_type' => 'line_item', 'order_item_name' => $product_title,
	) ), 'Add historical line' );
}
foreach ( array( '_mm_purchase' => serialize( $saved ), '_product_id' => $product_id, '_qty' => 1 ) as $key => $value ) {
	retention_check( $wpdb->insert( $wpdb->order_itemmeta, array( 'order_item_id' => 2800, 'meta_key' => $key, 'meta_value' => $value ) ), 'Add order item metadata' );
}
$wpdb->update( $wpdb->postmeta, array( 'meta_value' => serialize( array( 'included' => 5 ) ) ), $meta );
wp_cache_delete( $product_id, 'post_meta' );
retention_check( $wpdb->update( $desk_prefix . 'mm_licenses', array( 'policy_snapshot' => wp_json_encode( array( 'included' => 3, 'platforms' => array( 'p1' => 3 ) ) ) ), array( 'id' => 503 ) ), 'Older license has own terms' );
wp_set_current_user( 900123 );
$key = mm_academy_replacement_license( 503 )['license_key'];
retention_check( wp_trash_post( $product_id ) && 'trash' === get_post_status( $product_id ), 'Trash product' );
$html = retention_view( 'woocommerce_account_my-courses_endpoint' );
retention_check( str_contains( $html, $key ) && ! str_contains( $html, 'مشاهدهٔ سرفصل‌های دوره' ), 'Trash retains key without broken links' );
retention_check( wp_delete_post( $product_id, true ) && ! get_post( $product_id ), 'Delete product permanently' );
$html = retention_view( 'woocommerce_account_my-courses_endpoint' );
retention_check( str_contains( $html, $key ) && str_contains( $html, $product_title ) && str_contains( $html, 'شنیدن همدلانه' ), 'Original title, key and sections survive deletion' );
retention_check( 3 === mm_academy_device_quota( 900123, $product_id )['p0'], 'Existing quota stays frozen' );
retention_check( 5 === mm_academy_device_quota( 900120, $product_id )['p0'], 'Legacy unsynced allowance captured before deletion' );

wp_set_current_user( $student );
$order = wc_get_order( $order_id );
retention_check( $order && $order->is_paid() && $student === $order->get_customer_id(), 'Load simulated paid Woo order' );
mm_academy_reconcile_order( $order_id );
retention_check( array( 'original' ) === mm_academy_owned_sections( $student, $product_id ), 'Paid rights reconstructed without product' );
retention_check( 7 === mm_academy_device_quota( $student, $product_id )['p0'], 'Delayed payment uses checkout quota' );
mm_academy_sync_license( $student, $product_id );
$license = mm_academy_support_license( $student, $product_id, '' );
retention_check( $license && 'active' === $license['state'] && $license['license_key'] === str_repeat( 'k', 64 ), 'First issuance after deletion' );
retention_check( $requests[0]['data']['limit'] === array( $spot => '1-4' ) && 7 === $requests[0]['device']['p0'], 'Issued original content and allowance' );
mm_academy_reconcile_order( $order_id );
mm_academy_sync_license( $student, $product_id );
retention_check( count( $requests ) === 1 && $license['license_key'] === mm_academy_support_license( $student, $product_id, '' )['license_key'], 'Payment replay preserves existing key' );

// Even if an old key remains in storage, no customer view may disclose it after revocation.
$views = array( 'woocommerce_account_my-courses_endpoint', 'woocommerce_order_details_after_order_table', 'woocommerce_account_manage-devices_endpoint' );
foreach ( $views as $hook ) {
	retention_check( str_contains( retention_view( $hook, $order ), $license['license_key'] ), 'Active key visible in ' . $hook );
}
$wpdb->update( $desk_prefix . 'mm_licenses', array( 'state' => 'revoked' ), array( 'id' => $license['id'] ) );
foreach ( $views as $hook ) {
	retention_check( ! str_contains( retention_view( $hook, $order ), $license['license_key'] ), 'Revoked key hidden in ' . $hook );
}

// Two independent sections of a bundle must keep separate keys and purchased capacity.
$bundle = 90101;
$original_title = get_the_title( $bundle );
$active = mm_academy_replacement_license( 501 );
foreach ( array( 1501 => 90201, 1502 => 90202 ) as $item_id => $order ) {
	retention_check( $wpdb->insert( $desk_prefix . 'woocommerce_order_items', array(
		'order_item_id' => $item_id, 'order_id' => $order, 'order_item_type' => 'line_item', 'order_item_name' => $original_title,
	) ), 'Add historical bundle line' );
}
retention_check( $wpdb->update( $wpdb->posts, array( 'post_title' => 'عنوان جدید' ), array( 'ID' => $bundle ) ), 'Rename bundle' );
clean_post_cache( $bundle );
retention_check( str_contains( mm_academy_scoped_title( 900124, $bundle, $part_a ), $original_title ), 'Order title survives renaming' );
retention_check( wp_delete_post( $bundle, true ) && ! get_post( $bundle ), 'Directly delete bundle' );
wp_set_current_user( 900124 );
$html = retention_view( 'woocommerce_account_my-courses_endpoint' );
retention_check( 1 === substr_count( $html, $active['license_key'] ) && str_contains( $html, $original_title ), 'Only active section has a key' );
retention_check( ! str_contains( $html, $key ) && ! str_contains( $html, $license['license_key'] ), 'No cross-student keys' );
retention_check( 3 === mm_academy_device_quota( 900124, $bundle, $active )['p0']
	&& 2 === mm_academy_device_quota( 900124, $bundle, mm_academy_replacement_license( 502 ) )['p0'], 'Paid expansion stays on the correct section' );
require_once dirname( __DIR__ ) . '/includes/support-desk-data.php';
$GLOBALS['current_user'] = $actor;
$matches = mm_academy_desk_query( $original_title, 'all', 1, 20 );
retention_check( 1 === $matches['total'] && 900124 === $matches['rows'][0]['user_id'], 'Search by purchase title after product deletion' );
retention_check( $original_title === $matches['rows'][0]['titles'][0], 'Desk also preserves the historical title' );
retention_check( true === mm_academy_access_admin_operation( 503, 'revoke-license', array( 'confirmed_revoked' => '1' ) ), 'Archive a key after deleting the product' );
retention_check( true === mm_academy_access_admin_operation( 503, 'issue-new', array( 'confirmed_new' => '1' ) ), 'Reissue from the original paid rights' );
mm_academy_sync_license( 900123, $product_id );
$reissued = mm_academy_replacement_license( 503 );
retention_check( 'active' === $reissued['state'] && $reissued['license_key'] !== $key, 'New key delivered without the product' );
retention_check( 3 === $requests[1]['device']['p0'] && $requests[1]['data']['limit'] === array( str_repeat( 'c', 24 ) => '0-2' ), 'Historical device and content scope for reissue' );
// A different paid line already has an entitlement but is missing its license record.
$saved['sections'][0]['id'] = 'no_licence';
$saved['spot_course_id'] = str_repeat( 'd', 24 );
retention_check( $wpdb->insert( $desk_prefix . 'woocommerce_order_items', array(
	'order_item_id' => 1510, 'order_id' => 90204, 'order_item_type' => 'line_item', 'order_item_name' => $product_title,
) ), 'Seed a historical purchase without a license record' );
foreach ( array( '_mm_purchase' => serialize( $saved ), '_product_id' => $product_id, '_qty' => 1 ) as $key => $value ) {
	retention_check( $wpdb->insert( $wpdb->order_itemmeta, array( 'order_item_id' => 1510, 'meta_key' => $key, 'meta_value' => $value ) ), 'Restore historical metadata' );
}
mm_academy_reconcile_order( 90204 );
mm_academy_sync_license( 900121, $product_id );
$recovered = mm_academy_support_license( 900121, $product_id, '' );
retention_check( $recovered && 'needs_review' === $recovered['state'] && 2 === count( $requests ), 'Order replay on an orphaned right cannot create a duplicate key' );
echo "OK $checks license retention checks\n";
