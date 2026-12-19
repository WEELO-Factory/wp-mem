<?php
/**
 * Per-account signed-in device inspection and individual session revocation (#350).
 *
 * Builds on WordPress core's WP_Session_Tokens and session_tokens user meta.
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_SESSION_HANDLE_PATTERN' ) ) {
	define( 'WP_MEM_SESSION_HANDLE_PATTERN', '/^sess_[0-9a-f]{24}$/D' );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_sessions_register_routes' );
}

/**
 * Validate the format of an opaque, non-secret session handle.
 *
 * @param mixed $handle Candidate session handle.
 * @return bool
 */
function wp_mem_sessions_is_valid_handle( $handle ): bool {
	return is_string( $handle ) && 1 === preg_match( WP_MEM_SESSION_HANDLE_PATTERN, $handle );
}

/**
 * Derive a deterministic, non-secret per-user session handle from a stored verifier.
 *
 * Uses a keyed HMAC bound to the user ID so raw tokens and SHA-256 verifiers are
 * never exposed and handles from one account cannot match sessions on another.
 *
 * @param int         $user_id  WordPress user ID.
 * @param string      $verifier Stored SHA-256 token verifier.
 * @param string|null $secret   Optional HMAC secret override for isolated tests.
 * @return string
 */
function wp_mem_sessions_handle( int $user_id, string $verifier, ?string $secret = null ): string {
	if ( null === $secret || '' === $secret ) {
		$secret = wp_salt( 'auth' );
	}

	$digest = hash_hmac( 'sha256', 'wp-mem-session|' . $user_id . '|' . $verifier, $secret );
	return 'sess_' . substr( $digest, 0, 24 );
}

/**
 * Validate and sanitize an IP address string stored on a session record.
 *
 * @param mixed $ip Candidate IP address.
 * @return string Valid IP address or empty string.
 */
function wp_mem_sessions_sanitize_ip( $ip ): string {
	if ( ! is_string( $ip ) ) {
		return '';
	}
	$trimmed = trim( $ip );
	if ( '' === $trimmed ) {
		return '';
	}
	return false !== filter_var( $trimmed, FILTER_VALIDATE_IP ) ? $trimmed : '';
}

/**
 * Parse a browser user-agent string into safe, human-readable device fields.
 *
 * Never echoes raw user-agent text verbatim so unusual headers, HTML, control
 * characters, or token-like strings cannot leak into UI or API responses.
 *
 * @param mixed $user_agent Raw user-agent value from session metadata.
 * @return array{label: string, browser: string, platform: string, deviceType: string}
 */
function wp_mem_sessions_parse_device( $user_agent ): array {
	if ( ! is_string( $user_agent ) ) {
		return array(
			'label'      => 'Unknown device',
			'browser'    => 'Unknown',
			'platform'   => 'Unknown',
			'deviceType' => 'unknown',
		);
	}

	$clean = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $user_agent );
	$clean = is_string( $clean ) ? trim( preg_replace( '/\s+/', ' ', strip_tags( $clean ) ) ) : '';
	if ( '' === $clean ) {
		return array(
			'label'      => 'Unknown device',
			'browser'    => 'Unknown',
			'platform'   => 'Unknown',
			'deviceType' => 'unknown',
		);
	}

	$browser = 'Unknown';
	if ( preg_match( '/\b(?:Edg|EdgA|EdgiOS)\//i', $clean ) ) {
		$browser = 'Edge';
	} elseif ( preg_match( '/\b(?:OPR|Opera)\//i', $clean ) ) {
		$browser = 'Opera';
	} elseif ( preg_match( '/\b(?:Firefox|FxiOS)\//i', $clean ) ) {
		$browser = 'Firefox';
	} elseif ( preg_match( '/\b(?:Chrome|CriOS)\//i', $clean ) && ! preg_match( '/\bChromium\//i', $clean ) ) {
		$browser = 'Chrome';
	} elseif ( preg_match( '/\bChromium\//i', $clean ) ) {
		$browser = 'Chromium';
	} elseif ( preg_match( '/\bSafari\//i', $clean ) && ! preg_match( '/\b(?:Chrome|CriOS|Chromium|Edg|OPR|Firefox|FxiOS)\//i', $clean ) ) {
		$browser = 'Safari';
	}

	$platform    = 'Unknown';
	$device_type = 'unknown';
	if ( preg_match( '/\biPhone\b/i', $clean ) ) {
		$platform    = 'iPhone';
		$device_type = 'mobile';
	} elseif ( preg_match( '/\biPad\b/i', $clean ) ) {
		$platform    = 'iPad';
		$device_type = 'tablet';
	} elseif ( preg_match( '/\bAndroid\b/i', $clean ) ) {
		$platform    = 'Android';
		$device_type = preg_match( '/\bMobile\b/i', $clean ) ? 'mobile' : 'tablet';
	} elseif ( preg_match( '/\b(?:Macintosh|Mac OS X)\b/i', $clean ) ) {
		$platform    = 'macOS';
		$device_type = 'desktop';
	} elseif ( preg_match( '/\bCrOS\b/i', $clean ) ) {
		$platform    = 'ChromeOS';
		$device_type = 'desktop';
	} elseif ( preg_match( '/\bWindows\b/i', $clean ) ) {
		$platform    = 'Windows';
		$device_type = 'desktop';
	} elseif ( preg_match( '/\b(?:Linux|X11)\b/i', $clean ) ) {
		$platform    = 'Linux';
		$device_type = 'desktop';
	}

	if ( 'Unknown' !== $browser && 'Unknown' !== $platform ) {
		return array(
			'label'      => $browser . ' on ' . $platform,
			'browser'    => $browser,
			'platform'   => $platform,
			'deviceType' => $device_type,
		);
	}

	if ( 'Unknown' !== $browser ) {
		return array(
			'label'      => $browser,
			'browser'    => $browser,
			'platform'   => 'Unknown',
			'deviceType' => $device_type,
		);
	}

	if ( 'Unknown' !== $platform ) {
		return array(
			'label'      => 'Browser on ' . $platform,
			'browser'    => 'Unknown',
			'platform'   => $platform,
			'deviceType' => $device_type,
		);
	}

	// Unusual non-browser agents (e.g. curl/8.7.1, CustomSyncClient/2.0): accept only a
	// short product token with optional dotted numeric version and reject token-like strings.
	if ( preg_match( '/^([A-Za-z][A-Za-z0-9._-]{1,23})(?:\/([0-9]+(?:\.[0-9]+){0,2}))?(?:\s|$)/', $clean, $matches ) ) {
		$product = $matches[1];
		$version = $matches[2] ?? '';
		$is_hex_like = 1 === preg_match( '/^[0-9a-f]{16,}$/i', $product );
		if ( ! $is_hex_like && 'Mozilla' !== $product ) {
			$label = '' !== $version ? $product . ' ' . $version : $product;
			return array(
				'label'      => $label,
				'browser'    => $product,
				'platform'   => 'Unknown',
				'deviceType' => 'unknown',
			);
		}
	}

	return array(
		'label'      => 'Unknown device',
		'browser'    => 'Unknown',
		'platform'   => 'Unknown',
		'deviceType' => 'unknown',
	);
}

/**
 * Filter raw WordPress session_tokens meta down to active sessions only.
 *
 * Matches WP_User_Meta_Session_Tokens::get_sessions() and WP_Session_Tokens::is_still_valid().
 *
 * @param array    $raw_sessions Associative array keyed by verifier hash.
 * @param int|null $now          Optional Unix timestamp override for tests.
 * @return array<string, array<string, mixed>>
 */
function wp_mem_sessions_filter_active( array $raw_sessions, ?int $now = null ): array {
	$now    = $now ?? time();
	$active = array();

	foreach ( $raw_sessions as $verifier => $entry ) {
		if ( ! is_string( $verifier ) || '' === $verifier ) {
			continue;
		}
		if ( is_int( $entry ) ) {
			$entry = array( 'expiration' => $entry );
		}
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$expiration = isset( $entry['expiration'] ) && is_numeric( $entry['expiration'] )
			? (int) $entry['expiration']
			: 0;
		if ( $expiration < $now ) {
			continue;
		}
		$entry['expiration'] = $expiration;
		$active[ $verifier ] = $entry;
	}

	return $active;
}

/**
 * Build a redacted, sorted snapshot of active sessions for one user.
 *
 * @param int         $user_id              Owner WordPress user ID.
 * @param array       $raw_sessions         Raw session_tokens map keyed by verifier.
 * @param string      $current_token        Raw session token from the current browser cookie, if any.
 * @param int|null    $now                  Optional Unix timestamp for deterministic testing.
 * @param string|null $secret               Optional HMAC secret for deterministic testing.
 * @param bool        $current_cookie_valid Whether the browser cookie was validated for $user_id.
 * @return array<string, mixed>
 */
function wp_mem_sessions_build_list(
	int $user_id,
	array $raw_sessions,
	string $current_token = '',
	?int $now = null,
	?string $secret = null,
	bool $current_cookie_valid = true
): array {
	$now              = $now ?? time();
	$active           = wp_mem_sessions_filter_active( $raw_sessions, $now );
	$current_verifier = ( $current_cookie_valid && '' !== $current_token )
		? hash( 'sha256', $current_token )
		: '';

	$sessions           = array();
	$current_session_id = null;

	foreach ( $active as $verifier => $entry ) {
		$handle     = wp_mem_sessions_handle( $user_id, $verifier, $secret );
		$is_current = ( '' !== $current_verifier && hash_equals( $verifier, $current_verifier ) );
		if ( $is_current ) {
			$current_session_id = $handle;
		}

		$device     = wp_mem_sessions_parse_device( $entry['ua'] ?? '' );
		$login      = ( isset( $entry['login'] ) && is_numeric( $entry['login'] ) && (int) $entry['login'] > 0 )
			? (int) $entry['login']
			: 0;
		$expiration = (int) $entry['expiration'];

		$sessions[] = array(
			'id'               => $handle,
			'isCurrent'        => $is_current,
			'deviceLabel'      => $device['label'],
			'browser'          => $device['browser'],
			'platform'         => $device['platform'],
			'deviceType'       => $device['deviceType'],
			'ip'               => wp_mem_sessions_sanitize_ip( $entry['ip'] ?? '' ),
			'loginAt'          => $login > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $login ) : null,
			'loginTimestamp'   => $login,
			'expiresAt'        => gmdate( 'Y-m-d\TH:i:s\Z', $expiration ),
			'expiresTimestamp' => $expiration,
		);
	}

	usort(
		$sessions,
		static function ( array $a, array $b ): int {
			if ( $a['isCurrent'] !== $b['isCurrent'] ) {
				return $a['isCurrent'] ? -1 : 1;
			}
			if ( $a['loginTimestamp'] !== $b['loginTimestamp'] ) {
				return $b['loginTimestamp'] <=> $a['loginTimestamp'];
			}
			if ( $a['expiresTimestamp'] !== $b['expiresTimestamp'] ) {
				return $b['expiresTimestamp'] <=> $a['expiresTimestamp'];
			}
			return strcmp( $a['id'], $b['id'] );
		}
	);

	$has_current = null !== $current_session_id;
	$total_count = count( $sessions );
	$other_count = $has_current ? max( 0, $total_count - 1 ) : $total_count;

	if ( $has_current ) {
		if ( $other_count > 0 ) {
			$message = sprintf(
				'%d active sessions found, including this browser.',
				$total_count
			);
		} else {
			$message = 'You are only signed in on this browser.';
		}
	} elseif ( $total_count > 0 ) {
		$message = sprintf(
			'No active browser session is attached to this request. Showing %d active browser %s for your account.',
			$total_count,
			1 === $total_count ? 'session' : 'sessions'
		);
	} else {
		$message = 'No active browser sessions for this account.';
	}

	return array(
		'callerContext'     => $has_current ? 'browser' : 'non-browser',
		'hasCurrentSession' => $has_current,
		'currentSessionId'  => $current_session_id,
		'totalCount'        => $total_count,
		'otherCount'        => $other_count,
		'canRevokeOthers'   => $has_current && $other_count > 0,
		'sessions'          => $sessions,
		'message'           => $message,
	);
}

/**
 * Pure state transition for revoking a single session handle belonging to $user_id.
 *
 * Stale or foreign valid-format handles produce a safe no-op without mutating any
 * active session. Malformed handles are rejected with HTTP 400.
 *
 * @param int         $user_id              Owner WordPress user ID.
 * @param array       $raw_sessions         Raw session_tokens map keyed by verifier.
 * @param mixed       $session_id           Requested non-secret session handle.
 * @param string      $current_token        Current browser session token, if any.
 * @param int|null    $now                  Optional Unix timestamp override.
 * @param string|null $secret               Optional HMAC secret override.
 * @param bool        $current_cookie_valid Whether the browser cookie was validated for $user_id.
 * @return array<string, mixed>
 */
function wp_mem_sessions_apply_revoke(
	int $user_id,
	array $raw_sessions,
	$session_id,
	string $current_token = '',
	?int $now = null,
	?string $secret = null,
	bool $current_cookie_valid = true
): array {
	if ( ! wp_mem_sessions_is_valid_handle( $session_id ) ) {
		return array(
			'ok'         => false,
			'errorCode'  => 'wp_mem_invalid_session_handle',
			'httpStatus' => 400,
			'message'    => 'Provide a valid session handle from your active session list.',
		);
	}

	$now              = $now ?? time();
	$active           = wp_mem_sessions_filter_active( $raw_sessions, $now );
	$current_verifier = ( $current_cookie_valid && '' !== $current_token )
		? hash( 'sha256', $current_token )
		: '';

	$matched_verifier = null;
	$matched_label    = 'Unknown device';

	foreach ( $active as $verifier => $entry ) {
		$candidate = wp_mem_sessions_handle( $user_id, $verifier, $secret );
		if ( hash_equals( $candidate, $session_id ) ) {
			$matched_verifier = $verifier;
			$matched_label    = wp_mem_sessions_parse_device( $entry['ua'] ?? '' )['label'];
			break;
		}
	}

	if ( null === $matched_verifier ) {
		$snapshot = wp_mem_sessions_build_list( $user_id, $active, $current_token, $now, $secret, $current_cookie_valid );
		return array(
			'ok'                  => true,
			'changed'             => false,
			'matchedVerifier'     => null,
			'currentSessionEnded' => false,
			'nextSessions'        => $active,
			'response'            => array_merge(
				$snapshot,
				array(
					'action'              => 'revoke_session',
					'status'              => 'noop',
					'sessionId'           => $session_id,
					'revoked'             => false,
					'revokedCount'        => 0,
					'currentSessionEnded' => false,
					'message'             => 'That session has already ended or is no longer active. No other sessions were changed.',
				)
			),
		);
	}

	$current_ended = ( '' !== $current_verifier && hash_equals( $matched_verifier, $current_verifier ) );
	$next          = $active;
	unset( $next[ $matched_verifier ] );

	$snapshot = wp_mem_sessions_build_list(
		$user_id,
		$next,
		$current_ended ? '' : $current_token,
		$now,
		$secret,
		$current_ended ? false : $current_cookie_valid
	);

	if ( $current_ended ) {
		$message = sprintf(
			'Ended this browser session (%s). Sign in again to continue on this device.',
			$matched_label
		);
	} else {
		$message = sprintf(
			'Ended session for %s. Your other signed-in sessions remain active.',
			$matched_label
		);
	}

	return array(
		'ok'                  => true,
		'changed'             => true,
		'matchedVerifier'     => $matched_verifier,
		'currentSessionEnded' => $current_ended,
		'nextSessions'        => $next,
		'response'            => array_merge(
			$snapshot,
			array(
				'action'              => 'revoke_session',
				'status'              => 'revoked',
				'sessionId'           => $session_id,
				'revoked'             => true,
				'revokedCount'        => 1,
				'currentSessionEnded' => $current_ended,
				'message'             => $message,
			)
		),
	);
}

/**
 * Pure state transition for ending all other active sessions for $user_id.
 *
 * When a browser session is active and no keepSessionId is provided, preserves the
 * current browser session (matching core's Log Out Everywhere Else). Non-browser
 * callers must supply an active keepSessionId; calling without a browser session and
 * without keepSessionId is rejected with HTTP 409 so sessions are never silently wiped.
 *
 * @param int         $user_id              Owner WordPress user ID.
 * @param array       $raw_sessions         Raw session_tokens map keyed by verifier.
 * @param string      $current_token        Current browser session token, if any.
 * @param mixed       $keep_session_id      Optional handle of the session to keep.
 * @param int|null    $now                  Optional Unix timestamp override.
 * @param string|null $secret               Optional HMAC secret override.
 * @param bool        $current_cookie_valid Whether the browser cookie was validated for $user_id.
 * @return array<string, mixed>
 */
function wp_mem_sessions_apply_revoke_others(
	int $user_id,
	array $raw_sessions,
	string $current_token = '',
	$keep_session_id = null,
	?int $now = null,
	?string $secret = null,
	bool $current_cookie_valid = true
): array {
	$now              = $now ?? time();
	$active           = wp_mem_sessions_filter_active( $raw_sessions, $now );
	$current_verifier = ( $current_cookie_valid && '' !== $current_token )
		? hash( 'sha256', $current_token )
		: '';
	$has_current      = ( '' !== $current_verifier && isset( $active[ $current_verifier ] ) );

	$has_explicit_keep = ( null !== $keep_session_id && '' !== $keep_session_id );
	$keep_verifier     = null;
	$keep_handle       = null;
	$keep_label        = 'Unknown device';
	$used_current      = false;

	if ( $has_explicit_keep ) {
		if ( ! wp_mem_sessions_is_valid_handle( $keep_session_id ) ) {
			return array(
				'ok'         => false,
				'errorCode'  => 'wp_mem_invalid_session_handle',
				'httpStatus' => 400,
				'message'    => 'Provide a valid session handle for keepSessionId.',
			);
		}

		foreach ( $active as $verifier => $entry ) {
			$candidate = wp_mem_sessions_handle( $user_id, $verifier, $secret );
			if ( hash_equals( $candidate, $keep_session_id ) ) {
				$keep_verifier = $verifier;
				$keep_handle   = $candidate;
				$keep_label    = wp_mem_sessions_parse_device( $entry['ua'] ?? '' )['label'];
				break;
			}
		}

		if ( null === $keep_verifier ) {
			return array(
				'ok'         => false,
				'errorCode'  => 'wp_mem_session_not_found',
				'httpStatus' => 409,
				'message'    => 'The selected session to keep is not active for your account. No sessions were ended.',
			);
		}

		$used_current = ( $has_current && hash_equals( $keep_verifier, $current_verifier ) );
	} else {
		if ( ! $has_current ) {
			return array(
				'ok'         => false,
				'errorCode'  => 'wp_mem_no_browser_session',
				'httpStatus' => 409,
				'message'    => 'This request has no active browser session, so other sessions cannot be identified automatically. Pass keepSessionId to keep one active session, or revoke an individual session by handle.',
			);
		}

		$keep_verifier = $current_verifier;
		$keep_handle   = wp_mem_sessions_handle( $user_id, $keep_verifier, $secret );
		$keep_label    = wp_mem_sessions_parse_device( $active[ $keep_verifier ]['ua'] ?? '' )['label'];
		$used_current  = true;
	}

	$revoked_count = max( 0, count( $active ) - 1 );
	$current_ended = ( $has_current && ! hash_equals( $keep_verifier, $current_verifier ) );

	if ( 0 === $revoked_count ) {
		$snapshot = wp_mem_sessions_build_list( $user_id, $active, $current_token, $now, $secret, $current_cookie_valid );
		return array(
			'ok'                        => true,
			'changed'                   => false,
			'usedCurrentBrowserSession' => $used_current,
			'currentSessionEnded'       => false,
			'nextSessions'              => $active,
			'response'                  => array_merge(
				$snapshot,
				array(
					'action'              => 'revoke_other_sessions',
					'status'              => 'noop',
					'keptSessionId'       => $keep_handle,
					'revoked'             => false,
					'revokedCount'        => 0,
					'currentSessionEnded' => false,
					'message'             => $used_current
						? 'No other active sessions to end. This browser remains signed in.'
						: sprintf( 'No other active sessions to end. %s remains signed in.', $keep_label ),
				)
			),
		);
	}

	$next     = array( $keep_verifier => $active[ $keep_verifier ] );
	$snapshot = wp_mem_sessions_build_list(
		$user_id,
		$next,
		$current_ended ? '' : $current_token,
		$now,
		$secret,
		$current_ended ? false : $current_cookie_valid
	);

	$plural  = 1 === $revoked_count ? 'session' : 'sessions';
	$message = $used_current
		? sprintf( 'Ended %d other %s. This browser remains signed in.', $revoked_count, $plural )
		: sprintf( 'Ended %d other %s while keeping %s active.', $revoked_count, $plural, $keep_label );

	return array(
		'ok'                        => true,
		'changed'                   => true,
		'usedCurrentBrowserSession' => $used_current,
		'currentSessionEnded'       => $current_ended,
		'nextSessions'              => $next,
		'response'                  => array_merge(
			$snapshot,
			array(
				'action'              => 'revoke_other_sessions',
				'status'              => 'revoked',
				'keptSessionId'       => $keep_handle,
				'revoked'             => true,
				'revokedCount'        => $revoked_count,
				'currentSessionEnded' => $current_ended,
				'message'             => $message,
			)
		),
	);
}

/**
 * Shared permission check for session management UI, REST routes, and abilities.
 *
 * Strictly scoped to the authenticated caller's own account.
 *
 * @return bool
 */
function wp_mem_sessions_can_manage_own_sessions(): bool {
	return function_exists( 'is_user_logged_in' )
		&& function_exists( 'current_user_can' )
		&& is_user_logged_in()
		&& current_user_can( 'read' )
		&& (int) get_current_user_id() > 0;
}

/**
 * REST permission callback for own-account session management.
 *
 * @return bool|WP_Error
 */
function wp_mem_sessions_rest_can_manage() {
	if ( ! wp_mem_sessions_can_manage_own_sessions() ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to manage your active sessions.', 'wp-mem' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}
	return true;
}

/**
 * Resolve and validate the current request's browser session token for $user_id.
 *
 * Returns valid=false for non-browser callers (no auth cookie) or when a cookie
 * does not verify for the authenticated user.
 *
 * @param int $user_id Authenticated user ID.
 * @return array{token: string, valid: bool}
 */
function wp_mem_sessions_current_browser_token( int $user_id ): array {
	if ( $user_id <= 0 || ! function_exists( 'wp_get_session_token' ) ) {
		return array( 'token' => '', 'valid' => false );
	}

	$token = (string) wp_get_session_token();
	if ( '' === $token ) {
		return array( 'token' => '', 'valid' => false );
	}

	if ( function_exists( 'wp_validate_auth_cookie' ) ) {
		$cookie_user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $cookie_user_id !== $user_id ) {
			return array( 'token' => '', 'valid' => false );
		}
	}

	if ( class_exists( 'WP_Session_Tokens' ) ) {
		$manager = WP_Session_Tokens::get_instance( $user_id );
		if ( ! $manager->verify( $token ) ) {
			return array( 'token' => '', 'valid' => false );
		}
	}

	return array( 'token' => $token, 'valid' => true );
}

/**
 * Load raw verifier-keyed session records from WordPress core's session manager.
 *
 * @param int $user_id Authenticated user ID.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sessions_load_raw( int $user_id ) {
	if ( $user_id <= 0 ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to manage your active sessions.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}

	$manager = WP_Session_Tokens::get_instance( $user_id );
	if ( ! ( $manager instanceof WP_User_Meta_Session_Tokens ) ) {
		return new WP_Error(
			'wp_mem_unsupported_session_manager',
			__( 'Individual session management requires WordPress user-meta session storage.', 'wp-mem' ),
			array( 'status' => 501 )
		);
	}

	$stored = get_user_meta( $user_id, 'session_tokens', true );
	return is_array( $stored ) ? $stored : array();
}

/**
 * Commit a revocation only while the original session list still matches.
 *
 * Core's destroy methods don't report write failures. Use the same user meta
 * with a previous-value check so a simultaneous logout cannot be undone.
 * Keep an empty list after the final logout to make that write conditional too.
 *
 * @return array|WP_Error
 */
function wp_mem_sessions_commit_change( int $user_id, array $raw, array $result ) {
	if ( empty( $result['ok'] ) ) {
		return new WP_Error( $result['errorCode'], $result['message'], array( 'status' => $result['httpStatus'] ) );
	}
	if ( empty( $result['changed'] ) ) {
		return $result['response'];
	}

	// update_user_meta() falls back to adding a row, even with a previous
	// value, if a concurrent logout has removed the entire row. Block that
	// fallback for this account and key only during the conditional update.
	$prevent_insert = static fn( $check, $id, $key ) => $user_id === $id && 'session_tokens' === $key ? false : $check;
	add_filter( 'add_user_metadata', $prevent_insert, 10, 3 );
	try {
		$saved = update_user_meta( $user_id, 'session_tokens', wp_slash( $result['nextSessions'] ), $raw );
	} finally {
		remove_filter( 'add_user_metadata', $prevent_insert );
	}

	wp_cache_delete( $user_id, 'user_meta' );
	$stored = get_user_meta( $user_id, 'session_tokens', true );
	if ( ! $saved || $stored !== $result['nextSessions'] ) {
		if ( $stored !== $raw ) {
			return new WP_Error( 'wp_mem_sessions_changed', __( 'The session list changed. Refresh it and try again.', 'wp-mem' ), array( 'status' => 409 ) );
		}
		return new WP_Error( 'wp_mem_session_write_failed', __( 'WordPress could not save the session change. Try again.', 'wp-mem' ), array( 'status' => 500 ) );
	}
	if ( ! empty( $result['currentSessionEnded'] ) ) {
		wp_mem_sessions_clear_browser_cookies();
	}
	return $result['response'];
}

/**
 * Clear auth cookies for an HTTP browser request whose current session just ended.
 *
 * @return void
 */
function wp_mem_sessions_clear_browser_cookies(): void {
	if ( 'cli' !== PHP_SAPI && ! headers_sent() && function_exists( 'wp_clear_auth_cookie' ) ) {
		wp_clear_auth_cookie();
	}
}

/**
 * List active sessions for the authenticated user.
 *
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sessions_list_for_current_user() {
	if ( ! wp_mem_sessions_can_manage_own_sessions() ) {
		return wp_mem_sessions_rest_can_manage();
	}

	$user_id = (int) get_current_user_id();
	$raw     = wp_mem_sessions_load_raw( $user_id );
	if ( is_wp_error( $raw ) ) {
		return $raw;
	}

	$current = wp_mem_sessions_current_browser_token( $user_id );
	return wp_mem_sessions_build_list( $user_id, $raw, $current['token'], null, null, $current['valid'] );
}

/**
 * Revoke a single active session belonging to the authenticated user.
 *
 * @param mixed $session_id Non-secret session handle.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sessions_revoke_for_current_user( $session_id ) {
	if ( ! wp_mem_sessions_can_manage_own_sessions() ) {
		return wp_mem_sessions_rest_can_manage();
	}

	$user_id = (int) get_current_user_id();
	$raw     = wp_mem_sessions_load_raw( $user_id );
	if ( is_wp_error( $raw ) ) {
		return $raw;
	}

	$current = wp_mem_sessions_current_browser_token( $user_id );
	$result  = wp_mem_sessions_apply_revoke( $user_id, $raw, $session_id, $current['token'], null, null, $current['valid'] );

	return wp_mem_sessions_commit_change( $user_id, $raw, $result );
}

/**
 * Revoke all other active sessions belonging to the authenticated user.
 *
 * @param mixed $keep_session_id Optional non-secret handle to keep.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sessions_revoke_others_for_current_user( $keep_session_id = null ) {
	if ( ! wp_mem_sessions_can_manage_own_sessions() ) {
		return wp_mem_sessions_rest_can_manage();
	}

	$user_id = (int) get_current_user_id();
	$raw     = wp_mem_sessions_load_raw( $user_id );
	if ( is_wp_error( $raw ) ) {
		return $raw;
	}

	$current = wp_mem_sessions_current_browser_token( $user_id );
	$result  = wp_mem_sessions_apply_revoke_others(
		$user_id,
		$raw,
		$current['token'],
		$keep_session_id,
		null,
		null,
		$current['valid']
	);

	return wp_mem_sessions_commit_change( $user_id, $raw, $result );
}

/**
 * Register own-account session management REST routes under /wp-mem/v1.
 *
 * @return void
 */
function wp_mem_sessions_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/sessions',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_sessions_rest_list',
			'permission_callback' => 'wp_mem_sessions_rest_can_manage',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/sessions/revoke',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sessions_rest_revoke',
			'permission_callback' => 'wp_mem_sessions_rest_can_manage',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/sessions/revoke-others',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sessions_rest_revoke_others',
			'permission_callback' => 'wp_mem_sessions_rest_can_manage',
		)
	);
}

/**
 * REST handler for GET /wp-mem/v1/sessions.
 *
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_sessions_rest_list() {
	$result = wp_mem_sessions_list_for_current_user();
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

/**
 * REST handler for POST /wp-mem/v1/sessions/revoke.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_sessions_rest_revoke( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}
	$session_id = $params['sessionId'] ?? null;
	$result     = wp_mem_sessions_revoke_for_current_user( $session_id );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

/**
 * REST handler for POST /wp-mem/v1/sessions/revoke-others.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_sessions_rest_revoke_others( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}
	$keep_session_id = array_key_exists( 'keepSessionId', $params ) ? $params['keepSessionId'] : null;
	$result          = wp_mem_sessions_revoke_others_for_current_user( $keep_session_id );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}
