<?php
/** Course catalogue and exact money arithmetic. Sections are not Woo products. */
defined( 'ABSPATH' ) || exit;

function mm_academy_is_course( $product_id ): bool {
	return 'yes' === get_post_meta( (int) $product_id, '_mm_academy_enabled', true );
}

function mm_academy_sections( $product_id ): array {
	$value = get_post_meta( (int) $product_id, '_mm_academy_sections', true );
	return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
}

/** Missing mode is the original, independently sold chapter model. */
function mm_academy_is_bundle( int $product_id ): bool {
	return 'bundle' === get_post_meta( $product_id, '_mm_academy_delivery_mode', true );
}

/** Every bundle component is a distinct SpotPlayer course. Empty range means the whole course. */
function mm_academy_bundle_limits( array $sections, int $minimum = 2 ) {
	$limits = array();
	if ( count( $sections ) > 200 ) { return new WP_Error( 'mm_bundle_mapping', 'تعداد دوره‌های مجموعه بیش از حد مجاز است.' ); }
	foreach ( $sections as $section ) {
		if ( ! is_array( $section ) || ! is_string( $section['spot_course_id'] ?? null ) || ! is_string( $section['spot_indices'] ?? '' ) ) { return new WP_Error( 'mm_bundle_mapping', 'اطلاعات دوره‌های مجموعه معتبر نیست.' ); }
		$spot = strtolower( (string) ( $section['spot_course_id'] ?? '' ) );
		$range = (string) ( $section['spot_indices'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{24}$/D', $spot ) || isset( $limits[$spot] ) || ( $range !== '' && $range !== '0-' && ! mm_academy_valid_indices( $range ) ) ) {
			return new WP_Error( 'mm_bundle_mapping', 'هر بخش مجموعه باید شناسه مستقل و معتبر اسپات‌پلیر و محدوده معتبر داشته باشد.' );
		}
		$limits[$spot] = $range === '' ? '0-' : $range;
	}
	if ( count( $limits ) < $minimum ) { return new WP_Error( 'mm_bundle_mapping', $minimum === 1 ? 'حداقل یک دوره مستقل معتبر لازم است.' : 'مجموعه باید دست‌کم دو دوره مستقل فعال داشته باشد.' ); }
	ksort( $limits, SORT_STRING );
	return $limits;
}

/** A persisted order snapshot must be explicit and have unique stable component IDs. */
function mm_academy_bundle_snapshot_limits( array $sections, int $minimum = 2 ) {
	$seen = array();
	foreach ( $sections as $section ) {
		if ( ! is_array( $section ) || ! is_string( $section['id'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $section['id'] ) || isset( $seen[$section['id']] ) || ! is_string( $section['spot_indices'] ?? null ) || $section['spot_indices'] === '' ) {
			return new WP_Error( 'mm_bundle_mapping', 'نگاشت پارت‌های مجموعه در سفارش کامل و یکتا نیست.' );
		}
		$seen[$section['id']] = true;
	}
	return mm_academy_bundle_limits( $sections, $minimum );
}

function mm_academy_valid_currency( $currency ): bool {
	return in_array( $currency, array( 'IRR', 'USD' ), true );
}

/** Parse an explicit decimal amount into integer minor units. Empty is unavailable. */
function mm_academy_minor_units( $amount, string $currency ): ?int {
	if ( ! mm_academy_valid_currency( $currency ) || ! is_scalar( $amount ) ) {
		return null;
	}
	$amount = trim( strtr( (string) $amount, array( '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.' ) ) );
	$precision = 'USD' === $currency ? 2 : 0;
	$pattern = $precision ? '/^(0|[1-9][0-9]{0,10})(?:\.([0-9]{1,2}))?$/D' : '/^(0|[1-9][0-9]{0,12})$/D';
	if ( ! preg_match( $pattern, $amount, $matches ) ) {
		return null;
	}
	return (int) $matches[1] * ( $precision ? 100 : 1 ) + ( $precision ? (int) str_pad( $matches[2] ?? '', 2, '0' ) : 0 );
}

function mm_academy_decimal( int $minor, string $currency ): string {
	return 'USD' === $currency ? intdiv( $minor, 100 ) . '.' . str_pad( (string) ( $minor % 100 ), 2, '0', STR_PAD_LEFT ) : (string) $minor;
}

/** Only closed numeric ranges are accepted; future content is never unlocked implicitly. */
function mm_academy_valid_indices( string $value ): bool {
	if ( '' === $value ) { return true; }
	if ( strlen( $value ) > 2000 || ! preg_match( '/^\d{1,5}(?:-\d{1,5})?(?:,\d{1,5}(?:-\d{1,5})?)*$/D', $value ) ) { return false; }
	if ( function_exists( 'mm_academy_access_indices' ) ) { return ! is_wp_error( mm_academy_access_indices( array( $value ) ) ); }
	$set = array();
	foreach ( explode( ',', $value ) as $range ) {
		$parts = array_map( 'intval', explode( '-', $range ) );
		$end = $parts[1] ?? $parts[0];
		if ( $end < $parts[0] || $end - $parts[0] > 4999 ) { return false; }
		for ( $i = $parts[0]; $i <= $end; $i++ ) { $set[$i] = true; }
		if ( count( $set ) > 5000 ) { return false; }
	}
	return true;
}

function mm_academy_catalog_version( int $product_id ): string {
	$data = array( mm_academy_sections( $product_id ), get_post_meta( $product_id, '_mm_academy_full_irr', true ), get_post_meta( $product_id, '_mm_academy_full_usd', true ), get_post_meta( $product_id, '_mm_spot_course_id', true ) );
	if ( mm_academy_is_bundle( $product_id ) ) { $data[] = 'bundle-v3'; }
	return hash( 'sha256', wp_json_encode( $data ) );
}

function mm_academy_available_sections( int $product_id ): array {
	return array_values( array_filter( mm_academy_sections( $product_id ), static fn( $row ) => ! empty( $row['enabled'] ) && empty( $row['archived'] ) && is_string( $row['id'] ?? null ) && preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $row['id'] ) ) );
}

/** A bundle may be saved before its configuration is complete. Sales stay closed. */
function mm_academy_bundle_setup_errors( array $rows, array $prices ): array {
	$active = array_values( array_filter( $rows, static fn( $r ) => ! empty( $r['enabled'] ) && empty( $r['archived'] ) ) );
	$errors = array();
	if ( count( $active ) < 2 ) { $errors[] = 'مجموعه باید دست‌کم دو دوره مستقل فعال داشته باشد.'; }
	$seen = array();
	foreach ( $active as $row ) {
		$title = (string) ( $row['title'] ?? '' );
		$id = strtolower( (string) ( $row['spot_course_id'] ?? '' ) );
		$range = (string) ( $row['spot_indices'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{24}$/D', $id ) ) { $errors[] = 'شناسه اسپات‌پلیر دوره «' . $title . '» را وارد یا اصلاح کنید.'; }
		elseif ( isset( $seen[$id] ) ) { $errors[] = 'شناسه اسپات‌پلیر دوره «' . $title . '» تکراری است.'; }
		$seen[$id] = true;
		if ( $range !== '' && $range !== '0-' && ! mm_academy_valid_indices( $range ) ) { $errors[] = 'محدوده محتوای دوره «' . $title . '» معتبر نیست.'; }
	}
	$limits = mm_academy_bundle_limits( $active );
	if ( ! $errors && is_wp_error( $limits ) ) { $errors[] = $limits->get_error_message(); }
	$has_price = false;
	foreach ( array( 'IRR', 'USD' ) as $currency ) {
		$key = 'price_' . strtolower( $currency );
		if ( null !== mm_academy_minor_units( $prices['_mm_academy_full_' . strtolower( $currency )] ?? '', $currency ) ) { $has_price = true; }
		foreach ( $active as $row ) { if ( null !== mm_academy_minor_units( $row[$key] ?? '', $currency ) ) { $has_price = true; } }
	}
	if ( ! $has_price ) { $errors[] = 'حداقل یک قیمت برای مجموعه یا دوره‌های آن وارد کنید.'; }
	return $errors;
}

function mm_academy_bundle_setup_pending( int $product_id ): bool {
	if ( ! mm_academy_is_bundle( $product_id ) ) { return false; }
	return (bool) mm_academy_bundle_setup_errors( mm_academy_sections( $product_id ), array(
		'_mm_academy_full_irr' => get_post_meta( $product_id, '_mm_academy_full_irr', true ),
		'_mm_academy_full_usd' => get_post_meta( $product_id, '_mm_academy_full_usd', true ),
	) );
}

/**
 * Authoritative server quote. Every value is read from the catalogue and account.
 * @return array|WP_Error Full/selected purchase snapshot, before Woo coupons/tax.
 */
function mm_academy_quote( int $product_id, array $selected, string $mode, string $currency, int $user_id = 0 ) {
	$product = wc_get_product( $product_id );
	if ( ! $product || ! $product->is_type( 'simple' ) || ! mm_academy_is_course( $product_id ) || 'publish' !== $product->get_status() || get_post_field( 'post_password', $product_id ) ) {
		return new WP_Error( 'mm_course_unavailable', 'این آموزش در حال حاضر قابل خرید نیست.' );
	}
	if ( ! mm_academy_valid_currency( $currency ) || ! in_array( $mode, array( 'full', 'selected' ), true ) ) {
		return new WP_Error( 'mm_selection_invalid', 'نوع خرید یا واحد پرداخت معتبر نیست.' );
	}
	$rows = mm_academy_available_sections( $product_id );
	if ( ! $rows ) { return new WP_Error( 'mm_sections_empty', 'سرفصل‌های این آموزش هنوز برای ثبت‌نام آماده نشده‌اند.' ); }
	$owned = $user_id && function_exists( 'mm_academy_owned_sections' ) ? mm_academy_owned_sections( $user_id, $product_id ) : array();
	$owned = array_map( 'strval', is_array( $owned ) ? $owned : array() );
	$bundle = mm_academy_is_bundle( $product_id );
	if ( $bundle ) {
		if ( count( array_unique( array_column( $rows, 'id' ) ) ) !== count( $rows ) ) { return new WP_Error( 'mm_bundle_mapping', 'شناسه پارت‌های مجموعه تکراری است.' ); }
		$limits = mm_academy_bundle_limits( $rows );
		if ( is_wp_error( $limits ) ) { return $limits; }
		if ( mm_academy_bundle_setup_pending( $product_id ) ) { return new WP_Error( 'mm_course_not_ready', 'ثبت‌نام این مجموعه هنوز باز نشده است.' ); }
	}
	foreach ( $selected as $selected_id ) {
		if ( ! is_string( $selected_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $selected_id ) ) { return new WP_Error( 'mm_selection_invalid', 'شناسه سرفصل معتبر نیست.' ); }
	}
	$selected = array_values( array_unique( $selected ) );
	if ( count( $selected ) > 200 || ( 'selected' === $mode && ! $selected ) ) {
		return new WP_Error( 'mm_selection_empty', 'حداقل یک سرفصل را انتخاب کنید.' );
	}
	$available = array_column( $rows, 'id' );
	if ( 'selected' === $mode && array_diff( $selected, $available ) ) {
		return new WP_Error( 'mm_section_unknown', 'یکی از سرفصل‌های انتخابی تغییر کرده است؛ صفحه را تازه کنید.' );
	}
	if ( 'selected' === $mode && array_intersect( $selected, $owned ) ) {
		return new WP_Error( 'mm_section_owned', 'یکی از این سرفصل‌ها را قبلاً خریده‌اید؛ انتخاب خود را اصلاح کنید.' );
	}
	$currency_key = 'price_' . strtolower( $currency );
	$chosen = array(); $sum = 0; $missing = false;
	foreach ( $rows as $row ) {
		if ( in_array( (string) $row['id'], $owned, true ) ) { continue; }
		if ( 'selected' === $mode && ! in_array( (string) $row['id'], $selected, true ) ) { continue; }
		$minor = mm_academy_minor_units( $row[ $currency_key ] ?? '', $currency );
		if ( null === $minor ) { $missing = true; }
		$sum += $minor ?? 0;
		$chosen[] = array( 'id' => (string) $row['id'], 'title' => (string) $row['title'], 'price' => null === $minor ? '' : mm_academy_decimal( $minor, $currency ), 'spot_indices' => (string) ( $row['spot_indices'] ?? '' ) );
		if ( $bundle ) {
			$spot = strtolower( (string) $row['spot_course_id'] );
			$chosen[count($chosen)-1]['spot_course_id'] = $spot;
			$chosen[count($chosen)-1]['spot_indices'] = $limits[$spot];
		}
	}
	if ( ! $chosen ) { return new WP_Error( 'mm_already_owned', 'تمام سرفصل‌های انتخابی در حساب شما فعال است.' ); }
	$total = $sum;
	if ( 'full' === $mode ) {
		$full = mm_academy_minor_units( get_post_meta( $product_id, '_mm_academy_full_' . strtolower( $currency ), true ), $currency );
		if ( null === $full ) { return new WP_Error( 'mm_full_unpriced', $bundle ? 'فروش مجموعه در واحد انتخاب‌شده فعال نیست.' : 'خرید کامل این آموزش در واحد انتخاب‌شده فعال نیست؛ سرفصل‌های دلخواه را انتخاب کنید.' ); }
		$has_owned = (bool) array_intersect( $available, $owned );
		if ( $has_owned && $missing ) { return new WP_Error( 'mm_upgrade_unpriced', 'برای تکمیل این دوره، قیمت سرفصل‌های باقی‌مانده باید مشخص شود. با پشتیبانی تماس بگیرید.' ); }
		// Upgrade purchases never cost more than the bundle or remaining individual sections.
		$total = $has_owned ? min( $full, $sum ) : $full;
	} elseif ( $missing ) {
		return new WP_Error( 'mm_section_unpriced', 'قیمت یکی از سرفصل‌ها در واحد انتخاب‌شده ثبت نشده است.' );
	}
	$quote = array(
		'version' => 1, 'course_id' => $product_id, 'course_title' => $product->get_name(), 'mode' => $mode,
		'currency' => $currency, 'spot_course_id' => (string) get_post_meta( $product_id, '_mm_spot_course_id', true ),
		'sections' => $chosen, 'total' => mm_academy_decimal( $total, $currency ),
		'catalog_version' => mm_academy_catalog_version( $product_id ), 'includes_future_sections' => false,
	);
	if ( $bundle ) {
		$quote['version'] = 3;
		$quote['delivery_mode'] = 'bundle';
		$quote['spot_course_id'] = '';
	}
	return $quote;
}

function mm_academy_quote_fingerprint( array $quote ): string {
	return hash_hmac( 'sha256', wp_json_encode( $quote ), wp_salt( 'auth' ) );
}

function mm_academy_money( $amount, $currency = null ): string {
	$currency = $currency ?: mm_academy_currency();
	return wc_price( $amount, array( 'currency' => $currency, 'decimals' => 'IRR' === $currency ? 0 : 2 ) );
}
