<?php
/**
 * WordPress.com MCP abilities for workspace roles, effective capabilities,
 * member role changes, and last-owner protection (#356).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema for the normalized workspace capability flags object.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_roles_capabilities_schema(): array {
	return wp_mem_mcp_object(
		array(
			'manageSettings'     => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow managing workspace settings (manage_options).' ),
			'manageRoles'        => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow changing member roles (promote_users).' ),
			'reviewMembers'      => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow reviewing the member directory (list_users).' ),
			'readPrivateContent' => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow reading other members’ private pages (read_private_pages).' ),
			'editOthersPages'    => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow editing other members’ pages (edit_others_pages).' ),
			'publishPages'       => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow publishing pages and workspace databases (publish_pages).' ),
			'createPages'        => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow creating and editing own pages (edit_pages).' ),
			'publishPosts'       => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow publishing posts (publish_posts).' ),
			'createPosts'        => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow creating and editing own posts (edit_posts).' ),
			'accessWorkspace'    => array( 'type' => 'boolean', 'description' => 'Whether effective capabilities allow opening the workspace (read).' ),
		),
		array(
			'manageSettings',
			'manageRoles',
			'reviewMembers',
			'readPrivateContent',
			'editOthersPages',
			'publishPages',
			'createPages',
			'publishPosts',
			'createPosts',
			'accessWorkspace',
		)
	);
}

/**
 * Shared JSON Schema for a WordPress role definition with effective capabilities.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_roles_definition_schema(): array {
	return wp_mem_mcp_object(
		array(
			'slug'         => wp_mem_mcp_string( 'WordPress role slug.' ),
			'name'         => wp_mem_mcp_string( 'Translated role display name.' ),
			'tier'         => wp_mem_mcp_string( 'Effective workspace tier derived from capabilities.', array( 'owner', 'member' ) ),
			'tierLabel'    => wp_mem_mcp_string( 'Human-readable tier label.' ),
			'isOwner'      => array( 'type' => 'boolean', 'description' => 'Whether the role grants administrative workspace ownership (manage_options and promote_users).' ),
			'editable'     => array( 'type' => 'boolean', 'description' => 'Whether the current user is allowed to assign this role via core editable-role checks.' ),
			'capabilities' => wp_mem_mcp_roles_capabilities_schema(),
		),
		array( 'slug', 'name', 'tier', 'tierLabel', 'isOwner', 'editable', 'capabilities' )
	);
}

/**
 * Shared JSON Schema for a member's effective role and capability summary.
 *
 * @param bool $include_admin Whether admin-only member management fields are included.
 * @return array<string, mixed>
 */
function wp_mem_mcp_roles_member_schema( bool $include_admin = false ): array {
	$props = array(
		'id'               => wp_mem_mcp_id( 'WordPress user ID.' ),
		'displayName'      => wp_mem_mcp_string( 'User display name.' ),
		'roles'            => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'slug' => wp_mem_mcp_string( 'Assigned WordPress role slug.' ),
					'name' => wp_mem_mcp_string( 'Translated role display name.' ),
				),
				array( 'slug', 'name' )
			)
		),
		'primaryRole'      => wp_mem_mcp_string( 'Primary assigned WordPress role slug, or empty string if none.' ),
		'hasMultipleRoles' => array( 'type' => 'boolean', 'description' => 'Whether the user holds more than one WordPress role on this site.' ),
		'tier'             => wp_mem_mcp_string( 'Effective workspace tier derived from capabilities and guest scope.', array( 'owner', 'member', 'guest' ) ),
		'tierLabel'        => wp_mem_mcp_string( 'Human-readable tier label.' ),
		'isOwner'          => array( 'type' => 'boolean', 'description' => 'Whether the member has effective owner capabilities on this site.' ),
		'isGuest'          => array( 'type' => 'boolean', 'description' => 'Whether the account is currently scoped as a page-only guest.' ),
		'roleDescription'  => wp_mem_mcp_string( 'Human-readable explanation of the account’s effective workspace role and scope.' ),
		'capabilities'     => wp_mem_mcp_roles_capabilities_schema(),
		'isCurrentUser'    => array( 'type' => 'boolean', 'description' => 'Whether this record represents the signed-in caller.' ),
	);

	$required = array(
		'id',
		'displayName',
		'roles',
		'primaryRole',
		'hasMultipleRoles',
		'tier',
		'tierLabel',
		'isOwner',
		'isGuest',
		'roleDescription',
		'capabilities',
		'isCurrentUser',
	);

	if ( $include_admin ) {
		$props['login']           = wp_mem_mcp_string( 'WordPress user login name.' );
		$props['isLastOwner']     = array( 'type' => 'boolean', 'description' => 'Whether demoting or removing this account would leave the site without an owner.' );
		$props['canChangeRole']   = array( 'type' => 'boolean', 'description' => 'Whether the current caller can change this member’s role.' );
		$props['assignableRoles'] = wp_mem_mcp_list( wp_mem_mcp_string( 'Editable role slug the caller may assign to this member.' ) );
	}

	return wp_mem_mcp_object( $props, $required );
}

// -----------------------------------------------------------------------------
// #356 — Inspect own effective role & site role capabilities
// -----------------------------------------------------------------------------

wp_mem_mcp_register(
	'get-role-capabilities',
	array( 356 ),
	__( 'Inspect role and capabilities', 'wp-mem' ),
	__( 'Review your own effective workspace role and capabilities and inspect what each site role allows. Separate from individual page grants and reveals no member directory.', 'wp-mem' ),
	'read',
	array(
		'role' => wp_mem_mcp_string( 'Optional WordPress role slug to highlight alongside your effective capabilities.' ),
	),
	array(),
	static function ( array $input ) {
		$params = array();
		if ( isset( $input['role'] ) && '' !== trim( (string) $input['role'] ) ) {
			$params['role'] = trim( (string) $input['role'] );
		}
		return wp_mem_mcp_request( 'GET', '/roles/me', $params );
	},
	null,
	array(
		'siteId'            => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'user'              => wp_mem_mcp_roles_member_schema( false ),
		'permissions'       => wp_mem_mcp_object(
			array(
				'canReviewMembers' => array( 'type' => 'boolean', 'description' => 'Whether the caller holds list_users.' ),
				'canManageRoles'   => array( 'type' => 'boolean', 'description' => 'Whether the caller holds promote_users.' ),
			),
			array( 'canReviewMembers', 'canManageRoles' )
		),
		'roleDefinitions'   => wp_mem_mcp_list( wp_mem_mcp_roles_definition_schema() ),
		'selectedRole'      => wp_mem_mcp_roles_definition_schema(),
		'capabilityCatalog' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'key'         => wp_mem_mcp_string( 'Capability summary key.' ),
					'capability'  => wp_mem_mcp_string( 'Underlying WordPress core capability name.' ),
					'group'       => wp_mem_mcp_string( 'Capability category.', array( 'administration', 'content' ) ),
					'label'       => wp_mem_mcp_string( 'Human-readable capability label.' ),
					'description' => wp_mem_mcp_string( 'What this capability allows in the workspace.' ),
				),
				array( 'key', 'capability', 'group', 'label', 'description' )
			)
		),
		'pageGrantsNote'    => wp_mem_mcp_string( 'Clarification that site roles are independent from per-page sharing grants.' ),
	)
);

// -----------------------------------------------------------------------------
// #356 — List site members, effective capabilities, and editable roles
// -----------------------------------------------------------------------------

wp_mem_mcp_register(
	'list-member-roles',
	array( 356 ),
	__( 'List member roles', 'wp-mem' ),
	__( 'Review site members, their assigned WordPress roles, owner vs. member tier, effective capabilities, and editable roles. Requires list_users capability.', 'wp-mem' ),
	'read',
	array(
		'search'  => wp_mem_mcp_string( 'Optional substring to filter members by display name or login.' ),
		'role'    => wp_mem_mcp_string( 'Optional WordPress role slug filter.' ),
		'page'    => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Results page number (default 1).' ),
		'perPage' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Members per page (default 50, max 100).' ),
	),
	array(),
	static function ( array $input ) {
		$params = array();
		if ( isset( $input['search'] ) && '' !== trim( (string) $input['search'] ) ) {
			$params['search'] = trim( (string) $input['search'] );
		}
		if ( isset( $input['role'] ) && '' !== trim( (string) $input['role'] ) ) {
			$params['role'] = trim( (string) $input['role'] );
		}
		if ( isset( $input['page'] ) ) {
			$params['page'] = (int) $input['page'];
		}
		if ( isset( $input['perPage'] ) ) {
			$params['per_page'] = (int) $input['perPage'];
		}
		return wp_mem_mcp_request( 'GET', '/roles/members', $params );
	},
	static function (): bool {
		return current_user_can( 'list_users' );
	},
	array(
		'siteId'         => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'ownerCount'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of effective workspace owners on this site.' ),
		'total'          => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total matching members on this site.' ),
		'totalPages'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Total available pages of matching members.' ),
		'page'           => array( 'type' => 'integer', 'minimum' => 1 ),
		'perPage'        => array( 'type' => 'integer', 'minimum' => 1 ),
		'canManageRoles' => array( 'type' => 'boolean', 'description' => 'Whether the caller holds promote_users.' ),
		'editableRoles'  => wp_mem_mcp_list( wp_mem_mcp_roles_definition_schema() ),
		'members'        => wp_mem_mcp_list( wp_mem_mcp_roles_member_schema( true ) ),
	)
);

// -----------------------------------------------------------------------------
// #356 — Change a site member's WordPress role with core checks & last-owner guard
// -----------------------------------------------------------------------------

wp_mem_mcp_register(
	'change-member-role',
	array( 356 ),
	__( 'Change member role', 'wp-mem' ),
	__( 'Change a member’s WordPress site role using core promotion and editable-role checks. Prevents self-escalation, foreign-site updates, and removing the last workspace owner while preserving individual page grants.', 'wp-mem' ),
	'set',
	array(
		'userId' => wp_mem_mcp_id( 'WordPress user ID of the site member whose role should be updated.' ),
		'role'   => wp_mem_mcp_string( 'Editable WordPress role slug to assign on the current site.' ),
		'siteId' => wp_mem_mcp_id( 'Optional site ID guard; must match the current site.' ),
	),
	array( 'userId', 'role' ),
	static function ( array $input ) {
		$user_id = (int) $input['userId'];
		$params  = array(
			'role' => trim( (string) $input['role'] ),
		);
		if ( isset( $input['siteId'] ) ) {
			$params['siteId'] = (int) $input['siteId'];
		}
		return wp_mem_mcp_request( 'POST', '/roles/members/' . $user_id, $params );
	},
	static function ( array $input ): bool {
		if ( ! current_user_can( 'promote_users' ) ) {
			return false;
		}
		$user_id = isset( $input['userId'] ) ? (int) $input['userId'] : 0;
		if ( $user_id > 0 && get_userdata( $user_id ) ) {
			return current_user_can( 'promote_user', $user_id );
		}
		return true;
	},
	array(
		'siteId'              => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'changed'             => array( 'type' => 'boolean', 'description' => 'Whether the stored role changed.' ),
		'previousRoles'       => wp_mem_mcp_list( wp_mem_mcp_string( 'Previously assigned WordPress role slug.' ) ),
		'member'              => wp_mem_mcp_roles_member_schema( true ),
		'ownerCount'          => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of effective workspace owners on this site after the update.' ),
		'pageGrantsPreserved' => array( 'type' => 'boolean', 'description' => 'Confirms individual page sharing grants were left unchanged.' ),
	)
);
