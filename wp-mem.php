<?php
/**
 * Plugin Name: wp-mem
 * Description: A private writing workspace on the front end of WordPress with deliberate public publishing.
 * Version: 0.0.16
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * Text Domain: wp-mem
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_VERSION' ) ) {
	define( 'WP_MEM_VERSION', '0.0.16' );
}

if ( ! function_exists( 'wp_mem_version' ) ) {
	/**
	 * Return the active wp-mem plugin version.
	 *
	 * Centralizes the single fallback so callers never hardcode semver strings.
	 *
	 * @return string
	 */
	function wp_mem_version() {
		return defined( 'WP_MEM_VERSION' ) ? (string) WP_MEM_VERSION : '0.0.0-dev';
	}
}

if ( ! defined( 'WP_MEM_FILE' ) ) {
	define( 'WP_MEM_FILE', __FILE__ );
}

if ( ! defined( 'WP_MEM_DIR' ) ) {
	$wp_mem_dir = function_exists( 'plugin_dir_path' )
		? plugin_dir_path( __FILE__ )
		: rtrim( __DIR__, '/\\' ) . '/';
	define( 'WP_MEM_DIR', rtrim( $wp_mem_dir, '/\\' ) . '/' );
}

if ( ! defined( 'WP_MEM_URL' ) ) {
	$wp_mem_url = function_exists( 'plugin_dir_url' )
		? plugin_dir_url( __FILE__ )
		: '';
	define( 'WP_MEM_URL', '' !== $wp_mem_url ? rtrim( $wp_mem_url, '/' ) . '/' : '' );
}

/**
 * Load all installed wp-mem PHP modules from includes/ and includes/features/.
 *
 * Each file is optional so #78 can run independently even before sibling
 * feature modules are installed.
 *
 * @return void
 */
function wp_mem_bootstrap_load() {
	static $loaded = false;
	if ( $loaded ) {
		return;
	}
	$loaded = true;

	$patterns = array(
		WP_MEM_DIR . 'includes/*.php',
		WP_MEM_DIR . 'includes/features/*.php',
	);

	foreach ( $patterns as $pattern ) {
		$files = glob( $pattern );
		if ( ! is_array( $files ) || empty( $files ) ) {
			continue;
		}

		sort( $files, SORT_STRING );

		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	}
}

if ( function_exists( 'add_action' ) ) {
	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		register_activation_hook( WP_MEM_FILE, 'wp_mem_privacy_activate' );
	}

	if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
		wp_mem_bootstrap_load();
	} else {
		add_action( 'plugins_loaded', 'wp_mem_bootstrap_load' );
	}
}
