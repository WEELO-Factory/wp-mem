<?php
/**
 * WordPress.com MCP abilities for per-document resharing policy controls (#355).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reusable page-scoped permission callback backed by wp_mem_sharing_can().
 *
 * @param string $level Required sharing level: 'read', 'share', or 'manage_sharing'.
 * @return callable
 */
function wp_mem_mcp_resharing_can_callback( string $level ): callable {
	return static function ( array $input ) use ( $level ): bool {
		$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
		if ( $page_id <= 0 ) {
			return false;
		}
		return wp_mem_sharing_can( $page_id, $level, get_current_user_id() );
	};
}

/**
 * Shared JSON Schema for a resharing delegate summary object.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_resharing_delegate_schema(): array {
	return wp_mem_mcp_object(
		array(
			'userId'    => wp_mem_mcp_id( 'Delegated collaborator WordPress user ID.' ),
			'name'      => wp_mem_mcp_string( 'Display name of the delegated collaborator.' ),
			'email'     => wp_mem_mcp_string( 'Email address of the delegated collaborator.' ),
			'maxLevel'  => wp_mem_mcp_string( 'Maximum access level this delegate may grant.', array( 'view', 'comment', 'edit' ) ),
			'eligible'  => array( 'type' => 'boolean', 'description' => 'Whether this user still holds active edit access required to exercise delegated resharing.' ),
			'grantedBy' => wp_mem_mcp_string( 'Display name of the policy manager who added this delegate.' ),
			'grantedAt' => wp_mem_mcp_string( 'ISO-8601 timestamp when delegation was granted.' ),
		),
		array( 'userId', 'name', 'email', 'maxLevel', 'eligible', 'grantedBy', 'grantedAt' )
	);
}

/**
 * Shared JSON Schema for an eligible collaborator entry.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_resharing_eligible_schema(): array {
	return wp_mem_mcp_object(
		array(
			'userId'     => wp_mem_mcp_id( 'WordPress user ID of the eligible collaborator.' ),
			'name'       => wp_mem_mcp_string( 'Collaborator display name.' ),
			'email'      => wp_mem_mcp_string( 'Collaborator email address.' ),
			'accessType' => wp_mem_mcp_string( 'How the collaborator holds edit access on this page.', array( 'core_editor', 'scoped_editor' ) ),
		),
		array( 'userId', 'name', 'email', 'accessType' )
	);
}

/**
 * Shared JSON Schema properties for a resharing policy summary.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_resharing_summary_properties(): array {
	return array(
		'mode'                  => wp_mem_mcp_string( 'Per-document resharing policy mode.', array( 'owner_only', 'editors', 'delegates' ) ),
		'editorMaxLevel'        => wp_mem_mcp_string( 'Maximum access level eligible editors may grant when mode is editors.', array( 'view', 'comment', 'edit' ) ),
		'canShare'              => array( 'type' => 'boolean', 'description' => 'Whether the authenticated user is currently permitted to share this page.' ),
		'canManagePolicy'       => array( 'type' => 'boolean', 'description' => 'Whether the authenticated user can change this page\'s resharing policy.' ),
		'canEnableComments'     => array( 'type' => 'boolean', 'description' => 'Whether the authenticated user is an authorized manager who can enable closed WordPress comments while sharing this document.' ),
		'maxGrantLevel'         => wp_mem_mcp_string( 'Highest access level the authenticated user may grant, or empty string if resharing is denied.', array( '', 'view', 'comment', 'edit' ) ),
		'allowedGrantLevels'    => wp_mem_mcp_list( wp_mem_mcp_string( 'Currently grantable access level given both resharing policy and page discussion status.', array( 'view', 'comment', 'edit' ) ) ),
		'existingGrantsPolicy'  => wp_mem_mcp_string( 'What happens to existing links, invites, and grants when resharing is restricted or withdrawn.', array( 'preserved' ) ),
		'delegates'             => wp_mem_mcp_list( wp_mem_mcp_resharing_delegate_schema() ),
		'eligibleCollaborators' => wp_mem_mcp_list( wp_mem_mcp_resharing_eligible_schema() ),
	);
}

/**
 * Shared JSON Schema object for the resharing summary nested inside get-page-sharing.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_resharing_summary_schema(): array {
	$props = wp_mem_mcp_resharing_summary_properties();
	return wp_mem_mcp_object( $props, array_keys( $props ) );
}

/**
 * Execute POST /sharing/pages/{id}/resharing-policy with allowlisted fields.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_resharing_set_policy( array $input ) {
	$body = array(
		'mode' => (string) $input['mode'],
	);
	if ( isset( $input['editorMaxLevel'] ) ) {
		$body['editorMaxLevel'] = (string) $input['editorMaxLevel'];
	}
	if ( array_key_exists( 'delegates', $input ) ) {
		$body['delegates'] = $input['delegates'];
	}
	return wp_mem_mcp_request( 'POST', '/sharing/pages/' . (int) $input['pageId'] . '/resharing-policy', $body );
}

// 1. Inspect the per-document resharing policy and effective caller limits.
wp_mem_mcp_register(
	'get-resharing-policy',
	array( 355 ),
	'Get page resharing policy',
	'Inspect who is permitted to reshare a readable document, the authenticated caller\'s effective sharing rights and currently grantable levels (accounting for both resharing ceiling and open discussion status), and (for owners and site administrators only) the assigned delegates and eligible editors. Withdrawing resharing or lowering a delegate\'s ceiling takes effect immediately while preserving existing grants until an authorized owner, administrator, or within-limit delegate changes or revokes them.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the readable workspace page to inspect.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] . '/resharing-policy' ),
	wp_mem_mcp_resharing_can_callback( 'read' ),
	array_merge(
		array( 'pageId' => wp_mem_mcp_id( 'Page post ID.' ) ),
		wp_mem_mcp_resharing_summary_properties()
	)
);

// 2. Update the per-document resharing policy (owner or site administrator only).
wp_mem_mcp_register(
	'set-resharing-policy',
	array( 355 ),
	'Set page resharing policy',
	'Control who can reshare a workspace document: restrict sharing to the owner and site administrators (owner_only), allow eligible page editors up to a chosen editorMaxLevel (editors), or delegate resharing to named eligible editors with per-user maxLevel limits (delegates). Only the page owner or a site administrator can change this policy; changes take effect immediately while existing links, invitations, and grants remain active until revoked.',
	'set',
	array(
		'pageId'         => wp_mem_mcp_id( 'ID of the workspace page whose resharing policy will be updated.' ),
		'mode'           => wp_mem_mcp_string( 'Resharing policy mode for this document.', array( 'owner_only', 'editors', 'delegates' ) ),
		'editorMaxLevel' => wp_mem_mcp_string( 'Maximum access level eligible editors may grant when mode is editors.', array( 'view', 'comment', 'edit' ) ),
		'delegates'      => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'userId'   => wp_mem_mcp_id( 'WordPress user ID of an eligible editor on this page.' ),
					'maxLevel' => wp_mem_mcp_string( 'Maximum access level this delegate may grant.', array( 'view', 'comment', 'edit' ) ),
				),
				array( 'userId', 'maxLevel' )
			)
		),
	),
	array( 'pageId', 'mode' ),
	'wp_mem_mcp_resharing_set_policy',
	wp_mem_mcp_resharing_can_callback( 'manage_sharing' ),
	array_merge(
		array( 'pageId' => wp_mem_mcp_id( 'Page post ID.' ) ),
		wp_mem_mcp_resharing_summary_properties()
	)
);
