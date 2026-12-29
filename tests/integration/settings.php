<?php
/** Run with php tests/integration/settings.php /path/to/wordpress. */
require __DIR__ . '/hooks.php';

function update_option( $key, $value ) {
	if ( get_option( $key ) === $value ) {
		return false;
	}
	$GLOBALS['site_options'][ get_current_blog_id() ][ $key ] = $value;
	return true;
}
function delete_user_option( $id, $key, bool $global = false ) {
	expect( ! $global, 'Unexpected network preference reset' );
	unset( $GLOBALS['options'][ get_current_blog_id() ][ $id ][ $key ] );
	return true;
}
function check_admin_referer( $action ): void {
	if ( 'wp_mem_save_settings' !== $action || 'good' !== ( $_POST['_wpnonce'] ?? '' ) ) {
		wp_die( 'Invalid nonce', '', array( 'response' => 403 ) );
	}
}
function save_dashboard( $mode, string $nonce = 'good', string $method = 'POST' ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST = array( '_wpnonce' => $nonce, 'default_mode' => $mode );
	try {
		return redirected( 'admin_post_wp_mem_save_settings' );
	} catch ( RuntimeException $error ) {
		return $error->getCode();
	} finally {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST = array();
	}
}

class WP_User {
	public function __construct( public int $ID ) {}
}
function login_destination( string $requested = '' ) {
	return apply_filters( 'login_redirect', $requested ?: admin_url(), $requested, new WP_User( get_current_user_id() ) );
}
$workspace = home_url( '/' );
$default_target = apply_filters( 'login_redirect', admin_url(), '', new stdClass() );
expect( '' === $default_target, 'The login form must distinguish a standalone login from a wp-admin link' );
expect( $workspace === apply_filters( 'login_redirect', $default_target, $default_target, new WP_User( 7 ) ), 'Standalone login did not use the workspace preference' );
expect( admin_url() === login_destination( admin_url() ), 'Explicit wp-admin root lost' );
expect( admin_url( 'plugins.php' ) === login_destination( admin_url( 'plugins.php' ) ), 'Explicit destination lost' );
expect( ! redirected( 'load-index.php' ), 'A dashboard URL must never redirect into wp-mem.' );
expect( admin_url() === apply_filters( 'login_redirect', admin_url(), '', new WP_User( 0 ) ), 'No workspace without read access' );
$saved = admin_url( 'options-general.php?page=wp-mem-settings&updated=1' );
expect( 403 === save_dashboard( 'native' ), 'A reader cannot change the site default' );
$capabilities = array( 'read', 'manage_options' );
expect( 403 === save_dashboard( 'native', 'bad' ), 'Reject invalid nonces' );
expect( 405 === save_dashboard( 'native', 'good', 'GET' ), 'Ignore GET requests' );
expect( 400 === save_dashboard( array( 'native' ) ), 'Reject unexpected data types' );
expect( 400 === save_dashboard( 'other' ), 'Reject unknown modes' );
expect( empty( $site_options ) && 'workspace' === get_user_option( WP_MEM_MODE_OPTION ), 'Failed requests preserve both settings' );

wp_mem_switch_set_mode( 7, 'workspace' );
wp_mem_switch_set_mode( 12, 'workspace' );
expect( $saved === save_dashboard( 'native' ), 'Save native dashboard' );
expect( $workspace === login_destination(), 'The saving administrator keeps their explicit personal workspace preference' );
$user = 12;
expect( $workspace === login_destination(), 'Another user keeps their existing workspace preference' );
$user = 13;
expect( admin_url() === login_destination(), 'A user without a personal override follows the new site default' );
$site = 4;
expect( $workspace === login_destination(), 'A separate site keeps its default' );
$site = 2;
wp_mem_switch_set_mode( 13, 'native' );
$user = 7;
expect( $saved === save_dashboard( 'native' ), 'Resaving the same site default succeeds' );
expect( 'workspace' === get_user_option( WP_MEM_MODE_OPTION, 7 ), 'Resaving the same site default preserves the owner personal preference' );
delete_user_option( 7, WP_MEM_MODE_OPTION, false );
expect( admin_url() === login_destination(), 'Clearing the personal preference follows the site default' );
expect( $saved === save_dashboard( 'workspace' ), 'Save wp-mem' );
expect( $workspace === login_destination(), 'Owner following site default returns to wp-mem' );
wp_mem_switch_set_mode( 7, 'native' );
expect( $saved === save_dashboard( 'workspace' ), 'Reapplying an unchanged site default keeps explicit owner preference' );
expect( admin_url() === login_destination(), 'Explicit native personal preference stays intact until changed in Profile' );
$user = 13;
expect( admin_url() === login_destination(), 'Another user keeps their native preference' );
echo "Passed default dashboard permissions, routing and account isolation checks.\n";
