<?php
/** SpotPlayer operator workspace. Existing issuance/payment engines remain authoritative. */
defined( 'ABSPATH' ) || exit;

function mm_academy_support_ready(): bool { return get_option( 'mm_academy_support_schema' ) === '1'; }
add_action( 'init', static function () {
    if ( mm_academy_support_ready() ) { return; }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = $wpdb->prefix . 'mm_license_support';
    $collate = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        user_id bigint unsigned NOT NULL,
        course_id bigint unsigned NOT NULL,
        license_scope varchar(24) NOT NULL DEFAULT '',
        open_key char(64) DEFAULT NULL,
        state varchar(20) NOT NULL DEFAULT 'new',
        reason text NOT NULL,
        reply text NOT NULL,
        reviewer_id bigint unsigned NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY open_key (open_key),
        KEY state_page (state,id),
        KEY user_course (user_id,course_id,license_scope,id)
    ) $collate;" );
    $index = $wpdb->get_row( "SHOW INDEX FROM $table WHERE Key_name='open_key'", ARRAY_A );
    if ( $index && (int) $index['Non_unique'] === 0 && $wpdb->get_var( "SHOW COLUMNS FROM $table LIKE 'reply'" ) === 'reply' ) { update_option( 'mm_academy_support_schema', '1', false ); }
}, 12 );
function mm_academy_support_states(): array { return array( 'new'=>'جدید', 'reviewing'=>'در حال بررسی', 'resolved'=>'حل‌شده', 'closed'=>'بسته‌شده' ); }
function mm_academy_support_license( int $user, int $course, string $scope ): ?array {
    global $wpdb;
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s", $user, $course, $scope ), ARRAY_A ) ?: null;
}
function mm_academy_support_submit( int $user, int $course, string $scope, string $reason ) {
    if ( ! mm_academy_support_ready() || get_option( 'mm_academy_access_schema' ) !== '4' ) { return new WP_Error( 'schema', 'بخش پشتیبانی هنوز آماده نیست.' ); }
    if ( ! $user || ! mm_academy_owned_sections( $user, $course, $scope ) ) { return new WP_Error( 'ownership', 'دسترسی آموزشی متعلق به حساب شما نیست.' ); }
    global $wpdb;
    $table = $wpdb->prefix . 'mm_license_support';
    $key = hash( 'sha256', $user . ':' . $course . ':' . $scope );
    $now = current_time( 'mysql', true );
    $reason = wp_html_excerpt( sanitize_textarea_field( $reason ), 500, '' );
    $written = $wpdb->query( $wpdb->prepare( "INSERT INTO $table (user_id,course_id,license_scope,open_key,reason,reply,created_at,updated_at) VALUES (%d,%d,%s,%s,%s,'',%s,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)", $user, $course, $scope, $key, $reason, $now, $now ) );
    if ( false === $written ) { return new WP_Error( 'database', 'درخواست ذخیره نشد؛ دوباره تلاش کنید.' ); }
    $id = (int) $wpdb->insert_id;
    if ( ! $id ) { return new WP_Error( 'database', 'شناسه درخواست دریافت نشد.' ); }
    if ( 1 === $written ) {
        $license = mm_academy_support_license( $user, $course, $scope );
        mm_academy_event( 'support_new', (int) ( $license['id'] ?? 0 ), '', 'new', 0, $user );
        $email = sanitize_email( (string) get_option( 'admin_email' ) );
        if ( $email ) { wp_mail( $email, 'آکادمی: درخواست بررسی لایسنس #' . $id, admin_url( 'admin.php?page=mm-academy-support&ticket_id=' . $id ) ); }
    }
    return $id;
}
function mm_academy_support_transition( int $id, string $operation, string $reply ) {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! mm_academy_support_ready() ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
    global $wpdb;
    $table = $wpdb->prefix . 'mm_license_support';
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $id ), ARRAY_A );
    if ( ! $row ) { return new WP_Error( 'missing', 'درخواست یافت نشد.' ); }
    $license = mm_academy_support_license( (int) $row['user_id'], (int) $row['course_id'], $row['license_scope'] );
    $reply = wp_html_excerpt( sanitize_textarea_field( $reply ), 1000, '' );
    if ( $operation === 'review' && $row['state'] === 'new' ) { $target = 'reviewing'; }
    elseif ( $operation === 'resolve' && $row['state'] === 'reviewing' && $license && $license['state'] === 'active' && $license['remote_id'] && $license['license_key'] && mm_academy_owned_sections( (int) $row['user_id'], (int) $row['course_id'], $row['license_scope'] ) && $reply !== '' ) { $target = 'resolved'; }
    elseif ( $operation === 'close' && $row['state'] === 'reviewing' && $reply !== '' ) { $target = 'closed'; }
    else { return new WP_Error( 'transition', 'مرحله مجاز نیست؛ برای حل‌شده، لایسنس فعال و پاسخ به دانشجو لازم است.' ); }
    $actor = get_current_user_id();
    // Compare-and-set: a second operator cannot silently overwrite the first decision.
    $changed = $wpdb->update( $table, array( 'state'=>$target, 'reply'=>$reply, 'reviewer_id'=>$actor, 'updated_at'=>current_time( 'mysql', true ), 'open_key'=> $target === 'reviewing' ? $row['open_key'] : null ), array( 'id'=>$id, 'state'=>$row['state'] ) );
    if ( 1 !== $changed ) { return new WP_Error( 'conflict', 'وضعیت تغییر کرده یا ذخیره ناموفق بود؛ صفحه را تازه کنید.' ); }
    mm_academy_event( 'support_' . $target, (int) ( $license['id'] ?? 0 ), $row['state'], $target, 0, $actor );
    if ( $target !== 'reviewing' ) {
        $user = get_userdata( $row['user_id'] );
        if ( $user && is_email( $user->user_email ) ) { wp_mail( $user->user_email, 'نتیجه درخواست لایسنس #' . $id, 'نتیجه در حساب کاربری، بخش آموزش‌های من، قابل مشاهده است.' . "\n" . wc_get_account_endpoint_url( 'my-courses' ) ); }
    }
    return true;
}
add_action( 'admin_post_mm_spot_support_manage', static function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'دسترسی مجاز نیست.', '', array( 'response'=>403 ) ); }
    $id = absint( $_POST['ticket_id'] ?? 0 ); check_admin_referer( 'mm_spot_ticket_' . $id );
    $result = mm_academy_support_transition( $id, sanitize_key( mm_academy_replacement_input( 'operation' ) ), mm_academy_replacement_input( 'reply' ) );
    if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response'=>409, 'back_link'=>true ) ); }
    if ( function_exists( 'mm_academy_desk_return' ) ) { mm_academy_desk_return( 'tickets' ); }
    wp_safe_redirect( mm_academy_spot_url( 'support', array( 'ticket_id'=>$id, 'saved'=>1 ) ) ); exit;
} );
function mm_academy_support_student_status( array $license ): void {
    if ( ! mm_academy_support_ready() || (int) $license['user_id'] !== get_current_user_id() ) { return; }
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT id,state,reply,updated_at FROM {$wpdb->prefix}mm_license_support WHERE user_id=%d AND course_id=%d AND license_scope=%s ORDER BY id DESC LIMIT 1", $license['user_id'], $license['course_id'], $license['license_scope'] ), ARRAY_A );
    if ( ! $row ) { return; }
    echo '<p class="mm-device-notice" role="status">درخواست پشتیبانی #' . (int) $row['id'] . ' — ' . esc_html( mm_academy_support_states()[$row['state']] ?? $row['state'] ) . ( $row['reply'] ? ' — ' . esc_html( $row['reply'] ) : '' ) . '</p>';
}
function mm_academy_spot_url( string $tab = 'spot', array $args = array() ): string {
    return add_query_arg( array_merge( array( 'page'=>'mm-academy-' . $tab ), $args ), admin_url( 'admin.php' ) );
}
function mm_academy_spot_header( string $active ): void {
    echo '<nav class="mm-spot-nav" aria-label="پشتیبانی"><a class="is-active" href="' . esc_url( admin_url( 'admin.php?page=mm-academy' ) ) . '">بازگشت به جدول دانشجویان</a>';
    if ( ! in_array( $active, array( 'settings', 'spot-guide' ), true ) ) {
        echo '<a href="https://panel.spotplayer.ir/" target="_blank" rel="noopener noreferrer">پنل اسپات‌پلیر ↗</a>';
    }
    echo '</nav>';
}
add_action( 'admin_menu', static function () {
    add_submenu_page( 'mm-academy', 'مرکز اسپات‌پلیر', 'مرکز اسپات‌پلیر', 'manage_woocommerce', 'mm-academy-spot', 'mm_academy_spot_dashboard', 1 );
    add_submenu_page( 'mm-academy', 'درخواست لایسنس', 'درخواست لایسنس', 'manage_woocommerce', 'mm-academy-support', 'mm_academy_support_page' );
    add_submenu_page( 'mm-academy', 'ظرفیت اضافه', 'ظرفیت اضافه', 'manage_woocommerce', 'mm-academy-activations', 'mm_academy_spot_activations' );
    add_submenu_page( 'mm-academy', 'تاریخچه اسپات‌پلیر', 'تاریخچه اسپات‌پلیر', 'manage_woocommerce', 'mm-academy-history', 'mm_academy_spot_history' );
}, 36 );
add_action( 'admin_enqueue_scripts', static function ( $hook ) {
    if ( strpos( $hook, 'mm-academy' ) !== false ) { wp_enqueue_style( 'mm-academy-spot-admin', MM_ACADEMY_URL . 'assets/spot-admin.css', array(), MM_ACADEMY_VERSION ); }
} );
function mm_academy_spot_arg( string $key ): string { return isset( $_GET[$key] ) && is_string( $_GET[$key] ) ? sanitize_text_field( wp_unslash( $_GET[$key] ) ) : ''; }
function mm_academy_spot_page_number(): int { return max( 1, min( 100000, absint( mm_academy_spot_arg( 'paged' ) ) ) ); }
function mm_academy_spot_pager( string $tab, int $page, int $count, int $limit, array $args = array() ): void {
    echo '<div class="mm-spot-pager">';
    if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( mm_academy_spot_url( $tab, array_merge( $args, array( 'paged'=>$page-1 ) ) ) ) . '">قبلی</a> '; }
    echo '<span>صفحه ' . (int) $page . '</span> ';
    if ( $count === $limit ) { echo '<a class="button" href="' . esc_url( mm_academy_spot_url( $tab, array_merge( $args, array( 'paged'=>$page+1 ) ) ) ) . '">بعدی</a>'; }
    echo '</div>';
}
function mm_academy_spot_dashboard(): void {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    global $wpdb;
    echo '<div class="wrap mm-spot-workspace" dir="rtl">'; mm_academy_spot_header( 'spot' );
    if ( ! mm_academy_support_ready() || ! mm_academy_operations_ready() || get_option( 'mm_academy_access_schema' ) !== '4' || get_option( 'mm_academy_activation_schema' ) !== '3' ) { echo '<div class="notice notice-error"><p>جدول‌های عملیاتی آماده نیستند. دسترسی ساخت جدول پایگاه داده را بررسی کنید.</p></div></div>'; return; }
    $cards = array(
        array('درخواست جدید لایسنس', "SELECT COUNT(*) FROM {$wpdb->prefix}mm_license_support WHERE state='new'", 'support', array('state'=>'new')),
        array('در حال بررسی', "SELECT COUNT(*) FROM {$wpdb->prefix}mm_license_support WHERE state='reviewing'", 'support', array('state'=>'reviewing')),
        array('لایسنس نیازمند اقدام', "SELECT COUNT(*) FROM {$wpdb->prefix}mm_licenses WHERE state IN ('needs_review','error','sync_rejected','needs_configuration','revocation_required')", 'access', array('state'=>'attention')),
        array('تعویض در جریان', "SELECT COUNT(*) FROM {$wpdb->prefix}mm_device_replacements WHERE state NOT IN ('completed','rejected')", 'replacements', array('state'=>'open')),
        array('ظرفیت / پرداخت نیازمند پیگیری', "SELECT COUNT(*) FROM {$wpdb->prefix}mm_activation_requests WHERE state IN ('pending','reserved','creating','refund_review')", 'activations', array('state'=>'open')),
        array('لایسنس فعال', "SELECT COUNT(*) FROM {$wpdb->prefix}mm_licenses WHERE state='active'", 'access', array('state'=>'active')),
    );
    echo '<div class="mm-spot-metrics">'; foreach ( $cards as [$label,$sql,$tab,$args] ) { $count=$wpdb->get_var($sql); echo '<a href="' . esc_url( mm_academy_spot_url($tab,$args) ) . '"><span>' . esc_html($label) . '</span><strong>' . ( $count === null ? '—' : esc_html(number_format_i18n((int)$count)) ) . '</strong><small>مشاهده و پیگیری ←</small></a>'; } echo '</div>';
    $settings=mm_academy_settings(); $key=( defined('MM_SPOTPLAYER_API_KEY') && MM_SPOTPLAYER_API_KEY ) || !empty($settings['spot_api_key']);
    echo '<section class="mm-spot-panel"><h2>مسیر رسیدگی استاندارد</h2><div class="mm-spot-steps"><span>۱. دریافت درخواست</span><span>۲. بررسی خرید و لایسنس</span><span>۳. همگام‌سازی / تطبیق</span><span>۴. پاسخ و بستن</span></div><p>در نتیجه نامشخص، اول پنل مدرس را بررسی کنید. ایجاد دوباره فقط پس از تأیید عدم صدور مجاز است.</p><p>کلید API: <strong>' . ( $key ? 'تنظیم شده (اتصال زنده بررسی نشده)' : 'تنظیم نشده' ) . '</strong> · مانده اعتبار و دستگاه‌های واقعاً فعال در پنل رسمی بررسی می‌شوند.</p></section>';
    echo '<section class="mm-spot-panel"><h2>آخرین درخواست‌ها</h2>'; $rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}mm_license_support WHERE state IN ('new','reviewing') ORDER BY id DESC LIMIT 6",ARRAY_A); if (!$rows) { echo '<p>درخواست بازی برای نمایش نیست.</p>'; } foreach ((array)$rows as $r) { echo '<p><a href="' . esc_url(mm_academy_spot_url('support',array('ticket_id'=>$r['id']))) . '">#' . (int)$r['id'] . ' — ' . esc_html(mm_academy_scoped_title((int)$r['user_id'],(int)$r['course_id'],$r['license_scope'])) . '</a> · ' . esc_html(mm_academy_support_states()[$r['state']]) . '</p>'; } echo '</section></div>';
}
function mm_academy_support_page(): void {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    echo '<div class="wrap mm-spot-workspace" dir="rtl">'; mm_academy_spot_header('support');
    if ( ! mm_academy_support_ready() || get_option('mm_academy_access_schema') !== '4' ) { echo '<p>جدول پشتیبانی آماده نیست.</p></div>'; return; }
    global $wpdb; $table=$wpdb->prefix.'mm_license_support'; $states=mm_academy_support_states(); $state=mm_academy_spot_arg('state'); $q=mm_academy_spot_arg('q'); $id=absint(mm_academy_spot_arg('ticket_id')); $lid=absint(mm_academy_spot_arg('license_id')); $page=mm_academy_spot_page_number();
    $where='1=1'; if (isset($states[$state])) { $where.=$wpdb->prepare(' AND t.state=%s',$state); } if ($q!=='') { $like='%'.$wpdb->esc_like($q).'%'; $where.=$wpdb->prepare(' AND (t.id=%d OR t.user_id=%d OR t.course_id=%d OR u.display_name LIKE %s OR u.user_email LIKE %s)',absint($q),absint($q),absint($q),$like,$like); } if ($lid) { $where.=$wpdb->prepare(" AND EXISTS (SELECT 1 FROM {$wpdb->prefix}mm_licenses l WHERE l.id=%d AND l.user_id=t.user_id AND l.course_id=t.course_id AND l.license_scope=t.license_scope)",$lid); } if ($id) { $where=$wpdb->prepare('t.id=%d',$id); }
    $rows=$wpdb->get_results($wpdb->prepare("SELECT t.*,u.display_name FROM $table t LEFT JOIN {$wpdb->users} u ON u.ID=t.user_id WHERE $where ORDER BY t.id DESC LIMIT 20 OFFSET %d",$id?0:($page-1)*20),ARRAY_A);
    echo '<h1>درخواست‌های بررسی لایسنس</h1><p>این درخواست به‌تنهایی کلید جدید یا دستگاه اضافه ایجاد نمی‌کند.</p>'; if (mm_academy_spot_arg('saved')) { echo '<div class="notice notice-success"><p>وضعیت ذخیره شد.</p></div>'; }
    echo '<form class="mm-spot-filter" method="get"><input type="hidden" name="page" value="mm-academy-support"><input type="hidden" name="license_id" value="'.(int)$lid.'"><label>جستجو <input name="q" value="'.esc_attr($q).'" placeholder="شماره، دانشجو، ایمیل"></label><label>وضعیت <select name="state"><option value="">همه</option>'; foreach($states as $k=>$v){echo '<option value="'.esc_attr($k).'" '.selected($state,$k,false).'>'.esc_html($v).'</option>';} echo '</select></label><button class="button">جستجو</button><a href="'.esc_url(mm_academy_spot_url('support')).'">پاک کردن فیلتر</a></form>';
    if (!$rows) { echo '<p>درخواستی پیدا نشد.</p>'; }

    foreach ( (array) $rows as $r ) { mm_academy_support_admin_card( $r ); }
    if (!$id) { mm_academy_spot_pager('support',$page,count((array)$rows),20,array('state'=>$state,'q'=>$q,'license_id'=>$lid)); } echo '</div>';
}

/** Multiple forms share the nonce field name, but must not duplicate the HTML id. */
function mm_academy_spot_nonce_field( string $action ): void {
    echo str_replace( ' id="_wpnonce"', '', wp_nonce_field( $action, '_wpnonce', true, false ) );
}

function mm_academy_support_admin_card( array $r, bool $desk = false ): void {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    $id = (int) $r['id'];
    $user_id = (int) $r['user_id'];
    $course_id = (int) $r['course_id'];
    $scope = (string) $r['license_scope'];
    $state = $r['state'];
    $license = mm_academy_support_license( $user_id, $course_id, $scope );
    $reviewer = $r['reviewer_id'] ? get_userdata( $r['reviewer_id'] ) : null;
    $can_resolve = 'reviewing' === $state && $license && 'active' === $license['state']
        && $license['remote_id'] && $license['license_key'] && mm_academy_owned_sections( $user_id, $course_id, $scope );
    ?>
    <article class="<?php echo $desk ? 'mm-desk-record' : 'mm-spot-panel'; ?>">
        <?php if ( ! $desk ) : ?>
            <div class="mm-spot-cardhead">
                <div>
                    <small>درخواست #<?php echo $id; ?></small>
                    <h2><?php echo esc_html( mm_academy_scoped_title( $user_id, $course_id, $scope ) ); ?></h2>
                    <p>دانشجو <?php echo esc_html( $r['display_name'] ?: '#' . $user_id ); ?></p>
                </div>
                <strong class="mm-spot-state"><?php echo esc_html( mm_academy_support_states()[ $state ] ?? $state ); ?></strong>
            </div>
            <?php $switch = mm_academy_switch_link( $user_id, 'ticket', $id ); if ( $switch ) { echo '<p>' . $switch . '</p>'; } ?>
        <?php endif; ?>
        <p class="mm-desk-facts">
            <span><strong>ثبت درخواست</strong> <?php echo esc_html( get_date_from_gmt( $r['created_at'] ) ); ?></span>
            <?php if ( $r['reviewer_id'] ) : ?>
                <span><strong>آخرین بررسی</strong> <?php echo esc_html( $reviewer ? $reviewer->display_name : '#' . $r['reviewer_id'] ); ?></span>
            <?php endif; ?>
            <?php if ( $license ) : ?>
                <span><strong>لایسنس</strong> <?php echo esc_html( mm_academy_event_state( $license['state'] ) ); ?></span>
                <?php if ( $desk ) : ?>
                    <?php echo mm_academy_desk_license_link( $user_id, (int) $license['id'] ); ?>
                <?php else : ?>
                    <a class="button" href="<?php echo esc_url( mm_academy_spot_url( 'access', array( 'license_id' => $license['id'] ) ) ); ?>">پرونده لایسنس و سفارش‌ها</a>
                <?php endif; ?>
            <?php endif; ?>
        </p>
        <p><strong>پیام دانشجو</strong><br><?php echo nl2br( esc_html( $r['reason'] ?: 'درخواست بررسی مجدد کلید' ) ); ?></p>
        <?php if ( $r['reply'] ) : ?>
            <p><strong>پاسخ پشتیبانی</strong><br><?php echo nl2br( esc_html( $r['reply'] ) ); ?></p>
        <?php endif; ?>
        <?php if ( ! $license ) : ?>
            <p>لایسنس پیدا نشد. ابتدا سفارش پرداخت‌شده را در ووکامرس تطبیق دهید.</p>
        <?php elseif ( 'reviewing' === $state && ! $can_resolve ) : ?>
            <p>برای ثبت وضعیت «حل‌شده»، ابتدا دسترسی دانشجو و فعال بودن لایسنس همین دوره را بررسی کنید.</p>
        <?php endif; ?>
        <?php if ( in_array( $state, array( 'new', 'reviewing' ), true ) ) : ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php mm_academy_spot_nonce_field( 'mm_spot_ticket_' . $id ); ?>
                <input type="hidden" name="action" value="mm_spot_support_manage">
                <input type="hidden" name="ticket_id" value="<?php echo $id; ?>">
                <?php if ( 'new' === $state ) : ?>
                    <button class="button button-primary" name="operation" value="review">شروع بررسی</button>
                <?php else : ?>
                    <label>پاسخ به دانشجو<textarea name="reply" rows="3" maxlength="1000" required></textarea></label>
                    <p class="description">دانشجو این پاسخ را می‌بیند. کلید لایسنس یا اطلاعات محرمانه را در پاسخ ننویسید.</p>
                    <div class="mm-desk-actions">
                        <?php if ( $can_resolve ) : ?>
                            <button class="button button-primary" name="operation" value="resolve">ارسال پاسخ و ثبت حل‌شده</button>
                        <?php endif; ?>
                        <button class="button" name="operation" value="close" data-mm-confirm="پاسخ برای دانشجو ثبت و درخواست بسته شود؟">بستن با توضیح</button>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </article>
    <?php
}
function mm_academy_spot_activations(): void {
    if ( ! current_user_can('manage_woocommerce') ) { return; }
    echo '<div class="wrap mm-spot-workspace" dir="rtl">'; mm_academy_spot_header('activations'); echo '<h1>خرید ظرفیت دستگاه اضافه</h1><p>افزایش فقط از سفارش معتبر پرداخت‌شده اعمال می‌شود؛ این نما وضعیت را نشان می‌دهد و پرداخت را دستی تغییر نمی‌دهد.</p>';
    if (get_option('mm_academy_activation_schema')!=='3' || get_option('mm_academy_access_schema')!=='4') {echo '<p>جدول آماده نیست.</p></div>';return;}
    global $wpdb; $page=mm_academy_spot_page_number(); $state=mm_academy_spot_arg('state'); $q=mm_academy_spot_arg('q'); $states=array('open'=>'در جریان','reserved'=>'رزرو','creating'=>'ساخت فاکتور','pending'=>'منتظر پرداخت','paid'=>'پرداخت‌شده','refund_review'=>'بررسی بازپرداخت','refunded'=>'بازپرداخت','canceled'=>'لغوشده'); $where='1=1'; if ($state==='open') {$where.=" AND a.state IN ('pending','reserved','creating','refund_review')";} elseif(isset($states[$state])){$where.=$wpdb->prepare(' AND a.state=%s',$state);} if ($q!==''){$like='%'.$wpdb->esc_like($q).'%';$where.=$wpdb->prepare(' AND (a.id=%d OR a.order_id=%d OR a.user_id=%d OR u.display_name LIKE %s OR u.user_email LIKE %s)',absint($q),absint($q),absint($q),$like,$like);}
    $rows=$wpdb->get_results($wpdb->prepare("SELECT a.*,u.display_name FROM {$wpdb->prefix}mm_activation_requests a LEFT JOIN {$wpdb->users} u ON u.ID=a.user_id WHERE $where ORDER BY a.id DESC LIMIT 25 OFFSET %d",($page-1)*25),ARRAY_A);
    echo '<form class="mm-spot-filter" method="get"><input type="hidden" name="page" value="mm-academy-activations"><label>جستجو <input name="q" value="'.esc_attr($q).'"></label><label>وضعیت <select name="state"><option value="">همه</option>';foreach($states as $k=>$v){echo '<option value="'.esc_attr($k).'" '.selected($state,$k,false).'>'.esc_html($v).'</option>';}echo '</select></label><button class="button">نمایش</button></form><div class="mm-spot-table"><table class="widefat striped"><thead><tr><th>درخواست</th><th>دانشجو / دوره</th><th>پلتفرم</th><th>وضعیت</th><th>فاکتور</th><th>لایسنس</th></tr></thead><tbody>';
    foreach((array)$rows as $r){$order=$r['order_id']?wc_get_order($r['order_id']):null;$license=mm_academy_support_license((int)$r['user_id'],(int)$r['course_id'],$r['license_scope']);echo '<tr><td>#'.(int)$r['id'].'</td><td>'.esc_html($r['display_name']?:'#'.$r['user_id']).'<br>'.esc_html(mm_academy_scoped_title((int)$r['user_id'],(int)$r['course_id'],$r['license_scope'])).'</td><td>'.esc_html(mm_academy_platforms()[$r['platform']]??$r['platform']).'</td><td>'.esc_html($states[$r['state']]??$r['state']).'</td><td>'.($order?'<a href="'.esc_url($order->get_edit_order_url()).'">#'.(int)$r['order_id'].'</a> · '.wp_kses_post(wc_price($order->get_total(),array('currency'=>$order->get_currency()))):'—').'</td><td>'.($license?'<a href="'.esc_url(mm_academy_spot_url('access',array('license_id'=>$license['id']))).'">پرونده</a>':'—').'</td></tr>';}
    if (!$rows){echo '<tr><td colspan="6">رکوردی یافت نشد.</td></tr>';}echo '</tbody></table></div>';mm_academy_spot_pager('activations',$page,count((array)$rows),25,array('state'=>$state,'q'=>$q));echo '</div>';
}
function mm_academy_spot_history(): void {
    if (!current_user_can('manage_woocommerce')){return;}echo '<div class="wrap mm-spot-workspace" dir="rtl">';mm_academy_spot_header('history');echo '<h1>تاریخچه عملیات</h1><p>گزارش محلی؛ بدون کلید API و متن خام پاسخ سرویس.</p>';if(!mm_academy_operations_ready()){echo '<p>جدول آماده نیست.</p></div>';return;}
    global $wpdb;$page=mm_academy_spot_page_number();$id=absint(mm_academy_spot_arg('license_id'));$where=$id?$wpdb->prepare(' WHERE license_id=%d',$id):'';$rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mm_academy_events $where ORDER BY id DESC LIMIT 50 OFFSET %d",($page-1)*50),ARRAY_A);
    echo '<form class="mm-spot-filter" method="get"><input type="hidden" name="page" value="mm-academy-history"><label>شماره داخلی لایسنس <input type="number" min="1" name="license_id" value="'.esc_attr($id?:'').'"></label><button class="button">نمایش</button></form><div class="mm-spot-table"><table class="widefat striped"><thead><tr><th>زمان</th><th>عملیات</th><th>وضعیت</th><th>اپراتور</th><th>پرونده</th></tr></thead><tbody>';foreach((array)$rows as $r){$actor=$r['actor_id']?get_userdata($r['actor_id']):null;echo '<tr><td>'.esc_html(get_date_from_gmt($r['created_at'])).'</td><td>'.esc_html(mm_academy_event_title($r['event_code'])).($r['http_status']?' · HTTP '.(int)$r['http_status']:'').'</td><td>'.esc_html(mm_academy_event_state($r['previous_state']).' ← '.mm_academy_event_state($r['new_state'])).'</td><td>'.esc_html($actor?$actor->display_name:($r['actor_id']?'#'.$r['actor_id']:'سیستم')).'</td><td>'.($r['license_id']?'<a href="'.esc_url(mm_academy_spot_url('access',array('license_id'=>$r['license_id']))).'">#'.(int)$r['license_id'].'</a>':'—').($r['request_id']?' · <a href="'.esc_url(mm_academy_spot_url('replacements',array('request_id'=>$r['request_id']))).'">تعویض #'.(int)$r['request_id'].'</a>':'').'</td></tr>'; }if(!$rows){echo '<tr><td colspan="5">رویدادی یافت نشد.</td></tr>';}echo '</tbody></table></div>';mm_academy_spot_pager('history',$page,count((array)$rows),50,array('license_id'=>$id));echo '</div>';
}
