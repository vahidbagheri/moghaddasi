<?php
/** Explicit, reversible brand setup. Never edits the supplied SQL or deletes orders. */
defined( 'ABSPATH' ) || exit;

function mm_academy_seed_catalogue() {
    $catalogue = array(
        array( 'slug' => 'existential-psychotherapy', 'title' => 'روان‌درمانی اگزیستانسیال', 'category' => 'روان‌شناسی و زندگی', 'summary' => 'آموزش‌هایی برای مطالعه پرسش‌های وجودی، آزادی، مسئولیت، تنهایی و معنای زندگی در چارچوب روان‌درمانی اگزیستانسیال.', 'keywords' => 'وجودی اضطراب آزادی مسئولیت تنهایی گناه روانشناسی رواندرمانی', 'sections' => array( 'آزادی و مسئولیت ۲', 'احساس گناه وجودی و تغییر در روان‌درمانی', 'تصمیم‌گیری؛ مواجهه با تنهایی', 'احساس پوچی و پرسش از معنای زندگی' ) ),
        array( 'slug' => 'meaning-of-life', 'title' => 'معنای زندگی', 'category' => 'فلسفه و پرسش‌های زندگی', 'summary' => 'مسیری برای فکر کردن به معنای زندگی و بررسی پرسش‌هایی که تجربه روزمره پیش روی ما می‌گذارد.', 'keywords' => 'معنا پوچی هدف زندگی فلسفه خودشناسی', 'sections' => array( 'پر کردنِ خالیِ زندگی' ) ),
        array( 'slug' => 'philosophy-of-religion', 'title' => 'فلسفه دین', 'category' => 'فلسفه و پرسش‌های زندگی', 'summary' => 'گفت‌وگویی فلسفی درباره تجربه دینی و پرسش‌های انسان از دین و خدا.', 'keywords' => 'دین خدا باور ایمان تجربه فلسفه', 'sections' => array( 'تجربه دینی', 'از خدا چه انتظاری می‌توان داشت؟' ) ),
        array( 'slug' => 'ethics-and-good-life', 'title' => 'اخلاق و زندگی خوب', 'category' => 'فلسفه و پرسش‌های زندگی', 'summary' => 'بررسی پرسش‌های اخلاقی با توجه به اختیار، انتخاب و رابطه ما با دیگران.', 'keywords' => 'اخلاق اختیار انتخاب دیگران مسئولیت فلسفه', 'sections' => array( 'اختیار و دیگرگزینی' ) ),
        array( 'slug' => 'nature-of-reality', 'title' => 'سرشت واقعیت', 'category' => 'فلسفه و پرسش‌های زندگی', 'summary' => 'فرصتی برای تأمل در مفهوم واقعیت و نسبت تجربه فردی با جهان پیرامون.', 'keywords' => 'واقعیت شناخت فرد تجربه فلسفه', 'sections' => array( 'انواع واقعیت و واقعیت فردی' ) ),
        array( 'slug' => 'understanding-grief', 'title' => 'فهم تجربه سوگ', 'category' => 'روان‌شناسی و زندگی', 'summary' => 'آموزشی درباره تجربه فقدان و احساساتی که در فرایند سوگ مطرح می‌شوند.', 'keywords' => 'سوگ فقدان غم داغ احساسات مرگ', 'sections' => array( 'احساسات طبیعی در فرایند سوگ' ) ),
    );
    foreach ( $catalogue as &$course ) {
        if ( $course['slug'] === 'existential-psychotherapy' ) { $course['category_slug'] = 'existential'; $course['category'] = 'روان‌درمانی اگزیستانسیال'; }
        elseif ( $course['slug'] === 'understanding-grief' ) { $course['category_slug'] = 'life'; }
        else { $course['category_slug'] = 'philosophy'; }
    }
    unset( $course );
    return $catalogue;
}

function mm_academy_setup_brand( $archive_previous = true ) {
    if ( ! current_user_can( 'manage_options' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
    $previous = get_option( 'mm_academy_migration_v1' );
    if ( is_array( $previous ) ) { return $previous; }
    if ( get_option( 'mm_academy_migration_in_progress' ) ) { return new WP_Error( 'partial_migration', 'راه‌اندازی قبلی نیمه‌تمام است؛ ابتدا بازگشت و بررسی گزارش را انجام دهید.' ); }
    if ( ! class_exists( 'WC_Product_Simple' ) ) { return new WP_Error( 'woocommerce', 'ووکامرس فعال نیست.' ); }
    $report = array( 'version' => 1, 'batch' => wp_generate_uuid4(), 'time' => gmdate( 'c' ), 'created' => array(), 'created_terms' => array(), 'changed_terms' => array(), 'archived' => array(), 'pages' => array(), 'courses' => array(), 'options' => array(), 'source' => 'https://mahmoudmoghaddasi.com/', 'price_policy' => 'Prices, complete syllabuses and SpotPlayer mappings require merchant review before enrolment.' );
    $options = array( 'blogname', 'blogdescription', 'site_icon', 'show_on_front', 'page_on_front', 'page_for_posts', 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id', 'wp_page_for_privacy_policy', 'woocommerce_currency', 'woocommerce_enable_guest_checkout', 'woocommerce_enable_signup_and_login_from_checkout', 'woocommerce_registration_generate_password', 'mm_academy_brand_pages' );
    foreach ( $options as $key ) { $report['options'][ $key ] = get_option( $key, null ); }
    // Unique option claims the migration across simultaneous admin requests.
    if ( ! add_option( 'mm_academy_migration_in_progress', $report, '', false ) ) { return new WP_Error( 'migration_busy', 'راه‌اندازی دیگری در حال اجرا یا بررسی است.' ); }
    if ( $archive_previous ) {
        $old = get_posts( array( 'post_type' => array( 'product', 'post' ), 'post_status' => array( 'publish', 'future' ), 'numberposts' => -1, 'fields' => 'ids' ) );
        foreach ( $old as $id ) {
            if ( get_post_meta( $id, '_mm_academy_enabled', true ) === 'yes' || get_post_meta( $id, '_mm_brand_seed', true ) ) { continue; }
            $report['archived'][ $id ] = get_post_status( $id );
            update_option( 'mm_academy_migration_in_progress', $report, false );
            update_post_meta( $id, '_mm_archived_brand', '1' );
            wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
        }
        $old_pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1 ) );
        $reserved = array_filter( array_map( 'wc_get_page_id', array( 'cart', 'checkout', 'myaccount', 'shop' ) ) );
        foreach ( $old_pages as $page ) {
            if ( in_array( $page->ID, $reserved, true ) ) { continue; }
            $template = get_post_meta( $page->ID, '_wp_page_template', true );
            if ( preg_match( '/آوان|اوان|چرم|کیف|هدیه/u', $page->post_title . ' ' . wp_strip_all_tags( $page->post_content ) ) || in_array( $template, array( 'page-templates/about.php', 'page-templates/contact.php', 'page-templates/gift-hub.php', 'page-templates/gift-landing.php' ), true ) ) {
                $report['archived'][ $page->ID ] = $page->post_status;
                update_option( 'mm_academy_migration_in_progress', $report, false );
                update_post_meta( $page->ID, '_mm_archived_brand', '1' ); wp_update_post( array( 'ID' => $page->ID, 'post_status' => 'draft' ) );
                foreach ( array( 'woocommerce_terms_page_id', 'wp_page_for_privacy_policy' ) as $legal_option ) {
                    if ( (int) get_option( $legal_option ) === (int) $page->ID ) { update_option( $legal_option, 0 ); }
                }
            }
        }
    }
    update_option( 'mm_academy_migration_in_progress', $report, false );
    $pages = array(
        'home' => array( 'slug' => 'home', 'title' => 'خانه', 'content' => '' ),
        'academy' => array( 'slug' => 'academy', 'title' => 'دوره‌ها', 'content' => '' ),
        'about-me' => array( 'slug' => 'about-me', 'title' => 'درباره محمود مقدسی', 'content' => '<p>محمود مقدسی، معلم و روان‌درمانگر، دارای دکتری فلسفه و کارشناسی ارشد روان‌شناسی بالینی است.</p><p>در این وب‌سایت می‌توانید آموزش‌ها و موضوع‌های مرتبط با فلسفه، روان‌شناسی و پرسش‌های زندگی را دنبال کنید و مسیر مطالعه خود را از میان سرفصل‌ها انتخاب کنید.</p>' ),
        'notes' => array( 'slug' => 'notes', 'title' => 'یادداشت‌ها', 'content' => '' ),
        'audio' => array( 'slug' => 'audio', 'title' => 'محتوای صوتی', 'content' => '' ),
        'learning-guide' => array( 'slug' => 'learning-guide', 'title' => 'راهنمای انتخاب آموزش', 'content' => '[mm_academy_advisor]' ),
        'cart' => array( 'slug' => 'cart', 'title' => 'سبد آموزش‌ها', 'content' => '[woocommerce_cart]' ),
        'checkout' => array( 'slug' => 'checkout', 'title' => 'تکمیل خرید', 'content' => '[woocommerce_checkout]' ),
        'myaccount' => array( 'slug' => 'my-account', 'title' => 'حساب کاربری', 'content' => '[woocommerce_my_account]' ),
    );
    foreach ( $pages as $key => $page ) {
        $post_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $page['slug'], 'post_title' => $page['title'], 'post_content' => $page['content'], 'meta_input' => array( '_mm_brand_seed' => '1', '_mm_brand_batch' => $report['batch'] ) ), true );
        if ( is_wp_error( $post_id ) ) { return $post_id; }
        $report['created'][] = $post_id; $report['pages'][ $key ] = $post_id;
        update_option( 'mm_academy_migration_in_progress', $report, false );
    }
    foreach ( mm_academy_seed_catalogue() as $seed ) {
        $product = new WC_Product_Simple(); $product->set_name( $seed['title'] ); $product->set_slug( $seed['slug'] );
        $product->set_status( 'publish' ); $product->set_virtual( true ); $product->set_sold_individually( true );
        $product->set_short_description( $seed['summary'] );
        $product->set_description( '<p>' . esc_html( $seed['summary'] ) . '</p><p>در این صفحه می‌توانید فهرست بخش‌های آموزش را بررسی کنید. ثبت‌نام هر بخش پس از آماده شدن برنامه و شرایط آن فعال می‌شود.</p>' );
        $product->update_meta_data( '_mm_academy_enabled', 'yes' );
        $product->update_meta_data( '_mm_brand_seed', '1' );
        $product->update_meta_data( '_mm_brand_batch', $report['batch'] );
        $product->update_meta_data( '_mm_catalogue_review_required', 'yes' );
        $product->update_meta_data( '_mm_academy_full_irr', '' ); $product->update_meta_data( '_mm_academy_full_usd', '' );
        $product->update_meta_data( '_mm_spot_course_id', '' );
        $sections = array();
        foreach ( $seed['sections'] as $title ) {
            $sections[] = array( 'id' => 'sec_' . str_replace( '-', '', wp_generate_uuid4() ), 'title' => $title, 'description' => '', 'minutes' => 0, 'price_irr' => '', 'price_usd' => '', 'spot_indices' => '', 'enabled' => true, 'keywords' => $seed['keywords'], 'level' => '' );
        }
        $product->update_meta_data( '_mm_academy_sections', $sections );
        $id = $product->save(); $report['created'][] = $id; $report['courses'][] = $id;
        $term = term_exists( $seed['category_slug'], 'product_cat' );
        if ( ! $term ) {
            $named = get_term_by( 'name', $seed['category'], 'product_cat' );
            if ( $named ) {
                $report['changed_terms'][ $named->term_id ] = array( 'slug' => $named->slug, 'new_slug' => $seed['category_slug'] );
                update_option( 'mm_academy_migration_in_progress', $report, false );
                $term = wp_update_term( $named->term_id, 'product_cat', array( 'slug' => $seed['category_slug'] ) );
            } else {
                $term = wp_insert_term( $seed['category'], 'product_cat', array( 'slug' => $seed['category_slug'] ) );
                if ( ! is_wp_error( $term ) ) { $report['created_terms'][] = (int) $term['term_id']; }
            }
        }
        if ( is_wp_error( $term ) ) { update_option( 'mm_academy_migration_in_progress', $report, false ); return $term; }
        if ( ! is_wp_error( $term ) ) { wp_set_object_terms( $id, (int) ( is_array( $term ) ? $term['term_id'] : $term ), 'product_cat' ); }
        update_option( 'mm_academy_migration_in_progress', $report, false );
    }
    update_option( 'blogname', 'محمود مقدسی' ); update_option( 'blogdescription', 'فلسفه، روان‌شناسی و پرسش‌های زندگی' ); update_option( 'site_icon', 0 );
    update_option( 'show_on_front', 'page' ); update_option( 'page_on_front', $report['pages']['home'] ); update_option( 'page_for_posts', $report['pages']['notes'] );
    update_option( 'woocommerce_shop_page_id', $report['pages']['academy'] );
    foreach ( array( 'cart', 'checkout', 'myaccount' ) as $key ) { update_option( 'woocommerce_' . $key . '_page_id', $report['pages'][ $key ] ); }
    update_option( 'woocommerce_currency', 'IRR' ); update_option( 'woocommerce_enable_guest_checkout', 'no' );
    update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' ); update_option( 'woocommerce_registration_generate_password', 'yes' );
    update_option( 'mm_academy_brand_pages', $report['pages'], false );
    update_option( 'mm_academy_migration_v1', $report, false ); delete_option( 'mm_academy_migration_in_progress' );
    flush_rewrite_rules( false ); wc_delete_product_transients();
    return $report;
}

function mm_academy_rollback_brand() {
    if ( ! current_user_can( 'manage_options' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) { return new WP_Error( 'permission', 'دسترسی مجاز نیست.' ); }
    global $wpdb;
    if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mm_entitlements" ) > 0 ) { return new WP_Error( 'purchases_exist', 'خرید دوره ثبت شده است. بازگشت باید همراه با برنامه حفظ دسترسی انجام شود.' ); }
    $report = get_option( 'mm_academy_migration_v1' ) ?: get_option( 'mm_academy_migration_in_progress' );
    if ( ! is_array( $report ) ) { return new WP_Error( 'missing', 'گزارش تغییرات موجود نیست.' ); }
    foreach ( $report['archived'] as $id => $status ) {
        if ( get_post_meta( $id, '_mm_archived_brand', true ) && get_post_status( $id ) === 'draft' ) { wp_update_post( array( 'ID' => $id, 'post_status' => $status ) ); delete_post_meta( $id, '_mm_archived_brand' ); }
    }
    $created = $report['created'];
    if ( ! empty( $report['batch'] ) ) { $created = array_unique( array_merge( $created, get_posts( array( 'post_type' => array( 'page', 'product' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_mm_brand_batch', 'meta_value' => $report['batch'] ) ) ) ); }
    foreach ( $created as $id ) { if ( get_post_meta( $id, '_mm_brand_seed', true ) ) { wp_trash_post( $id ); } }
    foreach ( $report['created_terms'] ?? array() as $term_id ) {
        $term = get_term( $term_id, 'product_cat' );
        if ( $term && ! is_wp_error( $term ) && (int) $term->count === 0 ) { wp_delete_term( $term_id, 'product_cat' ); }
    }
    foreach ( $report['changed_terms'] ?? array() as $term_id => $change ) {
        $term = get_term( $term_id, 'product_cat' );
        if ( $term && ! is_wp_error( $term ) && $term->slug === $change['new_slug'] ) { wp_update_term( $term_id, 'product_cat', array( 'slug' => $change['slug'] ) ); }
    }
    foreach ( $report['options'] as $key => $value ) { if ( $value === null ) { delete_option( $key ); } else { update_option( $key, $value ); } }
    delete_option( 'mm_academy_migration_v1' ); delete_option( 'mm_academy_migration_in_progress' ); flush_rewrite_rules( false );
    return true;
}

add_action( 'admin_menu', function () { add_submenu_page( 'woocommerce', 'راه‌اندازی برند آموزشی', 'راه‌اندازی برند آموزشی', 'manage_options', 'mm-academy-setup', 'mm_academy_setup_admin' ); } );
function mm_academy_setup_admin() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $done = get_option( 'mm_academy_migration_v1' ); $partial = get_option( 'mm_academy_migration_in_progress' );
    echo '<div class="wrap" dir="rtl"><h1>راه‌اندازی وب‌سایت محمود مقدسی</h1><p>این ابزار برگه‌ها و ساختار اولیه آموزش را می‌سازد، برند را تنظیم می‌کند و محتوای فروشگاه قبلی را به پیش‌نویس منتقل می‌کند. سفارش‌ها، کاربران و فایل‌های اصلی حذف نمی‌شوند.</p><p>نام آموزش‌ها از مرجع برند گرفته شده؛ فهرست کامل سرفصل‌ها، قیمت مستقل هر ارز و نگاشت اسپات‌پلیر باید قبل از فروش توسط مدیر تأیید و تکمیل شوند. قیمت فرضی برای فروش ثبت نمی‌شود.</p>';
    if ( $done ) { echo '<div class="notice notice-success inline"><p>راه‌اندازی انجام شده است. برای مدیریت سرفصل‌ها، محصول آموزش را ویرایش کنید.</p></div>'; }
    if ( $partial && ! $done ) { echo '<div class="notice notice-warning inline"><p>اجرای قبلی کامل نشده است؛ ابتدا گزارش و بازگشت تغییرات را بررسی کنید.</p></div>'; }
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'; wp_nonce_field( 'mm_academy_setup' );
    echo '<input type="hidden" name="action" value="mm_academy_setup">';
    if ( ! $done && ! $partial ) { echo '<p><label><input type="checkbox" name="archive_previous" value="1" checked> انتقال محصولات و یادداشت‌های فروشگاه قبلی به پیش‌نویس</label></p><button class="button button-primary" name="operation" value="setup">اجرای راه‌اندازی برند و صفحات</button>'; }
    if ( $done || $partial ) { echo '<details><summary>بازگشت تغییرات محتوا</summary><p>تنظیمات ذخیره‌شده قبلی برگردانده و محتوای ایجادشده به زباله‌دان منتقل می‌شود. پس از ثبت خرید آموزشی، بازگشت خودکار غیرفعال است. تغییر قالب و فایل‌ها جداگانه از نسخه پشتیبان انجام می‌شود.</p><button class="button" name="operation" value="rollback">بازگشت تغییرات ثبت‌شده</button></details>'; }
    echo '</form></div>';
}
add_action( 'admin_post_mm_academy_setup', function () {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی مجاز نیست.', '', array( 'response' => 403 ) ); }
    check_admin_referer( 'mm_academy_setup' );
    if ( ( $_POST['operation'] ?? '' ) === 'rollback' ) { $result = mm_academy_rollback_brand(); }
    else { $result = mm_academy_setup_brand( ! empty( $_POST['archive_previous'] ) ); }
    if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ) ); }
    wp_safe_redirect( admin_url( 'admin.php?page=mm-academy-setup' ) ); exit;
} );
