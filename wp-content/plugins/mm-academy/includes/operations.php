<?php
/** Persistent operational history. Only internal codes and record IDs enter the log. */
defined( 'ABSPATH' ) || exit;

function mm_academy_operations_install(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	if ( 'retry_after' !== $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_licenses LIKE 'retry_after'" ) ) {
		mm_academy_access_install();
	}
	$collate = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$wpdb->prefix}mm_device_replacements (
		id bigint unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint unsigned NOT NULL,
		license_id bigint unsigned NOT NULL,
		purchase_order_id bigint unsigned NOT NULL,
		payment_order_id bigint unsigned DEFAULT NULL,
		open_user bigint unsigned DEFAULT NULL,
		submission_key char(36) NOT NULL,
		remote_id varchar(40) NOT NULL,
		quantity smallint unsigned NOT NULL,
		free_units smallint unsigned NOT NULL DEFAULT 0,
		currency varchar(3) NOT NULL,
		amount_minor bigint unsigned NOT NULL DEFAULT 0,
		reason text NOT NULL,
		state varchar(24) NOT NULL DEFAULT 'new',
		reviewer_id bigint unsigned NOT NULL DEFAULT 0,
		revoked longtext NULL,
		quota_before text NULL,
		quota_target text NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		finished_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY open_user (open_user),
		UNIQUE KEY submission (user_id,submission_key),
		UNIQUE KEY payment_order (payment_order_id),
		KEY license_state (license_id,state),
		KEY user_history (user_id,finished_at),
		KEY state_page (state,id)
	) $collate;" );
	dbDelta( "CREATE TABLE {$wpdb->prefix}mm_academy_events (
		id bigint unsigned NOT NULL AUTO_INCREMENT,
		license_id bigint unsigned NOT NULL DEFAULT 0,
		request_id bigint unsigned NOT NULL DEFAULT 0,
		actor_id bigint unsigned NOT NULL DEFAULT 0,
		event_code varchar(48) NOT NULL,
		previous_state varchar(32) NOT NULL DEFAULT '',
		new_state varchar(32) NOT NULL DEFAULT '',
		http_status smallint unsigned NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY license_history (license_id,id),
		KEY request_history (request_id,id)
	) $collate;" );
	$indexes = $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}mm_device_replacements WHERE Non_unique=0", ARRAY_A );
	$keys = array();
	foreach ( (array) $indexes as $index ) {
		$keys[ $index['Key_name'] ][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
	}
	foreach ( $keys as &$columns ) { ksort( $columns ); }
	unset( $columns );
	if ( ( $keys['open_user'] ?? array() ) === array( 1 => 'open_user' )
		&& ( $keys['submission'] ?? array() ) === array( 1 => 'user_id', 2 => 'submission_key' )
		&& ( $keys['payment_order'] ?? array() ) === array( 1 => 'payment_order_id' )
		&& 'event_code' === $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_academy_events LIKE 'event_code'" )
		&& 'quota_target' === $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_device_replacements LIKE 'quota_target'" )
		&& 'retry_after' === $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_licenses LIKE 'retry_after'" )
	) {
		update_option( 'mm_academy_operations_schema', '2', false );
	}
}

function mm_academy_operations_ready(): bool {
	return '2' === get_option( 'mm_academy_operations_schema' );
}

add_action( 'init', static function () {
	if ( ! mm_academy_operations_ready() ) {
		mm_academy_operations_install();
	}
	if ( mm_academy_operations_ready() && ! get_option( 'mm_academy_devices_routes' ) ) {
		flush_rewrite_rules( false );
		update_option( 'mm_academy_devices_routes', '1', false );
	}
}, 10 );

add_filter( 'woocommerce_get_query_vars', static function ( array $vars ): array {
	$vars['manage-devices'] = 'manage-devices';
	return $vars;
} );
add_filter( 'woocommerce_endpoint_manage-devices_title', static fn(): string => 'مدیریت دستگاه‌ها' );

add_action( 'admin_notices', static function () {
	if ( current_user_can( 'manage_woocommerce' ) && ! mm_academy_operations_ready() ) {
		echo '<div class="notice notice-error"><p>آکادمی: جدول‌های مدیریت دستگاه و تاریخچه آماده نیستند. دسترسی ساخت جدول پایگاه‌داده را بررسی کنید.</p></div>';
	}
} );

function mm_academy_event( string $code, int $license_id, string $before = '', string $after = '', int $request_id = 0, int $actor_id = 0, int $http = 0 ): void {
	if ( ! mm_academy_operations_ready() ) {
		return;
	}
	global $wpdb;
	$wpdb->insert( $wpdb->prefix . 'mm_academy_events', array(
		'license_id' => $license_id, 'request_id' => $request_id, 'actor_id' => $actor_id,
		'event_code' => $code, 'previous_state' => $before, 'new_state' => $after,
		'http_status' => $http, 'created_at' => current_time( 'mysql', true ),
	) );
}

function mm_academy_event_history( string $scope, int $id ): void {
	if ( ! mm_academy_operations_ready() ) {
		return;
	}
	global $wpdb;
	$column = 'request' === $scope ? 'request_id' : 'license_id';
	$events = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_academy_events WHERE $column=%d ORDER BY id DESC LIMIT 50", $id ), ARRAY_A );
	echo '<details><summary>تاریخچهٔ عملیات</summary>';
	if ( ! $events ) {
		echo '<p class="description">هنوز عملیاتی ثبت نشده است.</p></details>';
		return;
	}
	echo '<ul>';
	foreach ( (array) $events as $event ) {
		$actor = $event['actor_id'] ? get_userdata( $event['actor_id'] ) : null;
		echo '<li>' . esc_html( get_date_from_gmt( $event['created_at'] ) . ' — ' . mm_academy_event_title( $event['event_code'] ) );
		if ( $event['previous_state'] !== $event['new_state'] ) {
			echo ' — ' . esc_html( mm_academy_event_state( $event['previous_state'] ) . ' ← ' . mm_academy_event_state( $event['new_state'] ) );
		}
		echo esc_html( $actor ? ' — ' . $actor->display_name : ' — سیستم' );
		if ( $event['http_status'] ) { echo ' — HTTP ' . (int) $event['http_status']; }
		echo '</li>';
	}
	echo '</ul></details>';
}

function mm_academy_event_title( string $code ): string {
	$labels = array(
		'create' => 'ارسال درخواست صدور', 'update' => 'ارسال به‌روزرسانی', 'created' => 'صدور تأیید شد',
		'updated' => 'به‌روزرسانی تأیید شد', 'uncertain' => 'نتیجهٔ درخواست نامشخص',
		'temporary' => 'اختلال موقت ارتباط', 'credit' => 'پاسخ مربوط به اعتبار حساب',
		'rejected' => 'رد درخواست در سرویس', 'configuration' => 'نیاز به اصلاح تنظیمات',
		'retry' => 'درخواست تلاش مجدد', 'retry-create' => 'تأیید عدم صدور و درخواست ساخت',
		'link' => 'ثبت دستی لایسنس', 'revoke-right' => 'لغو حق دسترسی', 'revoke-bundle' => 'لغو حق دسترسی مجموعه',
		'revoke-license' => 'تأیید ابطال لایسنس با حفظ خرید', 'issue-new' => 'درخواست صدور لایسنس جایگزین',
		'recover-license' => 'بازیابی پرونده از حق خرید فعال',
		'revoke_access' => 'ثبت لغو همهٔ حقوق دسترسی',
		'confirm-revoked' => 'تأیید لغو در پنل', 'replacement_new' => 'ثبت درخواست تعویض',
		'replacement_review' => 'شروع بررسی', 'replacement_approve' => 'تأیید درخواست',
		'replacement_paid' => 'ثبت پرداخت ووکامرس', 'replacement_payment_review' => 'پرداخت نیازمند بررسی',
		'replacement_proof' => 'ثبت تأیید لغو قطعی دستگاه‌ها', 'replacement_retry' => 'تلاش دوبارهٔ همگام‌سازی',
		'replacement_reject' => 'بستن درخواست', 'replacement_failed' => 'خطای همگام‌سازی دستگاه',
		'replacement_done' => 'ثبت ظرفیت نهایی همان لایسنس',
        'support_new'=>'ثبت درخواست بررسی لایسنس', 'support_reviewing'=>'شروع رسیدگی لایسنس', 'support_resolved'=>'حل درخواست لایسنس', 'support_closed'=>'بستن درخواست لایسنس',
	);
	return $labels[ $code ] ?? 'تغییر وضعیت';
}

function mm_academy_event_state( string $state ): string {
	$labels = array(
		'pending' => 'در صف', 'creating' => 'در حال صدور', 'syncing' => 'در حال همگام‌سازی', 'active' => 'فعال',
		'needs_review' => 'نیازمند بررسی', 'error' => 'خطای همگام‌سازی', 'sync_rejected' => 'رد همگام‌سازی در سرویس', 'needs_configuration' => 'در انتظار تنظیمات',
		'resolved'=>'حل‌شده', 'closed'=>'بسته‌شده', 'revocation_required' => 'در انتظار ابطال در پنل', 'revoked' => 'باطل‌شده', 'inactive' => 'غیرفعال',
	);
	return $labels[ $state ] ?? ( $state === '' ? '—' : mm_academy_replacement_state( $state ) );
}

function mm_academy_license_operation_notice( int $license_id, string $message ): void {
	$email = sanitize_email( (string) get_option( 'admin_email' ) );
	if ( $email !== '' ) {
		wp_mail( $email, 'آکادمی: بررسی همگام‌سازی اسپات‌پلیر', $message . "\n" . admin_url( 'admin.php?page=mm-academy-access&license_id=' . $license_id ) );
	}
}
