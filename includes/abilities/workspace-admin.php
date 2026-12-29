<?php
/**
 * WordPress.com MCP abilities for workspace administration.
 *
 * Exposes site-scoped defaults and safe member management with separate
 * WordPress core capability checks per operation. Role transitions belong
 * to #356, ownership transfer to #359, and personal preferences to #347.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema for a role option entry.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_admin_role_schema(): array {
	return wp_mem_mcp_object(
		array(
			'slug' => wp_mem_mcp_string( 'WordPress role slug.' ),
			'name' => wp_mem_mcp_string( 'Human-readable role label.' ),
		),
		array( 'slug', 'name' )
	);
}

/**
 * Shared JSON Schema for a safe workspace member summary.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_admin_member_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'            => wp_mem_mcp_id( 'WordPress user ID.' ),
			'login'         => wp_mem_mcp_string( 'WordPress username.' ),
			'displayName'   => wp_mem_mcp_string( 'Display name.' ),
			'email'         => wp_mem_mcp_string( 'Member email address.' ),
			'roles'         => wp_mem_mcp_list( wp_mem_mcp_string( 'WordPress role slug on this site.' ) ),
			'roleLabels'    => wp_mem_mcp_list( wp_mem_mcp_string( 'Human-readable role label.' ) ),
			'registeredAt'  => wp_mem_mcp_string( 'Registration timestamp.' ),
			'isCurrentUser' => array( 'type' => 'boolean', 'description' => 'Whether this entry is the signed-in user.' ),
			'canRemove'     => array( 'type' => 'boolean', 'description' => 'Whether the signed-in user may remove this member.' ),
			'editUrl'       => wp_mem_mcp_string( 'WordPress core user edit URL when permitted, otherwise empty.' ),
		),
		array( 'id', 'login', 'displayName', 'email', 'roles', 'roleLabels', 'registeredAt', 'isCurrentUser', 'canRemove', 'editUrl' )
	);
}

/**
 * Shared output schema properties for workspace settings responses.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_admin_settings_output_schema(): array {
	return array(
		'siteId'                      => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'verificationChangeThreshold' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 100,
			'description' => 'Request review when title or content changes exceed this percentage of the last verified version. Zero means any edit.',
		),
		'siteTitle'                   => wp_mem_mcp_string( 'Site title.' ),
		'siteTagline'                 => wp_mem_mcp_string( 'Site tagline.' ),
		'defaultMode'                 => wp_mem_mcp_string( 'Default destination after standalone login for users without a personal override.', array( 'workspace', 'native' ) ),
		'defaultRole'                 => wp_mem_mcp_string( 'Default WordPress role assigned to new members.' ),
		'membershipOpen'              => array( 'type' => 'boolean', 'description' => 'Whether open user registration is enabled on this site.' ),
		'workspaceEmailsEnabled'      => array( 'type' => 'boolean', 'description' => 'Whether site-wide workspace discussion and invitation email delivery is enabled.' ),
		'workspaceReplyEmailsEnabled' => array( 'type' => 'boolean', 'description' => 'Whether site-wide workspace discussion reply emails are enabled.' ),
		'commentsNotify'              => array( 'type' => 'boolean', 'description' => 'WordPress Settings -> Discussion comments_notify switch for comment emails.' ),
		'notesNotify'                 => array( 'type' => 'boolean', 'description' => 'WordPress Settings -> Discussion wp_notes_notify switch for note emails.' ),
		'isMultisite'                 => array( 'type' => 'boolean', 'description' => 'Whether WordPress is running in multisite mode.' ),
		'editableRoles'               => wp_mem_mcp_list( wp_mem_mcp_admin_role_schema() ),
		'urls'                        => wp_mem_mcp_object(
			array(
				'generalSettings'    => wp_mem_mcp_string( 'WordPress Settings -> General URL.' ),
				'discussionSettings' => wp_mem_mcp_string( 'WordPress Settings -> Discussion URL.' ),
				'wpMemSettings'      => wp_mem_mcp_string( 'WordPress Settings -> wp-mem URL.' ),
				'users'              => wp_mem_mcp_string( 'WordPress Users screen URL.' ),
				'addUser'            => wp_mem_mcp_string( 'WordPress Add User screen URL.' ),
			)
		),
	);
}

// Inspect current site-scoped workspace defaults (manage_options).
wp_mem_mcp_register(
	'get-workspace-settings',
	array( 69, 352 ),
	'Get workspace administration settings',
	'Read site-scoped workspace defaults including the post-login opening mode, site title, tagline, default member role, registration setting, workspace email delivery switches, and WordPress Discussion email switches. Requires manage_options.',
	'read',
	array(),
	array(),
	static function (): mixed {
		return wp_mem_mcp_request( 'GET', '/admin/settings' );
	},
	static function (): bool {
		return wp_mem_admin_can_manage_settings();
	},
	wp_mem_mcp_admin_settings_output_schema()
);

// Update safe site-scoped workspace defaults without touching personal overrides (manage_options).
wp_mem_mcp_register(
	'update-workspace-settings',
	array( 69, 352 ),
	'Update workspace administration settings',
	'Update safe site-scoped workspace defaults such as the default post-login opening behavior (workspace or native), site title, tagline, default non-administrative role, single-site open registration, workspace email delivery switches, or WordPress Discussion comment/note email switches. Preserves individual user overrides. Requires manage_options.',
	'set',
	array(
		'defaultMode'                 => wp_mem_mcp_string( 'Default destination after standalone login for users without a personal override.', array( 'workspace', 'native' ) ),
		'verificationChangeThreshold' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 100,
			'description' => 'Request review when title or content changes exceed this percentage of the last verified version. Zero means any edit.',
		),
		'siteTitle'                   => array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 200,
			'description' => 'Site title shown in the workspace and WordPress.',
		),
		'siteTagline'                 => array(
			'type'        => 'string',
			'maxLength'   => 300,
			'description' => 'Site tagline.',
		),
		'defaultRole'                 => wp_mem_mcp_string( 'Default non-administrative WordPress role slug for new members.' ),
		'membershipOpen'              => array(
			'type'        => 'boolean',
			'description' => 'Enable or disable open registration on a single-site WordPress install.',
		),
		'workspaceEmailsEnabled'      => array(
			'type'        => 'boolean',
			'description' => 'Enable or disable site-wide workspace discussion and invitation email delivery.',
		),
		'workspaceReplyEmailsEnabled' => array(
			'type'        => 'boolean',
			'description' => 'Enable or disable site-wide workspace discussion reply emails.',
		),
		'commentsNotify'              => array(
			'type'        => 'boolean',
			'description' => 'Enable or disable WordPress core Settings -> Discussion comment email notifications (comments_notify).',
		),
		'notesNotify'                 => array(
			'type'        => 'boolean',
			'description' => 'Enable or disable WordPress core Settings -> Discussion note email notifications (wp_notes_notify).',
		),
	),
	array(),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request( 'POST', '/admin/settings', $input );
	},
	static function (): bool {
		return wp_mem_admin_can_manage_settings();
	},
	wp_mem_mcp_admin_settings_output_schema() + array(
		'updated' => wp_mem_mcp_list( wp_mem_mcp_string( 'Setting key updated in this request.' ) ),
	)
);

// List, search and paginate members of the current site (list_users).
wp_mem_mcp_register(
	'list-workspace-members',
	array( 352 ),
	'List workspace members',
	'Search, filter and paginate members of the current WordPress site with safe field selection only (never exposes passwords, reset keys or session tokens). Requires list_users.',
	'read',
	array(
		'search'  => array(
			'type'        => 'string',
			'maxLength'   => 100,
			'description' => 'Optional search text matching display name, username or email.',
		),
		'role'    => wp_mem_mcp_string( 'Optional WordPress role slug filter.' ),
		'page'    => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '1-based page number.',
		),
		'perPage' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 50,
			'description' => 'Number of members to return per page (1 to 50).',
		),
	),
	array(),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request( 'GET', '/admin/members', $input );
	},
	static function (): bool {
		return wp_mem_admin_can_list_users();
	},
	array(
		'siteId'         => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'items'          => wp_mem_mcp_list( wp_mem_mcp_admin_member_schema() ),
		'total'          => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total matching members on this site.' ),
		'totalPages'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Total pages available.' ),
		'page'           => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Current page number.' ),
		'perPage'        => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Page size.' ),
		'roles'          => wp_mem_mcp_list( wp_mem_mcp_admin_role_schema() ),
		'canCreateUsers' => array( 'type' => 'boolean', 'description' => 'Whether the signed-in user may add members.' ),
		'canRemoveUsers' => array( 'type' => 'boolean', 'description' => 'Whether the signed-in user may remove members.' ),
		'urls'           => wp_mem_mcp_object(
			array(
				'users'   => wp_mem_mcp_string( 'WordPress Users screen URL.' ),
				'addUser' => wp_mem_mcp_string( 'WordPress Add User screen URL.' ),
			)
		),
	)
);

// Add a new workspace member with the site's default role (create_users).
wp_mem_mcp_register(
	'add-workspace-member',
	array( 352 ),
	'Add a workspace member',
	'Create a new member account on the current site using the site default non-administrative role and a generated password that is never returned. Optionally sends the standard WordPress welcome email. Requires create_users.',
	'write',
	array(
		'login'            => array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 60,
			'description' => 'Unique WordPress username.',
		),
		'email'            => array(
			'type'        => 'string',
			'minLength'   => 3,
			'maxLength'   => 100,
			'description' => 'Unique email address.',
		),
		'displayName'      => array(
			'type'        => 'string',
			'maxLength'   => 100,
			'description' => 'Optional display name.',
		),
		'sendNotification' => array(
			'type'        => 'boolean',
			'default'     => true,
			'description' => 'Whether to send the WordPress new-user welcome email.',
		),
	),
	array( 'login', 'email' ),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request( 'POST', '/admin/members', $input );
	},
	static function (): bool {
		return wp_mem_admin_can_create_users();
	},
	array(
		'siteId'           => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'member'           => wp_mem_mcp_admin_member_schema(),
		'notificationSent' => array( 'type' => 'boolean', 'description' => 'Whether WordPress dispatched the new-user email.' ),
	)
);

// Safely remove a workspace member from this site (delete_users / remove_users + object check).
wp_mem_mcp_register(
	'remove-workspace-member',
	array( 352 ),
	'Remove a workspace member',
	'Safely remove a member from the current site. Rejects self-removal, removing the last administrator, cross-site targets and single-site accounts that still own workspace content (reassign content first). Requires delete_users (or remove_users on multisite).',
	'delete',
	array(
		'userId' => wp_mem_mcp_id( 'ID of the member to remove from this site.' ),
	),
	array( 'userId' ),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request( 'DELETE', '/admin/members/' . absint( $input['userId'] ?? 0 ) );
	},
	static function (): bool {
		return wp_mem_admin_can_remove_users();
	},
	array(
		'siteId'  => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'removed' => array( 'type' => 'boolean', 'description' => 'Whether the member was removed.' ),
		'userId'  => wp_mem_mcp_id( 'ID of the removed member.' ),
	)
);
