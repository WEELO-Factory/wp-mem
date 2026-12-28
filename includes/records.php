<?php
/**
 * Database records keep their post IDs, revisions and block content, but never
 * participate in the public Pages collection or the public query loop.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'init', 'wp_mem_register_records', 9 );
add_filter( 'map_meta_cap', 'wp_mem_record_parent_caps', 10, 4 );
add_filter( 'rest_request_before_callbacks', 'wp_mem_record_rest_access', 10, 3 );
add_action( 'pre_get_comments', 'wp_mem_record_public_comments' );
add_action( 'save_post_wp_mem_record', 'wp_mem_record_saved', 10, 3 );

// Core's comment endpoints ask the post controller for access without going
// through the record route. A published record still requires database access.
if ( class_exists( 'WP_REST_Posts_Controller' ) ) {
	class WP_Mem_Record_Posts_Controller extends WP_REST_Posts_Controller {
		public function check_read_permission( $post ) {
			return wp_mem_databases_can_read_post( $post ) && parent::check_read_permission( $post );
		}
	}
}

/** Exclude workspace discussions from guest comment feeds, widgets and REST totals. */
function wp_mem_record_public_comments( $query ) {
	if ( is_user_logged_in() || is_admin() || wp_doing_cron() ) {
		return;
	}
	$internal = array( 'wp_mem_record', 'wp_mem_db' );
	if ( ! empty( $query->query_vars['post_id'] ) && ! in_array( get_post_type( $query->query_vars['post_id'] ), $internal, true ) ) {
		return;
	}
	$types = wp_parse_list( $query->query_vars['post_type'] );
	if ( ! $types || in_array( 'any', $types, true ) ) {
		$types = get_post_types();
	}
	$query->query_vars['post_type'] = array_diff( $types, $internal );
	if ( ! $query->query_vars['post_type'] ) {
		// An empty post type list means all post types to WP_Comment_Query.
		$query->query_vars['comment__in'] = array( 0 );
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
function wp_mem_record_saved_hook_suppressed( $record_id, $suppress = null ) {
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
 * Read a record's current monotonic revision, optionally bypassing the object cache.
 *
 * @param int  $record_id Record post ID.
 * @param bool $fresh     Whether to read directly from storage.
 * @return int Revision number (>= 1).
 */
function wp_mem_record_get_revision( $record_id, $fresh = false ) {
	global $wpdb;

	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return 1;
	}

	if ( $fresh ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		if ( is_object( $wpdb ) && ! empty( $wpdb->postmeta ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh revision read for compare-and-swap.
			$raw = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
					$id,
					'_wp_mem_record_rev'
				)
			);
			return max( 1, (int) $raw );
		}
	}

	return max( 1, (int) get_post_meta( $id, '_wp_mem_record_rev', true ) );
}

/**
 * Atomically compare-and-swap a record's `_wp_mem_record_rev` post meta.
 *
 * WordPress core's `update_post_meta()` reads and unconditionally overwrites without
 * conditional matching, and `wp_postmeta` has no unique index on `(post_id, meta_key)`.
 * This helper executes a conditional SQL `UPDATE ... WHERE meta_value = %s` for existing
 * rows, and serializes one-time initialization from implicit revision 1 via `wp_options`'s
 * `UNIQUE (option_name)` index so strictly one concurrent writer succeeds in both MySQL
 * and SQLite.
 *
 * @param int $record_id    Record post ID.
 * @param int $expected_rev Expected current revision (>= 1).
 * @param int $next_rev     Target revision (>= 1, distinct from expected).
 * @return bool True if the transition succeeded, false on conflict or storage error.
 */
function wp_mem_record_compare_and_swap_revision( $record_id, $expected_rev, $next_rev ) {
	global $wpdb;

	$id       = (int) $record_id;
	$expected = (int) $expected_rev;
	$next     = (int) $next_rev;
	if ( $id <= 0 || $expected < 1 || $next < 1 || $expected === $next ) {
		return false;
	}

	$use_db = is_object( $wpdb )
		&& ! empty( $wpdb->postmeta )
		&& method_exists( $wpdb, 'prepare' )
		&& method_exists( $wpdb, 'query' );

	if ( ! $use_db ) {
		if ( wp_mem_record_get_revision( $id, true ) !== $expected ) {
			return false;
		}
		return false !== update_post_meta( $id, '_wp_mem_record_rev', $next );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic revision compare-and-swap; core update_post_meta() is non-atomic.
	$updated = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
			(string) $next,
			$id,
			'_wp_mem_record_rev',
			(string) $expected
		)
	);

	if ( false === $updated ) {
		return false;
	}

	if ( (int) $updated >= 1 ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		return true;
	}

	// Legacy or migrated records may lack a `_wp_mem_record_rev` row while reporting implicit revision 1.
	if ( 1 !== $expected || ! method_exists( $wpdb, 'get_var' ) ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect whether revision row is absent before atomic initialization.
	$existing = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
			$id,
			'_wp_mem_record_rev'
		)
	);
	if ( '1' === (string) $existing ) {
		// Row materialized with revision 1 after our initial UPDATE; retry conditional CAS directly.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry conditional CAS when legacy row appeared at revision 1.
		$retried = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
				(string) $next,
				$id,
				'_wp_mem_record_rev',
				'1'
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		return false !== $retried && (int) $retried >= 1;
	}
	if ( null !== $existing && '' !== (string) $existing && '0' !== (string) $existing ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		return false;
	}

	if ( empty( $wpdb->options ) || ! method_exists( $wpdb, 'insert' ) ) {
		return false;
	}

	$init_option = 'wp_mem_rev_init_' . $id;
	$init_token  = '';
	for ( $init_try = 0; $init_try < 10; $init_try++ ) {
		$now       = time();
		$candidate = $now . ':' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic UNIQUE(option_name) claim for one-time revision row creation.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
				$init_option,
				$candidate,
				'off'
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $init_option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		if ( 1 === (int) $claimed ) {
			$init_token = $candidate;
			break;
		}

		// Reclaim a stale init claim left behind by a crashed worker (> 15s).
		$held_val = wp_mem_record_read_lock_value( $init_option );
		if ( '' !== $held_val ) {
			$parts   = explode( ':', $held_val, 2 );
			$held_ts = (int) ( $parts[0] ?? 0 );
			if ( $held_ts > 0 && $held_ts < $now - 15 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional reclaim of expired legacy revision init claim.
				$reclaimed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
						$candidate,
						$init_option,
						$held_val
					)
				);
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $init_option, 'options' );
					wp_cache_delete( 'notoptions', 'options' );
				}
				if ( 1 === (int) $reclaimed ) {
					$init_token = $candidate;
					break;
				}
			}
		}

		// Check if the winning initializer already inserted the revision row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check whether winning initializer finished creating revision row.
		$observed = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
				$id,
				'_wp_mem_record_rev'
			)
		);
		if ( '1' === (string) $observed ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry conditional CAS once revision 1 row is visible.
			$retried = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
					(string) $next,
					$id,
					'_wp_mem_record_rev',
					'1'
				)
			);
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $id, 'post_meta' );
			}
			return false !== $retried && (int) $retried >= 1;
		}
		if ( null !== $observed && '' !== (string) $observed && '0' !== (string) $observed ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $id, 'post_meta' );
			}
			return false;
		}

		if ( $init_try + 1 < 10 ) {
			usleep( 10000 );
		}
	}

	if ( '' === $init_token ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		return false;
	}

	$ok = false;
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Re-check revision row under atomic init claim.
		$recheck = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
				$id,
				'_wp_mem_record_rev'
			)
		);
		if ( null === $recheck ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Single serialized insert of initial revision row.
			$inserted = $wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $id,
					'meta_key'   => '_wp_mem_record_rev',
					'meta_value' => (string) $next,
				),
				array( '%d', '%s', '%s' )
			);
			$ok = ( 1 === (int) $inserted );
		} elseif ( '' === (string) $recheck || '0' === (string) $recheck || '1' === (string) $recheck ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Promote empty/zero/1 revision meta to target revision.
			$reupdated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
					(string) $next,
					$id,
					'_wp_mem_record_rev',
					(string) $recheck
				)
			);
			$ok = ( false !== $reupdated && (int) $reupdated >= 1 );
		}
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional release of owned revision initialization claim.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$init_option,
				$init_token
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $init_option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $id, 'post_meta' );
		}
	}

	return $ok;
}

/**
 * Track per-record locks currently held by this PHP process so same-process
 * hook re-entrancy never spins waiting for itself to release a lock.
 *
 * @param int       $record_id Record post ID.
 * @param bool|null $held      True to mark held, false to unmark, null to query.
 * @return bool
 */
function wp_mem_record_lock_held_locally( $record_id, $held = null ) {
	static $local = array();

	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return false;
	}
	if ( true === $held ) {
		$local[ $id ] = ( $local[ $id ] ?? 0 ) + 1;
		return true;
	}
	if ( false === $held ) {
		if ( ! empty( $local[ $id ] ) ) {
			--$local[ $id ];
			if ( $local[ $id ] <= 0 ) {
				unset( $local[ $id ] );
			}
		}
		return ! empty( $local[ $id ] );
	}

	return ! empty( $local[ $id ] );
}

/**
 * Read a record write lock value directly from wp_options without stale cache.
 *
 * @param string $option_name Lock option name.
 * @return string
 */
function wp_mem_record_read_lock_value( $option_name ) {
	global $wpdb;

	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh lock inspection for atomic record write serialization.
		$raw = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$option_name
			)
		);
		return is_string( $raw ) ? $raw : '';
	}

	return function_exists( 'get_option' ) ? (string) get_option( $option_name, '' ) : '';
}

/**
 * Acquire a short-lived per-record write lock backed by wp_options UNIQUE(option_name).
 *
 * Keeps a single record's revision CAS and post/meta write (or conditional rollback)
 * atomic with respect to concurrent REST/MCP writers in both MySQL and SQLite.
 * Only one record lock is ever held at a time to avoid cross-record deadlocks.
 *
 * @param int $record_id Record post ID.
 * @param int $ttl       Lease duration in seconds before a crashed writer's lock may be reclaimed.
 * @return string|false Opaque lock token on success, or false if unavailable.
 */
function wp_mem_record_acquire_lock( $record_id, $ttl = 15 ) {
	global $wpdb;

	$id = (int) $record_id;
	if ( $id <= 0 ) {
		return false;
	}

	$use_db = is_object( $wpdb )
		&& ! empty( $wpdb->options )
		&& method_exists( $wpdb, 'prepare' )
		&& method_exists( $wpdb, 'query' );

	if ( ! $use_db ) {
		wp_mem_record_lock_held_locally( $id, true );
		return 'local:' . $id;
	}

	$option_name = 'wp_mem_rec_lock_' . $id;
	$max_tries   = wp_mem_record_lock_held_locally( $id ) ? 1 : 20;

	for ( $attempt = 0; $attempt < $max_tries; $attempt++ ) {
		$now   = time();
		$token = $now . ':' . bin2hex( random_bytes( 8 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic UNIQUE(option_name) record write lock.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
				$option_name,
				$token,
				'off'
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		if ( 1 === (int) $inserted ) {
			wp_mem_record_lock_held_locally( $id, true );
			return $token;
		}

		// Reclaim an expired lock from a crashed worker via conditional UPDATE.
		$existing = wp_mem_record_read_lock_value( $option_name );
		if ( '' !== $existing ) {
			$parts    = explode( ':', $existing, 2 );
			$lock_ts  = (int) ( $parts[0] ?? 0 );
			if ( $lock_ts > 0 && $lock_ts < $now - max( 1, (int) $ttl ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional reclaim of expired record write lock.
				$reclaimed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
						$token,
						$option_name,
						$existing
					)
				);
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $option_name, 'options' );
					wp_cache_delete( 'notoptions', 'options' );
				}
				if ( 1 === (int) $reclaimed ) {
					wp_mem_record_lock_held_locally( $id, true );
					return $token;
				}
			}
		}

		if ( $attempt + 1 < $max_tries ) {
			usleep( 10000 );
		}
	}

	return false;
}

/**
 * Release a per-record write lock only if this caller still owns the token.
 *
 * @param int    $record_id Record post ID.
 * @param string $token     Token returned by wp_mem_record_acquire_lock().
 * @return void
 */
function wp_mem_record_release_lock( $record_id, $token ) {
	global $wpdb;

	$id = (int) $record_id;
	if ( $id <= 0 || ! is_string( $token ) || '' === $token ) {
		return;
	}

	wp_mem_record_lock_held_locally( $id, false );

	if ( str_starts_with( $token, 'local:' ) ) {
		return;
	}

	$option_name = 'wp_mem_rec_lock_' . $id;
	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional delete of owned record write lock.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$option_name,
				$token
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}

/**
 * Atomically increment a record's monotonic revision using compare-and-swap retries.
 *
 * @param int $record_id Record post ID.
 * @return int|false The new revision number on success, or false on failure.
 */
function wp_mem_record_increment_revision( $record_id ) {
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
function wp_mem_record_saved( $id, $post, $update ) {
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

function wp_mem_register_records() {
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
function wp_mem_record_rest_access( $response, $handler, $request ) {
	if ( ! preg_match( '#^/wp/v2/wp_mem_record(?:/(\d+))?(?:/|$)#i', $request->get_route(), $match ) || 'OPTIONS' === $request->get_method() ) {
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
add_action( 'wp_entity_fields_api_init', 'wp_mem_register_record_field' );
add_action( 'wp_entity_actions_api_init', 'wp_mem_register_record_action' );
add_action( 'rest_api_init', 'wp_mem_register_record_attributes' );

function wp_mem_register_record_field() {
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

function wp_mem_register_record_action() {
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
