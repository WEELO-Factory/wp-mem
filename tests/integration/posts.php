<?php
/** Disposable Playground fixture. Run through posts.json only. */
defined( 'ABSPATH' ) || exit;

function wp_mem_posts_check( $ok, $why ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
}

function wp_mem_posts_request( $method, $route, array $params = array(), int $expected = 200 ) {
	$request = new WP_REST_Request( $method, '/wp-mem/v1' . $route );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}
	$result = rest_do_request( $request );
	wp_mem_posts_check( $expected === $result->get_status(), "$method $route " . wp_json_encode( $result->get_data() ) );
	return $result->get_data();
}

function wp_mem_posts_verify(): void {
	wp_set_current_user( 1 );
	$users = array();
	foreach ( array( 'author', 'contributor', 'editor', 'subscriber' ) as $role ) {
		$users[ $role ] = wp_insert_user( array( 'user_login' => 'example-' . $role, 'role' => $role, 'user_pass' => wp_generate_password() ) );
		wp_mem_posts_check( ! is_wp_error( $users[ $role ] ), "Could not create $role" );
	}
	$page = wp_mem_posts_request( 'POST', '/document', array( 'title' => 'Conference page', 'status' => 'private' ), 201 );
	wp_mem_posts_check( 'page' === $page['postType'], 'Default creation must preserve the page workflow.' );
	wp_mem_posts_request( 'GET', '/document/new', array( 'postType' => 'wp_mem_record' ), 400 );
	wp_mem_posts_request( 'POST', '/document', array( 'postType' => 'attachment' ), 400 );

	wp_set_current_user( $users['author'] );
	wp_mem_posts_request( 'GET', '/document/new', array(), 403 );
	wp_mem_posts_request( 'POST', '/document', array( 'title' => 'No page permissions' ), 403 );
	$new = wp_mem_posts_request( 'GET', '/document/new', array( 'postType' => 'post', 'parent' => $page['id'] ) );
	wp_mem_posts_check( 'post' === $new['postType'] && ! $new['parentId'] && str_contains( $new['editUrl'], 'post_type=post' ) && str_contains( $new['editUrl'], 'wp_mem_embed=1' ), 'Wrong embedded post editor.' );
	$created = wp_mem_posts_request( 'POST', '/document', array(
		'postType' => 'post',
		'parentId' => $page['id'],
		'title'    => 'Conference post',
		'content'  => '<!-- wp:paragraph --><p>Conference details</p><!-- /wp:paragraph -->',
		'status'   => 'private',
	), 201 );
	$id = $created['id'];
	wp_mem_posts_check( 'private' === $created['status'] && $created['canNativeEdit'] && $created['canDelete'], 'An Author needs native access to their own private post.' );
	wp_mem_posts_check( ! $created['parentId'] && ! $created['ancestors'] && ! $created['children'], 'Posts cannot be subpages.' );
	$post = wp_mem_posts_request( 'PATCH', "/document/$id", array( 'title' => 'Conference update' ) );
	wp_mem_posts_check( 'Conference update' === $post['title'] && 'post' === $post['postType'], 'Post edit failed.' );
	wp_mem_posts_request( 'POST', '/tree/pin', array( 'pageId' => $id, 'pinned' => true ) );
	wp_mem_posts_request( 'POST', '/tree/visit', array( 'pageId' => $id ) );
	$nav = wp_mem_posts_request( 'GET', '/tree' );
	foreach ( array( 'pinItems', 'recents' ) as $section ) {
		wp_mem_posts_check( $id === $nav[ $section ][0]['id'] && 'post' === $nav[ $section ][0]['postType'], "Missing post in $section." );
	}
	$link = wp_mem_posts_request( 'POST', "/sharing/pages/$id/links", array( 'level' => 'view' ) );
	wp_mem_posts_check( str_starts_with( $link['url'], home_url( '/' ) . '?' ) && ! str_contains( $link['url'], 'wp-admin' ), 'The share link should lead to the front end.' );
	parse_str( wp_parse_url( $link['url'], PHP_URL_QUERY ), $query );
	wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Conference comment', 'comment_approved' => 1 ) );
	$draft = wp_mem_posts_request( 'POST', '/document', array( 'postType' => 'post', 'title' => 'Conference draft' ), 201 );
	wp_mem_posts_check( 'draft' === $draft['status'], 'New posts must not publish immediately.' );
	$draft_id = $draft['id'];
	$edit_link = wp_mem_posts_request( 'POST', "/sharing/pages/$draft_id/links", array( 'level' => 'edit' ) );
	parse_str( wp_parse_url( $edit_link['url'], PHP_URL_QUERY ), $edit_query );

	wp_set_current_user( $users['editor'] );
	$tree = array_column( wp_mem_posts_request( 'GET', '/tree' )['pages'], null, 'id' );
	wp_mem_posts_check( 'post' === $tree[ $id ]['postType'] && ! $tree[ $id ]['parent'] && $tree[ $id ]['canEdit'], 'Editors should see and edit private posts.' );
	wp_mem_posts_check( 'page' === $tree[ $page['id'] ]['postType'], 'Editors should still see private pages.' );
	foreach ( array( 'post' => 2, 'page' => 1, 'comment' => 1 ) as $type => $count ) {
		$hits = wp_mem_posts_request( 'GET', '/search', array( 'q' => 'Conference', 'type' => $type ) )['results'];
		wp_mem_posts_check( count( $hits ) === $count && array_unique( array_column( $hits, 'type' ) ) === array( $type ), "Wrong $type search results." );
	}
	$export = wp_mem_posts_request( 'GET', "/transfer/export/page/$id", array( 'format' => 'markdown' ) );
	wp_mem_posts_check( str_contains( $export['content'], 'Conference details' ), 'Expected post content in export.' );

	wp_set_current_user( $users['contributor'] );
	$own = wp_mem_posts_request( 'POST', '/document', array( 'postType' => 'post', 'title' => 'Review', 'status' => 'private' ), 201 );
	wp_mem_posts_check( 'draft' === $own['status'], 'Contributor bypassed native publishing capability.' );
	$updated = wp_mem_posts_request( 'PATCH', '/document/' . $own['id'], array( 'status' => 'publish' ) );
	wp_mem_posts_check( 'draft' === $updated['status'], 'Contributor published a draft.' );

	wp_set_current_user( $users['subscriber'] );
	wp_mem_posts_request( 'GET', '/document/new', array( 'postType' => 'post' ), 403 );
	wp_mem_posts_request( 'GET', "/document/$id", array(), 403 );
	wp_mem_posts_request( 'GET', '/document/' . $draft['id'], array(), 403 );
	wp_mem_posts_request( 'GET', "/sharing/pages/$id", array(), 403 );
	wp_mem_posts_request( 'GET', "/transfer/export/page/$id", array( 'format' => 'html' ), 403 );
	wp_mem_posts_request( 'POST', "/transfer/trash/$id", array(), 403 );
	wp_mem_posts_check( ! str_contains( wp_json_encode( wp_mem_posts_request( 'GET', '/tree' ) ), 'Conference' ), 'Private content leaked through navigation.' );
	wp_mem_posts_check( ! wp_mem_posts_request( 'GET', '/search', array( 'q' => 'Conference' ) )['results'], 'Private content leaked through search.' );
	wp_mem_posts_request( 'POST', '/sharing/redeem', array( 'type' => 'link', 'token' => $query['wp_mem_share'], 'page_id' => $id ) );
	$shared = wp_mem_posts_request( 'GET', "/document/$id" );
	wp_mem_posts_check( ! $shared['canEdit'] && ! $shared['canDelete'] && ! $shared['editUrl'], 'Viewing a shared post broadened permissions.' );
	wp_mem_posts_request( 'PATCH', "/document/$id", array( 'title' => 'Should not save' ), 403 );
	wp_mem_posts_request( 'GET', '/document/' . $draft['id'], array(), 403 );
	wp_mem_posts_request( 'POST', '/sharing/redeem', array( 'type' => 'link', 'token' => $edit_query['wp_mem_share'], 'page_id' => $draft_id ) );
	$edited = wp_mem_posts_request( 'PATCH', "/document/$draft_id", array( 'title' => 'A shared revision' ) );
	wp_mem_posts_check( $edited['canEdit'] && ! $edited['canNativeEdit'] && 'A shared revision' === $edited['title'], 'A scoped grant should permit content edits only.' );
	wp_mem_posts_request( 'PATCH', "/document/$draft_id", array( 'status' => 'publish' ), 403 );
	wp_mem_posts_check( 'draft' === get_post_status( $draft_id ), 'Sharing changed draft visibility.' );
	wp_set_current_user( 0 );
	wp_mem_posts_request( 'GET', "/document/$id", array(), 401 );

	wp_set_current_user( $users['author'] );
	wp_mem_posts_request( 'POST', "/transfer/trash/$id" );
	$restored = wp_mem_posts_request( 'POST', "/transfer/trash/$id/restore" );
	wp_mem_posts_check( 'private' === $restored['status'] && 'post' === get_post_type( $id ), 'Restoring the post changed visibility or type.' );
	wp_mem_posts_request( 'PATCH', "/document/$id", array( 'status' => 'publish' ) );
	wp_mem_posts_request( 'POST', "/transfer/trash/$id" );
	$restored = wp_mem_posts_request( 'POST', "/transfer/trash/$id/restore" );
	wp_mem_posts_check( 'publish' === $restored['status'], 'Restore lost an explicit choice to publish.' );
	wp_mem_posts_request( 'POST', "/transfer/trash/$id" );
	delete_post_meta( $id, '_wp_mem_explicit_public' );
	$restored = wp_mem_posts_request( 'POST', "/transfer/trash/$id/restore" );
	wp_mem_posts_check( 'private' === $restored['status'], 'Simulate content trashed before activation. An old trashed item was made public without consent.');
	echo "Passed native post roles, navigation, search, sharing, export and restore checks.\n";
}

wp_mem_posts_verify();
