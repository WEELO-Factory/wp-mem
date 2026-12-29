<?php
/**
 * Constants that WordPress defines at runtime but that the stubs omit.
 * Keep this file free of plugin-specific defines that change includes/ analysis.
 *
 * @package wp-mem
 */

if ( ! defined( 'LOGGED_IN_COOKIE' ) ) {
	define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in' );
}
