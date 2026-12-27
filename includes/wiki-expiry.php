<?php
/**
 * Verification expiry deadlines and deduplicated owner reminders (#499, #38).
 *
 * Extends WP_Mem_Feature_38_Wiki with optional future expiry deadlines on verified
 * pages, site-timezone formatting, read-side effective "Needs review" status even
 * when WP-Cron is late, WP-Cron reminder scheduling, delivery-time resolution of
 * the credited WordPress post_author with access and #351 pageOwner preference
 * checks, deduplication, and cleanup of obsolete reminders.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_WIKI_META_EXPIRES_AT' ) ) {
	define( 'WP_MEM_WIKI_META_EXPIRES_AT', '_wp_mem_wiki_review_expires_at' );
}

if ( ! defined( 'WP_MEM_WIKI_META_REVIEW_TOKEN' ) ) {
	define( 'WP_MEM_WIKI_META_REVIEW_TOKEN', '_wp_mem_wiki_review_token' );
}

if ( ! defined( 'WP_MEM_WIKI_META_REMINDER_SENT_TOKEN' ) ) {
	define( 'WP_MEM_WIKI_META_REMINDER_SENT_TOKEN', '_wp_mem_wiki_reminder_sent_token' );
}

if ( ! defined( 'WP_MEM_WIKI_META_REMINDER_SENT_AT' ) ) {
	define( 'WP_MEM_WIKI_META_REMINDER_SENT_AT', '_wp_mem_wiki_reminder_sent_at' );
}

if ( ! defined( 'WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID' ) ) {
	define( 'WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID', '_wp_mem_wiki_reminder_recipient_id' );
}

if ( ! defined( 'WP_MEM_WIKI_EXPIRY_CRON_HOOK' ) ) {
	define( 'WP_MEM_WIKI_EXPIRY_CRON_HOOK', 'wp_mem_wiki_verification_expiry' );
}

/**
 * Return the current Unix timestamp for verification expiry evaluation.
 *
 * Filterable via `wp_mem_wiki_expiry_now` for deterministic clock tests.
 *
 * @return int
 */
function wp_mem_wiki_expiry_now() {
	$now = time();
	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'wp_mem_wiki_expiry_now', $now );
		if ( is_int( $filtered ) || ( is_string( $filtered ) && preg_match( '/^-?\d+$/', $filtered ) ) ) {
			return (int) $filtered;
		}
	}
	return $now;
}

/**
 * Return the WordPress site's DateTimeZone instance (falls back to UTC).
 *
 * @return DateTimeZone
 */
function wp_mem_wiki_expiry_timezone() {
	if ( function_exists( 'wp_timezone' ) ) {
		$tz = wp_timezone();
		if ( $tz instanceof DateTimeZone ) {
			return $tz;
		}
	}
	return new DateTimeZone( 'UTC' );
}

/**
 * Return a concise human-readable label for the site's time zone.
 *
 * @return string
 */
function wp_mem_wiki_expiry_timezone_label() {
	if ( function_exists( 'wp_timezone_string' ) ) {
		$label = trim( (string) wp_timezone_string() );
		if ( '' !== $label && '+00:00' !== $label && '-00:00' !== $label ) {
			return $label;
		}
	}

	$name = wp_mem_wiki_expiry_timezone()->getName();
	if ( '' === $name || '+00:00' === $name || '-00:00' === $name ) {
		return 'UTC';
	}
	return $name;
}

/**
 * Validate calendar date and clock components strictly (no date rollover like Feb 30).
 *
 * @param int $year   4-digit year.
 * @param int $month  Month 1..12.
 * @param int $day    Day 1..31.
 * @param int $hour   Hour 0..23.
 * @param int $minute Minute 0..59.
 * @param int $second Second 0..59.
 * @return bool
 */
function wp_mem_wiki_expiry_is_valid_parts( $year, $month, $day, $hour, $minute, $second ) {
	if ( $year < 1970 || $year > 9999 ) {
		return false;
	}
	if ( ! checkdate( $month, $day, $year ) ) {
		return false;
	}
	return $hour >= 0 && $hour <= 23
		&& $minute >= 0 && $minute <= 59
		&& $second >= 0 && $second <= 59;
}

/**
 * Parse a canonical stored UTC ISO 8601 expiry timestamp into Unix seconds.
 *
 * @param mixed $value Raw stored meta value.
 * @return int|null Unix timestamp or null when empty/invalid.
 */
function wp_mem_wiki_expiry_parse_stored_iso( $value ) {
	if ( ! is_string( $value ) ) {
		return null;
	}
	$trimmed = trim( $value );
	if ( '' === $trimmed ) {
		return null;
	}
	// Accept canonical UTC ISO 8601 (MySQL) and UTC Y-m-d H:i:s (normalized by WordPress SQLite driver).
	if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})Z?$/', $trimmed, $m ) ) {
		return null;
	}
	if ( ! wp_mem_wiki_expiry_is_valid_parts( (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6] ) ) {
		return null;
	}

	$normalized = sprintf( '%04d-%02d-%02d %02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6] );
	$dt         = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $normalized, new DateTimeZone( 'UTC' ) );
	if ( ! ( $dt instanceof DateTimeImmutable ) ) {
		return null;
	}
	return $dt->getTimestamp();
}

/**
 * Sanitize stored expiry post meta to canonical UTC ISO 8601 (`Y-m-d\TH:i:s\Z`) or empty string.
 *
 * @param mixed $value Raw meta value.
 * @return string
 */
function wp_mem_wiki_expiry_sanitize_meta( $value ) {
	$ts = wp_mem_wiki_expiry_parse_stored_iso( $value );
	return null !== $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : '';
}

/**
 * Parse and validate a user- or agent-supplied future expiry deadline.
 *
 * Accepted forms:
 * - null or empty string: indefinite (returns null)
 * - ISO 8601 with `Z` or `±HH:MM` / `±HHMM` offset: e.g. `2026-09-01T14:30:00Z`
 * - Site-local datetime: `YYYY-MM-DDTHH:MM`, `YYYY-MM-DDTHH:MM:SS`, `YYYY-MM-DD HH:MM`, `YYYY-MM-DD HH:MM:SS`
 * - Site-local date: `YYYY-MM-DD` (interpreted as `00:00:00` in the site's time zone)
 *
 * Rejects non-strings, malformed values, invalid calendar dates, and timestamps <= now.
 *
 * @param mixed    $raw Raw input value.
 * @param int|null $now Optional controlled Unix timestamp (defaults to wp_mem_wiki_expiry_now()).
 * @return array{iso: string, timestamp: int}|null|WP_Error
 */
function wp_mem_wiki_expiry_parse_deadline( $raw, $now = null ) {
	if ( null === $raw ) {
		return null;
	}

	if ( ! is_string( $raw ) ) {
		return new WP_Error(
			'invalid_expiry',
			__( 'Verification expiry must be a valid future date or empty for no expiry.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$trimmed = trim( $raw );
	if ( '' === $trimmed ) {
		return null;
	}

	$site_tz   = wp_mem_wiki_expiry_timezone();
	$timestamp = null;

	if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?(Z|[+-]\d{2}:?\d{2})$/', $trimmed, $m ) ) {
		$year   = (int) $m[1];
		$month  = (int) $m[2];
		$day    = (int) $m[3];
		$hour   = (int) $m[4];
		$minute = (int) $m[5];
		$second = '' !== $m[6] ? (int) $m[6] : 0;
		$tz_raw = $m[7];

		if ( ! wp_mem_wiki_expiry_is_valid_parts( $year, $month, $day, $hour, $minute, $second ) ) {
			return new WP_Error(
				'invalid_expiry',
				__( 'Verification expiry is not a valid calendar date and time.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( 'Z' !== $tz_raw ) {
			$offset_digits = str_replace( ':', '', substr( $tz_raw, 1 ) );
			$off_hour      = (int) substr( $offset_digits, 0, 2 );
			$off_min       = (int) substr( $offset_digits, 2, 2 );
			if ( $off_hour > 14 || $off_min > 59 || ( 14 === $off_hour && $off_min > 0 ) ) {
				return new WP_Error(
					'invalid_expiry',
					__( 'Verification expiry has an invalid time zone offset.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$tz_raw = $tz_raw[0] . substr( $offset_digits, 0, 2 ) . ':' . substr( $offset_digits, 2, 2 );
		}

		try {
			$tz         = new DateTimeZone( 'Z' === $tz_raw ? 'UTC' : $tz_raw );
			$normalized = sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second );
			$dt         = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $normalized, $tz );
			if ( $dt instanceof DateTimeImmutable ) {
				$timestamp = $dt->getTimestamp();
			}
		} catch ( Exception $e ) {
			$timestamp = null;
		}
	} elseif ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $trimmed, $m ) ) {
		$year   = (int) $m[1];
		$month  = (int) $m[2];
		$day    = (int) $m[3];
		$hour   = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0;
		$minute = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : 0;
		$second = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;

		if ( ! wp_mem_wiki_expiry_is_valid_parts( $year, $month, $day, $hour, $minute, $second ) ) {
			return new WP_Error(
				'invalid_expiry',
				__( 'Verification expiry is not a valid calendar date and time.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$normalized = sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second );
		$dt         = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $normalized, $site_tz );
		if ( $dt instanceof DateTimeImmutable ) {
			// PHP moves a skipped local time forward across a daylight saving gap.
			if ( $dt->format( 'Y-m-d H:i:s' ) !== $normalized ) {
				return new WP_Error(
					'invalid_expiry',
					__( 'That time does not exist in the site time zone. Choose another verification deadline.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$timestamp = $dt->getTimestamp();
		}
	}

	if ( null === $timestamp ) {
		return new WP_Error(
			'invalid_expiry',
			__( 'Verification expiry must be an ISO 8601 timestamp or YYYY-MM-DD date.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$reference_now = null !== $now ? (int) $now : wp_mem_wiki_expiry_now();
	if ( $timestamp <= $reference_now ) {
		return new WP_Error(
			'past_expiry',
			__( 'Verification expiry must be in the future.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	return array(
		'iso'       => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
		'timestamp' => $timestamp,
	);
}

/**
 * Format a UTC ISO 8601 deadline in the WordPress site's configured time zone.
 *
 * @param string|null $iso Canonical UTC ISO 8601 timestamp.
 * @return string|null
 */
function wp_mem_wiki_expiry_format_local( $iso ) {
	$ts = wp_mem_wiki_expiry_parse_stored_iso( $iso );
	if ( null === $ts ) {
		return null;
	}

	$tz          = wp_mem_wiki_expiry_timezone();
	$tz_label    = wp_mem_wiki_expiry_timezone_label();
	$date_format = function_exists( 'get_option' ) ? (string) get_option( 'date_format', 'F j, Y' ) : 'F j, Y';
	$time_format = function_exists( 'get_option' ) ? (string) get_option( 'time_format', 'g:i a' ) : 'g:i a';
	$format      = trim( ( '' !== $date_format ? $date_format : 'F j, Y' ) . ' ' . ( '' !== $time_format ? $time_format : 'g:i a' ) );

	if ( function_exists( 'wp_date' ) ) {
		$formatted = wp_date( $format, $ts, $tz );
	} else {
		$dt        = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz );
		$formatted = $dt->format( $format );
	}

	if ( ! is_string( $formatted ) || '' === $formatted ) {
		return null;
	}

	return $formatted . ' (' . $tz_label . ')';
}

/**
 * Format a UTC ISO 8601 deadline for an HTML datetime-local input in the site's time zone.
 *
 * @param string|null $iso Canonical UTC ISO 8601 timestamp.
 * @return string|null `YYYY-MM-DDTHH:MM` or null.
 */
function wp_mem_wiki_expiry_format_input( $iso ) {
	$ts = wp_mem_wiki_expiry_parse_stored_iso( $iso );
	if ( null === $ts ) {
		return null;
	}

	$tz = wp_mem_wiki_expiry_timezone();
	if ( function_exists( 'wp_date' ) ) {
		$formatted = wp_date( 'Y-m-d\TH:i', $ts, $tz );
		return is_string( $formatted ) && '' !== $formatted ? $formatted : null;
	}

	return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d\TH:i' );
}

/**
 * Evaluate the effective review status and expiry metadata for a page (pure, read-side).
 *
 * A verified page with a deadline at or before `$now` immediately evaluates to
 * `needs_review` with `expired = true` even if WP-Cron has not run yet.
 * Existing verifications with no expiry stay `verified` indefinitely.
 *
 * @param string      $stored_status  Sanitized stored status ('verified', 'needs_review', or '').
 * @param string|null $expires_at_iso Stored canonical UTC ISO 8601 expiry or empty/null.
 * @param int|null    $now            Optional controlled Unix timestamp.
 * @return array{effectiveStatus: string|null, expired: bool, statusReason: string|null, expiresAt: string|null, expiresAtLocal: string|null, expiresAtInput: string|null, siteTimezone: string}
 */
function wp_mem_wiki_expiry_evaluate( $stored_status, $expires_at_iso = '', $now = null ) {
	$clean_status = in_array( $stored_status, array( 'verified', 'needs_review' ), true ) ? $stored_status : '';
	$site_tz      = wp_mem_wiki_expiry_timezone_label();

	if ( '' === $clean_status ) {
		return array(
			'effectiveStatus' => null,
			'expired'         => false,
			'statusReason'    => null,
			'expiresAt'       => null,
			'expiresAtLocal'  => null,
			'expiresAtInput'  => null,
			'siteTimezone'    => $site_tz,
		);
	}

	if ( 'needs_review' === $clean_status ) {
		return array(
			'effectiveStatus' => 'needs_review',
			'expired'         => false,
			'statusReason'    => null,
			'expiresAt'       => null,
			'expiresAtLocal'  => null,
			'expiresAtInput'  => null,
			'siteTimezone'    => $site_tz,
		);
	}

	$ts = wp_mem_wiki_expiry_parse_stored_iso( $expires_at_iso );
	if ( null === $ts ) {
		return array(
			'effectiveStatus' => 'verified',
			'expired'         => false,
			'statusReason'    => null,
			'expiresAt'       => null,
			'expiresAtLocal'  => null,
			'expiresAtInput'  => null,
			'siteTimezone'    => $site_tz,
		);
	}

	$canonical     = gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	$reference_now = null !== $now ? (int) $now : wp_mem_wiki_expiry_now();
	$is_expired    = $reference_now >= $ts;

	return array(
		'effectiveStatus' => $is_expired ? 'needs_review' : 'verified',
		'expired'         => $is_expired,
		'statusReason'    => $is_expired ? 'expired' : null,
		'expiresAt'       => $canonical,
		'expiresAtLocal'  => wp_mem_wiki_expiry_format_local( $canonical ),
		'expiresAtInput'  => wp_mem_wiki_expiry_format_input( $canonical ),
		'siteTimezone'    => $site_tz,
	);
}

/**
 * Evaluate the effective review status and expiry metadata for a page ID.
 *
 * @param int      $page_id Page ID.
 * @param int|null $now     Optional controlled Unix timestamp.
 * @return array{effectiveStatus: string|null, expired: bool, statusReason: string|null, expiresAt: string|null, expiresAtLocal: string|null, expiresAtInput: string|null, siteTimezone: string}
 */
function wp_mem_wiki_expiry_get_page_state( $page_id, $now = null ) {
	$page_id = absint( $page_id );
	$status  = (string) get_post_meta( $page_id, '_wp_mem_wiki_review_status', true );
	$expires = (string) get_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT, true );
	$state   = wp_mem_wiki_expiry_evaluate( $status, $expires, $now );
	if ( 'needs_review' === $status && 'content_changed' === get_post_meta( $page_id, '_wp_mem_wiki_review_reason', true ) ) {
		$state['statusReason'] = 'content_changed';
	}
	return $state;
}

/**
 * Generate a unique verification cycle token so scheduled jobs and deduplication
 * belong strictly to one explicit verification.
 *
 * @return string
 */
function wp_mem_wiki_expiry_generate_token() {
	if ( function_exists( 'wp_generate_uuid4' ) ) {
		return 'vr_' . str_replace( '-', '', wp_generate_uuid4() );
	}
	try {
		return 'vr_' . bin2hex( random_bytes( 12 ) );
	} catch ( Exception $e ) {
		return 'vr_' . md5( uniqid( 'wp_mem_wiki_', true ) );
	}
}

/**
 * Unschedule any pending WP-Cron expiry events targeting a page.
 *
 * @param int $page_id Page ID.
 * @return int Number of unscheduled events.
 */
function wp_mem_wiki_expiry_unschedule_page( $page_id ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 || ! function_exists( 'wp_unschedule_event' ) ) {
		return 0;
	}

	$removed = 0;

	if ( function_exists( '_get_cron_array' ) ) {
		$crons = _get_cron_array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $timestamp => $hooks ) {
				if ( ! is_array( $hooks ) || empty( $hooks[ WP_MEM_WIKI_EXPIRY_CRON_HOOK ] ) || ! is_array( $hooks[ WP_MEM_WIKI_EXPIRY_CRON_HOOK ] ) ) {
					continue;
				}
				foreach ( $hooks[ WP_MEM_WIKI_EXPIRY_CRON_HOOK ] as $event ) {
					$args = is_array( $event ) && isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
					if ( isset( $args[0] ) && (int) $args[0] === $page_id ) {
						wp_unschedule_event( (int) $timestamp, WP_MEM_WIKI_EXPIRY_CRON_HOOK, $args );
						++$removed;
					}
				}
			}
		}
	}

	// Fallback for environments with a stored token when _get_cron_array is unavailable.
	$stored_token = (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
	if ( '' !== $stored_token && function_exists( 'wp_next_scheduled' ) ) {
		$args = array( $page_id, $stored_token );
		$next = wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, $args );
		while ( $next ) {
			wp_unschedule_event( (int) $next, WP_MEM_WIKI_EXPIRY_CRON_HOOK, $args );
			++$removed;
			$next = wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, $args );
		}
	}

	return $removed;
}

/**
 * Resolve any outstanding verification-expiry Inbox reminders for a page.
 *
 * Removes active `verification_expired` items for `$page_id` from the recorded
 * reminder recipient and current post author (plus any extra candidate users).
 *
 * @param int   $page_id        Page ID.
 * @param int[] $extra_user_ids Optional additional user IDs to clean up.
 * @return int Number of resolved inbox items.
 */
function wp_mem_wiki_expiry_resolve_inbox_reminders( $page_id, array $extra_user_ids = array() ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 || ! function_exists( 'get_user_option' ) || ! function_exists( 'update_user_option' ) ) {
		return 0;
	}

	$candidates = array();
	$recorded   = absint( get_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID, true ) );
	if ( $recorded > 0 ) {
		$candidates[ $recorded ] = true;
	}

	$post = get_post( $page_id );
	if ( $post instanceof WP_Post && absint( $post->post_author ) > 0 ) {
		$candidates[ absint( $post->post_author ) ] = true;
	}

	foreach ( $extra_user_ids as $uid ) {
		$uid = absint( $uid );
		if ( $uid > 0 ) {
			$candidates[ $uid ] = true;
		}
	}

	$resolved = 0;
	foreach ( array_keys( $candidates ) as $user_id ) {
		$raw = get_user_option( 'wp_mem_inbox', $user_id );
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			continue;
		}
		$kept    = array();
		$changed = false;
		foreach ( $raw as $entry ) {
			if ( is_array( $entry )
				&& 'verification_expired' === sanitize_key( (string) ( $entry['kind'] ?? '' ) )
				&& absint( $entry['pageId'] ?? 0 ) === $page_id
			) {
				$changed = true;
				++$resolved;
				continue;
			}
			$kept[] = $entry;
		}
		if ( $changed ) {
			update_user_option( $user_id, 'wp_mem_inbox', array_values( $kept ), false );
		}
	}

	return $resolved;
}

/**
 * Check whether a stored `verification_expired` Inbox entry is still active for the page.
 *
 * Used defensively when reading or updating Inbox so stale reminders disappear even if
 * the page was re-verified, manually marked needs_review, unreviewed, or trashed outside
 * the primary review endpoint.
 *
 * @param array<string, mixed> $entry   Raw inbox entry.
 * @param int                  $page_id Page ID.
 * @return bool
 */
function wp_mem_wiki_expiry_is_inbox_reminder_active( array $entry, $page_id ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 ) {
		return false;
	}

	$post = get_post( $page_id );
	if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	$state = wp_mem_wiki_expiry_get_page_state( $page_id );
	if ( empty( $state['expired'] ) ) {
		return false;
	}

	$entry_token = trim( (string) ( $entry['reviewToken'] ?? '' ) );
	if ( '' !== $entry_token ) {
		$current_token = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ) );
		$expires_ts    = wp_mem_wiki_expiry_parse_stored_iso( $state['expiresAt'] ?? '' );
		$expected      = '' !== $current_token
			? $current_token
			: ( null !== $expires_ts ? 'exp_' . $expires_ts : '' );
		if ( '' === $expected || $entry_token !== $expected ) {
			return false;
		}
	}

	return true;
}

/**
 * Build the unique wp_options key used to atomically claim one verification cycle's reminder.
 *
 * WordPress core's `add_post_meta( ..., true )` (`add_metadata()`) performs a separate
 * `SELECT COUNT(*)` followed by an unconstrained `INSERT` (`wp_postmeta` has no unique
 * index on `(post_id, meta_key)`), so overlapping jobs can both pass the check and send
 * duplicate reminders. Keying the claim in `wp_options` relies on core's database-enforced
 * `UNIQUE (option_name)` index across both MySQL and SQLite, and scoping by `(page_id, token)`
 * keeps obsolete jobs from interfering with a renewed verification cycle.
 *
 * @param int    $page_id     Page ID.
 * @param string $claim_token Verification cycle token.
 * @return string
 */
function wp_mem_wiki_expiry_claim_option_name( $page_id, $claim_token ) {
	return 'wp_mem_wve_' . absint( $page_id ) . '_' . substr( hash( 'sha256', (string) $claim_token ), 0, 32 );
}

/**
 * Atomically claim delivery of one expired verification cycle in the database.
 *
 * Uses a single `INSERT IGNORE INTO {$wpdb->options}` statement backed by `wp_options`'s
 * `UNIQUE (option_name)` constraint so strictly one concurrent worker can win per
 * `(page_id, claim_token)` verification cycle in both MySQL and SQLite.
 *
 * @param int    $page_id     Page ID.
 * @param string $claim_token Verification cycle token.
 * @param int    $now         Current Unix timestamp.
 * @return bool True for the single winning worker, false if already claimed.
 */
function wp_mem_wiki_expiry_claim_reminder( $page_id, $claim_token, $now ) {
	global $wpdb;

	$option_name = wp_mem_wiki_expiry_claim_option_name( $page_id, $claim_token );
	$claim_value = gmdate( 'Y-m-d\TH:i:s\Z', (int) $now ) . ':' . $claim_token;

	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic UNIQUE(option_name) claim; core add_metadata() is non-atomic (SELECT COUNT + INSERT).
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
				$option_name,
				$claim_value,
				'off'
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return 1 === (int) $inserted;
	}

	if ( function_exists( 'add_option' ) ) {
		return (bool) add_option( $option_name, $claim_value, '', false );
	}

	return false !== add_post_meta( absint( $page_id ), WP_MEM_WIKI_META_REMINDER_SENT_TOKEN, $claim_token, true );
}

/**
 * Delete a verification cycle's claim row from `wp_options` after the cycle is superseded or aborted.
 *
 * @param int    $page_id     Page ID.
 * @param string $claim_token Verification cycle token.
 * @return void
 */
function wp_mem_wiki_expiry_release_claim( $page_id, $claim_token ) {
	global $wpdb;

	$claim_token = trim( (string) $claim_token );
	if ( absint( $page_id ) <= 0 || '' === $claim_token ) {
		return;
	}

	$option_name = wp_mem_wiki_expiry_claim_option_name( $page_id, $claim_token );
	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clean up per-cycle claim option directly alongside atomic INSERT IGNORE.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s",
				$option_name
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return;
	}

	if ( function_exists( 'delete_option' ) ) {
		delete_option( $option_name );
	}
}

/**
 * Resolve the effective claim token for a page's currently stored verification metadata.
 *
 * @param int $page_id Page ID.
 * @return string Empty string if no claimable expiry exists.
 */
function wp_mem_wiki_expiry_current_claim_token( $page_id ) {
	$page_id      = absint( $page_id );
	$stored_token = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ) );
	if ( '' !== $stored_token ) {
		return $stored_token;
	}
	$expires_ts = wp_mem_wiki_expiry_parse_stored_iso( get_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT, true ) );
	return null !== $expires_ts ? 'exp_' . $expires_ts : '';
}

/**
 * Flush in-request post and post-meta object cache so concurrent state re-checks hit fresh storage.
 *
 * @param int $page_id Page ID.
 * @return void
 */
function wp_mem_wiki_expiry_refresh_post_cache( $page_id ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 || ! function_exists( 'wp_cache_delete' ) ) {
		return;
	}
	wp_cache_delete( $page_id, 'post_meta' );
	wp_cache_delete( $page_id, 'posts' );
}

/**
 * Persist expiry, verification token, WP-Cron schedule, and reminder resolution
 * after a validated review status change.
 *
 * Writes the new verification token and deadline before releasing any superseded
 * cycle's database claim so an obsolete job can never see the old token as current.
 *
 * @param int                                       $page_id         Page ID.
 * @param string                                    $clean_status    'verified' or 'needs_review'.
 * @param array{iso: string, timestamp: int}|null   $parsed_deadline Validated future deadline or null (indefinite).
 * @return void
 */
function wp_mem_wiki_expiry_apply_review( $page_id, $clean_status, $parsed_deadline = null ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 ) {
		return;
	}

	$previous_claim_token = wp_mem_wiki_expiry_current_claim_token( $page_id );
	$previous_sent_token  = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN, true ) );

	wp_mem_wiki_expiry_unschedule_page( $page_id );
	wp_mem_wiki_expiry_resolve_inbox_reminders( $page_id );

	delete_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN );
	delete_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_AT );
	delete_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID );

	$next_token = '';
	if ( 'verified' === $clean_status ) {
		$next_token = wp_mem_wiki_expiry_generate_token();
		update_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, $next_token );

		if ( is_array( $parsed_deadline ) && ! empty( $parsed_deadline['iso'] ) && ! empty( $parsed_deadline['timestamp'] ) ) {
			update_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT, (string) $parsed_deadline['iso'] );
			if ( function_exists( 'wp_schedule_single_event' ) ) {
				wp_schedule_single_event(
					(int) $parsed_deadline['timestamp'],
					WP_MEM_WIKI_EXPIRY_CRON_HOOK,
					array( $page_id, $next_token )
				);
			}
		} else {
			delete_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT );
		}
	} else {
		delete_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT );
		delete_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN );
	}

	if ( '' !== $previous_claim_token && $previous_claim_token !== $next_token ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $previous_claim_token );
	}
	if ( '' !== $previous_sent_token && $previous_sent_token !== $previous_claim_token && $previous_sent_token !== $next_token ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $previous_sent_token );
	}
}

/**
 * Clear all verification expiry metadata, scheduled cron events, and reminders for a page.
 *
 * @param int $page_id Page ID.
 * @return void
 */
function wp_mem_wiki_expiry_clear_page( $page_id ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 ) {
		return;
	}

	$previous_claim_token = wp_mem_wiki_expiry_current_claim_token( $page_id );
	$previous_sent_token  = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN, true ) );

	wp_mem_wiki_expiry_unschedule_page( $page_id );
	wp_mem_wiki_expiry_resolve_inbox_reminders( $page_id );

	delete_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT );
	delete_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN );
	delete_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN );
	delete_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_AT );
	delete_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID );

	if ( '' !== $previous_claim_token ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $previous_claim_token );
	}
	if ( '' !== $previous_sent_token && $previous_sent_token !== $previous_claim_token ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $previous_sent_token );
	}
}

/**
 * Build workspace URL for opening a page in the reader.
 *
 * @param int $page_id Page ID.
 * @return string
 */
function wp_mem_wiki_expiry_workspace_url( $page_id ) {
	$base = function_exists( 'wp_mem_entry_workspace_url' )
		? rtrim( (string) wp_mem_entry_workspace_url(), '/' ) . '/'
		: ( function_exists( 'home_url' ) ? home_url( '/' ) : '/' );
	return $base . '#/read/' . absint( $page_id );
}

/**
 * Append a deduplicated verification-expiry reminder item to the owner's Inbox.
 *
 * @param int    $owner_id   Recipient WordPress user ID.
 * @param WP_Post $post      Target page post.
 * @param string $token      Verification cycle token.
 * @param string $local_due  Site-timezone formatted expiry deadline.
 * @param int    $now        Current Unix timestamp.
 * @return bool True if added, false if skipped (preference opt-out or duplicate).
 */
function wp_mem_wiki_expiry_add_inbox_reminder( $owner_id, WP_Post $post, $token, $local_due, $now ) {
	$owner_id = absint( $owner_id );
	$page_id  = (int) $post->ID;
	if ( $owner_id <= 0 || $page_id <= 0 || ! function_exists( 'get_user_option' ) || ! function_exists( 'update_user_option' ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_notifications_allows' ) ) {
		if ( ! wp_mem_notifications_allows( $owner_id, 'page_author', 'inbox', 'wiki_review' ) ) {
			return false;
		}
	}

	$event_key = 'wiki-review-expired:' . $page_id . ':' . $token;
	$existing  = get_user_option( 'wp_mem_inbox', $owner_id );
	$items     = is_array( $existing ) ? array_values( $existing ) : array();

	foreach ( $items as $item ) {
		if ( is_array( $item ) && (string) ( $item['eventKey'] ?? '' ) === $event_key ) {
			return false;
		}
	}

	$title = function_exists( 'wp_mem_document_safe_title' )
		? wp_mem_document_safe_title( $post )
		: wp_strip_all_tags( (string) $post->post_title );

	$message = sprintf(
		/* translators: %s: site-local verification expiry date and time */
		__( 'Verification expired on %s. Review this page to confirm it is still up to date.', 'wp-mem' ),
		$local_due
	);

	$item_id = function_exists( 'wp_mem_sharing_generate_id' )
		? wp_mem_sharing_generate_id( 'ntf' )
		: 'ntf_' . substr( md5( $event_key . ':' . $now ), 0, 12 );

	$new_item = array(
		'id'          => $item_id,
		'pageId'      => $page_id,
		'title'       => sanitize_text_field( $title ),
		'message'     => sanitize_text_field( $message ),
		'read'        => false,
		'created'     => gmdate( 'c', $now ),
		'kind'        => 'verification_expired',
		'scope'       => 'wiki_review',
		'threadId'    => '',
		'eventKey'    => $event_key,
		'reviewToken' => $token,
		'route'       => array(
			'view' => 'read',
			'id'   => $page_id,
		),
	);

	array_unshift( $items, $new_item );
	$limit = defined( 'WP_MEM_SHARING_INBOX_LIMIT' ) ? (int) WP_MEM_SHARING_INBOX_LIMIT : 50;
	if ( count( $items ) > $limit ) {
		$items = array_slice( $items, 0, $limit );
	}

	update_user_option( $owner_id, 'wp_mem_inbox', $items, false );
	update_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID, $owner_id );

	if ( function_exists( 'do_action' ) ) {
		do_action( 'wp_mem_wiki_expiry_inbox_notified', $owner_id, $new_item );
	}

	return true;
}

/**
 * Send a privacy-preserving verification-expiry email reminder to the current page owner.
 *
 * Respects #351 `pageOwner` email opt-outs, site-wide workspace email settings,
 * test suppression, and restricted-page title redaction.
 *
 * @param WP_User $owner     Current page author.
 * @param WP_Post $post      Target page post.
 * @param string  $token     Verification cycle token.
 * @param string  $local_due Site-timezone formatted expiry deadline.
 * @return bool True if wp_mail() was called and succeeded, false if skipped/suppressed.
 */
function wp_mem_wiki_expiry_send_email_reminder( WP_User $owner, WP_Post $post, $token, $local_due ) {
	$owner_id = (int) $owner->ID;
	$page_id  = (int) $post->ID;
	$to       = sanitize_email( (string) $owner->user_email );
	if ( '' === $to || ! is_email( $to ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_notifications_allows' ) ) {
		if ( ! wp_mem_notifications_allows( $owner_id, 'page_author', 'email', 'wiki_review' ) ) {
			return false;
		}
	}

	$url           = wp_mem_wiki_expiry_workspace_url( $page_id );
	$is_restricted = ( 'publish' !== $post->post_status ) || ! empty( $post->post_password );

	if ( $is_restricted ) {
		$subject = __( 'Page verification expired — review needed', 'wp-mem' );
		$body    = sprintf(
			"%s\n\n%s\n",
			sprintf(
				/* translators: %s: site-local verification expiry date and time */
				__( 'The verification for a workspace page you own expired on %s. Open the workspace to review it.', 'wp-mem' ),
				$local_due
			),
			esc_url_raw( $url )
		);
	} else {
		$title   = function_exists( 'wp_mem_document_safe_title' )
			? wp_mem_document_safe_title( $post )
			: wp_strip_all_tags( (string) $post->post_title );
		$subject = sprintf(
			/* translators: %s: page title */
			__( 'Verification expired: %s', 'wp-mem' ),
			sanitize_text_field( $title )
		);
		$body = sprintf(
			"%s\n\n%s\n",
			sprintf(
				/* translators: 1: page title, 2: site-local verification expiry date and time */
				__( 'Verification for “%1$s” expired on %2$s and now needs review. Open the workspace to review or re-verify it.', 'wp-mem' ),
				sanitize_text_field( $title ),
				$local_due
			),
			esc_url_raw( $url )
		);
	}

	$payload = array(
		'to'          => $to,
		'recipientId' => $owner_id,
		'pageId'      => $page_id,
		'token'       => $token,
		'kind'        => 'verification_expired',
		'scope'       => 'wiki_review',
		'subject'     => $subject,
		'body'        => $body,
		'url'         => $url,
		'restricted'  => $is_restricted,
	);

	if ( function_exists( 'apply_filters' ) ) {
		$payload = apply_filters( 'wp_mem_wiki_expiry_email_payload', $payload );
	}

	if ( function_exists( 'do_action' ) ) {
		do_action( 'wp_mem_wiki_expiry_before_send_email', $payload );
	}

	if ( function_exists( 'wp_mem_notifications_scope_email_enabled' ) ) {
		if ( ! wp_mem_notifications_scope_email_enabled( 'wiki_review' ) ) {
			return false;
		}
	} elseif ( function_exists( 'wp_mem_sharing_is_email_suppressed' ) && wp_mem_sharing_is_email_suppressed() ) {
		return false;
	}

	return (bool) wp_mail( $payload['to'], $payload['subject'], $payload['body'] );
}

/**
 * WP-Cron callback and delivery runner for an expired page verification.
 *
 * Ignores obsolete work (deleted/trashed pages, manual or edit-triggered status changes,
 * re-verification token mismatch, not yet due, already processed). Resolves the credited
 * WordPress `post_author` and verifies object-level read access at delivery time before
 * sending through enabled Inbox and email channels.
 *
 * @param int    $page_id        Page ID.
 * @param string $expected_token Verification cycle token passed by WP-Cron (optional for manual sweep).
 * @return array{status: string, pageId: int, ownerId: int, inboxSent: bool, emailSent: bool}
 */
function wp_mem_wiki_expiry_handle_cron( $page_id, $expected_token = '' ) {
	$page_id        = absint( $page_id );
	$expected_token = is_string( $expected_token ) ? trim( $expected_token ) : '';

	$result = array(
		'status'    => 'ignored',
		'pageId'    => $page_id,
		'ownerId'   => 0,
		'inboxSent' => false,
		'emailSent' => false,
	);

	if ( $page_id <= 0 ) {
		$result['status'] = 'invalid_page';
		return $result;
	}

	$post = get_post( $page_id );
	if ( ! ( $post instanceof WP_Post )
		|| 'page' !== $post->post_type
		|| in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true )
		|| ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $page_id ) )
	) {
		$result['status'] = 'obsolete_post';
		return $result;
	}

	$stored_status = (string) get_post_meta( $page_id, '_wp_mem_wiki_review_status', true );
	if ( 'verified' !== $stored_status ) {
		$result['status'] = 'obsolete_status';
		return $result;
	}

	$stored_token = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ) );
	if ( '' !== $expected_token && $stored_token !== $expected_token ) {
		$result['status'] = 'obsolete_token';
		return $result;
	}

	$expires_iso = (string) get_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT, true );
	$expires_ts  = wp_mem_wiki_expiry_parse_stored_iso( $expires_iso );
	if ( null === $expires_ts ) {
		$result['status'] = 'no_expiry';
		return $result;
	}

	$now = wp_mem_wiki_expiry_now();
	if ( $now < $expires_ts ) {
		$result['status'] = 'not_due';
		return $result;
	}

	$claim_token = '' !== $stored_token ? $stored_token : ( 'exp_' . $expires_ts );

	// Atomic DB-backed claim via wp_options UNIQUE(option_name): core add_post_meta(..., true)
	// runs a non-atomic SELECT COUNT(*) followed by INSERT without a unique postmeta index.
	if ( ! wp_mem_wiki_expiry_claim_reminder( $page_id, $claim_token, $now ) ) {
		$result['status'] = 'duplicate';
		return $result;
	}

	// Re-validate fresh post and verification state after winning the claim so an obsolete job
	// racing with renewal, manual status change, edit-triggered review, or trash never delivers
	// or interferes with a newer verification cycle.
	wp_mem_wiki_expiry_refresh_post_cache( $page_id );
	$fresh_post = get_post( $page_id );
	if ( ! ( $fresh_post instanceof WP_Post )
		|| 'page' !== $fresh_post->post_type
		|| in_array( $fresh_post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true )
		|| ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $page_id ) )
	) {
		wp_mem_wiki_expiry_release_claim( $page_id, $claim_token );
		$result['status'] = 'obsolete_post';
		return $result;
	}

	$fresh_status = (string) get_post_meta( $page_id, '_wp_mem_wiki_review_status', true );
	if ( 'verified' !== $fresh_status ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $claim_token );
		$result['status'] = 'obsolete_status';
		return $result;
	}

	$fresh_token = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ) );
	if ( $fresh_token !== $stored_token || ( '' !== $expected_token && $fresh_token !== $expected_token ) ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $claim_token );
		$result['status'] = 'obsolete_token';
		return $result;
	}

	$fresh_expires_ts = wp_mem_wiki_expiry_parse_stored_iso( get_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT, true ) );
	if ( null === $fresh_expires_ts ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $claim_token );
		$result['status'] = 'no_expiry';
		return $result;
	}
	if ( $now < $fresh_expires_ts ) {
		wp_mem_wiki_expiry_release_claim( $page_id, $claim_token );
		$result['status'] = 'not_due';
		return $result;
	}

	update_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN, $claim_token );
	update_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_AT, gmdate( 'Y-m-d\TH:i:s\Z', $now ) );

	// Resolve sole page owner from WordPress post_author at delivery time.
	$owner_id = wp_mem_page_owner( $fresh_post )['ownerId'];
	$owner    = $owner_id > 0 ? get_userdata( $owner_id ) : false;
	if ( ! ( $owner instanceof WP_User ) ) {
		$result['status'] = 'no_owner';
		return $result;
	}
	$result['ownerId'] = $owner_id;

	// Verify current owner still has read access at delivery time.
	$can_read = class_exists( 'WP_Mem_Feature_38_Wiki' )
		? WP_Mem_Feature_38_Wiki::can_read_page( $fresh_post, $owner_id )
		: ( function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $page_id, 'read', $owner_id ) );
	if ( ! $can_read ) {
		$result['status'] = 'access_denied';
		return $result;
	}

	$local_due = wp_mem_wiki_expiry_format_local( gmdate( 'Y-m-d\TH:i:s\Z', $fresh_expires_ts ) );
	if ( null === $local_due ) {
		$local_due = gmdate( 'Y-m-d\TH:i:s\Z', $fresh_expires_ts );
	}

	$result['inboxSent'] = wp_mem_wiki_expiry_add_inbox_reminder( $owner_id, $fresh_post, $claim_token, $local_due, $now );
	$result['emailSent'] = wp_mem_wiki_expiry_send_email_reminder( $owner, $fresh_post, $claim_token, $local_due );
	$result['status']    = ( $result['inboxSent'] || $result['emailSent'] ) ? 'delivered' : 'suppressed';

	if ( function_exists( 'do_action' ) ) {
		do_action( 'wp_mem_wiki_verification_expired', $page_id, $owner_id, $result );
	}

	return $result;
}

/**
 * Register verification expiry post meta as internal-only so core REST (`POST /wp/v2/pages/<id>`)
 * and custom-field writes cannot bypass review validation, token rotation, or WP-Cron scheduling.
 *
 * Expiry deadlines are read through `/wp-mem/v1/document/{id}`, `/wp-mem/v1/wiki/index`,
 * `wp-mem/get-document`, and `wp-mem/get-wiki-index`, and mutated exclusively through
 * `WP_Mem_Feature_38_Wiki::set_review_status()` / `wp-mem/review-wiki-page`.
 *
 * @return void
 */
function wp_mem_wiki_expiry_register_meta() {
	if ( ! function_exists( 'register_post_meta' ) ) {
		return;
	}

	register_post_meta(
		'page',
		WP_MEM_WIKI_META_EXPIRES_AT,
		array(
			'type'              => 'string',
			'single'            => true,
			'default'           => '',
			'show_in_rest'      => false,
			'sanitize_callback' => 'wp_mem_wiki_expiry_sanitize_meta',
			'auth_callback'     => '__return_false',
		)
	);

	foreach ( array(
		WP_MEM_WIKI_META_REVIEW_TOKEN,
		WP_MEM_WIKI_META_REMINDER_SENT_TOKEN,
		WP_MEM_WIKI_META_REMINDER_SENT_AT,
	) as $internal_string_key ) {
		register_post_meta(
			'page',
			$internal_string_key,
			array(
				'type'          => 'string',
				'single'        => true,
				'default'       => '',
				'show_in_rest'  => false,
				'auth_callback' => '__return_false',
			)
		);
	}

	register_post_meta(
		'page',
		WP_MEM_WIKI_META_REMINDER_RECIPIENT_ID,
		array(
			'type'          => 'integer',
			'single'        => true,
			'default'       => 0,
			'show_in_rest'  => false,
			'auth_callback' => '__return_false',
		)
	);
}

/**
 * Clean up scheduled expiry work when review status meta is changed externally (e.g. #495)
 * to any state other than `verified`.
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $object_id  Post ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value New meta value.
 * @return void
 */
function wp_mem_wiki_expiry_on_status_meta_change( $meta_id, $object_id, $meta_key, $meta_value ) {
	unset( $meta_id );
	if ( '_wp_mem_wiki_review_status' !== $meta_key ) {
		return;
	}
	if ( 'verified' !== (string) $meta_value ) {
		wp_mem_wiki_expiry_unschedule_page( (int) $object_id );
		wp_mem_wiki_expiry_resolve_inbox_reminders( (int) $object_id );
	}
}

/**
 * Clean up scheduled expiry work when review status meta is deleted.
 *
 * @param string[] $meta_ids   Deleted meta IDs.
 * @param int      $object_id  Post ID.
 * @param string   $meta_key   Meta key.
 * @param mixed    $meta_value Deleted meta value.
 * @return void
 */
function wp_mem_wiki_expiry_on_status_meta_delete( $meta_ids, $object_id, $meta_key, $meta_value ) {
	unset( $meta_ids, $meta_value );
	if ( '_wp_mem_wiki_review_status' !== $meta_key ) {
		return;
	}
	delete_post_meta( $object_id, '_wp_mem_wiki_review_reason' );
	delete_post_meta( $object_id, '_wp_mem_verified_revision' );
	wp_mem_wiki_expiry_unschedule_page( (int) $object_id );
	wp_mem_wiki_expiry_resolve_inbox_reminders( (int) $object_id );
}

/**
 * Cancel obsolete reminders on trash/unpublish and re-schedule if an untrashed page
 * still carries a future unreminded verification deadline.
 *
 * Content edits are handled separately by wp_mem_wiki_check_page_change().
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Old post status.
 * @param WP_Post $post       Post object.
 * @return void
 */
function wp_mem_wiki_expiry_on_status_transition( $new_status, $old_status, $post ) {
	if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
		return;
	}

	$page_id = (int) $post->ID;
	if ( in_array( $new_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		wp_mem_wiki_expiry_unschedule_page( $page_id );
		wp_mem_wiki_expiry_resolve_inbox_reminders( $page_id );
		return;
	}

	if ( 'trash' === $old_status && 'verified' === (string) get_post_meta( $page_id, '_wp_mem_wiki_review_status', true ) ) {
		$expires_ts = wp_mem_wiki_expiry_parse_stored_iso( get_post_meta( $page_id, WP_MEM_WIKI_META_EXPIRES_AT, true ) );
		$token      = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ) );
		$sent_token = trim( (string) get_post_meta( $page_id, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN, true ) );
		if ( null !== $expires_ts && '' !== $token && $sent_token !== $token && $expires_ts > wp_mem_wiki_expiry_now() && function_exists( 'wp_schedule_single_event' ) ) {
			wp_mem_wiki_expiry_unschedule_page( $page_id );
			wp_schedule_single_event( $expires_ts, WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $page_id, $token ) );
		}
	}
}

/**
 * Clean up scheduled expiry work and inbox reminders before permanent deletion.
 *
 * @param int $post_id Deleted post ID.
 * @return void
 */
function wp_mem_wiki_expiry_on_delete_post( $post_id ) {
	$post = get_post( (int) $post_id );
	if ( $post instanceof WP_Post && 'page' === $post->post_type ) {
		wp_mem_wiki_expiry_clear_page( (int) $post_id );
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'init', 'wp_mem_wiki_expiry_register_meta' );
	add_action( WP_MEM_WIKI_EXPIRY_CRON_HOOK, 'wp_mem_wiki_expiry_handle_cron', 10, 2 );
	add_action( 'updated_post_meta', 'wp_mem_wiki_expiry_on_status_meta_change', 10, 4 );
	add_action( 'deleted_post_meta', 'wp_mem_wiki_expiry_on_status_meta_delete', 10, 4 );
	add_action( 'transition_post_status', 'wp_mem_wiki_expiry_on_status_transition', 10, 3 );
	add_action( 'before_delete_post', 'wp_mem_wiki_expiry_on_delete_post', 10, 1 );
}
