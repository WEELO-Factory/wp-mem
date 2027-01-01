<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_CAPTURE_TASK_DRAFT_OPTION' ) ) {
	define( 'WP_MEM_CAPTURE_TASK_DRAFT_OPTION', 'wp_mem_capture_task_draft' );
}
if ( ! defined( 'WP_MEM_SEARCH_COMMENTS_BATCH_SIZE' ) ) {
	define( 'WP_MEM_SEARCH_COMMENTS_BATCH_SIZE', 250 );
}
if ( ! defined( 'WP_MEM_SEARCH_COMMENTS_MAX_BATCHES' ) ) {
	define( 'WP_MEM_SEARCH_COMMENTS_MAX_BATCHES', 20 );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_commands_register_routes' );
	add_action( 'wp_mem_sharing_grants_updated', 'wp_mem_commands_on_sharing_grants_updated', 10, 2 );
	add_action( 'wp_mem_ownership_transferred_post', 'wp_mem_commands_on_ownership_transferred', 10, 4 );
	add_action( 'set_user_role', 'wp_mem_commands_on_user_role_changed', 10, 3 );
	add_action( 'add_user_role', 'wp_mem_commands_on_user_role_added', 10, 2 );
	add_action( 'wp_trash_post', 'wp_mem_commands_on_database_removed', 10, 1 );
	add_action( 'before_delete_post', 'wp_mem_commands_on_database_removed', 10, 1 );
}

function wp_mem_commands_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/search',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_commands_rest_search',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(
				'q'      => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'type'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 'all',
					'sanitize_callback' => 'sanitize_key',
				),
				'author' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'from'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'to'     => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'limit'  => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 25,
					'sanitize_callback' => 'absint',
				),
				'offset' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/capture/destinations',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_commands_rest_capture_destinations',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/capture/matches',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_commands_rest_capture_matches',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(
				'title'      => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'text'       => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
				'kind'       => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 'note',
					'sanitize_callback' => 'sanitize_key',
				),
				'databaseId' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'limit'      => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 5,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/capture',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_commands_rest_capture',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(
				'kind'            => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 'note',
					'sanitize_callback' => 'sanitize_key',
				),
				'title'           => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'text'            => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
				'databaseId'      => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'parentId'        => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'targetId'        => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'baseVersion'     => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'ownerId'         => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'dueDate'         => array(
					'type'    => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => '',
				),
				'clientRequestId' => array(
					'type'    => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => '',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/capture/access-request',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_commands_rest_capture_access_request',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(
				'databaseId' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'note'       => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/capture/draft',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_commands_rest_get_capture_draft',
				'permission_callback' => 'wp_mem_commands_rest_can_capture',
				'args'                => array(),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_commands_rest_save_capture_draft',
				'permission_callback' => 'wp_mem_commands_rest_can_capture',
				'args'                => array(
					'title'      => array(
						'type'    => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default' => '',
					),
					'text'       => array(
						'type'    => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default' => '',
					),
					'ownerId'    => array(
						'default' => 0,
					),
					'dueDate'    => array(
						'default' => '',
					),
					'databaseId' => array(
						'default' => 0,
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_commands_rest_delete_capture_draft',
				'permission_callback' => 'wp_mem_commands_rest_can_capture',
				'args'                => array(),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/inbox',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_commands_rest_inbox',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(
				'summary'         => array( 'type' => 'boolean', 'default' => false , 'validate_callback' => 'rest_validate_request_arg'),
				'followUpPage'    => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 1,
					'minimum'           => 1,
					'sanitize_callback' => 'absint',
				),
				'followUpPerPage' => array(
					'type'              => 'integer',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => 12,
					'minimum'           => 1,
					'maximum'           => 25,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/inbox/read',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_commands_rest_inbox_read',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
			'args'                => array(
				'all'  => array(
					'type'    => 'boolean',
					'validate_callback' => 'rest_validate_request_arg',
					'default' => false,
				),
				'id'   => array(
					'type'              => 'string',
					'validate_callback' => 'rest_validate_request_arg',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'read' => array(
					'type' => 'boolean',
					'validate_callback' => 'rest_validate_request_arg',
				),
			),
		)
	);
}


function wp_mem_commands_rest_can_read(): bool|WP_Error {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to access the workspace.', 'wp-mem' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	return true;
}


function wp_mem_commands_rest_can_capture(): bool|WP_Error {
	$base = wp_mem_commands_rest_can_read();
	if ( is_wp_error( $base ) ) {
		return $base;
	}
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Check whether a specific user may read a workspace database (`wp_mem_db`).
 *
 * @param int|WP_Post $db_or_id Database post or ID.
 */
function wp_mem_commands_user_can_read_db( int $user_id, int|WP_Post $db_or_id ): bool {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 || ! user_can( $user_id, 'read' ) ) {
		return false;
	}

	if ( function_exists( 'post_type_exists' ) && ! post_type_exists( 'wp_mem_db' ) ) {
		return false;
	}

	$db = get_post( $db_or_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type ) {
		return false;
	}

	if ( in_array( $db->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	if ( '' !== (string) $db->post_password ) {
		if ( ! user_can( $user_id, 'edit_post', $db->ID ) ) {
			return false;
		}
	}

	$can_shared = function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db->ID, 'read', $user_id );
	if ( in_array( $db->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return user_can( $user_id, 'edit_post', $db->ID ) || $can_shared;
	}

	return user_can( $user_id, 'read_post', $db->ID ) || $can_shared;
}

/**
 * Check whether the current user may read a workspace database (`wp_mem_db`).
 *
 * @param int|WP_Post $db_or_id Database post or ID.
 */
function wp_mem_commands_can_read_db( int|WP_Post $db_or_id ): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	return wp_mem_commands_user_can_read_db( get_current_user_id(), $db_or_id );
}

/**
 * Check whether a specific user may create task records inside a database (`wp_mem_db`).
 *
 * @param int|WP_Post $db_or_id Database post or ID.
 */
function wp_mem_commands_user_can_create_in_db( int $user_id, int|WP_Post $db_or_id ): bool {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 || ! user_can( $user_id, 'edit_pages' ) ) {
		return false;
	}

	if ( function_exists( 'post_type_exists' ) && ! post_type_exists( 'wp_mem_db' ) ) {
		return false;
	}

	$db = get_post( $db_or_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type ) {
		return false;
	}

	if ( in_array( $db->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	$can_shared = function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db->ID, 'edit', $user_id );
	return user_can( $user_id, 'edit_post', $db->ID ) || $can_shared;
}

/**
 * Check whether the current user may create task records inside a database (`wp_mem_db`).
 *
 * @param int|WP_Post $db_or_id Database post or ID.
 */
function wp_mem_commands_can_create_in_db( int|WP_Post $db_or_id ): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	return wp_mem_commands_user_can_create_in_db( get_current_user_id(), $db_or_id );
}

/**
 * Check whether the current user may edit a workspace page.
 *
 * @param int|WP_Post $post_or_id Page post or ID.
 */
function wp_mem_commands_can_edit_page( int|WP_Post $post_or_id ): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	$post = get_post( $post_or_id );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}

	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	$can_shared = function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $post->ID, 'edit' );
	return current_user_can( 'edit_post', $post->ID ) || $can_shared;
}


function wp_mem_commands_safe_title( WP_Post $post ): string {
	$raw = isset( $post->post_title ) ? wp_strip_all_tags( (string) $post->post_title ) : '';
	$raw = trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	return '' !== $raw ? $raw : __( 'Untitled', 'wp-mem' );
}

/**
 * Recursively resolve core/button blocks for the current viewer so restricted standalone
 * button targets never leak labels into plain-text search or capture snippets.
 *
 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_commands_mask_button_blocks( array $blocks ): array {
	$out = array();
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		if ( 'core/button' === ( $block['blockName'] ?? '' ) && function_exists( 'wp_mem_feature_25_render_button' ) ) {
			$html     = (string) ( $block['innerHTML'] ?? '' );
			$resolved = wp_mem_feature_25_render_button( $html, $block );
			if ( '' === trim( (string) $resolved ) ) {
				continue;
			}
			$block['innerHTML']    = (string) $resolved;
			$block['innerContent'] = array( (string) $resolved );
		} elseif ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$before               = count( $block['innerBlocks'] );
			$block['innerBlocks'] = wp_mem_commands_mask_button_blocks( $block['innerBlocks'] );
			if ( count( $block['innerBlocks'] ) !== $before && isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				$keep    = count( $block['innerBlocks'] );
				$seen    = 0;
				$rebuilt = array();
				foreach ( $block['innerContent'] as $chunk ) {
					if ( null === $chunk ) {
						if ( $seen < $keep ) {
							$rebuilt[] = null;
							++$seen;
						}
					} else {
						$rebuilt[] = $chunk;
					}
				}
				$block['innerContent'] = $rebuilt;
			}
		}
		$out[] = $block;
	}
	return $out;
}

/**
 * Convert viewer-filtered post body HTML into viewer-safe plain text for search matching
 * and snippets, masking inaccessible inline mentions, private links, and standalone buttons.
 *
 * @param string $raw_body Viewer-filtered block HTML.
 */
function wp_mem_commands_viewer_plain_body( string $raw_body ): string {
	$body = (string) $raw_body;
	if ( '' === trim( $body ) ) {
		return '';
	}

	if ( false !== strpos( $body, 'wp-block-button__link' )
		&& function_exists( 'parse_blocks' )
		&& function_exists( 'serialize_blocks' )
		&& function_exists( 'wp_mem_feature_25_render_button' ) ) {
		$body = serialize_blocks( wp_mem_commands_mask_button_blocks( parse_blocks( $body ) ) );
	}

	if ( function_exists( 'wp_mem_mentions_render_resolved_html' ) ) {
		$body = (string) wp_mem_mentions_render_resolved_html( $body );
	}

	if ( function_exists( 'wp_mem_feature_24_resolve_inline_links_html' ) ) {
		$body = (string) wp_mem_feature_24_resolve_inline_links_html( $body );
	}

	return wp_mem_commands_plain_text( $body );
}

/**
 * Strip shortcodes, block comments, and HTML to plain normalized text.
 *
 * @param string $html Raw post or comment content.
 */
function wp_mem_commands_plain_text( string $html ): string {
	$text = (string) $html;
	$text = preg_replace( '/<!--\s*\/?wp:[^>]*-->/', ' ', $text );
	if ( function_exists( 'strip_shortcodes' ) ) {
		$text = strip_shortcodes( $text );
	}
	$text = wp_strip_all_tags( $text, true );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = preg_replace( '/\s+/u', ' ', $text );
	return trim( (string) $text );
}


function wp_mem_commands_is_empty_draft( string $status, string $content ): bool {
	if ( 'draft' !== $status ) {
		return false;
	}

	$body = preg_replace( '~<!--\s*/?wp:paragraph\b.*?-->|</?(?:p|br)\b[^>]*>~is', '', $content );
	return null !== $body && 1 === preg_match( '/^[\s\x{200B}\x{FEFF}]*$/u', html_entity_decode( $body, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * Return sharing and audience metadata for a readable search or Quick capture result.
 *
 * Reuses the same visibility and active grant/link checks as Recent and Document,
 * omitting fields when optional modules are unavailable rather than guessing.
 *
 * @param WP_Post|object $post Readable non-record page or post.
 * @return array{visibility?: string, hasShares?: bool}
 */
function wp_mem_commands_result_sharing_meta( mixed $post ): array {
	if ( ! is_object( $post ) || ! in_array( (string) ( $post->post_type ?? '' ), array( 'page', 'post' ), true ) ) {
		return array();
	}

	if ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $post ) > 0 ) {
		return array();
	}

	$meta = array();
	if ( function_exists( 'wp_mem_document_visibility' ) ) {
		$meta['visibility'] = wp_mem_document_visibility( $post );
	}

	// A missing optional tree/sharing module cannot establish that the page is unshared.
	if ( $post instanceof WP_Post && function_exists( 'wp_mem_tree_page_has_other_grants' ) ) {
		$meta['hasShares'] = (bool) wp_mem_tree_page_has_other_grants( $post, (int) $post->post_author );
	} elseif ( function_exists( 'wp_mem_sharing_is_shared' ) ) {
		$meta['hasShares'] = (bool) wp_mem_sharing_is_shared( (int) ( $post->ID ?? 0 ), (int) ( $post->post_author ?? 0 ) );
	}

	return $meta;
}

/**
 * Case-insensitive substring check with multibyte fallback.
 *
 * @param string $haystack Text to search.
 * @param string $needle   Query phrase.
 * @return int|false Match offset or false.
 */
function wp_mem_commands_stripos( string $haystack, string $needle ): int|bool {
	if ( '' === $needle ) {
		return 0;
	}
	if ( function_exists( 'mb_stripos' ) ) {
		return mb_stripos( $haystack, $needle, 0, 'UTF-8' );
	}
	return stripos( $haystack, $needle );
}

/**
 * Multibyte-safe substring helper.
 *
 * @param string   $text   Input text.
 * @param int      $start  Start index.
 */
function wp_mem_commands_substr( string $text, int $start, ?int $length = null ): string {
	if ( function_exists( 'mb_substr' ) ) {
		return null === $length ? mb_substr( $text, $start, null, 'UTF-8' ) : mb_substr( $text, $start, $length, 'UTF-8' );
	}
	return null === $length ? substr( $text, $start ) : substr( $text, $start, $length );
}

/**
 * Multibyte-safe string length helper.
 *
 * @param string $text Input text.
 */
function wp_mem_commands_strlen( string $text ): int {
	if ( function_exists( 'mb_strlen' ) ) {
		return mb_strlen( $text, 'UTF-8' );
	}
	return strlen( $text );
}

/**
 * Build a concise plain-text snippet centered on the search query when present.
 *
 * @param string $text    Plain text source.
 * @param string $query   Search phrase.
 * @param int    $max_len Maximum snippet length.
 */
function wp_mem_commands_make_snippet( string $text, string $query = '', int $max_len = 160 ): string {
	$text = trim( (string) $text );
	if ( '' === $text ) {
		return '';
	}

	$len = wp_mem_commands_strlen( $text );
	if ( $len <= $max_len ) {
		return $text;
	}

	$start = 0;
	if ( '' !== $query ) {
		$pos = wp_mem_commands_stripos( $text, $query );
		if ( false !== $pos ) {
			$start = max( 0, $pos - 48 );
		}
	}

	$slice = wp_mem_commands_substr( $text, $start, $max_len );
	$slice = trim( $slice );

	if ( $start > 0 ) {
		$slice = '…' . $slice;
	}
	if ( $start + $max_len < $len ) {
		$slice .= '…';
	}

	return $slice;
}

/**
 * Validate a YYYY-MM-DD date string.
 *
 * @param string $value Raw date input.
 * @return string Normalized YYYY-MM-DD or empty string.
 */
function wp_mem_commands_normalize_date( string $value ): string {
	$value = trim( (string) $value );
	if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches ) ) {
		return '';
	}
	if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ) {
		return '';
	}
	return $value;
}

/**
 * Check whether a YYYY-MM-DD item date falls within optional inclusive bounds.
 *
 * @param string $date_ymd Item date (YYYY-MM-DD).
 * @param string $from     Inclusive lower bound or empty.
 * @param string $to       Inclusive upper bound or empty.
 */
function wp_mem_commands_date_in_range( string $date_ymd, string $from, string $to ): bool {
	if ( '' === $from && '' === $to ) {
		return true;
	}
	if ( '' === $date_ymd ) {
		return false;
	}
	if ( '' !== $from && $date_ymd < $from ) {
		return false;
	}
	if ( '' !== $to && $date_ymd > $to ) {
		return false;
	}
	return true;
}

/**
 * Resolve a display name for a WordPress user ID.
 *
 * @param string $fallback Fallback author name.
 */
function wp_mem_commands_author_name( int $user_id, string $fallback = '' ): string {
	static $cache = array();

	$user_id = absint( $user_id );
	if ( $user_id > 0 ) {
		if ( ! isset( $cache[ $user_id ] ) ) {
			$user              = get_userdata( $user_id );
			$cache[ $user_id ] = ( $user instanceof WP_User && '' !== $user->display_name )
				? sanitize_text_field( $user->display_name )
				: '';
		}
		if ( '' !== $cache[ $user_id ] ) {
			return $cache[ $user_id ];
		}
	}

	$fallback = sanitize_text_field( (string) $fallback );
	return '' !== $fallback ? $fallback : __( 'Unknown', 'wp-mem' );
}

/**
 * Sanitize record custom fields associative array for search & response.
 *
 * @param mixed   $raw    Raw `_wp_mem_fields` meta value.
 * @param WP_Post $record Accessible note or record.
 * @param int     $db_id  Parent database, or zero for standalone notes.
 * @return array<string, string>
 */
function wp_mem_commands_sanitize_fields( mixed $raw, mixed $record, int $db_id ): array {
	if ( ! is_array( $raw ) ) {
		return array();
	}

	// Use the same relation visibility checks as the database view. Never
	// include an inaccessible target in a match, snippet or retry response.
	if ( $db_id > 0 ) {
		if ( ! ( $record instanceof WP_Post ) || ! function_exists( 'wp_mem_databases_format_record' ) ) {
			return array();
		}
		$schema = wp_mem_databases_get_schema( $db_id );
		$raw    = array_intersect_key( $raw, wp_mem_databases_schema_map( $schema ) );
		if ( in_array( 'relation', array_column( $schema, 'type' ), true ) ) {
			$visible = wp_mem_databases_format_record( $record, $db_id, $schema );
			$raw     = array_intersect_key( $visible['fields'], $raw );
		}
	}

	$clean = array();
	foreach ( $raw as $key => $val ) {
		$field_key = sanitize_key( (string) $key );
		if ( '' === $field_key ) {
			continue;
		}
		if ( is_scalar( $val ) ) {
			$clean[ $field_key ] = sanitize_text_field( (string) $val );
		} elseif ( is_array( $val ) ) {
			$parts = array();
			foreach ( $val as $item ) {
				if ( is_scalar( $item ) ) {
					$parts[] = sanitize_text_field( (string) $item );
				}
			}
			$clean[ $field_key ] = implode( ', ', array_filter( $parts, static fn ( string $v ): bool => '' !== $v ) );
		}
	}

	return $clean;
}

/**
 * Convert a post/comment GMT datetime to ISO 8601 and Unix timestamp.
 *
 * @param string $gmt_datetime MySQL datetime in GMT.
 * @param string $local_dt     Fallback local MySQL datetime.
 * @return array{iso: string, ts: int, ymd: string}
 */
function wp_mem_commands_format_dates( string $gmt_datetime, string $local_dt ): array {
	$source = ( '' !== $gmt_datetime && '0000-00-00 00:00:00' !== $gmt_datetime ) ? $gmt_datetime : $local_dt;
	$ts     = $source ? strtotime( $source . ' UTC' ) : 0;
	if ( false === $ts ) {
		$ts = 0;
	}
	$iso = $ts > 0 ? gmdate( 'c', $ts ) : '';
	$ymd = ( '' !== $local_dt && '0000-00-00 00:00:00' !== $local_dt )
		? substr( $local_dt, 0, 10 )
		: ( $ts > 0 ? gmdate( 'Y-m-d', $ts ) : '' );

	return array(
		'iso' => $iso,
		'ts'  => $ts,
		'ymd' => $ymd,
	);
}

/**
 * Only these exact ID queries defer record and note checks to the bounded search loop.
 * A query argument or a nested WordPress query cannot opt into this lookup.
 *
 * @return WeakMap<WP_Comment_Query, bool>
 */
function wp_mem_commands_comment_batches(): mixed {
	static $queries;
	return $queries ??= new WeakMap();
}

/**
 * Iterate approved comments in bounded batches before applying page permissions.
 *
 * When $extra_args['post__in'] is supplied, scopes the SQL query to those document IDs
 * (and skips querying altogether when explicitly empty).
 *
 * @param array<string, mixed> $extra_args Additional WP_Comment_Query arguments (e.g. post__in).
 * @param array<string, mixed> $options    Optional scan controls (batch_size, max_batches, state).
 * @return Generator<int, WP_Comment>
 */
function wp_mem_commands_search_comments( array $extra_args = array(), array $options = array() ): Generator {
	$default_batch_size  = defined( 'WP_MEM_SEARCH_COMMENTS_BATCH_SIZE' ) ? (int) WP_MEM_SEARCH_COMMENTS_BATCH_SIZE : 250;
	$default_max_batches = defined( 'WP_MEM_SEARCH_COMMENTS_MAX_BATCHES' ) ? (int) WP_MEM_SEARCH_COMMENTS_MAX_BATCHES : 20;

	$batch_size  = isset( $options['batch_size'] ) ? (int) $options['batch_size'] : $default_batch_size;
	$max_batches = isset( $options['max_batches'] ) ? (int) $options['max_batches'] : $default_max_batches;

	if ( function_exists( 'apply_filters' ) ) {
		$batch_size  = (int) apply_filters( 'wp_mem_search_comments_batch_size', $batch_size, $extra_args, $options );
		$max_batches = (int) apply_filters( 'wp_mem_search_comments_max_batches', $max_batches, $extra_args, $options );
	}

	$batch_size  = max( 1, min( 500, $batch_size ) );
	$max_batches = max( 1, $max_batches );

	$state = ( isset( $options['state'] ) && is_object( $options['state'] ) ) ? $options['state'] : null;
	if ( $state ) {
		$state->batches   = 0;
		$state->scanned   = 0;
		$state->truncated = false;
	}

	if ( array_key_exists( 'post__in', $extra_args ) ) {
		$post_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $extra_args['post__in'] ) ) ) );
		if ( empty( $post_ids ) ) {
			return null;
		}
		$extra_args['post__in'] = $post_ids;
	}

	$base_args = array_merge(
		array(
			'post_type' => defined( 'WP_MEM_DOCUMENT_TYPES' ) ? WP_MEM_DOCUMENT_TYPES : array( 'page', 'post', 'wp_mem_record' ),
			'status'    => 'approve',
			'number'    => $batch_size,
			'orderby'   => array(
				'comment_date_gmt' => 'DESC',
				'comment_ID'       => 'DESC',
			),
		),
		$extra_args
	);
	$base_args['number'] = $batch_size;
	$base_args['fields'] = 'ids';

	$extra_post_where = '';
	if ( empty( $base_args['post__in'] )
		&& function_exists( 'wp_mem_workspace_posts_visibility_where' )
		&& function_exists( 'add_filter' )
		&& function_exists( 'remove_filter' )
		&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && ! empty( $GLOBALS['wpdb']->posts )
	) {
		$comment_user_id  = array_key_exists( 'user_id', $options ) && null !== $options['user_id']
			? (int) $options['user_id']
			: ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		$extra_post_where = wp_mem_workspace_posts_visibility_where( $comment_user_id, $base_args['post_type'] );
	}

	// Core looks up cached IDs before comments_clauses runs. Separate the visibility scopes.
	$base_args['cache_domain'] = 'wp-mem-search-' . md5( $extra_post_where );
	$batches                   = wp_mem_commands_comment_batches();
	$offset                    = 0;
	for ( $batch = 0; $batch < $max_batches; $batch++ ) {
		$query_args           = $base_args;
		$query_args['offset'] = $offset;
		$scan                 = new WP_Comment_Query();

		if ( '' !== $extra_post_where ) {
			$clauses_filter = static function ( mixed $clauses, mixed $query ) use ( $scan, $extra_post_where ): mixed {
				if ( $scan === $query && is_array( $clauses ) && isset( $clauses['where'] ) ) {
					$clauses['where'] .= $extra_post_where;
				}
				return $clauses;
			};
			add_filter( 'comments_clauses', $clauses_filter, 10, 2 );
		}
		$batches[ $scan ] = true;
		try {
			$ids = $scan->query( $query_args );
		} finally {
			unset( $batches[ $scan ] );
			if ( '' !== $extra_post_where ) {
				remove_filter( 'comments_clauses', $clauses_filter, 10 );
			}
		}
		if ( ! is_array( $ids ) ) {
			return null;
		}

		$count = count( $ids );
		if ( $state ) {
			++$state->batches;
			$state->scanned += $count;
		}

		// Check only this batch, without enumerating every record and private note on the site.
		if ( $ids && function_exists( '_prime_comment_caches' ) ) {
			_prime_comment_caches( $ids, false );
		}
		foreach ( $ids as $id ) {
			$comment = get_comment( $id );
			if ( ! ( $comment instanceof WP_Comment ) ) {
				continue;
			}
			$post_id = (int) $comment->comment_post_ID;
			if ( wp_mem_record_is_database_post( $post_id ) && ! wp_mem_record_can_read_comment_post( $post_id ) ) {
				continue;
			}
			if ( wp_mem_sharing_comment_is_private( $comment ) && ! wp_mem_core_notes_user_can_access_post( $post_id ) ) {
				continue;
			}
			yield $comment;
		}
		// Denied comments consume scan budget too. A full denied batch may precede a readable one.
		$offset += $count;

		if ( $count < $batch_size ) {
			return null;
		}
	}

	if ( $state ) {
		$state->truncated = true;
	}
}

/**
 * Validate and normalize an inclusive YYYY-MM-DD date range without silently swapping (#36).
 *
 * Pure helper safe to invoke in CLI unit tests.
 *
 * @param string $raw_from Raw lower bound.
 * @param string $raw_to   Raw upper bound.
 * @return array{from: string, to: string, error: string, code: string}
 */
function wp_mem_commands_validate_date_range( string $raw_from, string $raw_to ): array {
	$raw_from = trim( (string) $raw_from );
	$raw_to   = trim( (string) $raw_to );
	$from     = '' !== $raw_from ? wp_mem_commands_normalize_date( $raw_from ) : '';
	$to       = '' !== $raw_to ? wp_mem_commands_normalize_date( $raw_to ) : '';

	if ( '' !== $raw_from && '' === $from ) {
		return array(
			'from'  => '',
			'to'    => '',
			'code'  => 'wp_mem_invalid_date',
			'error' => 'Filter "from" must be a valid calendar date in YYYY-MM-DD format.',
		);
	}

	if ( '' !== $raw_to && '' === $to ) {
		return array(
			'from'  => '',
			'to'    => '',
			'code'  => 'wp_mem_invalid_date',
			'error' => 'Filter "to" must be a valid calendar date in YYYY-MM-DD format.',
		);
	}

	if ( '' !== $from && '' !== $to && $from > $to ) {
		return array(
			'from'  => $from,
			'to'    => $to,
			'code'  => 'wp_mem_invalid_date_range',
			'error' => 'The From date must be on or before the To date.',
		);
	}

	return array(
		'from'  => $from,
		'to'    => $to,
		'code'  => '',
		'error' => '',
	);
}

/**
 * Return readable, usable wiki handbook destinations for the signed-in user (#457, #496).
 *
 * Uses the shared server visibility resolver in tree.php when available, with a safe
 * fallback to WP_Mem_Feature_38_Wiki::build_index() for isolated unit tests.
 *
 * @return array<int, array{id: int, title: string, kind: string, route: array{view: string, id: int}}>
 */
function wp_mem_commands_get_accessible_wiki_homes(): array {
	if ( ! class_exists( 'WP_Mem_Feature_38_Wiki' ) || ! function_exists( 'current_user_can' ) || ! current_user_can( 'read' ) ) {
		return array();
	}

	if ( function_exists( 'wp_mem_tree_resolve_wiki_homes' ) ) {
		return wp_mem_tree_resolve_wiki_homes();
	}

	$index = WP_Mem_Feature_38_Wiki::build_index();
	if ( ! is_array( $index ) || empty( $index['totalPages'] ) || empty( $index['rootPageId'] ) ) {
		return array();
	}

	return array(
		array(
			'id'    => (int) $index['rootPageId'],
			'title' => (string) ( $index['rootTitle'] ?? 'Team Wiki' ),
			'kind'  => 'legacy',
			'route' => array(
				'view' => 'wiki',
				'id'   => 0,
			),
		),
	);
}


function wp_mem_commands_has_accessible_wiki(): bool {
	return ! empty( wp_mem_commands_get_accessible_wiki_homes() );
}

/**
 * Build permission-safe empty-search recovery guidance and actions (#385, #418, #457, #496).
 *
 * Never reveals restricted counts or titles; only reflects items accessible to the viewer,
 * and offers readable handbook destinations only when wiki content is actually accessible.
 *
 * @param array<string, mixed> $context Viewer context and applied filters.
 * @return array<string, mixed>
 */
function wp_mem_commands_build_search_recovery( array $context ): array {
	$query            = trim( (string) ( $context['query'] ?? '' ) );
	$type             = (string) ( $context['type'] ?? 'all' );
	$author           = absint( $context['author'] ?? 0 );
	$from             = (string) ( $context['from'] ?? '' );
	$to               = (string) ( $context['to'] ?? '' );
	$accessible_docs  = max( 0, (int) ( $context['accessibleDocs'] ?? 0 ) );
	$accessible_dbs   = max( 0, (int) ( $context['accessibleDbs'] ?? 0 ) );
	$can_create_page  = ! empty( $context['canCreatePage'] );
	$has_wiki_homes   = array_key_exists( 'wikiHomes', $context ) && is_array( $context['wikiHomes'] );
	$raw_wiki_homes   = $has_wiki_homes ? $context['wikiHomes'] : array();
	$wiki_homes       = array();
	if ( $accessible_docs > 0 && $has_wiki_homes ) {
		if ( function_exists( 'wp_mem_tree_normalize_wiki_homes' ) ) {
			$wiki_homes = wp_mem_tree_normalize_wiki_homes( $raw_wiki_homes );
		} else {
			$seen_home_ids = array();
			foreach ( $raw_wiki_homes as $home ) {
				if ( ! is_array( $home ) ) {
					continue;
				}
				$hid = isset( $home['id'] ) ? (int) $home['id'] : 0;
				if ( $hid <= 0 || isset( $seen_home_ids[ $hid ] ) ) {
					continue;
				}
				$seen_home_ids[ $hid ] = true;
				$kind                  = 'legacy' === (string) ( $home['kind'] ?? '' ) ? 'legacy' : 'home';
				$wiki_homes[]          = array(
					'id'    => $hid,
					'title' => trim( (string) ( $home['title'] ?? '' ) ) ?: 'Untitled',
					'kind'  => $kind,
					'route' => 'legacy' === $kind
						? array( 'view' => 'wiki', 'id' => 0 )
						: array( 'view' => 'read', 'id' => $hid ),
				);
			}
		}
	}
	$can_browse_wiki  = $accessible_docs > 0 && (
		$has_wiki_homes
			? ! empty( $wiki_homes )
			: ! empty( $context['canBrowseWiki'] )
	);
	$has_filters      = ( 'all' !== $type ) || $author > 0 || '' !== $from || '' !== $to;
	$accessible_count = $accessible_docs + $accessible_dbs;

	if ( 0 === $accessible_count ) {
		$reason  = 'workspace_empty';
		$message = 'No accessible pages or databases match. Pages shared with you appear under Shared in the sidebar. Ask a page owner to invite you or a site administrator for database access.';
	} elseif ( $has_filters ) {
		$reason  = 'filters_active';
		$message = 'No matching results with the current filters. Clear filters or broaden your search terms, or browse accessible pages and databases.';
	} else {
		$reason  = 'query_no_match';
		$message = $can_browse_wiki
			? 'No matching results in content you can access. Try broader terms, browse accessible pages or the team wiki, or ask the owner to share missing material.'
			: 'No matching results in content you can access. Try broader terms, browse accessible pages, or ask the owner to share missing material.';
	}
	if ( ! $can_browse_wiki ) {
		$message .= ' Team Wiki is unavailable because you have no wiki pages to browse.';
	}

	$suggestions = array();
	if ( $has_filters ) {
		$suggestions[] = array(
			'id'      => 'clear-filters',
			'label'   => 'Search without filters',
			'ability' => 'wp-mem/search-workspace',
		);
	}
	if ( '' !== $query ) {
		$suggestions[] = array(
			'id'      => 'clear-query',
			'label'   => 'Show all accessible items',
			'ability' => 'wp-mem/search-workspace',
		);
	}
	if ( $accessible_docs > 0 ) {
		$suggestions[] = array(
			'id'      => 'browse-pages',
			'label'   => 'Browse accessible pages',
			'ability' => 'wp-mem/get-tree',
		);
	}
	if ( $accessible_dbs > 0 ) {
		$suggestions[] = array(
			'id'      => 'browse-databases',
			'label'   => 'Browse accessible databases',
			'ability' => 'wp-mem/list-databases',
		);
	}
	if ( $can_browse_wiki ) {
		if ( ! empty( $wiki_homes ) ) {
			$offered_legacy = false;
			foreach ( $wiki_homes as $home ) {
				if ( 'legacy' === $home['kind'] ) {
					if ( ! $offered_legacy ) {
						$offered_legacy = true;
						$suggestions[]  = array(
							'id'      => 'browse-wiki',
							'label'   => 'Check the team wiki',
							'ability' => 'wp-mem/get-wiki-index',
						);
					}
				} else {
					$suggestions[] = array(
						'id'      => 'browse-wiki-home:' . $home['id'],
						'pageId'  => $home['id'],
						'label'   => 'Open ' . $home['title'],
						'ability' => 'wp-mem/get-document',
					);
				}
			}
		} else {
			$suggestions[] = array(
				'id'      => 'browse-wiki',
				'label'   => 'Check the team wiki',
				'ability' => 'wp-mem/get-wiki-index',
			);
		}
	}
	if ( $can_create_page ) {
		$suggestions[] = array(
			'id'      => 'create-page',
			'label'   => 'Start a new page',
			'ability' => 'wp-mem/create-document',
		);
	}
	$suggestions[] = array(
		'id'      => 'help',
		'label'   => 'Open Workspace help',
		'ability' => 'wp-mem/get-workspace-help',
	);

	return array(
		'reason'          => $reason,
		'accessibleCount' => $accessible_count,
		'message'         => $message,
		'wikiHomes'       => $wiki_homes,
		'suggestions'     => $suggestions,
	);
}


function wp_mem_commands_count_readable_dbs(): int {
	if ( ! post_type_exists( 'wp_mem_db' ) ) {
		return 0;
	}
	$count = 0;
	foreach (
		wp_mem_workspace_posts(
			array(
				'post_type'              => 'wp_mem_db',
				'post_status'            => array( 'publish', 'private', 'draft' ),
				'suppress_filters'       => false,
				'orderby'                => array( 'ID' => 'ASC' ),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			),
			array(
				'user_id' => get_current_user_id(),
			)
		) as $db
	) {
		if ( $db instanceof WP_Post && wp_mem_commands_can_read_db( $db ) ) {
			++$count;
		}
	}
	return $count;
}


function wp_mem_commands_rest_search( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$query  = trim( (string) $request->get_param( 'q' ) );
	$type   = (string) $request->get_param( 'type' );
	$author = absint( $request->get_param( 'author' ) );
	$limit  = absint( $request->get_param( 'limit' ) );
	$offset = absint( $request->get_param( 'offset' ) );

	$date_check = wp_mem_commands_validate_date_range(
		(string) $request->get_param( 'from' ),
		(string) $request->get_param( 'to' )
	);
	if ( '' !== $date_check['error'] ) {
		return new WP_Error(
			$date_check['code'],
			$date_check['error'],
			array( 'status' => 400 )
		);
	}
	$from = $date_check['from'];
	$to   = $date_check['to'];

	if ( ! in_array( $type, array( 'all', 'page', 'post', 'comment', 'record' ), true ) ) {
		$type = 'all';
	}
	if ( $limit < 1 ) {
		$limit = 25;
	} elseif ( $limit > 50 ) {
		$limit = 50;
	}

	$results         = array();
	$authors         = array();
	$page_cache      = array();
	$db_cache        = array();
	$accessible_docs = 0;

	$include_comments         = ( 'all' === $type || 'comment' === $type );
	$collect_comment_results  = $include_comments && ( '' !== $query || 'comment' === $type || $author > 0 || '' !== $from || '' !== $to );

	$post_scan_state = new stdClass();
	$page_query      = wp_mem_workspace_posts(
		array(
			'post_type'              => WP_MEM_DOCUMENT_TYPES,
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'suppress_filters'       => false,
			'orderby'                => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		),
		array(
			'user_id' => get_current_user_id(),
			'state'   => $post_scan_state,
		)
	);

	foreach ( $page_query as $post ) {
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}

		++$accessible_docs;
		$page_cache[ $post->ID ] = $post;

		$author_id   = absint( $post->post_author );
		$author_name = wp_mem_commands_author_name( $author_id );
		if ( $author_id > 0 && ! isset( $authors[ $author_id ] ) ) {
			$authors[ $author_id ] = array(
				'id'   => $author_id,
				'name' => $author_name,
			);
		}

		$db_id     = absint( get_post_meta( $post->ID, '_wp_mem_db', true ) );
		$is_record = $db_id > 0;
		$kind      = $is_record ? 'record' : $post->post_type;
		if ( 'all' !== $type && $kind !== $type ) {
			continue;
		}

		$dates = wp_mem_commands_format_dates( $post->post_modified_gmt, $post->post_modified );
		if ( ! wp_mem_commands_date_in_range( $dates['ymd'], $from, $to ) ) {
			continue;
		}
		if ( $author > 0 && $author_id !== $author ) {
			continue;
		}

		$title      = wp_mem_commands_safe_title( $post );
		$raw_body   = function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' )
			? wp_mem_permissions_filter_blocks_for_viewer( (string) $post->post_content )
			: (string) $post->post_content;
		$plain_body = wp_mem_commands_viewer_plain_body( $raw_body );

		if ( $is_record ) {
			if ( ! isset( $db_cache[ $db_id ] ) ) {
				$db_post            = get_post( $db_id );
				$db_cache[ $db_id ] = ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : __( 'Database', 'wp-mem' );
			}
			$db_title = $db_cache[ $db_id ];
			$fields   = wp_mem_commands_sanitize_fields( get_post_meta( $post->ID, '_wp_mem_fields', true ), $post, $db_id );

			$fields_text = '';
			if ( ! empty( $fields ) ) {
				$field_parts = array();
				foreach ( $fields as $k => $v ) {
					if ( '' !== $v ) {
						$field_parts[] = ucfirst( $k ) . ': ' . $v;
					}
				}
				$fields_text = implode( ' · ', $field_parts );
			}

			if ( '' !== $query ) {
				$matches = (
					false !== wp_mem_commands_stripos( $title, $query ) ||
					false !== wp_mem_commands_stripos( $plain_body, $query ) ||
					false !== wp_mem_commands_stripos( $fields_text, $query ) ||
					false !== wp_mem_commands_stripos( $db_title, $query )
				);
				if ( ! $matches ) {
					continue;
				}
			}

			$snippet_source = '' !== $plain_body ? $plain_body : $fields_text;
			if ( '' !== $query && '' !== $fields_text && false === wp_mem_commands_stripos( $plain_body, $query ) && false !== wp_mem_commands_stripos( $fields_text, $query ) ) {
				$snippet_source = $fields_text;
			}

			$results[] = array(
				'id'            => 'record:' . $post->ID,
				'objectId'      => (int) $post->ID,
				'pageId'        => (int) $post->ID,
				'databaseId'    => $db_id,
				'databaseName'  => $db_title,
				'type'          => 'record',
				'title'         => $title,
				'snippet'       => wp_mem_commands_make_snippet( $snippet_source, $query ),
				'fields'        => $fields,
				'authorId'      => $author_id,
				'author'        => $author_name,
				'updatedAt'     => $dates['iso'],
				'date'          => $dates['ymd'],
				'status'        => $post->post_status,
				'context'       => $db_title,
				'route'         => array(
					'view' => 'read',
					'id'   => (int) $post->ID,
				),
				'databaseRoute' => array(
					'view' => 'database',
					'id'   => $db_id,
				),
				'_ts'           => $dates['ts'],
			);
		} else {
			if ( '' !== $query ) {
				$matches = (
					false !== wp_mem_commands_stripos( $title, $query ) ||
					false !== wp_mem_commands_stripos( $plain_body, $query )
				);
				if ( ! $matches ) {
					continue;
				}
			}

			$parent_context = '';
			if ( 'page' === $post->post_type && $post->post_parent > 0 ) {
				$parent_post = isset( $page_cache[ $post->post_parent ] ) ? $page_cache[ $post->post_parent ] : get_post( $post->post_parent );
				if ( $parent_post instanceof WP_Post && 'page' === $parent_post->post_type && wp_mem_permissions_can_read_document( $parent_post, null, WP_Mem_Document_Read_Policy::Document ) ) {
					$parent_context = wp_mem_commands_safe_title( $parent_post );
				}
			}

			$results[] = array(
				'id'           => $kind . ':' . $post->ID,
				'objectId'     => (int) $post->ID,
				'pageId'       => (int) $post->ID,
				'type'         => $kind,
				'title'        => $title,
				'snippet'      => wp_mem_commands_make_snippet( $plain_body, $query ),
				'isEmptyDraft' => wp_mem_commands_is_empty_draft( $post->post_status, $raw_body ),
				'authorId'     => $author_id,
				'author'       => $author_name,
				'updatedAt'    => $dates['iso'],
				'date'         => $dates['ymd'],
				'status'       => $post->post_status,
				'context'      => $parent_context,
				'route'        => array(
					'view' => 'read',
					'id'   => (int) $post->ID,
				),
				'_ts'          => $dates['ts'],
			);
		}
	}

	// Scan approved comments on readable pages so comment-only authors stay discoverable
	// on initial search and across type switches, while never leaking restricted notes/pages (#36).
	$comment_scan_args = array();
	$skip_comments     = false;
	if ( empty( $post_scan_state->truncated ) ) {
		if ( empty( $page_cache ) ) {
			$skip_comments = true;
		} else {
			$comment_scan_args['post__in'] = array_map( 'intval', array_keys( $page_cache ) );
		}
	}

	if ( ! $skip_comments ) {
		foreach ( wp_mem_commands_search_comments( $comment_scan_args, array( 'user_id' => get_current_user_id() ) ) as $comment ) {
		$post_id = absint( $comment->comment_post_ID );
		$post    = isset( $page_cache[ $post_id ] ) ? $page_cache[ $post_id ] : get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}

		// Keep editorial/private notes restricted to page editors (#86 boundary).
		$is_private = wp_mem_sharing_comment_is_private( $comment );
		if ( $is_private && ! wp_mem_commands_can_edit_page( $post ) ) {
			continue;
		}

		$comment_author_id   = absint( $comment->user_id );
		$comment_author_name = wp_mem_commands_author_name( $comment_author_id, (string) $comment->comment_author );
		if ( $comment_author_id > 0 && ! isset( $authors[ $comment_author_id ] ) ) {
			$authors[ $comment_author_id ] = array(
				'id'   => $comment_author_id,
				'name' => $comment_author_name,
			);
		}

		if ( ! $collect_comment_results ) {
			continue;
		}

		$dates = wp_mem_commands_format_dates( $comment->comment_date_gmt, $comment->comment_date );
		if ( ! wp_mem_commands_date_in_range( $dates['ymd'], $from, $to ) ) {
			continue;
		}
		if ( $author > 0 && $comment_author_id !== $author ) {
			continue;
		}

		$page_title = wp_mem_commands_safe_title( $post );
		// Match and excerpt the same permission-filtered text that the reader sees.
		$plain_text = wp_mem_commands_plain_text( get_comment_text( $comment ) );

		if ( '' !== $query ) {
			$matches = (
				false !== wp_mem_commands_stripos( $plain_text, $query ) ||
				false !== wp_mem_commands_stripos( $page_title, $query )
			);
			if ( ! $matches ) {
				continue;
			}
		}

		$route = array(
			'view' => 'read',
			'id'   => (int) $post->ID,
		);
		if ( ! $is_private ) {
			$route['discussion'] = array(
				'scope'    => 'comment',
				'threadId' => (string) (int) $comment->comment_ID,
			);
		}

		$results[] = array(
			'id'        => 'comment:' . $comment->comment_ID,
			'objectId'  => (int) $comment->comment_ID,
			'commentId' => (int) $comment->comment_ID,
			'pageId'    => (int) $post->ID,
			'type'      => 'comment',
			'title'     => $page_title,
			'snippet'   => wp_mem_commands_make_snippet( $plain_text, $query ),
			'authorId'  => $comment_author_id,
			'author'    => $comment_author_name,
			'updatedAt' => $dates['iso'],
			'date'      => $dates['ymd'],
			'context'   => sprintf(
				/* translators: %s: page title */
				__( 'Comment on %s', 'wp-mem' ),
				$page_title
			),
			'route'     => $route,
			'_ts'       => $dates['ts'],
		);
		}
	}

	usort(
		$results,
		static function ( mixed $a, mixed $b ): mixed {
			if ( $a['_ts'] !== $b['_ts'] ) {
				return $b['_ts'] <=> $a['_ts'];
			}
			return $b['objectId'] <=> $a['objectId'];
		}
	);

	$total    = count( $results );
	$trimmed  = array_slice( $results, $offset, $limit );
	$has_more = ( $offset + count( $trimmed ) ) < $total;
	foreach ( $trimmed as &$item ) {
		unset( $item['_ts'] );
		// Check grants and links only for the documents returned on this page of results.
		if ( in_array( $item['type'], array( 'page', 'post' ), true ) ) {
			$item += wp_mem_commands_result_sharing_meta( $page_cache[ $item['objectId'] ] );
		}
	}
	unset( $item );

	$author_list = array_values( $authors );
	usort(
		$author_list,
		static function ( mixed $a, mixed $b ): mixed {
			return strcasecmp( $a['name'], $b['name'] );
		}
	);

	$payload = array(
		'query'   => $query,
		'filters' => array(
			'type'   => $type,
			'author' => $author,
			'from'   => $from,
			'to'     => $to,
		),
		'total'   => $total,
		'limit'   => $limit,
		'offset'  => $offset,
		'hasMore' => $has_more,
		'results' => $trimmed,
		'authors' => $author_list,
	);

	if ( 0 === $total ) {
		$page_type         = get_post_type_object( 'page' );
		$can_create_page   = $page_type && ! empty( $page_type->cap->create_posts )
			? current_user_can( $page_type->cap->create_posts )
			: current_user_can( 'edit_pages' );
		$wiki_homes          = $accessible_docs > 0 ? wp_mem_commands_get_accessible_wiki_homes() : array();
		$payload['recovery'] = wp_mem_commands_build_search_recovery(
			array(
				'query'          => $query,
				'type'           => $type,
				'author'         => $author,
				'from'           => $from,
				'to'             => $to,
				'accessibleDocs' => $accessible_docs,
				'accessibleDbs'  => wp_mem_commands_count_readable_dbs(),
				'canCreatePage'  => $can_create_page,
				'canBrowseWiki'  => ! empty( $wiki_homes ),
				'wikiHomes'      => $wiki_homes,
			)
		);

		$suggested_wiki_ids = array();
		foreach ( $wiki_homes as $wiki_home ) {
			if ( 'home' === ( $wiki_home['kind'] ?? '' ) && ! empty( $wiki_home['id'] ) ) {
				$suggested_wiki_ids[ (int) $wiki_home['id'] ] = true;
			}
		}

		// A grant may have changed since the sidebar loaded. Use this request's readable documents.
		$suggested = array();
		foreach ( $page_cache as $page ) {
			if ( ! in_array( $page->post_type, array( 'page', 'post' ), true ) || get_post_meta( $page->ID, '_wp_mem_db', true ) ) {
				continue;
			}
			if ( isset( $suggested_wiki_ids[ (int) $page->ID ] ) ) {
				continue;
			}
			// Don't recommend descendants of a locked wiki or another inaccessible branch.
			foreach ( get_post_ancestors( $page ) as $ancestor_id ) {
				if ( ! isset( $page_cache[ $ancestor_id ] ) ) {
					continue 2;
				}
			}
			$suggested[] = array( 'id' => (int) $page->ID, 'title' => wp_mem_commands_safe_title( $page ) );
			if ( 3 === count( $suggested ) ) {
				break;
			}
		}
		$payload['recovery']['suggestedPages'] = $suggested;
	}

	return rest_ensure_response( $payload );
}

/**
 * Check whether the current user may update an existing note or record from Quick Capture (#33, #381).
 *
 * Enforces read access, password locks, parent database access, and per-object edit rights.
 *
 * @param int|WP_Post $post_or_id Candidate post or ID.
 */
function wp_mem_commands_can_update_capture_target( int|WP_Post $post_or_id ): bool {
	$post      = get_post( $post_or_id );
	$db_id     = ( $post instanceof WP_Post ) ? absint( get_post_meta( $post->ID, '_wp_mem_db', true ) ) : 0;
	$is_record = ( $post instanceof WP_Post ) && ( 'wp_mem_record' === $post->post_type || $db_id > 0 );
	$policy    = $is_record ? WP_Mem_Document_Read_Policy::DatabaseView : WP_Mem_Document_Read_Policy::Document;
	if ( ! ( $post instanceof WP_Post ) || ! wp_mem_permissions_can_read_document( $post, null, $policy ) ) {
		return false;
	}

	if ( ! empty( $post->post_password ) && ! current_user_can( 'edit_post', $post->ID ) ) {
		return false;
	}

	if ( $is_record ) {
		return function_exists( 'wp_mem_databases_can_edit_post' )
			? (bool) wp_mem_databases_can_edit_post( $post )
			: wp_mem_commands_can_edit_page( $post );
	}

	return function_exists( 'wp_mem_document_can_edit' )
		? (bool) wp_mem_document_can_edit( $post )
		: wp_mem_commands_can_edit_page( $post );
}

/**
 * Compute a deterministic concurrency version token for a capture update target.
 *
 * @param WP_Post $post Target post.
 * @return string 24-character hex digest.
 */
function wp_mem_commands_document_version( WP_Post $post ): string {
	$rev    = (int) get_post_meta( $post->ID, '_wp_mem_record_rev', true );
	$fields = get_post_meta( $post->ID, '_wp_mem_fields', true );
	$seed   = implode(
		"\0",
		array(
			(string) (int) $post->ID,
			(string) $post->post_modified_gmt,
			(string) $post->post_title,
			(string) $post->post_content,
			(string) $rev,
			is_array( $fields ) ? wp_json_encode( $fields ) : '',
		)
	);
	return substr( hash( 'sha256', $seed ), 0, 24 );
}

/**
 * Lowercase a UTF-8 string with multibyte fallback (pure, CLI-safe).
 *
 * @param string $text Input text.
 */
function wp_mem_commands_lowercase( string $text ): string {
	$text = (string) $text;
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
}

/**
 * Normalize text for capture similarity matching (pure, CLI-safe).
 *
 * @param string $text Input text.
 */
function wp_mem_commands_normalize_match_text( string $text ): string {
	$lower = wp_mem_commands_lowercase( (string) $text );
	$clean = preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', ' ', $lower );
	return trim( (string) preg_replace( '/\s+/u', ' ', (string) $clean ) );
}

/**
 * Extract unique meaningful tokens for capture matching, omitting common stopwords (pure, CLI-safe).
 *
 * @param string $text Input text.
 * @return string[]
 */
function wp_mem_commands_tokenize_capture_text( string $text ): array {
	static $stopwords = array(
		'a' => true, 'an' => true, 'and' => true, 'are' => true, 'as' => true, 'at' => true,
		'be' => true, 'by' => true, 'do' => true, 'for' => true, 'from' => true, 'go' => true,
		'has' => true, 'have' => true, 'if' => true, 'in' => true, 'into' => true, 'is' => true,
		'it' => true, 'its' => true, 'me' => true, 'my' => true, 'no' => true, 'of' => true,
		'on' => true, 'or' => true, 'our' => true, 'so' => true, 'that' => true, 'the' => true,
		'their' => true, 'them' => true, 'these' => true, 'they' => true, 'this' => true,
		'those' => true, 'to' => true, 'up' => true, 'us' => true, 'was' => true, 'we' => true,
		'were' => true, 'will' => true, 'with' => true, 'you' => true, 'your' => true,
	);

	$norm = wp_mem_commands_normalize_match_text( $text );
	if ( '' === $norm ) {
		return array();
	}

	$tokens = array();
	foreach ( explode( ' ', $norm ) as $part ) {
		if ( '' === $part || wp_mem_commands_strlen( $part ) < 2 || isset( $stopwords[ $part ] ) ) {
			continue;
		}
		$tokens[ $part ] = $part;
	}

	return array_values( $tokens );
}

const WP_MEM_CAPTURE_UNSPACED_SCRIPTS = '\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\x{FF70}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

function wp_mem_commands_unspaced_title( string $text ): bool {
	return ! str_contains( $text, ' ' ) && 1 === preg_match( '/[' . WP_MEM_CAPTURE_UNSPACED_SCRIPTS . ']/u', $text );
}

function wp_mem_commands_contains_capture_words( string $text, string $phrase ): bool {
	$word_pattern = '/(?:\p{N}|[^ ' . WP_MEM_CAPTURE_UNSPACED_SCRIPTS . '])++/u';
	$bounded      = preg_replace( $word_pattern, ' $0 ', array( $text, $phrase ) );
	return isset( $bounded[0], $bounded[1] ) && str_contains( $bounded[0], $bounded[1] );
}

/**
 * Match whole words in unspaced text and allow close prefixes in space-delimited words.
 *
 * @param string   $token           Query token.
 * @param string[] $haystack_tokens Candidate tokens.
 */
function wp_mem_commands_token_matches_list( string $token, array $haystack_tokens ): bool {
	$token_len = wp_mem_commands_strlen( $token );
	foreach ( $haystack_tokens as $cand ) {
		if ( $token === $cand ) {
			return true;
		}
		if ( str_contains( $cand, $token ) ) {
			$longer  = $cand;
			$shorter = $token;
		} elseif ( str_contains( $token, $cand ) ) {
			$longer  = $token;
			$shorter = $cand;
		} else {
			continue;
		}
		if ( wp_mem_commands_unspaced_title( $longer ) ) {
			if ( wp_mem_commands_contains_capture_words( $longer, $shorter ) ) {
				return true;
			}
			continue;
		}
		$cand_len = wp_mem_commands_strlen( $cand );
		if ( min( $token_len, $cand_len ) >= 4 && abs( $cand_len - $token_len ) <= 3 && str_starts_with( $longer, $shorter ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Score how well an existing accessible note or record matches an in-progress Quick Capture draft.
 *
 * Pure function safe under CLI unit tests without WordPress bootstrapped.
 * Returns 0 when the candidate does not meet the relevance threshold.
 *
 * @param array<string, mixed> $draft     Draft descriptor: kind, title, text, databaseId.
 * @param array<string, mixed> $candidate Candidate descriptor: type, title, body, fieldsText, context, databaseId, captured.
 * @return int Non-negative relevance score.
 */
function wp_mem_commands_score_capture_match( array $draft, array $candidate ): int {
	$draft_title_norm = wp_mem_commands_normalize_match_text( (string) ( $draft['title'] ?? '' ) );
	$draft_text_norm  = wp_mem_commands_normalize_match_text( (string) ( $draft['text'] ?? '' ) );
	$cand_title_norm  = wp_mem_commands_normalize_match_text( (string) ( $candidate['title'] ?? '' ) );

	if ( '' === $draft_title_norm && '' === $draft_text_norm ) {
		return 0;
	}

	$draft_title_tokens = wp_mem_commands_tokenize_capture_text( $draft_title_norm );
	$draft_all_text_tok = wp_mem_commands_tokenize_capture_text( $draft_text_norm );
	$draft_body_tokens  = array_values( array_diff( $draft_all_text_tok, $draft_title_tokens ) );

	if ( empty( $draft_title_tokens ) && empty( $draft_body_tokens ) ) {
		return 0;
	}

	$cand_title_tokens = wp_mem_commands_tokenize_capture_text( $cand_title_norm );
	$cand_extra_text   = trim(
		implode(
			' ',
			array(
				(string) ( $candidate['body'] ?? '' ),
				(string) ( $candidate['fieldsText'] ?? '' ),
				(string) ( $candidate['context'] ?? '' ),
			)
		)
	);
	$cand_body_tokens  = array_values( array_diff( wp_mem_commands_tokenize_capture_text( $cand_extra_text ), $cand_title_tokens ) );

	$score = 0;

	$exact_title  = '' !== $draft_title_norm && '' !== $cand_title_norm && wp_mem_commands_strlen( $draft_title_norm ) >= 3 && $draft_title_norm === $cand_title_norm;
	$title_phrase = false;
	if ( $exact_title ) {
		$score       += 100;
		$title_phrase = true;
	} elseif ( ! empty( $draft_title_tokens ) && ! empty( $cand_title_tokens ) ) {
		$draft_len = wp_mem_commands_strlen( $draft_title_norm );
		$cand_len  = wp_mem_commands_strlen( $cand_title_norm );
		$contains_phrase = static function ( string $title, string $phrase, bool $shorter ): bool {
			if ( wp_mem_commands_unspaced_title( $phrase ) ) {
				return wp_mem_commands_contains_capture_words( $title, $phrase );
			}
			return ( ! $shorter || str_contains( $phrase, ' ' ) ) && str_contains( " $title ", " $phrase " );
		};
		if ( ( $draft_len >= 3 && $contains_phrase( $cand_title_norm, $draft_title_norm, false ) )
			|| ( $cand_len >= 3 && $contains_phrase( $draft_title_norm, $cand_title_norm, true ) ) ) {
			$score       += 65;
			$title_phrase = true;
		}
	}

	$title_to_title = 0;
	$title_to_body  = 0;
	foreach ( $draft_title_tokens as $tok ) {
		if ( wp_mem_commands_token_matches_list( $tok, $cand_title_tokens ) ) {
			++$title_to_title;
			$score += 24;
		} elseif ( wp_mem_commands_token_matches_list( $tok, $cand_body_tokens ) ) {
			++$title_to_body;
			$score += 10;
		}
	}

	$body_to_title = 0;
	$body_to_body  = 0;
	foreach ( $draft_body_tokens as $tok ) {
		if ( wp_mem_commands_token_matches_list( $tok, $cand_title_tokens ) ) {
			++$body_to_title;
			$score += 14;
		} elseif ( wp_mem_commands_token_matches_list( $tok, $cand_body_tokens ) ) {
			++$body_to_body;
			$score += 6;
		}
	}

	$qualified = $exact_title
		|| $title_phrase
		|| $title_to_title >= 2
		|| ( 1 === $title_to_title && ( 1 === count( $draft_title_tokens ) || $title_to_body + $body_to_title >= 1 ) )
		|| ( $title_to_body >= 2 && $body_to_title >= 1 )
		|| ( empty( $draft_title_tokens ) && ( $body_to_title >= 2 || ( $body_to_title >= 1 && $body_to_body >= 1 ) || $body_to_body >= 3 ) );

	if ( ! $qualified || $score <= 0 ) {
		return 0;
	}

	$draft_kind = (string) ( $draft['kind'] ?? 'note' );
	$cand_type  = (string) ( $candidate['type'] ?? 'page' );
	$draft_db   = (int) ( $draft['databaseId'] ?? 0 );
	$cand_db    = (int) ( $candidate['databaseId'] ?? 0 );

	if ( 'note' === $draft_kind && 'page' === $cand_type ) {
		$score += 4;
	} elseif ( 'task' === $draft_kind && 'record' === $cand_type ) {
		$score += 4;
		if ( $draft_db > 0 && $cand_db === $draft_db ) {
			$score += 6;
		}
	}

	if ( ! empty( $candidate['captured'] ) ) {
		$score += 2;
	}

	return $score;
}

/**
 * Build non-overwriting Gutenberg paragraph blocks to append to an existing note or record.
 *
 * Preserves the existing item's title; omits a shorter/duplicate draft title when details exist,
 * and returns empty string if the draft adds no new text. Pure, CLI-safe.
 *
 * @param string $existing_title Existing document title.
 * @param string $draft_title    Draft title entered in Quick Capture.
 * @param string $draft_text     Draft details entered in Quick Capture.
 * @return string Gutenberg block markup to append, or empty string.
 */
function wp_mem_commands_build_append_blocks( string $existing_title, string $draft_title, string $draft_text ): string {
	$draft_title = trim( (string) $draft_title );
	$draft_text  = trim( (string) $draft_text );

	$norm_existing = wp_mem_commands_normalize_match_text( (string) $existing_title );
	$norm_draft    = wp_mem_commands_normalize_match_text( $draft_title );

	$title_is_redundant = '' === $draft_title
		|| ( '' !== $norm_existing && '' !== $norm_draft && ( $norm_draft === $norm_existing || false !== strpos( $norm_existing, $norm_draft ) ) );

	$parts = array();
	if ( ! $title_is_redundant ) {
		if ( '' !== $draft_text ) {
			$parts[] = "<!-- wp:paragraph -->\n<p><strong>" . esc_html( $draft_title ) . "</strong></p>\n<!-- /wp:paragraph -->";
		} else {
			$parts[] = wp_mem_commands_text_to_blocks( $draft_title );
		}
	}

	if ( '' !== $draft_text ) {
		$text_blocks = wp_mem_commands_text_to_blocks( $draft_text );
		if ( '' !== $text_blocks ) {
			$parts[] = $text_blocks;
		}
	}

	return implode( "\n\n", array_filter( $parts, static fn ( string $v ): bool => '' !== $v ) );
}

/**
 * Check whether a WordPress user ID is a valid member of the current site for task ownership.
 *
 * @param int $owner_id Candidate WordPress user ID.
 */
function wp_mem_commands_is_valid_owner( int $owner_id ): bool {
	$owner_id = absint( $owner_id );
	if ( $owner_id <= 0 ) {
		return false;
	}
	$user = get_userdata( $owner_id );
	if ( ! ( $user instanceof WP_User ) ) {
		return false;
	}
	if ( is_multisite() && ! is_user_member_of_blog( $owner_id ) ) {
		return false;
	}
	return true;
}


function wp_mem_commands_current_blog_id(): int {
	return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
}

/**
 * Reject unsupported caller-supplied user or site selector keys on private draft routes.
 *
 * @return true|WP_Error
 */
function wp_mem_commands_reject_draft_scope_overrides( WP_REST_Request $request ): bool|WP_Error {
	$params    = $request->get_params();
	$forbidden = array( 'userId', 'user_id', 'siteId', 'site_id', 'blogId', 'blog_id' );
	foreach ( $forbidden as $key ) {
		if ( array_key_exists( $key, $params ) ) {
			return new WP_Error(
				'wp_mem_invalid_params',
				__( 'Pending task drafts are private to the signed-in account on this site.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	return true;
}

/**
 * Sanitize and validate a private Quick Capture task draft payload.
 *
 * Pure/CLI-safe when validator callbacks are provided; uses WordPress validators at runtime.
 *
 * @param array<string, mixed> $input   Raw draft fields.
 * @param array<string, mixed> $options Optional keys: strict (bool), isValidOwner (callable), canReadDb (callable).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_commands_normalize_capture_draft( array $input, array $options = array() ): array|WP_Error {
	$strict = ! array_key_exists( 'strict', $options ) || ! empty( $options['strict'] );

	$raw_title = (string) ( $input['title'] ?? '' );
	$raw_text  = (string) ( $input['text'] ?? '' );
	$title     = trim( function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $raw_title ) : strip_tags( $raw_title ) );
	$text      = trim( function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $raw_text ) : strip_tags( $raw_text ) );

	if ( wp_mem_commands_strlen( $title ) > 250 ) {
		$title = wp_mem_commands_substr( $title, 0, 250 );
	}
	if ( wp_mem_commands_strlen( $text ) > 10000 ) {
		$text = wp_mem_commands_substr( $text, 0, 10000 );
	}

	$owner_id = absint( $input['ownerId'] ?? 0 );
	if ( $owner_id > 0 ) {
		$owner_validator = isset( $options['isValidOwner'] ) && is_callable( $options['isValidOwner'] )
			? $options['isValidOwner']
			: ( function_exists( 'get_userdata' ) ? 'wp_mem_commands_is_valid_owner' : null );
		if ( null !== $owner_validator && ! (bool) $owner_validator( $owner_id ) ) {
			if ( $strict ) {
				return new WP_Error(
					'wp_mem_invalid_owner',
					__( 'Select a valid workspace member as the task owner.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$owner_id = 0;
		}
	}

	$raw_due_date = trim( (string) ( $input['dueDate'] ?? '' ) );
	$due_date     = '' !== $raw_due_date ? wp_mem_commands_normalize_date( $raw_due_date ) : '';
	if ( '' !== $raw_due_date && '' === $due_date ) {
		if ( $strict ) {
			return new WP_Error(
				'wp_mem_invalid_due_date',
				__( 'dueDate must be a valid calendar date in YYYY-MM-DD format.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$due_date = '';
	}

	$database_id = absint( $input['databaseId'] ?? 0 );
	if ( $database_id > 0 ) {
		$db_validator = isset( $options['canReadDb'] ) && is_callable( $options['canReadDb'] )
			? $options['canReadDb']
			: ( function_exists( 'get_post' ) ? 'wp_mem_commands_can_read_db' : null );
		if ( null !== $db_validator && ! (bool) $db_validator( $database_id ) ) {
			if ( $strict ) {
				return new WP_Error(
					'wp_mem_destination_forbidden',
					__( 'You do not have access to the selected database.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			$database_id = 0;
		}
	}

	if ( '' === $title && '' === $text && 0 === $owner_id && '' === $due_date ) {
		if ( $strict ) {
			return new WP_Error(
				'wp_mem_capture_draft_empty',
				__( 'Enter a task title, details, owner, or due date before saving a draft.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		return array();
	}

	return array(
		'title'      => $title,
		'text'       => $text,
		'ownerId'    => $owner_id,
		'dueDate'    => $due_date,
		'databaseId' => $database_id,
	);
}

/**
 * Persist a user's private per-site pending Quick Capture task draft.
 *
 * Stored via per-site WordPress user option (`update_user_option(..., false)`) and never
 * copied into shared access-request records, inbox items, or emails.
 *
 * @param array<string, mixed> $input   Draft fields.
 * @param array<string, mixed> $options Optional validator overrides & timestamp (`now`).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_commands_save_capture_draft( int $user_id, array $input, array $options = array() ): array|WP_Error {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to save a draft.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}

	$normalized = wp_mem_commands_normalize_capture_draft(
		$input,
		array_merge( array( 'strict' => true ), $options )
	);
	if ( is_wp_error( $normalized ) ) {
		return $normalized;
	}

	$updated_at = ! empty( $options['now'] ) ? (string) $options['now'] : gmdate( 'c' );
	$record     = array(
		'userId'     => $user_id,
		'blogId'     => wp_mem_commands_current_blog_id(),
		'title'      => $normalized['title'],
		'text'       => $normalized['text'],
		'ownerId'    => $normalized['ownerId'],
		'dueDate'    => $normalized['dueDate'],
		'databaseId' => $normalized['databaseId'],
		'updatedAt'  => $updated_at,
	);

	// User metadata strips slashes before storage. Preserve literal paths in task details.
	$saved = update_user_option( $user_id, WP_MEM_CAPTURE_TASK_DRAFT_OPTION, wp_slash( $record ), false );
	if ( false === $saved && get_user_option( WP_MEM_CAPTURE_TASK_DRAFT_OPTION, $user_id ) !== $record ) {
		return new WP_Error(
			'wp_mem_capture_draft_failed',
			__( 'Could not save your task draft. Please try again.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	return array(
		'title'      => $record['title'],
		'text'       => $record['text'],
		'ownerId'    => $record['ownerId'],
		'dueDate'    => $record['dueDate'],
		'databaseId' => $record['databaseId'],
		'updatedAt'  => $record['updatedAt'],
	);
}

/**
 * Read a user's private per-site pending Quick Capture task draft.
 *
 * Verifies per-site and per-account scope and re-checks readable database / owner references.
 *
 * @param array<string, mixed> $options Optional validator overrides.
 * @return array<string, mixed>|null
 */
function wp_mem_commands_get_capture_draft( int $user_id, array $options = array() ): ?array {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 || ! function_exists( 'get_user_option' ) ) {
		return null;
	}

	$raw = get_user_option( WP_MEM_CAPTURE_TASK_DRAFT_OPTION, $user_id );
	if ( ! is_array( $raw ) || empty( $raw ) ) {
		return null;
	}

	if ( isset( $raw['userId'] ) && absint( $raw['userId'] ) !== $user_id ) {
		return null;
	}
	if ( isset( $raw['blogId'] ) && (int) $raw['blogId'] !== wp_mem_commands_current_blog_id() ) {
		return null;
	}

	$read_options = array_merge(
		array(
			'strict'    => false,
			'canReadDb' => function_exists( 'get_post' )
				? static fn( $db_id ) => wp_mem_commands_user_can_read_db( $user_id, $db_id )
				: null,
		),
		$options
	);
	$normalized   = wp_mem_commands_normalize_capture_draft( $raw, $read_options );
	if ( is_wp_error( $normalized ) || empty( $normalized ) ) {
		return null;
	}

	$updated_raw = (string) ( $raw['updatedAt'] ?? '' );
	$updated_at  = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $updated_raw ) : trim( strip_tags( $updated_raw ) );

	return array(
		'title'      => $normalized['title'],
		'text'       => $normalized['text'],
		'ownerId'    => $normalized['ownerId'],
		'dueDate'    => $normalized['dueDate'],
		'databaseId' => $normalized['databaseId'],
		'updatedAt'  => $updated_at,
	);
}

/**
 * Clear a user's private per-site pending Quick Capture task draft.
 *
 * @return bool True when a stored draft existed and was removed.
 */
function wp_mem_commands_delete_capture_draft( int $user_id ): bool {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return false;
	}

	$existed = null !== wp_mem_commands_get_capture_draft( $user_id );

	if ( function_exists( 'delete_user_option' ) ) {
		delete_user_option( $user_id, WP_MEM_CAPTURE_TASK_DRAFT_OPTION, false );
	} elseif ( function_exists( 'update_user_option' ) ) {
		update_user_option( $user_id, WP_MEM_CAPTURE_TASK_DRAFT_OPTION, array(), false );
	}

	return $existed;
}


function wp_mem_commands_rest_get_capture_draft( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$scope_check = wp_mem_commands_reject_draft_scope_overrides( $request );
	if ( is_wp_error( $scope_check ) ) {
		return $scope_check;
	}

	return rest_ensure_response(
		array(
			'draft' => wp_mem_commands_get_capture_draft( get_current_user_id() ),
		)
	);
}


function wp_mem_commands_rest_save_capture_draft( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$scope_check = wp_mem_commands_reject_draft_scope_overrides( $request );
	if ( is_wp_error( $scope_check ) ) {
		return $scope_check;
	}

	$saved = wp_mem_commands_save_capture_draft(
		get_current_user_id(),
		array(
			'title'      => $request->get_param( 'title' ),
			'text'       => $request->get_param( 'text' ),
			'ownerId'    => $request->get_param( 'ownerId' ),
			'dueDate'    => $request->get_param( 'dueDate' ),
			'databaseId' => $request->get_param( 'databaseId' ),
		)
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	return rest_ensure_response(
		array(
			'ok'    => true,
			'draft' => $saved,
		)
	);
}


function wp_mem_commands_rest_delete_capture_draft( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$scope_check = wp_mem_commands_reject_draft_scope_overrides( $request );
	if ( is_wp_error( $scope_check ) ) {
		return $scope_check;
	}

	$discarded = wp_mem_commands_delete_capture_draft( get_current_user_id() );

	return rest_ensure_response(
		array(
			'ok'        => true,
			'discarded' => $discarded,
		)
	);
}

/**
 * Transition matching pending task-database access requests to a terminal state.
 *
 * Pure, CLI-safe state helper.
 *
 * @param array<int, mixed> $stored          Stored access request entries.
 * @param int               $user_id         Requester user ID (0 matches any requester when closing a deleted DB).
 * @param int               $database_id     Target database ID.
 * @param string            $status          Terminal status ('fulfilled' or 'closed').
 * @param bool              $include_general Whether to also finish pending general (databaseId=0) requests for $user_id.
 * @param string            $now             Optional ISO 8601 timestamp.
 * @return array{requests: array<int, mixed>, changed: bool}
 */
function wp_mem_commands_finish_access_requests( array $stored, int $user_id, int $database_id, string $status = 'fulfilled', bool $include_general = false, string $now = '' ): array {
	$user_id     = absint( $user_id );
	$database_id = absint( $database_id );
	$status      = in_array( $status, array( 'fulfilled', 'closed' ), true ) ? $status : 'fulfilled';
	$resolved_at = '' !== $now ? (string) $now : gmdate( 'c' );
	$changed     = false;

	if ( 0 === $user_id && 0 === $database_id ) {
		return array(
			'requests' => $stored,
			'changed'  => false,
		);
	}

	foreach ( $stored as $index => $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		if ( 'pending' !== (string) ( $entry['status'] ?? 'pending' ) ) {
			continue;
		}
		$entry_user = absint( $entry['requesterId'] ?? 0 );
		$entry_db   = absint( $entry['databaseId'] ?? 0 );

		if ( $user_id > 0 && $entry_user !== $user_id ) {
			continue;
		}
		$db_matches = ( $database_id > 0 && $entry_db === $database_id )
			|| ( $include_general && $user_id > 0 && 0 === $entry_db );
		if ( ! $db_matches ) {
			continue;
		}

		$stored[ $index ]['status']     = $status;
		$stored[ $index ]['resolvedAt'] = $resolved_at;
		$changed                        = true;
	}

	return array(
		'requests' => $stored,
		'changed'  => $changed,
	);
}

/**
 * Reconcile a user's stored pending access requests against current database existence and edit rights.
 *
 * Pure, CLI-safe state helper. Marks requests fulfilled once edit access is present and closed
 * if the target database no longer exists, so stale entries never block fresh requests later.
 *
 * @param array<int, mixed> $stored      Stored access request entries.
 * @param int               $user_id     Requester user ID.
 * @param callable          $can_edit_db Callback(int $db_id): bool.
 * @param callable          $db_exists   Callback(int $db_id): bool.
 * @param string            $now         Optional ISO 8601 timestamp.
 * @return array{requests: array<int, mixed>, changed: bool}
 */
function wp_mem_commands_reconcile_user_access_requests( array $stored, int $user_id, callable $can_edit_db, callable $db_exists, string $now = '' ): array {
	$user_id     = absint( $user_id );
	$resolved_at = '' !== $now ? (string) $now : gmdate( 'c' );
	$changed     = false;

	if ( $user_id <= 0 ) {
		return array(
			'requests' => $stored,
			'changed'  => false,
		);
	}

	foreach ( $stored as $index => $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		if ( absint( $entry['requesterId'] ?? 0 ) !== $user_id ) {
			continue;
		}
		if ( 'pending' !== (string) ( $entry['status'] ?? 'pending' ) ) {
			continue;
		}

		$db_id = absint( $entry['databaseId'] ?? 0 );
		if ( $db_id <= 0 ) {
			continue;
		}

		if ( ! (bool) $db_exists( $db_id ) ) {
			$stored[ $index ]['status']     = 'closed';
			$stored[ $index ]['resolvedAt'] = $resolved_at;
			$changed                        = true;
		} elseif ( (bool) $can_edit_db( $db_id ) ) {
			$stored[ $index ]['status']     = 'fulfilled';
			$stored[ $index ]['resolvedAt'] = $resolved_at;
			$changed                        = true;
		}
	}

	return array(
		'requests' => $stored,
		'changed'  => $changed,
	);
}

/**
 * Find an active live pending access request for a requester and target database.
 *
 * Pure, CLI-safe lookup: only entries with status === 'pending' count as live.
 *
 * @param array<int, mixed> $stored      Stored access request entries.
 * @param int               $user_id     Requester user ID.
 * @param int               $database_id Target database ID (0 for general request).
 * @return array<string, mixed>|null
 */
function wp_mem_commands_find_live_pending_access_request( array $stored, int $user_id, int $database_id ): ?array {
	$user_id     = absint( $user_id );
	$database_id = absint( $database_id );

	foreach ( $stored as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		if (
			absint( $entry['requesterId'] ?? 0 ) === $user_id
			&& absint( $entry['databaseId'] ?? 0 ) === $database_id
			&& 'pending' === (string) ( $entry['status'] ?? '' )
		) {
			return $entry;
		}
	}

	return null;
}

/**
 * Keep bounded access-request history while never evicting live pending requests.
 *
 * @param array<int, mixed> $stored Access request records, newest first.
 * @param int               $limit  Maximum stored records.
 * @return array<int, mixed>
 */
function wp_mem_commands_trim_access_requests( array $stored, int $limit = 100 ): array {
	if ( count( $stored ) <= $limit ) {
		return array_values( $stored );
	}

	$pending  = array();
	$resolved = array();
	foreach ( $stored as $entry ) {
		if ( is_array( $entry ) && 'pending' === (string) ( $entry['status'] ?? '' ) ) {
			$pending[] = $entry;
		} else {
			$resolved[] = $entry;
		}
	}

	$remaining = max( 0, $limit - count( $pending ) );
	return array_values( array_merge( $pending, array_slice( $resolved, 0, $remaining ) ) );
}

/**
 * Finish pending access requests for a database whenever sharing grants confer edit access.
 *
 * Fires immediately at grant time so a subsequent revocation leaves no stale pending request.
 *
 * @param int               $page_id Updated object ID.
 * @param array<int, mixed> $grants  Updated grants list.
 */
function wp_mem_commands_on_sharing_grants_updated( int $page_id, array $grants = array() ): void {
	unset( $grants );

	$page_id = absint( $page_id );
	if ( $page_id <= 0 || 'wp_mem_db' !== get_post_type( $page_id ) ) {
		return;
	}

	$stored = get_option( 'wp_mem_capture_access_requests', array() );
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return;
	}

	$candidate_users = array();
	foreach ( $stored as $entry ) {
		if ( ! is_array( $entry ) || 'pending' !== (string) ( $entry['status'] ?? 'pending' ) ) {
			continue;
		}
		$entry_db  = absint( $entry['databaseId'] ?? 0 );
		$requester = absint( $entry['requesterId'] ?? 0 );
		if ( $requester > 0 && ( $entry_db === $page_id || 0 === $entry_db ) ) {
			$candidate_users[ $requester ] = $requester;
		}
	}

	if ( empty( $candidate_users ) ) {
		return;
	}

	$changed = false;
	foreach ( $candidate_users as $requester_id ) {
		if ( wp_mem_commands_user_can_create_in_db( $requester_id, $page_id ) ) {
			$result  = wp_mem_commands_finish_access_requests( $stored, $requester_id, $page_id, 'fulfilled', true );
			$stored  = $result['requests'];
			$changed = $changed || $result['changed'];
		}
	}

	if ( $changed ) {
		update_option( 'wp_mem_capture_access_requests', wp_mem_commands_trim_access_requests( $stored ), false );
	}
}

/**
 * Finish pending access requests when database ownership is transferred to the requester.
 *
 * @param int    $post_id      Transferred post ID.
 * @param int    $from_user_id Previous owner user ID.
 * @param int    $to_user_id   New owner user ID.
 * @param string $category     Transfer category.
 */
function wp_mem_commands_on_ownership_transferred( int $post_id, int $from_user_id, int $to_user_id, string $category = '' ): void {
	unset( $from_user_id, $category );

	$post_id    = absint( $post_id );
	$to_user_id = absint( $to_user_id );
	if ( $post_id <= 0 || $to_user_id <= 0 || 'wp_mem_db' !== get_post_type( $post_id ) ) {
		return;
	}

	if ( ! wp_mem_commands_user_can_create_in_db( $to_user_id, $post_id ) ) {
		return;
	}

	$stored = get_option( 'wp_mem_capture_access_requests', array() );
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return;
	}

	$result = wp_mem_commands_finish_access_requests( $stored, $to_user_id, $post_id, 'fulfilled', true );
	if ( $result['changed'] ) {
		update_option( 'wp_mem_capture_access_requests', wp_mem_commands_trim_access_requests( $result['requests'] ), false );
	}
}

/**
 * Reconcile pending access requests when a user's WordPress role changes.
 *
 * @param int             $user_id   Updated user ID.
 * @param array<int, mixed> $old_roles Previous roles.
 */
function wp_mem_commands_on_user_role_changed( int $user_id, string $role = '', array $old_roles = array() ): void {
	unset( $role, $old_roles );

	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return ;
	}

	$stored = get_option( 'wp_mem_capture_access_requests', array() );
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return ;
	}

	$reconciled = wp_mem_commands_reconcile_user_access_requests(
		$stored,
		$user_id,
		static fn( $db_id ) => wp_mem_commands_user_can_create_in_db( $user_id, $db_id ),
		static function ( int $db_id ): mixed {
			$post = get_post( $db_id );
			return ( $post instanceof WP_Post )
				&& 'wp_mem_db' === $post->post_type
				&& ! in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true );
		}
	);
	if ( $reconciled['changed'] ) {
		update_option( 'wp_mem_capture_access_requests', wp_mem_commands_trim_access_requests( $reconciled['requests'] ), false );
	}
}

/**
 * Reconcile pending access requests when a role is added to a user.
 *
 * @param int    $user_id Updated user ID.
 * @param string $role    Added role.
 */
function wp_mem_commands_on_user_role_added( int $user_id, string $role = '' ): void {
	wp_mem_commands_on_user_role_changed( $user_id, $role );
}

/**
 * Close pending access requests targeting a database that is trashed or deleted.
 *
 * @param int $post_id Trashed or deleted post ID.
 */
function wp_mem_commands_on_database_removed( int $post_id ): void {
	$post_id = absint( $post_id );
	if ( $post_id <= 0 || 'wp_mem_db' !== get_post_type( $post_id ) ) {
		return;
	}

	$stored = get_option( 'wp_mem_capture_access_requests', array() );
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return;
	}

	$result = wp_mem_commands_finish_access_requests( $stored, 0, $post_id, 'closed', false );
	if ( $result['changed'] ) {
		update_option( 'wp_mem_capture_access_requests', wp_mem_commands_trim_access_requests( $result['requests'] ), false );
	}
}

/**
 * Resolve recipient user IDs for a task database access request.
 *
 * Includes site administrators (manage_options) and, when requesting edit access
 * to a specific database, that database's author if they still hold share/edit rights.
 *
 * @param int          $exclude_user_id Requester user ID to exclude.
 * @param WP_Post|null $db_post         Optional target database post.
 * @return int[]
 */
function wp_mem_commands_capture_access_recipients( int $exclude_user_id = 0, mixed $db_post = null ): array {
	$exclude_user_id = absint( $exclude_user_id );
	$recipients      = array();

	$admins = get_users(
		array(
			'capability' => 'manage_options',
			'fields'     => 'ID',
		)
	);
	foreach ( $admins as $admin_id ) {
		$id = absint( $admin_id );
		if ( $id > 0 && $id !== $exclude_user_id ) {
			$recipients[ $id ] = $id;
		}
	}

	if ( $db_post instanceof WP_Post && 'wp_mem_db' === $db_post->post_type ) {
		$author_id = absint( $db_post->post_author );
		$can_grant = function_exists( 'wp_mem_sharing_can' )
			? wp_mem_sharing_can( $db_post->ID, 'share', $author_id )
			: user_can( $author_id, 'edit_post', $db_post->ID );
		if ( $author_id > 0 && $author_id !== $exclude_user_id && $can_grant ) {
			$recipients[ $author_id ] = $author_id;
		}
	}

	ksort( $recipients, SORT_NUMERIC );
	return array_values( $recipients );
}

/**
 * Return the current user's active live pending task-database access requests (#386, #420).
 *
 * Reconciles fulfilled or closed requests before returning only genuinely live pending items.
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_commands_get_user_pending_access_requests( int $user_id ): array {
	$user_id = absint( $user_id );
	if ( $user_id <= 0 ) {
		return array();
	}

	$stored = get_option( 'wp_mem_capture_access_requests', array() );
	if ( ! is_array( $stored ) ) {
		return array();
	}

	$reconciled = wp_mem_commands_reconcile_user_access_requests(
		$stored,
		$user_id,
		static fn( $db_id ) => wp_mem_commands_user_can_create_in_db( $user_id, $db_id ),
		static function ( int $db_id ): mixed {
			$post = get_post( $db_id );
			return ( $post instanceof WP_Post )
				&& 'wp_mem_db' === $post->post_type
				&& ! in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true );
		}
	);
	$stored = $reconciled['requests'];
	if ( $reconciled['changed'] ) {
		update_option( 'wp_mem_capture_access_requests', wp_mem_commands_trim_access_requests( $stored ), false );
	}

	$pending = array();
	foreach ( $stored as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		if ( absint( $entry['requesterId'] ?? 0 ) !== $user_id ) {
			continue;
		}
		if ( 'pending' !== (string) ( $entry['status'] ?? '' ) ) {
			continue;
		}

		$db_id    = absint( $entry['databaseId'] ?? 0 );
		$db_title = '';
		if ( $db_id > 0 ) {
			if ( wp_mem_commands_user_can_create_in_db( $user_id, $db_id ) || ! wp_mem_commands_user_can_read_db( $user_id, $db_id ) ) {
				continue;
			}
			$db_post = get_post( $db_id );
			if ( ! ( $db_post instanceof WP_Post ) ) {
				continue;
			}
			$db_title = wp_mem_commands_safe_title( $db_post );
		}

		$pending[] = array(
			'id'            => sanitize_text_field( (string) ( $entry['id'] ?? '' ) ),
			'databaseId'    => $db_id,
			'databaseTitle' => $db_title,
			'note'          => sanitize_textarea_field( (string) ( $entry['note'] ?? '' ) ),
			'status'        => 'pending',
			'createdAt'     => sanitize_text_field( (string) ( $entry['createdAt'] ?? '' ) ),
		);
	}

	return $pending;
}

/**
 * Deliver an access-request notification into an authorized manager/admin's site-scoped Inbox.
 *
 * @param int                  $recipient_id Recipient WordPress user ID.
 * @param array<string, mixed> $record       Persisted request record.
 */
function wp_mem_commands_add_access_request_inbox_item( int $recipient_id, array $record ): bool {
	$recipient_id = absint( $recipient_id );
	$db_id        = absint( $record['databaseId'] ?? 0 );
	if ( $recipient_id <= 0 ) {
		return false;
	}

	if ( $db_id > 0 ) {
		$can_manage = function_exists( 'wp_mem_sharing_can' )
			? wp_mem_sharing_can( $db_id, 'share', $recipient_id )
			: user_can( $recipient_id, 'edit_post', $db_id );
		if ( ! $can_manage ) {
			return false;
		}
	} elseif ( ! user_can( $recipient_id, 'manage_options' ) ) {
		return false;
	}

	$existing = get_user_option( 'wp_mem_inbox', $recipient_id );
	$items    = is_array( $existing ) ? array_values( $existing ) : array();

	$event_key = 'access-request:' . $db_id . ':' . absint( $record['requesterId'] ?? 0 ) . ':' . sanitize_key( (string) ( $record['id'] ?? '' ) );
	foreach ( $items as $item ) {
		if ( is_array( $item ) && (string) ( $item['eventKey'] ?? '' ) === $event_key ) {
			return false;
		}
	}

	$requester_name = sanitize_text_field( (string) ( $record['requesterName'] ?? __( 'A member', 'wp-mem' ) ) );
	$db_title       = sanitize_text_field( (string) ( $record['databaseTitle'] ?? '' ) );
	$note           = trim( sanitize_textarea_field( (string) ( $record['note'] ?? '' ) ) );

	if ( $db_id > 0 ) {
		$message = sprintf(
			/* translators: 1: requester display name, 2: database title */
			__( '%1$s requested edit access to “%2$s” for Quick capture tasks.', 'wp-mem' ),
			$requester_name,
			$db_title
		);
		$title = $db_title;
		$route = array(
			'view' => 'database',
			'id'   => $db_id,
		);
	} else {
		$message = sprintf(
			/* translators: %s: requester display name */
			__( '%s requested a task database for Quick capture.', 'wp-mem' ),
			$requester_name
		);
		$title = __( 'Task database access request', 'wp-mem' );
		$route = array(
			'view' => 'databases',
		);
	}

	if ( '' !== $note ) {
		$message .= ' ' . wp_mem_commands_make_snippet( $note, '', 140 );
	}

	$item_id = function_exists( 'wp_mem_sharing_generate_id' )
		? wp_mem_sharing_generate_id( 'ntf' )
		: 'ntf_' . substr( md5( $event_key . microtime( true ) ), 0, 12 );

	$new_item = array(
		'id'        => $item_id,
		'pageId'    => $db_id,
		'title'     => $title,
		'message'   => $message,
		'read'      => false,
		'created'   => sanitize_text_field( (string) ( $record['createdAt'] ?? gmdate( 'c' ) ) ),
		'kind'      => 'access_request',
		'scope'     => '',
		'threadId'  => '',
		'eventKey'  => $event_key,
		'route'     => $route,
		'actorName' => $requester_name,
	);

	array_unshift( $items, $new_item );
	$limit = defined( 'WP_MEM_SHARING_INBOX_LIMIT' ) ? (int) WP_MEM_SHARING_INBOX_LIMIT : 50;
	if ( count( $items ) > $limit ) {
		$items = array_slice( $items, 0, $limit );
	}

	update_user_option( $recipient_id, 'wp_mem_inbox', $items, false );
	return true;
}

/**
 * Send a privacy-preserving email notification for a task database access request.
 *
 * Never discloses non-public database titles in email text and respects test suppression settings.
 *
 * @param int                  $recipient_id Recipient WordPress user ID.
 * @param array<string, mixed> $record       Persisted request record.
 * @param WP_Post|null         $db_post      Optional target database post.
 */
function wp_mem_commands_send_access_request_email( int $recipient_id, array $record, mixed $db_post = null ): bool {
	$user = get_userdata( absint( $recipient_id ) );
	if ( ! ( $user instanceof WP_User ) ) {
		return false;
	}

	$to = sanitize_email( (string) $user->user_email );
	if ( '' === $to || ! is_email( $to ) ) {
		return false;
	}

	$workspace_url = function_exists( 'wp_mem_entry_workspace_url' )
		? rtrim( (string) wp_mem_entry_workspace_url(), '/' ) . '/'
		: home_url( '/' );
	$db_id         = absint( $record['databaseId'] ?? 0 );
	$is_restricted = ( $db_post instanceof WP_Post ) && 'publish' !== $db_post->post_status;
	$url           = $db_id > 0 ? $workspace_url . '#/database/' . $db_id : $workspace_url . '#/databases';

	if ( $db_id > 0 && ! $is_restricted ) {
		$subject = sprintf(
			/* translators: %s: database title */
			__( 'Task database edit access requested: %s', 'wp-mem' ),
			sanitize_text_field( (string) ( $record['databaseTitle'] ?? '' ) )
		);
		$body = sprintf(
			"%s\n\n%s\n",
			sprintf(
				/* translators: 1: requester display name, 2: database title */
				__( '%1$s requested edit access to “%2$s” for Quick capture tasks.', 'wp-mem' ),
				sanitize_text_field( (string) ( $record['requesterName'] ?? __( 'A member', 'wp-mem' ) ) ),
				sanitize_text_field( (string) ( $record['databaseTitle'] ?? '' ) )
			),
			esc_url_raw( $url )
		);
	} else {
		$subject = __( 'Task database access requested in workspace', 'wp-mem' );
		$body    = sprintf(
			"%s\n\n%s\n",
			__( 'A workspace member requested access to a task database for Quick capture. Open the workspace to review.', 'wp-mem' ),
			esc_url_raw( $url )
		);
	}

	$payload = array(
		'to'          => $to,
		'recipientId' => absint( $recipient_id ),
		'databaseId'  => $db_id,
		'subject'     => $subject,
		'body'        => $body,
		'url'         => $url,
		'restricted'  => $is_restricted,
	);
	do_action( 'wp_mem_capture_access_request_email', $payload );

	if ( function_exists( 'wp_mem_sharing_is_email_suppressed' ) && wp_mem_sharing_is_email_suppressed() ) {
		return false;
	}

	return (bool) wp_mail( $payload['to'], $payload['subject'], $payload['body'] );
}


function wp_mem_commands_rest_capture_destinations( WP_REST_Request $request ): WP_REST_Response {
	unset( $request );

	$user_id             = get_current_user_id();
	$can_create          = current_user_can( 'edit_pages' );
	$can_create_database = $can_create && ( function_exists( 'wp_mem_databases_can_create_db' ) ? wp_mem_databases_can_create_db() : true );
	$can_publish_pages   = current_user_can( 'publish_pages' );
	$databases           = array();
	$readable_databases  = array();
	$people              = array();
	$pending_requests    = array();
	$pending_draft       = null;
	$can_request_access  = false;

	if ( $can_create ) {
		if ( post_type_exists( 'wp_mem_db' ) ) {
			$db_query = wp_mem_workspace_posts(
				array(
					'post_type'              => 'wp_mem_db',
					'post_status'            => array( 'publish', 'private', 'draft' ),
					'suppress_filters'       => false,
					'orderby'                => array( 'title' => 'ASC', 'ID' => 'ASC' ),
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				),
				array(
					'user_id' => $user_id,
				)
			);

			foreach ( $db_query as $db ) {
				if ( ! ( $db instanceof WP_Post ) ) {
					continue;
				}
				if ( wp_mem_commands_can_create_in_db( $db ) ) {
					$databases[] = array(
						'id'    => (int) $db->ID,
						'title' => wp_mem_commands_safe_title( $db ),
					);
				} elseif ( wp_mem_commands_can_read_db( $db ) ) {
					$readable_databases[] = array(
						'id'    => (int) $db->ID,
						'title' => wp_mem_commands_safe_title( $db ),
					);
				}
			}
		}

		if ( function_exists( 'wp_mem_databases_list_people' ) ) {
			$people = wp_mem_databases_list_people();
		}

		$pending_requests   = wp_mem_commands_get_user_pending_access_requests( $user_id );
		$pending_draft      = wp_mem_commands_get_capture_draft( $user_id );
		$admin_recipients   = wp_mem_commands_capture_access_recipients( $user_id );
		$can_request_access = ! empty( $readable_databases ) || ! empty( $admin_recipients );
	}

	return rest_ensure_response(
		array(
			'canCreate'         => $can_create,
			'canCreateDatabase' => $can_create_database,
			'canPublishPages'   => $can_publish_pages,
			'canRequestAccess'  => $can_request_access,
			'databases'         => $databases,
			'readableDatabases' => $readable_databases,
			'people'            => $people,
			'pendingRequests'   => $pending_requests,
			'pendingDraft'      => $pending_draft,
		)
	);
}


function wp_mem_commands_rest_capture_matches( WP_REST_Request $request ): WP_REST_Response {
	$title       = trim( sanitize_text_field( (string) $request->get_param( 'title' ) ) );
	$text        = trim( sanitize_textarea_field( (string) $request->get_param( 'text' ) ) );
	$kind        = sanitize_key( (string) $request->get_param( 'kind' ) );
	$database_id = absint( $request->get_param( 'databaseId' ) );
	$limit       = absint( $request->get_param( 'limit' ) );

	if ( ! in_array( $kind, array( 'note', 'task', 'all' ), true ) ) {
		$kind = 'note';
	}
	if ( $limit < 1 ) {
		$limit = 5;
	} elseif ( $limit > 10 ) {
		$limit = 10;
	}

	if ( '' === $title && '' === $text ) {
		return rest_ensure_response(
			array(
				'total'   => 0,
				'matches' => array(),
			)
		);
	}

	$draft = array(
		'kind'       => $kind,
		'title'      => $title,
		'text'       => $text,
		'databaseId' => $database_id,
	);

	$user_id    = get_current_user_id();
	$candidates = wp_mem_workspace_posts(
		array(
			'post_type'              => WP_MEM_DOCUMENT_TYPES,
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'suppress_filters'       => false,
			'orderby'                => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		),
		array(
			'user_id' => $user_id,
		)
	);

	$matches    = array();
	$db_cache   = array();
	$page_cache = array();
	$snippet_q  = '' !== $title ? $title : $text;

	foreach ( $candidates as $post ) {
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}

		$page_cache[ $post->ID ] = $post;

		$db_id     = absint( get_post_meta( $post->ID, '_wp_mem_db', true ) );
		$is_record = $db_id > 0;
		$type      = $is_record ? 'record' : (string) $post->post_type;

		$item_title = wp_mem_commands_safe_title( $post );
		$raw_body   = function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' )
			? wp_mem_permissions_filter_blocks_for_viewer( (string) $post->post_content )
			: (string) $post->post_content;
		$plain_body = wp_mem_commands_viewer_plain_body( $raw_body );

		$db_title    = '';
		$context     = '';
		$fields      = array();
		$fields_text = '';

		if ( $is_record ) {
			if ( ! isset( $db_cache[ $db_id ] ) ) {
				$db_post            = get_post( $db_id );
				$db_cache[ $db_id ] = ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : __( 'Database', 'wp-mem' );
			}
			$db_title = $db_cache[ $db_id ];
			$context  = $db_title;
			$raw_f    = get_post_meta( $post->ID, '_wp_mem_fields', true );
			$fields   = wp_mem_commands_sanitize_fields( $raw_f, $post, $db_id );

			$field_parts = array();
			if ( is_array( $raw_f ) && ! empty( $raw_f['owner'] ) && is_numeric( $raw_f['owner'] ) ) {
				$owner_name = wp_mem_commands_author_name( (int) $raw_f['owner'] );
				if ( '' !== $owner_name ) {
					$field_parts[] = 'Owner: ' . $owner_name;
				}
			}
			foreach ( $fields as $k => $v ) {
				if ( '' !== $v ) {
					$field_parts[] = ucfirst( $k ) . ': ' . $v;
				}
			}
			$fields_text = implode( ' · ', $field_parts );
		} elseif ( 'page' === $post->post_type && $post->post_parent > 0 ) {
			$parent_post = $page_cache[ $post->post_parent ] ?? get_post( $post->post_parent );
			if ( $parent_post instanceof WP_Post && 'page' === $parent_post->post_type && wp_mem_permissions_can_read_document( $parent_post, null, WP_Mem_Document_Read_Policy::Document ) ) {
				$context = wp_mem_commands_safe_title( $parent_post );
			}
		}

		$score = wp_mem_commands_score_capture_match(
			$draft,
			array(
				'type'       => $type,
				'title'      => $item_title,
				'body'       => $plain_body,
				'fieldsText' => $fields_text,
				'context'    => $context,
				'databaseId' => $db_id,
				'captured'   => '' !== (string) get_post_meta( $post->ID, '_wp_mem_captured', true ),
			)
		);

		if ( $score <= 0 ) {
			continue;
		}

		$dates     = wp_mem_commands_format_dates( $post->post_modified_gmt, $post->post_modified );
		$author_id = absint( $post->post_author );
		$can_edit  = wp_mem_commands_can_update_capture_target( $post );
		$snippet   = wp_mem_commands_make_snippet( '' !== $plain_body ? $plain_body : $fields_text, $snippet_q );

		$match = array(
			'id'           => (int) $post->ID,
			'type'         => $type,
			'title'        => $item_title,
			'snippet'      => $snippet,
			'status'       => (string) $post->post_status,
			'context'      => $context,
			'databaseId'   => $db_id,
			'databaseName' => $db_title,
			'fields'       => $fields,
			'authorId'     => $author_id,
			'author'       => wp_mem_commands_author_name( $author_id ),
			'updatedAt'    => $dates['iso'],
			'canEdit'      => $can_edit,
			'baseVersion'  => wp_mem_commands_document_version( $post ),
			'route'        => array(
				'view' => 'read',
				'id'   => (int) $post->ID,
			),
			'_score'       => $score,
			'_ts'          => $dates['ts'],
		);
		if ( ! $is_record ) {
			$match['isEmptyDraft'] = wp_mem_commands_is_empty_draft( $post->post_status, $raw_body );
		}
		$matches[] = $match;
	}

	usort(
		$matches,
		static function ( mixed $a, mixed $b ): mixed {
			if ( $a['_score'] !== $b['_score'] ) {
				return $b['_score'] <=> $a['_score'];
			}
			if ( $a['_ts'] !== $b['_ts'] ) {
				return $b['_ts'] <=> $a['_ts'];
			}
			return $b['id'] <=> $a['id'];
		}
	);

	$total   = count( $matches );
	$trimmed = array_slice( $matches, 0, $limit );
	foreach ( $trimmed as &$item ) {
		unset( $item['_score'], $item['_ts'] );
		if ( 'record' === $item['type'] ) {
			$item['section'] = 'database';
			continue;
		}

		$post                      = $page_cache[ $item['id'] ];
		$item['statusLabel']       = wp_mem_document_status_label( $item['status'], $post );
		$item['passwordProtected'] = ! empty( $post->post_password );
		$item                     += wp_mem_commands_result_sharing_meta( $post );
		$item['section']           = function_exists( 'wp_mem_tree_classify_section' )
			? wp_mem_tree_classify_section( $post, $user_id, $item['hasShares'] ?? null )
			: ( 'draft' === $post->post_status && (int) $post->post_author === $user_id ? 'personal' : 'shared' );
	}
	unset( $item );

	return rest_ensure_response(
		array(
			'total'   => $total,
			'matches' => $trimmed,
		)
	);
}


function wp_mem_commands_rest_capture_access_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$user_id     = get_current_user_id();
	$database_id = absint( $request->get_param( 'databaseId' ) );
	$note        = trim( sanitize_textarea_field( (string) $request->get_param( 'note' ) ) );
	if ( wp_mem_commands_strlen( $note ) > 500 ) {
		$note = wp_mem_commands_substr( $note, 0, 500 );
	}

	$db_post  = null;
	$db_title = '';
	if ( $database_id > 0 ) {
		$candidate = get_post( $database_id );
		if ( ! ( $candidate instanceof WP_Post ) || 'wp_mem_db' !== $candidate->post_type || ! wp_mem_commands_can_read_db( $candidate ) ) {
			return new WP_Error(
				'wp_mem_destination_forbidden',
				__( 'You do not have access to the selected database.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		if ( wp_mem_commands_can_create_in_db( $candidate ) ) {
			return new WP_Error(
				'wp_mem_already_editable',
				__( 'You already have edit access to this database.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$db_post  = $candidate;
		$db_title = wp_mem_commands_safe_title( $db_post );
	}

	$stored = get_option( 'wp_mem_capture_access_requests', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}

	$reconciled = wp_mem_commands_reconcile_user_access_requests(
		$stored,
		$user_id,
		static fn( $db_id ) => wp_mem_commands_user_can_create_in_db( $user_id, $db_id ),
		static function ( int $db_id ): mixed {
			$post = get_post( $db_id );
			return ( $post instanceof WP_Post )
				&& 'wp_mem_db' === $post->post_type
				&& ! in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true );
		}
	);
	$stored     = $reconciled['requests'];
	if ( $reconciled['changed'] ) {
		update_option( 'wp_mem_capture_access_requests', wp_mem_commands_trim_access_requests( $stored ), false );
	}

	// Deduplicate only genuinely live pending requests; fulfilled or closed requests allow a fresh request.
	$existing = wp_mem_commands_find_live_pending_access_request( $stored, $user_id, $database_id );
	if ( is_array( $existing ) ) {
		return new WP_REST_Response(
			array(
				'ok'            => true,
				'duplicate'     => true,
				'request'       => array(
					'id'            => sanitize_text_field( (string) ( $existing['id'] ?? '' ) ),
					'databaseId'    => $database_id,
					'databaseTitle' => $db_title,
					'note'          => sanitize_textarea_field( (string) ( $existing['note'] ?? '' ) ),
					'status'        => 'pending',
					'createdAt'     => sanitize_text_field( (string) ( $existing['createdAt'] ?? '' ) ),
				),
				'notifiedCount' => 0,
			),
			200
		);
	}

	$recipients = wp_mem_commands_capture_access_recipients( $user_id, $db_post );
	$req_id     = 'car_' . wp_generate_password( 10, false, false );
	$created_at = gmdate( 'c' );
	$record     = array(
		'id'            => $req_id,
		'requesterId'   => $user_id,
		'requesterName' => wp_mem_commands_author_name( $user_id ),
		'databaseId'    => $database_id,
		'databaseTitle' => $db_title,
		'note'          => $note,
		'status'        => 'pending',
		'createdAt'     => $created_at,
		'recipientIds'  => $recipients,
	);

	array_unshift( $stored, $record );
	$stored = wp_mem_commands_trim_access_requests( $stored, 100 );
	update_option( 'wp_mem_capture_access_requests', $stored, false );

	$notified = 0;
	foreach ( $recipients as $recipient_id ) {
		$inbox_sent = wp_mem_commands_add_access_request_inbox_item( $recipient_id, $record );
		$email_sent = wp_mem_commands_send_access_request_email( $recipient_id, $record, $db_post );
		if ( $inbox_sent || $email_sent ) {
			++$notified;
		}
	}

	do_action( 'wp_mem_capture_access_requested', $record, $recipients );

	return new WP_REST_Response(
		array(
			'ok'            => true,
			'duplicate'     => false,
			'request'       => array(
				'id'            => $req_id,
				'databaseId'    => $database_id,
				'databaseTitle' => $db_title,
				'note'          => $note,
				'status'        => 'pending',
				'createdAt'     => $created_at,
			),
			'notifiedCount' => $notified,
		),
		201
	);
}

/**
 * Convert plain text into clean, escaped WordPress paragraph blocks.
 *
 * @param string $text Plain text input.
 * @return string Gutenberg block HTML.
 */
function wp_mem_commands_text_to_blocks( string $text ): string {
	$text = str_replace( array( "\r\n", "\r" ), "\n", trim( (string) $text ) );
	if ( '' === $text ) {
		return '';
	}

	$paragraphs = preg_split( '/\n{2,}/', $text );
	$blocks     = array();

	foreach ( $paragraphs as $paragraph ) {
		$paragraph = trim( (string) $paragraph );
		if ( '' === $paragraph ) {
			continue;
		}
		$safe     = nl2br( esc_html( $paragraph ), false );
		$blocks[] = "<!-- wp:paragraph -->\n<p>" . $safe . "</p>\n<!-- /wp:paragraph -->";
	}

	return implode( "\n\n", $blocks );
}


function wp_mem_commands_rest_capture( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return new WP_Error(
			'wp_mem_capture_forbidden',
			__( 'You do not have permission to create notes or tasks in this workspace.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$kind              = sanitize_key( (string) $request->get_param( 'kind' ) );
	$raw_title         = trim( sanitize_text_field( (string) $request->get_param( 'title' ) ) );
	$raw_text          = trim( sanitize_textarea_field( (string) $request->get_param( 'text' ) ) );
	$database_id       = absint( $request->get_param( 'databaseId' ) );
	$parent_id         = absint( $request->get_param( 'parentId' ) );
	$target_id         = absint( $request->get_param( 'targetId' ) );
	$base_version      = trim( sanitize_text_field( (string) $request->get_param( 'baseVersion' ) ) );
	$owner_id          = absint( $request->get_param( 'ownerId' ) );
	$raw_due_date      = trim( (string) $request->get_param( 'dueDate' ) );
	$due_date          = wp_mem_commands_normalize_date( $raw_due_date );
	$client_request_id = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $request->get_param( 'clientRequestId' ) );
	$client_request_id = substr( (string) $client_request_id, 0, 64 );

	if ( ! in_array( $kind, array( 'note', 'task' ), true ) ) {
		$kind = 'note';
	}

	if ( '' === $raw_title && '' === $raw_text ) {
		return new WP_Error(
			'wp_mem_capture_empty',
			__( 'Enter a title or note before saving.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( '' !== $raw_due_date && '' === $due_date ) {
		return new WP_Error(
			'wp_mem_invalid_due_date',
			__( 'dueDate must be a valid calendar date in YYYY-MM-DD format.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $owner_id > 0 && ! wp_mem_commands_is_valid_owner( $owner_id ) ) {
		return new WP_Error(
			'wp_mem_invalid_owner',
			__( 'Select a valid workspace member as the task owner.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$user_id       = get_current_user_id();
	$transient_key = '' !== $client_request_id ? 'wp_mem_cap_' . $user_id . '_' . md5( $client_request_id ) : '';

	// Guard against duplicate submissions via short-lived idempotency token.
	if ( '' !== $transient_key ) {
		$cached      = get_transient( $transient_key );
		$existing_id = is_array( $cached ) ? absint( $cached['id'] ?? 0 ) : absint( $cached );
		$was_updated = is_array( $cached ) && ! empty( $cached['updated'] );
		if ( $existing_id > 0 ) {
			$existing           = get_post( $existing_id );
			$existing_is_record = $existing instanceof WP_Post && ( 'wp_mem_record' === $existing->post_type || absint( get_post_meta( $existing->ID, '_wp_mem_db', true ) ) > 0 );
			$existing_policy    = $existing_is_record ? WP_Mem_Document_Read_Policy::DatabaseView : WP_Mem_Document_Read_Policy::Document;
			if ( $existing instanceof WP_Post && wp_mem_permissions_can_read_document( $existing, null, $existing_policy ) ) {
				$existing_db     = absint( get_post_meta( $existing->ID, '_wp_mem_db', true ) );
				$existing_db_obj = $existing_db > 0 ? get_post( $existing_db ) : null;
				$raw_existing_f  = get_post_meta( $existing->ID, '_wp_mem_fields', true );
				$existing_fields = wp_mem_commands_sanitize_fields( $raw_existing_f, $existing, $existing_db );
				$existing_owner  = ( is_array( $raw_existing_f ) && ! empty( $raw_existing_f['owner'] ) && is_numeric( $raw_existing_f['owner'] ) )
					? (int) $raw_existing_f['owner']
					: 0;
				if ( $existing_owner > 0 ) {
					$existing_fields['owner'] = $existing_owner;
				}
				$payload = array(
					'id'          => (int) $existing->ID,
					'kind'        => $existing_db > 0 ? 'task' : $kind,
					'title'       => wp_mem_commands_safe_title( $existing ),
					'status'      => (string) $existing->post_status,
					'databaseId'  => $existing_db,
					'database'    => ( $existing_db_obj instanceof WP_Post ) ? wp_mem_commands_safe_title( $existing_db_obj ) : '',
					'ownerId'     => $existing_owner,
					'fields'      => $existing_fields,
					'duplicate'   => true,
					'updated'     => $was_updated,
					'appended'    => false,
					'baseVersion' => wp_mem_commands_document_version( $existing ),
					'route'       => array(
						'view' => 'read',
						'id'   => (int) $existing->ID,
					),
				);
				if ( $existing_db > 0 ) {
					$payload['databaseRoute'] = array(
						'view' => 'database',
						'id'   => $existing_db,
					);
				}
				return new WP_REST_Response( $payload, 200 );
			}
		}
	}

	// Intentional update mode: append follow-up details to an authorized existing item without overwriting.
	if ( $target_id > 0 ) {
		if ( $database_id > 0 || $parent_id > 0 ) {
			return new WP_Error(
				'wp_mem_invalid_destination',
				__( 'Do not combine targetId with databaseId or parentId.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$target_post = get_post( $target_id );
		if ( ! ( $target_post instanceof WP_Post ) || ! wp_mem_commands_can_update_capture_target( $target_post ) ) {
			return new WP_Error(
				'wp_mem_target_forbidden',
				__( 'You do not have permission to update the selected item.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		$target_db_id = absint( get_post_meta( $target_post->ID, '_wp_mem_db', true ) );
		if ( 0 === $target_db_id && 'note' === $kind && ( '' !== $due_date || $owner_id > 0 ) ) {
			return new WP_Error(
				'wp_mem_invalid_fields',
				__( 'Task owner and due date apply only to tasks or database records.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $base_version ) {
			return new WP_Error( 'wp_mem_capture_missing_version', __( 'Select a current match before updating this item.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		$current_version = wp_mem_commands_document_version( $target_post );
		if ( ! hash_equals( $current_version, $base_version ) ) {
			$latest_body = function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' )
				? wp_mem_permissions_filter_blocks_for_viewer( (string) $target_post->post_content )
				: (string) $target_post->post_content;
			$latest_dates = wp_mem_commands_format_dates( $target_post->post_modified_gmt, $target_post->post_modified );
			return new WP_Error(
				'wp_mem_capture_conflict',
				__( 'This item changed while you were reviewing it. Refresh matches to review the latest version before updating.', 'wp-mem' ),
				array(
					'status'          => 409,
					'currentVersion'  => $current_version,
					'latestTitle'     => wp_mem_commands_safe_title( $target_post ),
					'latestSnippet'   => wp_mem_commands_make_snippet( wp_mem_commands_viewer_plain_body( $latest_body ) ),
					'latestUpdatedAt' => $latest_dates['iso'],
				)
			);
		}

		$existing_title = wp_mem_commands_safe_title( $target_post );
		$append_blocks  = wp_mem_commands_build_append_blocks( $existing_title, $raw_title, $raw_text );
		$has_field_edit = ( $target_db_id > 0 || 'task' === $kind ) && ( '' !== $due_date || $owner_id > 0 );

		if ( '' === $append_blocks && ! $has_field_edit ) {
			return new WP_Error(
				'wp_mem_capture_empty_update',
				__( 'Enter additional details to append to this item.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$existing_content = (string) $target_post->post_content;
		$next_content     = '' !== $append_blocks
			? ( '' !== $existing_content ? $existing_content . "\n\n" . $append_blocks : $append_blocks )
			: $existing_content;

		$updated_id = wp_update_post(
			wp_slash(
				array(
					'ID'           => (int) $target_post->ID,
					'post_content' => $next_content,
				)
			),
			true
		);

		if ( is_wp_error( $updated_id ) ) {
			return new WP_Error(
				'wp_mem_capture_failed',
				$updated_id->get_error_message(),
				array( 'status' => 500 )
			);
		}

		$stored_fields = get_post_meta( $target_post->ID, '_wp_mem_fields', true );
		if ( ! is_array( $stored_fields ) ) {
			$stored_fields = array();
		}
		if ( $has_field_edit ) {
			if ( '' !== $due_date ) {
				$stored_fields['due_date'] = $due_date;
			}
			if ( $owner_id > 0 ) {
				$stored_fields['owner'] = $owner_id;
			}
			update_post_meta( $target_post->ID, '_wp_mem_fields', wp_slash( $stored_fields ) );
		}

		if ( '' !== $transient_key ) {
			set_transient(
				$transient_key,
				array(
					'id'      => (int) $target_post->ID,
					'updated' => true,
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		$fresh            = get_post( $target_post->ID );
		$target_db_post   = $target_db_id > 0 ? get_post( $target_db_id ) : null;
		$response_fields  = wp_mem_commands_sanitize_fields( $stored_fields, $fresh, $target_db_id );
		$effective_owner  = ( ! empty( $stored_fields['owner'] ) && is_numeric( $stored_fields['owner'] ) )
			? (int) $stored_fields['owner']
			: 0;
		if ( $effective_owner > 0 ) {
			$response_fields['owner'] = $effective_owner;
		}

		$response_data = array(
			'id'          => (int) $fresh->ID,
			'kind'        => $target_db_id > 0 ? 'task' : $kind,
			'title'       => wp_mem_commands_safe_title( $fresh ),
			'status'      => (string) $fresh->post_status,
			'databaseId'  => $target_db_id,
			'database'    => ( $target_db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $target_db_post ) : '',
			'ownerId'     => $effective_owner,
			'fields'      => $response_fields,
			'updated'     => true,
			'appended'    => '' !== $append_blocks,
			'baseVersion' => wp_mem_commands_document_version( $fresh ),
			'route'       => array(
				'view' => 'read',
				'id'   => (int) $fresh->ID,
			),
		);
		if ( $target_db_id > 0 ) {
			$response_data['databaseRoute'] = array(
				'view' => 'database',
				'id'   => $target_db_id,
			);
		}

		if ( 'task' === $kind || $target_db_id > 0 ) {
			wp_mem_commands_delete_capture_draft( $user_id );
		}

		return new WP_REST_Response( $response_data, 200 );
	}

	if ( 'note' === $kind && $owner_id > 0 ) {
		return new WP_Error(
			'wp_mem_invalid_owner',
			__( 'An ownerId can only be set when kind is task.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( '' === $raw_title ) {
		$first_line = strtok( str_replace( array( "\r\n", "\r" ), "\n", $raw_text ), "\n" );
		$raw_title  = wp_mem_commands_substr( trim( (string) $first_line ), 0, 80 );
		if ( '' === $raw_title ) {
			$raw_title = ( 'task' === $kind ) ? __( 'Untitled task', 'wp-mem' ) : __( 'Quick note', 'wp-mem' );
		}
	}

	// Enforce destination permissions before writing anything.
	$db_post = null;
	if ( 'task' === $kind && $database_id > 0 ) {
		if ( ! wp_mem_commands_can_create_in_db( $database_id ) ) {
			return new WP_Error(
				'wp_mem_destination_forbidden',
				__( 'You do not have permission to add tasks to the selected database.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		$db_post = get_post( $database_id );
	} else {
		$database_id = 0;
	}

	if ( 0 === $database_id && $parent_id > 0 ) {
		if ( 'page' !== get_post_type( $parent_id ) || ! wp_mem_commands_can_edit_page( $parent_id ) ) {
			return new WP_Error(
				'wp_mem_parent_forbidden',
				__( 'You do not have permission to add pages under the selected parent.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	} else {
		$parent_id = 0;
	}

	// Keep captured notes and private-db records off the public site frontend.
	$post_status = 'draft';
	if ( 'task' === $kind && $database_id > 0 && current_user_can( 'publish_pages' ) ) {
		$post_status = 'private';
	}

	$post_id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'task' === $kind && $database_id > 0 ? 'wp_mem_record' : 'page',
				'post_status'  => $post_status,
				'post_title'   => $raw_title,
				'post_content' => wp_mem_commands_text_to_blocks( $raw_text ),
				'post_author'  => $user_id,
				'post_parent'  => $parent_id,
			)
		),
		true
	);

	if ( is_wp_error( $post_id ) ) {
		return new WP_Error(
			'wp_mem_capture_failed',
			$post_id->get_error_message(),
			array( 'status' => 500 )
		);
	}

	$post_id = absint( $post_id );
	$fields  = array();

	update_post_meta( $post_id, '_wp_mem_captured', $kind );

	if ( 'task' === $kind ) {
		$fields['status'] = 'To do';
		if ( '' !== $due_date ) {
			$fields['due_date'] = $due_date;
		}
		if ( $owner_id > 0 ) {
			$fields['owner'] = $owner_id;
		}
		if ( $database_id > 0 ) {
			update_post_meta( $post_id, '_wp_mem_db', $database_id );
			update_post_meta( $post_id, '_wp_mem_last_editor', $user_id );
			update_post_meta( $post_id, '_wp_mem_modified_at', current_time( 'mysql', true ) );
			update_post_meta( $post_id, '_wp_mem_record_rev', 1 );
		}
		update_post_meta( $post_id, '_wp_mem_fields', $fields );
	}

	if ( '' !== $transient_key ) {
		set_transient(
			$transient_key,
			array(
				'id'      => $post_id,
				'updated' => false,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	$fresh         = get_post( $post_id );
	$response_data = array(
		'id'          => $post_id,
		'kind'        => $kind,
		'title'       => $raw_title,
		'status'      => $fresh instanceof WP_Post ? (string) $fresh->post_status : $post_status,
		'databaseId'  => $database_id,
		'database'    => ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : '',
		'ownerId'     => $owner_id,
		'fields'      => $fields,
		'updated'     => false,
		'appended'    => false,
		'baseVersion' => $fresh instanceof WP_Post ? wp_mem_commands_document_version( $fresh ) : '',
		'route'       => array(
			'view' => 'read',
			'id'   => $post_id,
		),
	);

	if ( $database_id > 0 ) {
		$response_data['databaseRoute'] = array(
			'view' => 'database',
			'id'   => $database_id,
		);
	}

	if ( 'task' === $kind ) {
		wp_mem_commands_delete_capture_draft( $user_id );
	}

	return new WP_REST_Response( $response_data, 201 );
}

/**
 * Parse stored scope/threadId/eventKey metadata on a raw inbox entry.
 *
 * Pure helper (safe in CLI unit tests without WordPress bootstrapped).
 * Keeps private-note entries flagged via `isNote` even when threadId is missing
 * so callers always enforce separate editor permissions on private notes.
 *
 * @param array<string, mixed> $entry Raw inbox entry.
 * @return array{isNote: bool, scope: string, threadId: string}
 */
function wp_mem_commands_parse_inbox_target( array $entry ): array {
	$raw_scope  = isset( $entry['scope'] ) ? strtolower( trim( (string) $entry['scope'] ) ) : '';
	$raw_scope  = preg_replace( '/[^a-z0-9_-]/', '', $raw_scope );
	$raw_thread = isset( $entry['threadId'] ) ? trim( (string) $entry['threadId'] ) : '';
	$event_key  = isset( $entry['eventKey'] ) ? trim( (string) $entry['eventKey'] ) : '';

	$is_note = ( 'note' === $raw_scope )
		|| ( '' === $raw_scope && ( 0 === strpos( $raw_thread, 'note_' ) || 0 === strpos( $event_key, 'note:' ) ) );

	if ( $is_note ) {
		$note_id = '';
		if ( '' !== $raw_thread && preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $raw_thread ) ) {
			$note_id = $raw_thread;
		} elseif ( '' === $raw_thread && preg_match( '/^note:\d+:n-([a-zA-Z0-9_-]{1,64}):\d+$/D', $event_key, $matches ) ) {
			$note_id = $matches[1];
		}

		return array(
			'isNote'   => true,
			'scope'    => '' !== $note_id ? 'note' : '',
			'threadId' => $note_id,
		);
	}

	$is_comment = ( 'comment' === $raw_scope )
		|| ( '' === $raw_scope && ( 0 === strpos( $raw_thread, 'comment-' ) || 0 === strpos( $event_key, 'comment:' ) ) );

	if ( $is_comment ) {
		$comment_id = '';
		if ( '' !== $raw_thread && preg_match( '/^(?:comment-)?([1-9]\d*)$/D', $raw_thread, $matches ) ) {
			$comment_id = $matches[1];
		} elseif ( '' === $raw_thread && preg_match( '/^comment:\d+:c-([1-9]\d*):\d+$/D', $event_key, $matches ) ) {
			$comment_id = $matches[1];
		}

		return array(
			'isNote'   => false,
			'scope'    => '' !== $comment_id ? 'comment' : '',
			'threadId' => $comment_id,
		);
	}

	return array(
		'isNote'   => false,
		'scope'    => '',
		'threadId' => '',
	);
}

/**
 * Enforce separate private-note permissions and verify that the target comment
 * or editorial note still exists on this exact page.
 *
 * @param array<string, mixed> $entry   Raw inbox entry.
 * @param int                  $page_id Permitted page ID.
 * @return array{allowed: bool, scope: string, threadId: string}
 */
function wp_mem_commands_resolve_inbox_target( array $entry, int $page_id, int $user_id ): array {
	$parsed  = wp_mem_commands_parse_inbox_target( $entry );
	$page_id = absint( $page_id );
	$user_id = absint( $user_id );

	if ( $parsed['isNote'] ) {
		$can_edit = function_exists( 'wp_mem_sharing_can' )
			? wp_mem_sharing_can( $page_id, 'edit', $user_id )
			: wp_mem_commands_can_edit_page( $page_id );
		if ( ! $can_edit ) {
			return array(
				'allowed'  => false,
				'scope'    => '',
				'threadId' => '',
			);
		}

		$note_id = '';
		if ( 'note' === $parsed['scope'] && '' !== $parsed['threadId'] && function_exists( 'wp_mem_sharing_get_editorial_notes' ) ) {
			foreach ( wp_mem_sharing_get_editorial_notes( $page_id ) as $note ) {
				if ( is_array( $note ) && (string) ( $note['id'] ?? '' ) === $parsed['threadId'] ) {
					$note_id = $parsed['threadId'];
					break;
				}
			}
		}

		return array(
			'allowed'  => true,
			'scope'    => '' !== $note_id ? 'note' : '',
			'threadId' => $note_id,
		);
	}

	if ( 'comment' === $parsed['scope'] && '' !== $parsed['threadId'] ) {
		$comment_id = absint( $parsed['threadId'] );
		$comment    = $comment_id > 0 ? get_comment( $comment_id ) : null;
		$valid      = ( $comment instanceof WP_Comment )
			&& (int) $comment->comment_post_ID === $page_id
			&& in_array( (string) $comment->comment_approved, array( '1', 'approve' ), true )
			&& in_array( (string) $comment->comment_type, array( '', 'comment' ), true )
			&& ! get_comment_meta( $comment_id, '_wp_mem_private', true );

		return array(
			'allowed'  => true,
			'scope'    => $valid ? 'comment' : '',
			'threadId' => $valid ? (string) $comment_id : '',
		);
	}

	return array(
		'allowed'  => true,
		'scope'    => '',
		'threadId' => '',
	);
}

/**
 * Check whether a database task status value represents completed/closed work.
 *
 * Pure helper (safe in CLI unit tests without WordPress bootstrapped).
 *
 * @param string $status Status label.
 */
function wp_mem_commands_is_completed_status( string $status ): bool {
	$normalized = strtolower( trim( (string) $status ) );
	return in_array(
		$normalized,
		array( 'done', 'completed', 'complete', 'closed', 'resolved', 'archived', 'cancelled', 'canceled' ),
		true
	);
}

/**
 * Count unchecked checklist items inside parsed Gutenberg blocks (`wp-mem/checklist`).
 *
 * @param array<int, mixed> $blocks Parsed block tree.
 */
function wp_mem_commands_count_open_checklist_blocks( array $blocks ): int {
	$count = 0;
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		if ( 'wp-mem/checklist' === ( $block['blockName'] ?? '' ) ) {
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$items = array();
			if ( isset( $attrs['checklistItems'] ) && is_array( $attrs['checklistItems'] ) ) {
				$items = $attrs['checklistItems'];
			} elseif ( isset( $attrs['items'] ) && is_array( $attrs['items'] ) ) {
				$items = $attrs['items'];
			}
			foreach ( $items as $item ) {
				if ( is_array( $item ) && empty( $item['checked'] ) && '' !== trim( wp_strip_all_tags( (string) ( $item['text'] ?? '' ) ) ) ) {
					++$count;
				}
			}
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$count += wp_mem_commands_count_open_checklist_blocks( $block['innerBlocks'] );
		}
	}
	return $count;
}

/**
 * Resolve field IDs for status, due date, and person owner from a database schema.
 *
 * @param int $db_id Database post ID.
 * @return array{statusId: string, dateId: string, personId: string}
 */
function wp_mem_commands_db_followup_fields( int $db_id ): array {
	$schema    = get_post_meta( absint( $db_id ), '_wp_mem_db_schema', true );
	$status_id = '';
	$date_id   = '';
	$person_id = '';

	if ( is_array( $schema ) ) {
		foreach ( $schema as $field ) {
			if ( ! is_array( $field ) || empty( $field['id'] ) || empty( $field['type'] ) ) {
				continue;
			}
			$fid  = (string) $field['id'];
			$type = (string) $field['type'];
			if ( 'status' === $type && '' === $status_id ) {
				$status_id = $fid;
			} elseif ( 'date' === $type && '' === $date_id ) {
				$date_id = $fid;
			} elseif ( 'person' === $type && '' === $person_id ) {
				$person_id = $fid;
			}
		}
	}

	return array(
		'statusId' => $status_id,
		'dateId'   => $date_id,
		'personId' => $person_id,
	);
}

/**
 * Determine whether a non-database page represents a standalone task using existing task storage.
 *
 * Pure helper (safe in CLI unit tests without WordPress bootstrapped).
 *
 * @param string               $captured_kind Value of `_wp_mem_captured` meta (e.g. 'task', 'note', '').
 * @param array<string, mixed> $fields        Value of `_wp_mem_fields` meta.
 */
function wp_mem_commands_is_standalone_task( string $captured_kind, array $fields ): bool {
	$kind = strtolower( trim( (string) $captured_kind ) );
	if ( 'task' === $kind ) {
		return true;
	}
	return array_key_exists( 'status', $fields )
		|| array_key_exists( 'due_date', $fields )
		|| array_key_exists( 'owner', $fields );
}

/**
 * Evaluate a database record or standalone task page against due-date, completion, and ownership rules (#397, #421).
 *
 * Pure helper (safe in CLI unit tests without WordPress bootstrapped).
 * Returns null when the item is completed or not an actionable task.
 *
 * @param array<string, mixed> $task    Task descriptor: pageId, title, fields, fieldMap, databaseId, databaseName, capturedKind, updated, ts.
 * @param int                  $user_id Viewing WordPress user ID.
 * @param string               $today   Current YYYY-MM-DD calendar date.
 * @return array<string, mixed>|null
 */
function wp_mem_commands_build_task_followup( array $task, int $user_id, string $today ): ?array {
	$user_id   = (int) abs( (int) $user_id );
	$page_id   = (int) abs( (int) ( $task['pageId'] ?? 0 ) );
	$db_id     = (int) abs( (int) ( $task['databaseId'] ?? 0 ) );
	$db_name   = $db_id > 0 ? (string) ( $task['databaseName'] ?? '' ) : '';
	$raw_vals  = isset( $task['fields'] ) && is_array( $task['fields'] ) ? $task['fields'] : array();
	$field_map = isset( $task['fieldMap'] ) && is_array( $task['fieldMap'] ) ? $task['fieldMap'] : array();

	if ( $page_id <= 0 ) {
		return null;
	}

	if ( $db_id <= 0 && ! wp_mem_commands_is_standalone_task( (string) ( $task['capturedKind'] ?? '' ), $raw_vals ) ) {
		return null;
	}

	$status_key = ! empty( $field_map['statusId'] ) ? (string) $field_map['statusId'] : 'status';
	$date_key   = ! empty( $field_map['dateId'] ) ? (string) $field_map['dateId'] : 'due_date';
	$person_key = ! empty( $field_map['personId'] ) ? (string) $field_map['personId'] : 'owner';

	$raw_status = isset( $raw_vals[ $status_key ] ) && is_scalar( $raw_vals[ $status_key ] )
		? (string) $raw_vals[ $status_key ]
		: '';
	$status_val = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $raw_status ) : trim( $raw_status );
	$due_raw    = isset( $raw_vals[ $date_key ] ) && is_scalar( $raw_vals[ $date_key ] )
		? (string) $raw_vals[ $date_key ]
		: '';
	$due_date   = wp_mem_commands_normalize_date( $due_raw );

	$assigned_to_me = false;
	if ( $user_id > 0 && array_key_exists( $person_key, $raw_vals ) ) {
		$owner_val = $raw_vals[ $person_key ];
		if ( is_numeric( $owner_val ) ) {
			$assigned_to_me = (int) abs( (int) $owner_val ) === $user_id;
		} elseif ( is_array( $owner_val ) ) {
			foreach ( $owner_val as $member ) {
				if ( is_numeric( $member ) && (int) abs( (int) $member ) === $user_id ) {
					$assigned_to_me = true;
					break;
				}
			}
		}
	}

	$is_done = '' !== $status_val && wp_mem_commands_is_completed_status( $status_val );
	$is_open = ! $is_done && ( '' !== $status_val || '' !== $due_date || $assigned_to_me );
	if ( ! $is_open ) {
		return null;
	}

	$today_norm = wp_mem_commands_normalize_date( (string) $today );
	$overdue    = '' !== $due_date && '' !== $today_norm && $due_date < $today_norm;
	$open_label = function_exists( '__' ) ? __( 'Open', 'wp-mem' ) : 'Open';

	return array(
		'id'           => 'task-' . $page_id,
		'kind'         => 'task',
		'pageId'       => $page_id,
		'title'        => (string) ( $task['title'] ?? '' ),
		'status'       => '' !== $status_val ? $status_val : $open_label,
		'dueDate'      => $due_date,
		'overdue'      => $overdue,
		'assignedToMe' => $assigned_to_me,
		'openCount'    => 1,
		'databaseId'   => $db_id,
		'databaseName' => $db_name,
		'updated'      => (string) ( $task['updated'] ?? '' ),
		'_priority'    => $overdue ? ( $assigned_to_me ? 0 : 1 ) : ( $assigned_to_me ? 2 : 4 ),
		'_ts'          => (int) ( $task['ts'] ?? 0 ),
	);
}

/**
 * Sort accessible follow-up items with a stable total-order tie-breaker and slice one page (#68, #421).
 *
 * Pure helper (safe in CLI unit tests without WordPress bootstrapped).
 * Out-of-range pages clamp to totalPages so shrinking access sets never strand callers on an empty page.
 *
 * @param array<int, array<string, mixed>> $items    Accessible follow-up entries.
 * @param int                              $page     Requested 1-based page number.
 * @param int                              $per_page Page size (1..25).
 * @return array{items: array<int, array<string, mixed>>, count: int, pagination: array{page: int, perPage: int, total: int, totalPages: int, hasMore: bool}}
 */
function wp_mem_commands_sort_and_paginate_follow_ups( array $items, int $page = 1, int $per_page = 12 ): array {
	$per_page = max( 1, min( 25, (int) $per_page ) );

	usort(
		$items,
		static function ( mixed $a, mixed $b ): mixed {
			$ap = (int) ( $a['_priority'] ?? 99 );
			$bp = (int) ( $b['_priority'] ?? 99 );
			if ( $ap !== $bp ) {
				return $ap <=> $bp;
			}
			$a_due = (string) ( $a['dueDate'] ?? '' );
			$b_due = (string) ( $b['dueDate'] ?? '' );
			if ( '' !== $a_due && '' !== $b_due && $a_due !== $b_due ) {
				return strcmp( $a_due, $b_due );
			}
			if ( '' !== $a_due && '' === $b_due ) {
				return -1;
			}
			if ( '' === $a_due && '' !== $b_due ) {
				return 1;
			}
			$at = (int) ( $a['_ts'] ?? 0 );
			$bt = (int) ( $b['_ts'] ?? 0 );
			if ( $at !== $bt ) {
				return $bt <=> $at;
			}
			$a_page = (int) ( $a['pageId'] ?? 0 );
			$b_page = (int) ( $b['pageId'] ?? 0 );
			if ( $a_page !== $b_page ) {
				return $b_page <=> $a_page;
			}
			$a_id = (string) ( $a['id'] ?? '' );
			$b_id = (string) ( $b['id'] ?? '' );
			if ( $a_id !== $b_id ) {
				return strcmp( $a_id, $b_id );
			}
			return strcmp( (string) ( $a['kind'] ?? '' ), (string) ( $b['kind'] ?? '' ) );
		}
	);

	$total       = count( $items );
	$total_pages = max( 1, (int) ceil( $total / $per_page ) );
	$page        = min( max( 1, (int) $page ), $total_pages );
	$offset      = ( $page - 1 ) * $per_page;
	$trimmed     = array_slice( $items, $offset, $per_page );
	foreach ( $trimmed as &$entry ) {
		unset( $entry['_priority'], $entry['_ts'] );
	}
	unset( $entry );

	return array(
		'items'      => array_values( $trimmed ),
		'count'      => $total,
		'pagination' => array(
			'page'       => $page,
			'perPage'    => $per_page,
			'total'      => $total,
			'totalPages' => $total_pages,
			'hasMore'    => $page < $total_pages,
		),
	);
}

/**
 * Collect permission-checked unresolved workspace follow-ups for Inbox review (#397, #68, #421).
 *
 * Surfaces actionable outstanding work — open/overdue database task records and standalone
 * tasks, open editorial note threads (strictly for verified page editors), pages with
 * unchecked checklist items, and pending-review pages — while excluding completed work,
 * revoked items, and unrelated ordinary drafts. Access is checked fresh before counting or paging.
 *
 * @param int $limit   Maximum number of follow-up items to return per page (1..25).
 * @param int $page    1-based page number to return.
 * @return array{items: array<int, array<string, mixed>>, count: int, pagination: array{page: int, perPage: int, total: int, totalPages: int, hasMore: bool}}
 */
function wp_mem_commands_get_follow_ups( int $user_id, int $limit = 12, int $page = 1 ): array {
	$user_id = absint( $user_id );
	$limit   = max( 1, min( 25, absint( $limit ) ) );
	$page    = max( 1, absint( $page ) );

	if ( $user_id <= 0 || ! function_exists( 'wp_mem_workspace_posts' ) ) {
		return array(
			'items'      => array(),
			'count'      => 0,
			'pagination' => array(
				'page'       => 1,
				'perPage'    => $limit,
				'total'      => 0,
				'totalPages' => 1,
				'hasMore'    => false,
			),
		);
	}

	$today    = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	$posts    = wp_mem_workspace_posts(
		array(
			'post_type'              => WP_MEM_DOCUMENT_TYPES,
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'suppress_filters'       => false,
			'orderby'                => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		),
		array(
			'user_id' => $user_id,
		)
	);
	$db_cache = array();
	$items    = array();

	foreach ( $posts as $post ) {
		$follow_db_id = ( $post instanceof WP_Post ) ? absint( get_post_meta( $post->ID, '_wp_mem_db', true ) ) : 0;
		$follow_record = ( $post instanceof WP_Post ) && ( 'wp_mem_record' === $post->post_type || $follow_db_id > 0 );
		$follow_policy = $follow_record ? WP_Mem_Document_Read_Policy::DatabaseView : WP_Mem_Document_Read_Policy::Document;
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_permissions_can_read_document( $post, null, $follow_policy ) ) {
			continue;
		}
		if ( function_exists( 'wp_mem_sharing_can' ) && ! wp_mem_sharing_can( $post->ID, 'read', $user_id ) ) {
			continue;
		}

		$page_id  = (int) $post->ID;
		$title    = wp_mem_commands_safe_title( $post );
		$dates    = wp_mem_commands_format_dates( $post->post_modified_gmt, $post->post_modified );
		$db_id    = absint( get_post_meta( $page_id, '_wp_mem_db', true ) );
		$can_edit = wp_mem_commands_can_edit_page( $post )
			&& ( ! function_exists( 'wp_mem_sharing_can' ) || wp_mem_sharing_can( $page_id, 'edit', $user_id ) );

		$is_standalone_task = false;
		if ( $db_id > 0 ) {
			if ( ! isset( $db_cache[ $db_id ] ) ) {
				$db_post            = get_post( $db_id );
				$db_cache[ $db_id ] = array(
					'title'  => ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : __( 'Database', 'wp-mem' ),
					'fields' => wp_mem_commands_db_followup_fields( $db_id ),
				);
			}
			$db_meta   = $db_cache[ $db_id ];
			$raw_vals  = get_post_meta( $page_id, '_wp_mem_fields', true );
			$raw_vals  = is_array( $raw_vals ) ? $raw_vals : array();
			$task_item = wp_mem_commands_build_task_followup(
				array(
					'pageId'       => $page_id,
					'title'        => $title,
					'fields'       => $raw_vals,
					'fieldMap'     => $db_meta['fields'],
					'databaseId'   => $db_id,
					'databaseName' => $db_meta['title'],
					'updated'      => $dates['iso'],
					'ts'           => $dates['ts'],
				),
				$user_id,
				$today
			);
			if ( null !== $task_item ) {
				$items[] = $task_item;
			}
		} else {
			$captured_kind      = sanitize_key( (string) get_post_meta( $page_id, '_wp_mem_captured', true ) );
			$raw_vals           = get_post_meta( $page_id, '_wp_mem_fields', true );
			$raw_vals           = is_array( $raw_vals ) ? $raw_vals : array();
			$is_standalone_task = wp_mem_commands_is_standalone_task( $captured_kind, $raw_vals );
			if ( $is_standalone_task ) {
				$task_item = wp_mem_commands_build_task_followup(
					array(
						'pageId'       => $page_id,
						'title'        => $title,
						'fields'       => $raw_vals,
						'databaseId'   => 0,
						'databaseName' => '',
						'capturedKind' => $captured_kind,
						'updated'      => $dates['iso'],
						'ts'           => $dates['ts'],
					),
					$user_id,
					$today
				);
				if ( null !== $task_item ) {
					$items[] = $task_item;
				}
			}
		}

		// Open editorial notes are strictly editor-only (#64, #86 boundary).
		if ( $can_edit && function_exists( 'wp_mem_sharing_get_editorial_notes' ) ) {
			$notes      = wp_mem_sharing_get_editorial_notes( $page_id );
			$open_notes = array();
			foreach ( $notes as $note ) {
				if ( is_array( $note ) && '' !== (string) ( $note['id'] ?? '' ) && 'resolved' !== (string) ( $note['status'] ?? 'open' ) ) {
					$open_notes[] = $note;
				}
			}
			if ( ! empty( $open_notes ) ) {
				usort(
					$open_notes,
					static function ( mixed $a, mixed $b ): mixed {
						$at = (int) ( $a['updated_at'] ?? $a['created_at'] ?? 0 );
						$bt = (int) ( $b['updated_at'] ?? $b['created_at'] ?? 0 );
						if ( $at !== $bt ) {
							return $bt <=> $at;
						}
						return strcmp( (string) ( $b['id'] ?? '' ), (string) ( $a['id'] ?? '' ) );
					}
				);
				$latest    = $open_notes[0];
				$latest_ts = (int) ( $latest['updated_at'] ?? $latest['created_at'] ?? $dates['ts'] );
				$note_id   = sanitize_text_field( (string) $latest['id'] );
				$items[]   = array(
					'id'           => 'note-' . $page_id . '-' . $note_id,
					'kind'         => 'note',
					'pageId'       => $page_id,
					'title'        => $title,
					'status'       => __( 'Open note', 'wp-mem' ),
					'dueDate'      => '',
					'overdue'      => false,
					'assignedToMe' => false,
					'openCount'    => count( $open_notes ),
					'scope'        => 'note',
					'threadId'     => $note_id,
					'updated'      => $latest_ts > 0 ? gmdate( 'c', $latest_ts ) : $dates['iso'],
					'_priority'    => 3,
					'_ts'          => $latest_ts,
				);
			}
		}

		if ( $db_id <= 0 && ! $is_standalone_task ) {
			$raw_content = function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' )
				? wp_mem_permissions_filter_blocks_for_viewer( (string) $post->post_content )
				: (string) $post->post_content;
			$open_checks = ( false !== strpos( $raw_content, 'wp-mem/checklist' ) && function_exists( 'parse_blocks' ) )
				? wp_mem_commands_count_open_checklist_blocks( parse_blocks( $raw_content ) )
				: 0;

			if ( $open_checks > 0 ) {
				$items[] = array(
					'id'           => 'checklist-' . $page_id,
					'kind'         => 'checklist',
					'pageId'       => $page_id,
					'title'        => $title,
					'status'       => __( 'Open checklist', 'wp-mem' ),
					'dueDate'      => '',
					'overdue'      => false,
					'assignedToMe' => absint( $post->post_author ) === $user_id,
					'openCount'    => $open_checks,
					'updated'      => $dates['iso'],
					'_priority'    => 5,
					'_ts'          => $dates['ts'],
				);
			} elseif ( 'pending' === $post->post_status && $can_edit ) {
				$items[] = array(
					'id'           => 'pending-' . $page_id,
					'kind'         => 'pending',
					'pageId'       => $page_id,
					'title'        => $title,
					'status'       => __( 'Pending review', 'wp-mem' ),
					'dueDate'      => '',
					'overdue'      => false,
					'assignedToMe' => absint( $post->post_author ) === $user_id,
					'openCount'    => 1,
					'updated'      => $dates['iso'],
					'_priority'    => 6,
					'_ts'          => $dates['ts'],
				);
			}
		}
	}

	return wp_mem_commands_sort_and_paginate_follow_ups( $items, $page, $limit );
}

/**
 * Load and filter the current user's site-scoped inbox, rechecking page permissions (#83, #86, #67, #68, #397, #421).
 *
 * @param bool $include_follow_ups Scan documents for open work only in the full Inbox.
 * @param int  $follow_up_page     1-based page number for follow-ups.
 * @param int  $follow_up_per_page Page size for follow-ups (1..25).
 * @return array{items: array<int, array<string, mixed>>, unread: int, visiblePageIds: array<int, int>, followUps: array<int, array<string, mixed>>, followUpCount: int, followUpPagination: array{page: int, perPage: int, total: int, totalPages: int, hasMore: bool}}
 */
function wp_mem_commands_get_permitted_inbox( int $user_id, bool $include_follow_ups = true, int $follow_up_page = 1, int $follow_up_per_page = 12 ): array {
	$per_page   = max( 1, min( 25, absint( $follow_up_per_page ) ?: 12 ) );
	$follow_ups = $include_follow_ups
		? wp_mem_commands_get_follow_ups( $user_id, $per_page, $follow_up_page )
		: array(
			'items'      => array(),
			'count'      => 0,
			'pagination' => array(
				'page'       => 1,
				'perPage'    => $per_page,
				'total'      => 0,
				'totalPages' => 1,
				'hasMore'    => false,
			),
		);
	$raw        = get_user_option( 'wp_mem_inbox', $user_id );
	if ( ! is_array( $raw ) ) {
		return array(
			'items'              => array(),
			'unread'             => 0,
			'visiblePageIds'     => array(),
			'followUps'          => $follow_ups['items'],
			'followUpCount'      => $follow_ups['count'],
			'followUpPagination' => $follow_ups['pagination'],
		);
	}

	if ( function_exists( 'wp_mem_sharing_refresh_legacy_previews' ) ) {
		$raw = wp_mem_sharing_refresh_legacy_previews( $raw, $user_id );
	}

	$items        = array();
	$visible_map  = array();
	$unread_count = 0;

	foreach ( $raw as $index => $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}

		$kind = isset( $entry['kind'] ) ? sanitize_key( (string) $entry['kind'] ) : '';
		if ( 'access_request' === $kind ) {
			$db_id = isset( $entry['pageId'] ) ? absint( $entry['pageId'] ) : 0;
			if ( $db_id > 0 ) {
				$can_manage = function_exists( 'wp_mem_sharing_can' )
					? wp_mem_sharing_can( $db_id, 'share', $user_id )
					: wp_mem_commands_can_create_in_db( $db_id );
				if ( ! $can_manage ) {
					continue;
				}
				$db_post = get_post( $db_id );
				if ( ! ( $db_post instanceof WP_Post ) ) {
					continue;
				}
				$title                 = wp_mem_commands_safe_title( $db_post );
				$visible_map[ $db_id ] = $db_id;
				$route                 = array(
					'view' => 'database',
					'id'   => $db_id,
				);
			} else {
				if ( ! current_user_can( 'manage_options' ) ) {
					continue;
				}
				$title = __( 'Task database access request', 'wp-mem' );
				$route = array(
					'view' => 'databases',
				);
			}

			$item_id = isset( $entry['id'] ) && '' !== (string) $entry['id']
				? sanitize_text_field( (string) $entry['id'] )
				: 'inbox-req-' . $db_id . '-' . $index;

			$is_read = ! empty( $entry['read'] );
			if ( ! $is_read ) {
				$unread_count++;
			}

			$items[] = array(
				'id'      => $item_id,
				'pageId'  => $db_id,
				'title'   => $title,
				'message' => isset( $entry['message'] ) ? sanitize_text_field( (string) $entry['message'] ) : '',
				'read'    => $is_read,
				'created' => isset( $entry['created'] ) ? sanitize_text_field( (string) $entry['created'] ) : '',
				'route'   => $route,
			);
			continue;
		}

		$page_id = isset( $entry['pageId'] ) ? absint( $entry['pageId'] ) : 0;
		if ( $page_id <= 0 || ! wp_mem_permissions_can_read_document( $page_id, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}

		if ( 'verification_expired' === $kind
			&& function_exists( 'wp_mem_wiki_expiry_is_inbox_reminder_active' )
			&& ! wp_mem_wiki_expiry_is_inbox_reminder_active( $entry, $page_id )
		) {
			continue;
		}

		$post = get_post( $page_id );
		if ( ! ( $post instanceof WP_Post ) ) {
			continue;
		}

		$target = wp_mem_commands_resolve_inbox_target( $entry, $page_id, $user_id );
		if ( empty( $target['allowed'] ) ) {
			continue;
		}

		$visible_map[ $page_id ] = $page_id;

		$item_id = isset( $entry['id'] ) && '' !== (string) $entry['id']
			? sanitize_text_field( (string) $entry['id'] )
			: 'inbox-' . $page_id . '-' . $index;

		$is_read = ! empty( $entry['read'] );
		if ( ! $is_read ) {
			$unread_count++;
		}

		$message = isset( $entry['message'] ) ? sanitize_text_field( (string) $entry['message'] ) : '';
		if ( '' !== $message && function_exists( 'wp_mem_sharing_format_content_for_viewer' ) ) {
			$message = wp_mem_sharing_format_content_for_viewer( $message, array(), $user_id );
		}

		$item = array(
			'id'      => $item_id,
			'pageId'  => $page_id,
			'title'   => wp_mem_commands_safe_title( $post ),
			'message' => $message,
			'read'    => $is_read,
			'created' => isset( $entry['created'] ) ? sanitize_text_field( (string) $entry['created'] ) : '',
		);
		if ( '' !== $target['scope'] && '' !== $target['threadId'] ) {
			$item['scope']    = $target['scope'];
			$item['threadId'] = $target['threadId'];
		}

		$items[] = $item;
	}

	return array(
		'items'              => $items,
		'unread'             => $unread_count,
		'visiblePageIds'     => array_values( $visible_map ),
		'followUps'          => $follow_ups['items'],
		'followUpCount'      => $follow_ups['count'],
		'followUpPagination' => $follow_ups['pagination'],
	);
}


function wp_mem_commands_rest_inbox( WP_REST_Request $request ): WP_REST_Response {
	$summary  = (bool) $request->get_param( 'summary' );
	$page     = absint( $request->get_param( 'followUpPage' ) ?: 1 );
	$per_page = absint( $request->get_param( 'followUpPerPage' ) ?: 12 );
	$inbox    = wp_mem_commands_get_permitted_inbox( get_current_user_id(), ! $summary, $page, $per_page );
	return rest_ensure_response( $summary ? array( 'unread' => $inbox['unread'] ) : $inbox );
}


function wp_mem_commands_rest_inbox_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$user_id   = get_current_user_id();
	$mark_all  = (bool) $request->get_param( 'all' );
	$target_id = sanitize_text_field( (string) $request->get_param( 'id' ) );
	$read_flag = $request->has_param( 'read' ) ? (bool) $request->get_param( 'read' ) : true;

	$raw = get_user_option( 'wp_mem_inbox', $user_id );
	if ( ! is_array( $raw ) ) {
		$raw = array();
	}

	$found = false;

	foreach ( $raw as $index => $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}

		$kind = isset( $entry['kind'] ) ? sanitize_key( (string) $entry['kind'] ) : '';
		if ( 'access_request' === $kind ) {
			$db_id      = isset( $entry['pageId'] ) ? absint( $entry['pageId'] ) : 0;
			$can_manage = $db_id > 0
				? ( function_exists( 'wp_mem_sharing_can' )
					? wp_mem_sharing_can( $db_id, 'share', $user_id )
					: wp_mem_commands_can_create_in_db( $db_id ) )
				: current_user_can( 'manage_options' );
			if ( ! $can_manage ) {
				continue;
			}
			$entry_id = isset( $entry['id'] ) && '' !== (string) $entry['id']
				? sanitize_text_field( (string) $entry['id'] )
				: 'inbox-req-' . $db_id . '-' . $index;
			if ( $mark_all || ( '' !== $target_id && $entry_id === $target_id ) ) {
				$raw[ $index ]['read'] = $read_flag;
				$found                 = true;
			}
			continue;
		}

		$page_id = isset( $entry['pageId'] ) ? absint( $entry['pageId'] ) : 0;
		if ( $page_id <= 0 || ! wp_mem_permissions_can_read_document( $page_id, null, WP_Mem_Document_Read_Policy::Document ) ) {
			continue;
		}

		if ( 'verification_expired' === $kind
			&& function_exists( 'wp_mem_wiki_expiry_is_inbox_reminder_active' )
			&& ! wp_mem_wiki_expiry_is_inbox_reminder_active( $entry, $page_id )
		) {
			continue;
		}

		$target = wp_mem_commands_resolve_inbox_target( $entry, $page_id, $user_id );
		if ( empty( $target['allowed'] ) ) {
			continue;
		}

		$entry_id = isset( $entry['id'] ) && '' !== (string) $entry['id']
			? sanitize_text_field( (string) $entry['id'] )
			: 'inbox-' . $page_id . '-' . $index;

		if ( $mark_all || ( '' !== $target_id && $entry_id === $target_id ) ) {
			$raw[ $index ]['read'] = $read_flag;
			$found                 = true;
		}
	}

	if ( ! $mark_all && '' !== $target_id && ! $found ) {
		return new WP_Error(
			'wp_mem_inbox_not_found',
			__( 'Notification not found.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	update_user_option( $user_id, 'wp_mem_inbox', array_values( $raw ), false );

	$page     = max( 1, absint( $request->get_param( 'followUpPage' ) ?: 1 ) );
	$per_page = max( 1, min( 25, absint( $request->get_param( 'followUpPerPage' ) ?: 12 ) ) );

	return rest_ensure_response( wp_mem_commands_get_permitted_inbox( $user_id, true, $page, $per_page ) );
}
