<?php
/** Remove only this plugin's owned drop-in and configuration. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
if ( ! defined( 'AVAN_OBJECT_CACHE_PLUGIN_FILE' ) ) { define( 'AVAN_OBJECT_CACHE_PLUGIN_FILE', __DIR__ . '/avan-object-cache.php' ); }
require_once __DIR__ . '/includes/class-avan-cache-guard.php';
require_once __DIR__ . '/includes/class-avan-cache-admin.php';
Avan_Cache_Admin::uninstall();
