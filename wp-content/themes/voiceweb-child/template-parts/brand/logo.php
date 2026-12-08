<?php
/**
 * VoiceWeb branding: accessible, scalable wordmark.
 * The former 280x96 bitmap was squeezed into a 46px square and clipped.
 * Keep parent's header/footer classes and navigation unchanged.
 */
defined( 'ABSPATH' ) || exit;
$context = ( $args['context'] ?? 'header' ) === 'footer' ? 'footer' : 'header';
$brand_class = $context === 'footer' ? 'cn-footer__logo' : 'cn-header-logo';
?>
<a class="<?php echo esc_attr( $brand_class . ' avan-brand mm-brand mm-brand--' . $context ); ?>"
   href="<?php echo esc_url( home_url( '/' ) ); ?>"
   aria-label="<?php echo esc_attr( 'محمود مقدسی، صفحه اصلی' ); ?>">
    <img class="mm-brand__mark" src="<?php echo esc_url( get_stylesheet_directory_uri() . '/assets/images/moghaddasi-mark.svg' ); ?>"
         alt="" aria-hidden="true" width="52" height="52" decoding="async">
    <span class="mm-brand__wordmark">
        <strong class="mm-brand__title" lang="fa">محمود مقدسی</strong>
        <span class="mm-brand__tagline" lang="fa">فلسفه، روان‌شناسی و زندگی</span>
    </span>
</a>
