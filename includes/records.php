<?php
/**
 * Database records keep their post IDs, revisions and block content, but never
 * participate in the public Pages collection or the public query loop.
 */
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_mem_lock_acquire' ) ) {
	require_once __DIR__ . '/locks.php';
}
if ( ! function_exists( 'wp_mem_meta_cas_blob' ) ) {
	require_once __DIR__ . '/meta-cas.php';
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'init', 'wp_mem_register_records', 9 );
	add_filter( 'map_meta_cap', 'wp_mem_record_parent_caps', 10, 4 );
	add_filter( 'rest_request_before_callbacks', 'wp_mem_record_rest_access', 10, 3 );
	add_action( 'pre_get_comments', 'wp_mem_record_public_comments' );
	add_action( 'save_post_wp_mem_record', 'wp_mem_record_saved', 10, 3 );
}

// Core's comment endpoints ask the post controller for access without going
// through the record route. A published record still requires database access.
if ( class_exists( 'WP_REST_Posts_Controller' ) ) {
	class WP_Mem_Record_Posts_Controller extends WP_REST_Posts_Controller {
		public function check_read_permission( $post ) {
			return wp_mem_databases_can_read_post( $post ) && parent::check_read_permission( $post );
		}
	}
}

/**
 * Determine whether a post is a database, database record, or legacy page-backed record.
 *
 * @param WP_Post|int|null $post Post object or ID.
 */
function wp_mem_record_is_database_post( mixed $post ): bool {
	if ( is_numeric( $post ) ) {
		$post = function_exists( 'get_post' ) ? get_post( (int) $post ) : null;
	}
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}
	if ( in_array( $post->post_type, array( 'wp_mem_record', 'wp_mem_db' ), true ) ) {
		return true;
	}
	return 'page' === $post->post_type
		&& function_exists( 'get_post_meta' )
		&& (int) get_post_meta( $post->ID, '_wp_mem_db', true ) > 0;
}

/**
 * Allow site administrators running non-REST full-status backup/moderation queries
 * to keep comments on trashed records when explicitly requesting 'all' or 'post-trashed'.
 *
 * @param array<string, mixed> $query_vars WP_Comment_Query query vars.
 */
function wp_mem_record_query_allows_admin_trashed( array $query_vars ): bool {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
		return false;
	}
	$status = $query_vars['status'] ?? '';
	if ( is_string( $status ) ) {
		return in_array( strtolower( trim( $status ) ), array( 'all', 'post-trashed', 'trash' ), true );
	}
	return false;
}

/**
 * Check whether the current user may read comments belonging to a database or record post.
 *
 * @param WP_Post|int|null $post                Post object or ID.
 * @param bool             $allow_admin_trashed Whether admin full-status queries may read trashed records.
 */
function wp_mem_record_can_read_comment_post( mixed $post, bool $allow_admin_trashed = false ): bool {
	if ( is_numeric( $post ) ) {
		$post = function_exists( 'get_post' ) ? get_post( (int) $post ) : null;
	}
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
		return false;
	}
	// Databases do not support comments and are not exposed in WordPress core REST.
	if ( 'wp_mem_db' === $post->post_type ) {
		return $allow_admin_trashed && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}
	if ( function_exists( 'wp_mem_databases_can_read_post' ) && wp_mem_databases_can_read_post( $post ) ) {
		return true;
	}
	if ( $allow_admin_trashed && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
		return true;
	}
	return false;
}

/**
 * Track internal comment lookup depth so nested WordPress core queries used for
 * comment authorization do not recurse or filter candidate discovery.
 *
 * @param int                   $delta +1 to enter an internal lookup, -1 to leave, 0 to check state.
 * @param WP_Comment_Query|null $query Exact query being filtered, if any.
 * @return bool True while an internal authorization lookup is in progress.
 */
function wp_mem_comment_query_bypass( int $delta = 0, ?WP_Comment_Query $query = null ): bool {
	static $depth = 0;
	$depth        = max( 0, $depth + (int) $delta );
	return $depth > 0 || ( $query && function_exists( 'wp_mem_commands_comment_batches' ) && isset( wp_mem_commands_comment_batches()[ $query ] ) );
}

/**
 * Return distinct post IDs of databases and records (including legacy page records)
 * that currently have at least one comment row or database meta link.
 *
 * Uses WordPress core comment and post query APIs under the shared re-entrancy guard
 * so no direct SQL queries or PHPCS suppressions are required.
 *
 * @param bool $include_legacy_pages Whether to also check legacy page records with _wp_mem_db meta.
 * @return int[]
 */
function wp_mem_record_commented_post_ids( bool $include_legacy_pages = true ): array {
	if ( ! function_exists( 'get_comments' ) ) {
		return array();
	}

	$ids = array();
	wp_mem_comment_query_bypass( 1 );
	try {
		$comments = get_comments(
			array(
				'post_type'                 => array( 'wp_mem_record', 'wp_mem_db' ),
				'status'                    => 'any',
				'type'                      => 'all',
				'orderby'                   => 'none',
				'no_found_rows'             => true,
				'update_comment_meta_cache' => false,
				'update_comment_post_cache' => true,
			)
		);
		foreach ( $comments as $comment ) {
			if ( (int) $comment->comment_post_ID > 0 ) {
				$ids[] = (int) $comment->comment_post_ID;
			}
		}

		if ( $include_legacy_pages && function_exists( 'get_posts' ) ) {
			$legacy_pages = get_posts(
				array(
					'post_type'              => 'page',
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' ),
					'posts_per_page'         => -1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_query'             => array(
						array(
							'key'     => '_wp_mem_db',
							'value'   => array( '', '0' ),
							'compare' => 'NOT IN',
						),
					),
				)
			);
			foreach ( $legacy_pages as $legacy_id ) {
				if ( (int) $legacy_id > 0 ) {
					$ids[] = (int) $legacy_id;
				}
			}
		}
	} finally {
		wp_mem_comment_query_bypass( -1 );
	}

	$ids = array_values( array_unique( $ids ) );
	sort( $ids, SORT_NUMERIC );
	return $ids;
}

/**
 * Parse a list of positive integer IDs without requiring WordPress to be bootstrapped.
 *
 * @param mixed $raw Raw ID list.
 * @return int[]
 */
function wp_mem_record_parse_id_list( mixed $raw ): array {
	if ( function_exists( 'wp_parse_id_list' ) ) {
		return array_values( array_filter( array_map( 'intval', wp_parse_id_list( $raw ) ) ) );
	}
	if ( is_string( $raw ) ) {
		$raw = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
	}
	if ( ! is_array( $raw ) ) {
		return array();
	}
	return array_values( array_unique( array_filter( array_map( 'intval', $raw ), static function ( $id ) { return $id > 0; } ) ) );
}

/**
 * Parse a string or array of post type names without requiring WordPress to be bootstrapped.
 *
 * @param mixed $raw Raw post type list.
 * @return string[]
 */
function wp_mem_record_parse_type_list( mixed $raw ): array {
	if ( function_exists( 'wp_parse_list' ) ) {
		return array_values( array_filter( array_map( 'strval', wp_parse_list( $raw ) ), static function ( $type ) { return '' !== $type; } ) );
	}
	if ( is_string( $raw ) ) {
		$raw = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
	}
	if ( ! is_array( $raw ) ) {
		return array();
	}
	return array_values( array_unique( array_filter( array_map( 'strval', $raw ), static function ( $type ) { return '' !== $type; } ) ) );
}

/**
 * Pure query-var filter excluding inaccessible database and record comments from
 * WP_Comment_Query results and counts (including REST X-WP-Total).
 *
 * Modifies standard WP_Comment_Query vars so WordPress core's comment-query cache
 * keys automatically vary by caller access without cross-user cache leakage.
 *
 * @param array<string, mixed> $query_vars WP_Comment_Query query vars.
 * @param array<string, mixed> $context {
 *     @type bool     $loggedIn            Whether a user is signed in.
 *     @type string[] $registeredPostTypes Registered post types on the site.
 *     @type bool     $singlePostIsRecord  Whether query post_id refers to a DB/record post.
 *     @type bool     $singlePostReadable  Whether query post_id is readable by current user.
 *     @type int[]    $deniedPostIds       Inaccessible DB/record post IDs to exclude.
 * }
 * @return array<string, mixed>
 */
function wp_mem_record_filter_comment_query_vars( array $query_vars, array $context ): array {
	$logged_in = ! empty( $context['loggedIn'] );
	$denied    = wp_mem_record_parse_id_list( $context['deniedPostIds'] ?? array() );
	$internal  = array( 'wp_mem_record', 'wp_mem_db' );

	$post_id = absint( $query_vars['post_id'] ?? 0 );
	if ( $post_id > 0 ) {
		if ( ! empty( $context['singlePostIsRecord'] ) && empty( $context['singlePostReadable'] ) ) {
			$query_vars['comment__in'] = array( 0 );
		}
		return $query_vars;
	}

	$post_in = wp_mem_record_parse_id_list( $query_vars['post__in'] ?? array() );
	if ( ! empty( $post_in ) ) {
		if ( ! empty( $denied ) ) {
			$remaining = array_values( array_diff( $post_in, $denied ) );
			if ( empty( $remaining ) ) {
				$query_vars['comment__in'] = array( 0 );
			} else {
				$query_vars['post__in'] = $remaining;
			}
		}
		return $query_vars;
	}

	if ( ! $logged_in ) {
		$types = wp_mem_record_parse_type_list( $query_vars['post_type'] ?? array() );
		if ( empty( $types ) || in_array( 'any', $types, true ) ) {
			$types = wp_mem_record_parse_type_list( $context['registeredPostTypes'] ?? array() );
		}
		$remaining_types = array_values( array_diff( $types, $internal ) );
		if ( empty( $remaining_types ) ) {
			$query_vars['comment__in'] = array( 0 );
			return $query_vars;
		}
		$query_vars['post_type'] = $remaining_types;
	}

	if ( ! empty( $denied ) ) {
		$existing_not_in = wp_mem_record_parse_id_list( $query_vars['post__not_in'] ?? array() );
		$merged_not_in   = array_values( array_unique( array_merge( $existing_not_in, $denied ) ) );
		sort( $merged_not_in, SORT_NUMERIC );
		$query_vars['post__not_in'] = $merged_not_in;
	}

	return $query_vars;
}

/** Exclude inaccessible workspace database and record discussions from comment queries and counts. */
function wp_mem_record_public_comments( $query ): void {
	if ( wp_mem_comment_query_bypass( 0, $query ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
		return;
	}

	wp_mem_comment_query_bypass( 1 );
	try {
		$vars                = is_array( $query->query_vars ) ? $query->query_vars : array();
		$allow_admin_trashed = wp_mem_record_query_allows_admin_trashed( $vars );
		$logged_in           = function_exists( 'is_user_logged_in' ) && is_user_logged_in();

		$post_id = absint( $vars['post_id'] ?? 0 );
		if ( $post_id > 0 ) {
			$is_record = wp_mem_record_is_database_post( $post_id );
			if ( ! $is_record ) {
				return;
			}
			$query->query_vars = wp_mem_record_filter_comment_query_vars(
				$vars,
				array(
					'loggedIn'           => $logged_in,
					'singlePostIsRecord' => true,
					'singlePostReadable' => wp_mem_record_can_read_comment_post( $post_id, $allow_admin_trashed ),
				)
			);
			return;
		}

		$post_in = wp_mem_record_parse_id_list( $vars['post__in'] ?? array() );
		if ( ! empty( $post_in ) ) {
			if ( count( $post_in ) > 1 && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $post_in, false, true );
			}
			$parent_dbs = array();
			$candidates = array();
			foreach ( $post_in as $pid ) {
				if ( wp_mem_record_is_database_post( $pid ) ) {
					$candidates[] = $pid;
					$db_id        = (int) get_post_meta( $pid, '_wp_mem_db', true );
					if ( $db_id > 0 ) {
						$parent_dbs[] = $db_id;
					}
				}
			}
			if ( empty( $candidates ) ) {
				return;
			}
			if ( ! empty( $parent_dbs ) && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( array_values( array_unique( $parent_dbs ) ), false, true );
			}
			$denied = array();
			foreach ( $candidates as $pid ) {
				if ( ! wp_mem_record_can_read_comment_post( $pid, $allow_admin_trashed ) ) {
					$denied[] = $pid;
				}
			}
			$query->query_vars = wp_mem_record_filter_comment_query_vars(
				$vars,
				array(
					'loggedIn'      => $logged_in,
					'deniedPostIds' => $denied,
				)
			);
			return;
		}

		$types          = wp_mem_record_parse_type_list( $vars['post_type'] ?? array() );
		$unscoped_types = empty( $types ) || in_array( 'any', $types, true );
		$can_match_page = $unscoped_types || in_array( 'page', $types, true );
		if ( ! $unscoped_types && ! array_intersect( $types, array( 'wp_mem_record', 'wp_mem_db', 'page' ) ) ) {
			return;
		}

		$denied = array();
		if ( ! $logged_in ) {
			if ( $can_match_page ) {
				foreach ( wp_mem_record_commented_post_ids( true ) as $pid ) {
					if ( 'page' === get_post_type( $pid ) ) {
						$denied[] = $pid;
					}
				}
			}
			$query->query_vars = wp_mem_record_filter_comment_query_vars(
				$vars,
				array(
					'loggedIn'            => false,
					'registeredPostTypes' => function_exists( 'get_post_types' ) ? array_values( get_post_types() ) : array(),
					'deniedPostIds'       => $denied,
				)
			);
			return;
		}

		$candidates = wp_mem_record_commented_post_ids( $can_match_page );
		if ( ! empty( $candidates ) ) {
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $candidates, false, true );
			}
			$parent_dbs = array();
			foreach ( $candidates as $pid ) {
				$db_id = (int) get_post_meta( $pid, '_wp_mem_db', true );
				if ( $db_id > 0 ) {
					$parent_dbs[] = $db_id;
				}
			}
			if ( ! empty( $parent_dbs ) && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( array_values( array_unique( $parent_dbs ) ), false, true );
			}
			foreach ( $candidates as $pid ) {
				if ( ! wp_mem_record_can_read_comment_post( $pid, $allow_admin_trashed ) ) {
					$denied[] = $pid;
				}
			}
		}

		$query->query_vars = wp_mem_record_filter_comment_query_vars(
			$vars,
			array(
				'loggedIn'      => true,
				'deniedPostIds' => $denied,
			)
		);
	} finally {
		wp_mem_comment_query_bypass( -1 );
	}
}

/**
 * Track in-request suppression depth for wp_mem_record_saved() per record ID so
 * REST record updates and rollbacks that already claim or restore _wp_mem_record_rev
 * atomically do not double-bump the revision inside wp_update_post().
 *
 * @param int       $record_id Record post ID.
 * @param bool|null $suppress  True to increment, false to decrement, null to query.
 * @return bool True when the save_post_wp_mem_record hook is currently suppressed.
 */
function wp_mem_record_saved_hook_suppressed( int $record_id, ?bool $suppress = null ): bool {
	static $depth = array();

	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return false;
	}

	if ( true === $suppress ) {
		$depth[ $id ] = ( $depth[ $id ] ?? 0 ) + 1;
		return true;
	}

	if ( false === $suppress ) {
		if ( ! empty( $depth[ $id ] ) ) {
			--$depth[ $id ];
			if ( $depth[ $id ] <= 0 ) {
				unset( $depth[ $id ] );
			}
		}
		return ! empty( $depth[ $id ] );
	}

	return ! empty( $depth[ $id ] );
}

/**
 * Build the canonical wp_options lease lock key for a database record.
 *
 * @param int $record_id Record post ID.
 */
function wp_mem_record_lock_key( int $record_id ): string {
	return 'wp_mem_rec_lock_' . (int) $record_id;
}

/**
 * Acquire the canonical lease lock for one database record via includes/locks.php.
 *
 * Supports nested reentrant holds when `$opts['reentrant']` is true, fails fast on
 * non-reentrant same-request contention without spinning, and inherits malformed-row
 * reclaim, token-checked release, and shutdown cleanup from the shared lock layer.
 *
 * @param int                      $record_id Record post ID.
 * @param array<string, mixed>|int $opts      Options array (`ttl`, `wait_ms`, `retry_ms`, `reentrant`, `now`) or integer TTL.
 * @return array<string, mixed>|false Lock handle on success, or false when busy/unavailable.
 */
function wp_mem_record_lock( int $record_id, mixed $opts = array() ): array|bool {
	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return false;
	}

	if ( is_int( $opts ) ) {
		$opts = array( 'ttl' => $opts );
	}

	$key       = wp_mem_record_lock_key( $id );
	$reentrant = ! empty( $opts['reentrant'] );
	$ttl       = isset( $opts['ttl'] ) ? max( 1, (int) $opts['ttl'] ) : 15;
	$wait_ms   = isset( $opts['wait_ms'] ) ? max( 0, (int) $opts['wait_ms'] ) : 200;
	$retry_ms  = isset( $opts['retry_ms'] ) ? max( 1, (int) $opts['retry_ms'] ) : 10;

	if ( ! wp_mem_lock_test_backend() && ! wp_mem_lock_wpdb_ready() ) {
		return array(
			'key'     => $key,
			'token'   => 'local',
			'value'   => 'local',
			'expires' => 0,
			'ttl'     => $ttl,
			'depth'   => 1,
			'local'   => true,
		);
	}

	// Avoid spinning for wait_ms when a non-reentrant lock is already held in this same PHP request.
	if ( ! $reentrant ) {
		$held = wp_mem_lock_held_map();
		if ( isset( $held[ $key ] ) ) {
			$wait_ms = 0;
		}
	}

	$lock_opts = array(
		'ttl'       => $ttl,
		'wait_ms'   => $wait_ms,
		'retry_ms'  => $retry_ms,
		'reentrant' => $reentrant,
	);
	if ( isset( $opts['now'] ) ) {
		$lock_opts['now'] = (int) $opts['now'];
	}

	return wp_mem_lock_acquire( $key, $lock_opts );
}

/**
 * Release a record lease lock obtained from wp_mem_record_lock().
 *
 * @param array<string, mixed>|false $handle Lock handle returned by wp_mem_record_lock().
 */
function wp_mem_record_unlock( mixed $handle ): void {
	if ( ! is_array( $handle ) || ! empty( $handle['local'] ) ) {
		return;
	}
	wp_mem_lock_release( $handle );
}

/**
 * Read a record's current monotonic revision, optionally bypassing the object cache.
 *
 * @param int  $record_id Record post ID.
 * @param bool $fresh     Whether to read directly from storage.
 * @return int Revision number (>= 1).
 */
function wp_mem_record_get_revision( int $record_id, bool $fresh = false ): int {
	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return 1;
	}

	if ( $fresh ) {
		wp_mem_meta_cas_forget_cache( $id );
		if ( wp_mem_meta_cas_test_backend() || wp_mem_meta_cas_wpdb_ready() ) {
			$rows = wp_mem_meta_cas_read_rows( $id, '_wp_mem_record_rev' );
			if ( is_array( $rows ) ) {
				if ( empty( $rows ) ) {
					return 1;
				}
				return max( 1, (int) $rows[0]['meta_value'] );
			}
		}
	}

	return max( 1, (int) get_post_meta( $id, '_wp_mem_record_rev', true ) );
}

/**
 * Atomically compare-and-swap a record's `_wp_mem_record_rev` post meta via includes/meta-cas.php.
 *
 * Delegates existing-row CAS to `wp_mem_meta_cas_int()` / `wp_mem_meta_cas_blob()` and
 * serializes first-write initialization from implicit revision 1 through the canonical
 * postmeta CAS layer so strictly one concurrent writer succeeds in both MySQL and SQLite.
 *
 * @param int $record_id    Record post ID.
 * @param int $expected_rev Expected current revision (>= 1).
 * @param int $next_rev     Target revision (strictly greater than `$expected_rev`).
 * @return bool True if the transition succeeded, false on conflict or storage error.
 */
function wp_mem_record_compare_and_swap_revision( int $record_id, int $expected_rev, int $next_rev ): bool {
	$id       = (int) $record_id;
	$expected = (int) $expected_rev;
	$next     = (int) $next_rev;
	if ( $id <= 0 || $expected < 1 || $next <= $expected ) {
		return false;
	}

	if ( ! wp_mem_meta_cas_test_backend() && ! wp_mem_meta_cas_wpdb_ready() ) {
		if ( wp_mem_record_get_revision( $id, true ) !== $expected ) {
			return false;
		}
		return false !== update_post_meta( $id, '_wp_mem_record_rev', $next );
	}

	$rows = wp_mem_meta_cas_read_rows( $id, '_wp_mem_record_rev' );
	if ( null === $rows || count( $rows ) > 1 ) {
		wp_mem_meta_cas_forget_cache( $id );
		return false;
	}

	if ( 1 === count( $rows ) ) {
		$stored = (string) $rows[0]['meta_value'];
		if ( $stored === (string) $expected ) {
			return wp_mem_meta_cas_int( $id, '_wp_mem_record_rev', $expected, $next );
		}
		if ( 1 === $expected && ( '' === $stored || '0' === $stored ) ) {
			return wp_mem_meta_cas_blob( $id, '_wp_mem_record_rev', $stored, (string) $next );
		}
		wp_mem_meta_cas_forget_cache( $id );
		return false;
	}

	// Missing row implies legacy revision 1; initialize atomically through wp_mem_meta_cas_int( ..., null, $next ).
	if ( 1 !== $expected ) {
		wp_mem_meta_cas_forget_cache( $id );
		return false;
	}

	if ( wp_mem_meta_cas_int( $id, '_wp_mem_record_rev', null, $next ) ) {
		return true;
	}

	// If a concurrent writer materialized a revision-1/empty/zero row before our first-write lock, retry CAS once.
	$after = wp_mem_meta_cas_read_rows( $id, '_wp_mem_record_rev' );
	if ( is_array( $after ) && 1 === count( $after ) ) {
		$stored = (string) $after[0]['meta_value'];
		if ( '1' === $stored ) {
			return wp_mem_meta_cas_int( $id, '_wp_mem_record_rev', 1, $next );
		}
		if ( '' === $stored || '0' === $stored ) {
			return wp_mem_meta_cas_blob( $id, '_wp_mem_record_rev', $stored, (string) $next );
		}
	}

	wp_mem_meta_cas_forget_cache( $id );
	return false;
}

/**
 * Atomically increment a record's monotonic revision using compare-and-swap retries.
 *
 * @param int $record_id Record post ID.
 * @return int|false The new revision number on success, or false on failure.
 */
function wp_mem_record_increment_revision( int $record_id ): int|bool {
	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return false;
	}

	for ( $attempt = 0; $attempt < 20; $attempt++ ) {
		$current = wp_mem_record_get_revision( $id, true );
		$next    = $current + 1;
		if ( wp_mem_record_compare_and_swap_revision( $id, $current, $next ) ) {
			return $next;
		}
		if ( $attempt + 1 < 20 ) {
			usleep( 5000 );
		}
	}

	return false;
}

/** Invalidate open property editors when Gutenberg saves a title or body. */
function wp_mem_record_saved( $id, $post, $update ): void {
	if ( ! $update || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
		return;
	}
	if ( wp_mem_record_saved_hook_suppressed( (int) $id ) ) {
		return;
	}
	wp_mem_record_increment_revision( (int) $id );
	update_post_meta( $id, '_wp_mem_last_editor', get_current_user_id() );
	update_post_meta( $id, '_wp_mem_modified_at', current_time( 'mysql', true ) );
}

function wp_mem_register_records(): void {
	if ( function_exists( 'wp_register_entity_fields' ) ) {
		wp_register_script_module( 'wp-mem/record', WP_MEM_URL . 'assets/admin/record.mjs', array(), WP_MEM_VERSION );
	}
	register_post_type(
		'wp_mem_record',
		array(
			'labels'              => array(
				'name'          => __( 'Records', 'wp-mem' ),
				'singular_name' => __( 'Record', 'wp-mem' ),
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_in_nav_menus'   => false,
			'show_ui'             => true, // post.php hosts the embedded block editor.
			'show_in_menu'        => false,
			'show_in_admin_bar'   => false,
			'show_in_rest'        => true,
			'rest_controller_class' => WP_Mem_Record_Posts_Controller::class,
			'rewrite'             => false,
			'query_var'           => false,
			'capability_type'     => 'page',
			'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
			'map_meta_cap'        => true,
			'supports'            => array( 'title', 'editor', 'author', 'revisions', 'comments' ),
		)
	);
}

function wp_mem_record_has_parent_access( $record_id, $user_id ) {
	$db_id = (int) get_post_meta( $record_id, '_wp_mem_db', true );
	$db    = $db_id ? get_post( $db_id ) : null;
	if ( ! $user_id || ! $db || 'wp_mem_db' !== $db->post_type || ! in_array( $db->post_status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
		return false;
	}
	if ( ! empty( $db->post_password ) ) {
		return user_can( $user_id, 'edit_post', $db_id );
	}
	$edit = ! in_array( $db->post_status, array( 'private', 'publish' ), true );
	if ( user_can( $user_id, $edit ? 'edit_post' : 'read_post', $db_id ) ) {
		return true;
	}
	return function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db_id, 'read', $user_id );
}

function wp_mem_record_has_parent_edit_access( $record_id, $user_id ) {
	if ( ! wp_mem_record_has_parent_access( $record_id, $user_id ) ) {
		return false;
	}
	$db_id = (int) get_post_meta( $record_id, '_wp_mem_db', true );
	if ( $db_id <= 0 ) {
		return false;
	}
	if ( user_can( $user_id, 'edit_post', $db_id ) ) {
		return true;
	}
	return function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db_id, 'edit', $user_id );
}

// Gate editor, revision, trash and direct post.php requests as well as wp-mem.
function wp_mem_record_parent_caps( $caps, $cap, $user_id, $args ) {
	if ( ! empty( $args[0] ) && in_array( $cap, array( 'edit_post', 'read_post', 'delete_post', 'edit_page', 'read_page', 'delete_page' ), true )
		&& 'wp_mem_record' === get_post_type( (int) $args[0] ) ) {
		$requires_edit = in_array( $cap, array( 'edit_post', 'delete_post', 'edit_page', 'delete_page' ), true );
		$allowed       = $requires_edit
			? wp_mem_record_has_parent_edit_access( (int) $args[0], $user_id )
			: wp_mem_record_has_parent_access( (int) $args[0], $user_id );
		if ( ! $allowed ) {
			return array( 'do_not_allow' );
		}
	}
	return $caps;
}

/**
 * Gutenberg needs the item and autosave routes. Core otherwise treats published
 * items as readable to anonymous REST clients, even on a non-public post type.
 * Collection reads go through the database endpoint with its own view policy.
 */
function wp_mem_record_rest_access( mixed $response, $handler, $request ) {
	if ( is_wp_error( $response ) || 'OPTIONS' === $request->get_method() ) {
		return $response;
	}
	$route = (string) $request->get_route();
	if ( preg_match( '#^/wp/v2/comments/(\d+)(?:/|$)#i', $route, $comment_match ) ) {
		$comment = function_exists( 'get_comment' ) ? get_comment( (int) $comment_match[1] ) : null;
		if ( $comment instanceof WP_Comment && wp_mem_record_is_database_post( (int) $comment->comment_post_ID ) ) {
			if ( ! wp_mem_record_can_read_comment_post( (int) $comment->comment_post_ID, false ) ) {
				$status = function_exists( 'rest_authorization_required_code' ) ? rest_authorization_required_code() : ( is_user_logged_in() ? 403 : 401 );
				return new WP_Error( 'rest_cannot_read_post', __( 'Sorry, you are not allowed to read the post for this comment.', 'wp-mem' ), array( 'status' => $status ) );
			}
		}
		return $response;
	}
	if ( ! preg_match( '#^/wp/v2/wp_mem_record(?:/(\d+))?(?:/|$)#i', $route, $match ) ) {
		return $response;
	}
	if ( ! empty( $match[1] ) && is_user_logged_in() && 'wp_mem_record' === get_post_type( (int) $match[1] )
		&& current_user_can( 'edit_post', (int) $match[1] ) ) {
		return $response;
	}
	return new WP_Error( 'wp_mem_record_forbidden', __( 'Use an accessible workspace database to read records.', 'wp-mem' ), array( 'status' => 403 ) );
}

// Only common attributes belong in the site-wide registry. Database-specific
// property names and options travel in the authorized database response.
if ( function_exists( 'add_action' ) ) {
	add_action( 'wp_entity_fields_api_init', 'wp_mem_register_record_field' );
	add_action( 'wp_entity_actions_api_init', 'wp_mem_register_record_action' );
	add_action( 'rest_api_init', 'wp_mem_register_record_attributes' );
}

function wp_mem_register_record_field(): void {
	wp_register_entity_fields(
		'wp-mem', 'postType', 'wp_mem_record',
		array(
			array(
				'id'            => 'wp_mem_database',
				'label'         => __( 'Database', 'wp-mem' ),
				'type'          => 'text',
				'enableSorting' => false,
				'filterBy'      => false,
			),
		),
		'wp-mem/record'
	);
}

function wp_mem_register_record_action(): void {
	wp_register_entity_actions(
		'wp-mem', 'postType', 'wp_mem_record',
		array( array( 'id' => 'wp-mem-open', 'label' => __( 'Open in wp-mem', 'wp-mem' ) ) ),
		'wp-mem/record'
	);
}

function wp_mem_register_record_attributes() {
	if ( ! function_exists( 'register_rest_field' ) ) {
		return;
	}
	foreach ( array( 'wp_mem_database', 'wp_mem_record_url' ) as $field ) {
		register_rest_field(
			'wp_mem_record',
			$field,
			array(
				'schema'       => array( 'type' => 'string', 'readonly' => true, 'context' => array( 'edit' ) ),
				'get_callback' => static function ( $item ) use ( $field ) {
					$id = (int) ( $item['id'] ?? 0 );
					if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
						return '';
					}
					return 'wp_mem_database' === $field
						? get_the_title( (int) get_post_meta( $id, '_wp_mem_db', true ) )
						: wp_mem_entry_workspace_url() . '#/read/' . $id;
				},
			)
		);
	}
}
