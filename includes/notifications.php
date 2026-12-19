<?php
/**
 * Per-user, per-site notification preferences across discussion events and channels (#351).
 *
 * Extends WordPress core's site-wide Discussion Settings with self-only user controls
 * for mentions and replies across the workspace inbox and email channels while honoring
 * site delivery switches, legacy opt-outs, page permissions, and invitation emails.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_NOTIFICATION_PREFS_OPTION' ) ) {
	define( 'WP_MEM_NOTIFICATION_PREFS_OPTION', 'wp_mem_notification_preferences' );
}

if ( ! defined( 'WP_MEM_LEGACY_REPLY_EMAILS_OPTION' ) ) {
	define( 'WP_MEM_LEGACY_REPLY_EMAILS_OPTION', 'wp_mem_sharing_reply_emails' );
}

if ( ! defined( 'WP_MEM_LEGACY_EMAIL_OPT_IN_OPTION' ) ) {
	define( 'WP_MEM_LEGACY_EMAIL_OPT_IN_OPTION', 'wp_mem_email_opt_in' );
}

/**
 * Supported discussion notification events.
 *
 * @return string[]
 */
function wp_mem_notifications_events() {
	return array( 'mentions', 'replies' );
}

/**
 * Supported notification delivery channels.
 *
 * @return string[]
 */
function wp_mem_notifications_channels() {
	return array( 'inbox', 'email' );
}

/**
 * Map a dispatcher event kind to its preference key.
 *
 * @param string $kind Dispatcher kind ('mention', 'reply', 'invite', ...).
 * @return string|null 'mentions', 'replies', or null when not governed by discussion preferences.
 */
function wp_mem_notifications_event_for_kind( $kind ) {
	$kind = sanitize_key( (string) $kind );
	if ( 'mention' === $kind || 'mentions' === $kind ) {
		return 'mentions';
	}
	if ( 'reply' === $kind || 'replies' === $kind ) {
		return 'replies';
	}
	return null;
}

/**
 * Read current site-level email delivery settings and suppression state.
 *
 * @return array{emailEnabled: bool, replyEmailsEnabled: bool, emailSuppressed: bool}
 */
function wp_mem_notifications_site_settings() {
	$email_enabled = (bool) get_option( 'wp_mem_sharing_email_enabled', true );
	if ( function_exists( 'apply_filters' ) ) {
		$email_enabled = (bool) apply_filters( 'wp_mem_sharing_email_enabled', $email_enabled );
	}

	$reply_emails_enabled = (bool) get_option( 'wp_mem_sharing_reply_emails', true );
	if ( function_exists( 'apply_filters' ) ) {
		$reply_emails_enabled = (bool) apply_filters( 'wp_mem_sharing_reply_emails_enabled', $reply_emails_enabled );
	}

	$email_suppressed = function_exists( 'wp_mem_sharing_is_email_suppressed' )
		? (bool) wp_mem_sharing_is_email_suppressed()
		: ! $email_enabled;

	return array(
		'emailEnabled'       => $email_enabled,
		'replyEmailsEnabled' => $reply_emails_enabled,
		'emailSuppressed'    => $email_suppressed,
	);
}

/**
 * Compute default per-user notification preferences preserving existing delivery defaults.
 *
 * @param array<string, mixed>|null $site Optional site settings array.
 * @return array{mentions: array{inbox: bool, email: bool}, replies: array{inbox: bool, email: bool}}
 */
function wp_mem_notifications_defaults( $site = null ) {
	if ( ! is_array( $site ) ) {
		$site = wp_mem_notifications_site_settings();
	}

	return array(
		'mentions' => array(
			'inbox' => true,
			'email' => true,
		),
		'replies'  => array(
			'inbox' => true,
			'email' => ! empty( $site['replyEmailsEnabled'] ),
		),
	);
}

/**
 * Interpret a legacy user option value while distinguishing an unset option (`false`)
 * from an explicitly stored opt-out (`'0'`, `0`, `''`, `'false'`, `'no'`, `'off'`).
 *
 * @param mixed $value Raw return value from get_user_option().
 * @return bool|null Parsed boolean or null when unset/unrecognized.
 */
function wp_mem_notifications_parse_legacy_option( $value ) {
	if ( false === $value || null === $value ) {
		return null;
	}
	if ( true === $value || 1 === $value || '1' === $value ) {
		return true;
	}
	if ( 0 === $value || '0' === $value || '' === $value ) {
		return false;
	}
	if ( is_string( $value ) ) {
		$lower = strtolower( trim( $value ) );
		if ( in_array( $lower, array( 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $lower, array( 'false', 'no', 'off' ), true ) ) {
			return false;
		}
	}
	return null;
}

/**
 * Resolve a user's saved (or defaulted) per-site notification preferences.
 *
 * Preserves current delivery defaults for existing accounts, including prior
 * site-level or per-user reply-email and email opt-outs.
 *
 * @param int $user_id WordPress user ID.
 * @return array{mentions: array{inbox: bool, email: bool}, replies: array{inbox: bool, email: bool}}
 */
function wp_mem_notifications_get_preferences( $user_id ) {
	$user_id = absint( $user_id );
	$site    = wp_mem_notifications_site_settings();
	$prefs   = wp_mem_notifications_defaults( $site );

	if ( $user_id <= 0 || ! function_exists( 'get_user_option' ) ) {
		return $prefs;
	}

	// Preserve any prior per-user email or reply-email opt-out stored before matrix preferences existed.
	$legacy_email = wp_mem_notifications_parse_legacy_option(
		get_user_option( WP_MEM_LEGACY_EMAIL_OPT_IN_OPTION, $user_id )
	);
	if ( false === $legacy_email ) {
		$prefs['mentions']['email'] = false;
		$prefs['replies']['email']  = false;
	}

	$legacy_reply = wp_mem_notifications_parse_legacy_option(
		get_user_option( WP_MEM_LEGACY_REPLY_EMAILS_OPTION, $user_id )
	);
	if ( null !== $legacy_reply ) {
		$prefs['replies']['email'] = $legacy_reply;
	}

	$raw = get_user_option( WP_MEM_NOTIFICATION_PREFS_OPTION, $user_id );
	if ( is_array( $raw ) ) {
		// Honor legacy flat keys if present inside an older stored array.
		foreach ( array( 'emailOptIn', 'email_opt_in' ) as $legacy_key ) {
			if ( array_key_exists( $legacy_key, $raw ) && is_bool( $raw[ $legacy_key ] ) && false === $raw[ $legacy_key ] ) {
				$prefs['mentions']['email'] = false;
				$prefs['replies']['email']  = false;
			}
		}
		foreach ( array( 'replyEmails', 'reply_emails' ) as $legacy_key ) {
			if ( array_key_exists( $legacy_key, $raw ) && is_bool( $raw[ $legacy_key ] ) ) {
				$prefs['replies']['email'] = $raw[ $legacy_key ];
			}
		}

		foreach ( wp_mem_notifications_events() as $event ) {
			if ( ! isset( $raw[ $event ] ) || ! is_array( $raw[ $event ] ) ) {
				continue;
			}
			foreach ( wp_mem_notifications_channels() as $channel ) {
				if ( array_key_exists( $channel, $raw[ $event ] ) && is_bool( $raw[ $event ][ $channel ] ) ) {
					$prefs[ $event ][ $channel ] = $raw[ $event ][ $channel ];
				}
			}
		}
	}

	return $prefs;
}

/**
 * Combine user preferences with site-level delivery switches to determine effective delivery.
 *
 * @param array<string, mixed>      $prefs User preference matrix.
 * @param array<string, mixed>|null $site  Optional site settings array.
 * @return array{mentions: array{inbox: bool, email: bool}, replies: array{inbox: bool, email: bool}}
 */
function wp_mem_notifications_effective_preferences( $prefs, $site = null ) {
	if ( ! is_array( $site ) ) {
		$site = wp_mem_notifications_site_settings();
	}

	$site_email_active = ! empty( $site['emailEnabled'] ) && empty( $site['emailSuppressed'] );
	$site_reply_active = ! empty( $site['replyEmailsEnabled'] );

	return array(
		'mentions' => array(
			'inbox' => ! empty( $prefs['mentions']['inbox'] ),
			'email' => ! empty( $prefs['mentions']['email'] ) && $site_email_active,
		),
		'replies'  => array(
			'inbox' => ! empty( $prefs['replies']['inbox'] ),
			'email' => ! empty( $prefs['replies']['email'] ) && $site_email_active && $site_reply_active,
		),
	);
}

/**
 * Build the API response payload for a user's notification preferences.
 *
 * @param int $user_id WordPress user ID.
 * @return array<string, mixed>
 */
function wp_mem_notifications_payload( $user_id ) {
	$user_id = absint( $user_id );
	$site    = wp_mem_notifications_site_settings();
	$prefs   = wp_mem_notifications_get_preferences( $user_id );

	return array(
		'userId'      => $user_id,
		'siteId'      => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
		'preferences' => $prefs,
		'effective'   => wp_mem_notifications_effective_preferences( $prefs, $site ),
		'site'        => $site,
	);
}

/**
 * Validate a partial or full notification preference update payload.
 *
 * Rejects non-objects, empty updates, unknown events/channels, non-boolean channel values,
 * and attempts to target another user or site.
 *
 * @param mixed $input Raw update payload.
 * @return array<string, array<string, bool>>|WP_Error Validated patch or 400 WP_Error.
 */
function wp_mem_notifications_validate_update( $input ) {
	if ( ! is_array( $input ) || empty( $input ) || array_is_list( $input ) ) {
		return new WP_Error(
			'wp_mem_invalid_notification_preferences',
			__( 'Provide mentions or replies notification preferences with boolean inbox or email values.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$allowed_events   = wp_mem_notifications_events();
	$allowed_channels = wp_mem_notifications_channels();
	$patch            = array();

	foreach ( $input as $event => $channels ) {
		if ( ! is_string( $event ) || ! in_array( $event, $allowed_events, true ) ) {
			return new WP_Error(
				'wp_mem_invalid_notification_preferences',
				sprintf(
					/* translators: %s: unrecognized preference key */
					__( 'Unknown notification preference key: %s.', 'wp-mem' ),
					sanitize_text_field( (string) $event )
				),
				array( 'status' => 400 )
			);
		}

		if ( ! is_array( $channels ) || empty( $channels ) || array_is_list( $channels ) ) {
			return new WP_Error(
				'wp_mem_invalid_notification_preferences',
				sprintf(
					/* translators: %s: event name */
					__( 'Notification channels for %s must be a non-empty object.', 'wp-mem' ),
					$event
				),
				array( 'status' => 400 )
			);
		}

		$patch[ $event ] = array();
		foreach ( $channels as $channel => $enabled ) {
			if ( ! is_string( $channel ) || ! in_array( $channel, $allowed_channels, true ) ) {
				return new WP_Error(
					'wp_mem_invalid_notification_preferences',
					sprintf(
						/* translators: %s: unrecognized channel name */
						__( 'Unknown notification channel: %s.', 'wp-mem' ),
						sanitize_text_field( (string) $channel )
					),
					array( 'status' => 400 )
				);
			}

			if ( ! is_bool( $enabled ) ) {
				return new WP_Error(
					'wp_mem_invalid_notification_preferences',
					sprintf(
						/* translators: 1: event name, 2: channel name */
						__( 'Preference %1$s.%2$s must be a boolean.', 'wp-mem' ),
						$event,
						$channel
					),
					array( 'status' => 400 )
				);
			}

			$patch[ $event ][ $channel ] = $enabled;
		}
	}

	return $patch;
}

/**
 * Persist a validated partial or full preference update for the given user on the current site.
 *
 * @param int   $user_id WordPress user ID.
 * @param mixed $input   Raw update payload.
 * @return array<string, mixed>|WP_Error Updated preference payload or WP_Error.
 */
function wp_mem_notifications_update_preferences( $user_id, $input ) {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to update notification preferences.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}

	$patch = wp_mem_notifications_validate_update( $input );
	if ( is_wp_error( $patch ) ) {
		return $patch;
	}

	$next = wp_mem_notifications_get_preferences( $user_id );
	foreach ( $patch as $event => $channels ) {
		foreach ( $channels as $channel => $enabled ) {
			$next[ $event ][ $channel ] = $enabled;
		}
	}

	if ( function_exists( 'update_user_option' ) ) {
		update_user_option( $user_id, WP_MEM_NOTIFICATION_PREFS_OPTION, $next, false );
	}

	return wp_mem_notifications_payload( $user_id );
}

/**
 * Check whether a user's preferences and site settings allow delivery of a discussion kind
 * on a specific channel ('inbox' or 'email').
 *
 * Invitation emails and non-discussion kinds are never blocked by discussion preferences.
 *
 * @param int    $user_id Recipient WordPress user ID.
 * @param string $kind    'mention' | 'reply' | 'invite'.
 * @param string $channel 'inbox' | 'email'.
 * @return bool
 */
function wp_mem_notifications_allows( $user_id, $kind, $channel ) {
	$event = wp_mem_notifications_event_for_kind( $kind );
	if ( null === $event ) {
		return true;
	}

	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return true;
	}

	$channel = sanitize_key( (string) $channel );
	if ( ! in_array( $channel, wp_mem_notifications_channels(), true ) ) {
		return false;
	}

	$prefs = wp_mem_notifications_get_preferences( $user_id );
	if ( 'inbox' === $channel ) {
		return ! empty( $prefs[ $event ]['inbox'] );
	}

	if ( empty( $prefs[ $event ]['email'] ) ) {
		return false;
	}

	$site = wp_mem_notifications_site_settings();
	if ( 'replies' === $event && empty( $site['replyEmailsEnabled'] ) ) {
		return false;
	}

	return true;
}

/**
 * Resolve which discussion kind ('mention', 'reply', or null) should be delivered on each
 * channel for a recipient when mention and/or reply eligibility apply to the same event.
 *
 * Prefers 'mention' over 'reply' on each channel independently so neither enabled channel
 * is dropped and no duplicate alert is emitted.
 *
 * @param int  $user_id    Recipient WordPress user ID.
 * @param bool $is_mention True if recipient was mentioned in the event.
 * @param bool $is_reply   True if recipient is a thread/page participant for the event.
 * @return array{inbox: string|null, email: string|null}
 */
function wp_mem_notifications_resolve_channels( $user_id, $is_mention, $is_reply ) {
	$inbox = null;
	if ( $is_mention && wp_mem_notifications_allows( $user_id, 'mention', 'inbox' ) ) {
		$inbox = 'mention';
	} elseif ( $is_reply && wp_mem_notifications_allows( $user_id, 'reply', 'inbox' ) ) {
		$inbox = 'reply';
	}

	$email = null;
	if ( $is_mention && wp_mem_notifications_allows( $user_id, 'mention', 'email' ) ) {
		$email = 'mention';
	} elseif ( $is_reply && wp_mem_notifications_allows( $user_id, 'reply', 'email' ) ) {
		$email = 'reply';
	}

	return array(
		'inbox' => $inbox,
		'email' => $email,
	);
}

/**
 * REST permission check: signed-in user with read capability (self-only).
 *
 * @return bool|WP_Error
 */
function wp_mem_notifications_rest_can_read() {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to manage notification preferences.', 'wp-mem' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}
	return true;
}

/**
 * GET /wp-mem/v1/notifications/preferences
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_notifications_rest_get( WP_REST_Request $request ) {
	foreach ( array( 'userId', 'user_id', 'siteId', 'site_id' ) as $forbidden ) {
		if ( null !== $request->get_param( $forbidden ) ) {
			return new WP_Error(
				'wp_mem_invalid_notification_preferences',
				__( 'Notification preferences are self-only and cannot target another user or site.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	return rest_ensure_response( wp_mem_notifications_payload( get_current_user_id() ) );
}

/**
 * POST / PUT / PATCH /wp-mem/v1/notifications/preferences
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_notifications_rest_update( WP_REST_Request $request ) {
	$raw_body = $request->get_body();
	if ( '' !== trim( (string) $raw_body ) ) {
		$decoded = json_decode( (string) $raw_body, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return new WP_Error(
				'wp_mem_invalid_notification_preferences',
				__( 'Request body must be a valid JSON object.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$input = $decoded;
	} else {
		$input = $request->get_body_params();
	}

	$result = wp_mem_notifications_update_preferences( get_current_user_id(), $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response( $result );
}

/**
 * Register self-only notification preference REST routes.
 *
 * @return void
 */
function wp_mem_notifications_register_routes() {
	register_rest_route(
		'wp-mem/v1',
		'/notifications/preferences',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_notifications_rest_get',
				'permission_callback' => 'wp_mem_notifications_rest_can_read',
			),
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_notifications_rest_update',
				'permission_callback' => 'wp_mem_notifications_rest_can_read',
			),
		)
	);
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_notifications_register_routes' );
}
