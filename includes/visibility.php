<?php
/** Default first publication to core's Private status for posts and pages. */
defined( 'ABSPATH' ) || exit;

/**
 * An ordinary first Publish is private. A publisher can opt in before
 * publishing or change an existing private item's visibility in WordPress.
 * Leave drafts, pending reviews, auto-saves and other post types alone.
 */
function wp_mem_default_visibility( $data, $postarr ) {
	if ( ! in_array( $data['post_type'], array( 'page', 'post' ), true )
		|| ! in_array( $data['post_status'], array( 'publish', 'future' ), true ) ) {
		return $data;
	}

	$id       = (int) ( $postarr['ID'] ?? 0 );
	$previous = $id ? get_post_status( $id ) : false;
	if ( in_array( $previous, array( 'publish', 'future' ), true ) ) {
		return $data;
	}

	$cap     = get_post_type_object( $data['post_type'] )->cap;
	$allowed = current_user_can( $cap->publish_posts )
		&& ( $id ? current_user_can( 'edit_post', $id ) : current_user_can( $cap->create_posts ) );
	if ( $allowed ) {
		// Changing Private to Published in the native editor is already explicit.
		if ( 'private' === $previous ) {
			return $data;
		}
		$explicit = $id && '1' === get_post_meta( $id, '_wp_mem_explicit_public', true );
		if ( isset( $postarr['wp_mem_public'] ) ) {
			$explicit = true === $postarr['wp_mem_public'];
		} elseif ( $id && isset( $_POST['wp_mem_public_nonce'] ) && is_string( $_POST['wp_mem_public_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_mem_public_nonce'] ) ), 'wp_mem_publish_' . $id ) ) {
			$explicit = isset( $_POST['wp_mem_public'] ) && '1' === $_POST['wp_mem_public'];
		}
		if ( $explicit ) {
			return $data;
		}
	}
	$data['post_status'] = 'private';
	return $data;
}
add_filter( 'wp_insert_post_data', 'wp_mem_default_visibility', 20, 2 );

/** Synchronize after core has written the REST metadata as well as the post. */
function wp_mem_track_visibility( $id, $post, $update, $before ) {
	if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
		return;
	}
	$public = array( 'publish', 'future' );
	if ( in_array( $post->post_status, $public, true ) ) {
		update_post_meta( $id, '_wp_mem_explicit_public', '1' );
	} elseif ( 'private' === $post->post_status || ( 'trash' !== $post->post_status && $before && in_array( $before->post_status, $public, true ) ) ) {
		delete_post_meta( $id, '_wp_mem_explicit_public' );
	}
}
add_action( 'wp_after_insert_post', 'wp_mem_track_visibility', 10, 4 );

/** Only a publisher with edit access can change this choice in the editor. */
function wp_mem_can_choose_visibility( $post_id, $user_id ) {
	$type = get_post_type_object( get_post_type( $post_id ) );
	return $type && user_can( $user_id, $type->cap->publish_posts ) && user_can( $user_id, 'edit_post', $post_id );
}

function wp_mem_register_visibility() {
	foreach ( array( 'page', 'post' ) as $type ) {
		register_post_meta(
			$type,
			'_wp_mem_explicit_public',
			array(
				'type'          => 'boolean',
				'single'        => true,
				'show_in_rest'  => array( 'schema' => array( 'context' => array( 'edit' ) ) ),
				'auth_callback' => static function ( $allowed, $key, $id, $user_id ) {
					return wp_mem_can_choose_visibility( $id, $user_id );
				},
			)
		);
	}
}
add_action( 'init', 'wp_mem_register_visibility' );

/** Core writes REST metadata after the post. Read the new choice before that write. */
function wp_mem_rest_visibility( $prepared, $request ) {
	$meta = $request->get_param( 'meta' );
	if ( ! is_wp_error( $prepared ) && is_array( $meta ) && isset( $meta['_wp_mem_explicit_public'] ) ) {
		$prepared->wp_mem_public = true === $meta['_wp_mem_explicit_public'];
	}
	return $prepared;
}
add_filter( 'rest_pre_insert_page', 'wp_mem_rest_visibility', 10, 2 );
add_filter( 'rest_pre_insert_post', 'wp_mem_rest_visibility', 10, 2 );

function wp_mem_visibility_editor() {
	global $post;
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'post' ), true )
		|| ! wp_mem_can_choose_visibility( $post->ID, get_current_user_id() ) ) {
		return;
	}
	wp_enqueue_script(
		'wp-mem-visibility',
		WP_MEM_URL . 'assets/admin/visibility.js',
		array( 'wp-element', 'wp-plugins', 'wp-components', 'wp-data', 'wp-edit-post', 'wp-i18n' ),
		(string) filemtime( WP_MEM_DIR . 'assets/admin/visibility.js' ),
		true
	);
}
add_action( 'enqueue_block_editor_assets', 'wp_mem_visibility_editor' );

/** Use the standard Publish box when the block editor is disabled. */
function wp_mem_classic_visibility( $post ) {
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'post' ), true )
		|| ! in_array( $post->post_status, array( 'auto-draft', 'draft', 'pending' ), true )
		|| ! wp_mem_can_choose_visibility( $post->ID, get_current_user_id() ) ) {
		return;
	}
	wp_nonce_field( 'wp_mem_publish_' . $post->ID, 'wp_mem_public_nonce', false );
	?>
	<div class="misc-pub-section">
		<label><input type="checkbox" name="wp_mem_public" value="1" <?php checked( get_post_meta( $post->ID, '_wp_mem_explicit_public', true ), '1' ); ?>>
			<?php esc_html_e( 'Make public on first publish', 'wp-mem' ); ?></label>
		<p class="description"><?php esc_html_e( 'Leave unchecked to publish privately.', 'wp-mem' ); ?></p>
	</div>
	<?php
}
add_action( 'post_submitbox_misc_actions', 'wp_mem_classic_visibility' );
