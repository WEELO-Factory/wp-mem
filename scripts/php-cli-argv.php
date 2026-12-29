<?php
/**
 * @package wp-mem
 *
 * @return void
 */

declare( strict_types=1 );

/**
 * Return the current process CLI arguments as a list of strings.
 *
 * @return list<string>
 */
function wp_mem_cli_argv(): array {
	if ( ! isset( $_SERVER['argv'] ) || ! is_array( $_SERVER['argv'] ) ) {
		return array();
	}

	$argv = array();
	foreach ( $_SERVER['argv'] as $argument ) {
		if ( ! is_string( $argument ) ) {
			return array();
		}
		$argv[] = $argument;
	}

	return $argv;
}
