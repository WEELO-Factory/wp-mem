<?php
/**
 * WordPress.com MCP abilities for reliable workspace sign-in and account
 * recovery.
 *
 * Exposes only safe local sign-in and recovery destinations and core
 * WordPress password reset email dispatch. Never exposes passwords, reset
 * keys, or private invitation tokens in agent responses.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

wp_mem_mcp_register(
	'get-sign-in-options',
	array( 348 ),
	__( 'Get sign-in and recovery options', 'wp-mem' ),
	__( 'Return safe local sign-in and account recovery destinations for the connected user along with supported WordPress core sign-in methods. Never returns passwords, reset keys, or private invitation tokens.', 'wp-mem' ),
	'read',
	array(
		'destination' => wp_mem_mcp_string(
			'Requested local post-login surface: default (user preference), workspace, or native wp-admin.',
			array( 'default', 'workspace', 'native' )
		),
		'redirect'    => wp_mem_mcp_string(
			'Optional local workspace or WordPress admin URL or path to target after sign-in. Off-site redirects, credentials, reset keys, and private invitation tokens are rejected.'
		),
	),
	array(),
	static function ( array $input ): mixed {
		$user_id         = (int) get_current_user_id();
		$default_surface = function_exists( 'wp_mem_switch_get_mode' )
			? wp_mem_switch_get_mode( $user_id )
			: 'workspace';

		$actions = wp_mem_login_build_actions(
			array(
				'destination'     => isset( $input['destination'] ) ? (string) $input['destination'] : 'default',
				'redirect'        => isset( $input['redirect'] ) ? (string) $input['redirect'] : '',
				'allowInvitation' => false,
				'fallback'        => $default_surface,
			)
		);

		if ( ! $actions['valid'] ) {
			return new WP_Error(
				'wp_mem_invalid_redirect',
				__( 'Sign-in redirect must stay within this site and exclude credentials, reset keys, and private invitation tokens.', 'wp-mem' ),
				array(
					'status' => 400,
					'reason' => $actions['reason'],
				)
			);
		}

		$methods = array();
		if ( false !== has_filter( 'authenticate', 'wp_authenticate_username_password' ) ) {
			$methods[] = 'username';
		}
		if ( false !== has_filter( 'authenticate', 'wp_authenticate_email_password' ) ) {
			$methods[] = 'email';
		}

		$recovery_enabled = (bool) apply_filters( 'allow_password_reset', true, $user_id );

		return array(
			'methods'                    => $methods,
			'recoveryEnabled'            => $recovery_enabled,
			'defaultSurface'             => $default_surface,
			'destination'                => $actions['destination'],
			'loginUrl'                   => $actions['loginUrl'],
			'recoveryUrl'                => $recovery_enabled ? $actions['recoveryUrl'] : '',
			'workspaceUrl'               => $actions['workspaceUrl'],
			'nativeUrl'                  => $actions['nativeUrl'],
			'invitationContextSupported' => true,
		);
	},
	null,
	array(
		'methods'                    => wp_mem_mcp_list( wp_mem_mcp_string( 'Supported core sign-in identifier.', array( 'username', 'email' ) ) ),
		'recoveryEnabled'            => array( 'type' => 'boolean', 'description' => 'Whether WordPress allows password recovery for the connected account.' ),
		'defaultSurface'             => wp_mem_mcp_string( 'Connected user default post-login surface.', array( 'workspace', 'native' ) ),
		'destination'                => wp_mem_mcp_object(
			array(
				'surface' => wp_mem_mcp_string( 'Resolved destination surface.', array( 'workspace', 'native' ) ),
				'url'     => wp_mem_mcp_string( 'Validated local destination URL without credentials or private tokens.' ),
			),
			array( 'surface', 'url' )
		),
		'loginUrl'                   => wp_mem_mcp_string( 'Core WordPress sign-in URL honoring login_url filters.' ),
		'recoveryUrl'                => wp_mem_mcp_string( 'Core WordPress lost-password URL honoring lostpassword_url filters, or empty if disabled.' ),
		'workspaceUrl'               => wp_mem_mcp_string( 'Workspace root URL.' ),
		'nativeUrl'                  => wp_mem_mcp_string( 'Native WordPress dashboard URL.' ),
		'invitationContextSupported' => array( 'type' => 'boolean', 'description' => 'Whether browser sign-in preserves valid scoped invitation parameters without exposing them over MCP.' ),
	)
);

wp_mem_mcp_register(
	'request-password-reset',
	array( 348 ),
	__( 'Send a password recovery email', 'wp-mem' ),
	__( 'Trigger WordPress core password recovery email delivery for the connected account (or another account when the caller has edit_user permission). Reset keys are emailed directly by WordPress and are never returned to the agent.', 'wp-mem' ),
	'write',
	array(
		'userId' => wp_mem_mcp_id( 'Optional WordPress user ID to recover. Defaults to the connected user; targeting another user requires edit_user permission.' ),
	),
	array(),
	static function ( array $input ): mixed {
		$current_id = (int) get_current_user_id();
		$target_id  = isset( $input['userId'] ) ? (int) $input['userId'] : $current_id;

		if ( $target_id <= 0 ) {
			return new WP_Error( 'wp_mem_invalid_user', __( 'Invalid user account.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		if ( $target_id !== $current_id && ! current_user_can( 'edit_user', $target_id ) ) {
			return new WP_Error( 'wp_mem_forbidden', __( 'You cannot send a password recovery email for another account.', 'wp-mem' ), array( 'status' => 403 ) );
		}

		$target = get_userdata( $target_id );
		if ( ! ( $target instanceof WP_User ) ) {
			return new WP_Error( 'wp_mem_user_not_found', __( 'User account not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}
		if ( ! apply_filters( 'allow_password_reset', true, $target->ID ) ) {
			return new WP_Error( 'wp_mem_recovery_disabled', __( 'Password recovery is not allowed for this account.', 'wp-mem' ), array( 'status' => 403 ) );
		}

		$sent = retrieve_password( $target->user_login );
		if ( is_wp_error( $sent ) ) {
			return new WP_Error(
				'wp_mem_password_reset_failed',
				wp_strip_all_tags( $sent->get_error_message() ),
				array( 'status' => 500 )
			);
		}

		$target_surface = function_exists( 'wp_mem_switch_get_mode' )
			? wp_mem_switch_get_mode( (int) $target->ID )
			: 'workspace';

		$actions = wp_mem_login_build_actions(
			array(
				'destination'     => 'default',
				'allowInvitation' => false,
				'fallback'        => $target_surface,
			)
		);

		return array(
			'sent'        => true,
			'userId'      => (int) $target->ID,
			'recoveryUrl' => $actions['recoveryUrl'],
			'loginUrl'    => $actions['loginUrl'],
		);
	},
	static function ( array $input ): bool {
		$current_id = (int) get_current_user_id();
		$target_id  = isset( $input['userId'] ) ? (int) $input['userId'] : $current_id;
		if ( $target_id <= 0 ) {
			return false;
		}
		if ( $target_id !== $current_id && ! current_user_can( 'edit_user', $target_id ) ) {
			return false;
		}
		$target = get_userdata( $target_id );
		if ( ! ( $target instanceof WP_User ) ) {
			return false;
		}
		return (bool) apply_filters( 'allow_password_reset', true, $target->ID );
	},
	array(
		'sent'        => array( 'type' => 'boolean', 'description' => 'Whether WordPress dispatched the password recovery email.' ),
		'userId'      => wp_mem_mcp_id( 'WordPress user ID whose recovery email was sent.' ),
		'recoveryUrl' => wp_mem_mcp_string( 'Core WordPress lost-password URL.' ),
		'loginUrl'    => wp_mem_mcp_string( 'Core WordPress sign-in URL targeting the user’s resolved post-login destination.' ),
	)
);
