<?php
/**
 * WordPress workspace import, export, and recovery endpoints (#87).
 *
 * Scoped to wp-mem REST namespace wp-mem/v1 with per-object capability checks,
 * safe bounded upload handling (no unsafe archive extraction), and sanitized persistence.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/shared.php';

if ( ! defined( 'WP_MEM_TRANSFER_MAX_TEXT_BYTES' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_TEXT_BYTES', 2 * 1024 * 1024 ); // 2 MB
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_ZIP_BYTES' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_ZIP_BYTES', 20 * 1024 * 1024 ); // 20 MB compressed
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_ZIP_UNCOMPRESSED' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_ZIP_UNCOMPRESSED', 50 * 1024 * 1024 ); // 50 MB total uncompressed
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_ZIP_ENTRY_BYTES' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_ZIP_ENTRY_BYTES', 10 * 1024 * 1024 ); // 10 MB single entry
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_ZIP_ENTRIES' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_ZIP_ENTRIES', 300 );
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_ZIP_DEPTH' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_ZIP_DEPTH', 10 );
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_CSV_ROWS' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_CSV_ROWS', 2000 );
}
if ( ! defined( 'WP_MEM_TRANSFER_MAX_CSV_COLS' ) ) {
	define( 'WP_MEM_TRANSFER_MAX_CSV_COLS', 100 );
}

add_action( 'init', 'wp_mem_transfer_maybe_register_db_type', 20 );
add_action( 'rest_api_init', 'wp_mem_transfer_register_routes' );

/**
 * Ensure wp_mem_db CPT exists if the databases module (#85) is not installed yet.
 */
function wp_mem_transfer_maybe_register_db_type() {
	if ( post_type_exists( 'wp_mem_db' ) ) {
		return;
	}

	register_post_type(
		'wp_mem_db',
		array(
			'labels'          => array(
				'name'          => __( 'Workspace Databases', 'wp-mem' ),
				'singular_name' => __( 'Workspace Database', 'wp-mem' ),
			),
			'public'          => false,
			'show_ui'         => false,
			'show_in_rest'    => false,
			'capability_type' => 'page',
			'map_meta_cap'    => true,
			'supports'        => array( 'title', 'editor', 'author', 'custom-fields' ),
		)
	);
}

/**
 * Register wp-mem/v1 transfer, export, trash, and revision routes.
 */
function wp_mem_transfer_register_routes() {
	$namespace = 'wp-mem/v1';

	register_rest_route(
		$namespace,
		'/transfer/preview',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_transfer_rest_preview',
			'permission_callback' => 'wp_mem_transfer_can_import',
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/import',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_transfer_rest_import',
			'permission_callback' => 'wp_mem_transfer_can_import',
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/export/page/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_transfer_rest_export_page',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id'     => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
				'format' => array(
					'required'          => true,
					'sanitize_callback' => 'sanitize_key',
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/export/database/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_transfer_rest_export_database',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id'         => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
				'query' => array( 'type' => 'string', 'required' => false ),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/trash',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_transfer_rest_list_trash',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/trash/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_transfer_rest_trash_page',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id' => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/trash/(?P<id>\d+)/restore',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_transfer_rest_restore_trash',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id' => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/revisions/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_transfer_rest_list_revisions',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id' => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/revisions/(?P<id>\d+)/compare',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_transfer_rest_compare_revisions',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id'   => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
				'from' => array(
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'to'   => array(
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/transfer/revisions/(?P<id>\d+)/restore',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_transfer_rest_restore_revision',
			'permission_callback' => 'wp_mem_transfer_can_access_workspace',
			'args'                => array(
				'id'         => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
				'revisionId' => array(
					'required'          => true,
					'validate_callback' => 'wp_mem_transfer_validate_positive_id',
				),
			),
		)
	);
}

/**
 * Validate a positive numeric ID parameter.
 *
 * @param mixed $value Parameter value.
 * @return bool
 */
function wp_mem_transfer_validate_positive_id( $value ) {
	return is_numeric( $value ) && (int) $value > 0;
}

/**
 * Baseline workspace access check.
 *
 * @return bool
 */
function wp_mem_transfer_can_access_workspace() {
	return is_user_logged_in() && current_user_can( 'read' );
}

/**
 * Import permission check.
 *
 * @return bool
 */
function wp_mem_transfer_can_import() {
	return is_user_logged_in() && current_user_can( 'edit_pages' );
}

/**
 * Optional sharing grant lookup exposed by #86.
 *
 * @param int    $post_id Post ID.
 * @param string $level   Access level: read, comment, edit.
 * @return bool
 */
function wp_mem_transfer_sharing_can( $post_id, $level = 'read' ) {
	if ( function_exists( 'wp_mem_sharing_can' ) ) {
		return (bool) wp_mem_sharing_can( (int) $post_id, $level );
	}
	return false;
}

/**
 * Check whether the current user can read a real page object without leaking protected content.
 *
 * @param mixed $post Post object or ID.
 * @return bool
 */
function wp_mem_transfer_can_read_page( $post ) {
	$post = get_post( $post );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}

	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	if ( ! empty( $post->post_password ) && ! current_user_can( 'edit_post', $post->ID ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $post ) !== 0 ) {
		if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, get_current_user_id() ) ) {
			return false;
		}
	}

	if ( 'publish' === $post->post_status ) {
		return current_user_can( 'read_post', $post->ID ) || wp_mem_transfer_sharing_can( $post->ID, 'read' );
	}

	if ( 'private' === $post->post_status ) {
		return current_user_can( 'read_post', $post->ID ) || wp_mem_transfer_sharing_can( $post->ID, 'read' );
	}

	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return current_user_can( 'edit_post', $post->ID ) || wp_mem_transfer_sharing_can( $post->ID, 'read' );
	}

	return false;
}

/**
 * Check whether the current user can read a workspace database object.
 *
 * @param mixed $db_post Database post object or ID.
 * @return bool
 */
function wp_mem_transfer_can_read_database( $db_post ) {
	$db_post = get_post( $db_post );
	if ( ! ( $db_post instanceof WP_Post ) || 'wp_mem_db' !== $db_post->post_type ) {
		return false;
	}

	if ( in_array( $db_post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	if ( ! empty( $db_post->post_password ) && ! current_user_can( 'edit_post', $db_post->ID ) ) {
		return false;
	}

	if ( in_array( $db_post->post_status, array( 'publish', 'private' ), true ) ) {
		return current_user_can( 'read_post', $db_post->ID ) || wp_mem_transfer_sharing_can( $db_post->ID, 'read' );
	}

	if ( in_array( $db_post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return current_user_can( 'edit_post', $db_post->ID ) || wp_mem_transfer_sharing_can( $db_post->ID, 'read' );
	}

	return false;
}

/**
 * Determine supported importer kind from filename.
 *
 * @param string $filename Raw filename.
 * @return string|null One of 'zip', 'markdown', 'text', 'csv', or null.
 */
function wp_mem_transfer_import_kind( $filename ) {
	if ( ! is_string( $filename ) ) {
		return null;
	}

	$trimmed = trim( $filename );
	if ( '' === $trimmed || false !== strpos( $trimmed, "\0" ) ) {
		return null;
	}

	$base = preg_replace( '#^.*[/\\\\]#', '', $trimmed );
	$dot  = strrpos( $base, '.' );
	if ( false === $dot || $dot <= 0 ) {
		return null;
	}

	$ext = strtolower( substr( $base, $dot + 1 ) );
	switch ( $ext ) {
		case 'zip':
			return 'zip';
		case 'md':
		case 'markdown':
			return 'markdown';
		case 'txt':
		case 'text':
			return 'text';
		case 'csv':
			return 'csv';
		default:
			return null;
	}
}

/**
 * Validate UTF-8 text and strip optional UTF-8 BOM.
 *
 * @param string $raw Raw file bytes.
 * @return string|WP_Error
 */
function wp_mem_transfer_validate_utf8_text( $raw ) {
	if ( ! is_string( $raw ) ) {
		return new WP_Error( 'wp_mem_invalid_content', __( 'File content must be valid UTF-8 text.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( false !== strpos( $raw, "\0" ) ) {
		return new WP_Error( 'wp_mem_binary_content', __( 'Binary file content cannot be imported as text.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( 0 === strncmp( $raw, "\xEF\xBB\xBF", 3 ) ) {
		$raw = substr( $raw, 3 );
	}

	$valid = function_exists( 'mb_check_encoding' )
		? mb_check_encoding( $raw, 'UTF-8' )
		: ( 1 === preg_match( '//u', $raw ) );

	if ( ! $valid ) {
		return new WP_Error( 'wp_mem_invalid_encoding', __( 'File must be UTF-8 encoded text.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	return $raw;
}

/**
 * Extract and validate upload input from either multipart/form-data or JSON.
 *
 * @param WP_REST_Request $request REST request.
 * @return array|WP_Error
 */
function wp_mem_transfer_extract_upload( WP_REST_Request $request ) {
	$files = $request->get_file_params();

	if ( isset( $files['file'] ) && is_array( $files['file'] ) ) {
		$file = $files['file'];
		$err  = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_OK !== $err ) {
			$message = ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err )
				? __( 'The uploaded file exceeds the maximum allowed size.', 'wp-mem' )
				: __( 'The file upload could not be completed.', 'wp-mem' );
			return new WP_Error( 'wp_mem_upload_error', $message, array( 'status' => 400 ) );
		}

		$tmp_path = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$filename = isset( $file['name'] ) ? wp_basename( (string) $file['name'] ) : '';
		$kind     = wp_mem_transfer_import_kind( $filename );

		if ( null === $kind ) {
			return new WP_Error(
				'wp_mem_unsupported_file',
				__( 'Unsupported file type. Upload a Notion ZIP, Markdown (.md), plain text (.txt), or CSV (.csv) file.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $tmp_path || ! is_file( $tmp_path ) || ! is_readable( $tmp_path ) ) {
			return new WP_Error( 'wp_mem_missing_upload', __( 'Uploaded file could not be read.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$size = filesize( $tmp_path );
		if ( false === $size || $size <= 0 ) {
			return new WP_Error( 'wp_mem_empty_file', __( 'The uploaded file is empty.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$limit = ( 'zip' === $kind ) ? WP_MEM_TRANSFER_MAX_ZIP_BYTES : WP_MEM_TRANSFER_MAX_TEXT_BYTES;
		if ( $size > $limit ) {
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

		if ( 'zip' === $kind ) {
			return array(
				'kind'     => 'zip',
				'filename' => sanitize_file_name( $filename ),
				'tmp_path' => $tmp_path,
				'size'     => $size,
				'content'  => null,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local PHP upload temp file directly.
		$raw = file_get_contents( $tmp_path );
		if ( false === $raw ) {
			return new WP_Error( 'wp_mem_read_failed', __( 'Could not read the uploaded file.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$text = wp_mem_transfer_validate_utf8_text( $raw );
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		return array(
			'kind'     => $kind,
			'filename' => sanitize_file_name( $filename ),
			'tmp_path' => null,
			'size'     => strlen( $raw ),
			'content'  => $text,
		);
	}

	// JSON text payload fallback for Markdown, plain text, and CSV.
	$filename = (string) $request->get_param( 'filename' );
	$content  = $request->get_param( 'content' );
	$kind     = wp_mem_transfer_import_kind( $filename );

	if ( null === $kind ) {
		return new WP_Error(
			'wp_mem_unsupported_file',
			__( 'Unsupported file type. Choose a Notion ZIP, Markdown (.md), plain text (.txt), or CSV (.csv) file.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 'zip' === $kind ) {
		return new WP_Error(
			'wp_mem_zip_requires_multipart',
			__( 'ZIP archives must be uploaded as a multipart file.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( ! is_string( $content ) || '' === trim( $content ) ) {
		return new WP_Error( 'wp_mem_empty_file', __( 'The selected file is empty.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( strlen( $content ) > WP_MEM_TRANSFER_MAX_TEXT_BYTES ) {
		return new WP_Error(
			'wp_mem_file_too_large',
			sprintf(
				/* translators: %s: human-readable file size limit */
				__( 'File exceeds the %s import limit.', 'wp-mem' ),
				size_format( WP_MEM_TRANSFER_MAX_TEXT_BYTES )
			),
			array( 'status' => 413 )
		);
	}

	$text = wp_mem_transfer_validate_utf8_text( $content );
	if ( is_wp_error( $text ) ) {
		return $text;
	}

	return array(
		'kind'     => $kind,
		'filename' => sanitize_file_name( wp_basename( $filename ) ),
		'tmp_path' => null,
		'size'     => strlen( $content ),
		'content'  => $text,
	);
}

/**
 * Parse a Notion-style filename stem into its base name, optional 32-hex Notion ID,
 * and optional `_all` companion suffix (CSV exports only).
 *
 * @param string $stem             Filename stem without extension.
 * @param bool   $allow_all_suffix Whether to recognize Notion's `<id>_all` suffix.
 * @return array{base:string,notionId:?string,isAll:bool,stemWithoutAll:string}
 */
function wp_mem_transfer_parse_notion_stem( $stem, $allow_all_suffix = false ) {
	$stem = (string) $stem;
	if ( $allow_all_suffix && preg_match( '/^(.*?)\s+([0-9a-f]{32})(_all)?$/i', $stem, $m ) ) {
		$base = rtrim( $m[1] );
		if ( '' !== $base ) {
			return array(
				'base'           => $base,
				'notionId'       => strtolower( $m[2] ),
				'isAll'          => ! empty( $m[3] ),
				'stemWithoutAll' => $base . ' ' . $m[2],
			);
		}
	} elseif ( preg_match( '/^(.*?)\s+([0-9a-f]{32})$/i', $stem, $m ) ) {
		$base = rtrim( $m[1] );
		if ( '' !== $base ) {
			return array(
				'base'           => $base,
				'notionId'       => strtolower( $m[2] ),
				'isAll'          => false,
				'stemWithoutAll' => $stem,
			);
		}
	}

	return array(
		'base'           => $stem,
		'notionId'       => null,
		'isAll'          => false,
		'stemWithoutAll' => $stem,
	);
}

/**
 * Join a POSIX archive directory and child name without leading slashes.
 *
 * @param string $dir  Parent directory (empty string for archive root).
 * @param string $name Child segment.
 * @return string
 */
function wp_mem_transfer_join_archive_path( $dir, $name ) {
	return '' === $dir ? $name : $dir . '/' . $name;
}

/**
 * Normalize a title for case- and whitespace-insensitive comparison.
 *
 * @param string $title Raw title.
 * @return string
 */
function wp_mem_transfer_normalize_match_title( $title ) {
	$clean = trim( preg_replace( '/\s+/', ' ', (string) $title ) );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $clean, 'UTF-8' ) : strtolower( $clean );
}

/**
 * Strip Notion's 32-hex ID suffix (and optional `_all` database export suffix)
 * and clean a filename into a readable title.
 *
 * @param string $name Filename or stem.
 * @return string
 */
function wp_mem_transfer_clean_title( $name ) {
	$stem = preg_replace( '/\.[^.]+$/', '', wp_basename( (string) $name ) );
	$stem = preg_replace( '/\s+[0-9a-f]{32}(?:_all)?$/i', '', $stem );
	$stem = str_replace( array( '_', '-' ), ' ', $stem );
	$stem = trim( preg_replace( '/\s+/', ' ', $stem ) );
	return '' !== $stem ? sanitize_text_field( $stem ) : __( 'Untitled import', 'wp-mem' );
}

/**
 * Sanitize a link or image URL, permitting only safe schemes or relative paths.
 *
 * @param string $url          Raw URL.
 * @param bool   $allow_mailto Whether to allow mailto: URLs (true for links, false for images).
 * @return string Safe URL or empty string.
 */
function wp_mem_transfer_sanitize_link_url( $url, $allow_mailto = true ) {
	$url = trim( (string) $url );
	if ( ! wp_mem_is_safe_url( $url, array( 'allow_empty' => false, 'allow_tel' => false, 'allow_mailto' => $allow_mailto ) ) ) {
		return '';
	}

	if ( function_exists( 'esc_url' ) ) {
		$protocols = $allow_mailto ? array( 'http', 'https', 'mailto' ) : array( 'http', 'https' );
		return esc_url( $url, $protocols );
	}

	return $url;
}

/**
 * Strip unsafe URL attributes from sanitized export and preview HTML fragments using
 * WordPress core's WP_HTML_Tag_Processor and the canonical URL validator with an
 * explicit, load-order-independent policy (disallowing tel:).
 *
 * @param string $html Sanitized HTML fragment.
 * @return string
 */
function wp_mem_transfer_strip_unsafe_html_urls( $html ) {
	$html = (string) $html;
	if ( '' === $html || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return $html;
	}

	$processor       = new WP_HTML_Tag_Processor( $html );
	$link_url_attrs  = array( 'href', 'cite', 'action' );
	$media_url_attrs = array( 'src', 'poster', 'data' );

	while ( $processor->next_tag() ) {
		foreach ( $link_url_attrs as $attr ) {
			$val = $processor->get_attribute( $attr );
			if ( null === $val ) {
				continue;
			}
			if ( ! is_string( $val ) || ! wp_mem_is_safe_url( $val, array( 'allow_empty' => true, 'allow_tel' => false ) ) ) {
				$processor->remove_attribute( $attr );
			}
		}
		foreach ( $media_url_attrs as $attr ) {
			$val = $processor->get_attribute( $attr );
			if ( null === $val ) {
				continue;
			}
			if ( ! is_string( $val ) || ! wp_mem_is_safe_url( $val, array( 'allow_empty' => true, 'allow_tel' => false, 'allow_mailto' => false ) ) ) {
				$processor->remove_attribute( $attr );
			}
		}
		$raw_srcset = $processor->get_attribute( 'srcset' );
		if ( null !== $raw_srcset ) {
			$candidates  = wp_mem_extract_srcset_urls( is_string( $raw_srcset ) ? $raw_srcset : '' );
			$srcset_safe = ! empty( $candidates );
			foreach ( $candidates as $candidate ) {
				if ( ! wp_mem_is_safe_url( $candidate, array( 'allow_empty' => false, 'allow_tel' => false, 'allow_mailto' => false ) ) ) {
					$srcset_safe = false;
					break;
				}
			}
			if ( ! $srcset_safe ) {
				$processor->remove_attribute( 'srcset' );
			}
		}
	}

	return $processor->get_updated_html();
}

/**
 * Sanitize plain literal data text (CSV cells, record titles, text properties)
 * without stripping angle-bracket text, entities, quotes, or Unicode.
 *
 * Strips NUL bytes and disallowed ASCII control characters, normalizes line endings
 * to LF, and validates UTF-8. Escaping happens on output.
 *
 * @param mixed $value             Raw scalar value.
 * @param bool  $preserve_newlines Whether to preserve line breaks (true) or collapse them to spaces.
 * @return string
 */
function wp_mem_transfer_sanitize_literal_text( $value, $preserve_newlines = true ) {
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
	if ( function_exists( 'wp_check_invalid_utf8' ) ) {
		$text = wp_check_invalid_utf8( $text );
	}
	if ( ! $preserve_newlines ) {
		$text = preg_replace( '/\n+/', ' ', $text );
	}
	$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $text );
	return is_string( $text ) ? $text : '';
}

/**
 * Append a structured import warning, deduplicating identical document-level entries.
 *
 * @param array<int, array<string, mixed>> $warnings Warning list passed by reference.
 * @param string                           $code     Machine-readable warning code.
 * @param string                           $message  Human-readable explanation.
 * @param array<string, mixed>             $extra    Optional context fields (path, row, column, value, expectedType, target).
 * @return void
 */
function wp_mem_transfer_push_warning( array &$warnings, $code, $message, array $extra = array() ) {
	$entry = array_merge(
		array(
			'code'    => (string) $code,
			'message' => (string) $message,
		),
		$extra
	);
	if ( empty( $extra ) ) {
		foreach ( $warnings as $existing ) {
			if (
				( $existing['code'] ?? '' ) === $entry['code'] &&
				( $existing['message'] ?? '' ) === $entry['message'] &&
				! isset( $existing['row'] ) &&
				! isset( $existing['path'] )
			) {
				return;
			}
		}
	}
	$warnings[] = $entry;
}

/**
 * Serialize Gutenberg block attributes using WordPress core's serializer when available.
 *
 * @param array<string, mixed> $attrs Block attributes.
 * @return string
 */
function wp_mem_transfer_serialize_block_attributes( array $attrs ) {
	if ( function_exists( 'serialize_block_attributes' ) ) {
		return serialize_block_attributes( $attrs );
	}
	$encoded = function_exists( 'wp_json_encode' )
		? wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		: json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	return strtr(
		(string) $encoded,
		array(
			'\\\\' => '\\u005c',
			'--'   => '\\u002d\\u002d',
			'<'    => '\\u003c',
			'>'    => '\\u003e',
			'&'    => '\\u0026',
			'\\"'  => '\\u0022',
		)
	);
}

/**
 * Serialize a parsed Gutenberg block structure using WordPress core's serialize_block() when available.
 *
 * @param array<string, mixed> $block Parsed block array.
 * @return string
 */
function wp_mem_transfer_serialize_block( array $block ) {
	if ( function_exists( 'serialize_block' ) ) {
		return serialize_block( $block );
	}

	$block_content = '';
	$index         = 0;
	$inner_blocks  = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
	$inner_content = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array();
	foreach ( $inner_content as $chunk ) {
		$block_content .= is_string( $chunk ) ? $chunk : wp_mem_transfer_serialize_block( $inner_blocks[ $index++ ] );
	}

	$name = (string) ( $block['blockName'] ?? '' );
	if ( '' === $name ) {
		return $block_content;
	}
	if ( 0 === strpos( $name, 'core/' ) ) {
		$name = substr( $name, 5 );
	}

	$attrs     = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$attr_json = ! empty( $attrs ) ? ' ' . wp_mem_transfer_serialize_block_attributes( $attrs ) : '';

	if ( '' === $block_content ) {
		return "<!-- wp:{$name}{$attr_json} /-->";
	}
	return "<!-- wp:{$name}{$attr_json} -->\n{$block_content}\n<!-- /wp:{$name} -->";
}

/**
 * Return allowed inline HTML tags for checklists and safe inline markup.
 *
 * @return array<string, array<string, bool>>
 */
function wp_mem_transfer_allowed_inline_html() {
	if ( function_exists( 'wp_mem_feature_5_allowed_inline_html' ) ) {
		return wp_mem_feature_5_allowed_inline_html();
	}
	return array(
		'a'      => array(
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'code'   => array(),
		'mark'   => array(
			'data-color' => true,
			'class'      => true,
			'style'      => true,
		),
		's'      => array(),
		'del'    => array(),
		'u'      => array(),
		'span'   => array(
			'class' => true,
			'style' => true,
		),
		'br'     => array(),
	);
}

/**
 * Sanitize inline HTML for checklist items (matching #5 / #8 allowlist).
 *
 * @param string $html Inline HTML fragment.
 * @return string
 */
function wp_mem_transfer_sanitize_checklist_inline( $html ) {
	if ( function_exists( 'wp_kses' ) ) {
		return wp_kses( (string) $html, wp_mem_transfer_allowed_inline_html(), array( 'http', 'https', 'mailto', 'tel' ) );
	}
	return (string) $html;
}

/**
 * Sanitize HTML for standalone export and import previews, permitting core post markup
 * plus disabled read-only checklist checkboxes while forbidding scripts and forms.
 *
 * @param string $html Rendered HTML string.
 * @return string
 */
function wp_mem_transfer_sanitize_export_html( $html ) {
	$html = (string) $html;
	if ( '' === trim( $html ) ) {
		return '';
	}
	if ( function_exists( 'wp_kses' ) && function_exists( 'wp_kses_allowed_html' ) ) {
		$allowed          = wp_kses_allowed_html( 'post' );
		$allowed['input'] = array(
			'type'            => array( 'values' => array( 'checkbox' ) ),
			'class'           => true,
			'disabled'        => true,
			'checked'         => true,
			'aria-labelledby' => true,
			'aria-disabled'   => true,
			'id'              => true,
		);
		$clean = wp_kses( $html, $allowed, array( 'http', 'https', 'mailto' ) );
		// Ensure exported/preview checklist checkboxes are read-only while preserving checked state.
		$clean = preg_replace_callback(
			'/<input\b([^>]*?)(\/?)>/i',
			static function ( $m ) {
				$attrs = $m[1];
				if ( 1 !== preg_match( '/\btype\s*=\s*["\']?checkbox["\']?/i', $attrs ) ) {
					return '';
				}
				if ( 1 !== preg_match( '/\bdisabled\b/i', $attrs ) ) {
					$attrs .= ' disabled="disabled"';
				}
				return '<input' . $attrs . ' />';
			},
			$clean
		);
		return is_string( $clean ) ? wp_mem_transfer_strip_unsafe_html_urls( $clean ) : '';
	}
	return wp_mem_transfer_strip_unsafe_html_urls( wp_kses_post( $html ) );
}

/**
 * Check whether a single UTF-8 character is whitespace (or string boundary).
 *
 * @param string $char UTF-8 character or empty string.
 * @return bool
 */
function wp_mem_transfer_md_is_space( $char ) {
	return '' === $char || 1 === preg_match( '/^[\s\p{Z}]$/u', $char );
}

/**
 * Check whether a single UTF-8 character is punctuation or symbol (CommonMark rule).
 *
 * @param string $char UTF-8 character or empty string.
 * @return bool
 */
function wp_mem_transfer_md_is_punct( $char ) {
	if ( '' === $char || "\x1A" === $char ) {
		return false;
	}
	return 1 === preg_match( '/^[\p{P}\p{S}]$/u', $char );
}

/**
 * Read the last UTF-8 character from a string.
 *
 * @param string $str Input string.
 * @return string
 */
function wp_mem_transfer_md_last_char( $str ) {
	if ( '' === $str ) {
		return '';
	}
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $str, -1, 1, 'UTF-8' );
	}
	if ( preg_match( '/.\z/us', $str, $m ) ) {
		return $m[0];
	}
	return substr( $str, -1 );
}

/**
 * Read the first UTF-8 character from a string.
 *
 * @param string $str Input string.
 * @return string
 */
function wp_mem_transfer_md_first_char( $str ) {
	if ( '' === $str ) {
		return '';
	}
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $str, 0, 1, 'UTF-8' );
	}
	if ( preg_match( '/\A./us', $str, $m ) ) {
		return $m[0];
	}
	return substr( $str, 0, 1 );
}

/**
 * Parse a Markdown link or image `[label](destination "title")` starting at `$open_bracket`.
 *
 * Handles escaped brackets, nested brackets (e.g. images inside links), inline code inside
 * labels, angle-bracket destinations, and balanced parentheses in URLs.
 *
 * @param string $text         Source string.
 * @param int    $open_bracket Byte offset of `[`.
 * @return array{label:string,url:string,end:int}|null
 */
function wp_mem_transfer_md_parse_link_at( $text, $open_bracket ) {
	$len = strlen( $text );
	if ( $open_bracket >= $len || '[' !== $text[ $open_bracket ] ) {
		return null;
	}

	// Find matching `]` respecting escapes, inline code spans, and nested brackets.
	$depth = 0;
	$i     = $open_bracket + 1;
	$close = -1;
	while ( $i < $len ) {
		$ch = $text[ $i ];
		if ( '\\' === $ch && $i + 1 < $len ) {
			$i += 2;
			continue;
		}
		if ( '`' === $ch ) {
			$ticks = strspn( $text, '`', $i );
			$end_c = strpos( $text, str_repeat( '`', $ticks ), $i + $ticks );
			if ( false !== $end_c ) {
				$i = $end_c + $ticks;
				continue;
			}
		}
		if ( '[' === $ch ) {
			$depth++;
		} elseif ( ']' === $ch ) {
			if ( 0 === $depth ) {
				$close = $i;
				break;
			}
			$depth--;
		}
		$i++;
	}

	if ( $close < 0 || $close + 1 >= $len || '(' !== $text[ $close + 1 ] ) {
		return null;
	}

	$label = substr( $text, $open_bracket + 1, $close - $open_bracket - 1 );
	$pos   = $close + 2;
	while ( $pos < $len && ( ' ' === $text[ $pos ] || "\t" === $text[ $pos ] ) ) {
		$pos++;
	}
	if ( $pos >= $len ) {
		return null;
	}

	// Parse URL destination: `<url>` or non-whitespace with balanced parentheses.
	$url = '';
	if ( '<' === $text[ $pos ] ) {
		$pos++;
		$start = $pos;
		while ( $pos < $len && '>' !== $text[ $pos ] && "\n" !== $text[ $pos ] ) {
			if ( '\\' === $text[ $pos ] && $pos + 1 < $len ) {
				$pos += 2;
				continue;
			}
			$pos++;
		}
		if ( $pos >= $len || '>' !== $text[ $pos ] ) {
			return null;
		}
		$url = substr( $text, $start, $pos - $start );
		$pos++;
	} else {
		$start       = $pos;
		$paren_depth = 0;
		while ( $pos < $len ) {
			$ch = $text[ $pos ];
			if ( '\\' === $ch && $pos + 1 < $len ) {
				$pos += 2;
				continue;
			}
			if ( ' ' === $ch || "\t" === $ch || "\n" === $ch || "\r" === $ch ) {
				break;
			}
			if ( '(' === $ch ) {
				$paren_depth++;
			} elseif ( ')' === $ch ) {
				if ( 0 === $paren_depth ) {
					break;
				}
				$paren_depth--;
			}
			$pos++;
		}
		$url = substr( $text, $start, $pos - $start );
	}

	// Skip optional whitespace and quoted title before closing `)`.
	while ( $pos < $len && ( ' ' === $text[ $pos ] || "\t" === $text[ $pos ] ) ) {
		$pos++;
	}
	if ( $pos < $len && ( '"' === $text[ $pos ] || "'" === $text[ $pos ] ) ) {
		$quote = $text[ $pos ];
		$pos++;
		while ( $pos < $len && $quote !== $text[ $pos ] ) {
			if ( '\\' === $text[ $pos ] && $pos + 1 < $len ) {
				$pos += 2;
				continue;
			}
			$pos++;
		}
		if ( $pos >= $len || $quote !== $text[ $pos ] ) {
			return null;
		}
		$pos++;
		while ( $pos < $len && ( ' ' === $text[ $pos ] || "\t" === $text[ $pos ] ) ) {
			$pos++;
		}
	}

	if ( $pos >= $len || ')' !== $text[ $pos ] ) {
		return null;
	}

	$url = preg_replace( '/\\\\([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]^_`{|}~])/', '$1', $url );

	return array(
		'label' => $label,
		'url'   => (string) $url,
		'end'   => $pos + 1,
	);
}

/**
 * Apply CommonMark-compliant emphasis, strong, and strikethrough parsing over tokenized text,
 * keeping intraword underscores literal and supporting nested/combined emphasis cleanly.
 *
 * @param string                $text         Text containing `\x1A<idx>\x1A` placeholders for protected HTML.
 * @param array<string, string> $placeholders Placeholder key => already-escaped HTML map.
 * @return string
 */
function wp_mem_transfer_md_apply_emphasis( $text, array $placeholders ) {
	// Split into atomic nodes: text chunks, protected placeholder HTML, and delimiter runs (`*`, `_`, `~`).
	$nodes  = array();
	$len    = strlen( $text );
	$i      = 0;
	$buffer = '';

	$flush_text = static function () use ( &$nodes, &$buffer ) {
		if ( '' !== $buffer ) {
			$nodes[] = array( 'kind' => 'text', 'val' => $buffer );
			$buffer  = '';
		}
	};

	while ( $i < $len ) {
		$ch = $text[ $i ];
		if ( "\x1A" === $ch ) {
			$end_p = strpos( $text, "\x1A", $i + 1 );
			if ( false !== $end_p ) {
				$key = substr( $text, $i, $end_p - $i + 1 );
				if ( isset( $placeholders[ $key ] ) ) {
					$flush_text();
					$nodes[] = array( 'kind' => 'html', 'val' => $placeholders[ $key ] );
					$i       = $end_p + 1;
					continue;
				}
			}
		}

		if ( '*' === $ch || '_' === $ch || '~' === $ch ) {
			$run_len = strspn( $text, $ch, $i );
			if ( '~' === $ch && 2 !== $run_len ) {
				$buffer .= substr( $text, $i, $run_len );
				$i      += $run_len;
				continue;
			}
			$flush_text();
			$before = wp_mem_transfer_md_last_char( substr( $text, 0, $i ) );
			$after  = wp_mem_transfer_md_first_char( substr( $text, $i + $run_len ) );

			$before_space = wp_mem_transfer_md_is_space( $before );
			$after_space  = wp_mem_transfer_md_is_space( $after );
			$before_punct = wp_mem_transfer_md_is_punct( $before );
			$after_punct  = wp_mem_transfer_md_is_punct( $after );

			$left_flanking  = ! $after_space && ( ! $after_punct || $before_space || $before_punct );
			$right_flanking = ! $before_space && ( ! $before_punct || $after_space || $after_punct );

			if ( '_' === $ch ) {
				// CommonMark rule: underscores cannot open or close emphasis intraword.
				$can_open  = $left_flanking && ( ! $right_flanking || $before_punct );
				$can_close = $right_flanking && ( ! $left_flanking || $after_punct );
			} else {
				$can_open  = $left_flanking;
				$can_close = $right_flanking;
			}

			$nodes[] = array(
				'kind'      => 'delim',
				'char'      => $ch,
				'count'     => $run_len,
				'origCount' => $run_len,
				'canOpen'   => $can_open,
				'canClose'  => $can_close,
				'openTags'  => array(),
				'closeTags' => array(),
			);
			$i += $run_len;
			continue;
		}

		$buffer .= $ch;
		$i++;
	}
	$flush_text();

	// Match closer delimiters with nearest compatible opener delimiters (CommonMark emphasis stack).
	$count = count( $nodes );
	for ( $closer_idx = 0; $closer_idx < $count; $closer_idx++ ) {
		if ( 'delim' !== $nodes[ $closer_idx ]['kind'] || ! $nodes[ $closer_idx ]['canClose'] || $nodes[ $closer_idx ]['count'] <= 0 ) {
			continue;
		}

		$d_char = $nodes[ $closer_idx ]['char'];

		while ( $nodes[ $closer_idx ]['count'] > 0 ) {
			$opener_idx = -1;
			for ( $search = $closer_idx - 1; $search >= 0; $search-- ) {
				if ( 'delim' !== $nodes[ $search ]['kind'] || $nodes[ $search ]['char'] !== $d_char || ! $nodes[ $search ]['canOpen'] || $nodes[ $search ]['count'] <= 0 ) {
					continue;
				}
				// CommonMark rule 9/10: when either delimiter can both open and close,
				// sum of original lengths cannot be a multiple of 3 unless both are multiples of 3.
				if (
					'~' !== $d_char &&
					( $nodes[ $search ]['canClose'] || $nodes[ $closer_idx ]['canOpen'] ) &&
					0 === ( $nodes[ $search ]['origCount'] + $nodes[ $closer_idx ]['origCount'] ) % 3 &&
					( 0 !== $nodes[ $search ]['origCount'] % 3 || 0 !== $nodes[ $closer_idx ]['origCount'] % 3 )
				) {
					continue;
				}
				$opener_idx = $search;
				break;
			}

			if ( $opener_idx < 0 ) {
				break;
			}

			if ( '~' === $d_char ) {
				$use = 2;
				$tag = 's';
			} elseif ( $nodes[ $opener_idx ]['count'] >= 2 && $nodes[ $closer_idx ]['count'] >= 2 ) {
				$use = 2;
				$tag = 'strong';
			} else {
				$use = 1;
				$tag = 'em';
			}

			$nodes[ $opener_idx ]['count'] -= $use;
			$nodes[ $closer_idx ]['count'] -= $use;

			// Inner-most matched tags wrap closest to the content.
			array_unshift( $nodes[ $opener_idx ]['openTags'], '<' . $tag . '>' );
			$nodes[ $closer_idx ]['closeTags'][] = '</' . $tag . '>';

			// Invalidate any unmatched delimiter runs strictly between opener and closer to prevent overlapping tags.
			for ( $mid = $opener_idx + 1; $mid < $closer_idx; $mid++ ) {
				if ( 'delim' === $nodes[ $mid ]['kind'] ) {
					$nodes[ $mid ]['canOpen']  = false;
					$nodes[ $mid ]['canClose'] = false;
				}
			}
		}
	}

	// Render final safe HTML.
	$out = '';
	foreach ( $nodes as $node ) {
		if ( 'html' === $node['kind'] ) {
			$out .= $node['val'];
		} elseif ( 'text' === $node['kind'] ) {
			$out .= esc_html( $node['val'] );
		} else {
			$out .= implode( '', $node['closeTags'] );
			if ( $node['count'] > 0 ) {
				$out .= esc_html( str_repeat( $node['char'], $node['count'] ) );
			}
			$out .= implode( '', $node['openTags'] );
		}
	}

	return $out;
}

/**
 * Convert inline Markdown syntax into escaped safe HTML.
 *
 * Parses inline code, escapes, images, links (with recursively formatted labels),
 * autolinks, emphasis/strong/strikethrough with CommonMark intraword underscore rules,
 * and safely preserves unsupported raw HTML as literal text with a warning.
 *
 * @param string                                 $text          Raw inline Markdown text.
 * @param callable|null                          $link_rewriter Optional callback( string $url, bool $is_image ) => string.
 * @param array<int, array<string, mixed>>|null  $warnings      Optional warning collector (passed by reference).
 * @param bool                                   $allow_links   Whether to parse `[label](url)` links (false inside a link label).
 * @return string
 */
function wp_mem_transfer_markdown_inline( $text, $link_rewriter = null, &$warnings = null, $allow_links = true ) {
	$text         = (string) $text;
	$placeholders = array();
	$len          = strlen( $text );
	$i            = 0;
	$out          = '';

	$add_placeholder = static function ( $html ) use ( &$placeholders ) {
		$key                  = "\x1A" . count( $placeholders ) . "\x1A";
		$placeholders[ $key ] = $html;
		return $key;
	};

	while ( $i < $len ) {
		$ch = $text[ $i ];

		// Backslash escape for ASCII punctuation.
		if ( '\\' === $ch && $i + 1 < $len && false !== strpos( '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~', $text[ $i + 1 ] ) ) {
			$out .= $add_placeholder( esc_html( $text[ $i + 1 ] ) );
			$i   += 2;
			continue;
		}

		// Inline code span (supports multi-backtick fences per CommonMark).
		if ( '`' === $ch ) {
			$ticks = strspn( $text, '`', $i );
			$pos   = $i + $ticks;
			$found = -1;
			while ( $pos < $len ) {
				$next = strpos( $text, '`', $pos );
				if ( false === $next ) {
					break;
				}
				$close_ticks = strspn( $text, '`', $next );
				if ( $close_ticks === $ticks ) {
					$found = $next;
					break;
				}
				$pos = $next + $close_ticks;
			}
			if ( $found >= 0 ) {
				$code = substr( $text, $i + $ticks, $found - ( $i + $ticks ) );
				if ( strlen( $code ) >= 2 && ' ' === $code[0] && ' ' === $code[ strlen( $code ) - 1 ] && '' !== trim( $code, ' ' ) ) {
					$code = substr( $code, 1, -1 );
				}
				$out .= $add_placeholder( '<code>' . esc_html( $code ) . '</code>' );
				$i    = $found + $ticks;
				continue;
			}
			$out .= str_repeat( '`', $ticks );
			$i   += $ticks;
			continue;
		}

		// Markdown image: ![alt](url).
		if ( '!' === $ch && $i + 1 < $len && '[' === $text[ $i + 1 ] ) {
			$parsed = wp_mem_transfer_md_parse_link_at( $text, $i + 1 );
			if ( null !== $parsed ) {
				$alt = $parsed['label'];
				$url = $parsed['url'];
				if ( is_callable( $link_rewriter ) ) {
					$url = (string) call_user_func( $link_rewriter, $url, true );
				}
				$safe_url = wp_mem_transfer_sanitize_link_url( $url, false );
				if ( '' !== $safe_url ) {
					$out .= $add_placeholder( '<img src="' . esc_attr( $safe_url ) . '" alt="' . esc_attr( $alt ) . '" />' );
				} else {
					if ( is_array( $warnings ) ) {
						wp_mem_transfer_push_warning(
							$warnings,
							'unsafe_url',
							__( 'Removed an unsupported image URL while keeping its text.', 'wp-mem' )
						);
					}
					$out .= $add_placeholder( esc_html( '' !== $alt ? $alt : substr( $text, $i, $parsed['end'] - $i ) ) );
				}
				$i = $parsed['end'];
				continue;
			}
		}

		// Markdown link: [label](url) with inline formatting preserved inside label.
		if ( $allow_links && '[' === $ch ) {
			$parsed = wp_mem_transfer_md_parse_link_at( $text, $i );
			if ( null !== $parsed && '' !== $parsed['label'] ) {
				$url = $parsed['url'];
				if ( is_callable( $link_rewriter ) ) {
					$url = (string) call_user_func( $link_rewriter, $url, false );
				}
				$safe_url        = wp_mem_transfer_sanitize_link_url( $url );
				$formatted_label = wp_mem_transfer_markdown_inline( $parsed['label'], $link_rewriter, $warnings, false );
				if ( '' !== $safe_url ) {
					$out .= $add_placeholder( '<a href="' . esc_attr( $safe_url ) . '">' . $formatted_label . '</a>' );
				} else {
					if ( is_array( $warnings ) ) {
						wp_mem_transfer_push_warning(
							$warnings,
							'unsafe_url',
							__( 'Removed an unsupported link URL while keeping its text.', 'wp-mem' )
						);
					}
					$out .= $add_placeholder( $formatted_label );
				}
				$i = $parsed['end'];
				continue;
			}
		}

		// Inline autolinks, `<br>` breaks, and unsupported raw HTML tags.
		if ( '<' === $ch ) {
			$slice = substr( $text, $i );
			if ( preg_match( '/^<((?:https?:\/\/|mailto:)[^\s<>]+)>/i', $slice, $m ) ) {
				$safe_url = wp_mem_transfer_sanitize_link_url( $m[1] );
				if ( '' !== $safe_url ) {
					$out .= $add_placeholder( '<a href="' . esc_attr( $safe_url ) . '">' . esc_html( $m[1] ) . '</a>' );
					$i   += strlen( $m[0] );
					continue;
				}
			}
			if ( preg_match( '/^<br\s*\/?>/i', $slice, $m ) ) {
				$out .= $add_placeholder( '<br />' );
				$i   += strlen( $m[0] );
				continue;
			}
			if ( preg_match( '/^<(?:\/?[a-zA-Z][a-zA-Z0-9-]*(?:\s+[^<>]*)?\/?>|!--[\s\S]*?-->)/', $slice, $m ) ) {
				if ( is_array( $warnings ) ) {
					wp_mem_transfer_push_warning(
						$warnings,
						'unsupported_markdown',
						__( 'Preserved raw HTML as literal text.', 'wp-mem' )
					);
				}
				$out .= $add_placeholder( esc_html( $m[0] ) );
				$i   += strlen( $m[0] );
				continue;
			}
		}

		$out .= $ch;
		$i++;
	}

	return wp_mem_transfer_md_apply_emphasis( $out, $placeholders );
}

/**
 * Extract document title from first H1 heading or fallback filename.
 *
 * @param string $markdown Markdown text.
 * @param string $filename Fallback filename.
 * @return string
 */
function wp_mem_transfer_extract_md_title( $markdown, $filename ) {
	$lines = preg_split( '/\r\n|\r|\n/', (string) $markdown );
	foreach ( $lines as $line ) {
		$trimmed = trim( $line );
		if ( '' === $trimmed ) {
			continue;
		}
		if ( preg_match( '/^#\s+(.+?)(?:\s+#+)?\s*$/', $trimmed, $m ) ) {
			$rendered = wp_mem_transfer_markdown_inline( $m[1] );
			$plain    = html_entity_decode( wp_strip_all_tags( $rendered ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$title    = trim( wp_mem_transfer_sanitize_literal_text( $plain, false ) );
			if ( '' !== $title ) {
				return $title;
			}
		}
		break;
	}

	return wp_mem_transfer_clean_title( $filename );
}

/**
 * Strip the leading H1 line used as the imported page title so the workspace
 * reader does not render the page title twice. Later H1 headings stay intact.
 *
 * @param string $markdown Markdown text.
 * @return string
 */
function wp_mem_transfer_strip_leading_md_title( $markdown ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $markdown );
	$lines      = explode( "\n", $normalized );
	$total      = count( $lines );

	for ( $i = 0; $i < $total; $i++ ) {
		$trimmed = trim( $lines[ $i ] );
		if ( '' === $trimmed ) {
			continue;
		}
		if ( preg_match( '/^#\s+(.+?)(?:\s+#+)?\s*$/', $trimmed, $m ) ) {
			// Keep an H1 that contains a Markdown link or image so references are never lost.
			if ( 1 === preg_match( '/!?\[[^\]]*\]\([^)]+\)/', $m[1] ) ) {
				return $markdown;
			}
			$rendered = wp_mem_transfer_markdown_inline( $m[1] );
			$plain    = html_entity_decode( wp_strip_all_tags( $rendered ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$title    = trim( wp_mem_transfer_sanitize_literal_text( $plain, false ) );
			if ( '' !== $title ) {
				array_splice( $lines, $i, 1 );
				while ( $i < count( $lines ) && '' === trim( $lines[ $i ] ) ) {
					array_splice( $lines, $i, 1 );
				}
				return implode( "\n", $lines );
			}
		}
		break;
	}

	return $markdown;
}

/**
 * Parse a Notion database row Markdown file into its leading CSV property lines
 * and remaining body Markdown (after removing the leading title H1 and property block).
 *
 * @param string   $markdown    Raw row Markdown.
 * @param string[] $csv_columns CSV column headers of the parent database.
 * @return array{properties:array<string,string>,body:string,matchedPropertyCount:int}
 */
function wp_mem_transfer_parse_notion_row_markdown( $markdown, $csv_columns ) {
	$body_after_title = wp_mem_transfer_strip_leading_md_title( $markdown );
	$normalized       = str_replace( array( "\r\n", "\r" ), "\n", $body_after_title );
	$lines            = explode( "\n", $normalized );
	$total            = count( $lines );

	$col_lookup = array();
	foreach ( $csv_columns as $col ) {
		$key = wp_mem_transfer_normalize_match_title( (string) $col );
		if ( '' !== $key ) {
			$col_lookup[ $key ] = (string) $col;
		}
	}

	$i = 0;
	while ( $i < $total && '' === trim( $lines[ $i ] ) ) {
		$i++;
	}

	$props_start = $i;
	$properties  = array();
	$all_matched = true;
	$seen_lines  = 0;

	while ( $i < $total && '' !== trim( $lines[ $i ] ) ) {
		$seen_lines++;
		if ( preg_match( '/^([^:\n]+):\s*(.*)$/', $lines[ $i ], $m ) ) {
			$key_norm = wp_mem_transfer_normalize_match_title( $m[1] );
			if ( isset( $col_lookup[ $key_norm ] ) ) {
				$properties[ $col_lookup[ $key_norm ] ] = trim( $m[2] );
				$i++;
				continue;
			}
		}
		$all_matched = false;
		break;
	}

	if ( $seen_lines > 0 && $all_matched ) {
		while ( $i < $total && '' === trim( $lines[ $i ] ) ) {
			$i++;
		}
		return array(
			'properties'           => $properties,
			'body'                 => trim( implode( "\n", array_slice( $lines, $i ) ) ),
			'matchedPropertyCount' => count( $properties ),
		);
	}

	return array(
		'properties'           => array(),
		'body'                 => trim( implode( "\n", array_slice( $lines, $props_start ) ) ),
		'matchedPropertyCount' => 0,
	);
}

/**
 * Extract Markdown link and image target URLs while ignoring fenced code blocks
 * and inline code spans, matching wp_mem_transfer_markdown_to_blocks().
 *
 * @param string $markdown    Markdown text.
 * @param bool   $allow_links Whether to extract `[label](url)` links (false inside link labels).
 * @return string[]
 */
function wp_mem_transfer_extract_markdown_targets( $markdown, $allow_links = true ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $markdown );
	$lines      = explode( "\n", $normalized );
	$total      = count( $lines );
	$targets    = array();
	$i          = 0;

	while ( $i < $total ) {
		$trimmed = trim( $lines[ $i ] );
		if ( $allow_links && preg_match( '/^```/', $trimmed ) ) {
			$i++;
			while ( $i < $total && ! preg_match( '/^```\s*$/', trim( $lines[ $i ] ) ) ) {
				$i++;
			}
			if ( $i < $total ) {
				$i++;
			}
			continue;
		}

		$line = $lines[ $i ];
		$len  = strlen( $line );
		$pos  = 0;
		while ( $pos < $len ) {
			$ch = $line[ $pos ];
			if ( '\\' === $ch && $pos + 1 < $len ) {
				$pos += 2;
				continue;
			}
			if ( '`' === $ch ) {
				$ticks = strspn( $line, '`', $pos );
				$scan  = $pos + $ticks;
				$found = -1;
				while ( $scan < $len ) {
					$next = strpos( $line, '`', $scan );
					if ( false === $next ) {
						break;
					}
					$close_ticks = strspn( $line, '`', $next );
					if ( $close_ticks === $ticks ) {
						$found = $next;
						break;
					}
					$scan = $next + $close_ticks;
				}
				$pos = ( $found >= 0 ) ? ( $found + $ticks ) : ( $pos + $ticks );
				continue;
			}

			$is_image = ( '!' === $ch && $pos + 1 < $len && '[' === $line[ $pos + 1 ] );
			if ( $is_image || ( $allow_links && '[' === $ch ) ) {
				$bracket = $is_image ? $pos + 1 : $pos;
				$parsed  = wp_mem_transfer_md_parse_link_at( $line, $bracket );
				if ( null !== $parsed && ( $is_image || '' !== $parsed['label'] ) ) {
					$targets[] = $parsed['url'];
					if ( ! $is_image && false !== strpos( $parsed['label'], '![' ) ) {
						foreach ( wp_mem_transfer_extract_markdown_targets( $parsed['label'], false ) as $nested_target ) {
							$targets[] = $nested_target;
						}
					}
					$pos = $parsed['end'];
					continue;
				}
			}

			$pos++;
		}
		$i++;
	}

	return $targets;
}

/**
 * Compute visual indentation width of leading spaces/tabs (tab = 4 columns).
 *
 * @param string $ws Leading whitespace string.
 * @return int
 */
function wp_mem_transfer_md_indent_width( $ws ) {
	$width = 0;
	$len   = strlen( $ws );
	for ( $i = 0; $i < $len; $i++ ) {
		if ( "\t" === $ws[ $i ] ) {
			$width += 4 - ( $width % 4 );
		} else {
			$width++;
		}
	}
	return $width;
}

/**
 * Split a Markdown pipe table row into trimmed cell strings, respecting escaped pipes `\|`
 * and inline code spans `` `...` ``.
 *
 * @param string $line Raw Markdown line.
 * @return string[]
 */
function wp_mem_transfer_md_split_table_row( $line ) {
	$trimmed = trim( (string) $line );
	if ( '' === $trimmed ) {
		return array();
	}

	// Strip optional leading unescaped pipe.
	if ( '|' === $trimmed[0] ) {
		$trimmed = substr( $trimmed, 1 );
	}
	// Strip optional trailing unescaped pipe.
	$tlen = strlen( $trimmed );
	if ( $tlen > 0 && '|' === $trimmed[ $tlen - 1 ] ) {
		$bs = 0;
		for ( $k = $tlen - 2; $k >= 0 && '\\' === $trimmed[ $k ]; $k-- ) {
			$bs++;
		}
		if ( 0 === $bs % 2 ) {
			$trimmed = substr( $trimmed, 0, -1 );
		}
	}

	$cells = array();
	$cur   = '';
	$len   = strlen( $trimmed );
	$i     = 0;

	while ( $i < $len ) {
		$ch = $trimmed[ $i ];
		if ( '\\' === $ch && $i + 1 < $len && '|' === $trimmed[ $i + 1 ] ) {
			$cur .= '|';
			$i   += 2;
			continue;
		}
		if ( '`' === $ch ) {
			$ticks = strspn( $trimmed, '`', $i );
			$pos   = $i + $ticks;
			$found = -1;
			while ( $pos < $len ) {
				$next = strpos( $trimmed, '`', $pos );
				if ( false === $next ) {
					break;
				}
				$ct = strspn( $trimmed, '`', $next );
				if ( $ct === $ticks ) {
					$found = $next;
					break;
				}
				$pos = $next + $ct;
			}
			if ( $found >= 0 ) {
				$span = substr( $trimmed, $i, $found + $ticks - $i );
				$cur .= str_replace( '\\|', '|', $span );
				$i    = $found + $ticks;
				continue;
			}
		}
		if ( '|' === $ch ) {
			$cells[] = trim( $cur );
			$cur     = '';
			$i++;
			continue;
		}
		$cur .= $ch;
		$i++;
	}

	$cells[] = trim( $cur );
	return $cells;
}

/**
 * Parse a GFM pipe table delimiter row (e.g. `| --- | :---: | ---: |`).
 * Returns column alignments (`''`, `'left'`, `'center'`, `'right'`) or null if not a delimiter row.
 *
 * @param string $line Raw Markdown line.
 * @return string[]|null
 */
function wp_mem_transfer_md_parse_table_alignments( $line ) {
	$trimmed = trim( (string) $line );
	if ( '' === $trimmed || false === strpos( $trimmed, '|' ) ) {
		return null;
	}
	$cells = wp_mem_transfer_md_split_table_row( $trimmed );
	if ( empty( $cells ) ) {
		return null;
	}

	$alignments = array();
	foreach ( $cells as $cell ) {
		if ( 1 !== preg_match( '/^(:?)-+(:?)$/', $cell, $m ) ) {
			return null;
		}
		$left  = ':' === $m[1];
		$right = ':' === $m[2];
		if ( $left && $right ) {
			$alignments[] = 'center';
		} elseif ( $right ) {
			$alignments[] = 'right';
		} elseif ( $left ) {
			$alignments[] = 'left';
		} else {
			$alignments[] = '';
		}
	}

	return $alignments;
}

/**
 * Check whether line `$i` opens a GFM pipe table (header row followed by delimiter row).
 *
 * @param string[] $lines All Markdown lines.
 * @param int      $i     Current line index.
 * @param int      $total Total line count.
 * @return array{headers:string[],alignments:string[]}|null
 */
function wp_mem_transfer_md_match_table_start( array $lines, $i, $total ) {
	if ( $i + 1 >= $total ) {
		return null;
	}
	$header_line = trim( $lines[ $i ] );
	if ( '' === $header_line || false === strpos( $header_line, '|' ) ) {
		return null;
	}
	$alignments = wp_mem_transfer_md_parse_table_alignments( $lines[ $i + 1 ] );
	if ( null === $alignments ) {
		return null;
	}
	$headers = wp_mem_transfer_md_split_table_row( $header_line );
	if ( count( $headers ) !== count( $alignments ) ) {
		return null;
	}
	return array(
		'headers'    => $headers,
		'alignments' => $alignments,
	);
}

/**
 * Match a Markdown task-list line (`- [ ] ...`, `* [x] ...`, or bare #8 shortcut `[ ] ...`).
 *
 * @param string $line Raw Markdown line.
 * @return array{indent:int,checked:bool,text:string}|null
 */
function wp_mem_transfer_md_match_task_line( $line ) {
	if ( preg_match( '/^([ \t]*)[-*+]\s+\[([ xX])\](?:\s+(.*))?$/', $line, $m ) ) {
		return array(
			'indent'  => wp_mem_transfer_md_indent_width( $m[1] ),
			'checked' => 'x' === strtolower( $m[2] ),
			'text'    => isset( $m[3] ) ? $m[3] : '',
		);
	}
	if ( preg_match( '/^([ \t]*)\[([ xX])\]\s+(.+)$/', $line, $m ) ) {
		return array(
			'indent'  => wp_mem_transfer_md_indent_width( $m[1] ),
			'checked' => 'x' === strtolower( $m[2] ),
			'text'    => $m[3],
		);
	}
	return null;
}

/**
 * Match a regular unordered or ordered Markdown list item (excluding task items).
 *
 * @param string $line Raw Markdown line.
 * @return array{indent:int,ordered:bool,start:int,text:string}|null
 */
function wp_mem_transfer_md_match_list_line( $line ) {
	if ( null !== wp_mem_transfer_md_match_task_line( $line ) ) {
		return null;
	}
	if ( preg_match( '/^([ \t]*)[-*+]\s+(.+)$/', $line, $m ) ) {
		return array(
			'indent'  => wp_mem_transfer_md_indent_width( $m[1] ),
			'ordered' => false,
			'start'   => 1,
			'text'    => $m[2],
		);
	}
	if ( preg_match( '/^([ \t]*)(\d+)[.)]\s+(.+)$/', $line, $m ) ) {
		return array(
			'indent'  => wp_mem_transfer_md_indent_width( $m[1] ),
			'ordered' => true,
			'start'   => max( 1, (int) $m[2] ),
			'text'    => $m[3],
		);
	}
	return null;
}

/**
 * Check whether a line opens an unsupported raw HTML block (not an autolink).
 *
 * @param string $trimmed Trimmed line.
 * @return bool
 */
function wp_mem_transfer_md_is_raw_html_block( $trimmed ) {
	if ( '' === $trimmed || '<' !== $trimmed[0] ) {
		return false;
	}
	if ( 1 === preg_match( '/^<(?:https?:\/\/|mailto:)[^\s<>]+>/i', $trimmed ) ) {
		return false;
	}
	return 1 === preg_match( '/^<(?:!--|\/?(?:script|style|iframe|object|embed|form|div|section|article|aside|header|footer|nav|main|table|thead|tbody|tfoot|tr|td|th|details|summary|figure|figcaption|svg|math|video|audio|canvas|template|noscript|hr|br|p|pre|blockquote|ul|ol|li|h[1-6])\b)/i', $trimmed );
}

/**
 * Check whether line `$i` starts a non-paragraph structural Markdown block.
 *
 * @param string[] $lines All Markdown lines.
 * @param int      $i     Current line index.
 * @param int      $total Total line count.
 * @return bool
 */
function wp_mem_transfer_md_is_block_opener( array $lines, $i, $total ) {
	$line    = $lines[ $i ];
	$trimmed = trim( $line );
	if ( '' === $trimmed ) {
		return true;
	}
	if (
		1 === preg_match( '/^ {0,3}(?:`{3,}|~{3,})/', $line ) ||
		'$$' === $trimmed ||
		1 === preg_match( '/^ {0,3}\[\^[^\]]+\]:/', $line ) ||
		1 === preg_match( '/^ {0,3}#{1,6}\s+/', $line ) ||
		1 === preg_match( '/^ {0,3}(?:(?:\*\s*){3,}|(?:-\s*){3,}|(?:_\s*){3,})$/', $line ) ||
		1 === preg_match( '/^ {0,3}>\s?/', $line ) ||
		wp_mem_transfer_md_is_raw_html_block( $trimmed ) ||
		null !== wp_mem_transfer_md_match_task_line( $line ) ||
		null !== wp_mem_transfer_md_match_list_line( $line ) ||
		null !== wp_mem_transfer_md_match_table_start( $lines, $i, $total )
	) {
		return true;
	}
	return false;
}

/**
 * Recursively convert an internal list tree node into a Gutenberg `core/list` + `core/list-item` block array.
 *
 * @param array{ordered:bool,start:int,items:array} $list_node Internal list tree node.
 * @return array<string, mixed>
 */
function wp_mem_transfer_md_build_list_block( array $list_node ) {
	$ordered = ! empty( $list_node['ordered'] );
	$start   = isset( $list_node['start'] ) ? (int) $list_node['start'] : 1;
	$attrs   = array();
	if ( $ordered ) {
		$attrs['ordered'] = true;
		if ( $start > 1 ) {
			$attrs['start'] = $start;
		}
	}

	$tag          = $ordered ? 'ol' : 'ul';
	$start_attr   = ( $ordered && $start > 1 ) ? ' start="' . $start . '"' : '';
	$open         = '<' . $tag . $start_attr . ' class="wp-block-list">';
	$close        = '</' . $tag . '>';
	$inner_blocks = array();
	$inner_content = array( $open );

	foreach ( $list_node['items'] as $item ) {
		$item_html     = wp_kses_post( (string) ( $item['html'] ?? '' ) );
		$child_blocks  = array();
		$child_lists   = isset( $item['children'] ) && is_array( $item['children'] ) ? $item['children'] : array();
		foreach ( $child_lists as $child_list ) {
			$child_blocks[] = wp_mem_transfer_md_build_list_block( $child_list );
		}

		if ( empty( $child_blocks ) ) {
			$li_content = array( '<li>' . $item_html . '</li>' );
		} else {
			$li_content = array_merge(
				array( '<li>' . $item_html ),
				array_fill( 0, count( $child_blocks ), null ),
				array( '</li>' )
			);
		}

		$inner_blocks[]  = array(
			'blockName'    => 'core/list-item',
			'attrs'        => array(),
			'innerBlocks'  => $child_blocks,
			'innerHTML'    => '<li>' . $item_html . '</li>',
			'innerContent' => $li_content,
		);
		$inner_content[] = null;
	}

	$inner_content[] = $close;

	return array(
		'blockName'    => 'core/list',
		'attrs'        => $attrs,
		'innerBlocks'  => $inner_blocks,
		'innerHTML'    => $open . $close,
		'innerContent' => $inner_content,
	);
}

/**
 * Build a Gutenberg `core/table` block array from parsed Markdown table rows.
 *
 * @param string[]   $headers    Formatted inline HTML header cells.
 * @param string[][] $body_rows  Formatted inline HTML body rows.
 * @param string[]   $alignments Column alignments (`''`, `'left'`, `'center'`, `'right'`).
 * @return array<string, mixed>
 */
function wp_mem_transfer_md_build_table_block( array $headers, array $body_rows, array $alignments ) {
	$cell_attrs = static function ( $col_idx ) use ( $alignments ) {
		$align = $alignments[ $col_idx ] ?? '';
		if ( in_array( $align, array( 'left', 'center', 'right' ), true ) ) {
			return ' class="has-text-align-' . $align . '" data-align="' . $align . '"';
		}
		return '';
	};

	$thead_cells = '';
	foreach ( $headers as $col_idx => $cell_html ) {
		$thead_cells .= '<th' . $cell_attrs( $col_idx ) . '>' . wp_kses_post( $cell_html ) . '</th>';
	}
	$thead = '<thead><tr>' . $thead_cells . '</tr></thead>';

	$tbody_rows = '';
	foreach ( $body_rows as $row ) {
		$td_cells = '';
		foreach ( $row as $col_idx => $cell_html ) {
			$td_cells .= '<td' . $cell_attrs( $col_idx ) . '>' . wp_kses_post( $cell_html ) . '</td>';
		}
		$tbody_rows .= '<tr>' . $td_cells . '</tr>';
	}
	$tbody = '' !== $tbody_rows ? '<tbody>' . $tbody_rows . '</tbody>' : '<tbody></tbody>';

	$html = '<figure class="wp-block-table"><table class="has-fixed-layout">' . $thead . $tbody . '</table></figure>';

	return array(
		'blockName'    => 'core/table',
		'attrs'        => array(),
		'innerBlocks'  => array(),
		'innerHTML'    => $html,
		'innerContent' => array( $html ),
	);
}

/**
 * Build a `wp-mem/checklist` dynamic block array compatible with #5 and #8.
 *
 * @param array<int, array{text:string,checked:bool}> $items Checklist items (text already safe inline HTML).
 * @return array<string, mixed>
 */
function wp_mem_transfer_md_build_checklist_block( array $items ) {
	$normalized = array();
	foreach ( array_values( $items ) as $idx => $item ) {
		$normalized[] = array(
			'id'      => 't' . ( $idx + 1 ),
			'text'    => wp_mem_transfer_sanitize_checklist_inline( (string) ( $item['text'] ?? '' ) ),
			'checked' => ! empty( $item['checked'] ),
		);
	}
	if ( empty( $normalized ) ) {
		$normalized[] = array(
			'id'      => 't1',
			'text'    => '',
			'checked' => false,
		);
	}

	return array(
		'blockName'    => 'wp-mem/checklist',
		'attrs'        => array( 'items' => $normalized ),
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);
}

/**
 * Convert Markdown into sanitized WordPress Gutenberg block markup using core block serialization.
 *
 * Parses structural blocks (fenced code, headings, separators, images, GFM tables, quotes,
 * checklists compatible with #8, nested lists, paragraphs) separately from inline formatting,
 * keeps intraword underscores literal, and preserves unsupported constructs safely with warnings.
 *
 * @param string        $markdown      Markdown source.
 * @param callable|null $link_rewriter Optional URL rewriter callback.
 * @return array{blocks:string,blockCount:int,warnings:array<int,array<string,mixed>>}
 */
function wp_mem_transfer_markdown_to_blocks( $markdown, $link_rewriter = null ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $markdown );
	$lines      = explode( "\n", $normalized );
	$total      = count( $lines );
	$blocks     = array();
	$warnings   = array();
	$i          = 0;

	while ( $i < $total ) {
		$line    = $lines[ $i ];
		$trimmed = trim( $line );

		if ( '' === $trimmed ) {
			$i++;
			continue;
		}

		// Fenced code block (``` or ~~~).
		if ( preg_match( '/^ {0,3}(`{3,}|~{3,})\s*(.*)$/', $line, $fm ) ) {
			$fence_char = $fm[1][0];
			$fence_len  = strlen( $fm[1] );
			$code_lines = array();
			$i++;
			while ( $i < $total ) {
				if ( preg_match( '/^ {0,3}(' . preg_quote( $fence_char, '/' ) . '{' . $fence_len . ',})\s*$/', $lines[ $i ] ) ) {
					$i++;
					break;
				}
				$code_lines[] = $lines[ $i ];
				$i++;
			}
			$code_text = htmlspecialchars( implode( "\n", $code_lines ), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			$html      = '<pre class="wp-block-code"><code>' . $code_text . '</code></pre>';
			$blocks[]  = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/code',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
			continue;
		}

		// Unsupported display math block ($$ ... $$): preserve safely as literal text with a warning.
		if ( '$$' === $trimmed ) {
			$math_lines = array( $lines[ $i ] );
			$i++;
			while ( $i < $total ) {
				$math_lines[] = $lines[ $i ];
				if ( '$$' === trim( $lines[ $i ] ) ) {
					$i++;
					break;
				}
				$i++;
			}
			wp_mem_transfer_push_warning(
				$warnings,
				'unsupported_markdown',
				__( 'Preserved display math block as literal text.', 'wp-mem' )
			);
			$escaped  = array_map( 'esc_html', $math_lines );
			$html     = '<p>' . implode( '<br />', $escaped ) . '</p>';
			$blocks[] = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
			continue;
		}

		// Unsupported footnote definition ([^id]: ...): preserve safely as paragraph text with a warning.
		if ( preg_match( '/^ {0,3}\[\^([^\]]+)\]:\s*(.*)$/', $line, $fn ) ) {
			wp_mem_transfer_push_warning(
				$warnings,
				'unsupported_markdown',
				__( 'Preserved footnote definition as paragraph text.', 'wp-mem' )
			);
			$body_html = wp_kses_post( wp_mem_transfer_markdown_inline( $fn[2], $link_rewriter, $warnings ) );
			$html      = '<p>[' . esc_html( '^' . $fn[1] ) . ']: ' . $body_html . '</p>';
			$blocks[]  = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
			$i++;
			continue;
		}

		// Unsupported raw HTML block: preserve safely as escaped literal text with a warning.
		if ( wp_mem_transfer_md_is_raw_html_block( $trimmed ) ) {
			$raw_lines = array();
			while ( $i < $total && '' !== trim( $lines[ $i ] ) ) {
				$raw_lines[] = $lines[ $i ];
				$i++;
			}
			wp_mem_transfer_push_warning(
				$warnings,
				'unsupported_markdown',
				__( 'Preserved raw HTML as literal text.', 'wp-mem' )
			);
			$escaped  = array_map( 'esc_html', $raw_lines );
			$html     = '<p>' . implode( '<br />', $escaped ) . '</p>';
			$blocks[] = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
			continue;
		}

		// Heading (# through ######).
		if ( preg_match( '/^ {0,3}(#{1,6})\s+(.+?)(?:\s+#+)?\s*$/', $line, $m ) ) {
			$level    = strlen( $m[1] );
			$inner    = wp_kses_post( wp_mem_transfer_markdown_inline( $m[2], $link_rewriter, $warnings ) );
			$attrs    = ( 2 === $level ) ? array() : array( 'level' => $level );
			$html     = '<h' . $level . ' class="wp-block-heading">' . $inner . '</h' . $level . '>';
			$blocks[] = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/heading',
					'attrs'        => $attrs,
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
			$i++;
			continue;
		}

		// Horizontal rule.
		if ( preg_match( '/^ {0,3}(?:(?:\*\s*){3,}|(?:-\s*){3,}|(?:_\s*){3,})$/', $line ) ) {
			$html     = '<hr class="wp-block-separator has-alpha-channel-opacity"/>';
			$blocks[] = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/separator',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
			$i++;
			continue;
		}

		// Standalone image line.
		if ( preg_match( '/^ {0,3}!\[/', $line ) ) {
			$img_start = strpos( $line, '[' );
			$parsed    = false !== $img_start ? wp_mem_transfer_md_parse_link_at( $line, $img_start ) : null;
			if ( null !== $parsed && '' === trim( substr( $line, $parsed['end'] ) ) ) {
				$alt = $parsed['label'];
				$url = $parsed['url'];
				if ( is_callable( $link_rewriter ) ) {
					$url = (string) call_user_func( $link_rewriter, $url, true );
				}
				$safe_url = wp_mem_transfer_sanitize_link_url( $url, false );
				if ( '' !== $safe_url ) {
					$html     = '<figure class="wp-block-image"><img src="' . esc_attr( $safe_url ) . '" alt="' . esc_attr( $alt ) . '"/></figure>';
					$blocks[] = wp_mem_transfer_serialize_block(
						array(
							'blockName'    => 'core/image',
							'attrs'        => array(),
							'innerBlocks'  => array(),
							'innerHTML'    => $html,
							'innerContent' => array( $html ),
						)
					);
				} else {
					wp_mem_transfer_push_warning(
						$warnings,
						'unsafe_url',
						__( 'Removed an unsupported image URL while keeping its text.', 'wp-mem' )
					);
					$html     = '<p>' . esc_html( '' !== $alt ? $alt : $trimmed ) . '</p>';
					$blocks[] = wp_mem_transfer_serialize_block(
						array(
							'blockName'    => 'core/paragraph',
							'attrs'        => array(),
							'innerBlocks'  => array(),
							'innerHTML'    => $html,
							'innerContent' => array( $html ),
						)
					);
				}
				$i++;
				continue;
			}
		}

		// GFM pipe table.
		$table_start = wp_mem_transfer_md_match_table_start( $lines, $i, $total );
		if ( null !== $table_start ) {
			$raw_headers = $table_start['headers'];
			$alignments  = $table_start['alignments'];
			$raw_body    = array();
			$i          += 2;

			while ( $i < $total ) {
				$cur = trim( $lines[ $i ] );
				if ( '' === $cur || false === strpos( $cur, '|' ) ) {
					break;
				}
				if (
					1 === preg_match( '/^ {0,3}(?:`{3,}|~{3,}|#{1,6}\s|>\s?)/', $lines[ $i ] ) ||
					null !== wp_mem_transfer_md_match_task_line( $lines[ $i ] ) ||
					null !== wp_mem_transfer_md_match_list_line( $lines[ $i ] )
				) {
					break;
				}
				$raw_body[] = wp_mem_transfer_md_split_table_row( $lines[ $i ] );
				$i++;
			}

			// Normalize column count across header and body rows without dropping any cell data.
			$col_count = count( $raw_headers );
			foreach ( $raw_body as $row ) {
				if ( count( $row ) > $col_count ) {
					$col_count = count( $row );
				}
			}
			while ( count( $raw_headers ) < $col_count ) {
				$raw_headers[] = '';
			}
			while ( count( $alignments ) < $col_count ) {
				$alignments[] = '';
			}

			$formatted_headers = array();
			foreach ( $raw_headers as $cell ) {
				$formatted_headers[] = wp_mem_transfer_markdown_inline( $cell, $link_rewriter, $warnings );
			}

			$formatted_body = array();
			foreach ( $raw_body as $row ) {
				$padded = array_pad( $row, $col_count, '' );
				$cells  = array();
				foreach ( $padded as $cell ) {
					$cells[] = wp_mem_transfer_markdown_inline( $cell, $link_rewriter, $warnings );
				}
				$formatted_body[] = $cells;
			}

			$blocks[] = wp_mem_transfer_serialize_block(
				wp_mem_transfer_md_build_table_block( $formatted_headers, $formatted_body, $alignments )
			);
			continue;
		}

		// Blockquote (modern Gutenberg core/quote with core/paragraph innerBlocks).
		if ( preg_match( '/^ {0,3}>\s?(.*)$/', $line ) ) {
			$quote_paragraphs = array();
			$current_para     = array();
			while ( $i < $total && preg_match( '/^ {0,3}>\s?(.*)$/', $lines[ $i ], $qm ) ) {
				if ( '' === trim( $qm[1] ) ) {
					if ( ! empty( $current_para ) ) {
						$quote_paragraphs[] = $current_para;
						$current_para       = array();
					}
				} else {
					$current_para[] = wp_kses_post( wp_mem_transfer_markdown_inline( $qm[1], $link_rewriter, $warnings ) );
				}
				$i++;
			}
			if ( ! empty( $current_para ) ) {
				$quote_paragraphs[] = $current_para;
			}
			if ( empty( $quote_paragraphs ) ) {
				$quote_paragraphs[] = array( '' );
			}

			$inner_blocks  = array();
			$inner_content = array( '<blockquote class="wp-block-quote">' );
			foreach ( $quote_paragraphs as $para_lines ) {
				$p_html          = '<p>' . implode( '<br />', $para_lines ) . '</p>';
				$inner_blocks[]  = array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $p_html,
					'innerContent' => array( $p_html ),
				);
				$inner_content[] = null;
			}
			$inner_content[] = '</blockquote>';

			$blocks[] = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/quote',
					'attrs'        => array(),
					'innerBlocks'  => $inner_blocks,
					'innerHTML'    => '<blockquote class="wp-block-quote"></blockquote>',
					'innerContent' => $inner_content,
				)
			);
			continue;
		}

		// Task list / checklist (`- [ ]`, `- [x]`, or bare #8 `[ ]` / `[x]`): produces wp-mem/checklist.
		$first_task = wp_mem_transfer_md_match_task_line( $line );
		if ( null !== $first_task ) {
			$base_indent = $first_task['indent'];
			$task_items  = array();
			$flattened   = false;
			while ( $i < $total ) {
				$task = wp_mem_transfer_md_match_task_line( $lines[ $i ] );
				if ( null === $task ) {
					break;
				}
				if ( $task['indent'] > $base_indent ) {
					$flattened = true;
				}
				$task_items[] = array(
					'text'    => wp_mem_transfer_markdown_inline( $task['text'], $link_rewriter, $warnings ),
					'checked' => $task['checked'],
				);
				$i++;
			}
			if ( $flattened ) {
				wp_mem_transfer_push_warning(
					$warnings,
					'unsupported_markdown',
					__( 'Flattened nested checklist items because checklists are single-level.', 'wp-mem' )
				);
			}
			$blocks[] = wp_mem_transfer_serialize_block(
				wp_mem_transfer_md_build_checklist_block( $task_items )
			);
			continue;
		}

		// Nested unordered or ordered list (Gutenberg core/list + core/list-item hierarchy).
		$first_list = wp_mem_transfer_md_match_list_line( $line );
		if ( null !== $first_list ) {
			$root_indent = $first_list['indent'];
			$root_list   = array(
				'ordered' => $first_list['ordered'],
				'start'   => $first_list['start'],
				'indent'  => $root_indent,
				'items'   => array(
					array(
						'html'     => wp_mem_transfer_markdown_inline( $first_list['text'], $link_rewriter, $warnings ),
						'children' => array(),
					),
				),
			);
			// Stack of references to open list nodes, deepest at the end.
			$stack = array( &$root_list );
			$i++;

			while ( $i < $total ) {
				$cur_line = $lines[ $i ];

				// Peek past blank lines only when the list continues at this or deeper indent.
				if ( '' === trim( $cur_line ) ) {
					$peek = $i + 1;
					while ( $peek < $total && '' === trim( $lines[ $peek ] ) ) {
						$peek++;
					}
					if ( $peek >= $total ) {
						break;
					}
					$next_item = wp_mem_transfer_md_match_list_line( $lines[ $peek ] );
					if (
						null !== $next_item &&
						( $next_item['indent'] > $root_indent || ( $next_item['indent'] === $root_indent && $next_item['ordered'] === $root_list['ordered'] ) )
					) {
						$i = $peek;
						continue;
					}
					break;
				}

				$matched_list = wp_mem_transfer_md_match_list_line( $cur_line );
				if ( null === $matched_list ) {
					// Preserve an indented task item nested inside a regular list rather than dropping it.
					$nested_task = wp_mem_transfer_md_match_task_line( $cur_line );
					if ( null !== $nested_task && $nested_task['indent'] > $root_indent ) {
						wp_mem_transfer_push_warning(
							$warnings,
							'unsupported_markdown',
							__( 'Preserved nested task item inside a list with its checkbox marker.', 'wp-mem' )
						);
						$matched_list = array(
							'indent'  => $nested_task['indent'],
							'ordered' => false,
							'start'   => 1,
							'text'    => '[' . ( $nested_task['checked'] ? 'x' : ' ' ) . '] ' . $nested_task['text'],
						);
					} else {
						break;
					}
				}

				$item_indent  = $matched_list['indent'];
				$item_ordered = $matched_list['ordered'];
				$item_html    = wp_mem_transfer_markdown_inline( $matched_list['text'], $link_rewriter, $warnings );

				// Pop deeper levels when indentation decreases.
				while ( count( $stack ) > 1 && $item_indent < $stack[ count( $stack ) - 1 ]['indent'] ) {
					array_pop( $stack );
				}

				$top_idx = count( $stack ) - 1;
				if ( $item_indent > $stack[ $top_idx ]['indent'] ) {
					// Attach a new nested list to the most recent item of the current list.
					$last_item_idx = count( $stack[ $top_idx ]['items'] ) - 1;
					$new_sublist   = array(
						'ordered' => $item_ordered,
						'start'   => $matched_list['start'],
						'indent'  => $item_indent,
						'items'   => array(
							array(
								'html'     => $item_html,
								'children' => array(),
							),
						),
					);
					$stack[ $top_idx ]['items'][ $last_item_idx ]['children'][] = $new_sublist;
					$child_idx = count( $stack[ $top_idx ]['items'][ $last_item_idx ]['children'] ) - 1;
					$stack[]   = &$stack[ $top_idx ]['items'][ $last_item_idx ]['children'][ $child_idx ];
				} elseif ( $item_ordered !== $stack[ $top_idx ]['ordered'] ) {
					// Different list type at the same indentation level.
					if ( 0 === $top_idx ) {
						// Top-level switch (e.g. bullet -> numbered): end this list block so next loop starts a new one.
						break;
					}
					// Nested level switch under the same parent item: start a sibling child list.
					array_pop( $stack );
					$parent_idx    = count( $stack ) - 1;
					$last_item_idx = count( $stack[ $parent_idx ]['items'] ) - 1;
					$new_sublist   = array(
						'ordered' => $item_ordered,
						'start'   => $matched_list['start'],
						'indent'  => $item_indent,
						'items'   => array(
							array(
								'html'     => $item_html,
								'children' => array(),
							),
						),
					);
					$stack[ $parent_idx ]['items'][ $last_item_idx ]['children'][] = $new_sublist;
					$child_idx = count( $stack[ $parent_idx ]['items'][ $last_item_idx ]['children'] ) - 1;
					$stack[]   = &$stack[ $parent_idx ]['items'][ $last_item_idx ]['children'][ $child_idx ];
				} else {
					$stack[ $top_idx ]['items'][] = array(
						'html'     => $item_html,
						'children' => array(),
					);
				}

				$i++;
			}

			unset( $stack );
			$blocks[] = wp_mem_transfer_serialize_block(
				wp_mem_transfer_md_build_list_block( $root_list )
			);
			continue;
		}

		// Paragraph: accumulate until blank line or structural block boundary.
		$para_lines = array();
		while ( $i < $total ) {
			if ( ! empty( $para_lines ) && wp_mem_transfer_md_is_block_opener( $lines, $i, $total ) ) {
				break;
			}
			$para_lines[] = wp_kses_post( wp_mem_transfer_markdown_inline( $lines[ $i ], $link_rewriter, $warnings ) );
			$i++;
		}
		if ( ! empty( $para_lines ) ) {
			$html     = '<p>' . implode( '<br />', $para_lines ) . '</p>';
			$blocks[] = wp_mem_transfer_serialize_block(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			);
		}
	}

	return array(
		'blocks'     => implode( "\n\n", $blocks ),
		'blockCount' => count( $blocks ),
		'warnings'   => $warnings,
	);
}

/**
 * Convert plain text into paragraph blocks, preserving literal punctuation and special characters.
 *
 * @param string $text Plain text content.
 * @return array{blocks:string,blockCount:int,warnings:array<int,array<string,mixed>>}
 */
function wp_mem_transfer_plaintext_to_blocks( $text ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
	$chunks     = preg_split( '/\n[ \t]*\n+/', trim( $normalized ) );
	$blocks     = array();

	foreach ( $chunks as $chunk ) {
		$chunk = trim( $chunk, "\n" );
		if ( '' === $chunk ) {
			continue;
		}
		$lines    = explode( "\n", $chunk );
		$escaped  = array_map( 'esc_html', $lines );
		$html     = '<p>' . implode( '<br />', $escaped ) . '</p>';
		$blocks[] = wp_mem_transfer_serialize_block(
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => $html,
				'innerContent' => array( $html ),
			)
		);
	}

	return array(
		'blocks'     => implode( "\n\n", $blocks ),
		'blockCount' => count( $blocks ),
		'warnings'   => array(),
	);
}

/**
 * RFC 4180 CSV parser preserving quoted commas, embedded newlines, escaped quotes, and empty cells.
 *
 * @param string $content UTF-8 CSV content.
 * @return array|WP_Error
 */
function wp_mem_transfer_parse_csv( $content ) {
	$len   = strlen( $content );
	$rows  = array();
	$row   = array();
	$field = '';
	$in_q  = false;
	$i     = 0;

	while ( $i < $len ) {
		$ch = $content[ $i ];

		if ( $in_q ) {
			if ( '"' === $ch ) {
				if ( $i + 1 < $len && '"' === $content[ $i + 1 ] ) {
					$field .= '"';
					$i     += 2;
					continue;
				}
				$in_q = false;
				$i++;
				continue;
			}
			$field .= $ch;
			$i++;
			continue;
		}

		if ( '"' === $ch && '' === $field ) {
			$in_q = true;
			$i++;
			continue;
		}

		if ( ',' === $ch ) {
			$row[] = $field;
			$field = '';
			if ( count( $row ) > WP_MEM_TRANSFER_MAX_CSV_COLS ) {
				return new WP_Error( 'wp_mem_csv_too_wide', __( 'CSV exceeds the maximum supported column count.', 'wp-mem' ), array( 'status' => 400 ) );
			}
			$i++;
			continue;
		}

		if ( "\r" === $ch || "\n" === $ch ) {
			$row[]  = $field;
			$field  = '';
			$rows[] = $row;
			$row    = array();

			if ( count( $rows ) > WP_MEM_TRANSFER_MAX_CSV_ROWS + 1 ) {
				return new WP_Error( 'wp_mem_csv_too_tall', __( 'CSV exceeds the maximum supported row count.', 'wp-mem' ), array( 'status' => 400 ) );
			}

			if ( "\r" === $ch && $i + 1 < $len && "\n" === $content[ $i + 1 ] ) {
				$i += 2;
			} else {
				$i++;
			}
			continue;
		}

		$field .= $ch;
		$i++;
	}

	if ( $in_q ) {
		return new WP_Error( 'wp_mem_csv_unclosed_quote', __( 'CSV contains an unclosed quoted field.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( '' !== $field || ! empty( $row ) ) {
		$row[]  = $field;
		$rows[] = $row;
	}

	// Remove trailing completely empty line if present.
	while ( ! empty( $rows ) ) {
		$last = end( $rows );
		if ( 1 === count( $last ) && '' === $last[0] ) {
			array_pop( $rows );
		} else {
			break;
		}
	}

	if ( empty( $rows ) ) {
		return new WP_Error( 'wp_mem_csv_empty', __( 'CSV file has no header row.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$raw_headers = array_shift( $rows );
	$headers     = array();
	$seen        = array();
	foreach ( $raw_headers as $idx => $h ) {
		$name = trim( wp_mem_transfer_sanitize_literal_text( $h, false ) );
		if ( '' === $name ) {
			$name = 'Column ' . ( $idx + 1 );
		}
		$base   = $name;
		$suffix = 2;
		while ( isset( $seen[ strtolower( $name ) ] ) ) {
			$name = $base . ' ' . $suffix;
			$suffix++;
		}
		$seen[ strtolower( $name ) ] = true;
		$headers[]                   = $name;
	}

	$col_count  = count( $headers );
	$assoc_rows = array();
	foreach ( $rows as $r ) {
		$padded = array_pad( array_slice( $r, 0, $col_count ), $col_count, '' );
		$assoc  = array();
		foreach ( $headers as $idx => $col_name ) {
			$assoc[ $col_name ] = $padded[ $idx ];
		}
		$assoc_rows[] = $assoc;
	}

	return array(
		'headers' => $headers,
		'rows'    => $assoc_rows,
	);
}

/**
 * Infer column types (text, number, date, boolean) from sample CSV rows.
 *
 * @param string[] $headers Column headers.
 * @param array[]  $rows    Associative rows.
 * @return array<string,string>
 */
function wp_mem_transfer_infer_column_types( $headers, $rows ) {
	$types = array();
	$limit = min( count( $rows ), 50 );

	foreach ( $headers as $header ) {
		$non_empty  = 0;
		$all_date   = true;
		$all_bool   = true;
		$all_number = true;

		for ( $i = 0; $i < $limit; $i++ ) {
			$val = trim( (string) ( $rows[ $i ][ $header ] ?? '' ) );
			if ( '' === $val ) {
				continue;
			}
			$non_empty++;

			$date_res = wp_mem_transfer_convert_csv_cell( $val, 'date' );
			if ( ! $date_res['ok'] ) {
				$all_date = false;
			}

			$lower = strtolower( $val );
			if ( ! in_array( $lower, array( 'true', 'false', 'yes', 'no' ), true ) ) {
				$all_bool = false;
			}

			$num_res = wp_mem_transfer_convert_csv_cell( $val, 'number' );
			if ( ! $num_res['ok'] ) {
				$all_number = false;
			}
		}

		if ( 0 === $non_empty ) {
			$types[ $header ] = 'text';
		} elseif ( $all_date ) {
			$types[ $header ] = 'date';
		} elseif ( $all_bool ) {
			$types[ $header ] = 'boolean';
		} elseif ( $all_number ) {
			$types[ $header ] = 'number';
		} else {
			$types[ $header ] = 'text';
		}
	}

	return $types;
}

/**
 * Validate and convert a single CSV cell against a declared field type.
 *
 * @param string $raw  Raw cell string.
 * @param string $type Declared type: text, number, date, boolean.
 * @return array{ok:bool,value?:mixed,message?:string}
 */
function wp_mem_transfer_convert_csv_cell( $raw, $type ) {
	$raw = (string) $raw;

	if ( '' === trim( $raw ) ) {
		return array(
			'ok'    => true,
			'value' => '',
		);
	}

	switch ( $type ) {
		case 'number':
			$trimmed = trim( $raw );
			if ( 1 !== preg_match( '/^-?(?:\d+\.?\d*|\.\d+)$/', $trimmed ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'Value is not a valid number.', 'wp-mem' ),
				);
			}
			$value = ( false !== strpos( $trimmed, '.' ) ) ? (float) $trimmed : (int) $trimmed;
			return array(
				'ok'    => true,
				'value' => $value,
			);

		case 'date':
			$trimmed = trim( $raw );
			if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'Date must use YYYY-MM-DD format.', 'wp-mem' ),
				);
			}
			if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'Date is not a real calendar date.', 'wp-mem' ),
				);
			}
			return array(
				'ok'    => true,
				'value' => $trimmed,
			);

		case 'boolean':
			$lower = strtolower( trim( $raw ) );
			if ( in_array( $lower, array( 'true', 'yes', '1' ), true ) ) {
				return array(
					'ok'    => true,
					'value' => true,
				);
			}
			if ( in_array( $lower, array( 'false', 'no', '0' ), true ) ) {
				return array(
					'ok'    => true,
					'value' => false,
				);
			}
			return array(
				'ok'      => false,
				'message' => __( 'Boolean must be true, false, yes, no, 1, or 0.', 'wp-mem' ),
			);

		case 'text':
		default:
			return array(
				'ok'    => true,
				'value' => wp_mem_transfer_sanitize_literal_text( $raw, true ),
			);
	}
}

/**
 * Validate optional caller-supplied CSV column type overrides and merge them with inferred types.
 *
 * @param string[]             $headers   Parsed CSV headers.
 * @param array[]              $rows      Parsed CSV rows.
 * @param mixed                $raw_types Optional JSON string or associative map of overrides.
 * @return array<string,string>|WP_Error
 */
function wp_mem_transfer_resolve_csv_column_types( array $headers, array $rows, $raw_types = null ) {
	$inferred = wp_mem_transfer_infer_column_types( $headers, $rows );
	if ( null === $raw_types || '' === $raw_types ) {
		return $inferred;
	}

	if ( is_string( $raw_types ) ) {
		$decoded = json_decode( $raw_types, true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error(
				'wp_mem_invalid_column_types',
				__( 'columnTypes must be a valid JSON object mapping column headers to types.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$requested = $decoded;
	} elseif ( is_array( $raw_types ) ) {
		$requested = $raw_types;
	} else {
		return new WP_Error(
			'wp_mem_invalid_column_types',
			__( 'columnTypes must be an object mapping column headers to types.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$allowed   = array( 'text', 'number', 'date', 'boolean' );
	$overrides = array();
	foreach ( $requested as $col => $type ) {
		$col_name = (string) $col;
		if ( ! in_array( $col_name, $headers, true ) ) {
			return new WP_Error(
				'wp_mem_unknown_column',
				sprintf(
					/* translators: %s: CSV column header */
					__( 'Unknown CSV column "%s" in columnTypes.', 'wp-mem' ),
					wp_mem_transfer_sanitize_literal_text( $col_name, false )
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
					wp_mem_transfer_sanitize_literal_text( (string) $type, false )
				),
				array( 'status' => 400 )
			);
		}
		$overrides[ $col_name ] = $clean_type;
	}

	return array_merge( $inferred, $overrides );
}

/**
 * Evaluate CSV rows against effective column types, returning both blocking conversion errors
 * and non-blocking value-preservation warnings when a target type cannot preserve exact input formatting.
 *
 * @param string[]             $headers      CSV column headers.
 * @param array[]              $rows         Parsed CSV rows.
 * @param array<string,string> $column_types Effective column type mapping.
 * @return array{errors:array<int,array<string,mixed>>,warnings:array<int,array<string,mixed>>}
 */
function wp_mem_transfer_evaluate_csv( array $headers, array $rows, array $column_types ) {
	$errors   = array();
	$warnings = array();

	foreach ( $rows as $idx => $row ) {
		$row_number = $idx + 2;
		foreach ( $headers as $col ) {
			$raw  = isset( $row[ $col ] ) ? (string) $row[ $col ] : '';
			$type = $column_types[ $col ] ?? 'text';
			$res  = wp_mem_transfer_convert_csv_cell( $raw, $type );

			if ( ! $res['ok'] ) {
				$errors[] = array(
					'row'          => $row_number,
					'column'       => $col,
					'value'        => wp_mem_transfer_sanitize_literal_text( $raw, false ),
					'expectedType' => $type,
					'message'      => $res['message'],
				);
				continue;
			}

			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				continue;
			}

			if ( 'number' === $type ) {
				$canonical = (string) $res['value'];
				if ( $canonical !== $trimmed ) {
					$warnings[] = array(
						'code'         => 'value_not_preserved',
						'row'          => $row_number,
						'column'       => $col,
						'value'        => wp_mem_transfer_sanitize_literal_text( $raw, false ),
						'expectedType' => 'number',
						'message'      => sprintf(
							/* translators: 1: original cell text, 2: stored numeric representation */
							__( 'Value "%1$s" cannot preserve its exact formatting as number (stored as %2$s); choose text to keep it unchanged.', 'wp-mem' ),
							wp_mem_transfer_sanitize_literal_text( $trimmed, false ),
							$canonical
						),
					);
				}
			} elseif ( 'boolean' === $type ) {
				$canonical = $res['value'] ? 'true' : 'false';
				if ( strtolower( $trimmed ) !== $canonical ) {
					$warnings[] = array(
						'code'         => 'value_not_preserved',
						'row'          => $row_number,
						'column'       => $col,
						'value'        => wp_mem_transfer_sanitize_literal_text( $raw, false ),
						'expectedType' => 'boolean',
						'message'      => sprintf(
							/* translators: 1: original cell text, 2: canonical boolean string */
							__( 'Value "%1$s" will be normalized to %2$s as boolean; choose text to keep it unchanged.', 'wp-mem' ),
							wp_mem_transfer_sanitize_literal_text( $trimmed, false ),
							$canonical
						),
					);
				}
			}
		}
	}

	return array(
		'errors'   => $errors,
		'warnings' => $warnings,
	);
}

/**
 * Insert a wp_mem_record post while preserving literal plain-data titles (newlines,
 * angle brackets, ampersands, quotes, backslashes, Unicode) regardless of unfiltered_html.
 *
 * Strictly suspends only `title_save_pre` `wp_filter_kses` for non-public `wp_mem_record`
 * titles, leaving `content_save_pre` untouched. All output sites escape record titles.
 *
 * @param array<string, mixed> $postarr Unslashed post array.
 * @return int|WP_Error
 */
function wp_mem_transfer_insert_record_post( array $postarr ) {
	if ( function_exists( 'wp_mem_databases_save_record_post' ) ) {
		return wp_mem_databases_save_record_post( $postarr, false );
	}

	$had_title_kses = function_exists( 'has_filter' ) && false !== has_filter( 'title_save_pre', 'wp_filter_kses' );
	if ( $had_title_kses ) {
		remove_filter( 'title_save_pre', 'wp_filter_kses' );
	}
	try {
		return wp_insert_post( wp_slash( $postarr ), true );
	} finally {
		if ( $had_title_kses ) {
			add_filter( 'title_save_pre', 'wp_filter_kses' );
		}
	}
}

/**
 * Resolve safe post status for newly imported content based on user capabilities.
 *
 * @param string $requested Requested status.
 * @return string
 */
function wp_mem_transfer_resolve_import_status( $requested = 'draft' ) {
	$requested = sanitize_key( (string) $requested );
	if ( 'private' === $requested && current_user_can( 'publish_pages' ) ) {
		return 'private';
	}
	return 'draft';
}

/**
 * Convert a zero-based CSV data-row index to a 1-based source line number that includes the header row.
 *
 * @param int $zero_based_data_index Zero-based index among data rows.
 * @return int
 */
function wp_mem_transfer_csv_source_line( $zero_based_data_index ) {
	return (int) $zero_based_data_index + 2;
}

/**
 * Create a wp_mem_db database and typed record pages from parsed CSV data.
 *
 * @param string               $title        Database title.
 * @param string[]             $headers      Column names.
 * @param array[]              $rows         Parsed CSV rows.
 * @param array<string,string> $column_types Map of header => field type.
 * @param int                  $parent_id    Optional parent page ID.
 * @param string               $post_status  Safe post status.
 * @return array|WP_Error
 */
function wp_mem_transfer_create_csv_database( $title, $headers, $rows, $column_types, $parent_id = 0, $post_status = 'draft' ) {
	$allowed_types = array( 'text', 'number', 'date', 'boolean' );
	$schema        = array();
	foreach ( $headers as $col ) {
		$type           = isset( $column_types[ $col ] ) ? sanitize_key( $column_types[ $col ] ) : 'text';
		$schema[ $col ] = in_array( $type, $allowed_types, true ) ? $type : 'text';
	}

	$clean_db_title = trim( wp_mem_transfer_sanitize_literal_text( $title, false ) );
	if ( '' === $clean_db_title ) {
		$clean_db_title = __( 'Untitled import', 'wp-mem' );
	}

	$db_id = wp_insert_post(
		wp_slash(
			array(
				'post_type'   => 'wp_mem_db',
				'post_title'  => $clean_db_title,
				'post_status' => current_user_can( 'publish_pages' ) ? 'private' : 'draft',
				'post_parent' => $parent_id > 0 ? $parent_id : 0,
				'post_author' => get_current_user_id(),
			)
		),
		true
	);

	if ( is_wp_error( $db_id ) ) {
		return $db_id;
	}

	// Keep display names intact and maintain an unambiguous mapping from the record title
	// to its source CSV column so typed first columns never duplicate on display or export.
	$title_column   = $headers[0];
	$title_field_id = '';
	$definitions    = array();
	$ids            = array();
	foreach ( $headers as $index => $column ) {
		if ( $column === $title_column && 'text' === $schema[ $column ] ) {
			continue;
		}
		$id             = 'csv_' . ( $index + 1 );
		$ids[ $column ] = $id;
		if ( $column === $title_column ) {
			$title_field_id = $id;
		}
		$definitions[] = array(
			'id'      => $id,
			'name'    => trim( wp_mem_transfer_sanitize_literal_text( $column, false ) ),
			'type'    => $schema[ $column ],
			'options' => array(),
			'default' => null,
		);
	}
	update_post_meta( $db_id, '_wp_mem_db_schema', wp_slash( $definitions ) );
	update_post_meta( $db_id, '_wp_mem_title_column', wp_slash( trim( wp_mem_transfer_sanitize_literal_text( $title_column, false ) ) ) );
	if ( '' !== $title_field_id ) {
		update_post_meta( $db_id, '_wp_mem_title_field_id', $title_field_id );
	}

	$imported       = array();
	$record_row_map = array();
	$errors         = array();
	$warnings       = array();
	$rejected_count = 0;

	foreach ( $rows as $idx => $row ) {
		$row_number   = wp_mem_transfer_csv_source_line( $idx );
		$row_errors   = array();
		$row_warnings = array();
		$fields       = array();

		foreach ( $headers as $col ) {
			$raw  = isset( $row[ $col ] ) ? (string) $row[ $col ] : '';
			$type = $schema[ $col ];
			$res  = wp_mem_transfer_convert_csv_cell( $raw, $type );

			if ( ! $res['ok'] ) {
				$row_errors[] = array(
					'row'          => $row_number,
					'column'       => $col,
					'value'        => wp_mem_transfer_sanitize_literal_text( $raw, false ),
					'expectedType' => $type,
					'message'      => $res['message'],
				);
			} else {
				$fields[ $col ] = $res['value'];
				$trimmed        = trim( $raw );
				if ( '' !== $trimmed && 'number' === $type && (string) $res['value'] !== $trimmed ) {
					$row_warnings[] = array(
						'code'         => 'value_not_preserved',
						'row'          => $row_number,
						'column'       => $col,
						'value'        => wp_mem_transfer_sanitize_literal_text( $raw, false ),
						'expectedType' => 'number',
						'message'      => sprintf(
							/* translators: 1: original cell text, 2: stored numeric representation */
							__( 'Value "%1$s" was stored as %2$s for number; choose text to keep original formatting.', 'wp-mem' ),
							wp_mem_transfer_sanitize_literal_text( $trimmed, false ),
							(string) $res['value']
						),
					);
				} elseif ( '' !== $trimmed && 'boolean' === $type ) {
					$canonical = $res['value'] ? 'true' : 'false';
					if ( strtolower( $trimmed ) !== $canonical ) {
						$row_warnings[] = array(
							'code'         => 'value_not_preserved',
							'row'          => $row_number,
							'column'       => $col,
							'value'        => wp_mem_transfer_sanitize_literal_text( $raw, false ),
							'expectedType' => 'boolean',
							'message'      => sprintf(
								/* translators: 1: original cell text, 2: canonical boolean string */
								__( 'Value "%1$s" was normalized to %2$s for boolean.', 'wp-mem' ),
								wp_mem_transfer_sanitize_literal_text( $trimmed, false ),
								$canonical
							),
						);
					}
				}
			}
		}

		if ( ! empty( $row_errors ) ) {
			$rejected_count++;
			foreach ( $row_errors as $err ) {
				$errors[] = $err;
			}
			continue;
		}

		$title_val = $fields[ $title_column ] ?? '';
		if ( is_bool( $title_val ) ) {
			$raw_title = $title_val ? 'true' : 'false';
		} else {
			$raw_title = (string) $title_val;
		}
		$is_empty_title = ( '' === trim( $raw_title ) );
		$record_title   = ! $is_empty_title
			? wp_mem_transfer_sanitize_literal_text( $raw_title, true )
			: sprintf(
				/* translators: %d: row number */
				__( 'Row %d', 'wp-mem' ),
				$row_number
			);

		$record_id = wp_mem_transfer_insert_record_post(
			array(
				'post_type'    => 'wp_mem_record',
				'post_title'   => $record_title,
				'post_content' => '',
				'post_status'  => $post_status,
				'post_author'  => get_current_user_id(),
			)
		);

		if ( is_wp_error( $record_id ) ) {
			$rejected_count++;
			$errors[] = array(
				'row'          => $row_number,
				'column'       => $title_column,
				'value'        => wp_mem_transfer_sanitize_literal_text( $record_title, false ),
				'expectedType' => 'record',
				'message'      => $record_id->get_error_message(),
			);
			continue;
		}

		update_post_meta( $record_id, '_wp_mem_db', (int) $db_id );
		if ( $is_empty_title ) {
			update_post_meta( $record_id, '_wp_mem_title_is_empty', '1' );
		}
		$stored = array();
		foreach ( $ids as $column => $id ) {
			$stored[ $id ] = $fields[ $column ] ?? null;
		}
		update_post_meta( $record_id, '_wp_mem_fields', wp_slash( $stored ) );

		foreach ( $row_warnings as $w ) {
			$warnings[] = $w;
		}

		$record_row_map[ $idx ] = (int) $record_id;
		$imported[]             = array(
			'id'     => (int) $record_id,
			'title'  => $record_title,
			'fields' => $fields,
		);
	}

	return array(
		'database'      => array(
			'id'           => (int) $db_id,
			'title'        => $clean_db_title,
			'columns'      => array_values( $headers ),
			'schema'       => $schema,
			'titleColumn'  => trim( wp_mem_transfer_sanitize_literal_text( $title_column, false ) ),
			'titleFieldId' => $title_field_id,
		),
		'importedCount' => count( $imported ),
		'rejectedCount' => $rejected_count,
		'records'       => $imported,
		'recordRowMap'  => $record_row_map,
		'errors'        => $errors,
		'warnings'      => $warnings,
		'errorCount'    => count( $errors ),
		'warningCount'  => count( $warnings ),
	);
}

/**
 * Validate a ZIP archive entry path and reject traversal, absolute paths, or excessive depth.
 *
 * @param string $raw_path Entry name from ZipArchive.
 * @return string|WP_Error Normalized POSIX relative path or WP_Error.
 */
function wp_mem_transfer_validate_zip_path( $raw_path ) {
	if ( ! is_string( $raw_path ) || '' === $raw_path ) {
		return new WP_Error( 'wp_mem_unsafe_path', __( 'Archive entry has an empty path.', 'wp-mem' ) );
	}

	if ( false !== strpos( $raw_path, "\0" ) || false !== strpos( $raw_path, '\\' ) ) {
		return new WP_Error( 'wp_mem_unsafe_path', __( 'Archive entry contains forbidden path characters.', 'wp-mem' ) );
	}

	if ( '/' === $raw_path[0] || 1 === preg_match( '/^[A-Za-z]:/', $raw_path ) ) {
		return new WP_Error( 'wp_mem_unsafe_path', __( 'Archive entry uses an absolute path.', 'wp-mem' ) );
	}

	$segments = explode( '/', $raw_path );
	$clean    = array();

	foreach ( $segments as $seg ) {
		if ( '' === $seg || '.' === $seg || '..' === $seg ) {
			return new WP_Error( 'wp_mem_unsafe_path', __( 'Archive entry contains a path traversal segment.', 'wp-mem' ) );
		}
		$clean[] = $seg;
	}

	if ( count( $clean ) > WP_MEM_TRANSFER_MAX_ZIP_DEPTH ) {
		return new WP_Error( 'wp_mem_unsafe_path', __( 'Archive entry exceeds maximum folder nesting depth.', 'wp-mem' ) );
	}

	return implode( '/', $clean );
}

/**
 * Verify binary asset bytes match an allowed image or PDF signature.
 *
 * @param string $ext   Lowercase extension.
 * @param string $bytes Raw binary bytes.
 * @return string|null Validated MIME type, or null if unsupported/mismatched.
 */
function wp_mem_transfer_verify_asset_bytes( $ext, $bytes ) {
	if ( '' === $bytes ) {
		return null;
	}

	switch ( $ext ) {
		case 'png':
			return ( 0 === strncmp( $bytes, "\x89PNG\r\n\x1A\n", 8 ) ) ? 'image/png' : null;
		case 'jpg':
		case 'jpeg':
			return ( 0 === strncmp( $bytes, "\xFF\xD8\xFF", 3 ) ) ? 'image/jpeg' : null;
		case 'gif':
			return ( 0 === strncmp( $bytes, 'GIF87a', 6 ) || 0 === strncmp( $bytes, 'GIF89a', 6 ) ) ? 'image/gif' : null;
		case 'webp':
			return ( strlen( $bytes ) >= 12 && 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) ? 'image/webp' : null;
		case 'pdf':
			return ( 0 === strncmp( $bytes, '%PDF-', 5 ) ) ? 'application/pdf' : null;
		default:
			return null;
	}
}

/**
 * Resolve a Markdown link/image target against a source archive path and classify it.
 *
 * @param string $source_path Archive path of the Markdown file.
 * @param string $raw_target  Raw Markdown href/src.
 * @return array{kind:string,path:?string,rawTarget:string} kind is 'external', 'local', or 'invalid_local'.
 */
function wp_mem_transfer_resolve_archive_target_detail( $source_path, $raw_target ) {
	$target = trim( (string) $raw_target );
	if ( '' === $target || 0 === strpos( $target, '#' ) || 0 === strpos( $target, '//' ) ) {
		return array(
			'kind'      => 'external',
			'path'      => null,
			'rawTarget' => $target,
		);
	}
	if ( preg_match( '/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $target ) ) {
		return array(
			'kind'      => 'external',
			'path'      => null,
			'rawTarget' => $target,
		);
	}

	// Strip fragment or query suffix before path matching.
	$clean = preg_replace( '/[?#].*$/', '', $target );
	$clean = rawurldecode( (string) $clean );
	if ( '' === $clean ) {
		return array(
			'kind'      => 'external',
			'path'      => null,
			'rawTarget' => $target,
		);
	}
	if ( '/' === $clean[0] || false !== strpos( $clean, '\\' ) || false !== strpos( $clean, "\0" ) ) {
		return array(
			'kind'      => 'invalid_local',
			'path'      => null,
			'rawTarget' => $clean,
		);
	}

	$dir      = dirname( $source_path );
	$segments = ( '.' === $dir || '' === $dir ) ? array() : explode( '/', $dir );

	foreach ( explode( '/', $clean ) as $part ) {
		if ( '' === $part || '.' === $part ) {
			continue;
		}
		if ( '..' === $part ) {
			if ( empty( $segments ) ) {
				return array(
					'kind'      => 'invalid_local',
					'path'      => null,
					'rawTarget' => $clean,
				);
			}
			array_pop( $segments );
			continue;
		}
		$segments[] = $part;
	}

	if ( empty( $segments ) ) {
		return array(
			'kind'      => 'invalid_local',
			'path'      => null,
			'rawTarget' => $clean,
		);
	}

	return array(
		'kind'      => 'local',
		'path'      => implode( '/', $segments ),
		'rawTarget' => $clean,
	);
}

/**
 * Resolve a relative Markdown target path from a source archive path.
 *
 * @param string $source_path Archive path of the Markdown file.
 * @param string $raw_target  Raw Markdown href/src.
 * @return string|null Normalized archive path or null if traversal/external.
 */
function wp_mem_transfer_resolve_archive_target( $source_path, $raw_target ) {
	$detail = wp_mem_transfer_resolve_archive_target_detail( $source_path, $raw_target );
	return 'local' === $detail['kind'] ? $detail['path'] : null;
}

/**
 * Deduplicate Notion `<Database> <32hex>.csv` and `<Database> <32hex>_all.csv` pairs
 * within the same directory while keeping the primary path and fuller row/column set.
 *
 * @param array[] $raw_databases Parsed CSV entries.
 * @return array[]
 */
function wp_mem_transfer_deduplicate_zip_databases( $raw_databases ) {
	$databases  = array();
	$pair_index = array();

	foreach ( $raw_databases as $db ) {
		$db['aliasPaths'] = array( $db['path'] );

		if ( null !== $db['notionId'] ) {
			$pair_key = $db['parentDir'] . "\0" . $db['notionId'];
			if ( isset( $pair_index[ $pair_key ] ) ) {
				$existing_idx = $pair_index[ $pair_key ];
				$existing     = $databases[ $existing_idx ];
				// Only merge a primary `.csv` with its `_all.csv` companion for the same Notion ID.
				if ( $existing['isAll'] !== $db['isAll'] ) {
					$view_entry = $existing['isAll'] ? $db : $existing;
					$all_entry  = $existing['isAll'] ? $existing : $db;

					$use_all_data = ( $all_entry['rowCount'] > $view_entry['rowCount'] )
						|| ( $all_entry['rowCount'] === $view_entry['rowCount'] && count( $all_entry['columns'] ) > count( $view_entry['columns'] ) );
					$data_source  = $use_all_data ? $all_entry : $view_entry;

					$merged               = $view_entry;
					$merged['columns']    = $data_source['columns'];
					$merged['rows']       = $data_source['rows'];
					$merged['rowCount']   = $data_source['rowCount'];
					$merged['aliasPaths'] = array_values( array_unique( array_merge( $existing['aliasPaths'], $db['aliasPaths'] ) ) );

					$databases[ $existing_idx ] = $merged;
					continue;
				}
			} else {
				$pair_index[ $pair_key ] = count( $databases );
			}
		}

		$databases[] = $db;
	}

	usort(
		$databases,
		function ( $a, $b ) {
			if ( $a['depth'] !== $b['depth'] ) {
				return $a['depth'] <=> $b['depth'];
			}
			return strcmp( $a['path'], $b['path'] );
		}
	);

	return $databases;
}

/**
 * Find the best matching unconsumed CSV row for a Notion database row Markdown file.
 *
 * @param array              $raw_page     Parsed Markdown entry.
 * @param array              $db           Database descriptor with columns and rows.
 * @param array<int,bool>    $consumed     Map of already-matched 0-based row indices.
 * @return array{rowIndex:int,score:int,parsed:array}|null
 */
function wp_mem_transfer_match_notion_db_row( $raw_page, $db, $consumed ) {
	if ( empty( $db['columns'] ) || empty( $db['rows'] ) ) {
		return null;
	}

	$title_col      = $db['columns'][0];
	$parsed_row     = wp_mem_transfer_parse_notion_row_markdown( $raw_page['content'], $db['columns'] );
	$page_title_key = wp_mem_transfer_normalize_match_title( $raw_page['title'] );
	$file_title_key = wp_mem_transfer_normalize_match_title( wp_mem_transfer_clean_title( $raw_page['path'] ) );
	$base_title_key = wp_mem_transfer_normalize_match_title( $raw_page['baseName'] );

	$best = null;

	foreach ( $db['rows'] as $row_idx => $row ) {
		if ( ! empty( $consumed[ $row_idx ] ) ) {
			continue;
		}

		$raw_row_title = trim( (string) ( $row[ $title_col ] ?? '' ) );
		$row_title_key = wp_mem_transfer_normalize_match_title( $raw_row_title );

		$title_matched = false;
		$score         = 0;

		if ( '' === $raw_row_title ) {
			if ( 'untitled' === $page_title_key || 'untitled' === $base_title_key ) {
				$title_matched = true;
				$score         = 1;
			}
		} elseif ( $raw_row_title === $raw_page['title'] ) {
			$title_matched = true;
			$score         = 10;
		} elseif ( $row_title_key === $page_title_key || $row_title_key === $base_title_key || $row_title_key === $file_title_key ) {
			$title_matched = true;
			$score         = 6;
		}

		if ( ! $title_matched ) {
			continue;
		}

		$mismatch = false;
		foreach ( $parsed_row['properties'] as $col_name => $prop_val ) {
			$csv_val = trim( (string) ( $row[ $col_name ] ?? '' ) );
			if ( wp_mem_transfer_normalize_match_title( $prop_val ) === wp_mem_transfer_normalize_match_title( $csv_val ) ) {
				$score += 5;
			} elseif ( '' !== $prop_val || '' !== $csv_val ) {
				$mismatch = true;
			}
		}

		if ( $mismatch && $parsed_row['matchedPropertyCount'] > 0 ) {
			$score -= 2;
		}

		if ( null === $best || $score > $best['score'] ) {
			$best = array(
				'rowIndex' => (int) $row_idx,
				'score'    => $score,
				'parsed'   => $parsed_row,
			);
		}
	}

	return $best;
}

/**
 * Resolve a fallback Notion 32-hex ID from a local Markdown or CSV link target
 * when an exact archive path lookup did not match.
 *
 * @param string               $resolved_path Normalized local target path.
 * @param array<string,mixed>  $page_by_id    Unique Notion ID => page target.
 * @param array<string,mixed>  $record_by_id  Unique Notion ID => record target.
 * @param array<string,mixed>  $db_by_id      Unique Notion ID => database target.
 * @return array{kind:string,value:mixed}|null
 */
function wp_mem_transfer_lookup_notion_id_target( $resolved_path, $page_by_id, $record_by_id, $db_by_id ) {
	$base = wp_basename( (string) $resolved_path );
	$dot  = strrpos( $base, '.' );
	$ext  = ( false !== $dot && $dot > 0 ) ? strtolower( substr( $base, $dot + 1 ) ) : '';
	$stem = ( false !== $dot && $dot > 0 ) ? substr( $base, 0, $dot ) : $base;

	if ( 'md' === $ext || 'markdown' === $ext ) {
		$parsed = wp_mem_transfer_parse_notion_stem( $stem, false );
		if ( null !== $parsed['notionId'] ) {
			if ( isset( $page_by_id[ $parsed['notionId'] ] ) ) {
				return array(
					'kind'  => 'page',
					'value' => $page_by_id[ $parsed['notionId'] ],
				);
			}
			if ( isset( $record_by_id[ $parsed['notionId'] ] ) ) {
				return array(
					'kind'  => 'record',
					'value' => $record_by_id[ $parsed['notionId'] ],
				);
			}
		}
	} elseif ( 'csv' === $ext ) {
		$parsed = wp_mem_transfer_parse_notion_stem( $stem, true );
		if ( null !== $parsed['notionId'] && isset( $db_by_id[ $parsed['notionId'] ] ) ) {
			return array(
				'kind'  => 'database',
				'value' => $db_by_id[ $parsed['notionId'] ],
			);
		}
	}

	return null;
}

/**
 * Detect whether a root manifest.json identifies a wp-mem archive format that must not
 * be imported through the Notion ZIP importer (distinct from Notion exports).
 *
 * @param string $manifest_json Raw manifest.json bytes.
 * @return WP_Error|null Actionable format-mismatch error, or null if not a wp-mem archive.
 */
function wp_mem_transfer_detect_wpmem_archive_manifest( $manifest_json ) {
	if ( ! is_string( $manifest_json ) || '' === trim( $manifest_json ) ) {
		return null;
	}
	$decoded = json_decode( $manifest_json, true );
	if ( ! is_array( $decoded ) || ! isset( $decoded['format'] ) || ! is_string( $decoded['format'] ) ) {
		return null;
	}
	$format = $decoded['format'];
	if ( 'wp-mem-workspace-export' === $format ) {
		return new WP_Error(
			'wp_mem_wrong_archive_format',
			__( 'This archive is a wp-mem portable workspace export (wp-mem-workspace-export), not a Notion ZIP export. Portable exports are structured for offline reading and cannot be imported through the Notion ZIP importer. To move or recover a wp-mem workspace, use a recoverable snapshot in Backup & restore.', 'wp-mem' ),
			array(
				'status'         => 400,
				'detectedFormat' => 'wp-mem-workspace-export',
			)
		);
	}
	if ( 'wp-mem-workspace-snapshot' === $format ) {
		return new WP_Error(
			'wp_mem_wrong_archive_format',
			__( 'This archive is a wp-mem recoverable workspace snapshot (wp-mem-workspace-snapshot), not a Notion ZIP export. Use Backup & restore to validate and restore workspace snapshots.', 'wp-mem' ),
			array(
				'status'         => 400,
				'detectedFormat' => 'wp-mem-workspace-snapshot',
			)
		);
	}
	return null;
}

/**
 * Safely inspect a Notion ZIP archive strictly in memory without disk extraction.
 *
 * @param string $tmp_path         Temporary upload path.
 * @param bool   $include_contents Whether to keep asset/file payloads for import.
 * @return array|WP_Error
 */
function wp_mem_transfer_inspect_zip( $tmp_path, $include_contents = false ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error(
			'wp_mem_zip_unavailable',
			__( 'PHP ZipArchive extension is required to import Notion ZIP archives.', 'wp-mem' ),
			array( 'status' => 501 )
		);
	}

	$zip  = new ZipArchive();
	$open = $zip->open( $tmp_path, ZipArchive::RDONLY );
	if ( true !== $open ) {
		return new WP_Error( 'wp_mem_invalid_zip', __( 'The uploaded file is not a valid ZIP archive.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$entry_count = $zip->numFiles;
	if ( $entry_count <= 0 ) {
		$zip->close();
		return new WP_Error( 'wp_mem_empty_zip', __( 'The ZIP archive contains no entries.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	// Guard against accidentally importing wp-mem portable exports or recoverable snapshots
	// as Notion ZIP archives, before applying Notion entry parsing or entry-count limits.
	$manifest_idx = $zip->locateName( 'manifest.json' );
	if ( false !== $manifest_idx ) {
		$manifest_symlink = false;
		$m_opsys          = 0;
		$m_attr           = 0;
		if ( method_exists( $zip, 'getExternalAttributesIndex' ) && $zip->getExternalAttributesIndex( $manifest_idx, $m_opsys, $m_attr ) ) {
			if ( ZipArchive::OPSYS_UNIX === $m_opsys && ( ( $m_attr >> 16 ) & 0170000 ) === 0120000 ) {
				$manifest_symlink = true;
			}
		}
		if ( ! $manifest_symlink ) {
			$m_stream = $zip->getStream( 'manifest.json' );
			if ( is_resource( $m_stream ) ) {
				$m_bytes    = '';
				$m_size     = 0;
				$m_exceeded = false;
				while ( ! feof( $m_stream ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads bounded chunks from ZipArchive::getStream() resource.
					$m_chunk = fread( $m_stream, 8192 );
					if ( false === $m_chunk ) {
						break;
					}
					$m_size += strlen( $m_chunk );
					if ( $m_size > WP_MEM_TRANSFER_MAX_ZIP_ENTRY_BYTES ) {
						$m_exceeded = true;
						break;
					}
					$m_bytes .= $m_chunk;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes ZipArchive::getStream() resource.
				fclose( $m_stream );
				if ( ! $m_exceeded ) {
					$format_err = wp_mem_transfer_detect_wpmem_archive_manifest( $m_bytes );
					if ( is_wp_error( $format_err ) ) {
						$zip->close();
						return $format_err;
					}
				}
			}
		}
	}

	if ( $entry_count > WP_MEM_TRANSFER_MAX_ZIP_ENTRIES ) {
		$zip->close();
		return new WP_Error(
			'wp_mem_zip_too_many_entries',
			sprintf(
				/* translators: %d: maximum archive entries */
				__( 'Archive exceeds the maximum limit of %d entries.', 'wp-mem' ),
				WP_MEM_TRANSFER_MAX_ZIP_ENTRIES
			),
			array( 'status' => 400 )
		);
	}

	$raw_pages        = array();
	$raw_databases    = array();
	$assets           = array();
	$warnings         = array();
	$total_bytes_read = 0;

	for ( $i = 0; $i < $entry_count; $i++ ) {
		$stat = $zip->statIndex( $i );
		if ( ! is_array( $stat ) || ! isset( $stat['name'] ) ) {
			continue;
		}

		$raw_name = (string) $stat['name'];

		// Ignore explicit directory entries and macOS archive metadata.
		if ( '/' === substr( $raw_name, -1 ) ) {
			continue;
		}
		if ( 0 === strpos( $raw_name, '__MACOSX/' ) || '.DS_Store' === wp_basename( $raw_name ) || 0 === strpos( wp_basename( $raw_name ), '._' ) ) {
			continue;
		}

		// Reject Unix symlinks inside archives.
		$opsys = 0;
		$attr  = 0;
		if ( method_exists( $zip, 'getExternalAttributesIndex' ) && $zip->getExternalAttributesIndex( $i, $opsys, $attr ) ) {
			if ( ZipArchive::OPSYS_UNIX === $opsys && ( ( $attr >> 16 ) & 0170000 ) === 0120000 ) {
				$warnings[] = array(
					'code'    => 'unsafe_path',
					'path'    => sanitize_text_field( $raw_name ),
					'message' => __( 'Skipped symbolic link inside archive.', 'wp-mem' ),
				);
				continue;
			}
		}

		$path = wp_mem_transfer_validate_zip_path( $raw_name );
		if ( is_wp_error( $path ) ) {
			$warnings[] = array(
				'code'    => 'unsafe_path',
				'path'    => sanitize_text_field( $raw_name ),
				'message' => $path->get_error_message(),
			);
			continue;
		}

		if ( isset( $stat['size'] ) && (int) $stat['size'] > WP_MEM_TRANSFER_MAX_ZIP_ENTRY_BYTES ) {
			$warnings[] = array(
				'code'    => 'entry_too_large',
				'path'    => $path,
				'message' => __( 'Skipped archive entry exceeding per-file size limit.', 'wp-mem' ),
			);
			continue;
		}

		// Stream entry bytes with strict incremental byte limits to defeat ZIP bombs.
		$stream = $zip->getStream( $raw_name );
		if ( ! is_resource( $stream ) ) {
			$warnings[] = array(
				'code'    => 'unreadable_entry',
				'path'    => $path,
				'message' => __( 'Could not read entry from archive.', 'wp-mem' ),
			);
			continue;
		}

		$bytes      = '';
		$entry_size = 0;
		$exceeded   = false;
		while ( ! feof( $stream ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads bounded chunks from ZipArchive::getStream() resource.
			$chunk = fread( $stream, 8192 );
			if ( false === $chunk ) {
				break;
			}
			$chunk_len         = strlen( $chunk );
			$entry_size       += $chunk_len;
			$total_bytes_read += $chunk_len;

			if ( $entry_size > WP_MEM_TRANSFER_MAX_ZIP_ENTRY_BYTES ) {
				$exceeded = 'entry';
				break;
			}
			if ( $total_bytes_read > WP_MEM_TRANSFER_MAX_ZIP_UNCOMPRESSED ) {
				$exceeded = 'total';
				break;
			}
			$bytes .= $chunk;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes ZipArchive::getStream() resource.
		fclose( $stream );

		if ( 'total' === $exceeded ) {
			$zip->close();
			return new WP_Error(
				'wp_mem_zip_uncompressed_limit',
				__( 'Archive exceeds the maximum safe uncompressed size limit.', 'wp-mem' ),
				array( 'status' => 413 )
			);
		}
		if ( 'entry' === $exceeded ) {
			$warnings[] = array(
				'code'    => 'entry_too_large',
				'path'    => $path,
				'message' => __( 'Skipped archive entry exceeding per-file size limit.', 'wp-mem' ),
			);
			continue;
		}

		$base       = wp_basename( $path );
		$parent_dir = ( '.' === dirname( $path ) ) ? '' : dirname( $path );
		$dot        = strrpos( $base, '.' );
		$ext        = ( false !== $dot && $dot > 0 ) ? strtolower( substr( $base, $dot + 1 ) ) : '';

		if ( 'md' === $ext || 'markdown' === $ext ) {
			$valid_md = wp_mem_transfer_validate_utf8_text( $bytes );
			if ( is_wp_error( $valid_md ) ) {
				$warnings[] = array(
					'code'    => 'invalid_encoding',
					'path'    => $path,
					'message' => $valid_md->get_error_message(),
				);
				continue;
			}
			$stem        = preg_replace( '/\.(?:md|markdown)$/i', '', $base );
			$parsed_stem = wp_mem_transfer_parse_notion_stem( $stem, false );
			$exact_key   = wp_mem_transfer_join_archive_path( $parent_dir, $stem );
			$strip_key   = null !== $parsed_stem['notionId']
				? wp_mem_transfer_join_archive_path( $parent_dir, $parsed_stem['base'] )
				: $exact_key;

			$raw_pages[] = array(
				'path'              => $path,
				'folderKey'         => $exact_key,
				'strippedFolderKey' => $strip_key,
				'parentDir'         => $parent_dir,
				'depth'             => substr_count( $path, '/' ),
				'baseName'          => $parsed_stem['base'],
				'notionId'          => $parsed_stem['notionId'],
				'title'             => wp_mem_transfer_extract_md_title( $valid_md, $base ),
				'content'           => $valid_md,
				'bodyMarkdown'      => wp_mem_transfer_strip_leading_md_title( $valid_md ),
				'sizeBytes'         => $entry_size,
			);
			continue;
		}

		if ( 'csv' === $ext ) {
			$valid_csv = wp_mem_transfer_validate_utf8_text( $bytes );
			if ( is_wp_error( $valid_csv ) ) {
				$warnings[] = array(
					'code'    => 'invalid_encoding',
					'path'    => $path,
					'message' => $valid_csv->get_error_message(),
				);
				continue;
			}
			$parsed_csv = wp_mem_transfer_parse_csv( $valid_csv );
			if ( is_wp_error( $parsed_csv ) ) {
				$warnings[] = array(
					'code'    => 'invalid_csv',
					'path'    => $path,
					'message' => $parsed_csv->get_error_message(),
				);
				continue;
			}
			$stem        = preg_replace( '/\.csv$/i', '', $base );
			$parsed_stem = wp_mem_transfer_parse_notion_stem( $stem, true );
			$exact_key   = wp_mem_transfer_join_archive_path( $parent_dir, $parsed_stem['stemWithoutAll'] );
			$strip_key   = null !== $parsed_stem['notionId']
				? wp_mem_transfer_join_archive_path( $parent_dir, $parsed_stem['base'] )
				: $exact_key;

			$raw_databases[] = array(
				'path'              => $path,
				'parentDir'         => $parent_dir,
				'depth'             => substr_count( $path, '/' ),
				'baseName'          => $parsed_stem['base'],
				'notionId'          => $parsed_stem['notionId'],
				'isAll'             => $parsed_stem['isAll'],
				'exactFolderKey'    => $exact_key,
				'strippedFolderKey' => $strip_key,
				'title'             => wp_mem_transfer_clean_title( $base ),
				'columns'           => $parsed_csv['headers'],
				'rowCount'          => count( $parsed_csv['rows'] ),
				'rows'              => $parsed_csv['rows'],
			);
			continue;
		}

		$mime = wp_mem_transfer_verify_asset_bytes( $ext, $bytes );
		if ( null !== $mime ) {
			$assets[] = array(
				'path'      => $path,
				'parentDir' => $parent_dir,
				'fileName'  => sanitize_file_name( $base ),
				'mimeType'  => $mime,
				'sizeBytes' => $entry_size,
				'bytes'     => $include_contents ? $bytes : null,
			);
			continue;
		}

		$warnings[] = array(
			'code'    => 'unsupported_file',
			'path'    => $path,
			'message' => sprintf(
				/* translators: %s: archive entry path */
				__( 'Unsupported file skipped: %s', 'wp-mem' ),
				$path
			),
		);
	}

	$zip->close();

	// Pass 2: Deduplicate Notion database `.csv` + `_all.csv` companion pairs.
	$databases = wp_mem_transfer_deduplicate_zip_databases( $raw_databases );

	// Sort raw Markdown entries shallowest-first for deterministic classification.
	usort(
		$raw_pages,
		function ( $a, $b ) {
			if ( $a['depth'] !== $b['depth'] ) {
				return $a['depth'] <=> $b['depth'];
			}
			return strcmp( $a['path'], $b['path'] );
		}
	);

	// Index exact/stripped folders and resolved links to distinguish database row pages from subpages.
	$raw_exact_page_folders    = array();
	$raw_stripped_page_folders = array();
	$raw_page_links            = array();
	foreach ( $raw_pages as $idx => $p ) {
		$raw_exact_page_folders[ $p['folderKey'] ]             = $idx;
		$raw_stripped_page_folders[ $p['strippedFolderKey'] ][] = $idx;
		$linked                                                = array();
		foreach ( wp_mem_transfer_extract_markdown_targets( $p['bodyMarkdown'] ) as $raw_target ) {
			$resolved = wp_mem_transfer_resolve_archive_target( $p['path'], $raw_target );
			if ( null !== $resolved ) {
				$linked[ $resolved ] = true;
			}
		}
		$raw_page_links[ $idx ] = $linked;
	}

	$exact_db_folders    = array();
	$stripped_db_folders = array();
	foreach ( $databases as $db_idx => $d ) {
		$exact_keys = array( $d['exactFolderKey'] );
		foreach ( $d['aliasPaths'] as $alias_path ) {
			$alias_folder = preg_replace( '/\.csv$/i', '', (string) $alias_path );
			if ( is_string( $alias_folder ) && '' !== $alias_folder && ! in_array( $alias_folder, $exact_keys, true ) ) {
				$exact_keys[] = $alias_folder;
			}
		}
		foreach ( $exact_keys as $ek ) {
			$exact_db_folders[ $ek ][] = $db_idx;
		}
		$stripped_db_folders[ $d['strippedFolderKey'] ][] = $db_idx;
	}

	// Pass 3: Separate Notion database row Markdown files from standalone pages.
	$pages                 = array();
	$record_pages          = array();
	$consumed_db_rows      = array();
	$ambiguous_row_folders = array();
	$unmatched_row_folders = array();

	foreach ( $raw_pages as $raw_idx => $raw_page ) {
		$dir               = $raw_page['parentDir'];
		$candidate_dbs     = array();
		$is_exact_db_dir   = false;

		if ( '' !== $dir && isset( $exact_db_folders[ $dir ] ) ) {
			$candidate_dbs   = $exact_db_folders[ $dir ];
			$is_exact_db_dir = true;
		} elseif ( '' !== $dir && isset( $stripped_db_folders[ $dir ] ) ) {
			$candidate_dbs = $stripped_db_folders[ $dir ];
		}

		if ( ! empty( $candidate_dbs ) ) {
			$owned_by_sibling_page = false;
			if ( ! $is_exact_db_dir ) {
				if ( isset( $raw_exact_page_folders[ $dir ] ) ) {
					$owned_by_sibling_page = true;
				} elseif ( isset( $raw_stripped_page_folders[ $dir ] ) ) {
					foreach ( $raw_stripped_page_folders[ $dir ] as $sib_idx ) {
						if ( isset( $raw_page_links[ $sib_idx ][ $raw_page['path'] ] ) ) {
							$owned_by_sibling_page = true;
							break;
						}
					}
				}
			}

			if ( ! $owned_by_sibling_page ) {
				$db_matches = array();
				foreach ( $candidate_dbs as $db_idx ) {
					$match = wp_mem_transfer_match_notion_db_row(
						$raw_page,
						$databases[ $db_idx ],
						$consumed_db_rows[ $db_idx ] ?? array()
					);
					if ( null !== $match ) {
						$db_matches[] = array(
							'dbIndex' => $db_idx,
							'match'   => $match,
						);
					}
				}

				if ( ! empty( $db_matches ) ) {
					usort(
						$db_matches,
						function ( $a, $b ) {
							return $b['match']['score'] <=> $a['match']['score'];
						}
					);

					$top_score   = $db_matches[0]['match']['score'];
					$tied_top_db = array_filter(
						$db_matches,
						function ( $entry ) use ( $top_score ) {
							return $entry['match']['score'] === $top_score;
						}
					);

					if ( 1 === count( $tied_top_db ) ) {
						$winner_db  = $db_matches[0]['dbIndex'];
						$winner_row = $db_matches[0]['match']['rowIndex'];
						$parsed_row = $db_matches[0]['match']['parsed'];

						$consumed_db_rows[ $winner_db ][ $winner_row ] = true;
						$record_pages[]                                = array(
							'path'              => $raw_page['path'],
							'dbIndex'           => $winner_db,
							'rowIndex'          => $winner_row,
							'title'             => $raw_page['title'],
							'notionId'          => $raw_page['notionId'],
							'folderKey'         => $raw_page['folderKey'],
							'strippedFolderKey' => $raw_page['strippedFolderKey'],
							'bodyMarkdown'      => $parsed_row['body'],
						);
						continue;
					}

					$warnings[] = array(
						'code'    => 'ambiguous_database_row',
						'path'    => $raw_page['path'],
						'message' => sprintf(
							/* translators: %s: archive entry path */
							__( 'Skipped database row page %s because multiple same-name databases share its folder.', 'wp-mem' ),
							$raw_page['path']
						),
					);
					$ambiguous_row_folders[ $raw_page['folderKey'] ]         = true;
					$ambiguous_row_folders[ $raw_page['strippedFolderKey'] ] = true;
					continue;
				}

				// Detect orphan Notion database row Markdown files (e.g. filtered CSV without `_all.csv`).
				$looks_like_db_row = $is_exact_db_dir && null !== $raw_page['notionId'];
				if ( ! $looks_like_db_row && null !== $raw_page['notionId'] ) {
					foreach ( $candidate_dbs as $db_idx ) {
						$probe = wp_mem_transfer_parse_notion_row_markdown( $raw_page['content'], $databases[ $db_idx ]['columns'] );
						if ( $probe['matchedPropertyCount'] > 0 ) {
							$looks_like_db_row = true;
							break;
						}
					}
				}

				if ( $looks_like_db_row ) {
					$db_label   = $databases[ $candidate_dbs[0] ]['title'];
					$warnings[] = array(
						'code'    => 'unmatched_database_row',
						'path'    => $raw_page['path'],
						'message' => sprintf(
							/* translators: 1: archive entry path, 2: database title */
							__( 'Skipped %1$s because it matches no row in database "%2$s".', 'wp-mem' ),
							$raw_page['path'],
							$db_label
						),
					);
					$unmatched_row_folders[ $raw_page['folderKey'] ]         = true;
					$unmatched_row_folders[ $raw_page['strippedFolderKey'] ] = true;
					continue;
				}
			}
		}

		$pages[] = $raw_page;
	}

	// Pass 4: Build standalone page folder indices and resolve hierarchy & ownership.
	$exact_folder_to_page    = array();
	$stripped_folder_to_page = array();
	$page_links_by_path      = array();
	foreach ( $pages as $p ) {
		$exact_folder_to_page[ $p['folderKey'] ]             = $p['path'];
		$stripped_folder_to_page[ $p['strippedFolderKey'] ][] = $p['path'];
		$linked                                              = array();
		foreach ( wp_mem_transfer_extract_markdown_targets( $p['bodyMarkdown'] ) as $raw_target ) {
			$resolved = wp_mem_transfer_resolve_archive_target( $p['path'], $raw_target );
			if ( null !== $resolved ) {
				$linked[ $resolved ] = true;
			}
		}
		$page_links_by_path[ $p['path'] ] = $linked;
	}

	$exact_folder_to_record    = array();
	$stripped_folder_to_record = array();
	$record_by_path            = array();
	$record_links_by_path      = array();
	$claimed_record_notion_ids = array();
	foreach ( $record_pages as $rp ) {
		$exact_folder_to_record[ $rp['folderKey'] ][]          = $rp['path'];
		$stripped_folder_to_record[ $rp['strippedFolderKey'] ][] = $rp['path'];
		$record_by_path[ $rp['path'] ]                         = $rp;
		if ( null !== $rp['notionId'] ) {
			$claimed_record_notion_ids[ $rp['dbIndex'] ][ $rp['rowIndex'] ] = $rp['notionId'];
		}
		$linked = array();
		foreach ( wp_mem_transfer_extract_markdown_targets( $rp['bodyMarkdown'] ) as $raw_target ) {
			$resolved = wp_mem_transfer_resolve_archive_target( $rp['path'], $raw_target );
			if ( null !== $resolved ) {
				$linked[ $resolved ] = true;
			}
		}
		$record_links_by_path[ $rp['path'] ] = $linked;
	}

	$resolve_owner_page = function ( $item_path, $dir, $warn_on_unresolved ) use (
		$exact_folder_to_page,
		$stripped_folder_to_page,
		$page_links_by_path,
		$exact_folder_to_record,
		$stripped_folder_to_record,
		$record_by_path,
		$record_links_by_path,
		$claimed_record_notion_ids,
		$exact_db_folders,
		$stripped_db_folders,
		$ambiguous_row_folders,
		$unmatched_row_folders,
		$databases,
		&$warnings
	) {
		if ( '' === $dir ) {
			return null;
		}
		if ( isset( $exact_folder_to_page[ $dir ] ) ) {
			return $exact_folder_to_page[ $dir ];
		}
		if ( isset( $stripped_folder_to_page[ $dir ] ) ) {
			$candidates = $stripped_folder_to_page[ $dir ];
			if ( 1 === count( $candidates ) ) {
				return $candidates[0];
			}
			$linking = array();
			foreach ( $candidates as $cand_path ) {
				if ( isset( $page_links_by_path[ $cand_path ][ $item_path ] ) ) {
					$linking[] = $cand_path;
				}
			}
			if ( 1 === count( $linking ) ) {
				return $linking[0];
			}
			if ( $warn_on_unresolved ) {
				$warnings[] = array(
					'code'    => 'ambiguous_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: ambiguous folder path */
						__( 'Imported %1$s at top level because multiple sibling pages share folder "%2$s".', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
			}
			return null;
		}

		if ( ! $warn_on_unresolved ) {
			return null;
		}

		// WordPress's `page` hierarchy only supports `page` parents (non-hierarchical
		// `wp_mem_record` and `wp_mem_db` posts cannot be a page's `post_parent`).
		// Detect children placed under database records, databases, or missing/ambiguous
		// folders so preview and import report the exact affected source path consistently.
		$record_candidates = array();
		if ( isset( $exact_folder_to_record[ $dir ] ) ) {
			$record_candidates = $exact_folder_to_record[ $dir ];
		} elseif ( isset( $stripped_folder_to_record[ $dir ] ) ) {
			$record_candidates = $stripped_folder_to_record[ $dir ];
		}

		if ( ! empty( $record_candidates ) ) {
			$matched_record_path = null;
			if ( 1 === count( $record_candidates ) ) {
				$matched_record_path = $record_candidates[0];
			} else {
				$linking_records = array();
				foreach ( $record_candidates as $rec_path ) {
					if ( isset( $record_links_by_path[ $rec_path ][ $item_path ] ) ) {
						$linking_records[] = $rec_path;
					}
				}
				if ( 1 === count( $linking_records ) ) {
					$matched_record_path = $linking_records[0];
				}
			}

			if ( null !== $matched_record_path ) {
				$rec      = $record_by_path[ $matched_record_path ];
				$db_title = $databases[ $rec['dbIndex'] ]['title'];
				$warnings[] = array(
					'code'    => 'unsupported_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: database record title, 3: database title */
						__( 'Imported %1$s at top level because WordPress pages cannot nest under database record "%2$s" in "%3$s".', 'wp-mem' ),
						$item_path,
						$rec['title'],
						$db_title
					),
				);
			} else {
				$warnings[] = array(
					'code'    => 'ambiguous_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: ambiguous record folder path */
						__( 'Imported %1$s at top level because multiple database records share folder "%2$s".', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
			}
			return null;
		}

		$parent_of_dir = ( '.' === dirname( $dir ) ) ? '' : dirname( $dir );
		$parent_dbs    = array();
		if ( '' !== $parent_of_dir && isset( $exact_db_folders[ $parent_of_dir ] ) ) {
			$parent_dbs = $exact_db_folders[ $parent_of_dir ];
		} elseif ( '' !== $parent_of_dir && isset( $stripped_db_folders[ $parent_of_dir ] ) ) {
			$parent_dbs = $stripped_db_folders[ $parent_of_dir ];
		}

		if ( ! empty( $parent_dbs ) ) {
			if ( isset( $ambiguous_row_folders[ $dir ] ) ) {
				$warnings[] = array(
					'code'    => 'ambiguous_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: ambiguous record folder path */
						__( 'Imported %1$s at top level because multiple database records share folder "%2$s".', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
				return null;
			}

			if ( isset( $unmatched_row_folders[ $dir ] ) ) {
				$warnings[] = array(
					'code'    => 'missing_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: missing parent folder path */
						__( 'Imported %1$s at top level because parent folder "%2$s" has no matching page or database record in the archive.', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
				return null;
			}

			$dir_base        = wp_basename( $dir );
			$parsed_dir_base = wp_mem_transfer_parse_notion_stem( $dir_base, false );
			$dir_title_key   = wp_mem_transfer_normalize_match_title( $parsed_dir_base['base'] );
			$dir_clean_key   = wp_mem_transfer_normalize_match_title( wp_mem_transfer_clean_title( $dir_base ) );
			$csv_row_matches = array();

			foreach ( $parent_dbs as $db_idx ) {
				$db = $databases[ $db_idx ];
				if ( empty( $db['columns'] ) || empty( $db['rows'] ) ) {
					continue;
				}
				$title_col = $db['columns'][0];
				foreach ( $db['rows'] as $row_idx => $row ) {
					if (
						null !== $parsed_dir_base['notionId'] &&
						isset( $claimed_record_notion_ids[ $db_idx ][ $row_idx ] ) &&
						$claimed_record_notion_ids[ $db_idx ][ $row_idx ] !== $parsed_dir_base['notionId']
					) {
						continue;
					}
					$raw_row_title = trim( (string) ( $row[ $title_col ] ?? '' ) );
					$row_title_key = wp_mem_transfer_normalize_match_title( $raw_row_title );
					$matched       = ( '' === $raw_row_title && 'untitled' === $dir_title_key )
						|| ( '' !== $raw_row_title && ( $row_title_key === $dir_title_key || $row_title_key === $dir_clean_key ) );
					if ( $matched ) {
						$csv_row_matches[] = array(
							'dbIndex' => $db_idx,
							'title'   => '' !== $raw_row_title ? $raw_row_title : __( 'Untitled', 'wp-mem' ),
						);
					}
				}
			}

			if ( 1 === count( $csv_row_matches ) ) {
				$match_row  = $csv_row_matches[0];
				$warnings[] = array(
					'code'    => 'unsupported_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: database record title, 3: database title */
						__( 'Imported %1$s at top level because WordPress pages cannot nest under database record "%2$s" in "%3$s".', 'wp-mem' ),
						$item_path,
						$match_row['title'],
						$databases[ $match_row['dbIndex'] ]['title']
					),
				);
			} elseif ( count( $csv_row_matches ) > 1 ) {
				$warnings[] = array(
					'code'    => 'ambiguous_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: ambiguous record folder path */
						__( 'Imported %1$s at top level because multiple database records share folder "%2$s".', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
			} else {
				$warnings[] = array(
					'code'    => 'missing_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: missing parent folder path */
						__( 'Imported %1$s at top level because parent folder "%2$s" has no matching page or database record in the archive.', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
			}
			return null;
		}

		$direct_dbs = array();
		if ( isset( $exact_db_folders[ $dir ] ) ) {
			$direct_dbs = $exact_db_folders[ $dir ];
		} elseif ( isset( $stripped_db_folders[ $dir ] ) ) {
			$direct_dbs = $stripped_db_folders[ $dir ];
		}

		if ( ! empty( $direct_dbs ) ) {
			if ( 1 === count( $direct_dbs ) ) {
				$warnings[] = array(
					'code'    => 'unsupported_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: database title */
						__( 'Imported %1$s at top level because WordPress pages cannot nest under database "%2$s".', 'wp-mem' ),
						$item_path,
						$databases[ $direct_dbs[0] ]['title']
					),
				);
			} else {
				$warnings[] = array(
					'code'    => 'ambiguous_parent',
					'path'    => $item_path,
					'message' => sprintf(
						/* translators: 1: child archive path, 2: ambiguous database folder path */
						__( 'Imported %1$s at top level because multiple databases share folder "%2$s".', 'wp-mem' ),
						$item_path,
						$dir
					),
				);
			}
			return null;
		}

		$has_known_ancestor = false;
		$cursor             = $parent_of_dir;
		while ( '' !== $cursor ) {
			if (
				isset( $exact_folder_to_page[ $cursor ] ) ||
				isset( $stripped_folder_to_page[ $cursor ] ) ||
				isset( $exact_folder_to_record[ $cursor ] ) ||
				isset( $stripped_folder_to_record[ $cursor ] ) ||
				isset( $exact_db_folders[ $cursor ] ) ||
				isset( $stripped_db_folders[ $cursor ] )
			) {
				$has_known_ancestor = true;
				break;
			}
			$slash  = strrpos( $cursor, '/' );
			$cursor = ( false === $slash ) ? '' : substr( $cursor, 0, $slash );
		}

		$dir_has_notion_id = null !== wp_mem_transfer_parse_notion_stem( wp_basename( $dir ), false )['notionId'];
		if ( $has_known_ancestor || $dir_has_notion_id ) {
			$warnings[] = array(
				'code'    => 'missing_parent',
				'path'    => $item_path,
				'message' => sprintf(
					/* translators: 1: child archive path, 2: missing parent folder path */
					__( 'Imported %1$s at top level because parent folder "%2$s" has no matching page or database record in the archive.', 'wp-mem' ),
					$item_path,
					$dir
				),
			);
		}
		return null;
	};

	foreach ( $pages as &$page ) {
		$page['parentPath'] = $resolve_owner_page( $page['path'], $page['parentDir'], true );
	}
	unset( $page );

	foreach ( $databases as &$db ) {
		$db['parentPath'] = $resolve_owner_page( $db['path'], $db['parentDir'], false );
	}
	unset( $db );

	foreach ( $assets as &$asset ) {
		$owner_page   = null;
		$owner_record = null;
		$cursor       = $asset['parentDir'];

		while ( '' !== $cursor ) {
			$owner_page = $resolve_owner_page( $asset['path'], $cursor, false );
			if ( null !== $owner_page ) {
				break;
			}
			$record_matches = array();
			if ( isset( $exact_folder_to_record[ $cursor ] ) ) {
				$record_matches = $exact_folder_to_record[ $cursor ];
			} elseif ( isset( $stripped_folder_to_record[ $cursor ] ) ) {
				$record_matches = $stripped_folder_to_record[ $cursor ];
			}
			if ( ! empty( $record_matches ) ) {
				if ( 1 === count( $record_matches ) ) {
					$owner_record = $record_matches[0];
				} else {
					$linking_records = array();
					foreach ( $record_matches as $rec_path ) {
						if ( isset( $record_links_by_path[ $rec_path ][ $asset['path'] ] ) ) {
							$linking_records[] = $rec_path;
						}
					}
					if ( 1 === count( $linking_records ) ) {
						$owner_record = $linking_records[0];
					}
				}
				break;
			}
			$slash  = strrpos( $cursor, '/' );
			$cursor = ( false === $slash ) ? '' : substr( $cursor, 0, $slash );
		}

		if ( null === $owner_page && null === $owner_record ) {
			$linking_pages = array();
			foreach ( $page_links_by_path as $page_path => $linked_targets ) {
				if ( isset( $linked_targets[ $asset['path'] ] ) ) {
					$linking_pages[] = $page_path;
				}
			}
			$linking_records = array();
			foreach ( $record_links_by_path as $rec_path => $linked_targets ) {
				if ( isset( $linked_targets[ $asset['path'] ] ) ) {
					$linking_records[] = $rec_path;
				}
			}
			if ( 1 === count( $linking_pages ) && empty( $linking_records ) ) {
				$owner_page = $linking_pages[0];
			} elseif ( empty( $linking_pages ) && 1 === count( $linking_records ) ) {
				$owner_record = $linking_records[0];
			}
		}

		$asset['ownerPagePath']   = $owner_page;
		$asset['ownerRecordPath'] = $owner_record;
	}
	unset( $asset );

	// Pass 5: Build complete known-target index (including database `_all.csv` aliases & record pages)
	// and validate links identically for preview and import.
	$known_paths       = array();
	$page_id_counts    = array();
	$record_id_counts  = array();
	$db_id_counts      = array();
	$unique_page_by_id = array();
	$unique_rec_by_id  = array();
	$unique_db_by_id   = array();

	foreach ( $pages as $p ) {
		$known_paths[ $p['path'] ] = 'page';
		if ( null !== $p['notionId'] ) {
			$page_id_counts[ $p['notionId'] ] = ( $page_id_counts[ $p['notionId'] ] ?? 0 ) + 1;
		}
	}
	foreach ( $pages as $p ) {
		if ( null !== $p['notionId'] && 1 === ( $page_id_counts[ $p['notionId'] ] ?? 0 ) ) {
			$unique_page_by_id[ $p['notionId'] ] = $p['path'];
		}
	}

	foreach ( $record_pages as $rp ) {
		$known_paths[ $rp['path'] ] = 'record';
		if ( null !== $rp['notionId'] ) {
			$record_id_counts[ $rp['notionId'] ] = ( $record_id_counts[ $rp['notionId'] ] ?? 0 ) + 1;
		}
	}
	foreach ( $record_pages as $rp ) {
		if ( null !== $rp['notionId'] && 1 === ( $record_id_counts[ $rp['notionId'] ] ?? 0 ) ) {
			$unique_rec_by_id[ $rp['notionId'] ] = $rp['path'];
		}
	}

	foreach ( $databases as $d ) {
		foreach ( $d['aliasPaths'] as $alias_path ) {
			$known_paths[ $alias_path ] = 'database';
		}
		if ( null !== $d['notionId'] ) {
			$db_id_counts[ $d['notionId'] ] = ( $db_id_counts[ $d['notionId'] ] ?? 0 ) + 1;
		}
	}
	foreach ( $databases as $d ) {
		if ( null !== $d['notionId'] && 1 === ( $db_id_counts[ $d['notionId'] ] ?? 0 ) ) {
			$unique_db_by_id[ $d['notionId'] ] = $d['path'];
		}
	}

	foreach ( $assets as $a ) {
		$known_paths[ $a['path'] ] = 'asset';
	}

	// Shared by preview and import, in both the workspace and the Abilities API.
	if ( $assets && function_exists( 'wp_mem_media_uses_wpcom_uploads' ) && wp_mem_media_uses_wpcom_uploads() && current_user_can( 'upload_files' ) ) {
		$warnings[] = array(
			'code'    => 'public_media_url',
			'message' => wp_mem_media_upload_warning(),
		);
	}

	if ( ! $include_contents ) {
		$validate_links = function ( $source_path, $markdown ) use (
			$known_paths,
			$unique_page_by_id,
			$unique_rec_by_id,
			$unique_db_by_id,
			&$warnings
		) {
			foreach ( wp_mem_transfer_extract_markdown_targets( $markdown ) as $raw_target ) {
				$detail = wp_mem_transfer_resolve_archive_target_detail( $source_path, $raw_target );
				if ( 'external' === $detail['kind'] ) {
					continue;
				}
				if ( 'local' === $detail['kind'] ) {
					$resolved = $detail['path'];
					if ( isset( $known_paths[ $resolved ] ) ) {
						continue;
					}
					if ( null !== wp_mem_transfer_lookup_notion_id_target( $resolved, $unique_page_by_id, $unique_rec_by_id, $unique_db_by_id ) ) {
						continue;
					}
					$target_label = $resolved;
				} else {
					$target_label = $detail['rawTarget'];
				}

				$warnings[] = array(
					'code'    => 'missing_target',
					'path'    => $source_path,
					'target'  => sanitize_text_field( $target_label ),
					'message' => sprintf(
						/* translators: 1: missing target path, 2: source markdown file path */
						__( 'Unresolved reference "%1$s" in %2$s.', 'wp-mem' ),
						$target_label,
						$source_path
					),
				);
			}
		};

		$preview_pages = array();
		foreach ( $pages as $page ) {
			$validate_links( $page['path'], $page['bodyMarkdown'] );
			$preview_pages[] = array(
				'path'       => $page['path'],
				'title'      => $page['title'],
				'parentPath' => $page['parentPath'],
				'depth'      => $page['depth'],
			);
		}
		foreach ( $record_pages as $rp ) {
			if ( '' !== $rp['bodyMarkdown'] ) {
				$validate_links( $rp['path'], $rp['bodyMarkdown'] );
			}
		}

		return array(
			'pages'     => $preview_pages,
			'databases' => array_map(
				function ( $d ) {
					return array(
						'path'     => $d['path'],
						'title'    => $d['title'],
						'columns'  => $d['columns'],
						'rowCount' => $d['rowCount'],
					);
				},
				$databases
			),
			'assets'    => array_map(
				function ( $a ) {
					return array(
						'path'      => $a['path'],
						'fileName'  => $a['fileName'],
						'mimeType'  => $a['mimeType'],
						'sizeBytes' => $a['sizeBytes'],
					);
				},
				$assets
			),
			'warnings'  => $warnings,
		);
	}

	return array(
		'pages'       => $pages,
		'databases'   => $databases,
		'recordPages' => $record_pages,
		'assets'      => $assets,
		'warnings'    => $warnings,
	);
}

/**
 * Sideload a validated binary asset into the WordPress Media Library safely.
 *
 * @param array $asset     Asset descriptor with fileName, mimeType, bytes.
 * @param int   $parent_id Owning page post ID.
 * @return array|WP_Error
 */
function wp_mem_transfer_sideload_asset( $asset, $parent_id = 0 ) {
	if ( ! current_user_can( 'upload_files' ) ) {
		return new WP_Error( 'wp_mem_cannot_upload', __( 'Your account does not have permission to upload media attachments.', 'wp-mem' ) );
	}

	if ( ! function_exists( 'media_handle_sideload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$tmp = wp_tempnam( $asset['fileName'] );
	if ( ! $tmp ) {
		return new WP_Error( 'wp_mem_temp_failed', __( 'Could not create temporary file for media upload.', 'wp-mem' ) );
	}

	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes extracted media bytes to a wp_tempnam() local temp file for sideloading.
		$written = file_put_contents( $tmp, $asset['bytes'] );
		if ( false === $written ) {
			return new WP_Error( 'wp_mem_temp_write_failed', __( 'Could not write media bytes to temporary file.', 'wp-mem' ) );
		}

		$file_array = array(
			'name'     => sanitize_file_name( $asset['fileName'] ),
			'type'     => $asset['mimeType'],
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => strlen( $asset['bytes'] ),
		);

		$parent_id     = max( 0, (int) $parent_id );
		$uses_wpcom    = function_exists( 'wp_mem_media_uses_wpcom_uploads' ) && wp_mem_media_uses_wpcom_uploads();
		$force_private = ( 0 === $parent_id && ! $uses_wpcom );
		$att_id        = function_exists( 'wp_mem_media_with_private_upload' )
			? wp_mem_media_with_private_upload(
				$parent_id,
				static fn() => media_handle_sideload( $file_array, $parent_id ),
				$force_private
			)
			: media_handle_sideload( $file_array, $parent_id );
		if ( is_wp_error( $att_id ) ) {
			return $att_id;
		}

		return array(
			'id'        => (int) $att_id,
			'url'       => wp_get_attachment_url( $att_id ),
			'fileName'  => $asset['fileName'],
			'mimeType'  => $asset['mimeType'],
			'sizeBytes' => $asset['sizeBytes'],
		);
	} finally {
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
	}
}

/**
 * REST handler: POST /wp-mem/v1/transfer/preview
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_preview( WP_REST_Request $request ) {
	$upload = wp_mem_transfer_extract_upload( $request );
	if ( is_wp_error( $upload ) ) {
		return $upload;
	}

	$kind = $upload['kind'];

	if ( 'markdown' === $kind ) {
		$title     = wp_mem_transfer_extract_md_title( $upload['content'], $upload['filename'] );
		$body_md   = wp_mem_transfer_strip_leading_md_title( $upload['content'] );
		$converted = wp_mem_transfer_markdown_to_blocks( $body_md );
		$warnings  = isset( $converted['warnings'] ) && is_array( $converted['warnings'] ) ? $converted['warnings'] : array();
		$rendered  = function_exists( 'do_blocks' ) ? do_blocks( $converted['blocks'] ) : $converted['blocks'];
		return rest_ensure_response(
			array(
				'kind'         => 'markdown',
				'filename'     => $upload['filename'],
				'title'        => $title,
				'blockCount'   => $converted['blockCount'],
				'previewHtml'  => wp_mem_transfer_sanitize_export_html( $rendered ),
				'warnings'     => $warnings,
				'warningCount' => count( $warnings ),
			)
		);
	}

	if ( 'text' === $kind ) {
		$title     = wp_mem_transfer_clean_title( $upload['filename'] );
		$converted = wp_mem_transfer_plaintext_to_blocks( $upload['content'] );
		$rendered  = function_exists( 'do_blocks' ) ? do_blocks( $converted['blocks'] ) : $converted['blocks'];
		return rest_ensure_response(
			array(
				'kind'         => 'text',
				'filename'     => $upload['filename'],
				'title'        => $title,
				'blockCount'   => $converted['blockCount'],
				'previewHtml'  => wp_mem_transfer_sanitize_export_html( $rendered ),
				'warnings'     => array(),
				'warningCount' => 0,
			)
		);
	}

	if ( 'csv' === $kind ) {
		$parsed = wp_mem_transfer_parse_csv( $upload['content'] );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$inferred  = wp_mem_transfer_infer_column_types( $parsed['headers'], $parsed['rows'] );
		$raw_types = $request->get_param( 'columnTypes' );
		$effective = wp_mem_transfer_resolve_csv_column_types( $parsed['headers'], $parsed['rows'], $raw_types );
		if ( is_wp_error( $effective ) ) {
			return $effective;
		}
		$evaluated = wp_mem_transfer_evaluate_csv( $parsed['headers'], $parsed['rows'], $effective );
		return rest_ensure_response(
			array(
				'kind'          => 'csv',
				'filename'      => $upload['filename'],
				'title'         => wp_mem_transfer_clean_title( $upload['filename'] ),
				'headers'       => $parsed['headers'],
				'inferredTypes' => $inferred,
				'columnTypes'   => $effective,
				'sampleRows'    => array_slice( $parsed['rows'], 0, 10 ),
				'totalRows'     => count( $parsed['rows'] ),
				'errors'        => $evaluated['errors'],
				'errorCount'    => count( $evaluated['errors'] ),
				'warnings'      => $evaluated['warnings'],
				'warningCount'  => count( $evaluated['warnings'] ),
			)
		);
	}

	if ( 'zip' === $kind ) {
		$inspected = wp_mem_transfer_inspect_zip( $upload['tmp_path'], false );
		if ( is_wp_error( $inspected ) ) {
			return $inspected;
		}
		return rest_ensure_response(
			array(
				'kind'           => 'zip',
				'filename'       => $upload['filename'],
				'pages'          => $inspected['pages'],
				'databases'      => $inspected['databases'],
				'assets'         => $inspected['assets'],
				'warnings'       => $inspected['warnings'],
				'canUploadFiles' => current_user_can( 'upload_files' ),
			)
		);
	}

	return new WP_Error( 'wp_mem_unsupported_file', __( 'Unsupported import format.', 'wp-mem' ), array( 'status' => 400 ) );
}

/**
 * REST handler: POST /wp-mem/v1/transfer/import
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_import( WP_REST_Request $request ) {
	$upload = wp_mem_transfer_extract_upload( $request );
	if ( is_wp_error( $upload ) ) {
		return $upload;
	}

	$parent_id = (int) $request->get_param( 'parentId' );
	if ( $parent_id > 0 ) {
		$parent_post = get_post( $parent_id );
		if (
			! ( $parent_post instanceof WP_Post ) ||
			'page' !== $parent_post->post_type ||
			(int) get_post_meta( $parent_post->ID, '_wp_mem_db', true ) > 0 ||
			in_array( $parent_post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ||
			! current_user_can( 'edit_post', $parent_post->ID )
		) {
			return new WP_Error( 'wp_mem_invalid_parent', __( 'You do not have permission to import under the selected parent page.', 'wp-mem' ), array( 'status' => 403 ) );
		}
	} else {
		$parent_id = 0;
	}

	$post_status    = wp_mem_transfer_resolve_import_status( $request->get_param( 'status' ) );
	$raw_title_arg  = $request->get_param( 'title' );
	$explicit_title = is_string( $raw_title_arg ) ? trim( wp_mem_transfer_sanitize_literal_text( $raw_title_arg, false ) ) : '';
	$kind           = $upload['kind'];

	if ( 'markdown' === $kind || 'text' === $kind ) {
		$title     = '' !== $explicit_title
			? $explicit_title
			: ( 'markdown' === $kind
				? wp_mem_transfer_extract_md_title( $upload['content'], $upload['filename'] )
				: wp_mem_transfer_clean_title( $upload['filename'] ) );
		$converted = ( 'markdown' === $kind )
			? wp_mem_transfer_markdown_to_blocks( wp_mem_transfer_strip_leading_md_title( $upload['content'] ) )
			: wp_mem_transfer_plaintext_to_blocks( $upload['content'] );
		$warnings  = isset( $converted['warnings'] ) && is_array( $converted['warnings'] ) ? $converted['warnings'] : array();

		$page_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_title'   => $title,
					'post_content' => $converted['blocks'],
					'post_status'  => $post_status,
					'post_parent'  => $parent_id,
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);

		if ( is_wp_error( $page_id ) ) {
			return $page_id;
		}

		return rest_ensure_response(
			array(
				'kind'         => $kind,
				'page'         => array(
					'id'         => (int) $page_id,
					'title'      => $title,
					'status'     => $post_status,
					'blockCount' => $converted['blockCount'],
				),
				'warnings'     => $warnings,
				'warningCount' => count( $warnings ),
			)
		);
	}

	if ( 'csv' === $kind ) {
		$parsed = wp_mem_transfer_parse_csv( $upload['content'] );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$column_types = wp_mem_transfer_resolve_csv_column_types(
			$parsed['headers'],
			$parsed['rows'],
			$request->get_param( 'columnTypes' )
		);
		if ( is_wp_error( $column_types ) ) {
			return $column_types;
		}

		$title  = '' !== $explicit_title ? $explicit_title : wp_mem_transfer_clean_title( $upload['filename'] );
		$result = wp_mem_transfer_create_csv_database(
			$title,
			$parsed['headers'],
			$parsed['rows'],
			$column_types,
			$parent_id,
			$post_status
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'kind'          => 'csv',
				'database'      => $result['database'],
				'importedCount' => $result['importedCount'],
				'rejectedCount' => $result['rejectedCount'],
				'records'       => $result['records'],
				'errors'        => $result['errors'],
				'errorCount'    => $result['errorCount'],
				'warnings'      => $result['warnings'],
				'warningCount'  => $result['warningCount'],
			)
		);
	}

	if ( 'zip' === $kind ) {
		$inspected = wp_mem_transfer_inspect_zip( $upload['tmp_path'], true );
		if ( is_wp_error( $inspected ) ) {
			return $inspected;
		}

		$warnings           = $inspected['warnings'];
		$path_to_page_id    = array();
		$path_to_record_id  = array();
		$path_to_db_id      = array();
		$path_to_asset      = array();
		$skipped_asset_path = array();
		$created_pages      = array();
		$created_dbs        = array();
		$created_assets     = array();
		$db_record_row_maps = array();

		// Pass 1: Create standalone pages in parent-before-child order so hierarchy is preserved.
		foreach ( $inspected['pages'] as $page ) {
			$resolved_parent = $parent_id;
			if ( null !== $page['parentPath'] && isset( $path_to_page_id[ $page['parentPath'] ] ) ) {
				$resolved_parent = $path_to_page_id[ $page['parentPath'] ];
			}

			$new_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'page',
						'post_title'   => $page['title'],
						'post_content' => '',
						'post_status'  => $post_status,
						'post_parent'  => $resolved_parent,
						'post_author'  => get_current_user_id(),
					)
				),
				true
			);

			if ( is_wp_error( $new_id ) ) {
				$warnings[] = array(
					'code'    => 'page_create_failed',
					'path'    => $page['path'],
					'message' => $new_id->get_error_message(),
				);
				continue;
			}

			$path_to_page_id[ $page['path'] ] = (int) $new_id;
			$created_pages[]                  = array(
				'id'       => (int) $new_id,
				'title'    => $page['title'],
				'parentId' => (int) $resolved_parent,
				'path'     => $page['path'],
			);
		}

		// Create deduplicated databases from CSV entries.
		foreach ( $inspected['databases'] as $db_idx => $db ) {
			$db_parent = ( null !== $db['parentPath'] && isset( $path_to_page_id[ $db['parentPath'] ] ) )
				? $path_to_page_id[ $db['parentPath'] ]
				: $parent_id;
			$inferred  = wp_mem_transfer_infer_column_types( $db['columns'], $db['rows'] );
			$res       = wp_mem_transfer_create_csv_database(
				$db['title'],
				$db['columns'],
				$db['rows'],
				$inferred,
				$db_parent,
				$post_status
			);

			if ( is_wp_error( $res ) ) {
				$warnings[] = array(
					'code'    => 'database_create_failed',
					'path'    => $db['path'],
					'message' => $res->get_error_message(),
				);
				continue;
			}

			foreach ( $db['aliasPaths'] as $alias_path ) {
				$path_to_db_id[ $alias_path ] = $res['database']['id'];
			}
			$db_record_row_maps[ $db_idx ] = $res['recordRowMap'] ?? array();

			foreach ( $res['errors'] as $csv_err ) {
				$warnings[] = array(
					'code'    => 'csv_row_rejected',
					'path'    => $db['path'],
					'message' => sprintf(
						/* translators: 1: row number, 2: column header, 3: reason */
						__( 'Row %1$d (%2$s): %3$s', 'wp-mem' ),
						(int) $csv_err['row'],
						$csv_err['column'],
						$csv_err['message']
					),
				);
			}

			$created_dbs[] = array(
				'id'            => $res['database']['id'],
				'title'         => $res['database']['title'],
				'importedCount' => $res['importedCount'],
				'rejectedCount' => $res['rejectedCount'],
				'path'          => $db['path'],
			);
		}

		// Map database row companion Markdown paths to their created wp_mem_record IDs.
		$record_pages = $inspected['recordPages'] ?? array();
		foreach ( $record_pages as $rp ) {
			$db_idx  = (int) $rp['dbIndex'];
			$row_idx = (int) $rp['rowIndex'];
			if ( isset( $db_record_row_maps[ $db_idx ][ $row_idx ] ) ) {
				$path_to_record_id[ $rp['path'] ] = (int) $db_record_row_maps[ $db_idx ][ $row_idx ];
			}
		}

		// Pass 2: Sideload permitted assets and attach them to their owning page or record.
		$can_upload = current_user_can( 'upload_files' );
		foreach ( $inspected['assets'] as $asset ) {
			if ( ! $can_upload ) {
				$skipped_asset_path[ $asset['path'] ] = true;
				$warnings[]                           = array(
					'code'    => 'upload_permission_denied',
					'path'    => $asset['path'],
					'message' => sprintf(
						/* translators: %s: asset path */
						__( 'Skipped attachment %s (upload_files capability required).', 'wp-mem' ),
						$asset['path']
					),
				);
				continue;
			}

			$owner_id = 0;
			if ( null !== $asset['ownerPagePath'] && isset( $path_to_page_id[ $asset['ownerPagePath'] ] ) ) {
				$owner_id = $path_to_page_id[ $asset['ownerPagePath'] ];
			} elseif ( null !== $asset['ownerRecordPath'] && isset( $path_to_record_id[ $asset['ownerRecordPath'] ] ) ) {
				$owner_id = $path_to_record_id[ $asset['ownerRecordPath'] ];
			} elseif ( $parent_id > 0 && ( ! function_exists( 'wp_mem_media_is_public_document' ) || ! wp_mem_media_is_public_document( $parent_id ) ) ) {
				$owner_id = $parent_id;
			}

			$uploaded = wp_mem_transfer_sideload_asset( $asset, $owner_id );
			if ( is_wp_error( $uploaded ) ) {
				$skipped_asset_path[ $asset['path'] ] = true;
				$warnings[]                           = array(
					'code'    => 'asset_upload_failed',
					'path'    => $asset['path'],
					'message' => $uploaded->get_error_message(),
				);
				continue;
			}

			$path_to_asset[ $asset['path'] ] = $uploaded['url'];
			$created_assets[]                = array(
				'id'        => $uploaded['id'],
				'url'       => $uploaded['url'],
				'fileName'  => $uploaded['fileName'],
				'mimeType'  => $uploaded['mimeType'],
				'sizeBytes' => $uploaded['sizeBytes'],
				'path'      => $asset['path'],
			);
		}

		// Build unique Notion 32-hex ID fallback maps for cross-file link resolution.
		$page_id_counts   = array();
		$record_id_counts = array();
		$db_id_counts     = array();
		$page_by_nid      = array();
		$record_by_nid    = array();
		$db_by_nid        = array();

		foreach ( $inspected['pages'] as $p ) {
			if ( null !== $p['notionId'] && isset( $path_to_page_id[ $p['path'] ] ) ) {
				$page_id_counts[ $p['notionId'] ] = ( $page_id_counts[ $p['notionId'] ] ?? 0 ) + 1;
			}
		}
		foreach ( $inspected['pages'] as $p ) {
			if ( null !== $p['notionId'] && isset( $path_to_page_id[ $p['path'] ] ) && 1 === ( $page_id_counts[ $p['notionId'] ] ?? 0 ) ) {
				$page_by_nid[ $p['notionId'] ] = $path_to_page_id[ $p['path'] ];
			}
		}

		foreach ( $record_pages as $rp ) {
			if ( null !== $rp['notionId'] && isset( $path_to_record_id[ $rp['path'] ] ) ) {
				$record_id_counts[ $rp['notionId'] ] = ( $record_id_counts[ $rp['notionId'] ] ?? 0 ) + 1;
			}
		}
		foreach ( $record_pages as $rp ) {
			if ( null !== $rp['notionId'] && isset( $path_to_record_id[ $rp['path'] ] ) && 1 === ( $record_id_counts[ $rp['notionId'] ] ?? 0 ) ) {
				$record_by_nid[ $rp['notionId'] ] = $path_to_record_id[ $rp['path'] ];
			}
		}

		foreach ( $inspected['databases'] as $d ) {
			if ( null !== $d['notionId'] && isset( $path_to_db_id[ $d['path'] ] ) ) {
				$db_id_counts[ $d['notionId'] ] = ( $db_id_counts[ $d['notionId'] ] ?? 0 ) + 1;
			}
		}
		foreach ( $inspected['databases'] as $d ) {
			if ( null !== $d['notionId'] && isset( $path_to_db_id[ $d['path'] ] ) && 1 === ( $db_id_counts[ $d['notionId'] ] ?? 0 ) ) {
				$db_by_nid[ $d['notionId'] ] = $path_to_db_id[ $d['path'] ];
			}
		}

		// Pass 3: Rewrite local links & images and persist sanitized block content
		// (using bodyMarkdown so the leading title H1 is never duplicated).
		$workspace_base = wp_mem_entry_workspace_url();
		$make_rewriter  = function ( $source_path ) use (
			$path_to_page_id,
			$path_to_record_id,
			$path_to_db_id,
			$path_to_asset,
			$skipped_asset_path,
			$page_by_nid,
			$record_by_nid,
			$db_by_nid,
			$workspace_base,
			&$warnings
		) {
			return function ( $raw_target ) use (
				$source_path,
				$path_to_page_id,
				$path_to_record_id,
				$path_to_db_id,
				$path_to_asset,
				$skipped_asset_path,
				$page_by_nid,
				$record_by_nid,
				$db_by_nid,
				$workspace_base,
				&$warnings
			) {
				$detail = wp_mem_transfer_resolve_archive_target_detail( $source_path, $raw_target );
				if ( 'external' === $detail['kind'] ) {
					return $raw_target;
				}
				if ( 'local' === $detail['kind'] ) {
					$resolved = $detail['path'];
					if ( isset( $path_to_page_id[ $resolved ] ) ) {
						return $workspace_base . '#/read/' . $path_to_page_id[ $resolved ];
					}
					if ( isset( $path_to_record_id[ $resolved ] ) ) {
						return $workspace_base . '#/read/' . $path_to_record_id[ $resolved ];
					}
					if ( isset( $path_to_db_id[ $resolved ] ) ) {
						return $workspace_base . '#/database/' . $path_to_db_id[ $resolved ];
					}
					if ( isset( $path_to_asset[ $resolved ] ) ) {
						return $path_to_asset[ $resolved ];
					}
					if ( isset( $skipped_asset_path[ $resolved ] ) ) {
						return $raw_target;
					}

					$fallback = wp_mem_transfer_lookup_notion_id_target( $resolved, $page_by_nid, $record_by_nid, $db_by_nid );
					if ( null !== $fallback ) {
						if ( 'database' === $fallback['kind'] ) {
							return $workspace_base . '#/database/' . $fallback['value'];
						}
						return $workspace_base . '#/read/' . $fallback['value'];
					}
					$target_label = $resolved;
				} else {
					$target_label = $detail['rawTarget'];
				}

				$warnings[] = array(
					'code'    => 'missing_target',
					'path'    => $source_path,
					'target'  => sanitize_text_field( $target_label ),
					'message' => sprintf(
						/* translators: 1: missing target path, 2: source markdown file path */
						__( 'Unresolved reference "%1$s" in %2$s.', 'wp-mem' ),
						$target_label,
						$source_path
					),
				);
				return $raw_target;
			};
		};

		foreach ( $inspected['pages'] as $page ) {
			if ( ! isset( $path_to_page_id[ $page['path'] ] ) ) {
				continue;
			}
			$page_id   = $path_to_page_id[ $page['path'] ];
			$converted = wp_mem_transfer_markdown_to_blocks( $page['bodyMarkdown'], $make_rewriter( $page['path'] ) );
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $page_id,
						'post_content' => $converted['blocks'],
					)
				)
			);
		}

		// Preserve non-empty body blocks from Notion database row Markdown files onto their wp_mem_record posts.
		foreach ( $record_pages as $rp ) {
			if ( '' === $rp['bodyMarkdown'] || ! isset( $path_to_record_id[ $rp['path'] ] ) ) {
				continue;
			}
			$record_id = $path_to_record_id[ $rp['path'] ];
			$converted = wp_mem_transfer_markdown_to_blocks( $rp['bodyMarkdown'], $make_rewriter( $rp['path'] ) );
			if ( '' !== $converted['blocks'] ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $record_id,
							'post_content' => $converted['blocks'],
						)
					)
				);
			}
		}

		return rest_ensure_response(
			array(
				'kind'      => 'zip',
				'pages'     => $created_pages,
				'databases' => $created_dbs,
				'assets'    => $created_assets,
				'warnings'  => $warnings,
			)
		);
	}

	return new WP_Error( 'wp_mem_unsupported_file', __( 'Unsupported import format.', 'wp-mem' ), array( 'status' => 400 ) );
}

/**
 * Collect permitted direct media attachments for a page.
 *
 * @param int $page_id Page post ID.
 * @return array[]
 */
function wp_mem_transfer_page_attachments( $page_id ) {
	$children = get_children(
		array(
			'post_parent' => (int) $page_id,
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'orderby'     => 'menu_order ID',
			'order'       => 'ASC',
			'numberposts' => 100,
		)
	);

	$list = array();
	foreach ( $children as $att ) {
		if ( ! ( $att instanceof WP_Post ) ) {
			continue;
		}
		if ( function_exists( 'wp_mem_permissions_can_access_attachment' ) && ! wp_mem_permissions_can_access_attachment( $att ) ) {
			continue;
		}
		$url = wp_get_attachment_url( $att->ID );
		if ( ! $url ) {
			continue;
		}
		$disk_file = get_attached_file( $att->ID );
		$fallback  = is_string( $disk_file ) && '' !== $disk_file ? wp_basename( $disk_file ) : wp_basename( $url );
		$list[] = array(
			'id'       => (int) $att->ID,
			'title'    => '' !== trim( $att->post_title ) ? $att->post_title : $fallback,
			'url'      => $url,
			'mimeType' => (string) $att->post_mime_type,
		);
	}

	return $list;
}

/**
 * Return the canonical stored title of a WordPress post for portable exports
 * (without WordPress `Private:` / `Protected:` prefixes or wptexturize substitutions).
 *
 * @param WP_Post|object|null $post Post object.
 * @return string
 */
function wp_mem_transfer_canonical_post_title( $post ) {
	$raw = ( is_object( $post ) && isset( $post->post_title ) ) ? (string) $post->post_title : '';
	$raw = str_replace( "\0", '', $raw );
	if ( is_object( $post ) && isset( $post->post_type ) && 'wp_mem_record' === $post->post_type ) {
		$title = $raw;
	} else {
		$title = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	$title = trim( $title );
	return '' !== $title ? $title : __( 'Untitled', 'wp-mem' );
}

/**
 * Wrap inline code in a backtick fence that safely avoids embedded backticks.
 *
 * @param string $code Raw code text.
 * @return string
 */
function wp_mem_transfer_md_wrap_inline_code( $code ) {
	$code = (string) $code;
	$max  = 0;
	if ( preg_match_all( '/`+/', $code, $matches ) ) {
		foreach ( $matches[0] as $run ) {
			$len = strlen( $run );
			if ( $len > $max ) {
				$max = $len;
			}
		}
	}
	$fence = str_repeat( '`', $max + 1 );
	$pad   = ( '' !== $code && ( '`' === $code[0] || '`' === $code[ strlen( $code ) - 1 ] || ( ' ' === $code[0] && ' ' === $code[ strlen( $code ) - 1 ] && '' !== trim( $code ) ) ) )
		? ' '
		: '';
	return $fence . $pad . $code . $pad . $fence;
}

/**
 * Wrap a multiline code block in a backtick fence longer than any run inside the code.
 *
 * @param string $code Raw code text.
 * @return string
 */
function wp_mem_transfer_md_wrap_code_block( $code ) {
	$code = trim( str_replace( array( "\r\n", "\r" ), "\n", (string) $code ), "\n" );
	$max  = 2;
	if ( preg_match_all( '/`{3,}/', $code, $matches ) ) {
		foreach ( $matches[0] as $run ) {
			$len = strlen( $run );
			if ( $len > $max ) {
				$max = $len;
			}
		}
	}
	$fence = str_repeat( '`', $max + 1 );
	return $fence . "\n" . $code . "\n" . $fence;
}

/**
 * Escape Markdown cell text for GFM pipe tables (explicit pipe escaping, single-line cell).
 *
 * @param string $cell Rendered inline Markdown for a table cell.
 * @return string
 */
function wp_mem_transfer_md_escape_table_cell( $cell ) {
	$cell = str_replace( array( "\r\n", "\r" ), "\n", (string) $cell );
	$cell = preg_replace( '/\s*\n\s*/', ' ', $cell );
	$cell = str_replace( '|', '\\|', (string) $cell );
	return trim( $cell );
}

/**
 * Extract column alignment (`left`, `center`, `right`, or `''`) from a DOM table cell.
 *
 * @param DOMElement $cell Table cell element.
 * @return string
 */
function wp_mem_transfer_dom_table_cell_align( DOMElement $cell ) {
	$data_align = strtolower( trim( $cell->getAttribute( 'data-align' ) ) );
	if ( in_array( $data_align, array( 'left', 'center', 'right' ), true ) ) {
		return $data_align;
	}
	$class = $cell->getAttribute( 'class' );
	if ( preg_match( '/\bhas-text-align-(left|center|right)\b/i', $class, $m ) ) {
		return strtolower( $m[1] );
	}
	$align = strtolower( trim( $cell->getAttribute( 'align' ) ) );
	if ( in_array( $align, array( 'left', 'center', 'right' ), true ) ) {
		return $align;
	}
	return '';
}

/**
 * Convert an HTML `<table>` DOMElement into a GFM pipe table with explicit delimiters and escaped cells.
 *
 * @param DOMElement $table Table DOM element.
 * @return string
 */
function wp_mem_transfer_dom_table_to_markdown( DOMElement $table ) {
	$header_rows = array();
	$body_rows   = array();
	$alignments  = array();

	$collect_tr = static function ( DOMElement $tr, $is_header_section ) use ( &$header_rows, &$body_rows, &$alignments ) {
		$cells       = array();
		$all_th      = true;
		$col_idx     = 0;
		foreach ( $tr->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType || ! ( $child instanceof DOMElement ) ) {
				continue;
			}
			$ctag = strtolower( $child->nodeName );
			if ( 'th' !== $ctag && 'td' !== $ctag ) {
				continue;
			}
			if ( 'th' !== $ctag ) {
				$all_th = false;
			}
			$cell_md = wp_mem_transfer_md_escape_table_cell(
				wp_mem_transfer_dom_children_to_markdown( $child, array( 'in_table_cell' => true ) )
			);
			$cells[] = $cell_md;
			$align   = wp_mem_transfer_dom_table_cell_align( $child );
			if ( '' !== $align && empty( $alignments[ $col_idx ] ) ) {
				$alignments[ $col_idx ] = $align;
			}
			$col_idx++;
		}
		if ( empty( $cells ) ) {
			return;
		}
		if ( $is_header_section || ( empty( $header_rows ) && empty( $body_rows ) && $all_th ) ) {
			$header_rows[] = $cells;
		} else {
			$body_rows[] = $cells;
		}
	};

	foreach ( $table->childNodes as $section ) {
		if ( XML_ELEMENT_NODE !== $section->nodeType || ! ( $section instanceof DOMElement ) ) {
			continue;
		}
		$stag = strtolower( $section->nodeName );
		if ( 'tr' === $stag ) {
			$collect_tr( $section, false );
		} elseif ( in_array( $stag, array( 'thead', 'tbody', 'tfoot' ), true ) ) {
			foreach ( $section->childNodes as $tr ) {
				if ( XML_ELEMENT_NODE === $tr->nodeType && $tr instanceof DOMElement && 'tr' === strtolower( $tr->nodeName ) ) {
					$collect_tr( $tr, 'thead' === $stag );
				}
			}
		}
	}

	if ( empty( $header_rows ) && empty( $body_rows ) ) {
		return '';
	}

	if ( empty( $header_rows ) ) {
		$header_rows[] = array_shift( $body_rows );
	}
	$head_row = array_shift( $header_rows );
	if ( ! empty( $header_rows ) ) {
		$body_rows = array_merge( $header_rows, $body_rows );
	}

	$col_count = count( $head_row );
	foreach ( $body_rows as $r ) {
		if ( count( $r ) > $col_count ) {
			$col_count = count( $r );
		}
	}
	if ( $col_count <= 0 ) {
		return '';
	}

	$head_padded = array_pad( $head_row, $col_count, '' );
	$delim_cells = array();
	for ( $c = 0; $c < $col_count; $c++ ) {
		$align = $alignments[ $c ] ?? '';
		if ( 'center' === $align ) {
			$delim_cells[] = ':---:';
		} elseif ( 'right' === $align ) {
			$delim_cells[] = '---:';
		} elseif ( 'left' === $align ) {
			$delim_cells[] = ':---';
		} else {
			$delim_cells[] = '---';
		}
	}

	$lines = array(
		'| ' . implode( ' | ', $head_padded ) . ' |',
		'| ' . implode( ' | ', $delim_cells ) . ' |',
	);
	foreach ( $body_rows as $r ) {
		$lines[] = '| ' . implode( ' | ', array_pad( $r, $col_count, '' ) ) . ' |';
	}

	return implode( "\n", $lines ) . "\n\n";
}

/**
 * Convert an HTML `<ul>` or `<ol>` DOMElement into properly indented Markdown (including nested lists and checklists).
 *
 * @param DOMElement $list   List DOM element.
 * @param string     $indent Leading indentation prefix for this list level.
 * @return string
 */
function wp_mem_transfer_dom_list_to_markdown( DOMElement $list, $indent = '' ) {
	$ordered = 'ol' === strtolower( $list->nodeName );
	$start   = 1;
	if ( $ordered ) {
		$raw_start = $list->getAttribute( 'start' );
		if ( '' !== $raw_start && is_numeric( $raw_start ) ) {
			$start = max( 1, (int) $raw_start );
		}
	}
	$list_class   = ' ' . $list->getAttribute( 'class' ) . ' ';
	$is_checklist = false !== strpos( $list_class, ' wp-mem-checklist__list ' );

	$lines = array();
	$num   = $start;

	foreach ( $list->childNodes as $li ) {
		if ( XML_ELEMENT_NODE !== $li->nodeType || ! ( $li instanceof DOMElement ) || 'li' !== strtolower( $li->nodeName ) ) {
			continue;
		}

		$checkbox_state = null;
		$inline_parts   = array();
		$nested_lists   = array();

		foreach ( $li->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType && $child instanceof DOMElement ) {
				$ctag = strtolower( $child->nodeName );
				if ( 'ul' === $ctag || 'ol' === $ctag ) {
					$nested_lists[] = $child;
					continue;
				}
				if ( 'input' === $ctag && 'checkbox' === strtolower( $child->getAttribute( 'type' ) ) ) {
					$checkbox_state = $child->hasAttribute( 'checked' );
					continue;
				}
				if ( 'p' === $ctag ) {
					$inline_parts[] = trim( wp_mem_transfer_dom_children_to_markdown( $child ) );
					continue;
				}
			}
			$inline_parts[] = wp_mem_transfer_dom_node_to_markdown( $child );
		}

		if ( null === $checkbox_state && $is_checklist ) {
			$li_class       = ' ' . $li->getAttribute( 'class' ) . ' ';
			$checkbox_state = false !== strpos( $li_class, ' is-checked ' );
		}

		$item_text = trim( implode( '', $inline_parts ) );
		if ( null !== $checkbox_state ) {
			$prefix    = $checkbox_state ? '- [x] ' : '- [ ] ';
			$sub_pad   = '  ';
			$item_text = trim( preg_replace( '/\s*\n\s*/', ' ', $item_text ) );
		} elseif ( $ordered ) {
			$prefix  = $num . '. ';
			$sub_pad = str_repeat( ' ', strlen( $prefix ) );
			$num++;
		} else {
			$prefix  = '- ';
			$sub_pad = '  ';
			if ( null !== wp_mem_transfer_md_match_task_line( $prefix . $item_text ) ) {
				$item_text = '\\' . $item_text;
			}
		}

		$entry = $indent . rtrim( $prefix . $item_text );
		foreach ( $nested_lists as $sublist ) {
			$sub_md = rtrim( wp_mem_transfer_dom_list_to_markdown( $sublist, $indent . $sub_pad ), "\n" );
			if ( '' !== $sub_md ) {
				$entry .= "\n" . $sub_md;
			}
		}
		$lines[] = $entry;
	}

	if ( empty( $lines ) ) {
		return '';
	}
	return implode( "\n", $lines ) . ( '' === $indent ? "\n\n" : '' );
}

/**
 * Convert sanitized HTML fragments into readable Markdown.
 *
 * @param string $html Sanitized HTML content.
 * @return string
 */
function wp_mem_transfer_html_to_markdown( $html ) {
	$html = trim( (string) $html );
	if ( '' === $html ) {
		return '';
	}

	if ( class_exists( 'DOMDocument' ) ) {
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument( '1.0', 'UTF-8' );
		$doc->loadHTML( '<?xml encoding="utf-8" ?><div id="wp-mem-md-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$root = $doc->getElementById( 'wp-mem-md-root' );
		if ( $root ) {
			$md = wp_mem_transfer_dom_children_to_markdown( $root );
			return trim( preg_replace( "/\n{3,}/", "\n\n", $md ) );
		}
	}

	return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * Convert an inline HTML fragment into single-line Markdown preserving bold, italic,
 * strikethrough, inline code, and formatted links.
 *
 * @param string $html Inline HTML fragment.
 * @return string
 */
function wp_mem_transfer_html_fragment_to_inline_markdown( $html ) {
	$md = wp_mem_transfer_html_to_markdown( $html );
	return trim( $md );
}

/**
 * Recursively serialize DOMNode children into Markdown.
 *
 * @param DOMNode              $node Parent DOM node.
 * @param array<string, mixed> $ctx  Optional traversal context.
 * @return string
 */
function wp_mem_transfer_dom_children_to_markdown( DOMNode $node, array $ctx = array() ) {
	$out = '';
	foreach ( $node->childNodes as $child ) {
		$out .= wp_mem_transfer_dom_node_to_markdown( $child, $ctx );
	}
	return $out;
}

/**
 * Wrap inline Markdown content with emphasis delimiters while keeping outer whitespace outside markers.
 *
 * @param string $inner  Inner Markdown text.
 * @param string $marker Delimiter (`**`, `*`, `~~`).
 * @return string
 */
function wp_mem_transfer_md_wrap_delim( $inner, $marker ) {
	if ( '' === trim( $inner ) ) {
		return $inner;
	}
	preg_match( '/^(\s*)([\s\S]*?)(\s*)$/', $inner, $m );
	return $m[1] . $marker . $m[2] . $marker . $m[3];
}

/**
 * Convert a single DOMNode to Markdown.
 *
 * @param DOMNode              $node DOM node.
 * @param array<string, mixed> $ctx  Optional traversal context.
 * @return string
 */
function wp_mem_transfer_dom_node_to_markdown( DOMNode $node, array $ctx = array() ) {
	if ( XML_TEXT_NODE === $node->nodeType ) {
		$val = str_replace( array( "\r\n", "\r" ), "\n", $node->nodeValue );
		return preg_replace( '/[ \t]+/', ' ', $val );
	}
	if ( XML_ELEMENT_NODE !== $node->nodeType ) {
		return '';
	}

	$tag = strtolower( $node->nodeName );

	switch ( $tag ) {
		case 'h1':
		case 'h2':
		case 'h3':
		case 'h4':
		case 'h5':
		case 'h6':
			$level = (int) substr( $tag, 1 );
			$text  = trim( wp_mem_transfer_dom_children_to_markdown( $node, $ctx ) );
			return '' !== $text ? str_repeat( '#', $level ) . ' ' . $text . "\n\n" : '';

		case 'p':
			$text = trim( wp_mem_transfer_dom_children_to_markdown( $node, $ctx ) );
			return '' !== $text ? $text . "\n\n" : '';

		case 'br':
			return ! empty( $ctx['in_table_cell'] ) ? ' ' : "\n";

		case 'strong':
		case 'b':
			$text = wp_mem_transfer_dom_children_to_markdown( $node, $ctx );
			return '' !== trim( $text ) ? wp_mem_transfer_md_wrap_delim( $text, '**' ) : '';

		case 'em':
		case 'i':
			$text = wp_mem_transfer_dom_children_to_markdown( $node, $ctx );
			return '' !== trim( $text ) ? wp_mem_transfer_md_wrap_delim( $text, '*' ) : '';

		case 's':
		case 'del':
			$text = wp_mem_transfer_dom_children_to_markdown( $node, $ctx );
			return '' !== trim( $text ) ? wp_mem_transfer_md_wrap_delim( $text, '~~' ) : '';

		case 'code':
			if ( $node->parentNode && 'pre' === strtolower( $node->parentNode->nodeName ) ) {
				return $node->nodeValue;
			}
			return wp_mem_transfer_md_wrap_inline_code( $node->nodeValue );

		case 'pre':
			return wp_mem_transfer_md_wrap_code_block( $node->nodeValue ) . "\n\n";

		case 'a':
			$href  = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'href' ) ) : '';
			$label = trim( wp_mem_transfer_dom_children_to_markdown( $node, $ctx ) );
			if ( '' === $href ) {
				return $label;
			}
			return '[' . ( '' !== $label ? $label : $href ) . '](' . $href . ')';

		case 'img':
			$src = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'src' ) ) : '';
			$alt = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'alt' ) ) : '';
			return '' !== $src ? '![' . $alt . '](' . $src . ')' : '';

		case 'table':
			return ( $node instanceof DOMElement ) ? wp_mem_transfer_dom_table_to_markdown( $node ) : '';

		case 'figure':
			$inner = trim( wp_mem_transfer_dom_children_to_markdown( $node, $ctx ) );
			return '' !== $inner ? $inner . "\n\n" : '';

		case 'figcaption':
			$text = trim( wp_mem_transfer_dom_children_to_markdown( $node, $ctx ) );
			return '' !== $text ? "\n*" . $text . '*' : '';

		case 'ul':
		case 'ol':
			return ( $node instanceof DOMElement ) ? wp_mem_transfer_dom_list_to_markdown( $node, '' ) : '';

		case 'blockquote':
			$inner = trim( wp_mem_transfer_dom_children_to_markdown( $node, $ctx ) );
			if ( '' === $inner ) {
				return '';
			}
			$quoted = array_map(
				static function ( $line ) {
					return '' === trim( $line ) ? '>' : '> ' . $line;
				},
				explode( "\n", $inner )
			);
			return implode( "\n", $quoted ) . "\n\n";

		case 'hr':
			return "---\n\n";

		case 'script':
		case 'style':
		case 'input':
			return '';

		default:
			return wp_mem_transfer_dom_children_to_markdown( $node, $ctx );
	}
}

/**
 * Recursively serialize a parsed Gutenberg `core/list` block (and nested `core/list-item` / `core/list` blocks)
 * into properly indented Markdown.
 *
 * @param array<string, mixed> $block  Parsed core/list block.
 * @param string               $indent Leading indentation prefix.
 * @return string
 */
function wp_mem_transfer_list_block_to_markdown( array $block, $indent = '' ) {
	$inner_blocks = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
	if ( empty( $inner_blocks ) ) {
		// Legacy pre-WP-6.1 core/list stored directly as <ul><li>...</li></ul> in innerHTML.
		$legacy = wp_mem_transfer_html_to_markdown( (string) ( $block['innerHTML'] ?? '' ) );
		if ( '' === $legacy || '' === $indent ) {
			return $legacy;
		}
		return implode(
			"\n",
			array_map(
				static function ( $line ) use ( $indent ) {
					return $indent . $line;
				},
				explode( "\n", $legacy )
			)
		);
	}

	$attrs   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$ordered = ! empty( $attrs['ordered'] );
	$start   = isset( $attrs['start'] ) && is_numeric( $attrs['start'] ) ? max( 1, (int) $attrs['start'] ) : 1;
	$num     = $start;
	$lines   = array();

	foreach ( $inner_blocks as $item_block ) {
		if ( ! is_array( $item_block ) || 'core/list-item' !== ( $item_block['blockName'] ?? '' ) ) {
			continue;
		}

		// Extract only the list item's own HTML (excluding nested child blocks represented by null placeholders).
		$own_html = '';
		if ( ! empty( $item_block['innerContent'] ) && is_array( $item_block['innerContent'] ) ) {
			foreach ( $item_block['innerContent'] as $chunk ) {
				if ( is_string( $chunk ) ) {
					$own_html .= $chunk;
				}
			}
		} else {
			$own_html = (string) ( $item_block['innerHTML'] ?? '' );
		}
		$own_html = preg_replace( '/^\s*<li\b[^>]*>/i', '', $own_html );
		$own_html = preg_replace( '/<\/li>\s*$/i', '', (string) $own_html );

		$item_md = wp_mem_transfer_html_fragment_to_inline_markdown( (string) $own_html );
		$prefix  = $ordered ? ( $num . '. ' ) : '- ';
		$sub_pad = $ordered ? str_repeat( ' ', strlen( $prefix ) ) : '  ';
		if ( $ordered ) {
			$num++;
		} elseif ( null !== wp_mem_transfer_md_match_task_line( $prefix . $item_md ) ) {
			// A literal checkbox in a normal list must not become an interactive task on import.
			$item_md = '\\' . $item_md;
		}

		$entry = $indent . rtrim( $prefix . $item_md );
		if ( ! empty( $item_block['innerBlocks'] ) && is_array( $item_block['innerBlocks'] ) ) {
			foreach ( $item_block['innerBlocks'] as $child_block ) {
				if ( ! is_array( $child_block ) ) {
					continue;
				}
				if ( 'core/list' === ( $child_block['blockName'] ?? '' ) ) {
					$sub_md = wp_mem_transfer_list_block_to_markdown( $child_block, $indent . $sub_pad );
					if ( '' !== $sub_md ) {
						$entry .= "\n" . $sub_md;
					}
				} else {
					$other_md = wp_mem_transfer_block_to_markdown( $child_block );
					if ( '' !== $other_md ) {
						$indented = implode(
							"\n",
							array_map(
								static function ( $line ) use ( $indent, $sub_pad ) {
									return '' === trim( $line ) ? '' : $indent . $sub_pad . $line;
								},
								explode( "\n", $other_md )
							)
						);
						$entry .= "\n" . $indented;
					}
				}
			}
		}

		$lines[] = $entry;
	}

	return implode( "\n", $lines );
}

/**
 * Serialize a single parsed Gutenberg block into portable Markdown.
 *
 * @param array<string, mixed> $block Parsed block array from parse_blocks().
 * @return string
 */
function wp_mem_transfer_block_to_markdown( array $block ) {
	$name         = $block['blockName'] ?? null;
	$attrs        = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$inner_blocks = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
	$inner_html   = (string) ( $block['innerHTML'] ?? '' );

	if ( null === $name ) {
		return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $inner_html ) );
	}

	switch ( $name ) {
		case 'core/heading':
			$level = isset( $attrs['level'] ) ? max( 1, min( 6, (int) $attrs['level'] ) ) : 2;
			if ( preg_match( '/<h([1-6])\b/i', $inner_html, $hm ) ) {
				$level = (int) $hm[1];
			}
			$clean = preg_replace( '/<\/?h[1-6]\b[^>]*>/i', '', $inner_html );
			$text  = wp_mem_transfer_html_fragment_to_inline_markdown( (string) $clean );
			return '' !== $text ? str_repeat( '#', $level ) . ' ' . $text : '';

		case 'core/paragraph':
			return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $inner_html ) );

		case 'core/list':
			return wp_mem_transfer_list_block_to_markdown( $block, '' );

		case 'wp-mem/checklist':
			$items = isset( $attrs['items'] ) && is_array( $attrs['items'] ) ? $attrs['items'] : array();
			$lines = array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$checked = ! empty( $item['checked'] );
				$raw     = isset( $item['text'] ) ? (string) $item['text'] : '';
				$text_md = wp_mem_transfer_html_fragment_to_inline_markdown( wp_mem_transfer_sanitize_checklist_inline( $raw ) );
				$text_md = trim( preg_replace( '/\s*\n\s*/', ' ', $text_md ) );
				$lines[] = rtrim( ( $checked ? '- [x] ' : '- [ ] ' ) . $text_md );
			}
			return implode( "\n", $lines );

		case 'core/table':
			return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $inner_html ) );

		case 'core/quote':
			$parts = array();
			if ( ! empty( $inner_blocks ) ) {
				foreach ( $inner_blocks as $child ) {
					$md = wp_mem_transfer_block_to_markdown( $child );
					if ( '' !== $md ) {
						$parts[] = $md;
					}
				}
			}
			$body = ! empty( $parts )
				? implode( "\n\n", $parts )
				: wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( preg_replace( '/<\/?blockquote\b[^>]*>/i', '', $inner_html ) ) );
			if ( '' === trim( $body ) ) {
				return '';
			}
			$quoted = array_map(
				static function ( $line ) {
					return '' === trim( $line ) ? '>' : '> ' . $line;
				},
				explode( "\n", $body )
			);
			return implode( "\n", $quoted );

		case 'core/code':
			if ( preg_match( '/<code\b[^>]*>([\s\S]*?)<\/code>/i', $inner_html, $cm ) ) {
				$raw_code = html_entity_decode( $cm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			} else {
				$raw_code = html_entity_decode( wp_strip_all_tags( $inner_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			return wp_mem_transfer_md_wrap_code_block( $raw_code );

		case 'core/separator':
			return '---';

		case 'core/image':
		case 'core/file':
			return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $inner_html ) );

		case 'wp-mem/callout':
			$parts = array();
			if ( isset( $attrs['text'] ) && '' !== trim( (string) $attrs['text'] ) ) {
				$parts[] = wp_mem_transfer_html_fragment_to_inline_markdown( wp_mem_transfer_sanitize_checklist_inline( (string) $attrs['text'] ) );
			}
			foreach ( $inner_blocks as $child ) {
				$md = wp_mem_transfer_block_to_markdown( $child );
				if ( '' !== $md ) {
					$parts[] = $md;
				}
			}
			$body = trim( implode( "\n\n", $parts ) );
			if ( '' === $body ) {
				return '';
			}
			$quoted = array_map(
				static function ( $line ) {
					return '' === trim( $line ) ? '>' : '> ' . $line;
				},
				explode( "\n", $body )
			);
			return implode( "\n", $quoted );

		case 'core/details':
			$parts = array();
			if ( preg_match( '/<summary\b[^>]*>([\s\S]*?)<\/summary>/i', $inner_html, $sm ) ) {
				$summary = wp_mem_transfer_html_fragment_to_inline_markdown( $sm[1] );
				if ( '' !== $summary ) {
					$parts[] = '**' . $summary . '**';
				}
			}
			foreach ( $inner_blocks as $child ) {
				$md = wp_mem_transfer_block_to_markdown( $child );
				if ( '' !== $md ) {
					$parts[] = $md;
				}
			}
			return implode( "\n\n", $parts );

		case 'core/group':
		case 'core/columns':
		case 'core/column':
		case 'core/cover':
		case 'core/buttons':
			$parts = array();
			foreach ( $inner_blocks as $child ) {
				$md = wp_mem_transfer_block_to_markdown( $child );
				if ( '' !== $md ) {
					$parts[] = $md;
				}
			}
			if ( ! empty( $parts ) ) {
				return implode( "\n\n", $parts );
			}
			return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $inner_html ) );

		default:
			if ( function_exists( 'render_block' ) ) {
				$rendered = render_block( $block );
				if ( '' !== trim( (string) $rendered ) ) {
					return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $rendered ) );
				}
			}
			if ( ! empty( $inner_blocks ) ) {
				$parts = array();
				foreach ( $inner_blocks as $child ) {
					$md = wp_mem_transfer_block_to_markdown( $child );
					if ( '' !== $md ) {
						$parts[] = $md;
					}
				}
				if ( ! empty( $parts ) ) {
					return implode( "\n\n", $parts );
				}
			}
			return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $inner_html ) );
	}
}

/**
 * Traverse WordPress Gutenberg block content (using core parse_blocks()) and serialize
 * into portable GitHub Flavored Markdown. Falls back to HTML-to-Markdown for classic content.
 *
 * @param string $content Block or HTML post content (already viewer-filtered).
 * @return string
 */
function wp_mem_transfer_blocks_to_markdown( $content ) {
	$content = (string) $content;
	if ( '' === trim( $content ) ) {
		return '';
	}

	$use_blocks = function_exists( 'parse_blocks' ) && (
		( function_exists( 'has_blocks' ) && has_blocks( $content ) ) ||
		false !== strpos( $content, '<!-- wp:' )
	);

	if ( $use_blocks ) {
		$parsed = parse_blocks( $content );
		$parts  = array();
		foreach ( $parsed as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$md = trim( wp_mem_transfer_block_to_markdown( $block ) );
			if ( '' !== $md ) {
				$parts[] = $md;
			}
		}
		return trim( preg_replace( "/\n{3,}/", "\n\n", implode( "\n\n", $parts ) ) );
	}

	return wp_mem_transfer_html_to_markdown( wp_mem_transfer_sanitize_export_html( $content ) );
}

/**
 * REST handler: GET /wp-mem/v1/transfer/export/page/<id>?format=markdown|html
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_export_page( WP_REST_Request $request ) {
	$page_id = (int) $request->get_param( 'id' );
	$format  = sanitize_key( (string) $request->get_param( 'format' ) );

	if ( ! in_array( $format, array( 'markdown', 'html' ), true ) ) {
		return new WP_Error(
			'wp_mem_unsupported_format',
			__( 'Unsupported export format. Choose markdown or html.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$post = get_post( $page_id );
	if ( ! wp_mem_transfer_can_read_page( $post ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to export this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$title        = wp_mem_transfer_canonical_post_title( $post );
	$slug         = sanitize_title( $title );
	$base_name    = '' !== $slug ? $slug : 'page-' . $page_id;
	$safe_content = function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' )
		? wp_mem_permissions_filter_blocks_for_viewer( (string) $post->post_content )
		: (string) $post->post_content;
	$raw_html     = function_exists( 'do_blocks' ) ? do_blocks( $safe_content ) : $safe_content;
	$clean_html   = wp_mem_transfer_sanitize_export_html( $raw_html );
	$attachments  = wp_mem_transfer_page_attachments( $page_id );

	// Filter attachments to those not already referenced in body HTML.
	$extra_attachments = array();
	foreach ( $attachments as $att ) {
		if ( false === strpos( $clean_html, $att['url'] ) ) {
			$extra_attachments[] = $att;
		}
	}

	if ( 'markdown' === $format ) {
		$body_md    = wp_mem_transfer_blocks_to_markdown( $safe_content );
		$parts      = array();
		$first_line = strtok( ltrim( $body_md ), "\n" );

		// Prepend canonical title as H1 unless body already begins with an identical H1 line.
		if ( '# ' . $title !== trim( (string) $first_line ) ) {
			$parts[] = '# ' . $title;
		}
		if ( '' !== $body_md ) {
			$parts[] = $body_md;
		}
		if ( ! empty( $extra_attachments ) ) {
			$att_lines = array( '## ' . __( 'Attachments', 'wp-mem' ) );
			foreach ( $extra_attachments as $att ) {
				if ( false === strpos( $body_md, $att['url'] ) ) {
					$att_lines[] = '- [' . $att['title'] . '](' . $att['url'] . ')';
				}
			}
			if ( count( $att_lines ) > 1 ) {
				$parts[] = implode( "\n", $att_lines );
			}
		}

		return rest_ensure_response(
			array(
				'pageId'   => $page_id,
				'format'   => 'markdown',
				'filename' => $base_name . '.md',
				'mimeType' => 'text/markdown; charset=utf-8',
				'content'  => implode( "\n\n", $parts ) . "\n",
			)
		);
	}

	// Standalone sanitized HTML5 export (excludes comments and unrelated pages).
	$att_html = '';
	if ( ! empty( $extra_attachments ) ) {
		$items = array();
		foreach ( $extra_attachments as $att ) {
			$items[] = '<li><a href="' . esc_url( $att['url'] ) . '">' . esc_html( $att['title'] ) . '</a></li>';
		}
		$att_html = '<section aria-label="' . esc_attr__( 'Attachments', 'wp-mem' ) . '"><h2>' . esc_html__( 'Attachments', 'wp-mem' ) . '</h2><ul>' . implode( '', $items ) . '</ul></section>';
	}

	$lang     = esc_attr( get_bloginfo( 'language' ) );
	$document = "<!DOCTYPE html>\n"
		. "<html lang=\"{$lang}\">\n"
		. "<head>\n"
		. "<meta charset=\"UTF-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
		. '<title>' . esc_html( $title ) . "</title>\n"
		. "<style>body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;line-height:1.65;color:#1f2328;max-width:740px;margin:2.5rem auto;padding:0 1.25rem}img{max-width:100%;height:auto}pre{background:#f6f8fa;padding:1rem;border-radius:6px;overflow:auto}blockquote{border-left:3px solid #d0d7de;margin:1rem 0;padding:.25rem 1rem;color:#57606a}table{border-collapse:collapse;width:100%;margin:1rem 0}th,td{border:1px solid #d0d7de;padding:.5rem .75rem;text-align:left}th{background:#f6f8fa}.wp-mem-checklist__list{list-style:none;padding-left:0}.wp-mem-checklist__item{display:flex;align-items:baseline;gap:.5rem}</style>\n"
		. "</head>\n"
		. "<body>\n"
		. '<article><h1>' . esc_html( $title ) . '</h1>' . $clean_html . $att_html . "</article>\n"
		. "</body>\n"
		. "</html>\n";

	return rest_ensure_response(
		array(
			'pageId'   => $page_id,
			'format'   => 'html',
			'filename' => $base_name . '.html',
			'mimeType' => 'text/html; charset=utf-8',
			'content'  => $document,
		)
	);
}

/**
 * Format a single RFC 4180 CSV line with spreadsheet formula neutralization.
 *
 * @param array $cells Scalar cell values.
 * @return string
 */
function wp_mem_transfer_format_csv_line( $cells ) {
	$escaped = array();
	foreach ( $cells as $cell ) {
		if ( is_bool( $cell ) ) {
			$str = $cell ? 'true' : 'false';
		} elseif ( null === $cell ) {
			$str = '';
		} elseif ( is_int( $cell ) || ( is_float( $cell ) && is_finite( $cell ) ) ) {
			$str = (string) $cell;
		} else {
			if ( is_array( $cell ) || is_object( $cell ) ) {
				$raw = function_exists( 'wp_json_encode' ) ? (string) wp_json_encode( $cell ) : (string) json_encode( $cell );
			} else {
				$raw = (string) $cell;
			}

			$str = (string) wp_mem_neutralize_csv_cell( $raw );
			if (
				'' !== $str
				&& "'" !== $str[0]
				&& ! is_numeric( trim( $str ) )
				&& 1 === preg_match( '/^(?:[\t\r]|(?:[\x00-\x20]|\xEF\xBB\xBF|\xC2\xA0)+[=+\-@])/', $str )
			) {
				$str = "'" . $str;
			}
		}

		if ( preg_match( '/[,"\r\n]/', $str ) ) {
			$str = '"' . str_replace( '"', '""', $str ) . '"';
		}
		$escaped[] = $str;
	}
	return implode( ',', $escaped );
}

/**
 * Format a typed database field value for readable, permission-filtered CSV export (#74),
 * reusing the workspace exporter helper when loaded.
 *
 * @param array<string, mixed>      $field_def          Schema field definition.
 * @param mixed                     $value              Stored field value.
 * @param array<int, array<string, mixed>> $resolved_relations Viewer-permitted resolved relation records.
 * @param callable|null             $person_resolver    Optional user ID => display name resolver.
 * @return string|int|float|bool|null
 */
function wp_mem_transfer_format_database_csv_cell( array $field_def, $value, array $resolved_relations = array(), ?callable $person_resolver = null ) {
	$type = (string) ( $field_def['type'] ?? 'text' );

	// Preserve empty/missing boolean cells as empty strings rather than coercing to false.
	if ( 'boolean' === $type && ( null === $value || '' === $value ) ) {
		return '';
	}

	if ( function_exists( 'wp_mem_workspace_export_csv_cell' ) ) {
		return wp_mem_workspace_export_csv_cell( $field_def, $value, $resolved_relations, $person_resolver );
	}

	if ( 'relation' === $type ) {
		if ( empty( $resolved_relations ) ) {
			return '';
		}
		$parts = array();
		foreach ( $resolved_relations as $rel ) {
			$rel_title = (string) ( $rel['title'] ?? 'Untitled' );
			$rel_id    = (int) ( $rel['id'] ?? 0 );
			$parts[]   = $rel_id > 0 ? $rel_title . ' (#' . $rel_id . ')' : $rel_title;
		}
		return implode( '; ', $parts );
	}

	if ( 'tags' === $type ) {
		if ( ! is_array( $value ) ) {
			return '';
		}
		return implode( ', ', array_map( 'strval', $value ) );
	}

	if ( 'boolean' === $type ) {
		return (bool) $value ? 'true' : 'false';
	}

	if ( 'number' === $type ) {
		return ( null === $value || '' === $value ) ? '' : $value;
	}

	if ( 'person' === $type ) {
		$uid = is_numeric( $value ) ? (int) $value : 0;
		if ( $uid <= 0 ) {
			return '';
		}
		if ( null !== $person_resolver ) {
			$name = $person_resolver( $uid );
			return is_string( $name ) && '' !== trim( $name ) ? $name : '#' . $uid;
		}
		if ( function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $uid );
			if ( $user instanceof WP_User && '' !== trim( $user->display_name ) ) {
				return $user->display_name;
			}
		}
		return '#' . $uid;
	}

	return null === $value ? '' : (string) $value;
}

/**
 * Build RFC 4180 CSV headers and content from formatted database records, guaranteeing each
 * source column is represented once (including typed first columns from #72) and formatting
 * typed properties as readable, permission-filtered labels.
 *
 * @param array<int, array<string, mixed>> $schema  Database schema fields.
 * @param array<int, array<string, mixed>> $records Formatted viewer-accessible records.
 * @param array<string, mixed>             $options Optional keys: title_column, title_field_id, visible_fields, person_resolver, empty_title_ids.
 * @return array{columns:string[],content:string,rowCount:int}
 */
function wp_mem_transfer_build_database_csv( array $schema, array $records, array $options = array() ) {
	$title_column    = isset( $options['title_column'] ) && '' !== (string) $options['title_column']
		? (string) $options['title_column']
		: 'Title';
	$title_field_id  = isset( $options['title_field_id'] ) ? (string) $options['title_field_id'] : '';
	$visible_fields  = isset( $options['visible_fields'] ) && is_array( $options['visible_fields'] ) ? $options['visible_fields'] : array();
	$person_resolver = isset( $options['person_resolver'] ) && is_callable( $options['person_resolver'] ) ? $options['person_resolver'] : null;
	$empty_title_ids = isset( $options['empty_title_ids'] ) && is_array( $options['empty_title_ids'] ) ? $options['empty_title_ids'] : array();

	$schema_map = array();
	foreach ( $schema as $field ) {
		if ( is_array( $field ) && ! empty( $field['id'] ) ) {
			$schema_map[ (string) $field['id'] ] = $field;
		}
	}

	$keys = ! empty( $visible_fields )
		? array_values( array_intersect( $visible_fields, array_keys( $schema_map ) ) )
		: array_keys( $schema_map );

	$column_specs = array();
	if ( '' !== $title_field_id && isset( $schema_map[ $title_field_id ] ) ) {
		if ( ! in_array( $title_field_id, $keys, true ) ) {
			$column_specs[] = array(
				'kind'  => 'field',
				'id'    => $title_field_id,
				'label' => '' !== $title_column ? $title_column : (string) ( $schema_map[ $title_field_id ]['name'] ?? $title_field_id ),
			);
		}
		foreach ( $keys as $key ) {
			$column_specs[] = array(
				'kind'  => 'field',
				'id'    => $key,
				'label' => (string) ( $schema_map[ $key ]['name'] ?? $key ),
			);
		}
	} else {
		$column_specs[] = array(
			'kind'  => 'title',
			'id'    => '',
			'label' => $title_column,
		);
		foreach ( $keys as $key ) {
			$column_specs[] = array(
				'kind'  => 'field',
				'id'    => $key,
				'label' => (string) ( $schema_map[ $key ]['name'] ?? $key ),
			);
		}
	}

	$columns   = array_map(
		static function ( $spec ) {
			return $spec['label'];
		},
		$column_specs
	);
	$csv_lines = array( wp_mem_transfer_format_csv_line( $columns ) );

	foreach ( $records as $record ) {
		$rec_id    = (int) ( $record['id'] ?? 0 );
		$fields    = isset( $record['fields'] ) && is_array( $record['fields'] ) ? $record['fields'] : array();
		$resolved  = isset( $record['resolvedRelations'] ) && is_array( $record['resolvedRelations'] ) ? $record['resolvedRelations'] : array();
		$row_cells = array();

		foreach ( $column_specs as $spec ) {
			if ( 'title' === $spec['kind'] ) {
				$row_cells[] = ! empty( $empty_title_ids[ $rec_id ] ) ? '' : (string) ( $record['title'] ?? '' );
				continue;
			}
			$fid        = $spec['id'];
			$field_def  = $schema_map[ $fid ] ?? array( 'id' => $fid, 'type' => 'text' );
			$raw_val    = array_key_exists( $fid, $fields ) ? $fields[ $fid ] : null;
			$rel_items  = isset( $resolved[ $fid ] ) && is_array( $resolved[ $fid ] ) ? $resolved[ $fid ] : array();
			$row_cells[] = wp_mem_transfer_format_database_csv_cell( $field_def, $raw_val, $rel_items, $person_resolver );
		}

		$csv_lines[] = wp_mem_transfer_format_csv_line( $row_cells );
	}

	return array(
		'columns'  => $columns,
		'content'  => implode( "\n", $csv_lines ) . "\n",
		'rowCount' => count( $records ),
	);
}

/**
 * REST handler: GET /wp-mem/v1/transfer/export/database/<id>
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_export_database( WP_REST_Request $request ) {
	$db_id   = (int) $request->get_param( 'id' );
	$db_post = get_post( $db_id );

	if ( ! wp_mem_transfer_can_read_database( $db_post ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to export this database.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$db_title     = wp_mem_transfer_canonical_post_title( $db_post );
	$schema       = wp_mem_databases_get_schema( $db_id );
	$query        = (string) $request->get_param( 'query' );
	$has_explicit = '' !== $query;
	$visible      = array();
	if ( $has_explicit ) {
		$args = json_decode( $query, true );
		if ( ! is_array( $args ) || empty( $args['viewId'] ) || ! is_string( $args['viewId'] ) ) {
			return new WP_Error( 'wp_mem_invalid_view', __( 'Select a saved view to export.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		// Reapply the same search, filters, permissions and ordering across every page.
		$args   = array_intersect_key( $args, array_flip( array( 'viewId', 'search', 'presetId', 'filters', 'sort' ) ) );
		$result = wp_mem_databases_execute_view_query( $db_post, $args, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ( $result['activeView']['id'] ?? null ) !== $args['viewId'] ) {
			return new WP_Error( 'wp_mem_unknown_view', __( 'This view is unavailable.', 'wp-mem' ), array( 'status' => 404 ) );
		}
		$visible = $result['activeView']['visibleFields'] ?? array();
		$ordered = $result['records'];
	} else {
		$ordered = array();
		foreach ( wp_mem_databases_query_accessible_record_posts( $db_id ) as $record ) {
			$ordered[] = wp_mem_databases_format_record( $record, $db_id, $schema );
		}
	}

	$people_map = array();
	if ( function_exists( 'wp_mem_databases_get_people' ) ) {
		foreach ( wp_mem_databases_get_people() as $person ) {
			if ( isset( $person['id'], $person['name'] ) ) {
				$people_map[ (int) $person['id'] ] = (string) $person['name'];
			}
		}
	}
	$person_resolver = static function ( $uid ) use ( $people_map ) {
		$uid = (int) $uid;
		if ( isset( $people_map[ $uid ] ) && '' !== trim( $people_map[ $uid ] ) ) {
			return $people_map[ $uid ];
		}
		if ( function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $uid );
			if ( $user instanceof WP_User && '' !== trim( $user->display_name ) ) {
				return $user->display_name;
			}
		}
		return null;
	};

	$title_column   = (string) get_post_meta( $db_id, '_wp_mem_title_column', true );
	$title_field_id = function_exists( 'wp_mem_databases_resolve_title_field_id' )
		? wp_mem_databases_resolve_title_field_id( $db_id, $schema )
		: (string) get_post_meta( $db_id, '_wp_mem_title_field_id', true );

	$empty_title_ids = array();
	foreach ( $ordered as $rec ) {
		$rid = (int) ( $rec['id'] ?? 0 );
		if ( $rid > 0 && '1' === (string) get_post_meta( $rid, '_wp_mem_title_is_empty', true ) ) {
			$empty_title_ids[ $rid ] = true;
		}
	}

	$built = wp_mem_transfer_build_database_csv(
		$schema,
		$ordered,
		array(
			'title_column'    => '' !== $title_column ? $title_column : 'Title',
			'title_field_id'  => $title_field_id,
			'visible_fields'  => $visible,
			'person_resolver' => $person_resolver,
			'empty_title_ids' => $empty_title_ids,
		)
	);

	$slug     = sanitize_title( $db_title );
	$suffix   = $has_explicit ? '-view' : '';
	$filename = ( '' !== $slug ? $slug : 'database-' . $db_id ) . $suffix . '.csv';

	return rest_ensure_response(
		array(
			'databaseId' => $db_id,
			'filename'   => $filename,
			'mimeType'   => 'text/csv; charset=utf-8',
			'columns'    => $built['columns'],
			'rowCount'   => $built['rowCount'],
			'content'    => $built['content'],
		)
	);
}

/**
 * Determine WordPress trash retention window in days.
 *
 * @return int
 */
function wp_mem_transfer_trash_retention_days() {
	if ( defined( 'EMPTY_TRASH_DAYS' ) ) {
		return max( 0, (int) EMPTY_TRASH_DAYS );
	}
	return 30;
}

/**
 * REST handler: GET /wp-mem/v1/transfer/trash
 *
 * @return WP_REST_Response
 */
function wp_mem_transfer_rest_list_trash() {
	$retention_days = wp_mem_transfer_trash_retention_days();
	$trashed        = get_posts(
		array(
			'post_type'      => WP_MEM_DOCUMENT_TYPES,
			'post_status'    => 'trash',
			'posts_per_page' => 100,
			'orderby'        => 'modified',
			'order'          => 'DESC',
		)
	);

	$now   = time();
	$items = array();

	foreach ( $trashed as $post ) {
		if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) || 'trash' !== $post->post_status ) {
			continue;
		}
		// Only show trashed pages the current user has permission to manage/restore.
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			continue;
		}

		$trash_time   = (int) get_post_meta( $post->ID, '_wp_trash_meta_time', true );
		if ( $trash_time <= 0 ) {
			$trash_time = (int) strtotime( $post->post_modified_gmt . ' UTC' );
		}
		$days_in_trash = $trash_time > 0 ? max( 0, (int) floor( ( $now - $trash_time ) / DAY_IN_SECONDS ) ) : 0;
		$expired       = ( $retention_days > 0 && $days_in_trash > $retention_days );
		$prev_status   = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );

		$items[] = array(
			'id'             => (int) $post->ID,
			'postType'       => $post->post_type,
			'title'          => html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'trashedAt'      => $trash_time > 0 ? gmdate( 'c', $trash_time ) : '',
			'daysInTrash'    => $days_in_trash,
			'daysRemaining'  => $retention_days > 0 ? max( 0, $retention_days - $days_in_trash ) : 0,
			'retentionDays'  => $retention_days,
			'expired'        => $expired,
			'parentId'       => 'page' === $post->post_type ? (int) $post->post_parent : 0,
			'previousStatus' => '' !== $prev_status ? $prev_status : 'draft',
			'canRestore'     => ! $expired,
		);
	}

	return rest_ensure_response(
		array(
			'retentionDays' => $retention_days,
			'items'         => $items,
		)
	);
}

/**
 * REST handler: POST /wp-mem/v1/transfer/trash/<id>
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_trash_page( WP_REST_Request $request ) {
	$page_id = (int) $request->get_param( 'id' );
	$post    = get_post( $page_id );

	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) || 'trash' === $post->post_status ) {
		return new WP_Error( 'wp_mem_not_found', __( 'Page could not be found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( ! current_user_can( 'delete_post', $post->ID ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to move this page to the trash.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$title  = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$result = wp_trash_post( $page_id );

	if ( ! $result ) {
		return new WP_Error( 'wp_mem_trash_failed', __( 'Could not move the page to the trash.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	return rest_ensure_response(
		array(
			'id'      => $page_id,
			'title'   => $title,
			'status'  => 'trash',
			'trashed' => true,
		)
	);
}

/**
 * REST handler: POST /wp-mem/v1/transfer/trash/<id>/restore
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_restore_trash( WP_REST_Request $request ) {
	$page_id = (int) $request->get_param( 'id' );
	$post    = get_post( $page_id );

	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) || 'trash' !== $post->post_status ) {
		return new WP_Error( 'wp_mem_not_in_trash', __( 'Page was not found in the trash.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( ! current_user_can( 'delete_post', $post->ID ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to restore this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$retention_days = wp_mem_transfer_trash_retention_days();
	$trash_time     = (int) get_post_meta( $post->ID, '_wp_trash_meta_time', true );
	if ( $retention_days > 0 && $trash_time > 0 ) {
		$days_in_trash = (int) floor( ( time() - $trash_time ) / DAY_IN_SECONDS );
		if ( $days_in_trash > $retention_days ) {
			return new WP_Error(
				'wp_mem_trash_expired',
				__( 'This page has passed the trash retention limit and can no longer be restored.', 'wp-mem' ),
				array( 'status' => 410 )
			);
		}
	}

	// Core restores to draft first, which clears the public choice. Only carry
	// it forward if the document was explicitly published before it was trashed.
	$prev_status = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
	if ( 'publish' === $prev_status && 'wp_mem_record' !== $post->post_type && '1' !== get_post_meta( $page_id, '_wp_mem_explicit_public', true ) ) {
		$prev_status = 'private';
	}
	$untrashed = wp_untrash_post( $page_id );

	if ( ! $untrashed ) {
		return new WP_Error( 'wp_mem_restore_failed', __( 'Could not restore the page from the trash.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	$type = get_post_type_object( $post->post_type );
	if ( in_array( $prev_status, array( 'publish', 'private' ), true ) && current_user_can( 'edit_post', $page_id ) && current_user_can( $type->cap->publish_posts ) ) {
		wp_update_post(
			array(
				'ID'            => $page_id,
				'post_status'   => $prev_status,
				'wp_mem_public' => 'publish' === $prev_status,
			)
		);
	}

	$restored = get_post( $page_id );

	return rest_ensure_response(
		array(
			'id'       => $page_id,
			'title'    => $restored ? html_entity_decode( get_the_title( $restored ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
			'status'   => $restored ? $restored->post_status : 'draft',
			'parentId' => $restored && 'page' === $restored->post_type ? (int) $restored->post_parent : 0,
			'restored' => true,
		)
	);
}

/**
 * Compute an ordered line-by-line diff (unchanged, removed, added).
 *
 * @param string $old_text Earlier text.
 * @param string $new_text Later text.
 * @return array[]
 */
function wp_mem_transfer_diff_lines( $old_text, $new_text ) {
	$old_norm = str_replace( array( "\r\n", "\r" ), "\n", trim( (string) $old_text ) );
	$new_norm = str_replace( array( "\r\n", "\r" ), "\n", trim( (string) $new_text ) );

	$a = '' === $old_norm ? array() : explode( "\n", $old_norm );
	$b = '' === $new_norm ? array() : explode( "\n", $new_norm );

	$m = count( $a );
	$n = count( $b );

	// Guard memory for very large documents.
	if ( $m * $n > 250000 ) {
		$diff = array();
		foreach ( $a as $line ) {
			$diff[] = array( 'type' => 'removed', 'text' => $line );
		}
		foreach ( $b as $line ) {
			$diff[] = array( 'type' => 'added', 'text' => $line );
		}
		return $diff;
	}

	$dp = array_fill( 0, $m + 1, array_fill( 0, $n + 1, 0 ) );
	for ( $i = $m - 1; $i >= 0; $i-- ) {
		for ( $j = $n - 1; $j >= 0; $j-- ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$dp[ $i ][ $j ] = $dp[ $i + 1 ][ $j + 1 ] + 1;
			} else {
				$dp[ $i ][ $j ] = max( $dp[ $i + 1 ][ $j ], $dp[ $i ][ $j + 1 ] );
			}
		}
	}

	$diff = array();
	$i    = 0;
	$j    = 0;
	while ( $i < $m && $j < $n ) {
		if ( $a[ $i ] === $b[ $j ] ) {
			$diff[] = array( 'type' => 'unchanged', 'text' => $a[ $i ] );
			$i++;
			$j++;
		} elseif ( $dp[ $i + 1 ][ $j ] >= $dp[ $i ][ $j + 1 ] ) {
			$diff[] = array( 'type' => 'removed', 'text' => $a[ $i ] );
			$i++;
		} else {
			$diff[] = array( 'type' => 'added', 'text' => $b[ $j ] );
			$j++;
		}
	}

	while ( $i < $m ) {
		$diff[] = array( 'type' => 'removed', 'text' => $a[ $i ] );
		$i++;
	}
	while ( $j < $n ) {
		$diff[] = array( 'type' => 'added', 'text' => $b[ $j ] );
		$j++;
	}

	return $diff;
}

/**
 * Resolve a readable author name for a post or revision.
 *
 * @param int $user_id User ID.
 * @return string
 */
function wp_mem_transfer_author_name( $user_id ) {
	$user = get_userdata( (int) $user_id );
	if ( $user instanceof WP_User && '' !== trim( $user->display_name ) ) {
		return $user->display_name;
	}
	return __( 'Unknown author', 'wp-mem' );
}

/**
 * Render a clean plain-text representation of post content for revision comparison.
 *
 * @param string $content Post content.
 * @return string
 */
function wp_mem_transfer_revision_plain_text( $content ) {
	$html = function_exists( 'do_blocks' ) ? do_blocks( (string) $content ) : (string) $content;
	$md   = wp_mem_transfer_html_to_markdown( wp_kses_post( $html ) );
	return $md;
}

/**
 * REST handler: GET /wp-mem/v1/transfer/revisions/<id>
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_list_revisions( WP_REST_Request $request ) {
	$page_id = (int) $request->get_param( 'id' );
	$post    = get_post( $page_id );

	if ( ! wp_mem_transfer_can_read_page( $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to inspect revisions for this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$revisions = wp_get_post_revisions(
		$page_id,
		array(
			'order'   => 'DESC',
			'orderby' => 'date ID',
		)
	);

	$list = array();
	foreach ( $revisions as $rev ) {
		if ( ! ( $rev instanceof WP_Post ) || (int) $rev->post_parent !== $page_id ) {
			continue;
		}
		$plain  = wp_mem_transfer_revision_plain_text( $rev->post_content );
		$list[] = array(
			'id'         => (int) $rev->ID,
			'title'      => html_entity_decode( $rev->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'authorId'   => (int) $rev->post_author,
			'authorName' => wp_mem_transfer_author_name( $rev->post_author ),
			'date'       => mysql2date( 'c', $rev->post_date_gmt, false ),
			'isAutosave' => (bool) wp_is_post_autosave( $rev ),
			'excerpt'    => wp_trim_words( $plain, 18, '...' ),
		);
	}

	return rest_ensure_response(
		array(
			'pageId'     => $page_id,
			'pageTitle'  => html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'canRestore' => current_user_can( 'edit_post', $post->ID ),
			'revisions'  => $list,
		)
	);
}

/**
 * REST handler: GET /wp-mem/v1/transfer/revisions/<id>/compare?from=<revId>&to=<revId|current>
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_compare_revisions( WP_REST_Request $request ) {
	$page_id = (int) $request->get_param( 'id' );
	$post    = get_post( $page_id );

	if ( ! wp_mem_transfer_can_read_page( $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to compare revisions for this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$from_id  = (int) $request->get_param( 'from' );
	$to_param = (string) $request->get_param( 'to' );
	if ( '' === $to_param ) {
		$to_param = 'current';
	}

	$from_rev = wp_get_post_revision( $from_id );
	if ( ! ( $from_rev instanceof WP_Post ) || (int) $from_rev->post_parent !== $page_id ) {
		return new WP_Error( 'wp_mem_invalid_revision', __( 'The selected revision does not belong to this page.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( 'current' === $to_param ) {
		$to_post = $post;
		$to_meta = array(
			'id'         => 0,
			'label'      => __( 'Current version', 'wp-mem' ),
			'title'      => html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'authorName' => wp_mem_transfer_author_name( $post->post_author ),
			'date'       => mysql2date( 'c', $post->post_modified_gmt, false ),
		);
	} else {
		$to_id   = (int) $to_param;
		$to_post = wp_get_post_revision( $to_id );
		if ( ! ( $to_post instanceof WP_Post ) || (int) $to_post->post_parent !== $page_id ) {
			return new WP_Error( 'wp_mem_invalid_revision', __( 'The comparison revision does not belong to this page.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		$to_meta = array(
			'id'         => (int) $to_post->ID,
			'label'      => sprintf( '#%d', (int) $to_post->ID ),
			'title'      => html_entity_decode( $to_post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'authorName' => wp_mem_transfer_author_name( $to_post->post_author ),
			'date'       => mysql2date( 'c', $to_post->post_date_gmt, false ),
		);
	}

	$from_title = html_entity_decode( $from_rev->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$from_text  = wp_mem_transfer_revision_plain_text( $from_rev->post_content );
	$to_text    = wp_mem_transfer_revision_plain_text( $to_post->post_content );

	return rest_ensure_response(
		array(
			'pageId'       => $page_id,
			'from'         => array(
				'id'         => (int) $from_rev->ID,
				'title'      => $from_title,
				'authorName' => wp_mem_transfer_author_name( $from_rev->post_author ),
				'date'       => mysql2date( 'c', $from_rev->post_date_gmt, false ),
			),
			'to'           => $to_meta,
			'titleChanged' => ( $from_title !== $to_meta['title'] ),
			'lines'        => wp_mem_transfer_diff_lines( $from_text, $to_text ),
		)
	);
}

/**
 * REST handler: POST /wp-mem/v1/transfer/revisions/<id>/restore
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_transfer_rest_restore_revision( WP_REST_Request $request ) {
	$page_id     = (int) $request->get_param( 'id' );
	$revision_id = (int) $request->get_param( 'revisionId' );
	$post        = get_post( $page_id );

	if ( ! wp_mem_transfer_can_read_page( $post ) ) {
		return new WP_Error( 'wp_mem_not_found', __( 'Page could not be found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to restore revisions on this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$revision = wp_get_post_revision( $revision_id );
	if ( ! ( $revision instanceof WP_Post ) || (int) $revision->post_parent !== $page_id ) {
		return new WP_Error(
			'wp_mem_revision_mismatch',
			__( 'That revision does not belong to this page and cannot be restored here.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$restored_id = wp_restore_post_revision( $revision_id );
	if ( ! $restored_id || is_wp_error( $restored_id ) ) {
		return new WP_Error( 'wp_mem_revision_restore_failed', __( 'Could not restore the selected revision.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	$updated = get_post( $page_id );

	return rest_ensure_response(
		array(
			'pageId'     => $page_id,
			'revisionId' => $revision_id,
			'title'      => $updated ? html_entity_decode( get_the_title( $updated ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
			'postStatus' => $updated ? $updated->post_status : 'draft',
			'restored'   => true,
		)
	);
}
