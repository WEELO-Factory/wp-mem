<?php
/**
 * Launch feature #347 (Notion 001): Personal account controls from the workspace.
 *
 * Integrates WordPress core Profile and the per-site wp_mem_admin_mode preference.
 * Leaves authentication, sessions, and site-wide settings to sibling modules.
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_MODE_OPTION' ) ) {
	define( 'WP_MEM_MODE_OPTION', 'wp_mem_admin_mode' );
}

if ( ! defined( 'WP_MEM_APPEARANCE_OPTION' ) ) {
	define( 'WP_MEM_APPEARANCE_OPTION', 'wp_mem_appearance' );
}

if ( ! defined( 'WP_MEM_ACCOUNT_DISPLAY_NAME_MAX_LENGTH' ) ) {
	define( 'WP_MEM_ACCOUNT_DISPLAY_NAME_MAX_LENGTH', 250 );
}

/**
 * Return the supported personal opening preference values.
 *
 * @return string[]
 */
function wp_mem_account_supported_preferences(): array {
	return array( 'default', 'workspace', 'native' );
}

/**
 * Return the supported personal workspace appearance values.
 *
 * @return string[]
 */
function wp_mem_account_supported_appearances(): array {
	return array( 'light', 'dark', 'system' );
}

/**
 * Validate and normalize a user display name.
 *
 * Pure function safe to invoke in CLI unit tests without WordPress loaded.
 *
 * @param mixed $raw Caller-supplied display name.
 * @return array{ok: bool, value?: string, code?: string, message?: string, status?: int}
 */
function wp_mem_account_validate_display_name( mixed $raw ): array {
	if ( ! is_string( $raw ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_display_name',
			'message' => 'Display name must be a text string.',
			'status'  => 400,
		);
	}

	if ( 1 !== preg_match( '//u', $raw ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_display_name',
			'message' => 'Display name must be valid UTF-8 text.',
			'status'  => 400,
		);
	}

	if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\r\n]/', $raw ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_display_name',
			'message' => 'Display name cannot contain line breaks or control characters.',
			'status'  => 400,
		);
	}

	$trimmed = preg_replace( '/^\s+|\s+$/u', '', $raw );
	if ( ! is_string( $trimmed ) ) {
		$trimmed = trim( $raw );
	}

	if ( '' === $trimmed ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_empty_display_name',
			'message' => 'Display name cannot be empty.',
			'status'  => 400,
		);
	}

	if ( str_contains( $trimmed, "\t" ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_display_name',
			'message' => 'Display name cannot contain control characters.',
			'status'  => 400,
		);
	}

	if ( str_contains( $trimmed, '<' ) || str_contains( $trimmed, '>' ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_display_name',
			'message' => 'Display name cannot contain HTML markup.',
			'status'  => 400,
		);
	}

	$length = function_exists( 'mb_strlen' ) ? mb_strlen( $trimmed, 'UTF-8' ) : strlen( $trimmed );
	if ( $length > WP_MEM_ACCOUNT_DISPLAY_NAME_MAX_LENGTH ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_display_name_too_long',
			'message' => 'Display name must be 250 characters or fewer.',
			'status'  => 400,
		);
	}

	return array(
		'ok'    => true,
		'value' => $trimmed,
	);
}

/**
 * Validate a personal opening preference value.
 *
 * Pure function safe to invoke in CLI unit tests without WordPress loaded.
 *
 * @param mixed $raw Caller-supplied opening preference.
 * @return array{ok: bool, value?: string, code?: string, message?: string, status?: int}
 */
function wp_mem_account_validate_preference( mixed $raw ): array {
	if ( ! is_string( $raw ) || ! in_array( $raw, wp_mem_account_supported_preferences(), true ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_preference',
			'message' => 'Opening preference must be default, workspace, or native.',
			'status'  => 400,
		);
	}

	return array(
		'ok'    => true,
		'value' => $raw,
	);
}

/**
 * Resolve a stored per-site preference against the current site default mode.
 *
 * Pure function safe to invoke in CLI unit tests without WordPress loaded.
 *
 * @param mixed  $stored       Raw stored wp_mem_admin_mode value for this user/site.
 * @param string $site_default Site default dashboard mode ('workspace' or 'native').
 * @return array{openingPreference: string, effectiveMode: string, siteDefaultMode: string, usesSiteDefault: bool}
 */
function wp_mem_account_resolve_preference( mixed $stored, string $site_default = 'workspace' ): array {
	$default_mode = 'native' === $site_default ? 'native' : 'workspace';

	if ( 'workspace' === $stored || 'native' === $stored ) {
		return array(
			'openingPreference' => $stored,
			'effectiveMode'     => $stored,
			'siteDefaultMode'   => $default_mode,
			'usesSiteDefault'   => false,
		);
	}

	return array(
		'openingPreference' => 'default',
		'effectiveMode'     => $default_mode,
		'siteDefaultMode'   => $default_mode,
		'usesSiteDefault'   => true,
	);
}

/** Treat missing and unrecognized stored values as the device default. */
function wp_mem_account_resolve_appearance( $stored ) {
	return in_array( $stored, wp_mem_account_supported_appearances(), true ) ? $stored : 'system';
}

/**
 * Classify any disallowed input field on a personal account update.
 *
 * Pure function safe to invoke in CLI unit tests without WordPress loaded.
 *
 * @param string $key Parameter name.
 * @return array{code: string, message: string, status: int}|null Null when allowed.
 */
function wp_mem_account_disallowed_field_error( string $key ): ?array {
	if ( 'displayName' === $key || 'openingPreference' === $key || 'appearance' === $key ) {
		return null;
	}

	$user_id_keys = array( 'userId', 'user_id', 'id', 'ID', 'targetUserId', 'target_user_id' );
	if ( in_array( $key, $user_id_keys, true ) ) {
		return array(
			'code'    => 'wp_mem_account_user_override_forbidden',
			'message' => 'Account updates apply only to the signed-in user; caller-supplied user IDs are not allowed.',
			'status'  => 400,
		);
	}

	$role_keys = array( 'role', 'roles', 'capabilities', 'caps', 'wp_capabilities' );
	if ( in_array( $key, $role_keys, true ) ) {
		return array(
			'code'    => 'wp_mem_account_role_change_forbidden',
			'message' => 'Roles and capabilities cannot be changed through personal account settings.',
			'status'  => 400,
		);
	}

	$sensitive_keys = array(
		'email',
		'user_email',
		'new_email',
		'pendingEmail',
		'password',
		'user_pass',
		'new_password',
		'pass1',
		'pass2',
		'user_login',
		'username',
		'user_activation_key',
		'reset_key',
		'resetLink',
		'application_passwords',
		'sessions',
		'session_tokens',
		'defaultMode',
		'default_mode',
		'siteDefaultMode',
	);
	if ( in_array( $key, $sensitive_keys, true ) ) {
		return array(
			'code'    => 'wp_mem_account_sensitive_field_forbidden',
			'message' => 'Email, password, username, and security credentials must be managed through WordPress Profile.',
			'status'  => 400,
		);
	}

	return array(
		'code'    => 'wp_mem_account_unsupported_field',
		'message' => 'Unsupported account field.',
		'status'  => 400,
	);
}

/**
 * Atomically validate and compute the next state of a personal account update.
 *
 * Pure state-transition function exercised directly by unit tests and by the
 * WordPress REST / Abilities handlers. Any invalid field or forbidden override
 * leaves the original account state completely intact.
 *
 * @param array $current Current account snapshot:
 *     { userId: int, canRead: bool, displayName: string, storedPreference: mixed, storedAppearance?: mixed, siteDefault: string }
 * @param array $input   Caller-supplied update fields.
 * @return array{ok: bool, status?: int, code?: string, message?: string, changed?: array{displayName: bool, openingPreference: bool, appearance: bool}, account: array}
 */
function wp_mem_account_apply_update( array $current, array $input ): array {
	$user_id         = isset( $current['userId'] ) ? (int) $current['userId'] : 0;
	$can_read        = ! empty( $current['canRead'] );
	$orig_name       = isset( $current['displayName'] ) && is_string( $current['displayName'] ) ? $current['displayName'] : '';
	$orig_stored     = array_key_exists( 'storedPreference', $current ) ? $current['storedPreference'] : '';
	$orig_appearance = wp_mem_account_resolve_appearance( $current['storedAppearance'] ?? null );
	$site_default    = isset( $current['siteDefault'] ) && 'native' === $current['siteDefault'] ? 'native' : 'workspace';
	$orig_pref       = wp_mem_account_resolve_preference( $orig_stored, $site_default );

	$original = array(
		'userId'            => $user_id,
		'displayName'       => $orig_name,
		'openingPreference' => $orig_pref['openingPreference'],
		'effectiveMode'     => $orig_pref['effectiveMode'],
		'siteDefaultMode'   => $orig_pref['siteDefaultMode'],
		'usesSiteDefault'   => $orig_pref['usesSiteDefault'],
		'appearance'        => $orig_appearance,
	);

	if ( $user_id <= 0 || ! $can_read ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_account_forbidden',
			'message' => 'You must be signed in with read access to update your account.',
			'account' => $original,
		);
	}

	foreach ( array_keys( $input ) as $key ) {
		$field_error = wp_mem_account_disallowed_field_error( (string) $key );
		if ( null !== $field_error ) {
			return array(
				'ok'      => false,
				'status'  => $field_error['status'],
				'code'    => $field_error['code'],
				'message' => $field_error['message'],
				'account' => $original,
			);
		}
	}

	$has_name       = array_key_exists( 'displayName', $input );
	$has_pref       = array_key_exists( 'openingPreference', $input );
	$has_appearance = array_key_exists( 'appearance', $input );
	if ( ! $has_name && ! $has_pref && ! $has_appearance ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_account_empty_update',
			'message' => 'Provide displayName, openingPreference, or appearance to update.',
			'account' => $original,
		);
	}

	$next_name = $orig_name;
	if ( $has_name ) {
		$validated_name = wp_mem_account_validate_display_name( $input['displayName'] );
		if ( empty( $validated_name['ok'] ) ) {
			return array(
				'ok'      => false,
				'status'  => $validated_name['status'],
				'code'    => $validated_name['code'],
				'message' => $validated_name['message'],
				'account' => $original,
			);
		}
		$next_name = $validated_name['value'];
	}

	$next_stored = $orig_stored;
	if ( $has_pref ) {
		$validated_pref = wp_mem_account_validate_preference( $input['openingPreference'] );
		if ( empty( $validated_pref['ok'] ) ) {
			return array(
				'ok'      => false,
				'status'  => $validated_pref['status'],
				'code'    => $validated_pref['code'],
				'message' => $validated_pref['message'],
				'account' => $original,
			);
		}
		$next_stored = 'default' === $validated_pref['value'] ? '' : $validated_pref['value'];
	}

	if ( $has_appearance && ! in_array( $input['appearance'], wp_mem_account_supported_appearances(), true ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_account_invalid_appearance',
			'message' => 'Appearance must be light, dark, or system.',
			'status'  => 400,
			'account' => $original,
		);
	}
	$next_appearance = $input['appearance'] ?? $orig_appearance;

	$resolved_next = wp_mem_account_resolve_preference( $next_stored, $site_default );

	return array(
		'ok'      => true,
		'changed' => array(
			'displayName'       => $has_name && $next_name !== $orig_name,
			'openingPreference' => $has_pref && $resolved_next['openingPreference'] !== $orig_pref['openingPreference'],
			'appearance'        => $has_appearance && $next_appearance !== $orig_appearance,
		),
		'account' => array(
			'userId'            => $user_id,
			'displayName'       => $next_name,
			'openingPreference' => $resolved_next['openingPreference'],
			'effectiveMode'     => $resolved_next['effectiveMode'],
			'siteDefaultMode'   => $resolved_next['siteDefaultMode'],
			'usesSiteDefault'   => $resolved_next['usesSiteDefault'],
			'appearance'        => $next_appearance,
		),
	);
}

/**
 * Wrapper for CLI unit tests that pass a single JSON payload.
 *
 * @param array $args { current: array, input: array }
 */
function wp_mem_account_evaluate_update( array $args ): array {
	$current = isset( $args['current'] ) && is_array( $args['current'] ) ? $args['current'] : array();
	$input   = isset( $args['input'] ) && is_array( $args['input'] ) ? $args['input'] : array();
	return wp_mem_account_apply_update( $current, $input );
}

/**
 * Wrapper for CLI unit tests resolving preference fallback.
 *
 * @param array $args { stored?: mixed, siteDefault?: string }
 */
function wp_mem_account_evaluate_preference( array $args ): array {
	$stored       = array_key_exists( 'stored', $args ) ? $args['stored'] : null;
	$site_default = isset( $args['siteDefault'] ) && is_string( $args['siteDefault'] ) ? $args['siteDefault'] : 'workspace';
	return wp_mem_account_resolve_preference( $stored, $site_default );
}

/** Read only the site-prefixed option. get_user_option() would fall back to a network value. */
function wp_mem_account_get_appearance( $user_id ) {
	global $wpdb;
	$stored = $user_id > 0 ? get_user_meta( $user_id, $wpdb->get_blog_prefix() . WP_MEM_APPEARANCE_OPTION, true ) : '';
	return wp_mem_account_resolve_appearance( $stored );
}

/**
 * Read the raw per-site opening preference and resolve it against the site default.
 *
 * @param int $user_id WordPress user ID.
 * @return array{openingPreference: string, effectiveMode: string, siteDefaultMode: string, usesSiteDefault: bool}
 */
function wp_mem_account_get_preference_state( int $user_id ): array {
	$user_id      = (int) $user_id;
	$stored       = $user_id > 0 && function_exists( 'get_user_option' )
		? get_user_option( WP_MEM_MODE_OPTION, $user_id )
		: false;
	$site_default = function_exists( 'wp_mem_default_admin_mode' )
		? wp_mem_default_admin_mode()
		: 'workspace';

	return wp_mem_account_resolve_preference( $stored, $site_default );
}

/**
 * Persist a validated opening preference for the given user on the current site only.
 *
 * @param int    $user_id    WordPress user ID.
 * @param string $preference Validated 'default', 'workspace', or 'native'.
 */
function wp_mem_account_persist_preference( int $user_id, string $preference ): bool {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) {
		return false;
	}

	if ( 'default' === $preference ) {
		if ( ! function_exists( 'delete_user_option' ) ) {
			return false;
		}
		delete_user_option( $user_id, WP_MEM_MODE_OPTION, false );
		return true;
	}

	if ( function_exists( 'wp_mem_switch_set_mode' ) ) {
		return wp_mem_switch_set_mode( $user_id, $preference );
	}

	if ( function_exists( 'update_user_option' ) ) {
		return (bool) update_user_option( $user_id, WP_MEM_MODE_OPTION, $preference, false );
	}

	return false;
}

/**
 * Read the pending email address for a user without exposing the confirmation hash or URL.
 *
 * @param int $user_id WordPress user ID.
 * @return string Pending email address, or empty string when none is pending.
 */
function wp_mem_account_pending_email( int $user_id ): string {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 || ! function_exists( 'get_user_meta' ) ) {
		return '';
	}

	$pending = get_user_meta( $user_id, '_new_email', true );
	if ( is_array( $pending ) && ! empty( $pending['newemail'] ) && is_string( $pending['newemail'] ) ) {
		return sanitize_email( $pending['newemail'] );
	}

	return '';
}

/**
 * Build the safe, self-only account payload for a WordPress user.
 *
 * Never includes passwords, hashes, reset links, email confirmation tokens,
 * session tokens, or other users' private fields.
 *
 * @param WP_User $user Authenticated user object.
 * @return array<string, mixed>
 */
function wp_mem_account_format_payload( WP_User $user ): array {
	$pref_state  = wp_mem_account_get_preference_state( (int) $user->ID );
	$profile_url = function_exists( 'get_edit_profile_url' )
		? (string) get_edit_profile_url( (int) $user->ID )
		: ( function_exists( 'admin_url' ) ? (string) admin_url( 'profile.php' ) : 'profile.php' );
	if ( function_exists( 'esc_url_raw' ) ) {
		$profile_url = esc_url_raw( $profile_url );
	}

	$display_name = '' !== (string) $user->display_name
		? (string) $user->display_name
		: (string) $user->user_login;

	return array(
		'displayName'       => $display_name,
		'username'          => (string) $user->user_login,
		'email'             => (string) $user->user_email,
		'pendingEmail'      => wp_mem_account_pending_email( (int) $user->ID ),
		'openingPreference' => $pref_state['openingPreference'],
		'effectiveMode'     => $pref_state['effectiveMode'],
		'siteDefaultMode'   => $pref_state['siteDefaultMode'],
		'usesSiteDefault'   => $pref_state['usesSiteDefault'],
		'appearance'        => wp_mem_account_get_appearance( (int) $user->ID ),
		'scope'             => 'self-site',
		'handoff'           => array(
			'profileUrl'                => $profile_url,
			'emailManagementUrl'        => $profile_url . '#email',
			'passwordManagementUrl'     => $profile_url . '#password',
			'emailConfirmationRequired' => true,
			'notes'                     => __( 'Use WordPress Profile in a browser to change your email address (requires email confirmation) or update your password. Credentials, confirmation tokens, and reset links are never returned through wp-mem APIs or abilities.', 'wp-mem' ),
		),
	);
}

/**
 * Check whether the current signed-in user may access their personal account controls.
 *
 * @return true|WP_Error
 */
function wp_mem_account_check_current_user(): bool|WP_Error {
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
		return new WP_Error(
			'rest_not_logged_in',
			__( 'You must be signed in to manage your account.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}

	$user_id = (int) get_current_user_id();
	if ( $user_id <= 0 || ! current_user_can( 'read' ) || ! current_user_can( 'edit_user', $user_id ) ) {
		return new WP_Error(
			'wp_mem_account_forbidden',
			__( 'You do not have permission to manage personal account settings on this site.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Read the signed-in user's personal account payload.
 *
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_account_get_for_current_user(): array|WP_Error {
	$access = wp_mem_account_check_current_user();
	if ( is_wp_error( $access ) ) {
		return $access;
	}

	$user = get_userdata( get_current_user_id() );
	if ( ! ( $user instanceof WP_User ) ) {
		return new WP_Error(
			'wp_mem_account_not_found',
			__( 'Signed-in account could not be loaded.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	return wp_mem_account_format_payload( $user );
}

/**
 * Update the signed-in user's personal account settings using WordPress core APIs.
 *
 * Shared by both the workspace REST endpoint and the WordPress.com MCP ability.
 *
 * @param array $input Caller-supplied fields (only displayName, openingPreference, and/or appearance).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_account_update_for_current_user( array $input ): array|WP_Error {
	$access = wp_mem_account_check_current_user();
	if ( is_wp_error( $access ) ) {
		return $access;
	}

	$user_id = (int) get_current_user_id();
	$user    = get_userdata( $user_id );
	if ( ! ( $user instanceof WP_User ) ) {
		return new WP_Error(
			'wp_mem_account_not_found',
			__( 'Signed-in account could not be loaded.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	$stored       = get_user_option( WP_MEM_MODE_OPTION, $user_id );
	$site_default = function_exists( 'wp_mem_default_admin_mode' ) ? wp_mem_default_admin_mode() : 'workspace';

	$evaluation = wp_mem_account_apply_update(
		array(
			'userId'           => $user_id,
			'canRead'          => true,
			'displayName'      => (string) $user->display_name,
			'storedPreference' => $stored,
			'storedAppearance' => wp_mem_account_get_appearance( $user_id ),
			'siteDefault'      => $site_default,
		),
		$input
	);

	if ( empty( $evaluation['ok'] ) ) {
		return new WP_Error(
			(string) ( $evaluation['code'] ?? 'wp_mem_account_invalid' ),
			(string) ( $evaluation['message'] ?? __( 'Account settings could not be updated.', 'wp-mem' ) ),
			array( 'status' => (int) ( $evaluation['status'] ?? 400 ) )
		);
	}

	$next_account = $evaluation['account'];

	if ( ! empty( $evaluation['changed']['displayName'] ) ) {
		$updated = wp_update_user(
			wp_slash(
				array(
					'ID'           => $user_id,
					'display_name' => $next_account['displayName'],
				)
			)
		);
		if ( is_wp_error( $updated ) ) {
			return new WP_Error(
				'wp_mem_account_update_failed',
				__( 'Could not save display name.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
	}

	if ( array_key_exists( 'openingPreference', $input ) ) {
		wp_mem_account_persist_preference( $user_id, $next_account['openingPreference'] );
	}

	if ( $evaluation['changed']['appearance'] ) {
		$appearance = $next_account['appearance'];
		// WordPress also returns false when another request already saved this choice.
		if ( ! update_user_option( $user_id, WP_MEM_APPEARANCE_OPTION, $appearance, false ) && wp_mem_account_get_appearance( $user_id ) !== $appearance ) {
			return new WP_Error(
				'wp_mem_account_appearance_update_failed',
				__( 'Could not save appearance preference.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
	}

	$refreshed = get_userdata( $user_id );
	if ( ! ( $refreshed instanceof WP_User ) ) {
		return new WP_Error(
			'wp_mem_account_not_found',
			__( 'Updated account could not be loaded.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	return wp_mem_account_format_payload( $refreshed );
}

/**
 * Register the self-only /wp-mem/v1/account REST route.
 */
function wp_mem_account_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/account',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_account_rest_get',
				'permission_callback' => 'wp_mem_account_check_current_user',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_account_rest_update',
				'permission_callback' => 'wp_mem_account_check_current_user',
			),
		)
	);
}

/**
 * Reject extraneous query parameters (such as account/site selectors) on self-only account routes.
 *
 * @param WP_REST_Request $request REST request.
 * @return true|WP_Error
 */
function wp_mem_account_reject_unexpected_query_params( WP_REST_Request $request ): bool|WP_Error {
	$query = $request->get_query_params();
	if ( ! is_array( $query ) || empty( $query ) ) {
		return true;
	}

	$allowed_transport = array( 'rest_route', '_locale', '_wpnonce', '_envelope', '_method', '_jsonp' );
	$unexpected        = array();
	foreach ( array_keys( $query ) as $key ) {
		if ( ! in_array( (string) $key, $allowed_transport, true ) ) {
			$unexpected[] = (string) $key;
		}
	}

	if ( empty( $unexpected ) ) {
		return true;
	}

	return new WP_Error(
		'wp_mem_account_unsupported_field',
		__( 'Account requests are self-only and cannot include account selectors or unsupported parameters.', 'wp-mem' ),
		array( 'status' => 400 )
	);
}

/**
 * REST GET /wp-mem/v1/account handler.
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_account_rest_get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$query_check = wp_mem_account_reject_unexpected_query_params( $request );
	if ( is_wp_error( $query_check ) ) {
		return $query_check;
	}

	$result = wp_mem_account_get_for_current_user();
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response( $result );
}

/**
 * REST POST /wp-mem/v1/account handler.
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_account_rest_update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$json = $request->get_json_params();
	$body = is_array( $json ) ? $json : $request->get_body_params();
	if ( ! is_array( $body ) ) {
		$body = array();
	}

	// Reject disallowed parameters supplied through the query string too.
	$query = $request->get_query_params();
	if ( is_array( $query ) ) {
		foreach ( $query as $key => $value ) {
			if ( in_array( $key, array( 'rest_route', '_locale', '_wpnonce' ), true ) ) {
				continue;
			}
			$body[ $key ] = $value;
		}
	}

	$result = wp_mem_account_update_for_current_user( $body );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response( $result );
}

/**
 * Render the signed-in identity and the fallback Profile link for the account menu.
 *
 * Progressive enhancement: links directly to WordPress Profile without JavaScript,
 * and opens the in-workspace Account dialog when assets/features/347.js is loaded.
 */
function wp_mem_account_render_workspace_control(): void {
	if ( ! class_exists( 'WP_User' ) || ! class_exists( 'WP_Error' ) || ! function_exists( 'get_userdata' ) ) {
		return;
	}

	$account = wp_mem_account_get_for_current_user();
	if ( is_wp_error( $account ) ) {
		return;
	}

	echo '<p><strong>' . esc_html( $account['displayName'] ) . '</strong> • @' . esc_html( $account['username'] ) . '</p>';
	echo '<p><a data-wm-account-link="account" href="' . esc_url( $account['handoff']['profileUrl'] ) . '">'
		. esc_html__( 'Account', 'wp-mem' )
		. '</a></p>';
}

/**
 * Enqueue per-issue Account UI assets strictly on authenticated workspace requests.
 */
function wp_mem_account_enqueue_workspace_assets(): void {
	if ( ! function_exists( 'wp_mem_is_workspace_request' ) || ! wp_mem_is_workspace_request() ) {
		return;
	}

	$account = wp_mem_account_get_for_current_user();
	if ( is_wp_error( $account ) ) {
		return;
	}

	$dir = function_exists( 'wp_mem_entry_plugin_dir' ) ? wp_mem_entry_plugin_dir() : rtrim( dirname( __DIR__, 2 ), '/\\' ) . '/';
	$url = function_exists( 'wp_mem_entry_plugin_url' ) ? wp_mem_entry_plugin_url() : '';

	$css_file = $dir . 'assets/features/347.css';
	if ( is_file( $css_file ) ) {
		wp_enqueue_style(
			'wp-mem-feature-347',
			$url . 'assets/features/347.css',
			array( 'wp-components' ),
			(string) filemtime( $css_file )
		);
	}

	$js_file = $dir . 'assets/features/347.js';
	if ( is_file( $js_file ) ) {
		wp_enqueue_script(
			'wp-mem-feature-347',
			$url . 'assets/features/347.js',
			array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
			(string) filemtime( $js_file ),
			true
		);

		$payload = wp_json_encode(
			array(
				'initial' => $account,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		wp_add_inline_script(
			'wp-mem-feature-347',
			'window.wpMemAccountConfig = ' . ( $payload ? $payload : '{}' ) . ';',
			'before'
		);
	}
}

/**
 * Include the per-issue stylesheet in the standalone workspace template.
 *
 * @param string[] $handles Style handles.
 * @return string[]
 */
function wp_mem_account_workspace_styles( array $handles ): array {
	$handles[] = 'wp-mem-feature-347';
	return $handles;
}

/**
 * Include the per-issue script in the standalone workspace template.
 *
 * @param string[] $handles Script handles.
 * @return string[]
 */
function wp_mem_account_workspace_scripts( array $handles ): array {
	$handles[] = 'wp-mem-feature-347';
	return $handles;
}

/**
 * Integrate the personal opening preference into WordPress core's Profile screen (self-only).
 *
 * Hooked exclusively to `show_user_profile` so only the signed-in user's own Profile screen
 * renders this preference.
 *
 * @param WP_User $user Profile user object.
 */
function wp_mem_account_render_profile_section( mixed $user ): void {
	if ( ! ( $user instanceof WP_User ) || get_current_user_id() !== (int) $user->ID || ! current_user_can( 'read' ) ) {
		return;
	}

	$pref_state         = wp_mem_account_get_preference_state( (int) $user->ID );
	$site_default_label = 'native' === $pref_state['siteDefaultMode']
		? __( 'WordPress admin', 'wp-mem' )
		: __( 'wp-mem workspace', 'wp-mem' );
	$workspace_url      = function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' );
	?>
	<h2 id="wp-mem-account-profile"><?php esc_html_e( 'wp-mem Workspace', 'wp-mem' ); ?></h2>
	<?php wp_nonce_field( 'wp_mem_account_profile_save', 'wp_mem_account_profile_nonce' ); ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'After sign-in', 'wp-mem' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><span><?php esc_html_e( 'After sign-in', 'wp-mem' ); ?></span></legend>
					<label>
						<input type="radio" name="wp_mem_opening_preference" value="default" <?php checked( $pref_state['openingPreference'], 'default' ); ?> />
						<?php
						printf(
							/* translators: %s: site default destination label */
							esc_html__( 'Site default (%s)', 'wp-mem' ),
							esc_html( $site_default_label )
						);
						?>
					</label><br />
					<label>
						<input type="radio" name="wp_mem_opening_preference" value="workspace" <?php checked( $pref_state['openingPreference'], 'workspace' ); ?> />
						<?php esc_html_e( 'wp-mem workspace', 'wp-mem' ); ?>
					</label><br />
					<label>
						<input type="radio" name="wp_mem_opening_preference" value="native" <?php checked( $pref_state['openingPreference'], 'native' ); ?> />
						<?php esc_html_e( 'WordPress admin', 'wp-mem' ); ?>
					</label>
				</fieldset>
				<p class="description">
					<?php esc_html_e( 'Choose where your standalone sign-in opens on this site. Direct visits to the site homepage open wp-mem, and direct wp-admin links open WordPress.', 'wp-mem' ); ?>
					<a href="<?php echo esc_url( $workspace_url ); ?>"><?php esc_html_e( 'Open wp-mem workspace', 'wp-mem' ); ?></a>
				</p>
			</td>
		</tr>
	</table>
	<?php
}

/**
 * Save the personal opening preference from WordPress core's Profile screen (self-only).
 *
 * Hooked exclusively to `personal_options_update`.
 *
 * @param int $user_id Profile user ID being updated.
 */
function wp_mem_account_save_profile_section( int $user_id ): void {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 || get_current_user_id() !== $user_id || ! current_user_can( 'read' ) ) {
		return;
	}

	if ( ! isset( $_POST['wp_mem_opening_preference'], $_POST['wp_mem_account_profile_nonce'] ) ) {
		return;
	}

	$nonce = sanitize_text_field( wp_unslash( (string) $_POST['wp_mem_account_profile_nonce'] ) );
	if ( ! wp_verify_nonce( $nonce, 'wp_mem_account_profile_save' ) ) {
		return;
	}

	$raw       = sanitize_text_field( wp_unslash( $_POST['wp_mem_opening_preference'] ) );
	$validated = wp_mem_account_validate_preference( $raw );
	if ( empty( $validated['ok'] ) ) {
		return;
	}

	wp_mem_account_persist_preference( $user_id, $validated['value'] );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_account_register_routes' );
	add_action( 'wp_mem_entry_switch_controls', 'wp_mem_account_render_workspace_control', 5 );
	add_action( 'wp_enqueue_scripts', 'wp_mem_account_enqueue_workspace_assets', 20 );
	add_action( 'show_user_profile', 'wp_mem_account_render_profile_section', 20 );
	add_action( 'personal_options_update', 'wp_mem_account_save_profile_section', 20 );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_mem_workspace_styles', 'wp_mem_account_workspace_styles' );
	add_filter( 'wp_mem_workspace_scripts', 'wp_mem_account_workspace_scripts' );
}
