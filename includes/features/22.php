<?php
/**
 * Issue #22: Verify moving a page to a new parent.
 *
 * Records unambiguous previous hierarchical paths for moved pages and their
 * descendants, extends core canonical 404 redirects only when an old path maps
 * unambiguously to a single readable page (single-hop, no redirect chains),
 * and prevents WordPress from guessing unrelated same-slug targets or leaking
 * restricted slugs on denied targets.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_OLD_PAGE_PATH_META' ) ) {
	define( 'WP_MEM_OLD_PAGE_PATH_META', '_wp_mem_old_page_path' );
}

if ( ! function_exists( 'wp_mem_feature_22_normalize_path' ) ) {
	/**
	 * Normalize a hierarchical page path into a canonical lowercase relative key.
	 *
	 * @param string $raw_path Raw URL path or slug path.
	 * @return string Normalized path without leading/trailing slashes (e.g. 'product/api-spec').
	 */
	function wp_mem_feature_22_normalize_path( mixed $raw_path ): string {
		if ( ! is_string( $raw_path ) ) {
			return '';
		}

		$path = trim( $raw_path );
		if ( '' === $path ) {
			return '';
		}

		$path = explode( '#', $path, 2 )[0];
		$path = explode( '?', $path, 2 )[0];
		$path = rawurldecode( $path );
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );
		$path = trim( (string) $path, '/' );

		if ( '' === $path ) {
			return '';
		}

		// Strip leading index.php/ prefix used by PATHINFO permalinks.
		if ( 'index.php' === strtolower( $path ) ) {
			return '';
		}
		if ( 0 === stripos( $path, 'index.php/' ) ) {
			$path = ltrim( substr( $path, strlen( 'index.php/' ) ), '/' );
		}

		return strtolower( $path );
	}
}

if ( ! function_exists( 'wp_mem_feature_22_extract_request_path' ) ) {
	/**
	 * Extract the site-relative normalized path from a request URI and home URL.
	 *
	 * @param string $request_uri Optional raw request URI (defaults to $_SERVER['REQUEST_URI']).
	 * @param string $home_url    Optional site home URL (defaults to home_url('/')).
	 */
	function wp_mem_feature_22_extract_request_path( string $request_uri = '', string $home_url = '' ): string {
		if ( '' === $request_uri && isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Normalized via wp_mem_feature_22_normalize_path(); fallback handles standalone CLI calls without wp_unslash().
			$request_uri = function_exists( 'wp_unslash' ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : $_SERVER['REQUEST_URI'];
		}

		if ( '' === $home_url && function_exists( 'home_url' ) ) {
			$home_url = (string) home_url( '/' );
		}

		$req_path  = wp_mem_feature_22_normalize_path( (string) parse_url( $request_uri, PHP_URL_PATH ) );
		$home_path = '' !== $home_url ? wp_mem_feature_22_normalize_path( (string) parse_url( $home_url, PHP_URL_PATH ) ) : '';

		if ( '' !== $home_path ) {
			if ( $req_path === $home_path ) {
				return '';
			}
			if ( 0 === strpos( $req_path, $home_path . '/' ) ) {
				$req_path = substr( $req_path, strlen( $home_path ) + 1 );
			}
		}

		return wp_mem_feature_22_normalize_path( $req_path );
	}
}

if ( ! function_exists( 'wp_mem_feature_22_is_record' ) ) {
	/**
	 * Check whether a post ID is a database record rather than a standalone page.
	 *
	 * @param int $post_id Candidate post ID.
	 */
	function wp_mem_feature_22_is_record( int $post_id ): bool {
		if ( function_exists( 'wp_mem_tree_is_record' ) ) {
			return (bool) wp_mem_tree_is_record( (int) $post_id );
		}
		if ( function_exists( 'get_post_meta' ) ) {
			return (int) get_post_meta( (int) $post_id, '_wp_mem_db', true ) > 0;
		}
		return false;
	}
}

if ( ! function_exists( 'wp_mem_feature_22_page_path' ) ) {
	/**
	 * Compute the full hierarchical slug path of an active WordPress page.
	 *
	 * Walks ancestors with cycle protection and requires a non-empty post_name
	 * on the page and every ancestor.
	 *
	 * @param WP_Post|int $page Page post object or ID.
	 * @return string Normalized path or empty string when unavailable.
	 */
	function wp_mem_feature_22_page_path( mixed $page ): string {
		if ( ! function_exists( 'get_post' ) ) {
			return '';
		}

		$current = $page instanceof WP_Post ? $page : get_post( absint( $page ) );
		if ( ! ( $current instanceof WP_Post ) || 'page' !== $current->post_type ) {
			return '';
		}

		if ( in_array( $current->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return '';
		}

		if ( wp_mem_feature_22_is_record( (int) $current->ID ) ) {
			return '';
		}

		$segments = array();
		$visited  = array();

		while ( $current instanceof WP_Post ) {
			$id = (int) $current->ID;
			if ( isset( $visited[ $id ] ) ) {
				return '';
			}
			$visited[ $id ] = true;

			if ( 'page' !== $current->post_type || in_array( $current->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
				return '';
			}

			$slug = trim( (string) $current->post_name );
			if ( '' === $slug ) {
				return '';
			}

			$segments[] = $slug;

			$parent_id = (int) $current->post_parent;
			if ( $parent_id <= 0 ) {
				break;
			}
			$current = get_post( $parent_id );
			if ( ! ( $current instanceof WP_Post ) ) {
				return '';
			}
		}

		if ( empty( $segments ) ) {
			return '';
		}

		return wp_mem_feature_22_normalize_path( implode( '/', array_reverse( $segments ) ) );
	}
}

if ( ! function_exists( 'wp_mem_feature_22_collect_subtree' ) ) {
	/**
	 * Collect a page ID and all non-trashed descendant page IDs in breadth-first order.
	 *
	 * @param int $root_id Root page ID.
	 * @return array<int, WP_Post>
	 */
	function wp_mem_feature_22_collect_subtree( int $root_id ): array {
		$root_id = absint( $root_id );
		if ( $root_id <= 0 || ! function_exists( 'get_post' ) ) {
			return array();
		}

		$root = get_post( $root_id );
		if ( ! ( $root instanceof WP_Post ) || 'page' !== $root->post_type || wp_mem_feature_22_is_record( $root_id ) ) {
			return array();
		}

		$result  = array( $root );
		$visited = array( $root_id => true );
		$queue   = array( $root_id );

		while ( ! empty( $queue ) ) {
			$parent_ids = $queue;
			$queue      = array();

			$children = get_posts(
				array(
					'post_type'              => 'page',
					'post_parent__in'        => $parent_ids,
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => -1,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);

			foreach ( $children as $child ) {
				if ( ! ( $child instanceof WP_Post ) ) {
					continue;
				}
				$cid = (int) $child->ID;
				if ( isset( $visited[ $cid ] ) || wp_mem_feature_22_is_record( $cid ) ) {
					continue;
				}
				$visited[ $cid ] = true;
				$result[]        = $child;
				$queue[]         = $cid;
			}
		}

		return $result;
	}
}

if ( ! function_exists( 'wp_mem_feature_22_snapshot_before_update' ) ) {
	/**
	 * Capture hierarchical paths of a page and its descendants before post_parent or post_name updates.
	 *
	 * @param int   $post_id Post ID being updated.
	 * @param array $data    Updated post fields.
	 */
	function wp_mem_feature_22_snapshot_before_update( int $post_id, mixed $data ): void {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! is_array( $data ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type || wp_mem_feature_22_is_record( $post_id ) ) {
			return;
		}

		if ( in_array( $post->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return;
		}

		$next_parent = isset( $data['post_parent'] ) ? (int) $data['post_parent'] : (int) $post->post_parent;
		$next_name   = isset( $data['post_name'] ) ? (string) $data['post_name'] : (string) $post->post_name;

		if ( $next_parent === (int) $post->post_parent && $next_name === (string) $post->post_name ) {
			return;
		}

		$subtree  = wp_mem_feature_22_collect_subtree( $post_id );
		$snapshot = array();
		foreach ( $subtree as $node ) {
			$old_path = wp_mem_feature_22_page_path( $node );
			if ( '' !== $old_path ) {
				$snapshot[ (int) $node->ID ] = $old_path;
			}
		}

		if ( ! empty( $snapshot ) ) {
			if ( ! isset( $GLOBALS['wp_mem_feature_22_pending_paths'] ) || ! is_array( $GLOBALS['wp_mem_feature_22_pending_paths'] ) ) {
				$GLOBALS['wp_mem_feature_22_pending_paths'] = array();
			}
			$GLOBALS['wp_mem_feature_22_pending_paths'][ $post_id ] = $snapshot;
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_22_record_moved_paths' ) ) {
	/**
	 * Persist changed hierarchical paths on a moved/renamed page and its descendants.
	 *
	 * @param int     $post_id     Updated post ID.
	 * @param WP_Post $post_after  Post object after update.
	 * @param WP_Post $post_before Post object before update.
	 */
	function wp_mem_feature_22_record_moved_paths( int $post_id, WP_Post $post_after, WP_Post $post_before ): void {
		$post_id = absint( $post_id );
		if ( ! isset( $GLOBALS['wp_mem_feature_22_pending_paths'][ $post_id ] ) ) {
			return;
		}

		$snapshot = $GLOBALS['wp_mem_feature_22_pending_paths'][ $post_id ];
		unset( $GLOBALS['wp_mem_feature_22_pending_paths'][ $post_id ] );

		if ( ! is_array( $snapshot ) || empty( $snapshot ) ) {
			return;
		}

		foreach ( $snapshot as $node_id => $old_path ) {
			$node_id = absint( $node_id );
			if ( $node_id <= 0 || '' === $old_path ) {
				continue;
			}

			clean_post_cache( $node_id );
			$current = get_post( $node_id );
			if ( ! ( $current instanceof WP_Post ) || 'page' !== $current->post_type ) {
				continue;
			}

			$new_path = wp_mem_feature_22_page_path( $current );

			// Remove current path from own history so returning to a prior path never self-redirects.
			if ( '' !== $new_path ) {
				delete_post_meta( $node_id, WP_MEM_OLD_PAGE_PATH_META, $new_path );
			}

			if ( '' !== $new_path && $old_path !== $new_path ) {
				$existing = get_post_meta( $node_id, WP_MEM_OLD_PAGE_PATH_META, false );
				$existing = is_array( $existing ) ? $existing : array();
				if ( ! in_array( $old_path, $existing, true ) ) {
					add_post_meta( $node_id, WP_MEM_OLD_PAGE_PATH_META, $old_path, false );
				}
			}
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_22_can_read_target' ) ) {
	/**
	 * Check whether the target page is readable by the current viewer (or specified user).
	 *
	 * @param WP_Post|int $post    Candidate page post or ID.
	 * @param int|null    $user_id Optional user ID (defaults to current viewer).
	 */
	function wp_mem_feature_22_can_read_target( mixed $post, ?int $user_id = null ): bool {
		if ( ! function_exists( 'get_post' ) ) {
			return false;
		}

		$page = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
		if ( ! ( $page instanceof WP_Post ) || ! in_array( $page->post_type, array( 'page', 'post' ), true ) ) {
			return false;
		}

		if ( in_array( $page->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return false;
		}

		if ( wp_mem_feature_22_is_record( (int) $page->ID ) ) {
			return false;
		}

		$current_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$resolved_user   = null === $user_id ? $current_user_id : absint( $user_id );

		if ( $resolved_user <= 0 ) {
			return 'publish' === $page->post_status && empty( $page->post_password );
		}

		if ( $resolved_user === $current_user_id && function_exists( 'wp_mem_document_can_read' ) ) {
			return (bool) wp_mem_document_can_read( $page );
		}

		if ( ! user_can( $resolved_user, 'read' ) ) {
			return false;
		}

		if ( ! empty( $page->post_password ) && ! user_can( $resolved_user, 'edit_post', $page->ID ) ) {
			if ( $resolved_user !== $current_user_id || ! function_exists( 'post_password_required' ) || post_password_required( $page ) ) {
				return false;
			}
		}

		if ( function_exists( 'wp_mem_sharing_can' ) ) {
			return (bool) wp_mem_sharing_can( $page->ID, 'read', $resolved_user );
		}

		if ( in_array( $page->post_status, array( 'publish', 'private' ), true ) ) {
			return user_can( $resolved_user, 'read_post', $page->ID );
		}

		return user_can( $resolved_user, 'edit_post', $page->ID );
	}
}

if ( ! function_exists( 'wp_mem_feature_22_resolve_old_path' ) ) {
	/**
	 * Resolve a normalized previous page path unambiguously to a single active page ID.
	 *
	 * @param string $raw_path Candidate path.
	 * @return array{status:string,page_id:int} status is 'unique', 'ambiguous', or 'none'.
	 */
	function wp_mem_feature_22_resolve_old_path( string $raw_path ): array {
		$path = wp_mem_feature_22_normalize_path( $raw_path );
		if ( '' === $path || ! function_exists( 'get_posts' ) ) {
			return array(
				'status'  => 'none',
				'page_id' => 0,
			);
		}

		$candidates = get_posts(
			array(
				'post_type'              => 'page',
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => 5,
				'fields'                 => 'ids',
				'meta_key'               => WP_MEM_OLD_PAGE_PATH_META,
				'meta_value'             => $path,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
			)
		);

		$matched_ids = array();
		foreach ( (array) $candidates as $candidate_id ) {
			$candidate_id = absint( $candidate_id );
			if ( $candidate_id <= 0 || wp_mem_feature_22_is_record( $candidate_id ) ) {
				continue;
			}
			$current_path = wp_mem_feature_22_page_path( $candidate_id );
			if ( '' === $current_path || $current_path === $path ) {
				continue;
			}
			$matched_ids[ $candidate_id ] = $candidate_id;
		}

		$unique_ids = array_values( $matched_ids );
		if ( 1 === count( $unique_ids ) ) {
			return array(
				'status'  => 'unique',
				'page_id' => $unique_ids[0],
			);
		}

		if ( count( $unique_ids ) > 1 ) {
			return array(
				'status'  => 'ambiguous',
				'page_id' => 0,
			);
		}

		return array(
			'status'  => 'none',
			'page_id' => 0,
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_22_should_block_404_guess' ) ) {
	/**
	 * Determine whether WordPress's default slug-guessing 404 redirect should be blocked
	 * to avoid sending a reader to an unrelated same-slug page.
	 *
	 * @param string $rel_path Normalized site-relative request path.
	 */
	function wp_mem_feature_22_should_block_404_guess( string $rel_path ): bool {
		if ( '' === $rel_path ) {
			return false;
		}

		// Any hierarchical path (parent/child) must never guess a flat same-slug page under another parent.
		if ( false !== strpos( $rel_path, '/' ) ) {
			return true;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}

		$slug = $rel_path;

		// Block guessing when multiple active pages share the slug or when a non-public/trashed page owns it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Slug collision COUNT including trash; get_page_by_path() skips non-public and trashed pages.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(1) FROM {$wpdb->posts}
				WHERE post_type = 'page'
				AND ( post_name = %s OR post_name = %s )
				AND post_status IN ('publish', 'private', 'draft', 'pending', 'future', 'trash')",
				$slug,
				$slug . '__trashed'
			)
		);

		return $count > 0;
	}
}

if ( ! function_exists( 'wp_mem_feature_22_pre_redirect_guess_404' ) ) {
	/**
	 * Short-circuit WordPress 404 permalink guessing with unambiguous, permission-checked
	 * moved-page redirects and block wrong same-slug guesses.
	 *
	 * @param null|string|false $pre Existing short-circuit value.
	 * @return null|string|false
	 */
	function wp_mem_feature_22_pre_redirect_guess_404( null|string|bool $pre ): null|string|bool {
		if ( null !== $pre ) {
			return $pre;
		}

		$rel_path = wp_mem_feature_22_extract_request_path();
		if ( '' === $rel_path ) {
			return $pre;
		}

		$resolved = wp_mem_feature_22_resolve_old_path( $rel_path );
		if ( 'unique' === $resolved['status'] ) {
			$target = get_post( $resolved['page_id'] );
			if ( ! ( $target instanceof WP_Post ) || ! wp_mem_feature_22_can_read_target( $target ) ) {
				return false;
			}

			$destination = (string) get_permalink( $target );
			if ( '' === $destination ) {
				return false;
			}

			$dest_path = wp_mem_feature_22_extract_request_path( $destination );
			if ( $dest_path === $rel_path ) {
				return false;
			}

			return $destination;
		}

		if ( 'ambiguous' === $resolved['status'] ) {
			return false;
		}

		if ( wp_mem_feature_22_should_block_404_guess( $rel_path ) ) {
			return false;
		}

		return $pre;
	}
}

if ( ! function_exists( 'wp_mem_feature_22_guard_canonical_redirect' ) ) {
	/**
	 * Prevent canonical 404 redirects from leaking slugs of unreadable private/draft/locked pages,
	 * and avoid redirecting requests already resolved to the authenticated workspace.
	 *
	 * @param string|false $redirect_url  Proposed redirect URL.
	 * @param string       $requested_url Original requested URL.
	 * @return string|false
	 */
	function wp_mem_feature_22_guard_canonical_redirect( string|bool $redirect_url, string $requested_url ): string|bool {
		if ( function_exists( 'wp_mem_is_workspace_request' ) && wp_mem_is_workspace_request() && is_404() ) {
			return false;
		}

		if ( ! $redirect_url || ! is_404() ) {
			return $redirect_url;
		}

		$candidate_id = max( (int) get_query_var( 'page_id' ), (int) get_query_var( 'p' ) );
		if ( $candidate_id > 0 ) {
			$post = get_post( $candidate_id );
			if ( $post instanceof WP_Post && in_array( $post->post_type, array( 'page', 'post' ), true ) && ! wp_mem_feature_22_can_read_target( $post ) ) {
				return false;
			}
		}

		return $redirect_url;
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'pre_post_update', 'wp_mem_feature_22_snapshot_before_update', 10, 2 );
	add_action( 'post_updated', 'wp_mem_feature_22_record_moved_paths', 20, 3 );
	add_filter( 'pre_redirect_guess_404_permalink', 'wp_mem_feature_22_pre_redirect_guess_404', 10, 1 );
	add_filter( 'redirect_canonical', 'wp_mem_feature_22_guard_canonical_redirect', 10, 2 );
}
