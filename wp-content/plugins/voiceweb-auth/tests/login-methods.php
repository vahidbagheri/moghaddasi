<?php
/** Real WordPress/DB tests. All mail and external HTTP are intercepted. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 403 ); exit; }
require __DIR__ . '/isolate.php';
define( 'CN_LOG_DIR', sys_get_temp_dir() . '/voiceweb-methods-' . bin2hex( random_bytes( 6 ) ) );
$_SERVER['HTTP_HOST'] = getenv( 'VOICEWEB_AUTH_TEST_HOST' ) ?: 'avanback.local';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '203.0.113.247';
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

use VoiceWeb\Auth\Auth;
use VoiceWeb\Auth\Database;
use VoiceWeb\Auth\Google;
use VoiceWeb\Auth\Security;
use VoiceWeb\Auth\Settings;
use VoiceWeb\Auth\SMS;

$checks = 0;
$prefix = 'vwa_methods_' . bin2hex( random_bytes( 5 ) );
$device = bin2hex( random_bytes( 32 ) );
$other_device = bin2hex( random_bytes( 32 ) );
$_COOKIE['vwa_device'] = $device;
$options = array( 'enabled_methods' => array( 'sms', 'email', 'google', 'password' ), 'google_client_id' => 'test-client.apps.googleusercontent.com', 'google_secret_enc' => Settings::seal( 'test-secret' ), 'registration_enabled' => true );
add_filter( 'pre_option_voiceweb_auth_settings', static function () use ( &$options ) { return $options; } );
$mail_codes = array(); $mail_fail = false; $mail_count = 0; $claims = array(); $http_count = 0; $last_exchange = array();
$emails = array(); $subjects = array(); $created = array();
$database = new Database();
$auth = new Auth( $database, new SMS() );
$auth->register_routes( true );
add_filter( 'pre_wp_mail', static function ( $pre, $args ) use ( &$mail_codes, &$mail_fail, &$mail_count ) {
	$mail_count++;
	if ( preg_match( '/\b[1-9][0-9]{5}\b/', $args['message'], $match ) ) { $mail_codes[ is_array( $args['to'] ) ? $args['to'][0] : $args['to'] ] = $match[0]; }
	return ! $mail_fail;
}, 10, 2 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$claims, &$http_count, &$last_exchange ) {
	if ( $url !== 'https://oauth2.googleapis.com/token' ) { return $pre; }
	$http_count++; $last_exchange = $args['body'];
	$encode = static fn( $value ) => rtrim( strtr( base64_encode( wp_json_encode( $value ) ), '+/', '-_' ), '=' );
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( array( 'id_token' => $encode( array( 'alg' => 'RS256' ) ) . '.' . $encode( $claims ) . '.mock-signature' ) ) );
}, 10, 3 );
function vm_check( bool $condition, string $message ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } $GLOBALS['checks']++; }
function vm_request( string $route, array $body = array(), ?string $binding = null, string $origin = '', string $csrf = '' ): WP_REST_Response {
	$binding = $binding ?? $GLOBALS['device']; $_COOKIE['vwa_device'] = $binding; wp_set_current_user( 0 );
	$request = new WP_REST_Request( 'POST', '/voiceweb-auth/v1/' . $route );
	$request->set_header( 'Origin', $origin ?: untrailingslashit( home_url( '/' ) ) );
	$request->set_header( 'X-VWA-CSRF', $csrf ?: Security::csrf( $binding ) );
	$request->set_header( 'Content-Type', 'application/json' ); $request->set_body( wp_json_encode( $body ) );
	return rest_get_server()->dispatch( $request );
}
function vm_email(): string { $email = $GLOBALS['prefix'] . '_' . count( $GLOBALS['emails'] ) . '@example.com'; $GLOBALS['emails'][] = $email; return $email; }
function vm_send( string $email, array $extra = array() ): array {
	$response = vm_request( 'request-email-code', array_merge( array( 'email' => $email ), $extra ) );
	vm_check( $response->get_status() === 200, 'Email send must succeed.' );
	$data = $response->get_data();
	vm_check( strlen( $data['challenge'] ) === 64 && ! isset( $data['code'] ), 'Email responses must not expose codes.' );
	return array( 'challenge' => $data['challenge'], 'code' => $GLOBALS['mail_codes'][ $email ] );
}
function vm_google( string $email, array $overrides = array() ): array {
	$response = vm_request( 'google-start', array( 'redirect_to' => 'https://attacker.example/', 'remember' => false ) );
	vm_check( $response->get_status() === 200, 'Google start must succeed.' );
	parse_str( wp_parse_url( $response->get_data()['url'], PHP_URL_QUERY ), $params );
	$sub = $GLOBALS['prefix'] . '_sub_' . count( $GLOBALS['subjects'] ); $GLOBALS['subjects'][] = $sub;
	$GLOBALS['claims'] = array_merge( array( 'iss' => 'https://accounts.google.com', 'aud' => Settings::google_client_id(), 'sub' => $sub, 'email' => $email, 'email_verified' => true, 'iat' => time(), 'exp' => time() + 3600, 'nonce' => $params['nonce'] ), $overrides );
	return $params;
}
$failure = null;
try {
	$clean = Settings::sanitize( array( 'enabled_methods' => array( 'google', 'email', 'unknown' ), 'priority' => array( 'email' => 1, 'google' => 2, 'sms' => 3, 'password' => 4 ), 'google_client_secret' => 'updated-secret' ) );
	vm_check( $clean['method_order'][0] === 'email' && ! in_array( 'unknown', $clean['enabled_methods'], true ), 'Enabled methods and order must be normalized.' );
	$twice = Settings::sanitize( $clean );
	vm_check( $twice['google_secret_enc'] === $clean['google_secret_enc'] && $twice['method_order'] === $clean['method_order'], 'Settings API double sanitization must preserve ciphertext and order.' );
	vm_check( Settings::unseal( $clean['google_secret_enc'] ) === 'updated-secret', 'Google secrets must round-trip encrypted.' );
	vm_check( Settings::sanitize( array( 'enabled_methods' => array() ) )['enabled_methods'] === array( 'password' ), 'At least one method must remain available.' );
	$options['method_order'] = array( 'email', 'google', 'sms', 'password' );
	vm_check( Settings::methods()[0] === 'email', 'Display order must use configured priority.' );
	$markup = VoiceWeb\Auth\UI::shortcode();
	vm_check( strpos( $markup, 'data-vwa-method="email"' ) < strpos( $markup, 'data-vwa-method="google"' ), 'Rendered alternatives must follow priority.' );
	vm_check( vm_request( 'request-email-code', array( 'email' => vm_email() ), null, 'https://attacker.example' )->get_status() === 403, 'Cross-origin email requests must fail.' );
	vm_check( vm_request( 'google-start', array(), null, '', 'wrong' )->get_status() === 403, 'Google initiation must reject CSRF.' );
	vm_check( $mail_count === 0 && $http_count === 0, 'Rejected requests must not deliver or contact Google.' );
	vm_check( vm_request( 'request-email-code', array( 'email' => array( 'bad' ) ) )->get_status() === 400, 'Array-shaped email must fail validation.' );
	vm_check( vm_request( 'request-email-code', array( 'email' => 'bad' ) )->get_status() === 400, 'Malformed email must fail.' );
	$email = vm_email(); $proof = vm_send( $email );
	vm_check( vm_request( 'request-email-code', array( 'email' => $email ) )->get_status() === 429, 'Email resend cooldown must be enforced.' );
	vm_check( vm_request( 'verify-email-code', $proof, $other_device )->get_status() === 400, 'A stolen email challenge must fail on another browser.' );
	$login = vm_request( 'verify-email-code', array_merge( $proof, array( 'redirect_to' => 'https://attacker.example/', 'role' => 'administrator' ) ) );
	vm_check( $login->get_status() === 200 && $login->get_data()['authenticated'], 'Verified new email must create and log in a customer.' );
	$user = get_user_by( 'email', $email ); $created[] = $user->ID;
	vm_check( in_array( 'customer', $user->roles, true ) && ! user_can( $user, 'manage_options' ), 'Email registration must never honor requested privileged roles.' );
	vm_check( wp_parse_url( $login->get_data()['redirect'], PHP_URL_HOST ) !== 'attacker.example', 'Email login must reject off-site redirects.' );
	vm_check( remove_query_arg( 'vwa_login', $login->get_data()['redirect'] ) === VoiceWeb\Auth\UI::account_url(), 'Email login must default to the customer account page.' );
	parse_str( wp_parse_url( $login->get_data()['redirect'], PHP_URL_QUERY ), $login_query );
	vm_check( preg_match( '/^[a-f0-9]{16}$/D', $login_query['vwa_login'] ?? '' ) === 1, 'The first account navigation must bypass an earlier guest document.' );
	$checkout = VoiceWeb\Auth\UI::login_redirect( home_url( '/checkout/?order-pay=12&vwa_error=google_error&vwa_google_link=old#payment' ) );
	vm_check( str_contains( $checkout, 'order-pay=12' ) && str_ends_with( $checkout, '#payment' ) && ! str_contains( $checkout, 'vwa_error' ) && ! str_contains( $checkout, 'vwa_google_link' ), 'Explicit checkout destinations survive login while obsolete login parameters are removed.' );
	vm_check( remove_query_arg( 'vwa_login', VoiceWeb\Auth\UI::login_redirect() ) === VoiceWeb\Auth\UI::account_url(), 'An omitted redirect must resolve to an absolute account URL rather than the current login document.' );
	vm_check( vm_request( 'verify-email-code', $proof )->get_status() === 400, 'Email OTP replay must fail.' );
	$again = $database->verified_email_user( strtoupper( $email ) );
	vm_check( $again instanceof WP_User && $again->ID === $user->ID, 'Email lookup must reuse the existing account.' );
	$brute = vm_send( vm_email() );
	for ( $i = 1; $i <= 5; $i++ ) { vm_check( vm_request( 'verify-email-code', array( 'challenge' => $brute['challenge'], 'code' => '000000' ) )->get_status() === ( $i === 5 ? 429 : 400 ), 'Email guesses must be counted and limited.' ); }
	vm_check( vm_request( 'verify-email-code', $brute )->get_status() === 400, 'Correct code after attempt exhaustion must fail.' );
	$expired = vm_send( vm_email() );
	$wpdb->update( Database::table( 'flows' ), array( 'expires_at' => time() - 1 ), array( 'id' => Security::hash( 'flow|' . $expired['challenge'] ) ) );
	vm_check( vm_request( 'verify-email-code', $expired )->get_status() === 400, 'Expired email code must fail.' );
	$failed_email = vm_email(); $mail_fail = true;
	vm_check( vm_request( 'request-email-code', array( 'email' => $failed_email ) )->get_status() === 503, 'Mail delivery failure must be reported.' );
	$mail_fail = false; vm_send( $failed_email );
	$options['registration_enabled'] = false; $closed = vm_send( vm_email() );
	vm_check( vm_request( 'verify-email-code', $closed )->get_status() === 403, 'Closed registration must block email signup.' );
	vm_check( $database->verified_email_user( $email )->ID === $user->ID, 'Closed registration must still allow returning customers.' );
	$options['registration_enabled'] = true;
	$admin_email = vm_email(); $admin_id = wp_insert_user( array( 'user_login' => $prefix . '_admin', 'user_pass' => wp_generate_password(), 'user_email' => $admin_email, 'role' => 'administrator' ) ); $created[] = $admin_id;
	vm_check( vm_request( 'verify-email-code', vm_send( $admin_email ) )->get_status() === 403, 'Email OTP must not bypass privileged account passwords.' );
	$pending = vm_send( vm_email() ); $options['enabled_methods'] = array( 'google' );
	vm_check( vm_request( 'verify-email-code', $pending )->get_status() === 403, 'Disabling email must invalidate normal email authentication.' );
	foreach ( array( 'request-code' => array( 'phone' => '09000001234' ), 'password-login' => array( 'identity' => 'test', 'password' => 'test' ), 'register' => array( 'challenge' => str_repeat( 'a', 64 ), 'username' => 'testing', 'password' => 'testing123' ) ) as $route => $body ) { vm_check( vm_request( $route, $body )->get_status() === 403, 'Disabled login methods must be blocked on the server.' ); }
	$options['enabled_methods'] = array( 'sms', 'email', 'google', 'password' );
	$google_email = $prefix . '@gmail.com'; $emails[] = $google_email; $params = vm_google( $google_email );
	vm_check( $params['scope'] === 'openid email' && $params['code_challenge_method'] === 'S256' && ! isset( $params['client_secret'] ) && $params['redirect_uri'] === add_query_arg( 'vwa_google_callback', '1', home_url( '/' ) ), 'Google authorization must use minimal scopes, PKCE and a public callback without secrets.' );
	$_COOKIE['vwa_device'] = $other_device;
	vm_check( is_wp_error( Google::complete( $database, $params['state'], 'test-code' ) ) && $http_count === 0, 'Google state must be bound to the initiating browser.' );
	$_COOKIE['vwa_device'] = $device;
	$google = Google::complete( $database, $params['state'], 'test-code' );
	vm_check( ! is_wp_error( $google ) && $google['authenticated'], 'A valid Google exchange must sign in a customer.' );
	$google_user = get_user_by( 'email', $google_email ); $created[] = $google_user->ID;
	vm_check( $last_exchange['client_secret'] === 'test-secret' && rtrim( strtr( base64_encode( hash( 'sha256', $last_exchange['code_verifier'], true ) ), '+/', '-_' ), '=' ) === $params['code_challenge'], 'Code exchange must use the saved PKCE verifier and secret.' );
	vm_check( is_wp_error( Google::complete( $database, $params['state'], 'test-code' ) ) && $http_count === 1, 'Google state must be consumed exactly once.' );
	$stable_sub = $claims['sub']; $params = vm_google( vm_email(), array( 'sub' => $stable_sub ) );
	vm_check( ! is_wp_error( Google::complete( $database, $params['state'], 'test-code' ) ) && get_current_user_id() === $google_user->ID, 'A linked Google account must retain identity when email changes.' );
	foreach ( array( array( 'aud' => 'wrong-client' ), array( 'nonce' => 'wrong-nonce' ), array( 'exp' => time() - 1 ), array( 'email_verified' => false ), array( 'iss' => 'https://attacker.example' ), array( 'azp' => 'other-client' ) ) as $invalid ) {
		$params = vm_google( $google_email, $invalid );
		vm_check( is_wp_error( Google::complete( $database, $params['state'], 'test-code' ) ), 'Invalid Google claims must fail.' );
	}
	$params = vm_google( $google_email ); $before = $http_count;
	vm_check( is_wp_error( Google::complete( $database, $params['state'], '', true ) ) && $http_count === $before, 'Cancellation must consume state without a token exchange.' );
	$custom = vm_email(); $params = vm_google( $custom );
	$link = Google::complete( $database, $params['state'], 'test-code' );
	vm_check( ! is_wp_error( $link ) && ! isset( $link['authenticated'] ), 'Non-authoritative Google emails must require mailbox verification.' );
	parse_str( wp_parse_url( $link['redirect'], PHP_URL_QUERY ), $query );
	$options['enabled_methods'] = array( 'google' );
	$custom_proof = vm_send( $custom, array( 'google_proof' => $query['vwa_google_link'] ) );
	vm_check( vm_request( 'verify-email-code', $custom_proof )->get_status() === 200, 'Google-only installations must support the required mailbox verification.' );
	$custom_user = get_user_by( 'email', $custom ); $created[] = $custom_user->ID;
	vm_check( is_wp_error( $database->flow_context( 'google_link', $query['vwa_google_link'], $device ) ), 'Mailbox proof must consume the pending Google link.' );
	$options['enabled_methods'] = array( 'email' );
	vm_check( vm_request( 'google-start' )->get_status() === 403, 'Disabled Google must be blocked on the server.' );
	vm_check( ! str_contains( wp_json_encode( vm_request( 'session' )->get_data() ), 'test-secret' ), 'Sessions must never expose OAuth secrets.' );
} catch ( Throwable $error ) { $failure = $error; }
finally {
	wp_set_current_user( 0 );
	foreach ( $emails as $address ) {
		$id = email_exists( $address ); if ( $id ) { $created[] = $id; }
		$wpdb->delete( Database::table( 'identities' ), array( 'key_hash' => Security::hash( 'email_lock|' . strtolower( $address ) ) ) );
		$database->release_send_lease( 'email|' . $address );
		foreach ( array( 'email_send_window', 'email_send_day' ) as $scope ) { $wpdb->delete( Database::table( 'limits' ), array( 'key_hash' => Security::hash( 'limit|' . $scope . '|' . $address ) ) ); }
	}
	foreach ( array_unique( $created ) as $id ) { wp_delete_user( $id ); }
	foreach ( $subjects as $sub ) { $wpdb->delete( Database::table( 'identities' ), array( 'key_hash' => Security::hash( 'google|' . $sub ) ) ); }
	foreach ( array( $device, $other_device ) as $binding ) { $wpdb->delete( Database::table( 'flows' ), array( 'binding_hash' => Security::hash( 'device|' . $binding ) ) ); }
	foreach ( array( 'email_send_ip', 'email_verify_ip', 'google_ip' ) as $scope ) { $wpdb->delete( Database::table( 'limits' ), array( 'key_hash' => Security::hash( 'limit|' . $scope . '|203.0.113.247' ) ) ); }
}
if ( $failure ) { fwrite( STDERR, 'FAIL: ' . $failure->getMessage() . "\n" ); exit( 1 ); }
echo 'PASS: ' . $checks . " email/Google/settings checks; fixtures removed, no real mail or Google requests.\n";
