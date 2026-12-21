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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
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
 * @param string $url Raw URL.
 * @return string Safe URL or empty string.
 */
function wp_mem_transfer_sanitize_link_url( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}

	if ( 0 === strpos( $url, '#' ) || 0 === strpos( $url, '/' ) ) {
		return esc_url( $url );
	}

	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	if ( null === $scheme || '' === $scheme ) {
		return esc_url( $url );
	}

	if ( in_array( strtolower( $scheme ), array( 'http', 'https', 'mailto' ), true ) ) {
		return esc_url( $url, array( 'http', 'https', 'mailto' ) );
	}

	return '';
}

/**
 * Convert inline Markdown syntax into escaped safe HTML.
 *
 * @param string        $text          Raw inline Markdown text.
 * @param callable|null $link_rewriter Optional callback( string $url, bool $is_image ) => string.
 * @return string
 */
function wp_mem_transfer_markdown_inline( $text, $link_rewriter = null ) {
	$placeholders = array();

	// Protect inline code spans first so inner syntax stays literal.
	$text = preg_replace_callback(
		'/`([^`]+)`/',
		function ( $match ) use ( &$placeholders ) {
			$key                  = "\x1ACODE" . count( $placeholders ) . "\x1A";
			$placeholders[ $key ] = '<code>' . esc_html( $match[1] ) . '</code>';
			return $key;
		},
		$text
	);

	// Protect Markdown images ![alt](url).
	$text = preg_replace_callback(
		'/!\[([^\]]*)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/',
		function ( $match ) use ( &$placeholders, $link_rewriter ) {
			$alt = $match[1];
			$url = $match[2];
			if ( is_callable( $link_rewriter ) ) {
				$url = (string) call_user_func( $link_rewriter, $url, true );
			}
			$safe_url             = wp_mem_transfer_sanitize_link_url( $url );
			$key                  = "\x1AIMG" . count( $placeholders ) . "\x1A";
			$placeholders[ $key ] = '' !== $safe_url
				? '<img src="' . esc_attr( $safe_url ) . '" alt="' . esc_attr( $alt ) . '" />'
				: esc_html( $match[0] );
			return $key;
		},
		$text
	);

	// Protect Markdown links [label](url).
	$text = preg_replace_callback(
		'/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/',
		function ( $match ) use ( &$placeholders, $link_rewriter ) {
			$label = $match[1];
			$url   = $match[2];
			if ( is_callable( $link_rewriter ) ) {
				$url = (string) call_user_func( $link_rewriter, $url, false );
			}
			$safe_url             = wp_mem_transfer_sanitize_link_url( $url );
			$key                  = "\x1ALNK" . count( $placeholders ) . "\x1A";
			$placeholders[ $key ] = '' !== $safe_url
				? '<a href="' . esc_attr( $safe_url ) . '">' . esc_html( $label ) . '</a>'
				: esc_html( $label );
			return $key;
		},
		$text
	);

	// Escape remaining HTML characters.
	$escaped = esc_html( $text );

	// Strong & emphasis.
	$escaped = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $escaped );
	$escaped = preg_replace( '/__(.+?)__/', '<strong>$1</strong>', $escaped );
	$escaped = preg_replace( '/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/', '<em>$1</em>', $escaped );
	$escaped = preg_replace( '/(?<!_)_(?!_)(.+?)(?<!_)_(?!_)/', '<em>$1</em>', $escaped );

	if ( ! empty( $placeholders ) ) {
		$escaped = strtr( $escaped, $placeholders );
	}

	return $escaped;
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
		if ( preg_match( '/^#\s+(.+?)\s*#*$/', $trimmed, $m ) ) {
			$title = sanitize_text_field( wp_strip_all_tags( $m[1] ) );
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
		if ( preg_match( '/^#\s+(.+?)\s*#*$/', $trimmed, $m ) ) {
			// Keep an H1 that contains a Markdown link or image so references are never lost.
			if ( 1 === preg_match( '/!?\[[^\]]*\]\([^)]+\)/', $m[1] ) ) {
				return $markdown;
			}
			$title = sanitize_text_field( wp_strip_all_tags( $m[1] ) );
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
 * @param string $markdown Markdown text.
 * @return string[]
 */
function wp_mem_transfer_extract_markdown_targets( $markdown ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $markdown );
	$lines      = explode( "\n", $normalized );
	$total      = count( $lines );
	$targets    = array();
	$i          = 0;

	while ( $i < $total ) {
		$trimmed = trim( $lines[ $i ] );
		if ( preg_match( '/^```/', $trimmed ) ) {
			$i++;
			while ( $i < $total && ! preg_match( '/^```\s*$/', trim( $lines[ $i ] ) ) ) {
				$i++;
			}
			if ( $i < $total ) {
				$i++;
			}
			continue;
		}

		// Strip inline code spans before matching links/images so examples stay literal.
		$line = preg_replace( '/`[^`]+`/', '', $lines[ $i ] );
		if ( preg_match_all( '/!?\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', (string) $line, $matches ) ) {
			foreach ( $matches[1] as $target ) {
				$targets[] = $target;
			}
		}
		$i++;
	}

	return $targets;
}

/**
 * Convert Markdown into sanitized WordPress Gutenberg block markup.
 *
 * @param string        $markdown      Markdown source.
 * @param callable|null $link_rewriter Optional URL rewriter callback.
 * @return array{blocks:string,blockCount:int}
 */
function wp_mem_transfer_markdown_to_blocks( $markdown, $link_rewriter = null ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $markdown );
	$lines      = explode( "\n", $normalized );
	$total      = count( $lines );
	$blocks     = array();
	$i          = 0;

	while ( $i < $total ) {
		$line    = $lines[ $i ];
		$trimmed = trim( $line );

		if ( '' === $trimmed ) {
			$i++;
			continue;
		}

		// Fenced code block.
		if ( preg_match( '/^```/', $trimmed ) ) {
			$code_lines = array();
			$i++;
			while ( $i < $total && ! preg_match( '/^```\s*$/', trim( $lines[ $i ] ) ) ) {
				$code_lines[] = $lines[ $i ];
				$i++;
			}
			if ( $i < $total ) {
				$i++;
			}
			$code     = esc_html( implode( "\n", $code_lines ) );
			$blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>{$code}</code></pre>\n<!-- /wp:code -->";
			continue;
		}

		// Heading (# through ######).
		if ( preg_match( '/^(#{1,6})\s+(.+?)\s*#*$/', $trimmed, $m ) ) {
			$level    = strlen( $m[1] );
			$inner    = wp_mem_transfer_markdown_inline( $m[2], $link_rewriter );
			$attr     = ( 2 === $level ) ? '' : ' {"level":' . $level . '}';
			$blocks[] = "<!-- wp:heading{$attr} -->\n<h{$level} class=\"wp-block-heading\">{$inner}</h{$level}>\n<!-- /wp:heading -->";
			$i++;
			continue;
		}

		// Horizontal rule.
		if ( preg_match( '/^(?:-{3,}|\*{3,}|_{3,})$/', $trimmed ) ) {
			$blocks[] = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->";
			$i++;
			continue;
		}

		// Standalone image line.
		if ( preg_match( '/^!\[([^\]]*)\]\(([^)\s]+)(?:\s+"[^"]*")?\)$/', $trimmed, $m ) ) {
			$alt = $m[1];
			$url = $m[2];
			if ( is_callable( $link_rewriter ) ) {
				$url = (string) call_user_func( $link_rewriter, $url, true );
			}
			$safe_url = wp_mem_transfer_sanitize_link_url( $url );
			if ( '' !== $safe_url ) {
				$blocks[] = "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"" . esc_attr( $safe_url ) . '" alt="' . esc_attr( $alt ) . "\"/></figure>\n<!-- /wp:image -->";
			} else {
				$blocks[] = "<!-- wp:paragraph -->\n<p>" . esc_html( $trimmed ) . "</p>\n<!-- /wp:paragraph -->";
			}
			$i++;
			continue;
		}

		// Blockquote.
		if ( preg_match( '/^>\s?(.*)$/', $trimmed ) ) {
			$quote_lines = array();
			while ( $i < $total && preg_match( '/^>\s?(.*)$/', trim( $lines[ $i ] ), $qm ) ) {
				$quote_lines[] = wp_mem_transfer_markdown_inline( $qm[1], $link_rewriter );
				$i++;
			}
			$blocks[] = "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><p>" . implode( '<br />', $quote_lines ) . "</p></blockquote>\n<!-- /wp:quote -->";
			continue;
		}

		// Unordered list.
		if ( preg_match( '/^[-*+]\s+(.+)$/', $trimmed ) ) {
			$items = array();
			while ( $i < $total && preg_match( '/^[-*+]\s+(.+)$/', trim( $lines[ $i ] ), $lm ) ) {
				$items[] = '<li>' . wp_mem_transfer_markdown_inline( $lm[1], $link_rewriter ) . '</li>';
				$i++;
			}
			$blocks[] = "<!-- wp:list -->\n<ul>" . implode( '', $items ) . "</ul>\n<!-- /wp:list -->";
			continue;
		}

		// Ordered list.
		if ( preg_match( '/^\d+\.\s+(.+)$/', $trimmed ) ) {
			$items = array();
			while ( $i < $total && preg_match( '/^\d+\.\s+(.+)$/', trim( $lines[ $i ] ), $lm ) ) {
				$items[] = '<li>' . wp_mem_transfer_markdown_inline( $lm[1], $link_rewriter ) . '</li>';
				$i++;
			}
			$blocks[] = "<!-- wp:list {\"ordered\":true} -->\n<ol>" . implode( '', $items ) . "</ol>\n<!-- /wp:list -->";
			continue;
		}

		// Paragraph: accumulate until blank line or block boundary.
		$para_lines = array();
		while ( $i < $total ) {
			$cur = trim( $lines[ $i ] );
			if (
				'' === $cur ||
				preg_match( '/^(?:```|#{1,6}\s|>\s?|[-*+]\s|\d+\.\s|-{3,}$|\*{3,}$|_{3,}$)/', $cur )
			) {
				break;
			}
			$para_lines[] = wp_mem_transfer_markdown_inline( $lines[ $i ], $link_rewriter );
			$i++;
		}
		if ( ! empty( $para_lines ) ) {
			$blocks[] = "<!-- wp:paragraph -->\n<p>" . implode( '<br />', $para_lines ) . "</p>\n<!-- /wp:paragraph -->";
		}
	}

	$content = wp_kses_post( implode( "\n\n", $blocks ) );

	return array(
		'blocks'     => $content,
		'blockCount' => count( $blocks ),
	);
}

/**
 * Convert plain text into paragraph blocks, preserving literal punctuation and special characters.
 *
 * @param string $text Plain text content.
 * @return array{blocks:string,blockCount:int}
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
		$blocks[] = "<!-- wp:paragraph -->\n<p>" . implode( '<br />', $escaped ) . "</p>\n<!-- /wp:paragraph -->";
	}

	return array(
		'blocks'     => wp_kses_post( implode( "\n\n", $blocks ) ),
		'blockCount' => count( $blocks ),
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
		$name = sanitize_text_field( trim( $h ) );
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
				'value' => sanitize_textarea_field( $raw ),
			);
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

	$db_id = wp_insert_post(
		array(
			'post_type'   => 'wp_mem_db',
			'post_title'  => sanitize_text_field( $title ),
			'post_status' => current_user_can( 'publish_pages' ) ? 'private' : 'draft',
			'post_parent' => $parent_id > 0 ? $parent_id : 0,
			'post_author' => get_current_user_id(),
		),
		true
	);

	if ( is_wp_error( $db_id ) ) {
		return $db_id;
	}

	// Keep display names intact. Record fields and saved views share stable schema IDs.
	$title_column = $headers[0];
	$definitions  = array();
	$ids          = array();
	foreach ( $headers as $index => $column ) {
		if ( $column === $title_column && 'text' === $schema[ $column ] ) {
			continue;
		}
		$id = 'csv_' . ( $index + 1 );
		$ids[ $column ] = $id;
		$definitions[] = array(
			'id'      => $id,
			'name'    => sanitize_text_field( $column ),
			'type'    => $schema[ $column ],
			'options' => array(),
			'default' => null,
		);
	}
	update_post_meta( $db_id, '_wp_mem_db_schema', $definitions );
	update_post_meta( $db_id, '_wp_mem_title_column', sanitize_text_field( $title_column ) );

	$imported       = array();
	$record_row_map = array();
	$errors         = array();
	$rejected_count = 0;

	foreach ( $rows as $idx => $row ) {
		$row_number = $idx + 2; // 1-based line number including header row.
		$row_errors = array();
		$fields     = array();

		foreach ( $headers as $col ) {
			$raw  = isset( $row[ $col ] ) ? (string) $row[ $col ] : '';
			$type = $schema[ $col ];
			$res  = wp_mem_transfer_convert_csv_cell( $raw, $type );

			if ( ! $res['ok'] ) {
				$row_errors[] = array(
					'row'          => $row_number,
					'column'       => $col,
					'value'        => sanitize_text_field( $raw ),
					'expectedType' => $type,
					'message'      => $res['message'],
				);
			} else {
				$fields[ $col ] = $res['value'];
			}
		}

		if ( ! empty( $row_errors ) ) {
			$rejected_count++;
			foreach ( $row_errors as $err ) {
				$errors[] = $err;
			}
			continue;
		}

		$raw_title    = isset( $fields[ $title_column ] ) ? (string) $fields[ $title_column ] : '';
		$record_title = '' !== trim( $raw_title )
			? sanitize_text_field( $raw_title )
			: sprintf(
				/* translators: %d: row number */
				__( 'Row %d', 'wp-mem' ),
				$row_number
			);

		$record_id = wp_insert_post(
			array(
				'post_type'    => 'wp_mem_record',
				'post_title'   => $record_title,
				'post_content' => '',
				'post_status'  => $post_status,
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $record_id ) ) {
			$rejected_count++;
			$errors[] = array(
				'row'          => $row_number,
				'column'       => $title_column,
				'value'        => $record_title,
				'expectedType' => 'record',
				'message'      => $record_id->get_error_message(),
			);
			continue;
		}

		update_post_meta( $record_id, '_wp_mem_db', (int) $db_id );
		$stored = array();
		foreach ( $ids as $column => $id ) {
			$stored[ $id ] = $fields[ $column ] ?? null;
		}
		update_post_meta( $record_id, '_wp_mem_fields', wp_slash( $stored ) );

		$record_row_map[ $idx ] = (int) $record_id;
		$imported[]             = array(
			'id'     => (int) $record_id,
			'title'  => $record_title,
			'fields' => $fields,
		);
	}

	return array(
		'database'      => array(
			'id'      => (int) $db_id,
			'title'   => sanitize_text_field( $title ),
			'columns' => array_values( $headers ),
			'schema'  => $schema,
		),
		'importedCount' => count( $imported ),
		'rejectedCount' => $rejected_count,
		'records'       => $imported,
		'recordRowMap'  => $record_row_map,
		'errors'        => $errors,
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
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
		$exact_db_folders[ $d['exactFolderKey'] ][]       = $db_idx;
		$stripped_db_folders[ $d['strippedFolderKey'] ][] = $db_idx;
	}

	// Pass 3: Separate Notion database row Markdown files from standalone pages.
	$pages             = array();
	$record_pages      = array();
	$consumed_db_rows  = array();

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
	foreach ( $record_pages as $rp ) {
		$exact_folder_to_record[ $rp['folderKey'] ]             = $rp['path'];
		$stripped_folder_to_record[ $rp['strippedFolderKey'] ][] = $rp['path'];
	}

	$resolve_owner_page = function ( $item_path, $dir, $warn_on_ambiguous ) use (
		$exact_folder_to_page,
		$stripped_folder_to_page,
		$page_links_by_path,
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
			if ( $warn_on_ambiguous ) {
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
			if ( isset( $exact_folder_to_record[ $cursor ] ) ) {
				$owner_record = $exact_folder_to_record[ $cursor ];
				break;
			}
			if ( isset( $stripped_folder_to_record[ $cursor ] ) && 1 === count( $stripped_folder_to_record[ $cursor ] ) ) {
				$owner_record = $stripped_folder_to_record[ $cursor ][0];
				break;
			}
			$slash  = strrpos( $cursor, '/' );
			$cursor = ( false === $slash ) ? '' : substr( $cursor, 0, $slash );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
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

		$att_id = function_exists( 'wp_mem_media_with_private_upload' )
			? wp_mem_media_with_private_upload(
				$parent_id,
				static fn() => media_handle_sideload( $file_array, $parent_id )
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
		return rest_ensure_response(
			array(
				'kind'        => 'markdown',
				'filename'    => $upload['filename'],
				'title'       => $title,
				'blockCount'  => $converted['blockCount'],
				'previewHtml' => wp_kses_post( function_exists( 'do_blocks' ) ? do_blocks( $converted['blocks'] ) : $converted['blocks'] ),
				'warnings'    => array(),
			)
		);
	}

	if ( 'text' === $kind ) {
		$title     = wp_mem_transfer_clean_title( $upload['filename'] );
		$converted = wp_mem_transfer_plaintext_to_blocks( $upload['content'] );
		return rest_ensure_response(
			array(
				'kind'        => 'text',
				'filename'    => $upload['filename'],
				'title'       => $title,
				'blockCount'  => $converted['blockCount'],
				'previewHtml' => wp_kses_post( function_exists( 'do_blocks' ) ? do_blocks( $converted['blocks'] ) : $converted['blocks'] ),
				'warnings'    => array(),
			)
		);
	}

	if ( 'csv' === $kind ) {
		$parsed = wp_mem_transfer_parse_csv( $upload['content'] );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$inferred = wp_mem_transfer_infer_column_types( $parsed['headers'], $parsed['rows'] );
		return rest_ensure_response(
			array(
				'kind'          => 'csv',
				'filename'      => $upload['filename'],
				'title'         => wp_mem_transfer_clean_title( $upload['filename'] ),
				'headers'       => $parsed['headers'],
				'inferredTypes' => $inferred,
				'sampleRows'    => array_slice( $parsed['rows'], 0, 10 ),
				'totalRows'     => count( $parsed['rows'] ),
				'warnings'      => array(),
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
			in_array( $parent_post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ||
			! current_user_can( 'edit_post', $parent_post->ID )
		) {
			return new WP_Error( 'wp_mem_invalid_parent', __( 'You do not have permission to import under the selected parent page.', 'wp-mem' ), array( 'status' => 403 ) );
		}
	} else {
		$parent_id = 0;
	}

	$post_status    = wp_mem_transfer_resolve_import_status( $request->get_param( 'status' ) );
	$explicit_title = sanitize_text_field( (string) $request->get_param( 'title' ) );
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

		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_content' => $converted['blocks'],
				'post_status'  => $post_status,
				'post_parent'  => $parent_id,
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $page_id ) ) {
			return $page_id;
		}

		return rest_ensure_response(
			array(
				'kind'       => $kind,
				'page'       => array(
					'id'         => (int) $page_id,
					'title'      => $title,
					'status'     => $post_status,
					'blockCount' => $converted['blockCount'],
				),
				'warnings'   => array(),
			)
		);
	}

	if ( 'csv' === $kind ) {
		$parsed = wp_mem_transfer_parse_csv( $upload['content'] );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$raw_types    = $request->get_param( 'columnTypes' );
		$column_types = array();
		if ( is_string( $raw_types ) && '' !== $raw_types ) {
			$decoded = json_decode( $raw_types, true );
			if ( is_array( $decoded ) ) {
				$column_types = $decoded;
			}
		} elseif ( is_array( $raw_types ) ) {
			$column_types = $raw_types;
		}

		if ( empty( $column_types ) ) {
			$column_types = wp_mem_transfer_infer_column_types( $parsed['headers'], $parsed['rows'] );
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
				'warnings'      => array(),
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
				array(
					'post_type'    => 'page',
					'post_title'   => $page['title'],
					'post_content' => '',
					'post_status'  => $post_status,
					'post_parent'  => $resolved_parent,
					'post_author'  => get_current_user_id(),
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

			$owner_id = $parent_id;
			if ( null !== $asset['ownerPagePath'] && isset( $path_to_page_id[ $asset['ownerPagePath'] ] ) ) {
				$owner_id = $path_to_page_id[ $asset['ownerPagePath'] ];
			} elseif ( null !== $asset['ownerRecordPath'] && isset( $path_to_record_id[ $asset['ownerRecordPath'] ] ) ) {
				$owner_id = $path_to_record_id[ $asset['ownerRecordPath'] ];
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
				array(
					'ID'           => $page_id,
					'post_content' => $converted['blocks'],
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
					array(
						'ID'           => $record_id,
						'post_content' => $converted['blocks'],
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
 * Recursively serialize DOMNode children into Markdown.
 *
 * @param DOMNode $node Parent DOM node.
 * @return string
 */
function wp_mem_transfer_dom_children_to_markdown( DOMNode $node ) {
	$out = '';
	foreach ( $node->childNodes as $child ) {
		$out .= wp_mem_transfer_dom_node_to_markdown( $child );
	}
	return $out;
}

/**
 * Convert a single DOMNode to Markdown.
 *
 * @param DOMNode $node DOM node.
 * @return string
 */
function wp_mem_transfer_dom_node_to_markdown( DOMNode $node ) {
	if ( XML_TEXT_NODE === $node->nodeType ) {
		return preg_replace( '/[ \t]+/', ' ', $node->nodeValue );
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
			$text  = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			return '' !== $text ? str_repeat( '#', $level ) . ' ' . $text . "\n\n" : '';

		case 'p':
			$text = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			return '' !== $text ? $text . "\n\n" : '';

		case 'br':
			return "\n";

		case 'strong':
		case 'b':
			$text = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			return '' !== $text ? '**' . $text . '**' : '';

		case 'em':
		case 'i':
			$text = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			return '' !== $text ? '*' . $text . '*' : '';

		case 'code':
			if ( $node->parentNode && 'pre' === strtolower( $node->parentNode->nodeName ) ) {
				return $node->nodeValue;
			}
			return '`' . $node->nodeValue . '`';

		case 'pre':
			$code = trim( $node->nodeValue, "\n" );
			return "```\n" . $code . "\n```\n\n";

		case 'a':
			$href  = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'href' ) ) : '';
			$label = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			if ( '' === $href ) {
				return $label;
			}
			return '[' . ( '' !== $label ? $label : $href ) . '](' . $href . ')';

		case 'img':
			$src = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'src' ) ) : '';
			$alt = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'alt' ) ) : '';
			return '' !== $src ? '![' . $alt . '](' . $src . ')' : '';

		case 'figure':
			$inner = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			return '' !== $inner ? $inner . "\n\n" : '';

		case 'figcaption':
			$text = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			return '' !== $text ? "\n*" . $text . '*' : '';

		case 'ul':
			$lines = array();
			foreach ( $node->childNodes as $li ) {
				if ( XML_ELEMENT_NODE === $li->nodeType && 'li' === strtolower( $li->nodeName ) ) {
					$lines[] = '- ' . trim( wp_mem_transfer_dom_children_to_markdown( $li ) );
				}
			}
			return ! empty( $lines ) ? implode( "\n", $lines ) . "\n\n" : '';

		case 'ol':
			$lines = array();
			$num   = 1;
			foreach ( $node->childNodes as $li ) {
				if ( XML_ELEMENT_NODE === $li->nodeType && 'li' === strtolower( $li->nodeName ) ) {
					$lines[] = $num . '. ' . trim( wp_mem_transfer_dom_children_to_markdown( $li ) );
					$num++;
				}
			}
			return ! empty( $lines ) ? implode( "\n", $lines ) . "\n\n" : '';

		case 'blockquote':
			$inner = trim( wp_mem_transfer_dom_children_to_markdown( $node ) );
			if ( '' === $inner ) {
				return '';
			}
			$quoted = array_map(
				function ( $line ) {
					return '> ' . $line;
				},
				explode( "\n", $inner )
			);
			return implode( "\n", $quoted ) . "\n\n";

		case 'hr':
			return "---\n\n";

		case 'script':
		case 'style':
			return '';

		default:
			return wp_mem_transfer_dom_children_to_markdown( $node );
	}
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

	$title        = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$slug         = sanitize_title( $title );
	$base_name    = '' !== $slug ? $slug : 'page-' . $page_id;
	$safe_content = function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' )
		? wp_mem_permissions_filter_blocks_for_viewer( (string) $post->post_content )
		: (string) $post->post_content;
	$raw_html     = function_exists( 'do_blocks' ) ? do_blocks( $safe_content ) : $safe_content;
	$clean_html   = wp_kses_post( $raw_html );
	$attachments  = wp_mem_transfer_page_attachments( $page_id );

	// Filter attachments to those not already referenced in body HTML.
	$extra_attachments = array();
	foreach ( $attachments as $att ) {
		if ( false === strpos( $clean_html, $att['url'] ) ) {
			$extra_attachments[] = $att;
		}
	}

	if ( 'markdown' === $format ) {
		$body_md = wp_mem_transfer_html_to_markdown( $clean_html );
		$parts   = array();

		// Prepend title as H1 unless body already begins with an identical H1.
		if ( 0 !== strpos( ltrim( $body_md ), '# ' . $title ) ) {
			$parts[] = '# ' . $title;
		}
		if ( '' !== $body_md ) {
			$parts[] = $body_md;
		}
		if ( ! empty( $extra_attachments ) ) {
			$att_lines = array( '## ' . __( 'Attachments', 'wp-mem' ) );
			foreach ( $extra_attachments as $att ) {
				$att_lines[] = '- [' . $att['title'] . '](' . $att['url'] . ')';
			}
			$parts[] = implode( "\n", $att_lines );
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
		. "<style>body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;line-height:1.65;color:#1f2328;max-width:740px;margin:2.5rem auto;padding:0 1.25rem}img{max-width:100%;height:auto}pre{background:#f6f8fa;padding:1rem;border-radius:6px;overflow:auto}blockquote{border-left:3px solid #d0d7de;margin:1rem 0;padding:.25rem 1rem;color:#57606a}</style>\n"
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
 * Format a single RFC 4180 CSV line.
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
		} elseif ( is_array( $cell ) || is_object( $cell ) ) {
			$str = wp_json_encode( $cell );
		} else {
			$str = (string) $cell;
		}

		if ( preg_match( '/[,"\r\n]/', $str ) ) {
			$str = '"' . str_replace( '"', '""', $str ) . '"';
		}
		$escaped[] = $str;
	}
	return implode( ',', $escaped );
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

	$db_title   = html_entity_decode( get_the_title( $db_post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$schema = wp_mem_databases_get_schema( $db_id );
	$query  = (string) $request->get_param( 'query' );
	$has_explicit = '' !== $query;
	$visible = array();
	if ( $has_explicit ) {
		$args = json_decode( $query, true );
		if ( ! is_array( $args ) || empty( $args['viewId'] ) || ! is_string( $args['viewId'] ) ) {
			return new WP_Error( 'wp_mem_invalid_view', __( 'Select a saved view to export.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		// Reapply the same search, filters, permissions and ordering across every page.
		$args = array_intersect_key( $args, array_flip( array( 'viewId', 'search', 'presetId', 'filters', 'sort' ) ) );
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

	$labels = array_column( $schema, 'name', 'id' );
	$keys = $visible ? array_values( array_intersect( $visible, array_keys( $labels ) ) ) : array_keys( $labels );
	$columns = array( get_post_meta( $db_id, '_wp_mem_title_column', true ) ?: 'Title' );
	foreach ( $keys as $key ) {
		$columns[] = $labels[ $key ];
	}
	$csv_lines = array( wp_mem_transfer_format_csv_line( $columns ) );
	foreach ( $ordered as $record ) {
		$row_cells = array( $record['title'] );
		foreach ( $keys as $key ) {
			$row_cells[] = $record['fields'][ $key ] ?? null;
		}
		$csv_lines[] = wp_mem_transfer_format_csv_line( $row_cells );
	}

	$slug     = sanitize_title( $db_title );
	$suffix   = $has_explicit ? '-view' : '';
	$filename = ( '' !== $slug ? $slug : 'database-' . $db_id ) . $suffix . '.csv';

	return rest_ensure_response(
		array(
			'databaseId' => $db_id,
			'filename'   => $filename,
			'mimeType'   => 'text/csv; charset=utf-8',
			'columns'    => $columns,
			'rowCount'   => count( $ordered ),
			'content'    => implode( "\n", $csv_lines ) . "\n",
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
