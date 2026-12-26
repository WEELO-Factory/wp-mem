<?php
/**
 * Feature #14: Scoped keyboard cell traversal for core/table blocks in the block editor.
 *
 * Preserves core/table markup (thead, tbody, tfoot) and lets Tab / Shift+Tab move
 * across cells in row-major order while exiting the table cleanly at the first and last cells.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_feature_14_enqueue_block_editor_assets' ) ) {
	/**
	 * Enqueue the scoped core/table keyboard traversal helper on block editor screens.
	 *
	 * @return void
	 */
	function wp_mem_feature_14_enqueue_block_editor_assets() {
		$base_dir = defined( 'WP_MEM_DIR' )
			? WP_MEM_DIR
			: plugin_dir_path( dirname( __DIR__ ) . '/wp-mem.php' );
		$base_url = defined( 'WP_MEM_URL' )
			? WP_MEM_URL
			: plugin_dir_url( dirname( __DIR__ ) . '/wp-mem.php' );

		$script_path = $base_dir . 'assets/features/14.js';
		if ( ! is_file( $script_path ) ) {
			return;
		}

		$deps = array();
		if ( function_exists( 'wp_mem_register_shared_helpers_script' ) && '' !== wp_mem_register_shared_helpers_script() ) {
			$deps[] = 'wp-mem-helpers';
		}

		wp_enqueue_script(
			'wp-mem-feature-14-table-nav',
			$base_url . 'assets/features/14.js',
			$deps,
			(string) filemtime( $script_path ),
			true
		);
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'enqueue_block_editor_assets', 'wp_mem_feature_14_enqueue_block_editor_assets', 20 );
}
