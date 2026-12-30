<?php
/**
 * #561 — Bounded, permission-narrowed workspace document scans across
 * search, sidebar tree, wiki index, capture matching, inbox follow-ups,
 * jump-to-page, and guest inventory.
 */
defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );

// 1. Seed a large synthetic workspace owned by Admin (user 1).
$private_page_ids = array();
for ( $i = 1; $i <= 45; $i++ ) {
	$status = ( 0 === $i % 3 ) ? 'draft' : 'private';
	$pid    = wp_insert_post(
		array(
			'post_type'      => 'page',
			'post_status'    => $status,
			'post_author'    => 1,
			'post_title'     => sprintf( 'Vault Secret %02d', $i ),
			'post_content'   => sprintf( '<!-- wp:paragraph --><p>Confidential token561secret %02d.</p><!-- /wp:paragraph -->', $i ),
			'comment_status' => 'open',
		)
	);
	mcp_assert( is_int( $pid ) && $pid > 0, '#561 seeded private/draft fixture page' );
	$private_page_ids[] = $pid;

	if ( $i <= 15 ) {
		wp_insert_comment(
			array(
				'comment_post_ID'  => $pid,
				'user_id'          => 1,
				'comment_author'   => 'admin',
				'comment_content'  => sprintf( 'Private comment561secret %02d', $i ),
				'comment_approved' => 1,
			)
		);
	}
}

// Seed 25 unrelated top-level published pages outside the wiki to verify wiki BFS scoping.
$unrelated_public_ids = array();
for ( $i = 1; $i <= 25; $i++ ) {
	$pid = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_author'  => 1,
			'post_title'   => sprintf( 'Outside Public Page %02d', $i ),
			'post_content' => '<!-- wp:paragraph --><p>Unrelated workspace notice.</p><!-- /wp:paragraph -->',
			'meta_input'   => array( '_wp_mem_explicit_public' => '1' ),
		)
	);
	$unrelated_public_ids[] = $pid;
}

// Seed readable fixtures for Subscriber (user 3): public, internal, directly shared, and checklist follow-up.
$public_page_id = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Public 561 Handbook',
		'content'    => '<!-- wp:paragraph --><p>Readable token561public summary.</p><!-- /wp:paragraph --><!-- wp:wp-mem/checklist {"items":[{"id":"c561","text":"Verify bounded scan","checked":false}]} /-->',
		'status'     => 'publish',
		'visibility' => 'public',
	)
)['id'];
wp_update_post( array( 'ID' => $public_page_id, 'comment_status' => 'open' ) );
wp_insert_comment(
	array(
		'comment_post_ID'  => $public_page_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Readable comment561public note.',
		'comment_approved' => 1,
	)
);

$internal_page_id = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Internal 561 Brief',
		'content'    => '<!-- wp:paragraph --><p>Member-only token561internal update.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'internal',
	)
)['id'];

$shared_private_id = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Granted 561 Memo',
		'content'    => '<!-- wp:paragraph --><p>Shared token561shared briefing.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];
mcp_call( 'grant-page-access', array( 'pageId' => $shared_private_id, 'userId' => 3, 'level' => 'view' ) );

// Seed a Team Wiki home with a public guide and a directly shared leaf inside a private folder.
$wiki_home_id = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Bounded 561 Wiki',
		'content'    => '<!-- wp:paragraph --><p>Handbook overview.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'public',
	)
)['id'];
mcp_call( 'set-wiki-home', array( 'pageId' => $wiki_home_id, 'enabled' => true ) );

$wiki_public_child = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Wiki 561 Public Guide',
		'parentId'   => $wiki_home_id,
		'content'    => '<!-- wp:paragraph --><p>Public guide body.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'public',
	)
)['id'];
mcp_call( 'set-wiki-page-section', array( 'pageId' => $wiki_public_child, 'section' => 'guides' ) );

$wiki_private_folder = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Wiki 561 Private Folder',
		'parentId'   => $wiki_home_id,
		'content'    => '<!-- wp:paragraph --><p>Hidden folder.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];
$wiki_shared_leaf = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Wiki 561 Shared Leaf',
		'parentId'   => $wiki_private_folder,
		'content'    => '<!-- wp:paragraph --><p>Directly shared leaf.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];
mcp_call( 'grant-page-access', array( 'pageId' => $wiki_shared_leaf, 'userId' => 3, 'level' => 'view' ) );
$wiki_published_under_private = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Wiki 561 Public Under Private',
		'parentId'   => $wiki_private_folder,
		'content'    => '<!-- wp:paragraph --><p>Published under private folder.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'public',
	)
)['id'];
$wiki_nested_public_grandchild = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Wiki 561 Nested Grandchild',
		'parentId'   => $wiki_published_under_private,
		'content'    => '<!-- wp:paragraph --><p>Nested grandchild beneath unreadable folder.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'public',
	)
)['id'];
$wiki_hidden_leaf = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Wiki 561 Hidden Leaf',
		'parentId'   => $wiki_private_folder,
		'content'    => '<!-- wp:paragraph --><p>Never visible to subscriber.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];

// Seed a non-home root with a directly shared page beneath a private folder to verify arbitrary rootPageId scoping.
$non_home_root = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Non-Home 561 Root',
		'content'    => '<!-- wp:paragraph --><p>Ordinary parent page.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'public',
	)
)['id'];
$non_home_private = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Non-Home 561 Private Folder',
		'parentId'   => $non_home_root,
		'content'    => '<!-- wp:paragraph --><p>Private intermediate.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];
$non_home_shared = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Non-Home 561 Shared Guide',
		'parentId'   => $non_home_private,
		'content'    => '<!-- wp:paragraph --><p>Shared under non-home root.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];
mcp_call( 'set-wiki-page-section', array( 'pageId' => $non_home_shared, 'section' => 'guides' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $non_home_shared, 'userId' => 3, 'level' => 'view' ) );

// Seed an UNSHARED private database full of workspace (publish) records to verify they are excluded in SQL.
$unshared_db_id = (int) mcp_call( 'create-database', array( 'title' => 'Unshared 561 Vault DB', 'visibility' => 'private' ) )['database']['id'];
$unshared_rec_ids = array();
for ( $i = 1; $i <= 15; $i++ ) {
	$unshared_rec_ids[] = (int) mcp_call(
		'create-record',
		array(
			'databaseId' => $unshared_db_id,
			'title'      => sprintf( 'Vault DB Record %02d', $i ),
			'visibility' => 'workspace',
		)
	)['record']['id'];
}

// Seed a private database granted to user 3 with one workspace record and one private record.
$shared_db_id = (int) mcp_call( 'create-database', array( 'title' => 'Shared 561 DB', 'visibility' => 'private' ) )['database']['id'];
$shared_rec_id = (int) mcp_call(
	'create-record',
	array(
		'databaseId' => $shared_db_id,
		'title'      => 'Open 561 Task',
		'visibility' => 'workspace',
		'fields'     => array( 'status' => 'To do' ),
	)
)['record']['id'];
$hidden_rec_id = (int) mcp_call(
	'create-record',
	array(
		'databaseId' => $shared_db_id,
		'title'      => 'Hidden 561 Record',
		'visibility' => 'private',
	)
)['record']['id'];
mcp_call( 'grant-page-access', array( 'pageId' => $shared_db_id, 'userId' => 3, 'level' => 'view' ) );

// Seed guest grants on 10 Admin private pages and 1 Author (user 2) page for guest inventory tests.
for ( $i = 0; $i < 10; $i++ ) {
	mcp_call( 'grant-page-access', array( 'pageId' => $private_page_ids[ $i ], 'userId' => 2, 'level' => 'view' ) );
}
wp_set_current_user( 2 );
$author_page_id = (int) mcp_call(
	'create-document',
	array(
		'title'      => 'Author 561 Owned Page',
		'content'    => '<!-- wp:paragraph --><p>Owned by writer.</p><!-- /wp:paragraph -->',
		'status'     => 'publish',
		'visibility' => 'private',
	)
)['id'];
mcp_call( 'grant-page-access', array( 'pageId' => $author_page_id, 'userId' => 3, 'level' => 'view' ) );

// Create a scoped guest user (no general read access) with only 1 granted page.
wp_set_current_user( 1 );
$guest_id = wp_insert_user(
	array(
		'user_login' => 'guest561',
		'user_pass'  => 'GuestPass561!#',
		'user_email' => 'guest561@example.test',
		'role'       => 'subscriber',
	)
);
mcp_assert( is_int( $guest_id ) && $guest_id > 0, '#561 created synthetic scoped guest account' );
update_user_option( $guest_id, 'wp_mem_guest_account', '1', false );
mcp_call( 'grant-page-access', array( 'pageId' => $shared_private_id, 'userId' => $guest_id, 'level' => 'view' ) );

// Helper to measure SQL rows returned by WP_Query and WP_Comment_Query during a callback.
$measure_scan = static function ( callable $fn ) {
	$stats = (object) array(
		'post_ids'           => array(),
		'comment_ids'        => array(),
		'unbounded_queries'  => 0,
		'post_query_count'   => 0,
		'comment_query_count' => 0,
	);
	$on_pre_posts = static function ( mixed $query ) use ( $stats ): void {
		if ( ! ( $query instanceof WP_Query ) ) {
			return;
		}
		++$stats->post_query_count;
		if ( -1 === (int) $query->get( 'posts_per_page' ) ) {
			++$stats->unbounded_queries;
		}
	};
	$on_posts = static function ( $posts ) use ( $stats ) {
		foreach ( (array) $posts as $p ) {
			if ( $p instanceof WP_Post ) {
				$stats->post_ids[ (int) $p->ID ] = true;
			} elseif ( is_numeric( $p ) ) {
				$stats->post_ids[ (int) $p ] = true;
			}
		}
		return $posts;
	};
	$on_comment = static function ( mixed $comment ) use ( $stats ) {
		if ( $comment instanceof WP_Comment ) {
			$stats->comment_ids[ (int) $comment->comment_ID ] = true;
		}
		return $comment;
	};
	$on_comments = static function ( $comments ) use ( $stats ) {
		++$stats->comment_query_count;
		foreach ( (array) $comments as $c ) {
			if ( $c instanceof WP_Comment ) {
				$stats->comment_ids[ (int) $c->comment_ID ] = true;
			}
		}
		return $comments;
	};

	add_action( 'pre_get_posts', $on_pre_posts, 999 );
	add_filter( 'posts_results', $on_posts, 999 );
	add_filter( 'the_comments', $on_comments, 999 );
	add_filter( 'get_comment', $on_comment, 999 );
	try {
		$result = $fn();
	} finally {
		remove_action( 'pre_get_posts', $on_pre_posts, 999 );
		remove_filter( 'posts_results', $on_posts, 999 );
		remove_filter( 'the_comments', $on_comments, 999 );
		remove_filter( 'get_comment', $on_comment, 999 );
	}
	return array( $result, $stats );
};

// 2. Subscriber (user 3): verify SQL visibility narrowing + zero unbounded queries across all routes.
wp_set_current_user( 3 );

list( $sub_search, $search_stats ) = $measure_scan(
	static fn() => mcp_call( 'search-workspace', array( 'limit' => 50 ) )
);
$search_result_ids = array_map( static fn( $r ) => (int) ( $r['objectId'] ?? 0 ), $sub_search['results'] ?? array() );
mcp_assert( 0 === $search_stats->unbounded_queries, '#561 search-workspace executes zero posts_per_page=-1 queries' );
mcp_assert( in_array( $public_page_id, $search_result_ids, true ), '#561 subscriber search returns public page' );
mcp_assert( in_array( $internal_page_id, $search_result_ids, true ), '#561 subscriber search returns internal page' );
mcp_assert( in_array( $shared_private_id, $search_result_ids, true ), '#561 subscriber search returns granted private page' );
mcp_assert( ! in_array( $shared_rec_id, $search_result_ids, true ), '#561 subscriber search hides workspace records outside the database view' );
mcp_assert( ! in_array( $hidden_rec_id, $search_result_ids, true ), '#561 subscriber search hides private record in shared DB' );
$leaked_private_scans = array_intersect( $private_page_ids, array_keys( $search_stats->post_ids ) );
mcp_assert( empty( $leaked_private_scans ), '#561 subscriber search SQL never fetches unshared private/draft pages' );
mcp_assert( empty( array_intersect( $unshared_rec_ids, array_keys( $search_stats->post_ids ) ) ), '#561 subscriber search SQL never fetches workspace records from unshared private databases' );
mcp_assert( count( $search_stats->comment_ids ) <= 2, '#561 subscriber search SQL never scans comments on private pages' );

// Verify subscriber search finds public comment and never leaks private comments.
list( $sub_comment_search, $comment_search_stats ) = $measure_scan(
	static fn() => mcp_call( 'search-workspace', array( 'q' => 'comment561', 'type' => 'comment' ) )
);
mcp_assert( 1 === (int) $sub_comment_search['total'], '#561 subscriber comment search matches only readable comment' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $comment_search_stats->post_ids ) ) ), '#561 comment search skips private pages in SQL' );

// Sidebar tree for Subscriber.
list( $sub_tree, $tree_stats ) = $measure_scan(
	static fn() => mcp_call( 'get-tree', array() )
);
$tree_ids = array_map( static fn( $p ) => (int) $p['id'], $sub_tree['pages'] ?? array() );
mcp_assert( 0 === $tree_stats->unbounded_queries, '#561 get-tree executes zero posts_per_page=-1 queries' );
mcp_assert( in_array( $public_page_id, $tree_ids, true ) && in_array( $internal_page_id, $tree_ids, true ) && in_array( $shared_private_id, $tree_ids, true ), '#561 get-tree includes public, internal, and granted pages' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $tree_stats->post_ids ) ) ), '#561 get-tree SQL never fetches unshared private/draft pages' );

// Wiki index for Subscriber: must NOT scan private pages OR unrelated published pages outside the wiki!
list( $sub_wiki, $wiki_stats ) = $measure_scan(
	static fn() => mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_home_id ) )
);
$wiki_item_ids = array_map( static fn( $item ) => (int) $item['id'], $sub_wiki['items'] ?? array() );
mcp_assert( 0 === $wiki_stats->unbounded_queries, '#561 get-wiki-index executes zero posts_per_page=-1 queries' );
mcp_assert( in_array( $wiki_public_child, $wiki_item_ids, true ), '#561 wiki index includes readable published child' );
mcp_assert( in_array( $wiki_shared_leaf, $wiki_item_ids, true ), '#561 wiki home view preserves directly shared leaf under private folder' );
mcp_assert( in_array( $wiki_published_under_private, $wiki_item_ids, true ), '#561 wiki home view includes published page under private folder' );
mcp_assert( in_array( $wiki_nested_public_grandchild, $wiki_item_ids, true ), '#561 wiki home view expands nested readable descendants under unreadable folder' );
mcp_assert( ! in_array( $wiki_hidden_leaf, $wiki_item_ids, true ) && ! in_array( $wiki_private_folder, $wiki_item_ids, true ), '#561 wiki index excludes private folder and unshared leaf' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $wiki_stats->post_ids ) ) ), '#561 wiki index SQL never fetches unshared private/draft pages' );
mcp_assert( empty( array_intersect( $unrelated_public_ids, array_keys( $wiki_stats->post_ids ) ) ), '#561 wiki index BFS never scans unrelated top-level public pages outside the handbook' );

// Verify non-home rootPageId also keeps directly shared pages under private folders.
$non_home_index     = mcp_call( 'get-wiki-index', array( 'rootPageId' => $non_home_root ) );
$non_home_index_ids = array_map( static fn( $item ) => (int) $item['id'], $non_home_index['items'] ?? array() );
mcp_assert( in_array( $non_home_shared, $non_home_index_ids, true ), '#561 non-home rootPageId keeps directly shared descendant beneath private folder' );

// Verify directly shared wiki leaves and ordinary handbook pages do not starve each other under tight caps.
$tight_wiki_batch = static fn() => 2;
$tight_wiki_max   = static fn() => 2;
add_filter( 'wp_mem_workspace_posts_batch_size', $tight_wiki_batch, 99 );
add_filter( 'wp_mem_workspace_posts_max_batches', $tight_wiki_max, 99 );
try {
	$tight_wiki     = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_home_id ) );
	$tight_wiki_ids = array_map( static fn( $item ) => (int) $item['id'], $tight_wiki['items'] ?? array() );
	mcp_assert( in_array( $wiki_public_child, $tight_wiki_ids, true ), '#561 tightly capped wiki home keeps ordinary readable handbook child even with unrelated shared pages' );
	mcp_assert( in_array( $wiki_shared_leaf, $tight_wiki_ids, true ), '#561 tightly capped wiki home still keeps directly shared leaf under private folder' );
	mcp_assert( in_array( $wiki_published_under_private, $tight_wiki_ids, true ), '#561 tightly capped wiki home keeps readable page under unreadable folder with independent budget' );
	mcp_assert( in_array( $wiki_nested_public_grandchild, $tight_wiki_ids, true ), '#561 tightly capped wiki home keeps nested readable descendant under unreadable folder' );
} finally {
	remove_filter( 'wp_mem_workspace_posts_batch_size', $tight_wiki_batch, 99 );
	remove_filter( 'wp_mem_workspace_posts_max_batches', $tight_wiki_max, 99 );
}

// Verify truncated subscriber search still narrows comments in SQL via comments_clauses so private comments never eat the budget.
add_filter( 'wp_mem_workspace_posts_batch_size', $tight_wiki_batch, 99 );
add_filter( 'wp_mem_workspace_posts_max_batches', $tight_wiki_max, 99 );
try {
	list( $trunc_comment_search, $trunc_comment_stats ) = $measure_scan(
		static fn() => mcp_call( 'search-workspace', array( 'q' => 'comment561', 'type' => 'comment' ) )
	);
	mcp_assert( 1 === (int) $trunc_comment_search['total'], '#561 truncated subscriber search still finds readable comment' );
	mcp_assert( 0 === $trunc_comment_stats->unbounded_queries, '#561 truncated comment search does not enumerate every legacy record' );
	mcp_assert( count( $trunc_comment_stats->comment_ids ) <= 2, '#561 truncated subscriber comment search excludes private-page comments in SQL' );
} finally {
	remove_filter( 'wp_mem_workspace_posts_batch_size', $tight_wiki_batch, 99 );
	remove_filter( 'wp_mem_workspace_posts_max_batches', $tight_wiki_max, 99 );
}

// Capture matching for Subscriber.
list( $sub_matches, $match_stats ) = $measure_scan(
	static fn() => mcp_call( 'find-capture-matches', array( 'kind' => 'note', 'title' => 'Granted 561 Memo' ) )
);
$match_ids = array_map( static fn( $m ) => (int) $m['id'], $sub_matches['matches'] ?? array() );
mcp_assert( 0 === $match_stats->unbounded_queries, '#561 find-capture-matches executes zero posts_per_page=-1 queries' );
mcp_assert( in_array( $shared_private_id, $match_ids, true ), '#561 find-capture-matches returns readable granted page' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $match_stats->post_ids ) ) ), '#561 find-capture-matches SQL never fetches unshared private/draft pages' );

// Inbox follow-ups for Subscriber.
list( $sub_inbox, $inbox_stats ) = $measure_scan(
	static fn() => mcp_call( 'get-inbox', array() )
);
$followup_page_ids = array_map( static fn( $f ) => (int) ( $f['pageId'] ?? 0 ), $sub_inbox['followUps'] ?? array() );
mcp_assert( 0 === $inbox_stats->unbounded_queries, '#561 get-inbox executes zero posts_per_page=-1 queries' );
mcp_assert( in_array( $public_page_id, $followup_page_ids, true ), '#561 get-inbox surfaces readable checklist follow-up' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $inbox_stats->post_ids ) ) ), '#561 get-inbox follow-up scan never fetches unshared private/draft pages' );

// Jump-to-page for Subscriber.
list( $sub_jump, $jump_stats ) = $measure_scan(
	static fn() => mcp_call( 'jump-to-page', array( 'query' => 'Internal 561' ) )
);
mcp_assert( 0 === $jump_stats->unbounded_queries, '#561 jump-to-page executes zero posts_per_page=-1 queries' );
mcp_assert( ! empty( $sub_jump['matches'] ) && $internal_page_id === (int) $sub_jump['matches'][0]['pageId'], '#561 jump-to-page finds internal page' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $jump_stats->post_ids ) ) ), '#561 jump-to-page SQL never fetches unshared private/draft pages' );

// Subscriber is denied guest inventory.
mcp_denied( 'list-guest-access', array(), 403 );

// 3. Scoped Guest: SQL fetches ONLY granted page (never published or internal pages!).
wp_set_current_user( $guest_id );
list( $guest_search, $guest_stats ) = $measure_scan(
	static fn() => mcp_call( 'search-workspace', array( 'limit' => 25 ) )
);
$guest_result_ids = array_map( static fn( $r ) => (int) ( $r['objectId'] ?? 0 ), $guest_search['results'] ?? array() );
mcp_assert( array( $shared_private_id ) === $guest_result_ids, '#561 scoped guest search returns only granted page' );
mcp_assert( count( $guest_stats->post_ids ) <= 2, '#561 scoped guest SQL reads only granted page, skipping all public/internal/private docs' );
mcp_assert( ! isset( $guest_stats->post_ids[ $public_page_id ] ) && ! isset( $guest_stats->post_ids[ $internal_page_id ] ), '#561 scoped guest SQL excludes unshared public and internal pages' );

// 4. Author (user 2): guest inventory scopes SQL strictly to own authored pages without -1.
wp_set_current_user( 2 );
list( $author_guests, $guest_inv_stats ) = $measure_scan(
	static fn() => mcp_call( 'list-guest-access', array() )
);
$author_guest_pages = array_values( array_unique( array_map( static fn( $i ) => (int) $i['pageId'], $author_guests['items'] ?? array() ) ) );
mcp_assert( 0 === $guest_inv_stats->unbounded_queries, '#561 list-guest-access executes zero posts_per_page=-1 queries' );
mcp_assert( array( $author_page_id ) === $author_guest_pages, '#561 author guest inventory returns only author-owned shared pages' );
mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $guest_inv_stats->post_ids ) ) ), '#561 author guest inventory SQL never scans admin-owned shared pages' );

// 5. Hard batch cap enforcement: even for Admin on 75+ docs, bounded caps stop full-table scans.
wp_set_current_user( 1 );
$cap_batch = static fn() => 4;
$cap_max   = static fn() => 2;
add_filter( 'wp_mem_workspace_posts_batch_size', $cap_batch, 99 );
add_filter( 'wp_mem_workspace_posts_max_batches', $cap_max, 99 );
add_filter( 'wp_mem_search_comments_batch_size', $cap_batch, 99 );
add_filter( 'wp_mem_search_comments_max_batches', $cap_max, 99 );
add_filter( 'wp_mem_guests_candidate_batch_size', $cap_batch, 99 );
add_filter( 'wp_mem_guests_candidate_max_batches', $cap_max, 99 );
try {
	list( , $capped_search ) = $measure_scan( static fn() => mcp_call( 'search-workspace', array( 'limit' => 50 ) ) );
	mcp_assert( 0 === $capped_search->unbounded_queries, '#561 capped admin search uses no -1 query' );
	// At most batch*max (8) scanned rows plus 1 final-batch sentinel row when tracking exact truncation.
	mcp_assert( count( $capped_search->post_ids ) <= 9, '#561 admin search strictly obeys workspace_posts batch*max cap (<= 8 posts + 1 sentinel)' );
	mcp_assert( count( $capped_search->comment_ids ) <= 8, '#561 admin search strictly obeys search_comments batch*max cap (<= 8 comments)' );

	list( , $capped_tree ) = $measure_scan( static fn() => mcp_call( 'get-tree', array() ) );
	mcp_assert( count( $capped_tree->post_ids ) <= 8, '#561 admin tree strictly obeys workspace_posts cap' );

	list( , $capped_guests ) = $measure_scan( static fn() => mcp_call( 'list-guest-access', array() ) );
	mcp_assert( 0 === $capped_guests->unbounded_queries, '#561 admin guest inventory uses no -1 query' );
	mcp_assert( count( $capped_guests->post_ids ) <= 8, '#561 admin guest inventory strictly obeys candidate batch*max cap' );
} finally {
	remove_filter( 'wp_mem_workspace_posts_batch_size', $cap_batch, 99 );
	remove_filter( 'wp_mem_workspace_posts_max_batches', $cap_max, 99 );
	remove_filter( 'wp_mem_search_comments_batch_size', $cap_batch, 99 );
	remove_filter( 'wp_mem_search_comments_max_batches', $cap_max, 99 );
	remove_filter( 'wp_mem_guests_candidate_batch_size', $cap_batch, 99 );
	remove_filter( 'wp_mem_guests_candidate_max_batches', $cap_max, 99 );
}

// 6. > 5,000 wp_mem_shared_pages overflow fallback: exact boundary vs ID beyond cutoff + denied/stale IDs.
$sub_saved_shared   = get_user_option( 'wp_mem_shared_pages', 3 );
$guest_saved_shared = get_user_option( 'wp_mem_shared_pages', $guest_id );

try {
	// 6a. Exact WP_MEM_WORKSPACE_SHARED_IDS_LIMIT (500) boundary for Subscriber: 497 stale IDs + 3 authorized IDs still uses SQL IN().
	$shared_limit = (int) WP_MEM_WORKSPACE_SHARED_IDS_LIMIT;
	$sub_real_ids = array( $shared_private_id, $wiki_shared_leaf, $shared_db_id );
	$sub_exact    = array_merge( range( 900001, 900000 + $shared_limit - count( $sub_real_ids ) ), $sub_real_ids );
	mcp_assert( $shared_limit === count( array_unique( $sub_exact ) ), '#561 constructed exact shared-ID cap distinct entries for subscriber' );
	update_user_option( 3, 'wp_mem_shared_pages', $sub_exact );

	wp_set_current_user( 3 );
	list( $sub_exact_search, $sub_exact_stats ) = $measure_scan(
		static fn() => mcp_call( 'search-workspace', array( 'q' => 'token561shared', 'limit' => 25 ) )
	);
	$sub_exact_result_ids = array_map( static fn( $r ) => (int) ( $r['objectId'] ?? 0 ), $sub_exact_search['results'] ?? array() );
	mcp_assert( in_array( $shared_private_id, $sub_exact_result_ids, true ), '#561 exact shared-ID boundary finds authorized shared page' );
	mcp_assert( empty( array_intersect( $private_page_ids, array_keys( $sub_exact_stats->post_ids ) ) ), '#561 exact shared-ID boundary still narrows SQL and skips unshared private pages' );

	// 6b. > 5,000 overflow for Subscriber: 5,001 stale/denied IDs precede the real authorized IDs beyond the cutoff.
	$sub_overflow = array_merge(
		array( $private_page_ids[0], $hidden_rec_id, $wiki_hidden_leaf ),
		range( 910001, 914998 ),
		$sub_real_ids
	);
	mcp_assert( count( array_unique( $sub_overflow ) ) > 5000, '#561 constructed >5,000 distinct shared IDs with real IDs past cutoff' );
	update_user_option( 3, 'wp_mem_shared_pages', $sub_overflow );

	$sub_ov_search = mcp_call( 'search-workspace', array( 'limit' => 50 ) );
	$sub_ov_ids    = array_map( static fn( $r ) => (int) ( $r['objectId'] ?? 0 ), $sub_ov_search['results'] ?? array() );
	mcp_assert( in_array( $shared_private_id, $sub_ov_ids, true ), '#561 subscriber search finds authorized page past 5,000-ID cutoff' );
	mcp_assert( ! in_array( $shared_rec_id, $sub_ov_ids, true ), '#561 subscriber search hides workspace records even past the 5,000-ID cutoff' );
	mcp_assert( empty( array_intersect( $private_page_ids, $sub_ov_ids ) ), '#561 subscriber overflow fallback never exposes denied/stale private pages' );
	mcp_assert( ! in_array( $hidden_rec_id, $sub_ov_ids, true ), '#561 subscriber overflow fallback never exposes private records' );

	$sub_ov_tree     = mcp_call( 'get-tree', array() );
	$sub_ov_tree_ids = array_map( static fn( $p ) => (int) $p['id'], $sub_ov_tree['pages'] ?? array() );
	mcp_assert( in_array( $shared_private_id, $sub_ov_tree_ids, true ), '#561 subscriber tree includes authorized page past 5,000-ID cutoff' );
	mcp_assert( empty( array_intersect( $private_page_ids, $sub_ov_tree_ids ) ), '#561 subscriber tree overflow fallback never exposes denied private pages' );

	$sub_ov_wiki     = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_home_id ) );
	$sub_ov_wiki_ids = array_map( static fn( $item ) => (int) $item['id'], $sub_ov_wiki['items'] ?? array() );
	mcp_assert( in_array( $wiki_shared_leaf, $sub_ov_wiki_ids, true ), '#561 subscriber wiki Home finds shared leaf past 5,000-ID cutoff under private folder' );
	mcp_assert( ! in_array( $wiki_hidden_leaf, $sub_ov_wiki_ids, true ) && ! in_array( $wiki_private_folder, $sub_ov_wiki_ids, true ), '#561 subscriber wiki overflow fallback never exposes hidden wiki pages' );

	$sub_ov_matches     = mcp_call( 'find-capture-matches', array( 'kind' => 'note', 'title' => 'Granted 561 Memo' ) );
	$sub_ov_match_ids   = array_map( static fn( $m ) => (int) $m['id'], $sub_ov_matches['matches'] ?? array() );
	mcp_assert( in_array( $shared_private_id, $sub_ov_match_ids, true ), '#561 subscriber capture matches finds authorized page past 5,000-ID cutoff' );
	mcp_assert( empty( array_intersect( $private_page_ids, $sub_ov_match_ids ) ), '#561 subscriber capture matches overflow fallback excludes denied pages' );

	// Verify scan limits remain strictly enforced even during >5,000 overflow fallback,
	// and that wiki Home overflow fallback still finds granted leaves despite 75+ unshared pages.
	add_filter( 'wp_mem_workspace_posts_batch_size', $cap_batch, 99 );
	add_filter( 'wp_mem_workspace_posts_max_batches', $cap_max, 99 );
	try {
		list( , $sub_ov_capped ) = $measure_scan( static fn() => mcp_call( 'get-tree', array() ) );
		mcp_assert( 0 === $sub_ov_capped->unbounded_queries, '#561 subscriber overflow fallback still executes zero -1 queries' );
		mcp_assert( count( $sub_ov_capped->post_ids ) <= 8, '#561 subscriber overflow fallback strictly obeys bounded scan cap' );

		$sub_ov_wiki_capped     = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_home_id ) );
		$sub_ov_wiki_capped_ids = array_map( static fn( $item ) => (int) $item['id'], $sub_ov_wiki_capped['items'] ?? array() );
		mcp_assert( in_array( $wiki_shared_leaf, $sub_ov_wiki_capped_ids, true ), '#561 tightly capped wiki Home overflow fallback filters to granted pages and still finds shared wiki leaf' );
	} finally {
		remove_filter( 'wp_mem_workspace_posts_batch_size', $cap_batch, 99 );
		remove_filter( 'wp_mem_workspace_posts_max_batches', $cap_max, 99 );
	}

	// 6c. > 5,000 overflow for Scoped Guest: authorized ID past cutoff is found while public/internal/private/record items remain hidden.
	wp_set_current_user( 1 );
	mcp_call( 'grant-page-access', array( 'pageId' => $wiki_home_id, 'userId' => $guest_id, 'level' => 'view' ) );
	mcp_call( 'grant-page-access', array( 'pageId' => $wiki_shared_leaf, 'userId' => $guest_id, 'level' => 'view' ) );

	$guest_overflow = array_merge(
		array( $public_page_id, $internal_page_id, $private_page_ids[0], $shared_rec_id, $hidden_rec_id, $wiki_public_child, $wiki_hidden_leaf ),
		range( 920001, 924995 ),
		array( $shared_private_id, $wiki_home_id, $wiki_shared_leaf )
	);
	mcp_assert( count( array_unique( $guest_overflow ) ) > 5000, '#561 constructed >5,000 distinct shared IDs for scoped guest with real IDs past cutoff' );
	update_user_option( $guest_id, 'wp_mem_shared_pages', $guest_overflow );

	wp_set_current_user( $guest_id );
	$guest_ov_search = mcp_call( 'search-workspace', array( 'limit' => 50 ) );
	$guest_ov_ids    = array_map( static fn( $r ) => (int) ( $r['objectId'] ?? 0 ), $guest_ov_search['results'] ?? array() );
	sort( $guest_ov_ids );
	$expected_guest_ids = array( $shared_private_id, $wiki_home_id, $wiki_shared_leaf );
	sort( $expected_guest_ids );
	mcp_assert( $expected_guest_ids === $guest_ov_ids, '#561 scoped guest overflow fallback returns only authorized IDs past cutoff and exposes no other pages or records' );

	$guest_ov_tree     = mcp_call( 'get-tree', array() );
	$guest_ov_tree_ids = array_map( static fn( $p ) => (int) $p['id'], $guest_ov_tree['pages'] ?? array() );
	sort( $guest_ov_tree_ids );
	mcp_assert( $expected_guest_ids === $guest_ov_tree_ids, '#561 scoped guest tree overflow fallback never broadens visibility to public/internal/private/stale IDs' );

	$guest_ov_wiki     = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_home_id ) );
	$guest_ov_wiki_ids = array_map( static fn( $item ) => (int) $item['id'], $guest_ov_wiki['items'] ?? array() );
	mcp_assert( array( $wiki_shared_leaf ) === $guest_ov_wiki_ids, '#561 scoped guest wiki Home overflow fallback returns only granted leaf past cutoff and hides unshared public/private pages' );

	add_filter( 'wp_mem_workspace_posts_batch_size', $cap_batch, 99 );
	add_filter( 'wp_mem_workspace_posts_max_batches', $cap_max, 99 );
	try {
		list( , $guest_ov_tree_capped ) = $measure_scan( static fn() => mcp_call( 'get-tree', array() ) );
		mcp_assert( 0 === $guest_ov_tree_capped->unbounded_queries, '#561 scoped guest tree overflow fallback executes zero -1 queries' );
		mcp_assert( count( $guest_ov_tree_capped->post_ids ) <= 8, '#561 scoped guest tree overflow fallback strictly obeys bounded scan cap' );

		list( , $guest_ov_search_capped ) = $measure_scan( static fn() => mcp_call( 'search-workspace', array( 'limit' => 25 ) ) );
		mcp_assert( 0 === $guest_ov_search_capped->unbounded_queries, '#561 scoped guest search overflow fallback executes zero -1 queries' );
		// Search scans at most 8 documents + at most 8 databases on empty recovery (never the 100+ workspace rows).
		mcp_assert( count( $guest_ov_search_capped->post_ids ) <= 16, '#561 scoped guest search overflow fallback strictly obeys bounded scan cap' );
	} finally {
		remove_filter( 'wp_mem_workspace_posts_batch_size', $cap_batch, 99 );
		remove_filter( 'wp_mem_workspace_posts_max_batches', $cap_max, 99 );
	}
} finally {
	update_user_option( 3, 'wp_mem_shared_pages', is_array( $sub_saved_shared ) ? $sub_saved_shared : array() );
	update_user_option( $guest_id, 'wp_mem_shared_pages', is_array( $guest_saved_shared ) ? $guest_saved_shared : array() );
}
