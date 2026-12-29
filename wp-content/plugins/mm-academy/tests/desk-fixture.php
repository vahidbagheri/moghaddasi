<?php
/**
 * Render the support desk fragment in a disposable MySQL session. No login or HTTP.
 * php -d mysqli.default_port=10137 tests/desk-fixture.php 'page=mm-academy' admin
 * Role can be admin, manager, or none. Pass student after the role to render
 * the inline GET fragment. Students #900101–900124 include:
 * #900124 نازنین کریمی, 09000000124, two independent parts (#501, #502).
 * #900123 single-course access, #900122 no purchases, #900121 failed licence.
 */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit; }
$desk_role = $argv[2] ?? 'admin';
$desk_integration = 'integration' === ( $argv[3] ?? '' );
if ( ! in_array( $desk_role, array( 'admin', 'manager', 'none' ), true ) ) { exit( 1 ); }

define( 'WP_USE_THEMES', false );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'VOICEWEB_CACHE_DISABLED', true );
$_SERVER['HTTP_HOST'] = 'moghaddasi-main.local';
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=mm-academy';
$_COOKIE = $_GET = $_POST = $_REQUEST = array();

// Deny persistent writes even during bootstrap and shutdown. Allow only specific
// mutations on session tables after their CREATE TEMPORARY TABLE succeeded.
$desk_prefix = 'desk_' . bin2hex( random_bytes( 6 ) ) . '_';
$desk_seed = array();
$desk_temp = array();
$GLOBALS['wp_filter']['query'][PHP_INT_MAX][] = array(
	'function' => static function ( $sql ) use ( $desk_prefix, &$desk_seed, &$desk_temp, $desk_integration ) {
		if ( preg_match( '/^\s*(SELECT|SHOW|DESCRIBE)\b/i', $sql ) ) { return $sql; }
		if ( preg_match( '/^CREATE TEMPORARY TABLE `' . $desk_prefix . '[a-z0-9_]+` /', $sql ) ) { return $sql; }
		if ( preg_match( '/^INSERT INTO `([a-z0-9_]+)` /', $sql, $match ) && isset( $desk_seed[ $match[1] ] ) ) { return $sql; }
		if ( isset( $desk_seed[ $desk_prefix . 'mm_licenses' ] ) && "ALTER TABLE `{$desk_prefix}mm_licenses` ADD COLUMN revoked_history longtext NULL" === $sql ) { return $sql; }
		if ( $desk_integration && preg_match( '/^\s*(UPDATE|INSERT(?: IGNORE)? INTO|DELETE FROM)\s+`?' . $desk_prefix . '([a-z0-9_]+)`?\s/i', $sql, $match )
			&& isset( $desk_temp[ $desk_prefix . $match[2] ] ) ) {
			$allowed = array(
				'UPDATE' => array( 'mm_license_support', 'mm_licenses', 'mm_entitlements', 'posts', 'postmeta' ),
				'INSERT INTO' => array( 'mm_academy_events', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'postmeta' ),
				'INSERT IGNORE INTO' => array( 'mm_licenses', 'mm_entitlements', 'mm_device_replacements' ),
				'DELETE FROM' => array( 'posts', 'postmeta' ),
			);
			if ( in_array( $match[2], $allowed[ strtoupper( $match[1] ) ], true ) ) { return $sql; }
		}
		return '';
	},
	'accepted_args' => 1,
);
require dirname( __DIR__, 2 ) . '/voiceweb-auth/tests/isolate.php';
foreach ( array(
	'pre_option_woocommerce_logs_logging_enabled' => 'no',
	'pre_option_mm_academy_settings' => array(),
	'pre_option_active_plugins' => array( 'woocommerce/woocommerce.php', 'mm-academy/mm-academy.php' ),
	'enable_loading_object_cache_dropin' => false,
) as $desk_hook => $desk_value ) {
	$GLOBALS['wp_filter'][ $desk_hook ][10][] = array( 'function' => static fn() => $desk_value, 'accepted_args' => 0 );
}
ob_start();
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( ! in_array( DB_HOST, array( 'localhost', '127.0.0.1' ), true )
	|| wp_parse_url( home_url(), PHP_URL_HOST ) !== 'moghaddasi-main.local'
	|| ! function_exists( 'mm_academy_admin_page' ) || ! class_exists( 'WooCommerce' ) ) {
	throw new RuntimeException( 'Only the initialized local academy site is supported.' );
}
if ( ! $desk_integration ) {
	foreach ( array( 'support-desk-data', 'support-desk' ) as $module ) {
		require_once dirname( __DIR__ ) . '/includes/' . $module . '.php';
	}
}
global $wpdb;
$desk_source = $wpdb->prefix;
if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $desk_source ) ) { throw new RuntimeException( 'Unexpected table prefix.' ); }
$desk_core = array( 'users', 'usermeta', 'posts', 'postmeta' );
$desk_tables = array_merge( $desk_core, array(
	'mm_licenses', 'mm_entitlements', 'mm_license_support', 'mm_activation_requests',
	'mm_device_replacements', 'mm_academy_events', 'mm_support_switches',
	'wc_orders', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders_meta',
	'woocommerce_order_items', 'woocommerce_order_itemmeta',
) );
foreach ( $desk_tables as $table ) {
	$temp = $desk_prefix . $table;
	if ( false === $wpdb->query( "CREATE TEMPORARY TABLE `$temp` LIKE `$desk_source$table`" ) ) {
		throw new RuntimeException( 'Cannot create temporary table for ' . $table );
	}
	$desk_seed[ $temp ] = true;
}
$desk_temp = $desk_seed;
// Exercise the additive migration on an isolated copy even on older local installs.
if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$desk_prefix}mm_licenses` LIKE 'revoked_history'" )
	&& false === $wpdb->query( "ALTER TABLE `{$desk_prefix}mm_licenses` ADD COLUMN revoked_history longtext NULL" ) ) {
	throw new RuntimeException( 'Cannot prepare temporary revocation history.' );
}
$wpdb->prefix = $desk_prefix;
foreach ( $desk_core as $table ) { $wpdb->$table = $desk_prefix . $table; }
$put = static function ( string $name, array $row ) use ( $wpdb, $desk_prefix, &$desk_seed ) {
	$table = $desk_prefix . $name;
	if ( empty( $desk_seed[ $table ] ) || 1 !== $wpdb->insert( $table, $row ) ) {
		throw new RuntimeException( 'Could not seed ' . $name . ' in fixture.' );
	}
};

$names = array(
	'آرمان سلیمی', 'مریم محمدی', 'الناز رضایی', 'حمید آهنگری', 'فاطمه امینی', 'کیان نجفی',
	'هانیه نوروزی', 'مهسا احمدی', 'بردیا رحمانی', 'ندا تهرانی', 'شایان صدر', 'پریسا توکلی',
	'رضا میرزایی', 'علی بابایی', 'مهتاب نوری', 'نیما قنبری', 'بهاره کاویانی', 'سروش محمدی',
	'رها محمدپور', 'حامد حسینی', 'رویا رحمتی', 'آتنا ناصری', 'سینا پورعلی', 'نازنین کریمی',
);
foreach ( $names as $index => $name ) {
	$id = 900101 + $index;
	$login = 900124 === $id ? 'nazanin' : 'student' . $id;
	$phone = '09000000' . ( 101 + $index );
	$put( 'users', array(
		'ID' => $id, 'display_name' => $name, 'user_login' => $login, 'user_nicename' => $login,
		'user_email' => $login . '@example.test', 'user_registered' => sprintf( '2026-11-%02d 08:00:00', 1 + $index ),
	) );
	$role = 900122 === $id ? 'subscriber' : 'customer';
	$cap = serialize( array( $role => true ) );
	foreach ( array(
		$wpdb->get_blog_prefix() . 'capabilities' => $cap, $desk_prefix . 'capabilities' => $cap,
		'billing_phone' => $phone, '_voiceweb_verified_phone' => $phone,
	) as $key => $value ) {
		$put( 'usermeta', array( 'user_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) );
	}
}
$when = '2026-12-15 10:30:00';
foreach ( array( 90101 => 'دورهٔ جامع خودشناسی', 90102 => 'هنر گفت‌وگو', 90103 => 'معنای زندگی' ) as $id => $title ) {
	$put( 'posts', array(
		'ID' => $id, 'post_title' => $title, 'post_type' => 'product', 'post_status' => 'publish',
		'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '',
		'post_date' => $when, 'post_date_gmt' => $when, 'post_modified' => $when, 'post_modified_gmt' => $when,
	) );
	$put( 'postmeta', array( 'post_id' => $id, 'meta_key' => '_mm_academy_enabled', 'meta_value' => 'yes' ) );
}
$part_a = str_repeat( 'a', 24 );
$part_b = str_repeat( 'b', 24 );
$grants = array(
	array( 501, 900124, 90101, $part_a, 'بخش اول؛ شناخت هیجان‌ها', 'active' ),
	array( 502, 900124, 90101, $part_b, 'بخش دوم؛ رابطه با دیگران', 'needs_review' ),
	array( 503, 900123, 90102, '', 'شنیدن همدلانه', 'active' ),
	array( 504, 900121, 90103, '', 'انتخاب و مسئولیت', 'error' ),
	array( 505, 900120, 90102, '', 'پرسیدن و گوش دادن', 'pending' ),
	array( 506, 900119, 90103, '', 'انتخاب و مسئولیت', 'active' ),
	array( 507, 900118, 90103, '', 'انتخاب و مسئولیت', 'revoked' ),
);
foreach ( $grants as [ $lid, $student, $course, $scope, $part, $state ] ) {
	$order = 89700 + $lid;
	$active = 'active' === $state;
	$awaiting_reissue = ! $desk_integration && 507 === $lid;
	$put( 'mm_licenses', array(
		'id' => $lid, 'user_id' => $student, 'course_id' => $course, 'license_scope' => $scope,
		'remote_id' => $active ? sprintf( '%024d', $lid ) : '', 'license_key' => $active ? 'FIXTURE_PRIVATE_VALUE_' . sprintf( '%024d', $lid ) : '',
		'spot_course_id' => $active ? ( $scope ?: str_repeat( 'c', 24 ) ) : '',
		'state' => $state, 'updated_at' => $when,
		'revoked_history' => $awaiting_reissue ? wp_json_encode( array( array(
			'remote_id' => sprintf( '%024d', $lid ), 'key_hash' => hash( 'sha256', 'fixture-507' ), 'at' => $when, 'actor' => 900999,
		) ) ) : null,
		'last_error' => in_array( $state, array( 'needs_review', 'error' ), true ) ? 'پاسخ سرویس دریافت نشد.' : '',
	) );
	$put( 'mm_entitlements', array(
		'id' => $lid + 100, 'user_id' => $student, 'course_id' => $course, 'order_id' => $order,
		'order_item_id' => $lid + 1000, 'section_id' => 'part_' . $lid, 'section_title' => $part,
		'license_scope' => $scope, 'spot_course_id' => $scope ?: str_repeat( 'c', 24 ), 'spot_indices' => '0-2',
		'state' => 'revoked' === $state && ! $awaiting_reissue ? 'refunded' : 'active', 'created_at' => $when,
	) );
	$put( 'wc_orders', array(
		'id' => $order, 'type' => 'shop_order', 'status' => 'revoked' === $state ? 'wc-refunded' : 'wc-completed',
		'customer_id' => $student, 'currency' => 'IRR', 'total_amount' => 12000000,
		'date_created_gmt' => $when, 'date_updated_gmt' => $when,
	) );
}
$dates = array( 'created_at' => $when, 'updated_at' => $when );
foreach ( array( 701 => array( $part_a, 'reviewing' ), 702 => array( $part_b, 'new' ) ) as $id => [ $scope, $state ] ) {
	$put( 'mm_license_support', $dates + array(
		'id' => $id, 'user_id' => 900124, 'course_id' => 90101, 'license_scope' => $scope, 'state' => $state,
		'reason' => 701 === $id ? 'دوره روی گوشی باز نمی‌شود.' : 'لایسنس بخش دوم در حسابم نیست.', 'reply' => '',
	) );
}
foreach ( array( 801 => array( 900124, 501, 'new' ), 802 => array( 900119, 506, 'reviewing' ) ) as $id => [ $student, $lid, $state ] ) {
	$put( 'mm_device_replacements', $dates + array(
		'id' => $id, 'user_id' => $student, 'open_user' => $student, 'license_id' => $lid, 'purchase_order_id' => 89700 + $lid,
		'submission_key' => wp_generate_uuid4(), 'remote_id' => sprintf( '%024d', $lid ), 'quantity' => 1, 'free_units' => 1,
		'currency' => 'IRR', 'reason' => 'گوشی جدید خریده‌ام.', 'state' => $state,
	) );
}
foreach ( array( 901 => 'pending', 902 => 'paid' ) as $id => $state ) {
	$put( 'mm_activation_requests', $dates + array(
		'id' => $id, 'user_id' => 900124, 'course_id' => 90101, 'license_scope' => $part_a,
		'platform' => 'pending' === $state ? 'p4' : 'p1', 'state' => $state, 'order_id' => 90000 + $id,
	) );
}
$put( 'mm_academy_events', array(
	'license_id' => 501, 'event_code' => 'created', 'previous_state' => 'creating', 'new_state' => 'active', 'created_at' => $when,
) );
if ( $desk_integration ) {
	$put( 'mm_entitlements', array(
		'id' => 608, 'user_id' => 900121, 'course_id' => 90102, 'order_id' => 90204,
		'order_item_id' => 1510, 'section_id' => 'no_licence', 'section_title' => 'Missing license check',
		'spot_course_id' => str_repeat( 'd', 24 ), 'spot_indices' => '0-2',
		'state' => 'active', 'created_at' => $when,
	) );
	$put( 'wc_orders', array(
		'id' => 91222, 'type' => 'shop_order', 'status' => 'wc-pending', 'customer_id' => 900122, 'currency' => 'IRR',
		'date_created_gmt' => $when, 'date_updated_gmt' => $when,
	) );
	foreach ( range( 703, 711 ) as $id ) {
		$put( 'mm_license_support', $dates + array(
			'id' => $id, 'user_id' => 900124, 'course_id' => 90101, 'license_scope' => $part_a,
			'state' => 'closed', 'reason' => 'سابقهٔ رسیدگی', 'reply' => 'بسته شد.',
		) );
	}
}
$desk_seed = array();

// MySQL cannot open a temporary table twice in one SELECT. Reuse an identical
// session-private snapshot for each extra alias, including correlated subqueries.
add_filter( 'query', static function ( $sql ) use ( $desk_prefix, $wpdb ) {
	static $copies = array();
	if ( ! preg_match( '/^\s*SELECT\b/i', $sql ) ) { return $sql; }
	$seen = array();
	return preg_replace_callback( '/\b(FROM|JOIN)\s+`?(' . $desk_prefix . '[a-z0-9_]+)`?/i', static function ( $m ) use ( &$seen, &$copies, $wpdb ) {
		$table = $m[2];
		$seen[ $table ] = ( $seen[ $table ] ?? 0 ) + 1;
		if ( 1 === $seen[ $table ] ) { return $m[0]; }
		$copy = $table . '_copy' . $seen[ $table ];
		if ( ! isset( $copies[ $copy ] ) ) {
			$copies[ $copy ] = $wpdb->query( "CREATE TEMPORARY TABLE `$copy` AS SELECT * FROM `$table`" );
			if ( false === $copies[ $copy ] ) { throw new RuntimeException( 'Could not create session snapshot.' ); }
		}
		return $m[1] . ' `' . $copy . '`';
	}, $sql );
}, 20 );

// Exercise the real capability checks with an in-memory operator, never a login.
$actor = new WP_User( (object) array( 'ID' => 900999, 'display_name' => 'اپراتور آزمایشی', 'user_login' => 'operator' ) );
$actor->allcaps = array( 'read' => true );
if ( 'none' !== $desk_role ) { $actor->allcaps += array( 'manage_woocommerce' => true, 'edit_products' => true, 'list_users' => true, 'edit_shop_orders' => true ); }
if ( 'admin' === $desk_role ) { $actor->allcaps += array( 'manage_options' => true, 'edit_users' => true ); }
$GLOBALS['current_user'] = $actor;
parse_str( ltrim( $argv[1] ?? 'page=mm-academy', '?' ), $desk_query );
$_GET = $_REQUEST = wp_slash( $desk_query );
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $desk_query );
ob_end_clean();
if ( $desk_integration ) { return; }
ob_start( static function ( $html ) {
	if ( str_contains( $html, 'FIXTURE_PRIVATE_VALUE' ) ) { throw new RuntimeException( 'License value exposed.' ); }
	return $html;
} );
if ( 'student' === ( $argv[3] ?? '' ) ) {
	$_SERVER['HTTP_X_MM_DESK'] = 'student';
	do_action( 'load-toplevel_page_mm-academy' );
	throw new RuntimeException( 'Missing student handler.' );
}
mm_academy_admin_page();
