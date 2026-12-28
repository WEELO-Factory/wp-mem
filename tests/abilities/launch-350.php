<?php
/**
 * Integration tests for wp-mem session management abilities (#350 / Notion 269).
 *
 * Runs inside an isolated WordPress 7.2 + SQLite fixture via tests/abilities/run.mjs
 * against both WordPress Abilities REST and the WordPress MCP Adapter.
 * Initial users: admin (1), editor (2), reader/subscriber (3).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

mcp_feature( 350 );

$create_session = static function ( int $user_id, string $ua, string $ip, int $ttl = 7200 ): string {
	$prev_ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
	$prev_ip = $_SERVER['REMOTE_ADDR'] ?? null;
	$_SERVER['HTTP_USER_AGENT'] = $ua;
	$_SERVER['REMOTE_ADDR']     = $ip;
	try {
		$manager = WP_Session_Tokens::get_instance( $user_id );
		$token   = $manager->create( time() + $ttl );
	} finally {
		if ( null === $prev_ua ) {
			unset( $_SERVER['HTTP_USER_AGENT'] );
		} else {
			$_SERVER['HTTP_USER_AGENT'] = $prev_ua;
		}
		if ( null === $prev_ip ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $prev_ip;
		}
	}
	return $token;
};

// ---------------------------------------------------------------------------
// 1. Discovery check across REST and MCP adapter
// ---------------------------------------------------------------------------
$expected_abilities = array( 'list-sessions', 'revoke-session', 'revoke-other-sessions' );
foreach ( $expected_abilities as $slug ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	mcp_assert( null !== $ability, "#350 ability wp-mem/$slug must be registered" );
	mcp_assert( in_array( 350, $ability->get_meta_item( 'wp_mem_features' ), true ), "#350 ability wp-mem/$slug must map to feature 350" );
}
if ( function_exists( 'mcp_adapter_tool' ) ) {
	$discovered = array_column( mcp_adapter_tool( 'discover-abilities' )['abilities'], 'name' );
	foreach ( $expected_abilities as $slug ) {
		mcp_assert( in_array( 'wp-mem/' . $slug, $discovered, true ), "#350 MCP discovery must include wp-mem/$slug" );
	}
}

// ---------------------------------------------------------------------------
// 2. Denied access: unauthenticated caller & user without `read` capability
// ---------------------------------------------------------------------------
wp_set_current_user( 0 );
mcp_denied( 'list-sessions', array(), 401 );
mcp_denied( 'revoke-session', array( 'sessionId' => 'sess_0123456789abcdef01234567' ), 401 );
mcp_denied( 'revoke-other-sessions', array(), 401 );

$no_read_user_id = wp_insert_user(
	array(
		'user_login' => 'noread350',
		'user_email' => 'noread350@example.test',
		'user_pass'  => wp_generate_password( 20, true, true ),
		'role'       => '',
	)
);
mcp_assert( ! is_wp_error( $no_read_user_id ) && $no_read_user_id > 0, '#350 failed to create no-read fixture user' );
wp_set_current_user( $no_read_user_id );
mcp_assert( 403 === mcp_response( 'list-sessions', array() )->get_status(), '#350 no-read user must be denied list-sessions over REST' );
mcp_assert( 403 === mcp_response( 'revoke-session', array( 'sessionId' => 'sess_0123456789abcdef01234567' ) )->get_status(), '#350 no-read user must be denied revoke-session over REST' );
mcp_assert( 403 === mcp_response( 'revoke-other-sessions', array() )->get_status(), '#350 no-read user must be denied revoke-other-sessions over REST' );
if ( function_exists( 'mcp_adapter_tool' ) ) {
	$denied_mcp = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
	$denied_mcp->set_header( 'Content-Type', 'application/json' );
	$denied_mcp->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => array( 'protocolVersion' => '2025-11-25' ) ) ) );
	mcp_assert( 403 === rest_do_request( $denied_mcp )->get_status(), '#350 no-read user must also be denied at the MCP server' );
}

// ---------------------------------------------------------------------------
// 3. Own-device scoping, expired filtering, redaction & non-browser handling
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
WP_Session_Tokens::get_instance( 1 )->destroy_all();
WP_Session_Tokens::get_instance( 3 )->destroy_all();

$admin_mac_token     = $create_session( 1, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36', '203.0.113.10' );
$admin_iphone_token  = $create_session( 1, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', '203.0.113.11' );
$admin_linux_token   = $create_session( 1, 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.12' );
$admin_expired_token = $create_session( 1, 'Mozilla/5.0 (Windows NT 10.0) Edg/126.0.0.0', '203.0.113.99', -120 );

// Inject extra secret-like keys into user 1's session_tokens meta to prove redaction.
$admin_meta = get_user_meta( 1, 'session_tokens', true );
$admin_mac_verifier    = hash( 'sha256', $admin_mac_token );
$admin_iphone_verifier = hash( 'sha256', $admin_iphone_token );
$admin_linux_verifier  = hash( 'sha256', $admin_linux_token );
$admin_meta[ $admin_mac_verifier ]['raw_token'] = $admin_mac_token;
$admin_meta[ $admin_mac_verifier ]['secret']    = 'top-secret-meta-350';
update_user_meta( 1, 'session_tokens', $admin_meta );

$reader_token_a = $create_session( 3, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0.0.0 Edg/126.0.0.0', '198.51.100.20' );
$reader_token_b = $create_session( 3, 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) Version/17.5 Safari/604.1', '198.51.100.21' );

// Non-browser caller (no LOGGED_IN_COOKIE set): lists only active sessions for admin (3, excluding expired & reader).
$admin_list = mcp_call( 'list-sessions' );
mcp_assert( 'non-browser' === $admin_list['callerContext'], '#350 non-browser caller must be reported explicitly' );
mcp_assert( false === $admin_list['hasCurrentSession'], '#350 non-browser caller must not report a current session' );
mcp_assert( null === $admin_list['currentSessionId'], '#350 non-browser currentSessionId must be null' );
mcp_assert( false === $admin_list['canRevokeOthers'], '#350 non-browser caller cannot auto-revoke others without keepSessionId' );
mcp_assert( 3 === $admin_list['totalCount'] && 3 === count( $admin_list['sessions'] ), '#350 admin should see exactly 3 active sessions' );

$serialized_list = wp_json_encode( $admin_list );
foreach ( array( $admin_mac_token, $admin_iphone_token, $admin_linux_token, $admin_expired_token, $admin_mac_verifier, $admin_iphone_verifier, $admin_linux_verifier, 'top-secret-meta-350', 'Edge on Windows' ) as $forbidden ) {
	mcp_assert( ! str_contains( $serialized_list, $forbidden ), "#350 list-sessions leaked forbidden value: $forbidden" );
}

$by_label = array();
foreach ( $admin_list['sessions'] as $item ) {
	mcp_assert( wp_mem_sessions_is_valid_handle( $item['id'] ), '#350 session ID must use non-secret handle format' );
	$by_label[ $item['deviceLabel'] ] = $item['id'];
}
mcp_assert( isset( $by_label['Chrome on macOS'], $by_label['Safari on iPhone'], $by_label['Firefox on Linux'] ), '#350 expected all three active admin device labels' );

// Validation denials: invalid handles and extra/override properties (such as userId).
mcp_denied( 'list-sessions', array( 'userId' => 3 ), 400 );
mcp_denied( 'revoke-session', array( 'sessionId' => 'not-a-valid-handle' ), 400 );
mcp_denied( 'revoke-session', array( 'sessionId' => $admin_iphone_verifier ), 400 );
mcp_denied( 'revoke-session', array( 'sessionId' => $by_label['Safari on iPhone'], 'userId' => 3 ), 400 );

// Non-browser bulk revoke without keepSessionId is explicitly denied (409) and preserves all sessions.
mcp_denied( 'revoke-other-sessions', array(), 409 );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 rejected bulk revoke must preserve admin Mac session' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_iphone_token ), '#350 rejected bulk revoke must preserve admin iPhone session' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_linux_token ), '#350 rejected bulk revoke must preserve admin Linux session' );

// Foreign handle (reader's valid-format handle) passed by admin is a safe no-op and never touches reader or admin.
wp_set_current_user( 3 );
$reader_list = mcp_call( 'list-sessions' );
mcp_assert( 2 === $reader_list['totalCount'], '#350 reader should see only their own 2 active sessions' );
$reader_edge_id = $reader_list['sessions'][0]['id'];

wp_set_current_user( 1 );
$foreign_res = mcp_call( 'revoke-session', array( 'sessionId' => $reader_edge_id ) );
mcp_assert( 'noop' === $foreign_res['status'] && false === $foreign_res['revoked'] && 0 === $foreign_res['revokedCount'], '#350 foreign handle must no-op safely' );
mcp_assert( WP_Session_Tokens::get_instance( 3 )->verify( $reader_token_a ), '#350 reader session A must remain active after admin foreign handle call' );
mcp_assert( WP_Session_Tokens::get_instance( 3 )->verify( $reader_token_b ), '#350 reader session B must remain active after admin foreign handle call' );
mcp_assert( 3 === $foreign_res['totalCount'], '#350 admin sessions must remain unchanged after foreign handle call' );

// Revoke one individual session (iPhone) and confirm immediate invalidation while others persist.
$revoke_one = mcp_call( 'revoke-session', array( 'sessionId' => $by_label['Safari on iPhone'] ) );
mcp_assert( 'revoked' === $revoke_one['status'] && true === $revoke_one['revoked'] && 1 === $revoke_one['revokedCount'], '#350 revoking iPhone session should succeed' );
mcp_assert( 2 === $revoke_one['totalCount'], '#350 two admin sessions should remain after single revocation' );
mcp_assert( ! WP_Session_Tokens::get_instance( 1 )->verify( $admin_iphone_token ), '#350 revoked iPhone token must fail WordPress verification immediately' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 unrelated Mac token must stay valid' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_linux_token ), '#350 unrelated Linux token must stay valid' );

// Retrying the same stale handle is idempotent and changes nothing.
$retry_stale = mcp_call( 'revoke-session', array( 'sessionId' => $by_label['Safari on iPhone'] ) );
mcp_assert( 'noop' === $retry_stale['status'] && false === $retry_stale['revoked'] && 2 === $retry_stale['totalCount'], '#350 retrying a stale handle must be a safe no-op' );

// Non-browser revoke-other-sessions with stale/foreign keepSessionId is denied (409) and preserves active sessions.
mcp_denied( 'revoke-other-sessions', array( 'keepSessionId' => $by_label['Safari on iPhone'] ), 409 );
mcp_denied( 'revoke-other-sessions', array( 'keepSessionId' => $reader_edge_id ), 409 );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ) && WP_Session_Tokens::get_instance( 1 )->verify( $admin_linux_token ), '#350 failed keepSessionId must preserve all remaining admin sessions' );

// Non-browser revoke-other-sessions with valid keepSessionId keeps ONLY Mac and revokes Linux.
$keep_mac = mcp_call( 'revoke-other-sessions', array( 'keepSessionId' => $by_label['Chrome on macOS'] ) );
mcp_assert( 'revoked' === $keep_mac['status'] && 1 === $keep_mac['revokedCount'] && 1 === $keep_mac['totalCount'], '#350 revoke-other-sessions with keepSessionId should end other admin session' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 kept Mac session must remain valid' );
mcp_assert( ! WP_Session_Tokens::get_instance( 1 )->verify( $admin_linux_token ), '#350 non-kept Linux session must be revoked' );
mcp_assert( WP_Session_Tokens::get_instance( 3 )->verify( $reader_token_a ) && WP_Session_Tokens::get_instance( 3 )->verify( $reader_token_b ), '#350 reader sessions must remain untouched' );

// ---------------------------------------------------------------------------
// 4. Validated browser-cookie context: current-session detection & bulk logout
// ---------------------------------------------------------------------------
$admin_tablet_token = $create_session( 1, 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) Version/17.5 Safari/604.1', '203.0.113.15' );
mcp_assert( defined( 'LOGGED_IN_COOKIE' ), '#350 LOGGED_IN_COOKIE must be defined in WordPress' );
$logged_in_cookie   = LOGGED_IN_COOKIE;
$prev_cookie        = $_COOKIE[ $logged_in_cookie ] ?? null;
$_COOKIE[ $logged_in_cookie ] = wp_generate_auth_cookie( 1, time() + 7200, 'logged_in', $admin_mac_token );

try {
	$browser_list = mcp_call( 'list-sessions' );
	mcp_assert( 'browser' === $browser_list['callerContext'], '#350 validated cookie must identify browser callerContext' );
	mcp_assert( true === $browser_list['hasCurrentSession'], '#350 browser caller must have current session' );
	mcp_assert( $by_label['Chrome on macOS'] === $browser_list['currentSessionId'], '#350 Mac session must be identified as current' );
	mcp_assert( true === $browser_list['canRevokeOthers'], '#350 browser caller with 2 sessions can revoke others' );

	$browser_bulk = mcp_call( 'revoke-other-sessions' );
	mcp_assert( 'revoked' === $browser_bulk['status'] && 1 === $browser_bulk['revokedCount'] && 1 === $browser_bulk['totalCount'], '#350 browser revoke-other-sessions should end iPad and keep Mac' );
	mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 current browser token must survive revoke-other-sessions' );
	mcp_assert( ! WP_Session_Tokens::get_instance( 1 )->verify( $admin_tablet_token ), '#350 other browser token must be invalidated' );
} finally {
	if ( null === $prev_cookie ) {
		unset( $_COOKIE[ $logged_in_cookie ] );
	} else {
		$_COOKIE[ $logged_in_cookie ] = $prev_cookie;
	}
}

// ---------------------------------------------------------------------------
// 5. Subscriber (reader) can manage only their own sessions
// ---------------------------------------------------------------------------
wp_set_current_user( 3 );
$reader_before = mcp_call( 'list-sessions' );
mcp_assert( 2 === $reader_before['totalCount'], '#350 reader still has both sessions before self-management' );
$reader_by_label = array();
foreach ( $reader_before['sessions'] as $item ) {
	$reader_by_label[ $item['deviceLabel'] ] = $item['id'];
}
mcp_assert( isset( $reader_by_label['Edge on Windows'], $reader_by_label['Safari on iPad'] ), '#350 reader sees own device labels' );

// Reader passing admin's handle cannot affect admin.
$reader_foreign = mcp_call( 'revoke-session', array( 'sessionId' => $by_label['Chrome on macOS'] ) );
mcp_assert( 'noop' === $reader_foreign['status'] && 0 === $reader_foreign['revokedCount'], '#350 reader cannot revoke admin handle' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 admin session remains valid after reader foreign handle attempt' );

// Reader revokes own iPad session.
$reader_revoke = mcp_call( 'revoke-session', array( 'sessionId' => $reader_by_label['Safari on iPad'] ) );
mcp_assert( 'revoked' === $reader_revoke['status'] && 1 === $reader_revoke['totalCount'], '#350 reader can revoke own session' );
mcp_assert( ! WP_Session_Tokens::get_instance( 3 )->verify( $reader_token_b ), '#350 revoked reader session fails verification' );
mcp_assert( WP_Session_Tokens::get_instance( 3 )->verify( $reader_token_a ), '#350 remaining reader session stays valid' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 admin session stays untouched' );

wp_set_current_user( 1 );

// A rejected write must not produce a successful logout response.
$target = $create_session( 1, 'Firefox/130.0', '203.0.113.23' );
$handle = wp_mem_sessions_handle( 1, hash( 'sha256', $target ) );
$block  = static fn( $check, $user_id, $key ) => 1 === $user_id && 'session_tokens' === $key ? false : $check;
add_filter( 'update_user_metadata', $block, 10, 3 );
try {
	$failed = mcp_response( 'revoke-session', array( 'sessionId' => $handle ) );
	mcp_assert( 500 === $failed->get_status(), '#350 failed session write must not report success' );
	mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $target ), '#350 failed write should leave the target active' );
	if ( function_exists( 'mcp_adapter_execute' ) ) {
		$failed_bulk = mcp_adapter_execute( 'revoke-other-sessions', array( 'keepSessionId' => $by_label['Chrome on macOS'] ) );
		mcp_assert( empty( $failed_bulk['success'] ), '#350 adapter must surface a failed bulk session write' );
	}
} finally {
	remove_filter( 'update_user_metadata', $block );
}

// Interleave a second logout immediately before the conditional write.
$concurrent = $create_session( 1, 'Opera/80.0', '203.0.113.24' );
$interleave = static function ( $check, $user_id, $key ) use ( &$interleave, $concurrent ) {
	if ( 1 === $user_id && 'session_tokens' === $key ) {
		remove_filter( 'update_user_metadata', $interleave );
		WP_Session_Tokens::get_instance( 1 )->destroy( $concurrent );
	}
	return $check;
};
add_filter( 'update_user_metadata', $interleave, 10, 3 );
try {
	$conflict = mcp_response( 'revoke-session', array( 'sessionId' => $handle ) );
	mcp_assert( ! WP_Session_Tokens::get_instance( 1 )->verify( $concurrent ), '#350 never restore a concurrently revoked device' );
	mcp_assert( 409 === $conflict->get_status(), '#350 reject a stale snapshot' );
} finally {
	remove_filter( 'update_user_metadata', $interleave );
}
$retry = mcp_call( 'revoke-session', array( 'sessionId' => $handle ) );
mcp_assert( $retry['revoked'] && ! WP_Session_Tokens::get_instance( 1 )->verify( $target ), '#350 fresh retry ends the requested device' );
mcp_assert( WP_Session_Tokens::get_instance( 1 )->verify( $admin_mac_token ), '#350 unrelated session still active' );

// A simultaneous logout everywhere deletes the whole meta row. Core's update
// fallback must not add the session we were originally asked to keep.
$create_session( 1, 'Firefox/130.0', '203.0.113.25' );
$logout = static function ( $check, $user_id, $key ) {
	if ( 1 === $user_id && 'session_tokens' === $key ) {
		WP_Session_Tokens::get_instance( 1 )->destroy_all();
	}
	return $check;
};
add_filter( 'update_user_metadata', $logout, 10, 3 );
try {
	$bulk = mcp_response( 'revoke-other-sessions', array( 'keepSessionId' => $by_label['Chrome on macOS'] ) );
	mcp_assert( 409 === $bulk->get_status(), '#350 concurrent logout everywhere must win' );
	mcp_assert( ! metadata_exists( 'user', 1, 'session_tokens' ), '#350 a removed session row must stay removed' );
} finally {
	remove_filter( 'update_user_metadata', $logout );
}
