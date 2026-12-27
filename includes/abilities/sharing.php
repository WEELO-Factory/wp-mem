<?php
/**
 * WordPress.com MCP abilities for wp-mem sharing, invitations, grants,
 * live collaborative editing, presence, and revision sync (#59–62, #69).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reusable page-scoped permission callback backed by wp_mem_sharing_can().
 *
 * @param string $level Required sharing level: 'read', 'comment', 'edit', or 'share'.
 * @return callable
 */
function wp_mem_mcp_sharing_can_callback( string $level ): callable {
	return static function ( array $input ) use ( $level ): bool {
		$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
		if ( $page_id <= 0 ) {
			return false;
		}
		return wp_mem_sharing_can( $page_id, $level, get_current_user_id() );
	};
}

/**
 * Reusable JSON Schema for an opaque alphanumeric/hyphen/underscore ID segment.
 *
 * @param string $description Field description.
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_opaque_id_schema( string $description ): array {
	return array(
		'type'        => 'string',
		'pattern'     => '^[a-zA-Z0-9_-]{1,64}$',
		'minLength'   => 1,
		'maxLength'   => 64,
		'description' => $description,
	);
}

/**
 * Validate an opaque resource identifier before embedding it in a REST path.
 *
 * @param mixed  $value Raw identifier value.
 * @param string $field Field name for error context.
 * @return string|WP_Error
 */
function wp_mem_mcp_sharing_validate_opaque_id( $value, string $field ) {
	if ( ! is_string( $value ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $value ) ) {
		return new WP_Error(
			'wp_mem_invalid_id',
			sprintf(
				/* translators: %s: parameter name. */
				__( 'Invalid identifier for %s.', 'wp-mem' ),
				$field
			),
			array( 'status' => 400 )
		);
	}
	return $value;
}

/**
 * Shared JSON Schema for page-scoped access level strings.
 *
 * @param string $description Field description.
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_level_schema( string $description = 'Page-scoped access level.' ): array {
	return wp_mem_mcp_string( $description, array( 'view', 'comment', 'edit' ) );
}

/**
 * Shared JSON Schema for the access capability flags object.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_access_schema(): array {
	return wp_mem_mcp_object(
		array(
			'read'    => array( 'type' => 'boolean', 'description' => 'Whether the current user can read the object.' ),
			'comment' => array( 'type' => 'boolean', 'description' => 'Whether the current user can comment on the object.' ),
			'edit'    => array( 'type' => 'boolean', 'description' => 'Whether the current user can edit the object.' ),
			'manage'  => array( 'type' => 'boolean', 'description' => 'Whether the current user can inspect and change named access (owner/core manager only).' ),
			'share'   => array( 'type' => 'boolean', 'description' => 'Whether the current user can distribute access subject to the sharing policy.' ),
		),
		array( 'read', 'comment', 'edit', 'manage', 'share' )
	);
}

/**
 * Shared JSON Schema for per-record sharing mutation actions derived from the
 * same write-time resharing policy (#355).
 *
 * @param bool $with_update Whether to include grant update fields (canUpdate, allowedLevels).
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_item_actions_schema( bool $with_update = false ): array {
	$props = array(
		'canRevoke' => array( 'type' => 'boolean', 'description' => 'Whether the authenticated caller can currently revoke this item.' ),
		'managedBy' => wp_mem_mcp_string( 'Who can currently change or revoke this item.', array( 'manager', 'delegate', 'owner' ) ),
		'reason'    => wp_mem_mcp_string( 'Explanation when actions are restricted to a page owner or administrator, or empty when permitted.' ),
	);
	if ( $with_update ) {
		$props['canUpdate']     = array( 'type' => 'boolean', 'description' => 'Whether the authenticated caller can currently change this grant level.' );
		$props['allowedLevels'] = wp_mem_mcp_list( wp_mem_mcp_sharing_level_schema( 'Permitted target level for updating this grant.' ) );
	}
	return wp_mem_mcp_object( $props, array_keys( $props ) );
}

/**
 * Shared JSON Schema for a formatted share link record (never includes raw secrets).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_link_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'             => wp_mem_mcp_string( 'Opaque share link identifier.' ),
			'level'          => wp_mem_mcp_sharing_level_schema( 'Stored page-scoped level configured on this link.' ),
			'effectiveLevel' => wp_mem_mcp_sharing_level_schema( 'Effective page-scoped level given current discussion settings.' ),
			'label'          => wp_mem_mcp_string( 'Optional label for this share link.' ),
			'tokenPrefix'    => wp_mem_mcp_string( 'Non-secret prefix of the link token for display.' ),
			'createdBy'      => wp_mem_mcp_string( 'Display name of the link creator.' ),
			'createdAt'      => wp_mem_mcp_string( 'ISO-8601 creation timestamp.' ),
			'expiresAt'      => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'ISO-8601 expiration timestamp, or null if the link does not expire.',
			),
			'actions'        => wp_mem_mcp_sharing_item_actions_schema( false ),
		),
		array( 'id', 'level', 'effectiveLevel', 'label', 'tokenPrefix', 'createdBy', 'createdAt', 'expiresAt', 'actions' )
	);
}

/**
 * Shared JSON Schema for a formatted invitation record (never includes raw secrets).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_invite_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'             => wp_mem_mcp_string( 'Opaque invitation identifier.' ),
			'email'          => wp_mem_mcp_string( 'Invited collaborator email address.' ),
			'level'          => wp_mem_mcp_sharing_level_schema( 'Stored page-scoped level configured on this invitation.' ),
			'effectiveLevel' => wp_mem_mcp_sharing_level_schema( 'Effective page-scoped level given current discussion settings.' ),
			'status'         => wp_mem_mcp_string( 'Invitation lifecycle status.', array( 'pending', 'accepted', 'expired' ) ),
			'invitedBy'      => wp_mem_mcp_string( 'Display name of the inviter.' ),
			'createdAt'      => wp_mem_mcp_string( 'ISO-8601 creation timestamp.' ),
			'expiresAt'      => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'ISO-8601 expiration timestamp, or null if unset.',
			),
			'actions'        => wp_mem_mcp_sharing_item_actions_schema( false ),
		),
		array( 'id', 'email', 'level', 'effectiveLevel', 'status', 'invitedBy', 'createdAt', 'expiresAt', 'actions' )
	);
}

/**
 * Shared JSON Schema for an active page-scoped grant record.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_grant_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'             => wp_mem_mcp_string( 'Opaque grant identifier.' ),
			'userId'         => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Granted WordPress user ID.' ),
			'name'           => wp_mem_mcp_string( 'Display name of the granted collaborator.' ),
			'email'          => wp_mem_mcp_string( 'Email address of the granted collaborator.' ),
			'level'          => wp_mem_mcp_sharing_level_schema( 'Stored page-scoped access level.' ),
			'effectiveLevel' => wp_mem_mcp_sharing_level_schema( 'Effective page-scoped access level given current discussion settings.' ),
			'source'         => wp_mem_mcp_string( 'How this grant was created.', array( 'direct', 'invite', 'link' ) ),
			'grantedAt'      => wp_mem_mcp_string( 'ISO-8601 timestamp when the grant was issued.' ),
			'actions'        => wp_mem_mcp_sharing_item_actions_schema( true ),
		),
		array( 'id', 'userId', 'name', 'email', 'level', 'effectiveLevel', 'source', 'grantedAt', 'actions' )
	);
}

/**
 * Shared JSON Schema for an active editor presence session.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_presence_item_schema(): array {
	return wp_mem_mcp_object(
		array(
			'sessionId'  => wp_mem_mcp_string( 'Active editor presence session identifier.' ),
			'userId'     => wp_mem_mcp_id( 'Authenticated WordPress user ID.' ),
			'name'       => wp_mem_mcp_string( 'Editor display name.' ),
			'color'      => wp_mem_mcp_string( 'Deterministic editor badge hex color.' ),
			'blockId'    => wp_mem_mcp_string( 'Currently focused block identifier, if any.' ),
			'blockLabel' => wp_mem_mcp_string( 'Human-readable label for the focused block, if any.' ),
			'selection'  => array(
				'type'                 => array( 'object', 'null' ),
				'additionalProperties' => false,
				'description'          => 'Optional caret or selection range offsets within the focused block.',
				'properties'           => array(
					'start' => array( 'type' => 'integer', 'minimum' => 0 ),
					'end'   => array( 'type' => 'integer', 'minimum' => 0 ),
				),
			),
			'mode'       => wp_mem_mcp_string( 'Editor activity state.', array( 'viewing', 'editing' ) ),
			'lastSeen'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Unix timestamp of the last heartbeat.' ),
		),
		array( 'sessionId', 'userId', 'name', 'color', 'blockId', 'blockLabel', 'selection', 'mode', 'lastSeen' )
	);
}

/**
 * Shared JSON Schema for WordPress post lock info.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_lock_schema(): array {
	return wp_mem_mcp_object(
		array(
			'locked'   => array( 'type' => 'boolean', 'description' => 'Whether another editor currently holds a post lock.' ),
			'userId'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Lock holder user ID, or 0 if unlocked.' ),
			'userName' => wp_mem_mcp_string( 'Lock holder display name, or empty if unlocked.' ),
		),
		array( 'locked', 'userId', 'userName' )
	);
}

/**
 * Shared JSON Schema for native WordPress collaboration capability metadata.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_native_collab_schema(): array {
	return wp_mem_mcp_object(
		array(
			'supported'      => array( 'type' => 'boolean', 'description' => 'Whether WordPress core collaborative editing is available.' ),
			'active'         => array( 'type' => 'boolean', 'description' => 'Whether WordPress core collaborative editing is currently enabled.' ),
			'notesSupported' => array( 'type' => 'boolean', 'description' => 'Whether editorial notes are supported on this WordPress version.' ),
			'wpVersion'      => wp_mem_mcp_string( 'Current WordPress core version string.' ),
		),
		array( 'supported', 'active', 'notesSupported', 'wpVersion' )
	);
}

/**
 * Shared JSON Schema for a live collaborative editing snapshot response.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_sharing_live_output_properties(): array {
	return array(
		'version'           => wp_mem_mcp_string( 'SHA-256 hash of the current page content used for optimistic concurrency.' ),
		'revision'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Current collaborative revision number.' ),
		'blocks'            => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'        => wp_mem_mcp_string( 'Stable block or item identifier for targeted live text updates.' ),
					'index'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based top-level block index in the document.' ),
					'kind'      => wp_mem_mcp_string(
						'Structured text slot kind.',
						array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'checklist-item', 'cite', 'summary', 'callout', 'code' )
					),
					'blockName' => wp_mem_mcp_string( 'Gutenberg block type name (e.g. core/paragraph, core/list-item, wp-mem/checklist).' ),
					'label'     => wp_mem_mcp_string( 'Human-readable structured label for this editable slot.' ),
					'text'      => wp_mem_mcp_string( 'Decoded plain text content of the block or item.' ),
					'formatted' => array( 'type' => 'boolean', 'description' => 'True when existing inline formatting tags are present and preserved around edits.' ),
					'formats'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Human-readable inline formatting name preserved on this block.' ) ),
				),
				array( 'id', 'index', 'kind', 'blockName', 'label', 'text', 'formatted', 'formats' )
			)
		),
		'unsupportedBlocks' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'index'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based top-level block index in the document.' ),
					'blockName' => wp_mem_mcp_string( 'Gutenberg block type name that stays untouched in live editing.' ),
					'label'     => wp_mem_mcp_string( 'Human-readable label for the unsupported block.' ),
					'reason'    => wp_mem_mcp_string( 'Plain-English explanation of why this block stays unchanged here.' ),
				),
				array( 'index', 'blockName', 'label', 'reason' )
			)
		),
		'participants'      => wp_mem_mcp_list( wp_mem_mcp_sharing_presence_item_schema() ),
		'lock'              => wp_mem_mcp_sharing_lock_schema(),
		'nativeCollab'      => wp_mem_mcp_sharing_native_collab_schema(),
		'accepted'          => array( 'type' => 'boolean', 'description' => 'True if a submitted live edit was applied or replayed; false on snapshot reads or stale versions.' ),
	);
}

/**
 * Verify that an existing presence session ID is not owned by a different user.
 *
 * @param int    $page_id    Page ID.
 * @param string $session_id Candidate session ID.
 * @return true|WP_Error
 */
function wp_mem_mcp_sharing_check_presence_session_owner( int $page_id, string $session_id ) {
	$stored = get_transient( 'wp_mem_presence_' . $page_id );
	if ( is_array( $stored ) && isset( $stored[ $session_id ] ) && is_array( $stored[ $session_id ] ) ) {
		$owner_id = absint( $stored[ $session_id ]['userId'] ?? 0 );
		if ( $owner_id > 0 && $owner_id !== get_current_user_id() ) {
			return new WP_Error(
				'wp_mem_presence_session_conflict',
				__( 'That presence session belongs to another editor.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}
	return true;
}

/**
 * Execute POST /sharing/pages/{id}/links with allowlisted parameters.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_create_link( array $input ) {
	$body = array(
		'level' => (string) $input['level'],
	);
	if ( isset( $input['label'] ) ) {
		$body['label'] = (string) $input['label'];
	}
	if ( isset( $input['expiresInDays'] ) ) {
		$body['expires_in_days'] = (int) $input['expiresInDays'];
	}
	if ( isset( $input['enableComments'] ) ) {
		$body['enable_comments'] = (bool) $input['enableComments'];
	}
	return wp_mem_mcp_request( 'POST', '/sharing/pages/' . (int) $input['pageId'] . '/links', $body );
}

/**
 * Execute DELETE /sharing/pages/{id}/links/{link_id}.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_revoke_link( array $input ) {
	$link_id = wp_mem_mcp_sharing_validate_opaque_id( $input['linkId'] ?? '', 'linkId' );
	if ( is_wp_error( $link_id ) ) {
		return $link_id;
	}
	return wp_mem_mcp_request( 'DELETE', '/sharing/pages/' . (int) $input['pageId'] . '/links/' . $link_id );
}

/**
 * Execute POST /sharing/pages/{id}/invites with allowlisted parameters.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_create_invite( array $input ) {
	$body = array(
		'email' => (string) $input['email'],
		'level' => (string) $input['level'],
	);
	if ( isset( $input['expiresInDays'] ) ) {
		$body['expires_in_days'] = (int) $input['expiresInDays'];
	}
	if ( isset( $input['enableComments'] ) ) {
		$body['enable_comments'] = (bool) $input['enableComments'];
	}
	return wp_mem_mcp_request( 'POST', '/sharing/pages/' . (int) $input['pageId'] . '/invites', $body );
}

/**
 * Execute GET /sharing/pages/{id}/invites/{invite_id} for an authorized page owner.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_inspect_invite( array $input ) {
	$invite_id = wp_mem_mcp_sharing_validate_opaque_id( $input['inviteId'] ?? '', 'inviteId' );
	if ( is_wp_error( $invite_id ) ) {
		return $invite_id;
	}
	return wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] . '/invites/' . $invite_id );
}

/**
 * Execute DELETE /sharing/pages/{id}/invites/{invite_id}.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_revoke_invite( array $input ) {
	$invite_id = wp_mem_mcp_sharing_validate_opaque_id( $input['inviteId'] ?? '', 'inviteId' );
	if ( is_wp_error( $invite_id ) ) {
		return $invite_id;
	}
	return wp_mem_mcp_request( 'DELETE', '/sharing/pages/' . (int) $input['pageId'] . '/invites/' . $invite_id );
}

/**
 * Execute POST /sharing/pages/{id}/grants for an existing site user.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_create_grant( array $input ) {
	$has_user_id = isset( $input['userId'] );
	$has_email   = isset( $input['email'] ) && '' !== trim( (string) $input['email'] );
	if ( ! $has_user_id && ! $has_email ) {
		return new WP_Error(
			'wp_mem_missing_target',
			__( 'Provide either userId or email to grant page access.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$body = array(
		'level' => (string) $input['level'],
	);
	if ( isset( $input['enableComments'] ) ) {
		$body['enable_comments'] = (bool) $input['enableComments'];
	}
	if ( $has_user_id ) {
		$target_id = (int) $input['userId'];
		if ( $has_email ) {
			$target_user = get_userdata( $target_id );
			$email       = strtolower( sanitize_email( (string) $input['email'] ) );
			if ( ! ( $target_user instanceof WP_User ) || strtolower( $target_user->user_email ) !== $email ) {
				return new WP_Error(
					'wp_mem_target_mismatch',
					__( 'Provided userId and email do not refer to the same site user.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		}
		$body['user_id'] = $target_id;
	} else {
		$body['email'] = (string) $input['email'];
	}

	return wp_mem_mcp_request( 'POST', '/sharing/pages/' . (int) $input['pageId'] . '/grants', $body );
}

/**
 * Execute PATCH /sharing/pages/{id}/grants/{grant_id}.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_update_grant( array $input ) {
	$grant_id = wp_mem_mcp_sharing_validate_opaque_id( $input['grantId'] ?? '', 'grantId' );
	if ( is_wp_error( $grant_id ) ) {
		return $grant_id;
	}
	$body = array( 'level' => (string) $input['level'] );
	if ( isset( $input['enableComments'] ) ) {
		$body['enable_comments'] = (bool) $input['enableComments'];
	}
	return wp_mem_mcp_request(
		'PATCH',
		'/sharing/pages/' . (int) $input['pageId'] . '/grants/' . $grant_id,
		$body
	);
}

/**
 * Execute DELETE /sharing/pages/{id}/grants/{grant_id}.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_revoke_grant( array $input ) {
	$grant_id = wp_mem_mcp_sharing_validate_opaque_id( $input['grantId'] ?? '', 'grantId' );
	if ( is_wp_error( $grant_id ) ) {
		return $grant_id;
	}
	return wp_mem_mcp_request( 'DELETE', '/sharing/pages/' . (int) $input['pageId'] . '/grants/' . $grant_id );
}

/**
 * Execute POST /sharing/redeem for the currently authenticated user.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_redeem( array $input ) {
	$type  = (string) $input['type'];
	$token = trim( (string) $input['token'] );
	if ( 'link' === $type && empty( $input['pageId'] ) ) {
		return new WP_Error(
			'wp_mem_missing_page_id',
			__( 'pageId is required when redeeming a share link.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$body = array(
		'type'  => $type,
		'token' => $token,
	);
	if ( isset( $input['pageId'] ) ) {
		$body['page_id'] = (int) $input['pageId'];
	}
	return wp_mem_mcp_request( 'POST', '/sharing/redeem', $body );
}

/**
 * Execute POST /sharing/pages/{id}/live with versioned text block changes.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_apply_live_edits( array $input ) {
	$changes = $input['changes'] ?? null;
	if ( ! is_array( $changes ) || empty( $changes ) ) {
		return new WP_Error(
			'wp_mem_invalid_edit',
			__( 'Expected a non-empty map of block IDs to plain text changes.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	return wp_mem_mcp_request(
		'POST',
		'/sharing/pages/' . (int) $input['pageId'] . '/live',
		array(
			'version'   => (string) $input['version'],
			'operation' => (string) $input['operation'],
			'changes'   => $changes,
		)
	);
}

/**
 * Execute POST /sharing/pages/{id}/presence with bounded session/cursor data
 * and anti-spoofing session ownership checks.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_heartbeat_presence( array $input ) {
	$page_id = (int) $input['pageId'];
	$body    = array();

	if ( isset( $input['sessionId'] ) ) {
		$session_id = wp_mem_mcp_sharing_validate_opaque_id( $input['sessionId'], 'sessionId' );
		if ( is_wp_error( $session_id ) ) {
			return $session_id;
		}
		$owner_ok = wp_mem_mcp_sharing_check_presence_session_owner( $page_id, $session_id );
		if ( is_wp_error( $owner_ok ) ) {
			return $owner_ok;
		}
		$body['session_id'] = $session_id;
	}

	if ( isset( $input['blockId'] ) ) {
		$body['block_id'] = (string) $input['blockId'];
	}
	if ( isset( $input['blockLabel'] ) ) {
		$body['block_label'] = (string) $input['blockLabel'];
	}
	if ( isset( $input['mode'] ) ) {
		$body['mode'] = (string) $input['mode'];
	}
	if ( isset( $input['selection'] ) ) {
		$start = (int) $input['selection']['start'];
		$end   = (int) $input['selection']['end'];
		if ( $end < $start ) {
			return new WP_Error(
				'wp_mem_invalid_selection',
				__( 'Selection end offset must be greater than or equal to start offset.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$body['selection'] = array(
			'start' => $start,
			'end'   => $end,
		);
	}

	return wp_mem_mcp_request( 'POST', '/sharing/pages/' . $page_id . '/presence', $body );
}

/**
 * Execute POST /sharing/pages/{id}/presence/leave for the current editor.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_leave_presence( array $input ) {
	$page_id = (int) $input['pageId'];
	$body    = array();

	if ( isset( $input['sessionId'] ) ) {
		$session_id = wp_mem_mcp_sharing_validate_opaque_id( $input['sessionId'], 'sessionId' );
		if ( is_wp_error( $session_id ) ) {
			return $session_id;
		}
		$owner_ok = wp_mem_mcp_sharing_check_presence_session_owner( $page_id, $session_id );
		if ( is_wp_error( $owner_ok ) ) {
			return $owner_ok;
		}
		$body['session_id'] = $session_id;
	}

	return wp_mem_mcp_request( 'POST', '/sharing/pages/' . $page_id . '/presence/leave', $body );
}

/**
 * Execute POST /sharing/pages/{id}/sync, converting the REST 409 conflict
 * response into a structured WP_Error with status 409 and server snapshot data.
 *
 * @param array<string, mixed> $input Validated ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_sharing_save_sync( array $input ) {
	$page_id = (int) $input['pageId'];
	$body    = array(
		'base_revision' => (int) $input['baseRevision'],
	);
	if ( isset( $input['title'] ) ) {
		$body['title'] = (string) $input['title'];
	}
	if ( isset( $input['content'] ) ) {
		$body['content'] = (string) $input['content'];
	}
	if ( isset( $input['force'] ) ) {
		$body['force'] = (bool) $input['force'];
	}

	$request = new WP_REST_Request( 'POST', '/wp-mem/v1/sharing/pages/' . $page_id . '/sync' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );

	$response = rest_do_request( $request );
	if ( 409 === $response->get_status() ) {
		$data = $response->get_data();
		if ( is_array( $data ) && 'conflict' === ( $data['status'] ?? '' ) ) {
			return new WP_Error(
				'wp_mem_revision_conflict',
				(string) ( $data['message'] ?? __( 'A newer revision exists on the server. Review changes before saving.', 'wp-mem' ) ),
				array(
					'status'          => 409,
					'serverRevision'  => (int) ( $data['serverRevision'] ?? 0 ),
					'baseRevision'    => (int) ( $data['baseRevision'] ?? 0 ),
					'serverTitle'     => (string) ( $data['serverTitle'] ?? '' ),
					'serverContent'   => (string) ( $data['serverContent'] ?? '' ),
					'serverUpdatedAt' => (string) ( $data['serverUpdatedAt'] ?? '' ),
					'serverUpdatedBy' => (string) ( $data['serverUpdatedBy'] ?? '' ),
				)
			);
		}
	}

	return $response->is_error() ? $response->as_error() : $response->get_data();
}

// 1. Inspect page or database sharing state, effective access level, access matrix, controls, presence, links, invites, and grants.
wp_mem_mcp_register(
	'get-page-sharing',
	array( 59, 60, 61, 62, 353, 355, 357 ),
	'Get page sharing state',
	'Inspect a readable workspace object\'s (page, post, record, or database) effective access level (read, comment, edit, or manage), access flags, header controls, counts, and (when permitted) active editor presence, lock status, share links, invitations, and grants. Never returns raw link or invite secrets; links, invites, and grants are only populated for owners/managers, and presence/lock only for document editors.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the workspace object (page, post, record, or database) to inspect.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] ),
	wp_mem_mcp_sharing_can_callback( 'read' ),
	array(
		'page'         => wp_mem_mcp_object(
			array(
				'id'                => wp_mem_mcp_id( 'Object post ID.' ),
				'postType'          => wp_mem_mcp_string( 'Workspace object post type.', array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' ) ),
				'title'             => wp_mem_mcp_string( 'Object title.' ),
				'status'            => wp_mem_mcp_string( 'WordPress post status.' ),
				'liveEditing'       => array( 'type' => 'boolean', 'description' => 'Whether live collaborative text editing is available for this user.' ),
				'commentsOpen'      => array( 'type' => 'boolean', 'description' => 'Whether comments are open on the object.' ),
				'revision'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Current monotonic collaborative revision number.' ),
				'updatedAt'         => wp_mem_mcp_string( 'ISO-8601 last modified timestamp.' ),
				'updatedBy'         => wp_mem_mcp_string( 'Display name of the last editor.' ),
				'passwordProtected' => array( 'type' => 'boolean', 'description' => 'Whether the object is password protected.' ),
			),
			array( 'id', 'postType', 'title', 'status', 'liveEditing', 'commentsOpen', 'revision', 'updatedAt', 'updatedBy', 'passwordProtected' )
		),
		'level'        => wp_mem_mcp_string( 'Effective access level for the current user.', array( 'none', 'read', 'comment', 'edit', 'manage' ) ),
		'access'       => wp_mem_mcp_sharing_access_schema(),
		'controls'     => wp_mem_mcp_object(
			array(
				'discuss'  => array( 'type' => 'boolean' ),
				'edit'     => array( 'type' => 'boolean' ),
				'manage'   => array( 'type' => 'boolean' ),
				'share'    => array( 'type' => 'boolean' ),
				'presence' => array( 'type' => 'boolean' ),
			),
			array( 'discuss', 'edit', 'manage', 'share', 'presence' )
		),
		'resharing'    => wp_mem_mcp_resharing_summary_schema(),
		'counts'       => wp_mem_mcp_object(
			array(
				'comments'            => array( 'type' => 'integer', 'minimum' => 0 ),
				'openNotes'           => array( 'type' => 'integer', 'minimum' => 0 ),
				'resolvedNotes'       => array( 'type' => 'integer', 'minimum' => 0 ),
				'activeCollaborators' => array( 'type' => 'integer', 'minimum' => 0 ),
			),
			array( 'comments', 'openNotes', 'resolvedNotes', 'activeCollaborators' )
		),
		'presence'     => wp_mem_mcp_list( wp_mem_mcp_sharing_presence_item_schema() ),
		'serverTime'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Server Unix timestamp in seconds when presence was evaluated.' ),
		'lock'         => wp_mem_mcp_sharing_lock_schema(),
		'nativeCollab' => wp_mem_mcp_sharing_native_collab_schema(),
		'links'        => wp_mem_mcp_list( wp_mem_mcp_sharing_link_schema() ),
		'invites'      => wp_mem_mcp_list( wp_mem_mcp_sharing_invite_schema() ),
		'grants'       => wp_mem_mcp_list( wp_mem_mcp_sharing_grant_schema() ),
	)
);

// 2. List pages currently shared with the authenticated user.
wp_mem_mcp_register(
	'list-shared-pages',
	array( 59, 60, 357 ),
	'List pages shared with me',
	'Return workspace pages currently shared with the authenticated user through active page-scoped grants, re-verified for current read access. Returns each page ID, title, and effective grant level.',
	'read',
	array(),
	array(),
	static fn() => wp_mem_mcp_request( 'GET', '/sharing/shared-with-me' ),
	static fn() => is_user_logged_in() && current_user_can( 'read' ),
	array(
		'pages' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Shared page ID.' ),
					'title' => wp_mem_mcp_string( 'Shared page title.' ),
					'level' => wp_mem_mcp_sharing_level_schema( 'Active page-scoped grant level for this user.' ),
				),
				array( 'id', 'title', 'level' )
			)
		),
	)
);

// 3. Create a revocable, permission-aware share link for one page.
wp_mem_mcp_register(
	'create-share-link',
	array( 59, 355 ),
	'Create a page share link',
	'Create a revocable, page-scoped share link with view, comment, or edit access (never grants share authority or site-wide roles). Requesting comment access while WordPress comments are closed on the page fails with 409 wp_mem_comments_closed unless an authorized page owner or site administrator explicitly enables comments (via set-discussion-settings or enableComments=true). Returns the one-time share URL containing the wp_mem_share token along with formatted link metadata; raw secrets are never stored or returned again.',
	'write',
	array(
		'pageId'         => wp_mem_mcp_id( 'ID of the page to share.' ),
		'level'          => wp_mem_mcp_sharing_level_schema( 'Page-scoped access level granted by the link.' ),
		'label'          => array(
			'type'        => 'string',
			'maxLength'   => 120,
			'description' => 'Optional human-readable label for this share link.',
		),
		'expiresInDays'  => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 365,
			'description' => 'Optional expiration in days (0 for no expiration, maximum 365).',
		),
		'enableComments' => array(
			'type'        => 'boolean',
			'description' => 'Optional explicit opt-in for an authorized page owner or site administrator to open closed WordPress comments on this page when issuing a comment link.',
		),
	),
	array( 'pageId', 'level' ),
	'wp_mem_mcp_sharing_create_link',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'link'         => wp_mem_mcp_sharing_link_schema(),
		'url'          => wp_mem_mcp_string( 'One-time workspace share URL containing the wp_mem_share token.' ),
		'links'        => wp_mem_mcp_list( wp_mem_mcp_sharing_link_schema() ),
		'commentsOpen' => array( 'type' => 'boolean', 'description' => 'Whether comments are currently open on the page.' ),
	)
);

// 4. Revoke an existing share link and any grants redeemed from it.
wp_mem_mcp_register(
	'revoke-share-link',
	array( 59, 355 ),
	'Revoke a page share link',
	'Revoke a share link by ID on a page. Immediately revokes any page-scoped grants redeemed through that link, removes revoked editors from active presence, and prevents reuse of the link token. Returns updated links and grants.',
	'delete',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the page owning the share link.' ),
		'linkId' => wp_mem_mcp_sharing_opaque_id_schema( 'Opaque identifier of the share link to revoke (e.g. lnk_...).' ),
	),
	array( 'pageId', 'linkId' ),
	'wp_mem_mcp_sharing_revoke_link',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'revoked' => array( 'type' => 'boolean', 'description' => 'Whether the link was revoked.' ),
		'links'   => wp_mem_mcp_list( wp_mem_mcp_sharing_link_schema() ),
		'grants'  => wp_mem_mcp_list( wp_mem_mcp_sharing_grant_schema() ),
	)
);

// 5. Invite an outside collaborator to a page or database (triggers email alert under #69).
wp_mem_mcp_register(
	'create-page-invite',
	array( 60, 69, 355, 357 ),
	'Invite a collaborator to a page or database',
	'Create a single-object, email-bound collaborator invitation for a supported workspace object (page, post, record, or database) without granting a site-wide role, and dispatch an email alert to the invited address through the workspace mail and redaction path (non-public pages, databases, and password-protected pages redact the preview text). Databases accept view or edit access. On documents, comment invitations require open comments. An owner or site administrator may opt in with enableComments=true. Returns the one-time invite URL containing wp_mem_invite and the updated invitations list.',
	'write',
	array(
		'pageId'         => wp_mem_mcp_id( 'ID of the workspace object (page, post, record, or database) to invite the collaborator to.' ),
		'email'          => array(
			'type'        => 'string',
			'format'      => 'email',
			'minLength'   => 3,
			'maxLength'   => 254,
			'description' => 'Email address strictly bound to this single-page invitation.',
		),
		'level'          => wp_mem_mcp_sharing_level_schema( 'Page-scoped access level granted when accepted.' ),
		'expiresInDays'  => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 90,
			'description' => 'Optional invitation validity in days (default 7, maximum 90).',
		),
		'enableComments' => array(
			'type'        => 'boolean',
			'description' => 'Optional explicit opt-in for an authorized page owner or site administrator to open closed WordPress comments on this page when issuing a comment invitation.',
		),
	),
	array( 'pageId', 'email', 'level' ),
	'wp_mem_mcp_sharing_create_invite',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'invite'       => wp_mem_mcp_sharing_invite_schema(),
		'url'          => wp_mem_mcp_string( 'One-time workspace invitation URL containing the wp_mem_invite token.' ),
		'invites'      => wp_mem_mcp_list( wp_mem_mcp_sharing_invite_schema() ),
		'commentsOpen' => array( 'type' => 'boolean', 'description' => 'Whether comments are currently open on the page.' ),
	)
);

// 6. Revoke a collaborator invitation and any grant redeemed from it.
wp_mem_mcp_register(
	'revoke-page-invite',
	array( 60, 355, 357 ),
	'Revoke a page invitation',
	'Revoke a single-page collaborator invitation by ID. Also revokes any page-scoped grant previously redeemed from that invitation, purges revoked editor presence, and prevents further redemption. Returns updated invitations and grants.',
	'delete',
	array(
		'pageId'   => wp_mem_mcp_id( 'ID of the page owning the invitation.' ),
		'inviteId' => wp_mem_mcp_sharing_opaque_id_schema( 'Opaque identifier of the invitation to revoke (e.g. inv_...).' ),
	),
	array( 'pageId', 'inviteId' ),
	'wp_mem_mcp_sharing_revoke_invite',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'revoked' => array( 'type' => 'boolean', 'description' => 'Whether the invitation was revoked.' ),
		'invites' => wp_mem_mcp_list( wp_mem_mcp_sharing_invite_schema() ),
		'grants'  => wp_mem_mcp_list( wp_mem_mcp_sharing_grant_schema() ),
	)
);

// 6b. Inspect a single page or database invitation's lifecycle and guest onboarding state (#357).
wp_mem_mcp_register(
	'inspect-page-invite',
	array( 357 ),
	'Inspect a page or database invitation',
	'Inspect a scoped invitation by ID on a supported workspace object (page, post, record, or database) for a manager or the authorized sender, returning its object postType, status (pending, accepted, expired, or revoked), recipient email, access level, guest onboarding scope, and whether an active grant exists. Never exposes raw tokens or token hashes.',
	'read',
	array(
		'pageId'   => wp_mem_mcp_id( 'ID of the workspace object (page, post, record, or database) owning the invitation.' ),
		'inviteId' => wp_mem_mcp_sharing_opaque_id_schema( 'Opaque identifier of the invitation to inspect (e.g. inv_...).' ),
	),
	array( 'pageId', 'inviteId' ),
	'wp_mem_mcp_sharing_inspect_invite',
	static function ( array $input ): bool {
		return wp_mem_guest_can_inspect_invite(
			(int) ( $input['pageId'] ?? 0 ),
			get_current_user_id(),
			(string) ( $input['inviteId'] ?? '' )
		);
	},
	array(
		'invite' => wp_mem_mcp_object(
			array(
				'id'             => wp_mem_mcp_string( 'Opaque invitation identifier.' ),
				'pageId'         => wp_mem_mcp_id( 'Workspace object ID bound to this invitation.' ),
				'postType'       => wp_mem_mcp_string( 'Post type of the invited workspace object.', array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' ) ),
				'email'          => wp_mem_mcp_string( 'Bound recipient email address.' ),
				'level'          => wp_mem_mcp_sharing_level_schema( 'Object-scoped access level offered by this invitation.' ),
				'status'         => wp_mem_mcp_string( 'Current invitation lifecycle status.', array( 'pending', 'accepted', 'expired', 'revoked' ) ),
				'invitedBy'      => wp_mem_mcp_string( 'Display name of the inviter.' ),
				'createdAt'      => wp_mem_mcp_string( 'ISO-8601 creation timestamp.' ),
				'expiresAt'      => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'ISO-8601 expiration timestamp, or null if unset.',
				),
				'acceptedBy'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'WordPress user ID that accepted this invitation, or 0.' ),
				'acceptedAt'     => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'ISO-8601 acceptance timestamp, or null if not yet accepted.',
				),
				'revokedAt'      => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'ISO-8601 revocation timestamp, or null if not revoked.',
				),
				'accountScope'   => wp_mem_mcp_string(
					'Recipient onboarding or account scope.',
					array( 'pending', 'new_guest', 'existing_account', 'guest', 'member' )
				),
				'isGuestAccount' => array( 'type' => 'boolean', 'description' => 'Whether the accepting user is a scoped guest account.' ),
				'hasActiveGrant' => array( 'type' => 'boolean', 'description' => 'Whether an active grant currently exists from this invitation.' ),
			),
			array(
				'id',
				'pageId',
				'postType',
				'email',
				'level',
				'status',
				'invitedBy',
				'createdAt',
				'expiresAt',
				'acceptedBy',
				'acceptedAt',
				'revokedAt',
				'accountScope',
				'isGuestAccount',
				'hasActiveGrant',
			)
		),
	)
);

// 7. Directly grant or update object-scoped access for an existing site user.
wp_mem_mcp_register(
	'grant-page-access',
	array( 60, 353, 355 ),
	'Grant page-scoped access to a user',
	'Grant or update page-scoped view, comment, or edit access on a single page for an existing site user identified by userId or email, without changing site roles. Requesting comment access while WordPress comments are closed fails with 409 wp_mem_comments_closed unless an authorized page owner or site administrator explicitly enables comments. Downgrading from edit immediately removes active editor presence. Returns active page grants.',
	'set',
	array(
		'pageId'         => wp_mem_mcp_id( 'ID of the page to share.' ),
		'level'          => wp_mem_mcp_sharing_level_schema( 'Page-scoped access level to grant.' ),
		'userId'         => wp_mem_mcp_id( 'Existing WordPress user ID to grant access to (provide userId or email).' ),
		'email'          => array(
			'type'        => 'string',
			'format'      => 'email',
			'minLength'   => 3,
			'maxLength'   => 254,
			'description' => 'Email address of an existing WordPress user (used if userId is omitted).',
		),
		'enableComments' => array(
			'type'        => 'boolean',
			'description' => 'Optional explicit opt-in for an authorized page owner or site administrator to open closed WordPress comments on this page when granting comment access.',
		),
	),
	array( 'pageId', 'level' ),
	'wp_mem_mcp_sharing_create_grant',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'grants'       => wp_mem_mcp_list( wp_mem_mcp_sharing_grant_schema() ),
		'commentsOpen' => array( 'type' => 'boolean', 'description' => 'Whether comments are currently open on the page.' ),
	)
);

// 8. Change the access level of an existing page-scoped grant.
wp_mem_mcp_register(
	'update-page-grant',
	array( 60, 353, 355 ),
	'Update a page access grant',
	'Change the page-scoped access level (view, comment, or edit) of an existing active grant on a page. Requesting comment access while comments are closed fails with 409 wp_mem_comments_closed unless an authorized page owner or site administrator explicitly enables comments. Downgrading from edit removes the user from active presence immediately. Returns active page grants.',
	'set',
	array(
		'pageId'         => wp_mem_mcp_id( 'ID of the page owning the grant.' ),
		'grantId'        => wp_mem_mcp_sharing_opaque_id_schema( 'Opaque identifier of the grant to update (e.g. grt_...).' ),
		'level'          => wp_mem_mcp_sharing_level_schema( 'New page-scoped access level.' ),
		'enableComments' => array(
			'type'        => 'boolean',
			'description' => 'Optional explicit opt-in for an authorized page owner or site administrator to open closed WordPress comments on this page when setting comment access.',
		),
	),
	array( 'pageId', 'grantId', 'level' ),
	'wp_mem_mcp_sharing_update_grant',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'grants'       => wp_mem_mcp_list( wp_mem_mcp_sharing_grant_schema() ),
		'commentsOpen' => array( 'type' => 'boolean', 'description' => 'Whether comments are currently open on the page.' ),
	)
);

// 9. Revoke an existing page-scoped grant.
wp_mem_mcp_register(
	'revoke-page-grant',
	array( 60, 353, 355 ),
	'Revoke a page access grant',
	'Revoke an active page-scoped grant by ID, removing the user\'s access to this page, updating their shared-with-me index, and clearing their live presence if they lose edit rights. Returns updated active grants.',
	'delete',
	array(
		'pageId'  => wp_mem_mcp_id( 'ID of the page owning the grant.' ),
		'grantId' => wp_mem_mcp_sharing_opaque_id_schema( 'Opaque identifier of the grant to revoke (e.g. grt_...).' ),
	),
	array( 'pageId', 'grantId' ),
	'wp_mem_mcp_sharing_revoke_grant',
	wp_mem_mcp_sharing_can_callback( 'share' ),
	array(
		'revoked' => array( 'type' => 'boolean', 'description' => 'Whether the grant was revoked.' ),
		'grants'  => wp_mem_mcp_list( wp_mem_mcp_sharing_grant_schema() ),
	)
);

// 10. Redeem a share link or email-bound collaborator invitation token.
wp_mem_mcp_register(
	'redeem-share-token',
	array( 59, 60, 357 ),
	'Redeem a share link or invitation token',
	'Redeem an opaque share link token (type "link", requires pageId) or email-bound collaborator invitation token (type "invite") across supported workspace objects (pages, posts, records, and databases) for the currently authenticated user. Fails closed on revoked, expired, mismatched-email, or wrong-object tokens without granting site-wide roles. Returns the granted pageId, object postType, level, and effective access flags.',
	'set',
	array(
		'type'   => wp_mem_mcp_string( 'Token type to redeem.', array( 'link', 'invite' ) ),
		'token'  => array(
			'type'        => 'string',
			'minLength'   => 16,
			'maxLength'   => 256,
			'description' => 'Raw opaque token extracted from the wp_mem_share or wp_mem_invite URL parameter.',
		),
		'pageId' => wp_mem_mcp_id( 'Target workspace object ID. Required for share links; optional for invitations.' ),
	),
	array( 'type', 'token' ),
	'wp_mem_mcp_sharing_redeem',
	static fn() => is_user_logged_in() && current_user_can( 'read' ),
	array(
		'redeemed' => array( 'type' => 'boolean', 'description' => 'Whether the token was redeemed for the current user.' ),
		'pageId'   => wp_mem_mcp_id( 'ID of the workspace object access was granted to.' ),
		'postType' => wp_mem_mcp_string( 'Post type of the granted workspace object.', array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' ) ),
		'level'    => wp_mem_mcp_sharing_level_schema( 'Granted object-scoped access level.' ),
		'access'   => wp_mem_mcp_sharing_access_schema(),
	)
);

// 11. Read the current live collaborative text snapshot for a page.
wp_mem_mcp_register(
	'get-live-session',
	array( 61 ),
	'Read live collaborative editing snapshot',
	'Read the current live collaborative snapshot of an editable page, returning the SHA-256 content version, revision number, editable structured blocks (paragraphs, headings, list items, checklists, quotes, callouts, toggles, and code with inline formatting preserved), explanations for any unsupported blocks, active editor participants, post lock state, and native WordPress collaboration status.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the editable page to read.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] . '/live' ),
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	wp_mem_mcp_sharing_live_output_properties()
);

// 12. Apply versioned, idempotent plain-text block changes in a live session.
wp_mem_mcp_register(
	'apply-live-edits',
	array( 61 ),
	'Apply versioned live text edits',
	'Apply targeted text updates to structured editable blocks (paragraphs, headings, list items, checklists, quotes, callouts, toggles, and code) in a live collaborative session while preserving existing inline formatting and leaving unsupported blocks untouched. Uses live locking, replay deduplication, and conflict semantics: returns accepted=false with the refreshed snapshot on stale version, accepted=true without duplicating edits on retried operation keys, 409 on stale block IDs, and 503 if another write holds the lock.',
	'write',
	array(
		'pageId'    => wp_mem_mcp_id( 'ID of the editable page to update.' ),
		'version'   => array(
			'type'        => 'string',
			'pattern'     => '^[a-f0-9]{64}$',
			'minLength'   => 64,
			'maxLength'   => 64,
			'description' => 'SHA-256 content version from get-live-session or a prior apply-live-edits response.',
		),
		'operation' => array(
			'type'        => 'string',
			'pattern'     => '^[a-zA-Z0-9_-]{12,100}$',
			'minLength'   => 12,
			'maxLength'   => 100,
			'description' => 'Unique idempotency key for this edit operation (12-100 chars: letters, digits, underscore, hyphen).',
		),
		'changes'   => array(
			'type'                 => 'object',
			'minProperties'        => 1,
			'additionalProperties' => array(
				'type'      => 'string',
				'maxLength' => 100000,
			),
			'description'          => 'Map of editable block or item IDs (from get-live-session) to their updated plain text.',
		),
	),
	array( 'pageId', 'version', 'operation', 'changes' ),
	'wp_mem_mcp_sharing_apply_live_edits',
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	wp_mem_mcp_sharing_live_output_properties()
);

// 13. Read active editor presence roster for a page.
wp_mem_mcp_register(
	'get-page-presence',
	array( 62 ),
	'Get active editor presence',
	'Read the active live editor presence roster, current revision, post lock state, and native collaboration info for an editable page. Automatically prunes expired sessions and users who have lost edit access. Restricted to authorized page editors.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the editable page to inspect presence for.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] . '/presence' ),
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	array(
		'pageId'       => wp_mem_mcp_id( 'Page post ID.' ),
		'participants' => wp_mem_mcp_list( wp_mem_mcp_sharing_presence_item_schema() ),
		'serverTime'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Server Unix timestamp in seconds when presence was evaluated.' ),
		'revision'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Current collaborative revision number.' ),
		'updatedAt'    => wp_mem_mcp_string( 'ISO-8601 last modified timestamp.' ),
		'lock'         => wp_mem_mcp_sharing_lock_schema(),
		'nativeCollab' => wp_mem_mcp_sharing_native_collab_schema(),
	)
);

// 14. Send an editor presence heartbeat with bounded session and cursor metadata.
wp_mem_mcp_register(
	'heartbeat-page-presence',
	array( 62 ),
	'Send editor presence heartbeat',
	'Register or refresh the authenticated editor\'s live presence session and optional block/selection cursor on an editable page. Identity is strictly bound to the current user, session expiry rules apply, and reusing another editor\'s sessionId is denied. Returns the assigned sessionId and active roster.',
	'write',
	array(
		'pageId'     => wp_mem_mcp_id( 'ID of the editable page to join or refresh presence on.' ),
		'sessionId'  => wp_mem_mcp_sharing_opaque_id_schema( 'Optional presence session ID owned by the current user; generated automatically when omitted.' ),
		'blockId'    => array(
			'type'        => 'string',
			'maxLength'   => 100,
			'description' => 'Optional focused block identifier.',
		),
		'blockLabel' => array(
			'type'        => 'string',
			'maxLength'   => 120,
			'description' => 'Optional short label for the focused block.',
		),
		'mode'       => wp_mem_mcp_string( 'Current editor activity mode (defaults to viewing).', array( 'viewing', 'editing' ) ),
		'selection'  => wp_mem_mcp_object(
			array(
				'start' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000000, 'description' => 'Selection start character offset.' ),
				'end'   => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000000, 'description' => 'Selection end character offset (>= start).' ),
			),
			array( 'start', 'end' )
		),
	),
	array( 'pageId' ),
	'wp_mem_mcp_sharing_heartbeat_presence',
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	array(
		'pageId'       => wp_mem_mcp_id( 'Page post ID.' ),
		'sessionId'    => wp_mem_mcp_string( 'Assigned or refreshed presence session identifier.' ),
		'participants' => wp_mem_mcp_list( wp_mem_mcp_sharing_presence_item_schema() ),
		'serverTime'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Server Unix timestamp in seconds when presence was evaluated.' ),
		'revision'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Current collaborative revision number.' ),
		'updatedAt'    => wp_mem_mcp_string( 'ISO-8601 last modified timestamp.' ),
		'lock'         => wp_mem_mcp_sharing_lock_schema(),
		'nativeCollab' => wp_mem_mcp_sharing_native_collab_schema(),
	)
);

// 15. Leave an active editor presence session on a page.
wp_mem_mcp_register(
	'leave-page-presence',
	array( 62 ),
	'Leave editor presence session',
	'Remove one specific presence session (when sessionId is provided) or all active presence sessions for the authenticated editor on an editable page. Cannot remove another editor\'s session.',
	'set',
	array(
		'pageId'    => wp_mem_mcp_id( 'ID of the editable page to leave presence on.' ),
		'sessionId' => wp_mem_mcp_sharing_opaque_id_schema( 'Optional presence session ID owned by the current user to remove.' ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_sharing_leave_presence',
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	array(
		'left' => array( 'type' => 'boolean', 'description' => 'Whether the leave request completed.' ),
	)
);

// 16. Read the authoritative collaborative revision sync snapshot for a page.
wp_mem_mcp_register(
	'get-page-sync',
	array( 61 ),
	'Get collaborative revision sync snapshot',
	'Read the authoritative server revision number, title, raw content, and update metadata for an editable page prior to revision-checked saving.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'ID of the editable page to inspect.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] . '/sync' ),
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	array(
		'pageId'       => wp_mem_mcp_id( 'Page post ID.' ),
		'revision'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Authoritative server revision number.' ),
		'title'        => wp_mem_mcp_string( 'Current page title.' ),
		'content'      => wp_mem_mcp_string( 'Current raw page content.' ),
		'updatedAt'    => wp_mem_mcp_string( 'ISO-8601 last modified timestamp.' ),
		'updatedBy'    => wp_mem_mcp_string( 'Display name of the last editor.' ),
		'nativeCollab' => wp_mem_mcp_sharing_native_collab_schema(),
	)
);

// 17. Save a revision-checked collaborative page update with conflict detection.
wp_mem_mcp_register(
	'save-page-sync',
	array( 61 ),
	'Save revision-checked page update',
	'Save updated title and/or content to an editable page while checking baseRevision against the server revision. Returns 409 wp_mem_revision_conflict with the latest server snapshot when stale unless force is explicitly set to true; applies KSES filtering for users without unfiltered_html.',
	'write',
	array(
		'pageId'       => wp_mem_mcp_id( 'ID of the editable page to save.' ),
		'baseRevision' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => 'Server revision number from get-page-sync that this edit is based on.',
		),
		'title'        => array(
			'type'        => 'string',
			'maxLength'   => 1000,
			'description' => 'Optional updated page title.',
		),
		'content'      => array(
			'type'        => 'string',
			'maxLength'   => 1000000,
			'description' => 'Optional updated page content.',
		),
		'force'        => array(
			'type'        => 'boolean',
			'description' => 'Set true only to explicitly overwrite a newer server revision after reviewing a 409 conflict.',
		),
	),
	array( 'pageId', 'baseRevision' ),
	'wp_mem_mcp_sharing_save_sync',
	static fn( array $input ) => isset( $input['pageId'] )
		&& (bool) wp_mem_sharing_get_valid_page( (int) $input['pageId'] )
		&& wp_mem_sharing_can( (int) $input['pageId'], 'edit', get_current_user_id() ),
	array(
		'status'    => wp_mem_mcp_string( 'Save outcome status.', array( 'saved', 'noop' ) ),
		'revision'  => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Resulting server revision number.' ),
		'updatedAt' => wp_mem_mcp_string( 'ISO-8601 modified timestamp when saved.' ),
	)
);
