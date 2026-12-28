<?php
/**
 * WordPress.com MCP abilities for recoverable workspace snapshots and operator restore (#360).
 *
 * Distinct from portable owner exports (#361). Every operation requires administrator
 * permissions (manage_options) and uses the same underlying /wp-mem/v1/backup/* routes
 * and validation checks as the workspace UI.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema for non-negative integer counts.
 */
function wp_mem_mcp_backup_count_schema( string $description ): array {
	return array(
		'type'        => 'integer',
		'minimum'     => 0,
		'description' => $description,
	);
}

/**
 * Shared JSON Schema for workspace counts object.
 */
function wp_mem_mcp_backup_counts_schema(): array {
	return wp_mem_mcp_object(
		array(
			'pages'       => wp_mem_mcp_backup_count_schema( 'Workspace pages.' ),
			'posts'       => wp_mem_mcp_backup_count_schema( 'Workspace posts.' ),
			'databases'   => wp_mem_mcp_backup_count_schema( 'Workspace databases.' ),
			'records'     => wp_mem_mcp_backup_count_schema( 'Database records.' ),
			'attachments' => wp_mem_mcp_backup_count_schema( 'Media attachments.' ),
			'comments'    => wp_mem_mcp_backup_count_schema( 'Comments and discussions.' ),
			'grants'      => wp_mem_mcp_backup_count_schema( 'Object sharing grants across pages, posts, databases and records.' ),
			'settings'    => wp_mem_mcp_backup_count_schema( 'Workspace settings entries.' ),
		)
	);
}

/**
 * Shared permission callback requiring a signed-in workspace administrator.
 */
function wp_mem_mcp_backup_can_manage( array $input = array() ): bool {
	return function_exists( 'wp_mem_backup_can_manage' ) && wp_mem_backup_can_manage();
}

/**
 * 1. wp-mem/get-backup-status
 */
wp_mem_mcp_register(
	'get-backup-status',
	array( 360 ),
	__( 'Get workspace backup status', 'wp-mem' ),
	__( 'Inspect recoverable snapshot scope, excluded secrets, host prerequisites, size limits, stored private snapshots and last restore report. Administrator only.', 'wp-mem' ),
	'read',
	array(),
	array(),
	static function () {
		return wp_mem_mcp_request( 'GET', '/backup/status' );
	},
	'wp_mem_mcp_backup_can_manage',
	array(
		'format'           => wp_mem_mcp_string( 'Snapshot archive format identifier.' ),
		'schemaVersion'    => wp_mem_mcp_id( 'Supported snapshot schema version.' ),
		'pluginVersion'    => wp_mem_mcp_string( 'Installed wp-mem version.' ),
		'scope'            => array( 'type' => 'object', 'description' => 'Included scope, excluded secrets and host-level prerequisites.' ),
		'limits'           => array( 'type' => 'object', 'description' => 'Archive size and entry count limits.' ),
		'currentCounts'    => wp_mem_mcp_backup_counts_schema(),
		'snapshots'        => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'lastRestore'      => array( 'type' => array( 'object', 'null' ) ),
		'storageProtected' => array( 'type' => 'boolean', 'description' => 'True when private snapshot storage is outside the webroot.' ),
	)
);

/**
 * 2. wp-mem/create-workspace-backup
 */
wp_mem_mcp_register(
	'create-workspace-backup',
	array( 360 ),
	__( 'Create workspace backup snapshot', 'wp-mem' ),
	__( 'Create a versioned, SHA-256 integrity-checked recoverable workspace snapshot covering pages, hierarchy, databases, views, records, media bytes, comments, access rules and supported settings. Excludes authentication secrets and stores archives privately outside the webroot. Administrator only.', 'wp-mem' ),
	'write',
	array(
		'label'                => wp_mem_mcp_string( 'Optional operator label for this snapshot (max 120 characters).' ),
		'storePrivate'         => array(
			'type'        => 'boolean',
			'description' => 'Keep the archive in private server storage outside the webroot (default true).',
		),
		'includeArchiveBase64' => array(
			'type'        => 'boolean',
			'description' => 'Include the base64-encoded ZIP archive bytes in the response for off-site transfer or clean-target restore (default false).',
		),
	),
	array(),
	static function ( array $input ) {
		$params = array();
		if ( isset( $input['label'] ) ) {
			$params['label'] = (string) $input['label'];
		}
		if ( array_key_exists( 'storePrivate', $input ) ) {
			$params['storePrivate'] = (bool) $input['storePrivate'];
		}
		if ( array_key_exists( 'includeArchiveBase64', $input ) ) {
			$params['includeArchiveBase64'] = (bool) $input['includeArchiveBase64'];
		}
		return wp_mem_mcp_request( 'POST', '/backup/create', $params );
	},
	'wp_mem_mcp_backup_can_manage',
	array(
		'snapshotId'       => wp_mem_mcp_string( 'Unique snapshot identifier.' ),
		'filename'         => wp_mem_mcp_string( 'Suggested ZIP filename.' ),
		'label'            => wp_mem_mcp_string( 'Operator label.' ),
		'format'           => wp_mem_mcp_string( 'Snapshot archive format identifier.' ),
		'schemaVersion'    => wp_mem_mcp_id( 'Snapshot schema version.' ),
		'createdAt'        => wp_mem_mcp_string( 'UTC ISO-8601 creation timestamp.' ),
		'bytes'            => wp_mem_mcp_backup_count_schema( 'Compressed archive size in bytes.' ),
		'sha256'           => wp_mem_mcp_string( 'SHA-256 digest of the ZIP archive.' ),
		'entriesDigest'    => wp_mem_mcp_string( 'SHA-256 digest of the canonical entry checksum table.' ),
		'counts'           => wp_mem_mcp_backup_counts_schema(),
		'scope'            => array( 'type' => 'object' ),
		'omitted'          => array( 'type' => 'object', 'description' => 'Counts of intentionally omitted secrets, tokens or unreadable media excluded from the snapshot.' ),
		'excludedSecrets'  => wp_mem_mcp_list( wp_mem_mcp_string() ),
		'warnings'         => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'storedPrivate'    => array( 'type' => 'boolean' ),
		'storageProtected' => array( 'type' => 'boolean' ),
		'mimeType'         => wp_mem_mcp_string( 'application/zip when archiveBase64 is included.' ),
		'archiveBase64'    => wp_mem_mcp_string( 'Base64-encoded ZIP bytes when includeArchiveBase64 is true.' ),
	)
);

$wp_mem_backup_upload_warning = function_exists( 'wp_mem_media_upload_warning' ) ? wp_mem_media_upload_warning() : '';

/**
 * 3. wp-mem/validate-workspace-backup
 *
 * Uses mode='set' (POST, non-destructive, idempotent) so base64 archive payloads
 * never travel in GET query strings.
 */
wp_mem_mcp_register(
	'validate-workspace-backup',
	array( 360 ),
	__( 'Validate workspace backup snapshot', 'wp-mem' ),
	trim(
		__( 'Validate a workspace snapshot archive (schema version, safe paths, entry SHA-256 checksums, media bytes, user resolution and duplicate impact) without writing to WordPress. Returns a confirmationToken required by restore-workspace-backup. Administrator only.', 'wp-mem' )
		. ( '' !== $wp_mem_backup_upload_warning
			? ' ' . $wp_mem_backup_upload_warning . ' ' . __( 'Attachments explicitly marked private in the snapshot still require protected storage and fail closed unless WP_MEM_PRIVATE_MEDIA_DIR is configured.', 'wp-mem' )
			: '' )
	),
	'set',
	array(
		'snapshotId'        => wp_mem_mcp_string( 'Stored private snapshot ID to validate (mutually exclusive with archiveBase64).' ),
		'archiveBase64'     => wp_mem_mcp_string( 'Base64-encoded snapshot ZIP archive bytes (mutually exclusive with snapshotId).' ),
		'duplicateHandling' => wp_mem_mcp_string(
			'How to handle items previously restored from the same snapshot.',
			array( 'skip', 'update', 'duplicate' )
		),
	),
	array(),
	static function ( array $input ) {
		$params = array();
		if ( isset( $input['snapshotId'] ) && '' !== (string) $input['snapshotId'] ) {
			$params['snapshotId'] = (string) $input['snapshotId'];
		}
		if ( isset( $input['archiveBase64'] ) && '' !== (string) $input['archiveBase64'] ) {
			$params['archiveBase64'] = (string) $input['archiveBase64'];
		}
		if ( isset( $input['duplicateHandling'] ) ) {
			$params['duplicateHandling'] = (string) $input['duplicateHandling'];
		}
		return wp_mem_mcp_request( 'POST', '/backup/validate', $params );
	},
	'wp_mem_mcp_backup_can_manage',
	array(
		'valid'                  => array( 'type' => 'boolean' ),
		'format'                 => wp_mem_mcp_string(),
		'schemaVersion'          => wp_mem_mcp_id(),
		'snapshotId'             => wp_mem_mcp_string(),
		'entriesDigest'          => wp_mem_mcp_string(),
		'archiveBytes'           => wp_mem_mcp_backup_count_schema( 'Compressed archive size.' ),
		'uncompressedBytes'      => wp_mem_mcp_backup_count_schema( 'Total decompressed size.' ),
		'entryCount'             => wp_mem_mcp_backup_count_schema( 'Number of entries in archive.' ),
		'counts'                 => wp_mem_mcp_backup_counts_schema(),
		'currentWorkspaceCounts' => wp_mem_mcp_backup_counts_schema(),
		'omittedState'           => array( 'type' => 'object', 'description' => 'Summary of intentionally excluded snapshot state and conservative unresolved-user omissions expected during restore.' ),
		'resolvedUsers'          => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'unresolvedIdentities'   => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'impact'                 => array( 'type' => 'object' ),
		'warnings'               => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'confirmationToken'      => wp_mem_mcp_string( 'Short-lived user-, archive- and duplicateHandling-bound token required to execute restore.' ),
		'confirmationPhrase'     => wp_mem_mcp_string( 'Human confirmation phrase for UI prompts.' ),
	)
);

/**
 * 4. wp-mem/restore-workspace-backup
 */
wp_mem_mcp_register(
	'restore-workspace-backup',
	array( 360 ),
	__( 'Restore workspace backup snapshot', 'wp-mem' ),
	trim(
		__( 'Restore a validated workspace snapshot onto this site with explicit confirmation. Remaps page hierarchy, database schemas, records, relations, media bytes, comments, access grants and workspace settings. Conservatively omits grants for unresolved users and supports idempotent retry with duplicateHandling=skip. Administrator only.', 'wp-mem' )
		. ( '' !== $wp_mem_backup_upload_warning
			? ' ' . $wp_mem_backup_upload_warning . ' ' . __( 'Attachments explicitly marked private in the snapshot still require protected storage and fail closed unless WP_MEM_PRIVATE_MEDIA_DIR is configured.', 'wp-mem' )
			: '' )
	),
	'destructive',
	array(
		'snapshotId'        => wp_mem_mcp_string( 'Stored private snapshot ID to restore (mutually exclusive with archiveBase64).' ),
		'archiveBase64'     => wp_mem_mcp_string( 'Base64-encoded snapshot ZIP archive bytes (mutually exclusive with snapshotId).' ),
		'confirm'           => array(
			'type'        => 'boolean',
			'description' => 'Must be true to confirm writing restored workspace data.',
		),
		'confirmationToken' => wp_mem_mcp_string( 'Confirmation token returned by validate-workspace-backup for this archive and duplicateHandling strategy.' ),
		'duplicateHandling' => wp_mem_mcp_string(
			'Duplicate strategy matching the validated confirmationToken: skip (default, safe retry), update, or duplicate.',
			array( 'skip', 'update', 'duplicate' )
		),
	),
	array( 'confirm', 'confirmationToken' ),
	static function ( array $input ) {
		$params = array(
			'confirm'           => true === ( $input['confirm'] ?? false ),
			'confirmationToken' => (string) ( $input['confirmationToken'] ?? '' ),
		);
		if ( isset( $input['snapshotId'] ) && '' !== (string) $input['snapshotId'] ) {
			$params['snapshotId'] = (string) $input['snapshotId'];
		}
		if ( isset( $input['archiveBase64'] ) && '' !== (string) $input['archiveBase64'] ) {
			$params['archiveBase64'] = (string) $input['archiveBase64'];
		}
		if ( isset( $input['duplicateHandling'] ) ) {
			$params['duplicateHandling'] = (string) $input['duplicateHandling'];
		}
		return wp_mem_mcp_request( 'POST', '/backup/restore', $params );
	},
	'wp_mem_mcp_backup_can_manage',
	array(
		'status'               => wp_mem_mcp_string( 'completed or partial.' ),
		'snapshotId'           => wp_mem_mcp_string(),
		'entriesDigest'        => wp_mem_mcp_string(),
		'duplicateHandling'    => wp_mem_mcp_string(),
		'restored'             => wp_mem_mcp_backup_counts_schema(),
		'skipped'              => array( 'type' => 'object' ),
		'updated'              => array( 'type' => 'object' ),
		'idMap'                => array( 'type' => 'object' ),
		'unresolvedIdentities' => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'partialFailures'      => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'warnings'             => wp_mem_mcp_list( array( 'type' => 'object' ) ),
		'verification'         => array( 'type' => 'object' ),
		'rollbackGuidance'     => array( 'type' => 'object' ),
	)
);

/**
 * 5. wp-mem/delete-workspace-backup
 */
wp_mem_mcp_register(
	'delete-workspace-backup',
	array( 360 ),
	__( 'Delete stored workspace backup snapshot', 'wp-mem' ),
	__( 'Delete a privately stored workspace snapshot archive from server storage. Administrator only.', 'wp-mem' ),
	'delete',
	array(
		'snapshotId' => wp_mem_mcp_string( 'Snapshot ID to remove from private storage.' ),
	),
	array( 'snapshotId' ),
	static function ( array $input ) {
		$snapshot_id = (string) ( $input['snapshotId'] ?? '' );
		if ( ! function_exists( 'wp_mem_backup_is_valid_snapshot_id' ) || ! wp_mem_backup_is_valid_snapshot_id( $snapshot_id ) ) {
			return new WP_Error( 'wp_mem_invalid_snapshot_id', __( 'Invalid snapshot identifier.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		return wp_mem_mcp_request( 'DELETE', '/backup/snapshots/' . $snapshot_id );
	},
	'wp_mem_mcp_backup_can_manage',
	array(
		'deleted'     => array( 'type' => 'boolean' ),
		'snapshotId'  => wp_mem_mcp_string(),
		'fileRemoved' => array( 'type' => 'boolean' ),
	)
);
