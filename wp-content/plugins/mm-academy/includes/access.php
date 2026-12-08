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
        section_title varchar(255) NOT NULL DEFAULT '',
        spot_course_id varchar(40) NOT NULL DEFAULT '',
        spot_indices text NOT NULL,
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
        UNIQUE KEY customer_course (user_id,course_id)
    ) $collate;" );
    update_option( 'mm_academy_access_schema', '2', false );
}

add_action( 'init', function () {
    if ( get_option( 'mm_academy_access_schema' ) !== '2' ) { mm_academy_access_install(); }
    add_rewrite_endpoint( 'my-courses', EP_ROOT | EP_PAGES );
}, 8 );

function mm_academy_owned_sections( $user_id, $course_id ) {
    if ( ! $user_id || ! $course_id ) { return array(); }
    global $wpdb;
    return $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT section_id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active'",
        $user_id, $course_id
    ) );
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

function mm_academy_access_queue( $user_id, $course_id, $delay = 0 ) {
    $args = array( (int) $user_id, (int) $course_id );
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
        $course_id = (int) $purchase['course_id'];
        $line_refunded = abs( (float) $order->get_qty_refunded_for_item( $item_id ) ) >= (float) $item->get_quantity();
        $eligible = $order->is_paid() && ! $fully_refunded && ! $line_refunded;
        if ( ! $user_id ) { $order->add_order_note( 'فعال‌سازی دوره نیازمند انتساب سفارش به حساب کاربری است.' ); continue; }
        foreach ( $purchase['sections'] as $section ) {
            if ( empty( $section['id'] ) ) { continue; }
            if ( $eligible ) {
                $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->prefix}mm_entitlements (user_id,course_id,order_id,order_item_id,section_id,section_title,spot_course_id,spot_indices,state,created_at) VALUES (%d,%d,%d,%d,%s,%s,%s,%s,'active',%s)",
                    $user_id, $course_id, $order->get_id(), $item_id, $section['id'], $section['title'] ?? '', $purchase['spot_course_id'] ?? '', $section['spot_indices'] ?? '', current_time( 'mysql', true )
                ) );
            } else {
                $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}mm_entitlements SET state='refunded' WHERE order_item_id=%d AND section_id=%s AND state='active'", $item_id, $section['id'] ) );
            }
        }
        $changed[ $course_id ] = true;
    }
    foreach ( array_keys( $changed ) as $course_id ) {
        $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}mm_licenses (user_id,course_id,license_key,updated_at) VALUES (%d,%d,'',%s)", $user_id, $course_id, current_time( 'mysql', true ) ) );
        mm_academy_access_queue( $user_id, $course_id );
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

function mm_academy_sync_license( $user_id, $course_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'mm_licenses';
    $token = wp_generate_uuid4(); $now = time();
    $locked = $wpdb->query( $wpdb->prepare( "UPDATE $table SET lock_until=%d,lock_token=%s WHERE user_id=%d AND course_id=%d AND lock_until<%d", $now + 90, $token, $user_id, $course_id, $now ) );
    if ( ! $locked ) {
        if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE user_id=%d AND course_id=%d", $user_id, $course_id ) ) ) { mm_academy_access_queue( $user_id, $course_id, 120 ); }
        return;
    }
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id=%d AND course_id=%d", $user_id, $course_id ), ARRAY_A );
    $set = static function ( $data ) use ( $wpdb, $table, $row, $token ) {
        $data['updated_at'] = current_time( 'mysql', true );
        $wpdb->update( $table, $data, array( 'id' => $row['id'], 'lock_token' => $token ) );
    };
    try {
        if ( in_array( $row['state'], array( 'creating', 'needs_review' ), true ) ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'صدور قبلی نتیجه قطعی ندارد؛ لایسنس موجود را پیوند دهید یا عدم صدور را در پنل تأیید کنید.' ) ); return;
        }
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active' ORDER BY section_id,id", $user_id, $course_id ), ARRAY_A );
        if ( ! $rights ) {
            if ( $row['state'] === 'revoked' ) { return; }
            $set( array( 'state' => $row['remote_id'] ? 'revocation_required' : 'inactive', 'last_error' => $row['remote_id'] ? 'تمام حقوق لغو شده‌اند؛ لایسنس در پنل اسپات‌پلیر لغو شود. زمان اثر تابع تنظیم آفلاین است.' : '' ) ); return;
        }
        if ( in_array( $row['state'], array( 'revocation_required', 'revoked' ), true ) ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'پس از لغو کامل، فعال‌سازی مجدد باید با پنل تطبیق داده شود.' ) ); return;
        }
        $courses = array_unique( array_column( $rights, 'spot_course_id' ) );
        $spot = count( $courses ) === 1 ? reset( $courses ) : '';
        $indices = mm_academy_access_indices( array_column( $rights, 'spot_indices' ) );
        if ( ! preg_match( '/^[a-f0-9]{24}$/iD', $spot ) || is_wp_error( $indices ) || $indices === '' ) {
            $set( array( 'state' => 'needs_configuration', 'last_error' => 'شناسه دوره یا نگاشت دقیق محتوا در سفارش کامل نیست. اصلاح نگاشت با بررسی سفارش لازم است.' ) ); return;
        }
        if ( $row['remote_id'] && $row['spot_course_id'] !== $spot ) {
            $set( array( 'state' => 'needs_review', 'last_error' => 'دوره اسپات‌پلیر با لایسنس قبلی مطابقت ندارد.' ) ); return;
        }
        // A locked, per-owner snapshot preserves original device allowances after product edits.
        if ( empty( $row['policy_snapshot'] ) ) {
            $snapshot = mm_academy_device_policy( (int) $course_id );
            $saved = wp_json_encode( $snapshot );
            $set( array( 'policy_snapshot' => $saved ) );
            $row['policy_snapshot'] = $saved;
        }
        $device = mm_academy_device_quota( (int) $user_id, (int) $course_id, $row );
        $hash = mm_academy_license_applied_hash( $spot, $indices, $device );
        if ( $hash === $row['applied_hash'] && $row['remote_id'] ) { $set( array( 'state' => 'active', 'last_error' => '' ) ); return; }
        $settings = (array) get_option( 'mm_academy_settings', array() );
        if ( ! ( defined( 'MM_SPOTPLAYER_API_KEY' ) ? MM_SPOTPLAYER_API_KEY : ( $settings['spot_api_key'] ?? '' ) ) ) {
            $set( array( 'state' => 'needs_configuration', 'last_error' => 'کلید API اسپات‌پلیر در تنظیمات ثبت نشده است.' ) ); return;
        }
        $body = array( 'data' => array( 'limit' => array( $spot => $indices ) ), 'device' => $device );
        if ( ! $row['remote_id'] ) {
            $user = get_userdata( $user_id );
            if ( ! $user ) { $set( array( 'state' => 'needs_review', 'last_error' => 'حساب مالک لایسنس در دسترس نیست.' ) ); return; }
            $body += array(
                'course' => array( $spot ), 'name' => 'MM ' . $user_id . ' / ' . $course_id,
                'payload' => 'mm-user-' . $user_id . '-course-' . $course_id,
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
            if ( $row['remote_id'] && (int) $row['attempts'] < 5 ) { mm_academy_access_queue( $user_id, $course_id, min( 3600, 60 * ( 2 ** (int) $row['attempts'] ) ) ); }
            return;
        }
        $data = array( 'state' => 'active', 'spot_course_id' => $spot, 'applied_hash' => $hash, 'attempts' => 0, 'last_error' => '' );
        if ( ! $row['remote_id'] ) { $data['remote_id'] = $result['_id']; $data['license_key'] = $result['key']; }
        $set( $data );
        // Reconcile a payment/refund that arrived while the remote call was running.
        $latest = $wpdb->get_results( $wpdb->prepare( "SELECT spot_course_id,spot_indices FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active'", $user_id, $course_id ), ARRAY_A );
        $latest_indices = mm_academy_access_indices( array_column( $latest, 'spot_indices' ) );
        $latest_device = mm_academy_device_quota( (int) $user_id, (int) $course_id, $row );
        if ( ! $latest || is_wp_error( $latest_indices ) || $latest_indices !== $indices || array_diff( array_column( $latest, 'spot_course_id' ), array( $spot ) ) || $latest_device !== $device ) { mm_academy_access_queue( $user_id, $course_id, 120 ); }
    } finally {
        $wpdb->update( $table, array( 'lock_until' => 0, 'lock_token' => '' ), array( 'id' => $row['id'], 'lock_token' => $token ) );
    }
}
add_action( 'mm_academy_sync_license', 'mm_academy_sync_license', 10, 2 );

add_filter( 'woocommerce_account_menu_items', function ( $items ) {
    $result = array();
    foreach ( $items as $key => $label ) { $result[ $key ] = $label; if ( $key === 'dashboard' ) { $result['my-courses'] = 'آموزش‌های من'; } }
    return $result;
} );
add_action( 'woocommerce_account_my-courses_endpoint', function () {
    global $wpdb;
    $user_id = get_current_user_id();
    if ( ! $user_id ) { return; }
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d ORDER BY updated_at DESC",
        $user_id
    ), ARRAY_A );
    $active_count = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(DISTINCT course_id) FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND state='active'",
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
            "SELECT DISTINCT section_title FROM {$wpdb->prefix}mm_entitlements
            WHERE user_id=%d AND course_id=%d AND state='active'",
            $user_id, $row['course_id']
        ), ARRAY_A );
        if ( ! $rights ) { continue; }
        mm_academy_license_portal_card( $row );
        echo '<details class="mm-owned-sections"><summary><span>سرفصل‌های در دسترس</span><span class="mm-owned-sections__count">' . esc_html( number_format_i18n( count( $rights ) ) ) . ' بخش</span></summary><ul>';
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

add_filter( 'mm_academy_purchase_ready', function ( $ready, $quote ) {
    if ( is_wp_error( $ready ) ) { return $ready; }
    $settings = (array) get_option( 'mm_academy_settings', array() );
    $key = defined( 'MM_SPOTPLAYER_API_KEY' ) ? MM_SPOTPLAYER_API_KEY : ( $settings['spot_api_key'] ?? '' );
    if ( ! $key ) { return new WP_Error( 'delivery_unavailable', 'ثبت‌نام این آموزش هنوز فعال نشده است. لطفاً بعداً مراجعه کنید.' ); }
    $user_id = get_current_user_id();
    if ( $user_id && ! empty( $quote['course_id'] ) ) {
        global $wpdb;
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT spot_course_id,spot_indices FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active'", $user_id, $quote['course_id'] ), ARRAY_A );
        if ( array_diff( array_column( $rights, 'spot_course_id' ), array( $quote['spot_course_id'] ?? '' ) ) ) {
            return new WP_Error( 'delivery_mapping_changed', 'ساختار این آموزش با دسترسی قبلی شما تغییر کرده است. پیش از خرید جدید با پشتیبانی تماس بگیرید.' );
        }
        $indices = mm_academy_access_indices( array_merge( array_column( $rights, 'spot_indices' ), array_column( $quote['sections'] ?? array(), 'spot_indices' ) ) );
        if ( is_wp_error( $indices ) ) { return new WP_Error( 'delivery_mapping_limit', 'محدوده محتوای این خرید نیازمند بررسی پشتیبانی است.' ); }
        $state = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d", $user_id, $quote['course_id'] ) );
        if ( in_array( $state, array( 'needs_review', 'revocation_required', 'revoked' ), true ) ) {
            return new WP_Error( 'delivery_needs_review', 'دسترسی قبلی این آموزش در حال بررسی است. پیش از خرید جدید با پشتیبانی تماس بگیرید.' );
        }
    }
    return $ready;
}, 10, 2 );

add_action( 'admin_menu', function () {
    add_submenu_page( 'woocommerce', 'دسترسی آموزش‌ها', 'دسترسی آموزش‌ها', 'manage_woocommerce', 'mm-academy-access', 'mm_academy_access_admin' );
} );

function mm_academy_access_admin() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    global $wpdb;
    $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses ORDER BY updated_at DESC LIMIT 30 OFFSET %d", ( $page - 1 ) * 30 ), ARRAY_A );
    echo '<div class="wrap" dir="rtl"><h1>دسترسی آموزش‌ها</h1><p>پس از خطای نامشخص صدور، ابتدا پنل اسپات‌پلیر را بررسی کنید. کلید موجود را پیوند دهید؛ ایجاد دوباره فقط پس از تأیید عدم صدور مجاز است.</p>';
    foreach ( $rows as $row ) {
        $user = get_userdata( $row['user_id'] );
        echo '<div class="card" style="max-width:100%"><h2>' . esc_html( get_the_title( $row['course_id'] ) ) . ' — ' . esc_html( $user ? $user->display_name : '#' . $row['user_id'] ) . '</h2><p>وضعیت: <b>' . esc_html( $row['state'] ) . '</b></p><p>' . esc_html( $row['last_error'] ) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'mm_access_' . $row['id'] );
        echo '<input type="hidden" name="action" value="mm_academy_access"><input type="hidden" name="license_id" value="' . (int) $row['id'] . '"><button class="button" name="operation" value="retry">همگام‌سازی مجدد</button> ';
        if ( ! $row['remote_id'] ) { echo '<label><input type="checkbox" name="confirmed_absent" value="1"> در پنل بررسی کردم؛ لایسنس قبلی ساخته نشده است.</label> <button class="button" name="operation" value="retry-create">تلاش دوباره برای ایجاد</button>'; }
        elseif ( $row['state'] === 'needs_review' ) { echo '<label><input type="checkbox" name="confirmed_review" value="1"> مالک، دوره و فعال بودن همین لایسنس در پنل بررسی شد.</label>'; }
        echo '<details><summary>پیوند لایسنس موجود پس از تطبیق مالک و دوره در پنل</summary><p><input name="remote_id" placeholder="شناسه لایسنس" dir="ltr"><input name="remote_key" type="password" placeholder="کلید لایسنس" autocomplete="new-password" dir="ltr"></p><label><input type="checkbox" name="confirmed_owner" value="1"> مالک و دوره را در پنل تطبیق دادم.</label><button class="button" name="operation" value="link">ثبت لایسنس موجود</button></details>';
        if ( in_array( $row['state'], array( 'revocation_required', 'needs_review' ), true ) ) { echo '<p><label><input type="checkbox" name="confirmed_revoked" value="1"> لغو کامل را در پنل اسپات‌پلیر انجام دادم.</label> <button class="button" name="operation" value="confirm-revoked">ثبت تأیید لغو</button></p>'; }
        echo '</form><details><summary>حقوق دسترسی ثبت‌شده</summary><ul>';
        $rights = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d ORDER BY id DESC", $row['user_id'], $row['course_id'] ), ARRAY_A );
        foreach ( $rights as $right ) {
            echo '<li>' . esc_html( $right['section_title'] . ' — ' . $right['state'] ) . ' — سفارش #' . (int) $right['order_id'];
            if ( $right['state'] === 'active' ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">'; wp_nonce_field( 'mm_access_' . $row['id'] );
                echo '<input type="hidden" name="action" value="mm_academy_access"><input type="hidden" name="license_id" value="' . (int) $row['id'] . '"><input type="hidden" name="right_id" value="' . (int) $right['id'] . '"><button class="button" name="operation" value="revoke-right">لغو این حق دسترسی</button></form>';
            }
            echo '</li>';
        }
        echo '</ul></details></div>';
    }
    if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1 ) ) . '">قبلی</a> '; }
    if ( count( $rows ) === 30 ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1 ) ) . '">بعدی</a>'; }
    echo '</div>';
}

function mm_academy_access_admin_operation( $id, $op, $input ) {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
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
            $spots = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT spot_course_id FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND state='active'", $row['user_id'], $row['course_id'] ) );
            if ( count( $spots ) !== 1 || ! preg_match( '/^[a-f0-9]{24}$/iD', (string) $spots[0] ) ) { throw new RuntimeException( 'شناسه دوره در حقوق دسترسی معتبر و یکتا نیست.' ); }
            $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'remote_id' => $remote, 'license_key' => $key, 'spot_course_id' => $spots[0], 'applied_hash' => '', 'state' => 'pending', 'attempts' => 0 ), $where );
        } elseif ( $op === 'revoke-right' ) {
            $wpdb->update( $wpdb->prefix . 'mm_entitlements', array( 'state' => 'revoked' ), array( 'id' => absint( $input['right_id'] ?? 0 ), 'user_id' => $row['user_id'], 'course_id' => $row['course_id'] ) );
        } elseif ( $op === 'confirm-revoked' && ! empty( $input['confirmed_revoked'] ) && ! mm_academy_owned_sections( $row['user_id'], $row['course_id'] ) ) {
            $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'state' => 'revoked', 'last_error' => 'لغو در پنل توسط مدیر تأیید شد.' ), $where );
        } else { throw new RuntimeException( 'عملیات یا تأیید موردنیاز کامل نیست.' ); }
    } catch ( RuntimeException $exception ) {
        $error = new WP_Error( 'invalid_operation', $exception->getMessage() );
    } finally {
        $wpdb->update( $wpdb->prefix . 'mm_licenses', array( 'lock_until' => 0, 'lock_token' => '' ), $where );
    }
    if ( $error ) { return $error; }
    if ( $op !== 'confirm-revoked' ) { mm_academy_access_queue( $row['user_id'], $row['course_id'] ); }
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
