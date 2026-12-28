<?php
/** Audience choices for ordinary WordPress posts and pages. */
defined( 'ABSPATH' ) || exit;

const WP_MEM_DOCUMENT_VISIBILITIES = array( 'private', 'internal', 'public' );

/** A saved choice on a draft or scheduled page is for publication, never a read grant. */
function wp_mem_document_visibility( $post ) {
	if ( 'publish' === $post->post_status ) {
		return 'public';
	}
	$audience = get_post_meta( $post->ID, '_wp_mem_audience', true );
	if ( 'internal' === $audience ) {
		return 'internal';
	}
	if ( 'private' === $post->post_status || 'private' === $audience ) {
		return 'private';
	}
	return 'public' === $audience || '1' === get_post_meta( $post->ID, '_wp_mem_explicit_public', true )
		? 'public' : 'private';
}

function wp_mem_is_internal_document( $post ) {
	return $post instanceof WP_Post && 'private' === $post->post_status
		&& in_array( $post->post_type, array( 'page', 'post' ), true )
		&& 'internal' === get_post_meta( $post->ID, '_wp_mem_audience', true )
		&& ! wp_mem_permissions_record_db_id( $post );
}

/**
 * Grant read access to this document only. Core still checks the site's read
 * capability. The page-only guest restriction runs afterwards at priority 20.
 */
function wp_mem_internal_read_caps( $caps, $cap, $user_id, $args ) {
	if ( ! in_array( $cap, array( 'read_post', 'read_page' ), true ) || empty( $args[0] ) || ! $user_id
		|| ( array( 'read_private_pages' ) !== $caps && array( 'read_private_posts' ) !== $caps ) ) {
		return $caps;
	}
	$post = get_post( $args[0] );
	if ( wp_mem_is_internal_document( $post ) && '' === $post->post_password
		&& is_user_member_of_blog( $user_id ) && ! wp_mem_guest_is_scoped_guest( $user_id ) ) {
		return array( 'read' );
	}
	return $caps;
}
add_filter( 'map_meta_cap', 'wp_mem_internal_read_caps', 10, 4 );

/**
 * Apply the audience to a publisher's write. Keep draft, pending and future
 * independent of the choice. Never store an Internal publication as public.
 * Core saves meta_input before dispatching its status transitions and scheduling.
 */
function wp_mem_apply_document_visibility( array $args, $audience ) {
	$status = $args['post_status'] ?? ( ! empty( $args['ID'] ) ? get_post_status( $args['ID'] ) : 'draft' );
	// Only an explicit Public choice can lift an existing private status.
	if ( 'private' === $status && 'public' === $audience ) {
		$args['post_status'] = 'publish';
	}
	$args['meta_input']['_wp_mem_audience'] = $audience;
	$args['wp_mem_public']                  = 'public' === $audience;
	return $args;
}

/**
 * An ordinary first Publish is private. A publisher can opt in before
 * publishing or change an existing private item's visibility in WordPress.
 * Core owns drafts, pending reviews, auto-saves and the future status.
 */
function wp_mem_default_visibility( $data, $postarr ) {
	if ( ! in_array( $data['post_type'], array( 'page', 'post' ), true )
		|| ! in_array( $data['post_status'], array( 'publish', 'private' ), true ) ) {
		return $data;
	}

	$id       = (int) ( $postarr['ID'] ?? 0 );
	$previous = $id ? get_post_status( $id ) : false;
	$classic  = wp_mem_classic_audience( $id );
	if ( 'private' === $data['post_status'] ) {
		// Classic Editor submits the existing native Private radio even if
		// the publisher changed only the new audience selector.
		if ( 'private' === $previous && 'public' === $classic ) {
			$data['post_status'] = 'publish';
		}
		return $data;
	}
	$choice   = $postarr['meta_input']['_wp_mem_audience'] ?? $classic;
	$stored   = $id ? get_post_meta( $id, '_wp_mem_audience', true ) : '';
	$audience = $choice ?? $stored;
	if ( in_array( $audience, array( 'internal', 'private' ), true ) ) {
		$data['post_status'] = 'private';
		return $data;
	}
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
		$explicit = 'public' === $audience || ( $id && '1' === get_post_meta( $id, '_wp_mem_explicit_public', true ) );
		if ( isset( $postarr['wp_mem_public'] ) ) {
			$explicit = true === $postarr['wp_mem_public'];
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
	$scheduled = 'future' === $post->post_status;
	if ( 'publish' === $post->post_status || ( $scheduled && ! wp_mem_restricted_schedule( $post ) ) ) {
		update_post_meta( $id, '_wp_mem_explicit_public', '1' );
		delete_post_meta( $id, '_wp_mem_audience' );
	} elseif ( 'private' === $post->post_status || $scheduled ) {
		delete_post_meta( $id, '_wp_mem_explicit_public' );
		if ( ! $scheduled && 'internal' !== get_post_meta( $id, '_wp_mem_audience', true ) ) {
			delete_post_meta( $id, '_wp_mem_audience' );
		}
	} elseif ( 'trash' !== $post->post_status && $before && in_array( $before->post_status, array( 'publish', 'future', 'private' ), true ) ) {
		delete_post_meta( $id, '_wp_mem_explicit_public' );
		delete_post_meta( $id, '_wp_mem_audience' );
	}
}
add_action( 'wp_after_insert_post', 'wp_mem_track_visibility', 10, 4 );

function wp_mem_restricted_schedule( $post ) {
	return $post instanceof WP_Post && 'future' === $post->post_status
		&& in_array( $post->post_type, array( 'page', 'post' ), true )
		&& 'public' !== wp_mem_document_visibility( $post );
}

/**
 * Keep WordPress's future status, date, and WP-Cron timing. Its default
 * callback writes publish directly, bypassing wp_insert_post_data. Route
 * restricted events to a private transition. If the plugin is disabled the
 * event has no callback, so it cannot make the content public.
 */
function wp_mem_schedule_visibility( $event ) {
	if ( $event && 'publish_future_post' === $event->hook && isset( $event->args[0] )
		&& wp_mem_restricted_schedule( get_post( $event->args[0] ) ) ) {
		$event->hook = 'wp_mem_publish_restricted';
	}
	return $event;
}
add_filter( 'schedule_event', 'wp_mem_schedule_visibility' );

function wp_mem_prepare_visibility_transition( $new, $old, $post ) {
	if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
		return;
	}
	// Classic Editor submits a nonce-bound form rather than REST metadata.
	$choice = wp_mem_classic_audience( $post->ID );
	if ( ! $choice && 'future' === $new && 'private' === wp_mem_document_visibility( $post ) ) {
		// Even a date set via Quick Edit must survive reactivation as a
		// deliberately restricted schedule, distinct from legacy content.
		$choice = 'private';
	}
	if ( $choice ) {
		update_post_meta( $post->ID, '_wp_mem_audience', $choice );
	}
	if ( 'future' === $old ) {
		wp_clear_scheduled_hook( 'wp_mem_publish_restricted', array( $post->ID ) );
	}
}
add_action( 'transition_post_status', 'wp_mem_prepare_visibility_transition', 10, 3 );

function wp_mem_publish_restricted( $id ) {
	global $wpdb;
	$before = get_post( $id );
	if ( ! wp_mem_restricted_schedule( $before ) || strtotime( $before->post_date_gmt . ' GMT' ) > time() ) {
		return;
	}

	// Match wp_publish_post(): change only status, then run core's hooks.
	// wp_update_post() would filter the approved HTML as the anonymous cron user.
	// A cancelled or rescheduled post must not be changed by an old callback.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare-and-swap publish of a due restricted post; wp_update_post() would refilter HTML as the cron user.
	$changed = $wpdb->update(
		$wpdb->posts,
		array( 'post_status' => 'private' ),
		array( 'ID' => $before->ID, 'post_status' => 'future', 'post_date_gmt' => $before->post_date_gmt )
	);
	if ( ! $changed ) {
		return;
	}
	clean_post_cache( $before->ID );
	$post = get_post( $before->ID );
	wp_transition_post_status( 'private', 'future', $post );
	do_action( "edit_post_{$post->post_type}", $post->ID, $post );
	do_action( 'edit_post', $post->ID, $post );
	do_action( "save_post_{$post->post_type}", $post->ID, $post, true );
	do_action( 'save_post', $post->ID, $post, true );
	do_action( 'wp_insert_post', $post->ID, $post, true );
	wp_after_insert_post( $post, true, $before );
}
add_action( 'wp_mem_publish_restricted', 'wp_mem_publish_restricted' );
// A worker may already have loaded the public event when the audience changed.
// Transition first so core's subsequent check finds the post no longer scheduled.
add_action( 'publish_future_post', 'wp_mem_publish_restricted', 1 );

/** Only a publisher with edit access can change this choice in the editor. */
function wp_mem_can_choose_visibility( $post_id, $user_id ) {
	$type = get_post_type_object( get_post_type( $post_id ) );
	return $type && in_array( $type->name, array( 'page', 'post' ), true ) && ! wp_mem_permissions_record_db_id( $post_id )
		&& user_can( $user_id, $type->cap->publish_posts ) && user_can( $user_id, 'edit_post', $post_id );
}

function wp_mem_register_visibility() {
	foreach ( array( 'page', 'post' ) as $type ) {
		register_post_meta(
			$type,
			'_wp_mem_audience',
			array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => array( 'schema' => array( 'context' => array( 'edit' ), 'enum' => array_merge( array( '' ), WP_MEM_DOCUMENT_VISIBILITIES ) ) ),
				'auth_callback' => static function ( $allowed, $key, $id, $user_id ) {
					return wp_mem_can_choose_visibility( $id, $user_id );
				},
			)
		);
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
	if ( is_wp_error( $prepared ) ) {
		return $prepared;
	}
	$id     = (int) ( $prepared->ID ?? 0 );
	$meta   = (array) $request->get_param( 'meta' );
	$choice = $meta['_wp_mem_audience'] ?? '';
	$status = $prepared->post_status ?? '';
	// Core validates individual meta fields after saving the post. Reject bad
	// choices here, before a status change or any other side effect.
	if ( array_key_exists( '_wp_mem_audience', $meta ) && ! in_array( $choice, WP_MEM_DOCUMENT_VISIBILITIES, true ) ) {
		// Gutenberg can include the registered empty default for an unset field.
		if ( '' !== $meta['_wp_mem_audience'] || ( $id && get_post_meta( $id, '_wp_mem_audience', true ) ) ) {
			return new WP_Error( 'wp_mem_invalid_visibility', __( 'Choose Private, Internal or Public.', 'wp-mem' ), array( 'status' => 400 ) );
		}
	}
	// Carry older clients' explicit opt-in into the transition before core
	// registers a scheduled event. A legacy boolean cannot widen Internal.
	if ( '' === $choice && true === ( $meta['_wp_mem_explicit_public'] ?? false )
		&& in_array( $status, array( 'publish', 'future' ), true )
		&& ( ! $id || 'internal' !== get_post_meta( $id, '_wp_mem_audience', true ) ) ) {
		$choice = 'public';
	}
	if ( '' !== $choice ) {
		$type = get_post_type_object( $prepared->post_type );
		if ( ! $type || ! current_user_can( $type->cap->publish_posts ) || ( $id && ! wp_mem_can_choose_visibility( $id, get_current_user_id() ) ) ) {
			return new WP_Error( 'wp_mem_visibility_forbidden', __( 'You cannot change visibility.', 'wp-mem' ), array( 'status' => 403 ) );
		}
		if ( 'private' === $status && 'public' === $choice ) {
			return new WP_Error( 'wp_mem_invalid_visibility', __( 'A private document cannot also be public.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		return (object) wp_mem_apply_document_visibility( (array) $prepared, $choice );
	}
	if ( isset( $meta['_wp_mem_explicit_public'] ) ) {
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

function wp_mem_classic_audience( $id ) {
	if ( ! $id || ! isset( $_POST['wp_mem_public_nonce'] ) || ! is_string( $_POST['wp_mem_public_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_mem_public_nonce'] ) ), 'wp_mem_publish_' . $id )
		|| ! wp_mem_can_choose_visibility( $id, get_current_user_id() ) ) {
		return null;
	}
	// Also accept the checkbox from Classic Editor tabs opened before the upgrade.
	if ( isset( $_POST['wp_mem_visibility'] ) ) {
		$choice = sanitize_key( wp_unslash( $_POST['wp_mem_visibility'] ) );
	} else {
		$public_flag = isset( $_POST['wp_mem_public'] ) ? sanitize_text_field( wp_unslash( $_POST['wp_mem_public'] ) ) : '';
		$choice      = '1' === $public_flag ? 'public' : 'private';
	}
	return in_array( $choice, WP_MEM_DOCUMENT_VISIBILITIES, true ) ? $choice : 'private';
}

/** Use the standard Publish box when the block editor is disabled. */
function wp_mem_classic_visibility( $post ) {
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'post' ), true )
		|| '' !== $post->post_password
		|| ! wp_mem_can_choose_visibility( $post->ID, get_current_user_id() ) ) {
		return;
	}
	wp_nonce_field( 'wp_mem_publish_' . $post->ID, 'wp_mem_public_nonce', false );
	?>
	<div class="misc-pub-section">
		<label for="wp-mem-visibility"><?php esc_html_e( 'Visibility at publication', 'wp-mem' ); ?></label>
		<select id="wp-mem-visibility" name="wp_mem_visibility">
			<?php foreach ( array( 'private' => __( 'Private', 'wp-mem' ), 'internal' => __( 'Internal', 'wp-mem' ), 'public' => __( 'Public', 'wp-mem' ) ) as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( wp_mem_document_visibility( $post ), $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description"><?php esc_html_e( 'Internal includes all site members. Page-only guests still need an invitation.', 'wp-mem' ); ?></p>
	</div>
	<?php
}
add_action( 'post_submitbox_misc_actions', 'wp_mem_classic_visibility' );
