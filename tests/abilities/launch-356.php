<?php
/**
 * Integration tests for workspace roles, effective capabilities, role changes,
 * and last-owner protection through WordPress Abilities REST and MCP (#356).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$make_page = static function ( string $title, string $content ): int {
	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'      => 'page',
				'post_title'     => $title,
				'post_content'   => "<!-- wp:paragraph --><p>{$content}</p><!-- /wp:paragraph -->",
				'post_status'    => 'private',
				'post_author'    => 1,
				'comment_status' => 'open',
			)
		),
		true
	);
	mcp_assert( is_int( $id ) && $id > 0, "Failed to create private fixture page: $title" );
	return $id;
};

// =========================================================================
// 1. Anonymous denial
// =========================================================================

wp_set_current_user( 0 );
mcp_denied( 'get-role-capabilities', array(), 401 );
mcp_denied( 'list-member-roles', array(), 401 );
mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'editor' ), 401 );

// =========================================================================
// 2. Ordinary members (Subscriber & Editor): inspect own role, denied admin data
// =========================================================================

wp_set_current_user( 3 ); // reader (subscriber)
$reader_me = mcp_call( 'get-role-capabilities' );
mcp_assert( 3 === $reader_me['user']['id'], 'Reader inspects own user record' );
mcp_assert( 'member' === $reader_me['user']['tier'] && false === $reader_me['user']['isOwner'], 'Subscriber is a member, not an owner' );
mcp_assert( true === $reader_me['user']['capabilities']['accessWorkspace'], 'Subscriber can open workspace' );
mcp_assert( false === $reader_me['user']['capabilities']['createPages'], 'Subscriber cannot create pages' );
mcp_assert( false === $reader_me['permissions']['canReviewMembers'], 'Subscriber cannot review member directory' );
mcp_assert( false === $reader_me['permissions']['canManageRoles'], 'Subscriber cannot manage roles' );
mcp_assert( ! isset( $reader_me['members'] ), 'Role overview for members never includes member list' );
mcp_assert( false === strpos( wp_json_encode( $reader_me ), 'admin@example.test' ), 'No admin email disclosed to members' );

$inspect_admin_role = mcp_call( 'get-role-capabilities', array( 'role' => 'administrator' ) );
mcp_assert( 'administrator' === $inspect_admin_role['selectedRole']['slug'] && true === $inspect_admin_role['selectedRole']['isOwner'], 'Role inspection distinguishes owner role capabilities' );
mcp_denied( 'get-role-capabilities', array( 'role' => 'not_a_real_role' ), 400 );

// Subscriber is denied member list and any role changes (including self-escalation and admin demotion).
mcp_denied( 'list-member-roles', array(), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'administrator' ), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 1, 'role' => 'subscriber' ), 403 );

wp_set_current_user( 2 ); // editor
$editor_me = mcp_call( 'get-role-capabilities' );
mcp_assert( 'member' === $editor_me['user']['tier'] && false === $editor_me['user']['isOwner'], 'Editor is a non-owner member' );
mcp_assert( true === $editor_me['user']['capabilities']['editOthersPages'] && true === $editor_me['user']['capabilities']['readPrivateContent'], 'Editor has content editing capabilities' );
mcp_assert( false === $editor_me['user']['capabilities']['manageSettings'] && false === $editor_me['user']['capabilities']['manageRoles'], 'Editor lacks administrative capabilities' );
mcp_denied( 'list-member-roles', array(), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'editor' ), 403 );

// Confirm denied requests left stored roles intact.
mcp_assert( array( 'administrator' ) === array_values( ( new WP_User( 1 ) )->roles ), 'Admin role unchanged after member denials' );
mcp_assert( array( 'subscriber' ) === array_values( ( new WP_User( 3 ) )->roles ), 'Subscriber role unchanged after self-escalation denial' );

// =========================================================================
// 3. Custom roles (misleading names), multi-role user, foreign-site target
// =========================================================================

wp_set_current_user( 1 );

add_role( 'misleading_owner', 'Workspace Owner', array( 'read' => true ) );
add_role(
	'quiet_admin',
	'Quiet Helper',
	array(
		'read'           => true,
		'list_users'     => true,
		'promote_users'  => true,
		'edit_users'     => true,
		'manage_options' => true,
	)
);
add_role(
	'user_manager',
	'User Manager',
	array(
		'read'          => true,
		'list_users'    => true,
		'promote_users' => true,
		'edit_users'    => true,
	)
);

$multi_id = wp_insert_user(
	array(
		'user_login'   => 'multi_member',
		'display_name' => 'Multi Member',
		'user_email'   => 'multi@example.test',
		'user_pass'    => 'Pass123456!',
		'role'         => 'contributor',
	)
);
mcp_assert( is_int( $multi_id ) && $multi_id > 0, 'Created multi-role fixture user' );
( new WP_User( $multi_id ) )->add_role( 'page_writer' );

$manager_id = wp_insert_user(
	array(
		'user_login'   => 'delegated_manager',
		'display_name' => 'Delegated Manager',
		'user_email'   => 'manager@example.test',
		'user_pass'    => 'Pass123456!',
		'role'         => 'user_manager',
	)
);
mcp_assert( is_int( $manager_id ) && $manager_id > 0, 'Created delegated user_manager fixture user' );

$foreign_id = wp_insert_user(
	array(
		'user_login'   => 'foreign_account',
		'display_name' => 'Foreign Account',
		'user_email'   => 'foreign@example.test',
		'user_pass'    => 'Pass123456!',
		'role'         => 'subscriber',
	)
);
mcp_assert( is_int( $foreign_id ) && $foreign_id > 0, 'Created foreign fixture user' );
// Remove site capability meta to simulate an account that does not belong to this site.
global $wpdb;
delete_user_meta( $foreign_id, $wpdb->get_blog_prefix() . 'capabilities' );
clean_user_cache( $foreign_id );

// Admin lists site members and reviews effective capabilities.
$listed = mcp_call( 'list-member-roles' );
mcp_assert( 1 === $listed['ownerCount'], 'Exactly one effective owner exists initially' );
mcp_assert( true === $listed['canManageRoles'], 'Admin can manage roles' );

$by_id = array();
foreach ( $listed['members'] as $row ) {
	$by_id[ $row['id'] ] = $row;
}
mcp_assert( isset( $by_id[1], $by_id[2], $by_id[3], $by_id[ $multi_id ] ), 'Site members appear in list-member-roles' );
mcp_assert( ! isset( $by_id[ $foreign_id ] ), 'Foreign-site account is excluded from current site member list' );
mcp_assert( true === $by_id[1]['isOwner'] && true === $by_id[1]['isLastOwner'], 'Sole admin is marked as last owner' );
mcp_assert( true === $by_id[ $multi_id ]['hasMultipleRoles'], 'Multi-role member flag is set' );
mcp_assert( true === $by_id[ $multi_id ]['capabilities']['createPosts'] && true === $by_id[ $multi_id ]['capabilities']['createPages'], 'Multi-role member combines capabilities from both roles' );
mcp_assert( false === $by_id[ $multi_id ]['capabilities']['publishPages'], 'Multi-role member does not gain unlisted publish_pages' );

// Misleading role name ("Workspace Owner") does NOT confer owner status.
$assigned_fake = mcp_call( 'change-member-role', array( 'userId' => 3, 'role' => 'misleading_owner' ) );
mcp_assert( false === $assigned_fake['member']['isOwner'] && 'member' === $assigned_fake['member']['tier'], 'Misleading role name stays member tier' );
mcp_assert( 1 === $assigned_fake['ownerCount'], 'Misleading role name does not increase owner count' );

wp_set_current_user( 3 );
mcp_denied( 'list-member-roles', array(), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 1, 'role' => 'subscriber' ), 403 );

// =========================================================================
// 4. Last-owner protection (abilities + WordPress core hooks)
// =========================================================================

wp_set_current_user( 1 );
mcp_denied( 'change-member-role', array( 'userId' => 1, 'role' => 'editor' ), 409 );
mcp_denied( 'change-member-role', array( 'userId' => 1, 'role' => 'misleading_owner' ), 409 );
mcp_assert( false === user_can( 1, 'delete_user', 1 ), 'Core map_meta_cap blocks deleting the last owner' );

// Core REST /wp/v2/users/1 attempt to demote last owner is also blocked.
$core_demote = new WP_REST_Request( 'POST', '/wp/v2/users/1' );
$core_demote->set_header( 'Content-Type', 'application/json' );
$core_demote->set_body( wp_json_encode( array( 'roles' => array( 'subscriber' ) ) ) );
$core_demote_res = rest_do_request( $core_demote );
mcp_assert( 409 === $core_demote_res->get_status(), 'Core /wp/v2/users/1 last-owner demotion is blocked with 409' );
mcp_assert( array( 'administrator' ) === array_values( ( new WP_User( 1 ) )->roles ), 'Admin remains administrator after blocked demotions' );

// Core user_profile_update_errors hook blocks demoting the sole owner.
$profile_errors = new WP_Error();
$profile_user   = (object) array( 'ID' => 1, 'role' => 'editor' );
do_action( 'user_profile_update_errors', $profile_errors, true, $profile_user );
mcp_assert( in_array( 'wp_mem_last_owner', $profile_errors->get_error_codes(), true ), 'Profile update hook rejects demoting last owner' );

// Promoting another user to an owner-capable custom role ("Quiet Helper") raises ownerCount to 2.
$promoted_owner = mcp_call( 'change-member-role', array( 'userId' => 2, 'role' => 'quiet_admin' ) );
mcp_assert( true === $promoted_owner['member']['isOwner'] && 'owner' === $promoted_owner['member']['tier'], 'Custom owner-capable role is recognized as owner despite non-admin name' );
mcp_assert( 2 === $promoted_owner['ownerCount'], 'Owner count rises to 2 after promoting second effective owner' );

// With 2 owners, demoting user 2 back to editor succeeds and ownerCount returns to 1.
$demoted_owner = mcp_call( 'change-member-role', array( 'userId' => 2, 'role' => 'editor' ) );
mcp_assert( false === $demoted_owner['member']['isOwner'] && 1 === $demoted_owner['ownerCount'], 'Demoting second owner returns owner count to 1' );

// Last-owner guard immediately protects user 1 again.
mcp_denied( 'change-member-role', array( 'userId' => 1, 'role' => 'editor' ), 409 );

// =========================================================================
// 5. Self-escalation, privilege escalation, foreign/invalid targets, editable_roles
// =========================================================================

// Delegated user_manager (has promote_users + list_users, lacks manage_options) cannot escalate self or others.
wp_set_current_user( $manager_id );
$manager_list = mcp_call( 'list-member-roles', array( 'search' => 'reader' ) );
mcp_assert( 1 === count( $manager_list['members'] ) && 3 === $manager_list['members'][0]['id'], 'Delegated user manager can search site members' );
mcp_denied( 'change-member-role', array( 'userId' => $manager_id, 'role' => 'administrator' ), 403 );
mcp_denied( 'change-member-role', array( 'userId' => $manager_id, 'role' => 'editor' ), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'administrator' ), 403 );

// Admin attempts against invalid, foreign-site, wrong-site, and filtered non-editable roles.
wp_set_current_user( 1 );
mcp_denied( 'change-member-role', array( 'userId' => 999999, 'role' => 'editor' ), 404 );
mcp_denied( 'change-member-role', array( 'userId' => $foreign_id, 'role' => 'editor' ), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'editor', 'siteId' => 99 ), 403 );
mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'unsupported_role' ), 400 );

$hide_editor = static function ( array $roles ): array {
	unset( $roles['editor'] );
	return $roles;
};
add_filter( 'editable_roles', $hide_editor );
try {
	mcp_denied( 'change-member-role', array( 'userId' => 3, 'role' => 'editor' ), 403 );
} finally {
	remove_filter( 'editable_roles', $hide_editor );
}

// =========================================================================
// 6. Role promotion/demotion takes effect immediately and preserves page grants
// =========================================================================

wp_set_current_user( 1 );
$shared_page_id   = $make_page( 'Partner Brief', 'Visible to reader via individual page grant.' );
$unshared_page_id = $make_page( 'Private Roadmap', 'Restricted private page without grant.' );

// Reset reader to subscriber and issue a narrow view-only grant on $shared_page_id.
mcp_call( 'change-member-role', array( 'userId' => 3, 'role' => 'subscriber' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $shared_page_id, 'userId' => 3, 'level' => 'view' ) );

// Promote reader to author: site role changes, narrower page grant stays view-only, unshared private page stays denied.
$to_author = mcp_call( 'change-member-role', array( 'userId' => 3, 'role' => 'author' ) );
mcp_assert( true === $to_author['changed'] && true === $to_author['pageGrantsPreserved'], 'Role update reports preserved page grants' );

wp_set_current_user( 3 );
$shared_as_author = mcp_call( 'get-document', array( 'pageId' => $shared_page_id ) );
mcp_assert( $shared_page_id === $shared_as_author['id'], 'Page grant remains active after role update to author' );
mcp_assert( false === wp_mem_sharing_can( $shared_page_id, 'edit', 3 ), 'Narrow view grant is not widened to edit by author role' );
mcp_denied( 'get-document', array( 'pageId' => $unshared_page_id ), 403 );

// Promote reader to editor: reader gains access to private workspace pages and page creation.
wp_set_current_user( 1 );
mcp_call( 'change-member-role', array( 'userId' => 3, 'role' => 'editor' ) );

wp_set_current_user( 3 );
$unshared_as_editor = mcp_call( 'get-document', array( 'pageId' => $unshared_page_id ) );
mcp_assert( $unshared_page_id === $unshared_as_editor['id'], 'Promoted editor can read private workspace page' );
$created_as_editor = mcp_call( 'create-document', array( 'title' => 'Editor Draft Note' ) );
mcp_assert( $created_as_editor['id'] > 0, 'Promoted editor can create documents' );

// Demote reader back to subscriber: editor access is withdrawn while individual page grant stays intact.
wp_set_current_user( 1 );
mcp_call( 'change-member-role', array( 'userId' => 3, 'role' => 'subscriber' ) );

wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $unshared_page_id ), 403 );
mcp_denied( 'create-document', array( 'title' => 'Should Fail After Demotion' ), 403 );
$shared_after_demote = mcp_call( 'get-document', array( 'pageId' => $shared_page_id ) );
mcp_assert( $shared_page_id === $shared_after_demote['id'], 'Individual page grant persists after demotion back to subscriber' );

// =========================================================================
// 7. >50 site members: server-side paging & search, plus page-only guest label
// =========================================================================

wp_set_current_user( 1 );
$late_member_id = 0;
for ( $i = 1; $i <= 54; $i++ ) {
	$pad   = str_pad( (string) $i, 3, '0', STR_PAD_LEFT );
	$login = 'bulk_member_' . $pad;
	$uid   = wp_insert_user(
		array(
			'user_login'   => $login,
			'display_name' => 'Bulk Member ' . $pad,
			'user_email'   => $login . '@example.test',
			'user_pass'    => 'Pass123456!',
			'role'         => 'subscriber',
		)
	);
	mcp_assert( is_int( $uid ) && $uid > 0, "Created bulk member $login" );
	if ( 54 === $i ) {
		$late_member_id = $uid;
	}
}

$page_one = mcp_call( 'list-member-roles', array( 'page' => 1, 'perPage' => 50 ) );
mcp_assert( $page_one['total'] >= 58 && $page_one['totalPages'] >= 2 && 50 === count( $page_one['members'] ), 'First batch of >50 members returns accurate total and totalPages' );
mcp_assert( ! in_array( $late_member_id, array_column( $page_one['members'], 'id' ), true ), 'Member #54 is outside the first 50 batch' );

$page_two = mcp_call( 'list-member-roles', array( 'page' => 2, 'perPage' => 50 ) );
mcp_assert( in_array( $late_member_id, array_column( $page_two['members'], 'id' ), true ), 'Page 2 reaches member outside the first 50' );

$found_late = mcp_call( 'list-member-roles', array( 'search' => 'bulk_member_054', 'page' => 1, 'perPage' => 20 ) );
mcp_assert( 1 === $found_late['total'] && 1 === $found_late['totalPages'] && $late_member_id === $found_late['members'][0]['id'], 'Server-side search finds unique member outside first 50' );

// Promote and demote the later member through change-member-role.
$late_promoted = mcp_call( 'change-member-role', array( 'userId' => $late_member_id, 'role' => 'editor' ) );
mcp_assert( 'editor' === $late_promoted['member']['primaryRole'] && 'member' === $late_promoted['member']['tier'], 'Later member promoted cleanly' );
$late_demoted = mcp_call( 'change-member-role', array( 'userId' => $late_member_id, 'role' => 'subscriber' ) );
mcp_assert( 'subscriber' === $late_demoted['member']['primaryRole'] && false === $late_demoted['member']['isGuest'], 'Ordinary subscriber keeps member tier after demotion' );

// Non-owner cannot list or change the later member.
wp_set_current_user( $late_member_id );
mcp_denied( 'list-member-roles', array( 'search' => 'bulk_member_054' ), 403 );
mcp_denied( 'change-member-role', array( 'userId' => $late_member_id, 'role' => 'editor' ), 403 );

// Page-only guest (subscriber role + site-scoped guest marker) vs ordinary subscriber (same core role).
wp_set_current_user( 1 );
$guest_id = wp_insert_user(
	array(
		'user_login'   => 'scoped_guest_356',
		'display_name' => 'Scoped Guest 356',
		'user_email'   => 'scoped_guest_356@example.test',
		'user_pass'    => 'Pass123456!',
		'role'         => 'subscriber',
	)
);
mcp_assert( is_int( $guest_id ) && $guest_id > 0, 'Created page-only guest fixture account' );
update_user_option( $guest_id, WP_MEM_GUEST_ACCOUNT_OPTION, 1, false );

$guest_in_admin_list = mcp_call( 'list-member-roles', array( 'search' => 'scoped_guest_356' ) );
mcp_assert(
	1 === count( $guest_in_admin_list['members'] )
		&& 'guest' === $guest_in_admin_list['members'][0]['tier']
		&& 'Guest' === $guest_in_admin_list['members'][0]['tierLabel']
		&& true === $guest_in_admin_list['members'][0]['isGuest']
		&& 'subscriber' === $guest_in_admin_list['members'][0]['primaryRole'],
	'Admin member list labels page-only guest without changing core subscriber role'
);

wp_set_current_user( $guest_id );
$guest_me = mcp_call( 'get-role-capabilities' );
mcp_assert(
	'guest' === $guest_me['user']['tier']
		&& 'Guest' === $guest_me['user']['tierLabel']
		&& true === $guest_me['user']['isGuest']
		&& false === $guest_me['user']['isOwner']
		&& 'subscriber' === $guest_me['user']['primaryRole']
		&& false === $guest_me['permissions']['canReviewMembers']
		&& false === $guest_me['permissions']['canManageRoles'],
	'Current-role response describes page-only guest as Guest with no admin permissions'
);
mcp_assert( false !== stripos( $guest_me['user']['roleDescription'], 'guest' ), 'Guest role description explains page-only scope' );
mcp_denied( 'list-member-roles', array(), 403 );
mcp_denied( 'change-member-role', array( 'userId' => $guest_id, 'role' => 'editor' ), 403 );

wp_set_current_user( 3 );
$ordinary_sub_me = mcp_call( 'get-role-capabilities' );
mcp_assert(
	'member' === $ordinary_sub_me['user']['tier']
		&& 'Member' === $ordinary_sub_me['user']['tierLabel']
		&& false === $ordinary_sub_me['user']['isGuest']
		&& 'subscriber' === $ordinary_sub_me['user']['primaryRole'],
	'Ordinary subscriber with the same WordPress role stays described as Member'
);

wp_set_current_user( 1 );
mcp_feature( 356 );
