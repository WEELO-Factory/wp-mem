<?php
/**
 * Integration tests for workspace ownership transfer abilities (#359 / Notion 072)
 * through WordPress Abilities REST and the official WordPress MCP Adapter.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );

// -------------------------------------------------------------------------
// 1. Seed disposable fixture roles, users, workspace items, and exclusions
// -------------------------------------------------------------------------

add_role(
	'workspace_member_359',
	'Workspace Member 359',
	array(
		'read'                 => true,
		'edit_pages'           => true,
		'edit_private_pages'   => true,
		'edit_published_pages' => true,
		'publish_pages'        => true,
		'edit_posts'           => true,
		'edit_private_posts'   => true,
		'edit_published_posts' => true,
		'publish_posts'        => true,
		'upload_files'         => true,
	)
);

register_post_type(
	'wp_mem_unrelated_359',
	array(
		'label'       => 'Unrelated 359',
		'public'      => false,
		'show_ui'     => false,
		'supports'    => array( 'title', 'author' ),
	)
);

$password = 'Launch359-TestPass!';
$departing_id = wp_insert_user(
	array(
		'user_login'   => 'departing359',
		'user_email'   => 'departing359@example.test',
		'user_pass'    => $password,
		'display_name' => 'Departing Owner 359',
		'role'         => 'editor',
	)
);
mcp_assert( is_int( $departing_id ) && $departing_id > 0, 'Created departing fixture user' );

$successor_id = wp_insert_user(
	array(
		'user_login'   => 'successor359',
		'user_email'   => 'successor359@example.test',
		'user_pass'    => $password,
		'display_name' => 'Successor Member 359',
		'role'         => 'workspace_member_359',
	)
);
mcp_assert( is_int( $successor_id ) && $successor_id > 0, 'Created successor fixture user' );

$other_author_id = wp_insert_user(
	array(
		'user_login'   => 'otherauthor359',
		'user_email'   => 'otherauthor359@example.test',
		'user_pass'    => $password,
		'display_name' => 'Other Author 359',
		'role'         => 'editor',
	)
);
mcp_assert( is_int( $other_author_id ) && $other_author_id > 0, 'Created unaffected author fixture user' );

$author_only_id = wp_insert_user(
	array(
		'user_login'   => 'authoronly359',
		'user_email'   => 'authoronly359@example.test',
		'user_pass'    => $password,
		'display_name' => 'Author Only 359',
		'role'         => 'author',
	)
);
mcp_assert( is_int( $author_only_id ) && $author_only_id > 0, 'Created ineligible author fixture user' );

// Seed departing member's page tree, public post, database, record, associated media, and exclusions.
wp_set_current_user( $departing_id );

$parent_page_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => '359 Handoff Root',
			'post_content' => '<!-- wp:paragraph --><p>Private workspace handbook.</p><!-- /wp:paragraph -->',
			'post_status'  => 'private',
			'post_author'  => $departing_id,
			'menu_order'   => 5,
		)
	),
	true
);
mcp_assert( is_int( $parent_page_id ) && $parent_page_id > 0, 'Created departing private parent page' );

$child_page_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => '359 Handoff Runbook',
			'post_content' => '<!-- wp:paragraph --><p>Linked back to <a href="/?page_id=' . $parent_page_id . '">Root</a>.</p><!-- /wp:paragraph -->',
			'post_status'  => 'private',
			'post_author'  => $departing_id,
			'post_parent'  => $parent_page_id,
			'menu_order'   => 2,
		)
	),
	true
);
mcp_assert( is_int( $child_page_id ) && $child_page_id > 0, 'Created departing private child page' );

// Grant Subscriber (ID 3) view access on the parent page to verify grants survive transfer.
$grant_res = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $parent_page_id,
		'userId' => 3,
		'level'  => 'view',
	)
);
mcp_assert( ! empty( $grant_res['grants'] ), 'Seeded legitimate sharing grant on parent page' );

$public_post_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'     => 'post',
			'post_title'    => '359 Public Release Note',
			'post_content'  => '<!-- wp:paragraph --><p>Published announcement.</p><!-- /wp:paragraph -->',
			'post_status'   => 'publish',
			'post_author'   => $departing_id,
			'wp_mem_public' => true,
		)
	),
	true
);
mcp_assert( is_int( $public_post_id ) && 'publish' === get_post_status( $public_post_id ), 'Created departing public post' );

$db_res = mcp_call(
	'create-database',
	array(
		'title'      => '359 Ops Tracker',
		'visibility' => 'private',
	)
);
$db_id = (int) $db_res['database']['id'];
mcp_assert( $db_id > 0 && 'private' === get_post_status( $db_id ), 'Created departing private database' );

$rec_res = mcp_call(
	'create-record',
	array(
		'databaseId' => $db_id,
		'title'      => '359 Rotate Keys',
		'visibility' => 'private',
		'fields'     => array( 'status' => 'In progress' ),
	)
);
$record_id = (int) $rec_res['record']['id'];
mcp_assert( $record_id > 0 && 'private' === get_post_status( $record_id ), 'Created departing private database record' );

$attached_media_id = wp_insert_attachment(
	array(
		'post_title'     => '359 Architecture Diagram',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
		'post_author'    => $departing_id,
		'post_parent'    => $parent_page_id,
	),
	'diagram-359.png',
	$parent_page_id,
	true
);
mcp_assert( is_int( $attached_media_id ) && $attached_media_id > 0, 'Created associated attachment' );

$unassociated_media_id = wp_insert_attachment(
	array(
		'post_title'     => '359 Unattached Scratch Image',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
		'post_author'    => $departing_id,
		'post_parent'    => 0,
	),
	'unattached-359.png',
	0,
	true
);
mcp_assert( is_int( $unassociated_media_id ) && $unassociated_media_id > 0, 'Created unassociated attachment' );

$unrelated_cpt_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'   => 'wp_mem_unrelated_359',
			'post_title'  => '359 Unrelated Plugin Entry',
			'post_status' => 'publish',
			'post_author' => $departing_id,
		)
	),
	true
);
mcp_assert( is_int( $unrelated_cpt_id ) && $unrelated_cpt_id > 0, 'Created unrelated CPT item' );

// Seed another author's page that must remain untouched.
wp_set_current_user( $other_author_id );
$other_page_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => '359 Other Author Page',
			'post_content' => '<!-- wp:paragraph --><p>Must stay owned by other author.</p><!-- /wp:paragraph -->',
			'post_status'  => 'private',
			'post_author'  => $other_author_id,
		)
	),
	true
);
mcp_assert( is_int( $other_page_id ) && $other_page_id > 0, 'Created unaffected author page' );

// Confirm successor cannot edit departing member's private work before transfer.
wp_set_current_user( $successor_id );
mcp_assert( ! current_user_can( 'edit_post', $parent_page_id ), 'Successor cannot edit departing private page before transfer' );
mcp_assert( ! current_user_can( 'edit_post', $db_id ), 'Successor cannot edit departing private database before transfer' );

// -------------------------------------------------------------------------
// 2. Denied access for anonymous, Subscriber, and non-owner Editor
// -------------------------------------------------------------------------

wp_set_current_user( 0 );
mcp_denied( 'list-ownership-transfer-members', array(), 401 );
mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => $departing_id, 'toUserId' => $successor_id ), 401 );
mcp_denied(
	'transfer-ownership',
	array(
		'fromUserId'   => $departing_id,
		'toUserId'     => $successor_id,
		'previewToken' => 'placeholder',
		'confirm'      => true,
	),
	401
);

foreach ( array( 3, 2, $successor_id ) as $non_owner_id ) {
	wp_set_current_user( $non_owner_id );
	mcp_denied( 'list-ownership-transfer-members', array(), 403 );
	mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => $departing_id, 'toUserId' => $successor_id ), 403 );
	mcp_denied(
		'transfer-ownership',
		array(
			'fromUserId'   => $departing_id,
			'toUserId'     => $successor_id,
			'previewToken' => 'placeholder',
			'confirm'      => true,
		),
		403
	);
}

// -------------------------------------------------------------------------
// 3. Authorized discovery, validation rejections, and read-only preview
// -------------------------------------------------------------------------

wp_set_current_user( 1 );

if ( function_exists( 'mcp_adapter_tool' ) ) {
	$discovered = array_column( mcp_adapter_tool( 'discover-abilities' )['abilities'], 'name' );
	foreach ( array( 'wp-mem/list-ownership-transfer-members', 'wp-mem/preview-ownership-transfer', 'wp-mem/transfer-ownership' ) as $ability_name ) {
		mcp_assert( in_array( $ability_name, $discovered, true ), "MCP discovered $ability_name" );
		$info = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => $ability_name ) );
		mcp_assert( ( $info['name'] ?? '' ) === $ability_name, "MCP described $ability_name" );
	}
}

// Validation rejections: identical users, missing user, ineligible targets.
mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => $departing_id, 'toUserId' => $departing_id ), 400 );
mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => $departing_id, 'toUserId' => 999999 ), 404 );
mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => 999999, 'toUserId' => $successor_id ), 404 );
mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => $departing_id, 'toUserId' => 3 ), 422 );
mcp_denied( 'preview-ownership-transfer', array( 'fromUserId' => $departing_id, 'toUserId' => $author_only_id ), 422 );

$members = mcp_call( 'list-ownership-transfer-members' );
mcp_assert( 1 === (int) $members['siteId'], 'Member listing scoped to current site' );
mcp_assert( false === $members['coreRemoval']['deletesAccount'], 'Core removal guidance clarifies accounts are not deleted' );
$successor_ids = array_column( $members['successors'], 'id' );
mcp_assert( in_array( $successor_id, $successor_ids, true ), 'Eligible successor listed' );
mcp_assert( ! in_array( 3, $successor_ids, true ), 'Subscriber omitted from eligible successors' );
mcp_assert( ! in_array( $author_only_id, $successor_ids, true ), 'Author without edit_pages omitted from eligible successors' );

$preview = mcp_call(
	'preview-ownership-transfer',
	array(
		'fromUserId' => $departing_id,
		'toUserId'   => $successor_id,
	)
);
mcp_assert( 6 === (int) $preview['total'], 'Preview selected 6 transferable items' );
mcp_assert( 3 === (int) $preview['counts']['documents'], 'Preview counted 3 documents' );
mcp_assert( 1 === (int) $preview['counts']['databases'], 'Preview counted 1 database' );
mcp_assert( 1 === (int) $preview['counts']['records'], 'Preview counted 1 record' );
mcp_assert( 1 === (int) $preview['counts']['media'], 'Preview counted 1 associated attachment' );
mcp_assert( 1 === (int) $preview['excluded']['unassociatedMedia'], 'Preview excluded unassociated attachment' );
mcp_assert( 1 === (int) $preview['excluded']['unrelatedTypes'], 'Preview excluded unrelated CPT item' );
mcp_assert( 2 === (int) $preview['removalBlockers']['total'], 'Preview removalBlockers surfaced both non-workspace blockers' );
mcp_assert( 1 === (int) $preview['removalBlockers']['unassociatedMedia'] && 1 === (int) $preview['removalBlockers']['unrelatedTypes'], 'Preview removalBlockers broke down unassociated media and unrelated CPT' );
mcp_assert( false === $preview['removalBlockers']['canRemoveDirectly'] && true === $preview['removalBlockers']['requiresCoreReassignment'], 'Preview removalBlockers flagged core reassignment requirement' );
mcp_assert( true === $preview['canConfirm'], 'Preview allows confirmation' );
mcp_assert( is_string( $preview['previewToken'] ) && '' !== $preview['previewToken'], 'Preview returned token' );

// Unconfirmed request rejected without modifying posts.
mcp_denied(
	'transfer-ownership',
	array(
		'fromUserId'   => $departing_id,
		'toUserId'     => $successor_id,
		'previewToken' => $preview['previewToken'],
		'confirm'      => false,
	),
	400
);
mcp_assert( (int) get_post_field( 'post_author', $parent_page_id ) === $departing_id, 'Unconfirmed transfer left posts unchanged' );

// -------------------------------------------------------------------------
// 4. Changed preview detection (409 Conflict)
// -------------------------------------------------------------------------

$late_draft_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => '359 Late Draft Page',
			'post_content' => '<!-- wp:paragraph --><p>Added after initial preview.</p><!-- /wp:paragraph -->',
			'post_status'  => 'draft',
			'post_author'  => $departing_id,
		)
	),
	true
);
mcp_assert( is_int( $late_draft_id ) && $late_draft_id > 0, 'Inserted post after initial preview' );

mcp_denied(
	'transfer-ownership',
	array(
		'fromUserId'   => $departing_id,
		'toUserId'     => $successor_id,
		'previewToken' => $preview['previewToken'],
		'confirm'      => true,
	),
	409
);
mcp_assert( (int) get_post_field( 'post_author', $parent_page_id ) === $departing_id, 'Stale preview conflict wrote zero items' );

$updated_preview = mcp_call(
	'preview-ownership-transfer',
	array(
		'fromUserId' => $departing_id,
		'toUserId'   => $successor_id,
	)
);
mcp_assert( 7 === (int) $updated_preview['total'], 'Updated preview includes late draft' );
mcp_assert( $updated_preview['previewToken'] !== $preview['previewToken'], 'Updated preview issued new token' );

// -------------------------------------------------------------------------
// 5. Partial write failure reporting and safe idempotent retry
// -------------------------------------------------------------------------

$fail_child_once = static function ( $allowed, $post ) use ( $child_page_id ) {
	if ( is_object( $post ) && (int) $post->ID === $child_page_id ) {
		return new WP_Error( 'simulated_write_error', 'Transient storage failure during ownership update.' );
	}
	return $allowed;
};
add_filter( 'wp_mem_ownership_before_reassign_post', $fail_child_once, 10, 2 );

$partial = mcp_call(
	'transfer-ownership',
	array(
		'fromUserId'   => $departing_id,
		'toUserId'     => $successor_id,
		'previewToken' => $updated_preview['previewToken'],
		'confirm'      => true,
	)
);
remove_filter( 'wp_mem_ownership_before_reassign_post', $fail_child_once, 10 );

mcp_assert( false === $partial['completed'], 'Partial failure reported completed=false' );
mcp_assert( 'partial' === $partial['status'], 'Partial failure reported status=partial' );
mcp_assert( 6 === (int) $partial['transferredCount'], 'Six items transferred before/around failure' );
mcp_assert( 1 === (int) $partial['failedCount'], 'One failed item accurately surfaced' );
mcp_assert( $child_page_id === (int) $partial['failed'][0]['id'], 'Failed item ID matches child page' );
mcp_assert( 'simulated_write_error' === $partial['failed'][0]['code'], 'Failed item error code surfaced' );
mcp_assert( 1 === (int) $partial['remainingCount'], 'One item remains to retry' );
mcp_assert( '' !== (string) $partial['retryPreviewToken'], 'Retry preview token provided' );
mcp_assert( (int) get_post_field( 'post_author', $child_page_id ) === $departing_id, 'Failed child page still belongs to departing user' );
mcp_assert( (int) get_post_field( 'post_author', $parent_page_id ) === $successor_id, 'Transferred parent page already belongs to successor' );

// Safe retry using retryPreviewToken transfers only the remaining failed item.
$retried = mcp_call(
	'transfer-ownership',
	array(
		'fromUserId'   => $departing_id,
		'toUserId'     => $successor_id,
		'previewToken' => $partial['retryPreviewToken'],
		'confirm'      => true,
	)
);
mcp_assert( true === $retried['completed'], 'Retry completed cleanly' );
mcp_assert( 'completed' === $retried['status'], 'Retry status is completed' );
mcp_assert( 1 === (int) $retried['transferredCount'], 'Retry moved only the 1 remaining item' );
mcp_assert( array( $child_page_id ) === array_map( 'intval', $retried['transferredIds'] ), 'Retry moved child page' );
mcp_assert( 0 === (int) $retried['failedCount'], 'Retry had zero failures' );
mcp_assert( 0 === (int) $retried['remainingCount'], 'Zero items remain after retry' );
mcp_assert(
	0 === (int) $retried['removalBlockers']['workspaceCount']
		&& 1 === (int) $retried['removalBlockers']['unassociatedMedia']
		&& 1 === (int) $retried['removalBlockers']['unrelatedTypes']
		&& 2 === (int) $retried['removalBlockers']['total']
		&& true === $retried['removalBlockers']['requiresCoreReassignment'],
	'Completed transfer reported exact remaining non-workspace blockers'
);

// Repeat preview after transfer has nothing left to move and reports identical blockers.
$repeat_preview = mcp_call(
	'preview-ownership-transfer',
	array(
		'fromUserId' => $departing_id,
		'toUserId'   => $successor_id,
	)
);
mcp_assert( 0 === (int) $repeat_preview['total'] && false === $repeat_preview['canConfirm'], 'Repeat preview has nothing left to move' );
mcp_assert( $repeat_preview['removalBlockers'] === $retried['removalBlockers'], 'Repeat preview and completed transfer agree on exact removal blockers' );

// #352 remove-workspace-member surfaces the exact same blockers (409) instead of claiming workspace content remains.
$remove_blocked_res  = mcp_response( 'remove-workspace-member', array( 'userId' => $departing_id ) );
$remove_blocked_data = $remove_blocked_res->get_data();
mcp_assert( 409 === $remove_blocked_res->get_status(), 'remove-workspace-member must still block while unassociated media/unrelated CPT remain' );
mcp_assert(
	isset( $remove_blocked_data['data']['blockers'] )
		&& $remove_blocked_data['data']['blockers'] === $retried['removalBlockers'],
	'REST remove-workspace-member must surface the exact same reconciled blockers as #359'
);
mcp_assert( false !== stripos( (string) ( $remove_blocked_data['message'] ?? '' ), 'Attribute all content to' ), 'Blocked removal message points to WordPress core reassignment' );
mcp_denied( 'remove-workspace-member', array( 'userId' => $departing_id ), 409 );

// Non-owner is denied remove-workspace-member too.
wp_set_current_user( 2 );
mcp_denied( 'remove-workspace-member', array( 'userId' => $departing_id ), 403 );
wp_set_current_user( 1 );

// -------------------------------------------------------------------------
// 6. Verify preserved state, unaffected content, successor management,
//    and core member removal compatibility
// -------------------------------------------------------------------------

foreach ( array( $parent_page_id, $child_page_id, $public_post_id, $late_draft_id, $db_id, $record_id, $attached_media_id ) as $moved_id ) {
	mcp_assert( (int) get_post_field( 'post_author', $moved_id ) === $successor_id, "Post #$moved_id assigned to successor" );
}
mcp_assert( 'private' === get_post_status( $parent_page_id ), 'Parent page kept private status' );
mcp_assert( 5 === (int) get_post_field( 'menu_order', $parent_page_id ), 'Parent page kept menu_order' );
mcp_assert( $parent_page_id === (int) get_post_field( 'post_parent', $child_page_id ), 'Child page kept hierarchy parent' );
mcp_assert( 'private' === get_post_status( $child_page_id ), 'Child page kept private status' );
mcp_assert( 'publish' === get_post_status( $public_post_id ), 'Public post stayed publish' );
mcp_assert( '1' === (string) get_post_meta( $public_post_id, '_wp_mem_explicit_public', true ), 'Public post kept explicit public meta' );
mcp_assert( $parent_page_id === (int) get_post_field( 'post_parent', $attached_media_id ), 'Associated attachment kept post_parent' );
mcp_assert( $db_id === (int) get_post_meta( $record_id, '_wp_mem_db', true ), 'Record kept parent database meta' );
mcp_assert( 'In progress' === ( (array) get_post_meta( $record_id, '_wp_mem_fields', true ) )['status'], 'Record kept typed field values' );
mcp_assert( wp_mem_sharing_can( $parent_page_id, 'read', 3 ), 'Existing legitimate sharing grant for subscriber preserved' );

// Exclusions and other authors untouched; departing user account still exists.
mcp_assert( (int) get_post_field( 'post_author', $unassociated_media_id ) === $departing_id, 'Unassociated media untouched' );
mcp_assert( (int) get_post_field( 'post_author', $unrelated_cpt_id ) === $departing_id, 'Unrelated CPT untouched' );
mcp_assert( (int) get_post_field( 'post_author', $other_page_id ) === $other_author_id, 'Other author page untouched' );
mcp_assert( get_userdata( $departing_id ) instanceof WP_User, 'Departing user account was not deleted' );

// Successor can now manage and edit all transferred private work.
wp_set_current_user( $successor_id );
mcp_assert( current_user_can( 'edit_post', $parent_page_id ), 'Successor can edit transferred private parent page' );
mcp_assert( current_user_can( 'edit_post', $child_page_id ), 'Successor can edit transferred private child page' );
mcp_assert( current_user_can( 'edit_post', $db_id ), 'Successor can edit transferred private database' );
mcp_assert( current_user_can( 'edit_post', $record_id ), 'Successor can edit transferred private record' );
mcp_assert( current_user_can( 'edit_post', $attached_media_id ), 'Successor can edit transferred associated attachment' );
mcp_assert( wp_mem_sharing_can( $parent_page_id, 'share', $successor_id ), 'Successor can manage sharing on transferred page' );

// Remove departing member via core wp_delete_user() WITH core reassignment for the remaining unassociated upload & unrelated CPT.
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/user.php';
mcp_assert( true === wp_delete_user( $departing_id, $successor_id ), 'Removed departing fixture user via core wp_delete_user() with reassignment' );
mcp_assert( false === get_userdata( $departing_id ), 'Departing fixture user removed' );

wp_set_current_user( $successor_id );
foreach ( array( $parent_page_id, $child_page_id, $db_id, $record_id, $attached_media_id, $unassociated_media_id, $unrelated_cpt_id ) as $kept_id ) {
	$post = get_post( $kept_id );
	mcp_assert( $post instanceof WP_Post && (int) $post->post_author === $successor_id, "Item #$kept_id survived core user deletion with reassignment" );
}
mcp_assert( get_post( $other_page_id ) instanceof WP_Post && (int) get_post_field( 'post_author', $other_page_id ) === $other_author_id, 'Other author page survived core user deletion' );

// Verify a departing member with ONLY workspace items (no unassociated uploads) can be removed directly via #352 after transfer.
wp_set_current_user( 1 );
$clean_departing_id = wp_insert_user(
	array(
		'user_login'   => 'cleandeparting359',
		'user_email'   => 'cleandeparting359@example.test',
		'user_pass'    => $password,
		'display_name' => 'Clean Departing 359',
		'role'         => 'editor',
	)
);
mcp_assert( is_int( $clean_departing_id ) && $clean_departing_id > 0, 'Created clean departing user' );
$clean_page_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => '359 Clean Workspace Page',
			'post_content' => '<!-- wp:paragraph --><p>Workspace only.</p><!-- /wp:paragraph -->',
			'post_status'  => 'private',
			'post_author'  => $clean_departing_id,
		)
	),
	true
);
mcp_assert( is_int( $clean_page_id ) && $clean_page_id > 0, 'Created clean departing page' );
$clean_preview = mcp_call( 'preview-ownership-transfer', array( 'fromUserId' => $clean_departing_id, 'toUserId' => $successor_id ) );
mcp_assert( true === $clean_preview['removalBlockers']['canRemoveDirectly'] && 0 === (int) $clean_preview['removalBlockers']['total'], 'Clean transfer projects zero remaining blockers' );
$clean_done = mcp_call( 'transfer-ownership', array( 'fromUserId' => $clean_departing_id, 'toUserId' => $successor_id, 'previewToken' => $clean_preview['previewToken'], 'confirm' => true ) );
mcp_assert( true === $clean_done['completed'] && true === $clean_done['removalBlockers']['canRemoveDirectly'], 'Clean transfer leaves zero blockers' );
$clean_removed = mcp_call( 'remove-workspace-member', array( 'userId' => $clean_departing_id ) );
mcp_assert( true === $clean_removed['removed'] && false === get_userdata( $clean_departing_id ), 'Clean departing user removed directly via #352 after transfer' );
mcp_assert( (int) get_post_field( 'post_author', $clean_page_id ) === $successor_id, 'Clean page preserved under successor' );

wp_set_current_user( 1 );
mcp_feature( 359 );
