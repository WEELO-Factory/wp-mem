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
function delete_user_option( $id, $key, $global = false ) {
	expect( ! $global, 'Unexpected network preference reset' );
	unset( $GLOBALS['options'][ get_current_blog_id() ][ $id ][ $key ] );
	return true;
}
function check_admin_referer( $action ) {
	if ( 'wp_mem_save_settings' !== $action || 'good' !== ( $_POST['_wpnonce'] ?? '' ) ) {
		wp_die( 'Invalid nonce', '', array( 'response' => 403 ) );
	}
}
function save_dashboard( $mode, $nonce = 'good', $method = 'POST' ) {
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

$dashboard = 'load-index.php';
$workspace = admin_url( 'admin.php?page=wp-mem' );
$saved = admin_url( 'options-general.php?page=wp-mem-settings&updated=1' );
expect( 403 === save_dashboard( 'native' ), 'A reader cannot change the site default' );
$capabilities = array( 'read', 'manage_options' );
expect( 403 === save_dashboard( 'native', 'bad' ), 'Reject invalid nonces' );
expect( 405 === save_dashboard( 'native', 'good', 'GET' ), 'Ignore GET requests' );
expect( 400 === save_dashboard( array( 'native' ) ), 'Reject unexpected data types' );
expect( 400 === save_dashboard( 'other' ), 'Reject unknown modes' );
expect( empty( $site_options ) && 'workspace' === get_user_option( WP_MEM_MODE_OPTION ), 'Failed requests preserve both settings' );

wp_mem_switch_set_mode( 12, 'workspace' );
expect( $saved === save_dashboard( 'native' ), 'Save native dashboard' );
expect( ! redirected( $dashboard ), 'The saving administrator follows the new default' );
$user = 12;
expect( $workspace === redirected( $dashboard ), 'An existing workspace preference wins' );
$user = 13;
expect( ! redirected( $dashboard ), 'A new user follows the site default' );
$site = 4;
expect( $workspace === redirected( $dashboard ), 'A separate site keeps its default' );
$site = 2;
wp_mem_switch_set_mode( 13, 'native' );
$user = 7;
expect( $saved === save_dashboard( 'workspace' ), 'Save wp-mem' );
expect( $workspace === redirected( $dashboard ), 'Admin returns to wp-mem' );
wp_mem_switch_set_mode( 7, 'native' );
expect( $saved === save_dashboard( 'workspace' ), 'Reapply an unchanged default after switching to Settings' );
expect( $workspace === redirected( $dashboard ), 'A previous switch cannot strand the administrator in wp-admin' );
$user = 13;
expect( ! redirected( $dashboard ), 'Another user keeps their native preference' );
echo "Passed default dashboard permissions, routing and account isolation checks.\n";
