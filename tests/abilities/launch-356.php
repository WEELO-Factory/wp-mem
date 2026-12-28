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

// =========================================================================
// 8. #553 Deterministic multi-process concurrency protection for last owner
// =========================================================================

$state_dir   = (string) getenv( 'WP_MEM_E2E_STATE' );
$adapter_php = __DIR__ . '/adapter.php';

$run_concurrent_role_workers = static function ( array $specs ) use ( $state_dir, $adapter_php ): array {
	$barrier_dir = $state_dir . '/race-553-' . bin2hex( random_bytes( 6 ) );
	mcp_assert( mkdir( $barrier_dir, 0700, true ), 'Created isolated concurrency barrier directory' );

	$worker_script = $barrier_dir . '/worker.php';
	$worker_php    = <<<'PHP'
<?php
$_SERVER['HTTP_HOST']       = '127.0.0.1';
$_SERVER['SERVER_PORT']     = 80;
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'POST';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require getcwd() . '/wordpress/wp-load.php';

$spec        = json_decode( (string) getenv( 'WP_MEM_RACE_SPEC' ), true, 512, JSON_THROW_ON_ERROR );
$barrier_dir = (string) $spec['barrierDir'];
$slot        = (string) $spec['slot'];
$expected    = (int) $spec['expected'];
$actor_id    = (int) $spec['actorId'];
$target_id   = (int) $spec['targetId'];
$new_role    = (string) $spec['role'];
$mode        = (string) $spec['mode'];
$use_mcp     = ! empty( $spec['useMcp'] );
$adapter     = (string) ( $spec['adapterPhp'] ?? '' );

if ( $use_mcp && '' !== $adapter && is_file( $adapter ) ) {
	if ( ! function_exists( 'mcp_assert' ) ) {
		function mcp_assert( $condition, string $message ): void {
			if ( ! $condition ) {
				throw new RuntimeException( $message );
			}
		}
	}
	require_once $adapter;
}

wp_set_current_user( $actor_id );

// Pre-initialize MCP session before the start barrier so concurrent workers race
// change-member-role itself rather than MCP session handshake usermeta writes.
if ( 'ability' === $mode && $use_mcp && function_exists( 'mcp_rpc' ) ) {
	mcp_rpc( 'tools/list' );
}

// Pre-warm in-process user and owner-query caches before synchronization so
// the losing worker must refresh live DB state after acquiring the lock.
get_userdata( 1 );
get_userdata( 2 );
get_userdata( $target_id );
wp_mem_roles_site_owner_ids();

// Hold briefly right before the DB capability write or user deletion so overlapping workers always collide.
add_filter(
	'update_user_metadata',
	static function ( $check, $object_id, $meta_key ) use ( $target_id, $barrier_dir, $slot ) {
		global $wpdb;
		static $held = false;
		if ( ! $held && (int) $object_id === $target_id && $meta_key === $wpdb->get_blog_prefix() . 'capabilities' ) {
			$held = true;
			file_put_contents( $barrier_dir . '/write-' . $slot, '1' );
			usleep( 180000 );
		}
		return $check;
	},
	1,
	3
);
add_action(
	'delete_user',
	static function ( $deleted_id ) use ( $target_id, $barrier_dir, $slot ) {
		static $held = false;
		if ( ! $held && (int) $deleted_id === $target_id ) {
			$held = true;
			file_put_contents( $barrier_dir . '/delete-' . $slot, '1' );
			usleep( 180000 );
		}
	},
	1,
	1
);

// Start barrier: release all workers together once WordPress is bootstrapped and caches are warm.
file_put_contents( $barrier_dir . '/ready-' . $slot, '1' );
$deadline = microtime( true ) + 5.0;
while ( microtime( true ) < $deadline ) {
	$ready = glob( $barrier_dir . '/ready-*' );
	if ( is_array( $ready ) && count( $ready ) >= $expected ) {
		break;
	}
	usleep( 5000 );
}

if ( 'ability' === $mode ) {
	if ( $use_mcp && function_exists( 'mcp_adapter_execute' ) ) {
		$res = mcp_adapter_execute(
			'change-member-role',
			array(
				'userId' => $target_id,
				'role'   => $new_role,
			)
		);
		echo wp_json_encode(
			array(
				'ok'         => ! empty( $res['success'] ),
				'status'     => ! empty( $res['success'] ) ? 200 : 409,
				'code'       => ! empty( $res['success'] ) ? '' : (string) ( $res['error'] ?? 'mcp_error' ),
				'ownerCount' => $res['data']['ownerCount'] ?? null,
			)
		);
	} else {
		$req = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/wp-mem/change-member-role/run' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( wp_json_encode( array( 'input' => array( 'userId' => $target_id, 'role' => $new_role ) ) ) );
		$resp = rest_do_request( $req );
		$data = $resp->get_data();
		echo wp_json_encode(
			array(
				'ok'         => $resp->get_status() >= 200 && $resp->get_status() < 300,
				'status'     => $resp->get_status(),
				'code'       => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
				'ownerCount' => is_array( $data ) ? ( $data['ownerCount'] ?? null ) : null,
			)
		);
	}
} elseif ( 'core_rest' === $mode ) {
	$req = new WP_REST_Request( 'POST', '/wp/v2/users/' . $target_id );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( array( 'roles' => array( $new_role ) ) ) );
	$resp = rest_do_request( $req );
	$data = $resp->get_data();
	echo wp_json_encode(
		array(
			'ok'     => $resp->get_status() >= 200 && $resp->get_status() < 300,
			'status' => $resp->get_status(),
			'code'   => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
		)
	);
} elseif ( 'profile' === $mode ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	do_action( 'edit_user_profile_update', $target_id );
	$user_obj = get_userdata( $target_id );
	$errors   = new WP_Error();
	$update   = (object) array(
		'ID'         => $target_id,
		'user_login' => $user_obj ? $user_obj->user_login : '',
		'user_email' => $user_obj ? $user_obj->user_email : '',
		'role'       => $new_role,
	);
	do_action_ref_array( 'user_profile_update_errors', array( &$errors, true, &$update ) );
	if ( $errors->has_errors() ) {
		echo wp_json_encode(
			array(
				'ok'     => false,
				'status' => 409,
				'code'   => (string) $errors->get_error_code(),
			)
		);
	} else {
		$updated_id = wp_update_user( (array) $update );
		$ok         = ! is_wp_error( $updated_id );
		echo wp_json_encode(
			array(
				'ok'     => $ok,
				'status' => $ok ? 200 : 409,
				'code'   => $ok ? '' : (string) $updated_id->get_error_code(),
			)
		);
	}
} elseif ( 'core_rest_delete_me' === $mode || 'core_rest_delete_id' === $mode ) {
	$route = 'core_rest_delete_me' === $mode ? '/wp/v2/users/me' : '/wp/v2/users/' . $target_id;
	$req   = new WP_REST_Request( 'DELETE', $route );
	$req->set_query_params(
		array(
			'force'    => true,
			'reassign' => (int) ( $spec['reassign'] ?? 3 ),
		)
	);
	$resp = rest_do_request( $req );
	$data = $resp->get_data();
	echo wp_json_encode(
		array(
			'ok'     => $resp->get_status() >= 200 && $resp->get_status() < 300,
			'status' => $resp->get_status(),
			'code'   => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
		)
	);
} elseif ( 'direct_set_role' === $mode ) {
	$u = new WP_User( $target_id );
	$u->set_role( $new_role );
	$fresh = wp_mem_roles_refresh_user( $target_id );
	echo wp_json_encode(
		array(
			'ok'    => $fresh instanceof WP_User && ! wp_mem_roles_is_effective_owner( $fresh ),
			'roles' => $fresh instanceof WP_User ? array_values( (array) $fresh->roles ) : array(),
		)
	);
}
PHP;
	file_put_contents( $worker_script, $worker_php );

	$procs = array();
	$pipes = array();
	$env   = getenv();
	if ( ! is_array( $env ) ) {
		$env = array();
	}
	$env['WP_MEM_E2E_STATE'] = $state_dir;
	if ( getenv( 'WP_MEM_TEST_MCP' ) ) {
		$env['WP_MEM_TEST_MCP'] = (string) getenv( 'WP_MEM_TEST_MCP' );
	}

	foreach ( $specs as $index => $spec ) {
		$worker_env                     = $env;
		$worker_env['WP_MEM_RACE_SPEC'] = wp_json_encode(
			array_merge(
				$spec,
				array(
					'barrierDir' => $barrier_dir,
					'slot'       => (string) $index,
					'expected'   => count( $specs ),
					'useMcp'     => (bool) getenv( 'WP_MEM_TEST_MCP' ),
					'adapterPhp' => $adapter_php,
				)
			)
		);
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$cmd = array( PHP_BINARY, '-d', 'sendmail_path=/usr/bin/false', $worker_script );
		$proc = proc_open( $cmd, $descriptors, $proc_pipes, getcwd(), $worker_env );
		mcp_assert( is_resource( $proc ), 'Spawned concurrent PHP worker #' . $index );
		fclose( $proc_pipes[0] );
		$procs[ $index ] = $proc;
		$pipes[ $index ] = $proc_pipes;
	}

	$results = array();
	foreach ( $procs as $index => $proc ) {
		$stdout = stream_get_contents( $pipes[ $index ][1] );
		$stderr = stream_get_contents( $pipes[ $index ][2] );
		fclose( $pipes[ $index ][1] );
		fclose( $pipes[ $index ][2] );
		$exit_code = proc_close( $proc );
		mcp_assert( 0 === $exit_code, "Concurrent worker #$index exited with $exit_code: $stderr $stdout" );
		$decoded = json_decode( trim( (string) $stdout ), true );
		mcp_assert( is_array( $decoded ), "Concurrent worker #$index returned valid JSON: $stdout" );
		$results[ $index ] = $decoded;
	}

	foreach ( glob( $barrier_dir . '/*' ) ?: array() as $file ) {
		@unlink( $file );
	}
	@rmdir( $barrier_dir );

	return $results;
};

$reset_two_owners = static function (): void {
	wp_set_current_user( 1 );
	wp_mem_roles_refresh_user( 1 );
	wp_mem_roles_refresh_user( 2 );
	( new WP_User( 1 ) )->set_role( 'administrator' );
	( new WP_User( 2 ) )->set_role( 'administrator' );
	clean_user_cache( 1 );
	clean_user_cache( 2 );
	$owners = wp_mem_roles_site_owner_ids( null, true );
	mcp_assert( array( 1, 2 ) === $owners, 'Reset site to exactly two owners [1, 2]' );
};

// 8a. Concurrent Abilities REST / MCP change-member-role demoting the last two owners.
$reset_two_owners();
$ability_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'ability', 'actorId' => 1, 'targetId' => 1, 'role' => 'editor' ),
		array( 'mode' => 'ability', 'actorId' => 2, 'targetId' => 2, 'role' => 'editor' ),
	)
);
$ability_ok   = array_values( array_filter( $ability_race, static fn ( $r ) => ! empty( $r['ok'] ) ) );
$ability_fail = array_values( array_filter( $ability_race, static fn ( $r ) => empty( $r['ok'] ) ) );
mcp_assert( 1 === count( $ability_ok ) && 1 === count( $ability_fail ), 'Concurrent change-member-role allows exactly one demotion and rejects the second' );
mcp_assert( 409 === (int) $ability_fail[0]['status'], 'Rejected concurrent change-member-role returns 409 conflict' );
mcp_assert( 1 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Exactly one workspace owner remains after concurrent change-member-role demotions' );

// 8b. Concurrent core REST /wp/v2/users demoting the last two owners (actor keeps promote_users so loser hits 409 wp_mem_last_owner).
$reset_two_owners();
$core_rest_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'core_rest', 'actorId' => $manager_id, 'targetId' => 1, 'role' => 'editor' ),
		array( 'mode' => 'core_rest', 'actorId' => $manager_id, 'targetId' => 2, 'role' => 'editor' ),
	)
);
$core_ok   = array_values( array_filter( $core_rest_race, static fn ( $r ) => ! empty( $r['ok'] ) ) );
$core_fail = array_values( array_filter( $core_rest_race, static fn ( $r ) => empty( $r['ok'] ) ) );
mcp_assert( 1 === count( $core_ok ) && 1 === count( $core_fail ), 'Concurrent /wp/v2/users demotions allow exactly one and reject the second: ' . wp_json_encode( $core_rest_race ) );
mcp_assert( 409 === (int) $core_fail[0]['status'] && 'wp_mem_last_owner' === $core_fail[0]['code'], 'Rejected concurrent /wp/v2/users demotion returns 409 wp_mem_last_owner: ' . wp_json_encode( $core_fail[0] ) );
mcp_assert( 1 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Exactly one workspace owner remains after concurrent /wp/v2/users demotions' );

// 8c. Mixed concurrent demotions: change-member-role vs core /wp/v2/users.
$reset_two_owners();
$mixed_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'ability', 'actorId' => 1, 'targetId' => 1, 'role' => 'editor' ),
		array( 'mode' => 'core_rest', 'actorId' => $manager_id, 'targetId' => 2, 'role' => 'editor' ),
	)
);
$mixed_ok   = array_values( array_filter( $mixed_race, static fn ( $r ) => ! empty( $r['ok'] ) ) );
$mixed_fail = array_values( array_filter( $mixed_race, static fn ( $r ) => empty( $r['ok'] ) ) );
mcp_assert( 1 === count( $mixed_ok ) && 1 === count( $mixed_fail ), 'Mixed concurrent ability + core REST demotions preserve one owner: ' . wp_json_encode( $mixed_race ) );
mcp_assert( 1 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Exactly one workspace owner remains after mixed concurrent demotions' );

// 8d. Concurrent wp-admin profile updates demoting the last two owners.
$reset_two_owners();
$profile_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'profile', 'actorId' => 1, 'targetId' => 1, 'role' => 'editor' ),
		array( 'mode' => 'profile', 'actorId' => 2, 'targetId' => 2, 'role' => 'editor' ),
	)
);
$profile_ok   = array_values( array_filter( $profile_race, static fn ( $r ) => ! empty( $r['ok'] ) ) );
$profile_fail = array_values( array_filter( $profile_race, static fn ( $r ) => empty( $r['ok'] ) ) );
mcp_assert( 1 === count( $profile_ok ) && 1 === count( $profile_fail ), 'Concurrent profile updates allow exactly one demotion and reject the second' );
mcp_assert( 'wp_mem_last_owner' === $profile_fail[0]['code'], 'Rejected concurrent profile update reports wp_mem_last_owner' );
mcp_assert( 1 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Exactly one workspace owner remains after concurrent profile demotions' );

// 8e. Concurrent direct WP_User::set_role() calls (low-level user_meta barrier).
$reset_two_owners();
$direct_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'direct_set_role', 'actorId' => 1, 'targetId' => 1, 'role' => 'editor' ),
		array( 'mode' => 'direct_set_role', 'actorId' => 2, 'targetId' => 2, 'role' => 'editor' ),
	)
);
$surviving_direct_owners = wp_mem_roles_site_owner_ids( null, true );
mcp_assert( 1 === count( $surviving_direct_owners ), 'Direct concurrent WP_User::set_role() calls still preserve one owner' );
$surviving_direct_user = wp_mem_roles_refresh_user( $surviving_direct_owners[0] );
mcp_assert( $surviving_direct_user instanceof WP_User && in_array( 'administrator', (array) $surviving_direct_user->roles, true ), 'Surviving owner keeps administrator role after blocked direct set_role()' );

// 8f. Cross-actor concurrent demotion (Owner 1 demotes Owner 2 while Owner 2 demotes Owner 1).
$reset_two_owners();
$cross_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'ability', 'actorId' => 1, 'targetId' => 2, 'role' => 'editor' ),
		array( 'mode' => 'ability', 'actorId' => 2, 'targetId' => 1, 'role' => 'editor' ),
	)
);
$cross_ok   = array_values( array_filter( $cross_race, static fn ( $r ) => ! empty( $r['ok'] ) ) );
$cross_fail = array_values( array_filter( $cross_race, static fn ( $r ) => empty( $r['ok'] ) ) );
mcp_assert( 1 === count( $cross_ok ) && 1 === count( $cross_fail ), 'Cross-actor concurrent owner demotions allow exactly one and reject the second' );
mcp_assert( 1 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Cross-actor concurrent demotions never leave zero owners' );

// 8g. Positive case: with 3 owners, concurrent demotions of 2 owners both succeed leaving the 3rd owner.
$reset_two_owners();
$third_owner_id = wp_insert_user(
	array(
		'user_login'   => 'third_owner_553',
		'display_name' => 'Third Owner 553',
		'user_email'   => 'third_owner_553@example.test',
		'user_pass'    => 'Pass123456!',
		'role'         => 'administrator',
	)
);
mcp_assert( is_int( $third_owner_id ) && $third_owner_id > 0, 'Created third owner fixture for positive concurrency check' );
mcp_assert( 3 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Site has 3 effective owners before concurrent demotion of 2' );
$three_owner_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'ability', 'actorId' => 2, 'targetId' => 2, 'role' => 'editor' ),
		array( 'mode' => 'ability', 'actorId' => 1, 'targetId' => 1, 'role' => 'editor' ),
	)
);
mcp_assert( ! empty( $three_owner_race[0]['ok'] ) && ! empty( $three_owner_race[1]['ok'] ), 'Both concurrent owner demotions succeed when a third owner remains' );
mcp_assert( array( $third_owner_id ) === wp_mem_roles_site_owner_ids( null, true ), 'Third owner remains the sole workspace owner' );
wp_set_current_user( $third_owner_id );
mcp_denied( 'change-member-role', array( 'userId' => $third_owner_id, 'role' => 'editor' ), 409 );

// 8h. Permission boundary, busy-lock fail-closed for owners, non-owner passthrough, and stale-lease recovery.
wp_set_current_user( 3 ); // subscriber cannot demote sole owner or disrupt lock state
mcp_denied( 'change-member-role', array( 'userId' => $third_owner_id, 'role' => 'editor' ), 403 );

// Concurrent DELETE /wp/v2/users/me vs DELETE /wp/v2/users/{id} on the last two disposable owners preserves one owner.
wp_set_current_user( $third_owner_id );
$disposable_owner_id = wp_insert_user(
	array(
		'user_login'   => 'disposable_owner_553',
		'display_name' => 'Disposable Owner 553',
		'user_email'   => 'disposable_owner_553@example.test',
		'user_pass'    => 'Pass123456!',
		'role'         => 'administrator',
	)
);
mcp_assert( is_int( $disposable_owner_id ) && $disposable_owner_id > 0, 'Created disposable second owner for DELETE /wp/v2/users/me concurrency test' );
mcp_assert( 2 === count( wp_mem_roles_site_owner_ids( null, true ) ), 'Exactly two owners exist before concurrent REST user deletions' );
$delete_me_race = $run_concurrent_role_workers(
	array(
		array( 'mode' => 'core_rest_delete_me', 'actorId' => $third_owner_id, 'targetId' => $third_owner_id, 'role' => '', 'reassign' => 3 ),
		array( 'mode' => 'core_rest_delete_me', 'actorId' => $disposable_owner_id, 'targetId' => $disposable_owner_id, 'role' => '', 'reassign' => 3 ),
	)
);
$delete_ok   = array_values( array_filter( $delete_me_race, static fn ( $r ) => ! empty( $r['ok'] ) ) );
$delete_fail = array_values( array_filter( $delete_me_race, static fn ( $r ) => empty( $r['ok'] ) ) );
mcp_assert( 1 === count( $delete_ok ) && 1 === count( $delete_fail ), 'Concurrent DELETE /wp/v2/users/me allows exactly one deletion and blocks the second: ' . wp_json_encode( $delete_me_race ) );
mcp_assert( 403 === (int) $delete_fail[0]['status'], 'Rejected concurrent DELETE /wp/v2/users/me returns 403: ' . wp_json_encode( $delete_fail[0] ) );
$surviving_after_delete = wp_mem_roles_site_owner_ids( null, true );
mcp_assert( 1 === count( $surviving_after_delete ), 'Exactly one workspace owner survives concurrent DELETE /wp/v2/users/me requests' );

$surviving_owner_id = $surviving_after_delete[0];
wp_set_current_user( $surviving_owner_id );
mcp_call( 'change-member-role', array( 'userId' => 1, 'role' => 'administrator' ) );
mcp_call( 'change-member-role', array( 'userId' => $surviving_owner_id, 'role' => 'editor' ) );
wp_set_current_user( 1 );
mcp_call( 'change-member-role', array( 'userId' => 2, 'role' => 'administrator' ) );

$lock_opt = wp_mem_roles_owner_lock_option_name();
$wpdb->query(
	$wpdb->prepare(
		"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
		$lock_opt,
		( time() + 30 ) . ':' . str_repeat( 'a', 32 ),
		'off'
	)
);
$short_wait = static fn (): int => 50;
add_filter( 'wp_mem_roles_owner_lock_wait_ms', $short_wait );
try {
	mcp_denied( 'change-member-role', array( 'userId' => 2, 'role' => 'editor' ), 409 );

	// Unchanged-role profile saves (e.g. email/password/display-name edits) are not rejected when the lock is busy.
	do_action( 'edit_user_profile_update', 3 );
	$unchanged_profile_errors = new WP_Error();
	$unchanged_profile_user   = (object) array( 'ID' => 3, 'role' => 'subscriber' );
	do_action_ref_array( 'user_profile_update_errors', array( &$unchanged_profile_errors, true, &$unchanged_profile_user ) );
	mcp_assert( ! $unchanged_profile_errors->has_errors(), 'Profile save with unchanged role succeeds even while owner lock is contended' );

	// Role-changing non-owner profile saves acquire the owner lock and surface an explicit validation error
	// instead of silently succeeding with a discarded role write when the lock is busy.
	do_action( 'edit_user_profile_update', 3 );
	$busy_profile_errors = new WP_Error();
	$busy_profile_user   = (object) array( 'ID' => 3, 'role' => 'editor' );
	do_action_ref_array( 'user_profile_update_errors', array( &$busy_profile_errors, true, &$busy_profile_user ) );
	mcp_assert( in_array( 'wp_mem_role_change_busy', $busy_profile_errors->get_error_codes(), true ), 'Role-changing non-owner profile update surfaces wp_mem_role_change_busy when owner lock is contended' );

	// Direct unserialized capability writes also fail closed while the owner lock is busy so a
	// stale non-owner write cannot race a concurrent promotion + demotion and leave zero owners.
	( new WP_User( 3 ) )->set_role( 'author' );
	$reader_under_busy = wp_mem_roles_refresh_user( 3 );
	mcp_assert( $reader_under_busy instanceof WP_User && array( 'subscriber' ) === array_values( (array) $reader_under_busy->roles ), 'Direct set_role() fails closed while owner lock is contended' );
} finally {
	remove_filter( 'wp_mem_roles_owner_lock_wait_ms', $short_wait );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $lock_opt ) );
}
mcp_assert( array( 1, 2 ) === wp_mem_roles_site_owner_ids( null, true ), 'Contended active lock fails closed without modifying roles' );

// Expired lock lease is atomically taken over via CAS so valid demotion succeeds.
$wpdb->query(
	$wpdb->prepare(
		"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
		$lock_opt,
		( time() - 30 ) . ':' . str_repeat( 'b', 32 ),
		'off'
	)
);
$recovered = mcp_call( 'change-member-role', array( 'userId' => 2, 'role' => 'editor' ) );
mcp_assert( true === $recovered['changed'] && 1 === $recovered['ownerCount'], 'Expired owner lock lease is atomically recovered via CAS' );
mcp_assert( array( 1 ) === wp_mem_roles_site_owner_ids( null, true ), 'User 1 remains sole owner after stale-lock recovery demotion' );

// Blocked remove_role() and blocked capability meta deletes preserve user_level and current_user state.
$sole_owner = new WP_User( 1 );
$sole_owner->remove_role( 'administrator' );
$after_remove_role = wp_mem_roles_refresh_user( 1 );
mcp_assert( $after_remove_role instanceof WP_User && in_array( 'administrator', (array) $after_remove_role->roles, true ), 'Blocked remove_role() on sole owner keeps administrator role' );
mcp_assert( 10 === (int) get_user_meta( 1, $wpdb->get_blog_prefix() . 'user_level', true ), 'Blocked remove_role() on sole owner preserves user_level 10' );
mcp_assert( in_array( 'administrator', (array) wp_get_current_user()->roles, true ), 'Blocked role write refreshes global current_user roles' );

$cap_meta_key   = $wpdb->get_blog_prefix() . 'capabilities';
$level_meta_key = $wpdb->get_blog_prefix() . 'user_level';
mcp_assert( false === delete_user_meta( 1, $cap_meta_key ), 'Direct capability meta delete is blocked for sole owner' );
mcp_assert( false === delete_user_meta( 1, $level_meta_key ), 'Follow-up user_level meta delete is also blocked after rejected capability delete' );
mcp_assert( 10 === (int) get_user_meta( 1, $level_meta_key, true ), 'Sole owner user_level remains 10 after blocked capability+level deletion sequence' );
mcp_assert( false === delete_metadata( 'user', 0, $cap_meta_key, '', true ), 'Bulk delete_metadata on capabilities is blocked while owners exist' );

wp_set_current_user( 1 );
mcp_feature( 356 );
