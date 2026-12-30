<?php
/**
 * A page has a single owner, the author credited by WordPress.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

function wp_mem_page_owner_unchecked( WP_Post $post ): array {
	$id   = (int) $post->post_author;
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

function wp_mem_page_owner_for_document( WP_Post $post ): array {
	if ( ! wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginLockedPassword ) ) {
		return array(
			'ownerId'   => 0,
			'ownerName' => null,
		);
	}
	return wp_mem_page_owner_unchecked( $post );
}

function wp_mem_page_owner_for_wiki( WP_Post $post, int $user_id = 0 ): array {
	if ( ! WP_Mem_Feature_38_Wiki::can_read_page( $post, $user_id ) ) {
		return array(
			'ownerId'   => 0,
			'ownerName' => null,
		);
	}
	return wp_mem_page_owner_unchecked( $post );
}


function wp_mem_can_assign_page_author( WP_Post $post ): bool {
	return 'page' === $post->post_type && ! wp_mem_tree_is_record( $post->ID )
		&& current_user_can( 'edit_post', $post->ID ) && current_user_can( 'edit_others_pages' );
}


function wp_mem_validate_page_author( ?WP_Post $post, int $target ): bool|WP_Error {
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

function wp_mem_check_rest_page_author( mixed $prepared ): mixed {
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
