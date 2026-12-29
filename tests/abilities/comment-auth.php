<?php
/** #555 #556 #557 — comment and private-note authorization on queries, REST, counts, and Abilities/MCP. */
defined( 'ABSPATH' ) || exit;

$rest_call = static function ( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $route );
	if ( in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}
	return rest_do_request( $request );
};

$rest_total = static function ( WP_REST_Response $response ): int {
	$headers = $response->get_headers();
	return (int) ( $headers['X-WP-Total'] ?? -1 );
};

wp_set_current_user( 1 );

// Create a contributor (has edit_posts, not edit_others_pages) for #555 collection tests.
$contrib_id = wp_insert_user(
	array(
		'user_login' => 'comment-auth-contrib',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'comment-auth-contrib@example.test',
		'role'       => 'contributor',
	)
);
mcp_assert( is_int( $contrib_id ) && $contrib_id > 0, 'Created contributor fixture user.' );

// Create a scoped guest user (subscriber + guest marker, no database access).
$scoped_guest_id = wp_insert_user(
	array(
		'user_login' => 'comment-auth-guest',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'comment-auth-guest@example.test',
		'role'       => 'subscriber',
	)
);
mcp_assert( is_int( $scoped_guest_id ) && $scoped_guest_id > 0, 'Created scoped guest fixture user.' );
update_user_option( $scoped_guest_id, WP_MEM_GUEST_ACCOUNT_OPTION, 1, false );

// =========================================================================
// #555 — Former editors cannot read private notes or reactions via comments REST
// =========================================================================
$priv_page = wp_insert_post(
	array(
		'post_type'      => 'page',
		'post_status'    => 'private',
		'post_title'     => 'Private Note Target 555',
		'post_content'   => '<!-- wp:paragraph --><p>Private body.</p><!-- /wp:paragraph -->',
		'post_author'    => 1,
		'comment_status' => 'open',
	)
);
$internal_page = wp_insert_post(
	array(
		'post_type'      => 'page',
		'post_status'    => 'private',
		'post_title'     => 'Internal Note Target 555',
		'post_content'   => '<!-- wp:paragraph --><p>Internal body.</p><!-- /wp:paragraph -->',
		'post_author'    => 1,
		'comment_status' => 'open',
		'meta_input'     => array( '_wp_mem_audience' => 'internal' ),
	)
);
$public_page = wp_insert_post(
	array(
		'post_type'      => 'page',
		'post_status'    => 'publish',
		'post_title'     => 'Public Note Target 555',
		'post_content'   => '<!-- wp:paragraph --><p>Public body.</p><!-- /wp:paragraph -->',
		'post_author'    => 1,
		'comment_status' => 'open',
		'wp_mem_public'  => true,
	)
);

// Grant Subscriber (ID 3) edit on all three pages and create core notes via Abilities/MCP.
$sub_notes = array();
foreach ( array( 'private' => $priv_page, 'internal' => $internal_page, 'public' => $public_page ) as $kind => $pid ) {
	wp_set_current_user( 1 );
	$granted  = mcp_call( 'grant-page-access', array( 'pageId' => $pid, 'userId' => 3, 'level' => 'edit' ) );
	$grant_id = '';
	foreach ( (array) ( $granted['grants'] ?? array() ) as $grant ) {
		if ( 3 === (int) ( $grant['userId'] ?? 0 ) ) {
			$grant_id = (string) ( $grant['id'] ?? '' );
		}
	}
	mcp_assert( '' !== $grant_id, "#555 granted edit to subscriber on {$kind} page." );

	wp_set_current_user( 3 );
	$created  = mcp_call( 'add-note', array( 'pageId' => $pid, 'content' => "Private editorial note on {$kind} 555" ) );
	$note_cid = wp_mem_core_notes_parse_id( (string) ( $created['noteId'] ?? '' ) );
	mcp_assert( $note_cid > 0, "#555 created core note on {$kind} page." );

	// Add a core reaction authored by subscriber on the note.
	$reaction_cid = (int) wp_insert_comment(
		array(
			'comment_post_ID'  => $pid,
			'comment_parent'   => $note_cid,
			'user_id'          => 3,
			'comment_author'   => 'reader',
			'comment_content'  => '1f44d',
			'comment_type'     => 'reaction',
			'comment_approved' => 1,
		)
	);
	mcp_assert( $reaction_cid > 0, "#555 inserted reaction on {$kind} note." );

	$sub_notes[ $kind ] = array(
		'page_id'      => $pid,
		'grant_id'     => $grant_id,
		'note_cid'     => $note_cid,
		'reaction_cid' => $reaction_cid,
	);
}

// Add a _wp_mem_private reply authored by subscriber on the public page.
$private_meta_cid = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $public_page,
		'user_id'          => 3,
		'comment_author'   => 'reader',
		'comment_content'  => 'Restored private comment 555',
		'comment_type'     => 'comment',
		'comment_approved' => 1,
	)
);
update_comment_meta( $private_meta_cid, '_wp_mem_private', '1' );

// Active editor (Admin ID 1) can read all notes and reactions via WP core REST.
wp_set_current_user( 1 );
foreach ( $sub_notes as $kind => $info ) {
	$admin_item = $rest_call( 'GET', '/wp/v2/comments/' . $info['note_cid'] );
	mcp_assert( 200 === $admin_item->get_status(), "#555 active editor reads {$kind} core note via REST." );
	$admin_list = $rest_call( 'GET', '/wp/v2/comments', array( 'post' => $info['page_id'], 'type' => 'note', 'status' => 'hold' ) );
	mcp_assert( 200 === $admin_list->get_status() && 1 === $rest_total( $admin_list ), "#555 active editor lists {$kind} notes with accurate total." );
}

// Downgrade subscriber to view, then revoke completely: notes, reactions, and private comments must be denied on REST and Abilities.
foreach ( $sub_notes as $kind => $info ) {
	wp_set_current_user( 1 );
	mcp_call( 'update-page-grant', array( 'pageId' => $info['page_id'], 'grantId' => $info['grant_id'], 'level' => 'view' ) );

	wp_set_current_user( 3 );
	$disc = mcp_call( 'get-discussions', array( 'pageId' => $info['page_id'] ) );
	mcp_assert( empty( $disc['notes'] ), "#555 downgraded subscriber sees no notes in get-discussions ({$kind})." );
	mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $info['note_cid'] )->get_status(), "#555 downgraded subscriber denied GET /wp/v2/comments/{noteId} ({$kind})." );
	mcp_assert( 403 === $rest_call( 'HEAD', '/wp/v2/comments/' . $info['note_cid'] )->get_status(), "#555 downgraded subscriber denied HEAD /wp/v2/comments/{noteId} ({$kind})." );
	mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $info['reaction_cid'] )->get_status(), "#555 downgraded subscriber denied GET /wp/v2/comments/{reactionId} ({$kind})." );

	wp_set_current_user( 1 );
	mcp_call( 'revoke-page-grant', array( 'pageId' => $info['page_id'], 'grantId' => $info['grant_id'] ) );

	wp_set_current_user( 3 );
	mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $info['note_cid'] )->get_status(), "#555 revoked subscriber denied GET /wp/v2/comments/{noteId} ({$kind})." );
	mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $info['reaction_cid'] )->get_status(), "#555 revoked subscriber denied GET /wp/v2/comments/{reactionId} ({$kind})." );
	if ( 'private' === $kind ) {
		mcp_denied( 'get-discussions', array( 'pageId' => $info['page_id'] ), 403 );
	}
}

// Subscriber also cannot read or list _wp_mem_private comment after losing edit access on public_page.
wp_set_current_user( 3 );
mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $private_meta_cid )->get_status(), '#555 former editor denied _wp_mem_private comment by ID.' );
$sub_pub_coll = $rest_call( 'GET', '/wp/v2/comments', array( 'post' => $public_page ) );
mcp_assert( 200 === $sub_pub_coll->get_status() && 0 === count( $sub_pub_coll->get_data() ) && 0 === $rest_total( $sub_pub_coll ), '#555 _wp_mem_private comment excluded from collection body and total.' );

// Anonymous caller gets 401 for private note by ID.
wp_set_current_user( 0 );
mcp_assert( 401 === $rest_call( 'GET', '/wp/v2/comments/' . $sub_notes['public']['note_cid'] )->get_status(), '#555 anonymous visitor gets 401 for core note.' );

// Contributor (has edit_posts) loses access to revoked note on Admin's page in both item AND collection (and X-WP-Total), while keeping notes on own editable draft.
wp_set_current_user( 1 );
$c_granted  = mcp_call( 'grant-page-access', array( 'pageId' => $priv_page, 'userId' => $contrib_id, 'level' => 'edit' ) );
$c_grant_id = '';
foreach ( (array) ( $c_granted['grants'] ?? array() ) as $grant ) {
	if ( $contrib_id === (int) ( $grant['userId'] ?? 0 ) ) {
		$c_grant_id = (string) ( $grant['id'] ?? '' );
	}
}
wp_set_current_user( $contrib_id );
$c_note_created = mcp_call( 'add-note', array( 'pageId' => $priv_page, 'content' => 'Contributor revoked note 555' ) );
$c_note_cid     = wp_mem_core_notes_parse_id( (string) ( $c_note_created['noteId'] ?? '' ) );
mcp_assert( $c_note_cid > 0, '#555 contributor created core note while granted edit.' );

// Own editable draft post with a note that Contributor SHOULD still see and count.
$own_draft = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'Contributor Own Draft 555',
		'post_content' => '<!-- wp:paragraph --><p>Draft text.</p><!-- /wp:paragraph -->',
		'post_author'  => $contrib_id,
	)
);
$own_note_cid = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $own_draft,
		'user_id'          => $contrib_id,
		'comment_author'   => 'comment-auth-contrib',
		'comment_content'  => 'Own draft editorial note 555',
		'comment_type'     => 'note',
		'comment_approved' => 0,
	)
);

wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', array( 'pageId' => $priv_page, 'grantId' => $c_grant_id ) );

wp_set_current_user( $contrib_id );
mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $c_note_cid )->get_status(), '#555 revoked contributor denied note by ID.' );
mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments', array( 'post' => $priv_page, 'type' => 'note', 'status' => 'hold' ) )->get_status(), '#555 revoked contributor denied post-scoped note collection.' );
$c_coll = $rest_call( 'GET', '/wp/v2/comments', array( 'type' => 'note', 'status' => 'hold' ) );
mcp_assert( 200 === $c_coll->get_status(), '#555 contributor can still query editable notes collection.' );
$c_coll_ids = array_map( 'intval', array_column( $c_coll->get_data(), 'id' ) );
mcp_assert( array( $own_note_cid ) === $c_coll_ids, '#555 contributor note collection returns only editable draft note, never revoked note.' );
mcp_assert( 1 === $rest_total( $c_coll ), '#555 contributor note collection X-WP-Total counts only editable notes.' );
$c_head = $rest_call( 'HEAD', '/wp/v2/comments', array( 'type' => 'note', 'status' => 'hold' ) );
mcp_assert( 200 === $c_head->get_status() && 1 === $rest_total( $c_head ), '#555 contributor HEAD note collection X-WP-Total counts only editable notes.' );
$c_all = $rest_call( 'GET', '/wp/v2/comments', array( 'type' => 'all', 'status' => 'hold' ) );
$c_all_ids = array_map( 'intval', array_column( $c_all->get_data(), 'id' ) );
mcp_assert( ! in_array( $c_note_cid, $c_all_ids, true ) && in_array( $own_note_cid, $c_all_ids, true ), '#555 type=all excludes revoked note while preserving editable note.' );
mcp_assert( 1 === $rest_total( $c_all ), '#555 type=all X-WP-Total excludes revoked and non-editable notes.' );

// Multi-post note query mixing an editable post and a readable non-editable post returns only the editable post's notes.
$c_multi = $rest_call( 'GET', '/wp/v2/comments', array( 'post' => array( $own_draft, $public_page ), 'type' => 'note', 'status' => 'hold' ) );
mcp_assert( 200 === $c_multi->get_status(), '#555 multi-post note collection keeps editable post instead of rejecting wholesale.' );
$c_multi_ids = array_map( 'intval', array_column( $c_multi->get_data(), 'id' ) );
mcp_assert( array( $own_note_cid ) === $c_multi_ids && 1 === $rest_total( $c_multi ), '#555 multi-post note collection returns and counts only editable post notes.' );

// Post-scoped type=all on a readable non-editable page returns ordinary comments (none yet here) without rejecting wholesale or leaking private notes.
$c_pub_all = $rest_call( 'GET', '/wp/v2/comments', array( 'post' => $public_page, 'type' => 'all', 'status' => array( 'hold', 'approve' ) ) );
mcp_assert( 200 === $c_pub_all->get_status() && array() === $c_pub_all->get_data() && 0 === $rest_total( $c_pub_all ), '#555 post-scoped type=all on readable non-editable page excludes private notes and _wp_mem_private comments.' );

// =========================================================================
// #556 & #557 — Logged-in comment queries and REST totals enforce record/DB access
// =========================================================================
wp_set_current_user( 1 );

// 1. Private database with a published (workspace) record and an approved comment.
$priv_db_id = (int) mcp_call( 'create-database', array( 'title' => 'Private Acquisition DB 556', 'visibility' => 'private' ) )['database']['id'];
$priv_db_rec_id = (int) mcp_call( 'create-record', array( 'databaseId' => $priv_db_id, 'title' => 'Target Acme 556', 'visibility' => 'workspace' ) )['record']['id'];
wp_update_post( array( 'ID' => $priv_db_rec_id, 'comment_status' => 'open' ) );
$priv_db_rec_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $priv_db_rec_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Secret acquisition terms 556',
		'comment_approved' => 1,
	)
);
// Also a direct comment on the private wp_mem_db post itself.
$priv_db_direct_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $priv_db_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Direct DB comment 556',
		'comment_approved' => 1,
	)
);
// Private record inside the private database (never inherited by DB view grant).
$priv_db_priv_rec_id = (int) mcp_call( 'create-record', array( 'databaseId' => $priv_db_id, 'title' => 'Secret Subrow 556', 'visibility' => 'private' ) )['record']['id'];
wp_update_post( array( 'ID' => $priv_db_priv_rec_id, 'comment_status' => 'open' ) );
$priv_db_priv_rec_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $priv_db_priv_rec_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Confidential row comment 556',
		'comment_approved' => 1,
	)
);

// 2. Workspace (published) database with one workspace record (readable by site members, NOT by guests or scoped guests) and one private record.
$ws_db_id = (int) mcp_call( 'create-database', array( 'title' => 'Team Workspace DB 556', 'visibility' => 'workspace' ) )['database']['id'];
$ws_rec_id = (int) mcp_call( 'create-record', array( 'databaseId' => $ws_db_id, 'title' => 'Shared Sprint Task 556', 'visibility' => 'workspace' ) )['record']['id'];
wp_update_post( array( 'ID' => $ws_rec_id, 'comment_status' => 'open' ) );
$ws_rec_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $ws_rec_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Shared workspace task comment 556',
		'comment_approved' => 1,
	)
);
$ws_priv_rec_id = (int) mcp_call( 'create-record', array( 'databaseId' => $ws_db_id, 'title' => 'Private HR Task 556', 'visibility' => 'private' ) )['record']['id'];
wp_update_post( array( 'ID' => $ws_priv_rec_id, 'comment_status' => 'open' ) );
$ws_priv_rec_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $ws_priv_rec_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Private HR comment 556',
		'comment_approved' => 1,
	)
);

// 3. Public page comment (readable by everyone including guests).
$public_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $public_page,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Public welcome comment 556',
		'comment_approved' => 1,
	)
);

// Mixed type=all on readable non-editable public page returns the ordinary comment while excluding private notes and _wp_mem_private comments.
wp_set_current_user( $contrib_id );
$c_pub_mixed = $rest_call( 'GET', '/wp/v2/comments', array( 'post' => $public_page, 'type' => 'all', 'status' => array( 'hold', 'approve' ) ) );
mcp_assert( 200 === $c_pub_mixed->get_status() && array( $public_comment ) === array_map( 'intval', array_column( $c_pub_mixed->get_data(), 'id' ) ) && 1 === $rest_total( $c_pub_mixed ), '#555 mixed type=all returns readable ordinary comment and excludes private note and _wp_mem_private comment.' );

// Guest baseline: sees ONLY the public comment in get_comments, count, and REST.
wp_set_current_user( 0 );
$guest_recent = array_map( 'intval', get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) ) );
mcp_assert( array( $public_comment ) === $guest_recent, '#556 guest recent comments exclude all record and DB comments.' );
mcp_assert( 1 === (int) get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'count' => true ) ), '#556 guest recent comment count excludes all records.' );
$guest_rest       = $rest_call( 'GET', '/wp/v2/comments' );
$guest_rest_ids   = array_map( 'intval', array_column( $guest_rest->get_data(), 'id' ) );
$guest_rest_total = $rest_total( $guest_rest );
mcp_assert( array( $public_comment ) === $guest_rest_ids, '#557 guest REST body contains only public comment.' );
mcp_assert( 401 === $rest_call( 'GET', '/wp/v2/comments/' . $priv_db_rec_comment )->get_status(), '#556 guest denied private record comment by ID.' );

// Subscriber (ID 3, site member without private DB grant):
// Sees public comment + workspace-DB published record comment; NEVER sees private-DB or private-record comments or counts!
wp_set_current_user( 3 );
$sub_recent = array_map( 'intval', get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) ) );
mcp_assert( in_array( $public_comment, $sub_recent, true ) && in_array( $ws_rec_comment, $sub_recent, true ), '#556 subscriber recent comments include readable public and workspace record comments.' );
mcp_assert( ! in_array( $priv_db_rec_comment, $sub_recent, true ), '#556 subscriber recent comments exclude inaccessible private-DB record comment.' );
mcp_assert( ! in_array( $priv_db_direct_comment, $sub_recent, true ), '#556 subscriber recent comments exclude inaccessible private DB comment.' );
mcp_assert( ! in_array( $ws_priv_rec_comment, $sub_recent, true ), '#556 subscriber recent comments exclude private record comment.' );
mcp_assert( 2 === (int) get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'count' => true ) ), '#556 subscriber recent comment count excludes inaccessible record comments.' );
mcp_assert( array() === get_comments( array( 'post_id' => $priv_db_rec_id, 'status' => 'approve', 'fields' => 'ids' ) ), '#556 subscriber post_id query on unreadable record returns empty.' );
mcp_assert( 0 === (int) get_comments( array( 'post_id' => $priv_db_rec_id, 'status' => 'approve', 'count' => true ) ), '#556 subscriber post_id count on unreadable record returns 0.' );
mcp_denied( 'get-discussions', array( 'pageId' => $priv_db_rec_id ), 403 );
mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $priv_db_rec_comment )->get_status(), '#556 subscriber denied inaccessible record comment by ID.' );

$sub_rest       = $rest_call( 'GET', '/wp/v2/comments' );
$sub_rest_ids   = array_map( 'intval', array_column( $sub_rest->get_data(), 'id' ) );
$sub_rest_total = $rest_total( $sub_rest );
mcp_assert( in_array( $public_comment, $sub_rest_ids, true ) && in_array( $ws_rec_comment, $sub_rest_ids, true ), '#557 subscriber REST body includes readable comments.' );
mcp_assert( ! in_array( $priv_db_rec_comment, $sub_rest_ids, true ) && ! in_array( $priv_db_priv_rec_comment, $sub_rest_ids, true ) && ! in_array( $ws_priv_rec_comment, $sub_rest_ids, true ), '#557 subscriber REST body excludes unreadable record comments.' );
mcp_assert( ( $guest_rest_total + 1 ) === $sub_rest_total, '#557 subscriber X-WP-Total adds only the 1 readable workspace record comment, never unreadable private-DB or private-record comments.' );

// HEAD and out-of-bounds page fallback report the exact same filtered X-WP-Total.
$sub_head = $rest_call( 'HEAD', '/wp/v2/comments' );
mcp_assert( $sub_rest_total === $rest_total( $sub_head ), '#557 HEAD /wp/v2/comments X-WP-Total excludes unreadable record comments.' );
$sub_oob = $rest_call( 'GET', '/wp/v2/comments', array( 'page' => 50 ) );
mcp_assert( $sub_rest_total === $rest_total( $sub_oob ), '#557 out-of-bounds pagination X-WP-Total excludes unreadable record comments.' );

// Scoped guest without any DB grant cannot see even workspace-DB published record comments in get_comments().
wp_set_current_user( $scoped_guest_id );
$scoped_recent = array_map( 'intval', get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) ) );
mcp_assert( ! in_array( $ws_rec_comment, $scoped_recent, true ) && ! in_array( $priv_db_rec_comment, $scoped_recent, true ), '#556 scoped guest without DB grant sees no record comments.' );

// Grant Subscriber view access to the private database via Abilities/MCP:
// Published record comment becomes visible and counted; private record in that DB stays hidden.
wp_set_current_user( 1 );
$db_granted  = mcp_call( 'grant-page-access', array( 'pageId' => $priv_db_id, 'userId' => 3, 'level' => 'view' ) );
$db_grant_id = '';
foreach ( (array) ( $db_granted['grants'] ?? array() ) as $grant ) {
	if ( 3 === (int) ( $grant['userId'] ?? 0 ) ) {
		$db_grant_id = (string) ( $grant['id'] ?? '' );
	}
}
mcp_assert( '' !== $db_grant_id, '#556 granted subscriber view on private DB.' );

// Also insert a comment authored BY subscriber on the private-DB record so we verify post-revocation author checks too.
$sub_authored_rec_comment = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $priv_db_rec_id,
		'user_id'          => 3,
		'comment_author'   => 'reader',
		'comment_content'  => 'Subscriber comment while granted 556',
		'comment_approved' => 1,
	)
);

wp_set_current_user( 3 );
$sub_after_grant_recent = array_map( 'intval', get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) ) );
mcp_assert( in_array( $priv_db_rec_comment, $sub_after_grant_recent, true ) && in_array( $sub_authored_rec_comment, $sub_after_grant_recent, true ), '#556 granted subscriber sees readable private-DB published record comments.' );
mcp_assert( ! in_array( $priv_db_priv_rec_comment, $sub_after_grant_recent, true ), '#556 DB view grant still hides private record comments.' );
$sub_after_grant_rest = $rest_call( 'GET', '/wp/v2/comments' );
mcp_assert( ( $sub_rest_total + 2 ) === $rest_total( $sub_after_grant_rest ), '#557 X-WP-Total reflects newly readable record comments (and still excludes private record and DB comments).' );
$sub_disc = mcp_call( 'get-discussions', array( 'pageId' => $priv_db_rec_id ) );
mcp_assert( 2 === count( $sub_disc['comments'] ?? array() ), '#556 granted subscriber reads record discussions via Abilities/MCP.' );
$record_batch     = array( 'post__in' => array( $priv_db_rec_id ), 'post_type' => get_post_type( $priv_db_rec_id ) );
$granted_comments = iterator_to_array( wp_mem_commands_search_comments( $record_batch ), false );
mcp_assert( 2 === count( $granted_comments ), '#556 bounded search includes both comments while the grant is active.' );

// Revoke Subscriber's DB grant: both Admin's and Subscriber's own record comments immediately vanish from queries, REST body, and X-WP-Total (verifying cache isolation too).
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', array( 'pageId' => $priv_db_id, 'grantId' => $db_grant_id ) );

wp_set_current_user( 3 );
$sub_revoked_recent = array_map( 'intval', get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) ) );
mcp_assert( ! in_array( $priv_db_rec_comment, $sub_revoked_recent, true ) && ! in_array( $sub_authored_rec_comment, $sub_revoked_recent, true ), '#556 revoked subscriber immediately loses record comments in get_comments (no cache leak).' );
$sub_revoked_rest = $rest_call( 'GET', '/wp/v2/comments' );
$sub_revoked_ids  = array_map( 'intval', array_column( $sub_revoked_rest->get_data(), 'id' ) );
mcp_assert( ! in_array( $priv_db_rec_comment, $sub_revoked_ids, true ) && ! in_array( $sub_authored_rec_comment, $sub_revoked_ids, true ), '#557 revoked subscriber loses even self-authored record comments in REST collection.' );
mcp_assert( $sub_rest_total === $rest_total( $sub_revoked_rest ), '#557 revoked subscriber X-WP-Total drops immediately back to baseline.' );
mcp_assert( 403 === $rest_call( 'GET', '/wp/v2/comments/' . $sub_authored_rec_comment )->get_status(), '#556 revoked subscriber denied self-authored record comment by ID.' );
mcp_denied( 'get-discussions', array( 'pageId' => $priv_db_rec_id ), 403 );

// A nested core query must still check access while the search retrieves candidate IDs.
$nested_ids    = null;
$nested_lookup = static function ( $query ) use ( &$nested_ids, $priv_db_rec_id ): void {
	if ( isset( wp_mem_commands_comment_batches()[ $query ] ) ) {
		$nested_ids = get_comments( array( 'post_id' => $priv_db_rec_id, 'fields' => 'ids', 'status' => 'approve' ) );
	}
};
add_action( 'pre_get_comments', $nested_lookup, 99 );
try {
	$revoked_comments = iterator_to_array( wp_mem_commands_search_comments( $record_batch ), false );
} finally {
	remove_action( 'pre_get_comments', $nested_lookup, 99 );
}
mcp_assert( array() === $nested_ids, '#556 a nested core query cannot inherit the search permission deferral.' );
mcp_assert( array() === $revoked_comments, '#556 bounded search rechecks access to cached candidates immediately after revocation.' );

// Admin still sees and counts all readable record comments.
wp_set_current_user( 1 );
$admin_recent = array_map( 'intval', get_comments( array( 'post_status' => 'publish', 'status' => 'approve', 'fields' => 'ids' ) ) );
mcp_assert( in_array( $priv_db_rec_comment, $admin_recent, true ) && in_array( $ws_rec_comment, $admin_recent, true ), '#556 admin retains full readable record comments.' );
$admin_rest = $rest_call( 'GET', '/wp/v2/comments' );
$admin_ids  = array_map( 'intval', array_column( $admin_rest->get_data(), 'id' ) );
mcp_assert( in_array( $priv_db_rec_comment, $admin_ids, true ) && in_array( $priv_db_priv_rec_comment, $admin_ids, true ), '#557 admin REST collection includes all readable record comments.' );
mcp_assert( $rest_total( $admin_rest ) >= count( $admin_ids ), '#557 admin X-WP-Total stays consistent with visible comments.' );

// Legacy page records must enter the exclusion list even when the viewer cannot list the pages.
$legacy_ids      = array();
$legacy_comments = array();
foreach ( array( 'private', 'draft', 'trash' ) as $legacy_status ) {
	$legacy_id = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => $legacy_status,
			'post_title'  => 'Legacy record ' . $legacy_status,
			'post_author' => 1,
			'meta_input'  => array( '_wp_mem_db' => $priv_db_id ),
		)
	);
	mcp_assert( $legacy_id > 0 && $legacy_status === get_post_status( $legacy_id ), '#556 created legacy ' . $legacy_status . ' page.' );
	$legacy_ids[]      = $legacy_id;
	$legacy_comments[] = wp_insert_comment(
		array(
			'comment_post_ID'  => $legacy_id,
			'comment_content'  => 'Legacy ' . $legacy_status . ' discussion',
			'comment_approved' => 1,
		)
	);
}
mcp_assert( 3 === count( array_filter( $legacy_comments ) ), '#556 created comments on all three hidden records.' );
foreach ( array( 0 => $guest_rest_total, 3 => $sub_rest_total ) as $viewer => $baseline_total ) {
	wp_set_current_user( $viewer );
	mcp_assert( ! array_diff( $legacy_ids, wp_mem_record_commented_post_ids() ), '#556 discovery includes private, draft and trashed legacy pages for viewer ' . $viewer );
	$recent_ids = get_comments( array( 'status' => 'approve', 'fields' => 'ids' ) );
	mcp_assert( in_array( $public_comment, array_map( 'intval', $recent_ids ), true ) && ! array_intersect( $legacy_comments, $recent_ids ), '#556 unscoped comments exclude hidden legacy records for viewer ' . $viewer );
	$collection = $rest_call( 'GET', '/wp/v2/comments' );
	mcp_assert( 200 === $collection->get_status() && ! array_intersect( $legacy_comments, array_column( $collection->get_data(), 'id' ) ), '#557 REST excludes hidden legacy comments for viewer ' . $viewer );
	mcp_assert( $baseline_total === $rest_total( $collection ), '#557 hidden legacy comments leave X-WP-Total unchanged for viewer ' . $viewer );
}
wp_set_current_user( 1 );
