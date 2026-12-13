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

/** Bundled editorial artwork for public courses without an uploaded cover. */
function mm_voiceweb_course_editorial_cover( string $slug ): string {
    $covers = array(
        'atlas-inner-world-anxiety'      => 'card-atlas.jpg',
        'existential-psychotherapy'      => 'card-existential.jpg',
        'big-philosophical-questions'    => 'card-philosophy.jpg',
        'thinking-about-meaning-of-life' => 'card-meaning.jpg',
    );
    if ( ! isset( $covers[ $slug ] ) ) {
        return '';
    }

    $cover_path = 'assets/images/' . $covers[ $slug ];
    return is_readable( get_theme_file_path( $cover_path ) ) ? get_theme_file_uri( $cover_path ) : '';
}

/** Use the shared WooCommerce card for eligible products in the mixed site search. */
add_filter( 'cn/card/name', static function ( string $name, array $args ): string {
    if ( 'grid' !== $name || ! is_search() || ! function_exists( 'wc_get_product' ) ) {
        return $name;
    }

    $post = get_post( $args['post_id'] ?? 0 );
    if ( ! $post || 'product' !== $post->post_type || '' !== $post->post_password ) {
        return $name;
    }

    $product = wc_get_product( $post );
    return $product && $product->is_visible() ? 'product' : $name;
}, 10, 2 );

add_filter( 'cn/page-keys', static function ( array $keys ): array {
    if ( ! is_search() || ! function_exists( 'voiceweb_wc_wishlist_enabled' ) ) {
        return $keys;
    }

    global $wp_query;
    foreach ( $wp_query->posts as $post ) {
        if ( 'product' === get_post_type( $post ) ) {
            $keys[] = 'woocommerce';
            if ( voiceweb_wc_wishlist_enabled() ) {
                $keys[] = 'woocommerce-wishlist';
            }
            break;
        }
    }
    return $keys;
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

/** Polish the Persian labels of the classic cart controls. */
add_action( 'wp', static function () {
    if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! cn_is_persian_language() ) {
        return;
    }

    $labels = array(
        'Apply coupon' => 'اعمال کد تخفیف',
        'Update cart'  => 'به‌روزرسانی سبد خرید',
    );
    add_filter( 'gettext_woocommerce', static fn( $translation, $text ) => $labels[ $text ] ?? $translation, 10, 2 );
} );

/** Present the course picker below the native product introduction. */
add_action( 'wp', static function () {
    if ( ! is_singular( 'product' )
        || ! function_exists( 'mm_academy_render_product_selector' )
        || ! function_exists( 'mm_academy_render_product_device_policy' )
        || ! mm_academy_is_course( get_queried_object_id() )
    ) {
        return;
    }

    add_filter( 'body_class', static fn( array $classes ): array => array_merge( $classes, array( 'mm-course-product' ) ) );
    add_filter( 'cn/page-keys', static fn( array $keys ): array => array_merge( $keys, array( 'academy-course' ) ), 30 );

    remove_action( 'woocommerce_single_product_summary', 'mm_academy_render_product_selector', 30 );
    remove_action( 'woocommerce_single_product_summary', 'mm_academy_render_product_device_policy', 32 );
    add_action( 'woocommerce_single_product_summary', static function () {
        ?>
        <a class="mm-course-jump" href="#course-sections">
            گزینه‌های ثبت‌نام <span aria-hidden="true">↓</span>
        </a>
        <?php
    }, 24 );
    add_action( 'woocommerce_after_single_product_summary', static function () {
        echo '<div id="course-sections" class="mm-course-enrollment" tabindex="-1">';
        mm_academy_render_product_selector();
        mm_academy_render_product_device_policy();
        echo '</div>';
    }, 5 );

    add_filter( 'woocommerce_single_product_image_thumbnail_html', static function ( $html ) {
        if ( ! str_contains( $html, 'woocommerce-product-gallery__image--placeholder' ) ) {
            return $html;
        }

        $portrait = get_stylesheet_directory_uri() . '/assets/images/mahmoud-moghaddasi.jpg';
        ob_start();
        ?>
        <figure class="mm-course-instructor">
            <img class="mm-course-instructor__photo" src="<?php echo esc_url( $portrait ); ?>" alt="" width="640" height="640" decoding="async">
            <figcaption class="mm-course-instructor__caption">
                <span>مدرس دوره</span>
                <strong>محمود مقدسی</strong>
            </figcaption>
        </figure>
        <?php
        return ob_get_clean();
    } );
}, 20 );
