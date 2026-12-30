<?php
if ( 'cli' !== PHP_SAPI || getcwd() !== realpath( getenv( 'WP_MEM_E2E_ROOT' ) ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST']      = '127.0.0.1';
$_SERVER['SERVER_PORT']    = 80;
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
define( 'WP_ADMIN', true );
require getcwd() . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

function wp_mem_settings_api_fail( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

function wp_mem_settings_api_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		wp_mem_settings_api_fail( $message );
	}
}

wp_set_current_user( 1 );
set_current_screen( 'settings_page_wp-mem-settings' );
do_action( 'admin_init' );

$registered = get_registered_settings();
foreach ( array( 'wp_mem_default_admin_mode', 'wp_mem_sharing_email_enabled', 'wp_mem_sharing_reply_emails' ) as $option ) {
	wp_mem_settings_api_assert( isset( $registered[ $option ] ), $option . ' must be registered with register_setting().' );
	wp_mem_settings_api_assert( 'wp_mem' === ( $registered[ $option ]['group'] ?? '' ), $option . ' must use the wp_mem option group.' );
	wp_mem_settings_api_assert( is_callable( $registered[ $option ]['sanitize_callback'] ?? null ), $option . ' must declare a sanitize_callback.' );
}

wp_mem_settings_api_assert( 'workspace' === get_option( 'wp_mem_default_admin_mode', 'workspace' ) || in_array( get_option( 'wp_mem_default_admin_mode' ), array( 'workspace', 'native', false ), true ), 'Unexpected stored default mode before sanitization checks.' );

update_option( 'wp_mem_default_admin_mode', 'native' );
wp_mem_settings_api_assert( 'native' === get_option( 'wp_mem_default_admin_mode' ), 'register_setting sanitization must persist native.' );
update_option( 'wp_mem_default_admin_mode', 'workspace' );
wp_mem_settings_api_assert( 'workspace' === get_option( 'wp_mem_default_admin_mode' ), 'register_setting sanitization must persist workspace.' );
update_option( 'wp_mem_default_admin_mode', 'classic' );
wp_mem_settings_api_assert( 'workspace' === get_option( 'wp_mem_default_admin_mode' ), 'Invalid default modes must keep the sanitized stored value.' );
update_option( 'wp_mem_default_admin_mode', array( 'native' ) );
wp_mem_settings_api_assert( 'workspace' === get_option( 'wp_mem_default_admin_mode' ), 'Non-string default modes must keep the sanitized stored value.' );

update_option( 'wp_mem_sharing_email_enabled', true );
wp_mem_settings_api_assert( '1' === get_option( 'wp_mem_sharing_email_enabled' ), 'Boolean true email flags must store 1.' );
update_option( 'wp_mem_sharing_email_enabled', false );
wp_mem_settings_api_assert( '0' === get_option( 'wp_mem_sharing_email_enabled' ), 'Boolean false email flags must store 0.' );
update_option( 'wp_mem_sharing_email_enabled', '1' );
wp_mem_settings_api_assert( '1' === get_option( 'wp_mem_sharing_email_enabled' ), 'String 1 email flags must store 1.' );
update_option( 'wp_mem_sharing_email_enabled', 'maybe' );
wp_mem_settings_api_assert( '1' === get_option( 'wp_mem_sharing_email_enabled' ), 'Invalid email flags must keep the stored value.' );

update_option( 'wp_mem_sharing_reply_emails', '0' );
wp_mem_settings_api_assert( '0' === get_option( 'wp_mem_sharing_reply_emails' ), 'Reply email flags must store 0.' );
update_option( 'wp_mem_sharing_reply_emails', '1' );
wp_mem_settings_api_assert( '1' === get_option( 'wp_mem_sharing_reply_emails' ), 'Reply email flags must store 1.' );

ob_start();
wp_mem_settings_render();
$html = (string) ob_get_clean();
wp_mem_settings_api_assert( str_contains( $html, 'options.php' ), 'Settings form must submit to options.php.' );
wp_mem_settings_api_assert( ! str_contains( $html, 'admin-post.php' ), 'Settings form must not submit to admin-post.php.' );
wp_mem_settings_api_assert( str_contains( $html, 'option_page' ) && str_contains( $html, 'wp_mem' ), 'settings_fields() must emit the wp_mem option group.' );
wp_mem_settings_api_assert( str_contains( $html, 'id="wp-mem-default-mode"' ), 'The default-mode control id must stay wp-mem-default-mode.' );
wp_mem_settings_api_assert( str_contains( $html, 'id="wp-mem-dashboard-setting"' ), 'The dashboard setting container id must stay wp-mem-dashboard-setting.' );
wp_mem_settings_api_assert( str_contains( $html, 'id="wp-mem-workspace-email-enabled"' ), 'The workspace email control id must stay wp-mem-workspace-email-enabled.' );
wp_mem_settings_api_assert( str_contains( $html, 'id="wp-mem-workspace-reply-emails"' ), 'The reply email control id must stay wp-mem-workspace-reply-emails.' );
wp_mem_settings_api_assert( str_contains( $html, 'aria-describedby="wp-mem-default-help"' ), 'The default-mode switch must keep aria-describedby.' );
wp_mem_settings_api_assert( str_contains( $html, 'Open wp-mem after login' ), 'The default-mode label must stay unchanged.' );
wp_mem_settings_api_assert( str_contains( $html, 'Send workspace discussion and invitation emails' ), 'The workspace email label must stay unchanged.' );
wp_mem_settings_api_assert( str_contains( $html, 'Send email alerts for discussion replies' ), 'The reply email label must stay unchanged.' );

$reader = get_user_by( 'login', 'reader' );
wp_mem_settings_api_assert( $reader instanceof WP_User, 'The reader fixture is missing.' );
wp_set_current_user( (int) $reader->ID );
$denied = false;
add_filter(
	'wp_die_handler',
	static function () use ( &$denied ) {
		return static function () use ( &$denied ): void {
			$denied = true;
			throw new RuntimeException( 'denied' );
		};
	}
);
try {
	wp_mem_settings_render();
} catch ( RuntimeException $error ) {
	$denied = true;
}
wp_mem_settings_api_assert( $denied, 'Readers must not render Settings → wp-mem.' );

wp_set_current_user( 1 );
$expiration = time() + HOUR_IN_SECONDS;
$auth       = wp_generate_auth_cookie( 1, $expiration, 'auth' );
$logged_in  = wp_generate_auth_cookie( 1, $expiration, 'logged_in' );
$save       = <<<'PHP'
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_URI'] = '/wp-admin/options.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
define( 'WP_ADMIN', true );
require getcwd() . '/wordpress/wp-load.php';
$_COOKIE[ AUTH_COOKIE ] = getenv( 'WP_MEM_SETTINGS_AUTH' );
$_COOKIE[ LOGGED_IN_COOKIE ] = getenv( 'WP_MEM_SETTINGS_LOGGED_IN' );
require_once ABSPATH . 'wp-admin/includes/admin.php';
$user_id = wp_validate_auth_cookie( $_COOKIE[ LOGGED_IN_COOKIE ], 'logged_in' );
wp_set_current_user( $user_id ? (int) $user_id : 1 );
do_action( 'admin_init' );
$_POST = array(
	'option_page' => 'wp_mem',
	'action' => 'update',
	'_wpnonce' => wp_create_nonce( 'wp_mem-options' ),
	'_wp_http_referer' => '/wp-admin/options-general.php?page=wp-mem-settings',
	'wp_mem_default_admin_mode' => 'native',
	'wp_mem_sharing_email_enabled' => '0',
	'wp_mem_sharing_reply_emails' => '1',
);
$_REQUEST = $_POST;
add_filter( 'wp_redirect', static function ( $location ) {
	fwrite( STDOUT, 'redirect:' . $location . "\n" );
	return $location;
} );
require ABSPATH . 'wp-admin/options.php';
PHP;
$command = 'php -r ' . escapeshellarg( $save );
$output  = array();
$status  = 0;
putenv( 'WP_MEM_SETTINGS_AUTH=' . $auth );
putenv( 'WP_MEM_SETTINGS_LOGGED_IN=' . $logged_in );
exec( $command . ' 2>&1', $output, $status );
wp_cache_delete( 'alloptions', 'options' );
wp_cache_delete( 'wp_mem_default_admin_mode', 'options' );
wp_cache_delete( 'wp_mem_sharing_email_enabled', 'options' );
wp_cache_delete( 'wp_mem_sharing_reply_emails', 'options' );
wp_mem_settings_api_assert( str_contains( implode( "\n", $output ), 'settings-updated=true' ), 'options.php must redirect back with settings-updated. Output: ' . implode( ' | ', $output ) );
wp_mem_settings_api_assert( 'native' === get_option( 'wp_mem_default_admin_mode' ), 'Saving through options.php must persist the default mode. Output: ' . implode( ' | ', $output ) );
wp_mem_settings_api_assert( '0' === get_option( 'wp_mem_sharing_email_enabled' ), 'Saving through options.php must persist workspace email flags.' );
wp_mem_settings_api_assert( '1' === get_option( 'wp_mem_sharing_reply_emails' ), 'Saving through options.php must persist reply email flags.' );

echo "Passed Settings API registration, sanitization, render, and options.php save checks.\n";
