<?php
/**
 * Protected workspace-private media storage, authorized byte delivery (#15),
 * and validated core File attachment PDF preview helpers (#16).
 *
 * Keeps standard WordPress attachment posts and metadata intact:
 * - Unrelated Media Library uploads and uploads to explicitly public pages stay
 *   in WordPress's standard public uploads directory (preserving public reuse).
 * - On self-hosted sites, uploads to private, draft, pending, future, password-protected workspace
 *   documents, databases, or records are written strictly to protected storage
 *   outside the webroot (WP_MEM_PRIVATE_MEDIA_DIR or outside-webroot SQLite
 *   state directory) and delivered only through the authenticated,
 *   per-object-authorized endpoint (`/?wp_mem_media=<id>`).
 * - WordPress.com uses standard uploads with a direct URL warning unless a
 *   private directory is explicitly configured. Required protection, including
 *   private backup restores, never falls back to public storage on failure.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_MEDIA_META_PRIVATE' ) ) {
	define( 'WP_MEM_MEDIA_META_PRIVATE', '_wp_mem_private_media' );
}
if ( ! defined( 'WP_MEM_MEDIA_META_FILE' ) ) {
	define( 'WP_MEM_MEDIA_META_FILE', '_wp_mem_private_file' );
}
if ( ! defined( 'WP_MEM_MEDIA_QUERY_VAR' ) ) {
	define( 'WP_MEM_MEDIA_QUERY_VAR', 'wp_mem_media' );
}
if ( ! defined( 'WP_MEM_MEDIA_MCP_INLINE_MAX_BYTES' ) ) {
	define( 'WP_MEM_MEDIA_MCP_INLINE_MAX_BYTES', 5 * 1024 * 1024 ); // 5 MB
}

// =========================================================================
// Pure, testable policy, path, range, and PDF preview helpers
// =========================================================================

/**
 * Return the strict allowlist of MIME types permitted for inline delivery.
 *
 * Active/scriptable types (HTML, SVG, XML, JS, PHP, etc.) are never served inline.
 *
 * @return string[]
 */
function wp_mem_media_inline_safe_mimes(): array {
	return array(
		'application/pdf',
		'image/png',
		'image/jpeg',
		'image/gif',
		'image/webp',
		'image/avif',
		'audio/mpeg',
		'audio/mp3',
		'audio/wav',
		'audio/x-wav',
		'audio/ogg',
		'audio/webm',
		'audio/mp4',
		'audio/aac',
		'audio/flac',
		'video/mp4',
		'video/webm',
		'video/ogg',
		'video/quicktime',
	);
}

/**
 * Return MIME types blocked from workspace media access and delivery.
 *
 * @return string[]
 */
function wp_mem_media_blocked_mimes(): array {
	if ( function_exists( 'wp_mem_mcp_content_blocked_mimes' ) ) {
		return wp_mem_mcp_content_blocked_mimes();
	}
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
 * Normalize a filesystem path, resolving symlinks on the deepest existing ancestor
 * so macOS (/var -> /private/var) and Linux comparisons agree reliably.
 *
 * @param string $path Candidate path.
 * @return string Normalized forward-slash path (empty string on invalid input).
 */
function wp_mem_media_normalize_path( string $path ): string {
	$path = trim( $path );
	if ( '' === $path || false !== strpos( $path, "\0" ) ) {
		return '';
	}
	$replaced = str_replace( '\\', '/', $path );
	$real     = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on paths outside allowed directories; false return is handled.
	if ( false !== $real ) {
		return rtrim( str_replace( '\\', '/', $real ), '/' ) ?: '/';
	}

	// Resolve deepest existing ancestor when the leaf directory does not exist yet.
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
 * Validate a stored relative path inside the private media storage directory.
 *
 * Rejects empty paths, null bytes, backslashes, absolute paths, drive letters,
 * and `.` or `..` traversal segments.
 *
 * @param string $relative Raw relative path.
 * @return string|null Normalized forward-slash relative path, or null if unsafe.
 */
function wp_mem_media_validate_relative_path( string $relative ): ?string {
	if ( '' === $relative || false !== strpos( $relative, "\0" ) || false !== strpos( $relative, '\\' ) ) {
		return null;
	}
	if ( '/' === $relative[0] || 1 === preg_match( '/^[A-Za-z]:/', $relative ) ) {
		return null;
	}
	$parts = explode( '/', $relative );
	$clean = array();
	foreach ( $parts as $segment ) {
		if ( '' === $segment || '.' === $segment || '..' === $segment ) {
			return null;
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $segment ) ) {
			return null;
		}
		$clean[] = $segment;
	}
	return empty( $clean ) ? null : implode( '/', $clean );
}

/**
 * Determine whether a candidate directory lies strictly outside all web-accessible roots.
 *
 * Pure-testable when $roots is supplied explicitly.
 *
 * @param string        $candidate Candidate directory path.
 * @param string[]|null $roots     Optional explicit webroot list (for unit tests).
 * @return bool
 */
function wp_mem_media_is_outside_webroot( string $candidate, ?array $roots = null ): bool {
	if ( '' === trim( $candidate ) || false !== strpos( $candidate, "\0" ) ) {
		return false;
	}
	$raw_segments = explode( '/', str_replace( '\\', '/', $candidate ) );
	if ( in_array( '..', $raw_segments, true ) ) {
		return false;
	}
	if ( is_link( $candidate ) ) {
		return false;
	}

	$norm = wp_mem_media_normalize_path( $candidate );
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
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Server filesystem path normalized by wp_mem_media_normalize_path(); wp_unslash() would strip Windows backslashes.
			$roots[] = $_SERVER['DOCUMENT_ROOT'];
		}
	}

	foreach ( $roots as $root ) {
		if ( ! is_string( $root ) || '' === trim( $root ) ) {
			continue;
		}
		$norm_root = wp_mem_media_normalize_path( $root );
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
 * Sanitize a filename for RFC 6266 Content-Disposition headers without CRLF/quote injection.
 *
 * @param string $filename Raw filename.
 * @return array{ascii:string,encoded:string}
 */
function wp_mem_media_sanitize_header_filename( string $filename ): array {
	$base = basename( str_replace( '\\', '/', $filename ) );
	$base = preg_replace( '/[\x00-\x1F\x7F]+/', '', $base );
	$base = trim( (string) $base );
	if ( '' === $base || '.' === $base || '..' === $base ) {
		$base = 'download';
	}
	$ascii = preg_replace( '/[^a-zA-Z0-9._ -]/', '_', $base );
	$ascii = trim( (string) $ascii );
	if ( '' === $ascii || '.' === $ascii || '..' === $ascii ) {
		$ascii = 'download';
	}
	return array(
		'ascii'   => $ascii,
		'encoded' => rawurlencode( $base ),
	);
}

/**
 * Build a safe RFC 6266 Content-Disposition header value.
 *
 * @param string $filename    Original filename.
 * @param string $disposition 'inline' or 'attachment'.
 * @return string
 */
function wp_mem_media_content_disposition( string $filename, string $disposition = 'attachment' ): string {
	$mode = 'inline' === $disposition ? 'inline' : 'attachment';
	$safe = wp_mem_media_sanitize_header_filename( $filename );
	return sprintf(
		'%s; filename="%s"; filename*=UTF-8\'\'%s',
		$mode,
		$safe['ascii'],
		$safe['encoded']
	);
}

/**
 * Parse a single HTTP byte Range header (RFC 9110 Section 14.1.2).
 *
 * Returns null if header is empty/malformed/multi-range (caller serves full 200),
 * array('unsatisfiable' => true) for 416, or array('start', 'end', 'length') for 206.
 *
 * @param string $header     Raw HTTP Range header value.
 * @param int    $total_size Total file byte size.
 * @return array<string, mixed>|null
 */
function wp_mem_media_parse_range_header( string $header, int $total_size ): ?array {
	$header = trim( $header );
	if ( '' === $header || $total_size <= 0 ) {
		return null;
	}
	if ( 1 !== preg_match( '/^bytes=(\d*)-(\d*)$/i', $header, $match ) ) {
		return null;
	}

	$raw_start = $match[1];
	$raw_end   = $match[2];
	if ( '' === $raw_start && '' === $raw_end ) {
		return null;
	}

	if ( '' === $raw_start ) {
		$suffix = (int) $raw_end;
		if ( $suffix <= 0 ) {
			return array( 'unsatisfiable' => true );
		}
		$start = max( 0, $total_size - $suffix );
		$end   = $total_size - 1;
	} else {
		$start = (int) $raw_start;
		if ( $start >= $total_size ) {
			return array( 'unsatisfiable' => true );
		}
		$end = '' === $raw_end ? ( $total_size - 1 ) : min( (int) $raw_end, $total_size - 1 );
		if ( $end < $start ) {
			return array( 'unsatisfiable' => true );
		}
	}

	return array(
		'unsatisfiable' => false,
		'start'         => $start,
		'end'           => $end,
		'length'        => ( $end - $start ) + 1,
	);
}

/**
 * Pure attachment storage & delivery policy evaluator (#15).
 *
 * Supports two modes:
 * - action = 'upload': decides whether an upload must use protected private storage
 *   outside the webroot, stays in standard uploads (public page, WordPress.com or unrelated),
 *   or must fail closed when protected storage cannot be enforced.
 * - action = 'deliver': decides HTTP status (200/401/403), metadata exposure, caching,
 *   and Content-Disposition for private, shared, revoked, expired, password-locked,
 *   database/record, unattached, and explicitly public attachments.
 *
 * @param array<string, mixed> $context Policy evaluation context.
 * @return array<string, mixed>
 */
function wp_mem_media_evaluate_policy( array $context ): array {
	$action          = (string) ( $context['action'] ?? 'deliver' );
	$workspace_types = array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' );
	$parent_id       = (int) ( $context['parentId'] ?? 0 );
	$parent_type     = (string) ( $context['parentType'] ?? '' );
	$parent_status   = (string) ( $context['parentStatus'] ?? '' );
	$parent_password = (string) ( $context['parentPassword'] ?? '' );
	$parent_is_db    = ! empty( $context['parentIsDatabaseRecord'] )
		|| in_array( $parent_type, array( 'wp_mem_db', 'wp_mem_record' ), true );

	$is_public_parent = $parent_id > 0
		&& in_array( $parent_type, array( 'page', 'post' ), true )
		&& 'publish' === $parent_status
		&& '' === $parent_password
		&& ! $parent_is_db;

	if ( 'upload' === $action ) {
		$explicit_private  = ! empty( $context['explicitPrivate'] );
		$storage_available = ! empty( $context['protectedStorageAvailable'] );

		$is_workspace_parent = $parent_id > 0 && in_array( $parent_type, $workspace_types, true );
		$requires_private    = $explicit_private || ( $is_workspace_parent && ! $is_public_parent && empty( $context['wpcomUploads'] ) );

		if ( ! $requires_private ) {
			return array(
				'allowed'                  => true,
				'status'                   => 200,
				'storage'                  => 'public',
				'requiresProtectedStorage' => false,
				'isPrivate'                => false,
				'publiclyRetrievable'      => true,
				'errorCode'                => '',
			);
		}

		if ( ! $storage_available ) {
			return array(
				'allowed'                  => false,
				'status'                   => 503,
				'storage'                  => 'none',
				'requiresProtectedStorage' => true,
				'isPrivate'                => false,
				'publiclyRetrievable'      => false,
				'errorCode'                => 'wp_mem_private_media_storage_unavailable',
			);
		}

		return array(
			'allowed'                  => true,
			'status'                   => 200,
			'storage'                  => 'protected',
			'requiresProtectedStorage' => true,
			'isPrivate'                => true,
			'publiclyRetrievable'      => false,
			'errorCode'                => '',
		);
	}

	// Delivery evaluation.
	$user_id       = (int) ( $context['userId'] ?? 0 );
	$att_status    = (string) ( $context['attachmentStatus'] ?? 'inherit' );
	$private_store = ! empty( $context['storedPrivately'] );
	$mime_type     = strtolower( trim( (string) ( $context['mimeType'] ?? '' ) ) );
	$force_dl      = ! empty( $context['download'] );

	$deny = static function ( int $status, string $reason ) use ( $private_store ): array {
		return array(
			'allowed'             => false,
			'status'              => $status,
			'storage'             => $private_store ? 'protected' : 'public',
			'isPrivate'           => $private_store,
			'publiclyRetrievable' => false,
			'exposeMetadata'      => false,
			'disposition'         => null,
			'cacheControl'        => 'private, no-store, no-cache, must-revalidate',
			'reason'              => $reason,
		);
	};

	if ( in_array( $att_status, array( 'trash', 'auto-draft' ), true ) ) {
		return $deny( $user_id > 0 ? 403 : 401, 'inactive_attachment' );
	}
	if ( '' !== $mime_type && in_array( $mime_type, wp_mem_media_blocked_mimes(), true ) ) {
		return $deny( 403, 'blocked_mime' );
	}
	if ( $parent_id > 0 && in_array( $parent_status, array( 'trash', 'auto-draft' ), true ) ) {
		return $deny( $user_id > 0 ? 403 : 401, 'inactive_parent' );
	}

	$publicly_deliverable = ( 'inherit' === $att_status )
		&& ( $is_public_parent || ( 0 === $parent_id && ! $private_store ) );

	$can_access = $publicly_deliverable;
	if ( ! $can_access ) {
		if ( $user_id <= 0 ) {
			return $deny( 401, 'authentication_required' );
		}
		if ( ! empty( $context['canAccessAttachment'] ) ) {
			$can_access = true;
		} else {
			return $deny( 403, 'forbidden' );
		}
	}

	$inline_safe = in_array( $mime_type, wp_mem_media_inline_safe_mimes(), true );
	$disposition = ( ! $force_dl && $inline_safe ) ? 'inline' : 'attachment';
	$is_private  = $private_store && ! $publicly_deliverable;

	return array(
		'allowed'             => true,
		'status'              => 200,
		'storage'             => $private_store ? 'protected' : 'public',
		'isPrivate'           => $is_private,
		'publiclyRetrievable' => ! $is_private,
		'exposeMetadata'      => true,
		'disposition'         => $disposition,
		'cacheControl'        => $is_private
			? 'private, no-store, no-cache, must-revalidate'
			: 'private, no-cache, must-revalidate',
		'reason'              => $publicly_deliverable ? 'public_document' : 'authorized_member',
	);
}

/**
 * Pure safe PDF preview policy evaluator (#16).
 *
 * Ensures ONLY a validated, authorized core/file attachment with displayPreview enabled,
 * native embed markup, application/pdf MIME type, verified %PDF- signature on disk, and
 * same-origin URL receives an inline PDF preview in the workspace reader.
 *
 * @param array<string, mixed> $context Preview evaluation context.
 * @return array{allowed:bool,display:string,height:int,reason:string}
 */
function wp_mem_media_evaluate_pdf_preview( array $context ): array {
	$height = isset( $context['previewHeight'] ) ? (int) $context['previewHeight'] : 600;
	if ( $height < 100 || $height > 2000 ) {
		$height = 600;
	}

	$deny = static function ( string $reason ) use ( $height ): array {
		return array(
			'allowed' => false,
			'display' => 'download-link',
			'height'  => $height,
			'reason'  => $reason,
		);
	};

	if ( 'core/file' !== (string) ( $context['blockName'] ?? '' ) ) {
		return $deny( 'not_file_block' );
	}
	if ( empty( $context['displayPreview'] ) ) {
		return $deny( 'preview_disabled' );
	}
	if ( empty( $context['hasNativeEmbed'] ) ) {
		return $deny( 'no_native_embed' );
	}
	$att_id = (int) ( $context['attachmentId'] ?? 0 );
	if ( $att_id <= 0 || empty( $context['isAttachment'] ) ) {
		return $deny( 'unvalidated_attachment' );
	}
	if ( empty( $context['canAccess'] ) ) {
		return $deny( 'attachment_forbidden' );
	}
	if ( 'application/pdf' !== strtolower( trim( (string) ( $context['mimeType'] ?? '' ) ) ) ) {
		return $deny( 'unsupported_mime' );
	}
	if ( empty( $context['fileExists'] ) || empty( $context['validPdfSignature'] ) ) {
		return $deny( 'invalid_pdf_file' );
	}
	if ( empty( $context['isSameOriginUrl'] ) ) {
		return $deny( 'unsafe_url' );
	}

	return array(
		'allowed' => true,
		'display' => 'inline-pdf',
		'height'  => $height,
		'reason'  => 'validated_pdf_attachment',
	);
}

// =========================================================================
// WordPress runtime storage, upload routing, delivery, and preview hooks
// =========================================================================

/**
 * Match Jetpack Status Host::is_wpcom_platform() without requiring Jetpack.
 * A domain name, Jetpack connection or another Atomic host is insufficient.
 */
function wp_mem_media_is_wpcom_host(): bool {
	return ( defined( 'IS_WPCOM' ) && true === IS_WPCOM )
		|| ( defined( 'ATOMIC_SITE_ID' ) && ATOMIC_SITE_ID
			&& defined( 'ATOMIC_CLIENT_ID' ) && ATOMIC_CLIENT_ID
			&& defined( 'WPCOMSH__PLUGIN_FILE' ) && WPCOMSH__PLUGIN_FILE );
}

/** Respect explicit private storage even if it is currently unavailable. */
function wp_mem_media_uses_wpcom_uploads(): bool {
	if ( ! wp_mem_media_is_wpcom_host() || defined( 'WP_MEM_PRIVATE_MEDIA_DIR' ) ) {
		return false;
	}
	return ! function_exists( 'apply_filters' ) || '' === apply_filters( 'wp_mem_private_media_dir', '' );
}

function wp_mem_media_upload_warning(): string {
	return wp_mem_media_uses_wpcom_uploads()
		? __( 'Anyone with the file URL can open it on a public site, even if the page is private. Avoid uploading confidential files.', 'wp-mem' )
		: '';
}

/** Core uses this hook in both the Media Library dialog and the standalone uploader. */
function wp_mem_media_render_upload_warning(): void {
	$warning = wp_mem_media_upload_warning();
	if ( '' !== $warning && current_user_can( 'upload_files' ) ) {
		printf( '<div class="notice notice-warning inline" role="alert"><p>%s</p></div>', esc_html( $warning ) );
	}
}

/** Files can be dropped on the Media Library grid without opening its upload panel. */
function wp_mem_media_library_warning(): void {
	if ( 'upload' === get_current_screen()->id ) {
		wp_mem_media_render_upload_warning();
		remove_action( 'pre-upload-ui', 'wp_mem_media_render_upload_warning' );
	}
}

/** Direct editor uploads (including drops and pastes) skip the Media Library. */
function wp_mem_media_enqueue_upload_warning(): void {
	$warning = wp_mem_media_upload_warning();
	if ( '' === $warning || ! current_user_can( 'upload_files' ) ) {
		return;
	}
	$handle = 'wp-mem-media-warning';
	wp_enqueue_script(
		$handle,
		WP_MEM_URL . 'assets/admin/media-warning.js',
		array( 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ),
		(string) filemtime( WP_MEM_DIR . 'assets/admin/media-warning.js' ),
		true
	);
	wp_localize_script( $handle, 'wpMemMediaPrivacy', array( 'warning' => $warning ) );
}

/**
 * Inspect whether protected private media storage is configured and enforceable.
 *
 * Prefers WP_MEM_PRIVATE_MEDIA_DIR outside the webroot, falling back to a sibling
 * directory next to an outside-webroot SQLite DB_PATH (used by local and CI test
 * fixtures). Refuses paths inside the webroot.
 *
 * @return array{configured:bool,protected:bool,outsideWebroot:bool,source:string,dir:string,errorCode:string,errorMessage:string}
 */
function wp_mem_media_private_storage_status(): array {
	$candidate = '';
	$source    = 'none';

	if ( defined( 'WP_MEM_PRIVATE_MEDIA_DIR' ) && is_string( WP_MEM_PRIVATE_MEDIA_DIR ) && '' !== trim( WP_MEM_PRIVATE_MEDIA_DIR ) ) {
		$candidate = rtrim( WP_MEM_PRIVATE_MEDIA_DIR, '/\\' );
		$source    = 'constant';
	} elseif ( ! wp_mem_media_is_wpcom_host() && defined( 'DB_PATH' ) && is_string( DB_PATH ) && '' !== DB_PATH && wp_mem_media_is_outside_webroot( dirname( DB_PATH ) ) ) {
		$candidate = rtrim( dirname( DB_PATH ), '/\\' ) . '/wp-mem-private-media';
		$source    = 'sqlite_state';
	}

	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'wp_mem_private_media_dir', $candidate );
		if ( false === $filtered || null === $filtered || '' === $filtered ) {
			$candidate = '';
			$source    = 'none';
		} elseif ( is_string( $filtered ) && rtrim( $filtered, '/\\' ) !== $candidate ) {
			$candidate = rtrim( $filtered, '/\\' );
			$source    = 'filter';
		}
	}

	if ( '' === $candidate ) {
		return array(
			'configured'     => false,
			'protected'      => false,
			'outsideWebroot' => false,
			'source'         => 'none',
			'dir'            => '',
			'errorCode'      => 'wp_mem_private_media_unconfigured',
			'errorMessage'   => __( 'Protected private media storage is not configured. Define WP_MEM_PRIVATE_MEDIA_DIR outside the webroot before uploading private workspace files.', 'wp-mem' ),
		);
	}

	if ( is_link( $candidate ) ) {
		return array(
			'configured'     => true,
			'protected'      => false,
			'outsideWebroot' => false,
			'source'         => $source,
			'dir'            => '',
			'errorCode'      => 'wp_mem_private_media_unsafe_path',
			'errorMessage'   => __( 'Private media storage directory cannot be a symbolic link.', 'wp-mem' ),
		);
	}

	$outside = wp_mem_media_is_outside_webroot( $candidate );
	if ( ! $outside ) {
		return array(
			'configured'     => true,
			'protected'      => false,
			'outsideWebroot' => false,
			'source'         => $source,
			'dir'            => '',
			'errorCode'      => 'wp_mem_private_media_storage_public',
			'errorMessage'   => __( 'Refusing to store private workspace files inside the web-accessible root. Configure WP_MEM_PRIVATE_MEDIA_DIR outside the webroot.', 'wp-mem' ),
		);
	}

	if ( ! is_dir( $candidate ) ) {
		$created = function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $candidate ) : @mkdir( $candidate, 0700, true );
		if ( ! $created && ! is_dir( $candidate ) ) {
			return array(
				'configured'     => true,
				'protected'      => false,
				'outsideWebroot' => $outside,
				'source'         => $source,
				'dir'            => '',
				'errorCode'      => 'wp_mem_private_media_storage_unavailable',
				'errorMessage'   => __( 'Could not create the private media storage directory.', 'wp-mem' ),
			);
		}
		@chmod( $candidate, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
	}

	if ( ! is_writable( $candidate ) ) {
		return array(
			'configured'     => true,
			'protected'      => false,
			'outsideWebroot' => $outside,
			'source'         => $source,
			'dir'            => '',
			'errorCode'      => 'wp_mem_private_media_storage_unwritable',
			'errorMessage'   => __( 'The private media storage directory is not writable.', 'wp-mem' ),
		);
	}

	$resolved = wp_mem_media_normalize_path( $candidate );

	return array(
		'configured'     => true,
		'protected'      => true,
		'outsideWebroot' => $outside,
		'source'         => $source,
		'dir'            => $resolved,
		'errorCode'      => '',
		'errorMessage'   => '',
	);
}

/**
 * Resolve the active private media storage directory or return a WP_Error.
 *
 * @return array{dir:string,outsideWebroot:bool}|WP_Error
 */
function wp_mem_media_private_storage_dir() {
	$status = wp_mem_media_private_storage_status();
	if ( empty( $status['protected'] ) || '' === $status['dir'] ) {
		return new WP_Error(
			$status['errorCode'] ?: 'wp_mem_private_media_storage_unavailable',
			$status['errorMessage'] ?: __( 'Protected private media storage is unavailable.', 'wp-mem' ),
			array( 'status' => 503 )
		);
	}
	return array(
		'dir'            => $status['dir'],
		'outsideWebroot' => $status['outsideWebroot'],
	);
}

/**
 * Check whether an attachment's physical bytes are stored in wp-mem private storage.
 *
 * @param int $attachment_id Attachment post ID.
 * @return bool
 */
function wp_mem_media_is_private_stored( int $attachment_id ): bool {
	if ( $attachment_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
		return false;
	}
	return '1' === (string) get_post_meta( $attachment_id, WP_MEM_MEDIA_META_PRIVATE, true )
		&& '' !== (string) get_post_meta( $attachment_id, WP_MEM_MEDIA_META_FILE, true );
}

/**
 * Check whether a post is an explicitly public, password-free non-database page or post.
 *
 * @param mixed $post Candidate WP_Post or ID.
 * @return bool
 */
function wp_mem_media_is_public_document( $post ): bool {
	if ( ! ( $post instanceof WP_Post ) ) {
		$post = function_exists( 'get_post' ) ? get_post( absint( $post ) ) : null;
	}
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}
	if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
		return false;
	}
	if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
		return false;
	}
	return 0 === (int) get_post_meta( $post->ID, '_wp_mem_db', true );
}

/**
 * Determine whether a workspace parent requires permission checks on its attachment metadata.
 *
 * Returns false for unattached Media Library uploads (parent_id = 0), unrelated post types,
 * and explicitly public password-free pages/posts.
 *
 * @param int $parent_id Candidate parent post ID.
 * @return bool
 */
function wp_mem_media_has_nonpublic_parent( int $parent_id ): bool {
	if ( $parent_id <= 0 || ! function_exists( 'get_post' ) ) {
		return false;
	}
	$parent = get_post( $parent_id );
	if ( ! ( $parent instanceof WP_Post ) ) {
		return false;
	}
	$workspace_types = function_exists( 'wp_mem_permissions_object_types' )
		? wp_mem_permissions_object_types()
		: array( 'page', 'post', 'wp_mem_record', 'wp_mem_db' );
	if ( ! in_array( $parent->post_type, $workspace_types, true ) ) {
		return false;
	}
	return ! wp_mem_media_is_public_document( $parent );
}

function wp_mem_media_parent_requires_private_storage( int $parent_id ): bool {
	return wp_mem_media_has_nonpublic_parent( $parent_id ) && ! wp_mem_media_uses_wpcom_uploads();
}

/**
 * Check whether an attachment is currently publicly deliverable (including to signed-out visitors).
 *
 * @param WP_Post $attachment Attachment post.
 * @return bool
 */
function wp_mem_media_is_publicly_deliverable( WP_Post $attachment ): bool {
	if ( 'attachment' !== $attachment->post_type || 'inherit' !== $attachment->post_status ) {
		return false;
	}
	$mime = strtolower( trim( (string) get_post_mime_type( $attachment ) ) );
	if ( '' !== $mime && in_array( $mime, wp_mem_media_blocked_mimes(), true ) ) {
		return false;
	}
	$parent_id = (int) $attachment->post_parent;
	if ( $parent_id > 0 ) {
		return wp_mem_media_is_public_document( $parent_id );
	}
	return ! wp_mem_media_is_private_stored( (int) $attachment->ID );
}

/**
 * Build the protected delivery URL for an attachment.
 *
 * Uses a single primary query argument (`?wp_mem_media=<id>`) so it works identically
 * under plain and pretty permalinks, never leaks confidential filenames in URLs, and
 * validates cleanly in Gutenberg block save HTML.
 *
 * @param int    $attachment_id Attachment ID.
 * @param string $size          Optional registered intermediate size name (omitted for full).
 * @param bool   $download      Whether to force Content-Disposition: attachment.
 * @return string
 */
function wp_mem_media_protected_url( int $attachment_id, string $size = '', bool $download = false ): string {
	$args = array( WP_MEM_MEDIA_QUERY_VAR => $attachment_id );
	if ( '' !== $size && 'full' !== $size ) {
		$args['wp_mem_size'] = sanitize_key( $size );
	}
	if ( $download ) {
		$args['wp_mem_download'] = '1';
	}
	return add_query_arg( $args, home_url( '/' ) );
}

/**
 * Resolve the physical disk path of a privately stored attachment (or one of its sizes).
 *
 * Strictly verifies the resolved file resides inside wp_mem_media_private_storage_dir()
 * and is a regular readable file (never a symlink).
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $size          Optional intermediate image size name.
 * @return string|false Absolute path on disk or false.
 */
function wp_mem_media_resolve_private_disk_path( int $attachment_id, string $size = '' ) {
	if ( ! wp_mem_media_is_private_stored( $attachment_id ) ) {
		return false;
	}
	$storage = wp_mem_media_private_storage_dir();
	if ( is_wp_error( $storage ) ) {
		return false;
	}
	$base = rtrim( $storage['dir'], '/' );

	$rel = wp_mem_media_validate_relative_path( (string) get_post_meta( $attachment_id, WP_MEM_MEDIA_META_FILE, true ) );
	if ( null === $rel ) {
		return false;
	}

	if ( '' !== $size && 'full' !== $size ) {
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) && ! empty( $meta['sizes'][ $size ]['file'] ) && is_string( $meta['sizes'][ $size ]['file'] ) ) {
			$size_file = basename( str_replace( '\\', '/', $meta['sizes'][ $size ]['file'] ) );
			$dir_part  = dirname( $rel );
			$candidate = ( '.' === $dir_part || '' === $dir_part ) ? $size_file : ( $dir_part . '/' . $size_file );
			$valid_sub = wp_mem_media_validate_relative_path( $candidate );
			if ( null !== $valid_sub ) {
				$rel = $valid_sub;
			}
		}
	}

	$full = $base . '/' . $rel;
	if ( is_link( $full ) ) {
		return false;
	}
	$real_full = @realpath( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on unresolved paths; false return is handled.
	if ( false === $real_full ) {
		return false;
	}
	$norm_full = str_replace( '\\', '/', $real_full );
	$norm_base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
	if ( ! str_starts_with( $norm_full, $norm_base ) ) {
		return false;
	}
	return $real_full;
}

/**
 * Return structured storage & delivery truth for an attachment.
 *
 * Guarantees a public upload in wp-content/uploads/ is never reported as private/protected.
 *
 * @param WP_Post $attachment Attachment post.
 * @return array{storage:string,isPrivate:bool,publiclyRetrievable:bool,url:string,downloadUrl:string}
 */
function wp_mem_media_storage_descriptor( WP_Post $attachment ): array {
	$att_id   = (int) $attachment->ID;
	$stored   = wp_mem_media_is_private_stored( $att_id );
	$pub_del  = wp_mem_media_is_publicly_deliverable( $attachment );
	$url      = $stored ? wp_mem_media_protected_url( $att_id ) : (string) wp_get_attachment_url( $att_id );
	$dl_url   = $stored ? wp_mem_media_protected_url( $att_id, '', true ) : $url;
	$private  = $stored && ! $pub_del;

	return array(
		'storage'             => $stored ? 'protected' : 'public',
		'isPrivate'           => $private,
		'publiclyRetrievable' => ! $private,
		'url'                 => esc_url_raw( $url ),
		'downloadUrl'         => esc_url_raw( $dl_url ),
	);
}

/**
 * Check whether a viewer may see/open an attachment inside a document they can already read.
 *
 * Preserves intentionally public Media Library reuse (unattached public uploads in standard
 * uploads/) on readable documents while keeping private, private-parent, and unattached
 * private uploads strictly protected.
 *
 * @param mixed        $attachment Candidate WP_Post or attachment ID.
 * @param WP_Post|null $document   Optional containing document already checked readable.
 * @param int          $user_id    Optional user ID (defaults to current user).
 * @return bool
 */
function wp_mem_media_can_view_in_document( $attachment, ?WP_Post $document = null, int $user_id = 0 ): bool {
	$post = ( $attachment instanceof WP_Post ) ? $attachment : get_post( absint( $attachment ) );
	if ( ! ( $post instanceof WP_Post ) || 'attachment' !== $post->post_type ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
		return false;
	}

	$uid = $user_id > 0 ? absint( $user_id ) : get_current_user_id();

	if ( function_exists( 'wp_mem_permissions_can_access_attachment' ) && wp_mem_permissions_can_access_attachment( $post, $uid ) ) {
		return true;
	}

	// Allow intentionally public unattached Media Library items already embedded on a readable document.
	if ( $document instanceof WP_Post && 0 === (int) $post->post_parent && 'inherit' === $post->post_status ) {
		if ( wp_mem_media_is_private_stored( (int) $post->ID ) ) {
			return false;
		}
		$mime = strtolower( trim( (string) get_post_mime_type( $post ) ) );
		if ( '' !== $mime && in_array( $mime, wp_mem_media_blocked_mimes(), true ) ) {
			return false;
		}
		$can_read_doc = false;
		if ( $uid > 0 ) {
			if ( function_exists( 'wp_mem_sharing_can' ) ) {
				$can_read_doc = wp_mem_sharing_can( (int) $document->ID, 'read', $uid );
			} elseif ( function_exists( 'wp_mem_document_can_read' ) && $uid === (int) get_current_user_id() ) {
				$can_read_doc = wp_mem_document_can_read( $document );
			}
		} elseif ( wp_mem_media_is_public_document( $document ) ) {
			$can_read_doc = true;
		}
		if ( $can_read_doc ) {
			return true;
		}
	}

	return false;
}

/**
 * Verify that a file on disk is a regular readable file with a valid %PDF- header.
 *
 * @param string $file_path Absolute path on disk.
 * @return bool
 */
function wp_mem_media_is_valid_pdf_file( string $file_path ): bool {
	if ( '' === $file_path || is_link( $file_path ) || ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
		return false;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Opens verified local file to inspect the leading 1024-byte %PDF- header.
	$fh = @fopen( $file_path, 'rb' );
	if ( ! is_resource( $fh ) ) {
		return false;
	}
	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads first 1024 bytes of local file for %PDF- magic header verification.
		$head = fread( $fh, 1024 );
	} finally {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes local file handle opened for PDF header verification.
		fclose( $fh );
	}
	return is_string( $head ) && false !== strpos( $head, '%PDF-' );
}

/**
 * Check whether a URL is a same-origin HTTP/HTTPS URL for this WordPress site.
 *
 * @param string $url Candidate URL.
 * @return bool
 */
function wp_mem_media_is_same_origin_url( string $url ): bool {
	$url = trim( $url );
	if ( '' === $url ) {
		return false;
	}
	$parsed = wp_parse_url( $url );
	$home   = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $parsed ) || ! is_array( $home ) ) {
		return false;
	}
	$scheme = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return false;
	}
	$home_scheme = strtolower( (string) ( $home['scheme'] ?? '' ) );
	$host        = strtolower( (string) ( $parsed['host'] ?? '' ) );
	$home_host   = strtolower( (string) ( $home['host'] ?? '' ) );
	if ( '' === $host || $host !== $home_host || $scheme !== $home_scheme ) {
		return false;
	}
	$port      = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );
	$home_port = isset( $home['port'] ) ? (int) $home['port'] : ( 'https' === $home_scheme ? 443 : 80 );
	return $port === $home_port;
}

/**
 * Validate a parsed core/file block for safe inline PDF preview in the workspace reader (#16).
 *
 * Shared single source of truth used by both the workspace reader REST payload and
 * list-page-media / MCP so every surface agrees on what the current account can open.
 *
 * @param array<string, mixed> $block    Parsed Gutenberg block array.
 * @param WP_Post|null         $document Optional containing document.
 * @param int                  $user_id  Optional viewer user ID.
 * @return array<string, mixed>
 */
function wp_mem_media_validate_file_preview( array $block, ?WP_Post $document = null, int $user_id = 0 ): array {
	$name   = (string) ( $block['blockName'] ?? '' );
	$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$html   = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
	$att_id = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;

	$att_post  = $att_id > 0 ? get_post( $att_id ) : null;
	$is_att    = ( $att_post instanceof WP_Post ) && 'attachment' === $att_post->post_type;
	$can_view  = $is_att && wp_mem_media_can_view_in_document( $att_post, $document, $user_id );
	$mime      = $is_att ? strtolower( trim( (string) get_post_mime_type( $att_post ) ) ) : '';
	$disk_path = $can_view ? get_attached_file( $att_post->ID ) : false;
	$file_ok   = is_string( $disk_path ) && '' !== $disk_path && is_file( $disk_path ) && ! is_link( $disk_path );
	$pdf_ok    = $file_ok && 'application/pdf' === $mime && wp_mem_media_is_valid_pdf_file( $disk_path );
	$desc      = $can_view ? wp_mem_media_storage_descriptor( $att_post ) : null;
	$url       = $desc ? $desc['url'] : '';
	$same_orig = '' !== $url && wp_mem_media_is_same_origin_url( $url );

	$eval = wp_mem_media_evaluate_pdf_preview(
		array(
			'blockName'         => $name,
			'displayPreview'    => ! empty( $attrs['displayPreview'] ),
			'hasNativeEmbed'    => false !== stripos( $html, '<object' ),
			'attachmentId'      => $att_id,
			'isAttachment'      => $is_att,
			'canAccess'         => $can_view,
			'mimeType'          => $mime,
			'fileExists'        => $file_ok,
			'validPdfSignature' => $pdf_ok,
			'isSameOriginUrl'   => $same_orig,
			'previewHeight'     => isset( $attrs['previewHeight'] ) ? (int) $attrs['previewHeight'] : 600,
		)
	);

	if ( empty( $eval['allowed'] ) || ! $is_att || ! $desc ) {
		return $eval;
	}

	$label = '';
	if ( preg_match( '#<a\b(?![^>]*\bdownload\b)[^>]*>(.*?)</a>#is', $html, $m ) ) {
		$label = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
	}
	$filename = is_string( $disk_path ) && '' !== $disk_path ? wp_basename( $disk_path ) : '';
	if ( '' === $label ) {
		$raw_title = html_entity_decode( wp_strip_all_tags( (string) $att_post->post_title ), ENT_QUOTES, 'UTF-8' );
		$label     = '' !== trim( $raw_title ) ? trim( $raw_title ) : $filename;
	}

	return array(
		'allowed'             => true,
		'display'             => 'inline-pdf',
		'height'              => $eval['height'],
		'reason'              => $eval['reason'],
		'attachmentId'        => (int) $att_post->ID,
		'url'                 => $desc['url'],
		'downloadUrl'         => $desc['downloadUrl'],
		'filename'            => sanitize_text_field( $filename ),
		'title'               => $label,
		'mimeType'            => 'application/pdf',
		'storage'             => $desc['storage'],
		'isPrivate'           => $desc['isPrivate'],
		'publiclyRetrievable' => $desc['publiclyRetrievable'],
	);
}

// =========================================================================
// Scoped upload routing into protected private storage
// =========================================================================

/**
 * Push a scoped private upload context and attach the temporary upload_dir filter.
 *
 * @param int $parent_id Owning parent ID (0 for explicit private unattached upload).
 * @return array{dir:string,subdir:string}|WP_Error
 */
function wp_mem_media_begin_private_upload( int $parent_id ) {
	$storage = wp_mem_media_private_storage_dir();
	if ( is_wp_error( $storage ) ) {
		return $storage;
	}

	try {
		$token = bin2hex( random_bytes( 8 ) );
	} catch ( Exception $e ) {
		$token = substr( hash( 'sha256', uniqid( 'wpmem', true ) ), 0, 16 );
	}

	$ym     = gmdate( 'Y/m' );
	$subdir = '/' . $ym . '/' . $token;
	$path   = rtrim( $storage['dir'], '/' ) . $subdir;

	if ( ! is_dir( $path ) ) {
		$ok = function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $path ) : @mkdir( $path, 0700, true );
		if ( ! $ok && ! is_dir( $path ) ) {
			return new WP_Error(
				'wp_mem_private_media_storage_unavailable',
				__( 'Could not create private media upload directory.', 'wp-mem' ),
				array( 'status' => 503 )
			);
		}
		@chmod( $path, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
	}

	if ( ! isset( $GLOBALS['wp_mem_media_upload_stack'] ) || ! is_array( $GLOBALS['wp_mem_media_upload_stack'] ) ) {
		$GLOBALS['wp_mem_media_upload_stack'] = array();
	}

	$entry = array(
		'parent_id' => $parent_id,
		'basedir'   => rtrim( $storage['dir'], '/' ),
		'subdir'    => $subdir,
		'path'      => $path,
	);
	$GLOBALS['wp_mem_media_upload_stack'][] = $entry;

	if ( 1 === count( $GLOBALS['wp_mem_media_upload_stack'] ) ) {
		add_filter( 'upload_dir', 'wp_mem_media_filter_upload_dir', 999 );
	}

	return array(
		'dir'    => $entry['basedir'],
		'subdir' => $subdir,
	);
}

/**
 * Pop the active private upload context and remove upload_dir filter when stack empties.
 *
 * @return void
 */
function wp_mem_media_end_private_upload(): void {
	if ( empty( $GLOBALS['wp_mem_media_upload_stack'] ) || ! is_array( $GLOBALS['wp_mem_media_upload_stack'] ) ) {
		return;
	}
	array_pop( $GLOBALS['wp_mem_media_upload_stack'] );
	if ( empty( $GLOBALS['wp_mem_media_upload_stack'] ) ) {
		remove_filter( 'upload_dir', 'wp_mem_media_filter_upload_dir', 999 );
	}
}

/**
 * Execute an upload/sideload callback inside a scoped private storage context when required.
 *
 * Fails closed with WP_Error (503) if private storage is required and unavailable.
 *
 * @param int      $parent_id     Target parent ID (0 if unattached).
 * @param callable $callback      Upload/sideload callable.
 * @param bool     $force_private Whether to require private storage even when parent_id is 0.
 * @return mixed
 */
function wp_mem_media_with_private_upload( int $parent_id, callable $callback, bool $force_private = false ) {
	$needs_private = $force_private || wp_mem_media_parent_requires_private_storage( $parent_id );
	if ( ! $needs_private ) {
		return $callback();
	}

	$started = wp_mem_media_begin_private_upload( $parent_id );
	if ( is_wp_error( $started ) ) {
		return $started;
	}

	try {
		return $callback();
	} finally {
		wp_mem_media_end_private_upload();
	}
}

/**
 * Temporary upload_dir filter active ONLY while writing a private workspace attachment.
 *
 * @param array<string, mixed> $uploads WordPress upload directory descriptor.
 * @return array<string, mixed>
 */
function wp_mem_media_filter_upload_dir( array $uploads ): array {
	if ( empty( $GLOBALS['wp_mem_media_upload_stack'] ) || ! is_array( $GLOBALS['wp_mem_media_upload_stack'] ) ) {
		return $uploads;
	}
	$ctx = end( $GLOBALS['wp_mem_media_upload_stack'] );
	if ( ! is_array( $ctx ) ) {
		return $uploads;
	}

	$pending_base = add_query_arg( array( WP_MEM_MEDIA_QUERY_VAR => 'pending' ), home_url( '/' ) );

	$uploads['basedir'] = $ctx['basedir'];
	$uploads['subdir']  = $ctx['subdir'];
	$uploads['path']    = $ctx['path'];
	$uploads['baseurl'] = $pending_base;
	$uploads['url']     = $pending_base;
	$uploads['error']   = false;
	return $uploads;
}

/**
 * Intercept POST /wp/v2/media uploads targeting a private workspace document before
 * WordPress writes bytes to public uploads.
 *
 * @param mixed           $response Existing REST response.
 * @param array           $handler  Route handler.
 * @param WP_REST_Request $request  REST request.
 * @return mixed
 */
function wp_mem_media_rest_before_upload( $response, $handler, $request ) {
	if ( is_wp_error( $response ) || ! ( $request instanceof WP_REST_Request ) ) {
		return $response;
	}
	if ( 'POST' !== $request->get_method() ) {
		return $response;
	}
	if ( ! preg_match( '#^/wp/v2/media/?$#i', $request->get_route() ) ) {
		return $response;
	}

	$parent_id = absint( $request->get_param( 'post' ) );
	if ( ! wp_mem_media_parent_requires_private_storage( $parent_id ) ) {
		return $response;
	}

	$started = wp_mem_media_begin_private_upload( $parent_id );
	if ( is_wp_error( $started ) ) {
		return $started;
	}

	$GLOBALS['wp_mem_media_rest_upload_active'] = true;
	return $response;
}

/**
 * Clean up scoped private REST upload context and filter private items out of
 * GET /wp/v2/media collection responses for unauthorized viewers.
 *
 * Hooked on rest_request_after_callbacks so both HTTP REST and internal rest_do_request()
 * calls enforce collection filtering and clean up the upload context.
 *
 * @param WP_HTTP_Response|WP_Error|mixed $response Response.
 * @param array                           $handler  Route handler.
 * @param WP_REST_Request                 $request  Request.
 * @return mixed
 */
function wp_mem_media_rest_after_callbacks( $response, $handler, $request ) {
	if ( ! empty( $GLOBALS['wp_mem_media_rest_upload_active'] ) ) {
		unset( $GLOBALS['wp_mem_media_rest_upload_active'] );
		wp_mem_media_end_private_upload();
	}

	if ( ! ( $request instanceof WP_REST_Request ) || ! ( $response instanceof WP_HTTP_Response ) ) {
		return $response;
	}
	if ( 'GET' !== $request->get_method() || 200 !== $response->get_status() ) {
		return $response;
	}
	if ( ! preg_match( '#^/wp/v2/media/?$#i', $request->get_route() ) ) {
		return $response;
	}

	$data = $response->get_data();
	if ( ! is_array( $data ) ) {
		return $response;
	}

	$filtered = array();
	$changed  = false;
	foreach ( $data as $item ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) ) {
			$filtered[] = $item;
			continue;
		}
		$att = get_post( absint( $item['id'] ) );
		if ( ! ( $att instanceof WP_Post ) || 'attachment' !== $att->post_type ) {
			$filtered[] = $item;
			continue;
		}
		$must_guard = wp_mem_media_is_private_stored( (int) $att->ID )
			|| 'private' === $att->post_status
			|| wp_mem_media_has_nonpublic_parent( (int) $att->post_parent );

		if ( $must_guard && ! wp_mem_media_can_deliver_attachment( $att ) ) {
			$changed = true;
			continue;
		}
		$filtered[] = $item;
	}

	if ( $changed ) {
		$response->set_data( $filtered );
	}
	return $response;
}

/**
 * Fallback cleanup if a REST request short-circuits before rest_request_after_callbacks.
 *
 * @param WP_HTTP_Response $result  Response.
 * @param WP_REST_Server   $server  Server.
 * @param WP_REST_Request  $request Request.
 * @return WP_HTTP_Response
 */
function wp_mem_media_rest_post_dispatch( $result, $server, $request ) {
	if ( ! empty( $GLOBALS['wp_mem_media_rest_upload_active'] ) ) {
		unset( $GLOBALS['wp_mem_media_rest_upload_active'] );
		wp_mem_media_end_private_upload();
	}
	return $result;
}

/**
 * Intercept wp-admin/async-upload.php and media_handle_upload() uploads targeting a
 * private workspace document before bytes reach public uploads.
 *
 * @param array<string, mixed> $file Uploaded file array from $_FILES.
 * @return array<string, mixed>
 */
function wp_mem_media_upload_prefilter( array $file ): array {
	if ( ! empty( $GLOBALS['wp_mem_media_upload_stack'] ) ) {
		return $file;
	}
	if ( ! is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
		return $file;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core verifies upload nonce before calling wp_handle_upload.
	$parent_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;
	if ( $parent_id <= 0 || ! wp_mem_media_parent_requires_private_storage( $parent_id ) ) {
		return $file;
	}

	$started = wp_mem_media_begin_private_upload( $parent_id );
	if ( is_wp_error( $started ) ) {
		$file['error'] = $started->get_error_message();
		return $file;
	}

	$GLOBALS['wp_mem_media_async_upload_active'] = true;
	return $file;
}

/**
 * Clean up scoped private async-upload context if upload fails or finishes.
 *
 * @param array<string, mixed> $upload Upload result.
 * @return array<string, mixed>
 */
function wp_mem_media_after_handle_upload( array $upload ): array {
	if ( ! empty( $upload['error'] ) && ! empty( $GLOBALS['wp_mem_media_async_upload_active'] ) ) {
		unset( $GLOBALS['wp_mem_media_async_upload_active'] );
		wp_mem_media_end_private_upload();
	}
	return $upload;
}

/**
 * Mark newly created attachments stored in private media storage with protected metadata.
 *
 * @param int $attachment_id Created attachment post ID.
 * @return void
 */
function wp_mem_media_on_add_attachment( int $attachment_id ): void {
	$active = ! empty( $GLOBALS['wp_mem_media_upload_stack'] ) && is_array( $GLOBALS['wp_mem_media_upload_stack'] );
	if ( ! $active ) {
		return;
	}

	$ctx = end( $GLOBALS['wp_mem_media_upload_stack'] );
	if ( ! is_array( $ctx ) || empty( $ctx['basedir'] ) ) {
		return;
	}

	$raw_meta = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
	$base     = rtrim( str_replace( '\\', '/', (string) $ctx['basedir'] ), '/' );
	$rel      = str_replace( '\\', '/', $raw_meta );
	if ( str_starts_with( $rel, $base . '/' ) ) {
		$rel = substr( $rel, strlen( $base ) + 1 );
	}
	$valid_rel = wp_mem_media_validate_relative_path( $rel );
	if ( null !== $valid_rel ) {
		update_post_meta( $attachment_id, WP_MEM_MEDIA_META_PRIVATE, '1' );
		update_post_meta( $attachment_id, WP_MEM_MEDIA_META_FILE, $valid_rel );
		update_post_meta( $attachment_id, '_wp_attached_file', $valid_rel );

		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->posts ) ) {
			$post = get_post( $attachment_id );
			if ( $post instanceof WP_Post && false !== strpos( (string) $post->guid, WP_MEM_MEDIA_QUERY_VAR . '=pending' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- GUID is not writable through wp_update_post(); cache is cleared immediately below.
				$wpdb->update(
					$wpdb->posts,
					array( 'guid' => wp_mem_media_protected_url( $attachment_id ) ),
					array( 'ID' => $attachment_id ),
					array( '%s' ),
					array( '%d' )
				);
				clean_post_cache( $attachment_id );
			}
		}
	}

	if ( ! empty( $GLOBALS['wp_mem_media_async_upload_active'] ) ) {
		unset( $GLOBALS['wp_mem_media_async_upload_active'] );
		wp_mem_media_end_private_upload();
	}
}

/**
 * Strip the private media storage base directory inside _wp_relative_upload_path()
 * so absolute server filesystem paths never enter _wp_attached_file or _wp_attachment_metadata.
 *
 * @param string $new_path Computed relative path.
 * @param string $path     Original path.
 * @return string
 */
function wp_mem_media_filter_relative_upload_path( $new_path, $path ) {
	$status = wp_mem_media_private_storage_status();
	if ( empty( $status['protected'] ) || '' === $status['dir'] ) {
		return $new_path;
	}
	$norm_base = rtrim( str_replace( '\\', '/', $status['dir'] ), '/' ) . '/';
	$norm_path = str_replace( '\\', '/', (string) $path );
	if ( str_starts_with( $norm_path, $norm_base ) ) {
		return ltrim( substr( $norm_path, strlen( $norm_base ) ), '/' );
	}
	$real_path = @realpath( (string) $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on paths outside allowed directories; false return is handled.
	if ( false !== $real_path ) {
		$norm_real = str_replace( '\\', '/', $real_path );
		if ( str_starts_with( $norm_real, $norm_base ) ) {
			return ltrim( substr( $norm_real, strlen( $norm_base ) ), '/' );
		}
	}
	return $new_path;
}

/**
 * Resolve get_attached_file() into private media storage for private-stored attachments.
 *
 * @param string|false $file          Default resolved file path.
 * @param int          $attachment_id Attachment ID.
 * @return string|false
 */
function wp_mem_media_filter_attached_file( $file, $attachment_id ) {
	$att_id = (int) $attachment_id;
	if ( ! wp_mem_media_is_private_stored( $att_id ) ) {
		return $file;
	}
	$resolved = wp_mem_media_resolve_private_disk_path( $att_id );
	return false !== $resolved ? $resolved : false;
}

/**
 * Rewrite wp_get_attachment_url() to the protected delivery endpoint for private-stored files.
 *
 * @param string $url           Default URL.
 * @param int    $attachment_id Attachment ID.
 * @return string
 */
function wp_mem_media_filter_attachment_url( $url, $attachment_id ) {
	$att_id = (int) $attachment_id;
	if ( ! wp_mem_media_is_private_stored( $att_id ) ) {
		return $url;
	}
	return wp_mem_media_protected_url( $att_id );
}

/**
 * Rewrite intermediate image sizes to protected delivery URLs for private-stored images.
 *
 * @param bool|array   $downsize Existing short-circuit value.
 * @param int          $id       Attachment ID.
 * @param string|int[] $size     Requested size.
 * @return bool|array
 */
function wp_mem_media_filter_image_downsize( $downsize, $id, $size ) {
	if ( $downsize ) {
		return $downsize;
	}
	$att_id = (int) $id;
	if ( ! wp_mem_media_is_private_stored( $att_id ) ) {
		return false;
	}
	$is_image = wp_attachment_is_image( $att_id );
	$meta     = wp_get_attachment_metadata( $att_id );
	if ( ! $is_image && ( ! is_array( $meta ) || empty( $meta['sizes'] ) ) ) {
		return false;
	}

	if ( is_string( $size ) && 'full' !== $size && is_array( $meta ) && ! empty( $meta['sizes'][ $size ] ) ) {
		$info = $meta['sizes'][ $size ];
		return array(
			wp_mem_media_protected_url( $att_id, $size ),
			(int) ( $info['width'] ?? 0 ),
			(int) ( $info['height'] ?? 0 ),
			true,
		);
	}
	if ( ! $is_image && is_array( $meta ) && ! empty( $meta['sizes']['full'] ) ) {
		$info = $meta['sizes']['full'];
		return array(
			wp_mem_media_protected_url( $att_id, 'full' ),
			(int) ( $info['width'] ?? 0 ),
			(int) ( $info['height'] ?? 0 ),
			false,
		);
	}

	$width  = is_array( $meta ) && ! empty( $meta['width'] ) ? (int) $meta['width'] : 0;
	$height = is_array( $meta ) && ! empty( $meta['height'] ) ? (int) $meta['height'] : 0;
	return array(
		wp_mem_media_protected_url( $att_id ),
		$width,
		$height,
		false,
	);
}

/**
 * Prevent core from synthesizing /wp-content/uploads/ srcset URLs for private-stored images.
 *
 * @param array|false $sources       Srcset sources.
 * @param array       $size_array    Width and height.
 * @param string      $image_src     Image src URL.
 * @param array       $image_meta    Attachment metadata.
 * @param int         $attachment_id Attachment ID.
 * @return array|false
 */
function wp_mem_media_filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
	if ( wp_mem_media_is_private_stored( (int) $attachment_id ) ) {
		return false;
	}
	return $sources;
}

/**
 * Local sibling files WordPress retains for a single attachment. In addition
 * to thumbnails, core keeps the big-image original and image-editor backups.
 *
 * @return string[] Unique basenames only.
 */
function wp_mem_media_related_filenames( array $metadata, array $backups ): array {
	$names = array( $metadata['original_image'] ?? null );
	foreach ( array( $metadata['sizes'] ?? array(), $backups ) as $entries ) {
		if ( is_array( $entries ) ) {
			$names = array_merge( $names, array_column( $entries, 'file' ) );
		}
	}
	$files = array();
	foreach ( $names as $name ) {
		if ( is_string( $name ) && ! str_contains( $name, '/' ) && null !== wp_mem_media_validate_relative_path( $name ) ) {
			$files[] = $name;
		}
	}
	return array_values( array_unique( $files ) );
}

/**
 * Delete private-stored bytes and any generated intermediate sizes when an attachment is deleted.
 *
 * @param int $attachment_id Attachment ID being deleted.
 * @return void
 */
function wp_mem_media_on_delete_attachment( int $attachment_id ): void {
	if ( ! wp_mem_media_is_private_stored( $attachment_id ) ) {
		return;
	}
	$storage = wp_mem_media_private_storage_dir();
	if ( is_wp_error( $storage ) ) {
		return;
	}
	$base      = rtrim( str_replace( '\\', '/', $storage['dir'] ), '/' ) . '/';
	$main_path = wp_mem_media_resolve_private_disk_path( $attachment_id );
	$leaf_dir  = false !== $main_path ? dirname( $main_path ) : '';

	if ( '' !== $leaf_dir && str_starts_with( str_replace( '\\', '/', $main_path ), $base ) ) {
		$meta    = wp_get_attachment_metadata( $attachment_id );
		$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		foreach ( wp_mem_media_related_filenames( (array) $meta, (array) $backups ) as $name ) {
			$file = $leaf_dir . '/' . $name;
			if ( $file !== $main_path && ! is_link( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	if ( false !== $main_path && str_starts_with( str_replace( '\\', '/', $main_path ), $base ) && is_file( $main_path ) ) {
		wp_delete_file( $main_path );
	}

	// Clean up the per-upload random leaf directory if now empty.
	if ( '' !== $leaf_dir ) {
		$norm_leaf = rtrim( str_replace( '\\', '/', $leaf_dir ), '/' ) . '/';
		if ( str_starts_with( $norm_leaf, $base ) && $norm_leaf !== $base && is_dir( $leaf_dir ) ) {
			$remaining = @scandir( $leaf_dir );
			if ( is_array( $remaining ) && 0 === count( array_diff( $remaining, array( '.', '..' ) ) ) ) {
				@rmdir( $leaf_dir );
			}
		}
	}
}

// =========================================================================
// Visibility transition migration (Public -> Private protects exclusive child files)
// =========================================================================

/**
 * Check whether an attachment is referenced by any public, password-free page or post
 * other than $exclude_post_id. Preserves intentionally public reuse.
 *
 * @param int    $attachment_id   Attachment ID.
 * @param string $attachment_url  Attachment URL.
 * @param int    $exclude_post_id Document ID currently transitioning.
 * @return bool
 */
function wp_mem_media_is_referenced_on_other_public_doc( int $attachment_id, string $attachment_url, int $exclude_post_id ): bool {
	$public_docs = get_posts(
		array(
			'post_type'              => array( 'page', 'post' ),
			'post_status'            => 'publish',
			'post__not_in'           => array( $exclude_post_id ),
			'posts_per_page'         => -1,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		)
	);

	foreach ( $public_docs as $doc ) {
		if ( ! ( $doc instanceof WP_Post ) || ! wp_mem_media_is_public_document( $doc ) ) {
			continue;
		}
		if ( (int) get_post_thumbnail_id( $doc->ID ) === $attachment_id ) {
			return true;
		}
		$content = (string) $doc->post_content;
		if ( '' === $content ) {
			continue;
		}
		if ( '' !== $attachment_url && false !== strpos( $content, $attachment_url ) ) {
			return true;
		}
		if ( 1 === preg_match( '/"id"\s*:\s*' . $attachment_id . '\b/', $content ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Migrate a single public-uploads attachment into protected private storage outside webroot.
 *
 * Copies and verifies SHA-256 checksums before unlinking public bytes so data is never lost.
 *
 * @param WP_Post $attachment Attachment post to migrate.
 * @return array{migrated:bool,oldUrl:string,newUrl:string}
 */
function wp_mem_media_migrate_attachment_to_private( WP_Post $attachment ): array {
	$att_id = (int) $attachment->ID;
	if ( wp_mem_media_is_private_stored( $att_id ) ) {
		$url = wp_mem_media_protected_url( $att_id );
		return array( 'migrated' => false, 'oldUrl' => $url, 'newUrl' => $url );
	}

	$storage = wp_mem_media_private_storage_dir();
	if ( is_wp_error( $storage ) ) {
		return array( 'migrated' => false, 'oldUrl' => '', 'newUrl' => '' );
	}

	$old_url   = (string) wp_get_attachment_url( $att_id );
	$disk_path = get_attached_file( $att_id );
	if ( ! is_string( $disk_path ) || '' === $disk_path || is_link( $disk_path ) || ! is_file( $disk_path ) || ! is_readable( $disk_path ) ) {
		return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
	}

	$uploads   = wp_get_upload_dir();
	$real_file = @realpath( $disk_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on paths outside allowed directories; false return is handled.
	$real_up   = ! empty( $uploads['basedir'] ) ? @realpath( (string) $uploads['basedir'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on paths outside allowed directories; false return is handled.
	if ( false === $real_file || false === $real_up ) {
		return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
	}
	$norm_file = str_replace( '\\', '/', $real_file );
	$norm_up   = rtrim( str_replace( '\\', '/', $real_up ), '/' ) . '/';
	if ( ! str_starts_with( $norm_file, $norm_up ) ) {
		return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
	}

	try {
		$token = bin2hex( random_bytes( 8 ) );
	} catch ( Exception $e ) {
		$token = substr( hash( 'sha256', uniqid( 'wpmem', true ) ), 0, 16 );
	}
	$rel_dir  = gmdate( 'Y/m' ) . '/' . $token;
	$dest_dir = rtrim( $storage['dir'], '/' ) . '/' . $rel_dir;
	if ( ! is_dir( $dest_dir ) ) {
		$ok = function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $dest_dir ) : @mkdir( $dest_dir, 0700, true );
		if ( ! $ok && ! is_dir( $dest_dir ) ) {
			return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
		}
		@chmod( $dest_dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
	}

	$basename  = wp_basename( $real_file );
	$dest_file = $dest_dir . '/' . $basename;
	$src_hash  = (string) hash_file( 'sha256', $real_file );
	if ( '' === $src_hash || ! @copy( $real_file, $dest_file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Filesystem copy warnings are suppressed and failure is handled via boolean return check.
		return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
	}
	if ( (string) hash_file( 'sha256', $dest_file ) !== $src_hash ) {
		wp_delete_file( $dest_file );
		return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
	}
	@chmod( $dest_file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.

	// Verify every available file before updating metadata or removing any public copy.
	$copied_subs = array();
	$meta        = wp_get_attachment_metadata( $att_id );
	$backups     = get_post_meta( $att_id, '_wp_attachment_backup_sizes', true );
	$src_dir     = dirname( $real_file );
	foreach ( wp_mem_media_related_filenames( (array) $meta, (array) $backups ) as $name ) {
		$sub_src = $src_dir . '/' . $name;
		if ( $name === $basename || is_link( $sub_src ) || ! is_file( $sub_src ) ) {
			continue;
		}
		$sub_dst  = $dest_dir . '/' . $name;
		$sub_hash = hash_file( 'sha256', $sub_src );
		if ( ! $sub_hash || ! copy( $sub_src, $sub_dst ) || hash_file( 'sha256', $sub_dst ) !== $sub_hash ) {
			foreach ( array_merge( array( $dest_file, $sub_dst ), array_keys( $copied_subs ) ) as $partial ) {
				if ( is_file( $partial ) ) {
					wp_delete_file( $partial );
				}
			}
			return array( 'migrated' => false, 'oldUrl' => $old_url, 'newUrl' => '' );
		}
		@chmod( $sub_dst, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort permission hardening; filesystems that disallow chmod may emit warnings.
		$copied_subs[ $sub_dst ] = $sub_src;
	}

	$rel_path = $rel_dir . '/' . $basename;
	update_post_meta( $att_id, WP_MEM_MEDIA_META_PRIVATE, '1' );
	update_post_meta( $att_id, WP_MEM_MEDIA_META_FILE, $rel_path );
	update_post_meta( $att_id, '_wp_attached_file', $rel_path );
	if ( is_array( $meta ) && isset( $meta['file'] ) ) {
		$meta['file'] = $rel_path;
		wp_update_attachment_metadata( $att_id, $meta );
	}

	// Remove public files from webroot now that private copies are verified.
	wp_delete_file( $real_file );
	foreach ( $copied_subs as $sub_src ) {
		wp_delete_file( $sub_src );
	}

	return array(
		'migrated' => true,
		'oldUrl'   => $old_url,
		'newUrl'   => wp_mem_media_protected_url( $att_id ),
	);
}

/**
 * When a workspace document transitions from public to private/draft/password-protected,
 * migrate exclusive child attachments out of public uploads into protected private storage.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post      $post    Post after save.
 * @param bool         $update  Whether this is an update.
 * @param WP_Post|null $before  Post before save.
 * @return void
 */
function wp_mem_media_sync_document_visibility( $post_id, $post, $update, $before ): void {
	static $running = false;
	if ( $running || ! $update || ! ( $post instanceof WP_Post ) ) {
		return;
	}
	if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
		return;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return;
	}
	// Only act when the document is now non-public and was previously public.
	if ( wp_mem_media_is_public_document( $post ) || wp_mem_media_uses_wpcom_uploads() ) {
		return;
	}
	$was_public = ( $before instanceof WP_Post )
		&& 'publish' === $before->post_status
		&& '' === (string) $before->post_password
		&& 0 === (int) get_post_meta( $post->ID, '_wp_mem_db', true );
	if ( ! $was_public ) {
		return;
	}

	$children = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_parent'    => (int) $post->ID,
			'post_status'    => array( 'inherit', 'private' ),
			'posts_per_page' => -1,
			'no_found_rows'  => true,
		)
	);
	if ( empty( $children ) ) {
		return;
	}

	$replacements = array();
	foreach ( $children as $child ) {
		if ( ! ( $child instanceof WP_Post ) || wp_mem_media_is_private_stored( (int) $child->ID ) ) {
			continue;
		}
		$old_url = (string) wp_get_attachment_url( $child->ID );
		if ( wp_mem_media_is_referenced_on_other_public_doc( (int) $child->ID, $old_url, (int) $post->ID ) ) {
			continue;
		}
		$migrated = wp_mem_media_migrate_attachment_to_private( $child );
		if ( ! empty( $migrated['migrated'] ) && '' !== $migrated['oldUrl'] && '' !== $migrated['newUrl'] ) {
			$replacements[ $migrated['oldUrl'] ] = $migrated['newUrl'];
		}
	}

	if ( empty( $replacements ) ) {
		return;
	}

	$content = (string) $post->post_content;
	$updated = strtr( $content, $replacements );
	if ( $updated !== $content ) {
		$running = true;
		try {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => (int) $post->ID,
						'post_content' => $updated,
					)
				)
			);
		} finally {
			$running = false;
		}
	}
}

// =========================================================================
// Authorized HTTP byte delivery (`/?wp_mem_media=<id>`)
// =========================================================================

/**
 * Determine whether the given (or current) user may receive an attachment's bytes.
 *
 * @param WP_Post $attachment Attachment post.
 * @param int     $user_id    Optional user ID (0 means current user).
 * @return bool
 */
function wp_mem_media_can_deliver_attachment( WP_Post $attachment, int $user_id = 0 ): bool {
	if ( 'attachment' !== $attachment->post_type || in_array( $attachment->post_status, array( 'trash', 'auto-draft' ), true ) ) {
		return false;
	}
	$mime = strtolower( trim( (string) get_post_mime_type( $attachment ) ) );
	if ( '' !== $mime && in_array( $mime, wp_mem_media_blocked_mimes(), true ) ) {
		return false;
	}
	if ( wp_mem_media_is_publicly_deliverable( $attachment ) ) {
		return true;
	}
	$uid = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $uid <= 0 ) {
		return false;
	}
	if ( function_exists( 'wp_mem_permissions_can_access_attachment' ) ) {
		return wp_mem_permissions_can_access_attachment( $attachment, $uid );
	}
	return user_can( $uid, 'read_post', $attachment->ID );
}

/**
 * Prepare a protected byte delivery response (headers, byte range, disk path, status).
 *
 * Designed to be both invoked by the live HTTP endpoint and directly asserted in PHP
 * integration tests without terminating the CLI process.
 *
 * @param int                  $attachment_id Candidate attachment ID.
 * @param array<string, mixed> $options       Optional userId, size, download, range, method.
 * @return array<string, mixed>
 */
function wp_mem_media_prepare_delivery( int $attachment_id, array $options = array() ): array {
	$method  = strtoupper( (string) ( $options['method'] ?? 'GET' ) );
	$user_id = array_key_exists( 'userId', $options ) ? (int) $options['userId'] : (int) get_current_user_id();

	$deny = static function ( int $status, string $code, string $message, array $extra_headers = array() ): array {
		return array(
			'ok'           => false,
			'status'       => $status,
			'errorCode'    => $code,
			'errorMessage' => $message,
			'headers'      => array_merge(
				array(
					'Content-Type'           => 'text/plain; charset=UTF-8',
					'Cache-Control'          => 'private, no-store, no-cache, must-revalidate',
					'Pragma'                 => 'no-cache',
					'Vary'                   => 'Cookie',
					'X-Content-Type-Options' => 'nosniff',
				),
				$extra_headers
			),
			'filePath'     => '',
			'start'        => 0,
			'length'       => 0,
			'totalSize'    => 0,
			'filename'     => null,
			'mimeType'     => null,
		);
	};

	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		return $deny( 405, 'wp_mem_media_method_not_allowed', __( 'Method not allowed.', 'wp-mem' ), array( 'Allow' => 'GET, HEAD' ) );
	}

	$post = $attachment_id > 0 ? get_post( $attachment_id ) : null;
	if ( ! ( $post instanceof WP_Post ) || 'attachment' !== $post->post_type ) {
		return $deny(
			$user_id > 0 ? 403 : 401,
			'wp_mem_media_forbidden',
			__( 'You do not have permission to access this file.', 'wp-mem' )
		);
	}

	$parent_id = (int) $post->post_parent;
	$parent    = $parent_id > 0 ? get_post( $parent_id ) : null;
	$stored    = wp_mem_media_is_private_stored( (int) $post->ID );
	$mime      = strtolower( trim( (string) get_post_mime_type( $post ) ) );

	$policy = wp_mem_media_evaluate_policy(
		array(
			'action'                 => 'deliver',
			'userId'                 => $user_id,
			'attachmentStatus'       => (string) $post->post_status,
			'storedPrivately'        => $stored,
			'mimeType'               => $mime,
			'download'               => ! empty( $options['download'] ),
			'parentId'               => $parent_id,
			'parentType'             => $parent instanceof WP_Post ? (string) $parent->post_type : '',
			'parentStatus'           => $parent instanceof WP_Post ? (string) $parent->post_status : '',
			'parentPassword'         => $parent instanceof WP_Post ? (string) $parent->post_password : '',
			'parentIsDatabaseRecord' => $parent instanceof WP_Post && (int) get_post_meta( $parent->ID, '_wp_mem_db', true ) > 0,
			'canAccessAttachment'    => $user_id > 0 && wp_mem_media_can_deliver_attachment( $post, $user_id ),
		)
	);

	if ( empty( $policy['allowed'] ) ) {
		return $deny(
			(int) $policy['status'],
			'wp_mem_media_forbidden',
			__( 'You do not have permission to access this file.', 'wp-mem' )
		);
	}

	$size = isset( $options['size'] ) && is_string( $options['size'] ) ? sanitize_key( $options['size'] ) : '';
	if ( $stored ) {
		$disk_path = wp_mem_media_resolve_private_disk_path( (int) $post->ID, $size );
	} else {
		$disk_path = get_attached_file( (int) $post->ID );
		if ( is_string( $disk_path ) && '' !== $size && 'full' !== $size ) {
			$meta = wp_get_attachment_metadata( (int) $post->ID );
			if ( is_array( $meta ) && ! empty( $meta['sizes'][ $size ]['file'] ) ) {
				$candidate = dirname( $disk_path ) . '/' . basename( str_replace( '\\', '/', (string) $meta['sizes'][ $size ]['file'] ) );
				if ( is_file( $candidate ) && ! is_link( $candidate ) ) {
					$disk_path = $candidate;
				}
			}
		}
	}

	if ( ! is_string( $disk_path ) || '' === $disk_path || is_link( $disk_path ) || ! is_file( $disk_path ) || ! is_readable( $disk_path ) ) {
		return $deny( 404, 'wp_mem_media_missing', __( 'The requested file is unavailable.', 'wp-mem' ) );
	}

	$total_size = (int) filesize( $disk_path );
	$filename   = wp_basename( $disk_path );
	$mime_out   = '' !== $mime ? $mime : 'application/octet-stream';

	$status = 200;
	$start  = 0;
	$length = $total_size;
	$headers = array(
		'Content-Type'                  => $mime_out,
		'Content-Disposition'           => wp_mem_media_content_disposition( $filename, (string) $policy['disposition'] ),
		'Cache-Control'                 => (string) $policy['cacheControl'],
		'Pragma'                        => 'no-cache',
		'Vary'                          => 'Cookie',
		'X-Content-Type-Options'        => 'nosniff',
		'X-Frame-Options'               => 'SAMEORIGIN',
		'Content-Security-Policy'       => "frame-ancestors 'self'",
		'Cross-Origin-Resource-Policy'  => 'same-origin',
		'Accept-Ranges'                 => 'bytes',
	);

	$range_header = isset( $options['range'] ) && is_string( $options['range'] ) ? trim( $options['range'] ) : '';
	if ( '' !== $range_header && $total_size > 0 ) {
		$parsed_range = wp_mem_media_parse_range_header( $range_header, $total_size );
		if ( is_array( $parsed_range ) ) {
			if ( ! empty( $parsed_range['unsatisfiable'] ) ) {
				return $deny(
					416,
					'wp_mem_media_range_not_satisfiable',
					__( 'Requested byte range is not satisfiable.', 'wp-mem' ),
					array( 'Content-Range' => 'bytes */' . $total_size )
				);
			}
			$status                   = 206;
			$start                    = (int) $parsed_range['start'];
			$length                   = (int) $parsed_range['length'];
			$headers['Content-Range'] = sprintf( 'bytes %d-%d/%d', $start, (int) $parsed_range['end'], $total_size );
		}
	}

	$headers['Content-Length'] = (string) $length;

	return array(
		'ok'                  => true,
		'status'              => $status,
		'headers'             => $headers,
		'filePath'            => $disk_path,
		'start'               => $start,
		'length'              => $length,
		'totalSize'           => $total_size,
		'filename'            => $filename,
		'mimeType'            => $mime_out,
		'storage'             => $policy['storage'],
		'isPrivate'           => $policy['isPrivate'],
		'publiclyRetrievable' => $policy['publiclyRetrievable'],
		'disposition'         => $policy['disposition'],
	);
}

/**
 * Serve protected media bytes on `/?wp_mem_media=<id>` before the front-end workspace query runs.
 *
 * @return void
 */
function wp_mem_media_handle_request(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only authenticated media delivery endpoint.
	if ( ! isset( $_GET[ WP_MEM_MEDIA_QUERY_VAR ] ) ) {
		return;
	}
	if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only authenticated media delivery query parameter.
	$att_id   = is_scalar( $_GET[ WP_MEM_MEDIA_QUERY_VAR ] ) ? absint( wp_unslash( $_GET[ WP_MEM_MEDIA_QUERY_VAR ] ) ) : 0;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only authenticated media delivery query parameter.
	$size     = isset( $_GET['wp_mem_size'] ) && is_string( $_GET['wp_mem_size'] ) ? sanitize_key( wp_unslash( $_GET['wp_mem_size'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only authenticated media delivery query parameter.
	$download = isset( $_GET['wp_mem_download'] ) && '1' === sanitize_key( wp_unslash( $_GET['wp_mem_download'] ) );
	$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	$range    = isset( $_SERVER['HTTP_RANGE'] ) && is_string( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';

	$prepared = wp_mem_media_prepare_delivery(
		$att_id,
		array(
			'method'   => $method,
			'size'     => $size,
			'download' => $download,
			'range'    => $range,
		)
	);

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	status_header( (int) $prepared['status'] );
	foreach ( $prepared['headers'] as $name => $value ) {
		header( $name . ': ' . $value );
	}

	if ( empty( $prepared['ok'] ) ) {
		if ( 'HEAD' !== $method ) {
			echo (string) $prepared['errorMessage']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain error body.
		}
		exit;
	}

	if ( 'HEAD' === $method || 0 === (int) $prepared['length'] ) {
		exit;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams verified local private attachment without buffering into PHP memory.
	$fh = @fopen( (string) $prepared['filePath'], 'rb' );
	if ( ! is_resource( $fh ) ) {
		status_header( 500 );
		exit;
	}

	try {
		$start = (int) $prepared['start'];
		if ( $start > 0 ) {
			fseek( $fh, $start );
		}
		$remaining = (int) $prepared['length'];
		$chunk     = 65536;
		while ( $remaining > 0 && ! feof( $fh ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streams 64 KiB binary attachment chunks for HTTP Range/download delivery.
			$buf = fread( $fh, min( $chunk, $remaining ) );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			echo $buf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified binary attachment bytes.
			$remaining -= strlen( $buf );
		}
	} finally {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes local binary attachment stream.
		fclose( $fh );
	}

	exit;
}

/**
 * Guard direct WordPress attachment permalinks (`/?attachment_id=<id>`) for private-stored
 * or non-public workspace attachments so metadata/titles never leak.
 *
 * @return void
 */
function wp_mem_media_guard_attachment_template(): void {
	if ( ! function_exists( 'is_attachment' ) || ! is_attachment() ) {
		return;
	}
	$att = get_queried_object();
	if ( ! ( $att instanceof WP_Post ) || 'attachment' !== $att->post_type ) {
		return;
	}
	$must_guard = wp_mem_media_is_private_stored( (int) $att->ID )
		|| 'private' === $att->post_status
		|| wp_mem_media_has_nonpublic_parent( (int) $att->post_parent );

	if ( ! $must_guard || wp_mem_media_can_deliver_attachment( $att ) ) {
		return;
	}

	$status = is_user_logged_in() ? 403 : 401;
	nocache_headers();
	wp_die(
		esc_html__( 'You do not have permission to access this file.', 'wp-mem' ),
		esc_html__( 'Forbidden', 'wp-mem' ),
		array( 'response' => absint( $status ) )
	);
}

/**
 * Keep rendered media blocks aligned with protected delivery URLs and strip blocks
 * referencing unauthorized private-stored attachments on front-end renders too.
 *
 * @param string               $block_content Rendered block HTML.
 * @param array<string, mixed> $block         Parsed block.
 * @return string
 */
function wp_mem_media_filter_rendered_block( string $block_content, array $block ): string {
	$name = (string) ( $block['blockName'] ?? '' );
	if ( ! in_array( $name, array( 'core/file', 'core/image', 'core/audio', 'core/video' ), true ) ) {
		return $block_content;
	}
	$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$att_id = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;
	if ( $att_id <= 0 ) {
		return $block_content;
	}
	$att = get_post( $att_id );
	if ( ! ( $att instanceof WP_Post ) || 'attachment' !== $att->post_type ) {
		return $block_content;
	}
	if ( ! wp_mem_media_is_private_stored( $att_id ) ) {
		return $block_content;
	}
	if ( ! wp_mem_media_can_deliver_attachment( $att ) ) {
		return '';
	}

	$canonical = wp_mem_media_protected_url( $att_id );
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$proc = new WP_HTML_Tag_Processor( $block_content );
		while ( $proc->next_tag() ) {
			$tag = strtoupper( (string) $proc->get_tag() );
			if ( 'core/file' === $name ) {
				if ( 'A' === $tag && null !== $proc->get_attribute( 'href' ) ) {
					$proc->set_attribute( 'href', $canonical );
				} elseif ( 'OBJECT' === $tag && null !== $proc->get_attribute( 'data' ) ) {
					$proc->set_attribute( 'data', $canonical );
				}
			} elseif ( 'core/image' === $name && 'IMG' === $tag ) {
				$proc->set_attribute( 'src', $canonical );
				$proc->remove_attribute( 'srcset' );
			} elseif ( ( 'core/audio' === $name && 'AUDIO' === $tag ) || ( 'core/video' === $name && 'VIDEO' === $tag ) ) {
				$proc->set_attribute( 'src', $canonical );
			}
		}
		return $proc->get_updated_html();
	}

	return $block_content;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'pre-upload-ui', 'wp_mem_media_render_upload_warning' );
	add_action( 'admin_notices', 'wp_mem_media_library_warning' );
	add_action( 'enqueue_block_editor_assets', 'wp_mem_media_enqueue_upload_warning' );
	add_action( 'parse_request', 'wp_mem_media_handle_request', 0 );
	add_action( 'template_redirect', 'wp_mem_media_guard_attachment_template', 0 );
	add_action( 'add_attachment', 'wp_mem_media_on_add_attachment', 1 );
	add_action( 'delete_attachment', 'wp_mem_media_on_delete_attachment', 10 );
	add_action( 'wp_after_insert_post', 'wp_mem_media_sync_document_visibility', 20, 4 );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'rest_request_before_callbacks', 'wp_mem_media_rest_before_upload', 5, 3 );
	add_filter( 'rest_request_after_callbacks', 'wp_mem_media_rest_after_callbacks', 99, 3 );
	add_filter( 'rest_post_dispatch', 'wp_mem_media_rest_post_dispatch', 99, 3 );
	add_filter( 'wp_handle_upload_prefilter', 'wp_mem_media_upload_prefilter', 5 );
	add_filter( 'wp_handle_upload', 'wp_mem_media_after_handle_upload', 99 );
	add_filter( '_wp_relative_upload_path', 'wp_mem_media_filter_relative_upload_path', 10, 2 );
	add_filter( 'get_attached_file', 'wp_mem_media_filter_attached_file', 10, 2 );
	add_filter( 'wp_get_attachment_url', 'wp_mem_media_filter_attachment_url', 10, 2 );
	add_filter( 'image_downsize', 'wp_mem_media_filter_image_downsize', 10, 3 );
	add_filter( 'wp_calculate_image_srcset', 'wp_mem_media_filter_srcset', 10, 5 );
	add_filter( 'render_block', 'wp_mem_media_filter_rendered_block', 20, 2 );
}
