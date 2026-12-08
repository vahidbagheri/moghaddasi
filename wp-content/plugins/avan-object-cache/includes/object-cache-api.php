<?php
/** Native WordPress cache API facade. Include only after successful early bootstrap. */
defined( 'ABSPATH' ) || exit;

function wp_cache_init() {
	if ( isset( $GLOBALS['avan_object_cache_instance'] ) && $GLOBALS['avan_object_cache_instance'] instanceof Avan_Object_Cache ) {
		$GLOBALS['wp_object_cache'] = $GLOBALS['avan_object_cache_instance'];
	} else {
		$config = $GLOBALS['avan_object_cache_config'] ?? array();
		$GLOBALS['wp_object_cache'] = new Avan_Object_Cache( $config, Avan_Cache_Backend::connect( $config ) );
	}
	// The loader defines this API only after successful preflight. Keep true thereafter:
	// changing it mid-request could make a repeated wp_start_object_cache() load/redeclare core APIs.
	if ( function_exists( 'wp_using_ext_object_cache' ) ) { wp_using_ext_object_cache( true ); }
}

function wp_cache_add( $key, $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->add( $key, $data, $group, (int) $expire ); }
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->set( $key, $data, $group, (int) $expire ); }
function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->replace( $key, $data, $group, (int) $expire ); }
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) { return $GLOBALS['wp_object_cache']->get( $key, $group, $force, $found ); }
function wp_cache_delete( $key, $group = '' ) { return $GLOBALS['wp_object_cache']->delete( $key, $group ); }
function wp_cache_incr( $key, $offset = 1, $group = '' ) { return $GLOBALS['wp_object_cache']->incr( $key, $offset, $group ); }
function wp_cache_decr( $key, $offset = 1, $group = '' ) { return $GLOBALS['wp_object_cache']->decr( $key, $offset, $group ); }
function wp_cache_get_multiple( $keys, $group = '', $force = false ) { return $GLOBALS['wp_object_cache']->get_multiple( $keys, $group, $force ); }
function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->set_multiple( $data, $group, (int) $expire ); }
function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->add_multiple( $data, $group, (int) $expire ); }
function wp_cache_delete_multiple( array $keys, $group = '' ) { return $GLOBALS['wp_object_cache']->delete_multiple( $keys, $group ); }
function wp_cache_flush() { return $GLOBALS['wp_object_cache']->flush(); }
function wp_cache_flush_runtime() { return $GLOBALS['wp_object_cache']->flush_runtime(); }
function wp_cache_flush_group( $group ) { return $GLOBALS['wp_object_cache']->flush_group( $group ); }
function wp_cache_add_global_groups( $groups ) { $GLOBALS['wp_object_cache']->add_global_groups( $groups ); }
function wp_cache_add_non_persistent_groups( $groups ) { $GLOBALS['wp_object_cache']->add_non_persistent_groups( $groups ); }
function wp_cache_switch_to_blog( $blog_id ) { $GLOBALS['wp_object_cache']->switch_to_blog( $blog_id ); }
function wp_cache_reset() { $GLOBALS['wp_object_cache']->reset(); }
function wp_cache_close() { return true; }
function wp_cache_supports( $feature ) { return in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ), true ); }
