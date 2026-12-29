<?php
/** Read model for the student support desk. No license secrets or payment mutations. */
defined( 'ABSPATH' ) || exit;

/** Match the student, then show all of their activity even when only one course matched. */
function mm_academy_desk_search_sql( string $q ): string {
	global $wpdb;
	$digits = strtr( $q, array_combine(
		preg_split( '//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY ),
		str_split( '01234567890123456789' )
	) );
	$like = '%' . $wpdb->esc_like( $q ) . '%';
	$matches = array(
		$wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->users} u WHERE u.ID=s.user_id
				AND (u.display_name LIKE %s OR u.user_login LIKE %s OR u.user_email LIKE %s))",
			$like, $like, $like
		),
		$wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->usermeta} m WHERE m.user_id=s.user_id
				AND m.meta_key IN ('first_name','last_name','billing_first_name','billing_last_name') AND m.meta_value LIKE %s)",
			$like
		),
	);

	// Match the national number regardless of +98/0098/0, grouping or the script used in billing data.
	$number = preg_replace( '/[\s()\-\x{200c}-\x{200f}]/u', '', $digits );
	$number = preg_replace( '/^(?:\+98|0098|98|0)(?=9[0-9]{9}$)/', '', $number );
	if ( preg_match( '/^[0-9]{4,10}$/D', $number ) ) {
		$fa = preg_split( '//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY );
		$ar = preg_split( '//u', '٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY );
		$pattern = implode( '[[:space:]()-]*', array_map( static fn( $n ) => '[' . $n . $fa[$n] . $ar[$n] . ']', str_split( $number ) ) );
		$matches[] = $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->usermeta} m WHERE m.user_id=s.user_id
				AND m.meta_key IN ('_voiceweb_verified_phone','billing_phone') AND m.meta_value REGEXP %s)",
			$pattern
		);
	}

	// Each source has its own identifier space. A request can still exist without a license.
	$predicates = array(
		'mm_entitlements'        => array( $wpdb->prepare( 'r.section_title LIKE %s OR r.spot_course_id=%s', $like, $digits ) ),
		'mm_licenses'            => array( $wpdb->prepare( 'r.remote_id=%s OR r.spot_course_id=%s', $digits, $digits ) ),
		'mm_license_support'     => array(),
		'mm_activation_requests' => array(),
		'mm_device_replacements' => array( $wpdb->prepare( 'r.remote_id=%s', $digits ) ),
	);
	if ( preg_match( '/^[a-f0-9]{24}$/iD', $digits ) && mm_academy_license_history_ready() ) {
		$predicates['mm_licenses'][] = $wpdb->prepare( 'r.revoked_history LIKE %s', '%"remote_id":"' . strtolower( $digits ) . '"%' );
	}
	if ( preg_match( '/^#?([1-9][0-9]{0,17})$/D', $digits, $id ) ) {
		$matches[] = $wpdb->prepare( 's.user_id=%d', $id[1] );
		// WooCommerce may already have the order before the first entitlement is recorded.
		if ( current_user_can( 'edit_shop_orders' ) ) {
			$order = wc_get_order( (int) $id[1] );
			if ( $order instanceof WC_Order && $order->get_customer_id() ) {
				$matches[] = $wpdb->prepare( 's.user_id=%d', $order->get_customer_id() );
			}
		}
		$predicates['mm_entitlements'][] = $wpdb->prepare( 'r.order_id=%d OR r.order_item_id=%d', $id[1], $id[1] );
		$predicates['mm_activation_requests'][] = $wpdb->prepare( 'r.order_id=%d', $id[1] );
		$predicates['mm_device_replacements'][] = $wpdb->prepare( 'r.license_id=%d OR r.purchase_order_id=%d OR r.payment_order_id=%d', $id[1], $id[1], $id[1] );
		foreach ( array_keys( $predicates ) as $table ) {
			$predicates[$table][] = $wpdb->prepare( 'r.id=%d', $id[1] );
			if ( 'mm_device_replacements' !== $table ) { $predicates[$table][] = $wpdb->prepare( 'r.course_id=%d', $id[1] ); }
		}
	}
	foreach ( $predicates as $table => $clauses ) {
		$join = '';
		if ( 'mm_device_replacements' !== $table ) {
			$join = "LEFT JOIN {$wpdb->posts} p ON p.ID=r.course_id";
			$clauses[] = $wpdb->prepare( 'r.license_scope=%s OR p.post_title LIKE %s', $digits, $like );
			if ( 'mm_entitlements' === $table ) {
				$join .= " LEFT JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_item_id=r.order_item_id AND i.order_id=r.order_id AND i.order_item_type='line_item'";
				$clauses[] = $wpdb->prepare( 'i.order_item_name LIKE %s', $like );
			}
		}
		$matches[] = "EXISTS (SELECT 1 FROM {$wpdb->prefix}$table r $join WHERE r.user_id=s.user_id AND (" . implode( ' OR ', $clauses ) . '))';
	}
	return '(' . implode( ' OR ', $matches ) . ')';
}

/** Each branch is grouped first, so repeated sections, invoices and tickets cannot multiply counts. */
function mm_academy_desk_query( string $q, string $filter, int $page, int $limit, int $student = 0 ): array {
	global $wpdb;
	$counts = array_fill_keys( array( 'all', 'tickets', 'attention', 'devices', 'capacity', 'active' ), 0 );
	if ( $student > 0 ) { $q = ''; $filter = 'all'; $page = 1; }
	$q = trim( $q );
	$limit = min( 100, max( 1, $limit ) );
	$offset = ( min( 100000, max( 1, $page ) ) - 1 ) * $limit;
	$who = $student > 0 ? $wpdb->prepare( 'user_id=%d', $student ) : 'user_id>0';
	// Each metric is contributed by exactly one table. Fill other branches with zeroes by name.
	$sources = array(
		'mm_license_support' => array( 'tickets' => "SUM(state IN ('new','reviewing'))" ),
		'mm_licenses' => array(
			'licenses'  => 'COUNT(*)',
			'attention' => 'SUM(' . mm_academy_license_attention_sql( 'a' ) . ')',
			'active'    => "SUM(state='active')",
			'pending'   => "SUM(state IN ('pending','creating','syncing'))",
			'revoked'   => "SUM(state='revoked' AND NOT " . mm_academy_license_attention_sql( 'a' ) . ')',
			'inactive'  => "SUM(state='inactive')",
		),
		'mm_device_replacements' => array( 'devices' => "SUM(state NOT IN ('completed','rejected'))" ),
		'mm_activation_requests' => array( 'capacity' => "SUM(state IN ('pending','reserved','creating','refund_review'))" ),
		'mm_entitlements' => array(
			'courses' => "COUNT(DISTINCT CASE WHEN state='active' THEN course_id END)",
			// A single product can have multiple independently licensed parts, or one shared key.
			'missing' => "COUNT(DISTINCT CASE WHEN state='active' AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->prefix}mm_licenses l WHERE l.user_id=a.user_id
				AND l.course_id=a.course_id AND l.license_scope=a.license_scope
			) THEN CONCAT(course_id,':',license_scope) END)",
		),
	);
	$metrics = array_keys( array_merge( ...array_values( $sources ) ) );
	$parts = array();
	foreach ( $sources as $table => $expressions ) {
		$columns = array();
		foreach ( $metrics as $name ) { $columns[] = ( $expressions[$name] ?? '0' ) . " AS $name"; }
		$timestamp = 'mm_entitlements' === $table ? 'created_at' : 'updated_at';
		$parts[] = 'SELECT user_id, ' . implode( ', ', $columns ) . ", MAX($timestamp) AS updated_at
			FROM {$wpdb->prefix}$table a WHERE $who GROUP BY user_id";
	}
	// A full account directory is limited to the same operators as the support switch screen.
	if ( mm_academy_switch_operator( wp_get_current_user() ) ) {
		$empty = implode( ', ', array_fill( 0, count( $metrics ), '0' ) );
		$parts[] = $wpdb->prepare(
			"SELECT u.ID, $empty, u.user_registered
				FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id=u.ID
				WHERE $who AND m.meta_key=%s AND (m.meta_value LIKE %s OR m.meta_value LIKE %s)",
			$wpdb->get_blog_prefix() . 'capabilities', '%"customer"%', '%"subscriber"%'
		);
	}
	$union = implode( ' UNION ALL ', $parts );
	$sums = implode( ', ', array_map( static fn( $name ) => "SUM($name) AS $name", $metrics ) );
	$from = "FROM (
		SELECT user_id, $sums, MAX(updated_at) AS updated_at
		FROM ($union) activity GROUP BY user_id
	) s WHERE " . ( $q === '' ? '1=1' : mm_academy_desk_search_sql( $q ) );

	// Quick filters count students in the search result, not individual requests.
	$totals = $wpdb->get_row(
		"SELECT COUNT(*) AS total, SUM(tickets>0) AS tickets, SUM(attention+missing>0) AS attention,
			SUM(devices>0) AS devices, SUM(capacity>0) AS capacity, SUM(active>0) AS active $from",
		ARRAY_A
	);
	if ( $wpdb->last_error ) { return array( 'total' => 0, 'counts' => $counts, 'rows' => array(), 'error' => true ); }
	foreach ( $counts as $key => $_ ) { $counts[$key] = (int) ( $totals[ 'all' === $key ? 'total' : $key ] ?? 0 ); }
	if ( ! isset( $counts[$filter] ) ) { $filter = 'all'; }
	$result = array( 'total' => $counts[$filter], 'counts' => $counts, 'rows' => array() );
	if ( $offset >= $result['total'] ) { return $result; }

	$condition = 'all' === $filter ? '' : " AND s.$filter>0";
	if ( 'attention' === $filter ) { $condition = ' AND s.attention+s.missing>0'; }
	$sql = "SELECT s.* $from $condition
		ORDER BY (s.tickets+s.attention+s.missing+s.devices+s.capacity>0) DESC, s.updated_at DESC, s.user_id DESC ";
	$rows = $wpdb->get_results( $sql . $wpdb->prepare( 'LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A );
	if ( $wpdb->last_error ) { return $result + array( 'error' => true ); }
	$students = array();
	foreach ( (array) $rows as $row ) {
		$updated = $row['updated_at'];
		unset( $row['updated_at'] );
		$students[ (int) $row['user_id'] ] = array_map( 'intval', $row ) + array( 'updated_at' => (string) $updated, 'titles' => array() );
	}
	if ( ! $students ) { return $result; }
	$ids = array_keys( $students );
	cache_users( $ids );
	$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$titles = $wpdb->get_results( $wpdb->prepare(
		"SELECT e.user_id,e.course_id,COALESCE(NULLIF(i.order_item_name,''),NULLIF(p.post_title,''),r.section_title) AS post_title FROM (
			SELECT user_id,course_id,MAX(id) AS latest FROM {$wpdb->prefix}mm_entitlements
			WHERE state='active' AND user_id IN ($placeholders) GROUP BY user_id,course_id
		) e JOIN {$wpdb->prefix}mm_entitlements r ON r.id=e.latest
		LEFT JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_item_id=r.order_item_id AND i.order_id=r.order_id AND i.order_item_type='line_item'
		LEFT JOIN {$wpdb->posts} p ON p.ID=e.course_id ORDER BY e.latest DESC", $ids
	), ARRAY_A );
	if ( $wpdb->last_error ) { return $result + array( 'error' => true ); }
	foreach ( (array) $titles as $title ) {
		$id = (int) $title['user_id'];
		if ( count( $students[$id]['titles'] ) < 2 ) {
			$students[$id]['titles'][] = $title['post_title'] ?: '#' . (int) $title['course_id'];
		}
	}
	$result['rows'] = array_values( $students );
	return $result;
}
