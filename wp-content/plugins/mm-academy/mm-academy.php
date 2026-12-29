<?php
/**
 * Plugin Name: Moghaddasi Academy
 * Description: فروش یکپارچه دوره و سرفصل، قیمت مستقل ریال و دلار، دسترسی اسپات‌پلیر و راهنمای انتخاب دوره.
 * Version: 1.10.0
 * Requires at least: 6.3
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * Author: Citynet
 * Text Domain: mm-academy
 */
defined( 'ABSPATH' ) || exit;

define( 'MM_ACADEMY_VERSION', '1.10.0' );
define( 'MM_ACADEMY_FILE', __FILE__ );
define( 'MM_ACADEMY_DIR', plugin_dir_path( __FILE__ ) );
define( 'MM_ACADEMY_URL', plugin_dir_url( __FILE__ ) );

add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

function mm_academy_settings(): array {
	$value = get_option( 'mm_academy_settings', array() );
	return is_array( $value ) ? $value : array();
}

function mm_academy_boot(): void {
	// Keep temporary-session guards active even when WooCommerce is disabled.
	require_once MM_ACADEMY_DIR . 'includes/support-switch.php';
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', static function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>برای فعال شدن امکانات آموزش، ووکامرس را نصب و فعال کنید.</p></div>';
			}
		} );
		return;
	}
	foreach ( array( 'catalog', 'commerce', 'digital-checkout', 'currency-ui', 'render', 'admin', 'access', 'license-policy', 'operations', 'device-replacement', 'device-replacement-ui', 'spot-guide', 'spot-support', 'advisor', 'migration' ) as $module ) {
		$file = MM_ACADEMY_DIR . 'includes/' . $module . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
	if ( is_admin() ) {
		require_once MM_ACADEMY_DIR . 'includes/support-desk-data.php';
		require_once MM_ACADEMY_DIR . 'includes/support-desk.php';
	}
	do_action( 'mm_academy_loaded' );
}
add_action( 'plugins_loaded', 'mm_academy_boot', 30 );

register_activation_hook( __FILE__, static function () {
	if ( ! get_option( 'mm_academy_settings' ) ) {
		add_option( 'mm_academy_settings', array( 'gateways_irr' => array(), 'gateways_usd' => array() ), '', false );
	}
	if ( is_file( MM_ACADEMY_DIR . 'includes/access.php' ) ) {
		require_once MM_ACADEMY_DIR . 'includes/access.php';
		if ( function_exists( 'mm_academy_access_install' ) ) {
			mm_academy_access_install();
		}
	}
	update_option( 'mm_academy_flush_rewrite', 'yes', false );
} );

add_action( 'init', static function () {
	if ( 'yes' === get_option( 'mm_academy_flush_rewrite' ) ) {
		flush_rewrite_rules( false );
		delete_option( 'mm_academy_flush_rewrite' );
	}
}, 99 );

/** Load the license card styles and copy action wherever a customer can see a card. */
add_action( 'wp_enqueue_scripts', static function () {
    if ( ! function_exists( 'is_account_page' ) || ! is_user_logged_in() || ( ! is_account_page() && ! is_order_received_page() ) ) {
        return;
    }
    wp_enqueue_style( 'mm-academy-account-style', MM_ACADEMY_URL . 'assets/account.css', array(), MM_ACADEMY_VERSION );
    wp_enqueue_script( 'mm-academy-account', MM_ACADEMY_URL . 'assets/account.js', array(), MM_ACADEMY_VERSION, true );
}, 35 );
