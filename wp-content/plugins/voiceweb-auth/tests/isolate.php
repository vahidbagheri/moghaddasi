<?php
/** CLI-only isolation: no delivery and no third-party lockouts during adversarial tests.
 * This changes only this PHP process; the stored active plugins/settings stay untouched.
 */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 403 ); exit; }
$GLOBALS['wp_filter']['option_active_plugins'][-100][] = array(
	'function' => static fn( $plugins ) => array_values( array_filter( $plugins, static fn( $plugin ) => ! str_starts_with( $plugin, 'ithemes-security' ) ) ),
	'accepted_args' => 1,
);
$GLOBALS['wp_filter']['pre_wp_mail'][-100][] = array( 'function' => static fn() => true, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][999][] = array( 'function' => static fn( $pre ) => $pre !== false ? $pre : new WP_Error( 'vwa_test_network', 'External HTTP disabled by authentication tests.' ), 'accepted_args' => 1 );
