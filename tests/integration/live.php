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
function is_wp_error( mixed $value ) { return $value instanceof WP_Error; }
function wp_slash( $data ) { return $data; }
function update_post_meta( $id, $name, $value ): void { $GLOBALS['meta'][ $id ][ $name ] = $value; }
function get_post_meta( $id, $name ) { return $GLOBALS['meta'][ $id ][ $name ] ?? ''; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function wp_update_post( $data ) {
	get_post( $data['ID'] )->post_content = $data['post_content'];
	++$GLOBALS['writes'];
	return $data['ID'];
}
function clean_post_cache( $id ): void {}
function get_transient( $key ) { return false; }
function add_option( $key, $value ) {
	$site = get_current_blog_id();
	if ( isset( $GLOBALS['site_options'][ $site ][ $key ] ) ) return false;
	$GLOBALS['site_options'][ $site ][ $key ] = $value;
	return true;
}
function delete_option( $key ): void { unset( $GLOBALS['site_options'][ get_current_blog_id() ][ $key ] ); }
function rest_ensure_response( mixed $v ) {
	if ( $v instanceof WP_Error || ( class_exists( 'WP_REST_Response' ) && $v instanceof WP_REST_Response ) ) {
		return $v;
	}
	return class_exists( 'WP_REST_Response' ) ? new WP_REST_Response( $v ) : $v;
}

class WP_Mem_Integration_Lock_Wpdb {
	public $options = 'wp_options';
	public function prepare( $sql, ...$args ) {
		return array(
			'sql'  => $sql,
			'args' => $args,
		);
	}
	public function get_var( $query ) {
		$name = $query['args'][0];
		$site = get_current_blog_id();
		return $GLOBALS['site_options'][ $site ][ $name ] ?? null;
	}
	public function query( $query ) {
		$sql  = $query['sql'];
		$args = $query['args'];
		$site = get_current_blog_id();
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			$name  = $args[0];
			$value = $args[1];
			if ( isset( $GLOBALS['site_options'][ $site ][ $name ] ) ) {
				return 0;
			}
			$GLOBALS['site_options'][ $site ][ $name ] = (string) $value;
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			$next     = $args[0];
			$name     = $args[1];
			$expected = $args[2];
			if ( ( $GLOBALS['site_options'][ $site ][ $name ] ?? null ) === $expected ) {
				$GLOBALS['site_options'][ $site ][ $name ] = (string) $next;
				return 1;
			}
			return 0;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			$name     = $args[0];
			$expected = $args[1];
			if ( ( $GLOBALS['site_options'][ $site ][ $name ] ?? null ) === $expected ) {
				unset( $GLOBALS['site_options'][ $site ][ $name ] );
				return 1;
			}
			return 0;
		}
		return 0;
	}
}
$wpdb           = new WP_Mem_Integration_Lock_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$capabilities = array( 'read', 'edit_pages', 'edit_post' );
$writes = 0;
$rich = '<!-- wp:paragraph {"wpMemBlockId":"rich"} --><p>Keep <strong>bold</strong> and <a href="https://example.test">links</a> intact</p><!-- /wp:paragraph -->';
$list = '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Item one</li><!-- /wp:list-item --><!-- wp:list-item --><li>Item two</li><!-- /wp:list-item --></ul><!-- /wp:list -->';
$image = '<!-- wp:image {"id":12} --><figure class="wp-block-image"><img src="https://example.test/chart.png" alt="Chart"/></figure><!-- /wp:image -->';
$posts[24] = new WP_Post( (object) array(
	'ID' => 24, 'post_type' => 'page', 'post_status' => 'draft',
	'post_content' => '<!-- wp:paragraph {"wpMemBlockId":"first"} --><p>Start</p><!-- /wp:paragraph -->' . "\n\n" . $rich . "\n\n" . $list . "\n\n" . $image,
) );
$get = new LiveRequest( array( 'id' => 24 ) );
$base = wp_mem_live_session( $get );
expect( 4 === count( $base['blocks'] ), 'Plain, formatted paragraph, and independent list items are all editable' );
expect( 1 === count( $base['unsupportedBlocks'] ) && 'Image' === $base['unsupportedBlocks'][0]['label'], 'Unsupported image block is explained' );
expect( true === $base['blocks'][1]['formatted'] && array( 'bold', 'link' ) === $base['blocks'][1]['formats'], 'Formatted paragraph reports preserved inline formats' );
$list_item_0_id = $base['blocks'][2]['id'];
$send = new LiveRequest( array(
	'id' => 24, 'operation' => 'one-edit-at-a-time', 'version' => $base['version'],
	'changes' => array(
		'first'        => 'Start & <draft> [tag]',
		'rich'         => 'Always Keep bold and links intact today',
		$list_item_0_id => 'Item one updated',
	),
) );
$accepted = wp_mem_live_session( $send );
expect( $accepted['accepted'] && $accepted['blocks'][0]['text'] === 'Start & <draft> [tag]', 'Text saves literally' );
expect( str_contains( $posts[24]->post_content, 'Always Keep <strong>bold</strong> and <a href="https://example.test">links</a> intact today' ), 'Inline bold and link formatting survive live edits' );
expect( str_contains( $posts[24]->post_content, '<li>Item one updated</li>' ) && str_contains( $posts[24]->post_content, '<li>Item two</li>' ), 'Independent list items save without clobbering siblings' );
expect( str_contains( $posts[24]->post_content, $image ), 'Unsupported image block survives untouched' );
expect( ! str_contains( $posts[24]->post_content, '<draft>' ), 'No HTML injection' );
expect( ! str_contains( $posts[24]->post_content, '[tag]' ), 'No shortcode execution' );
expect( wp_mem_live_session( $send )['accepted'] && 1 === $writes, 'Lost response retry must not double-save' );
$user = 9;
$send['changes'] = array( 'first' => 'Start again' );
$stale = wp_mem_live_session( $send );
expect( ! $stale['accepted'] && $stale['version'] === $accepted['version'] && 1 === $writes, 'Stale editor receives current version before replay' );
$capabilities = array( 'read' );
expect( is_wp_error( wp_mem_live_session( $get ) ), 'Revoked editors cannot read a snapshot' );
expect( is_wp_error( wp_mem_live_session( $send ) ) && 1 === $writes, 'Revoked editors cannot write' );
echo "Passed live-edit revision, structured rich blocks, replay, text safety and revocation checks.\n";

$grant = array( 'user_id' => 9, 'level' => 'edit' );
foreach ( array( 'revoked_at', 'expires_at' ) as $reason ) {
	$inactive = $grant + array( $reason => time() - 10 );
	update_post_meta( 24, '_wp_mem_sharing_grants', array( $inactive ) );
	expect( ! wp_mem_tree_page_has_other_grants( $posts[24], 7 ), "Inactive grant ($reason) must leave the owner's draft in Personal" );
	update_post_meta( 24, '_wp_mem_sharing_grants', array( $inactive, $grant ) );
	expect( wp_mem_tree_page_has_other_grants( $posts[24], 7 ), 'An active grant still places the draft in Shared' );
}
