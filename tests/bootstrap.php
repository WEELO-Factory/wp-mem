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
