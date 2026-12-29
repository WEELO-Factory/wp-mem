<?php
/**
 * Workspace ownership transfer when a member leaves (#359 / Notion 072).
 *
 * Uses WordPress authorship (`post_author`), site membership, and core user/post
 * capabilities to let an authorized owner preview and reassign a departing
 * member's workspace content (documents, databases, records, and associated
 * media) to another eligible site member without deleting accounts or touching
 * unrelated content.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_OWNERSHIP_WORKSPACE_TYPES' ) ) {
	define( 'WP_MEM_OWNERSHIP_WORKSPACE_TYPES', array( 'page', 'post', 'wp_mem_db', 'wp_mem_record' ) );
}

if ( ! defined( 'WP_MEM_OWNERSHIP_ACTIVE_STATUSES' ) ) {
	define( 'WP_MEM_OWNERSHIP_ACTIVE_STATUSES', array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' ) );
}

if ( ! defined( 'WP_MEM_OWNERSHIP_MEDIA_STATUSES' ) ) {
	define( 'WP_MEM_OWNERSHIP_MEDIA_STATUSES', array( 'inherit', 'private' ) );
}

/**
 * Return the current site ID (defaults to 1 outside WordPress multisite).
 */
function wp_mem_ownership_site_id(): int {
	return function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1;
}

/**
 * Check whether a user belongs to the current site.
 *
 * @param int $user_id User ID.
 * @param int $site_id Optional site ID.
 */
function wp_mem_ownership_is_site_member( int $user_id, int $site_id = 0 ): bool {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return false;
	}
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return false;
	}
	$site_id = $site_id > 0 ? (int) $site_id : wp_mem_ownership_site_id();
	if ( function_exists( 'is_user_member_of_blog' ) ) {
		return (bool) is_user_member_of_blog( $user_id, $site_id );
	}
	return true;
}

/**
 * Check whether the acting user holds workspace-owner reassignment capabilities.
 *
 * Requires membership on this site plus core user-removal capability
 * (`delete_users` on single-site or `remove_users` on multisite/single-site),
 * and when targeting another user, per-user `delete_user` or `remove_user`.
 *
 * @param int $actor_id     Acting user ID (defaults to current user).
 * @param int $from_user_id Optional departing user ID for per-user cap verification.
 */
function wp_mem_ownership_actor_can_transfer( int $actor_id = 0, int $from_user_id = 0 ): bool {
	$actor_id = $actor_id > 0 ? absint( $actor_id ) : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	if ( $actor_id <= 0 ) {
		return false;
	}
	if ( ! wp_mem_ownership_is_site_member( $actor_id ) ) {
		return false;
	}

	$has_owner_cap = user_can( $actor_id, 'delete_users' ) || user_can( $actor_id, 'remove_users' );
	if ( ! $has_owner_cap ) {
		return false;
	}

	$from_user_id = absint( $from_user_id );
	if ( $from_user_id > 0 && $from_user_id !== $actor_id ) {
		if ( ! user_can( $actor_id, 'delete_user', $from_user_id ) && ! user_can( $actor_id, 'remove_user', $from_user_id ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Check whether a candidate successor can manage transferred workspace content.
 *
 * Requires membership on this site and core editing capabilities for workspace
 * documents, databases, records, posts, and media. Optionally validates private
 * editing capabilities when private items are included in the transfer.
 *
 * @param int        $user_id             Candidate successor user ID.
 * @param array|null $required_caps       Optional additional capabilities required for selected items.
 */
function wp_mem_ownership_is_eligible_successor( int $user_id, mixed $required_caps = null ): bool {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 || ! wp_mem_ownership_is_site_member( $user_id ) ) {
		return false;
	}

	$base_caps = array( 'read', 'edit_pages', 'edit_posts' );
	foreach ( $base_caps as $cap ) {
		if ( ! user_can( $user_id, $cap ) ) {
			return false;
		}
	}

	if ( is_array( $required_caps ) ) {
		foreach ( $required_caps as $cap ) {
			if ( is_string( $cap ) && '' !== $cap && ! user_can( $user_id, $cap ) ) {
				return false;
			}
		}
	}

	return true;
}

/**
 * Format a compact public-safe member summary for ownership transfer responses.
 *
 * @param object $user WordPress user object.
 * @return array<string, mixed>
 */
function wp_mem_ownership_format_user( object $user ): array {
	$roles = isset( $user->roles ) && is_array( $user->roles ) ? array_values( array_map( 'strval', $user->roles ) ) : array();
	$name  = ! empty( $user->display_name ) ? (string) $user->display_name : (string) ( $user->user_login ?? '' );
	return array(
		'id'          => (int) $user->ID,
		'login'       => (string) ( $user->user_login ?? '' ),
		'displayName' => $name,
		'roles'       => $roles,
		'eligible'    => wp_mem_ownership_is_eligible_successor( (int) $user->ID ),
	);
}

/**
 * Build the core member-removal guidance payload.
 *
 * @param int $from_user_id Optional departing user ID.
 * @return array<string, mixed>
 */
function wp_mem_ownership_core_removal_info( int $from_user_id = 0 ): array {
	$site_id       = wp_mem_ownership_site_id();
	$is_multisite  = function_exists( 'is_multisite' ) && (bool) is_multisite();
	$users_url     = function_exists( 'admin_url' ) ? admin_url( 'users.php' ) : '/wp-admin/users.php';
	$remove_url    = $users_url;
	$from_user_id  = absint( $from_user_id );

	if ( $from_user_id > 0 && function_exists( 'add_query_arg' ) ) {
		$user = get_userdata( $from_user_id );
		if ( $user && ! empty( $user->user_login ) ) {
			$remove_url = add_query_arg( 's', rawurlencode( (string) $user->user_login ), $users_url );
		}
	}

	return array(
		'deletesAccount' => false,
		'scopedToSite'   => true,
		'siteId'         => $site_id,
		'isMultisite'    => $is_multisite,
		'usersAdminUrl'  => $users_url,
		'userRemoveUrl'  => $remove_url,
		'explanation'    => $is_multisite
			? __( 'Ownership transfer only reassigns workspace documents, databases, records and associated media on this site. It never deletes accounts or unrelated content. Finish offboarding by removing the member from this site in WordPress Users.', 'wp-mem' )
			: __( 'Ownership transfer only reassigns workspace documents, databases, records and associated media on this site. It never deletes accounts or unrelated content. Finish offboarding by removing or deleting the account in WordPress Users.', 'wp-mem' ),
	);
}

/**
 * Classify a supported workspace post into one of the four ownership categories.
 *
 * @param object $post Post object.
 * @return string 'documents'|'databases'|'records'|'media'|''
 */
function wp_mem_ownership_classify_post( mixed $post ): string {
	if ( ! is_object( $post ) || empty( $post->post_type ) ) {
		return '';
	}
	$type = (string) $post->post_type;
	if ( 'wp_mem_db' === $type ) {
		return 'databases';
	}
	if ( 'wp_mem_record' === $type ) {
		return 'records';
	}
	if ( 'page' === $type ) {
		$db_id = (int) get_post_meta( (int) $post->ID, '_wp_mem_db', true );
		return $db_id > 0 ? 'records' : 'documents';
	}
	if ( 'post' === $type ) {
		return 'documents';
	}
	if ( 'attachment' === $type ) {
		return 'media';
	}
	return '';
}

/**
 * Determine whether an attachment authored by the departing user is associated
 * with workspace content on this site (either attached via post_parent or
 * referenced from one of the departing user's workspace items).
 *
 * @param object   $attachment      Attachment post object.
 * @param object[] $workspace_posts Workspace posts authored by the departing user.
 * @return array{associated:bool,parentId:int,reason:string}
 */
function wp_mem_ownership_attachment_association( object $attachment, array $workspace_posts ): array {
	$att_id    = (int) $attachment->ID;
	$parent_id = (int) ( $attachment->post_parent ?? 0 );

	if ( $parent_id > 0 ) {
		$parent = get_post( $parent_id );
		if (
			is_object( $parent )
			&& in_array( (string) $parent->post_type, WP_MEM_OWNERSHIP_WORKSPACE_TYPES, true )
			&& in_array( (string) $parent->post_status, WP_MEM_OWNERSHIP_ACTIVE_STATUSES, true )
		) {
			return array(
				'associated' => true,
				'parentId'   => $parent_id,
				'reason'     => 'attached',
			);
		}
		return array(
			'associated' => false,
			'parentId'   => $parent_id,
			'reason'     => 'unrelated_parent',
		);
	}

	$att_url = function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( $att_id ) : '';

	foreach ( $workspace_posts as $item ) {
		$item_id = (int) $item->ID;
		if ( (int) get_post_meta( $item_id, '_thumbnail_id', true ) === $att_id ) {
			return array(
				'associated' => true,
				'parentId'   => $item_id,
				'reason'     => 'featured_image',
			);
		}

		$content = (string) ( $item->post_content ?? '' );
		if ( '' === $content ) {
			continue;
		}
		if (
			preg_match( '/\bwp-image-' . $att_id . '\b/', $content )
			|| preg_match( '/"(?:id|mediaId)"\s*:\s*' . $att_id . '(?:\D|$)/', $content )
			|| ( '' !== $att_url && false !== strpos( $content, $att_url ) )
		) {
			return array(
				'associated' => true,
				'parentId'   => $item_id,
				'reason'     => 'referenced',
			);
		}
	}

	return array(
		'associated' => false,
		'parentId'   => 0,
		'reason'     => 'unassociated',
	);
}

/**
 * Query all posts authored by a user on the current site across supported
 * workspace types, attachments, and other registered post types.
 *
 * Uses explicit post type lists rather than 'any' because wp_mem_db,
 * wp_mem_record, attachment, and internal CPTs set exclude_from_search=true.
 *
 * @param int $author_id Author user ID.
 * @return array{workspace:object[],attachments:object[],other:object[]}
 */
function wp_mem_ownership_query_author_posts( int $author_id ): array {
	$author_id = absint( $author_id );
	if ( $author_id <= 0 ) {
		return array(
			'workspace'   => array(),
			'attachments' => array(),
			'other'       => array(),
		);
	}

	$all_statuses = array_values(
		array_unique(
			array_merge(
				WP_MEM_OWNERSHIP_ACTIVE_STATUSES,
				WP_MEM_OWNERSHIP_MEDIA_STATUSES,
				array( 'auto-draft' )
			)
		)
	);

	$base_args = array(
		'author'                 => $author_id,
		'posts_per_page'         => -1,
		'orderby'                => 'ID',
		'order'                  => 'ASC',
		'suppress_filters'       => true,
		'no_found_rows'          => true,
		'update_post_term_cache' => false,
	);

	$workspace = get_posts(
		array_merge(
			$base_args,
			array(
				'post_type'   => WP_MEM_OWNERSHIP_WORKSPACE_TYPES,
				'post_status' => $all_statuses,
			)
		)
	);

	$attachments = get_posts(
		array_merge(
			$base_args,
			array(
				'post_type'   => array( 'attachment' ),
				'post_status' => array_values( array_unique( array_merge( WP_MEM_OWNERSHIP_MEDIA_STATUSES, array( 'trash', 'auto-draft' ) ) ) ),
			)
		)
	);

	$registered_types = function_exists( 'get_post_types' ) ? array_values( get_post_types( array(), 'names' ) ) : array();
	$other_types      = array_values( array_diff( $registered_types, array_merge( WP_MEM_OWNERSHIP_WORKSPACE_TYPES, array( 'attachment' ) ) ) );
	$other            = array();
	if ( ! empty( $other_types ) ) {
		$other = get_posts(
			array_merge(
				$base_args,
				array(
					'post_type'   => $other_types,
					'post_status' => $all_statuses,
				)
			)
		);
	}

	// Defensive post_author guard in case a custom filter or stub returns broader rows.
	$filter_author = static function ( $rows ) use ( $author_id ) {
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_object( $row ) && (int) ( $row->post_author ?? 0 ) === $author_id ) {
				$out[] = $row;
			}
		}
		return $out;
	};

	return array(
		'workspace'   => $filter_author( $workspace ),
		'attachments' => $filter_author( $attachments ),
		'other'       => $filter_author( $other ),
	);
}

/**
 * Compute deterministic ordering priority for transfer categories.
 *
 * Databases move before documents and records so parent database ownership is
 * already updated when child records are reassigned; media moves last.
 *
 * @param string $category Category name.
 */
function wp_mem_ownership_category_order( string $category ): int {
	$order = array(
		'databases' => 1,
		'documents' => 2,
		'records'   => 3,
		'media'     => 4,
	);
	return $order[ $category ] ?? 99;
}

/**
 * Compute a deterministic preview fingerprint over the site, users, and exact
 * selected item snapshots so any change between preview and confirm is detected.
 *
 * @param int                  $site_id      Site ID.
 * @param int                  $from_user_id Departing user ID.
 * @param int                  $to_user_id   Successor user ID.
 * @param array<int, array>    $items        Selected transferable item descriptors.
 */
function wp_mem_ownership_preview_fingerprint( int $site_id, int $from_user_id, int $to_user_id, array $items ): string {
	$normalized = array();
	foreach ( $items as $item ) {
		$normalized[] = array(
			'id'       => (int) $item['id'],
			'category' => (string) $item['category'],
			'postType' => (string) $item['postType'],
			'status'   => (string) $item['status'],
			'parentId' => (int) $item['parentId'],
		);
	}
	usort(
		$normalized,
		static function ( $a, $b ) {
			return $a['id'] <=> $b['id'];
		}
	);

	$payload = wp_json_encode(
		array(
			'v'          => 1,
			'siteId'     => (int) $site_id,
			'fromUserId' => (int) $from_user_id,
			'toUserId'   => (int) $to_user_id,
			'items'      => $normalized,
		)
	);
	return hash( 'sha256', (string) $payload );
}

/**
 * Collect required successor capabilities for a set of transferable items.
 *
 * @param array<int, array<string, mixed>> $items Transferable items.
 * @return string[]
 */
function wp_mem_ownership_required_successor_caps( array $items ): array {
	$caps = array( 'read', 'edit_pages', 'edit_posts' );
	foreach ( $items as $item ) {
		$type   = (string) ( $item['postType'] ?? '' );
		$status = (string) ( $item['status'] ?? '' );
		if ( in_array( $type, array( 'page', 'wp_mem_db', 'wp_mem_record' ), true ) ) {
			$caps[] = 'edit_pages';
			if ( 'private' === $status ) {
				$caps[] = 'edit_private_pages';
			}
		} elseif ( 'post' === $type ) {
			$caps[] = 'edit_posts';
			if ( 'private' === $status ) {
				$caps[] = 'edit_private_posts';
			}
		} elseif ( 'attachment' === $type ) {
			$caps[] = 'edit_posts';
		}
	}
	return array_values( array_unique( $caps ) );
}

/**
 * Format a concise display title for a post in preview/confirm responses.
 *
 * @param object $post Post object.
 */
function wp_mem_ownership_post_title( object $post ): string {
	$raw   = (string) ( $post->post_title ?? '' );
	$clean = function_exists( 'wp_strip_all_tags' ) ? trim( wp_strip_all_tags( $raw ) ) : trim( strip_tags( $raw ) );
	return '' !== $clean ? $clean : __( '(Untitled)', 'wp-mem' );
}

/**
 * Validate actor, source user, and target user for an ownership transfer request.
 *
 * @param int $actor_id     Acting user ID.
 * @param int $from_user_id Departing user ID.
 * @param int $to_user_id   Successor user ID.
 * @return array{siteId:int,fromUser:object,toUser:object}|WP_Error
 */
function wp_mem_ownership_validate_users( int $actor_id, int $from_user_id, int $to_user_id ): array|WP_Error {
	$actor_id     = absint( $actor_id );
	$from_user_id = absint( $from_user_id );
	$to_user_id   = absint( $to_user_id );
	$site_id      = wp_mem_ownership_site_id();

	if ( ! wp_mem_ownership_actor_can_transfer( $actor_id ) ) {
		return new WP_Error(
			'wp_mem_ownership_forbidden',
			__( 'You do not have permission to transfer workspace ownership on this site.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( $from_user_id <= 0 ) {
		return new WP_Error(
			'wp_mem_ownership_missing_source',
			__( 'Choose a departing member whose workspace content will be transferred.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $to_user_id <= 0 ) {
		return new WP_Error(
			'wp_mem_ownership_missing_target',
			__( 'Choose an eligible member to receive the transferred workspace content.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $from_user_id === $to_user_id ) {
		return new WP_Error(
			'wp_mem_ownership_same_user',
			__( 'The departing member and the successor must be different accounts.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$from_user = get_userdata( $from_user_id );
	if ( ! $from_user || ! wp_mem_ownership_is_site_member( $from_user_id, $site_id ) ) {
		return new WP_Error(
			'wp_mem_ownership_invalid_source',
			__( 'The departing member was not found on this site.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	if ( ! wp_mem_ownership_actor_can_transfer( $actor_id, $from_user_id ) ) {
		return new WP_Error(
			'wp_mem_ownership_forbidden',
			__( 'You do not have permission to reassign content from this member.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$to_user = get_userdata( $to_user_id );
	if ( ! $to_user || ! wp_mem_ownership_is_site_member( $to_user_id, $site_id ) ) {
		return new WP_Error(
			'wp_mem_ownership_invalid_target',
			__( 'The selected successor was not found on this site.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	if ( ! wp_mem_ownership_is_eligible_successor( $to_user_id ) ) {
		return new WP_Error(
			'wp_mem_ownership_ineligible_target',
			__( 'The selected successor does not have permission to manage workspace pages and posts on this site.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	return array(
		'siteId'   => $site_id,
		'fromUser' => $from_user,
		'toUser'   => $to_user,
	);
}

/**
 * Scan a departing user's complete authored inventory on the current site into
 * transferable workspace items and excluded/non-workspace items.
 *
 * Shared by preview, post-transfer verification, member listing, and #352
 * member-removal blocker checks so every surface agrees on exact scope.
 *
 * @param int $from_user_id Author user ID.
 * @param int $actor_id     Acting user ID for per-object edit checks.
 * @return array{
 *     items: array<int, array<string, mixed>>,
 *     counts: array{documents:int,databases:int,records:int,media:int},
 *     excluded: array{unrelatedTypes:int,unassociatedMedia:int,unauthorizedObjects:int,internal:int,total:int},
 *     excludedItems: array<int, array<string, mixed>>
 * }
 */
function wp_mem_ownership_scan_author_inventory( int $from_user_id, int $actor_id = 0 ): array {
	$from_user_id = absint( $from_user_id );
	$actor_id     = $actor_id > 0 ? absint( $actor_id ) : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	$queried      = wp_mem_ownership_query_author_posts( $from_user_id );

	$items          = array();
	$excluded_items = array();
	$counts         = array(
		'documents' => 0,
		'databases' => 0,
		'records'   => 0,
		'media'     => 0,
	);
	$excluded       = array(
		'unrelatedTypes'      => 0,
		'unassociatedMedia'   => 0,
		'unauthorizedObjects' => 0,
		'internal'            => 0,
		'total'               => 0,
	);

	$active_workspace_posts = array();

	foreach ( $queried['workspace'] as $post ) {
		$status = (string) ( $post->post_status ?? '' );
		if ( ! in_array( $status, WP_MEM_OWNERSHIP_ACTIVE_STATUSES, true ) ) {
			++$excluded['internal'];
			continue;
		}
		$category = wp_mem_ownership_classify_post( $post );
		if ( '' === $category ) {
			++$excluded['unrelatedTypes'];
			continue;
		}
		$active_workspace_posts[] = $post;

		if ( $actor_id > 0 && ! user_can( $actor_id, 'edit_post', (int) $post->ID ) ) {
			++$excluded['unauthorizedObjects'];
			$excluded_items[] = array(
				'id'       => (int) $post->ID,
				'title'    => wp_mem_ownership_post_title( $post ),
				'postType' => (string) $post->post_type,
				'category' => $category,
				'status'   => $status,
				'reason'   => 'unauthorized',
			);
			continue;
		}

		$database_id = 'records' === $category ? (int) get_post_meta( (int) $post->ID, '_wp_mem_db', true ) : 0;
		$items[]     = array(
			'id'         => (int) $post->ID,
			'title'      => wp_mem_ownership_post_title( $post ),
			'postType'   => (string) $post->post_type,
			'category'   => $category,
			'status'     => $status,
			'parentId'   => (int) ( $post->post_parent ?? 0 ),
			'databaseId' => $database_id,
		);
		++$counts[ $category ];
	}

	foreach ( $queried['attachments'] as $att ) {
		$status = (string) ( $att->post_status ?? '' );
		if ( ! in_array( $status, WP_MEM_OWNERSHIP_MEDIA_STATUSES, true ) ) {
			++$excluded['internal'];
			continue;
		}

		$assoc = wp_mem_ownership_attachment_association( $att, $active_workspace_posts );
		if ( ! $assoc['associated'] ) {
			++$excluded['unassociatedMedia'];
			$excluded_items[] = array(
				'id'       => (int) $att->ID,
				'title'    => wp_mem_ownership_post_title( $att ),
				'postType' => 'attachment',
				'category' => 'media',
				'status'   => $status,
				'reason'   => $assoc['reason'],
			);
			continue;
		}

		if ( $actor_id > 0 && ! user_can( $actor_id, 'edit_post', (int) $att->ID ) ) {
			++$excluded['unauthorizedObjects'];
			$excluded_items[] = array(
				'id'       => (int) $att->ID,
				'title'    => wp_mem_ownership_post_title( $att ),
				'postType' => 'attachment',
				'category' => 'media',
				'status'   => $status,
				'reason'   => 'unauthorized',
			);
			continue;
		}

		$items[] = array(
			'id'         => (int) $att->ID,
			'title'      => wp_mem_ownership_post_title( $att ),
			'postType'   => 'attachment',
			'category'   => 'media',
			'status'     => $status,
			'parentId'   => (int) $assoc['parentId'],
			'databaseId' => 0,
		);
		++$counts['media'];
	}

	foreach ( $queried['other'] as $other_post ) {
		$type   = (string) ( $other_post->post_type ?? '' );
		$status = (string) ( $other_post->post_status ?? '' );
		if ( 'revision' === $type || 'auto-draft' === $status ) {
			++$excluded['internal'];
			continue;
		}
		++$excluded['unrelatedTypes'];
		$excluded_items[] = array(
			'id'       => (int) $other_post->ID,
			'title'    => wp_mem_ownership_post_title( $other_post ),
			'postType' => $type,
			'category' => 'other',
			'status'   => $status,
			'reason'   => 'unrelated_type',
		);
	}

	$excluded['total'] = $excluded['unrelatedTypes'] + $excluded['unassociatedMedia'] + $excluded['unauthorizedObjects'] + $excluded['internal'];

	usort(
		$items,
		static function ( $a, $b ) {
			$cmp = wp_mem_ownership_category_order( $a['category'] ) <=> wp_mem_ownership_category_order( $b['category'] );
			return 0 !== $cmp ? $cmp : ( $a['id'] <=> $b['id'] );
		}
	);

	return array(
		'items'         => $items,
		'counts'        => $counts,
		'excluded'      => $excluded,
		'excludedItems' => $excluded_items,
	);
}

/**
 * Build a reconciled member-removal blocker report shared between #359
 * ownership transfer preview/confirm and #352 member removal.
 *
 * Clearly distinguishes transferable workspace content from excluded
 * non-workspace items (unassociated media, unrelated post types, inaccessible
 * items) so WordPress never silently deletes unrelated media and owners always
 * know when core WordPress Users reassignment ("Attribute all content to") is needed.
 *
 * @param int   $from_user_id   Departing member ID.
 * @param array $inventory      Output from wp_mem_ownership_scan_author_inventory().
 * @param bool  $after_transfer True when projecting remaining blockers after the previewed workspace items transfer.
 * @return array<string, mixed>
 */
function wp_mem_ownership_build_removal_blockers( int $from_user_id, array $inventory, bool $after_transfer = false ): array {
	$from_user_id = absint( $from_user_id );
	$is_multisite = function_exists( 'is_multisite' ) && (bool) is_multisite();
	$core_removal = wp_mem_ownership_core_removal_info( $from_user_id );
	$counts       = isset( $inventory['counts'] ) && is_array( $inventory['counts'] ) ? $inventory['counts'] : array();
	$excluded     = isset( $inventory['excluded'] ) && is_array( $inventory['excluded'] ) ? $inventory['excluded'] : array();

	$workspace_count = $after_transfer
		? 0
		: ( (int) ( $counts['documents'] ?? 0 ) + (int) ( $counts['databases'] ?? 0 ) + (int) ( $counts['records'] ?? 0 ) + (int) ( $counts['media'] ?? 0 ) );

	$unassociated_media   = (int) ( $excluded['unassociatedMedia'] ?? 0 );
	$unrelated_types      = (int) ( $excluded['unrelatedTypes'] ?? 0 );
	$unauthorized_objects = (int) ( $excluded['unauthorizedObjects'] ?? 0 );
	$non_workspace_total  = $unassociated_media + $unrelated_types + $unauthorized_objects;
	$total                = $workspace_count + $non_workspace_total;

	$can_remove_directly        = $is_multisite || 0 === $total;
	$requires_core_reassignment = ! $is_multisite && $non_workspace_total > 0;

	$blocking_items = array();
	if ( ! $after_transfer && isset( $inventory['items'] ) && is_array( $inventory['items'] ) ) {
		foreach ( $inventory['items'] as $item ) {
			$blocking_items[] = array(
				'id'       => (int) $item['id'],
				'title'    => (string) $item['title'],
				'postType' => (string) $item['postType'],
				'category' => (string) $item['category'],
				'status'   => (string) $item['status'],
				'reason'   => 'workspace_content',
			);
		}
	}
	if ( isset( $inventory['excludedItems'] ) && is_array( $inventory['excludedItems'] ) ) {
		foreach ( $inventory['excludedItems'] as $item ) {
			$blocking_items[] = array(
				'id'       => (int) $item['id'],
				'title'    => (string) $item['title'],
				'postType' => (string) $item['postType'],
				'category' => (string) $item['category'],
				'status'   => (string) $item['status'],
				'reason'   => (string) $item['reason'],
			);
		}
	}

	$non_workspace_parts = array();
	if ( $unassociated_media > 0 ) {
		$non_workspace_parts[] = $unassociated_media . ' ' . __( 'unassociated media', 'wp-mem' );
	}
	if ( $unrelated_types > 0 ) {
		$non_workspace_parts[] = $unrelated_types . ' ' . __( 'unrelated post type(s)', 'wp-mem' );
	}
	if ( $unauthorized_objects > 0 ) {
		$non_workspace_parts[] = $unauthorized_objects . ' ' . __( 'inaccessible item(s)', 'wp-mem' );
	}
	$non_workspace_summary = implode( ', ', $non_workspace_parts );

	if ( $is_multisite ) {
		$guidance = __( 'On multisite, removing this member from this site in WordPress Users leaves their account and non-workspace uploads intact.', 'wp-mem' );
	} elseif ( 0 === $total ) {
		$guidance = $after_transfer
			? __( 'No remaining authored items will block account removal after this transfer completes.', 'wp-mem' )
			: __( 'This member has no remaining authored items blocking removal.', 'wp-mem' );
	} elseif ( 0 === $workspace_count && $non_workspace_total > 0 ) {
		$guidance = sprintf(
			/* translators: %s: breakdown of remaining non-workspace items */
			__( 'No transferable workspace content remains, but %s still belong to this account and are intentionally left untouched by workspace transfer. To remove the account without deleting those files, open WordPress Users and choose “Attribute all content to” another member.', 'wp-mem' ),
			$non_workspace_summary
		);
	} elseif ( $workspace_count > 0 && $non_workspace_total > 0 ) {
		$guidance = sprintf(
			/* translators: 1: workspace item count, 2: breakdown of non-workspace items */
			__( 'This member still owns %1$d workspace item(s) and %2$s. Transfer workspace ownership first, then use WordPress Users (“Attribute all content to”) to reassign the remaining non-workspace items before deleting the account.', 'wp-mem' ),
			$workspace_count,
			$non_workspace_summary
		);
	} else {
		$guidance = sprintf(
			/* translators: %d: workspace item count */
			__( 'This member still owns %d workspace item(s). Transfer workspace ownership first, or reassign their content in WordPress Users before deleting the account.', 'wp-mem' ),
			$workspace_count
		);
	}

	$transfer_url = function_exists( 'admin_url' )
		? admin_url( 'users.php?page=wp-mem-ownership-transfer' )
		: '/wp-admin/users.php?page=wp-mem-ownership-transfer';
	if ( $from_user_id > 0 && function_exists( 'add_query_arg' ) ) {
		$transfer_url = add_query_arg( 'from_user', $from_user_id, $transfer_url );
	}

	return array(
		'total'                    => $total,
		'workspaceCount'           => $workspace_count,
		'unassociatedMedia'        => $unassociated_media,
		'unrelatedTypes'           => $unrelated_types,
		'unauthorizedObjects'      => $unauthorized_objects,
		'nonWorkspaceTotal'        => $non_workspace_total,
		'canRemoveDirectly'        => $can_remove_directly,
		'requiresCoreReassignment' => $requires_core_reassignment,
		'items'                    => array_values( $blocking_items ),
		'transferUrl'              => $transfer_url,
		'coreReassignmentUrl'      => (string) $core_removal['userRemoveUrl'],
		'guidance'                 => $guidance,
	);
}

/**
 * Inspect live member-removal blockers for a user on the current site.
 *
 * Called by #352 member removal and #359 post-transfer verification so both
 * workflows surface identical remaining items and core reassignment guidance.
 *
 * @param int $user_id  Target member user ID.
 * @param int $actor_id Acting user ID.
 * @return array<string, mixed>
 */
function wp_mem_ownership_get_removal_blockers( int $user_id, int $actor_id = 0 ): array {
	$inventory = wp_mem_ownership_scan_author_inventory( $user_id, $actor_id );
	return wp_mem_ownership_build_removal_blockers( $user_id, $inventory, false );
}

/**
 * Build a read-only ownership transfer preview showing exact scope, counts,
 * item details, exclusions, reconciled removal blockers, core removal guidance,
 * and a change-detection token.
 *
 * @param int $from_user_id Departing member ID.
 * @param int $to_user_id   Successor member ID.
 * @param int $actor_id     Optional acting user ID (defaults to current user).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_ownership_preview_transfer( int $from_user_id, int $to_user_id, int $actor_id = 0 ): array|WP_Error {
	$actor_id = $actor_id > 0 ? absint( $actor_id ) : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	$checked  = wp_mem_ownership_validate_users( $actor_id, $from_user_id, $to_user_id );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}

	$site_id        = $checked['siteId'];
	$from_user      = $checked['fromUser'];
	$to_user        = $checked['toUser'];
	$inventory      = wp_mem_ownership_scan_author_inventory( (int) $from_user->ID, $actor_id );
	$items          = $inventory['items'];
	$counts         = $inventory['counts'];
	$excluded       = $inventory['excluded'];
	$excluded_items = $inventory['excludedItems'];

	// Verify the successor can manage the exact private/type scope selected.
	$required_caps = wp_mem_ownership_required_successor_caps( $items );
	if ( ! wp_mem_ownership_is_eligible_successor( (int) $to_user->ID, $required_caps ) ) {
		return new WP_Error(
			'wp_mem_ownership_ineligible_target',
			__( 'The selected successor lacks the required capabilities to manage all private or typed content in this transfer.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	$total         = count( $items );
	$preview_token = wp_mem_ownership_preview_fingerprint( $site_id, (int) $from_user->ID, (int) $to_user->ID, $items );

	return array(
		'siteId'          => $site_id,
		'fromUser'        => wp_mem_ownership_format_user( $from_user ),
		'toUser'          => wp_mem_ownership_format_user( $to_user ),
		'counts'          => $counts,
		'total'           => $total,
		'items'           => $items,
		'excluded'        => $excluded,
		'excludedItems'   => $excluded_items,
		'removalBlockers' => wp_mem_ownership_build_removal_blockers( (int) $from_user->ID, $inventory, true ),
		'canConfirm'      => $total > 0,
		'previewToken'    => $preview_token,
		'coreRemoval'     => wp_mem_ownership_core_removal_info( (int) $from_user->ID ),
	);
}

/**
 * Reassign a single workspace post's author while preserving hierarchy, content,
 * metadata, references, visibility, and sharing grants.
 *
 * @param int    $post_id      Post ID.
 * @param int    $from_user_id Expected current author ID.
 * @param int    $to_user_id   Successor author ID.
 * @param string $category     Workspace category.
 * @return true|WP_Error
 */
function wp_mem_ownership_reassign_single_post( int $post_id, int $from_user_id, int $to_user_id, string $category ): bool|WP_Error {
	$post = get_post( (int) $post_id );
	if ( ! is_object( $post ) ) {
		return new WP_Error(
			'wp_mem_ownership_missing_post',
			__( 'This item no longer exists.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	if ( (int) $post->post_author !== (int) $from_user_id ) {
		return new WP_Error(
			'wp_mem_ownership_author_changed',
			__( 'This item is no longer authored by the departing member.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	if ( function_exists( 'apply_filters' ) ) {
		/**
		 * Allow pre-reassignment checks or fault injection in tests.
		 * Return a WP_Error to abort updating this specific post.
		 */
		$allowed = apply_filters( 'wp_mem_ownership_before_reassign_post', true, $post, (int) $to_user_id, (int) $from_user_id, $category );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( false === $allowed ) {
			return new WP_Error(
				'wp_mem_ownership_update_blocked',
				__( 'Ownership reassignment was blocked for this item.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
	}

	$added_filter = false;
	if ( function_exists( 'add_filter' ) && function_exists( 'remove_filter' ) ) {
		add_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		$added_filter = true;
	}

	try {
		$updated = wp_update_post(
			array(
				'ID'          => (int) $post->ID,
				'post_author' => (int) $to_user_id,
			),
			true
		);
	} finally {
		if ( $added_filter ) {
			remove_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		}
	}

	if ( is_wp_error( $updated ) ) {
		return $updated;
	}

	if ( (int) $updated !== (int) $post->ID ) {
		return new WP_Error(
			'wp_mem_ownership_update_failed',
			__( 'WordPress did not confirm the ownership update.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$after = get_post( (int) $post->ID );
	if ( ! is_object( $after ) || (int) $after->post_author !== (int) $to_user_id ) {
		return new WP_Error(
			'wp_mem_ownership_author_not_persisted',
			__( 'The new owner could not be verified after saving.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	if ( function_exists( 'do_action' ) ) {
		do_action( 'wp_mem_ownership_transferred_post', (int) $post->ID, (int) $from_user_id, (int) $to_user_id, $category );
	}

	return true;
}

/**
 * Execute a confirmed ownership transfer against a previously inspected preview.
 *
 * Requires explicit confirmation (`confirm === true`) and a matching
 * `previewToken`. If the previewed set changed before confirmation, aborts with
 * 409 Conflict and returns the refreshed preview. If individual post updates
 * fail, reports exact transferred and failed items plus a `retryPreviewToken`
 * so retrying only processes remaining items safely.
 *
 * @param int    $from_user_id  Departing member ID.
 * @param int    $to_user_id    Successor member ID.
 * @param string $preview_token Fingerprint returned by wp_mem_ownership_preview_transfer().
 * @param bool   $confirm       Must be strictly true.
 * @param int    $actor_id      Optional acting user ID (defaults to current user).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_ownership_confirm_transfer( int $from_user_id, int $to_user_id, mixed $preview_token, bool $confirm, int $actor_id = 0 ): array|WP_Error {
	$actor_id = $actor_id > 0 ? absint( $actor_id ) : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );

	if ( true !== $confirm ) {
		return new WP_Error(
			'wp_mem_ownership_confirmation_required',
			__( 'Explicit confirmation is required before transferring ownership.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$preview_token = is_string( $preview_token ) ? trim( $preview_token ) : '';
	if ( '' === $preview_token ) {
		return new WP_Error(
			'wp_mem_ownership_preview_required',
			__( 'Preview the transfer first and pass the returned previewToken to confirm.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$preview = wp_mem_ownership_preview_transfer( $from_user_id, $to_user_id, $actor_id );
	if ( is_wp_error( $preview ) ) {
		return $preview;
	}

	if ( ! hash_equals( (string) $preview['previewToken'], $preview_token ) ) {
		return new WP_Error(
			'wp_mem_ownership_preview_changed',
			__( 'Workspace content changed after the preview was created. Review the updated preview before confirming.', 'wp-mem' ),
			array(
				'status'  => 409,
				'preview' => $preview,
			)
		);
	}

	if ( empty( $preview['items'] ) ) {
		return new WP_Error(
			'wp_mem_ownership_nothing_to_transfer',
			__( 'This member has no workspace content to transfer on this site.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$transferred    = array();
	$transferred_id = array();
	$failed         = array();
	$counts         = array(
		'documents' => 0,
		'databases' => 0,
		'records'   => 0,
		'media'     => 0,
	);

	$from_id = (int) $preview['fromUser']['id'];
	$to_id   = (int) $preview['toUser']['id'];

	foreach ( $preview['items'] as $item ) {
		$item_id = (int) $item['id'];
		if ( ! user_can( $actor_id, 'edit_post', $item_id ) ) {
			$failed[] = array(
				'id'       => $item_id,
				'title'    => (string) $item['title'],
				'postType' => (string) $item['postType'],
				'category' => (string) $item['category'],
				'code'     => 'wp_mem_ownership_object_forbidden',
				'message'  => __( 'You no longer have permission to edit this item.', 'wp-mem' ),
			);
			continue;
		}

		$result = wp_mem_ownership_reassign_single_post( $item_id, $from_id, $to_id, (string) $item['category'] );
		if ( is_wp_error( $result ) ) {
			$failed[] = array(
				'id'       => $item_id,
				'title'    => (string) $item['title'],
				'postType' => (string) $item['postType'],
				'category' => (string) $item['category'],
				'code'     => (string) $result->get_error_code(),
				'message'  => (string) $result->get_error_message(),
			);
			continue;
		}

		$transferred[]    = $item;
		$transferred_id[] = $item_id;
		++$counts[ $item['category'] ];
	}

	$transferred_count = count( $transferred );
	$failed_count      = count( $failed );
	$completed         = 0 === $failed_count;
	$status            = $completed ? 'completed' : ( $transferred_count > 0 ? 'partial' : 'failed' );

	$retry_token      = '';
	$remaining_count  = 0;
	$removal_blockers = wp_mem_ownership_get_removal_blockers( $from_id, $actor_id );
	if ( ! $completed ) {
		$next_preview = wp_mem_ownership_preview_transfer( $from_id, $to_id, $actor_id );
		if ( ! is_wp_error( $next_preview ) ) {
			$retry_token     = (string) $next_preview['previewToken'];
			$remaining_count = (int) $next_preview['total'];
		}
	}

	$response = array(
		'siteId'            => (int) $preview['siteId'],
		'fromUser'          => $preview['fromUser'],
		'toUser'            => $preview['toUser'],
		'status'            => $status,
		'completed'         => $completed,
		'counts'            => $counts,
		'transferredCount'  => $transferred_count,
		'transferredIds'    => $transferred_id,
		'transferred'       => $transferred,
		'failedCount'       => $failed_count,
		'failed'            => $failed,
		'remainingCount'    => $remaining_count,
		'retryPreviewToken' => $retry_token,
		'removalBlockers'   => $removal_blockers,
		'coreRemoval'       => wp_mem_ownership_core_removal_info( $from_id ),
	);

	if ( function_exists( 'do_action' ) ) {
		do_action( 'wp_mem_ownership_transfer_completed', $response );
	}

	return $response;
}

/**
 * List site members for ownership transfer discovery (departing candidates with
 * transferable item counts + eligible successors).
 *
 * @param int $actor_id Optional acting user ID (defaults to current user).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_ownership_list_members( int $actor_id = 0 ): array|WP_Error {
	$actor_id = $actor_id > 0 ? absint( $actor_id ) : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	if ( ! wp_mem_ownership_actor_can_transfer( $actor_id ) ) {
		return new WP_Error(
			'wp_mem_ownership_forbidden',
			__( 'You do not have permission to view workspace ownership transfer options on this site.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$site_id = wp_mem_ownership_site_id();
	$users   = get_users(
		array(
			'blog_id' => $site_id,
			'orderby' => 'display_name',
			'order'   => 'ASC',
		)
	);

	$members    = array();
	$successors = array();

	foreach ( (array) $users as $user ) {
		if ( ! is_object( $user ) || ! wp_mem_ownership_is_site_member( (int) $user->ID, $site_id ) ) {
			continue;
		}
		$entry     = wp_mem_ownership_format_user( $user );
		$inventory = wp_mem_ownership_scan_author_inventory( (int) $user->ID, $actor_id );
		$doc_count = (int) $inventory['counts']['documents'];
		$db_count  = (int) $inventory['counts']['databases'];
		$rec_count = (int) $inventory['counts']['records'];
		$med_count = (int) $inventory['counts']['media'];

		$entry['counts'] = array(
			'documents' => $doc_count,
			'databases' => $db_count,
			'records'   => $rec_count,
			'media'     => $med_count,
			'total'     => $doc_count + $db_count + $rec_count + $med_count,
		);
		$entry['nonWorkspaceCount'] = (int) (
			$inventory['excluded']['unassociatedMedia']
			+ $inventory['excluded']['unrelatedTypes']
			+ $inventory['excluded']['unauthorizedObjects']
		);
		$entry['canTransferFrom'] = wp_mem_ownership_actor_can_transfer( $actor_id, (int) $user->ID );

		$members[] = $entry;
		if ( $entry['eligible'] ) {
			$successors[] = array(
				'id'          => $entry['id'],
				'login'       => $entry['login'],
				'displayName' => $entry['displayName'],
				'roles'       => $entry['roles'],
			);
		}
	}

	return array(
		'siteId'      => $site_id,
		'members'     => $members,
		'successors'  => $successors,
		'coreRemoval' => wp_mem_ownership_core_removal_info(),
	);
}

/**
 * Permission callback for wp-mem/v1 ownership transfer REST endpoints.
 */
function wp_mem_ownership_rest_permission(): bool|WP_Error {
	if ( ! is_user_logged_in() ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'Authentication is required.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	if ( ! wp_mem_ownership_actor_can_transfer() ) {
		return new WP_Error(
			'wp_mem_ownership_forbidden',
			__( 'You do not have permission to transfer workspace ownership on this site.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Register wp-mem/v1 ownership transfer REST routes.
 */
function wp_mem_ownership_register_routes(): void {
	$namespace = 'wp-mem/v1';

	register_rest_route(
		$namespace,
		'/ownership-transfer/members',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_ownership_rest_members',
			'permission_callback' => 'wp_mem_ownership_rest_permission',
		)
	);

	register_rest_route(
		$namespace,
		'/ownership-transfer/preview',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_ownership_rest_preview',
			'permission_callback' => 'wp_mem_ownership_rest_permission',
			'args'                => array(
				'fromUserId' => array(
					'required'          => true,
					'validate_callback' => static fn( $value ) => is_numeric( $value ) && (int) $value > 0,
					'sanitize_callback' => 'absint',
				),
				'toUserId'   => array(
					'required'          => true,
					'validate_callback' => static fn( $value ) => is_numeric( $value ) && (int) $value > 0,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/ownership-transfer/confirm',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_ownership_rest_confirm',
			'permission_callback' => 'wp_mem_ownership_rest_permission',
			'args'                => array(
				'fromUserId'   => array(
					'required'          => true,
					'validate_callback' => static fn( $value ) => is_numeric( $value ) && (int) $value > 0,
					'sanitize_callback' => 'absint',
				),
				'toUserId'     => array(
					'required'          => true,
					'validate_callback' => static fn( $value ) => is_numeric( $value ) && (int) $value > 0,
					'sanitize_callback' => 'absint',
				),
				'previewToken' => array(
					'required'          => true,
					'validate_callback' => static fn( $value ) => is_string( $value ) && '' !== trim( $value ),
					'sanitize_callback' => 'sanitize_text_field',
				),
				'confirm'      => array(
					'required'          => true,
					'validate_callback' => static fn( $value ) => is_bool( $value ),
				),
			),
		)
	);
}

/**
 * REST callback: GET /wp-mem/v1/ownership-transfer/members.
 */
function wp_mem_ownership_rest_members(): WP_REST_Response|WP_Error {
	$result = wp_mem_ownership_list_members();
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

/**
 * REST callback: GET /wp-mem/v1/ownership-transfer/preview.
 *
 * @param WP_REST_Request $request Request.
 */
function wp_mem_ownership_rest_preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$result = wp_mem_ownership_preview_transfer(
		(int) $request->get_param( 'fromUserId' ),
		(int) $request->get_param( 'toUserId' )
	);
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

/**
 * REST callback: POST /wp-mem/v1/ownership-transfer/confirm.
 *
 * @param WP_REST_Request $request Request.
 */
function wp_mem_ownership_rest_confirm( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$confirm = $request->get_param( 'confirm' );
	$result  = wp_mem_ownership_confirm_transfer(
		(int) $request->get_param( 'fromUserId' ),
		(int) $request->get_param( 'toUserId' ),
		(string) $request->get_param( 'previewToken' ),
		true === $confirm
	);
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

/**
 * Build inline configuration payload for the ownership transfer UI script.
 *
 * @param string $surface 'workspace' or 'admin'.
 * @param int    $initial_from Optional preselected departing user ID.
 * @return array<string, mixed>
 */
function wp_mem_ownership_ui_config( string $surface = 'workspace', int $initial_from = 0 ): array {
	$rest_root = function_exists( 'rest_url' ) ? rtrim( esc_url_raw( rest_url() ), '/' ) . '/' : '';
	return array(
		'surface'       => $surface,
		'siteId'        => wp_mem_ownership_site_id(),
		'initialFromId' => absint( $initial_from ),
		'restRoot'      => $rest_root,
		'nonce'         => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '',
		'usersAdminUrl' => function_exists( 'admin_url' ) ? esc_url_raw( admin_url( 'users.php' ) ) : '/wp-admin/users.php',
		'transferUrl'   => function_exists( 'admin_url' ) ? esc_url_raw( admin_url( 'users.php?page=wp-mem-ownership-transfer' ) ) : '/wp-admin/users.php?page=wp-mem-ownership-transfer',
		'workspaceUrl'  => function_exists( 'home_url' ) ? esc_url_raw( home_url( '/' ) ) : '/',
	);
}

/**
 * Enqueue the ownership transfer UI script inside the authenticated workspace
 * for authorized owners without modifying shared workspace bundles.
 */
function wp_mem_ownership_enqueue_workspace_assets(): void {
	if ( ! function_exists( 'wp_mem_is_workspace_request' ) || ! wp_mem_is_workspace_request() ) {
		return;
	}
	if ( ! wp_mem_ownership_actor_can_transfer() ) {
		return;
	}
	$script = WP_MEM_DIR . 'assets/admin/ownership-transfer.js';
	if ( ! is_file( $script ) ) {
		return;
	}

	wp_register_script(
		'wp-mem-ownership-transfer',
		WP_MEM_URL . 'assets/admin/ownership-transfer.js',
		array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
		(string) filemtime( $script ),
		true
	);
	$config = wp_json_encode( wp_mem_ownership_ui_config( 'workspace' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	wp_add_inline_script( 'wp-mem-ownership-transfer', 'window.wpMemOwnershipConfig = ' . ( $config ?: '{}' ) . ';', 'before' );
	wp_enqueue_script( 'wp-mem-ownership-transfer' );

	// Ensure the standalone workspace template prints this module alongside wp-mem-workspace.
	$scripts = wp_scripts();
	if ( isset( $scripts->registered['wp-mem-workspace'] ) && ! in_array( 'wp-mem-ownership-transfer', $scripts->registered['wp-mem-workspace']->deps, true ) ) {
		$scripts->registered['wp-mem-workspace']->deps[] = 'wp-mem-ownership-transfer';
	}
}

/**
 * Render a progressive-enhancement workspace control for authorized owners
 * inside the sidebar admin controls region.
 */
function wp_mem_ownership_workspace_control(): void {
	if ( ! wp_mem_ownership_actor_can_transfer() ) {
		return;
	}
	$url = admin_url( 'users.php?page=wp-mem-ownership-transfer' );
	echo '<p><a data-wm-account-link="ownership-transfer" href="' . esc_url( $url ) . '">' . esc_html__( 'Transfer ownership', 'wp-mem' ) . '</a></p>';
}

/**
 * Register the Users → Transfer ownership admin screen.
 *
 * Always registers the submenu with core user-removal capability so WordPress
 * hides it from non-owners and returns 403 on unauthorized direct requests.
 */
function wp_mem_ownership_register_admin_menu(): void {
	$cap  = ( function_exists( 'is_multisite' ) && is_multisite() ) || ( ! current_user_can( 'delete_users' ) && current_user_can( 'remove_users' ) )
		? 'remove_users'
		: 'delete_users';
	$hook = add_users_page(
		__( 'Transfer workspace ownership', 'wp-mem' ),
		__( 'Transfer ownership', 'wp-mem' ),
		$cap,
		'wp-mem-ownership-transfer',
		'wp_mem_ownership_render_admin_page'
	);
	if ( $hook ) {
		add_action( 'load-' . $hook, 'wp_mem_ownership_enqueue_admin_assets' );
	}
}

/**
 * Enqueue scripts/styles on the Users → Transfer ownership screen.
 */
function wp_mem_ownership_enqueue_admin_assets(): void {
	if ( ! wp_mem_ownership_actor_can_transfer() ) {
		return;
	}
	$script = WP_MEM_DIR . 'assets/admin/ownership-transfer.js';
	if ( ! is_file( $script ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pre-selection hint only; preview/confirm enforce permissions.
	$initial_from = isset( $_GET['from_user'] ) ? absint( $_GET['from_user'] ) : 0;

	wp_enqueue_style( 'wp-components' );
	wp_enqueue_script(
		'wp-mem-ownership-transfer',
		WP_MEM_URL . 'assets/admin/ownership-transfer.js',
		array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
		(string) filemtime( $script ),
		true
	);
	$config = wp_json_encode( wp_mem_ownership_ui_config( 'admin', $initial_from ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	wp_add_inline_script( 'wp-mem-ownership-transfer', 'window.wpMemOwnershipConfig = ' . ( $config ?: '{}' ) . ';', 'before' );
}

/**
 * Render the Users → Transfer ownership admin page container.
 */
function wp_mem_ownership_render_admin_page(): void {
	if ( ! wp_mem_ownership_actor_can_transfer() ) {
		wp_die( esc_html__( 'You do not have permission to transfer workspace ownership on this site.', 'wp-mem' ), '', array( 'response' => 403 ) );
	}
	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'Transfer workspace ownership', 'wp-mem' ) . '</h1>';
	echo '<p>' . esc_html__( 'Preview and reassign a departing member’s workspace documents, databases, records and associated media to another eligible member on this site before removing their account in WordPress Users.', 'wp-mem' ) . '</p>';
	echo '<div id="wp-mem-ownership-transfer-root"></div>';
	echo '</div>';
}

/**
 * Add a row action on WordPress Users linking directly to workspace ownership
 * transfer for a member before offboarding.
 *
 * @param array<string, string> $actions Existing row actions.
 * @param WP_User               $user    Row user object.
 * @return array<string, string>
 */
function wp_mem_ownership_user_row_action( array $actions, mixed $user ): array {
	if ( ! ( $user instanceof WP_User ) || ! wp_mem_ownership_actor_can_transfer( 0, (int) $user->ID ) ) {
		return $actions;
	}
	$url = add_query_arg(
		array(
			'page'      => 'wp-mem-ownership-transfer',
			'from_user' => (int) $user->ID,
		),
		admin_url( 'users.php' )
	);
	$actions['wp_mem_transfer_ownership'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Transfer workspace content', 'wp-mem' ) . '</a>';
	return $actions;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_ownership_register_routes' );
	add_action( 'wp_enqueue_scripts', 'wp_mem_ownership_enqueue_workspace_assets', 20 );
	add_action( 'wp_mem_entry_switch_controls', 'wp_mem_ownership_workspace_control', 25 );
	add_action( 'admin_menu', 'wp_mem_ownership_register_admin_menu' );
	add_filter( 'user_row_actions', 'wp_mem_ownership_user_row_action', 10, 2 );
}
