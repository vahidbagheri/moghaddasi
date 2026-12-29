<?php
/** A replacement preserves the purchased device allowance and the existing remote key. */
defined( 'ABSPATH' ) || exit;

function mm_academy_replacement_policy( int $user_id = 0 ): array {
	$settings = mm_academy_settings();
	$policy = array(
		'enabled' => ! empty( $settings['replace_enabled'] ),
		'free' => (int) ( $settings['replace_free'] ?? 1 ),
		'days' => (int) ( $settings['replace_days'] ?? 90 ),
		'max' => (int) ( $settings['replace_max'] ?? 2 ),
		'payment' => ! empty( $settings['replace_payment'] ),
		'phone' => ! empty( $settings['replace_phone'] ),
		'price_irr' => (string) ( $settings['replace_price_irr'] ?? '' ),
		'price_usd' => (string) ( $settings['replace_price_usd'] ?? '' ),
		'customer_message' => (string) ( $settings['replace_customer_message'] ?? '' ),
		'admin_message' => (string) ( $settings['replace_admin_message'] ?? '' ),
	);
	if ( $user_id ) {
		$override = get_user_meta( $user_id, '_mm_replacement_policy', true );
		foreach ( array( 'free', 'days' ) as $key ) {
			if ( isset( $override[ $key ] ) && $override[ $key ] !== '' ) {
				$policy[ $key ] = max( 0, (int) $override[ $key ] );
			}
		}
	}
	return $policy;
}

function mm_academy_replacement_license( int $id ): ?array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE id=%d", $id ), ARRAY_A ) ?: null;
}

function mm_academy_replacement_row( int $id ): ?array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_device_replacements WHERE id=%d", $id ), ARRAY_A ) ?: null;
}

function mm_academy_replacement_purchase( array $license ): int {
	global $wpdb;
	$orders = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT order_id FROM {$wpdb->prefix}mm_entitlements
		WHERE user_id=%d AND course_id=%d AND license_scope=%s AND state='active' ORDER BY order_id DESC",
		$license['user_id'], $license['course_id'], $license['license_scope']
	) );
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( mm_academy_order_payment_confirmed( $order ) && (int) $order->get_customer_id() === (int) $license['user_id']
			&& ( (float) $order->get_total_refunded() === 0.0 || (float) $order->get_remaining_refund_amount() > 0 ) ) {
			return (int) $id;
		}
	}
	return 0;
}

function mm_academy_replacement_course_titles( array $license ): array {
	global $wpdb;
	return (array) $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT section_title FROM {$wpdb->prefix}mm_entitlements
		WHERE user_id=%d AND course_id=%d AND license_scope=%s AND state='active' AND section_title<>''",
		$license['user_id'], $license['course_id'], $license['license_scope']
	) );
}

function mm_academy_replacement_usage( int $user_id, array $policy ): array {
	global $wpdb;
	$usage = $wpdb->get_row( $wpdb->prepare(
		"SELECT COALESCE(SUM(free_units),0) AS used, MAX(finished_at) AS latest FROM {$wpdb->prefix}mm_device_replacements WHERE user_id=%d AND state='completed'",
		$user_id
	), ARRAY_A );
	$last = empty( $usage['latest'] ) ? 0 : (int) strtotime( $usage['latest'] . ' UTC' );
	return array( 'free' => max( 0, $policy['free'] - (int) ( $usage['used'] ?? 0 ) ), 'next' => $last ? $last + $policy['days'] * DAY_IN_SECONDS : 0 );
}

function mm_academy_replacement_price( int $quantity, int $free, string $currency, array $policy ) {
	$paid = max( 0, $quantity - $free );
	if ( ! $paid || ! $policy['payment'] ) { return 0; }
	$unit = mm_academy_minor_units( $policy[ 'price_' . strtolower( $currency ) ], $currency );
	if ( null === $unit ) { return null; }
	$total = $unit * $paid;
	return mm_academy_minor_units( mm_academy_decimal( $total, $currency ), $currency ) === $total ? $total : null;
}

function mm_academy_replacement_submit( int $user_id, int $license_id, int $quantity, string $reason, string $key ) {
	if ( ! mm_academy_operations_ready() || ! $user_id ) { return new WP_Error( 'unavailable', 'ثبت درخواست در دسترس نیست.' ); }
	if ( ! preg_match( '/^[a-f0-9-]{36}$/D', $key ) || trim( $reason ) === '' || strlen( $reason ) > 1600 ) {
		return new WP_Error( 'invalid_request', 'دلیل تعویض و شناسه فرم معتبر لازم است.' );
	}
	global $wpdb;
	$table = $wpdb->prefix . 'mm_device_replacements';
	$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE user_id=%d AND submission_key=%s", $user_id, $key ) );
	if ( $existing ) { return (int) $existing; }
	$policy = mm_academy_replacement_policy( $user_id );
	$license = mm_academy_replacement_license( $license_id );
	if ( ! $policy['enabled'] || ! $license || (int) $license['user_id'] !== $user_id || 'active' !== $license['state'] || empty( $license['remote_id'] ) || empty( $license['license_key'] ) ) {
		return new WP_Error( 'unavailable', 'این لایسنس برای درخواست تعویض در دسترس نیست.' );
	}
	if ( $policy['phone'] && ! get_user_meta( $user_id, '_voiceweb_verified_phone', true ) ) {
		return new WP_Error( 'identity', 'شماره همراه حساب را با روش ورود یا تنظیمات امنیتی سایت تأیید کنید.' );
	}
	$purchase = mm_academy_replacement_purchase( $license );
	$quota = mm_academy_device_quota( $user_id, (int) $license['course_id'], $license );
	if ( ! $purchase || $quantity < 1 || $quantity > min( $policy['max'], $quota['p0'] ) ) {
		return new WP_Error( 'invalid_quantity', 'سفارش پرداخت‌شده و تعداد مجاز دستگاه را بررسی کنید.' );
	}
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE open_user=%d", $user_id ) ) ) {
		return new WP_Error( 'open', 'یک درخواست باز دارید. وضعیت آن را در همین صفحه پیگیری کنید.' );
	}
	$usage = mm_academy_replacement_usage( $user_id, $policy );
	if ( $usage['next'] > time() ) {
		return new WP_Error( 'cooldown', 'درخواست بعدی از ' . wp_date( get_option( 'date_format' ), $usage['next'] ) . ' قابل ثبت است.' );
	}
	$currency = mm_academy_currency();
	$free = min( $quantity, $usage['free'] );
	$amount = mm_academy_replacement_price( $quantity, $free, $currency, $policy );
	if ( null === $amount ) { return new WP_Error( 'unpriced', 'هزینه تعویض در واحد پرداخت فعلی تنظیم نشده است.' ); }
	$now = current_time( 'mysql', true );
	$inserted = $wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO $table (user_id,license_id,purchase_order_id,open_user,submission_key,remote_id,quantity,free_units,currency,amount_minor,reason,created_at,updated_at)
		SELECT user_id,id,%d,user_id,%s,remote_id,%d,%d,%s,%d,%s,%s,%s
		FROM {$wpdb->prefix}mm_licenses WHERE id=%d AND user_id=%d AND remote_id=%s AND state='active' AND lock_until<%d",
		$purchase, $key, $quantity, $free, $currency, $amount, $reason, $now, $now,
		$license_id, $user_id, $license['remote_id'], time()
	) );
	if ( 1 !== $inserted ) {
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE user_id=%d AND submission_key=%s", $user_id, $key ) );
		return $existing ? (int) $existing : new WP_Error( 'open', 'ثبت درخواست انجام نشد. درخواست‌های باز خود را بررسی کنید.' );
	}
	$id = (int) $wpdb->insert_id;
	mm_academy_event( 'replacement_new', $license_id, '', 'new', $id, $user_id );
	mm_academy_replacement_email( mm_academy_replacement_row( $id ), true );
	return $id;
}

function mm_academy_replacement_transition( array $request, string $state, string $event, array $changes = array(), int $actor = 0 ): bool {
	global $wpdb;
	$changes += array( 'state' => $state, 'updated_at' => current_time( 'mysql', true ) );
	if ( in_array( $state, array( 'completed', 'rejected' ), true ) ) {
		$changes['open_user'] = null;
		$changes['finished_at'] = $changes['updated_at'];
	}
	if ( 1 !== $wpdb->update( $wpdb->prefix . 'mm_device_replacements', $changes, array( 'id' => $request['id'], 'state' => $request['state'] ) ) ) {
		return false;
	}
	mm_academy_event( $event, (int) $request['license_id'], $request['state'], $state, (int) $request['id'], $actor );
	return true;
}

function mm_academy_replacement_email( ?array $request, bool $admin = false ): void {
	if ( ! $request ) { return; }
	$policy = mm_academy_replacement_policy();
	$user = $admin ? null : get_userdata( $request['user_id'] );
	$to = $admin ? get_option( 'admin_email' ) : ( $user->user_email ?? '' );
	$url = $admin ? admin_url( 'admin.php?page=mm-academy-replacements&request_id=' . (int) $request['id'] ) : wc_get_account_endpoint_url( 'manage-devices' );
	$message = $policy[ $admin ? 'admin_message' : 'customer_message' ];
	if ( is_email( $to ) ) {
		wp_mail( $to, 'آکادمی – درخواست تعویض دستگاه #' . (int) $request['id'], ( $message ? $message . "\n" : '' ) . mm_academy_replacement_state( $request['state'] ) . "\n" . $url );
	}
}

function mm_academy_replacement_order_matches( array $request, $order ): bool {
	return $order instanceof WC_Order
		&& (int) $order->get_id() === (int) $request['payment_order_id']
		&& (int) $order->get_customer_id() === (int) $request['user_id']
		&& (int) $order->get_meta( '_mm_replacement_request', true ) === (int) $request['id']
		&& $order->get_currency() === $request['currency']
		&& mm_academy_minor_units( $order->get_total(), $request['currency'] ) === (int) $request['amount_minor'];
}

function mm_academy_replacement_payment_valid( array $request ): bool {
	if ( ! (int) $request['amount_minor'] ) { return true; }
	$order = wc_get_order( (int) $request['payment_order_id'] );
	return mm_academy_replacement_order_matches( $request, $order ) && mm_academy_order_payment_confirmed( $order ) && (float) $order->get_total_refunded() === 0.0;
}

/** Reuse the reserved unpaid Woo order if configuring its invoice was interrupted. */
function mm_academy_replacement_invoice( array $request ) {
	global $wpdb;
	$table = $wpdb->prefix . 'mm_device_replacements';
	try {
		if ( $request['payment_order_id'] ) {
			$order = wc_get_order( $request['payment_order_id'] );
			if ( ! $order || $order->is_paid() || (int) $order->get_customer_id() !== (int) $request['user_id'] || $order->get_created_via() !== 'mm-academy-replacement' ) {
				return new WP_Error( 'invoice', 'فاکتور قبلی نیاز به بررسی دستی دارد.' );
			}
			if ( mm_academy_replacement_order_matches( $request, $order ) ) { return $order; }
			if ( $order->get_items( 'fee' ) ) { return new WP_Error( 'invoice', 'مبلغ فاکتور قبلی را در ووکامرس بررسی کنید.' ); }
		} else {
			$order = wc_create_order( array( 'customer_id' => (int) $request['user_id'], 'created_via' => 'mm-academy-replacement' ) );
			if ( is_wp_error( $order ) ) { return new WP_Error( 'invoice', 'ایجاد فاکتور ووکامرس ممکن نشد.' ); }
			if ( 1 !== $wpdb->update( $table, array( 'payment_order_id' => $order->get_id() ), array( 'id' => $request['id'], 'state' => 'reviewing', 'payment_order_id' => null ) ) ) {
				return new WP_Error( 'invoice', 'ثبت شماره فاکتور ممکن نشد. سفارش بدون مبلغ را بررسی کنید.' );
			}
		}
		$customer = new WC_Customer( (int) $request['user_id'] );
		$order->set_address( array(
			'first_name' => $customer->get_billing_first_name() ?: $customer->get_first_name(),
			'last_name' => $customer->get_billing_last_name() ?: $customer->get_last_name(),
			'email' => $customer->get_billing_email() ?: $customer->get_email(),
			'phone' => $customer->get_billing_phone(), 'country' => $customer->get_billing_country(),
		), 'billing' );
		$order->set_currency( $request['currency'] );
		$order->update_meta_data( '_mm_replacement_request', (int) $request['id'] );
		$amount = mm_academy_decimal( (int) $request['amount_minor'], $request['currency'] );
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'هزینهٔ تعویض دستگاه اسپات‌پلیر' );
		$fee->set_tax_status( 'none' );
		$fee->set_amount( $amount );
		$fee->set_total( $amount );
		$order->add_item( $fee );
		// WC's global precision can be different in admin-post.
		$order->set_total( $amount );
		$order->save();
		return $order;
	} catch ( Throwable $exception ) {
		return new WP_Error( 'invoice', 'ایجاد فاکتور ناموفق بود. شماره فاکتور را در مدیریت بررسی کنید و دوباره اقدام کنید.' );
	}
}

add_filter( 'woocommerce_valid_order_statuses_for_payment', static function ( $statuses, $order ) {
	if ( $order->get_created_via() !== 'mm-academy-replacement' ) { return $statuses; }
	$request = mm_academy_operations_ready() ? mm_academy_replacement_row( (int) $order->get_meta( '_mm_replacement_request', true ) ) : null;
	return $request && 'awaiting_payment' === $request['state'] && mm_academy_replacement_order_matches( $request, $order ) ? $statuses : array();
}, 10, 2 );

function mm_academy_replacement_order_paid( int $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->is_paid() || ! mm_academy_operations_ready() || ! $order->get_meta( '_mm_replacement_request', true ) ) { return; }
	$request = mm_academy_replacement_row( (int) $order->get_meta( '_mm_replacement_request', true ) );
	if ( ! $request || 'awaiting_payment' !== $request['state'] || ! mm_academy_replacement_payment_valid( $request ) ) { return; }
	if ( mm_academy_replacement_transition( $request, 'awaiting_revocation', 'replacement_paid' ) ) {
		$request['state'] = 'awaiting_revocation';
		mm_academy_replacement_email( $request, true );
	}
}
add_action( 'woocommerce_payment_complete', 'mm_academy_replacement_order_paid', 46 );
add_action( 'woocommerce_order_status_completed', 'mm_academy_replacement_order_paid', 46 );
add_action( 'woocommerce_order_status_processing', 'mm_academy_replacement_order_paid', 46 );

function mm_academy_replacement_order_interrupted( int $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order || ! mm_academy_operations_ready() || ! $order->get_meta( '_mm_replacement_request', true ) ) { return; }
	$request = mm_academy_replacement_row( (int) $order->get_meta( '_mm_replacement_request', true ) );
	if ( ! $request || (int) $request['payment_order_id'] !== $order_id ) { return; }
	if ( in_array( $request['state'], array( 'awaiting_payment', 'awaiting_revocation' ), true ) && mm_academy_replacement_transition( $request, 'payment_review', 'replacement_payment_review' ) ) {
		$request['state'] = 'payment_review';
		mm_academy_replacement_email( $request, true );
	} elseif ( in_array( $request['state'], array( 'applying', 'sync_error', 'completed' ), true ) ) {
		mm_academy_event( 'replacement_payment_review', (int) $request['license_id'], $request['state'], $request['state'], (int) $request['id'] );
		mm_academy_replacement_email( $request, true );
	}
}
add_action( 'woocommerce_order_refunded', 'mm_academy_replacement_order_interrupted', 46 );
add_action( 'woocommerce_order_status_cancelled', 'mm_academy_replacement_order_interrupted', 46 );

/** Confirmed credits count once, even if an absolute API edit was repeated. */
function mm_academy_replacement_credits( array $license, bool $with_pending = false ): array {
	$credits = array_fill_keys( array_keys( mm_academy_platforms() ), 0 );
	$seen = array();
	if ( ! mm_academy_operations_ready() || empty( $license['id'] ) || empty( $license['remote_id'] ) ) {
		return array( 'counts' => $credits, 'refs' => $seen, 'valid' => true );
	}
	global $wpdb;
	$states = $with_pending ? "'completed','applying','sync_error'" : "'completed'";
	$rows = $wpdb->get_col( $wpdb->prepare(
		"SELECT revoked FROM {$wpdb->prefix}mm_device_replacements WHERE license_id=%d AND remote_id=%s AND state IN ($states)",
		$license['id'], $license['remote_id']
	) );
	if ( ! empty( $wpdb->last_error ) ) {
		return array( 'counts' => $credits, 'refs' => $seen, 'valid' => false );
	}
	foreach ( $rows as $data ) {
		foreach ( (array) json_decode( $data, true ) as $ref => $platform ) {
			if ( ! isset( $seen[ $ref ] ) && isset( $credits[ $platform ] ) ) {
				$seen[ $ref ] = true;
				++$credits[ $platform ];
			}
		}
	}
	return array( 'counts' => $credits, 'refs' => $seen, 'valid' => true );
}

function mm_academy_replacement_cumulative( array $base, array $counts ): array {
	$base['p0'] += array_sum( $counts );
	foreach ( $counts as $platform => $quantity ) {
		$base[ $platform ] += $quantity;
	}
	return $base;
}

function mm_academy_replacement_pending( array $license ): ?array {
	if ( ! mm_academy_operations_ready() || empty( $license['remote_id'] ) ) { return null; }
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM {$wpdb->prefix}mm_device_replacements WHERE license_id=%d AND remote_id=%s AND state IN ('applying','sync_error') ORDER BY id LIMIT 1",
		$license['id'], $license['remote_id']
	), ARRAY_A ) ?: null;
}

function mm_academy_replacement_finish( array $request, array $device ): void {
	if ( ! mm_academy_replacement_payment_valid( $request ) ) {
		mm_academy_replacement_sync_failed( $request );
		return;
	}
	if ( mm_academy_replacement_transition( $request, 'completed', 'replacement_done', array( 'quota_target' => wp_json_encode( $device ) ) ) ) {
		$request['state'] = 'completed';
		mm_academy_replacement_email( $request );
	}
}

function mm_academy_replacement_proof( array $input, array $license, int $quantity ) {
	if ( empty( $input['confirmed_revocation'] ) || ! is_array( $input['device_ref'] ?? null ) || ! is_array( $input['platform'] ?? null ) ) {
		return new WP_Error( 'proof', 'لغو قطعی همهٔ دستگاه‌ها در پنل اسپات‌پلیر باید تأیید شود.' );
	}
	$refs = array();
	$platforms = mm_academy_platforms();
	for ( $i = 0; $i < $quantity; ++$i ) {
		$ref = $input['device_ref'][ $i ] ?? '';
		$platform = $input['platform'][ $i ] ?? '';
		if ( ! is_string( $ref ) || ! is_string( $platform ) || ! isset( $platforms[ $platform ] ) || ! preg_match( '/^[a-zA-Z0-9:_-]{4,100}$/D', trim( $ref ) ) ) {
			return new WP_Error( 'proof', 'مرجع ثابت و سیستم‌عامل هر دستگاه لغوشده را وارد کنید.' );
		}
		$hash = hash( 'sha256', $license['remote_id'] . ':' . strtolower( trim( $ref ) ) );
		if ( isset( $refs[ $hash ] ) ) { return new WP_Error( 'duplicate_device', 'هر دستگاه یک‌بار در درخواست ثبت می‌شود.' ); }
		$refs[ $hash ] = $platform;
	}
	return $refs;
}

function mm_academy_replacement_admin_operation( int $id, string $operation, array $input ) {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! mm_academy_operations_ready() ) {
		return new WP_Error( 'permission', 'دسترسی به عملیات درخواست مجاز نیست.' );
	}
	$request = mm_academy_replacement_row( $id );
	if ( ! $request ) { return new WP_Error( 'missing', 'درخواست پیدا نشد.' ); }
	global $wpdb;
	$table = $wpdb->prefix . 'mm_licenses';
	$token = wp_generate_uuid4();
	$claimed = $wpdb->query( $wpdb->prepare(
		"UPDATE $table SET lock_token=%s,lock_until=%d WHERE id=%d AND lock_until<%d",
		$token, time() + 90, $request['license_id'], time()
	) );
	if ( 1 !== $claimed ) { return new WP_Error( 'busy', 'درخواست یا لایسنس هم‌اکنون در حال پردازش است. دوباره بررسی کنید.' ); }
	$license_id = (int) $request['license_id'];
	$actor = get_current_user_id();
	try {
		$request = mm_academy_replacement_row( $id );
		$license = mm_academy_replacement_license( $license_id );
		if ( ! $request || ! $license || $license['lock_token'] !== $token ) {
			return new WP_Error( 'storage', 'درخواست و قفل لایسنس را دوباره بررسی کنید.' );
		}
		$state = $request['state'];
		$fields = array( 'reviewer_id' => $actor );
		$next = '';
		$allowed_close = in_array( $state, array( 'new', 'reviewing', 'payment_review' ), true ) || ( 'awaiting_revocation' === $state && ! (int) $request['amount_minor'] );
		if ( 'reject' === $operation && $allowed_close ) {
			$order = $request['payment_order_id'] ? wc_get_order( $request['payment_order_id'] ) : null;
			if ( $order && $order->is_paid() && (float) $order->get_remaining_refund_amount() > 0 ) {
				return new WP_Error( 'payment_review', 'برای بستن درخواست، ابتدا وجه پرداخت‌شده را در ووکامرس بررسی و تعیین تکلیف کنید.' );
			}
			$next = 'rejected';
		} elseif ( 'review' === $operation && 'new' === $state ) {
			$next = 'reviewing';
		} elseif ( 'payment_review' === $operation && 'payment_review' === $state ) {
			if ( ! mm_academy_replacement_payment_valid( $request ) ) {
				return new WP_Error( 'payment_review', 'فاکتور معتبر و پرداخت موفق برای بازگشایی لازم است.' );
			}
			$next = 'awaiting_revocation';
		} elseif ( 'approve' === $operation && 'reviewing' === $state ) {
			if ( ! $license || $license['remote_id'] !== $request['remote_id'] || 'active' !== $license['state'] || ! mm_academy_replacement_purchase( $license ) ) {
				return new WP_Error( 'inactive', 'سفارش و لایسنس فعال را پیش از تأیید بررسی کنید.' );
			}
			$next = 'awaiting_revocation';
			if ( (int) $request['amount_minor'] > 0 ) {
				$order = mm_academy_replacement_invoice( $request );
				if ( is_wp_error( $order ) ) { return $order; }
				$next = 'awaiting_payment';
			}
		} elseif ( 'proof' === $operation && 'awaiting_revocation' === $state ) {
			if ( ! $license || (int) $license['user_id'] !== (int) $request['user_id'] || 'active' !== $license['state'] || $license['remote_id'] !== $request['remote_id']
				|| ! mm_academy_replacement_purchase( $license ) || ! mm_academy_replacement_payment_valid( $request )
			) {
				return new WP_Error( 'inactive', 'پرداخت، مالکیت و همان لایسنس فعال را پیش از تغییر ظرفیت بررسی کنید.' );
			}
			$refs = mm_academy_replacement_proof( $input, $license, (int) $request['quantity'] );
			if ( is_wp_error( $refs ) ) { return $refs; }
			$credits = mm_academy_replacement_credits( $license, true );
			if ( ! $credits['valid'] ) { return new WP_Error( 'storage', 'تاریخچهٔ ظرفیت در دسترس نیست. دوباره تلاش کنید.' ); }
			if ( array_intersect_key( $refs, $credits['refs'] ) ) {
				return new WP_Error( 'duplicate_device', 'برای یکی از این دستگاه‌ها قبلاً ظرفیت جایگزین ثبت شده است.' );
			}
			$base = mm_academy_device_quota( (int) $license['user_id'], (int) $license['course_id'], $license );
			$before = mm_academy_replacement_cumulative( $base, $credits['counts'] );
			$target = mm_academy_replacement_cumulative( $before, array_count_values( $refs ) );
			foreach ( $target as $platform => $capacity ) {
				if ( $capacity > 99 || ( $capacity > $before[ $platform ] && ! $base[ $platform ] ) ) {
					return new WP_Error( 'capacity', 'سقف API یا پلتفرم‌های مجاز اجازهٔ این تغییر را نمی‌دهد. پنل اسپات‌پلیر را بررسی کنید.' );
				}
			}
			$fields += array( 'revoked' => wp_json_encode( $refs ), 'quota_before' => wp_json_encode( $before ), 'quota_target' => wp_json_encode( $target ) );
			$next = 'applying';
		} elseif ( 'retry' === $operation && in_array( $state, array( 'applying', 'sync_error' ), true ) ) {
			if ( ! $license || $license['remote_id'] !== $request['remote_id'] || ! mm_academy_replacement_payment_valid( $request ) || ! mm_academy_replacement_purchase( $license ) ) {
				return new WP_Error( 'inactive', 'فاکتور، مالکیت و شناسه لایسنس باید دوباره بررسی شوند.' );
			}
			if ( false === $wpdb->update( $table, array( 'attempts' => 0, 'retry_after' => 0, 'state' => 'pending' ), array( 'id' => $license_id, 'lock_token' => $token ) ) ) {
				return new WP_Error( 'storage', 'آماده‌سازی تلاش مجدد ممکن نشد.' );
			}
			$next = 'applying';
		}
		if ( ! $next ) { return new WP_Error( 'state', 'این اقدام در مرحلهٔ فعلی درخواست در دسترس نیست.' ); }
		if ( $state === $next ) {
			mm_academy_event( 'replacement_retry', $license_id, $state, $next, $id, $actor );
		} elseif ( ! mm_academy_replacement_transition( $request, $next, 'replacement_' . $operation, $fields, $actor ) ) {
			return new WP_Error( 'storage', 'وضعیت درخواست تغییر کرده است. آن را دوباره بررسی کنید.' );
		}
	} finally {
		$wpdb->update( $table, array( 'lock_token' => '', 'lock_until' => 0 ), array( 'id' => $license_id, 'lock_token' => $token ) );
	}
	if ( 'applying' === $next ) {
		mm_academy_access_queue( (int) $license['user_id'], (int) $license['course_id'], 0, $license['license_scope'] );
	} elseif ( in_array( $next, array( 'rejected', 'awaiting_payment', 'awaiting_revocation' ), true ) ) {
		$request['state'] = $next;
		mm_academy_replacement_email( $request );
	}
	return true;
}

function mm_academy_replacement_sync_failed( array $request ): void {
	if ( 'applying' === $request['state'] && mm_academy_replacement_transition( $request, 'sync_error', 'replacement_failed' ) ) {
		$request['state'] = 'sync_error';
		mm_academy_replacement_email( $request, true );
		mm_academy_replacement_email( $request );
	}
}
