<?php
/** CLI-only role checks. All user objects are in memory. */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) {
	exit;
}
define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__, 3 ) . '/plugins/voiceweb-auth/tests/isolate.php';
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

function vw_check_client( $passed, $message ) {
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
}

function vw_test_user( $role ) {
	$user       = new WP_User();
	$user->ID   = 999999991;
	$user->caps = array( $role => true );
	$user->get_role_caps();
	return $user;
}

$client_role = 'voiceweb_client_admin';
$blocked = array( 'activate_plugins', 'install_plugins', 'update_plugins', 'edit_plugins', 'delete_plugins' );
$expected = array_diff_key( get_role( 'administrator' )->capabilities, array_flip( $blocked ) );
vw_check_client( get_role( $client_role )->capabilities == $expected, 'Role differs from administrator beyond plugin capabilities' );
$original = wp_get_current_user();
try {
	$GLOBALS['current_user'] = vw_test_user( $client_role );
	foreach ( array( 'manage_options', 'manage_woocommerce', 'edit_shop_orders', 'edit_users', 'edit_products', 'edit_theme_options', 'view_site_health_checks' ) as $cap ) {
		vw_check_client( current_user_can( $cap ), $cap );
	}
	vw_check_client( ! isset( get_editable_roles()['administrator'] ), 'Administrator role is assignable' );
	vw_check_client( 'customer' === apply_filters( 'pre_update_option_default_role', 'administrator', 'customer', 'default_role' ), 'Default role' );
	$info = apply_filters( 'debug_information', array( 'wp-plugins-active' => array(), 'wp-core' => array() ) );
	vw_check_client( ! isset( $info['wp-plugins-active'] ) && isset( $info['wp-core'] ), 'Site health' );
	foreach ( array_merge( $blocked, array( 'upload_plugins', 'deactivate_plugins', 'resume_plugins' ) ) as $cap ) {
		vw_check_client( ! current_user_can( $cap ), $cap );
	}
	foreach ( array( '/wp/v2/plugins', '/wc-admin/plugins/installed', '/wc-admin/plugins/active' ) as $route ) {
		vw_check_client( rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status() === 403, $route );
	}
	$report = array( 'active_plugins' => array( 'test' ), 'inactive_plugins' => array( 'test' ), 'dropins_mu_plugins' => array( 'test' ), 'theme' => 'test' );
	$filtered = apply_filters( 'woocommerce_rest_prepare_system_status', new WP_REST_Response( $report ), $report, new WP_REST_Request() )->get_data();
	vw_check_client( ! $filtered['active_plugins'] && ! $filtered['inactive_plugins'] && ! $filtered['dropins_mu_plugins'] && $filtered['theme'] === 'test', 'Woo status' );
	$GLOBALS['current_user']->allcaps['activate_plugins'] = true;
	vw_check_client( ! current_user_can( 'activate_plugins' ), 'Individual grant' );
	$GLOBALS['current_user'] = vw_test_user( 'administrator' );
	vw_check_client( current_user_can( 'activate_plugins' ) && isset( get_editable_roles()[ $client_role ] ), 'Administrator access' );
	vw_check_client( apply_filters( 'woocommerce_rest_prepare_system_status', new WP_REST_Response( $report ), $report, new WP_REST_Request() )->get_data() === $report, 'Admin status' );
	$GLOBALS['current_user'] = vw_test_user( 'customer' );
	vw_check_client( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ), 'Customer access' );
	echo "Client role, REST, WooCommerce, original administrator and customer checks passed.\n";
} finally {
	$GLOBALS['current_user'] = $original;
}
