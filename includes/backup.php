<?php
/**
 * Recoverable workspace snapshots and validated operator restore.
 *
 * Separate from portable owner exports. Produces versioned,
 * integrity-checked private archives built on WordPress content, metadata,
 * comment and media APIs, with pre-write validation, impact previews,
 * explicit confirmation, reference remapping and conservative identity handling.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/shared.php';

if ( ! defined( 'WP_MEM_BACKUP_FORMAT' ) ) {
	define( 'WP_MEM_BACKUP_FORMAT', 'wp-mem-workspace-snapshot' );
}
if ( ! defined( 'WP_MEM_BACKUP_USER_FIELDS' ) ) {
	define( 'WP_MEM_BACKUP_USER_FIELDS', array( 'id', 'login', 'email', 'displayName', 'roles' ) );
}
if ( ! defined( 'WP_MEM_BACKUP_SCHEMA_VERSION' ) ) {
	define( 'WP_MEM_BACKUP_SCHEMA_VERSION', 1 );
}
if ( ! defined( 'WP_MEM_BACKUP_MAX_ZIP_BYTES' ) ) {
	define( 'WP_MEM_BACKUP_MAX_ZIP_BYTES', 25 * 1024 * 1024 ); // 25 MB compressed.
}
if ( ! defined( 'WP_MEM_BACKUP_MAX_UNCOMPRESSED' ) ) {
	define( 'WP_MEM_BACKUP_MAX_UNCOMPRESSED', 100 * 1024 * 1024 ); // 100 MB total uncompressed.
}
if ( ! defined( 'WP_MEM_BACKUP_MAX_ENTRY_BYTES' ) ) {
	define( 'WP_MEM_BACKUP_MAX_ENTRY_BYTES', 15 * 1024 * 1024 ); // 15 MB single entry.
}
if ( ! defined( 'WP_MEM_BACKUP_MAX_ENTRIES' ) ) {
	define( 'WP_MEM_BACKUP_MAX_ENTRIES', 1000 );
}
if ( ! defined( 'WP_MEM_BACKUP_MAX_STORED' ) ) {
	define( 'WP_MEM_BACKUP_MAX_STORED', 5 );
}
if ( ! defined( 'WP_MEM_BACKUP_CONFIRM_TTL' ) ) {
	define( 'WP_MEM_BACKUP_CONFIRM_TTL', 15 * 60 ); // 15 minutes.
}
if ( ! defined( 'WP_MEM_BACKUP_SNAPSHOTS_OPTION' ) ) {
	define( 'WP_MEM_BACKUP_SNAPSHOTS_OPTION', 'wp_mem_backup_snapshots' );
}
if ( ! defined( 'WP_MEM_BACKUP_LAST_RESTORE_OPTION' ) ) {
	define( 'WP_MEM_BACKUP_LAST_RESTORE_OPTION', 'wp_mem_backup_last_restore' );
}

/**
 * Required data files inside a version 1 snapshot archive.
 *
 * @return string[]
 */
function wp_mem_backup_required_data_entries(): array {
	return array(
		'data/users.json',
		'data/documents.json',
		'data/databases.json',
		'data/records.json',
		'data/attachments.json',
		'data/comments.json',
		'data/access.json',
		'data/settings.json',
	);
}

/**
 * Return effective backup/restore size and count bounds.
 *
 * @return array{maxZipBytes:int,maxUncompressedBytes:int,maxEntryBytes:int,maxEntries:int}
 */
function wp_mem_backup_limits(): array {
	$limits = array(
		'maxZipBytes'          => (int) WP_MEM_BACKUP_MAX_ZIP_BYTES,
		'maxUncompressedBytes' => (int) WP_MEM_BACKUP_MAX_UNCOMPRESSED,
		'maxEntryBytes'        => (int) WP_MEM_BACKUP_MAX_ENTRY_BYTES,
		'maxEntries'           => (int) WP_MEM_BACKUP_MAX_ENTRIES,
	);
	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'wp_mem_backup_limits', $limits );
		if ( is_array( $filtered ) ) {
			foreach ( $limits as $key => $default ) {
				if ( isset( $filtered[ $key ] ) && is_numeric( $filtered[ $key ] ) && (int) $filtered[ $key ] > 0 ) {
					$limits[ $key ] = (int) $filtered[ $key ];
				}
			}
		}
	}
	return $limits;
}

/**
 * Describe snapshot scope, explicit exclusions and host-level prerequisites.
 *
 * @return array{included:string[],excluded:string[],hostPrerequisites:string[]}
 */
function wp_mem_backup_scope_descriptor(): array {
	return array(
		'included'          => array(
			'pages_and_posts',
			'hierarchy',
			'databases_schema_views_presets_templates',
			'database_and_record_metadata',
			'database_records_and_relations',
			'media_attachments_and_bytes',
			'comments_and_discussions',
			'access_rules_and_page_grants',
			'database_and_record_grants',
			'workspace_settings',
		),
		'excluded'          => array(
			'authentication_secrets',
			'user_passwords_and_sessions',
			'application_passwords',
			'post_passwords',
			'share_link_and_invite_tokens',
			'wp_config_and_salts',
			'plugins_themes_and_core_files',
			'wordpress_user_accounts',
		),
		'hostPrerequisites' => array(
			'Provision or restore WordPress core, wp-mem plugin files, wp-config.php, salts and web server configuration at the host level.',
			'Ensure matching WordPress user accounts exist before restoring if you want original authors, page grants and person fields automatically linked.',
			'Re-issue share links and pending email invitations after restore; opaque share/invite tokens are excluded as authentication secrets.',
			'Keep a host-level SQL and filesystem backup before running a restore against a populated site.',
		),
	);
}

/**
 * Determine whether a metadata or option key looks like an authentication secret.
 *
 * @param string $key Meta key or option name.
 */
function wp_mem_backup_is_secret_key( string $key ): bool {
	$lower = strtolower( trim( $key ) );
	if ( '' === $lower ) {
		return true;
	}
	$explicit = array(
		'_wp_mem_sharing_links',
		'_wp_mem_sharing_invites',
		'_edit_lock',
		'_edit_last',
		'session_tokens',
		'application_passwords',
		'user_pass',
		'user_activation_key',
		'post_password',
	);
	if ( in_array( $lower, $explicit, true ) ) {
		return true;
	}
	return 1 === preg_match( '/(?:pass|password|secret|token|cookie|session|auth|nonce|api_?key|private_?key|salt|credential)/i', $lower );
}

/**
 * Compute a deterministic entries integrity digest from the sorted entries map.
 *
 * @param array<string,array{sha256:string,bytes:int}> $entries Entry checksum map.
 * @return string Lowercase hex SHA-256 digest.
 */
function wp_mem_backup_compute_entries_digest( array $entries ): string {
	ksort( $entries, SORT_STRING );
	$lines = array();
	foreach ( $entries as $path => $info ) {
		$bytes   = isset( $info['bytes'] ) ? (int) $info['bytes'] : -1;
		$sha256  = isset( $info['sha256'] ) ? strtolower( (string) $info['sha256'] ) : '';
		$lines[] = $path . ':' . $bytes . ':' . $sha256;
	}
	return hash( 'sha256', implode( "\n", $lines ) );
}

/**
 * Build the explicit confirmation phrase expected from the operator.
 *
 * @param string $entries_digest Archive entries digest.
 */
function wp_mem_backup_confirmation_phrase( string $entries_digest ): string {
	return 'RESTORE ' . strtoupper( substr( preg_replace( '/[^a-fA-F0-9]/', '', $entries_digest ), 0, 8 ) );
}

/**
 * Validate a snapshot ZIP entry path strictly against traversal, absolute paths and unexpected roots.
 *
 * @param string $raw_path Raw entry name from ZipArchive.
 * @return string|WP_Error Normalized relative path or WP_Error.
 */
function wp_mem_backup_validate_archive_path( string $raw_path ): string|WP_Error {
	if ( '' === $raw_path ) {
		return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains an empty entry path.', 400 );
	}
	if ( false !== strpos( $raw_path, "\0" ) || false !== strpos( $raw_path, '\\' ) ) {
		return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains forbidden path characters.', 400 );
	}
	if ( '/' === $raw_path[0] || 1 === preg_match( '/^[A-Za-z]:/', $raw_path ) ) {
		return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains an absolute path.', 400 );
	}
	$segments = explode( '/', $raw_path );
	foreach ( $segments as $segment ) {
		if ( '' === $segment || '.' === $segment || '..' === $segment ) {
			return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains a path traversal segment.', 400 );
		}
	}
	if ( count( $segments ) > 2 ) {
		return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains an unexpected nested path: ' . $raw_path, 400 );
	}
	$normalized = implode( '/', $segments );
	if ( 'manifest.json' === $normalized ) {
		return $normalized;
	}
	if ( 1 === preg_match( '/^data\/[a-z0-9_-]+\.json$/', $normalized ) ) {
		return $normalized;
	}
	if ( 1 === preg_match( '/^media\/[a-zA-Z0-9._-]+$/', $normalized ) ) {
		return $normalized;
	}
	return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains a disallowed entry path: ' . $normalized, 400 );
}

/**
 * Verify binary/text media bytes against an allowlist of safe workspace attachment types.
 *
 * Rejects executable or active-script extensions (PHP, HTML, JS, SVG, shell, etc.).
 *
 * @param string $filename Filename or archive path.
 * @param string $bytes    Raw file bytes.
 * @return string|null Validated MIME type, or null if disallowed or mismatched.
 */
function wp_mem_backup_verify_media_bytes( string $filename, string $bytes ): ?string {
	if ( '' === $bytes ) {
		return null;
	}
	$base = basename( $filename );
	$dot  = strrpos( $base, '.' );
	if ( false === $dot || $dot === strlen( $base ) - 1 ) {
		return null;
	}
	$ext = strtolower( substr( $base, $dot + 1 ) );

	// Reject multi-extension executable disguises such as file.php.png? Only final ext matters in WP,
	// but forbid any embedded .php/.phtml/.phar segment as defense in depth.
	if ( 1 === preg_match( '/\.(?:php[0-9]?|phtml|phar|shtml|cgi|pl|py|sh|exe|bat|cmd|js|mjs|html|htm|svg)\b/i', $base ) ) {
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
		case 'wav':
			return ( strlen( $bytes ) >= 12 && 'RIFF' === substr( $bytes, 0, 4 ) && 'WAVE' === substr( $bytes, 8, 4 ) ) ? 'audio/wav' : null;
		case 'webm':
			return ( 0 === strncmp( $bytes, "\x1A\x45\xDF\xA3", 4 ) ) ? 'video/webm' : null;
		case 'mp4':
			return ( strlen( $bytes ) >= 12 && 'ftyp' === substr( $bytes, 4, 4 ) ) ? 'video/mp4' : null;
		case 'm4a':
			return ( strlen( $bytes ) >= 12 && 'ftyp' === substr( $bytes, 4, 4 ) ) ? 'audio/mp4' : null;
		case 'ogg':
		case 'ogv':
			return ( 0 === strncmp( $bytes, 'OggS', 4 ) ) ? ( 'ogv' === $ext ? 'video/ogg' : 'audio/ogg' ) : null;
		case 'mp3':
			$is_id3   = 0 === strncmp( $bytes, 'ID3', 3 );
			$is_frame = strlen( $bytes ) >= 2 && "\xFF" === $bytes[0] && ( ( ord( $bytes[1] ) & 0xE0 ) === 0xE0 );
			return ( $is_id3 || $is_frame ) ? 'audio/mpeg' : null;
		case 'txt':
		case 'csv':
			if ( false !== strpos( $bytes, "\0" ) ) {
				return null;
			}
			if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $bytes, 'UTF-8' ) ) {
				return null;
			}
			return 'csv' === $ext ? 'text/csv' : 'text/plain';
		default:
			return null;
	}
}

/**
 * Create a WP_Error or an array error representation when running outside WordPress.
 *
 * @param string $code    Machine-readable error code.
 * @param string $message Human-readable error message.
 * @param int    $status  HTTP status code.
 * @param array  $extra   Optional extra error details.
 */
function wp_mem_backup_error( string $code, string $message, int $status = 400, array $extra = array() ): WP_Error|array {
	$data = array_merge( array( 'status' => $status ), $extra );
	if ( class_exists( 'WP_Error' ) ) {
		return new WP_Error( $code, $message, $data );
	}
	return array(
		'error'   => true,
		'code'    => $code,
		'message' => $message,
		'data'    => $data,
	);
}

/**
 * Check if a value is an error from wp_mem_backup_error().
 *
 * @param mixed $value Candidate value.
 */
function wp_mem_backup_is_error( mixed $value ): bool {
	if ( function_exists( 'is_wp_error' ) && is_wp_error( $value ) ) {
		return true;
	}
	return is_array( $value ) && ! empty( $value['error'] ) && isset( $value['code'] );
}

/**
 * Normalize duplicate handling mode.
 *
 * @param mixed $raw Raw mode.
 */
function wp_mem_backup_normalize_duplicate_handling( mixed $raw ): string|WP_Error {
	if ( null === $raw || '' === $raw ) {
		return 'skip';
	}
	$mode = strtolower( trim( (string) $raw ) );
	if ( ! in_array( $mode, array( 'skip', 'update', 'duplicate' ), true ) ) {
		return wp_mem_backup_error(
			'wp_mem_invalid_duplicate_handling',
			'Duplicate handling must be one of: skip, update, duplicate.',
			400
		);
	}
	return $mode;
}


function wp_mem_backup_can_manage(): bool {
	if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'current_user_can' ) ) {
		return false;
	}
	return is_user_logged_in() && current_user_can( 'manage_options' );
}

/**
 * Permission callback for REST backup endpoints.
 *
 * Returns 401 for anonymous callers and 403 for non-administrators.
 *
 * @return true|WP_Error
 */
function wp_mem_backup_rest_permission(): bool|WP_Error {
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
		return wp_mem_backup_error(
			'wp_mem_backup_unauthorized',
			'Sign in as a workspace administrator to manage backups.',
			401
		);
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return wp_mem_backup_error(
			'wp_mem_backup_forbidden',
			'Only workspace administrators can create, validate or restore workspace snapshots.',
			403
		);
	}
	return true;
}

/**
 * Determine whether a filesystem path resides outside the public WordPress ABSPATH.
 *
 * @param string $path Directory or file path.
 */
function wp_mem_backup_is_outside_webroot( string $path ): bool {
	return wp_mem_is_outside_webroot( $path );
}

/**
 * Resolve the private, site-scoped storage directory for snapshot archives.
 *
 * Always prefers a directory outside ABSPATH so snapshots are never exposed
 * as static web files. Applies restrictive permissions and defense-in-depth guards.
 *
 * @return array{dir:string,outsideWebroot:bool}|WP_Error
 */
function wp_mem_backup_storage_dir(): array|WP_Error {
	$site_parts = array(
		defined( 'ABSPATH' ) ? ABSPATH : '',
		defined( 'DB_NAME' ) ? DB_NAME : '',
		defined( 'DB_PATH' ) ? DB_PATH : '',
		function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '1',
	);
	if ( function_exists( 'wp_upload_dir' ) ) {
		$uploads      = wp_upload_dir();
		$site_parts[] = (string) ( $uploads['basedir'] ?? '' );
	}
	$site_hash = substr( hash( 'sha256', implode( '|', $site_parts ) ), 0, 20 );

	$candidate = '';
	if ( defined( 'WP_MEM_BACKUP_DIR' ) && is_string( WP_MEM_BACKUP_DIR ) && '' !== trim( WP_MEM_BACKUP_DIR ) ) {
		$candidate = rtrim( WP_MEM_BACKUP_DIR, '/\\' );
	} elseif ( defined( 'DB_PATH' ) && is_string( DB_PATH ) && '' !== DB_PATH && wp_mem_backup_is_outside_webroot( dirname( DB_PATH ) ) ) {
		// Disposable SQLite state directory sits cleanly outside ABSPATH and is removed on teardown.
		$candidate = rtrim( dirname( DB_PATH ), '/\\' ) . '/wp-mem-backups';
	} else {
		$tmp_base  = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		$candidate = rtrim( $tmp_base, '/\\' ) . '/wp-mem-backups-' . $site_hash;
	}

	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'wp_mem_backup_storage_dir', $candidate );
		if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
			$candidate = rtrim( $filtered, '/\\' );
		}
	}

	if ( ! is_dir( $candidate ) ) {
		$created = function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $candidate ) : @mkdir( $candidate, 0700, true );
		if ( ! $created && ! is_dir( $candidate ) ) {
			return wp_mem_backup_error(
				'wp_mem_backup_storage_unavailable',
				'Could not create the private backup storage directory.',
				500
			);
		}
		@chmod( $candidate, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
	}

	if ( ! is_writable( $candidate ) ) {
		return wp_mem_backup_error(
			'wp_mem_backup_storage_unwritable',
			'The private backup storage directory is not writable.',
			500
		);
	}

	$outside = wp_mem_backup_is_outside_webroot( $candidate );
	if ( ! $outside ) {
		// Refuse to store private backups inside the public webroot unless explicitly forced via constant.
		if ( ! defined( 'WP_MEM_BACKUP_ALLOW_IN_WEBROOT' ) || ! WP_MEM_BACKUP_ALLOW_IN_WEBROOT ) {
			return wp_mem_backup_error(
				'wp_mem_backup_storage_public',
				'Refusing to write private workspace snapshots inside the web-accessible WordPress root.',
				500
			);
		}
		@file_put_contents( $candidate . '/.htaccess', "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort defense-in-depth webroot deny marker file.
		@file_put_contents( $candidate . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort defense-in-depth directory listing guard file.
		@file_put_contents( $candidate . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort defense-in-depth IIS deny marker file.
	}

	return array(
		'dir'            => $candidate,
		'outsideWebroot' => $outside,
	);
}

/**
 * Validate a snapshot ID token format strictly.
 *
 * @param string $snapshot_id Snapshot identifier.
 */
function wp_mem_backup_is_valid_snapshot_id( string $snapshot_id ): bool {
	return 1 === preg_match( '/^snap_[a-zA-Z0-9_-]{8,64}$/', $snapshot_id );
}


function wp_mem_backup_snapshot_path( string $snapshot_id ): string|WP_Error {
	if ( ! wp_mem_backup_is_valid_snapshot_id( $snapshot_id ) ) {
		return wp_mem_backup_error( 'wp_mem_invalid_snapshot_id', 'Invalid snapshot identifier.', 400 );
	}
	$storage = wp_mem_backup_storage_dir();
	if ( wp_mem_backup_is_error( $storage ) ) {
		return $storage;
	}
	$path = $storage['dir'] . '/' . $snapshot_id . '.zip';
	return $path;
}

/**
 * Load stored snapshot metadata records from WordPress options.
 *
 * @return array<int,array<string,mixed>>
 */
function wp_mem_backup_list_stored_snapshots(): array {
	if ( ! function_exists( 'get_option' ) ) {
		return array();
	}
	$raw = get_option( WP_MEM_BACKUP_SNAPSHOTS_OPTION, array() );
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$storage = wp_mem_backup_storage_dir();
	$dir     = ! wp_mem_backup_is_error( $storage ) ? $storage['dir'] : '';

	$out = array();
	foreach ( $raw as $item ) {
		if ( ! is_array( $item ) || empty( $item['snapshotId'] ) || ! wp_mem_backup_is_valid_snapshot_id( (string) $item['snapshotId'] ) ) {
			continue;
		}
		$file      = '' !== $dir ? $dir . '/' . $item['snapshotId'] . '.zip' : '';
		$available = '' !== $file && is_file( $file ) && is_readable( $file );
		$out[]     = array(
			'snapshotId'    => (string) $item['snapshotId'],
			'filename'      => (string) ( $item['filename'] ?? ( $item['snapshotId'] . '.zip' ) ),
			'label'         => (string) ( $item['label'] ?? '' ),
			'createdAt'     => (string) ( $item['createdAt'] ?? '' ),
			'createdBy'     => (string) ( $item['createdBy'] ?? '' ),
			'bytes'         => (int) ( $item['bytes'] ?? 0 ),
			'sha256'        => (string) ( $item['sha256'] ?? '' ),
			'entriesDigest' => (string) ( $item['entriesDigest'] ?? '' ),
			'counts'        => is_array( $item['counts'] ?? null ) ? $item['counts'] : array(),
			'available'     => $available,
		);
	}
	return $out;
}

/**
 * Save snapshot metadata record and prune oldest stored archives beyond retention limit.
 *
 * @param array<string,mixed> $record Snapshot metadata.
 */
function wp_mem_backup_record_stored_snapshot( array $record ): void {
	if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
		return;
	}
	$existing = get_option( WP_MEM_BACKUP_SNAPSHOTS_OPTION, array() );
	if ( ! is_array( $existing ) ) {
		$existing = array();
	}
	array_unshift( $existing, $record );

	$max = max( 1, (int) WP_MEM_BACKUP_MAX_STORED );
	if ( count( $existing ) > $max ) {
		$evicted  = array_slice( $existing, $max );
		$existing = array_slice( $existing, 0, $max );
		foreach ( $evicted as $old ) {
			if ( ! empty( $old['snapshotId'] ) ) {
				$old_path = wp_mem_backup_snapshot_path( (string) $old['snapshotId'] );
				if ( is_string( $old_path ) && is_file( $old_path ) ) {
					@unlink( $old_path );
				}
			}
		}
	}
	update_option( WP_MEM_BACKUP_SNAPSHOTS_OPTION, array_values( $existing ), false );
}

/**
 * Delete a stored private snapshot archive and its metadata entry.
 *
 * @return array<string,mixed>|WP_Error
 */
function wp_mem_backup_delete_snapshot( string $snapshot_id ): array|WP_Error {
	if ( ! wp_mem_backup_is_valid_snapshot_id( $snapshot_id ) ) {
		return wp_mem_backup_error( 'wp_mem_invalid_snapshot_id', 'Invalid snapshot identifier.', 400 );
	}
	$existing = get_option( WP_MEM_BACKUP_SNAPSHOTS_OPTION, array() );
	if ( ! is_array( $existing ) ) {
		$existing = array();
	}
	$found     = false;
	$remaining = array();
	foreach ( $existing as $item ) {
		if ( is_array( $item ) && ( $item['snapshotId'] ?? '' ) === $snapshot_id ) {
			$found = true;
			continue;
		}
		$remaining[] = $item;
	}

	$path = wp_mem_backup_snapshot_path( $snapshot_id );
	$file_deleted = false;
	if ( is_string( $path ) && is_file( $path ) ) {
		$file_deleted = @unlink( $path );
		$found        = true;
	}

	if ( ! $found ) {
		return wp_mem_backup_error( 'wp_mem_snapshot_not_found', 'Workspace snapshot not found.', 404 );
	}

	update_option( WP_MEM_BACKUP_SNAPSHOTS_OPTION, array_values( $remaining ), false );
	return array(
		'deleted'     => true,
		'snapshotId'  => $snapshot_id,
		'fileRemoved' => $file_deleted,
	);
}

/**
 * Collect current workspace object counts for status and restore previews.
 *
 * @return array{pages:int,posts:int,databases:int,records:int,attachments:int,comments:int,grants:int}
 */
function wp_mem_backup_current_counts(): array {
	$statuses = array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' );
	$count_type = static function ( string $post_type ) use ( $statuses ): int {
		$posts = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => $statuses,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		return is_array( $posts ) ? count( $posts ) : 0;
	};

	$attachments = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);

	$object_ids = get_posts(
		array(
			'post_type'      => array( 'page', 'post', 'wp_mem_db', 'wp_mem_record' ),
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);
	$grant_count = 0;
	$now         = time();
	foreach ( $object_ids as $oid ) {
		$grants = get_post_meta( (int) $oid, '_wp_mem_sharing_grants', true );
		if ( ! is_array( $grants ) ) {
			continue;
		}
		foreach ( $grants as $grant ) {
			if ( ! is_array( $grant ) || ! empty( $grant['revoked_at'] ) ) {
				continue;
			}
			$expires_at = (int) ( $grant['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			$uid   = (int) ( $grant['user_id'] ?? $grant['userId'] ?? 0 );
			$level = (string) ( $grant['level'] ?? 'view' );
			if ( $uid > 0 && in_array( $level, array( 'view', 'comment', 'edit' ), true ) ) {
				++$grant_count;
			}
		}
	}

	$comments = get_comments(
		array(
			'post_type' => array( 'page', 'post', 'wp_mem_record' ),
			'status'    => 'all',
			'type'         => 'all',
			'type__not_in' => array( 'reaction' ),
			'count'     => true,
		)
	);

	return array(
		'pages'       => $count_type( 'page' ),
		'posts'       => $count_type( 'post' ),
		'databases'   => $count_type( 'wp_mem_db' ),
		'records'     => $count_type( 'wp_mem_record' ),
		'attachments' => is_array( $attachments ) ? count( $attachments ) : 0,
		'comments'    => (int) $comments,
		'grants'      => $grant_count,
	);
}

/**
 * Return current workspace backup status, scope, limits, stored snapshots and last restore report.
 *
 * @return array<string,mixed>
 */
function wp_mem_backup_get_status(): array {
	$storage      = wp_mem_backup_storage_dir();
	$last_restore = function_exists( 'get_option' ) ? get_option( WP_MEM_BACKUP_LAST_RESTORE_OPTION, null ) : null;
	if ( ! is_array( $last_restore ) ) {
		$last_restore = null;
	}
	return array(
		'format'           => WP_MEM_BACKUP_FORMAT,
		'schemaVersion'    => (int) WP_MEM_BACKUP_SCHEMA_VERSION,
		'pluginVersion'    => wp_mem_version(),
		'scope'            => wp_mem_backup_scope_descriptor(),
		'limits'           => wp_mem_backup_limits(),
		'currentCounts'    => wp_mem_backup_current_counts(),
		'snapshots'        => wp_mem_backup_list_stored_snapshots(),
		'lastRestore'      => $last_restore,
		'storageProtected' => ! wp_mem_backup_is_error( $storage ) && ! empty( $storage['outsideWebroot'] ),
	);
}

/**
 * Detect whether a string is a valid PHP serialized payload (including C:, E:,
 * S:, signed lengths and whitespace-padded forms) while avoiding false
 * positives on ordinary metadata prose such as "a:1:{draft}" or "O:2: draft; revised".
 *
 * Works both with and without WordPress bootstrapped.
 *
 * @param string $value Candidate string value.
 */
function wp_mem_backup_is_serialized_string( string $value ): bool {
	if ( '' === $value ) {
		return false;
	}
	$trimmed = trim( $value );
	if ( '' === $trimmed ) {
		return false;
	}
	if ( 'N;' === $trimmed ) {
		return true;
	}
	if ( strlen( $trimmed ) < 4 || ':' !== $trimmed[1] ) {
		return false;
	}
	switch ( $trimmed[0] ) {
		case 'b':
			return 1 === preg_match( '/^b:[01];$/', $trimmed );
		case 'i':
			return 1 === preg_match( '/^i:[+-]?\d+;$/', $trimmed );
		case 'd':
			return 1 === preg_match( '/^d:(?:[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?|INF|-INF|NAN);$/', $trimmed );
		case 's':
			if ( 1 !== preg_match( '/^s:(\d+):"(.*)";$/s', $trimmed, $m ) ) {
				return false;
			}
			return strlen( $m[2] ) === (int) $m[1];
		case 'S':
			return 1 === preg_match( '/^S:\d+:".*";$/s', $trimmed );
		case 'a':
			return 1 === preg_match( '/^a:(?:0:\{\}|[+-]?[1-9]\d*:\{(?:i:[+-]?\d+;|[sS]:\d+:").*\})$/s', $trimmed );
		case 'O':
		case 'C':
			return 1 === preg_match( '/^[OC]:[+-]?\d+:"[^"]+":[+-]?\d+:\{.*\}/s', $trimmed );
		case 'E':
			return 1 === preg_match( '/^E:[+-]?\d+:"[^"]+";$/', $trimmed );
		default:
			return false;
	}
}

/**
 * Recursively check whether a metadata value contains any PHP serialized string.
 *
 * @param mixed $value Candidate metadata value.
 */
function wp_mem_backup_contains_serialized_string( mixed $value ): bool {
	if ( is_string( $value ) ) {
		return wp_mem_backup_is_serialized_string( $value );
	}
	if ( is_array( $value ) ) {
		foreach ( $value as $item ) {
			if ( wp_mem_backup_contains_serialized_string( $item ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Determine whether a snapshot attachment's declared parent will restore as a
 * publicly readable document (explicitly published, non-internal page or post).
 *
 * Unattached Media Library items (parentId <= 0) return true so intentionally
 * public reuse stays public unless marked private. Non-public documents,
 * databases, records and unknown positive parent IDs fail closed (false).
 *
 * @param array<string,mixed> $att  Attachment entry from data/attachments.json.
 * @param array<string,mixed> $data Decoded snapshot payloads.
 */
function wp_mem_backup_attachment_parent_is_public( array $att, array $data ): bool {
	$parent_id = (int) ( $att['parentId'] ?? 0 );
	if ( $parent_id <= 0 ) {
		return true;
	}

	foreach ( array( 'databases', 'records' ) as $nonpublic_bucket ) {
		foreach ( (array) ( $data[ $nonpublic_bucket ] ?? array() ) as $item ) {
			if ( is_array( $item ) && (int) ( $item['id'] ?? 0 ) === $parent_id ) {
				return false;
			}
		}
	}

	$found_doc = false;
	foreach ( (array) ( $data['documents'] ?? array() ) as $doc ) {
		if ( ! is_array( $doc ) || (int) ( $doc['id'] ?? 0 ) !== $parent_id ) {
			continue;
		}
		$found_doc = true;
		$post_type = (string) ( $doc['postType'] ?? 'page' );
		$status    = (string) ( $doc['status'] ?? 'private' );
		$is_public = in_array( $post_type, array( 'page', 'post' ), true )
			&& 'publish' === $status
			&& ! empty( $doc['explicitPublic'] )
			&& true !== ( $doc['internal'] ?? false );
		if ( ! $is_public ) {
			return false;
		}
	}

	return $found_doc;
}

/**
 * Read-only check for whether protected private media storage is configured
 * and writable without creating or modifying any filesystem directories.
 *
 * Mirrors wp_mem_media_private_storage_status() resolution so snapshot
 * validation can warn before restore without mutating the filesystem.
 */
function wp_mem_backup_private_media_storage_is_protected(): bool {
	$candidate   = '';
	$is_wpcom    = function_exists( 'wp_mem_media_is_wpcom_host' ) && wp_mem_media_is_wpcom_host();
	$check_out   = static function ( string $path ): bool {
		if ( function_exists( 'wp_mem_media_is_outside_webroot' ) ) {
			return wp_mem_media_is_outside_webroot( $path );
		}
		return wp_mem_backup_is_outside_webroot( $path );
	};

	if ( defined( 'WP_MEM_PRIVATE_MEDIA_DIR' ) && is_string( WP_MEM_PRIVATE_MEDIA_DIR ) && '' !== trim( WP_MEM_PRIVATE_MEDIA_DIR ) ) {
		$candidate = rtrim( WP_MEM_PRIVATE_MEDIA_DIR, '/\\' );
	} elseif ( ! $is_wpcom && defined( 'DB_PATH' ) && is_string( DB_PATH ) && '' !== DB_PATH && $check_out( dirname( DB_PATH ) ) ) {
		$candidate = rtrim( dirname( DB_PATH ), '/\\' ) . '/wp-mem-private-media';
	}

	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'wp_mem_private_media_dir', $candidate );
		if ( false === $filtered || null === $filtered || '' === $filtered ) {
			$candidate = '';
		} elseif ( is_string( $filtered ) ) {
			$candidate = rtrim( $filtered, '/\\' );
		}
	}

	if ( '' === $candidate || false !== strpos( $candidate, "\0" ) || is_link( $candidate ) || ! $check_out( $candidate ) ) {
		return false;
	}
	if ( file_exists( $candidate ) ) {
		return is_dir( $candidate ) && is_writable( $candidate );
	}

	// Walk up to the nearest existing ancestor without creating the leaf directory.
	$ancestor = dirname( $candidate );
	while ( '/' !== $ancestor && ! is_link( $ancestor ) && ! file_exists( $ancestor ) ) {
		$parent = dirname( $ancestor );
		if ( $parent === $ancestor ) {
			break;
		}
		$ancestor = $parent;
	}
	return '.' !== $ancestor && ! is_link( $ancestor ) && is_dir( $ancestor ) && is_writable( $ancestor );
}

/**
 * Determine whether a snapshot attachment must be restored into protected
 * private storage rather than public uploads.
 *
 * Never trusts an empty/false isPrivate flag to downgrade attachments whose
 * parent object is non-public or whose original URL used protected delivery.
 *
 * @param array<string,mixed> $att  Attachment entry from data/attachments.json.
 * @param array<string,mixed> $data Decoded snapshot payloads.
 */
function wp_mem_backup_attachment_requires_private_storage( array $att, array $data ): bool {
	if ( ! empty( $att['isPrivate'] ) ) {
		return true;
	}
	$orig_url = (string) ( $att['originalUrl'] ?? '' );
	if ( '' !== $orig_url && false !== strpos( $orig_url, 'wp_mem_media=' ) ) {
		return true;
	}
	if ( ! wp_mem_backup_attachment_parent_is_public( $att, $data ) ) {
		if ( function_exists( 'wp_mem_media_uses_wpcom_uploads' ) && wp_mem_media_uses_wpcom_uploads() ) {
			return false;
		}
		return true;
	}
	return false;
}

/**
 * Collect safe non-secret post metadata for a workspace object (page, post, database or record).
 *
 * @param int|null $excluded_secret_count Optional counter incremented for each omitted secret-like meta key.
 * @return array<string,mixed>
 */
function wp_mem_backup_collect_safe_post_meta( int $post_id, ?int &$excluded_secret_count = null ): array {
	$all = get_post_meta( $post_id );
	if ( ! is_array( $all ) ) {
		return array();
	}
	// Keys managed explicitly by dedicated snapshot sections or internal transient state.
	$dedicated = array(
		'_wp_mem_explicit_public',
		'_wp_mem_audience',
		'_wp_mem_sharing_grants',
		'_wp_mem_sharing_links',
		'_wp_mem_sharing_invites',
		'_wp_mem_visibility',
		'_wp_mem_allowed_user_ids',
		'_wp_mem_resharing_policy',
		'_wp_mem_initial_access_policy',
		'_wp_mem_initial_access_applied',
		'_wp_mem_initial_access_private',
		'_wp_mem_db',
		'_wp_mem_fields',
		'_wp_mem_db_schema',
		'_wp_mem_db_schema_version',
		'_wp_mem_db_views',
		'_wp_mem_db_default_view',
		'_wp_mem_db_presets',
		'_wp_mem_db_templates',
		'_wp_mem_index_cursor',
		'_wp_mem_record_rev',
		'_wp_mem_last_editor',
		'_wp_mem_modified_at',
		'_wp_mem_outgoing_links',
		'_wp_mem_backlink_sources',
		'_wp_mem_collab_revision',
		'_wp_mem_live_acks',
		'_wp_mem_restore_source',
		'_wp_old_slug',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_image_alt',
		'_edit_lock',
		'_edit_last',
	);

	$safe = array();
	foreach ( $all as $key => $values ) {
		$key = (string) $key;
		if ( in_array( $key, $dedicated, true ) ) {
			continue;
		}
		if ( wp_mem_backup_is_secret_key( $key ) ) {
			if ( null !== $excluded_secret_count ) {
				++$excluded_secret_count;
			}
			continue;
		}
		if ( ! is_array( $values ) || empty( $values ) ) {
			continue;
		}
		$value = maybe_unserialize( $values[0] );
		if ( is_object( $value ) || wp_mem_backup_contains_serialized_string( $value ) ) {
			continue;
		}
		$safe[ $key ] = $value;
	}
	return $safe;
}

/**
 * Restore safe non-secret post metadata with conservative user and attachment remapping.
 *
 * @param int                 $new_id   Target post ID.
 * @param array<string,mixed> $meta     Metadata map from snapshot.
 * @param array<int,int>      $user_map Source user ID => target user ID map.
 * @param array<int,int>      $att_map  Source attachment ID => target attachment ID map.
 * @param int                 $operator Fallback operator user ID.
 */
function wp_mem_backup_restore_safe_post_meta( int $new_id, array $meta, array $user_map, array $att_map, int $operator ): void {
	static $disallowed = array(
		'_wp_mem_explicit_public',
		'_wp_mem_audience',
		'_wp_mem_sharing_grants',
		'_wp_mem_sharing_links',
		'_wp_mem_sharing_invites',
		'_wp_mem_visibility',
		'_wp_mem_allowed_user_ids',
		'_wp_mem_resharing_policy',
		'_wp_mem_initial_access_policy',
		'_wp_mem_initial_access_applied',
		'_wp_mem_initial_access_private',
		'_wp_mem_db',
		'_wp_mem_fields',
		'_wp_mem_db_schema',
		'_wp_mem_db_schema_version',
		'_wp_mem_db_views',
		'_wp_mem_db_default_view',
		'_wp_mem_db_presets',
		'_wp_mem_db_templates',
		'_wp_mem_index_cursor',
		'_wp_mem_restore_source',
		'_edit_lock',
		'_edit_last',
	);

	foreach ( $meta as $mkey => $mval ) {
		$mkey = (string) $mkey;
		if ( in_array( $mkey, $disallowed, true ) || wp_mem_backup_is_secret_key( $mkey ) ) {
			continue;
		}
		if ( is_object( $mval ) || wp_mem_backup_contains_serialized_string( $mval ) ) {
			continue;
		}
		if ( '_thumbnail_id' === $mkey ) {
			$old_thumb = is_numeric( $mval ) ? (int) $mval : 0;
			if ( $old_thumb > 0 && isset( $att_map[ $old_thumb ] ) ) {
				update_post_meta( $new_id, '_thumbnail_id', (int) $att_map[ $old_thumb ] );
			} else {
				delete_post_meta( $new_id, '_thumbnail_id' );
			}
			continue;
		}
		if ( in_array( $mkey, array( '_wp_mem_wiki_reviewed_by', '_wp_mem_wiki_verified_by' ), true ) && is_numeric( $mval ) ) {
			$mval = $user_map[ (int) $mval ] ?? $operator;
		} elseif ( '_wp_mem_wiki_sections' === $mkey ) {
			if ( class_exists( 'WP_Mem_Feature_38_Wiki' ) ) {
				$mval = WP_Mem_Feature_38_Wiki::sanitize_sections_meta( $mval );
			} elseif ( ! is_array( $mval ) ) {
				$mval = array();
			}
		} elseif ( '_wp_mem_wiki_home' === $mkey ) {
			$mval = ( true === $mval || 1 === $mval || '1' === (string) $mval || 'true' === strtolower( (string) $mval ) ) ? '1' : '';
			if ( '' === $mval ) {
				delete_post_meta( $new_id, '_wp_mem_wiki_home' );
				continue;
			}
		} elseif ( '_wp_mem_wiki_section_home' === $mkey ) {
			// Deferred until Pass 2 once $page_map contains all restored page IDs.
			continue;
		} elseif ( '_wp_mem_editorial_notes' === $mkey && is_array( $mval ) ) {
			foreach ( $mval as &$note ) {
				if ( is_array( $note ) && isset( $note['authorId'] ) ) {
					$note['authorId'] = $user_map[ (int) $note['authorId'] ] ?? $operator;
				}
			}
			unset( $note );
		} elseif ( '_wp_mem_title_column' === $mkey ) {
			$clean_col = sanitize_text_field( (string) $mval );
			if ( '' === $clean_col ) {
				continue;
			}
			$mval = $clean_col;
		}
		if ( is_object( $mval ) || wp_mem_backup_contains_serialized_string( $mval ) ) {
			continue;
		}
		update_post_meta( $new_id, $mkey, wp_slash( $mval ) );
	}
}

/**
 * Collect named access grants, visibility restrictions, resharing policy and
 * initial-access policy for any workspace object (page, post, database or record),
 * while recording excluded share-link/invite token counts as warnings.
 *
 * @param WP_Post              $post            Workspace object post.
 * @param int[]                $referenced_uids Accumulated referenced user IDs.
 * @param array<int,array>     $warnings        Snapshot creation warnings.
 * @param array<string,int>    $omitted         Omitted-state counters.
 * @param int                  $grant_count     Total active grants counter.
 * @return array<string,mixed>|null Access rule entry, or null when none present.
 */
function wp_mem_backup_collect_object_access( WP_Post $post, array &$referenced_uids, array &$warnings, array &$omitted, int &$grant_count ): ?array {
	$now        = time();
	$raw_grants = get_post_meta( $post->ID, '_wp_mem_sharing_grants', true );
	$grants     = array();
	if ( is_array( $raw_grants ) ) {
		foreach ( $raw_grants as $grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			if ( ! empty( $grant['revoked_at'] ) ) {
				continue;
			}
			$expires_at = (int) ( $grant['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			$uid   = (int) ( $grant['user_id'] ?? $grant['userId'] ?? 0 );
			$level = (string) ( $grant['level'] ?? 'view' );
			if ( $uid <= 0 || ! in_array( $level, array( 'view', 'comment', 'edit' ), true ) ) {
				continue;
			}
			$granted_by        = (int) ( $grant['granted_by'] ?? $grant['grantedBy'] ?? 0 );
			$referenced_uids[] = $uid;
			if ( $granted_by > 0 ) {
				$referenced_uids[] = $granted_by;
			}
			$grants[] = array(
				'id'        => (string) ( $grant['id'] ?? '' ),
				'userId'    => $uid,
				'level'     => $level,
				'source'    => sanitize_key( (string) ( $grant['source'] ?? 'direct' ) ),
				'grantedBy' => $granted_by,
				'grantedAt' => (int) ( $grant['granted_at'] ?? $now ),
				'expiresAt' => $expires_at,
			);
			++$grant_count;
		}
	}

	$visibility  = (string) get_post_meta( $post->ID, '_wp_mem_visibility', true );
	$allowed_raw = get_post_meta( $post->ID, '_wp_mem_allowed_user_ids', true );
	$allowed_ids = array();
	if ( is_array( $allowed_raw ) ) {
		foreach ( $allowed_raw as $aid ) {
			$aid = (int) $aid;
			if ( $aid > 0 ) {
				$allowed_ids[]     = $aid;
				$referenced_uids[] = $aid;
			}
		}
	}

	$resharing_policy = null;
	$raw_resharing    = get_post_meta( $post->ID, '_wp_mem_resharing_policy', true );
	if ( is_array( $raw_resharing ) ) {
		$mode      = sanitize_key( (string) ( $raw_resharing['mode'] ?? '' ) );
		$max_level = sanitize_key( (string) ( $raw_resharing['max_level'] ?? $raw_resharing['maxLevel'] ?? 'view' ) );
		if ( in_array( $mode, array( 'owner_only', 'editors', 'delegates' ), true ) ) {
			if ( ! in_array( $max_level, array( 'view', 'comment', 'edit' ), true ) ) {
				$max_level = 'view';
			}
			$delegates = array();
			if ( 'delegates' === $mode && is_array( $raw_resharing['delegates'] ?? null ) ) {
				foreach ( $raw_resharing['delegates'] as $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$duid = (int) ( $entry['user_id'] ?? $entry['userId'] ?? 0 );
					$dcap = sanitize_key( (string) ( $entry['max_level'] ?? $entry['maxLevel'] ?? '' ) );
					if ( $duid <= 0 || ! in_array( $dcap, array( 'view', 'comment', 'edit' ), true ) ) {
						continue;
					}
					$dgrantor          = (int) ( $entry['granted_by'] ?? $entry['grantedBy'] ?? 0 );
					$referenced_uids[] = $duid;
					if ( $dgrantor > 0 ) {
						$referenced_uids[] = $dgrantor;
					}
					$delegates[] = array(
						'userId'    => $duid,
						'maxLevel'  => $dcap,
						'grantedBy' => $dgrantor,
						'grantedAt' => (int) ( $entry['granted_at'] ?? $entry['grantedAt'] ?? 0 ),
					);
				}
			}
			$updated_by = (int) ( $raw_resharing['updated_by'] ?? $raw_resharing['updatedBy'] ?? 0 );
			if ( $updated_by > 0 ) {
				$referenced_uids[] = $updated_by;
			}
			$resharing_policy = array(
				'mode'      => $mode,
				'maxLevel'  => $max_level,
				'delegates' => $delegates,
				'updatedBy' => $updated_by,
				'updatedAt' => (int) ( $raw_resharing['updated_at'] ?? $raw_resharing['updatedAt'] ?? 0 ),
			);
		}
	}

	$initial_policy = null;
	$raw_initial    = get_post_meta( $post->ID, '_wp_mem_initial_access_policy', true );
	if ( is_array( $raw_initial ) ) {
		$audience = sanitize_key( (string) ( $raw_initial['audience'] ?? '' ) );
		if ( in_array( $audience, array( 'private', 'members', 'parent_collaborators' ), true ) ) {
			$default_level = sanitize_key( (string) ( $raw_initial['defaultLevel'] ?? 'match' ) );
			if ( ! in_array( $default_level, array( 'match', 'view', 'comment', 'edit' ), true ) ) {
				$default_level = 'match';
			}
			$policy_grants = array();
			if ( is_array( $raw_initial['grants'] ?? null ) ) {
				foreach ( $raw_initial['grants'] as $pg ) {
					if ( ! is_array( $pg ) ) {
						continue;
					}
					$puid   = (int) ( $pg['userId'] ?? $pg['user_id'] ?? 0 );
					$plevel = sanitize_key( (string) ( $pg['level'] ?? 'view' ) );
					if ( $puid <= 0 || ! in_array( $plevel, array( 'view', 'comment', 'edit' ), true ) ) {
						continue;
					}
					$referenced_uids[] = $puid;
					$policy_grants[]   = array(
						'userId' => $puid,
						'level'  => $plevel,
					);
				}
			}
			$p_updated_by = (int) ( $raw_initial['updatedBy'] ?? 0 );
			if ( $p_updated_by > 0 ) {
				$referenced_uids[] = $p_updated_by;
			}
			$initial_policy = array(
				'audience'     => $audience,
				'defaultLevel' => $default_level,
				'grants'       => $policy_grants,
				'updatedBy'    => $p_updated_by,
				'updatedAt'    => (string) ( $raw_initial['updatedAt'] ?? '' ),
			);
		}
	}

	$links_raw   = get_post_meta( $post->ID, '_wp_mem_sharing_links', true );
	$invites_raw = get_post_meta( $post->ID, '_wp_mem_sharing_invites', true );
	if ( is_array( $links_raw ) && ! empty( $links_raw ) ) {
		$omitted['shareLinks'] = (int) ( $omitted['shareLinks'] ?? 0 ) + count( $links_raw );
		$warnings[]            = array(
			'code'    => 'share_links_excluded',
			'postId'  => (int) $post->ID,
			'message' => sprintf( 'Excluded %d share link token(s) on "%s" (#%d); re-issue share links after restore.', count( $links_raw ), $post->post_title, $post->ID ),
		);
	}
	if ( is_array( $invites_raw ) && ! empty( $invites_raw ) ) {
		$omitted['shareInvites'] = (int) ( $omitted['shareInvites'] ?? 0 ) + count( $invites_raw );
		$warnings[]              = array(
			'code'    => 'share_invites_excluded',
			'postId'  => (int) $post->ID,
			'message' => sprintf( 'Excluded %d pending invitation token(s) on "%s" (#%d); re-send invitations after restore.', count( $invites_raw ), $post->post_title, $post->ID ),
		);
	}

	if ( empty( $grants ) && '' === $visibility && empty( $allowed_ids ) && null === $resharing_policy && null === $initial_policy ) {
		return null;
	}

	$entry = array(
		'postId'         => (int) $post->ID,
		'postType'       => (string) $post->post_type,
		'grants'         => $grants,
		'visibility'     => $visibility,
		'allowedUserIds' => $allowed_ids,
	);
	if ( null !== $resharing_policy ) {
		$entry['resharingPolicy'] = $resharing_policy;
	}
	if ( null !== $initial_policy ) {
		$entry['initialAccessPolicy'] = $initial_policy;
	}
	return $entry;
}

/**
 * Collect referenced user profiles without any authentication secrets.
 *
 * @param int[] $user_ids Referenced WordPress user IDs.
 * @return array<int,array{id:int,login:string,email:string,displayName:string,roles:string[]}>
 */
function wp_mem_backup_collect_users( array $user_ids ): array {
	$unique = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
	sort( $unique, SORT_NUMERIC );

	$users = array();
	foreach ( $unique as $uid ) {
		$user = get_userdata( $uid );
		if ( ! ( $user instanceof WP_User ) ) {
			continue;
		}
		$users[] = array_intersect_key(
			array(
				'id'          => (int) $user->ID,
				'login'       => (string) $user->user_login,
				'email'       => (string) $user->user_email,
				'displayName' => (string) $user->display_name,
				'roles'       => array_values( array_map( 'strval', (array) $user->roles ) ),
			),
			array_fill_keys( WP_MEM_BACKUP_USER_FIELDS, true )
		);
	}
	return $users;
}

/**
 * Build a versioned, integrity-checked recoverable workspace snapshot ZIP archive.
 *
 * @param array{label?:string,storePrivate?:bool,includeArchiveBase64?:bool} $options Creation options.
 * @return array<string,mixed>|WP_Error
 */
function wp_mem_backup_create_snapshot( array $options = array() ): array|WP_Error {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return wp_mem_backup_error( 'wp_mem_zip_unavailable', 'PHP ZipArchive extension is required to create workspace snapshots.', 501 );
	}
	$storage = wp_mem_backup_storage_dir();
	if ( wp_mem_backup_is_error( $storage ) ) {
		return $storage;
	}

	$store_private  = array_key_exists( 'storePrivate', $options ) ? (bool) $options['storePrivate'] : true;
	$include_base64 = ! empty( $options['includeArchiveBase64'] );
	$label          = isset( $options['label'] ) ? sanitize_text_field( (string) $options['label'] ) : '';
	if ( strlen( $label ) > 120 ) {
		$label = substr( $label, 0, 120 );
	}

	$limits          = wp_mem_backup_limits();
	$statuses        = array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' );
	$referenced_uids = array();
	$warnings        = array();
	$omitted         = array(
		'shareLinks'        => 0,
		'shareInvites'      => 0,
		'postPasswords'     => 0,
		'mediaFiles'        => 0,
		'secretMetaEntries' => 0,
	);
	$excluded_secrets = array(
		'user_pass',
		'user_activation_key',
		'session_tokens',
		'application_passwords',
		'post_password',
		'_wp_mem_sharing_links',
		'_wp_mem_sharing_invites',
		'wp_salts_and_keys',
	);

	$current_user = wp_get_current_user();
	if ( $current_user instanceof WP_User && $current_user->ID > 0 ) {
		$referenced_uids[] = (int) $current_user->ID;
	}

	// Pages and posts (with hierarchy and non-secret metadata).
	$doc_posts = get_posts(
		array(
			'post_type'      => array( 'page', 'post' ),
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$documents = array();
	$access_entries = array();
	$page_count = 0;
	$post_count = 0;
	$grant_count = 0;
	$all_post_ids = array();

	foreach ( $doc_posts as $post ) {
		if ( ! ( $post instanceof WP_Post ) ) {
			continue;
		}
		if ( (int) get_post_meta( $post->ID, '_wp_mem_db', true ) > 0 ) {
			// Legacy record stored as page — handled under records.
			continue;
		}
		$all_post_ids[]    = (int) $post->ID;
		$referenced_uids[] = (int) $post->post_author;
		if ( 'post' === $post->post_type ) {
			++$post_count;
		} else {
			++$page_count;
		}

		$explicit_public = '1' === (string) get_post_meta( $post->ID, '_wp_mem_explicit_public', true );
		$had_password    = '' !== (string) $post->post_password;
		$export_status   = (string) $post->post_status;
		if ( $had_password ) {
			if ( in_array( $export_status, array( 'publish', 'future' ), true ) ) {
				$export_status = 'private';
			}
			$explicit_public = false;
			++$omitted['postPasswords'];
			$warnings[]      = array(
				'code'    => 'post_password_excluded',
				'postId'  => (int) $post->ID,
				'message' => sprintf( 'Post password on "%s" (#%d) was excluded as a secret; status is preserved conservatively as private.', $post->post_title, $post->ID ),
			);
		}

		$editorial_notes = get_post_meta( $post->ID, '_wp_mem_editorial_notes', true );
		if ( is_array( $editorial_notes ) ) {
			foreach ( $editorial_notes as $note ) {
				if ( is_array( $note ) && ! empty( $note['authorId'] ) ) {
					$referenced_uids[] = (int) $note['authorId'];
				}
			}
		}

		foreach ( array( '_wp_mem_wiki_reviewed_by', '_wp_mem_wiki_verified_by' ) as $uid_meta_key ) {
			$ref_uid = (int) get_post_meta( $post->ID, $uid_meta_key, true );
			if ( $ref_uid > 0 ) {
				$referenced_uids[] = $ref_uid;
			}
		}

		$documents[] = array(
			'id'             => (int) $post->ID,
			'postType'       => (string) $post->post_type,
			'title'          => (string) $post->post_title,
			'slug'           => (string) $post->post_name,
			'content'        => (string) $post->post_content,
			'excerpt'        => (string) $post->post_excerpt,
			'status'         => $export_status,
			'explicitPublic' => $explicit_public,
			'internal'       => ! $had_password && 'internal' === get_post_meta( $post->ID, '_wp_mem_audience', true ),
			'parentId'       => (int) $post->post_parent,
			'menuOrder'      => (int) $post->menu_order,
			'authorId'       => (int) $post->post_author,
			'dateGmt'        => (string) $post->post_date_gmt,
			'modifiedGmt'    => (string) $post->post_modified_gmt,
			'commentStatus'  => (string) $post->comment_status,
			'pingStatus'     => (string) $post->ping_status,
			'permalink'      => (string) get_permalink( $post->ID ),
			'trashStatus'    => 'trash' === $post->post_status ? (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true ) : '',
			'trashTime'      => 'trash' === $post->post_status ? (string) get_post_meta( $post->ID, '_wp_trash_meta_time', true ) : '',
			'meta'           => wp_mem_backup_collect_safe_post_meta( (int) $post->ID, $omitted['secretMetaEntries'] ),
		);

		$doc_access = wp_mem_backup_collect_object_access( $post, $referenced_uids, $warnings, $omitted, $grant_count );
		if ( null !== $doc_access ) {
			$access_entries[] = $doc_access;
		}
	}

	$db_posts  = get_posts(
		array(
			'post_type'      => 'wp_mem_db',
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$databases = array();
	foreach ( $db_posts as $db ) {
		if ( ! ( $db instanceof WP_Post ) ) {
			continue;
		}
		$all_post_ids[]    = (int) $db->ID;
		$referenced_uids[] = (int) $db->post_author;
		$schema            = get_post_meta( $db->ID, '_wp_mem_db_schema', true );
		$schema            = is_array( $schema ) ? $schema : array();
		$views             = get_post_meta( $db->ID, '_wp_mem_db_views', true );
		$views             = is_array( $views ) ? $views : array();
		$default_view      = (string) get_post_meta( $db->ID, '_wp_mem_db_default_view', true );
		$presets           = get_post_meta( $db->ID, '_wp_mem_db_presets', true );
		$presets           = is_array( $presets ) ? $presets : array();
		$templates         = get_post_meta( $db->ID, '_wp_mem_db_templates', true );
		$templates         = is_array( $templates ) ? $templates : array();
		$title_column      = sanitize_text_field( (string) get_post_meta( $db->ID, '_wp_mem_title_column', true ) );

		$person_fields = array();
		foreach ( $schema as $field_def ) {
			if ( is_array( $field_def ) && 'person' === ( $field_def['type'] ?? '' ) && ! empty( $field_def['id'] ) ) {
				$person_fields[ (string) $field_def['id'] ] = true;
			}
		}
		foreach ( $views as $view ) {
			if ( ! is_array( $view ) ) {
				continue;
			}
			if ( ! empty( $view['ownerId'] ) && is_numeric( $view['ownerId'] ) ) {
				$referenced_uids[] = (int) $view['ownerId'];
			}
			foreach ( (array) ( $view['filters'] ?? array() ) as $rule ) {
				if ( is_array( $rule ) && isset( $person_fields[ (string) ( $rule['field'] ?? '' ) ] ) && is_numeric( $rule['value'] ?? null ) && (int) $rule['value'] > 0 ) {
					$referenced_uids[] = (int) $rule['value'];
				}
			}
		}
		foreach ( $presets as $preset ) {
			if ( ! is_array( $preset ) ) {
				continue;
			}
			foreach ( (array) ( $preset['filters'] ?? array() ) as $rule ) {
				if ( is_array( $rule ) && isset( $person_fields[ (string) ( $rule['field'] ?? '' ) ] ) && is_numeric( $rule['value'] ?? null ) && (int) $rule['value'] > 0 ) {
					$referenced_uids[] = (int) $rule['value'];
				}
			}
		}

		$db_status = (string) $db->post_status;
		if ( '' !== (string) $db->post_password ) {
			if ( in_array( $db_status, array( 'publish', 'future' ), true ) ) {
				$db_status = 'private';
			}
			++$omitted['postPasswords'];
			$warnings[] = array(
				'code'    => 'post_password_excluded',
				'postId'  => (int) $db->ID,
				'message' => sprintf( 'Post password on database "%s" (#%d) was excluded as a secret; status is preserved conservatively as private.', $db->post_title, $db->ID ),
			);
		}

		$databases[] = array(
			'id'          => (int) $db->ID,
			'title'       => (string) $db->post_title,
			'slug'        => (string) $db->post_name,
			'content'     => (string) $db->post_content,
			'status'      => $db_status,
			'parentId'    => (int) $db->post_parent,
			'authorId'    => (int) $db->post_author,
			'dateGmt'     => (string) $db->post_date_gmt,
			'modifiedGmt' => (string) $db->post_modified_gmt,
			'titleColumn' => $title_column,
			'schema'      => $schema,
			'views'       => $views,
			'defaultView' => $default_view,
			'presets'     => $presets,
			'templates'   => $templates,
			'trashStatus' => 'trash' === $db->post_status ? (string) get_post_meta( $db->ID, '_wp_trash_meta_status', true ) : '',
			'trashTime'   => 'trash' === $db->post_status ? (string) get_post_meta( $db->ID, '_wp_trash_meta_time', true ) : '',
			'meta'        => wp_mem_backup_collect_safe_post_meta( (int) $db->ID, $omitted['secretMetaEntries'] ),
		);

		$db_access = wp_mem_backup_collect_object_access( $db, $referenced_uids, $warnings, $omitted, $grant_count );
		if ( null !== $db_access ) {
			$access_entries[] = $db_access;
		}
	}

	$record_posts = get_posts(
		array(
			'post_type'      => 'wp_mem_record',
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$records = array();
	foreach ( $record_posts as $rec ) {
		if ( ! ( $rec instanceof WP_Post ) ) {
			continue;
		}
		$all_post_ids[]    = (int) $rec->ID;
		$referenced_uids[] = (int) $rec->post_author;
		$db_id             = (int) get_post_meta( $rec->ID, '_wp_mem_db', true );
		$fields            = get_post_meta( $rec->ID, '_wp_mem_fields', true );
		$fields            = is_array( $fields ) ? $fields : array();
		$last_editor       = (int) get_post_meta( $rec->ID, '_wp_mem_last_editor', true );
		if ( $last_editor > 0 ) {
			$referenced_uids[] = $last_editor;
		}

		$db_schema = function_exists( 'wp_mem_databases_get_schema' ) && $db_id > 0
			? wp_mem_databases_get_schema( $db_id )
			: array();
		foreach ( $db_schema as $field_def ) {
			if ( ! is_array( $field_def ) || 'person' !== ( $field_def['type'] ?? '' ) ) {
				continue;
			}
			$fid = (string) ( $field_def['id'] ?? '' );
			if ( '' !== $fid && array_key_exists( $fid, $fields ) ) {
				foreach ( (array) $fields[ $fid ] as $person_id ) {
					if ( is_numeric( $person_id ) && (int) $person_id > 0 ) {
						$referenced_uids[] = (int) $person_id;
					}
				}
			}
		}

		$rec_editorial_notes = get_post_meta( $rec->ID, '_wp_mem_editorial_notes', true );
		if ( is_array( $rec_editorial_notes ) ) {
			foreach ( $rec_editorial_notes as $note ) {
				if ( is_array( $note ) && ! empty( $note['authorId'] ) ) {
					$referenced_uids[] = (int) $note['authorId'];
				}
			}
		}
		foreach ( array( '_wp_mem_wiki_reviewed_by', '_wp_mem_wiki_verified_by' ) as $uid_meta_key ) {
			$ref_uid = (int) get_post_meta( $rec->ID, $uid_meta_key, true );
			if ( $ref_uid > 0 ) {
				$referenced_uids[] = $ref_uid;
			}
		}

		$rec_status = (string) $rec->post_status;
		if ( '' !== (string) $rec->post_password ) {
			if ( in_array( $rec_status, array( 'publish', 'future' ), true ) ) {
				$rec_status = 'private';
			}
			++$omitted['postPasswords'];
			$warnings[] = array(
				'code'    => 'post_password_excluded',
				'postId'  => (int) $rec->ID,
				'message' => sprintf( 'Post password on record "%s" (#%d) was excluded as a secret; status is preserved conservatively as private.', $rec->post_title, $rec->ID ),
			);
		}

		$records[] = array(
			'id'            => (int) $rec->ID,
			'databaseId'    => $db_id,
			'title'         => (string) $rec->post_title,
			'slug'          => (string) $rec->post_name,
			'content'       => (string) $rec->post_content,
			'status'        => $rec_status,
			'parentId'      => (int) $rec->post_parent,
			'authorId'      => (int) $rec->post_author,
			'dateGmt'       => (string) $rec->post_date_gmt,
			'modifiedGmt'   => (string) $rec->post_modified_gmt,
			'commentStatus' => (string) $rec->comment_status,
			'permalink'     => function_exists( 'get_permalink' ) ? (string) get_permalink( $rec->ID ) : '',
			'fields'        => $fields,
			'revision'      => max( 1, (int) get_post_meta( $rec->ID, '_wp_mem_record_rev', true ) ),
			'lastEditorId'  => $last_editor,
			'modifiedAt'    => (string) get_post_meta( $rec->ID, '_wp_mem_modified_at', true ),
			'trashStatus'   => 'trash' === $rec->post_status ? (string) get_post_meta( $rec->ID, '_wp_trash_meta_status', true ) : '',
			'trashTime'     => 'trash' === $rec->post_status ? (string) get_post_meta( $rec->ID, '_wp_trash_meta_time', true ) : '',
			'meta'          => wp_mem_backup_collect_safe_post_meta( (int) $rec->ID, $omitted['secretMetaEntries'] ),
		);

		$rec_access = wp_mem_backup_collect_object_access( $rec, $referenced_uids, $warnings, $omitted, $grant_count );
		if ( null !== $rec_access ) {
			$access_entries[] = $rec_access;
		}
	}

	$att_posts = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$attachments = array();
	$media_files = array(); // archive_path => raw_bytes.

	foreach ( $att_posts as $att ) {
		if ( ! ( $att instanceof WP_Post ) ) {
			continue;
		}
		$file_path = get_attached_file( $att->ID );
		if ( ! is_string( $file_path ) || '' === $file_path || ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			++$omitted['mediaFiles'];
			$warnings[] = array(
				'code'         => 'missing_media_file',
				'attachmentId' => (int) $att->ID,
				'message'      => sprintf( 'Attachment #%d ("%s") file is missing on disk and was omitted from the snapshot.', $att->ID, $att->post_title ),
			);
			continue;
		}
		$bytes = file_get_contents( $file_path );
		if ( false === $bytes || '' === $bytes ) {
			++$omitted['mediaFiles'];
			$warnings[] = array(
				'code'         => 'unreadable_media_file',
				'attachmentId' => (int) $att->ID,
				'message'      => sprintf( 'Attachment #%d ("%s") could not be read and was omitted from the snapshot.', $att->ID, $att->post_title ),
			);
			continue;
		}
		if ( strlen( $bytes ) > $limits['maxEntryBytes'] ) {
			++$omitted['mediaFiles'];
			$warnings[] = array(
				'code'         => 'media_exceeds_limit',
				'attachmentId' => (int) $att->ID,
				'message'      => sprintf( 'Attachment #%d exceeds the single-entry snapshot limit and was omitted.', $att->ID ),
			);
			continue;
		}

		$orig_name = basename( $file_path );
		$safe_name = preg_replace( '/[^a-zA-Z0-9._-]/', '-', $orig_name );
		$safe_name = trim( (string) $safe_name, '.-' );
		if ( '' === $safe_name ) {
			$safe_name = 'attachment-' . (int) $att->ID . '.bin';
		}
		$archive_path = 'media/' . (int) $att->ID . '-' . $safe_name;

		$verified_mime = wp_mem_backup_verify_media_bytes( $safe_name, $bytes );
		if ( null === $verified_mime ) {
			++$omitted['mediaFiles'];
			$warnings[] = array(
				'code'         => 'unsupported_media_type',
				'attachmentId' => (int) $att->ID,
				'message'      => sprintf( 'Attachment #%d ("%s") did not pass safe media verification and was excluded.', $att->ID, $orig_name ),
			);
			continue;
		}

		$referenced_uids[]           = (int) $att->post_author;
		$media_files[ $archive_path ] = $bytes;
		$attachments[]               = array(
			'id'          => (int) $att->ID,
			'parentId'    => (int) $att->post_parent,
			'authorId'    => (int) $att->post_author,
			'title'       => (string) $att->post_title,
			'caption'     => (string) $att->post_excerpt,
			'description' => (string) $att->post_content,
			'altText'     => (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
			'mimeType'    => $verified_mime,
			'filename'    => $safe_name,
			'archivePath' => $archive_path,
			'originalUrl' => (string) wp_get_attachment_url( $att->ID ),
			'isPrivate'   => function_exists( 'wp_mem_media_is_private_stored' ) && wp_mem_media_is_private_stored( (int) $att->ID ),
			'bytes'       => strlen( $bytes ),
			'sha256'      => hash( 'sha256', $bytes ),
			'dateGmt'     => (string) $att->post_date_gmt,
		);
	}

	$comments = array();
	if ( ! empty( $all_post_ids ) ) {
		$raw_comments = get_comments(
			array(
				'post__in' => $all_post_ids,
				'status'   => 'all',
				'type'         => 'all',
				'type__not_in' => array( 'reaction' ),
				'orderby'  => 'comment_ID',
				'order'    => 'ASC',
			)
		);
		foreach ( $raw_comments as $comment ) {
			if ( ! ( $comment instanceof WP_Comment ) ) {
				continue;
			}
			$uid = (int) $comment->user_id;
			if ( $uid > 0 ) {
				$referenced_uids[] = $uid;
			}
			$mentions = get_comment_meta( (int) $comment->comment_ID, '_wp_mem_mentions', true );
			$entry    = array(
				'id'          => (int) $comment->comment_ID,
				'postId'      => (int) $comment->comment_post_ID,
				'parentId'    => (int) $comment->comment_parent,
				'userId'      => $uid,
				'authorName'  => (string) $comment->comment_author,
				'authorEmail' => (string) $comment->comment_author_email,
				'content'     => (string) $comment->comment_content,
				'approved'    => (string) $comment->comment_approved,
				'type'        => (string) $comment->comment_type,
				'dateGmt'     => (string) $comment->comment_date_gmt,
				'isPrivate'   => (bool) get_comment_meta( (int) $comment->comment_ID, '_wp_mem_private', true ),
				'mentions'    => is_array( $mentions ) ? $mentions : array(),
			);
			if ( 'note' === $entry['type'] ) {
				$status = get_comment_meta( $entry['id'], '_wp_note_status', true );
				if ( in_array( $status, array( 'resolved', 'reopen' ), true ) ) {
					$entry['noteStatus'] = $status;
				}
				$anchor = wp_mem_backup_note_anchor( get_comment_meta( $entry['id'], '_wp_mem_note_anchor', true ), $entry['id'] );
				if ( $anchor ) {
					$entry['noteAnchor'] = $anchor;
				}
			}
			$comments[] = $entry;
		}
	}

	// Supported workspace settings (never secrets).
	$settings = array(
		'defaultAdminMode' => function_exists( 'wp_mem_default_admin_mode' )
			? wp_mem_default_admin_mode()
			: ( 'native' === get_option( 'wp_mem_default_admin_mode', 'workspace' ) ? 'native' : 'workspace' ),
		'wikiRootPageId'   => (int) get_option( 'wp_mem_wiki_root_page_id', 0 ),
		'showOnFront'      => (string) get_option( 'show_on_front', 'posts' ),
		'pageOnFront'      => (int) get_option( 'page_on_front', 0 ),
		'userTreePins'     => array(),
	);

	$users = wp_mem_backup_collect_users( $referenced_uids );
	if ( function_exists( 'get_user_option' ) ) {
		foreach ( $users as $u ) {
			$pins = get_user_option( 'wp_mem_tree_pins', $u['id'] );
			if ( is_array( $pins ) && ! empty( $pins ) ) {
				$settings['userTreePins'][ (string) $u['id'] ] = array_values( array_map( 'intval', $pins ) );
			}
		}
	}

	// Assemble payload files and compute per-entry SHA-256 digests.
	$data_payloads = array(
		'data/users.json'       => $users,
		'data/documents.json'   => $documents,
		'data/databases.json'   => $databases,
		'data/records.json'     => $records,
		'data/attachments.json' => $attachments,
		'data/comments.json'    => $comments,
		'data/access.json'      => $access_entries,
		'data/settings.json'    => $settings,
	);

	$archive_files = array();
	$entries_meta  = array();
	$total_uncompressed = 0;

	foreach ( $data_payloads as $path => $payload ) {
		$json = wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return wp_mem_backup_error( 'wp_mem_backup_encode_failed', 'Could not serialize snapshot data for ' . $path, 500 );
		}
		$len = strlen( $json );
		$total_uncompressed += $len;
		$archive_files[ $path ] = $json;
		$entries_meta[ $path ]  = array(
			'sha256' => hash( 'sha256', $json ),
			'bytes'  => $len,
		);
	}

	foreach ( $media_files as $path => $bytes ) {
		$len = strlen( $bytes );
		$total_uncompressed += $len;
		$archive_files[ $path ] = $bytes;
		$entries_meta[ $path ]  = array(
			'sha256' => hash( 'sha256', $bytes ),
			'bytes'  => $len,
		);
	}

	if ( count( $archive_files ) + 1 > $limits['maxEntries'] ) {
		return wp_mem_backup_error( 'wp_mem_backup_too_many_entries', 'Workspace exceeds maximum snapshot entry count.', 413 );
	}
	if ( $total_uncompressed > $limits['maxUncompressedBytes'] ) {
		return wp_mem_backup_error( 'wp_mem_backup_too_large', 'Workspace exceeds maximum uncompressed snapshot size.', 413 );
	}

	try {
		$rand = bin2hex( random_bytes( 8 ) );
	} catch ( Exception $e ) {
		$rand = substr( hash( 'sha256', microtime( true ) . '|' . wp_rand() ), 0, 16 );
	}
	$snapshot_id    = 'snap_' . gmdate( 'YmdHis' ) . '_' . $rand;
	$created_at     = gmdate( 'c' );
	$entries_digest = wp_mem_backup_compute_entries_digest( $entries_meta );
	$filename       = 'wp-mem-snapshot-' . gmdate( 'Ymd-His' ) . '-' . substr( $entries_digest, 0, 8 ) . '.zip';

	$counts = array(
		'pages'       => $page_count,
		'posts'       => $post_count,
		'databases'   => count( $databases ),
		'records'     => count( $records ),
		'attachments' => count( $attachments ),
		'comments'    => count( $comments ),
		'grants'      => $grant_count,
		'settings'    => 4,
	);

	$manifest = array(
		'format'        => WP_MEM_BACKUP_FORMAT,
		'schemaVersion' => (int) WP_MEM_BACKUP_SCHEMA_VERSION,
		'snapshotId'    => $snapshot_id,
		'label'         => $label,
		'createdAt'     => $created_at,
		'createdBy'     => array(
			'id'          => $current_user instanceof WP_User ? (int) $current_user->ID : 0,
			'login'       => $current_user instanceof WP_User ? (string) $current_user->user_login : '',
			'displayName' => $current_user instanceof WP_User ? (string) $current_user->display_name : '',
		),
		'pluginVersion' => wp_mem_version(),
		'wpVersion'     => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
		'site'          => array(
			'name'         => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '',
			'url'          => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
			'siteUrl'      => function_exists( 'site_url' ) ? (string) site_url( '/' ) : '',
			'workspaceUrl' => function_exists( 'wp_mem_entry_workspace_url' )
				? (string) wp_mem_entry_workspace_url()
				: ( function_exists( 'home_url' ) ? (string) home_url( '/' ) : '' ),
			'adminUrl'     => function_exists( 'admin_url' ) ? (string) admin_url( '/' ) : '',
		),
		'scope'         => wp_mem_backup_scope_descriptor(),
		'omitted'       => $omitted,
		'counts'        => $counts,
		'entries'       => $entries_meta,
		'integrity'     => array(
			'algorithm'     => 'sha256',
			'entriesDigest' => $entries_digest,
		),
	);

	$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( ! is_string( $manifest_json ) ) {
		return wp_mem_backup_error( 'wp_mem_backup_encode_failed', 'Could not serialize snapshot manifest.', 500 );
	}

	// Write archive atomically in private storage outside ABSPATH.
	$tmp_file   = $storage['dir'] . '/.tmp-' . $snapshot_id . '.zip';
	$final_file = $storage['dir'] . '/' . $snapshot_id . '.zip';
	$zip        = new ZipArchive();
	$opened     = false;

	try {
		if ( true !== $zip->open( $tmp_file, ZipArchive::OVERWRITE | ZipArchive::CREATE ) ) {
			return wp_mem_backup_error( 'wp_mem_backup_write_failed', 'Could not create temporary snapshot archive.', 500 );
		}
		$opened = true;
		$zip->addFromString( 'manifest.json', $manifest_json );
		foreach ( $archive_files as $path => $bytes ) {
			$zip->addFromString( $path, $bytes );
		}
		if ( ! $zip->close() ) {
			$opened = false;
			return wp_mem_backup_error( 'wp_mem_backup_write_failed', 'Failed to finalize snapshot ZIP archive.', 500 );
		}
		$opened = false;
		@chmod( $tmp_file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.

		$zip_bytes = file_get_contents( $tmp_file );
		if ( false === $zip_bytes || '' === $zip_bytes ) {
			return wp_mem_backup_error( 'wp_mem_backup_read_failed', 'Could not read finalized snapshot archive.', 500 );
		}
		$zip_size   = strlen( $zip_bytes );
		$zip_sha256 = hash( 'sha256', $zip_bytes );
		if ( $zip_size > $limits['maxZipBytes'] ) {
			return wp_mem_backup_error( 'wp_mem_backup_too_large', 'Generated snapshot archive exceeds the maximum archive size limit.', 413 );
		}

		if ( $store_private ) {
			if ( ! @rename( $tmp_file, $final_file ) ) {
				return wp_mem_backup_error( 'wp_mem_backup_store_failed', 'Could not move snapshot archive into private storage.', 500 );
			}
			@chmod( $final_file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
			wp_mem_backup_record_stored_snapshot(
				array(
					'snapshotId'    => $snapshot_id,
					'filename'      => $filename,
					'label'         => $label,
					'createdAt'     => $created_at,
					'createdBy'     => $current_user instanceof WP_User ? (string) $current_user->user_login : '',
					'bytes'         => $zip_size,
					'sha256'        => $zip_sha256,
					'entriesDigest' => $entries_digest,
					'counts'        => $counts,
				)
			);
		}
	} finally {
		if ( $opened ) {
			@$zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort ZIP handle cleanup inside finally block.
		}
		if ( is_file( $tmp_file ) ) {
			@unlink( $tmp_file );
		}
	}

	$result = array(
		'snapshotId'       => $snapshot_id,
		'filename'         => $filename,
		'label'            => $label,
		'format'           => WP_MEM_BACKUP_FORMAT,
		'schemaVersion'    => (int) WP_MEM_BACKUP_SCHEMA_VERSION,
		'createdAt'        => $created_at,
		'bytes'            => $zip_size,
		'sha256'           => $zip_sha256,
		'entriesDigest'    => $entries_digest,
		'counts'           => $counts,
		'scope'            => wp_mem_backup_scope_descriptor(),
		'omitted'          => $omitted,
		'excludedSecrets'  => $excluded_secrets,
		'warnings'         => $warnings,
		'storedPrivate'    => $store_private,
		'storageProtected' => ! empty( $storage['outsideWebroot'] ),
	);

	if ( $include_base64 ) {
		$result['mimeType']      = 'application/zip';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes snapshot ZIP archive bytes for JSON-safe REST/MCP transport.
		$result['archiveBase64'] = base64_encode( $zip_bytes );
	}

	return $result;
}

/**
 * Retrieve a stored private snapshot archive after verifying permissions and integrity.
 *
 * @return array<string,mixed>|WP_Error
 */
function wp_mem_backup_download_snapshot( string $snapshot_id ): array|WP_Error {
	if ( ! wp_mem_backup_is_valid_snapshot_id( $snapshot_id ) ) {
		return wp_mem_backup_error( 'wp_mem_invalid_snapshot_id', 'Invalid snapshot identifier.', 400 );
	}
	$list  = wp_mem_backup_list_stored_snapshots();
	$entry = null;
	foreach ( $list as $item ) {
		if ( $item['snapshotId'] === $snapshot_id ) {
			$entry = $item;
			break;
		}
	}
	if ( null === $entry ) {
		return wp_mem_backup_error( 'wp_mem_snapshot_not_found', 'Workspace snapshot not found.', 404 );
	}

	$path = wp_mem_backup_snapshot_path( $snapshot_id );
	if ( wp_mem_backup_is_error( $path ) ) {
		return $path;
	}
	if ( ! is_file( $path ) || ! is_readable( $path ) ) {
		return wp_mem_backup_error( 'wp_mem_snapshot_missing', 'Private snapshot archive file is missing from storage.', 404 );
	}

	$bytes = file_get_contents( $path );
	if ( false === $bytes || '' === $bytes ) {
		return wp_mem_backup_error( 'wp_mem_snapshot_unreadable', 'Could not read stored private snapshot archive.', 500 );
	}
	$actual_sha = hash( 'sha256', $bytes );
	if ( '' !== $entry['sha256'] && ! hash_equals( $entry['sha256'], $actual_sha ) ) {
		return wp_mem_backup_error( 'wp_mem_snapshot_corrupt', 'Stored snapshot failed SHA-256 integrity verification.', 500 );
	}

	return array(
		'snapshotId'    => $snapshot_id,
		'filename'      => $entry['filename'],
		'mimeType'      => 'application/zip',
		'bytes'         => strlen( $bytes ),
		'sha256'        => $actual_sha,
		'entriesDigest' => $entry['entriesDigest'],
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes stored snapshot ZIP bytes for JSON-safe REST/MCP download.
		'archiveBase64' => base64_encode( $bytes ),
	);
}

/**
 * Inspect and validate a workspace snapshot ZIP file strictly in memory without disk extraction.
 *
 * Performs NO database or upload mutations. Verifies size bounds, ZIP structure,
 * safe paths, symlink rejection, schema version, per-entry SHA-256 hashes,
 * entries digest, JSON structure and safe media verification.
 *
 * @param string $zip_path Path to the ZIP archive file on disk.
 * @param bool   $include_payloads Whether to include decoded JSON and media bytes for restore.
 * @return array<string,mixed>|WP_Error
 */
function wp_mem_backup_inspect_archive_file( string $zip_path, bool $include_payloads = false ): array|WP_Error {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return wp_mem_backup_error( 'wp_mem_zip_unavailable', 'PHP ZipArchive extension is required to validate workspace snapshots.', 501 );
	}
	if ( ! is_file( $zip_path ) || ! is_readable( $zip_path ) ) {
		return wp_mem_backup_error( 'wp_mem_archive_unreadable', 'Snapshot archive could not be read.', 400 );
	}

	$limits = wp_mem_backup_limits();
	$size   = filesize( $zip_path );
	if ( false === $size || $size <= 0 ) {
		return wp_mem_backup_error( 'wp_mem_empty_archive', 'Snapshot archive is empty.', 400 );
	}
	if ( $size > $limits['maxZipBytes'] ) {
		return wp_mem_backup_error(
			'wp_mem_archive_too_large',
			sprintf( 'Snapshot archive exceeds the maximum size limit of %d bytes.', $limits['maxZipBytes'] ),
			413
		);
	}

	$zip  = new ZipArchive();
	$open = $zip->open( $zip_path, ZipArchive::RDONLY );
	if ( true !== $open ) {
		return wp_mem_backup_error( 'wp_mem_corrupt_archive', 'The file is not a valid ZIP archive or is corrupted.', 400 );
	}

	try {
		$num_files = (int) $zip->numFiles;
		if ( $num_files <= 0 ) {
			return wp_mem_backup_error( 'wp_mem_empty_archive', 'Snapshot archive contains no entries.', 400 );
		}
		if ( $num_files > $limits['maxEntries'] ) {
			return wp_mem_backup_error(
				'wp_mem_archive_too_many_entries',
				sprintf( 'Snapshot archive exceeds the maximum limit of %d entries.', $limits['maxEntries'] ),
				413
			);
		}

		$raw_entries        = array();
		$total_uncompressed = 0;
		$manifest_index     = -1;
		$has_data_entries   = false;

		// Pass 1: Enforce path-traversal and symlink security invariants across all entries first.
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) || ! isset( $stat['name'] ) ) {
				return wp_mem_backup_error( 'wp_mem_corrupt_archive', 'Snapshot archive contains an unreadable directory entry.', 400 );
			}
			$raw_name = (string) $stat['name'];

			$opsys = 0;
			$attr  = 0;
			if ( method_exists( $zip, 'getExternalAttributesIndex' ) && $zip->getExternalAttributesIndex( $i, $opsys, $attr ) ) {
				if ( ZipArchive::OPSYS_UNIX === $opsys && ( ( ( $attr >> 16 ) & 0170000 ) === 0120000 ) ) {
					return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains a symbolic link entry, which is forbidden.', 400 );
				}
			}

			if ( '' === $raw_name ) {
				return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains an empty entry path.', 400 );
			}
			if ( false !== strpos( $raw_name, "\0" ) || false !== strpos( $raw_name, '\\' ) ) {
				return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains forbidden path characters.', 400 );
			}
			if ( '/' === $raw_name[0] || 1 === preg_match( '/^[A-Za-z]:/', $raw_name ) ) {
				return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains an absolute path.', 400 );
			}
			$trimmed_dir = rtrim( $raw_name, '/' );
			foreach ( explode( '/', $trimmed_dir ) as $seg ) {
				if ( '' === $seg || '.' === $seg || '..' === $seg ) {
					return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive contains a path traversal segment.', 400 );
				}
			}

			if ( 'manifest.json' === $raw_name && -1 === $manifest_index ) {
				$manifest_index = $i;
			}
			if ( 0 === strpos( $raw_name, 'data/' ) && '.json' === substr( $raw_name, -5 ) ) {
				$has_data_entries = true;
			}
		}

		// Pass 2: Check top-level manifest.json format BEFORE enforcing snapshot-only path allowlists
		// so portable workspace exports and Notion ZIPs receive a clear format mismatch error.
		if ( -1 === $manifest_index ) {
			if ( $has_data_entries ) {
				return wp_mem_backup_error( 'wp_mem_missing_manifest', 'Snapshot archive is missing manifest.json.', 400 );
			}
			return wp_mem_backup_error(
				'wp_mem_unsupported_snapshot_format',
				'This ZIP archive is not a wp-mem recoverable workspace snapshot (missing snapshot manifest.json). Notion ZIP archives and document imports use the Import flow instead; choose a recoverable snapshot created in Backup & restore.',
				400
			);
		}

		$manifest_stream = $zip->getStream( 'manifest.json' );
		if ( false === $manifest_stream ) {
			return wp_mem_backup_error( 'wp_mem_corrupt_archive', 'Could not read snapshot entry: manifest.json', 400 );
		}
		$manifest_bytes = '';
		$manifest_len   = 0;
		try {
			while ( ! feof( $manifest_stream ) ) {
				$chunk = fread( $manifest_stream, 65536 );
				if ( false === $chunk ) {
					return wp_mem_backup_error( 'wp_mem_corrupt_archive', 'Failed reading snapshot entry: manifest.json', 400 );
				}
				$manifest_len += strlen( $chunk );
				if ( $manifest_len > $limits['maxEntryBytes'] ) {
					return wp_mem_backup_error(
						'wp_mem_entry_too_large',
						sprintf( 'Archive entry "manifest.json" exceeds the maximum entry size limit of %d bytes.', $limits['maxEntryBytes'] ),
						413
					);
				}
				$manifest_bytes .= $chunk;
			}
		} finally {
			fclose( $manifest_stream );
		}

		$manifest = json_decode( $manifest_bytes, true );
		if ( ! is_array( $manifest ) ) {
			return wp_mem_backup_error( 'wp_mem_corrupt_manifest', 'Snapshot manifest.json is not valid JSON.', 400 );
		}

		$detected_format = is_string( $manifest['format'] ?? null ) ? (string) $manifest['format'] : '';
		if ( WP_MEM_BACKUP_FORMAT !== $detected_format ) {
			if ( 'wp-mem-workspace-export' === $detected_format ) {
				return wp_mem_backup_error(
					'wp_mem_unsupported_snapshot_format',
					'Format mismatch: this archive is a portable offline workspace export (wp-mem-workspace-export), not a recoverable workspace snapshot (wp-mem-workspace-snapshot). Portable exports are for offline reading and cannot be restored here; create and upload a recoverable snapshot in Backup & restore instead.',
					400,
					array(
						'detectedFormat' => $detected_format,
						'expectedFormat' => WP_MEM_BACKUP_FORMAT,
					)
				);
			}
			$format_label = '' !== $detected_format ? $detected_format : 'unknown';
			return wp_mem_backup_error(
				'wp_mem_unsupported_snapshot_format',
				sprintf(
					'Format mismatch: archive declares format "%s", expected recoverable workspace snapshot "%s". Portable exports (#361) are for offline reading and Notion ZIPs use the Import flow instead.',
					$format_label,
					WP_MEM_BACKUP_FORMAT
				),
				400,
				array(
					'detectedFormat' => $format_label,
					'expectedFormat' => WP_MEM_BACKUP_FORMAT,
				)
			);
		}

		// Pass 3: Strictly validate snapshot entry paths and stream all entries within byte limits.
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat     = $zip->statIndex( $i );
			$raw_name = (string) $stat['name'];

			// Reject directory-only entries in snapshot archives.
			if ( '/' === substr( $raw_name, -1 ) ) {
				return wp_mem_backup_error( 'wp_mem_unsafe_archive_path', 'Snapshot archive must not contain bare directory entries: ' . $raw_name, 400 );
			}

			$validated_path = wp_mem_backup_validate_archive_path( $raw_name );
			if ( wp_mem_backup_is_error( $validated_path ) ) {
				return $validated_path;
			}
			if ( isset( $raw_entries[ $validated_path ] ) ) {
				return wp_mem_backup_error( 'wp_mem_duplicate_archive_entry', 'Snapshot archive contains a duplicate entry: ' . $validated_path, 400 );
			}

			if ( 'manifest.json' === $validated_path ) {
				$total_uncompressed += $manifest_len;
				if ( $total_uncompressed > $limits['maxUncompressedBytes'] ) {
					return wp_mem_backup_error(
						'wp_mem_archive_uncompressed_too_large',
						sprintf( 'Snapshot archive exceeds the maximum uncompressed limit of %d bytes.', $limits['maxUncompressedBytes'] ),
						413
					);
				}
				$raw_entries['manifest.json'] = $manifest_bytes;
				continue;
			}

			// Stream in bounded chunks rather than trusting the ZIP header size.
			$stream = $zip->getStream( $raw_name );
			if ( false === $stream ) {
				return wp_mem_backup_error( 'wp_mem_corrupt_archive', 'Could not read snapshot entry: ' . $validated_path, 400 );
			}
			$buffer = '';
			$entry_bytes = 0;
			try {
				while ( ! feof( $stream ) ) {
					$chunk = fread( $stream, 65536 );
					if ( false === $chunk ) {
						return wp_mem_backup_error( 'wp_mem_corrupt_archive', 'Failed reading snapshot entry: ' . $validated_path, 400 );
					}
					$chunk_len = strlen( $chunk );
					$entry_bytes        += $chunk_len;
					$total_uncompressed += $chunk_len;
					if ( $entry_bytes > $limits['maxEntryBytes'] ) {
						return wp_mem_backup_error(
							'wp_mem_entry_too_large',
							sprintf( 'Archive entry "%s" exceeds the maximum entry size limit of %d bytes.', $validated_path, $limits['maxEntryBytes'] ),
							413
						);
					}
					if ( $total_uncompressed > $limits['maxUncompressedBytes'] ) {
						return wp_mem_backup_error(
							'wp_mem_archive_uncompressed_too_large',
							sprintf( 'Snapshot archive exceeds the maximum uncompressed limit of %d bytes.', $limits['maxUncompressedBytes'] ),
							413
						);
					}
					$buffer .= $chunk;
				}
			} finally {
				fclose( $stream );
			}

			$raw_entries[ $validated_path ] = $buffer;
		}
	} finally {
		$zip->close();
	}

	if ( ! isset( $raw_entries['manifest.json'] ) ) {
		return wp_mem_backup_error( 'wp_mem_missing_manifest', 'Snapshot archive is missing manifest.json.', 400 );
	}

	$version = $manifest['schemaVersion'] ?? null;
	if ( ! is_int( $version ) || (int) WP_MEM_BACKUP_SCHEMA_VERSION !== $version ) {
		return wp_mem_backup_error(
			'wp_mem_unsupported_snapshot_version',
			sprintf( 'Unsupported snapshot schema version (%s). This plugin supports schema version %d.', is_scalar( $version ) ? (string) $version : 'invalid', WP_MEM_BACKUP_SCHEMA_VERSION ),
			400
		);
	}

	$manifest_entries = $manifest['entries'] ?? null;
	if ( ! is_array( $manifest_entries ) || empty( $manifest_entries ) ) {
		return wp_mem_backup_error( 'wp_mem_corrupt_manifest', 'Snapshot manifest is missing its entry checksum table.', 400 );
	}

	$expected_digest = (string) ( $manifest['integrity']['entriesDigest'] ?? '' );
	$algorithm       = (string) ( $manifest['integrity']['algorithm'] ?? '' );
	if ( 'sha256' !== $algorithm || 1 !== preg_match( '/^[a-f0-9]{64}$/', $expected_digest ) ) {
		return wp_mem_backup_error( 'wp_mem_corrupt_manifest', 'Snapshot manifest is missing a valid SHA-256 integrity digest.', 400 );
	}

	// Verify all required data files are declared.
	foreach ( wp_mem_backup_required_data_entries() as $required ) {
		if ( ! isset( $manifest_entries[ $required ] ) ) {
			return wp_mem_backup_error( 'wp_mem_missing_entry', 'Snapshot manifest is missing required entry: ' . $required, 400 );
		}
	}

	// Verify no unlisted files exist in the archive.
	foreach ( array_keys( $raw_entries ) as $entry_path ) {
		if ( 'manifest.json' === $entry_path ) {
			continue;
		}
		if ( ! isset( $manifest_entries[ $entry_path ] ) ) {
			return wp_mem_backup_error( 'wp_mem_unlisted_entry', 'Snapshot archive contains an unlisted entry not covered by integrity checks: ' . $entry_path, 400 );
		}
	}

	// Verify every manifest entry exists and matches exact bytes and SHA-256 checksum.
	$computed_map = array();
	foreach ( $manifest_entries as $entry_path => $declared ) {
		$path_check = wp_mem_backup_validate_archive_path( (string) $entry_path );
		if ( wp_mem_backup_is_error( $path_check ) ) {
			return $path_check;
		}
		if ( ! isset( $raw_entries[ $entry_path ] ) ) {
			return wp_mem_backup_error( 'wp_mem_missing_entry', 'Snapshot archive is missing declared entry: ' . $entry_path, 400 );
		}
		if ( ! is_array( $declared ) || ! isset( $declared['sha256'], $declared['bytes'] ) ) {
			return wp_mem_backup_error( 'wp_mem_corrupt_manifest', 'Malformed checksum entry in manifest for: ' . $entry_path, 400 );
		}
		$actual_bytes = strlen( $raw_entries[ $entry_path ] );
		$actual_sha   = hash( 'sha256', $raw_entries[ $entry_path ] );
		if ( (int) $declared['bytes'] !== $actual_bytes || ! hash_equals( strtolower( (string) $declared['sha256'] ), $actual_sha ) ) {
			return wp_mem_backup_error(
				'wp_mem_integrity_mismatch',
				'Snapshot integrity check failed for entry: ' . $entry_path . '. The archive may be corrupted or modified.',
				400
			);
		}
		$computed_map[ $entry_path ] = array(
			'sha256' => $actual_sha,
			'bytes'  => $actual_bytes,
		);
	}

	$actual_entries_digest = wp_mem_backup_compute_entries_digest( $computed_map );
	if ( ! hash_equals( $expected_digest, $actual_entries_digest ) ) {
		return wp_mem_backup_error(
			'wp_mem_integrity_mismatch',
			'Snapshot manifest entries digest mismatch. The manifest may have been tampered with.',
			400
		);
	}

	// Decode and structurally validate all data/*.json payloads.
	$decoded = array();
	foreach ( wp_mem_backup_required_data_entries() as $data_path ) {
		$value = json_decode( $raw_entries[ $data_path ], true );
		if ( ! is_array( $value ) ) {
			return wp_mem_backup_error( 'wp_mem_corrupt_payload', 'Snapshot payload is not valid JSON: ' . $data_path, 400 );
		}
		$key             = basename( $data_path, '.json' );
		$decoded[ $key ] = $value;
	}

	// Reject serialized PHP payloads in any snapshot metadata before writing anything.
	foreach ( array( 'documents', 'databases', 'records' ) as $meta_bucket ) {
		foreach ( $decoded[ $meta_bucket ] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( is_array( $entry['meta'] ?? null ) ) {
				foreach ( $entry['meta'] as $mkey => $mval ) {
					if ( wp_mem_backup_contains_serialized_string( $mval ) ) {
						return wp_mem_backup_error(
							'wp_mem_unsafe_meta_value',
							sprintf( 'Snapshot %s metadata "%s" contains a serialized PHP value, which is forbidden.', $meta_bucket, (string) $mkey ),
							400
						);
					}
				}
			}
			foreach ( array( 'trashTime', 'titleColumn', 'defaultView', 'modifiedAt' ) as $scalar_meta_field ) {
				if ( isset( $entry[ $scalar_meta_field ] ) && is_string( $entry[ $scalar_meta_field ] ) && wp_mem_backup_is_serialized_string( $entry[ $scalar_meta_field ] ) ) {
					return wp_mem_backup_error(
						'wp_mem_unsafe_meta_value',
						sprintf( 'Snapshot %s field "%s" contains a serialized PHP value, which is forbidden.', $meta_bucket, $scalar_meta_field ),
						400
					);
				}
			}
		}
	}

	// Validate every attachment entry references an existing safe media file with matching SHA-256.
	$media_bytes = array();
	foreach ( $decoded['attachments'] as $att ) {
		if ( ! is_array( $att ) || empty( $att['id'] ) || empty( $att['archivePath'] ) ) {
			return wp_mem_backup_error( 'wp_mem_corrupt_payload', 'Attachment record is missing id or archivePath.', 400 );
		}
		if ( isset( $att['altText'] ) && is_string( $att['altText'] ) && wp_mem_backup_is_serialized_string( $att['altText'] ) ) {
			return wp_mem_backup_error(
				'wp_mem_unsafe_meta_value',
				'Snapshot attachment field "altText" contains a serialized PHP value, which is forbidden.',
				400
			);
		}
		$mpath = (string) $att['archivePath'];
		if ( 0 !== strpos( $mpath, 'media/' ) || ! isset( $raw_entries[ $mpath ] ) ) {
			return wp_mem_backup_error( 'wp_mem_missing_media', 'Attachment media entry is missing from archive: ' . $mpath, 400 );
		}
		$bytes = $raw_entries[ $mpath ];
		if ( isset( $att['sha256'] ) && ! hash_equals( strtolower( (string) $att['sha256'] ), hash( 'sha256', $bytes ) ) ) {
			return wp_mem_backup_error( 'wp_mem_integrity_mismatch', 'Attachment checksum mismatch for: ' . $mpath, 400 );
		}
		$verified_mime = wp_mem_backup_verify_media_bytes( (string) ( $att['filename'] ?? basename( $mpath ) ), $bytes );
		if ( null === $verified_mime ) {
			return wp_mem_backup_error( 'wp_mem_unsafe_media', 'Attachment failed safe media validation: ' . $mpath, 400 );
		}
		if ( $include_payloads ) {
			$media_bytes[ $mpath ] = $bytes;
		}
	}

	$result = array(
		'manifest'           => $manifest,
		'entriesDigest'      => $actual_entries_digest,
		'archiveBytes'       => (int) $size,
		'uncompressedBytes'  => $total_uncompressed,
		'entryCount'         => count( $raw_entries ),
		'counts'             => array(
			'pages'       => count( array_filter( $decoded['documents'], static fn( $d ): bool => is_array( $d ) && 'post' !== ( $d['postType'] ?? 'page' ) ) ),
			'posts'       => count( array_filter( $decoded['documents'], static fn( $d ): bool => is_array( $d ) && 'post' === ( $d['postType'] ?? 'page' ) ) ),
			'databases'   => count( $decoded['databases'] ),
			'records'     => count( $decoded['records'] ),
			'attachments' => count( $decoded['attachments'] ),
			'comments'    => count( $decoded['comments'] ),
			'grants'      => array_reduce(
				$decoded['access'],
				static fn( int $carry, $item ): int => $carry + ( is_array( $item ) && is_array( $item['grants'] ?? null ) ? count( $item['grants'] ) : 0 ),
				0
			),
			'settings'    => count( $decoded['settings'] ),
		),
	);

	if ( $include_payloads ) {
		$result['data']  = $decoded;
		$result['media'] = $media_bytes;
	}

	return $result;
}

/**
 * Resolve source snapshot user identities conservatively against target WordPress accounts.
 *
 * Matches strictly by exact user_login, falling back to exact user_email only when unique.
 * Never guesses or falls back to an unrelated user for sharing grants or person fields.
 *
 * @param array<int,array<string,mixed>> $source_users Users from data/users.json.
 * @return array{map:array<int,int>,resolved:array<int,array<string,mixed>>,unresolved:array<int,array<string,mixed>>}
 */
function wp_mem_backup_resolve_users( array $source_users ): array {
	$map        = array();
	$resolved   = array();
	$unresolved = array();

	foreach ( $source_users as $u ) {
		if ( ! is_array( $u ) || empty( $u['id'] ) ) {
			continue;
		}
		$old_id = (int) $u['id'];
		$login  = trim( (string) ( $u['login'] ?? '' ) );
		$email  = trim( (string) ( $u['email'] ?? '' ) );
		$target = null;
		$matched_by = '';

		if ( '' !== $login && function_exists( 'get_user_by' ) ) {
			$candidate = get_user_by( 'login', $login );
			if ( $candidate instanceof WP_User ) {
				$target     = $candidate;
				$matched_by = 'login';
			}
		}
		if ( null === $target && '' !== $email && function_exists( 'get_user_by' ) ) {
			$candidate = get_user_by( 'email', $email );
			if ( $candidate instanceof WP_User ) {
				$target     = $candidate;
				$matched_by = 'email';
			}
		}

		if ( $target instanceof WP_User ) {
			$map[ $old_id ] = (int) $target->ID;
			$resolved[]     = array(
				'sourceId'    => $old_id,
				'targetId'    => (int) $target->ID,
				'login'       => (string) $target->user_login,
				'matchedBy'   => $matched_by,
			);
		} else {
			$unresolved[] = array(
				'sourceId'    => $old_id,
				'login'       => $login,
				'displayName' => (string) ( $u['displayName'] ?? $login ),
				'action'      => 'conservative_fallback',
			);
		}
	}

	return array(
		'map'        => $map,
		'resolved'   => $resolved,
		'unresolved' => $unresolved,
	);
}

/**
 * Find an existing restored post matching a snapshot source key.
 *
 * @param string $source_key Meta key value stored in _wp_mem_restore_source.
 * @param string $post_type  Expected post type.
 * @return int Existing post ID, or 0 if none.
 */
function wp_mem_backup_find_restored_post( string $source_key, string $post_type ): int {
	if ( ! function_exists( 'get_posts' ) ) {
		return 0;
	}
	$statuses = 'attachment' === $post_type
		? array( 'inherit', 'private', 'publish' )
		: array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' );

	$found = get_posts(
		array(
			'post_type'      => $post_type,
			'post_status'    => $statuses,
			'meta_key'       => '_wp_mem_restore_source',
			'meta_value'     => $source_key,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);
	return ( is_array( $found ) && ! empty( $found ) ) ? (int) $found[0] : 0;
}

/**
 * Issue a short-lived, user- and archive-bound restore confirmation token.
 *
 * @param int    $user_id            Current administrator user ID.
 * @param string $entries_digest     Verified archive entries SHA-256 digest.
 * @param string $duplicate_handling Duplicate handling strategy.
 */
function wp_mem_backup_issue_confirmation_token( int $user_id, string $entries_digest, string $duplicate_handling ): string {
	try {
		$token = 'cfm_' . bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		$token = 'cfm_' . substr( hash( 'sha256', microtime( true ) . '|' . $user_id . '|' . $entries_digest ), 0, 32 );
	}
	if ( function_exists( 'set_transient' ) ) {
		$key = 'wp_mem_bkp_cfm_' . substr( hash( 'sha256', $token ), 0, 32 );
		set_transient(
			$key,
			array(
				'userId'            => $user_id,
				'entriesDigest'     => $entries_digest,
				'duplicateHandling' => $duplicate_handling,
				'issuedAt'          => time(),
			),
			WP_MEM_BACKUP_CONFIRM_TTL
		);
	}
	return $token;
}

/**
 * Verify and optionally consume a restore confirmation token.
 *
 * @param string $token              Supplied confirmation token.
 * @param int    $user_id            Current administrator user ID.
 * @param string $entries_digest     Verified archive entries SHA-256 digest.
 * @param string $duplicate_handling Normalized duplicate handling strategy ('skip'|'update'|'duplicate').
 * @param bool   $consume            Whether to delete the token after validation.
 * @return true|WP_Error
 */
function wp_mem_backup_verify_confirmation_token( string $token, int $user_id, string $entries_digest, string $duplicate_handling = 'skip', bool $consume = false ): bool|WP_Error {
	if ( '' === trim( $token ) || 0 !== strpos( $token, 'cfm_' ) ) {
		return wp_mem_backup_error(
			'wp_mem_confirmation_required',
			'Validate the snapshot archive first and pass the returned confirmationToken with confirm=true.',
			400
		);
	}
	$expected_mode = wp_mem_backup_normalize_duplicate_handling( $duplicate_handling );
	if ( wp_mem_backup_is_error( $expected_mode ) ) {
		return $expected_mode;
	}
	if ( ! function_exists( 'get_transient' ) ) {
		return wp_mem_backup_error( 'wp_mem_confirmation_required', 'Confirmation storage unavailable.', 500 );
	}
	$key  = 'wp_mem_bkp_cfm_' . substr( hash( 'sha256', $token ), 0, 32 );
	$data = get_transient( $key );
	if ( ! is_array( $data ) ) {
		return wp_mem_backup_error(
			'wp_mem_confirmation_expired',
			'Restore confirmation token is missing or expired. Validate the snapshot again before restoring.',
			400
		);
	}
	$stored_mode = (string) ( $data['duplicateHandling'] ?? '' );
	if (
		(int) ( $data['userId'] ?? 0 ) !== $user_id
		|| ! hash_equals( (string) ( $data['entriesDigest'] ?? '' ), $entries_digest )
		|| '' === $stored_mode
		|| ! hash_equals( $stored_mode, $expected_mode )
	) {
		return wp_mem_backup_error(
			'wp_mem_confirmation_mismatch',
			'Restore confirmation token does not match this archive, user or duplicate handling strategy. Re-validate the archive before restoring.',
			400
		);
	}
	if ( $consume && function_exists( 'delete_transient' ) ) {
		delete_transient( $key );
	}
	return true;
}

/**
 * Validate a workspace snapshot and return an impact preview and confirmation token without writing.
 *
 * @param string $zip_path           Path to snapshot ZIP file.
 * @param string $duplicate_handling Duplicate handling strategy ('skip'|'update'|'duplicate').
 * @return array<string,mixed>|WP_Error
 */
function wp_mem_backup_validate_archive_file( string $zip_path, string $duplicate_handling = 'skip' ): array|WP_Error {
	$mode = wp_mem_backup_normalize_duplicate_handling( $duplicate_handling );
	if ( wp_mem_backup_is_error( $mode ) ) {
		return $mode;
	}

	$inspected = wp_mem_backup_inspect_archive_file( $zip_path, true );
	if ( wp_mem_backup_is_error( $inspected ) ) {
		return $inspected;
	}

	$manifest      = $inspected['manifest'];
	$data          = $inspected['data'];
	$digest        = $inspected['entriesDigest'];
	$user_res      = wp_mem_backup_resolve_users( $data['users'] );
	$current_count = wp_mem_backup_current_counts();
	$warnings      = array();

	// Count previously restored items from this same snapshot for duplicate impact preview.
	$matched = array(
		'documents'   => 0,
		'databases'   => 0,
		'records'     => 0,
		'attachments' => 0,
	);
	foreach ( $data['documents'] as $doc ) {
		if ( ! is_array( $doc ) || empty( $doc['id'] ) ) {
			continue;
		}
		$key = $digest . ':doc:' . (int) $doc['id'];
		if ( wp_mem_backup_find_restored_post( $key, (string) ( $doc['postType'] ?? 'page' ) ) > 0 ) {
			++$matched['documents'];
		}
	}
	foreach ( $data['databases'] as $db ) {
		if ( ! is_array( $db ) || empty( $db['id'] ) ) {
			continue;
		}
		if ( wp_mem_backup_find_restored_post( $digest . ':db:' . (int) $db['id'], 'wp_mem_db' ) > 0 ) {
			++$matched['databases'];
		}
	}
	foreach ( $data['records'] as $rec ) {
		if ( ! is_array( $rec ) || empty( $rec['id'] ) ) {
			continue;
		}
		if ( wp_mem_backup_find_restored_post( $digest . ':rec:' . (int) $rec['id'], 'wp_mem_record' ) > 0 ) {
			++$matched['records'];
		}
	}
	foreach ( $data['attachments'] as $att ) {
		if ( ! is_array( $att ) || empty( $att['id'] ) ) {
			continue;
		}
		if ( wp_mem_backup_find_restored_post( $digest . ':att:' . (int) $att['id'], 'attachment' ) > 0 ) {
			++$matched['attachments'];
		}
	}

	$scope           = is_array( $manifest['scope'] ?? null ) ? $manifest['scope'] : wp_mem_backup_scope_descriptor();
	$manifest_omitted = is_array( $manifest['omitted'] ?? null ) ? $manifest['omitted'] : array();
	$user_map        = $user_res['map'];

	$omitted_grants            = 0;
	$omitted_allowed_users     = 0;
	$omitted_resharing         = 0;
	$omitted_initial_grants    = 0;
	$omitted_private_views     = 0;
	$omitted_person_values     = 0;
	$author_fallbacks          = 0;

	foreach ( $data['access'] as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		foreach ( (array) ( $rule['grants'] ?? array() ) as $g ) {
			$old_uid = is_array( $g ) ? (int) ( $g['userId'] ?? 0 ) : 0;
			if ( $old_uid > 0 && ! isset( $user_map[ $old_uid ] ) ) {
				++$omitted_grants;
			}
		}
		foreach ( (array) ( $rule['allowedUserIds'] ?? array() ) as $old_uid ) {
			$old_uid = (int) $old_uid;
			if ( $old_uid > 0 && ! isset( $user_map[ $old_uid ] ) ) {
				++$omitted_allowed_users;
			}
		}
		if ( is_array( $rule['resharingPolicy'] ?? null ) && is_array( $rule['resharingPolicy']['delegates'] ?? null ) ) {
			foreach ( $rule['resharingPolicy']['delegates'] as $del ) {
				$old_uid = is_array( $del ) ? (int) ( $del['userId'] ?? 0 ) : 0;
				if ( $old_uid > 0 && ! isset( $user_map[ $old_uid ] ) ) {
					++$omitted_resharing;
				}
			}
		}
		if ( is_array( $rule['initialAccessPolicy'] ?? null ) && is_array( $rule['initialAccessPolicy']['grants'] ?? null ) ) {
			foreach ( $rule['initialAccessPolicy']['grants'] as $pg ) {
				$old_uid = is_array( $pg ) ? (int) ( $pg['userId'] ?? 0 ) : 0;
				if ( $old_uid > 0 && ! isset( $user_map[ $old_uid ] ) ) {
					++$omitted_initial_grants;
				}
			}
		}
	}

	$person_fields_by_db = array();
	foreach ( $data['databases'] as $db ) {
		if ( ! is_array( $db ) ) {
			continue;
		}
		$old_db_id = (int) ( $db['id'] ?? 0 );
		$author_id = (int) ( $db['authorId'] ?? 0 );
		if ( $author_id > 0 && ! isset( $user_map[ $author_id ] ) ) {
			++$author_fallbacks;
		}
		foreach ( (array) ( $db['schema'] ?? array() ) as $fdef ) {
			if ( is_array( $fdef ) && 'person' === ( $fdef['type'] ?? '' ) && ! empty( $fdef['id'] ) ) {
				$person_fields_by_db[ $old_db_id ][ (string) $fdef['id'] ] = true;
			}
		}
		foreach ( (array) ( $db['views'] ?? array() ) as $view ) {
			if ( is_array( $view ) && 'private' === (string) ( $view['visibility'] ?? 'shared' ) ) {
				$owner_id = (int) ( $view['ownerId'] ?? 0 );
				if ( $owner_id > 0 && ! isset( $user_map[ $owner_id ] ) ) {
					++$omitted_private_views;
				}
			}
		}
	}
	foreach ( $data['documents'] as $doc ) {
		$author_id = is_array( $doc ) ? (int) ( $doc['authorId'] ?? 0 ) : 0;
		if ( $author_id > 0 && ! isset( $user_map[ $author_id ] ) ) {
			++$author_fallbacks;
		}
	}
	foreach ( $data['records'] as $rec ) {
		if ( ! is_array( $rec ) ) {
			continue;
		}
		$author_id = (int) ( $rec['authorId'] ?? 0 );
		if ( $author_id > 0 && ! isset( $user_map[ $author_id ] ) ) {
			++$author_fallbacks;
		}
		$rec_db_id = (int) ( $rec['databaseId'] ?? 0 );
		$pfields   = $person_fields_by_db[ $rec_db_id ] ?? array();
		foreach ( (array) ( $rec['fields'] ?? array() ) as $fid => $val ) {
			if ( ! isset( $pfields[ (string) $fid ] ) ) {
				continue;
			}
			foreach ( (array) $val as $puid ) {
				$puid = is_numeric( $puid ) ? (int) $puid : 0;
				if ( $puid > 0 && ! isset( $user_map[ $puid ] ) ) {
					++$omitted_person_values;
				}
			}
		}
	}
	$warn_public_media_url     = false;
	$warn_private_unavailable  = false;
	$private_storage_protected = true;
	if ( function_exists( 'wp_mem_media_private_storage_status' ) || function_exists( 'wp_mem_media_uses_wpcom_uploads' ) ) {
		$private_storage_protected = wp_mem_backup_private_media_storage_is_protected();
	}
	$uses_wpcom_uploads = function_exists( 'wp_mem_media_uses_wpcom_uploads' ) && wp_mem_media_uses_wpcom_uploads();

	foreach ( $data['attachments'] as $att ) {
		$author_id = is_array( $att ) ? (int) ( $att['authorId'] ?? 0 ) : 0;
		if ( $author_id > 0 && ! isset( $user_map[ $author_id ] ) ) {
			++$author_fallbacks;
		}
		if ( ! is_array( $att ) ) {
			continue;
		}
		$requires_private = wp_mem_backup_attachment_requires_private_storage( $att, $data );
		if ( $requires_private ) {
			if ( empty( $att['isPrivate'] ) ) {
				$warnings[] = array(
					'code'         => 'attachment_privacy_enforced',
					'attachmentId' => (int) ( $att['id'] ?? 0 ),
					'message'      => sprintf(
						'Attachment #%d is marked non-private in the snapshot but belongs to a non-public object; restore will store it in protected private media storage.',
						(int) ( $att['id'] ?? 0 )
					),
				);
			}
			if ( ! $private_storage_protected ) {
				$warn_private_unavailable = true;
			}
		} elseif ( $uses_wpcom_uploads && ! wp_mem_backup_attachment_parent_is_public( $att, $data ) ) {
			$warn_public_media_url = true;
		}
	}

	if ( $warn_private_unavailable ) {
		$warnings[] = array(
			'code'    => 'private_media_storage_unavailable',
			'message' => 'Protected private media storage is not available on this site. Snapshot attachments that require protected storage will fail closed and will not be written to public uploads.',
		);
	}
	if ( $warn_public_media_url && function_exists( 'wp_mem_media_upload_warning' ) ) {
		$upload_warning = wp_mem_media_upload_warning();
		if ( '' !== $upload_warning ) {
			$warnings[] = array(
				'code'    => 'public_media_url',
				'message' => $upload_warning,
			);
		}
	}

	$excluded_links   = (int) ( $manifest_omitted['shareLinks'] ?? 0 );
	$excluded_invites = (int) ( $manifest_omitted['shareInvites'] ?? 0 );
	$excluded_pws     = (int) ( $manifest_omitted['postPasswords'] ?? 0 );
	$omitted_media    = (int) ( $manifest_omitted['mediaFiles'] ?? 0 );
	$excluded_secrets = (int) ( $manifest_omitted['secretMetaEntries'] ?? 0 );

	$omitted_state = array(
		'excludedShareLinks'                    => $excluded_links,
		'excludedShareInvites'                  => $excluded_invites,
		'downgradedPostPasswords'               => $excluded_pws,
		'omittedMediaAtBackup'                  => $omitted_media,
		'excludedSecretMeta'                    => $excluded_secrets,
		'grantsForUnresolvedUsers'              => $omitted_grants,
		'allowedUsersForUnresolvedUsers'        => $omitted_allowed_users,
		'resharingDelegatesForUnresolvedUsers'  => $omitted_resharing,
		'initialAccessGrantsForUnresolvedUsers' => $omitted_initial_grants,
		'privateViewsForUnresolvedUsers'        => $omitted_private_views,
		'personFieldsForUnresolvedUsers'        => $omitted_person_values,
		'authorFallbacks'                       => $author_fallbacks,
		'excludedCategories'                    => is_array( $scope['excluded'] ?? null ) ? $scope['excluded'] : wp_mem_backup_scope_descriptor()['excluded'],
	);

	if ( $excluded_links > 0 || $excluded_invites > 0 ) {
		$warnings[] = array(
			'code'    => 'omitted_share_tokens',
			'message' => sprintf(
				'Snapshot intentionally omits %d share link token(s) and %d pending invitation(s) as authentication secrets; re-issue them after restore.',
				$excluded_links,
				$excluded_invites
			),
		);
	}
	if ( $excluded_pws > 0 ) {
		$warnings[] = array(
			'code'    => 'omitted_post_passwords',
			'message' => sprintf(
				'Snapshot excluded post passwords on %d item(s); affected items will restore conservatively as private.',
				$excluded_pws
			),
		);
	}
	if ( $omitted_media > 0 ) {
		$warnings[] = array(
			'code'    => 'omitted_media_files',
			'message' => sprintf(
				'%d attachment file(s) could not be packaged when the snapshot was created and are omitted from this archive.',
				$omitted_media
			),
		);
	}
	if ( ! empty( $user_res['unresolved'] ) ) {
		$detail_parts = array();
		if ( $omitted_grants > 0 ) {
			$detail_parts[] = sprintf( '%d grant(s)', $omitted_grants );
		}
		if ( $omitted_resharing > 0 ) {
			$detail_parts[] = sprintf( '%d resharing delegate(s)', $omitted_resharing );
		}
		if ( $omitted_initial_grants > 0 ) {
			$detail_parts[] = sprintf( '%d initial-access grant(s)', $omitted_initial_grants );
		}
		if ( $omitted_private_views > 0 ) {
			$detail_parts[] = sprintf( '%d private view(s)', $omitted_private_views );
		}
		if ( $omitted_person_values > 0 ) {
			$detail_parts[] = sprintf( '%d person field value(s)', $omitted_person_values );
		}
		$detail_suffix = ! empty( $detail_parts ) ? ' Omitted on restore: ' . implode( ', ', $detail_parts ) . '.' : '';
		$warnings[] = array(
			'code'    => 'unresolved_identities',
			'message' => sprintf(
				'%d user account(s) from the snapshot do not exist on this site. Authors will fall back to the restoring administrator; access grants, private views and person values for missing users will be conservatively omitted.%s',
				count( $user_res['unresolved'] ),
				$detail_suffix
			),
		);
	}

	$total_existing = $current_count['pages'] + $current_count['posts'] + $current_count['databases'] + $current_count['records'];
	if ( $total_existing > 0 ) {
		$warnings[] = array(
			'code'    => 'target_not_empty',
			'message' => sprintf(
				'Target site already contains %d pages/posts and %d databases. Review duplicate handling (%s) and back up the target site before restoring.',
				$current_count['pages'] + $current_count['posts'],
				$current_count['databases'],
				$mode
			),
		);
	}

	$user_id            = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$confirmation_token = wp_mem_backup_issue_confirmation_token( $user_id, $digest, $mode );
	$phrase             = wp_mem_backup_confirmation_phrase( $digest );

	$total_items   = count( $data['documents'] ) + count( $data['databases'] ) + count( $data['records'] ) + count( $data['attachments'] );
	$total_matched = $matched['documents'] + $matched['databases'] + $matched['records'] + $matched['attachments'];

	$impact = array(
		'duplicateHandling' => $mode,
		'wouldCreate'       => 'duplicate' === $mode ? $total_items : max( 0, $total_items - $total_matched ),
		'wouldUpdate'       => 'update' === $mode ? $total_matched : 0,
		'wouldSkip'         => 'skip' === $mode ? $total_matched : 0,
		'existingMatches'   => $matched,
	);

	return array(
		'valid'                  => true,
		'format'                 => (string) $manifest['format'],
		'schemaVersion'          => (int) $manifest['schemaVersion'],
		'snapshotId'             => (string) ( $manifest['snapshotId'] ?? '' ),
		'label'                  => (string) ( $manifest['label'] ?? '' ),
		'createdAt'              => (string) ( $manifest['createdAt'] ?? '' ),
		'sourceSite'             => is_array( $manifest['site'] ?? null ) ? $manifest['site'] : array(),
		'entriesDigest'          => $digest,
		'archiveBytes'           => $inspected['archiveBytes'],
		'uncompressedBytes'      => $inspected['uncompressedBytes'],
		'entryCount'             => $inspected['entryCount'],
		'counts'                 => $inspected['counts'],
		'currentWorkspaceCounts' => $current_count,
		'scope'                  => $scope,
		'omittedState'           => $omitted_state,
		'resolvedUsers'          => $user_res['resolved'],
		'unresolvedIdentities'   => $user_res['unresolved'],
		'impact'                 => $impact,
		'warnings'               => $warnings,
		'confirmationToken'      => $confirmation_token,
		'confirmationPhrase'     => $phrase,
	);
}

/**
 * Parse and normalize an HTTP/HTTPS base URL for strict origin and path matching.
 *
 * @param string $url Candidate base URL.
 * @return array{scheme:string,host:string,port:int,path:string}|null
 */
function wp_mem_backup_normalize_base_url( string $url ): ?array {
	$trimmed = trim( $url );
	if ( '' === $trimmed ) {
		return null;
	}
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $trimmed ) : parse_url( $trimmed );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return null;
	}
	$scheme = strtolower( (string) $parts['scheme'] );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return null;
	}
	$host = strtolower( (string) $parts['host'] );
	$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
	$path = isset( $parts['path'] ) && '' !== (string) $parts['path'] ? (string) $parts['path'] : '/';
	$path = '/' . trim( $path, '/' );
	if ( '/' !== $path ) {
		$path .= '/';
	}
	return array(
		'scheme' => $scheme,
		'host'   => $host,
		'port'   => $port,
		'path'   => $path,
	);
}

/**
 * Check whether a parsed absolute URL belongs strictly to a recognized source base URL.
 *
 * Returns the path relative to the base (e.g. '', 'wp-admin/admin.php', 'slug/'),
 * or null if scheme, host, port or base path prefix does not match.
 *
 * @param array<string,mixed> $parsed Parsed candidate URL.
 * @param array{scheme:string,host:string,port:int,path:string} $base Normalized base URL.
 */
function wp_mem_backup_url_matches_base( array $parsed, array $base ): ?string {
	$scheme = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
	$host   = strtolower( (string) ( $parsed['host'] ?? '' ) );
	if ( $scheme !== $base['scheme'] || $host !== $base['host'] ) {
		return null;
	}
	$port = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );
	if ( $port !== $base['port'] ) {
		return null;
	}
	$path = isset( $parsed['path'] ) && '' !== (string) $parsed['path'] ? (string) $parsed['path'] : '/';
	if ( '/' === $base['path'] ) {
		return ltrim( $path, '/' );
	}
	$base_no_slash = rtrim( $base['path'], '/' );
	if ( $path === $base_no_slash || $path === $base['path'] ) {
		return '';
	}
	if ( 0 === strpos( $path, $base['path'] ) ) {
		return substr( $path, strlen( $base['path'] ) );
	}
	return null;
}

/**
 * Collect normalized source site base URLs from manifest metadata and fallback permalinks.
 *
 * @param array<string,mixed> $manifest Snapshot manifest.
 * @param array<string,mixed> $data     Decoded snapshot payloads.
 * @return array<int,array{scheme:string,host:string,port:int,path:string,kind:string}>
 */
function wp_mem_backup_collect_source_bases( array $manifest, array $data = array() ): array {
	$site       = is_array( $manifest['site'] ?? null ) ? $manifest['site'] : array();
	$candidates = array();
	foreach ( array( 'workspaceUrl' => 'workspace', 'url' => 'home', 'siteUrl' => 'site', 'adminUrl' => 'admin' ) as $key => $kind ) {
		if ( ! empty( $site[ $key ] ) && is_string( $site[ $key ] ) ) {
			$candidates[] = array( 'url' => $site[ $key ], 'kind' => $kind );
		}
	}

	// Fallback for minimal snapshots lacking site.url: derive origin from document permalinks or attachment URLs.
	if ( empty( $candidates ) ) {
		foreach ( (array) ( $data['documents'] ?? array() ) as $doc ) {
			if ( is_array( $doc ) && ! empty( $doc['permalink'] ) && is_string( $doc['permalink'] ) ) {
				$p = function_exists( 'wp_parse_url' ) ? wp_parse_url( $doc['permalink'] ) : parse_url( $doc['permalink'] );
				if ( is_array( $p ) && ! empty( $p['scheme'] ) && ! empty( $p['host'] ) ) {
					$origin       = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . '/';
					$candidates[] = array( 'url' => $origin, 'kind' => 'home' );
					break;
				}
			}
		}
	}

	$bases = array();
	$seen  = array();
	foreach ( $candidates as $cand ) {
		$norm = wp_mem_backup_normalize_base_url( $cand['url'] );
		if ( null === $norm ) {
			continue;
		}
		$dedupe = $norm['scheme'] . '://' . $norm['host'] . ':' . $norm['port'] . $norm['path'] . '|' . $cand['kind'];
		if ( isset( $seen[ $dedupe ] ) ) {
			continue;
		}
		$seen[ $dedupe ] = true;
		$norm['kind']    = $cand['kind'];
		$bases[]         = $norm;
	}

	// Match more specific base paths (e.g. /wp-admin/ or /subsite/) before shorter prefixes.
	usort(
		$bases,
		static fn( array $a, array $b ): int => strlen( $b['path'] ) <=> strlen( $a['path'] )
	);

	return $bases;
}

/**
 * Remap a single URL or relative workspace reference to the target site while leaving
 * unrecognized external URLs completely untouched.
 *
 * @param string              $raw_url Raw URL or relative reference.
 * @param array<string,mixed> $maps    Remapping tables (posts, databases, attachments, urls, sourceBases, targetUrls).
 */
function wp_mem_backup_remap_url( string $raw_url, array $maps ): string {
	if ( '' === $raw_url ) {
		return $raw_url;
	}

	$amp_entity = '';
	if ( false !== strpos( $raw_url, '&#038;' ) ) {
		$amp_entity = '&#038;';
	} elseif ( false !== strpos( $raw_url, '&amp;' ) ) {
		$amp_entity = '&amp;';
	}
	$url = '' !== $amp_entity ? str_replace( array( '&#038;', '&amp;' ), '&', $raw_url ) : $raw_url;

	$finalize = static function ( string $next ) use ( $amp_entity ): string {
		return '' !== $amp_entity ? str_replace( '&', $amp_entity, $next ) : $next;
	};

	$post_map     = $maps['posts'] ?? array();
	$db_map       = $maps['databases'] ?? array();
	$url_map      = $maps['urls'] ?? array();
	$source_bases = $maps['sourceBases'] ?? array();
	$target_urls  = $maps['targetUrls'] ?? array();

	$target_home      = rtrim( (string) ( $target_urls['home'] ?? ( function_exists( 'home_url' ) ? home_url( '/' ) : '' ) ), '/' ) . '/';
	$target_workspace = rtrim( (string) ( $target_urls['workspace'] ?? ( function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : $target_home ) ), '/' ) . '/';
	$target_admin     = rtrim( (string) ( $target_urls['admin'] ?? ( function_exists( 'admin_url' ) ? admin_url( '/' ) : ( '/' !== $target_home ? rtrim( $target_home, '/' ) . '/wp-admin/' : '/wp-admin/' ) ) ), '/' ) . '/';

	// Helper to remap a workspace hash fragment (#/read/N, #/edit/N, #/database/N[/view]).
	$remap_route_fragment = static function ( string $fragment ) use ( $post_map, $db_map ): ?string {
		if ( 1 === preg_match( '~^/(read|edit)/(\d+)((?:[/?#].*)?)$~', $fragment, $m ) ) {
			$old = (int) $m[2];
			if ( isset( $post_map[ $old ] ) ) {
				return '/' . $m[1] . '/' . (int) $post_map[ $old ] . ( $m[3] ?? '' );
			}
			return null;
		}
		if ( 1 === preg_match( '~^/database/(\d+)((?:/[a-zA-Z0-9_-]+)?(?:[?#].*)?)$~', $fragment, $m ) ) {
			$old = (int) $m[1];
			if ( isset( $db_map[ $old ] ) ) {
				return '/database/' . (int) $db_map[ $old ] . ( $m[2] ?? '' );
			}
			return null;
		}
		return null;
	};

	// Exact URL map lookup (attachment URLs and document permalinks), with optional non-route #fragment.
	if ( ! empty( $url_map ) ) {
		if ( isset( $url_map[ $url ] ) ) {
			return $finalize( $url_map[ $url ] );
		}
		$hash_pos = strpos( $url, '#' );
		$base_url = false !== $hash_pos ? substr( $url, 0, $hash_pos ) : $url;
		$frag     = false !== $hash_pos ? substr( $url, $hash_pos ) : '';
		if ( '' !== $frag && 0 !== strpos( $frag, '#/' ) ) {
			if ( isset( $url_map[ $base_url ] ) ) {
				return $finalize( $url_map[ $base_url ] . $frag );
			}
			$alt_base = '/' === substr( $base_url, -1 ) ? rtrim( $base_url, '/' ) : $base_url . '/';
			if ( isset( $url_map[ $alt_base ] ) ) {
				return $finalize( $url_map[ $alt_base ] . $frag );
			}
		} elseif ( '' === $frag ) {
			$alt_base = '/' === substr( $url, -1 ) ? rtrim( $url, '/' ) : $url . '/';
			if ( isset( $url_map[ $alt_base ] ) ) {
				return $finalize( $url_map[ $alt_base ] );
			}
		}
	}

	// Relative internal workspace references (no scheme/authority).
	if ( 0 === strpos( $url, '#/' ) ) {
		$remapped_frag = $remap_route_fragment( substr( $url, 1 ) );
		return null !== $remapped_frag ? $finalize( '#' . $remapped_frag ) : $raw_url;
	}
	if ( 1 !== preg_match( '/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $url ) && 0 !== strpos( $url, '//' ) ) {
		$parsed_rel = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
		if ( is_array( $parsed_rel ) ) {
			$rel_path = (string) ( $parsed_rel['path'] ?? '' );
			$rel_q    = (string) ( $parsed_rel['query'] ?? '' );
			$rel_frag = (string) ( $parsed_rel['fragment'] ?? '' );
			if ( '' !== $rel_frag && 0 === strpos( $rel_frag, '/' ) ) {
				$remapped_frag = $remap_route_fragment( $rel_frag );
				if ( null !== $remapped_frag ) {
					$out = $rel_path . ( '' !== $rel_q ? '?' . $rel_q : '' ) . '#' . $remapped_frag;
					return $finalize( $out );
				}
			}
			if ( '' !== $rel_q && in_array( ltrim( $rel_path, '/' ), array( '', 'index.php' ), true ) ) {
				$changed = false;
				$next_q  = (string) preg_replace_callback(
					'/(^|&)(page_id|p)=(\d+)(?=&|$)/',
					static function ( array $m ) use ( $post_map, &$changed ): string {
						$old = (int) $m[3];
						if ( isset( $post_map[ $old ] ) ) {
							$changed = true;
							return $m[1] . $m[2] . '=' . (int) $post_map[ $old ];
						}
						return $m[0];
					},
					$rel_q
				);
				if ( $changed ) {
					$out = $rel_path . '?' . $next_q . ( '' !== $rel_frag ? '#' . $rel_frag : '' );
					return $finalize( $out );
				}
			}
		}
		return $raw_url;
	}

	// Absolute HTTP(S) URL: ONLY remap when matching a recognized source site base.
	if ( empty( $source_bases ) ) {
		return $raw_url;
	}
	$parsed = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
	if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
		return $raw_url;
	}

	$matched_base = null;
	$subpath      = null;
	foreach ( $source_bases as $base ) {
		$candidate_sub = wp_mem_backup_url_matches_base( $parsed, $base );
		if ( null !== $candidate_sub ) {
			$matched_base = $base;
			$subpath      = $candidate_sub;
			break;
		}
	}
	if ( null === $matched_base || null === $subpath ) {
		// External URL: preserve completely untouched.
		return $raw_url;
	}

	$query    = (string) ( $parsed['query'] ?? '' );
	$fragment = (string) ( $parsed['fragment'] ?? '' );

	// 3a. Resized attachment variant on source origin (e.g. diagram-300x200.png -> target original URL).
	if ( '' !== $subpath && ! empty( $url_map ) ) {
		$no_qf     = (string) preg_replace( '/[?#].*$/', '', $url );
		$unresized = preg_replace( '/-\d+x\d+(?=\.[a-zA-Z0-9]+$)/', '', $no_qf );
		if ( is_string( $unresized ) && $unresized !== $no_qf && isset( $url_map[ $unresized ] ) ) {
			return $finalize( $url_map[ $unresized ] );
		}
	}

	// 3b. Workspace hash routes (#/read/N, #/edit/N, #/database/N[/view]) on source workspace or wp-admin.
	if ( '' !== $fragment && 0 === strpos( $fragment, '/' ) ) {
		$remapped_frag = $remap_route_fragment( $fragment );
		if ( null !== $remapped_frag ) {
			$is_admin_workspace = ( 'admin' === ( $matched_base['kind'] ?? '' ) && 'admin.php' === $subpath )
				|| 'wp-admin/admin.php' === $subpath;
			if ( $is_admin_workspace && '' !== $target_admin ) {
				$rebuilt = $target_admin . 'admin.php' . ( '' !== $query ? '?' . $query : '' ) . '#' . $remapped_frag;
				return $finalize( $rebuilt );
			}
			if ( in_array( $subpath, array( '', 'index.php' ), true ) && '/' !== $target_workspace ) {
				$rebuilt = $target_workspace . ( '' !== $query ? '?' . $query : '' ) . '#' . $remapped_frag;
				return $finalize( $rebuilt );
			}
		}
	}

	// 3c. Native WordPress editor link (wp-admin/post.php?post=N&action=edit).
	$is_post_edit = ( 'admin' === ( $matched_base['kind'] ?? '' ) && 'post.php' === $subpath )
		|| 'wp-admin/post.php' === $subpath;
	if ( $is_post_edit && '' !== $query && '' !== $target_admin ) {
		$changed = false;
		$next_q  = (string) preg_replace_callback(
			'/(^|&)(post)=(\d+)(?=&|$)/',
			static function ( array $m ) use ( $post_map, &$changed ): string {
				$old = (int) $m[3];
				if ( isset( $post_map[ $old ] ) ) {
					$changed = true;
					return $m[1] . $m[2] . '=' . (int) $post_map[ $old ];
				}
				return $m[0];
			},
			$query
		);
		if ( $changed ) {
			$rebuilt = $target_admin . 'post.php?' . $next_q . ( '' !== $fragment ? '#' . $fragment : '' );
			return $finalize( $rebuilt );
		}
	}

	// 3d. Query-string page/post link (?page_id=N or ?p=N) at source site root or index.php.
	if ( in_array( $subpath, array( '', 'index.php' ), true ) && '' !== $query && '/' !== $target_home ) {
		$changed = false;
		$next_q  = (string) preg_replace_callback(
			'/(^|&)(page_id|p)=(\d+)(?=&|$)/',
			static function ( array $m ) use ( $post_map, &$changed ): string {
				$old = (int) $m[3];
				if ( isset( $post_map[ $old ] ) ) {
					$changed = true;
					return $m[1] . $m[2] . '=' . (int) $post_map[ $old ];
				}
				return $m[0];
			},
			$query
		);
		if ( $changed ) {
			$prefix  = 'index.php' === $subpath ? $target_home . 'index.php' : $target_home;
			$rebuilt = $prefix . '?' . $next_q . ( '' !== $fragment ? '#' . $fragment : '' );
			return $finalize( $rebuilt );
		}
	}

	return $raw_url;
}


function wp_mem_backup_note_anchor( mixed $anchor, int $comment_id ): array {
	if ( ! is_array( $anchor ) || ! is_string( $anchor['quote'] ?? null ) || '' === trim( $anchor['quote'] ) ) {
		return array();
	}
	$clean = array(
		'coreNoteId'            => $comment_id,
		'quote'                 => sanitize_text_field( $anchor['quote'] ),
		'reopenedWithoutMarker' => ! empty( $anchor['reopenedWithoutMarker'] ),
	);
	foreach ( array( 'blockId', 'blockPath', 'blockName', 'attributeKey' ) as $key ) {
		if ( is_string( $anchor[ $key ] ?? null ) ) {
			$clean[ $key ] = sanitize_text_field( $anchor[ $key ] );
		}
	}
	if ( isset( $anchor['blockIndex'] ) && is_numeric( $anchor['blockIndex'] ) ) {
		$clean['blockIndex'] = max( 0, (int) $anchor['blockIndex'] );
	}
	foreach ( array( 'prefix', 'suffix' ) as $side ) {
		if ( is_string( $anchor[ $side ] ?? null ) ) {
			$clean[ $side ] = wp_mem_core_notes_sanitize_context( $anchor[ $side ], $side );
		}
	}
	return $clean;
}

/**
 * Recursively remap block attributes and HTML references inside parsed Gutenberg blocks.
 *
 * @param array<int,array<string,mixed>> $blocks     Parsed blocks.
 * @param array<string,mixed>            $maps       Remapping tables.
 * @return array<int,array<string,mixed>>
 */
function wp_mem_backup_remap_blocks( array $blocks, array $maps ): array {
	$att_map  = $maps['attachments'] ?? array();
	$post_map = $maps['posts'] ?? array();
	$db_map   = $maps['databases'] ?? array();

	foreach ( $blocks as &$block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		$note_id = $attrs['metadata']['noteId'] ?? null;
		if ( is_numeric( $note_id ) && isset( $maps['notes'][ (int) $note_id ] ) ) {
			$attrs['metadata']['noteId'] = (int) $maps['notes'][ (int) $note_id ];
		}

		if ( in_array( $name, array( 'core/image', 'core/file', 'core/audio', 'core/video', 'core/cover' ), true ) ) {
			if ( isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) && isset( $att_map[ (int) $attrs['id'] ] ) ) {
				$attrs['id'] = (int) $att_map[ (int) $attrs['id'] ];
			}
			if ( isset( $attrs['href'] ) && is_string( $attrs['href'] ) ) {
				$attrs['href'] = wp_mem_backup_remap_url( $attrs['href'], $maps );
			}
			if ( isset( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
				$attrs['url'] = wp_mem_backup_remap_url( $attrs['url'], $maps );
			}
		} elseif ( 'core/media-text' === $name ) {
			if ( isset( $attrs['mediaId'] ) && is_numeric( $attrs['mediaId'] ) && isset( $att_map[ (int) $attrs['mediaId'] ] ) ) {
				$attrs['mediaId'] = (int) $att_map[ (int) $attrs['mediaId'] ];
			}
			if ( isset( $attrs['mediaLink'] ) && is_string( $attrs['mediaLink'] ) ) {
				$attrs['mediaLink'] = wp_mem_backup_remap_url( $attrs['mediaLink'], $maps );
			}
		} elseif ( 'core/gallery' === $name ) {
			if ( isset( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) {
				$attrs['ids'] = array_map(
					static fn( $id ) => ( is_numeric( $id ) && isset( $att_map[ (int) $id ] ) ) ? (int) $att_map[ (int) $id ] : $id,
					$attrs['ids']
				);
			}
		} elseif ( 'core/navigation-link' === $name ) {
			if ( isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) && isset( $post_map[ (int) $attrs['id'] ] ) ) {
				$new_id      = (int) $post_map[ (int) $attrs['id'] ];
				$attrs['id'] = $new_id;
				if ( isset( $attrs['url'] ) && is_string( $attrs['url'] ) && '' !== $attrs['url'] ) {
					$remapped_url = wp_mem_backup_remap_url( $attrs['url'], $maps );
					$attrs['url'] = ( $remapped_url !== $attrs['url'] )
						? $remapped_url
						: ( function_exists( 'get_permalink' ) ? (string) get_permalink( $new_id ) : $remapped_url );
				} elseif ( function_exists( 'get_permalink' ) ) {
					$attrs['url'] = (string) get_permalink( $new_id );
				}
			} elseif ( isset( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
				$attrs['url'] = wp_mem_backup_remap_url( $attrs['url'], $maps );
			}
		} elseif ( 'wp-mem/database' === $name ) {
			if ( isset( $attrs['databaseId'] ) && is_numeric( $attrs['databaseId'] ) && isset( $db_map[ (int) $attrs['databaseId'] ] ) ) {
				$attrs['databaseId'] = (int) $db_map[ (int) $attrs['databaseId'] ];
			}
		} else {
			foreach ( array( 'url', 'href' ) as $url_attr ) {
				if ( isset( $attrs[ $url_attr ] ) && is_string( $attrs[ $url_attr ] ) ) {
					$attrs[ $url_attr ] = wp_mem_backup_remap_url( $attrs[ $url_attr ], $maps );
				}
			}
		}

		$block['attrs'] = $attrs;

		if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) && '' !== $block['innerHTML'] ) {
			$block['innerHTML'] = wp_mem_backup_remap_string_references( $block['innerHTML'], $maps );
		}
		if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
			foreach ( $block['innerContent'] as $idx => $piece ) {
				if ( is_string( $piece ) && '' !== $piece ) {
					$block['innerContent'][ $idx ] = wp_mem_backup_remap_string_references( $piece, $maps );
				}
			}
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$block['innerBlocks'] = wp_mem_backup_remap_blocks( $block['innerBlocks'], $maps );
		}
	}
	unset( $block );

	return $blocks;
}

/**
 * Remap attachment URLs, recognized internal workspace/WordPress links and CSS attachment
 * classes in HTML/text while preserving external URLs untouched.
 *
 * @param array<string,mixed> $maps    Remapping tables.
 */
function wp_mem_backup_remap_string_references( string $content, array $maps ): string {
	if ( '' === $content ) {
		return $content;
	}
	$att_map = $maps['attachments'] ?? array();

	if ( ! empty( $maps['notes'] ) && str_contains( $content, 'wp-note' ) ) {
		$html = new WP_HTML_Tag_Processor( $content );
		while ( $html->next_tag( array( 'tag_name' => 'MARK', 'class_name' => 'wp-note' ) ) ) {
			$old_id = $html->get_attribute( 'data-id' );
			if ( is_numeric( $old_id ) && isset( $maps['notes'][ (int) $old_id ] ) ) {
				$html->set_attribute( 'data-id', (string) $maps['notes'][ (int) $old_id ] );
			}
		}
		$content = $html->get_updated_html();
	}

	$pattern = '/(?P<abs>https?:\/\/[^\s"\'<>()]+)|(?P<rel>(?:(?<=["\'(\s\[])|^)(?:\/wp-admin\/admin\.php\?[^\s"\'<>()]*#\/(?:read|edit|database)\/\d+[^\s"\'<>()]*|\/?(?:index\.php)?\?(?:[^\s"\'<>()#]*&)?(?:page_id|p)=\d+[^\s"\'<>()]*|#\/(?:read|edit|database)\/\d+(?:\/[a-zA-Z0-9_-]+)?))/';
	$content = (string) preg_replace_callback(
		$pattern,
		static function ( array $m ) use ( $maps ): string {
			$raw      = $m[0];
			$trailing = '';
			// Preserve trailing sentence punctuation in plain text (e.g. "See https://... .").
			if ( 1 === preg_match( '/([.,;:!?]+)$/', $raw, $pm ) ) {
				$trailing = $pm[1];
				$raw      = substr( $raw, 0, -strlen( $trailing ) );
			}
			return wp_mem_backup_remap_url( $raw, $maps ) . $trailing;
		},
		$content
	);

	// Replace wp-image-<oldId> classes safely in a single pass.
	if ( ! empty( $att_map ) ) {
		$content = (string) preg_replace_callback(
			'/\bwp-image-(\d+)\b/',
			static function ( array $m ) use ( $att_map ): string {
				$old = (int) $m[1];
				return isset( $att_map[ $old ] ) ? 'wp-image-' . (int) $att_map[ $old ] : $m[0];
			},
			$content
		);
	}

	return $content;
}

/**
 * Remap content using WordPress core's block parser/serializer when blocks are present.
 *
 * @param string              $content Raw post_content.
 * @param array<string,mixed> $maps    Remapping tables.
 */
function wp_mem_backup_remap_post_content( string $content, array $maps ): string {
	if ( '' === $content ) {
		return $content;
	}
	if ( function_exists( 'has_blocks' ) && function_exists( 'parse_blocks' ) && function_exists( 'serialize_blocks' ) && has_blocks( $content ) ) {
		$blocks  = parse_blocks( $content );
		$remapped = wp_mem_backup_remap_blocks( $blocks, $maps );
		return serialize_blocks( $remapped );
	}
	return wp_mem_backup_remap_string_references( $content, $maps );
}

/**
 * Execute a validated, explicitly confirmed workspace restore with remapping and safe retry support.
 *
 * @param string $zip_path Path to snapshot ZIP file.
 * @param array{confirm?:bool,confirmationToken?:string,duplicateHandling?:string} $options Restore options.
 * @return array<string,mixed>|WP_Error
 */
function wp_mem_backup_restore_archive_file( string $zip_path, array $options = array() ): array|WP_Error {
	if ( ! wp_mem_backup_can_manage() ) {
		return wp_mem_backup_error( 'wp_mem_backup_forbidden', 'Only workspace administrators can restore snapshots.', 403 );
	}
	if ( ! current_user_can( 'edit_pages' ) || ! current_user_can( 'upload_files' ) ) {
		return wp_mem_backup_error( 'wp_mem_backup_forbidden', 'Restoring snapshots requires page editing and media upload capabilities.', 403 );
	}

	$duplicate_handling = wp_mem_backup_normalize_duplicate_handling( $options['duplicateHandling'] ?? 'skip' );
	if ( wp_mem_backup_is_error( $duplicate_handling ) ) {
		return $duplicate_handling;
	}

	// Always validate the archive completely BEFORE checking confirmation or writing anything.
	$inspected = wp_mem_backup_inspect_archive_file( $zip_path, true );
	if ( wp_mem_backup_is_error( $inspected ) ) {
		return $inspected;
	}

	$manifest = $inspected['manifest'];
	$data     = $inspected['data'];
	$media    = $inspected['media'];
	$digest   = $inspected['entriesDigest'];
	$operator = (int) get_current_user_id();

	if ( empty( $options['confirm'] ) || true !== $options['confirm'] ) {
		return wp_mem_backup_error(
			'wp_mem_confirmation_required',
			'Explicit confirmation (confirm=true and a valid confirmationToken from validation) is required before restoring.',
			400
		);
	}
	$token_check = wp_mem_backup_verify_confirmation_token(
		(string) ( $options['confirmationToken'] ?? '' ),
		$operator,
		$digest,
		$duplicate_handling,
		true
	);
	if ( wp_mem_backup_is_error( $token_check ) ) {
		return $token_check;
	}

	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$user_res       = wp_mem_backup_resolve_users( $data['users'] );
	$user_map       = $user_res['map'];
	$unresolved     = $user_res['unresolved'];
	$att_map        = array();
	$page_map       = array();
	$db_map         = array();
	$record_map     = array();
	$comment_map    = array();
	$url_map        = array();
	$partial_errors = array();
	$warnings       = array();
	$interrupted    = false;

	$restored = array(
		'pages'       => 0,
		'posts'       => 0,
		'databases'   => 0,
		'records'     => 0,
		'attachments' => 0,
		'comments'    => 0,
		'grants'      => 0,
		'settings'    => 0,
	);
	$skipped = array(
		'pages'       => 0,
		'posts'       => 0,
		'databases'   => 0,
		'records'     => 0,
		'attachments' => 0,
	);
	$updated = array(
		'pages'       => 0,
		'posts'       => 0,
		'databases'   => 0,
		'records'     => 0,
		'attachments' => 0,
	);

	$snapshot_id = (string) ( $manifest['snapshotId'] ?? '' );
	$started_at  = gmdate( 'c' );

	// Persist in-progress marker for operator diagnostics and interrupted-restore visibility.
	update_option(
		WP_MEM_BACKUP_LAST_RESTORE_OPTION,
		array(
			'status'            => 'in_progress',
			'snapshotId'        => $snapshot_id,
			'entriesDigest'     => $digest,
			'duplicateHandling' => $duplicate_handling,
			'startedAt'         => $started_at,
			'operatorId'        => $operator,
		),
		false
	);

	// Helper to allow deterministic test interruption simulation via standard WP filter.
	$check_step_error = static function ( string $phase, int $source_id ): mixed {
		if ( ! function_exists( 'apply_filters' ) ) {
			return null;
		}
		$err = apply_filters( 'wp_mem_backup_restore_step_error', null, $phase, $source_id );
		return ( $err instanceof WP_Error ) ? $err : null;
	};

	$resolve_author = static function ( int $old_author_id ) use ( $user_map, $operator, &$warnings ): int {
		if ( $old_author_id > 0 && isset( $user_map[ $old_author_id ] ) ) {
			return (int) $user_map[ $old_author_id ];
		}
		if ( $old_author_id > 0 ) {
			$warnings[] = array(
				'code'         => 'author_fallback',
				'sourceUserId' => $old_author_id,
				'message'      => sprintf( 'Source author #%d was not found; assigned to operator #%d.', $old_author_id, $operator ),
			);
		}
		return $operator;
	};

	// Phase 1: Restore attachments and media bytes.
	$uses_wpcom_uploads   = function_exists( 'wp_mem_media_uses_wpcom_uploads' ) && wp_mem_media_uses_wpcom_uploads();
	$warned_hosted_public = false;
	foreach ( $data['attachments'] as $att ) {
		if ( ! is_array( $att ) || empty( $att['id'] ) ) {
			continue;
		}
		$old_id = (int) $att['id'];
		$step_error = $check_step_error( 'attachments', $old_id );
		if ( $step_error instanceof WP_Error ) {
			$partial_errors[] = array(
				'phase'    => 'attachments',
				'sourceId' => $old_id,
				'code'     => $step_error->get_error_code(),
				'message'  => $step_error->get_error_message(),
			);
			$interrupted = true;
			break;
		}

		$source_key      = $digest . ':att:' . $old_id;
		$existing_id     = 'duplicate' !== $duplicate_handling ? wp_mem_backup_find_restored_post( $source_key, 'attachment' ) : 0;
		$restore_private = wp_mem_backup_attachment_requires_private_storage( $att, $data );

		// Never reuse an existing public attachment for an entry that must be private
		// unless it is already privately stored or migrates cleanly into private storage.
		if ( $existing_id > 0 && $restore_private ) {
			$already_private = function_exists( 'wp_mem_media_is_private_stored' ) && wp_mem_media_is_private_stored( $existing_id );
			if ( ! $already_private ) {
				$existing_post = get_post( $existing_id );
				$migrated      = ( $existing_post instanceof WP_Post && function_exists( 'wp_mem_media_migrate_attachment_to_private' ) )
					? wp_mem_media_migrate_attachment_to_private( $existing_post )
					: array( 'migrated' => false );
				if ( empty( $migrated['migrated'] ) || ! function_exists( 'wp_mem_media_is_private_stored' ) || ! wp_mem_media_is_private_stored( $existing_id ) ) {
					$partial_errors[] = array(
						'phase'    => 'attachments',
						'sourceId' => $old_id,
						'code'     => 'wp_mem_private_media_migration_failed',
						'message'  => sprintf( 'Existing attachment #%d could not be migrated into protected private storage; refused to reuse public attachment.', $existing_id ),
					);
					continue;
				}
				if ( ! empty( $migrated['oldUrl'] ) && ! empty( $migrated['newUrl'] ) ) {
					$url_map[ (string) $migrated['oldUrl'] ] = (string) $migrated['newUrl'];
				}
			}
		}

		if ( $existing_id > 0 && 'skip' === $duplicate_handling ) {
			$att_map[ $old_id ] = $existing_id;
			if ( ! empty( $att['originalUrl'] ) ) {
				$url_map[ (string) $att['originalUrl'] ] = (string) wp_get_attachment_url( $existing_id );
			}
			++$skipped['attachments'];
			continue;
		}

		$mpath = (string) $att['archivePath'];
		$bytes = $media[ $mpath ] ?? '';
		$fname = sanitize_file_name( (string) ( $att['filename'] ?? basename( $mpath ) ) );
		$mime  = wp_mem_backup_verify_media_bytes( $fname, $bytes );
		if ( null === $mime ) {
			$partial_errors[] = array(
				'phase'    => 'attachments',
				'sourceId' => $old_id,
				'code'     => 'wp_mem_unsafe_media',
				'message'  => sprintf( 'Attachment #%d (%s) failed safe media verification.', $old_id, $fname ),
			);
			continue;
		}

		if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
			wp_update_post(
				array(
					'ID'           => $existing_id,
					'post_title'   => wp_slash( (string) ( $att['title'] ?? $fname ) ),
					'post_excerpt' => wp_slash( (string) ( $att['caption'] ?? '' ) ),
					'post_content' => wp_slash( (string) ( $att['description'] ?? '' ) ),
				)
			);
			if ( isset( $att['altText'] ) ) {
				update_post_meta( $existing_id, '_wp_attachment_image_alt', wp_slash( (string) $att['altText'] ) );
			}
			$att_map[ $old_id ] = $existing_id;
			if ( ! empty( $att['originalUrl'] ) ) {
				$url_map[ (string) $att['originalUrl'] ] = (string) wp_get_attachment_url( $existing_id );
			}
			++$updated['attachments'];
			continue;
		}

		$do_restore_att  = static function () use ( $fname, $bytes, $mime, $att, $resolve_author ): mixed {
			$uploaded = wp_upload_bits( $fname, null, $bytes );
			if ( ! is_array( $uploaded ) || ! empty( $uploaded['error'] ) || empty( $uploaded['file'] ) ) {
				return new WP_Error(
					'wp_mem_media_write_failed',
					(string) ( $uploaded['error'] ?? 'Could not write restored attachment file.' )
				);
			}

			$new_att_id = wp_insert_attachment(
				array(
					'post_mime_type' => $mime,
					'post_title'     => wp_slash( (string) ( $att['title'] ?? $fname ) ),
					'post_excerpt'   => wp_slash( (string) ( $att['caption'] ?? '' ) ),
					'post_content'   => wp_slash( (string) ( $att['description'] ?? '' ) ),
					'post_status'    => 'inherit',
					'post_author'    => $resolve_author( (int) ( $att['authorId'] ?? 0 ) ),
				),
				$uploaded['file'],
				0,
				true
			);
			if ( is_wp_error( $new_att_id ) ) {
				@unlink( $uploaded['file'] );
				return $new_att_id;
			}

			return array(
				'id'   => (int) $new_att_id,
				'file' => (string) $uploaded['file'],
			);
		};

		if ( $restore_private ) {
			$restored_att = function_exists( 'wp_mem_media_with_private_upload' )
				? wp_mem_media_with_private_upload( 0, $do_restore_att, true )
				: new WP_Error(
					'wp_mem_private_media_storage_unavailable',
					'Protected private media storage is unavailable; refusing to restore a private attachment into public uploads.',
					array( 'status' => 503 )
				);
		} else {
			if ( $uses_wpcom_uploads && ! $warned_hosted_public && ! wp_mem_backup_attachment_parent_is_public( $att, $data ) && function_exists( 'wp_mem_media_upload_warning' ) ) {
				$upload_warning = wp_mem_media_upload_warning();
				if ( '' !== $upload_warning ) {
					$warnings[]           = array(
						'code'    => 'public_media_url',
						'message' => $upload_warning,
					);
					$warned_hosted_public = true;
				}
			}
			$restored_att = $do_restore_att();
		}

		if ( is_wp_error( $restored_att ) ) {
			$partial_errors[] = array(
				'phase'    => 'attachments',
				'sourceId' => $old_id,
				'code'     => $restored_att->get_error_code(),
				'message'  => $restored_att->get_error_message(),
			);
			continue;
		}

		$new_att_id = (int) $restored_att['id'];
		$meta       = wp_generate_attachment_metadata( $new_att_id, (string) $restored_att['file'] );
		if ( is_array( $meta ) && ! empty( $meta ) ) {
			wp_update_attachment_metadata( $new_att_id, $meta );
		}
		if ( isset( $att['altText'] ) && '' !== (string) $att['altText'] ) {
			update_post_meta( $new_att_id, '_wp_attachment_image_alt', wp_slash( (string) $att['altText'] ) );
		}
		update_post_meta( $new_att_id, '_wp_mem_restore_source', $source_key );

		$att_map[ $old_id ] = $new_att_id;
		if ( ! empty( $att['originalUrl'] ) ) {
			$url_map[ (string) $att['originalUrl'] ] = (string) wp_get_attachment_url( $new_att_id );
		}
		++$restored['attachments'];
	}

	// Phase 2: Restore pages and posts (Pass 1 create/find; Pass 2 hierarchy).
	if ( ! $interrupted ) {
		// Skipped documents remain valid link targets in $page_map, but keep
		// their local hierarchy and section assignment.
		$documents_to_remap = array();
		foreach ( $data['documents'] as $doc ) {
			if ( ! is_array( $doc ) || empty( $doc['id'] ) ) {
				continue;
			}
			$old_id     = (int) $doc['id'];
			$step_error = $check_step_error( 'documents', $old_id );
			if ( $step_error instanceof WP_Error ) {
				$partial_errors[] = array(
					'phase'    => 'documents',
					'sourceId' => $old_id,
					'code'     => $step_error->get_error_code(),
					'message'  => $step_error->get_error_message(),
				);
				$interrupted = true;
				break;
			}

			$post_type   = 'post' === ( $doc['postType'] ?? 'page' ) ? 'post' : 'page';
			$count_key   = 'post' === $post_type ? 'posts' : 'pages';
			$source_key  = $digest . ':doc:' . $old_id;
			$existing_id = 'duplicate' !== $duplicate_handling ? wp_mem_backup_find_restored_post( $source_key, $post_type ) : 0;

			if ( $existing_id > 0 && 'skip' === $duplicate_handling ) {
				$page_map[ $old_id ] = $existing_id;
				if ( ! empty( $doc['permalink'] ) ) {
					$url_map[ (string) $doc['permalink'] ] = (string) get_permalink( $existing_id );
				}
				++$skipped[ $count_key ];
				continue;
			}

			$status          = (string) ( $doc['status'] ?? 'private' );
			$allowed_status  = array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' );
			if ( ! in_array( $status, $allowed_status, true ) ) {
				$status = 'private';
			}
			$explicit_public = ! empty( $doc['explicitPublic'] )
				&& true !== ( $doc['internal'] ?? false )
				&& in_array( $status, array( 'publish', 'future' ), true );

			$postarr = array(
				'post_type'      => $post_type,
				'post_title'     => wp_slash( (string) ( $doc['title'] ?? '' ) ),
				'post_name'      => sanitize_title( (string) ( $doc['slug'] ?? '' ) ),
				'post_content'   => wp_slash( (string) ( $doc['content'] ?? '' ) ),
				'post_excerpt'   => wp_slash( (string) ( $doc['excerpt'] ?? '' ) ),
				'post_status'    => $status,
				'menu_order'     => (int) ( $doc['menuOrder'] ?? 0 ),
				'post_author'    => $resolve_author( (int) ( $doc['authorId'] ?? 0 ) ),
				'comment_status' => in_array( (string) ( $doc['commentStatus'] ?? 'open' ), array( 'open', 'closed' ), true ) ? (string) $doc['commentStatus'] : 'open',
				'ping_status'    => in_array( (string) ( $doc['pingStatus'] ?? 'closed' ), array( 'open', 'closed' ), true ) ? (string) $doc['pingStatus'] : 'closed',
				'wp_mem_public'  => $explicit_public,
			);
			// Restore access before core schedules a post. Old snapshots and
			// overwritten documents must never inherit an existing member grant.
			$postarr['meta_input']['_wp_mem_audience'] = $explicit_public ? 'public' : ( true === ( $doc['internal'] ?? false ) ? 'internal' : 'private' );
			if ( ! empty( $doc['dateGmt'] ) && '0000-00-00 00:00:00' !== $doc['dateGmt'] ) {
				$postarr['post_date_gmt'] = (string) $doc['dateGmt'];
				$postarr['post_date']     = get_date_from_gmt( (string) $doc['dateGmt'] );
			}

			if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				$postarr['ID'] = $existing_id;
				$new_id        = wp_update_post( $postarr, true );
			} else {
				$new_id = wp_insert_post( $postarr, true );
			}

			if ( is_wp_error( $new_id ) ) {
				$partial_errors[] = array(
					'phase'    => 'documents',
					'sourceId' => $old_id,
					'code'     => $new_id->get_error_code(),
					'message'  => $new_id->get_error_message(),
				);
				continue;
			}
			$new_id = (int) $new_id;
			update_post_meta( $new_id, '_wp_mem_restore_source', $source_key );
			if ( $explicit_public ) {
				update_post_meta( $new_id, '_wp_mem_explicit_public', '1' );
			} else {
				delete_post_meta( $new_id, '_wp_mem_explicit_public' );
			}
			if ( 'trash' === $status ) {
				if ( ! empty( $doc['trashStatus'] ) ) {
					update_post_meta( $new_id, '_wp_trash_meta_status', sanitize_key( (string) $doc['trashStatus'] ) );
				}
				if ( ! empty( $doc['trashTime'] ) ) {
					update_post_meta( $new_id, '_wp_trash_meta_time', (string) $doc['trashTime'] );
				}
			}

			// Restore safe non-secret custom metadata.
			if ( is_array( $doc['meta'] ?? null ) ) {
				wp_mem_backup_restore_safe_post_meta( $new_id, $doc['meta'], $user_map, $att_map, $operator );
			}

			$page_map[ $old_id ]  = $new_id;
			$documents_to_remap[] = $doc;
			if ( ! empty( $doc['permalink'] ) ) {
				$url_map[ (string) $doc['permalink'] ] = (string) get_permalink( $new_id );
			}
			if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				++$updated[ $count_key ];
			} else {
				++$restored[ $count_key ];
			}
		}

		// Pass 2: Remap parent hierarchy and wiki section home references on restored pages/posts.
		$prev_restoring_backup              = ! empty( $GLOBALS['wp_mem_restoring_backup'] );
		$GLOBALS['wp_mem_restoring_backup'] = true;
		try {
			foreach ( $documents_to_remap as $doc ) {
				$new_pid      = (int) $page_map[ (int) $doc['id'] ];
				$old_sec_home = isset( $doc['meta']['_wp_mem_wiki_section_home'] ) && is_numeric( $doc['meta']['_wp_mem_wiki_section_home'] )
					? (int) $doc['meta']['_wp_mem_wiki_section_home']
					: 0;
				if ( $old_sec_home > 0 && isset( $page_map[ $old_sec_home ] ) ) {
					update_post_meta( $new_pid, '_wp_mem_wiki_section_home', (int) $page_map[ $old_sec_home ] );
				} else {
					// Legacy snapshots can carry a category without an origin.
					delete_post_meta( $new_pid, '_wp_mem_wiki_section_home' );
				}

				$old_parent = (int) ( $doc['parentId'] ?? 0 );
				if ( $old_parent > 0 && isset( $page_map[ $old_parent ] ) ) {
					wp_update_post(
						array(
							'ID'          => $new_pid,
							'post_parent' => $page_map[ $old_parent ],
						)
					);
				}
			}
		} finally {
			$GLOBALS['wp_mem_restoring_backup'] = $prev_restoring_backup;
		}
	}

	// Phase 3: Restore databases (Pass 1 create/find; Pass 2 schema with remapped relation targetDb, views, presets, templates).
	if ( ! $interrupted ) {
		foreach ( $data['databases'] as $db ) {
			if ( ! is_array( $db ) || empty( $db['id'] ) ) {
				continue;
			}
			$old_id     = (int) $db['id'];
			$step_error = $check_step_error( 'databases', $old_id );
			if ( $step_error instanceof WP_Error ) {
				$partial_errors[] = array(
					'phase'    => 'databases',
					'sourceId' => $old_id,
					'code'     => $step_error->get_error_code(),
					'message'  => $step_error->get_error_message(),
				);
				$interrupted = true;
				break;
			}

			$source_key  = $digest . ':db:' . $old_id;
			$existing_id = 'duplicate' !== $duplicate_handling ? wp_mem_backup_find_restored_post( $source_key, 'wp_mem_db' ) : 0;

			if ( $existing_id > 0 && 'skip' === $duplicate_handling ) {
				$db_map[ $old_id ] = $existing_id;
				++$skipped['databases'];
				continue;
			}

			$status = (string) ( $db['status'] ?? 'private' );
			if ( ! in_array( $status, array( 'publish', 'private', 'draft', 'pending', 'trash' ), true ) ) {
				$status = 'private';
			}
			$parent_id = (int) ( $db['parentId'] ?? 0 );
			$new_parent = $parent_id > 0 && isset( $page_map[ $parent_id ] ) ? (int) $page_map[ $parent_id ] : 0;

			$postarr = array(
				'post_type'    => 'wp_mem_db',
				'post_title'   => wp_slash( (string) ( $db['title'] ?? '' ) ),
				'post_name'    => sanitize_title( (string) ( $db['slug'] ?? '' ) ),
				'post_content' => wp_slash( (string) ( $db['content'] ?? '' ) ),
				'post_status'  => $status,
				'post_parent'  => $new_parent,
				'post_author'  => $resolve_author( (int) ( $db['authorId'] ?? 0 ) ),
			);
			if ( ! empty( $db['dateGmt'] ) && '0000-00-00 00:00:00' !== $db['dateGmt'] ) {
				$postarr['post_date_gmt'] = (string) $db['dateGmt'];
				$postarr['post_date']     = get_date_from_gmt( (string) $db['dateGmt'] );
			}

			if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				$postarr['ID'] = $existing_id;
				$new_id        = wp_update_post( $postarr, true );
			} else {
				$new_id = wp_insert_post( $postarr, true );
			}

			if ( is_wp_error( $new_id ) ) {
				$partial_errors[] = array(
					'phase'    => 'databases',
					'sourceId' => $old_id,
					'code'     => $new_id->get_error_code(),
					'message'  => $new_id->get_error_message(),
				);
				continue;
			}
			$new_id = (int) $new_id;
			update_post_meta( $new_id, '_wp_mem_restore_source', $source_key );
			if ( 'trash' === $status ) {
				if ( ! empty( $db['trashStatus'] ) ) {
					update_post_meta( $new_id, '_wp_trash_meta_status', sanitize_key( (string) $db['trashStatus'] ) );
				}
				if ( ! empty( $db['trashTime'] ) ) {
					update_post_meta( $new_id, '_wp_trash_meta_time', (string) $db['trashTime'] );
				}
			}

			// Restore safe non-secret database metadata (including custom first-column label _wp_mem_title_column).
			if ( is_array( $db['meta'] ?? null ) ) {
				wp_mem_backup_restore_safe_post_meta( $new_id, $db['meta'], $user_map, $att_map, $operator );
			}
			$title_col = sanitize_text_field( (string) ( $db['titleColumn'] ?? ( is_array( $db['meta'] ?? null ) ? ( $db['meta']['_wp_mem_title_column'] ?? '' ) : '' ) ) );
			if ( '' !== $title_col ) {
				update_post_meta( $new_id, '_wp_mem_title_column', wp_slash( $title_col ) );
			} elseif ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				delete_post_meta( $new_id, '_wp_mem_title_column' );
			}

			$db_map[ $old_id ] = $new_id;

			if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				++$updated['databases'];
			} else {
				++$restored['databases'];
			}
		}

		// Pass 2: Persist remapped database schemas, views (with user remapping), presets and templates.
		foreach ( $data['databases'] as $db ) {
			if ( ! is_array( $db ) || empty( $db['id'] ) || ! isset( $db_map[ (int) $db['id'] ] ) ) {
				continue;
			}
			$new_db_id     = (int) $db_map[ (int) $db['id'] ];
			$schema        = is_array( $db['schema'] ?? null ) ? $db['schema'] : array();
			$person_fields = array();
			foreach ( $schema as &$field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				if ( 'relation' === ( $field['type'] ?? '' ) && ! empty( $field['targetDb'] ) ) {
					$old_target = (int) $field['targetDb'];
					if ( isset( $db_map[ $old_target ] ) ) {
						$field['targetDb'] = (int) $db_map[ $old_target ];
					}
				} elseif ( 'person' === ( $field['type'] ?? '' ) && ! empty( $field['id'] ) ) {
					$person_fields[ (string) $field['id'] ] = true;
				}
			}
			unset( $field );

			$remap_filter_rules = static function ( array $rules ) use ( $person_fields, $user_map ): array {
				$clean = array();
				foreach ( $rules as $rule ) {
					if ( ! is_array( $rule ) ) {
						continue;
					}
					$fid = (string) ( $rule['field'] ?? '' );
					if ( isset( $person_fields[ $fid ] ) && isset( $rule['value'] ) && is_numeric( $rule['value'] ) && (int) $rule['value'] > 0 ) {
						$old_uid = (int) $rule['value'];
						if ( isset( $user_map[ $old_uid ] ) ) {
							$rule['value'] = (int) $user_map[ $old_uid ];
						} else {
							continue;
						}
					}
					$clean[] = $rule;
				}
				return $clean;
			};

			update_post_meta( $new_db_id, '_wp_mem_db_schema', wp_slash( $schema ) );
			$kept_view_ids = array();
			if ( is_array( $db['views'] ?? null ) ) {
				$restored_views = array();
				foreach ( $db['views'] as $view ) {
					if ( ! is_array( $view ) ) {
						continue;
					}
					$vis       = (string) ( $view['visibility'] ?? 'shared' );
					$old_owner = (int) ( $view['ownerId'] ?? 0 );
					if ( 'private' === $vis ) {
						if ( $old_owner > 0 && isset( $user_map[ $old_owner ] ) ) {
							$view['ownerId'] = (int) $user_map[ $old_owner ];
						} elseif ( $old_owner > 0 ) {
							$warnings[] = array(
								'code'         => 'private_view_skipped_unresolved_user',
								'databaseId'   => $new_db_id,
								'sourceUserId' => $old_owner,
								'message'      => sprintf( 'Skipped private view "%s" on database #%d for unresolved owner #%d (fail-closed).', (string) ( $view['name'] ?? '' ), $new_db_id, $old_owner ),
							);
							continue;
						} else {
							$view['ownerId'] = $operator;
						}
					} elseif ( $old_owner > 0 ) {
						$view['ownerId'] = isset( $user_map[ $old_owner ] ) ? (int) $user_map[ $old_owner ] : $operator;
					}
					if ( is_array( $view['filters'] ?? null ) ) {
						$view['filters'] = $remap_filter_rules( $view['filters'] );
					}
					$restored_views[] = $view;
					if ( ! empty( $view['id'] ) ) {
						$kept_view_ids[] = (string) $view['id'];
					}
				}
				update_post_meta( $new_db_id, '_wp_mem_db_views', wp_slash( $restored_views ) );
			}
			if ( isset( $db['defaultView'] ) && '' !== (string) $db['defaultView'] ) {
				$def_view = sanitize_text_field( (string) $db['defaultView'] );
				if ( ! empty( $kept_view_ids ) && ! in_array( $def_view, $kept_view_ids, true ) ) {
					$def_view = $kept_view_ids[0];
				}
				update_post_meta( $new_db_id, '_wp_mem_db_default_view', $def_view );
			}
			if ( is_array( $db['presets'] ?? null ) ) {
				$restored_presets = array();
				foreach ( $db['presets'] as $preset ) {
					if ( ! is_array( $preset ) ) {
						continue;
					}
					if ( is_array( $preset['filters'] ?? null ) ) {
						$preset['filters'] = $remap_filter_rules( $preset['filters'] );
					}
					$restored_presets[] = $preset;
				}
				update_post_meta( $new_db_id, '_wp_mem_db_presets', wp_slash( $restored_presets ) );
			}
			if ( is_array( $db['templates'] ?? null ) ) {
				update_post_meta( $new_db_id, '_wp_mem_db_templates', wp_slash( $db['templates'] ) );
			}
		}
	}

	// Phase 4: Restore database records (Pass 1 create/find; Pass 2 remap relation & person fields + reindex).
	$schema_by_new_db = array();
	foreach ( $db_map as $new_db_id ) {
		$schema_by_new_db[ (int) $new_db_id ] = function_exists( 'wp_mem_databases_get_schema' )
			? wp_mem_databases_get_schema( (int) $new_db_id )
			: (array) get_post_meta( (int) $new_db_id, '_wp_mem_db_schema', true );
	}

	if ( ! $interrupted ) {
		foreach ( $data['records'] as $rec ) {
			if ( ! is_array( $rec ) || empty( $rec['id'] ) ) {
				continue;
			}
			$old_id     = (int) $rec['id'];
			$step_error = $check_step_error( 'records', $old_id );
			if ( $step_error instanceof WP_Error ) {
				$partial_errors[] = array(
					'phase'    => 'records',
					'sourceId' => $old_id,
					'code'     => $step_error->get_error_code(),
					'message'  => $step_error->get_error_message(),
				);
				$interrupted = true;
				break;
			}

			$old_db_id = (int) ( $rec['databaseId'] ?? 0 );
			if ( ! isset( $db_map[ $old_db_id ] ) ) {
				$partial_errors[] = array(
					'phase'    => 'records',
					'sourceId' => $old_id,
					'code'     => 'wp_mem_missing_parent_database',
					'message'  => sprintf( 'Record #%d references unmapped database #%d.', $old_id, $old_db_id ),
				);
				continue;
			}
			$new_db_id   = (int) $db_map[ $old_db_id ];
			$source_key  = $digest . ':rec:' . $old_id;
			$existing_id = 'duplicate' !== $duplicate_handling ? wp_mem_backup_find_restored_post( $source_key, 'wp_mem_record' ) : 0;

			if ( $existing_id > 0 && 'skip' === $duplicate_handling ) {
				$record_map[ $old_id ] = $existing_id;
				if ( ! empty( $rec['permalink'] ) && function_exists( 'get_permalink' ) ) {
					$url_map[ (string) $rec['permalink'] ] = (string) get_permalink( $existing_id );
				}
				++$skipped['records'];
				continue;
			}

			$status = (string) ( $rec['status'] ?? 'private' );
			if ( ! in_array( $status, array( 'publish', 'private', 'draft', 'pending', 'trash' ), true ) ) {
				$status = 'private';
			}

			$postarr = array(
				'post_type'      => 'wp_mem_record',
				'post_title'     => wp_slash( (string) ( $rec['title'] ?? '' ) ),
				'post_name'      => sanitize_title( (string) ( $rec['slug'] ?? '' ) ),
				'post_content'   => wp_slash( (string) ( $rec['content'] ?? '' ) ),
				'post_status'    => $status,
				'post_author'    => $resolve_author( (int) ( $rec['authorId'] ?? 0 ) ),
				'comment_status' => in_array( (string) ( $rec['commentStatus'] ?? 'open' ), array( 'open', 'closed' ), true ) ? (string) $rec['commentStatus'] : 'open',
			);
			if ( ! empty( $rec['dateGmt'] ) && '0000-00-00 00:00:00' !== $rec['dateGmt'] ) {
				$postarr['post_date_gmt'] = (string) $rec['dateGmt'];
				$postarr['post_date']     = get_date_from_gmt( (string) $rec['dateGmt'] );
			}

			if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				$postarr['ID'] = $existing_id;
				$new_id        = wp_update_post( $postarr, true );
			} else {
				$new_id = wp_insert_post( $postarr, true );
			}

			if ( is_wp_error( $new_id ) ) {
				$partial_errors[] = array(
					'phase'    => 'records',
					'sourceId' => $old_id,
					'code'     => $new_id->get_error_code(),
					'message'  => $new_id->get_error_message(),
				);
				continue;
			}
			$new_id = (int) $new_id;
			update_post_meta( $new_id, '_wp_mem_db', $new_db_id );
			update_post_meta( $new_id, '_wp_mem_restore_source', $source_key );
			if ( 'trash' === $status ) {
				if ( ! empty( $rec['trashStatus'] ) ) {
					update_post_meta( $new_id, '_wp_trash_meta_status', sanitize_key( (string) $rec['trashStatus'] ) );
				}
				if ( ! empty( $rec['trashTime'] ) ) {
					update_post_meta( $new_id, '_wp_trash_meta_time', (string) $rec['trashTime'] );
				}
			}
			// Restore safe non-secret record metadata.
			if ( is_array( $rec['meta'] ?? null ) ) {
				wp_mem_backup_restore_safe_post_meta( $new_id, $rec['meta'], $user_map, $att_map, $operator );
			}
			$record_map[ $old_id ] = $new_id;
			if ( ! empty( $rec['permalink'] ) && function_exists( 'get_permalink' ) ) {
				$url_map[ (string) $rec['permalink'] ] = (string) get_permalink( $new_id );
			}

			if ( $existing_id > 0 && 'update' === $duplicate_handling ) {
				++$updated['records'];
			} else {
				++$restored['records'];
			}
		}

		// Pass 2: Remap typed fields (relations & persons) and rebuild record index.
		$records_indexed = 0;
		foreach ( $data['records'] as $rec ) {
			if ( ! is_array( $rec ) || empty( $rec['id'] ) || ! isset( $record_map[ (int) $rec['id'] ] ) ) {
				continue;
			}
			$new_rec_id = (int) $record_map[ (int) $rec['id'] ];
			$new_db_id  = (int) get_post_meta( $new_rec_id, '_wp_mem_db', true );
			$schema     = $schema_by_new_db[ $new_db_id ] ?? array();
			$type_by_id = array();
			foreach ( $schema as $f ) {
				if ( is_array( $f ) && ! empty( $f['id'] ) ) {
					$type_by_id[ (string) $f['id'] ] = (string) ( $f['type'] ?? 'text' );
				}
			}

			$fields   = is_array( $rec['fields'] ?? null ) ? $rec['fields'] : array();
			$remapped = array();
			foreach ( $fields as $fid => $val ) {
				$ftype = $type_by_id[ (string) $fid ] ?? 'text';
				if ( 'relation' === $ftype ) {
					$targets = array();
					foreach ( (array) $val as $old_target ) {
						$old_target = (int) $old_target;
						if ( isset( $record_map[ $old_target ] ) ) {
							$targets[] = (int) $record_map[ $old_target ];
						} else {
							$warnings[] = array(
								'code'     => 'unresolved_relation_target',
								'recordId' => (int) $rec['id'],
								'field'    => (string) $fid,
								'message'  => sprintf( 'Dropped unmapped relation target #%d on record #%d.', $old_target, (int) $rec['id'] ),
							);
						}
					}
					$remapped[ $fid ] = array_values( array_unique( $targets ) );
				} elseif ( 'person' === $ftype ) {
					if ( is_array( $val ) ) {
						$people = array();
						foreach ( $val as $old_uid ) {
							$old_uid = (int) $old_uid;
							if ( isset( $user_map[ $old_uid ] ) ) {
								$people[] = (int) $user_map[ $old_uid ];
							} elseif ( $old_uid > 0 ) {
								$warnings[] = array(
									'code'         => 'unresolved_person_field',
									'recordId'     => (int) $rec['id'],
									'sourceUserId' => $old_uid,
									'message'      => sprintf( 'Omitted unresolved user #%d from person field "%s".', $old_uid, $fid ),
								);
							}
						}
						$remapped[ $fid ] = array_values( array_unique( $people ) );
					} elseif ( is_numeric( $val ) && (int) $val > 0 ) {
						$old_uid = (int) $val;
						if ( isset( $user_map[ $old_uid ] ) ) {
							$remapped[ $fid ] = (int) $user_map[ $old_uid ];
						} else {
							$warnings[] = array(
								'code'         => 'unresolved_person_field',
								'recordId'     => (int) $rec['id'],
								'sourceUserId' => $old_uid,
								'message'      => sprintf( 'Cleared unresolved user #%d from person field "%s".', $old_uid, $fid ),
							);
							$remapped[ $fid ] = null;
						}
					} else {
						$remapped[ $fid ] = $val;
					}
				} else {
					$remapped[ $fid ] = $val;
				}
			}

			update_post_meta( $new_rec_id, '_wp_mem_fields', wp_slash( $remapped ) );
			update_post_meta( $new_rec_id, '_wp_mem_record_rev', max( 1, (int) ( $rec['revision'] ?? 1 ) ) );
			$last_ed = (int) ( $rec['lastEditorId'] ?? 0 );
			update_post_meta( $new_rec_id, '_wp_mem_last_editor', $last_ed > 0 && isset( $user_map[ $last_ed ] ) ? (int) $user_map[ $last_ed ] : $operator );
			if ( ! empty( $rec['modifiedAt'] ) ) {
				update_post_meta( $new_rec_id, '_wp_mem_modified_at', sanitize_text_field( (string) $rec['modifiedAt'] ) );
			}

			if ( function_exists( 'wp_mem_index_record' ) && function_exists( 'wp_mem_index_installed' ) && wp_mem_index_installed() ) {
				if ( wp_mem_index_record( $new_rec_id ) ) {
					++$records_indexed;
				}
			}
		}
	} else {
		$records_indexed = 0;
	}

	// Phase 5: Reconnect attachments and restore comments before remapping content.
	$post_map     = $page_map + $db_map + $record_map;
	$target_home  = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
	$target_ws    = function_exists( 'wp_mem_entry_workspace_url' ) ? (string) wp_mem_entry_workspace_url() : $target_home;
	$target_admin = function_exists( 'admin_url' ) ? (string) admin_url( '/' ) : ( '' !== $target_home ? rtrim( $target_home, '/' ) . '/wp-admin/' : '/wp-admin/' );
	$maps         = array(
		'attachments' => $att_map,
		'posts'       => $post_map,
		'databases'   => $db_map,
		'urls'        => $url_map,
		'sourceBases' => wp_mem_backup_collect_source_bases( $manifest, $data ),
		'targetUrls'  => array(
			'home'      => $target_home,
			'workspace' => $target_ws,
			'admin'     => $target_admin,
		),
	);

	foreach ( $data['attachments'] as $att ) {
		if ( ! is_array( $att ) || empty( $att['id'] ) || ! isset( $att_map[ (int) $att['id'] ] ) ) {
			continue;
		}
		$old_att_id = (int) $att['id'];
		$new_att_id = (int) $att_map[ $old_att_id ];
		$old_parent = (int) ( $att['parentId'] ?? 0 );
		$new_parent = ( $old_parent > 0 && isset( $post_map[ $old_parent ] ) ) ? (int) $post_map[ $old_parent ] : 0;

		// Defense in depth: verify or migrate into protected private storage BEFORE reparenting
		// and before comments or document content URLs are remapped. Fail closed on failure.
		$needs_private = wp_mem_backup_attachment_requires_private_storage( $att, $data )
			|| ( $new_parent > 0 && function_exists( 'wp_mem_media_parent_requires_private_storage' ) && wp_mem_media_parent_requires_private_storage( $new_parent ) );
		if ( $needs_private && ( ! function_exists( 'wp_mem_media_is_private_stored' ) || ! wp_mem_media_is_private_stored( $new_att_id ) ) ) {
			$att_post = get_post( $new_att_id );
			$migrated = ( $att_post instanceof WP_Post && function_exists( 'wp_mem_media_migrate_attachment_to_private' ) )
				? wp_mem_media_migrate_attachment_to_private( $att_post )
				: array( 'migrated' => false );
			if ( ! empty( $migrated['migrated'] ) && ! empty( $migrated['newUrl'] ) && function_exists( 'wp_mem_media_is_private_stored' ) && wp_mem_media_is_private_stored( $new_att_id ) ) {
				if ( ! empty( $migrated['oldUrl'] ) ) {
					$url_map[ (string) $migrated['oldUrl'] ] = (string) $migrated['newUrl'];
				}
				if ( ! empty( $att['originalUrl'] ) ) {
					$url_map[ (string) $att['originalUrl'] ] = (string) $migrated['newUrl'];
				}
				$maps['urls'] = $url_map;
			} else {
				unset( $att_map[ $old_att_id ], $maps['attachments'][ $old_att_id ] );
				if ( ! empty( $att['originalUrl'] ) ) {
					unset( $url_map[ (string) $att['originalUrl'] ], $maps['urls'][ (string) $att['originalUrl'] ] );
				}
				$partial_errors[] = array(
					'phase'    => 'attachments',
					'sourceId' => $old_att_id,
					'code'     => 'wp_mem_private_media_migration_failed',
					'message'  => sprintf( 'Attachment #%d could not be migrated into protected private storage; skipped reparenting and URL remapping.', $new_att_id ),
				);
				continue;
			}
		}

		if ( $new_parent > 0 ) {
			wp_update_post(
				array(
					'ID'          => $new_att_id,
					'post_parent' => $new_parent,
				)
			);
		}
	}

	// Restore comments in parent order. Scope the marker map to each document.
	$note_maps = array();
	if ( ! $interrupted ) {
		foreach ( $data['comments'] as $comment ) {
			if ( ! is_array( $comment ) || empty( $comment['id'] ) ) {
				continue;
			}
			$old_cid = (int) $comment['id'];
			$old_pid = (int) ( $comment['postId'] ?? 0 );
			if ( ! isset( $post_map[ $old_pid ] ) ) {
				continue;
			}
			$new_pid = (int) $post_map[ $old_pid ];

			// Avoid duplicating already-restored comments on retry.
			$existing_comments = get_comments(
				array(
					'post_id'    => $new_pid,
					'meta_key'   => '_wp_mem_restore_source',
					'meta_value' => $digest . ':cmt:' . $old_cid,
					'type'         => 'all',
					'type__not_in' => array( 'reaction' ),
					'number'     => 1,
					'status'     => 'all',
				)
			);
			if ( ! empty( $existing_comments ) && 'duplicate' !== $duplicate_handling ) {
				$existing                 = $existing_comments[0];
				$comment_map[ $old_cid ] = (int) $existing->comment_ID;
				if ( 'note' === $existing->comment_type && ! $existing->comment_parent ) {
					$note_maps[ $new_pid ][ $old_cid ] = $comment_map[ $old_cid ];
				}
				continue;
			}

			$old_uid    = (int) ( $comment['userId'] ?? 0 );
			$new_uid    = ( $old_uid > 0 && isset( $user_map[ $old_uid ] ) ) ? (int) $user_map[ $old_uid ] : 0;
			$old_parent = (int) ( $comment['parentId'] ?? 0 );
			$new_parent = ( $old_parent > 0 && isset( $comment_map[ $old_parent ] ) ) ? (int) $comment_map[ $old_parent ] : 0;

			$new_cid = wp_insert_comment(
				array(
					'comment_post_ID'      => $new_pid,
					'comment_parent'       => $new_parent,
					'user_id'              => $new_uid,
					'comment_author'       => sanitize_text_field( (string) ( $comment['authorName'] ?? '' ) ),
					'comment_author_email' => sanitize_email( (string) ( $comment['authorEmail'] ?? '' ) ),
					'comment_content'      => wp_slash( wp_mem_backup_remap_string_references( (string) ( $comment['content'] ?? '' ), $maps ) ),
					'comment_approved'     => in_array( (string) ( $comment['approved'] ?? '1' ), array( '1', '0', 'spam', 'trash' ), true ) ? (string) $comment['approved'] : '1',
					'comment_type'         => sanitize_key( (string) ( $comment['type'] ?? 'comment' ) ),
					'comment_date_gmt'     => (string) ( $comment['dateGmt'] ?? gmdate( 'Y-m-d H:i:s' ) ),
				)
			);
			if ( is_int( $new_cid ) && $new_cid > 0 ) {
				$comment_map[ $old_cid ] = $new_cid;
				update_comment_meta( $new_cid, '_wp_mem_restore_source', $digest . ':cmt:' . $old_cid );
				if ( 'note' === ( $comment['type'] ?? '' ) ) {
					if ( ! $old_parent ) {
						$note_maps[ $new_pid ][ $old_cid ] = $new_cid;
						$anchor = wp_mem_backup_note_anchor( $comment['noteAnchor'] ?? null, $new_cid );
						if ( $anchor ) {
							update_comment_meta( $new_cid, '_wp_mem_note_anchor', wp_slash( $anchor ) );
						}
					} elseif ( in_array( $comment['noteStatus'] ?? null, array( 'resolved', 'reopen' ), true ) ) {
						update_comment_meta( $new_cid, '_wp_note_status', $comment['noteStatus'] );
					}
				}
				if ( ! empty( $comment['isPrivate'] ) ) {
					update_comment_meta( $new_cid, '_wp_mem_private', '1' );
				}
				if ( is_array( $comment['mentions'] ?? null ) && ! empty( $comment['mentions'] ) ) {
					$remapped_mentions = array();
					foreach ( $comment['mentions'] as $mention ) {
						if ( ! is_array( $mention ) ) {
							continue;
						}
						$mtype = (string) ( $mention['type'] ?? '' );
						if ( 'user' === $mtype && isset( $mention['id'] ) ) {
							if ( isset( $user_map[ (int) $mention['id'] ] ) ) {
								$mention['id']       = (int) $user_map[ (int) $mention['id'] ];
								$remapped_mentions[] = $mention;
							}
						} elseif ( 'page' === $mtype && isset( $mention['id'] ) ) {
							if ( isset( $post_map[ (int) $mention['id'] ] ) ) {
								$mention['id']       = (int) $post_map[ (int) $mention['id'] ];
								$remapped_mentions[] = $mention;
							}
						} else {
							$remapped_mentions[] = $mention;
						}
					}
					update_comment_meta( $new_cid, '_wp_mem_mentions', wp_slash( $remapped_mentions ) );
				}
				++$restored['comments'];
			}
		}
	}

	// Phase 6: Remap content with only the Note IDs belonging to the current post.
	foreach ( $data['documents'] as $item ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) ) {
			continue;
		}
		$new_id = (int) ( $page_map[ (int) $item['id'] ] ?? 0 );
		if ( $new_id <= 0 ) {
			continue;
		}
		$current_post = get_post( $new_id );
		if ( ! ( $current_post instanceof WP_Post ) ) {
			continue;
		}
		$remapped_content = wp_mem_backup_remap_post_content( (string) $current_post->post_content, $maps + array( 'notes' => $note_maps[ $new_id ] ?? array() ) );
		if ( $remapped_content !== $current_post->post_content ) {
			wp_update_post(
				array(
					'ID'           => $new_id,
					'post_content' => wp_slash( $remapped_content ),
				)
			);
		}
	}

	foreach ( $data['databases'] as $db ) {
		if ( ! is_array( $db ) || empty( $db['id'] ) ) {
			continue;
		}
		$new_db_id = (int) ( $db_map[ (int) $db['id'] ] ?? 0 );
		if ( $new_db_id <= 0 ) {
			continue;
		}
		$current_db = get_post( $new_db_id );
		if ( $current_db instanceof WP_Post ) {
			$remapped_content = wp_mem_backup_remap_post_content( (string) $current_db->post_content, $maps );
			if ( $remapped_content !== $current_db->post_content ) {
				wp_update_post(
					array(
						'ID'           => $new_db_id,
						'post_content' => wp_slash( $remapped_content ),
					)
				);
			}
		}
		$stored_templates = get_post_meta( $new_db_id, '_wp_mem_db_templates', true );
		if ( is_array( $stored_templates ) && ! empty( $stored_templates ) ) {
			$tpl_changed = false;
			foreach ( $stored_templates as &$tpl ) {
				if ( is_array( $tpl ) && ! empty( $tpl['content'] ) && is_string( $tpl['content'] ) ) {
					$next_tpl_content = wp_mem_backup_remap_post_content( $tpl['content'], $maps );
					if ( $next_tpl_content !== $tpl['content'] ) {
						$tpl['content'] = $next_tpl_content;
						$tpl_changed    = true;
					}
				}
			}
			unset( $tpl );
			if ( $tpl_changed ) {
				update_post_meta( $new_db_id, '_wp_mem_db_templates', wp_slash( $stored_templates ) );
			}
		}
	}

	foreach ( $data['records'] as $item ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) ) {
			continue;
		}
		$new_id = (int) ( $record_map[ (int) $item['id'] ] ?? 0 );
		if ( $new_id <= 0 ) {
			continue;
		}
		$current_post = get_post( $new_id );
		if ( $current_post instanceof WP_Post ) {
			$remapped_content = wp_mem_backup_remap_post_content( (string) $current_post->post_content, $maps + array( 'notes' => $note_maps[ $new_id ] ?? array() ) );
			if ( $remapped_content !== $current_post->post_content ) {
				wp_update_post(
					array(
						'ID'           => $new_id,
						'post_content' => wp_slash( $remapped_content ),
					)
				);
			}
		}
		// Remap internal workspace URLs stored inside record URL fields while preserving external URLs.
		$new_db_id = (int) get_post_meta( $new_id, '_wp_mem_db', true );
		$schema    = $schema_by_new_db[ $new_db_id ] ?? array();
		$stored_f  = get_post_meta( $new_id, '_wp_mem_fields', true );
		if ( is_array( $stored_f ) && ! empty( $schema ) ) {
			$fields_changed = false;
			foreach ( $schema as $fdef ) {
				if ( ! is_array( $fdef ) || 'url' !== ( $fdef['type'] ?? '' ) || empty( $fdef['id'] ) ) {
					continue;
				}
				$fid = (string) $fdef['id'];
				if ( isset( $stored_f[ $fid ] ) && is_string( $stored_f[ $fid ] ) && '' !== $stored_f[ $fid ] ) {
					$remapped_url = wp_mem_backup_remap_url( $stored_f[ $fid ], $maps );
					if ( $remapped_url !== $stored_f[ $fid ] ) {
						$stored_f[ $fid ] = $remapped_url;
						$fields_changed   = true;
					}
				}
			}
			if ( $fields_changed ) {
				update_post_meta( $new_id, '_wp_mem_fields', wp_slash( $stored_f ) );
				if ( function_exists( 'wp_mem_index_record' ) && function_exists( 'wp_mem_index_installed' ) && wp_mem_index_installed() ) {
					wp_mem_index_record( $new_id );
				}
			}
		}
	}

	// Phase 7: Restore access rules and named object grants across pages, posts, databases and records (fail-closed for missing users).
	$access_verified = 0;
	if ( ! $interrupted ) {
		foreach ( $data['access'] as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['postId'] ) ) {
				continue;
			}
			$old_pid = (int) $rule['postId'];
			if ( ! isset( $post_map[ $old_pid ] ) ) {
				continue;
			}
			$new_pid = (int) $post_map[ $old_pid ];

			if ( array_key_exists( 'grants', $rule ) && is_array( $rule['grants'] ) && ! empty( $rule['grants'] ) ) {
				$restored_grants = array();
				foreach ( $rule['grants'] as $grant ) {
					if ( ! is_array( $grant ) ) {
						continue;
					}
					$old_uid = (int) ( $grant['userId'] ?? 0 );
					$level   = (string) ( $grant['level'] ?? 'view' );
					if ( ! in_array( $level, array( 'view', 'comment', 'edit' ), true ) ) {
						continue;
					}
					if ( ! isset( $user_map[ $old_uid ] ) ) {
						$warnings[] = array(
							'code'         => 'grant_skipped_unresolved_user',
							'postId'       => $new_pid,
							'sourceUserId' => $old_uid,
							'message'      => sprintf( 'Skipped %s grant on object #%d for unresolved source user #%d (fail-closed).', $level, $new_pid, $old_uid ),
						);
						continue;
					}
					$old_grantor       = (int) ( $grant['grantedBy'] ?? 0 );
					$target_uid        = (int) $user_map[ $old_uid ];
					$target_user       = function_exists( 'get_userdata' ) ? get_userdata( $target_uid ) : false;
					$restored_grants[] = array(
						'id'         => ! empty( $grant['id'] ) ? sanitize_text_field( (string) $grant['id'] ) : 'grt_' . substr( hash( 'sha256', $digest . '|' . $new_pid . '|' . $target_uid ), 0, 16 ),
						'page_id'    => $new_pid,
						'user_id'    => $target_uid,
						'email'      => ( $target_user instanceof WP_User ) ? strtolower( (string) $target_user->user_email ) : '',
						'level'      => $level,
						'source'     => sanitize_key( (string) ( $grant['source'] ?? 'direct' ) ),
						'invite_id'  => '',
						'link_id'    => '',
						'granted_by' => isset( $user_map[ $old_grantor ] ) ? (int) $user_map[ $old_grantor ] : $operator,
						'granted_at' => ! empty( $grant['grantedAt'] ) ? (int) $grant['grantedAt'] : time(),
						'expires_at' => (int) ( $grant['expiresAt'] ?? 0 ),
						'revoked_at' => 0,
					);
					if ( function_exists( 'wp_mem_sharing_update_user_shared_index' ) ) {
						wp_mem_sharing_update_user_shared_index( $target_uid, $new_pid, true );
					}
					++$restored['grants'];
				}
				update_post_meta( $new_pid, '_wp_mem_sharing_grants', array_values( $restored_grants ) );
				++$access_verified;
			}

			if ( isset( $rule['visibility'] ) && '' !== (string) $rule['visibility'] ) {
				$vis = sanitize_key( (string) $rule['visibility'] );
				update_post_meta( $new_pid, '_wp_mem_visibility', $vis );
				$allowed_mapped = array();
				foreach ( (array) ( $rule['allowedUserIds'] ?? array() ) as $old_uid ) {
					$old_uid = (int) $old_uid;
					if ( isset( $user_map[ $old_uid ] ) ) {
						$allowed_mapped[] = (int) $user_map[ $old_uid ];
					} elseif ( $old_uid > 0 ) {
						$warnings[] = array(
							'code'         => 'allowed_user_skipped_unresolved_user',
							'postId'       => $new_pid,
							'sourceUserId' => $old_uid,
							'message'      => sprintf( 'Skipped allowed-user entry on object #%d for unresolved source user #%d (fail-closed).', $new_pid, $old_uid ),
						);
					}
				}
				update_post_meta( $new_pid, '_wp_mem_allowed_user_ids', array_values( array_unique( $allowed_mapped ) ) );
				++$access_verified;
			}

			if ( is_array( $rule['resharingPolicy'] ?? null ) ) {
				$rp        = $rule['resharingPolicy'];
				$rp_mode   = sanitize_key( (string) ( $rp['mode'] ?? '' ) );
				$rp_max    = sanitize_key( (string) ( $rp['maxLevel'] ?? 'view' ) );
				if ( in_array( $rp_mode, array( 'owner_only', 'editors', 'delegates' ), true ) ) {
					if ( ! in_array( $rp_max, array( 'view', 'comment', 'edit' ), true ) ) {
						$rp_max = 'view';
					}
					$restored_delegates = array();
					if ( 'delegates' === $rp_mode && is_array( $rp['delegates'] ?? null ) ) {
						foreach ( $rp['delegates'] as $del ) {
							if ( ! is_array( $del ) ) {
								continue;
							}
							$old_duid = (int) ( $del['userId'] ?? 0 );
							$dcap     = sanitize_key( (string) ( $del['maxLevel'] ?? '' ) );
							if ( $old_duid <= 0 || ! in_array( $dcap, array( 'view', 'comment', 'edit' ), true ) ) {
								continue;
							}
							if ( ! isset( $user_map[ $old_duid ] ) ) {
								$warnings[] = array(
									'code'         => 'resharing_delegate_skipped_unresolved_user',
									'postId'       => $new_pid,
									'sourceUserId' => $old_duid,
									'message'      => sprintf( 'Skipped resharing delegate on object #%d for unresolved source user #%d (fail-closed).', $new_pid, $old_duid ),
								);
								continue;
							}
							$old_dgrantor         = (int) ( $del['grantedBy'] ?? 0 );
							$restored_delegates[] = array(
								'page_id'    => $new_pid,
								'user_id'    => (int) $user_map[ $old_duid ],
								'max_level'  => $dcap,
								'granted_by' => isset( $user_map[ $old_dgrantor ] ) ? (int) $user_map[ $old_dgrantor ] : $operator,
								'granted_at' => (int) ( $del['grantedAt'] ?? time() ),
							);
						}
					}
					$old_updater = (int) ( $rp['updatedBy'] ?? 0 );
					update_post_meta(
						$new_pid,
						'_wp_mem_resharing_policy',
						array(
							'mode'       => $rp_mode,
							'max_level'  => $rp_max,
							'delegates'  => $restored_delegates,
							'updated_by' => isset( $user_map[ $old_updater ] ) ? (int) $user_map[ $old_updater ] : $operator,
							'updated_at' => (int) ( $rp['updatedAt'] ?? time() ),
						)
					);
					++$access_verified;
				}
			}

			if ( is_array( $rule['initialAccessPolicy'] ?? null ) ) {
				$ip       = $rule['initialAccessPolicy'];
				$audience = sanitize_key( (string) ( $ip['audience'] ?? '' ) );
				if ( in_array( $audience, array( 'private', 'members', 'parent_collaborators' ), true ) ) {
					$default_lvl = sanitize_key( (string) ( $ip['defaultLevel'] ?? 'match' ) );
					if ( ! in_array( $default_lvl, array( 'match', 'view', 'comment', 'edit' ), true ) ) {
						$default_lvl = 'match';
					}
					$restored_pg = array();
					if ( is_array( $ip['grants'] ?? null ) ) {
						foreach ( $ip['grants'] as $pg ) {
							if ( ! is_array( $pg ) ) {
								continue;
							}
							$old_puid = (int) ( $pg['userId'] ?? 0 );
							$plvl     = sanitize_key( (string) ( $pg['level'] ?? 'view' ) );
							if ( $old_puid <= 0 || ! in_array( $plvl, array( 'view', 'comment', 'edit' ), true ) ) {
								continue;
							}
							if ( ! isset( $user_map[ $old_puid ] ) ) {
								$warnings[] = array(
									'code'         => 'initial_access_grant_skipped_unresolved_user',
									'postId'       => $new_pid,
									'sourceUserId' => $old_puid,
									'message'      => sprintf( 'Skipped initial-access grant on object #%d for unresolved source user #%d (fail-closed).', $new_pid, $old_puid ),
								);
								continue;
							}
							$restored_pg[] = array(
								'userId' => (int) $user_map[ $old_puid ],
								'level'  => $plvl,
							);
						}
					}
					$old_updater = (int) ( $ip['updatedBy'] ?? 0 );
					update_post_meta(
						$new_pid,
						'_wp_mem_initial_access_policy',
						array(
							'audience'     => $audience,
							'defaultLevel' => $default_lvl,
							'grants'       => $restored_pg,
							'updatedBy'    => isset( $user_map[ $old_updater ] ) ? (int) $user_map[ $old_updater ] : $operator,
							'updatedAt'    => sanitize_text_field( (string) ( $ip['updatedAt'] ?? gmdate( 'c' ) ) ),
						)
					);
					++$access_verified;
				}
			}
		}
	}

	// Phase 8: Restore supported workspace settings.
	if ( ! $interrupted && is_array( $data['settings'] ) ) {
		$s = $data['settings'];
		if ( isset( $s['defaultAdminMode'] ) && in_array( $s['defaultAdminMode'], array( 'workspace', 'native' ), true ) ) {
			update_option( 'wp_mem_default_admin_mode', (string) $s['defaultAdminMode'] );
			++$restored['settings'];
		}
		$old_wiki_root = (int) ( $s['wikiRootPageId'] ?? 0 );
		if ( $old_wiki_root > 0 && isset( $page_map[ $old_wiki_root ] ) ) {
			update_option( 'wp_mem_wiki_root_page_id', (int) $page_map[ $old_wiki_root ] );
			++$restored['settings'];
		}
		$old_front_page = (int) ( $s['pageOnFront'] ?? 0 );
		if ( 'page' === ( $s['showOnFront'] ?? '' ) && $old_front_page > 0 && isset( $page_map[ $old_front_page ] ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', (int) $page_map[ $old_front_page ] );
			++$restored['settings'];
		}
		if ( is_array( $s['userTreePins'] ?? null ) && function_exists( 'update_user_option' ) ) {
			foreach ( $s['userTreePins'] as $old_uid => $old_pins ) {
				$old_uid = (int) $old_uid;
				if ( ! isset( $user_map[ $old_uid ] ) || ! is_array( $old_pins ) ) {
					continue;
				}
				$new_pins = array();
				foreach ( $old_pins as $old_pid ) {
					$old_pid = (int) $old_pid;
					if ( isset( $page_map[ $old_pid ] ) ) {
						$new_pins[] = (int) $page_map[ $old_pid ];
					}
				}
				if ( ! empty( $new_pins ) ) {
					update_user_option( (int) $user_map[ $old_uid ], 'wp_mem_tree_pins', array_values( array_unique( $new_pins ) ), false );
					++$restored['settings'];
				}
			}
		}
	}

	// Phase 9: Post-restore attachment byte verification.
	$attachments_verified = 0;
	foreach ( $data['attachments'] as $att ) {
		if ( ! is_array( $att ) || empty( $att['id'] ) || ! isset( $att_map[ (int) $att['id'] ] ) ) {
			continue;
		}
		$new_att_id = (int) $att_map[ (int) $att['id'] ];
		$disk_path  = get_attached_file( $new_att_id );
		if ( is_string( $disk_path ) && is_file( $disk_path ) && is_readable( $disk_path ) ) {
			$actual_sha = hash_file( 'sha256', $disk_path );
			if ( is_string( $actual_sha ) && isset( $att['sha256'] ) && hash_equals( strtolower( (string) $att['sha256'] ), $actual_sha ) ) {
				++$attachments_verified;
			} else {
				$partial_errors[] = array(
					'phase'    => 'verification',
					'sourceId' => (int) $att['id'],
					'code'     => 'wp_mem_media_verify_failed',
					'message'  => sprintf( 'Restored media file for attachment #%d failed post-restore byte verification.', $new_att_id ),
				);
			}
		}
	}

	$final_status = empty( $partial_errors ) ? 'completed' : 'partial';
	$completed_at = gmdate( 'c' );
	$rollback     = array(
		'safeRetry' => 'Re-validate the same snapshot and run Restore with duplicateHandling="skip" to resume without duplicating already-restored items.',
		'rollback'  => 'Restore your pre-operation host database and uploads backup, or inspect the returned idMap to remove newly created WordPress posts and attachments.',
	);

	$summary = array(
		'status'               => $final_status,
		'snapshotId'           => $snapshot_id,
		'entriesDigest'        => $digest,
		'duplicateHandling'    => $duplicate_handling,
		'startedAt'            => $started_at,
		'completedAt'          => $completed_at,
		'restored'             => $restored,
		'skipped'              => $skipped,
		'updated'              => $updated,
		'idMap'                => array(
			'pages'       => $page_map,
			'databases'   => $db_map,
			'records'     => $record_map,
			'attachments' => $att_map,
			'comments'    => $comment_map,
			'users'       => $user_map,
		),
		'unresolvedIdentities' => $unresolved,
		'partialFailures'      => $partial_errors,
		'warnings'             => $warnings,
		'verification'         => array(
			'attachmentsVerified' => $attachments_verified,
			'attachmentsExpected' => count( $att_map ),
			'recordsIndexed'      => $records_indexed,
			'accessRulesVerified' => $access_verified,
		),
		'rollbackGuidance'     => $rollback,
	);

	update_option(
		WP_MEM_BACKUP_LAST_RESTORE_OPTION,
		array(
			'status'            => $final_status,
			'snapshotId'        => $snapshot_id,
			'entriesDigest'     => $digest,
			'duplicateHandling' => $duplicate_handling,
			'startedAt'         => $started_at,
			'completedAt'       => $completed_at,
			'operatorId'        => $operator,
			'restored'          => $restored,
			'skipped'           => $skipped,
			'updated'           => $updated,
			'partialFailureCount' => count( $partial_errors ),
			'unresolvedCount'   => count( $unresolved ),
		),
		false
	);

	return $summary;
}

/**
 * Extract an archive source (uploaded multipart file, base64 payload, or stored snapshotId)
 * into a temporary file path with cleanup callback.
 *
 * @return array{path:string,cleanup:callable}|WP_Error
 */
function wp_mem_backup_extract_request_archive( WP_REST_Request $request ): array|WP_Error {
	$limits  = wp_mem_backup_limits();
	$files   = $request->get_file_params();
	$snapshot_id = trim( (string) ( $request->get_param( 'snapshotId' ) ?? '' ) );
	$archive_b64 = $request->get_param( 'archiveBase64' );

	$sources = ( ! empty( $files['file'] ) ? 1 : 0 ) + ( '' !== $snapshot_id ? 1 : 0 ) + ( is_string( $archive_b64 ) && '' !== $archive_b64 ? 1 : 0 );
	if ( 0 === $sources ) {
		return wp_mem_backup_error( 'wp_mem_missing_archive', 'Provide a snapshot ZIP upload (file), archiveBase64, or a stored snapshotId.', 400 );
	}
	if ( $sources > 1 ) {
		return wp_mem_backup_error( 'wp_mem_ambiguous_archive', 'Provide only one snapshot source: file, archiveBase64, or snapshotId.', 400 );
	}

	if ( '' !== $snapshot_id ) {
		$path = wp_mem_backup_snapshot_path( $snapshot_id );
		if ( wp_mem_backup_is_error( $path ) ) {
			return $path;
		}
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return wp_mem_backup_error( 'wp_mem_snapshot_not_found', 'Stored workspace snapshot not found.', 404 );
		}
		return array(
			'path'    => $path,
			'cleanup' => static function (): void {},
		);
	}

	$storage = wp_mem_backup_storage_dir();
	if ( wp_mem_backup_is_error( $storage ) ) {
		return $storage;
	}

	if ( ! empty( $files['file'] ) && is_array( $files['file'] ) ) {
		$upload = $files['file'];
		$err    = (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $err || empty( $upload['tmp_name'] ) || ! is_file( $upload['tmp_name'] ) ) {
			return wp_mem_backup_error( 'wp_mem_upload_failed', 'Uploaded snapshot file could not be read.', 400 );
		}
		$fname = (string) ( $upload['name'] ?? '' );
		if ( '' !== $fname && 1 !== preg_match( '/\.zip$/i', $fname ) ) {
			return wp_mem_backup_error( 'wp_mem_unsupported_file', 'Workspace snapshots must be .zip archives.', 400 );
		}
		$size = filesize( $upload['tmp_name'] );
		if ( false === $size || $size <= 0 ) {
			return wp_mem_backup_error( 'wp_mem_empty_archive', 'Uploaded snapshot file is empty.', 400 );
		}
		if ( $size > $limits['maxZipBytes'] ) {
			return wp_mem_backup_error(
				'wp_mem_archive_too_large',
				sprintf( 'Uploaded snapshot exceeds the maximum size limit of %d bytes.', $limits['maxZipBytes'] ),
				413
			);
		}
		return array(
			'path'    => (string) $upload['tmp_name'],
			'cleanup' => static function (): void {},
		);
	}

	// Base64 payload -> decode safely into a private temporary file with guaranteed cleanup.
	$cleaned = preg_replace( '/\s+/', '', (string) $archive_b64 );
	$max_b64 = (int) ceil( $limits['maxZipBytes'] * 4 / 3 ) + 8;
	if ( strlen( $cleaned ) > $max_b64 ) {
		return wp_mem_backup_error(
			'wp_mem_archive_too_large',
			sprintf( 'Snapshot payload exceeds the maximum size limit of %d bytes.', $limits['maxZipBytes'] ),
			413
		);
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes caller-supplied snapshot ZIP payload for REST/MCP restore.
	$bytes = base64_decode( $cleaned, true );
	if ( false === $bytes || '' === $bytes ) {
		return wp_mem_backup_error( 'wp_mem_invalid_base64', 'archiveBase64 must contain valid base64-encoded ZIP bytes.', 400 );
	}
	if ( strlen( $bytes ) > $limits['maxZipBytes'] ) {
		return wp_mem_backup_error(
			'wp_mem_archive_too_large',
			sprintf( 'Snapshot archive exceeds the maximum size limit of %d bytes.', $limits['maxZipBytes'] ),
			413
		);
	}

	$tmp = tempnam( $storage['dir'], '.bkp-in-' );
	if ( ! is_string( $tmp ) || '' === $tmp ) {
		return wp_mem_backup_error( 'wp_mem_temp_failed', 'Could not allocate private temporary file for snapshot validation.', 500 );
	}
	@chmod( $tmp, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
	if ( false === file_put_contents( $tmp, $bytes ) ) {
		@unlink( $tmp );
		return wp_mem_backup_error( 'wp_mem_temp_failed', 'Could not write temporary snapshot file.', 500 );
	}

	return array(
		'path'    => $tmp,
		'cleanup' => static function () use ( $tmp ): void {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp );
			}
		},
	);
}


function wp_mem_backup_register_routes(): void {
	$ns     = 'wp-mem/v1';
	$id_arg = array(
		'type'              => 'string',
		'required'          => true,
		'validate_callback' => 'rest_validate_request_arg',
		'sanitize_callback' => 'sanitize_text_field',
	);

	register_rest_route(
		$ns,
		'/backup/status',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_backup_rest_status',
			'permission_callback' => 'wp_mem_backup_rest_permission',
			'args'                => array(),
		)
	);

	register_rest_route(
		$ns,
		'/backup/create',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_backup_rest_create',
			'permission_callback' => 'wp_mem_backup_rest_permission',
			'args'                => array(
				'label'                => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'storePrivate'         => array(
					'type'    => 'boolean',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => true,
				),
				'includeArchiveBase64' => array(
					'type'    => 'boolean',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => false,
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/backup/snapshots/(?P<id>snap_[a-zA-Z0-9_-]+)/download',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_backup_rest_download',
			'permission_callback' => 'wp_mem_backup_rest_permission',
			'args'                => array(
				'id' => $id_arg,
			),
		)
	);

	register_rest_route(
		$ns,
		'/backup/snapshots/(?P<id>snap_[a-zA-Z0-9_-]+)',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => 'wp_mem_backup_rest_delete',
			'permission_callback' => 'wp_mem_backup_rest_permission',
			'args'                => array(
				'id' => $id_arg,
			),
		)
	);

	register_rest_route(
		$ns,
		'/backup/validate',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_backup_rest_validate',
			'permission_callback' => 'wp_mem_backup_rest_permission',
			'args'                => array(
				'snapshotId'        => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'archiveBase64'     => array(
					'type' => 'string',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'duplicateHandling' => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 'skip',
					'sanitize_callback' => 'sanitize_key',
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/backup/restore',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_backup_rest_restore',
			'permission_callback' => 'wp_mem_backup_rest_permission',
			'args'                => array(
				'snapshotId'        => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'archiveBase64'     => array(
					'type' => 'string',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'confirm'           => array(),
				'confirmationToken' => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'duplicateHandling' => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 'skip',
					'sanitize_callback' => 'sanitize_key',
				),
			),
		)
	);
}

function wp_mem_backup_rest_status(): mixed {
	$response = rest_ensure_response( wp_mem_backup_get_status() );
	if ( $response instanceof WP_REST_Response ) {
		$response->header( 'Cache-Control', 'no-store, private' );
	}
	return $response;
}

function wp_mem_backup_rest_create( WP_REST_Request $request ): mixed {
	$options = array(
		'label'                => (string) ( $request->get_param( 'label' ) ?? '' ),
		'storePrivate'         => null === $request->get_param( 'storePrivate' ) ? true : (bool) $request->get_param( 'storePrivate' ),
		'includeArchiveBase64' => (bool) $request->get_param( 'includeArchiveBase64' ),
	);
	$result = wp_mem_backup_create_snapshot( $options );
	if ( wp_mem_backup_is_error( $result ) ) {
		return $result;
	}
	$response = rest_ensure_response( $result );
	if ( $response instanceof WP_REST_Response ) {
		$response->header( 'Cache-Control', 'no-store, private' );
	}
	return $response;
}

function wp_mem_backup_rest_download( WP_REST_Request $request ): mixed {
	$result = wp_mem_backup_download_snapshot( (string) $request->get_param( 'id' ) );
	if ( wp_mem_backup_is_error( $result ) ) {
		return $result;
	}
	$response = rest_ensure_response( $result );
	if ( $response instanceof WP_REST_Response ) {
		$response->header( 'Cache-Control', 'no-store, private' );
	}
	return $response;
}

function wp_mem_backup_rest_delete( WP_REST_Request $request ): mixed {
	$result = wp_mem_backup_delete_snapshot( (string) $request->get_param( 'id' ) );
	if ( wp_mem_backup_is_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response( $result );
}

function wp_mem_backup_rest_validate( WP_REST_Request $request ): mixed {
	$source = wp_mem_backup_extract_request_archive( $request );
	if ( wp_mem_backup_is_error( $source ) ) {
		return $source;
	}
	try {
		$mode   = (string) ( $request->get_param( 'duplicateHandling' ) ?? 'skip' );
		$result = wp_mem_backup_validate_archive_file( $source['path'], $mode );
		if ( wp_mem_backup_is_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		if ( $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'no-store, private' );
		}
		return $response;
	} finally {
		$source['cleanup']();
	}
}

function wp_mem_backup_rest_restore( WP_REST_Request $request ): mixed {
	$source = wp_mem_backup_extract_request_archive( $request );
	if ( wp_mem_backup_is_error( $source ) ) {
		return $source;
	}
	try {
		$raw_confirm = $request->get_param( 'confirm' );
		$confirmed   = ( true === $raw_confirm || 'true' === $raw_confirm || '1' === $raw_confirm || 1 === $raw_confirm );
		$result      = wp_mem_backup_restore_archive_file(
			$source['path'],
			array(
				'confirm'           => $confirmed,
				'confirmationToken' => (string) ( $request->get_param( 'confirmationToken' ) ?? '' ),
				'duplicateHandling' => (string) ( $request->get_param( 'duplicateHandling' ) ?? 'skip' ),
			)
		);
		if ( wp_mem_backup_is_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		if ( $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'no-store, private' );
		}
		return $response;
	} finally {
		$source['cleanup']();
	}
}

/**
 * Expose backup capability flag to the workspace script config without coupling entry.php.
 *
 * @param array<string,mixed> $config Workspace config.
 * @return array<string,mixed>
 */
function wp_mem_backup_filter_entry_config( mixed $config ): mixed {
	$config['canManageBackups'] = wp_mem_backup_can_manage();
	return $config;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_backup_register_routes' );
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_mem_entry_config', 'wp_mem_backup_filter_entry_config' );
}
