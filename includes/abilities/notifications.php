<?php
/**
 * WordPress Abilities for per-user notification preferences.
 *
 * Exposes self-only read and update operations for the signed-in user's per-site
 * inbox and email choices across mentions and replies, reusing the same REST routes
 * and permission checks as the workspace UI.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema for a two-channel event preference object.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_notifications_channel_schema(): array {
	return wp_mem_mcp_object(
		array(
			'inbox' => array(
				'type'        => 'boolean',
				'description' => 'Whether alerts for this event are delivered to the workspace inbox.',
			),
			'email' => array(
				'type'        => 'boolean',
				'description' => 'Whether alerts for this event are delivered by email.',
			),
		)
	);
}

/**
 * Shared JSON Schema for a 2x2 event-by-channel matrix.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_notifications_matrix_schema(): array {
	return wp_mem_mcp_object(
		array(
			'mentions' => wp_mem_mcp_notifications_channel_schema(),
			'replies'  => wp_mem_mcp_notifications_channel_schema(),
		)
	);
}

/**
 * Shared output schema properties for notification preference abilities.
 *
 * Note on core schema conversion: WordPress Abilities REST validates and sanitizes
 * schema-typed boolean inputs with `rest_is_boolean()` / `rest_sanitize_boolean()`,
 * which normalizes boolean strings (`"true"`, `"false"`, `"1"`, `"0"`) to PHP booleans
 * before `execute_callback` runs. The direct `/wp-mem/v1/notifications/preferences` JSON
 * endpoint validates raw JSON types strictly and rejects string booleans with HTTP 400.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_notifications_output_properties(): array {
	return array(
		'userId'      => wp_mem_mcp_id( 'Authenticated WordPress user ID that owns these preferences.' ),
		'siteId'      => wp_mem_mcp_id( 'WordPress site (blog) ID where these preferences apply.' ),
		'preferences' => wp_mem_mcp_notifications_matrix_schema(),
		'effective'   => wp_mem_mcp_notifications_matrix_schema(),
		'pageOwner'   => wp_mem_mcp_object(
			array(
				'inbox'     => array(
					'type'        => 'boolean',
					'description' => 'Whether unmentioned discussion activity on pages you authored appears in your workspace inbox.',
				),
				'email'     => array(
					'type'        => 'boolean',
					'description' => 'Whether unmentioned discussion activity on pages you authored sends an email alert.',
				),
				'effective' => wp_mem_mcp_object(
					array(
						'inbox'        => array( 'type' => 'boolean' ),
						'email'        => array( 'type' => 'boolean' ),
						'commentEmail' => array( 'type' => 'boolean' ),
						'noteEmail'    => array( 'type' => 'boolean' ),
					)
				),
			)
		),
		'site'        => wp_mem_mcp_object(
			array(
				'emailEnabled'       => array(
					'type'        => 'boolean',
					'description' => 'Whether site-wide workspace sharing and discussion emails are enabled.',
				),
				'replyEmailsEnabled' => array(
					'type'        => 'boolean',
					'description' => 'Whether site-wide reply emails are enabled.',
				),
				'commentsNotify'     => array(
					'type'        => 'boolean',
					'description' => 'WordPress core Settings -> Discussion comments_notify switch for comment emails.',
				),
				'notesNotify'        => array(
					'type'        => 'boolean',
					'description' => 'WordPress core Settings -> Discussion wp_notes_notify switch for editorial note emails.',
				),
				'emailSuppressed'    => array(
					'type'        => 'boolean',
					'description' => 'Whether live email delivery is currently suppressed by site or environment settings.',
				),
			)
		),
	);
}

// Read the signed-in user's notification preferences (#69, #351).
wp_mem_mcp_register(
	'get-notification-preferences',
	array( 69, 351 ),
	'Get notification preferences',
	'Read the signed-in user’s per-site workspace inbox and email notification preferences for mentions, replies, and explicit page-owner alerts, along with effective delivery under workspace and WordPress Discussion email settings. Self-only; rejects account selectors and never reads another account or modifies any setting.',
	'read',
	array(),
	array(),
	static function (): mixed {
		return wp_mem_mcp_request( 'GET', '/notifications/preferences' );
	},
	static function (): mixed {
		return is_user_logged_in() && current_user_can( 'read' );
	},
	wp_mem_mcp_notifications_output_properties()
);

// Update the signed-in user's notification preferences (#69, #351).
wp_mem_mcp_register(
	'set-notification-preferences',
	array( 69, 351 ),
	'Set notification preferences',
	'Update the signed-in user’s per-site workspace inbox and email notification preferences for mentions, replies, and explicit page-owner alerts (pageOwner). Supports partial updates while preserving unspecified choices and prior opt-outs. Core WordPress Abilities schema validation normalizes boolean strings ("true"/"false") on the Abilities REST transport; the direct /wp-mem/v1/notifications/preferences JSON route requires native JSON booleans. Self-only; rejects account selectors and never changes another account, site delivery switches, page permissions, or collaboration invitation emails.',
	'set',
	array(
		'mentions'  => wp_mem_mcp_object(
			array(
				'inbox' => array(
					'type'        => 'boolean',
					'description' => 'Deliver mention alerts to the workspace inbox.',
				),
				'email' => array(
					'type'        => 'boolean',
					'description' => 'Deliver mention alerts by email when workspace and WordPress Discussion email switches are enabled.',
				),
			)
		),
		'replies'   => wp_mem_mcp_object(
			array(
				'inbox' => array(
					'type'        => 'boolean',
					'description' => 'Deliver thread reply alerts to the workspace inbox.',
				),
				'email' => array(
					'type'        => 'boolean',
					'description' => 'Deliver thread reply alerts by email when workspace, reply, and WordPress Discussion email switches are enabled.',
				),
			)
		),
		'pageOwner' => wp_mem_mcp_object(
			array(
				'inbox' => array(
					'type'        => 'boolean',
					'description' => 'Deliver alerts to the workspace inbox for unmentioned discussion activity on pages you authored.',
				),
				'email' => array(
					'type'        => 'boolean',
					'description' => 'Deliver email alerts for unmentioned discussion activity on pages you authored when workspace and WordPress Discussion email switches are enabled.',
				),
			)
		),
	),
	array(),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request( 'POST', '/notifications/preferences', $input );
	},
	static function (): mixed {
		return is_user_logged_in() && current_user_can( 'read' );
	},
	wp_mem_mcp_notifications_output_properties()
);
