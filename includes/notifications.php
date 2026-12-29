<?php
/**
 * Per-user, per-site notification preferences across discussion events and channels.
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
function wp_mem_notifications_events(): array {
	return array( 'mentions', 'replies' );
}

/**
 * Supported notification delivery channels.
 *
 * @return string[]
 */
function wp_mem_notifications_channels(): array {
	return array( 'inbox', 'email' );
}

/**
 * Supported discussion notification preference events accepted on update.
 *
 * @return string[]
 */
function wp_mem_notifications_update_events(): array {
	return array( 'mentions', 'replies', 'pageOwner' );
}

/**
 * Map a dispatcher event kind to its preference key.
 *
 * @param string $kind Dispatcher kind ('mention', 'reply', 'page_author', 'invite', ...).
 * @return string|null 'mentions', 'replies', 'pageOwner', or null when not governed by discussion preferences.
 */
function wp_mem_notifications_event_for_kind( string $kind ): ?string {
	$kind = sanitize_key( (string) $kind );
	if ( 'mention' === $kind || 'mentions' === $kind ) {
		return 'mentions';
	}
	if ( 'reply' === $kind || 'replies' === $kind ) {
		return 'replies';
	}
	if ( in_array( $kind, array( 'page_author', 'pageowner', 'page_owner', 'author' ), true ) ) {
		return 'pageOwner';
	}
	return null;
}

/**
 * Read current site-level email delivery settings, WordPress Discussion email switches,
 * and environment suppression state.
 *
 * @return array{emailEnabled: bool, replyEmailsEnabled: bool, commentsNotify: bool, notesNotify: bool, emailSuppressed: bool}
 */
function wp_mem_notifications_site_settings(): array {
	$email_enabled = (bool) get_option( 'wp_mem_sharing_email_enabled', true );
	if ( function_exists( 'apply_filters' ) ) {
		$email_enabled = (bool) apply_filters( 'wp_mem_sharing_email_enabled', $email_enabled );
	}

	$reply_emails_enabled = (bool) get_option( 'wp_mem_sharing_reply_emails', true );
	if ( function_exists( 'apply_filters' ) ) {
		$reply_emails_enabled = (bool) apply_filters( 'wp_mem_sharing_reply_emails_enabled', $reply_emails_enabled );
	}

	$comments_notify = (bool) get_option( 'comments_notify', true );
	if ( function_exists( 'apply_filters' ) ) {
		$comments_notify = (bool) apply_filters( 'wp_mem_notifications_comments_notify', $comments_notify );
	}

	$notes_notify = (bool) get_option( 'wp_notes_notify', true );
	if ( function_exists( 'apply_filters' ) ) {
		$notes_notify = (bool) apply_filters( 'wp_mem_notifications_notes_notify', $notes_notify );
	}

	$email_suppressed = function_exists( 'wp_mem_sharing_is_email_suppressed' )
		? (bool) wp_mem_sharing_is_email_suppressed()
		: ! $email_enabled;

	return array(
		'emailEnabled'       => $email_enabled,
		'replyEmailsEnabled' => $reply_emails_enabled,
		'commentsNotify'     => $comments_notify,
		'notesNotify'        => $notes_notify,
		'emailSuppressed'    => $email_suppressed,
	);
}

/**
 * Check whether site-wide WordPress Discussion and workspace switches allow email for a scope.
 *
 * Invitations ('invite') are governed by workspace email settings and never blocked by
 * WordPress core comment/note Discussion switches.
 *
 * @param string                    $scope 'comment' | 'note' | 'invite' | ''.
 * @param array<string, mixed>|null $site  Optional site settings array.
 */
function wp_mem_notifications_scope_email_enabled( string $scope = '', mixed $site = null ): bool {
	if ( ! is_array( $site ) ) {
		$site = wp_mem_notifications_site_settings();
	}

	if ( empty( $site['emailEnabled'] ) || ! empty( $site['emailSuppressed'] ) ) {
		return false;
	}

	$scope = sanitize_key( (string) $scope );
	if ( 'comment' === $scope ) {
		return ! empty( $site['commentsNotify'] );
	}
	if ( 'note' === $scope ) {
		return ! empty( $site['notesNotify'] );
	}

	return true;
}

/**
 * Compute default per-user notification preferences preserving existing delivery defaults.
 *
 * @param array<string, mixed>|null $site Optional site settings array.
 * @return array{mentions: array{inbox: bool, email: bool}, replies: array{inbox: bool, email: bool}}
 */
function wp_mem_notifications_defaults( mixed $site = null ): array {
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
function wp_mem_notifications_parse_legacy_option( mixed $value ): ?bool {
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
function wp_mem_notifications_get_preferences( int $user_id ): array {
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
 * Resolve a user's explicit page-owner notification subscription (new comments/notes on
 * pages they authored when they are not mentioned and not replying in the thread).
 *
 * Preserves legacy site-wide and per-user email opt-outs and inherits each saved 0.0.9
 * reply channel when an older stored option lacks that explicit pageOwner channel,
 * while keeping fresh-account defaults and the core 2x2 mentions/replies matrix separate.
 *
 * @param int $user_id WordPress user ID.
 * @return array{inbox: bool, email: bool}
 */
function wp_mem_notifications_get_page_owner_preferences( int $user_id ): array {
	$user_id = absint( $user_id );
	$prefs   = array(
		'inbox' => true,
		'email' => true,
	);

	if ( $user_id <= 0 || ! function_exists( 'get_user_option' ) ) {
		return $prefs;
	}

	$legacy_email = wp_mem_notifications_parse_legacy_option(
		get_user_option( WP_MEM_LEGACY_EMAIL_OPT_IN_OPTION, $user_id )
	);
	if ( false === $legacy_email ) {
		$prefs['email'] = false;
	}

	$legacy_reply = wp_mem_notifications_parse_legacy_option(
		get_user_option( WP_MEM_LEGACY_REPLY_EMAILS_OPTION, $user_id )
	);
	if ( false === $legacy_reply ) {
		$prefs['email'] = false;
	}

	$raw = get_user_option( WP_MEM_NOTIFICATION_PREFS_OPTION, $user_id );
	if ( is_array( $raw ) ) {
		foreach ( array( 'emailOptIn', 'email_opt_in', 'replyEmails', 'reply_emails' ) as $legacy_key ) {
			if ( array_key_exists( $legacy_key, $raw ) && is_bool( $raw[ $legacy_key ] ) && false === $raw[ $legacy_key ] ) {
				$prefs['email'] = false;
			}
		}
		if ( isset( $raw['replies'] ) && is_array( $raw['replies'] ) ) {
			foreach ( wp_mem_notifications_channels() as $channel ) {
				if ( array_key_exists( $channel, $raw['replies'] ) && is_bool( $raw['replies'][ $channel ] ) ) {
					$prefs[ $channel ] = $raw['replies'][ $channel ];
				}
			}
		}
		if ( isset( $raw['pageOwner'] ) && is_array( $raw['pageOwner'] ) ) {
			foreach ( wp_mem_notifications_channels() as $channel ) {
				if ( array_key_exists( $channel, $raw['pageOwner'] ) && is_bool( $raw['pageOwner'][ $channel ] ) ) {
					$prefs[ $channel ] = $raw['pageOwner'][ $channel ];
				}
			}
		}
	}

	return $prefs;
}

/**
 * Combine a user's explicit page-owner preference with site and WordPress Discussion settings.
 *
 * @param array{inbox: bool, email: bool} $page_owner Saved or defaulted page-owner preference.
 * @param array<string, mixed>|null       $site       Optional site settings array.
 * @return array{inbox: bool, email: bool, commentEmail: bool, noteEmail: bool}
 */
function wp_mem_notifications_effective_page_owner( array $page_owner, mixed $site = null ): array {
	if ( ! is_array( $site ) ) {
		$site = wp_mem_notifications_site_settings();
	}

	$site_email_active = ! empty( $site['emailEnabled'] ) && empty( $site['emailSuppressed'] );
	$comment_email     = ! empty( $page_owner['email'] ) && $site_email_active && ! empty( $site['commentsNotify'] );
	$note_email        = ! empty( $page_owner['email'] ) && $site_email_active && ! empty( $site['notesNotify'] );

	return array(
		'inbox'        => ! empty( $page_owner['inbox'] ),
		'email'        => $comment_email || $note_email,
		'commentEmail' => $comment_email,
		'noteEmail'    => $note_email,
	);
}

/**
 * Combine user preferences with site-level delivery switches to determine effective delivery.
 *
 * @param array<string, mixed>      $prefs User preference matrix.
 * @param array<string, mixed>|null $site  Optional site settings array.
 * @return array{mentions: array{inbox: bool, email: bool}, replies: array{inbox: bool, email: bool}}
 */
function wp_mem_notifications_effective_preferences( array $prefs, mixed $site = null ): array {
	if ( ! is_array( $site ) ) {
		$site = wp_mem_notifications_site_settings();
	}

	$site_email_active       = ! empty( $site['emailEnabled'] ) && empty( $site['emailSuppressed'] );
	$discussion_scope_active = ! empty( $site['commentsNotify'] ) || ! empty( $site['notesNotify'] );
	$site_reply_active       = ! empty( $site['replyEmailsEnabled'] );

	return array(
		'mentions' => array(
			'inbox' => ! empty( $prefs['mentions']['inbox'] ),
			'email' => ! empty( $prefs['mentions']['email'] ) && $site_email_active && $discussion_scope_active,
		),
		'replies'  => array(
			'inbox' => ! empty( $prefs['replies']['inbox'] ),
			'email' => ! empty( $prefs['replies']['email'] ) && $site_email_active && $discussion_scope_active && $site_reply_active,
		),
	);
}

/**
 * Build the API response payload for a user's notification preferences.
 *
 * @param int $user_id WordPress user ID.
 * @return array<string, mixed>
 */
function wp_mem_notifications_payload( int $user_id ): array {
	$user_id    = absint( $user_id );
	$site       = wp_mem_notifications_site_settings();
	$prefs      = wp_mem_notifications_get_preferences( $user_id );
	$page_owner = wp_mem_notifications_get_page_owner_preferences( $user_id );

	return array(
		'userId'      => $user_id,
		'siteId'      => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
		'preferences' => $prefs,
		'effective'   => wp_mem_notifications_effective_preferences( $prefs, $site ),
		'pageOwner'   => array(
			'inbox'     => $page_owner['inbox'],
			'email'     => $page_owner['email'],
			'effective' => wp_mem_notifications_effective_page_owner( $page_owner, $site ),
		),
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
function wp_mem_notifications_validate_update( mixed $input ): array|WP_Error {
	if ( ! is_array( $input ) || empty( $input ) || array_is_list( $input ) ) {
		return new WP_Error(
			'wp_mem_invalid_notification_preferences',
			__( 'Provide mentions, replies, or pageOwner notification preferences with boolean inbox or email values.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$allowed_events   = wp_mem_notifications_update_events();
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
function wp_mem_notifications_update_preferences( int $user_id, mixed $input ): array|WP_Error {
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

	$next              = wp_mem_notifications_get_preferences( $user_id );
	$next['pageOwner'] = wp_mem_notifications_get_page_owner_preferences( $user_id );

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
 * Check whether a user's preferences, site switches, and WordPress Discussion settings
 * allow delivery of a discussion kind on a specific channel ('inbox' or 'email').
 *
 * Invitation emails and non-discussion kinds are never blocked by discussion preferences.
 *
 * @param int    $user_id Recipient WordPress user ID.
 * @param string $kind    'mention' | 'reply' | 'page_author' | 'invite'.
 * @param string $channel 'inbox' | 'email'.
 * @param string $scope   Optional discussion scope ('comment' | 'note' | '').
 */
function wp_mem_notifications_allows( int $user_id, string $kind, string $channel, string $scope = '' ): bool {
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

	if ( 'pageOwner' === $event ) {
		$event_prefs = wp_mem_notifications_get_page_owner_preferences( $user_id );
	} else {
		$prefs       = wp_mem_notifications_get_preferences( $user_id );
		$event_prefs = $prefs[ $event ] ?? array();
	}

	if ( 'inbox' === $channel ) {
		return ! empty( $event_prefs['inbox'] );
	}

	if ( empty( $event_prefs['email'] ) ) {
		return false;
	}

	$site = wp_mem_notifications_site_settings();
	if ( 'replies' === $event && empty( $site['replyEmailsEnabled'] ) ) {
		return false;
	}

	$scope = sanitize_key( (string) $scope );
	if ( 'comment' === $scope && empty( $site['commentsNotify'] ) ) {
		return false;
	}
	if ( 'note' === $scope && empty( $site['notesNotify'] ) ) {
		return false;
	}

	return true;
}

/**
 * Resolve which discussion kind ('mention', 'reply', 'page_author', or null) should be
 * delivered on each channel for a recipient.
 *
 * - Real thread replies with mention overlap prefer 'mention' per channel and fall back to
 *   'reply' on any channel where mention is disabled and reply is enabled.
 * - Top-level mentions (is_reply === false) never fall back to 'reply' or 'page_author',
 *   so an explicit mention opt-out is never bypassed by an unrelated reply or author setting.
 * - Unmentioned, non-replying page authors use the explicit 'pageOwner' subscription.
 *
 * @param int                  $user_id    Recipient WordPress user ID.
 * @param bool                 $is_mention True if recipient was mentioned in the event.
 * @param bool                 $is_reply   True if recipient is a genuine thread reply participant.
 * @param array<string, mixed> $options    Optional context: ['scope' => 'comment'|'note', 'isPageAuthor' => bool].
 * @return array{inbox: string|null, email: string|null}
 */
function wp_mem_notifications_resolve_channels( int $user_id, bool $is_mention, bool $is_reply, mixed $options = array() ): array {
	$scope          = is_array( $options ) ? sanitize_key( (string) ( $options['scope'] ?? '' ) ) : '';
	$is_page_author = is_array( $options ) && ! empty( $options['isPageAuthor'] );

	if ( $is_mention || $is_reply ) {
		$inbox = null;
		if ( $is_mention && wp_mem_notifications_allows( $user_id, 'mention', 'inbox', $scope ) ) {
			$inbox = 'mention';
		} elseif ( $is_reply && wp_mem_notifications_allows( $user_id, 'reply', 'inbox', $scope ) ) {
			$inbox = 'reply';
		}

		$email = null;
		if ( $is_mention && wp_mem_notifications_allows( $user_id, 'mention', 'email', $scope ) ) {
			$email = 'mention';
		} elseif ( $is_reply && wp_mem_notifications_allows( $user_id, 'reply', 'email', $scope ) ) {
			$email = 'reply';
		}

		return array(
			'inbox' => $inbox,
			'email' => $email,
		);
	}

	if ( $is_page_author ) {
		return array(
			'inbox' => wp_mem_notifications_allows( $user_id, 'page_author', 'inbox', $scope ) ? 'page_author' : null,
			'email' => wp_mem_notifications_allows( $user_id, 'page_author', 'email', $scope ) ? 'page_author' : null,
		);
	}

	return array(
		'inbox' => null,
		'email' => null,
	);
}

/**
 * Reject extraneous query parameters (such as userId/account/site selectors) on self-only
 * notification preference REST routes.
 *
 * @param WP_REST_Request $request REST request.
 * @return true|WP_Error
 */
function wp_mem_notifications_reject_unexpected_query_params( WP_REST_Request $request ): bool|WP_Error {
	$query = $request->get_query_params();
	if ( ! is_array( $query ) || empty( $query ) ) {
		return true;
	}

	$allowed_transport = array( 'rest_route', '_locale', '_wpnonce', '_envelope', '_method', '_jsonp' );
	foreach ( array_keys( $query ) as $key ) {
		if ( ! in_array( (string) $key, $allowed_transport, true ) ) {
			return new WP_Error(
				'wp_mem_invalid_notification_preferences',
				__( 'Notification preferences are self-only and cannot target another user or site.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	return true;
}

/**
 * REST permission check: signed-in user with read capability (self-only).
 */
function wp_mem_notifications_rest_can_read(): bool|WP_Error {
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
 */
function wp_mem_notifications_rest_get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$query_check = wp_mem_notifications_reject_unexpected_query_params( $request );
	if ( is_wp_error( $query_check ) ) {
		return $query_check;
	}

	return rest_ensure_response( wp_mem_notifications_payload( get_current_user_id() ) );
}

/**
 * POST / PUT / PATCH /wp-mem/v1/notifications/preferences
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_notifications_rest_update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$query_check = wp_mem_notifications_reject_unexpected_query_params( $request );
	if ( is_wp_error( $query_check ) ) {
		return $query_check;
	}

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
 */
function wp_mem_notifications_register_routes(): void {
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
