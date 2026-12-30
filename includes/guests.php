<?php
/**
 * Workspace-wide guest access inventory and scoped/bulk revocation.
 *
 * Reads and updates the existing per-page sharing meta (`_wp_mem_sharing_grants`,
 * `_wp_mem_sharing_invites`, `wp_mem_sharing_invite_index`, and user option
 * `wp_mem_shared_pages`) without duplicating grant storage.
 *
 * Pure aggregation and revocation helpers load safely in isolation under CLI
 * unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_GUESTS_DEFAULT_PER_PAGE' ) ) {
	define( 'WP_MEM_GUESTS_DEFAULT_PER_PAGE', 25 );
}

if ( ! defined( 'WP_MEM_GUESTS_MAX_PER_PAGE' ) ) {
	define( 'WP_MEM_GUESTS_MAX_PER_PAGE', 100 );
}

if ( ! defined( 'WP_MEM_GUESTS_CANDIDATE_BATCH_SIZE' ) ) {
	define( 'WP_MEM_GUESTS_CANDIDATE_BATCH_SIZE', 250 );
}

if ( ! defined( 'WP_MEM_GUESTS_CANDIDATE_MAX_BATCHES' ) ) {
	define( 'WP_MEM_GUESTS_CANDIDATE_MAX_BATCHES', 20 );
}

/**
 * Pure non-negative integer coercion (safe without WordPress loaded).
 */
function wp_mem_guests_absint( mixed $value ): int {
	return abs( (int) $value );
}


function wp_mem_guests_normalize_email( mixed $email ): string {
	$raw = strtolower( trim( (string) $email ) );
	if ( '' === $raw ) {
		return '';
	}
	if ( function_exists( 'sanitize_email' ) ) {
		return strtolower( sanitize_email( $raw ) );
	}
	return $raw;
}


function wp_mem_guests_normalize_level( mixed $level ): string {
	$normalized = strtolower( trim( (string) $level ) );
	if ( 'read' === $normalized || 'view' === $normalized ) {
		return 'view';
	}
	if ( 'comment' === $normalized || 'edit' === $normalized ) {
		return $normalized;
	}
	return '';
}

/**
 * Privilege rank for access levels.
 *
 * @param string $level Normalized level.
 */
function wp_mem_guests_level_rank( string $level ): int {
	$ranks = array(
		'view'    => 1,
		'comment' => 2,
		'edit'    => 3,
	);
	return $ranks[ $level ] ?? 0;
}


function wp_mem_guests_normalize_source( mixed $source ): string {
	$normalized = strtolower( trim( (string) $source ) );
	if ( in_array( $normalized, array( 'invite', 'direct', 'link' ), true ) ) {
		return $normalized;
	}
	return 'direct';
}

/**
 * Fallback title for an untitled workspace object in guest inventory results.
 *
 * @param string $post_type Workspace post type.
 * @param bool   $translate Whether to translate when WordPress i18n is loaded.
 */
function wp_mem_guests_default_title( string $post_type, bool $translate = false ): string {
	if ( 'wp_mem_db' === (string) $post_type ) {
		return ( $translate && function_exists( '__' ) ) ? __( 'Untitled database', 'wp-mem' ) : 'Untitled database';
	}
	return ( $translate && function_exists( '__' ) ) ? __( 'Untitled page', 'wp-mem' ) : 'Untitled page';
}

/**
 * Allowed workspace object post types across review, removal, and verification.
 *
 * Includes all supported shareable types: pages, posts, database records, and databases.
 *
 * @return string[]
 */
function wp_mem_guests_document_types(): array {
	if ( function_exists( 'wp_mem_permissions_object_types' ) ) {
		return wp_mem_permissions_object_types();
	}
	$doc_types = ( defined( 'WP_MEM_DOCUMENT_TYPES' ) && is_array( WP_MEM_DOCUMENT_TYPES ) )
		? WP_MEM_DOCUMENT_TYPES
		: array( 'page', 'post', 'wp_mem_record' );
	return array_values( array_unique( array_merge( $doc_types, array( 'wp_mem_db' ) ) ) );
}

/**
 * Check whether a page snapshot represents a valid, non-trashed, manageable document.
 *
 * @param array<string, mixed> $page Page snapshot.
 */
function wp_mem_guests_is_manageable_page_snapshot( mixed $page ): bool {
	if ( ! is_array( $page ) ) {
		return false;
	}
	$page_id = wp_mem_guests_absint( $page['id'] ?? 0 );
	if ( $page_id <= 0 ) {
		return false;
	}
	if ( empty( $page['exists'] ) || empty( $page['canManage'] ) ) {
		return false;
	}
	$post_type = (string) ( $page['postType'] ?? '' );
	if ( ! in_array( $post_type, wp_mem_guests_document_types(), true ) ) {
		return false;
	}
	$status = (string) ( $page['status'] ?? '' );
	if ( in_array( $status, array( 'trash', 'auto-draft', '' ), true ) ) {
		return false;
	}
	return true;
}

/**
 * Build email -> user lookup maps across supplied user directory and manageable grants.
 *
 * @param array<int, array<string, mixed>> $pages         Manageable page snapshots.
 * @param array<int|string, array<string, mixed>> $users  User map keyed by user ID.
 * @param array<string, array<string, mixed>> $by_email   Optional map keyed by lowercase email.
 * @return array{users: array<int, array<string, mixed>>, byEmail: array<string, array<string, mixed>>}
 */
function wp_mem_guests_build_user_directory( array $pages, array $users = array(), array $by_email = array() ): array {
	$norm_users    = array();
	$norm_by_email = array();

	foreach ( $users as $uid => $info ) {
		if ( ! is_array( $info ) ) {
			continue;
		}
		$id = wp_mem_guests_absint( $info['id'] ?? $uid );
		if ( $id <= 0 ) {
			continue;
		}
		$email             = wp_mem_guests_normalize_email( $info['email'] ?? '' );
		$name              = trim( (string) ( $info['name'] ?? '' ) );
		$is_guest          = ! empty( $info['isGuestAccount'] ) || 'guest' === strtolower( (string) ( $info['accountScope'] ?? '' ) );
		$account_scope     = $is_guest ? 'guest' : 'member';
		$entry             = array(
			'id'             => $id,
			'email'          => $email,
			'name'           => '' !== $name ? $name : $email,
			'isGuestAccount' => $is_guest,
			'accountScope'   => $account_scope,
		);
		$norm_users[ $id ] = $entry;
		if ( '' !== $email ) {
			$norm_by_email[ $email ] = $entry;
		}
	}

	foreach ( $by_email as $raw_email => $info ) {
		if ( ! is_array( $info ) ) {
			continue;
		}
		$email = wp_mem_guests_normalize_email( $info['email'] ?? $raw_email );
		$id    = wp_mem_guests_absint( $info['id'] ?? 0 );
		$name  = trim( (string) ( $info['name'] ?? '' ) );
		if ( '' === $email ) {
			continue;
		}
		$is_guest      = ! empty( $info['isGuestAccount'] ) || 'guest' === strtolower( (string) ( $info['accountScope'] ?? '' ) );
		$account_scope = $id > 0 ? ( $is_guest ? 'guest' : 'member' ) : 'invited';
		$entry         = array(
			'id'             => $id,
			'email'          => $email,
			'name'           => '' !== $name ? $name : $email,
			'isGuestAccount' => $id > 0 && $is_guest,
			'accountScope'   => $account_scope,
		);
		if ( ! isset( $norm_by_email[ $email ] ) ) {
			$norm_by_email[ $email ] = $entry;
		}
		if ( $id > 0 && ! isset( $norm_users[ $id ] ) ) {
			$norm_users[ $id ] = $entry;
		}
	}

	// Infer email -> user_id links from manageable grants when user directory omits an entry.
	foreach ( $pages as $page ) {
		if ( ! wp_mem_guests_is_manageable_page_snapshot( $page ) ) {
			continue;
		}
		$grants = is_array( $page['grants'] ?? null ) ? $page['grants'] : array();
		foreach ( $grants as $grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			$uid   = wp_mem_guests_absint( $grant['user_id'] ?? 0 );
			$email = wp_mem_guests_normalize_email( $grant['email'] ?? '' );
			if ( $uid > 0 && '' !== $email && ! isset( $norm_by_email[ $email ] ) ) {
				$norm_by_email[ $email ] = $norm_users[ $uid ] ?? array(
					'id'    => $uid,
					'email' => $email,
					'name'  => $email,
				);
			}
		}
	}

	return array(
		'users'   => $norm_users,
		'byEmail' => $norm_by_email,
	);
}

/**
 * Compute canonical guest key from user ID and normalized email.
 *
 * @param int    $user_id    Resolved user ID (0 if none).
 * @param string $email      Normalized lowercase email.
 * @param string $record_id  Fallback record ID.
 */
function wp_mem_guests_canonical_key( int $user_id, string $email, string $record_id = '' ): string {
	if ( $user_id > 0 ) {
		return 'user:' . $user_id;
	}
	if ( '' !== $email ) {
		return 'email:' . $email;
	}
	return 'record:' . $record_id;
}

/**
 * Format a Unix timestamp as ISO-8601 UTC string, or null when <= 0.
 *
 * @param int $timestamp Unix timestamp.
 */
function wp_mem_guests_iso_or_null( int $timestamp ): ?string {
	$ts = wp_mem_guests_absint( $timestamp );
	return $ts > 0 ? gmdate( 'c', $ts ) : null;
}

/**
 * State sort order: active (0), pending (1), ended (2).
 *
 * @param string $state Entry state.
 */
function wp_mem_guests_state_priority( string $state ): int {
	if ( 'active' === $state ) {
		return 0;
	}
	if ( 'pending' === $state ) {
		return 1;
	}
	return 2;
}

/**
 * Build a scoped, deduplicated, paginated guest inventory from page snapshots.
 *
 * Never exposes invitation secrets (`token_hash`, raw tokens, or invite URLs).
 * Excludes missing, trashed, invalid, and unauthorized pages silently so
 * restricted callers cannot discover pages they cannot manage.
 *
 * @param array<int, array<string, mixed>> $pages   Page snapshots.
 * @param array<string, mixed>             $options Filtering, clock, directory, and pagination options.
 * @return array<string, mixed>
 */
function wp_mem_guests_build_inventory( array $pages, array $options = array() ): array {
	$now       = isset( $options['now'] ) ? wp_mem_guests_absint( $options['now'] ) : time();
	$state_f   = strtolower( trim( (string) ( $options['state'] ?? 'all' ) ) );
	$guest_f   = strtolower( trim( (string) ( $options['guest'] ?? '' ) ) );
	$page_f    = wp_mem_guests_absint( $options['pageId'] ?? 0 );
	$source_f  = strtolower( trim( (string) ( $options['source'] ?? '' ) ) );
	$page_num  = max( 1, wp_mem_guests_absint( $options['page'] ?? 1 ) );
	$per_page  = wp_mem_guests_absint( $options['perPage'] ?? WP_MEM_GUESTS_DEFAULT_PER_PAGE );
	$per_page  = max( 1, min( WP_MEM_GUESTS_MAX_PER_PAGE, $per_page ) );

	if ( ! in_array( $state_f, array( 'all', 'active', 'pending', 'ended', 'open' ), true ) ) {
		$state_f = 'all';
	}
	if ( '' !== $source_f && ! in_array( $source_f, array( 'invite', 'direct', 'link' ), true ) ) {
		$source_f = '';
	}

	$directory = wp_mem_guests_build_user_directory(
		$pages,
		is_array( $options['users'] ?? null ) ? $options['users'] : array(),
		is_array( $options['usersByEmail'] ?? null ) ? $options['usersByEmail'] : array()
	);
	$users     = $directory['users'];
	$by_email  = $directory['byEmail'];

	$all_entries = array();

	foreach ( $pages as $page ) {
		if ( ! wp_mem_guests_is_manageable_page_snapshot( $page ) ) {
			continue;
		}
		$page_id = wp_mem_guests_absint( $page['id'] );
		if ( $page_f > 0 && $page_id !== $page_f ) {
			continue;
		}
		$post_type  = (string) $page['postType'];
		$raw_title  = trim( (string) ( $page['title'] ?? '' ) );
		$page_title = '' !== $raw_title ? $raw_title : wp_mem_guests_default_title( $post_type );

		$grants            = is_array( $page['grants'] ?? null ) ? $page['grants'] : array();
		$invites           = is_array( $page['invites'] ?? null ) ? $page['invites'] : array();
		$linked_invite_ids = array();

		foreach ( $grants as $grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			$record_id = trim( (string) ( $grant['id'] ?? '' ) );
			if ( '' === $record_id ) {
				continue;
			}
			$grant_page_id = wp_mem_guests_absint( $grant['page_id'] ?? $page_id );
			if ( $grant_page_id !== $page_id ) {
				continue;
			}

			$level = wp_mem_guests_normalize_level( $grant['level'] ?? 'view' );
			if ( '' === $level ) {
				$level = 'view';
			}
			$source     = wp_mem_guests_normalize_source( $grant['source'] ?? 'direct' );
			$invite_id  = trim( (string) ( $grant['invite_id'] ?? '' ) );
			$uid        = wp_mem_guests_absint( $grant['user_id'] ?? 0 );
			$raw_email  = wp_mem_guests_normalize_email( $grant['email'] ?? '' );
			$user_info  = $uid > 0 && isset( $users[ $uid ] ) ? $users[ $uid ] : null;
			if ( ! $user_info && '' !== $raw_email && isset( $by_email[ $raw_email ] ) ) {
				$user_info = $by_email[ $raw_email ];
				if ( 0 === $uid ) {
					$uid = (int) $user_info['id'];
				}
			}

			$email = ( $user_info && '' !== $user_info['email'] ) ? $user_info['email'] : $raw_email;
			$name  = ( $user_info && '' !== $user_info['name'] ) ? $user_info['name'] : ( '' !== $email ? $email : 'Guest #' . $uid );

			$granted_at = wp_mem_guests_absint( $grant['granted_at'] ?? 0 );
			$expires_at = wp_mem_guests_absint( $grant['expires_at'] ?? 0 );
			$revoked_at = wp_mem_guests_absint( $grant['revoked_at'] ?? 0 );

			if ( $revoked_at > 0 ) {
				$state        = 'ended';
				$state_reason = 'revoked';
				$ended_at     = $revoked_at;
				$revocable    = false;
			} elseif ( $expires_at > 0 && $expires_at <= $now ) {
				$state        = 'ended';
				$state_reason = 'expired';
				$ended_at     = $expires_at;
				$revocable    = false;
			} else {
				$state        = 'active';
				$state_reason = 'active';
				$ended_at     = 0;
				$revocable    = true;
			}

			if ( '' !== $invite_id ) {
				$linked_invite_ids[ $invite_id ] = true;
			}

			$guest_key     = wp_mem_guests_canonical_key( $uid, $email, $record_id );
			$all_entries[] = array(
				'entryId'     => 'grant:' . $page_id . ':' . $record_id,
				'recordKind'  => 'grant',
				'recordId'    => $record_id,
				'pageId'      => $page_id,
				'pageTitle'   => $page_title,
				'pageType'    => $post_type,
				'guestKey'    => $guest_key,
				'userId'      => $uid,
				'guestName'   => $name,
				'guestEmail'  => $email,
				'level'       => $level,
				'source'      => $source,
				'state'       => $state,
				'stateReason' => $state_reason,
				'createdAt'   => gmdate( 'c', $granted_at > 0 ? $granted_at : $now ),
				'expiresAt'   => wp_mem_guests_iso_or_null( $expires_at ),
				'endedAt'     => wp_mem_guests_iso_or_null( $ended_at ),
				'revocable'   => $revocable,
				'_sortTs'     => $granted_at,
			);
		}

		foreach ( $invites as $invite ) {
			if ( ! is_array( $invite ) ) {
				continue;
			}
			$record_id = trim( (string) ( $invite['id'] ?? '' ) );
			if ( '' === $record_id ) {
				continue;
			}
			$invite_page_id = wp_mem_guests_absint( $invite['page_id'] ?? $page_id );
			if ( $invite_page_id !== $page_id ) {
				continue;
			}

			// Avoid duplicating an accepted invitation already tracked by its redeemed grant.
			if ( isset( $linked_invite_ids[ $record_id ] ) ) {
				continue;
			}

			$level = wp_mem_guests_normalize_level( $invite['level'] ?? 'view' );
			if ( '' === $level ) {
				$level = 'view';
			}

			$raw_status  = strtolower( trim( (string) ( $invite['status'] ?? 'pending' ) ) );
			$created_at  = wp_mem_guests_absint( $invite['created_at'] ?? 0 );
			$expires_at  = wp_mem_guests_absint( $invite['expires_at'] ?? 0 );
			$revoked_at  = wp_mem_guests_absint( $invite['revoked_at'] ?? 0 );
			$accepted_at = wp_mem_guests_absint( $invite['accepted_at'] ?? 0 );
			$accepted_by = wp_mem_guests_absint( $invite['accepted_by'] ?? 0 );
			$raw_email   = wp_mem_guests_normalize_email( $invite['email'] ?? '' );

			$user_info = null;
			if ( $accepted_by > 0 && isset( $users[ $accepted_by ] ) ) {
				$user_info = $users[ $accepted_by ];
			} elseif ( '' !== $raw_email && isset( $by_email[ $raw_email ] ) ) {
				$user_info = $by_email[ $raw_email ];
			}

			$uid   = $user_info ? (int) $user_info['id'] : $accepted_by;
			$email = '' !== $raw_email ? $raw_email : ( $user_info ? $user_info['email'] : '' );
			$name  = ( $user_info && '' !== $user_info['name'] ) ? $user_info['name'] : ( '' !== $email ? $email : 'Invited guest' );

			if ( $revoked_at > 0 || 'revoked' === $raw_status ) {
				$state        = 'ended';
				$state_reason = 'revoked';
				$ended_at     = $revoked_at > 0 ? $revoked_at : $created_at;
				$revocable    = false;
			} elseif ( 'accepted' === $raw_status ) {
				$state        = 'ended';
				$state_reason = 'revoked';
				$ended_at     = $accepted_at > 0 ? $accepted_at : $created_at;
				$revocable    = false;
			} elseif ( $expires_at > 0 && $expires_at <= $now ) {
				$state        = 'ended';
				$state_reason = 'expired';
				$ended_at     = $expires_at;
				$revocable    = false;
			} else {
				$state        = 'pending';
				$state_reason = 'pending';
				$ended_at     = 0;
				$revocable    = true;
			}

			$guest_key     = wp_mem_guests_canonical_key( $uid, $email, $record_id );
			$all_entries[] = array(
				'entryId'     => 'invite:' . $page_id . ':' . $record_id,
				'recordKind'  => 'invite',
				'recordId'    => $record_id,
				'pageId'      => $page_id,
				'pageTitle'   => $page_title,
				'pageType'    => $post_type,
				'guestKey'    => $guest_key,
				'userId'      => $uid,
				'guestName'   => $name,
				'guestEmail'  => $email,
				'level'       => $level,
				'source'      => 'invite',
				'state'       => $state,
				'stateReason' => $state_reason,
				'createdAt'   => gmdate( 'c', $created_at > 0 ? $created_at : $now ),
				'expiresAt'   => wp_mem_guests_iso_or_null( $expires_at ),
				'endedAt'     => wp_mem_guests_iso_or_null( $ended_at ),
				'revocable'   => $revocable,
				'_sortTs'     => $created_at,
			);
		}
	}

	// Apply non-state filters first so counts accurately reflect active/pending/ended totals.
	$scoped = array();
	foreach ( $all_entries as $entry ) {
		if ( '' !== $source_f && $entry['source'] !== $source_f ) {
			continue;
		}
		if ( '' !== $guest_f ) {
			$matches_guest = (
				strtolower( $entry['guestKey'] ) === $guest_f
				|| strtolower( $entry['guestEmail'] ) === $guest_f
				|| ( $entry['userId'] > 0 && (string) $entry['userId'] === $guest_f )
				|| false !== strpos( strtolower( $entry['guestEmail'] ), $guest_f )
				|| false !== strpos( strtolower( $entry['guestName'] ), $guest_f )
			);
			if ( ! $matches_guest ) {
				continue;
			}
		}
		$scoped[] = $entry;
	}

	$counts = array(
		'total'   => count( $scoped ),
		'active'  => 0,
		'pending' => 0,
		'ended'   => 0,
		'guests'  => 0,
	);
	foreach ( $scoped as $entry ) {
		if ( isset( $counts[ $entry['state'] ] ) ) {
			++$counts[ $entry['state'] ];
		}
	}

	$filtered = array();
	foreach ( $scoped as $entry ) {
		if ( 'open' === $state_f && 'ended' === $entry['state'] ) {
			continue;
		}
		if ( in_array( $state_f, array( 'active', 'pending', 'ended' ), true ) && $entry['state'] !== $state_f ) {
			continue;
		}
		$filtered[] = $entry;
	}

	// Deterministic sort: active -> pending -> ended, newest first, pageId asc, entryId asc.
	usort(
		$filtered,
		static function ( mixed $a, mixed $b ): mixed {
			$pa = wp_mem_guests_state_priority( $a['state'] );
			$pb = wp_mem_guests_state_priority( $b['state'] );
			if ( $pa !== $pb ) {
				return $pa <=> $pb;
			}
			if ( $a['_sortTs'] !== $b['_sortTs'] ) {
				return $b['_sortTs'] <=> $a['_sortTs'];
			}
			if ( $a['pageId'] !== $b['pageId'] ) {
				return $a['pageId'] <=> $b['pageId'];
			}
			return strcmp( $a['entryId'], $b['entryId'] );
		}
	);

	// Group guest summaries from the filtered entries so the summary list matches active filters.
	$guest_map = array();
	foreach ( $filtered as $entry ) {
		$key = $entry['guestKey'];
		if ( ! isset( $guest_map[ $key ] ) ) {
			$entry_uid  = (int) $entry['userId'];
			$dir_info   = $entry_uid > 0 && isset( $users[ $entry_uid ] )
				? $users[ $entry_uid ]
				: ( '' !== $entry['guestEmail'] && isset( $by_email[ $entry['guestEmail'] ] ) ? $by_email[ $entry['guestEmail'] ] : null );
			$is_guest   = $entry_uid > 0 && is_array( $dir_info ) && ! empty( $dir_info['isGuestAccount'] );
			$acct_scope = $entry_uid > 0 ? ( $is_guest ? 'guest' : 'member' ) : 'invited';
			$guest_map[ $key ] = array(
				'guestKey'       => $key,
				'userId'         => $entry_uid,
				'name'           => $entry['guestName'],
				'email'          => $entry['guestEmail'],
				'accountScope'   => $acct_scope,
				'isGuestAccount' => $is_guest,
				'status'         => 'ended',
				'activeCount'    => 0,
				'pendingCount'   => 0,
				'endedCount'     => 0,
				'revocableCount' => 0,
				'pageCount'      => 0,
				'highestLevel'   => '',
				'sources'        => array(),
				'_pages'         => array(),
				'_openPages'     => array(),
			);
		}

		$g = &$guest_map[ $key ];
		if ( '' === $g['email'] && '' !== $entry['guestEmail'] ) {
			$g['email'] = $entry['guestEmail'];
		}
		if ( ( '' === $g['name'] || $g['name'] === $g['email'] ) && '' !== $entry['guestName'] ) {
			$g['name'] = $entry['guestName'];
		}
		if ( 'active' === $entry['state'] ) {
			++$g['activeCount'];
			$g['_openPages'][ $entry['pageId'] ] = true;
		} elseif ( 'pending' === $entry['state'] ) {
			++$g['pendingCount'];
			$g['_openPages'][ $entry['pageId'] ] = true;
		} else {
			++$g['endedCount'];
		}
		if ( $entry['revocable'] ) {
			++$g['revocableCount'];
		}
		if ( 'ended' !== $entry['state'] && wp_mem_guests_level_rank( $entry['level'] ) > wp_mem_guests_level_rank( $g['highestLevel'] ) ) {
			$g['highestLevel'] = $entry['level'];
		}
		$g['sources'][ $entry['source'] ] = true;

		$pid = $entry['pageId'];
		if ( ! isset( $g['_pages'][ $pid ] ) ) {
			$g['_pages'][ $pid ] = array(
				'pageId'      => $pid,
				'pageTitle'   => $entry['pageTitle'],
				'pageType'    => $entry['pageType'],
				'level'       => $entry['level'],
				'state'       => $entry['state'],
				'recordCount' => 1,
			);
		} else {
			++$g['_pages'][ $pid ]['recordCount'];
			if ( wp_mem_guests_state_priority( $entry['state'] ) < wp_mem_guests_state_priority( $g['_pages'][ $pid ]['state'] ) ) {
				$g['_pages'][ $pid ]['state'] = $entry['state'];
			}
			if ( 'ended' !== $entry['state'] && wp_mem_guests_level_rank( $entry['level'] ) > wp_mem_guests_level_rank( $g['_pages'][ $pid ]['level'] ) ) {
				$g['_pages'][ $pid ]['level'] = $entry['level'];
			}
		}
		unset( $g );
	}

	$guests = array();
	foreach ( $guest_map as $g ) {
		if ( $g['activeCount'] > 0 ) {
			$g['status'] = 'active';
		} elseif ( $g['pendingCount'] > 0 ) {
			$g['status'] = 'pending';
		} else {
			$g['status'] = 'ended';
		}
		$g['pageCount'] = count( $g['_openPages'] );
		$sources        = array_keys( $g['sources'] );
		sort( $sources, SORT_STRING );
		$g['sources'] = $sources;
		$pages_list   = array_values( $g['_pages'] );
		usort(
			$pages_list,
			static function ( mixed $a, mixed $b ): mixed {
				$pa = wp_mem_guests_state_priority( $a['state'] );
				$pb = wp_mem_guests_state_priority( $b['state'] );
				if ( $pa !== $pb ) {
					return $pa <=> $pb;
				}
				return $a['pageId'] <=> $b['pageId'];
			}
		);
		$g['pages'] = $pages_list;
		unset( $g['_pages'], $g['_openPages'] );
		$guests[] = $g;
	}

	usort(
		$guests,
		static function ( mixed $a, mixed $b ): mixed {
			$pa = wp_mem_guests_state_priority( $a['status'] );
			$pb = wp_mem_guests_state_priority( $b['status'] );
			if ( $pa !== $pb ) {
				return $pa <=> $pb;
			}
			$cmp = strcasecmp( $a['name'], $b['name'] );
			if ( 0 !== $cmp ) {
				return $cmp;
			}
			return strcmp( $a['guestKey'], $b['guestKey'] );
		}
	);

	$all_guest_keys = array();
	foreach ( $scoped as $entry ) {
		$all_guest_keys[ $entry['guestKey'] ] = true;
	}
	$counts['guests'] = count( $all_guest_keys );

	$total_items = count( $filtered );
	$total_pages = $total_items > 0 ? (int) ceil( $total_items / $per_page ) : 1;
	$offset      = ( $page_num - 1 ) * $per_page;
	$slice       = array_slice( $filtered, $offset, $per_page );

	$items = array();
	foreach ( $slice as $entry ) {
		unset( $entry['_sortTs'] );
		$items[] = $entry;
	}

	return array(
		'items'      => $items,
		'guests'     => $guests,
		'counts'     => $counts,
		'pagination' => array(
			'page'       => $page_num,
			'perPage'    => $per_page,
			'totalItems' => $total_items,
			'totalPages' => $total_pages,
			'hasMore'    => $page_num < $total_pages,
		),
	);
}

/**
 * Determine whether a user still holds any active grant on a page given a grants list.
 *
 * @param array<int, array<string, mixed>> $grants  Grants array for the page.
 * @param int                              $now     Current timestamp.
 */
function wp_mem_guests_has_active_grant( array $grants, int $page_id, int $user_id, int $now ): bool {
	$page_id = wp_mem_guests_absint( $page_id );
	$user_id = wp_mem_guests_absint( $user_id );
	if ( $page_id <= 0 || $user_id <= 0 ) {
		return false;
	}
	foreach ( $grants as $grant ) {
		if ( ! is_array( $grant ) ) {
			continue;
		}
		if ( wp_mem_guests_absint( $grant['page_id'] ?? $page_id ) !== $page_id ) {
			continue;
		}
		if ( wp_mem_guests_absint( $grant['user_id'] ?? 0 ) !== $user_id ) {
			continue;
		}
		if ( ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		$expires_at = wp_mem_guests_absint( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		return true;
	}
	return false;
}

/**
 * Pure single-record revocation for a manageable page snapshot.
 *
 * Enforces per-page authorization, preserves unrelated guests/grants/accounts,
 * handles stale retries idempotently, and computes exact shared-index & token
 * cleanup instructions.
 *
 * @param array<string, mixed> $page        Page snapshot.
 * @param string               $record_kind 'grant' or 'invite'.
 * @param string               $record_id   Target record ID.
 * @param int                  $now         Current timestamp (0 defaults to time()).
 * @return array<string, mixed>
 */
function wp_mem_guests_revoke_single( array $page, string $record_kind, string $record_id, int $now = 0 ): array {
	$now         = $now > 0 ? wp_mem_guests_absint( $now ) : time();
	$record_kind = strtolower( trim( (string) $record_kind ) );
	$record_id   = trim( (string) $record_id );

	if ( ! wp_mem_guests_is_manageable_page_snapshot( $page ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_forbidden',
			'message' => 'You do not have permission to manage guest access on this page.',
		);
	}

	if ( ! in_array( $record_kind, array( 'grant', 'invite' ), true ) || '' === $record_id ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_record',
			'message' => 'Specify a valid grant or invitation identifier.',
		);
	}

	$page_id             = wp_mem_guests_absint( $page['id'] );
	$grants              = is_array( $page['grants'] ?? null ) ? array_values( $page['grants'] ) : array();
	$invites             = is_array( $page['invites'] ?? null ) ? array_values( $page['invites'] ) : array();
	$previous_grants     = $grants;
	$previous_invites    = $invites;
	$grants_changed      = false;
	$invites_changed     = false;
	$removed_hashes      = array();
	$affected_user_ids   = array();
	$remove_shared_users = array();

	if ( 'grant' === $record_kind ) {
		$found_index = -1;
		foreach ( $grants as $idx => $grant ) {
			if ( is_array( $grant ) && (string) ( $grant['id'] ?? '' ) === $record_id ) {
				$found_index = $idx;
				break;
			}
		}

		if ( $found_index < 0 ) {
			return array(
				'ok'      => false,
				'status'  => 404,
				'code'    => 'wp_mem_not_found',
				'message' => 'Access grant not found on this page.',
			);
		}

		$target_grant = $grants[ $found_index ];
		$target_uid   = wp_mem_guests_absint( $target_grant['user_id'] ?? 0 );
		$revoked_at   = wp_mem_guests_absint( $target_grant['revoked_at'] ?? 0 );
		$expires_at   = wp_mem_guests_absint( $target_grant['expires_at'] ?? 0 );
		$invite_id    = trim( (string) ( $target_grant['invite_id'] ?? '' ) );

		if ( $revoked_at > 0 || ( $expires_at > 0 && $expires_at <= $now ) ) {
			// If a previous attempt revoked the grant before its originating invite
			// finished saving or before a post-invite sweep revoked a racing grant,
			// allow retrying the same grant revocation to finish cleanup.
			if ( $revoked_at > 0 && '' !== $invite_id ) {
				foreach ( $grants as &$sibling_grant ) {
					if ( is_array( $sibling_grant ) && (string) ( $sibling_grant['invite_id'] ?? '' ) === $invite_id && empty( $sibling_grant['revoked_at'] ) ) {
						$sg_exp = wp_mem_guests_absint( $sibling_grant['expires_at'] ?? 0 );
						if ( 0 === $sg_exp || $sg_exp > $now ) {
							$sibling_grant['revoked_at'] = $now;
							$grants_changed              = true;
							$sg_uid                      = wp_mem_guests_absint( $sibling_grant['user_id'] ?? 0 );
							if ( $sg_uid > 0 ) {
								$affected_user_ids[] = $sg_uid;
							}
						}
					}
				}
				unset( $sibling_grant );

				foreach ( $invites as &$invite ) {
					if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $invite_id ) {
						if ( empty( $invite['revoked_at'] ) || 'revoked' !== ( $invite['status'] ?? '' ) ) {
							$invite['status']     = 'revoked';
							$invite['revoked_at'] = $now;
							$invites_changed      = true;
							$hash                 = (string) ( $invite['token_hash'] ?? '' );
							if ( '' !== $hash ) {
								$removed_hashes[] = $hash;
							}
						}
						break;
					}
				}
				unset( $invite );
			}

			$any_changed = $grants_changed || $invites_changed;
			foreach ( array_unique( $affected_user_ids ) as $auid ) {
				if ( ! wp_mem_guests_has_active_grant( $grants, $page_id, $auid, $now ) ) {
					$remove_shared_users[] = $auid;
				}
			}

			$retained = $target_uid > 0 && wp_mem_guests_has_active_grant( $grants, $page_id, $target_uid, $now );
			return array(
				'ok'                 => true,
				'revoked'            => $any_changed,
				'alreadyEnded'       => ! $any_changed,
				'pageId'             => $page_id,
				'recordKind'         => 'grant',
				'recordId'           => $record_id,
				'state'              => 'ended',
				'stateReason'        => $revoked_at > 0 ? 'revoked' : 'expired',
				'retainedPageAccess' => $retained,
				'accountPreserved'   => true,
				'grantsChanged'      => $grants_changed,
				'invitesChanged'     => $invites_changed,
				'grants'             => $grants,
				'invites'            => $invites,
				'previousGrants'     => $previous_grants,
				'previousInvites'    => $previous_invites,
				'removedTokenHashes' => array_values( array_unique( $removed_hashes ) ),
				'affectedUserIds'    => array_values( array_unique( $affected_user_ids ) ),
				'removeSharedUsers'  => array_values( array_unique( $remove_shared_users ) ),
			);
		}

		$grants[ $found_index ]['revoked_at'] = $now;
		$grants_changed                       = true;
		if ( $target_uid > 0 ) {
			$affected_user_ids[] = $target_uid;
		}

		// Also invalidate the originating invite if this grant came from an invitation.
		if ( '' !== $invite_id ) {
			foreach ( $invites as &$invite ) {
				if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $invite_id ) {
					if ( empty( $invite['revoked_at'] ) || 'revoked' !== ( $invite['status'] ?? '' ) ) {
						$invite['status']     = 'revoked';
						$invite['revoked_at'] = $now;
						$invites_changed      = true;
					}
					$hash = (string) ( $invite['token_hash'] ?? '' );
					if ( '' !== $hash ) {
						$removed_hashes[] = $hash;
					}
					break;
				}
			}
			unset( $invite );
		}

		$retained = $target_uid > 0 && wp_mem_guests_has_active_grant( $grants, $page_id, $target_uid, $now );
		if ( $target_uid > 0 && ! $retained ) {
			$remove_shared_users[] = $target_uid;
		}

		return array(
			'ok'                 => true,
			'revoked'            => true,
			'alreadyEnded'       => false,
			'pageId'             => $page_id,
			'recordKind'         => 'grant',
			'recordId'           => $record_id,
			'state'              => 'ended',
			'stateReason'        => 'revoked',
			'retainedPageAccess' => $retained,
			'accountPreserved'   => true,
			'grantsChanged'      => $grants_changed,
			'invitesChanged'     => $invites_changed,
			'grants'             => $grants,
			'invites'            => $invites,
			'previousGrants'     => $previous_grants,
			'previousInvites'    => $previous_invites,
			'removedTokenHashes' => array_values( array_unique( $removed_hashes ) ),
			'affectedUserIds'    => array_values( array_unique( $affected_user_ids ) ),
			'removeSharedUsers'  => array_values( array_unique( $remove_shared_users ) ),
		);
	}

	$found_index = -1;
	foreach ( $invites as $idx => $invite ) {
		if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $record_id ) {
			$found_index = $idx;
			break;
		}
	}

	if ( $found_index < 0 ) {
		return array(
			'ok'      => false,
			'status'  => 404,
			'code'    => 'wp_mem_not_found',
			'message' => 'Invitation not found on this page.',
		);
	}

	$target_invite = $invites[ $found_index ];
	$raw_status    = strtolower( trim( (string) ( $target_invite['status'] ?? 'pending' ) ) );
	$revoked_at    = wp_mem_guests_absint( $target_invite['revoked_at'] ?? 0 );
	$expires_at    = wp_mem_guests_absint( $target_invite['expires_at'] ?? 0 );
	$is_expired    = 'pending' === $raw_status && $expires_at > 0 && $expires_at <= $now;
	$is_revoked    = $revoked_at > 0 || 'revoked' === $raw_status;

	foreach ( $grants as &$grant ) {
		if ( is_array( $grant ) && (string) ( $grant['invite_id'] ?? '' ) === $record_id && empty( $grant['revoked_at'] ) ) {
			$g_exp = wp_mem_guests_absint( $grant['expires_at'] ?? 0 );
			if ( 0 === $g_exp || $g_exp > $now ) {
				$grant['revoked_at'] = $now;
				$grants_changed      = true;
				$uid                 = wp_mem_guests_absint( $grant['user_id'] ?? 0 );
				if ( $uid > 0 ) {
					$affected_user_ids[] = $uid;
				}
			}
		}
	}
	unset( $grant );

	if ( ( $is_revoked || $is_expired ) && ! $grants_changed ) {
		$accepted_by = wp_mem_guests_absint( $target_invite['accepted_by'] ?? 0 );
		$retained    = $accepted_by > 0 && wp_mem_guests_has_active_grant( $grants, $page_id, $accepted_by, $now );
		return array(
			'ok'                 => true,
			'revoked'            => false,
			'alreadyEnded'       => true,
			'pageId'             => $page_id,
			'recordKind'         => 'invite',
			'recordId'           => $record_id,
			'state'              => 'ended',
			'stateReason'        => $is_revoked ? 'revoked' : 'expired',
			'retainedPageAccess' => $retained,
			'accountPreserved'   => true,
			'grantsChanged'      => false,
			'invitesChanged'     => false,
			'grants'             => $grants,
			'invites'            => $invites,
			'previousGrants'     => $previous_grants,
			'previousInvites'    => $previous_invites,
			'removedTokenHashes' => array(),
			'affectedUserIds'    => array(),
			'removeSharedUsers'  => array(),
		);
	}

	if ( ! $is_revoked ) {
		$invites[ $found_index ]['status']     = 'revoked';
		$invites[ $found_index ]['revoked_at'] = $now;
		$invites_changed                       = true;
	}

	$hash = (string) ( $target_invite['token_hash'] ?? '' );
	if ( '' !== $hash ) {
		$removed_hashes[] = $hash;
	}

	$retained = false;
	foreach ( array_unique( $affected_user_ids ) as $uid ) {
		if ( wp_mem_guests_has_active_grant( $grants, $page_id, $uid, $now ) ) {
			$retained = true;
		} else {
			$remove_shared_users[] = $uid;
		}
	}

	return array(
		'ok'                 => true,
		'revoked'            => true,
		'alreadyEnded'       => false,
		'pageId'             => $page_id,
		'recordKind'         => 'invite',
		'recordId'           => $record_id,
		'state'              => 'ended',
		'stateReason'        => 'revoked',
		'retainedPageAccess' => $retained,
		'accountPreserved'   => true,
		'grantsChanged'      => $grants_changed,
		'invitesChanged'     => $invites_changed,
		'grants'             => $grants,
		'invites'            => $invites,
		'previousGrants'     => $previous_grants,
		'previousInvites'    => $previous_invites,
		'removedTokenHashes' => array_values( array_unique( $removed_hashes ) ),
		'affectedUserIds'    => array_values( array_unique( $affected_user_ids ) ),
		'removeSharedUsers'  => array_values( array_unique( $remove_shared_users ) ),
	);
}

/**
 * Parse and enrich a bulk revocation target (`guestKey`, `userId`, `email`).
 *
 * @param array<string, mixed> $target    Target criteria.
 * @param array<string, mixed> $directory Result of wp_mem_guests_build_user_directory().
 * @return array{valid: bool, userId: int, email: string}
 */
function wp_mem_guests_resolve_target( array $target, array $directory ): array {
	$user_id   = wp_mem_guests_absint( $target['userId'] ?? 0 );
	$email     = wp_mem_guests_normalize_email( $target['email'] ?? '' );
	$guest_key = trim( (string) ( $target['guestKey'] ?? '' ) );

	if ( '' !== $guest_key ) {
		if ( 0 === strpos( $guest_key, 'user:' ) ) {
			$parsed_id = wp_mem_guests_absint( substr( $guest_key, 5 ) );
			if ( $parsed_id > 0 && 0 === $user_id ) {
				$user_id = $parsed_id;
			}
		} elseif ( 0 === strpos( $guest_key, 'email:' ) ) {
			$parsed_email = wp_mem_guests_normalize_email( substr( $guest_key, 6 ) );
			if ( '' !== $parsed_email && '' === $email ) {
				$email = $parsed_email;
			}
		}
	}

	if ( $user_id > 0 && '' === $email && isset( $directory['users'][ $user_id ] ) ) {
		$email = (string) ( $directory['users'][ $user_id ]['email'] ?? '' );
	}
	if ( '' !== $email && 0 === $user_id && isset( $directory['byEmail'][ $email ] ) ) {
		$user_id = wp_mem_guests_absint( $directory['byEmail'][ $email ]['id'] ?? 0 );
	}

	return array(
		'valid'  => ( $user_id > 0 || '' !== $email ),
		'userId' => $user_id,
		'email'  => $email,
	);
}

/**
 * Check whether a grant belongs to a resolved revocation target.
 *
 * @param array<string, mixed> $grant     Grant record.
 * @param array<string, mixed> $resolved  Resolved target (`userId`, `email`).
 * @param array<string, mixed> $directory User directory.
 */
function wp_mem_guests_grant_matches_target( array $grant, array $resolved, array $directory ): bool {
	$target_uid   = (int) $resolved['userId'];
	$target_email = (string) $resolved['email'];
	$grant_uid    = wp_mem_guests_absint( $grant['user_id'] ?? 0 );
	$grant_email  = wp_mem_guests_normalize_email( $grant['email'] ?? '' );
	$user_email   = $grant_uid > 0 && isset( $directory['users'][ $grant_uid ] )
		? (string) ( $directory['users'][ $grant_uid ]['email'] ?? '' )
		: '';

	if ( $target_uid > 0 && $grant_uid > 0 ) {
		return $grant_uid === $target_uid;
	}
	if ( '' !== $target_email ) {
		return $grant_email === $target_email || ( '' !== $user_email && $user_email === $target_email );
	}
	return false;
}

/**
 * Check whether an invite belongs to a resolved revocation target.
 *
 * @param array<string, mixed> $invite    Invite record.
 * @param array<string, mixed> $resolved  Resolved target (`userId`, `email`).
 * @param array<string, mixed> $directory User directory.
 */
function wp_mem_guests_invite_matches_target( array $invite, array $resolved, array $directory ): bool {
	$target_uid   = (int) $resolved['userId'];
	$target_email = (string) $resolved['email'];
	$invite_email = wp_mem_guests_normalize_email( $invite['email'] ?? '' );
	$accepted_by  = wp_mem_guests_absint( $invite['accepted_by'] ?? 0 );

	if ( '' !== $target_email && '' !== $invite_email && $invite_email === $target_email ) {
		return true;
	}
	if ( $target_uid > 0 && $accepted_by > 0 && $accepted_by === $target_uid ) {
		return true;
	}
	if ( $target_uid > 0 && '' !== $invite_email && isset( $directory['byEmail'][ $invite_email ] ) ) {
		return wp_mem_guests_absint( $directory['byEmail'][ $invite_email ]['id'] ?? 0 ) === $target_uid;
	}
	return false;
}

/**
 * Inspect fresh manageable object snapshots with the same inventory rules to find
 * any remaining active grants or pending invitations for a resolved target guest.
 *
 * @param array<int, array<string, mixed>> $pages     Manageable object snapshots.
 * @param array{valid: bool, userId: int, email: string} $resolved Resolved target identity.
 * @param array<string, mixed>             $directory User directory.
 * @param int                              $now       Current Unix timestamp.
 * @return array{remainingCount: int, remainingPages: array<int, array<string, mixed>>}
 */
function wp_mem_guests_find_remaining_open_access( array $pages, array $resolved, array $directory, int $now = 0 ): array {
	$now = $now > 0 ? wp_mem_guests_absint( $now ) : time();
	if ( empty( $resolved['valid'] ) ) {
		return array(
			'remainingCount' => 0,
			'remainingPages' => array(),
		);
	}

	$by_page = array();
	$total   = 0;

	foreach ( $pages as $page ) {
		if ( ! wp_mem_guests_is_manageable_page_snapshot( $page ) ) {
			continue;
		}
		$page_id    = wp_mem_guests_absint( $page['id'] );
		$post_type  = (string) ( $page['postType'] ?? 'page' );
		$raw_title  = trim( (string) ( $page['title'] ?? '' ) );
		$page_title = '' !== $raw_title ? $raw_title : wp_mem_guests_default_title( $post_type );
		$grants     = is_array( $page['grants'] ?? null ) ? $page['grants'] : array();
		$invites    = is_array( $page['invites'] ?? null ) ? $page['invites'] : array();

		$open_count = 0;
		foreach ( $grants as $grant ) {
			if ( ! is_array( $grant ) || wp_mem_guests_absint( $grant['page_id'] ?? $page_id ) !== $page_id ) {
				continue;
			}
			if ( ! wp_mem_guests_grant_matches_target( $grant, $resolved, $directory ) ) {
				continue;
			}
			if ( ! empty( $grant['revoked_at'] ) ) {
				continue;
			}
			$expires_at = wp_mem_guests_absint( $grant['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			++$open_count;
		}

		foreach ( $invites as $invite ) {
			if ( ! is_array( $invite ) || wp_mem_guests_absint( $invite['page_id'] ?? $page_id ) !== $page_id ) {
				continue;
			}
			if ( ! wp_mem_guests_invite_matches_target( $invite, $resolved, $directory ) ) {
				continue;
			}
			$raw_status = strtolower( trim( (string) ( $invite['status'] ?? 'pending' ) ) );
			if ( 'pending' !== $raw_status || ! empty( $invite['revoked_at'] ) ) {
				continue;
			}
			$expires_at = wp_mem_guests_absint( $invite['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			++$open_count;
		}

		if ( $open_count > 0 ) {
			$by_page[ $page_id ] = array(
				'pageId'      => $page_id,
				'pageTitle'   => $page_title,
				'pageType'    => $post_type,
				'recordCount' => $open_count,
			);
			$total += $open_count;
		}
	}

	ksort( $by_page, SORT_NUMERIC );

	return array(
		'remainingCount' => $total,
		'remainingPages' => array_values( $by_page ),
	);
}

/**
 * Pure bulk ("remove all remaining access") revocation across manageable objects.
 *
 * Enforces per-object authorization on every affected object across all supported
 * types, never touches unauthorized/missing/trashed objects or unrelated guests,
 * handles stale retries idempotently, and verifies/reports any remaining access
 * instead of confirming complete removal.
 *
 * @param array<int, array<string, mixed>> $pages        Candidate object snapshots.
 * @param array<string, mixed>             $target       Target guest (`guestKey`, `userId`, `email`).
 * @param callable                         $persist_page Callback `fn(int $page_id, array $change): true|array|WP_Error`.
 * @param array<string, mixed>             $options      Optional `now`, `users`, `usersByEmail`, `verify`.
 * @return array<string, mixed>
 */
function wp_mem_guests_revoke_all( array $pages, array $target, callable $persist_page, array $options = array() ): array {
	$now       = isset( $options['now'] ) ? wp_mem_guests_absint( $options['now'] ) : time();
	$directory = wp_mem_guests_build_user_directory(
		$pages,
		is_array( $options['users'] ?? null ) ? $options['users'] : array(),
		is_array( $options['usersByEmail'] ?? null ) ? $options['usersByEmail'] : array()
	);
	$resolved  = wp_mem_guests_resolve_target( $target, $directory );

	if ( ! $resolved['valid'] ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_missing_target',
			'message' => 'Specify guestKey, userId, or email to revoke guest access.',
		);
	}

	$revoked_grants      = 0;
	$revoked_invites     = 0;
	$matched_ended       = 0;
	$revoked_pages       = array();
	$failed_pages        = array();
	$remaining_by_page   = array();

	foreach ( $pages as $page ) {
		if ( ! wp_mem_guests_is_manageable_page_snapshot( $page ) ) {
			continue;
		}
		$page_id    = wp_mem_guests_absint( $page['id'] );
		$post_type  = (string) ( $page['postType'] ?? 'page' );
		$raw_title  = trim( (string) ( $page['title'] ?? '' ) );
		$page_title = '' !== $raw_title ? $raw_title : wp_mem_guests_default_title( $post_type );
		$grants           = is_array( $page['grants'] ?? null ) ? array_values( $page['grants'] ) : array();
		$invites          = is_array( $page['invites'] ?? null ) ? array_values( $page['invites'] ) : array();
		$previous_grants  = $grants;
		$previous_invites = $invites;

		$page_revoked_grants  = 0;
		$page_revoked_invites = 0;
		$grants_changed       = false;
		$invites_changed      = false;
		$linked_invite_ids    = array();
		$removed_hashes       = array();
		$affected_user_ids    = array();

		foreach ( $grants as &$grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			if ( wp_mem_guests_absint( $grant['page_id'] ?? $page_id ) !== $page_id ) {
				continue;
			}
			if ( ! wp_mem_guests_grant_matches_target( $grant, $resolved, $directory ) ) {
				continue;
			}

			$revoked_at = wp_mem_guests_absint( $grant['revoked_at'] ?? 0 );
			$expires_at = wp_mem_guests_absint( $grant['expires_at'] ?? 0 );
			if ( $revoked_at > 0 || ( $expires_at > 0 && $expires_at <= $now ) ) {
				++$matched_ended;
				continue;
			}

			$grant['revoked_at'] = $now;
			$grants_changed      = true;
			++$page_revoked_grants;

			$uid = wp_mem_guests_absint( $grant['user_id'] ?? 0 );
			if ( $uid > 0 ) {
				$affected_user_ids[] = $uid;
			}
			$inv_id = trim( (string) ( $grant['invite_id'] ?? '' ) );
			if ( '' !== $inv_id ) {
				$linked_invite_ids[ $inv_id ] = true;
			}
		}
		unset( $grant );

		foreach ( $invites as &$invite ) {
			if ( ! is_array( $invite ) ) {
				continue;
			}
			if ( wp_mem_guests_absint( $invite['page_id'] ?? $page_id ) !== $page_id ) {
				continue;
			}
			$inv_id        = trim( (string) ( $invite['id'] ?? '' ) );
			$is_linked     = '' !== $inv_id && isset( $linked_invite_ids[ $inv_id ] );
			$matches_guest = wp_mem_guests_invite_matches_target( $invite, $resolved, $directory );
			if ( ! $is_linked && ! $matches_guest ) {
				continue;
			}

			$raw_status = strtolower( trim( (string) ( $invite['status'] ?? 'pending' ) ) );
			$revoked_at = wp_mem_guests_absint( $invite['revoked_at'] ?? 0 );
			$expires_at = wp_mem_guests_absint( $invite['expires_at'] ?? 0 );
			$is_revoked = $revoked_at > 0 || 'revoked' === $raw_status;
			$is_expired = 'pending' === $raw_status && $expires_at > 0 && $expires_at <= $now;

			if ( $is_revoked || $is_expired ) {
				if ( $matches_guest && ! $is_linked ) {
					++$matched_ended;
				}
				continue;
			}

			$invite['status']     = 'revoked';
			$invite['revoked_at'] = $now;
			$invites_changed      = true;
			if ( 'pending' === $raw_status ) {
				++$page_revoked_invites;
			}
			$hash = (string) ( $invite['token_hash'] ?? '' );
			if ( '' !== $hash ) {
				$removed_hashes[] = $hash;
			}
		}
		unset( $invite );

		if ( ! $grants_changed && ! $invites_changed ) {
			continue;
		}

		$remove_shared_users = array();
		foreach ( array_unique( $affected_user_ids ) as $uid ) {
			if ( ! wp_mem_guests_has_active_grant( $grants, $page_id, $uid, $now ) ) {
				$remove_shared_users[] = $uid;
			}
		}

		$change = array(
			'pageId'             => $page_id,
			'grantsChanged'      => $grants_changed,
			'invitesChanged'     => $invites_changed,
			'grants'             => $grants,
			'invites'            => $invites,
			'previousGrants'     => $previous_grants,
			'previousInvites'    => $previous_invites,
			'linkedInviteIds'    => array_keys( $linked_invite_ids ),
			'removedTokenHashes' => array_values( array_unique( $removed_hashes ) ),
			'affectedUserIds'    => array_values( array_unique( $affected_user_ids ) ),
			'removeSharedUsers'  => array_values( array_unique( $remove_shared_users ) ),
		);

		$outcome = $persist_page( $page_id, $change );
		if ( true === $outcome ) {
			$revoked_grants  += $page_revoked_grants;
			$revoked_invites += $page_revoked_invites;
			$revoked_pages[]  = $page_id;
		} else {
			$err_code = 'wp_mem_persist_failed';
			$err_msg  = 'Failed to save revocation on this page.';
			if ( is_object( $outcome ) && method_exists( $outcome, 'get_error_code' ) && method_exists( $outcome, 'get_error_message' ) ) {
				$err_code = (string) $outcome->get_error_code();
				$err_msg  = (string) $outcome->get_error_message();
			} elseif ( is_array( $outcome ) ) {
				$err_code = (string) ( $outcome['code'] ?? $err_code );
				$err_msg  = (string) ( $outcome['message'] ?? $err_msg );
			}
			$failed_pages[] = array(
				'pageId'  => $page_id,
				'code'    => $err_code,
				'message' => $err_msg,
			);
			$unrevoked = $page_revoked_grants + $page_revoked_invites;
			if ( $unrevoked > 0 ) {
				$remaining_by_page[ $page_id ] = array(
					'pageId'      => $page_id,
					'pageTitle'   => $page_title,
					'pageType'    => $post_type,
					'recordCount' => $unrevoked,
				);
			}
		}
	}

	// Post-revocation verification across the same permission-checked inventory.
	if ( isset( $options['verify'] ) && is_callable( $options['verify'] ) ) {
		$verified = $options['verify']( $resolved, $directory, $now );
		if ( is_array( $verified ) && ! empty( $verified['remainingPages'] ) && is_array( $verified['remainingPages'] ) ) {
			foreach ( $verified['remainingPages'] as $rem ) {
				if ( ! is_array( $rem ) ) {
					continue;
				}
				$rem_pid = wp_mem_guests_absint( $rem['pageId'] ?? 0 );
				$rem_cnt = wp_mem_guests_absint( $rem['recordCount'] ?? 0 );
				if ( $rem_pid <= 0 || $rem_cnt <= 0 ) {
					continue;
				}
				$rem_type  = (string) ( $rem['pageType'] ?? 'page' );
				$rem_title = trim( (string) ( $rem['pageTitle'] ?? '' ) );
				$remaining_by_page[ $rem_pid ] = array(
					'pageId'      => $rem_pid,
					'pageTitle'   => '' !== $rem_title ? $rem_title : wp_mem_guests_default_title( $rem_type ),
					'pageType'    => $rem_type,
					'recordCount' => $rem_cnt,
				);
			}
		}
	}

	ksort( $remaining_by_page, SORT_NUMERIC );
	$remaining_pages = array_values( $remaining_by_page );
	$remaining_count = 0;
	foreach ( $remaining_pages as $rem ) {
		$remaining_count += (int) $rem['recordCount'];
	}

	$revoked_total = $revoked_grants + $revoked_invites;
	$complete      = empty( $failed_pages ) && 0 === $remaining_count;

	return array(
		'ok'               => $complete,
		'complete'         => $complete,
		'partial'          => ! $complete && $revoked_total > 0,
		'alreadyEnded'     => $complete && 0 === $revoked_total && $matched_ended > 0,
		'revokedCount'     => $revoked_total,
		'revokedGrants'    => $revoked_grants,
		'revokedInvites'   => $revoked_invites,
		'revokedPages'     => array_values( array_unique( $revoked_pages ) ),
		'failedPages'      => $failed_pages,
		'remainingCount'   => $remaining_count,
		'remainingPages'   => $remaining_pages,
		'accountPreserved' => true,
	);
}



function wp_mem_guests_can_manage_page( int $page_id, int $user_id ): bool {
	if ( $page_id <= 0 || $user_id <= 0 || ! function_exists( 'wp_mem_sharing_can' ) ) {
		return false;
	}
	if ( function_exists( 'wp_mem_resharing_can_manage_policy' ) ) {
		return wp_mem_sharing_can( $page_id, 'manage_sharing', $user_id );
	}
	$post = get_post( $page_id );
	return $post && wp_mem_sharing_can( $page_id, 'share', $user_id )
		&& ( (int) $post->post_author === $user_id || user_can( $user_id, 'manage_options' ) );
}

/**
 * Determine whether a user can manage sharing on at least one document type.
 *
 * Subscribers (including guests with page-scoped edit grants) return false
 * because page-scoped grants never elevate to sharing/owner capabilities.
 *
 * @param int $user_id Optional user ID (defaults to current user).
 */
function wp_mem_guests_caller_can_manage_any( int $user_id = 0 ): bool {
	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 || ! user_can( $user_id, 'read' ) ) {
		return false;
	}
	foreach ( wp_mem_guests_document_types() as $post_type ) {
		$obj = get_post_type_object( $post_type );
		if ( $obj && ! empty( $obj->cap->edit_posts ) && user_can( $user_id, $obj->cap->edit_posts ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Expose guest management capability flag in workspace config via hook.
 *
 * @param array<string, mixed> $config Workspace config.
 * @return array<string, mixed>
 */
function wp_mem_guests_filter_config( mixed $config ): mixed {
	if ( is_array( $config ) ) {
		$config['canManageGuests'] = wp_mem_guests_caller_can_manage_any();
	}
	return $config;
}

/**
 * Find candidate document IDs that currently have stored grants or invitations.
 *
 * Uses existing postmeta directly in bounded batches and scopes non-administrators
 * to their own authored documents.
 *
 * @param int $page_id   Optional single page ID filter.
 * @param int $caller_id Optional caller user ID (defaults to current user).
 * @return int[]
 */
function wp_mem_guests_find_candidate_page_ids( int $page_id = 0, int $caller_id = 0 ): array {
	$page_id = absint( $page_id );
	if ( $page_id > 0 ) {
		return array( $page_id );
	}

	$caller_id = $caller_id > 0
		? absint( $caller_id )
		: ( function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0 );

	$batch_size  = defined( 'WP_MEM_GUESTS_CANDIDATE_BATCH_SIZE' ) ? (int) WP_MEM_GUESTS_CANDIDATE_BATCH_SIZE : 250;
	$max_batches = defined( 'WP_MEM_GUESTS_CANDIDATE_MAX_BATCHES' ) ? (int) WP_MEM_GUESTS_CANDIDATE_MAX_BATCHES : 20;
	if ( function_exists( 'apply_filters' ) ) {
		$batch_size  = (int) apply_filters( 'wp_mem_guests_candidate_batch_size', $batch_size, $caller_id );
		$max_batches = (int) apply_filters( 'wp_mem_guests_candidate_max_batches', $max_batches, $caller_id );
	}
	$batch_size  = max( 1, min( 500, $batch_size ) );
	$max_batches = max( 1, $max_batches );

	$base_args = array(
		'post_type'              => wp_mem_guests_document_types(),
		'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
		'posts_per_page'         => $batch_size,
		'fields'                 => 'ids',
		'orderby'                => 'ID',
		'order'                  => 'ASC',
		'no_found_rows'          => true,
		'update_post_term_cache' => false,
		'update_post_meta_cache' => false,
		'meta_query'             => array(
			'relation' => 'OR',
			array(
				'key'     => '_wp_mem_sharing_grants',
				'compare' => 'EXISTS',
			),
			array(
				'key'     => '_wp_mem_sharing_invites',
				'compare' => 'EXISTS',
			),
		),
	);

	// Non-administrators can only manage guest access on documents they authored.
	if ( $caller_id > 0 && ( ! function_exists( 'user_can' ) || ! user_can( $caller_id, 'manage_options' ) ) ) {
		$base_args['author'] = $caller_id;
	}

	$ids  = array();
	$seen = array();
	for ( $batch = 1; $batch <= $max_batches; $batch++ ) {
		$query_args          = $base_args;
		$query_args['paged'] = $batch;
		$query               = new WP_Query( $query_args );
		$batch_posts         = is_array( $query->posts ) ? $query->posts : array();
		foreach ( $batch_posts as $raw_id ) {
			$id = absint( $raw_id );
			if ( $id > 0 && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$ids[]       = $id;
			}
		}
		if ( count( $batch_posts ) < $batch_size ) {
			break;
		}
	}

	return $ids;
}

/**
 * Format a WordPress user into the inventory user-directory shape with distinct
 * guest-vs-member scope metadata.
 *
 * @return array{id: int, email: string, name: string, isGuestAccount: bool, accountScope: string}
 */
function wp_mem_guests_format_wp_user( WP_User $user ): array {
	$email    = wp_mem_guests_normalize_email( $user->user_email );
	$is_guest = function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( (int) $user->ID );
	return array(
		'id'             => (int) $user->ID,
		'email'          => $email,
		'name'           => '' !== trim( (string) $user->display_name ) ? (string) $user->display_name : $email,
		'isGuestAccount' => $is_guest,
		'accountScope'   => $is_guest ? 'guest' : 'member',
	);
}

/**
 * Build WordPress-backed page snapshots and user directory scoped strictly to what
 * the caller can manage through wp_mem_guests_can_manage_page().
 *
 * @param int   $caller_id Caller user ID.
 * @param int[] $page_ids  Candidate page IDs.
 * @return array{pages: array<int, array<string, mixed>>, users: array<int, array<string, mixed>>, usersByEmail: array<string, array<string, mixed>>}
 */
function wp_mem_guests_load_wp_context( int $caller_id, array $page_ids ): array {
	$caller_id   = absint( $caller_id );
	$pages       = array();
	$user_ids    = array();
	$emails_seen = array();

	foreach ( $page_ids as $pid ) {
		$pid = absint( $pid );
		if ( $pid <= 0 ) {
			continue;
		}
		if ( ! wp_mem_guests_can_manage_page( $pid, $caller_id ) ) {
			continue;
		}
		$post = get_post( $pid );
		if ( ! ( $post instanceof WP_Post ) ) {
			continue;
		}

		$grants  = wp_mem_sharing_get_grants( $pid );
		$invites = wp_mem_sharing_get_invites( $pid );

		foreach ( $grants as $grant ) {
			if ( is_array( $grant ) ) {
				$uid = absint( $grant['user_id'] ?? 0 );
				if ( $uid > 0 ) {
					$user_ids[ $uid ] = true;
				}
				$em = wp_mem_guests_normalize_email( $grant['email'] ?? '' );
				if ( '' !== $em ) {
					$emails_seen[ $em ] = true;
				}
			}
		}
		foreach ( $invites as $invite ) {
			if ( is_array( $invite ) ) {
				$uid = absint( $invite['accepted_by'] ?? 0 );
				if ( $uid > 0 ) {
					$user_ids[ $uid ] = true;
				}
				$em = wp_mem_guests_normalize_email( $invite['email'] ?? '' );
				if ( '' !== $em ) {
					$emails_seen[ $em ] = true;
				}
			}
		}

		$pages[] = array(
			'id'        => (int) $post->ID,
			'title'     => '' !== trim( $post->post_title ) ? $post->post_title : wp_mem_guests_default_title( $post->post_type, true ),
			'postType'  => (string) $post->post_type,
			'status'    => (string) $post->post_status,
			'exists'    => true,
			'canManage' => true,
			'grants'    => $grants,
			'invites'   => $invites,
		);
	}

	$users          = array();
	$users_by_email = array();

	foreach ( array_keys( $user_ids ) as $uid ) {
		$user = get_userdata( $uid );
		if ( $user instanceof WP_User ) {
			$entry         = wp_mem_guests_format_wp_user( $user );
			$users[ $uid ] = $entry;
			if ( '' !== $entry['email'] ) {
				$users_by_email[ $entry['email'] ] = $entry;
			}
		}
	}

	foreach ( array_keys( $emails_seen ) as $email ) {
		if ( isset( $users_by_email[ $email ] ) ) {
			continue;
		}
		$user = get_user_by( 'email', $email );
		if ( $user instanceof WP_User ) {
			$entry                    = wp_mem_guests_format_wp_user( $user );
			$users[ (int) $user->ID ] = $entry;
			$users_by_email[ $email ] = $entry;
		}
	}

	return array(
		'pages'        => $pages,
		'users'        => $users,
		'usersByEmail' => $users_by_email,
	);
}

/**
 * Purge active editor presence and shared-page index entries for affected users
 * whose access on a page has ended.
 *
 * @param array<string, mixed> $change  Change descriptor containing affectedUserIds.
 */
function wp_mem_guests_cleanup_affected_users( int $page_id, array $change ): void {
	$affected_uids = is_array( $change['affectedUserIds'] ?? null ) ? $change['affectedUserIds'] : array();
	foreach ( array_unique( array_map( 'absint', $affected_uids ) ) as $uid ) {
		if ( $uid <= 0 ) {
			continue;
		}
		if ( ! wp_mem_sharing_can( $page_id, 'edit', $uid ) ) {
			wp_mem_sharing_remove_presence( $page_id, $uid );
		}
		if ( function_exists( 'wp_mem_sharing_reconcile_user_shared_index' ) ) {
			wp_mem_sharing_reconcile_user_shared_index( $uid, $page_id );
		} elseif ( '' === wp_mem_sharing_active_grant_level( $page_id, $uid ) ) {
			wp_mem_sharing_update_user_shared_index( $uid, $page_id, false );
		}
	}
}

/**
 * Persist a page-level revocation change to existing WordPress sharing storage.
 *
 * Re-verifies per-page sharing authorization before every write. Persists grant
 * revocations before invitation updates so access checks fail closed, and
 * passes the expected previous snapshot for compare-and-swap persistence so
 * overlapping revokes cannot restore a revoked grant.
 *
 * @param int                  $caller_id Caller user ID.
 * @param int                  $page_id   Target page ID.
 * @param array<string, mixed> $change    Change descriptor from pure engine.
 * @return true|WP_Error
 */
function wp_mem_guests_persist_wp_change( int $caller_id, int $page_id, array $change ): bool|WP_Error {
	$caller_id = absint( $caller_id );
	$page_id   = absint( $page_id );

	if ( ! wp_mem_guests_can_manage_page( $page_id, $caller_id ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You do not have permission to manage guest access on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$grants_saved = false;

	// Write grants first (with previous-value CAS) so a failed grant write never
	// leaves an accepted invitation cancelled while the active grant stays usable.
	if ( ! empty( $change['grantsChanged'] ) ) {
		$grants      = array_values( $change['grants'] );
		$prev_grants = array_key_exists( 'previousGrants', $change ) && is_array( $change['previousGrants'] )
			? array_values( $change['previousGrants'] )
			: null;
		$saved       = wp_mem_sharing_save_grants( $page_id, $grants, $prev_grants );
		if ( ! $saved || wp_mem_sharing_get_grants( $page_id ) !== $grants ) {
			$current_grants = wp_mem_sharing_get_grants( $page_id );
			$conflict       = ( null !== $prev_grants && $current_grants !== $prev_grants );
			return new WP_Error(
				$conflict ? 'wp_mem_persist_conflict' : 'wp_mem_persist_failed',
				__( 'Guest access changes could not be confirmed. Refresh and retry.', 'wp-mem' ),
				array(
					'status'      => 409,
					'conflict'    => $conflict,
					'grantsSaved' => false,
				)
			);
		}
		$grants_saved = true;
	}

	$revoked_invite_ids = array();
	if ( ! empty( $change['invitesChanged'] ) ) {
		$invites      = array_values( $change['invites'] );
		$prev_invites = array_key_exists( 'previousInvites', $change ) && is_array( $change['previousInvites'] )
			? array_values( $change['previousInvites'] )
			: null;
		foreach ( $invites as $inv ) {
			if ( is_array( $inv ) && ( ! empty( $inv['revoked_at'] ) || 'revoked' === (string) ( $inv['status'] ?? '' ) ) ) {
				$iid = trim( (string) ( $inv['id'] ?? '' ) );
				if ( '' !== $iid ) {
					$revoked_invite_ids[] = $iid;
				}
			}
		}
		$saved        = wp_mem_sharing_save_invites( $page_id, $invites, $prev_invites );
		if ( ! $saved || wp_mem_sharing_get_invites( $page_id ) !== $invites ) {
			// Grants already persisted above: still purge presence and shared index so
			// revoked access remains fail-closed even while reporting the invite error.
			if ( $grants_saved ) {
				wp_mem_guests_cleanup_affected_users( $page_id, $change );
			}
			$current_invites = wp_mem_sharing_get_invites( $page_id );
			$conflict        = ( null !== $prev_invites && $current_invites !== $prev_invites );
			return new WP_Error(
				$conflict ? 'wp_mem_persist_conflict' : 'wp_mem_persist_failed',
				__( 'Invitation changes could not be confirmed. Refresh and retry.', 'wp-mem' ),
				array(
					'status'      => 409,
					'conflict'    => $conflict,
					'grantsSaved' => $grants_saved,
				)
			);
		}

		// Post-invite sweep: revoke any grant appended by a redemption that raced
		// between the grants write (or scan) and the invitation revocation write.
		if ( ! empty( $revoked_invite_ids ) && function_exists( 'wp_mem_sharing_revoke_grants_for_sources' ) ) {
			$post_sweep = wp_mem_sharing_revoke_grants_for_sources( $page_id, 'invite_id', $revoked_invite_ids, time() );
			if ( is_wp_error( $post_sweep ) ) {
				if ( $grants_saved ) {
					wp_mem_guests_cleanup_affected_users( $page_id, $change );
				}
				return $post_sweep;
			}
			if ( ! empty( $post_sweep['affected_uids'] ) ) {
				$existing_uids             = is_array( $change['affectedUserIds'] ?? null ) ? $change['affectedUserIds'] : array();
				$change['affectedUserIds'] = array_values( array_unique( array_merge( $existing_uids, $post_sweep['affected_uids'] ) ) );
			}
		}
	}

	$removed_hashes = is_array( $change['removedTokenHashes'] ?? null ) ? $change['removedTokenHashes'] : array();
	if ( ! empty( $removed_hashes ) ) {
		if ( function_exists( 'wp_mem_sharing_update_invite_index' ) ) {
			if ( ! wp_mem_sharing_update_invite_index( array(), $removed_hashes ) ) {
				wp_mem_guests_cleanup_affected_users( $page_id, $change );
				return new WP_Error(
					'wp_mem_persist_failed',
					__( 'Invitation index could not be updated. Refresh and retry.', 'wp-mem' ),
					array(
						'status'      => 409,
						'conflict'    => false,
						'grantsSaved' => $grants_saved,
					)
				);
			}
		} else {
			$index = get_option( 'wp_mem_sharing_invite_index', array() );
			if ( is_array( $index ) ) {
				$dirty = false;
				foreach ( $removed_hashes as $hash ) {
					if ( '' !== $hash && isset( $index[ $hash ] ) ) {
						unset( $index[ $hash ] );
						$dirty = true;
					}
				}
				if ( $dirty ) {
					update_option( 'wp_mem_sharing_invite_index', $index, false );
				}
			}
		}
	}

	wp_mem_guests_cleanup_affected_users( $page_id, $change );

	return true;
}

/**
 * REST permission callback for guest inventory and revocation routes.
 *
 * @return true|WP_Error
 */
function wp_mem_guests_rest_permission(): bool|WP_Error {
	if ( ! is_user_logged_in() ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to manage guest access.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	if ( ! wp_mem_guests_caller_can_manage_any() ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'Only document owners and administrators can review or revoke guest access.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}


function wp_mem_guests_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/guests',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_guests_rest_list',
			'permission_callback' => 'wp_mem_guests_rest_permission',
			'args'                => array(
				'page_id'  => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'state'    => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_key',
				),
				'source'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_key',
				),
				'page'     => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'per_page' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'guest'    => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/guests/revoke',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_guests_rest_revoke_item',
			'permission_callback' => 'wp_mem_guests_rest_permission',
			'args'                => array(
				'page_id'     => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'record_kind' => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_key',
				),
				'record_id'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/guests/revoke-all',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_guests_rest_revoke_all',
			'permission_callback' => 'wp_mem_guests_rest_permission',
			'args'                => array(
				'guest_key' => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'user_id'   => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'email'     => array(
					'type'    => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => '',
				),
			),
		)
	);
}


function wp_mem_guests_rest_list( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$caller_id = get_current_user_id();
	$page_id   = absint( $request->get_param( 'page_id' ) );

	if ( $page_id > 0 && ! wp_mem_guests_can_manage_page( $page_id, $caller_id ) ) {
		return wp_mem_sharing_forbidden( __( 'You do not have permission to view guest access for this page.', 'wp-mem' ) );
	}

	$state  = sanitize_key( (string) $request->get_param( 'state' ) );
	$source = sanitize_key( (string) $request->get_param( 'source' ) );
	if ( '' !== $state && ! in_array( $state, array( 'all', 'active', 'pending', 'ended', 'open' ), true ) ) {
		return new WP_Error( 'wp_mem_invalid_state', __( 'Choose all, active, pending, ended, or open.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( '' !== $source && ! in_array( $source, array( 'invite', 'direct', 'link' ), true ) ) {
		return new WP_Error( 'wp_mem_invalid_source', __( 'Choose invite, direct, or link.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$page_num = absint( $request->get_param( 'page' ) );
	$per_page = absint( $request->get_param( 'per_page' ) );
	$guest    = sanitize_text_field( (string) $request->get_param( 'guest' ) );

	$candidate_ids = wp_mem_guests_find_candidate_page_ids( $page_id, $caller_id );
	$context       = wp_mem_guests_load_wp_context( $caller_id, $candidate_ids );

	$inventory = wp_mem_guests_build_inventory(
		$context['pages'],
		array(
			'now'          => time(),
			'users'        => $context['users'],
			'usersByEmail' => $context['usersByEmail'],
			'state'        => '' !== $state ? $state : 'all',
			'guest'        => $guest,
			'pageId'       => $page_id,
			'source'       => $source,
			'page'         => $page_num > 0 ? $page_num : 1,
			'perPage'      => $per_page > 0 ? $per_page : WP_MEM_GUESTS_DEFAULT_PER_PAGE,
		)
	);

	return rest_ensure_response( $inventory );
}


function wp_mem_guests_rest_revoke_item( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$caller_id   = get_current_user_id();
	$page_id     = absint( $request->get_param( 'page_id' ) );
	$record_kind = sanitize_key( (string) $request->get_param( 'record_kind' ) );
	$record_id   = sanitize_text_field( (string) $request->get_param( 'record_id' ) );

	if ( $page_id <= 0 || ! in_array( $record_kind, array( 'grant', 'invite' ), true ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $record_id ) ) {
		return new WP_Error( 'wp_mem_invalid_record', __( 'Specify a valid pageId, recordKind, and recordId.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$max_attempts       = 5;
	$grants_saved_prior = false;
	$result             = null;

	for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
		if ( $attempt > 1 && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $page_id, 'post_meta' );
		}

		if ( ! wp_mem_guests_can_manage_page( $page_id, $caller_id ) ) {
			return wp_mem_sharing_forbidden( __( 'You do not have permission to manage guest access on this page.', 'wp-mem' ) );
		}

		$context = wp_mem_guests_load_wp_context( $caller_id, array( $page_id ) );
		if ( empty( $context['pages'] ) ) {
			return wp_mem_sharing_forbidden( __( 'You do not have permission to manage guest access on this page.', 'wp-mem' ) );
		}

		$result = wp_mem_guests_revoke_single( $context['pages'][0], $record_kind, $record_id, time() );
		if ( empty( $result['ok'] ) ) {
			return new WP_Error(
				(string) ( $result['code'] ?? 'wp_mem_revoke_failed' ),
				(string) ( $result['message'] ?? __( 'Could not revoke guest access.', 'wp-mem' ) ),
				array( 'status' => (int) ( $result['status'] ?? 400 ) )
			);
		}

		if ( ! empty( $result['grantsChanged'] ) || ! empty( $result['invitesChanged'] ) || ! empty( $result['removedTokenHashes'] ) ) {
			$persisted = wp_mem_guests_persist_wp_change( $caller_id, $page_id, $result );
			if ( is_wp_error( $persisted ) ) {
				$err_data = $persisted->get_error_data();
				if ( is_array( $err_data ) && ! empty( $err_data['grantsSaved'] ) ) {
					$grants_saved_prior = true;
				}
				if ( 'wp_mem_persist_conflict' === $persisted->get_error_code() && $attempt < $max_attempts ) {
					continue;
				}
				return $persisted;
			}
		} elseif ( ! empty( $result['alreadyEnded'] ) && function_exists( 'wp_mem_sharing_update_invite_index' ) ) {
			// If a previous revocation persisted postmeta but failed to remove
			// the revoked invite token hash from the global index, heal it on retry.
			$stale_hashes = array();
			$target_inv_id = '';
			if ( 'invite' === $record_kind ) {
				$target_inv_id = $record_id;
			} else {
				foreach ( $result['grants'] as $g ) {
					if ( is_array( $g ) && (string) ( $g['id'] ?? '' ) === $record_id && ! empty( $g['revoked_at'] ) ) {
						$target_inv_id = trim( (string) ( $g['invite_id'] ?? '' ) );
						break;
					}
				}
			}
			if ( '' !== $target_inv_id ) {
				foreach ( $result['invites'] as $inv ) {
					if ( is_array( $inv ) && (string) ( $inv['id'] ?? '' ) === $target_inv_id && ( ! empty( $inv['revoked_at'] ) || 'revoked' === (string) ( $inv['status'] ?? '' ) ) ) {
						$hash = (string) ( $inv['token_hash'] ?? '' );
						if ( '' !== $hash ) {
							$stale_hashes[] = $hash;
						}
						break;
					}
				}
			}
			if ( ! empty( $stale_hashes ) ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( 'wp_mem_sharing_invite_index', 'options' );
				}
				$live_index    = get_option( 'wp_mem_sharing_invite_index', array() );
				$present_stale = array();
				if ( is_array( $live_index ) ) {
					foreach ( $stale_hashes as $h ) {
						if ( isset( $live_index[ $h ] ) ) {
							$present_stale[] = $h;
						}
					}
				}
				if ( ! empty( $present_stale ) && ! wp_mem_sharing_update_invite_index( array(), $present_stale ) ) {
					return new WP_Error(
						'wp_mem_persist_failed',
						__( 'Invitation index could not be updated. Refresh and retry.', 'wp-mem' ),
						array( 'status' => 409 )
					);
				}
			}
		}

		break;
	}

	$revoked       = (bool) $result['revoked'] || $grants_saved_prior;
	$already_ended = $grants_saved_prior ? false : (bool) $result['alreadyEnded'];

	return rest_ensure_response(
		array(
			'revoked'            => $revoked,
			'alreadyEnded'       => $already_ended,
			'pageId'             => (int) $result['pageId'],
			'recordKind'         => (string) $result['recordKind'],
			'recordId'           => (string) $result['recordId'],
			'state'              => (string) $result['state'],
			'stateReason'        => (string) $result['stateReason'],
			'retainedPageAccess' => (bool) $result['retainedPageAccess'],
			'accountPreserved'   => true,
		)
	);
}


function wp_mem_guests_rest_revoke_all( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$caller_id = get_current_user_id();
	$guest_key = sanitize_text_field( (string) $request->get_param( 'guest_key' ) );
	$user_id   = absint( $request->get_param( 'user_id' ) );
	$raw_email = trim( (string) $request->get_param( 'email' ) );
	$email     = '' !== $raw_email ? strtolower( sanitize_email( $raw_email ) ) : '';

	if ( '' !== $raw_email && ( '' === $email || ! is_email( $email ) ) ) {
		return new WP_Error( 'wp_mem_invalid_email', __( 'Enter a valid email address.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( '' === $guest_key && $user_id <= 0 && '' === $email ) {
		return new WP_Error( 'wp_mem_missing_target', __( 'Specify guestKey, userId, or email to revoke guest access.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	// Enrich target identity via WP user table so userId/guestKey and email stay linked.
	$extra_users    = array();
	$extra_by_email = array();
	$lookup_uid     = $user_id;
	if ( 0 === $lookup_uid && 0 === strpos( $guest_key, 'user:' ) ) {
		$lookup_uid = absint( substr( $guest_key, 5 ) );
	}
	if ( $lookup_uid > 0 ) {
		$u = get_userdata( $lookup_uid );
		if ( $u instanceof WP_User ) {
			$entry                       = wp_mem_guests_format_wp_user( $u );
			$extra_users[ (int) $u->ID ] = $entry;
			if ( '' !== $entry['email'] ) {
				$extra_by_email[ $entry['email'] ] = $entry;
			}
		}
	}
	$lookup_email = $email;
	if ( '' === $lookup_email && 0 === strpos( $guest_key, 'email:' ) ) {
		$lookup_email = wp_mem_guests_normalize_email( substr( $guest_key, 6 ) );
	}
	if ( '' !== $lookup_email ) {
		$u = get_user_by( 'email', $lookup_email );
		if ( $u instanceof WP_User ) {
			$entry                           = wp_mem_guests_format_wp_user( $u );
			$extra_users[ (int) $u->ID ]     = $entry;
			$extra_by_email[ $lookup_email ] = $entry;
		}
	}

	$candidate_ids = wp_mem_guests_find_candidate_page_ids( 0, $caller_id );
	$context       = wp_mem_guests_load_wp_context( $caller_id, $candidate_ids );

	$target_spec = array(
		'guestKey' => $guest_key,
		'userId'   => $user_id,
		'email'    => $email,
	);

	$result = wp_mem_guests_revoke_all(
		$context['pages'],
		$target_spec,
		static function ( int $page_id, mixed $change ) use ( $caller_id, $target_spec, $extra_users, $extra_by_email ): mixed {
			$outcome = wp_mem_guests_persist_wp_change( $caller_id, $page_id, $change );
			if ( ! is_wp_error( $outcome ) || 'wp_mem_persist_conflict' !== $outcome->get_error_code() ) {
				return $outcome;
			}

			// Re-read fresh page state and retry when another manager concurrently
			// modified grants or invites on the same page.
			$carry_linked_invites = is_array( $change['linkedInviteIds'] ?? null ) ? $change['linkedInviteIds'] : array();
			for ( $attempt = 2; $attempt <= 5; $attempt++ ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $page_id, 'post_meta' );
				}
				if ( ! wp_mem_guests_can_manage_page( $page_id, $caller_id ) ) {
					return new WP_Error(
						'wp_mem_forbidden',
						__( 'You do not have permission to manage guest access on this page.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}

				$fresh_ctx = wp_mem_guests_load_wp_context( $caller_id, array( $page_id ) );
				if ( empty( $fresh_ctx['pages'] ) ) {
					return new WP_Error(
						'wp_mem_forbidden',
						__( 'You do not have permission to manage guest access on this page.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}

				$fresh_change = null;
				wp_mem_guests_revoke_all(
					$fresh_ctx['pages'],
					$target_spec,
					static function ( mixed $pid, mixed $next_change ) use ( &$fresh_change ): mixed {
						$fresh_change = $next_change;
						return true;
					},
					array(
						'now'          => time(),
						'users'        => $fresh_ctx['users'] + $extra_users,
						'usersByEmail' => $fresh_ctx['usersByEmail'] + $extra_by_email,
					)
				);

				// Accumulate any originating invites linked to grants revoked on this
				// or earlier attempts so subsequent invite-conflict retries never drop them.
				if ( is_array( $fresh_change['linkedInviteIds'] ?? null ) && ! empty( $fresh_change['linkedInviteIds'] ) ) {
					$carry_linked_invites = array_values(
						array_unique( array_merge( $carry_linked_invites, $fresh_change['linkedInviteIds'] ) )
					);
				}

				if ( ! empty( $carry_linked_invites ) ) {
					$fresh_page    = $fresh_ctx['pages'][0];
					$base_invites  = is_array( $fresh_change['invites'] ?? null ) ? $fresh_change['invites'] : $fresh_page['invites'];
					$prev_invites  = is_array( $fresh_change['previousInvites'] ?? null ) ? $fresh_change['previousInvites'] : $fresh_page['invites'];
					$extra_hashes  = is_array( $fresh_change['removedTokenHashes'] ?? null ) ? $fresh_change['removedTokenHashes'] : array();
					$inv_dirty     = ! empty( $fresh_change['invitesChanged'] );
					$now           = time();
					foreach ( $base_invites as &$inv ) {
						if ( is_array( $inv ) && in_array( (string) ( $inv['id'] ?? '' ), $carry_linked_invites, true ) ) {
							if ( empty( $inv['revoked_at'] ) || 'revoked' !== (string) ( $inv['status'] ?? '' ) ) {
								$inv['status']     = 'revoked';
								$inv['revoked_at'] = $now;
								$inv_dirty         = true;
							}
							$h = (string) ( $inv['token_hash'] ?? '' );
							if ( '' !== $h ) {
								$extra_hashes[] = $h;
							}
						}
					}
					unset( $inv );
					if ( $inv_dirty ) {
						if ( null === $fresh_change ) {
							$fresh_change = array(
								'pageId'             => $page_id,
								'grantsChanged'      => false,
								'invitesChanged'     => true,
								'grants'             => $fresh_page['grants'],
								'invites'            => $base_invites,
								'previousGrants'     => $fresh_page['grants'],
								'previousInvites'    => $prev_invites,
								'removedTokenHashes' => array_values( array_unique( $extra_hashes ) ),
								'affectedUserIds'    => array(),
								'removeSharedUsers'  => array(),
							);
						} else {
							$fresh_change['invitesChanged']     = true;
							$fresh_change['invites']            = $base_invites;
							$fresh_change['previousInvites']    = $prev_invites;
							$fresh_change['removedTokenHashes'] = array_values( array_unique( $extra_hashes ) );
						}
					}
				}

				if ( null === $fresh_change ) {
					return true;
				}

				$outcome = wp_mem_guests_persist_wp_change( $caller_id, $page_id, $fresh_change );
				if ( ! is_wp_error( $outcome ) || 'wp_mem_persist_conflict' !== $outcome->get_error_code() ) {
					return $outcome;
				}
			}

			return $outcome;
		},
		array(
			'now'          => time(),
			'users'        => $context['users'] + $extra_users,
			'usersByEmail' => $context['usersByEmail'] + $extra_by_email,
			'verify'       => static function ( mixed $resolved, mixed $directory, mixed $now ) use ( $caller_id, $extra_users, $extra_by_email ): mixed {
				$target_uid = (int) ( $resolved['userId'] ?? 0 );
				if ( $target_uid > 0 ) {
					$indexed = get_user_option( 'wp_mem_shared_pages', $target_uid );
					if ( is_array( $indexed ) ) {
						foreach ( array_unique( array_map( 'absint', $indexed ) ) as $indexed_pid ) {
							if ( $indexed_pid > 0 && wp_mem_guests_can_manage_page( $indexed_pid, $caller_id ) ) {
								if ( function_exists( 'wp_mem_sharing_reconcile_user_shared_index' ) ) {
									wp_mem_sharing_reconcile_user_shared_index( $target_uid, $indexed_pid );
								} elseif ( '' === wp_mem_sharing_active_grant_level( $indexed_pid, $target_uid ) ) {
									wp_mem_sharing_update_user_shared_index( $target_uid, $indexed_pid, false );
								}
							}
						}
					}
				}
				$fresh_ids  = wp_mem_guests_find_candidate_page_ids( 0, $caller_id );
				$fresh_ctx  = wp_mem_guests_load_wp_context( $caller_id, $fresh_ids );
				$fresh_dir  = wp_mem_guests_build_user_directory(
					$fresh_ctx['pages'],
					$fresh_ctx['users'] + $extra_users,
					$fresh_ctx['usersByEmail'] + $extra_by_email
				);
				return wp_mem_guests_find_remaining_open_access( $fresh_ctx['pages'], $resolved, $fresh_dir, $now );
			},
		)
	);

	if ( empty( $result['ok'] ) && isset( $result['status'] ) ) {
		return new WP_Error(
			(string) ( $result['code'] ?? 'wp_mem_revoke_failed' ),
			(string) ( $result['message'] ?? __( 'Could not revoke guest access.', 'wp-mem' ) ),
			array( 'status' => (int) $result['status'] )
		);
	}

	$payload = array(
		'complete'         => (bool) $result['complete'],
		'partial'          => (bool) $result['partial'],
		'alreadyEnded'     => (bool) $result['alreadyEnded'],
		'revokedCount'     => (int) $result['revokedCount'],
		'revokedGrants'    => (int) $result['revokedGrants'],
		'revokedInvites'   => (int) $result['revokedInvites'],
		'revokedPages'     => array_values( array_map( 'intval', $result['revokedPages'] ) ),
		'failedPages'      => array_values( $result['failedPages'] ),
		'remainingCount'   => (int) ( $result['remainingCount'] ?? 0 ),
		'remainingPages'   => array_values( is_array( $result['remainingPages'] ?? null ) ? $result['remainingPages'] : array() ),
		'accountPreserved' => true,
	);

	if ( ! $payload['complete'] ) {
		$remaining_count = (int) $payload['remainingCount'];
		$error_message   = $remaining_count > 0
			? sprintf(
				/* translators: %d: number of remaining open access records */
				_n(
					'Could not confirm complete removal: %d access record remains active or pending.',
					'Could not confirm complete removal: %d access records remain active or pending.',
					$remaining_count,
					'wp-mem'
				),
				$remaining_count
			)
			: __( 'Some guest access records could not be revoked.', 'wp-mem' );
		return new WP_Error(
			'wp_mem_partial_revocation',
			$error_message,
			array(
				'status' => 500,
				'result' => $payload,
			)
		);
	}

	return rest_ensure_response( $payload );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_guests_register_routes' );
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_mem_entry_config', 'wp_mem_guests_filter_config' );
}
