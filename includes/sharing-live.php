<?php
/** Shared text sessions for saved pages. Rich blocks stay in the native editor. */
defined( 'ABSPATH' ) || exit;

/**
 * Extract only unformatted paragraphs and headings. Never replace a block's
 * attributes, links, inner blocks or HTML wrapper with client-provided markup.
 */
function wp_mem_live_text_blocks( &$blocks, $changes = array() ) {
	$rows = array();
	foreach ( $blocks as $index => &$block ) {
		if ( ! in_array( $block['blockName'], array( 'core/paragraph', 'core/heading' ), true ) || $block['innerBlocks'] ) {
			continue;
		}
		if ( ! preg_match( '~^(\s*<(p|h[1-6])(?:\s[^>]*)?>)([^<]*)(</\2>\s*)$~isD', $block['innerHTML'], $parts ) ) {
			continue;
		}
		$id = (string) ( $block['attrs']['wpMemBlockId'] ?? "position-$index" );
		if ( isset( $changes[ $id ] ) ) {
			// Encode shortcode delimiters as literal text too.
			$text = htmlspecialchars( $changes[ $id ], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			$parts[3] = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $text );
			$block['innerHTML'] = $parts[1] . $parts[3] . $parts[4];
			$block['innerContent'] = array( $block['innerHTML'] );
			unset( $changes[ $id ] );
		}
		$rows[] = array(
			'id'    => $id,
			'index' => $index,
			'kind'  => $parts[2],
			'text'  => html_entity_decode( $parts[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
		);
	}
	unset( $block );
	if ( $changes ) {
		return new WP_Error( 'wp_mem_stale_blocks', __( 'A block has moved or changed formatting.', 'wp-mem' ), array( 'status' => 409 ) );
	}
	return $rows;
}

function wp_mem_live_snapshot( $post, $accepted = false ) {
	$blocks = parse_blocks( $post->post_content );
	return rest_ensure_response( array(
		'version'      => hash( 'sha256', $post->post_content ),
		'blocks'       => wp_mem_live_text_blocks( $blocks ),
		'participants' => wp_mem_sharing_get_active_presence( $post->ID ),
		'accepted'     => $accepted,
	) );
}

function wp_mem_live_session( $request ) {
	$id = absint( $request['id'] );
	if ( ! wp_mem_sharing_can( $id, 'edit' ) ) {
		return wp_mem_sharing_forbidden();
	}
	if ( 'GET' === $request->get_method() ) {
		return wp_mem_live_snapshot( get_post( $id ) );
	}

	$changes = $request->get_param( 'changes' );
	$key = $request->get_param( 'operation' );
	if ( ! is_string( $key ) || ! preg_match( '/^[a-zA-Z0-9_-]{12,100}$/D', $key ) || ! is_array( $changes ) || ! $changes ) {
		return new WP_Error( 'wp_mem_invalid_edit', __( 'Expected a named set of text changes.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	foreach ( $changes as $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > 100000 ) {
			return new WP_Error( 'wp_mem_invalid_text', __( 'Invalid text block.', 'wp-mem' ), array( 'status' => 400 ) );
		}
	}
	// Only one live writer may compare and save a given page at a time.
	$lock = 'wp_mem_live_lock_' . $id;
	$now = time();
	if ( (int) get_option( $lock, $now ) < $now - 60 ) {
		delete_option( $lock );
	}
	if ( ! add_option( $lock, $now, '', false ) ) {
		return new WP_Error( 'wp_mem_busy', __( 'Another edit is saving. Retry shortly.', 'wp-mem' ), array( 'status' => 503 ) );
	}
	try {
		clean_post_cache( $id );
		if ( ! wp_mem_sharing_can( $id, 'edit' ) ) {
			return wp_mem_sharing_forbidden();
		}
		$post = get_post( $id );
		$ack = get_current_user_id() . ':' . $key;
		$seen = (array) get_post_meta( $id, '_wp_mem_live_acks', true );
		if ( in_array( $ack, $seen, true ) ) {
			return wp_mem_live_snapshot( $post, true );
		}
		if ( hash( 'sha256', $post->post_content ) !== $request->get_param( 'version' ) ) {
			return wp_mem_live_snapshot( $post );
		}
		$blocks = parse_blocks( $post->post_content );
		$next = wp_mem_live_text_blocks( $blocks, $changes );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		$saved = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => serialize_blocks( $blocks ) ) ), true );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$seen[] = $ack;
		update_post_meta( $id, '_wp_mem_live_acks', array_slice( $seen, -100 ) );
		update_post_meta( $id, '_edit_last', get_current_user_id() );
		return wp_mem_live_snapshot( get_post( $id ), true );
	} finally {
		delete_option( $lock );
	}
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'wp-mem/v1', '/sharing/pages/(?P<id>\d+)/live', array(
		'methods'             => array( 'GET', 'POST' ),
		'callback'            => 'wp_mem_live_session',
		'permission_callback' => 'wp_mem_sharing_perm_logged_in',
	) );
} );
