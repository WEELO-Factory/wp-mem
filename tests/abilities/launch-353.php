<?php
/**
 * Integration tests for #353: Enforce read, comment, edit and manage access
 * consistently across pages, associated files, database views and records,
 * search, and exports via WordPress Abilities REST and MCP adapter.
 *
 * @package wp-mem
 */

mcp_feature( 353 );

$make_page = static function ( string $title, string $content, string $status = 'private', array $extra = array() ): int {
	$args = array_merge(
		array(
			'post_type'      => 'page',
			'post_title'     => $title,
			'post_content'   => $content,
			'post_status'    => $status,
			'post_author'    => 1,
			'comment_status' => 'open',
		),
		$extra
	);
	if ( 'publish' === $status ) {
		$args['wp_mem_public'] = true;
	}
	$id = wp_insert_post( wp_slash( $args ), true );
	mcp_assert( is_int( $id ) && $id > 0, "Failed to create fixture page: $title" );
	return $id;
};

$pdf_base64 = base64_encode(
	"%PDF-1.4\n"
	. "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
	. "2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n"
	. "3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\n"
	. "xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \n"
	. "trailer<</Size 4/Root 1 0 R>>\nstartxref\n170\n%%EOF\n"
);

$block = static fn( string $text ): string => "<!-- wp:paragraph --><p>{$text}</p><!-- /wp:paragraph -->";

// -------------------------------------------------------------------------
// 1. Discovery through Abilities REST and (when active) MCP Adapter
// -------------------------------------------------------------------------
wp_set_current_user( 1 );
$rest_names = array();
$cat_page   = 1;
do {
	$cat_req = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' );
	$cat_req->set_query_params( array( 'per_page' => 50, 'page' => $cat_page, 'category' => 'wp-mem' ) );
	$rest_catalog = rest_do_request( $cat_req );
	mcp_assert( 200 === $rest_catalog->get_status(), 'Abilities REST discovery must succeed for authenticated user' );
	foreach ( $rest_catalog->get_data() as $entry ) {
		$rest_names[] = $entry['name'];
	}
	++$cat_page;
} while ( $cat_page <= (int) ( $rest_catalog->get_headers()['X-WP-TotalPages'] ?? 1 ) );
foreach ( array( 'wp-mem/get-page-sharing', 'wp-mem/grant-page-access', 'wp-mem/update-page-grant', 'wp-mem/revoke-page-grant' ) as $slug ) {
	mcp_assert( in_array( $slug, $rest_names, true ), "Expected $slug in Abilities REST catalog" );
}

if ( function_exists( 'mcp_adapter_tool' ) ) {
	$discovered = mcp_adapter_tool( 'discover-abilities' );
	$mcp_names  = array_column( $discovered['abilities'] ?? array(), 'name' );
	mcp_assert( in_array( 'wp-mem/get-page-sharing', $mcp_names, true ), 'MCP discovery must list wp-mem/get-page-sharing' );
	mcp_assert( in_array( 'wp-mem/grant-page-access', $mcp_names, true ), 'MCP discovery must list wp-mem/grant-page-access' );
	$info = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => 'wp-mem/get-page-sharing' ) );
	mcp_assert( isset( $info['output_schema']['properties']['level'] ), 'MCP ability info exposes effective level schema' );
}

// -------------------------------------------------------------------------
// 2. Fixture objects: private page, private sibling, files, private DB & views
// -------------------------------------------------------------------------
$main_page    = $make_page( 'Perm353 Roadmap Brief', $block( 'Alpha353 visible roadmap body.' ), 'private' );
$sibling_page = $make_page( 'Perm353 Secret Sibling', $block( 'Beta353 confidential sibling body.' ), 'private' );
$locked_page  = $make_page( 'Perm353 Locked Spec', $block( 'Gamma353 password locked body.' ), 'publish', array( 'post_password' => 'vault-353' ) );
mcp_assert( 'vault-353' === get_post( $locked_page )->post_password, 'Password-protected fixture page must retain post_password' );
$trashed_page = $make_page( 'Perm353 Trashed Spec', $block( 'Delta353 trashed body.' ), 'private' );

// Attach one file to main_page and one to sibling_page; also embed sibling's file block inside main_page to verify filtering.
$main_file = mcp_call(
	'attach-file',
	array(
		'pageId' => $main_page,
		'upload' => array(
			'filename'      => 'roadmap-353-brief.pdf',
			'contentBase64' => $pdf_base64,
			'title'         => 'Roadmap Brief File',
		),
		'label'  => 'Roadmap Brief File',
	)
);
$main_att_id = (int) $main_file['attachment']['id'];

$sibling_file = mcp_call(
	'attach-file',
	array(
		'pageId' => $sibling_page,
		'upload' => array(
			'filename'      => 'secret-353-ledger.pdf',
			'contentBase64' => $pdf_base64,
			'title'         => 'Secret Ledger File',
		),
		'label'  => 'Secret Ledger File',
	)
);
$sibling_att_id  = (int) $sibling_file['attachment']['id'];
$sibling_att_url = (string) $sibling_file['attachment']['url'];

// Inject a core/file block pointing at sibling_att_id into main_page to verify every read/media/search/export surface strips it.
$main_post = get_post( $main_page );
$injected_file_block = sprintf(
	"\n\n<!-- wp:file {\"id\":%d,\"href\":\"%s\"} -->\n<div class=\"wp-block-file\"><a href=\"%s\">Secret353EmbeddedFile</a></div>\n<!-- /wp:file -->",
	$sibling_att_id,
	esc_url_raw( $sibling_att_url ),
	esc_url( $sibling_att_url )
);
wp_update_post(
	wp_slash(
		array(
			'ID'           => $main_page,
			'post_content' => $main_post->post_content . $injected_file_block,
		)
	)
);

// Create a private database with a workspace record, a private record, and an admin-only private view.
$db_created = mcp_call(
	'create-database',
	array(
		'title'      => 'Perm353 Private Tracker',
		'visibility' => 'private',
	)
);
$db_id = (int) $db_created['database']['id'];
mcp_assert( 'private' === $db_created['database']['postStatus'], 'Fixture database must be private' );

$ws_record = mcp_call(
	'create-record',
	array(
		'databaseId' => $db_id,
		'title'      => 'Perm353 Shared Task',
		'visibility' => 'workspace',
		'content'    => $block( 'SharedTask353 searchable notes.' ),
		'fields'     => array( 'status' => 'To do', 'notes' => 'WorkspaceVisibleNote353' ),
	)
);
$ws_record_id  = (int) $ws_record['record']['id'];
$ws_record_rev = (int) $ws_record['record']['revision'];

$priv_record = mcp_call(
	'create-record',
	array(
		'databaseId' => $db_id,
		'title'      => 'Perm353 Hidden Record',
		'visibility' => 'private',
		'content'    => $block( 'HiddenRecord353 secret notes.' ),
		'fields'     => array( 'status' => 'Review', 'notes' => 'PrivateHiddenNote353' ),
	)
);
$priv_record_id = (int) $priv_record['record']['id'];

$admin_priv_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $db_id,
		'name'       => 'Admin Private View 353',
		'layout'     => 'table',
		'visibility' => 'private',
	)
);
$admin_priv_view_id = (string) $admin_priv_view['view']['id'];

// Verify owner/manager sees 'manage' effective level on both page and database.
$owner_page_state = mcp_call( 'get-page-sharing', array( 'pageId' => $main_page ) );
mcp_assert( 'manage' === $owner_page_state['level'], 'Owner effective level on page must be manage' );
mcp_assert( true === $owner_page_state['access']['manage'] && true === $owner_page_state['access']['share'], 'Owner has manage/share on page' );

$owner_db_state = mcp_call( 'get-page-sharing', array( 'pageId' => $db_id ) );
mcp_assert( 'manage' === $owner_db_state['level'], 'Owner effective level on database must be manage' );
mcp_assert( 'wp_mem_db' === $owner_db_state['page']['postType'], 'Database sharing payload exposes wp_mem_db postType' );
mcp_assert( false === $owner_db_state['access']['comment'], 'Database does not expose comment access' );
mcp_assert( true === $owner_db_state['access']['manage'], 'Owner has manage on database' );

// Reject invalid grant level ('manage' or 'share' cannot be granted as content grants).
mcp_denied( 'grant-page-access', array( 'pageId' => $main_page, 'userId' => 3, 'level' => 'manage' ), 400 );
mcp_denied( 'grant-page-access', array( 'pageId' => $main_page, 'userId' => 3, 'level' => 'share' ), 400 );

// -------------------------------------------------------------------------
// 3. Denied baseline for logged-out user and ungranted subscriber (user 3)
// -------------------------------------------------------------------------
wp_set_current_user( 0 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $main_page ), 401 );
mcp_denied( 'get-document', array( 'pageId' => $main_page ), 401 );
mcp_denied( 'export-page', array( 'pageId' => $main_page, 'format' => 'markdown' ), 401 );

wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $main_page ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $main_page ), 403 );
mcp_denied( 'list-page-media', array( 'pageId' => $main_page ), 403 );
mcp_denied( 'export-page', array( 'pageId' => $main_page, 'format' => 'markdown' ), 403 );
mcp_denied( 'get-database', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'query-view', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'export-database', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $ws_record_id ), 403 );

// Direct /wp/v2/media/{id} request for private page attachment must be denied.
$media_denied = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $main_att_id ) );
mcp_assert( 403 === $media_denied->get_status(), 'Direct REST media access to unshared private page file must fail 403' );

// Even a direct grant on a record must NOT bypass a restricted parent database!
wp_set_current_user( 1 );
wp_mem_sharing_save_grants(
	$ws_record_id,
	array(
		array(
			'id'         => 'grt_direct_rec_353',
			'page_id'    => $ws_record_id,
			'user_id'    => 3,
			'email'      => 'reader@example.test',
			'level'      => 'edit',
			'source'     => 'direct',
			'granted_by' => 1,
			'granted_at' => time(),
			'expires_at' => 0,
			'revoked_at' => 0,
		),
	)
);
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $ws_record_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $ws_record_id ), 403 );
$search_before = mcp_call( 'search-workspace', array( 'q' => 'Perm353' ) );
mcp_assert( 0 === $search_before['total'] && empty( $search_before['results'] ), 'Ungranted reader sees zero Perm353 search results or totals' );
wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $ws_record_id, array() );

// -------------------------------------------------------------------------
// 4. Viewer (read) grant on private page: read, files, search, export allowed;
//    comment, edit, manage, sibling & sibling file denied!
// -------------------------------------------------------------------------
$granted_page = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $main_page,
		'userId' => 3,
		'level'  => 'view',
	)
);
$page_grant_id = (string) $granted_page['grants'][0]['id'];
mcp_assert( 'view' === $granted_page['grants'][0]['level'], 'Named grant created at view level' );

wp_set_current_user( 3 );
$view_state = mcp_call( 'get-page-sharing', array( 'pageId' => $main_page ) );
mcp_assert( 'read' === $view_state['level'], 'Viewer effective level must be read' );
mcp_assert( true === $view_state['access']['read'], 'Viewer has read' );
mcp_assert( false === $view_state['access']['comment'], 'Viewer cannot comment' );
mcp_assert( false === $view_state['access']['edit'], 'Viewer cannot edit' );
mcp_assert( false === $view_state['access']['manage'], 'Viewer cannot manage' );
mcp_assert( empty( $view_state['grants'] ), 'Viewer never receives grants list' );

$doc_view = mcp_call( 'get-document', array( 'pageId' => $main_page ) );
mcp_assert( false !== strpos( $doc_view['html'], 'Alpha353 visible roadmap body.' ), 'Viewer reads permitted page content' );
mcp_assert( false !== strpos( $doc_view['html'], 'Roadmap Brief File' ), 'Viewer sees associated page file' );
mcp_assert( false === strpos( $doc_view['html'], 'Secret353EmbeddedFile' ), 'Viewer document HTML strips inaccessible sibling file block' );
mcp_assert( false === strpos( $doc_view['html'], 'secret-353-ledger' ), 'Viewer document HTML never leaks sibling file URL' );

$media_view = mcp_call( 'list-page-media', array( 'pageId' => $main_page ) );
mcp_assert( 1 === (int) $media_view['count'] && 1 === count( $media_view['media'] ), 'list-page-media filters inaccessible sibling file before count' );
mcp_assert( $main_att_id === (int) $media_view['media'][0]['attachmentId'], 'list-page-media returns only accessible attachment' );

// Reconciled WordPress REST media lookup succeeds for authorized reader on parent private page,
// while context=edit and write attempts stay denied (no global role elevation).
$main_media_ok = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $main_att_id ) );
mcp_assert( 200 === $main_media_ok->get_status() && $main_att_id === (int) ( $main_media_ok->get_data()['id'] ?? 0 ), 'Authorized page reader can read associated attachment via /wp/v2/media/{id}' );
$main_media_edit_ctx = new WP_REST_Request( 'GET', '/wp/v2/media/' . $main_att_id );
$main_media_edit_ctx->set_param( 'context', 'edit' );
mcp_assert( 403 === rest_do_request( $main_media_edit_ctx )->get_status(), 'Page reader cannot inspect media with edit context' );
$main_media_del = rest_do_request( new WP_REST_Request( 'DELETE', '/wp/v2/media/' . $main_att_id ) );
mcp_assert( 403 === $main_media_del->get_status(), 'Page reader cannot delete associated media' );

$export_view = mcp_call( 'export-page', array( 'pageId' => $main_page, 'format' => 'markdown' ) );
mcp_assert( false !== strpos( $export_view['content'], 'Alpha353 visible roadmap body.' ), 'Viewer can export readable page' );
mcp_assert( false !== strpos( $export_view['content'], 'Roadmap Brief File' ), 'Viewer export includes permitted file' );
mcp_assert( false === strpos( $export_view['content'], 'Secret353EmbeddedFile' ) && false === strpos( $export_view['content'], 'secret-353-ledger' ), 'Viewer export strips inaccessible sibling file' );

$search_view = mcp_call( 'search-workspace', array( 'q' => 'Perm353' ) );
mcp_assert( 1 === (int) $search_view['total'], 'Search count reflects only the 1 readable page' );
mcp_assert( $main_page === (int) $search_view['results'][0]['pageId'], 'Search returns only the readable page' );
$search_secret_file = mcp_call( 'search-workspace', array( 'q' => 'Secret353EmbeddedFile' ) );
mcp_assert( 0 === (int) $search_secret_file['total'], 'Search never matches or snippets stripped inaccessible file blocks' );

// Denied actions for viewer.
mcp_denied( 'add-comment', array( 'pageId' => $main_page, 'content' => 'Viewer comment attempt' ), 403 );
mcp_denied( 'update-document', array( 'pageId' => $main_page, 'content' => $block( 'Viewer edit attempt' ) ), 403 );
mcp_denied( 'add-note', array( 'pageId' => $main_page, 'content' => 'Viewer note attempt' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $main_page, 'userId' => 2, 'level' => 'view' ), 403 );
mcp_denied( 'update-page-grant', array( 'pageId' => $main_page, 'grantId' => $page_grant_id, 'level' => 'edit' ), 403 );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $main_page, 'grantId' => $page_grant_id ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $sibling_page ), 403 );
$sibling_media_denied = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $sibling_att_id ) );
mcp_assert( 403 === $sibling_media_denied->get_status(), 'Direct REST media request for sibling private attachment denied 403' );

// -------------------------------------------------------------------------
// 5. Upgrade to Commenter: can discuss, still cannot edit or manage
// -------------------------------------------------------------------------
wp_set_current_user( 1 );
mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $main_page,
		'grantId' => $page_grant_id,
		'level'   => 'comment',
	)
);

wp_set_current_user( 3 );
$comment_state = mcp_call( 'get-page-sharing', array( 'pageId' => $main_page ) );
mcp_assert( 'comment' === $comment_state['level'], 'Commenter effective level must be comment' );
mcp_assert( true === $comment_state['access']['comment'] && false === $comment_state['access']['edit'] && false === $comment_state['access']['manage'], 'Commenter access flags exact' );

$comment_res = mcp_call( 'add-comment', array( 'pageId' => $main_page, 'content' => 'Commenter353 persisted note.' ) );
mcp_assert( (int) $comment_res['commentId'] > 0, 'Commenter can add comment' );

mcp_denied( 'update-document', array( 'pageId' => $main_page, 'content' => $block( 'Commenter edit attempt' ) ), 403 );
mcp_denied( 'add-note', array( 'pageId' => $main_page, 'content' => 'Commenter private note attempt' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $main_page, 'userId' => 2, 'level' => 'view' ), 403 );

// -------------------------------------------------------------------------
// 6. Upgrade to Editor: can edit content & notes, NEVER manage access
// -------------------------------------------------------------------------
wp_set_current_user( 1 );
mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $main_page,
		'grantId' => $page_grant_id,
		'level'   => 'edit',
	)
);

wp_set_current_user( 3 );
$edit_state = mcp_call( 'get-page-sharing', array( 'pageId' => $main_page ) );
mcp_assert( 'edit' === $edit_state['level'], 'Editor effective level must be edit' );
mcp_assert( true === $edit_state['access']['edit'] && false === $edit_state['access']['manage'] && false === $edit_state['access']['share'], 'Content edit grant never confers manage/share' );
mcp_assert( empty( $edit_state['grants'] ), 'Content editor never sees named grants list' );

$updated_doc = mcp_call(
	'update-document',
	array(
		'pageId'  => $main_page,
		'content' => $block( 'Alpha353 edited by granted editor.' ),
	)
);
mcp_assert( false !== strpos( $updated_doc['html'], 'Alpha353 edited by granted editor.' ), 'Granted editor change persists' );

$note_res = mcp_call( 'add-note', array( 'pageId' => $main_page, 'content' => 'Editorial353 note from granted editor.' ) );
mcp_assert( ! empty( $note_res['noteId'] ), 'Granted editor can add editorial note' );

// Editor STILL cannot attach sibling's inaccessible file or manage access!
mcp_denied( 'attach-file', array( 'pageId' => $main_page, 'attachmentId' => $sibling_att_id ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $main_page, 'userId' => 2, 'level' => 'view' ), 403 );
mcp_denied( 'update-page-grant', array( 'pageId' => $main_page, 'grantId' => $page_grant_id, 'level' => 'view' ), 403 );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $main_page, 'grantId' => $page_grant_id ), 403 );
mcp_denied( 'create-share-link', array( 'pageId' => $main_page, 'level' => 'view' ), 403 );
mcp_denied( 'create-page-invite', array( 'pageId' => $main_page, 'email' => 'guest353@example.test', 'level' => 'view' ), 403 );

// Downgrade editor -> view: immediate loss of edit & comment!
wp_set_current_user( 1 );
mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $main_page,
		'grantId' => $page_grant_id,
		'level'   => 'view',
	)
);

wp_set_current_user( 3 );
$downgraded_state = mcp_call( 'get-page-sharing', array( 'pageId' => $main_page ) );
mcp_assert( 'read' === $downgraded_state['level'], 'Downgraded grant immediately returns to read' );
mcp_denied( 'update-document', array( 'pageId' => $main_page, 'content' => $block( 'Post-downgrade edit' ) ), 403 );
mcp_denied( 'add-comment', array( 'pageId' => $main_page, 'content' => 'Post-downgrade comment' ), 403 );
mcp_denied( 'add-note', array( 'pageId' => $main_page, 'content' => 'Post-downgrade note' ), 403 );

// -------------------------------------------------------------------------
// 7. Database views, records, search, and export permissions + downgrade/revoke
// -------------------------------------------------------------------------
wp_set_current_user( 1 );
$db_grant_res = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $db_id,
		'userId' => 3,
		'level'  => 'view',
	)
);
$db_grant_id = (string) $db_grant_res['grants'][0]['id'];

wp_set_current_user( 3 );
$db_view_state = mcp_call( 'get-page-sharing', array( 'pageId' => $db_id ) );
mcp_assert( 'read' === $db_view_state['level'], 'Database viewer effective level must be read' );

$listed_dbs = mcp_call( 'list-databases' );
$listed_db_ids = array_column( $listed_dbs['databases'], 'id' );
mcp_assert( in_array( $db_id, $listed_db_ids, true ), 'Shared private database appears in list-databases' );
$db_row = array_values( array_filter( $listed_dbs['databases'], static fn( $d ) => (int) $d['id'] === $db_id ) )[0];
mcp_assert( 1 === (int) $db_row['recordCount'], 'Database recordCount filters private records before counting' );

$queried = mcp_call( 'query-view', array( 'databaseId' => $db_id ) );
mcp_assert( 1 === (int) $queried['pagination']['total'] && 1 === count( $queried['records'] ), 'query-view filters private records before total/pagination' );
mcp_assert( $ws_record_id === (int) $queried['records'][0]['id'], 'query-view returns only readable workspace record' );

// Admin's private view and private record remain forbidden.
mcp_denied( 'query-view', array( 'databaseId' => $db_id, 'viewId' => $admin_priv_view_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $priv_record_id ), 403 );
mcp_denied( 'create-view', array( 'databaseId' => $db_id, 'name' => 'Viewer Shared Attempt', 'layout' => 'table', 'visibility' => 'shared' ), 403 );
mcp_denied( 'update-record', array( 'databaseId' => $db_id, 'recordId' => $ws_record_id, 'revision' => $ws_record_rev, 'title' => 'Blocked Edit' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $db_id, 'userId' => 2, 'level' => 'view' ), 403 );

// Database CSV export includes only readable records and rejects admin's private view.
$csv_export = mcp_call( 'export-database', array( 'databaseId' => $db_id ) );
mcp_assert( 1 === (int) $csv_export['rowCount'], 'Database CSV export rowCount excludes hidden private records' );
mcp_assert( false !== strpos( $csv_export['content'], 'Perm353 Shared Task' ), 'Database CSV export contains readable workspace record' );
mcp_assert( false === strpos( $csv_export['content'], 'Perm353 Hidden Record' ), 'Database CSV export never leaks hidden private record' );
mcp_denied( 'export-database', array( 'databaseId' => $db_id, 'viewId' => $admin_priv_view_id ), 403 );

// Search includes readable workspace record and hides private record.
$db_search = mcp_call( 'search-workspace', array( 'q' => 'Perm353', 'type' => 'record' ) );
mcp_assert( 1 === (int) $db_search['total'] && $ws_record_id === (int) $db_search['results'][0]['pageId'], 'Record search filters before counts and excludes private record' );

// Upgrade reader to edit on database -> can edit workspace record, create/reopen/edit own draft record,
// and still cannot read private record, other users' drafts, or manage DB access.
wp_set_current_user( 1 );
$admin_draft_record = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'wp_mem_record',
			'post_title'   => 'Perm353 Admin Draft',
			'post_content' => $block( 'AdminDraft353 secret note.' ),
			'post_status'  => 'draft',
			'post_author'  => 1,
		)
	),
	true
);
mcp_assert( is_int( $admin_draft_record ) && $admin_draft_record > 0, 'Created admin draft record control' );
update_post_meta( $admin_draft_record, '_wp_mem_db', $db_id );
update_post_meta( $admin_draft_record, '_wp_mem_fields', wp_slash( array( 'status' => 'To do', 'notes' => 'AdminDraftSecret353' ) ) );

$other_collab_id = wp_insert_user(
	array(
		'user_login'   => 'collab2_353',
		'user_email'   => 'collab2_353@example.test',
		'user_pass'    => wp_generate_password( 20 ),
		'display_name' => 'Second Collaborator 353',
		'role'         => 'subscriber',
	)
);
$outsider_id = wp_insert_user(
	array(
		'user_login'   => 'outsider_353',
		'user_email'   => 'outsider_353@example.test',
		'user_pass'    => wp_generate_password( 20 ),
		'display_name' => 'Outsider 353',
		'role'         => 'subscriber',
	)
);
mcp_assert( is_int( $other_collab_id ) && $other_collab_id > 0 && is_int( $outsider_id ) && $outsider_id > 0, 'Created collaborator and outsider control accounts' );

// Attach a file to the workspace record to test record-parented media lookups as well.
$rec_file = mcp_call(
	'attach-file',
	array(
		'pageId' => $ws_record_id,
		'upload' => array(
			'filename'      => 'record-353-brief.pdf',
			'contentBase64' => $pdf_base64,
			'title'         => 'Record Brief File 353',
		),
		'label'  => 'Record Brief File 353',
	)
);
$rec_att_id = (int) $rec_file['attachment']['id'];
// Attaching the file saved the record. Use that revision for the next edit.
$ws_record_rev = (int) mcp_call( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $ws_record_id ) )['record']['revision'];

mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $db_id,
		'grantId' => $db_grant_id,
		'level'   => 'edit',
	)
);
$collab2_grant = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $db_id,
		'userId' => $other_collab_id,
		'level'  => 'edit',
	)
);
$collab2_grant_id = '';
foreach ( $collab2_grant['grants'] as $g ) {
	if ( (int) $g['userId'] === $other_collab_id ) {
		$collab2_grant_id = (string) $g['id'];
	}
}

wp_set_current_user( 3 );
$db_edit_state = mcp_call( 'get-page-sharing', array( 'pageId' => $db_id ) );
mcp_assert( 'edit' === $db_edit_state['level'] && false === $db_edit_state['access']['manage'], 'Database edit grant never grants manage' );
$edited_rec = mcp_call(
	'update-record',
	array(
		'databaseId' => $db_id,
		'recordId'   => $ws_record_id,
		'revision'   => $ws_record_rev,
		'fields'     => array( 'status' => 'In progress' ),
	)
);
$ws_record_rev = (int) $edited_rec['record']['revision'];
mcp_assert( 'In progress' === $edited_rec['record']['fields']['status'], 'Database editor can update readable workspace record' );
mcp_assert( 200 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $rec_att_id ) )->get_status(), 'Database collaborator can read attachment on readable workspace record via /wp/v2/media/{id}' );

// Limited collaborator without publish_pages adds a record -> saved as draft, stays visible, reopenable & editable.
$collab_draft = mcp_call(
	'create-record',
	array(
		'databaseId' => $db_id,
		'title'      => 'Perm353 Collaborator Draft',
		'visibility' => 'private',
		'content'    => $block( 'CollabDraft353 initial body.' ),
		'fields'     => array( 'status' => 'To do', 'notes' => 'CollabDraftNote353' ),
	)
);
$collab_draft_id  = (int) $collab_draft['record']['id'];
$collab_draft_rev = (int) $collab_draft['record']['revision'];
mcp_assert( 'draft' === $collab_draft['record']['postStatus'] && true === $collab_draft['record']['canEdit'], 'Limited collaborator draft record is saved as editable draft without global role elevation' );

$view_with_draft = mcp_call( 'query-view', array( 'databaseId' => $db_id ) );
mcp_assert( 2 === (int) $view_with_draft['pagination']['total'] && in_array( $collab_draft_id, array_column( $view_with_draft['records'], 'id' ), true ), 'Creator draft stays visible in database view' );

$reopened_draft = mcp_call( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id ) );
mcp_assert( 'Perm353 Collaborator Draft' === $reopened_draft['record']['title'] && true === $reopened_draft['record']['canEdit'], 'Creator can reopen own draft via get-record' );
$reopened_draft_doc = mcp_call( 'get-document', array( 'pageId' => $collab_draft_id ) );
mcp_assert( true === $reopened_draft_doc['canEdit'] && false !== strpos( $reopened_draft_doc['html'], 'CollabDraft353 initial body.' ), 'Creator can reopen own draft via get-document' );
$draft_sharing_state = mcp_call( 'get-page-sharing', array( 'pageId' => $collab_draft_id ) );
mcp_assert( 'edit' === $draft_sharing_state['level'] && true === $draft_sharing_state['access']['edit'] && false === $draft_sharing_state['access']['manage'], 'Creator draft sharing state reports edit without manage' );

$updated_draft = mcp_call(
	'update-record',
	array(
		'databaseId' => $db_id,
		'recordId'   => $collab_draft_id,
		'revision'   => $collab_draft_rev,
		'title'      => 'Perm353 Collaborator Draft Edited',
		'fields'     => array( 'status' => 'Review', 'notes' => 'CollabDraftUpdated353' ),
	)
);
$collab_draft_rev = (int) $updated_draft['record']['revision'];
mcp_assert( 'Review' === $updated_draft['record']['fields']['status'] && 'Perm353 Collaborator Draft Edited' === $updated_draft['record']['title'], 'Creator can edit own draft properties' );
$updated_draft_doc = mcp_call( 'update-document', array( 'pageId' => $collab_draft_id, 'content' => $block( 'CollabDraft353 edited body.' ) ) );
mcp_assert( false !== strpos( $updated_draft_doc['html'], 'CollabDraft353 edited body.' ), 'Creator can edit own draft content' );

// Search and CSV export include creator's draft while excluding admin private & draft records.
$creator_search = mcp_call( 'search-workspace', array( 'q' => 'Perm353', 'type' => 'record' ) );
$creator_search_ids = array_column( $creator_search['results'], 'pageId' );
mcp_assert( in_array( $collab_draft_id, $creator_search_ids, true ) && in_array( $ws_record_id, $creator_search_ids, true ), 'Creator search finds workspace record and own draft' );
mcp_assert( ! in_array( $priv_record_id, $creator_search_ids, true ) && ! in_array( $admin_draft_record, $creator_search_ids, true ), 'Creator search excludes admin private and draft records' );

$creator_csv = mcp_call( 'export-database', array( 'databaseId' => $db_id ) );
mcp_assert( 2 === (int) $creator_csv['rowCount'] && false !== strpos( $creator_csv['content'], 'Perm353 Collaborator Draft Edited' ), 'Creator CSV export includes own draft' );
mcp_assert( false === strpos( $creator_csv['content'], 'Perm353 Hidden Record' ) && false === strpos( $creator_csv['content'], 'Perm353 Admin Draft' ), 'Creator CSV export excludes restricted records' );

$draft_export = mcp_call( 'export-page', array( 'pageId' => $collab_draft_id, 'format' => 'markdown' ) );
mcp_assert( false !== strpos( $draft_export['content'], 'CollabDraft353 edited body.' ), 'Creator can export own draft page' );

// Verify indexed query agrees with non-indexed query.
wp_set_current_user( 1 );
wp_mem_index_install();
wp_set_current_user( 3 );
$indexed_view = mcp_call( 'query-view', array( 'databaseId' => $db_id ) );
mcp_assert( 2 === (int) $indexed_view['pagination']['total'] && in_array( $collab_draft_id, array_column( $indexed_view['records'], 'id' ), true ), 'Indexed view preserves creator draft visibility' );

mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $priv_record_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $admin_draft_record ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $db_id, 'userId' => 2, 'level' => 'view' ), 403 );

// Second collaborator with edit on the same DB sees workspace record ONLY, never creator's draft or admin's restricted records.
wp_set_current_user( $other_collab_id );
$collab2_view = mcp_call( 'query-view', array( 'databaseId' => $db_id ) );
mcp_assert( 1 === (int) $collab2_view['pagination']['total'] && array( $ws_record_id ) === array_column( $collab2_view['records'], 'id' ), 'Other DB collaborator cannot see creator draft or admin restricted records' );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $collab_draft_id ), 403 );
mcp_denied( 'update-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id, 'revision' => $collab_draft_rev, 'title' => 'Hijack' ), 403 );
$collab2_search = mcp_call( 'search-workspace', array( 'q' => 'CollabDraft', 'type' => 'record' ) );
mcp_assert( 0 === (int) $collab2_search['total'], 'Other collaborator search never sees another collaborator draft' );

// Unrelated outsider cannot access database, draft, media, search, or export.
wp_set_current_user( $outsider_id );
mcp_denied( 'get-database', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id ), 403 );
mcp_denied( 'export-database', array( 'databaseId' => $db_id ), 403 );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $main_att_id ) )->get_status(), 'Outsider denied private page media via /wp/v2/media/{id}' );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $rec_att_id ) )->get_status(), 'Outsider denied private database record media via /wp/v2/media/{id}' );
$outsider_media_col = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) );
$outsider_media_ids = is_array( $outsider_media_col->get_data() ) ? array_column( $outsider_media_col->get_data(), 'id' ) : array();
mcp_assert( ! in_array( $main_att_id, $outsider_media_ids, true ) && ! in_array( $rec_att_id, $outsider_media_ids, true ), 'Outsider /wp/v2/media collection omits protected workspace attachments' );
$outsider_search = mcp_call( 'search-workspace', array( 'q' => 'Perm353' ) );
mcp_assert( 0 === (int) $outsider_search['total'], 'Outsider search returns zero Perm353 hits' );

// Downgrade database access back to view -> edit AND unpublished draft access immediately denied.
wp_set_current_user( 1 );
mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $db_id,
		'grantId' => $db_grant_id,
		'level'   => 'view',
	)
);
if ( '' !== $collab2_grant_id ) {
	mcp_call( 'revoke-page-grant', array( 'pageId' => $db_id, 'grantId' => $collab2_grant_id ) );
}
wp_set_current_user( 3 );
mcp_denied( 'update-record', array( 'databaseId' => $db_id, 'recordId' => $ws_record_id, 'revision' => $ws_record_rev, 'fields' => array( 'status' => 'Done' ) ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $collab_draft_id ), 403 );
mcp_denied( 'update-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id, 'revision' => $collab_draft_rev, 'title' => 'Post-downgrade edit' ), 403 );
$view_after_downgrade = mcp_call( 'query-view', array( 'databaseId' => $db_id ) );
mcp_assert( 1 === (int) $view_after_downgrade['pagination']['total'] && array( $ws_record_id ) === array_column( $view_after_downgrade['records'], 'id' ), 'Downgrade to view removes unpublished draft from view' );

// Revoke both database and page grants -> full loss of access across content, files, views, search, and export.
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', array( 'pageId' => $db_id, 'grantId' => $db_grant_id ) );
mcp_call( 'revoke-page-grant', array( 'pageId' => $main_page, 'grantId' => $page_grant_id ) );

wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $main_page ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $main_page ), 403 );
mcp_denied( 'list-page-media', array( 'pageId' => $main_page ), 403 );
mcp_denied( 'export-page', array( 'pageId' => $main_page, 'format' => 'markdown' ), 403 );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $main_att_id ) )->get_status(), 'Revoked page reader loses /wp/v2/media/{id} access immediately' );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $rec_att_id ) )->get_status(), 'Revoked database reader loses record attachment /wp/v2/media/{id} access immediately' );
mcp_denied( 'get-database', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'query-view', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'export-database', array( 'databaseId' => $db_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $ws_record_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $collab_draft_id ), 403 );
$search_after = mcp_call( 'search-workspace', array( 'q' => 'Perm353' ) );
mcp_assert( 0 === (int) $search_after['total'] && empty( $search_after['results'] ), 'Revocation removes all private pages and records from search' );

// -------------------------------------------------------------------------
// 8. Password protection, trash, and grant expiry fail closed
// -------------------------------------------------------------------------
wp_set_current_user( 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $locked_page, 'userId' => 3, 'level' => 'edit' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $trashed_page, 'userId' => 3, 'level' => 'edit' ) );
wp_trash_post( $trashed_page );

// Write an expired grant on sibling_page directly to verify expiry enforcement.
wp_mem_sharing_save_grants(
	$sibling_page,
	array(
		array(
			'id'         => 'grt_expired_353',
			'page_id'    => $sibling_page,
			'user_id'    => 3,
			'email'      => 'reader@example.test',
			'level'      => 'edit',
			'source'     => 'link',
			'granted_by' => 1,
			'granted_at' => time() - 7200,
			'expires_at' => time() - 60,
			'revoked_at' => 0,
		),
	)
);

wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $locked_page ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $locked_page ), 403 );
mcp_denied( 'export-page', array( 'pageId' => $locked_page, 'format' => 'markdown' ), 403 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $trashed_page ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $trashed_page ), 403 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $sibling_page ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $sibling_page ), 403 );
