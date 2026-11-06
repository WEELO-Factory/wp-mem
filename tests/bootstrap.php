<?php
/**
 * Unit test bootstrap: Composer autoload, ABSPATH, and minimal stand-ins for
 * the WordPress classes the plugin type-hints. WordPress functions are stubbed
 * per test with Brain Monkey.
 *
 * @package WpMem
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require __DIR__ . '/stubs.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/wordpress/' );
}

if ( ! defined( 'WpMem\\PLUGIN_FILE' ) ) {
	define( 'WpMem\\PLUGIN_FILE', dirname( __DIR__ ) . '/wp-mem.php' );
}

foreach ( array(
	'MINUTE_IN_SECONDS' => 60,
	'HOUR_IN_SECONDS'   => 3600,
	'DAY_IN_SECONDS'    => 86400,
	'ARRAY_A'           => 'ARRAY_A',
	'OBJECT'            => 'OBJECT',
) as $wpmem_constant => $wpmem_seconds ) {
	if ( ! defined( $wpmem_constant ) ) {
		define( $wpmem_constant, $wpmem_seconds );
	}
}

if ( ! defined( 'WpMem\\VERSION' ) ) {
	// The plugin file is never loaded in unit tests; read its VERSION so the two cannot drift.
	preg_match( "/^const VERSION\s*=\s*'([^']+)';/m", (string) file_get_contents( dirname( __DIR__ ) . '/wp-mem.php' ), $wpmem_version );
	define( 'WpMem\\VERSION', $wpmem_version[1] ?? '0.0.0' );
}
