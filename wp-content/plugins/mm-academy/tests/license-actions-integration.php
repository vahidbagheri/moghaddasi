<?php
/** php -d mysqli.default_port=10137 tests/license-actions-integration.php
 * Local WP, temporary tables, simulated scheduler and SpotPlayer transport only.
 */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit; }
define( 'WP_ADMIN', true );
$argv = array( __FILE__, 'page=mm-academy&student=900123&section=licenses', 'manager', 'integration' );
require __DIR__ . '/desk-fixture.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$checks = 0;
function license_check( $ok, string $test ): void {
	global $checks;
	if ( ! $ok || is_wp_error( $ok ) ) {
		throw new RuntimeException( $test . ( is_wp_error( $ok ) ? ': ' . $ok->get_error_message() : '' ) );
	}
	++$checks;
}
function license_read( int $id ): array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE id=%d", $id ), ARRAY_A );
}
function license_deny( int $id, string $op, array $input, string $why ): void {
	global $scheduled;
	$before = license_read( $id );
	$count = count( $scheduled );
	$result = mm_academy_access_admin_operation( $id, $op, $input );
	license_check( is_wp_error( $result ) && $before === license_read( $id ) && count( $scheduled ) === $count, $why );
}
function license_link_input( string $id, string $key ): array {
	return array( 'confirmed_owner' => '1', 'remote_id' => $id, 'remote_key' => $key );
}

$scheduled = $requests = array();
$timeout = false;
$created = array( '_id' => str_repeat( 'd', 24 ), 'key' => str_repeat( 'e', 64 ) );
add_filter( 'pre_option_mm_academy_settings', static fn() => array( 'spot_api_key' => 'fixture-only', 'spot_test' => true ), 20 );
add_filter( 'pre_as_enqueue_async_action', static function ( $pre, $hook, $args ) use ( &$scheduled ) {
	if ( 'mm_academy_sync_license' === $hook ) { $scheduled[] = $args; }
	return 12345;
}, 10, 3 );
add_filter( 'pre_as_schedule_single_action', static fn() => 12346 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$requests, &$timeout, &$created ) {
	if ( ! str_starts_with( $url, 'https://panel.spotplayer.ir/license/edit/' ) ) { return new WP_Error( 'blocked' ); }
	$body = json_decode( $args['body'], true );
	$requests[] = array( 'url' => $url, 'body' => $body );
	if ( $timeout ) { return new WP_Error( 'timeout' ); }
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( isset( $body['course'] ) ? $created : array() ) );
}, 10, 3 );

$revoke = array( 'confirmed_revoked' => '1' );
$issue = array( 'confirmed_new' => '1' );
$retry = array( 'confirmed_absent' => '1' );
$manual = license_link_input( str_repeat( 'f', 24 ), str_repeat( 'a', 64 ) );
$policy = mm_academy_device_policy( 90102 );
$policy['included'] = 5;
$table = $desk_prefix . 'mm_licenses';
$wpdb->update( $table, array( 'policy_snapshot' => wp_json_encode( $policy ), 'lock_until' => time() + 90, 'lock_token' => 'worker' ), array( 'id' => 503 ) );
license_deny( 503, 'revoke-license', $revoke, 'Do not interrupt a concurrent worker' );
$wpdb->update( $table, array( 'lock_until' => 0, 'lock_token' => '' ), array( 'id' => 503 ) );
$original = license_read( 503 );
$sibling = license_read( 501 );
unset( $actor->allcaps['manage_woocommerce'] );
license_deny( 503, 'revoke-license', $revoke, 'Permission required for revocation' );
license_deny( 502, 'link', $manual, 'Permission required for manual entry' );
$actor->allcaps['manage_woocommerce'] = true;
license_deny( 501, 'revoke-license', $revoke, 'Open replacement requires reconciliation first' );
license_deny( 503, 'revoke-license', array(), 'Explicit panel confirmation required' );
license_deny( 503, 'issue-new', $issue, 'Cannot issue over an existing license' );
license_deny( 503, 'link', $manual, 'Cannot replace a live ID without revocation' );
license_deny( 507, 'issue-new', $issue, 'No new key for refunded rights' );
license_deny( 507, 'link', $manual, 'No manual key for refunded rights' );
license_deny( 502, 'retry-create', array(), 'Missing absence confirmation' );
license_deny( 502, 'retry', array(), 'Retry cannot bypass uncertain creation' );
license_deny( 502, 'issue-new', $issue, 'Issue cannot bypass uncertain creation' );
license_deny( 502, 'revoke-license', $revoke, 'No known remote license to revoke' );
license_deny( 502, 'revoke-right', array( 'right_id' => 601 ), 'Prevent revocation across scopes' );
license_deny( 502, 'link', array( 'confirmed_owner' => '' ) + $manual, 'Manual link requires ownership confirmation' );
license_deny( 502, 'link', license_link_input( 'bad', $manual['remote_key'] ), 'Reject malformed ID' );
license_deny( 502, 'link', license_link_input( $manual['remote_id'], 'short' ), 'Reject malformed key' );
license_deny( 502, 'link', license_link_input( $original['remote_id'], $manual['remote_key'] ), 'Reject another record’s ID' );
license_deny( 502, 'link', license_link_input( $manual['remote_id'], $original['license_key'] ), 'Reject another record’s key' );

license_check( mm_academy_access_admin_operation( 503, 'revoke-license', $revoke ), 'Revoke known key' );
$revoked = license_read( 503 );
license_check( 'revoked' === $revoked['state'] && '' === $revoked['remote_id'] && '' === $revoked['license_key'], 'Remove old credentials from current delivery' );
license_check( str_contains( $revoked['revoked_history'], $original['remote_id'] ) && ! str_contains( $revoked['revoked_history'], $original['license_key'] ), 'Track ID without raw key in history' );
license_check( array( 'part_503' ) === mm_academy_owned_sections( 900123, 90102, '' ), 'License revocation preserves the purchase' );
mm_academy_sync_license( 900123, 90102 );
license_check( ! $scheduled && ! $requests && $revoked === license_read( 503 ), 'Queued workers cannot reactivate a revoked key' );
license_deny( 503, 'revoke-license', $revoke, 'Repeated revocation' );
license_deny( 503, 'retry', array(), 'Ordinary retry on revoked key' );
license_deny( 503, 'retry-create', $retry, 'Retry-create on revoked key' );
license_deny( 503, 'issue-new', array(), 'Explicit replacement confirmation required' );
license_deny( 503, 'link', license_link_input( $original['remote_id'], $manual['remote_key'] ), 'Cannot reuse revoked ID' );
license_deny( 503, 'link', license_link_input( $manual['remote_id'], $original['license_key'] ), 'Cannot reuse revoked key' );
license_deny( 502, 'link', license_link_input( $original['remote_id'], $manual['remote_key'] ), 'Cannot move revoked ID to another student' );
license_deny( 502, 'link', license_link_input( $manual['remote_id'], $original['license_key'] ), 'Cannot move revoked key to another student' );

license_check( mm_academy_access_admin_operation( 503, 'issue-new', $issue ), 'Request a replacement key' );
license_check( array( array( 900123, 90102 ) ) === $scheduled && 'pending' === license_read( 503 )['state'], 'One job for the original purchase' );
license_deny( 503, 'issue-new', $issue, 'Double submit cannot schedule another creation' );
$timeout = true;
mm_academy_sync_license( 900123, 90102 );
mm_academy_sync_license( 900123, 90102 );
license_check( 1 === count( $requests ) && 'needs_review' === license_read( 503 )['state'], 'Uncertain replacement is never retried automatically' );
license_deny( 503, 'issue-new', $issue, 'Uncertain replacement requires review' );
license_check( mm_academy_access_admin_operation( 503, 'retry-create', $retry ), 'Confirmed absence after timeout' );
$timeout = false;
mm_academy_sync_license( 900123, 90102 );
mm_academy_sync_license( 900123, 90102 );
$active = license_read( 503 );
license_check( 2 === count( $requests ) && 'active' === $active['state'] && $created['_id'] === $active['remote_id'] && $created['key'] === $active['license_key'], 'Worker stores replacement exactly once' );
license_check( array( str_repeat( 'c', 24 ) => '0-2' ) === $requests[1]['body']['data']['limit'], 'Reissue uses the original purchase mapping' );
license_check( 5 === $requests[1]['body']['device']['p0'], 'Original allowance survives replacement' );
$email = get_userdata( 900123 )->user_email;
$watermark = $requests[1]['body']['watermark']['texts'][0]['text'];
license_check( $watermark !== $email && str_contains( $watermark, $email ), 'Replacement watermark differs from the original while retaining the owner' );
license_check( $requests[0]['body'] === $requests[1]['body'], 'Retries keep the same watermark and payload' );
license_check( $active['revoked_history'] === $revoked['revoked_history'], 'Issuance preserves revocation history' );
license_deny( 503, 'revoke-license', $revoke + array( 'revision' => mm_academy_license_revision( $original ) ), 'Stale form cannot revoke the replacement' );

license_check( mm_academy_access_admin_operation( 502, 'link', $manual ), 'Link existing license after uncertain creation' );
license_check( array( 900124, 90101, $part_b ) === end( $scheduled ), 'Only the selected component is queued' );
mm_academy_sync_license( 900124, 90101, $part_b );
$linked = license_read( 502 );
license_check( 'active' === $linked['state'] && $manual['remote_id'] === $linked['remote_id'] && $manual['remote_key'] === $linked['license_key'], 'Manual credential stored' );
license_check( $sibling === license_read( 501 ) && array( 'part_501' ) === mm_academy_owned_sections( 900124, 90101, $part_a ), 'Another component is unchanged' );
license_check( mm_academy_access_admin_operation( 502, 'revoke-license', $revoke ), 'Revoke just the linked component' );
$next = license_link_input( str_repeat( 'b', 24 ), str_repeat( 'c', 64 ) );
license_check( mm_academy_access_admin_operation( 502, 'link', $next ), 'Enter a new key manually after revocation' );
mm_academy_sync_license( 900124, 90101, $part_b );
license_check( $next['remote_key'] === license_read( 502 )['license_key'] && $sibling === license_read( 501 ), 'Scoped manual replacement' );
license_check( 4 === count( $requests ), 'One update for each manual link' );
foreach ( array_slice( $requests, 2 ) as $request ) {
	license_check( ! isset( $request['body']['course'] ) && in_array( basename( $request['url'] ), array( $manual['remote_id'], $next['remote_id'] ), true ), 'Manual links never create another license' );
}

$audit = $wpdb->get_col( $wpdb->prepare( "SELECT event_code FROM {$desk_prefix}mm_academy_events WHERE license_id=503 AND actor_id=%d ORDER BY id", $actor->ID ) );
license_check( array( 'revoke-license', 'issue-new', 'retry-create' ) === $audit, 'Operator audit trail contains only accepted actions' );

// A response that reuses the first ID must not re-enable it after a second revocation.
license_check( mm_academy_access_admin_operation( 503, 'revoke-license', $revoke ), 'Revoke the replacement too' );
license_check( mm_academy_access_admin_operation( 503, 'issue-new', $issue ), 'Request the next generation' );
$created = array( '_id' => $original['remote_id'], 'key' => str_repeat( '6', 64 ) );
mm_academy_sync_license( 900123, 90102 );
$review = license_read( 503 );
license_check( 'needs_review' === $review['state'] && ! $review['remote_id'] && ! $review['license_key'], 'API returned a previously revoked ID' );
license_check( 2 === count( mm_academy_revoked_history( $review ) ) && $watermark !== end( $requests )['body']['watermark']['texts'][0]['text'], 'Each replacement gets a distinct watermark and keeps full history' );
$cancelled = license_link_input( str_repeat( '9', 24 ), str_repeat( '8', 64 ) );
license_check( mm_academy_access_admin_operation( 503, 'revoke-license', $cancelled + $revoke ), 'Record an uncertain issuance found cancelled in the panel' );
license_check( 3 === count( mm_academy_revoked_history( license_read( 503 ) ) ), 'Cancelled remote key is archived too' );
license_deny( 503, 'link', $cancelled, 'Previously cancelled uncertain response cannot be activated' );

// Cancelling the last entitlement is still separate from cancelling a key.
license_check( mm_academy_access_admin_operation( 502, 'revoke-right', array( 'right_id' => 602 ) ), 'Cancel exactly one component right' );
mm_academy_sync_license( 900124, 90101, $part_b );
license_check( 'revocation_required' === license_read( 502 )['state'] && $sibling === license_read( 501 ), 'Only the cancelled scope needs panel action' );
license_check( mm_academy_access_admin_operation( 502, 'confirm-revoked', $revoke ), 'Legacy revocation confirmation after refund or cancellation' );
license_deny( 502, 'issue-new', $issue, 'Revoked rights cannot be reissued' );

// Submit a form from the real desk projection (which deliberately omits license_key).
ob_start();
mm_academy_admin_page();
$html = ob_get_clean();
license_check( ! str_contains( $html, $original['license_key'] ) && ! str_contains( $html, $cancelled['remote_key'] ), 'Desk projection omits archived secrets' );
preg_match_all( '~<form\b[^>]*>.*?</form>~s', $html, $forms );
$fields = array();
foreach ( $forms[0] as $form ) {
	if ( ! str_contains( $form, 'name="license_id" value="503"' ) || ! str_contains( $form, 'value="link"' ) ) { continue; }
	preg_match_all( '~<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"~', $form, $matches, PREG_SET_ORDER );
	foreach ( $matches as $match ) { $fields[ $match[1] ] = html_entity_decode( $match[2], ENT_QUOTES ); }
	break;
}
license_check( isset( $fields['_wpnonce'], $fields['_wp_http_referer'], $fields['revision'] ) && mm_academy_license_revision( license_read( 503 ) ) === $fields['revision'], 'Form has the expected nonce, referrer and current revision' );
final class LicenseRedirect extends RuntimeException {}
final class LicenseRejected extends RuntimeException {}
add_filter( 'wp_redirect', static function ( $url ) { throw new LicenseRedirect( $url ); } );
add_filter( 'wp_die_handler', static fn() => static function ( $message ) { throw new LicenseRejected( wp_strip_all_tags( $message ) ); } );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
$_GET = array();
$fresh = license_link_input( str_repeat( '4', 24 ), str_repeat( '5', 64 ) );
$_POST = $_REQUEST = wp_slash( $fields + $fresh + array( 'operation' => 'link' ) );
try {
	do_action( 'admin_post_mm_academy_access' );
	throw new RuntimeException( 'Missing admin post redirect' );
} catch ( LicenseRedirect $response ) {
	$url = $response->getMessage();
}
parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
license_check( '900123' === $query['student'] && 'licenses' === $query['section'] && '503' === $query['record'] && '1' === $query['saved'], 'Redirect returns to the same student and license' );
license_check( ! str_contains( $url, $fresh['remote_key'] ) && ! isset( $query['_wpnonce'] ) && ! isset( $query['revision'] ), 'No submitted credentials in redirect' );
$saved = license_read( 503 );
license_check( $fresh['remote_key'] === $saved['license_key'] && 'pending' === $saved['state'], 'Form submission stores the manual key' );
ob_start();
mm_academy_access_admin_card( $saved, true );
$card = ob_get_clean();
license_check( ! str_contains( $card, $fresh['remote_key'] ) && ! str_contains( $card, $cancelled['remote_key'] ), 'Full card omits current and archived keys' );
// The old nonce is still valid for its original revision, but must never authorise changing the new key.
$_POST = $_REQUEST = wp_slash( $fields + $revoke + array( 'operation' => 'revoke-license' ) );
try {
	do_action( 'admin_post_mm_academy_access' );
	throw new RuntimeException( 'Stale form accepted' );
} catch ( LicenseRejected $error ) {
	license_check( $saved === license_read( 503 ) && str_contains( $error->getMessage(), 'تغییر کرده' ), 'Desk rejects a stale form before it can affect the new key' );
}
// Recovery may only materialize the missing row. It must not issue, overwrite or grant.
$wpdb->order_itemmeta = $desk_prefix . 'woocommerce_order_itemmeta';
$queue_count = count( $scheduled );
$request_count = count( $requests );
$recovered = mm_academy_recover_license_record( 608 );
license_check( is_int( $recovered ) && $recovered > 0, 'Rebuild one missing record from an active entitlement' );
$record = license_read( $recovered );
license_check( 900121 === (int) $record['user_id'] && 90102 === (int) $record['course_id'] && 'needs_review' === $record['state'], 'Recover the original owner in review' );
mm_academy_sync_license( 900121, 90102 );
license_check( $queue_count === count( $scheduled ) && $request_count === count( $requests ), 'Recovery does not issue automatically' );
license_check( is_wp_error( mm_academy_recover_license_record( 608 ) ) && $record === license_read( $recovered ), 'Recovery refuses to overwrite an existing row' );
license_check( is_wp_error( mm_academy_recover_license_record( 602 ) ), 'Recovery rejects inactive purchase rights' );
license_check( 'link' === $query['result'], 'Manual link success is distinct from an issuance' );
add_filter( 'pre_option_mm_academy_settings', static fn() => array( 'replace_enabled' => true ), 30 );
add_filter( 'pre_wp_mail', static fn() => true );
$device_request = wp_generate_uuid4();
$wpdb->update( $table, array( 'lock_until' => time() + 90 ), array( 'id' => 503 ) );
license_check( is_wp_error( mm_academy_replacement_submit( 900123, 503, 1, 'fixture', $device_request ) ), 'Pending manual license cannot acquire a device request' );
$wpdb->update( $table, array( 'state' => 'active' ), array( 'id' => 503 ) );
license_check( is_wp_error( mm_academy_replacement_submit( 900123, 503, 1, 'fixture', $device_request ) ), 'No new device request while the active license is locked' );
$wpdb->update( $table, array( 'lock_until' => 0 ), array( 'id' => 503 ) );
$request = mm_academy_replacement_submit( 900123, 503, 1, 'fixture', $device_request );
license_check( is_int( $request ) && mm_academy_replacement_row( $request )['remote_id'] === $fresh['remote_id'], 'Device request uses the new ID when the lock clears' );
license_deny( 503, 'revoke-license', $revoke, 'Concurrent device request protects the new key' );
license_check( true === mm_academy_access_admin_operation( 503, 'revoke-right', array( 'right_id' => 603 ) ), 'Cancel the final right while a device request is open' );
mm_academy_sync_license( 900123, 90102 );
license_check( true === mm_academy_access_admin_operation( 503, 'confirm-revoked', $revoke ), 'The last-key revocation can still be recorded with no purchase left' );
license_check( 'revoked' === license_read( 503 )['state'] && 'new' === mm_academy_replacement_row( $request )['state'], 'Revocation does not mutate a device payment or request' );
echo "OK $checks license action integration checks\n";
