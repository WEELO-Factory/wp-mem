<?php
/**
 * WordPress.com MCP abilities for workspace ownership transfer (#359 / Notion 072).
 *
 * Exposes member discovery, read-only preview, and confirmed ownership transfer
 * through the exact same wp-mem/v1 REST endpoints and WordPress capability checks
 * used by the workspace and Users admin UI.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema fragment for non-negative counts and IDs.
 *
 * @param string $description Field description.
 * @return array<string, mixed>
 */
function wp_mem_mcp_ownership_count( string $description ): array {
	return array(
		'type'        => 'integer',
		'minimum'     => 0,
		'description' => $description,
	);
}

/**
 * Shared JSON Schema fragment for member summary objects.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_ownership_user_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'          => wp_mem_mcp_id( 'WordPress user ID.' ),
			'login'       => wp_mem_mcp_string( 'WordPress username.' ),
			'displayName' => wp_mem_mcp_string( 'Display name.' ),
			'roles'       => wp_mem_mcp_list( wp_mem_mcp_string( 'Site role slug.' ) ),
			'eligible'    => array(
				'type'        => 'boolean',
				'description' => 'Whether this member is eligible to receive transferred workspace ownership.',
			),
		),
		array( 'id', 'login', 'displayName', 'roles', 'eligible' )
	);
}

/**
 * Shared JSON Schema fragment for category count breakdowns.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_ownership_counts_schema(): array {
	return wp_mem_mcp_object(
		array(
			'documents' => wp_mem_mcp_ownership_count( 'Workspace pages and posts.' ),
			'databases' => wp_mem_mcp_ownership_count( 'Workspace databases.' ),
			'records'   => wp_mem_mcp_ownership_count( 'Workspace database records.' ),
			'media'     => wp_mem_mcp_ownership_count( 'Associated workspace media attachments.' ),
		),
		array( 'documents', 'databases', 'records', 'media' )
	);
}

/**
 * Shared JSON Schema fragment for a single transferable item descriptor.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_ownership_item_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'         => wp_mem_mcp_id( 'WordPress post ID.' ),
			'title'      => wp_mem_mcp_string( 'Plain-text item title.' ),
			'postType'   => wp_mem_mcp_string( 'WordPress post type.' ),
			'category'   => wp_mem_mcp_string( 'Ownership category.', array( 'documents', 'databases', 'records', 'media' ) ),
			'status'     => wp_mem_mcp_string( 'WordPress post status.' ),
			'parentId'   => wp_mem_mcp_ownership_count( 'Parent post ID or associated workspace post ID, or 0.' ),
			'databaseId' => wp_mem_mcp_ownership_count( 'Parent database ID for records, or 0.' ),
		),
		array( 'id', 'title', 'postType', 'category', 'status', 'parentId', 'databaseId' )
	);
}

/**
 * Shared JSON Schema fragment for core member-removal guidance.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_ownership_core_removal_schema(): array {
	return wp_mem_mcp_object(
		array(
			'deletesAccount' => array(
				'type'        => 'boolean',
				'description' => 'Always false: ownership transfer never deletes WordPress accounts.',
			),
			'scopedToSite'   => array(
				'type'        => 'boolean',
				'description' => 'Always true: changes stay scoped to the current site.',
			),
			'siteId'         => wp_mem_mcp_id( 'Current WordPress site ID.' ),
			'isMultisite'    => array(
				'type'        => 'boolean',
				'description' => 'Whether WordPress multisite is active.',
			),
			'usersAdminUrl'  => wp_mem_mcp_string( 'WordPress Users administration URL.' ),
			'userRemoveUrl'  => wp_mem_mcp_string( 'WordPress Users screen URL filtered for the departing member.' ),
			'explanation'    => wp_mem_mcp_string( 'How workspace ownership transfer fits with core WordPress member removal.' ),
		),
		array( 'deletesAccount', 'scopedToSite', 'siteId', 'isMultisite', 'usersAdminUrl', 'userRemoveUrl', 'explanation' )
	);
}

/**
 * Shared JSON Schema fragment for reconciled member-removal blockers.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_ownership_removal_blockers_schema(): array {
	return wp_mem_mcp_object(
		array(
			'total'                    => wp_mem_mcp_ownership_count( 'Total authored items that still block direct single-site member removal.' ),
			'workspaceCount'           => wp_mem_mcp_ownership_count( 'Remaining transferable workspace items.' ),
			'unassociatedMedia'        => wp_mem_mcp_ownership_count( 'Remaining unassociated media uploads left untouched by workspace transfer.' ),
			'unrelatedTypes'           => wp_mem_mcp_ownership_count( 'Remaining non-workspace post types left untouched by workspace transfer.' ),
			'unauthorizedObjects'      => wp_mem_mcp_ownership_count( 'Remaining workspace items the caller could not edit.' ),
			'nonWorkspaceTotal'        => wp_mem_mcp_ownership_count( 'Total non-workspace or inaccessible items that require WordPress core reassignment.' ),
			'canRemoveDirectly'        => array(
				'type'        => 'boolean',
				'description' => 'True when the member can be removed directly without WordPress core content reassignment.',
			),
			'requiresCoreReassignment' => array(
				'type'        => 'boolean',
				'description' => 'True when remaining non-workspace items require WordPress Users reassignment (“Attribute all content to”) so files are not deleted.',
			),
			'items'                    => wp_mem_mcp_list(
				wp_mem_mcp_object(
					array(
						'id'       => wp_mem_mcp_id( 'Blocking post ID.' ),
						'title'    => wp_mem_mcp_string( 'Plain-text item title.' ),
						'postType' => wp_mem_mcp_string( 'WordPress post type.' ),
						'category' => wp_mem_mcp_string( 'Item category.' ),
						'status'   => wp_mem_mcp_string( 'WordPress post status.' ),
						'reason'   => wp_mem_mcp_string( 'Machine-readable reason this item blocks direct removal.' ),
					),
					array( 'id', 'title', 'postType', 'category', 'status', 'reason' )
				)
			),
			'transferUrl'              => wp_mem_mcp_string( 'Users → Transfer ownership screen URL for this member.' ),
			'coreReassignmentUrl'      => wp_mem_mcp_string( 'WordPress Users URL for core reassignment and member deletion.' ),
			'guidance'                 => wp_mem_mcp_string( 'Actionable next-step explanation for removing this member safely.' ),
		),
		array(
			'total',
			'workspaceCount',
			'unassociatedMedia',
			'unrelatedTypes',
			'unauthorizedObjects',
			'nonWorkspaceTotal',
			'canRemoveDirectly',
			'requiresCoreReassignment',
			'items',
			'transferUrl',
			'coreReassignmentUrl',
			'guidance',
		)
	);
}

/**
 * Permission callback for ownership transfer abilities.
 *
 * @param array<string, mixed> $input Ability input.
 * @return bool
 */
function wp_mem_mcp_ownership_can_transfer( array $input = array() ): bool {
	return function_exists( 'wp_mem_ownership_actor_can_transfer' ) && wp_mem_ownership_actor_can_transfer();
}

// #359: Discover site members, workspace item counts, and eligible successors.
wp_mem_mcp_register(
	'list-ownership-transfer-members',
	array( 359 ),
	'List members for ownership transfer',
	'List members of this site with their transferable workspace item counts and eligible successors for ownership reassignment.',
	'read',
	array(),
	array(),
	static fn() => wp_mem_mcp_request( 'GET', '/ownership-transfer/members' ),
	'wp_mem_mcp_ownership_can_transfer',
	array(
		'siteId'      => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'members'     => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'              => wp_mem_mcp_id( 'WordPress user ID.' ),
					'login'           => wp_mem_mcp_string( 'WordPress username.' ),
					'displayName'     => wp_mem_mcp_string( 'Display name.' ),
					'roles'           => wp_mem_mcp_list( wp_mem_mcp_string( 'Site role slug.' ) ),
					'eligible'        => array(
						'type'        => 'boolean',
						'description' => 'Whether this member is eligible to receive transferred ownership.',
					),
					'canTransferFrom'   => array(
						'type'        => 'boolean',
						'description' => 'Whether the acting owner can reassign content from this member.',
					),
					'nonWorkspaceCount' => wp_mem_mcp_ownership_count( 'Count of non-workspace or unassociated media items excluded from workspace transfer.' ),
					'counts'            => wp_mem_mcp_object(
						array(
							'documents' => wp_mem_mcp_ownership_count( 'Workspace pages and posts.' ),
							'databases' => wp_mem_mcp_ownership_count( 'Workspace databases.' ),
							'records'   => wp_mem_mcp_ownership_count( 'Workspace database records.' ),
							'media'     => wp_mem_mcp_ownership_count( 'Associated workspace media attachments.' ),
							'total'     => wp_mem_mcp_ownership_count( 'Total transferable workspace items.' ),
						),
						array( 'documents', 'databases', 'records', 'media', 'total' )
					),
				),
				array( 'id', 'login', 'displayName', 'roles', 'eligible', 'canTransferFrom', 'nonWorkspaceCount', 'counts' )
			)
		),
		'successors'  => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'          => wp_mem_mcp_id( 'Eligible successor user ID.' ),
					'login'       => wp_mem_mcp_string( 'WordPress username.' ),
					'displayName' => wp_mem_mcp_string( 'Display name.' ),
					'roles'       => wp_mem_mcp_list( wp_mem_mcp_string( 'Site role slug.' ) ),
				),
				array( 'id', 'login', 'displayName', 'roles' )
			)
		),
		'coreRemoval' => wp_mem_mcp_ownership_core_removal_schema(),
	)
);

// #359: Read-only preview of workspace content that will move from one member to another.
wp_mem_mcp_register(
	'preview-ownership-transfer',
	array( 359 ),
	'Preview workspace ownership transfer',
	'Preview which workspace documents, databases, records and associated media will move from a departing member to an eligible successor on this site, along with exclusions and a previewToken required for confirmation.',
	'read',
	array(
		'fromUserId' => wp_mem_mcp_id( 'User ID of the departing site member.' ),
		'toUserId'   => wp_mem_mcp_id( 'User ID of the eligible successor site member.' ),
	),
	array( 'fromUserId', 'toUserId' ),
	static fn( array $input ) => wp_mem_mcp_request(
		'GET',
		'/ownership-transfer/preview',
		array(
			'fromUserId' => (int) $input['fromUserId'],
			'toUserId'   => (int) $input['toUserId'],
		)
	),
	'wp_mem_mcp_ownership_can_transfer',
	array(
		'siteId'        => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'fromUser'      => wp_mem_mcp_ownership_user_schema(),
		'toUser'        => wp_mem_mcp_ownership_user_schema(),
		'counts'        => wp_mem_mcp_ownership_counts_schema(),
		'total'         => wp_mem_mcp_ownership_count( 'Total items that will move.' ),
		'items'         => wp_mem_mcp_list( wp_mem_mcp_ownership_item_schema() ),
		'excluded'      => wp_mem_mcp_object(
			array(
				'unrelatedTypes'      => wp_mem_mcp_ownership_count( 'Non-workspace post types left untouched.' ),
				'unassociatedMedia'   => wp_mem_mcp_ownership_count( 'Media not attached to or referenced by workspace items.' ),
				'unauthorizedObjects' => wp_mem_mcp_ownership_count( 'Workspace items excluded because the acting user cannot edit them.' ),
				'internal'            => wp_mem_mcp_ownership_count( 'Internal auto-drafts and revisions.' ),
				'total'               => wp_mem_mcp_ownership_count( 'Total excluded items.' ),
			),
			array( 'unrelatedTypes', 'unassociatedMedia', 'unauthorizedObjects', 'internal', 'total' )
		),
		'excludedItems'   => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'       => wp_mem_mcp_id( 'Excluded post ID.' ),
					'title'    => wp_mem_mcp_string( 'Plain-text item title.' ),
					'postType' => wp_mem_mcp_string( 'WordPress post type.' ),
					'category' => wp_mem_mcp_string( 'Item category.' ),
					'status'   => wp_mem_mcp_string( 'WordPress post status.' ),
					'reason'   => wp_mem_mcp_string( 'Machine-readable exclusion reason.' ),
				),
				array( 'id', 'title', 'postType', 'category', 'status', 'reason' )
			)
		),
		'removalBlockers' => wp_mem_mcp_ownership_removal_blockers_schema(),
		'canConfirm'      => array(
			'type'        => 'boolean',
			'description' => 'True when at least one workspace item is eligible to transfer.',
		),
		'previewToken'    => wp_mem_mcp_string( 'Deterministic fingerprint of the previewed transfer scope required by transfer-ownership.' ),
		'coreRemoval'     => wp_mem_mcp_ownership_core_removal_schema(),
	)
);

// #359: Confirmed ownership reassignment with stale-preview detection and retry reporting.
wp_mem_mcp_register(
	'transfer-ownership',
	array( 359 ),
	'Transfer workspace ownership',
	'Confirm and reassign a departing member’s previewed workspace documents, databases, records and associated media to an eligible successor on this site without deleting accounts or unrelated content. Requires previewToken from preview-ownership-transfer and confirm=true.',
	'destructive',
	array(
		'fromUserId'   => wp_mem_mcp_id( 'User ID of the departing site member.' ),
		'toUserId'     => wp_mem_mcp_id( 'User ID of the eligible successor site member.' ),
		'previewToken' => array(
			'type'        => 'string',
			'minLength'   => 1,
			'description' => 'Fingerprint returned by preview-ownership-transfer (or retryPreviewToken after a partial failure).',
		),
		'confirm'      => array(
			'type'        => 'boolean',
			'description' => 'Must be true to execute the ownership transfer.',
		),
	),
	array( 'fromUserId', 'toUserId', 'previewToken', 'confirm' ),
	static fn( array $input ) => wp_mem_mcp_request(
		'POST',
		'/ownership-transfer/confirm',
		array(
			'fromUserId'   => (int) $input['fromUserId'],
			'toUserId'     => (int) $input['toUserId'],
			'previewToken' => (string) $input['previewToken'],
			'confirm'      => (bool) $input['confirm'],
		)
	),
	'wp_mem_mcp_ownership_can_transfer',
	array(
		'siteId'            => wp_mem_mcp_id( 'Current WordPress site ID.' ),
		'fromUser'          => wp_mem_mcp_ownership_user_schema(),
		'toUser'            => wp_mem_mcp_ownership_user_schema(),
		'status'            => wp_mem_mcp_string( 'Execution outcome.', array( 'completed', 'partial', 'failed' ) ),
		'completed'         => array(
			'type'        => 'boolean',
			'description' => 'True when every previewed item transferred without error.',
		),
		'counts'            => wp_mem_mcp_ownership_counts_schema(),
		'transferredCount'  => wp_mem_mcp_ownership_count( 'Number of items successfully reassigned.' ),
		'transferredIds'    => wp_mem_mcp_list( wp_mem_mcp_id( 'Reassigned post ID.' ) ),
		'transferred'       => wp_mem_mcp_list( wp_mem_mcp_ownership_item_schema() ),
		'failedCount'       => wp_mem_mcp_ownership_count( 'Number of items that failed to save.' ),
		'failed'            => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'       => wp_mem_mcp_id( 'Failed post ID.' ),
					'title'    => wp_mem_mcp_string( 'Plain-text item title.' ),
					'postType' => wp_mem_mcp_string( 'WordPress post type.' ),
					'category' => wp_mem_mcp_string( 'Ownership category.' ),
					'code'     => wp_mem_mcp_string( 'Error code.' ),
					'message'  => wp_mem_mcp_string( 'Human-readable error message.' ),
				),
				array( 'id', 'title', 'postType', 'category', 'code', 'message' )
			)
		),
		'remainingCount'    => wp_mem_mcp_ownership_count( 'Remaining transferable items after a partial failure.' ),
		'retryPreviewToken' => wp_mem_mcp_string( 'Updated previewToken for safely retrying remaining failed items, or empty string when completed.' ),
		'removalBlockers'   => wp_mem_mcp_ownership_removal_blockers_schema(),
		'coreRemoval'       => wp_mem_mcp_ownership_core_removal_schema(),
	)
);
