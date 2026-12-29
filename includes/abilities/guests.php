<?php
/**
 * WordPress.com MCP abilities for reviewing and revoking guest access.
 *
 * Uses the same underlying REST routes, existing per-page grant/invite meta,
 * and per-page wp_mem_guests_can_manage_page() checks as the UI.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schema for one guest access inventory entry (never includes invitation secrets).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_guests_item_schema(): array {
	return wp_mem_mcp_object(
		array(
			'entryId'     => wp_mem_mcp_string( 'Stable inventory entry identifier.' ),
			'recordKind'  => wp_mem_mcp_string( 'Underlying record kind.', array( 'grant', 'invite' ) ),
			'recordId'    => wp_mem_mcp_string( 'Opaque grant or invitation identifier.' ),
			'pageId'      => wp_mem_mcp_id( 'Workspace object post ID (page, post, record, or database).' ),
			'pageTitle'   => wp_mem_mcp_string( 'Workspace object title.' ),
			'pageType'    => wp_mem_mcp_string( 'WordPress post type.', array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' ) ),
			'guestKey'    => wp_mem_mcp_string( 'Canonical guest identifier (user:<id> or email:<address>).' ),
			'userId'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'WordPress user ID when an account exists, or 0.' ),
			'guestName'   => wp_mem_mcp_string( 'Guest display name or invited email.' ),
			'guestEmail'  => wp_mem_mcp_string( 'Guest email address.' ),
			'level'       => wp_mem_mcp_string( 'Page-scoped access level.', array( 'view', 'comment', 'edit' ) ),
			'source'      => wp_mem_mcp_string( 'Origin of the access record.', array( 'invite', 'direct', 'link' ) ),
			'state'       => wp_mem_mcp_string( 'Normalized access lifecycle state.', array( 'active', 'pending', 'ended' ) ),
			'stateReason' => wp_mem_mcp_string( 'Detailed lifecycle reason.', array( 'active', 'pending', 'revoked', 'expired' ) ),
			'createdAt'   => wp_mem_mcp_string( 'ISO-8601 creation or grant timestamp.' ),
			'expiresAt'   => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'ISO-8601 expiration timestamp, or null if unset.',
			),
			'endedAt'     => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'ISO-8601 revocation or expiry timestamp when ended, or null.',
			),
			'revocable'   => array( 'type' => 'boolean', 'description' => 'Whether this record can currently be revoked.' ),
		),
		array(
			'entryId',
			'recordKind',
			'recordId',
			'pageId',
			'pageTitle',
			'pageType',
			'guestKey',
			'userId',
			'guestName',
			'guestEmail',
			'level',
			'source',
			'state',
			'stateReason',
			'createdAt',
			'expiresAt',
			'endedAt',
			'revocable',
		)
	);
}

/**
 * Schema for a grouped guest summary entry.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_guests_summary_schema(): array {
	return wp_mem_mcp_object(
		array(
			'guestKey'       => wp_mem_mcp_string( 'Canonical guest identifier.' ),
			'userId'         => array( 'type' => 'integer', 'minimum' => 0 ),
			'name'           => wp_mem_mcp_string( 'Guest display name or email.' ),
			'email'          => wp_mem_mcp_string( 'Guest email address.' ),
			'accountScope'   => wp_mem_mcp_string( 'Distinguishes scoped guest accounts from site members and pending invitees.', array( 'guest', 'member', 'invited' ) ),
			'isGuestAccount' => array( 'type' => 'boolean', 'description' => 'True only for least-privilege scoped guest accounts.' ),
			'status'         => wp_mem_mcp_string( 'Overall guest state.', array( 'active', 'pending', 'ended' ) ),
			'activeCount'    => array( 'type' => 'integer', 'minimum' => 0 ),
			'pendingCount'   => array( 'type' => 'integer', 'minimum' => 0 ),
			'endedCount'     => array( 'type' => 'integer', 'minimum' => 0 ),
			'revocableCount' => array( 'type' => 'integer', 'minimum' => 0 ),
			'pageCount'      => array( 'type' => 'integer', 'minimum' => 0 ),
			'highestLevel'   => wp_mem_mcp_string( 'Highest active or pending level, or empty when ended.', array( '', 'view', 'comment', 'edit' ) ),
			'sources'        => wp_mem_mcp_list( wp_mem_mcp_string( 'Access source.', array( 'invite', 'direct', 'link' ) ) ),
			'pages'          => wp_mem_mcp_list(
				wp_mem_mcp_object(
					array(
						'pageId'      => wp_mem_mcp_id( 'Workspace object ID.' ),
						'pageTitle'   => wp_mem_mcp_string( 'Workspace object title.' ),
						'pageType'    => wp_mem_mcp_string( 'WordPress post type.', array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' ) ),
						'level'       => wp_mem_mcp_string( 'Highest level on this object.', array( 'view', 'comment', 'edit' ) ),
						'state'       => wp_mem_mcp_string( 'Best state on this object.', array( 'active', 'pending', 'ended' ) ),
						'recordCount' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					array( 'pageId', 'pageTitle', 'pageType', 'level', 'state', 'recordCount' )
				)
			),
		),
		array(
			'guestKey',
			'userId',
			'name',
			'email',
			'accountScope',
			'isGuestAccount',
			'status',
			'activeCount',
			'pendingCount',
			'endedCount',
			'revocableCount',
			'pageCount',
			'highestLevel',
			'sources',
			'pages',
		)
	);
}

/**
 * Execute GET /wp-mem/v1/guests with allowlisted filter and pagination parameters.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_guests_list( array $input ): array|WP_Error {
	$params = array();
	if ( isset( $input['state'] ) ) {
		$params['state'] = (string) $input['state'];
	}
	if ( isset( $input['guest'] ) ) {
		$params['guest'] = (string) $input['guest'];
	}
	if ( isset( $input['pageId'] ) ) {
		$params['page_id'] = (int) $input['pageId'];
	}
	if ( isset( $input['source'] ) ) {
		$params['source'] = (string) $input['source'];
	}
	if ( isset( $input['page'] ) ) {
		$params['page'] = (int) $input['page'];
	}
	if ( isset( $input['perPage'] ) ) {
		$params['per_page'] = (int) $input['perPage'];
	}
	return wp_mem_mcp_request( 'GET', '/guests', $params );
}

/**
 * Execute POST /wp-mem/v1/guests/revoke for one grant or invitation on one page.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_guests_revoke_item( array $input ): array|WP_Error {
	$record_id = (string) ( $input['recordId'] ?? '' );
	if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $record_id ) ) {
		return new WP_Error( 'wp_mem_invalid_id', __( 'Invalid identifier for recordId.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	return wp_mem_mcp_request(
		'POST',
		'/guests/revoke',
		array(
			'page_id'     => (int) $input['pageId'],
			'record_kind' => (string) $input['recordKind'],
			'record_id'   => $record_id,
		)
	);
}

/**
 * Execute POST /wp-mem/v1/guests/revoke-all for a guest across all manageable pages.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_guests_revoke_all_access( array $input ): array|WP_Error {
	$guest_key = isset( $input['guestKey'] ) ? trim( (string) $input['guestKey'] ) : '';
	$user_id   = isset( $input['userId'] ) ? (int) $input['userId'] : 0;
	$email     = isset( $input['email'] ) ? trim( (string) $input['email'] ) : '';

	if ( '' === $guest_key && $user_id <= 0 && '' === $email ) {
		return new WP_Error(
			'wp_mem_missing_target',
			__( 'Provide guestKey, userId, or email to revoke remaining guest access.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$body = array();
	if ( '' !== $guest_key ) {
		$body['guest_key'] = $guest_key;
	}
	if ( $user_id > 0 ) {
		$body['user_id'] = $user_id;
	}
	if ( '' !== $email ) {
		$body['email'] = $email;
	}

	return wp_mem_mcp_request( 'POST', '/guests/revoke-all', $body );
}

// Review guest access inventory across all supported workspace objects the caller can manage.
wp_mem_mcp_register(
	'list-guest-access',
	array( 358 ),
	'List guest access inventory',
	'Review pending invitations, active scoped grants, and ended (revoked or expired) guest access across all supported workspace object types (pages, posts, database records, and databases) the caller is authorized to manage. Distinguishes scoped guest accounts from site members and supports state, source, pageId, guest search, and pagination without exposing invitation secrets.',
	'read',
	array(
		'state'   => wp_mem_mcp_string( 'Filter by lifecycle state (default all).', array( 'all', 'active', 'pending', 'ended', 'open' ) ),
		'guest'   => array(
			'type'        => 'string',
			'maxLength'   => 254,
			'description' => 'Optional guestKey, email, user ID, or name search filter.',
		),
		'pageId'  => wp_mem_mcp_id( 'Optional document ID to inspect (must be manageable by the caller).' ),
		'source'  => wp_mem_mcp_string( 'Optional access source filter.', array( 'invite', 'direct', 'link' ) ),
		'page'    => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'One-based page number for paginated items.' ),
		'perPage' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Items per page (1-100, default 25).' ),
	),
	array(),
	'wp_mem_mcp_guests_list',
	static function ( array $input ): bool {
		if ( ! function_exists( 'wp_mem_guests_caller_can_manage_any' ) || ! wp_mem_guests_caller_can_manage_any() ) {
			return false;
		}
		if ( isset( $input['pageId'] ) && (int) $input['pageId'] > 0 ) {
			return wp_mem_guests_can_manage_page( (int) $input['pageId'], get_current_user_id() );
		}
		return true;
	},
	array(
		'items'      => wp_mem_mcp_list( wp_mem_mcp_guests_item_schema() ),
		'guests'     => wp_mem_mcp_list( wp_mem_mcp_guests_summary_schema() ),
		'counts'     => wp_mem_mcp_object(
			array(
				'total'   => array( 'type' => 'integer', 'minimum' => 0 ),
				'active'  => array( 'type' => 'integer', 'minimum' => 0 ),
				'pending' => array( 'type' => 'integer', 'minimum' => 0 ),
				'ended'   => array( 'type' => 'integer', 'minimum' => 0 ),
				'guests'  => array( 'type' => 'integer', 'minimum' => 0 ),
			),
			array( 'total', 'active', 'pending', 'ended', 'guests' )
		),
		'pagination' => wp_mem_mcp_object(
			array(
				'page'       => array( 'type' => 'integer', 'minimum' => 1 ),
				'perPage'    => array( 'type' => 'integer', 'minimum' => 1 ),
				'totalItems' => array( 'type' => 'integer', 'minimum' => 0 ),
				'totalPages' => array( 'type' => 'integer', 'minimum' => 1 ),
				'hasMore'    => array( 'type' => 'boolean' ),
			),
			array( 'page', 'perPage', 'totalItems', 'totalPages', 'hasMore' )
		),
	)
);

// Scoped revocation of one pending invitation or one active grant on a single manageable object.
wp_mem_mcp_register(
	'revoke-guest-item',
	array( 358 ),
	'Revoke a single guest grant or invite',
	'Revoke one pending invitation or one active scoped grant on a specific manageable workspace object (page, post, record, or database). Invalidates invite tokens and updates the guest shared index and live presence immediately while preserving the WordPress account, unrelated guests, and independent grants. Idempotent on already-ended records.',
	'delete',
	array(
		'pageId'     => wp_mem_mcp_id( 'ID of the manageable document owning the grant or invitation.' ),
		'recordKind' => wp_mem_mcp_string( 'Record type to revoke.', array( 'grant', 'invite' ) ),
		'recordId'   => array(
			'type'        => 'string',
			'pattern'     => '^[a-zA-Z0-9_-]{1,64}$',
			'minLength'   => 1,
			'maxLength'   => 64,
			'description' => 'Opaque grant or invitation identifier (e.g. grt_... or inv_...).',
		),
	),
	array( 'pageId', 'recordKind', 'recordId' ),
	'wp_mem_mcp_guests_revoke_item',
	static function ( array $input ): bool {
		$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
		if ( $page_id <= 0 || ! function_exists( 'wp_mem_guests_caller_can_manage_any' ) || ! wp_mem_guests_caller_can_manage_any() ) {
			return false;
		}
		return wp_mem_guests_can_manage_page( $page_id, get_current_user_id() );
	},
	array(
		'revoked'            => array( 'type' => 'boolean', 'description' => 'True if the record transitioned to revoked in this call.' ),
		'alreadyEnded'       => array( 'type' => 'boolean', 'description' => 'True when the record had already been revoked or expired.' ),
		'pageId'             => wp_mem_mcp_id( 'Affected document ID.' ),
		'recordKind'         => wp_mem_mcp_string( 'Revoked record kind.', array( 'grant', 'invite' ) ),
		'recordId'           => wp_mem_mcp_string( 'Revoked record identifier.' ),
		'state'              => wp_mem_mcp_string( 'Resulting record state.', array( 'ended' ) ),
		'stateReason'        => wp_mem_mcp_string( 'Resulting state reason.', array( 'revoked', 'expired' ) ),
		'retainedPageAccess' => array( 'type' => 'boolean', 'description' => 'Whether the guest still holds another independent active grant on this page.' ),
		'accountPreserved'   => array( 'type' => 'boolean', 'description' => 'Always true; revocation never deletes the WordPress account.' ),
	)
);

// Bulk removal of all remaining guest access across every supported object the caller can manage.
wp_mem_mcp_register(
	'revoke-guest-access',
	array( 358 ),
	'Remove all remaining guest access',
	'Revoke all remaining pending invitations and active scoped grants for a guest across all supported workspace object types (pages, posts, database records, and databases) the caller is authorized to manage, then verify removal against the same permission-checked inventory. Reports any remaining access instead of confirming complete removal, preserves the WordPress user account, leaves unrelated guests and unmanageable objects untouched, and behaves idempotently on stale retries.',
	'delete',
	array(
		'guestKey' => array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 260,
			'description' => 'Canonical guestKey from list-guest-access (user:<id> or email:<address>).',
		),
		'userId'   => wp_mem_mcp_id( 'WordPress user ID of the guest.' ),
		'email'    => array(
			'type'        => 'string',
			'format'      => 'email',
			'minLength'   => 3,
			'maxLength'   => 254,
			'description' => 'Email address of the guest.',
		),
	),
	array(),
	'wp_mem_mcp_guests_revoke_all_access',
	static fn(): bool => function_exists( 'wp_mem_guests_caller_can_manage_any' ) && wp_mem_guests_caller_can_manage_any(),
	array(
		'complete'         => array( 'type' => 'boolean', 'description' => 'True only when every manageable affected object saved without error and verification confirmed zero remaining open access.' ),
		'partial'          => array( 'type' => 'boolean', 'description' => 'True when some objects revoked and others failed or still have remaining access.' ),
		'alreadyEnded'     => array( 'type' => 'boolean', 'description' => 'True when all matching manageable records were already ended.' ),
		'revokedCount'     => array( 'type' => 'integer', 'minimum' => 0 ),
		'revokedGrants'    => array( 'type' => 'integer', 'minimum' => 0 ),
		'revokedInvites'   => array( 'type' => 'integer', 'minimum' => 0 ),
		'revokedPages'     => wp_mem_mcp_list( wp_mem_mcp_id( 'Affected workspace object ID.' ) ),
		'failedPages'      => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'pageId'  => wp_mem_mcp_id( 'Failed workspace object ID.' ),
					'code'    => wp_mem_mcp_string( 'Error code.' ),
					'message' => wp_mem_mcp_string( 'Error message.' ),
				),
				array( 'pageId', 'code', 'message' )
			)
		),
		'remainingCount'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Count of open manageable records still remaining for this guest after verification.' ),
		'remainingPages'   => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'pageId'      => wp_mem_mcp_id( 'Workspace object ID with remaining open access.' ),
					'pageTitle'   => wp_mem_mcp_string( 'Workspace object title.' ),
					'pageType'    => wp_mem_mcp_string( 'WordPress post type.', array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' ) ),
					'recordCount' => array( 'type' => 'integer', 'minimum' => 1 ),
				),
				array( 'pageId', 'pageTitle', 'pageType', 'recordCount' )
			)
		),
		'accountPreserved' => array( 'type' => 'boolean', 'description' => 'Always true; revocation never deletes the WordPress account.' ),
	)
);
