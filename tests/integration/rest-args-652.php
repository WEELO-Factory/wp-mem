<?php
if ( 'cli' !== PHP_SAPI || getcwd() !== realpath( getenv( 'WP_MEM_E2E_ROOT' ) ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST']      = '127.0.0.1';
$_SERVER['SERVER_PORT']    = 80;
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require getcwd() . '/wordpress/wp-load.php';

function wp_mem_rest_args_652_fail( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

function wp_mem_rest_args_652_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		wp_mem_rest_args_652_fail( $message );
	}
}

function wp_mem_rest_args_652_request( string $method, string $route, array $body = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $route );
	if ( array() !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}
	return rest_do_request( $request );
}

wp_set_current_user( 1 );

$page_id = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'REST args 652',
		'post_author' => 1,
	)
);
wp_mem_rest_args_652_assert( $page_id > 0, 'Could not create a page for REST args checks.' );

$valid_tree = wp_mem_rest_args_652_request( 'GET', '/wp-mem/v1/tree' );
wp_mem_rest_args_652_assert( 200 === $valid_tree->get_status(), 'Valid GET /tree must keep succeeding.' );

$valid_pin = wp_mem_rest_args_652_request(
	'POST',
	'/wp-mem/v1/tree/pin',
	array(
		'pageId' => $page_id,
		'pinned' => true,
	)
);
wp_mem_rest_args_652_assert( 200 === $valid_pin->get_status(), 'Valid POST /tree/pin must keep succeeding.' );
$pin_data = $valid_pin->get_data();
wp_mem_rest_args_652_assert( is_array( $pin_data ) && in_array( $page_id, $pin_data['pins'] ?? array(), true ), 'Valid pin must store the page id.' );

$invalid_pin = wp_mem_rest_args_652_request(
	'POST',
	'/wp-mem/v1/tree/pin',
	array(
		'pageId' => 'not-an-id',
		'pinned' => true,
	)
);
$invalid_pin_data = $invalid_pin->get_data();
wp_mem_rest_args_652_assert( 400 === $invalid_pin->get_status(), 'Invalid tree pin pageId must return 400.' );
wp_mem_rest_args_652_assert( is_array( $invalid_pin_data ) && 'rest_invalid_param' === ( $invalid_pin_data['code'] ?? '' ), 'Invalid tree pin pageId must use rest_invalid_param.' );

$invalid_capture = wp_mem_rest_args_652_request(
	'POST',
	'/wp-mem/v1/capture',
	array(
		'title'      => 'Capture args',
		'databaseId' => 'abc',
	)
);
$invalid_capture_data = $invalid_capture->get_data();
wp_mem_rest_args_652_assert( 400 === $invalid_capture->get_status(), 'Invalid capture databaseId must return 400.' );
wp_mem_rest_args_652_assert( is_array( $invalid_capture_data ) && 'rest_invalid_param' === ( $invalid_capture_data['code'] ?? '' ), 'Invalid capture databaseId must use rest_invalid_param.' );

$valid_capture = wp_mem_rest_args_652_request(
	'POST',
	'/wp-mem/v1/capture',
	array(
		'kind'  => 'note',
		'title' => 'Capture args note',
		'text'  => 'Valid capture still works.',
	)
);
wp_mem_rest_args_652_assert( 200 === $valid_capture->get_status() || 201 === $valid_capture->get_status(), 'Valid capture must keep succeeding.' );

$invalid_guest = wp_mem_rest_args_652_request(
	'POST',
	'/wp-mem/v1/guests/revoke',
	array(
		'page_id'     => 'xyz',
		'record_kind' => 'grant',
		'record_id'   => 'gr_1',
	)
);
$invalid_guest_data = $invalid_guest->get_data();
wp_mem_rest_args_652_assert( 400 === $invalid_guest->get_status(), 'Invalid guests revoke page_id must return 400.' );
wp_mem_rest_args_652_assert( is_array( $invalid_guest_data ) && 'rest_invalid_param' === ( $invalid_guest_data['code'] ?? '' ), 'Invalid guests revoke page_id must use rest_invalid_param.' );

$sharing = wp_mem_rest_args_652_request( 'GET', '/wp-mem/v1/sharing/pages/' . $page_id );
wp_mem_rest_args_652_assert( 200 === $sharing->get_status(), 'Valid sharing page GET must keep succeeding.' );

fwrite( STDOUT, "REST args 652 integration checks passed.\n" );
