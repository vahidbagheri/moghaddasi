<?php
/** CLI-only. Real WP hooks with temporary academy tables and fake accounts. No login, network or mail. */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit; }
define( 'WP_ADMIN', true );
$argv = array( __FILE__, 'page=mm-academy&filter=tickets&student=900124&section=tickets&q=' . rawurlencode( 'نازنین کریمی' ), 'admin', 'integration' );
require __DIR__ . '/desk-fixture.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$checks = 0;
function desk_assert( $ok, string $test ): void {
	global $checks;
	if ( ! $ok ) { throw new RuntimeException( $test ); }
	++$checks;
}
function desk_html(): string {
	ob_start();
	mm_academy_admin_page();
	$html = ob_get_clean();
	desk_assert( ! str_contains( $html, 'FIXTURE_PRIVATE_VALUE' ), 'Private key in response' );
	return $html;
}

// Invoke only this plugin's menu and screen callbacks in their registered order.
function desk_hooks( string $name, ...$args ): void {
	foreach ( $GLOBALS['wp_filter'][ $name ]->callbacks as $priority ) {
		foreach ( $priority as $callback ) {
			$fn = $callback['function'];
			if ( $fn instanceof Closure && dirname( ( new ReflectionFunction( $fn ) )->getFileName() ) === dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'includes' ) {
				$fn( ...$args );
			}
		}
	}
}
desk_assert( function_exists( 'mm_academy_desk_page' ) && function_exists( 'mm_academy_desk_query' ), 'Admin bootstrap' );
$menu = $submenu = $admin_page_hooks = $_registered_pages = $_parent_pages = array();
$plugin_page = 'mm-academy';
$pagenow = 'admin.php';
desk_hooks( 'admin_menu' );
$screen_hook = get_plugin_page_hookname( 'mm-academy', '' );
desk_assert( 'toplevel_page_mm-academy' === $screen_hook, 'Admin hook name' );
desk_assert( has_action( $screen_hook, 'mm_academy_admin_page' ) !== false, 'Desk page handler' );
$legacy = get_plugin_page_hookname( 'mm-academy-access', 'mm-academy' );
desk_assert( has_action( $legacy, 'mm_academy_access_admin' ) !== false, 'Legacy license route registered' );
set_current_screen( $screen_hook );
desk_hooks( 'admin_enqueue_scripts', $screen_hook );
desk_assert( wp_style_is( 'mm-support-desk' ) && wp_script_is( 'mm-support-desk' ), 'Assets registered on actual screen' );
desk_hooks( 'admin_head' );
desk_assert( has_action( $legacy, 'mm_academy_access_admin' ) !== false, 'Legacy license route retained' );
desk_assert( array_values( array_column( $submenu['mm-academy'], 2 ) ) === array(
	'mm-academy', 'edit.php?post_type=product&mm_course=1', 'mm-academy-settings', 'mm-academy-spot-guide',
), 'Simplified menu' );
desk_assert( str_contains( mm_academy_switch_back_url( array( 'source' => 'desk', 'source_id' => 900124 ) ), 'student=900124#mm-student-900124' ), 'Return from student view' );

final class DeskRedirect extends RuntimeException {}
add_filter( 'wp_redirect', static function ( $url ) { throw new DeskRedirect( $url ); } );
add_filter( 'wp_die_handler', static fn() => static function ( $message ) { throw new RuntimeException( 'wp_die: ' . wp_strip_all_tags( $message ) ); } );

function desk_post_ticket( int $ticket, string $operation, string $expected ): void {
	global $wpdb;
	$html = desk_html();
	preg_match_all( '~<form method="post".*?</form>~s', $html, $forms );
	$fields = array();
	foreach ( $forms[0] as $form ) {
		if ( ! str_contains( $form, 'name="ticket_id" value="' . $ticket . '"' ) ) { continue; }
		preg_match_all( '~<input[^>]*name="([^"]+)"[^>]*value="([^"]*)"~', $form, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) { $fields[ $match[1] ] = html_entity_decode( $match[2], ENT_QUOTES ); }
		desk_assert( str_contains( $form, 'value="' . $operation . '"' ), 'Button available for this transition' );
		break;
	}
	desk_assert( 'mm_spot_support_manage' === ( $fields['action'] ?? '' ) && isset( $fields['_wpnonce'], $fields['_wp_http_referer'] ), 'Nonce and referrer for the selected ticket' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
	$_GET = array();
	$_POST = $_REQUEST = wp_slash( $fields + array( 'operation' => $operation, 'reply' => 'review' === $operation ? '' : 'Test reply' ) );
	try {
		do_action( 'admin_post_mm_spot_support_manage' );
		throw new RuntimeException( 'No redirect' );
	} catch ( DeskRedirect $redirect ) {
		$url = $redirect->getMessage();
	}
	desk_assert( $expected === $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$wpdb->prefix}mm_license_support WHERE id=%d", $ticket ) ), 'Updated the disposable ticket' );
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
	desk_assert( $query['page'] === 'mm-academy' && $query['q'] === 'نازنین کریمی' && $query['filter'] === 'tickets' && $query['student'] === '900124', 'Search, queue and student preserved' );
	desk_assert( $query['record'] === (string) $ticket && $query['section'] === 'tickets' && $query['saved'] === '1' && ! isset( $query['_wpnonce'] ), 'Redirect contains the saved ticket only' );
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $query );
	$_POST = array();
	$_GET = $_REQUEST = wp_slash( $query );
	$view = desk_html();
	desk_assert( preg_match( '~<details class="mm-item" open>\s*<summary>[^<]*(?:(?!</summary>).)*<bdi>#' . $ticket . '</bdi>~s', $view ), 'Saved ticket expanded on its correct page' );
}

desk_post_ticket( 702, 'review', 'reviewing' );
desk_post_ticket( 702, 'close', 'closed' );
desk_assert( str_contains( desk_html(), 'part=1' ) || str_contains( desk_html(), 'قبلی' ), 'Moved record on second detail page' );
unset( $_GET['record'] );
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $_GET );
desk_post_ticket( 701, 'resolve', 'resolved' );
desk_assert( str_contains( desk_html(), 'data-mm-pinned' ) && 0 === mm_academy_desk_query( '', 'tickets', 1, 20 )['total'], 'Last resolved record pinned outside the queue' );
$_GET = array( 'student' => '900121', 'section' => 'licenses' );
$missing = desk_html();
desk_assert( str_contains( $missing, 'Missing license check' ) && str_contains( $missing, '90204' ), 'Show the affected section and order when a license is missing' );
$incomplete = mm_academy_desk_query( '900121', 'attention', 1, 20 )['rows'][0];
desk_assert( 1 === $incomplete['missing'] && 1 === $incomplete['attention'] && 2 === $incomplete['courses'], 'Missing and failed licenses distinguished for the same student' );
desk_assert( array_column( mm_academy_desk_query( '#91222', 'all', 1, 20 )['rows'], 'user_id' ) === array( 900122 ), 'Unprocessed order lookup via WooCommerce' );
unset( $actor->allcaps['edit_shop_orders'] );
desk_assert( ! isset( mm_academy_desk_sections()['orders'] ) && ! str_contains( desk_html(), 'page=wc-orders' ), 'No edit order links without the order capability' );
desk_assert( ! mm_academy_desk_query( '#91222', 'all', 1, 20 )['total'], 'Restrict WooCommerce order lookup' );
echo "OK $checks desk integration checks\n";
