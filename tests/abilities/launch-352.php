<?php
/**
 * #352 — Workspace administration through WordPress Abilities REST and MCP Adapter.
 *
 * Covers discovery, separate capability enforcement (manage_options, list_users,
 * create_users, delete_users), safe member field selection, pagination, member
 * lifecycle safety guards, personal override preservation and denied access.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

mcp_feature( 352 );

$expected_slugs = array(
	'get-workspace-settings',
	'update-workspace-settings',
	'list-workspace-members',
	'add-workspace-member',
	'remove-workspace-member',
);

// 1. Discovery and metadata verification as owner (admin, user 1).
wp_set_current_user( 1 );
foreach ( $expected_slugs as $slug ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	mcp_assert( null !== $ability, "Missing ability wp-mem/$slug" );
	mcp_assert( in_array( 352, $ability->get_meta_item( 'wp_mem_features' ), true ), "Ability $slug must map to #352" );
}

if ( function_exists( 'mcp_adapter_tool' ) ) {
	$discovered = array_column( mcp_adapter_tool( 'discover-abilities' )['abilities'], 'name' );
	foreach ( $expected_slugs as $slug ) {
		mcp_assert( in_array( 'wp-mem/' . $slug, $discovered, true ), "MCP discovery omitted wp-mem/$slug" );
	}
}

$owner_config = wp_mem_entry_build_config()['admin'];
mcp_assert(
	$owner_config['canManageSettings'] && $owner_config['canListUsers'] && $owner_config['canCreateUsers'] && $owner_config['canRemoveUsers'] && $owner_config['canAccess'],
	'Owner must receive full workspace administration capability flags'
);

// 2. Read current defaults and update safe site settings while preserving personal overrides.
$initial = mcp_call( 'get-workspace-settings' );
mcp_assert( 'workspace' === $initial['defaultMode'], 'Initial defaultMode should be workspace' );
mcp_assert( 1 === $initial['siteId'], 'Settings should report current siteId' );
$role_slugs = array_column( $initial['editableRoles'], 'slug' );
mcp_assert( ! in_array( 'administrator', $role_slugs, true ), 'editableRoles must exclude administrator for default_role' );
mcp_assert( in_array( 'subscriber', $role_slugs, true ), 'editableRoles must include subscriber' );

// Give owner (user 1) and editor (user 2) explicit personal workspace overrides; leave reader (user 3) without one.
wp_mem_switch_set_mode( 1, 'workspace' );
wp_mem_switch_set_mode( 2, 'workspace' );
delete_user_option( 3, WP_MEM_MODE_OPTION, false );

$updated = mcp_call(
	'update-workspace-settings',
	array(
		'defaultMode'    => 'native',
		'siteTitle'      => 'Team Admin Hub',
		'siteTagline'    => 'Shared team defaults',
		'defaultRole'    => 'contributor',
		'membershipOpen' => true,
	)
);
mcp_assert( 'native' === $updated['defaultMode'] && 'native' === wp_mem_default_admin_mode(), 'defaultMode did not persist' );
mcp_assert( 'Team Admin Hub' === $updated['siteTitle'] && 'Team Admin Hub' === get_option( 'blogname' ), 'siteTitle did not persist' );
mcp_assert( 'Shared team defaults' === $updated['siteTagline'], 'siteTagline did not persist' );
mcp_assert( 'contributor' === $updated['defaultRole'] && 'contributor' === get_option( 'default_role' ), 'defaultRole did not persist' );
mcp_assert( true === $updated['membershipOpen'] && '1' === (string) get_option( 'users_can_register' ), 'membershipOpen did not persist' );
mcp_assert( 'workspace' === get_user_option( WP_MEM_MODE_OPTION, 1 ) && 'workspace' === wp_mem_switch_get_mode( 1 ), 'Saving owner must keep explicit personal workspace override' );
mcp_assert( 'workspace' === wp_mem_switch_get_mode( 2 ), 'Personal workspace override must win after site default change' );
mcp_assert( 'native' === wp_mem_switch_get_mode( 3 ), 'User without override must follow updated site default' );

// Resaving the same default through both update-workspace-settings and Settings → wp-mem helper must preserve owner and user overrides.
$resaved = mcp_call( 'update-workspace-settings', array( 'defaultMode' => 'native' ) );
mcp_assert( 'native' === $resaved['defaultMode'], 'Resaving unchanged defaultMode must succeed' );
mcp_assert( 'workspace' === get_user_option( WP_MEM_MODE_OPTION, 1 ) && 'workspace' === get_user_option( WP_MEM_MODE_OPTION, 2 ), 'Resaving defaultMode via ability must preserve all explicit personal overrides' );
$shared_save = wp_mem_settings_update_default_mode( 'native' );
mcp_assert( ! empty( $shared_save['ok'] ) && 'workspace' === get_user_option( WP_MEM_MODE_OPTION, 1 ) && 'workspace' === get_user_option( WP_MEM_MODE_OPTION, 2 ), 'Settings → wp-mem save helper must preserve owner and other personal overrides' );

// Reject invalid setting values without mutating stored options.
mcp_denied( 'update-workspace-settings', array(), 400 );
mcp_denied( 'update-workspace-settings', array( 'defaultMode' => 'invalid' ), 400 );
mcp_denied( 'update-workspace-settings', array( 'siteTitle' => '   ' ), 400 );
mcp_denied( 'update-workspace-settings', array( 'defaultRole' => 'administrator' ), 400 );
mcp_denied( 'update-workspace-settings', array( 'defaultRole' => 'nonexistent_role' ), 400 );
mcp_assert( 'native' === wp_mem_default_admin_mode() && 'Team Admin Hub' === get_option( 'blogname' ), 'Failed updates must leave settings unchanged' );

// 3. Member listing, search, role filtering, pagination and safe field selection.
$page1 = mcp_call( 'list-workspace-members', array( 'page' => 1, 'perPage' => 2 ) );
mcp_assert( $page1['total'] >= 3 && 2 === count( $page1['items'] ) && $page1['totalPages'] >= 2, 'Pagination must return exact page slices' );
$page2 = mcp_call( 'list-workspace-members', array( 'page' => 2, 'perPage' => 2 ) );
mcp_assert( count( $page2['items'] ) >= 1 && $page2['items'][0]['id'] !== $page1['items'][0]['id'], 'Page 2 must advance offset' );

$encoded_members = wp_json_encode( $page1 );
foreach ( array( 'user_pass', 'user_activation_key', 'session_tokens', 'application_passwords' ) as $forbidden ) {
	mcp_assert( false === strpos( $encoded_members, $forbidden ), "Member listing leaked $forbidden" );
}

$searched = mcp_call( 'list-workspace-members', array( 'search' => 'reader', 'role' => 'subscriber' ) );
mcp_assert( 1 === $searched['total'] && 'reader' === $searched['items'][0]['login'], 'Member search + role filter failed' );

// 4. Safe member creation (site default role, welcome email, no secret disclosure) and removal guards.
$added = mcp_call(
	'add-workspace-member',
	array(
		'login'            => 'mcpfixture352',
		'email'            => 'mcpfixture352@example.test',
		'displayName'      => 'MCP Fixture',
		'sendNotification' => true,
	)
);
$fixture_id = (int) ( $added['member']['id'] ?? 0 );
mcp_assert( $fixture_id > 0 && 'mcpfixture352' === $added['member']['login'], 'Fixture member was not created' );
mcp_assert( array( 'contributor' ) === $added['member']['roles'], 'New member must inherit current site default_role' );
mcp_assert( true === $added['notificationSent'], 'Welcome email flag should be true' );
$encoded_added = wp_json_encode( $added );
mcp_assert( false === strpos( $encoded_added, 'user_pass' ) && false === strpos( $encoded_added, 'user_activation_key' ), 'Add response leaked credentials' );

// Duplicate login/email and caller-supplied role must be rejected.
mcp_denied( 'add-workspace-member', array( 'login' => 'mcpfixture352', 'email' => 'other352@example.test' ), 409 );
mcp_denied( 'add-workspace-member', array( 'login' => 'other352', 'email' => 'mcpfixture352@example.test' ), 409 );
mcp_denied( 'add-workspace-member', array( 'login' => 'badrole352', 'email' => 'badrole352@example.test', 'role' => 'administrator' ), 400 );

// Self-removal and missing target must be rejected.
mcp_denied( 'remove-workspace-member', array( 'userId' => 1 ), 400 );
mcp_denied( 'remove-workspace-member', array( 'userId' => 999999 ), 404 );

// Member who owns workspace content must not be deleted without reassignment (#359 boundary).
$author_res = mcp_call(
	'add-workspace-member',
	array(
		'login'            => 'author352',
		'email'            => 'author352@example.test',
		'sendNotification' => false,
	)
);
$author_id = (int) $author_res['member']['id'];
$owned_page = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Owned workspace page',
		'post_status' => 'private',
		'post_author' => $author_id,
	),
	true
);
mcp_assert( is_int( $owned_page ) && $owned_page > 0, 'Failed to seed owned page' );
mcp_denied( 'remove-workspace-member', array( 'userId' => $author_id ), 409 );
mcp_assert( false !== get_userdata( $author_id ), 'Member with content must remain intact after 409 refusal' );

// Zero-content fixture member can be safely removed.
$removed = mcp_call( 'remove-workspace-member', array( 'userId' => $fixture_id ) );
mcp_assert( true === $removed['removed'] && $fixture_id === $removed['userId'], 'Fixture member removal failed' );
mcp_assert( false === get_userdata( $fixture_id ), 'Removed member still exists' );

// 5. Granular capability separation: settings-only, list-users-only, and remove-only custom roles.
add_role( 'wp_mem_settings_only', 'Settings only', array( 'read' => true, 'manage_options' => true ) );
add_role( 'wp_mem_list_only', 'List only', array( 'read' => true, 'list_users' => true ) );
add_role( 'wp_mem_remove_only', 'Remove only', array( 'read' => true, 'delete_users' => true ) );
$settings_user_id = wp_insert_user(
	array(
		'user_login' => 'settingsonly352',
		'user_email' => 'settingsonly352@example.test',
		'user_pass'  => 'SecretPass352!',
		'role'       => 'wp_mem_settings_only',
	)
);
$list_user_id = wp_insert_user(
	array(
		'user_login' => 'listonly352',
		'user_email' => 'listonly352@example.test',
		'user_pass'  => 'SecretPass352!',
		'role'       => 'wp_mem_list_only',
	)
);
$remove_user_id = wp_insert_user(
	array(
		'user_login' => 'removeonly352',
		'user_email' => 'removeonly352@example.test',
		'user_pass'  => 'SecretPass352!',
		'role'       => 'wp_mem_remove_only',
	)
);
mcp_assert( is_int( $settings_user_id ) && is_int( $list_user_id ) && is_int( $remove_user_id ), 'Failed to seed granular capability users' );

wp_set_current_user( $remove_user_id );
$remove_only_cfg = wp_mem_entry_build_config()['admin'];
mcp_assert( true === $remove_only_cfg['canRemoveUsers'] && false === $remove_only_cfg['canListUsers'] && false === $remove_only_cfg['canManageSettings'] && false === $remove_only_cfg['canCreateUsers'], 'Remove-only role flags must remain narrowly scoped' );
mcp_denied( 'get-workspace-settings', array(), 403 );
mcp_denied( 'update-workspace-settings', array( 'defaultMode' => 'native' ), 403 );
mcp_denied( 'list-workspace-members', array(), 403 );
mcp_denied( 'add-workspace-member', array( 'login' => 'nope3', 'email' => 'nope3@example.test' ), 403 );
// Remove-only role still cannot delete a user with authored content (409) or self (400).
mcp_denied( 'remove-workspace-member', array( 'userId' => $remove_user_id ), 400 );
mcp_denied( 'remove-workspace-member', array( 'userId' => $author_id ), 409 );

wp_set_current_user( $settings_user_id );
mcp_assert( 'native' === mcp_call( 'get-workspace-settings' )['defaultMode'], 'manage_options user must read settings' );
mcp_assert( 'workspace' === mcp_call( 'update-workspace-settings', array( 'defaultMode' => 'workspace' ) )['defaultMode'], 'manage_options user must update settings' );
mcp_denied( 'list-workspace-members', array(), 403 );
mcp_denied( 'add-workspace-member', array( 'login' => 'nope1', 'email' => 'nope1@example.test' ), 403 );
mcp_denied( 'remove-workspace-member', array( 'userId' => $author_id ), 403 );

wp_set_current_user( $list_user_id );
mcp_assert( mcp_call( 'list-workspace-members' )['total'] >= 3, 'list_users user must list members' );
mcp_denied( 'get-workspace-settings', array(), 403 );
mcp_denied( 'update-workspace-settings', array( 'defaultMode' => 'native' ), 403 );
mcp_denied( 'add-workspace-member', array( 'login' => 'nope2', 'email' => 'nope2@example.test' ), 403 );
mcp_denied( 'remove-workspace-member', array( 'userId' => $author_id ), 403 );

// 6. Ordinary members (editor and subscriber) and anonymous users are denied all admin operations.
foreach ( array( 2, 3 ) as $member_id ) {
	wp_set_current_user( $member_id );
	$member_admin = wp_mem_entry_build_config()['admin'];
	mcp_assert( ! $member_admin['canAccess'], "Ordinary member $member_id must not receive admin access flags" );
	mcp_denied( 'get-workspace-settings', array(), 403 );
	mcp_denied( 'update-workspace-settings', array( 'defaultMode' => 'native', 'siteTitle' => 'Unauthorized' ), 403 );
	mcp_denied( 'list-workspace-members', array(), 403 );
	mcp_denied( 'add-workspace-member', array( 'login' => 'denied' . $member_id, 'email' => 'denied' . $member_id . '@example.test' ), 403 );
	mcp_denied( 'remove-workspace-member', array( 'userId' => $author_id ), 403 );
}

wp_set_current_user( 0 );
mcp_denied( 'get-workspace-settings', array(), 401 );
mcp_denied( 'update-workspace-settings', array( 'defaultMode' => 'native' ), 401 );
mcp_denied( 'list-workspace-members', array(), 401 );
mcp_denied( 'add-workspace-member', array( 'login' => 'anon352', 'email' => 'anon352@example.test' ), 401 );
mcp_denied( 'remove-workspace-member', array( 'userId' => $author_id ), 401 );

// 7. Re-verify as owner that denied writes left settings intact.
wp_set_current_user( 1 );
$final = mcp_call( 'get-workspace-settings' );
mcp_assert( 'workspace' === $final['defaultMode'] && 'Team Admin Hub' === $final['siteTitle'], 'Denied callers must not alter stored defaults' );
