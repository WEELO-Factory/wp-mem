<?php

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/shared.php';

/**
 * Strict readability check for workspace documents (pages, posts, and records).
 *
 * Enforces tree readability plus parent database visibility for database records.
 *
 * @param int $page_id Candidate post ID.
 * @param int $user_id Optional user ID (defaults to current user).
 */
function wp_mem_mcp_navigation_favorite_visible( int $page_id, int $user_id = 0 ): bool {
	$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
	if ( $page_id <= 0 || $user_id <= 0 ) {
		return false;
	}

	if ( ! wp_mem_tree_can_read_favorite( $page_id, $user_id ) ) {
		return false;
	}

	if ( wp_mem_tree_is_record( $page_id ) && $user_id === (int) get_current_user_id() ) {
		return wp_mem_permissions_can_read_document( $page_id, null, WP_Mem_Document_Read_Policy::Document );
	}

	return true;
}

/**
 * Compute current user's workspace creation and editing capabilities.
 *
 * @param int $page_id Optional page ID for object-scoped edit checks (including sharing grants).
 * @return array{canCreate: bool, canCreatePost: bool, canEditPages: bool, canEditTarget: bool}
 */
function wp_mem_mcp_navigation_user_permissions( int $page_id = 0 ): array {
	$page_type       = get_post_type_object( 'page' );
	$post_type       = get_post_type_object( 'post' );
	$can_create      = $page_type && ! empty( $page_type->cap->create_posts )
		? current_user_can( $page_type->cap->create_posts )
		: current_user_can( 'edit_pages' );
	$can_create_post = $post_type && ! empty( $post_type->cap->create_posts )
		? current_user_can( $post_type->cap->create_posts )
		: current_user_can( 'edit_posts' );
	$can_edit_pages  = current_user_can( 'edit_pages' );

	$can_edit_target = $can_edit_pages;
	if ( $page_id > 0 ) {
		$post = get_post( $page_id );
		if ( $post instanceof WP_Post ) {
			if ( 'wp_mem_db' === $post->post_type ) {
				$can_edit_target = function_exists( 'wp_mem_databases_can_edit_post' )
					? wp_mem_databases_can_edit_post( $post )
					: current_user_can( 'edit_post', $post->ID );
			} elseif ( function_exists( 'wp_mem_document_can_edit' ) ) {
				$can_edit_target = wp_mem_document_can_edit( $post );
			} else {
				$can_edit_target = wp_mem_tree_can_edit_page( $post, (int) get_current_user_id() );
			}
		} else {
			$can_edit_target = false;
		}
	}

	return array(
		'canCreate'     => (bool) $can_create,
		'canCreatePost' => (bool) $can_create_post,
		'canEditPages'  => (bool) $can_edit_pages,
		'canEditTarget' => (bool) $can_edit_target,
	);
}

/**
 * Return platform modifier prefixes from includes/workspace-manifest.json.
 *
 * @param string $platform 'mac' or 'standard'.
 * @return array{mod: string, shiftMod: string}
 */
function wp_mem_mcp_navigation_platform_mods( string $platform ): array {
	return wp_mem_shared_platform_mods( $platform );
}

/**
 * Shared JSON Schema definitions for reusable navigation output structures.
 *
 * @param string $kind Schema identifier.
 * @return array<string, mixed>
 */
function wp_mem_mcp_navigation_schema( string $kind ): array {
	switch ( $kind ) {
		case 'tree_page':
			return wp_mem_mcp_object(
				array(
					'id'           => wp_mem_mcp_id( 'Document post ID.' ),
					'postType'     => wp_mem_mcp_string( 'WordPress post type.', array( 'page', 'post' ) ),
					'title'        => wp_mem_mcp_string( 'Plain-text document title.' ),
					'parent'       => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Readable parent page ID, or 0 for top-level documents.',
					),
					'status'       => wp_mem_mcp_string( 'WordPress post status.' ),
					'section'      => wp_mem_mcp_string( 'Sidebar section for this viewer.', array( 'personal', 'shared' ) ),
					'canEdit'      => array( 'type' => 'boolean', 'description' => 'Whether the current user can edit this document.' ),
					'isEmptyDraft' => array( 'type' => 'boolean', 'description' => 'Whether this is a draft with no visible body content.' ),
					'protected'    => array( 'type' => 'boolean', 'description' => 'Whether the document has a post password.' ),
					'sourceIcon'   => wp_mem_mcp_string( 'Confirmed source icon, if known.' ),
					'menuOrder'    => array( 'type' => 'integer', 'description' => 'Sibling sort order.' ),
				),
				array( 'id', 'postType', 'title', 'parent', 'status', 'section', 'canEdit', 'isEmptyDraft', 'protected', 'menuOrder' )
			);

		case 'pin_item':
			return wp_mem_mcp_object(
				array(
					'id'        => wp_mem_mcp_id( 'Pinned document ID.' ),
					'postType'  => wp_mem_mcp_string( 'WordPress post type.' ),
					'title'     => wp_mem_mcp_string( 'Plain-text document title.' ),
					'status'    => wp_mem_mcp_string( 'WordPress post status.' ),
					'section'   => wp_mem_mcp_string( 'Sidebar section for this viewer.', array( 'personal', 'shared' ) ),
					'protected' => array( 'type' => 'boolean', 'description' => 'Whether the document has a post password.' ),
				),
				array( 'id', 'postType', 'title', 'status', 'section', 'protected' )
			);

		case 'recent_item':
			return wp_mem_mcp_object(
				array(
					'id'           => wp_mem_mcp_id( 'Recently visited document ID.' ),
					'postType'     => wp_mem_mcp_string( 'WordPress post type.' ),
					'title'        => wp_mem_mcp_string( 'Plain-text document title.' ),
					'status'       => wp_mem_mcp_string( 'WordPress post status.' ),
					'section'      => wp_mem_mcp_string( 'Sidebar section for this viewer.', array( 'personal', 'shared' ) ),
					'protected'    => array( 'type' => 'boolean', 'description' => 'Whether the document has a post password.' ),
					'visitedAt'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Unix timestamp of the last visit.' ),
					'hasShares'    => array( 'type' => 'boolean', 'description' => 'Active sharing grants or links, independent of WordPress roles, publication and resharing policy.' ),
					'isEmptyDraft' => array( 'type' => 'boolean', 'description' => 'For pages and posts, whether this is a draft with no visible body content.' ),
					'visibility'   => wp_mem_mcp_string( 'Selected audience at publication.', array( 'private', 'internal', 'public' ) ),
				),
				array( 'id', 'postType', 'title', 'status', 'section', 'protected', 'visitedAt', 'hasShares', 'isEmptyDraft' )
			);

		case 'route':
			return wp_mem_mcp_object(
				array(
					'view'       => wp_mem_mcp_string( 'Workspace view identifier.', array( 'read', 'database' ) ),
					'id'         => wp_mem_mcp_id( 'Target object ID.' ),
					'discussion' => wp_mem_mcp_object(
						array(
							'scope'    => wp_mem_mcp_string( 'Discussion context scope.', array( 'comment', 'note' ) ),
							'threadId' => wp_mem_mcp_string( 'Target comment or thread identifier.' ),
						),
						array( 'scope', 'threadId' )
					),
				),
				array( 'view', 'id' )
			);

		case 'wiki_entry':
			return wp_mem_mcp_object(
				array(
					'id'                   => wp_mem_mcp_id( 'Wiki page ID.' ),
					'title'                => wp_mem_mcp_string( 'Page title.' ),
					'url'                  => wp_mem_mcp_string( 'Permalink URL.' ),
					'editUrl'              => array( 'type' => array( 'string', 'null' ), 'description' => 'Admin edit URL when caller can review, else null.' ),
					'path'                 => wp_mem_mcp_list( wp_mem_mcp_string( 'Readable ancestor title.' ) ),
					'ownerId'              => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Credited WordPress post_author user ID (sole page owner), or 0.' ),
					'ownerName'            => array( 'type' => array( 'string', 'null' ), 'description' => 'Owner display name, distinct from reviewer, or null.' ),
					'modifiedAt'           => array( 'type' => array( 'string', 'null' ), 'description' => 'UTC ISO 8601 last-modified timestamp, or null.' ),
					'wikiCategory'         => array( 'type' => array( 'string', 'null' ), 'description' => 'Legacy category alias (guide, policy, decision) or custom section key, or null when uncategorized.' ),
					'section'              => array( 'type' => array( 'string', 'null' ), 'description' => 'Stable section key within the owning handbook, or null when uncategorized.' ),
					'sectionLabel'         => array( 'type' => array( 'string', 'null' ), 'description' => 'Display name of the assigned section, or null when uncategorized.' ),
					'reviewStatus'         => array( 'type' => array( 'string', 'null' ), 'enum' => array( 'verified', 'needs_review', null ) ),
					'reviewedBy'           => array( 'type' => array( 'integer', 'null' ), 'description' => 'Reviewer user ID, or null if unreviewed.' ),
					'reviewedByName'       => array( 'type' => array( 'string', 'null' ), 'description' => 'Reviewer display name, or null.' ),
					'reviewedAt'           => array( 'type' => array( 'string', 'null' ), 'description' => 'UTC ISO 8601 review timestamp, or null.' ),
					'reviewNote'           => array( 'type' => array( 'string', 'null' ), 'description' => 'Review note, or null.' ),
					'reviewExpiresAt'      => array( 'type' => array( 'string', 'null' ), 'description' => 'Canonical UTC ISO 8601 verification expiry deadline, or null when indefinite or not verified.' ),
					'reviewExpiresAtLocal' => array( 'type' => array( 'string', 'null' ), 'description' => 'Verification expiry deadline formatted in the site time zone, or null.' ),
					'reviewExpiresAtInput' => array( 'type' => array( 'string', 'null' ), 'description' => 'Site-local YYYY-MM-DDTHH:MM value for datetime-local inputs, or null.' ),
					'reviewExpired'        => array( 'type' => 'boolean', 'description' => 'True when a verification deadline has passed and triggered Needs review.' ),
					'reviewStatusReason'   => array( 'type' => array( 'string', 'null' ), 'enum' => array( 'expired', 'content_changed', null ), 'description' => 'Machine-readable reason for automatic Needs review, or null.' ),
					'siteTimezone'         => wp_mem_mcp_string( 'WordPress site time zone label used for local expiry formatting.' ),
					'canReview'            => array( 'type' => 'boolean', 'description' => 'Whether the current user can update review status.' ),
					'canAssignSection'     => array( 'type' => 'boolean', 'description' => 'Whether a wiki index row allows section changes.' ),
				),
				array( 'id', 'title', 'url', 'editUrl', 'path', 'ownerId', 'ownerName', 'modifiedAt', 'wikiCategory', 'section', 'sectionLabel', 'reviewStatus', 'reviewedBy', 'reviewedByName', 'reviewedAt', 'reviewNote', 'reviewExpiresAt', 'reviewExpiresAtLocal', 'reviewExpiresAtInput', 'reviewExpired', 'reviewStatusReason', 'siteTimezone', 'canReview' )
			);

		case 'wiki_section_definition':
			return wp_mem_mcp_object(
				array(
					'key'            => wp_mem_mcp_string( 'Stable section key within the handbook.' ),
					'label'          => wp_mem_mcp_string( 'Human-readable section name.' ),
					'count'          => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of visible pages in this section.' ),
					'legacyCategory' => array( 'type' => array( 'string', 'null' ), 'description' => 'Legacy category alias (guide, policy, decision) or null for custom sections.' ),
				),
				array( 'key', 'label', 'count', 'legacyCategory' )
			);

		case 'wiki_home_summary':
			return wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Readable wiki home page ID.' ),
					'title' => wp_mem_mcp_string( 'Readable wiki home page title.' ),
				),
				array( 'id', 'title' )
			);

		case 'wiki_nested_home':
			return wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Readable nested wiki home page ID.' ),
					'title' => wp_mem_mcp_string( 'Readable nested wiki home title.' ),
					'url'   => wp_mem_mcp_string( 'Permalink URL.' ),
					'path'  => wp_mem_mcp_list( wp_mem_mcp_string( 'Readable ancestor title.' ) ),
				),
				array( 'id', 'title', 'url', 'path' )
			);

		case 'wiki_home':
			return wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Readable wiki home page ID.' ),
					'title' => wp_mem_mcp_string( 'Plain-text wiki home title.' ),
					'kind'  => wp_mem_mcp_string( 'Destination kind: home (authored page home) or legacy (configured Team Wiki index).', array( 'home', 'legacy' ) ),
					'route' => wp_mem_mcp_object(
						array(
							'view' => wp_mem_mcp_string( 'Workspace view identifier.', array( 'read', 'wiki' ) ),
							'id'   => array(
								'type'        => 'integer',
								'minimum'     => 0,
								'description' => 'Target wiki home page ID, or 0 for the legacy wiki index route.',
							),
						),
						array( 'view', 'id' )
					),
				),
				array( 'id', 'title', 'kind', 'route' )
			);

		case 'wiki_index':
			$entry = wp_mem_mcp_navigation_schema( 'wiki_entry' );
			return wp_mem_mcp_object(
				array(
					'rootPageId'           => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Accessible wiki home/root page ID, or 0 if unset or inaccessible.' ),
					'configuredRootPageId' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Saved site root, or 0 if unset or inaccessible. Browsing another home leaves this setting unchanged.' ),
					'rootTitle'            => array( 'type' => array( 'string', 'null' ), 'description' => 'Accessible wiki home/root title, or null.' ),
					'isExplicitHome'       => array( 'type' => 'boolean', 'description' => 'True when this home is explicitly enabled via _wp_mem_wiki_home.' ),
					'includeUncategorized' => array( 'type' => 'boolean', 'description' => 'True when readable uncategorized descendants are automatically included.' ),
					'totalPages'           => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of readable listed pages matching the query.' ),
					'countsByStatus'       => wp_mem_mcp_object(
						array(
							'verified'     => array( 'type' => 'integer', 'minimum' => 0 ),
							'needs_review' => array( 'type' => 'integer', 'minimum' => 0 ),
						),
						array( 'verified', 'needs_review' )
					),
					'isWikiHome'           => array( 'type' => 'boolean', 'description' => 'Whether the scoped root page is an explicit _wp_mem_wiki_home page.' ),
					'view'                 => wp_mem_mcp_string( 'Applied wiki view mode.', array( 'home', 'all_pages', 'owned' ) ),
					'unreviewedCount'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of matching readable pages with no review status yet.' ),
					'availableSections'    => wp_mem_mcp_list(
						wp_mem_mcp_object(
							array(
								'key'   => wp_mem_mcp_string( 'Section slug key.' ),
								'label' => wp_mem_mcp_string( 'Human-readable section label.' ),
								'count' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Readable page count in this section.' ),
							),
							array( 'key', 'label', 'count' )
						)
					),
					'owners'               => wp_mem_mcp_list(
						wp_mem_mcp_object(
							array(
								'id'   => wp_mem_mcp_id( 'Credited WordPress author user ID.' ),
								'name' => wp_mem_mcp_string( 'Owner display name.' ),
							),
							array( 'id', 'name' )
						)
					),
					'items'                => wp_mem_mcp_list( $entry ),
					'pagination'           => wp_mem_mcp_object(
						array(
							'page'       => array( 'type' => 'integer', 'minimum' => 1 ),
							'perPage'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
							'totalItems' => array( 'type' => 'integer', 'minimum' => 0 ),
							'totalPages' => array( 'type' => 'integer', 'minimum' => 1 ),
							'hasMore'    => array( 'type' => 'boolean' ),
						),
						array( 'page', 'perPage', 'totalItems', 'totalPages', 'hasMore' )
					),
					'canManageSections'    => array( 'type' => 'boolean', 'description' => 'Whether the current user can add, rename, or remove sections for this handbook.' ),
					'sectionDefinitions'   => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_section_definition' ) ),
					'sections'             => array(
						'type'                 => 'object',
						'description'          => 'Map of stable section keys (plus uncategorized for opted-in homes) to readable wiki entries.',
						'additionalProperties' => wp_mem_mcp_list( $entry ),
					),
					'nestedHomes'          => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_nested_home' ) ),
					'homes'                => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_home_summary' ) ),
					'wikiHomes'            => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_home' ) ),
				),
				array( 'rootPageId', 'rootTitle', 'totalPages', 'countsByStatus', 'includeUncategorized', 'canManageSections', 'homes', 'wikiHomes', 'sectionDefinitions', 'sections', 'configuredRootPageId', 'isWikiHome', 'view', 'unreviewedCount', 'availableSections', 'owners', 'items', 'pagination' )
			);

		case 'capture_draft':
			return wp_mem_mcp_object(
				array(
					'title'      => wp_mem_mcp_string( 'Pending task title.' ),
					'text'       => wp_mem_mcp_string( 'Pending task details.' ),
					'ownerId'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional task owner WordPress user ID, or 0.' ),
					'dueDate'    => wp_mem_mcp_string( 'Optional due date in YYYY-MM-DD format, or empty string.' ),
					'databaseId' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional readable target database ID, or 0.' ),
					'updatedAt'  => wp_mem_mcp_string( 'UTC ISO 8601 timestamp when the draft was saved.' ),
				),
				array( 'title', 'text', 'ownerId', 'dueDate', 'databaseId', 'updatedAt' )
			);
	}

	return array( 'type' => 'object' );
}

/**
 * Execute get-tree: read accessible workspace tree, section partition, and user nav state.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_get_tree( array $input ): array|WP_Error {
	$data = wp_mem_mcp_request( 'GET', '/tree' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$section  = isset( $input['section'] ) ? (string) $input['section'] : 'all';
	$pages    = isset( $data['pages'] ) && is_array( $data['pages'] ) ? $data['pages'] : array();
	$personal = array();
	$shared   = array();

	foreach ( $pages as $page ) {
		if ( ! is_array( $page ) ) {
			continue;
		}
		if ( ( $page['section'] ?? '' ) === 'personal' ) {
			$personal[] = $page;
		} else {
			$shared[] = $page;
		}
	}

	if ( 'personal' === $section ) {
		$pages  = $personal;
		$shared = array();
	} elseif ( 'shared' === $section ) {
		$pages    = $shared;
		$personal = array();
	}

	$pins = array();
	foreach ( ( isset( $data['pins'] ) && is_array( $data['pins'] ) ? $data['pins'] : array() ) as $pin_id ) {
		$pin_id = (int) $pin_id;
		if ( wp_mem_mcp_navigation_favorite_visible( $pin_id ) ) {
			$pins[] = $pin_id;
		}
	}

	$pin_items = array();
	foreach ( ( isset( $data['pinItems'] ) && is_array( $data['pinItems'] ) ? $data['pinItems'] : array() ) as $item ) {
		if ( is_array( $item ) && isset( $item['id'] ) && wp_mem_mcp_navigation_favorite_visible( (int) $item['id'] ) ) {
			$pin_items[] = $item;
		}
	}

	$recents = array();
	foreach ( ( isset( $data['recents'] ) && is_array( $data['recents'] ) ? $data['recents'] : array() ) as $item ) {
		if ( is_array( $item ) && isset( $item['id'] ) && wp_mem_mcp_navigation_favorite_visible( (int) $item['id'] ) ) {
			$recents[] = $item;
		}
	}

	$last_page_id = isset( $data['lastPageId'] ) ? (int) $data['lastPageId'] : 0;
	if ( $last_page_id > 0 && ! wp_mem_mcp_navigation_favorite_visible( $last_page_id ) ) {
		$last_page_id = 0;
	}

	$wiki_homes = array();
	foreach ( ( isset( $data['wikiHomes'] ) && is_array( $data['wikiHomes'] ) ? $data['wikiHomes'] : array() ) as $home ) {
		if ( is_array( $home ) && isset( $home['id'] ) && wp_mem_mcp_navigation_favorite_visible( (int) $home['id'] ) ) {
			$wiki_homes[] = $home;
		}
	}

	return array(
		'section'      => $section,
		'pages'        => array_values( $pages ),
		'sections'     => array(
			'personal' => array_values( $personal ),
			'shared'   => array_values( $shared ),
		),
		'sectionNotes' => array(
			'personal' => (string) ( $data['sectionNotes']['personal'] ?? wp_mem_tree_personal_section_note() ),
		),
		'expanded'     => array_values( isset( $data['expanded'] ) && is_array( $data['expanded'] ) ? $data['expanded'] : array() ),
		'pins'         => array_values( $pins ),
		'pinItems'     => array_values( $pin_items ),
		'recents'      => array_values( $recents ),
		'lastPageId'   => $last_page_id,
		'wikiHomes'    => array_values( $wiki_homes ),
	);
}

/**
 * Permission callback for set-tree-branch.
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_set_tree_branch( array $input ): bool|WP_Error {
	if ( isset( $input['pageId'] ) ) {
		$page_id = (int) $input['pageId'];
		$user_id = (int) get_current_user_id();
		if ( 'page' !== get_post_type( $page_id ) || wp_mem_tree_is_record( $page_id ) || ! wp_mem_permissions_can_read_document( $page_id, $user_id, WP_Mem_Document_Read_Policy::Document ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You do not have access to this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return wp_mem_tree_rest_permission();
}

/**
 * Execute set-tree-branch: expand/collapse one branch or replace the expanded branch list.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_set_tree_branch( array $input ): array|WP_Error {
	$has_page = isset( $input['pageId'] );
	$has_list = array_key_exists( 'expandedIds', $input );

	if ( $has_page === $has_list ) {
		return new WP_Error(
			'wp_mem_invalid_params',
			__( 'Provide either pageId with expanded, or expandedIds, not both.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $has_page ) {
		if ( ! array_key_exists( 'expanded', $input ) || ! is_bool( $input['expanded'] ) ) {
			return new WP_Error(
				'wp_mem_invalid_params',
				__( 'Provide a boolean expanded value when updating a single branch.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		return wp_mem_mcp_request(
			'POST',
			'/tree/expanded',
			array(
				'pageId'   => (int) $input['pageId'],
				'expanded' => (bool) $input['expanded'],
			)
		);
	}

	if ( array_key_exists( 'expanded', $input ) ) {
		return new WP_Error(
			'wp_mem_invalid_params',
			__( 'Do not combine expanded with expandedIds.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$ids = array_map( 'intval', (array) $input['expandedIds'] );

	return wp_mem_mcp_request(
		'POST',
		'/tree/expanded',
		array( 'expanded' => array_values( $ids ) )
	);
}

/**
 * Execute record-page-visit using the same stable deduplication rule as the workspace (#32).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_record_visit( array $input ): array|WP_Error {
	$page_id = (int) $input['pageId'];

	return wp_mem_mcp_request( 'POST', '/tree/visit', array( 'pageId' => $page_id ) );
}

/**
 * Permission callback for quick-capture.
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_capture( array $input ): bool|WP_Error {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$kind        = isset( $input['kind'] ) ? (string) $input['kind'] : 'note';
	$database_id = isset( $input['databaseId'] ) ? (int) $input['databaseId'] : 0;
	$parent_id   = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	$target_id   = isset( $input['targetId'] ) ? (int) $input['targetId'] : 0;

	if ( $target_id > 0 && 0 === $database_id && 0 === $parent_id ) {
		if ( ! wp_mem_commands_can_update_capture_target( $target_id ) ) {
			return new WP_Error(
				'wp_mem_target_forbidden',
				__( 'You do not have permission to update the selected item.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	if ( 'task' === $kind && $database_id > 0 && ! wp_mem_commands_can_create_in_db( $database_id ) ) {
		return new WP_Error(
			'wp_mem_destination_forbidden',
			__( 'You do not have permission to add tasks to the selected database.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( 0 === $database_id && $parent_id > 0 ) {
		if ( 'page' !== get_post_type( $parent_id ) || ! wp_mem_commands_can_edit_page( $parent_id ) ) {
			return new WP_Error(
				'wp_mem_parent_forbidden',
				__( 'You do not have permission to add pages under the selected parent.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Permission callback for request-capture-access (#33, #386).
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_request_capture_access( array $input ): bool|WP_Error {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$database_id = isset( $input['databaseId'] ) ? (int) $input['databaseId'] : 0;
	if ( $database_id > 0 ) {
		$candidate = get_post( $database_id );
		if ( ! ( $candidate instanceof WP_Post ) || 'wp_mem_db' !== $candidate->post_type || ! wp_mem_commands_can_read_db( $candidate ) ) {
			return new WP_Error(
				'wp_mem_destination_forbidden',
				__( 'You do not have access to the selected database.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Execute find-capture-matches: surface accessible matching notes/records before capturing (#33, #381).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_find_capture_matches( array $input ): array|WP_Error {
	$params = array();
	if ( isset( $input['title'] ) ) {
		$params['title'] = (string) $input['title'];
	}
	if ( isset( $input['text'] ) ) {
		$params['text'] = (string) $input['text'];
	}
	if ( isset( $input['kind'] ) ) {
		$params['kind'] = (string) $input['kind'];
	}
	if ( isset( $input['databaseId'] ) ) {
		$params['databaseId'] = (int) $input['databaseId'];
	}
	if ( isset( $input['limit'] ) ) {
		$params['limit'] = (int) $input['limit'];
	}

	return wp_mem_mcp_request( 'POST', '/capture/matches', $params );
}

/**
 * Permission callback for save-capture-draft (#33, #420).
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_save_capture_draft( array $input ): bool|WP_Error {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$database_id = isset( $input['databaseId'] ) ? (int) $input['databaseId'] : 0;
	if ( $database_id > 0 && ! wp_mem_commands_can_read_db( $database_id ) ) {
		return new WP_Error(
			'wp_mem_destination_forbidden',
			__( 'You do not have access to the selected database.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Permission callback for discard-capture-draft (#33, #420).
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_discard_capture_draft( array $input ): bool|WP_Error {
	unset( $input );
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute save-capture-draft: persist the current user's private per-site pending task draft (#33, #420).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_save_capture_draft( array $input ): array|WP_Error {
	$payload = array();
	if ( isset( $input['title'] ) ) {
		$payload['title'] = (string) $input['title'];
	}
	if ( isset( $input['text'] ) ) {
		$payload['text'] = (string) $input['text'];
	}
	if ( isset( $input['ownerId'] ) ) {
		$payload['ownerId'] = (int) $input['ownerId'];
	}
	if ( isset( $input['dueDate'] ) ) {
		$payload['dueDate'] = (string) $input['dueDate'];
	}
	if ( isset( $input['databaseId'] ) ) {
		$payload['databaseId'] = (int) $input['databaseId'];
	}

	return wp_mem_mcp_request( 'POST', '/capture/draft', $payload );
}

/**
 * Execute request-capture-access: request edit access to a readable database or a new task database (#33, #386).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_request_capture_access( array $input ): array|WP_Error {
	$payload = array();
	if ( isset( $input['databaseId'] ) ) {
		$payload['databaseId'] = (int) $input['databaseId'];
	}
	if ( isset( $input['note'] ) ) {
		$payload['note'] = (string) $input['note'];
	}

	return wp_mem_mcp_request( 'POST', '/capture/access-request', $payload );
}

/**
 * Execute quick-capture: validate destination, update target, owner & date parameters, then dispatch to /capture.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_quick_capture( array $input ): array|WP_Error {
	$kind         = isset( $input['kind'] ) ? (string) $input['kind'] : 'note';
	$title        = isset( $input['title'] ) ? trim( (string) $input['title'] ) : '';
	$text         = isset( $input['text'] ) ? trim( (string) $input['text'] ) : '';
	$database_id  = isset( $input['databaseId'] ) ? (int) $input['databaseId'] : 0;
	$parent_id    = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	$target_id    = isset( $input['targetId'] ) ? (int) $input['targetId'] : 0;
	$base_version = isset( $input['baseVersion'] ) ? trim( (string) $input['baseVersion'] ) : '';
	$owner_id     = isset( $input['ownerId'] ) ? (int) $input['ownerId'] : 0;
	$due_date     = isset( $input['dueDate'] ) ? trim( (string) $input['dueDate'] ) : '';

	if ( '' === $title && '' === $text ) {
		return new WP_Error(
			'wp_mem_capture_empty',
			__( 'Enter a title or note before saving.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $target_id > 0 && ( $database_id > 0 || $parent_id > 0 ) ) {
		return new WP_Error(
			'wp_mem_invalid_destination',
			__( 'Do not combine targetId with databaseId or parentId.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 0 === $target_id && 'note' === $kind && $database_id > 0 ) {
		return new WP_Error(
			'wp_mem_invalid_destination',
			__( 'A databaseId can only be used when kind is task.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $database_id > 0 && $parent_id > 0 ) {
		return new WP_Error(
			'wp_mem_invalid_destination',
			__( 'Provide either databaseId or parentId, not both.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $owner_id > 0 ) {
		if ( 0 === $target_id && 'task' !== $kind ) {
			return new WP_Error(
				'wp_mem_invalid_owner',
				__( 'An ownerId can only be set when kind is task.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		if ( ! wp_mem_commands_is_valid_owner( $owner_id ) ) {
			return new WP_Error(
				'wp_mem_invalid_owner',
				__( 'Select a valid workspace member as the task owner.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	if ( '' !== $due_date ) {
		if ( 0 === $target_id && 'task' !== $kind ) {
			return new WP_Error(
				'wp_mem_invalid_due_date',
				__( 'A dueDate can only be set when kind is task.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		if ( '' === wp_mem_commands_normalize_date( $due_date ) ) {
			return new WP_Error(
				'wp_mem_invalid_due_date',
				__( 'dueDate must be a valid calendar date in YYYY-MM-DD format.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	$payload = array(
		'kind'  => $kind,
		'title' => $title,
		'text'  => $text,
	);
	if ( $target_id > 0 ) {
		$payload['targetId'] = $target_id;
	}
	if ( '' !== $base_version ) {
		$payload['baseVersion'] = $base_version;
	}
	if ( $database_id > 0 ) {
		$payload['databaseId'] = $database_id;
	}
	if ( $parent_id > 0 ) {
		$payload['parentId'] = $parent_id;
	}
	if ( $owner_id > 0 ) {
		$payload['ownerId'] = $owner_id;
	}
	if ( '' !== $due_date ) {
		$payload['dueDate'] = $due_date;
	}
	if ( isset( $input['clientRequestId'] ) && '' !== trim( (string) $input['clientRequestId'] ) ) {
		$payload['clientRequestId'] = (string) $input['clientRequestId'];
	}

	$result = wp_mem_mcp_request( 'POST', '/capture', $payload );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$post_id          = isset( $result['id'] ) ? (int) $result['id'] : 0;
	$result['status'] = $post_id > 0 ? (string) get_post_status( $post_id ) : '';
	if ( ! isset( $result['database'] ) ) {
		$db_post            = ! empty( $result['databaseId'] ) ? get_post( (int) $result['databaseId'] ) : null;
		$result['database'] = ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : '';
	}

	return $result;
}

/**
 * Execute search-workspace: validate date bounds and dispatch to GET /search.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_search_workspace( array $input ): array|WP_Error {
	$params = array();

	if ( isset( $input['q'] ) ) {
		$params['q'] = (string) $input['q'];
	}
	if ( isset( $input['type'] ) ) {
		$params['type'] = (string) $input['type'];
	}
	if ( isset( $input['author'] ) ) {
		$params['author'] = (int) $input['author'];
	}
	if ( isset( $input['limit'] ) ) {
		$params['limit'] = (int) $input['limit'];
	}
	if ( isset( $input['offset'] ) ) {
		$params['offset'] = (int) $input['offset'];
	}

	$date_check = wp_mem_commands_validate_date_range(
		(string) ( $input['from'] ?? '' ),
		(string) ( $input['to'] ?? '' )
	);
	if ( '' !== $date_check['error'] ) {
		return new WP_Error(
			$date_check['code'],
			$date_check['error'],
			array( 'status' => 400 )
		);
	}
	if ( '' !== $date_check['from'] ) {
		$params['from'] = $date_check['from'];
	}
	if ( '' !== $date_check['to'] ) {
		$params['to'] = $date_check['to'];
	}

	return wp_mem_mcp_request( 'GET', '/search', $params );
}

/**
 * Execute jump-to-page: permission-aware title lookup without recording a visit.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_jump_to_page( array $input ): array|WP_Error {
	$query = trim( (string) ( $input['query'] ?? '' ) );
	if ( '' === $query ) {
		return new WP_Error(
			'wp_mem_empty_query',
			__( 'Enter a page title or phrase to jump to.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$type  = isset( $input['type'] ) ? (string) $input['type'] : 'all';
	$limit = isset( $input['limit'] ) ? max( 1, min( 50, (int) $input['limit'] ) ) : 10;

	$user_id       = (int) get_current_user_id();
	$workspace_url = function_exists( 'wp_mem_entry_workspace_url' )
		? rtrim( (string) wp_mem_entry_workspace_url(), '/' ) . '/'
		: home_url( '/' );
	$lower_query   = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );

	$post_types = 'post' === $type ? 'post' : WP_MEM_DOCUMENT_TYPES;
	$candidates = wp_mem_workspace_posts(
		array(
			'post_type'              => $post_types,
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'suppress_filters'       => false,
			'orderby'                => array(
				'modified' => 'DESC',
				'ID'       => 'DESC',
			),
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		)
	);

	$matches    = array();
	$page_cache = array();
	$db_cache   = array();

	foreach ( $candidates as $post ) {
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}

		$page_cache[ $post->ID ] = $post;

		$db_id     = absint( get_post_meta( $post->ID, '_wp_mem_db', true ) );
		$is_record = $db_id > 0;
		$kind      = $is_record ? 'record' : (string) $post->post_type;
		if ( 'all' !== $type && $kind !== $type ) {
			continue;
		}

		$title = wp_mem_commands_safe_title( $post );
		$pos   = wp_mem_commands_stripos( $title, $query );
		if ( false === $pos ) {
			continue;
		}

		$lower_title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
		if ( $lower_title === $lower_query ) {
			$rank = 0;
		} elseif ( 0 === $pos ) {
			$rank = 1;
		} elseif ( preg_match( '/(?:^|[\s\/\-_:(])' . preg_quote( $lower_query, '/' ) . '/u', $lower_title ) ) {
			$rank = 2;
		} else {
			$rank = 3;
		}

		$context = '';
		if ( $is_record ) {
			if ( ! isset( $db_cache[ $db_id ] ) ) {
				$db_post            = get_post( $db_id );
				$db_cache[ $db_id ] = ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : __( 'Database', 'wp-mem' );
			}
			$context = $db_cache[ $db_id ];
		} elseif ( 'page' === $post->post_type && $post->post_parent > 0 ) {
			$parent_post = $page_cache[ $post->post_parent ] ?? get_post( $post->post_parent );
			if ( $parent_post instanceof WP_Post && 'page' === $parent_post->post_type && wp_mem_permissions_can_read_document( $parent_post, null, WP_Mem_Document_Read_Policy::Document ) ) {
				$context = wp_mem_commands_safe_title( $parent_post );
			}
		}

		$dates = wp_mem_commands_format_dates( $post->post_modified_gmt, $post->post_modified );
		$item  = array(
			'pageId'       => (int) $post->ID,
			'title'        => $title,
			'type'         => $kind,
			'status'       => (string) $post->post_status,
			'section'      => wp_mem_tree_classify_section( $post, $user_id ),
			'context'      => $context,
			'updatedAt'    => $dates['iso'],
			'route'        => array(
				'view' => 'read',
				'id'   => (int) $post->ID,
			),
			'workspaceUrl' => $workspace_url . '#/read/' . (int) $post->ID,
			'_rank'        => $rank,
			'_ts'          => $dates['ts'],
		);

		if ( $is_record ) {
			$item['databaseId']    = $db_id;
			$item['databaseRoute'] = array(
				'view' => 'database',
				'id'   => $db_id,
			);
		}

		$matches[] = $item;
	}

	usort(
		$matches,
		static function ( array $a, array $b ): int {
			if ( $a['_rank'] !== $b['_rank'] ) {
				return $a['_rank'] <=> $b['_rank'];
			}
			if ( $a['_ts'] !== $b['_ts'] ) {
				return $b['_ts'] <=> $a['_ts'];
			}
			$title_cmp = strcasecmp( $a['title'], $b['title'] );
			if ( 0 !== $title_cmp ) {
				return $title_cmp;
			}
			return $b['pageId'] <=> $a['pageId'];
		}
	);

	$total   = count( $matches );
	$trimmed = array_slice( $matches, 0, $limit );
	foreach ( $trimmed as &$match ) {
		unset( $match['_rank'], $match['_ts'] );
	}
	unset( $match );

	return array(
		'query'               => $query,
		'total'               => $total,
		'matches'             => array_values( $trimmed ),
		'openAbility'         => 'wp-mem/get-document',
		'recordVisitAbility'  => 'wp-mem/record-page-visit',
	);
}

/**
 * Execute get-wiki-index: read capability-filtered, searchable, sortable, paginated wiki index (#38, #497).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_get_wiki_index( array $input ): array|WP_Error {
	$section_arg  = isset( $input['section'] ) ? sanitize_key( (string) $input['section'] ) : '';
	$category_arg = isset( $input['category'] ) ? sanitize_key( (string) $input['category'] ) : '';
	if ( '' !== $section_arg && 'all' !== $section_arg && '' !== $category_arg && 'all' !== $category_arg ) {
		if ( WP_Mem_Feature_38_Wiki::canonical_section_key( $section_arg ) !== WP_Mem_Feature_38_Wiki::canonical_section_key( $category_arg ) ) {
			return new WP_Error(
				'wp_mem_invalid_params',
				__( 'Provide matching section and category filters, or omit one of them.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	$params = array();
	if ( isset( $input['rootPageId'] ) ) {
		$params['root_page_id'] = (int) $input['rootPageId'];
	}
	if ( isset( $input['view'] ) ) {
		$params['view'] = (string) $input['view'];
	}
	if ( isset( $input['query'] ) ) {
		$params['query'] = (string) $input['query'];
	}
	if ( isset( $input['category'] ) ) {
		$params['category'] = (string) $input['category'];
	}
	if ( isset( $input['section'] ) ) {
		$params['section'] = (string) $input['section'];
	}
	if ( isset( $input['reviewStatus'] ) ) {
		$params['review_status'] = (string) $input['reviewStatus'];
	}
	if ( isset( $input['ownerId'] ) ) {
		$params['owner'] = (int) $input['ownerId'];
	}
	if ( array_key_exists( 'ownedByMe', $input ) ) {
		$params['owned_by_me'] = (bool) $input['ownedByMe'];
	}
	if ( array_key_exists( 'includeUncategorized', $input ) ) {
		$params['include_uncategorized'] = (bool) $input['includeUncategorized'];
	}
	if ( isset( $input['sortBy'] ) ) {
		$params['sort_by'] = (string) $input['sortBy'];
	}
	if ( isset( $input['sortDirection'] ) ) {
		$params['sort_direction'] = (string) $input['sortDirection'];
	}
	if ( isset( $input['page'] ) ) {
		$params['page'] = (int) $input['page'];
	}
	if ( isset( $input['perPage'] ) ) {
		$params['per_page'] = (int) $input['perPage'];
	}

	// The shared builder checks access before deriving choices, counts and pagination.
	return wp_mem_mcp_request( 'GET', '/wiki/index', $params );
}

/**
 * Permission callback for set-wiki-root.
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_set_wiki_root( array $input ): bool|WP_Error {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'forbidden',
			__( 'You are not allowed to configure the wiki root page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$root_page_id = isset( $input['rootPageId'] ) ? (int) $input['rootPageId'] : 0;
	if ( $root_page_id > 0 ) {
		if ( wp_mem_tree_is_record( $root_page_id )
			|| ! class_exists( 'WP_Mem_Feature_38_Wiki' )
			|| ! WP_Mem_Feature_38_Wiki::can_read_page( $root_page_id )
			|| ! wp_mem_permissions_can_read_document( $root_page_id, (int) get_current_user_id(), WP_Mem_Document_Read_Policy::Document ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Selected wiki root page is not accessible.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Execute set-wiki-root: set or clear the team wiki root page.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_set_wiki_root( array $input ): array|WP_Error {
	$root_page_id = (int) $input['rootPageId'];
	return wp_mem_mcp_request( 'POST', '/wiki/root', array( 'root_page_id' => $root_page_id ) );
}

/**
 * Permission callback for review-wiki-page and set-wiki-page-section.
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_review_wiki_page( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	if ( $page_id <= 0
		|| wp_mem_tree_is_record( $page_id )
		|| ! class_exists( 'WP_Mem_Feature_38_Wiki' )
		|| ! WP_Mem_Feature_38_Wiki::can_review_page( $page_id ) ) {
		return new WP_Error(
			'forbidden',
			__( 'You are not allowed to update this wiki page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute review-wiki-page: update wiki verification state, note, and optional category/section.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_review_wiki_page( array $input ): array|WP_Error {
	$page_id = (int) $input['pageId'];
	$body    = array(
		'status' => (string) $input['status'],
	);

	if ( array_key_exists( 'note', $input ) ) {
		$body['note'] = (string) $input['note'];
	}
	if ( array_key_exists( 'section', $input ) && array_key_exists( 'category', $input )
		&& WP_Mem_Feature_38_Wiki::canonical_section_key( (string) $input['section'] ) !== WP_Mem_Feature_38_Wiki::canonical_section_key( (string) $input['category'] ) ) {
		return new WP_Error(
			'wp_mem_invalid_params',
			__( 'Provide either section or category, not conflicting values.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( array_key_exists( 'section', $input ) ) {
		$body['section'] = (string) $input['section'];
	} elseif ( array_key_exists( 'category', $input ) ) {
		$body['category'] = (string) $input['category'];
	}
	if ( array_key_exists( 'expiresAt', $input ) ) {
		$body['expires_at'] = $input['expiresAt'];
	}
	if ( isset( $input['rootPageId'] ) ) {
		$body['root_page_id'] = (int) $input['rootPageId'];
	}

	return wp_mem_mcp_request( 'POST', '/wiki/pages/' . $page_id . '/review', $body );
}

/**
 * Execute set-wiki-page-section: assign, change, or clear a page's wiki section without touching review metadata.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_set_wiki_page_section( array $input ): array|WP_Error {
	$page_id = (int) $input['pageId'];
	$body    = array(
		'section' => isset( $input['section'] ) ? (string) $input['section'] : '',
	);
	if ( isset( $input['rootPageId'] ) ) {
		$body['root_page_id'] = (int) $input['rootPageId'];
	}

	return wp_mem_mcp_request( 'POST', '/wiki/pages/' . $page_id . '/section', $body );
}

/**
 * Permission callback for manage-wiki-sections.
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_manage_wiki_sections( array $input ): bool|WP_Error {
	$root_page_id = isset( $input['rootPageId'] ) ? (int) $input['rootPageId'] : 0;
	if ( $root_page_id <= 0
		|| ! current_user_can( 'edit_pages' )
		|| wp_mem_tree_is_record( $root_page_id )
		|| ! current_user_can( 'edit_post', $root_page_id )
		|| ! class_exists( 'WP_Mem_Feature_38_Wiki' ) ) {
		return new WP_Error(
			'forbidden',
			__( 'You are not allowed to manage sections for this wiki.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( WP_Mem_Feature_38_Wiki::is_wiki_home( $root_page_id ) && ! WP_Mem_Feature_38_Wiki::can_manage_sections( $root_page_id ) ) {
		return new WP_Error(
			'forbidden',
			__( 'You are not allowed to manage sections for this wiki.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute manage-wiki-sections: add, rename, or remove custom sections for one wiki handbook.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_navigation_manage_wiki_sections( array $input ): array|WP_Error {
	$body = array(
		'root_page_id' => (int) $input['rootPageId'],
		'action'       => (string) $input['action'],
	);
	if ( array_key_exists( 'label', $input ) ) {
		$body['label'] = (string) $input['label'];
	}
	if ( array_key_exists( 'sectionKey', $input ) ) {
		$body['section_key'] = (string) $input['sectionKey'];
	}

	return wp_mem_mcp_request( 'POST', '/wiki/sections', $body );
}

/**
 * Permission callback for get-command-guide (checks optional pageId readability).
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_get_command_guide( array $input ): bool|WP_Error {
	if ( isset( $input['pageId'] ) ) {
		if ( ! wp_mem_mcp_navigation_favorite_visible( (int) $input['pageId'] ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You do not have access to this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Build the permission-filtered keyboard command and shortcut catalog (#17).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>
 */
function wp_mem_mcp_navigation_get_command_guide( array $input ): array {
	$page_id  = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	$platform = isset( $input['platform'] ) ? (string) $input['platform'] : 'standard';
	$category = isset( $input['category'] ) ? (string) $input['category'] : 'all';
	$query    = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';

	$perms = wp_mem_mcp_navigation_user_permissions( $page_id );
	$mods  = wp_mem_mcp_navigation_platform_mods( $platform );
	$mod   = $mods['mod'];
	$shift = $mods['shiftMod'];

	$definitions = array(
		// Workspace navigation & discovery (readable by all signed-in users).
		array(
			'id'                    => 'search',
			'label'                 => 'Open workspace search & command palette',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => $mod . 'K',
			'alternateKeys'         => array( 'Ctrl+K', '⌘K' ),
			'description'           => 'Search readable pages, posts and comments, or jump to a page by title. Search for records inside a database.',
			'keywords'              => array( 'search', 'palette', 'find', 'filter', 'jump', 'command' ),
			'abilities'             => array( 'wp-mem/search-workspace', 'wp-mem/jump-to-page', 'wp-mem/list-databases', 'wp-mem/query-view' ),
			'operationalEquivalent' => 'Call search-workspace for filtered search or jump-to-page for title lookup. For records, choose a database from list-databases and call query-view with databaseId and search.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'jump-to-page',
			'label'                 => 'Jump to a page by title',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => $mod . 'K',
			'alternateKeys'         => array( 'Ctrl+K', '⌘K' ),
			'description'           => 'Resolve matching readable workspace pages by title and open the selected page.',
			'keywords'              => array( 'jump', 'goto', 'open', 'title', 'navigate', 'page' ),
			'abilities'             => array( 'wp-mem/jump-to-page', 'wp-mem/get-document', 'wp-mem/record-page-visit' ),
			'operationalEquivalent' => 'Call jump-to-page to find matches, then open the chosen pageId and optionally call record-page-visit.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'toggle-sidebar',
			'label'                 => 'Browse or toggle sidebar page tree',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => $mod . '\\',
			'alternateKeys'         => array( 'Ctrl+\\', '⌘\\' ),
			'description'           => 'Toggle the workspace sidebar from either the workspace shell or the embedded editor canvas, and browse personal/shared pages, favorites, and recents.',
			'keywords'              => array( 'sidebar', 'tree', 'branch', 'expand', 'collapse', 'favorites', 'recents', 'embedded', 'editor' ),
			'abilities'             => array( 'wp-mem/get-tree', 'wp-mem/set-tree-branch', 'wp-mem/pin-page' ),
			'operationalEquivalent' => 'Call get-tree to inspect sidebar sections and state, set-tree-branch to expand/collapse, and pin-page for favorites.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'find-in-page',
			'label'                 => 'Find text in the current document',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => $mod . 'F',
			'alternateKeys'         => array( 'Ctrl+F', '⌘F' ),
			'description'           => 'Search for occurrences within a single readable document without modifying it.',
			'keywords'              => array( 'find', 'in-page', 'search', 'highlight', 'match' ),
			'abilities'             => array( 'wp-mem/find-in-document' ),
			'operationalEquivalent' => 'Call the in-document search ability on the target pageId.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'navigate-results',
			'label'                 => 'Move through search results',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => '↑ / ↓',
			'alternateKeys'         => array( 'ArrowUp', 'ArrowDown' ),
			'description'           => 'Step through ordered search or title-jump matches.',
			'keywords'              => array( 'arrow', 'up', 'down', 'results', 'select', 'list' ),
			'abilities'             => array( 'wp-mem/search-workspace', 'wp-mem/jump-to-page' ),
			'operationalEquivalent' => 'Inspect the ordered results/matches array returned by search-workspace or jump-to-page.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'open-selected',
			'label'                 => 'Open selected page or result',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => 'Enter',
			'alternateKeys'         => array( 'Enter', 'Return' ),
			'description'           => 'Open the chosen readable page and optionally record the visit in Recent.',
			'keywords'              => array( 'open', 'enter', 'read', 'document', 'visit' ),
			'abilities'             => array( 'wp-mem/get-document', 'wp-mem/record-page-visit' ),
			'operationalEquivalent' => 'Call get-document with the chosen pageId, and record-page-visit to update Recent.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'inbox',
			'label'                 => 'Open workspace Inbox',
			'category'              => 'workspace',
			'scope'                 => 'workspace',
			'keys'                  => $shift . 'U',
			'alternateKeys'         => array( 'Ctrl+Shift+U', '⌘⇧U' ),
			'description'           => 'Review permitted mention and discussion notifications and mark items read.',
			'keywords'              => array( 'inbox', 'notifications', 'unread', 'mentions', 'updates' ),
			'abilities'             => array( 'wp-mem/get-inbox', 'wp-mem/mark-inbox-read' ),
			'operationalEquivalent' => 'Call the inbox read and mark-read abilities for the authenticated user.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'help',
			'label'                 => 'Open Workspace help',
			'category'              => 'workspace',
			'scope'                 => 'workspace',
			'keys'                  => '?',
			'alternateKeys'         => array( '?' ),
			'description'           => 'Browse role-aware workspace documentation topics and keyboard shortcuts.',
			'keywords'              => array( 'help', 'docs', 'documentation', 'guide', 'shortcuts' ),
			'abilities'             => array( 'wp-mem/get-workspace-help', 'wp-mem/get-command-guide' ),
			'operationalEquivalent' => 'Call get-workspace-help for structured topics or get-command-guide for shortcut mappings.',
			'allowed'               => true,
		),
		array(
			'id'                    => 'dismiss-overlay',
			'label'                 => 'Close open dialog and restore focus',
			'category'              => 'navigation',
			'scope'                 => 'workspace',
			'keys'                  => 'Esc',
			'alternateKeys'         => array( 'Escape', 'Esc' ),
			'description'           => 'Dismiss an open modal, command palette, or inserter without saving pending changes.',
			'keywords'              => array( 'escape', 'esc', 'close', 'cancel', 'dismiss', 'dialog' ),
			'abilities'             => array(),
			'operationalEquivalent' => 'Omit further changes to cancel without saving.',
			'allowed'               => true,
		),

		// Creation shortcuts (require page/post creation capabilities).
		array(
			'id'                    => 'quick-capture',
			'label'                 => 'Open Quick capture (note or task)',
			'category'              => 'insertion',
			'scope'                 => 'workspace',
			'keys'                  => $shift . 'K',
			'alternateKeys'         => array( 'Ctrl+Shift+K', '⌘⇧K' ),
			'description'           => 'Capture a personal draft note or a task inside a permitted database without leaving the current page, review matching existing notes, or set up a task destination.',
			'keywords'              => array( 'capture', 'note', 'task', 'todo', 'quick', 'create', 'update', 'duplicate' ),
			'abilities'             => array( 'wp-mem/list-capture-destinations', 'wp-mem/find-capture-matches', 'wp-mem/quick-capture', 'wp-mem/request-capture-access', 'wp-mem/save-capture-draft', 'wp-mem/discard-capture-draft' ),
			'operationalEquivalent' => 'Call list-capture-destinations to inspect destinations and any private pending task draft, find-capture-matches to check for existing accessible notes, save-capture-draft or discard-capture-draft to manage a private pending task draft, create-database or request-capture-access if a task database is missing, then quick-capture to create or intentionally append.',
			'allowed'               => $perms['canCreate'],
		),
		array(
			'id'                    => 'new-page',
			'label'                 => 'Create a new page',
			'category'              => 'insertion',
			'scope'                 => 'workspace',
			'keys'                  => 'Palette: New page',
			'alternateKeys'         => array( 'Ctrl+K → New page', '⌘K → New page' ),
			'description'           => 'Create a new private draft page in the workspace.',
			'keywords'              => array( 'new', 'create', 'page', 'draft' ),
			'abilities'             => array( 'wp-mem/create-document' ),
			'operationalEquivalent' => 'Call the document creation ability with a title and optional parentId.',
			'allowed'               => $perms['canCreate'],
		),
		array(
			'id'                    => 'new-post',
			'label'                 => 'Create a new post',
			'category'              => 'insertion',
			'scope'                 => 'workspace',
			'keys'                  => 'Palette: New post',
			'alternateKeys'         => array( 'Ctrl+K → New post', '⌘K → New post' ),
			'description'           => 'Create a new private draft post in the workspace.',
			'keywords'              => array( 'new', 'create', 'post', 'draft' ),
			'abilities'             => array( 'wp-mem/create-document' ),
			'operationalEquivalent' => 'Call the document creation ability with postType set to post.',
			'allowed'               => $perms['canCreatePost'],
		),

		// Editor commands (require edit permission on pages or the specified pageId).
		array(
			'id'                    => 'navigate-regions',
			'label'                 => 'Navigate between editor regions',
			'category'              => 'navigation',
			'scope'                 => 'editor',
			'keys'                  => 'Ctrl+`',
			'alternateKeys'         => array( 'Ctrl+`', 'Control+Backquote' ),
			'description'           => 'Move keyboard focus across Gutenberg editor regions (toolbar, canvas, settings).',
			'keywords'              => array( 'region', 'focus', 'editor', 'gutenberg', 'navigate', 'backquote' ),
			'abilities'             => array( 'wp-mem/get-document', 'wp-mem/get-document-blocks' ),
			'operationalEquivalent' => 'Call get-document for page metadata and get-document-blocks for editable blocks.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'table-cell-navigation',
			'label'                 => 'Move across Table block cells and exit cleanly',
			'category'              => 'navigation',
			'scope'                 => 'editor',
			'keys'                  => 'Tab / Shift+Tab',
			'alternateKeys'         => array( 'Tab', 'Shift+Tab', 'Escape' ),
			'description'           => 'Move forward or backward across header, body, and footer cells in a Table block. Tab past the last cell, Shift+Tab before the first cell, or press Escape to leave the table.',
			'keywords'              => array( 'table', 'cell', 'grid', 'tab', 'exit', 'navigate' ),
			'abilities'             => array( 'wp-mem/edit-table-block', 'wp-mem/get-document-blocks' ),
			'operationalEquivalent' => 'Call get-document-blocks to inspect table sections and edit-table-block to update cells, rows, or columns.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'insert-block',
			'label'                 => 'Insert a new block',
			'category'              => 'insertion',
			'scope'                 => 'editor',
			'keys'                  => 'Enter',
			'alternateKeys'         => array( 'Enter', 'Return' ),
			'description'           => 'Insert a paragraph or structured workspace block at a document position.',
			'keywords'              => array( 'insert', 'block', 'paragraph', 'heading', 'list', 'checklist', 'callout' ),
			'abilities'             => array( 'wp-mem/insert-block' ),
			'operationalEquivalent' => 'Call the block insertion ability on the editable document with block type and position.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'slash-insert',
			'label'                 => 'Insert a block via slash command',
			'category'              => 'insertion',
			'scope'                 => 'editor',
			'keys'                  => '/',
			'alternateKeys'         => array( '/' ),
			'description'           => 'Look up a supported block by slash command name or alias and insert it.',
			'keywords'              => array( 'slash', 'inserter', 'command', 'block', 'insert' ),
			'abilities'             => array( 'wp-mem/insert-block' ),
			'operationalEquivalent' => 'Pass a command such as /quote to insert-block with a pageId and optional position.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'format-bold',
			'label'                 => 'Toggle bold formatting',
			'category'              => 'formatting',
			'scope'                 => 'editor',
			'keys'                  => $mod . 'B',
			'alternateKeys'         => array( 'Ctrl+B', '⌘B' ),
			'description'           => 'Apply or remove bold inline formatting on a selected text range.',
			'keywords'              => array( 'bold', 'strong', 'format', 'inline', 'style' ),
			'abilities'             => array( 'wp-mem/format-inline-text' ),
			'operationalEquivalent' => 'Call the inline formatting ability with bold styling on the target block and range.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'format-italic',
			'label'                 => 'Toggle italic formatting',
			'category'              => 'formatting',
			'scope'                 => 'editor',
			'keys'                  => $mod . 'I',
			'alternateKeys'         => array( 'Ctrl+I', '⌘I' ),
			'description'           => 'Apply or remove italic inline formatting on a selected text range.',
			'keywords'              => array( 'italic', 'emphasis', 'format', 'inline', 'style' ),
			'abilities'             => array( 'wp-mem/format-inline-text' ),
			'operationalEquivalent' => 'Call the inline formatting ability with italic styling on the target block and range.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'format-link',
			'label'                 => 'Add or edit an inline link',
			'category'              => 'formatting',
			'scope'                 => 'editor',
			'keys'                  => $mod . 'K (in editor)',
			'alternateKeys'         => array( 'Ctrl+K', '⌘K' ),
			'description'           => 'Attach, retarget, or remove a safe link on a text range in the block editor.',
			'keywords'              => array( 'link', 'url', 'href', 'format', 'inline' ),
			'abilities'             => array( 'wp-mem/format-inline-text' ),
			'operationalEquivalent' => 'Call the inline formatting or page-link ability with the target range and validated destination.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'save-page',
			'label'                 => 'Save document changes',
			'category'              => 'saving',
			'scope'                 => 'editor',
			'keys'                  => $mod . 'S',
			'alternateKeys'         => array( 'Ctrl+S', '⌘S' ),
			'description'           => 'Persist title, content, or status edits to the authorized workspace document.',
			'keywords'              => array( 'save', 'update', 'persist', 'commit', 'document' ),
			'abilities'             => array( 'wp-mem/update-document' ),
			'operationalEquivalent' => 'Call the document update ability with the pageId and updated title or content.',
			'allowed'               => $perms['canEditTarget'],
		),
		array(
			'id'                    => 'undo',
			'label'                 => 'Undo recent document change',
			'category'              => 'undo',
			'scope'                 => 'editor',
			'keys'                  => $mod . 'Z',
			'alternateKeys'         => array( 'Ctrl+Z', '⌘Z' ),
			'description'           => 'Revert a saved edit by restoring a previous revision of the document.',
			'keywords'              => array( 'undo', 'revert', 'restore', 'revision', 'history', 'rollback' ),
			'abilities'             => array( 'wp-mem/list-revisions', 'wp-mem/restore-revision' ),
			'operationalEquivalent' => 'Inspect saved revisions and call the revision restore ability to undo a previous save.',
			'allowed'               => $page_id ? wp_mem_mcp_transfer_can_edit_revisions( $input ) : $perms['canEditPages'],
		),
	);

	$commands = array();
	foreach ( $definitions as $def ) {
		if ( empty( $def['allowed'] ) ) {
			continue;
		}
		if ( 'all' !== $category && $def['category'] !== $category ) {
			continue;
		}

		if ( '' !== $query ) {
			$haystack = implode(
				' ',
				array(
					$def['id'],
					$def['label'],
					$def['category'],
					$def['scope'],
					$def['keys'],
					implode( ' ', $def['alternateKeys'] ),
					$def['description'],
					implode( ' ', $def['keywords'] ),
				)
			);
			if ( false === wp_mem_commands_stripos( $haystack, $query ) ) {
				continue;
			}
		}

		$abilities = $def['abilities'];
		$commands[] = array(
			'id'                    => $def['id'],
			'label'                 => $def['label'],
			'category'              => $def['category'],
			'scope'                 => $def['scope'],
			'keys'                  => $def['keys'],
			'alternateKeys'         => $def['alternateKeys'],
			'description'           => $def['description'],
			'keywords'              => $def['keywords'],
			'abilities'             => $abilities,
			'registeredAbilities'   => array_values( array_filter( $abilities, 'wp_has_ability' ) ),
			'operationalEquivalent' => $def['operationalEquivalent'],
		);
	}

	return array(
		'query'       => $query,
		'category'    => $category,
		'platform'    => $platform,
		'pageId'      => $page_id,
		'permissions' => $perms,
		'total'       => count( $commands ),
		'commands'    => $commands,
	);
}

/**
 * Check whether the current user can read a workspace help target (page, post, record, or database).
 *
 * @param int $object_id Candidate workspace object ID.
 */
function wp_mem_mcp_navigation_can_read_help_target( int $object_id ): bool {
	if ( $object_id <= 0 ) {
		return false;
	}

	$post = get_post( $object_id );
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}

	if ( 'wp_mem_db' === $post->post_type ) {
		return function_exists( 'wp_mem_databases_can_read' ) && wp_mem_databases_can_read( $post );
	}

	return wp_mem_mcp_navigation_favorite_visible( $object_id );
}

/**
 * Permission callback for get-workspace-help (checks optional pageId readability across pages, posts, records, and databases).
 *
 * @param array<string, mixed> $input Validated input.
 */
function wp_mem_mcp_navigation_can_get_workspace_help( array $input ): bool|WP_Error {
	if ( isset( $input['pageId'] ) ) {
		if ( ! wp_mem_mcp_navigation_can_read_help_target( (int) $input['pageId'] ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You do not have access to this workspace item.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Build searchable, role-aware help topics from includes/workspace-manifest.json (#39, #416, #471).
 *
 * Shares topic definitions with buildHelpTopics() in src/admin/commands.mjs and attaches
 * permitted MCP ability recommendations per topic.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>
 */
function wp_mem_mcp_navigation_get_workspace_help( array $input ): array {
	$query    = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
	$topic_id = isset( $input['topic'] ) ? (string) $input['topic'] : 'all';
	$platform = isset( $input['platform'] ) ? (string) $input['platform'] : 'standard';
	$page_id  = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;

	$perms         = wp_mem_mcp_navigation_user_permissions( $page_id );
	$user_id       = (int) get_current_user_id();
	$modules       = function_exists( 'wp_mem_entry_module_order' ) ? wp_mem_entry_module_order() : array();
	$has_databases = empty( $modules ) || in_array( 'databases', $modules, true );

	$target_post               = $page_id > 0 ? get_post( $page_id ) : null;
	$has_page_context          = $target_post instanceof WP_Post;
	$is_database               = $has_page_context && 'wp_mem_db' === $target_post->post_type;
	$is_record                 = $has_page_context && ! $is_database && (
		'wp_mem_record' === $target_post->post_type
		|| ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $target_post ) > 0 )
	);
	$object_type               = ! $has_page_context
		? 'none'
		: ( $is_database
			? 'database'
			: ( $is_record
				? 'record'
				: ( 'post' === $target_post->post_type ? 'post' : 'page' ) ) );
	$can_edit_current          = $perms['canEditPages'];
	$can_create_record_current = false;
	$can_discuss_current       = $perms['canEditPages'];
	$can_share_current         = $perms['canEditPages'];
	$can_restore_current       = $perms['canEditPages'];

	if ( $has_page_context ) {
		if ( function_exists( 'wp_mem_sharing_access_matrix' ) ) {
			$matrix              = wp_mem_sharing_access_matrix( $page_id, $user_id );
			$can_edit_current    = (bool) $matrix['controls']['edit'] && $perms['canEditTarget'];
			$can_discuss_current = ! $is_database && (bool) $matrix['controls']['discuss'];
			$can_share_current   = (bool) $matrix['controls']['share'];
		} else {
			$can_edit_current    = $perms['canEditTarget'];
			$can_discuss_current = ! $is_database && (
				function_exists( 'wp_mem_sharing_can' )
					? (bool) ( wp_mem_sharing_can( $page_id, 'comment', $user_id ) || $can_edit_current )
					: $can_edit_current
			);
			$can_share_current   = function_exists( 'wp_mem_sharing_can' )
				? (bool) wp_mem_sharing_can( $page_id, 'share', $user_id )
				: $can_edit_current;
		}
		if ( $is_database ) {
			$can_create_record_current = function_exists( 'wp_mem_databases_can_create_record' )
				? wp_mem_databases_can_create_record( $target_post ) && $can_edit_current
				: $can_edit_current;
			$can_restore_current       = false;
		} else {
			$can_restore_current = $can_edit_current && current_user_can( 'edit_post', $page_id );
		}
	}

	$can_set_appearance  = function_exists( 'wp_mem_account_check_current_user' ) && true === wp_mem_account_check_current_user();
	$wiki_homes          = function_exists( 'wp_mem_tree_resolve_wiki_homes' )
		? wp_mem_tree_resolve_wiki_homes( $user_id )
		: array();
	$has_accessible_wiki = ! empty( $wiki_homes );

	$page_context = $has_page_context
		? array(
			'objectType'      => $object_type,
			'isDatabase'      => $is_database,
			'isRecord'        => $is_record,
			'mode'            => $is_database ? 'view' : 'read',
			'canEdit'         => $can_edit_current,
			'canCreateRecord' => $can_create_record_current,
			'canDiscuss'      => $can_discuss_current,
			'canShare'        => $can_share_current,
		)
		: null;

	$shared_topics = wp_mem_shared_build_help_topics(
		array(
			'canCreate'         => $perms['canCreate'],
			'canCreatePost'     => $perms['canCreatePost'],
			'canEditPages'      => $perms['canEditPages'],
			'canSetAppearance'  => $can_set_appearance,
			'hasAccessibleWiki' => $has_accessible_wiki,
			'modules'           => $modules,
			'platform'          => $platform,
			'pageContext'       => $page_context,
		)
	);

	if ( $is_database ) {
		$editing_abilities = array(
			'wp-mem/get-database',
			'wp-mem/query-view',
			'wp-mem/get-record',
			'wp-mem/get-tree',
			'wp-mem/search-workspace',
			'wp-mem/jump-to-page',
		);
		if ( $perms['canCreate'] || $perms['canCreatePost'] ) {
			$editing_abilities[] = 'wp-mem/create-document';
		}
		if ( $can_edit_current ) {
			$editing_abilities = array_merge(
				$editing_abilities,
				array( 'wp-mem/create-record', 'wp-mem/update-record', 'wp-mem/update-database' )
			);
		}
	} elseif ( $is_record ) {
		$editing_abilities = array(
			'wp-mem/get-record',
			'wp-mem/get-record-context',
			'wp-mem/get-document',
			'wp-mem/get-tree',
			'wp-mem/search-workspace',
			'wp-mem/jump-to-page',
		);
		if ( $perms['canCreate'] || $perms['canCreatePost'] ) {
			$editing_abilities[] = 'wp-mem/create-document';
		}
		if ( $can_edit_current ) {
			$editing_abilities = array_merge(
				$editing_abilities,
				array(
					'wp-mem/update-record',
					'wp-mem/update-document',
					'wp-mem/list-block-types',
					'wp-mem/insert-block',
					'wp-mem/format-inline-text',
				)
			);
		}
		if ( $can_restore_current ) {
			$editing_abilities[] = 'wp-mem/restore-revision';
		}
	} else {
		$editing_abilities = array( 'wp-mem/get-tree', 'wp-mem/get-document', 'wp-mem/search-workspace', 'wp-mem/jump-to-page' );
		if ( $perms['canCreate'] || $perms['canCreatePost'] ) {
			$editing_abilities[] = 'wp-mem/create-document';
		}
		$allow_document_edits = $has_page_context ? $can_edit_current : $perms['canEditPages'];
		if ( $allow_document_edits ) {
			$editing_abilities = array_merge(
				$editing_abilities,
				array( 'wp-mem/update-document', 'wp-mem/list-block-types', 'wp-mem/insert-block', 'wp-mem/format-inline-text' )
			);
		}
		if ( $can_restore_current ) {
			$editing_abilities[] = 'wp-mem/restore-revision';
		}
	}

	if ( $can_set_appearance ) {
		$editing_abilities[] = 'wp-mem/get-account';
		$editing_abilities[] = 'wp-mem/update-account';
	}

	$capture_abilities = array();
	if ( $perms['canCreate'] ) {
		$capture_abilities = array( 'wp-mem/list-capture-destinations', 'wp-mem/find-capture-matches', 'wp-mem/quick-capture' );
		if ( $has_databases ) {
			$capture_abilities[] = 'wp-mem/create-database';
			$capture_abilities[] = 'wp-mem/request-capture-access';
			$capture_abilities[] = 'wp-mem/save-capture-draft';
			$capture_abilities[] = 'wp-mem/discard-capture-draft';
		}
	}
	$capture_abilities[] = 'wp-mem/get-inbox';
	$capture_abilities[] = 'wp-mem/mark-inbox-read';

	$sharing_abilities = array( 'wp-mem/get-tree', 'wp-mem/list-databases' );
	if ( $can_share_current ) {
		$sharing_abilities[] = 'wp-mem/get-page-sharing';
	}
	if ( $can_discuss_current || ! $has_page_context ) {
		$sharing_abilities[] = 'wp-mem/get-discussions';
	}
	$sharing_abilities[] = 'wp-mem/get-inbox';

	$wiki_abilities = array( 'wp-mem/list-wiki-homes', 'wp-mem/get-wiki-index' );
	if ( $has_accessible_wiki ) {
		$wiki_abilities[] = 'wp-mem/get-tree';
		$wiki_abilities[] = 'wp-mem/pin-page';
	}
	if ( $perms['canEditPages'] ) {
		$wiki_abilities[] = 'wp-mem/set-wiki-home';
		$wiki_abilities[] = 'wp-mem/set-wiki-root';
		$wiki_abilities[] = 'wp-mem/review-wiki-page';
		$wiki_abilities[] = 'wp-mem/set-wiki-page-section';
		$wiki_abilities[] = 'wp-mem/manage-wiki-sections';
	}

	$search_abilities = array( 'wp-mem/search-workspace', 'wp-mem/jump-to-page', 'wp-mem/find-in-document', 'wp-mem/list-databases', 'wp-mem/query-view' );
	if ( $has_accessible_wiki ) {
		$search_abilities[] = 'wp-mem/get-wiki-index';
	}

	$abilities_by_topic = array(
		'editing'   => $editing_abilities,
		'search'    => $search_abilities,
		'capture'   => $capture_abilities,
		'sharing'   => $sharing_abilities,
		'wiki'      => $wiki_abilities,
		'imports'   => $perms['canCreate']
			? array( 'wp-mem/preview-import', 'wp-mem/import-content', 'wp-mem/export-page', 'wp-mem/export-database', 'wp-mem/list-trash', 'wp-mem/restore-trashed-page' )
			: array( 'wp-mem/export-page', 'wp-mem/export-database', 'wp-mem/list-trash' ),
		'shortcuts' => array( 'wp-mem/get-command-guide', 'wp-mem/search-workspace', 'wp-mem/jump-to-page' ),
	);

	$topics = array();
	foreach ( $shared_topics as $topic ) {
		$id       = (string) ( $topic['id'] ?? '' );
		$topics[] = array(
			'id'        => $id,
			'title'     => (string) ( $topic['title'] ?? '' ),
			'summary'   => (string) ( $topic['summary'] ?? '' ),
			'keywords'  => is_array( $topic['keywords'] ?? null ) ? $topic['keywords'] : array(),
			'steps'     => is_array( $topic['steps'] ?? null ) ? $topic['steps'] : array(),
			'shortcuts' => is_array( $topic['shortcuts'] ?? null ) ? $topic['shortcuts'] : array(),
			'abilities' => $abilities_by_topic[ $id ] ?? array(),
		);
	}

	$filtered = array();
	foreach ( $topics as $topic ) {
		if ( 'all' !== $topic_id && $topic['id'] !== $topic_id ) {
			continue;
		}

		if ( '' !== $query ) {
			$matched = false !== wp_mem_commands_stripos( $topic['title'], $query )
				|| false !== wp_mem_commands_stripos( $topic['summary'], $query );
			if ( ! $matched ) {
				foreach ( $topic['keywords'] as $kw ) {
					if ( false !== wp_mem_commands_stripos( $kw, $query ) ) {
						$matched = true;
						break;
					}
				}
			}
			if ( ! $matched ) {
				foreach ( $topic['steps'] as $step ) {
					if ( false !== wp_mem_commands_stripos( $step, $query ) ) {
						$matched = true;
						break;
					}
				}
			}
			if ( ! $matched ) {
				foreach ( $topic['shortcuts'] as $item ) {
					if (
						false !== wp_mem_commands_stripos( $item['keys'], $query )
						|| false !== wp_mem_commands_stripos( $item['label'], $query )
					) {
						$matched = true;
						break;
					}
				}
			}
			if ( ! $matched ) {
				continue;
			}
		}

		$abilities  = $topic['abilities'];
		$filtered[] = array(
			'id'                  => $topic['id'],
			'title'               => $topic['title'],
			'summary'             => $topic['summary'],
			'keywords'            => $topic['keywords'],
			'steps'               => $topic['steps'],
			'shortcuts'           => $topic['shortcuts'],
			'abilities'           => $abilities,
			'registeredAbilities' => array_values( array_filter( $abilities, 'wp_has_ability' ) ),
		);
	}

	return array(
		'pluginVersion' => wp_mem_version(),
		'query'         => $query,
		'topic'         => $topic_id,
		'platform'      => $platform,
		'pageId'        => $page_id,
		'objectType'    => $object_type,
		'permissions'   => array(
			'canCreate'         => $perms['canCreate'],
			'canCreatePost'     => $perms['canCreatePost'],
			'canEditPages'      => $perms['canEditPages'],
			'canEditCurrent'    => $can_edit_current,
			'canDiscussCurrent' => $can_discuss_current,
			'canShareCurrent'   => $can_share_current,
			'hasAccessibleWiki' => $has_accessible_wiki,
		),
		'wikiHomes'     => array_values( $wiki_homes ),
		'total'         => count( $filtered ),
		'topics'        => $filtered,
	);
}

wp_mem_mcp_register(
	'get-tree',
	array( 29, 30, 31, 32 ),
	'Get workspace navigation tree',
	'Read the current user’s accessible workspace page hierarchy split into personal and shared sections, along with persisted expanded branch IDs, pinned favorites, recent visits, lastPageId, and readable wikiHomes destinations (supporting both explicit handbook homes and the legacy Team Wiki root). Includes isEmptyDraft on pages, posts, and recent visits so agents can distinguish empty drafts from populated or media-only work before opening them. Reconciles and omits inaccessible or trashed pages.',
	'read',
	array(
		'section' => wp_mem_mcp_string( 'Optional sidebar section filter: all, personal, or shared.', array( 'all', 'personal', 'shared' ) ),
	),
	array(),
	'wp_mem_mcp_navigation_get_tree',
	static fn() => wp_mem_tree_rest_permission(),
	array(
		'section'      => wp_mem_mcp_string( 'Applied section filter.', array( 'all', 'personal', 'shared' ) ),
		'pages'        => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'tree_page' ) ),
		'sections'     => wp_mem_mcp_object(
			array(
				'personal' => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'tree_page' ) ),
				'shared'   => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'tree_page' ) ),
			),
			array( 'personal', 'shared' )
		),
		'sectionNotes' => wp_mem_mcp_object(
			array(
				'personal' => wp_mem_mcp_string( 'Explanation of WordPress role-based access for items listed under Personal.' ),
			),
			array( 'personal' )
		),
		'expanded'     => wp_mem_mcp_list( wp_mem_mcp_id( 'Expanded branch page ID.' ) ),
		'pins'         => wp_mem_mcp_list( wp_mem_mcp_id( 'Pinned page ID in favorite order.' ) ),
		'pinItems'     => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'pin_item' ) ),
		'recents'      => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'recent_item' ) ),
		'lastPageId'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Most recently visited readable page ID, or 0.' ),
		'wikiHomes'    => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_home' ) ),
	)
);

wp_mem_mcp_register(
	'set-tree-branch',
	array( 29 ),
	'Expand or collapse sidebar tree branches',
	'Update this user’s persisted sidebar expansion state for a single readable page (pageId + expanded) or replace the full expanded branch list (expandedIds). Returns the reconciled expanded IDs.',
	'set',
	array(
		'pageId'      => wp_mem_mcp_id( 'Readable page ID to expand or collapse (must be paired with expanded).' ),
		'expanded'    => array( 'type' => 'boolean', 'description' => 'True to expand pageId, false to collapse it.' ),
		'expandedIds' => wp_mem_mcp_list( wp_mem_mcp_id( 'Readable page ID to keep expanded.' ) ) + array(
			'description' => 'Full list of expanded branch page IDs to persist (mutually exclusive with pageId).',
		),
	),
	array(),
	'wp_mem_mcp_navigation_set_tree_branch',
	'wp_mem_mcp_navigation_can_set_tree_branch',
	array(
		'expanded' => wp_mem_mcp_list( wp_mem_mcp_id( 'Persisted expanded branch page ID.' ) ),
	)
);

wp_mem_mcp_register(
	'pin-page',
	array( 31 ),
	'Pin or unpin a page',
	'Change a readable page’s favorite state for the current user and site. Preserves pin order and returns pins and hydrated pinItems.',
	'set',
	array(
		'pageId' => wp_mem_mcp_id( 'Readable page, post, or record ID to pin or unpin.' ),
		'pinned' => array( 'type' => 'boolean', 'description' => 'True to pin the page in Favorites, false to unpin it.' ),
	),
	array( 'pageId', 'pinned' ),
	static fn( array $input ) => wp_mem_mcp_request(
		'POST',
		'/tree/pin',
		array(
			'pageId' => (int) $input['pageId'],
			'pinned' => (bool) $input['pinned'],
		)
	),
	static fn( array $input ) => wp_mem_mcp_navigation_favorite_visible( (int) $input['pageId'] ),
	array(
		'pins'     => wp_mem_mcp_list( wp_mem_mcp_id( 'Pinned page ID in favorite order.' ) ),
		'pinItems' => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'pin_item' ) ),
	)
);

wp_mem_mcp_register(
	'record-page-visit',
	array( 32 ),
	'Record a page visit',
	'Record that the current user visited a readable page, updating their per-user, site-scoped Recent list (deduplicated, newest-first, up to 15 items, including hasShares and isEmptyDraft) and lastPageId.',
	'set',
	array(
		'pageId' => wp_mem_mcp_id( 'Readable page, post, or record ID that was visited.' ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_navigation_record_visit',
	static fn( array $input ) => wp_mem_mcp_navigation_favorite_visible( (int) $input['pageId'] ),
	array(
		'recents'    => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'recent_item' ) ),
		'lastPageId' => wp_mem_mcp_id( 'Most recently visited page ID.' ),
	)
);

wp_mem_mcp_register(
	'list-capture-destinations',
	array( 33 ),
	'List quick capture destinations',
	'Return whether the current user can create notes, tasks, or task databases via Quick Capture, along with editable task databases, readable read-only databases eligible for edit-access requests, workspace people for task ownership, the user’s live pending access requests, and their private per-site pending task draft if any.',
	'read',
	array(),
	array(),
	static fn() => wp_mem_mcp_request( 'GET', '/capture/destinations' ),
	static fn() => wp_mem_commands_rest_can_read(),
	array(
		'canCreate'         => array( 'type' => 'boolean', 'description' => 'Whether the current user can quick-capture notes or tasks.' ),
		'canCreateDatabase' => array( 'type' => 'boolean', 'description' => 'Whether the current user can create a new task database.' ),
		'canPublishPages'   => array( 'type' => 'boolean', 'description' => 'Whether new databases can be shared with the workspace rather than saved as drafts.' ),
		'canRequestAccess'  => array( 'type' => 'boolean', 'description' => 'Whether the current user can request task database access from a manager or administrator.' ),
		'databases'         => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Database post ID.' ),
					'title' => wp_mem_mcp_string( 'Database title.' ),
				),
				array( 'id', 'title' )
			)
		),
		'readableDatabases' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Readable read-only database post ID.' ),
					'title' => wp_mem_mcp_string( 'Database title.' ),
				),
				array( 'id', 'title' )
			)
		),
		'people'            => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'   => wp_mem_mcp_id( 'Workspace member WordPress user ID.' ),
					'name' => wp_mem_mcp_string( 'Display name.' ),
				),
				array( 'id', 'name' )
			)
		),
		'pendingRequests'   => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'            => wp_mem_mcp_string( 'Access request identifier.' ),
					'databaseId'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Target database ID, or 0 for a general task database request.' ),
					'databaseTitle' => wp_mem_mcp_string( 'Readable target database title, or empty string.' ),
					'note'          => wp_mem_mcp_string( 'Optional request note.' ),
					'status'        => wp_mem_mcp_string( 'Request status.', array( 'pending' ) ),
					'createdAt'     => wp_mem_mcp_string( 'ISO 8601 request timestamp.' ),
				),
				array( 'id', 'databaseId', 'databaseTitle', 'note', 'status', 'createdAt' )
			)
		),
		'pendingDraft'      => array(
			'type'                 => array( 'object', 'null' ),
			'additionalProperties' => false,
			'description'          => 'Current user’s private per-site pending task draft, or null when none is saved.',
			'properties'           => wp_mem_mcp_navigation_schema( 'capture_draft' )['properties'],
		),
	)
);

wp_mem_mcp_register(
	'save-capture-draft',
	array( 33 ),
	'Save private quick capture task draft',
	'Save or update the current user’s private per-site pending Quick Capture task draft (title, details, ownerId, dueDate, and optional readable databaseId) so it can be resumed across reloads or while awaiting access. Stored strictly per site and account and never shared with other users or access-request recipients.',
	'set',
	array(
		'title'      => array(
			'type'        => 'string',
			'maxLength'   => 250,
			'description' => 'Pending task title.',
		),
		'text'       => array(
			'type'        => 'string',
			'maxLength'   => 10000,
			'description' => 'Pending task details.',
		),
		'ownerId'    => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Optional task owner WordPress user ID, or 0.',
		),
		'dueDate'    => wp_mem_mcp_string( 'Optional task due date in YYYY-MM-DD format, or empty string.' ),
		'databaseId' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Optional readable target database ID, or 0.',
		),
	),
	array(),
	'wp_mem_mcp_navigation_save_capture_draft',
	'wp_mem_mcp_navigation_can_save_capture_draft',
	array(
		'ok'    => array( 'type' => 'boolean' ),
		'draft' => wp_mem_mcp_navigation_schema( 'capture_draft' ),
	)
);

wp_mem_mcp_register(
	'discard-capture-draft',
	array( 33 ),
	'Discard private quick capture task draft',
	'Discard the current user’s private per-site pending Quick Capture task draft without creating a task.',
	'delete',
	array(),
	array(),
	static fn() => wp_mem_mcp_request( 'DELETE', '/capture/draft' ),
	'wp_mem_mcp_navigation_can_discard_capture_draft',
	array(
		'ok'        => array( 'type' => 'boolean' ),
		'discarded' => array( 'type' => 'boolean', 'description' => 'True when a saved pending task draft existed and was removed.' ),
	)
);

wp_mem_mcp_register(
	'find-capture-matches',
	array( 33 ),
	'Find matching existing notes before quick capture',
	'Surface relevant accessible existing pages, posts, and database records matching an in-progress Quick Capture title or details so callers can intentionally append to an existing follow-up instead of creating a duplicate. Enforces per-object read access and reports canEdit and baseVersion on each match.',
	// As with preview-import, request POST transport to keep private, potentially long text out of URLs.
	'set',
	array(
		'title'      => wp_mem_mcp_string( 'In-progress note or task title.' ),
		'text'       => wp_mem_mcp_string( 'In-progress details text.' ),
		'kind'       => wp_mem_mcp_string( 'Capture kind hint for ranking.', array( 'note', 'task', 'all' ) ),
		'databaseId' => wp_mem_mcp_id( 'Optional selected task database ID for ranking.' ),
		'limit'      => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 10,
			'description' => 'Maximum number of matching items to return (1-10, default 5).',
		),
	),
	array(),
	'wp_mem_mcp_navigation_find_capture_matches',
	static fn() => wp_mem_commands_rest_can_read(),
	array(
		'total'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total accessible matching items.' ),
		'matches' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'           => wp_mem_mcp_id( 'Accessible matching page, post, or record ID.' ),
					'type'         => wp_mem_mcp_string( 'Document kind.', array( 'page', 'post', 'record' ) ),
					'title'        => wp_mem_mcp_string( 'Existing plain-text title.' ),
					'snippet'      => wp_mem_mcp_string( 'Permission-filtered plain-text excerpt.' ),
					'status'       => wp_mem_mcp_string( 'WordPress post status.' ),
					'statusLabel'  => wp_mem_mcp_string( 'Reader publication label for a page or post. Internal publications display Published even though WordPress stores them as private.' ),
					'passwordProtected' => array( 'type' => 'boolean', 'description' => 'Whether the page or post is password protected.' ),
					'section'      => wp_mem_mcp_string( 'Sidebar grouping. Use hasShares to check explicit sharing.', array( 'personal', 'shared', 'database' ) ),
					'context'      => wp_mem_mcp_string( 'Readable parent page or database title, otherwise empty.' ),
					'isEmptyDraft' => array( 'type' => 'boolean', 'description' => 'For pages and posts, whether this is a draft with no visible body content.' ),
					'hasShares'    => array( 'type' => 'boolean', 'description' => 'For pages and posts, active sharing grants or links, independent of WordPress roles, publication and resharing policy.' ),
					'visibility'   => wp_mem_mcp_string( 'For pages and posts, selected audience at publication.', array( 'private', 'internal', 'public' ) ),
					'databaseId'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Owning database ID for records, or 0.' ),
					'databaseName' => wp_mem_mcp_string( 'Owning database title for records, or empty string.' ),
					'fields'       => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'string' ),
					),
					'authorId'     => array( 'type' => 'integer', 'minimum' => 0 ),
					'author'       => wp_mem_mcp_string( 'Author display name.' ),
					'updatedAt'    => wp_mem_mcp_string( 'ISO 8601 last-modified timestamp.' ),
					'canEdit'      => array( 'type' => 'boolean', 'description' => 'Whether the current user may update this item via quick-capture targetId.' ),
					'baseVersion'  => wp_mem_mcp_string( 'Optimistic concurrency token to pass back as baseVersion when updating.' ),
					'route'        => wp_mem_mcp_navigation_schema( 'route' ),
				),
				array( 'id', 'type', 'title', 'snippet', 'status', 'section', 'context', 'databaseId', 'databaseName', 'authorId', 'author', 'updatedAt', 'canEdit', 'baseVersion', 'route' )
			)
		),
	)
);

wp_mem_mcp_register(
	'request-capture-access',
	array( 33 ),
	'Request task database access from quick capture',
	'Request edit access to a readable workspace database (by passing databaseId from readableDatabases) or request a new task database from site administrators (by omitting databaseId). Persists the request separately from any private task draft, deduplicates only live pending requests (allowing a fresh request after grant and revocation), and notifies authorized database managers/administrators without disclosing restricted databases or draft contents.',
	'write',
	array(
		'databaseId' => wp_mem_mcp_id( 'Optional readable read-only database ID to request edit access to. Omit to request a new task database.' ),
		'note'       => array(
			'type'        => 'string',
			'maxLength'   => 500,
			'description' => 'Optional brief context explaining the requested task destination.',
		),
	),
	array(),
	'wp_mem_mcp_navigation_request_capture_access',
	'wp_mem_mcp_navigation_can_request_capture_access',
	array(
		'ok'            => array( 'type' => 'boolean' ),
		'duplicate'     => array( 'type' => 'boolean', 'description' => 'True when an identical pending request already existed.' ),
		'request'       => wp_mem_mcp_object(
			array(
				'id'            => wp_mem_mcp_string( 'Access request identifier.' ),
				'databaseId'    => array( 'type' => 'integer', 'minimum' => 0 ),
				'databaseTitle' => wp_mem_mcp_string( 'Target database title, or empty string.' ),
				'note'          => wp_mem_mcp_string( 'Request note.' ),
				'status'        => wp_mem_mcp_string( 'Request status.', array( 'pending' ) ),
				'createdAt'     => wp_mem_mcp_string( 'ISO 8601 timestamp.' ),
			),
			array( 'id', 'databaseId', 'databaseTitle', 'note', 'status', 'createdAt' )
		),
		'notifiedCount' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Number of managers or administrators notified.' ),
	)
);

wp_mem_mcp_register(
	'quick-capture',
	array( 33 ),
	'Quick capture a note or task',
	'Create a personal draft note page or a task (with initial status To do, optional ownerId, optional dueDate, and optional target databaseId or editable parentId), or intentionally update an editable existing note/record by passing targetId and baseVersion to append details without overwriting existing title or content. Supports clientRequestId for duplicate-safe retries.',
	'write',
	array(
		'kind'            => wp_mem_mcp_string( 'Capture type: note (personal draft page) or task (task page or database record).', array( 'note', 'task' ) ),
		'title'           => wp_mem_mcp_string( 'Title of the captured note or task; derived from the first line of text if omitted. Existing titles are preserved when updating targetId.' ),
		'text'            => wp_mem_mcp_string( 'Plain-text body converted into escaped paragraph blocks (appended when targetId is provided).' ),
		'databaseId'      => wp_mem_mcp_id( 'Permitted target database ID (only valid when kind is task and targetId is omitted).' ),
		'parentId'        => wp_mem_mcp_id( 'Permitted editable parent page ID when not targeting a database or existing item.' ),
		'targetId'        => wp_mem_mcp_id( 'Optional editable existing page, post, or record ID from find-capture-matches to intentionally append details without overwriting.' ),
		'baseVersion'     => wp_mem_mcp_string( 'Required with targetId. Use the token from find-capture-matches. A stale token returns HTTP 409.' ),
		'ownerId'         => wp_mem_mcp_id( 'Optional WordPress user ID for the task Owner field (only valid when kind is task or updating a database record).' ),
		'dueDate'         => wp_mem_mcp_string( 'Optional task due date in YYYY-MM-DD format (only valid when kind is task or updating a database record).' ),
		'clientRequestId' => wp_mem_mcp_string( 'Optional idempotency key (alphanumeric, dashes, underscores; max 64 chars) to prevent duplicate creation or double-append.' ),
	),
	array(),
	'wp_mem_mcp_navigation_quick_capture',
	'wp_mem_mcp_navigation_can_capture',
	array(
		'id'            => wp_mem_mcp_id( 'Created or updated page or record ID.' ),
		'kind'          => wp_mem_mcp_string( 'Captured item kind.', array( 'note', 'task' ) ),
		'title'         => wp_mem_mcp_string( 'Saved title.' ),
		'status'        => wp_mem_mcp_string( 'WordPress post status (draft, private, or existing status).' ),
		'databaseId'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Target database ID, or 0 for standalone pages.' ),
		'database'      => wp_mem_mcp_string( 'Target database title, or empty string.' ),
		'ownerId'       => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Assigned task owner WordPress user ID, or 0.' ),
		'fields'        => array(
			'type'                 => 'object',
			'description'          => 'Structured task fields (e.g. status, due_date, owner).',
			'additionalProperties' => array( 'type' => array( 'string', 'integer' ) ),
		),
		'duplicate'     => array( 'type' => 'boolean', 'description' => 'True when an existing result was returned via clientRequestId.' ),
		'updated'       => array( 'type' => 'boolean', 'description' => 'True when an existing item was updated via targetId.' ),
		'appended'      => array( 'type' => 'boolean', 'description' => 'True when new blocks were appended to an existing item.' ),
		'baseVersion'   => wp_mem_mcp_string( 'Current concurrency version token after save or update.' ),
		'route'         => wp_mem_mcp_navigation_schema( 'route' ),
		'databaseRoute' => wp_mem_mcp_navigation_schema( 'route' ),
	)
);

wp_mem_mcp_register(
	'search-workspace',
	array( 35, 36 ),
	'Search across the workspace',
	'Search permitted pages, posts and comments. To find records, choose a database with wp-mem/list-databases and call wp-mem/query-view with databaseId and search. Combine workspace filters for type, author ID and date (from/to YYYY-MM-DD) with limit (1-50) and offset. Page and post results include isEmptyDraft, hasShares and visibility without collaborator identities. Private editorial notes are excluded for non-editors. Empty searches suggest readable wiki homes or browse-wiki only when the viewer can open a handbook.',
	'read',
	array(
		'q'      => wp_mem_mcp_string( 'Optional search phrase matched against titles, bodies and comments.' ),
		'type'   => wp_mem_mcp_string( 'Filter by page, post or comment. The legacy record filter returns no matches. Use wp-mem/query-view for records.', array( 'all', 'page', 'post', 'comment', 'record' ) ),
		'author' => wp_mem_mcp_id( 'Optional WordPress user ID to narrow matches to one author.' ),
		'from'   => wp_mem_mcp_string( 'Optional inclusive start date filter (YYYY-MM-DD).' ),
		'to'     => wp_mem_mcp_string( 'Optional inclusive end date filter (YYYY-MM-DD).' ),
		'limit'  => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 50,
			'description' => 'Maximum number of matches to return (1-50, default 25).',
		),
		'offset' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Number of leading matches to skip for pagination (default 0).',
		),
	),
	array(),
	'wp_mem_mcp_navigation_search_workspace',
	static fn() => wp_mem_commands_rest_can_read(),
	array(
		'query'    => wp_mem_mcp_string( 'Normalized search query.' ),
		'filters'  => wp_mem_mcp_object(
			array(
				'type'   => wp_mem_mcp_string( 'Applied content type filter.', array( 'all', 'page', 'post', 'comment', 'record' ) ),
				'author' => array( 'type' => 'integer', 'minimum' => 0 ),
				'from'   => wp_mem_mcp_string( 'Normalized inclusive start date or empty string.' ),
				'to'     => wp_mem_mcp_string( 'Normalized inclusive end date or empty string.' ),
			),
			array( 'type', 'author', 'from', 'to' )
		),
		'total'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total readable matches before pagination.' ),
		'limit'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Applied page size.' ),
		'offset'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Applied starting offset.' ),
		'hasMore'  => array( 'type' => 'boolean', 'description' => 'Whether additional matches exist beyond offset + results.length.' ),
		'results'  => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'            => wp_mem_mcp_string( 'Typed result identifier (e.g. page:12, post:9, comment:3).' ),
					'objectId'      => wp_mem_mcp_id( 'Underlying post or comment ID.' ),
					'commentId'     => wp_mem_mcp_id( 'Comment ID for comment results.' ),
					'pageId'        => wp_mem_mcp_id( 'Readable destination page or post ID.' ),
					'databaseId'    => wp_mem_mcp_id( 'Legacy record result field.' ),
					'databaseName'  => wp_mem_mcp_string( 'Legacy record result field.' ),
					'type'          => wp_mem_mcp_string( 'Page, post or comment. The record value is retained for compatibility.', array( 'page', 'post', 'comment', 'record' ) ),
					'title'         => wp_mem_mcp_string( 'Plain-text title.' ),
					'snippet'       => wp_mem_mcp_string( 'Permission-filtered plain-text excerpt.' ),
					'isEmptyDraft'  => array( 'type' => 'boolean', 'description' => 'For pages and posts, whether this is a draft with no visible body content.' ),
					'hasShares'     => array( 'type' => 'boolean', 'description' => 'For pages and posts, active sharing grants or links, independent of WordPress roles, publication and resharing policy.' ),
					'visibility'    => wp_mem_mcp_string( 'For pages and posts, selected audience at publication.', array( 'private', 'internal', 'public' ) ),
					'fields'        => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'string' ),
					),
					'authorId'      => array( 'type' => 'integer', 'minimum' => 0 ),
					'author'        => wp_mem_mcp_string( 'Author display name.' ),
					'updatedAt'     => wp_mem_mcp_string( 'ISO 8601 timestamp.' ),
					'date'          => wp_mem_mcp_string( 'YYYY-MM-DD date.' ),
					'status'        => wp_mem_mcp_string( 'WordPress post status for document results.' ),
					'context'       => wp_mem_mcp_string( 'Readable parent page or comment context.' ),
					'route'         => wp_mem_mcp_navigation_schema( 'route' ),
					'databaseRoute' => wp_mem_mcp_navigation_schema( 'route' ),
				),
				array( 'id', 'objectId', 'pageId', 'type', 'title', 'snippet', 'authorId', 'author', 'updatedAt', 'date', 'context', 'route' )
			)
		),
		'authors'  => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'   => wp_mem_mcp_id( 'Author user ID.' ),
					'name' => wp_mem_mcp_string( 'Author display name.' ),
				),
				array( 'id', 'name' )
			)
		),
		'recovery' => wp_mem_mcp_object(
			array(
				'reason'          => wp_mem_mcp_string( 'Empty-search classification.', array( 'workspace_empty', 'filters_active', 'query_no_match' ) ),
				'accessibleCount' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total workspace pages and databases readable by this viewer.' ),
				'message'         => wp_mem_mcp_string( 'Permission-safe guidance for recovering from an empty search.' ),
				'suggestedPages'  => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'id'    => wp_mem_mcp_id( 'Readable document ID.' ),
							'title' => wp_mem_mcp_string( 'Plain-text document title.' ),
						),
						array( 'id', 'title' )
					)
				),
				'wikiHomes'       => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_home' ) ),
				'suggestions'     => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'id'      => wp_mem_mcp_string( 'Recovery action identifier.' ),
							'label'   => wp_mem_mcp_string( 'Human-readable recovery label.' ),
							'ability' => wp_mem_mcp_string( 'Suggested MCP ability name.' ),
							'pageId'  => wp_mem_mcp_id( 'Optional readable wiki home page ID when opening a specific handbook home.' ),
						),
						array( 'id', 'label', 'ability' )
					)
				),
			),
			array( 'reason', 'accessibleCount', 'message', 'wikiHomes', 'suggestions' )
		),
	)
);

wp_mem_mcp_register(
	'jump-to-page',
	array( 37 ),
	'Jump to a page by title',
	'Look up readable workspace pages and posts by title and return ordered candidates with pageId, route, and workspaceUrl for opening. For records, use wp-mem/query-view with databaseId and search. Does not record a page visit.',
	'read',
	array(
		'query' => wp_mem_mcp_string( 'Title or partial title to look up.' ),
		'type'  => wp_mem_mcp_string( 'Filter by page or post. The legacy record filter returns no matches.', array( 'all', 'page', 'post', 'record' ) ),
		'limit' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 50,
			'description' => 'Maximum number of title matches to return (1-50, default 10).',
		),
	),
	array( 'query' ),
	'wp_mem_mcp_navigation_jump_to_page',
	static fn() => wp_mem_commands_rest_can_read(),
	array(
		'query'              => wp_mem_mcp_string( 'Normalized lookup query.' ),
		'total'              => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total readable title matches.' ),
		'matches'            => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'pageId'        => wp_mem_mcp_id( 'Readable document ID.' ),
					'title'         => wp_mem_mcp_string( 'Plain-text title.' ),
					'type'          => wp_mem_mcp_string( 'Page or post. The record value is retained for compatibility.', array( 'page', 'post', 'record' ) ),
					'status'        => wp_mem_mcp_string( 'WordPress post status.' ),
					'section'       => wp_mem_mcp_string( 'Sidebar section for this viewer.', array( 'personal', 'shared' ) ),
					'context'       => wp_mem_mcp_string( 'Readable parent page title.' ),
					'updatedAt'     => wp_mem_mcp_string( 'ISO 8601 modified timestamp.' ),
					'route'         => wp_mem_mcp_navigation_schema( 'route' ),
					'workspaceUrl'  => wp_mem_mcp_string( 'Direct workspace URL to open this document.' ),
					'databaseId'    => wp_mem_mcp_id( 'Legacy record match field.' ),
					'databaseRoute' => wp_mem_mcp_navigation_schema( 'route' ),
				),
				array( 'pageId', 'title', 'type', 'status', 'section', 'context', 'updatedAt', 'route', 'workspaceUrl' )
			)
		),
		'openAbility'        => wp_mem_mcp_string( 'Ability name for opening a matched pageId.' ),
		'recordVisitAbility' => wp_mem_mcp_string( 'Ability name for explicitly recording a page visit.' ),
	)
);

wp_mem_mcp_register(
	'get-wiki-index',
	array( 38 ),
	'Get shared team wiki index',
	'Return the capability-filtered team wiki index and paginated inventory (Home, All pages, and Pages I own) with readable ancestor paths, credited post_author owners, section keys, reviewer metadata, effective status and deadlines in the site time zone, permission-filtered owner/section facets, counts, sorting, pagination, and populated wikiHomes shortcuts without disclosing inaccessible pages or homes. Expired verifications count as needs_review.',
	'read',
	array(
		'rootPageId'           => wp_mem_mcp_id( 'Optional readable wiki root or home page ID to inspect without changing the saved root.' ),
		'view'                 => wp_mem_mcp_string( 'Optional wiki view: home (curated sections), all_pages (every readable member including uncategorized and unreviewed), or owned (readable members owned by the connected user).', array( 'home', 'all_pages', 'owned' ) ),
		'query'                => wp_mem_mcp_string( 'Optional search phrase matching readable wiki titles, paths, owners, sections, notes, or reviewer names.' ),
		'category'             => wp_mem_mcp_string( 'Optional legacy wiki category or custom section key. Use section for new clients.' ),
		'section'              => wp_mem_mcp_string( 'Optional wiki section key from the index (such as all, guides, policies, decisions, uncategorized, or a custom section key).' ),
		'reviewStatus'         => wp_mem_mcp_string( 'Optional review status filter.', array( 'all', 'verified', 'needs_review', 'unreviewed' ) ),
		'ownerId'              => wp_mem_mcp_id( 'Optional credited WordPress author user ID to filter readable wiki pages by owner.' ),
		'ownedByMe'            => array( 'type' => 'boolean', 'description' => 'When true, return only readable wiki pages whose credited WordPress author is the connected user.' ),
		'includeUncategorized' => array( 'type' => 'boolean', 'description' => 'When true, include uncategorized and unreviewed readable wiki members.' ),
		'sortBy'               => wp_mem_mcp_string( 'Optional sort field for inventory rows.', array( 'title', 'path', 'owner', 'section', 'reviewStatus', 'reviewer', 'reviewedAt', 'modifiedAt' ) ),
		'sortDirection'        => wp_mem_mcp_string( 'Optional sort direction.', array( 'asc', 'desc' ) ),
		'page'                 => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '1-based page number for paginated inventory items (default 1).',
		),
		'perPage'              => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 100,
			'description' => 'Maximum inventory rows per page (1-100, default 20).',
		),
	),
	array(),
	'wp_mem_mcp_navigation_get_wiki_index',
	static fn() => wp_mem_tree_rest_permission(),
	wp_mem_mcp_navigation_schema( 'wiki_index' )['properties']
);

wp_mem_mcp_register(
	'set-wiki-root',
	array( 38 ),
	'Set team wiki root page',
	'Configure or clear the shared team wiki root page (pass 0 to clear). Requires edit_pages capability and read access to the chosen root page. Returns the refreshed filtered wiki index.',
	'set',
	array(
		'rootPageId' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Readable page ID to set as the team wiki root, or 0 to clear the wiki root.',
		),
	),
	array( 'rootPageId' ),
	'wp_mem_mcp_navigation_set_wiki_root',
	'wp_mem_mcp_navigation_can_set_wiki_root',
	array(
		'ok'    => array( 'type' => 'boolean' ),
		'index' => wp_mem_mcp_navigation_schema( 'wiki_index' ),
	)
);

wp_mem_mcp_register(
	'review-wiki-page',
	array( 38 ),
	'Update wiki page review status',
	'Mark an editable wiki page as verified (optionally with a future expiresAt deadline) or needs_review with an optional review note and optional wiki section/category (legacy guide/policy/decision, custom section key, or empty string to clear). Re-verifying replaces any deadline and resolves outstanding expiry reminders. Records the current user as reviewer and returns the updated page entry and refreshed wiki index.',
	'set',
	array(
		'pageId'     => wp_mem_mcp_id( 'Editable WordPress page ID to review.' ),
		'status'     => wp_mem_mcp_string( 'Verification status to record.', array( 'verified', 'needs_review' ) ),
		'note'       => wp_mem_mcp_string( 'Optional review note.' ),
		'category'   => wp_mem_mcp_string( 'Optional wiki category or section key (or empty string to clear).' ),
		'section'    => wp_mem_mcp_string( 'Optional wiki section key (or empty string to clear).' ),
		'rootPageId' => wp_mem_mcp_id( 'Optional wiki root/home page ID for the refreshed index in the response.' ),
		'expiresAt'  => array(
			'type'        => array( 'string', 'null' ),
			'description' => 'Optional future verification expiry for verified status. Use an ISO 8601 timestamp with UTC or offset, a site-local time (YYYY-MM-DDTHH:MM), or a site-local date (YYYY-MM-DD at midnight). Omit or pass an empty string or null for indefinite verification.',
		),
	),
	array( 'pageId', 'status' ),
	'wp_mem_mcp_navigation_review_wiki_page',
	'wp_mem_mcp_navigation_can_review_wiki_page',
	array(
		'ok'    => array( 'type' => 'boolean' ),
		'page'  => wp_mem_mcp_navigation_schema( 'wiki_entry' ),
		'index' => wp_mem_mcp_navigation_schema( 'wiki_index' ),
	)
);

wp_mem_mcp_register(
	'set-wiki-page-section',
	array( 38 ),
	'Assign or clear a wiki page section',
	'Assign, change, or clear an editable page\'s wiki section independently of its review status. Never counts as a verification, never changes reviewer metadata or authorship, and never moves, deletes, or republishes the page.',
	'set',
	array(
		'pageId'     => wp_mem_mcp_id( 'Editable WordPress page ID to organize.' ),
		'section'    => wp_mem_mcp_string( 'Section key or legacy category alias from the page\'s handbook, or empty string to leave uncategorized.' ),
		'rootPageId' => wp_mem_mcp_id( 'Optional wiki root/home page ID for the refreshed index in the response.' ),
	),
	array( 'pageId', 'section' ),
	'wp_mem_mcp_navigation_set_wiki_page_section',
	'wp_mem_mcp_navigation_can_review_wiki_page',
	array(
		'ok'    => array( 'type' => 'boolean' ),
		'page'  => wp_mem_mcp_navigation_schema( 'wiki_entry' ),
		'index' => wp_mem_mcp_navigation_schema( 'wiki_index' ),
	)
);

wp_mem_mcp_register(
	'manage-wiki-sections',
	array( 38 ),
	'Add, rename, or remove wiki sections for a handbook',
	'Manage custom section definitions for a single wiki handbook without affecting other handbooks. Renaming keeps stable section keys and preserves page assignments. Removing a section leaves affected pages uncategorized without deleting, moving, republishing, or altering their review metadata or authorship.',
	'set',
	array(
		'rootPageId' => wp_mem_mcp_id( 'Editable wiki home page ID whose sections are being updated.' ),
		'action'     => wp_mem_mcp_string( 'Section management operation.', array( 'add', 'rename', 'remove' ) ),
		'label'      => wp_mem_mcp_string( 'Section display name (required for add and rename; 1-80 chars, unique per handbook, not reserved).' ),
		'sectionKey' => wp_mem_mcp_string( 'Stable section key to target (required for rename and remove).' ),
	),
	array( 'rootPageId', 'action' ),
	'wp_mem_mcp_navigation_manage_wiki_sections',
	'wp_mem_mcp_navigation_can_manage_wiki_sections',
	array(
		'ok'                 => array( 'type' => 'boolean' ),
		'action'             => wp_mem_mcp_string( 'Completed section operation.', array( 'add', 'rename', 'remove' ) ),
		'rootPageId'         => wp_mem_mcp_id( 'Updated wiki home page ID.' ),
		'section'            => wp_mem_mcp_object(
			array(
				'key'   => wp_mem_mcp_string( 'Stable section key.' ),
				'label' => wp_mem_mcp_string( 'Section display label.' ),
			),
			array( 'key', 'label' )
		),
		'affectedCount'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of visible pages in this handbook whose section was cleared on removal.' ),
		'sectionDefinitions' => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_section_definition' ) ),
		'index'              => wp_mem_mcp_navigation_schema( 'wiki_index' ),
	)
);

wp_mem_mcp_register(
	'get-command-guide',
	array( 17 ),
	'Get keyboard command and shortcut guide',
	'Return the permission-aware workspace and editor keyboard shortcut guide with operational MCP equivalents for navigation, block insertion, inline formatting, saving, and undo. Excludes unauthorized actions for readers and supports optional pageId for per-page edit grants.',
	'read',
	array(
		'query'    => wp_mem_mcp_string( 'Optional filter matching shortcut keys, labels, descriptions, or keywords.' ),
		'category' => wp_mem_mcp_string( 'Optional command category filter.', array( 'all', 'navigation', 'editing', 'formatting', 'insertion', 'saving', 'undo', 'workspace' ) ),
		'platform' => wp_mem_mcp_string( 'Modifier key style for shortcuts.', array( 'standard', 'mac' ) ),
		'pageId'   => wp_mem_mcp_id( 'Optional readable page ID to evaluate page-specific edit permissions (including sharing grants).' ),
	),
	array(),
	'wp_mem_mcp_navigation_get_command_guide',
	'wp_mem_mcp_navigation_can_get_command_guide',
	array(
		'query'       => wp_mem_mcp_string( 'Applied query filter.' ),
		'category'    => wp_mem_mcp_string( 'Applied category filter.' ),
		'platform'    => wp_mem_mcp_string( 'Modifier key style.', array( 'standard', 'mac' ) ),
		'pageId'      => array( 'type' => 'integer', 'minimum' => 0 ),
		'permissions' => wp_mem_mcp_object(
			array(
				'canCreate'     => array( 'type' => 'boolean' ),
				'canCreatePost' => array( 'type' => 'boolean' ),
				'canEditPages'  => array( 'type' => 'boolean' ),
				'canEditTarget' => array( 'type' => 'boolean' ),
			),
			array( 'canCreate', 'canCreatePost', 'canEditPages', 'canEditTarget' )
		),
		'total'       => array( 'type' => 'integer', 'minimum' => 0 ),
		'commands'    => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'                    => wp_mem_mcp_string( 'Command identifier.' ),
					'label'                 => wp_mem_mcp_string( 'Human-readable command label.' ),
					'category'              => wp_mem_mcp_string( 'Command category.' ),
					'scope'                 => wp_mem_mcp_string( 'Surface scope.', array( 'workspace', 'editor' ) ),
					'keys'                  => wp_mem_mcp_string( 'Formatted keyboard shortcut.' ),
					'alternateKeys'         => wp_mem_mcp_list( wp_mem_mcp_string() ),
					'description'           => wp_mem_mcp_string( 'What the command does.' ),
					'keywords'              => wp_mem_mcp_list( wp_mem_mcp_string() ),
					'abilities'             => wp_mem_mcp_list( wp_mem_mcp_string( 'Operational MCP ability name.' ) ),
					'registeredAbilities'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Currently registered operational MCP ability name.' ) ),
					'operationalEquivalent' => wp_mem_mcp_string( 'How to perform this command through MCP abilities.' ),
				),
				array( 'id', 'label', 'category', 'scope', 'keys', 'alternateKeys', 'description', 'keywords', 'abilities', 'registeredAbilities', 'operationalEquivalent' )
			)
		),
	)
);

wp_mem_mcp_register(
	'get-workspace-help',
	array( 39 ),
	'Get in-product workspace help topics',
	'Get the installed wp-mem version and search workspace help for steps, shortcuts, readable wikiHomes destinations and permitted MCP actions tailored to the signed-in user and optional pageId (page, post, record or database).',
	'read',
	array(
		'query'    => wp_mem_mcp_string( 'Optional search phrase matching topic titles, summaries, keywords, steps, or shortcuts (e.g. editing, sharing, wiki, import, shortcut).' ),
		'topic'    => wp_mem_mcp_string( 'Optional topic ID filter.', array( 'all', 'editing', 'search', 'capture', 'sharing', 'wiki', 'imports', 'shortcuts' ) ),
		'platform' => wp_mem_mcp_string( 'Modifier key style for shortcuts.', array( 'standard', 'mac' ) ),
		'pageId'   => wp_mem_mcp_id( 'Optional readable workspace object ID (page, post, record, or database) to tailor help instructions to the controls available on that screen.' ),
	),
	array(),
	'wp_mem_mcp_navigation_get_workspace_help',
	'wp_mem_mcp_navigation_can_get_workspace_help',
	array(
		'pluginVersion' => wp_mem_mcp_string( 'Installed wp-mem version.' ),
		'query'         => wp_mem_mcp_string( 'Applied search phrase.' ),
		'topic'         => wp_mem_mcp_string( 'Applied topic filter.' ),
		'platform'      => wp_mem_mcp_string( 'Modifier key style.', array( 'standard', 'mac' ) ),
		'pageId'        => array( 'type' => 'integer', 'minimum' => 0 ),
		'objectType'    => wp_mem_mcp_string( 'Resolved workspace object type for pageId, or none when omitted.', array( 'none', 'page', 'post', 'record', 'database' ) ),
		'permissions'   => wp_mem_mcp_object(
			array(
				'canCreate'         => array( 'type' => 'boolean' ),
				'canCreatePost'     => array( 'type' => 'boolean' ),
				'canEditPages'      => array( 'type' => 'boolean' ),
				'canEditCurrent'    => array( 'type' => 'boolean' ),
				'canDiscussCurrent' => array( 'type' => 'boolean' ),
				'canShareCurrent'   => array( 'type' => 'boolean' ),
				'hasAccessibleWiki' => array( 'type' => 'boolean' ),
			),
			array( 'canCreate', 'canCreatePost', 'canEditPages', 'canEditCurrent', 'canDiscussCurrent', 'canShareCurrent', 'hasAccessibleWiki' )
		),
		'wikiHomes'     => wp_mem_mcp_list( wp_mem_mcp_navigation_schema( 'wiki_home' ) ),
		'total'         => array( 'type' => 'integer', 'minimum' => 0 ),
		'topics'        => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'                  => wp_mem_mcp_string( 'Help topic ID.' ),
					'title'               => wp_mem_mcp_string( 'Help topic title.' ),
					'summary'             => wp_mem_mcp_string( 'Short summary.' ),
					'keywords'            => wp_mem_mcp_list( wp_mem_mcp_string() ),
					'steps'               => wp_mem_mcp_list( wp_mem_mcp_string() ),
					'shortcuts'           => wp_mem_mcp_list(
						wp_mem_mcp_object(
							array(
								'keys'  => wp_mem_mcp_string( 'Shortcut keys.' ),
								'label' => wp_mem_mcp_string( 'Shortcut description.' ),
							),
							array( 'keys', 'label' )
						)
					),
					'abilities'           => wp_mem_mcp_list( wp_mem_mcp_string( 'Permitted MCP ability name for this topic.' ) ),
					'registeredAbilities' => wp_mem_mcp_list( wp_mem_mcp_string( 'Currently registered MCP ability name.' ) ),
				),
				array( 'id', 'title', 'summary', 'keywords', 'steps', 'shortcuts', 'abilities', 'registeredAbilities' )
			)
		),
	)
);
