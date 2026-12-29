<?php
/** Disposable WordPress Playground tests for first publication and access. */
defined( 'ABSPATH' ) || exit;

function wp_mem_privacy_assert( $ok, $why ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
}

function wp_mem_privacy_request( $route, $data = null, int $expected = 200 ) {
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

/** Older comments and inbox previews stored page names in plain text. */
function wp_mem_verify_legacy_mention( $host, $private, $reader ): void {
	$title = get_post_field( 'post_title', $private, 'raw' );
	$text  = 'Please review ' . $title;
	$cid   = wp_insert_comment( array( 'comment_post_ID' => $host, 'comment_content' => $text, 'comment_approved' => 1 ) );
	update_comment_meta( $cid, '_wp_mem_mentions', array( array( 'type' => 'page', 'id' => $private, 'label' => $title ) ) );
	$entry = array(
		'pageId' => $host, 'scope' => 'comment', 'kind' => 'mention', 'actorName' => 'Sam',
		'eventKey' => "comment:$host:c-$cid:$reader", 'message' => "Sam mentioned you: $text",
	);
	update_user_option( $reader, 'wp_mem_inbox', array( $entry ) );

	wp_mem_privacy_assert( get_comment_text( $cid ) === $text, 'The author lost the original page mention.' );
	wp_set_current_user( $reader );
	$masked = 'Please review Private page';
	wp_mem_privacy_assert( get_comment_text( $cid ) === $masked, 'A legacy comment exposed a page title.' );
	$search = new WP_REST_Request( 'GET', '/wp-mem/v1/search' );
	$search->set_query_params( array( 'type' => 'comment', 'q' => 'Please review' ) );
	$results = rest_do_request( $search )->get_data();
	wp_mem_privacy_assert( $masked === $results['results'][0]['snippet'], 'Search exposed a legacy page mention.' );
	$search->set_param( 'q', $title );
	wp_mem_privacy_assert( ! rest_do_request( $search )->get_data()['results'], 'Search matched a hidden title.' );
	$inbox = wp_mem_commands_get_permitted_inbox( $reader );
	wp_mem_privacy_assert( "Sam mentioned you: $masked" === $inbox['items'][0]['message'], 'An old inbox preview exposed a page title.' );

	// The old 14-word excerpt could end partway through a private title.
	wp_set_current_user( 1 );
	$prefix = 'Please review this draft of our upcoming board notes before discussing the latest ';
	wp_update_comment( array( 'comment_ID' => $cid, 'comment_content' => $prefix . $title ) );
	$entry['message'] = 'Sam mentioned you: ' . wp_trim_words( $prefix . $title, 14, '…' );
	update_user_option( $reader, 'wp_mem_inbox', array( $entry ) );
	wp_set_current_user( $reader );
	$inbox = wp_mem_commands_get_permitted_inbox( $reader );
	wp_mem_privacy_assert( str_ends_with( $inbox['items'][0]['message'], 'latest Private…' ), 'A truncated notification exposed part of a title.' );
	wp_set_current_user( 1 );
	wp_delete_comment( $cid, true );
	wp_set_current_user( $reader );
	$inbox = wp_mem_commands_get_permitted_inbox( $reader );
	wp_mem_privacy_assert( 'Open the workspace to view this update.' === $inbox['items'][0]['message'], 'A deleted comment exposed its cached preview.' );
}

function wp_mem_verify_privacy(): void {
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
		wp_mem_privacy_request( "$route/$id", array( 'meta' => array( '_wp_mem_audience' => 'unknown' ) ), 400 );
		wp_mem_privacy_assert( 'private' === get_post_status( $id ), 'An invalid audience changed a private document before REST rejected it.' );
		$public = wp_mem_privacy_request(
			$route,
			array( 'title' => 'Open orange', 'status' => 'publish', 'meta' => array( $key => true ) ),
			201
		);
		$open = $public['id'];
		wp_mem_privacy_assert( 'publish' === $public['status'] && '1' === get_post_meta( $open, $key, true ), "Explicit $type publication lost." );

		if ( 'page' === $type ) {
			wp_mem_verify_legacy_mention( $open, $id, $subscriber );
		}
		wp_set_current_user( $subscriber );
		wp_mem_privacy_assert( ! current_user_can( 'read_post', $id ), "Subscriber can read another user's private $type." );
		wp_mem_privacy_request( "$route/$id", null, 403 );
		wp_mem_privacy_request( "$route/$id", array( 'status' => 'publish', 'meta' => array( $key => true ) ), 403 );
		wp_mem_privacy_request( "$route/$id", array( 'meta' => array( '_wp_mem_audience' => 'internal' ) ), 403 );
		wp_mem_privacy_assert( 'private' === wp_mem_document_visibility( get_post( $id ) ), 'Unauthorized audience change.' );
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
		$changed = wp_mem_privacy_request( "$route/$id", array( 'status' => 'publish', 'meta' => array( $key => false ) ) );
		wp_mem_privacy_assert( 'publish' === $changed['status'] && '1' === get_post_meta( $id, $key, true ), "The visibility menu on an existing Private item is itself an explicit choice. Native $type visibility change failed." );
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
		$_POST['wp_mem_visibility']   = 'internal';
		$_POST['wp_mem_public_nonce'] = wp_create_nonce( 'wp_mem_publish_' . $draft );
		wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
		wp_mem_privacy_assert( wp_mem_is_internal_document( get_post( $draft ) ) && user_can( $subscriber, 'read_post', $draft ), 'Classic Editor Internal was ignored.' );
		$_POST['wp_mem_visibility'] = 'public';
		wp_update_post( array( 'ID' => $draft, 'post_status' => 'private' ) );
		wp_mem_privacy_assert( 'publish' === get_post_status( $draft ), 'Classic Editor could not switch Internal to Public.' );
		unset( $_POST['wp_mem_visibility'], $_POST['wp_mem_public_nonce'] );

		$future = wp_insert_post( array(
			'post_type' => $type, 'post_status' => 'future', 'post_title' => 'Tomorrow',
			'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		) );
		wp_mem_privacy_assert( 'future' === get_post_status( $future ) && wp_next_scheduled( 'wp_mem_publish_restricted', array( $future ) )
			&& ! wp_next_scheduled( 'publish_future_post', array( $future ) ), 'A schedule must retain its date without opting into public access.' );
		wp_update_post( array( 'ID' => $future, 'post_status' => 'draft' ) );
		wp_mem_privacy_assert( ! wp_next_scheduled( 'wp_mem_publish_restricted', array( $future ) ), 'Cancelling a schedule must remove its event.' );
		$future = wp_mem_privacy_request( $route, array(
			'title'    => 'Explicitly scheduled for the web',
			'date_gmt' => gmdate( 'Y-m-d\TH:i:s', time() + DAY_IN_SECONDS ),
			'status'   => 'future',
			'meta'     => array( $key => true ),
		), 201 )['id'];
		wp_mem_privacy_assert( 'future' === get_post_status( $future ) && wp_next_scheduled( 'publish_future_post', array( $future ) ), 'Public schedule did not use the core event.' );
	}
	echo "Passed first publication, visibility and native access checks.\n";
}

wp_mem_verify_privacy();
