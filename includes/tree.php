<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_TREE_OPT_EXPANDED' ) ) {
	define( 'WP_MEM_TREE_OPT_EXPANDED', 'wp_mem_tree_expanded' );
}
if ( ! defined( 'WP_MEM_TREE_OPT_PINS' ) ) {
	define( 'WP_MEM_TREE_OPT_PINS', 'wp_mem_tree_pins' );
}
if ( ! defined( 'WP_MEM_TREE_OPT_RECENTS' ) ) {
	define( 'WP_MEM_TREE_OPT_RECENTS', 'wp_mem_tree_recents' );
}
if ( ! defined( 'WP_MEM_TREE_OPT_LAST_PAGE' ) ) {
	define( 'WP_MEM_TREE_OPT_LAST_PAGE', 'wp_mem_tree_last_page' );
}
if ( ! defined( 'WP_MEM_WORKSPACE_POSTS_BATCH_SIZE' ) ) {
	define( 'WP_MEM_WORKSPACE_POSTS_BATCH_SIZE', 250 );
}
if ( ! defined( 'WP_MEM_WORKSPACE_POSTS_MAX_BATCHES' ) ) {
	define( 'WP_MEM_WORKSPACE_POSTS_MAX_BATCHES', 20 );
}
if ( ! defined( 'WP_MEM_WORKSPACE_SHARED_IDS_LIMIT' ) ) {
	define( 'WP_MEM_WORKSPACE_SHARED_IDS_LIMIT', 500 );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_tree_register_routes' );
}

/**
 * Register wp-mem/v1 tree REST routes.
 */
function wp_mem_tree_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/tree',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_tree_rest_get',
			'permission_callback' => 'wp_mem_tree_rest_permission',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/tree/expanded',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_tree_rest_set_expanded',
			'permission_callback' => 'wp_mem_tree_rest_permission',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/tree/pin',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_tree_rest_set_pin',
			'permission_callback' => 'wp_mem_tree_rest_permission',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/tree/visit',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_tree_rest_record_visit',
			'permission_callback' => 'wp_mem_tree_rest_permission',
		)
	);
}

/**
 * Permission callback for authenticated workspace members.
 */
function wp_mem_tree_rest_permission(): bool|WP_Error {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to access workspace navigation.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Determine whether a page post is a database record rather than a workspace document.
 *
 * @param int $post_id Page post ID.
 */
function wp_mem_tree_is_record( int $post_id ): bool {
	$post_id = (int) $post_id;
	if ( $post_id <= 0 ) {
		return false;
	}
	if ( function_exists( 'wp_mem_permissions_record_db_id' ) ) {
		return wp_mem_permissions_record_db_id( $post_id ) !== 0;
	}
	if ( function_exists( 'get_post_type' ) && 'wp_mem_record' === get_post_type( $post_id ) ) {
		return true;
	}
	$db_id = (int) get_post_meta( $post_id, '_wp_mem_db', true );
	return $db_id > 0;
}

/**
 * Check whether the current user can edit a given page post.
 *
 * @param WP_Post $post    Page post object.
 * @param int     $user_id User ID.
 */
function wp_mem_tree_can_edit_page( mixed $post, int $user_id = 0 ): bool {
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}

	$user_id = $user_id > 0 ? (int) $user_id : get_current_user_id();
	if ( user_can( $user_id, 'edit_post', $post->ID ) ) {
		return true;
	}

	if ( function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $post->ID, 'edit', $user_id ) ) {
		return true;
	}

	return false;
}

/**
 * Check whether the current signed-in user is permitted to read a given page.
 *
 * Enforces real page post type, excludes trashed/internal statuses, handles
 * password-protected pages without leaking protected titles to unauthorized
 * readers, and integrates explicit #86 sharing grants when available.
 *
 * @param WP_Post|int $post    Page post object or ID.
 * @param int         $user_id Current user ID (defaults to get_current_user_id()).
 */
function wp_mem_tree_can_read_page( mixed $post, int $user_id = 0 ): bool {
	if ( is_numeric( $post ) ) {
		$post = get_post( (int) $post );
	}

	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}

	$user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}

	$allowed_statuses = array( 'publish', 'private', 'draft', 'pending', 'future' );
	if ( ! in_array( $post->post_status, $allowed_statuses, true ) ) {
		return false;
	}

	if ( wp_mem_tree_is_record( $post->ID ) ) {
		if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) {
			return false;
		}
	}

	$can_edit    = wp_mem_tree_can_edit_page( $post, $user_id );
	$is_author   = (int) $post->post_author === $user_id;
	$shared_read = function_exists( 'wp_mem_sharing_can' ) && (bool) wp_mem_sharing_can( $post->ID, 'read', $user_id );

	// Guard password-protected pages: require author, core edit capability, or unlocked password cookie.
	if ( ! empty( $post->post_password ) && ! user_can( $user_id, 'edit_post', $post->ID ) && ! $is_author ) {
		if ( $user_id !== get_current_user_id() || ! function_exists( 'post_password_required' ) || post_password_required( $post ) ) {
			return false;
		}
	}

	if ( 'publish' === $post->post_status ) {
		return user_can( $user_id, 'read_post', $post->ID ) || $shared_read;
	}

	if ( 'private' === $post->post_status ) {
		return user_can( $user_id, 'read_post', $post->ID ) || $can_edit || $shared_read;
	}

	// Draft, pending, and scheduled pages require edit capability or an explicit sharing grant.
	return $can_edit || $shared_read;
}

/**
 * Check whether a user can read a document or record in Favorites and Recent (#31, #32, #414).
 *
 * Reuses effective read decisions for ordinary pages/posts and enforces both record
 * and parent database permissions for database records.
 *
 * @param WP_Post|int $post    Candidate document or record post/ID.
 * @param int         $user_id User ID (defaults to get_current_user_id()).
 */
function wp_mem_tree_can_read_favorite( mixed $post, int $user_id = 0 ): bool {
	if ( is_numeric( $post ) ) {
		$post = get_post( (int) $post );
	}

	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}

	$user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}

	if ( ! wp_mem_tree_can_read_page( $post, $user_id ) ) {
		return false;
	}

	if ( wp_mem_tree_is_record( $post->ID ) ) {
		// wp_mem_tree_can_read_page() already verified access to the parent database.
		if ( function_exists( 'wp_mem_sharing_can' ) && ! wp_mem_sharing_can( $post->ID, 'read', $user_id ) ) {
			return false;
		}
		if ( $user_id === (int) get_current_user_id() && function_exists( 'wp_mem_databases_can_read_post' ) && ! wp_mem_databases_can_read_post( $post ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Check whether an owner's non-public page has active sharing grants to other people.
 *
 * @param WP_Post $post    Page post object.
 * @param int     $user_id Current user ID.
 */
function wp_mem_tree_page_has_other_grants( object $post, int $user_id ): bool {
	$is_shared = false;

	if ( function_exists( 'wp_mem_sharing_is_shared' ) ) {
		$is_shared = (bool) wp_mem_sharing_is_shared( $post->ID, (int) $user_id );
	} elseif ( function_exists( 'wp_mem_sharing_get_grants' ) ) {
		$now    = time();
		$grants = wp_mem_sharing_get_grants( $post->ID );
		if ( is_array( $grants ) ) {
			foreach ( $grants as $key => $grant ) {
				// Sharing retains revoked and expired grants for its history.
				if ( is_array( $grant ) && ( ! empty( $grant['revoked_at'] ) ||
					( ! empty( $grant['expires_at'] ) && (int) $grant['expires_at'] <= $now ) ) ) {
					continue;
				}
				$target_id = is_array( $grant ) && isset( $grant['userId'] )
					? (int) $grant['userId']
					: ( is_array( $grant ) && isset( $grant['user_id'] ) ? (int) $grant['user_id'] : (int) $key );
				if ( $target_id > 0 && $target_id !== (int) $user_id ) {
					$is_shared = true;
					break;
				}
			}
		}
		if ( ! $is_shared && function_exists( 'wp_mem_sharing_get_links' ) ) {
			$links = wp_mem_sharing_get_links( $post->ID );
			if ( is_array( $links ) ) {
				foreach ( $links as $link ) {
					if ( ! is_array( $link ) || ! empty( $link['revoked_at'] ) ) {
						continue;
					}
					if ( ! empty( $link['expires_at'] ) && (int) $link['expires_at'] <= $now ) {
						continue;
					}
					$level = isset( $link['level'] ) ? (string) $link['level'] : '';
					if ( '' !== $level && 'none' !== $level ) {
						$is_shared = true;
						break;
					}
				}
			}
		}
	} else {
		// Inspect common sharing grant meta keys defensively without assuming a single schema.
		foreach ( array( '_wp_mem_grants', '_wp_mem_shares', '_wp_mem_sharing_grants' ) as $meta_key ) {
			$raw = get_post_meta( $post->ID, $meta_key, true );
			if ( ! is_array( $raw ) || empty( $raw ) ) {
				continue;
			}
			foreach ( $raw as $key => $entry ) {
				if ( is_array( $entry ) ) {
					$target_id = 0;
					if ( isset( $entry['userId'] ) ) {
						$target_id = (int) $entry['userId'];
					} elseif ( isset( $entry['user_id'] ) ) {
						$target_id = (int) $entry['user_id'];
					} elseif ( is_numeric( $key ) ) {
						$target_id = (int) $key;
					}
					$level = isset( $entry['level'] ) ? (string) $entry['level'] : ( isset( $entry['role'] ) ? (string) $entry['role'] : 'read' );
					if ( '' !== $level && 'none' !== $level && $target_id > 0 && $target_id !== (int) $user_id ) {
						$is_shared = true;
						break 2;
					}
				} elseif ( is_string( $entry ) && '' !== $entry && 'none' !== $entry && is_numeric( $key ) && (int) $key !== (int) $user_id ) {
					$is_shared = true;
					break 2;
				}
			}
		}
	}

	/**
	 * Filter whether a non-published page should be classified as shared for a user.
	 *
	 * @param bool    $is_shared Whether the page is shared with others.
	 * @param WP_Post $post      Page post object.
	 * @param int     $user_id   Current user ID.
	 */
	return (bool) apply_filters( 'wp_mem_tree_is_page_shared', $is_shared, $post, (int) $user_id );
}

/**
 * Classify a readable page into the 'personal' or 'shared' sidebar section.
 *
 * Published pages and pages authored by someone else go under 'shared'.
 * Owner-only private/draft/pending/future pages go under 'personal' until shared.
 *
 * @param WP_Post   $post       Page post object.
 * @param int       $user_id    Current user ID.
 * @param bool|null $has_shares Active grants or links, when already checked for Recent.
 * @return string 'personal'|'shared'
 */
function wp_mem_tree_classify_section( object $post, int $user_id, ?bool $has_shares = null ): string {
	if ( 'publish' === $post->post_status || ( function_exists( 'wp_mem_is_internal_document' ) && wp_mem_is_internal_document( $post ) ) ) {
		return 'shared';
	}

	if ( (int) $post->post_author !== (int) $user_id ) {
		return 'shared';
	}

	if ( $has_shares ?? wp_mem_tree_page_has_other_grants( $post, $user_id ) ) {
		return 'shared';
	}

	return 'personal';
}

/**
 * Produce a clean plain-text page title without WordPress Private:/Protected: prefixes.
 *
 * @param WP_Post $post Page post object.
 */
function wp_mem_tree_page_title( object $post ): string {
	$raw = isset( $post->post_title ) ? (string) $post->post_title : '';
	if ( isset( $post->post_type ) && 'wp_mem_record' === $post->post_type ) {
		$title = function_exists( 'wp_mem_databases_sanitize_text_value' )
			? trim( wp_mem_databases_sanitize_text_value( $raw, false ) )
			: trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', str_replace( array( "\r\n", "\r", "\n" ), ' ', $raw ) ) );
	} else {
		$title = trim( wp_strip_all_tags( $raw ) );
	}
	if ( '' === $title ) {
		return __( 'Untitled', 'wp-mem' );
	}
	return $title;
}

/**
 * Return normalized candidate post IDs from a user's site-scoped shared-pages index.
 *
 * Used strictly to narrow SQL candidate queries; callers still re-verify object
 * access with wp_mem_tree_can_read_page() / wp_mem_sharing_can() on every result.
 * When more than $limit distinct positive IDs exist, sets $truncated to true so
 * callers can fall back to the bounded candidate scan instead of emitting an
 * incomplete SQL IN() clause.
 *
 * @param int      $user_id   WordPress user ID.
 * @param int|null $limit     Hard cap on distinct positive IDs (defaults to WP_MEM_WORKSPACE_SHARED_IDS_LIMIT).
 * @param bool     $truncated Optional output flag set to true when distinct positive IDs exceed $limit.
 * @return int[]
 */
function wp_mem_workspace_user_shared_ids( int $user_id, ?int $limit = null, bool &$truncated = false ): array {
	$truncated = false;
	$user_id   = (int) $user_id;
	if ( $user_id <= 0 || ! function_exists( 'get_user_option' ) ) {
		return array();
	}

	$raw = get_user_option( 'wp_mem_shared_pages', $user_id );
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$resolved_limit = null !== $limit
		? (int) $limit
		: ( defined( 'WP_MEM_WORKSPACE_SHARED_IDS_LIMIT' ) ? (int) WP_MEM_WORKSPACE_SHARED_IDS_LIMIT : 500 );
	if ( null === $limit && function_exists( 'apply_filters' ) ) {
		$resolved_limit = (int) apply_filters( 'wp_mem_workspace_shared_ids_limit', $resolved_limit, $user_id );
	}
	$resolved_limit = max( 1, $resolved_limit );

	$ids  = array();
	$seen = array();
	foreach ( $raw as $value ) {
		$id = (int) $value;
		if ( $id <= 0 || isset( $seen[ $id ] ) ) {
			continue;
		}
		if ( count( $ids ) >= $resolved_limit ) {
			$truncated = true;
			break;
		}
		$seen[ $id ] = true;
		$ids[]       = $id;
	}

	return $ids;
}

/**
 * Build a defensive SQL WHERE fragment narrowing workspace post scans to candidates
 * a viewer could potentially read (public, internal, authored, or explicitly shared).
 *
 * Returns an empty string for privileged editors/administrators who may read all
 * non-public statuses across the requested post types, when the shared-pages index
 * exceeds the SQL IN() cap (falling back to the bounded scan plus authoritative PHP
 * per-object checks), or when post types are outside the known workspace set.
 *
 * @param int                        $user_id    Viewer user ID (0 for logged-out).
 * @param mixed                      $post_types Requested post type(s).
 * @param array<string, string>|null $tables     Optional table names ('posts', 'postmeta') for tests.
 * @return string SQL fragment beginning with ' AND (...)' or empty string.
 */
function wp_mem_workspace_posts_visibility_where( int $user_id, mixed $post_types, mixed $tables = null ): string {
	$allowed_types = array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' );
	$raw_types     = is_array( $post_types ) ? $post_types : array( $post_types );
	$types         = array();
	foreach ( $raw_types as $pt ) {
		$pt = is_string( $pt ) ? trim( $pt ) : '';
		if ( '' === $pt ) {
			continue;
		}
		if ( ! in_array( $pt, $allowed_types, true ) ) {
			return '';
		}
		$types[ $pt ] = $pt;
	}
	if ( empty( $types ) ) {
		return '';
	}
	$types = array_values( $types );

	if ( function_exists( 'has_filter' ) && has_filter( 'wp_mem_user_can_read_page' ) ) {
		return '';
	}

	if ( is_array( $tables ) && ! empty( $tables['posts'] ) && ! empty( $tables['postmeta'] ) ) {
		$posts_table    = $tables['posts'];
		$postmeta_table = $tables['postmeta'];
	} elseif ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && ! empty( $GLOBALS['wpdb']->posts ) && ! empty( $GLOBALS['wpdb']->postmeta ) ) {
		$posts_table    = $GLOBALS['wpdb']->posts;
		$postmeta_table = $GLOBALS['wpdb']->postmeta;
	} else {
		return '';
	}

	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) {
		return " AND ({$posts_table}.post_status = 'publish' AND {$posts_table}.post_password = '')";
	}

	$is_scoped_guest = function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( $user_id );
	if ( $is_scoped_guest ) {
		$shared_truncated = false;
		$shared_ids       = wp_mem_workspace_user_shared_ids( $user_id, null, $shared_truncated );
		if ( $shared_truncated ) {
			return '';
		}
		$clauses = array( "{$posts_table}.post_author = {$user_id}" );
		if ( ! empty( $shared_ids ) ) {
			$id_list   = implode( ',', $shared_ids );
			$clauses[] = "{$posts_table}.ID IN ({$id_list})";
			if ( in_array( 'wp_mem_record', $types, true ) || in_array( 'page', $types, true ) ) {
				$str_ids   = "'" . implode( "','", $shared_ids ) . "'";
				$clauses[] = "({$posts_table}.post_status = 'publish' AND EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_dbm WHERE wp_mem_dbm.post_id = {$posts_table}.ID AND wp_mem_dbm.meta_key = '_wp_mem_db' AND wp_mem_dbm.meta_value IN ({$str_ids})))";
			}
		}
		return ' AND (' . implode( ' OR ', $clauses ) . ')';
	}

	if ( ! function_exists( 'user_can' ) ) {
		return '';
	}

	$page_read_private = user_can( $user_id, 'read_private_pages' );
	$page_edit_others  = user_can( $user_id, 'edit_others_pages' );
	$post_read_private = user_can( $user_id, 'read_private_posts' );
	$post_edit_others  = user_can( $user_id, 'edit_others_posts' );

	$all_unrestricted = true;
	$type_caps        = array();
	foreach ( $types as $pt ) {
		$can_read_private = 'post' === $pt ? $post_read_private : $page_read_private;
		$can_edit_others  = 'post' === $pt ? $post_edit_others : $page_edit_others;
		$type_caps[ $pt ] = array( $can_read_private, $can_edit_others );
		if ( ! $can_read_private || ! $can_edit_others ) {
			$all_unrestricted = false;
		}
	}
	if ( $all_unrestricted ) {
		return '';
	}

	$shared_truncated = false;
	$shared_ids       = wp_mem_workspace_user_shared_ids( $user_id, null, $shared_truncated );
	if ( $shared_truncated ) {
		return '';
	}
	$id_list        = ! empty( $shared_ids ) ? implode( ',', $shared_ids ) : '';
	$is_blog_member = ! function_exists( 'is_user_member_of_blog' ) || is_user_member_of_blog( $user_id );
	$internal_sql   = "EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_aud WHERE wp_mem_aud.post_id = {$posts_table}.ID AND wp_mem_aud.meta_key = '_wp_mem_audience' AND wp_mem_aud.meta_value = 'internal')";

	$parent_db_conds = array(
		"wp_mem_pdb.post_status = 'publish'",
		"wp_mem_pdb.post_author = {$user_id}",
	);
	if ( '' !== $id_list ) {
		$parent_db_conds[] = "wp_mem_pdb.ID IN ({$id_list})";
	}
	if ( $page_read_private ) {
		$parent_db_conds[] = "wp_mem_pdb.post_status = 'private'";
	}
	if ( $page_edit_others ) {
		$parent_db_conds[] = "wp_mem_pdb.post_status IN ('draft','pending','future')";
	}
	$readable_parent_db_sql = "EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_rdb INNER JOIN {$posts_table} wp_mem_pdb ON wp_mem_pdb.ID = (wp_mem_rdb.meta_value + 0) WHERE wp_mem_rdb.post_id = {$posts_table}.ID AND wp_mem_rdb.meta_key = '_wp_mem_db' AND wp_mem_pdb.post_type = 'wp_mem_db' AND wp_mem_pdb.post_status IN ('publish','private','draft','pending','future') AND (" . implode( ' OR ', $parent_db_conds ) . '))';
	$not_legacy_record_sql  = "NOT EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_rdb0 WHERE wp_mem_rdb0.post_id = {$posts_table}.ID AND wp_mem_rdb0.meta_key = '_wp_mem_db' AND (wp_mem_rdb0.meta_value + 0) > 0)";

	$per_type_clauses = array();
	foreach ( $types as $pt ) {
		list( $can_read_private, $can_edit_others ) = $type_caps[ $pt ];
		if ( $can_read_private && $can_edit_others ) {
			$per_type_clauses[] = "{$posts_table}.post_type = '{$pt}'";
			continue;
		}
		if ( 'page' === $pt ) {
			$sub = array(
				"({$posts_table}.post_status = 'publish' AND ({$not_legacy_record_sql} OR {$readable_parent_db_sql}))",
				"{$posts_table}.post_author = {$user_id}",
			);
		} else {
			$sub = array(
				"{$posts_table}.post_status = 'publish'",
				"{$posts_table}.post_author = {$user_id}",
			);
		}
		if ( '' !== $id_list ) {
			$sub[] = "{$posts_table}.ID IN ({$id_list})";
		}
		if ( $can_read_private ) {
			$sub[] = "{$posts_table}.post_status = 'private'";
		} elseif ( $is_blog_member && in_array( $pt, array( 'page', 'post' ), true ) ) {
			$sub[] = "({$posts_table}.post_status = 'private' AND {$internal_sql})";
		}
		if ( $can_edit_others ) {
			$sub[] = "{$posts_table}.post_status IN ('draft','pending','future')";
		}
		$type_cond = '(' . implode( ' OR ', $sub ) . ')';
		if ( 'wp_mem_record' === $pt ) {
			$type_cond = "({$readable_parent_db_sql} AND {$type_cond})";
		}
		if ( 1 === count( $types ) ) {
			return ' AND ' . $type_cond;
		}
		$per_type_clauses[] = "({$posts_table}.post_type = '{$pt}' AND {$type_cond})";
	}

	return ' AND (' . implode( ' OR ', $per_type_clauses ) . ')';
}

/**
 * Fetch a single batch of workspace posts with an optional scoped posts_where clause.
 *
 * The filter is always removed before returning so it never leaks across generator yields.
 *
 * @param array<string, mixed> $args        get_posts() arguments.
 * @param string               $extra_where Optional SQL WHERE fragment.
 * @return array<int, int|WP_Post>
 */
function wp_mem_workspace_posts_fetch_batch( array $args, string $extra_where = '' ): array {
	if ( '' === $extra_where || ! function_exists( 'add_filter' ) || ! function_exists( 'remove_filter' ) ) {
		return get_posts( $args );
	}

	$args['suppress_filters']    = false;
	$args['wp_mem_scoped_batch'] = true;

	$where_filter = static function ( $where, mixed $query = null ) use ( $extra_where ) {
		if ( class_exists( 'WP_Query' ) && $query instanceof WP_Query && ! $query->get( 'wp_mem_scoped_batch' ) ) {
			return $where;
		}
		return $where . $extra_where;
	};

	add_filter( 'posts_where', $where_filter, 10, 2 );
	try {
		return get_posts( $args );
	} finally {
		remove_filter( 'posts_where', $where_filter, 10 );
	}
}

/**
 * Iterate workspace posts in bounded, deterministic batches, narrowing SQL to
 * candidates a low-privilege user may read before PHP re-verifies each object.
 *
 * @param array<string, mixed> $args    get_posts() arguments.
 * @param array<string, mixed> $options Optional scan controls (batch_size, max_batches, max_rows, user_id, scope_for_user, extra_where, state).
 * @return Generator<int, int|WP_Post>
 */
function wp_mem_workspace_posts( array $args, array $options = array() ) {
	$default_batch_size  = defined( 'WP_MEM_WORKSPACE_POSTS_BATCH_SIZE' ) ? (int) WP_MEM_WORKSPACE_POSTS_BATCH_SIZE : 250;
	$default_max_batches = defined( 'WP_MEM_WORKSPACE_POSTS_MAX_BATCHES' ) ? (int) WP_MEM_WORKSPACE_POSTS_MAX_BATCHES : 20;

	$batch_size  = isset( $options['batch_size'] ) ? (int) $options['batch_size'] : $default_batch_size;
	$max_batches = isset( $options['max_batches'] ) ? (int) $options['max_batches'] : $default_max_batches;

	if ( function_exists( 'apply_filters' ) ) {
		$batch_size  = (int) apply_filters( 'wp_mem_workspace_posts_batch_size', $batch_size, $args, $options );
		$max_batches = (int) apply_filters( 'wp_mem_workspace_posts_max_batches', $max_batches, $args, $options );
	}

	$batch_size  = max( 1, min( 500, $batch_size ) );
	$max_batches = max( 1, $max_batches );
	$max_rows    = isset( $options['max_rows'] )
		? min( max( 1, (int) $options['max_rows'] ), $batch_size * $max_batches )
		: ( $batch_size * $max_batches );

	// Keep posts_per_page constant across pages so WP_Query OFFSET math stays exact.
	if ( $max_rows < $batch_size ) {
		$batch_size = $max_rows;
	}

	$scope_for_user = ! array_key_exists( 'scope_for_user', $options ) || (bool) $options['scope_for_user'];
	$user_id        = array_key_exists( 'user_id', $options ) && null !== $options['user_id']
		? (int) $options['user_id']
		: ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );

	$extra_where = '';
	if ( $scope_for_user ) {
		$extra_where .= wp_mem_workspace_posts_visibility_where( $user_id, $args['post_type'] ?? array( 'page' ) );
	}
	if ( ! empty( $options['extra_where'] ) && is_string( $options['extra_where'] ) ) {
		$extra_where .= $options['extra_where'];
	}

	$state = ( isset( $options['state'] ) && is_object( $options['state'] ) ) ? $options['state'] : null;
	if ( $state ) {
		$state->batches   = 0;
		$state->scanned   = 0;
		$state->truncated = false;
	}

	$scanned = 0;

	for ( $page = 1; $page <= $max_batches; $page++ ) {
		$remaining  = $max_rows - $scanned;
		$final_step = ( $page === $max_batches ) || ( $remaining <= $batch_size );
		$sentinel   = $final_step && null !== $state;

		$batch_args = $args;
		if ( $final_step ) {
			unset( $batch_args['paged'] );
			$batch_args['offset']         = $scanned;
			$batch_args['posts_per_page'] = $sentinel ? ( $remaining + 1 ) : $remaining;
		} else {
			unset( $batch_args['offset'] );
			$batch_args['paged']          = $page;
			$batch_args['posts_per_page'] = $batch_size;
		}

		$posts = wp_mem_workspace_posts_fetch_batch( $batch_args, $extra_where );
		if ( ! is_array( $posts ) ) {
			return;
		}

		$count = count( $posts );
		if ( $state ) {
			++$state->batches;
		}

		if ( $final_step ) {
			if ( $count > $remaining ) {
				$slice    = array_slice( $posts, 0, $remaining );
				$scanned += count( $slice );
				if ( $state ) {
					$state->scanned   = $scanned;
					$state->truncated = true;
				}
				yield from $slice;
				return;
			}
			$scanned += $count;
			if ( $state ) {
				$state->scanned   = $scanned;
				$state->truncated = false;
			}
			yield from $posts;
			return;
		}

		$scanned += $count;
		if ( $state ) {
			$state->scanned = $scanned;
		}

		yield from $posts;

		if ( $count < $batch_size ) {
			return;
		}
	}
}

/**
 * Load all accessible pages for the current user, separated into readable lookup and tree documents.
 *
 * @param int $user_id Current user ID.
 * @return array{readable: array<int, WP_Post>, documents: WP_Post[], document_ids: array<int, bool>}
 */
function wp_mem_tree_query_accessible_pages( int $user_id ): array {
	$candidates = wp_mem_workspace_posts(
		array(
			'post_type'              => array( 'page', 'post' ),
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'orderby'                => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
				'ID'         => 'ASC',
			),
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => true,
			'suppress_filters'       => false,
		),
		array(
			'user_id' => (int) $user_id,
		)
	);

	$readable     = array();
	$documents    = array();
	$document_ids = array();

	foreach ( $candidates as $post ) {
		if ( ! wp_mem_tree_can_read_page( $post, $user_id ) ) {
			continue;
		}

		$id              = (int) $post->ID;
		$readable[ $id ] = $post;

		if ( ! wp_mem_tree_is_record( $id ) ) {
			$documents[] = $post;
			if ( 'page' === $post->post_type ) {
				$document_ids[ $id ] = true;
			}
		}
	}

	return array(
		'readable'     => $readable,
		'documents'    => $documents,
		'document_ids' => $document_ids,
	);
}

/**
 * Normalize a list of positive integer page IDs, removing duplicates while preserving order.
 *
 * @param mixed $raw   Raw list.
 * @param int   $limit Maximum entries.
 * @return int[]
 */
function wp_mem_tree_normalize_id_list( mixed $raw, int $limit = 500 ): array {
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$out  = array();
	$seen = array();

	foreach ( $raw as $value ) {
		$id = (int) $value;
		if ( $id <= 0 || isset( $seen[ $id ] ) ) {
			continue;
		}
		$seen[ $id ] = true;
		$out[]       = $id;
		if ( count( $out ) >= $limit ) {
			break;
		}
	}

	return $out;
}

/**
 * Explain role-based WordPress access next to the Personal sidebar section (#30).
 */
function wp_mem_tree_personal_section_note(): string {
	return __( 'Unshared drafts and private items. Site Administrators and Editors can still access them through their WordPress role.', 'wp-mem' );
}

/**
 * Normalize stored recent visit records into newest-first, duplicate-free entries.
 *
 * Stored recents are ordered most-recent-first so equal timestamps preserve the
 * latest visit order rather than falling back to page ID order (#32).
 *
 * @param mixed $raw   Raw user option value.
 * @param int   $limit Maximum entries.
 * @return array<int, array{id: int, visitedAt: int}>
 */
function wp_mem_tree_normalize_recents( mixed $raw, int $limit = 15 ): array {
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$by_id = array();
	$order = 0;
	foreach ( $raw as $entry ) {
		if ( is_array( $entry ) ) {
			$id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;
			$ts = isset( $entry['visitedAt'] ) ? (int) $entry['visitedAt'] : 0;
		} else {
			$id = (int) $entry;
			$ts = 0;
		}

		if ( $id <= 0 ) {
			continue;
		}

		if ( ! isset( $by_id[ $id ] ) || $ts > $by_id[ $id ]['visitedAt'] ) {
			$by_id[ $id ] = array(
				'id'        => $id,
				'visitedAt' => $ts,
				'_order'    => $order,
			);
		}
		++$order;
	}

	$list = array_values( $by_id );
	usort(
		$list,
		static function ( $a, $b ) {
			if ( $b['visitedAt'] !== $a['visitedAt'] ) {
				return $b['visitedAt'] <=> $a['visitedAt'];
			}
			return $a['_order'] <=> $b['_order'];
		}
	);

	$trimmed = array_slice( $list, 0, $limit );
	foreach ( $trimmed as &$item ) {
		unset( $item['_order'] );
	}
	unset( $item );

	return $trimmed;
}

/**
 * Record a page visit at the front of the deduplicated recent history (#32).
 *
 * Shared pure helper used by both REST and MCP visits so equal timestamps
 * always keep the most recent visit first.
 *
 * @param mixed $stored  Existing stored recent entries.
 * @param int   $page_id Visited page ID.
 * @param int   $now     Optional Unix timestamp (defaults to time()).
 * @param int   $limit   Maximum entries.
 * @return array<int, array{id: int, visitedAt: int}>
 */
function wp_mem_tree_record_visit_entries( mixed $stored, int $page_id, int $now = 0, int $limit = 15 ): array {
	$page_id = (int) $page_id;
	$now     = $now > 0 ? (int) $now : time();
	$current = wp_mem_tree_normalize_recents( $stored, $limit );

	if ( $page_id <= 0 ) {
		return $current;
	}

	$updated = array(
		array(
			'id'        => $page_id,
			'visitedAt' => $now,
		),
	);

	foreach ( $current as $entry ) {
		if ( (int) $entry['id'] === $page_id ) {
			continue;
		}
		$updated[] = $entry;
	}

	return wp_mem_tree_normalize_recents( $updated, $limit );
}

/**
 * Filter an ID list to only those present in an allowed lookup map.
 *
 * @param int[]            $ids     Ordered page IDs.
 * @param array<int,mixed> $allowed Lookup map keyed by permitted page ID.
 * @return int[]
 */
function wp_mem_tree_filter_permitted_ids( array $ids, array $allowed ): array {
	$out  = array();
	$seen = array();

	foreach ( $ids as $id ) {
		$id = (int) $id;
		if ( $id <= 0 || isset( $seen[ $id ] ) || ! isset( $allowed[ $id ] ) ) {
			continue;
		}
		$seen[ $id ] = true;
		$out[]       = $id;
	}

	return $out;
}

/**
 * Whether a readable workspace document is a draft with no visible body content (#453, #456).
 *
 * Reuses the permission-filtered search emptiness check from #446 so Home, Recent,
 * Search and WordPress.com MCP agree on empty, media-only, non-draft and restricted media cases.
 *
 * @param WP_Post|object $post    Readable post object.
 * @param int            $user_id Current viewer user ID.
 */
function wp_mem_tree_is_empty_draft( mixed $post, int $user_id = 0 ): bool {
	if ( ! is_object( $post ) || 'draft' !== (string) ( $post->post_status ?? '' ) ) {
		return false;
	}

	$post_type = (string) ( $post->post_type ?? '' );
	if ( ! in_array( $post_type, array( 'page', 'post' ), true ) ) {
		return false;
	}

	$post_id = isset( $post->ID ) ? (int) $post->ID : 0;
	if ( $post_id > 0 && ( function_exists( 'wp_mem_permissions_record_db_id' ) || function_exists( 'get_post_meta' ) ) && wp_mem_tree_is_record( $post_id ) ) {
		return false;
	}

	if ( ! function_exists( 'wp_mem_commands_is_empty_draft' ) ) {
		return false;
	}

	$raw_body = isset( $post->post_content ) ? (string) $post->post_content : '';
	if ( function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' ) ) {
		$raw_body = wp_mem_permissions_filter_blocks_for_viewer(
			$raw_body,
			(int) $user_id,
			$post instanceof WP_Post ? $post : null
		);
	}

	return wp_mem_commands_is_empty_draft( (string) $post->post_status, $raw_body );
}

/**
 * Resolve a sidebar item even when it is a record outside the page hierarchy.
 *
 * @param int                 $id             Document or record ID.
 * @param int                 $user_id        Current user ID.
 * @param array<int, WP_Post> $known_readable Preloaded readable pages and posts keyed by ID.
 */
function wp_mem_tree_readable_item( int $id, int $user_id, array $known_readable = array() ): ?WP_Post {
	if ( $id <= 0 ) {
		return null;
	}
	if ( isset( $known_readable[ $id ] ) && $known_readable[ $id ] instanceof WP_Post && ! wp_mem_tree_is_record( $id ) ) {
		return $known_readable[ $id ];
	}
	$post = get_post( $id );
	return wp_mem_tree_can_read_favorite( $post, $user_id ) ? $post : null;
}

/**
 * Check only the saved visits and last opened document, independently of pins.
 *
 * @param array<int, array{id: int, visitedAt: int}> $recents        Normalized recents.
 * @param int                                        $last_page_id   Last opened document ID.
 * @param int                                        $user_id        Current user ID.
 * @param array<int, WP_Post>                        $known_readable Preloaded readable pages and posts keyed by ID.
 * @return array<int, WP_Post>
 */
function wp_mem_tree_readable_recent_posts( array $recents, int $last_page_id, int $user_id, array $known_readable = array() ): array {
	$ids      = array_column( $recents, 'id' );
	$ids[]    = $last_page_id;
	$readable = array();
	foreach ( array_unique( $ids ) as $id ) {
		$post = wp_mem_tree_readable_item( (int) $id, $user_id, $known_readable );
		if ( $post ) {
			$readable[ $id ] = $post;
		}
	}
	return $readable;
}

/**
 * Reconcile recents against accessible posts and build hydrated response items.
 *
 * @param array<int, array{id: int, visitedAt: int}> $recents  Normalized recents.
 * @param array<int, WP_Post>                        $readable Accessible posts keyed by ID.
 * @param int                                        $user_id  Current user ID.
 * @return array{stored: array<int, array{id: int, visitedAt: int}>, items: array<int, array<string, mixed>>}
 */
function wp_mem_tree_resolve_recents( array $recents, array $readable, int $user_id ): array {
	$stored = array();
	$items  = array();

	foreach ( $recents as $entry ) {
		$id = (int) $entry['id'];
		if ( ! isset( $readable[ $id ] ) ) {
			continue;
		}

		$post       = $readable[ $id ];
		$has_shares = wp_mem_tree_page_has_other_grants( $post, (int) $post->post_author );
		$stored[]   = array(
			'id'        => $id,
			'visitedAt' => (int) $entry['visitedAt'],
		);
		$item       = array(
			'id'           => $id,
			'postType'     => $post->post_type,
			'title'        => wp_mem_tree_page_title( $post ),
			'status'       => (string) $post->post_status,
			'section'      => wp_mem_tree_classify_section( $post, $user_id, $has_shares ),
			'hasShares'    => $has_shares,
			'isEmptyDraft' => wp_mem_tree_is_empty_draft( $post, $user_id ),
			'protected'    => ! empty( $post->post_password ),
			'visitedAt'    => (int) $entry['visitedAt'],
		);
		if ( function_exists( 'wp_mem_document_visibility' ) && in_array( $post->post_type, array( 'page', 'post' ), true ) && ! wp_mem_permissions_record_db_id( $post ) ) {
			$item['visibility'] = wp_mem_document_visibility( $post );
		}
		$items[] = $item;
	}

	return array(
		'stored' => $stored,
		'items'  => $items,
	);
}

/**
 * Reconcile ordered, duplicate-free favorite IDs independently from the page tree (#31, #414).
 *
 * Accepts a resolver callback returning either a readable post/entry or null so both
 * WordPress requests and isolated unit tests share the exact same ordering, deduplication,
 * and revocation-pruning behavior.
 *
 * @param mixed    $raw_pins     Stored pin IDs.
 * @param callable $resolve_post Callback receiving (int $id) and returning a readable item or null.
 * @param int      $limit        Maximum entries to retain.
 * @return array{pins: int[], resolved: array<int, mixed>}
 */
function wp_mem_tree_reconcile_pins( mixed $raw_pins, callable $resolve_post, int $limit = 100 ): array {
	if ( ! is_array( $raw_pins ) ) {
		return array(
			'pins'     => array(),
			'resolved' => array(),
		);
	}

	$pins     = array();
	$resolved = array();
	$seen     = array();

	foreach ( $raw_pins as $value ) {
		$id = (int) $value;
		if ( $id <= 0 || isset( $seen[ $id ] ) ) {
			continue;
		}
		$seen[ $id ] = true;
		$item        = $resolve_post( $id );
		if ( null === $item || false === $item ) {
			continue;
		}
		$pins[]          = $id;
		$resolved[ $id ] = $item;
		if ( count( $pins ) >= $limit ) {
			break;
		}
	}

	return array(
		'pins'     => $pins,
		'resolved' => $resolved,
	);
}

/**
 * Resolve a user's stored favorite IDs independently from the ordinary page hierarchy (#31, #414).
 *
 * Reuses preloaded ordinary documents when available and evaluates database records
 * against both record and parent database read permissions while keeping records
 * out of the page tree.
 *
 * @param mixed               $raw_pins       Stored pin IDs.
 * @param int                 $user_id        User ID.
 * @param array<int, WP_Post> $known_readable Optional preloaded readable non-record posts keyed by ID.
 * @return array{pins: int[], pinItems: array<int, array<string, mixed>>}
 */
function wp_mem_tree_resolve_pins_for_user( mixed $raw_pins, int $user_id, array $known_readable = array() ): array {
	$reconciled = wp_mem_tree_reconcile_pins(
		$raw_pins,
		static function ( $id ) use ( $user_id, $known_readable ) {
			return wp_mem_tree_readable_item( $id, $user_id, $known_readable );
		},
		100
	);

	return array(
		'pins'     => $reconciled['pins'],
		'pinItems' => wp_mem_tree_resolve_pin_items( $reconciled['pins'], $reconciled['resolved'], $user_id ),
	);
}

/**
 * Build hydrated pin items in pinned order from accessible posts.
 *
 * @param int[]               $pins     Permitted pin IDs.
 * @param array<int, WP_Post> $readable Accessible posts keyed by ID.
 * @param int                 $user_id  Current user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_tree_resolve_pin_items( array $pins, array $readable, int $user_id ): array {
	$items = array();
	foreach ( $pins as $id ) {
		if ( ! isset( $readable[ $id ] ) ) {
			continue;
		}
		$post    = $readable[ $id ];
		$items[] = array(
			'id'        => (int) $id,
			'postType'  => $post->post_type,
			'title'     => wp_mem_tree_page_title( $post ),
			'status'    => (string) $post->post_status,
			'section'   => wp_mem_tree_classify_section( $post, $user_id ),
			'protected' => ! empty( $post->post_password ),
		);
	}
	return $items;
}

/**
 * Break any circular parent chain among visible documents and drop inaccessible parent references.
 *
 * @param WP_Post[]       $documents    Accessible document posts.
 * @param array<int,bool> $document_ids Accessible page IDs eligible as parents.
 * @param int             $user_id      Current user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_tree_serialize_pages( array $documents, array $document_ids, int $user_id ): array {
	$parent_map = array();
	foreach ( $documents as $post ) {
		$id        = (int) $post->ID;
		$parent_id = 'page' === $post->post_type ? (int) $post->post_parent : 0;
		if ( $parent_id === $id || ! isset( $document_ids[ $parent_id ] ) ) {
			$parent_id = 0;
		}
		$parent_map[ $id ] = $parent_id;
	}

	$serialized = array();
	foreach ( $documents as $post ) {
		$id        = (int) $post->ID;
		$parent_id = $parent_map[ $id ];

		// Guard against parent cycles in corrupted data.
		$cursor  = $parent_id;
		$visited = array( $id => true );
		while ( $cursor > 0 ) {
			if ( isset( $visited[ $cursor ] ) ) {
				$parent_id = 0;
				break;
			}
			$visited[ $cursor ] = true;
			$cursor             = isset( $parent_map[ $cursor ] ) ? $parent_map[ $cursor ] : 0;
		}

		$serialized[] = array(
			'id'           => $id,
			'postType'     => $post->post_type,
			'title'        => wp_mem_tree_page_title( $post ),
			'parent'       => $parent_id,
			'status'       => (string) $post->post_status,
			'section'      => wp_mem_tree_classify_section( $post, $user_id ),
			'canEdit'      => wp_mem_tree_can_edit_page( $post, $user_id ),
			'isEmptyDraft' => wp_mem_tree_is_empty_draft( $post, $user_id ),
			'protected'    => ! empty( $post->post_password ),
			'menuOrder'    => (int) $post->menu_order,
		);
	}

	return $serialized;
}

/**
 * Determine whether a readable page has non-empty authored body content visible to the viewer.
 *
 * Reuses viewer block filtering and the empty-body check from #446 so restricted embeds
 * or empty editor paragraphs never make a blank page look like an authored handbook home.
 *
 * @param WP_Post|object $post    Readable page post.
 * @param int            $user_id Viewer user ID.
 */
function wp_mem_tree_page_has_visible_content( mixed $post, int $user_id = 0 ): bool {
	if ( ! is_object( $post ) ) {
		return false;
	}

	$raw_body = isset( $post->post_content ) ? (string) $post->post_content : '';
	if ( function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' ) ) {
		$raw_body = wp_mem_permissions_filter_blocks_for_viewer(
			$raw_body,
			(int) $user_id,
			$post instanceof WP_Post ? $post : null
		);
	}

	if ( function_exists( 'wp_mem_commands_is_empty_draft' ) ) {
		return ! wp_mem_commands_is_empty_draft( 'draft', $raw_body );
	}

	$body = preg_replace( '~<!--\s*/?wp:paragraph\b.*?-->|</?(?:p|br)\b[^>]*>~is', '', $raw_body );
	return null === $body
		|| 1 !== preg_match( '/^[\s\x{200B}\x{FEFF}]*$/u', html_entity_decode( $body, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * Deduplicate and normalize wiki home destination entries while preserving order.
 *
 * Pure helper safe for isolated CLI unit testing.
 *
 * @param array<int, array<string, mixed>> $candidates Raw home entries.
 * @return array<int, array{id: int, title: string, kind: string, route: array{view: string, id: int}}>
 */
function wp_mem_tree_normalize_wiki_homes( array $candidates ): array {
	$normalized = array();
	$seen       = array();

	foreach ( $candidates as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;
		if ( $id <= 0 || isset( $seen[ $id ] ) ) {
			continue;
		}
		$seen[ $id ] = true;
		$title       = isset( $entry['title'] ) ? trim( (string) $entry['title'] ) : '';
		if ( '' === $title ) {
			$title = function_exists( '__' ) ? __( 'Untitled', 'wp-mem' ) : 'Untitled';
		}
		$kind  = ( 'legacy' === (string) ( $entry['kind'] ?? '' ) ) ? 'legacy' : 'home';
		$route = 'legacy' === $kind
			? array(
				'view' => 'wiki',
				'id'   => 0,
			)
			: array(
				'view' => 'read',
				'id'   => $id,
			);

		$normalized[] = array(
			'id'    => $id,
			'title' => $title,
			'kind'  => $kind,
			'route' => $route,
		);
	}

	return $normalized;
}

/**
 * Turn the viewer's readable homes into shortcuts. A handbook opens its
 * authored page. A curated root opens the index and needs a listed page.
 *
 * @param int            $user_id   Viewer ID (defaults to the current user).
 * @param WP_Post[]|null $documents Optional preloaded tree or index pages.
 * @param array[]|null   $homes     Optional readable homes from the same viewer's wiki index.
 * @return array<int, array{id: int, title: string, kind: string, route: array{view: string, id: int}}>
 */
function wp_mem_tree_resolve_wiki_homes( int $user_id = 0, ?array $documents = null, ?array $homes = null ): array {
	$user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
	if ( $user_id <= 0 || ! class_exists( 'WP_Mem_Feature_38_Wiki' ) || ! user_can( $user_id, 'read' ) ) {
		return array();
	}

	$homes      = $homes ?? WP_Mem_Feature_38_Wiki::get_readable_homes( $user_id );
	$candidates = array();
	$needs_page = array();
	foreach ( $homes as $home ) {
		$id   = (int) $home['id'];
		$post = get_post( $id );
		if ( ! wp_mem_tree_can_read_page( $post, $user_id ) ) {
			continue;
		}
		$explicit          = WP_Mem_Feature_38_Wiki::is_explicit_home( $post );
		$home['kind']      = $explicit ? 'home' : 'legacy';
		$candidates[ $id ] = $home;
		if ( ! $explicit || ! wp_mem_tree_page_has_visible_content( $post, $user_id ) ) {
			$needs_page[ $id ] = true;
		}
	}

	// Scan readable pages once instead of building a full index for every
	// blank home. Use the same nearest-home and valid-section rules as Home.
	if ( $needs_page ) {
		$documents = $documents ?? wp_mem_tree_query_accessible_pages( $user_id )['documents'];
		foreach ( $documents as $page ) {
			if ( 'page' !== $page->post_type || ! $page->post_parent ) {
				continue;
			}
			$home_id = WP_Mem_Feature_38_Wiki::get_owning_wiki_home_id( $page->ID );
			if ( ! isset( $needs_page[ $home_id ] ) || ! wp_mem_tree_can_read_page( $page, $user_id ) || ! WP_Mem_Feature_38_Wiki::can_read_page( $page, $user_id ) ) {
				continue;
			}
			if ( 'legacy' === $candidates[ $home_id ]['kind'] && null === WP_Mem_Feature_38_Wiki::resolve_page_section_for_home( $page->ID, $home_id ) ) {
				continue;
			}

			unset( $needs_page[ $home_id ] );
			if ( ! $needs_page ) {
				break;
			}
		}
	}

	return wp_mem_tree_normalize_wiki_homes( array_diff_key( $candidates, $needs_page ) );
}

/**
 * GET /wp-mem/v1/tree — return accessible pages and reconciled per-user navigation state.
 */
function wp_mem_tree_rest_get(): WP_REST_Response {
	$user_id = (int) get_current_user_id();
	$data    = wp_mem_tree_query_accessible_pages( $user_id );

	$readable     = $data['readable'];
	$documents    = $data['documents'];
	$document_ids = $data['document_ids'];

	$raw_expanded = wp_mem_tree_normalize_id_list( get_user_option( WP_MEM_TREE_OPT_EXPANDED, $user_id ), 500 );
	$expanded     = wp_mem_tree_filter_permitted_ids( $raw_expanded, $document_ids );
	if ( $expanded !== $raw_expanded ) {
		update_user_option( $user_id, WP_MEM_TREE_OPT_EXPANDED, $expanded, false );
	}

	$stored_pins   = get_user_option( WP_MEM_TREE_OPT_PINS, $user_id );
	$raw_pins      = wp_mem_tree_normalize_id_list( $stored_pins, 100 );
	$resolved_pins = wp_mem_tree_resolve_pins_for_user( $stored_pins, $user_id, $readable );
	$pins          = $resolved_pins['pins'];
	if ( ( is_array( $stored_pins ) && $pins !== $stored_pins ) || $pins !== $raw_pins ) {
		update_user_option( $user_id, WP_MEM_TREE_OPT_PINS, $pins, false );
	}

	$raw_recents   = wp_mem_tree_normalize_recents( get_user_option( WP_MEM_TREE_OPT_RECENTS, $user_id ), 15 );
	$raw_last_page = (int) get_user_option( WP_MEM_TREE_OPT_LAST_PAGE, $user_id );
	$recent_posts  = wp_mem_tree_readable_recent_posts( $raw_recents, $raw_last_page, $user_id, $readable );
	$resolved      = wp_mem_tree_resolve_recents( $raw_recents, $recent_posts, $user_id );
	if ( $resolved['stored'] !== $raw_recents ) {
		update_user_option( $user_id, WP_MEM_TREE_OPT_RECENTS, $resolved['stored'], false );
	}

	$last_page_id = isset( $recent_posts[ $raw_last_page ] ) ? $raw_last_page : 0;
	if ( $last_page_id !== $raw_last_page ) {
		update_user_option( $user_id, WP_MEM_TREE_OPT_LAST_PAGE, $last_page_id, false );
	}

	return rest_ensure_response(
		array(
			'pages'        => wp_mem_tree_serialize_pages( $documents, $document_ids, $user_id ),
			'expanded'     => $expanded,
			'pins'         => $pins,
			'pinItems'     => $resolved_pins['pinItems'],
			'recents'      => $resolved['items'],
			'lastPageId'   => $last_page_id,
			'wikiHomes'    => wp_mem_tree_resolve_wiki_homes( $user_id, $documents ),
			'sectionNotes' => array(
				'personal' => wp_mem_tree_personal_section_note(),
			),
		)
	);
}

/**
 * POST /wp-mem/v1/tree/expanded — save expanded branch IDs for the current user and site.
 *
 * Accepts either `{ "expanded": [1, 2] }` or `{ "pageId": 1, "expanded": true|false }`.
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_tree_rest_set_expanded( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$user_id = (int) get_current_user_id();
	$params  = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}

	if ( isset( $params['pageId'] ) ) {
		$page_id = (int) $params['pageId'];
		if ( $page_id <= 0 || 'page' !== get_post_type( $page_id ) || ! wp_mem_tree_can_read_page( $page_id, $user_id ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You do not have access to this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		$current = wp_mem_tree_normalize_id_list( get_user_option( WP_MEM_TREE_OPT_EXPANDED, $user_id ), 500 );
		$is_open = isset( $params['expanded'] ) ? (bool) $params['expanded'] : ! in_array( $page_id, $current, true );

		$next = array();
		foreach ( $current as $id ) {
			if ( $id !== $page_id && 'page' === get_post_type( $id ) && wp_mem_tree_can_read_page( $id, $user_id ) ) {
				$next[] = $id;
			}
		}
		if ( $is_open ) {
			$next[] = $page_id;
		}
		$next = wp_mem_tree_normalize_id_list( $next, 500 );
	} else {
		$requested = isset( $params['expanded'] ) ? wp_mem_tree_normalize_id_list( $params['expanded'], 500 ) : array();
		$next      = array();
		foreach ( $requested as $id ) {
			if ( 'page' === get_post_type( $id ) && wp_mem_tree_can_read_page( $id, $user_id ) && ! wp_mem_tree_is_record( $id ) ) {
				$next[] = $id;
			}
		}
	}

	update_user_option( $user_id, WP_MEM_TREE_OPT_EXPANDED, $next, false );

	return rest_ensure_response(
		array(
			'expanded' => $next,
		)
	);
}

/**
 * POST /wp-mem/v1/tree/pin — pin or unpin a favorite page for the current user and site.
 *
 * Rejects pinning inaccessible pages without modifying saved favorites.
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_tree_rest_set_pin( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$user_id = (int) get_current_user_id();
	$params  = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}

	$page_id = isset( $params['pageId'] ) ? (int) $params['pageId'] : 0;
	if ( $page_id <= 0 ) {
		return new WP_Error(
			'wp_mem_invalid_page',
			__( 'A valid page ID is required.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$stored    = wp_mem_tree_normalize_id_list( get_user_option( WP_MEM_TREE_OPT_PINS, $user_id ), 100 );
	$is_pinned = in_array( $page_id, $stored, true );
	$want_pin  = array_key_exists( 'pinned', $params ) ? (bool) $params['pinned'] : ! $is_pinned;

	if ( $want_pin && ! wp_mem_tree_can_read_favorite( $page_id, $user_id ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You do not have permission to pin this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$candidate_pins = $stored;
	if ( ! $want_pin ) {
		$candidate_pins = array_values(
			array_filter(
				$candidate_pins,
				static fn( $id ) => (int) $id !== $page_id
			)
		);
	} elseif ( ! in_array( $page_id, $candidate_pins, true ) ) {
		$candidate_pins[] = $page_id;
	}

	$resolved_pins = wp_mem_tree_resolve_pins_for_user( $candidate_pins, $user_id );
	update_user_option( $user_id, WP_MEM_TREE_OPT_PINS, $resolved_pins['pins'], false );

	return rest_ensure_response(
		array(
			'pins'     => $resolved_pins['pins'],
			'pinItems' => $resolved_pins['pinItems'],
		)
	);
}

/**
 * POST /wp-mem/v1/tree/visit — record a page visit in personal recents and last selection.
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_tree_rest_record_visit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$user_id = (int) get_current_user_id();
	$params  = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}

	$page_id = isset( $params['pageId'] ) ? (int) $params['pageId'] : 0;
	if ( $page_id <= 0 || ! wp_mem_tree_can_read_favorite( $page_id, $user_id ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You do not have permission to open this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$updated  = wp_mem_tree_record_visit_entries(
		get_user_option( WP_MEM_TREE_OPT_RECENTS, $user_id ),
		$page_id,
		time(),
		15
	);
	$readable = wp_mem_tree_readable_recent_posts( $updated, $page_id, $user_id );
	$resolved = wp_mem_tree_resolve_recents( $updated, $readable, $user_id );
	update_user_option( $user_id, WP_MEM_TREE_OPT_RECENTS, $resolved['stored'], false );
	update_user_option( $user_id, WP_MEM_TREE_OPT_LAST_PAGE, $page_id, false );

	return rest_ensure_response(
		array(
			'recents'    => $resolved['items'],
			'lastPageId' => $page_id,
		)
	);
}
