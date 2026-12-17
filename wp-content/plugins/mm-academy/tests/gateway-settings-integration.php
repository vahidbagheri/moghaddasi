<?php
/** CLI-only regression for the academy settings form with the actual PayPing gateway. */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit( 1 ); }

define( 'WP_ADMIN', true );
define( 'WP_USE_THEMES', false );
define( 'DISABLE_WP_CRON', true );
define( 'VOICEWEB_CACHE_DISABLED', true );
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'moghaddasi-main.local';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=mm-academy-settings';
$_GET = $_REQUEST = array( 'page' => 'mm-academy-settings' );

require dirname( __DIR__, 2 ) . '/voiceweb-auth/tests/isolate.php';
foreach ( array(
	'query' => static fn( $sql ) => preg_match( '/^\s*(SELECT|SHOW|DESCRIBE)\b/i', $sql ) ? $sql : '',
	'enable_loading_object_cache_dropin' => '__return_false',
	'pre_option_woocommerce_logs_logging_enabled' => static fn() => 'no',
	'pre_option_active_plugins' => static fn() => array( 'woocommerce/woocommerce.php', 'mm-academy/mm-academy.php', 'woo-payping-gateway/index.php' ),
) as $hook => $callback ) {
	$GLOBALS['wp_filter'][ $hook ][10][] = array( 'function' => $callback, 'accepted_args' => 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

function mm_gateway_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}

function mm_gateway_test_form(): array {
	ob_start();
	mm_academy_settings_page();
	$tags = new WP_HTML_Tag_Processor( ob_get_clean() );
	$form = array( 'nonce' => '', 'gateways' => array() );
	while ( $tags->next_tag( 'input' ) ) {
		$name = $tags->get_attribute( 'name' );
		$value = $tags->get_attribute( 'value' );
		if ( '_wpnonce' === $name ) { $form['nonce'] = $value; }
		if ( in_array( $name, array( 'mm_settings[gateways_irr][]', 'mm_settings[gateways_usd][]' ), true ) ) {
			$form['gateways'][ $name ][ $value ] = null !== $tags->get_attribute( 'checked' );
		}
	}
	return $form;
}

final class MM_Academy_Test_Settings_Redirect extends RuntimeException {}

mm_gateway_test_assert( in_array( DB_HOST, array( 'localhost', '127.0.0.1' ), true ) && 'moghaddasi-main.local' === wp_parse_url( home_url(), PHP_URL_HOST ), 'The local academy installation is required.' );
$operator = new WP_User( (object) array( 'ID' => 900999, 'user_login' => 'test-gateway-operator' ) );
$operator->allcaps = array( 'manage_woocommerce' => true );
$GLOBALS['current_user'] = $operator;

// Keep the option in this process while exercising the real WordPress save handler.
$settings = array( 'gateways_irr' => array( 'bacs' ), 'gateways_usd' => array( 'bacs' ) );
add_filter( 'pre_option_mm_academy_settings', static function () use ( &$settings ) { return $settings; } );
add_filter( 'pre_update_option_mm_academy_settings', static function ( $value, $old_value ) use ( &$settings ) {
	$settings = $value;
	return $old_value;
}, 10, 2 );

$irr = 'mm_settings[gateways_irr][]';
$usd = 'mm_settings[gateways_usd][]';
$form = mm_gateway_test_form();
mm_gateway_test_assert( false === ( $form['gateways'][ $irr ]['WC_payping'] ?? null ), 'The real PayPing checkbox starts unchecked.' );

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
$_POST = $_REQUEST = wp_slash( array(
	'action' => 'mm_academy_settings',
	'_wpnonce' => $form['nonce'],
	'mm_settings' => array(
		'gateways_irr' => array( 'bacs', 'WC_payping', 'WC_payping', 'wc_payping', 'cod', 'unknown', array( 'bacs' ) ),
		'gateways_usd' => array( 'bacs', 'wc_payping', 'cod' ),
	),
) );
add_filter( 'wp_redirect', static function ( $location ) { throw new MM_Academy_Test_Settings_Redirect( $location ); } );
try {
	do_action( 'admin_post_mm_academy_settings' );
	throw new RuntimeException( 'The settings handler did not redirect.' );
} catch ( MM_Academy_Test_Settings_Redirect $redirect ) {
	mm_gateway_test_assert( admin_url( 'admin.php?page=mm-academy-settings&saved=1' ) === $redirect->getMessage(), 'Settings redirect confirms the completed save.' );
}

mm_gateway_test_assert( 2 === count( $settings['gateways_irr'] ) && in_array( 'WC_payping', $settings['gateways_irr'], true ) && in_array( 'bacs', $settings['gateways_irr'], true ), 'IRR saves only the distinct registered IDs, preserving case.' );
mm_gateway_test_assert( array( 'bacs' ) === $settings['gateways_usd'], 'USD retains its independent selection and rejects invalid IDs.' );

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=mm-academy-settings&saved=1';
$_POST = array();
$_GET = $_REQUEST = array( 'page' => 'mm-academy-settings', 'saved' => '1' );
$form = mm_gateway_test_form();
mm_gateway_test_assert( true === $form['gateways'][ $irr ]['WC_payping'] && false === $form['gateways'][ $usd ]['WC_payping'], 'Reload checks PayPing only for Rial payments.' );

echo "PASS: academy gateway form, save and reload with PayPing\n";
