<?php
/**
 * VoiceWeb theme bootstrap: load infrastructure, helpers and hook registrations.
 *
 * @package voiceweb
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! isset( $content_width ) ) {
	$content_width = 1320;
}

require_once get_theme_file_path( 'inc/helpers.php' );
require_once get_template_directory() . '/inc/security.php';
require_once get_template_directory() . '/inc/log.php';
require_once get_template_directory() . '/inc/fonts.php';
require_once get_template_directory() . '/inc/assets.php';
require_once get_template_directory() . '/inc/acf-field-groups.php';
require_once get_template_directory() . '/inc/admin.php';
require_once get_template_directory() . '/inc/site-settings.php';
require_once get_template_directory() . '/inc/search.php';
require_once get_template_directory() . '/inc/actions.php';
require_once get_template_directory() . '/inc/filters.php';
require_once get_template_directory() . '/inc/ajax-callbacks.php';
require_once get_template_directory() . '/inc/woocommerce.php';
require_once get_template_directory() . '/inc/front-page.php';
require_once get_template_directory() . '/inc/gift-landing.php';
require_once get_template_directory() . '/inc/brand.php';
require_once get_template_directory() . '/inc/category-landing.php';
require_once get_template_directory() . '/inc/leather-magazine.php';
require_once get_template_directory() . '/inc/launch.php';

/**
 * Citynet - Delay Google Analytics
 * Reduce initial JavaScript and forced reflow.
 */
add_filter('wp_template_enhancement_output_buffer', function ($html) {

    if (is_admin() || !class_exists('WP_HTML_Tag_Processor')) {
        return $html;
    }

    $processor = new WP_HTML_Tag_Processor($html);

    while ($processor->next_tag('SCRIPT')) {

        $src = $processor->get_attribute('src');

        if (!is_string($src) || !$src) {
            continue;
        }

        $url = wp_parse_url($src);

        if (
            ($url['host'] ?? '') !== 'www.googletagmanager.com' ||
            ($url['path'] ?? '') !== '/gtag/js'
        ) {
            continue;
        }

        parse_str($url['query'] ?? '', $query);

        if (($query['id'] ?? '') !== 'G-BZC4DVVJSF') {
            continue;
        }

        $type = $processor->get_attribute('type');

        if ($type && !in_array(strtolower($type), [
            'text/javascript',
            'application/javascript'
        ], true)) {
            continue;
        }

        $js = <<<'JS'
(function () {
    const placeholder = document.currentScript;
    if (!placeholder) return;

    let loaded = false;
    let timer;

    const events = [
        'pointerdown',
        'touchstart',
        'scroll',
        'keydown'
    ];

    function loadAnalytics() {
        if (loaded) return;
        loaded = true;

        clearTimeout(timer);
        window.removeEventListener('load', startTimer);

        events.forEach(function (event) {
            window.removeEventListener(event, loadAnalytics);
        });

        const script = document.createElement('script');

        Array.from(placeholder.attributes).forEach(function (attr) {
            if (!['data-citynet-src', 'nonce'].includes(attr.name)) {
                script.setAttribute(attr.name, attr.value);
            }
        });

        if (placeholder.nonce) {
            script.nonce = placeholder.nonce;
        }

        script.async = true;
        script.src = placeholder.getAttribute('data-citynet-src');

        placeholder.replaceWith(script);
    }

    function startTimer() {
        if (!loaded) {
            timer = setTimeout(loadAnalytics, 5000);
        }
    }

    events.forEach(function (event) {
        window.addEventListener(event, loadAnalytics, {
            passive: true
        });
    });

    if (document.readyState === 'complete') {
        startTimer();
    } else {
        window.addEventListener('load', startTimer, {
            once: true
        });
    }
})();
JS;

        if ($processor->set_modifiable_text($js)) {
            $processor->set_attribute('data-citynet-src', $src);
            $processor->remove_attribute('src');
        }
    }

    return $processor->get_updated_html();

}, 999);


// Optional media URL versioning; enable when the site's cache policy needs it.
// require_once get_template_directory() . '/inc/cache.php';
