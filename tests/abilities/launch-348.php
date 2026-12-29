<?php
/** #348 — Reliable workspace sign-in and account recovery through WordPress Abilities REST and MCP. */
defined( 'ABSPATH' ) || exit;

$mail_file = getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl';
$read_mail = static function () use ( $mail_file ): array {
	if ( ! is_file( $mail_file ) ) {
		return array();
	}
	$lines = file( $mail_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
	return array_map( static fn( $line ) => json_decode( $line, true, 512, JSON_THROW_ON_ERROR ), $lines );
};

// Verify metadata and schemas for both #348 abilities.
foreach ( array( 'get-sign-in-options', 'request-password-reset' ) as $slug ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	mcp_assert( null !== $ability, "Missing wp-mem/$slug ability." );
	mcp_assert( in_array( 348, $ability->get_meta_item( 'wp_mem_features' ), true ), "$slug must map to #348." );
}

$default = mcp_call( 'get-sign-in-options' );
mcp_assert( in_array( 'username', $default['methods'], true ) && in_array( 'email', $default['methods'], true ), 'Authorized read as administrator: workspace, native, and local redirect destinations. Core username and email sign-in methods must be reported.');
mcp_assert( true === $default['recoveryEnabled'], 'Password recovery must be enabled by default.' );
mcp_assert( 'workspace' === $default['defaultSurface'] && 'workspace' === $default['destination']['surface'], 'Default surface should be workspace.' );
mcp_assert( $default['workspaceUrl'] === $default['destination']['url'], 'Workspace destination URL mismatch.' );
mcp_assert( str_contains( $default['loginUrl'], 'wp-login.php' ) && str_contains( $default['loginUrl'], 'redirect_to=' ), 'Login URL must target wp-login.php with redirect_to.' );
mcp_assert( str_contains( $default['recoveryUrl'], 'action=lostpassword' ), 'Recovery URL must target wp-login.php lostpassword.' );
mcp_assert( true === $default['invitationContextSupported'], 'Browser invitation context support must be reported.' );

$native = mcp_call( 'get-sign-in-options', array( 'destination' => 'native' ) );
mcp_assert( 'native' === $native['destination']['surface'] && str_contains( $native['destination']['url'], '/wp-admin/' ), 'Native destination must target wp-admin.' );

$local_admin = mcp_call( 'get-sign-in-options', array( 'redirect' => admin_url( 'plugins.php' ) ) );
mcp_assert( 'native' === $local_admin['destination']['surface'] && admin_url( 'plugins.php' ) === $local_admin['destination']['url'], 'Local wp-admin redirect must be preserved.' );

$local_home = mcp_call( 'get-sign-in-options', array( 'redirect' => home_url( '/' ) ) );
mcp_assert( home_url( '/' ) === $local_home['destination']['url'], 'Same-origin workspace redirect must be preserved.' );
mcp_assert( str_starts_with( $local_home['destination']['url'], wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) . '://' ), 'Resolved destination must keep the site origin scheme.' );

$login_filter = static fn( $url ) => str_replace( 'wp-login.php', 'custom-login.php', $url );
$lost_filter  = static fn( $url ) => str_replace( 'wp-login.php', 'custom-recover.php', $url );
add_filter( 'login_url', $login_filter );
add_filter( 'lostpassword_url', $lost_filter );
try {
	$filtered = mcp_call( 'get-sign-in-options', array( 'destination' => 'workspace' ) );
	mcp_assert( str_contains( $filtered['loginUrl'], 'custom-login.php' ), 'Verify WordPress URL filters are honored by generated action URLs. login_url filter was not honored.');
	mcp_assert( str_contains( $filtered['recoveryUrl'], 'custom-recover.php' ), 'lostpassword_url filter was not honored.' );
} finally {
	remove_filter( 'login_url', $login_filter );
	remove_filter( 'lostpassword_url', $lost_filter );
}

foreach ( array(
	array( 'redirect' => 'https://evil.example/phish' ),
	array( 'redirect' => '//evil.example/phish' ),
	array( 'redirect' => '//workspace.example/' ),
	array( 'redirect' => 'javascript:alert(1)' ),
	array( 'redirect' => 'http://user:pass@127.0.0.1/' ),
	array( 'redirect' => home_url( '/?wp_mem_page=5&wp_mem_invite=secretinvite12345' ) ),
	array( 'redirect' => home_url( '/?wp_mem_page=5&wp_mem_share=secretshare12345' ) ),
	array( 'redirect' => home_url( '/?key=rawresetkey123' ) ),
	array( 'redirect' => home_url( '/?pwd=rawpassword123' ) ),
	array( 'redirect' => site_url( 'wp-login.php' ) ),
	array( 'destination' => 'workspace', 'redirect' => admin_url( 'index.php' ) ),
	array( 'destination' => 'external' ),
) as $bad_input ) {
	mcp_denied( 'get-sign-in-options', $bad_input, 400 );
}

wp_set_current_user( 3 );
$reader_options = mcp_call( 'get-sign-in-options' );
mcp_assert( 'workspace' === $reader_options['destination']['surface'], 'Denied invalid, off-site, credential-bearing, and private invitation redirects. Connected subscriber (reader) can read options and trigger recovery for self only. Subscriber should receive workspace sign-in destination.');

$mail_before = count( $read_mail() );
$reset_self  = mcp_call( 'request-password-reset' );
mcp_assert( true === $reset_self['sent'] && 3 === $reset_self['userId'], 'Subscriber should be able to request their own recovery email.' );
mcp_assert( str_contains( $reset_self['recoveryUrl'], 'action=lostpassword' ) && str_contains( $reset_self['loginUrl'], 'wp-login.php' ), 'Recovery response must include safe URLs.' );

$mails = $read_mail();
mcp_assert( count( $mails ) === $mail_before + 1, 'Core retrieve_password must dispatch one recovery email.' );
$reset_mail = end( $mails );
mcp_assert( 'reader@example.test' === $reset_mail['to'], 'Recovery email went to the wrong address.' );
mcp_assert( 1 === preg_match( '/[?&]key=([^&\s]+)/', $reset_mail['message'], $key_match ), 'Recovery email did not include a reset key.' );
$reset_key = $key_match[1];

$serialized_self = wp_json_encode( $reset_self );
mcp_assert( ! str_contains( $serialized_self, $reset_key ), 'Ensure reset key, password, activation key, and email contents never appear in agent responses. Reset key leaked into agent response.');
mcp_assert( ! str_contains( $serialized_self, 'reader@example.test' ), 'User email leaked into recovery response.' );
$checked_user = check_password_reset_key( $reset_key, 'reader' );
mcp_assert( $checked_user instanceof WP_User && 3 === (int) $checked_user->ID, 'Dispatched reset key must validate through core check_password_reset_key().' );

// Subscriber cannot trigger password reset for another account (admin user 1).
mcp_denied( 'request-password-reset', array( 'userId' => 1 ), 403 );
mcp_assert( count( $read_mail() ) === $mail_before + 1, 'Denied reset request must not send email.' );

mcp_call( 'update-account', array( 'openingPreference' => 'native' ) );
$native_pref_options = mcp_call( 'get-sign-in-options' );
mcp_assert( 'native' === $native_pref_options['defaultSurface'] && 'native' === $native_pref_options['destination']['surface'], 'Verify all three #347 personal opening choices (native, workspace, default) flow through #348 options and post-reset loginUrl. Native personal preference must resolve to wp-admin in get-sign-in-options.');
$native_reset = mcp_call( 'request-password-reset' );
mcp_assert( str_contains( rawurldecode( $native_reset['loginUrl'] ), '/wp-admin/' ), 'request-password-reset loginUrl must respect native personal preference.' );
mcp_assert( ! str_contains( wp_json_encode( $native_reset ), 'reader@example.test' ), 'Native reset response must not expose email.' );

$GLOBALS['wp_mem_login_reset_user_id'] = 3;
$post_reset_login_url                  = wp_login_url();
unset( $GLOBALS['wp_mem_login_reset_user_id'] );
mcp_assert( ! str_contains( $post_reset_login_url, 'redirect_to=' ), 'Post-reset confirmation login URL with no explicit return link must leave redirect_to unset so ordinary sign-in resolves the saved preference. Post-reset Log in link without explicit return target must not force redirect_to to workspace.');

mcp_call( 'update-account', array( 'openingPreference' => 'workspace' ) );
$ws_pref_options = mcp_call( 'get-sign-in-options' );
mcp_assert( 'workspace' === $ws_pref_options['defaultSurface'] && 'workspace' === $ws_pref_options['destination']['surface'], 'Workspace personal preference must resolve to workspace.' );

mcp_call( 'update-account', array( 'openingPreference' => 'default' ) );
$default_pref_options = mcp_call( 'get-sign-in-options' );
mcp_assert( 'workspace' === $default_pref_options['defaultSurface'], 'Site default preference must follow site default mode.' );

// Password reset denied when allow_password_reset is disabled for the account.
$disallow = static fn() => false;
add_filter( 'allow_password_reset', $disallow );
try {
	$disabled = mcp_call( 'get-sign-in-options' );
	mcp_assert( false === $disabled['recoveryEnabled'] && '' === $disabled['recoveryUrl'], 'Disabled recovery must be reflected in get-sign-in-options.' );
	mcp_denied( 'request-password-reset', array(), 403 );
} finally {
	remove_filter( 'allow_password_reset', $disallow );
}

wp_set_current_user( 1 );
$mail_before_admin = count( $read_mail() );
$reset_editor      = mcp_call( 'request-password-reset', array( 'userId' => 2 ) );
mcp_assert( true === $reset_editor['sent'] && 2 === $reset_editor['userId'], 'Administrator with edit_users can send recovery email for another existing user, but not a missing one. Admin should be able to dispatch recovery email for editor.');
$mails_after = $read_mail();
mcp_assert( count( $mails_after ) === $mail_before_admin + 1 && 'editor@example.test' === end( $mails_after )['to'], 'Admin recovery email must reach editor.' );
mcp_assert( 1 === preg_match( '/[?&]key=([^&\s]+)/', end( $mails_after )['message'], $editor_key ), 'Editor recovery email missing key.' );
mcp_assert( ! str_contains( wp_json_encode( $reset_editor ), $editor_key[1] ), 'Editor reset key leaked into admin agent response.' );
mcp_denied( 'request-password-reset', array( 'userId' => 999999 ), 403 );

$no_read_id = wp_insert_user(
	array(
		'user_login' => 'noread348',
		'user_email' => 'noread348@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => '',
	)
);
wp_set_current_user( $no_read_id );
mcp_assert( 403 === mcp_response( 'get-sign-in-options', array() )->get_status(), 'User without read capability and anonymous callers are denied on both abilities. User without read must be denied get-sign-in-options over Abilities REST.');
mcp_assert( 403 === mcp_response( 'request-password-reset', array() )->get_status(), 'User without read must be denied request-password-reset over Abilities REST.' );
if ( function_exists( 'mcp_adapter_execute' ) ) {
	$mcp_init = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
	$mcp_init->set_header( 'Content-Type', 'application/json' );
	$mcp_init->set_body(
		wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 999,
				'method'  => 'initialize',
				'params'  => array(
					'protocolVersion' => '2025-11-25',
					'capabilities'    => (object) array(),
					'clientInfo'      => array( 'name' => 'wp-mem-integration', 'version' => '1.0' ),
				),
			)
		)
	);
	mcp_assert( 403 === rest_do_request( $mcp_init )->get_status(), 'User without read must be denied MCP Adapter session initialization.' );
}

wp_set_current_user( 0 );
mcp_denied( 'get-sign-in-options', array(), 401 );
mcp_denied( 'request-password-reset', array(), 401 );

wp_set_current_user( 1 );
mcp_feature( 348 );
