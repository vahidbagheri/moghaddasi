<?php
/**
 * Plugin Name: VoiceWeb Client Administrator
 * Description: A separate site manager role without plugin administration.
 */
namespace VoiceWeb\ClientAdmin;

defined( 'ABSPATH' ) || exit;

const ROLE = 'voiceweb_client_admin';
const PLUGIN_CAPS = array(
	'activate_plugins', 'deactivate_plugins', 'install_plugins', 'upload_plugins',
	'edit_plugins', 'update_plugins', 'delete_plugins', 'resume_plugins', 'manage_network_plugins',
);

// Keep WooCommerce and other custom capabilities in sync without rewriting
// the roles option on every request or changing any existing user assignment.
add_action( 'init', static function () {
	$role = get_role( ROLE );
	if ( $role && ! is_admin() && PHP_SAPI !== 'cli' ) {
		return;
	}
	$admin = get_role( 'administrator' );
	if ( ! $admin ) {
		return;
	}
	$wanted = array_diff_key( $admin->capabilities, array_flip( PLUGIN_CAPS ) );
	if ( ! $role ) {
		add_role( ROLE, 'مدیر سایت (بدون افزونه‌ها)', $wanted );
		return;
	}
	foreach ( array_diff_key( $role->capabilities, $wanted ) as $cap => $grant ) {
		$role->remove_cap( $cap );
	}
	foreach ( $wanted as $cap => $grant ) {
		if ( ( $role->capabilities[ $cap ] ?? null ) !== $grant ) {
			$role->add_cap( $cap, $grant );
		}
	}
}, 99 );

function is_client( \WP_User $user ): bool {
	return in_array( ROLE, $user->roles, true ) && ! in_array( 'administrator', $user->roles, true );
}

// Also cover per-user grants. Core checks these for direct URLs, AJAX and REST.
add_filter( 'user_has_cap', static function ( $caps, $required, $args, $user ) {
	if ( is_client( $user ) ) {
		foreach ( PLUGIN_CAPS as $cap ) {
			unset( $caps[ $cap ] );
		}
		// WordPress normally derives this unrelated permission from install_plugins.
		if ( ! is_multisite() && ! empty( $caps['manage_options'] ) ) {
			$caps['view_site_health_checks'] = true;
		}
	}
	return $caps;
}, PHP_INT_MAX, 4 );

add_action( 'admin_menu', static function () {
	if ( is_client( wp_get_current_user() ) ) {
		remove_menu_page( 'plugins.php' );
	}
}, PHP_INT_MAX );

add_filter( 'debug_information', static function ( $info ) {
	if ( is_client( wp_get_current_user() ) ) {
		unset( $info['wp-plugins-active'], $info['wp-plugins-inactive'], $info['wp-mu-plugins'], $info['wp-dropins'] );
	}
	return $info;
}, 100 );

add_filter( 'site_status_tests', static function ( $tests ) {
	if ( is_client( wp_get_current_user() ) ) {
		unset( $tests['direct']['plugin_version'] );
	}
	return $tests;
} );

// Keep the administrator account protected even when WooCommerce is disabled.
add_filter( 'editable_roles', static function ( $roles ) {
	if ( is_client( wp_get_current_user() ) ) {
		foreach ( $roles as $name => $role ) {
			if ( 'administrator' === $name || ! empty( $role['capabilities']['activate_plugins'] ) ) {
				unset( $roles[ $name ] );
			}
		}
	}
	return $roles;
} );

add_filter( 'map_meta_cap', static function ( $caps, $cap, $user_id, $args ) {
	if ( ! isset( $args[0] ) || ! in_array( $cap, array( 'edit_user', 'promote_user', 'remove_user', 'delete_user' ), true ) ) {
		return $caps;
	}
	$actor = get_userdata( $user_id );
	if ( $actor && is_client( $actor ) ) {
		$target = get_userdata( $args[0] );
		if ( $target && in_array( 'administrator', $target->roles, true ) ) {
			return array( 'do_not_allow' );
		}
	}
	return $caps;
}, 20, 4 );

add_filter( 'pre_update_option_default_role', static function ( $value, $old ) {
	if ( is_client( wp_get_current_user() ) && in_array( $value, array( 'administrator', ROLE ), true ) ) {
		return $old;
	}
	return $value;
}, 10, 2 );

// The WooCommerce status page also uses this REST response internally.
add_filter( 'woocommerce_rest_prepare_system_status', static function ( $response ) {
	if ( is_client( wp_get_current_user() ) ) {
		$data = $response->get_data();
		foreach ( array( 'active_plugins', 'inactive_plugins', 'dropins_mu_plugins' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$data[ $key ] = array();
			}
		}
		$response->set_data( $data );
	}
	return $response;
}, 100 );

function filter_woo_settings( $settings ) {
	if ( ! is_client( wp_get_current_user() ) ) {
		return $settings;
	}
	if ( isset( $settings['plugins'] ) ) {
		$settings['plugins']['installedPlugins'] = array();
		$settings['plugins']['activePlugins']    = array();
	}
	if ( isset( $settings['blueprint_step_groups'] ) ) {
		$settings['blueprint_step_groups'] = array_values( array_filter(
			$settings['blueprint_step_groups'],
			static fn( $group ) => 'plugins' !== $group['id']
		) );
	}
	return $settings;
}
add_filter( 'woocommerce_admin_shared_settings', __NAMESPACE__ . '\\filter_woo_settings', 100 );
add_filter( 'woocommerce_components_settings', __NAMESPACE__ . '\\filter_woo_settings', 100 );

function is_plugin_request( \WP_REST_Request $request ): bool {
	$route = strtolower( untrailingslashit( $request->get_route() ) );
	if ( in_array( $route, array( '/wc-admin/plugins/active', '/wc-admin/plugins/installed', '/wc-admin/marketing/overview/installed-plugins' ), true ) ) {
		return true;
	}
	$plugin_steps = array( 'installPlugin', 'activatePlugin' );
	if ( '/wc-admin/blueprint/import-step' === $route ) {
		return in_array( $request['step_definition']['step'] ?? '', $plugin_steps, true );
	}
	if ( '/wc-admin/blueprint/export' === $route ) {
		$steps = $request['steps'];
		foreach ( $plugin_steps as $step ) {
			if ( in_array( $step, (array) ( $steps['settings'] ?? array() ), true ) ) {
				return true;
			}
		}
		return ! empty( $steps['plugins'] );
	}
	return false;
}

add_filter( 'rest_pre_dispatch', static function ( $result, $server, $request ) {
	if ( is_plugin_request( $request ) && is_client( wp_get_current_user() ) ) {
		return new \WP_Error( 'voiceweb_plugins_forbidden', 'دسترسی به افزونه‌ها مجاز نیست.', array( 'status' => 403 ) );
	}
	return $result;
}, 10, 3 );
