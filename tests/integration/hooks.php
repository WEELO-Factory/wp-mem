<?php
/**
 * Load the WordPress hook dispatcher without opening a database or sending mail.
 * Run with php tests/integration/hooks.php /path/to/wordpress
 */
$root = rtrim( $argv[1] ?? '', '/' );
if ( ! is_file( $root . '/wp-includes/plugin.php' ) ) {
	fwrite( STDERR, "Pass the directory of an unpacked WordPress distribution.\n" );
	exit( 2 );
}
define( 'ABSPATH', $root . '/' );
require ABSPATH . 'wp-includes/plugin.php';

// The hook registry is real. Only the environment and storage are test doubles.
function plugins_url() { return 'https://demo.invalid/wp-content/plugins/wp-mem'; }
function trailingslashit( $dir ) { return rtrim( $dir, '/' ) . '/'; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function esc_html_e( $s ) { echo htmlspecialchars( $s ); }
function esc_url( $s ) { return htmlspecialchars( $s ); }
function esc_attr( $s ) { return htmlspecialchars( $s ); }
function admin_url( $path = '' ) { return 'https://demo.invalid/wp-admin/' . $path; }
function is_admin() { return true; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['capabilities'] ?? array( 'read', 'edit_pages' ), true ); }
function is_user_logged_in() { return true; }
function get_current_user_id() { return $GLOBALS['user'] ?? 7; }
function get_current_blog_id() { return $GLOBALS['site'] ?? 2; }
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return $GLOBALS['site_options'][ get_current_blog_id() ][ $key ] ?? $default;
	}
}
function get_user_option( $key, $id = 0 ) {
	return $GLOBALS['options'][ get_current_blog_id() ][ $id ?: get_current_user_id() ][ $key ] ?? false;
}
function update_user_option( $id, $key, $value, $global = false ) {
	expect( ! $global, 'Unexpected network option' );
	$GLOBALS['options'][ get_current_blog_id() ][ $id ][ $key ] = $value;
	return true;
}
function wp_verify_nonce( $nonce, $action ) {
	return 'good' === $nonce && WP_MEM_SWITCH_NONCE_ACTION === $action;
}
function wp_nonce_field( $action, $key = '_wpnonce' ) {
	echo '<input name="' . esc_attr( $key ) . '" value="good">';
}
function wp_die( $message, $title = '', $args = array() ) {
	throw new RuntimeException( $message, (int) ( $args['response'] ?? 500 ) );
}
function wp_unslash( $s ) { return $s; }
function sanitize_key( $s ) { return $s; }
function sanitize_text_field( $s ) { return trim( $s ); }
function wp_safe_redirect( $url ) { throw new Redirect( $url ); }
class Redirect extends LogicException {}
class WP_REST_Server {
	const READABLE = 'GET';
	const CREATABLE = 'POST';
	const EDITABLE = 'POST, PUT, PATCH';
	const DELETABLE = 'DELETE';
	const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
}
function register_rest_route( $namespace, $path, $routes ) {
	expect( 'wp-mem/v1' === $namespace, "Unexpected namespace for $path" );
	if ( isset( $routes['callback'] ) ) {
		$routes = array( $routes );
	}
	foreach ( $routes as $route ) {
		if ( ! is_array( $route ) || ! isset( $route['callback'] ) ) {
			continue;
		}
		foreach ( array( 'callback', 'permission_callback' ) as $name ) {
			expect( is_callable( $route[ $name ] ?? null ), "Invalid $name for $path" );
		}
		$GLOBALS['routes'][] = $path;
	}
}
function expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
function redirected( $action ) {
	try {
		do_action( $action );
	} catch ( Redirect $redirect ) {
		return $redirect->getMessage();
	}
	return false;
}

require dirname( __DIR__, 2 ) . '/wp-mem.php';
do_action( 'plugins_loaded' );
do_action( 'rest_api_init' );
echo count( $GLOBALS['routes'] ?? array() ) . " registered REST handlers have callable permission checks.\n";

expect( false !== has_action( 'load-index.php', 'wp_mem_entry_maybe_redirect_dashboard' ), 'Missing route' );
expect( redirected( 'load-index.php' ) === admin_url( 'admin.php?page=wp-mem' ), 'Default workspace' );
$_GET['wp_mem_native'] = '1';
expect( ! redirected( 'load-index.php' ), 'Native dashboard bypass' );
$_GET = array();
ob_start();
wp_mem_entry_render_page();
$html = ob_get_clean();
expect( str_contains( $html, 'wp-mem-root' ) && str_contains( $html, 'wp-mem-switch' ), 'Fallback markup' );
$attrs = apply_filters( 'wp_script_attributes', array( 'id' => 'wp-mem-boot-js' ) );
expect( 'module' === $attrs['type'], 'Workspace script must load as a module' );

$action = 'admin_post_' . WP_MEM_SWITCH_ACTION;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array( 'target' => 'native', '_wpnonce' => 'bad' );
try {
	redirected( $action );
	throw new RuntimeException( 'Invalid token accepted' );
} catch ( RuntimeException $error ) {
	expect( 403 === $error->getCode(), 'Invalid nonce status' );
}
$_POST['_wpnonce'] = 'good';
$_POST['redirect'] = 'https://example.org/';
expect( redirected( $action ) === admin_url( 'index.php' ), 'Native mode destination' );
$_SERVER['REQUEST_METHOD'] = 'GET';
expect( ! redirected( 'load-index.php' ), 'Native preference' );
$GLOBALS['site'] = 4;
expect( (bool) redirected( 'load-index.php' ), 'Site option isolation' );
$GLOBALS['site'] = 2;
$GLOBALS['user'] = 12;
expect( (bool) redirected( 'load-index.php' ), 'User option isolation' );
$GLOBALS['user'] = 7;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['target'] = 'workspace';
expect( redirected( $action ) === admin_url( 'admin.php?page=wp-mem' ), 'Workspace destination' );
echo "Passed WordPress hook, routing, rendering and switch checks.\n";
