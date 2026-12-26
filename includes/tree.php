<?php
/**
 * Sidebar page tree, favorites, recents, and branch state REST API for wp-mem (#81).
 *
 * @package wp-mem
 */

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

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_tree_register_routes' );
}

/**
 * Register wp-mem/v1 tree REST routes.
 *
 * @return void
 */
function wp_mem_tree_register_routes() {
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
 *
 * @return bool|WP_Error
 */
function wp_mem_tree_rest_permission() {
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
 * @return bool
 */
function wp_mem_tree_is_record( $post_id ) {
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
 * @return bool
 */
function wp_mem_tree_can_edit_page( $post, $user_id = 0 ) {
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
 * @return bool
 */
function wp_mem_tree_can_read_page( $post, $user_id = 0 ) {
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
 * Check whether a user can read and pin a workspace document or database record in Favorites (#31, #414).
 *
 * Reuses effective read decisions for ordinary pages/posts and enforces both record
 * and parent database permissions for database records.
 *
 * @param WP_Post|int $post    Candidate document or record post/ID.
 * @param int         $user_id User ID (defaults to get_current_user_id()).
 * @return bool
 */
function wp_mem_tree_can_read_favorite( $post, $user_id = 0 ) {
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
 * @return bool
 */
function wp_mem_tree_page_has_other_grants( $post, $user_id ) {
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
function wp_mem_tree_classify_section( $post, $user_id, $has_shares = null ) {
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
 * @return string
 */
function wp_mem_tree_page_title( $post ) {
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

/** Iterate in a stable order so filtering out hidden items never cuts off later pages. */
function wp_mem_workspace_posts( $args ) {
	$batch_size = 250;
	$args['posts_per_page'] = $batch_size;
	$args['paged'] = 1;
	do {
		$posts = get_posts( $args );
		if ( ! is_array( $posts ) ) {
			return;
		}
		yield from $posts;
		++$args['paged'];
	} while ( count( $posts ) === $batch_size );
}

/**
 * Load all accessible pages for the current user, separated into readable lookup and tree documents.
 *
 * @param int $user_id Current user ID.
 * @return array{readable: array<int, WP_Post>, documents: WP_Post[], document_ids: array<int, bool>}
 */
function wp_mem_tree_query_accessible_pages( $user_id ) {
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
			// Only pages can be parents or expanded branches.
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
function wp_mem_tree_normalize_id_list( $raw, $limit = 500 ) {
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
 *
 * @return string
 */
function wp_mem_tree_personal_section_note() {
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
function wp_mem_tree_normalize_recents( $raw, $limit = 15 ) {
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
function wp_mem_tree_record_visit_entries( $stored, $page_id, $now = 0, $limit = 15 ) {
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
function wp_mem_tree_filter_permitted_ids( $ids, $allowed ) {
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
 * @return bool
 */
function wp_mem_tree_is_empty_draft( $post, $user_id = 0 ) {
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
 * Reconcile recents against accessible posts and build hydrated response items.
 *
 * @param array<int, array{id: int, visitedAt: int}> $recents  Normalized recents.
 * @param array<int, WP_Post>                        $readable Accessible posts keyed by ID.
 * @param int                                        $user_id  Current user ID.
 * @return array{stored: array<int, array{id: int, visitedAt: int}>, items: array<int, array<string, mixed>>}
 */
function wp_mem_tree_resolve_recents( $recents, $readable, $user_id ) {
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
function wp_mem_tree_reconcile_pins( $raw_pins, callable $resolve_post, $limit = 100 ) {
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
function wp_mem_tree_resolve_pins_for_user( $raw_pins, $user_id, $known_readable = array() ) {
	$reconciled = wp_mem_tree_reconcile_pins(
		$raw_pins,
		static function ( $id ) use ( $user_id, $known_readable ) {
			if ( isset( $known_readable[ $id ] ) && $known_readable[ $id ] instanceof WP_Post && ! wp_mem_tree_is_record( $id ) ) {
				return $known_readable[ $id ];
			}

			$post = get_post( $id );
			if ( ! ( $post instanceof WP_Post ) || ! wp_mem_tree_can_read_favorite( $post, $user_id ) ) {
				return null;
			}

			return $post;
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
function wp_mem_tree_resolve_pin_items( $pins, $readable, $user_id ) {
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
function wp_mem_tree_serialize_pages( $documents, $document_ids, $user_id ) {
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
 * Determine whether a page post has the explicit #492 wiki home meta flag enabled.
 *
 * @param int $post_id Page post ID.
 * @return bool
 */
function wp_mem_tree_is_explicit_wiki_home( $post_id ) {
	$post_id = (int) $post_id;
	if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
		return false;
	}

	$raw = get_post_meta( $post_id, '_wp_mem_wiki_home', true );
	if ( is_bool( $raw ) ) {
		return $raw;
	}
	if ( is_numeric( $raw ) ) {
		return (int) $raw > 0;
	}
	if ( is_string( $raw ) ) {
		return in_array( strtolower( trim( $raw ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	return false;
}

/**
 * Determine whether a readable page has non-empty authored body content visible to the viewer (#496).
 *
 * Reuses viewer block filtering and the empty-body check from #446 so restricted embeds
 * or empty editor paragraphs never make a blank page look like an authored handbook home.
 *
 * @param WP_Post|object $post    Readable page post.
 * @param int            $user_id Viewer user ID.
 * @return bool
 */
function wp_mem_tree_page_has_visible_content( $post, $user_id = 0 ) {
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
 * Check whether a readable wiki home page has at least one readable descendant page
 * connected exclusively through readable ancestors (#496).
 *
 * @param int            $home_id            Readable wiki home page ID.
 * @param int            $user_id            Viewer user ID.
 * @param WP_Post[]|null $readable_documents Optional preloaded readable non-record documents.
 * @return bool
 */
function wp_mem_tree_wiki_home_has_readable_descendant( $home_id, $user_id = 0, $readable_documents = null ) {
	$home_id = (int) $home_id;
	if ( $home_id <= 0 ) {
		return false;
	}

	if ( ! is_array( $readable_documents ) ) {
		if ( ! function_exists( 'get_posts' ) ) {
			return false;
		}
		$query              = wp_mem_tree_query_accessible_pages( $user_id );
		$readable_documents = $query['documents'];
	}

	$pages_by_id = array();
	foreach ( $readable_documents as $doc ) {
		if ( $doc instanceof WP_Post && 'page' === $doc->post_type && ! wp_mem_tree_is_record( (int) $doc->ID ) ) {
			$pages_by_id[ (int) $doc->ID ] = $doc;
		}
	}

	foreach ( $pages_by_id as $page_id => $page ) {
		if ( $page_id === $home_id ) {
			continue;
		}
		$cursor  = (int) $page->post_parent;
		$visited = array( $page_id => true );
		while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
			if ( $cursor === $home_id ) {
				return true;
			}
			if ( ! isset( $pages_by_id[ $cursor ] ) ) {
				break;
			}
			$visited[ $cursor ] = true;
			$cursor             = (int) $pages_by_id[ $cursor ]->post_parent;
		}
	}

	return false;
}

/**
 * Count readable categorized entries in the legacy wiki index under a given root page (#38, #496).
 *
 * @param int $root_id Candidate wiki root page ID.
 * @param int $user_id Viewer user ID.
 * @return int
 */
function wp_mem_tree_wiki_index_total( $root_id, $user_id = 0 ) {
	$root_id = (int) $root_id;
	if ( $root_id <= 0 || ! class_exists( 'WP_Mem_Feature_38_Wiki' ) || ! method_exists( 'WP_Mem_Feature_38_Wiki', 'build_index' ) ) {
		return 0;
	}

	$index = WP_Mem_Feature_38_Wiki::build_index( $root_id, $user_id );
	return is_array( $index ) ? max( 0, (int) ( $index['totalPages'] ?? 0 ) ) : 0;
}

/**
 * Deduplicate and normalize wiki home destination entries while preserving order (#496).
 *
 * Pure helper safe for isolated CLI unit testing.
 *
 * @param array<int, array<string, mixed>> $candidates Raw home entries.
 * @return array<int, array{id: int, title: string, kind: string, route: array{view: string, id: int}}>
 */
function wp_mem_tree_normalize_wiki_homes( array $candidates ) {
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
 * Resolve readable, usable wiki handbook destinations for the given user (#496).
 *
 * Integrates with the shared #492 interface `WP_Mem_Feature_38_Wiki::get_readable_homes()`
 * when available and supports both explicit `_wp_mem_wiki_home` pages and the legacy
 * `wp_mem_wiki_root_page_id` root on main without duplicating #492 storage or toggles.
 * Distinguishes authored/populated handbook homes from blank, unconfigured indexes and
 * never discloses restricted names, IDs, counts, or paths.
 *
 * @param int            $user_id            Optional viewer user ID (defaults to current user).
 * @param WP_Post[]|null $readable_documents Optional preloaded readable non-record documents.
 * @return array<int, array{id: int, title: string, kind: string, route: array{view: string, id: int}}>
 */
function wp_mem_tree_resolve_wiki_homes( $user_id = 0, $readable_documents = null ) {
	$resolved_user_id = $user_id > 0
		? (int) $user_id
		: ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );

	if ( $resolved_user_id <= 0 || ! class_exists( 'WP_Mem_Feature_38_Wiki' ) ) {
		return array();
	}

	if ( function_exists( 'user_can' ) && ! user_can( $resolved_user_id, 'read' ) ) {
		return array();
	}

	$legacy_root_id = method_exists( 'WP_Mem_Feature_38_Wiki', 'get_root_page_id' )
		? (int) WP_Mem_Feature_38_Wiki::get_root_page_id()
		: 0;
	$candidates     = array();
	$seen_ids       = array();

	$can_read_home = static function ( $post ) use ( $resolved_user_id ) {
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type || wp_mem_tree_is_record( (int) $post->ID ) ) {
			return false;
		}
		if ( method_exists( 'WP_Mem_Feature_38_Wiki', 'can_read_page' ) && ! WP_Mem_Feature_38_Wiki::can_read_page( $post, $resolved_user_id ) ) {
			return false;
		}
		if ( function_exists( 'wp_mem_tree_can_read_page' ) && ! wp_mem_tree_can_read_page( $post, $resolved_user_id ) ) {
			return false;
		}
		return true;
	};

	$evaluate_home = static function ( WP_Post $post, $is_explicit ) use ( $resolved_user_id, &$readable_documents ) {
		$id = (int) $post->ID;
		if ( $is_explicit ) {
			$has_content = wp_mem_tree_page_has_visible_content( $post, $resolved_user_id );
			if ( ! $has_content
				&& ! wp_mem_tree_wiki_home_has_readable_descendant( $id, $resolved_user_id, $readable_documents )
				&& wp_mem_tree_wiki_index_total( $id, $resolved_user_id ) <= 0 ) {
				return null;
			}
			return array(
				'id'    => $id,
				'title' => wp_mem_tree_page_title( $post ),
				'kind'  => 'home',
			);
		}

		if ( wp_mem_tree_wiki_index_total( $id, $resolved_user_id ) <= 0 ) {
			return null;
		}

		return array(
			'id'    => $id,
			'title' => wp_mem_tree_page_title( $post ),
			'kind'  => 'legacy',
		);
	};

	// Prefer the shared #492 discovery interface whenever available.
	if ( method_exists( 'WP_Mem_Feature_38_Wiki', 'get_readable_homes' ) ) {
		$raw_homes = WP_Mem_Feature_38_Wiki::get_readable_homes( $resolved_user_id );
		if ( is_array( $raw_homes ) ) {
			foreach ( $raw_homes as $raw_home ) {
				if ( ! is_array( $raw_home ) ) {
					continue;
				}
				$home_id = isset( $raw_home['id'] ) ? (int) $raw_home['id'] : 0;
				if ( $home_id <= 0 || isset( $seen_ids[ $home_id ] ) ) {
					continue;
				}

				$post = function_exists( 'get_post' ) ? get_post( $home_id ) : null;
				if ( $post instanceof WP_Post ) {
					if ( ! $can_read_home( $post ) ) {
						continue;
					}
					$is_explicit = wp_mem_tree_is_explicit_wiki_home( $home_id ) || $home_id !== $legacy_root_id;
					$evaluated   = $evaluate_home( $post, $is_explicit );
					if ( null === $evaluated ) {
						continue;
					}
					$seen_ids[ $home_id ] = true;
					$candidates[]         = $evaluated;
				} elseif ( ! function_exists( 'get_post' ) ) {
					// Isolated unit test double without WordPress post storage.
					$seen_ids[ $home_id ] = true;
					$candidates[]         = array(
						'id'    => $home_id,
						'title' => isset( $raw_home['title'] ) ? (string) $raw_home['title'] : '',
						'kind'  => ( $home_id === $legacy_root_id && ! wp_mem_tree_is_explicit_wiki_home( $home_id ) ) ? 'legacy' : 'home',
					);
				}
			}
		}

		return wp_mem_tree_normalize_wiki_homes( $candidates );
	}

	// Fallback on main before #492 lands: read explicit `_wp_mem_wiki_home` pages and legacy root.
	if ( ! is_array( $readable_documents ) && function_exists( 'get_posts' ) ) {
		$query              = wp_mem_tree_query_accessible_pages( $resolved_user_id );
		$readable_documents = $query['documents'];
	}

	if ( is_array( $readable_documents ) ) {
		foreach ( $readable_documents as $doc ) {
			if ( ! ( $doc instanceof WP_Post ) || 'page' !== $doc->post_type ) {
				continue;
			}
			$doc_id = (int) $doc->ID;
			if ( isset( $seen_ids[ $doc_id ] ) || ! wp_mem_tree_is_explicit_wiki_home( $doc_id ) ) {
				continue;
			}
			if ( ! $can_read_home( $doc ) ) {
				continue;
			}
			$evaluated = $evaluate_home( $doc, true );
			if ( null !== $evaluated ) {
				$seen_ids[ $doc_id ] = true;
				$candidates[]        = $evaluated;
			}
		}
	}

	if ( $legacy_root_id > 0 && ! isset( $seen_ids[ $legacy_root_id ] ) && function_exists( 'get_post' ) ) {
		$root_post = get_post( $legacy_root_id );
		if ( $root_post instanceof WP_Post && $can_read_home( $root_post ) ) {
			$evaluated = $evaluate_home( $root_post, false );
			if ( null !== $evaluated ) {
				$seen_ids[ $legacy_root_id ] = true;
				$candidates[]                = $evaluated;
			}
		}
	}

	return wp_mem_tree_normalize_wiki_homes( $candidates );
}

/**
 * GET /wp-mem/v1/tree — return accessible pages and reconciled per-user navigation state.
 *
 * @return WP_REST_Response
 */
function wp_mem_tree_rest_get() {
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

	$raw_recents = wp_mem_tree_normalize_recents( get_user_option( WP_MEM_TREE_OPT_RECENTS, $user_id ), 15 );
	$resolved    = wp_mem_tree_resolve_recents( $raw_recents, $readable, $user_id );
	if ( $resolved['stored'] !== $raw_recents ) {
		update_user_option( $user_id, WP_MEM_TREE_OPT_RECENTS, $resolved['stored'], false );
	}

	$raw_last_page = (int) get_user_option( WP_MEM_TREE_OPT_LAST_PAGE, $user_id );
	$last_page_id  = ( $raw_last_page > 0 && isset( $readable[ $raw_last_page ] ) ) ? $raw_last_page : 0;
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
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_tree_rest_set_expanded( WP_REST_Request $request ) {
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
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_tree_rest_set_pin( WP_REST_Request $request ) {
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
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_tree_rest_record_visit( WP_REST_Request $request ) {
	$user_id = (int) get_current_user_id();
	$params  = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}

	$page_id = isset( $params['pageId'] ) ? (int) $params['pageId'] : 0;
	if ( $page_id <= 0 || ! wp_mem_tree_can_read_page( $page_id, $user_id ) ) {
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
	$readable = array();
	foreach ( $updated as $entry ) {
		$id = (int) $entry['id'];
		if ( wp_mem_tree_can_read_page( $id, $user_id ) ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				$readable[ $id ] = $post;
			}
		}
	}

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
