<?php
/**
 * Shared client helper script registration for classic admin and block editor scripts.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_register_shared_helpers_script' ) ) {
	/**
	 * Register the shared browser helpers script (`window.wpMemHelpers`) if not already registered.
	 *
	 * @return string Registered script handle, or empty string if the bundle file is missing.
	 */
	function wp_mem_register_shared_helpers_script() {
		$handle = 'wp-mem-helpers';

		if ( function_exists( 'wp_script_is' ) && wp_script_is( $handle, 'registered' ) ) {
			return $handle;
		}

		$base_dir = defined( 'WP_MEM_DIR' )
			? WP_MEM_DIR
			: plugin_dir_path( dirname( __DIR__ ) . '/wp-mem.php' );
		$base_url = defined( 'WP_MEM_URL' )
			? WP_MEM_URL
			: plugin_dir_url( dirname( __DIR__ ) . '/wp-mem.php' );

		$script_rel  = 'assets/admin/helpers.js';
		$script_path = $base_dir . $script_rel;
		if ( ! is_file( $script_path ) ) {
			return '';
		}

		wp_register_script(
			$handle,
			$base_url . $script_rel,
			array(),
			(string) filemtime( $script_path ),
			true
		);

		return $handle;
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'init', 'wp_mem_register_shared_helpers_script', 5 );
}
