<?php
/** Scoped, read-only customer support sessions. Never store a password or a raw token in the audit table. */
defined( 'ABSPATH' ) || exit;

function mm_academy_switch_enabled(): bool { return (bool) apply_filters( 'mm_academy_support_switch_enabled', true ); }
function mm_academy_switch_transport(): bool {
    // Explicit opt-in is useful for a local development host only.
    $home = wp_parse_url(home_url('/')); $admin = wp_parse_url(admin_url('/'));
    if ( empty($home['host']) || empty($admin['host']) || strcasecmp($home['host'],$admin['host']) !== 0 || ! function_exists('openssl_encrypt') || ! function_exists('openssl_decrypt') ) { return false; }
    return ( is_ssl() && ($home['scheme']??'') === 'https' && ($admin['scheme']??'') === 'https' ) || ( in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) && (bool) apply_filters( 'mm_academy_support_switch_allow_local_http', false ) );
}
function mm_academy_switch_operator( $user ): bool {
    return $user instanceof WP_User && $user->ID && user_can( $user, 'manage_options' ) && user_can( $user, 'edit_users' );
}
function mm_academy_switch_target( $user ): bool {
    if ( ! $user instanceof WP_User || ! $user->ID || is_super_admin( $user->ID ) || ! $user->roles || array_diff( $user->roles, array( 'customer', 'subscriber' ) ) ) { return false; }
    // Refuse custom elevated capabilities, even on a nominal customer role.
    return ! array_diff( array_keys( array_filter( $user->allcaps ) ), array( 'read', 'exist', 'level_0', 'customer', 'subscriber' ) );
}
function mm_academy_switch_can( $target ): bool {
    $actor = wp_get_current_user();
    return mm_academy_switch_enabled() && mm_academy_switch_operator( $actor ) && mm_academy_switch_target( $target ) && $actor->ID !== $target->ID && current_user_can( 'edit_user', $target->ID ) && ! mm_academy_switch_context();
}
function mm_academy_switch_cookie_name(): string { return 'mm_support_return_' . COOKIEHASH; }
function mm_academy_switch_cookie_value(): string {
    $name = mm_academy_switch_cookie_name();
    return isset( $_COOKIE[$name] ) && is_string( $_COOKIE[$name] ) ? wp_unslash( $_COOKIE[$name] ) : '';
}
function mm_academy_switch_cookie( string $value, int $expiry ): bool {
    // Host-only, available on both the account page and admin-post. No JavaScript access.
    return setcookie( mm_academy_switch_cookie_name(), $value, array( 'expires'=>$expiry, 'path'=>'/', 'secure'=>is_ssl(), 'httponly'=>true, 'samesite'=>'Strict' ) );
}
function mm_academy_switch_clear_cookie(): void { mm_academy_switch_cookie( '', time()-3600 ); unset( $_COOKIE[mm_academy_switch_cookie_name()] ); }
/** Encrypt the original signed cookie using a key bound to the temporary WP session token. */
function mm_academy_switch_seal( string $cookie, string $token ): string {
    $key = hash_hmac('sha256','mm-support-return:'.$token,wp_salt('auth'),true);
    $iv = random_bytes(12); $tag='';
    $encrypted = openssl_encrypt($cookie,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'mm-support-v1',16);
    return is_string($encrypted) ? base64_encode($iv.$tag.$encrypted) : '';
}
function mm_academy_switch_unseal( string $sealed, string $token ): string {
    $data=base64_decode($sealed,true);
    if(!is_string($data)||strlen($data)<=28||!$token){return '';}
    $key=hash_hmac('sha256','mm-support-return:'.$token,wp_salt('auth'),true);
    $value=openssl_decrypt(substr($data,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($data,0,12),substr($data,12,16),'mm-support-v1');
    return is_string($value)?$value:'';
}
function mm_academy_switch_token(): string {
    $token = wp_get_session_token();
    // Recognize a temporary admin-path token even if the logged-in cookie is missing or stale.
    $cookie = wp_parse_auth_cookie('',is_ssl()?'secure_auth':'auth');
    $admin_token=is_array($cookie)?(string)$cookie['token']:'';
    $id=get_current_user_id();
    if($id && $admin_token && $admin_token!==$token){
        $candidate=WP_Session_Tokens::get_instance($id)->get($admin_token);
        if(is_array($candidate['mm_support_switch']??null)){return $admin_token;}
    }
    return $token?:$admin_token;
}
function mm_academy_switch_context(): ?array {
    $id = get_current_user_id(); $token = mm_academy_switch_token();
    if ( ! $id || ! $token ) { return null; }
    $session = WP_Session_Tokens::get_instance( $id )->get( $token );
    return is_array( $session['mm_support_switch'] ?? null ) ? $session['mm_support_switch'] : null;
}
function mm_academy_switch_table(): string { global $wpdb; return $wpdb->prefix . 'mm_support_switches'; }
function mm_academy_switch_ready(): bool { return '1' === get_option( 'mm_academy_support_switch_schema' ); }
add_action( 'admin_init', static function () {
    if ( ! mm_academy_switch_operator( wp_get_current_user() ) || mm_academy_switch_ready() ) { return; }
    global $wpdb; $table = mm_academy_switch_table(); $collate = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( "CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        admin_id bigint unsigned NOT NULL,
        target_id bigint unsigned NOT NULL,
        source varchar(24) NOT NULL,
        source_id bigint unsigned NOT NULL DEFAULT 0,
        reason varchar(240) NOT NULL,
        state varchar(20) NOT NULL DEFAULT 'active',
        started_at datetime NOT NULL,
        expires_at datetime NOT NULL,
        ended_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY admin_history (admin_id,id),
        KEY target_history (target_id,id),
        KEY state_expiry (state,expires_at)
    ) $collate;" );
    if ( 'expires_at' === $wpdb->get_var( "SHOW COLUMNS FROM $table LIKE 'expires_at'" ) && 'reason' === $wpdb->get_var( "SHOW COLUMNS FROM $table LIKE 'reason'" ) ) { update_option( 'mm_academy_support_switch_schema', '1', false ); }
}, 5 );
function mm_academy_switch_source( $source ): string {
    return is_string( $source ) && in_array( $source, array( 'customers', 'users', 'profile', 'ticket', 'license', 'device', 'desk' ), true ) ? $source : 'customers';
}
function mm_academy_switch_back_url( array $context ): string {
    $id = absint( $context['source_id'] ?? 0 ); $source = mm_academy_switch_source( $context['source'] ?? '' );
    if ( $source === 'users' ) { return admin_url( 'users.php' ); }
    if ( $source === 'desk' && $id ) { return add_query_arg( array( 'page' => 'mm-academy', 'student' => $id ), admin_url( 'admin.php' ) ) . '#mm-student-' . $id; }
    if ( $source === 'profile' && $id ) { return add_query_arg( 'user_id', $id, admin_url( 'user-edit.php' ) ); }
    if ( $source === 'ticket' && $id ) { return add_query_arg( array('page'=>'mm-academy-support','ticket_id'=>$id), admin_url('admin.php') ); }
    if ( $source === 'license' && $id ) { return add_query_arg( array('page'=>'mm-academy-access','license_id'=>$id), admin_url('admin.php') ); }
    if ( $source === 'device' && $id ) { return add_query_arg( array('page'=>'mm-academy-replacements','request_id'=>$id), admin_url('admin.php') ); }
    return admin_url( 'admin.php?page=mm-academy-customers' );
}
function mm_academy_switch_confirm_url( int $id, string $source='customers', int $ref=0 ): string {
    return add_query_arg( array('page'=>'mm-academy-customers','inspect'=>$id,'source'=>mm_academy_switch_source($source),'source_id'=>$ref), admin_url('admin.php') );
}
function mm_academy_switch_link( int $id, string $source='customers', int $ref=0 ): string {
    if ( ! mm_academy_switch_can( get_userdata($id) ) ) { return ''; }
    return '<a class="button mm-support-switch-link" href="' . esc_url( mm_academy_switch_confirm_url($id,$source,$ref) ) . '">ورود به حساب دانشجو</a>';
}
function mm_academy_switch_audit_active( array $ctx ): bool {
    global $wpdb; if(!mm_academy_switch_ready()){return false;}
    $table=mm_academy_switch_table();
    return (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE id=%d AND admin_id=%d AND target_id=%d AND state='active' AND expires_at>%s",(int)$ctx['audit_id'],(int)$ctx['admin_id'],(int)$ctx['target_id'],gmdate('Y-m-d H:i:s'))) === (int)$ctx['audit_id'];
}
function mm_academy_switch_audit_end( array $ctx, string $state ): bool {
    global $wpdb;
    if ( ! mm_academy_switch_ready() || ! in_array($state,array('returned','abandoned','revoked'),true) ) { return false; }
    return 1 === $wpdb->update( mm_academy_switch_table(), array('state'=>$state,'ended_at'=>gmdate('Y-m-d H:i:s')), array('id'=>(int)$ctx['audit_id'],'admin_id'=>(int)$ctx['admin_id'],'target_id'=>(int)$ctx['target_id'],'state'=>'active') );
}
function mm_academy_switch_private(): void {
    if ( ! defined('DONOTCACHEPAGE') ) { define('DONOTCACHEPAGE',true); }
    nocache_headers();
    if ( ! headers_sent() ) { header('Cache-Control: private, no-store, no-cache, max-age=0, must-revalidate',true); header('Referrer-Policy: same-origin',true); }
}
function mm_academy_switch_fail( string $message, int $status=403 ): void {
    mm_academy_switch_private();
    $back = mm_academy_switch_context() && function_exists('wc_get_page_permalink') ? '<p><a href="'.esc_url(wc_get_page_permalink('myaccount')).'">بازگشت به حساب کاربری و پایان نشست پشتیبانی</a></p>' : '';
    wp_die( esc_html($message).$back, 'نشست پشتیبانی', array('response'=>$status) );
}
function mm_academy_switch_end( array $ctx, string $state='abandoned', bool $audit=true ): void {
    if ($audit) { mm_academy_switch_audit_end($ctx,$state); }
    $id = get_current_user_id(); $token = mm_academy_switch_token();
    if ( $id && $token ) { WP_Session_Tokens::get_instance($id)->destroy($token); }
    // Do not call wp_logout: WooCommerce must not destroy the student's real cart.
    wp_clear_auth_cookie(); mm_academy_switch_clear_cookie();
}
function mm_academy_switch_original( array $ctx ): ?array {
    if (!function_exists('openssl_decrypt')) {return null;}
    $sealed = mm_academy_switch_cookie_value();
    if ( ! $sealed || ! hash_equals((string)($ctx['proof_hash']??''),hash('sha256',$sealed)) ) { return null; }
    $cookie = mm_academy_switch_unseal($sealed,mm_academy_switch_token());
    if (!$cookie) {return null;}
    $parsed = wp_parse_auth_cookie($cookie,'logged_in');
    $id = wp_validate_auth_cookie($cookie,'logged_in');
    if ( ! $parsed || (int)$id !== (int)$ctx['admin_id'] || (int)$parsed['expiration'] <= time() ) { return null; }
    $admin = get_userdata($id);
    if ( ! mm_academy_switch_operator($admin) || ! user_can($admin,'edit_user',(int)$ctx['target_id']) ) { return null; }
    return array('id'=>(int)$id,'token'=>$parsed['token'],'expiration'=>(int)$parsed['expiration']);
}
function mm_academy_switch_set_auth( int $id, string $token, int $seconds ): void {
    $expiration = static fn() => max(1,$seconds);
    add_filter('auth_cookie_expiration',$expiration,PHP_INT_MAX);
    wp_set_auth_cookie($id,false,is_ssl(),$token);
    remove_filter('auth_cookie_expiration',$expiration,PHP_INT_MAX);
}
add_action( 'admin_post_mm_academy_support_switch_start', static function () {
    $id = absint($_POST['target_id']??0); $target = get_userdata($id);
    if ( ($_SERVER['REQUEST_METHOD']??'') !== 'POST' || ! mm_academy_switch_can($target) ) { mm_academy_switch_fail('دسترسی به این حساب مجاز نیست.'); }
    check_admin_referer('mm_support_switch_start_'.$id);
    if ( ! mm_academy_switch_transport() || ! mm_academy_switch_ready() || ! function_exists('wc_get_page_permalink') || wc_get_page_id('myaccount')<=0 || headers_sent() ) { mm_academy_switch_fail('نشست امن آماده نیست؛ HTTPS، ووکامرس و جدول گزارش را بررسی کنید.',409); }
    $actor = get_current_user_id();
    $original = isset($_COOKIE[LOGGED_IN_COOKIE]) && is_string($_COOKIE[LOGGED_IN_COOKIE]) ? wp_unslash($_COOKIE[LOGGED_IN_COOKIE]) : '';
    $parsed = wp_parse_auth_cookie($original,'logged_in');
    if ( ! $original || ! $parsed || (int)wp_validate_auth_cookie($original,'logged_in') !== $actor || (int)$parsed['expiration'] <= time() ) { mm_academy_switch_fail('نشست اصلی مدیر معتبر نیست؛ دوباره وارد شوید.'); }
    $reason = isset($_POST['reason']) && is_string($_POST['reason']) ? trim(sanitize_text_field(wp_unslash($_POST['reason']))) : '';
    $reason = wp_html_excerpt($reason,240,'');
    if ( $reason === '' ) { mm_academy_switch_fail('دلیل کوتاه بررسی را بنویسید.',400); }
    $source = mm_academy_switch_source($_POST['source']??''); $ref = absint($_POST['source_id']??0);
    $admin_session = WP_Session_Tokens::get_instance($actor)->get($parsed['token']);
    $expiry = min(time()+1800,(int)$parsed['expiration'],(int)($admin_session['expiration']??0));
    if ( $expiry <= time()+10 ) { mm_academy_switch_fail('نشست مدیر رو به پایان است؛ دوباره وارد شوید.'); }
    global $wpdb;
    if ( 1 !== $wpdb->insert(mm_academy_switch_table(),array('admin_id'=>$actor,'target_id'=>$id,'source'=>$source,'source_id'=>$ref,'reason'=>$reason,'state'=>'active','started_at'=>gmdate('Y-m-d H:i:s'),'expires_at'=>gmdate('Y-m-d H:i:s',$expiry))) ) { mm_academy_switch_fail('ثبت گزارش انجام نشد؛ ورود لغو شد.',503); }
    $ctx = array('audit_id'=>(int)$wpdb->insert_id,'admin_id'=>$actor,'target_id'=>$id,'source'=>$source,'source_id'=>$ref,'expires'=>$expiry);
    $manager = WP_Session_Tokens::get_instance($id); $token = $manager->create($expiry); $session = $manager->get($token);
    if ( ! is_array($session) ) { mm_academy_switch_audit_end($ctx,'abandoned'); mm_academy_switch_fail('نشست دانشجو ایجاد نشد.',503); }
    try { $sealed=mm_academy_switch_seal($original,$token); } catch (Throwable $e) { $sealed=''; }
    if (!$sealed) { $manager->destroy($token); mm_academy_switch_audit_end($ctx,'abandoned'); mm_academy_switch_fail('رمزگذاری نشست انجام نشد.',503); }
    $ctx['proof_hash']=hash('sha256',$sealed);
    $session['mm_support_switch']=$ctx; $manager->update($token,$session);
    if ( ($manager->get($token)['mm_support_switch']??null) !== $ctx || ! mm_academy_switch_cookie($sealed,$expiry) ) { $manager->destroy($token); mm_academy_switch_audit_end($ctx,'abandoned'); mm_academy_switch_fail('نشست امن ذخیره نشد.',503); }
    // Replace only WordPress auth cookies. The original Woo session cookie is left alone.
    mm_academy_switch_private(); wp_clear_auth_cookie(); mm_academy_switch_set_auth($id,$token,$expiry-time());
    wp_safe_redirect(wc_get_account_endpoint_url('my-courses'),303); exit;
} );
add_action( 'admin_post_mm_academy_support_switch_return', static function () {
    $ctx=mm_academy_switch_context();
    if ( ($_SERVER['REQUEST_METHOD']??'') !== 'POST' || ! $ctx ) { mm_academy_switch_fail('نشست پشتیبانی معتبر نیست.'); }
    check_admin_referer('mm_support_switch_return_'.$ctx['audit_id']);
    $original=mm_academy_switch_original($ctx);
    if ( ! $original || ! mm_academy_switch_transport() || ! mm_academy_switch_audit_end($ctx,'returned') ) {
        mm_academy_switch_end($ctx); wp_safe_redirect(wp_login_url(admin_url()),303); exit;
    }
    $session=WP_Session_Tokens::get_instance($original['id'])->get($original['token']);
    if (!is_array($session) || (int)$session['expiration']<=time()) { mm_academy_switch_end($ctx,'returned',false); wp_safe_redirect(wp_login_url(admin_url()),303); exit; }
    // Reuse the same original session, never mint a new privileged session.
    mm_academy_switch_end($ctx,'returned',false);
    mm_academy_switch_set_auth($original['id'],$original['token'],min($original['expiration'],(int)($session['expiration']??time()))-time());
    wp_safe_redirect(mm_academy_switch_back_url($ctx),303); exit;
} );
function mm_academy_switch_is_return(): bool {
    return is_admin() && ($GLOBALS['pagenow']??'') === 'admin-post.php' && ($_SERVER['REQUEST_METHOD']??'') === 'POST' && ($_POST['action']??'') === 'mm_academy_support_switch_return';
}
function mm_academy_switch_query_allowed( array $query ): bool {
    $allowed=array('page_id','pagename','lang','orders','view-order','downloads','edit-account','edit-address','payment-methods','my-courses','manage-devices','device_history','mm_note','mm_device_result');
    foreach ( $query as $key=>$value ) { if ( ! in_array($key,$allowed,true) || ! is_scalar($value) ) { return false; } }
    return true;
}
add_action( 'init', static function () {
    $ctx=mm_academy_switch_context();
    if ( ! $ctx ) {
        if ( mm_academy_switch_cookie_value() ) { mm_academy_switch_clear_cookie(); }
        return;
    }
    $GLOBALS['mm_academy_support_request']=true;
    mm_academy_switch_private();
    if ( (int)$ctx['expires'] <= time() || ! mm_academy_switch_enabled() || ! mm_academy_switch_transport() || ! mm_academy_switch_target(wp_get_current_user()) || ! mm_academy_switch_original($ctx) || ! mm_academy_switch_audit_active($ctx) || ! class_exists('WooCommerce') ) {
        mm_academy_switch_end($ctx,'revoked'); wp_safe_redirect(wp_login_url(admin_url()),303); exit;
    }
    if ( mm_academy_switch_is_return() ) { return; }
    if ( ! in_array($_SERVER['REQUEST_METHOD']??'',array('GET','HEAD'),true) || !empty($_POST) || isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']) || is_admin() || ($GLOBALS['pagenow']??'') === 'wp-login.php' || ! mm_academy_switch_query_allowed($_GET) ) { mm_academy_switch_fail('این نشست فقط برای مشاهده است؛ برای ثبت تغییر یا پرداخت ابتدا به حساب مدیر برگردید.'); }
}, -100 );
add_filter('wp_headers',static function($headers){ if(mm_academy_switch_context()){$headers['Cache-Control']='private, no-store, no-cache, max-age=0, must-revalidate';$headers['Referrer-Policy']='same-origin';}return $headers; },PHP_INT_MAX);
// Reject REST, including method overrides and pretty-permalink REST URLs.
add_filter('rest_pre_dispatch',static function($result){ return (!empty($GLOBALS['mm_academy_support_request']) || mm_academy_switch_context()) ? new WP_Error('mm_support_readonly','نشست پشتیبانی به REST دسترسی ندارد.',array('status'=>403)) : $result; },-100);
add_filter('rest_authentication_errors',static function($result){return !empty($GLOBALS['mm_academy_support_request'])?new WP_Error('mm_support_readonly','نشست پشتیبانی به REST دسترسی ندارد.',array('status'=>403)):$result;},PHP_INT_MAX);
// Before WC's wp action processes payment-method endpoints, or templates process logout.
add_action('wp',static function(){
    if ( ! mm_academy_switch_context() ) { return; }
    $safe=array('orders','view-order','downloads','edit-account','edit-address','payment-methods','my-courses','manage-devices');
    $endpoint=function_exists('WC') && WC()->query ? WC()->query->get_current_endpoint() : '';
    if ( ! function_exists('is_account_page') || ! is_account_page() || ( $endpoint && ! in_array($endpoint,$safe,true) ) ) {
        wp_safe_redirect(wc_get_page_permalink('myaccount')); exit;
    }
},-100);
// WooCommerce session/cart isolation: no migration, cookies, writes or deletion of real cart data.
add_filter('woocommerce_session_handler',static function($class){
    if ( ! mm_academy_switch_context() ) { return $class; }
    require_once MM_ACADEMY_DIR.'includes/support-switch-session.php';
    return 'MM_Academy_Support_Session';
},PHP_INT_MAX);
add_filter('woocommerce_cart_session_initialize',static fn($allowed)=>mm_academy_switch_context()?false:$allowed,PHP_INT_MAX);
add_filter('woocommerce_persistent_cart_enabled',static fn($allowed)=>mm_academy_switch_context()?false:$allowed,PHP_INT_MAX);
add_filter('show_admin_bar',static fn($show)=>mm_academy_switch_context()?false:$show,PHP_INT_MAX);
function mm_academy_switch_banner(): void {
    static $shown=false; $ctx=mm_academy_switch_context(); if ( $shown || ! $ctx ) { return; } $shown=true;
    $user=wp_get_current_user();
    echo '<aside class="mm-support-switch-banner" dir="rtl" role="region" aria-label="نشست پشتیبانی"><div><strong>حالت پشتیبانی · '.esc_html($user->display_name).' (#'.(int)$user->ID.')</strong><small>فقط مشاهده؛ تغییرات حساب، خرید و صدور لایسنس غیرفعال است. پایان خودکار: '.esc_html(wp_date('H:i',(int)$ctx['expires'])).'</small></div><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="mm_academy_support_switch_return">'; wp_nonce_field('mm_support_switch_return_'.$ctx['audit_id']); echo '<button type="submit">بازگشت به حساب مدیر ↶</button></form></aside>';
}
add_action('wp_body_open','mm_academy_switch_banner',1);
add_action('wp_footer','mm_academy_switch_banner',1);
add_action('wp_enqueue_scripts',static function(){ if(mm_academy_switch_context()){ wp_enqueue_style('mm-support-switch',MM_ACADEMY_URL.'assets/support-switch.css',array(),MM_ACADEMY_VERSION); } });
add_filter('woocommerce_account_menu_items',static function($items){ if(mm_academy_switch_context()){unset($items['customer-logout']);} return $items; },PHP_INT_MAX);
add_filter('user_row_actions',static function($actions,$user){ $link=mm_academy_switch_link((int)$user->ID,'users'); if($link){$actions['mm_support_switch']=$link;} return $actions; },10,2);
add_action('edit_user_profile',static function($user){ $link=mm_academy_switch_link((int)$user->ID,'profile',(int)$user->ID); if($link){echo '<h2>پشتیبانی حساب دانشجو</h2><p>'.$link.'</p>';} });
add_action('admin_menu',static function(){
    if(class_exists('WooCommerce')){add_submenu_page('mm-academy','پشتیبانی حساب دانشجویان','حساب دانشجویان','manage_options','mm-academy-customers','mm_academy_switch_page');}
},37);
function mm_academy_switch_page(): void {
    if ( ! mm_academy_switch_operator(wp_get_current_user()) ) { mm_academy_switch_fail('دسترسی مجاز نیست.'); }
    echo '<div class="wrap mm-spot-workspace" dir="rtl">'; mm_academy_spot_header('customers');
    echo '<h1>پشتیبانی حساب دانشجویان</h1><p>ورود موقت و مشاهده‌ای به حساب واقعی کاربر، بدون دریافت رمز یا تغییر خرید و لایسنس.</p>';
    if(!mm_academy_switch_enabled() || !mm_academy_switch_transport() || !mm_academy_switch_ready()){echo '<div class="notice notice-warning"><p>ورود موقت غیرفعال است. HTTPS، تنظیمات و جدول گزارش را بررسی کنید.</p></div>';}
    $id=absint($_GET['inspect']??0); $target=$id?get_userdata($id):false;
    if($id){
        if(!mm_academy_switch_can($target)){echo '<p>این حساب برای مشاهده مجاز نیست.</p>';}
        else{echo '<section class="mm-spot-panel"><h2>تأیید ورود به حساب '.esc_html($target->display_name).'</h2><p>#'.(int)$target->ID.' · '.esc_html($target->user_email).'</p><p>حداکثر ۳۰ دقیقه، فقط همین مرورگر؛ بازگشت به نشست اصلی مدیر. اطلاعات حساس را در دلیل ورود ننویسید.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="mm_academy_support_switch_start"><input type="hidden" name="target_id" value="'.(int)$id.'"><input type="hidden" name="source" value="'.esc_attr(mm_academy_switch_source($_GET['source']??'')).'"><input type="hidden" name="source_id" value="'.absint($_GET['source_id']??0).'">'; wp_nonce_field('mm_support_switch_start_'.$id); echo '<p><label>دلیل بررسی <input name="reason" type="text" maxlength="240" required placeholder="مثلاً بررسی نمایش دوره خریداری‌شده" class="regular-text"></label></p><button class="button button-primary" '.disabled(!mm_academy_switch_transport()||!mm_academy_switch_ready(),true,false).'>شروع نشست پشتیبانی</button> <a class="button" href="'.esc_url(mm_academy_switch_back_url(array('source'=>$_GET['source']??'','source_id'=>$_GET['source_id']??0))).'">انصراف</a></form></section>';}
    }
    if ( $id && 'desk' === mm_academy_switch_source( $_GET['source'] ?? '' ) ) { echo '</div>'; return; }
    $q=isset($_GET['q'])&&is_string($_GET['q'])?sanitize_text_field(wp_unslash($_GET['q'])):''; $page=max(1,min(10000,absint($_GET['paged']??1)));
    $args=array('role__in'=>array('customer','subscriber'),'number'=>25,'offset'=>($page-1)*25,'orderby'=>'ID','order'=>'DESC','count_total'=>false);
    if($q!==''){if(ctype_digit($q)){$args['include']=array((int)$q);}else{$args['search']='*'.$q.'*';$args['search_columns']=array('user_login','user_email','display_name');}}
    $users=get_users($args);
    echo '<section class="mm-spot-panel"><h2>جستجوی دانشجو</h2><form class="mm-spot-filter" method="get"><input type="hidden" name="page" value="mm-academy-customers"><label>نام، نام کاربری، ایمیل یا شناسه <input name="q" value="'.esc_attr($q).'"></label><button class="button">جستجو</button></form><table class="widefat striped"><thead><tr><th>دانشجو</th><th>ایمیل</th><th>عملیات</th></tr></thead><tbody>';
    foreach($users as $u){echo '<tr><td>'.esc_html($u->display_name).' (#'.(int)$u->ID.')</td><td>'.esc_html($u->user_email).'</td><td>'.(mm_academy_switch_link((int)$u->ID)?:'غیرمجاز').'</td></tr>';}
    if(!$users){echo '<tr><td colspan="3">کاربری پیدا نشد.</td></tr>';} echo '</tbody></table>'; mm_academy_spot_pager('customers',$page,count($users),25,array('q'=>$q)); echo '</section>';
    if(mm_academy_switch_ready()){
        global $wpdb; $table=mm_academy_switch_table(); $log_page=max(1,min(10000,absint($_GET['log_page']??1)));
        $logs=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table ORDER BY id DESC LIMIT 25 OFFSET %d",($log_page-1)*25),ARRAY_A);
        $states=array('active'=>'در حال بررسی','returned'=>'بازگشت به مدیر','expired'=>'منقضی','revoked'=>'نشست نامعتبر','abandoned'=>'پایان بدون بازگشت');
        echo '<section class="mm-spot-panel"><h2>تاریخچه ورود پشتیبانی</h2><div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>شناسه</th><th>مدیر</th><th>دانشجو</th><th>دلیل</th><th>شروع / پایان</th><th>وضعیت</th></tr></thead><tbody>';
        foreach((array)$logs as $r){$a=get_userdata($r['admin_id']);$u=get_userdata($r['target_id']);$state=$r['state']==='active'&&strtotime($r['expires_at'].' UTC')<=time()?'expired':$r['state'];echo '<tr><td>#'.(int)$r['id'].'</td><td>'.esc_html(($a?$a->display_name:'—').' #'.$r['admin_id']).'</td><td>'.esc_html(($u?$u->display_name:'—').' #'.$r['target_id']).'</td><td>'.esc_html($r['reason']).'</td><td>'.esc_html(get_date_from_gmt($r['started_at'])).'<br>'.esc_html($r['ended_at']?get_date_from_gmt($r['ended_at']):($state==='expired'?get_date_from_gmt($r['expires_at']):'—')).'</td><td>'.esc_html($states[$state]??$state).'</td></tr>';}
        if(!$logs){echo '<tr><td colspan="6">هنوز نشستی ثبت نشده است.</td></tr>';} echo '</tbody></table></div><p>';
        if($log_page>1){echo '<a class="button" href="'.esc_url(mm_academy_spot_url('customers',array('log_page'=>$log_page-1))).'">قبلی</a> ';} if(count((array)$logs)===25){echo '<a class="button" href="'.esc_url(mm_academy_spot_url('customers',array('log_page'=>$log_page+1))).'">بعدی</a>';} echo '</p></section>';
    }
    echo '</div>';
}
