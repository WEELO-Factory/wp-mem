<?php
/**
 * WordPress Abilities API operations for wp-mem content features:
 * - #15 Attach files to pages
 * - #16 Display images, files, audio and video in the page
 * - #18 High-contrast reading and editing
 * - #19 Reusable page templates (independent unsynced WordPress patterns)
 *
 * Loaded during wp_abilities_api_init by includes/abilities.php.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maximum raw byte size accepted for JSON base64 media uploads (10 MB, capped by WP limit).
 *
 * @return int
 */
function wp_mem_mcp_content_max_upload_bytes(): int {
	$hard_cap = 10 * 1024 * 1024;
	$wp_max   = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : $hard_cap;
	if ( $wp_max <= 0 ) {
		return $hard_cap;
	}
	return min( $hard_cap, $wp_max );
}

/**
 * Return the list of blocked executable or scriptable file extensions.
 *
 * @return string[]
 */
function wp_mem_mcp_content_blocked_extensions(): array {
	return array(
		'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8',
		'html', 'htm', 'shtml', 'xhtml', 'mhtml',
		'svg', 'svgz',
		'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx',
		'css', 'xml', 'xsl', 'xslt',
		'exe', 'sh', 'bash', 'zsh', 'bat', 'cmd', 'com', 'dll', 'so', 'dylib',
		'jar', 'swf', 'hta', 'htaccess', 'ps1', 'vbs', 'msi',
	);
}

/**
 * Return the list of blocked executable or scriptable MIME types.
 *
 * @return string[]
 */
function wp_mem_mcp_content_blocked_mimes(): array {
	return array(
		'text/html',
		'application/xhtml+xml',
		'image/svg+xml',
		'text/javascript',
		'application/javascript',
		'application/x-javascript',
		'text/ecmascript',
		'application/ecmascript',
		'text/css',
		'text/xml',
		'application/xml',
		'application/x-httpd-php',
		'application/x-php',
		'text/x-php',
		'text/php',
		'application/x-sh',
		'application/x-csh',
		'application/x-executable',
		'application/x-msdownload',
		'application/x-dosexec',
		'application/x-shockwave-flash',
		'application/java-archive',
	);
}

/**
 * Build the safe WordPress upload MIME map excluding scriptable/executable types.
 *
 * @return array<string, string>
 */
function wp_mem_mcp_content_allowed_upload_mimes(): array {
	$base    = function_exists( 'get_allowed_mime_types' ) ? get_allowed_mime_types() : array();
	$blocked = array_flip( wp_mem_mcp_content_blocked_mimes() );
	$bad_ext = array_flip( wp_mem_mcp_content_blocked_extensions() );
	$allowed = array();

	foreach ( $base as $ext_pattern => $mime ) {
		$normalized_mime = strtolower( trim( (string) $mime ) );
		if ( '' === $normalized_mime || isset( $blocked[ $normalized_mime ] ) ) {
			continue;
		}
		$parts = array_filter( explode( '|', strtolower( (string) $ext_pattern ) ) );
		$safe  = array();
		foreach ( $parts as $ext ) {
			if ( ! isset( $bad_ext[ $ext ] ) ) {
				$safe[] = $ext;
			}
		}
		if ( ! empty( $safe ) ) {
			$allowed[ implode( '|', $safe ) ] = $normalized_mime;
		}
	}

	return $allowed;
}

/**
 * Classify a MIME type into a wp-mem media kind.
 *
 * @param string $mime_type MIME type string.
 * @return string One of image, audio, video, pdf, file.
 */
function wp_mem_mcp_content_media_kind_for_mime( string $mime_type ): string {
	$mime = strtolower( trim( $mime_type ) );
	if ( 'application/pdf' === $mime ) {
		return 'pdf';
	}
	if ( str_starts_with( $mime, 'image/' ) && 'image/svg+xml' !== $mime ) {
		return 'image';
	}
	if ( str_starts_with( $mime, 'audio/' ) ) {
		return 'audio';
	}
	if ( str_starts_with( $mime, 'video/' ) ) {
		return 'video';
	}
	return 'file';
}

/**
 * Check whether two MIME type strings match, allowing standard WordPress aliases.
 *
 * @param string $claimed  Caller-supplied MIME type.
 * @param string $detected Server-detected MIME type.
 * @return bool
 */
function wp_mem_mcp_content_mime_matches( string $claimed, string $detected ): bool {
	$normalize = static function ( string $value ): string {
		$value = strtolower( trim( $value ) );
		$semi  = strpos( $value, ';' );
		if ( false !== $semi ) {
			$value = trim( substr( $value, 0, $semi ) );
		}
		$aliases = array(
			'image/jpg'         => 'image/jpeg',
			'audio/x-wav'       => 'audio/wav',
			'audio/wave'        => 'audio/wav',
			'audio/mp3'         => 'audio/mpeg',
			'application/x-pdf' => 'application/pdf',
		);
		return $aliases[ $value ] ?? $value;
	};

	return $normalize( $claimed ) === $normalize( $detected );
}

/**
 * Check whether the current authenticated user can access a Media Library attachment.
 *
 * Enforces real attachment post type, excludes trashed/auto-draft items, respects private
 * attachments and parent workspace document visibility/sharing/password rules, and requires
 * object-level read/edit capability on unattached media.
 *
 * @param mixed $attachment Candidate WP_Post or attachment ID.
 * @return bool
 */
function wp_mem_mcp_content_can_access_attachment( $attachment ): bool {
	if ( function_exists( 'wp_mem_permissions_can_access_attachment' ) ) {
		return wp_mem_permissions_can_access_attachment( $attachment );
	}
	$post = $attachment instanceof WP_Post ? $attachment : get_post( absint( $attachment ) );
	if ( ! ( $post instanceof WP_Post ) || 'attachment' !== $post->post_type ) {
		return false;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
		return false;
	}

	$mime = strtolower( trim( (string) get_post_mime_type( $post ) ) );
	if ( '' !== $mime && in_array( $mime, wp_mem_mcp_content_blocked_mimes(), true ) ) {
		return false;
	}

	if ( 'private' === $post->post_status ) {
		return current_user_can( 'read_post', $post->ID );
	}

	$parent_id = (int) $post->post_parent;
	if ( $parent_id > 0 ) {
		$parent = get_post( $parent_id );
		if ( ! ( $parent instanceof WP_Post ) ) {
			return current_user_can( 'edit_post', $post->ID );
		}
		if ( in_array( $parent->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		if ( defined( 'WP_MEM_DOCUMENT_TYPES' ) && in_array( $parent->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
			return function_exists( 'wp_mem_document_can_read' )
				? wp_mem_document_can_read( $parent )
				: current_user_can( 'read_post', $parent->ID );
		}
		if ( ! empty( $parent->post_password ) && ! current_user_can( 'edit_post', $parent->ID ) ) {
			if ( ! function_exists( 'post_password_required' ) || post_password_required( $parent ) ) {
				return false;
			}
		}
		return current_user_can( 'read_post', $parent->ID );
	}

	// Unattached media (post_parent = 0) is not linked to any readable page; require edit_post
	// on the attachment itself so guest editors cannot exfiltrate arbitrary Media Library items.
	return current_user_can( 'edit_post', $post->ID );
}

/**
 * Load and validate an accessible Media Library attachment.
 *
 * @param int $attachment_id Attachment post ID.
 * @return WP_Post|WP_Error
 */
function wp_mem_mcp_content_get_accessible_attachment( int $attachment_id ) {
	if ( $attachment_id <= 0 ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_attachment',
			__( 'A valid media attachment ID is required.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	$post = get_post( $attachment_id );
	if ( ! wp_mem_mcp_content_can_access_attachment( $post ) ) {
		return new WP_Error(
			'wp_mem_mcp_media_forbidden',
			__( 'The requested media attachment is not accessible.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	$url = wp_get_attachment_url( $post->ID );
	if ( ! is_string( $url ) || '' === $url ) {
		return new WP_Error(
			'wp_mem_mcp_media_unavailable',
			__( 'The requested media attachment has no usable URL.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	return $post;
}

/**
 * Build a safe, structured descriptor for an accessible attachment.
 *
 * @param WP_Post     $attachment Attachment post object.
 * @param string|null $sha256     Optional precomputed SHA-256 digest.
 * @return array<string, mixed>
 */
function wp_mem_mcp_content_attachment_payload( WP_Post $attachment, ?string $sha256 = null ): array {
	$descriptor = function_exists( 'wp_mem_media_storage_descriptor' )
		? wp_mem_media_storage_descriptor( $attachment )
		: array(
			'storage'             => 'public',
			'isPrivate'           => false,
			'publiclyRetrievable' => true,
			'url'                 => esc_url_raw( (string) wp_get_attachment_url( $attachment->ID ) ),
			'downloadUrl'         => esc_url_raw( (string) wp_get_attachment_url( $attachment->ID ) ),
		);

	$url      = (string) $descriptor['url'];
	$mime     = strtolower( trim( (string) get_post_mime_type( $attachment ) ) );
	$file     = get_attached_file( $attachment->ID );
	$filename = is_string( $file ) && '' !== $file
		? wp_basename( $file )
		: wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	$size     = is_string( $file ) && '' !== $file && is_file( $file ) ? (int) filesize( $file ) : 0;
	if ( null === $sha256 ) {
		$sha256 = is_string( $file ) && '' !== $file && is_file( $file ) ? (string) hash_file( 'sha256', $file ) : '';
	}
	$title   = wp_strip_all_tags( (string) $attachment->post_title );
	$alt     = sanitize_text_field( (string) get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true ) );
	$caption = wp_strip_all_tags( (string) $attachment->post_excerpt );

	return array(
		'id'                  => (int) $attachment->ID,
		'url'                 => $url,
		'downloadUrl'         => (string) $descriptor['downloadUrl'],
		'filename'            => sanitize_text_field( $filename ),
		'mimeType'            => $mime,
		'mediaKind'           => wp_mem_mcp_content_media_kind_for_mime( $mime ),
		'title'               => html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ),
		'alt'                 => $alt,
		'caption'             => html_entity_decode( $caption, ENT_QUOTES, 'UTF-8' ),
		'sizeBytes'           => $size,
		'sha256'              => $sha256,
		'parentId'            => (int) $attachment->post_parent,
		'storage'             => (string) $descriptor['storage'],
		'isPrivate'           => (bool) $descriptor['isPrivate'],
		'publiclyRetrievable' => (bool) $descriptor['publiclyRetrievable'],
		'uploadWarning'       => 'public' === $descriptor['storage'] ? wp_mem_media_upload_warning() : '',
	);
}

/**
 * Validate and sideload a bounded JSON-safe base64 upload into the WordPress Media Library.
 *
 * Rejects filesystem paths, URLs, oversized payloads, invalid base64, blocked executable or
 * scriptable types, and mismatched MIME declarations. Uses the same upload policy as the editor.
 *
 * @param array<string, mixed> $upload          Upload payload containing filename and contentBase64.
 * @param int                  $parent_id       Optional owning workspace page ID (already authorized).
 * @param bool                 $explicit_public Explicit opt-in to public Media Library storage when unattached.
 * @return array{post: WP_Post, payload: array<string, mixed>}|WP_Error
 */
function wp_mem_mcp_content_upload_local_media( array $upload, int $parent_id = 0, bool $explicit_public = false ) {
	if ( ! current_user_can( 'upload_files' ) ) {
		return new WP_Error(
			'wp_mem_mcp_cannot_upload',
			__( 'Your account does not have permission to upload media.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$raw_name = isset( $upload['filename'] ) && is_string( $upload['filename'] ) ? trim( $upload['filename'] ) : '';
	if ( '' === $raw_name || strlen( $raw_name ) > 255 ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_filename',
			__( 'A valid filename between 1 and 255 bytes is required.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( preg_match( '/[\x00-\x1F\x7F\/\\\\]/', $raw_name )
		|| str_contains( $raw_name, '..' )
		|| preg_match( '/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $raw_name ) ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_filename',
			__( 'Filename must be a plain basename without paths, traversal segments, or URL schemes.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$safe_name = sanitize_file_name( $raw_name );
	$ext       = strtolower( (string) pathinfo( $safe_name, PATHINFO_EXTENSION ) );
	if ( '' === $safe_name || '' === $ext ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_filename',
			__( 'Filename must include a valid file extension.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( in_array( $ext, wp_mem_mcp_content_blocked_extensions(), true ) ) {
		return new WP_Error(
			'wp_mem_mcp_unsupported_file_type',
			__( 'This file type is not permitted for workspace media uploads.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$raw_b64 = isset( $upload['contentBase64'] ) && is_string( $upload['contentBase64'] ) ? $upload['contentBase64'] : '';
	$trimmed = trim( $raw_b64 );
	if ( '' === $trimmed || str_starts_with( strtolower( $trimmed ), 'data:' ) ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_base64',
			__( 'Provide raw base64-encoded file bytes without a data URI prefix.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$compact   = preg_replace( '/\s+/', '', $trimmed );
	$max_bytes = wp_mem_mcp_content_max_upload_bytes();
	$max_b64   = ( (int) ceil( $max_bytes / 3 ) ) * 4 + 8;
	if ( ! is_string( $compact ) || '' === $compact ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_base64',
			__( 'Uploaded file content cannot be empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( strlen( $compact ) > $max_b64 ) {
		return new WP_Error(
			'wp_mem_mcp_file_too_large',
			__( 'Uploaded file exceeds the maximum allowed byte size.', 'wp-mem' ),
			array( 'status' => 413 )
		);
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes caller-supplied binary attachment payload for MCP media upload.
	$bytes = base64_decode( $compact, true );
	if ( false === $bytes || '' === $bytes ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_base64',
			__( 'Uploaded content is not valid base64.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( strlen( $bytes ) > $max_bytes ) {
		return new WP_Error(
			'wp_mem_mcp_file_too_large',
			__( 'Uploaded file exceeds the maximum allowed byte size.', 'wp-mem' ),
			array( 'status' => 413 )
		);
	}

	$allowed_mimes = wp_mem_mcp_content_allowed_upload_mimes();
	if ( ! function_exists( 'media_handle_sideload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$tmp = wp_tempnam( $safe_name );
	if ( ! is_string( $tmp ) || '' === $tmp ) {
		return new WP_Error(
			'wp_mem_mcp_temp_failed',
			__( 'Could not create a temporary file for upload validation.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Buffers decoded upload bytes in a wp_tempnam() local temp file for media_handle_sideload().
		$written = file_put_contents( $tmp, $bytes );
		if ( false === $written || $written !== strlen( $bytes ) ) {
			return new WP_Error(
				'wp_mem_mcp_temp_write_failed',
				__( 'Could not buffer uploaded media bytes.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}

		$checked       = wp_check_filetype_and_ext( $tmp, $safe_name, $allowed_mimes );
		$detected_ext  = isset( $checked['ext'] ) && is_string( $checked['ext'] ) ? strtolower( $checked['ext'] ) : '';
		$detected_mime = isset( $checked['type'] ) && is_string( $checked['type'] ) ? strtolower( $checked['type'] ) : '';

		if ( '' === $detected_ext || '' === $detected_mime
			|| in_array( $detected_ext, wp_mem_mcp_content_blocked_extensions(), true )
			|| in_array( $detected_mime, wp_mem_mcp_content_blocked_mimes(), true ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsupported_file_type',
				__( 'Uploaded file failed WordPress MIME and extension validation.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( isset( $upload['mimeType'] ) && is_string( $upload['mimeType'] ) && '' !== trim( $upload['mimeType'] ) ) {
			if ( ! wp_mem_mcp_content_mime_matches( $upload['mimeType'], $detected_mime ) ) {
				return new WP_Error(
					'wp_mem_mcp_mime_mismatch',
					__( 'Declared MIME type does not match the inspected file content.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		}

		// Verify file signatures for key binary media formats to prevent spoofed uploads.
		if ( 'application/pdf' === $detected_mime ) {
			if ( false === strpos( substr( $bytes, 0, 1024 ), '%PDF-' ) ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_file_content',
					__( 'PDF upload does not contain a valid PDF header.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		} elseif ( str_starts_with( $detected_mime, 'image/' ) ) {
			$img_info = wp_getimagesize( $tmp );
			if ( false === $img_info || empty( $img_info[0] ) || empty( $img_info[1] ) ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_file_content',
					__( 'Image upload is not a valid raster image.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		} elseif ( in_array( $detected_mime, array( 'audio/wav', 'audio/x-wav' ), true ) ) {
			if ( strlen( $bytes ) < 12 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WAVE' !== substr( $bytes, 8, 4 ) ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_file_content',
					__( 'WAV upload does not contain a valid RIFF/WAVE header.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		} elseif ( in_array( $detected_mime, array( 'video/webm', 'audio/webm' ), true ) ) {
			if ( strlen( $bytes ) < 4 || "\x1A\x45\xDF\xA3" !== substr( $bytes, 0, 4 ) ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_file_content',
					__( 'WebM upload does not contain a valid EBML header.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		}

		$final_name = ! empty( $checked['proper_filename'] ) && is_string( $checked['proper_filename'] )
			? sanitize_file_name( $checked['proper_filename'] )
			: $safe_name;

		$file_array = array(
			'name'     => $final_name,
			'type'     => $detected_mime,
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => strlen( $bytes ),
		);

		$post_data = array(
			'post_author' => get_current_user_id(),
		);
		if ( isset( $upload['title'] ) && is_string( $upload['title'] ) && '' !== trim( $upload['title'] ) ) {
			$post_data['post_title'] = sanitize_text_field( $upload['title'] );
		}
		if ( isset( $upload['caption'] ) && is_string( $upload['caption'] ) && '' !== trim( $upload['caption'] ) ) {
			$post_data['post_excerpt'] = sanitize_text_field( $upload['caption'] );
		}

		$force_private = ( 0 === $parent_id && ! $explicit_public && ! wp_mem_media_uses_wpcom_uploads() );
		$sideload      = static function () use ( $file_array, $parent_id, $post_data ) {
			return media_handle_sideload( $file_array, $parent_id, null, $post_data );
		};
		$att_id = function_exists( 'wp_mem_media_with_private_upload' )
			? wp_mem_media_with_private_upload( $parent_id, $sideload, $force_private )
			: $sideload();
		if ( is_wp_error( $att_id ) ) {
			$err_data   = $att_id->get_error_data();
			$err_status = is_array( $err_data ) && ! empty( $err_data['status'] ) ? (int) $err_data['status'] : 400;
			$err_code   = str_starts_with( (string) $att_id->get_error_code(), 'wp_mem_private_media_' )
				? (string) $att_id->get_error_code()
				: 'wp_mem_mcp_upload_failed';
			return new WP_Error(
				$err_code,
				$att_id->get_error_message(),
				array( 'status' => $err_status )
			);
		}

		if ( isset( $upload['altText'] ) && is_string( $upload['altText'] ) && '' !== trim( $upload['altText'] )
			&& str_starts_with( $detected_mime, 'image/' ) ) {
			update_post_meta( (int) $att_id, '_wp_attachment_image_alt', sanitize_text_field( $upload['altText'] ) );
		}

		$att_post = get_post( (int) $att_id );
		if ( ! ( $att_post instanceof WP_Post ) ) {
			return new WP_Error(
				'wp_mem_mcp_upload_failed',
				__( 'Uploaded attachment could not be loaded.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'post'    => $att_post,
			'payload' => wp_mem_mcp_content_attachment_payload( $att_post, hash( 'sha256', $bytes ) ),
		);
	} finally {
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
	}
}

/**
 * Filter whitespace-only freeform blocks from a parsed block list.
 *
 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_content_compact_blocks( array $blocks ): array {
	$clean = array();
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$name = $block['blockName'] ?? null;
		$html = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		if ( null === $name && '' === trim( $html ) ) {
			continue;
		}
		$clean[] = $block;
	}
	return $clean;
}

/**
 * Serialize a list of top-level blocks into canonical Gutenberg post content.
 *
 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
 * @return string
 */
function wp_mem_mcp_content_serialize_block_list( array $blocks ): string {
	$chunks = array();
	foreach ( $blocks as $block ) {
		$serialized = trim( serialize_block( $block ) );
		if ( '' !== $serialized ) {
			$chunks[] = $serialized;
		}
	}
	return implode( "\n\n", $chunks );
}

/**
 * Insert one or more serialized block strings into an authorized page's post_content.
 *
 * @param WP_Post  $page          Editable workspace page.
 * @param string[] $block_markups Native Gutenberg block strings to insert.
 * @param int|null $position      Optional 0-based top-level block index (null appends).
 * @param string   $insert_mode   One of append, prepend, replace.
 * @return array{page: WP_Post, blockIndex: int, blockCount: int}|WP_Error
 */
function wp_mem_mcp_content_save_inserted_blocks( WP_Post $page, array $block_markups, ?int $position = null, string $insert_mode = 'append' ) {
	$existing = wp_mem_mcp_content_compact_blocks( parse_blocks( (string) $page->post_content ) );
	$new_list = array();
	foreach ( $block_markups as $markup ) {
		$parsed = wp_mem_mcp_content_compact_blocks( parse_blocks( $markup ) );
		foreach ( $parsed as $item ) {
			$new_list[] = $item;
		}
	}

	if ( empty( $new_list ) ) {
		return new WP_Error(
			'wp_mem_mcp_empty_blocks',
			__( 'No valid blocks were provided to insert.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 'replace' === $insert_mode ) {
		$merged      = $new_list;
		$block_index = 0;
	} elseif ( null !== $position ) {
		if ( $position < 0 || $position > count( $existing ) ) {
			return new WP_Error(
				'wp_mem_mcp_invalid_position',
				__( 'Insertion position is out of range for this page.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$block_index = $position;
		$merged      = array_merge(
			array_slice( $existing, 0, $position ),
			$new_list,
			array_slice( $existing, $position )
		);
	} elseif ( 'prepend' === $insert_mode ) {
		$block_index = 0;
		$merged      = array_merge( $new_list, $existing );
	} else {
		$block_index = count( $existing );
		$merged      = array_merge( $existing, $new_list );
	}

	$updated_content = wp_mem_mcp_content_serialize_block_list( $merged );
	$result          = wp_update_post(
		wp_slash(
			array(
				'ID'           => (int) $page->ID,
				'post_content' => $updated_content,
			)
		),
		true
	);

	if ( is_wp_error( $result ) ) {
		return new WP_Error(
			'wp_mem_mcp_save_failed',
			__( 'Could not save blocks to the page.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$reloaded = get_post( (int) $page->ID );
	if ( ! ( $reloaded instanceof WP_Post ) ) {
		return new WP_Error(
			'wp_mem_mcp_save_failed',
			__( 'Updated page could not be reloaded.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$final_blocks = wp_mem_mcp_content_compact_blocks( parse_blocks( (string) $reloaded->post_content ) );

	return array(
		'page'       => $reloaded,
		'blockIndex' => $block_index,
		'blockCount' => count( $final_blocks ),
	);
}

/**
 * Build native Gutenberg core/file block markup matching WordPress 7.2 block validation.
 *
 * Emits inline PDF <object> preview only for PDF attachments when explicitly allowed and the
 * current user holds unfiltered_html (preventing privileged markup or kses validation drift).
 *
 * @param WP_Post              $attachment Accessible attachment post.
 * @param array<string, mixed> $options    Optional label, downloadButtonText, showDownloadButton, displayPreview, previewHeight.
 * @return array{markup: string, label: string, showDownloadButton: bool, displayPreview: bool, downloadUrl: string}
 */
function wp_mem_mcp_content_build_file_block( WP_Post $attachment, array $options = array() ): array {
	$payload = wp_mem_mcp_content_attachment_payload( $attachment );
	$url     = $payload['url'];
	$mime    = $payload['mimeType'];
	$is_pdf  = ( 'application/pdf' === $mime );

	$default_label = '' !== $payload['title'] ? $payload['title'] : $payload['filename'];
	$label         = isset( $options['label'] ) && is_string( $options['label'] ) && '' !== trim( $options['label'] )
		? sanitize_text_field( $options['label'] )
		: $default_label;
	if ( '' === $label ) {
		$label = 'file-' . (int) $attachment->ID;
	}

	$show_download = array_key_exists( 'showDownloadButton', $options ) ? (bool) $options['showDownloadButton'] : true;
	$button_text   = isset( $options['downloadButtonText'] ) && is_string( $options['downloadButtonText'] ) && '' !== trim( $options['downloadButtonText'] )
		? sanitize_text_field( $options['downloadButtonText'] )
		: __( 'Download', 'wp-mem' );

	$can_embed_pdf   = $is_pdf && current_user_can( 'unfiltered_html' );
	$display_preview = false;
	if ( $can_embed_pdf ) {
		$display_preview = array_key_exists( 'displayPreview', $options ) ? (bool) $options['displayPreview'] : true;
	}

	$preview_height = isset( $options['previewHeight'] ) ? (int) $options['previewHeight'] : 600;
	if ( $preview_height < 100 || $preview_height > 2000 ) {
		$preview_height = 600;
	}

	$attrs = array(
		'id'   => (int) $attachment->ID,
		'href' => $url,
	);
	if ( ! $show_download ) {
		$attrs['showDownloadButton'] = false;
	}
	if ( $display_preview ) {
		$attrs['displayPreview'] = true;
		if ( 600 !== $preview_height ) {
			$attrs['previewHeight'] = $preview_height;
		}
	}

	try {
		$suffix = bin2hex( random_bytes( 4 ) );
	} catch ( Exception $e ) {
		$suffix = substr( md5( uniqid( '', true ) ), 0, 8 );
	}
	$file_id = 'wp-block-file--media-' . (int) $attachment->ID . '-' . $suffix;

	$inner = '';
	if ( $display_preview ) {
		$inner .= sprintf(
			'<object class="wp-block-file__embed" data="%1$s" type="application/pdf" style="width:100%%;height:%2$dpx" aria-label="%3$s"></object>',
			esc_url( $url ),
			$preview_height,
			esc_attr( $label )
		);
	}

	$inner .= sprintf(
		'<a id="%1$s" href="%2$s">%3$s</a>',
		esc_attr( $file_id ),
		esc_url( $url ),
		esc_html( $label )
	);

	if ( $show_download ) {
		$inner .= sprintf(
			'<a href="%1$s" class="wp-block-file__button wp-element-button" download aria-describedby="%2$s">%3$s</a>',
			esc_url( $url ),
			esc_attr( $file_id ),
			esc_html( $button_text )
		);
	}

	$markup = sprintf(
		"<!-- wp:file %s -->\n<div class=\"wp-block-file\">%s</div>\n<!-- /wp:file -->",
		wp_json_encode( $attrs ),
		$inner
	);

	return array(
		'markup'             => $markup,
		'label'              => $label,
		'showDownloadButton' => $show_download,
		'displayPreview'     => $display_preview,
		'downloadUrl'        => $url,
	);
}

/**
 * Build native Gutenberg core/image block markup.
 *
 * @param WP_Post     $attachment Accessible image attachment.
 * @param string|null $alt        Optional alt text override.
 * @param string|null $caption    Optional caption text.
 * @return string
 */
function wp_mem_mcp_content_build_image_block( WP_Post $attachment, ?string $alt = null, ?string $caption = null ): string {
	$payload      = wp_mem_mcp_content_attachment_payload( $attachment );
	$resolved_alt = null !== $alt ? sanitize_text_field( $alt ) : $payload['alt'];
	$resolved_cap = null !== $caption ? sanitize_text_field( $caption ) : '';

	$attrs = array(
		'id'              => (int) $attachment->ID,
		'sizeSlug'        => 'large',
		'linkDestination' => 'none',
	);

	$img = sprintf(
		'<img src="%1$s" alt="%2$s" class="wp-image-%3$d"/>',
		esc_url( $payload['url'] ),
		esc_attr( $resolved_alt ),
		(int) $attachment->ID
	);

	$figcap = '' !== $resolved_cap
		? sprintf( '<figcaption class="wp-element-caption">%s</figcaption>', esc_html( $resolved_cap ) )
		: '';

	return sprintf(
		"<!-- wp:image %s -->\n<figure class=\"wp-block-image size-large\">%s%s</figure>\n<!-- /wp:image -->",
		wp_json_encode( $attrs ),
		$img,
		$figcap
	);
}

/**
 * Build native Gutenberg core/gallery block markup with nested core/image blocks.
 *
 * @param WP_Post[]            $attachments Accessible image attachments.
 * @param array<string, mixed> $options     Optional columns, imageCrop, caption.
 * @return string
 */
function wp_mem_mcp_content_build_gallery_block( array $attachments, array $options = array() ): string {
	$attrs   = array( 'linkTo' => 'none' );
	$classes = array( 'wp-block-gallery', 'has-nested-images' );

	if ( isset( $options['columns'] ) ) {
		$columns = (int) $options['columns'];
		if ( $columns >= 1 && $columns <= 8 ) {
			$attrs['columns'] = $columns;
			$classes[]        = 'columns-' . $columns;
		} else {
			$classes[] = 'columns-default';
		}
	} else {
		$classes[] = 'columns-default';
	}

	$image_crop = array_key_exists( 'imageCrop', $options ) ? (bool) $options['imageCrop'] : true;
	if ( $image_crop ) {
		$classes[] = 'is-cropped';
	} else {
		$attrs['imageCrop'] = false;
	}

	$inner_images = array();
	foreach ( $attachments as $att ) {
		$inner_images[] = wp_mem_mcp_content_build_image_block( $att );
	}

	$caption_html = '';
	if ( isset( $options['caption'] ) && is_string( $options['caption'] ) && '' !== trim( $options['caption'] ) ) {
		$caption_html = sprintf(
			'<figcaption class="blocks-gallery-caption wp-element-caption">%s</figcaption>',
			esc_html( sanitize_text_field( $options['caption'] ) )
		);
	}

	return sprintf(
		"<!-- wp:gallery %s -->\n<figure class=\"%s\">%s%s</figure>\n<!-- /wp:gallery -->",
		wp_json_encode( $attrs ),
		esc_attr( implode( ' ', $classes ) ),
		implode( "\n", $inner_images ),
		$caption_html
	);
}

/**
 * Build native Gutenberg core/audio block markup.
 *
 * @param WP_Post              $attachment Accessible audio attachment.
 * @param array<string, mixed> $options    Optional caption, loop, preload.
 * @return string
 */
function wp_mem_mcp_content_build_audio_block( WP_Post $attachment, array $options = array() ): string {
	$payload   = wp_mem_mcp_content_attachment_payload( $attachment );
	$attrs     = array( 'id' => (int) $attachment->ID );
	$html_attr = array( 'controls', sprintf( 'src="%s"', esc_url( $payload['url'] ) ) );

	if ( ! empty( $options['loop'] ) ) {
		$html_attr[] = 'loop';
	}
	if ( isset( $options['preload'] ) && in_array( $options['preload'], array( 'none', 'metadata', 'auto' ), true ) ) {
		$html_attr[] = sprintf( 'preload="%s"', esc_attr( $options['preload'] ) );
	}

	$caption_html = '';
	if ( isset( $options['caption'] ) && is_string( $options['caption'] ) && '' !== trim( $options['caption'] ) ) {
		$caption_html = sprintf(
			'<figcaption class="wp-element-caption">%s</figcaption>',
			esc_html( sanitize_text_field( $options['caption'] ) )
		);
	}

	return sprintf(
		"<!-- wp:audio %s -->\n<figure class=\"wp-block-audio\"><audio %s></audio>%s</figure>\n<!-- /wp:audio -->",
		wp_json_encode( $attrs ),
		implode( ' ', $html_attr ),
		$caption_html
	);
}

/**
 * Build native Gutenberg core/video block markup.
 *
 * @param WP_Post              $attachment Accessible video attachment.
 * @param array<string, mixed> $options    Optional caption, controls, loop, muted, playsInline, preload.
 * @return string
 */
function wp_mem_mcp_content_build_video_block( WP_Post $attachment, array $options = array() ): string {
	$payload   = wp_mem_mcp_content_attachment_payload( $attachment );
	$attrs     = array( 'id' => (int) $attachment->ID );
	$controls  = array_key_exists( 'controls', $options ) ? (bool) $options['controls'] : true;
	$html_attr = array();

	if ( $controls ) {
		$html_attr[] = 'controls';
	} else {
		$attrs['controls'] = false;
	}
	if ( ! empty( $options['loop'] ) ) {
		$html_attr[] = 'loop';
	}
	if ( ! empty( $options['muted'] ) ) {
		$html_attr[] = 'muted';
	}
	if ( ! empty( $options['playsInline'] ) ) {
		$html_attr[] = 'playsinline';
	}
	if ( isset( $options['preload'] ) && in_array( $options['preload'], array( 'none', 'metadata', 'auto' ), true ) ) {
		$html_attr[] = sprintf( 'preload="%s"', esc_attr( $options['preload'] ) );
	}
	$html_attr[] = sprintf( 'src="%s"', esc_url( $payload['url'] ) );

	$caption_html = '';
	if ( isset( $options['caption'] ) && is_string( $options['caption'] ) && '' !== trim( $options['caption'] ) ) {
		$caption_html = sprintf(
			'<figcaption class="wp-element-caption">%s</figcaption>',
			esc_html( sanitize_text_field( $options['caption'] ) )
		);
	}

	return sprintf(
		"<!-- wp:video %s -->\n<figure class=\"wp-block-video\"><video %s></video>%s</figure>\n<!-- /wp:video -->",
		wp_json_encode( $attrs ),
		implode( ' ', $html_attr ),
		$caption_html
	);
}

/**
 * Extract structured descriptors for all persisted media blocks in a readable page.
 *
 * Never discloses metadata from attachments the current viewer cannot access, and uses
 * the same PDF preview validation as the workspace reader so MCP/REST matches what the
 * same account can actually open (#15, #16).
 *
 * @param array<int, array<string, mixed>> $blocks   Parsed blocks.
 * @param array<int, array<string, mixed>> $output   Accumulator list.
 * @param WP_Post|null                     $document Optional readable containing document.
 * @return void
 */
function wp_mem_mcp_content_collect_page_media( array $blocks, array &$output, ?WP_Post $document = null ): void {
	$can_view = static function ( $att_post ) use ( $document ): bool {
		if ( function_exists( 'wp_mem_media_can_view_in_document' ) ) {
			return wp_mem_media_can_view_in_document( $att_post, $document );
		}
		return wp_mem_mcp_content_can_access_attachment( $att_post );
	};

	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
			continue;
		}
		$name  = (string) $block['blockName'];
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$html  = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';

		if ( 'core/image' === $name ) {
			$att_id   = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;
			$att_post = $att_id > 0 ? get_post( $att_id ) : null;
			if ( $att_id > 0 && ! $can_view( $att_post ) ) {
				continue;
			}
			$safe_att = $att_id > 0 ? wp_mem_mcp_content_attachment_payload( $att_post ) : null;

			$src = $safe_att ? $safe_att['url'] : '';
			$alt = $safe_att ? $safe_att['alt'] : '';
			if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
				$proc = new WP_HTML_Tag_Processor( $html );
				if ( $proc->next_tag( 'IMG' ) ) {
					$img_src = $proc->get_attribute( 'src' );
					$img_alt = $proc->get_attribute( 'alt' );
					if ( is_string( $img_src ) && '' !== $img_src && ( ! $safe_att || 'protected' !== $safe_att['storage'] ) ) {
						$src = esc_url_raw( $img_src );
					}
					if ( is_string( $img_alt ) ) {
						$alt = sanitize_text_field( $img_alt );
					}
				}
			}

			$caption = '';
			if ( preg_match( '#<figcaption\b[^>]*>(.*?)</figcaption>#is', $html, $m ) ) {
				$caption = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
			}

			$output[] = array(
				'index'               => count( $output ),
				'blockName'           => 'core/image',
				'kind'                => 'image',
				'display'             => 'inline-image',
				'attachmentId'        => $att_id,
				'attachmentIds'       => $att_id > 0 ? array( $att_id ) : array(),
				'url'                 => $src,
				'filename'            => $safe_att ? $safe_att['filename'] : wp_basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ),
				'mimeType'            => $safe_att ? $safe_att['mimeType'] : '',
				'alt'                 => $alt,
				'caption'             => $caption,
				'label'               => '',
				'downloadUrl'         => '',
				'previewUrl'          => '',
				'downloadable'        => false,
				'showDownloadButton'  => false,
				'displayPreview'      => false,
				'controls'            => false,
				'storage'             => $safe_att ? $safe_att['storage'] : 'external',
				'isPrivate'           => $safe_att ? $safe_att['isPrivate'] : false,
				'publiclyRetrievable' => $safe_att ? $safe_att['publiclyRetrievable'] : true,
				'sizeBytes'           => $safe_att ? $safe_att['sizeBytes'] : 0,
				'sha256'              => $safe_att ? $safe_att['sha256'] : '',
				'items'               => array(),
			);
			continue;
		}

		if ( 'core/gallery' === $name ) {
			$items        = array();
			$att_ids      = array();
			$any_private  = false;
			$any_public   = false;
			$inner        = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
			foreach ( $inner as $child ) {
				if ( ! is_array( $child ) || 'core/image' !== ( $child['blockName'] ?? '' ) ) {
					continue;
				}
				$child_attrs = isset( $child['attrs'] ) && is_array( $child['attrs'] ) ? $child['attrs'] : array();
				$child_html  = isset( $child['innerHTML'] ) && is_string( $child['innerHTML'] ) ? $child['innerHTML'] : '';
				$cid         = isset( $child_attrs['id'] ) ? absint( $child_attrs['id'] ) : 0;
				$cpost       = $cid > 0 ? get_post( $cid ) : null;
				if ( $cid > 0 && ! $can_view( $cpost ) ) {
					continue;
				}
				$csafe = $cid > 0 ? wp_mem_mcp_content_attachment_payload( $cpost ) : null;

				$csrc = $csafe ? $csafe['url'] : '';
				$calt = $csafe ? $csafe['alt'] : '';
				if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
					$proc = new WP_HTML_Tag_Processor( $child_html );
					if ( $proc->next_tag( 'IMG' ) ) {
						$img_src = $proc->get_attribute( 'src' );
						$img_alt = $proc->get_attribute( 'alt' );
						if ( is_string( $img_src ) && '' !== $img_src && ( ! $csafe || 'protected' !== $csafe['storage'] ) ) {
							$csrc = esc_url_raw( $img_src );
						}
						if ( is_string( $img_alt ) ) {
							$calt = sanitize_text_field( $img_alt );
						}
					}
				}
				if ( $cid > 0 ) {
					$att_ids[] = $cid;
				}
				if ( $csafe && $csafe['isPrivate'] ) {
					$any_private = true;
				} else {
					$any_public = true;
				}
				$items[] = array(
					'attachmentId' => $cid,
					'url'          => $csrc,
					'alt'          => $calt,
					'mimeType'     => $csafe ? $csafe['mimeType'] : '',
				);
			}

			if ( empty( $items ) && ! empty( $inner ) ) {
				continue;
			}

			$caption = '';
			if ( preg_match( '#<figcaption\b[^>]*>(.*?)</figcaption>#is', $html, $m ) ) {
				$caption = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
			}

			$gallery_private = $any_private && ! $any_public;
			$output[] = array(
				'index'               => count( $output ),
				'blockName'           => 'core/gallery',
				'kind'                => 'gallery',
				'display'             => 'image-grid',
				'attachmentId'        => 0,
				'attachmentIds'       => $att_ids,
				'url'                 => '',
				'filename'            => '',
				'mimeType'            => '',
				'alt'                 => '',
				'caption'             => $caption,
				'label'               => '',
				'downloadUrl'         => '',
				'previewUrl'          => '',
				'downloadable'        => false,
				'showDownloadButton'  => false,
				'displayPreview'      => false,
				'controls'            => false,
				'storage'             => $gallery_private ? 'protected' : 'public',
				'isPrivate'           => $gallery_private,
				'publiclyRetrievable' => ! $gallery_private,
				'sizeBytes'           => 0,
				'sha256'              => '',
				'items'               => $items,
			);
			continue;
		}

		if ( 'core/file' === $name ) {
			$att_id   = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;
			$att_post = $att_id > 0 ? get_post( $att_id ) : null;
			if ( $att_id > 0 && ! $can_view( $att_post ) ) {
				continue;
			}
			$safe_att = $att_id > 0 ? wp_mem_mcp_content_attachment_payload( $att_post ) : null;

			$href = $safe_att
				? $safe_att['url']
				: ( isset( $attrs['href'] ) && is_string( $attrs['href'] ) ? esc_url_raw( $attrs['href'] ) : '' );
			$download_url = $safe_att ? $safe_att['downloadUrl'] : $href;
			$mime         = $safe_att ? $safe_att['mimeType'] : '';
			if ( '' === $mime && preg_match( '/\.pdf(?:[?#]|$)/i', $href ) ) {
				$mime = 'application/pdf';
			}

			$label = '';
			if ( preg_match( '#<a\b(?![^>]*\bdownload\b)[^>]*>(.*?)</a>#is', $html, $m ) ) {
				$label = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
			}
			$show_download = ! array_key_exists( 'showDownloadButton', $attrs ) || (bool) $attrs['showDownloadButton'];

			if ( function_exists( 'wp_mem_media_validate_file_preview' ) ) {
				$preview_check   = wp_mem_media_validate_file_preview( $block, $document );
				$display_preview = ! empty( $preview_check['allowed'] );
			} else {
				$display_preview = ! empty( $attrs['displayPreview'] ) && false !== stripos( $html, '<object' ) && 'application/pdf' === $mime;
			}

			$output[] = array(
				'index'               => count( $output ),
				'blockName'           => 'core/file',
				'kind'                => 'file',
				'display'             => $display_preview ? 'inline-pdf' : 'download-link',
				'attachmentId'        => $att_id,
				'attachmentIds'       => $att_id > 0 ? array( $att_id ) : array(),
				'url'                 => $href,
				'filename'            => $safe_att ? $safe_att['filename'] : wp_basename( (string) wp_parse_url( $href, PHP_URL_PATH ) ),
				'mimeType'            => $mime,
				'alt'                 => '',
				'caption'             => '',
				'label'               => $label,
				'downloadUrl'         => $download_url,
				'previewUrl'          => $display_preview ? $href : '',
				'downloadable'        => true,
				'showDownloadButton'  => $show_download,
				'displayPreview'      => $display_preview,
				'controls'            => false,
				'storage'             => $safe_att ? $safe_att['storage'] : 'external',
				'isPrivate'           => $safe_att ? $safe_att['isPrivate'] : false,
				'publiclyRetrievable' => $safe_att ? $safe_att['publiclyRetrievable'] : true,
				'sizeBytes'           => $safe_att ? $safe_att['sizeBytes'] : 0,
				'sha256'              => $safe_att ? $safe_att['sha256'] : '',
				'items'               => array(),
			);
			continue;
		}

		if ( 'core/audio' === $name || 'core/video' === $name ) {
			$kind     = 'core/audio' === $name ? 'audio' : 'video';
			$tag      = strtoupper( $kind );
			$att_id   = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;
			$att_post = $att_id > 0 ? get_post( $att_id ) : null;
			if ( $att_id > 0 && ! $can_view( $att_post ) ) {
				continue;
			}
			$safe_att = $att_id > 0 ? wp_mem_mcp_content_attachment_payload( $att_post ) : null;

			$src          = $safe_att ? $safe_att['url'] : '';
			$has_controls = ! array_key_exists( 'controls', $attrs ) || (bool) $attrs['controls'];
			if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
				$proc = new WP_HTML_Tag_Processor( $html );
				if ( $proc->next_tag( $tag ) ) {
					$media_src = $proc->get_attribute( 'src' );
					if ( is_string( $media_src ) && '' !== $media_src && ( ! $safe_att || 'protected' !== $safe_att['storage'] ) ) {
						$src = esc_url_raw( $media_src );
					}
					$has_controls = null !== $proc->get_attribute( 'controls' );
				}
			}

			$caption = '';
			if ( preg_match( '#<figcaption\b[^>]*>(.*?)</figcaption>#is', $html, $m ) ) {
				$caption = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
			}

			$output[] = array(
				'index'               => count( $output ),
				'blockName'           => $name,
				'kind'                => $kind,
				'display'             => 'audio' === $kind ? 'audio-player' : 'video-player',
				'attachmentId'        => $att_id,
				'attachmentIds'       => $att_id > 0 ? array( $att_id ) : array(),
				'url'                 => $src,
				'filename'            => $safe_att ? $safe_att['filename'] : wp_basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ),
				'mimeType'            => $safe_att ? $safe_att['mimeType'] : '',
				'alt'                 => '',
				'caption'             => $caption,
				'label'               => '',
				'downloadUrl'         => '',
				'previewUrl'          => '',
				'downloadable'        => false,
				'showDownloadButton'  => false,
				'displayPreview'      => false,
				'controls'            => $has_controls,
				'storage'             => $safe_att ? $safe_att['storage'] : 'external',
				'isPrivate'           => $safe_att ? $safe_att['isPrivate'] : false,
				'publiclyRetrievable' => $safe_att ? $safe_att['publiclyRetrievable'] : true,
				'sizeBytes'           => $safe_att ? $safe_att['sizeBytes'] : 0,
				'sha256'              => $safe_att ? $safe_att['sha256'] : '',
				'items'               => array(),
			);
			continue;
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			wp_mem_mcp_content_collect_page_media( $block['innerBlocks'], $output, $document );
		}
	}
}

/**
 * Build the current authenticated user's high-contrast preference payload (#18).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_content_contrast_payload(): array {
	$user_id = get_current_user_id();
	$enabled = function_exists( 'wp_mem_feature_18_is_high_contrast_enabled' )
		? (bool) wp_mem_feature_18_is_high_contrast_enabled( $user_id )
		: ( '1' === (string) get_user_option( 'wp_mem_high_contrast', $user_id ) );

	$tokens = function_exists( 'wp_mem_feature_18_get_tokens' )
		? wp_mem_feature_18_get_tokens()
		: array(
			'text'                => '#000000',
			'background'          => '#ffffff',
			'link'                => '#0000cc',
			'linkUnderline'       => true,
			'selectionText'       => '#ffffff',
			'selectionBackground' => '#000000',
			'focusOutline'        => '3px solid #000000',
			'menuBorder'          => '2px solid #000000',
			'controlBorder'       => '2px solid #000000',
		);

	return array(
		'enabled'               => $enabled,
		'mode'                  => $enabled ? 'high-contrast' : 'standard',
		'scope'                 => 'user-site',
		'appliesTo'             => array( 'workspace-reading', 'embedded-editor' ),
		'systemModeInteraction' => 'Stored per user per site without changing page content. In the browser, high-contrast styling activates when either this explicit preference is enabled or the operating system/browser reports prefers-contrast: more or forced-colors: active. Setting enabled to false restores standard mode unless a system contrast mode is active.',
		'tokens'                => $tokens,
	);
}

/**
 * Check whether a post is a live unsynced WordPress pattern (wp_block).
 *
 * @param mixed $post Candidate WP_Post or ID.
 * @return bool
 */
function wp_mem_mcp_content_is_unsynced_pattern( $post ): bool {
	$pattern = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
	if ( ! ( $pattern instanceof WP_Post ) || 'wp_block' !== $pattern->post_type ) {
		return false;
	}
	if ( ! in_array( $pattern->post_status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
		return false;
	}
	return 'unsynced' === (string) get_post_meta( $pattern->ID, 'wp_pattern_sync_status', true );
}

/**
 * Check whether the current user may list reusable unsynced patterns.
 *
 * @return bool
 */
function wp_mem_mcp_content_can_list_patterns(): bool {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}
	$type = get_post_type_object( 'wp_block' );
	return $type && ! empty( $type->cap->read ) && current_user_can( $type->cap->read );
}

/**
 * Check whether the current user can read a specific unsynced pattern.
 *
 * @param mixed $post Candidate WP_Post or pattern ID.
 * @return bool
 */
function wp_mem_mcp_content_can_read_pattern( $post ): bool {
	if ( ! wp_mem_mcp_content_can_list_patterns() ) {
		return false;
	}
	$pattern = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
	if ( ! wp_mem_mcp_content_is_unsynced_pattern( $pattern ) ) {
		return false;
	}
	if ( ! empty( $pattern->post_password ) && ! current_user_can( 'edit_post', $pattern->ID ) ) {
		if ( ! function_exists( 'post_password_required' ) || post_password_required( $pattern ) ) {
			return false;
		}
	}
	if ( in_array( $pattern->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return current_user_can( 'edit_post', $pattern->ID );
	}
	return current_user_can( 'read_post', $pattern->ID );
}

/**
 * Check whether the current user can create unsynced WordPress patterns.
 *
 * @return bool
 */
function wp_mem_mcp_content_can_create_pattern(): bool {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}
	$type = get_post_type_object( 'wp_block' );
	return $type && ! empty( $type->cap->create_posts ) && current_user_can( $type->cap->create_posts );
}

/**
 * Check whether the current user can edit a specific unsynced pattern.
 *
 * @param mixed $post Candidate WP_Post or pattern ID.
 * @return bool
 */
function wp_mem_mcp_content_can_edit_pattern( $post ): bool {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}
	$pattern = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
	if ( ! wp_mem_mcp_content_is_unsynced_pattern( $pattern ) ) {
		return false;
	}
	return current_user_can( 'edit_post', $pattern->ID );
}

/**
 * Generate a fresh persistent wp-mem block ID.
 *
 * @return string
 */
function wp_mem_mcp_content_generate_block_id(): string {
	if ( function_exists( 'wp_mem_feature_27_generate_block_id' ) ) {
		return (string) wp_mem_feature_27_generate_block_id();
	}
	try {
		return 'b-' . bin2hex( random_bytes( 5 ) );
	} catch ( Exception $e ) {
		return 'b-' . substr( md5( uniqid( '', true ) ), 0, 10 );
	}
}

/**
 * Recursively reject unsafe URI schemes or script tags inside parsed block JSON attributes.
 *
 * @param array<string|int, mixed> $attrs Block attributes array.
 * @return bool True when all attribute values are safe.
 */
function wp_mem_mcp_content_attrs_are_safe( array $attrs ): bool {
	foreach ( $attrs as $value ) {
		if ( is_array( $value ) ) {
			if ( ! wp_mem_mcp_content_attrs_are_safe( $value ) ) {
				return false;
			}
			continue;
		}
		if ( ! is_string( $value ) ) {
			continue;
		}
		$trimmed = ltrim( $value );
		if ( preg_match( '/^(?:javascript|vbscript|data)\s*:/i', $trimmed )
			|| preg_match( '/<\s*(?:script|iframe|object|embed|svg)\b/i', $value ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Check whether a markup fragment contains disallowed privileged tags, event handlers,
 * or unsafe URI schemes.
 *
 * @param string $html         Candidate HTML fragment.
 * @param bool   $allow_object Whether to allow `<object>` tags (solely for validated PDF core/file blocks).
 * @return bool True when disallowed markup is detected.
 */
function wp_mem_mcp_content_has_disallowed_markup( string $html, bool $allow_object = false ): bool {
	$tags = $allow_object
		? 'script|iframe|frame|frameset|embed|applet|svg|math|style|form|input|textarea|select|meta|link|base|template'
		: 'script|iframe|frame|frameset|object|embed|applet|svg|math|style|form|input|textarea|select|meta|link|base|template';

	if ( preg_match( '/<\s*(?:' . $tags . ')\b/i', $html ) ) {
		return true;
	}
	if ( preg_match( '/<[^>]+\bon[a-z]+\s*=/i', $html ) ) {
		return true;
	}
	if ( preg_match( '/\b(?:href|src|action|formaction|data|xlink:href)\s*=\s*["\']?\s*(?:javascript|vbscript|data)\s*:/i', $html ) ) {
		return true;
	}
	return false;
}

/**
 * Verify that a candidate HTTP(S) URL matches a verified WordPress attachment URL.
 *
 * @param string $candidate      Candidate URL from block attributes or markup.
 * @param string $attachment_url Authoritative attachment URL from wp_get_attachment_url().
 * @return bool
 */
function wp_mem_mcp_content_urls_match_attachment( string $candidate, string $attachment_url ): bool {
	$candidate_parts  = wp_parse_url( html_entity_decode( trim( $candidate ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	$attachment_parts = wp_parse_url( trim( $attachment_url ) );
	if ( ! is_array( $candidate_parts ) || ! is_array( $attachment_parts ) ) {
		return false;
	}

	$c_scheme = strtolower( (string) ( $candidate_parts['scheme'] ?? '' ) );
	$a_scheme = strtolower( (string) ( $attachment_parts['scheme'] ?? '' ) );
	if ( ! in_array( $c_scheme, array( 'http', 'https' ), true ) || ! in_array( $a_scheme, array( 'http', 'https' ), true ) ) {
		return false;
	}

	$c_host = strtolower( (string) ( $candidate_parts['host'] ?? '' ) );
	$a_host = strtolower( (string) ( $attachment_parts['host'] ?? '' ) );
	if ( '' === $c_host || $c_host !== $a_host ) {
		return false;
	}

	$c_port = isset( $candidate_parts['port'] ) ? (int) $candidate_parts['port'] : ( 'https' === $c_scheme ? 443 : 80 );
	$a_port = isset( $attachment_parts['port'] ) ? (int) $attachment_parts['port'] : ( 'https' === $a_scheme ? 443 : 80 );
	if ( $c_port !== $a_port ) {
		return false;
	}

	$c_path = (string) ( $candidate_parts['path'] ?? '' );
	$a_path = (string) ( $attachment_parts['path'] ?? '' );
	if ( '' === $c_path || $c_path !== $a_path ) {
		return false;
	}

	$c_query = (string) ( $candidate_parts['query'] ?? '' );
	$a_query = (string) ( $attachment_parts['query'] ?? '' );
	return $c_query === $a_query;
}

/**
 * Validate a core/file PDF embed <object> inline style attribute and return its height in pixels.
 *
 * Permits only width:100% and height:<100..2000>px declarations.
 *
 * @param string $style Raw style attribute string.
 * @return int|false Validated height in pixels (default 600 if height omitted) or false if invalid.
 */
function wp_mem_mcp_content_parse_pdf_embed_style( string $style ) {
	$trimmed = trim( $style );
	if ( '' === $trimmed ) {
		return 600;
	}

	$height = 600;
	foreach ( explode( ';', $trimmed ) as $declaration ) {
		$decl = trim( $declaration );
		if ( '' === $decl ) {
			continue;
		}
		$parts = explode( ':', $decl, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		$prop = strtolower( trim( $parts[0] ) );
		$val  = strtolower( trim( $parts[1] ) );
		if ( 'width' === $prop ) {
			if ( '100%' !== $val ) {
				return false;
			}
		} elseif ( 'height' === $prop ) {
			if ( ! preg_match( '/^(\d{3,4})px$/', $val, $m ) ) {
				return false;
			}
			$parsed_height = (int) $m[1];
			if ( $parsed_height < 100 || $parsed_height > 2000 ) {
				return false;
			}
			$height = $parsed_height;
		} else {
			return false;
		}
	}

	return $height;
}

/**
 * Validate and normalize a parsed core/file block for safe reusable page template storage (#19).
 *
 * Supports legitimate WordPress core PDF File blocks (including their default inline <object>
 * preview) strictly when backed by an accessible application/pdf attachment whose URL matches
 * the embed data attribute, while keeping arbitrary embedded markup disallowed.
 *
 * @param array<string, mixed> $block        Parsed core/file block.
 * @param array<string, mixed> $allowed_html Allowed HTML map from wp_kses_allowed_html('post').
 * @param string[]             $protocols    Allowed URL protocols.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_content_validate_file_block( array $block, array $allowed_html, array $protocols ) {
	if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		return new WP_Error(
			'wp_mem_mcp_unsafe_markup',
			__( 'File blocks in templates cannot contain nested inner blocks.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$html       = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
	$raw_chunks = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array( $html );

	if ( wp_mem_mcp_content_has_disallowed_markup( $html, true ) ) {
		return new WP_Error(
			'wp_mem_mcp_unsafe_markup',
			__( 'Template content contains disallowed or privileged markup.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	foreach ( $raw_chunks as $chunk ) {
		if ( is_string( $chunk ) && wp_mem_mcp_content_has_disallowed_markup( $chunk, true ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Template content contains disallowed or privileged markup.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	$att_id = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;
	$att_post = null;
	if ( $att_id > 0 ) {
		$att_post = get_post( $att_id );
		if ( ! wp_mem_mcp_content_can_access_attachment( $att_post ) ) {
			return new WP_Error(
				'wp_mem_mcp_media_forbidden',
				__( 'Template references a media attachment that is not accessible.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	$has_object      = (bool) preg_match( '/<\s*object\b/i', $html );
	$display_preview = ! empty( $attrs['displayPreview'] );

	if ( ! $has_object && ! $display_preview ) {
		$new_content = array();
		foreach ( $raw_chunks as $chunk ) {
			$new_content[] = null === $chunk ? null : wp_kses( (string) $chunk, $allowed_html, $protocols );
		}
		$block['innerContent'] = $new_content;
		$block['innerHTML']    = wp_kses( $html, $allowed_html, $protocols );
		return $block;
	}

	// Inline PDF preview requires a checked, accessible application/pdf attachment.
	if ( $att_id <= 0 || ! ( $att_post instanceof WP_Post ) ) {
		return new WP_Error(
			'wp_mem_mcp_unsafe_markup',
			__( 'Inline PDF previews in templates must reference an accessible WordPress PDF attachment.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$att_mime = strtolower( trim( (string) get_post_mime_type( $att_post ) ) );
	if ( 'application/pdf' !== $att_mime ) {
		return new WP_Error(
			'wp_mem_mcp_unsafe_markup',
			__( 'Inline previews in templates are only supported for PDF attachments.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$att_url = wp_get_attachment_url( $att_post->ID );
	if ( ! is_string( $att_url ) || '' === trim( $att_url ) ) {
		return new WP_Error(
			'wp_mem_mcp_media_unavailable',
			__( 'The referenced PDF attachment has no usable URL.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	$att_url = esc_url_raw( $att_url );

	if ( isset( $attrs['href'] ) && is_string( $attrs['href'] ) && '' !== trim( $attrs['href'] ) ) {
		if ( ! wp_mem_mcp_content_urls_match_attachment( $attrs['href'], $att_url ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'PDF File block href does not match the referenced media attachment.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	$preview_height = isset( $attrs['previewHeight'] ) ? (int) $attrs['previewHeight'] : 600;
	if ( $preview_height < 100 || $preview_height > 2000 ) {
		$preview_height = 600;
	}

	$aria_label = '';
	if ( $has_object ) {
		$open_count  = preg_match_all( '/<\s*object\b/i', $html );
		$close_count = preg_match_all( '/<\s*\/\s*object\s*>/i', $html );
		if ( 1 !== $open_count || 1 !== $close_count || ! preg_match( '/<object\b[^>]*>\s*<\/object>/i', $html, $obj_match ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'PDF File block contains malformed or non-empty embedded object markup.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$obj_tag = $obj_match[0];
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Could not verify embedded PDF markup safely.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$proc = new WP_HTML_Tag_Processor( $obj_tag );
		if ( ! $proc->next_tag( 'OBJECT' ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Could not inspect PDF object markup.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$allowed_obj_attrs = array( 'class', 'data', 'type', 'style', 'aria-label' );
		if ( method_exists( $proc, 'get_attribute_names_with_prefix' ) ) {
			$seen_attrs = $proc->get_attribute_names_with_prefix( '' );
			if ( is_array( $seen_attrs ) ) {
				foreach ( $seen_attrs as $attr_name ) {
					if ( ! in_array( strtolower( (string) $attr_name ), $allowed_obj_attrs, true ) ) {
						return new WP_Error(
							'wp_mem_mcp_unsafe_markup',
							__( 'PDF preview object contains disallowed attributes.', 'wp-mem' ),
							array( 'status' => 400 )
						);
					}
				}
			}
		}

		$obj_type  = strtolower( trim( (string) $proc->get_attribute( 'type' ) ) );
		$obj_class = trim( (string) $proc->get_attribute( 'class' ) );
		$obj_data  = (string) $proc->get_attribute( 'data' );
		$obj_style = $proc->get_attribute( 'style' );
		$obj_label = $proc->get_attribute( 'aria-label' );

		if ( 'application/pdf' !== $obj_type ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Embedded object type must be application/pdf.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$class_tokens = preg_split( '/\s+/', $obj_class, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $class_tokens ) || ! in_array( 'wp-block-file__embed', $class_tokens, true ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Embedded PDF object must use the core wp-block-file__embed class.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		foreach ( $class_tokens as $token ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $token ) ) {
				return new WP_Error(
					'wp_mem_mcp_unsafe_markup',
					__( 'Embedded PDF object contains invalid class names.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
		}

		if ( '' === trim( $obj_data ) || ! wp_mem_mcp_content_urls_match_attachment( $obj_data, $att_url ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Embedded PDF object data URL does not match the referenced PDF attachment.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( is_string( $obj_style ) ) {
			$parsed_height = wp_mem_mcp_content_parse_pdf_embed_style( $obj_style );
			if ( false === $parsed_height ) {
				return new WP_Error(
					'wp_mem_mcp_unsafe_markup',
					__( 'Embedded PDF object contains disallowed inline CSS.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$preview_height = $parsed_height;
		}

		if ( is_string( $obj_label ) ) {
			$aria_label = sanitize_text_field( html_entity_decode( $obj_label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
	}

	// Sanitize the non-object portions to extract filename link and download button labels safely.
	$without_object = (string) preg_replace( '/<object\b[^>]*>\s*<\/object>/i', '', $html );
	$safe_rest      = wp_kses( $without_object, $allowed_html, $protocols );

	$att_payload   = wp_mem_mcp_content_attachment_payload( $att_post );
	$default_label = '' !== $att_payload['title'] ? $att_payload['title'] : $att_payload['filename'];
	$has_filename  = false;
	$label         = '';
	$text_href     = $att_url;
	$text_target   = '';
	$file_id       = '';
	$button_text   = __( 'Download', 'wp-mem' );

	if ( preg_match( '/<a\b(?![^>]*\bwp-block-file__button\b)(?![^>]*\bdownload\b)([^>]*)>(.*?)<\/a>/is', $safe_rest, $link_match ) ) {
		$has_filename = true;
		$label        = sanitize_text_field( trim( html_entity_decode( wp_strip_all_tags( $link_match[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$link_proc    = new WP_HTML_Tag_Processor( $link_match[0] );
		if ( $link_proc->next_tag( 'A' ) ) {
			$cand_href   = (string) $link_proc->get_attribute( 'href' );
			$cand_id     = (string) $link_proc->get_attribute( 'id' );
			$cand_target = (string) $link_proc->get_attribute( 'target' );
			if ( '' !== trim( $cand_href ) ) {
				$att_page_url = (string) get_attachment_link( $att_post->ID );
				$matches_file = wp_mem_mcp_content_urls_match_attachment( $cand_href, $att_url );
				$matches_page = '' !== $att_page_url && wp_mem_mcp_content_urls_match_attachment( $cand_href, $att_page_url );
				if ( ! $matches_file && ! $matches_page ) {
					return new WP_Error(
						'wp_mem_mcp_unsafe_markup',
						__( 'PDF File block link target does not match the referenced attachment.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
				$text_href = $matches_page ? esc_url_raw( $att_page_url ) : $att_url;
			}
			if ( preg_match( '/^wp-block-file--media-[A-Za-z0-9_-]{1,64}$/', $cand_id ) ) {
				$file_id = $cand_id;
			}
			if ( '_blank' === $cand_target ) {
				$text_target = '_blank';
			}
		}
	} elseif ( '' === trim( $safe_rest ) ) {
		$has_filename = true;
		$label        = $default_label;
	}

	if ( isset( $attrs['textLinkHref'] ) && is_string( $attrs['textLinkHref'] ) && '' !== trim( $attrs['textLinkHref'] ) ) {
		$att_page_url = (string) get_attachment_link( $att_post->ID );
		$matches_file = wp_mem_mcp_content_urls_match_attachment( $attrs['textLinkHref'], $att_url );
		$matches_page = '' !== $att_page_url && wp_mem_mcp_content_urls_match_attachment( $attrs['textLinkHref'], $att_page_url );
		if ( ! $matches_file && ! $matches_page ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'PDF File block textLinkHref does not match the referenced attachment.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$text_href = $matches_page ? esc_url_raw( $att_page_url ) : $att_url;
	}

	if ( preg_match( '/<a\b[^>]*\bwp-block-file__button\b[^>]*>(.*?)<\/a>/is', $safe_rest, $btn_match ) ) {
		$extracted_btn = sanitize_text_field( trim( html_entity_decode( wp_strip_all_tags( $btn_match[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( '' !== $extracted_btn ) {
			$button_text = $extracted_btn;
		}
	}

	$show_download = array_key_exists( 'showDownloadButton', $attrs )
		? (bool) $attrs['showDownloadButton']
		: ( false !== strpos( $safe_rest, 'wp-block-file__button' ) || '' === trim( $safe_rest ) );

	if ( '' === $file_id && $has_filename ) {
		try {
			$suffix = bin2hex( random_bytes( 4 ) );
		} catch ( Exception $e ) {
			$suffix = substr( md5( uniqid( '', true ) ), 0, 8 );
		}
		$file_id = 'wp-block-file--media-' . $att_id . '-' . $suffix;
	}

	// Preserve inline PDF <object> preview only when the caller holds unfiltered_html;
	// otherwise normalize to the safe core/file download-link equivalent without kses drift.
	$emit_preview = ( $display_preview || $has_object ) && current_user_can( 'unfiltered_html' );
	if ( '' === $aria_label ) {
		$aria_label = '' !== $label ? $label : ( '' !== $default_label ? $default_label : 'PDF embed' );
	}

	$clean_attrs = array(
		'id'   => $att_id,
		'href' => $att_url,
	);
	if ( $text_href !== $att_url ) {
		$clean_attrs['textLinkHref'] = $text_href;
	}
	if ( '_blank' === $text_target ) {
		$clean_attrs['textLinkTarget'] = '_blank';
	}
	if ( ! $show_download ) {
		$clean_attrs['showDownloadButton'] = false;
	}
	if ( $emit_preview ) {
		$clean_attrs['displayPreview'] = true;
		if ( 600 !== $preview_height ) {
			$clean_attrs['previewHeight'] = $preview_height;
		}
	}

	$wrapper_classes = array( 'wp-block-file' );
	if ( isset( $attrs['align'] ) && is_string( $attrs['align'] ) && in_array( $attrs['align'], array( 'left', 'right', 'center', 'wide', 'full' ), true ) ) {
		$clean_attrs['align'] = $attrs['align'];
		$wrapper_classes[]    = 'align' . $attrs['align'];
	}
	if ( isset( $attrs['className'] ) && is_string( $attrs['className'] ) ) {
		$extra_classes = array();
		foreach ( preg_split( '/\s+/', trim( $attrs['className'] ), -1, PREG_SPLIT_NO_EMPTY ) as $cls ) {
			$safe_cls = sanitize_html_class( $cls );
			if ( '' !== $safe_cls ) {
				$extra_classes[]   = $safe_cls;
				$wrapper_classes[] = $safe_cls;
			}
		}
		if ( ! empty( $extra_classes ) ) {
			$clean_attrs['className'] = implode( ' ', $extra_classes );
		}
	}
	$wrapper_id_attr = '';
	if ( isset( $attrs['anchor'] ) && is_string( $attrs['anchor'] ) ) {
		$safe_anchor = sanitize_html_class( trim( $attrs['anchor'] ) );
		if ( '' !== $safe_anchor ) {
			$clean_attrs['anchor'] = $safe_anchor;
			$wrapper_id_attr       = ' id="' . esc_attr( $safe_anchor ) . '"';
		}
	}
	if ( isset( $attrs['wpMemBlockId'] ) && is_string( $attrs['wpMemBlockId'] ) && '' !== trim( $attrs['wpMemBlockId'] ) ) {
		$clean_attrs['wpMemBlockId'] = sanitize_html_class( trim( $attrs['wpMemBlockId'] ) );
	}

	$inner = '';
	if ( $emit_preview ) {
		$inner .= sprintf(
			'<object class="wp-block-file__embed" data="%1$s" type="application/pdf" style="width:100%%;height:%2$dpx" aria-label="%3$s"></object>',
			esc_url( $att_url ),
			$preview_height,
			esc_attr( $aria_label )
		);
	}
	if ( $has_filename && '' !== $label ) {
		$target_attrs = '_blank' === $text_target ? ' target="_blank" rel="noreferrer noopener"' : '';
		$inner       .= sprintf(
			'<a id="%1$s" href="%2$s"%3$s>%4$s</a>',
			esc_attr( $file_id ),
			esc_url( $text_href ),
			$target_attrs,
			esc_html( $label )
		);
	}
	if ( $show_download ) {
		$described_by = ( $has_filename && '' !== $label && '' !== $file_id )
			? ' aria-describedby="' . esc_attr( $file_id ) . '"'
			: '';
		$inner       .= sprintf(
			'<a href="%1$s" class="wp-block-file__button wp-element-button" download%2$s>%3$s</a>',
			esc_url( $att_url ),
			$described_by,
			esc_html( $button_text )
		);
	}

	$rebuilt_html = sprintf(
		'<div%1$s class="%2$s">%3$s</div>',
		$wrapper_id_attr,
		esc_attr( implode( ' ', array_unique( $wrapper_classes ) ) ),
		$inner
	);

	return array(
		'blockName'    => 'core/file',
		'attrs'        => $clean_attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $rebuilt_html,
		'innerContent' => array( $rebuilt_html ),
	);
}

/**
 * Validate and sanitize parsed blocks for safe unsynced template storage.
 *
 * Rejects privileged/dangerous block types, embedded scripts/frames/objects/event handlers,
 * unsafe URI schemes, synced pattern references, and inaccessible media attachment IDs.
 * Supports legitimate core/file PDF blocks backed by checked PDF attachments (#19).
 *
 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function wp_mem_mcp_content_sanitize_template_blocks( array $blocks ) {
	$disallowed_blocks = array(
		'core/html',
		'core/shortcode',
		'core/block',
		'core/embed',
		'core/freeform',
	);
	$media_blocks      = array(
		'core/image',
		'core/file',
		'core/audio',
		'core/video',
	);
	$allowed_html      = wp_kses_allowed_html( 'post' );
	$protocols         = array( 'http', 'https', 'mailto', 'tel' );
	$sanitized         = array();

	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$name = $block['blockName'] ?? null;
		$html = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		if ( null === $name ) {
			if ( '' === trim( $html ) ) {
				continue;
			}
			return new WP_Error(
				'wp_mem_mcp_invalid_blocks',
				__( 'Template content must consist of native Gutenberg blocks rather than raw HTML.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$name = (string) $name;
		if ( in_array( $name, $disallowed_blocks, true ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Template content cannot include raw HTML, shortcodes, external embeds, or synced pattern references.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		if ( ! wp_mem_mcp_content_attrs_are_safe( $attrs ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Template block attributes contain disallowed URI schemes or markup.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( 'core/file' === $name ) {
			$validated_file = wp_mem_mcp_content_validate_file_block( $block, $allowed_html, $protocols );
			if ( is_wp_error( $validated_file ) ) {
				return $validated_file;
			}
			$sanitized[] = $validated_file;
			continue;
		}

		if ( in_array( $name, $media_blocks, true ) && isset( $attrs['id'] ) && absint( $attrs['id'] ) > 0 ) {
			if ( ! wp_mem_mcp_content_can_access_attachment( absint( $attrs['id'] ) ) ) {
				return new WP_Error(
					'wp_mem_mcp_media_forbidden',
					__( 'Template references a media attachment that is not accessible.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
		}

		if ( wp_mem_mcp_content_has_disallowed_markup( $html, false ) ) {
			return new WP_Error(
				'wp_mem_mcp_unsafe_markup',
				__( 'Template content contains disallowed or privileged markup.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$new_content = array();
		$raw_chunks  = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array();
		foreach ( $raw_chunks as $chunk ) {
			if ( null === $chunk ) {
				$new_content[] = null;
				continue;
			}
			$chunk_str = (string) $chunk;
			if ( wp_mem_mcp_content_has_disallowed_markup( $chunk_str, false ) ) {
				return new WP_Error(
					'wp_mem_mcp_unsafe_markup',
					__( 'Template content contains disallowed or privileged markup.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$new_content[] = wp_kses( $chunk_str, $allowed_html, $protocols );
		}
		$block['innerContent'] = $new_content;
		$block['innerHTML']    = wp_kses( $html, $allowed_html, $protocols );

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$child_result = wp_mem_mcp_content_sanitize_template_blocks( $block['innerBlocks'] );
			if ( is_wp_error( $child_result ) ) {
				return $child_result;
			}
			$block['innerBlocks'] = $child_result;
		}

		$sanitized[] = $block;
	}

	return $sanitized;
}

/**
 * Validate and normalize native Gutenberg markup for an unsynced page template.
 *
 * Uses WordPress's core block parser before checking each block so legitimate core/file
 * PDF blocks backed by checked attachments succeed while arbitrary embedded markup stays disallowed.
 *
 * @param string $raw_content Candidate block markup.
 * @return string|WP_Error Sanitized canonical block markup or WP_Error.
 */
function wp_mem_mcp_content_validate_template_content( string $raw_content ) {
	$trimmed = trim( $raw_content );
	if ( '' === $trimmed ) {
		return new WP_Error(
			'wp_mem_mcp_empty_template',
			__( 'Template content cannot be empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( strlen( $trimmed ) > 512 * 1024 ) {
		return new WP_Error(
			'wp_mem_mcp_template_too_large',
			__( 'Template content exceeds the 512 KB limit.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( ! has_blocks( $trimmed ) ) {
		return new WP_Error(
			'wp_mem_mcp_invalid_blocks',
			__( 'Template content must use native Gutenberg block markup.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$parsed    = wp_mem_mcp_content_compact_blocks( parse_blocks( $trimmed ) );
	$sanitized = wp_mem_mcp_content_sanitize_template_blocks( $parsed );
	if ( is_wp_error( $sanitized ) ) {
		return $sanitized;
	}
	if ( empty( $sanitized ) ) {
		return new WP_Error(
			'wp_mem_mcp_empty_template',
			__( 'Template content must contain at least one valid block.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	return wp_mem_mcp_content_serialize_block_list( $sanitized );
}

/**
 * Recursively collect existing wpMemBlockId / blockId values from parsed blocks.
 *
 * @param array<int, array<string, mixed>> $blocks   Parsed blocks.
 * @param array<string, bool>              $seen_ids Map of seen IDs.
 * @return void
 */
function wp_mem_mcp_content_collect_block_ids( array $blocks, array &$seen_ids ): void {
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
			foreach ( array( 'wpMemBlockId', 'blockId' ) as $key ) {
				if ( isset( $block['attrs'][ $key ] ) && is_string( $block['attrs'][ $key ] ) && '' !== trim( $block['attrs'][ $key ] ) ) {
					$seen_ids[ trim( $block['attrs'][ $key ] ) ] = true;
				}
			}
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			wp_mem_mcp_content_collect_block_ids( $block['innerBlocks'], $seen_ids );
		}
	}
}

/**
 * Recursively clone parsed blocks, replacing and assigning fresh unique wpMemBlockId values.
 *
 * @param array<int, array<string, mixed>> $blocks    Parsed blocks to clone.
 * @param array<string, bool>              $seen_ids  IDs already used in the source/target.
 * @param string[]                         $fresh_ids Output list of newly generated wpMemBlockIds.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_content_clone_blocks_fresh_ids( array $blocks, array &$seen_ids, array &$fresh_ids ): array {
	$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' )
		? wp_mem_feature_27_get_linkable_blocks()
		: array(
			'core/paragraph', 'core/heading', 'core/list', 'core/quote',
			'core/code', 'core/preformatted', 'core/pullquote', 'core/table',
			'core/image', 'core/group', 'core/details',
		);

	$cloned = array();
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$block_name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		$needs_id = ( '' !== $block_name && in_array( $block_name, $linkable, true ) )
			|| ( isset( $attrs['wpMemBlockId'] ) && '' !== (string) $attrs['wpMemBlockId'] );

		if ( $needs_id ) {
			do {
				$new_id = wp_mem_mcp_content_generate_block_id();
			} while ( isset( $seen_ids[ $new_id ] ) );
			$seen_ids[ $new_id ]   = true;
			$attrs['wpMemBlockId'] = $new_id;
			$fresh_ids[]           = $new_id;
		}

		if ( isset( $attrs['blockId'] ) && '' !== (string) $attrs['blockId'] ) {
			do {
				$new_bid = wp_mem_mcp_content_generate_block_id();
			} while ( isset( $seen_ids[ $new_bid ] ) );
			$seen_ids[ $new_bid ] = true;
			$attrs['blockId']     = $new_bid;
		}

		$block['attrs'] = $attrs;

		if ( 'core/file' === $block_name && isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
			if ( preg_match( '/\bid="(wp-block-file--media-[A-Za-z0-9_-]{1,64})"/', $block['innerHTML'], $fid_match ) ) {
				$old_fid = $fid_match[1];
				$att_id  = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;
				do {
					try {
						$suffix = bin2hex( random_bytes( 4 ) );
					} catch ( Exception $e ) {
						$suffix = substr( md5( uniqid( '', true ) ), 0, 8 );
					}
					$new_fid = 'wp-block-file--media-' . ( $att_id > 0 ? $att_id . '-' : '' ) . $suffix;
				} while ( isset( $seen_ids[ $new_fid ] ) || $new_fid === $old_fid );
				$seen_ids[ $new_fid ] = true;
				$block['innerHTML']   = str_replace( $old_fid, $new_fid, $block['innerHTML'] );
				if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
					foreach ( $block['innerContent'] as $chunk_idx => $chunk ) {
						if ( is_string( $chunk ) ) {
							$block['innerContent'][ $chunk_idx ] = str_replace( $old_fid, $new_fid, $chunk );
						}
					}
				}
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$block['innerBlocks'] = wp_mem_mcp_content_clone_blocks_fresh_ids(
				$block['innerBlocks'],
				$seen_ids,
				$fresh_ids
			);
		}

		$cloned[] = $block;
	}

	return $cloned;
}

/**
 * Summarize parsed blocks into lightweight entries for template inspection.
 *
 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
 * @return array<int, array{blockName: string, text: string}>
 */
function wp_mem_mcp_content_summarize_blocks( array $blocks ): array {
	$summary = array();
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
			continue;
		}
		$text = trim(
			html_entity_decode(
				wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ),
				ENT_QUOTES,
				'UTF-8'
			)
		);
		$summary[] = array(
			'blockName' => (string) $block['blockName'],
			'text'      => $text,
		);
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( wp_mem_mcp_content_summarize_blocks( $block['innerBlocks'] ) as $child ) {
				$summary[] = $child;
			}
		}
	}
	return $summary;
}

/**
 * Format an unsynced WordPress pattern post into a safe template response array.
 *
 * @param WP_Post $pattern         Unsynced wp_block post.
 * @param bool    $include_content Whether to include full block content and block summaries.
 * @return array<string, mixed>
 */
function wp_mem_mcp_content_template_payload( WP_Post $pattern, bool $include_content = true ): array {
	$parsed = wp_mem_mcp_content_compact_blocks( parse_blocks( (string) $pattern->post_content ) );
	$title  = html_entity_decode( wp_strip_all_tags( (string) $pattern->post_title ), ENT_QUOTES, 'UTF-8' );
	$mod    = ! empty( $pattern->post_modified_gmt ) && '0000-00-00 00:00:00' !== $pattern->post_modified_gmt
		? (string) $pattern->post_modified_gmt
		: (string) $pattern->post_modified;

	$data = array(
		'id'         => (int) $pattern->ID,
		'title'      => $title,
		'status'     => (string) $pattern->post_status,
		'synced'     => false,
		'blockCount' => count( $parsed ),
		'canEdit'    => current_user_can( 'edit_post', $pattern->ID ),
		'modified'   => $mod,
		'authorId'   => (int) $pattern->post_author,
	);

	if ( $include_content ) {
		$data['content'] = (string) $pattern->post_content;
		$data['blocks']  = wp_mem_mcp_content_summarize_blocks( $parsed );
	}

	return $data;
}

// ============================================================================
// Ability registrations (#15, #16, #18, #19)
// ============================================================================

( static function (): void {
	$attachment_schema = wp_mem_mcp_object(
		array(
			'id'                  => wp_mem_mcp_id( 'WordPress Media Library attachment ID.' ),
			'url'                 => wp_mem_mcp_string( 'Canonical attachment delivery URL.' ),
			'downloadUrl'         => wp_mem_mcp_string( 'Direct download URL (with attachment disposition for protected files).' ),
			'filename'            => wp_mem_mcp_string( 'Sanitized attachment filename.' ),
			'mimeType'            => wp_mem_mcp_string( 'Validated MIME type.' ),
			'mediaKind'           => wp_mem_mcp_string( 'Classified media kind.', array( 'image', 'audio', 'video', 'pdf', 'file' ) ),
			'title'               => wp_mem_mcp_string( 'Attachment title.' ),
			'alt'                 => wp_mem_mcp_string( 'Image alternative text, if set.' ),
			'caption'             => wp_mem_mcp_string( 'Attachment caption, if set.' ),
			'sizeBytes'           => array( 'type' => 'integer', 'minimum' => 0 ),
			'sha256'              => wp_mem_mcp_string( 'SHA-256 hex digest of the stored bytes.' ),
			'parentId'            => array( 'type' => 'integer', 'minimum' => 0 ),
			'storage'             => wp_mem_mcp_string( 'Storage backend: protected (outside webroot) or public (WordPress uploads).', array( 'protected', 'public' ) ),
			'isPrivate'           => array( 'type' => 'boolean', 'description' => 'True only when bytes are stored outside the webroot and restricted from public retrieval.' ),
			'publiclyRetrievable' => array( 'type' => 'boolean', 'description' => 'True if wp-mem does not restrict direct file access. Site-wide access rules can still apply.' ),
			'uploadWarning'       => wp_mem_mcp_string( 'File URL exposure warning on WordPress.com, empty otherwise.' ),
		),
		array(
			'id', 'url', 'downloadUrl', 'filename', 'mimeType', 'mediaKind', 'title',
			'alt', 'caption', 'sizeBytes', 'sha256', 'parentId', 'storage', 'isPrivate', 'publiclyRetrievable',
		)
	);

	$upload_input_schema = wp_mem_mcp_object(
		array(
			'filename'      => wp_mem_mcp_string( 'Plain filename with extension (no paths or URLs).' ),
			'contentBase64' => wp_mem_mcp_string( 'Raw base64-encoded file bytes without a data URI prefix.' ),
			'mimeType'      => wp_mem_mcp_string( 'Optional expected MIME type verified against inspected bytes.' ),
			'title'         => wp_mem_mcp_string( 'Optional attachment title.' ),
			'altText'       => wp_mem_mcp_string( 'Optional accessible alt text for image uploads.' ),
			'caption'       => wp_mem_mcp_string( 'Optional attachment caption.' ),
		),
		array( 'filename', 'contentBase64' )
	);

	$contrast_tokens_schema = wp_mem_mcp_object(
		array(
			'text'                => wp_mem_mcp_string( 'Foreground text hex color.' ),
			'background'          => wp_mem_mcp_string( 'Background hex color.' ),
			'link'                => wp_mem_mcp_string( 'Link hex color.' ),
			'linkUnderline'       => array( 'type' => 'boolean' ),
			'selectionText'       => wp_mem_mcp_string( 'Selected text hex color.' ),
			'selectionBackground' => wp_mem_mcp_string( 'Selection background hex color.' ),
			'focusOutline'        => wp_mem_mcp_string( 'Focus indicator CSS outline value.' ),
			'menuBorder'          => wp_mem_mcp_string( 'Menu border CSS value.' ),
			'controlBorder'       => wp_mem_mcp_string( 'Control border CSS value.' ),
		),
		array( 'text', 'background', 'link', 'linkUnderline', 'selectionText', 'selectionBackground', 'focusOutline', 'menuBorder', 'controlBorder' )
	);

	$contrast_output = array(
		'enabled'               => array( 'type' => 'boolean', 'description' => 'Whether explicit high-contrast mode is enabled for the signed-in user on this site.' ),
		'mode'                  => wp_mem_mcp_string( 'Effective explicit mode.', array( 'standard', 'high-contrast' ) ),
		'scope'                 => wp_mem_mcp_string( 'Preference storage scope.', array( 'user-site' ) ),
		'appliesTo'             => wp_mem_mcp_list( wp_mem_mcp_string( 'Workspace view covered by high-contrast styling.' ) ),
		'systemModeInteraction' => wp_mem_mcp_string( 'How this preference interacts with system prefers-contrast and forced-colors modes.' ),
		'tokens'                => $contrast_tokens_schema,
	);

	$template_summary_schema = wp_mem_mcp_object(
		array(
			'id'         => wp_mem_mcp_id( 'WordPress wp_block pattern ID.' ),
			'title'      => wp_mem_mcp_string( 'Template title.' ),
			'status'     => wp_mem_mcp_string( 'Pattern post status.' ),
			'synced'     => array( 'type' => 'boolean', 'description' => 'Always false for independent unsynced templates.' ),
			'blockCount' => array( 'type' => 'integer', 'minimum' => 0 ),
			'canEdit'    => array( 'type' => 'boolean' ),
			'modified'   => wp_mem_mcp_string( 'Last modified GMT timestamp.' ),
			'authorId'   => array( 'type' => 'integer', 'minimum' => 0 ),
		),
		array( 'id', 'title', 'status', 'synced', 'blockCount', 'canEdit', 'modified', 'authorId' )
	);

	$template_block_item_schema = wp_mem_mcp_object(
		array(
			'blockName' => wp_mem_mcp_string( 'Registered Gutenberg block name.' ),
			'text'      => wp_mem_mcp_string( 'Plain text extracted from the block.' ),
		),
		array( 'blockName', 'text' )
	);

	$template_detail_output = array(
		'id'         => wp_mem_mcp_id( 'WordPress wp_block pattern ID.' ),
		'title'      => wp_mem_mcp_string( 'Template title.' ),
		'status'     => wp_mem_mcp_string( 'Pattern post status.' ),
		'synced'     => array( 'type' => 'boolean', 'description' => 'Always false for independent unsynced templates.' ),
		'content'    => wp_mem_mcp_string( 'Native Gutenberg block markup stored in the pattern.' ),
		'blocks'     => wp_mem_mcp_list( $template_block_item_schema ),
		'blockCount' => array( 'type' => 'integer', 'minimum' => 0 ),
		'canEdit'    => array( 'type' => 'boolean' ),
		'modified'   => wp_mem_mcp_string( 'Last modified GMT timestamp.' ),
		'authorId'   => array( 'type' => 'integer', 'minimum' => 0 ),
	);

	// ------------------------------------------------------------------------
	// 1. upload-media (#15, #16)
	// ------------------------------------------------------------------------
	$warning = wp_mem_media_upload_warning();
	wp_mem_mcp_register(
		'upload-media',
		array( 15, 16 ),
		'Upload a local media file',
		'Upload a bounded base64-encoded local file to the WordPress Media Library with permission and MIME checks. ' .
			( $warning ?: 'Nonpublic pages and unattached uploads require protected storage. Public pages and unattached uploads with public=true use standard uploads.' ),
		'write',
		array(
			'filename'      => wp_mem_mcp_string( 'Plain filename with extension (no paths or URLs).' ),
			'contentBase64' => wp_mem_mcp_string( 'Raw base64-encoded file bytes without a data URI prefix.' ),
			'mimeType'      => wp_mem_mcp_string( 'Optional expected MIME type verified against inspected bytes.' ),
			'title'         => wp_mem_mcp_string( 'Optional attachment title.' ),
			'altText'       => wp_mem_mcp_string( 'Optional accessible alt text for image uploads.' ),
			'caption'       => wp_mem_mcp_string( 'Optional attachment caption.' ),
			'pageId'        => wp_mem_mcp_id( 'Optional editable workspace page ID to set as attachment parent.' ),
			'public'        => array( 'type' => 'boolean', 'description' => $warning ?: 'When pageId is omitted, explicitly opt in to standard public Media Library storage. Defaults to protected storage.' ),
		),
		array( 'filename', 'contentBase64' ),
		static function ( array $input ) {
			$parent_id = 0;
			if ( isset( $input['pageId'] ) ) {
				$page = wp_mem_document_get_page( (int) $input['pageId'] );
				if ( null === $page || ! wp_mem_document_can_edit( $page ) ) {
					return new WP_Error(
						'wp_mem_mcp_page_forbidden',
						__( 'You do not have permission to attach media to this page.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				$parent_id = (int) $page->ID;
			}

			$explicit_public = ( 0 === $parent_id ) && ! empty( $input['public'] );
			$uploaded        = wp_mem_mcp_content_upload_local_media( $input, $parent_id, $explicit_public );
			if ( is_wp_error( $uploaded ) ) {
				return $uploaded;
			}
			return $uploaded['payload'];
		},
		static function ( array $input ): bool {
			if ( ! current_user_can( 'upload_files' ) ) {
				return false;
			}
			if ( isset( $input['pageId'] ) ) {
				$page = wp_mem_document_get_page( absint( $input['pageId'] ) );
				return null !== $page && wp_mem_document_can_edit( $page );
			}
			return true;
		},
		$attachment_schema['properties']
	);

	// ------------------------------------------------------------------------
	// 2. attach-file (#15)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'attach-file',
		array( 15 ),
		'Attach a file to a page',
		trim( 'Attach an accessible Media Library item or a new base64 file to an editable page using a core File block with an optional PDF preview. ' . $warning ),
		'write',
		array(
			'pageId'             => wp_mem_mcp_id( 'Authorized editable workspace page ID.' ),
			'attachmentId'       => wp_mem_mcp_id( 'Existing accessible Media Library attachment ID (mutually exclusive with upload).' ),
			'upload'             => $upload_input_schema,
			'label'              => wp_mem_mcp_string( 'Optional visible file link label (defaults to attachment title or filename).' ),
			'downloadButtonText' => wp_mem_mcp_string( 'Optional download button text (defaults to Download).' ),
			'showDownloadButton' => array( 'type' => 'boolean', 'description' => 'Whether to include the download button (default true).' ),
			'displayPreview'     => array( 'type' => 'boolean', 'description' => 'For PDF files, whether to enable native inline PDF preview when permitted.' ),
			'previewHeight'      => array( 'type' => 'integer', 'minimum' => 100, 'maximum' => 2000, 'description' => 'Optional inline PDF preview height in pixels (default 600).' ),
			'position'           => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based top-level block index where the File block is inserted.' ),
		),
		array( 'pageId' ),
		static function ( array $input ) {
			$page = wp_mem_document_get_page( (int) $input['pageId'] );
			if ( null === $page || ! wp_mem_document_can_edit( $page ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_forbidden',
					__( 'You do not have permission to edit this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$has_id     = isset( $input['attachmentId'] );
			$has_upload = isset( $input['upload'] ) && is_array( $input['upload'] );
			if ( $has_id === $has_upload ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_source',
					__( 'Provide either attachmentId or upload, not both or neither.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$created_media = false;
			if ( $has_upload ) {
				$uploaded = wp_mem_mcp_content_upload_local_media( $input['upload'], (int) $page->ID );
				if ( is_wp_error( $uploaded ) ) {
					return $uploaded;
				}
				$att_post    = $uploaded['post'];
				$att_payload = $uploaded['payload'];
				$created_media = true;
			} else {
				$att_post = wp_mem_mcp_content_get_accessible_attachment( (int) $input['attachmentId'] );
				if ( is_wp_error( $att_post ) ) {
					return $att_post;
				}
				$att_payload = wp_mem_mcp_content_attachment_payload( $att_post );
			}

			$built = wp_mem_mcp_content_build_file_block( $att_post, $input );
			$pos   = isset( $input['position'] ) ? (int) $input['position'] : null;
			$saved = wp_mem_mcp_content_save_inserted_blocks( $page, array( $built['markup'] ), $pos, 'append' );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			return array(
				'pageId'              => (int) $page->ID,
				'attachment'          => $att_payload,
				'blockName'           => 'core/file',
				'blockIndex'          => $saved['blockIndex'],
				'downloadUrl'         => $built['downloadUrl'],
				'label'               => $built['label'],
				'showDownloadButton'  => $built['showDownloadButton'],
				'displayPreview'      => $built['displayPreview'],
				'createdMedia'        => $created_media,
				'storage'             => $att_payload['storage'],
				'isPrivate'           => $att_payload['isPrivate'],
				'publiclyRetrievable' => $att_payload['publiclyRetrievable'],
				'blockCount'          => $saved['blockCount'],
			);
		},
		static function ( array $input ): bool {
			$page = wp_mem_document_get_page( absint( $input['pageId'] ?? 0 ) );
			if ( null === $page || ! wp_mem_document_can_edit( $page ) ) {
				return false;
			}
			if ( isset( $input['upload'] ) ) {
				if ( ! current_user_can( 'upload_files' ) ) {
					return false;
				}
			}
			if ( isset( $input['attachmentId'] ) ) {
				if ( ! wp_mem_mcp_content_can_access_attachment( absint( $input['attachmentId'] ) ) ) {
					return false;
				}
			}
			return true;
		},
		array(
			'pageId'             => wp_mem_mcp_id( 'Updated workspace page ID.' ),
			'attachment'         => $attachment_schema,
			'blockName'          => wp_mem_mcp_string( 'Inserted block name (core/file).' ),
			'blockIndex'         => array( 'type' => 'integer', 'minimum' => 0 ),
			'downloadUrl'        => wp_mem_mcp_string( 'Download URL referenced in the File block.' ),
			'label'              => wp_mem_mcp_string( 'Visible file link label.' ),
			'showDownloadButton' => array( 'type' => 'boolean' ),
			'displayPreview'     => array( 'type' => 'boolean' ),
			'createdMedia'        => array( 'type' => 'boolean', 'description' => 'True when a new attachment was uploaded; false when reusing an existing Media Library item.' ),
			'storage'             => wp_mem_mcp_string( 'Attachment storage backend.', array( 'protected', 'public' ) ),
			'isPrivate'           => array( 'type' => 'boolean', 'description' => 'True only when bytes are stored outside webroot and restricted from public retrieval.' ),
			'publiclyRetrievable' => array( 'type' => 'boolean', 'description' => 'True when bytes can be retrieved without signing in.' ),
			'blockCount'          => array( 'type' => 'integer', 'minimum' => 1 ),
		)
	);

	// ------------------------------------------------------------------------
	// 3. insert-media (#16)
	// ------------------------------------------------------------------------
	$resolved_media_item_schema = wp_mem_mcp_object(
		array(
			'id'       => wp_mem_mcp_id( 'Attachment ID.' ),
			'url'      => wp_mem_mcp_string( 'Attachment URL.' ),
			'filename' => wp_mem_mcp_string( 'Attachment filename.' ),
			'mimeType' => wp_mem_mcp_string( 'Attachment MIME type.' ),
			'alt'      => wp_mem_mcp_string( 'Accessible alternative text.' ),
		),
		array( 'id', 'url', 'filename', 'mimeType', 'alt' )
	);

	wp_mem_mcp_register(
		'insert-media',
		array( 16 ),
		'Insert inline media into a page',
		'Insert a native Gutenberg image, gallery, file/PDF, audio, or video block into an authorized workspace page from accessible Media Library attachment IDs. Validates MIME compatibility with the requested block type, sets safe attributes and accessible labels, and leaves the page untouched on invalid or unauthorized IDs.',
		'write',
		array(
			'pageId'             => wp_mem_mcp_id( 'Authorized editable workspace page ID.' ),
			'kind'               => wp_mem_mcp_string( 'Target media block kind; auto detects from MIME type and count.', array( 'auto', 'image', 'gallery', 'file', 'audio', 'video' ) ),
			'attachmentId'       => wp_mem_mcp_id( 'Single accessible Media Library attachment ID.' ),
			'attachmentIds'      => array(
				'type'        => 'array',
				'items'       => wp_mem_mcp_id( 'Accessible image attachment ID.' ),
				'minItems'    => 1,
				'maxItems'    => 50,
				'description' => 'Ordered list of accessible Media Library attachment IDs (required for gallery).',
			),
			'alt'                => wp_mem_mcp_string( 'Optional accessible alt text override for an image block.' ),
			'caption'            => wp_mem_mcp_string( 'Optional plain-text caption for image, gallery, audio, or video blocks.' ),
			'label'              => wp_mem_mcp_string( 'Optional visible filename label for a file/PDF block.' ),
			'downloadButtonText' => wp_mem_mcp_string( 'Optional download button text for a file/PDF block.' ),
			'showDownloadButton' => array( 'type' => 'boolean', 'description' => 'Whether to show the download button on a file/PDF block (default true).' ),
			'displayPreview'     => array( 'type' => 'boolean', 'description' => 'Whether to enable inline PDF preview on a PDF file block when permitted.' ),
			'previewHeight'      => array( 'type' => 'integer', 'minimum' => 100, 'maximum' => 2000, 'description' => 'Inline PDF preview height in pixels (default 600).' ),
			'columns'            => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'description' => 'Optional column count for gallery blocks.' ),
			'imageCrop'          => array( 'type' => 'boolean', 'description' => 'Whether to crop gallery images (default true).' ),
			'controls'           => array( 'type' => 'boolean', 'description' => 'Whether to render playback controls on audio/video blocks (default true).' ),
			'loop'               => array( 'type' => 'boolean', 'description' => 'Whether to loop audio/video playback.' ),
			'muted'              => array( 'type' => 'boolean', 'description' => 'Whether to mute video playback initially.' ),
			'playsInline'        => array( 'type' => 'boolean', 'description' => 'Whether video plays inline on mobile browsers.' ),
			'preload'            => wp_mem_mcp_string( 'Optional preload hint for audio/video.', array( 'none', 'metadata', 'auto' ) ),
			'position'           => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based top-level block index for insertion.' ),
		),
		array( 'pageId' ),
		static function ( array $input ) {
			$page = wp_mem_document_get_page( (int) $input['pageId'] );
			if ( null === $page || ! wp_mem_document_can_edit( $page ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_forbidden',
					__( 'You do not have permission to edit this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$has_single = isset( $input['attachmentId'] );
			$has_many   = isset( $input['attachmentIds'] ) && is_array( $input['attachmentIds'] );
			if ( $has_single === $has_many ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_attachments',
					__( 'Provide either attachmentId or attachmentIds, not both or neither.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$ids = $has_many
				? array_values( array_map( 'intval', $input['attachmentIds'] ) )
				: array( (int) $input['attachmentId'] );

			if ( empty( $ids ) ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_attachments',
					__( 'At least one media attachment ID is required.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$attachments = array();
			$payloads    = array();
			foreach ( $ids as $att_id ) {
				$att = wp_mem_mcp_content_get_accessible_attachment( $att_id );
				if ( is_wp_error( $att ) ) {
					return $att;
				}
				$attachments[] = $att;
				$payloads[]    = wp_mem_mcp_content_attachment_payload( $att );
			}

			$requested_kind = isset( $input['kind'] ) && is_string( $input['kind'] ) ? $input['kind'] : 'auto';
			if ( 'auto' === $requested_kind ) {
				if ( count( $attachments ) > 1 ) {
					$kind = 'gallery';
				} else {
					$detected = $payloads[0]['mediaKind'];
					$kind     = 'pdf' === $detected ? 'file' : $detected;
				}
			} else {
				$kind = $requested_kind;
			}

			if ( 'gallery' !== $kind && count( $attachments ) !== 1 ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_attachments',
					__( 'Only gallery blocks accept multiple attachment IDs.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			// Enforce MIME compatibility before modifying the page.
			if ( 'image' === $kind ) {
				if ( 'image' !== $payloads[0]['mediaKind'] ) {
					return new WP_Error(
						'wp_mem_mcp_incompatible_media',
						__( 'Image blocks require a raster image attachment.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
			} elseif ( 'gallery' === $kind ) {
				foreach ( $payloads as $item ) {
					if ( 'image' !== $item['mediaKind'] ) {
						return new WP_Error(
							'wp_mem_mcp_incompatible_media',
							__( 'Every attachment in a gallery must be a raster image.', 'wp-mem' ),
							array( 'status' => 400 )
						);
					}
				}
			} elseif ( 'audio' === $kind ) {
				if ( 'audio' !== $payloads[0]['mediaKind'] ) {
					return new WP_Error(
						'wp_mem_mcp_incompatible_media',
						__( 'Audio blocks require an audio attachment.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
			} elseif ( 'video' === $kind ) {
				if ( 'video' !== $payloads[0]['mediaKind'] ) {
					return new WP_Error(
						'wp_mem_mcp_incompatible_media',
						__( 'Video blocks require a video attachment.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
			}

			$controls        = false;
			$downloadable    = false;
			$display_preview = false;
			$resolved_alt    = isset( $input['alt'] ) && is_string( $input['alt'] ) ? sanitize_text_field( $input['alt'] ) : null;
			$caption         = isset( $input['caption'] ) && is_string( $input['caption'] ) ? $input['caption'] : null;

			if ( 'image' === $kind ) {
				$block_name = 'core/image';
				$display    = 'inline-image';
				$markup     = wp_mem_mcp_content_build_image_block( $attachments[0], $resolved_alt, $caption );
			} elseif ( 'gallery' === $kind ) {
				$block_name = 'core/gallery';
				$display    = 'image-grid';
				$markup     = wp_mem_mcp_content_build_gallery_block( $attachments, $input );
			} elseif ( 'audio' === $kind ) {
				$block_name = 'core/audio';
				$display    = 'audio-player';
				$controls   = true;
				$markup     = wp_mem_mcp_content_build_audio_block( $attachments[0], $input );
			} elseif ( 'video' === $kind ) {
				$block_name = 'core/video';
				$display    = 'video-player';
				$controls   = array_key_exists( 'controls', $input ) ? (bool) $input['controls'] : true;
				$markup     = wp_mem_mcp_content_build_video_block( $attachments[0], $input );
			} else {
				$block_name      = 'core/file';
				$built           = wp_mem_mcp_content_build_file_block( $attachments[0], $input );
				$markup          = $built['markup'];
				$downloadable    = true;
				$display_preview = $built['displayPreview'];
				$display         = ( 'application/pdf' === $payloads[0]['mimeType'] && $display_preview )
					? 'inline-pdf'
					: 'download-link';
			}

			$pos   = isset( $input['position'] ) ? (int) $input['position'] : null;
			$saved = wp_mem_mcp_content_save_inserted_blocks( $page, array( $markup ), $pos, 'append' );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$items = array();
			foreach ( $payloads as $index => $item ) {
				$items[] = array(
					'id'       => $item['id'],
					'url'      => $item['url'],
					'filename' => $item['filename'],
					'mimeType' => $item['mimeType'],
					'alt'      => ( 0 === $index && 'image' === $kind && null !== $resolved_alt ) ? $resolved_alt : $item['alt'],
				);
			}

			return array(
				'pageId'         => (int) $page->ID,
				'kind'           => $kind,
				'blockName'      => $block_name,
				'display'        => $display,
				'blockIndex'     => $saved['blockIndex'],
				'attachmentIds'  => $ids,
				'controls'       => $controls,
				'downloadable'   => $downloadable,
				'displayPreview' => $display_preview,
				'items'          => $items,
				'blockCount'     => $saved['blockCount'],
			);
		},
		static function ( array $input ): bool {
			$page = wp_mem_document_get_page( absint( $input['pageId'] ?? 0 ) );
			if ( null === $page || ! wp_mem_document_can_edit( $page ) ) {
				return false;
			}
			$ids = array();
			if ( isset( $input['attachmentId'] ) ) {
				$ids[] = absint( $input['attachmentId'] );
			}
			if ( isset( $input['attachmentIds'] ) && is_array( $input['attachmentIds'] ) ) {
				foreach ( $input['attachmentIds'] as $id ) {
					$ids[] = absint( $id );
				}
			}
			foreach ( $ids as $att_id ) {
				if ( ! wp_mem_mcp_content_can_access_attachment( $att_id ) ) {
					return false;
				}
			}
			return true;
		},
		array(
			'pageId'         => wp_mem_mcp_id( 'Updated workspace page ID.' ),
			'kind'           => wp_mem_mcp_string( 'Inserted media kind.', array( 'image', 'gallery', 'file', 'audio', 'video' ) ),
			'blockName'      => wp_mem_mcp_string( 'Inserted Gutenberg block name.' ),
			'display'        => wp_mem_mcp_string( 'Resolved presentation mode.', array( 'inline-image', 'image-grid', 'inline-pdf', 'download-link', 'audio-player', 'video-player' ) ),
			'blockIndex'     => array( 'type' => 'integer', 'minimum' => 0 ),
			'attachmentIds'  => wp_mem_mcp_list( wp_mem_mcp_id() ),
			'controls'       => array( 'type' => 'boolean' ),
			'downloadable'   => array( 'type' => 'boolean' ),
			'displayPreview' => array( 'type' => 'boolean' ),
			'items'          => wp_mem_mcp_list( $resolved_media_item_schema ),
			'blockCount'     => array( 'type' => 'integer', 'minimum' => 1 ),
		)
	);

	// ------------------------------------------------------------------------
	// 4. list-page-media (#15, #16)
	// ------------------------------------------------------------------------
	$gallery_child_schema = wp_mem_mcp_object(
		array(
			'attachmentId' => array( 'type' => 'integer', 'minimum' => 0 ),
			'url'          => wp_mem_mcp_string( 'Image URL.' ),
			'alt'          => wp_mem_mcp_string( 'Image alt text.' ),
			'mimeType'     => wp_mem_mcp_string( 'Image MIME type when accessible.' ),
		),
		array( 'attachmentId', 'url', 'alt', 'mimeType' )
	);

	$page_media_entry_schema = wp_mem_mcp_object(
		array(
			'index'               => array( 'type' => 'integer', 'minimum' => 0 ),
			'blockName'           => wp_mem_mcp_string( 'Gutenberg media block name.' ),
			'kind'                => wp_mem_mcp_string( 'Media kind.', array( 'image', 'gallery', 'file', 'audio', 'video' ) ),
			'display'             => wp_mem_mcp_string( 'Presentation mode matching what the current account can open.', array( 'inline-image', 'image-grid', 'inline-pdf', 'download-link', 'audio-player', 'video-player' ) ),
			'attachmentId'        => array( 'type' => 'integer', 'minimum' => 0 ),
			'attachmentIds'       => wp_mem_mcp_list( wp_mem_mcp_id() ),
			'url'                 => wp_mem_mcp_string( 'Resolved media URL.' ),
			'filename'            => wp_mem_mcp_string( 'Filename when available.' ),
			'mimeType'            => wp_mem_mcp_string( 'MIME type when available.' ),
			'alt'                 => wp_mem_mcp_string( 'Image alternative text.' ),
			'caption'             => wp_mem_mcp_string( 'Block caption text.' ),
			'label'               => wp_mem_mcp_string( 'File link label.' ),
			'downloadUrl'         => wp_mem_mcp_string( 'Download link URL for File blocks.' ),
			'previewUrl'          => wp_mem_mcp_string( 'Validated inline PDF preview URL when display is inline-pdf, otherwise empty.' ),
			'downloadable'        => array( 'type' => 'boolean' ),
			'showDownloadButton'  => array( 'type' => 'boolean' ),
			'displayPreview'      => array( 'type' => 'boolean' ),
			'controls'            => array( 'type' => 'boolean' ),
			'storage'             => wp_mem_mcp_string( 'Storage classification: protected, public, or external.', array( 'protected', 'public', 'external' ) ),
			'isPrivate'           => array( 'type' => 'boolean', 'description' => 'True only when bytes are privately stored and restricted.' ),
			'publiclyRetrievable' => array( 'type' => 'boolean', 'description' => 'True when bytes can be retrieved without signing in.' ),
			'sizeBytes'           => array( 'type' => 'integer', 'minimum' => 0 ),
			'sha256'              => wp_mem_mcp_string( 'SHA-256 hex digest when accessible on disk.' ),
			'items'               => wp_mem_mcp_list( $gallery_child_schema ),
		),
		array(
			'index', 'blockName', 'kind', 'display', 'attachmentId', 'attachmentIds',
			'url', 'filename', 'mimeType', 'alt', 'caption', 'label', 'downloadUrl', 'previewUrl',
			'downloadable', 'showDownloadButton', 'displayPreview', 'controls',
			'storage', 'isPrivate', 'publiclyRetrievable', 'sizeBytes', 'sha256', 'items',
		)
	);

	wp_mem_mcp_register(
		'list-page-media',
		array( 15, 16 ),
		'List media blocks in a page',
		'Read the persisted image, gallery, file/PDF, audio, and video blocks in a readable workspace page, returning safe URLs, controls flags, download links, storage privacy classification, validated inline PDF preview status matching the workspace reader, and accessible labels without disclosing inaccessible attachments.',
		'read',
		array(
			'pageId' => wp_mem_mcp_id( 'Readable workspace page ID.' ),
		),
		array( 'pageId' ),
		static function ( array $input ) {
			$page = wp_mem_document_get_page( (int) $input['pageId'] );
			if ( null === $page || ! wp_mem_document_can_read( $page ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_forbidden',
					__( 'This page is not available.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$media = array();
			wp_mem_mcp_content_collect_page_media( parse_blocks( (string) $page->post_content ), $media, $page );

			return array(
				'pageId' => (int) $page->ID,
				'title'  => wp_mem_document_safe_title( $page ),
				'media'  => $media,
				'count'  => count( $media ),
			);
		},
		static function ( array $input ): bool {
			$page = wp_mem_document_get_page( absint( $input['pageId'] ?? 0 ) );
			return null !== $page && wp_mem_document_can_read( $page );
		},
		array(
			'pageId' => wp_mem_mcp_id( 'Workspace page ID.' ),
			'title'  => wp_mem_mcp_string( 'Safe plain-text page title.' ),
			'media'  => wp_mem_mcp_list( $page_media_entry_schema ),
			'count'  => array( 'type' => 'integer', 'minimum' => 0 ),
		)
	);

	// ------------------------------------------------------------------------
	// 4b. get-media (#15, #16)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'get-media',
		array( 15, 16 ),
		'Get a media attachment and optional bytes',
		'Inspect an authorized Media Library attachment using the same object-level permission checks as workspace reading and protected byte delivery. Reports storage privacy truth (protected vs public), Content-Disposition, checksum, PDF preview eligibility, and optionally returns bounded base64-encoded file bytes (up to 5 MB) so authorized agents can download and verify private attachments without exposing denied metadata.',
		'read',
		array(
			'attachmentId'         => wp_mem_mcp_id( 'Accessible Media Library attachment ID.' ),
			'pageId'               => wp_mem_mcp_id( 'Optional readable workspace page ID providing context for reused public library items.' ),
			'includeContentBase64' => array( 'type' => 'boolean', 'description' => 'When true and the file is within the 5 MB inline limit, include raw base64-encoded bytes.' ),
		),
		array( 'attachmentId' ),
		static function ( array $input ) {
			$att_id   = (int) $input['attachmentId'];
			$att_post = get_post( $att_id );
			$document = null;
			if ( isset( $input['pageId'] ) ) {
				$candidate_doc = wp_mem_document_get_page( (int) $input['pageId'] );
				if ( null === $candidate_doc || ! wp_mem_document_can_read( $candidate_doc ) ) {
					return new WP_Error(
						'wp_mem_mcp_media_forbidden',
						__( 'The requested media attachment is not accessible.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				$document = $candidate_doc;
			}

			$allowed = ( $att_post instanceof WP_Post )
				&& 'attachment' === $att_post->post_type
				&& ( function_exists( 'wp_mem_media_can_view_in_document' )
					? wp_mem_media_can_view_in_document( $att_post, $document )
					: wp_mem_mcp_content_can_access_attachment( $att_post ) );

			if ( ! $allowed ) {
				return new WP_Error(
					'wp_mem_mcp_media_forbidden',
					__( 'The requested media attachment is not accessible.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$payload      = wp_mem_mcp_content_attachment_payload( $att_post );
			$file         = get_attached_file( $att_post->ID );
			$file_ok      = is_string( $file ) && '' !== $file && ! is_link( $file ) && is_file( $file ) && is_readable( $file );
			$can_preview  = $file_ok
				&& 'application/pdf' === $payload['mimeType']
				&& ( ! function_exists( 'wp_mem_media_is_valid_pdf_file' ) || wp_mem_media_is_valid_pdf_file( $file ) )
				&& ( ! function_exists( 'wp_mem_media_is_same_origin_url' ) || wp_mem_media_is_same_origin_url( $payload['url'] ) );
			$storage_stat = function_exists( 'wp_mem_media_private_storage_status' )
				? wp_mem_media_private_storage_status()
				: array( 'protected' => false );
			$disposition  = function_exists( 'wp_mem_media_content_disposition' )
				? wp_mem_media_content_disposition( $payload['filename'], 'attachment' )
				: 'attachment; filename="' . sanitize_file_name( $payload['filename'] ) . '"';

			$include_bytes   = ! empty( $input['includeContentBase64'] );
			$content_base64  = '';
			$content_included = false;
			$max_inline      = defined( 'WP_MEM_MEDIA_MCP_INLINE_MAX_BYTES' ) ? (int) WP_MEM_MEDIA_MCP_INLINE_MAX_BYTES : 5 * 1024 * 1024;
			if ( $include_bytes ) {
				if ( ! $file_ok ) {
					return new WP_Error(
						'wp_mem_mcp_media_unavailable',
						__( 'The requested media file is unavailable on disk.', 'wp-mem' ),
						array( 'status' => 404 )
					);
				}
				if ( $payload['sizeBytes'] > $max_inline ) {
					return new WP_Error(
						'wp_mem_mcp_file_too_large',
						__( 'Attachment exceeds the 5 MB inline MCP byte transfer limit.', 'wp-mem' ),
						array( 'status' => 413 )
					);
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads verified private local attachment bytes for inline MCP retrieval.
				$raw_bytes = file_get_contents( $file );
				if ( false === $raw_bytes ) {
					return new WP_Error(
						'wp_mem_mcp_media_unavailable',
						__( 'Could not read attachment bytes.', 'wp-mem' ),
						array( 'status' => 500 )
					);
				}
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary attachment bytes for JSON-safe MCP response transport.
				$content_base64   = base64_encode( $raw_bytes );
				$content_included = true;
			}

			return array_merge(
				$payload,
				array(
					'contentDisposition' => $disposition,
					'canPreviewPdf'      => $can_preview,
					'storageProtected'   => ! empty( $storage_stat['protected'] ),
					'contentIncluded'    => $content_included,
					'contentBase64'      => $content_base64,
				)
			);
		},
		static function ( array $input ): bool {
			$att_id   = absint( $input['attachmentId'] ?? 0 );
			$att_post = $att_id > 0 ? get_post( $att_id ) : null;
			if ( ! ( $att_post instanceof WP_Post ) || 'attachment' !== $att_post->post_type ) {
				return false;
			}
			$document = null;
			if ( isset( $input['pageId'] ) ) {
				$document = wp_mem_document_get_page( absint( $input['pageId'] ) );
				if ( null === $document || ! wp_mem_document_can_read( $document ) ) {
					return false;
				}
			}
			return function_exists( 'wp_mem_media_can_view_in_document' )
				? wp_mem_media_can_view_in_document( $att_post, $document )
				: wp_mem_mcp_content_can_access_attachment( $att_post );
		},
		array_merge(
			$attachment_schema['properties'],
			array(
				'contentDisposition' => wp_mem_mcp_string( 'Safe Content-Disposition header value for downloading this file.' ),
				'canPreviewPdf'      => array( 'type' => 'boolean', 'description' => 'Whether this attachment is a validated PDF eligible for safe inline preview.' ),
				'storageProtected'   => array( 'type' => 'boolean', 'description' => 'Whether protected private media storage outside the webroot is active on this host.' ),
				'contentIncluded'    => array( 'type' => 'boolean', 'description' => 'Whether contentBase64 contains the attachment bytes.' ),
				'contentBase64'      => wp_mem_mcp_string( 'Base64-encoded file bytes when includeContentBase64 is true, otherwise empty.' ),
			)
		)
	);

	// ------------------------------------------------------------------------
	// 5. get-contrast (#18)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'get-contrast',
		array( 18 ),
		'Get high-contrast preference',
		'Read the signed-in user’s per-site wp-mem high-contrast preference and WCAG AAA palette for workspace reading and embedded editing. Does not modify documents or access other accounts. Explains how the explicit preference combines with system prefers-contrast: more and forced-colors: active modes.',
		'read',
		array(),
		array(),
		static function () {
			return wp_mem_mcp_content_contrast_payload();
		},
		null,
		$contrast_output
	);

	// ------------------------------------------------------------------------
	// 6. set-contrast (#18)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'set-contrast',
		array( 18 ),
		'Set high-contrast preference',
		'Enable or disable explicit high-contrast mode for the signed-in user on this site across workspace reading and embedded editing without modifying any document or other account. Setting enabled to false restores standard mode in the workspace unless the browser reports system prefers-contrast: more or forced-colors: active.',
		'set',
		array(
			'enabled' => array(
				'type'        => 'boolean',
				'description' => 'True to enable explicit high-contrast mode, false to return to standard mode.',
			),
		),
		array( 'enabled' ),
		static function ( array $input ) {
			$user_id = get_current_user_id();
			if ( $user_id <= 0 ) {
				return new WP_Error(
					'wp_mem_mcp_unauthorized',
					__( 'Authentication required.', 'wp-mem' ),
					array( 'status' => 401 )
				);
			}

			$target = (bool) $input['enabled'];
			if ( function_exists( 'wp_mem_feature_18_set_high_contrast_enabled' ) ) {
				wp_mem_feature_18_set_high_contrast_enabled( $target, $user_id );
			} else {
				update_user_option( $user_id, 'wp_mem_high_contrast', $target ? '1' : '0', false );
			}

			return wp_mem_mcp_content_contrast_payload();
		},
		null,
		$contrast_output
	);

	// ------------------------------------------------------------------------
	// 7. list-page-templates (#19)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'list-page-templates',
		array( 19 ),
		'List reusable page templates',
		'List accessible unsynced WordPress patterns (wp_block posts with wp_pattern_sync_status=unsynced) that can be instantiated as independent starting documents. Excludes synced patterns, trashed items, and inaccessible private or draft patterns.',
		'read',
		array(
			'search'  => wp_mem_mcp_string( 'Optional case-insensitive title filter.' ),
			'perPage' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Maximum items per page (default 50).' ),
			'page'    => array( 'type' => 'integer', 'minimum' => 1, 'description' => '1-based page number (default 1).' ),
		),
		array(),
		static function ( array $input ) {
			$search   = isset( $input['search'] ) && is_string( $input['search'] ) ? trim( sanitize_text_field( $input['search'] ) ) : '';
			$per_page = isset( $input['perPage'] ) ? max( 1, min( 100, (int) $input['perPage'] ) ) : 50;
			$page_num = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;

			$query = new WP_Query(
				array(
					'post_type'              => 'wp_block',
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => -1,
					'orderby'                => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					'meta_key'               => 'wp_pattern_sync_status',
					'meta_value'             => 'unsynced',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);

			$visible = array();
			foreach ( $query->posts as $candidate ) {
				if ( ! ( $candidate instanceof WP_Post ) || ! wp_mem_mcp_content_can_read_pattern( $candidate ) ) {
					continue;
				}
				$item = wp_mem_mcp_content_template_payload( $candidate, false );
				if ( '' !== $search && false === stripos( $item['title'], $search ) ) {
					continue;
				}
				$visible[] = $item;
			}

			$total  = count( $visible );
			$offset = ( $page_num - 1 ) * $per_page;
			$slice  = array_slice( $visible, $offset, $per_page );

			return array(
				'templates' => array_values( $slice ),
				'total'     => $total,
				'page'      => $page_num,
				'perPage'   => $per_page,
			);
		},
		static fn(): bool => wp_mem_mcp_content_can_list_patterns(),
		array(
			'templates' => wp_mem_mcp_list( $template_summary_schema ),
			'total'     => array( 'type' => 'integer', 'minimum' => 0 ),
			'page'      => array( 'type' => 'integer', 'minimum' => 1 ),
			'perPage'   => array( 'type' => 'integer', 'minimum' => 1 ),
		)
	);

	// ------------------------------------------------------------------------
	// 8. get-page-template (#19)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'get-page-template',
		array( 19 ),
		'Read a reusable page template',
		'Read an accessible unsynced WordPress pattern template, returning its native Gutenberg block markup, block summary, and editability. Rejects synced patterns, trashed items, and inaccessible patterns.',
		'read',
		array(
			'templateId' => wp_mem_mcp_id( 'Accessible unsynced pattern (wp_block) ID.' ),
		),
		array( 'templateId' ),
		static function ( array $input ) {
			$pattern = get_post( (int) $input['templateId'] );
			if ( ! ( $pattern instanceof WP_Post ) || ! wp_mem_mcp_content_can_read_pattern( $pattern ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_forbidden',
					__( 'This page template is not available.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return wp_mem_mcp_content_template_payload( $pattern, true );
		},
		static fn( array $input ): bool => wp_mem_mcp_content_can_read_pattern( absint( $input['templateId'] ?? 0 ) ),
		$template_detail_output
	);

	// ------------------------------------------------------------------------
	// 9. create-page-template (#19)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'create-page-template',
		array( 19 ),
		'Create a reusable page template',
		'Save a new independent unsynced WordPress pattern (wp_block with wp_pattern_sync_status=unsynced) from validated native Gutenberg block markup or from a readable workspace page. Checks pattern creation and source page read permissions separately, rejects privileged markup, and strips synced references.',
		'write',
		array(
			'title'        => wp_mem_mcp_string( 'Non-empty template title.' ),
			'content'      => wp_mem_mcp_string( 'Native Gutenberg block markup (mutually exclusive with sourcePageId).' ),
			'sourcePageId' => wp_mem_mcp_id( 'Readable workspace page ID whose blocks are copied into the template (mutually exclusive with content).' ),
			'status'       => wp_mem_mcp_string( 'Pattern visibility status (default publish).', array( 'publish', 'private', 'draft' ) ),
		),
		array( 'title' ),
		static function ( array $input ) {
			if ( ! wp_mem_mcp_content_can_create_pattern() ) {
				return new WP_Error(
					'wp_mem_mcp_template_forbidden',
					__( 'You do not have permission to create page templates.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$title = trim( sanitize_text_field( (string) $input['title'] ) );
			if ( '' === $title ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_title',
					__( 'Template title cannot be empty.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$has_content = isset( $input['content'] ) && is_string( $input['content'] );
			$has_source  = isset( $input['sourcePageId'] );
			if ( $has_content === $has_source ) {
				return new WP_Error(
					'wp_mem_mcp_invalid_source',
					__( 'Provide either content or sourcePageId, not both or neither.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			if ( $has_source ) {
				$source_page = wp_mem_document_get_page( (int) $input['sourcePageId'] );
				if ( null === $source_page || ! wp_mem_document_can_read( $source_page ) ) {
					return new WP_Error(
						'wp_mem_mcp_source_forbidden',
						__( 'You do not have permission to read the source page.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				$raw_content = (string) $source_page->post_content;
			} else {
				$raw_content = (string) $input['content'];
			}

			$validated = wp_mem_mcp_content_validate_template_content( $raw_content );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			$parsed    = wp_mem_mcp_content_compact_blocks( parse_blocks( $validated ) );
			$seen_ids  = array();
			$fresh_ids = array();
			wp_mem_mcp_content_collect_block_ids( $parsed, $seen_ids );
			$cloned    = wp_mem_mcp_content_clone_blocks_fresh_ids( $parsed, $seen_ids, $fresh_ids );
			$content   = wp_mem_mcp_content_serialize_block_list( $cloned );

			$status = isset( $input['status'] ) && is_string( $input['status'] ) ? $input['status'] : 'publish';
			$type   = get_post_type_object( 'wp_block' );
			if ( in_array( $status, array( 'publish', 'private' ), true )
				&& ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_forbidden',
					__( 'You do not have permission to publish templates with that status.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$pattern_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'wp_block',
						'post_status'  => $status,
						'post_title'   => $title,
						'post_content' => $content,
						'post_author'  => get_current_user_id(),
					)
				),
				true
			);
			if ( is_wp_error( $pattern_id ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_create_failed',
					__( 'Could not save page template.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}

			update_post_meta( (int) $pattern_id, 'wp_pattern_sync_status', 'unsynced' );

			$pattern = get_post( (int) $pattern_id );
			if ( ! ( $pattern instanceof WP_Post ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_create_failed',
					__( 'Created page template could not be loaded.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}

			return wp_mem_mcp_content_template_payload( $pattern, true );
		},
		static function ( array $input ): bool {
			if ( ! wp_mem_mcp_content_can_create_pattern() ) {
				return false;
			}
			if ( isset( $input['sourcePageId'] ) ) {
				$source = wp_mem_document_get_page( absint( $input['sourcePageId'] ) );
				if ( null === $source || ! wp_mem_document_can_read( $source ) ) {
					return false;
				}
			}
			return true;
		},
		$template_detail_output
	);

	// ------------------------------------------------------------------------
	// 10. update-page-template (#19)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'update-page-template',
		array( 19 ),
		'Update a reusable page template',
		'Update the title, native Gutenberg block markup, or status of an editable unsynced WordPress pattern template. Keeps wp_pattern_sync_status=unsynced so existing pages created from the template remain independent and unchanged.',
		'set',
		array(
			'templateId' => wp_mem_mcp_id( 'Editable unsynced pattern (wp_block) ID.' ),
			'title'      => wp_mem_mcp_string( 'Updated non-empty template title.' ),
			'content'    => wp_mem_mcp_string( 'Updated native Gutenberg block markup.' ),
			'status'     => wp_mem_mcp_string( 'Updated pattern status.', array( 'publish', 'private', 'draft' ) ),
		),
		array( 'templateId' ),
		static function ( array $input ) {
			$pattern = get_post( (int) $input['templateId'] );
			if ( ! ( $pattern instanceof WP_Post ) || ! wp_mem_mcp_content_can_edit_pattern( $pattern ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_forbidden',
					__( 'You do not have permission to edit this page template.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$update = array( 'ID' => (int) $pattern->ID );
			$dirty  = false;

			if ( isset( $input['title'] ) ) {
				$title = trim( sanitize_text_field( (string) $input['title'] ) );
				if ( '' === $title ) {
					return new WP_Error(
						'wp_mem_mcp_invalid_title',
						__( 'Template title cannot be empty.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
				$update['post_title'] = $title;
				$dirty                = true;
			}

			if ( isset( $input['content'] ) ) {
				$validated = wp_mem_mcp_content_validate_template_content( (string) $input['content'] );
				if ( is_wp_error( $validated ) ) {
					return $validated;
				}
				$update['post_content'] = $validated;
				$dirty                  = true;
			}

			if ( isset( $input['status'] ) ) {
				$status = (string) $input['status'];
				$type   = get_post_type_object( 'wp_block' );
				if ( in_array( $status, array( 'publish', 'private' ), true )
					&& ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) ) {
					return new WP_Error(
						'wp_mem_mcp_template_forbidden',
						__( 'You do not have permission to publish templates with that status.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				$update['post_status'] = $status;
				$dirty                 = true;
			}

			if ( ! $dirty ) {
				return new WP_Error(
					'wp_mem_mcp_no_changes',
					__( 'Provide at least one of title, content, or status to update.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$result = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $result ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_update_failed',
					__( 'Could not update page template.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}

			// Guarantee the pattern remains unsynced.
			update_post_meta( (int) $pattern->ID, 'wp_pattern_sync_status', 'unsynced' );

			$updated = get_post( (int) $pattern->ID );
			if ( ! ( $updated instanceof WP_Post ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_update_failed',
					__( 'Updated page template could not be loaded.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}

			return wp_mem_mcp_content_template_payload( $updated, true );
		},
		static fn( array $input ): bool => wp_mem_mcp_content_can_edit_pattern( absint( $input['templateId'] ?? 0 ) ),
		$template_detail_output
	);

	// ------------------------------------------------------------------------
	// 11. apply-page-template (#19)
	// ------------------------------------------------------------------------
	wp_mem_mcp_register(
		'apply-page-template',
		array( 19 ),
		'Apply a reusable page template',
		'Instantiate an independent copy of an accessible unsynced pattern template into either a new workspace page (draft by default) or an existing editable workspace page, cloning all blocks with fresh unique IDs and never creating a synced reference. Checks pattern read access and destination page permissions separately.',
		'write',
		array(
			'templateId' => wp_mem_mcp_id( 'Accessible unsynced pattern (wp_block) ID.' ),
			'pageId'     => wp_mem_mcp_id( 'Optional existing editable workspace page ID to insert blocks into; omit to create a new page.' ),
			'title'      => wp_mem_mcp_string( 'Optional title for a newly created page (defaults to template title).' ),
			'parentId'   => wp_mem_mcp_id( 'Optional readable parent page ID when creating a new page.' ),
			'status'     => wp_mem_mcp_string( 'Optional status for a newly created page (default draft; never auto-published publicly).', array( 'draft', 'private', 'pending' ) ),
			'insertMode' => wp_mem_mcp_string( 'Insertion mode when applying into an existing pageId (default append).', array( 'append', 'prepend', 'replace' ) ),
			'position'   => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based top-level block index when applying into an existing pageId.' ),
		),
		array( 'templateId' ),
		static function ( array $input ) {
			$pattern = get_post( (int) $input['templateId'] );
			if ( ! ( $pattern instanceof WP_Post ) || ! wp_mem_mcp_content_can_read_pattern( $pattern ) ) {
				return new WP_Error(
					'wp_mem_mcp_template_forbidden',
					__( 'This page template is not available.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$validated_template = wp_mem_mcp_content_validate_template_content( (string) $pattern->post_content );
			if ( is_wp_error( $validated_template ) ) {
				return $validated_template;
			}
			$template_blocks = wp_mem_mcp_content_compact_blocks( parse_blocks( $validated_template ) );
			$seen_ids        = array();
			wp_mem_mcp_content_collect_block_ids( $template_blocks, $seen_ids );

			// Case A: Apply into an existing editable workspace page.
			if ( isset( $input['pageId'] ) ) {
				$page = wp_mem_document_get_page( (int) $input['pageId'] );
				if ( null === $page || ! wp_mem_document_can_edit( $page ) ) {
					return new WP_Error(
						'wp_mem_mcp_page_forbidden',
						__( 'You do not have permission to edit the target page.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}

				$existing_blocks = wp_mem_mcp_content_compact_blocks( parse_blocks( (string) $page->post_content ) );
				wp_mem_mcp_content_collect_block_ids( $existing_blocks, $seen_ids );

				$fresh_ids    = array();
				$cloned       = wp_mem_mcp_content_clone_blocks_fresh_ids( $template_blocks, $seen_ids, $fresh_ids );
				$markups      = array_map( 'serialize_block', $cloned );
				$insert_mode  = isset( $input['insertMode'] ) && is_string( $input['insertMode'] ) ? $input['insertMode'] : 'append';
				$position     = isset( $input['position'] ) ? (int) $input['position'] : null;
				$saved        = wp_mem_mcp_content_save_inserted_blocks( $page, $markups, $position, $insert_mode );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}

				$reloaded = $saved['page'];
				return array(
					'pageId'     => (int) $reloaded->ID,
					'templateId' => (int) $pattern->ID,
					'created'    => false,
					'title'      => wp_mem_document_safe_title( $reloaded ),
					'status'     => (string) $reloaded->post_status,
					'parentId'   => (int) $reloaded->post_parent,
					'synced'     => false,
					'blockCount' => $saved['blockCount'],
					'blockIds'   => $fresh_ids,
				);
			}

			// Case B: Instantiate a brand-new workspace page from the template.
			$page_type = get_post_type_object( 'page' );
			if ( ! $page_type || ! current_user_can( $page_type->cap->create_posts ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_forbidden',
					__( 'You do not have permission to create workspace pages.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$parent_id = 0;
			if ( isset( $input['parentId'] ) ) {
				$parent = wp_mem_document_get_page( (int) $input['parentId'] );
				if ( null === $parent || 'page' !== $parent->post_type || ! wp_mem_document_can_read( $parent ) ) {
					return new WP_Error(
						'wp_mem_mcp_parent_forbidden',
						__( 'The requested parent page is not accessible.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				$parent_id = (int) $parent->ID;
			}

			$status = isset( $input['status'] ) && is_string( $input['status'] ) ? $input['status'] : 'draft';
			if ( 'private' === $status && ! current_user_can( $page_type->cap->publish_posts ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_forbidden',
					__( 'You do not have permission to create a private published page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$title = isset( $input['title'] ) && is_string( $input['title'] ) && '' !== trim( $input['title'] )
				? sanitize_text_field( $input['title'] )
				: html_entity_decode( wp_strip_all_tags( (string) $pattern->post_title ), ENT_QUOTES, 'UTF-8' );

			$fresh_ids = array();
			$cloned    = wp_mem_mcp_content_clone_blocks_fresh_ids( $template_blocks, $seen_ids, $fresh_ids );
			$content   = wp_mem_mcp_content_serialize_block_list( $cloned );

			$new_page_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'page',
						'post_status'  => $status,
						'post_title'   => $title,
						'post_content' => $content,
						'post_parent'  => $parent_id,
						'post_author'  => get_current_user_id(),
					)
				),
				true
			);
			if ( is_wp_error( $new_page_id ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_create_failed',
					__( 'Could not create page from template.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}

			$created_page = get_post( (int) $new_page_id );
			if ( ! ( $created_page instanceof WP_Post ) ) {
				return new WP_Error(
					'wp_mem_mcp_page_create_failed',
					__( 'Created page could not be loaded.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}

			$final_blocks = wp_mem_mcp_content_compact_blocks( parse_blocks( (string) $created_page->post_content ) );

			return array(
				'pageId'     => (int) $created_page->ID,
				'templateId' => (int) $pattern->ID,
				'created'    => true,
				'title'      => wp_mem_document_safe_title( $created_page ),
				'status'     => (string) $created_page->post_status,
				'parentId'   => (int) $created_page->post_parent,
				'synced'     => false,
				'blockCount' => count( $final_blocks ),
				'blockIds'   => $fresh_ids,
			);
		},
		static function ( array $input ): bool {
			if ( ! wp_mem_mcp_content_can_read_pattern( absint( $input['templateId'] ?? 0 ) ) ) {
				return false;
			}
			if ( isset( $input['pageId'] ) ) {
				$page = wp_mem_document_get_page( absint( $input['pageId'] ) );
				return null !== $page && wp_mem_document_can_edit( $page );
			}
			$page_type = get_post_type_object( 'page' );
			if ( ! $page_type || ! current_user_can( $page_type->cap->create_posts ) ) {
				return false;
			}
			if ( isset( $input['parentId'] ) ) {
				$parent = wp_mem_document_get_page( absint( $input['parentId'] ) );
				if ( null === $parent || 'page' !== $parent->post_type || ! wp_mem_document_can_read( $parent ) ) {
					return false;
				}
			}
			return true;
		},
		array(
			'pageId'     => wp_mem_mcp_id( 'Created or updated workspace page ID.' ),
			'templateId' => wp_mem_mcp_id( 'Applied unsynced pattern ID.' ),
			'created'    => array( 'type' => 'boolean', 'description' => 'True when a new page was created; false when inserted into an existing page.' ),
			'title'      => wp_mem_mcp_string( 'Page title.' ),
			'status'     => wp_mem_mcp_string( 'Page post status.' ),
			'parentId'   => array( 'type' => 'integer', 'minimum' => 0 ),
			'synced'     => array( 'type' => 'boolean', 'description' => 'Always false; copied blocks evolve independently of the pattern.' ),
			'blockCount' => array( 'type' => 'integer', 'minimum' => 1 ),
			'blockIds'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Freshly generated wpMemBlockId assigned to a copied block.' ) ),
		)
	);
} )();
