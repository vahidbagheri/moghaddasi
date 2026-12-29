<?php
/**
 * Per-course activation policy + paid, order-backed expansions.
 *
 * One SpotPlayer key belongs to one user/product/license scope. Device OS limits are not
 * different keys: $p0 is the total, p1..p6 restrict installations by OS.
 * Never grant additional device capacity before a verified Woo payment.
 */
defined( 'ABSPATH' ) || exit;

function mm_academy_requested_scope(): string {
    $raw = $_POST['license_scope'] ?? '';
    if ( ! is_string( $raw ) || ( $raw !== '' && ! preg_match( '/^[a-f0-9]{24}$/D', $raw ) ) ) { wp_die( 'شناسه دوره مستقل معتبر نیست.', '', array( 'response' => 400 ) ); }
    return $raw;
}

/** The same order line survives product deletion under HPOS and classic storage. */
function mm_academy_scoped_title( int $user_id, int $course_id, string $scope ): string {
    global $wpdb;
    $right = $wpdb->get_row( $wpdb->prepare(
        "SELECT e.section_title, i.order_item_name FROM {$wpdb->prefix}mm_entitlements e
        LEFT JOIN {$wpdb->prefix}woocommerce_order_items i
            ON i.order_item_id=e.order_item_id AND i.order_id=e.order_id AND i.order_item_type='line_item'
        WHERE e.user_id=%d AND e.course_id=%d AND e.license_scope=%s
        ORDER BY (e.state='active') DESC, e.id ASC LIMIT 1",
        $user_id, $course_id, $scope
    ), ARRAY_A );
    $title = trim( (string) ( $right['order_item_name'] ?? '' ) ) ?: get_the_title( $course_id );
    $part = trim( (string) ( $right['section_title'] ?? '' ) );
    if ( ! $title ) { return $part ?: 'دورهٔ #' . $course_id; }
    return $scope !== '' && $part !== $title ? $title . ' — ' . ( $part ?: $scope ) : $title;
}

function mm_academy_platforms(): array {
	return array(
		'p1' => 'ویندوز',
		'p2' => 'مک (macOS)',
		'p3' => 'لینوکس (Ubuntu)',
		'p4' => 'اندروید',
		'p5' => 'iOS',
		'p6' => 'نسخهٔ وب',
	);
}

/** Normalized, validated policy. Legacy courses receive safe defaults. */
function mm_academy_device_policy( int $course_id ): array {
	$stored = get_post_meta( $course_id, '_mm_license_policy', true );
	$stored = is_array( $stored ) ? $stored : array();
	$included = min( 99, max( 1, absint( $stored['included'] ?? 2 ) ) );
	$platforms = array();
	foreach ( mm_academy_platforms() as $key => $label ) {
		$default = in_array( $key, array( 'p1', 'p2', 'p3', 'p4' ), true ) ? 2 : 0;
		$platforms[$key] = min( 99, max( 0, (int) ( $stored['platforms'][$key] ?? $default ) ) );
	}
	foreach ( array( 'IRR', 'USD' ) as $currency ) {
		$key = 'price_' . strtolower( $currency );
		$raw = isset( $stored[$key] ) && is_scalar( $stored[$key] ) ? trim( (string) $stored[$key] ) : '';
		$minor = mm_academy_minor_units( $raw, $currency );
		$stored[$key] = ( $raw !== '' && null !== $minor ) ? mm_academy_decimal( $minor, $currency ) : '';
	}
	return array(
		'included' => $included,
		'platforms' => $platforms,
		'price_irr' => $stored['price_irr'],
		'price_usd' => $stored['price_usd'],
	);
}

// Pending licenses from older checkouts may have no snapshot yet. Preserve
// their last known allowance before WordPress removes the product metadata.
add_action( 'before_delete_post', static function ( $id, $post ) {
	if ( 'product' !== $post->post_type || '4' !== get_option( 'mm_academy_access_schema' ) || ! metadata_exists( 'post', $id, '_mm_license_policy' ) ) { return; }
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->prefix}mm_licenses SET policy_snapshot=%s
		WHERE course_id=%d AND (policy_snapshot IS NULL OR policy_snapshot='')",
		wp_json_encode( mm_academy_device_policy( $id ) ), $id
	) );
}, 10, 2 );

/** A policy is frozen at first entitlement; subsequent product edits do not silently reduce existing rights. */
function mm_academy_license_policy_snapshot( int $user_id, int $course_id, ?array $row = null ): array {
	global $wpdb;
	if ( null === $row ) {
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=''",
			$user_id, $course_id
		), ARRAY_A );
	}
	if ( is_array( $row ) && ! empty( $row['policy_snapshot'] ) ) {
		$value = json_decode( $row['policy_snapshot'], true );
		if ( is_array( $value ) && isset( $value['included'], $value['platforms'] ) ) {
			// Values were normalized at the time of writing. Price is not taken from the snapshot.
			$value['included'] = min( 99, max( 1, absint( $value['included'] ) ) );
			foreach ( mm_academy_platforms() as $key => $label ) {
				$value['platforms'][$key] = min( 99, max( 0, (int) ( $value['platforms'][$key] ?? 0 ) ) );
			}
			return $value;
		}
	}
	return mm_academy_device_policy( $course_id );
}

/** Paid expansion orders are the authority; the request table is a deduplication/audit layer. */
function mm_academy_paid_device_expansions( int $user_id, int $course_id, string $scope = '' ): array {
	global $wpdb;
	$counts = array_fill_keys( array_keys( mm_academy_platforms() ), 0 );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT platform, COUNT(*) AS quantity FROM {$wpdb->prefix}mm_activation_requests
		WHERE user_id=%d AND course_id=%d AND license_scope=%s AND state IN ('paid','refund_review') GROUP BY platform",
		$user_id, $course_id, $scope
	), ARRAY_A );
	foreach ( (array) $rows as $item ) {
		if ( isset( $counts[$item['platform']] ) ) { $counts[$item['platform']] = (int) $item['quantity']; }
	}
	return $counts;
}

/** Never claim to know which physical devices are activated: public API exposes quotas, not usage. */
function mm_academy_device_quota( int $user_id, int $course_id, ?array $license = null ): array {
    if ( null === $license ) {
        global $wpdb;
        $license = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=''", $user_id, $course_id ), ARRAY_A );
    }
	$policy = mm_academy_license_policy_snapshot( $user_id, $course_id, $license );
	$paid = mm_academy_paid_device_expansions( $user_id, $course_id, (string) ( $license['license_scope'] ?? '' ) );
	$devices = array( 'p0' => min( 99, $policy['included'] + array_sum( $paid ) ) );
	foreach ( mm_academy_platforms() as $key => $title ) {
		$base = (int) ( $policy['platforms'][$key] ?? 0 );
		$devices[$key] = $base ? min( 99, $base + $paid[$key] ) : 0;
	}
	return $devices;
}

/** Extend the original idempotency hash with device settings. */
function mm_academy_license_applied_hash( string $spot, string $indices, array $device ): string {
	return hash( 'sha256', wp_json_encode( array( 'spot' => $spot, 'limit' => $indices, 'device' => $device ) ) );
}

function mm_academy_activation_install(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$collate = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$wpdb->prefix}mm_activation_requests (
		id bigint unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint unsigned NOT NULL,
		course_id bigint unsigned NOT NULL,
		license_scope varchar(24) NOT NULL DEFAULT '',
		order_id bigint unsigned DEFAULT NULL,
		platform varchar(8) NOT NULL,
		state varchar(24) NOT NULL DEFAULT 'reserved',
		reservation_key varchar(160) DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY request_order (order_id),
		UNIQUE KEY open_request (reservation_key),
		KEY customer_course (user_id,course_id,state)
	) $collate;" );
	if ( $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_activation_requests LIKE 'license_scope'" ) === 'license_scope' ) { update_option( 'mm_academy_activation_schema', '3', false ); }
}
add_action( 'init', static function () {
	if ( get_option( 'mm_academy_activation_schema' ) !== '3' ) { mm_academy_activation_install(); }
}, 9 );

/** Add a policy panel to the existing native single-product editor. */
add_action( 'mm_academy_product_policy_fields', static function ( $course_id ) {
	$p = mm_academy_device_policy( (int) $course_id );
	echo '<section class="mm-admin-help mm-license-policy" style="padding:18px;margin:15px 0;border:1px solid #ccd0d4;border-radius:12px;background:#fff">';
	echo '<h3>سیاست لایسنس و دستگاه‌های اسپات‌پلیر</h3>';
	echo '<p>برای هر دانشجو در مدل سرفصل یک کلید، و در مدل مجموعه برای هر دوره مستقل یک کلید صادر می‌شود. تعداد زیر سقف مجموع دستگاه‌های قابل فعال‌سازی با همان کلید است. این تعداد با تعداد درخواست نمایش دوبارهٔ کد فرق دارد.</p>';
	echo '<p><label>دستگاه‌های شامل خرید <input type="number" name="mm_license_policy[included]" min="1" max="99" value="' . esc_attr( $p['included'] ) . '" style="width:80px"></label></p>';
	echo '<div class="mm-admin-section-fields"><strong class="mm-span-2">سقف پایه به تفکیک سیستم‌عامل (۰ = غیرفعال)</strong>';
	foreach ( mm_academy_platforms() as $platform => $label ) {
		echo '<label>' . esc_html( $label ) . '<input type="number" min="0" max="99" name="mm_license_policy[platforms][' . esc_attr( $platform ) . ']" value="' . esc_attr( $p['platforms'][$platform] ) . '"></label>';
	}
	echo '<label>هزینه هر دستگاه اضافه (ریال)<input type="text" name="mm_license_policy[price_irr]" dir="ltr" value="' . esc_attr( $p['price_irr'] ) . '" placeholder="مثلاً 400000"></label>';
	echo '<label>هزینه مستقل (دلار)<input type="text" name="mm_license_policy[price_usd]" dir="ltr" value="' . esc_attr( $p['price_usd'] ) . '" placeholder="مثلاً 4.00"></label>';
	echo '</div><p>قیمت خالی یا صفر: درخواست پولی دستگاه اضافه در همان ارز بسته می‌شود. هزینه فقط از سفارش تأییدشده اعمال می‌شود. حداکثر دستگاه در API اسپات‌پلیر ۹۹ است.</p>';
	echo '<p>تغییر این مقادیر برای خریداران جدید است؛ سهم اولیه مشتری قبلی در اولین صدور ذخیره می‌شود. قیمتِ خرید دستگاه اضافه در زمان درخواست از محصول خوانده می‌شود.</p>';
	echo '<input type="hidden" name="mm_license_policy_complete" value="1"></section>';
} );

add_filter( 'mm_academy_policy_validation_errors', static function ( $errors, $input ) {
	if ( '1' !== (string) ( $input['mm_license_policy_complete'] ?? '' ) ) {
		$errors[] = 'بخش سیاست لایسنس کامل به سرور نرسیده است؛ محصول ذخیره نشد.';
		return $errors;
	}
	$raw = is_array( $input['mm_license_policy'] ?? null ) ? $input['mm_license_policy'] : array();
	$count = filter_var( $raw['included'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 99 ) ) );
	if ( false === $count ) { $errors[] = 'سقف کل دستگاه‌های همراه دوره باید بین ۱ تا ۹۹ باشد.'; }
	foreach ( mm_academy_platforms() as $key => $label ) {
		$n = filter_var( $raw['platforms'][$key] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 99 ) ) );
		if ( false === $n ) { $errors[] = 'سقف دستگاه‌های ' . $label . ' معتبر نیست.'; }
	}
	foreach ( array( 'IRR','USD' ) as $currency ) {
		$value = isset( $raw['price_' . strtolower( $currency )] ) ? trim( (string) $raw['price_' . strtolower( $currency )] ) : '';
		if ( $value !== '' && null === mm_academy_minor_units( $value, $currency ) ) {
			$errors[] = 'قیمت دستگاه اضافه در ارز ' . $currency . ' معتبر نیست.';
		}
	}
	return $errors;
}, 10, 2 );

add_action( 'mm_academy_product_policy_save', static function ( $course_id, $input ) {
	$p = $input['mm_license_policy'];
	$policy = array(
		'included' => (int) $p['included'],
		'platforms' => array(),
	);
	foreach ( mm_academy_platforms() as $key => $title ) {
		$policy['platforms'][$key] = (int) $p['platforms'][$key];
	}
	foreach ( array( 'IRR','USD' ) as $currency ) {
		$key = 'price_' . strtolower( $currency );
		$raw = trim( (string) ( $p[$key] ?? '' ) );
		$minor = mm_academy_minor_units( $raw, $currency );
		$policy[$key] = $raw === '' || $minor === null ? '' : mm_academy_decimal( $minor, $currency );
	}
	update_post_meta( $course_id, '_mm_license_policy', $policy );
}, 10, 2 );

function mm_academy_render_device_policy( int $course_id ): void {
	wp_enqueue_style( 'mm-academy-account-style', MM_ACADEMY_URL . 'assets/account.css', array(), MM_ACADEMY_VERSION );
	if ( ! mm_academy_is_course( $course_id ) ) { return; }
	$p = mm_academy_device_policy( $course_id );
	echo '<div class="mm-device-policy" dir="rtl"><h3>لایسنس و دستگاه‌های مجاز</h3>';
	echo '<p>به ازای هر دوره مستقل خریداری‌شده یک کلید اختصاصی اسپات‌پلیر دریافت می‌کنید. فعال‌سازی هر کلید روی حداکثر <strong>' . esc_html( number_format_i18n( $p['included'] ) ) . ' دستگاه</strong> مجاز است.</p><div class="mm-device-tags">';
	foreach ( mm_academy_platforms() as $key => $title ) {
		if ( $p['platforms'][$key] > 0 ) { echo '<span>' . esc_html( $title ) . ' · ' . esc_html( number_format_i18n( $p['platforms'][$key] ) ) . '</span>'; }
	}
	echo '</div><p class="mm-device-notice">سقف هر سیستم‌عامل مستقل از سقف کل دستگاه‌هاست؛ حتی اگر جمع سهم سیستم‌عامل‌ها بیشتر باشد، سقف کل رعایت می‌شود. افزایش سقف پس از پرداخت از حساب کاربری انجام می‌شود.</p></div>';
}
function mm_academy_render_product_device_policy(): void {
	if ( is_product() ) { mm_academy_render_device_policy( get_the_ID() ); }
}
add_action( 'woocommerce_single_product_summary', 'mm_academy_render_product_device_policy', 32 );

/** Quote for one additional installation; trust only the server-side policy. */
function mm_academy_activation_quote( int $user_id, int $course_id, string $platform, string $currency, string $scope = '' ) {
	if ( ! $user_id || ! mm_academy_is_course( $course_id ) ||
		! isset( mm_academy_platforms()[$platform] ) || ! mm_academy_valid_currency( $currency ) || ( $scope !== '' && ! preg_match( '/^[a-f0-9]{24}$/D', $scope ) ) ) {
		return new WP_Error( 'invalid_activation', 'درخواست فعال‌سازی معتبر نیست.' );
	}
	if ( ! mm_academy_owned_sections( $user_id, $course_id, $scope ) ) {
		return new WP_Error( 'no_ownership', 'ابتدا باید به این دوره دسترسی خریداری‌شده داشته باشید.' );
	}
	global $wpdb;
	$license = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $course_id, $scope ), ARRAY_A );
	if ( ! $license || $license['state'] !== 'active' || empty( $license['remote_id'] ) || empty( $license['license_key'] ) ) {
		return new WP_Error( 'license_review', 'وضعیت فعلی لایسنس نیازمند بررسی پشتیبانی است.' );
	}
	$current = mm_academy_device_quota( $user_id, $course_id, $license );
	if ( function_exists( 'mm_academy_replacement_credits' ) ) {
		$credits = mm_academy_replacement_credits( $license, true );
		if ( ! $credits['valid'] ) { return new WP_Error( 'capacity', 'تاریخچه ظرفیت در دسترس نیست. دوباره تلاش کنید.' ); }
		$current = mm_academy_replacement_cumulative( $current, $credits['counts'] );
	}
	if ( (int) $current['p0'] >= 99 || (int) $current[$platform] >= 99 || (int) $current[$platform] === 0 ) {
		return new WP_Error( 'capacity', 'برای این سیستم‌عامل افزایش ظرفیت خودکار در دسترس نیست.' );
	}
	$p = mm_academy_device_policy( $course_id );
	$price = $p['price_' . strtolower( $currency )];
	$minor = $price === '' ? null : mm_academy_minor_units( $price, $currency );
	if ( null === $minor || $minor <= 0 ) {
		return new WP_Error( 'no_price', 'هزینهٔ فعال‌سازی اضافه در ارز انتخاب‌شده تنظیم نشده است.' );
	}
	return array( 'course_id' => $course_id, 'platform' => $platform, 'currency' => $currency,
		'minor' => $minor, 'amount' => mm_academy_decimal( $minor, $currency ),
		'quota' => $current, 'title' => mm_academy_scoped_title( $user_id, $course_id, $scope ), 'license_scope' => $scope );
}

/** The reservation key is atomic in SQL and prevents duplicate pending payment attempts. */
function mm_academy_activation_create_order( int $user_id, int $course_id, string $platform, string $currency, string $scope = '' ) {
    if ( get_option( 'mm_academy_access_schema' ) !== '4' || get_option( 'mm_academy_activation_schema' ) !== '3' ) { return new WP_Error( 'schema', 'ارتقای اطلاعات آموزشی کامل نشده است.' ); }
	$quote = mm_academy_activation_quote( $user_id, $course_id, $platform, $currency, $scope );
	if ( is_wp_error( $quote ) ) { return $quote; }
	global $wpdb;
	$table = $wpdb->prefix . 'mm_activation_requests';
	$reservation = 'mm-upgrade:' . $user_id . ':' . $course_id . ':' . $platform . ( $scope !== '' ? ':' . $scope : '' );
	$now = current_time( 'mysql', true );
	// If another request exists, use its payment link instead of creating a second invoice.
	$wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO $table (user_id,course_id,license_scope,order_id,platform,state,reservation_key,created_at,updated_at)
		VALUES (%d,%d,%s,NULL,%s,'reserved',%s,%s,%s)", $user_id, $course_id, $scope, $platform, $reservation, $now, $now
	) );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE reservation_key=%s", $reservation ), ARRAY_A );
	if ( ! $row ) { return new WP_Error( 'reservation', 'درخواست فعال‌سازی ثبت نشد. دوباره تلاش کنید.' ); }
	$existing_order = $row['order_id'] ? wc_get_order( $row['order_id'] ) : null;
	if ( $existing_order instanceof WC_Order ) {
		if ( $existing_order->needs_payment() ) {
			return array( 'order' => $existing_order, 'new' => false );
		}
		// Paid requests must first be reconciled via their own payment hook.
		return new WP_Error( 'request_review', 'درخواست قبلی در حال نهایی‌شدن است؛ وضعیت سفارش را بررسی کنید.' );
	}
	// A crash can leave a reservation. Do not steal a just-created reservation from another request.
	$created = strtotime( $row['created_at'] . ' UTC' ) ?: time();
	if ( time() - $created > 900 && ! $row['order_id'] ) {
        // A crash after claiming 'creating' must not block this customer forever.
        $wpdb->query( $wpdb->prepare(
            "UPDATE $table SET state='expired',reservation_key=NULL,updated_at=%s
             WHERE id=%d AND order_id IS NULL AND state IN ('reserved','creating')",
            $now, $row['id']
        ) );
		return new WP_Error( 'expired_reservation', 'درخواست قدیمی بدون فاکتور بسته شد؛ اکنون می‌توانید دوباره اقدام کنید.' );
	}
	// Only the request that inserted this row may create the order.
	// An update lease is claimed by atomically advancing reserved -> creating.
	$claimed = $wpdb->query( $wpdb->prepare(
		"UPDATE $table SET state='creating',updated_at=%s WHERE id=%d AND state='reserved' AND order_id IS NULL",
		$now, $row['id']
	) );
	if ( ! $claimed ) { return new WP_Error( 'request_busy', 'فاکتور فعال‌سازی در حال ایجاد است؛ صفحه را دوباره باز کنید.' ); }
	try {
		$order = wc_create_order( array( 'customer_id' => $user_id, 'created_via' => 'mm-academy-activation' ) );
		if ( is_wp_error( $order ) || ! $order ) { throw new RuntimeException( 'صدور فاکتور ووکامرس ناموفق بود.' ); }
		$order->set_currency( $currency );
		$order->set_created_via( 'mm-academy-activation' );
		$user = new WC_Customer( $user_id );
		$order->set_billing_first_name( $user->get_billing_first_name() ?: $user->get_first_name() );
		$order->set_billing_last_name( $user->get_billing_last_name() ?: $user->get_last_name() );
		$order->set_billing_email( $user->get_billing_email() ?: $user->get_email() );
		$order->set_billing_phone( $user->get_billing_phone() );
		$order->set_billing_country( $user->get_billing_country() );
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'فعال‌سازی یک دستگاه اضافه (' . mm_academy_platforms()[$platform] . ') – ' . $quote['title'] );
		$fee->set_tax_status( 'none' );
		$fee->set_amount( $quote['amount'] );
		$fee->set_total( $quote['amount'] );
		$order->add_item( $fee );
		$order->update_meta_data( '_mm_activation_upgrade', array(
			'request_id' => (int) $row['id'], 'course_id' => $course_id, 'platform' => $platform, 'license_scope' => $scope,
			'currency' => $currency, 'amount' => $quote['amount'], 'version' => 1,
		) );
		$order->calculate_totals( false );
		if ( (float) $order->get_total() <= 0 ) { throw new RuntimeException( 'مبلغ فاکتور فعال‌سازی باید مثبت باشد.' ); }
		$order->set_status( 'pending' );
		$order->save();
		$wpdb->update( $table, array( 'order_id' => $order->get_id(), 'state' => 'pending', 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $row['id'], 'state' => 'creating' ) );
		return array( 'order' => $order, 'new' => true );
	} catch ( Throwable $e ) {
		$wpdb->update( $table, array( 'state' => 'error', 'reservation_key' => null, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
		if ( isset( $order ) && $order instanceof WC_Order ) { $order->add_order_note( 'خطا در ساخت سفارش فعال‌سازی: ' . $e->getMessage() ); }
		return new WP_Error( 'activation_order', 'ایجاد فاکتور ناموفق بود؛ لطفاً پشتیبانی را مطلع کنید.' );
	}
}

/** Checked nonce, authenticated account and server-side quote only. */
add_action( 'admin_post_mm_academy_activation_upgrade', static function () {
	if ( ! is_user_logged_in() ) { auth_redirect(); }
	$user_id = get_current_user_id();
	$course_id = absint( $_POST['course_id'] ?? 0 );
	$scope = mm_academy_requested_scope();
	check_admin_referer( 'mm_upgrade_' . $course_id . ( $scope !== '' ? '_' . $scope : '' ) );
	$platform = sanitize_key( wp_unslash( $_POST['platform'] ?? '' ) );
	$currency = sanitize_key( wp_unslash( $_POST['currency'] ?? '' ) );
	$currency = strtoupper( $currency );
	$result = mm_academy_activation_create_order( $user_id, $course_id, $platform, $currency, $scope );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), 'درخواست فعال‌سازی', array( 'response' => 400, 'back_link' => true ) );
	}
	wp_safe_redirect( $result['order']->get_checkout_payment_url() );
	exit;
} );

/**
 * Complete webhook reconciliation. Never use a thank-you page or a client-side
 * callback as authority. Only the matching paid Woo order grants one slot.
 */
function mm_academy_activation_order_paid( int $order_id ): void {
    if ( get_option( 'mm_academy_activation_schema' ) !== '3' ) { return; }
	$order = wc_get_order( $order_id );
	if ( ! mm_academy_order_payment_confirmed( $order ) ) { return; }
	$data = $order->get_meta( '_mm_activation_upgrade', true );
	if ( ! is_array( $data ) || empty( $data['request_id'] ) ) { return; }
	$user_id = (int) $order->get_customer_id();
	$course_id = (int) ( $data['course_id'] ?? 0 );
	$platform = (string) ( $data['platform'] ?? '' );
	$scope = (string) ( $data['license_scope'] ?? '' );
	if ( ! $user_id || ! $course_id || ! isset( mm_academy_platforms()[$platform] ) ) { return; }
	global $wpdb;
	$table = $wpdb->prefix . 'mm_activation_requests';
	$changed = $wpdb->query( $wpdb->prepare(
		"UPDATE $table SET state='paid',reservation_key=NULL,updated_at=%s
		WHERE id=%d AND order_id=%d AND user_id=%d AND course_id=%d AND platform=%s AND license_scope=%s AND state='pending'",
		current_time( 'mysql', true ), (int) $data['request_id'], $order_id, $user_id, $course_id, $platform, $scope
	) );
	if ( $changed ) {
		$order->add_order_note( 'هزینهٔ فعال‌سازی دستگاه اضافه تأیید شد؛ افزایش سقف به اسپات‌پلیر ارسال می‌شود.' );
		mm_academy_access_queue( $user_id, $course_id, 0, $scope );
	}
}
add_action( 'woocommerce_payment_complete', 'mm_academy_activation_order_paid', 45 );
add_action( 'woocommerce_order_status_processing', 'mm_academy_activation_order_paid', 45 );
add_action( 'woocommerce_order_status_completed', 'mm_academy_activation_order_paid', 45 );

/** No silent rollback of an already-installed physical device after a refund. */
add_action( 'woocommerce_order_refunded', static function ( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) { return; }
	$data = $order->get_meta( '_mm_activation_upgrade', true );
	if ( ! is_array( $data ) || empty( $data['request_id'] ) ) { return; }
	global $wpdb;
	$fully = (float) $order->get_total_refunded() > 0 && (float) $order->get_remaining_refund_amount() <= 0;
	// Review a partial refund rather than treating it as one full device cancellation.
	$state = $fully ? 'refunded' : 'refund_review';
	$wpdb->update( $wpdb->prefix . 'mm_activation_requests',
		array( 'state' => $state, 'reservation_key' => null, 'updated_at' => current_time( 'mysql', true ) ),
		array( 'id' => absint( $data['request_id'] ), 'order_id' => $order_id )
	);
	if ( $fully ) {
		mm_academy_access_queue( (int) $order->get_customer_id(), (int) $data['course_id'], 0, (string) ( $data['license_scope'] ?? '' ) );
		$order->add_order_note( 'بازپرداخت دستگاه اضافه: کاهش سهمیه به صف رفت. حذف فعال‌سازی دستگاه قبلاً ثبت‌شده ممکن است نیازمند مداخله پشتیبانی اسپات‌پلیر باشد.' );
	} else {
		$order->add_order_note( 'بازپرداخت جزئی فعال‌سازی نیاز به بررسی دستی دارد.' );
	}
} );

/** Canceled unpaid invoice: release its reservation, let the user start over. */
function mm_academy_activation_release_unpaid_invoice( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order || $order->is_paid() ) { return; }
	$data = $order->get_meta( '_mm_activation_upgrade', true );
	if ( ! is_array( $data ) || empty( $data['request_id'] ) ) { return; }
	global $wpdb;
	$wpdb->update( $wpdb->prefix . 'mm_activation_requests',
		array( 'state' => 'canceled', 'reservation_key' => null, 'updated_at' => current_time( 'mysql', true ) ),
		array( 'id' => absint( $data['request_id'] ), 'order_id' => $order_id, 'state' => 'pending' ) );
}
add_action( 'woocommerce_order_status_cancelled', 'mm_academy_activation_release_unpaid_invoice', 20 );
add_action( 'woocommerce_order_status_failed', 'mm_academy_activation_release_unpaid_invoice', 20 );

/** A student support request never issues a duplicate key or grants new capacity. */
add_action( 'admin_post_mm_academy_license_again', static function () {
	if ( ! is_user_logged_in() ) { auth_redirect(); }
	$user_id = get_current_user_id();
	$course_id = absint( $_POST['course_id'] ?? 0 );
	$scope = mm_academy_requested_scope();
	check_admin_referer( 'mm_license_again_' . $course_id . ( $scope !== '' ? '_' . $scope : '' ) );
	if ( ! mm_academy_owned_sections( $user_id, $course_id, $scope ) ) { wp_die( 'این آموزش متعلق به حساب شما نیست.', '', array( 'response' => 403 ) ); }
	$result = mm_academy_support_submit( $user_id, $course_id, $scope, mm_academy_replacement_input( 'reason' ) );
	if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response'=>409, 'back_link'=>true ) ); }
	$note = 'درخواست بررسی لایسنس #' . $result . ' ثبت شد. در صورت وجود کلید معتبر، همان کلید قابل استفاده است؛ کلید جدید صادر نشد.';
	$redirect = wc_get_account_endpoint_url( 'my-courses' );
	wp_safe_redirect( add_query_arg( array( 'mm_course' => $course_id, 'mm_note' => rawurlencode( $note ) ), $redirect ) );
	exit;
} );

/** Shared by order details, the library and device management after ownership checks. */
function mm_academy_customer_key_visible( array $license ): bool {
    return ! empty( $license['license_key'] ) && in_array( $license['state'] ?? '', array(
        'active', 'pending', 'syncing', 'error', 'sync_rejected', 'needs_configuration',
    ), true );
}

/** A single platform-specific card displays the same key, plus exact quotas. */
function mm_academy_license_portal_card( array $license ): void {
    $user_id   = get_current_user_id();
    $course_id = absint( $license['course_id'] ?? 0 );
    if ( ! $user_id || ! $course_id || (int) $license['user_id'] !== $user_id ) { return; }
    $scope = (string) ( $license['license_scope'] ?? '' );
    $rights = mm_academy_owned_sections( $user_id, $course_id, $scope );
    if ( ! $rights ) { return; }

    $quota       = mm_academy_device_quota( $user_id, $course_id, $license );
    $currency    = mm_academy_currency();
    $policy      = mm_academy_device_policy( $course_id );
    $price       = $policy[ 'price_' . strtolower( $currency ) ] ?? '';
    $title       = mm_academy_scoped_title( $user_id, $course_id, $scope );
    $key         = (string) ( $license['license_key'] ?? '' );
    $is_ready    = mm_academy_customer_key_visible( $license );
    $is_revoked  = 'revoked' === $license['state'];
    $is_active   = $is_ready && (string) $license['state'] === 'active';
    $state_title = $is_active ? 'دسترسی فعال' : ( $is_ready ? 'در حال همگام‌سازی' : 'در انتظار صدور یا بررسی' );
    $state_class = $is_active ? 'active' : ( $is_ready ? 'pending' : 'review' );
    if ( $is_revoked ) { $state_title = 'لایسنس باطل شده است'; }
    if ( $is_ready && in_array( $license['state'], array( 'error', 'sync_rejected' ), true ) ) {
        $state_title = 'همگام‌سازی نیاز به بررسی دارد';
        $state_class = 'review';
    }
    $key_id      = 'mm-license-key-' . absint( $license['id'] ?? 0 );
    $published   = 'publish' === get_post_status( $course_id ) && mm_academy_is_course( $course_id );
    $course_link = $published ? get_permalink( $course_id ) : '';
    $thumbnail   = $published ? get_the_post_thumbnail( $course_id, 'thumbnail', array( 'class' => 'mm-license-card__cover', 'alt' => '', 'loading' => 'lazy' ) ) : '';
    $receipt     = is_order_received_page();
    ?>
    <article class="mm-license-card<?php echo $receipt ? ' mm-license-card--receipt' : ''; ?>" dir="rtl" aria-label="<?php echo esc_attr( 'دسترسی دوره ' . $title ); ?>">
        <div class="mm-license-card__head">
            <div class="mm-license-card__identity">
                <?php if ( $thumbnail ) : ?>
                    <?php echo $thumbnail; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <?php elseif ( ! $receipt ) : ?>
                    <div class="mm-license-card__cover mm-license-card__cover--fallback" aria-hidden="true">◈</div>
                <?php endif; ?>
                <div>
                    <?php if ( ! $receipt ) : ?><span class="mm-eyebrow">کتابخانهٔ آموزشی شما</span><?php endif; ?>
                    <h3><?php echo esc_html( $title ); ?></h3>
                    <?php if ( $course_link ) : ?>
                        <a class="mm-license-course-link" href="<?php echo esc_url( $course_link ); ?>">مشاهدهٔ سرفصل‌های دوره <span aria-hidden="true">←</span></a>
                    <?php else : ?>
                        <small>صفحهٔ دوره در دسترس نیست. اطلاعات خرید شما محفوظ است.</small>
                    <?php endif; ?>
                </div>
            </div>
            <strong class="mm-status mm-status-<?php echo esc_attr( $state_class ); ?>">
                <span class="mm-status__dot" aria-hidden="true"></span><?php echo esc_html( $state_title ); ?>
            </strong>
        </div>

        <div class="mm-license-metrics" aria-label="خلاصه دسترسی">
            <div class="mm-license-metric"><span><?php echo ! empty( $license['spot_courses'] ) || $scope !== '' ? 'دوره‌های مجموعه' : 'سرفصل‌های خریداری‌شده'; ?></span><strong><?php echo esc_html( number_format_i18n( count( $rights ) ) ); ?></strong></div>
            <div class="mm-license-metric"><span>سقف کل دستگاه‌ها</span><strong><?php echo esc_html( number_format_i18n( absint( $quota['p0'] ?? 0 ) ) ); ?></strong></div>
            <?php if ( ! $receipt ) : ?>
                <div class="mm-license-metric"><span>کلید اختصاصی دوره</span><strong><?php echo $is_ready ? 'آمادهٔ استفاده' : ( $is_revoked ? 'باطل شده' : 'در حال آماده‌سازی' ); ?></strong></div>
            <?php endif; ?>
        </div>

        <section class="mm-license-secret" aria-labelledby="<?php echo esc_attr( $key_id . '-title' ); ?>">
            <div class="mm-license-secret__heading">
                <div>
                    <h4 id="<?php echo esc_attr( $key_id . '-title' ); ?>">کلید ورود به اسپات‌پلیر</h4>
                    <?php if ( ! $is_revoked && ( ! $receipt || $is_ready ) ) : ?>
                        <p><?php echo ! empty( $license['spot_courses'] ) ? 'دوره‌های این مجموعه با همین کلید باز می‌شوند.' : 'این کلید برای همهٔ سیستم‌عامل‌های مجاز دوره قابل استفاده است.'; ?></p>
                    <?php endif; ?>
                </div>
                <?php if ( $is_ready && ! $receipt ) : ?><span class="mm-license-secret__tag">آمادهٔ کپی</span><?php endif; ?>
            </div>
            <?php if ( $is_ready ) : ?>
                <div class="mm-license-secret__code">
                    <label class="screen-reader-text" for="<?php echo esc_attr( $key_id ); ?>">کد لایسنس دوره <?php echo esc_html( $title ); ?></label>
                    <textarea id="<?php echo esc_attr( $key_id ); ?>" class="mm-license-key" rows="2" readonly dir="ltr" spellcheck="false"><?php echo esc_textarea( $key ); ?></textarea>
                    <button class="button mm-button-copy" type="button" data-mm-copy="<?php echo esc_attr( $key_id ); ?>" data-mm-copy-original="کپی لایسنس">کپی لایسنس</button>
                </div>
            <?php elseif ( $is_revoked ) : ?>
                <p class="mm-license-secret__waiting" role="status">کلید قبلی باطل شده است. خرید شما محفوظ است. برای دریافت کلید جدید درخواست بررسی لایسنس ثبت کنید.</p>
            <?php else : ?>
                <p class="mm-license-secret__waiting" role="status">سفارش ثبت شده است. پس از دریافت تأیید صدور یا پایان بررسی، کلید در همین قسمت نمایش داده می‌شود.</p>
            <?php endif; ?>
            <a class="mm-license-help-link" href="https://spotplayer.ir/" target="_blank" rel="noopener noreferrer">دانلود اسپات‌پلیر از وب‌سایت رسمی <span aria-hidden="true">↗</span></a>
        </section>

        <?php if ( $receipt ) : ?>
        <details class="mm-license-platforms">
            <summary class="mm-license-platforms__head">
                <span>سهمیه و مدیریت دستگاه‌ها</span>
            </summary>
        <?php else : ?>
        <section class="mm-license-platforms" aria-label="سیستم‌عامل‌ها و دستگاه‌های مجاز">
            <div class="mm-license-platforms__head">
                <div><h4>سهمیهٔ فعال‌سازی دستگاه‌ها</h4><p>سقف مجاز هر سیستم‌عامل را اینجا ببینید.</p></div>
                <span class="mm-license-total"><?php echo esc_html( number_format_i18n( absint( $quota['p0'] ?? 0 ) ) ); ?> دستگاه در مجموع</span>
            </div>
        <?php endif; ?>
            <div class="mm-license-platforms__body">
            <?php if ( function_exists( 'mm_academy_operations_ready' ) && mm_academy_operations_ready() ) : ?>
                <a class="mm-license-device-link" href="<?php echo esc_url( wc_get_account_endpoint_url( 'manage-devices' ) ); ?>">مدیریت دستگاه‌ها و درخواست تعویض</a>
            <?php endif; ?>
            <div class="mm-platform-grid">
                <?php
                $platform_codes = array( 'p1' => 'WIN', 'p2' => 'MAC', 'p3' => 'LIN', 'p4' => 'AND', 'p5' => 'IOS', 'p6' => 'WEB' );
                $has_platform = false;
                foreach ( mm_academy_platforms() as $platform => $name ) :
                    if ( absint( $quota[ $platform ] ?? 0 ) <= 0 ) { continue; }
                    $has_platform = true;
                    ?>
                    <div class="mm-platform">
                        <div class="mm-platform__heading"><span class="mm-platform__icon" aria-hidden="true"><?php echo esc_html( $platform_codes[ $platform ] ?? 'APP' ); ?></span><div><h5><?php echo esc_html( $name ); ?></h5><span>فعال‌سازی با کلید همین دوره</span></div></div>
                        <div class="mm-platform__quota"><span>سقف مجاز</span><strong><?php echo esc_html( number_format_i18n( absint( $quota[ $platform ] ) ) ); ?> دستگاه</strong></div>
                        <?php
                        if ( $published && $is_active && absint( $quota['p0'] ?? 0 ) < 99 && absint( $quota[ $platform ] ) < 99 ) :
                            $quote = mm_academy_activation_quote( $user_id, $course_id, $platform, $currency, $scope );
                            if ( ! is_wp_error( $quote ) ) :
                                ?>
                                <form class="mm-platform__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                    <input type="hidden" name="action" value="mm_academy_activation_upgrade">
                                    <input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
                                    <input type="hidden" name="license_scope" value="<?php echo esc_attr( $scope ); ?>">
                                    <input type="hidden" name="platform" value="<?php echo esc_attr( $platform ); ?>">
                                    <input type="hidden" name="currency" value="<?php echo esc_attr( $currency ); ?>">
                                    <?php wp_nonce_field( 'mm_upgrade_' . $course_id . ( $scope !== '' ? '_' . $scope : '' ) ); ?>
                                    <button class="button mm-platform__upgrade" type="submit">افزایش سهمیه <span><?php echo wp_kses_post( mm_academy_money( $price, $currency ) ); ?></span></button>
                                </form>
                            <?php else : ?>
                                <span class="mm-platform__unavailable">افزایش سهمیه فعلاً در دسترس نیست.</span>
                            <?php endif;
                        endif;
                        ?>
                    </div>
                <?php endforeach; ?>
                <?php if ( ! $has_platform ) : ?>
                    <p class="mm-device-notice">هنوز سهمیهٔ سیستم‌عاملی برای این دوره فعال نشده است.</p>
                <?php endif; ?>
            </div>
            <p class="mm-device-notice">این اعداد «سقف مجاز» هستند، نه شمار دستگاه‌های فعال‌شده. تعداد دستگاه‌های مصرف‌شده در این بخش از API عمومی اسپات‌پلیر قابل دریافت نیست.</p>
            </div>
        <?php if ( $receipt ) : ?>
        </details>
        <?php else : ?>
        </section>
        <?php endif; ?>

        <div class="mm-license-card__footer">
            <?php mm_academy_support_student_status( $license ); ?>
            <form method="post" class="mm-license-again" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="mm_academy_license_again">
                <input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
                                    <input type="hidden" name="license_scope" value="<?php echo esc_attr( $scope ); ?>">
                <?php wp_nonce_field( 'mm_license_again_' . $course_id . ( $scope !== '' ? '_' . $scope : '' ) ); ?>
                <label>شرح مشکل (اختیاری)<textarea name="reason" rows="2" maxlength="500" placeholder="مثلاً خطای فعال‌سازی؛ کلید لایسنس را وارد نکنید."></textarea></label>
                <button type="submit" class="button mm-license-recheck">ثبت درخواست بررسی لایسنس</button>
            </form>
            <details class="mm-license-help"><summary>راهنمای فعال‌سازی و دستگاه اضافه</summary>
                <ol>
                    <li>اسپات‌پلیر رسمی را روی سیستم‌عامل مجاز نصب کنید.</li>
                    <li>کلید بالا را کپی کرده و در برنامه وارد کنید.</li>
                    <li>برای دستگاه جدید، ابتدا سقف مجاز دوره و سهمیهٔ همان سیستم‌عامل را بررسی کنید.</li>
                    <li>اگر سهمیه کافی نیست، از «افزایش سهمیه» خرید انجام دهید؛ افزایش پس از تأیید پرداخت و همگام‌سازی اعمال می‌شود.</li>
                    <li>«درخواست بررسی» پرونده پشتیبانی ثبت می‌کند؛ کلید فعال همچنان در حساب شما موجود است. این درخواست کلید تازه یا ظرفیت دستگاه ایجاد نمی‌کند.</li>
                </ol>
            </details>
        </div>
    </article>
    <?php
}

/** Customer order pages: status and link, without disclosing keys to guests. */
add_action( 'woocommerce_order_details_after_order_table', static function ( $order ) {
	if ( ! $order instanceof WC_Order || ! is_user_logged_in() || (int) $order->get_customer_id() !== get_current_user_id() ) { return; }
	global $wpdb;
	$shown = array();
	foreach ( $order->get_items() as $item ) {
		$p = $item->get_meta( '_mm_purchase', true );
        if ( ! is_array( $p ) || empty( $p['course_id'] ) ) { continue; }
        if ( ! $order->is_paid() ) { echo '<p>لایسنس پس از تأیید پرداخت و صدور اسپات‌پلیر نمایش داده می‌شود.</p>'; continue; }
        $scopes = ( $p['delivery_mode'] ?? '' ) === 'bundle' && (int) ( $p['version'] ?? 0 ) === 3 ? array_unique( array_column( $p['sections'] ?? array(), 'spot_course_id' ) ) : array( '' );
        foreach ( $scopes as $scope ) {
            $index = $p['course_id'] . ':' . $scope;
            if ( isset( $shown[$index] ) ) { continue; }
            $shown[$index] = true;
            $lic = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s", get_current_user_id(), (int) $p['course_id'], $scope ), ARRAY_A );
            if ( $lic ) { mm_academy_license_portal_card( $lic ); }
            else { echo '<p>وضعیت صدور این دوره در آموزش‌های من قابل پیگیری است.</p>'; }
        }
	}
	$upgrade = $order->get_meta( '_mm_activation_upgrade', true );
	if ( is_array( $upgrade ) && ! empty( $upgrade['course_id'] ) ) {
        echo '<div class="mm-license-upgrade-status" dir="rtl"><h3>سفارش دستگاه اضافه</h3><p>' . ( $order->is_paid() ? 'پرداخت تأیید شده است؛ تغییر سهمیه در صف همگام‌سازی اسپات‌پلیر قرار می‌گیرد.' : 'سهمیه پس از پرداخت و تأیید سفارش افزایش می‌یابد.' ) . '</p></div>';
        $license = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s",
            get_current_user_id(), (int) $upgrade['course_id'], (string) ( $upgrade['license_scope'] ?? '' )
        ), ARRAY_A );
        if ( $order->is_paid() && $license ) {
            mm_academy_license_portal_card( $license );
        } else {
            echo '<a class="button" href="' . esc_url( wc_get_account_endpoint_url( 'my-courses' ) ) . '">آموزش‌های من و وضعیت لایسنس</a>';
        }
	}
}, 15 );

add_filter( 'woocommerce_my_account_my_orders_columns', static function ( $cols ) {
	$cols['mm_license'] = 'لایسنس / دسترسی';
	return $cols;
}, 90 );
add_action( 'woocommerce_my_account_my_orders_column_mm_license', static function ( $order ) {
	if ( ! $order instanceof WC_Order ) { return; }
	if ( (int) $order->get_customer_id() !== get_current_user_id() ) { return; }
    $has_course = false;
    foreach ( $order->get_items() as $item ) {
        if ( $item->get_meta( '_mm_purchase', true ) ) { $has_course = true; break; }
    }
    $upgrade = $order->get_meta( '_mm_activation_upgrade', true );
    if ( ! $upgrade && ! $has_course ) { echo '<span class="mm-order-access__badge">—</span>'; return; }
    echo '<span class="mm-order-access">';
    if ( $upgrade ) {
        echo $order->is_paid()
            ? '<span class="mm-order-access__badge">ارتقای دستگاه · پرداخت‌شده</span>'
            : '<span class="mm-order-access__badge mm-order-access__badge--pending">ارتقای دستگاه · منتظر پرداخت</span>';
    } else {
        echo $order->is_paid()
            ? '<span class="mm-order-access__badge">آموزش · پرداخت‌شده</span>'
            : '<span class="mm-order-access__badge mm-order-access__badge--pending">آموزش · منتظر پرداخت</span>';
    }
    if ( $order->is_paid() ) {
        echo '<a href="' . esc_url( wc_get_account_endpoint_url( 'my-courses' ) ) . '">مشاهده و مدیریت لایسنس</a>';
    } else {
        echo '<a href="' . esc_url( $order->get_view_order_url() ) . '">جزئیات سفارش</a>';
    }
    echo '</span>';
} );
