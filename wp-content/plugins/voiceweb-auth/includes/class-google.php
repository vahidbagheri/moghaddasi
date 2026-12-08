<?php
namespace VoiceWeb\Auth;
defined( 'ABSPATH' ) || exit;

final class Google {
	public static function register(): void {
		// Keep the public callback outside wp-admin, including sites with a hidden admin/login URL.
		add_action( 'template_redirect', static function () {
			if ( isset( $_GET['vwa_google_callback'] ) && $_GET['vwa_google_callback'] === '1' ) { self::callback(); }
		}, -10 );
	}
	public static function callback_url(): string { return add_query_arg( 'vwa_google_callback', '1', home_url( '/' ) ); }
	public static function configured(): bool { return Settings::google_client_id() !== '' && Settings::google_secret() !== ''; }
	public static function start( Database $database, \WP_REST_Request $request ) {
		if ( ! Settings::enabled( 'google' ) ) { return Security::error( 'method_disabled', 403 ); }
		if ( ! self::configured() ) { return Security::error( 'google_configuration', 503 ); }
		$rate = $database->rate( 'google_ip', Security::ip(), 15 * MINUTE_IN_SECONDS, 30 );
		if ( is_wp_error( $rate ) ) { return $rate; }
		$nonce = bin2hex( random_bytes( 32 ) );
		$verifier = bin2hex( random_bytes( 32 ) );
		$flow = $database->create_flow( 'google', '', Security::device(), array(
			'nonce' => $nonce, 'verifier' => $verifier, 'remember' => (bool) $request['remember'],
			'redirect_to' => wp_validate_redirect( (string) $request['redirect_to'], UI::account_url() ),
		) );
		return array( 'url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( array(
			'client_id' => Settings::google_client_id(), 'redirect_uri' => self::callback_url(), 'response_type' => 'code',
			'scope' => 'openid email', 'state' => $flow['token'], 'nonce' => $nonce, 'prompt' => 'select_account',
			'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), 'code_challenge_method' => 'S256',
		), '', '&', PHP_QUERY_RFC3986 ) );
	}
	/** Accept ID tokens only from Google's authenticated HTTPS code exchange, never from the browser.
	 * https://developers.google.com/identity/openid-connect/openid-connect#exchangecode
	 */
	public static function complete( Database $database, string $state, string $code, bool $cancelled = false ) {
		if ( ! Settings::enabled( 'google' ) ) { return Security::error( 'method_disabled', 403 ); }
		if ( ! self::configured() ) { return Security::error( 'google_configuration', 503 ); }
		$flow = $database->consume_flow( 'google', $state, Security::device() );
		if ( is_wp_error( $flow ) ) { return $flow; }
		if ( $cancelled ) { return Security::error( 'google_cancelled' ); }
		if ( $code === '' || strlen( $code ) > 4096 || empty( $flow['payload']['verifier'] ) || empty( $flow['payload']['nonce'] ) ) { return Security::error( 'google_error', 400 ); }
		$response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
			'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 32768, 'sslverify' => true,
			'body' => array( 'code' => $code, 'client_id' => Settings::google_client_id(), 'client_secret' => Settings::google_secret(),
				'redirect_uri' => self::callback_url(), 'grant_type' => 'authorization_code', 'code_verifier' => $flow['payload']['verifier'] ),
		) );
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) { return Security::error( 'google_error', 503 ); }
		$tokens = json_decode( wp_remote_retrieve_body( $response ), true );
		$jwt = is_array( $tokens ) && isset( $tokens['id_token'] ) && is_string( $tokens['id_token'] ) ? explode( '.', $tokens['id_token'] ) : array();
		if ( count( $jwt ) !== 3 ) { return Security::error( 'google_error', 403 ); }
		$header = json_decode( (string) base64_decode( strtr( $jwt[0], '-_', '+/' ), true ), true );
		$claims = json_decode( (string) base64_decode( strtr( $jwt[1], '-_', '+/' ), true ), true );
		if ( ! is_array( $header ) || ( $header['alg'] ?? '' ) !== 'RS256' || ! is_array( $claims )
			|| ! in_array( $claims['iss'] ?? '', array( 'https://accounts.google.com', 'accounts.google.com' ), true )
			|| ( $claims['aud'] ?? '' ) !== Settings::google_client_id()
			|| ( isset( $claims['azp'] ) && $claims['azp'] !== Settings::google_client_id() )
			|| (int) ( $claims['exp'] ?? 0 ) <= time() || (int) ( $claims['iat'] ?? 0 ) > time() + 60
			|| ! is_string( $claims['nonce'] ?? null ) || ! hash_equals( $flow['payload']['nonce'], $claims['nonce'] )
			|| ! is_string( $claims['sub'] ?? null ) || ! preg_match( '/^[\x21-\x7E]{1,255}$/D', $claims['sub'] )
			|| ! in_array( $claims['email_verified'] ?? false, array( true, 'true' ), true )
			|| ! is_string( $claims['email'] ?? null ) || strlen( $claims['email'] ) > 254 || ! is_email( $claims['email'] ) ) {
			return Security::error( 'google_error', 403 );
		}
		$email = strtolower( $claims['email'] );
		// Google is authoritative for Gmail and verified Workspace accounts. Other first-time
		// addresses must prove current mailbox ownership through our email-code method.
		$authoritative = str_ends_with( $email, '@gmail.com' ) || ( is_string( $claims['hd'] ?? null ) && $claims['hd'] !== '' );
		$user = $database->verified_email_user( $email, $claims['sub'], $authoritative );
		if ( is_wp_error( $user ) && $user->get_error_code() === 'vwa_google_verify_email' ) {
			$link = $database->create_flow( 'google_link', $email, Security::device(), array_merge( $flow['payload'], array( 'subject' => $claims['sub'] ) ) );
			return array( 'redirect' => add_query_arg( 'vwa_google_link', $link['token'], home_url( '/' ) ) );
		}
		if ( is_wp_error( $user ) ) { return $user; }
		$request = new \WP_REST_Request( 'POST' );
		$request['remember'] = (bool) ( $flow['payload']['remember'] ?? true );
		$request['redirect_to'] = $flow['payload']['redirect_to'] ?? '';
		return Auth::sign_in( $user, $request );
	}
	public static function callback(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? wp_unslash( $_GET['state'] ) : '';
		$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? wp_unslash( $_GET['code'] ) : '';
		try { $result = self::complete( new Database(), $state, $code, isset( $_GET['error'] ) ); }
		catch ( \Throwable $error ) { $result = Security::error( 'google_error', 503 ); }
		if ( is_wp_error( $result ) ) {
			$key = str_replace( 'vwa_', '', $result->get_error_code() );
			$allowed = array( 'google_cancelled', 'google_verify_email', 'registration_closed', 'account_unavailable', 'method_disabled', 'google_configuration' );
			wp_safe_redirect( add_query_arg( 'vwa_error', in_array( $key, $allowed, true ) ? $key : 'google_error', UI::account_url() ) );
		} else { wp_safe_redirect( $result['redirect'] ); }
		exit;
	}
}
