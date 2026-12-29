<?php
/**
 * WordPress Abilities API operations for optional second-factor sign-in.
 *
 * Lets an authenticated agent inspect the connected user's own two-factor
 * status and initiate the protected browser self-service flow without
 * receiving verification secrets or bypassing proof of possession.
 *
 * Loaded during wp_abilities_api_init by includes/abilities.php.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

wp_mem_mcp_register(
	'get-two-factor-status',
	array( 349 ),
	__( 'Get two-factor status', 'wp-mem' ),
	__( 'Inspect the signed-in account’s own second-factor sign-in status, provider availability, recovery code count and revalidation requirement. Never returns verification secrets, setup keys, recovery codes or another user’s state.', 'wp-mem' ),
	'read',
	array(),
	array(),
	static function (): mixed {
		return wp_mem_mcp_request( 'GET', '/two-factor/status' );
	},
	null,
	array(
		'userId'                       => wp_mem_mcp_id( 'Connected WordPress user ID.' ),
		'providerPlugin'               => wp_mem_mcp_object(
			array(
				'slug'    => wp_mem_mcp_string( 'Maintained provider plugin slug.' ),
				'active'  => array( 'type' => 'boolean', 'description' => 'Whether the WordPress Two-Factor plugin is active.' ),
				'version' => array( 'type' => array( 'string', 'null' ), 'description' => 'Installed Two-Factor plugin version, or null when inactive.' ),
			),
			array( 'slug', 'active', 'version' )
		),
		'status'                       => wp_mem_mcp_string(
			'Account two-factor protection state.',
			array( 'disabled', 'enabled', 'provider_unavailable', 'plugin_unavailable' )
		),
		'enabled'                      => array( 'type' => 'boolean', 'description' => 'Whether an active second-factor method is currently configured and enabled.' ),
		'required'                     => array( 'type' => 'boolean', 'description' => 'Whether sign-in currently requires a second factor (including fail-closed states).' ),
		'failClosed'                   => array( 'type' => 'boolean', 'description' => 'True when a configured provider is unavailable and the account fails closed rather than downgrading to password-only login.' ),
		'primaryProvider'              => array( 'type' => array( 'string', 'null' ), 'description' => 'Primary configured provider key, or null when none is active.' ),
		'enabledProviders'             => wp_mem_mcp_list( wp_mem_mcp_string( 'Enabled provider key.' ) ),
		'supportedProviders'           => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'key'        => wp_mem_mcp_string( 'Provider class key.' ),
					'label'      => wp_mem_mcp_string( 'Human-readable provider label.' ),
					'configured' => array( 'type' => 'boolean', 'description' => 'Whether this user has configured the provider.' ),
					'enabled'    => array( 'type' => 'boolean', 'description' => 'Whether this provider is active for sign-in.' ),
				),
				array( 'key', 'label', 'configured', 'enabled' )
			)
		),
		'recoveryCodesRemaining'       => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of unused recovery codes remaining (never the codes themselves).' ),
		'canManageWithoutRevalidation' => array( 'type' => 'boolean', 'description' => 'Whether the current session can change two-factor settings without revalidating first.' ),
		'revalidationRequired'         => array( 'type' => 'boolean', 'description' => 'Whether fresh second-factor proof is required before changing or disabling protection.' ),
		'supportsApplicationPasswords' => array( 'type' => 'boolean', 'description' => 'Whether WordPress Application Passwords remain available for non-interactive integrations.' ),
		'manageUrl'                    => array( 'type' => array( 'string', 'null' ), 'description' => 'Local WordPress self-service profile URL for two-factor settings, or null when unavailable.' ),
	)
);

wp_mem_mcp_register(
	'start-two-factor-flow',
	array( 349 ),
	__( 'Start two-factor self-service flow', 'wp-mem' ),
	__( 'Return the protected WordPress browser handoff URL and steps for the signed-in user to enroll, manage, generate recovery codes, revalidate or disable second-factor verification. Never modifies protection, bypasses proof of possession or returns secrets.', 'wp-mem' ),
	'write',
	array(
		'action' => wp_mem_mcp_string(
			'Self-service flow to initiate for the signed-in user.',
			array( 'enroll', 'manage', 'recovery', 'disable', 'revalidate' )
		),
	),
	array( 'action' ),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request(
			'POST',
			'/two-factor/flow',
			array( 'action' => $input['action'] )
		);
	},
	null,
	array(
		'action'               => wp_mem_mcp_string( 'Requested self-service flow.', array( 'enroll', 'manage', 'recovery', 'disable', 'revalidate' ) ),
		'userId'               => wp_mem_mcp_id( 'Connected WordPress user ID.' ),
		'status'               => wp_mem_mcp_string( 'Current account two-factor state.', array( 'disabled', 'enabled', 'provider_unavailable', 'plugin_unavailable' ) ),
		'completed'            => array( 'type' => 'boolean', 'description' => 'Always false; changes require direct browser proof of possession.' ),
		'requiresBrowserProof' => array( 'type' => 'boolean', 'description' => 'Always true; agents cannot complete enrollment or disablement.' ),
		'requiresFreshProof'   => array( 'type' => 'boolean', 'description' => 'True when the user must revalidate with a fresh second-factor code before making changes.' ),
		'handoffUrl'            => wp_mem_mcp_string( 'Safe local WordPress URL to open in the browser.' ),
		'destinationUrl'        => wp_mem_mcp_string( 'Final local WordPress settings URL after any required revalidation.' ),
		'recoveryRevalidateUrl' => wp_mem_mcp_string( 'Safe local WordPress revalidation URL targeting recovery codes when Recovery Codes are supported, or empty string otherwise.' ),
		'steps'                 => wp_mem_mcp_list( wp_mem_mcp_string( 'User-facing instruction step.' ) ),
		'note'                 => wp_mem_mcp_string( 'Security boundary explanation.' ),
	)
);
