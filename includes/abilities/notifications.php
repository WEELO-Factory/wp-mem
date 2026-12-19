<?php
/**
 * WordPress Abilities for per-user notification preferences (#351).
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
 * @return array<string, mixed>
 */
function wp_mem_mcp_notifications_output_properties(): array {
	return array(
		'userId'      => wp_mem_mcp_id( 'Authenticated WordPress user ID that owns these preferences.' ),
		'siteId'      => wp_mem_mcp_id( 'WordPress site (blog) ID where these preferences apply.' ),
		'preferences' => wp_mem_mcp_notifications_matrix_schema(),
		'effective'   => wp_mem_mcp_notifications_matrix_schema(),
		'site'        => wp_mem_mcp_object(
			array(
				'emailEnabled'       => array(
					'type'        => 'boolean',
					'description' => 'Whether site-wide sharing and discussion emails are enabled.',
				),
				'replyEmailsEnabled' => array(
					'type'        => 'boolean',
					'description' => 'Whether site-wide reply emails are enabled.',
				),
				'emailSuppressed'    => array(
					'type'        => 'boolean',
					'description' => 'Whether live email delivery is currently suppressed by site or environment settings.',
				),
			)
		),
	);
}

// 1. Read the signed-in user's notification preferences (#351).
wp_mem_mcp_register(
	'get-notification-preferences',
	array( 351 ),
	'Get notification preferences',
	'Read the signed-in user’s per-site workspace inbox and email notification preferences for mentions and replies, along with effective delivery under current site email settings. Self-only; never reads another account or modifies any setting.',
	'read',
	array(),
	array(),
	static function () {
		return wp_mem_mcp_request( 'GET', '/notifications/preferences' );
	},
	static function () {
		return is_user_logged_in() && current_user_can( 'read' );
	},
	wp_mem_mcp_notifications_output_properties()
);

// 2. Update the signed-in user's notification preferences (#351).
wp_mem_mcp_register(
	'set-notification-preferences',
	array( 351 ),
	'Set notification preferences',
	'Update the signed-in user’s per-site workspace inbox and email notification preferences for mentions and replies. Supports partial updates for either event or channel while preserving unspecified choices and prior opt-outs. Self-only; never changes another account, site delivery switches, page permissions, or collaboration invitation emails.',
	'set',
	array(
		'mentions' => wp_mem_mcp_object(
			array(
				'inbox' => array(
					'type'        => 'boolean',
					'description' => 'Deliver mention alerts to the workspace inbox.',
				),
				'email' => array(
					'type'        => 'boolean',
					'description' => 'Deliver mention alerts by email when site email delivery is enabled.',
				),
			)
		),
		'replies'  => wp_mem_mcp_object(
			array(
				'inbox' => array(
					'type'        => 'boolean',
					'description' => 'Deliver reply alerts to the workspace inbox.',
				),
				'email' => array(
					'type'        => 'boolean',
					'description' => 'Deliver reply alerts by email when site email and reply email delivery are enabled.',
				),
			)
		),
	),
	array(),
	static function ( array $input ) {
		return wp_mem_mcp_request( 'POST', '/notifications/preferences', $input );
	},
	static function () {
		return is_user_logged_in() && current_user_can( 'read' );
	},
	wp_mem_mcp_notifications_output_properties()
);
