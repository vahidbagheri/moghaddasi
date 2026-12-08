<?php
/**
 * Retains original VoiceWeb menus, filters, Woo and existing theme controls.
 * On the bundled fresh install only, seed editable WP menus if no menu is set.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'init', static function () {
    if ( get_option( 'mm_academy_voiceweb_nav_seed_v2' ) === '1' ) { return; }
    if ( ! get_option( 'mm_academy_clean_seed_v1' ) ||
         ! function_exists( 'wp_create_nav_menu' ) || ! function_exists( 'update_field' ) ||
         ! function_exists( 'cn_get_site_menu_id' ) ) { return; }
    if ( cn_get_site_menu_id( 'cn_header_menu' ) ) {
        update_option( 'mm_academy_voiceweb_nav_seed_v2', '1', false );
        return;
    }
    $pages = array(
        'خانه'                 => (int) get_option( 'page_on_front' ),
        'دوره‌ها'             => (int) get_option( 'woocommerce_shop_page_id' ),
        'راهنمای انتخاب آموزش' => (int) ( get_page_by_path( 'learning-guide' )->ID ?? 0 ),
        'درباره محمود مقدسی'  => (int) ( get_page_by_path( 'about-me' )->ID ?? 0 ),
        'حساب کاربری'          => (int) get_option( 'woocommerce_myaccount_page_id' ),
    );
    $menu = wp_get_nav_menu_object( 'مسیرهای آموزشی' );
    if ( ! $menu ) {
        $menu_id = wp_create_nav_menu( 'مسیرهای آموزشی' );
        if ( is_wp_error( $menu_id ) ) { return; }
        foreach ( $pages as $title => $page_id ) {
            if ( ! $page_id || get_post_status( $page_id ) !== 'publish' ) { continue; }
            wp_update_nav_menu_item( $menu_id, 0, array(
                'menu-item-title' => $title,
                'menu-item-object-id' => $page_id,
                'menu-item-object' => 'page',
                'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish',
            ) );
        }
    } else {
        $menu_id = (int) $menu->term_id;
    }
    // Existing VoiceWeb option fields are deliberately retained and editable in ACF.
    update_field( 'cn_header_menu', (int) $menu_id, 'option' );
    update_field( 'cn_header_mobile_menu', (int) $menu_id, 'option' );
    update_field( 'cn_footer_col1_menu', (int) $menu_id, 'option' );
    update_option( 'mm_academy_voiceweb_nav_seed_v2', '1', false );
}, 99 );

/** Academy branded neutral placeholder, used only until a genuine course cover is uploaded. */
add_filter( 'woocommerce_placeholder_img_src', static function ( $src ) {
    return get_stylesheet_directory_uri() . '/assets/images/course-placeholder.svg';
} );

/** Keep genuine course catalogue entries visible while prices and Spot IDs are pending. */
add_filter( 'woocommerce_get_price_html', static function ( $html, $product ) {
    if ( $product instanceof WC_Product && $product->is_type( 'simple' )
        && get_post_meta( $product->get_id(), '_mm_academy_enabled', true ) === 'yes'
        && get_post_meta( $product->get_id(), '_mm_catalogue_review_required', true ) === 'yes'
        && $product->get_price() === '' ) {
        return '<span class="mm-catalogue-pending">جزئیات ثبت‌نام در حال تکمیل</span>';
    }
    return $html;
}, 30, 2 );
