<?php
/**
 * voiceweb-child bootstrap.
 *
 * The parent theme's central loader (voiceweb/inc/assets.php) handles:
 * - same-path CSS/JS overrides;
 * - root and page-level *-child.js extensions;
 * - automatic discovery of new component CSS/JS files.
 *
 * Keep this file for child-only WordPress hooks and filters. Asset enqueue code
 * should not be added here; see voiceweb/Doc/JS-SASS-LOADING.fa.md.
 * Language-specific fonts can be overridden with the cn/font-config filter;
 * see voiceweb/Doc/FONTS.fa.md.
 *
 * @package voiceweb-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep WordPress-formatted numbers in sync with the front-end language.
 *
 * This runs after WP-Parsidate's number filter, so Persian pages receive
 * Persian digits while translated pages are normalized back to Latin digits.
 *
 * @param string $formatted Formatted number.
 * @return string Language-appropriate formatted number.
 */
function cn_child_localize_formatted_number( $formatted ) {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return $formatted;
	}

	return ( function_exists( 'cn_localize_digits' ) )
		? cn_localize_digits( $formatted )
		: $formatted;
}
add_filter( 'number_format_i18n', 'cn_child_localize_formatted_number', 2000 );

// Add the academy bridge without replacing any parent VoiceWeb feature.
require_once __DIR__ . '/inc/academy-bootstrap.php';
require_once __DIR__ . '/inc/podcast-registration.php';
require_once __DIR__ . '/inc/podcasts.php';

add_filter( 'cn/page-keys', static function ( array $keys ): array {
	if ( is_front_page() ) {
		$keys[] = 'front';
		$keys[] = 'academy-home';
	}
	return $keys;
}, 30 );

// The child hero supplies its own responsive portrait with high fetch priority.
add_action( 'wp', static function () {
	if ( is_front_page() ) {
		remove_action( 'wp_head', 'voiceweb_front_preload_image', 2 );
	}
} );
