<?php
/** WordPress.com hosting policy on an isolated local Atomic fixture. */
defined( 'ABSPATH' ) || exit;

foreach ( array( 'upload-media', 'attach-file', 'import-content' ) as $slug ) {
	$name = 'wp-mem/' . $slug;
	$info = function_exists( 'mcp_adapter_tool' )
		? mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => $name ) )
		: rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) )->get_data();
	mcp_assert( str_contains( $info['description'], 'Anyone with the file URL' ), "$slug warns before sending files" );
}

$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Hosted document', 'post_status' => 'private' ) );
$file    = array( 'filename' => 'hosted.pdf', 'contentBase64' => base64_encode( "%PDF-1.4\n%%EOF" ) );
$input   = array( 'pageId' => $page_id, 'upload' => $file );
$created = mcp_call( 'attach-file', $input );
$media   = $created['attachment'];
mcp_feature( 15 );
mcp_assert( str_contains( $media['url'], '/wp-content/uploads/' ) && ! empty( $media['uploadWarning'] ), 'Hosted uploads use core storage and report the warning' );
mcp_assert( str_contains( get_post( $page_id )->post_content, $media['url'] ) && 'private' === get_post_status( $page_id ), 'The page stays private' );
$read = mcp_call( 'get-media', array( 'attachmentId' => $media['id'] ) );
mcp_assert( 'public' === $read['storage'] && ! $read['isPrivate'] && $read['publiclyRetrievable'] && ! $read['storageProtected'], 'Accessible file URL is not described as protected' );
mcp_assert( $media['uploadWarning'] === $read['uploadWarning'], 'Warning survives reloading via get-media' );

$image = array(
	'filename'      => 'picture.png',
	'contentBase64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=',
);
$standalone = mcp_call( 'upload-media', $image );
mcp_feature( 16 );
mcp_assert( $standalone['publiclyRetrievable'] && $standalone['uploadWarning'] === $media['uploadWarning'], 'Unattached uploads report the same exposure' );
$attached = mcp_call( 'upload-media', $image + array( 'pageId' => $page_id ) );
mcp_assert( $attached['parentId'] === $page_id && ! $attached['isPrivate'], 'Page-scoped uploads remain linked to the document' );

// Private backup restores must never fall back to a public file.
$restore = wp_mem_media_with_private_upload( 0, static fn() => 'unexpected public write', true );
mcp_assert( is_wp_error( $restore ) && 503 === $restore->get_error_data()['status'], 'A restore requiring protected storage fails closed' );

$path = wp_tempnam( 'hosted.zip' );
$zip  = new ZipArchive();
mcp_assert( true === $zip->open( $path, ZipArchive::CREATE ), 'Create a ZIP fixture' );
try {
	$zip->addFromString( 'Note.md', "# Note\n\n![Image](picture.png)" );
	$zip->addFromString( 'picture.png', base64_decode( $image['contentBase64'] ) );
	$zip->close();
	$archive = array( 'filename' => 'note.zip', 'contentBase64' => base64_encode( file_get_contents( $path ) ) );
} finally {
	wp_delete_file( $path );
}
foreach ( array( 'preview-import', 'import-content' ) as $slug ) {
	$result = mcp_call( $slug, $archive );
	mcp_assert( 1 === count( array_keys( array_column( $result['warnings'], 'message' ), $media['uploadWarning'], true ) ), "$slug warns once per archive with media" );
}
mcp_feature( 70 );

wp_set_current_user( 3 );
mcp_denied( 'upload-media', $file, 403 );
mcp_denied( 'attach-file', $input, 403 );
mcp_denied( 'get-media', array( 'attachmentId' => $media['id'] ), 403 );
foreach ( array( '/wp/v2/media/' . $media['id'], '/wp/v2/media' ) as $route ) {
	$response = rest_do_request( new WP_REST_Request( 'GET', $route ) );
	mcp_assert( ! str_contains( wp_json_encode( $response->get_data() ), 'hosted.pdf' ), 'Direct links do not grant access to restricted attachment metadata' );
}
