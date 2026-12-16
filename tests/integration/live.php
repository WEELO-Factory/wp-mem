<?php
/** Run with php tests/integration/live.php /path/to/wordpress. */
require __DIR__ . '/hooks.php';
require ABSPATH . 'wp-includes/class-wp-post.php';
require ABSPATH . 'wp-includes/class-wp-error.php';
if ( is_file( ABSPATH . 'wp-includes/class-wp-block-processor.php' ) ) {
	require ABSPATH . 'wp-includes/html-api/class-wp-html-span.php';
	require ABSPATH . 'wp-includes/class-wp-block-processor.php';
}
require ABSPATH . 'wp-includes/class-wp-block-parser.php';
require ABSPATH . 'wp-includes/blocks.php';

class LiveRequest extends ArrayObject {
	public function get_method() { return isset( $this['changes'] ) ? 'POST' : 'GET'; }
	public function get_param( $name ) { return $this[ $name ] ?? null; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_slash( $data ) { return $data; }
function update_post_meta( $id, $name, $value ) { $GLOBALS['meta'][ $id ][ $name ] = $value; }
function get_post_meta( $id, $name ) { return $GLOBALS['meta'][ $id ][ $name ] ?? ''; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function wp_update_post( $data ) {
	get_post( $data['ID'] )->post_content = $data['post_content'];
	++$GLOBALS['writes'];
	return $data['ID'];
}
function clean_post_cache( $id ) {}
function user_can( $id, $cap ) { return 'edit_post' === $cap && in_array( $id, $GLOBALS['editors'], true ); }
function get_transient( $key ) { return false; }
function get_option( $key, $default ) { return $GLOBALS['locks'][ $key ] ?? $default; }
function add_option( $key, $value ) {
	if ( isset( $GLOBALS['locks'][ $key ] ) ) return false;
	$GLOBALS['locks'][ $key ] = $value;
	return true;
}
function delete_option( $key ) { unset( $GLOBALS['locks'][ $key ] ); }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function rest_ensure_response( $v ) { return $v; }
function absint( $v ) { return abs( (int) $v ); }

$editors = array( 7, 9 );
$writes = 0;
$rich = '<!-- wp:paragraph --><p><strong>Keep links and formatting intact</strong></p><!-- /wp:paragraph -->';
$posts[24] = new WP_Post( (object) array(
	'ID' => 24, 'post_type' => 'page', 'post_status' => 'draft',
	'post_content' => '<!-- wp:paragraph {"wpMemBlockId":"first"} --><p>Start</p><!-- /wp:paragraph -->' . $rich,
) );
$get = new LiveRequest( array( 'id' => 24 ) );
$base = wp_mem_live_session( $get );
expect( 1 === count( $base['blocks'] ), 'Only plain text is editable' );
$send = new LiveRequest( array(
	'id' => 24, 'operation' => 'one-edit-at-a-time', 'version' => $base['version'],
	'changes' => array( 'first' => 'Start & <draft> [tag]' ),
) );
$accepted = wp_mem_live_session( $send );
expect( $accepted['accepted'] && $accepted['blocks'][0]['text'] === 'Start & <draft> [tag]', 'Text saves literally' );
expect( str_contains( $posts[24]->post_content, $rich ), 'Existing rich blocks survive' );
expect( ! str_contains( $posts[24]->post_content, '<draft>' ), 'No HTML injection' );
expect( ! str_contains( $posts[24]->post_content, '[tag]' ), 'No shortcode execution' );
expect( wp_mem_live_session( $send )['accepted'] && 1 === $writes, 'Lost response retry must not double-save' );
$user = 9;
$send['changes'] = array( 'first' => 'Start again' );
$stale = wp_mem_live_session( $send );
expect( ! $stale['accepted'] && $stale['version'] === $accepted['version'] && 1 === $writes, 'Stale editor receives current version before replay' );
$editors = array( 7 );
expect( is_wp_error( wp_mem_live_session( $get ) ), 'Revoked editors cannot read a snapshot' );
expect( is_wp_error( wp_mem_live_session( $send ) ) && 1 === $writes, 'Revoked editors cannot write' );
echo "Passed live-edit revision, replay, text safety and revocation checks.\n";

$grant = array( 'user_id' => 9, 'level' => 'edit' );
foreach ( array( 'revoked_at', 'expires_at' ) as $reason ) {
	$inactive = $grant + array( $reason => time() - 10 );
	update_post_meta( 24, '_wp_mem_sharing_grants', array( $inactive ) );
	expect( ! wp_mem_tree_page_has_other_grants( $posts[24], 7 ), "Inactive grant ($reason) must leave the owner's draft in Personal" );
	update_post_meta( 24, '_wp_mem_sharing_grants', array( $inactive, $grant ) );
	expect( wp_mem_tree_page_has_other_grants( $posts[24], 7 ), 'An active grant still places the draft in Shared' );
}
