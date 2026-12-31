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
	case Document     = 'document';
	case DatabaseView = 'database_view';
	case BacklinkSource = 'backlink_source';
}

function wp_mem_permissions_document_grant_level( int $post_id, int $user_id ): string {
	if ( function_exists( 'wp_mem_sharing_active_grant_level' ) ) {
		return wp_mem_sharing_active_grant_level( $post_id, $user_id );
	}
	return '';
}

function wp_mem_permissions_document_user_can_edit( WP_Post $post, int $user_id ): bool {
	if ( function_exists( 'user_can' ) && user_can( $user_id, 'edit_post', $post->ID ) ) {
		return true;
	}
	return 'edit' === wp_mem_permissions_document_grant_level( (int) $post->ID, $user_id );
}

function wp_mem_permissions_can_read_document( WP_Post|int|null $post, ?int $user_id = null, WP_Mem_Document_Read_Policy $policy = WP_Mem_Document_Read_Policy::Document ): bool {
	if ( is_numeric( $post ) || null === $post ) {
		if ( ! function_exists( 'get_post' ) ) {
			return false;
		}
		$post = get_post( absint( $post ) );
	}
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}
	if ( ! defined( 'WP_MEM_DOCUMENT_TYPES' ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}
	if ( ! in_array( $post->post_status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
		return false;
	}

	if ( null === $user_id ) {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}
	if ( $user_id <= 0 ) {
		return false;
	}
	if ( function_exists( 'user_can' ) && ! user_can( $user_id, 'read' ) ) {
		return false;
	}

	$record_db_id = function_exists( 'wp_mem_permissions_record_db_id' ) ? wp_mem_permissions_record_db_id( $post ) : 0;
	$is_record    = 0 !== $record_db_id;
	if ( $is_record && WP_Mem_Document_Read_Policy::Document === $policy ) {
		return false;
	}
	if ( $is_record && $record_db_id <= 0 ) {
		return false;
	}

	$author = (int) $post->post_author === $user_id;
	if ( $author && WP_Mem_Document_Read_Policy::BacklinkSource !== $policy ) {
		return true;
	}

	if ( $is_record && ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) ) {
		return false;
	}

	if ( $author ) {
		return true;
	}

	$grant_level = wp_mem_permissions_document_grant_level( (int) $post->ID, $user_id );
	if ( $is_record && '' === $grant_level && function_exists( 'wp_mem_permissions_record_scoped_level' ) ) {
		$grant_level = wp_mem_permissions_record_scoped_level( $post, $user_id );
	}
	if ( '' !== (string) $post->post_password && ! wp_mem_permissions_document_user_can_edit( $post, $user_id ) ) {
		return false;
	}

	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return '' !== $grant_level;
	}

	$can_read_post = function_exists( 'user_can' ) && user_can( $user_id, 'read_post', $post->ID );
	return $can_read_post || '' !== $grant_level;
}
