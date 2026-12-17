<?php
/** Disposable WordPress Playground tests for first publication and access. */
defined( 'ABSPATH' ) || exit;

function wp_mem_privacy_assert( $ok, $why ) {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
}

function wp_mem_privacy_request( $route, $data = null, $expected = 200 ) {
	$request = new WP_REST_Request( null === $data ? 'GET' : 'POST', '/wp/v2/' . $route );
	if ( null !== $data ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
	}
	$response = rest_do_request( $request );
	$body     = $response->get_data();
	wp_mem_privacy_assert( $expected === $response->get_status(), "$route returned " . $response->get_status() . ' ' . ( $body['code'] ?? '' ) );
	return $body;
}

function wp_mem_verify_privacy() {
	$admin      = get_user_by( 'id', 1 );
	$subscriber = wp_insert_user( array( 'user_login' => 'reader', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$editor     = wp_insert_user( array( 'user_login' => 'publisher', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
	wp_mem_privacy_assert( $admin && ! is_wp_error( $subscriber ) && ! is_wp_error( $editor ), 'Unable to set up native roles.' );

	$key = '_wp_mem_explicit_public';
	foreach ( array( 'post', 'page' ) as $type ) {
		$route = $type . 's';
		wp_set_current_user( $admin->ID );
		$private = wp_mem_privacy_request( $route, array( 'title' => 'Confidential kiwi', 'status' => 'publish' ), 201 );
		$id = $private['id'];
		wp_mem_privacy_assert( 'private' === $private['status'] && 'private' === get_post_status( $id ), "$type was public on first publish." );
		wp_mem_privacy_assert( current_user_can( 'read_post', $id ), "Creator cannot read own private $type." );
		$public = wp_mem_privacy_request(
			$route,
			array( 'title' => 'Open orange', 'status' => 'publish', 'meta' => array( $key => true ) ),
			201
		);
		$open = $public['id'];
		wp_mem_privacy_assert( 'publish' === $public['status'] && '1' === get_post_meta( $open, $key, true ), "Explicit $type publication lost." );

		wp_set_current_user( $subscriber );
		wp_mem_privacy_assert( ! current_user_can( 'read_post', $id ), "Subscriber can read another user's private $type." );
		wp_mem_privacy_request( "$route/$id", null, 403 );
		wp_mem_privacy_request( "$route/$id", array( 'status' => 'publish', 'meta' => array( $key => true ) ), 403 );
		wp_set_current_user( $editor );
		wp_mem_privacy_assert( current_user_can( 'read_post', $id ), "Native editor cannot read private $type." );
		wp_mem_privacy_request( "$route/$id" );

		wp_set_current_user( 0 );
		wp_mem_privacy_request( "$route/$id", null, 401 );
		$visible = wp_mem_privacy_request( "$route/$open" );
		wp_mem_privacy_assert( ! isset( $visible['meta'][ $key ] ), 'A public REST response contained an editor-only choice.' );
		$search = new WP_Query( array( 's' => 'kiwi', 'post_type' => $type, 'fields' => 'ids' ) );
		wp_mem_privacy_assert( ! in_array( $id, $search->posts, true ), "Guest search found a private $type." );

		wp_set_current_user( $admin->ID );
		// The visibility menu on an existing Private item is itself an explicit choice.
		$changed = wp_mem_privacy_request( "$route/$id", array( 'status' => 'publish', 'meta' => array( $key => false ) ) );
		wp_mem_privacy_assert( 'publish' === $changed['status'] && '1' === get_post_meta( $id, $key, true ), "Native $type visibility change failed." );
		wp_mem_privacy_request( "$route/$id", array( 'status' => 'private', 'meta' => array( $key => true ) ) );
		wp_mem_privacy_assert( ! get_post_meta( $id, $key, true ), 'Private content retained a public override.' );
		wp_mem_privacy_request( "$route/$open", array( 'status' => 'draft' ) );
		wp_mem_privacy_assert( 'draft' === get_post_status( $open ) && ! get_post_meta( $open, $key, true ), 'Unpublishing retained an old public choice.' );
		$again = wp_mem_privacy_request( "$route/$open", array( 'status' => 'publish' ) );
		wp_mem_privacy_assert( 'private' === $again['status'], 'A previous public choice silently followed a draft.' );

		$draft = wp_insert_post( array( 'post_title' => 'Draft', 'post_type' => $type, 'post_status' => 'draft' ) );
		$_POST['wp_mem_public']       = '1';
		$_POST['wp_mem_public_nonce'] = 'incorrect';
		wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
		wp_mem_privacy_assert( 'private' === get_post_status( $draft ), 'Bad Classic Editor nonce allowed public publishing.' );
		wp_update_post( array( 'ID' => $draft, 'post_status' => 'draft' ) );
		$_POST['wp_mem_public_nonce'] = wp_create_nonce( 'wp_mem_publish_' . $draft );
		wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
		unset( $_POST['wp_mem_public_nonce'], $_POST['wp_mem_public'] );
		wp_mem_privacy_assert( 'publish' === get_post_status( $draft ), 'Valid Classic Editor opt-in ignored.' );

		$future = wp_insert_post( array(
			'post_type' => $type, 'post_status' => 'future', 'post_title' => 'Tomorrow',
			'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		) );
		wp_mem_privacy_assert( 'private' === get_post_status( $future ) && ! wp_next_scheduled( 'publish_future_post', array( $future ) ), 'Scheduling silently opted into publication.' );
	}
	echo "Passed first publication, visibility and native access checks.\n";
}

wp_mem_verify_privacy();
