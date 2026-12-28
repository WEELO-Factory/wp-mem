<?php
/**
 * Integration tests for wp-mem MCP page & document abilities (#20–23, #26–28, #34).
 *
 * Executed by tests/abilities/runner.php in a disposable activated WordPress 7.2 install.
 * Users: 1 = admin, 2 = editor, 3 = reader (subscriber).
 *
 * @package wp-mem
 */

$wp_mem_para = static function ( string $text, array $attrs = array() ): string {
	$json    = $attrs ? ' ' . wp_json_encode( $attrs ) : '';
	$id_attr = ! empty( $attrs['anchor'] ) ? ' id="' . esc_attr( $attrs['anchor'] ) . '"' : '';
	return "<!-- wp:paragraph{$json} -->\n<p{$id_attr}>{$text}</p>\n<!-- /wp:paragraph -->";
};

$wp_mem_heading = static function ( string $text, int $level = 2, array $attrs = array() ): string {
	$merged  = array_merge( 2 === $level ? array() : array( 'level' => $level ), $attrs );
	$json    = $merged ? ' ' . wp_json_encode( $merged ) : '';
	$id_attr = ! empty( $attrs['anchor'] ) ? ' id="' . esc_attr( $attrs['anchor'] ) . '"' : '';
	return "<!-- wp:heading{$json} -->\n<h{$level} class=\"wp-block-heading\"{$id_attr}>{$text}</h{$level}>\n<!-- /wp:heading -->";
};

// ============================================================================
// #20 — Create, organize and manage pages (and posts, visibility, sharing, trash)
// ============================================================================

wp_set_current_user( 1 );

// Create a draft page (defaults to draft, private visibility).
$draft = mcp_call(
	'create-document',
	array(
		'title'         => 'Onboarding Guide',
		'content'       => $wp_mem_para( 'Initial draft onboarding notes.' ),
		'excerpt'       => 'Team onboarding overview.',
		'commentStatus' => 'closed',
	)
);
$draft_id = (int) $draft['id'];
mcp_assert( $draft_id > 0, '#20 create-document should return a positive ID' );
mcp_assert( 'page' === $draft['postType'], '#20 default postType should be page' );
mcp_assert( 'draft' === $draft['status'], '#20 default status should be draft' );
mcp_assert( false === $draft['isPublic'], '#20 draft should not be public' );
mcp_assert( true === $draft['canEdit'] && true === $draft['canNativeEdit'], '#20 admin should have native edit capability' );
mcp_assert( 'Team onboarding overview.' === $draft['excerpt'], '#20 excerpt should persist' );
mcp_assert( 'closed' === $draft['commentStatus'], '#20 commentStatus should persist' );
mcp_assert( isset( $draft['rawContent'] ) && str_contains( $draft['rawContent'], 'Initial draft onboarding notes.' ), '#20 editor should receive rawContent' );

// #20 (#494) A page's sole owner is the credited WordPress author, even outside a wiki.
mcp_assert( 1 === $draft['ownerId'] && $draft['authorName'] === $draft['ownerName'], '#20 credit the creator of a draft' );
mcp_assert( isset( wp_get_ability( 'wp-mem/update-document' )->get_input_schema()['properties']['authorId'] ), '#20 discover reassignment' );
$credit = mcp_call( 'create-document', array( 'title' => 'Credited owner' ) );
$ref    = array( 'pageId' => $credit['id'] );
foreach ( array( 3, 99999999 ) as $invalid ) {
	mcp_denied( 'update-document', $ref + array( 'authorId' => $invalid, 'title' => 'Should not save' ), 400 );
}
foreach ( array( '/wp/v2/pages', '/wp/v2/pages/' . $credit['id'] ) as $path ) {
	$invalid_credit = new WP_REST_Request( 'POST', $path );
	$invalid_credit->set_param( 'author', 3 );
	$invalid_credit->set_param( 'title', 'Should not save' );
	mcp_assert( 400 === rest_do_request( $invalid_credit )->get_status(), '#20 WordPress rejects an ineligible credit on create and update' );
}
$unchanged = mcp_call( 'get-document', $ref );
mcp_assert( 1 === $unchanged['ownerId'] && 'Credited owner' === $unchanged['title'], '#20 invalid assignment rejects the entire write' );
$moved_owner = mcp_call( 'update-document', $ref + array( 'authorId' => 2 ) );
mcp_assert( 2 === $moved_owner['ownerId'] && 2 === (int) get_post( $credit['id'] )->post_author, '#20 explicit author change persists' );
wp_set_current_user( 3 );
mcp_denied( 'update-document', $ref + array( 'authorId' => 3 ), 403 );
mcp_denied( 'get-document', $ref, 403 );
wp_set_current_user( 1 );
$published = mcp_call( 'update-document', $ref + array( 'status' => 'publish' ) );
mcp_assert( 2 === $published['ownerId'], '#20 publishing keeps credited author' );
wp_update_post( array( 'ID' => $credit['id'], 'post_author' => 99999999 ) );
$missing = mcp_call( 'get-document', $ref );
mcp_assert( 0 === $missing['ownerId'] && null === $missing['ownerName'] && $missing['canReassignOwner'], '#20 flag a missing author' );
mcp_assert( 99999999 === (int) get_post( $credit['id'] )->post_author, '#20 reads never repair authorship' );
$fixed = mcp_call( 'update-document', $ref + array( 'authorId' => 2 ) );
mcp_assert( 2 === $fixed['ownerId'], '#20 authorized author repair' );

// Reader cannot read draft, cannot create documents, cannot update documents.
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $draft_id ), 403 );
mcp_denied( 'create-document', array( 'title' => 'Reader Attempt' ), 403 );
mcp_denied( 'update-document', array( 'pageId' => $draft_id, 'title' => 'Hijacked' ), 403 );

// Unauthenticated callers are denied across read and write abilities.
wp_set_current_user( 0 );
mcp_denied( 'get-document', array( 'pageId' => $draft_id ) );
mcp_denied( 'create-document', array( 'title' => 'Anon Attempt' ) );
mcp_denied( 'get-page-hierarchy' );

// Editor (user 2) can read and edit drafts and pages.
wp_set_current_user( 2 );
$editor_read = mcp_call( 'get-document', array( 'pageId' => $draft_id ) );
mcp_assert( true === $editor_read['canEdit'] && true === $editor_read['canNativeEdit'], '#20 editor should have native edit access to pages' );

// Admin edits draft and publishes WITHOUT explicit public:true -> defaults to private!
wp_set_current_user( 1 );
$private_pub = mcp_call(
	'update-document',
	array(
		'pageId'  => $draft_id,
		'content' => $wp_mem_para( 'Welcome to the private team handbook.' ),
		'status'  => 'publish',
	)
);
mcp_assert( 'private' === $private_pub['status'], '#20 first publish without public:true must default to private' );
mcp_assert( false === $private_pub['isPublic'], '#20 private page must report isPublic false' );
mcp_assert( 'private' === get_post_status( $draft_id ), '#20 private status must persist in DB' );

// Reader STILL cannot see the privately published page.
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $draft_id ), 403 );

// #20 A site-wide audience never grants editing, bypasses guests, or exposes public REST.
wp_set_current_user( 1 );
foreach ( array( 'create-document', 'update-document' ) as $operation ) {
	$schema = wp_get_ability( 'wp-mem/' . $operation )->get_input_schema();
	mcp_assert( array( 'private', 'internal', 'public' ) === ( $schema['properties']['visibility']['enum'] ?? null ), 'Discover all three document audiences.' );
}
$team_page = mcp_call( 'create-document', array( 'title' => 'BranchRoster20', 'visibility' => 'internal' ) );
$team_id   = $team_page['id'];
$team_ref  = array( 'pageId' => $team_id );
mcp_assert( 'draft' === $team_page['status'] && 'internal' === $team_page['visibility'] && ! $team_page['isPublic'], 'Selecting Internal must leave the draft unpublished.' );
wp_set_current_user( 3 );
mcp_denied( 'get-document', $team_ref, 403 );
wp_set_current_user( 1 );
$team_page = mcp_call( 'update-document', $team_ref + array( 'status' => 'publish' ) );
mcp_assert( 'internal' === $team_page['visibility'] && ! $team_page['isPublic'] && 'private' === get_post_status( $team_id ), 'Internal needs a non-public WordPress backing status.' );
$bad_visibility = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $team_id );
$bad_visibility->set_body_params( array( 'status' => 'publish', 'meta' => array( '_wp_mem_audience' => 'unknown' ) ) );
mcp_assert( 400 === rest_do_request( $bad_visibility )->get_status() && wp_mem_is_internal_document( get_post( $team_id ) ), 'Invalid REST visibility cannot change the status before validation.' );
mcp_assert( 'shared' === wp_mem_tree_classify_section( get_post( $team_id ), 1 ), 'An internal document belongs in Shared for its owner.' );
mcp_denied( 'update-document', $team_ref + array( 'visibility' => 'internal', 'public' => true ), 400 );
mcp_denied( 'create-document', array( 'visibility' => 'internal', 'initialAccess' => 'private' ), 400 );
wp_set_current_user( 3 );
$member_page = mcp_call( 'get-document', $team_ref );
mcp_assert( ! $member_page['canEdit'] && 'internal' === $member_page['visibility'], 'Subscriber must receive only read access.' );
mcp_assert( in_array( $team_id, array_column( mcp_call( 'get-tree' )['pages'], 'id' ), true ), 'Subscriber must see the page in navigation.' );
$team_search = mcp_call( 'search-workspace', array( 'q' => 'BranchRoster20' ) );
mcp_assert( array( $team_id ) === array_column( $team_search['results'], 'pageId' ), 'Internal page must be searchable by site members.' );
mcp_denied( 'update-document', $team_ref + array( 'visibility' => 'public' ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $draft_id ), 403 );
update_user_option( 3, WP_MEM_GUEST_ACCOUNT_OPTION, 1 );
mcp_assert( wp_mem_guest_is_scoped_guest( 3 ), 'Guest fixture must be page-scoped.' );
mcp_denied( 'get-document', $team_ref, 403 );
mcp_assert( 0 === mcp_call( 'search-workspace', array( 'q' => 'BranchRoster20' ) )['total'], 'Scoped guests must not find Internal pages.' );
wp_set_current_user( 1 );
$team_grant = mcp_call( 'grant-page-access', $team_ref + array( 'userId' => 3, 'level' => 'edit' ) );
wp_set_current_user( 3 );
mcp_assert( mcp_call( 'get-document', $team_ref )['canEdit'], 'A direct guest grant still applies.' );
mcp_denied( 'update-document', $team_ref + array( 'visibility' => 'public' ), 403 );
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', $team_ref + array( 'grantId' => $team_grant['grants'][0]['id'] ) );
wp_set_current_user( 3 );
mcp_denied( 'get-document', $team_ref, 403 );
delete_user_option( 3, WP_MEM_GUEST_ACCOUNT_OPTION );
wp_set_current_user( 0 );
mcp_assert( 401 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $team_id ) )->get_status(), 'Anonymous REST must reject internal content.' );
wp_set_current_user( 1 );
$team_public = mcp_call( 'update-document', $team_ref + array( 'visibility' => 'public' ) );
mcp_assert( 'publish' === $team_public['status'] && 'public' === $team_public['visibility'] && $team_public['isPublic'], 'Public must use native publication.' );
wp_set_current_user( 0 );
mcp_assert( 200 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $team_id ) )->get_status(), 'Public REST must serve public pages.' );
wp_set_current_user( 1 );
$team_private = mcp_call( 'update-document', $team_ref + array( 'visibility' => 'private' ) );
mcp_assert( 'private' === $team_private['visibility'] && ! $team_private['isPublic'], 'Changing the audience must undo public access.' );

// #20 Exercise the editor's actual REST write and cron callback, including changes while scheduled.
$save_schedule = static function ( $id, array $fields ) {
	$request = new WP_REST_Request( 'POST', '/wp/v2/posts' . ( $id ? "/$id" : '' ) );
	$request->set_body_params( $fields );
	$response = rest_do_request( $request );
	mcp_assert( ( $id ? 200 : 201 ) === $response->get_status(), 'Native schedule save failed.' );
	return $response->get_data()['id'];
};
$tomorrow = time() + DAY_IN_SECONDS;
$later    = $tomorrow + HOUR_IN_SECONDS;
$planned  = $save_schedule( 0, array(
	'title'    => 'Scheduled post for members',
	'content'  => '<!-- wp:html --><iframe title="Training" src="https://example.test/"></iframe><!-- /wp:html -->',
	'date_gmt' => gmdate( 'Y-m-d\TH:i:s', $tomorrow ),
	'status'   => 'future',
	'meta'     => array( '_wp_mem_audience' => 'internal' ),
) );
$schedule_args = array( $planned );
$restricted    = 'wp_mem_publish_restricted';
mcp_assert( 'future' === get_post_status( $planned ) && $tomorrow === wp_next_scheduled( $restricted, $schedule_args ), 'Keep native schedule and requested date for Internal.' );
mcp_assert( ! wp_next_scheduled( 'publish_future_post', $schedule_args ), 'No public event for Internal.' );
mcp_assert( ! user_can( 3, 'read_post', $planned ), 'Subscribers cannot read a scheduled document early.' );
do_action( $restricted, $planned );
mcp_assert( 'future' === get_post_status( $planned ), 'An early cron callback must respect the publication date.' );
wp_clear_scheduled_hook( $restricted, $schedule_args );
mcp_assert( wp_mem_privacy_migrate_site() && 'future' === get_post_status( $planned ), 'Reactivation cannot publish an Internal post early.' );
mcp_assert( $tomorrow === wp_next_scheduled( $restricted, $schedule_args ), 'Reactivation restores a missed restricted event at the original date.' );
$save_schedule( $planned, array( 'meta' => array( '_wp_mem_audience' => 'public' ) ) );
mcp_assert( $tomorrow === wp_next_scheduled( 'publish_future_post', $schedule_args ) && ! wp_next_scheduled( $restricted, $schedule_args ), 'Public uses WordPress scheduling and cancels the previous restricted event.' );
mcp_assert( ! user_can( 3, 'read_post', $planned ), 'Choosing Public must not publish immediately.' );
$save_schedule( $planned, array( 'meta' => array( '_wp_mem_audience' => 'internal' ), 'date_gmt' => gmdate( 'Y-m-d\TH:i:s', $later ) ) );
mcp_assert( $later === wp_next_scheduled( $restricted, $schedule_args ) && ! wp_next_scheduled( 'publish_future_post', $schedule_args ), 'Rescheduling as Internal cancels the earlier public event.' );
$save_schedule( $planned, array( 'title' => 'Updated scheduled post' ) );
mcp_assert( $later === wp_next_scheduled( $restricted, $schedule_args ), 'Ordinary edits keep the chosen schedule.' );

// Advance this isolated fixture to the due time without sleeping or running other cron jobs.
$past_gmt = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_date_gmt' => $past_gmt, 'post_date' => get_date_from_gmt( $past_gmt ) ), array( 'ID' => $planned ) );
clean_post_cache( $planned );
$approved_body = get_post( $planned )->post_content;
wp_set_current_user( 0 );
do_action( $restricted, $planned );
mcp_assert( $approved_body === get_post( $planned )->post_content, 'Cron must not refilter the approved content as an anonymous visitor.' );
mcp_assert( wp_mem_is_internal_document( get_post( $planned ) ) && user_can( 3, 'read_post', $planned ), 'A due Internal post is available to Subscribers.' );
mcp_assert( ! current_user_can( 'read_post', $planned ) && ! wp_next_scheduled( $restricted, $schedule_args ), 'Publication never exposes Internal to visitors or leaves duplicate events.' );
wp_set_current_user( 1 );
$save_schedule( $planned, array( 'status' => 'draft' ) );
mcp_assert( ! user_can( 3, 'read_post', $planned ) && 'private' === wp_mem_document_visibility( get_post( $planned ) ), 'Unpublishing revokes internal access and resets the default.' );

// Contradictory visibility choices fail cleanly without mutating.
wp_set_current_user( 1 );
mcp_denied( 'create-document', array( 'title' => 'Bad Combo', 'status' => 'draft', 'public' => true ), 400 );
mcp_denied( 'update-document', array( 'pageId' => $draft_id, 'status' => 'private', 'public' => true ), 400 );
mcp_denied( 'update-document', array( 'pageId' => $draft_id, 'public' => true ), 400 );
mcp_denied( 'update-document', array( 'pageId' => $draft_id ), 400 );

// Publishing a private page without explicit public:true keeps it private.
$still_private = mcp_call( 'update-document', array( 'pageId' => $draft_id, 'status' => 'publish' ) );
mcp_assert( 'private' === $still_private['status'], '#20 publishing private page without public:true stays private' );

// Deliberate explicit authorized public choice makes the page readable to subscribers.
$made_public = mcp_call(
	'update-document',
	array(
		'pageId' => $draft_id,
		'status' => 'publish',
		'public' => true,
	)
);
mcp_assert( 'publish' === $made_public['status'] && true === $made_public['isPublic'], '#20 explicit public:true should publish publicly' );

// Editing content of an already-public page keeps it public.
$edited_public = mcp_call(
	'update-document',
	array(
		'pageId'  => $draft_id,
		'content' => $wp_mem_para( 'Welcome to the public team handbook.' ),
	)
);
mcp_assert( 'publish' === $edited_public['status'], '#20 content edit on published page should preserve publish status' );

// Reader can now read the public page, without receiving rawContent or edit URLs.
wp_set_current_user( 3 );
$reader_view = mcp_call( 'get-document', array( 'pageId' => $draft_id ) );
mcp_assert( 'Onboarding Guide' === $reader_view['title'], '#20 reader should see public title' );
mcp_assert( str_contains( $reader_view['html'], 'Welcome to the public team handbook.' ), '#20 reader should see rendered HTML' );
mcp_assert( false === $reader_view['canEdit'] && false === $reader_view['canNativeEdit'], '#20 reader must not have edit flags' );
mcp_assert( ! array_key_exists( 'rawContent', $reader_view ), '#20 reader must not receive rawContent' );
mcp_assert( '' === $reader_view['editUrl'] && '' === $reader_view['nativeEditUrl'], '#20 reader must not receive editor URLs' );

// Posts are also supported with private-by-default and explicit public choice, and reject page-only parentId/menuOrder.
wp_set_current_user( 1 );
$private_post = mcp_call(
	'create-document',
	array(
		'postType' => 'post',
		'title'    => 'Weekly Update',
		'content'  => $wp_mem_para( 'Internal weekly notes.' ),
		'status'   => 'publish',
	)
);
mcp_assert( 'post' === $private_post['postType'] && 'private' === $private_post['status'], '#20 post first publish should default to private' );
mcp_denied( 'create-document', array( 'postType' => 'post', 'title' => 'Bad Post', 'parentId' => $draft_id ), 400 );
mcp_denied( 'create-document', array( 'postType' => 'post', 'title' => 'Bad Order', 'menuOrder' => 2 ), 400 );
$public_post = mcp_call(
	'create-document',
	array(
		'postType' => 'post',
		'title'    => 'Public Announcement',
		'content'  => $wp_mem_para( 'Now live!' ),
		'status'   => 'publish',
		'public'   => true,
	)
);
mcp_assert( 'post' === $public_post['postType'] && 'publish' === $public_post['status'], '#20 explicit public post should publish publicly' );

// Contributor (without publish_posts) can create draft posts but cannot publish or opt into public.
$contrib_id = wp_insert_user(
	array(
		'user_login' => 'pages_contrib',
		'user_email' => 'pages_contrib@example.test',
		'user_pass'  => 'StrongPass123!',
		'role'       => 'contributor',
	)
);
mcp_assert( ! is_wp_error( $contrib_id ) && $contrib_id > 0, '#20 fixture contributor user should be created' );
wp_set_current_user( $contrib_id );
$contrib_draft = mcp_call( 'create-document', array( 'postType' => 'post', 'title' => 'Contrib Draft' ) );
mcp_assert( 'draft' === $contrib_draft['status'], '#20 contributor can create draft post' );
mcp_denied( 'create-document', array( 'postType' => 'post', 'title' => 'No Pub', 'status' => 'publish', 'public' => true ), 403 );
mcp_denied( 'update-document', array( 'pageId' => (int) $contrib_draft['id'], 'status' => 'publish', 'public' => true ), 403 );

// Explicitly permitted sharing-grant guest (subscriber without edit_pages) can edit title/content but not visibility or hierarchy.
wp_set_current_user( 1 );
$shared_page = mcp_call(
	'create-document',
	array(
		'title'   => 'Shared Spec',
		'content' => $wp_mem_para( 'Original shared spec.' ),
		'status'  => 'private',
	)
);
$shared_id  = (int) $shared_page['id'];
$unshared   = mcp_call(
	'create-document',
	array(
		'title'   => 'Unshared Private',
		'content' => $wp_mem_para( 'Strictly private.' ),
		'status'  => 'private',
	)
);
$unshared_id = (int) $unshared['id'];

if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		$shared_id,
		array(
			array(
				'id'         => 'grant_test_edit',
				'page_id'    => $shared_id,
				'user_id'    => 3,
				'level'      => 'edit',
				'created_at' => time(),
			),
		)
	);

	wp_set_current_user( 3 );
	$guest_read = mcp_call( 'get-document', array( 'pageId' => $shared_id ) );
	mcp_assert( true === $guest_read['canEdit'] && false === $guest_read['canNativeEdit'], '#20 shared edit guest should have canEdit without canNativeEdit' );
	mcp_assert( isset( $guest_read['rawContent'] ), '#20 shared edit guest should receive rawContent' );

	$guest_edit = mcp_call(
		'update-document',
		array(
			'pageId'  => $shared_id,
			'title'   => 'Shared Spec Revised',
			'content' => $wp_mem_para( 'Updated by permitted guest.' ),
		)
	);
	mcp_assert( 'Shared Spec Revised' === $guest_edit['title'], '#20 shared edit guest should update title without blanket edit_pages' );
	mcp_assert( str_contains( $guest_edit['html'], 'Updated by permitted guest.' ), '#20 shared edit guest should update content' );

	// Guest cannot escalate visibility, reparent, or access unshared sibling.
	mcp_denied( 'update-document', array( 'pageId' => $shared_id, 'status' => 'publish', 'public' => true ), 403 );
	mcp_denied( 'update-document', array( 'pageId' => $shared_id, 'parentId' => $draft_id ), 403 );
	mcp_denied( 'move-page', array( 'pageId' => $shared_id, 'parentId' => 0 ), 403 );
	mcp_denied( 'get-document', array( 'pageId' => $unshared_id ), 403 );

	// Downgrading to a read-only sharing grant allows reading and in-document find, but denies editing.
	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants(
		$shared_id,
		array(
			array(
				'id'         => 'grant_test_read',
				'page_id'    => $shared_id,
				'user_id'    => 3,
				'level'      => 'read',
				'created_at' => time(),
			),
		)
	);
	wp_set_current_user( 3 );
	$guest_ro = mcp_call( 'get-document', array( 'pageId' => $shared_id ) );
	mcp_assert( false === $guest_ro['canEdit'] && ! array_key_exists( 'rawContent', $guest_ro ), '#20 read-only sharing guest must not have canEdit or rawContent' );
	$guest_find = mcp_call( 'find-in-document', array( 'pageId' => $shared_id, 'query' => 'permitted guest' ) );
	mcp_assert( 1 === $guest_find['total'], '#34 read-only sharing guest can search visible text on shared private page' );
	mcp_denied( 'update-document', array( 'pageId' => $shared_id, 'title' => 'Read Only Attempt' ), 403 );

	// Revoking grant removes access immediately.
	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( $shared_id, array() );
	wp_set_current_user( 3 );
	mcp_denied( 'get-document', array( 'pageId' => $shared_id ), 403 );
	mcp_denied( 'update-document', array( 'pageId' => $shared_id, 'title' => 'After Revoke' ), 403 );
}

// Password-protected published and private pages are readable to admin, and indistinguishable from unavailable IDs for readers (#560).
wp_set_current_user( 1 );
$locked_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Locked Secret',
		'post_content'  => $wp_mem_para( 'Password protected body.' ),
		'post_password' => 'vault-pass',
		'wp_mem_public' => true,
	)
);
// Omitting wp_mem_public lets wp_mem_default_visibility() store a private page that retains post_password.
$private_locked_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Private Locked Secret',
		'post_content'  => $wp_mem_para( 'Private password protected body.' ),
		'post_password' => 'private-vault-pass',
	)
);
$private_locked_post = get_post( $private_locked_id );
mcp_assert( 'private' === $private_locked_post->post_status && 'private-vault-pass' === $private_locked_post->post_password, '#560 fixture must be a private password-protected page' );
$private_unshared_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Private Unshared Secret',
		'post_content' => $wp_mem_para( 'Private unshared body.' ),
	)
);
$admin_locked         = mcp_call( 'get-document', array( 'pageId' => $locked_id ) );
$admin_private_locked = mcp_call( 'get-document', array( 'pageId' => $private_locked_id ) );
mcp_assert( true === $admin_locked['passwordProtected'], '#20 admin should see passwordProtected true' );
mcp_assert( true === $admin_private_locked['passwordProtected'], '#20 admin should read private password-protected page with passwordProtected true (#560)' );

wp_set_current_user( 3 );
$probe_ids = array(
	'private_locked'   => $private_locked_id,
	'public_locked'    => $locked_id,
	'private_unshared' => $private_unshared_id,
	'missing'          => 999999,
);
$rest_errors      = array();
$ability_errors   = array();
$mcp_errors       = array();
$hierarchy_errors = array();
$find_errors      = array();
foreach ( $probe_ids as $label => $probe_id ) {
	$rest_res = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $probe_id ) );
	$rest_dat = $rest_res->get_data();
	mcp_assert( 403 === $rest_res->get_status(), "#560 REST GET /document/$probe_id ($label) must return 403" );
	mcp_assert( 'wp_mem_document_unavailable' === ( $rest_dat['code'] ?? '' ), "#560 REST GET /document/$probe_id ($label) must return wp_mem_document_unavailable" );
	$rest_errors[ $label ] = array(
		'status'  => $rest_res->get_status(),
		'code'    => $rest_dat['code'] ?? null,
		'message' => $rest_dat['message'] ?? null,
	);

	$ab_dat = mcp_denied( 'get-document', array( 'pageId' => $probe_id ), 403 );
	$ability_errors[ $label ] = array(
		'code'    => $ab_dat['code'] ?? null,
		'message' => $ab_dat['message'] ?? null,
	);
	if ( function_exists( 'mcp_adapter_execute' ) ) {
		$mcp_res = mcp_adapter_execute( 'get-document', array( 'pageId' => $probe_id ) );
		mcp_assert( empty( $mcp_res['success'] ), "#560 MCP get-document ($label) must fail" );
		$mcp_errors[ $label ] = (string) ( $mcp_res['error'] ?? '' );
	}

	$hier_dat = mcp_denied( 'get-page-hierarchy', array( 'parentId' => $probe_id ), 403 );
	$hierarchy_errors[ $label ] = array(
		'code'    => $hier_dat['code'] ?? null,
		'message' => $hier_dat['message'] ?? null,
	);

	$find_dat = mcp_denied( 'find-in-document', array( 'pageId' => $probe_id, 'query' => 'Secret' ), 403 );
	$find_errors[ $label ] = array(
		'code'    => $find_dat['code'] ?? null,
		'message' => $find_dat['message'] ?? null,
	);
}
foreach ( array( 'private_locked', 'public_locked', 'private_unshared' ) as $label ) {
	mcp_assert( $rest_errors[ $label ] === $rest_errors['missing'], "#560 REST error for $label must match missing ID" );
	mcp_assert( $ability_errors[ $label ] === $ability_errors['missing'], "#560 ability get-document error for $label must match missing ID" );
	mcp_assert( $hierarchy_errors[ $label ] === $hierarchy_errors['missing'], "#560 get-page-hierarchy error for $label must match missing ID" );
	mcp_assert( $find_errors[ $label ] === $find_errors['missing'], "#560 find-in-document error for $label must match missing ID" );
	if ( ! empty( $mcp_errors ) ) {
		mcp_assert( $mcp_errors[ $label ] === $mcp_errors['missing'], "#560 MCP error for $label must match missing ID" );
	}
}

// Explicit public:false demotes a published document back to private.
wp_set_current_user( 1 );
$demoted_post = mcp_call( 'update-document', array( 'pageId' => (int) $public_post['id'], 'public' => false ) );
mcp_assert( 'private' === $demoted_post['status'] && false === $demoted_post['isPublic'], '#20 public:false should demote published post to private' );
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => (int) $public_post['id'] ), 403 );
wp_set_current_user( 1 );

// Non-document post types (e.g. attachments) are never exposed as workspace documents.
$attachment_id = wp_insert_post(
	array(
		'post_type'   => 'attachment',
		'post_status' => 'inherit',
		'post_title'  => 'Internal Upload',
	)
);
mcp_denied( 'get-document', array( 'pageId' => $attachment_id ), 403 );
mcp_denied( 'update-document', array( 'pageId' => $attachment_id, 'title' => 'Nope' ), 403 );

// Trash and restore integration.
wp_set_current_user( 1 );
wp_trash_post( $draft_id );
mcp_denied( 'get-document', array( 'pageId' => $draft_id ), 403 );
mcp_denied( 'update-document', array( 'pageId' => $draft_id, 'title' => 'Trashed' ), 403 );
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $draft_id ), 403 );

wp_set_current_user( 1 );
wp_untrash_post( $draft_id );
$restored = mcp_call( 'get-document', array( 'pageId' => $draft_id ) );
mcp_assert( 'Onboarding Guide' === $restored['title'], '#20 restored page should be readable again' );

mcp_feature( 20 );

// ============================================================================
// #21 — Nest pages under one another & sibling ordering
// ============================================================================

wp_set_current_user( 1 );

// Reject missing parent instead of silently creating a top-level page.
$before_count = (int) wp_count_posts( 'page' )->draft + (int) wp_count_posts( 'page' )->publish + (int) wp_count_posts( 'page' )->private;
mcp_denied( 'create-document', array( 'title' => 'Orphan Attempt', 'parentId' => 999999 ), 403 );
$after_count = (int) wp_count_posts( 'page' )->draft + (int) wp_count_posts( 'page' )->publish + (int) wp_count_posts( 'page' )->private;
mcp_assert( $before_count === $after_count, '#21 missing parent must fail without silently creating a top-level page' );

// Reject inaccessible private parent for a user who can create pages if restricted (e.g. contributor/custom author).
$page_author_id = wp_insert_user(
	array(
		'user_login' => 'pages_author',
		'user_email' => 'pages_author@example.test',
		'user_pass'  => 'StrongPass123!',
		'role'       => 'author',
	)
);
$page_author = get_user_by( 'id', $page_author_id );
$page_author->add_cap( 'edit_pages' );
wp_set_current_user( $page_author_id );
$own_draft = mcp_call( 'create-document', array( 'title' => 'No transfer rights' ) );
mcp_denied( 'update-document', array( 'pageId' => $own_draft['id'], 'authorId' => 1 ), 403 );
mcp_assert( (int) get_post( $own_draft['id'] )->post_author === $page_author_id, '#20 editing one’s own draft grants no reassignment rights' );
mcp_denied( 'create-document', array( 'title' => 'Under Secret', 'parentId' => $unshared_id ), 403 );

// Build a 3-level hierarchy with sibling ordering.
wp_set_current_user( 1 );
$atlas_root = mcp_call(
	'create-document',
	array(
		'title'   => 'Atlas Project',
		'content' => $wp_mem_para( 'Top-level project hub.' ),
		'status'  => 'publish',
		'public'  => true,
	)
);
$atlas_id = (int) $atlas_root['id'];

$meeting = mcp_call(
	'create-document',
	array(
		'title'     => 'Meeting Notes',
		'content'   => $wp_mem_para( 'Weekly notes.' ),
		'parentId'  => $atlas_id,
		'menuOrder' => 2,
		'status'    => 'publish',
		'public'    => true,
	)
);
$decisions = mcp_call(
	'create-document',
	array(
		'title'     => 'Decisions',
		'content'   => $wp_mem_para( 'Architecture decisions.' ),
		'parentId'  => $atlas_id,
		'menuOrder' => 2,
		'status'    => 'publish',
		'public'    => true,
	)
);
$brief = mcp_call(
	'create-document',
	array(
		'title'     => 'Atlas Brief',
		'content'   => $wp_mem_para( 'Brief overview.' ),
		'parentId'  => $atlas_id,
		'menuOrder' => 1,
		'status'    => 'publish',
		'public'    => true,
	)
);
$kickoff = mcp_call(
	'create-document',
	array(
		'title'    => 'Kickoff Notes',
		'content'  => $wp_mem_para( 'First meeting summary.' ),
		'parentId' => (int) $brief['id'],
		'status'   => 'publish',
		'public'   => true,
	)
);
$private_child = mcp_call(
	'create-document',
	array(
		'title'     => 'Private Roadmap',
		'content'   => $wp_mem_para( 'Confidential.' ),
		'parentId'  => $atlas_id,
		'menuOrder' => 3,
		'status'    => 'private',
	)
);
$retired_child = mcp_call(
	'create-document',
	array(
		'title'     => 'Retired Spec',
		'content'   => $wp_mem_para( 'Old spec.' ),
		'parentId'  => $atlas_id,
		'menuOrder' => 1,
		'status'    => 'publish',
		'public'    => true,
	)
);
wp_trash_post( (int) $retired_child['id'] );

// Admin sees full 3-level hierarchy including private child, excluding trashed child.
$admin_tree = mcp_call( 'get-page-hierarchy', array( 'parentId' => $atlas_id ) );
$admin_child_titles = array_column( $admin_tree['pages'], 'title' );
mcp_assert(
	array( 'Atlas Brief', 'Decisions', 'Meeting Notes', 'Private Roadmap' ) === $admin_child_titles,
	'#21 admin hierarchy should order siblings by menuOrder then title and exclude trashed pages'
);
mcp_assert(
	1 === count( $admin_tree['pages'][0]['children'] ) && 'Kickoff Notes' === $admin_tree['pages'][0]['children'][0]['title'],
	'#21 3rd level grandchild Kickoff Notes should appear under Atlas Brief'
);

// Reader sees only public descendants in exact order; Private Roadmap and Retired Spec absent.
wp_set_current_user( 3 );
$reader_tree = mcp_call( 'get-page-hierarchy', array( 'parentId' => $atlas_id ) );
$reader_child_titles = array_column( $reader_tree['pages'], 'title' );
mcp_assert(
	array( 'Atlas Brief', 'Decisions', 'Meeting Notes' ) === $reader_child_titles,
	'#21 reader hierarchy must hide private and trashed siblings'
);
mcp_assert(
	1 === count( $reader_tree['pages'][0]['children'] ) && 'Kickoff Notes' === $reader_tree['pages'][0]['children'][0]['title'],
	'#21 reader should see public grandchild'
);

// Root-level workspace hierarchy call (parentId omitted) succeeds and omits private pages for reader.
$reader_root_tree = mcp_call( 'get-page-hierarchy' );
mcp_assert( 0 === $reader_root_tree['parentId'] && $reader_root_tree['total'] > 0, '#21 root hierarchy should return readable pages' );
mcp_assert( ! str_contains( wp_json_encode( $reader_root_tree ), 'Private Roadmap' ), '#21 root hierarchy must never disclose private titles to reader' );
mcp_denied( 'get-page-hierarchy', array( 'parentId' => (int) $private_child['id'] ), 403 );

// maxDepth: 1 returns direct children only without grandchildren.
$shallow_tree = mcp_call( 'get-page-hierarchy', array( 'parentId' => $atlas_id, 'maxDepth' => 1 ) );
mcp_assert( empty( $shallow_tree['pages'][0]['children'] ), '#21 maxDepth 1 should omit grandchildren' );

// Reorder siblings with reorder-pages and verify atomic validation + persistence.
wp_set_current_user( 1 );
mcp_denied(
	'reorder-pages',
	array( 'parentId' => $atlas_id, 'pageIds' => array( (int) $brief['id'], (int) $brief['id'] ) ),
	400
);
mcp_denied(
	'reorder-pages',
	array( 'parentId' => $atlas_id, 'pageIds' => array( (int) $brief['id'], (int) $kickoff['id'] ) ),
	400
);

wp_set_current_user( 3 );
mcp_denied(
	'reorder-pages',
	array( 'parentId' => $atlas_id, 'pageIds' => array( (int) $meeting['id'], (int) $brief['id'], (int) $decisions['id'] ) ),
	403
);

wp_set_current_user( 1 );
$reordered = mcp_call(
	'reorder-pages',
	array(
		'parentId' => $atlas_id,
		'pageIds'  => array( (int) $meeting['id'], (int) $decisions['id'], (int) $brief['id'] ),
	)
);
$reordered_titles = array_slice( array_column( $reordered['pages'], 'title' ), 0, 3 );
mcp_assert(
	array( 'Meeting Notes', 'Decisions', 'Atlas Brief' ) === $reordered_titles,
	'#21 reorder-pages should persist new sibling order'
);

$atlas_doc = mcp_call( 'get-document', array( 'pageId' => $atlas_id ) );
mcp_assert(
	array( 'Meeting Notes', 'Decisions', 'Atlas Brief' ) === array_slice( array_column( $atlas_doc['children'], 'title' ), 0, 3 ),
	'#21 get-document children should reflect persisted sibling order'
);

mcp_feature( 21 );

// ============================================================================
// #22 — Move a page to a new parent (and cycle prevention)
// ============================================================================

wp_set_current_user( 1 );
$product = mcp_call( 'create-document', array( 'title' => 'Product', 'status' => 'publish', 'public' => true ) );
$eng     = mcp_call( 'create-document', array( 'title' => 'Engineering', 'status' => 'publish', 'public' => true ) );
$api     = mcp_call( 'create-document', array( 'title' => 'API Spec', 'parentId' => (int) $product['id'], 'status' => 'publish', 'public' => true ) );
$auth    = mcp_call( 'create-document', array( 'title' => 'Auth Flow', 'parentId' => (int) $api['id'], 'status' => 'publish', 'public' => true ) );
$roadmap = mcp_call( 'create-document', array( 'title' => 'Roadmap', 'parentId' => (int) $product['id'], 'status' => 'publish', 'public' => true ) );

// Reader cannot move pages.
wp_set_current_user( 3 );
mcp_denied( 'move-page', array( 'pageId' => (int) $api['id'], 'parentId' => (int) $eng['id'] ), 403 );

// Admin moves API Spec (with Auth Flow subtree) from Product to Engineering.
wp_set_current_user( 1 );
$moved = mcp_call(
	'move-page',
	array(
		'pageId'    => (int) $api['id'],
		'parentId'  => (int) $eng['id'],
		'menuOrder' => 1,
	)
);
mcp_assert( (int) $api['id'] === $moved['id'], '#22 move-page must retain page ID' );
mcp_assert( (int) $product['id'] === $moved['previousParentId'], '#22 move-page should report previousParentId' );
mcp_assert( (int) $eng['id'] === $moved['parentId'], '#22 move-page should update parentId' );
mcp_assert( array( 'Engineering' ) === array_column( $moved['ancestors'], 'title' ), '#22 move-page should return updated ancestors' );
mcp_assert( array( 'Auth Flow' ) === array_column( $moved['children'], 'title' ), '#22 move-page must preserve child subtree' );

$product_after = mcp_call( 'get-document', array( 'pageId' => (int) $product['id'] ) );
mcp_assert( array( 'Roadmap' ) === array_column( $product_after['children'], 'title' ), '#22 old parent should keep remaining children only' );

$auth_after = mcp_call( 'get-document', array( 'pageId' => (int) $auth['id'] ) );
mcp_assert( array( 'Engineering', 'API Spec' ) === array_column( $auth_after['ancestors'], 'title' ), '#22 grandchild breadcrumbs should follow moved parent' );

// Reject self-parent, descendant cycle, non-page posts, and missing destination.
mcp_denied( 'move-page', array( 'pageId' => (int) $eng['id'], 'parentId' => (int) $eng['id'] ), 400 );
mcp_denied( 'move-page', array( 'pageId' => (int) $eng['id'], 'parentId' => (int) $api['id'] ), 400 );
mcp_denied( 'move-page', array( 'pageId' => (int) $eng['id'], 'parentId' => (int) $auth['id'] ), 400 );
mcp_denied( 'move-page', array( 'pageId' => (int) $api['id'], 'parentId' => 999999 ), 403 );
mcp_denied( 'move-page', array( 'pageId' => (int) $private_post['id'], 'parentId' => 0 ), 403 );
mcp_denied( 'update-document', array( 'pageId' => (int) $eng['id'], 'parentId' => (int) $auth['id'] ), 400 );

// Promote API Spec to root (parentId 0) and confirm Auth Flow stays underneath it.
$promoted = mcp_call( 'move-page', array( 'pageId' => (int) $api['id'], 'parentId' => 0 ) );
mcp_assert( 0 === $promoted['parentId'] && empty( $promoted['ancestors'] ), '#22 promoted page should be top level with empty ancestors' );
mcp_assert( array( 'Auth Flow' ) === array_column( $promoted['children'], 'title' ), '#22 subtree must stay intact after promoting to root' );

// Post-name permalinks: descendant paths, duplicate slugs, successive moves, and access changes.
$prev_permalink_22 = get_option( 'permalink_structure', '' );
update_option( 'permalink_structure', '/%postname%/' );
flush_rewrite_rules( false );

try {
	$hub_a = mcp_call( 'create-document', array( 'title' => 'Hub Alpha', 'status' => 'publish', 'public' => true ) );
	$hub_b = mcp_call( 'create-document', array( 'title' => 'Hub Beta', 'status' => 'publish', 'public' => true ) );
	$hub_c = mcp_call( 'create-document', array( 'title' => 'Hub Gamma', 'status' => 'publish', 'public' => true ) );

	$ov_a = mcp_call(
		'create-document',
		array(
			'title'    => 'Overview',
			'content'  => $wp_mem_para( 'Alpha overview.' ),
			'parentId' => (int) $hub_a['id'],
			'status'   => 'publish',
			'public'   => true,
		)
	);
	$ov_b = mcp_call(
		'create-document',
		array(
			'title'    => 'Overview',
			'content'  => $wp_mem_para( 'Beta overview.' ),
			'parentId' => (int) $hub_b['id'],
			'status'   => 'publish',
			'public'   => true,
		)
	);
	$ov_sub = mcp_call(
		'create-document',
		array(
			'title'    => 'Deep Detail',
			'content'  => $wp_mem_para( 'Nested detail under Alpha overview.' ),
			'parentId' => (int) $ov_a['id'],
			'status'   => 'publish',
			'public'   => true,
		)
	);
	preg_match( '/"wpMemBlockId":"([^"]+)"/', $ov_sub['rawContent'], $sub_blk_m );
	$sub_block_id = $sub_blk_m[1] ?? '';
	mcp_assert( '' !== $sub_block_id, '#22 descendant should have a persistent block ID' );
	$old_sub_href = home_url( '/hub-alpha/overview/deep-detail/#block-' . $sub_block_id );

	// Move Alpha Overview to Hub Gamma, then to root (successive moves).
	$move1 = mcp_call( 'move-page', array( 'pageId' => (int) $ov_a['id'], 'parentId' => (int) $hub_c['id'] ) );
	mcp_assert( (int) $ov_a['id'] === $move1['id'] && (int) $hub_c['id'] === $move1['parentId'], '#22 first move updates parent while preserving identity' );
	mcp_assert( array( 'Hub Gamma' ) === array_column( $move1['ancestors'], 'title' ), '#22 first move updates trail' );

	$move2 = mcp_call( 'move-page', array( 'pageId' => (int) $ov_a['id'], 'parentId' => 0 ) );
	mcp_assert( 0 === $move2['parentId'] && empty( $move2['ancestors'] ), '#22 second move promotes to root' );

	// Both original and intermediate paths for moved page and descendant map uniquely to Alpha Overview / Deep Detail (never Beta Overview).
	$res_ov_old   = wp_mem_feature_22_resolve_old_path( 'hub-alpha/overview' );
	$res_ov_mid   = wp_mem_feature_22_resolve_old_path( 'hub-gamma/overview' );
	$res_sub_old  = wp_mem_feature_22_resolve_old_path( 'hub-alpha/overview/deep-detail' );
	$res_sub_mid  = wp_mem_feature_22_resolve_old_path( 'hub-gamma/overview/deep-detail' );
	mcp_assert( 'unique' === $res_ov_old['status'] && (int) $ov_a['id'] === $res_ov_old['page_id'], '#22 duplicate-slug old path resolves unambiguously to moved Alpha Overview, not Beta Overview' );
	mcp_assert( 'unique' === $res_ov_mid['status'] && (int) $ov_a['id'] === $res_ov_mid['page_id'], '#22 intermediate path after successive moves resolves directly to Alpha Overview' );
	mcp_assert( 'unique' === $res_sub_old['status'] && (int) $ov_sub['id'] === $res_sub_old['page_id'], '#22 old descendant path resolves unambiguously after parent moves' );
	mcp_assert( 'unique' === $res_sub_mid['status'] && (int) $ov_sub['id'] === $res_sub_mid['page_id'], '#22 intermediate descendant path resolves unambiguously' );
	mcp_assert( true === wp_mem_feature_22_should_block_404_guess( 'unrecorded-parent/overview' ), '#22 unrecorded hierarchical duplicate-slug path blocks same-slug guessing' );

	// Reader can resolve the moved descendant via old path and reads updated trail via MCP.
	wp_set_current_user( 3 );
	$reader_sub_doc = mcp_call( 'get-document', array( 'pageId' => (int) $ov_sub['id'] ) );
	mcp_assert( array( 'Overview' ) === array_column( $reader_sub_doc['ancestors'], 'title' ), '#22 reader sees updated trail after successive moves' );
	$reader_old_link = mcp_call( 'resolve-block-link', array( 'href' => $old_sub_href ) );
	mcp_assert( (int) $ov_sub['id'] === $reader_old_link['pageId'], '#22 reader resolves old descendant path via MCP' );

	// Make descendant private -> reader is denied on direct lookup and old-path lookup.
	wp_set_current_user( 1 );
	mcp_call( 'update-document', array( 'pageId' => (int) $ov_sub['id'], 'public' => false ) );
	wp_set_current_user( 3 );
	mcp_denied( 'get-document', array( 'pageId' => (int) $ov_sub['id'] ), 403 );
	mcp_denied( 'resolve-block-link', array( 'href' => $old_sub_href ), 403 );
	mcp_assert( false === wp_mem_feature_22_can_read_target( (int) $ov_sub['id'], 3 ), '#22 denied moved target must not redirect unauthorized reader' );
	wp_set_current_user( 1 );
	mcp_assert( (int) $ov_b['id'] > 0, '#22 sibling duplicate-slug page stays distinct' );
} finally {
	update_option( 'permalink_structure', $prev_permalink_22 );
	flush_rewrite_rules( false );
}

mcp_feature( 22 );

// ============================================================================
// #23 — Make a copy of a page (duplicate-page)
// ============================================================================

wp_set_current_user( 1 );
$projects = mcp_call( 'create-document', array( 'title' => 'Projects', 'status' => 'publish', 'public' => true ) );
$nested_blocks = implode(
	"\n",
	array(
		$wp_mem_para( 'Confidential compensation bands.' ),
		'<!-- wp:group {"layout":{"type":"constrained"}} -->',
		'<div class="wp-block-group">',
		$wp_mem_heading( 'Levels', 2 ),
		$wp_mem_para( 'Senior band starts at level 5.' ),
		'</div>',
		'<!-- /wp:group -->',
	)
);
$salary_src = mcp_call(
	'create-document',
	array(
		'title'         => 'Salary Bands',
		'content'       => $nested_blocks,
		'parentId'      => (int) $projects['id'],
		'excerpt'       => 'Annual comp bands.',
		'commentStatus' => 'closed',
		'status'        => 'private',
	)
);
$salary_id = (int) $salary_src['id'];
preg_match_all( '/"wpMemBlockId":"([^"]+)"/', $salary_src['rawContent'], $src_matches );
$src_block_ids = $src_matches[1] ?? array();
mcp_assert( count( $src_block_ids ) >= 3, '#23 source page should have persistent wpMemBlockIds assigned on save' );

// Reader cannot duplicate private or public pages.
wp_set_current_user( 3 );
mcp_denied( 'duplicate-page', array( 'pageId' => $salary_id ), 403 );
mcp_denied( 'duplicate-page', array( 'pageId' => (int) $projects['id'] ), 403 );

// Admin duplicates nested private page twice.
wp_set_current_user( 1 );
$copy1 = mcp_call( 'duplicate-page', array( 'pageId' => $salary_id ) );
$copy2 = mcp_call( 'duplicate-page', array( 'pageId' => $salary_id ) );

mcp_assert( $copy1['id'] !== $salary_id && $copy2['id'] !== $salary_id && $copy1['id'] !== $copy2['id'], '#23 duplicates must have distinct IDs' );
mcp_assert( 'draft' === $copy1['status'] && 'draft' === $copy2['status'], '#23 duplicates must start as drafts' );
mcp_assert( (int) $projects['id'] === $copy1['parentId'] && (int) $projects['id'] === $copy2['parentId'], '#23 duplicates must preserve parentId' );
mcp_assert( $copy1['slug'] !== $copy2['slug'] && '' !== $copy1['slug'] && '' !== $copy2['slug'], '#23 repeated duplicates must receive unique slugs' );
mcp_assert( 'Copy of Salary Bands' === $copy1['title'], '#23 duplicate title should be prefixed' );

$copy1_doc = mcp_call( 'get-document', array( 'pageId' => (int) $copy1['id'] ) );
$copy2_doc = mcp_call( 'get-document', array( 'pageId' => (int) $copy2['id'] ) );
mcp_assert( 'Annual comp bands.' === $copy1_doc['excerpt'] && 'closed' === $copy1_doc['commentStatus'], '#23 duplicate must preserve excerpt and commentStatus' );

preg_match_all( '/"wpMemBlockId":"([^"]+)"/', $copy1_doc['rawContent'], $c1_matches );
preg_match_all( '/"wpMemBlockId":"([^"]+)"/', $copy2_doc['rawContent'], $c2_matches );
$c1_ids = $c1_matches[1] ?? array();
$c2_ids = $c2_matches[1] ?? array();
mcp_assert( count( $c1_ids ) >= 3 && count( $c2_ids ) >= 3, '#23 duplicates should retain linkable blocks with fresh IDs' );
mcp_assert( empty( array_intersect( $src_block_ids, $c1_ids ) ), '#23 copy 1 block IDs must not collide with source' );
mcp_assert( empty( array_intersect( $src_block_ids, $c2_ids ) ), '#23 copy 2 block IDs must not collide with source' );
mcp_assert( empty( array_intersect( $c1_ids, $c2_ids ) ), '#23 copy 1 and copy 2 block IDs must not collide with each other' );

// Editing copy 1 leaves source and copy 2 unchanged.
mcp_call( 'update-document', array( 'pageId' => (int) $copy1['id'], 'title' => 'Revised Bands', 'content' => $wp_mem_para( 'Changed copy 1.' ) ) );
$src_reloaded = mcp_call( 'get-document', array( 'pageId' => $salary_id ) );
mcp_assert( 'Salary Bands' === $src_reloaded['title'] && str_contains( $src_reloaded['html'], 'Confidential compensation bands.' ), '#23 editing duplicate must leave source unchanged' );

// Reader cannot read private duplicate copies.
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => (int) $copy1['id'] ), 403 );
mcp_denied( 'get-document', array( 'pageId' => (int) $copy2['id'] ), 403 );

// Optional destination parentId on duplicate-page validates target, supports root (0), and rejects missing parent.
wp_set_current_user( 1 );
mcp_denied( 'duplicate-page', array( 'pageId' => (int) $projects['id'], 'parentId' => 999999 ), 403 );
$copy_under_eng = mcp_call( 'duplicate-page', array( 'pageId' => (int) $projects['id'], 'parentId' => (int) $eng['id'] ) );
mcp_assert( (int) $eng['id'] === $copy_under_eng['parentId'], '#23 duplicate-page should support explicit destination parentId' );
$copy_at_root = mcp_call( 'duplicate-page', array( 'pageId' => $salary_id, 'parentId' => 0 ) );
mcp_assert( 0 === $copy_at_root['parentId'], '#23 duplicate-page should support promoting duplicate to top level (parentId 0)' );

// Verify strict metadata allowlist and isolated sharing/discussion state on duplicate.
update_post_meta( $salary_id, '_wp_page_template', 'template-brief.php' );
update_post_meta( $salary_id, '_thumbnail_id', 9991 );
update_post_meta( $salary_id, '_wp_mem_editorial_notes', array( array( 'id' => 'note_orig', 'body' => 'Private source note' ) ) );
update_post_meta( $salary_id, '_wp_mem_resharing_policy', 'owner_only' );
update_post_meta( $salary_id, '_wp_mem_wiki_review_status', 'verified' );
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		$salary_id,
		array(
			array( 'id' => 'grt_active', 'page_id' => $salary_id, 'user_id' => 3, 'level' => 'view', 'created_at' => time(), 'revoked_at' => 0 ),
			array( 'id' => 'grt_revoked', 'page_id' => $salary_id, 'user_id' => 2, 'level' => 'view', 'created_at' => time() - 60, 'revoked_at' => time() - 10 ),
		)
	);
}
if ( function_exists( 'wp_mem_sharing_save_links' ) ) {
	wp_mem_sharing_save_links( $salary_id, array( array( 'id' => 'lnk_orig', 'page_id' => $salary_id, 'level' => 'view', 'token_hash' => 'abc', 'revoked_at' => 0 ) ) );
}

$isolated_rest = wp_mem_mcp_request( 'POST', '/pages/' . $salary_id . '/duplicate' );
mcp_assert( ! is_wp_error( $isolated_rest ) && ! empty( $isolated_rest['id'] ), '#23 REST duplicate should succeed' );
mcp_assert( str_contains( (string) ( $isolated_rest['embedEditUrl'] ?? '' ), 'wp_mem_embed=1' ), '#23 REST duplicate exposes embedEditUrl' );
mcp_assert( str_contains( (string) ( $isolated_rest['workspaceEditUrl'] ?? '' ), '#/edit/' . (int) $isolated_rest['id'] ), '#23 REST duplicate exposes workspaceEditUrl' );

$isolated_id = (int) $isolated_rest['id'];
mcp_assert( get_current_user_id() === mcp_call( 'get-document', array( 'pageId' => $isolated_id ) )['ownerId'], '#20 a duplicate credits the copying user' );
mcp_assert( 'template-brief.php' === get_post_meta( $isolated_id, '_wp_page_template', true ), '#23 allowlisted page template is copied' );
mcp_assert( '9991' === (string) get_post_meta( $isolated_id, '_thumbnail_id', true ), '#23 allowlisted featured media is copied' );
mcp_assert( '' === get_post_meta( $isolated_id, '_wp_mem_editorial_notes', true ), '#23 private editorial notes are not copied' );
mcp_assert( '' === get_post_meta( $isolated_id, '_wp_mem_sharing_grants', true ), '#23 active and revoked sharing grants are not copied' );
mcp_assert( '' === get_post_meta( $isolated_id, '_wp_mem_sharing_links', true ), '#23 sharing links are not copied' );
mcp_assert( '' === get_post_meta( $isolated_id, '_wp_mem_resharing_policy', true ), '#23 resharing policy is not copied' );
mcp_assert( '' === get_post_meta( $isolated_id, '_wp_mem_wiki_review_status', true ), '#23 wiki review status is not copied' );

$copy_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $isolated_id ) );
mcp_assert( empty( $copy_sharing['grants'] ) && empty( $copy_sharing['links'] ) && empty( $copy_sharing['invites'] ), '#23 duplicated page starts with clean sharing state in MCP' );
$copy_disc = mcp_call( 'get-discussions', array( 'pageId' => $isolated_id ) );
mcp_assert( empty( $copy_disc['notes'] ) && empty( $copy_disc['comments'] ), '#23 duplicated page starts with clean discussion state in MCP' );

// Reader who had a grant on the original cannot read or discuss the duplicate.
wp_set_current_user( 3 );
mcp_assert( 'Salary Bands' === mcp_call( 'get-document', array( 'pageId' => $salary_id ) )['title'], '#23 reader still reads original granted page' );
mcp_denied( 'get-document', array( 'pageId' => $isolated_id ), 403 );
mcp_denied( 'get-discussions', array( 'pageId' => $isolated_id ), 403 );
wp_set_current_user( 1 );
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants( $salary_id, array() );
}

mcp_feature( 23 );

// ============================================================================
// #26 — Backlinks to pages that cite the current page
// ============================================================================

wp_set_current_user( 1 );
$adr = mcp_call(
	'create-document',
	array(
		'title'   => 'ADR 014 Caching',
		'content' => $wp_mem_para( 'Cache layer design.' ),
		'status'  => 'publish',
		'public'  => true,
	)
);
$adr_id   = (int) $adr['id'];
$adr_link = $adr['permalink'];

// Self-link must be excluded.
mcp_call(
	'update-document',
	array(
		'pageId'  => $adr_id,
		'content' => $wp_mem_para( 'Top of <a href="' . esc_url( $adr_link ) . '">this document</a>.' ),
	)
);
$self_only = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 0 === $self_only['count'] && empty( $self_only['backlinks'] ), '#26 self-links must be excluded from backlinks' );

$nav_cite = implode(
	"\n",
	array(
		'<!-- wp:navigation {"overlayMenu":"never"} -->',
		'<!-- wp:navigation-link {"label":"ADR 014 Caching","type":"page","id":' . $adr_id . ',"url":"' . esc_url_raw( $adr_link ) . '","kind":"post-type"} /-->',
		'<!-- /wp:navigation -->',
	)
);

// Checkout Brief cites ADR twice (inline + navigation-link) -> must deduplicate.
$checkout = mcp_call(
	'create-document',
	array(
		'title'   => 'Checkout Brief',
		'content' => $wp_mem_para( 'See <a href="' . esc_url( $adr_link ) . '">caching ADR</a>.' ) . "\n" . $nav_cite,
		'status'  => 'publish',
		'public'  => true,
	)
);
$perf = mcp_call(
	'create-document',
	array(
		'title'   => 'Perf Review',
		'content' => $wp_mem_para( 'Latency targets in <a href="' . esc_url( $adr_link ) . '">ADR 014</a>.' ),
		'status'  => 'publish',
		'public'  => true,
	)
);
$exec_budget = mcp_call(
	'create-document',
	array(
		'title'   => 'Executive Budget',
		'content' => $nav_cite,
		'status'  => 'private',
	)
);
$draft_postmortem = mcp_call(
	'create-document',
	array(
		'title'   => 'Draft Postmortem',
		'content' => $nav_cite,
		'status'  => 'draft',
	)
);

// Admin sees all 4 unique backlinks.
$admin_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 4 === $admin_bl['count'] && 4 === count( $admin_bl['backlinks'] ), '#26 admin should see 4 deduplicated backlinks' );

// Reader sees ONLY the 2 published backlinks; restricted sources disclose neither titles nor counts.
wp_set_current_user( 3 );
$reader_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 2 === $reader_bl['count'], '#26 reader count must exclude restricted sources' );
mcp_assert( array( 'Checkout Brief', 'Perf Review' ) === array_column( $reader_bl['backlinks'], 'title' ), '#26 reader must only see public citing pages' );
mcp_assert( ! str_contains( wp_json_encode( $reader_bl ), 'Executive Budget' ), '#26 private citing title must never be disclosed' );
mcp_assert( ! str_contains( wp_json_encode( $reader_bl ), 'Draft Postmortem' ), '#26 draft citing title must never be disclosed' );

// Reader cannot query backlinks for a private target page.
mcp_denied( 'get-backlinks', array( 'pageId' => (int) $exec_budget['id'] ), 403 );

// Trash and restore reconciliation.
wp_set_current_user( 1 );
wp_trash_post( (int) $perf['id'] );
$admin_after_trash = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 3 === $admin_after_trash['count'], '#26 trashed citing page must disappear from admin backlinks' );
wp_set_current_user( 3 );
$after_trash_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 1 === $after_trash_bl['count'] && array( 'Checkout Brief' ) === array_column( $after_trash_bl['backlinks'], 'title' ), '#26 trashed citing page must disappear from reader backlinks' );

wp_set_current_user( 1 );
wp_untrash_post( (int) $perf['id'] );
$admin_after_restore = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 4 === $admin_after_restore['count'], '#26 restored citing page must be re-indexed for admin' );
// WordPress restores trashed posts as drafts, so reader still does not see it until published publicly.
wp_set_current_user( 3 );
$reader_after_draft_restore = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 1 === $reader_after_draft_restore['count'], '#26 restored draft citing page must stay hidden from reader until republished' );

wp_set_current_user( 1 );
mcp_call( 'update-document', array( 'pageId' => (int) $perf['id'], 'status' => 'publish', 'public' => true ) );
wp_set_current_user( 3 );
$after_restore_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 2 === $after_restore_bl['count'], '#26 republished citing page must reappear in reader backlinks' );

// Removing outgoing link reconciles reverse index.
wp_set_current_user( 1 );
mcp_call( 'update-document', array( 'pageId' => (int) $checkout['id'], 'content' => $wp_mem_para( 'No longer referencing cache ADR.' ) ) );
wp_set_current_user( 3 );
$after_unlink_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( 1 === $after_unlink_bl['count'] && array( 'Perf Review' ) === array_column( $after_unlink_bl['backlinks'], 'title' ), '#26 removing link must remove backlink' );

// Regression #26: workspace reader links (#/read/{id}), post-name target moves + source resave, and explicit sharing grants.
wp_set_current_user( 1 );
$ws_citer = mcp_call(
	'create-document',
	array(
		'title'   => 'Workspace Reader Citer',
		'content' => $wp_mem_para( 'Open <a href="' . esc_url( home_url( '/#/read/' . $adr_id ) ) . '">ADR in workspace</a>.' ),
		'status'  => 'publish',
		'public'  => true,
	)
);
wp_set_current_user( 3 );
$ws_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
mcp_assert( in_array( (int) $ws_citer['id'], array_column( $ws_bl['backlinks'], 'id' ), true ), '#26 workspace reader #/read/{id} link is indexed in backlinks' );

// Share private citing page Executive Budget with reader -> appears in reader backlinks, disappears on revoke.
wp_set_current_user( 1 );
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		(int) $exec_budget['id'],
		array(
			array( 'id' => 'grt_bl_26', 'page_id' => (int) $exec_budget['id'], 'user_id' => 3, 'level' => 'view', 'created_at' => time(), 'revoked_at' => 0 ),
		)
	);
	wp_set_current_user( 3 );
	$granted_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
	mcp_assert( in_array( (int) $exec_budget['id'], array_column( $granted_bl['backlinks'], 'id' ), true ), '#26 explicitly shared private citing source appears in reader backlinks' );

	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( (int) $exec_budget['id'], array() );
	wp_set_current_user( 3 );
	$revoked_bl = mcp_call( 'get-backlinks', array( 'pageId' => $adr_id ) );
	mcp_assert( ! in_array( (int) $exec_budget['id'], array_column( $revoked_bl['backlinks'], 'id' ), true ), '#26 revoking grant removes private citing source from reader backlinks' );
	mcp_assert( ! str_contains( wp_json_encode( $revoked_bl ), 'Executive Budget' ), '#26 revoked private citing title is not disclosed' );
}

// Moving target under post-name permalinks then saving an unrelated edit on citing source preserves backlink.
wp_set_current_user( 1 );
$prev_permalink_26 = get_option( 'permalink_structure', '' );
update_option( 'permalink_structure', '/%postname%/' );
flush_rewrite_rules( false );
try {
	$bl_p1     = mcp_call( 'create-document', array( 'title' => 'Area One', 'status' => 'publish', 'public' => true ) );
	$bl_p2     = mcp_call( 'create-document', array( 'title' => 'Area Two', 'status' => 'publish', 'public' => true ) );
	$bl_target = mcp_call( 'create-document', array( 'title' => 'Cache Decision', 'parentId' => (int) $bl_p1['id'], 'status' => 'publish', 'public' => true ) );
	$old_url   = $bl_target['permalink'];
	$bl_citer  = mcp_call(
		'create-document',
		array(
			'title'   => 'Service Plan',
			'content' => $wp_mem_para( 'See <a href="' . esc_url( $old_url ) . '">Cache Decision</a>.' ),
			'status'  => 'publish',
			'public'  => true,
		)
	);
	mcp_call( 'move-page', array( 'pageId' => (int) $bl_target['id'], 'parentId' => (int) $bl_p2['id'] ) );
	mcp_call(
		'update-document',
		array(
			'pageId'  => (int) $bl_citer['id'],
			'content' => $wp_mem_para( 'See <a href="' . esc_url( $old_url ) . '">Cache Decision</a>. Unrelated edit.' ),
		)
	);
	wp_set_current_user( 3 );
	$post_move_bl = mcp_call( 'get-backlinks', array( 'pageId' => (int) $bl_target['id'] ) );
	mcp_assert( array( 'Service Plan' ) === array_column( $post_move_bl['backlinks'], 'title' ), '#26 backlink survives target move and unrelated source resave under post-name permalinks' );
	wp_set_current_user( 1 );
} finally {
	update_option( 'permalink_structure', $prev_permalink_26 );
	flush_rewrite_rules( false );
}

// Regression #379 (mapped to #26/#25): contextual relatedPages on get-document enable reviewing related planning pages without returning to Home.
$workshop_root = mcp_call( 'create-document', array( 'title' => 'Workshop Ops', 'status' => 'publish', 'public' => true ) );
$team_handoff  = mcp_call( 'create-document', array( 'title' => 'Team Handoff', 'parentId' => (int) $workshop_root['id'], 'status' => 'publish', 'public' => true ) );
$working_draft = mcp_call( 'create-document', array( 'title' => 'Working Draft', 'parentId' => (int) $workshop_root['id'], 'status' => 'publish', 'public' => true ) );
$private_notes = mcp_call( 'create-document', array( 'title' => 'Private Workshop Notes', 'parentId' => (int) $workshop_root['id'], 'status' => 'private' ) );
$plan_handoff  = mcp_call(
	'create-document',
	array(
		'title'    => 'Planning Handoff',
		'parentId' => (int) $workshop_root['id'],
		'content'  => $wp_mem_para( 'Review <a href="' . esc_url( home_url( '/#/read/' . (int) $team_handoff['id'] ) ) . '">Team Handoff</a> and <a href="' . esc_url( home_url( '/#/read/' . (int) $working_draft['id'] ) ) . '">Working Draft</a>.' ),
		'status'   => 'publish',
		'public'   => true,
	)
);
$admin_handoff_doc = mcp_call( 'get-document', array( 'pageId' => (int) $team_handoff['id'] ) );
$admin_related_ids = array_column( $admin_handoff_doc['relatedPages'] ?? array(), 'id' );
mcp_assert( in_array( (int) $plan_handoff['id'], $admin_related_ids, true ) && in_array( (int) $working_draft['id'], $admin_related_ids, true ), '#26 contextual relatedPages expose related planning pages (#379)' );
mcp_assert( in_array( (int) $private_notes['id'], $admin_related_ids, true ), '#26 admin sees readable private sibling in relatedPages (#379)' );

wp_set_current_user( 3 );
$reader_handoff_doc = mcp_call( 'get-document', array( 'pageId' => (int) $team_handoff['id'] ) );
$reader_related_ids = array_column( $reader_handoff_doc['relatedPages'] ?? array(), 'id' );
mcp_assert( in_array( (int) $plan_handoff['id'], $reader_related_ids, true ) && in_array( (int) $working_draft['id'], $reader_related_ids, true ), '#26 reader sees readable contextual planning links (#379)' );
mcp_assert( ! in_array( (int) $private_notes['id'], $reader_related_ids, true ) && ! str_contains( wp_json_encode( $reader_handoff_doc ), 'Private Workshop Notes' ), '#26 reader relatedPages never disclose restricted siblings (#379)' );
wp_set_current_user( 1 );

// Regression #580: document REST and MCP return >50 readable direct children and >30 readable siblings without silent truncation while preserving permission filtering.
$bulk_parent_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Bulk Folder 580',
		'post_content'  => $wp_mem_para( 'Parent with >50 children.' ),
		'wp_mem_public' => true,
	)
);
$bulk_private_ids = array();
for ( $i = 1; $i <= 5; $i++ ) {
	$bulk_private_ids[] = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_parent'  => $bulk_parent_id,
			'post_status'  => 'private',
			'menu_order'   => 1,
			'post_title'   => sprintf( 'Bulk 580 Private %02d', $i ),
			'post_content' => $wp_mem_para( 'Hidden child.' ),
		)
	);
}
$bulk_locked_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_parent'   => $bulk_parent_id,
		'post_status'   => 'publish',
		'menu_order'    => 1,
		'post_password' => 'bulk-580-pass',
		'post_title'    => 'Bulk 580 Locked',
		'post_content'  => $wp_mem_para( 'Locked child.' ),
		'wp_mem_public' => true,
	)
);
$bulk_public_ids = array();
for ( $i = 1; $i <= 52; $i++ ) {
	$bulk_public_ids[] = wp_insert_post(
		array(
			'post_type'     => 'page',
			'post_parent'   => $bulk_parent_id,
			'post_status'   => 'publish',
			'menu_order'    => 2,
			'post_title'    => sprintf( 'Bulk 580 Child %02d', $i ),
			'post_content'  => $wp_mem_para( 'Readable child ' . $i ),
			'wp_mem_public' => true,
		)
	);
}
$bulk_first_id = $bulk_public_ids[0];
$bulk_31st_id  = $bulk_public_ids[30];
$bulk_51st_id  = $bulk_public_ids[50];
$bulk_52nd_id  = $bulk_public_ids[51];

// Admin sees all 58 children on parent and all 57 siblings on Child 01 via REST and MCP.
$admin_bulk_rest_parent = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $bulk_parent_id ) )->get_data();
$admin_bulk_child_ids   = array_column( $admin_bulk_rest_parent['children'] ?? array(), 'id' );
mcp_assert( 58 === count( $admin_bulk_child_ids ) && in_array( $bulk_51st_id, $admin_bulk_child_ids, true ) && in_array( $bulk_52nd_id, $admin_bulk_child_ids, true ), '#580 admin REST parent returns all 58 children past 50' );

$admin_bulk_rest_sib = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $bulk_first_id ) )->get_data();
$admin_bulk_sib_ids  = array_column( $admin_bulk_rest_sib['relatedPages'] ?? array(), 'id' );
mcp_assert( 57 === count( $admin_bulk_sib_ids ) && in_array( $bulk_31st_id, $admin_bulk_sib_ids, true ) && in_array( $bulk_52nd_id, $admin_bulk_sib_ids, true ), '#580 admin REST sibling returns all 57 siblings past 30' );

$admin_bulk_mcp_sib = mcp_call( 'get-document', array( 'pageId' => $bulk_first_id ) );
$admin_mcp_sib_ids  = array_column( $admin_bulk_mcp_sib['relatedPages'] ?? array(), 'id' );
mcp_assert( in_array( $bulk_31st_id, $admin_mcp_sib_ids, true ) && in_array( $bulk_52nd_id, $admin_mcp_sib_ids, true ), '#580 admin MCP get-document returns siblings past 30' );

// Reader sees all 52 readable children and all 51 readable siblings, and zero private or password-locked pages.
wp_set_current_user( 3 );
$reader_bulk_rest_parent = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $bulk_parent_id ) )->get_data();
$reader_bulk_child_ids   = array_column( $reader_bulk_rest_parent['children'] ?? array(), 'id' );
mcp_assert( 52 === count( $reader_bulk_child_ids ) && in_array( $bulk_51st_id, $reader_bulk_child_ids, true ) && in_array( $bulk_52nd_id, $reader_bulk_child_ids, true ), '#580 reader REST parent returns all 52 readable children past 50' );
mcp_assert( ! in_array( $bulk_locked_id, $reader_bulk_child_ids, true ) && empty( array_intersect( $bulk_private_ids, $reader_bulk_child_ids ) ), '#580 reader REST parent excludes private and locked children' );

$reader_bulk_rest_sib = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $bulk_first_id ) )->get_data();
$reader_bulk_sib_ids  = array_column( $reader_bulk_rest_sib['relatedPages'] ?? array(), 'id' );
mcp_assert( 51 === count( $reader_bulk_sib_ids ) && in_array( $bulk_31st_id, $reader_bulk_sib_ids, true ) && in_array( $bulk_52nd_id, $reader_bulk_sib_ids, true ), '#580 reader REST sibling returns all 51 readable siblings past 30' );
mcp_assert( ! in_array( $bulk_locked_id, $reader_bulk_sib_ids, true ) && empty( array_intersect( $bulk_private_ids, $reader_bulk_sib_ids ) ), '#580 reader REST sibling excludes private and locked siblings' );

$reader_bulk_mcp_parent = mcp_call( 'get-document', array( 'pageId' => $bulk_parent_id ) );
$reader_mcp_child_ids   = array_column( $reader_bulk_mcp_parent['children'] ?? array(), 'id' );
mcp_assert( 52 === count( $reader_mcp_child_ids ) && in_array( $bulk_52nd_id, $reader_mcp_child_ids, true ), '#580 reader MCP get-document returns all 52 readable children' );

$reader_bulk_mcp_sib = mcp_call( 'get-document', array( 'pageId' => $bulk_first_id ) );
$reader_mcp_sib_ids  = array_column( $reader_bulk_mcp_sib['relatedPages'] ?? array(), 'id' );
mcp_assert( 51 === count( $reader_mcp_sib_ids ) && in_array( $bulk_31st_id, $reader_mcp_sib_ids, true ) && in_array( $bulk_52nd_id, $reader_mcp_sib_ids, true ), '#580 reader MCP get-document returns all 51 readable siblings' );

// Reader viewing a public child under an unreadable private parent sees zero siblings and no parent disclosure.
wp_set_current_user( 1 );
$hidden_parent_580 = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Secret Parent 580',
		'post_content' => $wp_mem_para( 'Private parent.' ),
	)
);
$public_under_hidden_a = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_parent'   => $hidden_parent_580,
		'post_status'   => 'publish',
		'post_title'    => 'Public Under Hidden A',
		'post_content'  => $wp_mem_para( 'Visible child A.' ),
		'wp_mem_public' => true,
	)
);
wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_parent'   => $hidden_parent_580,
		'post_status'   => 'publish',
		'post_title'    => 'Public Under Hidden B',
		'post_content'  => $wp_mem_para( 'Visible child B.' ),
		'wp_mem_public' => true,
	)
);
wp_set_current_user( 3 );
$reader_under_hidden = mcp_call( 'get-document', array( 'pageId' => $public_under_hidden_a ) );
mcp_assert( empty( $reader_under_hidden['relatedPages'] ) && ! str_contains( wp_json_encode( $reader_under_hidden ), 'Secret Parent 580' ), '#580 unreadable parent discloses no siblings or parent title' );
wp_set_current_user( 1 );

mcp_feature( 26 );

// ============================================================================
// #27 — Copy and resolve a deep link to a specific block
// ============================================================================

wp_set_current_user( 1 );
$pricing = mcp_call(
	'create-document',
	array(
		'title'   => 'Pricing',
		'content' => implode(
			"\n",
			array(
				$wp_mem_heading( 'Pricing FAQ', 2, array( 'anchor' => 'pricing-faq' ) ),
				$wp_mem_para( 'Standard monthly plans renew automatically.' ),
				$wp_mem_para( 'Annual plans include a 20 percent discount.' ),
			)
		),
		'status'  => 'publish',
		'public'  => true,
	)
);
$pricing_id = (int) $pricing['id'];
preg_match_all( '/"wpMemBlockId":"([^"]+)"/', $pricing['rawContent'], $pricing_matches );
$pricing_block_ids = $pricing_matches[1] ?? array();
mcp_assert( 3 === count( $pricing_block_ids ), '#27 all 3 linkable blocks should receive wpMemBlockId' );

$faq_block_id      = $pricing_block_ids[0];
$discount_block_id = $pricing_block_ids[2];

$faq_link = mcp_call( 'get-block-link', array( 'pageId' => $pricing_id, 'blockId' => $faq_block_id ) );
mcp_assert( 'pricing-faq' === $faq_link['anchor'], '#27 manual HTML anchor must be preserved' );
mcp_assert( str_ends_with( $faq_link['href'], '#pricing-faq' ), '#27 href must use manual anchor fragment' );

$discount_link = mcp_call( 'get-block-link', array( 'pageId' => $pricing_id, 'blockId' => $discount_block_id ) );
mcp_assert( 'block-' . $discount_block_id === $discount_link['anchor'], '#27 generated anchor should use block-<id>' );
mcp_assert( str_ends_with( $discount_link['href'], '#block-' . $discount_block_id ), '#27 href should end with generated anchor' );

// Resolve full URL and site-relative link.
$resolved_faq = mcp_call( 'resolve-block-link', array( 'href' => $faq_link['href'] ) );
mcp_assert( $pricing_id === $resolved_faq['pageId'] && 0 === $resolved_faq['blockIndex'] && 'pricing-faq' === $resolved_faq['anchor'], '#27 manual anchor should resolve to heading at index 0' );

$relative_href = '/?page_id=' . $pricing_id . '#block-' . $discount_block_id;
$resolved_rel  = mcp_call( 'resolve-block-link', array( 'href' => $relative_href ) );
mcp_assert( $pricing_id === $resolved_rel['pageId'] && 2 === $resolved_rel['blockIndex'] && $discount_block_id === $resolved_rel['blockId'], '#27 relative local deep link should resolve' );

// Reorder blocks (prepend a new paragraph while preserving existing block IDs) and resolve again.
$reordered_content = $wp_mem_para( 'Updated pricing takes effect in April.' ) . "\n" . $pricing['rawContent'];
mcp_call( 'update-document', array( 'pageId' => $pricing_id, 'content' => $reordered_content ) );

$resolved_after_move = mcp_call( 'resolve-block-link', array( 'href' => $discount_link['href'] ) );
mcp_assert( $pricing_id === $resolved_after_move['pageId'] && 3 === $resolved_after_move['blockIndex'] && $discount_block_id === $resolved_after_move['blockId'], '#27 deep link must survive block reordering at updated index' );

$resolved_faq_after = mcp_call( 'resolve-block-link', array( 'href' => $faq_link['href'] ) );
mcp_assert( 1 === $resolved_faq_after['blockIndex'] && 'pricing-faq' === $resolved_faq_after['anchor'], '#27 manual anchor must stay stable after reordering' );

// Reader can resolve published link, but is denied once page becomes private.
wp_set_current_user( 3 );
$reader_resolved = mcp_call( 'resolve-block-link', array( 'href' => $discount_link['href'] ) );
mcp_assert( $pricing_id === $reader_resolved['pageId'], '#27 reader can resolve deep link on public page' );

wp_set_current_user( 1 );
mcp_call( 'update-document', array( 'pageId' => $pricing_id, 'status' => 'private' ) );

wp_set_current_user( 3 );
mcp_denied( 'get-block-link', array( 'pageId' => $pricing_id, 'blockId' => $discount_block_id ), 403 );
mcp_denied( 'resolve-block-link', array( 'href' => $discount_link['href'] ), 403 );

// External links and unknown block IDs are rejected.
wp_set_current_user( 1 );
mcp_denied( 'resolve-block-link', array( 'href' => 'https://evil.example/pricing#pricing-faq' ), 400 );
mcp_denied( 'resolve-block-link', array( 'href' => '//evil.example/pricing#pricing-faq' ), 400 );
mcp_denied( 'get-block-link', array( 'pageId' => $pricing_id, 'blockId' => 'b-doesnotexist' ), 404 );

mcp_feature( 27 );

// ============================================================================
// #28 — Show the path to parent pages (permission-filtered breadcrumbs)
// ============================================================================

wp_set_current_user( 1 );
$ws_root = mcp_call( 'create-document', array( 'title' => 'Workspace', 'status' => 'publish', 'public' => true ) );
$secret_dept = mcp_call(
	'create-document',
	array(
		'title'    => 'Secret Dept',
		'parentId' => (int) $ws_root['id'],
		'status'   => 'private',
	)
);
$public_faq = mcp_call(
	'create-document',
	array(
		'title'    => 'Public FAQ',
		'content'  => $wp_mem_para( 'Public answers.' ),
		'parentId' => (int) $secret_dept['id'],
		'status'   => 'publish',
		'public'   => true,
	)
);
$specs_parent = mcp_call( 'create-document', array( 'title' => 'Specs', 'parentId' => (int) $product['id'], 'status' => 'publish', 'public' => true ) );

// Admin sees full breadcrumb path including private ancestor with workspace destinations.
$admin_faq = mcp_call( 'get-document', array( 'pageId' => (int) $public_faq['id'] ) );
mcp_assert( array( 'Workspace', 'Secret Dept' ) === array_column( $admin_faq['ancestors'], 'title' ), '#28 admin should see full ancestor path' );
mcp_assert( str_contains( $admin_faq['ancestors'][0]['workspaceUrl'], '#/read/' . $ws_root['id'] ), '#28 ancestors should include workspace destination URLs' );

// Reader sees ONLY readable ancestor Workspace; Secret Dept must NOT appear.
wp_set_current_user( 3 );
$reader_faq = mcp_call( 'get-document', array( 'pageId' => (int) $public_faq['id'] ) );
mcp_assert( array( 'Workspace' ) === array_column( $reader_faq['ancestors'], 'title' ), '#28 reader breadcrumbs must omit inaccessible private ancestors' );
mcp_assert( 0 === $reader_faq['parentId'], '#28 unreadable immediate parentId must be masked to 0' );
mcp_assert( ! str_contains( wp_json_encode( $reader_faq ), 'Secret Dept' ), '#28 inaccessible ancestor title must not appear anywhere in response' );

$reader_faq_hier = mcp_call( 'get-page-hierarchy', array( 'parentId' => (int) $public_faq['id'] ) );
mcp_assert( array( 'Workspace' ) === array_column( $reader_faq_hier['ancestors'], 'title' ), '#28 hierarchy breadcrumbs must also omit inaccessible ancestors' );

// Move Public FAQ under Specs and verify breadcrumbs update for both admin and reader.
wp_set_current_user( 1 );
mcp_call( 'move-page', array( 'pageId' => (int) $public_faq['id'], 'parentId' => (int) $specs_parent['id'] ) );

wp_set_current_user( 3 );
$reader_faq_moved = mcp_call( 'get-document', array( 'pageId' => (int) $public_faq['id'] ) );
mcp_assert( array( 'Product', 'Specs' ) === array_column( $reader_faq_moved['ancestors'], 'title' ), '#28 breadcrumbs must update immediately after moving page' );

mcp_feature( 28 );

// ============================================================================
// #34 — Find text in the current document
// ============================================================================

wp_set_current_user( 1 );
$find_content = implode(
	"\n",
	array(
		$wp_mem_heading( 'Release checklist', 2 ),
		$wp_mem_para( 'Confirm the release notes and release date. Read <a href="https://example.test/hidden-attr-needle" title="hidden-title-needle">docs</a>.' ),
		'<!-- wp:list --><ul><li>Announce the release in team chat.</li></ul><!-- /wp:list -->',
		'<!-- wp:html --><!-- hidden-comment-needle --><script>var s = "hidden-script-needle";</script><style>.hidden-style-needle{display:none;}</style><!-- /wp:html -->',
	)
);
$release_doc = mcp_call(
	'create-document',
	array(
		'title'   => 'Release Guide',
		'content' => $find_content,
		'status'  => 'publish',
		'public'  => true,
	)
);
$release_id = (int) $release_doc['id'];
preg_match( '/"wpMemBlockId":"([^"]+)"/', $release_doc['rawContent'], $rel_block_match );
$rel_block_id = $rel_block_match[1] ?? '';

// Add a private page citing Release Guide to verify auto-backlinks / hidden titles are not searchable.
mcp_call(
	'create-document',
	array(
		'title'   => 'Hidden Backlink Needle',
		'content' => $wp_mem_para( '<a href="' . esc_url( $release_doc['permalink'] ) . '">Release Guide</a>' ),
		'status'  => 'private',
	)
);

$before_raw      = get_post_field( 'post_content', $release_id );
$before_modified = get_post_field( 'post_modified_gmt', $release_id );

// Search as reader across blocks with wraparound stepping.
wp_set_current_user( 3 );
$found = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'release' ) );
mcp_assert( 4 === $found['total'] && 4 === $found['returned'] && false === $found['truncated'], '#34 should find 4 case-insensitive occurrences of release across blocks' );
mcp_assert( 0 === $found['activeIndex'] && 1 === $found['nextIndex'] && 3 === $found['previousIndex'], '#34 search should initialize active/next/previous wraparound indexes' );
mcp_assert( 'Release' === $found['matches'][0]['text'] && 1 === $found['matches'][0]['position'], '#34 first match should preserve original case and 1-based position' );
mcp_assert( 0 === $found['matches'][0]['blockIndex'] && 1 === $found['matches'][1]['blockIndex'] && 1 === $found['matches'][2]['blockIndex'] && 2 === $found['matches'][3]['blockIndex'], '#34 matches should track block indexes accurately' );
mcp_assert( '' !== $found['matches'][0]['context'], '#34 matches should include surrounding context' );

$step_next = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'release', 'currentIndex' => 0, 'direction' => 'next' ) );
mcp_assert( 1 === $step_next['activeIndex'], '#34 stepping next from 0 should move to 1' );

$step_prev_wrap = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'release', 'currentIndex' => 0, 'direction' => 'previous' ) );
mcp_assert( 3 === $step_prev_wrap['activeIndex'], '#34 stepping previous from 0 should wrap to last match' );

$step_next_wrap = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'release', 'currentIndex' => 3, 'direction' => 'next' ) );
mcp_assert( 0 === $step_next_wrap['activeIndex'], '#34 stepping next from last should wrap to 0' );

// Case-sensitive search and bounded limit truncation.
$case_only = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'Release', 'caseSensitive' => true ) );
mcp_assert( 1 === $case_only['total'], '#34 caseSensitive search should match exact case only' );

$limited = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'release', 'limit' => 2 ) );
mcp_assert( 4 === $limited['total'] && 2 === $limited['returned'] && true === $limited['truncated'] && 2 === count( $limited['matches'] ), '#34 limit should bound returned matches while preserving total count' );

// Multibyte UTF-8 case-insensitive search.
wp_set_current_user( 1 );
$utf8_doc = mcp_call(
	'create-document',
	array(
		'title'   => 'Café Guide',
		'content' => $wp_mem_para( 'Visit the Café or CAFÉ terrace.' ),
		'status'  => 'publish',
		'public'  => true,
	)
);
wp_set_current_user( 3 );
$utf8_found = mcp_call( 'find-in-document', array( 'pageId' => (int) $utf8_doc['id'], 'query' => 'café' ) );
mcp_assert( 2 === $utf8_found['total'] && 'Café' === $utf8_found['matches'][0]['text'] && 'CAFÉ' === $utf8_found['matches'][1]['text'], '#34 UTF-8 case-insensitive search should match accurately' );

// Absent phrase returns zero matches and null navigation indexes.
$missing = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => 'quarterly' ) );
mcp_assert( 0 === $missing['total'] && empty( $missing['matches'] ) && null === $missing['activeIndex'], '#34 absent phrase should return 0 matches and null activeIndex' );

// Hidden text (comments, scripts, styles, tag attributes, block metadata, private backlinks) must NOT be searchable.
$hidden_needles = array(
	'hidden-comment-needle',
	'hidden-script-needle',
	'hidden-style-needle',
	'hidden-attr-needle',
	'hidden-title-needle',
	'Hidden Backlink Needle',
);
if ( '' !== $rel_block_id ) {
	$hidden_needles[] = $rel_block_id;
}
foreach ( $hidden_needles as $needle ) {
	$hidden_res = mcp_call( 'find-in-document', array( 'pageId' => $release_id, 'query' => $needle ) );
	mcp_assert( 0 === $hidden_res['total'], "#34 hidden text '{$needle}' must not be searchable" );
}

// Page remains completely unchanged after read-only find operations.
mcp_assert( $before_raw === get_post_field( 'post_content', $release_id ), '#34 find-in-document must not alter post_content' );
mcp_assert( $before_modified === get_post_field( 'post_modified_gmt', $release_id ), '#34 find-in-document must not alter post_modified_gmt' );

// Whitespace query rejected, and unauthorized reader denied on private page.
mcp_denied( 'find-in-document', array( 'pageId' => $release_id, 'query' => '   ' ), 400 );
mcp_denied( 'find-in-document', array( 'pageId' => $unshared_id, 'query' => 'Strictly' ), 403 );

mcp_feature( 34 );
