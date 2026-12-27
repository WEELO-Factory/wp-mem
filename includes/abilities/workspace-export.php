<?php
/**
 * WordPress.com MCP abilities for portable complete workspace export (#361).
 *
 * Exposes owner-only generation, retrieval, and cleanup of portable offline workspace
 * ZIP archives (pages, hierarchy, databases, views, records, relations, original
 * attachments, and manifest) using the exact same underlying REST endpoints and
 * per-object permission checks as the workspace UI.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema fragment for non-negative integer counts.
 */
function wp_mem_mcp_workspace_export_non_negative_int( string $description ): array {
	return array(
		'type'        => 'integer',
		'minimum'     => 0,
		'description' => $description,
	);
}

/**
 * Shared permission callback for complete workspace export abilities.
 */
function wp_mem_mcp_workspace_export_can_export(): bool {
	return function_exists( 'wp_mem_workspace_export_can_export' ) && wp_mem_workspace_export_can_export();
}

/**
 * Shared JSON Schema fragment describing a workspace export summary and manifest payload.
 */
function wp_mem_mcp_workspace_export_output_properties(): array {
	return array(
		'exportId'             => wp_mem_mcp_string( 'Opaque temporary export identifier owned by the connected user.' ),
		'format'               => wp_mem_mcp_string( 'Portable archive format identifier (wp-mem-workspace-export).' ),
		'filename'             => wp_mem_mcp_string( 'Suggested ZIP download filename (suffixed with -incomplete when missing files or limits occurred).' ),
		'mimeType'             => wp_mem_mcp_string( 'Archive MIME type (application/zip).' ),
		'sizeBytes'            => wp_mem_mcp_workspace_export_non_negative_int( 'Total compressed ZIP archive size in bytes.' ),
		'sha256'               => wp_mem_mcp_string( 'Hex SHA-256 digest of the generated ZIP archive.' ),
		'complete'             => array(
			'type'        => 'boolean',
			'description' => 'True only when all referenced attachments were packaged and no size or object limits were hit.',
		),
		'status'               => wp_mem_mcp_string( 'Completeness status of the archive.', array( 'complete', 'incomplete' ) ),
		'generatedAt'          => wp_mem_mcp_string( 'ISO-8601 UTC timestamp when the archive was generated.' ),
		'expiresAt'            => wp_mem_mcp_string( 'ISO-8601 UTC timestamp when the temporary staged archive expires.' ),
		'counts'               => array(
			'type'        => 'object',
			'description' => 'Exported item counts and inaccessible excluded counts.',
			'properties'  => array(
				'pages'        => wp_mem_mcp_workspace_export_non_negative_int( 'Exported pages.' ),
				'posts'        => wp_mem_mcp_workspace_export_non_negative_int( 'Exported posts.' ),
				'databases'    => wp_mem_mcp_workspace_export_non_negative_int( 'Exported databases.' ),
				'records'      => wp_mem_mcp_workspace_export_non_negative_int( 'Exported database records.' ),
				'attachments'  => wp_mem_mcp_workspace_export_non_negative_int( 'Packaged attachment files.' ),
				'missingFiles' => wp_mem_mcp_workspace_export_non_negative_int( 'Missing, unreadable, or over-limit attachment files.' ),
				'excluded'     => array(
					'type'        => 'object',
					'description' => 'Counts of objects excluded by per-object access checks or options.',
					'properties'  => array(
						'pages'       => wp_mem_mcp_workspace_export_non_negative_int( 'Excluded pages/posts.' ),
						'databases'   => wp_mem_mcp_workspace_export_non_negative_int( 'Excluded databases.' ),
						'records'     => wp_mem_mcp_workspace_export_non_negative_int( 'Excluded records.' ),
						'attachments' => wp_mem_mcp_workspace_export_non_negative_int( 'Excluded attachments.' ),
					),
				),
			),
		),
		'missingFiles'         => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'attachmentId' => wp_mem_mcp_id( 'Attachment post ID.' ),
					'title'        => wp_mem_mcp_string( 'Attachment title.' ),
					'filename'     => wp_mem_mcp_string( 'Original basename.' ),
					'expectedPath' => wp_mem_mcp_string( 'Uploads-relative path (never a server filesystem path).' ),
					'reason'       => wp_mem_mcp_string( 'Reason the attachment could not be packaged.' ),
					'referencedBy' => wp_mem_mcp_list(
						array(
							'type'       => 'object',
							'properties' => array(
								'type' => wp_mem_mcp_string( 'Referencing object type.' ),
								'id'   => wp_mem_mcp_id( 'Referencing object ID.' ),
							),
						)
					),
				),
			)
		),
		'warnings'             => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'code'       => wp_mem_mcp_string( 'Machine-readable warning code.' ),
					'message'    => wp_mem_mcp_string( 'Human-readable warning explanation.' ),
					'objectType' => wp_mem_mcp_string( 'Optional object type.' ),
					'objectId'   => wp_mem_mcp_workspace_export_non_negative_int( 'Optional object ID.' ),
					'path'       => wp_mem_mcp_string( 'Optional archive or uploads-relative path.' ),
				),
			)
		),
		'limits'               => array(
			'type'        => 'object',
			'description' => 'Configured limits and whether any limit truncated the export.',
			'properties'  => array(
				'maxArchiveBytes' => wp_mem_mcp_workspace_export_non_negative_int( 'Maximum total bytes per archive.' ),
				'maxFileBytes'    => wp_mem_mcp_workspace_export_non_negative_int( 'Maximum bytes per single attachment.' ),
				'maxObjects'      => wp_mem_mcp_workspace_export_non_negative_int( 'Maximum total objects per archive.' ),
				'archiveBytes'    => wp_mem_mcp_workspace_export_non_negative_int( 'Total uncompressed content bytes packaged.' ),
				'reached'         => wp_mem_mcp_list( wp_mem_mcp_string( 'Limit name reached.' ) ),
				'truncated'       => array(
					'type'        => 'boolean',
					'description' => 'True when any limit caused items to be omitted.',
				),
			),
		),
		'manifest'             => array(
			'type'        => 'object',
			'description' => 'Full portable archive manifest including pages, hierarchy, databases, attachments, relationships, and completeness metadata.',
		),
		'archiveBase64'        => wp_mem_mcp_string( 'Optional base64-encoded ZIP archive bytes when includeArchiveBase64 is true and within the inline transfer limit.' ),
		'archiveOmittedReason' => wp_mem_mcp_string( 'Explanation when includeArchiveBase64 was requested but the archive exceeded the inline limit.' ),
	);
}

/**
 * Validate an exportId input before dispatching to REST.
 *
 * @return string|WP_Error
 */
function wp_mem_mcp_workspace_export_validate_id( array $input ) {
	$export_id = trim( (string) ( $input['exportId'] ?? '' ) );
	if ( ! function_exists( 'wp_mem_workspace_export_valid_id' ) || ! wp_mem_workspace_export_valid_id( $export_id ) ) {
		return new WP_Error(
			'wp_mem_invalid_export_id',
			__( 'Provide a valid workspace exportId returned by export-workspace.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	return $export_id;
}

/**
 * Execute wp-mem/export-workspace through the scoped REST endpoint.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_workspace_export_create( array $input ) {
	$params = array(
		'includeDrafts'        => array_key_exists( 'includeDrafts', $input ) ? (bool) $input['includeDrafts'] : true,
		'includePrivate'       => array_key_exists( 'includePrivate', $input ) ? (bool) $input['includePrivate'] : true,
		'includeArchiveBase64' => ! empty( $input['includeArchiveBase64'] ),
	);
	return wp_mem_mcp_request( 'POST', '/workspace-export', $params );
}

/**
 * Execute wp-mem/get-workspace-export through the scoped REST endpoint.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_workspace_export_get( array $input ) {
	$export_id = wp_mem_mcp_workspace_export_validate_id( $input );
	if ( is_wp_error( $export_id ) ) {
		return $export_id;
	}
	$params = array();
	if ( ! empty( $input['includeArchiveBase64'] ) ) {
		$params['includeArchiveBase64'] = true;
	}
	return wp_mem_mcp_request( 'GET', '/workspace-export/' . $export_id, $params );
}

/**
 * Execute wp-mem/delete-workspace-export through the scoped REST endpoint.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_workspace_export_delete( array $input ) {
	$export_id = wp_mem_mcp_workspace_export_validate_id( $input );
	if ( is_wp_error( $export_id ) ) {
		return $export_id;
	}
	return wp_mem_mcp_request( 'DELETE', '/workspace-export/' . $export_id );
}

// #361: Generate a portable offline workspace archive (pages, hierarchy, databases, records, attachments, manifest).
wp_mem_mcp_register(
	'export-workspace',
	array( 361 ),
	'Export the complete workspace archive',
	'Generate a portable offline ZIP archive of all readable workspace pages, nested hierarchy, posts, database schemas and views, typed CSV and JSON records, cross-database relations, original attachment bytes, and a machine-readable manifest. Requires workspace owner capabilities (export and manage_options). Excludes credentials, tokens, and unrelated site data, and explicitly marks incomplete archives when files are missing or limits are hit.',
	'write',
	array(
		'includeDrafts'        => array(
			'type'        => 'boolean',
			'description' => 'Include draft, pending, and scheduled items the owner is permitted to read (defaults to true).',
		),
		'includePrivate'       => array(
			'type'        => 'boolean',
			'description' => 'Include private pages, posts, databases, and records the owner is permitted to read (defaults to true).',
		),
		'includeArchiveBase64' => array(
			'type'        => 'boolean',
			'description' => 'Include base64-encoded ZIP archive bytes in the response when within the inline transfer limit (defaults to false).',
		),
	),
	array(),
	'wp_mem_mcp_workspace_export_create',
	'wp_mem_mcp_workspace_export_can_export',
	wp_mem_mcp_workspace_export_output_properties()
);

// #361: Retrieve metadata, manifest, and optional base64 ZIP bytes for an owner's staged export.
wp_mem_mcp_register(
	'get-workspace-export',
	array( 361 ),
	'Retrieve a generated workspace export',
	'Read the metadata, manifest, completeness report, and optional base64 ZIP bytes of a temporary workspace export created by the connected workspace owner. Rejects access to exports created by any other user.',
	'read',
	array(
		'exportId'             => wp_mem_mcp_string( 'Temporary export identifier returned by export-workspace.' ),
		'includeArchiveBase64' => array(
			'type'        => 'boolean',
			'description' => 'Include base64-encoded ZIP archive bytes when within the inline transfer limit (defaults to false).',
		),
	),
	array( 'exportId' ),
	'wp_mem_mcp_workspace_export_get',
	'wp_mem_mcp_workspace_export_can_export',
	wp_mem_mcp_workspace_export_output_properties()
);

// #361: Delete a temporary workspace export archive immediately after retrieval.
wp_mem_mcp_register(
	'delete-workspace-export',
	array( 361 ),
	'Delete a temporary workspace export',
	'Immediately remove a staged portable workspace export ZIP and its private metadata file created by the connected workspace owner.',
	'delete',
	array(
		'exportId' => wp_mem_mcp_string( 'Temporary export identifier returned by export-workspace.' ),
	),
	array( 'exportId' ),
	'wp_mem_mcp_workspace_export_delete',
	'wp_mem_mcp_workspace_export_can_export',
	array(
		'exportId' => wp_mem_mcp_string( 'Deleted export identifier.' ),
		'deleted'  => array(
			'type'        => 'boolean',
			'description' => 'True when temporary files were removed; false when already absent.',
		),
	)
);
