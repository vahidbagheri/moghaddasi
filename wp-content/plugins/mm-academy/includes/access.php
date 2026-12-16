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
        retry_after bigint unsigned NOT NULL DEFAULT 0,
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

function mm_academy_recover_spot_write( int $user_id, int $course_id, string $scope ): void {
    global $wpdb;
    $state = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $course_id, $scope ) );
    if ( in_array( $state, array( 'creating', 'syncing' ), true ) ) { mm_academy_sync_license( $user_id, $course_id, $scope ); }
}
add_action( 'mm_academy_recover_spot_write', 'mm_academy_recover_spot_write', 10, 3 );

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
        $payment_confirmed = mm_academy_order_payment_confirmed( $order );
        if ( $order->is_paid() && ! $payment_confirmed && ! $fully_refunded && ! $line_refunded ) { continue; }
        $eligible = $payment_confirmed && ! $fully_refunded && ! $line_refunded;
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
    if ( is_wp_error( $response ) ) {
        return new WP_Error( $remote_id ? 'temporary' : 'uncertain', $remote_id ? 'ارتباط با اسپات‌پلیر قطع شد. ویرایش همان لایسنس قابل تلاش مجدد است.' : 'پاسخ صدور دریافت نشد. ابتدا نتیجه را در پنل اسپات‌پلیر تطبیق دهید.' );
    }
    $status = (int) wp_remote_retrieve_response_code( $response );
    $data = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $status === 429 || $status >= 500 || $status < 200 || ( $status < 400 && ! is_array( $data ) ) ) {
        return new WP_Error( $remote_id ? 'temporary' : 'uncertain', 'پاسخ سرویس قطعی نیست. نتیجه را در پنل اسپات‌پلیر بررسی کنید.', $status );
    }
    if ( $status >= 300 || ! empty( $data['ex'] ) ) {
        $vendor_message = $data['ex']['msg'] ?? '';
        if ( is_string( $vendor_message ) && preg_match( '/(?:موجودی|اعتبار).{0,80}(?:کافی نیست|ناکافی|کمبود|کسری|کافی.{0,30}ندار)|(?:کمبود|ناکافی).{0,80}(?:موجودی|اعتبار)|insufficient[ _-]+(?:credit|balance|funds)/iu', $vendor_message ) ) {
            return new WP_Error( 'credit', 'پاسخ اسپات‌پلیر نشانهٔ کمبود اعتبار است. موجودی پنل مدرس را بررسی کنید.', $status );
        }
        return new WP_Error( 'rejected', 'اسپات‌پلیر درخواست را رد کرد. کلید اتصال، نگاشت دوره و لایسنس را در پنل بررسی کنید.', $status );
    }
    if ( ! $remote_id && ( empty( $data['_id'] ) || empty( $data['key'] ) ) ) { return new WP_Error( 'uncertain', 'پاسخ صدور کامل نیست؛ تطبیق لایسنس لازم است.' ); }
    if ( ! $remote_id && ( ! is_string( $data['_id'] ) || ! preg_match( '/^[a-f0-9]{24}$/iD', $data['_id'] ) || ! is_string( $data['key'] ) || strlen( $data['key'] ) > 10000 ) ) { return new WP_Error( 'uncertain', 'ساختار پاسخ صدور نیازمند بررسی است.' ); }
    return $data;
}

function mm_academy_store_license_fields( array $data, array $where ) {
    global $wpdb;
    $contains_key = isset( $data['license_key'] ) && method_exists( $wpdb, 'suppress_errors' );
    $previous = $contains_key ? $wpdb->suppress_errors( true ) : false;
    try {
        return $wpdb->update( $wpdb->prefix . 'mm_licenses', $data, $where );
    } finally {
        if ( $contains_key ) { $wpdb->suppress_errors( $previous ); }
    }
}

function mm_academy_sync_license( $user_id, $course_id, string $scope = '' ) {
    if ( get_option( 'mm_academy_access_schema' ) !== '4' || get_option( 'mm_academy_activation_schema' ) !== '3' || ( $scope !== '' && ! preg_match( '/^[a-f0-9]{24}$/D', $scope ) ) ) { return; }
    if ( function_exists( 'mm_academy_operations_ready' ) && ! mm_academy_operations_ready() ) { return; }
    global $wpdb;
    $table = $wpdb->prefix . 'mm_licenses';
    $token = wp_generate_uuid4(); $now = time();
    $locked = $wpdb->query( $wpdb->prepare( "UPDATE $table SET lock_until=%d,lock_token=%s WHERE user_id=%d AND course_id=%d AND license_scope=%s AND lock_until<%d", $now + 90, $token, $user_id, $course_id, $scope, $now ) );
    if ( ! $locked ) {
        if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $course_id, $scope ) ) ) { mm_academy_access_queue( $user_id, $course_id, 120, $scope ); }
        return;
    }
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user_id, $course_id, $scope ), ARRAY_A );
    if ( ! $row || $row['lock_token'] !== $token ) { return; }
    $set = static function ( $data ) use ( $row, $token ): bool {
        $data['updated_at'] = current_time( 'mysql', true );
        return 1 === mm_academy_store_license_fields( $data, array( 'id' => $row['id'], 'lock_token' => $token ) );
    };
    $audit = static function ( string $code, string $before, string $after, int $http = 0 ) use ( $row ) {
        if ( function_exists( 'mm_academy_event' ) ) { mm_academy_event( $code, (int) $row['id'], $before, $after, 0, 0, $http ); }
    };
    $fail = static function ( string $code, string $state, string $message, int $http = 0, string $from = '' ) use ( $row, $set, $audit ) {
        $set( array( 'state' => $state, 'last_error' => $message, 'retry_after' => 0 ) );
        $audit( $code, $from ?: $row['state'], $state, $http );
        if ( ( $row['state'] !== $state || $row['last_error'] !== $message ) && function_exists( 'mm_academy_license_operation_notice' ) ) {
            mm_academy_license_operation_notice( (int) $row['id'], $message );
        }
    };
    try {
        if ( 'creating' === $row['state'] ) {
            $fail( 'uncertain', 'needs_review', 'صدور قبلی نتیجه قطعی ندارد. در پنل بررسی کنید و لایسنس موجود یا عدم صدور را تأیید کنید.' );
            return;
        }
        if ( 'needs_review' === $row['state'] && ! $row['remote_id'] ) { return; }
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s ORDER BY section_id,id", $user_id, $course_id, $scope ), ARRAY_A );
        if ( ! is_array( $rights ) || ! empty( $wpdb->last_error ) ) { return; }
        if ( ! $rights ) {
            if ( $row['state'] === 'revoked' ) { return; }
            $next = $row['remote_id'] ? 'revocation_required' : 'inactive';
            $set( array( 'state' => $next, 'last_error' => $row['remote_id'] ? 'تمام حقوق لغو شده‌اند؛ لایسنس در پنل اسپات‌پلیر لغو شود. زمان اثر تابع تنظیم آفلاین است.' : '' ) );
            if ( $next !== $row['state'] ) { $audit( 'revoke_access', $row['state'], $next ); }
            return;
        }
        if ( in_array( $row['state'], array( 'needs_review', 'sync_rejected' ), true )
            || ( 'error' === $row['state'] && ( (int) $row['attempts'] >= 5 || (int) ( $row['retry_after'] ?? 0 ) > time() ) )
        ) { return; }
        if ( 'syncing' === $row['state'] && (int) $row['attempts'] >= 5 ) {
            $fail( 'uncertain', 'error', 'همگام‌سازی در آخرین تلاش ناتمام ماند. رکورد را در پنل بررسی کنید.' );
            $pending = function_exists( 'mm_academy_replacement_pending' ) ? mm_academy_replacement_pending( $row ) : null;
            if ( $pending ) { mm_academy_replacement_sync_failed( $pending ); }
            return;
        }
        if ( in_array( $row['state'], array( 'revocation_required', 'revoked' ), true ) ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'پس از لغو کامل، فعال‌سازی مجدد باید با پنل تطبیق داده شود.' ) ); return;
        }
        if ( $scope !== '' || ! empty( $rights[0]['bundle_manifest'] ) ) {
            $other = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope " . ( $scope !== '' ? "= ''" : "<> ''" ) . " LIMIT 1", $user_id, $course_id ) );
            if ( ! empty( $wpdb->last_error ) ) { return; }
            if ( $other ) { $fail( 'configuration', 'needs_review', 'تداخل خریدهای مشترک و مستقل. تطبیق دستی لازم است.' ); return; }
        }
        $delivery = mm_academy_delivery_from_rights( $rights );
        if ( is_wp_error( $delivery ) ) {
            $fail( 'configuration', $row['remote_id'] ? 'needs_review' : 'needs_configuration', $delivery->get_error_message() ); return;
        }
        if ( ! mm_academy_delivery_matches_license( $row, $delivery ) ) {
            $fail( 'configuration', 'needs_review', 'ترکیب دوره‌های اسپات‌پلیر با لایسنس قبلی مطابقت ندارد.' ); return;
        }
        $spot = $delivery['courses'][0];
        $indices = $delivery['limits'][$spot];
        // A locked, per-owner snapshot preserves original device allowances after product edits.
        if ( empty( $row['policy_snapshot'] ) ) {
            $snapshot = mm_academy_device_policy( (int) $course_id );
            $saved = wp_json_encode( $snapshot );
            if ( ! $set( array( 'policy_snapshot' => $saved ) ) ) { return; }
            $row['policy_snapshot'] = $saved;
        }
        $base_device = mm_academy_device_quota( (int) $user_id, (int) $course_id, $row );
        $replacement = function_exists( 'mm_academy_replacement_pending' ) ? mm_academy_replacement_pending( $row ) : null;
        if ( ! empty( $wpdb->last_error ) ) { return; }
        $device = $base_device;
        $previous_device = $base_device;
        $content_only = false;
        if ( function_exists( 'mm_academy_replacement_credits' ) && $row['remote_id'] ) {
            $previous = mm_academy_replacement_credits( $row );
            if ( ! $previous['valid'] ) { return; }
            $previous_device = mm_academy_replacement_cumulative( $base_device, $previous['counts'] );
            if ( $replacement && ( 'sync_error' === $replacement['state'] || ! mm_academy_replacement_payment_valid( $replacement ) || ! mm_academy_replacement_purchase( $row ) ) ) {
                mm_academy_replacement_sync_failed( $replacement );
                // Preserve capacity while a confirmed device operation needs reconciliation.
                $saved_quota = json_decode( $replacement['quota_before'], true );
                if ( ! is_array( $saved_quota ) || array_keys( $saved_quota ) !== array_keys( $base_device ) ) { return; }
                $replacement = null;
                $content_only = true;
            }
            $credits = $replacement ? mm_academy_replacement_credits( $row, true ) : $previous;
            if ( ! $credits['valid'] ) { return; }
            $device = $content_only ? $saved_quota : mm_academy_replacement_cumulative( $base_device, $credits['counts'] );
            if ( max( $device ) > 99 ) {
                if ( $replacement ) { mm_academy_replacement_sync_failed( $replacement ); }
                $fail( 'configuration', 'needs_review', 'ظرفیت تجمعی از سقف API گذشته است. سهمیه‌ها در پنل بررسی شوند.' );
                return;
            }
        }
        $hash_for = static fn( array $quota ): string => $delivery['bundle']
            ? hash( 'sha256', wp_json_encode( array( 'bundle' => $delivery['limits'], 'device' => $quota ) ) )
            : mm_academy_license_applied_hash( $spot, $indices, $quota );
        $hash = $hash_for( $device );
        if ( $hash === $row['applied_hash'] && $row['remote_id'] ) {
            $set( array( 'state' => 'active', 'last_error' => '', 'attempts' => 0, 'retry_after' => 0 ) );
            if ( $replacement ) { mm_academy_replacement_finish( $replacement, $device ); }
            return;
        }
        $settings = (array) get_option( 'mm_academy_settings', array() );
        if ( ! ( defined( 'MM_SPOTPLAYER_API_KEY' ) ? MM_SPOTPLAYER_API_KEY : ( $settings['spot_api_key'] ?? '' ) ) ) {
            $fail( 'configuration', 'needs_configuration', 'کلید API اسپات‌پلیر در تنظیمات ثبت نشده است.' );
            if ( $replacement ) { mm_academy_replacement_sync_failed( $replacement ); }
            return;
        }
        $body = $content_only ? array() : array( 'device' => $device );
        if ( ! $replacement || $hash_for( $previous_device ) !== $row['applied_hash'] ) {
            $body['data'] = array( 'limit' => $delivery['limits'] );
        }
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
        $operation = $row['remote_id'] ? 'syncing' : 'creating';
        $attempt = (int) $row['attempts'] + 1;
        if ( ! $set( array( 'state' => $operation, 'attempts' => $attempt, 'retry_after' => 0 ) ) ) { return; }
        $audit( $row['remote_id'] ? 'update' : 'create', $row['state'], $operation );
        $recovery_args = array( (int) $user_id, (int) $course_id, $scope );
        if ( function_exists( 'as_schedule_single_action' ) ) {
            as_schedule_single_action( time() + 150, 'mm_academy_recover_spot_write', $recovery_args, 'mm-academy', true );
        } elseif ( ! wp_next_scheduled( 'mm_academy_recover_spot_write', $recovery_args ) ) {
            wp_schedule_single_event( time() + 150, 'mm_academy_recover_spot_write', $recovery_args );
        }
        $result = mm_academy_spot_request( $row['remote_id'], $body );
        if ( is_wp_error( $result ) ) {
            $code = $result->get_error_code();
            $http = method_exists( $result, 'get_error_data' ) ? (int) $result->get_error_data() : 0;
            if ( $row['remote_id'] && 'temporary' === $code && $attempt < 5 ) {
                $delay = 60 * ( 2 ** ( $attempt - 1 ) );
                $set( array( 'state' => 'error', 'last_error' => $result->get_error_message(), 'retry_after' => time() + $delay ) );
                $audit( $code, $operation, 'error', $http );
                mm_academy_access_queue( $user_id, $course_id, $delay, $scope );
            } else {
                $failure_state = $row['remote_id'] ? ( 'temporary' === $code ? 'error' : 'sync_rejected' ) : 'needs_review';
                $fail( $code, $failure_state, $result->get_error_message(), $http, $operation );
                if ( $replacement ) { mm_academy_replacement_sync_failed( $replacement ); }
            }
            return;
        }
        $data = array( 'state' => 'active', 'spot_course_id' => $spot, 'applied_hash' => $hash, 'attempts' => 0, 'last_error' => '', 'retry_after' => 0 );
        if ( $delivery['bundle'] ) { $data['spot_courses'] = wp_json_encode( $delivery['courses'] ); }
        if ( ! $row['remote_id'] ) { $data['remote_id'] = $result['_id']; $data['license_key'] = $result['key']; }
        if ( ! $set( $data ) ) { mm_academy_access_queue( $user_id, $course_id, 120, $scope ); return; }
        $audit( $row['remote_id'] ? 'updated' : 'created', $operation, 'active' );
        if ( $replacement ) { mm_academy_replacement_finish( $replacement, $device ); }
        // Reconcile a payment/refund that arrived while the remote call was running.
        $latest = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s", $user_id, $course_id, $scope ), ARRAY_A );
        $latest_delivery = mm_academy_delivery_from_rights( $latest );
        $latest_device = mm_academy_device_quota( (int) $user_id, (int) $course_id, $row );
        if ( ! $latest || is_wp_error( $latest_delivery ) || $latest_delivery !== $delivery || $latest_device !== $base_device ) { mm_academy_access_queue( $user_id, $course_id, 120, $scope ); }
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
    if ( function_exists( 'mm_academy_operations_ready' ) && ! mm_academy_operations_ready() ) { return new WP_Error( 'operations_schema', 'ثبت‌نام موقتاً در دسترس نیست. ارتقای مدیریت لایسنس در حال انجام است.' ); }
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
            if ( ( ( $quote['delivery_mode'] ?? '' ) === 'bundle' && (int) ( $quote['version'] ?? 0 ) === 3 && $state === 'active' ) || in_array( $state, array( 'needs_review', 'sync_rejected', 'revocation_required', 'revoked', 'creating' ), true ) ) { return new WP_Error( 'delivery_needs_review', 'دسترسی قبلی این آموزش در حال بررسی است. پیش از خرید جدید با پشتیبانی تماس بگیرید.' ); }
        }
    }
    return $ready;
}, 10, 3 );

add_action( 'admin_menu', function () {
    add_submenu_page( 'mm-academy', 'لایسنس‌ها و دسترسی', 'لایسنس‌ها و دسترسی', 'manage_woocommerce', 'mm-academy-access', 'mm_academy_access_admin' );
} );

function mm_academy_access_admin() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { echo '<p>ارتقای پایگاه داده تکمیل نشده است.</p>'; return; }
    global $wpdb;
    $page = mm_academy_spot_page_number();
    $selected = absint( mm_academy_spot_arg( 'license_id' ) );
    $state = mm_academy_spot_arg( 'state' ); $q = mm_academy_spot_arg( 'q' );
    $states = array( 'attention'=>'نیازمند اقدام', 'active'=>'فعال', 'pending'=>'در صف', 'creating'=>'در حال صدور', 'syncing'=>'در حال همگام‌سازی', 'needs_review'=>'نیازمند بررسی', 'error'=>'خطا', 'sync_rejected'=>'رد سرویس', 'needs_configuration'=>'تنظیمات', 'revocation_required'=>'در انتظار لغو', 'revoked'=>'لغوشده', 'inactive'=>'غیرفعال' );
    $where = '1=1';
    if ( 'attention' === $state ) { $where .= " AND l.state IN ('needs_review','error','sync_rejected','needs_configuration','revocation_required')"; }
    elseif ( isset( $states[$state] ) ) { $where .= $wpdb->prepare( ' AND l.state=%s', $state ); }
    if ( $q !== '' ) { $like = '%' . $wpdb->esc_like( $q ) . '%'; $where .= $wpdb->prepare( ' AND (l.id=%d OR l.user_id=%d OR l.course_id=%d OR l.remote_id=%s OR u.display_name LIKE %s OR u.user_email LIKE %s OR p.post_title LIKE %s)', absint($q), absint($q), absint($q), $q, $like, $like, $like ); }
    if ( $selected ) { $where = $wpdb->prepare( 'l.id=%d', $selected ); }
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.* FROM {$wpdb->prefix}mm_licenses l LEFT JOIN {$wpdb->users} u ON u.ID=l.user_id LEFT JOIN {$wpdb->posts} p ON p.ID=l.course_id WHERE $where ORDER BY l.updated_at DESC,l.id DESC LIMIT 30 OFFSET %d", $selected ? 0 : ($page-1)*30 ), ARRAY_A );
    echo '<div class="wrap mm-spot-workspace" dir="rtl">'; mm_academy_spot_header( 'access' );
    echo '<h1>لایسنس‌ها و دسترسی آموزش‌ها</h1><p>پس از خطای نامشخص صدور، ابتدا پنل اسپات‌پلیر را بررسی کنید. اگر کلید صادر شده، همان کلید را پیوند دهید. برای ساخت دوباره، عدم صدور را در پنل تأیید کنید.</p>';
    if ( mm_academy_spot_arg( 'saved' ) ) { echo '<div class="notice notice-success"><p>عملیات ثبت شد. وضعیت نهایی پس از همگام‌سازی مشخص می‌شود.</p></div>'; }
    echo '<form class="mm-spot-filter" method="get"><input type="hidden" name="page" value="mm-academy-access"><label>جستجو <input name="q" value="' . esc_attr($q) . '" placeholder="دانشجو، دوره، شناسه"></label><label>وضعیت <select name="state"><option value="">همه</option>';
    foreach ( $states as $key=>$label ) { echo '<option value="' . esc_attr($key) . '" ' . selected($state,$key,false) . '>' . esc_html($label) . '</option>'; }
    echo '</select></label><button class="button">نمایش</button><a href="' . esc_url(mm_academy_spot_url('access')) . '">همه لایسنس‌ها</a></form>';
    if ( ! $rows ) { echo '<p>لایسنسی پیدا نشد.</p>'; }
    foreach ( (array) $rows as $row ) { mm_academy_access_admin_card( $row ); }
    if ( ! $selected ) { mm_academy_spot_pager('access',$page,count((array)$rows),30,array('q'=>$q,'state'=>$state)); }
    echo '</div>';
}

function mm_academy_access_admin_fields( int $license_id ): void {
    mm_academy_spot_nonce_field( 'mm_access_' . $license_id );
    echo '<input type="hidden" name="action" value="mm_academy_access">';
    echo '<input type="hidden" name="license_id" value="' . $license_id . '">';
}

function mm_academy_access_admin_card( array $row, bool $desk = false ): void {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    global $wpdb;
    $id = (int) $row['id'];
    $user_id = (int) $row['user_id'];
    $course_id = (int) $row['course_id'];
    $scope = (string) $row['license_scope'];
    $state = $row['state'];
    $review = in_array( $state, array( 'creating', 'needs_review' ), true );
    $post_url = admin_url( 'admin-post.php' );
    $quota = mm_academy_device_quota( $user_id, $course_id, $row );
    $rights = (array) $wpdb->get_results( $wpdb->prepare(
        "SELECT id,section_title,state,spot_course_id,order_id,bundle_manifest
        FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND license_scope=%s ORDER BY id DESC",
        $user_id, $course_id, $scope
    ), ARRAY_A );
    $right_states = array( 'active' => 'فعال', 'revoked' => 'لغوشده', 'refunded' => 'بازپرداخت‌شده' );
    $active_bundle = false;
    $orders = array();
    ?>
    <article class="<?php echo $desk ? 'mm-desk-record' : 'card'; ?>">
        <?php if ( ! $desk ) :
            $user = get_userdata( $user_id );
            $switch = mm_academy_switch_link( $user_id, 'license', $id );
            ?>
            <small>لایسنس داخلی #<?php echo $id; ?></small>
            <h2><?php echo esc_html( mm_academy_scoped_title( $user_id, $course_id, $scope ) . ' — ' . ( $user ? $user->display_name : '#' . $user_id ) ); ?></h2>
            <p>وضعیت <strong><?php echo esc_html( mm_academy_event_state( $state ) ); ?></strong></p>
            <?php if ( $switch ) { echo '<p>' . $switch . '</p>'; } ?>
            <?php if ( mm_academy_support_ready() ) : ?>
                <p>
                    <a href="<?php echo esc_url( mm_academy_spot_url( 'support', array( 'license_id' => $id ) ) ); ?>">درخواست‌های پشتیبانی این لایسنس</a> ·
                    <a href="<?php echo esc_url( mm_academy_spot_url( 'replacements', array( 'license_id' => $id ) ) ); ?>">تعویض دستگاه‌های این لایسنس</a>
                </p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ( ! empty( $row['last_error'] ) ) : ?>
            <p><strong>آخرین پیام</strong> <?php echo esc_html( $row['last_error'] ); ?></p>
        <?php endif; ?>
        <p class="mm-desk-facts">
            <?php if ( $row['remote_id'] ) : ?>
                <span><strong>شناسه اسپات‌پلیر</strong> <code dir="ltr" data-mm-copy="شناسه اسپات‌پلیر"><?php echo esc_html( $row['remote_id'] ); ?></code></span>
            <?php endif; ?>
            <span><strong>سقف کل دستگاه</strong> <?php echo esc_html( number_format_i18n( $quota['p0'] ) ); ?></span>
        </p>
        <details>
            <summary>سقف مجاز هر سیستم‌عامل</summary>
            <p class="mm-desk-facts">
                <?php foreach ( mm_academy_platforms() as $key => $label ) : ?>
                    <span><strong><?php echo esc_html( $label ); ?></strong> <?php echo esc_html( number_format_i18n( $quota[ $key ] ) ); ?></span>
                <?php endforeach; ?>
            </p>
            <p class="description">برای مشاهدهٔ تعداد دستگاه‌های فعال، پنل اسپات‌پلیر را بررسی کنید.</p>
        </details>

        <?php if ( ! in_array( $state, array( 'revoked', 'revocation_required' ), true ) ) : ?>
            <form method="post" class="mm-desk-actions" action="<?php echo esc_url( $post_url ); ?>">
                <?php mm_academy_access_admin_fields( $id ); ?>
                <?php if ( $review && ! $row['remote_id'] ) : ?>
                    <label><input type="checkbox" name="confirmed_absent" value="1" required> در پنل بررسی کردم که برای این دوره لایسنس صادر نشده است.</label>
                    <button class="button" name="operation" value="retry-create" data-mm-confirm="درخواست صدور دوبارهٔ لایسنس ثبت شود؟">تلاش دوباره برای صدور</button>
                <?php else : ?>
                    <?php if ( $review ) : ?>
                        <label><input type="checkbox" name="confirmed_review" value="1" required> مالک، دوره و فعال بودن این لایسنس را در پنل بررسی کردم.</label>
                    <?php endif; ?>
                    <button class="button" name="operation" value="retry">همگام‌سازی مجدد</button>
                <?php endif; ?>
            </form>
        <?php endif; ?>

        <details>
            <summary>اتصال لایسنس موجود</summary>
            <form method="post" action="<?php echo esc_url( $post_url ); ?>">
                <?php mm_academy_access_admin_fields( $id ); ?>
                <p class="mm-desk-fields">
                    <label>شناسه لایسنس <input name="remote_id" dir="ltr" autocomplete="off" required></label>
                    <label>کلید لایسنس <input name="remote_key" type="password" dir="ltr" autocomplete="new-password" required></label>
                </p>
                <div class="mm-desk-actions">
                    <label><input type="checkbox" name="confirmed_owner" value="1" required> مالک و دوره را در پنل تطبیق دادم.</label>
                    <button class="button" name="operation" value="link" data-mm-confirm="این لایسنس به دسترسی دانشجو متصل شود؟">ثبت لایسنس موجود</button>
                </div>
            </form>
        </details>

        <details>
            <summary>سفارش‌ها و حقوق دسترسی (<?php echo esc_html( number_format_i18n( count( $rights ) ) ); ?>)</summary>
            <?php if ( ! $rights ) : ?><p>برای این لایسنس دسترسی ثبت نشده است.</p><?php endif; ?>
            <ul>
                <?php foreach ( $rights as $right ) :
                    $order_id = (int) $right['order_id'];
                    if ( ! array_key_exists( $order_id, $orders ) ) { $orders[ $order_id ] = current_user_can( 'edit_shop_orders' ) ? wc_get_order( $order_id ) : null; }
                    $order = $orders[ $order_id ];
                    $is_bundle = ! empty( $right['bundle_manifest'] );
                    $active_bundle = $active_bundle || ( $is_bundle && 'active' === $right['state'] );
                    ?>
                    <li class="mm-desk-actions">
                        <span><?php echo esc_html( $right['section_title'] ); ?> · <?php echo esc_html( $right_states[ $right['state'] ] ?? $right['state'] ); ?></span>
                        <?php if ( $is_bundle && $right['spot_course_id'] ) : ?><code dir="ltr"><?php echo esc_html( $right['spot_course_id'] ); ?></code><?php endif; ?>
                        <?php if ( $order ) : ?>
                            <a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">سفارش #<?php echo $order_id; ?></a>
                        <?php else : ?>
                            <span>سفارش #<?php echo $order_id; ?></span>
                        <?php endif; ?>
                        <?php if ( 'active' === $right['state'] && ! $is_bundle ) : ?>
                            <form method="post" action="<?php echo esc_url( $post_url ); ?>">
                                <?php mm_academy_access_admin_fields( $id ); ?>
                                <input type="hidden" name="right_id" value="<?php echo (int) $right['id']; ?>">
                                <button class="button" name="operation" value="revoke-right" data-mm-confirm="<?php echo esc_attr( 'دسترسی دانشجو به «' . $right['section_title'] . '» لغو شود؟' ); ?>">لغو این دسترسی</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ( $active_bundle ) : ?>
                <form method="post" class="mm-desk-actions" action="<?php echo esc_url( $post_url ); ?>">
                    <?php mm_academy_access_admin_fields( $id ); ?>
                    <label><input type="checkbox" name="confirmed_bundle" value="1" required> لغو تمام دوره‌های این مجموعه را تأیید می‌کنم.</label>
                    <button class="button" name="operation" value="revoke-bundle" data-mm-confirm="تمام دسترسی‌های این مجموعه برای دانشجو لغو شود؟">لغو دسترسی مجموعه</button>
                </form>
            <?php endif; ?>
        </details>
        <?php if ( in_array( $state, array( 'revocation_required', 'needs_review' ), true ) ) : ?>
            <form method="post" class="mm-desk-actions" action="<?php echo esc_url( $post_url ); ?>">
                <?php mm_academy_access_admin_fields( $id ); ?>
                <label><input type="checkbox" name="confirmed_revoked" value="1" required> لایسنس را در پنل اسپات‌پلیر کاملاً لغو کردم.</label>
                <button class="button" name="operation" value="confirm-revoked" data-mm-confirm="لغو قطعی این لایسنس در سایت ثبت شود؟">ثبت تأیید لغو</button>
            </form>
        <?php endif; ?>
        <?php mm_academy_event_history( 'license', $id ); ?>
    </article>
    <?php
}

function mm_academy_access_admin_operation( $id, $op, $input ) {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' ) { return new WP_Error( 'schema', 'ارتقای پایگاه داده تکمیل نشده است.' ); }
    global $wpdb;
    $token = wp_generate_uuid4();
    $claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mm_licenses SET lock_token=%s,lock_until=%d WHERE id=%d AND lock_until<%d", $token, time() + 90, $id, time() ) );
    if ( ! $claimed ) { return new WP_Error( 'busy', 'عملیات در حال اجراست یا رکورد وجود ندارد. دوباره بررسی کنید.' ); }
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE id=%d", $id ), ARRAY_A );
    $where = array( 'id' => $id, 'lock_token' => $token ); $error = null; $remote_lock = '';
    try {
        if ( $op === 'retry' ) {
            if ( in_array( $row['state'], array( 'creating', 'needs_review' ), true ) && ( empty( $row['remote_id'] ) || empty( $input['confirmed_review'] ) ) ) { throw new RuntimeException( 'ابتدا نتیجه صدور یا وضعیت لایسنس را در پنل تطبیق دهید.' ); }
            if ( ! in_array( $row['state'], array( 'revocation_required', 'revoked' ), true ) && false === $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'state' => 'pending', 'attempts' => 0 ), $where ) ) { throw new RuntimeException( 'تلاش مجدد در پایگاه‌داده ثبت نشد.' ); }
        } elseif ( $op === 'retry-create' && empty( $row['remote_id'] ) && ! empty( $input['confirmed_absent'] ) && in_array( $row['state'], array( 'creating', 'needs_review' ), true ) ) {
            if ( 1 !== $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'state' => 'pending', 'attempts' => 0 ), $where ) ) { throw new RuntimeException( 'تأیید تلاش مجدد در پایگاه‌داده ثبت نشد.' ); }
        } elseif ( $op === 'link' && ! empty( $input['confirmed_owner'] ) ) {
            $remote = strtolower( sanitize_text_field( $input['remote_id'] ?? '' ) ); $key = sanitize_text_field( $input['remote_key'] ?? '' );
            if ( ! preg_match( '/^[a-f0-9]{24}$/iD', $remote ) || strlen( $key ) < 30 || strlen( $key ) > 10000 ) { throw new RuntimeException( 'شناسه یا کلید معتبر نیست.' ); }
            if ( $row['remote_id'] && $remote !== strtolower( $row['remote_id'] ) && function_exists( 'mm_academy_replacement_credits' ) ) {
                $credits = mm_academy_replacement_credits( $row, true );
                if ( ! $credits['valid'] || $credits['refs'] ) { throw new RuntimeException( 'این لایسنس سابقهٔ تعویض دارد. شناسهٔ همین لایسنس را حفظ کنید.' ); }
            }
            $lock_name = 'mm-link-' . substr( hash( 'sha256', $wpdb->prefix . ':' . $remote ), 0, 48 );
            if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock_name ) ) ) { throw new RuntimeException( 'این شناسه هم‌اکنون در حال تطبیق است.' ); }
            $remote_lock = $lock_name;
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_licenses WHERE remote_id=%s AND id<>%d LIMIT 1", $remote, $id ) ) ) { throw new RuntimeException( 'این لایسنس قبلاً به یک رکورد دیگر متصل شده است.' ); }
            $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s", $row['user_id'], $row['course_id'], (string) ( $row['license_scope'] ?? '' ) ), ARRAY_A );
            $delivery = mm_academy_delivery_from_rights( $rights );
            if ( is_wp_error( $delivery ) ) { throw new RuntimeException( $delivery->get_error_message() ); }
            $data = array( 'remote_id' => $remote, 'license_key' => $key, 'spot_course_id' => $delivery['courses'][0], 'applied_hash' => '', 'state' => 'pending', 'attempts' => 0 );
            if ( $delivery['bundle'] ) { $data['spot_courses'] = wp_json_encode( $delivery['courses'] ); }
            elseif ( array_key_exists( 'spot_courses', $row ) ) { $data['spot_courses'] = null; }
            if ( false === mm_academy_store_license_fields( $data, $where ) ) { throw new RuntimeException( 'پیوند لایسنس ذخیره نشد.' ); }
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
        if ( $remote_lock ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $remote_lock ) ); }
        $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'lock_until' => 0, 'lock_token' => '' ), $where );
    }
    if ( $error ) { return $error; }
    if ( $op !== 'confirm-revoked' ) { mm_academy_access_queue( $row['user_id'], $row['course_id'], 0, (string) ( $row['license_scope'] ?? '' ) ); }
    $latest = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$wpdb->prefix}mm_licenses WHERE id=%d", $id ) );
    mm_academy_event( $op, (int) $id, $row['state'], (string) $latest, 0, get_current_user_id() );
    return true;
}
add_action( 'admin_post_mm_academy_access', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'دسترسی مجاز نیست.', '', array( 'response' => 403 ) ); }
    $id = absint( $_POST['license_id'] ?? 0 ); check_admin_referer( 'mm_access_' . $id );
    $result = mm_academy_access_admin_operation( $id, sanitize_key( $_POST['operation'] ?? '' ), wp_unslash( $_POST ) );
    if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ) ); }
    if ( function_exists( 'mm_academy_desk_return' ) ) { mm_academy_desk_return( 'licenses' ); }
    wp_safe_redirect( mm_academy_spot_url( 'access', array( 'license_id'=>$id, 'saved'=>1 ) ) ); exit;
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
