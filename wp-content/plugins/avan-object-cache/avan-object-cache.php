<?php
/**
 * Plugin Name: آبجکت‌کش آوان
 * Description: آبجکت‌کش دائمی وردپرس با Memcached، تست اتصال و مدیریت مستقل از کش صفحات.
 * Version: 1.0.1
 * Requires at least: 6.1
 * Requires PHP: 7.4
 * Author: Avan Charm
 * Text Domain: avan-object-cache
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'AVAN_OBJECT_CACHE_VERSION', '1.0.1' );
define( 'AVAN_OBJECT_CACHE_PLUGIN_FILE', __FILE__ );
require_once __DIR__ . '/includes/class-avan-cache-guard.php';
require_once __DIR__ . '/includes/class-avan-cache-admin.php';

Avan_Cache_Admin::register();
register_activation_hook( __FILE__, array( 'Avan_Cache_Admin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Avan_Cache_Admin', 'deactivate' ) );
