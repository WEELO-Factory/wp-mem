<?php
if ( 'cli' !== PHP_SAPI || getcwd() !== realpath( getenv( 'WP_MEM_E2E_ROOT' ) ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST']       = '127.0.0.1';
$_SERVER['SERVER_PORT']     = 80;
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require getcwd() . '/wordpress/wp-load.php';

function wp_mem_workspace_settings_rest_fail( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

function wp_mem_workspace_settings_rest_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		wp_mem_workspace_settings_rest_fail( $message );
	}
}

function wp_mem_workspace_settings_rest_post( array $body ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', '/wp-mem/v1/admin/settings' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
}

wp_set_current_user( 1 );

$before_invalid = wp_mem_default_admin_mode();
$invalid        = wp_mem_workspace_settings_rest_post( array( 'defaultMode' => 'classic' ) );
$invalid_data   = $invalid->get_data();
wp_mem_workspace_settings_rest_assert( 400 === $invalid->get_status(), 'Invalid defaultMode must return 400.' );
wp_mem_workspace_settings_rest_assert( is_array( $invalid_data ) && 'wp_mem_invalid_default_mode' === ( $invalid_data['code'] ?? '' ), 'Invalid defaultMode must keep the wp_mem_invalid_default_mode error.' );
wp_mem_workspace_settings_rest_assert( $before_invalid === wp_mem_default_admin_mode(), 'Invalid defaultMode must leave the stored site default unchanged.' );

$native = wp_mem_workspace_settings_rest_post( array( 'defaultMode' => 'native' ) );
$native_data = $native->get_data();
wp_mem_workspace_settings_rest_assert( 200 === $native->get_status(), 'Valid native defaultMode must succeed.' );
wp_mem_workspace_settings_rest_assert( is_array( $native_data ) && 'native' === ( $native_data['defaultMode'] ?? '' ), 'Valid native defaultMode must persist.' );
wp_mem_workspace_settings_rest_assert( 'native' === get_option( 'wp_mem_default_admin_mode' ), 'Valid native defaultMode must store native.' );

$workspace = wp_mem_workspace_settings_rest_post( array( 'defaultMode' => 'workspace' ) );
wp_mem_workspace_settings_rest_assert( 200 === $workspace->get_status() && 'workspace' === get_option( 'wp_mem_default_admin_mode' ), 'Valid workspace defaultMode must persist.' );

$emails_on = wp_mem_workspace_settings_rest_post( array( 'workspaceEmailsEnabled' => true ) );
$emails_on_data = $emails_on->get_data();
wp_mem_workspace_settings_rest_assert( 200 === $emails_on->get_status(), 'Truthy workspaceEmailsEnabled must succeed.' );
wp_mem_workspace_settings_rest_assert( '1' === get_option( 'wp_mem_sharing_email_enabled' ), 'Truthy workspaceEmailsEnabled must store 1.' );
wp_mem_workspace_settings_rest_assert( is_array( $emails_on_data ) && true === ( $emails_on_data['workspaceEmailsEnabled'] ?? null ), 'Truthy workspaceEmailsEnabled must read back as true.' );

$emails_off = wp_mem_workspace_settings_rest_post( array( 'workspaceEmailsEnabled' => false ) );
$emails_off_data = $emails_off->get_data();
wp_mem_workspace_settings_rest_assert( 200 === $emails_off->get_status(), 'Falsy workspaceEmailsEnabled must succeed.' );
wp_mem_workspace_settings_rest_assert( '0' === get_option( 'wp_mem_sharing_email_enabled' ), 'Falsy workspaceEmailsEnabled must store 0.' );
wp_mem_workspace_settings_rest_assert( is_array( $emails_off_data ) && false === ( $emails_off_data['workspaceEmailsEnabled'] ?? null ), 'Falsy workspaceEmailsEnabled must read back as false.' );

$replies_off = wp_mem_workspace_settings_rest_post( array( 'workspaceReplyEmailsEnabled' => false ) );
$replies_off_data = $replies_off->get_data();
wp_mem_workspace_settings_rest_assert( 200 === $replies_off->get_status(), 'Falsy workspaceReplyEmailsEnabled must succeed.' );
wp_mem_workspace_settings_rest_assert( '0' === get_option( 'wp_mem_sharing_reply_emails' ), 'Falsy workspaceReplyEmailsEnabled must store 0.' );
wp_mem_workspace_settings_rest_assert( is_array( $replies_off_data ) && false === ( $replies_off_data['workspaceReplyEmailsEnabled'] ?? null ), 'Falsy workspaceReplyEmailsEnabled must read back as false.' );

$replies_on = wp_mem_workspace_settings_rest_post( array( 'workspaceReplyEmailsEnabled' => true ) );
$replies_on_data = $replies_on->get_data();
wp_mem_workspace_settings_rest_assert( 200 === $replies_on->get_status(), 'Truthy workspaceReplyEmailsEnabled must succeed.' );
wp_mem_workspace_settings_rest_assert( '1' === get_option( 'wp_mem_sharing_reply_emails' ), 'Truthy workspaceReplyEmailsEnabled must store 1.' );
wp_mem_workspace_settings_rest_assert( is_array( $replies_on_data ) && true === ( $replies_on_data['workspaceReplyEmailsEnabled'] ?? null ), 'Truthy workspaceReplyEmailsEnabled must read back as true.' );

echo "Passed workspace settings REST defaultMode and email flag checks.\n";
