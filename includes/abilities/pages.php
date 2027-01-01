<?php
/**
 * WordPress Abilities API operations for wp-mem documents, page hierarchy,
 * moving, sibling ordering, duplication, backlinks, block deep links,
 * breadcrumbs, and in-document text search (#20–23, #26–28, #34).
 *
 * Loaded solely during wp_abilities_api_init by includes/abilities.php.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the workspace URL for a given document ID.
 *
 * @param int $document_id Document post ID.
 */
function wp_mem_mcp_pages_workspace_url( int $document_id ): string {
	$base = function_exists( 'wp_mem_entry_workspace_url' )
		? wp_mem_entry_workspace_url()
		: home_url( '/' );
	return $base . '#/read/' . absint( $document_id );
}

/**
 * Build permission-filtered ancestor breadcrumbs with safe titles and workspace destinations.
 *
 * @param WP_Post $post Verified readable document post.
 * @return array<int, array{id: int, title: string, workspaceUrl: string}>
 */
function wp_mem_mcp_pages_breadcrumbs( WP_Post $post ): array {
	$raw_ancestors = function_exists( 'wp_mem_document_get_ancestors' )
		? wp_mem_document_get_ancestors( $post )
		: array();

	$breadcrumbs = array();
	foreach ( $raw_ancestors as $ancestor ) {
		$id = isset( $ancestor['id'] ) ? (int) $ancestor['id'] : 0;
		if ( $id <= 0 ) {
			continue;
		}
		$breadcrumbs[] = array(
			'id'           => $id,
			'title'        => isset( $ancestor['title'] ) ? (string) $ancestor['title'] : '',
			'workspaceUrl' => wp_mem_mcp_pages_workspace_url( $id ),
		);
	}

	return $breadcrumbs;
}

/**
 * Check whether a post ID is a database record rather than a standalone page.
 *
 * @param int $post_id Candidate post ID.
 */
function wp_mem_mcp_pages_is_record( int $post_id ): bool {
	if ( function_exists( 'wp_mem_tree_is_record' ) ) {
		return (bool) wp_mem_tree_is_record( $post_id );
	}
	return (int) get_post_meta( $post_id, '_wp_mem_db', true ) > 0;
}

/**
 * Return permission-filtered direct child subpages ordered by menu_order, title, and ID.
 *
 * @param int $parent_id Parent page ID (or 0 for top-level pages).
 * @return array<int, array{id: int, title: string, status: string, menuOrder: int, workspaceUrl: string}>
 */
function wp_mem_mcp_pages_direct_children( int $parent_id ): array {
	$query_args = array(
		'post_type'              => 'page',
		'post_parent'            => $parent_id,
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
	);

	$candidates = function_exists( 'wp_mem_workspace_posts' )
		? wp_mem_workspace_posts( $query_args )
		: get_posts( $query_args + array( 'posts_per_page' => 250 ) );

	$children = array();
	foreach ( $candidates as $child ) {
		if ( ! ( $child instanceof WP_Post ) || 'page' !== $child->post_type ) {
			continue;
		}
		if ( wp_mem_mcp_pages_is_record( (int) $child->ID ) || ! wp_mem_permissions_can_read_document( $child, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}
		$children[] = array(
			'id'           => (int) $child->ID,
			'title'        => wp_mem_document_safe_title( $child ),
			'status'       => (string) $child->post_status,
			'menuOrder'    => (int) $child->menu_order,
			'workspaceUrl' => wp_mem_mcp_pages_workspace_url( (int) $child->ID ),
		);
	}

	return $children;
}

/**
 * Verify read permission for a workspace document (page, post, or database record).
 *
 * Returns uniform 403 errors for missing, trashed, or unauthorized documents.
 *
 * @param int $document_id Candidate document ID.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_unavailable_document_error( int $document_id ): bool|WP_Error {
	$post = wp_mem_document_get_page( $document_id );
	if ( null === $post || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Validate a candidate parent page ID for creation, update, or move operations.
 *
 * Rejects missing, trashed, inaccessible, non-page, or record parents, and detects
 * self-references or ancestor cycles when moving an existing page.
 *
 * @param int $parent_id Candidate parent ID (0 for top-level).
 * @param int $page_id   Optional moving page ID for cycle checks.
 * @return int|WP_Error Validated parent ID or WP_Error.
 */
function wp_mem_mcp_pages_validate_parent( int $parent_id, int $page_id = 0 ): int|WP_Error {
	if ( $parent_id < 0 ) {
		return new WP_Error(
			'wp_mem_invalid_parent',
			__( 'Parent page ID must be zero or a positive page ID.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 0 === $parent_id ) {
		return 0;
	}

	if ( $page_id > 0 && $parent_id === $page_id ) {
		return new WP_Error(
			'wp_mem_parent_cycle',
			__( 'A page cannot be moved underneath itself.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$parent = wp_mem_document_get_page( $parent_id );
	if ( null === $parent || 'page' !== $parent->post_type || wp_mem_mcp_pages_is_record( (int) $parent->ID ) || ! wp_mem_permissions_can_read_document( $parent, null, WP_Mem_Document_Read_Policy::Document ) ) {
		return new WP_Error(
			'wp_mem_invalid_parent',
			__( 'The selected parent page is unavailable.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( $page_id > 0 ) {
		$cursor  = $parent_id;
		$visited = array();
		while ( $cursor > 0 ) {
			if ( $cursor === $page_id ) {
				return new WP_Error(
					'wp_mem_parent_cycle',
					__( 'Cannot move a page underneath one of its descendants.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			if ( isset( $visited[ $cursor ] ) ) {
				break;
			}
			$visited[ $cursor ] = true;
			$node               = get_post( $cursor );
			$cursor             = ( $node instanceof WP_Post ) ? (int) $node->post_parent : 0;
		}
	}

	return (int) $parent->ID;
}

/**
 * Fetch an authorized document payload via /wp-mem/v1/document/{id} and enrich
 * it with breadcrumb destinations, sibling menuOrder, slug, excerpt, and
 * editor-only rawContent.
 *
 * @param int $document_id Document post ID.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_read_document( int $document_id ): array|WP_Error {
	$payload = wp_mem_mcp_request( 'GET', '/document/' . $document_id );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}

	$post = wp_mem_document_get_page( $document_id );
	if ( null === $post ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$payload['slug']          = (string) $post->post_name;
	$payload['menuOrder']     = (int) $post->menu_order;
	$payload['excerpt']       = (string) $post->post_excerpt;
	$payload['commentStatus'] = (string) $post->comment_status;
	$payload['isPublic']      = in_array( $post->post_status, array( 'publish', 'future' ), true )
		&& 'public' === ( $payload['visibility'] ?? 'public' );
	$payload['workspaceUrl']  = wp_mem_mcp_pages_workspace_url( (int) $post->ID );
	$payload['ancestors']     = wp_mem_mcp_pages_breadcrumbs( $post );
	$payload['children']      = 'page' === $post->post_type ? wp_mem_mcp_pages_direct_children( (int) $post->ID ) : array();

	// Expose raw block markup strictly to authorized editors (native or page-scoped edit grant).
	if ( ! empty( $payload['canEdit'] ) ) {
		$payload['rawContent'] = (string) $post->post_content;
	} else {
		unset( $payload['rawContent'] );
	}

	return $payload;
}

/**
 * Permission callback for create-document.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_create_document( array $input ): bool|WP_Error {
	$post_type = isset( $input['postType'] ) ? (string) $input['postType'] : 'page';
	if ( ! in_array( $post_type, array( 'page', 'post' ), true ) ) {
		return new WP_Error(
			'wp_mem_invalid_post_type',
			__( 'Only pages and posts can be created.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$type = get_post_type_object( $post_type );
	if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to create this type of content.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$publishing = in_array( $input['status'] ?? 'draft', array( 'publish', 'private' ), true );
	if ( ( $publishing || ! empty( $input['public'] ) || isset( $input['visibility'] ) ) && ! current_user_can( $type->cap->publish_posts ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to publish this type of content.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute callback for create-document.
 *
 * Enforces validated parent nesting, private-by-default first publication, and
 * explicit authorized public publishing.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_create_document( array $input ): array|WP_Error {
	$post_type = isset( $input['postType'] ) ? (string) $input['postType'] : 'page';
	$type      = get_post_type_object( $post_type );
	if ( ! $type || ! in_array( $post_type, array( 'page', 'post' ), true ) ) {
		return new WP_Error(
			'wp_mem_invalid_post_type',
			__( 'Only pages and posts can be created.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$status          = isset( $input['status'] ) ? (string) $input['status'] : 'draft';
	$has_public_flag = array_key_exists( 'public', $input );
	$explicit_public = $has_public_flag && true === $input['public'];

	if ( isset( $input['visibility'] ) && ( $has_public_flag || ( 'private' === $status && 'private' !== $input['visibility'] ) ) ) {
		return new WP_Error( 'wp_mem_invalid_visibility', __( 'Use visibility without a conflicting status or public flag.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( $explicit_public && 'publish' !== $status ) {
		return new WP_Error(
			'wp_mem_invalid_visibility',
			__( 'Set status to "publish" when requesting public visibility.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$initial_access = 'inherit';
	if ( array_key_exists( 'initialAccess', $input ) ) {
		$initial_access = function_exists( 'wp_mem_initial_access_normalize_choice' )
			? wp_mem_initial_access_normalize_choice( $input['initialAccess'] )
			: '';
		if ( '' === $initial_access ) {
			return new WP_Error(
				'wp_mem_invalid_initial_access',
				__( 'initialAccess must be inherit or private.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		if ( 'private' === $initial_access && ( $explicit_public || 'private' !== ( $input['visibility'] ?? 'private' ) ) ) {
			return new WP_Error(
				'wp_mem_invalid_visibility',
				__( 'A private initial audience cannot be combined with broader visibility.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	$parent_id = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	if ( 'post' === $post_type && $parent_id > 0 ) {
		return new WP_Error(
			'wp_mem_invalid_parent',
			__( 'Only pages can have a parent page.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$valid_parent = 'page' === $post_type ? wp_mem_mcp_pages_validate_parent( $parent_id ) : 0;
	if ( is_wp_error( $valid_parent ) ) {
		return $valid_parent;
	}

	$menu_order = 0;
	if ( array_key_exists( 'menuOrder', $input ) ) {
		if ( 'page' !== $post_type ) {
			return new WP_Error(
				'wp_mem_invalid_menu_order',
				__( 'Sibling ordering applies only to pages.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$menu_order = (int) $input['menuOrder'];
	}

	$postarr = array(
		'post_type'    => $post_type,
		'post_status'  => $status,
		'post_title'   => isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '',
		'post_content' => isset( $input['content'] ) ? (string) $input['content'] : '',
		'post_parent'  => $valid_parent,
		'menu_order'   => $menu_order,
	);

	if ( array_key_exists( 'excerpt', $input ) ) {
		$postarr['post_excerpt'] = sanitize_textarea_field( (string) $input['excerpt'] );
	}
	if ( array_key_exists( 'commentStatus', $input ) ) {
		$postarr['comment_status'] = (string) $input['commentStatus'];
	}

	$slashed = wp_slash( $postarr );
	if ( isset( $input['visibility'] ) ) {
		$slashed = wp_mem_apply_document_visibility( $slashed, $input['visibility'] );
	} elseif ( 'publish' === $status ) {
		// Pass strict boolean to wp_mem_default_visibility (includes/visibility.php).
		$slashed['wp_mem_public'] = $explicit_public;
	}

	if ( 'page' === $post_type && function_exists( 'wp_mem_initial_access_with_create_override' ) ) {
		$post_id = wp_mem_initial_access_with_create_override(
			'private' === $initial_access,
			static fn() => wp_insert_post( $slashed, true )
		);
	} else {
		$post_id = wp_insert_post( $slashed, true );
	}
	if ( is_wp_error( $post_id ) ) {
		return new WP_Error(
			'wp_mem_document_create_failed',
			__( 'Could not create document.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	return wp_mem_mcp_pages_read_document( (int) $post_id );
}

/**
 * Permission callback for update-document.
 *
 * Allows per-object edit capability (including explicit page-scoped sharing edit grants)
 * while restricting visibility, reparenting, ordering, and comment controls to native editors.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_update_document( array $input ): bool|WP_Error {
	$document_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	$post        = wp_mem_document_get_page( $document_id );

	if ( null === $post || wp_mem_mcp_pages_is_record( $document_id ) || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) || ! wp_mem_document_can_edit( $post ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to edit this document.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( isset( $input['authorId'] ) && ! wp_mem_can_assign_page_author( $post ) ) {
		return new WP_Error( 'wp_mem_author_forbidden', __( 'You cannot reassign this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$native_only_keys = array( 'status', 'public', 'visibility', 'parentId', 'menuOrder', 'commentStatus' );
	$needs_native     = false;
	foreach ( $native_only_keys as $key ) {
		if ( array_key_exists( $key, $input ) ) {
			$needs_native = true;
			break;
		}
	}

	if ( $needs_native && ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to change visibility, hierarchy, or settings on this document.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$publishing = in_array( $input['status'] ?? '', array( 'publish', 'private' ), true );
	if ( ( $publishing || isset( $input['visibility'] ) || isset( $input['public'] ) )
		&& ! wp_mem_can_choose_visibility( $post->ID, get_current_user_id() ) ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You cannot change visibility.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	return true;
}

/**
 * Execute callback for update-document.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_update_document( array $input ): array|WP_Error {
	$allowed = wp_mem_mcp_pages_can_update_document( $input );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$document_id = (int) $input['pageId'];
	$post        = wp_mem_document_get_page( $document_id );

	$mutable_keys = array( 'authorId', 'title', 'content', 'excerpt', 'status', 'public', 'visibility', 'parentId', 'menuOrder', 'commentStatus' );
	$has_change   = false;
	foreach ( $mutable_keys as $key ) {
		if ( array_key_exists( $key, $input ) ) {
			$has_change = true;
			break;
		}
	}
	if ( ! $has_change ) {
		return new WP_Error(
			'wp_mem_empty_update',
			__( 'Provide at least one field to update.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$update = array( 'ID' => (int) $post->ID );
	if ( isset( $input['authorId'] ) ) {
		$allowed = wp_mem_validate_page_author( $post, (int) $input['authorId'] );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$update['post_author'] = (int) $input['authorId'];
	}

	if ( array_key_exists( 'title', $input ) ) {
		$update['post_title'] = sanitize_text_field( (string) $input['title'] );
	}
	if ( array_key_exists( 'content', $input ) ) {
		$update['post_content'] = (string) $input['content'];
	}
	if ( array_key_exists( 'excerpt', $input ) ) {
		$update['post_excerpt'] = sanitize_textarea_field( (string) $input['excerpt'] );
	}
	if ( array_key_exists( 'commentStatus', $input ) ) {
		$update['comment_status'] = (string) $input['commentStatus'];
	}

	if ( array_key_exists( 'parentId', $input ) ) {
		if ( 'page' !== $post->post_type || wp_mem_mcp_pages_is_record( (int) $post->ID ) ) {
			return new WP_Error(
				'wp_mem_invalid_parent',
				__( 'Only pages can have a parent page.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$valid_parent = wp_mem_mcp_pages_validate_parent( (int) $input['parentId'], (int) $post->ID );
		if ( is_wp_error( $valid_parent ) ) {
			return $valid_parent;
		}
		$update['post_parent'] = $valid_parent;
	}

	if ( array_key_exists( 'menuOrder', $input ) ) {
		if ( 'page' !== $post->post_type || wp_mem_mcp_pages_is_record( (int) $post->ID ) ) {
			return new WP_Error(
				'wp_mem_invalid_menu_order',
				__( 'Sibling ordering applies only to pages.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$update['menu_order'] = (int) $input['menuOrder'];
	}

	if ( isset( $input['visibility'] ) || array_key_exists( 'status', $input ) || array_key_exists( 'public', $input ) ) {
		if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) || wp_mem_mcp_pages_is_record( $document_id ) ) {
			return new WP_Error(
				'wp_mem_invalid_visibility',
				__( 'Visibility changes are only supported on pages and posts.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$has_status      = array_key_exists( 'status', $input );
		$target_status   = $has_status ? (string) $input['status'] : (string) $post->post_status;
		$has_public      = array_key_exists( 'public', $input );
		$wants_public    = $has_public && true === $input['public'];
		if ( isset( $input['visibility'] ) && ( $has_public || ( 'private' === ( $input['status'] ?? '' ) && 'private' !== $input['visibility'] ) ) ) {
			return new WP_Error( 'wp_mem_invalid_visibility', __( 'Use visibility without a conflicting status or public flag.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		if ( $wants_public && 'publish' !== $target_status ) {
			return new WP_Error(
				'wp_mem_invalid_visibility',
				__( 'Specify status "publish" together with public: true to publish publicly.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( $has_status ) {
			$update['post_status'] = $target_status;
		}
		if ( isset( $input['visibility'] ) || $has_public || in_array( $target_status, array( 'publish', 'private' ), true ) ) {
			$audience = $input['visibility'] ?? wp_mem_document_visibility( $post );
			if ( $has_public ) {
				$audience = $wants_public ? 'public' : 'private';
			} elseif ( $has_status && 'private' === $target_status ) {
				$audience = 'private';
			}
			$update = wp_mem_apply_document_visibility( $update, $audience );
		}
	}

	$slashed = wp_slash( $update );

	$result = wp_update_post( $slashed, true );
	if ( is_wp_error( $result ) ) {
		return new WP_Error(
			'wp_mem_document_update_failed',
			__( 'Could not save document changes.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$payload = wp_mem_mcp_pages_read_document( $document_id );
	if ( ! is_wp_error( $payload ) ) {
		return $payload;
	}

	$fresh = wp_mem_document_get_page( $document_id );
	if ( null === $fresh || wp_mem_permissions_can_read_document( $fresh, null, WP_Mem_Document_Read_Policy::Document ) ) {
		return $payload;
	}

	return array(
		'id'      => (int) $fresh->ID,
		'ownerId' => (int) $fresh->post_author,
		'status'  => (string) $fresh->post_status,
	);
}

/**
 * Permission callback for get-page-hierarchy.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_read_hierarchy( array $input ): bool|WP_Error {
	$parent_id = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	if ( $parent_id <= 0 ) {
		return true;
	}

	$post = wp_mem_document_get_page( $parent_id );
	if ( null === $post || 'page' !== $post->post_type || wp_mem_mcp_pages_is_record( (int) $post->ID ) ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return wp_mem_mcp_pages_unavailable_document_error( $parent_id );
}

/**
 * Recursively serialize accessible page tree nodes with cycle protection and depth bounds.
 *
 * @param int                                 $parent_id    Current parent page ID.
 * @param array<int, array<int, WP_Post>>     $children_map Map of parent ID to ordered child posts.
 * @param array<int, int>                     $effective_parents Map of page ID to readable parent ID.
 * @param int                                 $depth        Current nesting depth (1-based).
 * @param int                                 $max_depth    Maximum nesting depth.
 * @param array<int, bool>                    $visited      Visited page IDs along current path.
 * @param int                                 $count        Running count of serialized nodes.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_pages_build_tree_nodes(
	int $parent_id,
	array $children_map,
	array $effective_parents,
	int $depth,
	int $max_depth,
	array $visited,
	int &$count
): array {
	if ( $depth > $max_depth || empty( $children_map[ $parent_id ] ) ) {
		return array();
	}

	$nodes = array();
	foreach ( $children_map[ $parent_id ] as $post ) {
		$id = (int) $post->ID;
		if ( isset( $visited[ $id ] ) ) {
			continue;
		}
		++$count;
		$next_visited        = $visited;
		$next_visited[ $id ] = true;

		$nodes[] = array(
			'id'           => $id,
			'title'        => wp_mem_document_safe_title( $post ),
			'status'       => (string) $post->post_status,
			'parentId'     => $effective_parents[ $id ] ?? 0,
			'menuOrder'    => (int) $post->menu_order,
			'canEdit'      => wp_mem_document_can_edit( $post ),
			'workspaceUrl' => wp_mem_mcp_pages_workspace_url( $id ),
			'children'     => wp_mem_mcp_pages_build_tree_nodes(
				$id,
				$children_map,
				$effective_parents,
				$depth + 1,
				$max_depth,
				$next_visited,
				$count
			),
		);
	}

	return $nodes;
}

/**
 * Execute callback for get-page-hierarchy.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_get_hierarchy( array $input ): array|WP_Error {
	$parent_id = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	$max_depth = isset( $input['maxDepth'] ) ? (int) $input['maxDepth'] : 10;

	$ancestors = array();
	if ( $parent_id > 0 ) {
		$root_post = wp_mem_document_get_page( $parent_id );
		if ( null === $root_post || 'page' !== $root_post->post_type || wp_mem_mcp_pages_is_record( (int) $root_post->ID ) || ! wp_mem_permissions_can_read_document( $root_post, null, WP_Mem_Document_Read_Policy::Document ) ) {
			return new WP_Error(
				'wp_mem_document_unavailable',
				__( 'This page is not available.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		$ancestors = wp_mem_mcp_pages_breadcrumbs( $root_post );
	}

	$query_args = array(
		'post_type'              => 'page',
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
	);

	$candidates = function_exists( 'wp_mem_workspace_posts' )
		? wp_mem_workspace_posts( $query_args )
		: get_posts( $query_args + array( 'posts_per_page' => 250 ) );

	$accessible = array();
	$ordered    = array();
	foreach ( $candidates as $post ) {
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
			continue;
		}
		$id = (int) $post->ID;
		if ( wp_mem_mcp_pages_is_record( $id ) || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}
		$accessible[ $id ] = $post;
		$ordered[]         = $post;
	}

	// Resolve effective readable parents and break cycles in corrupted data.
	$raw_parents = array();
	foreach ( $ordered as $post ) {
		$id  = (int) $post->ID;
		$pid = (int) $post->post_parent;
		if ( $pid === $id || ! isset( $accessible[ $pid ] ) ) {
			$pid = 0;
		}
		$raw_parents[ $id ] = $pid;
	}

	$effective_parents = array();
	$children_map      = array();
	foreach ( $ordered as $post ) {
		$id      = (int) $post->ID;
		$pid     = $raw_parents[ $id ];
		$cursor  = $pid;
		$visited = array( $id => true );
		while ( $cursor > 0 ) {
			if ( isset( $visited[ $cursor ] ) ) {
				$pid = 0;
				break;
			}
			$visited[ $cursor ] = true;
			$cursor             = $raw_parents[ $cursor ] ?? 0;
		}
		$effective_parents[ $id ] = $pid;
		if ( ! isset( $children_map[ $pid ] ) ) {
			$children_map[ $pid ] = array();
		}
		$children_map[ $pid ][] = $post;
	}

	$count   = 0;
	$visited = $parent_id > 0 ? array( $parent_id => true ) : array();
	$pages   = wp_mem_mcp_pages_build_tree_nodes(
		$parent_id,
		$children_map,
		$effective_parents,
		1,
		$max_depth,
		$visited,
		$count
	);

	return array(
		'parentId'  => $parent_id,
		'ancestors' => $ancestors,
		'total'     => $count,
		'pages'     => $pages,
	);
}

/**
 * Permission callback for move-page.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_move_page( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	$page    = wp_mem_document_get_page( $page_id );

	if ( null === $page || 'page' !== $page->post_type || wp_mem_mcp_pages_is_record( (int) $page->ID )
		|| in_array( $page->post_status, array( 'trash', 'inherit' ), true )
		|| ! current_user_can( 'edit_post', $page->ID ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to move this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute callback for move-page.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_move_page( array $input ): array|WP_Error {
	$page_id   = (int) $input['pageId'];
	$parent_id = (int) $input['parentId'];
	$page      = wp_mem_document_get_page( $page_id );

	if ( null === $page || 'page' !== $page->post_type || wp_mem_mcp_pages_is_record( (int) $page->ID )
		|| ! current_user_can( 'edit_post', $page->ID ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to move this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$valid_parent = wp_mem_mcp_pages_validate_parent( $parent_id, $page_id );
	if ( is_wp_error( $valid_parent ) ) {
		return $valid_parent;
	}

	$previous_parent_id = 0;
	if ( (int) $page->post_parent > 0 ) {
		$prev_parent = wp_mem_document_get_page( (int) $page->post_parent );
		if ( null !== $prev_parent && 'page' === $prev_parent->post_type && wp_mem_permissions_can_read_document( $prev_parent, null, WP_Mem_Document_Read_Policy::Document ) ) {
			$previous_parent_id = (int) $prev_parent->ID;
		}
	}

	$update = array(
		'ID'          => $page_id,
		'post_parent' => $valid_parent,
	);
	if ( array_key_exists( 'menuOrder', $input ) ) {
		$update['menu_order'] = (int) $input['menuOrder'];
	}

	$result = wp_update_post( wp_slash( $update ), true );
	if ( is_wp_error( $result ) ) {
		return new WP_Error(
			'wp_mem_move_failed',
			__( 'Could not move page.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$updated = wp_mem_document_get_page( $page_id );
	if ( null === $updated ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	return array(
		'id'               => (int) $updated->ID,
		'title'            => wp_mem_document_safe_title( $updated ),
		'previousParentId' => $previous_parent_id,
		'parentId'         => $valid_parent,
		'menuOrder'        => (int) $updated->menu_order,
		'slug'             => (string) $updated->post_name,
		'permalink'        => (string) get_permalink( $updated ),
		'workspaceUrl'     => wp_mem_mcp_pages_workspace_url( (int) $updated->ID ),
		'ancestors'        => wp_mem_mcp_pages_breadcrumbs( $updated ),
		'children'         => wp_mem_mcp_pages_direct_children( (int) $updated->ID ),
	);
}

/**
 * Permission callback for reorder-pages.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_reorder_pages( array $input ): bool|WP_Error {
	$parent_id = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	if ( $parent_id > 0 ) {
		$valid_parent = wp_mem_mcp_pages_validate_parent( $parent_id );
		if ( is_wp_error( $valid_parent ) ) {
			return $valid_parent;
		}
	}

	$page_ids = isset( $input['pageIds'] ) && is_array( $input['pageIds'] ) ? $input['pageIds'] : array();
	foreach ( $page_ids as $raw_id ) {
		$id   = (int) $raw_id;
		$post = wp_mem_document_get_page( $id );
		if ( null === $post || 'page' !== $post->post_type || wp_mem_mcp_pages_is_record( $id )
			|| in_array( $post->post_status, array( 'trash', 'inherit' ), true )
			|| ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error(
				'wp_mem_document_forbidden',
				__( 'You do not have permission to reorder one or more of the specified pages.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Execute callback for reorder-pages.
 *
 * Atomically validates all sibling page IDs before writing any menu_order changes.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_reorder_pages( array $input ): array|WP_Error {
	$parent_id = (int) $input['parentId'];
	$page_ids  = $input['pageIds'];

	$valid_parent = wp_mem_mcp_pages_validate_parent( $parent_id );
	if ( is_wp_error( $valid_parent ) ) {
		return $valid_parent;
	}

	$seen   = array();
	$staged = array();
	foreach ( $page_ids as $raw_id ) {
		$id = (int) $raw_id;
		if ( isset( $seen[ $id ] ) ) {
			return new WP_Error(
				'wp_mem_duplicate_page_id',
				__( 'Each sibling page ID may appear only once.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$seen[ $id ] = true;

		$post = wp_mem_document_get_page( $id );
		if ( null === $post || 'page' !== $post->post_type || wp_mem_mcp_pages_is_record( $id )
			|| in_array( $post->post_status, array( 'trash', 'inherit' ), true )
			|| ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error(
				'wp_mem_document_forbidden',
				__( 'You do not have permission to reorder one or more of the specified pages.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		if ( (int) $post->post_parent !== $valid_parent ) {
			return new WP_Error(
				'wp_mem_not_sibling',
				__( 'All pages in pageIds must be direct children of the specified parentId.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$staged[] = $id;
	}

	foreach ( $staged as $index => $id ) {
		$result = wp_update_post(
			array(
				'ID'         => $id,
				'menu_order' => $index + 1,
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				'wp_mem_reorder_failed',
				__( 'Could not update page order.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
	}

	return array(
		'parentId' => $valid_parent,
		'pages'    => wp_mem_mcp_pages_direct_children( $valid_parent ),
	);
}

/**
 * Permission callback for duplicate-page.
 *
 * Enforces feature #23 source, parent, and creation checks alongside document
 * password-lock and record exclusions.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_duplicate_page( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	$source  = wp_mem_document_get_page( $page_id );

	if ( null === $source || 'page' !== $source->post_type || wp_mem_mcp_pages_is_record( $page_id )
		|| ! wp_mem_permissions_can_read_document( $source, null, WP_Mem_Document_Read_Policy::Document )
		|| ! function_exists( 'wp_mem_feature_23_can_duplicate_page' )
		|| ! wp_mem_feature_23_can_duplicate_page( $source, get_current_user_id() ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You are not allowed to duplicate this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( array_key_exists( 'parentId', $input ) ) {
		$valid_parent = wp_mem_mcp_pages_validate_parent( (int) $input['parentId'] );
		if ( is_wp_error( $valid_parent ) ) {
			return $valid_parent;
		}
	}

	return true;
}

/**
 * Execute callback for duplicate-page.
 *
 * Delegates to POST /wp-mem/v1/pages/{id}/duplicate so block IDs, unique slugs,
 * allowed metadata, and privacy restrictions follow the exact plugin workflow.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_duplicate_page( array $input ): array|WP_Error {
	$page_id = (int) $input['pageId'];

	$override_parent = null;
	if ( array_key_exists( 'parentId', $input ) ) {
		$valid_parent = wp_mem_mcp_pages_validate_parent( (int) $input['parentId'] );
		if ( is_wp_error( $valid_parent ) ) {
			return $valid_parent;
		}
		$override_parent = $valid_parent;
	}

	$result = wp_mem_mcp_request( 'POST', '/pages/' . $page_id . '/duplicate' );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$new_id = isset( $result['id'] ) ? (int) $result['id'] : 0;
	if ( $new_id <= 0 ) {
		return new WP_Error(
			'wp_mem_duplicate_failed',
			__( 'Could not duplicate page.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	if ( null !== $override_parent && $override_parent !== (int) ( $result['parentId'] ?? 0 ) ) {
		$new_post  = get_post( $new_id );
		$base_slug = $new_post instanceof WP_Post && '' !== $new_post->post_name
			? $new_post->post_name
			: sanitize_title( (string) ( $result['title'] ?? 'copy' ) );
		$new_slug  = wp_unique_post_slug( $base_slug, $new_id, 'publish', 'page', $override_parent );
		$updated   = wp_update_post(
			wp_slash(
				array(
					'ID'          => $new_id,
					'post_parent' => $override_parent,
					'post_name'   => $new_slug,
				)
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return new WP_Error(
				'wp_mem_duplicate_failed',
				__( 'Could not place duplicated page under destination parent.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
		$reloaded           = get_post( $new_id );
		$result['parentId'] = $override_parent;
		$result['slug']     = $reloaded instanceof WP_Post ? (string) $reloaded->post_name : $new_slug;
	}

	$created = wp_mem_document_get_page( $new_id );

	return array(
		'id'           => $new_id,
		'sourceId'     => $page_id,
		'title'        => $created ? wp_mem_document_safe_title( $created ) : (string) ( $result['title'] ?? '' ),
		'slug'         => (string) ( $result['slug'] ?? '' ),
		'status'       => (string) ( $result['status'] ?? 'draft' ),
		'parentId'     => (int) ( $result['parentId'] ?? 0 ),
		'editUrl'      => (string) ( $result['editUrl'] ?? '' ),
		'workspaceUrl' => wp_mem_mcp_pages_workspace_url( $new_id ),
	);
}

/**
 * Permission callback for get-backlinks.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_get_backlinks( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	$post    = wp_mem_document_get_page( $page_id );

	if ( null === $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) || wp_mem_mcp_pages_is_record( $page_id )
		|| ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document )
		|| ! function_exists( 'wp_mem_feature_26_user_can_view_page' )
		|| ! wp_mem_feature_26_user_can_view_page( $post, get_current_user_id() ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You are not allowed to view backlinks for this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute callback for get-backlinks.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_get_backlinks( array $input ): array|WP_Error {
	$page_id = (int) $input['pageId'];
	$result  = wp_mem_mcp_request( 'GET', '/pages/' . $page_id . '/backlinks' );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$items = array();
	foreach ( (array) ( $result['backlinks'] ?? array() ) as $item ) {
		$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		if ( $id <= 0 ) {
			continue;
		}
		$items[] = array(
			'id'           => $id,
			'title'        => (string) ( $item['title'] ?? '' ),
			'url'          => (string) ( $item['url'] ?? '' ),
			'workspaceUrl' => wp_mem_mcp_pages_workspace_url( $id ),
		);
	}

	return array(
		'pageId'    => $page_id,
		'count'     => count( $items ),
		'backlinks' => $items,
	);
}

/**
 * Permission callback for get-block-link.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_get_block_link( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	$post    = wp_mem_document_get_page( $page_id );

	if ( null === $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) || wp_mem_mcp_pages_is_record( $page_id )
		|| ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document )
		|| ! function_exists( 'wp_mem_feature_27_user_can_view_page' )
		|| ! wp_mem_feature_27_user_can_view_page( $post, get_current_user_id() ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You are not allowed to access this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute callback for get-block-link.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_get_block_link( array $input ): array|WP_Error {
	$page_id  = (int) $input['pageId'];
	$block_id = sanitize_html_class( (string) $input['blockId'] );
	if ( '' === $block_id ) {
		return new WP_Error(
			'wp_mem_invalid_block_id',
			__( 'A valid block identifier is required.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$result = wp_mem_mcp_request(
		'GET',
		'/pages/' . $page_id . '/block-link',
		array( 'block_id' => $block_id )
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return array(
		'pageId'       => (int) ( $result['pageId'] ?? $page_id ),
		'blockId'      => (string) ( $result['blockId'] ?? $block_id ),
		'anchor'       => (string) ( $result['anchor'] ?? '' ),
		'href'         => (string) ( $result['href'] ?? '' ),
		'workspaceUrl' => wp_mem_mcp_pages_workspace_url( (int) ( $result['pageId'] ?? $page_id ) ),
	);
}

/**
 * Validate and normalize a local site deep-link URL or site-relative path.
 *
 * Rejects external hosts, protocol-relative URLs, and non-HTTP(S) schemes.
 *
 * @param string $raw_href Caller-supplied deep link.
 * @return string|WP_Error Normalized local URL or WP_Error.
 */
function wp_mem_mcp_pages_normalize_local_href( string $raw_href ): string|WP_Error {
	$href = trim( $raw_href );
	if ( '' === $href || '#' === $href[0] || str_starts_with( $href, '//' ) ) {
		return new WP_Error(
			'wp_mem_invalid_link',
			__( 'Provide a valid local page link with a block anchor.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( '/' === $href[0] ) {
		return home_url( $href );
	}
	if ( '?' === $href[0] ) {
		return home_url( '/' . $href );
	}

	$parsed = wp_parse_url( $href );
	if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
		return new WP_Error(
			'wp_mem_invalid_link',
			__( 'Provide a valid local page link with a block anchor.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$scheme = strtolower( (string) $parsed['scheme'] );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return new WP_Error(
			'wp_mem_invalid_link',
			__( 'Only local HTTP(S) page links can be resolved.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$home      = wp_parse_url( home_url( '/' ) );
	$home_host = is_array( $home ) && ! empty( $home['host'] ) ? strtolower( (string) $home['host'] ) : '';
	if ( '' === $home_host || strtolower( (string) $parsed['host'] ) !== $home_host ) {
		return new WP_Error(
			'wp_mem_invalid_link',
			__( 'Only links to pages on this site can be resolved.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$home_port = is_array( $home ) && isset( $home['port'] ) ? (int) $home['port'] : null;
	$url_port  = isset( $parsed['port'] ) ? (int) $parsed['port'] : null;
	if ( null !== $home_port && null !== $url_port && $home_port !== $url_port ) {
		return new WP_Error(
			'wp_mem_invalid_link',
			__( 'Only links to pages on this site can be resolved.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	return $href;
}

/**
 * Permission callback for resolve-block-link.
 *
 * Enforces local-URL validation and page view access before block lookup.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_pages_can_resolve_block_link( array $input ): bool|WP_Error {
	$raw_href   = isset( $input['href'] ) ? (string) $input['href'] : '';
	$normalized = wp_mem_mcp_pages_normalize_local_href( $raw_href );
	if ( is_wp_error( $normalized ) ) {
		// Let execute_callback return the 400 validation error for non-local/malformed links.
		return true;
	}

	if ( ! function_exists( 'wp_mem_feature_27_find_page_id_from_href' ) || ! function_exists( 'wp_mem_feature_27_user_can_view_page' ) ) {
		return new WP_Error(
			'wp_mem_unavailable',
			__( 'Block link resolution is unavailable.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$page_id = wp_mem_feature_27_find_page_id_from_href( $normalized );
	if ( $page_id <= 0 ) {
		return true;
	}

	$post = wp_mem_document_get_page( $page_id );
	if ( null === $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) || wp_mem_mcp_pages_is_record( $page_id )
		|| ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document )
		|| ! wp_mem_feature_27_user_can_view_page( $post, get_current_user_id() ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You are not allowed to access this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute callback for resolve-block-link.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_resolve_block_link( array $input ): array|WP_Error {
	$normalized = wp_mem_mcp_pages_normalize_local_href( (string) $input['href'] );
	if ( is_wp_error( $normalized ) ) {
		return $normalized;
	}

	$result = wp_mem_mcp_request(
		'GET',
		'/resolve-block-link',
		array( 'href' => $normalized )
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$page_id = (int) ( $result['pageId'] ?? 0 );

	return array(
		'pageId'       => $page_id,
		'blockId'      => (string) ( $result['blockId'] ?? '' ),
		'blockIndex'   => (int) ( $result['blockIndex'] ?? 0 ),
		'blockType'    => (string) ( $result['blockType'] ?? '' ),
		'anchor'       => (string) ( $result['anchor'] ?? '' ),
		'workspaceUrl' => wp_mem_mcp_pages_workspace_url( $page_id ),
	);
}

/**
 * Extract visible text from a DOMNode subtree while ignoring comments and non-visible elements.
 *
 * @param DOMNode $node                 DOM node to inspect.
 * @param bool    $skip_auto_backlinks  Whether to exclude auto-appended backlinks aside.
 */
function wp_mem_mcp_pages_dom_visible_text( DOMNode $node, bool $skip_auto_backlinks ): string {
	$ignored_tags = array( 'script', 'style', 'template', 'noscript', 'iframe', 'object', 'embed', 'svg', 'math' );
	$block_tags   = array(
		'p', 'div', 'section', 'article', 'aside', 'header', 'footer', 'nav', 'main',
		'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre',
		'figure', 'figcaption', 'details', 'summary', 'table', 'thead', 'tbody', 'tfoot',
		'tr', 'td', 'th', 'dl', 'dt', 'dd', 'hr',
	);

	if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) {
		return (string) $node->nodeValue;
	}

	if ( XML_ELEMENT_NODE !== $node->nodeType ) {
		return '';
	}

	$tag = strtolower( $node->nodeName );
	if ( in_array( $tag, $ignored_tags, true ) ) {
		return '';
	}
	if ( 'br' === $tag ) {
		return "\n";
	}
	if ( $skip_auto_backlinks && 'aside' === $tag && $node instanceof DOMElement ) {
		$class_attr = ' ' . strtolower( (string) $node->getAttribute( 'class' ) ) . ' ';
		if ( false !== strpos( $class_attr, ' wp-mem-backlinks ' ) ) {
			return '';
		}
	}

	$parts = array();
	foreach ( $node->childNodes as $child ) {
		$chunk = wp_mem_mcp_pages_dom_visible_text( $child, $skip_auto_backlinks );
		if ( '' === $chunk ) {
			continue;
		}
		$is_block_child = XML_ELEMENT_NODE === $child->nodeType && in_array( strtolower( $child->nodeName ), $block_tags, true );
		if ( $is_block_child && ! empty( $parts ) ) {
			$prev = $parts[ count( $parts ) - 1 ];
			if ( '' !== $prev && "\n" !== substr( $prev, -1 ) && "\n" !== $chunk[0] ) {
				$parts[] = "\n";
			}
		}
		$parts[] = $chunk;
		if ( $is_block_child && "\n" !== substr( $chunk, -1 ) ) {
			$parts[] = "\n";
		}
	}

	return implode( '', $parts );
}

/**
 * Extract ordered visible text segments from sanitized document HTML.
 *
 * Each segment represents a top-level rendered block with its optional anchor ID.
 *
 * @param string $html                Sanitized document HTML from /wp-mem/v1/document/{id}.
 * @param bool   $skip_auto_backlinks Whether to exclude auto-appended backlinks aside.
 * @return array<int, array{blockIndex: int, anchor: string, text: string}>
 */
function wp_mem_mcp_pages_extract_visible_segments( string $html, bool $skip_auto_backlinks ): array {
	$html = trim( $html );
	if ( '' === $html ) {
		return array();
	}

	$segments = array();

	if ( class_exists( 'DOMDocument' ) ) {
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$doc->loadHTML(
			'<?xml encoding="utf-8" ?><div>' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$wrapper = $doc->getElementsByTagName( 'div' )->item( 0 );
		if ( $wrapper instanceof DOMElement ) {
			$block_index = 0;
			foreach ( $wrapper->childNodes as $child ) {
				if ( XML_COMMENT_NODE === $child->nodeType ) {
					continue;
				}
				if ( $skip_auto_backlinks && $child instanceof DOMElement && 'aside' === strtolower( $child->nodeName ) ) {
					$class_attr = ' ' . strtolower( (string) $child->getAttribute( 'class' ) ) . ' ';
					if ( false !== strpos( $class_attr, ' wp-mem-backlinks ' ) ) {
						continue;
					}
				}

				$text = wp_mem_mcp_pages_dom_visible_text( $child, $skip_auto_backlinks );
				$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
				$text = trim( (string) preg_replace( "/\n{2,}/", "\n", $text ) );
				if ( '' === $text ) {
					continue;
				}

				$anchor = '';
				if ( $child instanceof DOMElement && $child->hasAttribute( 'id' ) ) {
					$anchor = sanitize_html_class( (string) $child->getAttribute( 'id' ) );
				}

				$segments[] = array(
					'blockIndex' => $block_index,
					'anchor'     => $anchor,
					'text'       => $text,
				);
				++$block_index;
			}
			return $segments;
		}
	}

	// Fallback if DOMDocument is unavailable.
	$clean = $html;
	if ( $skip_auto_backlinks ) {
		$clean = (string) preg_replace( '#<aside\b[^>]*\bclass="[^"]*\bwp-mem-backlinks\b[^"]*"[^>]*>.*?</aside>#is', '', $clean );
	}
	$text = trim( html_entity_decode( wp_strip_all_tags( $clean ), ENT_QUOTES, 'UTF-8' ) );
	if ( '' !== $text ) {
		$segments[] = array(
			'blockIndex' => 0,
			'anchor'     => '',
			'text'       => $text,
		);
	}

	return $segments;
}

/**
 * Multibyte-safe string length helper.
 *
 * @param string $value Input string.
 */
function wp_mem_mcp_pages_strlen( string $value ): int {
	return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $value, 'UTF-8' ) : strlen( $value );
}

/**
 * Multibyte-safe substring helper.
 *
 * @param string   $value  Input string.
 * @param int      $start  Character offset.
 * @param int|null $length Optional character length.
 */
function wp_mem_mcp_pages_substr( string $value, int $start, ?int $length = null ): string {
	if ( function_exists( 'mb_substr' ) ) {
		return null === $length
			? (string) mb_substr( $value, $start, null, 'UTF-8' )
			: (string) mb_substr( $value, $start, $length, 'UTF-8' );
	}
	return null === $length ? substr( $value, $start ) : substr( $value, $start, $length );
}

/**
 * Multibyte-safe search helper.
 *
 * @param string $haystack       Text to search.
 * @param string $needle         Search phrase.
 * @param int    $offset         Character offset.
 * @param bool   $case_sensitive Whether search is case-sensitive.
 * @return int|false
 */
function wp_mem_mcp_pages_strpos( string $haystack, string $needle, int $offset, bool $case_sensitive ): int|bool {
	if ( $case_sensitive ) {
		return function_exists( 'mb_strpos' )
			? mb_strpos( $haystack, $needle, $offset, 'UTF-8' )
			: strpos( $haystack, $needle, $offset );
	}
	return function_exists( 'mb_stripos' )
		? mb_stripos( $haystack, $needle, $offset, 'UTF-8' )
		: stripos( $haystack, $needle, $offset );
}

/**
 * Execute callback for find-in-document (#34).
 *
 * Searches only the viewer-authorized sanitized visible text of the document.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_pages_find_in_document( array $input ): array|WP_Error {
	$document_id    = (int) $input['pageId'];
	$query          = (string) $input['query'];
	$case_sensitive = ! empty( $input['caseSensitive'] );
	$context_chars  = isset( $input['contextChars'] ) ? (int) $input['contextChars'] : 40;
	$limit          = isset( $input['limit'] ) ? (int) $input['limit'] : 100;
	$direction      = isset( $input['direction'] ) ? (string) $input['direction'] : 'search';
	$current_index  = array_key_exists( 'currentIndex', $input ) ? (int) $input['currentIndex'] : null;

	if ( '' === trim( $query ) ) {
		return new WP_Error(
			'wp_mem_invalid_query',
			__( 'Search query must contain at least one non-whitespace character.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$payload = wp_mem_mcp_request( 'GET', '/document/' . $document_id );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}

	$post                  = wp_mem_document_get_page( $document_id );
	$has_backlinks_block   = $post instanceof WP_Post && function_exists( 'has_block' ) && has_block( 'wp-mem/backlinks', $post );
	$segments              = wp_mem_mcp_pages_extract_visible_segments( (string) ( $payload['html'] ?? '' ), ! $has_backlinks_block );
	$needle_len            = wp_mem_mcp_pages_strlen( $query );
	$matches               = array();
	$total                 = 0;
	$document_offset       = 0;

	foreach ( $segments as $segment_idx => $segment ) {
		if ( $segment_idx > 0 ) {
			// Account for single newline boundary between rendered blocks.
			++$document_offset;
		}
		$text     = $segment['text'];
		$text_len = wp_mem_mcp_pages_strlen( $text );
		$offset   = 0;

		while ( $offset <= $text_len - $needle_len ) {
			$found = wp_mem_mcp_pages_strpos( $text, $query, $offset, $case_sensitive );
			if ( false === $found ) {
				break;
			}
			$end = $found + $needle_len;

			if ( count( $matches ) < $limit ) {
				$ctx_start = max( 0, $found - $context_chars );
				$ctx_end   = min( $text_len, $end + $context_chars );
				$matches[] = array(
					'index'      => $total,
					'position'   => $total + 1,
					'start'      => $document_offset + $found,
					'end'        => $document_offset + $end,
					'text'       => wp_mem_mcp_pages_substr( $text, $found, $needle_len ),
					'context'    => wp_mem_mcp_pages_substr( $text, $ctx_start, $ctx_end - $ctx_start ),
					'blockIndex' => (int) $segment['blockIndex'],
					'anchor'     => (string) $segment['anchor'],
				);
			}

			++$total;
			$offset = $end;
		}

		$document_offset += $text_len;
	}

	$active_index   = null;
	$previous_index = null;
	$next_index     = null;

	if ( $total > 0 ) {
		if ( 'search' === $direction || null === $current_index ) {
			$active_index = 0;
		} elseif ( 'previous' === $direction ) {
			$normalized   = ( ( $current_index % $total ) + $total ) % $total;
			$active_index = ( $normalized - 1 + $total ) % $total;
		} else {
			$normalized   = ( ( $current_index % $total ) + $total ) % $total;
			$active_index = ( $normalized + 1 ) % $total;
		}

		$previous_index = ( $active_index - 1 + $total ) % $total;
		$next_index     = ( $active_index + 1 ) % $total;
	}

	return array(
		'id'            => $document_id,
		'query'         => $query,
		'total'         => $total,
		'returned'      => count( $matches ),
		'truncated'     => $total > count( $matches ),
		'activeIndex'   => $active_index,
		'previousIndex' => $previous_index,
		'nextIndex'     => $next_index,
		'matches'       => $matches,
	);
}

/**
 * Shared JSON Schema for a breadcrumb ancestor item.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_pages_ancestor_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'           => wp_mem_mcp_id( 'Ancestor page ID.' ),
			'title'        => wp_mem_mcp_string( 'Safe plain-text ancestor title.' ),
			'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL for the ancestor page.' ),
		),
		array( 'id', 'title', 'workspaceUrl' )
	);
}

/**
 * Shared JSON Schema for a direct child subpage summary item.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_pages_child_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'           => wp_mem_mcp_id( 'Child page ID.' ),
			'title'        => wp_mem_mcp_string( 'Safe plain-text child title.' ),
			'status'       => wp_mem_mcp_string( 'WordPress post status.' ),
			'menuOrder'    => array( 'type' => 'integer', 'description' => 'Sibling ordering index.' ),
			'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL for the child page.' ),
		),
		array( 'id', 'title', 'status', 'menuOrder', 'workspaceUrl' )
	);
}

/**
 * Shared JSON Schema output properties for full document payloads.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_pages_document_output_schema(): array {
	return array(
		'id'                => wp_mem_mcp_id( 'Document post ID.' ),
		'postType'          => wp_mem_mcp_string( 'Document post type.', array( 'page', 'post', 'wp_mem_record' ) ),
		'title'             => wp_mem_mcp_string( 'Safe plain-text document title.' ),
		'slug'              => wp_mem_mcp_string( 'URL slug (post_name).' ),
		'canEdit'           => array( 'type' => 'boolean', 'description' => 'Whether the current user can edit this document.' ),
		'hasShares'         => array( 'type' => 'boolean', 'description' => 'Active sharing grants or links, independent of WordPress roles, publication and resharing policy.' ),
		'canNativeEdit'     => array( 'type' => 'boolean', 'description' => 'Whether the current user has native WordPress edit capability.' ),
		'canDelete'         => array( 'type' => 'boolean', 'description' => 'Whether the current user can delete this document.' ),
		'html'              => wp_mem_mcp_string( 'Sanitized rendered HTML visible to the current user.' ),
		'readerLayout'      => wp_mem_mcp_object(
			array(
				'fullWidth'  => array( 'type' => 'boolean' ),
				'titleAfter' => array( 'type' => 'boolean' ),
				'fontFamily' => wp_mem_mcp_string( 'Inherited font family preset slug.' ),
				'fontSize'   => wp_mem_mcp_string( 'Inherited font size preset slug.' ),
			)
		),
		'readerBlocks'      => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'slotId' => wp_mem_mcp_string( 'Matches data-wp-mem-reader in the sanitized HTML.' ),
					'type'   => wp_mem_mcp_string( 'Core block name.', array( 'core/tabs', 'core/math', 'core/image', 'core/embed', 'core/social-link' ) ),
					'labels' => wp_mem_mcp_list( wp_mem_mcp_string( 'Tab label in panel order.' ) ),
					'active' => array( 'type' => 'integer', 'minimum' => 0 ),
					'mathML' => wp_mem_mcp_string( 'Presentation MathML.' ),
					'ratio'  => wp_mem_mcp_string( 'Image aspect ratio.' ),
					'scale'  => wp_mem_mcp_string( 'Image fit.', array( 'cover', 'contain' ) ),
					'player' => wp_mem_mcp_string( 'Confirmed YouTube or Vimeo player.' ),
					'paths'  => wp_mem_mcp_list( wp_mem_mcp_string( 'WordPress social icon path.' ) ),
				),
				array( 'slotId', 'type' )
			)
		),
		'pdfPreviews'       => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'slotId'              => wp_mem_mcp_string( 'Per-render placeholder slot ID in html.' ),
					'attachmentId'        => wp_mem_mcp_id( 'Validated PDF attachment ID.' ),
					'url'                 => wp_mem_mcp_string( 'Same-origin delivery URL for inline PDF preview.' ),
					'downloadUrl'         => wp_mem_mcp_string( 'Download fallback URL.' ),
					'filename'            => wp_mem_mcp_string( 'Sanitized PDF filename.' ),
					'title'               => wp_mem_mcp_string( 'Accessible preview label.' ),
					'mimeType'            => wp_mem_mcp_string( 'Validated MIME type.', array( 'application/pdf' ) ),
					'height'              => array( 'type' => 'integer', 'minimum' => 100, 'maximum' => 2000 ),
					'storage'             => wp_mem_mcp_string( 'Storage backend.', array( 'protected', 'public' ) ),
					'isPrivate'           => array( 'type' => 'boolean' ),
					'publiclyRetrievable' => array( 'type' => 'boolean' ),
				),
				array( 'slotId', 'attachmentId', 'url', 'downloadUrl', 'filename', 'title', 'mimeType', 'height', 'storage', 'isPrivate', 'publiclyRetrievable' )
			)
		),
		'rawContent'        => wp_mem_mcp_string( 'Raw block/HTML source; included only for authorized editors.' ),
		'excerpt'           => wp_mem_mcp_string( 'Document excerpt.' ),
		'editUrl'           => wp_mem_mcp_string( 'Embedded workspace editor URL for native editors, otherwise empty.' ),
		'nativeEditUrl'     => wp_mem_mcp_string( 'Native wp-admin editor URL for native editors, otherwise empty.' ),
		'permalink'         => wp_mem_mcp_string( 'Canonical URL when published or editable, otherwise empty.' ),
		'workspaceUrl'      => wp_mem_mcp_string( 'Workspace destination URL.' ),
		'ancestors'         => wp_mem_mcp_list( wp_mem_mcp_pages_ancestor_schema() ),
		'children'          => wp_mem_mcp_list( wp_mem_mcp_pages_child_schema() ),
		'relatedPages'      => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'            => wp_mem_mcp_id( 'Related page ID.' ),
					'title'         => wp_mem_mcp_string( 'Safe plain-text related page title.' ),
					'status'        => wp_mem_mcp_string( 'WordPress post status.' ),
					'statusLabel'   => wp_mem_mcp_string( 'Human-readable status label.' ),
					'relation'      => wp_mem_mcp_string( 'Contextual relationship type.', array( 'linked_from', 'links_to', 'sibling', 'also_linked' ) ),
					'relationLabel' => wp_mem_mcp_string( 'Human-readable relationship label.' ),
					'workspaceUrl'  => wp_mem_mcp_string( 'Workspace destination URL for the related page.' ),
				),
				array( 'id', 'title', 'status', 'statusLabel', 'relation', 'relationLabel', 'workspaceUrl' )
			)
		),
		'wiki'              => array(
			'type'        => array( 'object', 'null' ),
			'description' => 'Wiki home status (isHome, isLegacyRoot, canManageHome, hasEmbeddedIndex), readable wiki membership, and effective review status with any verification deadline in UTC and the site time zone when the page is a wiki home, belongs to a readable wiki, carries review metadata, or can be turned into a wiki by the caller. Otherwise null. Never discloses restricted homes.',
		),
		'parentId'          => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Readable immediate parent page ID, or 0.' ),
		'menuOrder'         => array( 'type' => 'integer', 'description' => 'Sibling ordering index.' ),
		'status'            => wp_mem_mcp_string( 'WordPress post status.' ),
		'statusLabel'       => wp_mem_mcp_string( 'Human-readable status label.' ),
		'visibility'        => wp_mem_mcp_string( 'Selected audience for a page or post once published.', array( 'private', 'internal', 'public' ) ),
		'isPublic'          => array( 'type' => 'boolean', 'description' => 'Whether the document is publicly published or scheduled for public publication.' ),
		'passwordProtected' => array( 'type' => 'boolean', 'description' => 'Whether the document has a post password.' ),
		'commentStatus'     => wp_mem_mcp_string( 'Comment status (open or closed).' ),
		'modified'          => wp_mem_mcp_string( 'Last modified timestamp (UTC).' ),
		'sourceIcon' => wp_mem_mcp_string( 'Confirmed source icon, if known.' ),
		'sourceEditedAt' => wp_mem_mcp_string( 'Original source edit date, if supplied.' ),
		'modifiedFormatted' => wp_mem_mcp_string( 'Formatted site-local modified date.' ),
		'authorName'        => wp_mem_mcp_string( 'Author display name.' ),
		'ownerId'           => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Credited page author, or 0 when reassignment is needed.' ),
		'ownerName'         => array( 'type' => array( 'string', 'null' ), 'description' => 'Page owner display name or null when unassigned.' ),
		'canReassignOwner'  => array( 'type' => 'boolean', 'description' => 'Can change this page’s author using update-document.' ),
	);
}

/**
 * Shared JSON Schema for a nested hierarchy tree node.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_pages_hierarchy_node_schema(): array {
	return array(
		'type'                 => 'object',
		'additionalProperties' => false,
		'properties'           => array(
			'id'           => wp_mem_mcp_id( 'Page ID.' ),
			'title'        => wp_mem_mcp_string( 'Safe plain-text page title.' ),
			'status'       => wp_mem_mcp_string( 'WordPress post status.' ),
			'parentId'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Readable parent page ID, or 0.' ),
			'menuOrder'    => array( 'type' => 'integer', 'description' => 'Sibling ordering index.' ),
			'canEdit'      => array( 'type' => 'boolean', 'description' => 'Whether the current user can edit this page.' ),
			'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL.' ),
			'children'     => array(
				'type'        => 'array',
				'description' => 'Nested accessible descendant pages ordered by menuOrder, title, and ID.',
				'items'       => array( 'type' => 'object' ),
			),
		),
		'required'             => array( 'id', 'title', 'status', 'parentId', 'menuOrder', 'canEdit', 'workspaceUrl', 'children' ),
	);
}


wp_mem_mcp_register(
	'get-document',
	array( 20, 21, 28 ),
	'Get a workspace document',
	'Read an authorized wp-mem document with sanitized HTML, reader layout and block details, permission-filtered breadcrumbs, direct subpages, visibility and edit capabilities. Only authorized editors receive raw block source.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the page, post, or database record to read.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_pages_read_document( (int) $input['pageId'] ),
	static fn( array $input ) => wp_mem_mcp_pages_unavailable_document_error( (int) ( $input['pageId'] ?? 0 ) ),
	wp_mem_mcp_pages_document_output_schema()
);

wp_mem_mcp_register(
	'create-document',
	array( 20, 21, 354 ),
	'Create a workspace document',
	'Create a page or post. Defaults to a private draft. Publishers can choose private, internal or public visibility. The audience takes effect at publication. Validates parentId and applies the parent initial-access policy unless initialAccess is private.',
	'write',
	array(
		'postType'      => wp_mem_mcp_string( 'Document post type: page (default) or post.', array( 'page', 'post' ) ),
		'title'         => wp_mem_mcp_string( 'Document title.' ),
		'content'       => wp_mem_mcp_string( 'Gutenberg block markup or HTML content.' ),
		'excerpt'       => wp_mem_mcp_string( 'Optional document excerpt.' ),
		'parentId'      => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Validated parent page ID for nested pages, or 0 for top level. Pages only.',
		),
		'menuOrder'     => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 1000000,
			'description' => 'Optional sibling ordering index for pages (lower values appear first).',
		),
		'status'        => wp_mem_mcp_string(
			'Initial WordPress status. Use publish with visibility to publish now.',
			array( 'draft', 'pending', 'private', 'publish' )
		),
		'visibility'    => wp_mem_mcp_string( 'Audience at publication. Internal includes all site members except page-only guests. Public uses the website. Do not combine with public.', array( 'private', 'internal', 'public' ) ),
		'public'        => array(
			'type'        => 'boolean',
			'description' => 'Explicit opt-in to make the document publicly visible when status is publish. Requires publish permission.',
		),
		'initialAccess' => wp_mem_mcp_string(
			'Initial audience handling for new pages: inherit (default, apply direct parent policy if configured) or private (keep strictly private even under a configured parent).',
			array( 'inherit', 'private' )
		),
		'commentStatus' => wp_mem_mcp_string( 'Comment status: open or closed.', array( 'open', 'closed' ) ),
	),
	array(),
	'wp_mem_mcp_pages_create_document',
	'wp_mem_mcp_pages_can_create_document',
	wp_mem_mcp_pages_document_output_schema()
);

wp_mem_mcp_register(
	'update-document',
	array( 20, 21 ),
	'Update a workspace document',
	'Update a document. Page-scoped editors can edit title, content and excerpt. Native editors can change status, parentId, menuOrder or commentStatus. Publishers can change visibility independently of publication date.',
	'set',
	array(
		'pageId'        => wp_mem_mcp_id( 'ID of the document to update.' ),
		'authorId'      => wp_mem_mcp_id( 'Reassign a page to a site member who can edit pages. Requires native edit access and edit_others_pages.' ),
		'title'         => wp_mem_mcp_string( 'Updated document title.' ),
		'content'       => wp_mem_mcp_string( 'Updated Gutenberg block markup or HTML content.' ),
		'excerpt'       => wp_mem_mcp_string( 'Updated document excerpt.' ),
		'status'        => wp_mem_mcp_string(
			'Target WordPress status. Publishing uses the selected visibility, defaulting to private.',
			array( 'draft', 'pending', 'private', 'publish' )
		),
		'visibility'    => wp_mem_mcp_string( 'Audience at publication. Internal includes all site members except page-only guests. Public uses the website. Do not combine with public.', array( 'private', 'internal', 'public' ) ),
		'public'        => array(
			'type'        => 'boolean',
			'description' => 'Explicit opt-in to publish publicly (true with status publish) or keep private (false). Requires native edit and publish permissions.',
		),
		'parentId'      => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'New parent page ID (0 for top level). Pages only; requires native edit permission and rejects unavailable parents or cycles.',
		),
		'menuOrder'     => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 1000000,
			'description' => 'New sibling ordering index. Pages only; requires native edit permission.',
		),
		'commentStatus' => wp_mem_mcp_string( 'Updated comment status: open or closed. Requires native edit permission.', array( 'open', 'closed' ) ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_pages_update_document',
	'wp_mem_mcp_pages_can_update_document',
	wp_mem_mcp_pages_document_output_schema()
);

wp_mem_mcp_register(
	'get-page-hierarchy',
	array( 21, 28 ),
	'Get page hierarchy and breadcrumbs',
	'Return the permission-filtered parent-child page tree (full workspace or descendants of a readable page) ordered by menuOrder, title, and ID, together with ordered readable ancestor breadcrumbs and workspace destinations.',
	'read',
	array(
		'parentId' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Optional root page ID to inspect, or 0 (default) for the full accessible page hierarchy.',
		),
		'maxDepth' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 20,
			'description' => 'Maximum nesting depth to include (default 10).',
		),
	),
	array(),
	'wp_mem_mcp_pages_get_hierarchy',
	'wp_mem_mcp_pages_can_read_hierarchy',
	array(
		'parentId'  => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Requested root page ID, or 0 for workspace root.' ),
		'ancestors' => wp_mem_mcp_list( wp_mem_mcp_pages_ancestor_schema() ),
		'total'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total number of readable pages returned in the tree.' ),
		'pages'     => wp_mem_mcp_list( wp_mem_mcp_pages_hierarchy_node_schema() ),
	)
);

wp_mem_mcp_register(
	'move-page',
	array( 22, 28 ),
	'Move a page to a new parent',
	'Move an editable page and its descendant subtree to a new readable parent page or to the top level (parentId 0), preserving page ID, children, and links. Rejects missing/inaccessible destinations, self-parenting, and cycles. Returns updated breadcrumbs and direct children.',
	'set',
	array(
		'pageId'    => wp_mem_mcp_id( 'ID of the page to move.' ),
		'parentId'  => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Destination parent page ID, or 0 to promote the page to the top level.',
		),
		'menuOrder' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 1000000,
			'description' => 'Optional new sibling ordering index under the destination parent.',
		),
	),
	array( 'pageId', 'parentId' ),
	'wp_mem_mcp_pages_move_page',
	'wp_mem_mcp_pages_can_move_page',
	array(
		'id'               => wp_mem_mcp_id( 'Moved page ID.' ),
		'title'            => wp_mem_mcp_string( 'Safe plain-text page title.' ),
		'previousParentId' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Previous readable parent page ID, or 0.' ),
		'parentId'         => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'New parent page ID, or 0 for top level.' ),
		'menuOrder'        => array( 'type' => 'integer', 'description' => 'Persisted sibling ordering index.' ),
		'slug'             => wp_mem_mcp_string( 'Page slug.' ),
		'permalink'        => wp_mem_mcp_string( 'Updated page permalink.' ),
		'workspaceUrl'     => wp_mem_mcp_string( 'Workspace destination URL.' ),
		'ancestors'        => wp_mem_mcp_list( wp_mem_mcp_pages_ancestor_schema() ),
		'children'         => wp_mem_mcp_list( wp_mem_mcp_pages_child_schema() ),
	)
);

wp_mem_mcp_register(
	'reorder-pages',
	array( 21 ),
	'Reorder sibling pages',
	'Assign sequential menuOrder values to direct child pages under a validated parentId (or 0 for top-level pages). Validates edit permissions, uniqueness, and sibling membership for all IDs before writing any changes.',
	'set',
	array(
		'parentId' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Parent page ID whose direct children are being reordered, or 0 for top-level pages.',
		),
		'pageIds'  => array(
			'type'        => 'array',
			'minItems'    => 1,
			'maxItems'    => 200,
			'description' => 'Ordered list of unique sibling page IDs to assign sequential menuOrder values.',
			'items'       => wp_mem_mcp_id( 'Direct child page ID.' ),
		),
	),
	array( 'parentId', 'pageIds' ),
	'wp_mem_mcp_pages_reorder_pages',
	'wp_mem_mcp_pages_can_reorder_pages',
	array(
		'parentId' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Parent page ID.' ),
		'pages'    => wp_mem_mcp_list( wp_mem_mcp_pages_child_schema() ),
	)
);

wp_mem_mcp_register(
	'duplicate-page',
	array( 23 ),
	'Duplicate a page',
	'Create an independent draft copy of a readable page with freshly regenerated block IDs, a unique slug, preserved nested blocks, excerpt, settings, and privacy metadata. Validates source, parent, and page creation permissions.',
	'write',
	array(
		'pageId'   => wp_mem_mcp_id( 'ID of the source page to duplicate.' ),
		'parentId' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Optional destination parent page ID (0 for top level). Defaults to the source page parent.',
		),
	),
	array( 'pageId' ),
	'wp_mem_mcp_pages_duplicate_page',
	'wp_mem_mcp_pages_can_duplicate_page',
	array(
		'id'           => wp_mem_mcp_id( 'Newly created draft page ID.' ),
		'sourceId'     => wp_mem_mcp_id( 'Original source page ID.' ),
		'title'        => wp_mem_mcp_string( 'Title of the duplicated draft page.' ),
		'slug'         => wp_mem_mcp_string( 'Unique slug assigned to the duplicate.' ),
		'status'       => wp_mem_mcp_string( 'Status of the duplicated page (draft).' ),
		'parentId'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Parent page ID of the duplicate.' ),
		'editUrl'      => wp_mem_mcp_string( 'Native editor URL for the new draft.' ),
		'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL for the new draft.' ),
	)
);

wp_mem_mcp_register(
	'get-backlinks',
	array( 26 ),
	'Get incoming page backlinks',
	'List deduplicated readable pages that link to the specified target page, excluding self-links and trashed or unauthorized sources. Checks target access first and filters sources before computing the returned count.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the target page whose incoming backlinks should be returned.' ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_pages_get_backlinks',
	'wp_mem_mcp_pages_can_get_backlinks',
	array(
		'pageId'    => wp_mem_mcp_id( 'Target page ID.' ),
		'count'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of visible backlinks after permission filtering.' ),
		'backlinks' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'           => wp_mem_mcp_id( 'Citing page ID.' ),
					'title'        => wp_mem_mcp_string( 'Title of the citing page.' ),
					'url'          => wp_mem_mcp_string( 'Permalink of the citing page.' ),
					'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL of the citing page.' ),
				),
				array( 'id', 'title', 'url', 'workspaceUrl' )
			)
		),
	)
);

wp_mem_mcp_register(
	'get-block-link',
	array( 27 ),
	'Build a deep link to a specific block',
	'Build a persistent deep link URL for a specific block on a readable page using its wpMemBlockId, preserving any manual HTML anchor on that block.',
	'read',
	array(
		'pageId'  => wp_mem_mcp_id( 'ID of the page containing the target block.' ),
		'blockId' => array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 100,
			'pattern'     => '^[A-Za-z0-9_-]+$',
			'description' => 'Persistent wpMemBlockId of the block (e.g. b-a1b2c3d4e5).',
		),
	),
	array( 'pageId', 'blockId' ),
	'wp_mem_mcp_pages_get_block_link',
	'wp_mem_mcp_pages_can_get_block_link',
	array(
		'pageId'       => wp_mem_mcp_id( 'Target page ID.' ),
		'blockId'      => wp_mem_mcp_string( 'Persistent wpMemBlockId.' ),
		'anchor'       => wp_mem_mcp_string( 'Effective HTML anchor (manual anchor or block-<id>).' ),
		'href'         => wp_mem_mcp_string( 'Full deep-link URL including fragment.' ),
		'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL for the page.' ),
	)
);

wp_mem_mcp_register(
	'resolve-block-link',
	array( 27 ),
	'Resolve a block deep link',
	'Resolve a local page deep link URL or site-relative path with anchor fragment to the matching page and block position. Enforces page view permissions before inspecting blocks and rejects external URLs.',
	'read',
	array(
		'href' => array(
			'type'        => 'string',
			'minLength'   => 2,
			'maxLength'   => 2048,
			'description' => 'Local page URL or site-relative path with block anchor fragment (e.g. /?page_id=12#block-b-...).',
		),
	),
	array( 'href' ),
	'wp_mem_mcp_pages_resolve_block_link',
	'wp_mem_mcp_pages_can_resolve_block_link',
	array(
		'pageId'       => wp_mem_mcp_id( 'Resolved page ID.' ),
		'blockId'      => wp_mem_mcp_string( 'Persistent wpMemBlockId of the resolved block.' ),
		'blockIndex'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based flattened block index in document order.' ),
		'blockType'    => wp_mem_mcp_string( 'Gutenberg block type name (e.g. core/paragraph).' ),
		'anchor'       => wp_mem_mcp_string( 'Matched HTML anchor.' ),
		'workspaceUrl' => wp_mem_mcp_string( 'Workspace destination URL for the page.' ),
	)
);

wp_mem_mcp_register(
	'find-in-document',
	array( 34 ),
	'Find text in a workspace document',
	'Read-only search for non-overlapping occurrences of a query string within the visible sanitized text of an authorized wp-mem document. Returns ordered matches with surrounding context, character positions, block indexes, anchors, and wraparound navigation indexes without modifying the document or searching hidden markup.',
	'read',
	array(
		'pageId'        => wp_mem_mcp_id( 'ID of the workspace document to search.' ),
		'query'         => array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 200,
			'description' => 'Text phrase to search for within visible document text.',
		),
		'caseSensitive' => array(
			'type'        => 'boolean',
			'description' => 'Whether matching is case-sensitive (default false).',
		),
		'contextChars'  => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 200,
			'description' => 'Number of surrounding context characters on each side of a match (default 40).',
		),
		'limit'         => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 200,
			'description' => 'Maximum number of match details to return (default 100).',
		),
		'currentIndex'  => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Current zero-based match index when stepping to the next or previous match.',
		),
		'direction'     => wp_mem_mcp_string(
			'Navigation step direction: search (reset to first match), next, or previous with wraparound.',
			array( 'search', 'next', 'previous' )
		),
	),
	array( 'pageId', 'query' ),
	'wp_mem_mcp_pages_find_in_document',
	static fn( array $input ) => wp_mem_mcp_pages_unavailable_document_error( (int) ( $input['pageId'] ?? 0 ) ),
	array(
		'id'            => wp_mem_mcp_id( 'Searched document ID.' ),
		'query'         => wp_mem_mcp_string( 'Search query string.' ),
		'total'         => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total non-overlapping visible occurrences found.' ),
		'returned'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Number of match items included in matches.' ),
		'truncated'     => array( 'type' => 'boolean', 'description' => 'Whether total matches exceeded limit.' ),
		'activeIndex'   => array( 'type' => array( 'integer', 'null' ), 'description' => 'Zero-based active match index, or null when no matches exist.' ),
		'previousIndex' => array( 'type' => array( 'integer', 'null' ), 'description' => 'Previous match index with wraparound, or null.' ),
		'nextIndex'     => array( 'type' => array( 'integer', 'null' ), 'description' => 'Next match index with wraparound, or null.' ),
		'matches'       => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'index'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based match index.' ),
					'position'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'One-based match position.' ),
					'start'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Start character offset in visible document text.' ),
					'end'        => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Exclusive end character offset in visible document text.' ),
					'text'       => wp_mem_mcp_string( 'Exact matched text preserving original case.' ),
					'context'    => wp_mem_mcp_string( 'Surrounding visible text snippet.' ),
					'blockIndex' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based rendered block index.' ),
					'anchor'     => wp_mem_mcp_string( 'Block HTML anchor ID if present, otherwise empty.' ),
				),
				array( 'index', 'position', 'start', 'end', 'text', 'context', 'blockIndex', 'anchor' )
			)
		),
	)
);
