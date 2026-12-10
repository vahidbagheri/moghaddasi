
<?php
defined('ABSPATH') || exit;

/**
 * Academy Currency UI
 * Uses the existing secure currency handler.
 */

// Prevent switching when non-course products are in cart.
function mm_currency_is_locked(): bool {
    if (!function_exists('WC') || !WC()->cart) {
        return false;
    }

    foreach (WC()->cart->get_cart() as $item) {
        if (!mm_academy_is_course((int) $item['product_id'])) {
            return true;
        }
    }

    return false;
}

function mm_currency_form(): void {
    $current = mm_academy_currency();
    $locked = mm_currency_is_locked();

    $redirect = wp_validate_redirect(
        wp_unslash($_SERVER['REQUEST_URI'] ?? '/'),
        home_url('/')
    );
    ?>
    <form class="mm-currency-form"
          method="post"
          action="<?php echo esc_url(admin_url('admin-post.php')); ?>">

        <input type="hidden" name="action"
               value="mm_academy_currency">

        <input type="hidden" name="redirect_to"
               value="<?php echo esc_attr($redirect); ?>">

        <?php wp_nonce_field('mm_academy_currency', 'nonce', false); ?>

        <div class="mm-currency-options"
             role="group"
             aria-label="انتخاب واحد پرداخت">

            <?php foreach (array(
                'IRR' => 'ریال',
                'USD' => 'دلار'
            ) as $code => $name) : ?>

                <button type="submit"
                        name="currency"
                        value="<?php echo esc_attr($code); ?>"
                        class="mm-currency-option <?php echo $current === $code ? 'active' : ''; ?>"
                        aria-pressed="<?php echo $current === $code ? 'true' : 'false'; ?>"
                        <?php disabled($locked || $current === $code); ?>>

                    <?php echo esc_html($name); ?>

                </button>

            <?php endforeach; ?>
        </div>

        <?php if ($locked) : ?>
            <small class="mm-currency-warning">
                تغییر ارز برای این سبد خرید فعال نیست.
            </small>
        <?php endif; ?>

    </form>
    <?php
}

// Desktop: beside the language switcher.
add_action('voiceweb/header/after_language', function () {
    ?>
    <div class="mm-desktop-currency" dir="rtl">
        <?php mm_currency_form(); ?>
    </div>
    <?php
});

// Mobile and tablet: original bottom navigation hook.
add_action('voiceweb_auth/mobile_navigation_items', function () {
    $currency = mm_academy_currency();
    ?>
    <button class="vwa-mobile-nav__item mm-mobile-currency"
            type="button"
            data-mm-currency-open
            aria-expanded="false"
            aria-controls="mm-currency-panel"
            aria-label="انتخاب ارز">

        <svg viewBox="0 0 24 24"
             width="23" height="23"
             fill="none" stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">
            <path d="M4 7h15m-4-4 4 4-4 4M20 17H5m4-4-4 4 4 4"/>
        </svg>

        <span><?php echo $currency === 'USD' ? 'دلار' : 'ریال'; ?></span>
    </button>
    <?php
}, 30);

// Mobile currency selection panel.
add_action('wp_footer', function () {
    ?>
    <section id="mm-currency-panel"
             class="mm-currency-panel"
             role="dialog"
             aria-label="انتخاب ارز"
             aria-hidden="true"
             dir="rtl"
             hidden>

        <div class="mm-currency-panel-head">
            <div>
                <small>تنظیم واحد پرداخت</small>
                <h3>انتخاب ارز</h3>
            </div>

            <button type="button"
                    class="mm-currency-close"
                    data-mm-currency-close
                    aria-label="بستن">
                &times;
            </button>
        </div>

        <p>قیمت ریالی و دلاری دوره‌ها مستقل از هم هستند.</p>

        <?php mm_currency_form(); ?>

    </section>
    <?php
}, 45);

// Load CSS and JS.
add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style(
        'mm-currency-ui',
        MM_ACADEMY_URL . 'assets/currency-ui.css',
        array(),
        MM_ACADEMY_VERSION
    );

    wp_enqueue_script(
        'mm-currency-ui',
        MM_ACADEMY_URL . 'assets/currency-ui.js',
        array(),
        MM_ACADEMY_VERSION,
        array('in_footer' => true, 'strategy' => 'defer')
    );
}, 60);
