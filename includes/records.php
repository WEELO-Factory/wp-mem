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
 * Build the canonical wp_options lease lock key for a database record.
 *
 * @param int $record_id Record post ID.
 * @return string
 */
function wp_mem_record_lock_key( $record_id ) {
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
function wp_mem_record_lock( $record_id, $opts = array() ) {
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
 * @return void
 */
function wp_mem_record_unlock( $handle ) {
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
function wp_mem_record_get_revision( $record_id, $fresh = false ) {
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
function wp_mem_record_compare_and_swap_revision( $record_id, $expected_rev, $next_rev ) {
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
