<?php
/**
 * WordPress Abilities API registrations for reviewing signed-in devices and
 * ending individual or other sessions (#350 / Notion 269).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reusable JSON Schema for a redacted active session item.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sessions_item_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'               => array(
				'type'        => 'string',
				'pattern'     => '^sess_[0-9a-f]{24}$',
				'description' => 'Non-secret per-user session handle.',
			),
			'isCurrent'        => array(
				'type'        => 'boolean',
				'description' => 'Whether this session matches the caller\'s current validated browser cookie.',
			),
			'deviceLabel'      => wp_mem_mcp_string( 'Human-readable browser and platform label.' ),
			'browser'          => wp_mem_mcp_string( 'Detected browser or sanitized client name.' ),
			'platform'         => wp_mem_mcp_string( 'Detected operating system or device platform.' ),
			'deviceType'       => wp_mem_mcp_string( 'Device category.', array( 'desktop', 'mobile', 'tablet', 'unknown' ) ),
			'ip'               => wp_mem_mcp_string( 'Validated IP address recorded at sign-in, or empty string when unavailable.' ),
			'loginAt'          => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'UTC ISO-8601 sign-in timestamp, or null when not recorded.',
			),
			'loginTimestamp'   => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Unix timestamp of sign-in, or 0 when not recorded.',
			),
			'expiresAt'        => wp_mem_mcp_string( 'UTC ISO-8601 session expiration timestamp.' ),
			'expiresTimestamp' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Unix timestamp when the session expires.',
			),
		),
		array( 'id', 'isCurrent', 'deviceLabel', 'browser', 'platform', 'deviceType', 'ip', 'loginAt', 'loginTimestamp', 'expiresAt', 'expiresTimestamp' )
	);
}

/**
 * Shared output properties for session snapshot responses.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sessions_snapshot_output(): array {
	return array(
		'callerContext'     => wp_mem_mcp_string( 'Whether the request carries a validated browser session cookie.', array( 'browser', 'non-browser' ) ),
		'hasCurrentSession' => array(
			'type'        => 'boolean',
			'description' => 'True when an active session matches the caller\'s current browser cookie.',
		),
		'currentSessionId'  => array(
			'type'        => array( 'string', 'null' ),
			'description' => 'Non-secret handle of the current browser session, or null for non-browser callers.',
		),
		'totalCount'        => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Total number of active browser sessions for the authenticated user.',
		),
		'otherCount'        => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Number of active sessions other than the current browser session.',
		),
		'canRevokeOthers'   => array(
			'type'        => 'boolean',
			'description' => 'True when the caller has a current browser session and at least one other active session.',
		),
		'sessions'          => wp_mem_mcp_list( wp_mem_mcp_sessions_item_schema() ),
		'message'           => wp_mem_mcp_string( 'Human-readable explanation of the current session state or revocation result.' ),
	);
}

wp_mem_mcp_register(
	'list-sessions',
	array( 350 ),
	'List signed-in sessions',
	'List active browser sessions for the authenticated user with non-secret handles, device labels, and sign-in/expiration times. Identifies the current browser when possible and explicitly reports non-browser callers. Never returns expired sessions, raw tokens, token verifiers, or another user\'s sessions.',
	'read',
	array(),
	array(),
	static fn() => wp_mem_mcp_request( 'GET', '/sessions' ),
	static fn() => wp_mem_sessions_can_manage_own_sessions(),
	wp_mem_mcp_sessions_snapshot_output()
);

wp_mem_mcp_register(
	'revoke-session',
	array( 350 ),
	'Revoke a signed-in session',
	'Immediately end one active browser session belonging to the authenticated user by its non-secret handle. Preserves unrelated sessions and other users\' sessions. Stale or unknown valid-format handles are safe to retry and return a no-op result without changing active sessions.',
	'delete',
	array(
		'sessionId' => array(
			'type'        => 'string',
			'pattern'     => '^sess_[0-9a-f]{24}$',
			'description' => 'Non-secret session handle from wp-mem/list-sessions (for example sess_...).',
		),
	),
	array( 'sessionId' ),
	static fn( array $input ) => wp_mem_mcp_request(
		'POST',
		'/sessions/revoke',
		array( 'sessionId' => (string) $input['sessionId'] )
	),
	static fn() => wp_mem_sessions_can_manage_own_sessions(),
	array_merge(
		wp_mem_mcp_sessions_snapshot_output(),
		array(
			'action'              => wp_mem_mcp_string( 'Completed operation name.', array( 'revoke_session' ) ),
			'status'              => wp_mem_mcp_string( 'Whether a session was revoked or already absent.', array( 'revoked', 'noop' ) ),
			'sessionId'           => wp_mem_mcp_string( 'Requested non-secret session handle.' ),
			'revoked'             => array( 'type' => 'boolean', 'description' => 'True if an active session was ended.' ),
			'revokedCount'        => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Number of sessions ended (0 or 1).' ),
			'currentSessionEnded' => array( 'type' => 'boolean', 'description' => 'True if the ended session was the caller\'s own current browser session.' ),
		)
	)
);

wp_mem_mcp_register(
	'revoke-other-sessions',
	array( 350 ),
	'Log out other signed-in sessions',
	'End all other active browser sessions for the authenticated user while keeping the current browser session. Non-browser callers without a browser session cookie must supply keepSessionId so no sessions are ended unintentionally.',
	'delete',
	array(
		'keepSessionId' => array(
			'type'        => 'string',
			'pattern'     => '^sess_[0-9a-f]{24}$',
			'description' => 'Optional non-secret handle of the active session to keep. Required for non-browser callers.',
		),
	),
	array(),
	static function ( array $input ) {
		$params = array();
		if ( isset( $input['keepSessionId'] ) && '' !== $input['keepSessionId'] ) {
			$params['keepSessionId'] = (string) $input['keepSessionId'];
		}
		return wp_mem_mcp_request( 'POST', '/sessions/revoke-others', $params );
	},
	static fn() => wp_mem_sessions_can_manage_own_sessions(),
	array_merge(
		wp_mem_mcp_sessions_snapshot_output(),
		array(
			'action'              => wp_mem_mcp_string( 'Completed operation name.', array( 'revoke_other_sessions' ) ),
			'status'              => wp_mem_mcp_string( 'Whether other sessions were ended or none remained.', array( 'revoked', 'noop' ) ),
			'keptSessionId'       => array( 'type' => array( 'string', 'null' ), 'description' => 'Non-secret handle of the session that remained active.' ),
			'revoked'             => array( 'type' => 'boolean', 'description' => 'True if one or more other sessions were ended.' ),
			'revokedCount'        => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Number of other sessions ended.' ),
			'currentSessionEnded' => array( 'type' => 'boolean', 'description' => 'True if keepSessionId selected a different session than the caller\'s current browser.' ),
		)
	)
);
