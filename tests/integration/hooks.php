<?php
/**
 * Load the WordPress hook dispatcher without opening a database or sending mail.
 * Run with php tests/integration/hooks.php /path/to/wordpress
 */
require_once dirname( __DIR__, 2 ) . '/scripts/php-cli-argv.php';
$cli_argv = wp_mem_cli_argv();
$root     = rtrim( $cli_argv[1] ?? '', '/' );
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
function esc_html( $s ) { return htmlspecialchars( $s ); }
function esc_html__( $s ) { return $s; }
function esc_html_e( $s ): void { echo htmlspecialchars( $s ); }
function esc_url( $s ) { return htmlspecialchars( $s ); }
function esc_attr( $s ) { return htmlspecialchars( $s ); }
function admin_url( string $path = '' ) { return 'https://demo.invalid/wp-admin/' . $path; }
function home_url( string $path = '' ) { return 'https://demo.invalid/notes' . $path; }
function wp_logout_url() { return 'https://demo.invalid/wp-login.php?action=logout'; }
function is_admin() { return true; }
function get_post_type_object( $type ) {
	return (object) array( 'cap' => (object) array( 'create_posts' => 'edit_' . $type . 's' ) );
}
function absint( $v ) { return abs( (int) $v ); }
function get_userdata() { return false; }
function user_can( mixed $user, $cap ) {
	$id = is_object( $user ) ? $user->ID : (int) $user;
	return $id > 0 && $id === get_current_user_id() && current_user_can( $cap );
}
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['capabilities'] ?? array( 'read', 'edit_pages' ), true ); }
function is_user_logged_in() { return ! empty( $GLOBALS['user'] ?? 7 ); }
function get_current_user_id() { return $GLOBALS['user'] ?? 7; }
function get_current_blog_id() { return $GLOBALS['site'] ?? 2; }
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, bool $default = false ) {
		return $GLOBALS['site_options'][ get_current_blog_id() ][ $key ] ?? $default;
	}
}
function get_user_option( $key, int $id = 0 ) {
	return $GLOBALS['options'][ get_current_blog_id() ][ $id ?: get_current_user_id() ][ $key ] ?? false;
}
function update_user_option( $id, $key, $value, bool $global = false ) {
	expect( ! $global, 'Unexpected network option' );
	$GLOBALS['options'][ get_current_blog_id() ][ $id ][ $key ] = $value;
	return true;
}
function wp_verify_nonce( $nonce, $action ) {
	return 'good' === $nonce && WP_MEM_SWITCH_NONCE_ACTION === $action;
}
function wp_nonce_field( $action, string $key = '_wpnonce' ): void {
	echo '<input name="' . esc_attr( $key ) . '" value="good">';
}
function wp_die( $message, string $title = '', array $args = array() ): void {
	throw new RuntimeException( $message, (int) ( $args['response'] ?? 500 ) );
}
function wp_unslash( $s ) { return $s; }
function sanitize_key( $s ) { return $s; }
function sanitize_text_field( $s ) { return trim( $s ); }
function wp_safe_redirect( $url ): void { throw new Redirect( $url ); }
class Redirect extends LogicException {}
class WP_REST_Server {
	const READABLE = 'GET';
	const CREATABLE = 'POST';
	const EDITABLE = 'POST, PUT, PATCH';
	const DELETABLE = 'DELETE';
	const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
}
function register_rest_field( $object_type, $attribute, array $args = array() ): void {
	foreach ( (array) $object_type as $type ) {
		$GLOBALS['rest_fields'][ $type ][ $attribute ] = $args;
	}
}
function register_setting( $group, $option, $args = array() ): void {
	$GLOBALS['registered_settings'][ $option ] = array(
		'group' => $group,
		'args'  => $args,
	);
}
function add_settings_section( $id, $title, $callback, $page ): void {
	$GLOBALS['settings_sections'][ $page ][ $id ] = array(
		'title'    => $title,
		'callback' => $callback,
	);
}
function add_settings_field( $id, $title, $callback, $page, $section = 'default', $args = array() ): void {
	$GLOBALS['settings_fields'][ $page ][ $section ][ $id ] = array(
		'title'    => $title,
		'callback' => $callback,
		'args'     => $args,
	);
}
function add_settings_error( $setting, $code, $message, $type = 'error' ): void {
	$GLOBALS['settings_errors'][] = array(
		'setting' => $setting,
		'code'    => $code,
		'message' => $message,
		'type'    => $type,
	);
}
function register_rest_route( $namespace, $path, $routes ): void {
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
function expect( $condition, $message ): void {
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
expect( is_callable( $GLOBALS['rest_fields']['comment']['wp_mem_note_anchor']['get_callback'] ?? null ), 'Missing Note anchor reader' );
echo count( $GLOBALS['routes'] ?? array() ) . " registered REST handlers have callable permission checks.\n";

expect( false !== has_action( 'template_redirect', 'wp_mem_entry_frontend' ), 'Missing front end' );
expect( ! redirected( 'load-index.php' ), 'The dashboard must stay native' );
expect( wp_mem_entry_workspace_url() === home_url( '/' ), 'Workspace must support a home URL in a subdirectory' );
add_action( 'wp_mem_test_legacy', 'wp_mem_entry_legacy_redirect' );
expect( redirected( 'wp_mem_test_legacy' ) === home_url( '/' ), 'Old bookmarks must lead to the front end' );
ob_start();
wp_mem_entry_render_page();
$html = ob_get_clean();
expect( str_contains( $html, 'wp-mem-root' ) && str_contains( $html, 'wp-mem-switch' ), 'Fallback markup' );
function get_bloginfo( $name ) { return 'version' === $name ? $GLOBALS['wp_test_version'] : 'Example'; }
function wp_register_style(): void {}
function wp_enqueue_style( $name, string $url = '', array $deps = array() ): void {
	$GLOBALS['styles'][] = $name;
	$GLOBALS['style_deps'][ $name ] = $deps;
}
function wp_style_is( $name, $state ) {
	$registered = '7.2' === $GLOBALS['wp_test_version'] ? array( 'wp-block-code', 'wp-block-table', 'wp-block-columns', 'wp-block-cover', 'wp-block-image', 'wp-block-social-links' ) : array( 'wp-block-library-theme' );
	return 'registered' === $state && in_array( $name, $registered, true );
}
function wp_add_inline_style(): void {}
function wp_style_add_data(): void {}
function wp_enqueue_script( $name, $url, $deps ): void { $GLOBALS['scripts'][ $name ] = $deps; }
function wp_add_inline_script( $name, $source, $position ): void { $GLOBALS['inline'][ $name ][ $position ] = $source; }
function wp_json_encode( $data, int $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_script_is( $name, $state ) { return 'wp-commands' === $name && '7.2' === $GLOBALS['wp_test_version']; }
wp_mem_entry_enqueue_assets();
expect( empty( $GLOBALS['scripts'] ), 'Workspace code leaked into a native screen' );
$GLOBALS['wp_mem_initial_document'] = 0;
$GLOBALS['user'] = 0;
wp_mem_entry_enqueue_assets();
expect( empty( $GLOBALS['scripts'] ), 'Anonymous visitor got workspace scripts' );
$GLOBALS['user'] = 7;
foreach ( array( '6.9', '7.2' ) as $version ) {
	$GLOBALS['wp_test_version'] = $version;
	wp_mem_entry_enqueue_assets();
	$deps = $GLOBALS['scripts']['wp-mem-workspace'];
	$styles = $GLOBALS['style_deps']['wp-mem-frame'];
	expect( in_array( 'dashicons', $styles, true ), 'The frontend workspace needs the admin icon font' );
	foreach ( array( 'wp-block-code', 'wp-block-table', 'wp-block-columns', 'wp-block-cover', 'wp-block-image', 'wp-block-social-links' ) as $handle ) {
		expect( ( '7.2' === $version ) === in_array( $handle, $styles, true ), 'Use separate block styles only when registered' );
	}
	expect( ( '6.9' === $version ) === in_array( 'wp-block-library-theme', $styles, true ), 'The workspace must load as an ordinary bundled script, including on 6.9. Use the bundled fallback when separate block styles are absent' );
	expect( in_array( 'wp-components', $deps, true ) && in_array( 'wp-element', $deps, true ), 'Missing core UI dependencies' );
	expect( ( '7.2' === $version ) === in_array( 'wp-mem-dataviews', $deps, true ), 'Unexpected DataViews version gate' );
	expect( str_starts_with( $GLOBALS['inline']['wp-mem-workspace']['before'], 'window.wpMemConfig = ' ), 'Missing configuration' );
}

unset( $GLOBALS['wp_mem_initial_document'] );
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
expect( ! redirected( 'load-index.php' ) && 'native' === wp_mem_switch_get_mode(), 'Native preference' );
$GLOBALS['site'] = 4;
expect( 'workspace' === wp_mem_switch_get_mode(), 'Site option isolation' );
$GLOBALS['site'] = 2;
$GLOBALS['user'] = 12;
expect( 'workspace' === wp_mem_switch_get_mode(), 'User option isolation' );
$GLOBALS['user'] = 7;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['target'] = 'workspace';
expect( redirected( $action ) === home_url( '/' ), 'Workspace destination' );
echo "Passed WordPress hook, routing, rendering and switch checks.\n";
