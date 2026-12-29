<?php
/** Support actions for one student's license scope. Purchase rights have their own lifecycle. */
defined( 'ABSPATH' ) || exit;

// Keep the upgrade additive. A failed upgrade must not disable delivery of existing purchases.
function mm_academy_license_history_ready(): bool {
    if ( '1' === get_option( 'mm_academy_license_history_schema' ) ) { return true; }
    global $wpdb;
    return 'revoked_history' === $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}mm_licenses LIKE 'revoked_history'" );
}

add_action( 'init', static function () {
    if ( '4' !== get_option( 'mm_academy_access_schema' ) || '1' === get_option( 'mm_academy_license_history_schema' ) ) { return; }
    global $wpdb;
    if ( ! mm_academy_license_history_ready() ) {
        $wpdb->query( "ALTER TABLE {$wpdb->prefix}mm_licenses ADD COLUMN revoked_history longtext NULL" );
    }
    if ( mm_academy_license_history_ready() ) { update_option( 'mm_academy_license_history_schema', '1', false ); }
}, 11 );

/** NULL indicates corrupt history. Never overwrite it or start a fresh generation in that case. */
function mm_academy_revoked_history( array $row ): ?array {
    if ( empty( $row['revoked_history'] ) ) { return array(); }
    $entries = json_decode( $row['revoked_history'], true );
    if ( ! is_array( $entries ) ) { return null; }
    foreach ( $entries as $entry ) {
        if ( ! isset( $entry['remote_id'], $entry['key_hash'], $entry['at'], $entry['actor'] ) ) { return null; }
    }
    return $entries;
}

/** Keep only the old identifier and a fingerprint, never a second copy of the key. */
function mm_academy_archive_license( array $row ): string {
    $history = mm_academy_revoked_history( $row );
    if ( null === $history || ! array_key_exists( 'revoked_history', $row ) ) {
        throw new RuntimeException( 'سابقهٔ ابطال در دسترس نیست. ساختار جدول لایسنس‌ها را بررسی کنید.' );
    }
    // Older versions retained both fields after confirming revocation.
    if ( $row['remote_id'] ) {
        $history[] = array(
            'remote_id' => strtolower( $row['remote_id'] ),
            'key_hash'  => hash( 'sha256', strtolower( $row['license_key'] ) ),
            'at'        => current_time( 'mysql', true ),
            'actor'     => get_current_user_id(),
        );
    }
    $value = wp_json_encode( $history );
    if ( ! $history || ! $value ) { throw new RuntimeException( 'سابقهٔ لایسنس قبلی کامل نیست.' ); }
    return $value;
}

function mm_academy_license_revision( array $row ): string {
    return wp_hash( wp_json_encode( array(
        $row['id'], $row['user_id'], $row['course_id'], $row['license_scope'], $row['state'],
        $row['remote_id'], $row['updated_at'], $row['revoked_history'] ?? null,
    ) ) );
}

function mm_academy_license_device_request( int $license_id ): int {
    global $wpdb;
    $open = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}mm_device_replacements WHERE license_id=%d AND open_user IS NOT NULL LIMIT 1", $license_id
    ) );
    return $wpdb->last_error ? -1 : (int) $open;
}

/** A revoked key still needs follow-up when the underlying purchase is active. */
function mm_academy_license_attention_sql( string $alias = 'l' ): string {
    global $wpdb;
    return "($alias.state IN ('needs_review','error','sync_rejected','needs_configuration','revocation_required')
        OR ($alias.state='revoked' AND EXISTS (
            SELECT 1 FROM {$wpdb->prefix}mm_entitlements own WHERE own.user_id=$alias.user_id AND own.course_id=$alias.course_id
            AND own.license_scope=$alias.license_scope AND own.state='active'
        )))";
}

/**
 * Serialize the short check-and-store step across different students. Two simultaneous
 * links must not assign one ID (or the same key with a different ID) twice.
 */
function mm_academy_claim_license_key( string $remote, string $key ): string {
    global $wpdb;
    $lock = 'mm-link-' . substr( hash( 'sha256', $wpdb->prefix ), 0, 48 );
    if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,3)', $lock ) ) ) {
        throw new RuntimeException( 'ثبت لایسنس دیگری در جریان است. دوباره بررسی کنید.' );
    }
    $fingerprint = hash( 'sha256', strtolower( $key ) );
    $duplicate = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}mm_licenses
         WHERE remote_id=%s OR (license_key<>'' AND SHA2(LOWER(license_key),256)=%s)
         OR revoked_history LIKE %s OR revoked_history LIKE %s LIMIT 1",
        $remote, $fingerprint, '%"remote_id":"' . strtolower( $remote ) . '"%', '%"key_hash":"' . $fingerprint . '"%'
    ) );
    if ( $duplicate || $wpdb->last_error ) {
        $message = $duplicate ? 'این شناسه یا کلید قبلاً ثبت یا باطل شده است. لایسنس دیگری را بررسی کنید.' : 'بررسی سوابق لایسنس ممکن نشد.';
        mm_academy_release_license_key( $lock );
        throw new RuntimeException( $message );
    }
    return $lock;
}

function mm_academy_release_license_key( string $lock ): void {
    global $wpdb;
    if ( $lock ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
}

function mm_academy_manual_license_key( array $input ): array {
    $remote = is_string( $input['remote_id'] ?? null ) ? strtolower( trim( $input['remote_id'] ) ) : '';
    $key = is_string( $input['remote_key'] ?? null ) ? trim( $input['remote_key'] ) : '';
    if ( ! preg_match( '/^[a-f0-9]{24}$/D', $remote ) || ! preg_match( '/^[!-~]{30,10000}$/D', $key ) || sanitize_text_field( $key ) !== $key ) {
        throw new RuntimeException( 'شناسهٔ ۲۴ کاراکتری و کلید کامل لایسنس را از پنل کپی کنید.' );
    }
    return array( $remote, $key );
}

/** Rebuild a missing row from a stored entitlement, without granting rights or scheduling a create. */
function mm_academy_recover_license_record( int $right_id ) {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! mm_academy_desk_ready() ) {
        return new WP_Error( 'permission', 'دسترسی به بازیابی لایسنس ممکن نیست.' );
    }
    global $wpdb;
    $right = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE id=%d AND state='active'", $right_id
    ), ARRAY_A );
    if ( ! $right || ! get_userdata( $right['user_id'] ) ) {
        return new WP_Error( 'missing', 'حق خرید فعال یا حساب دانشجو یافت نشد.' );
    }
    $purchase = wc_get_order_item_meta( (int) $right['order_item_id'], '_mm_purchase', true );
    $policy = $purchase['device_policy'] ?? null;
    if ( ! is_array( $policy ) || ! isset( $policy['included'] ) || ! is_array( $policy['platforms'] ?? null ) ) {
        $policy = mm_academy_device_policy( (int) $right['course_id'] );
    }
    $inserted = $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->prefix}mm_licenses (user_id,course_id,license_scope,license_key,state,last_error,policy_snapshot,updated_at)
         SELECT user_id,course_id,license_scope,'','needs_review',%s,%s,%s
         FROM {$wpdb->prefix}mm_entitlements WHERE id=%d AND state='active'",
        'ابتدا در پنل مدرس بررسی کنید که برای این خرید کلیدی صادر شده است یا خیر.',
        wp_json_encode( $policy ), current_time( 'mysql', true ), $right_id
    ) );
    if ( 1 !== $inserted ) { return new WP_Error( 'changed', 'رکورد ایجاد نشد یا قبلاً موجود است. پرونده را دوباره باز کنید.' ); }
    $id = (int) $wpdb->insert_id;
    mm_academy_event( 'recover-license', $id, '', 'needs_review', 0, get_current_user_id() );
    return $id;
}

function mm_academy_license_success( string $operation ): string {
    return match ( $operation ) {
        'revoke-license' => 'ابطال لایسنس ثبت شد. خرید دانشجو محفوظ است و می‌توانید لایسنس جایگزین صادر یا دستی ثبت کنید.',
        'confirm-revoked' => 'ابطال لایسنس ثبت شد.',
        'recover-license' => 'پروندهٔ لایسنس بازیابی شد. هنوز درخواست صدوری ارسال نشده است.',
        'issue-new', 'retry-create' => 'درخواست صدور در صف قرار گرفت. برای مشاهدهٔ نتیجه، پرونده را دوباره باز کنید.',
        'link' => 'لایسنس دستی ثبت شد. همگام‌سازی روی همین کلید انجام می‌شود.',
        'revoke-right', 'revoke-bundle' => 'لغو دسترسی ثبت شد. وضعیت لایسنس را پس از همگام‌سازی بررسی کنید.',
        default => 'عملیات ثبت شد. وضعیت نهایی را پس از همگام‌سازی بررسی کنید.',
    };
}

function mm_academy_access_admin_operation( $id, $op, $input ) {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
    if ( get_option( 'mm_academy_access_schema' ) !== '4' || ! mm_academy_operations_ready() ) { return new WP_Error( 'schema', 'ارتقای پایگاه داده تکمیل نشده است.' ); }
    global $wpdb;
    $table = $wpdb->prefix . 'mm_licenses';
    $token = wp_generate_uuid4();
    $claimed = $wpdb->query( $wpdb->prepare( "UPDATE $table SET lock_token=%s,lock_until=%d WHERE id=%d AND lock_until<%d", $token, time() + 90, $id, time() ) );
    if ( ! $claimed ) { return new WP_Error( 'busy', 'عملیات در حال اجراست یا رکورد وجود ندارد. دوباره بررسی کنید.' ); }
    $where = array( 'id' => $id, 'lock_token' => $token );
    $key_lock = '';
    $queue = true;
    try {
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d AND lock_token=%s", $id, $token ), ARRAY_A );
        if ( ! $row || ( isset( $input['revision'] ) && ! hash_equals( mm_academy_license_revision( $row ), (string) $input['revision'] ) ) ) {
            throw new RuntimeException( 'وضعیت لایسنس تغییر کرده است. پرونده را دوباره باز کنید.' );
        }
        $state = $row['state'];
        $scope = $row['license_scope'];
        $rights = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND license_scope=%s AND state='active' ORDER BY section_id,id",
            $row['user_id'], $row['course_id'], $scope
        ), ARRAY_A );
        if ( ! is_array( $rights ) || $wpdb->last_error ) { throw new RuntimeException( 'خواندن دسترسی‌های خرید ممکن نشد.' ); }
        $confirmed = static fn( $name ) => in_array( $input[ $name ] ?? null, array( '1', 1, true ), true );
        $review = in_array( $state, array( 'creating', 'needs_review' ), true );
        $revoked = 'revoked' === $state;
        $data = array( 'state' => 'pending', 'last_error' => '', 'attempts' => 0, 'retry_after' => 0 );
        if ( in_array( $op, array( 'revoke-license', 'confirm-revoked', 'issue-new', 'link' ), true ) ) {
            if ( ! array_key_exists( 'revoked_history', $row ) ) { throw new RuntimeException( 'ابتدا ارتقای جدول لایسنس‌ها را کامل کنید.' ); }
            if ( 'confirm-revoked' !== $op && mm_academy_license_device_request( $id ) ) { throw new RuntimeException( 'ابتدا وضعیت درخواست باز تعویض دستگاه را مشخص کنید.' ); }
        }
        if ( 'retry' === $op && $rights && ! $revoked && 'revocation_required' !== $state ) {
            if ( ! $row['remote_id'] && ! $confirmed( 'confirmed_absent' ) ) {
                throw new RuntimeException( 'برای صدور، نبود لایسنس فعال را در پنل تأیید کنید.' );
            }
            if ( $review && ( ! $row['remote_id'] || ! $confirmed( 'confirmed_review' ) ) ) {
                throw new RuntimeException( 'ابتدا نتیجهٔ صدور یا وضعیت لایسنس را در پنل تطبیق دهید.' );
            }
            // An explicit synchronization must actually refresh the remote limits.
            $data['applied_hash'] = '';
        } elseif ( 'retry-create' === $op && $rights && ! $row['remote_id'] && $review && $confirmed( 'confirmed_absent' ) ) {
            $data['applied_hash'] = '';
        } elseif ( ( 'revoke-license' === $op && $rights || 'confirm-revoked' === $op && ! $rights ) && ! $revoked && $confirmed( 'confirmed_revoked' ) ) {
            if ( ! $row['remote_id'] ) {
                // A timed-out creation may be found in the panel already cancelled.
                if ( ! $review || ! $confirmed( 'confirmed_owner' ) ) { throw new RuntimeException( 'برای ثبت ابطال، لایسنس قبلی را در پنل شناسایی کنید.' ); }
                list( $row['remote_id'], $row['license_key'] ) = mm_academy_manual_license_key( $input );
                $key_lock = mm_academy_claim_license_key( $row['remote_id'], $row['license_key'] );
            }
            $data['revoked_history'] = mm_academy_archive_license( $row );
            $data['state'] = 'revoked';
            $data['remote_id'] = $data['license_key'] = $data['applied_hash'] = '';
            $queue = false;
        } elseif ( 'issue-new' === $op && $revoked && $rights && $confirmed( 'confirmed_new' ) ) {
            $delivery = mm_academy_delivery_from_rights( $rights );
            if ( is_wp_error( $delivery ) ) { throw new RuntimeException( $delivery->get_error_message() ); }
            $data['revoked_history'] = mm_academy_archive_license( $row );
            $data['remote_id'] = $data['license_key'] = $data['applied_hash'] = '';
        } elseif ( 'link' === $op && $rights && $confirmed( 'confirmed_owner' ) ) {
            if ( ! $revoked && ( $row['remote_id'] || $row['license_key'] || 'revocation_required' === $state ) ) {
                throw new RuntimeException( 'برای جایگزینی، ابتدا ابطال لایسنس قبلی را ثبت کنید.' );
            }
            list( $remote, $key ) = mm_academy_manual_license_key( $input );
            $delivery = mm_academy_delivery_from_rights( $rights );
            if ( is_wp_error( $delivery ) ) { throw new RuntimeException( $delivery->get_error_message() ); }
            if ( $revoked ) { $data['revoked_history'] = mm_academy_archive_license( $row ); }
            $key_lock = mm_academy_claim_license_key( $remote, $key );
            $data += array(
                'remote_id' => $remote, 'license_key' => $key, 'applied_hash' => '',
                'spot_course_id' => $delivery['courses'][0],
                'spot_courses' => $delivery['bundle'] ? wp_json_encode( $delivery['courses'] ) : null,
            );
        } elseif ( 'revoke-right' === $op || ( 'revoke-bundle' === $op && $confirmed( 'confirmed_bundle' ) ) ) {
            $target = array( 'user_id' => $row['user_id'], 'course_id' => $row['course_id'], 'license_scope' => $scope, 'state' => 'active' );
            if ( 'revoke-right' === $op ) {
                $target['id'] = absint( $input['right_id'] ?? 0 );
                $right = array_column( $rights, null, 'id' )[ $target['id'] ] ?? null;
                if ( ! $right || ! empty( $right['bundle_manifest'] ) ) { throw new RuntimeException( 'لغو تکی این دسترسی ممکن نیست.' ); }
                $changed = $wpdb->update( $wpdb->prefix . 'mm_entitlements', array( 'state' => 'revoked' ), $target );
            } else {
                $changed = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}mm_entitlements SET state='revoked' WHERE user_id=%d AND course_id=%d AND state='active' AND license_scope=%s AND bundle_manifest<>''",
                    $row['user_id'], $row['course_id'], $scope
                ) );
            }
            if ( ! $changed ) { throw new RuntimeException( 'هیچ دسترسی فعالی تغییر نکرد.' ); }
            $data = array();
            $queue = ! $revoked;
        } else {
            throw new RuntimeException( 'عملیات با وضعیت فعلی سازگار نیست یا تأیید لازم ثبت نشده است.' );
        }
        if ( $data ) {
            $data['updated_at'] = current_time( 'mysql', true );
            if ( 1 !== mm_academy_store_license_fields( $data, $where ) ) { throw new RuntimeException( 'تغییر لایسنس ذخیره نشد. وضعیت فعلی را دوباره بررسی کنید.' ); }
        }
        mm_academy_event( $op, (int) $id, $state, $data['state'] ?? $state, 0, get_current_user_id() );
    } catch ( RuntimeException $exception ) {
        return new WP_Error( 'invalid_operation', $exception->getMessage() );
    } finally {
        mm_academy_release_license_key( $key_lock );
        $wpdb->update( $table, array( 'lock_until' => 0, 'lock_token' => '' ), $where );
    }
    if ( $queue ) { mm_academy_access_queue( $row['user_id'], $row['course_id'], 0, $scope ); }
    return true;
}
