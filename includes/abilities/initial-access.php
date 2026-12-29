<?php
/**
 * WordPress Abilities API operations for predictable initial access on new pages.
 *
 * Loaded solely during wp_abilities_api_init by includes/abilities.php.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared schema for a resolved grant item in preview responses.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_initial_access_preview_grant_schema(): array {
	return wp_mem_mcp_object(
		array(
			'userId' => wp_mem_mcp_id( 'WordPress user ID receiving initial page access.' ),
			'name'   => wp_mem_mcp_string( 'Display name of the workspace member.' ),
			'level'  => wp_mem_mcp_string( 'Page-scoped access level.', array( 'view', 'comment', 'edit' ) ),
		),
		array( 'userId', 'name', 'level' )
	);
}

/**
 * Shared schema for a configured policy grant entry (includes stale status for managers).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_initial_access_policy_grant_schema(): array {
	return wp_mem_mcp_object(
		array(
			'userId' => wp_mem_mcp_id( 'WordPress user ID.' ),
			'name'   => wp_mem_mcp_string( 'Display name of the workspace member.' ),
			'level'  => wp_mem_mcp_string( 'Page-scoped access level.', array( 'view', 'comment', 'edit' ) ),
			'stale'  => array(
				'type'        => 'boolean',
				'description' => 'True if the account is no longer eligible and will be skipped at creation time.',
			),
		),
		array( 'userId', 'name', 'level', 'stale' )
	);
}

/**
 * Shared output schema for initial-access previews.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_initial_access_preview_schema(): array {
	return wp_mem_mcp_object(
		array(
			'parentId'           => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Direct parent page ID (0 for top-level pages).',
			),
			'parentTitle'        => wp_mem_mcp_string( 'Readable direct parent page title, or empty for root.' ),
			'effectiveAudience'  => wp_mem_mcp_string(
				'Effective initial audience for a new child created by this user.',
				array( 'private', 'members', 'parent_collaborators' )
			),
			'applied'            => array(
				'type'        => 'boolean',
				'description' => 'Whether parent policy sharing grants will be applied to the new child.',
			),
			'reason'             => wp_mem_mcp_string( 'Machine-readable explanation of why this effective audience was selected.' ),
			'canOverridePrivate' => array(
				'type'        => 'boolean',
				'description' => 'Whether passing initialAccess="private" will suppress parent policy sharing.',
			),
			'grants'             => wp_mem_mcp_list( wp_mem_mcp_initial_access_preview_grant_schema() ),
			'skippedCount'       => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Number of stale, revoked, expired, or self entries omitted from the effective grants.',
			),
			'summary'            => wp_mem_mcp_string( 'Human-readable summary of the effective initial audience.' ),
		),
		array( 'parentId', 'parentTitle', 'effectiveAudience', 'applied', 'reason', 'canOverridePrivate', 'grants', 'skippedCount', 'summary' )
	);
}

/**
 * Shared output schema for parent policy inspection/mutation abilities.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_initial_access_page_output_schema(): array {
	return array(
		'pageId'     => wp_mem_mcp_id( 'Parent page ID.' ),
		'pageTitle'  => wp_mem_mcp_string( 'Parent page title.' ),
		'canManage'  => array(
			'type'        => 'boolean',
			'description' => 'Whether the current user can set or clear the parent initial-access policy.',
		),
		'configured' => array(
			'type'        => 'boolean',
			'description' => 'Whether an explicit initial-access policy is stored on this parent page.',
		),
		'policy'     => array(
			'type'                 => array( 'object', 'null' ),
			'additionalProperties' => false,
			'properties'           => array(
				'audience'     => wp_mem_mcp_string( 'Configured policy audience.', array( 'private', 'members', 'parent_collaborators' ) ),
				'defaultLevel' => wp_mem_mcp_string( 'Optional level cap for parent_collaborators (match, view, comment, edit, or empty).' ),
				'grants'       => wp_mem_mcp_list( wp_mem_mcp_initial_access_policy_grant_schema() ),
				'updatedAt'    => wp_mem_mcp_string( 'ISO-8601 timestamp when the policy was saved.' ),
				'updatedBy'    => array( 'type' => 'integer', 'minimum' => 0 ),
			),
		),
		'preview'    => wp_mem_mcp_initial_access_preview_schema(),
		'candidates' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'userId' => wp_mem_mcp_id( 'Workspace member user ID.' ),
					'name'   => wp_mem_mcp_string( 'Display name.' ),
				),
				array( 'userId', 'name' )
			)
		),
	);
}

/**
 * Permission callback for inspecting a parent page's initial-access policy.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_initial_access_can_inspect( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	if ( ! function_exists( 'wp_mem_initial_access_can_inspect' ) || ! wp_mem_initial_access_can_inspect( $page_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to inspect initial access on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Permission callback for setting or clearing a parent page's initial-access policy.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_initial_access_can_manage( array $input ): bool|WP_Error {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	if ( ! function_exists( 'wp_mem_initial_access_can_manage' ) || ! wp_mem_initial_access_can_manage( $page_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to manage initial access on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Permission callback for previewing effective initial access before creating a page.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_initial_access_can_preview( array $input ): bool|WP_Error {
	$user_id = (int) get_current_user_id();
	if ( ! function_exists( 'wp_mem_initial_access_can_create_pages' ) || ! wp_mem_initial_access_can_create_pages( $user_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to create pages.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	$parent_id = isset( $input['parentId'] ) ? (int) $input['parentId'] : 0;
	if ( $parent_id > 0 ) {
		$parent = wp_mem_initial_access_get_valid_parent_page( $parent_id );
		if ( null === $parent || ! wp_mem_initial_access_can_read_parent( $parent, $user_id ) ) {
			return new WP_Error(
				'wp_mem_invalid_parent',
				__( 'The selected parent page is unavailable.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}
	return true;
}

// Inspect a parent page's configured initial-access policy and effective preview.
wp_mem_mcp_register(
	'get-initial-access-policy',
	array( 354 ),
	'Get parent initial access policy',
	'Inspect a parent page\'s configured initial-access policy for new child pages and the effective audience preview for the current user. Available to authorized page managers and creators who can read the parent page.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the parent page to inspect.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/initial-access/pages/' . (int) $input['pageId'] ),
	'wp_mem_mcp_initial_access_can_inspect',
	wp_mem_mcp_initial_access_page_output_schema()
);

// Set or update a parent page's initial-access policy for future child pages.
wp_mem_mcp_register(
	'set-initial-access-policy',
	array( 354 ),
	'Set parent initial access policy',
	'Set an explicit initial-access policy on a parent page for newly created direct child pages. Supports private, members (explicit user grants), or parent_collaborators (active direct grants on the parent, never links or invites). Never publishes publicly and leaves existing children untouched. Requires share management permission on the parent page.',
	'set',
	array(
		'pageId'       => wp_mem_mcp_id( 'ID of the parent page.' ),
		'audience'     => wp_mem_mcp_string(
			'Initial audience mode for new direct child pages: private, members, or parent_collaborators.',
			array( 'private', 'members', 'parent_collaborators' )
		),
		'grants'       => array(
			'type'        => 'array',
			'maxItems'    => WP_MEM_INITIAL_ACCESS_MAX_GRANTS,
			'description' => 'Required when audience is members. Explicit site users and their page-scoped access levels.',
			'items'       => wp_mem_mcp_object(
				array(
					'userId' => wp_mem_mcp_id( 'Existing WordPress user ID with read access.' ),
					'level'  => wp_mem_mcp_string( 'Page-scoped access level.', array( 'view', 'comment', 'edit' ) ),
				),
				array( 'userId', 'level' )
			),
		),
		'defaultLevel' => wp_mem_mcp_string(
			'Optional level cap when audience is parent_collaborators: match (default), view, comment, or edit.',
			array( 'match', 'view', 'comment', 'edit' )
		),
	),
	array( 'pageId', 'audience' ),
	static function ( array $input ): mixed {
		$payload = array(
			'audience' => (string) $input['audience'],
		);
		if ( array_key_exists( 'grants', $input ) ) {
			$payload['grants'] = $input['grants'];
		}
		if ( array_key_exists( 'defaultLevel', $input ) ) {
			$payload['defaultLevel'] = (string) $input['defaultLevel'];
		}
		return wp_mem_mcp_request( 'POST', '/initial-access/pages/' . (int) $input['pageId'], $payload );
	},
	'wp_mem_mcp_initial_access_can_manage',
	wp_mem_mcp_initial_access_page_output_schema()
);

// Clear a parent page's initial-access policy.
wp_mem_mcp_register(
	'clear-initial-access-policy',
	array( 354 ),
	'Clear parent initial access policy',
	'Remove the explicit initial-access policy from a parent page so future child pages revert to private by default. Leaves existing child pages and siblings untouched. Requires share management permission on the parent page.',
	'delete',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the parent page whose policy should be cleared.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'DELETE', '/initial-access/pages/' . (int) $input['pageId'] ),
	'wp_mem_mcp_initial_access_can_manage',
	wp_mem_mcp_initial_access_page_output_schema()
);

// Preview effective initial access before creating a new page at a target location.
wp_mem_mcp_register(
	'preview-initial-access',
	array( 354 ),
	'Preview initial access for a new page',
	'Preview the effective initial audience and collaborators that a new page will receive at a given parent location before creating it, accounting for the direct parent policy, creator rights, and optional private override.',
	'read',
	array(
		'parentId'      => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Target parent page ID, or 0 (default) for a top-level page.',
		),
		'initialAccess' => wp_mem_mcp_string(
			'Intended creation choice: inherit (default, apply direct parent policy if configured) or private (explicit private exception).',
			array( 'inherit', 'private' )
		),
	),
	array(),
	static function ( array $input ): mixed {
		$params = array(
			'parentId' => isset( $input['parentId'] ) ? (int) $input['parentId'] : 0,
		);
		if ( isset( $input['initialAccess'] ) ) {
			$params['initialAccess'] = (string) $input['initialAccess'];
		}
		return wp_mem_mcp_request( 'GET', '/initial-access/preview', $params );
	},
	'wp_mem_mcp_initial_access_can_preview',
	wp_mem_mcp_initial_access_preview_schema()['properties']
);
