<?php
/** CLI-only browser fixture using the real templates/assets. No persistent setting changes. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 403 ); exit; }
require __DIR__ . '/isolate.php';
define( 'CN_LOG_DIR', sys_get_temp_dir() . '/voiceweb-ui-' . bin2hex( random_bytes( 4 ) ) );
$_SERVER['HTTP_HOST'] = 'avanback.local'; $_SERVER['REQUEST_URI'] = '/';
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

use VoiceWeb\Auth\Settings;
use VoiceWeb\Auth\Plugin;
use VoiceWeb\Auth\Text;
use VoiceWeb\Auth\UI;

$scenario = $argv[1] ?? 'sms';
$order = array( $scenario === 'pending' ? 'google' : $scenario, 'sms', 'email', 'google', 'password' );
$enabled = $scenario === 'password-only' ? array( 'password' ) : array( 'sms', 'email', 'google', 'password' );
add_filter( 'pre_option_voiceweb_auth_settings', static fn() => array( 'enabled_methods' => $enabled, 'method_order' => array_values( array_unique( $order ) ) ) );
$config = array( 'api' => 'http://voiceweb-auth.test/api/', 'accountUrl' => 'http://voiceweb-auth.test/account/', 'returnUrl' => 'http://voiceweb-auth.test/return/', 'loginPath' => '/wp-login.php', 'locale' => 'fa-IR', 'strings' => Text::all(), 'methods' => Settings::methods() );
if ( in_array( $scenario, array( 'pending', 'pending-modal' ), true ) ) { $config['googlePending'] = array( 'email' => 'test@example.com', 'proof' => str_repeat( 'a', 64 ), 'remember' => false, 'redirect' => 'http://voiceweb-auth.test/custom/' ); }
?><!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>VoiceWeb Auth UI fixture</title><style>body{margin:0;padding:20px;background:#f5f7fa;font-family:Tahoma,sans-serif}<?php echo file_get_contents( Plugin::path( 'assets/auth.css' ) ); ?></style><body>
<?php
if ( $scenario === 'admin' ) {
	add_filter( 'user_has_cap', static fn( $caps ) => array_merge( $caps, array( 'manage_options' => true ) ) );
	Settings::page();
} else {
	echo UI::account_link(); if ( $scenario !== 'pending-modal' ) { echo UI::shortcode(); }
	$mode = 'modal'; $id = 'vwa-modal'; include Plugin::path( 'templates/auth.php' );
}
?>
<script>window.VoiceWebAuth=<?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;</script><script><?php echo file_get_contents( Plugin::path( 'assets/auth.js' ) ); ?></script></body></html>
