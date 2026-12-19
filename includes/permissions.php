<?php
/**
 * Consistent four-level object permissions (read, comment, edit, manage)
 * across workspace pages, posts, databases, records, associated files,
 * views, search, and exports (#353).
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
	add_filter( 'rest_request_before_callbacks', 'wp_mem_permissions_guard_media_rest', 10, 3 );
}

/**
 * Return allowed workspace object post types for scoped access control.
 *
 * @return string[]
 */
function wp_mem_permissions_object_types() {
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
function wp_mem_permissions_level_ranks() {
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
 * @return string
 */
function wp_mem_permissions_normalize_action( $level ) {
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
function wp_mem_permissions_normalize_grant_level( $level ) {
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
 * @return bool
 */
function wp_mem_permissions_grant_satisfies( $granted_level, $requested_level ) {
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
function wp_mem_permissions_evaluate_grants( array $grants, $object_id, $user_id, $now = null ) {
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
function wp_mem_permissions_evaluate_context( array $context ) {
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

	$supports_comments = 'wp_mem_db' !== $post_type;
	$core_edit         = ! empty( $context['coreEdit'] );

	if ( $core_edit ) {
		return array(
			'level'  => 'manage',
			'access' => array(
				'read'    => true,
				'comment' => $supports_comments,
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
	$comments_open = $supports_comments && ! empty( $context['commentsOpen'] );

	$grant_level = wp_mem_permissions_normalize_grant_level( $context['grantLevel'] ?? '' );

	$can_read    = $core_read || wp_mem_permissions_grant_satisfies( $grant_level, 'read' );
	$can_comment = $supports_comments && (
		( $core_read && $comments_open )
		|| wp_mem_permissions_grant_satisfies( $grant_level, 'comment' )
	);
	$can_edit = wp_mem_permissions_grant_satisfies( $grant_level, 'edit' )
		|| ( $is_record && $can_read && ! empty( $context['parentEditable'] ) );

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
 * @return WP_Post|null
 */
function wp_mem_permissions_get_object( $object_or_id ) {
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
function wp_mem_permissions_record_db_id( $post_or_id ) {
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

/**
 * Check whether a user can edit a database record through core caps, a direct record edit grant,
 * or an edit grant on its readable parent database (without exposing unreadable private records).
 *
 * @param WP_Post|int $post_or_id Record post or ID.
 * @param int         $user_id    Optional user ID.
 * @return bool
 */
function wp_mem_permissions_can_edit_record( $post_or_id, $user_id = 0 ) {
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
	if ( ! wp_mem_sharing_can( $post->ID, 'read', $user_id ) ) {
		return false;
	}
	if ( ! empty( $post->post_password ) && ! user_can( $user_id, 'edit_post', $post->ID ) ) {
		return false;
	}
	return wp_mem_sharing_can( $post->ID, 'edit', $user_id )
		|| wp_mem_sharing_can( $db_id, 'edit', $user_id );
}

/**
 * Resolve the effective four-level permission name for a user on a workspace object.
 *
 * @param int $object_id Workspace object ID.
 * @param int $user_id   Optional user ID (defaults to current user).
 * @return string 'none' | 'read' | 'comment' | 'edit' | 'manage'
 */
function wp_mem_permissions_effective_level( $object_id, $user_id = 0 ) {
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
 * @return bool
 */
function wp_mem_permissions_can_access_attachment( $attachment, $user_id = 0 ) {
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
 * @param array<int, array<string, mixed>> $blocks  Parsed blocks.
 * @param int                              $user_id Optional user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_permissions_filter_parsed_blocks( array $blocks, $user_id = 0 ) {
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
			if ( $att_id > 0 && ! wp_mem_permissions_can_access_attachment( $att_id, $user_id ) ) {
				continue;
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$before_count         = count( $block['innerBlocks'] );
			$block['innerBlocks'] = wp_mem_permissions_filter_parsed_blocks( $block['innerBlocks'], $user_id );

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
 * @param string $content Raw post content.
 * @param int    $user_id Optional user ID.
 * @return string
 */
function wp_mem_permissions_filter_blocks_for_viewer( $content, $user_id = 0 ) {
	$content = (string) $content;
	if ( '' === trim( $content ) || ! function_exists( 'has_blocks' ) || ! has_blocks( $content ) ) {
		return $content;
	}

	$parsed   = parse_blocks( $content );
	$filtered = wp_mem_permissions_filter_parsed_blocks( $parsed, $user_id );
	return serialize_blocks( $filtered );
}

/**
 * Guard direct /wp/v2/media/{id} REST reads when an attachment is associated with a
 * protected workspace object (private, draft, password-locked, trashed, or restricted DB/record).
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send to client.
 * @param array                                            $handler  Route handler.
 * @param WP_REST_Request                                  $request  Request object.
 * @return mixed
 */
function wp_mem_permissions_guard_media_rest( $response, $handler, $request ) {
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

	$parent_id = (int) $att->post_parent;
	if ( $parent_id <= 0 ) {
		return $response;
	}

	$parent = get_post( $parent_id );
	if ( ! ( $parent instanceof WP_Post ) || ! in_array( $parent->post_type, wp_mem_permissions_object_types(), true ) ) {
		return $response;
	}

	// Publicly published, unlocked pages/posts remain governed by core.
	$is_public_doc = in_array( $parent->post_type, array( 'page', 'post' ), true )
		&& 'publish' === $parent->post_status
		&& empty( $parent->post_password )
		&& 0 === (int) get_post_meta( $parent->ID, '_wp_mem_db', true );
	if ( $is_public_doc ) {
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
