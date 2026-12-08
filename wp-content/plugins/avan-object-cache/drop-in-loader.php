<?php
/**
 * Avan Object Cache drop-in template (not a standalone plugin).
 * Description: Memcached object cache bootstrap managed by the Avan Object Cache plugin.
 * Version: 1.0.1
 * AVAN_OBJECT_CACHE_DROPIN_V1
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
// Compatibility for installations that activated this template in version 1.0.0.
if ( basename( __FILE__ ) !== 'object-cache.php' ) {
    require_once __DIR__ . '/avan-object-cache.php';
    return;
}
if ( function_exists( 'wp_cache_init' ) ) { return; }

// This file is copied verbatim to wp-content/object-cache.php. No database reads here.
$avan_config_file = WP_CONTENT_DIR . '/avan-object-cache-config.php';
$avan_trip = static function ( string $reason ): void {
    if ( class_exists( 'Avan_Cache_Guard', false ) ) {
        Avan_Cache_Guard::trip( $reason );
        return;
    }
    // Keep recovery safe even when plugin files are temporarily absent during an update.
    $path = WP_CONTENT_DIR . '/avan-object-cache-disabled.php';
    $handle = @fopen( $path, 'x' );
    if ( $handle ) {
        @fwrite( $handle, "<?php\n/* AVAN_OBJECT_CACHE_LATCH_V1 */\nif ( ! defined( 'ABSPATH' ) ) { exit; }\nreturn array( 'reason' => 'bootstrap' );\n" );
        @fclose( $handle );
    }
};

if ( ! is_file( $avan_config_file ) || ! is_readable( $avan_config_file ) ) {
    // An installed loader with a missing configuration must not later resume old keys on restore.
    $avan_trip( 'missing_config' );
    $GLOBALS['avan_object_cache_boot_status'] = array( 'state' => 'not_configured' );
    unset( $avan_config_file, $avan_trip );
    return;
}

try {
    $avan_config = require $avan_config_file;
    if ( ! is_array( $avan_config ) ) {
        throw new RuntimeException( 'Invalid cache configuration.' );
    }
    if ( ( $avan_config['enabled'] ?? false ) !== true ) {
        $avan_trip( 'configuration_disabled' );
        $GLOBALS['avan_object_cache_boot_status'] = array( 'state' => 'disabled' );
        return;
    }
    if ( ( $avan_config['version'] ?? 0 ) !== 1 || ! isset( $avan_config['namespace'] ) || ! is_string( $avan_config['namespace'] ) || ! preg_match( '/^[a-f0-9]{32}$/D', $avan_config['namespace'] ) ) {
        throw new RuntimeException( 'Invalid cache configuration.' );
    }
    $avan_plugin_directory = $avan_config['plugin_directory'] ?? 'avan-object-cache';
    if ( ! is_string( $avan_plugin_directory ) || ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $avan_plugin_directory ) ) {
        throw new RuntimeException( 'Invalid plugin directory.' );
    }
    $avan_plugin_root = ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins' ) . '/' . $avan_plugin_directory;
    foreach ( array( 'class-avan-cache-guard.php', 'class-avan-cache-backend.php', 'class-avan-object-cache.php', 'object-cache-api.php' ) as $avan_required ) {
        if ( ! is_readable( $avan_plugin_root . '/includes/' . $avan_required ) ) {
            throw new RuntimeException( 'Cache plugin files are unavailable.' );
        }
    }
    require_once $avan_plugin_root . '/includes/class-avan-cache-guard.php';
    if ( defined( 'AVAN_OBJECT_CACHE_DISABLED' ) && AVAN_OBJECT_CACHE_DISABLED ) {
        $avan_trip( 'emergency_disabled' );
        $GLOBALS['avan_object_cache_boot_status'] = array( 'state' => 'emergency_disabled' );
        return;
    }
    if ( Avan_Cache_Guard::is_tripped() ) {
        $GLOBALS['avan_object_cache_boot_status'] = array( 'state' => 'latched' );
        return;
    }
    $avan_config['on_failure'] = array( 'Avan_Cache_Guard', 'trip' );
    if ( defined( 'AVAN_OBJECT_CACHE_USERNAME' ) ) { $avan_config['username'] = (string) AVAN_OBJECT_CACHE_USERNAME; }
    if ( defined( 'AVAN_OBJECT_CACHE_PASSWORD' ) ) { $avan_config['password'] = (string) AVAN_OBJECT_CACHE_PASSWORD; }
    require_once $avan_plugin_root . '/includes/class-avan-cache-backend.php';
    require_once $avan_plugin_root . '/includes/class-avan-object-cache.php';
    $avan_backend = Avan_Cache_Backend::connect( $avan_config );
    if ( ! $avan_backend ) {
        throw new RuntimeException( 'Memcached is unavailable.' );
    }
    $avan_cache = new Avan_Object_Cache( $avan_config, $avan_backend );
    if ( ! $avan_cache->is_persistent() ) {
        throw new RuntimeException( 'Persistent cache could not be initialized.' );
    }
    $GLOBALS['avan_object_cache_config'] = $avan_config;
    $GLOBALS['avan_object_cache_instance'] = $avan_cache;
    $GLOBALS['avan_object_cache_boot_status'] = array( 'state' => 'persistent' );
    // Declare the replacement API only after startup succeeds. Otherwise core loads its own API.
    require_once $avan_plugin_root . '/includes/object-cache-api.php';
} catch ( Throwable $avan_error ) {
    $avan_trip( 'bootstrap_failure' );
    $GLOBALS['avan_object_cache_boot_status'] = array( 'state' => 'unavailable' );
    unset( $GLOBALS['avan_object_cache_instance'], $GLOBALS['avan_object_cache_config'] );
}
unset( $avan_config_file, $avan_config, $avan_trip, $avan_plugin_directory, $avan_plugin_root, $avan_required, $avan_backend, $avan_cache, $avan_error );
