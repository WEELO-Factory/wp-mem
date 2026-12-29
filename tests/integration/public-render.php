<?php
/** Disposable Playground fixture. Run through public-render.json only. */
defined( 'ABSPATH' ) || exit;

function wp_mem_render_assert( $ok, $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

function wp_mem_render_request( $path, array $params = array(), int $expected = 200 ) {
	$request = new WP_REST_Request( 'GET', $path );
	$request->set_query_params( $params );
	$response = rest_do_request( $request );
	wp_mem_render_assert( $expected === $response->get_status(), "Unexpected response for $path" );
	return $response->get_data();
}

wp_set_current_user( 1 );
$make_public = static function ( $type, $title, string $content = '' ) {
	$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => $title, 'post_status' => 'private', 'post_content' => $content ) );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
	wp_mem_render_assert( 'publish' === get_post_status( $id ), 'Fixture publication failed.' );
	return $id;
};
$private      = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Staff only', 'post_status' => 'private' ) );
$private_post = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Staff only post', 'post_status' => 'private' ) );
$linked       = $make_public( 'page', 'Public guide' );
$db           = wp_insert_post( array( 'post_type' => 'wp_mem_db', 'post_title' => 'Internal database', 'post_status' => 'publish' ) );
$record       = wp_insert_post( array( 'post_type' => 'wp_mem_record', 'post_title' => 'Confidential record', 'post_status' => 'publish' ) );
update_post_meta( $record, '_wp_mem_db', $db );
$private_post_url = get_permalink( $private_post );
$content = <<<HTML
<!-- wp:paragraph {"anchor":"welcome"} --><p id="welcome">Welcome
<span data-wp-mem-mention-kind="page" data-wp-mem-mention-id="$private">Staff only</span>
<span data-wp-mem-mention-kind="page" data-wp-mem-mention-id="$linked">Original title</span>
<a href="$private_post_url" data-type="post" data-id="$private_post">Staff only post</a>
<span data-wp-mem-mention-kind="person" data-wp-mem-mention-id="1">@Sam</span></p><!-- /wp:paragraph -->
<!-- wp:wp-mem/checklist {"items":[{"id":"task","text":"Buy tea","checked":true}]} /-->
<!-- wp:wp-mem/callout {"text":"Remember coffee"} /-->
<!-- wp:wp-mem/database {"databaseId":$db} /-->
<!-- wp:wp-mem/backlinks /-->
[wp_mem_wiki_index]
HTML;
$fixture_page = $make_public( 'page', 'About', $content );
$fixture_post = $make_public( 'post', 'News', $content );
// Also verify render- and excerpt-time masking when a mentioned page becomes private after being saved.
$later_private = $make_public( 'page', 'Became private later' );
$later_host    = $make_public(
	'page',
	'Later host',
	'<!-- wp:paragraph --><p>Summary <span data-wp-mem-mention-kind="page" data-wp-mem-mention-id="' . $later_private . '">Became private later</span></p><!-- /wp:paragraph -->'
);
wp_update_post( array( 'ID' => $later_private, 'post_status' => 'private' ) );
$ref          = $make_public( 'page', 'Backlink source' );
update_post_meta( $fixture_page, '_wp_mem_backlink_sources', array( $ref ) );
update_post_meta( $fixture_page, '_wp_mem_wiki_review_note', 'Internal review' );
update_post_meta( $fixture_page, '_wp_mem_wiki_reviewed_by', 1 );
$record_reply = wp_insert_comment( array( 'comment_post_ID' => $record, 'comment_content' => 'Internal reply', 'comment_approved' => 1 ) );
$public_reply = wp_insert_comment( array( 'comment_post_ID' => $fixture_post, 'comment_content' => 'Public reply', 'comment_approved' => 1 ) );

wp_set_current_user( 0 );
$GLOBALS['wp_the_query']->query( array( 'page_id' => $fixture_page ) );
the_post();
$_GET['wp_mem_reading']  = '1';
$_GET['wp_mem_contrast'] = 'high';
do_action( 'wp_enqueue_scripts' );
wp_mem_render_assert( ! str_contains( apply_filters( 'the_content', 'Page body' ), 'wp-mem-backlinks' ), 'Automatic backlinks leaked onto the public page.' );
$guest = apply_filters( 'the_content', get_the_content() );
$rest  = wp_mem_render_request( "/wp/v2/pages/$fixture_page" );
$news  = wp_mem_render_request( "/wp/v2/posts/$fixture_post" );
$later = wp_mem_render_request( "/wp/v2/pages/$later_host" );
foreach ( array( $guest, $rest['content']['rendered'], $news['content']['rendered'] ) as $html ) {
	foreach ( array( 'Staff only', 'Staff only post', 'Internal database', 'Confidential record', 'wm-db-embed', 'wp-mem-backlinks', 'wp-mem-wiki', 'data-wp-mem-mention', 'data-wp-mem-block-id' ) as $hidden ) {
		wp_mem_render_assert( ! str_contains( $html, $hidden ), "Visitor output includes $hidden" );
	}
	foreach ( array( 'id="welcome"', 'Public guide', 'Restricted page', '@Sam', 'Buy tea', 'disabled', 'Remember coffee' ) as $visible ) {
		wp_mem_render_assert( str_contains( $html, $visible ), "Visitor output lost $visible" );
	}
}
foreach ( array( $rest['excerpt']['rendered'], $news['excerpt']['rendered'] ) as $excerpt_html ) {
	wp_mem_render_assert( ! str_contains( $excerpt_html, 'Staff only' ), 'Visitor excerpt leaked private mention or post title.' );
	wp_mem_render_assert( str_contains( $excerpt_html, 'Restricted page' ), 'Visitor excerpt lost Restricted page placeholder.' );
}
wp_mem_render_assert( ! str_contains( $later['content']['rendered'], 'Became private later' ), 'Visitor content leaked title of mention that became private later.' );
wp_mem_render_assert( ! str_contains( $later['excerpt']['rendered'], 'Became private later' ), 'Visitor excerpt leaked title of mention that became private later.' );
wp_mem_render_assert( str_contains( $later['excerpt']['rendered'], 'Restricted page' ), 'Visitor excerpt missing Restricted page for mention that became private later.' );
$public_search = wp_mem_render_request( '/wp/v2/search', array( 'search' => 'Staff only' ) );
wp_mem_render_assert( empty( $public_search ), 'Public core search matched a freshly saved page mentioning a private title.' );
wp_mem_render_assert( ! str_contains( wp_json_encode( $rest['meta'] ), '_wp_mem_wiki_' ), 'Wiki metadata escaped into a public REST response.' );
wp_mem_render_assert( ! wp_script_is( 'wp-mem-feature-5-view' ) && ! wp_script_is( 'wp-mem-feature-27-frontend' ), 'Visitors loaded interactive workspace scripts.' );
wp_mem_render_assert( ! wp_style_is( 'wp-mem-feature-18' ) && ! wp_style_is( 'wp-mem-inline-mentions-front' ), 'Visitors loaded workspace styles.' );
wp_mem_render_request( "/wp-mem/v1/pages/$fixture_page/backlinks", array(), 403 );
wp_mem_render_request( "/wp-mem/v1/pages/$fixture_page/block-link", array( 'block_id' => 'welcome' ), 403 );
wp_mem_render_request( '/wp-mem/v1/resolve-block-link', array( 'href' => get_permalink( $fixture_page ) . '#welcome' ), 403 );
wp_mem_render_request( "/wp/v2/wp_mem_record/$record", array(), 403 );
wp_mem_render_request( "/wp/v2/comments/$record_reply", array(), 401 );
wp_mem_render_request( "/wp/v2/comments/$public_reply" );
$comments = array_column( wp_mem_render_request( '/wp/v2/comments' ), 'id' );
wp_mem_render_assert( in_array( $public_reply, $comments, true ) && ! in_array( $record_reply, $comments, true ), 'Incorrect public comments collection.' );
$recent = get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) );
wp_mem_render_assert( in_array( $public_reply, $recent, true ) && ! in_array( $record_reply, $recent, true ), 'Record reply entered recent comments.' );

wp_set_current_user( 1 );
wp_mem_render_request( "/wp/v2/comments/$record_reply" );
$edit = wp_mem_render_request( "/wp/v2/pages/$fixture_page", array( 'context' => 'edit' ) );
wp_mem_render_assert( 'Internal review' === $edit['meta']['_wp_mem_wiki_review_note'], 'Editors lost wiki metadata.' );
wp_mem_render_assert( str_contains( wp_mem_feature_26_render_backlinks_markup( $fixture_page ), 'Backlink source' ), 'Readable backlinks disappeared.' );
$embed = wp_mem_databases_render_block( array( 'databaseId' => $db ) );
wp_mem_render_assert( str_contains( $embed, wp_mem_entry_workspace_url() . '#/read/' . $record ), 'Record did not link back to workspace.' );
unset( $_GET['wp_mem_reading'], $_GET['wp_mem_contrast'] );
wp_mem_feature_18_set_high_contrast_enabled( true );
wp_mem_entry_frontend();
do_action( 'wp_enqueue_scripts' );
wp_mem_render_assert( wp_script_is( 'wp-mem-feature-5-view' ) && wp_style_is( 'wp-mem-inline-mentions-front' ), 'Workspace lost interactive blocks.' );
wp_mem_render_assert( wp_style_is( 'wp-mem-feature-18' ) && in_array( 'wp-mem-high-contrast', get_body_class(), true ), 'Workspace ignored contrast preference.' );
echo "Passed public WordPress content, REST, metadata, assets and signed-in embedding checks.\n";
