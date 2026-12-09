<?php
/** Durable, order-backed access and recoverable SpotPlayer synchronization. */
defined( 'ABSPATH' ) || exit;

function mm_academy_access_install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $collate = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE {$wpdb->prefix}mm_entitlements (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        user_id bigint unsigned NOT NULL,
        course_id bigint unsigned NOT NULL,
        order_id bigint unsigned NOT NULL,
        order_item_id bigint unsigned NOT NULL,
        section_id varchar(64) NOT NULL,
        license_scope varchar(24) NOT NULL DEFAULT '',
        section_title varchar(255) NOT NULL DEFAULT '',
        spot_course_id varchar(40) NOT NULL DEFAULT '',
        spot_indices text NOT NULL,
        bundle_manifest longtext NULL,
        state varchar(20) NOT NULL DEFAULT 'active',
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY purchased_section (order_item_id,section_id),
        KEY customer_course (user_id,course_id,state),
        KEY order_lookup (order_id)
    ) $collate;" );
    dbDelta( "CREATE TABLE {$wpdb->prefix}mm_licenses (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        user_id bigint unsigned NOT NULL,
        course_id bigint unsigned NOT NULL,
        spot_course_id varchar(40) NOT NULL DEFAULT '',
        spot_courses longtext NULL,
        license_scope varchar(24) NOT NULL DEFAULT '',
        remote_id varchar(40) NOT NULL DEFAULT '',
        license_key longtext NOT NULL,
        state varchar(32) NOT NULL DEFAULT 'pending',
        applied_hash varchar(64) NOT NULL DEFAULT '',
        last_error varchar(255) NOT NULL DEFAULT '',
        attempts int unsigned NOT NULL DEFAULT 0,
        lock_until bigint unsigned NOT NULL DEFAULT 0,
        lock_token varchar(64) NOT NULL DEFAULT '',
        updated_at datetime NOT NULL,
        policy_snapshot longtext NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY customer_course_scope (user_id,course_id,license_scope)
    ) $collate;" );
    // dbDelta is additive. Do not mark the upgrade complete until both columns exist.
    $entitlement_column = $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_entitlements LIKE 'bundle_manifest'" );
    $license_column = $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_licenses LIKE 'spot_courses'" );
    // Install the new unique key BEFORE removing the original product-wide key.
    $entitlement_scope = $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_entitlements LIKE 'license_scope'" );
    $license_scope = $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_licenses LIKE 'license_scope'" );
    $indexes = $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}mm_licenses WHERE Key_name='customer_course_scope'", ARRAY_A );
    $index_columns = array();
    foreach ( (array) $indexes as $index ) { if ( (int) $index['Non_unique'] === 0 ) { $index_columns[(int) $index['Seq_in_index']] = $index['Column_name']; } }
    ksort( $index_columns );
    if ( $entitlement_column !== 'bundle_manifest' || $license_column !== 'spot_courses' || $entitlement_scope !== 'license_scope' || $license_scope !== 'license_scope' || array_values( $index_columns ) !== array( 'user_id', 'course_id', 'license_scope' ) ) { return; }
    $old = $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}mm_licenses WHERE Key_name='customer_course'", ARRAY_A );
    if ( $old && false === $wpdb->query( "ALTER TABLE {$wpdb->prefix}mm_licenses DROP INDEX customer_course" ) ) { return; }
    if ( $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}mm_licenses WHERE Key_name='customer_course'", ARRAY_A ) ) { return; }
    update_option( 'mm_academy_access_schema', '4', false );
}

add_action( 'admin_notices', static function () {
    if ( current_user_can( 'manage_woocommerce' ) && ( get_option( 'mm_academy_access_schema' ) !== '4' || get_option( 'mm_academy_activation_schema' ) !== '3' ) ) { echo '<div class="notice notice-error"><p>آکادمی: ارتقای جداول نسخه ۱.۶ کامل نشده است. مجوز ALTER/CREATE پایگاه داده را بررسی کنید. فروش آموزش تا تکمیل ارتقا غیرفعال است.</p></div>'; }
} );

add_action( 'init', function () {
    if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { mm_academy_access_install(); }
    add_rewrite_endpoint( 'my-courses', EP_ROOT | EP_PAGES );
}, 8 );

function mm_academy_owned_sections( $user_id, $course_id, ?string $scope = null ) {
    if ( ! $user_id || ! $course_id ) { return array(); }
    global $wpdb;
    if ( null !== $scope ) {
        return $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT section_id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s", $user_id, $course_id, $scope ) );
    }
    return $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT section_id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active'", $user_id, $course_id ) );
}

/** Closed ranges only: adding future videos must never silently grant access. */
function mm_academy_access_indices( $expressions ) {
    $set = array();
    foreach ( $expressions as $expression ) {
        if ( ! is_string( $expression ) || trim( $expression ) === '' ) { return new WP_Error( 'missing_mapping', 'نگاشت محتوای سرفصل کامل نیست.' ); }
        foreach ( explode( ',', $expression ) as $part ) {
            if ( ! preg_match( '/^\s*(\d{1,5})(?:\s*-\s*(\d{1,5}))?\s*$/D', $part, $m ) ) { return new WP_Error( 'invalid_mapping', 'بازه محتوای اسپات‌پلیر معتبر نیست.' ); }
            $start = (int) $m[1]; $end = isset( $m[2] ) ? (int) $m[2] : $start;
            if ( $end < $start || $end - $start > 5000 ) { return new WP_Error( 'invalid_mapping', 'بازه محتوا خارج از محدوده است.' ); }
            for ( $i = $start; $i <= $end; $i++ ) { $set[ $i ] = true; }
            if ( count( $set ) > 5000 ) { return new WP_Error( 'mapping_too_large', 'تعداد محتواهای انتخابی بیش از حد مجاز است.' ); }
        }
    }
    $numbers = array_keys( $set ); sort( $numbers, SORT_NUMERIC );
    $ranges = array(); $start = null; $last = null;
    foreach ( $numbers as $number ) {
        if ( $start === null ) { $start = $last = $number; continue; }
        if ( $number === $last + 1 ) { $last = $number; continue; }
        $ranges[] = $start === $last ? (string) $start : $start . '-' . $last;
        $start = $last = $number;
    }
    if ( $start !== null ) { $ranges[] = $start === $last ? (string) $start : $start . '-' . $last; }
    return implode( ',', $ranges );
}

/** Reconstruct the entire paid package from immutable order rights, never the current product. */
function mm_academy_delivery_from_rights( array $rights ) {
    // New independent components have one immutable SpotPlayer course per license.
    $scopes = array_values( array_unique( array_map( static fn( $r ) => (string) ( $r['license_scope'] ?? '' ), $rights ) ) );
    if ( count( $scopes ) > 1 ) { return new WP_Error( 'mixed_delivery', 'حقوق متعلق به کلیدهای متفاوت هستند.' ); }
    $scope = $scopes[0] ?? '';
    if ( $scope !== '' ) {
        $unique = array();
        foreach ( $rights as $right ) {
            if ( ! empty( $right['bundle_manifest'] ) || $right['spot_course_id'] !== $scope || ! is_string( $right['spot_indices'] ?? null ) || $right['spot_indices'] === '' ) { return new WP_Error( 'invalid_mapping', 'نگاشت دوره مستقل معتبر نیست.' ); }
            $mapping = array( 'spot_course_id' => $scope, 'spot_indices' => $right['spot_indices'] );
            $id = (string) $right['section_id'];
            if ( isset( $unique[$id] ) && $unique[$id] !== $mapping ) { return new WP_Error( 'mixed_delivery', 'نگاشت دوره مستقل تغییر کرده است.' ); }
            $unique[$id] = $mapping;
        }
        $limits = mm_academy_bundle_limits( array_values( $unique ), 1 );
        if ( is_wp_error( $limits ) || count( $unique ) !== 1 ) { return new WP_Error( 'invalid_mapping', 'حقوق دوره مستقل سازگار نیست.' ); }
        return array( 'bundle' => false, 'limits' => $limits, 'courses' => array( $scope ) );
    }
    $bundle_rights = array_values( array_filter( $rights, static fn( $r ) => ! empty( $r['bundle_manifest'] ) ) );
    if ( $bundle_rights ) {
        if ( count( $bundle_rights ) !== count( $rights ) ) { return new WP_Error( 'mixed_delivery', 'روش فروش در حقوق ثبت‌شده یکسان نیست.' ); }
        $manifest = json_decode( $bundle_rights[0]['bundle_manifest'], true );
        if ( ! is_array( $manifest ) ) { return new WP_Error( 'invalid_bundle', 'ترکیب ثبت‌شده مجموعه معتبر نیست.' ); }
        $unique = array();
        foreach ( $rights as $right ) {
            if ( $right['bundle_manifest'] !== $bundle_rights[0]['bundle_manifest'] ) { return new WP_Error( 'mixed_bundle', 'ترکیب سفارش‌های مجموعه یکسان نیست.' ); }
            $id = (string) $right['section_id'];
            $mapping = array( 'spot_course_id' => $right['spot_course_id'], 'spot_indices' => $right['spot_indices'] );
            if ( isset( $unique[$id] ) && $unique[$id] !== $mapping ) { return new WP_Error( 'mixed_bundle', 'نگاشت پارت‌های مجموعه یکسان نیست.' ); }
            $unique[$id] = $mapping;
        }
        $limits = mm_academy_bundle_limits( array_values( $unique ) );
        if ( is_wp_error( $limits ) || $limits !== $manifest ) { return new WP_Error( 'incomplete_bundle', 'حقوق مجموعه ناقص یا تغییر کرده است؛ بررسی دستی لازم است.' ); }
        return array( 'bundle' => true, 'limits' => $limits, 'courses' => array_keys( $limits ) );
    }
    $courses = array_unique( array_column( $rights, 'spot_course_id' ) );
    $spot = count( $courses ) === 1 ? (string) reset( $courses ) : '';
    $indices = mm_academy_access_indices( array_column( $rights, 'spot_indices' ) );
    if ( ! preg_match( '/^[a-f0-9]{24}$/iD', $spot ) || is_wp_error( $indices ) || $indices === '' ) { return new WP_Error( 'invalid_mapping', 'شناسه دوره یا نگاشت دقیق محتوا در سفارش کامل نیست.' ); }
    return array( 'bundle' => false, 'limits' => array( $spot => $indices ), 'courses' => array( $spot ) );
}

function mm_academy_delivery_matches_license( array $row, array $delivery ): bool {
    if ( empty( $row['remote_id'] ) ) { return true; }
    if ( $delivery['bundle'] ) {
        return ! empty( $row['spot_courses'] ) && json_decode( $row['spot_courses'], true ) === $delivery['courses'];
    }
    return empty( $row['spot_courses'] ) && $row['spot_course_id'] === $delivery['courses'][0];
}

function mm_academy_access_queue( $user_id, $course_id, $delay = 0, string $scope = '' ) {
    $args = array( (int) $user_id, (int) $course_id );
    if ( $scope !== '' ) { $args[] = $scope; }
    if ( function_exists( 'as_schedule_single_action' ) ) {
        // The database lease and applied hash provide idempotency. A new action
        // must survive when a purchase arrives while another action is running.
        if ( $delay > 0 ) { as_schedule_single_action( time() + $delay, 'mm_academy_sync_license', $args, 'mm-academy', false ); }
        else { as_enqueue_async_action( 'mm_academy_sync_license', $args, 'mm-academy', false ); }
    } elseif ( ! wp_next_scheduled( 'mm_academy_sync_license', $args ) ) {
        wp_schedule_single_event( time() + max( 1, $delay ), 'mm_academy_sync_license', $args );
    }
}

/** Replayed gateway notifications cannot recreate or alter a recorded purchase. */
function mm_academy_reconcile_order( $order_id ) {
    $order = wc_get_order( $order_id );
    if ( ! $order ) { return; }
    global $wpdb;
    $user_id = (int) $order->get_customer_id();
    $changed = array();
    $fully_refunded = (float) $order->get_total_refunded() > 0 && (float) $order->get_remaining_refund_amount() <= 0;
    foreach ( $order->get_items() as $item_id => $item ) {
        $purchase = $item->get_meta( '_mm_purchase', true );
        if ( ! is_array( $purchase ) || empty( $purchase['sections'] ) || empty( $purchase['course_id'] ) ) { continue; }
        if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { $order->add_order_note( 'ارتقای جداول آکادمی تکمیل نشده است؛ بعد از رفع خطا، تطبیق سفارش لازم است.' ); return; }
        $course_id = (int) $purchase['course_id'];
        $bundle = ( $purchase['delivery_mode'] ?? '' ) === 'bundle';
        $manifest = '';
        $independent = $bundle && (int) ( $purchase['version'] ?? 0 ) === 3;
        if ( $bundle ) {
            if ( ! in_array( (int) ( $purchase['version'] ?? 0 ), array( 2, 3 ), true ) ) { $order->add_order_note( 'نسخه سفارش مجموعه معتبر نیست؛ صدور انجام نشد.' ); continue; }
            $limits = mm_academy_bundle_snapshot_limits( $purchase['sections'], $independent ? 1 : 2 );
            if ( is_wp_error( $limits ) || ! in_array( $purchase['mode'] ?? '', $independent ? array( 'full', 'selected' ) : array( 'full' ), true ) ) { $order->add_order_note( 'نگاشت مجموعه در سفارش معتبر نیست؛ صدور انجام نشد.' ); continue; }
            if ( ! $independent ) { $manifest = wp_json_encode( $limits ); }
        }
        $line_refunded = abs( (float) $order->get_qty_refunded_for_item( $item_id ) ) >= (float) $item->get_quantity();
        $eligible = $order->is_paid() && ! $fully_refunded && ! $line_refunded;
        if ( ! $user_id ) { $order->add_order_note( 'فعال‌سازی دوره نیازمند انتساب سفارش به حساب کاربری است.' ); continue; }
        // An older pending shared-key purchase and a newer independent-key purchase
        // must never both grant overlapping rights. Such paid overlaps need staff review.
        if ( $bundle && $eligible ) {
            $other = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope " . ( $independent ? "= ''" : "<> ''" ) . " LIMIT 1", $user_id, $course_id ) );
            if ( $other ) { $order->add_order_note( 'تداخل خرید جدید با سفارش قبلی دارای مدل لایسنس متفاوت؛ پرداخت نیاز به بررسی و تطبیق دستی دارد.' ); continue; }
        }
        foreach ( $purchase['sections'] as $section ) {
            if ( empty( $section['id'] ) ) { continue; }
            $scope = $independent ? strtolower( $section['spot_course_id'] ) : '';
            if ( $eligible ) {
                if ( $independent ) {
                    $duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND license_scope=%s AND order_item_id<>%d AND state='active' LIMIT 1", $user_id, $course_id, $scope, $item_id ) );
                    $inserted = $wpdb->query( $wpdb->prepare(
                        "INSERT IGNORE INTO {$wpdb->prefix}mm_entitlements (user_id,course_id,order_id,order_item_id,section_id,section_title,spot_course_id,spot_indices,license_scope,state,created_at) VALUES (%d,%d,%d,%d,%s,%s,%s,%s,%s,'active',%s)",
                        $user_id, $course_id, $order->get_id(), $item_id, $section['id'], $section['title'] ?? '', $scope, $section['spot_indices'], $scope, current_time( 'mysql', true )
                    ) );
                    if ( $inserted && $duplicate ) { $order->add_order_note( 'هشدار: این دوره در سفارش دیگری نیز پرداخت شده است؛ کلید جدید تکراری صادر نمی‌شود. مبلغ تکراری نیازمند بررسی و بازپرداخت است.' ); }
                } elseif ( $bundle ) {
                    $wpdb->query( $wpdb->prepare(
                        "INSERT IGNORE INTO {$wpdb->prefix}mm_entitlements (user_id,course_id,order_id,order_item_id,section_id,section_title,spot_course_id,spot_indices,bundle_manifest,state,created_at) VALUES (%d,%d,%d,%d,%s,%s,%s,%s,%s,'active',%s)",
                        $user_id, $course_id, $order->get_id(), $item_id, $section['id'], $section['title'] ?? '', $section['spot_course_id'], $section['spot_indices'] ?? '', $manifest, current_time( 'mysql', true )
                    ) );
                } else {
                    $wpdb->query( $wpdb->prepare(
                        "INSERT IGNORE INTO {$wpdb->prefix}mm_entitlements (user_id,course_id,order_id,order_item_id,section_id,section_title,spot_course_id,spot_indices,state,created_at) VALUES (%d,%d,%d,%d,%s,%s,%s,%s,'active',%s)",
                        $user_id, $course_id, $order->get_id(), $item_id, $section['id'], $section['title'] ?? '', $purchase['spot_course_id'] ?? '', $section['spot_indices'] ?? '', current_time( 'mysql', true )
                    ) );
                }
            } else {
                $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mm_entitlements SET state='refunded' WHERE order_item_id=%d AND section_id=%s AND state='active'", $item_id, $section['id'] ) );
            }
            $changed[ $course_id ][ $scope ] = true;
        }
    }
    foreach ( $changed as $course_id => $scopes ) {
        foreach ( array_keys( $scopes ) as $scope ) {
            $scope = (string) $scope;
            $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}mm_licenses (user_id,course_id,license_scope,license_key,updated_at) VALUES (%d,%d,%s,'',%s)", $user_id, $course_id, $scope, current_time( 'mysql', true ) ) );
            mm_academy_access_queue( $user_id, $course_id, 0, $scope );
        }
    }
}
add_action( 'mm_academy_paid_order', 'mm_academy_reconcile_order', 10 );
add_action( 'woocommerce_order_refunded', 'mm_academy_reconcile_order', 10 );
add_action( 'woocommerce_order_status_cancelled', 'mm_academy_reconcile_order', 10 );
add_action( 'woocommerce_order_status_failed', 'mm_academy_reconcile_order', 10 );

function mm_academy_spot_request( $remote_id, $body ) {
    $settings = (array) get_option( 'mm_academy_settings', array() );
    $key = defined( 'MM_SPOTPLAYER_API_KEY' ) ? MM_SPOTPLAYER_API_KEY : ( $settings['spot_api_key'] ?? '' );
    if ( ! $key ) { return new WP_Error( 'configuration', 'کلید اتصال اسپات‌پلیر ثبت نشده است.' ); }
    $url = 'https://panel.spotplayer.ir/license/edit/' . ( $remote_id ? rawurlencode( $remote_id ) : '' );
    $response = wp_remote_post( $url, array(
        'timeout' => 20, 'redirection' => 0, 'sslverify' => true,
        'headers' => array( 'Content-Type' => 'application/json', '$API' => $key, '$LEVEL' => '-1' ),
        'body' => wp_json_encode( $body ), 'data_format' => 'body', 'limit_response_size' => 65536,
    ) );
    if ( is_wp_error( $response ) ) { return new WP_Error( 'uncertain', 'پاسخ اتصال دریافت نشد؛ قبل از ایجاد مجدد، پنل اسپات‌پلیر بررسی شود.' ); }
    $status = wp_remote_retrieve_response_code( $response );
    $data = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $status >= 500 || ! is_array( $data ) ) { return new WP_Error( 'uncertain', 'نتیجه درخواست مشخص نیست؛ بررسی پنل لازم است.' ); }
    if ( $status < 200 || $status >= 300 || ! empty( $data['ex'] ) ) { return new WP_Error( 'rejected', 'درخواست توسط اسپات‌پلیر پذیرفته نشد. تنظیمات و پنل را بررسی کنید.' ); }
    if ( ! $remote_id && ( empty( $data['_id'] ) || empty( $data['key'] ) ) ) { return new WP_Error( 'uncertain', 'پاسخ صدور کامل نیست؛ تطبیق لایسنس لازم است.' ); }
    if ( ! $remote_id && ( ! preg_match( '/^[a-f0-9]{24}$/iD', (string) $data['_id'] ) || ! is_string( $data['key'] ) || strlen( $data['key'] ) > 10000 ) ) { return new WP_Error( 'uncertain', 'ساختار پاسخ صدور نیازمند بررسی است.' ); }
    return $data;
}

function mm_academy_sync_license( $user_id, $course_id, string $scope = '' ) {
    if ( get_option( 'mm_academy_access_schema' ) !== '4' || get_option( 'mm_academy_activation_schema' ) !== '3' || ( $scope !== '' && ! preg_match( '/^[a-f0-9]{24}$/D', $scope ) ) ) { return; }
    global $wpdb;
    $table = $wpdb->prefix . 'mm_licenses';
    $token = wp_generate_uuid4(); $now = time();
    $locked = $wpdb->query( $wpdb->prepare( "UPDATE $table SET lock_until=%d,lock_token=%s WHERE user_id=%d AND course_id=%d AND license_scope=%s AND lock_until<%d", $now + 90, $token, $user_id, $course_id, $scope, $now ) );
    if ( ! $locked ) {
        if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $course_id, $scope ) ) ) { mm_academy_access_queue( $user_id, $course_id, 120, $scope ); }
        return;
    }
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $course_id, $scope ), ARRAY_A );
    $set = static function ( $data ) use ( $wpdb, $table, $row, $token ) {
        $data['updated_at'] = current_time( 'mysql', true );
        $wpdb->update( $table, $data, array( 'id' => $row['id'], 'lock_token' => $token ) );
    };
    try {
        if ( in_array( $row['state'], array( 'creating', 'needs_review' ), true ) ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'صدور قبلی نتیجه قطعی ندارد؛ لایسنس موجود را پیوند دهید یا عدم صدور را در پنل تأیید کنید.' ) ); return;
        }
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s ORDER BY section_id,id", $user_id, $course_id, $scope ), ARRAY_A );
        if ( ! $rights ) {
            if ( $row['state'] === 'revoked' ) { return; }
            $set( array( 'state' => $row['remote_id'] ? 'revocation_required' : 'inactive', 'last_error' => $row['remote_id'] ? 'تمام حقوق لغو شده‌اند؛ لایسنس در پنل اسپات‌پلیر لغو شود. زمان اثر تابع تنظیم آفلاین است.' : '' ) ); return;
        }
        if ( in_array( $row['state'], array( 'revocation_required', 'revoked' ), true ) ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'پس از لغو کامل، فعال‌سازی مجدد باید با پنل تطبیق داده شود.' ) ); return;
        }
        if ( $scope !== '' || ! empty( $rights[0]['bundle_manifest'] ) ) {
            $other = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope " . ( $scope !== '' ? "= ''" : "<> ''" ) . " LIMIT 1", $user_id, $course_id ) );
            if ( $other ) { $set( array( 'state' => 'needs_review', 'last_error' => 'تداخل خریدهای مشترک و مستقل؛ تطبیق دستی لازم است.' ) ); return; }
        }
        $delivery = mm_academy_delivery_from_rights( $rights );
        if ( is_wp_error( $delivery ) ) {
            $set( array( 'state' => $row['remote_id'] ? 'needs_review' : 'needs_configuration', 'last_error' => $delivery->get_error_message() ) ); return;
        }
        if ( ! mm_academy_delivery_matches_license( $row, $delivery ) ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'ترکیب دوره‌های اسپات‌پلیر با لایسنس قبلی مطابقت ندارد.' ) ); return;
        }
        $spot = $delivery['courses'][0];
        $indices = $delivery['limits'][$spot];
        // A locked, per-owner snapshot preserves original device allowances after product edits.
        if ( empty( $row['policy_snapshot'] ) ) {
            $snapshot = mm_academy_device_policy( (int) $course_id );
            $saved = wp_json_encode( $snapshot );
            $set( array( 'policy_snapshot' => $saved ) );
            $row['policy_snapshot'] = $saved;
        }
        $device = mm_academy_device_quota( (int) $user_id, (int) $course_id, $row );
        $hash = $delivery['bundle'] ? hash( 'sha256', wp_json_encode( array( 'bundle' => $delivery['limits'], 'device' => $device ) ) ) : mm_academy_license_applied_hash( $spot, $indices, $device );
        if ( $hash === $row['applied_hash'] && $row['remote_id'] ) { $set( array( 'state' => 'active', 'last_error' => '' ) ); return; }
        $settings = (array) get_option( 'mm_academy_settings', array() );
        if ( ! ( defined( 'MM_SPOTPLAYER_API_KEY' ) ? MM_SPOTPLAYER_API_KEY : ( $settings['spot_api_key'] ?? '' ) ) ) {
            $set( array( 'state' => 'needs_configuration', 'last_error' => 'کلید API اسپات‌پلیر در تنظیمات ثبت نشده است.' ) ); return;
        }
        $body = array( 'data' => array( 'limit' => $delivery['limits'] ), 'device' => $device );
        if ( ! $row['remote_id'] ) {
            $user = get_userdata( $user_id );
            if ( ! $user ) { $set( array( 'state' => 'needs_review', 'last_error' => 'حساب مالک لایسنس در دسترس نیست.' ) ); return; }
            $body += array(
                'course' => $delivery['courses'], 'name' => 'MM ' . $user_id . ' / ' . $course_id . ( $scope !== '' ? ' / ' . $scope : '' ),
                'payload' => 'mm-user-' . $user_id . '-course-' . $course_id . ( $scope !== '' ? '-part-' . $scope : '' ),
                'test' => ! empty( $settings['spot_test'] ),
                'offline' => min( 365, max( 0, (int) ( $settings['spot_offline'] ?? 7 ) ) ),
                'watermark' => array( 'texts' => array( array( 'text' => $user->user_email ) ) ),
            );
        }
        $set( array( 'state' => $row['remote_id'] ? 'syncing' : 'creating', 'attempts' => (int) $row['attempts'] + 1 ) );
        $result = mm_academy_spot_request( $row['remote_id'], $body );
        if ( is_wp_error( $result ) ) {
            $state = $row['remote_id'] ? 'error' : 'needs_review';
            $set( array( 'state' => $state, 'last_error' => $result->get_error_message() ) );
            if ( $row['remote_id'] && (int) $row['attempts'] < 5 ) { mm_academy_access_queue( $user_id, $course_id, min( 3600, 60 * ( 2 ** (int) $row['attempts'] ) ), $scope ); }
            return;
        }
        $data = array( 'state' => 'active', 'spot_course_id' => $spot, 'applied_hash' => $hash, 'attempts' => 0, 'last_error' => '' );
        if ( $delivery['bundle'] ) { $data['spot_courses'] = wp_json_encode( $delivery['courses'] ); }
        if ( ! $row['remote_id'] ) { $data['remote_id'] = $result['_id']; $data['license_key'] = $result['key']; }
        $set( $data );
        // Reconcile a payment/refund that arrived while the remote call was running.
        $latest = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s", $user_id, $course_id, $scope ), ARRAY_A );
        $latest_delivery = mm_academy_delivery_from_rights( $latest );
        $latest_device = mm_academy_device_quota( (int) $user_id, (int) $course_id, $row );
        if ( ! $latest || is_wp_error( $latest_delivery ) || $latest_delivery !== $delivery || $latest_device !== $device ) { mm_academy_access_queue( $user_id, $course_id, 120, $scope ); }
    } finally {
        $wpdb->update( $table, array( 'lock_until' => 0, 'lock_token' => '' ), array( 'id' => $row['id'], 'lock_token' => $token ) );
    }
}
add_action( 'mm_academy_sync_license', 'mm_academy_sync_license', 10, 3 );

add_filter( 'woocommerce_account_menu_items', function ( $items ) {
    $result = array();
    foreach ( $items as $key => $label ) { $result[ $key ] = $label; if ( $key === 'dashboard' ) { $result['my-courses'] = 'آموزش‌های من'; } }
    return $result;
} );
add_action( 'woocommerce_account_my-courses_endpoint', function () {
    global $wpdb;
    $user_id = get_current_user_id();
    if ( ! $user_id ) { return; }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { echo '<p>ارتقای اطلاعات آموزشی در حال انجام است؛ با پشتیبانی تماس بگیرید.</p>'; return; }
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d ORDER BY updated_at DESC",
        $user_id
    ), ARRAY_A );
    $active_count = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(DISTINCT course_id,license_scope) FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND state='active'",
        $user_id
    ) );
    wp_enqueue_script( 'mm-academy-account', plugins_url( '../assets/account.js', __FILE__ ), array(), MM_ACADEMY_VERSION, true );
    wp_enqueue_style( 'mm-academy-account-style', plugins_url( '../assets/account.css', __FILE__ ), array(), MM_ACADEMY_VERSION );
    echo '<section class="mm-learning-library" dir="rtl">';
    echo '<header class="mm-library-header"><div><span class="mm-library-kicker">حساب کاربری / کتابخانهٔ من</span><h2>آموزش‌های من</h2><p>لایسنس دوره‌ها، سرفصل‌های خریداری‌شده و سهمیهٔ فعال‌سازی دستگاه‌ها را اینجا مدیریت کنید.</p></div><div class="mm-library-summary"><span>دوره‌های دارای دسترسی</span><strong>' . esc_html( number_format_i18n( $active_count ) ) . '</strong></div></header>';
    if ( isset( $_GET['mm_note'] ) ) {
        echo '<p class="woocommerce-message" role="status">' . esc_html( sanitize_text_field( wp_unslash( $_GET['mm_note'] ) ) ) . '</p>';
    }
    if ( ! $active_count ) {
        echo '<div class="mm-library-empty"><span aria-hidden="true">◎</span><h3>هنوز دوره‌ای به کتابخانه اضافه نشده است</h3><p>پس از خرید و تأیید پرداخت، لایسنس شما در همین بخش نمایش داده می‌شود.</p><a class="button" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">مرور دوره‌ها</a></div>';
    }
    foreach ( $rows as $row ) {
        $rights = $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT section_id,section_title FROM {$wpdb->prefix}mm_entitlements
            WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s",
            $user_id, $row['course_id'], (string) ( $row['license_scope'] ?? '' )
        ), ARRAY_A );
        if ( ! $rights ) { continue; }
        mm_academy_license_portal_card( $row );
        echo '<details class="mm-owned-sections"><summary><span>' . ( ! empty( $row['spot_courses'] ) || mm_academy_is_bundle( (int) $row['course_id'] ) ? 'دوره‌های مجموعه' : 'سرفصل‌های در دسترس' ) . '</span><span class="mm-owned-sections__count">' . esc_html( number_format_i18n( count( $rights ) ) ) . ' بخش</span></summary><ul>';
        foreach ( $rights as $right ) { echo '<li>' . esc_html( $right['section_title'] ) . '</li>'; }
        echo '</ul></details>';
    }
    echo '</section>';
} );

add_action( 'mm_academy_settings_fields', function ( $settings ) {
    echo '<h2>اتصال اسپات‌پلیر</h2><p>کلید در سرور نگهداری می‌شود. فیلد خالی، کلید قبلی را حفظ می‌کند. کلید را می‌توان با ثابت MM_SPOTPLAYER_API_KEY تنظیم کرد.</p>';
    echo '<label>کلید API جدید <input type="password" name="mm_settings[spot_api_key]" value="" autocomplete="new-password"></label> ';
    echo '<label><input type="checkbox" name="mm_settings[spot_clear_key]" value="1"> حذف کلید ذخیره‌شده</label><p>';
    echo '<p>تعداد دستگاه‌های مجاز و هزینهٔ دستگاه اضافه، برای هر دوره در تب «آموزش و سرفصل‌ها» تعیین می‌شود.</p>';
    echo '<label>روزهای مجاز آفلاین <input type="number" min="0" max="365" name="mm_settings[spot_offline]" value="' . esc_attr( $settings['spot_offline'] ?? 7 ) . '"></label></p>';
    echo '<label><input type="checkbox" name="mm_settings[spot_test]" value="1" ' . checked( ! empty( $settings['spot_test'] ), true, false ) . '> صدور لایسنس آزمایشی (فقط محیط آزمایش؛ موقت است)</label>';
} );
add_filter( 'mm_academy_sanitize_settings', function ( $settings, $posted ) {
    if ( ! empty( $posted['spot_clear_key'] ) ) { $settings['spot_api_key'] = ''; }
    elseif ( ! empty( $posted['spot_api_key'] ) ) { $settings['spot_api_key'] = substr( sanitize_text_field( $posted['spot_api_key'] ), 0, 512 ); }
    // Legacy global spot_devices remains in stored settings for compatibility but is not used.
    $settings['spot_offline'] = min( 365, absint( $posted['spot_offline'] ?? 7 ) );
    $settings['spot_test'] = ! empty( $posted['spot_test'] );
    return $settings;
}, 10, 2 );

add_filter( 'mm_academy_purchase_ready', function ( $ready, $quote, $customer_id = null ) {
    if ( is_wp_error( $ready ) ) { return $ready; }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' || get_option( 'mm_academy_activation_schema' ) !== '3' ) { return new WP_Error( 'bundle_schema', 'ثبت‌نام مجموعه موقتاً در دسترس نیست؛ ارتقای پایگاه داده تکمیل نشده است.' ); }
    $settings = (array) get_option( 'mm_academy_settings', array() );
    $key = defined( 'MM_SPOTPLAYER_API_KEY' ) ? MM_SPOTPLAYER_API_KEY : ( $settings['spot_api_key'] ?? '' );
    if ( ! $key ) { return new WP_Error( 'delivery_unavailable', 'ثبت‌نام این آموزش هنوز فعال نشده است. لطفاً بعداً مراجعه کنید.' ); }
    $user_id = null === $customer_id ? get_current_user_id() : (int) $customer_id;
    if ( $user_id && ! empty( $quote['course_id'] ) ) {
        global $wpdb;
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active'", $user_id, $quote['course_id'] ), ARRAY_A );
        if ( ( $quote['delivery_mode'] ?? '' ) === 'bundle' ) {
            $independent = (int) ( $quote['version'] ?? 0 ) === 3;
            if ( ! $independent && $rights ) { return new WP_Error( 'mm_already_owned', 'این مجموعه قبلاً در حساب شما ثبت شده است.' ); }
            if ( $independent && array_filter( $rights, static fn( $r ) => empty( $r['license_scope'] ) ) ) { return new WP_Error( 'delivery_mapping_changed', 'این محصول لایسنس مشترک قبلی دارد؛ برای تغییر دسترسی با پشتیبانی تماس بگیرید.' ); }
            if ( $independent && array_intersect( array_column( $rights, 'section_id' ), array_column( $quote['sections'], 'id' ) ) ) { return new WP_Error( 'mm_already_owned', 'یکی از دوره‌های انتخابی قبلاً خریداری شده است.' ); }
        } else {
        if ( array_filter( $rights, static fn( $r ) => ! empty( $r['bundle_manifest'] ) || ! empty( $r['license_scope'] ) ) || array_diff( array_column( $rights, 'spot_course_id' ), array( $quote['spot_course_id'] ?? '' ) ) ) {
            return new WP_Error( 'delivery_mapping_changed', 'ساختار این آموزش با دسترسی قبلی شما تغییر کرده است. پیش از خرید جدید با پشتیبانی تماس بگیرید.' );
        }
        $indices = mm_academy_access_indices( array_merge( array_column( $rights, 'spot_indices' ), array_column( $quote['sections'] ?? array(), 'spot_indices' ) ) );
        if ( is_wp_error( $indices ) ) { return new WP_Error( 'delivery_mapping_limit', 'محدوده محتوای این خرید نیازمند بررسی پشتیبانی است.' ); }
        }
        $scopes = array( '' );
        if ( ( $quote['delivery_mode'] ?? '' ) === 'bundle' && (int) ( $quote['version'] ?? 0 ) === 3 ) { $scopes = array_merge( $scopes, array_column( $quote['sections'], 'spot_course_id' ) ); }
        foreach ( $scopes as $scope ) {
            $state = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $quote['course_id'], $scope ) );
            if ( ( ( $quote['delivery_mode'] ?? '' ) === 'bundle' && (int) ( $quote['version'] ?? 0 ) === 3 && $state === 'active' ) || in_array( $state, array( 'needs_review', 'revocation_required', 'revoked', 'creating' ), true ) ) { return new WP_Error( 'delivery_needs_review', 'دسترسی قبلی این آموزش در حال بررسی است. پیش از خرید جدید با پشتیبانی تماس بگیرید.' ); }
        }
    }
    return $ready;
}, 10, 3 );

add_action( 'admin_menu', function () {
    add_submenu_page( 'woocommerce', 'دسترسی آموزش‌ها', 'دسترسی آموزش‌ها', 'manage_woocommerce', 'mm-academy-access', 'mm_academy_access_admin' );
} );

function mm_academy_access_admin() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { echo '<p>ارتقای پایگاه داده تکمیل نشده است.</p>'; return; }
    global $wpdb;
    $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses ORDER BY updated_at DESC LIMIT 30 OFFSET %d", ( $page - 1 ) * 30 ), ARRAY_A );
    echo '<div class="wrap" dir="rtl"><h1>دسترسی آموزش‌ها</h1><p>پس از خطای نامشخص صدور، ابتدا پنل اسپات‌پلیر را بررسی کنید. کلید موجود را پیوند دهید؛ ایجاد دوباره فقط پس از تأیید عدم صدور مجاز است.</p>';
    foreach ( $rows as $row ) {
        $user = get_userdata( $row['user_id'] );
        echo '<div class="card" style="max-width:100%"><h2>' . esc_html( get_the_title( $row['course_id'] ) . ( ! empty( $row['license_scope'] ) ? ' / ' . $row['license_scope'] : '' ) ) . ' — ' . esc_html( $user ? $user->display_name : '#' . $row['user_id'] ) . '</h2><p>وضعیت: <b>' . esc_html( $row['state'] ) . '</b></p><p>' . esc_html( $row['last_error'] ) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'mm_access_' . $row['id'] );
        echo '<input type="hidden" name="action" value="mm_academy_access"><input type="hidden" name="license_id" value="' . (int) $row['id'] . '"><button class="button" name="operation" value="retry">همگام‌سازی مجدد</button> ';
        if ( ! $row['remote_id'] ) { echo '<label><input type="checkbox" name="confirmed_absent" value="1"> در پنل بررسی کردم؛ لایسنس قبلی ساخته نشده است.</label> <button class="button" name="operation" value="retry-create">تلاش دوباره برای ایجاد</button>'; }
        elseif ( $row['state'] === 'needs_review' ) { echo '<label><input type="checkbox" name="confirmed_review" value="1"> مالک، دوره و فعال بودن همین لایسنس در پنل بررسی شد.</label>'; }
        echo '<details><summary>پیوند لایسنس موجود پس از تطبیق مالک و دوره در پنل</summary><p><input name="remote_id" placeholder="شناسه لایسنس" dir="ltr"><input name="remote_key" type="password" placeholder="کلید لایسنس" autocomplete="new-password" dir="ltr"></p><label><input type="checkbox" name="confirmed_owner" value="1"> مالک و دوره را در پنل تطبیق دادم.</label><button class="button" name="operation" value="link">ثبت لایسنس موجود</button></details>';
        if ( in_array( $row['state'], array( 'revocation_required', 'needs_review' ), true ) ) { echo '<p><label><input type="checkbox" name="confirmed_revoked" value="1"> لغو کامل را در پنل اسپات‌پلیر انجام دادم.</label> <button class="button" name="operation" value="confirm-revoked">ثبت تأیید لغو</button></p>'; }
        echo '</form><details><summary>حقوق دسترسی ثبت‌شده</summary><ul>';
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND license_scope=%s ORDER BY id DESC", $row['user_id'], $row['course_id'], (string) ( $row['license_scope'] ?? '' ) ), ARRAY_A );
        foreach ( $rights as $right ) {
            echo '<li>' . esc_html( $right['section_title'] . ' — ' . $right['state'] . ( ! empty( $right['bundle_manifest'] ) ? ' — ' . $right['spot_course_id'] : '' ) ) . ' — سفارش #' . (int) $right['order_id'];
            if ( $right['state'] === 'active' && empty( $right['bundle_manifest'] ) ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">'; wp_nonce_field( 'mm_access_' . $row['id'] );
                echo '<input type="hidden" name="action" value="mm_academy_access"><input type="hidden" name="license_id" value="' . (int) $row['id'] . '"><input type="hidden" name="right_id" value="' . (int) $right['id'] . '"><button class="button" name="operation" value="revoke-right">لغو این حق دسترسی</button></form>';
            }
            echo '</li>';
        }
        echo '</ul>';
        if ( array_filter( $rights, static fn( $r ) => ! empty( $r['bundle_manifest'] ) && $r['state'] === 'active' ) ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'; wp_nonce_field( 'mm_access_' . $row['id'] );
            echo '<input type="hidden" name="action" value="mm_academy_access"><input type="hidden" name="license_id" value="' . (int) $row['id'] . '"><label><input type="checkbox" name="confirmed_bundle" value="1"> لغو تمام دوره‌های این مجموعه را تأیید می‌کنم.</label> <button class="button" name="operation" value="revoke-bundle">لغو تمام حقوق مجموعه</button></form>';
        }
        echo '</details></div>';
    }
    if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1 ) ) . '">قبلی</a> '; }
    if ( count( $rows ) === 30 ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1 ) ) . '">بعدی</a>'; }
    echo '</div>';
}

function mm_academy_access_admin_operation( $id, $op, $input ) {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { return new WP_Error( 'schema', 'ارتقای پایگاه داده تکمیل نشده است.' ); }
    global $wpdb;
    $token = wp_generate_uuid4();
    $claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mm_licenses SET lock_token=%s,lock_until=%d WHERE id=%d AND lock_until<%d", $token, time() + 90, $id, time() ) );
    if ( ! $claimed ) { return new WP_Error( 'busy', 'عملیات در حال اجراست یا رکورد وجود ندارد. دوباره بررسی کنید.' ); }
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE id=%d", $id ), ARRAY_A );
    $where = array( 'id' => $id, 'lock_token' => $token ); $error = null;
    try {
        if ( $op === 'retry' ) {
            if ( in_array( $row['state'], array( 'creating', 'needs_review' ), true ) && ( empty( $row['remote_id'] ) || empty( $input['confirmed_review'] ) ) ) { throw new RuntimeException( 'ابتدا نتیجه صدور یا وضعیت لایسنس را در پنل تطبیق دهید.' ); }
            if ( ! in_array( $row['state'], array( 'revocation_required', 'revoked' ), true ) ) { $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'state' => 'pending', 'attempts' => 0 ), $where ); }
        } elseif ( $op === 'retry-create' && empty( $row['remote_id'] ) && ! empty( $input['confirmed_absent'] ) ) {
            $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'state' => 'pending', 'attempts' => 0 ), $where );
        } elseif ( $op === 'link' && ! empty( $input['confirmed_owner'] ) ) {
            $remote = sanitize_text_field( $input['remote_id'] ?? '' ); $key = sanitize_text_field( $input['remote_key'] ?? '' );
            if ( ! preg_match( '/^[a-f0-9]{24}$/iD', $remote ) || strlen( $key ) < 30 || strlen( $key ) > 10000 ) { throw new RuntimeException( 'شناسه یا کلید معتبر نیست.' ); }
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_licenses WHERE remote_id=%s AND id<>%d LIMIT 1", $remote, $id ) ) ) { throw new RuntimeException( 'این لایسنس قبلاً به یک رکورد دیگر متصل شده است.' ); }
            $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s", $row['user_id'], $row['course_id'], (string) ( $row['license_scope'] ?? '' ) ), ARRAY_A );
            $delivery = mm_academy_delivery_from_rights( $rights );
            if ( is_wp_error( $delivery ) ) { throw new RuntimeException( $delivery->get_error_message() ); }
            $data = array( 'remote_id' => $remote, 'license_key' => $key, 'spot_course_id' => $delivery['courses'][0], 'applied_hash' => '', 'state' => 'pending', 'attempts' => 0 );
            if ( $delivery['bundle'] ) { $data['spot_courses'] = wp_json_encode( $delivery['courses'] ); }
            elseif ( array_key_exists( 'spot_courses', $row ) ) { $data['spot_courses'] = null; }
            $wpdb->update( $wpdb->prefix . 'mm_licenses', $data, $where );
        } elseif ( $op === 'revoke-right' ) {
            $right = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE id=%d AND user_id=%d AND course_id=%d AND license_scope=%s", absint( $input['right_id'] ?? 0 ), $row['user_id'], $row['course_id'], (string) ( $row['license_scope'] ?? '' ) ), ARRAY_A );
            if ( ! $right || ! empty( $right['bundle_manifest'] ) ) { throw new RuntimeException( 'لغو تکی پارت‌های مجموعه مجاز نیست.' ); }
            $wpdb->update( $wpdb->prefix . 'mm_entitlements', array( 'state' => 'revoked' ), array( 'id' => $right['id'], 'user_id' => $row['user_id'], 'course_id' => $row['course_id'] ) );
        } elseif ( $op === 'revoke-bundle' && ! empty( $input['confirmed_bundle'] ) ) {
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mm_entitlements SET state='revoked' WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s AND bundle_manifest IS NOT NULL AND bundle_manifest<>''", $row['user_id'], $row['course_id'], (string) ( $row['license_scope'] ?? '' ) ) );
        } elseif ( $op === 'confirm-revoked' && ! empty( $input['confirmed_revoked'] ) && ! mm_academy_owned_sections( $row['user_id'], $row['course_id'], (string) ( $row['license_scope'] ?? '' ) ) ) {
            $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'state' => 'revoked', 'last_error' => 'لغو در پنل توسط مدیر تأیید شد.' ), $where );
        } else { throw new RuntimeException( 'عملیات یا تأیید موردنیاز کامل نیست.' ); }
    } catch ( RuntimeException $exception ) {
        $error = new WP_Error( 'invalid_operation', $exception->getMessage() );
    } finally {
        $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'lock_until' => 0, 'lock_token' => '' ), $where );
    }
    if ( $error ) { return $error; }
    if ( $op !== 'confirm-revoked' ) { mm_academy_access_queue( $row['user_id'], $row['course_id'], 0, (string) ( $row['license_scope'] ?? '' ) ); }
    update_option( 'mm_academy_last_access_audit', array( 'admin' => get_current_user_id(), 'license' => $id, 'operation' => $op, 'time' => gmdate( 'c' ) ), false );
    return true;
}
add_action( 'admin_post_mm_academy_access', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'دسترسی مجاز نیست.', '', array( 'response' => 403 ) ); }
    $id = absint( $_POST['license_id'] ?? 0 ); check_admin_referer( 'mm_access_' . $id );
    $result = mm_academy_access_admin_operation( $id, sanitize_key( $_POST['operation'] ?? '' ), wp_unslash( $_POST ) );
    if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ) ); }
    wp_safe_redirect( admin_url( 'admin.php?page=mm-academy-access' ) ); exit;
} );

/** Manual replay uses the immutable paid order snapshot and existing idempotency guards. */
add_filter( 'woocommerce_order_actions', static function ( $actions, $order = null ) {
    if ( $order && function_exists( 'mm_academy_order_has_course' ) && mm_academy_order_has_course( $order ) ) { $actions['mm_academy_reconcile'] = 'تطبیق مجدد سفارش آکادمی'; }
    return $actions;
}, 10, 2 );
add_action( 'woocommerce_order_action_mm_academy_reconcile', static function ( $order ) {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! $order ) { return; }
    mm_academy_reconcile_order( $order->get_id() );
    if ( function_exists( 'mm_academy_activation_order_paid' ) ) { mm_academy_activation_order_paid( $order->get_id() ); }
} );
