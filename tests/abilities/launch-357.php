<?php
/**
 * Integration tests for #357 — Limit guest accounts to explicitly shared pages.
 *
 * Exercises guest onboarding for fresh email recipients, safe reuse of existing
 * identities without role elevation, least-privilege isolation across nested pages,
 * files, databases, records, search, sidebar tree, and member administration, plus
 * positive and negative WordPress Abilities REST and MCP adapter workflows.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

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

$read_mail = static function (): array {
	$file = getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl';
	if ( ! is_file( $file ) ) {
		return array();
	}
	$lines = array_filter( explode( "\n", trim( (string) file_get_contents( $file ) ) ) );
	$out   = array();
	foreach ( $lines as $line ) {
		$decoded = json_decode( $line, true );
		if ( is_array( $decoded ) ) {
			$out[] = $decoded;
		}
	}
	return $out;
};

$block = static fn( string $text ): string => "<!-- wp:paragraph --><p>{$text}</p><!-- /wp:paragraph -->";

// -------------------------------------------------------------------------
// 1. Setup private hierarchy, sibling, attachments, databases and records.
// -------------------------------------------------------------------------

wp_set_current_user( 1 );
mcp_assert( ! get_option( 'users_can_register' ), 'Open WordPress registration must remain disabled by default' );

$parent_id  = $make_page( 'Private Parent Vault 357', $block( 'SecretParentToken357' ), 'private' );
$shared_id  = $make_page( 'External Review Brief 357', $block( 'SharedReviewContent357' ), 'private', array( 'post_parent' => $parent_id ) );
$child_id   = $make_page( 'Private Child Appendix 357', $block( 'SecretChildToken357' ), 'private', array( 'post_parent' => $shared_id ) );
$sibling_id = $make_page( 'Private Sibling Budget 357', $block( 'SecretSiblingToken357' ), 'private', array( 'post_parent' => $parent_id ) );
$public_id  = $make_page( 'Unshared Public Notice 357', $block( 'UnsharedPublicToken357' ), 'publish' );

// Attach one file to the shared page and one file to the unshared private sibling.
$shared_upload   = mcp_call(
	'upload-media',
	array(
		'pageId'        => $shared_id,
		'filename'      => 'shared-brief-357.txt',
		'mimeType'      => 'text/plain',
		'contentBase64' => base64_encode( 'Shared attachment body 357' ),
	)
);
$shared_media_id = (int) $shared_upload['id'];
mcp_call( 'attach-file', array( 'pageId' => $shared_id, 'attachmentId' => $shared_media_id ) );

$sibling_upload   = mcp_call(
	'upload-media',
	array(
		'pageId'        => $sibling_id,
		'filename'      => 'sibling-secret-357.txt',
		'mimeType'      => 'text/plain',
		'contentBase64' => base64_encode( 'Sibling secret attachment 357' ),
	)
);
$sibling_media_id = (int) $sibling_upload['id'];
mcp_call( 'attach-file', array( 'pageId' => $sibling_id, 'attachmentId' => $sibling_media_id ) );

// Create both a private database and a workspace-shared database with records.
$private_db     = mcp_call( 'create-database', array( 'title' => 'Private Tracker 357', 'visibility' => 'private' ) )['database'];
$private_record = mcp_call( 'create-record', array( 'databaseId' => $private_db['id'], 'title' => 'Private Record 357', 'content' => 'SecretRecord357' ) )['record'];

$workspace_db     = mcp_call( 'create-database', array( 'title' => 'Workspace Tracker 357', 'visibility' => 'workspace' ) )['database'];
$workspace_record = mcp_call( 'create-record', array( 'databaseId' => $workspace_db['id'], 'title' => 'Workspace Record 357', 'visibility' => 'workspace', 'content' => 'WorkspaceRecord357' ) )['record'];

// -------------------------------------------------------------------------
// 2. Invite a fresh email recipient via Abilities REST / MCP & verify mail.
// -------------------------------------------------------------------------

$guest_email      = 'outside-reviewer@example.test';
$mail_count_start = count( $read_mail() );

$invite_res = mcp_call(
	'create-page-invite',
	array(
		'pageId'        => $shared_id,
		'email'         => $guest_email,
		'level'         => 'comment',
		'expiresInDays' => 7,
	)
);
$invite_id    = $invite_res['invite']['id'];
$invite_token = $extract_token( $invite_res['url'], 'wp_mem_invite' );

mcp_assert( 'pending' === $invite_res['invite']['status'], 'New guest invitation starts pending' );
mcp_assert( $guest_email === $invite_res['invite']['email'], 'Invitation binds recipient email' );
mcp_assert( false === get_user_by( 'email', $guest_email ), 'Inviting does not pre-create a WordPress user' );

$new_mails = array_slice( $read_mail(), $mail_count_start );
mcp_assert( count( $new_mails ) >= 1, 'Captured mail recorded guest invitation' );
$invite_mail = end( $new_mails );
mcp_assert( $guest_email === $invite_mail['to'], 'Captured mail addressed to fresh guest email' );
mcp_assert( false !== strpos( $invite_mail['message'], 'wp_mem_invite=' . $invite_token ), 'Captured mail carries invite token URL' );
mcp_assert( false === strpos( $invite_mail['message'], 'External Review Brief 357' ), 'Captured mail redacts private page title' );

// Owner inspects invitation via inspect-page-invite without exposing raw secrets.
$inspected_pending = mcp_call(
	'inspect-page-invite',
	array(
		'pageId'   => $shared_id,
		'inviteId' => $invite_id,
	)
);
mcp_assert( 'pending' === $inspected_pending['invite']['status'], 'Inspect reports pending status' );
mcp_assert( 'new_guest' === $inspected_pending['invite']['accountScope'], 'Inspect reports new_guest onboarding scope' );
mcp_assert( false === $inspected_pending['invite']['isGuestAccount'], 'Pending invite has no guest user yet' );
mcp_assert( false === $inspected_pending['invite']['hasActiveGrant'], 'Pending invite has no active grant yet' );
mcp_assert( false === strpos( wp_json_encode( $inspected_pending ), $invite_token ), 'Inspect never leaks raw invite token' );

// Anonymous and unauthorized callers cannot inspect or create invitations.
wp_set_current_user( 0 );
mcp_denied( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ), 401 );
wp_set_current_user( 3 );
mcp_denied( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ), 403 );

// A collaborator with distribution rights cannot inspect someone else's invitation.
wp_set_current_user( 1 );
if ( wp_has_ability( 'wp-mem/set-resharing-policy' ) ) {
	mcp_call( 'set-resharing-policy', array( 'pageId' => $shared_id, 'mode' => 'editors', 'editorMaxLevel' => 'view' ) );
}
wp_set_current_user( 2 );
mcp_denied( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ), 403 );

// Wrong signed-in account (editor) cannot redeem guest's invitation.
wp_set_current_user( 2 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ), 403 );

// -------------------------------------------------------------------------
// 3. Test onboarding validation failures and account creation failure path.
// -------------------------------------------------------------------------

wp_set_current_user( 0 );
$short_pw = wp_mem_guest_complete_onboarding( $invite_token, $shared_id, 'Outside Reviewer', 'short' );
mcp_assert( is_wp_error( $short_pw ) && 'wp_mem_invalid_password' === $short_pw->get_error_code(), 'Short password fails onboarding validation' );
mcp_assert( false === get_user_by( 'email', $guest_email ), 'Failed password leaves no user created' );

// Wrong page ID with valid token fails closed.
$wrong_page = wp_mem_guest_complete_onboarding( $invite_token, $sibling_id, 'Outside Reviewer', 'GuestPass357!' );
mcp_assert( is_wp_error( $wrong_page ) && 403 === ( $wrong_page->get_error_data()['status'] ?? 0 ), 'Mismatched pageId rejected during onboarding' );

// Simulated wp_insert_user failure leaves the invitation pending and unconsumed.
$fail_insert = static fn() => '';
add_filter( 'pre_user_login', $fail_insert, 99 );
$insert_err = wp_mem_guest_complete_onboarding( $invite_token, $shared_id, 'Outside Reviewer', 'GuestPass357!' );
remove_filter( 'pre_user_login', $fail_insert, 99 );
mcp_assert( is_wp_error( $insert_err ) && 'wp_mem_guest_create_failed' === $insert_err->get_error_code(), 'Account creation error surfaces cleanly' );
mcp_assert( false === get_user_by( 'email', $guest_email ), 'Failed account creation leaves no dangling user' );

// -------------------------------------------------------------------------
// 4. Complete guest onboarding and verify least-privilege isolation.
// -------------------------------------------------------------------------

$onboarded = wp_mem_guest_complete_onboarding( $invite_token, $shared_id, 'Outside Reviewer', 'GuestPass357!' );
mcp_assert( is_array( $onboarded ) && ! empty( $onboarded['created'] ), 'Fresh guest onboarding succeeded' );
$guest_id = (int) $onboarded['userId'];
mcp_assert( $guest_id > 0 && $shared_id === (int) $onboarded['pageId'], 'Onboarded guest bound to invited page' );
mcp_assert( 'comment' === $onboarded['level'], 'Onboarded guest received exact comment level' );
mcp_assert( ! get_option( 'users_can_register' ), 'Onboarding never enables global users_can_register' );

$guest_user = get_userdata( $guest_id );
mcp_assert( $guest_user instanceof WP_User && array( 'subscriber' ) === array_values( $guest_user->roles ), 'Guest account has least-privilege subscriber role only' );
mcp_assert( wp_mem_guest_is_scoped_guest( $guest_id ), 'Guest account is tagged as page-scoped guest' );
mcp_assert( ! user_can( $guest_id, 'edit_pages' ) && ! user_can( $guest_id, 'list_users' ) && ! user_can( $guest_id, 'manage_options' ) && ! user_can( $guest_id, 'upload_files' ), 'Guest has no editor, upload, or user-admin capabilities' );

// Replaying unauthenticated onboarding with the already-accepted token fails closed.
$replay_onboard = wp_mem_guest_complete_onboarding( $invite_token, $shared_id, 'Replay Attacker', 'AnotherPass357!' );
mcp_assert( is_wp_error( $replay_onboard ) && 'wp_mem_invite_used' === $replay_onboard->get_error_code(), 'Replayed onboarding invitation is rejected' );

// Verify admin inspection sees accepted guest invite and #358-compatible grant records.
wp_set_current_user( 1 );
$inspected_accepted = mcp_call( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ) );
mcp_assert( 'accepted' === $inspected_accepted['invite']['status'], 'Invite status updated to accepted' );
mcp_assert( $guest_id === $inspected_accepted['invite']['acceptedBy'], 'Invite records accepting guest user ID' );
mcp_assert( 'guest' === $inspected_accepted['invite']['accountScope'], 'Inspect identifies scoped guest account' );
mcp_assert( true === $inspected_accepted['invite']['isGuestAccount'], 'Inspect flags guest account' );
mcp_assert( true === $inspected_accepted['invite']['hasActiveGrant'], 'Inspect confirms active grant' );

$admin_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $shared_id ) );
$guest_grants  = array_values( array_filter( $admin_sharing['grants'], static fn( $g ) => (int) $g['userId'] === $guest_id ) );
mcp_assert( 1 === count( $guest_grants ) && 'invite' === $guest_grants[0]['source'] && 'comment' === $guest_grants[0]['level'], 'Standard per-page invite grant recorded for #358' );
$guest_grant_id = $guest_grants[0]['id'];

// Acting as the onboarded guest through WordPress Abilities REST and MCP:
wp_set_current_user( $guest_id );

// Allowed actions on the granted page.
$shared_doc = mcp_call( 'get-document', array( 'pageId' => $shared_id ) );
mcp_assert( 'External Review Brief 357' === $shared_doc['title'], 'Guest can read granted page' );
mcp_assert( empty( $shared_doc['ancestors'] ), 'Unshared private parent omitted from guest breadcrumbs' );
mcp_assert( empty( $shared_doc['children'] ), 'Unshared private child omitted from guest child list' );
mcp_assert( 0 === (int) $shared_doc['parentId'], 'Unshared private parent ID hidden from guest' );
mcp_assert( false === $shared_doc['canEdit'], 'Comment-level guest cannot edit document' );

$guest_sharing = mcp_call( 'get-page-sharing', array( 'pageId' => $shared_id ) );
mcp_assert( true === $guest_sharing['access']['read'] && true === $guest_sharing['access']['comment'], 'Guest sees read and comment access' );
mcp_assert( false === $guest_sharing['access']['edit'] && false === $guest_sharing['access']['share'], 'Guest lacks edit and share access' );
mcp_assert( empty( $guest_sharing['links'] ) && empty( $guest_sharing['invites'] ) && empty( $guest_sharing['grants'] ), 'Guest cannot inspect links, invites or grants' );

$comment_res = mcp_call( 'add-comment', array( 'pageId' => $shared_id, 'content' => 'Guest review feedback 357.' ) );
mcp_assert( ! empty( $comment_res['commentId'] ), 'Guest can perform granted comment action' );

$shared_media_list = mcp_call( 'list-page-media', array( 'pageId' => $shared_id ) );
mcp_assert( 1 === (int) $shared_media_list['count'] && in_array( $shared_media_id, array_column( $shared_media_list['media'], 'attachmentId' ), true ), 'Guest can see attachment on shared page' );

$shared_pages = mcp_call( 'list-shared-pages' );
mcp_assert( array( $shared_id ) === array_column( $shared_pages['pages'], 'id' ), 'list-shared-pages exposes only granted page' );

// Denied actions on the granted page (no edit, no share, no invite management).
mcp_denied( 'update-document', array( 'pageId' => $shared_id, 'title' => 'Tampered' ), 403 );
mcp_denied( 'get-live-session', array( 'pageId' => $shared_id ), 403 );
mcp_denied( 'create-page-invite', array( 'pageId' => $shared_id, 'email' => 'another@example.test', 'level' => 'view' ), 403 );
mcp_denied( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ), 403 );
mcp_denied( 'revoke-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ), 403 );

// Denied access to unshared parent, child, sibling, unshared public page, and sibling file.
foreach ( array( $parent_id, $child_id, $sibling_id, $public_id ) as $blocked_page ) {
	mcp_denied( 'get-document', array( 'pageId' => $blocked_page ), 403 );
	mcp_denied( 'get-page-sharing', array( 'pageId' => $blocked_page ), 403 );
}
mcp_denied( 'list-page-media', array( 'pageId' => $sibling_id ), 403 );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $sibling_media_id ) )->get_status(), 'Guest cannot read unshared attachment via core REST' );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_status(), 'Guest cannot enumerate media collection via core REST' );

// Denied access to both private and workspace-shared databases and records.
$guest_dbs = mcp_call( 'list-databases' );
mcp_assert( empty( $guest_dbs['databases'] ), 'Scoped guest sees zero unshared databases' );
foreach ( array( $private_db['id'], $workspace_db['id'] ) as $blocked_db ) {
	mcp_denied( 'get-database', array( 'databaseId' => $blocked_db ), 403 );
	mcp_denied( 'query-view', array( 'databaseId' => $blocked_db ), 403 );
	mcp_denied( 'export-database', array( 'databaseId' => $blocked_db ), 403 );
}
mcp_denied( 'get-record', array( 'databaseId' => $private_db['id'], 'recordId' => $private_record['id'] ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $workspace_db['id'], 'recordId' => $workspace_record['id'] ), 403 );

// Sidebar tree and workspace search expose ONLY the explicitly shared page.
$guest_tree = mcp_call( 'get-tree' );
mcp_assert( array( $shared_id ) === array_column( $guest_tree['pages'], 'id' ), 'Sidebar tree shows only granted page for scoped guest' );

$guest_search = mcp_call( 'search-workspace', array( 'q' => '357' ) );
$search_page_ids = array_values( array_unique( array_column( $guest_search['results'], 'pageId' ) ) );
mcp_assert( array( $shared_id ) === $search_page_ids, 'Workspace search exposes only granted page and its comments' );
$search_json = wp_json_encode( $guest_search );
foreach ( array( 'SecretParentToken357', 'SecretChildToken357', 'SecretSiblingToken357', 'SecretRecord357', 'WorkspaceRecord357', 'UnsharedPublicToken357' ) as $secret ) {
	mcp_assert( false === strpos( $search_json, $secret ), "Search leaked unshared token $secret" );
}

// Member administration and user directory are closed to the guest.
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users' ) )->get_status(), 'Guest cannot enumerate workspace users' );
mcp_assert( 200 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status(), 'Guest can still read own /wp/v2/users/me profile' );

// -------------------------------------------------------------------------
// 5. Revoking the guest's grant invalidates access and blocks invite replay.
// -------------------------------------------------------------------------

wp_set_current_user( 1 );
$revoked_grant = mcp_call( 'revoke-page-grant', array( 'pageId' => $shared_id, 'grantId' => $guest_grant_id ) );
mcp_assert( true === $revoked_grant['revoked'], 'Owner revoked guest page grant directly' );

$inspected_after_grant_revoke = mcp_call( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $invite_id ) );
mcp_assert( false === $inspected_after_grant_revoke['invite']['hasActiveGrant'], 'Inspect reflects revoked grant state' );
mcp_assert( get_userdata( $guest_id ) instanceof WP_User, 'Revoking grant preserves guest WordPress account for #358' );

wp_set_current_user( $guest_id );
mcp_denied( 'get-document', array( 'pageId' => $shared_id ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ), 403 );
mcp_assert( empty( mcp_call( 'list-shared-pages' )['pages'] ), 'Revoked page removed from guest shared index' );

// -------------------------------------------------------------------------
// 6. Existing identity reuse preserves roles without elevation or guest lock.
// -------------------------------------------------------------------------

wp_set_current_user( 1 );
$existing_invite = mcp_call(
	'create-page-invite',
	array(
		'pageId' => $sibling_id,
		'email'  => 'reader@example.test',
		'level'  => 'edit',
	)
);
$existing_invite_id = $existing_invite['invite']['id'];
$existing_token     = $extract_token( $existing_invite['url'], 'wp_mem_invite' );

$inspect_existing = mcp_call( 'inspect-page-invite', array( 'pageId' => $sibling_id, 'inviteId' => $existing_invite_id ) );
mcp_assert( 'existing_account' === $inspect_existing['invite']['accountScope'], 'Pending invite for existing member reports existing_account' );

// Unauthenticated onboarding must refuse to create a duplicate account for an existing email.
wp_set_current_user( 0 );
$dup_attempt = wp_mem_guest_complete_onboarding( $existing_token, $sibling_id, 'Spoof Reader', 'SpoofPass357!' );
mcp_assert( is_wp_error( $dup_attempt ) && 'wp_mem_guest_account_exists' === $dup_attempt->get_error_code(), 'Existing email cannot create duplicate guest account' );

// Existing subscriber redeems safely: gets page-scoped edit without role elevation or guest-only lockout.
wp_set_current_user( 3 );
$reader_before_roles = array_values( wp_get_current_user()->roles );
$redeemed_reader     = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $existing_token ) );
mcp_assert( true === $redeemed_reader['redeemed'] && true === $redeemed_reader['access']['edit'], 'Existing reader redeemed page-scoped edit grant' );
mcp_assert( false === $redeemed_reader['access']['share'], 'Existing reader did not gain share authority' );
mcp_assert( $reader_before_roles === array_values( wp_get_current_user()->roles ) && ! current_user_can( 'edit_pages' ), 'Existing member role preserved without site-wide elevation' );
mcp_assert( ! wp_mem_guest_is_scoped_guest( 3 ), 'Existing workspace member is not converted into a scoped guest' );
mcp_assert( ! empty( mcp_call( 'list-databases' )['databases'] ), 'Existing workspace member keeps existing workspace database access' );

wp_set_current_user( 1 );
$inspect_member = mcp_call( 'inspect-page-invite', array( 'pageId' => $sibling_id, 'inviteId' => $existing_invite_id ) );
mcp_assert( 'member' === $inspect_member['invite']['accountScope'] && false === $inspect_member['invite']['isGuestAccount'], 'Accepted existing member reported as member' );

// -------------------------------------------------------------------------
// 7. Revoked and expired pending invitations fail closed.
// -------------------------------------------------------------------------

$rev_invite = mcp_call( 'create-page-invite', array( 'pageId' => $shared_id, 'email' => 'revoked-357@example.test', 'level' => 'view' ) );
$rev_id     = $rev_invite['invite']['id'];
$rev_token  = $extract_token( $rev_invite['url'], 'wp_mem_invite' );
mcp_call( 'revoke-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $rev_id ) );

$inspect_rev = mcp_call( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $rev_id ) );
mcp_assert( 'revoked' === $inspect_rev['invite']['status'], 'Inspect reports revoked invitation status' );

wp_set_current_user( 0 );
$rev_attempt = wp_mem_guest_complete_onboarding( $rev_token, $shared_id, 'Revoked Guest', 'RevokedPass357!' );
mcp_assert( is_wp_error( $rev_attempt ) && 'wp_mem_invite_revoked' === $rev_attempt->get_error_code(), 'Revoked invitation fails guest onboarding' );

wp_set_current_user( 1 );
$exp_invite = mcp_call( 'create-page-invite', array( 'pageId' => $shared_id, 'email' => 'expired-357@example.test', 'level' => 'view', 'expiresInDays' => 1 ) );
$exp_id     = $exp_invite['invite']['id'];
$exp_token  = $extract_token( $exp_invite['url'], 'wp_mem_invite' );

$stored_invites = get_post_meta( $shared_id, '_wp_mem_sharing_invites', true );
foreach ( $stored_invites as &$inv ) {
	if ( ( $inv['id'] ?? '' ) === $exp_id ) {
		$inv['expires_at'] = time() - 60;
	}
}
unset( $inv );
update_post_meta( $shared_id, '_wp_mem_sharing_invites', $stored_invites );

$inspect_exp = mcp_call( 'inspect-page-invite', array( 'pageId' => $shared_id, 'inviteId' => $exp_id ) );
mcp_assert( 'expired' === $inspect_exp['invite']['status'], 'Inspect reports expired invitation status' );

wp_set_current_user( 0 );
$exp_attempt = wp_mem_guest_complete_onboarding( $exp_token, $shared_id, 'Expired Guest', 'ExpiredPass357!' );
mcp_assert( is_wp_error( $exp_attempt ) && 'wp_mem_invite_expired' === $exp_attempt->get_error_code(), 'Expired invitation fails guest onboarding' );

wp_set_current_user( 1 );
mcp_feature( 357 );
