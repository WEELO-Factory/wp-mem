<?php
/**
 * WordPress Abilities API registrations for personal account controls (#347 / Notion 001, #452).
 *
 * Self-only read/update for the signed-in user's display name, per-site opening
 * preference, and per-site workspace appearance preference, plus safe WordPress
 * Profile handoff links for email confirmation and password management. Never
 * exposes credentials, password hashes, reset links, confirmation tokens, or
 * other users' private fields.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$handoff_schema = wp_mem_mcp_object(
		array(
			'profileUrl'                => wp_mem_mcp_string( 'WordPress Profile URL for the signed-in user.' ),
			'emailManagementUrl'        => wp_mem_mcp_string( 'WordPress Profile URL anchored to email management (uses core email confirmation).' ),
			'passwordManagementUrl'     => wp_mem_mcp_string( 'WordPress Profile URL anchored to password management.' ),
			'emailConfirmationRequired' => array(
				'type'        => 'boolean',
				'description' => 'Always true; email changes require WordPress confirmation.',
			),
			'notes'                     => wp_mem_mcp_string( 'Guidance explaining that sensitive changes happen in WordPress Profile and secrets are never returned.' ),
		),
		array( 'profileUrl', 'emailManagementUrl', 'passwordManagementUrl', 'emailConfirmationRequired', 'notes' )
	);

	$appearance     = wp_mem_mcp_string( 'Personal workspace appearance on this site. System follows the device.', array( 'light', 'dark', 'system' ) );
	$account_output = array(
		'displayName'       => wp_mem_mcp_string( 'Current display name of the signed-in user.' ),
		'username'          => wp_mem_mcp_string( 'Read-only WordPress username (user_login) of the signed-in user.' ),
		'email'             => wp_mem_mcp_string( 'Current confirmed email address of the signed-in user.' ),
		'pendingEmail'      => wp_mem_mcp_string( 'Pending unconfirmed email address if an email change is in progress, otherwise empty. Never includes confirmation hashes or links.' ),
		'openingPreference' => wp_mem_mcp_string( 'Personal sign-in destination preference for this site.', array( 'default', 'workspace', 'native' ) ),
		'effectiveMode'     => wp_mem_mcp_string( 'Resolved destination for standalone sign-ins after applying site default fallback.', array( 'workspace', 'native' ) ),
		'siteDefaultMode'   => wp_mem_mcp_string( 'Current site default dashboard mode.', array( 'workspace', 'native' ) ),
		'usesSiteDefault'   => array(
			'type'        => 'boolean',
			'description' => 'Whether the signed-in user currently inherits the site default opening preference.',
		),
		'appearance'        => $appearance,
		'scope'             => wp_mem_mcp_string( 'Preference isolation scope.', array( 'self-site' ) ),
		'handoff'           => $handoff_schema,
	);

	$can_manage_self = static function (): bool {
		return function_exists( 'wp_mem_account_check_current_user' )
			&& true === wp_mem_account_check_current_user();
	};

	wp_mem_mcp_register(
		'get-account',
		array( 347 ),
		'Get signed-in account settings',
		'Read your own display name, username, confirmed email, sign-in destination with site default fallback, and workspace appearance (light, dark, or system). Includes WordPress Profile links for email and password changes. Never returns credentials or another user’s private information.',
		'read',
		array(),
		array(),
		static function (): mixed {
			return wp_mem_mcp_request( 'GET', '/account' );
		},
		$can_manage_self,
		$account_output
	);

	wp_mem_mcp_register(
		'update-account',
		array( 347 ),
		'Update signed-in account settings',
		'Update your display name, sign-in destination (default, workspace, or native), or workspace appearance (light, dark, or system). Preferences apply to this site. Rejects user IDs, roles, email, passwords, and other sensitive fields. Includes WordPress Profile links for email and password changes.',
		'set',
		array(
			'displayName'       => wp_mem_mcp_string( 'New non-empty display name for the signed-in user (trimmed, max 250 characters, no HTML or control characters).' ),
			'openingPreference' => wp_mem_mcp_string( 'Personal sign-in destination preference for this site: default (follow site default), workspace (wp-mem), or native (WordPress admin).', array( 'default', 'workspace', 'native' ) ),
			'appearance'        => $appearance,
		),
		array(),
		static function ( array $input ): mixed {
			return wp_mem_mcp_request( 'POST', '/account', $input );
		},
		$can_manage_self,
		$account_output
	);
} )();
