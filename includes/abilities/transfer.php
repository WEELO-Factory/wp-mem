<?php

defined( 'ABSPATH' ) || exit;

function wp_mem_mcp_transfer_non_negative_int( string $description ): array {
	return array(
		'type'        => 'integer',
		'minimum'     => 0,
		'description' => $description,
	);
}

function wp_mem_mcp_transfer_warning_schema(): array {
	return wp_mem_mcp_object(
		array(
			'count'        => wp_mem_mcp_id( 'Occurrences in this file.' ),
			'code'         => wp_mem_mcp_string( 'Machine-readable warning code (e.g. unsafe_path, unsupported_file, missing_target, ambiguous_parent, unsupported_parent, missing_parent, ambiguous_database_row, unmatched_database_row, upload_permission_denied, unsupported_markdown, unsafe_url, value_not_preserved).' ),
			'path'         => wp_mem_mcp_string( 'Archive entry path associated with the warning.' ),
			'row'          => wp_mem_mcp_id( '1-based CSV row number when warning applies to a CSV cell.' ),
			'column'       => wp_mem_mcp_string( 'CSV column header name when warning applies to a CSV cell.' ),
			'value'        => wp_mem_mcp_string( 'Original raw cell value when warning applies to a CSV cell.' ),
			'expectedType' => wp_mem_mcp_string( 'Target column field type when warning applies to a CSV cell.' ),
			'message'      => wp_mem_mcp_string( 'Human-readable warning explanation.' ),
			'target'       => wp_mem_mcp_string( 'Unresolved relative target path when code is missing_target.' ),
		),
		array( 'code', 'message' )
	);
}

function wp_mem_mcp_transfer_csv_error_schema(): array {
	return wp_mem_mcp_object(
		array(
			'row'          => wp_mem_mcp_id( '1-based CSV line number including the header row.' ),
			'column'       => wp_mem_mcp_string( 'CSV column header name.' ),
			'value'        => wp_mem_mcp_string( 'Rejected raw cell value.' ),
			'expectedType' => wp_mem_mcp_string( 'Expected column type or record target.' ),
			'message'      => wp_mem_mcp_string( 'Validation failure reason.' ),
		),
		array( 'row', 'column', 'expectedType', 'message' )
	);
}

function wp_mem_mcp_transfer_column_types_schema( string $description ): array {
	return array(
		'type'                 => 'object',
		'description'          => $description,
		'additionalProperties' => wp_mem_mcp_string(
			'Column field type.',
			array( 'text', 'number', 'date', 'boolean' )
		),
	);
}

/**
 * Validate a client-supplied upload filename strictly as a safe basename with a supported extension.
 * Rejects local filesystem paths, traversal segments and URLs.
 *
 * @return array{filename:string,kind:string}|WP_Error
 */
function wp_mem_mcp_transfer_validate_filename( string $raw ): array|WP_Error {
	$trimmed = trim( $raw );
	if (
		'' === $trimmed ||
		strlen( $trimmed ) > 255 ||
		false !== strpos( $trimmed, "\0" ) ||
		false !== strpos( $trimmed, '/' ) ||
		false !== strpos( $trimmed, '\\' ) ||
		false !== strpos( $trimmed, ':' ) ||
		false !== strpos( $trimmed, '..' )
	) {
		return new WP_Error(
			'wp_mem_invalid_filename',
			__( 'Provide a plain filename without path separators or URLs.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$kind = wp_mem_transfer_import_kind( $trimmed );
	if ( null === $kind ) {
		return new WP_Error(
			'wp_mem_unsupported_file',
			__( 'Unsupported file type. Upload a Notion ZIP (.zip), Markdown (.md), plain text (.txt), or CSV (.csv) file.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$safe_name = sanitize_file_name( $trimmed );
	if ( '' === $safe_name || wp_mem_transfer_import_kind( $safe_name ) !== $kind ) {
		return new WP_Error(
			'wp_mem_invalid_filename',
			__( 'Filename could not be validated safely.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	return array(
		'filename' => $safe_name,
		'kind'     => $kind,
	);
}

/**
 * Validate and bound a JSON-safe upload payload (UTF-8 content or base64 bytes).
 *
 * @return array{kind:string,filename:string,text:?string,bytes:?string}|WP_Error
 */
function wp_mem_mcp_transfer_prepare_upload( array $input ): array|WP_Error {
	$file_info = wp_mem_mcp_transfer_validate_filename( (string) ( $input['filename'] ?? '' ) );
	if ( is_wp_error( $file_info ) ) {
		return $file_info;
	}

	$kind     = $file_info['kind'];
	$filename = $file_info['filename'];
	$has_text = array_key_exists( 'content', $input ) && null !== $input['content'];
	$has_b64  = array_key_exists( 'contentBase64', $input ) && null !== $input['contentBase64'];

	if ( $has_text && $has_b64 ) {
		return new WP_Error(
			'wp_mem_ambiguous_upload',
			__( 'Provide either content or contentBase64, not both.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( ! $has_text && ! $has_b64 ) {
		return new WP_Error(
			'wp_mem_empty_file',
			__( 'Provide file content (or contentBase64 for ZIP archives).', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 'zip' === $kind && ! $has_b64 ) {
		return new WP_Error(
			'wp_mem_zip_requires_base64',
			__( 'ZIP archives must be provided as base64 in contentBase64.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$limit = ( 'zip' === $kind ) ? WP_MEM_TRANSFER_MAX_ZIP_BYTES : WP_MEM_TRANSFER_MAX_TEXT_BYTES;

	if ( $has_text ) {
		$content = (string) $input['content'];
		if ( '' === trim( $content ) ) {
			return new WP_Error(
				'wp_mem_empty_file',
				__( 'The selected file is empty.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		if ( strlen( $content ) > $limit ) {
			return new WP_Error(
				'wp_mem_file_too_large',
				sprintf(
					/* translators: %s: human-readable file size limit */
					__( 'File exceeds the %s import limit.', 'wp-mem' ),
					size_format( $limit )
				),
				array( 'status' => 413 )
			);
		}

		return array(
			'kind'     => $kind,
			'filename' => $filename,
			'text'     => $content,
			'bytes'    => null,
		);
	}

	$raw_b64      = (string) $input['contentBase64'];
	$max_b64_len  = (int) ceil( $limit / 3 ) * 4;
	$max_raw_len  = $max_b64_len + 4096;
	if ( strlen( $raw_b64 ) > $max_raw_len ) {
		return new WP_Error(
			'wp_mem_file_too_large',
			sprintf(
				/* translators: %s: human-readable file size limit */
				__( 'File exceeds the %s import limit.', 'wp-mem' ),
				size_format( $limit )
			),
			array( 'status' => 413 )
		);
	}

	$clean_b64 = preg_replace( '/\s+/', '', $raw_b64 );
	if ( ! is_string( $clean_b64 ) || '' === $clean_b64 ) {
		return new WP_Error(
			'wp_mem_empty_file',
			__( 'The uploaded file is empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( strlen( $clean_b64 ) > $max_b64_len ) {
		return new WP_Error(
			'wp_mem_file_too_large',
			sprintf(
				/* translators: %s: human-readable file size limit */
				__( 'File exceeds the %s import limit.', 'wp-mem' ),
				size_format( $limit )
			),
			array( 'status' => 413 )
		);
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes caller-supplied import file or ZIP payload for MCP transfer.
	$bytes = base64_decode( $clean_b64, true );
	if ( false === $bytes ) {
		return new WP_Error(
			'wp_mem_invalid_base64',
			__( 'contentBase64 must be valid base64 data.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( '' === $bytes ) {
		return new WP_Error(
			'wp_mem_empty_file',
			__( 'The uploaded file is empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( strlen( $bytes ) > $limit ) {
		return new WP_Error(
			'wp_mem_file_too_large',
			sprintf(
				/* translators: %s: human-readable file size limit */
				__( 'File exceeds the %s import limit.', 'wp-mem' ),
				size_format( $limit )
			),
			array( 'status' => 413 )
		);
	}

	return array(
		'kind'     => $kind,
		'filename' => $filename,
		'text'     => null,
		'bytes'    => $bytes,
	);
}

/**
 * Validate caller-supplied CSV column type overrides and merge them with inferred types.
 *
 * @param array{kind:string,filename:string,text:?string,bytes:?string} $prepared        Prepared upload.
 * @param array<string,mixed>                                           $requested_types Caller overrides.
 * @return array{headers:string[],rows:array[],effective:array<string,string>}|WP_Error
 */
function wp_mem_mcp_transfer_validate_csv_types( array $prepared, array $requested_types ): array|WP_Error {
	$raw  = null !== $prepared['text'] ? $prepared['text'] : (string) $prepared['bytes'];
	$text = wp_mem_transfer_validate_utf8_text( $raw );
	if ( is_wp_error( $text ) ) {
		return $text;
	}

	$parsed = wp_mem_transfer_parse_csv( $text );
	if ( is_wp_error( $parsed ) ) {
		return $parsed;
	}

	$allowed   = array( 'text', 'number', 'date', 'boolean' );
	$inferred  = wp_mem_transfer_infer_column_types( $parsed['headers'], $parsed['rows'] );
	$overrides = array();

	foreach ( $requested_types as $column => $type ) {
		$col_name = (string) $column;
		if ( ! in_array( $col_name, $parsed['headers'], true ) ) {
			return new WP_Error(
				'wp_mem_unknown_column',
				sprintf(
					/* translators: %s: CSV column header */
					__( 'Unknown CSV column "%s" in columnTypes.', 'wp-mem' ),
					sanitize_text_field( $col_name )
				),
				array( 'status' => 400 )
			);
		}
		$clean_type = is_string( $type ) ? strtolower( sanitize_key( $type ) ) : '';
		if ( ! in_array( $clean_type, $allowed, true ) ) {
			return new WP_Error(
				'wp_mem_invalid_column_type',
				sprintf(
					/* translators: %s: invalid column type */
					__( 'Unsupported CSV column type "%s". Use text, number, date, or boolean.', 'wp-mem' ),
					sanitize_text_field( (string) $type )
				),
				array( 'status' => 400 )
			);
		}
		$overrides[ $col_name ] = $clean_type;
	}

	return array(
		'headers'   => $parsed['headers'],
		'rows'      => $parsed['rows'],
		'effective' => array_merge( $inferred, $overrides ),
	);
}

/**
 * Dispatch a prepared upload to an existing /wp-mem/v1/transfer/* handler,
 * cleaning up any temporary file unconditionally.
 *
 * @param string                                                        $path         REST suffix.
 * @param array{kind:string,filename:string,text:?string,bytes:?string} $prepared     Prepared upload.
 * @param array<string,mixed>                                           $extra_params Additional body params.
 */
function wp_mem_mcp_transfer_dispatch_upload( string $path, array $prepared, array $extra_params = array() ): array|WP_Error {
	if ( null !== $prepared['text'] ) {
		$params = $extra_params + array(
			'filename' => $prepared['filename'],
			'content'  => $prepared['text'],
		);
		return wp_mem_mcp_request( 'POST', $path, $params );
	}

	if ( ! function_exists( 'wp_tempnam' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	$tmp = wp_tempnam( $prepared['filename'] );
	if ( ! is_string( $tmp ) || '' === $tmp ) {
		return new WP_Error(
			'wp_mem_temp_failed',
			__( 'Could not create temporary file for import.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$mime_map = array(
		'zip'      => 'application/zip',
		'markdown' => 'text/markdown',
		'text'     => 'text/plain',
		'csv'      => 'text/csv',
	);

	try {
		$written = file_put_contents( $tmp, (string) $prepared['bytes'] );
		if ( false === $written || $written !== strlen( (string) $prepared['bytes'] ) ) {
			return new WP_Error(
				'wp_mem_temp_write_failed',
				__( 'Could not write uploaded bytes to temporary file.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}

		$body_params = $extra_params;
		if ( isset( $body_params['columnTypes'] ) && is_array( $body_params['columnTypes'] ) ) {
			$body_params['columnTypes'] = wp_json_encode( $body_params['columnTypes'] );
		}

		$files = array(
			'file' => array(
				'name'     => $prepared['filename'],
				'type'     => $mime_map[ $prepared['kind'] ] ?? 'application/octet-stream',
				'tmp_name' => $tmp,
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen( (string) $prepared['bytes'] ),
			),
		);

		return wp_mem_mcp_request( 'POST', $path, $body_params, $files );
	} finally {
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
	}
}

function wp_mem_mcp_transfer_can_import( array $input = array() ): bool {
	return wp_mem_transfer_can_import();
}

function wp_mem_mcp_transfer_can_import_target( array $input ): bool {
	if ( ! wp_mem_transfer_can_import() ) {
		return false;
	}
	if ( isset( $input['parentId'] ) && (int) $input['parentId'] > 0 ) {
		$parent = get_post( (int) $input['parentId'] );
		if (
			! ( $parent instanceof WP_Post ) ||
			'page' !== $parent->post_type ||
			(int) get_post_meta( $parent->ID, '_wp_mem_db', true ) > 0 ||
			in_array( $parent->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ||
			! current_user_can( 'edit_post', $parent->ID )
		) {
			return false;
		}
	}
	return true;
}


function wp_mem_mcp_transfer_preview_import( array $input ): mixed {
	$prepared = wp_mem_mcp_transfer_prepare_upload( $input );
	if ( is_wp_error( $prepared ) ) {
		return $prepared;
	}

	$extra = array();
	if ( isset( $input['status'] ) ) {
		$extra['status'] = $input['status'];
	}
	if ( isset( $input['notionOptions'] ) ) {
		if ( 'zip' !== $prepared['kind'] ) {
			return wp_mem_notion_invalid( 'notionOptions' );
		}
		$extra['notionOptions'] = $input['notionOptions'];
	}
	if ( isset( $input['columnTypes'] ) && is_array( $input['columnTypes'] ) && ! empty( $input['columnTypes'] ) ) {
		if ( 'csv' !== $prepared['kind'] ) {
			return new WP_Error(
				'wp_mem_invalid_column_types',
				__( 'columnTypes can only be supplied for CSV files.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$csv_checked = wp_mem_mcp_transfer_validate_csv_types( $prepared, $input['columnTypes'] );
		if ( is_wp_error( $csv_checked ) ) {
			return $csv_checked;
		}
		$extra['columnTypes'] = $csv_checked['effective'];
	}

	return wp_mem_mcp_transfer_dispatch_upload( '/transfer/preview', $prepared, $extra );
}


function wp_mem_mcp_transfer_import_content( array $input ): mixed {
	$prepared = wp_mem_mcp_transfer_prepare_upload( $input );
	if ( is_wp_error( $prepared ) ) {
		return $prepared;
	}

	$extra = array();

	if ( isset( $input['parentId'] ) && (int) $input['parentId'] > 0 ) {
		$extra['parentId'] = (int) $input['parentId'];
	}

	if ( isset( $input['status'] ) && is_string( $input['status'] ) ) {
		$status = sanitize_key( $input['status'] );
		if ( ! in_array( $status, array( 'draft', 'private' ), true ) ) {
			return new WP_Error(
				'wp_mem_invalid_status',
				__( 'Imported items may only be created as draft or private.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$extra['status'] = $status;
	}

	if ( isset( $input['title'] ) && is_string( $input['title'] ) && '' !== trim( $input['title'] ) ) {
		$extra['title'] = trim( wp_mem_transfer_sanitize_literal_text( $input['title'], false ) );
	}

	if ( isset( $input['notionOptions'] ) ) {
		if ( 'zip' !== $prepared['kind'] ) {
			return wp_mem_notion_invalid( 'notionOptions' );
		}
		$extra['notionOptions'] = $input['notionOptions'];
	}
	if ( isset( $input['columnTypes'] ) && is_array( $input['columnTypes'] ) && ! empty( $input['columnTypes'] ) ) {
		if ( 'csv' !== $prepared['kind'] ) {
			return new WP_Error(
				'wp_mem_invalid_column_types',
				__( 'columnTypes can only be supplied for CSV files.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$csv_checked = wp_mem_mcp_transfer_validate_csv_types( $prepared, $input['columnTypes'] );
		if ( is_wp_error( $csv_checked ) ) {
			return $csv_checked;
		}
		$extra['columnTypes'] = $csv_checked['effective'];
	}

	return wp_mem_mcp_transfer_dispatch_upload( '/transfer/import', $prepared, $extra );
}

function wp_mem_mcp_transfer_can_read_page_input( array $input ): bool {
	return wp_mem_permissions_can_read_document( (int) ( $input['pageId'] ?? 0 ), null, WP_Mem_Document_Read_Policy::Document );
}


function wp_mem_mcp_transfer_export_page( array $input ): mixed {
	$page_id = (int) $input['pageId'];
	$format  = sanitize_key( (string) ( $input['format'] ?? '' ) );

	if ( ! in_array( $format, array( 'markdown', 'html' ), true ) ) {
		return new WP_Error(
			'wp_mem_unsupported_format',
			__( 'Unsupported export format. Choose markdown or html.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	return wp_mem_mcp_request(
		'GET',
		'/transfer/export/page/' . $page_id,
		array( 'format' => $format )
	);
}

function wp_mem_mcp_transfer_can_read_database_input( array $input ): bool {
	return wp_mem_transfer_can_read_database( (int) ( $input['databaseId'] ?? 0 ) );
}

/**
 * Resolve a visible default table view ID when ad-hoc filters/search/sort are requested without viewId.
 */
function wp_mem_mcp_transfer_default_view_id( int $db_id ): string {
	if ( ! function_exists( 'wp_mem_databases_get_schema' ) || ! function_exists( 'wp_mem_databases_get_all_views' ) || ! function_exists( 'wp_mem_databases_visible_views_for_user' ) ) {
		return 'view_table';
	}

	$schema        = wp_mem_databases_get_schema( $db_id );
	$all_views     = wp_mem_databases_get_all_views( $db_id, $schema );
	$visible_views = wp_mem_databases_visible_views_for_user( $all_views );

	foreach ( $visible_views as $view ) {
		if ( 'view_table' === (string) ( $view['id'] ?? '' ) ) {
			return 'view_table';
		}
	}

	$default_id = (string) get_post_meta( $db_id, '_wp_mem_db_default_view', true );
	if ( '' !== $default_id ) {
		foreach ( $visible_views as $view ) {
			if ( (string) ( $view['id'] ?? '' ) === $default_id ) {
				return $default_id;
			}
		}
	}

	return ! empty( $visible_views[0]['id'] ) ? (string) $visible_views[0]['id'] : '';
}


function wp_mem_mcp_transfer_export_database( array $input ): mixed {
	$db_id = (int) $input['databaseId'];
	$query = array();

	if ( array_key_exists( 'viewId', $input ) ) {
		$view_id = trim( (string) $input['viewId'] );
		if ( '' === $view_id ) {
			return new WP_Error(
				'wp_mem_invalid_view',
				__( 'Select a saved view to export.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$query['viewId'] = $view_id;
	}

	if ( isset( $input['search'] ) && '' !== trim( (string) $input['search'] ) ) {
		$query['search'] = (string) $input['search'];
	}

	if ( isset( $input['presetId'] ) && '' !== trim( (string) $input['presetId'] ) ) {
		$query['presetId'] = (string) $input['presetId'];
	}

	if ( ! empty( $input['filters'] ) && is_array( $input['filters'] ) ) {
		$query['filters'] = array_values( $input['filters'] );
	}

	if ( ! empty( $input['sort'] ) && is_array( $input['sort'] ) ) {
		$query['sort'] = array_values( $input['sort'] );
	}

	$params = array();
	if ( ! empty( $query ) ) {
		if ( ! isset( $query['viewId'] ) ) {
			$default_view = wp_mem_mcp_transfer_default_view_id( $db_id );
			if ( '' === $default_view ) {
				return new WP_Error(
					'wp_mem_invalid_view',
					__( 'Select a saved view to export.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$query['viewId'] = $default_view;
		}
		$params['query'] = wp_json_encode( $query );
	}

	return wp_mem_mcp_request( 'GET', '/transfer/export/database/' . $db_id, $params );
}

function wp_mem_mcp_transfer_can_manage_trash_page( array $input ): bool {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	if ( $page_id <= 0 ) {
		return false;
	}
	$post = get_post( $page_id );
	if ( $post instanceof WP_Post && in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return current_user_can( 'delete_post', $post->ID );
	}
	return current_user_can( 'delete_pages' );
}

function wp_mem_mcp_transfer_can_edit_revisions( array $input ): bool {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	return $page_id > 0
		&& wp_mem_permissions_can_read_document( $page_id, null, WP_Mem_Document_Read_Policy::Document )
		&& current_user_can( 'edit_post', $page_id );
}


function wp_mem_mcp_transfer_compare_revisions( array $input ): mixed {
	$page_id = (int) $input['pageId'];
	$params  = array(
		'from' => (string) (int) $input['fromRevisionId'],
		'to'   => isset( $input['toRevisionId'] ) ? (string) (int) $input['toRevisionId'] : 'current',
	);

	return wp_mem_mcp_request( 'GET', '/transfer/revisions/' . $page_id . '/compare', $params );
}

// #70–72: Bounded JSON-safe import preview (POST so large file/ZIP payloads stay out of GET URLs).
wp_mem_mcp_register(
	'preview-import',
	array( 70, 71, 72 ),
	'Preview a workspace import',
	'Dry-run preview of a Notion ZIP archive (via contentBase64), Markdown, plain text, or CSV file without creating or modifying content. Reports pages, databases, attachments, inferred CSV types, optional columnTypes cell validation errors, unsafe ZIP entry warnings and unresolved references. Uses POST so large payloads are never placed in a GET URL.',
	'set',
	array(
		'filename'      => wp_mem_mcp_string( 'Plain filename with supported extension (.zip, .md, .markdown, .txt, .text, .csv). Path separators and URLs are rejected.' ),
		'content'       => wp_mem_mcp_string( 'UTF-8 file content for Markdown, plain text, or CSV files (max 2 MB). Mutually exclusive with contentBase64.' ),
		'status'        => wp_mem_mcp_string( 'Requested page and row status for the ZIP access preview.', array( 'draft', 'private' ) ),
		'notionOptions' => wp_mem_mcp_string( 'Optional ZIP settings as JSON. Use roots (archive paths), audience (standard or draft), databases keyed by CSV path (fields, view, description), metadata and inventory keyed by Notion ID. Preview and submit the same settings.' ),
		'contentBase64' => wp_mem_mcp_string( 'Base64-encoded file bytes (required for .zip up to 20 MB; also accepted for text formats up to 2 MB). Mutually exclusive with content.' ),
		'columnTypes'   => wp_mem_mcp_transfer_column_types_schema( 'Optional CSV column type overrides to validate against CSV rows during preview without mutating.' ),
	),
	array( 'filename' ),
	'wp_mem_mcp_transfer_preview_import',
	'wp_mem_mcp_transfer_can_import',
	array(
		'totals' => array( 'type' => 'object', 'description' => 'Page, database, record, attachment and rejected row counts.' ),
		'report' => array( 'type' => 'object', 'description' => 'Archive roots, inventory coverage, record paths, access, audience and source limitations.' ),
		'kind'           => wp_mem_mcp_string( 'Detected import format.', array( 'zip', 'markdown', 'text', 'csv' ) ),
		'filename'       => wp_mem_mcp_string( 'Sanitized filename.' ),
		'title'          => wp_mem_mcp_string( 'Suggested page or database title for Markdown, text, or CSV previews.' ),
		'blockCount'     => wp_mem_mcp_transfer_non_negative_int( 'Estimated Gutenberg block count for Markdown or text previews.' ),
		'previewHtml'    => wp_mem_mcp_string( 'Sanitized preview HTML for Markdown or text files.' ),
		'headers'        => wp_mem_mcp_list( wp_mem_mcp_string( 'CSV column header.' ) ),
		'inferredTypes'  => wp_mem_mcp_transfer_column_types_schema( 'Inferred field type per CSV column.' ),
		'columnTypes'    => wp_mem_mcp_transfer_column_types_schema( 'Effective field type per CSV column when columnTypes overrides were provided.' ),
		'sampleRows'     => wp_mem_mcp_list(
			array(
				'type'                 => 'object',
				'description'          => 'Sample CSV row keyed by column header.',
				'additionalProperties' => array( 'type' => 'string' ),
			)
		),
		'totalRows'      => wp_mem_mcp_transfer_non_negative_int( 'Total data row count in the CSV.' ),
		'errors'         => wp_mem_mcp_list( wp_mem_mcp_transfer_csv_error_schema() ),
		'errorCount'     => wp_mem_mcp_transfer_non_negative_int( 'Total count of CSV cell conversion errors.' ),
		'pages'          => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'path'       => wp_mem_mcp_string( 'Normalized POSIX entry path inside the ZIP.' ),
					'title'      => wp_mem_mcp_string( 'Extracted page title.' ),
					'parentPath' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Parent Markdown entry path inside the ZIP, or null for top-level pages.',
					),
					'depth'      => wp_mem_mcp_transfer_non_negative_int( 'Folder nesting depth.' ),
				),
				array( 'path', 'title', 'parentPath', 'depth' )
			)
		),
		'databases'      => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'path'     => wp_mem_mcp_string( 'CSV entry path inside the ZIP.' ),
					'title'    => wp_mem_mcp_string( 'Cleaned database title.' ),
					'columns'  => wp_mem_mcp_list( wp_mem_mcp_string( 'CSV column header.' ) ),
					'rowCount' => wp_mem_mcp_transfer_non_negative_int( 'Data row count.' ),
					'fields' => array( 'type' => 'object', 'description' => 'Proposed field definitions keyed by heading.' ),
					'view' => array( 'type' => 'object', 'description' => 'Resolved initial view.' ),
					'sourceSettings' => wp_mem_mcp_string( 'View hints from the source.' ),
					'aliases' => wp_mem_mcp_list( wp_mem_mcp_string( 'Path to this database.' ) ),
				),
				array( 'path', 'title', 'columns', 'rowCount' )
			)
		),
		'assets'         => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'path'      => wp_mem_mcp_string( 'Asset entry path inside the ZIP.' ),
					'fileName'  => wp_mem_mcp_string( 'Sanitized attachment filename.' ),
					'mimeType'  => wp_mem_mcp_string( 'Verified MIME type.' ),
					'sizeBytes' => wp_mem_mcp_transfer_non_negative_int( 'Uncompressed size in bytes.' ),
				),
				array( 'path', 'fileName', 'mimeType', 'sizeBytes' )
			)
		),
		'warnings'       => wp_mem_mcp_list( wp_mem_mcp_transfer_warning_schema() ),
		'warningCount'   => wp_mem_mcp_transfer_non_negative_int( 'Total count of non-blocking preview warnings.' ),
		'canUploadFiles' => array(
			'type'        => 'boolean',
			'description' => 'Whether the current user can upload ZIP media attachments.',
		),
	)
);

wp_mem_mcp_register(
	'import-content',
	array( 70, 71, 72 ),
	'Import a file or Notion ZIP into the workspace',
	trim( 'Import a Notion ZIP archive (preserving page hierarchy, CSV databases, verified attachments and rewritten internal links), Markdown file, plain-text file, or typed CSV database. New pages default to draft (or private for publishers), never public. Returns created IDs, accepted/rejected CSV rows, errors and warnings. ' . wp_mem_media_upload_warning() ),
	'write',
	array(
		'filename'      => wp_mem_mcp_string( 'Plain filename with supported extension (.zip, .md, .markdown, .txt, .text, .csv). Path separators and URLs are rejected.' ),
		'content'       => wp_mem_mcp_string( 'UTF-8 file content for Markdown, plain text, or CSV files (max 2 MB). Mutually exclusive with contentBase64.' ),
		'notionOptions' => wp_mem_mcp_string( 'Optional ZIP settings as JSON. Use roots (archive paths), audience (standard or draft), databases keyed by CSV path (fields, view, description), metadata and inventory keyed by Notion ID. Preview and submit the same settings.' ),
		'contentBase64' => wp_mem_mcp_string( 'Base64-encoded file bytes (required for .zip up to 20 MB; also accepted for text formats up to 2 MB). Mutually exclusive with content.' ),
		'parentId'      => wp_mem_mcp_id( 'Optional editable destination parent page ID.' ),
		'status'        => wp_mem_mcp_string( 'Initial private post status for imported pages/records (defaults to draft; private requires publish_pages).', array( 'draft', 'private' ) ),
		'title'         => wp_mem_mcp_string( 'Optional explicit title override for Markdown, plain text, or CSV imports.' ),
		'columnTypes'   => wp_mem_mcp_transfer_column_types_schema( 'Optional validated column type overrides for CSV imports; omitted columns keep inferred types.' ),
	),
	array( 'filename' ),
	'wp_mem_mcp_transfer_import_content',
	'wp_mem_mcp_transfer_can_import_target',
	array(
		'totals' => array( 'type' => 'object', 'description' => 'Page, database, record, attachment and rejected row counts.' ),
		'report' => array( 'type' => 'object', 'description' => 'Archive roots, inventory coverage, record paths, access, audience and source limitations.' ),
		'kind'          => wp_mem_mcp_string( 'Imported format.', array( 'zip', 'markdown', 'text', 'csv' ) ),
		'page'          => wp_mem_mcp_object(
			array(
				'id'         => wp_mem_mcp_id( 'Created page ID.' ),
				'title'      => wp_mem_mcp_string( 'Created page title.' ),
				'status'     => wp_mem_mcp_string( 'Saved post status (draft or private).' ),
				'blockCount' => wp_mem_mcp_transfer_non_negative_int( 'Saved Gutenberg block count.' ),
			),
			array( 'id', 'title', 'status', 'blockCount' )
		),
		'database'      => wp_mem_mcp_object(
			array(
				'id'           => wp_mem_mcp_id( 'Created database ID.' ),
				'title'        => wp_mem_mcp_string( 'Created database title.' ),
				'columns'      => wp_mem_mcp_list( wp_mem_mcp_string( 'Column header.' ) ),
				'schema'       => wp_mem_mcp_transfer_column_types_schema( 'Persisted column type mapping.' ),
				'titleColumn'  => wp_mem_mcp_string( 'Source CSV column header mapped to record titles.' ),
				'titleFieldId' => wp_mem_mcp_string( 'Schema field ID mapped to the typed title column, or empty string when stored only in post_title.' ),
			),
			array( 'id', 'title', 'columns', 'schema' )
		),
		'importedCount' => wp_mem_mcp_transfer_non_negative_int( 'Number of CSV rows imported as records.' ),
		'rejectedCount' => wp_mem_mcp_transfer_non_negative_int( 'Number of CSV rows rejected due to type validation errors.' ),
		'records'       => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'     => wp_mem_mcp_id( 'Created record page ID.' ),
					'title'  => wp_mem_mcp_string( 'Record title.' ),
					'fields' => array(
						'type'                 => 'object',
						'description'          => 'Typed cell values keyed by CSV column header.',
						'additionalProperties' => array(
							'type' => array( 'string', 'number', 'boolean', 'null' ),
						),
					),
				),
				array( 'id', 'title', 'fields' )
			)
		),
		'errors'        => wp_mem_mcp_list( wp_mem_mcp_transfer_csv_error_schema() ),
		'errorCount'    => wp_mem_mcp_transfer_non_negative_int( 'Total count of CSV cell conversion errors.' ),
		'pages'         => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'       => wp_mem_mcp_id( 'Created page ID.' ),
					'title'    => wp_mem_mcp_string( 'Created page title.' ),
					'parentId' => wp_mem_mcp_transfer_non_negative_int( 'Parent page ID (0 for top-level).' ),
					'path'     => wp_mem_mcp_string( 'Source archive entry path.' ),
				),
				array( 'id', 'title', 'parentId', 'path' )
			)
		),
		'databases'     => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'            => wp_mem_mcp_id( 'Created database ID.' ),
					'title'         => wp_mem_mcp_string( 'Created database title.' ),
					'importedCount' => wp_mem_mcp_transfer_non_negative_int( 'Accepted rows imported.' ),
					'rejectedCount' => wp_mem_mcp_transfer_non_negative_int( 'Rejected rows.' ),
					'path'          => wp_mem_mcp_string( 'Source CSV entry path.' ),
				),
				array( 'id', 'title', 'importedCount', 'rejectedCount', 'path' )
			)
		),
		'assets'        => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'        => wp_mem_mcp_id( 'Created WordPress attachment ID.' ),
					'url'       => wp_mem_mcp_string( 'Attachment URL.' ),
					'fileName'  => wp_mem_mcp_string( 'Sanitized attachment filename.' ),
					'mimeType'  => wp_mem_mcp_string( 'Verified attachment MIME type.' ),
					'sizeBytes' => wp_mem_mcp_transfer_non_negative_int( 'File size in bytes.' ),
					'path'      => wp_mem_mcp_string( 'Source archive entry path.' ),
				),
				array( 'id', 'url', 'fileName', 'mimeType', 'sizeBytes', 'path' )
			)
		),
		'warnings'      => wp_mem_mcp_list( wp_mem_mcp_transfer_warning_schema() ),
		'warningCount'  => wp_mem_mcp_transfer_non_negative_int( 'Total count of non-blocking import warnings.' ),
	)
);

wp_mem_mcp_register(
	'export-page',
	array( 73 ),
	'Export a page as Markdown or HTML',
	'Export a single readable workspace page, post, or record as clean Markdown or a standalone sanitized HTML5 document, including its suggested filename, MIME type and content without comments or unrelated pages.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'Readable workspace document ID to export.' ),
		'format' => wp_mem_mcp_string( 'Target export format.', array( 'markdown', 'html' ) ),
	),
	array( 'pageId', 'format' ),
	'wp_mem_mcp_transfer_export_page',
	'wp_mem_mcp_transfer_can_read_page_input',
	array(
		'pageId'   => wp_mem_mcp_id( 'Exported document ID.' ),
		'format'   => wp_mem_mcp_string( 'Export format.', array( 'markdown', 'html' ) ),
		'filename' => wp_mem_mcp_string( 'Suggested download filename.' ),
		'mimeType' => wp_mem_mcp_string( 'Export MIME type.' ),
		'content'  => wp_mem_mcp_string( 'Exported Markdown or standalone HTML5 document content.' ),
	)
);

wp_mem_mcp_register(
	'export-database',
	array( 74 ),
	'Export a database or view as CSV',
	'Export a readable workspace database as RFC 4180 CSV with human-readable headers across every page of matching results. Omit query options for the full database, or supply viewId, filters, presetId, search and sort to apply view permissions, visible columns and ordering.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'Readable workspace database ID to export.' ),
		'viewId'     => wp_mem_mcp_string( 'Optional saved view ID. Enforces view ownership/visibility, visible columns, saved filters and saved sorting.' ),
		'search'     => wp_mem_mcp_string( 'Optional search term matching record titles, bodies and field values.' ),
		'presetId'   => wp_mem_mcp_string( 'Optional quick-filter preset ID belonging to this database.' ),
		'filters'    => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'field' => wp_mem_mcp_string( 'Schema field ID.' ),
					'op'    => wp_mem_mcp_string(
						'Filter operator valid for the field type.',
						array(
							'eq',
							'neq',
							'contains',
							'not_contains',
							'gt',
							'gte',
							'lt',
							'lte',
							'on',
							'before',
							'after',
							'on_or_before',
							'on_or_after',
							'in',
							'is_me',
							'is_not_me',
							'is_empty',
							'is_not_empty',
						)
					),
					'value' => array(
						'description' => 'Filter comparison value (omit for is_empty, is_not_empty, is_me, is_not_me).',
						'type'        => array( 'string', 'number', 'boolean', 'array' ),
						'items'       => array(
							'type' => array( 'string', 'number', 'boolean' ),
						),
					),
				),
				array( 'field', 'op' )
			)
		),
		'sort'       => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'field'     => wp_mem_mcp_string( 'Schema field ID or core field (title, createdAt, modifiedAt, id).' ),
					'direction' => wp_mem_mcp_string( 'Sort direction.', array( 'asc', 'desc' ) ),
				),
				array( 'field' )
			)
		),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_transfer_export_database',
	'wp_mem_mcp_transfer_can_read_database_input',
	array(
		'databaseId' => wp_mem_mcp_id( 'Exported database ID.' ),
		'filename'   => wp_mem_mcp_string( 'Suggested CSV filename.' ),
		'mimeType'   => wp_mem_mcp_string( 'Export MIME type (text/csv; charset=utf-8).' ),
		'columns'    => wp_mem_mcp_list( wp_mem_mcp_string( 'Ordered CSV column header.' ) ),
		'rowCount'   => wp_mem_mcp_transfer_non_negative_int( 'Total number of exported record rows.' ),
		'content'    => wp_mem_mcp_string( 'RFC 4180 CSV content.' ),
	)
);

// #75: List recoverable trashed workspace pages filtered by delete_post permission.
wp_mem_mcp_register(
	'list-trash',
	array( 75 ),
	'List trashed workspace pages',
	'List workspace pages, posts and records currently in the trash that the connected user is permitted to manage and restore, together with retention window and parent hierarchy metadata.',
	'read',
	array(),
	array(),
	static fn() => wp_mem_mcp_request( 'GET', '/transfer/trash' ),
	null,
	array(
		'retentionDays' => wp_mem_mcp_transfer_non_negative_int( 'Trash retention window in days.' ),
		'items'         => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'             => wp_mem_mcp_id( 'Trashed document ID.' ),
					'postType'       => wp_mem_mcp_string( 'WordPress post type.' ),
					'title'          => wp_mem_mcp_string( 'Document title.' ),
					'trashedAt'      => wp_mem_mcp_string( 'ISO-8601 UTC timestamp when trashed.' ),
					'daysInTrash'    => wp_mem_mcp_transfer_non_negative_int( 'Whole days spent in trash.' ),
					'daysRemaining'  => wp_mem_mcp_transfer_non_negative_int( 'Days remaining before retention expiry.' ),
					'retentionDays'  => wp_mem_mcp_transfer_non_negative_int( 'Configured retention window in days.' ),
					'expired'        => array(
						'type'        => 'boolean',
						'description' => 'Whether the item has exceeded the retention window.',
					),
					'parentId'       => wp_mem_mcp_transfer_non_negative_int( 'Original parent page ID (0 for top-level or non-hierarchical types).' ),
					'previousStatus' => wp_mem_mcp_string( 'Post status prior to trashing.' ),
					'canRestore'     => array(
						'type'        => 'boolean',
						'description' => 'Whether the item can currently be restored.',
					),
				),
				array( 'id', 'postType', 'title', 'trashedAt', 'daysInTrash', 'daysRemaining', 'retentionDays', 'expired', 'parentId', 'previousStatus', 'canRestore' )
			)
		),
	)
);

// #75: Move a workspace page to the trash (soft delete only; no permanent delete shortcut).
wp_mem_mcp_register(
	'trash-page',
	array( 75 ),
	'Move a page to the trash',
	'Move a workspace page, post, or record to the trash so it is hidden from active views but remains recoverable within the retention window. Never permanently deletes content.',
	'destructive',
	array(
		'pageId' => wp_mem_mcp_id( 'Workspace document ID to move to the trash.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'POST', '/transfer/trash/' . (int) $input['pageId'] ),
	'wp_mem_mcp_transfer_can_manage_trash_page',
	array(
		'id'      => wp_mem_mcp_id( 'Trashed document ID.' ),
		'title'   => wp_mem_mcp_string( 'Document title.' ),
		'status'  => wp_mem_mcp_string( 'Updated post status (trash).' ),
		'trashed' => array(
			'type'        => 'boolean',
			'description' => 'True when moved to the trash.',
		),
	)
);

wp_mem_mcp_register(
	'restore-trashed-page',
	array( 75 ),
	'Restore a page from the trash',
	'Restore a recoverable workspace page, post, or record from the trash, preserving its original content, parent page hierarchy and private visibility rules.',
	'write',
	array(
		'pageId' => wp_mem_mcp_id( 'Trashed workspace document ID to restore.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'POST', '/transfer/trash/' . (int) $input['pageId'] . '/restore' ),
	'wp_mem_mcp_transfer_can_manage_trash_page',
	array(
		'id'       => wp_mem_mcp_id( 'Restored document ID.' ),
		'title'    => wp_mem_mcp_string( 'Restored document title.' ),
		'status'   => wp_mem_mcp_string( 'Restored post status.' ),
		'parentId' => wp_mem_mcp_transfer_non_negative_int( 'Restored parent page ID (0 for top-level).' ),
		'restored' => array(
			'type'        => 'boolean',
			'description' => 'True when restored from the trash.',
		),
	)
);

wp_mem_mcp_register(
	'list-revisions',
	array( 76 ),
	'List page revisions',
	'List historical revisions for an editable workspace page in reverse chronological order, including author, timestamp, autosave flag and plain-text excerpt.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'Editable workspace document ID.' ),
	),
	array( 'pageId' ),
	static fn( array $input ) => wp_mem_mcp_request( 'GET', '/transfer/revisions/' . (int) $input['pageId'] ),
	'wp_mem_mcp_transfer_can_edit_revisions',
	array(
		'pageId'     => wp_mem_mcp_id( 'Workspace document ID.' ),
		'pageTitle'  => wp_mem_mcp_string( 'Current document title.' ),
		'canRestore' => array(
			'type'        => 'boolean',
			'description' => 'Whether the current user can restore revisions on this page.',
		),
		'revisions'  => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'         => wp_mem_mcp_id( 'Revision ID.' ),
					'title'      => wp_mem_mcp_string( 'Title recorded in the revision.' ),
					'authorId'   => wp_mem_mcp_transfer_non_negative_int( 'Revision author user ID.' ),
					'authorName' => wp_mem_mcp_string( 'Revision author display name.' ),
					'date'       => wp_mem_mcp_string( 'ISO-8601 UTC timestamp.' ),
					'isAutosave' => array(
						'type'        => 'boolean',
						'description' => 'Whether the revision is an autosave.',
					),
					'excerpt'    => wp_mem_mcp_string( 'Short plain-text excerpt of the revision body.' ),
				),
				array( 'id', 'title', 'authorId', 'authorName', 'date', 'isAutosave', 'excerpt' )
			)
		),
	)
);

wp_mem_mcp_register(
	'compare-revisions',
	array( 76 ),
	'Compare page revisions',
	'Compute a line-by-line diff between a historical revision and either the current version (omit toRevisionId) or another historical revision belonging to the same editable page.',
	'read',
	array(
		'pageId'         => wp_mem_mcp_id( 'Editable workspace document ID.' ),
		'fromRevisionId' => wp_mem_mcp_id( 'Baseline historical revision ID belonging to pageId.' ),
		'toRevisionId'   => wp_mem_mcp_id( 'Optional second historical revision ID belonging to pageId. Omit to compare against the current version.' ),
	),
	array( 'pageId', 'fromRevisionId' ),
	'wp_mem_mcp_transfer_compare_revisions',
	'wp_mem_mcp_transfer_can_edit_revisions',
	array(
		'pageId'       => wp_mem_mcp_id( 'Workspace document ID.' ),
		'from'         => wp_mem_mcp_object(
			array(
				'id'         => wp_mem_mcp_id( 'Baseline revision ID.' ),
				'title'      => wp_mem_mcp_string( 'Baseline title.' ),
				'authorName' => wp_mem_mcp_string( 'Baseline author display name.' ),
				'date'       => wp_mem_mcp_string( 'Baseline ISO-8601 UTC timestamp.' ),
			),
			array( 'id', 'title', 'authorName', 'date' )
		),
		'to'           => wp_mem_mcp_object(
			array(
				'id'         => wp_mem_mcp_transfer_non_negative_int( 'Target revision ID, or 0 when comparing against the current version.' ),
				'label'      => wp_mem_mcp_string( 'Human-readable target version label.' ),
				'title'      => wp_mem_mcp_string( 'Target version title.' ),
				'authorName' => wp_mem_mcp_string( 'Target author display name.' ),
				'date'       => wp_mem_mcp_string( 'Target ISO-8601 UTC timestamp.' ),
			),
			array( 'id', 'label', 'title', 'authorName', 'date' )
		),
		'titleChanged' => array(
			'type'        => 'boolean',
			'description' => 'Whether the title changed between the compared versions.',
		),
		'lines'        => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'type' => wp_mem_mcp_string( 'Line diff state.', array( 'unchanged', 'removed', 'added' ) ),
					'text' => wp_mem_mcp_string( 'Diff line text.' ),
				),
				array( 'type', 'text' )
			)
		),
	)
);

wp_mem_mcp_register(
	'restore-revision',
	array( 76 ),
	'Restore a page revision',
	'Restore an earlier revision belonging to an editable workspace page, overwriting current content while preserving the superseded version in revision history.',
	'destructive',
	array(
		'pageId'     => wp_mem_mcp_id( 'Editable workspace document ID.' ),
		'revisionId' => wp_mem_mcp_id( 'Historical revision ID belonging to pageId to restore.' ),
	),
	array( 'pageId', 'revisionId' ),
	static fn( array $input ) => wp_mem_mcp_request(
		'POST',
		'/transfer/revisions/' . (int) $input['pageId'] . '/restore',
		array( 'revisionId' => (int) $input['revisionId'] )
	),
	'wp_mem_mcp_transfer_can_edit_revisions',
	array(
		'pageId'     => wp_mem_mcp_id( 'Workspace document ID.' ),
		'revisionId' => wp_mem_mcp_id( 'Restored revision ID.' ),
		'title'      => wp_mem_mcp_string( 'Document title after restoration.' ),
		'postStatus' => wp_mem_mcp_string( 'Document status after restoration.' ),
		'restored'   => array(
			'type'        => 'boolean',
			'description' => 'True when the revision was restored.',
		),
	)
);
