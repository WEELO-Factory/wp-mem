<?php
/**
 * Integration tests for Launch #347 personal account abilities (Notion 001).
 *
 * Executed by tests/abilities/runner.php inside an isolated WordPress install
 * through both WordPress Abilities REST and the official WordPress MCP Adapter.
 * Initial users: admin (1), editor (2), reader/subscriber (3).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$assert_no_secrets = static function ( array $payload, array $forbidden_substrings = array() ): void {
		$json = wp_json_encode( $payload );
		foreach ( array( 'user_pass', 'user_activation_key', 'session_tokens', 'newuseremail=', 'resetpass', '$wp$', '$P$', '$2y$' ) as $secret ) {
			mcp_assert( ! str_contains( $json, $secret ), "Account payload leaked sensitive marker: $secret" );
		}
		foreach ( $forbidden_substrings as $needle ) {
			if ( '' !== $needle ) {
				mcp_assert( ! str_contains( $json, $needle ), "Account payload leaked forbidden value: $needle" );
			}
		}
	};

	// 1. Authorized read for admin (1): self-only profile + default fallback + Profile handoff.
	wp_set_current_user( 1 );
	$admin_before = get_userdata( 1 );
	$admin_acct   = mcp_call( 'get-account' );
	mcp_assert( 'admin' === $admin_acct['username'], 'Admin username mismatch' );
	mcp_assert( 'admin@example.test' === $admin_acct['email'], 'Admin email mismatch' );
	mcp_assert( '' === $admin_acct['pendingEmail'], 'Admin should have no pending email initially' );
	mcp_assert( 'default' === $admin_acct['openingPreference'], 'Admin should start on site default' );
	mcp_assert( 'workspace' === $admin_acct['effectiveMode'], 'Site default should resolve to workspace' );
	mcp_assert( 'workspace' === $admin_acct['siteDefaultMode'], 'Site default mode should be workspace' );
	mcp_assert( true === $admin_acct['usesSiteDefault'], 'Admin should inherit site default' );
	mcp_assert( 'system' === $admin_acct['appearance'], 'Admin appearance should default to system' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 1 ), 'Early template helper should default to system' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 0 ), 'Early template helper must return system for anonymous user ID' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( -1 ), 'Early template helper must return system for negative user ID' );
	mcp_assert( 'self-site' === $admin_acct['scope'], 'Scope should be self-site' );
	mcp_assert( str_contains( $admin_acct['handoff']['profileUrl'], 'profile.php' ), 'Missing core profile handoff URL' );
	mcp_assert( str_ends_with( $admin_acct['handoff']['emailManagementUrl'], '#email' ), 'Missing email management handoff anchor' );
	mcp_assert( str_ends_with( $admin_acct['handoff']['passwordManagementUrl'], '#password' ), 'Missing password management handoff anchor' );
	mcp_assert( true === $admin_acct['handoff']['emailConfirmationRequired'], 'Email confirmation must remain required' );
	$assert_no_secrets(
		$admin_acct,
		array(
			(string) $admin_before->user_pass,
			'editor@example.test',
			'reader@example.test',
		)
	);

	// 2. Pending email confirmation metadata and password reset keys must never leak hashes or tokens.
	$secret_email_hash = 'secret_confirm_hash_347_never_expose';
	$secret_reset_key  = '1700000000:secret_reset_token_347_never_expose';
	update_user_meta(
		1,
		'_new_email',
		array(
			'hash'     => $secret_email_hash,
			'newemail' => 'pending-admin@example.test',
		)
	);
	global $wpdb;
	$wpdb->update(
		$wpdb->users,
		array( 'user_activation_key' => $secret_reset_key ),
		array( 'ID' => 1 )
	);
	clean_user_cache( 1 );

	$with_pending = mcp_call( 'get-account' );
	mcp_assert( 'admin@example.test' === $with_pending['email'], 'Confirmed email must stay unchanged while pending' );
	mcp_assert( 'pending-admin@example.test' === $with_pending['pendingEmail'], 'Pending email address should be visible to the account owner' );
	$assert_no_secrets( $with_pending, array( $secret_email_hash, $secret_reset_key ) );

	delete_user_meta( 1, '_new_email' );
	$wpdb->update( $wpdb->users, array( 'user_activation_key' => '' ), array( 'ID' => 1 ) );
	clean_user_cache( 1 );

	// 3. Authorized update for admin: trim display name (preserving apostrophe) and set native opening preference.
	$admin_dark = mcp_call( 'update-account', array( 'appearance' => 'dark' ) );
	mcp_assert( 'dark' === $admin_dark['appearance'], 'Admin appearance did not save as dark' );
	mcp_assert( 'dark' === mcp_call( 'get-account' )['appearance'], 'get-account did not return the saved dark appearance' );
	mcp_assert( 'dark' === wp_mem_account_get_appearance( 1 ), 'Early template helper did not read saved dark appearance' );
	mcp_assert( 'default' === $admin_dark['openingPreference'], 'Updating appearance must not reset openingPreference' );
	mcp_assert( (string) $admin_before->display_name === $admin_dark['displayName'], 'Updating appearance must not reset displayName' );
	mcp_assert(
		'dark' === get_user_meta( 1, $wpdb->get_blog_prefix() . WP_MEM_APPEARANCE_OPTION, true ),
		'Appearance must be persisted under the current site prefix'
	);

	// Idempotent appearance write succeeds cleanly.
	$admin_dark_again = mcp_call( 'update-account', array( 'appearance' => 'dark' ) );
	mcp_assert( 'dark' === $admin_dark_again['appearance'], 'Idempotent appearance update should succeed' );

	$updated_admin = mcp_call(
		'update-account',
		array(
			'displayName'       => "  María O'Connor  ",
			'openingPreference' => 'native',
		)
	);
	mcp_assert( "María O'Connor" === $updated_admin['displayName'], 'Display name was not trimmed or apostrophe was corrupted' );
	mcp_assert( 'native' === $updated_admin['openingPreference'], 'Admin opening preference did not save as native' );
	mcp_assert( 'native' === $updated_admin['effectiveMode'], 'Effective mode should be native' );
	mcp_assert( false === $updated_admin['usesSiteDefault'], 'Explicit override should not report usesSiteDefault' );
	mcp_assert( 'dark' === $updated_admin['appearance'], 'Updating displayName and openingPreference must not reset appearance' );
	mcp_assert( "María O'Connor" === get_userdata( 1 )->display_name, 'Core WP_User display_name did not persist' );
	mcp_assert( 'native' === wp_mem_switch_get_mode( 1 ), 'wp_mem_admin_mode did not persist as native' );
	mcp_assert(
		admin_url() === apply_filters( 'login_redirect', admin_url(), '', get_userdata( 1 ) ),
		'Standalone login redirect did not honor native preference'
	);

	// Direct REST GET/POST /wp-mem/v1/account supports appearance transitions and preserves other fields.
	$admin_light_req = new WP_REST_Request( 'POST', '/wp-mem/v1/account' );
	$admin_light_req->set_header( 'Content-Type', 'application/json' );
	$admin_light_req->set_body( wp_json_encode( array( 'appearance' => 'light' ) ) );
	$admin_light_res = rest_do_request( $admin_light_req );
	mcp_assert( 200 === $admin_light_res->get_status(), 'Direct REST POST /account appearance=light failed' );
	mcp_assert( 'light' === $admin_light_res->get_data()['appearance'], 'Direct REST POST /account did not save light appearance' );
	mcp_assert( "María O'Connor" === $admin_light_res->get_data()['displayName'], 'Direct REST appearance update modified displayName' );
	mcp_assert( 'native' === $admin_light_res->get_data()['openingPreference'], 'Direct REST appearance update modified openingPreference' );
	mcp_assert( 'light' === wp_mem_account_get_appearance( 1 ), 'Helper did not reflect light appearance' );

	$admin_system = mcp_call( 'update-account', array( 'appearance' => 'system' ) );
	mcp_assert( 'system' === $admin_system['appearance'], 'Admin appearance did not return to system' );
	mcp_assert( 'system' === mcp_call( 'get-account' )['appearance'], 'get-account did not return the restored system appearance' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 1 ), 'Helper did not reflect system appearance' );

	// 4. Subscriber (reader = 3) has least-privilege self-only access and stays isolated from admin (1),
	// editor (2), global user options, other site prefixes, and corrupt stored values.
	update_user_option( 3, WP_MEM_APPEARANCE_OPTION, 'dark', true );
	update_user_meta( 3, 'wp_99_' . WP_MEM_APPEARANCE_OPTION, 'dark' );
	wp_set_current_user( 3 );
	$reader_before = get_userdata( 3 );
	$reader_acct   = mcp_call( 'get-account' );
	mcp_assert( 'reader' === $reader_acct['username'], 'Subscriber read wrong username' );
	mcp_assert( 'reader@example.test' === $reader_acct['email'], 'Subscriber read wrong email' );
	mcp_assert( 'default' === $reader_acct['openingPreference'], 'Subscriber must stay isolated from admin preference' );
	mcp_assert( 'workspace' === $reader_acct['effectiveMode'], 'Subscriber should inherit site default workspace' );
	mcp_assert( 'system' === $reader_acct['appearance'], 'Appearance must not fall back to global user option or other site prefix' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 3 ), 'Early helper must ignore global user option and other site prefix' );

	// Corrupt per-site stored appearance resolves safely to system.
	$reader_site_appearance_key = $wpdb->get_blog_prefix() . WP_MEM_APPEARANCE_OPTION;
	update_user_meta( 3, $reader_site_appearance_key, 'invalid-theme' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 3 ), 'Corrupt per-site appearance must default to system' );
	mcp_assert( 'system' === mcp_call( 'get-account' )['appearance'], 'get-account must default corrupt appearance to system' );
	delete_user_meta( 3, WP_MEM_APPEARANCE_OPTION );
	delete_user_meta( 3, 'wp_99_' . WP_MEM_APPEARANCE_OPTION );
	$assert_no_secrets(
		$reader_acct,
		array(
			(string) $reader_before->user_pass,
			"María O'Connor",
			'admin@example.test',
			'editor@example.test',
		)
	);

	$updated_reader = mcp_call(
		'update-account',
		array(
			'displayName'       => '  Reader One  ',
			'openingPreference' => 'workspace',
			'appearance'        => 'dark',
		)
	);
	mcp_assert( 'Reader One' === $updated_reader['displayName'], 'Subscriber could not update own display name' );
	mcp_assert( 'workspace' === $updated_reader['openingPreference'], 'Subscriber could not set workspace preference' );
	mcp_assert( 'dark' === $updated_reader['appearance'], 'Subscriber could not set dark appearance' );
	mcp_assert( 'dark' === wp_mem_account_get_appearance( 3 ), 'Subscriber appearance did not persist' );
	mcp_assert( false === $updated_reader['usesSiteDefault'], 'Subscriber explicit preference should override site default' );
	mcp_assert(
		home_url( '/' ) === apply_filters( 'login_redirect', admin_url(), '', get_userdata( 3 ) ),
		'Standalone login redirect for reader did not resolve to workspace'
	);

	// Admin and editor remain untouched by subscriber's update.
	mcp_assert( "María O'Connor" === get_userdata( 1 )->display_name, 'Subscriber update affected admin display name' );
	mcp_assert( 'native' === wp_mem_switch_get_mode( 1 ), 'Subscriber update affected admin opening preference' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 1 ), 'Subscriber update affected admin appearance' );
	mcp_assert( 'editor' === get_userdata( 2 )->display_name, 'Subscriber update affected editor display name' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 2 ), 'Subscriber update affected editor appearance' );

	// 5. Resetting to site default follows changes to wp_mem_default_admin_mode cleanly.
	update_option( WP_MEM_DEFAULT_MODE_OPTION, 'native' );
	$still_workspace = mcp_call( 'get-account' );
	mcp_assert( 'workspace' === $still_workspace['effectiveMode'], 'Explicit workspace preference must outlive site default change' );
	mcp_assert( 'native' === $still_workspace['siteDefaultMode'], 'Site default mode should reflect native' );

	$reset_reader = mcp_call( 'update-account', array( 'openingPreference' => 'default' ) );
	mcp_assert( 'default' === $reset_reader['openingPreference'], 'Failed to reset to site default' );
	mcp_assert( true === $reset_reader['usesSiteDefault'], 'Reset account should report usesSiteDefault=true' );
	mcp_assert( 'native' === $reset_reader['effectiveMode'], 'Reset account should inherit native site default' );
	mcp_assert( 'dark' === $reset_reader['appearance'], 'Resetting openingPreference must not reset appearance' );
	mcp_assert( false === get_user_option( WP_MEM_MODE_OPTION, 3 ), 'Reset to default must delete per-site wp_mem_admin_mode override' );

	update_option( WP_MEM_DEFAULT_MODE_OPTION, 'workspace' );
	$back_workspace = mcp_call( 'get-account' );
	mcp_assert( 'workspace' === $back_workspace['effectiveMode'], 'Default preference should follow restored workspace site default' );

	// 6. Denied updates via BOTH Abilities REST and MCP: invalid names, invalid preferences,
	// caller-supplied userId, role escalation, sensitive fields, and atomic rollback.
	$rest_account_selector = new WP_REST_Request( 'GET', '/wp-mem/v1/account' );
	$rest_account_selector->set_query_params( array( 'userId' => 1 ) );
	mcp_assert( 400 === rest_do_request( $rest_account_selector )->get_status(), 'Direct REST GET /account must reject userId selector' );
	mcp_denied( 'get-account', array( 'userId' => 1 ), 400 );

	$reader_pass_hash = (string) get_userdata( 3 )->user_pass;
	foreach (
		array(
			array(),
			array( 'displayName' => '' ),
			array( 'displayName' => '   ' ),
			array( 'displayName' => "Line1\nLine2" ),
			array( 'displayName' => '<b>HTML</b>' ),
			array( 'displayName' => str_repeat( 'x', 251 ) ),
			array( 'openingPreference' => 'dashboard' ),
			array( 'displayName' => 'Atomic Should Not Save', 'openingPreference' => 'invalid' ),
			array( 'appearance' => 'auto' ),
			array( 'appearance' => 'DARK' ),
			array( 'appearance' => '' ),
			array( 'appearance' => 123 ),
			array( 'displayName' => 'Atomic Should Not Save', 'appearance' => 'invalid' ),
			array( 'displayName' => '', 'appearance' => 'light' ),
			array( 'userId' => 1, 'displayName' => 'Cross User Attempt' ),
			array( 'userId' => 1, 'appearance' => 'light' ),
			array( 'role' => 'administrator', 'displayName' => 'Privilege Escalation' ),
			array( 'roles' => array( 'administrator' ) ),
			array( 'email' => 'hijack@example.test' ),
			array( 'password' => 'HijackPass123!' ),
		) as $bad_input
	) {
		mcp_denied( 'update-account', $bad_input, 400 );
	}

	// Direct REST POST /wp-mem/v1/account rejects query-string user overrides and invalid appearance before writes.
	$rest_cross_user_appearance = new WP_REST_Request( 'POST', '/wp-mem/v1/account' );
	$rest_cross_user_appearance->set_query_params( array( 'userId' => 1 ) );
	$rest_cross_user_appearance->set_header( 'Content-Type', 'application/json' );
	$rest_cross_user_appearance->set_body( wp_json_encode( array( 'appearance' => 'light' ) ) );
	mcp_assert( 400 === rest_do_request( $rest_cross_user_appearance )->get_status(), 'Direct REST POST /account must reject query userId override' );

	// Persistence failures on appearance writes are reported as 500 errors without corrupting stored state.
	$fail_appearance_write = static function ( $check, int $object_id, string $meta_key ) use ( $reader_site_appearance_key ) {
		if ( 3 === $object_id && $reader_site_appearance_key === $meta_key ) {
			return false;
		}
		return $check;
	};
	add_filter( 'update_user_metadata', $fail_appearance_write, 10, 3 );
	try {
		$failed_ability = mcp_response( 'update-account', array( 'appearance' => 'light' ) );
		mcp_assert( 500 === $failed_ability->get_status(), 'Persistence failure must return HTTP 500 via Abilities REST' );
		mcp_assert( 'wp_mem_account_appearance_update_failed' === ( $failed_ability->get_data()['code'] ?? '' ), 'Expected appearance persistence error code' );

		$failed_rest_req = new WP_REST_Request( 'POST', '/wp-mem/v1/account' );
		$failed_rest_req->set_header( 'Content-Type', 'application/json' );
		$failed_rest_req->set_body( wp_json_encode( array( 'appearance' => 'light' ) ) );
		$failed_rest_res = rest_do_request( $failed_rest_req );
		mcp_assert( 500 === $failed_rest_res->get_status(), 'Persistence failure must return HTTP 500 via direct REST' );
	} finally {
		remove_filter( 'update_user_metadata', $fail_appearance_write, 10 );
	}

	// Confirm every denied or failed call left reader (3) and admin (1) intact.
	$reader_after = get_userdata( 3 );
	mcp_assert( 'Reader One' === $reader_after->display_name, 'Invalid update modified reader display name' );
	mcp_assert( 'reader@example.test' === $reader_after->user_email, 'Invalid update modified reader email' );
	mcp_assert( $reader_pass_hash === (string) $reader_after->user_pass, 'Invalid update modified reader password' );
	mcp_assert( array( 'subscriber' ) === array_values( (array) $reader_after->roles ), 'Invalid update modified reader roles' );
	mcp_assert( 'dark' === wp_mem_account_get_appearance( 3 ), 'Invalid or failed update modified reader appearance' );
	mcp_assert( "María O'Connor" === get_userdata( 1 )->display_name, 'Cross-user attempt modified admin display name' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( 1 ), 'Cross-user attempt modified admin appearance' );

	// 7. Signed-in account without `read` capability is denied on both Abilities REST and MCP transport.
	wp_set_current_user( 1 );
	add_role( 'wp_mem_no_read_347', 'No Access 347', array() );
	$blocked_id = wp_insert_user(
		array(
			'user_login' => 'blocked_347',
			'user_email' => 'blocked_347@example.test',
			'user_pass'  => 'BlockedPass-347!',
			'role'       => 'wp_mem_no_read_347',
		)
	);
	mcp_assert( ! is_wp_error( $blocked_id ) && $blocked_id > 0, 'Blocked fixture user creation failed' );

	wp_set_current_user( (int) $blocked_id );
	mcp_assert( 403 === mcp_response( 'get-account', array() )->get_status(), 'Non-reading user must be denied get-account via REST' );
	mcp_assert(
		403 === mcp_response( 'update-account', array( 'displayName' => 'Blocked User', 'appearance' => 'dark' ) )->get_status(),
		'Non-reading user must be denied update-account via REST'
	);
	if ( function_exists( 'mcp_adapter_execute' ) ) {
		$init_req = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
		$init_req->set_header( 'Content-Type', 'application/json' );
		$init_req->set_body(
			wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'initialize',
					'params'  => array(
						'protocolVersion' => '2025-11-25',
						'capabilities'    => (object) array(),
						'clientInfo'      => array( 'name' => 'wp-mem-denied-check', 'version' => '1.0' ),
					),
				)
			)
		);
		mcp_assert( 403 === rest_do_request( $init_req )->get_status(), 'Non-reading user must be denied MCP server access' );
	}
	mcp_assert( 'blocked_347' === get_userdata( (int) $blocked_id )->display_name, 'Denied user update mutated account' );
	mcp_assert( 'system' === wp_mem_account_get_appearance( (int) $blocked_id ), 'Denied user update mutated appearance' );

	// 8. A reader whose self edit_user capability is withheld is denied via both REST and MCP.
	wp_set_current_user( 3 );
	$deny_self_edit = static function ( array $caps, string $cap ): array {
		if ( 'edit_user' === $cap ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	};
	add_filter( 'map_meta_cap', $deny_self_edit, 10, 2 );
	try {
		mcp_denied( 'get-account', array(), 403 );
		mcp_denied( 'update-account', array( 'displayName' => 'Denied Self Edit', 'appearance' => 'light' ), 403 );
	} finally {
		remove_filter( 'map_meta_cap', $deny_self_edit, 10 );
	}
	mcp_assert( 'Reader One' === get_userdata( 3 )->display_name, 'Denied self-edit update mutated account' );
	mcp_assert( 'dark' === wp_mem_account_get_appearance( 3 ), 'Denied self-edit update mutated appearance' );

	// 9. Anonymous caller is denied on both read and update.
	wp_set_current_user( 0 );
	mcp_denied( 'get-account', array(), 401 );
	mcp_denied( 'update-account', array( 'displayName' => 'Anonymous' ), 401 );
	mcp_denied( 'update-account', array( 'appearance' => 'dark' ), 401 );
	$anon_rest_req = new WP_REST_Request( 'POST', '/wp-mem/v1/account' );
	$anon_rest_req->set_header( 'Content-Type', 'application/json' );
	$anon_rest_req->set_body( wp_json_encode( array( 'appearance' => 'dark' ) ) );
	mcp_assert( 401 === rest_do_request( $anon_rest_req )->get_status(), 'Anonymous direct REST POST /account must return 401' );

	wp_set_current_user( 1 );
	mcp_feature( 347 );
} )();
