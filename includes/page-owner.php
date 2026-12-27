<?php
/**
 * A page has a single owner, the author credited by WordPress (#494).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/** Resolve only after checking page access. Never repair on read or infer ownership from a review. */
function wp_mem_page_owner( $post ) {
	$id   = (int) ( $post->post_author ?? 0 );
	$user = $id > 0 ? get_userdata( $id ) : false;
	// On multisite, a network super admin may own a page without a local role.
	if ( ! ( $user instanceof WP_User )
		|| ( function_exists( 'is_user_member_of_blog' )
			&& ! is_user_member_of_blog( $id )
			&& ! wp_mem_roles_is_network_super_admin( $id ) ) ) {
		return array( 'ownerId' => 0, 'ownerName' => null );
	}
	$name = trim( wp_strip_all_tags( (string) $user->display_name ) );
	return array(
		'ownerId'   => $id,
		'ownerName' => '' !== $name ? $name : wp_strip_all_tags( (string) $user->user_login ),
	);
}

/** Page-scoped editing and ownership of one's own draft do not grant the Author control. */
function wp_mem_can_assign_page_author( $post ) {
	return 'page' === $post->post_type && ! wp_mem_tree_is_record( $post->ID )
		&& current_user_can( 'edit_post', $post->ID ) && current_user_can( 'edit_others_pages' );
}

/** Validate a new page credit or a reassignment. Existing credits survive changes in role. */
function wp_mem_validate_page_author( $post, $target ) {
	$can_assign = $post ? wp_mem_can_assign_page_author( $post ) : current_user_can( 'edit_others_pages' );
	if ( ! $can_assign ) {
		return new WP_Error( 'wp_mem_author_forbidden', __( 'You cannot reassign this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}
	if ( $target <= 0 || ! wp_mem_ownership_is_site_member( $target )
		|| ! user_can( $target, 'edit_pages' ) || wp_mem_guest_is_scoped_guest( $target ) ) {
		return new WP_Error( 'wp_mem_invalid_author', __( 'Choose a site member who can edit pages.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	return true;
}

/** Apply the same target check to a credit submitted through the WordPress editor. */
function wp_mem_check_rest_page_author( $prepared ) {
	if ( is_wp_error( $prepared ) || ! isset( $prepared->post_author ) ) {
		return $prepared;
	}
	$post    = ! empty( $prepared->ID ) ? get_post( $prepared->ID ) : null;
	$target  = (int) $prepared->post_author;
	$current = $post ? (int) $post->post_author : get_current_user_id();
	if ( $target === $current || ( $post && wp_mem_tree_is_record( $post->ID ) ) ) {
		return $prepared;
	}
	$allowed = wp_mem_validate_page_author( $post, $target );
	return is_wp_error( $allowed ) ? $allowed : $prepared;
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'rest_pre_insert_page', 'wp_mem_check_rest_page_author', 20 );
}
