<?php
/**
 * Portable complete workspace offline archive export (#361).
 *
 * Packages readable pages and posts with hierarchy, database schemas/views/records/relations,
 * original attachment bytes, rewritten offline relative links, and a machine-readable manifest
 * into a ZIP archive. Strictly separate from site backup/restore (#360): never exports
 * credentials, tokens, user secrets, site options, or unrelated site data.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_FORMAT' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_FORMAT', 'wp-mem-workspace-export' );
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_SCHEMA_VERSION' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_SCHEMA_VERSION', '1.0' );
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_BATCH_SIZE' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_BATCH_SIZE', 50 );
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_MAX_BYTES' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_MAX_BYTES', 100 * 1024 * 1024 ); // 100 MB
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_MAX_FILE_BYTES' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_MAX_FILE_BYTES', 25 * 1024 * 1024 ); // 25 MB
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_MAX_OBJECTS' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_MAX_OBJECTS', 5000 );
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_MCP_INLINE_MAX_BYTES' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_MCP_INLINE_MAX_BYTES', 5 * 1024 * 1024 ); // 5 MB
}
if ( ! defined( 'WP_MEM_WORKSPACE_EXPORT_TTL' ) ) {
	define( 'WP_MEM_WORKSPACE_EXPORT_TTL', 900 ); // 15 minutes
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_workspace_export_register_routes' );
	add_filter( 'wp_mem_entry_config', 'wp_mem_workspace_export_entry_config' );
	add_filter( 'rest_pre_serve_request', 'wp_mem_workspace_export_serve_binary', 10, 4 );
}

/**
 * Expose owner export capability flag to the workspace shell config.
 *
 * @param array<string, mixed> $config Workspace config.
 * @return array<string, mixed>
 */
function wp_mem_workspace_export_entry_config( array $config ): array {
	$config['canExportWorkspace'] = wp_mem_workspace_export_can_export();
	return $config;
}

/**
 * Check whether the current (or given) user is a workspace owner permitted to run full exports.
 *
 * Requires both WordPress `export` and `manage_options` capabilities so members, editors,
 * authors, contributors, and subscribers cannot initiate or retrieve full workspace exports.
 *
 * @param int $user_id Optional user ID (0 means current user).
 * @return bool
 */
function wp_mem_workspace_export_can_export( int $user_id = 0 ): bool {
	$allowed = false;
	if ( $user_id > 0 ) {
		$allowed = function_exists( 'user_can' ) && user_can( $user_id, 'export' ) && user_can( $user_id, 'manage_options' );
	} elseif ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() && function_exists( 'current_user_can' ) ) {
		$allowed = current_user_can( 'export' ) && current_user_can( 'manage_options' );
	}

	if ( function_exists( 'apply_filters' ) ) {
		return (bool) apply_filters( 'wp_mem_workspace_export_can_export', $allowed, $user_id );
	}
	return $allowed;
}

/**
 * REST permission callback enforcing owner export access.
 *
 * @return bool|WP_Error
 */
function wp_mem_workspace_export_rest_permission() {
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in as a workspace owner to export the workspace.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	if ( ! wp_mem_workspace_export_can_export() ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'Only workspace owners can export the complete workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Register scoped REST endpoints for portable workspace export (#361).
 */
function wp_mem_workspace_export_register_routes(): void {
	$namespace = 'wp-mem/v1';

	register_rest_route(
		$namespace,
		'/workspace-export',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_workspace_export_rest_create',
			'permission_callback' => 'wp_mem_workspace_export_rest_permission',
			'args'                => array(
				'includeDrafts'        => array(
					'type'    => 'boolean',
					'default' => true,
				),
				'includePrivate'       => array(
					'type'    => 'boolean',
					'default' => true,
				),
				'includeArchiveBase64' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
		)
	);

	register_rest_route(
		$namespace,
		'/workspace-export/(?P<id>exp_[a-f0-9]{32})',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_workspace_export_rest_get',
				'permission_callback' => 'wp_mem_workspace_export_rest_permission',
				'args'                => array(
					'includeArchiveBase64' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_workspace_export_rest_delete',
				'permission_callback' => 'wp_mem_workspace_export_rest_permission',
			),
		)
	);

	register_rest_route(
		$namespace,
		'/workspace-export/(?P<id>exp_[a-f0-9]{32})/download',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_workspace_export_rest_download',
			'permission_callback' => 'wp_mem_workspace_export_rest_permission',
			'args'                => array(
				'consume' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			),
		)
	);
}

// =========================================================================
// Pure, testable path, pagination, metadata, CSV, and link helpers
// =========================================================================

/**
 * Paginate through any result set beyond a single page without loading unbounded batches.
 *
 * @param callable $fetch_page Callback accepting (int $page, int $batch_size): array.
 * @param int      $batch_size Positive items per page.
 * @param int      $max_pages  Hard safety upper bound on pages.
 * @return array<int, mixed>
 */
function wp_mem_workspace_export_paginate( callable $fetch_page, int $batch_size = WP_MEM_WORKSPACE_EXPORT_BATCH_SIZE, int $max_pages = 500 ): array {
	$batch_size = max( 1, $batch_size );
	$max_pages  = max( 1, $max_pages );
	$all        = array();

	for ( $page = 1; $page <= $max_pages; $page++ ) {
		$batch = $fetch_page( $page, $batch_size );
		if ( ! is_array( $batch ) || empty( $batch ) ) {
			break;
		}
		foreach ( $batch as $item ) {
			$all[] = $item;
		}
		if ( count( $batch ) < $batch_size ) {
			break;
		}
	}

	return $all;
}

/**
 * Return the canonical unfiltered stored title for export without WordPress
 * visibility prefixes ("Private: ", "Protected: ") injected by get_the_title().
 *
 * @param object|array<string, mixed>|string $post_or_title Post object, associative array, or raw title string.
 * @param string                             $fallback      Fallback title when stored title is blank.
 * @return string
 */
function wp_mem_workspace_export_canonical_title( $post_or_title, string $fallback = 'Untitled' ): string {
	if ( is_object( $post_or_title ) ) {
		$raw = isset( $post_or_title->post_title ) ? (string) $post_or_title->post_title : '';
	} elseif ( is_array( $post_or_title ) ) {
		$raw = isset( $post_or_title['post_title'] )
			? (string) $post_or_title['post_title']
			: (string) ( $post_or_title['title'] ?? '' );
	} else {
		$raw = (string) $post_or_title;
	}

	$clean   = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $raw ) : strip_tags( $raw );
	$decoded = html_entity_decode( $clean, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$trimmed = trim( $decoded );

	return '' !== $trimmed ? $trimmed : $fallback;
}

/**
 * Derive portable visibility metadata from stored WordPress status and password state
 * so visibility is tracked as structured metadata instead of altering document titles.
 *
 * @param string $post_status  WordPress post_status (publish, private, draft, pending, future).
 * @param bool   $has_password Whether the post has a non-empty post_password.
 * @param string $post_type    WordPress post_type (page, post, wp_mem_db, wp_mem_record).
 * @return string One of: public, workspace, private, protected, draft.
 */
function wp_mem_workspace_export_object_visibility( string $post_status, bool $has_password = false, string $post_type = 'page' ): string {
	if ( $has_password ) {
		return 'protected';
	}
	if ( 'private' === $post_status ) {
		return 'private';
	}
	if ( in_array( $post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return 'draft';
	}
	if ( in_array( $post_type, array( 'wp_mem_db', 'wp_mem_record' ), true ) ) {
		return 'workspace';
	}
	return 'public';
}

/**
 * Sanitize a single archive path segment while preserving readable UTF-8 Unicode names.
 *
 * Removes control characters, path separators, reserved filesystem characters, traversal
 * sequences, and Windows reserved device names, and bounds length in Unicode code points.
 *
 * @param string $raw      Raw title or filename stem.
 * @param string $fallback Fallback ASCII stem when sanitized result is empty.
 * @param int    $max_len  Maximum characters (default 64).
 * @return string
 */
function wp_mem_workspace_export_sanitize_segment( string $raw, string $fallback = 'item', int $max_len = 64 ): string {
	$clean = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$clean = str_replace( "\0", '', $clean );
	// Strip ASCII control characters and unsafe path characters.
	$clean = preg_replace( '/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '-', $clean );
	if ( ! is_string( $clean ) ) {
		$clean = '';
	}
	// Replace whitespace runs with single spaces, collapse dashes, trim edge dots/spaces/dashes.
	$clean = preg_replace( '/\s+/u', ' ', $clean );
	$clean = preg_replace( '/-{2,}/', '-', (string) $clean );
	$clean = preg_replace( '/\.{2,}/', '.', (string) $clean );
	$clean = trim( (string) $clean, " \t\n\r\0\x0B.-_" );

	if ( '' !== $clean && function_exists( 'mb_substr' ) && mb_strlen( $clean, 'UTF-8' ) > $max_len ) {
		$clean = trim( mb_substr( $clean, 0, $max_len, 'UTF-8' ), " .-\t_" );
	} elseif ( '' !== $clean && strlen( $clean ) > $max_len * 4 ) {
		$clean = trim( substr( $clean, 0, $max_len ), " .-\t_" );
	}

	// Reject Windows reserved device names regardless of case.
	if ( '' === $clean || 1 === preg_match( '/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i', $clean ) ) {
		return $fallback;
	}

	return $clean;
}

/**
 * Sanitize a filename extension (ASCII alphanumerics only).
 *
 * @param string $ext Raw extension without leading dot.
 * @return string Lowercase sanitized extension or empty string.
 */
function wp_mem_workspace_export_sanitize_extension( string $ext ): string {
	$clean = strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', $ext ) );
	return strlen( $clean ) > 12 ? substr( $clean, 0, 12 ) : $clean;
}

/**
 * Normalize a path key for case-insensitive uniqueness checks (safe on macOS/Windows/Linux).
 *
 * @param string $path Archive-relative path.
 * @return string
 */
function wp_mem_workspace_export_path_key( string $path ): string {
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
}

/**
 * Allocate a stable, collision-free archive path (case-insensitively unique).
 *
 * @param string              $dir        Parent directory inside archive (no leading/trailing slash).
 * @param string              $stem       Sanitized filename stem.
 * @param string              $ext        Extension including leading dot (or empty string).
 * @param int                 $object_id  Stable WordPress object ID used to disambiguate collisions.
 * @param array<string, bool> $used_paths Reference map of lowercase allocated paths.
 * @return string Allocated UTF-8 archive path.
 */
function wp_mem_workspace_export_unique_path( string $dir, string $stem, string $ext, int $object_id, array &$used_paths ): string {
	$prefix    = '' !== $dir ? trim( $dir, '/' ) . '/' : '';
	$candidate = $prefix . $stem . $ext;
	$key       = wp_mem_workspace_export_path_key( $candidate );

	if ( ! isset( $used_paths[ $key ] ) ) {
		$used_paths[ $key ] = true;
		return $candidate;
	}

	$disambiguated = $prefix . $stem . '-' . $object_id . $ext;
	$key           = wp_mem_workspace_export_path_key( $disambiguated );
	if ( ! isset( $used_paths[ $key ] ) ) {
		$used_paths[ $key ] = true;
		return $disambiguated;
	}

	$suffix = 2;
	do {
		$next = $prefix . $stem . '-' . $object_id . '-' . $suffix . $ext;
		$key  = wp_mem_workspace_export_path_key( $next );
		++$suffix;
	} while ( isset( $used_paths[ $key ] ) );

	$used_paths[ $key ] = true;
	return $next;
}

/**
 * Allocate a unique base path (without extension) when multiple sibling extensions (.md, .html)
 * and optional child directory share the same stem.
 *
 * @param string              $dir        Parent directory inside archive.
 * @param string              $stem       Sanitized stem.
 * @param int                 $object_id  Object ID for deterministic disambiguation.
 * @param array<string, bool> $used_stems Reference map of lowercase allocated base paths.
 * @return string Allocated base path without extension (e.g. "pages/Handbook").
 */
function wp_mem_workspace_export_unique_stem( string $dir, string $stem, int $object_id, array &$used_stems ): string {
	return wp_mem_workspace_export_unique_path( $dir, $stem, '', $object_id, $used_stems );
}

/**
 * Compute a POSIX relative path from one archive file to another archive file.
 *
 * @param string $from_file Source file path inside the archive (e.g. "pages/parent/child.md").
 * @param string $to_file   Target file path inside the archive (e.g. "attachments/diagram.png").
 * @return string Relative path (e.g. "../../attachments/diagram.png").
 */
function wp_mem_workspace_export_relative_path( string $from_file, string $to_file ): string {
	$from_dir = dirname( str_replace( '\\', '/', ltrim( $from_file, '/' ) ) );
	$from_seg = ( '.' === $from_dir || '' === $from_dir ) ? array() : explode( '/', $from_dir );
	$to_seg   = explode( '/', str_replace( '\\', '/', ltrim( $to_file, '/' ) ) );

	$common = 0;
	$limit  = min( count( $from_seg ), count( $to_seg ) - 1 );
	while ( $common < $limit && $from_seg[ $common ] === $to_seg[ $common ] ) {
		++$common;
	}

	$up   = array_fill( 0, count( $from_seg ) - $common, '..' );
	$down = array_slice( $to_seg, $common );
	return implode( '/', array_merge( $up, $down ) );
}

/**
 * Percent-encode individual segments of a relative archive path for HTML/Markdown URLs.
 *
 * @param string $relative_path Relative POSIX path.
 * @return string
 */
function wp_mem_workspace_export_encode_href( string $relative_path ): string {
	$parts = explode( '/', $relative_path );
	$out   = array();
	foreach ( $parts as $segment ) {
		$out[] = ( '.' === $segment || '..' === $segment ) ? $segment : rawurlencode( $segment );
	}
	return implode( '/', $out );
}

/**
 * Determine whether a metadata key looks like a credential, token, secret, or internal share grant.
 *
 * @param string $key Meta key or field name.
 * @return bool
 */
function wp_mem_workspace_export_is_secret_key( string $key ): bool {
	return 1 === preg_match(
		'/(pass(word)?|secret|token|auth|api[_-]?key|private[_-]?key|credential|cookie|session|nonce|salt|oauth|bearer|jwt|hash|webhook|smtp|sharing_(links|invites|grants)|edit_lock|application_passwords|user_activation_key)/i',
		$key
	);
}

/**
 * Allowlist and sanitize post metadata for portable export, stripping credentials and tokens.
 *
 * @param array<string, mixed> $meta Raw key => value metadata map.
 * @return array<string, mixed> Filtered portable metadata map.
 */
function wp_mem_workspace_export_filter_metadata( array $meta ): array {
	static $allowed_keys = array(
		'_wp_mem_explicit_public'  => true,
		'_wp_mem_visibility'       => true,
		'_wp_mem_title_column'     => true,
		'_wp_mem_wiki_home'        => true,
		'_wp_mem_wiki_root'        => true,
		'_wp_mem_wiki_verified_at' => true,
		'_wp_mem_wiki_verified_by' => true,
		'_wp_mem_icon'             => true,
		'_thumbnail_id'            => true,
		'_wp_mem_record_rev'       => true,
		'_wp_mem_modified_at'      => true,
		'_wp_mem_last_editor'      => true,
	);

	$clean = array();
	foreach ( $meta as $key => $value ) {
		$key_str = (string) $key;
		if ( ! isset( $allowed_keys[ $key_str ] ) || wp_mem_workspace_export_is_secret_key( $key_str ) ) {
			continue;
		}
		if ( is_array( $value ) ) {
			$filtered_nested = wp_mem_workspace_export_strip_secret_array( $value );
			if ( ! empty( $filtered_nested ) ) {
				$clean[ $key_str ] = $filtered_nested;
			}
		} elseif ( is_scalar( $value ) || null === $value ) {
			$clean[ $key_str ] = $value;
		}
	}

	return $clean;
}

/**
 * Recursively strip secret-looking keys from an associative metadata array.
 *
 * @param array<mixed> $data Input array.
 * @return array<mixed>
 */
function wp_mem_workspace_export_strip_secret_array( array $data ): array {
	$out = array();
	foreach ( $data as $k => $v ) {
		if ( is_string( $k ) && wp_mem_workspace_export_is_secret_key( $k ) ) {
			continue;
		}
		if ( is_array( $v ) ) {
			$out[ $k ] = wp_mem_workspace_export_strip_secret_array( $v );
		} elseif ( is_scalar( $v ) || null === $v ) {
			$out[ $k ] = $v;
		}
	}
	return $out;
}

/**
 * Format a single database field value for typed CSV export.
 *
 * Uses display names for people (never email addresses) and resolves accessible relation
 * targets as "Title (#ID)" joined with "; ".
 *
 * @param array<string, mixed> $field_def         Schema field definition.
 * @param mixed                $value             Formatted field value.
 * @param array<int, array<string, mixed>> $resolved_relations Resolved relation list for this field.
 * @param callable|null        $person_resolver   Optional user ID => display name resolver.
 * @return string|int|float|bool|null
 */
function wp_mem_workspace_export_csv_cell( array $field_def, $value, array $resolved_relations = array(), ?callable $person_resolver = null ) {
	$type = (string) ( $field_def['type'] ?? 'text' );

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
 * Format an RFC 4180 CSV line with spreadsheet formula neutralization
 * (reusing wp_mem_transfer_format_csv_line when loaded).
 *
 * @param array<int, mixed> $cells Row cell values.
 * @return string
 */
function wp_mem_workspace_export_csv_line( array $cells ): string {
	if ( function_exists( 'wp_mem_transfer_format_csv_line' ) ) {
		return wp_mem_transfer_format_csv_line( $cells );
	}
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
				$str = function_exists( 'wp_json_encode' ) ? (string) wp_json_encode( $cell ) : (string) json_encode( $cell );
			} else {
				$str = (string) $cell;
			}
			if ( '' !== $str && 1 === preg_match( '/^(?:[\t\r]|(?:[\x00-\x20]|\xEF\xBB\xBF|\xC2\xA0)*[=+\-@])/', $str ) ) {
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
 * Build an RFC 4180 CSV document for a database from its schema and formatted records.
 *
 * @param string                           $title_column    Title column header label.
 * @param array<int, array<string, mixed>> $schema          Database schema fields.
 * @param array<int, array<string, mixed>> $records         Formatted records.
 * @param callable|null                    $person_resolver Optional user ID => name resolver.
 * @return string
 */
function wp_mem_workspace_export_build_database_csv( string $title_column, array $schema, array $records, ?callable $person_resolver = null ): string {
	$columns = array( '' !== trim( $title_column ) ? $title_column : 'Title' );
	foreach ( $schema as $def ) {
		$columns[] = (string) ( $def['name'] ?? $def['id'] ?? 'Field' );
	}

	$lines = array( wp_mem_workspace_export_csv_line( $columns ) );
	foreach ( $records as $record ) {
		$fields   = is_array( $record['fields'] ?? null ) ? $record['fields'] : array();
		$resolved = is_array( $record['resolvedRelations'] ?? null ) ? $record['resolvedRelations'] : array();
		$cells    = array( (string) ( $record['title'] ?? '' ) );
		foreach ( $schema as $def ) {
			$fid     = (string) ( $def['id'] ?? '' );
			$cells[] = wp_mem_workspace_export_csv_cell(
				$def,
				$fields[ $fid ] ?? null,
				is_array( $resolved[ $fid ] ?? null ) ? $resolved[ $fid ] : array(),
				$person_resolver
			);
		}
		$lines[] = wp_mem_workspace_export_csv_line( $cells );
	}

	return implode( "\n", $lines ) . "\n";
}

/**
 * Rewrite URLs inside rendered HTML to offline relative archive paths.
 *
 * Matches exact URLs, URL-decoded variants, and WordPress image size variants (-WxH.ext)
 * for exported attachments, plus internal links to exported pages/posts/databases.
 *
 * @param string                $html           Sanitized HTML fragment.
 * @param string                $source_file    Current archive file path (e.g. "pages/a/b.html").
 * @param array<string, string> $url_to_archive Map of site URL (normalized) => target archive path.
 * @param array<int, string>    $att_id_to_path Map of attachment ID => archive path.
 * @param array<int, string>    $doc_id_to_path Map of document ID => target archive path (.html or .md).
 * @param array<int, string>    $db_id_to_path  Map of database ID => target archive path.
 * @return string
 */
function wp_mem_workspace_export_rewrite_html_links(
	string $html,
	string $source_file,
	array $url_to_archive,
	array $att_id_to_path,
	array $doc_id_to_path,
	array $db_id_to_path
): string {
	if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
		return $html;
	}

	$prev = libxml_use_internal_errors( true );
	$doc  = new DOMDocument( '1.0', 'UTF-8' );
	$doc->loadHTML( '<?xml encoding="utf-8" ?><div id="wp-mem-export-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev );

	$root = $doc->getElementById( 'wp-mem-export-root' );
	if ( ! $root ) {
		return $html;
	}

	$resolve_target = static function ( string $raw_url, ?DOMElement $el = null ) use (
		$source_file,
		$url_to_archive,
		$att_id_to_path,
		$doc_id_to_path,
		$db_id_to_path
	): ?string {
		$trimmed = trim( $raw_url );
		if ( '' === $trimmed || str_starts_with( $trimmed, 'mailto:' ) || str_starts_with( $trimmed, 'data:' ) ) {
			return null;
		}

		// Split fragment if present (e.g. #block-anchor), except workspace hash routes (#/read/12).
		$fragment = '';
		$base     = $trimmed;
		if ( false !== strpos( $trimmed, '#' ) && ! preg_match( '/#\/(?:read|edit|database)\/\d+/', $trimmed ) ) {
			list( $base, $frag ) = explode( '#', $trimmed, 2 );
			$fragment            = '' !== $frag ? '#' . $frag : '';
		}

		// 1. Direct URL match (exact or without query string).
		$candidates = array( $trimmed, $base );
		$no_query   = preg_replace( '/\?.*$/', '', $base );
		if ( is_string( $no_query ) && $no_query !== $base ) {
			$candidates[] = $no_query;
		}
		foreach ( $candidates as $cand ) {
			if ( isset( $url_to_archive[ $cand ] ) ) {
				return wp_mem_workspace_export_encode_href(
					wp_mem_workspace_export_relative_path( $source_file, $url_to_archive[ $cand ] )
				) . $fragment;
			}
			$decoded = rawurldecode( $cand );
			if ( isset( $url_to_archive[ $decoded ] ) ) {
				return wp_mem_workspace_export_encode_href(
					wp_mem_workspace_export_relative_path( $source_file, $url_to_archive[ $decoded ] )
				) . $fragment;
			}
		}

		// 2. WordPress image class wp-image-<id>.
		if ( $el instanceof DOMElement ) {
			$cls = $el->getAttribute( 'class' );
			if ( preg_match( '/\bwp-image-(\d+)\b/', $cls, $m ) ) {
				$aid = (int) $m[1];
				if ( isset( $att_id_to_path[ $aid ] ) ) {
					return wp_mem_workspace_export_encode_href(
						wp_mem_workspace_export_relative_path( $source_file, $att_id_to_path[ $aid ] )
					);
				}
			}
		}

		// 3. WordPress workspace hash route (#/read/<id>, #/database/<id>) or query (?page_id=<id>, ?p=<id>).
		if ( preg_match( '/#\/(?:read|edit)\/(\d+)\b/', $trimmed, $m ) ) {
			$did = (int) $m[1];
			if ( isset( $doc_id_to_path[ $did ] ) ) {
				return wp_mem_workspace_export_encode_href(
					wp_mem_workspace_export_relative_path( $source_file, $doc_id_to_path[ $did ] )
				);
			}
		}
		if ( preg_match( '/#\/database\/(\d+)\b/', $trimmed, $m ) ) {
			$dbid = (int) $m[1];
			if ( isset( $db_id_to_path[ $dbid ] ) ) {
				return wp_mem_workspace_export_encode_href(
					wp_mem_workspace_export_relative_path( $source_file, $db_id_to_path[ $dbid ] )
				);
			}
		}
		if ( preg_match( '/[?&](?:page_id|p)=(\d+)\b/', $trimmed, $m ) ) {
			$did = (int) $m[1];
			if ( isset( $doc_id_to_path[ $did ] ) ) {
				return wp_mem_workspace_export_encode_href(
					wp_mem_workspace_export_relative_path( $source_file, $doc_id_to_path[ $did ] )
				) . $fragment;
			}
		}

		return null;
	};

	$xpath = new DOMXPath( $doc );
	foreach ( $xpath->query( '//*[@src or @href]' ) as $node ) {
		if ( ! ( $node instanceof DOMElement ) ) {
			continue;
		}
		foreach ( array( 'src', 'href' ) as $attr ) {
			if ( ! $node->hasAttribute( $attr ) ) {
				continue;
			}
			$rewritten = $resolve_target( $node->getAttribute( $attr ), $node );
			if ( null !== $rewritten ) {
				$node->setAttribute( $attr, $rewritten );
				if ( 'src' === $attr && $node->hasAttribute( 'srcset' ) ) {
					$node->removeAttribute( 'srcset' );
				}
			}
		}
	}

	$inner = '';
	foreach ( $root->childNodes as $child ) {
		$inner .= $doc->saveHTML( $child );
	}
	return $inner;
}

// =========================================================================
// Protected temporary storage and cleanup (success, failure, interruption)
// =========================================================================

/**
 * Normalize a filesystem path, resolving symlinks on the deepest existing ancestor
 * so macOS (/var -> /private/var), symlinks into the webroot, and non-existent leaf
 * directories compare reliably.
 *
 * @param string $path Candidate filesystem path.
 * @return string Normalized forward-slash path (empty string on invalid input).
 */
function wp_mem_workspace_export_normalize_path( string $path ): string {
	if ( function_exists( 'wp_mem_media_normalize_path' ) ) {
		return wp_mem_media_normalize_path( $path );
	}

	$path = trim( $path );
	if ( '' === $path || false !== strpos( $path, "\0" ) ) {
		return '';
	}
	$replaced = str_replace( '\\', '/', $path );
	$real     = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on paths outside allowed directories; false return is handled.
	if ( false !== $real ) {
		return rtrim( str_replace( '\\', '/', $real ), '/' ) ?: '/';
	}

	$trimmed  = rtrim( $replaced, '/' );
	$segments = array();
	$current  = $trimmed;
	while ( '' !== $current && '/' !== $current && ! preg_match( '/^[A-Za-z]:$/', $current ) ) {
		$parent = dirname( $current );
		if ( $parent === $current ) {
			break;
		}
		array_unshift( $segments, basename( $current ) );
		$current       = $parent;
		$ancestor_real = @realpath( $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn when probing ancestor directories; false return is handled.
		if ( false !== $ancestor_real ) {
			$base = rtrim( str_replace( '\\', '/', $ancestor_real ), '/' );
			return $base . '/' . implode( '/', $segments );
		}
	}

	return '' !== $trimmed ? $trimmed : '/';
}

/**
 * Determine whether a candidate export staging path lies strictly outside all
 * web-accessible roots (ABSPATH, WP_CONTENT_DIR, uploads basedir, DOCUMENT_ROOT).
 *
 * @param string        $candidate Candidate directory path.
 * @param string[]|null $roots     Optional explicit webroot list (for unit tests).
 * @return bool
 */
function wp_mem_workspace_export_is_outside_webroot( string $candidate, ?array $roots = null ): bool {
	$trimmed = trim( $candidate );
	if ( '' === $trimmed || false !== strpos( $trimmed, "\0" ) ) {
		return false;
	}

	$replaced = str_replace( '\\', '/', $trimmed );
	if ( ! str_starts_with( $replaced, '/' ) && 1 !== preg_match( '/^[A-Za-z]:\//', $replaced ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_media_is_outside_webroot' ) ) {
		return wp_mem_media_is_outside_webroot( $candidate, $roots );
	}

	$raw_segments = explode( '/', $replaced );
	if ( in_array( '..', $raw_segments, true ) ) {
		return false;
	}
	if ( is_link( $candidate ) ) {
		return false;
	}

	$norm = wp_mem_workspace_export_normalize_path( $candidate );
	if ( '' === $norm || '/' === $norm ) {
		return false;
	}
	$norm_with_slash = rtrim( $norm, '/' ) . '/';

	if ( null === $roots ) {
		$roots = array();
		if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && '' !== ABSPATH ) {
			$roots[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( function_exists( 'wp_get_upload_dir' ) ) {
			$uploads = wp_get_upload_dir();
			if ( is_array( $uploads ) && ! empty( $uploads['basedir'] ) ) {
				$roots[] = (string) $uploads['basedir'];
			}
		} elseif ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir();
			if ( is_array( $uploads ) && ! empty( $uploads['basedir'] ) ) {
				$roots[] = (string) $uploads['basedir'];
			}
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Server filesystem path normalized by wp_mem_workspace_export_normalize_path(); wp_unslash() would strip Windows backslashes.
			$roots[] = $_SERVER['DOCUMENT_ROOT'];
		}
	}

	foreach ( $roots as $root ) {
		if ( ! is_string( $root ) || '' === trim( $root ) ) {
			continue;
		}
		$norm_root = wp_mem_workspace_export_normalize_path( $root );
		if ( '' === $norm_root || '/' === $norm_root ) {
			continue;
		}
		$root_prefix = rtrim( $norm_root, '/' ) . '/';
		if ( $norm === $norm_root || str_starts_with( $norm_with_slash, $root_prefix ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Return the site-scoped staging subdirectory name.
 *
 * @return string
 */
function wp_mem_workspace_export_dir_name(): string {
	$site_key = ( defined( 'ABSPATH' ) ? ABSPATH : __DIR__ ) . '|' . ( function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '1' );
	return 'wp-mem-exports-' . substr( hash( 'sha256', $site_key ), 0, 16 );
}

/**
 * Resolve the configured base temp directory before site-scoping or webroot validation.
 *
 * @param string|null $override_base Optional base temp directory (for isolated tests).
 * @return string
 */
function wp_mem_workspace_export_resolve_temp_base( ?string $override_base = null ): string {
	if ( null !== $override_base && '' !== $override_base ) {
		$base = $override_base;
	} elseif ( function_exists( 'get_temp_dir' ) ) {
		$base = get_temp_dir();
	} else {
		$base = sys_get_temp_dir();
	}

	if ( ( null === $override_base || '' === $override_base ) && function_exists( 'apply_filters' ) ) {
		$filtered_base = apply_filters( 'wp_mem_workspace_export_temp_base', $base );
		if ( is_string( $filtered_base ) && '' !== trim( $filtered_base ) ) {
			$base = $filtered_base;
		}
	}

	return is_string( $base ) ? trim( $base ) : '';
}

/**
 * Locate any existing legacy staging directories under web-accessible roots so
 * cleanup can purge pre-upgrade or stranded archives without ever creating them.
 *
 * @param string|null $override_base Optional base temp directory (for isolated tests).
 * @return string[]
 */
function wp_mem_workspace_export_legacy_webroot_dirs( ?string $override_base = null ): array {
	$dir_name = wp_mem_workspace_export_dir_name();
	$bases    = array();
	$base     = wp_mem_workspace_export_resolve_temp_base( $override_base );
	if ( '' !== $base ) {
		$bases[] = $base;
	}

	if ( null === $override_base || '' === $override_base ) {
		if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== trim( WP_CONTENT_DIR ) ) {
			$bases[] = WP_CONTENT_DIR;
		}
		if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && '' !== trim( ABSPATH ) ) {
			$bases[] = rtrim( ABSPATH, '/\\' ) . '/wp-content';
		}
	}

	$found = array();
	$seen  = array();
	foreach ( $bases as $candidate_base ) {
		$candidate = rtrim( $candidate_base, '/\\' ) . '/' . $dir_name;
		if ( is_link( $candidate ) || ! is_dir( $candidate ) ) {
			continue;
		}
		if ( wp_mem_workspace_export_is_outside_webroot( $candidate ) ) {
			continue;
		}
		$norm = wp_mem_workspace_export_normalize_path( $candidate );
		if ( '' === $norm || isset( $seen[ $norm ] ) ) {
			continue;
		}
		$seen[ $norm ] = true;
		$found[]       = $candidate;
	}

	return $found;
}

/**
 * Purge stranded export artifacts from a single existing legacy webroot staging
 * directory and remove the directory if empty.
 *
 * @param string $dir Candidate legacy webroot staging directory.
 * @return int Number of files removed.
 */
function wp_mem_workspace_export_purge_legacy_webroot_dir( string $dir ): int {
	if ( is_link( $dir ) || ! is_dir( $dir ) ) {
		return 0;
	}
	if ( basename( rtrim( str_replace( '\\', '/', $dir ), '/' ) ) !== wp_mem_workspace_export_dir_name() ) {
		return 0;
	}
	if ( wp_mem_workspace_export_is_outside_webroot( $dir ) ) {
		return 0;
	}

	$entries = scandir( $dir );
	if ( ! is_array( $entries ) ) {
		return 0;
	}

	$removed = 0;
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		if ( 1 !== preg_match( '/^exp_[a-f0-9]{32}\.(?:zip|json|zip\.part)$/', $entry ) ) {
			continue;
		}
		$full = $dir . '/' . $entry;
		wp_mem_workspace_export_untrack_temp( $full );
		if ( is_file( $full ) && ! is_link( $full ) && @unlink( $full ) ) {
			++$removed;
		}
	}

	$remaining = scandir( $dir );
	if ( is_array( $remaining ) && array() === array_values( array_diff( $remaining, array( '.', '..' ) ) ) ) {
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup of empty legacy webroot staging directory.
	}

	return $removed;
}

/**
 * Return (and ensure) a private 0700 temp directory outside the webroot for export staging.
 *
 * @param string|null $override_base Optional base temp directory (for isolated tests).
 * @return string|WP_Error
 */
function wp_mem_workspace_export_temp_dir( ?string $override_base = null ) {
	$base = wp_mem_workspace_export_resolve_temp_base( $override_base );
	if ( '' === $base ) {
		return new WP_Error( 'wp_mem_export_temp_unavailable', __( 'Could not resolve a private temporary export directory.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	$dir = rtrim( $base, '/\\' ) . '/' . wp_mem_workspace_export_dir_name();

	if ( is_link( $dir ) ) {
		return new WP_Error( 'wp_mem_export_temp_unsafe', __( 'Export temporary directory cannot be a symbolic link.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	if ( ! wp_mem_workspace_export_is_outside_webroot( $dir ) ) {
		return new WP_Error(
			'wp_mem_export_temp_public',
			__( 'Refusing to stage private workspace exports inside the web-accessible root. Configure WP_TEMP_DIR outside the webroot.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	if ( ! is_dir( $dir ) ) {
		if ( ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
			return new WP_Error( 'wp_mem_export_temp_unavailable', __( 'Could not create private temporary export directory.', 'wp-mem' ), array( 'status' => 500 ) );
		}
	}

	if ( is_link( $dir ) ) {
		return new WP_Error( 'wp_mem_export_temp_unsafe', __( 'Export temporary directory cannot be a symbolic link.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	if ( ! wp_mem_workspace_export_is_outside_webroot( $dir ) ) {
		return new WP_Error(
			'wp_mem_export_temp_public',
			__( 'Refusing to stage private workspace exports inside the web-accessible root. Configure WP_TEMP_DIR outside the webroot.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	// Enforce owner-only directory permissions (0700).
	@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.

	if ( ! is_writable( $dir ) ) {
		return new WP_Error( 'wp_mem_export_temp_unwritable', __( 'Private temporary export directory is not writable.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	return $dir;
}

/**
 * Track an in-progress temporary file so interrupted generation cleans it up on shutdown.
 *
 * @param string $path Absolute temporary file path.
 */
function wp_mem_workspace_export_track_temp( string $path ): void {
	static $registered = false;
	if ( ! isset( $GLOBALS['wp_mem_workspace_export_active_temps'] ) || ! is_array( $GLOBALS['wp_mem_workspace_export_active_temps'] ) ) {
		$GLOBALS['wp_mem_workspace_export_active_temps'] = array();
	}
	$GLOBALS['wp_mem_workspace_export_active_temps'][ $path ] = true;
	if ( ! $registered ) {
		$registered = true;
		register_shutdown_function( 'wp_mem_workspace_export_shutdown_cleanup' );
	}
}

/**
 * Stop tracking a temporary file once finalized or already removed.
 *
 * @param string $path Absolute temporary file path.
 */
function wp_mem_workspace_export_untrack_temp( string $path ): void {
	if ( isset( $GLOBALS['wp_mem_workspace_export_active_temps'][ $path ] ) ) {
		unset( $GLOBALS['wp_mem_workspace_export_active_temps'][ $path ] );
	}
}

/**
 * Remove any in-progress temporary files left behind by an interrupted PHP execution.
 */
function wp_mem_workspace_export_shutdown_cleanup(): void {
	$active = $GLOBALS['wp_mem_workspace_export_active_temps'] ?? array();
	if ( ! is_array( $active ) ) {
		return;
	}
	foreach ( array_keys( $active ) as $path ) {
		if ( is_string( $path ) && '' !== $path && is_file( $path ) && ! is_link( $path ) ) {
			@unlink( $path );
		}
	}
	$GLOBALS['wp_mem_workspace_export_active_temps'] = array();
}

/**
 * Validate a staged export ID strictly.
 *
 * @param string $export_id Candidate ID.
 * @return bool
 */
function wp_mem_workspace_export_valid_id( string $export_id ): bool {
	return 1 === preg_match( '/^exp_[a-f0-9]{32}$/', $export_id );
}

/**
 * Generate a cryptographically random staged export ID.
 *
 * @return string
 */
function wp_mem_workspace_export_new_id(): string {
	try {
		return 'exp_' . bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		return 'exp_' . substr( hash( 'sha256', uniqid( '', true ) . mt_rand() ), 0, 32 );
	}
}

/**
 * Delete a staged export's ZIP and sidecar metadata files immediately.
 *
 * Also cleans up matching files in any existing legacy webroot staging directory
 * so pre-upgrade archives are not stranded after the webroot guard takes effect.
 *
 * @param string      $export_id     Export ID.
 * @param string|null $override_base Optional base temp dir.
 * @return bool True if at least one file existed and was deleted.
 */
function wp_mem_workspace_export_delete_files( string $export_id, ?string $override_base = null ): bool {
	if ( ! wp_mem_workspace_export_valid_id( $export_id ) ) {
		return false;
	}

	$dirs        = array();
	$legacy_dirs = wp_mem_workspace_export_legacy_webroot_dirs( $override_base );
	$active_dir  = wp_mem_workspace_export_temp_dir( $override_base );
	if ( ! is_wp_error( $active_dir ) && is_dir( $active_dir ) ) {
		$dirs[] = array( 'path' => $active_dir, 'legacy' => false );
	}
	foreach ( $legacy_dirs as $legacy_dir ) {
		$dirs[] = array( 'path' => $legacy_dir, 'legacy' => true );
	}

	if ( empty( $dirs ) ) {
		return false;
	}

	$deleted = false;
	foreach ( $dirs as $target ) {
		$dir = $target['path'];
		foreach ( array( '.zip', '.json', '.zip.part' ) as $suffix ) {
			$path = $dir . '/' . $export_id . $suffix;
			wp_mem_workspace_export_untrack_temp( $path );
			if ( is_file( $path ) && ! is_link( $path ) ) {
				if ( @unlink( $path ) ) {
					$deleted = true;
				}
			}
		}
		if ( $target['legacy'] ) {
			$remaining = scandir( $dir );
			if ( is_array( $remaining ) && array() === array_values( array_diff( $remaining, array( '.', '..' ) ) ) ) {
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup of empty legacy webroot staging directory.
			}
		}
	}
	return $deleted;
}

/**
 * Delete a specific export from any existing legacy webroot staging directory
 * after enforcing owner isolation from its sidecar metadata.
 *
 * @param string      $export_id     Export ID.
 * @param int         $user_id       Expected owner user ID (0 = current user).
 * @param string|null $override_base Optional base temp dir.
 * @return bool|WP_Error True if deleted, false if absent, or WP_Error(403) if owned by another user.
 */
function wp_mem_workspace_export_delete_legacy_owned( string $export_id, int $user_id = 0, ?string $override_base = null ) {
	if ( ! wp_mem_workspace_export_valid_id( $export_id ) ) {
		return false;
	}

	$caller_id = $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	$deleted   = false;

	foreach ( wp_mem_workspace_export_legacy_webroot_dirs( $override_base ) as $legacy_dir ) {
		$meta_path = $legacy_dir . '/' . $export_id . '.json';
		$present   = false;
		foreach ( array( '.zip', '.json', '.zip.part' ) as $suffix ) {
			$candidate = $legacy_dir . '/' . $export_id . $suffix;
			if ( is_file( $candidate ) && ! is_link( $candidate ) ) {
				$present = true;
				break;
			}
		}
		if ( ! $present ) {
			continue;
		}

		if ( is_file( $meta_path ) && ! is_link( $meta_path ) ) {
			$raw  = @file_get_contents( $meta_path );
			$meta = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( is_array( $meta ) && ! empty( $meta['ownerUserId'] ) && (int) $meta['ownerUserId'] !== $caller_id ) {
				return new WP_Error(
					'wp_mem_forbidden',
					__( 'You do not have permission to access another user’s workspace export.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
		}

		foreach ( array( '.zip', '.json', '.zip.part' ) as $suffix ) {
			$path = $legacy_dir . '/' . $export_id . $suffix;
			wp_mem_workspace_export_untrack_temp( $path );
			if ( is_file( $path ) && ! is_link( $path ) && @unlink( $path ) ) {
				$deleted = true;
			}
		}

		$remaining = scandir( $legacy_dir );
		if ( is_array( $remaining ) && array() === array_values( array_diff( $remaining, array( '.', '..' ) ) ) ) {
			@rmdir( $legacy_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup of empty legacy webroot staging directory.
		}
	}

	return $deleted;
}

/**
 * Sweep expired staged exports and orphaned .part files from interrupted generations,
 * and immediately purge any stranded legacy archives left under web-accessible roots.
 *
 * @param int|null    $ttl_seconds   Maximum age in seconds (defaults to WP_MEM_WORKSPACE_EXPORT_TTL).
 * @param string|null $override_base Optional base temp dir.
 * @return int Number of files removed.
 */
function wp_mem_workspace_export_cleanup_stale( ?int $ttl_seconds = null, ?string $override_base = null ): int {
	$removed = 0;
	foreach ( wp_mem_workspace_export_legacy_webroot_dirs( $override_base ) as $legacy_dir ) {
		$removed += wp_mem_workspace_export_purge_legacy_webroot_dir( $legacy_dir );
	}

	$dir = wp_mem_workspace_export_temp_dir( $override_base );
	if ( is_wp_error( $dir ) || ! is_dir( $dir ) ) {
		return $removed;
	}

	$ttl = null !== $ttl_seconds
		? max( 0, $ttl_seconds )
		: ( function_exists( 'apply_filters' ) ? (int) apply_filters( 'wp_mem_workspace_export_ttl', WP_MEM_WORKSPACE_EXPORT_TTL ) : WP_MEM_WORKSPACE_EXPORT_TTL );

	$now     = time();
	$entries = scandir( $dir );
	if ( ! is_array( $entries ) ) {
		return $removed;
	}

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		if ( 1 !== preg_match( '/^exp_[a-f0-9]{32}\.(?:zip|json|zip\.part)$/', $entry ) ) {
			continue;
		}
		$full = $dir . '/' . $entry;
		if ( ! is_file( $full ) || is_link( $full ) ) {
			continue;
		}
		$mtime = @filemtime( $full );
		$age   = false !== $mtime ? ( $now - $mtime ) : ( $ttl + 1 );
		// Interrupted .part files have a shorter grace window (60s or ttl if smaller).
		$limit = str_ends_with( $entry, '.part' ) ? min( $ttl, 60 ) : $ttl;
		if ( $age >= $limit ) {
			if ( @unlink( $full ) ) {
				++$removed;
			}
		}
	}

	return $removed;
}

/**
 * Load a staged export's metadata sidecar and verify current user ownership and expiry.
 *
 * @param string      $export_id     Export ID.
 * @param int         $user_id       Expected owner user ID (0 = current user).
 * @param string|null $override_base Optional base temp dir.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_workspace_export_load_staged( string $export_id, int $user_id = 0, ?string $override_base = null ) {
	if ( ! wp_mem_workspace_export_valid_id( $export_id ) ) {
		return new WP_Error( 'wp_mem_export_not_found', __( 'Workspace export was not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}
	$dir = wp_mem_workspace_export_temp_dir( $override_base );
	if ( is_wp_error( $dir ) ) {
		return $dir;
	}

	$meta_path = $dir . '/' . $export_id . '.json';
	$zip_path  = $dir . '/' . $export_id . '.zip';
	if ( ! is_file( $meta_path ) || ! is_file( $zip_path ) || is_link( $meta_path ) || is_link( $zip_path ) ) {
		return new WP_Error( 'wp_mem_export_not_found', __( 'Workspace export was not found or has already been removed.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	$raw  = @file_get_contents( $meta_path );
	$meta = is_string( $raw ) ? json_decode( $raw, true ) : null;
	if ( ! is_array( $meta ) || empty( $meta['ownerUserId'] ) ) {
		wp_mem_workspace_export_delete_files( $export_id, $override_base );
		return new WP_Error( 'wp_mem_export_not_found', __( 'Workspace export metadata could not be read.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	$caller_id = $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	if ( (int) $meta['ownerUserId'] !== $caller_id ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'You do not have permission to access another user’s workspace export.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( ! empty( $meta['expiresAtUnix'] ) && time() > (int) $meta['expiresAtUnix'] ) {
		wp_mem_workspace_export_delete_files( $export_id, $override_base );
		return new WP_Error( 'wp_mem_export_expired', __( 'This workspace export has expired. Generate a new export.', 'wp-mem' ), array( 'status' => 410 ) );
	}

	$meta['_zipPath'] = $zip_path;
	return $meta;
}

// =========================================================================
// Core WordPress data collection, per-object checks, and ZIP assembly
// =========================================================================

/**
 * Per-object access check for a workspace document (page or post, excluding database records).
 *
 * @param WP_Post              $post    Candidate post.
 * @param array<string, mixed> $options Export options.
 * @return bool
 */
function wp_mem_workspace_export_can_read_document( WP_Post $post, array $options ): bool {
	if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
		return false;
	}
	if ( (int) get_post_meta( $post->ID, '_wp_mem_db', true ) > 0 ) {
		return false;
	}
	if ( ! empty( $post->post_password ) && ! current_user_can( 'edit_post', $post->ID ) ) {
		return false;
	}
	if ( 'private' === $post->post_status && empty( $options['includePrivate'] ) ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) && empty( $options['includeDrafts'] ) ) {
		return false;
	}

	$allowed = function_exists( 'wp_mem_transfer_can_read_page' )
		? wp_mem_transfer_can_read_page( $post )
		: ( current_user_can( 'read_post', $post->ID ) || current_user_can( 'edit_post', $post->ID ) );

	return (bool) apply_filters( 'wp_mem_workspace_export_can_read_object', $allowed, $post, 'document' );
}

/**
 * Per-object access check for a workspace database.
 *
 * @param WP_Post              $db_post Candidate database post.
 * @param array<string, mixed> $options Export options.
 * @return bool
 */
function wp_mem_workspace_export_can_read_database( WP_Post $db_post, array $options ): bool {
	if ( 'wp_mem_db' !== $db_post->post_type ) {
		return false;
	}
	if ( 'private' === $db_post->post_status && empty( $options['includePrivate'] ) ) {
		return false;
	}
	if ( in_array( $db_post->post_status, array( 'draft', 'pending', 'future' ), true ) && empty( $options['includeDrafts'] ) ) {
		return false;
	}

	$allowed = ( ! function_exists( 'wp_mem_transfer_can_read_database' ) || wp_mem_transfer_can_read_database( $db_post ) )
		&& ( ! function_exists( 'wp_mem_databases_can_read_post' ) || wp_mem_databases_can_read_post( $db_post ) );

	return (bool) apply_filters( 'wp_mem_workspace_export_can_read_object', $allowed, $db_post, 'database' );
}

/**
 * Per-object access check for a database record.
 *
 * @param WP_Post              $record  Candidate record post.
 * @param int                  $db_id   Parent database ID.
 * @param array<string, mixed> $options Export options.
 * @return bool
 */
function wp_mem_workspace_export_can_read_record( WP_Post $record, int $db_id, array $options ): bool {
	if ( ! in_array( $record->post_type, array( 'wp_mem_record', 'page' ), true ) ) {
		return false;
	}
	if ( (int) get_post_meta( $record->ID, '_wp_mem_db', true ) !== $db_id ) {
		return false;
	}
	if ( 'private' === $record->post_status && empty( $options['includePrivate'] ) ) {
		return false;
	}
	if ( in_array( $record->post_status, array( 'draft', 'pending', 'future' ), true ) && empty( $options['includeDrafts'] ) ) {
		return false;
	}

	$allowed = function_exists( 'wp_mem_databases_can_read_post' )
		? wp_mem_databases_can_read_post( $record )
		: current_user_can( 'read_post', $record->ID );

	return (bool) apply_filters( 'wp_mem_workspace_export_can_read_object', $allowed, $record, 'record' );
}

/**
 * Per-object access check for an attachment referenced by exported workspace content.
 *
 * @param WP_Post              $att     Attachment post.
 * @param array<string, mixed> $options Export options.
 * @return bool
 */
function wp_mem_workspace_export_can_read_attachment( WP_Post $att, array $options ): bool {
	if ( 'attachment' !== $att->post_type || 'trash' === $att->post_status ) {
		return false;
	}
	$allowed = current_user_can( 'read_post', $att->ID );

	// If attached to a parent workspace object, ensure the parent is also readable.
	if ( $allowed && (int) $att->post_parent > 0 ) {
		$parent = get_post( (int) $att->post_parent );
		if ( $parent instanceof WP_Post ) {
			if ( 'wp_mem_db' === $parent->post_type ) {
				$allowed = wp_mem_workspace_export_can_read_database( $parent, $options );
			} elseif ( 'wp_mem_record' === $parent->post_type || (int) get_post_meta( $parent->ID, '_wp_mem_db', true ) > 0 ) {
				$parent_db = (int) get_post_meta( $parent->ID, '_wp_mem_db', true );
				$allowed   = $parent_db > 0 && wp_mem_workspace_export_can_read_record( $parent, $parent_db, $options );
			} elseif ( in_array( $parent->post_type, array( 'page', 'post' ), true ) ) {
				$allowed = wp_mem_workspace_export_can_read_document( $parent, $options );
			}
		}
	}

	return (bool) apply_filters( 'wp_mem_workspace_export_can_read_object', $allowed, $att, 'attachment' );
}

/**
 * Recursively extract referenced attachment IDs from parsed Gutenberg blocks.
 *
 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
 * @return int[]
 */
function wp_mem_workspace_export_block_attachment_ids( array $blocks ): array {
	$ids = array();
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( in_array( $name, array( 'core/image', 'core/file', 'core/audio', 'core/video', 'core/cover' ), true ) && ! empty( $attrs['id'] ) ) {
			$ids[] = (int) $attrs['id'];
		}
		if ( 'core/media-text' === $name && ! empty( $attrs['mediaId'] ) ) {
			$ids[] = (int) $attrs['mediaId'];
		}
		if ( 'core/gallery' === $name && ! empty( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) {
			foreach ( $attrs['ids'] as $gid ) {
				if ( (int) $gid > 0 ) {
					$ids[] = (int) $gid;
				}
			}
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( wp_mem_workspace_export_block_attachment_ids( $block['innerBlocks'] ) as $nested_id ) {
				$ids[] = $nested_id;
			}
		}
	}
	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Collect attachment IDs referenced in a post's content (blocks + upload URLs) and featured image.
 *
 * @param WP_Post $post           Post object.
 * @param string  $uploads_baseurl Uploads base URL.
 * @return int[]
 */
function wp_mem_workspace_export_find_post_attachment_ids( WP_Post $post, string $uploads_baseurl ): array {
	$ids = array();

	$thumb_id = (int) get_post_thumbnail_id( $post->ID );
	if ( $thumb_id > 0 ) {
		$ids[] = $thumb_id;
	}

	$content = (string) $post->post_content;
	if ( '' !== $content && function_exists( 'parse_blocks' ) ) {
		foreach ( wp_mem_workspace_export_block_attachment_ids( parse_blocks( $content ) ) as $bid ) {
			$ids[] = $bid;
		}
	}

	if ( '' !== $content && preg_match_all( '/\bwp-image-(\d+)\b/', $content, $matches ) ) {
		foreach ( $matches[1] as $mid ) {
			if ( (int) $mid > 0 ) {
				$ids[] = (int) $mid;
			}
		}
	}

	if ( '' !== $content && preg_match_all( '/\bwp_mem_media=(\d+)\b/', $content, $prot_matches ) ) {
		foreach ( $prot_matches[1] as $pid ) {
			if ( (int) $pid > 0 ) {
				$ids[] = (int) $pid;
			}
		}
	}

	if ( '' !== $content && '' !== $uploads_baseurl && function_exists( 'attachment_url_to_postid' ) ) {
		$quoted = preg_quote( untrailingslashit( $uploads_baseurl ), '#' );
		if ( preg_match_all( '#' . $quoted . '/[^\s"\'<>)]+#i', $content, $url_matches ) ) {
			foreach ( array_unique( $url_matches[0] ) as $raw_url ) {
				$clean_url = html_entity_decode( $raw_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$aid       = (int) attachment_url_to_postid( $clean_url );
				if ( $aid <= 0 ) {
					// Try stripping WordPress resized suffix (-300x200.png -> .png).
					$unresized = preg_replace( '/-\d+x\d+(?=\.[a-zA-Z0-9]+$)/', '', $clean_url );
					if ( is_string( $unresized ) && $unresized !== $clean_url ) {
						$aid = (int) attachment_url_to_postid( $unresized );
					}
				}
				if ( $aid > 0 ) {
					$ids[] = $aid;
				}
			}
		}
	}

	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Safely resolve an attachment's physical file on disk inside WordPress's uploads directory.
 *
 * Returns either a verified readable path info array, or a structured missing/unsafe error array
 * that never leaks absolute server filesystem paths.
 *
 * @param int    $att_id          Attachment ID.
 * @param string $uploads_basedir Real uploads basedir path.
 * @return array<string, mixed>
 */
function wp_mem_workspace_export_resolve_attachment_file( int $att_id, string $uploads_basedir ): array {
	$attached_rel = (string) get_post_meta( $att_id, '_wp_attached_file', true );
	$disk_path    = get_attached_file( $att_id );
	$safe_rel     = '' !== $attached_rel ? ltrim( str_replace( '\\', '/', $attached_rel ), '/' ) : wp_basename( (string) $disk_path );

	if ( ! is_string( $disk_path ) || '' === $disk_path ) {
		return array(
			'ok'           => false,
			'code'         => 'missing_attachment_file',
			'reason'       => 'Attachment has no associated file path.',
			'expectedPath' => $safe_rel,
		);
	}

	if ( ! file_exists( $disk_path ) ) {
		return array(
			'ok'           => false,
			'code'         => 'missing_attachment_file',
			'reason'       => 'Attachment file is missing from uploads storage.',
			'expectedPath' => $safe_rel,
		);
	}

	if ( is_link( $disk_path ) || ! is_file( $disk_path ) ) {
		return array(
			'ok'           => false,
			'code'         => 'unsafe_attachment_path',
			'reason'       => 'Attachment file is not a regular file.',
			'expectedPath' => $safe_rel,
		);
	}

	$real_file = realpath( $disk_path );
	$allowed_bases = array();
	if ( '' !== $uploads_basedir ) {
		$real_up = realpath( $uploads_basedir );
		if ( false !== $real_up ) {
			$allowed_bases[] = rtrim( str_replace( '\\', '/', $real_up ), '/' ) . '/';
		}
	}
	if ( function_exists( 'wp_mem_media_is_private_stored' ) && wp_mem_media_is_private_stored( $att_id )
		&& function_exists( 'wp_mem_media_private_storage_dir' ) ) {
		$priv_storage = wp_mem_media_private_storage_dir();
		if ( is_array( $priv_storage ) && ! empty( $priv_storage['dir'] ) ) {
			$real_priv = realpath( (string) $priv_storage['dir'] );
			if ( false !== $real_priv ) {
				$allowed_bases[] = rtrim( str_replace( '\\', '/', $real_priv ), '/' ) . '/';
			}
		}
	}
	if ( false === $real_file || empty( $allowed_bases ) ) {
		return array(
			'ok'           => false,
			'code'         => 'unreadable_attachment_file',
			'reason'       => 'Attachment path could not be resolved safely.',
			'expectedPath' => $safe_rel,
		);
	}

	$norm_file = str_replace( '\\', '/', $real_file );
	$in_base   = false;
	foreach ( $allowed_bases as $norm_base ) {
		if ( str_starts_with( $norm_file, $norm_base ) ) {
			$in_base = true;
			break;
		}
	}
	if ( ! $in_base ) {
		return array(
			'ok'           => false,
			'code'         => 'unsafe_attachment_path',
			'reason'       => 'Attachment path resolves outside permitted media storage.',
			'expectedPath' => $safe_rel,
		);
	}

	if ( ! is_readable( $real_file ) ) {
		return array(
			'ok'           => false,
			'code'         => 'unreadable_attachment_file',
			'reason'       => 'Attachment file is not readable.',
			'expectedPath' => $safe_rel,
		);
	}

	$size = @filesize( $real_file );
	if ( false === $size ) {
		return array(
			'ok'           => false,
			'code'         => 'unreadable_attachment_file',
			'reason'       => 'Attachment file size could not be read.',
			'expectedPath' => $safe_rel,
		);
	}

	$hash = @hash_file( 'sha256', $real_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Filesystem read warnings are suppressed and failure is handled via empty-hash check.
	if ( ! is_string( $hash ) || '' === $hash ) {
		return array(
			'ok'           => false,
			'code'         => 'unreadable_attachment_file',
			'reason'       => 'Attachment file contents could not be hashed.',
			'expectedPath' => $safe_rel,
		);
	}

	return array(
		'ok'           => true,
		'realPath'     => $real_file,
		'expectedPath' => $safe_rel,
		'sizeBytes'    => (int) $size,
		'sha256'       => $hash,
	);
}

/**
 * Render a standalone offline HTML5 document matching wp-mem's page export conventions.
 *
 * @param string               $title          Decoded canonical document title.
 * @param string               $body_html      Sanitized, link-rewritten HTML body.
 * @param string               $meta_html      Optional header metadata/properties HTML.
 * @param string               $extra_att_html Optional attachments section HTML.
 * @param string               $index_href     Relative link back to archive index.html.
 * @param array<string,string> $doc_meta       Optional document metadata (status, visibility).
 * @return string
 */
function wp_mem_workspace_export_wrap_html( string $title, string $body_html, string $meta_html = '', string $extra_att_html = '', string $index_href = 'index.html', array $doc_meta = array() ): string {
	$lang       = function_exists( 'get_bloginfo' ) ? esc_attr( get_bloginfo( 'language' ) ) : 'en';
	$meta_tags  = '<meta name="wp-mem-format" content="' . esc_attr( WP_MEM_WORKSPACE_EXPORT_FORMAT ) . "\">\n";
	if ( ! empty( $doc_meta['status'] ) ) {
		$meta_tags .= '<meta name="wp-mem-status" content="' . esc_attr( (string) $doc_meta['status'] ) . "\">\n";
	}
	if ( ! empty( $doc_meta['visibility'] ) ) {
		$meta_tags .= '<meta name="wp-mem-visibility" content="' . esc_attr( (string) $doc_meta['visibility'] ) . "\">\n";
	}
	return "<!DOCTYPE html>\n"
		. "<html lang=\"{$lang}\">\n"
		. "<head>\n"
		. "<meta charset=\"UTF-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
		. $meta_tags
		. '<title>' . esc_html( $title ) . "</title>\n"
		. "<style>body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;line-height:1.65;color:#1f2328;max-width:780px;margin:2.5rem auto;padding:0 1.25rem}nav.wm-nav{font-size:.875rem;margin-bottom:1.5rem}nav.wm-nav a{color:#0969da;text-decoration:none}img,video,audio{max-width:100%;height:auto}pre{background:#f6f8fa;padding:1rem;border-radius:6px;overflow:auto}blockquote{border-left:3px solid #d0d7de;margin:1rem 0;padding:.25rem 1rem;color:#57606a}table.wm-props{border-collapse:collapse;width:100%;margin:1rem 0}table.wm-props th,table.wm-props td{border:1px solid #d0d7de;padding:.4rem .65rem;text-align:left}section.wm-notice{background:#fff8c5;border:1px solid #d4a72c;border-radius:6px;padding:.75rem 1rem;margin:1rem 0}</style>\n"
		. "</head>\n"
		. "<body>\n"
		. '<nav class="wm-nav"><a href="' . esc_attr( $index_href ) . '">' . esc_html__( '← Workspace export index', 'wp-mem' ) . "</a></nav>\n"
		. '<article><h1>' . esc_html( $title ) . '</h1>' . $meta_html . $body_html . $extra_att_html . "</article>\n"
		. "</body>\n"
		. "</html>\n";
}

/**
 * Render an offline root index.html summarizing hierarchy, databases, attachments, and completeness.
 *
 * @param array<string, mixed> $manifest Complete manifest array.
 * @return string
 */
function wp_mem_workspace_export_build_index_html( array $manifest ): string {
	$site_name = (string) ( $manifest['workspace']['siteName'] ?? 'Workspace' );
	$complete  = ! empty( $manifest['complete'] );
	$lang      = function_exists( 'get_bloginfo' ) ? esc_attr( get_bloginfo( 'language' ) ) : 'en';

	$banner = '';
	if ( ! $complete ) {
		$missing_count = count( (array) ( $manifest['missingFiles'] ?? array() ) );
		$warn_count    = count( (array) ( $manifest['warnings'] ?? array() ) );
		$banner        = '<section class="wm-warning" role="alert"><strong>'
			. esc_html__( 'Incomplete archive — do not treat this export as complete.', 'wp-mem' )
			. '</strong><p>'
			. esc_html(
				sprintf(
					/* translators: 1: missing file count, 2: warning count */
					__( '%1$d missing or omitted attachment file(s) and %2$d warning(s) were recorded. Review manifest.json for details.', 'wp-mem' ),
					$missing_count,
					$warn_count
				)
			)
			. '</p></section>';
	}

	// Build hierarchical pages list.
	$pages       = is_array( $manifest['pages'] ?? null ) ? $manifest['pages'] : array();
	$children_by = array();
	foreach ( $pages as $p ) {
		$pid                   = (int) ( $p['parentId'] ?? 0 );
		$children_by[ $pid ][] = $p;
	}

	$render_tree = static function ( int $parent_id ) use ( &$render_tree, $children_by ): string {
		if ( empty( $children_by[ $parent_id ] ) ) {
			return '';
		}
		$items = '';
		foreach ( $children_by[ $parent_id ] as $p ) {
			$href   = wp_mem_workspace_export_encode_href( (string) $p['paths']['html'] );
			$md     = wp_mem_workspace_export_encode_href( (string) $p['paths']['markdown'] );
			$status = (string) ( $p['status'] ?? '' );
			$items .= '<li><a href="' . esc_attr( $href ) . '">' . esc_html( (string) $p['title'] ) . '</a> '
				. '<small>(' . esc_html( $status ) . ' · <a href="' . esc_attr( $md ) . '">Markdown</a>)</small>'
				. $render_tree( (int) $p['id'] )
				. '</li>';
		}
		return '<ul>' . $items . '</ul>';
	};

	$pages_html = $render_tree( 0 );
	if ( '' === $pages_html ) {
		$pages_html = '<p>' . esc_html__( 'No pages exported.', 'wp-mem' ) . '</p>';
	}

	$posts_html = '';
	$posts      = is_array( $manifest['posts'] ?? null ) ? $manifest['posts'] : array();
	if ( ! empty( $posts ) ) {
		$items = '';
		foreach ( $posts as $p ) {
			$href   = wp_mem_workspace_export_encode_href( (string) $p['paths']['html'] );
			$md     = wp_mem_workspace_export_encode_href( (string) $p['paths']['markdown'] );
			$items .= '<li><a href="' . esc_attr( $href ) . '">' . esc_html( (string) $p['title'] ) . '</a> '
				. '<small>(' . esc_html( (string) $p['status'] ) . ' · <a href="' . esc_attr( $md ) . '">Markdown</a>)</small></li>';
		}
		$posts_html = '<section><h2>' . esc_html__( 'Posts', 'wp-mem' ) . '</h2><ul>' . $items . '</ul></section>';
	}

	$dbs_html = '';
	$dbs      = is_array( $manifest['databases'] ?? null ) ? $manifest['databases'] : array();
	if ( ! empty( $dbs ) ) {
		$items = '';
		foreach ( $dbs as $db ) {
			$csv    = wp_mem_workspace_export_encode_href( (string) $db['paths']['csv'] );
			$json   = wp_mem_workspace_export_encode_href( (string) $db['paths']['schema'] );
			$recs   = wp_mem_workspace_export_encode_href( (string) $db['paths']['records'] );
			$vis    = (string) ( $db['visibility'] ?? $db['status'] ?? '' );
			$items .= '<li><strong>' . esc_html( (string) $db['title'] ) . '</strong> '
				. '(' . (int) $db['recordCount'] . ' records'
				. ( '' !== $vis ? ' · ' . esc_html( $vis ) : '' )
				. ' · <a href="' . esc_attr( $csv ) . '">CSV</a>'
				. ' · <a href="' . esc_attr( $json ) . '">Schema JSON</a>'
				. ' · <a href="' . esc_attr( $recs ) . '">Records JSON</a>)</li>';
		}
		$dbs_html = '<section><h2>' . esc_html__( 'Databases', 'wp-mem' ) . '</h2><ul>' . $items . '</ul></section>';
	}

	$atts_html = '';
	$atts      = is_array( $manifest['attachments'] ?? null ) ? $manifest['attachments'] : array();
	if ( ! empty( $atts ) ) {
		$items = '';
		foreach ( $atts as $att ) {
			$href   = wp_mem_workspace_export_encode_href( (string) $att['archivePath'] );
			$items .= '<li><a href="' . esc_attr( $href ) . '">' . esc_html( (string) $att['archivePath'] ) . '</a> '
				. '<small>(' . esc_html( (string) $att['mimeType'] ) . ', ' . (int) $att['sizeBytes'] . ' B)</small></li>';
		}
		$atts_html = '<section><h2>' . esc_html__( 'Attachments', 'wp-mem' ) . '</h2><ul>' . $items . '</ul></section>';
	}

	$format_id  = (string) ( $manifest['format'] ?? WP_MEM_WORKSPACE_EXPORT_FORMAT );
	$schema_ver = (string) ( $manifest['schemaVersion'] ?? WP_MEM_WORKSPACE_EXPORT_SCHEMA_VERSION );

	return "<!DOCTYPE html>\n"
		. "<html lang=\"{$lang}\">\n"
		. "<head>\n"
		. "<meta charset=\"UTF-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
		. '<meta name="wp-mem-format" content="' . esc_attr( $format_id ) . "\">\n"
		. '<title>' . esc_html( $site_name . ' — Workspace Export' ) . "</title>\n"
		. "<style>body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;line-height:1.6;color:#1f2328;max-width:860px;margin:2rem auto;padding:0 1.25rem}section.wm-warning{background:#ffebe9;border:2px solid #cf222e;border-radius:6px;padding:1rem;margin:1rem 0}p.wm-format{background:#f6f8fa;border:1px solid #d0d7de;border-radius:6px;padding:.65rem .85rem;font-size:.9rem;color:#57606a}ul{padding-left:1.5rem}small{color:#57606a}</style>\n"
		. "</head>\n"
		. "<body>\n"
		. '<h1>' . esc_html( $site_name ) . " — Workspace Export</h1>\n"
		. '<p>' . esc_html__( 'Generated:', 'wp-mem' ) . ' ' . esc_html( (string) $manifest['generatedAt'] )
		. ' · <a href="manifest.json">manifest.json</a></p>'
		. '<p class="wm-format">'
		. esc_html(
			sprintf(
				/* translators: 1: archive format identifier, 2: schema version */
				__( 'Archive format: %1$s (v%2$s) — portable offline workspace export. Separate from Notion ZIP archives and wp-mem recoverable snapshots.', 'wp-mem' ),
				$format_id,
				$schema_ver
			)
		)
		. '</p>'
		. $banner
		. '<section><h2>' . esc_html__( 'Pages', 'wp-mem' ) . '</h2>' . $pages_html . '</section>'
		. $posts_html
		. $dbs_html
		. $atts_html
		. "</body>\n</html>\n";
}

/**
 * Generate a complete portable workspace export ZIP archive for the current authorized owner.
 *
 * @param array<string, mixed> $args {
 *     Optional arguments.
 *     @type bool        $includeDrafts        Include draft/pending/future items the owner may export. Default true.
 *     @type bool        $includePrivate       Include private items the owner may export. Default true.
 *     @type bool        $includeArchiveBase64 Include base64 ZIP bytes in returned payload if within inline cap. Default false.
 *     @type bool        $ephemeral            If true, delete temporary ZIP & sidecar immediately after reading bytes. Default false.
 *     @type string|null $tempBaseDir          Optional temp base dir override (for tests).
 * }
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_workspace_export_generate( array $args = array() ) {
	if ( ! wp_mem_workspace_export_can_export() ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'Only workspace owners can export the complete workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error(
			'wp_mem_zip_unavailable',
			__( 'ZIP archive support is required to export the workspace.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$options = array(
		'includeDrafts'        => array_key_exists( 'includeDrafts', $args ) ? (bool) $args['includeDrafts'] : true,
		'includePrivate'       => array_key_exists( 'includePrivate', $args ) ? (bool) $args['includePrivate'] : true,
		'includeArchiveBase64' => ! empty( $args['includeArchiveBase64'] ),
		'ephemeral'            => ! empty( $args['ephemeral'] ),
		'tempBaseDir'          => isset( $args['tempBaseDir'] ) && is_string( $args['tempBaseDir'] ) ? $args['tempBaseDir'] : null,
	);

	// Sweep expired or orphaned temp files from earlier runs.
	wp_mem_workspace_export_cleanup_stale( null, $options['tempBaseDir'] );

	$temp_dir = wp_mem_workspace_export_temp_dir( $options['tempBaseDir'] );
	if ( is_wp_error( $temp_dir ) ) {
		return $temp_dir;
	}

	$batch_size       = max( 1, (int) apply_filters( 'wp_mem_workspace_export_batch_size', WP_MEM_WORKSPACE_EXPORT_BATCH_SIZE ) );
	$max_archive_bytes = max( 1024, (int) apply_filters( 'wp_mem_workspace_export_max_bytes', WP_MEM_WORKSPACE_EXPORT_MAX_BYTES ) );
	$max_file_bytes   = max( 1, (int) apply_filters( 'wp_mem_workspace_export_max_file_bytes', WP_MEM_WORKSPACE_EXPORT_MAX_FILE_BYTES ) );
	$max_objects      = max( 1, (int) apply_filters( 'wp_mem_workspace_export_max_objects', WP_MEM_WORKSPACE_EXPORT_MAX_OBJECTS ) );
	$inline_max_bytes = max( 1024, (int) apply_filters( 'wp_mem_workspace_export_mcp_inline_max_bytes', WP_MEM_WORKSPACE_EXPORT_MCP_INLINE_MAX_BYTES ) );
	$ttl              = max( 60, (int) apply_filters( 'wp_mem_workspace_export_ttl', WP_MEM_WORKSPACE_EXPORT_TTL ) );

	$uploads         = wp_get_upload_dir();
	$uploads_basedir = (string) ( $uploads['basedir'] ?? '' );
	$uploads_baseurl = (string) ( $uploads['baseurl'] ?? '' );

	$export_id    = wp_mem_workspace_export_new_id();
	$working_path = $temp_dir . '/' . $export_id . '.zip.part';
	$final_path   = $temp_dir . '/' . $export_id . '.zip';
	$meta_path    = $temp_dir . '/' . $export_id . '.json';

	$warnings        = array();
	$missing_files   = array();
	$limits_reached  = array();
	$excluded_counts = array(
		'pages'       => 0,
		'databases'   => 0,
		'records'     => 0,
		'attachments' => 0,
	);
	$object_count    = 0;
	$packed_bytes    = 0;

	$check_object_budget = static function ( string $kind ) use ( &$object_count, $max_objects, &$limits_reached, &$warnings ): bool {
		if ( $object_count >= $max_objects ) {
			if ( ! in_array( 'maxObjects', $limits_reached, true ) ) {
				$limits_reached[] = 'maxObjects';
				$warnings[]       = array(
					'code'    => 'object_limit_reached',
					'message' => sprintf(
						/* translators: %d: maximum exportable object count */
						__( 'Workspace export reached the %d object limit; remaining items were omitted.', 'wp-mem' ),
						$max_objects
					),
				);
			}
			return false;
		}
		++$object_count;
		return true;
	};

	$statuses = array( 'publish', 'private', 'draft', 'pending', 'future' );

	// 1. Paginated enumeration of workspace pages and posts (excluding database records).
	$raw_docs = wp_mem_workspace_export_paginate(
		static function ( int $page, int $per_page ) use ( $statuses ): array {
			$q = new WP_Query(
				array(
					'post_type'              => array( 'page', 'post' ),
					'post_status'            => $statuses,
					'posts_per_page'         => $per_page,
					'paged'                  => $page,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			return is_array( $q->posts ) ? $q->posts : array();
		},
		$batch_size
	);

	$allowed_pages = array();
	$allowed_posts = array();
	foreach ( $raw_docs as $doc_post ) {
		if ( ! ( $doc_post instanceof WP_Post ) ) {
			continue;
		}
		// Skip legacy database records stored as post_type=page.
		if ( (int) get_post_meta( $doc_post->ID, '_wp_mem_db', true ) > 0 ) {
			continue;
		}
		if ( ! wp_mem_workspace_export_can_read_document( $doc_post, $options ) ) {
			++$excluded_counts['pages'];
			continue;
		}
		if ( ! $check_object_budget( 'document' ) ) {
			break;
		}
		if ( 'post' === $doc_post->post_type ) {
			$allowed_posts[ (int) $doc_post->ID ] = $doc_post;
		} else {
			$allowed_pages[ (int) $doc_post->ID ] = $doc_post;
		}
	}

	// 2. Paginated enumeration of workspace databases and their records.
	$raw_dbs = wp_mem_workspace_export_paginate(
		static function ( int $page, int $per_page ) use ( $statuses ): array {
			$q = new WP_Query(
				array(
					'post_type'              => 'wp_mem_db',
					'post_status'            => $statuses,
					'posts_per_page'         => $per_page,
					'paged'                  => $page,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			return is_array( $q->posts ) ? $q->posts : array();
		},
		$batch_size
	);

	$allowed_dbs     = array();
	$records_by_db   = array();
	$record_by_id    = array();
	foreach ( $raw_dbs as $db_post ) {
		if ( ! ( $db_post instanceof WP_Post ) ) {
			continue;
		}
		if ( ! wp_mem_workspace_export_can_read_database( $db_post, $options ) ) {
			++$excluded_counts['databases'];
			continue;
		}
		if ( ! $check_object_budget( 'database' ) ) {
			break;
		}

		$db_id                 = (int) $db_post->ID;
		$allowed_dbs[ $db_id ] = $db_post;
		$records_by_db[ $db_id ] = array();

		$raw_records = wp_mem_workspace_export_paginate(
			static function ( int $page, int $per_page ) use ( $db_id, $statuses ): array {
				$q = new WP_Query(
					array(
						'post_type'              => array( 'wp_mem_record', 'page' ),
						'post_status'            => $statuses,
						'posts_per_page'         => $per_page,
						'paged'                  => $page,
						'meta_key'               => '_wp_mem_db',
						'meta_value'             => $db_id,
						'orderby'                => 'ID',
						'order'                  => 'ASC',
						'no_found_rows'          => true,
						'update_post_term_cache' => false,
					)
				);
				return is_array( $q->posts ) ? $q->posts : array();
			},
			$batch_size
		);

		foreach ( $raw_records as $rec_post ) {
			if ( ! ( $rec_post instanceof WP_Post ) ) {
				continue;
			}
			if ( ! wp_mem_workspace_export_can_read_record( $rec_post, $db_id, $options ) ) {
				++$excluded_counts['records'];
				continue;
			}
			if ( ! $check_object_budget( 'record' ) ) {
				break;
			}
			$records_by_db[ $db_id ][ (int) $rec_post->ID ] = $rec_post;
			$record_by_id[ (int) $rec_post->ID ]            = array(
				'dbId' => $db_id,
				'post' => $rec_post,
			);
		}
	}

	// 3. Allocate deterministic archive paths for pages (preserving hierarchy), posts, and databases.
	$used_page_stems = array();
	$page_paths      = array(); // pageId => ['stem' => ..., 'markdown' => ..., 'html' => ..., 'parentId' => ..., 'ancestors' => ...]

	// Compute sanitized parent links restricted to exported pages (cycle-safe).
	$effective_parent = array();
	foreach ( $allowed_pages as $pid => $p ) {
		$candidate_parent = (int) $p->post_parent;
		if ( $candidate_parent > 0 && isset( $allowed_pages[ $candidate_parent ] ) && $candidate_parent !== $pid ) {
			$effective_parent[ $pid ] = $candidate_parent;
		} else {
			$effective_parent[ $pid ] = 0;
		}
	}

	// Assign parent folders before children (topological depth order).
	$page_depth = array();
	$compute_depth = static function ( int $pid ) use ( &$compute_depth, &$page_depth, $effective_parent ): int {
		if ( isset( $page_depth[ $pid ] ) ) {
			return $page_depth[ $pid ];
		}
		$seen  = array( $pid => true );
		$depth = 0;
		$cur   = $effective_parent[ $pid ] ?? 0;
		while ( $cur > 0 && ! isset( $seen[ $cur ] ) && $depth < 12 ) {
			$seen[ $cur ] = true;
			++$depth;
			$cur = $effective_parent[ $cur ] ?? 0;
		}
		$page_depth[ $pid ] = $depth;
		return $depth;
	};
	foreach ( array_keys( $allowed_pages ) as $pid ) {
		$compute_depth( $pid );
	}
	$ordered_page_ids = array_keys( $allowed_pages );
	usort(
		$ordered_page_ids,
		static function ( int $a, int $b ) use ( $page_depth, $allowed_pages ): int {
			if ( $page_depth[ $a ] !== $page_depth[ $b ] ) {
				return $page_depth[ $a ] <=> $page_depth[ $b ];
			}
			if ( (int) $allowed_pages[ $a ]->menu_order !== (int) $allowed_pages[ $b ]->menu_order ) {
				return (int) $allowed_pages[ $a ]->menu_order <=> (int) $allowed_pages[ $b ]->menu_order;
			}
			return $a <=> $b;
		}
	);

	foreach ( $ordered_page_ids as $pid ) {
		$post      = $allowed_pages[ $pid ];
		$parent_id = $effective_parent[ $pid ];
		$parent_dir = ( $parent_id > 0 && isset( $page_paths[ $parent_id ] ) && $page_depth[ $pid ] <= 8 )
			? $page_paths[ $parent_id ]['stem']
			: 'pages';

		$title = wp_mem_workspace_export_canonical_title( $post, 'page-' . $pid );
		$stem  = wp_mem_workspace_export_sanitize_segment( $title, 'page-' . $pid );
		$base  = wp_mem_workspace_export_unique_stem( $parent_dir, $stem, $pid, $used_page_stems );

		$ancestors = array();
		$cur       = $parent_id;
		$guard     = array( $pid => true );
		while ( $cur > 0 && ! isset( $guard[ $cur ] ) ) {
			$guard[ $cur ] = true;
			array_unshift( $ancestors, $cur );
			$cur = $effective_parent[ $cur ] ?? 0;
		}

		$page_paths[ $pid ] = array(
			'stem'      => $base,
			'markdown'  => $base . '.md',
			'html'      => $base . '.html',
			'parentId'  => $parent_id,
			'ancestors' => $ancestors,
		);
	}

	// Posts paths.
	$used_post_stems = array();
	$post_paths      = array();
	foreach ( $allowed_posts as $pid => $post ) {
		$title = wp_mem_workspace_export_canonical_title( $post, 'post-' . $pid );
		$stem  = wp_mem_workspace_export_sanitize_segment( $title, 'post-' . $pid );
		$base  = wp_mem_workspace_export_unique_stem( 'posts', $stem, $pid, $used_post_stems );

		$post_paths[ $pid ] = array(
			'stem'     => $base,
			'markdown' => $base . '.md',
			'html'     => $base . '.html',
		);
	}

	// Database & record paths.
	$used_db_dirs = array();
	$db_paths     = array();
	$record_paths = array();
	foreach ( $allowed_dbs as $db_id => $db_post ) {
		$db_title = wp_mem_workspace_export_canonical_title( $db_post, 'database-' . $db_id );
		$db_stem  = wp_mem_workspace_export_sanitize_segment( $db_title, 'database-' . $db_id );
		$db_dir   = wp_mem_workspace_export_unique_stem( 'databases', $db_stem, $db_id, $used_db_dirs );

		$db_paths[ $db_id ] = array(
			'dir'     => $db_dir,
			'schema'  => $db_dir . '/database.json',
			'csv'     => $db_dir . '/records.csv',
			'records' => $db_dir . '/records.json',
		);

		$used_rec_stems = array();
		foreach ( $records_by_db[ $db_id ] as $rec_id => $rec_post ) {
			$rec_title = wp_mem_workspace_export_canonical_title( $rec_post, 'record-' . $rec_id );
			$rec_stem  = wp_mem_workspace_export_sanitize_segment( $rec_title, 'record-' . $rec_id );
			$rec_base  = wp_mem_workspace_export_unique_stem( $db_dir . '/records', $rec_stem, $rec_id, $used_rec_stems );

			$record_paths[ $rec_id ] = array(
				'dbId'     => $db_id,
				'stem'     => $rec_base,
				'markdown' => $rec_base . '.md',
				'html'     => $rec_base . '.html',
			);
		}
	}

	// 4. Discover all attachments referenced by exported objects (direct children + featured + inline).
	$att_refs        = array(); // attId => [ ['type' => ..., 'id' => ...], ... ]
	$direct_children = array(); // parentId => int[]

	$add_att_ref = static function ( int $att_id, string $ref_type, int $ref_id ) use ( &$att_refs ): void {
		if ( $att_id <= 0 ) {
			return;
		}
		if ( ! isset( $att_refs[ $att_id ] ) ) {
			$att_refs[ $att_id ] = array();
		}
		$key = $ref_type . ':' . $ref_id;
		$att_refs[ $att_id ][ $key ] = array(
			'type' => $ref_type,
			'id'   => $ref_id,
		);
	};

	$all_owner_objects = array(); // objectId => ['type' => ..., 'post' => WP_Post]
	foreach ( $allowed_pages as $pid => $p ) {
		$all_owner_objects[ $pid ] = array( 'type' => 'page', 'post' => $p );
	}
	foreach ( $allowed_posts as $pid => $p ) {
		$all_owner_objects[ $pid ] = array( 'type' => 'post', 'post' => $p );
	}
	foreach ( $allowed_dbs as $db_id => $db_post ) {
		$all_owner_objects[ $db_id ] = array( 'type' => 'database', 'post' => $db_post );
	}
	foreach ( $record_by_id as $rec_id => $rec_entry ) {
		$all_owner_objects[ $rec_id ] = array( 'type' => 'record', 'post' => $rec_entry['post'] );
	}

	// Paginated query for direct child attachments of all exported objects.
	$parent_ids = array_keys( $all_owner_objects );
	if ( ! empty( $parent_ids ) ) {
		foreach ( array_chunk( $parent_ids, 100 ) as $chunk ) {
			$child_atts = wp_mem_workspace_export_paginate(
				static function ( int $page, int $per_page ) use ( $chunk ): array {
					$q = new WP_Query(
						array(
							'post_type'              => 'attachment',
							'post_status'            => 'inherit',
							'post_parent__in'        => $chunk,
							'posts_per_page'         => $per_page,
							'paged'                  => $page,
							'orderby'                => 'ID',
							'order'                  => 'ASC',
							'no_found_rows'          => true,
							'update_post_term_cache' => false,
						)
					);
					return is_array( $q->posts ) ? $q->posts : array();
				},
				$batch_size
			);

			foreach ( $child_atts as $att_post ) {
				if ( ! ( $att_post instanceof WP_Post ) ) {
					continue;
				}
				$parent_id = (int) $att_post->post_parent;
				if ( isset( $all_owner_objects[ $parent_id ] ) ) {
					$direct_children[ $parent_id ][] = (int) $att_post->ID;
					$add_att_ref( (int) $att_post->ID, $all_owner_objects[ $parent_id ]['type'], $parent_id );
				}
			}
		}
	}

	// Inline / block / featured attachments per exported object.
	foreach ( $all_owner_objects as $obj_id => $entry ) {
		foreach ( wp_mem_workspace_export_find_post_attachment_ids( $entry['post'], $uploads_baseurl ) as $aid ) {
			$add_att_ref( $aid, $entry['type'], $obj_id );
		}
	}

	// Verify per-object access, disk existence, byte integrity, and unique paths for every attachment.
	ksort( $att_refs, SORT_NUMERIC );
	$used_att_paths    = array();
	$exported_atts     = array(); // attId => metadata + realPath
	$att_id_to_path    = array();
	$url_to_archive_md = array();
	$url_to_archive_ht = array();

	foreach ( $att_refs as $att_id => $ref_map ) {
		$att_post = get_post( $att_id );
		if ( ! ( $att_post instanceof WP_Post ) || 'attachment' !== $att_post->post_type ) {
			continue;
		}
		if ( ! wp_mem_workspace_export_can_read_attachment( $att_post, $options ) ) {
			++$excluded_counts['attachments'];
			continue;
		}
		if ( ! $check_object_budget( 'attachment' ) ) {
			break;
		}

		$refs         = array_values( $ref_map );
		$att_url      = (string) wp_get_attachment_url( $att_id );
		$att_title    = '' !== trim( $att_post->post_title ) ? html_entity_decode( $att_post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : 'attachment-' . $att_id;
		$attached_rel = (string) get_post_meta( $att_id, '_wp_attached_file', true );
		$raw_basename = '' !== $attached_rel ? wp_basename( $attached_rel ) : ( '' !== $att_url ? wp_basename( (string) wp_parse_url( $att_url, PHP_URL_PATH ) ) : 'attachment-' . $att_id );

		$resolved = wp_mem_workspace_export_resolve_attachment_file( $att_id, $uploads_basedir );
		if ( empty( $resolved['ok'] ) ) {
			$missing_files[] = array(
				'attachmentId' => $att_id,
				'title'        => $att_title,
				'filename'     => $raw_basename,
				'expectedPath' => (string) ( $resolved['expectedPath'] ?? $raw_basename ),
				'reason'       => (string) ( $resolved['reason'] ?? 'Missing file.' ),
				'referencedBy' => $refs,
			);
			$warnings[] = array(
				'code'       => (string) ( $resolved['code'] ?? 'missing_attachment_file' ),
				'objectType' => 'attachment',
				'objectId'   => $att_id,
				'path'       => (string) ( $resolved['expectedPath'] ?? $raw_basename ),
				'message'    => sprintf(
					/* translators: 1: attachment filename, 2: failure reason */
					__( 'Attachment "%1$s" could not be packaged: %2$s', 'wp-mem' ),
					$raw_basename,
					(string) ( $resolved['reason'] ?? 'Missing file.' )
				),
			);
			continue;
		}

		$file_size = (int) $resolved['sizeBytes'];
		if ( $file_size > $max_file_bytes ) {
			if ( ! in_array( 'maxFileBytes', $limits_reached, true ) ) {
				$limits_reached[] = 'maxFileBytes';
			}
			$missing_files[] = array(
				'attachmentId' => $att_id,
				'title'        => $att_title,
				'filename'     => $raw_basename,
				'expectedPath' => (string) $resolved['expectedPath'],
				'reason'       => sprintf( 'File size (%d bytes) exceeds per-file export limit (%d bytes).', $file_size, $max_file_bytes ),
				'referencedBy' => $refs,
			);
			$warnings[] = array(
				'code'       => 'file_size_limit',
				'objectType' => 'attachment',
				'objectId'   => $att_id,
				'path'       => (string) $resolved['expectedPath'],
				'message'    => sprintf(
					/* translators: 1: filename, 2: size limit */
					__( 'Attachment "%1$s" exceeds the %2$s per-file export limit and was omitted.', 'wp-mem' ),
					$raw_basename,
					size_format( $max_file_bytes )
				),
			);
			continue;
		}

		if ( $packed_bytes + $file_size > $max_archive_bytes ) {
			if ( ! in_array( 'maxArchiveBytes', $limits_reached, true ) ) {
				$limits_reached[] = 'maxArchiveBytes';
			}
			$missing_files[] = array(
				'attachmentId' => $att_id,
				'title'        => $att_title,
				'filename'     => $raw_basename,
				'expectedPath' => (string) $resolved['expectedPath'],
				'reason'       => sprintf( 'Adding file (%d bytes) would exceed archive size limit (%d bytes).', $file_size, $max_archive_bytes ),
				'referencedBy' => $refs,
			);
			$warnings[] = array(
				'code'       => 'archive_size_limit',
				'objectType' => 'attachment',
				'objectId'   => $att_id,
				'path'       => (string) $resolved['expectedPath'],
				'message'    => sprintf(
					/* translators: 1: filename, 2: archive size limit */
					__( 'Attachment "%1$s" was omitted because the archive reached the %2$s size limit.', 'wp-mem' ),
					$raw_basename,
					size_format( $max_archive_bytes )
				),
			);
			continue;
		}

		// Split basename into stem + extension for safe, case-insensitively unique allocation.
		$dot  = strrpos( $raw_basename, '.' );
		$stem = false !== $dot && $dot > 0 ? substr( $raw_basename, 0, $dot ) : $raw_basename;
		$ext  = false !== $dot && $dot > 0 ? wp_mem_workspace_export_sanitize_extension( substr( $raw_basename, $dot + 1 ) ) : '';
		$safe_stem    = wp_mem_workspace_export_sanitize_segment( $stem, 'attachment-' . $att_id );
		$archive_path = wp_mem_workspace_export_unique_path( 'attachments', $safe_stem, '' !== $ext ? '.' . $ext : '', $att_id, $used_att_paths );

		$packed_bytes += $file_size;
		$att_id_to_path[ $att_id ] = $archive_path;

		// Map primary URL + any resized thumbnail URLs to the exported original archive file.
		if ( '' !== $att_url ) {
			$url_to_archive_md[ $att_url ] = $archive_path;
			$url_to_archive_ht[ $att_url ] = $archive_path;
			$att_meta = wp_get_attachment_metadata( $att_id );
			if ( is_array( $att_meta ) && ! empty( $att_meta['sizes'] ) && is_array( $att_meta['sizes'] ) ) {
				$url_dir = trailingslashit( dirname( $att_url ) );
				foreach ( $att_meta['sizes'] as $size_info ) {
					if ( ! empty( $size_info['file'] ) && is_string( $size_info['file'] ) ) {
						$sized_url                       = $url_dir . $size_info['file'];
						$url_to_archive_md[ $sized_url ] = $archive_path;
						$url_to_archive_ht[ $sized_url ] = $archive_path;
					}
				}
			}
		}

		$exported_atts[ $att_id ] = array(
			'id'               => $att_id,
			'title'            => $att_title,
			'originalFilename' => $raw_basename,
			'archivePath'      => $archive_path,
			'mimeType'         => (string) get_post_mime_type( $att_id ),
			'sizeBytes'        => $file_size,
			'sha256'           => (string) $resolved['sha256'],
			'parentId'         => (int) $att_post->post_parent,
			'referencedBy'     => $refs,
			'_realPath'        => (string) $resolved['realPath'],
		);
	}

	// Populate internal document & database URL lookup maps for offline link rewriting.
	$doc_id_to_md   = array();
	$doc_id_to_html = array();
	foreach ( $page_paths as $pid => $pp ) {
		$doc_id_to_md[ $pid ]   = $pp['markdown'];
		$doc_id_to_html[ $pid ] = $pp['html'];
		$perm                   = (string) get_permalink( $pid );
		if ( '' !== $perm ) {
			$url_to_archive_md[ $perm ] = $pp['markdown'];
			$url_to_archive_ht[ $perm ] = $pp['html'];
		}
	}
	foreach ( $post_paths as $pid => $pp ) {
		$doc_id_to_md[ $pid ]   = $pp['markdown'];
		$doc_id_to_html[ $pid ] = $pp['html'];
		$perm                   = (string) get_permalink( $pid );
		if ( '' !== $perm ) {
			$url_to_archive_md[ $perm ] = $pp['markdown'];
			$url_to_archive_ht[ $perm ] = $pp['html'];
		}
	}
	foreach ( $record_paths as $rec_id => $rp ) {
		$doc_id_to_md[ $rec_id ]   = $rp['markdown'];
		$doc_id_to_html[ $rec_id ] = $rp['html'];
	}
	$db_id_to_csv = array();
	foreach ( $db_paths as $db_id => $dp ) {
		$db_id_to_csv[ $db_id ] = $dp['csv'];
	}

	// Build ZIP archive in protected working temp file with guaranteed cleanup on error/interruption.
	wp_mem_workspace_export_track_temp( $working_path );
	$zip = new ZipArchive();

	try {
		if ( ! touch( $working_path ) ) {
			throw new RuntimeException( 'Could not allocate temporary export file.' );
		}
		@chmod( $working_path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.

		if ( true !== $zip->open( $working_path, ZipArchive::OVERWRITE | ZipArchive::CREATE ) ) {
			throw new RuntimeException( 'Could not open ZIP archive for writing.' );
		}

		$add_string_entry = static function ( string $entry_path, string $content ) use ( $zip, &$packed_bytes, $max_archive_bytes, &$limits_reached, &$warnings ): bool {
			$len = strlen( $content );
			if ( $packed_bytes + $len > $max_archive_bytes ) {
				if ( ! in_array( 'maxArchiveBytes', $limits_reached, true ) ) {
					$limits_reached[] = 'maxArchiveBytes';
					$warnings[]       = array(
						'code'    => 'archive_size_limit',
						'path'    => $entry_path,
						'message' => sprintf(
							/* translators: %s: archive size limit */
							__( 'Workspace export reached the %s size limit; some files were omitted.', 'wp-mem' ),
							size_format( $max_archive_bytes )
						),
					);
				}
				return false;
			}
			if ( ! $zip->addFromString( $entry_path, $content ) ) {
				throw new RuntimeException( 'Failed to write archive entry: ' . esc_html( $entry_path ) );
			}
			$packed_bytes += $len;
			return true;
		};

		// 5. Add verified attachment binary files to ZIP.
		foreach ( $exported_atts as $att_id => $att ) {
			if ( ! $zip->addFile( $att['_realPath'], $att['archivePath'] ) ) {
				throw new RuntimeException( 'Failed to package attachment file: ' . $att['archivePath'] );
			}
		}

		// Helper to render and add a document (page, post, or record) as Markdown + HTML.
		$page_links_map = array();
		$render_doc     = static function ( WP_Post $post, string $md_path, string $html_path, string $meta_table_html = '', string $meta_md_prefix = '' ) use (
			$add_string_entry,
			$url_to_archive_md,
			$url_to_archive_ht,
			$att_id_to_path,
			$doc_id_to_md,
			$doc_id_to_html,
			$db_id_to_csv,
			$direct_children,
			$exported_atts,
			$missing_files,
			&$page_links_map
		): void {
			$title      = wp_mem_workspace_export_canonical_title( $post, 'Untitled' );
			$visibility = wp_mem_workspace_export_object_visibility( (string) $post->post_status, '' !== (string) $post->post_password, (string) $post->post_type );
			$raw_html   = function_exists( 'do_blocks' ) ? do_blocks( (string) $post->post_content ) : (string) $post->post_content;
			$clean_html = wp_kses_post( $raw_html );

			$html_for_html = wp_mem_workspace_export_rewrite_html_links(
				$clean_html,
				$html_path,
				$url_to_archive_ht,
				$att_id_to_path,
				$doc_id_to_html,
				$db_id_to_csv
			);
			$html_for_md = wp_mem_workspace_export_rewrite_html_links(
				$clean_html,
				$md_path,
				$url_to_archive_md,
				$att_id_to_path,
				$doc_id_to_md,
				$db_id_to_csv
			);

			// Record outbound internal links found in rewritten HTML for manifest relationships.
			if ( preg_match_all( '/href="([^"]+)"/', $html_for_html, $hrefs ) ) {
				foreach ( array_unique( $hrefs[1] ) as $href ) {
					if ( ! preg_match( '/^(?:https?:|mailto:|#)/i', $href ) ) {
						$page_links_map[] = array(
							'sourceId'   => (int) $post->ID,
							'sourcePath' => $html_path,
							'targetHref' => $href,
						);
					}
				}
			}

			// Direct attachments not already referenced in the body.
			$extra_md_lines   = array();
			$extra_html_items = array();
			foreach ( ( $direct_children[ $post->ID ] ?? array() ) as $child_aid ) {
				if ( isset( $exported_atts[ $child_aid ] ) ) {
					$att     = $exported_atts[ $child_aid ];
					$rel_md  = wp_mem_workspace_export_encode_href( wp_mem_workspace_export_relative_path( $md_path, $att['archivePath'] ) );
					$rel_ht  = wp_mem_workspace_export_encode_href( wp_mem_workspace_export_relative_path( $html_path, $att['archivePath'] ) );
					if ( false === strpos( $html_for_html, $rel_ht ) ) {
						$extra_md_lines[]   = '- [' . $att['title'] . '](' . $rel_md . ')';
						$extra_html_items[] = '<li><a href="' . esc_attr( $rel_ht ) . '">' . esc_html( $att['title'] ) . '</a></li>';
					}
				}
			}
			// Note any missing attachment files referencing this document.
			foreach ( $missing_files as $mf ) {
				foreach ( $mf['referencedBy'] as $ref ) {
					if ( (int) $ref['id'] === (int) $post->ID ) {
						$extra_md_lines[]   = '- [Missing attachment: ' . $mf['filename'] . '] (' . $mf['reason'] . ')';
						$extra_html_items[] = '<li><strong>' . esc_html__( 'Missing attachment:', 'wp-mem' ) . '</strong> ' . esc_html( $mf['filename'] ) . ' — ' . esc_html( $mf['reason'] ) . '</li>';
						break;
					}
				}
			}

			$body_md = function_exists( 'wp_mem_transfer_html_to_markdown' )
				? wp_mem_transfer_html_to_markdown( $html_for_md )
				: trim( html_entity_decode( wp_strip_all_tags( $html_for_md ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			$md_parts = array();
			if ( 0 !== strpos( ltrim( $body_md ), '# ' . $title ) ) {
				$md_parts[] = '# ' . $title;
			}
			if ( '' !== $meta_md_prefix ) {
				$md_parts[] = $meta_md_prefix;
			}
			if ( '' !== $body_md ) {
				$md_parts[] = $body_md;
			}
			if ( ! empty( $extra_md_lines ) ) {
				$md_parts[] = "## Attachments\n" . implode( "\n", $extra_md_lines );
			}
			$add_string_entry( $md_path, implode( "\n\n", $md_parts ) . "\n" );

			$att_section = '';
			if ( ! empty( $extra_html_items ) ) {
				$att_section = '<section aria-label="' . esc_attr__( 'Attachments', 'wp-mem' ) . '"><h2>'
					. esc_html__( 'Attachments', 'wp-mem' ) . '</h2><ul>' . implode( '', $extra_html_items ) . '</ul></section>';
			}
			$index_href = wp_mem_workspace_export_encode_href( wp_mem_workspace_export_relative_path( $html_path, 'index.html' ) );
			$html_doc   = wp_mem_workspace_export_wrap_html(
				$title,
				$html_for_html,
				$meta_table_html,
				$att_section,
				$index_href,
				array(
					'status'     => (string) $post->post_status,
					'visibility' => $visibility,
				)
			);
			$add_string_entry( $html_path, $html_doc );
		};

		// Collect sanitized single-value post meta for an object.
		$safe_meta_for = static function ( int $post_id ): array {
			$raw = get_post_meta( $post_id );
			if ( ! is_array( $raw ) ) {
				return array();
			}
			$flat = array();
			foreach ( $raw as $k => $vals ) {
				$flat[ $k ] = is_array( $vals ) ? maybe_unserialize( $vals[0] ?? null ) : maybe_unserialize( $vals );
			}
			return wp_mem_workspace_export_filter_metadata( $flat );
		};

		$author_summary = static function ( int $user_id ): array {
			$user = $user_id > 0 ? get_userdata( $user_id ) : false;
			return array(
				'id'   => $user_id,
				'name' => ( $user instanceof WP_User && '' !== trim( $user->display_name ) ) ? $user->display_name : __( 'Unknown', 'wp-mem' ),
			);
		};

		// 6. Export pages and build hierarchy map.
		$manifest_pages = array();
		$children_map   = array();
		foreach ( $ordered_page_ids as $pid ) {
			$pp = $page_paths[ $pid ];
			if ( $pp['parentId'] > 0 ) {
				$children_map[ $pp['parentId'] ][] = $pid;
			}
		}

		$page_hierarchy_rel = array();
		foreach ( $ordered_page_ids as $pid ) {
			$post = $allowed_pages[ $pid ];
			$pp   = $page_paths[ $pid ];
			$render_doc( $post, $pp['markdown'], $pp['html'] );

			$kids = $children_map[ $pid ] ?? array();
			if ( ! empty( $kids ) ) {
				$page_hierarchy_rel[] = array(
					'parentId'    => $pid,
					'childrenIds' => $kids,
				);
			}

			$manifest_pages[] = array(
				'id'          => $pid,
				'postType'    => 'page',
				'title'       => wp_mem_workspace_export_canonical_title( $post, 'Untitled' ),
				'slug'        => (string) $post->post_name,
				'status'      => (string) $post->post_status,
				'visibility'  => wp_mem_workspace_export_object_visibility( (string) $post->post_status, '' !== (string) $post->post_password, 'page' ),
				'parentId'    => $pp['parentId'],
				'ancestors'   => $pp['ancestors'],
				'childrenIds' => $kids,
				'menuOrder'   => (int) $post->menu_order,
				'author'      => $author_summary( (int) $post->post_author ),
				'createdAt'   => (string) $post->post_date_gmt,
				'modifiedAt'  => (string) $post->post_modified_gmt,
				'metadata'    => $safe_meta_for( $pid ),
				'paths'       => array(
					'markdown' => $pp['markdown'],
					'html'     => $pp['html'],
				),
			);
		}

		// 7. Export posts.
		$manifest_posts = array();
		foreach ( $allowed_posts as $pid => $post ) {
			$pp = $post_paths[ $pid ];
			$render_doc( $post, $pp['markdown'], $pp['html'] );

			$manifest_posts[] = array(
				'id'         => $pid,
				'postType'   => 'post',
				'title'      => wp_mem_workspace_export_canonical_title( $post, 'Untitled' ),
				'slug'       => (string) $post->post_name,
				'status'     => (string) $post->post_status,
				'visibility' => wp_mem_workspace_export_object_visibility( (string) $post->post_status, '' !== (string) $post->post_password, 'post' ),
				'author'     => $author_summary( (int) $post->post_author ),
				'createdAt'  => (string) $post->post_date_gmt,
				'modifiedAt' => (string) $post->post_modified_gmt,
				'metadata'   => $safe_meta_for( $pid ),
				'paths'      => array(
					'markdown' => $pp['markdown'],
					'html'     => $pp['html'],
				),
			);
		}

		// 8. Export databases (schema, views, presets, templates, typed CSV, JSON records, record pages, relations).
		$manifest_dbs       = array();
		$db_relations_map   = array();
		$total_record_count = 0;

		foreach ( $allowed_dbs as $db_id => $db_post ) {
			$dp       = $db_paths[ $db_id ];
			$db_data  = function_exists( 'wp_mem_databases_format_database' )
				? wp_mem_databases_format_database( $db_post, false )
				: array(
					'id'            => $db_id,
					'title'         => wp_mem_workspace_export_canonical_title( $db_post, 'Untitled database' ),
					'postStatus'    => (string) $db_post->post_status,
					'slug'          => (string) $db_post->post_name,
					'description'   => wp_strip_all_tags( (string) $db_post->post_content ),
					'fields'        => array(),
					'schemaVersion' => 1,
					'views'         => array(),
					'defaultViewId' => '',
					'presets'       => array(),
					'templates'     => array(),
				);
			$db_title_canonical = wp_mem_workspace_export_canonical_title( $db_post, 'Untitled database' );
			$db_data['title']   = $db_title_canonical;
			$db_visibility      = wp_mem_workspace_export_object_visibility( (string) $db_post->post_status, '' !== (string) $db_post->post_password, 'wp_mem_db' );
			$schema       = is_array( $db_data['fields'] ?? null ) ? $db_data['fields'] : array();
			$schema_by_id = array();
			foreach ( $schema as $def ) {
				if ( isset( $def['id'] ) ) {
					$schema_by_id[ $def['id'] ] = $def;
				}
			}
			$title_column = (string) ( get_post_meta( $db_id, '_wp_mem_title_column', true ) ?: 'Title' );

			$formatted_records = array();
			$json_records      = array();

			foreach ( $records_by_db[ $db_id ] as $rec_id => $rec_post ) {
				$rp  = $record_paths[ $rec_id ];
				$rec = function_exists( 'wp_mem_databases_format_record' )
					? wp_mem_databases_format_record( $rec_post, $db_id, $schema, false )
					: array(
						'id'                => $rec_id,
						'dbId'              => $db_id,
						'title'             => wp_mem_workspace_export_canonical_title( $rec_post, 'Untitled' ),
						'postStatus'        => (string) $rec_post->post_status,
						'fields'            => array(),
						'resolvedRelations' => array(),
						'creator'           => $author_summary( (int) $rec_post->post_author ),
						'lastEditor'        => $author_summary( (int) $rec_post->post_author ),
						'createdAt'         => (string) $rec_post->post_date_gmt,
						'modifiedAt'        => (string) $rec_post->post_modified_gmt,
						'revision'          => 1,
					);
				$rec['title']   = wp_mem_workspace_export_canonical_title( $rec_post, 'Untitled' );
				$rec_visibility = wp_mem_workspace_export_object_visibility( (string) $rec_post->post_status, '' !== (string) $rec_post->post_password, 'wp_mem_record' );

				// Augment resolved relations with target archive paths and collect manifest relations.
				$augmented_relations = array();
				foreach ( (array) ( $rec['resolvedRelations'] ?? array() ) as $fid => $targets ) {
					$target_db_id = (int) ( $schema_by_id[ $fid ]['targetDb'] ?? 0 );
					$aug_list     = array();
					foreach ( (array) $targets as $t ) {
						$tid        = (int) ( $t['id'] ?? 0 );
						$tpath_md   = $record_paths[ $tid ]['markdown'] ?? null;
						$tpath_html = $record_paths[ $tid ]['html'] ?? null;
						$aug_list[] = array(
							'id'           => $tid,
							'title'        => (string) ( $t['title'] ?? 'Untitled' ),
							'targetDbId'   => $target_db_id,
							'markdownPath' => $tpath_md,
							'htmlPath'     => $tpath_html,
						);
						$db_relations_map[] = array(
							'sourceDatabaseId' => $db_id,
							'sourceRecordId'   => $rec_id,
							'fieldId'          => (string) $fid,
							'targetDatabaseId' => $target_db_id,
							'targetRecordId'   => $tid,
							'targetPath'       => $tpath_html,
						);
					}
					$augmented_relations[ $fid ] = $aug_list;
				}

				// Build human-readable properties summary for the record's offline Markdown & HTML pages.
				$prop_rows_html = '';
				$prop_lines_md  = array();
				foreach ( $schema as $def ) {
					$fid   = (string) $def['id'];
					$fname = (string) ( $def['name'] ?? $fid );
					$cell  = wp_mem_workspace_export_csv_cell(
						$def,
						$rec['fields'][ $fid ] ?? null,
						is_array( $rec['resolvedRelations'][ $fid ] ?? null ) ? $rec['resolvedRelations'][ $fid ] : array()
					);
					$display = is_bool( $cell ) ? ( $cell ? 'true' : 'false' ) : (string) $cell;
					if ( '' === $display ) {
						continue;
					}
					$prop_lines_md[] = '- **' . $fname . ':** ' . $display;
					$prop_rows_html .= '<tr><th>' . esc_html( $fname ) . '</th><td>' . esc_html( $display ) . '</td></tr>';
				}
				$meta_table_html = '' !== $prop_rows_html ? '<table class="wm-props"><tbody>' . $prop_rows_html . '</tbody></table>' : '';
				$meta_md_prefix  = ! empty( $prop_lines_md ) ? implode( "\n", $prop_lines_md ) : '';

				$render_doc( $rec_post, $rp['markdown'], $rp['html'], $meta_table_html, $meta_md_prefix );

				$formatted_records[] = $rec;
				$json_records[]      = array(
					'id'                => $rec_id,
					'dbId'              => $db_id,
					'title'             => (string) $rec['title'],
					'status'            => (string) $rec['postStatus'],
					'visibility'        => $rec_visibility,
					'fields'            => $rec['fields'],
					'resolvedRelations' => $augmented_relations,
					'creator'           => $rec['creator'],
					'lastEditor'        => $rec['lastEditor'],
					'createdAt'         => (string) $rec['createdAt'],
					'modifiedAt'        => (string) $rec['modifiedAt'],
					'revision'          => (int) $rec['revision'],
					'metadata'          => $safe_meta_for( $rec_id ),
					'paths'             => array(
						'markdown' => $rp['markdown'],
						'html'     => $rp['html'],
					),
				);
				++$total_record_count;
			}

			$db_schema_payload = array(
				'id'            => $db_id,
				'title'         => (string) $db_data['title'],
				'slug'          => (string) $db_data['slug'],
				'status'        => (string) $db_data['postStatus'],
				'visibility'    => $db_visibility,
				'description'   => (string) $db_data['description'],
				'titleColumn'   => $title_column,
				'schemaVersion' => (int) ( $db_data['schemaVersion'] ?? 1 ),
				'fields'        => $schema,
				'views'         => $db_data['views'] ?? array(),
				'defaultViewId' => (string) ( $db_data['defaultViewId'] ?? '' ),
				'presets'       => $db_data['presets'] ?? array(),
				'templates'     => $db_data['templates'] ?? array(),
				'author'        => $author_summary( (int) $db_post->post_author ),
				'createdAt'     => (string) $db_post->post_date_gmt,
				'modifiedAt'    => (string) $db_post->post_modified_gmt,
				'metadata'      => $safe_meta_for( $db_id ),
			);

			$csv_content = wp_mem_workspace_export_build_database_csv( $title_column, $schema, $formatted_records );

			$add_string_entry( $dp['schema'], wp_json_encode( $db_schema_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
			$add_string_entry( $dp['csv'], $csv_content );
			$add_string_entry( $dp['records'], wp_json_encode( $json_records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );

			$manifest_dbs[] = array(
				'id'          => $db_id,
				'title'       => (string) $db_data['title'],
				'slug'        => (string) $db_data['slug'],
				'status'      => (string) $db_data['postStatus'],
				'visibility'  => $db_visibility,
				'recordCount' => count( $json_records ),
				'viewCount'   => count( (array) ( $db_data['views'] ?? array() ) ),
				'fieldCount'  => count( $schema ),
				'paths'       => array(
					'schema'  => $dp['schema'],
					'csv'     => $dp['csv'],
					'records' => $dp['records'],
				),
			);
		}

		// 9. Build manifest.json and index.html.
		$manifest_atts  = array();
		$att_rel_map    = array();
		foreach ( $exported_atts as $att ) {
			$public_att = $att;
			unset( $public_att['_realPath'] );
			$manifest_atts[] = $public_att;
			$att_rel_map[]   = array(
				'attachmentId' => $att['id'],
				'archivePath'  => $att['archivePath'],
				'referencedBy' => $att['referencedBy'],
			);
		}

		$complete    = empty( $missing_files ) && empty( $limits_reached );
		$status_str  = $complete ? 'complete' : 'incomplete';
		$generated_at = gmdate( 'c' );
		$site_name    = html_entity_decode( (string) get_bloginfo( 'name', 'display' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$site_slug    = wp_mem_workspace_export_sanitize_segment( '' !== trim( $site_name ) ? $site_name : 'workspace', 'workspace', 40 );
		$filename     = 'workspace-export-' . $site_slug . '-' . gmdate( 'Ymd-His' ) . ( $complete ? '' : '-incomplete' ) . '.zip';

		$counts = array(
			'pages'        => count( $manifest_pages ),
			'posts'        => count( $manifest_posts ),
			'databases'    => count( $manifest_dbs ),
			'records'      => $total_record_count,
			'attachments'  => count( $manifest_atts ),
			'missingFiles' => count( $missing_files ),
			'excluded'     => $excluded_counts,
		);

		$limits = array(
			'maxArchiveBytes' => $max_archive_bytes,
			'maxFileBytes'    => $max_file_bytes,
			'maxObjects'      => $max_objects,
			'archiveBytes'    => $packed_bytes,
			'reached'         => $limits_reached,
			'truncated'       => ! empty( $limits_reached ),
		);

		$manifest = array(
			'format'        => WP_MEM_WORKSPACE_EXPORT_FORMAT,
			'schemaVersion' => WP_MEM_WORKSPACE_EXPORT_SCHEMA_VERSION,
			'formatNotice'  => 'Portable offline workspace export created by wp-mem for reading outside WordPress. Distinct from Notion ZIP archives and wp-mem recoverable snapshots (#360).',
			'pluginVersion' => wp_mem_version(),
			'generatedAt'   => $generated_at,
			'complete'      => $complete,
			'status'        => $status_str,
			'workspace'     => array(
				'siteName'   => $site_name,
				'siteId'     => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
				'exportedBy' => $author_summary( get_current_user_id() ),
			),
			'options'       => array(
				'includeDrafts'  => $options['includeDrafts'],
				'includePrivate' => $options['includePrivate'],
			),
			'counts'        => $counts,
			'pages'         => $manifest_pages,
			'posts'         => $manifest_posts,
			'databases'     => $manifest_dbs,
			'attachments'   => $manifest_atts,
			'relationships' => array(
				'pageHierarchy'        => $page_hierarchy_rel,
				'pageLinks'            => $page_links_map,
				'databaseRelations'    => $db_relations_map,
				'attachmentReferences' => $att_rel_map,
			),
			'missingFiles'  => $missing_files,
			'warnings'      => $warnings,
			'limits'        => $limits,
		);

		// Always write manifest.json and index.html even when content hit a size cap so the
		// archive explicitly reports its own incompleteness!
		$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		if ( ! $zip->addFromString( 'manifest.json', $manifest_json ) ) {
			throw new RuntimeException( 'Failed to write manifest.json.' );
		}
		if ( ! $zip->addFromString( 'index.html', wp_mem_workspace_export_build_index_html( $manifest ) ) ) {
			throw new RuntimeException( 'Failed to write index.html.' );
		}

		/**
		 * Fires immediately before closing and finalizing the temporary workspace export archive.
		 * Allows verification of cleanup after interrupted generation.
		 *
		 * @param string               $working_path Temporary .zip.part file path.
		 * @param array<string, mixed> $manifest     Prepared manifest data.
		 */
		do_action( 'wp_mem_workspace_export_before_finalize', $working_path, $manifest );

		if ( ! $zip->close() ) {
			throw new RuntimeException( 'Failed to finalize ZIP archive.' );
		}

		if ( ! is_file( $working_path ) || 0 === (int) filesize( $working_path ) ) {
			throw new RuntimeException( 'Generated ZIP archive is empty.' );
		}

		$zip_size   = (int) filesize( $working_path );
		$zip_sha256 = (string) hash_file( 'sha256', $working_path );

		$expires_unix = time() + $ttl;
		$expires_iso  = gmdate( 'c', $expires_unix );

		$result = array(
			'exportId'    => $export_id,
			'format'      => WP_MEM_WORKSPACE_EXPORT_FORMAT,
			'filename'    => $filename,
			'mimeType'    => 'application/zip',
			'sizeBytes'   => $zip_size,
			'sha256'      => $zip_sha256,
			'complete'    => $complete,
			'status'      => $status_str,
			'generatedAt' => $generated_at,
			'expiresAt'   => $expires_iso,
			'counts'      => $counts,
			'missingFiles' => $missing_files,
			'warnings'    => $warnings,
			'limits'      => $limits,
			'manifest'    => $manifest,
		);

		if ( $options['includeArchiveBase64'] ) {
			if ( $zip_size <= $inline_max_bytes ) {
				$bytes = file_get_contents( $working_path );
				if ( false === $bytes ) {
					throw new RuntimeException( 'Could not read generated ZIP archive bytes.' );
				}
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes generated ZIP archive bytes for JSON-safe inline REST/MCP transfer.
				$result['archiveBase64'] = base64_encode( $bytes );
			} else {
				$result['archiveOmittedReason'] = sprintf(
					'Archive size (%d bytes) exceeds the inline transfer limit (%d bytes). Retrieve the archive via the authenticated download endpoint.',
					$zip_size,
					$inline_max_bytes
				);
			}
		}

		if ( $options['ephemeral'] ) {
			@unlink( $working_path );
			wp_mem_workspace_export_untrack_temp( $working_path );
			return $result;
		}

		// Atomically promote working file -> final protected file (0600) and write sidecar (0600).
		if ( ! rename( $working_path, $final_path ) ) {
			throw new RuntimeException( 'Could not finalize temporary export archive.' );
		}
		@chmod( $final_path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
		wp_mem_workspace_export_untrack_temp( $working_path );

		$sidecar = $result;
		unset( $sidecar['archiveBase64'] );
		$sidecar['ownerUserId']   = get_current_user_id();
		$sidecar['expiresAtUnix'] = $expires_unix;

		$written = file_put_contents( $meta_path, wp_json_encode( $sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		if ( false === $written ) {
			wp_mem_workspace_export_delete_files( $export_id, $options['tempBaseDir'] );
			throw new RuntimeException( 'Could not store export metadata.' );
		}
		@chmod( $meta_path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.

		return $result;
	} catch ( Throwable $e ) {
		if ( $zip instanceof ZipArchive ) {
			@$zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort ZIP handle cleanup during error recovery when archive may already be closed.
		}
		if ( is_file( $working_path ) && ! is_link( $working_path ) ) {
			@unlink( $working_path );
		}
		wp_mem_workspace_export_untrack_temp( $working_path );
		wp_mem_workspace_export_delete_files( $export_id, $options['tempBaseDir'] );

		return new WP_Error(
			'wp_mem_export_failed',
			__( 'Workspace export could not be completed. Temporary files have been cleaned up.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}
}

// =========================================================================
// REST Handlers
// =========================================================================

/**
 * REST handler: POST /wp-mem/v1/workspace-export
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_workspace_export_rest_create( WP_REST_Request $request ) {
	$result = wp_mem_workspace_export_generate(
		array(
			'includeDrafts'        => (bool) $request->get_param( 'includeDrafts' ),
			'includePrivate'       => (bool) $request->get_param( 'includePrivate' ),
			'includeArchiveBase64' => (bool) $request->get_param( 'includeArchiveBase64' ),
		)
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response( $result );
}

/**
 * REST handler: GET /wp-mem/v1/workspace-export/<id>
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_workspace_export_rest_get( WP_REST_Request $request ) {
	$export_id = (string) $request->get_param( 'id' );
	$staged    = wp_mem_workspace_export_load_staged( $export_id );
	if ( is_wp_error( $staged ) ) {
		return $staged;
	}

	$zip_path = (string) $staged['_zipPath'];
	$response = $staged;
	unset( $response['_zipPath'], $response['ownerUserId'], $response['expiresAtUnix'] );

	if ( (bool) $request->get_param( 'includeArchiveBase64' ) ) {
		$inline_max = max( 1024, (int) apply_filters( 'wp_mem_workspace_export_mcp_inline_max_bytes', WP_MEM_WORKSPACE_EXPORT_MCP_INLINE_MAX_BYTES ) );
		$size       = (int) filesize( $zip_path );
		if ( $size <= $inline_max ) {
			$bytes = file_get_contents( $zip_path );
			if ( false === $bytes ) {
				return new WP_Error( 'wp_mem_export_read_failed', __( 'Could not read export archive.', 'wp-mem' ), array( 'status' => 500 ) );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes staged ZIP archive bytes for JSON-safe inline REST/MCP transfer.
			$response['archiveBase64'] = base64_encode( $bytes );
		} else {
			$response['archiveOmittedReason'] = sprintf(
				'Archive size (%d bytes) exceeds the inline transfer limit (%d bytes). Retrieve the archive via the authenticated download endpoint.',
				$size,
				$inline_max
			);
		}
	}

	return rest_ensure_response( $response );
}

/**
 * REST handler: DELETE /wp-mem/v1/workspace-export/<id>
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_workspace_export_rest_delete( WP_REST_Request $request ) {
	$export_id = (string) $request->get_param( 'id' );
	$staged    = wp_mem_workspace_export_load_staged( $export_id );
	if ( is_wp_error( $staged ) ) {
		$code = $staged->get_error_code();
		if ( 'wp_mem_export_not_found' === $code || 'wp_mem_export_temp_public' === $code ) {
			$legacy_deleted = wp_mem_workspace_export_delete_legacy_owned( $export_id );
			if ( is_wp_error( $legacy_deleted ) ) {
				return $legacy_deleted;
			}
			if ( $legacy_deleted ) {
				return rest_ensure_response(
					array(
						'exportId' => $export_id,
						'deleted'  => true,
					)
				);
			}
			if ( 'wp_mem_export_not_found' === $code ) {
				// Idempotent DELETE: if already absent (and not owned by another user), report deleted=false cleanly.
				return rest_ensure_response(
					array(
						'exportId' => $export_id,
						'deleted'  => false,
					)
				);
			}
		}
		return $staged;
	}

	$deleted = wp_mem_workspace_export_delete_files( $export_id );
	return rest_ensure_response(
		array(
			'exportId' => $export_id,
			'deleted'  => $deleted,
		)
	);
}

/**
 * REST handler: GET /wp-mem/v1/workspace-export/<id>/download
 *
 * Streams raw ZIP bytes via rest_pre_serve_request when served over HTTP without leaking
 * filesystem paths in any REST payload.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_workspace_export_rest_download( WP_REST_Request $request ) {
	$export_id = (string) $request->get_param( 'id' );
	$staged    = wp_mem_workspace_export_load_staged( $export_id );
	if ( is_wp_error( $staged ) ) {
		return $staged;
	}

	$filename = preg_replace( '/[^a-zA-Z0-9._-]/', '-', (string) $staged['filename'] );
	$consume  = $request->has_param( 'consume' ) ? (bool) $request->get_param( 'consume' ) : true;

	$GLOBALS['wp_mem_workspace_export_pending_download'] = array(
		'exportId' => $export_id,
		'zipPath'  => (string) $staged['_zipPath'],
		'filename' => $filename ?: 'workspace-export.zip',
		'consume'  => $consume,
	);

	$response = new WP_REST_Response(
		array(
			'exportId' => $export_id,
			'filename' => $filename ?: 'workspace-export.zip',
			'mimeType' => 'application/zip',
			'sizeBytes' => (int) $staged['sizeBytes'],
			'complete' => ! empty( $staged['complete'] ),
		),
		200
	);
	$response->header( 'Content-Type', 'application/zip' );
	$response->header( 'Content-Disposition', 'attachment; filename="' . ( $filename ?: 'workspace-export.zip' ) . '"' );
	$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
	$response->header( 'X-Content-Type-Options', 'nosniff' );
	return $response;
}

/**
 * Stream raw ZIP bytes during HTTP REST serving and clean up temp files after download.
 *
 * @param bool             $served  Whether the request was already served.
 * @param WP_HTTP_Response $result  Result response.
 * @param WP_REST_Request  $request Request.
 * @param WP_REST_Server   $server  REST server.
 * @return bool
 */
function wp_mem_workspace_export_serve_binary( $served, $result, $request, $server ) {
	if ( $served || ! ( $request instanceof WP_REST_Request ) ) {
		return $served;
	}
	if ( ! preg_match( '#^/wp-mem/v1/workspace-export/exp_[a-f0-9]{32}/download$#', $request->get_route() ) ) {
		return $served;
	}
	if ( ! ( $result instanceof WP_HTTP_Response ) || 200 !== $result->get_status() ) {
		unset( $GLOBALS['wp_mem_workspace_export_pending_download'] );
		return $served;
	}

	$pending = $GLOBALS['wp_mem_workspace_export_pending_download'] ?? null;
	unset( $GLOBALS['wp_mem_workspace_export_pending_download'] );
	if ( ! is_array( $pending ) || empty( $pending['zipPath'] ) || ! is_file( $pending['zipPath'] ) ) {
		return $served;
	}

	$zip_path  = (string) $pending['zipPath'];
	$export_id = (string) $pending['exportId'];
	$consume   = ! empty( $pending['consume'] );

	try {
		$size = filesize( $zip_path );
		if ( false !== $size && ! headers_sent() ) {
			header( 'Content-Length: ' . (int) $size );
		}
		readfile( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams staged local ZIP archive directly to HTTP response without buffering in PHP memory.
	} finally {
		if ( $consume ) {
			wp_mem_workspace_export_delete_files( $export_id );
		}
	}

	return true;
}
