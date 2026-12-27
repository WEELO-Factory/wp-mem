<?php
/**
 * Integration tests for predictable initial access on new pages (#354).
 *
 * Executed by tests/abilities/runner.php in a disposable activated WordPress install,
 * covering both WordPress Abilities REST and the WordPress MCP Adapter.
 * Users: 1 = admin, 2 = editor, 3 = reader (subscriber).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

// Verify ability registration, feature metadata, and schemas.
foreach ( array( 'get-initial-access-policy', 'set-initial-access-policy', 'clear-initial-access-policy', 'preview-initial-access', 'create-document' ) as $slug ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	mcp_assert( null !== $ability, "#354 Missing ability wp-mem/$slug" );
	$features = $ability->get_meta_item( 'wp_mem_features' );
	mcp_assert( is_array( $features ) && in_array( 354, $features, true ), "#354 wp-mem/$slug must map feature 354" );
}
$create_schema = wp_get_ability( 'wp-mem/create-document' )->get_input_schema();
mcp_assert(
	isset( $create_schema['properties']['initialAccess']['enum'] )
	&& array( 'inherit', 'private' ) === $create_schema['properties']['initialAccess']['enum'],
	'#354 create-document must expose initialAccess enum [inherit, private]'
);

// Create an additional subscriber ("outsider") and a page_writer (no publish_pages).
wp_set_current_user( 1 );
$outsider_id = wp_insert_user(
	array(
		'user_login' => 'outsider_354',
		'user_email' => 'outsider354@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $outsider_id ) && $outsider_id > 0, '#354 should create outsider subscriber' );

$writer_id = wp_insert_user(
	array(
		'user_login' => 'writer_354',
		'user_email' => 'writer354@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => 'page_writer',
	)
);
mcp_assert( ! is_wp_error( $writer_id ) && $writer_id > 0, '#354 should create page_writer without publish_pages' );

// 1. Default behavior without a configured policy: root and nested pages remain private.
$root_preview = mcp_call( 'preview-initial-access', array( 'parentId' => 0 ) );
mcp_assert( 'private' === $root_preview['effectiveAudience'] && false === $root_preview['applied'], '#354 root preview must be private' );

$parent_a = mcp_call(
	'create-document',
	array(
		'title'  => 'Launch 354 Parent A',
		'status' => 'private',
	)
);
$parent_a_id = (int) $parent_a['id'];
mcp_assert( 'private' === $parent_a['status'], '#354 parent A should be private' );

$unconfigured_info = mcp_call( 'get-initial-access-policy', array( 'pageId' => $parent_a_id ) );
mcp_assert( true === $unconfigured_info['canManage'] && false === $unconfigured_info['configured'] && null === $unconfigured_info['policy'], '#354 unconfigured parent should report configured=false' );
mcp_assert( 'private' === $unconfigured_info['preview']['effectiveAudience'] && false === $unconfigured_info['preview']['applied'], '#354 unconfigured parent preview must be private' );

$default_child = mcp_call(
	'create-document',
	array(
		'title'    => 'Launch 354 Default Child',
		'parentId' => $parent_a_id,
	)
);
$default_child_id = (int) $default_child['id'];
mcp_assert( 'draft' === $default_child['status'] && false === $default_child['isPublic'], '#354 default child must stay draft/non-public' );

wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $default_child_id ), 403 );
wp_set_current_user( $outsider_id );
mcp_denied( 'get-document', array( 'pageId' => $default_child_id ), 403 );

// An editor may preview the audience while creating a child. Even a delegated
// right to reshare the parent must not let them change future audiences.
wp_set_current_user( 1 );
if ( wp_has_ability( 'wp-mem/set-resharing-policy' ) ) {
	mcp_call( 'set-resharing-policy', array( 'pageId' => $parent_a_id, 'mode' => 'editors', 'editorMaxLevel' => 'view' ) );
}
wp_set_current_user( 2 );
mcp_assert( current_user_can( 'edit_post', $parent_a_id ), '#354 editor can edit this parent' );
$as_editor = mcp_call( 'get-initial-access-policy', array( 'pageId' => $parent_a_id ) );
mcp_assert( ! $as_editor['canManage'] && empty( $as_editor['candidates'] ), '#354 editor only gets the preview' );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_a_id, 'audience' => 'private' ), 403 );
mcp_denied( 'clear-initial-access-policy', array( 'pageId' => $parent_a_id ), 403 );

// 2. Configure an explicit "members" policy on Parent A granting reader (user 3) view access.
wp_set_current_user( 1 );
$fail_policy_write = static function ( $result, $id, $key ) use ( $parent_a_id ) {
	return $parent_a_id === $id && WP_MEM_INITIAL_ACCESS_POLICY_META === $key ? false : $result;
};
add_filter( 'update_post_metadata', $fail_policy_write, 10, 3 );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_a_id, 'audience' => 'private' ), 409 );
remove_filter( 'update_post_metadata', $fail_policy_write, 10 );
$set_a = mcp_call(
	'set-initial-access-policy',
	array(
		'pageId'   => $parent_a_id,
		'audience' => 'members',
		'grants'   => array(
			array(
				'userId' => 3,
				'level'  => 'view',
			),
		),
	)
);
mcp_assert( true === $set_a['configured'] && 'members' === $set_a['policy']['audience'], '#354 policy should save as members' );
mcp_assert( true === $set_a['preview']['applied'] && 1 === count( $set_a['preview']['grants'] ), '#354 preview should list 1 member grant' );
mcp_assert( 3 === (int) $set_a['preview']['grants'][0]['userId'] && 'view' === $set_a['preview']['grants'][0]['level'], '#354 preview should show reader with view access' );

// Earlier child created BEFORE policy was set must remain untouched!
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $default_child_id ), 403 );

// Preview before creation (inherited vs explicit private override).
wp_set_current_user( 1 );
$preview_inherit = mcp_call( 'preview-initial-access', array( 'parentId' => $parent_a_id ) );
mcp_assert( true === $preview_inherit['applied'] && 'members' === $preview_inherit['effectiveAudience'], '#354 preview should show members policy' );
$preview_override = mcp_call(
	'preview-initial-access',
	array(
		'parentId'      => $parent_a_id,
		'initialAccess' => 'private',
	)
);
mcp_assert( false === $preview_override['applied'] && 'private' === $preview_override['effectiveAudience'] && 'explicit_private_override' === $preview_override['reason'], '#354 preview with private override must show private exception' );

// Create child under Parent A -> inherits view access for reader, stays non-public draft.
$child_1 = mcp_call(
	'create-document',
	array(
		'title'    => 'Launch 354 Shared Child 1',
		'content'  => '<!-- wp:paragraph --><p>Visible to reader only.</p><!-- /wp:paragraph -->',
		'parentId' => $parent_a_id,
	)
);
$child_1_id = (int) $child_1['id'];
mcp_assert( 'draft' === $child_1['status'] && false === $child_1['isPublic'], '#354 policy must never automatically publish publicly' );

// Reader can read Child 1, cannot edit/share it, and STILL cannot read Parent A (no upward/transitive access).
wp_set_current_user( 3 );
$reader_child_1 = mcp_call( 'get-document', array( 'pageId' => $child_1_id ) );
mcp_assert( 'Launch 354 Shared Child 1' === $reader_child_1['title'] && false === $reader_child_1['canEdit'], '#354 allowed member should read child with view-only access' );
mcp_denied( 'update-document', array( 'pageId' => $child_1_id, 'title' => 'Edited by viewer' ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $parent_a_id ), 403 );

// Outsider and anonymous cannot read Child 1.
wp_set_current_user( $outsider_id );
mcp_denied( 'get-document', array( 'pageId' => $child_1_id ), 403 );
wp_set_current_user( 0 );
mcp_denied( 'get-document', array( 'pageId' => $child_1_id ) );
mcp_assert( 401 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $child_1_id ) )->get_status() || 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $child_1_id ) )->get_status(), '#354 anonymous core REST must not expose child page' );

// 3. Non-transitive: grandchild under Child 1 stays private because Child 1 has no policy of its own.
wp_set_current_user( 1 );
$grandchild = mcp_call(
	'create-document',
	array(
		'title'    => 'Launch 354 Grandchild',
		'parentId' => $child_1_id,
	)
);
$grandchild_id = (int) $grandchild['id'];
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $grandchild_id ), 403 );

// 4. Explicit private exception on creation suppresses Parent A's policy.
wp_set_current_user( 1 );
$private_exception = mcp_call(
	'create-document',
	array(
		'title'         => 'Launch 354 Private Exception',
		'parentId'      => $parent_a_id,
		'initialAccess' => 'private',
	)
);
$private_exception_id = (int) $private_exception['id'];
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $private_exception_id ), 403 );

// Contradictory or invalid initialAccess inputs fail cleanly without mutating.
wp_set_current_user( 1 );
mcp_denied(
	'create-document',
	array(
		'title'         => 'Bad Combo',
		'parentId'      => $parent_a_id,
		'status'        => 'publish',
		'public'        => true,
		'initialAccess' => 'private',
	),
	400
);
mcp_denied(
	'create-document',
	array(
		'title'         => 'Bad Choice',
		'parentId'      => $parent_a_id,
		'initialAccess' => 'public',
	),
	400
);

// 5. Creation-only behavior: moves, updates, copies, and retries must NOT apply Parent A's policy.
$root_private = mcp_call( 'create-document', array( 'title' => 'Launch 354 Moved Later', 'status' => 'private' ) );
$root_private_id = (int) $root_private['id'];
mcp_call( 'move-page', array( 'pageId' => $root_private_id, 'parentId' => $parent_a_id ) );
mcp_call( 'update-document', array( 'pageId' => $private_exception_id, 'title' => 'Launch 354 Private Exception Updated' ) );
$copy_result = mcp_call( 'duplicate-page', array( 'pageId' => $private_exception_id ) );
$copy_id     = (int) $copy_result['id'];
$parent_copy = mcp_call( 'duplicate-page', array( 'pageId' => $parent_a_id ) );
mcp_assert( null === wp_mem_initial_access_get_policy( (int) $parent_copy['id'] ), '#354 duplicating a parent must not copy its initial access policy' );

wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $root_private_id ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $private_exception_id ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $copy_id ), 403 );

// 6. parent_collaborators mode: copies active direct grants (capped), skips revoked/expired, never reuses share links/invites.
wp_set_current_user( 1 );
$parent_b = mcp_call( 'create-document', array( 'title' => 'Launch 354 Parent B', 'status' => 'private' ) );
$parent_b_id = (int) $parent_b['id'];

// Grant reader 'edit' and outsider 'view' (then revoke outsider!), plus create a share link and invite on Parent B.
mcp_call( 'grant-page-access', array( 'pageId' => $parent_b_id, 'userId' => 3, 'level' => 'edit' ) );
$outsider_grant_res = mcp_call( 'grant-page-access', array( 'pageId' => $parent_b_id, 'userId' => $outsider_id, 'level' => 'view' ) );
$outsider_grant_id  = '';
foreach ( $outsider_grant_res['grants'] as $g ) {
	if ( (int) $g['userId'] === $outsider_id ) {
		$outsider_grant_id = (string) $g['id'];
	}
}
mcp_assert( '' !== $outsider_grant_id, '#354 expected outsider grant ID' );
mcp_call( 'revoke-page-grant', array( 'pageId' => $parent_b_id, 'grantId' => $outsider_grant_id ) );
$parent_b_link = mcp_call( 'create-share-link', array( 'pageId' => $parent_b_id, 'level' => 'view', 'label' => 'Parent-only link' ) );
mcp_call( 'create-page-invite', array( 'pageId' => $parent_b_id, 'email' => 'external354@example.test', 'level' => 'view' ) );

$set_b = mcp_call(
	'set-initial-access-policy',
	array(
		'pageId'       => $parent_b_id,
		'audience'     => 'parent_collaborators',
		'defaultLevel' => 'comment',
	)
);
mcp_assert( 'parent_collaborators' === $set_b['policy']['audience'] && 'comment' === $set_b['policy']['defaultLevel'], '#354 parent_collaborators policy should persist' );
mcp_assert( 1 === count( $set_b['preview']['grants'] ) && 'comment' === $set_b['preview']['grants'][0]['level'], '#354 edit grant on parent should cap down to comment without including revoked outsider' );

$child_b = mcp_call(
	'create-document',
	array(
		'title'         => 'Launch 354 Collab Child',
		'parentId'      => $parent_b_id,
		'status'        => 'private',
		'commentStatus' => 'open',
	)
);
$child_b_id = (int) $child_b['id'];
$child_b_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $child_b_id ) );
mcp_assert( empty( $child_b_sharing['links'] ) && empty( $child_b_sharing['invites'] ), '#354 child must never inherit parent share links or invitation tokens' );
mcp_assert( 1 === count( $child_b_sharing['grants'] ) && 3 === (int) $child_b_sharing['grants'][0]['userId'] && 'comment' === $child_b_sharing['grants'][0]['level'], '#354 child should have capped comment grant for reader only' );

// Reader can read and comment on Child B, cannot edit or share; outsider cannot read or redeem parent's link on Child B.
wp_set_current_user( 3 );
$reader_b_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $child_b_id ) );
mcp_assert( true === $reader_b_sharing['access']['read'] && true === $reader_b_sharing['access']['comment'] && false === $reader_b_sharing['access']['edit'] && false === $reader_b_sharing['access']['share'], '#354 reader should get exact comment level on Child B' );

wp_set_current_user( $outsider_id );
mcp_denied( 'get-document', array( 'pageId' => $child_b_id ), 403 );
$parsed_url = wp_parse_url( $parent_b_link['url'] );
parse_str( (string) ( $parsed_url['query'] ?? '' ), $link_query );
mcp_denied(
	'redeem-share-token',
	array(
		'pageId' => $child_b_id,
		'type'   => 'link',
		'token'  => (string) ( $link_query['wp_mem_share'] ?? '' ),
	),
	403
);

// 7. Creator rights: page_writer (no publish_pages) cannot auto-share via parent policy or manage policy.
wp_set_current_user( 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $parent_a_id, 'userId' => $writer_id, 'level' => 'view' ) );

wp_set_current_user( $writer_id );
$writer_preview = mcp_call( 'preview-initial-access', array( 'parentId' => $parent_a_id ) );
mcp_assert( false === $writer_preview['applied'] && 'creator_lacks_publish_pages' === $writer_preview['reason'], '#354 page_writer preview must report creator_lacks_publish_pages' );
$writer_inspect = mcp_call( 'get-initial-access-policy', array( 'pageId' => $parent_a_id ) );
mcp_assert( false === $writer_inspect['canManage'] && null === $writer_inspect['policy'], '#354 non-manager creator cannot view raw policy or manage it' );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_a_id, 'audience' => 'private' ), 403 );
mcp_denied( 'clear-initial-access-policy', array( 'pageId' => $parent_a_id ), 403 );

$writer_child = mcp_call(
	'create-document',
	array(
		'title'    => 'Launch 354 Writer Draft',
		'parentId' => $parent_a_id,
	)
);
$writer_child_id = (int) $writer_child['id'];
mcp_assert( 'draft' === $writer_child['status'], '#354 writer child must stay draft' );
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $writer_child_id ), 403 );

// 8. Clear policy on Parent A: earlier Child 1 stays shared, new Child 2 stays private; retries do not re-grant.
wp_set_current_user( 1 );
add_filter( 'delete_post_metadata', $fail_policy_write, 10, 3 );
mcp_denied( 'clear-initial-access-policy', array( 'pageId' => $parent_a_id ), 409 );
remove_filter( 'delete_post_metadata', $fail_policy_write, 10 );
$cleared = mcp_call( 'clear-initial-access-policy', array( 'pageId' => $parent_a_id ) );
mcp_assert( false === $cleared['configured'] && null === $cleared['policy'] && 'private' === $cleared['preview']['effectiveAudience'], '#354 clear-initial-access-policy must reset parent to private default' );

$post_clear_child = mcp_call(
	'create-document',
	array(
		'title'    => 'Launch 354 After Clear',
		'parentId' => $parent_a_id,
	)
);
$post_clear_child_id = (int) $post_clear_child['id'];

wp_set_current_user( 3 );
mcp_assert( 'Launch 354 Shared Child 1' === mcp_call( 'get-document', array( 'pageId' => $child_1_id ) )['title'], '#354 clearing policy must not revoke earlier child access' );
mcp_denied( 'get-document', array( 'pageId' => $post_clear_child_id ), 403 );

// Retry idempotency: revoking reader's grant on Child 1 and re-invoking apply helper must not re-grant.
wp_set_current_user( 1 );
$c1_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $child_1_id ) );
mcp_call( 'revoke-page-grant', array( 'pageId' => $child_1_id, 'grantId' => $c1_sharing['grants'][0]['id'] ) );
wp_mem_initial_access_apply_for_new_page( get_post( $child_1_id ), 1, false );
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $child_1_id ), 403 );

// 9. Authorization & invalid-input denials across roles and transports (REST + MCP).
// Reader (even with an edit grant on Parent B!) cannot set, clear, inspect, or preview.
wp_set_current_user( 3 );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_b_id, 'audience' => 'private' ), 403 );
mcp_denied( 'clear-initial-access-policy', array( 'pageId' => $parent_b_id ), 403 );
mcp_denied( 'get-initial-access-policy', array( 'pageId' => $parent_b_id ), 403 );
mcp_denied( 'preview-initial-access', array( 'parentId' => $parent_b_id ), 403 );

// Outsider denied everywhere.
wp_set_current_user( $outsider_id );
mcp_denied( 'get-initial-access-policy', array( 'pageId' => $parent_b_id ), 403 );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_b_id, 'audience' => 'private' ), 403 );
mcp_denied( 'clear-initial-access-policy', array( 'pageId' => $parent_b_id ), 403 );
mcp_denied( 'preview-initial-access', array( 'parentId' => $parent_b_id ), 403 );

// Unauthenticated denied everywhere.
wp_set_current_user( 0 );
mcp_denied( 'get-initial-access-policy', array( 'pageId' => $parent_b_id ) );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_b_id, 'audience' => 'private' ) );
mcp_denied( 'clear-initial-access-policy', array( 'pageId' => $parent_b_id ) );
mcp_denied( 'preview-initial-access', array( 'parentId' => 0 ) );

// Invalid audience, grants, and parent types rejected cleanly without mutating Parent B's existing policy.
wp_set_current_user( 1 );
$blog_post = mcp_call( 'create-document', array( 'postType' => 'post', 'title' => 'Launch 354 Not a Page' ) );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => (int) $blog_post['id'], 'audience' => 'private' ), 403 );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => 999999, 'audience' => 'private' ), 403 );
mcp_denied( 'preview-initial-access', array( 'parentId' => 999999 ), 403 );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_b_id, 'audience' => 'public' ), 400 );
mcp_denied( 'set-initial-access-policy', array( 'pageId' => $parent_b_id, 'audience' => 'members', 'grants' => array() ), 400 );
mcp_denied(
	'set-initial-access-policy',
	array(
		'pageId'   => $parent_b_id,
		'audience' => 'members',
		'grants'   => array( array( 'userId' => 999999, 'level' => 'view' ) ),
	),
	400
);
mcp_denied(
	'set-initial-access-policy',
	array(
		'pageId'   => $parent_b_id,
		'audience' => 'members',
		'grants'   => array( array( 'userId' => 3, 'level' => 'share' ) ),
	),
	400
);

// Confirm Parent B's policy survived all rejected attempts intact.
$after_errors = mcp_call( 'get-initial-access-policy', array( 'pageId' => $parent_b_id ) );
mcp_assert(
	true === $after_errors['configured'] && 'parent_collaborators' === $after_errors['policy']['audience'],
	'#354 rejected policy writes must leave existing policy untouched'
);

mcp_feature( 354 );
