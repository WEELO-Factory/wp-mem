<?php
/**
 * Workspace sharing, invitations, discussions, mentions, inbox hooks,
 * live editor presence, and revision conflict handling for wp-mem (#86).
 *
 * Strictly enforces per-page access checks without global role/capability
 * elevation, keeps editorial notes private to page editors, and fails closed
 * on missing permissions, invalid tokens, or non-page post types.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_lock_acquire' ) && file_exists( __DIR__ . '/locks.php' ) ) {
	require_once __DIR__ . '/locks.php';
}

if ( ! function_exists( 'wp_mem_meta_cas_blob' ) && file_exists( __DIR__ . '/meta-cas.php' ) ) {
	require_once __DIR__ . '/meta-cas.php';
}

if ( ! defined( 'WP_MEM_SHARING_PRESENCE_TTL' ) ) {
	define( 'WP_MEM_SHARING_PRESENCE_TTL', 30 );
}

if ( ! defined( 'WP_MEM_SHARING_INBOX_LIMIT' ) ) {
	define( 'WP_MEM_SHARING_INBOX_LIMIT', 100 );
}

/**
 * Allowed page-scoped sharing levels ordered by privilege.
 *
 * @return array<string, int>
 */
function wp_mem_sharing_level_ranks(): array {
	return array(
		'read'    => 1,
		'view'    => 1,
		'comment' => 2,
		'edit'    => 3,
	);
}

/**
 * Normalize an access level string for persistence ('view', 'comment', 'edit').
 *
 * @param mixed $level Raw level input.
 * @return string Empty string if invalid.
 */
function wp_mem_sharing_normalize_level( mixed $level ): string {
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
 * Check whether a granted level satisfies a requested capability level.
 *
 * @param string $granted_level   Granted level ('view', 'comment', 'edit').
 * @param string $requested_level Requested level ('read', 'view', 'comment', 'edit', 'share').
 */
function wp_mem_sharing_level_satisfies( string $granted_level, string $requested_level ): bool {
	if ( function_exists( 'wp_mem_permissions_grant_satisfies' ) ) {
		return wp_mem_permissions_grant_satisfies( $granted_level, $requested_level );
	}
	$ranks     = wp_mem_sharing_level_ranks();
	$granted   = strtolower( trim( (string) $granted_level ) );
	$requested = strtolower( trim( (string) $requested_level ) );

	if ( in_array( $requested, array( 'share', 'manage', 'manage_sharing' ), true ) ) {
		return false;
	}
	if ( ! isset( $ranks[ $granted ], $ranks[ $requested ] ) ) {
		return false;
	}

	return $ranks[ $granted ] >= $ranks[ $requested ];
}

/**
 * Compute a keyed SHA-256 digest for opaque share/invite tokens.
 * Raw tokens are never stored at rest.
 */
function wp_mem_sharing_hash_token( string $raw_token ): string {
	$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'wp-mem-sharing';
	return hash( 'sha256', $salt . '|' . (string) $raw_token );
}

/**
 * Generate an opaque cryptographically random token.
 *
 * @param int $bytes Number of random bytes (default 24 -> 48 hex chars).
 */
function wp_mem_sharing_generate_token( int $bytes = 24 ): string {
	$bytes = max( 16, absint( $bytes ) );
	try {
		return bin2hex( random_bytes( $bytes ) );
	} catch ( Exception $e ) {
		return wp_generate_password( $bytes * 2, false, false );
	}
}

/**
 * Generate a prefixed opaque record ID.
 *
 * @param string $prefix Short prefix (e.g. 'lnk', 'inv', 'grt', 'note').
 */
function wp_mem_sharing_generate_id( string $prefix ): string {
	$safe_prefix = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $prefix ) );
	return $safe_prefix . '_' . substr( wp_mem_sharing_generate_token( 12 ), 0, 16 );
}


function wp_mem_sharing_get_valid_page( int $page_id ): ?WP_Post {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 ) {
		return null;
	}
	$post = get_post( $page_id );
	if ( ! ( $post instanceof WP_Post ) ) {
		return null;
	}
	if ( ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return null;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
		return null;
	}
	return $post;
}

/**
 * Check whether a password-protected page is locked for a given user.
 *
 * Core editors who can edit the post bypass the password gate; everyone else
 * must satisfy the current request's post password cookie (and offline/other
 * user checks fail closed).
 *
 * @return bool True if blocked by password protection.
 */
function wp_mem_sharing_is_password_blocked( WP_Post $post, int $user_id ): bool {
	if ( empty( $post->post_password ) ) {
		return false;
	}
	if ( user_can( $user_id, 'edit_post', $post->ID ) ) {
		return false;
	}
	if ( (int) $user_id !== (int) get_current_user_id() ) {
		return true;
	}
	return function_exists( 'post_password_required' ) ? (bool) post_password_required( $post ) : true;
}


function wp_mem_sharing_request_token(): string {
	if ( ! empty( $_SERVER['HTTP_X_WP_MEM_SHARE_TOKEN'] ) ) {
		return trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_MEM_SHARE_TOKEN'] ) ) );
	}
	return '';
}

/**
 * Merge records across one or more decoded sharing metadata rows, preserving
 * every distinct record ID and preferring revoked state (fail-closed) when the
 * same ID appears across legacy duplicate rows.
 *
 * @param array<int, mixed> $row_lists List of decoded metadata rows.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_merge_meta_rows( array $row_lists ): array {
	$merged      = array();
	$index_by_id = array();

	foreach ( $row_lists as $decoded ) {
		if ( ! is_array( $decoded ) ) {
			continue;
		}
		foreach ( $decoded as $rec ) {
			if ( ! is_array( $rec ) ) {
				continue;
			}
			$rec_id = isset( $rec['id'] ) ? (string) $rec['id'] : '';
			if ( '' === $rec_id ) {
				$merged[] = $rec;
				continue;
			}
			if ( ! array_key_exists( $rec_id, $index_by_id ) ) {
				$index_by_id[ $rec_id ] = count( $merged );
				$merged[]               = $rec;
				continue;
			}
			$existing_idx = $index_by_id[ $rec_id ];
			$existing_rec = $merged[ $existing_idx ];
			$existing_rev = ! empty( $existing_rec['revoked_at'] )
				|| 'revoked' === strtolower( trim( (string) ( $existing_rec['status'] ?? '' ) ) );
			$incoming_rev = ! empty( $rec['revoked_at'] )
				|| 'revoked' === strtolower( trim( (string) ( $rec['status'] ?? '' ) ) );
			if ( $incoming_rev && ! $existing_rev ) {
				$merged[ $existing_idx ] = $rec;
			}
		}
	}

	return $merged;
}

/**
 * Read a sharing post-meta list, merging legacy duplicate rows fail-closed
 * when more than one row exists for the key.
 *
 * @param string $meta_key Sharing post-meta key.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_meta_list( int $page_id, string $meta_key ): array {
	$rows = get_post_meta( absint( $page_id ), $meta_key, false );
	if ( ! is_array( $rows ) || empty( $rows ) ) {
		return array();
	}
	if ( is_array( $rows[0] ) && array_values( $rows[0] ) !== $rows[0] ) {
		return array_values( $rows );
	}
	if ( 1 === count( $rows ) ) {
		return is_array( $rows[0] ) ? array_values( $rows[0] ) : array();
	}
	return wp_mem_sharing_merge_meta_rows( $rows );
}

/**
 * Read persisted grants array for a page.
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_grants( int $page_id ): array {
	return wp_mem_sharing_get_meta_list( $page_id, '_wp_mem_sharing_grants' );
}

/**
 * Run a critical section under the canonical option lease lock when a lock
 * storage backend (`$wpdb` or injected test backend) is available.
 *
 * Isolated CLI unit tests that stub WordPress functions without `$wpdb` or a
 * lock backend execute the callback directly.
 *
 * @param string   $lock_key Lock option name.
 * @param callable $fn       Critical section returning a non-false value on success.
 * @return mixed|false Callback result, or false if the lock could not be acquired.
 */
function wp_mem_sharing_run_locked( string $lock_key, callable $fn ): mixed {
	$can_lock = function_exists( 'wp_mem_with_lock' )
		&& (
			( function_exists( 'wp_mem_lock_test_backend' ) && null !== wp_mem_lock_test_backend() )
			|| ( function_exists( 'wp_mem_lock_wpdb_ready' ) && wp_mem_lock_wpdb_ready() )
		);
	if ( ! $can_lock ) {
		return $fn();
	}
	return wp_mem_with_lock(
		$lock_key,
		$fn,
		array(
			'ttl'      => 15,
			'wait_ms'  => 1000,
			'retry_ms' => 20,
		)
	);
}

/**
 * Consolidate legacy duplicate wp_postmeta rows for a sharing key into the
 * lowest-meta_id row under the canonical per-key first-write lease lock.
 *
 * Merges distinct records across duplicate rows while preferring any revoked
 * state (fail-closed) before deleting the extra rows.
 *
 * @param string $meta_key Sharing post-meta key.
 * @return list<array{meta_id: int, meta_value: string}>|null
 */
function wp_mem_sharing_consolidate_duplicate_meta_rows( int $page_id, string $meta_key ): ?array {
	if (
		! function_exists( 'wp_mem_meta_cas_lock_key' )
		|| ! function_exists( 'wp_mem_meta_cas_read_rows' )
		|| ! function_exists( 'wp_mem_meta_cas_update_row' )
		|| ! function_exists( 'wp_mem_meta_cas_delete_row' )
	) {
		return null;
	}

	$lock_key = wp_mem_meta_cas_lock_key( $page_id, $meta_key );
	$result   = wp_mem_sharing_run_locked(
		$lock_key,
		static function () use ( $page_id, $meta_key ): mixed {
			$fresh = wp_mem_meta_cas_read_rows( $page_id, $meta_key );
			if ( null === $fresh || count( $fresh ) <= 1 ) {
				return $fresh;
			}

			usort(
				$fresh,
				static function ( array $a, array $b ): mixed {
					return (int) $a['meta_id'] <=> (int) $b['meta_id'];
				}
			);

			$winner  = $fresh[0];
			$decoded = array();
			foreach ( $fresh as $row ) {
				$decoded[] = maybe_unserialize( $row['meta_value'] );
			}
			$merged = wp_mem_sharing_merge_meta_rows( $decoded );

			$merged_blob = (string) maybe_serialize( $merged );
			if ( $merged_blob !== (string) $winner['meta_value'] ) {
				$updated = wp_mem_meta_cas_update_row(
					$page_id,
					$meta_key,
					(string) $winner['meta_value'],
					$merged_blob,
					(int) $winner['meta_id']
				);
				if ( ! $updated ) {
					return false;
				}
			}

			$extra_rows = array_slice( $fresh, 1 );
			foreach ( $extra_rows as $dup ) {
				if ( ! wp_mem_meta_cas_delete_row( $page_id, $meta_key, (int) $dup['meta_id'] ) ) {
					return false;
				}
			}

			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}

			return wp_mem_meta_cas_read_rows( $page_id, $meta_key );
		}
	);

	return is_array( $result ) ? $result : null;
}

/**
 * Persist a sharing post-meta list with optional previous-value compare-and-swap.
 *
 * Delegates to the canonical `includes/meta-cas.php` layer when `$wpdb` or a
 * test backend is active so first-write initialization is serialized behind the
 * option lease lock (preventing duplicate `wp_postmeta` rows) and updates use
 * byte-exact SQL compare-and-swap. Falls back to `update_post_meta()` shims
 * only under isolated CLI unit tests without `$wpdb`.
 *
 * @param string                 $meta_key    Sharing post-meta key.
 * @param array<int, mixed>      $values      Replacement list.
 * @param array<int, mixed>|null $prev_values Expected previous list, or null for unconditional write.
 * @return bool True when the target value is confirmed persisted; false on conflict or write failure.
 */
function wp_mem_sharing_save_meta_cas( int $page_id, string $meta_key, array $values, ?array $prev_values = null ): bool {
	$page_id    = absint( $page_id );
	$normalized = array_values( $values );
	if ( $page_id <= 0 ) {
		return false;
	}

	$use_meta_cas = function_exists( 'wp_mem_meta_cas_blob' )
		&& function_exists( 'wp_mem_meta_cas_read_rows' )
		&& function_exists( 'maybe_serialize' )
		&& function_exists( 'maybe_unserialize' )
		&& (
			( function_exists( 'wp_mem_meta_cas_test_backend' ) && null !== wp_mem_meta_cas_test_backend() )
			|| ( function_exists( 'wp_mem_meta_cas_wpdb_ready' ) && wp_mem_meta_cas_wpdb_ready() )
		);

	if ( $use_meta_cas ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $page_id, 'post_meta' );
		}
		$rows = wp_mem_meta_cas_read_rows( $page_id, $meta_key );
		if ( null === $rows ) {
			return false;
		}
		if ( count( $rows ) > 1 ) {
			$rows = wp_mem_sharing_consolidate_duplicate_meta_rows( $page_id, $meta_key );
			if ( null === $rows || count( $rows ) > 1 ) {
				return false;
			}
		}

		$next_blob = (string) maybe_serialize( $normalized );

		if ( null === $prev_values ) {
			if ( 0 === count( $rows ) ) {
				if ( function_exists( 'apply_filters' ) ) {
					$check = apply_filters( 'add_post_metadata', null, $page_id, $meta_key, $normalized, true );
					if ( null !== $check ) {
						return (bool) $check;
					}
				}
				$saved = wp_mem_meta_cas_blob( $page_id, $meta_key, null, $next_blob );
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $page_id, 'post_meta' );
				}
				return $saved;
			}
			$stored_raw = $rows[0]['meta_value'];
			$stored_val = maybe_unserialize( $stored_raw );
			if ( function_exists( 'apply_filters' ) ) {
				$check = apply_filters( 'update_post_metadata', null, $page_id, $meta_key, $normalized, $stored_val );
				if ( null !== $check ) {
					return (bool) $check;
				}
			}
			$saved = wp_mem_meta_cas_blob( $page_id, $meta_key, $stored_raw, $next_blob );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}
			return $saved;
		}

		$normalized_prev = array_values( $prev_values );

		// No-op write: succeed only if current storage still matches the expected snapshot.
		if ( $normalized === $normalized_prev ) {
			if ( 0 === count( $rows ) ) {
				return empty( $normalized_prev );
			}
			$stored_val = maybe_unserialize( $rows[0]['meta_value'] );
			return is_array( $stored_val ) && array_values( $stored_val ) === $normalized_prev;
		}

		if ( 0 === count( $rows ) ) {
			if ( ! empty( $normalized_prev ) ) {
				return false;
			}
			if ( function_exists( 'apply_filters' ) ) {
				$check = apply_filters( 'add_post_metadata', null, $page_id, $meta_key, $normalized, true );
				if ( null !== $check ) {
					return (bool) $check;
				}
			}
			$saved = wp_mem_meta_cas_blob( $page_id, $meta_key, null, $next_blob );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}
			return $saved;
		}

		$stored_raw = $rows[0]['meta_value'];
		$stored_val = maybe_unserialize( $stored_raw );
		if ( ! is_array( $stored_val ) || array_values( $stored_val ) !== $normalized_prev ) {
			return false;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$check = apply_filters( 'update_post_metadata', null, $page_id, $meta_key, $normalized, $stored_val );
			if ( null !== $check ) {
				return (bool) $check;
			}
		}

		$saved = wp_mem_meta_cas_blob( $page_id, $meta_key, $stored_raw, $next_blob );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $page_id, 'post_meta' );
		}
		return $saved;
	}

	// Fallback path for lightweight CLI unit tests without $wpdb or a CAS backend.
	$value_to_write = ( function_exists( 'update_metadata' ) && function_exists( 'wp_slash' ) )
		? wp_slash( $normalized )
		: $normalized;

	if ( null === $prev_values ) {
		$updated = update_post_meta( $page_id, $meta_key, $value_to_write );
		if ( false === $updated ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}
			$current = get_post_meta( $page_id, $meta_key, true );
			return is_array( $current ) && array_values( $current ) === $normalized;
		}
		return true;
	}

	$normalized_prev = array_values( $prev_values );
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $page_id, 'post_meta' );
	}
	$existing_rows = get_post_meta( $page_id, $meta_key, false );
	if ( ! is_array( $existing_rows ) ) {
		$existing_rows = array();
	}

	if ( $normalized === $normalized_prev ) {
		if ( empty( $normalized_prev ) ) {
			return empty( $existing_rows )
				|| ( 1 === count( $existing_rows ) && is_array( $existing_rows[0] ) && array() === array_values( $existing_rows[0] ) );
		}
		return 1 === count( $existing_rows )
			&& is_array( $existing_rows[0] )
			&& array_values( $existing_rows[0] ) === $normalized_prev;
	}

	if ( ! empty( $normalized_prev ) ) {
		if ( empty( $existing_rows ) ) {
			return false;
		}
		$exact_prev = $normalized_prev;
		if ( 1 === count( $existing_rows ) && is_array( $existing_rows[0] ) ) {
			if ( array_values( $existing_rows[0] ) !== $normalized_prev ) {
				return false;
			}
			$exact_prev = $existing_rows[0];
		}

		$updated = update_post_meta( $page_id, $meta_key, $value_to_write, $exact_prev );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $page_id, 'post_meta' );
		}
		if ( false === $updated ) {
			return false;
		}
		$after = get_post_meta( $page_id, $meta_key, true );
		return is_array( $after ) && array_values( $after ) === $normalized;
	}

	if ( empty( $existing_rows ) ) {
		if ( function_exists( 'add_post_meta' ) ) {
			$added = add_post_meta( $page_id, $meta_key, $value_to_write, true );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}
			if ( false === $added ) {
				return false;
			}
		} else {
			$updated = update_post_meta( $page_id, $meta_key, $value_to_write );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}
			if ( false === $updated ) {
				return false;
			}
		}
		$after = get_post_meta( $page_id, $meta_key, true );
		return is_array( $after ) && array_values( $after ) === $normalized;
	}

	if ( 1 !== count( $existing_rows ) || ! is_array( $existing_rows[0] ) || ! empty( $existing_rows[0] ) ) {
		return false;
	}

	$updated = update_post_meta( $page_id, $meta_key, $value_to_write );
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $page_id, 'post_meta' );
	}
	if ( false === $updated ) {
		return false;
	}
	$after = get_post_meta( $page_id, $meta_key, true );
	return is_array( $after ) && array_values( $after ) === $normalized;
}

/**
 * Persist grants array for a page.
 *
 * @param array<int, array<string, mixed>>      $grants      Grants list.
 * @param array<int, array<string, mixed>>|null $prev_grants Optional expected previous grants list for CAS.
 * @return bool True when persisted; false on conflict or write failure.
 */
function wp_mem_sharing_save_grants( int $page_id, array $grants, ?array $prev_grants = null ): bool {
	$page_id    = absint( $page_id );
	$normalized = array_values( $grants );
	$saved      = wp_mem_sharing_save_meta_cas( $page_id, '_wp_mem_sharing_grants', $normalized, $prev_grants );
	if ( $saved && function_exists( 'do_action' ) ) {
		do_action( 'wp_mem_sharing_grants_updated', $page_id, $normalized );
	}
	return $saved;
}

/**
 * Read persisted share links for a page.
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_links( int $page_id ): array {
	return wp_mem_sharing_get_meta_list( $page_id, '_wp_mem_sharing_links' );
}

/**
 * Persist share links for a page.
 *
 * @param array<int, array<string, mixed>>      $links      Links list.
 * @param array<int, array<string, mixed>>|null $prev_links Optional expected previous links list for CAS.
 * @return bool True when persisted; false on conflict or write failure.
 */
function wp_mem_sharing_save_links( int $page_id, array $links, ?array $prev_links = null ): bool {
	$page_id    = absint( $page_id );
	$normalized = array_values( $links );
	return wp_mem_sharing_save_meta_cas( $page_id, '_wp_mem_sharing_links', $normalized, $prev_links );
}

/**
 * Read persisted invitations for a page.
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_invites( int $page_id ): array {
	return wp_mem_sharing_get_meta_list( $page_id, '_wp_mem_sharing_invites' );
}

/**
 * Persist invitations for a page.
 *
 * @param array<int, array<string, mixed>>      $invites      Invitations list.
 * @param array<int, array<string, mixed>>|null $prev_invites Optional expected previous invites list for CAS.
 * @return bool True when persisted; false on conflict or write failure.
 */
function wp_mem_sharing_save_invites( int $page_id, array $invites, ?array $prev_invites = null ): bool {
	$page_id    = absint( $page_id );
	$normalized = array_values( $invites );
	return wp_mem_sharing_save_meta_cas( $page_id, '_wp_mem_sharing_invites', $normalized, $prev_invites );
}

/**
 * Apply a read-modify-write mutation to page grants, invites, or links with bounded CAS retry.
 *
 * Retries only when another concurrent writer changed the stored array between
 * read and write; genuine storage failures return HTTP 409 immediately.
 *
 * @param string   $kind         'grants', 'invites', or 'links'.
 * @param callable $mutator      Callback fn(array $current, int $attempt): array|WP_Error.
 *                               Returning ['changed' => bool, 'values' => array, ...] persists when changed.
 * @param int      $max_attempts Maximum CAS attempts.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sharing_mutate_meta( int $page_id, string $kind, callable $mutator, int $max_attempts = 5 ): array|WP_Error {
	$page_id      = absint( $page_id );
	$is_grants    = ( 'grants' === $kind );
	$is_links     = ( 'links' === $kind );
	$max_attempts = max( 1, (int) $max_attempts );

	$read = static function () use ( $page_id, $is_grants, $is_links ): mixed {
		if ( $is_grants ) {
			return wp_mem_sharing_get_grants( $page_id );
		}
		if ( $is_links ) {
			return wp_mem_sharing_get_links( $page_id );
		}
		return wp_mem_sharing_get_invites( $page_id );
	};

	$write = static function ( array $next, array $prev ) use ( $page_id, $is_grants, $is_links ): mixed {
		if ( $is_grants ) {
			return wp_mem_sharing_save_grants( $page_id, $next, $prev );
		}
		if ( $is_links ) {
			return wp_mem_sharing_save_links( $page_id, $next, $prev );
		}
		return wp_mem_sharing_save_invites( $page_id, $next, $prev );
	};

	for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
		if ( $attempt > 1 && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $page_id, 'post_meta' );
		}
		$current  = $read();
		$decision = $mutator( $current, $attempt );
		if ( is_wp_error( $decision ) ) {
			return $decision;
		}
		if ( empty( $decision['changed'] ) ) {
			$decision['values'] = $current;
			$decision['saved']  = false;
			return $decision;
		}

		$next  = array_values( is_array( $decision['values'] ?? null ) ? $decision['values'] : $current );
		$saved = $write( $next, $current );
		if ( $saved ) {
			$decision['values'] = $next;
			$decision['saved']  = true;
			return $decision;
		}

		// Retry only when another writer concurrently changed the stored array.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $page_id, 'post_meta' );
		}
		if ( $read() === $current ) {
			break;
		}
	}

	if ( $is_grants ) {
		$message = __( 'Guest access changes could not be confirmed. Refresh and retry.', 'wp-mem' );
	} elseif ( $is_links ) {
		$message = __( 'Share link changes could not be confirmed. Refresh and retry.', 'wp-mem' );
	} else {
		$message = __( 'Invitation changes could not be confirmed. Refresh and retry.', 'wp-mem' );
	}

	return new WP_Error(
		'wp_mem_persist_failed',
		$message,
		array( 'status' => 409 )
	);
}

/**
 * Revoke any still-active grants on a page tied to one or more link or invite IDs.
 *
 * Used both before and immediately after persisting a link/invite revocation so
 * a concurrent redemption that starts before the link/invite write cannot leave
 * an active grant behind.
 *
 * @param string   $field      'link_id' or 'invite_id'.
 * @param string[] $source_ids Non-empty source identifiers to match.
 * @param int      $now        Revocation timestamp.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sharing_revoke_grants_for_sources( int $page_id, string $field, array $source_ids, int $now ): array|WP_Error {
	$source_ids = array_values( array_unique( array_filter( array_map( 'strval', $source_ids ) ) ) );
	if ( empty( $source_ids ) ) {
		return array(
			'changed'       => false,
			'saved'         => false,
			'values'        => wp_mem_sharing_get_grants( $page_id ),
			'affected_uids' => array(),
		);
	}
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( absint( $page_id ), 'post_meta' );
	}
	return wp_mem_sharing_mutate_meta(
		$page_id,
		'grants',
		static function ( array $grants ) use ( $field, $source_ids, $now ): mixed {
			$changed       = false;
			$affected_uids = array();
			foreach ( $grants as &$grant ) {
				if (
					is_array( $grant )
					&& in_array( (string) ( $grant[ $field ] ?? '' ), $source_ids, true )
					&& empty( $grant['revoked_at'] )
				) {
					$grant['revoked_at'] = $now;
					$changed             = true;
					$uid                 = absint( $grant['user_id'] ?? 0 );
					if ( $uid > 0 ) {
						$affected_uids[] = $uid;
					}
				}
			}
			unset( $grant );
			return array(
				'changed'       => $changed,
				'values'        => $grants,
				'affected_uids' => array_values( array_unique( $affected_uids ) ),
			);
		}
	);
}

/**
 * Atomically add or remove entries in the site-wide invite token hash index.
 *
 * Serializes updates across all pages behind one leaf option lease lock so
 * concurrent invite creations and revocations on different pages cannot lose
 * each other's index entries.
 *
 * @param array<string, int> $add_map       Map of token_hash => page_id to add.
 * @param array<int, string> $remove_hashes Token hashes to remove.
 * @return bool True when the index update succeeded (or was a no-op); false on lock failure.
 */
function wp_mem_sharing_update_invite_index( array $add_map = array(), array $remove_hashes = array() ): bool {
	if ( empty( $add_map ) && empty( $remove_hashes ) ) {
		return true;
	}

	$result = wp_mem_sharing_run_locked(
		'wp_mem_sharing_invite_index_lock',
		static function () use ( $add_map, $remove_hashes ): mixed {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( 'wp_mem_sharing_invite_index', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
			$index = get_option( 'wp_mem_sharing_invite_index', array() );
			if ( ! is_array( $index ) ) {
				$index = array();
			}
			$dirty = false;
			foreach ( $add_map as $hash => $pid ) {
				$hash = (string) $hash;
				$pid  = absint( $pid );
				if ( '' !== $hash && $pid > 0 && ( ! isset( $index[ $hash ] ) || absint( $index[ $hash ] ) !== $pid ) ) {
					$index[ $hash ] = $pid;
					$dirty          = true;
				}
			}
			foreach ( $remove_hashes as $hash ) {
				$hash = (string) $hash;
				if ( '' !== $hash && isset( $index[ $hash ] ) ) {
					unset( $index[ $hash ] );
					$dirty = true;
				}
			}
			if ( $dirty ) {
				if ( ! update_option( 'wp_mem_sharing_invite_index', $index, false ) ) {
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( 'wp_mem_sharing_invite_index', 'options' );
						wp_cache_delete( 'notoptions', 'options' );
					}
					$stored = get_option( 'wp_mem_sharing_invite_index', array() );
					if ( ! is_array( $stored ) || $stored !== $index ) {
						return false;
					}
				}
			}
			return true;
		}
	);

	return true === $result;
}

/**
 * Filter a page's grant list to drop entries whose originating invite or share
 * link is explicitly marked revoked in page metadata.
 *
 * @param array<int, array<string, mixed>> $grants  Raw grants list.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_filter_grants_against_revoked_sources( int $page_id, array $grants ): array {
	if ( empty( $grants ) ) {
		return array();
	}

	$revoked_invites = array();
	$revoked_links   = array();
	foreach ( wp_mem_sharing_get_invites( $page_id ) as $inv ) {
		if ( ! empty( $inv['revoked_at'] ) || 'revoked' === strtolower( trim( (string) ( $inv['status'] ?? '' ) ) ) ) {
			$iid = (string) ( $inv['id'] ?? '' );
			if ( '' !== $iid ) {
				$revoked_invites[ $iid ] = true;
			}
		}
	}
	foreach ( wp_mem_sharing_get_links( $page_id ) as $lnk ) {
		if ( ! empty( $lnk['revoked_at'] ) ) {
			$lid = (string) ( $lnk['id'] ?? '' );
			if ( '' !== $lid ) {
				$revoked_links[ $lid ] = true;
			}
		}
	}
	if ( empty( $revoked_invites ) && empty( $revoked_links ) ) {
		return $grants;
	}

	return array_values(
		array_filter(
			$grants,
			static function ( mixed $grant ) use ( $revoked_invites, $revoked_links ): mixed {
				if ( ! is_array( $grant ) ) {
					return false;
				}
				$iid = (string) ( $grant['invite_id'] ?? '' );
				if ( '' !== $iid && isset( $revoked_invites[ $iid ] ) ) {
					return false;
				}
				$lid = (string) ( $grant['link_id'] ?? '' );
				if ( '' !== $lid && isset( $revoked_links[ $lid ] ) ) {
					return false;
				}
				return true;
			}
		)
	);
}


function wp_mem_sharing_has_committed_user_grant( int $page_id, int $user_id ): bool {
	$page_id = absint( $page_id );
	$user_id = absint( $user_id );
	if ( $page_id <= 0 || $user_id <= 0 ) {
		return false;
	}
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $page_id, 'post_meta' );
	}
	$now    = time();
	$grants = wp_mem_sharing_filter_grants_against_revoked_sources( $page_id, wp_mem_sharing_get_grants( $page_id ) );
	if ( function_exists( 'wp_mem_permissions_evaluate_grants' ) ) {
		return '' !== wp_mem_permissions_evaluate_grants( $grants, $page_id, $user_id, $now );
	}
	foreach ( $grants as $grant ) {
		if ( ! is_array( $grant ) ) {
			continue;
		}
		if ( absint( $grant['page_id'] ?? 0 ) !== $page_id || absint( $grant['user_id'] ?? 0 ) !== $user_id ) {
			continue;
		}
		if ( ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		$expires_at = absint( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		if ( '' !== wp_mem_sharing_normalize_level( $grant['level'] ?? '' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Maintain per-user index of shared page IDs in site-scoped user option.
 * Serialized behind a per-user leaf lock so concurrent mutations across pages
 * cannot drop unrelated shared pages.
 *
 * @param bool $add     True to add, false to remove.
 * @return bool True when the index update succeeded; false on invalid input or lock failure.
 */
function wp_mem_sharing_update_user_shared_index( int $user_id, int $page_id, bool $add = true ): bool {
	$user_id = absint( $user_id );
	$page_id = absint( $page_id );
	if ( $user_id <= 0 || $page_id <= 0 ) {
		return false;
	}

	$result = wp_mem_sharing_run_locked(
		'wp_mem_sharing_user_index_lock_' . $user_id,
		static function () use ( $user_id, $page_id, $add ): mixed {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $user_id, 'user_meta' );
			}
			$current = get_user_option( 'wp_mem_shared_pages', $user_id );
			$ids     = is_array( $current ) ? array_map( 'absint', $current ) : array();
			$ids     = array_values( array_unique( array_filter( $ids ) ) );
			$before  = $ids;

			if ( $add ) {
				if ( ! in_array( $page_id, $ids, true ) ) {
					$ids[] = $page_id;
				}
			} else {
				$ids = array_values(
					array_filter(
						$ids,
						static function ( mixed $id ) use ( $page_id ): mixed {
							return $id !== $page_id;
						}
					)
				);
			}

			if ( $ids !== $before ) {
				if ( ! update_user_option( $user_id, 'wp_mem_shared_pages', $ids ) ) {
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( $user_id, 'user_meta' );
					}
					$stored     = get_user_option( 'wp_mem_shared_pages', $user_id );
					$stored_ids = is_array( $stored ) ? array_values( array_unique( array_filter( array_map( 'absint', $stored ) ) ) ) : array();
					if ( $stored_ids !== $ids ) {
						return false;
					}
				}
			}
			return true;
		}
	);

	return true === $result;
}

/**
 * Reconcile a user's `wp_mem_shared_pages` index entry for one page against
 * committed persisted grants under the per-user leaf lock.
 *
 * Because every grant or revoke commits to `wp_postmeta` before calling this
 * helper and this helper re-reads committed storage inside the per-user lock,
 * overlapping redemption and revocation cannot leave a stale page ID in the
 * index or drop an unrelated active grant.
 *
 * @return bool True when reconciled; false on invalid input or lock failure.
 */
function wp_mem_sharing_reconcile_user_shared_index( int $user_id, int $page_id ): bool {
	$user_id = absint( $user_id );
	$page_id = absint( $page_id );
	if ( $user_id <= 0 || $page_id <= 0 ) {
		return false;
	}

	$result = wp_mem_sharing_run_locked(
		'wp_mem_sharing_user_index_lock_' . $user_id,
		static function () use ( $user_id, $page_id ): mixed {
			$should_include = wp_mem_sharing_has_committed_user_grant( $page_id, $user_id );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $user_id, 'user_meta' );
			}
			$current = get_user_option( 'wp_mem_shared_pages', $user_id );
			$ids     = is_array( $current ) ? array_map( 'absint', $current ) : array();
			$ids     = array_values( array_unique( array_filter( $ids ) ) );
			$before  = $ids;

			if ( $should_include ) {
				if ( ! in_array( $page_id, $ids, true ) ) {
					$ids[] = $page_id;
				}
			} else {
				$ids = array_values(
					array_filter(
						$ids,
						static function ( mixed $id ) use ( $page_id ): mixed {
							return $id !== $page_id;
						}
					)
				);
			}

			if ( $ids !== $before ) {
				if ( ! update_user_option( $user_id, 'wp_mem_shared_pages', $ids ) ) {
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( $user_id, 'user_meta' );
					}
					$stored     = get_user_option( 'wp_mem_shared_pages', $user_id );
					$stored_ids = is_array( $stored ) ? array_values( array_unique( array_filter( array_map( 'absint', $stored ) ) ) ) : array();
					if ( $stored_ids !== $ids ) {
						return false;
					}
				}
			}
			return true;
		}
	);

	return true === $result;
}

/**
 * Determine whether grants or live share links actively distribute a page beyond its owner.
 *
 * Pure helper safe to invoke from unit tests with explicit timestamps.
 *
 * @param array<int, mixed> $grants   Stored grant records.
 * @param array<int, mixed> $links    Stored share link records.
 * @param int               $page_id  Page post ID.
 * @param int               $owner_id Owner user ID.
 * @param int               $now      Current Unix timestamp.
 */
function wp_mem_sharing_has_active_distribution( mixed $grants, mixed $links, int $page_id, int $owner_id, int $now = 0 ): bool {
	$page_id  = absint( $page_id );
	$owner_id = absint( $owner_id );
	$now      = $now > 0 ? (int) $now : time();

	if ( is_array( $grants ) ) {
		foreach ( $grants as $key => $grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			$grant_page_id = isset( $grant['page_id'] ) ? absint( $grant['page_id'] ) : $page_id;
			if ( $page_id > 0 && $grant_page_id !== $page_id ) {
				continue;
			}
			if ( ! empty( $grant['revoked_at'] ) ) {
				continue;
			}
			$expires_at = absint( $grant['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			$level = wp_mem_sharing_normalize_level( $grant['level'] ?? ( $grant['role'] ?? '' ) );
			if ( '' === $level ) {
				continue;
			}
			$target_id = isset( $grant['userId'] )
				? absint( $grant['userId'] )
				: ( isset( $grant['user_id'] ) ? absint( $grant['user_id'] ) : ( is_numeric( $key ) ? absint( $key ) : 0 ) );
			if ( $target_id > 0 && $target_id !== $owner_id ) {
				return true;
			}
		}
	}

	if ( is_array( $links ) ) {
		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			$link_page_id = isset( $link['page_id'] ) ? absint( $link['page_id'] ) : $page_id;
			if ( $page_id > 0 && $link_page_id !== $page_id ) {
				continue;
			}
			if ( ! empty( $link['revoked_at'] ) ) {
				continue;
			}
			$expires_at = absint( $link['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			$level = wp_mem_sharing_normalize_level( $link['level'] ?? '' );
			if ( '' !== $level ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Determine whether a workspace page has effective sharing grants or active share links (#30).
 *
 * @param int $page_id  Page post ID.
 * @param int $owner_id Optional owner user ID (defaults to post_author).
 * @param int $now      Optional Unix timestamp (defaults to time()).
 */
function wp_mem_sharing_is_shared( int $page_id, int $owner_id = 0, int $now = 0 ): bool {
	$post = wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post ) {
		return false;
	}

	$resolved_owner = $owner_id > 0 ? absint( $owner_id ) : absint( $post->post_author );
	return wp_mem_sharing_has_active_distribution(
		wp_mem_sharing_get_grants( $post->ID ),
		wp_mem_sharing_get_links( $post->ID ),
		(int) $post->ID,
		$resolved_owner,
		$now
	);
}

/**
 * Return page IDs currently shared with a user via active page-scoped grants.
 *
 * @param int $user_id Optional user ID (defaults to current user).
 * @return array<int, int>
 */
function wp_mem_sharing_get_shared_page_ids( int $user_id = 0 ): array {
	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 ) {
		return array();
	}
	$indexed = get_user_option( 'wp_mem_shared_pages', $user_id );
	if ( ! is_array( $indexed ) ) {
		return array();
	}
	$valid = array();
	foreach ( $indexed as $raw_id ) {
		$pid = absint( $raw_id );
		if ( $pid > 0 && wp_mem_sharing_can( $pid, 'read', $user_id ) ) {
			$valid[] = $pid;
		}
	}
	return array_values( array_unique( $valid ) );
}

/**
 * Resolve highest active page-scoped grant level for a specific user and page.
 * Never inherits from parent, sibling, or child pages.
 *
 * @return string '' | 'view' | 'comment' | 'edit'
 */
function wp_mem_sharing_active_grant_level( int $page_id, int $user_id ): string {
	$page_id = absint( $page_id );
	$user_id = absint( $user_id );
	if ( $page_id <= 0 || $user_id <= 0 ) {
		return '';
	}

	$now       = time();
	$ranks     = wp_mem_sharing_level_ranks();
	$best      = '';
	$best_rank = 0;

	// Persisted per-user grants bound strictly to this page_id.
	// Defense-in-depth: ignore any grant whose originating invite or link is
	// explicitly marked revoked in page metadata.
	$grants = wp_mem_sharing_filter_grants_against_revoked_sources( $page_id, wp_mem_sharing_get_grants( $page_id ) );
	if ( function_exists( 'wp_mem_permissions_evaluate_grants' ) ) {
		$best      = wp_mem_permissions_evaluate_grants( $grants, $page_id, $user_id, $now );
		$best_rank = '' !== $best && isset( $ranks[ $best ] ) ? $ranks[ $best ] : 0;
	} else {
		foreach ( $grants as $grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			if ( absint( $grant['page_id'] ?? 0 ) !== $page_id ) {
				continue;
			}
			if ( absint( $grant['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}
			if ( ! empty( $grant['revoked_at'] ) ) {
				continue;
			}
			$expires_at = absint( $grant['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			$level = wp_mem_sharing_normalize_level( $grant['level'] ?? '' );
			if ( '' !== $level && isset( $ranks[ $level ] ) && $ranks[ $level ] > $best_rank ) {
				$best      = $level;
				$best_rank = $ranks[ $level ];
			}
		}
	}

	// Active share link token presented on current request for this exact page_id.
	if ( $user_id === (int) get_current_user_id() ) {
		$raw_token = wp_mem_sharing_request_token();
		if ( '' !== $raw_token ) {
			$token_hash = wp_mem_sharing_hash_token( $raw_token );
			$links      = wp_mem_sharing_get_links( $page_id );
			foreach ( $links as $link ) {
				if ( ! is_array( $link ) ) {
					continue;
				}
				if ( absint( $link['page_id'] ?? 0 ) !== $page_id ) {
					continue;
				}
				if ( ! empty( $link['revoked_at'] ) ) {
					continue;
				}
				$expires_at = absint( $link['expires_at'] ?? 0 );
				if ( $expires_at > 0 && $expires_at <= $now ) {
					continue;
				}
				$stored_hash = (string) ( $link['token_hash'] ?? '' );
				if ( '' !== $stored_hash && hash_equals( $stored_hash, $token_hash ) ) {
					$level = wp_mem_sharing_normalize_level( $link['level'] ?? '' );
					if ( '' !== $level && isset( $ranks[ $level ] ) && $ranks[ $level ] > $best_rank ) {
						$best      = $level;
						$best_rank = $ranks[ $level ];
					}
				}
			}
		}
	}

	return $best;
}

/**
 * Shared contract capability check for page-scoped access.
 *
 * Combines WordPress core per-object capabilities with active page-scoped
 * grants for the signed-in user (or specified user ID). Fails closed on any
 * invalid page, trashed/non-page post, password lock, or unknown level.
 *
 * @param int    $page_id Page post ID.
 * @param string $level   Requested level: 'read' (default), 'comment', 'edit', or 'share'.
 * @param int    $user_id Optional user ID; defaults to current signed-in user.
 */
function wp_mem_sharing_can( int $page_id, string $level = 'read', int $user_id = 0 ): bool {
	$post = function_exists( 'wp_mem_permissions_get_object' )
		? wp_mem_permissions_get_object( $page_id )
		: wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post ) {
		return false;
	}

	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}

	$is_record = ( 'wp_mem_record' === $post->post_type )
		|| ( 'page' === $post->post_type && (int) get_post_meta( $post->ID, '_wp_mem_db', true ) > 0 );
	if ( $is_record && function_exists( 'wp_mem_record_has_parent_access' ) && ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) {
		return false;
	}
	$requested = strtolower( trim( (string) $level ) );
	if ( 'view' === $requested ) {
		$requested = 'read';
	} elseif ( 'manage' === $requested ) {
		// Delegated sharing alone cannot confer control of access.
		$requested = 'manage_sharing';
	}
	if ( ! in_array( $requested, array( 'read', 'comment', 'edit', 'share', 'manage_sharing' ), true ) ) {
		return false;
	}

	// Resharing policy management belongs only to the document owner or site administrator.
	if ( 'manage_sharing' === $requested ) {
		return function_exists( 'wp_mem_resharing_can_manage_policy' )
			? wp_mem_resharing_can_manage_policy( $post, $user_id )
			: ( user_can( $user_id, 'edit_post', $post->ID ) && ( (int) $post->post_author === $user_id || user_can( $user_id, 'manage_options' ) ) );
	}
	if ( 'wp_mem_db' === $post->post_type && 'comment' === $requested ) {
		return false;
	}

	// Distribution rights follow the per-document resharing policy, separate from editing.
	if ( 'share' === $requested ) {
		return function_exists( 'wp_mem_resharing_can_share' )
			? wp_mem_resharing_can_share( $post, $user_id )
			: ( user_can( $user_id, 'edit_post', $post->ID ) && ( (int) $post->post_author === $user_id || user_can( $user_id, 'manage_options' ) ) );
	}

	// Core page editor/owner capability grants read, comment, and edit access on this page.
	// Public commenting still requires WordPress discussion (comments) to be open on this document.
	if ( 'comment' === $requested && ! wp_mem_sharing_comments_open( $post ) ) {
		return false;
	}

	if ( user_can( $user_id, 'edit_post', $post->ID ) ) {
		return true;
	}

	if ( 'wp_mem_db' === $post->post_type && ! empty( $post->post_password ) ) {
		return false;
	}
	if ( wp_mem_sharing_is_password_blocked( $post, $user_id ) ) {
		return false;
	}

	// Core read / comment check for published or permitted private pages.
	$core_can_read = false;
	if ( in_array( $post->post_status, array( 'publish', 'private' ), true ) && user_can( $user_id, 'read_post', $post->ID ) ) {
		$core_can_read = true;
	}

	if ( 'read' === $requested && $core_can_read ) {
		return true;
	}
	if ( 'comment' === $requested && $core_can_read && comments_open( $post->ID ) ) {
		return true;
	}

	// Fall back to explicit, non-inherited page-scoped grant (and scoped parent DB
	// permission for workspace records and a creator's own draft records).
	$grant_level = wp_mem_sharing_active_grant_level( $post->ID, $user_id );
	if ( $is_record && function_exists( 'wp_mem_permissions_record_scoped_level' ) ) {
		$record_level = wp_mem_permissions_record_scoped_level( $post, $user_id );
		if ( '' !== $record_level ) {
			$ranks = wp_mem_sharing_level_ranks();
			if ( '' === $grant_level || ( $ranks[ $record_level ] ?? 0 ) > ( $ranks[ $grant_level ] ?? 0 ) ) {
				$grant_level = $record_level;
			}
		}
	}
	if ( '' === $grant_level ) {
		return false;
	}

	return wp_mem_sharing_level_satisfies( $grant_level, $requested );
}

/**
 * Check whether WordPress core discussion (comments) is currently open on a document.
 *
 * Databases never support comments. For documents (pages, posts, records),
 * consults WordPress core comments_open() when loaded or falls back to
 * post->comment_status under lightweight CLI shims.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 */
function wp_mem_sharing_comments_open( mixed $post_or_id ): bool {
	$post = ( $post_or_id instanceof WP_Post )
		? $post_or_id
		: ( function_exists( 'wp_mem_permissions_get_object' )
			? wp_mem_permissions_get_object( $post_or_id )
			: wp_mem_sharing_get_valid_page( $post_or_id ) );
	if ( ! ( $post instanceof WP_Post ) || 'wp_mem_db' === $post->post_type ) {
		return false;
	}
	if ( function_exists( 'comments_open' ) ) {
		return (bool) comments_open( $post->ID );
	}
	return 'open' === (string) ( $post->comment_status ?? '' );
}

/**
 * Resolve the effective access level ('view', 'comment', or 'edit') for a stored
 * link, invitation, or grant level against the document's current discussion status.
 *
 * When comments are closed (or unsupported, as on databases), a stored 'comment'
 * grant confers effective 'view' access until comments are opened (#59, #60).
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param string      $level      Stored level ('view', 'comment', 'edit').
 * @return string '' | 'view' | 'comment' | 'edit'
 */
function wp_mem_sharing_effective_grant_level( WP_Post|int $post_or_id, string $level ): string {
	$normalized = wp_mem_sharing_normalize_level( $level );
	if ( '' === $normalized ) {
		return '';
	}
	if ( 'comment' === $normalized && ! wp_mem_sharing_comments_open( $post_or_id ) ) {
		return 'view';
	}
	return $normalized;
}

/**
 * Check whether a user is an authorized manager who may explicitly enable
 * WordPress comments on a document while issuing comment-level sharing (#59, #60).
 *
 * Restricted to policy managers (document owner or site administrator with edit_post)
 * so delegates cannot override an owner's decision to keep comments closed.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    Optional user ID (defaults to current user).
 */
function wp_mem_sharing_can_enable_comments( mixed $post_or_id, int $user_id = 0 ): bool {
	$post = ( $post_or_id instanceof WP_Post )
		? $post_or_id
		: ( function_exists( 'wp_mem_permissions_get_object' )
			? wp_mem_permissions_get_object( $post_or_id )
			: wp_mem_sharing_get_valid_page( $post_or_id ) );
	if ( ! ( $post instanceof WP_Post ) || 'wp_mem_db' === $post->post_type ) {
		return false;
	}
	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	return $user_id > 0 && wp_mem_sharing_can( $post->ID, 'manage_sharing', $user_id );
}


function wp_mem_sharing_parse_enable_comments( WP_REST_Request $request ): bool {
	$raw = $request->get_param( 'enable_comments' );
	if ( null === $raw ) {
		$raw = $request->get_param( 'enableComments' );
	}
	if ( null === $raw ) {
		return false;
	}
	if ( function_exists( 'rest_sanitize_boolean' ) ) {
		return (bool) rest_sanitize_boolean( $raw );
	}
	return (bool) filter_var( $raw, FILTER_VALIDATE_BOOLEAN );
}

/**
 * Update only a document's WordPress comment_status without refiltering its
 * untouched stored content, title, or excerpt through KSES.
 *
 * Keeps all WordPress KSES filters registered throughout the request so any
 * unrelated or nested post saves still run normal sanitization. Preserves the
 * already-stored fields solely for this exact status-only wp_update_post()
 * operation via temporary hooks keyed to this call's post ID and per-operation
 * token, keeping native WordPress update hooks, cache invalidation, and error
 * handling intact.
 *
 * @param int  $post_id Document post ID.
 * @param bool $open    True to open comments, false to close them.
 * @return int|WP_Error Updated post ID or WP_Error.
 */
function wp_mem_sharing_update_comment_status( int $post_id, bool $open ): int|WP_Error {
	$post_id = absint( $post_id );
	$status  = $open ? 'open' : 'closed';
	$before  = function_exists( 'get_post' ) ? get_post( $post_id ) : null;

	$update_args = array(
		'ID'             => $post_id,
		'comment_status' => $status,
	);

	if ( ! ( $before instanceof WP_Post ) || ! function_exists( 'add_filter' ) || ! function_exists( 'remove_filter' ) ) {
		return wp_update_post( $update_args, true );
	}

	$token                                           = wp_mem_sharing_generate_token( 16 );
	$update_args['_wp_mem_comment_status_only_token'] = $token;
	$slash                                           = static function ( mixed $value ): mixed {
		return function_exists( 'wp_slash' ) ? wp_slash( (string) $value ) : (string) $value;
	};
	$preserved_fields                                = array(
		'post_title'            => $slash( $before->post_title ?? '' ),
		'post_content'          => $slash( $before->post_content ?? '' ),
		'post_excerpt'          => $slash( $before->post_excerpt ?? '' ),
		'post_content_filtered' => $slash( $before->post_content_filtered ?? '' ),
	);
	$stored_non_empty                                = '' !== (string) ( $before->post_title ?? '' )
		|| '' !== (string) ( $before->post_content ?? '' )
		|| '' !== (string) ( $before->post_excerpt ?? '' );

	$matches_operation = static function ( mixed $postarr ) use ( $post_id, $token ): mixed {
		return is_array( $postarr )
			&& (int) ( $postarr['ID'] ?? 0 ) === $post_id
			&& isset( $postarr['_wp_mem_comment_status_only_token'] )
			&& is_string( $postarr['_wp_mem_comment_status_only_token'] )
			&& hash_equals( $token, $postarr['_wp_mem_comment_status_only_token'] );
	};

	$applied          = false;
	$revision_applied = false;
	$matches_revision = static function ( mixed $arr, mixed $unsanitized = null ) use ( &$applied, &$revision_applied, $post_id, $preserved_fields ): mixed {
		if ( ! $applied || $revision_applied || ! is_array( $arr ) ) {
			return false;
		}
		$in_save_hook = ! function_exists( 'doing_action' )
			|| doing_action( 'post_updated' )
			|| doing_action( 'wp_after_insert_post' );
		if ( ! $in_save_hook
			|| 'revision' !== (string) ( $arr['post_type'] ?? '' )
			|| (int) ( $arr['post_parent'] ?? 0 ) !== $post_id
			|| ( $post_id . '-revision-v1' ) !== (string) ( $arr['post_name'] ?? '' ) ) {
			return false;
		}
		if ( is_array( $unsanitized ) ) {
			foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
				if ( array_key_exists( $field, $unsanitized ) && (string) $unsanitized[ $field ] !== $preserved_fields[ $field ] ) {
					return false;
				}
			}
		}
		return true;
	};

	$empty_guard = static function ( mixed $maybe_empty, array $postarr ) use ( $stored_non_empty, $matches_operation, $matches_revision ): mixed {
		if ( $maybe_empty && $stored_non_empty && ( $matches_operation( $postarr ) || $matches_revision( $postarr ) ) ) {
			return false;
		}
		return $maybe_empty;
	};

	$preserve_data = static function ( mixed $data, array $postarr, mixed $unsanitized_postarr = array(), bool $update = false ) use ( &$applied, &$revision_applied, $preserved_fields, $matches_operation, $matches_revision ): mixed {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		if ( $update ) {
			if ( $applied || ! $matches_operation( $postarr ) ) {
				return $data;
			}
			if ( is_array( $unsanitized_postarr ) && ! empty( $unsanitized_postarr ) && ! $matches_operation( $unsanitized_postarr ) ) {
				return $data;
			}
			$applied = true;
		} elseif ( $matches_revision( $data, is_array( $unsanitized_postarr ) && ! empty( $unsanitized_postarr ) ? $unsanitized_postarr : null ) ) {
			$revision_applied = true;
		} else {
			return $data;
		}
		foreach ( $preserved_fields as $field => $slashed_value ) {
			if ( array_key_exists( $field, $data ) ) {
				$data[ $field ] = $slashed_value;
			}
		}
		return $data;
	};

	add_filter( 'wp_insert_post_empty_content', $empty_guard, 10, 2 );
	add_filter( 'wp_insert_post_data', $preserve_data, PHP_INT_MIN, 4 );

	try {
		return wp_update_post( $update_args, true );
	} finally {
		remove_filter( 'wp_insert_post_empty_content', $empty_guard, 10 );
		remove_filter( 'wp_insert_post_data', $preserve_data, PHP_INT_MIN );
	}
}

/**
 * Consult WordPress core's discussion setting before issuing or updating a
 * comment-level link, invitation, or grant (#59, #60).
 *
 * Must be called ONLY after share permission and resharing policy checks pass
 * so unauthorized callers and lower-ceiling delegates cannot probe discussion state.
 * Never silently enables comments; requires explicit opt-in from an authorized manager.
 *
 * @param WP_Post|int $post_or_id      Document post or ID.
 * @param string      $level           Normalized target level ('view', 'comment', 'edit').
 * @param int         $user_id         Acting user ID.
 * @param bool        $enable_comments Explicit opt-in to open comments on this document.
 * @return true|WP_Error
 */
function wp_mem_sharing_enforce_comment_setting( mixed $post_or_id, string $level, int $user_id, bool $enable_comments = false ): bool|WP_Error {
	$post = ( $post_or_id instanceof WP_Post )
		? $post_or_id
		: ( function_exists( 'wp_mem_permissions_get_object' )
			? wp_mem_permissions_get_object( $post_or_id )
			: wp_mem_sharing_get_valid_page( $post_or_id ) );
	if ( ! ( $post instanceof WP_Post ) ) {
		return wp_mem_sharing_forbidden();
	}

	if ( 'wp_mem_db' === $post->post_type ) {
		if ( 'comment' === $level || $enable_comments ) {
			return new WP_Error(
				'wp_mem_comments_unsupported',
				__( 'Databases do not support comment access. Choose view or edit access.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	if ( 'comment' !== $level ) {
		if ( $enable_comments ) {
			return new WP_Error(
				'wp_mem_invalid_enable_comments',
				__( 'Enabling comments while sharing applies only to comment access.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	if ( wp_mem_sharing_comments_open( $post ) ) {
		return true;
	}

	$can_enable = wp_mem_sharing_can_enable_comments( $post, $user_id );
	if ( $enable_comments ) {
		if ( ! $can_enable ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'Only the page owner or a site administrator can enable comments while sharing this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		$updated = wp_mem_sharing_update_comment_status( $post->ID, true );
		if ( is_wp_error( $updated ) || ! wp_mem_sharing_comments_open( $post->ID ) ) {
			return new WP_Error(
				'wp_mem_comments_enable_failed',
				__( 'Could not enable comments on this page.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
		return true;
	}

	$message = $can_enable
		? __( 'Comments are closed on this page. Enable comments explicitly before sharing comment access, or choose view or edit access.', 'wp-mem' )
		: __( 'Comments are closed on this page. Ask a page owner or site administrator to enable comments before sharing comment access, or choose another allowed access level.', 'wp-mem' );

	return new WP_Error(
		'wp_mem_comments_closed',
		$message,
		array(
			'status'            => 409,
			'commentsOpen'      => false,
			'canEnableComments' => $can_enable,
		)
	);
}

/**
 * Compute normalized access flags and header control flags for a user on a page.
 *
 * @return array{level: string, access: array<string, bool>, controls: array<string, bool>}
 */
function wp_mem_sharing_access_matrix( int $page_id, int $user_id = 0 ): array {
	$read = wp_mem_sharing_can( $page_id, 'read', $user_id );
	if ( ! $read ) {
		return array(
			'level'    => 'none',
			'access'   => array(
				'read'    => false,
				'comment' => false,
				'edit'    => false,
				'manage'  => false,
				'share'   => false,
			),
			'controls' => array(
				'discuss'  => false,
				'edit'     => false,
				'manage'   => false,
				'share'    => false,
				'presence' => false,
			),
		);
	}

	$post    = function_exists( 'wp_mem_permissions_get_object' )
		? wp_mem_permissions_get_object( $page_id )
		: wp_mem_sharing_get_valid_page( $page_id );
	$is_db   = ( $post instanceof WP_Post ) && 'wp_mem_db' === $post->post_type;
	$comment = $is_db ? false : wp_mem_sharing_can( $page_id, 'comment', $user_id );
	$edit    = wp_mem_sharing_can( $page_id, 'edit', $user_id );
	$share   = wp_mem_sharing_can( $page_id, 'share', $user_id );
	$manage  = wp_mem_sharing_can( $page_id, 'manage', $user_id );
	$level   = $manage ? 'manage' : ( $edit ? 'edit' : ( $comment ? 'comment' : 'read' ) );

	return array(
		'level'    => $level,
		'access'   => array(
			'read'    => true,
			'comment' => $comment,
			'edit'    => $edit,
			'manage'  => $manage,
			'share'   => $share,
		),
		'controls' => array(
			'discuss'  => ! $is_db && ( $comment || $edit ),
			'edit'     => $edit,
			'manage'   => $manage,
			'share'    => $share,
			'presence' => ! $is_db && $edit,
		),
	);
}

/**
 * Detect native WordPress core collaborative editing / Notes capabilities.
 * Prefers native core live editing when present and enabled.
 *
 * @return array{supported: bool, active: bool, notesSupported: bool, wpVersion: string}
 */
function wp_mem_sharing_native_collab_info(): array {
	global $wp_version;
	$version = is_string( $wp_version ) ? $wp_version : '';

	$has_core_sync_fn = function_exists( 'wp_is_collaborative_editing_enabled' );
	$has_sync_script  = function_exists( 'wp_script_is' ) && wp_script_is( 'wp-sync', 'registered' );
	$has_sync_route   = false;
	if ( function_exists( 'did_action' ) && did_action( 'rest_api_init' ) && function_exists( 'rest_get_server' ) ) {
		$server = rest_get_server();
		if ( $server && method_exists( $server, 'get_routes' ) ) {
			$routes         = $server->get_routes( 'wp-sync/v1' );
			$has_sync_route = is_array( $routes ) && isset( $routes['/wp-sync/v1/updates'] );
		}
	}
	$supported = $has_core_sync_fn || $has_sync_script || $has_sync_route;

	$active = false;
	if ( $has_core_sync_fn ) {
		$active = (bool) wp_is_collaborative_editing_enabled();
	} elseif ( $has_sync_route && false !== get_option( 'wp_collaboration_enabled', true ) ) {
		$active = (bool) get_option( 'wp_collaboration_enabled', true );
	} elseif ( $has_sync_script && get_option( 'wp_collaboration_enabled', false ) ) {
		$active = true;
	}

	$notes_supported = '' !== $version && version_compare( $version, '6.9', '>=' );

	$info = array(
		'supported'      => (bool) $supported,
		'active'         => (bool) $active,
		'notesSupported' => (bool) $notes_supported,
		'wpVersion'      => $version,
	);

	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'wp_mem_native_collab_info', $info );
		if ( is_array( $filtered ) ) {
			$info = array(
				'supported'      => ! empty( $filtered['supported'] ),
				'active'         => ! empty( $filtered['active'] ) && ! empty( $filtered['supported'] ),
				'notesSupported' => ! empty( $filtered['notesSupported'] ),
				'wpVersion'      => isset( $filtered['wpVersion'] ) && is_string( $filtered['wpVersion'] )
					? $filtered['wpVersion']
					: $version,
			);
		}
	}

	return $info;
}

/**
 * Deterministic accessible avatar color for a user ID.
 *
 * @return string Hex color.
 */
function wp_mem_sharing_user_color( int $user_id ): string {
	$palette = array(
		'#2563eb',
		'#0d9488',
		'#7c3aed',
		'#d97706',
		'#e11d48',
		'#059669',
		'#4f46e5',
		'#b45309',
	);
	$index   = absint( $user_id ) % count( $palette );
	return $palette[ $index ];
}


function wp_mem_sharing_get_revision( int $page_id ): int {
	$page_id = absint( $page_id );
	$rev     = absint( get_post_meta( $page_id, '_wp_mem_collab_revision', true ) );
	if ( $rev <= 0 ) {
		$revs = function_exists( 'wp_get_post_revisions' )
			? wp_get_post_revisions( $page_id, array( 'fields' => 'ids' ) )
			: array();
		$rev  = max( 1, is_array( $revs ) ? count( $revs ) + 1 : 1 );
		update_post_meta( $page_id, '_wp_mem_collab_revision', $rev );
	}
	return $rev;
}

/**
 * Bump collaborative revision counter whenever a page is saved in WordPress.
 *
 * @param WP_Post $post    Post object.
 * @param bool    $update  Whether this is an existing post being updated.
 */
function wp_mem_sharing_on_save_page( int $post_id, mixed $post, bool $update ): void {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return;
	}
	if ( ! $update ) {
		if ( ! get_post_meta( $post_id, '_wp_mem_collab_revision', true ) ) {
			update_post_meta( $post_id, '_wp_mem_collab_revision', 1 );
		}
		return;
	}
	$current = absint( get_post_meta( $post_id, '_wp_mem_collab_revision', true ) );
	update_post_meta( $post_id, '_wp_mem_collab_revision', max( 1, $current ) + 1 );
}
add_action( 'save_post_page', 'wp_mem_sharing_on_save_page', 20, 3 );
add_action( 'save_post_post', 'wp_mem_sharing_on_save_page', 20, 3 );
add_action( 'save_post_wp_mem_record', 'wp_mem_sharing_on_save_page', 20, 3 );

/**
 * Determine whether live email delivery is suppressed (e.g., automated tests or disabled setting).
 *
 * @return bool True if live wp_mail() must NOT be called.
 */
function wp_mem_sharing_is_email_suppressed(): bool {
	if ( defined( 'WP_TESTS_DOMAIN' ) || defined( 'PHPUNIT_COMPOSER_INSTALL' ) ) {
		return true;
	}
	if ( defined( 'WP_ENVIRONMENT_TYPE' ) && 'test' === WP_ENVIRONMENT_TYPE ) {
		return true;
	}
	if ( ! empty( $_ENV['WP_MEM_DISABLE_EMAIL'] ) || false !== getenv( 'WP_MEM_DISABLE_EMAIL' ) ) {
		return true;
	}
	$enabled = (bool) get_option( 'wp_mem_sharing_email_enabled', true );
	$enabled = (bool) apply_filters( 'wp_mem_sharing_email_enabled', $enabled );
	return ! $enabled;
}

/**
 * Build a safe, non-secret workspace URL targeting a specific authorized discussion thread.
 *
 * Keeps the canonical `#/read/<pageId>` fragment for direct navigation while adding
 * validated query parameters so the workspace can focus the exact thread on load (including
 * after an away recipient completes WordPress sign-in) and immediately strip transient params.
 *
 * @param int    $page_id    Target page/document ID.
 * @param string $scope      'comment' | 'note'.
 * @param string $thread_id  Thread identifier (e.g. 'comment-15', '15', or 'note_abc').
 * @param string $message_id Optional specific reply/message identifier.
 */
function wp_mem_sharing_discussion_thread_url( int $page_id, string $scope, string $thread_id = '', string $message_id = '' ): string {
	$page_id  = absint( $page_id );
	$base_url = wp_mem_entry_workspace_url();
	if ( $page_id <= 0 ) {
		return $base_url;
	}

	$scope      = sanitize_key( (string) $scope );
	$thread_raw = trim( (string) $thread_id );
	$msg_raw    = trim( (string) $message_id );
	$clean_thread = '';
	$clean_msg    = '';

	if ( 'comment' === $scope ) {
		if ( preg_match( '/^(?:comment-|c-)?([1-9]\d*)$/D', $thread_raw, $m ) ) {
			$clean_thread = $m[1];
		}
		if ( '' !== $msg_raw && preg_match( '/^(?:comment-|c-)?([1-9]\d*)$/D', $msg_raw, $m ) ) {
			$clean_msg = $m[1];
		}
	} elseif ( 'note' === $scope ) {
		if ( preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $thread_raw ) && 0 !== strpos( $thread_raw, 'wpnote-' ) ) {
			$clean_thread = $thread_raw;
		}
		if ( '' !== $msg_raw && preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $msg_raw ) && 0 !== strpos( $msg_raw, 'wpnote-' ) ) {
			$clean_msg = $msg_raw;
		}
	}

	$fragment = '#/read/' . $page_id;
	if ( '' === $clean_thread ) {
		return $base_url . $fragment;
	}

	$args = array(
		'wp_mem_page'   => (string) $page_id,
		'wp_mem_scope'  => $scope,
		'wp_mem_thread' => $clean_thread,
	);
	if ( '' !== $clean_msg && $clean_msg !== $clean_thread ) {
		$args['wp_mem_message'] = $clean_msg;
	}

	$query_url = function_exists( 'add_query_arg' )
		? add_query_arg( $args, $base_url )
		: $base_url . ( false === strpos( $base_url, '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );

	return $query_url . $fragment;
}

/**
 * Dispatch an authorized, privacy-preserving email alert through WordPress hooks.
 * Never sends live email during tests, never leaks restricted content on private/draft/password
 * pages or editorial notes, and rechecks recipient page access before dispatching.
 *
 * @param int    $recipient_id Recipient WP user ID (0 allowed only for external email invites).
 * @param string $to_email     Recipient email address.
 * @param int    $page_id      Source page ID.
 * @param string $kind         'mention' | 'reply' | 'page_author' | 'invite'.
 * @param string $subject      Email subject line.
 * @param string $preview      Optional safe preview text (stripped for private/restricted pages).
 * @param string $url          Workspace destination URL.
 * @param string $scope        'comment' | 'note' | 'invite'.
 * @return bool True if dispatched or hooked, false if blocked/suppressed.
 */
function wp_mem_sharing_dispatch_email( int $recipient_id, string $to_email, int $page_id, string $kind, string $subject, string $preview, string $url, string $scope = 'comment' ): bool {
	$to_email = sanitize_email( $to_email );
	if ( '' === $to_email || ! is_email( $to_email ) ) {
		return false;
	}

	$post = function_exists( 'wp_mem_permissions_get_object' )
		? wp_mem_permissions_get_object( $page_id )
		: wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post ) {
		return false;
	}

	// Recheck current access for registered recipients before sending.
	if ( $recipient_id > 0 && 'invite' !== $kind ) {
		$required_level = ( 'note' === $scope ) ? 'edit' : 'read';
		if ( ! wp_mem_sharing_can( $page_id, $required_level, $recipient_id ) ) {
			return false;
		}
	}

	// Respect per-user preferences, site switches, and WordPress Discussion email switches (never blocks invites).
	if ( in_array( $kind, array( 'mention', 'reply', 'page_author' ), true ) ) {
		if ( function_exists( 'wp_mem_notifications_allows' ) ) {
			if ( ! wp_mem_notifications_allows( absint( $recipient_id ), $kind, 'email', $scope ) ) {
				return false;
			}
		} else {
			if ( 'comment' === $scope && ! (bool) get_option( 'comments_notify', true ) ) {
				return false;
			}
			if ( 'note' === $scope && ! (bool) get_option( 'wp_notes_notify', true ) ) {
				return false;
			}
			if ( 'reply' === $kind && ! apply_filters( 'wp_mem_sharing_reply_emails_enabled', (bool) get_option( 'wp_mem_sharing_reply_emails', true ) ) ) {
				return false;
			}
		}
	}

	// Redact body preview on non-public pages, databases, password-protected pages, or private editorial notes.
	$is_restricted = ( 'publish' !== $post->post_status ) || ( 'wp_mem_db' === $post->post_type ) || ! empty( $post->post_password ) || ( 'note' === $scope );
	$safe_preview  = $is_restricted
		? __( 'Open the workspace to view this update.', 'wp-mem' )
		: wp_trim_words( wp_strip_all_tags( (string) $preview ), 24, '…' );

	$body = sprintf(
		"%s\n\n%s\n",
		$safe_preview,
		esc_url_raw( $url )
	);

	$payload = apply_filters(
		'wp_mem_sharing_email_payload',
		array(
			'to'          => $to_email,
			'recipientId' => absint( $recipient_id ),
			'pageId'      => absint( $page_id ),
			'kind'        => sanitize_key( $kind ),
			'scope'       => sanitize_key( $scope ),
			'subject'     => sanitize_text_field( $subject ),
			'body'        => $body,
			'url'         => esc_url_raw( $url ),
			'restricted'  => $is_restricted,
		)
	);

	/**
	 * Fires whenever wp-mem prepares an authorized sharing/discussion email.
	 * Tests and integrations can observe queued payloads without sending live mail.
	 */
	do_action( 'wp_mem_sharing_before_send_email', $payload );

	if ( wp_mem_sharing_is_email_suppressed() ) {
		return false;
	}

	return (bool) wp_mail( $payload['to'], $payload['subject'], $payload['body'] );
}

/**
 * Append a deduplicated notification item to a recipient's site-scoped wp_mem_inbox option.
 *
 * Follows shared contract schema:
 * {id, pageId, title, message, read, created} newest first.
 *
 * @param int                  $recipient_id Recipient WP user ID.
 * @param array<string, mixed> $entry        Notification data.
 * @return bool True if added, false if skipped (unauthorized or duplicate).
 */
function wp_mem_sharing_add_inbox_item( int $recipient_id, array $entry ): bool {
	$recipient_id = absint( $recipient_id );
	$page_id      = absint( $entry['pageId'] ?? 0 );
	$scope        = sanitize_key( $entry['scope'] ?? 'comment' );
	if ( $recipient_id <= 0 || $page_id <= 0 ) {
		return false;
	}

	// Recheck permissions at delivery time.
	$required_level = ( 'note' === $scope ) ? 'edit' : 'read';
	if ( ! wp_mem_sharing_can( $page_id, $required_level, $recipient_id ) ) {
		return false;
	}

	$kind = sanitize_key( (string) ( $entry['kind'] ?? 'reply' ) );
	if ( in_array( $kind, array( 'mention', 'reply', 'page_author' ), true ) && function_exists( 'wp_mem_notifications_allows' ) ) {
		if ( ! wp_mem_notifications_allows( $recipient_id, $kind, 'inbox', $scope ) ) {
			return false;
		}
	}

	$existing = get_user_option( 'wp_mem_inbox', $recipient_id );
	$items    = is_array( $existing ) ? array_values( $existing ) : array();

	$event_key = sanitize_text_field( (string) ( $entry['eventKey'] ?? '' ) );
	if ( '' !== $event_key ) {
		foreach ( $items as $item ) {
			if ( is_array( $item ) && (string) ( $item['eventKey'] ?? '' ) === $event_key ) {
				return false;
			}
		}
	}

	$new_item = array(
		'id'        => wp_mem_sharing_generate_id( 'ntf' ),
		'pageId'    => $page_id,
		'title'     => sanitize_text_field( (string) ( $entry['title'] ?? '' ) ),
		'message'   => sanitize_text_field( (string) ( $entry['message'] ?? '' ) ),
		'textFormat' => 2, // Page mentions in the message are stored by ID.
		'read'      => false,
		'created'   => gmdate( 'c' ),
		'threadId'  => sanitize_text_field( (string) ( $entry['threadId'] ?? '' ) ),
		'kind'      => sanitize_key( (string) ( $entry['kind'] ?? 'reply' ) ),
		'scope'     => $scope,
		'eventKey'  => $event_key,
		'actorName' => sanitize_text_field( (string) ( $entry['actorName'] ?? '' ) ),
	);

	array_unshift( $items, $new_item );
	if ( count( $items ) > WP_MEM_SHARING_INBOX_LIMIT ) {
		$items = array_slice( $items, 0, WP_MEM_SHARING_INBOX_LIMIT );
	}

	update_user_option( $recipient_id, 'wp_mem_inbox', $items );
	do_action( 'wp_mem_sharing_inbox_notified', $recipient_id, $new_item );
	return true;
}

/**
 * Older previews can contain even a partial private title if the excerpt was
 * cut mid-mention. Rebuild them from approved comments before trimming, using
 * the event's comment ID (the thread ID can point to a different comment).
 */
function wp_mem_sharing_refresh_legacy_previews( array $items, int $user_id ): mixed {
	$ids = array();
	foreach ( $items as $index => $item ) {
		if ( ! is_array( $item ) || isset( $item['textFormat'] ) || ! is_string( $item['eventKey'] ?? null ) ) {
			continue;
		}
		if ( ! preg_match( '/^comment:\d+:c-(\d+):\d+$/', $item['eventKey'], $match ) ) {
			continue;
		}
		$ids[ $index ] = (int) $match[1];
	}
	if ( ! $ids ) {
		return $items;
	}

	$comments = get_comments( array( 'comment__in' => array_values( $ids ), 'status' => 'approve', 'type' => 'comment' ) );
	$by_id    = array_column( $comments, null, 'comment_ID' );
	foreach ( $ids as $index => $id ) {
		$comment = $by_id[ $id ] ?? null;
		$item    = $items[ $index ];
		$post    = wp_mem_sharing_get_valid_page( $item['pageId'] ?? 0 );
		if ( ! $comment || ! $post || (int) $comment->comment_post_ID !== (int) $post->ID
			|| 'publish' !== $post->post_status || ! empty( $post->post_password ) || get_comment_meta( $id, '_wp_mem_private', true ) ) {
			$items[ $index ]['message'] = __( 'Open the workspace to view this update.', 'wp-mem' );
			continue;
		}

		$mentions = get_comment_meta( $id, '_wp_mem_mentions', true );
		if ( ! is_array( $mentions ) || ! in_array( 'page', array_column( $mentions, 'type' ), true ) ) {
			continue;
		}
		$text = wp_mem_sharing_format_content_for_viewer( $comment->comment_content, $mentions, $user_id );
		$items[ $index ]['message'] = wp_mem_sharing_comment_preview( $item['actorName'] ?? '', $item['kind'] ?? 'reply', $text );
	}
	return $items;
}


function wp_mem_sharing_comment_preview( string $actor_name, string $kind, string $content, string $scope = 'comment' ): mixed {
	$excerpt = wp_trim_words( $content, 14, '…' );
	if ( 'mention' === $kind ) {
		return sprintf( __( '%1$s mentioned you: %2$s', 'wp-mem' ), $actor_name, $excerpt );
	}
	if ( 'page_author' === $kind ) {
		return 'note' === $scope
			? sprintf( __( '%1$s added a note: %2$s', 'wp-mem' ), $actor_name, $excerpt )
			: sprintf( __( '%1$s commented: %2$s', 'wp-mem' ), $actor_name, $excerpt );
	}
	return sprintf( __( '%1$s replied: %2$s', 'wp-mem' ), $actor_name, $excerpt );
}

/**
 * Dispatch deduplicated mention, reply, and explicit page-owner alerts to eligible recipients.
 *
 * - Excludes sender.
 * - Distinguishes real thread replies from new top-level comments/notes so an opted-out
 *   top-level mention never falls back to a reply alert.
 * - Prefers 'mention' over 'reply' on each channel independently when a genuine thread
 *   participant is also mentioned, emitting at most one inbox alert and one email per event.
 * - Uses explicit page-owner alerts only for unmentioned, non-replying page authors.
 * - Rechecks per-page access (and edit access for editorial notes) before delivery.
 *
 * @param int                  $actor_id         Acting user ID.
 * @param string               $scope            'comment' | 'note'.
 * @param string               $thread_id        Thread identifier.
 * @param string               $event_id         Unique event identifier for deduplication.
 * @param string               $content          Message text.
 * @param array<int, int>      $mentioned_ids    User IDs mentioned in message.
 * @param array<int, int>      $participant_ids  Genuine thread participant user IDs for replies.
 * @param array                $mentions         Structured mentions for this message.
 * @param array<string, mixed> $options          Optional context: ['isReply' => bool, 'pageAuthorId' => int, 'messageId' => string, 'targetUrl' => string].
 */
function wp_mem_sharing_notify_discussion( WP_Post $post, int $actor_id, string $scope, string $thread_id, string $event_id, string $content, array $mentioned_ids, array $participant_ids, array $mentions = array(), mixed $options = array() ): void {
	$actor      = get_userdata( $actor_id );
	$actor_name = $actor ? $actor->display_name : __( 'A collaborator', 'wp-mem' );
	$page_title = '' !== trim( $post->post_title ) ? $post->post_title : __( 'Untitled page', 'wp-mem' );
	$options    = is_array( $options ) ? $options : array();

	$is_reply_event = array_key_exists( 'isReply', $options )
		? (bool) $options['isReply']
		: ! empty( $participant_ids );
	$page_author_id = isset( $options['pageAuthorId'] ) ? absint( $options['pageAuthorId'] ) : 0;
	$message_id     = isset( $options['messageId'] ) ? (string) $options['messageId'] : '';
	$url            = ! empty( $options['targetUrl'] ) && is_string( $options['targetUrl'] )
		? $options['targetUrl']
		: wp_mem_sharing_discussion_thread_url( $post->ID, $scope, $thread_id, $message_id );

	$mention_map = array();
	foreach ( array_unique( array_map( 'absint', $mentioned_ids ) ) as $uid ) {
		if ( $uid > 0 && $uid !== absint( $actor_id ) ) {
			$mention_map[ $uid ] = true;
		}
	}

	$reply_map = array();
	if ( $is_reply_event ) {
		foreach ( array_unique( array_map( 'absint', $participant_ids ) ) as $uid ) {
			if ( $uid > 0 && $uid !== absint( $actor_id ) ) {
				$reply_map[ $uid ] = true;
			}
		}
	}

	$author_map = array();
	if ( $page_author_id > 0 && $page_author_id !== absint( $actor_id ) ) {
		$author_map[ $page_author_id ] = true;
	}

	$recipient_ids  = array_keys( $mention_map + $reply_map + $author_map );
	$required_level = ( 'note' === $scope ) ? 'edit' : 'read';
	$email_preview  = wp_mem_sharing_format_content_for_viewer( $content, $mentions, 0 );
	$site_name      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

	foreach ( $recipient_ids as $uid ) {
		if ( ! wp_mem_sharing_can( $post->ID, $required_level, $uid ) ) {
			continue;
		}

		$is_mention     = ! empty( $mention_map[ $uid ] );
		$is_reply       = ! empty( $reply_map[ $uid ] );
		$is_page_author = ! empty( $author_map[ $uid ] );

		if ( function_exists( 'wp_mem_notifications_resolve_channels' ) ) {
			$channels = wp_mem_notifications_resolve_channels(
				$uid,
				$is_mention,
				$is_reply,
				array(
					'scope'        => $scope,
					'isPageAuthor' => $is_page_author,
				)
			);
		} else {
			$fallback = $is_mention ? 'mention' : ( $is_reply ? 'reply' : ( $is_page_author ? 'page_author' : null ) );
			$channels = array(
				'inbox' => $fallback,
				'email' => $fallback,
			);
		}

		$inbox_kind = $channels['inbox'];
		$email_kind = $channels['email'];
		if ( null === $inbox_kind && null === $email_kind ) {
			continue;
		}

		if ( null !== $inbox_kind ) {
			$is_restricted = ( 'publish' !== $post->post_status ) || ! empty( $post->post_password ) || ( 'note' === $scope );
			$inbox_content = wp_mem_sharing_mask_legacy_page_titles( wp_strip_all_tags( (string) $content ), $mentions, $uid );
			if ( $is_restricted ) {
				if ( 'mention' === $inbox_kind ) {
					$excerpt = sprintf( __( '%s mentioned you in a private discussion.', 'wp-mem' ), $actor_name );
				} elseif ( 'page_author' === $inbox_kind ) {
					$excerpt = 'note' === $scope
						? sprintf( __( '%s added a note in a private discussion.', 'wp-mem' ), $actor_name )
						: sprintf( __( '%s commented in a private discussion.', 'wp-mem' ), $actor_name );
				} else {
					$excerpt = sprintf( __( '%s replied in a private discussion.', 'wp-mem' ), $actor_name );
				}
			} else {
				$excerpt = wp_mem_sharing_comment_preview( $actor_name, $inbox_kind, $inbox_content, $scope );
			}

			$event_key = sprintf( '%s:%d:%s:%s', $scope, $post->ID, $event_id, $uid );

			wp_mem_sharing_add_inbox_item(
				$uid,
				array(
					'pageId'    => $post->ID,
					'title'     => $page_title,
					'message'   => $excerpt,
					'threadId'  => $thread_id,
					'kind'      => $inbox_kind,
					'scope'     => $scope,
					'eventKey'  => $event_key,
					'actorName' => $actor_name,
				)
			);
		}

		if ( null !== $email_kind ) {
			$recipient = get_userdata( $uid );
			if ( $recipient && ! empty( $recipient->user_email ) ) {
				if ( 'mention' === $email_kind ) {
					$subject = sprintf( __( '[%1$s] %2$s mentioned you on "%3$s"', 'wp-mem' ), $site_name, $actor_name, $page_title );
				} elseif ( 'page_author' === $email_kind ) {
					$subject = 'note' === $scope
						? sprintf( __( '[%1$s] New note from %2$s on "%3$s"', 'wp-mem' ), $site_name, $actor_name, $page_title )
						: sprintf( __( '[%1$s] New comment from %2$s on "%3$s"', 'wp-mem' ), $site_name, $actor_name, $page_title );
				} else {
					$subject = sprintf( __( '[%1$s] New reply from %2$s on "%3$s"', 'wp-mem' ), $site_name, $actor_name, $page_title );
				}

				wp_mem_sharing_dispatch_email(
					$uid,
					$recipient->user_email,
					$post->ID,
					$email_kind,
					$subject,
					$email_preview,
					$url,
					$scope
				);
			}
		}
	}
}

/**
 * Check whether a viewer (signed-in user ID, or 0 for public/anonymous context)
 * may view a mentioned page's title.
 *
 * @param int $page_id Mentioned page ID.
 * @param int $user_id Viewing user ID (0 for anonymous / email-safe public check).
 */
function wp_mem_sharing_can_view_mentioned_page( int $page_id, int $user_id = 0 ): bool {
	$page_id = absint( $page_id );
	$user_id = absint( $user_id );
	if ( $page_id <= 0 || $user_id <= 0 ) {
		return false;
	}
	if ( function_exists( 'wp_mem_permissions_can_read_document' ) ) {
		return wp_mem_permissions_can_read_document( $page_id, $user_id, WP_Mem_Document_Read_Policy::Document );
	}
	return wp_mem_sharing_can( $page_id, 'read', $user_id );
}

/**
 * Replace occurrences of a page title (with optional leading @) with a placeholder.
 *
 * @param string $text        Input text.
 * @param string $title       Page title to replace.
 * @param string $placeholder Replacement text or token.
 */
function wp_mem_sharing_replace_title_with_placeholder( string $text, string $title, string $placeholder ): string {
	$title = trim( (string) $title );
	if ( '' === $title || '' === $text ) {
		return $text;
	}
	$quoted = preg_quote( $title, '/' );
	$prefix = preg_match( '/^\w/u', $title ) ? '(?<!\w)' : '';
	$suffix = preg_match( '/\w$/u', $title ) ? '(?!\w)' : '';
	$result = preg_replace_callback(
		'/' . $prefix . '@?' . $quoted . $suffix . '/iu',
		static function () use ( $placeholder ): mixed {
			return $placeholder;
		},
		$text
	);
	return is_string( $result ) ? $result : $text;
}

/**
 * Convert plain-text page mention labels in submitted comment/note text into
 * canonical [[page:ID]] tokens before persisting so private titles are never
 * stored in plain text.
 *
 * @param string $content      Submitted comment or note text.
 * @param mixed  $raw_mentions Raw mentions payload from request.
 * @param int    $author_id    Submitting user ID.
 */
function wp_mem_sharing_tokenize_page_mentions( string $content, mixed $raw_mentions, int $author_id ): string {
	$text      = (string) $content;
	$author_id = absint( $author_id );
	if ( '' === $text ) {
		return $text;
	}

	// Prevent an unauthorized commenter from forging a [[page:ID]] token for an inaccessible page.
	if ( false !== strpos( $text, '[[page:' ) ) {
		$replaced = preg_replace_callback(
			'/\[\[page:(\d+)\]\]/',
			static function ( array $matches ) use ( $author_id ): mixed {
				$pid = absint( $matches[1] );
				return wp_mem_sharing_can_view_mentioned_page( $pid, $author_id )
					? $matches[0]
					: __( 'Private page', 'wp-mem' );
			},
			$text
		);
		if ( is_string( $replaced ) ) {
			$text = $replaced;
		}
	}

	if ( ! is_array( $raw_mentions ) || empty( $raw_mentions ) ) {
		return $text;
	}

	$candidates = array();
	foreach ( $raw_mentions as $item ) {
		if ( ! is_array( $item ) || 'page' !== sanitize_key( $item['type'] ?? '' ) ) {
			continue;
		}
		$pid = absint( $item['id'] ?? 0 );
		if ( $pid <= 0 || ! wp_mem_sharing_can_view_mentioned_page( $pid, $author_id ) ) {
			continue;
		}
		$labels = array();
		$raw_label = trim( sanitize_text_field( (string) ( $item['label'] ?? '' ) ) );
		if ( '' !== $raw_label ) {
			$labels[] = $raw_label;
		}
		$target = get_post( $pid );
		if ( $target instanceof WP_Post && '' !== trim( $target->post_title ) ) {
			$labels[] = trim( $target->post_title );
			$decoded  = trim( html_entity_decode( $target->post_title, ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $decoded ) {
				$labels[] = $decoded;
			}
		}
		foreach ( array_unique( $labels ) as $label ) {
			$candidates[] = array(
				'id'    => $pid,
				'label' => $label,
			);
		}
	}

	usort(
		$candidates,
		static function ( mixed $a, mixed $b ): mixed {
			return strlen( $b['label'] ) <=> strlen( $a['label'] );
		}
	);

	foreach ( $candidates as $cand ) {
		$text = wp_mem_sharing_replace_title_with_placeholder( $text, $cand['label'], '[[page:' . $cand['id'] . ']]' );
	}

	return $text;
}

/**
 * Mask legacy plain-text titles of inaccessible mentioned pages in text.
 *
 * @param string                           $text            Text to sanitize.
 * @param array<int, array<string, mixed>> $stored_mentions Stored mentions metadata.
 * @param int                              $user_id         Viewing user ID.
 */
function wp_mem_sharing_mask_legacy_page_titles( string $text, mixed $stored_mentions, int $user_id ): string {
	if ( '' === $text || ! is_array( $stored_mentions ) || empty( $stored_mentions ) ) {
		return $text;
	}

	$titles = array();
	foreach ( $stored_mentions as $item ) {
		if ( ! is_array( $item ) || 'page' !== (string) ( $item['type'] ?? '' ) ) {
			continue;
		}
		$pid = absint( $item['id'] ?? 0 );
		if ( $pid > 0 && wp_mem_sharing_can_view_mentioned_page( $pid, $user_id ) ) {
			continue;
		}
		$stored_label = trim( (string) ( $item['label'] ?? '' ) );
		if ( '' !== $stored_label ) {
			$titles[] = $stored_label;
		}
		if ( $pid > 0 ) {
			$target = get_post( $pid );
			if ( $target instanceof WP_Post && '' !== trim( $target->post_title ) ) {
				$titles[] = trim( $target->post_title );
				$decoded  = trim( html_entity_decode( $target->post_title, ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $decoded ) {
					$titles[] = $decoded;
				}
			}
		}
	}

	$titles = array_values( array_unique( $titles ) );
	usort(
		$titles,
		static function ( mixed $a, mixed $b ): mixed {
			return strlen( $b ) <=> strlen( $a );
		}
	);

	$placeholder = __( 'Private page', 'wp-mem' );
	foreach ( $titles as $title ) {
		$text = wp_mem_sharing_replace_title_with_placeholder( $text, $title, $placeholder );
	}

	return $text;
}

/**
 * Resolve [[page:ID]] tokens and mask any inaccessible legacy page titles for a viewer.
 *
 * @param string                           $text            Text containing tokens or legacy titles.
 * @param array<int, array<string, mixed>> $stored_mentions Stored mentions metadata.
 * @param int                              $user_id         Viewing user ID (0 for anonymous/public).
 * @param bool                             $escape_html     Whether to HTML-escape resolved titles.
 */
function wp_mem_sharing_resolve_page_tokens_in_text( string $text, array $stored_mentions, int $user_id, bool $escape_html = false ): string {
	$text = (string) $text;
	if ( '' === $text ) {
		return '';
	}

	$placeholder = __( 'Private page', 'wp-mem' );
	if ( $escape_html ) {
		$placeholder = esc_html( $placeholder );
	}
	if ( false !== strpos( $text, '[[page:' ) ) {
		$resolved = preg_replace_callback(
			'/\[\[page:(\d+)\]\]/',
			static function ( array $matches ) use ( $user_id, $placeholder, $escape_html ): mixed {
				$pid = absint( $matches[1] );
				if ( $pid > 0 && wp_mem_sharing_can_view_mentioned_page( $pid, $user_id ) ) {
					$target = get_post( $pid );
					$title  = ( $target instanceof WP_Post && '' !== trim( $target->post_title ) )
						? $target->post_title
						: __( 'Untitled page', 'wp-mem' );
					return $escape_html ? esc_html( $title ) : $title;
				}
				return $placeholder;
			},
			$text
		);
		if ( is_string( $resolved ) ) {
			$text = $resolved;
		}
	}

	return wp_mem_sharing_mask_legacy_page_titles( $text, $stored_mentions, $user_id );
}

/**
 * Format stored comment/note content for a specific viewer, stripping HTML tags,
 * resolving [[page:ID]] tokens, and masking any inaccessible private page titles.
 *
 * @param string                           $content         Stored comment or note content.
 * @param array<int, array<string, mixed>> $stored_mentions Stored mentions metadata.
 * @param int                              $user_id         Viewing user ID.
 */
function wp_mem_sharing_format_content_for_viewer( string $content, array $stored_mentions, int $user_id ): string {
	$plain = wp_strip_all_tags( (string) $content );
	return wp_mem_sharing_resolve_page_tokens_in_text( $plain, $stored_mentions, $user_id );
}

/**
 * Sanitize structured mentions submitted with a comment or editorial note.
 *
 * @param mixed $raw_mentions Mentions array from request.
 * @param int   $author_id    Submitting user ID (defaults to current user).
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_sanitize_mentions( mixed $raw_mentions, int $author_id = 0 ): array {
	if ( ! is_array( $raw_mentions ) ) {
		return array();
	}
	$author_id = $author_id > 0 ? absint( $author_id ) : get_current_user_id();
	$clean     = array();
	foreach ( $raw_mentions as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$type = sanitize_key( $item['type'] ?? '' );
		if ( ! in_array( $type, array( 'person', 'page', 'date' ), true ) ) {
			continue;
		}
		if ( 'person' === $type ) {
			$uid = absint( $item['id'] ?? 0 );
			if ( $uid > 0 ) {
				$user    = get_userdata( $uid );
				$clean[] = array(
					'type'  => 'person',
					'id'    => $uid,
					'label' => $user ? $user->display_name : sanitize_text_field( (string) ( $item['label'] ?? '' ) ),
				);
			}
		} elseif ( 'page' === $type ) {
			$pid = absint( $item['id'] ?? 0 );
			if ( $pid > 0 && wp_mem_sharing_can_view_mentioned_page( $pid, $author_id ) ) {
				// Store only the page ID so restricted titles are never persisted in comment/note meta.
				$clean[] = array(
					'type' => 'page',
					'id'   => $pid,
				);
			}
		} elseif ( 'date' === $type ) {
			$val = sanitize_text_field( (string) ( $item['value'] ?? '' ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $val ) ) {
				$clean[] = array(
					'type'  => 'date',
					'value' => $val,
					'label' => $val,
				);
			}
		}
	}
	return $clean;
}

/**
 * Resolve mentions for display to the current viewer, masking inaccessible private pages.
 *
 * @param array<int, array<string, mixed>> $mentions Stored mentions.
 * @param int                              $user_id  Viewing user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_resolve_mentions_for_viewer( mixed $mentions, int $user_id ): array {
	if ( ! is_array( $mentions ) ) {
		return array();
	}
	$resolved = array();
	foreach ( $mentions as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$type = (string) ( $item['type'] ?? '' );
		if ( 'person' === $type ) {
			$uid        = absint( $item['id'] ?? 0 );
			$user       = $uid > 0 ? get_userdata( $uid ) : false;
			$resolved[] = array(
				'type'  => 'person',
				'id'    => $uid,
				'label' => $user ? $user->display_name : sanitize_text_field( (string) ( $item['label'] ?? __( 'Unknown user', 'wp-mem' ) ) ),
			);
		} elseif ( 'page' === $type ) {
			$pid = absint( $item['id'] ?? 0 );
			if ( $pid > 0 && wp_mem_sharing_can_view_mentioned_page( $pid, $user_id ) ) {
				$target     = get_post( $pid );
				$resolved[] = array(
					'type'       => 'page',
					'id'         => $pid,
					'accessible' => true,
					'label'      => ( $target instanceof WP_Post && '' !== trim( $target->post_title ) ) ? $target->post_title : __( 'Untitled page', 'wp-mem' ),
				);
			} else {
				// Mask inaccessible private page title and link.
				$resolved[] = array(
					'type'       => 'page',
					'id'         => 0,
					'accessible' => false,
					'label'      => __( 'Private page', 'wp-mem' ),
				);
			}
		} elseif ( 'date' === $type ) {
			$val        = sanitize_text_field( (string) ( $item['value'] ?? '' ) );
			$resolved[] = array(
				'type'  => 'date',
				'value' => $val,
				'label' => $val,
			);
		}
	}
	return $resolved;
}

/**
 * Read legacy post-meta private editorial notes for a page (_wp_mem_editorial_notes).
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_meta_editorial_notes( int $page_id ): array {
	$raw = get_post_meta( absint( $page_id ), '_wp_mem_editorial_notes', true );
	return is_array( $raw ) ? array_values( $raw ) : array();
}

/**
 * Read all private editorial notes for a page (WordPress core Notes plus legacy post meta).
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_editorial_notes( int $page_id ): array {
	$page_id    = absint( $page_id );
	$core_notes = function_exists( 'wp_mem_core_notes_get_threads' )
		? wp_mem_core_notes_get_threads( $page_id )
		: array();
	$meta_notes = wp_mem_sharing_get_meta_editorial_notes( $page_id );

	if ( empty( $core_notes ) ) {
		return $meta_notes;
	}
	if ( empty( $meta_notes ) ) {
		return $core_notes;
	}

	$merged = array_merge( $core_notes, $meta_notes );
	usort(
		$merged,
		static function ( mixed $a, mixed $b ): mixed {
			return absint( $a['created_at'] ?? 0 ) <=> absint( $b['created_at'] ?? 0 );
		}
	);
	return array_values( $merged );
}

/**
 * Persist private editorial notes for a page.
 *
 * @param array<int, array<string, mixed>> $notes   Notes list.
 */
function wp_mem_sharing_save_editorial_notes( int $page_id, array $notes ): void {
	update_post_meta( absint( $page_id ), '_wp_mem_editorial_notes', array_values( $notes ) );
}

function wp_mem_sharing_mb_len( string $text ): mixed {
	$text = (string) $text;
	return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
}

function wp_mem_sharing_mb_sub( string $text, mixed $start, mixed $length = null ): mixed {
	$text = (string) $text;
	if ( function_exists( 'mb_substr' ) ) {
		return null === $length ? mb_substr( $text, $start, null, 'UTF-8' ) : mb_substr( $text, $start, $length, 'UTF-8' );
	}
	return null === $length ? substr( $text, $start ) : substr( $text, $start, $length );
}

function wp_mem_sharing_mb_pos( string $haystack, string $needle, int $offset = 0 ): mixed {
	$haystack = (string) $haystack;
	$needle   = (string) $needle;
	if ( function_exists( 'mb_strpos' ) ) {
		return mb_strpos( $haystack, $needle, $offset, 'UTF-8' );
	}
	return strpos( $haystack, $needle, $offset );
}

/**
 * Sanitize bounded prefix or suffix context for a text-quote anchor while
 * preserving the single boundary space adjacent to the quoted phrase.
 *
 * @param mixed  $value   Raw context string.
 * @param string $side    'prefix' or 'suffix'.
 * @param int    $max_len Maximum character length (default 64).
 */
function wp_mem_sharing_sanitize_anchor_context( mixed $value, string $side = 'prefix', int $max_len = 64 ): string {
	if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
		return '';
	}
	$text = wp_check_invalid_utf8( (string) $value );
	$text = wp_strip_all_tags( $text, false );
	$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
	$text = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
	$limit = max( 1, absint( $max_len ) );

	if ( 'prefix' === $side ) {
		$text = ltrim( $text, ' ' );
		$len  = wp_mem_sharing_mb_len( $text );
		return $len > $limit ? wp_mem_sharing_mb_sub( $text, $len - $limit ) : $text;
	}

	$text = rtrim( $text, ' ' );
	$len  = wp_mem_sharing_mb_len( $text );
	return $len > $limit ? wp_mem_sharing_mb_sub( $text, 0, $limit ) : $text;
}

/**
 * Extract block-separated, entity-decoded plain text from a document for anchor resolution.
 *
 * @param WP_Post $post    Page or record post object.
 * @param int     $user_id Viewing editor ID.
 */
function wp_mem_sharing_extract_plain_text( WP_Post $post, int $user_id = 0 ): string {
	$html = (string) $post->post_content;
	if ( '' === trim( $html ) ) {
		return '';
	}
	if ( $user_id > 0 && (int) $user_id === (int) get_current_user_id() && function_exists( 'wp_mem_mentions_render_resolved_html' ) ) {
		$html = (string) wp_mem_mentions_render_resolved_html( $html );
	}
	$html = (string) preg_replace( '/<br\s*\/?>/i', "\n", $html );
	$html = (string) preg_replace(
		'/<\/(?:p|div|li|h[1-6]|blockquote|pre|tr|td|th|dt|dd|figcaption|section|article|header|footer)>/i',
		"$0\n",
		$html
	);
	$plain = wp_strip_all_tags( $html, false );
	$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( $plain );
}

/**
 * Normalize typographic quotes to ASCII equivalents for fallback comparison.
 *
 * @param string $text Input text.
 */
function wp_mem_sharing_normalize_typography( string $text ): string {
	return str_replace(
		array( "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}" ),
		array( "'", "'", '"', '"' ),
		(string) $text
	);
}

/**
 * Find all occurrences of a quote using whitespace + typographic normalization,
 * mapped back to exact character offsets in the original plain text.
 *
 * @param string $plain_text Current document plain text.
 * @param string $quote      Quote text.
 * @return array<int, array{start: int, end: int}>
 */
function wp_mem_sharing_find_normalized_matches( string $plain_text, string $quote ): array {
	$norm_quote = wp_mem_sharing_normalize_typography(
		trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $quote ) )
	);
	if ( '' === $norm_quote ) {
		return array();
	}

	$chars = preg_split( '//u', $plain_text, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $chars ) || empty( $chars ) ) {
		return array();
	}

	$norm      = '';
	$map_start = array();
	$map_end   = array();
	$count     = count( $chars );
	$i         = 0;

	while ( $i < $count ) {
		if ( 1 === preg_match( '/^[\s\x{00A0}]$/u', $chars[ $i ] ) ) {
			$start = $i;
			while ( $i < $count && 1 === preg_match( '/^[\s\x{00A0}]$/u', $chars[ $i ] ) ) {
				++$i;
			}
			$norm       .= ' ';
			$map_start[] = $start;
			$map_end[]   = $i;
			continue;
		}
		$norm       .= wp_mem_sharing_normalize_typography( $chars[ $i ] );
		$map_start[] = $i;
		$map_end[]   = $i + 1;
		++$i;
	}

	$matches    = array();
	$quote_len  = wp_mem_sharing_mb_len( $norm_quote );
	$norm_len   = wp_mem_sharing_mb_len( $norm );
	$offset     = 0;

	while ( $offset <= $norm_len - $quote_len ) {
		$idx = wp_mem_sharing_mb_pos( $norm, $norm_quote, $offset );
		if ( false === $idx ) {
			break;
		}
		$matches[] = array(
			'start' => $map_start[ $idx ],
			'end'   => $map_end[ $idx + $quote_len - 1 ],
		);
		$offset    = $idx + 1;
	}

	return $matches;
}

/**
 * Word-boundary-aware common suffix score for prefix context disambiguation.
 *
 * @param string $candidate     Candidate text preceding the quote.
 * @param string $anchor_prefix Stored anchor prefix.
 * @param int    $context_limit Context character limit.
 */
function wp_mem_sharing_anchor_suffix_score( string $candidate, string $anchor_prefix, int $context_limit = 64 ): int {
	$c_chars = preg_split( '//u', $candidate, -1, PREG_SPLIT_NO_EMPTY );
	$a_chars = preg_split( '//u', $anchor_prefix, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $c_chars ) || ! is_array( $a_chars ) ) {
		return 0;
	}

	$c_len   = count( $c_chars );
	$a_len   = count( $a_chars );
	$max_len = min( $c_len, $a_len );
	$len     = 0;

	while ( $len < $max_len && $c_chars[ $c_len - 1 - $len ] === $a_chars[ $a_len - 1 - $len ] ) {
		++$len;
	}
	if ( 0 === $len ) {
		return 0;
	}

	$common            = implode( '', array_slice( $a_chars, $a_len - $len ) );
	$first_is_word     = 1 === preg_match( '/^[\p{L}\p{N}_]$/u', $a_chars[ $a_len - $len ] );
	$c_has_word_before = ( $c_len - $len > 0 ) && 1 === preg_match( '/^[\p{L}\p{N}_]$/u', $c_chars[ $c_len - $len - 1 ] );
	$a_has_word_before = ( $a_len - $len > 0 ) && 1 === preg_match( '/^[\p{L}\p{N}_]$/u', $a_chars[ $a_len - $len - 1 ] );

	if ( $first_is_word && $c_has_word_before && ( $a_has_word_before || $len < $context_limit ) ) {
		$common = (string) preg_replace( '/^[\p{L}\p{N}_]+/u', '', $common );
	}

	return 1 === preg_match( '/\S/u', $common ) ? wp_mem_sharing_mb_len( $common ) : 0;
}

/**
 * Word-boundary-aware common prefix score for suffix context disambiguation.
 *
 * @param string $candidate     Candidate text following the quote.
 * @param string $anchor_suffix Stored anchor suffix.
 * @param int    $context_limit Context character limit.
 */
function wp_mem_sharing_anchor_prefix_score( string $candidate, string $anchor_suffix, int $context_limit = 64 ): int {
	$c_chars = preg_split( '//u', $candidate, -1, PREG_SPLIT_NO_EMPTY );
	$a_chars = preg_split( '//u', $anchor_suffix, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $c_chars ) || ! is_array( $a_chars ) ) {
		return 0;
	}

	$c_len   = count( $c_chars );
	$a_len   = count( $a_chars );
	$max_len = min( $c_len, $a_len );
	$len     = 0;

	while ( $len < $max_len && $c_chars[ $len ] === $a_chars[ $len ] ) {
		++$len;
	}
	if ( 0 === $len ) {
		return 0;
	}

	$common           = implode( '', array_slice( $a_chars, 0, $len ) );
	$last_is_word     = 1 === preg_match( '/^[\p{L}\p{N}_]$/u', $a_chars[ $len - 1 ] );
	$c_has_word_after = ( $c_len > $len ) && 1 === preg_match( '/^[\p{L}\p{N}_]$/u', $c_chars[ $len ] );
	$a_has_word_after = ( $a_len > $len ) && 1 === preg_match( '/^[\p{L}\p{N}_]$/u', $a_chars[ $len ] );

	if ( $last_is_word && $c_has_word_after && ( $a_has_word_after || $len < $context_limit ) ) {
		$common = (string) preg_replace( '/[\p{L}\p{N}_]+$/u', '', $common );
	}

	return 1 === preg_match( '/\S/u', $common ) ? wp_mem_sharing_mb_len( $common ) : 0;
}

/**
 * Recompute anchor status (exact offset, ambiguous, or orphaned) against current page text.
 *
 * @param array<string, mixed>|null $anchor     Stored anchor data.
 * @param string                    $plain_text Block-separated page content text.
 * @return array<string, mixed>|null
 */
function wp_mem_sharing_resolve_anchor( mixed $anchor, string $plain_text ): ?array {
	if ( ! is_array( $anchor ) || empty( $anchor['quote'] ) ) {
		return null;
	}

	$quote = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', (string) $anchor['quote'] ) );
	if ( '' === $quote ) {
		return null;
	}

	$block_id      = sanitize_text_field( (string) ( $anchor['blockId'] ?? '' ) );
	$prefix        = wp_mem_sharing_sanitize_anchor_context( $anchor['prefix'] ?? '', 'prefix' );
	$suffix        = wp_mem_sharing_sanitize_anchor_context( $anchor['suffix'] ?? '', 'suffix' );
	$plain_text    = (string) $plain_text;
	$context_limit = 64;

	$matches   = array();
	$quote_len = wp_mem_sharing_mb_len( $quote );
	$text_len  = wp_mem_sharing_mb_len( $plain_text );
	$offset    = 0;

	while ( $offset <= $text_len - $quote_len ) {
		$pos = wp_mem_sharing_mb_pos( $plain_text, $quote, $offset );
		if ( false === $pos ) {
			break;
		}
		$matches[] = array(
			'start' => (int) $pos,
			'end'   => (int) ( $pos + $quote_len ),
		);
		$offset    = $pos + 1;
	}

	if ( empty( $matches ) ) {
		$matches = wp_mem_sharing_find_normalized_matches( $plain_text, $quote );
	}

	$match_count = count( $matches );
	if ( 0 === $match_count ) {
		return array(
			'blockId'     => $block_id,
			'quote'       => $quote,
			'prefix'      => $prefix,
			'suffix'      => $suffix,
			'startOffset' => null,
			'endOffset'   => null,
			'orphaned'    => true,
			'ambiguous'   => false,
			'matchCount'  => 0,
		);
	}

	if ( 1 === $match_count ) {
		return array(
			'blockId'     => $block_id,
			'quote'       => $quote,
			'prefix'      => $prefix,
			'suffix'      => $suffix,
			'startOffset' => $matches[0]['start'],
			'endOffset'   => $matches[0]['end'],
			'orphaned'    => false,
			'ambiguous'   => false,
			'matchCount'  => 1,
		);
	}

	$norm_prefix  = wp_mem_sharing_normalize_typography( $prefix );
	$norm_suffix  = wp_mem_sharing_normalize_typography( $suffix );
	$best_score   = 0;
	$best_matches = array();

	foreach ( $matches as $candidate ) {
		$prefix_score = 0;
		if ( '' !== $norm_prefix ) {
			$win_start   = max( 0, $candidate['start'] - ( $context_limit * 2 ) );
			$before      = wp_mem_sharing_mb_sub( $plain_text, $win_start, $candidate['start'] - $win_start );
			$norm_before = wp_mem_sharing_normalize_typography(
				wp_mem_sharing_sanitize_anchor_context( $before, 'prefix', $context_limit * 2 )
			);
			$prefix_score = wp_mem_sharing_anchor_suffix_score( $norm_before, $norm_prefix, $context_limit );
			if ( ' ' !== substr( $norm_prefix, -1 ) && ' ' === substr( $norm_before, -1 ) ) {
				$prefix_score = max(
					$prefix_score,
					wp_mem_sharing_anchor_suffix_score( rtrim( $norm_before, ' ' ), $norm_prefix, $context_limit )
				);
			}
		}

		$suffix_score = 0;
		if ( '' !== $norm_suffix ) {
			$after       = wp_mem_sharing_mb_sub( $plain_text, $candidate['end'], $context_limit * 2 );
			$norm_after  = wp_mem_sharing_normalize_typography(
				wp_mem_sharing_sanitize_anchor_context( $after, 'suffix', $context_limit * 2 )
			);
			$suffix_score = wp_mem_sharing_anchor_prefix_score( $norm_after, $norm_suffix, $context_limit );
			if ( ' ' !== substr( $norm_suffix, 0, 1 ) && ' ' === substr( $norm_after, 0, 1 ) ) {
				$suffix_score = max(
					$suffix_score,
					wp_mem_sharing_anchor_prefix_score( ltrim( $norm_after, ' ' ), $norm_suffix, $context_limit )
				);
			}
		}

		$score = $prefix_score + $suffix_score;
		if ( $score > $best_score ) {
			$best_score   = $score;
			$best_matches = array( $candidate );
		} elseif ( $score === $best_score && $score > 0 ) {
			$best_matches[] = $candidate;
		}
	}

	if ( $best_score > 0 && 1 === count( $best_matches ) ) {
		return array(
			'blockId'     => $block_id,
			'quote'       => $quote,
			'prefix'      => $prefix,
			'suffix'      => $suffix,
			'startOffset' => $best_matches[0]['start'],
			'endOffset'   => $best_matches[0]['end'],
			'orphaned'    => false,
			'ambiguous'   => false,
			'matchCount'  => $match_count,
		);
	}

	return array(
		'blockId'     => $block_id,
		'quote'       => $quote,
		'prefix'      => $prefix,
		'suffix'      => $suffix,
		'startOffset' => null,
		'endOffset'   => null,
		'orphaned'    => false,
		'ambiguous'   => true,
		'matchCount'  => $match_count,
	);
}

/**
 * Read and prune active editor presence sessions for a page.
 * Removes sessions older than WP_MEM_SHARING_PRESENCE_TTL or belonging to users
 * who have lost edit access to this page.
 *
 * @param int|null $now     Optional Unix timestamp override (defaults to current server time).
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_active_presence( int $page_id, mixed $now = null ): array {
	$page_id = absint( $page_id );
	$key     = 'wp_mem_presence_' . $page_id;
	$stored  = get_transient( $key );
	if ( ! is_array( $stored ) ) {
		return array();
	}

	$now     = is_numeric( $now ) ? (int) $now : (int) apply_filters( 'wp_mem_presence_now', time(), $page_id );
	$pruned  = array();
	$changed = false;

	foreach ( $stored as $sid => $session ) {
		if ( ! is_array( $session ) ) {
			$changed = true;
			continue;
		}
		$uid       = absint( $session['userId'] ?? 0 );
		$last_seen = absint( $session['lastSeen'] ?? 0 );
		if ( $uid <= 0 || ( $now - $last_seen ) > WP_MEM_SHARING_PRESENCE_TTL ) {
			$changed = true;
			continue;
		}
		if ( ! wp_mem_sharing_can( $page_id, 'edit', $uid ) ) {
			$changed = true;
			continue;
		}
		if ( 'editing' !== ( $session['mode'] ?? '' ) ) {
			$needs_norm = 'viewing' !== ( $session['mode'] ?? '' )
				|| '' !== (string) ( $session['blockId'] ?? '' )
				|| '' !== (string) ( $session['blockLabel'] ?? '' )
				|| null !== ( $session['selection'] ?? null );
			$session['mode']       = 'viewing';
			$session['blockId']    = '';
			$session['blockLabel'] = '';
			$session['selection']  = null;
			if ( $needs_norm ) {
				$changed = true;
			}
		}
		$pruned[ $sid ] = $session;
	}

	if ( $changed ) {
		if ( empty( $pruned ) ) {
			delete_transient( $key );
		} else {
			set_transient( $key, $pruned, WP_MEM_SHARING_PRESENCE_TTL * 2 );
		}
	}

	return array_values( $pruned );
}

/**
 * Remove all active presence sessions for a specific user on a page (e.g. on revocation).
 *
 * @param string $session_id Optional specific session ID; if empty removes all sessions for user.
 */
function wp_mem_sharing_remove_presence( int $page_id, int $user_id, string $session_id = '' ): void {
	$page_id = absint( $page_id );
	$user_id = absint( $user_id );
	$key     = 'wp_mem_presence_' . $page_id;
	$stored  = get_transient( $key );
	if ( ! is_array( $stored ) ) {
		return;
	}

	$changed = false;
	foreach ( $stored as $sid => $session ) {
		if ( ! is_array( $session ) ) {
			unset( $stored[ $sid ] );
			$changed = true;
			continue;
		}
		$match_user    = absint( $session['userId'] ?? 0 ) === $user_id;
		$match_session = ( '' === $session_id ) || ( (string) $sid === (string) $session_id );
		if ( $match_user && $match_session ) {
			unset( $stored[ $sid ] );
			$changed = true;
		}
	}

	if ( $changed ) {
		if ( empty( $stored ) ) {
			delete_transient( $key );
		} else {
			set_transient( $key, $stored, WP_MEM_SHARING_PRESENCE_TTL * 2 );
		}
	}
}

/**
 * Format native WordPress post lock info for editors.
 *
 * @return array{locked: bool, userId: int, userName: string}
 */
function wp_mem_sharing_get_post_lock( int $page_id ): array {
	if ( ! function_exists( 'wp_check_post_lock' ) ) {
		$admin_post_file = ABSPATH . 'wp-admin/includes/post.php';
		if ( file_exists( $admin_post_file ) ) {
			require_once $admin_post_file;
		}
	}
	if ( ! function_exists( 'wp_check_post_lock' ) ) {
		return array(
			'locked'   => false,
			'userId'   => 0,
			'userName' => '',
		);
	}
	$lock_user_id = wp_check_post_lock( absint( $page_id ) );
	if ( ! $lock_user_id ) {
		return array(
			'locked'   => false,
			'userId'   => 0,
			'userName' => '',
		);
	}
	$user = get_userdata( absint( $lock_user_id ) );
	return array(
		'locked'   => true,
		'userId'   => absint( $lock_user_id ),
		'userName' => $user ? $user->display_name : __( 'Another editor', 'wp-mem' ),
	);
}

/**
 * Build workspace share URL for a page token or invite token.
 *
 * @param string $param   Query parameter name ('wp_mem_share' or 'wp_mem_invite').
 * @param string $token   Raw opaque token.
 */
function wp_mem_sharing_build_token_url( int $page_id, string $param, string $token ): string {
	return add_query_arg(
		array(
			$param        => $token,
			'wp_mem_page' => absint( $page_id ),
		),
		wp_mem_entry_workspace_url()
	);
}

/**
 * Format links for REST responses (never returns token_hash or raw secret).
 *
 * @param array<int, array<string, mixed>> $links    Raw stored links.
 * @param int                              $page_id  Optional document ID for effective level and per-item actions.
 * @param int                              $actor_id Optional acting user ID for per-item actions.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_format_links( array $links, int $page_id = 0, int $actor_id = 0 ): array {
	$now      = time();
	$out      = array();
	$page_id  = absint( $page_id );
	$actor_id = absint( $actor_id );
	foreach ( $links as $link ) {
		if ( ! is_array( $link ) || ! empty( $link['revoked_at'] ) ) {
			continue;
		}
		$expires_at = absint( $link['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		$record_page = $page_id > 0 ? $page_id : absint( $link['page_id'] ?? 0 );
		$level       = wp_mem_sharing_normalize_level( $link['level'] ?? 'view' );
		$effective   = $record_page > 0 ? wp_mem_sharing_effective_grant_level( $record_page, $level ) : $level;
		$actions     = ( $record_page > 0 && $actor_id > 0 && function_exists( 'wp_mem_resharing_item_actions' ) )
			? wp_mem_resharing_item_actions( $record_page, $actor_id, 'link', $link )
			: array(
				'canRevoke' => true,
				'managedBy' => 'manager',
				'reason'    => '',
			);
		$creator     = get_userdata( absint( $link['created_by'] ?? 0 ) );
		$out[]       = array(
			'id'             => (string) ( $link['id'] ?? '' ),
			'level'          => $level,
			'effectiveLevel' => '' !== $effective ? $effective : $level,
			'label'          => sanitize_text_field( (string) ( $link['label'] ?? '' ) ),
			'tokenPrefix'    => sanitize_text_field( (string) ( $link['token_prefix'] ?? '' ) ),
			'createdBy'      => $creator ? $creator->display_name : '',
			'createdAt'      => gmdate( 'c', absint( $link['created_at'] ?? $now ) ),
			'expiresAt'      => $expires_at > 0 ? gmdate( 'c', $expires_at ) : null,
			'actions'        => $actions,
		);
	}
	return $out;
}

/**
 * Format invitations for REST responses (only active/pending or accepted, no secret hash).
 *
 * @param array<int, array<string, mixed>> $invites  Raw stored invites.
 * @param int                              $page_id  Optional document ID for effective level and per-item actions.
 * @param int                              $actor_id Optional acting user ID for per-item actions.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_format_invites( array $invites, int $page_id = 0, int $actor_id = 0 ): array {
	$now      = time();
	$out      = array();
	$page_id  = absint( $page_id );
	$actor_id = absint( $actor_id );
	foreach ( $invites as $invite ) {
		if ( ! is_array( $invite ) || ! empty( $invite['revoked_at'] ) ) {
			continue;
		}
		$status     = (string) ( $invite['status'] ?? 'pending' );
		$expires_at = absint( $invite['expires_at'] ?? 0 );
		if ( 'pending' === $status && $expires_at > 0 && $expires_at <= $now ) {
			$status = 'expired';
		}
		if ( 'revoked' === $status ) {
			continue;
		}
		$record_page = $page_id > 0 ? $page_id : absint( $invite['page_id'] ?? 0 );
		$level       = wp_mem_sharing_normalize_level( $invite['level'] ?? 'view' );
		$effective   = $record_page > 0 ? wp_mem_sharing_effective_grant_level( $record_page, $level ) : $level;
		$actions     = ( $record_page > 0 && $actor_id > 0 && function_exists( 'wp_mem_resharing_item_actions' ) )
			? wp_mem_resharing_item_actions( $record_page, $actor_id, 'invite', $invite )
			: array(
				'canRevoke' => true,
				'managedBy' => 'manager',
				'reason'    => '',
			);
		$inviter     = get_userdata( absint( $invite['invited_by'] ?? 0 ) );
		$out[]       = array(
			'id'             => (string) ( $invite['id'] ?? '' ),
			'email'          => sanitize_email( (string) ( $invite['email'] ?? '' ) ),
			'level'          => $level,
			'effectiveLevel' => '' !== $effective ? $effective : $level,
			'status'         => $status,
			'invitedBy'      => $inviter ? $inviter->display_name : '',
			'createdAt'      => gmdate( 'c', absint( $invite['created_at'] ?? $now ) ),
			'expiresAt'      => $expires_at > 0 ? gmdate( 'c', $expires_at ) : null,
			'actions'        => $actions,
		);
	}
	return $out;
}

/**
 * Format active page-scoped grants for REST responses.
 *
 * @param array<int, array<string, mixed>> $grants   Raw stored grants.
 * @param int                              $page_id  Optional document ID for effective level and per-item actions.
 * @param int                              $actor_id Optional acting user ID for per-item actions.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_format_grants( array $grants, int $page_id = 0, int $actor_id = 0 ): array {
	$now      = time();
	$out      = array();
	$page_id  = absint( $page_id );
	$actor_id = absint( $actor_id );
	foreach ( $grants as $grant ) {
		if ( ! is_array( $grant ) || ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		$expires_at = absint( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		$record_page = $page_id > 0 ? $page_id : absint( $grant['page_id'] ?? 0 );
		$level       = wp_mem_sharing_normalize_level( $grant['level'] ?? 'view' );
		$effective   = $record_page > 0 ? wp_mem_sharing_effective_grant_level( $record_page, $level ) : $level;
		$actions     = ( $record_page > 0 && $actor_id > 0 && function_exists( 'wp_mem_resharing_item_actions' ) )
			? wp_mem_resharing_item_actions( $record_page, $actor_id, 'grant', $grant )
			: array(
				'canRevoke'     => true,
				'canUpdate'     => true,
				'allowedLevels' => array( 'view', 'comment', 'edit' ),
				'managedBy'     => 'manager',
				'reason'        => '',
			);
		$uid         = absint( $grant['user_id'] ?? 0 );
		$user        = $uid > 0 ? get_userdata( $uid ) : false;
		$out[]       = array(
			'id'             => (string) ( $grant['id'] ?? '' ),
			'userId'         => $uid,
			'name'           => $user ? $user->display_name : sanitize_email( (string) ( $grant['email'] ?? '' ) ),
			'email'          => $user ? $user->user_email : sanitize_email( (string) ( $grant['email'] ?? '' ) ),
			'level'          => $level,
			'effectiveLevel' => '' !== $effective ? $effective : $level,
			'source'         => sanitize_key( (string) ( $grant['source'] ?? 'direct' ) ),
			'grantedAt'      => gmdate( 'c', absint( $grant['granted_at'] ?? $now ) ),
			'actions'        => $actions,
		);
	}
	return $out;
}

function wp_mem_sharing_comment_is_private( mixed $comment ): bool {
	return in_array( (string) $comment->comment_type, array( 'note', 'reaction', 'wp_mem_note', 'wp_mem_editorial_note', 'editorial_note' ), true )
		|| (bool) get_comment_meta( $comment->comment_ID, '_wp_mem_private', true );
}

/**
 * Format threaded WP comments for a page.
 *
 * @param int $user_id Viewing user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_get_threaded_comments( int $page_id, int $user_id ): array {
	$raw_comments = get_comments(
		array(
			'post_id' => absint( $page_id ),
			'status'  => 'approve',
			'type'    => 'comment',
			'orderby' => 'comment_date_gmt',
			'order'   => 'ASC',
		)
	);

	$by_id    = array();
	$can_edit = wp_mem_sharing_can( $page_id, 'edit', $user_id );

	foreach ( $raw_comments as $comment ) {
		if ( ! ( $comment instanceof WP_Comment ) ) {
			continue;
		}
		if ( ! $can_edit && wp_mem_sharing_comment_is_private( $comment ) ) {
			continue;
		}
		$stored_mentions = get_comment_meta( (int) $comment->comment_ID, '_wp_mem_mentions', true );
		$mentions_list   = is_array( $stored_mentions ) ? $stored_mentions : array();
		$node            = array(
			'id'         => (int) $comment->comment_ID,
			'parentId'   => (int) $comment->comment_parent,
			'authorId'   => (int) $comment->user_id,
			'authorName' => '' !== $comment->comment_author ? $comment->comment_author : __( 'Anonymous', 'wp-mem' ),
			'content'    => wp_mem_sharing_format_content_for_viewer( (string) $comment->comment_content, $mentions_list, $user_id ),
			'mentions'   => wp_mem_sharing_resolve_mentions_for_viewer( $mentions_list, $user_id ),
			'createdAt'  => gmdate( 'c', strtotime( $comment->comment_date_gmt . ' UTC' ) ?: time() ),
			'replies'    => array(),
		);
		$by_id[ $node['id'] ] = $node;
	}

	$children = array();
	$roots    = array();

	foreach ( $by_id as $cid => $node ) {
		$parent_id = $node['parentId'];
		if ( $parent_id > 0 && isset( $by_id[ $parent_id ] ) ) {
			$children[ $parent_id ][] = $cid;
		} else {
			$roots[] = $cid;
		}
	}

	$build = static function ( mixed $cid ) use ( &$build, &$by_id, &$children ): mixed {
		$node = $by_id[ $cid ];
		if ( ! empty( $children[ $cid ] ) ) {
			foreach ( $children[ $cid ] as $child_id ) {
				$node['replies'][] = $build( $child_id );
			}
		}
		return $node;
	};

	$tree = array();
	foreach ( $roots as $root_id ) {
		$tree[] = $build( $root_id );
	}
	return $tree;
}

/**
 * Format private editorial notes for an authorized editor.
 *
 * @param int     $user_id Viewing editor ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_sharing_format_notes_for_editor( WP_Post $post, int $user_id ): array {
	if ( ! wp_mem_sharing_can( $post->ID, 'edit', $user_id ) ) {
		return array();
	}
	$raw_notes = wp_mem_sharing_get_editorial_notes( $post->ID );
	if ( empty( $raw_notes ) ) {
		return array();
	}
	$plain_text   = wp_mem_sharing_extract_plain_text( $post, $user_id );
	$core_markers = function_exists( 'wp_mem_core_notes_extract_markers' )
		? wp_mem_core_notes_extract_markers( (string) $post->post_content )
		: array();
	$formatted    = array();

	foreach ( $raw_notes as $note ) {
		if ( ! is_array( $note ) ) {
			continue;
		}
		$replies = array();
		foreach ( (array) ( $note['replies'] ?? array() ) as $reply ) {
			if ( ! is_array( $reply ) ) {
				continue;
			}
			$reply_mentions = is_array( $reply['mentions'] ?? null ) ? $reply['mentions'] : array();
			$replies[]      = array(
				'id'         => (string) ( $reply['id'] ?? '' ),
				'authorId'   => absint( $reply['author_id'] ?? 0 ),
				'authorName' => sanitize_text_field( (string) ( $reply['author_name'] ?? '' ) ),
				'content'    => wp_mem_sharing_format_content_for_viewer( sanitize_textarea_field( (string) ( $reply['content'] ?? '' ) ), $reply_mentions, $user_id ),
				'mentions'   => wp_mem_sharing_resolve_mentions_for_viewer( $reply_mentions, $user_id ),
				'createdAt'  => gmdate( 'c', absint( $reply['created_at'] ?? time() ) ),
			);
		}

		$resolved_by   = absint( $note['resolved_by'] ?? 0 );
		$resolver      = $resolved_by > 0 ? get_userdata( $resolved_by ) : false;
		$note_mentions = is_array( $note['mentions'] ?? null ) ? $note['mentions'] : array();
		$anchor        = ! empty( $note['core_comment_id'] ) && function_exists( 'wp_mem_core_notes_resolve_anchor' )
			? wp_mem_core_notes_resolve_anchor( (int) $note['core_comment_id'], $post, $core_markers, $plain_text )
			: wp_mem_sharing_resolve_anchor( is_array( $note['anchor'] ?? null ) ? $note['anchor'] : null, $plain_text );

		$formatted[] = array(
			'id'         => (string) ( $note['id'] ?? '' ),
			'authorId'   => absint( $note['author_id'] ?? 0 ),
			'authorName' => sanitize_text_field( (string) ( $note['author_name'] ?? '' ) ),
			'content'    => wp_mem_sharing_format_content_for_viewer( sanitize_textarea_field( (string) ( $note['content'] ?? '' ) ), $note_mentions, $user_id ),
			'status'     => ( 'resolved' === ( $note['status'] ?? 'open' ) ) ? 'resolved' : 'open',
			'resolvedBy' => $resolver ? $resolver->display_name : '',
			'resolvedAt' => ! empty( $note['resolved_at'] ) ? gmdate( 'c', absint( $note['resolved_at'] ) ) : null,
			'anchor'     => $anchor,
			'mentions'   => wp_mem_sharing_resolve_mentions_for_viewer( $note_mentions, $user_id ),
			'replies'    => $replies,
			'createdAt'  => gmdate( 'c', absint( $note['created_at'] ?? time() ) ),
			'updatedAt'  => gmdate( 'c', absint( $note['updated_at'] ?? time() ) ),
		);
	}

	return $formatted;
}

function wp_mem_sharing_perm_logged_in(): bool|WP_Error {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error( 'wp_mem_unauthorized', __( 'Authentication required.', 'wp-mem' ), array( 'status' => 401 ) );
	}
	return true;
}

/**
 * Build a standard fail-closed 403 error without leaking page existence.
 *
 * @param string $message Optional safe message.
 */
function wp_mem_sharing_forbidden( string $message = '' ): WP_Error {
	return new WP_Error(
		'wp_mem_forbidden',
		'' !== $message ? $message : __( 'You do not have permission to access this page.', 'wp-mem' ),
		array( 'status' => 403 )
	);
}


function wp_mem_sharing_register_routes(): void {
	$ns      = 'wp-mem/v1';
	$id_arg  = array(
		'type'              => 'integer',
		'required'          => true,
		'validate_callback' => 'rest_validate_request_arg',
		'sanitize_callback' => 'absint',
	);
	$token_arg = static function (): array {
		return array(
			'type'              => 'string',
			'required'          => true,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		);
	};
	$page_args = array( 'id' => $id_arg );

	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_sharing_rest_get_page',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => $page_args,
		)
	);

	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/links',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_create_link',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'level'            => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'label'            => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'expires_in_days'  => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'enable_comments'  => array(
						'type' => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'enableComments'   => array(
						'type' => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				)
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/links/(?P<link_id>[a-zA-Z0-9_-]+)',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => 'wp_mem_sharing_rest_revoke_link',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array( 'link_id' => $token_arg() )
			),
		)
	);

	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/invites',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_create_invite',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'email'           => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_email',
					),
					'level'           => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'expires_in_days' => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'enable_comments' => array(
						'type' => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'enableComments'  => array(
						'type' => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				)
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/invites/(?P<invite_id>[a-zA-Z0-9_-]+)',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => 'wp_mem_sharing_rest_revoke_invite',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array( 'invite_id' => $token_arg() )
			),
		)
	);

	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/grants',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_create_grant',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'level'           => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'user_id'         => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'email'           => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_email',
					),
					'enable_comments' => array(
						'type' => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'enableComments'  => array(
						'type' => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				)
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/grants/(?P<grant_id>[a-zA-Z0-9_-]+)',
		array(
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_sharing_rest_update_grant',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array_merge(
					$page_args,
					array(
						'grant_id' => $token_arg(),
						'level'    => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_key',
						),
					)
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_sharing_rest_revoke_grant',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array_merge(
					$page_args,
					array( 'grant_id' => $token_arg() )
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/sharing/redeem',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_redeem',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array(
				'type'    => array(
				'validate_callback' => 'rest_validate_request_arg',
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_key',
				),
				'token'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'page_id' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	// Shared-with-me page listing (strictly permission-filtered).
	register_rest_route(
		$ns,
		'/sharing/shared-with-me',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_sharing_rest_shared_with_me',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array(),
		)
	);

	// Discussions (public page comments + private editorial notes).
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/discussions',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_sharing_rest_get_discussions',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => $page_args,
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/comments',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_create_comment',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'content'   => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'parent_id' => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'mentions'  => array(
						'default' => array(),
					),
				)
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/discussion-settings',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_discussion_settings',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'commentsOpen' => array(
						'type'    => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
						'default' => false,
					),
				)
			),
		)
	);

	// Private editorial notes (editors only).
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/notes',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_create_note',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'content'  => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'mentions' => array(
						'default' => array(),
					),
					'anchor'   => array(
						'default' => null,
					),
				)
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/notes/(?P<note_id>[a-zA-Z0-9_-]+)/replies',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_reply_note',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'note_id'  => $token_arg(),
					'content'  => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'mentions' => array(
						'default' => array(),
					),
				)
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/notes/(?P<note_id>[a-zA-Z0-9_-]+)/status',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_note_status',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'note_id' => $token_arg(),
					'status'  => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
				)
			),
		)
	);

	register_rest_route(
		$ns,
		'/sharing/mentions',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_sharing_rest_mentions',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array(
				'page_id' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'scope'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_key',
				),
				'q'       => array(
					'type'    => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => '',
				),
			),
		)
	);

	// Live presence & cursors (editors only).
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/presence',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_sharing_rest_get_presence',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => $page_args,
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_sharing_rest_heartbeat_presence',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array_merge(
					$page_args,
					array(
						'session_id'  => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'mode'        => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => 'viewing',
							'sanitize_callback' => 'sanitize_key',
						),
						'selection'   => array(
							'default' => null,
						),
						'block_id'    => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'block_label' => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					)
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_sharing_rest_leave_presence',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array_merge(
					$page_args,
					array(
						'session_id' => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					)
				),
			),
		)
	);
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/presence/leave',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_sharing_rest_leave_presence',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			'args'                => array_merge(
				$page_args,
				array(
					'session_id' => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			),
		)
	);

	// Authorized collaborative revision sync & conflict detection.
	register_rest_route(
		$ns,
		'/sharing/pages/(?P<id>\d+)/sync',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_sharing_rest_get_sync',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => $page_args,
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_sharing_rest_post_sync',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array_merge(
					$page_args,
					array(
						'base_revision' => array(
							'type'              => 'integer',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'force'         => array(
							'type'    => 'boolean',
							'validate_callback' => 'rest_validate_request_arg',
							'default' => false,
						),
						'title'         => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'content'       => array(
							'type' => 'string',
							'validate_callback' => 'rest_validate_request_arg',
						),
					)
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'wp_mem_sharing_register_routes' );


function wp_mem_sharing_rest_get_page( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'read', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$post   = function_exists( 'wp_mem_permissions_get_object' )
		? wp_mem_permissions_get_object( $page_id )
		: wp_mem_sharing_get_valid_page( $page_id );
	$is_db  = ( $post instanceof WP_Post ) && 'wp_mem_db' === $post->post_type;
	$matrix = wp_mem_sharing_access_matrix( $page_id, $user_id );
	$access = $matrix['access'];

	$comment_count = $is_db ? 0 : (int) wp_count_comments( $page_id )->approved;
	$notes         = ( ! $is_db && $access['edit'] ) ? wp_mem_sharing_get_editorial_notes( $page_id ) : array();
	$open_notes    = 0;
	$resolved_notes = 0;
	foreach ( $notes as $note ) {
		if ( is_array( $note ) && 'resolved' === ( $note['status'] ?? 'open' ) ) {
			++$resolved_notes;
		} else {
			++$open_notes;
		}
	}

	$presence = ( ! $is_db && $access['edit'] ) ? wp_mem_sharing_get_active_presence( $page_id ) : array();
	$lock     = ( ! $is_db && $access['edit'] ) ? wp_mem_sharing_get_post_lock( $page_id ) : array(
		'locked'   => false,
		'userId'   => 0,
		'userName' => '',
	);

	$last_editor_id = absint( get_post_meta( $page_id, '_edit_last', true ) ?: $post->post_author );
	$last_editor    = $last_editor_id > 0 ? get_userdata( $last_editor_id ) : false;

	$visible_links   = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $post, $user_id, wp_mem_sharing_get_links( $page_id ), 'created_by' )
		: ( $access['share'] ? wp_mem_sharing_get_links( $page_id ) : array() );
	$visible_invites = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $post, $user_id, wp_mem_sharing_get_invites( $page_id ), 'invited_by' )
		: ( $access['share'] ? wp_mem_sharing_get_invites( $page_id ) : array() );
	$visible_grants  = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $post, $user_id, wp_mem_sharing_get_grants( $page_id ), 'granted_by' )
		: ( $access['share'] ? wp_mem_sharing_get_grants( $page_id ) : array() );

	return rest_ensure_response(
		array(
			'page'         => array(
				'id'                => (int) $post->ID,
				'postType'          => $post->post_type,
				'title'             => '' !== trim( $post->post_title ) ? $post->post_title : __( 'Untitled page', 'wp-mem' ),
				'status'            => (string) $post->post_status,
				'liveEditing'       => ! $is_db && $access['edit'] && function_exists( 'wp_mem_live_session' ),
				'commentsOpen'      => ! $is_db && (bool) comments_open( $post->ID ),
				'revision'          => wp_mem_sharing_get_revision( $post->ID ),
				'updatedAt'         => gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) ?: time() ),
				'updatedBy'         => $last_editor ? $last_editor->display_name : '',
				'passwordProtected' => ! empty( $post->post_password ),
			),
			'level'        => $matrix['level'],
			'access'       => $access,
			'controls'     => $matrix['controls'],
			'resharing'    => function_exists( 'wp_mem_resharing_get_summary' ) ? wp_mem_resharing_get_summary( $post, $user_id ) : array(),
			'counts'       => array(
				'comments'            => $comment_count,
				'openNotes'           => $open_notes,
				'resolvedNotes'       => $resolved_notes,
				'activeCollaborators' => count( $presence ),
			),
			'presence'     => $presence,
			'serverTime'   => (int) apply_filters( 'wp_mem_presence_now', time(), $page_id ),
			'lock'         => $lock,
			'nativeCollab' => wp_mem_sharing_native_collab_info(),
			'links'        => $access['share'] ? wp_mem_sharing_format_links( $visible_links, $page_id, $user_id ) : array(),
			'invites'      => $access['share'] ? wp_mem_sharing_format_invites( $visible_invites, $page_id, $user_id ) : array(),
			'grants'       => $access['share'] ? wp_mem_sharing_format_grants( $visible_grants, $page_id, $user_id ) : array(),
		)
	);
}


function wp_mem_sharing_rest_create_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'You do not have permission to create sharing links for this page.', 'wp-mem' ) );
	}

	$level = wp_mem_sharing_normalize_level( $request->get_param( 'level' ) );
	if ( '' === $level ) {
		return new WP_Error( 'wp_mem_invalid_level', __( 'Choose view, comment, or edit access.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'create_link', array( 'level' => $level ) );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	$enable_comments = wp_mem_sharing_parse_enable_comments( $request );
	$comment_check   = wp_mem_sharing_enforce_comment_setting( $page_id, $level, $user_id, $enable_comments );
	if ( is_wp_error( $comment_check ) ) {
		return $comment_check;
	}

	$label           = sanitize_text_field( (string) $request->get_param( 'label' ) );
	$expires_in_days = absint( $request->get_param( 'expires_in_days' ) );
	$now             = time();
	$expires_at      = $expires_in_days > 0 ? ( $now + ( min( 365, $expires_in_days ) * DAY_IN_SECONDS ) ) : 0;

	$raw_token = wp_mem_sharing_generate_token( 24 );
	$record    = array(
		'id'           => wp_mem_sharing_generate_id( 'lnk' ),
		'page_id'      => $page_id,
		'token_hash'   => wp_mem_sharing_hash_token( $raw_token ),
		'token_prefix' => substr( $raw_token, 0, 6 ),
		'level'        => $level,
		'label'        => $label,
		'created_by'   => $user_id,
		'created_at'   => $now,
		'expires_at'   => $expires_at,
		'revoked_at'   => 0,
		'revoked_by'   => 0,
	);

	$link_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'links',
		static function ( array $current_links ) use ( $record ): mixed {
			$current_links[] = $record;
			return array(
				'changed' => true,
				'values'  => $current_links,
			);
		}
	);
	if ( is_wp_error( $link_mutation ) ) {
		return $link_mutation;
	}
	$links = $link_mutation['values'];

	$formatted     = wp_mem_sharing_format_links( array( $record ), $page_id, $user_id );
	$visible_links = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $links, 'created_by' )
		: $links;

	return rest_ensure_response(
		array(
			'link'         => $formatted[0],
			'url'          => wp_mem_sharing_build_token_url( $page_id, 'wp_mem_share', $raw_token ),
			'links'        => wp_mem_sharing_format_links( $visible_links, $page_id, $user_id ),
			'commentsOpen' => wp_mem_sharing_comments_open( $page_id ),
		)
	);
}


function wp_mem_sharing_rest_revoke_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$link_id = sanitize_text_field( (string) $request['link_id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$links       = wp_mem_sharing_get_links( $page_id );
	$found_index = -1;
	$now         = time();

	foreach ( $links as $idx => $link ) {
		if ( is_array( $link ) && (string) ( $link['id'] ?? '' ) === $link_id ) {
			$found_index = $idx;
			break;
		}
	}

	if ( $found_index < 0 ) {
		return new WP_Error( 'wp_mem_not_found', __( 'Share link not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'revoke_link', array( 'record' => $links[ $found_index ] ) );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	// Revoke link-sourced grants with CAS before marking the link revoked so
	// a failed grant write cannot leave active grants behind a revoked link.
	$grant_mutation = wp_mem_sharing_revoke_grants_for_sources( $page_id, 'link_id', array( $link_id ), $now );
	if ( is_wp_error( $grant_mutation ) ) {
		return $grant_mutation;
	}

	$grants        = $grant_mutation['values'];
	$affected_uids = $grant_mutation['affected_uids'] ?? array();

	$cleanup_affected = static function ( array $uids ) use ( $page_id ): void {
		foreach ( array_unique( array_map( 'absint', $uids ) ) as $uid ) {
			if ( $uid <= 0 ) {
				continue;
			}
			if ( ! wp_mem_sharing_can( $page_id, 'edit', $uid ) ) {
				wp_mem_sharing_remove_presence( $page_id, $uid );
			}
			wp_mem_sharing_reconcile_user_shared_index( $uid, $page_id );
		}
	};

	$link_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'links',
		static function ( array $current_links ) use ( $page_id, $user_id, $link_id, $now ): mixed {
			$idx = -1;
			foreach ( $current_links as $i => $link ) {
				if ( is_array( $link ) && (string) ( $link['id'] ?? '' ) === $link_id ) {
					$idx = $i;
					break;
				}
			}
			if ( $idx < 0 ) {
				return new WP_Error( 'wp_mem_not_found', __( 'Share link not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}
			if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
				$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'revoke_link', array( 'record' => $current_links[ $idx ] ) );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
			}
			if ( ! empty( $current_links[ $idx ]['revoked_at'] ) ) {
				return array(
					'changed' => false,
					'values'  => $current_links,
				);
			}
			$current_links[ $idx ]['revoked_at'] = $now;
			$current_links[ $idx ]['revoked_by'] = $user_id;
			return array(
				'changed' => true,
				'values'  => $current_links,
			);
		}
	);
	if ( is_wp_error( $link_mutation ) ) {
		if ( ! empty( $grant_mutation['saved'] ) ) {
			$cleanup_affected( $affected_uids );
		}
		return $link_mutation;
	}
	$links = $link_mutation['values'];

	// Post-link sweep: revoke any grant appended by a redemption that raced
	// between the initial grant scan and the link revocation write.
	$post_grant_sweep = wp_mem_sharing_revoke_grants_for_sources( $page_id, 'link_id', array( $link_id ), $now );
	if ( is_wp_error( $post_grant_sweep ) ) {
		if ( ! empty( $grant_mutation['saved'] ) ) {
			$cleanup_affected( $affected_uids );
		}
		return $post_grant_sweep;
	}
	$grants        = $post_grant_sweep['values'];
	$affected_uids = array_values( array_unique( array_merge( $affected_uids, $post_grant_sweep['affected_uids'] ?? array() ) ) );

	if ( ! empty( $grant_mutation['saved'] ) || ! empty( $post_grant_sweep['saved'] ) ) {
		$cleanup_affected( $affected_uids );
	}

	$visible_links  = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $links, 'created_by' )
		: $links;
	$visible_grants = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $grants, 'granted_by' )
		: $grants;

	return rest_ensure_response(
		array(
			'revoked' => true,
			'links'   => wp_mem_sharing_format_links( $visible_links, $page_id, $user_id ),
			'grants'  => wp_mem_sharing_format_grants( $visible_grants, $page_id, $user_id ),
		)
	);
}


function wp_mem_sharing_rest_create_invite( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'You do not have permission to invite collaborators to this page.', 'wp-mem' ) );
	}

	$post  = function_exists( 'wp_mem_permissions_get_object' )
		? wp_mem_permissions_get_object( $page_id )
		: wp_mem_sharing_get_valid_page( $page_id );
	$email = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'wp_mem_invalid_email', __( 'Enter a valid email address.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$level = wp_mem_sharing_normalize_level( $request->get_param( 'level' ) );
	if ( '' === $level ) {
		return new WP_Error( 'wp_mem_invalid_level', __( 'Choose view, comment, or edit access.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( ( $post instanceof WP_Post ) && 'wp_mem_db' === $post->post_type && 'comment' === $level ) {
		return new WP_Error( 'wp_mem_invalid_level', __( 'Databases support view or edit access.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation(
			$page_id,
			$user_id,
			'create_invite',
			array(
				'level' => $level,
				'email' => $email,
			)
		);
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	$enable_comments = wp_mem_sharing_parse_enable_comments( $request );
	$comment_check   = wp_mem_sharing_enforce_comment_setting( $page_id, $level, $user_id, $enable_comments );
	if ( is_wp_error( $comment_check ) ) {
		return $comment_check;
	}

	$expires_in_days = absint( $request->get_param( 'expires_in_days' ) );
	if ( $expires_in_days <= 0 ) {
		$expires_in_days = 7;
	}
	$now        = time();
	$expires_at = $now + ( min( 90, $expires_in_days ) * DAY_IN_SECONDS );

	$raw_token  = wp_mem_sharing_generate_token( 24 );
	$token_hash = wp_mem_sharing_hash_token( $raw_token );
	$invite_id  = wp_mem_sharing_generate_id( 'inv' );

	$record = array(
		'id'          => $invite_id,
		'page_id'     => $page_id,
		'email'       => $email,
		'token_hash'  => $token_hash,
		'level'       => $level,
		'invited_by'  => $user_id,
		'created_at'  => $now,
		'expires_at'  => $expires_at,
		'status'      => 'pending',
		'accepted_by' => 0,
		'accepted_at' => 0,
		'revoked_at'  => 0,
	);

	$invite_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'invites',
		static function ( array $invites ) use ( $record ): mixed {
			$invites[] = $record;
			return array(
				'changed' => true,
				'values'  => $invites,
			);
		}
	);
	if ( is_wp_error( $invite_mutation ) ) {
		return $invite_mutation;
	}
	$invites = $invite_mutation['values'];

	// Store lightweight hash -> page_id lookup under the invite index lock so
	// concurrent invite writes on other pages cannot overwrite each other.
	if ( ! wp_mem_sharing_update_invite_index( array( $token_hash => $page_id ) ) ) {
		wp_mem_sharing_mutate_meta(
			$page_id,
			'invites',
			static function ( array $current_invites ) use ( $invite_id ): mixed {
				$filtered = array_values(
					array_filter(
						$current_invites,
						static function ( mixed $inv ) use ( $invite_id ): mixed {
							return ! is_array( $inv ) || (string) ( $inv['id'] ?? '' ) !== $invite_id;
						}
					)
				);
				return array(
					'changed' => count( $filtered ) !== count( $current_invites ),
					'values'  => $filtered,
				);
			}
		);
		return new WP_Error(
			'wp_mem_persist_failed',
			__( 'Invitation index could not be updated. Refresh and retry.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$invite_url = wp_mem_sharing_build_token_url( $page_id, 'wp_mem_invite', $raw_token );

	// If an existing WordPress account already matches this email, also add an inbox notice.
	$existing_user = get_user_by( 'email', $email );
	$actor         = get_userdata( $user_id );
	$actor_name    = $actor ? $actor->display_name : __( 'A collaborator', 'wp-mem' );
	$is_db      = ( $post instanceof WP_Post ) && 'wp_mem_db' === $post->post_type;
	$page_title = '' !== trim( $post->post_title ) ? $post->post_title : ( $is_db ? __( 'Untitled database', 'wp-mem' ) : __( 'Untitled page', 'wp-mem' ) );

	$subject = sprintf(
		$is_db
			? __( '[%1$s] %2$s invited you to collaborate on a database', 'wp-mem' )
			: __( '[%1$s] %2$s invited you to collaborate on a page', 'wp-mem' ),
		wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		$actor_name
	);
	wp_mem_sharing_dispatch_email(
		$existing_user ? $existing_user->ID : 0,
		$email,
		$page_id,
		'invite',
		$subject,
		sprintf( __( '%1$s invited you (%2$s access) to "%3$s".', 'wp-mem' ), $actor_name, $level, $page_title ),
		$invite_url,
		'invite'
	);

	$formatted       = wp_mem_sharing_format_invites( array( $record ), $page_id, $user_id );
	$visible_invites = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $invites, 'invited_by' )
		: $invites;

	return rest_ensure_response(
		array(
			'invite'       => $formatted[0],
			'url'          => $invite_url,
			'invites'      => wp_mem_sharing_format_invites( $visible_invites, $page_id, $user_id ),
			'commentsOpen' => wp_mem_sharing_comments_open( $page_id ),
		)
	);
}


function wp_mem_sharing_rest_revoke_invite( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id   = absint( $request['id'] );
	$invite_id = sanitize_text_field( (string) $request['invite_id'] );
	$user_id   = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$invites     = wp_mem_sharing_get_invites( $page_id );
	$found_index = -1;
	$token_hash  = '';
	$now         = time();

	foreach ( $invites as $idx => $invite ) {
		if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $invite_id ) {
			$found_index = $idx;
			break;
		}
	}

	if ( $found_index < 0 ) {
		return new WP_Error( 'wp_mem_not_found', __( 'Invitation not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'revoke_invite', array( 'record' => $invites[ $found_index ] ) );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	// Revoke any grant redeemed from this invitation BEFORE marking the invite
	// revoked so a failed grant write cannot commit an invite cancellation while
	// leaving the grant active.
	$grant_mutation = wp_mem_sharing_revoke_grants_for_sources( $page_id, 'invite_id', array( $invite_id ), $now );
	if ( is_wp_error( $grant_mutation ) ) {
		return $grant_mutation;
	}

	$grants        = $grant_mutation['values'];
	$affected_uids = $grant_mutation['affected_uids'] ?? array();

	$cleanup_affected = static function ( array $uids ) use ( $page_id ): void {
		foreach ( array_unique( array_map( 'absint', $uids ) ) as $uid ) {
			if ( $uid <= 0 ) {
				continue;
			}
			if ( ! wp_mem_sharing_can( $page_id, 'edit', $uid ) ) {
				wp_mem_sharing_remove_presence( $page_id, $uid );
			}
			wp_mem_sharing_reconcile_user_shared_index( $uid, $page_id );
		}
	};

	$invite_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'invites',
		static function ( array $current_invites ) use ( $page_id, $user_id, $invite_id, $now ): mixed {
			$idx = -1;
			foreach ( $current_invites as $i => $invite ) {
				if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $invite_id ) {
					$idx = $i;
					break;
				}
			}
			if ( $idx < 0 ) {
				return new WP_Error( 'wp_mem_not_found', __( 'Invitation not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}
			if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
				$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'revoke_invite', array( 'record' => $current_invites[ $idx ] ) );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
			}
			$hash = (string) ( $current_invites[ $idx ]['token_hash'] ?? '' );
			if ( ! empty( $current_invites[ $idx ]['revoked_at'] ) && 'revoked' === (string) ( $current_invites[ $idx ]['status'] ?? '' ) ) {
				return array(
					'changed'    => false,
					'values'     => $current_invites,
					'token_hash' => $hash,
				);
			}
			$current_invites[ $idx ]['status']     = 'revoked';
			$current_invites[ $idx ]['revoked_at'] = $now;
			return array(
				'changed'    => true,
				'values'     => $current_invites,
				'token_hash' => $hash,
			);
		}
	);
	if ( is_wp_error( $invite_mutation ) ) {
		if ( ! empty( $grant_mutation['saved'] ) ) {
			$cleanup_affected( $affected_uids );
		}
		return $invite_mutation;
	}

	$invites    = $invite_mutation['values'];
	$token_hash = (string) ( $invite_mutation['token_hash'] ?? '' );

	// Post-invite sweep: revoke any grant appended by a redemption that raced
	// between the initial grant scan and the invitation revocation write.
	$post_grant_sweep = wp_mem_sharing_revoke_grants_for_sources( $page_id, 'invite_id', array( $invite_id ), $now );
	if ( is_wp_error( $post_grant_sweep ) ) {
		if ( ! empty( $grant_mutation['saved'] ) ) {
			$cleanup_affected( $affected_uids );
		}
		return $post_grant_sweep;
	}
	$grants        = $post_grant_sweep['values'];
	$affected_uids = array_values( array_unique( array_merge( $affected_uids, $post_grant_sweep['affected_uids'] ?? array() ) ) );

	if ( '' !== $token_hash ) {
		if ( ! wp_mem_sharing_update_invite_index( array(), array( $token_hash ) ) ) {
			if ( ! empty( $grant_mutation['saved'] ) || ! empty( $post_grant_sweep['saved'] ) ) {
				$cleanup_affected( $affected_uids );
			}
			return new WP_Error(
				'wp_mem_persist_failed',
				__( 'Invitation index could not be updated. Refresh and retry.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
	}

	if ( ! empty( $grant_mutation['saved'] ) || ! empty( $post_grant_sweep['saved'] ) ) {
		$cleanup_affected( $affected_uids );
	}

	$visible_invites = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $invites, 'invited_by' )
		: $invites;
	$visible_grants  = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $grants, 'granted_by' )
		: $grants;

	return rest_ensure_response(
		array(
			'revoked' => true,
			'invites' => wp_mem_sharing_format_invites( $visible_invites, $page_id, $user_id ),
			'grants'  => wp_mem_sharing_format_grants( $visible_grants, $page_id, $user_id ),
		)
	);
}


function wp_mem_sharing_rest_create_grant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$level = wp_mem_sharing_normalize_level( $request->get_param( 'level' ) );
	if ( '' === $level ) {
		return new WP_Error( 'wp_mem_invalid_level', __( 'Choose view, comment, or edit access.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'create_grant', array( 'level' => $level ) );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	$target_user = false;
	$target_id   = absint( $request->get_param( 'user_id' ) );
	$email       = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
	if ( $target_id > 0 ) {
		$target_user = get_userdata( $target_id );
	} elseif ( '' !== $email ) {
		$target_user = get_user_by( 'email', $email );
	}

	if ( ! ( $target_user instanceof WP_User ) ) {
		return new WP_Error( 'wp_mem_user_not_found', __( 'No matching site account found. Send an email invitation instead.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	$grants         = wp_mem_sharing_get_grants( $page_id );
	$now            = time();
	$existing_index = -1;

	foreach ( $grants as $idx => $grant ) {
		if ( ! is_array( $grant ) || absint( $grant['user_id'] ?? 0 ) !== (int) $target_user->ID || ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		if (
			'direct' !== (string) ( $grant['source'] ?? 'direct' )
			|| '' !== (string) ( $grant['link_id'] ?? '' )
			|| '' !== (string) ( $grant['invite_id'] ?? '' )
		) {
			continue;
		}
		$expires_at = absint( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		$existing_index = $idx;
		break;
	}

	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$context = array(
			'level'          => $level,
			'target_user_id' => (int) $target_user->ID,
		);
		if ( $existing_index >= 0 ) {
			$context['record'] = $grants[ $existing_index ];
		}
		$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'create_grant', $context );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	$enable_comments = wp_mem_sharing_parse_enable_comments( $request );
	$comment_check   = wp_mem_sharing_enforce_comment_setting( $page_id, $level, $user_id, $enable_comments );
	if ( is_wp_error( $comment_check ) ) {
		return $comment_check;
	}

	$grant_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'grants',
		static function ( array $current_grants ) use ( $page_id, $user_id, $target_user, $level, $now ): mixed {
			$idx = -1;
			foreach ( $current_grants as $i => $grant ) {
				if ( ! is_array( $grant ) || absint( $grant['user_id'] ?? 0 ) !== (int) $target_user->ID || ! empty( $grant['revoked_at'] ) ) {
					continue;
				}
				if (
					'direct' !== (string) ( $grant['source'] ?? 'direct' )
					|| '' !== (string) ( $grant['link_id'] ?? '' )
					|| '' !== (string) ( $grant['invite_id'] ?? '' )
				) {
					continue;
				}
				$expires_at = absint( $grant['expires_at'] ?? 0 );
				if ( $expires_at > 0 && $expires_at <= $now ) {
					continue;
				}
				$idx = $i;
				break;
			}

			if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
				$context = array(
					'level'          => $level,
					'target_user_id' => (int) $target_user->ID,
				);
				if ( $idx >= 0 ) {
					$context['record'] = $current_grants[ $idx ];
				}
				$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'create_grant', $context );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
			}

			if ( $idx >= 0 ) {
				$current_grants[ $idx ]['level']      = $level;
				$current_grants[ $idx ]['granted_by'] = $user_id;
				$current_grants[ $idx ]['granted_at'] = $now;
			} else {
				$current_grants[] = array(
					'id'         => wp_mem_sharing_generate_id( 'grt' ),
					'page_id'    => $page_id,
					'user_id'    => (int) $target_user->ID,
					'email'      => strtolower( $target_user->user_email ),
					'level'      => $level,
					'source'     => 'direct',
					'invite_id'  => '',
					'link_id'    => '',
					'granted_by' => $user_id,
					'granted_at' => $now,
					'expires_at' => 0,
					'revoked_at' => 0,
				);
			}

			return array(
				'changed' => true,
				'values'  => $current_grants,
			);
		}
	);
	if ( is_wp_error( $grant_mutation ) ) {
		return $grant_mutation;
	}
	$grants = $grant_mutation['values'];
	if ( ! wp_mem_sharing_reconcile_user_shared_index( $target_user->ID, $page_id ) ) {
		return new WP_Error(
			'wp_mem_persist_failed',
			__( 'Shared pages index could not be updated. Refresh and retry.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	if ( ! wp_mem_sharing_can( $page_id, 'edit', $target_user->ID ) ) {
		wp_mem_sharing_remove_presence( $page_id, $target_user->ID );
	}

	$visible_grants = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $grants, 'granted_by' )
		: $grants;

	return rest_ensure_response(
		array(
			'grants'       => wp_mem_sharing_format_grants( $visible_grants, $page_id, $user_id ),
			'commentsOpen' => wp_mem_sharing_comments_open( $page_id ),
		)
	);
}


function wp_mem_sharing_rest_update_grant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id  = absint( $request['id'] );
	$grant_id = sanitize_text_field( (string) $request['grant_id'] );
	$user_id  = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$level = wp_mem_sharing_normalize_level( $request->get_param( 'level' ) );
	if ( '' === $level ) {
		return new WP_Error( 'wp_mem_invalid_level', __( 'Choose view, comment, or edit access.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'update_grant', array( 'level' => $level ) );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	$grants      = wp_mem_sharing_get_grants( $page_id );
	$found_index = -1;

	$now        = time();

	foreach ( $grants as $idx => $grant ) {
		if ( ! is_array( $grant ) || (string) ( $grant['id'] ?? '' ) !== $grant_id || ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		$expires_at = absint( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		$found_index = $idx;
		break;
	}

	if ( $found_index < 0 ) {
		return new WP_Error( 'wp_mem_not_found', __( 'Access grant not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
		$auth = wp_mem_resharing_authorize_mutation(
			$page_id,
			$user_id,
			'update_grant',
			array(
				'level'  => $level,
				'record' => $grants[ $found_index ],
			)
		);
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
	}

	$enable_comments = wp_mem_sharing_parse_enable_comments( $request );
	$comment_check   = wp_mem_sharing_enforce_comment_setting( $page_id, $level, $user_id, $enable_comments );
	if ( is_wp_error( $comment_check ) ) {
		return $comment_check;
	}

	$grant_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'grants',
		static function ( array $current_grants ) use ( $page_id, $user_id, $grant_id, $level, $now ): mixed {
			$idx = -1;
			foreach ( $current_grants as $i => $grant ) {
				if ( ! is_array( $grant ) || (string) ( $grant['id'] ?? '' ) !== $grant_id || ! empty( $grant['revoked_at'] ) ) {
					continue;
				}
				$expires_at = absint( $grant['expires_at'] ?? 0 );
				if ( $expires_at > 0 && $expires_at <= $now ) {
					continue;
				}
				$idx = $i;
				break;
			}
			if ( $idx < 0 ) {
				return new WP_Error( 'wp_mem_not_found', __( 'Access grant not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}
			if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
				$auth = wp_mem_resharing_authorize_mutation(
					$page_id,
					$user_id,
					'update_grant',
					array(
						'level'  => $level,
						'record' => $current_grants[ $idx ],
					)
				);
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
			}
			$target_uid = absint( $current_grants[ $idx ]['user_id'] ?? 0 );
			if ( (string) ( $current_grants[ $idx ]['level'] ?? '' ) === $level ) {
				return array(
					'changed'    => false,
					'values'     => $current_grants,
					'target_uid' => $target_uid,
				);
			}
			$current_grants[ $idx ]['level'] = $level;
			return array(
				'changed'    => true,
				'values'     => $current_grants,
				'target_uid' => $target_uid,
			);
		}
	);
	if ( is_wp_error( $grant_mutation ) ) {
		return $grant_mutation;
	}
	$grants     = $grant_mutation['values'];
	$target_uid = (int) ( $grant_mutation['target_uid'] ?? 0 );
	if ( $target_uid > 0 && 'edit' !== $level ) {
		wp_mem_sharing_remove_presence( $page_id, $target_uid );
	}

	$visible_grants = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $grants, 'granted_by' )
		: $grants;

	return rest_ensure_response(
		array(
			'grants'       => wp_mem_sharing_format_grants( $visible_grants, $page_id, $user_id ),
			'commentsOpen' => wp_mem_sharing_comments_open( $page_id ),
		)
	);
}


function wp_mem_sharing_rest_revoke_grant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id  = absint( $request['id'] );
	$grant_id = sanitize_text_field( (string) $request['grant_id'] );
	$user_id  = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$grant_mutation = wp_mem_sharing_mutate_meta(
		$page_id,
		'grants',
		static function ( array $current_grants, int $attempt ) use ( $page_id, $user_id, $grant_id ): mixed {
			$idx         = -1;
			$already_end = false;
			$target_uid  = 0;

			foreach ( $current_grants as $i => $grant ) {
				if ( ! is_array( $grant ) || (string) ( $grant['id'] ?? '' ) !== $grant_id ) {
					continue;
				}
				if ( empty( $grant['revoked_at'] ) ) {
					$idx = $i;
					break;
				}
				$already_end = true;
				$target_uid  = absint( $grant['user_id'] ?? 0 );
			}

			if ( $idx < 0 ) {
				if ( $already_end && $attempt > 1 ) {
					return array(
						'changed'    => false,
						'values'     => $current_grants,
						'target_uid' => $target_uid,
					);
				}
				return new WP_Error( 'wp_mem_not_found', __( 'Access grant not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}

			if ( function_exists( 'wp_mem_resharing_authorize_mutation' ) ) {
				$auth = wp_mem_resharing_authorize_mutation( $page_id, $user_id, 'revoke_grant', array( 'record' => $current_grants[ $idx ] ) );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
			}

			$current_grants[ $idx ]['revoked_at'] = time();
			$target_uid                           = absint( $current_grants[ $idx ]['user_id'] ?? 0 );
			return array(
				'changed'    => true,
				'values'     => $current_grants,
				'target_uid' => $target_uid,
			);
		}
	);
	if ( is_wp_error( $grant_mutation ) ) {
		return $grant_mutation;
	}

	$grants     = $grant_mutation['values'];
	$target_uid = (int) ( $grant_mutation['target_uid'] ?? 0 );
	if ( $target_uid > 0 ) {
		if ( ! wp_mem_sharing_can( $page_id, 'edit', $target_uid ) ) {
			wp_mem_sharing_remove_presence( $page_id, $target_uid );
		}
		wp_mem_sharing_reconcile_user_shared_index( $target_uid, $page_id );
	}

	$visible_grants = function_exists( 'wp_mem_resharing_filter_items_for_actor' )
		? wp_mem_resharing_filter_items_for_actor( $page_id, $user_id, $grants, 'granted_by' )
		: $grants;

	return rest_ensure_response(
		array(
			'revoked' => true,
			'grants'  => wp_mem_sharing_format_grants( $visible_grants, $page_id, $user_id ),
		)
	);
}

/**
 * Redeem a single-use email-bound invitation for a specific WordPress user.
 *
 * Shared by authenticated REST/MCP redemption and self-service guest onboarding
 * so both paths enforce identical validation, recipient matching, replay rejection,
 * and per-page invite/grant persistence.
 *
 * @param string $raw_token Raw opaque invitation token.
 * @param int    $page_id   Optional target page ID (resolved via invite index when 0).
 * @param int    $user_id   WordPress user ID redeeming the invitation.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_sharing_redeem_invite_for_user( string $raw_token, int $page_id, int $user_id ): array|WP_Error {
	$raw_token = trim( sanitize_text_field( (string) $raw_token ) );
	$page_id   = absint( $page_id );
	$user_id   = absint( $user_id );
	$user      = $user_id > 0 ? get_userdata( $user_id ) : false;

	if ( '' === $raw_token || ! ( $user instanceof WP_User ) ) {
		return wp_mem_sharing_forbidden( __( 'Invalid or expired access link.', 'wp-mem' ) );
	}

	$found            = wp_mem_guest_find_invite_by_token( $raw_token, $page_id );
	$resolved_page_id = (int) $found['pageId'];
	$matched          = $found['invite'];
	$idx              = (int) $found['index'];
	$invites          = $found['invites'];
	$now              = time();

	$has_active_grant = false;
	if ( is_array( $matched ) && $resolved_page_id > 0 ) {
		$has_active_grant = wp_mem_guest_has_active_invite_grant(
			$resolved_page_id,
			(string) ( $matched['id'] ?? '' ),
			$user_id
		);
	}

	$comments_open = ( $found['post'] instanceof WP_Post ) ? wp_mem_sharing_comments_open( $found['post'] ) : false;
	$decision      = wp_mem_guest_evaluate_invite(
		array(
			'invite'           => $matched,
			'now'              => $now,
			'targetPageId'     => $page_id,
			'targetPageValid'  => ( $found['post'] instanceof WP_Post ),
			'targetPostType'   => ( $found['post'] instanceof WP_Post ) ? (string) $found['post']->post_type : '',
			'commentsOpen'     => $comments_open,
			'existingUserId'   => $user_id,
			'currentUserId'    => $user_id,
			'currentUserEmail' => (string) $user->user_email,
			'hasActiveGrant'   => $has_active_grant,
		)
	);

	if ( ! $decision['allowed'] ) {
		return new WP_Error( $decision['code'], $decision['message'], array( 'status' => $decision['status'] ) );
	}

	$stored_level    = wp_mem_sharing_normalize_level( $matched['level'] ?? 'view' );
	$effective_level = $decision['level'];
	$user_email      = wp_mem_guest_normalize_email( $user->user_email );

	if ( 'redeem_existing' === $decision['action'] ) {
		$invite_id                      = (string) $matched['id'];
		$prev_invites                   = $invites;
		$invites[ $idx ]['status']      = 'accepted';
		$invites[ $idx ]['accepted_by'] = $user_id;
		$invites[ $idx ]['accepted_at'] = $now;
		if ( ! wp_mem_sharing_save_invites( $resolved_page_id, $invites, $prev_invites ) ) {
			return new WP_Error(
				'wp_mem_persist_failed',
				__( 'This invitation changed before it could be accepted. Refresh and retry.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}

		$invite_still_accepted = static function () use ( $resolved_page_id, $invite_id, $user_id ): mixed {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $resolved_page_id, 'post_meta' );
			}
			foreach ( wp_mem_sharing_get_invites( $resolved_page_id ) as $inv ) {
				if ( ! is_array( $inv ) || (string) ( $inv['id'] ?? '' ) !== $invite_id ) {
					continue;
				}
				return 'accepted' === strtolower( trim( (string) ( $inv['status'] ?? '' ) ) )
					&& empty( $inv['revoked_at'] )
					&& absint( $inv['accepted_by'] ?? 0 ) === $user_id;
			}
			return false;
		};

		$new_grant = array(
			'id'         => wp_mem_sharing_generate_id( 'grt' ),
			'page_id'    => $resolved_page_id,
			'user_id'    => $user_id,
			'email'      => $user_email,
			'level'      => '' !== $stored_level ? $stored_level : $effective_level,
			'source'     => 'invite',
			'invite_id'  => $invite_id,
			'link_id'    => '',
			'granted_by' => absint( $matched['invited_by'] ?? 0 ),
			'granted_at' => $now,
			'expires_at' => 0,
			'revoked_at' => 0,
		);
		$grant_mutation = wp_mem_sharing_mutate_meta(
			$resolved_page_id,
			'grants',
			static function ( array $current_grants ) use ( $new_grant, $invite_still_accepted ): mixed {
				// Re-verify the invitation is still accepted (not concurrently revoked)
				// before appending a grant on every CAS attempt.
				if ( ! $invite_still_accepted() ) {
					return new WP_Error(
						'wp_mem_invite_revoked',
						__( 'This invitation has been revoked.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				$current_grants[] = $new_grant;
				return array(
					'changed' => true,
					'values'  => $current_grants,
				);
			}
		);
		if ( is_wp_error( $grant_mutation ) ) {
			// Best-effort CAS rollback so a failed grant write does not consume the invite.
			if ( 'wp_mem_invite_revoked' !== $grant_mutation->get_error_code() ) {
				wp_mem_sharing_save_invites( $resolved_page_id, $prev_invites, $invites );
			}
			return $grant_mutation;
		}

		// Post-grant barrier: if a concurrent revocation marked the invite revoked
		// while the grant write was in flight, immediately revoke this grant and fail closed.
		if ( ! $invite_still_accepted() ) {
			$cleanup = wp_mem_sharing_revoke_grants_for_sources( $resolved_page_id, 'invite_id', array( $invite_id ), time() );
			wp_mem_sharing_reconcile_user_shared_index( $user_id, $resolved_page_id );
			if ( is_wp_error( $cleanup ) ) {
				return $cleanup;
			}
			return new WP_Error(
				'wp_mem_invite_revoked',
				__( 'This invitation has been revoked.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	if ( ! wp_mem_sharing_reconcile_user_shared_index( $user_id, $resolved_page_id ) ) {
		return new WP_Error(
			'wp_mem_persist_failed',
			__( 'Shared pages index could not be updated. Refresh and retry.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$matrix = wp_mem_sharing_access_matrix( $resolved_page_id, $user_id );
	return array(
		'redeemed' => true,
		'pageId'   => $resolved_page_id,
		'postType' => ( $found['post'] instanceof WP_Post ) ? (string) $found['post']->post_type : 'page',
		'level'    => $effective_level,
		'access'   => $matrix['access'],
	);
}


function wp_mem_sharing_rest_redeem( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$type      = sanitize_key( (string) $request->get_param( 'type' ) );
	$raw_token = trim( sanitize_text_field( (string) $request->get_param( 'token' ) ) );
	$page_id   = absint( $request->get_param( 'page_id' ) );
	$user_id   = get_current_user_id();
	$user      = get_userdata( $user_id );

	if ( '' === $raw_token || ! ( $user instanceof WP_User ) ) {
		return wp_mem_sharing_forbidden( __( 'Invalid or expired access link.', 'wp-mem' ) );
	}

	if ( 'invite' === $type ) {
		return rest_ensure_response( wp_mem_sharing_redeem_invite_for_user( $raw_token, $page_id, $user_id ) );
	}

	$token_hash = wp_mem_sharing_hash_token( $raw_token );
	$now        = time();

	if ( 'link' === $type ) {
		$post = function_exists( 'wp_mem_permissions_get_object' )
			? wp_mem_permissions_get_object( $page_id )
			: wp_mem_sharing_get_valid_page( $page_id );
		if ( ! $post ) {
			return wp_mem_sharing_forbidden( __( 'This share link is invalid.', 'wp-mem' ) );
		}

		$links   = wp_mem_sharing_get_links( $page_id );
		$matched = null;
		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			if ( absint( $link['page_id'] ?? 0 ) !== $page_id ) {
				continue;
			}
			$stored_hash = (string) ( $link['token_hash'] ?? '' );
			if ( '' !== $stored_hash && hash_equals( $stored_hash, $token_hash ) ) {
				$matched = $link;
				break;
			}
		}

		if ( null === $matched ) {
			return wp_mem_sharing_forbidden( __( 'This share link is not valid for this page.', 'wp-mem' ) );
		}
		if ( ! empty( $matched['revoked_at'] ) ) {
			return wp_mem_sharing_forbidden( __( 'This share link has been revoked.', 'wp-mem' ) );
		}
		$expires_at = absint( $matched['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			return wp_mem_sharing_forbidden( __( 'This share link has expired.', 'wp-mem' ) );
		}

		$level = wp_mem_sharing_normalize_level( $matched['level'] ?? 'view' );
		if ( '' === $level ) {
			return wp_mem_sharing_forbidden();
		}

		// Record a link-linked scoped grant tied to this link_id so revoking the link revokes it too.
		$link_id           = (string) ( $matched['id'] ?? '' );
		$link_still_active = static function () use ( $page_id, $link_id, $token_hash, $now ): mixed {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $page_id, 'post_meta' );
			}
			foreach ( wp_mem_sharing_get_links( $page_id ) as $lnk ) {
				if ( ! is_array( $lnk ) || (string) ( $lnk['id'] ?? '' ) !== $link_id ) {
					continue;
				}
				if ( absint( $lnk['page_id'] ?? 0 ) !== $page_id ) {
					return false;
				}
				$stored = (string) ( $lnk['token_hash'] ?? '' );
				if ( '' === $stored || ! hash_equals( $stored, $token_hash ) ) {
					return false;
				}
				if ( ! empty( $lnk['revoked_at'] ) ) {
					return false;
				}
				$exp = absint( $lnk['expires_at'] ?? 0 );
				if ( $exp > 0 && $exp <= $now ) {
					return false;
				}
				return true;
			}
			return false;
		};

		$grant_mutation = wp_mem_sharing_mutate_meta(
			$page_id,
			'grants',
			static function ( array $current_grants ) use ( $page_id, $user_id, $user, $level, $link_id, $matched, $now, $expires_at, $link_still_active ): mixed {
				// Re-verify the share link is still active before appending a grant
				// on every CAS attempt so a concurrent link revoke cannot be bypassed.
				if ( ! $link_still_active() ) {
					return wp_mem_sharing_forbidden( __( 'This share link has been revoked.', 'wp-mem' ) );
				}
				foreach ( $current_grants as $grant ) {
					if (
						is_array( $grant )
						&& absint( $grant['user_id'] ?? 0 ) === $user_id
						&& (string) ( $grant['link_id'] ?? '' ) === $link_id
						&& empty( $grant['revoked_at'] )
					) {
						return array(
							'changed' => false,
							'values'  => $current_grants,
						);
					}
				}
				$current_grants[] = array(
					'id'         => wp_mem_sharing_generate_id( 'grt' ),
					'page_id'    => $page_id,
					'user_id'    => $user_id,
					'email'      => strtolower( sanitize_email( (string) $user->user_email ) ),
					'level'      => $level,
					'source'     => 'link',
					'invite_id'  => '',
					'link_id'    => $link_id,
					'granted_by' => absint( $matched['created_by'] ?? 0 ),
					'granted_at' => $now,
					'expires_at' => $expires_at,
					'revoked_at' => 0,
				);
				return array(
					'changed' => true,
					'values'  => $current_grants,
				);
			}
		);
		if ( is_wp_error( $grant_mutation ) ) {
			return $grant_mutation;
		}

		// Post-grant barrier: if a concurrent revocation marked the share link revoked
		// while the grant write was in flight, revoke link grants and fail closed.
		if ( ! $link_still_active() ) {
			$cleanup = wp_mem_sharing_revoke_grants_for_sources( $page_id, 'link_id', array( $link_id ), time() );
			if ( ! wp_mem_sharing_reconcile_user_shared_index( $user_id, $page_id ) ) {
			return new WP_Error(
				'wp_mem_persist_failed',
				__( 'Shared pages index could not be updated. Refresh and retry.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
			if ( is_wp_error( $cleanup ) ) {
				return $cleanup;
			}
			return wp_mem_sharing_forbidden( __( 'This share link has been revoked.', 'wp-mem' ) );
		}

		if ( ! wp_mem_sharing_reconcile_user_shared_index( $user_id, $page_id ) ) {
			return new WP_Error(
				'wp_mem_persist_failed',
				__( 'Shared pages index could not be updated. Refresh and retry.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}

		$effective_level = wp_mem_sharing_effective_grant_level( $page_id, $level );
		$matrix          = wp_mem_sharing_access_matrix( $page_id, $user_id );
		return rest_ensure_response(
			array(
				'redeemed' => true,
				'pageId'   => $page_id,
				'postType' => $post->post_type,
				'level'    => '' !== $effective_level ? $effective_level : $level,
				'access'   => $matrix['access'],
			)
		);
	}

	return new WP_Error( 'wp_mem_invalid_type', __( 'Unknown redemption type.', 'wp-mem' ), array( 'status' => 400 ) );
}


function wp_mem_sharing_rest_shared_with_me(): WP_REST_Response {
	$user_id = get_current_user_id();
	$ids     = wp_mem_sharing_get_shared_page_ids( $user_id );
	$pages   = array();

	foreach ( $ids as $pid ) {
		$post = wp_mem_sharing_get_valid_page( $pid );
		if ( ! $post ) {
			continue;
		}
		$level           = wp_mem_sharing_active_grant_level( $pid, $user_id );
		$effective_level = '' !== $level ? wp_mem_sharing_effective_grant_level( $post, $level ) : 'view';
		$pages[]         = array(
			'id'    => (int) $post->ID,
			'title' => '' !== trim( $post->post_title ) ? $post->post_title : __( 'Untitled page', 'wp-mem' ),
			'level' => '' !== $effective_level ? $effective_level : 'view',
		);
	}

	return rest_ensure_response( array( 'pages' => $pages ) );
}


function wp_mem_sharing_rest_get_discussions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'read', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$post = wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post ) {
		return wp_mem_sharing_forbidden();
	}
	$can_edit = wp_mem_sharing_can( $page_id, 'edit', $user_id );

	return rest_ensure_response(
		array(
			'pageId'       => $page_id,
			'postStatus'   => (string) $post->post_status,
			'commentsOpen' => (bool) comments_open( $page_id ),
			'canComment'   => wp_mem_sharing_can( $page_id, 'comment', $user_id ),
			'canEdit'      => $can_edit,
			'comments'     => wp_mem_sharing_get_threaded_comments( $page_id, $user_id ),
			// Private editorial notes are NEVER returned to non-editors.
			'notes'        => $can_edit ? wp_mem_sharing_format_notes_for_editor( $post, $user_id ) : array(),
		)
	);
}

/**
 * Determine WordPress moderation approval state for a workspace comment while
 * honoring core manual moderation, moderation keys, disallowed keys, and the
 * `pre_comment_approved` filter.
 *
 * @param WP_Post              $post        Target document.
 * @param int                  $user_id     Comment author user ID.
 * @param array<string, mixed> $commentdata Prepared comment fields.
 * @return int|string|WP_Error 1 (approved), 0 (held), 'spam', 'trash', or WP_Error.
 */
function wp_mem_sharing_resolve_comment_approval( WP_Post $post, int $user_id, array $commentdata ): int|string|WP_Error {
	$user_id = absint( $user_id );
	$user    = $user_id > 0 ? get_userdata( $user_id ) : false;

	if ( $user instanceof WP_User && ( (int) $post->post_author === $user_id || user_can( $user_id, 'moderate_comments' ) ) ) {
		$approved = 1;
	} else {
		$approved = 1;
		$author   = (string) ( $commentdata['comment_author'] ?? '' );
		$email    = (string) ( $commentdata['comment_author_email'] ?? '' );
		$content  = (string) ( $commentdata['comment_content'] ?? '' );

		if ( '1' === (string) get_option( 'comment_moderation' ) ) {
			$approved = 0;
		}

		if ( 1 === $approved ) {
			$mod_keys = trim( (string) get_option( 'moderation_keys' ) );
			if ( '' !== $mod_keys ) {
				foreach ( explode( "\n", $mod_keys ) as $word ) {
					$word = trim( $word );
					if ( '' === $word ) {
						continue;
					}
					$pattern = '#' . preg_quote( $word, '#' ) . '#i';
					if ( preg_match( $pattern, $author ) || preg_match( $pattern, $email ) || preg_match( $pattern, $content ) ) {
						$approved = 0;
						break;
					}
				}
			}
		}

		if ( function_exists( 'wp_check_comment_disallowed_list' ) && wp_check_comment_disallowed_list( $author, $email, '', $content, '', '' ) ) {
			$approved = ( defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS ) ? 'trash' : 'spam';
		}
	}

	return apply_filters( 'pre_comment_approved', $approved, $commentdata );
}


function wp_mem_sharing_rest_create_comment( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'comment', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'You do not have permission to comment on this page.', 'wp-mem' ) );
	}

	$post = wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post ) {
		return wp_mem_sharing_forbidden();
	}

	if ( ! comments_open( $page_id ) ) {
		return new WP_Error( 'wp_mem_comments_closed', __( 'Comments are closed on this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$raw_mentions = $request->get_param( 'mentions' );
	$content      = trim( sanitize_textarea_field( (string) $request->get_param( 'content' ) ) );
	$content      = trim( wp_mem_sharing_tokenize_page_mentions( $content, $raw_mentions, $user_id ) );
	$parent_id    = absint( $request->get_param( 'parent_id' ) );
	$mentions     = wp_mem_sharing_sanitize_mentions( $raw_mentions, $user_id );

	if ( '' === $content ) {
		return new WP_Error( 'wp_mem_empty_comment', __( 'Comment text cannot be empty.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	// Ensure parent comment is an approved public comment on this exact page (never a private note).
	if ( $parent_id > 0 ) {
		$parent_comment = get_comment( $parent_id );
		if (
			! ( $parent_comment instanceof WP_Comment )
			|| (int) $parent_comment->comment_post_ID !== $page_id
			|| ! in_array( (string) $parent_comment->comment_type, array( '', 'comment' ), true )
			|| wp_mem_sharing_comment_is_private( $parent_comment )
			|| ! in_array( (string) $parent_comment->comment_approved, array( '1', 'approve' ), true )
		) {
			return new WP_Error( 'wp_mem_invalid_parent', __( 'Invalid parent comment.', 'wp-mem' ), array( 'status' => 400 ) );
		}
	}

	$user        = get_userdata( $user_id );
	$commentdata = array(
		'comment_post_ID'      => $page_id,
		'comment_parent'       => $parent_id,
		'user_id'              => $user_id,
		'comment_author'       => $user ? $user->display_name : '',
		'comment_author_email' => $user ? $user->user_email : '',
		'comment_content'      => $content,
		'comment_type'         => 'comment',
	);
	$approved    = wp_mem_sharing_resolve_comment_approval( $post, $user_id, $commentdata );
	if ( is_wp_error( $approved ) ) {
		return $approved;
	}
	$commentdata['comment_approved'] = $approved;

	$cid = wp_insert_comment( $commentdata );

	if ( ! $cid || is_wp_error( $cid ) ) {
		return new WP_Error( 'wp_mem_comment_failed', __( 'Could not save comment.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	if ( ! empty( $mentions ) ) {
		update_comment_meta( (int) $cid, '_wp_mem_mentions', $mentions );
	}

	$is_approved = ( 1 === $approved || '1' === (string) $approved || 'approve' === (string) $approved );
	$status_slug = $is_approved
		? 'approve'
		: ( ( 0 === $approved || '0' === (string) $approved ) ? 'hold' : (string) $approved );

	if ( $is_approved ) {
		// Collect mentioned user IDs and genuine thread participants (for replies only; page author is tracked separately).
		$mentioned_ids = array();
		foreach ( $mentions as $m ) {
			if ( 'person' === ( $m['type'] ?? '' ) && ! empty( $m['id'] ) ) {
				$mentioned_ids[] = absint( $m['id'] );
			}
		}

		$participant_ids = array();
		if ( $parent_id > 0 ) {
			$cursor   = get_comment( $parent_id );
			$root_id  = $parent_id;
			$visited  = array();
			$hop      = 0;
			while ( $cursor instanceof WP_Comment && (int) $cursor->comment_post_ID === $page_id && $hop < 25 ) {
				$cur_id = (int) $cursor->comment_ID;
				if ( isset( $visited[ $cur_id ] ) ) {
					break;
				}
				$visited[ $cur_id ] = true;
				$root_id            = $cur_id;
				if ( absint( $cursor->user_id ) > 0 ) {
					$participant_ids[] = absint( $cursor->user_id );
				}
				$next_parent = absint( $cursor->comment_parent );
				$cursor      = $next_parent > 0 ? get_comment( $next_parent ) : null;
				++$hop;
			}

			$parent_targets = array_unique( array( $parent_id, $root_id ) );
			foreach ( $parent_targets as $target_parent ) {
				$siblings = get_comments(
					array(
						'post_id' => $page_id,
						'parent'  => $target_parent,
						'status'  => 'approve',
						'type'    => 'comment',
					)
				);
				foreach ( $siblings as $sib ) {
					if ( $sib instanceof WP_Comment && absint( $sib->user_id ) > 0 ) {
						$participant_ids[] = absint( $sib->user_id );
					}
				}
			}
		}

		$thread_id = $parent_id > 0 ? 'comment-' . $root_id : 'comment-' . $cid;
		wp_mem_sharing_notify_discussion(
			$post,
			$user_id,
			'comment',
			$thread_id,
			'c-' . $cid,
			$content,
			$mentioned_ids,
			$participant_ids,
			$mentions,
			array(
				'isReply'      => $parent_id > 0,
				'pageAuthorId' => absint( $post->post_author ),
				'messageId'    => (string) $cid,
			)
		);
	}

	return rest_ensure_response(
		array(
			'commentId' => (int) $cid,
			'status'    => $status_slug,
			'comments'  => wp_mem_sharing_get_threaded_comments( $page_id, $user_id ),
		)
	);
}


function wp_mem_sharing_rest_discussion_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	$post = wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Only editors can change discussion settings.', 'wp-mem' ) );
	}

	$open   = (bool) $request->get_param( 'commentsOpen' );
	$result = wp_mem_sharing_update_comment_status( $page_id, $open );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response(
		array(
			'commentsOpen' => (bool) comments_open( $page_id ),
		)
	);
}


function wp_mem_sharing_rest_create_note( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Editorial notes are private to page editors.', 'wp-mem' ) );
	}

	$post         = wp_mem_sharing_get_valid_page( $page_id );
	$raw_mentions = $request->get_param( 'mentions' );
	$content      = trim( sanitize_textarea_field( (string) $request->get_param( 'content' ) ) );
	$content      = trim( wp_mem_sharing_tokenize_page_mentions( $content, $raw_mentions, $user_id ) );
	if ( '' === $content ) {
		return new WP_Error( 'wp_mem_empty_note', __( 'Editorial note cannot be empty.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$mentions   = wp_mem_sharing_sanitize_mentions( $raw_mentions, $user_id );
	$raw_anchor = $request->get_param( 'anchor' );
	$anchor     = null;
	if ( is_array( $raw_anchor ) && ! empty( $raw_anchor['quote'] ) ) {
		$quote = trim( sanitize_text_field( (string) $raw_anchor['quote'] ) );
		if ( '' !== $quote ) {
			$anchor = array(
				'blockId' => sanitize_text_field( (string) ( $raw_anchor['blockId'] ?? '' ) ),
				'quote'   => $quote,
				'prefix'  => wp_mem_sharing_sanitize_anchor_context( $raw_anchor['prefix'] ?? '', 'prefix' ),
				'suffix'  => wp_mem_sharing_sanitize_anchor_context( $raw_anchor['suffix'] ?? '', 'suffix' ),
			);
		}
	}

	if ( function_exists( 'wp_mem_core_notes_supported' ) && function_exists( 'wp_mem_core_notes_create' ) && wp_mem_core_notes_supported( $post ) ) {
		$note_id = wp_mem_core_notes_create( $post, $user_id, $content, $mentions, $anchor );
		if ( is_wp_error( $note_id ) ) {
			return $note_id;
		}
	} else {
		$user    = get_userdata( $user_id );
		$now     = time();
		$note_id = wp_mem_sharing_generate_id( 'note' );

		$notes   = wp_mem_sharing_get_meta_editorial_notes( $page_id );
		$notes[] = array(
			'id'          => $note_id,
			'page_id'     => $page_id,
			'author_id'   => $user_id,
			'author_name' => $user ? $user->display_name : __( 'Editor', 'wp-mem' ),
			'content'     => $content,
			'status'      => 'open',
			'resolved_by' => 0,
			'resolved_at' => 0,
			'anchor'      => $anchor,
			'mentions'    => $mentions,
			'replies'     => array(),
			'created_at'  => $now,
			'updated_at'  => $now,
		);
		wp_mem_sharing_save_editorial_notes( $page_id, $notes );
	}

	$mentioned_ids = array();
	foreach ( $mentions as $m ) {
		if ( 'person' === ( $m['type'] ?? '' ) && ! empty( $m['id'] ) ) {
			$mentioned_ids[] = absint( $m['id'] );
		}
	}

	wp_mem_sharing_notify_discussion(
		$post,
		$user_id,
		'note',
		$note_id,
		'n-' . $note_id,
		$content,
		$mentioned_ids,
		array(),
		$mentions,
		array(
			'isReply'      => false,
			'pageAuthorId' => absint( $post->post_author ),
			'messageId'    => $note_id,
		)
	);

	return rest_ensure_response(
		array(
			'noteId' => $note_id,
			'notes'  => wp_mem_sharing_format_notes_for_editor( $post, $user_id ),
		)
	);
}


function wp_mem_sharing_rest_reply_note( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$note_id = sanitize_text_field( (string) $request['note_id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Editorial notes are private to page editors.', 'wp-mem' ) );
	}

	$post         = wp_mem_sharing_get_valid_page( $page_id );
	$raw_mentions = $request->get_param( 'mentions' );
	$content      = trim( sanitize_textarea_field( (string) $request->get_param( 'content' ) ) );
	$content      = trim( wp_mem_sharing_tokenize_page_mentions( $content, $raw_mentions, $user_id ) );
	if ( '' === $content ) {
		return new WP_Error( 'wp_mem_empty_reply', __( 'Reply cannot be empty.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$mentions = wp_mem_sharing_sanitize_mentions( $raw_mentions, $user_id );
	$core_id  = function_exists( 'wp_mem_core_notes_parse_id' ) ? wp_mem_core_notes_parse_id( $note_id ) : 0;

	if ( $core_id > 0 && function_exists( 'wp_mem_core_notes_reply' ) ) {
		$replied = wp_mem_core_notes_reply( $post, $core_id, $user_id, $content, $mentions );
		if ( is_wp_error( $replied ) ) {
			return $replied;
		}
		$reply_id     = $replied['replyId'];
		$participants = $replied['participants'];
	} else {
		$notes        = wp_mem_sharing_get_meta_editorial_notes( $page_id );
		$found        = false;
		$now          = time();
		$reply_id     = wp_mem_sharing_generate_id( 'rep' );
		$user         = get_userdata( $user_id );
		$participants = array();

		foreach ( $notes as &$note ) {
			if ( is_array( $note ) && (string) ( $note['id'] ?? '' ) === $note_id ) {
				$participants[] = absint( $note['author_id'] ?? 0 );
				foreach ( (array) ( $note['replies'] ?? array() ) as $existing_reply ) {
					if ( is_array( $existing_reply ) ) {
						$participants[] = absint( $existing_reply['author_id'] ?? 0 );
					}
				}
				$note['replies'][] = array(
					'id'          => $reply_id,
					'author_id'   => $user_id,
					'author_name' => $user ? $user->display_name : __( 'Editor', 'wp-mem' ),
					'content'     => $content,
					'mentions'    => $mentions,
					'created_at'  => $now,
				);
				$note['updated_at'] = $now;
				$found              = true;
				break;
			}
		}
		unset( $note );

		if ( ! $found ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		wp_mem_sharing_save_editorial_notes( $page_id, $notes );
	}

	$mentioned_ids = array();
	foreach ( $mentions as $m ) {
		if ( 'person' === ( $m['type'] ?? '' ) && ! empty( $m['id'] ) ) {
			$mentioned_ids[] = absint( $m['id'] );
		}
	}

	wp_mem_sharing_notify_discussion(
		$post,
		$user_id,
		'note',
		$note_id,
		'nr-' . $reply_id,
		$content,
		$mentioned_ids,
		$participants,
		$mentions,
		array(
			'isReply'      => true,
			'pageAuthorId' => absint( $post->post_author ),
			'messageId'    => $reply_id,
		)
	);

	return rest_ensure_response(
		array(
			'replyId' => $reply_id,
			'notes'   => wp_mem_sharing_format_notes_for_editor( $post, $user_id ),
		)
	);
}


function wp_mem_sharing_rest_note_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$note_id = sanitize_text_field( (string) $request['note_id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Only editors can resolve or reopen note threads.', 'wp-mem' ) );
	}

	$status = sanitize_key( (string) $request->get_param( 'status' ) );
	if ( ! in_array( $status, array( 'open', 'resolved' ), true ) ) {
		return new WP_Error( 'wp_mem_invalid_status', __( 'Status must be open or resolved.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$post    = wp_mem_sharing_get_valid_page( $page_id );
	$core_id = function_exists( 'wp_mem_core_notes_parse_id' ) ? wp_mem_core_notes_parse_id( $note_id ) : 0;

	if ( $core_id > 0 && function_exists( 'wp_mem_core_notes_set_status' ) ) {
		$updated = wp_mem_core_notes_set_status( $post, $core_id, $user_id, $status );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
	} else {
		$notes = wp_mem_sharing_get_meta_editorial_notes( $page_id );
		$found = false;
		$now   = time();

		foreach ( $notes as &$note ) {
			if ( is_array( $note ) && (string) ( $note['id'] ?? '' ) === $note_id ) {
				$note['status']      = $status;
				$note['resolved_by'] = ( 'resolved' === $status ) ? $user_id : 0;
				$note['resolved_at'] = ( 'resolved' === $status ) ? $now : 0;
				$note['updated_at']  = $now;
				$found               = true;
				break;
			}
		}
		unset( $note );

		if ( ! $found ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		wp_mem_sharing_save_editorial_notes( $page_id, $notes );
	}

	return rest_ensure_response(
		array(
			'notes' => wp_mem_sharing_format_notes_for_editor( $post, $user_id ),
		)
	);
}

/**
 * GET /wp-mem/v1/sharing/mentions?page_id=X&q=...
 *
 * Suggests accessible people, accessible pages, and unambiguous ISO dates.
 * Strictly filters every candidate page through wp_mem_sharing_can() so
 * inaccessible private pages are never revealed.
 */
function wp_mem_sharing_rest_mentions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request->get_param( 'page_id' ) );
	$user_id = get_current_user_id();
	$scope   = sanitize_key( (string) $request->get_param( 'scope' ) );
	if ( ! in_array( $scope, array( 'comment', 'note', 'body' ), true ) ) {
		$scope = 'comment';
	}

	$caller_allowed = function_exists( 'wp_mem_mentions_can_suggest' )
		? ( $page_id > 0 && wp_mem_mentions_can_suggest( $page_id, $scope, $user_id ) )
		: ( $page_id > 0 && null !== wp_mem_sharing_get_valid_page( $page_id ) && wp_mem_sharing_can( $page_id, ( 'comment' === $scope ? 'comment' : 'edit' ), $user_id ) );
	if ( ! $caller_allowed ) {
		return wp_mem_sharing_forbidden();
	}

	$raw_q      = (string) $request->get_param( 'q' );
	$raw_no_at  = ltrim( $raw_q, '@' );
	$date_q     = sanitize_text_field( rtrim( $raw_no_at, ' ' ) ) . ( preg_match( '/\s$/', $raw_no_at ) ? ' ' : '' );
	$q          = trim( sanitize_text_field( $raw_no_at ) );
	$q_lower    = strtolower( $q );

	// People eligible for this discussion scope (self-only for scoped guests, editors for private notes, readable collaborators otherwise).
	$people          = array();
	$is_scoped_guest = function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( $user_id );
	if ( $is_scoped_guest ) {
		$self_person = function_exists( 'wp_mem_mentions_self_only_person' )
			? wp_mem_mentions_self_only_person( $user_id, $q )
			: null;
		if ( null !== $self_person ) {
			$people[] = array(
				'type'   => 'person',
				'id'     => $self_person['id'],
				'label'  => $self_person['label'],
				'handle' => $self_person['handle'],
			);
		}
	} else {
		$candidate_level = function_exists( 'wp_mem_mentions_required_candidate_level' )
			? wp_mem_mentions_required_candidate_level( $scope )
			: ( ( 'note' === $scope ) ? 'edit' : 'read' );
		$users           = get_users(
			array(
				'number'  => 40,
				'orderby' => 'display_name',
				'order'   => 'ASC',
			)
		);
		foreach ( $users as $u ) {
			if ( ! ( $u instanceof WP_User ) ) {
				continue;
			}
			if ( $page_id > 0 && ! wp_mem_sharing_can( $page_id, $candidate_level, $u->ID ) ) {
				continue;
			}
			$label    = function_exists( 'wp_mem_mentions_safe_user_label' ) ? wp_mem_mentions_safe_user_label( $u ) : $u->display_name;
			$handle   = function_exists( 'wp_mem_mentions_safe_user_handle' ) ? wp_mem_mentions_safe_user_handle( $u ) : $u->user_nicename;
			$haystack = strtolower( $label . ' ' . $handle );
			if ( '' !== $q_lower && false === strpos( $haystack, $q_lower ) ) {
				continue;
			}
			$people[] = array(
				'type'   => 'person',
				'id'     => (int) $u->ID,
				'label'  => $label,
				'handle' => $handle,
			);
			if ( count( $people ) >= 8 ) {
				break;
			}
		}
	}

	// Accessible pages matching query.
	$pages      = array();
	$query_args = array(
		'post_type'      => array( 'page', 'post' ),
		'post_status'    => array( 'publish', 'private', 'draft', 'pending' ),
		'posts_per_page' => 25,
		'orderby'        => 'modified',
		'order'          => 'DESC',
	);
	if ( '' !== $q ) {
		$query_args['s'] = $q;
	}
	$candidates = get_posts( $query_args );
	foreach ( $candidates as $cand ) {
		if ( ! ( $cand instanceof WP_Post ) ) {
			continue;
		}
		if ( ! wp_mem_sharing_can( $cand->ID, 'read', $user_id ) ) {
			continue;
		}
		$title = '' !== trim( $cand->post_title ) ? $cand->post_title : __( 'Untitled page', 'wp-mem' );
		if ( '' !== $q_lower && false === strpos( strtolower( $title ), $q_lower ) ) {
			continue;
		}
		$pages[] = array(
			'type'  => 'page',
			'id'    => (int) $cand->ID,
			'label' => $title,
		);
		if ( count( $pages ) >= 8 ) {
			break;
		}
	}

	// Explicit unambiguous calendar dates (including multiword phrases and prefixes).
	$today = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : current_time( 'Y-m-d' );
	$dates = array();
	if ( function_exists( 'wp_mem_mentions_suggest_dates' ) ) {
		foreach ( wp_mem_mentions_suggest_dates( $date_q, $today, true ) as $d ) {
			$dates[] = array(
				'type'  => 'date',
				'value' => $d['value'],
				'label' => $d['label'],
				'hint'  => $d['hint'],
			);
		}
	} else {
		$base  = strtotime( $today . ' 00:00:00 UTC' ) ?: time();
		$known = array(
			'today'     => gmdate( 'Y-m-d', $base ),
			'tomorrow'  => gmdate( 'Y-m-d', $base + DAY_IN_SECONDS ),
			'yesterday' => gmdate( 'Y-m-d', $base - DAY_IN_SECONDS ),
			'next week' => gmdate( 'Y-m-d', $base + ( 7 * DAY_IN_SECONDS ) ),
		);
		if ( '' === $q_lower ) {
			$dates[] = array( 'type' => 'date', 'value' => $known['today'], 'label' => $known['today'], 'hint' => __( 'Today', 'wp-mem' ) );
			$dates[] = array( 'type' => 'date', 'value' => $known['tomorrow'], 'label' => $known['tomorrow'], 'hint' => __( 'Tomorrow', 'wp-mem' ) );
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $q_lower ) ) {
			$dates[] = array( 'type' => 'date', 'value' => $q_lower, 'label' => $q_lower, 'hint' => __( 'Date', 'wp-mem' ) );
		} else {
			foreach ( $known as $word => $iso ) {
				if ( 0 === strpos( $word, $q_lower ) ) {
					$dates[] = array( 'type' => 'date', 'value' => $iso, 'label' => $iso, 'hint' => ucfirst( $word ) );
				}
			}
		}
	}

	return rest_ensure_response(
		array(
			'people' => $people,
			'pages'  => $pages,
			'dates'  => $dates,
		)
	);
}


function wp_mem_sharing_rest_get_presence( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();
	$post    = wp_mem_sharing_get_valid_page( $page_id );

	if ( ! $post || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Only authorized editors can view live editor presence.', 'wp-mem' ) );
	}

	$now = (int) apply_filters( 'wp_mem_presence_now', time(), $page_id );

	return rest_ensure_response(
		array(
			'pageId'       => $page_id,
			'participants' => wp_mem_sharing_get_active_presence( $page_id, $now ),
			'serverTime'   => $now,
			'revision'     => wp_mem_sharing_get_revision( $page_id ),
			'updatedAt'    => gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) ?: $now ),
			'lock'         => wp_mem_sharing_get_post_lock( $page_id ),
			'nativeCollab' => wp_mem_sharing_native_collab_info(),
		)
	);
}


function wp_mem_sharing_rest_heartbeat_presence( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();
	$post    = wp_mem_sharing_get_valid_page( $page_id );

	if ( ! $post || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Only authorized editors can join a live editing session.', 'wp-mem' ) );
	}

	$session_id = sanitize_text_field( (string) $request->get_param( 'session_id' ) );
	if ( '' === $session_id ) {
		$session_id = 'sess_' . $user_id . '_' . substr( wp_mem_sharing_generate_token( 6 ), 0, 8 );
	}

	$mode      = 'editing' === $request->get_param( 'mode' ) ? 'editing' : 'viewing';
	$raw_sel   = $request->get_param( 'selection' );
	$selection = null;
	if ( is_array( $raw_sel ) && isset( $raw_sel['start'], $raw_sel['end'] ) ) {
		$start = absint( $raw_sel['start'] );
		$end   = absint( $raw_sel['end'] );
		if ( $end < $start ) {
			return new WP_Error(
				'wp_mem_invalid_selection',
				__( 'Selection end offset must be greater than or equal to start offset.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$selection = array(
			'start' => $start,
			'end'   => $end,
		);
	}

	if ( 'editing' === $mode ) {
		$block_id    = sanitize_text_field( (string) $request->get_param( 'block_id' ) );
		$block_label = sanitize_text_field( (string) $request->get_param( 'block_label' ) );
	} else {
		$block_id    = '';
		$block_label = '';
		$selection   = null;
	}

	$user = get_userdata( $user_id );
	$key  = 'wp_mem_presence_' . $page_id;
	$now  = (int) apply_filters( 'wp_mem_presence_now', time(), $page_id );

	$stored = get_transient( $key );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}

	if ( isset( $stored[ $session_id ] ) && is_array( $stored[ $session_id ] ) ) {
		$owner_id  = absint( $stored[ $session_id ]['userId'] ?? 0 );
		$last_seen = absint( $stored[ $session_id ]['lastSeen'] ?? 0 );
		$is_live   = $owner_id > 0 && ( $now - $last_seen ) <= WP_MEM_SHARING_PRESENCE_TTL && wp_mem_sharing_can( $page_id, 'edit', $owner_id );
		if ( $is_live && $owner_id !== $user_id ) {
			return new WP_Error(
				'wp_mem_presence_session_conflict',
				__( 'That presence session belongs to another editor.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	$stored[ $session_id ] = array(
		'sessionId'  => $session_id,
		'userId'     => $user_id,
		'name'       => $user ? $user->display_name : __( 'Editor', 'wp-mem' ),
		'color'      => wp_mem_sharing_user_color( $user_id ),
		'blockId'    => $block_id,
		'blockLabel' => $block_label,
		'selection'  => $selection,
		'mode'       => $mode,
		'lastSeen'   => $now,
	);

	set_transient( $key, $stored, WP_MEM_SHARING_PRESENCE_TTL * 2 );

	return rest_ensure_response(
		array(
			'pageId'       => $page_id,
			'sessionId'    => $session_id,
			'participants' => wp_mem_sharing_get_active_presence( $page_id, $now ),
			'serverTime'   => $now,
			'revision'     => wp_mem_sharing_get_revision( $page_id ),
			'updatedAt'    => gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) ?: $now ),
			'lock'         => wp_mem_sharing_get_post_lock( $page_id ),
			'nativeCollab' => wp_mem_sharing_native_collab_info(),
		)
	);
}


function wp_mem_sharing_rest_leave_presence( WP_REST_Request $request ): WP_REST_Response {
	$page_id    = absint( $request['id'] );
	$user_id    = get_current_user_id();
	$session_id = sanitize_text_field( (string) $request->get_param( 'session_id' ) );

	if ( $page_id > 0 && $user_id > 0 ) {
		wp_mem_sharing_remove_presence( $page_id, $user_id, $session_id );
	}

	return rest_ensure_response( array( 'left' => true ) );
}


function wp_mem_sharing_rest_get_sync( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	$post = wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'Only authorized editors can sync page revisions.', 'wp-mem' ) );
	}

	$last_editor_id = absint( get_post_meta( $page_id, '_edit_last', true ) ?: $post->post_author );
	$last_editor    = $last_editor_id > 0 ? get_userdata( $last_editor_id ) : false;

	return rest_ensure_response(
		array(
			'pageId'       => $page_id,
			'revision'     => wp_mem_sharing_get_revision( $page_id ),
			'title'        => (string) $post->post_title,
			'content'      => (string) $post->post_content,
			'updatedAt'    => gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) ?: time() ),
			'updatedBy'    => $last_editor ? $last_editor->display_name : '',
			'nativeCollab' => wp_mem_sharing_native_collab_info(),
		)
	);
}


function wp_mem_sharing_rest_post_sync( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	$post = wp_mem_sharing_get_valid_page( $page_id );
	if ( ! $post || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
		return wp_mem_sharing_forbidden( __( 'You do not have permission to edit this page.', 'wp-mem' ) );
	}

	$server_revision = wp_mem_sharing_get_revision( $page_id );
	$base_revision   = absint( $request->get_param( 'base_revision' ) );
	$force           = (bool) $request->get_param( 'force' );

	if ( ! $force && $base_revision !== $server_revision ) {
		$last_editor_id = absint( get_post_meta( $page_id, '_edit_last', true ) ?: $post->post_author );
		$last_editor    = $last_editor_id > 0 ? get_userdata( $last_editor_id ) : false;

		return new WP_REST_Response(
			array(
				'status'         => 'conflict',
				'message'        => __( 'A newer revision exists on the server. Review changes before saving.', 'wp-mem' ),
				'serverRevision' => $server_revision,
				'baseRevision'   => $base_revision,
				'serverTitle'    => (string) $post->post_title,
				'serverContent'  => (string) $post->post_content,
				'serverUpdatedAt' => gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) ?: time() ),
				'serverUpdatedBy' => $last_editor ? $last_editor->display_name : '',
			),
			409
		);
	}

	$update_args = array( 'ID' => $page_id );
	if ( null !== $request->get_param( 'title' ) ) {
		$update_args['post_title'] = sanitize_text_field( (string) $request->get_param( 'title' ) );
	}
	if ( null !== $request->get_param( 'content' ) ) {
		$update_args['post_content'] = (string) $request->get_param( 'content' );
	}

	if ( count( $update_args ) === 1 ) {
		return rest_ensure_response(
			array(
				'status'   => 'noop',
				'revision' => $server_revision,
			)
		);
	}

	if ( ! current_user_can( 'unfiltered_html' ) && function_exists( 'kses_init_filters' ) ) {
		kses_init_filters();
	}

	$result = wp_update_post( wp_slash( $update_args ), true );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	update_post_meta( $page_id, '_edit_last', $user_id );
	$new_revision = wp_mem_sharing_get_revision( $page_id );
	$updated_post = get_post( $page_id );

	return rest_ensure_response(
		array(
			'status'    => 'saved',
			'revision'  => $new_revision,
			'updatedAt' => $updated_post ? gmdate( 'c', strtotime( $updated_post->post_modified_gmt . ' UTC' ) ?: time() ) : gmdate( 'c' ),
		)
	);
}

/**
 * Enqueue the lightweight embedded-editor presence & dirty-state bridge ONLY
 * on explicitly embedded wp-mem page editor screens (wp_mem_embed=1).
 *
 * Never loads on ordinary admin screens or frontend.
 *
 * @param string $hook_suffix Current admin screen hook suffix.
 */
function wp_mem_sharing_enqueue_editor_bridge( string $hook_suffix ): void {
	if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display scope check.
	if ( ! isset( $_GET['wp_mem_embed'] ) || '1' !== sanitize_key( wp_unslash( $_GET['wp_mem_embed'] ) ) ) {
		return;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && ! in_array( $screen->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return;
	}

	if ( ! defined( 'WP_MEM_URL' ) || ! defined( 'WP_MEM_DIR' ) ) {
		return;
	}

	$script_path = WP_MEM_DIR . 'assets/admin/sharing-editor.js';
	if ( ! file_exists( $script_path ) ) {
		return;
	}

	$deps = array( 'wp-data' );
	if ( function_exists( 'wp_mem_register_shared_helpers_script' ) && '' !== wp_mem_register_shared_helpers_script() ) {
		$deps[] = 'wp-mem-helpers';
	}

	wp_enqueue_script(
		'wp-mem-sharing-editor',
		WP_MEM_URL . 'assets/admin/sharing-editor.js',
		$deps,
		(string) filemtime( $script_path ),
		true
	);
}
add_action( 'admin_enqueue_scripts', 'wp_mem_sharing_enqueue_editor_bridge', 30 );

/**
 * Resolve [[page:ID]] tokens and mask inaccessible legacy page mention titles
 * whenever WordPress renders a comment outside the workspace REST API.
 *
 * @param string          $comment_text Comment text.
 * @param WP_Comment|null $comment      Comment object.
 */
function wp_mem_sharing_filter_comment_text( mixed $comment_text, mixed $comment = null ): mixed {
	if ( ! is_string( $comment_text ) || '' === $comment_text ) {
		return $comment_text;
	}
	$stored_mentions = array();
	if ( $comment instanceof WP_Comment ) {
		$meta = get_comment_meta( (int) $comment->comment_ID, '_wp_mem_mentions', true );
		if ( is_array( $meta ) ) {
			$stored_mentions = $meta;
		}
	}
	if ( false === strpos( $comment_text, '[[page:' ) && empty( $stored_mentions ) ) {
		return $comment_text;
	}
	return wp_mem_sharing_resolve_page_tokens_in_text( $comment_text, $stored_mentions, get_current_user_id(), true );
}
add_filter( 'get_comment_text', 'wp_mem_sharing_filter_comment_text', 20, 2 );
add_filter( 'comment_text', 'wp_mem_sharing_filter_comment_text', 20, 2 );

/**
 * Route WordPress 7.2 core REST note creations on wp-mem documents through the unified
 * privacy-redacted, preference-respecting, deduplicated discussion dispatcher (#69, #351).
 *
 * Prevents core's separate author and mention callbacks from duplicating mail, leaking
 * unredacted private note content, or dropping the thread starter on replies.
 *
 * @param WP_Comment      $comment  Inserted/updated comment object.
 * @param WP_REST_Request $request  REST request (may be null).
 * @param bool            $creating True when creating a new comment/note.
 */
function wp_mem_sharing_on_rest_insert_comment( mixed $comment, ?WP_REST_Request $request = null, bool $creating = true ): void {
	if ( ! ( $comment instanceof WP_Comment ) || 'note' !== $comment->comment_type ) {
		return;
	}

	$post = get_post( (int) $comment->comment_post_ID );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		if ( function_exists( 'wp_notify_note_mentions' ) ) {
			wp_notify_note_mentions( $comment, $request, (bool) $creating );
		}
		return;
	}

	if ( ! $creating ) {
		return;
	}

	$actor_id = absint( $comment->user_id );
	if ( $actor_id <= 0 ) {
		$actor_id = get_current_user_id();
	}

	$mentioned_ids = function_exists( 'wp_get_note_mentioned_user_ids' )
		? wp_get_note_mentioned_user_ids( (string) $comment->comment_content )
		: array();

	$parent_id       = absint( $comment->comment_parent );
	$is_reply        = $parent_id > 0;
	$participant_ids = array();
	$root_id         = (int) $comment->comment_ID;

	if ( $is_reply ) {
		$cursor  = get_comment( $parent_id );
		$visited = array();
		$hop     = 0;
		while ( $cursor instanceof WP_Comment && (int) $cursor->comment_post_ID === (int) $post->ID && $hop < 25 ) {
			$cur_id = (int) $cursor->comment_ID;
			if ( isset( $visited[ $cur_id ] ) ) {
				break;
			}
			$visited[ $cur_id ] = true;
			$root_id            = $cur_id;
			if ( absint( $cursor->user_id ) > 0 ) {
				$participant_ids[] = absint( $cursor->user_id );
			}
			$next_parent = absint( $cursor->comment_parent );
			$cursor      = $next_parent > 0 ? get_comment( $next_parent ) : null;
			++$hop;
		}

		foreach ( array_unique( array( $parent_id, $root_id ) ) as $target_parent ) {
			$siblings = get_comments(
				array(
					'post_id' => (int) $post->ID,
					'parent'  => $target_parent,
					'type'    => 'note',
					'status'  => 'all',
				)
			);
			foreach ( $siblings as $sib ) {
				if ( $sib instanceof WP_Comment && absint( $sib->user_id ) > 0 ) {
					$participant_ids[] = absint( $sib->user_id );
				}
			}
		}
	}

	$plain_content = trim( wp_strip_all_tags( (string) $comment->comment_content ) );
	$thread_id     = wp_mem_core_notes_format_id( $root_id );
	$message_id    = $is_reply ? 'rep_core_' . (int) $comment->comment_ID : $thread_id;
	wp_mem_sharing_notify_discussion(
		$post,
		$actor_id,
		'note',
		$thread_id,
		'wpnote-' . (int) $comment->comment_ID,
		$plain_content,
		$mentioned_ids,
		$participant_ids,
		array(),
		array(
			'isReply'      => $is_reply,
			'pageAuthorId' => absint( $post->post_author ),
			'messageId'    => $message_id,
		)
	);
}

/**
 * Gate WordPress core comment/note author emails on wp-mem documents so workspace email
 * switches, core Discussion settings, live recipient access, and per-user preferences apply (#69, #351).
 *
 * @param bool $maybe_notify Core's computed notification flag.
 */
function wp_mem_sharing_filter_core_notify_post_author( mixed $maybe_notify, int $comment_id ): mixed {
	if ( ! $maybe_notify ) {
		return false;
	}

	$comment = get_comment( $comment_id );
	if ( ! ( $comment instanceof WP_Comment ) ) {
		return $maybe_notify;
	}

	$post = get_post( (int) $comment->comment_post_ID );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return $maybe_notify;
	}

	// Deliver each workspace Note once, through the permission-aware dispatcher.
	// Core also hooks wp_set_comment_status after an approval in the same request.
	// That hook can fire before rest_insert_comment and on subsequent status changes.
	if ( 'note' === $comment->comment_type && ( doing_action( 'rest_insert_comment' ) || doing_action( 'wp_set_comment_status' ) ) ) {
		return false;
	}

	if ( wp_mem_sharing_is_email_suppressed() ) {
		return false;
	}

	$scope    = 'note' === $comment->comment_type ? 'note' : 'comment';
	$required = 'note' === $scope ? 'edit' : 'read';
	$author   = absint( $post->post_author );
	if ( $author <= 0 || ! wp_mem_sharing_can( $post->ID, $required, $author ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_notifications_allows' ) ) {
		$kind = absint( $comment->comment_parent ) > 0 ? 'reply' : 'page_author';
		if ( ! wp_mem_notifications_allows( $author, $kind, 'email', $scope ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Redact restricted comment or note text in WordPress core notification/moderation emails
 * on non-public, password-protected, or private editorial wp-mem documents (#69).
 *
 * @param string $notify_message Core notification email text.
 */
function wp_mem_sharing_filter_core_notification_text( mixed $notify_message, int $comment_id ): mixed {
	$comment = get_comment( $comment_id );
	if ( ! ( $comment instanceof WP_Comment ) ) {
		return $notify_message;
	}

	$post = get_post( (int) $comment->comment_post_ID );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return $notify_message;
	}

	$is_private_comment = ( 'note' === $comment->comment_type )
		|| (bool) get_comment_meta( (int) $comment->comment_ID, '_wp_mem_private', true );
	$is_restricted      = ( 'publish' !== $post->post_status )
		|| ! empty( $post->post_password )
		|| $is_private_comment;

	if ( ! $is_restricted ) {
		return $notify_message;
	}

	$url = 'note' === $comment->comment_type
		? wp_mem_entry_workspace_url() . '#/edit/' . absint( $post->ID )
		: wp_mem_sharing_discussion_thread_url(
			$post->ID,
			'comment',
			(string) ( absint( $comment->comment_parent ) > 0 ? absint( $comment->comment_parent ) : (int) $comment->comment_ID ),
			(string) (int) $comment->comment_ID
		);

	return sprintf(
		"%s\n\n%s\n",
		__( 'Open the workspace to view this update.', 'wp-mem' ),
		esc_url_raw( $url )
	);
}


function wp_mem_sharing_hook_core_notifications(): void {
	if ( function_exists( 'remove_action' ) ) {
		remove_action( 'rest_insert_comment', 'wp_notify_note_mentions', 10 );
	}
	if ( function_exists( 'add_action' ) ) {
		add_action( 'rest_insert_comment', 'wp_mem_sharing_on_rest_insert_comment', 10, 3 );
	}
	if ( function_exists( 'add_filter' ) ) {
		add_filter( 'notify_post_author', 'wp_mem_sharing_filter_core_notify_post_author', 20, 2 );
		add_filter( 'comment_notification_text', 'wp_mem_sharing_filter_core_notification_text', 20, 2 );
		add_filter( 'comment_moderation_text', 'wp_mem_sharing_filter_core_notification_text', 20, 2 );
	}
}
add_action( 'init', 'wp_mem_sharing_hook_core_notifications', 20 );
