<?php
/**
 * Consistent four-level object permissions (read, comment, edit, manage)
 * across workspace pages, posts, databases, records, associated files,
 * views, search, and exports.
 *
 * Builds directly on WordPress core per-object capabilities and the existing
 * _wp_mem_sharing_grants store without conferring site-wide roles or letting
 * content grants elevate to access management.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'map_meta_cap', 'wp_mem_permissions_map_attachment_cap', 25, 4 );
	add_filter( 'rest_request_before_callbacks', 'wp_mem_permissions_guard_media_rest', 10, 3 );
	add_filter( 'rest_request_after_callbacks', 'wp_mem_permissions_filter_media_collection', 10, 3 );
}

/**
 * Return allowed workspace object post types for scoped access control.
 *
 * @return string[]
 */
function wp_mem_permissions_object_types(): array {
	$doc_types = defined( 'WP_MEM_DOCUMENT_TYPES' )
		? WP_MEM_DOCUMENT_TYPES
		: array( 'page', 'post', 'wp_mem_record' );

	return array_values( array_unique( array_merge( $doc_types, array( 'wp_mem_db' ) ) ) );
}

/**
 * Return privilege ranks for requested actions and grant levels.
 *
 * @return array<string, int>
 */
function wp_mem_permissions_level_ranks(): array {
	return array(
		'read'    => 1,
		'view'    => 1,
		'comment' => 2,
		'edit'    => 3,
		'manage'  => 4,
		'share'   => 4,
	);
}

/**
 * Normalize a requested action/level into one of the four canonical levels:
 * 'read', 'comment', 'edit', or 'manage'. Returns '' on invalid input.
 *
 * @param mixed $level Raw action/level string.
 */
function wp_mem_permissions_normalize_action( mixed $level ): string {
	if ( ! is_scalar( $level ) ) {
		return '';
	}
	$normalized = strtolower( trim( (string) $level ) );
	if ( 'view' === $normalized || 'read' === $normalized ) {
		return 'read';
	}
	if ( 'comment' === $normalized || 'edit' === $normalized ) {
		return $normalized;
	}
	if ( 'share' === $normalized || 'manage' === $normalized ) {
		return 'manage';
	}
	return '';
}

/**
 * Normalize a storable content grant level ('view', 'comment', 'edit').
 * Content grants can never store or confer 'manage'/'share' rights.
 *
 * @param mixed $level Raw grant level string.
 * @return string Empty string if invalid.
 */
function wp_mem_permissions_normalize_grant_level( mixed $level ): string {
	if ( ! is_scalar( $level ) ) {
		return '';
	}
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
 * Check whether an explicit content grant level satisfies a requested action.
 * Content grants never satisfy 'manage' or 'share' (owner/core manager boundary).
 *
 * @param mixed $granted_level   Stored grant level ('view', 'comment', 'edit').
 * @param mixed $requested_level Requested action ('read', 'view', 'comment', 'edit', 'manage', 'share').
 */
function wp_mem_permissions_grant_satisfies( mixed $granted_level, mixed $requested_level ): bool {
	$granted   = wp_mem_permissions_normalize_grant_level( $granted_level );
	$requested = wp_mem_permissions_normalize_action( $requested_level );

	if ( '' === $granted || '' === $requested || 'manage' === $requested ) {
		return false;
	}

	$ranks = wp_mem_permissions_level_ranks();
	return isset( $ranks[ $granted ], $ranks[ $requested ] ) && $ranks[ $granted ] >= $ranks[ $requested ];
}

/**
 * Pure grant evaluator for competing, expired, revoked, mismatched, and invalid grants.
 *
 * Selects the highest active content grant level ('view', 'comment', 'edit') for a
 * specific user on a specific object at the given timestamp, ignoring revoked, expired,
 * mismatched, or invalid entries. Never returns 'manage'.
 *
 * @param array<int, mixed> $grants    Stored grant entries.
 * @param int               $object_id Target object post ID.
 * @param int               $user_id   Target user ID.
 * @param int|null          $now       Optional Unix timestamp (defaults to time()).
 * @return string '' | 'view' | 'comment' | 'edit'
 */
function wp_mem_permissions_evaluate_grants( array $grants, int $object_id, int $user_id, ?int $now = null ): string {
	$object_id = (int) $object_id;
	$user_id   = (int) $user_id;
	if ( $object_id <= 0 || $user_id <= 0 ) {
		return '';
	}

	$now       = null === $now ? time() : (int) $now;
	$ranks     = wp_mem_permissions_level_ranks();
	$best      = '';
	$best_rank = 0;

	foreach ( $grants as $grant ) {
		if ( ! is_array( $grant ) ) {
			continue;
		}
		if ( (int) ( $grant['page_id'] ?? 0 ) !== $object_id ) {
			continue;
		}
		if ( (int) ( $grant['user_id'] ?? 0 ) !== $user_id ) {
			continue;
		}
		if ( ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		$expires_at = (int) ( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		$level = wp_mem_permissions_normalize_grant_level( $grant['level'] ?? '' );
		if ( '' !== $level && isset( $ranks[ $level ] ) && $ranks[ $level ] > $best_rank ) {
			$best      = $level;
			$best_rank = $ranks[ $level ];
		}
	}

	return $best;
}

/**
 * Pure effective-level evaluator combining core object capabilities, status/password/parent
 * restrictions, and the highest active content grant.
 *
 * Used to keep PHP logic transparent and directly unit-testable alongside WordPress tests.
 *
 * @param array<string, mixed> $context Evaluation context.
 * @return array{level: string, access: array<string, bool>}
 */
function wp_mem_permissions_evaluate_context( array $context ): array {
	$deny = array(
		'level'  => 'none',
		'access' => array(
			'read'    => false,
			'comment' => false,
			'edit'    => false,
			'manage'  => false,
			'share'   => false,
		),
	);

	$user_id     = (int) ( $context['userId'] ?? 0 );
	$post_type   = (string) ( $context['postType'] ?? 'page' );
	$post_status = (string) ( $context['postStatus'] ?? 'private' );

	if ( $user_id <= 0 ) {
		return $deny;
	}
	if ( ! in_array( $post_type, wp_mem_permissions_object_types(), true ) ) {
		return $deny;
	}
	if ( in_array( $post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return $deny;
	}

	$is_record = ! empty( $context['isRecord'] ) || 'wp_mem_record' === $post_type;
	if ( $is_record && empty( $context['parentReadable'] ) ) {
		return $deny;
	}

	$supports_comments  = 'wp_mem_db' !== $post_type;
	$has_comments_flag  = array_key_exists( 'commentsOpen', $context );
	$comments_open      = $supports_comments && ( $has_comments_flag ? ! empty( $context['commentsOpen'] ) : true );
	$core_comments_open = $supports_comments && ! empty( $context['commentsOpen'] );
	$core_edit          = ! empty( $context['coreEdit'] );

	if ( $core_edit ) {
		return array(
			'level'  => 'manage',
			'access' => array(
				'read'    => true,
				'comment' => $comments_open,
				'edit'    => true,
				'manage'  => true,
				'share'   => true,
			),
		);
	}

	if ( ! empty( $context['passwordBlocked'] ) ) {
		return $deny;
	}

	$core_read = in_array( $post_status, array( 'publish', 'private' ), true ) && ! empty( $context['coreRead'] );

	$grant_level = wp_mem_permissions_normalize_grant_level( $context['grantLevel'] ?? '' );

	$own_draft_via_parent = $is_record
		&& in_array( $post_status, array( 'draft', 'pending', 'future' ), true )
		&& ! empty( $context['isAuthor'] )
		&& ! empty( $context['parentEditable'] );
	$workspace_via_parent = $is_record
		&& 'publish' === $post_status
		&& ( ! empty( $context['parentGranted'] ) || ! empty( $context['parentEditable'] ) );

	$can_read = $core_read
		|| wp_mem_permissions_grant_satisfies( $grant_level, 'read' )
		|| $workspace_via_parent
		|| $own_draft_via_parent;
	$can_edit = wp_mem_permissions_grant_satisfies( $grant_level, 'edit' )
		|| $own_draft_via_parent
		|| ( $is_record && 'publish' === $post_status && $can_read && ! empty( $context['parentEditable'] ) );
	$can_comment = $supports_comments && $comments_open && (
		( $core_read && $core_comments_open )
		|| wp_mem_permissions_grant_satisfies( $grant_level, 'comment' )
		|| $can_edit
	);

	if ( ! $can_read ) {
		return $deny;
	}

	$level = $can_edit ? 'edit' : ( $can_comment ? 'comment' : 'read' );

	return array(
		'level'  => $level,
		'access' => array(
			'read'    => true,
			'comment' => $can_comment,
			'edit'    => $can_edit,
			'manage'  => false,
			'share'   => false,
		),
	);
}

/**
 * Load a valid, non-trashed workspace object (page, post, wp_mem_record, or wp_mem_db).
 *
 * @param int|WP_Post $object_or_id Object post or ID.
 */
function wp_mem_permissions_get_object( mixed $object_or_id ): ?WP_Post {
	if ( ! function_exists( 'get_post' ) ) {
		return null;
	}
	$post = ( $object_or_id instanceof WP_Post ) ? $object_or_id : get_post( absint( $object_or_id ) );
	if ( ! ( $post instanceof WP_Post ) ) {
		return null;
	}
	if ( ! in_array( $post->post_type, wp_mem_permissions_object_types(), true ) ) {
		return null;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return null;
	}
	return $post;
}

/**
 * Determine whether a post is a database record (wp_mem_record or legacy page with _wp_mem_db).
 *
 * @param WP_Post|int $post_or_id Post object or ID.
 * @return int Owning database ID, or 0 if not a database record.
 */
if ( ! function_exists( 'wp_mem_permissions_record_db_id' ) ) {
function wp_mem_permissions_record_db_id( mixed $post_or_id ): int {
	if ( ! function_exists( 'get_post' ) ) {
		return 0;
	}
	$post = ( $post_or_id instanceof WP_Post ) ? $post_or_id : get_post( absint( $post_or_id ) );
	if ( ! ( $post instanceof WP_Post ) ) {
		return 0;
	}
	if ( ! in_array( $post->post_type, array( 'wp_mem_record', 'page' ), true ) ) {
		return 0;
	}
	$db_id = (int) get_post_meta( $post->ID, '_wp_mem_db', true );
	if ( $db_id > 0 ) {
		return $db_id;
	}
	return 'wp_mem_record' === $post->post_type ? -1 : 0;
}
}

/**
 * Resolve the scoped permission level ('', 'view', or 'edit') conferred on a database
 * record by its parent database grant, while respecting narrower object restrictions.
 *
 * - Workspace ('publish') records inherit 'edit' when the parent database is editable,
 *   or 'view' when the user holds an active grant on the parent database (including
 *   database-scoped guests).
 * - Draft/pending/future records inherit 'edit' ONLY for their own creator while the
 *   creator retains 'edit' permission on the parent database.
 * - Private records and other users' drafts never inherit parent database grants.
 * - Never confers 'manage' or 'share', and fails closed on password-locked or trashed
 *   records or inaccessible parent databases.
 *
 * @param WP_Post|int $post_or_id Record post or ID.
 * @return string '' | 'view' | 'edit'
 */
function wp_mem_permissions_record_scoped_level( WP_Post|int $post_or_id, int $user_id = 0 ): string {
	$post = wp_mem_permissions_get_object( $post_or_id );
	if ( ! $post ) {
		return '';
	}
	$db_id = wp_mem_permissions_record_db_id( $post );
	if ( $db_id <= 0 ) {
		return '';
	}
	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 ) {
		return '';
	}
	if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) {
		return '';
	}
	if ( function_exists( 'wp_mem_sharing_is_password_blocked' ) && wp_mem_sharing_is_password_blocked( $post, $user_id ) ) {
		return '';
	}
	if ( ! function_exists( 'wp_mem_sharing_can' ) ) {
		return '';
	}

	if ( 'publish' === $post->post_status ) {
		if ( wp_mem_sharing_can( $db_id, 'edit', $user_id ) ) {
			return 'edit';
		}
		if ( function_exists( 'wp_mem_sharing_active_grant_level' ) && '' !== wp_mem_sharing_active_grant_level( $db_id, $user_id ) ) {
			return 'view';
		}
		return '';
	}

	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) && (int) $post->post_author === $user_id ) {
		if ( wp_mem_sharing_can( $db_id, 'edit', $user_id ) ) {
			return 'edit';
		}
	}

	return '';
}

/**
 * Check whether a user can edit a database record through core caps, a direct record edit grant,
 * or scoped parent database edit permission (without exposing unreadable private records or
 * escalating a narrower direct view grant on a private record).
 *
 * @param WP_Post|int $post_or_id Record post or ID.
 */
function wp_mem_permissions_can_edit_record( WP_Post|int $post_or_id, int $user_id = 0 ): bool {
	$post = wp_mem_permissions_get_object( $post_or_id );
	if ( ! $post ) {
		return false;
	}
	$db_id = wp_mem_permissions_record_db_id( $post );
	if ( $db_id <= 0 ) {
		return false;
	}
	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}
	if ( ! function_exists( 'wp_mem_sharing_can' ) ) {
		return user_can( $user_id, 'edit_post', $post->ID );
	}
	if ( ! empty( $post->post_password ) && ! user_can( $user_id, 'edit_post', $post->ID ) ) {
		return false;
	}
	return wp_mem_sharing_can( $post->ID, 'edit', $user_id );
}

/**
 * Resolve the effective four-level permission name for a user on a workspace object.
 *
 * @param int $object_id Workspace object ID.
 * @param int $user_id   Optional user ID (defaults to current user).
 * @return string 'none' | 'read' | 'comment' | 'edit' | 'manage'
 */
function wp_mem_permissions_effective_level( int $object_id, int $user_id = 0 ): string {
	if ( ! function_exists( 'wp_mem_sharing_can' ) ) {
		return 'none';
	}
	if ( ! wp_mem_sharing_can( $object_id, 'read', $user_id ) ) {
		return 'none';
	}
	if ( wp_mem_sharing_can( $object_id, 'manage', $user_id ) ) {
		return 'manage';
	}
	if ( wp_mem_sharing_can( $object_id, 'edit', $user_id ) ) {
		return 'edit';
	}
	if ( wp_mem_sharing_can( $object_id, 'comment', $user_id ) ) {
		return 'comment';
	}
	return 'read';
}

/**
 * Check whether a user can access a Media Library attachment associated with a workspace object.
 *
 * Enforces real attachment post type, signed-in user with read cap, non-trashed/non-auto-draft
 * status, safe MIME type, private attachment capability, parent object access (pages, posts,
 * database records, and databases, including sharing grants, password locks, and trash), and
 * edit_post on unattached media.
 *
 * @param mixed $attachment Candidate WP_Post or attachment ID.
 * @param int   $user_id    Optional user ID (defaults to current user).
 */
function wp_mem_permissions_can_access_attachment( mixed $attachment, int $user_id = 0 ): bool {
	if ( ! function_exists( 'get_post' ) ) {
		return false;
	}
	$post = ( $attachment instanceof WP_Post ) ? $attachment : get_post( absint( $attachment ) );
	if ( ! ( $post instanceof WP_Post ) || 'attachment' !== $post->post_type ) {
		return false;
	}

	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 || ! user_can( $user_id, 'read' ) ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_mcp_content_blocked_mimes' ) ) {
		$mime = strtolower( trim( (string) get_post_mime_type( $post ) ) );
		if ( '' !== $mime && in_array( $mime, wp_mem_mcp_content_blocked_mimes(), true ) ) {
			return false;
		}
	}

	if ( 'private' === $post->post_status ) {
		return user_can( $user_id, 'read_post', $post->ID );
	}

	$parent_id = (int) $post->post_parent;
	if ( $parent_id > 0 ) {
		$parent = get_post( $parent_id );
		if ( ! ( $parent instanceof WP_Post ) ) {
			return user_can( $user_id, 'edit_post', $post->ID );
		}
		if ( in_array( $parent->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		if ( in_array( $parent->post_type, wp_mem_permissions_object_types(), true ) ) {
			if ( function_exists( 'wp_mem_sharing_can' ) ) {
				return wp_mem_sharing_can( $parent->ID, 'read', $user_id );
			}
			return user_can( $user_id, 'read_post', $parent->ID );
		}
		if ( ! empty( $parent->post_password ) && ! user_can( $user_id, 'edit_post', $parent->ID ) ) {
			if ( (int) $user_id !== (int) get_current_user_id()
				|| ! function_exists( 'post_password_required' )
				|| post_password_required( $parent ) ) {
				return false;
			}
		}
		return user_can( $user_id, 'read_post', $parent->ID );
	}

	// Unattached media requires edit_post on the attachment itself.
	return user_can( $user_id, 'edit_post', $post->ID );
}

/**
 * Recursively remove Gutenberg media blocks referencing attachments the viewer cannot access.
 *
 * @param array<int, array<string, mixed>> $blocks   Parsed blocks.
 * @param WP_Post|null                     $document Optional containing readable document.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_permissions_filter_parsed_blocks( array $blocks, int $user_id = 0, mixed $document = null ): array {
	$media_blocks = array( 'core/file', 'core/image', 'core/audio', 'core/video' );
	$filtered     = array();

	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}

		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		if ( in_array( $name, $media_blocks, true ) && ! empty( $attrs['id'] ) ) {
			$att_id = absint( $attrs['id'] );
			$allowed = $att_id > 0 && (
				( $document instanceof WP_Post && function_exists( 'wp_mem_media_can_view_in_document' ) )
					? wp_mem_media_can_view_in_document( $att_id, $document, (int) $user_id )
					: wp_mem_permissions_can_access_attachment( $att_id, $user_id )
			);
			if ( $att_id > 0 && ! $allowed ) {
				continue;
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$before_count         = count( $block['innerBlocks'] );
			$block['innerBlocks'] = wp_mem_permissions_filter_parsed_blocks( $block['innerBlocks'], $user_id, $document );

			if ( 'core/gallery' === $name && $before_count > 0 && empty( $block['innerBlocks'] ) ) {
				continue;
			}

			// Rebuild innerContent placeholders if inner blocks were stripped.
			if ( count( $block['innerBlocks'] ) !== $before_count && isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				$keep_nulls = count( $block['innerBlocks'] );
				$seen_nulls = 0;
				$rebuilt    = array();
				foreach ( $block['innerContent'] as $chunk ) {
					if ( null === $chunk ) {
						if ( $seen_nulls < $keep_nulls ) {
							$rebuilt[] = null;
							++$seen_nulls;
						}
					} else {
						$rebuilt[] = $chunk;
					}
				}
				$block['innerContent'] = $rebuilt;
			}
		}

		$filtered[] = $block;
	}

	return $filtered;
}

/**
 * Filter raw Gutenberg post content so blocks referencing inaccessible attachments are removed
 * before rendering, searching, or exporting.
 *
 * @param string       $content  Raw post content.
 * @param WP_Post|null $document Optional containing readable document.
 */
if ( ! function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' ) ) {
function wp_mem_permissions_filter_blocks_for_viewer( string $content, int $user_id = 0, ?WP_Post $document = null ): string {
	$content = (string) $content;
	if ( '' === trim( $content ) || ! function_exists( 'has_blocks' ) || ! has_blocks( $content ) ) {
		return $content;
	}

	$parsed   = parse_blocks( $content );
	$filtered = wp_mem_permissions_filter_parsed_blocks( $parsed, $user_id, $document );
	return serialize_blocks( $filtered );
}
}

/**
 * Whether a post is a publicly published, unlocked standalone document (page or post,
 * not a database record) governed by core public visibility rather than workspace guards.
 *
 * @param WP_Post $post Candidate parent post.
 */
function wp_mem_permissions_is_public_document( WP_Post $post ): bool {
	return in_array( $post->post_type, array( 'page', 'post' ), true )
		&& 'publish' === $post->post_status
		&& empty( $post->post_password )
		&& 0 === wp_mem_permissions_record_db_id( $post );
}

/**
 * Pure decision helper for reconciling core `read_post` capability mapping on
 * workspace-parented attachments.
 *
 * Returns 'passthrough' (leave core caps unchanged), 'allow' (map to ['read']),
 * or 'deny' (map to ['do_not_allow']).
 *
 * @param array<string, mixed> $context Attachment capability context.
 * @return string 'passthrough' | 'allow' | 'deny'
 */
function wp_mem_permissions_attachment_cap_decision( array $context ): string {
	$cap = (string) ( $context['cap'] ?? '' );
	if ( 'read_post' !== $cap ) {
		return 'passthrough';
	}
	if ( 'attachment' !== (string) ( $context['postType'] ?? '' ) ) {
		return 'passthrough';
	}
	if ( 'private' === (string) ( $context['postStatus'] ?? '' ) ) {
		return 'passthrough';
	}

	$parent_id   = (int) ( $context['parentId'] ?? 0 );
	$parent_type = (string) ( $context['parentType'] ?? '' );
	if ( $parent_id <= 0 || ! in_array( $parent_type, wp_mem_permissions_object_types(), true ) ) {
		return 'passthrough';
	}

	$is_public_doc = in_array( $parent_type, array( 'page', 'post' ), true )
		&& 'publish' === (string) ( $context['parentStatus'] ?? '' )
		&& empty( $context['parentPassword'] )
		&& empty( $context['parentIsRecord'] );

	if ( $is_public_doc && empty( $context['isScopedGuest'] ) ) {
		return 'passthrough';
	}

	$user_id = (int) ( $context['userId'] ?? 0 );
	if ( $user_id > 0 && ! empty( $context['canAccessAttachment'] ) ) {
		return 'allow';
	}

	return 'deny';
}

/**
 * Reconcile core `read_post` capability checks for attachments parented to workspace
 * objects so authorized readers (via core caps or explicit page/database grants) can
 * inspect associated media metadata via WordPress REST (/wp/v2/media/{id}) without
 * global role changes, while unauthorized callers and revoked grants fail closed.
 *
 * Never elevates `edit_post`, `delete_post`, or private attachment capabilities.
 *
 * @param string[] $caps    Mapped primitive capabilities.
 * @param string   $cap     Capability being checked.
 * @param array    $args    Additional context arguments (attachment ID in $args[0]).
 * @return string[]
 */
function wp_mem_permissions_map_attachment_cap( mixed $caps, string $cap, int $user_id, array $args ): mixed {
	static $checking = array();

	if ( 'read_post' !== $cap || empty( $args[0] ) ) {
		return $caps;
	}

	$att_id  = absint( $args[0] );
	$user_id = absint( $user_id );
	$guard   = $att_id . ':' . $user_id;
	if ( $att_id <= 0 || isset( $checking[ $guard ] ) ) {
		return $caps;
	}

	$post = get_post( $att_id );
	if ( ! ( $post instanceof WP_Post ) || 'attachment' !== $post->post_type || 'private' === $post->post_status ) {
		return $caps;
	}

	$parent_id = (int) $post->post_parent;
	if ( $parent_id <= 0 ) {
		return $caps;
	}

	$parent = get_post( $parent_id );
	if ( ! ( $parent instanceof WP_Post ) || ! in_array( $parent->post_type, wp_mem_permissions_object_types(), true ) ) {
		return $caps;
	}

	$is_scoped_guest = $user_id > 0
		&& function_exists( 'wp_mem_guest_is_scoped_guest' )
		&& wp_mem_guest_is_scoped_guest( $user_id );

	$checking[ $guard ] = true;
	try {
		$can_access = $user_id > 0 && wp_mem_permissions_can_access_attachment( $post, $user_id );
	} finally {
		unset( $checking[ $guard ] );
	}

	$decision = wp_mem_permissions_attachment_cap_decision(
		array(
			'cap'                 => $cap,
			'postType'            => $post->post_type,
			'postStatus'          => $post->post_status,
			'parentId'            => $parent_id,
			'parentType'          => $parent->post_type,
			'parentStatus'        => $parent->post_status,
			'parentPassword'      => ! empty( $parent->post_password ),
			'parentIsRecord'      => wp_mem_permissions_record_db_id( $parent ) !== 0,
			'isScopedGuest'       => $is_scoped_guest,
			'userId'              => $user_id,
			'canAccessAttachment' => $can_access,
		)
	);

	if ( 'allow' === $decision ) {
		return array( 'read' );
	}
	if ( 'deny' === $decision ) {
		return array( 'do_not_allow' );
	}

	return $caps;
}

/**
 * Guard direct /wp/v2/media/{id} REST reads when an attachment is associated with a
 * protected workspace object (private, draft, password-locked, trashed, or restricted DB/record).
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send to client.
 * @param array                                            $handler  Route handler.
 * @param WP_REST_Request                                  $request  Request object.
 */
function wp_mem_permissions_guard_media_rest( mixed $response, array $handler, mixed $request ): mixed {
	if ( is_wp_error( $response ) || ! ( $request instanceof WP_REST_Request ) ) {
		return $response;
	}
	if ( 'OPTIONS' === $request->get_method() ) {
		return $response;
	}
	if ( ! preg_match( '#^/wp/v2/media/(\d+)$#i', $request->get_route(), $match ) ) {
		return $response;
	}

	$att_id = (int) $match[1];
	$att    = get_post( $att_id );
	if ( ! ( $att instanceof WP_Post ) || 'attachment' !== $att->post_type ) {
		return $response;
	}

	$is_private_stored = function_exists( 'wp_mem_media_is_private_stored' ) && wp_mem_media_is_private_stored( (int) $att->ID );
	$parent_id         = (int) $att->post_parent;
	if ( $parent_id <= 0 ) {
		if ( ! $is_private_stored && 'private' !== $att->post_status ) {
			return $response;
		}
		if ( ! is_user_logged_in() || ! wp_mem_permissions_can_access_attachment( $att ) ) {
			return new WP_Error(
				'wp_mem_media_forbidden',
				__( 'You do not have permission to access this file.', 'wp-mem' ),
				array( 'status' => is_user_logged_in() ? 403 : 401 )
			);
		}
		return $response;
	}

	$parent = get_post( $parent_id );
	if ( ! ( $parent instanceof WP_Post ) || ! in_array( $parent->post_type, wp_mem_permissions_object_types(), true ) ) {
		if ( $is_private_stored && ( ! is_user_logged_in() || ! wp_mem_permissions_can_access_attachment( $att ) ) ) {
			return new WP_Error(
				'wp_mem_media_forbidden',
				__( 'You do not have permission to access this file.', 'wp-mem' ),
				array( 'status' => is_user_logged_in() ? 403 : 401 )
			);
		}
		return $response;
	}

	// Publicly published, unlocked pages/posts remain governed by core.
	if ( wp_mem_permissions_is_public_document( $parent ) ) {
		return $response;
	}

	if ( ! is_user_logged_in() || ! wp_mem_permissions_can_access_attachment( $att ) ) {
		return new WP_Error(
			'wp_mem_media_forbidden',
			__( 'You do not have permission to access this file.', 'wp-mem' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	return $response;
}

/**
 * Filter /wp/v2/media collection responses so attachments parented to protected
 * workspace objects (including publish-status database records in private databases)
 * are never leaked to unauthorized callers.
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Response object.
 * @param array                                            $handler  Matched route handler.
 * @param WP_REST_Request                                  $request  REST request.
 */
function wp_mem_permissions_filter_media_collection( mixed $response, array $handler, mixed $request ): mixed {
	if ( ! ( $response instanceof WP_REST_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
		return $response;
	}
	if ( 'GET' !== $request->get_method() || '/wp/v2/media' !== $request->get_route() ) {
		return $response;
	}
	$data = $response->get_data();
	if ( ! is_array( $data ) ) {
		return $response;
	}

	$filtered = array();
	$changed  = false;
	foreach ( $data as $item ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) ) {
			$filtered[] = $item;
			continue;
		}
		$att = get_post( (int) $item['id'] );
		if ( ! ( $att instanceof WP_Post ) || 'attachment' !== $att->post_type || (int) $att->post_parent <= 0 ) {
			$filtered[] = $item;
			continue;
		}
		$parent = get_post( (int) $att->post_parent );
		if ( ! ( $parent instanceof WP_Post ) || ! in_array( $parent->post_type, wp_mem_permissions_object_types(), true ) ) {
			$filtered[] = $item;
			continue;
		}
		if ( ! wp_mem_permissions_is_public_document( $parent ) && ( ! is_user_logged_in() || ! wp_mem_permissions_can_access_attachment( $att ) ) ) {
			$changed = true;
			continue;
		}
		$filtered[] = $item;
	}

	if ( $changed ) {
		$response->set_data( array_values( $filtered ) );
	}

	return $response;
}

enum WP_Mem_Document_Read_Policy: string {
	case LoginLockedPassword       = 'login_locked_password';
	case AuthorCookiePrivateEdit   = 'author_cookie_private_edit';
	case EditOnlyPassword          = 'edit_only_password';
	case LoginParentDatabase       = 'login_parent_database';
	case AnonymousPublicViewable   = 'anonymous_public_viewable';
	case AnonymousPublishUnlocked  = 'anonymous_publish_unlocked';
	case PageLegacyVisibility      = 'page_legacy_visibility';
	case LoginEditOnlyPageOrRecord = 'login_edit_only_page_or_record';
}

enum WP_Mem_Read_Post_Types: string {
	case Documents    = 'documents';
	case PageOrPost   = 'page_or_post';
	case Page         = 'page';
	case PageOrRecord = 'page_or_record';
}

enum WP_Mem_Read_User_Zero: string {
	case Current       = 'current';
	case CurrentOrDeny = 'current_or_deny';
	case Deny          = 'deny';
	case Anonymous     = 'anonymous';
}

enum WP_Mem_Read_Anonymous: string {
	case Deny             = 'deny';
	case PublicViewable   = 'public_viewable';
	case PublishUnlocked  = 'publish_unlocked';
}

enum WP_Mem_Read_Status: string {
	case DenyInternal = 'deny_internal';
	case Allowlist    = 'allowlist';
}

enum WP_Mem_Read_Password: string {
	case Cookie         = 'cookie';
	case EditOnly       = 'edit_only';
	case CookieOrAuthor = 'cookie_or_author';
	case Locked         = 'locked';
	case Required       = 'required';
}

enum WP_Mem_Read_Records: string {
	case Parent         = 'parent';
	case ParentDatabase = 'parent_database';
	case Deny           = 'deny';
}

enum WP_Mem_Read_Sharing: string {
	case Or              = 'or';
	case OnlyIfAvailable = 'only_if_available';
}

enum WP_Mem_Read_Access: string {
	case ReadOrShare       = 'read_or_share';
	case ReadOrEditOrShare = 'read_or_edit_or_share';
}

enum WP_Mem_Read_Draft: string {
	case EditOrShare     = 'edit_or_share';
	case Share           = 'share';
	case TreeEditOrShare = 'tree_edit_or_share';
}

final class WP_Mem_Document_Read_Rules {
	public function __construct(
		public readonly WP_Mem_Document_Read_Policy $policy,
		public readonly WP_Mem_Read_Post_Types $post_types,
		public readonly bool $require_post_object,
		public readonly bool $require_login,
		public readonly bool $require_read_cap,
		public readonly WP_Mem_Read_User_Zero $user_zero,
		public readonly WP_Mem_Read_Anonymous $anonymous,
		public readonly WP_Mem_Read_Status $status,
		public readonly WP_Mem_Read_Password $password,
		public readonly WP_Mem_Read_Records $records,
		public readonly WP_Mem_Read_Sharing $sharing,
		public readonly WP_Mem_Read_Access $publish,
		public readonly WP_Mem_Read_Access $private,
		public readonly WP_Mem_Read_Draft $draft,
		public readonly bool $edit_short_circuit,
		public readonly bool $legacy_visibility,
		public readonly bool $deny_db_meta,
		public readonly bool $current_user_uses_login_locked,
		public readonly bool $password_returns_edit
	) {}
}

function wp_mem_permissions_document_read_rules( WP_Mem_Document_Read_Policy $policy ): WP_Mem_Document_Read_Rules {
	return match ( $policy ) {
		WP_Mem_Document_Read_Policy::LoginLockedPassword => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::Documents,
			true,
			true,
			true,
			WP_Mem_Read_User_Zero::Current,
			WP_Mem_Read_Anonymous::Deny,
			WP_Mem_Read_Status::Allowlist,
			WP_Mem_Read_Password::Locked,
			WP_Mem_Read_Records::Parent,
			WP_Mem_Read_Sharing::Or,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Draft::Share,
			true,
			false,
			false,
			false,
			false
		),
		WP_Mem_Document_Read_Policy::AuthorCookiePrivateEdit => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::Documents,
			false,
			false,
			false,
			WP_Mem_Read_User_Zero::CurrentOrDeny,
			WP_Mem_Read_Anonymous::Deny,
			WP_Mem_Read_Status::Allowlist,
			WP_Mem_Read_Password::CookieOrAuthor,
			WP_Mem_Read_Records::Parent,
			WP_Mem_Read_Sharing::Or,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrEditOrShare,
			WP_Mem_Read_Draft::TreeEditOrShare,
			false,
			false,
			false,
			false,
			false
		),
		WP_Mem_Document_Read_Policy::EditOnlyPassword => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::Documents,
			false,
			false,
			false,
			WP_Mem_Read_User_Zero::Current,
			WP_Mem_Read_Anonymous::Deny,
			WP_Mem_Read_Status::DenyInternal,
			WP_Mem_Read_Password::EditOnly,
			WP_Mem_Read_Records::Parent,
			WP_Mem_Read_Sharing::Or,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Draft::EditOrShare,
			false,
			false,
			false,
			false,
			false
		),
		WP_Mem_Document_Read_Policy::LoginParentDatabase => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::Documents,
			false,
			true,
			true,
			WP_Mem_Read_User_Zero::Current,
			WP_Mem_Read_Anonymous::Deny,
			WP_Mem_Read_Status::DenyInternal,
			WP_Mem_Read_Password::Cookie,
			WP_Mem_Read_Records::ParentDatabase,
			WP_Mem_Read_Sharing::Or,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Draft::EditOrShare,
			false,
			false,
			false,
			false,
			false
		),
		WP_Mem_Document_Read_Policy::AnonymousPublicViewable => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::PageOrPost,
			false,
			false,
			false,
			WP_Mem_Read_User_Zero::Anonymous,
			WP_Mem_Read_Anonymous::PublicViewable,
			WP_Mem_Read_Status::DenyInternal,
			WP_Mem_Read_Password::Required,
			WP_Mem_Read_Records::Parent,
			WP_Mem_Read_Sharing::OnlyIfAvailable,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Draft::EditOrShare,
			false,
			false,
			true,
			false,
			false
		),
		WP_Mem_Document_Read_Policy::AnonymousPublishUnlocked => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::PageOrPost,
			false,
			false,
			true,
			WP_Mem_Read_User_Zero::Current,
			WP_Mem_Read_Anonymous::PublishUnlocked,
			WP_Mem_Read_Status::DenyInternal,
			WP_Mem_Read_Password::Cookie,
			WP_Mem_Read_Records::Deny,
			WP_Mem_Read_Sharing::OnlyIfAvailable,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Draft::EditOrShare,
			false,
			false,
			false,
			true,
			false
		),
		WP_Mem_Document_Read_Policy::PageLegacyVisibility => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::Page,
			false,
			false,
			false,
			WP_Mem_Read_User_Zero::Deny,
			WP_Mem_Read_Anonymous::Deny,
			WP_Mem_Read_Status::DenyInternal,
			WP_Mem_Read_Password::Cookie,
			WP_Mem_Read_Records::Deny,
			WP_Mem_Read_Sharing::Or,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Access::ReadOrShare,
			WP_Mem_Read_Draft::EditOrShare,
			false,
			true,
			false,
			false,
			false
		),
		WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord => new WP_Mem_Document_Read_Rules(
			$policy,
			WP_Mem_Read_Post_Types::PageOrRecord,
			false,
			true,
			true,
			WP_Mem_Read_User_Zero::Current,
			WP_Mem_Read_Anonymous::Deny,
			WP_Mem_Read_Status::DenyInternal,
			WP_Mem_Read_Password::EditOnly,
			WP_Mem_Read_Records::Parent,
			WP_Mem_Read_Sharing::Or,
			WP_Mem_Read_Access::ReadOrEditOrShare,
			WP_Mem_Read_Access::ReadOrEditOrShare,
			WP_Mem_Read_Draft::EditOrShare,
			false,
			false,
			false,
			false,
			true
		),
	};
}

function wp_mem_permissions_read_post_types( WP_Mem_Read_Post_Types $post_types ): array {
	return match ( $post_types ) {
		WP_Mem_Read_Post_Types::Documents => WP_MEM_DOCUMENT_TYPES,
		WP_Mem_Read_Post_Types::PageOrPost => array( 'page', 'post' ),
		WP_Mem_Read_Post_Types::Page => array( 'page' ),
		WP_Mem_Read_Post_Types::PageOrRecord => array( 'page', 'wp_mem_record' ),
	};
}

function wp_mem_permissions_can_read_document( WP_Post|int|null $post, int $user_id = 0, WP_Mem_Document_Read_Policy $policy = WP_Mem_Document_Read_Policy::LoginLockedPassword ): bool {
	$opts = wp_mem_permissions_document_read_rules( $policy );

	if ( $opts->require_post_object && ! ( $post instanceof WP_Post ) ) {
		return false;
	}

	if ( is_numeric( $post ) || null === $post ) {
		if ( ! function_exists( 'get_post' ) ) {
			return false;
		}
		$post = get_post( absint( $post ) );
	}
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}

	if ( ! in_array( $post->post_type, wp_mem_permissions_read_post_types( $opts->post_types ), true ) ) {
		return false;
	}

	$current_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	if ( $user_id <= 0 ) {
		if ( WP_Mem_Read_User_Zero::Deny === $opts->user_zero ) {
			return false;
		}
		if ( WP_Mem_Read_User_Zero::Anonymous === $opts->user_zero ) {
			$user_id = 0;
		} else {
			$user_id = $current_user_id;
		}
	}
	if ( WP_Mem_Read_User_Zero::CurrentOrDeny === $opts->user_zero && $user_id <= 0 ) {
		return false;
	}

	if ( $user_id <= 0 ) {
		if ( WP_Mem_Read_Anonymous::PublicViewable === $opts->anonymous ) {
			if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
				return false;
			}
			if ( $opts->deny_db_meta && (int) get_post_meta( (int) $post->ID, '_wp_mem_db', true ) > 0 ) {
				return false;
			}
			return function_exists( 'is_post_publicly_viewable' ) && is_post_publicly_viewable( $post )
				&& ( ! function_exists( 'post_password_required' ) || ! post_password_required( $post ) );
		}
		if ( WP_Mem_Read_Anonymous::PublishUnlocked === $opts->anonymous ) {
			if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
				return false;
			}
			if ( WP_Mem_Read_Records::Deny === $opts->records && function_exists( 'wp_mem_permissions_record_db_id' ) && 0 !== wp_mem_permissions_record_db_id( $post ) ) {
				return false;
			}
			return 'publish' === $post->post_status && empty( $post->post_password );
		}
		return false;
	}

	if ( $opts->require_login && function_exists( 'is_user_logged_in' ) && $user_id === $current_user_id && ! is_user_logged_in() ) {
		return false;
	}
	if ( $opts->require_read_cap && ! user_can( $user_id, 'read' ) ) {
		return false;
	}

	if ( WP_Mem_Read_Status::Allowlist === $opts->status ) {
		if ( ! in_array( $post->post_status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
			return false;
		}
	} elseif ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	if ( $opts->deny_db_meta && (int) get_post_meta( (int) $post->ID, '_wp_mem_db', true ) > 0 ) {
		return false;
	}

	if ( $opts->password_returns_edit && ! empty( $post->post_password ) ) {
		return user_can( $user_id, 'edit_post', $post->ID );
	}

	if ( WP_Mem_Read_Records::Deny === $opts->records ) {
		$is_record = function_exists( 'wp_mem_tree_is_record' )
			? wp_mem_tree_is_record( (int) $post->ID )
			: ( function_exists( 'wp_mem_permissions_record_db_id' ) && 0 !== wp_mem_permissions_record_db_id( $post ) );
		if ( $is_record ) {
			return false;
		}
	} elseif ( WP_Mem_Read_Records::Parent === $opts->records && function_exists( 'wp_mem_permissions_record_db_id' ) && 0 !== wp_mem_permissions_record_db_id( $post ) ) {
		if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) {
			return false;
		}
	} elseif ( WP_Mem_Read_Records::ParentDatabase === $opts->records ) {
		$db_id = absint( get_post_meta( $post->ID, '_wp_mem_db', true ) );
		if ( ( 'wp_mem_record' === $post->post_type && $db_id <= 0 ) || ( $db_id > 0 && ( ! function_exists( 'wp_mem_commands_can_read_db' ) || ! wp_mem_commands_can_read_db( $db_id ) ) ) ) {
			return false;
		}
	}

	$is_author     = (int) $post->post_author === $user_id;
	$can_edit_post = user_can( $user_id, 'edit_post', $post->ID );
	if ( WP_Mem_Read_Password::Locked === $opts->password ) {
		if ( function_exists( 'wp_mem_document_is_password_locked' ) && wp_mem_document_is_password_locked( $post ) ) {
			return false;
		}
	} elseif ( WP_Mem_Read_Password::EditOnly === $opts->password ) {
		if ( ! empty( $post->post_password ) && ! $can_edit_post ) {
			return false;
		}
	} elseif ( WP_Mem_Read_Password::CookieOrAuthor === $opts->password ) {
		if ( ! empty( $post->post_password ) && ! $can_edit_post && ! $is_author ) {
			if ( $user_id !== $current_user_id || ! function_exists( 'post_password_required' ) || post_password_required( $post ) ) {
				return false;
			}
		}
	} elseif ( WP_Mem_Read_Password::Required === $opts->password ) {
		if ( WP_Mem_Read_Sharing::OnlyIfAvailable !== $opts->sharing || ! function_exists( 'wp_mem_sharing_can' ) ) {
			if ( function_exists( 'post_password_required' ) && post_password_required( $post ) ) {
				return false;
			}
		}
	} elseif ( WP_Mem_Read_Password::Cookie === $opts->password ) {
		if ( '' !== (string) $post->post_password && ! $can_edit_post ) {
			if ( $user_id !== $current_user_id || ! function_exists( 'post_password_required' ) || post_password_required( $post ) ) {
				return false;
			}
		}
	}

	if ( $opts->current_user_uses_login_locked && $user_id === $current_user_id ) {
		return wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginLockedPassword );
	}

	$shared_read = function_exists( 'wp_mem_sharing_can' ) && (bool) wp_mem_sharing_can( $post->ID, 'read', $user_id );
	if ( WP_Mem_Read_Sharing::OnlyIfAvailable === $opts->sharing && function_exists( 'wp_mem_sharing_can' ) ) {
		return $shared_read;
	}

	if ( $opts->edit_short_circuit && function_exists( 'wp_mem_document_can_edit' ) && wp_mem_document_can_edit( $post ) ) {
		return true;
	}

	$can_read_post = user_can( $user_id, 'read_post', $post->ID );
	$can_edit      = $can_edit_post;
	if ( WP_Mem_Read_Draft::TreeEditOrShare === $opts->draft || WP_Mem_Read_Access::ReadOrEditOrShare === $opts->private ) {
		$can_edit = function_exists( 'wp_mem_tree_can_edit_page' ) ? wp_mem_tree_can_edit_page( $post, $user_id ) : $can_edit_post;
	}

	if ( $opts->legacy_visibility ) {
		if ( ! $shared_read && ! $can_read_post ) {
			return false;
		}
		$visibility = get_post_meta( $post->ID, '_wp_mem_visibility', true );
		$is_private = ( 'private' === $post->post_status ) || ( 'private' === $visibility );
		if ( $is_private ) {
			$allowed_users = get_post_meta( $post->ID, '_wp_mem_allowed_user_ids', true );
			if ( is_array( $allowed_users ) && ! empty( $allowed_users ) ) {
				$allowed_ids = array_map( 'absint', $allowed_users );
				if ( ! $is_author && ! $shared_read && ! in_array( $user_id, $allowed_ids, true ) ) {
					return false;
				}
			} elseif ( ! $is_author && ! $shared_read && ! user_can( $user_id, 'read_private_pages' ) ) {
				return false;
			}
		}
		if ( ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			return $shared_read || $can_edit_post;
		}
		return true;
	}

	if ( 'publish' === $post->post_status ) {
		return wp_mem_permissions_read_status_allows( $opts->publish, $can_read_post, $can_edit, $shared_read );
	}
	if ( 'private' === $post->post_status ) {
		return wp_mem_permissions_read_status_allows( $opts->private, $can_read_post, $can_edit, $shared_read );
	}
	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		if ( WP_Mem_Read_Draft::Share === $opts->draft ) {
			return $shared_read;
		}
		if ( WP_Mem_Read_Draft::TreeEditOrShare === $opts->draft ) {
			return $can_edit || $shared_read;
		}
		return $can_edit_post || $shared_read;
	}

	return false;
}

function wp_mem_permissions_read_status_allows( WP_Mem_Read_Access $mode, bool $can_read_post, bool $can_edit, bool $shared_read ): bool {
	if ( WP_Mem_Read_Access::ReadOrEditOrShare === $mode ) {
		return $can_read_post || $can_edit || $shared_read;
	}
	return $can_read_post || $shared_read;
}
