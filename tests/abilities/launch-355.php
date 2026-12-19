<?php
/**
 * Integration tests for #355 — Control who can reshare private content
 * through WordPress Abilities REST and the MCP adapter.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$make_page = static function ( string $title, string $content, string $status = 'private', int $author = 1 ): int {
	$args = array(
		'post_type'      => 'page',
		'post_title'     => $title,
		'post_content'   => $content,
		'post_status'    => $status,
		'post_author'    => $author,
		'comment_status' => 'open',
	);
	$id   = wp_insert_post( wp_slash( $args ), true );
	mcp_assert( is_int( $id ) && $id > 0, "Failed to create fixture page: $title" );
	mcp_assert( get_post_status( $id ) === $status, "Fixture page $title status mismatch" );
	return $id;
};

$extract_token = static function ( string $url, string $param ): string {
	$query = wp_parse_url( $url, PHP_URL_QUERY );
	parse_str( is_string( $query ) ? $query : '', $parts );
	$token = (string) ( $parts[ $param ] ?? '' );
	mcp_assert( '' !== $token, "Expected query parameter $param in URL: $url" );
	return $token;
};

$block = static fn( string $text ): string => "<!-- wp:paragraph --><p>{$text}</p><!-- /wp:paragraph -->";

// Create a disposable 4th subscriber account inside this isolated SQLite copy
// so we can test core editor (2), scoped collaborator (3), and recipient (4).
wp_set_current_user( 1 );
$recipient_id = wp_insert_user(
	array(
		'user_login'   => 'contractor',
		'user_email'   => 'contractor@example.test',
		'user_pass'    => wp_generate_password( 20 ),
		'display_name' => 'Contractor',
		'role'         => 'subscriber',
	)
);
mcp_assert( is_int( $recipient_id ) && $recipient_id > 0, 'Created disposable recipient account' );

$page_a = $make_page( 'Board Briefing', $block( 'Confidential board figures.' ), 'private', 1 );
$page_b = $make_page( 'Executive Comp', $block( 'Strictly separate private page.' ), 'private', 1 );

// 1. Anonymous callers are denied.
wp_set_current_user( 0 );
mcp_denied( 'get-resharing-policy', array( 'pageId' => $page_a ), 401 );
mcp_denied( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'editors' ), 401 );

// 2. Default policy (owner_only): owner sees full authority + eligible editors;
// core editor can edit content but cannot share or manage policy; outsider is denied.
wp_set_current_user( 1 );
$owner_policy = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_a ) );
mcp_assert( 'owner_only' === $owner_policy['mode'], 'Default resharing mode is owner_only' );
mcp_assert( true === $owner_policy['canShare'], 'Owner can share by default' );
mcp_assert( true === $owner_policy['canManagePolicy'], 'Owner can manage resharing policy' );
mcp_assert( array( 'view', 'comment', 'edit' ) === $owner_policy['allowedGrantLevels'], 'Owner can grant all levels' );
mcp_assert( 'preserved' === $owner_policy['existingGrantsPolicy'], 'Policy declares existing grants are preserved until revoked' );
mcp_assert( in_array( 2, array_column( $owner_policy['eligibleCollaborators'], 'userId' ), true ), 'Core editor appears as eligible collaborator' );

$owner_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $page_a ) );
mcp_assert( 'owner_only' === $owner_sharing['resharing']['mode'], 'get-page-sharing includes resharing summary' );

// Owner creates a baseline owner-owned link to prove delegates cannot tamper with owner items later.
$owner_link = mcp_call(
	'create-share-link',
	array(
		'pageId' => $page_a,
		'level'  => 'view',
		'label'  => 'Owner archive link',
	)
);
$owner_link_id = $owner_link['link']['id'];

// Outsider (recipient) has no access at all.
wp_set_current_user( $recipient_id );
mcp_denied( 'get-resharing-policy', array( 'pageId' => $page_a ), 403 );
mcp_denied( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'editors' ), 403 );
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view' ), 403 );

// Core editor (user 2) can read and edit content, but cannot share or change policy under owner_only.
wp_set_current_user( 2 );
$editor_policy_default = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_a ) );
mcp_assert( false === $editor_policy_default['canShare'], 'Core editor cannot share by default' );
mcp_assert( false === $editor_policy_default['canManagePolicy'], 'Core editor cannot manage policy' );
mcp_assert( '' === $editor_policy_default['maxGrantLevel'], 'Restricted core editor has empty maxGrantLevel' );
mcp_assert( empty( $editor_policy_default['delegates'] ), 'Non-manager never receives delegate list' );
mcp_assert( empty( $editor_policy_default['eligibleCollaborators'] ), 'Non-manager never receives eligible collaborator roster' );

$editor_sync = mcp_call( 'get-page-sync', array( 'pageId' => $page_a ) );
$editor_save = mcp_call(
	'save-page-sync',
	array(
		'pageId'       => $page_a,
		'baseRevision' => $editor_sync['revision'],
		'content'      => $block( 'Confidential board figures — reviewed by core editor.' ),
	)
);
mcp_assert( 'saved' === $editor_save['status'], 'Restricted core editor can still edit content' );

mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view' ), 403 );
mcp_denied( 'revoke-share-link', array( 'pageId' => $page_a, 'linkId' => $owner_link_id ), 403 );
mcp_denied( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'contractor@example.test', 'level' => 'view' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => $recipient_id, 'level' => 'view' ), 403 );
mcp_denied( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'editors', 'editorMaxLevel' => 'edit' ), 403 );

// Reader with view-only grant cannot share or manage policy, and owner cannot delegate to viewer/outsider/owner.
wp_set_current_user( 1 );
$reader_grant_res = mcp_call( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => 3, 'level' => 'view' ) );
$reader_grant_id  = $reader_grant_res['grants'][0]['id'];

wp_set_current_user( 3 );
$reader_policy = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_a ) );
mcp_assert( false === $reader_policy['canShare'], 'Viewer cannot share private page' );
mcp_assert( empty( $reader_policy['allowedGrantLevels'] ), 'Viewer has no allowed grant levels' );
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view' ), 403 );
mcp_denied( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'editors' ), 403 );

wp_set_current_user( 1 );
mcp_denied(
	'set-resharing-policy',
	array(
		'pageId'    => $page_a,
		'mode'      => 'delegates',
		'delegates' => array( array( 'userId' => 3, 'maxLevel' => 'view' ) ),
	),
	400
);
mcp_denied(
	'set-resharing-policy',
	array(
		'pageId'    => $page_a,
		'mode'      => 'delegates',
		'delegates' => array( array( 'userId' => $recipient_id, 'maxLevel' => 'view' ) ),
	),
	400
);
mcp_denied(
	'set-resharing-policy',
	array(
		'pageId'    => $page_a,
		'mode'      => 'delegates',
		'delegates' => array( array( 'userId' => 1, 'maxLevel' => 'view' ) ),
	),
	400
);

// 3. Owner delegates resharing on page A to core editor (user 2) capped at comment.
$delegated = mcp_call(
	'set-resharing-policy',
	array(
		'pageId'    => $page_a,
		'mode'      => 'delegates',
		'delegates' => array( array( 'userId' => 2, 'maxLevel' => 'comment' ) ),
	)
);
mcp_assert( 'delegates' === $delegated['mode'], 'Policy switched to delegates' );
mcp_assert( 1 === count( $delegated['delegates'] ) && 2 === $delegated['delegates'][0]['userId'], 'Core editor recorded as delegate' );
mcp_assert( 'comment' === $delegated['delegates'][0]['maxLevel'], 'Delegate ceiling is comment' );

wp_set_current_user( 2 );
$editor_policy_allowed = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_a ) );
mcp_assert( true === $editor_policy_allowed['canShare'], 'Delegated core editor can share page A' );
mcp_assert( false === $editor_policy_allowed['canManagePolicy'], 'Delegation never confers policy management' );
mcp_assert( 'comment' === $editor_policy_allowed['maxGrantLevel'], 'Delegated ceiling exposed as comment' );
mcp_assert( array( 'view', 'comment' ) === $editor_policy_allowed['allowedGrantLevels'], 'Allowed levels capped at view and comment' );

// Delegate sees only their own sharing items (never owner's link or reader's owner-created grant).
$editor_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $page_a ) );
mcp_assert( empty( $editor_sharing['links'] ), 'Delegate does not see owner-created links' );
mcp_assert( empty( $editor_sharing['grants'] ), 'Delegate does not see owner-created grants' );

// Delegate CANNOT grant edit, CANNOT self-promote/target owner, CANNOT modify owner items, CANNOT change policy, CANNOT share page B.
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'edit' ), 403 );
mcp_denied( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'contractor@example.test', 'level' => 'edit' ), 403 );
mcp_denied( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'editor@example.test', 'level' => 'view' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => $recipient_id, 'level' => 'edit' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => 2, 'level' => 'comment' ), 403 );
mcp_denied( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => 1, 'level' => 'view' ), 403 );
mcp_denied( 'revoke-share-link', array( 'pageId' => $page_a, 'linkId' => $owner_link_id ), 403 );
mcp_denied( 'update-page-grant', array( 'pageId' => $page_a, 'grantId' => $reader_grant_id, 'level' => 'comment' ), 403 );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $page_a, 'grantId' => $reader_grant_id ), 403 );
mcp_denied( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'editors', 'editorMaxLevel' => 'edit' ), 403 );
mcp_denied( 'create-share-link', array( 'pageId' => $page_b, 'level' => 'view' ), 403 );

// Delegate CAN create view/comment link, invite, and direct grant, and update/revoke their own items.
$del_link    = mcp_call( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view', 'label' => 'Delegate view link' ) );
$del_link_id = $del_link['link']['id'];
$del_token   = $extract_token( $del_link['url'], 'wp_mem_share' );

$del_invite    = mcp_call( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'external@example.test', 'level' => 'comment' ) );
$del_invite_id = $del_invite['invite']['id'];
$rev_invite    = mcp_call( 'revoke-page-invite', array( 'pageId' => $page_a, 'inviteId' => $del_invite_id ) );
mcp_assert( true === $rev_invite['revoked'], 'Delegate can revoke own invitation' );

$del_grant    = mcp_call( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => $recipient_id, 'level' => 'view' ) );
$del_grant_id = $del_grant['grants'][0]['id'];
$upd_grant    = mcp_call( 'update-page-grant', array( 'pageId' => $page_a, 'grantId' => $del_grant_id, 'level' => 'comment' ) );
mcp_assert( 'comment' === $upd_grant['grants'][0]['level'], 'Delegate can update own grant up to maxLevel' );
mcp_denied( 'update-page-grant', array( 'pageId' => $page_a, 'grantId' => $del_grant_id, 'level' => 'edit' ), 403 );

// Recipient gets only the allowed comment access (no edit, no share).
wp_set_current_user( $recipient_id );
$recipient_state = mcp_call( 'get-page-sharing', array( 'pageId' => $page_a ) );
mcp_assert( true === $recipient_state['access']['read'], 'Recipient can read' );
mcp_assert( true === $recipient_state['access']['comment'], 'Recipient can comment' );
mcp_assert( false === $recipient_state['access']['edit'], 'Recipient cannot edit' );
mcp_assert( false === $recipient_state['access']['share'], 'Recipient cannot reshare' );
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view' ), 403 );

// Delegate revokes their own link.
wp_set_current_user( 2 );
$rev_link = mcp_call( 'revoke-share-link', array( 'pageId' => $page_a, 'linkId' => $del_link_id ) );
mcp_assert( true === $rev_link['revoked'], 'Delegate can revoke own share link' );
wp_set_current_user( $recipient_id );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $del_token, 'pageId' => $page_a ), 403 );

// 4. Scoped editor under mode='editors' (capped at view), then downgraded to comment -> loses resharing immediately.
wp_set_current_user( 1 );
mcp_call( 'update-page-grant', array( 'pageId' => $page_a, 'grantId' => $reader_grant_id, 'level' => 'edit' ) );
$editors_mode = mcp_call( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'editors', 'editorMaxLevel' => 'view' ) );
mcp_assert( 'editors' === $editors_mode['mode'] && 'view' === $editors_mode['editorMaxLevel'], 'Policy switched to editors capped at view' );

wp_set_current_user( 3 );
$scoped_policy = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_a ) );
mcp_assert( true === $scoped_policy['canShare'] && 'view' === $scoped_policy['maxGrantLevel'], 'Scoped editor can share up to view under editors mode' );
$scoped_link = mcp_call( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view', 'label' => 'Scoped editor link' ) );
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'comment' ), 403 );
mcp_denied( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'owner_only' ), 403 );

// Owner downgrades reader from edit to comment -> reader immediately loses resharing.
wp_set_current_user( 1 );
mcp_call( 'update-page-grant', array( 'pageId' => $page_a, 'grantId' => $reader_grant_id, 'level' => 'comment' ) );
wp_set_current_user( 3 );
$scoped_after_downgrade = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_a ) );
mcp_assert( false === $scoped_after_downgrade['canShare'], 'Downgraded collaborator immediately loses resharing rights' );
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view' ), 403 );
mcp_denied( 'revoke-share-link', array( 'pageId' => $page_a, 'linkId' => $scoped_link['link']['id'] ), 403 );

// 5. Owner withdraws resharing on page A while enabling page B independently.
wp_set_current_user( 1 );
mcp_call( 'set-resharing-policy', array( 'pageId' => $page_b, 'mode' => 'editors', 'editorMaxLevel' => 'view' ) );
$withdrawn = mcp_call( 'set-resharing-policy', array( 'pageId' => $page_a, 'mode' => 'owner_only' ) );
mcp_assert( 'owner_only' === $withdrawn['mode'], 'Page A restricted back to owner_only' );

wp_set_current_user( 2 );
mcp_denied( 'create-share-link', array( 'pageId' => $page_a, 'level' => 'view' ), 403 );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $page_a, 'grantId' => $del_grant_id ), 403 );
$page_b_policy = mcp_call( 'get-resharing-policy', array( 'pageId' => $page_b ) );
mcp_assert( true === $page_b_policy['canShare'], 'Page B resharing policy remains unaffected' );

// Existing recipient grant on page A remains active until owner explicitly revokes it.
wp_set_current_user( $recipient_id );
$recipient_still = mcp_call( 'get-page-sharing', array( 'pageId' => $page_a ) );
mcp_assert( true === $recipient_still['access']['comment'], 'Existing grant preserved after resharing withdrawal' );

// Owner can review and revoke the delegate-created grant cleanly.
wp_set_current_user( 1 );
$rev_del_grant = mcp_call( 'revoke-page-grant', array( 'pageId' => $page_a, 'grantId' => $del_grant_id ) );
mcp_assert( true === $rev_del_grant['revoked'], 'Owner revokes delegate-created grant' );
wp_set_current_user( $recipient_id );
mcp_denied( 'get-page-sharing', array( 'pageId' => $page_a ), 403 );

mcp_feature( 355 );
