<?php
/**
 * Workspace commands, unified search, quick capture and inbox.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_commands_register_routes' );
}

/**
 * Register REST API routes for workspace commands (#83).
 */
function wp_mem_commands_register_routes() {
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
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'type'   => array(
					'type'              => 'string',
					'default'           => 'all',
					'sanitize_callback' => 'sanitize_key',
				),
				'author' => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'from'   => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'to'     => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'limit'  => array(
					'type'              => 'integer',
					'default'           => 25,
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
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/capture',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_commands_rest_capture',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/inbox',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_commands_rest_inbox',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/inbox/read',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_commands_rest_inbox_read',
			'permission_callback' => 'wp_mem_commands_rest_can_read',
		)
	);
}

/**
 * Base REST permission check: signed-in user with read capability.
 *
 * Per-object capabilities are strictly enforced inside every endpoint callback.
 *
 * @return bool|WP_Error
 */
function wp_mem_commands_rest_can_read() {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to access the workspace.', 'wp-mem' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	return true;
}

/**
 * Check whether the current user may read a workspace database (`wp_mem_db`).
 *
 * @param int|WP_Post $db_or_id Database post or ID.
 * @return bool
 */
function wp_mem_commands_can_read_db( $db_or_id ) {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}

	if ( ! post_type_exists( 'wp_mem_db' ) ) {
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
		if ( ! current_user_can( 'edit_post', $db->ID ) ) {
			return false;
		}
	}

	$can_shared = function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db->ID, 'read' );
	if ( in_array( $db->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return current_user_can( 'edit_post', $db->ID ) || $can_shared;
	}

	return current_user_can( 'read_post', $db->ID ) || $can_shared;
}

/**
 * Check whether the current user may create task records inside a database (`wp_mem_db`).
 *
 * @param int|WP_Post $db_or_id Database post or ID.
 * @return bool
 */
function wp_mem_commands_can_create_in_db( $db_or_id ) {
	if ( ! is_user_logged_in() || ! current_user_can( 'edit_pages' ) ) {
		return false;
	}

	if ( ! post_type_exists( 'wp_mem_db' ) ) {
		return false;
	}

	$db = get_post( $db_or_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type ) {
		return false;
	}

	if ( in_array( $db->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	$can_shared = function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db->ID, 'edit' );
	return current_user_can( 'edit_post', $db->ID ) || $can_shared;
}

/**
 * Check whether the current user may read a workspace page (or record page).
 *
 * Enforces post type, status, password protection, core object capabilities,
 * #86 sharing grants, and parent database visibility for record pages.
 *
 * @param int|WP_Post $post_or_id Page post or ID.
 * @return bool
 */
function wp_mem_commands_can_read_page( $post_or_id ) {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}

	$post = get_post( $post_or_id );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}

	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	if ( '' !== (string) $post->post_password ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) && ( ! function_exists( 'post_password_required' ) || post_password_required( $post ) ) ) {
			return false;
		}
	}

	$can_shared = function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $post->ID, 'read' );

	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		$allowed = current_user_can( 'edit_post', $post->ID ) || $can_shared;
	} elseif ( in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
		$allowed = current_user_can( 'read_post', $post->ID ) || $can_shared;
	} else {
		$allowed = false;
	}

	if ( ! $allowed ) {
		return false;
	}

	$db_id = absint( get_post_meta( $post->ID, '_wp_mem_db', true ) );
	if ( ( 'wp_mem_record' === $post->post_type && $db_id <= 0 ) || ( $db_id > 0 && ! wp_mem_commands_can_read_db( $db_id ) ) ) {
		return false;
	}

	return true;
}

/**
 * Check whether the current user may edit a workspace page.
 *
 * @param int|WP_Post $post_or_id Page post or ID.
 * @return bool
 */
function wp_mem_commands_can_edit_page( $post_or_id ) {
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

/**
 * Return a plain-text display title for a post.
 *
 * @param WP_Post $post Post object.
 * @return string
 */
function wp_mem_commands_safe_title( $post ) {
	$raw = isset( $post->post_title ) ? wp_strip_all_tags( (string) $post->post_title ) : '';
	$raw = trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	return '' !== $raw ? $raw : __( 'Untitled', 'wp-mem' );
}

/**
 * Strip shortcodes, block comments, and HTML to plain normalized text.
 *
 * @param string $html Raw post or comment content.
 * @return string
 */
function wp_mem_commands_plain_text( $html ) {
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

/**
 * Case-insensitive substring check with multibyte fallback.
 *
 * @param string $haystack Text to search.
 * @param string $needle   Query phrase.
 * @return int|false Match offset or false.
 */
function wp_mem_commands_stripos( $haystack, $needle ) {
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
 * @param int|null $length Optional length.
 * @return string
 */
function wp_mem_commands_substr( $text, $start, $length = null ) {
	if ( function_exists( 'mb_substr' ) ) {
		return null === $length ? mb_substr( $text, $start, null, 'UTF-8' ) : mb_substr( $text, $start, $length, 'UTF-8' );
	}
	return null === $length ? substr( $text, $start ) : substr( $text, $start, $length );
}

/**
 * Multibyte-safe string length helper.
 *
 * @param string $text Input text.
 * @return int
 */
function wp_mem_commands_strlen( $text ) {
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
 * @return string
 */
function wp_mem_commands_make_snippet( $text, $query = '', $max_len = 160 ) {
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
function wp_mem_commands_normalize_date( $value ) {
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
 * @return bool
 */
function wp_mem_commands_date_in_range( $date_ymd, $from, $to ) {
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
 * @param int    $user_id  User ID.
 * @param string $fallback Fallback author name.
 * @return string
 */
function wp_mem_commands_author_name( $user_id, $fallback = '' ) {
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
 * @param mixed $raw Raw `_wp_mem_fields` meta value.
 * @return array<string, string>
 */
function wp_mem_commands_sanitize_fields( $raw ) {
	if ( ! is_array( $raw ) ) {
		return array();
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
			$clean[ $field_key ] = implode( ', ', array_filter( $parts, 'strlen' ) );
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
function wp_mem_commands_format_dates( $gmt_datetime, $local_dt ) {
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

/** Iterate beyond the first batch before applying per-page and discussion permissions. */
function wp_mem_commands_search_comments() {
	$offset = 0;
	do {
		$comments = get_comments( array(
			'post_type' => defined( 'WP_MEM_DOCUMENT_TYPES' ) ? WP_MEM_DOCUMENT_TYPES : array( 'page', 'post', 'wp_mem_record' ),
			'status'    => 'approve',
			'number'    => 250,
			'offset'    => $offset,
			'orderby'   => array( 'comment_date_gmt' => 'DESC', 'comment_ID' => 'DESC' ),
		) );
		yield from $comments;
		$offset += count( $comments );
	} while ( count( $comments ) === 250 );
}

/**
 * Unified permission-checked workspace search across pages, posts, comments, and records.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response
 */
function wp_mem_commands_rest_search( WP_REST_Request $request ) {
	$query  = trim( (string) $request->get_param( 'q' ) );
	$type   = (string) $request->get_param( 'type' );
	$author = absint( $request->get_param( 'author' ) );
	$from   = wp_mem_commands_normalize_date( (string) $request->get_param( 'from' ) );
	$to     = wp_mem_commands_normalize_date( (string) $request->get_param( 'to' ) );
	$limit  = absint( $request->get_param( 'limit' ) );

	if ( ! in_array( $type, array( 'all', 'page', 'post', 'comment', 'record' ), true ) ) {
		$type = 'all';
	}
	if ( $limit < 1 ) {
		$limit = 25;
	} elseif ( $limit > 50 ) {
		$limit = 50;
	}

	if ( '' !== $from && '' !== $to && $from > $to ) {
		$swap = $from;
		$from = $to;
		$to   = $swap;
	}

	$results    = array();
	$authors    = array();
	$page_cache = array();
	$db_cache   = array();

	$include_comments = ( 'all' === $type || 'comment' === $type );

	// Scope post-only searches at the query as well as when classifying hits.
	$page_query = wp_mem_workspace_posts(
		array(
			'post_type'              => 'post' === $type ? 'post' : WP_MEM_DOCUMENT_TYPES,
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'suppress_filters'       => false,
			'orderby'                => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		)
	);

	foreach ( $page_query as $post ) {
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_commands_can_read_page( $post ) ) {
			continue;
		}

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
		$plain_body = wp_mem_commands_plain_text( $raw_body );

		if ( $is_record ) {
			if ( ! isset( $db_cache[ $db_id ] ) ) {
				$db_post            = get_post( $db_id );
				$db_cache[ $db_id ] = ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : __( 'Database', 'wp-mem' );
			}
			$db_title = $db_cache[ $db_id ];
			$fields   = wp_mem_commands_sanitize_fields( get_post_meta( $post->ID, '_wp_mem_fields', true ) );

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
				if ( $parent_post instanceof WP_Post && 'page' === $parent_post->post_type && wp_mem_commands_can_read_page( $parent_post ) ) {
					$parent_context = wp_mem_commands_safe_title( $parent_post );
				}
			}

			$results[] = array(
				'id'        => $kind . ':' . $post->ID,
				'objectId'  => (int) $post->ID,
				'pageId'    => (int) $post->ID,
				'type'      => $kind,
				'title'     => $title,
				'snippet'   => wp_mem_commands_make_snippet( $plain_body, $query ),
				'authorId'  => $author_id,
				'author'    => $author_name,
				'updatedAt' => $dates['iso'],
				'date'      => $dates['ymd'],
				'status'    => $post->post_status,
				'context'   => $parent_context,
				'route'     => array(
					'view' => 'read',
					'id'   => (int) $post->ID,
				),
				'_ts'       => $dates['ts'],
			);
		}
	}

	// Search approved comments on readable pages (never leaking private editorial notes or restricted pages).
	if ( $include_comments && ( '' !== $query || 'comment' === $type || $author > 0 || '' !== $from || '' !== $to ) ) {
		foreach ( wp_mem_commands_search_comments() as $comment ) {
			if ( ! ( $comment instanceof WP_Comment ) ) {
				continue;
			}

			$post_id = absint( $comment->comment_post_ID );
			$post    = isset( $page_cache[ $post_id ] ) ? $page_cache[ $post_id ] : get_post( $post_id );
			if ( ! ( $post instanceof WP_Post ) || ! wp_mem_commands_can_read_page( $post ) ) {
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
		static function ( $a, $b ) {
			if ( $a['_ts'] !== $b['_ts'] ) {
				return $b['_ts'] <=> $a['_ts'];
			}
			return $b['objectId'] <=> $a['objectId'];
		}
	);

	$total   = count( $results );
	$trimmed = array_slice( $results, 0, $limit );
	foreach ( $trimmed as &$item ) {
		unset( $item['_ts'] );
	}
	unset( $item );

	$author_list = array_values( $authors );
	usort(
		$author_list,
		static function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		}
	);

	return rest_ensure_response(
		array(
			'query'   => $query,
			'filters' => array(
				'type'   => $type,
				'author' => $author,
				'from'   => $from,
				'to'     => $to,
			),
			'total'   => $total,
			'results' => $trimmed,
			'authors' => $author_list,
		)
	);
}

/**
 * List permitted destinations for Quick Capture (#33, #83).
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response
 */
function wp_mem_commands_rest_capture_destinations( WP_REST_Request $request ) {
	unset( $request );

	$can_create = current_user_can( 'edit_pages' );
	$databases  = array();

	if ( $can_create && post_type_exists( 'wp_mem_db' ) ) {
		$db_query = wp_mem_workspace_posts(
			array(
				'post_type'              => 'wp_mem_db',
				'post_status'            => array( 'publish', 'private', 'draft' ),
				'suppress_filters'       => false,
				'orderby'                => array( 'title' => 'ASC', 'ID' => 'ASC' ),
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		foreach ( $db_query as $db ) {
			if ( $db instanceof WP_Post && wp_mem_commands_can_create_in_db( $db ) ) {
				$databases[] = array(
					'id'    => (int) $db->ID,
					'title' => wp_mem_commands_safe_title( $db ),
				);
			}
		}
	}

	return rest_ensure_response(
		array(
			'canCreate' => $can_create,
			'databases' => $databases,
		)
	);
}

/**
 * Convert plain text into clean, escaped WordPress paragraph blocks.
 *
 * @param string $text Plain text input.
 * @return string Gutenberg block HTML.
 */
function wp_mem_commands_text_to_blocks( $text ) {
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

/**
 * Create a quick-captured note or project task with strict object permission checks (#33, #83).
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_commands_rest_capture( WP_REST_Request $request ) {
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
	$due_date          = wp_mem_commands_normalize_date( (string) $request->get_param( 'dueDate' ) );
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

	$user_id       = get_current_user_id();
	$transient_key = '' !== $client_request_id ? 'wp_mem_cap_' . $user_id . '_' . md5( $client_request_id ) : '';

	// Guard against duplicate submissions via short-lived idempotency token.
	if ( '' !== $transient_key ) {
		$existing_id = absint( get_transient( $transient_key ) );
		if ( $existing_id > 0 ) {
			$existing = get_post( $existing_id );
			if ( $existing instanceof WP_Post && wp_mem_commands_can_read_page( $existing ) ) {
				$existing_db     = absint( get_post_meta( $existing->ID, '_wp_mem_db', true ) );
				$existing_fields = wp_mem_commands_sanitize_fields( get_post_meta( $existing->ID, '_wp_mem_fields', true ) );
				$payload         = array(
					'id'         => (int) $existing->ID,
					'kind'       => $kind,
					'title'      => wp_mem_commands_safe_title( $existing ),
					'databaseId' => $existing_db,
					'fields'     => $existing_fields,
					'duplicate'  => true,
					'route'      => array(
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

	// Keep captured notes and private-db records off the public site frontend.
	$post_status = 'draft';
	if ( 'task' === $kind && $database_id > 0 && current_user_can( 'publish_pages' ) ) {
		$post_status = 'private';
	}

	$post_id = wp_insert_post(
		array(
			'post_type'    => 'task' === $kind && $database_id > 0 ? 'wp_mem_record' : 'page',
			'post_status'  => $post_status,
			'post_title'   => $raw_title,
			'post_content' => wp_mem_commands_text_to_blocks( $raw_text ),
			'post_author'  => $user_id,
			'post_parent'  => $parent_id,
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
		if ( $database_id > 0 ) {
			update_post_meta( $post_id, '_wp_mem_db', $database_id );
		}
		update_post_meta( $post_id, '_wp_mem_fields', $fields );
	}

	if ( '' !== $transient_key ) {
		set_transient( $transient_key, $post_id, 5 * MINUTE_IN_SECONDS );
	}

	$response_data = array(
		'id'         => $post_id,
		'kind'       => $kind,
		'title'      => $raw_title,
		'databaseId' => $database_id,
		'database'   => ( $db_post instanceof WP_Post ) ? wp_mem_commands_safe_title( $db_post ) : '',
		'fields'     => $fields,
		'route'      => array(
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
function wp_mem_commands_parse_inbox_target( array $entry ) {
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
 * @param int                  $user_id WordPress user ID.
 * @return array{allowed: bool, scope: string, threadId: string}
 */
function wp_mem_commands_resolve_inbox_target( array $entry, $page_id, $user_id ) {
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
 * Load and filter the current user's site-scoped inbox, rechecking page permissions (#83, #86, #67).
 *
 * @param int $user_id WordPress user ID.
 * @return array{items: array<int, array<string, mixed>>, unread: int, visiblePageIds: array<int, int>}
 */
function wp_mem_commands_get_permitted_inbox( $user_id ) {
	$raw = get_user_option( 'wp_mem_inbox', $user_id );
	if ( ! is_array( $raw ) ) {
		return array(
			'items'          => array(),
			'unread'         => 0,
			'visiblePageIds' => array(),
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

		$page_id = isset( $entry['pageId'] ) ? absint( $entry['pageId'] ) : 0;
		if ( $page_id <= 0 || ! wp_mem_commands_can_read_page( $page_id ) ) {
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
		'items'          => $items,
		'unread'         => $unread_count,
		'visiblePageIds' => array_values( $visible_map ),
	);
}

/**
 * Return permitted inbox updates for the signed-in user (#83).
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response
 */
function wp_mem_commands_rest_inbox( WP_REST_Request $request ) {
	unset( $request );
	return rest_ensure_response( wp_mem_commands_get_permitted_inbox( get_current_user_id() ) );
}

/**
 * Mark one or all permitted inbox notifications as read (or unread) (#83).
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_commands_rest_inbox_read( WP_REST_Request $request ) {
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

		$page_id = isset( $entry['pageId'] ) ? absint( $entry['pageId'] ) : 0;
		if ( $page_id <= 0 || ! wp_mem_commands_can_read_page( $page_id ) ) {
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

	return rest_ensure_response( wp_mem_commands_get_permitted_inbox( $user_id ) );
}
