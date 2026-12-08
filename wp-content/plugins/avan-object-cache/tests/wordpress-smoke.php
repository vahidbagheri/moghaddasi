<?php
/** Read-only installed-site smoke test; run with the local database port as a PHP -d option. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 403 ); exit; }
define( 'DISABLE_WP_CRON', true );
define( 'WP_USE_THEMES', false );
define( 'WP_ADMIN', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
$_SERVER['REQUEST_URI'] = '/wp-admin/options-general.php?page=avan-object-cache';
require dirname( __DIR__, 4 ) . '/wp-load.php';
add_filter( 'pre_wp_mail', '__return_false' );
require_once dirname( __DIR__ ) . '/avan-object-cache.php';
$administrators = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $administrators ) { fwrite( STDERR, "No administrator is available for render verification.\n" ); exit( 1 ); }
wp_set_current_user( (int) $administrators[0] );
$snapshot = static function () use ( $wpdb ): array {
    return array(
        'options' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ),
        'products' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='product'" ),
        'dropin' => file_exists( WP_CONTENT_DIR . '/object-cache.php' ),
        'config' => file_exists( WP_CONTENT_DIR . '/avan-object-cache-config.php' ),
    );
};
$before = $snapshot();
Avan_Cache_Admin::activate( false );
ob_start();
Avan_Cache_Admin::page();
$html = ob_get_clean();
$checks = array(
    'admin_form_rendered' => strpos( $html, 'تست و فعال‌سازی آبجکت‌کش' ) !== false,
    'nonce_rendered' => strpos( $html, '_wpnonce' ) !== false,
    'settings_defaults_present' => strpos( $html, '127.0.0.1' ) !== false && strpos( $html, '11211' ) !== false,
    'runtime_status_truthful' => Avan_Cache_Admin::status()['persistent'] === ( is_a( $GLOBALS['wp_object_cache'], 'Avan_Object_Cache' ) && $GLOBALS['wp_object_cache']->is_persistent() ),
);
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_cache_delete( 'plugins', 'plugins' );
$plugins = get_plugins( '/avan-object-cache' );
$checks['only_main_file_is_recognized_as_plugin'] = array_keys( $plugins ) === array( 'avan-object-cache.php' );
if ( ! class_exists( 'Memcached', false ) ) {
    $method = ( new ReflectionClass( 'Avan_Cache_Admin' ) )->getMethod( 'probe' );
    $method->setAccessible( true );
    $rejected = false;
    try {
        $method->invoke( null, array( 'backend' => 'memcached', 'host' => '127.0.0.1', 'port' => 11211, 'namespace' => str_repeat( 'a', 32 ), 'timeout_ms' => 250 ) );
    } catch ( RuntimeException $error ) { $rejected = true; }
    $checks['missing_extension_rejected'] = $rejected;
}
$after = $snapshot();
$checks['activation_and_probe_leave_data_and_dropin_unchanged'] = $before === $after;
echo wp_json_encode( array( 'checks' => $checks, 'before' => $before, 'after' => $after ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . PHP_EOL;
exit( in_array( false, $checks, true ) ? 1 : 0 );
