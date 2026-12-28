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
$guest_media_ok = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $shared_media_id ) );
mcp_assert( 200 === $guest_media_ok->get_status() && $shared_media_id === (int) ( $guest_media_ok->get_data()['id'] ?? 0 ), 'Guest can read authorized attachment metadata via /wp/v2/media/{id}' );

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
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $shared_media_id ) )->get_status(), 'Revoked guest loses /wp/v2/media/{id} access' );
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

// -------------------------------------------------------------------------
// 8. Database invitations: shared scoped object resolver for new guests and
//    existing accounts, strict isolation, wrong recipient, replay & revocation.
// -------------------------------------------------------------------------

wp_set_current_user( 1 );
$private_db_ws_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $private_db['id'],
		'title'      => 'Private DB Workspace Row 357',
		'visibility' => 'workspace',
		'content'    => 'PrivateDbWorkspaceBody357',
	)
)['record'];

// Comment level is rejected for database invitations.
mcp_denied( 'create-page-invite', array( 'pageId' => $private_db['id'], 'email' => 'bad-db-level@example.test', 'level' => 'comment' ), 400 );

// Invite a fresh external guest to the private database with edit access.
$db_guest_email   = 'db-outside-guest@example.test';
$db_mail_start    = count( $read_mail() );
$db_invite_res    = mcp_call(
	'create-page-invite',
	array(
		'pageId'        => $private_db['id'],
		'email'         => $db_guest_email,
		'level'         => 'edit',
		'expiresInDays' => 7,
	)
);
$db_invite_id    = (string) $db_invite_res['invite']['id'];
$db_invite_token = $extract_token( $db_invite_res['url'], 'wp_mem_invite' );

$db_mails = array_slice( $read_mail(), $db_mail_start );
mcp_assert( count( $db_mails ) >= 1 && $db_guest_email === end( $db_mails )['to'], 'Database invite email captured for fresh guest' );
mcp_assert( false === strpos( end( $db_mails )['message'], 'Private Tracker 357' ), 'Database invite email redacts private database title' );

$db_inspected_pending = mcp_call( 'inspect-page-invite', array( 'pageId' => $private_db['id'], 'inviteId' => $db_invite_id ) );
mcp_assert( 'wp_mem_db' === $db_inspected_pending['invite']['postType'], 'inspect-page-invite reports wp_mem_db postType' );
mcp_assert( 'pending' === $db_inspected_pending['invite']['status'] && 'new_guest' === $db_inspected_pending['invite']['accountScope'], 'Pending database invite reports new_guest scope' );

// Wrong signed-in account cannot inspect or redeem the database invitation.
wp_set_current_user( 2 );
mcp_denied( 'inspect-page-invite', array( 'pageId' => $private_db['id'], 'inviteId' => $db_invite_id ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $db_invite_token, 'pageId' => $private_db['id'] ), 403 );
wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $db_invite_token ), 403 );

// Fresh database guest completes onboarding -> least-privilege guest scoped ONLY to $private_db.
wp_set_current_user( 0 );
$db_onboarded = wp_mem_guest_complete_onboarding( $db_invite_token, $private_db['id'], 'DB Reviewer', 'DbGuestPass357!' );
mcp_assert( is_array( $db_onboarded ) && ! empty( $db_onboarded['created'] ) && 'wp_mem_db' === $db_onboarded['postType'], 'Fresh database guest onboarding succeeded with wp_mem_db postType' );
$db_guest_id = (int) $db_onboarded['userId'];
mcp_assert( wp_mem_guest_is_scoped_guest( $db_guest_id ), 'Onboarded database guest carries distinct guest marker' );

// Replay rejected for anonymous and other users.
$db_replay = wp_mem_guest_complete_onboarding( $db_invite_token, $private_db['id'], 'Replay', 'ReplayPass357!' );
mcp_assert( is_wp_error( $db_replay ) && 'wp_mem_invite_used' === $db_replay->get_error_code(), 'Replayed database invite rejected' );

wp_set_current_user( 1 );
$db_inspected_acc = mcp_call( 'inspect-page-invite', array( 'pageId' => $private_db['id'], 'inviteId' => $db_invite_id ) );
mcp_assert( 'accepted' === $db_inspected_acc['invite']['status'] && 'guest' === $db_inspected_acc['invite']['accountScope'] && true === $db_inspected_acc['invite']['isGuestAccount'], 'Accepted database invite identifies scoped guest account' );

// Act as the database guest via Abilities REST & MCP.
wp_set_current_user( $db_guest_id );
$db_guest_list = mcp_call( 'list-databases' );
mcp_assert( array( (int) $private_db['id'] ) === array_column( $db_guest_list['databases'], 'id' ), 'Database guest sees ONLY the invited database' );
mcp_assert( empty( mcp_call( 'get-tree' )['pages'] ), 'Database guest sees zero unshared pages in tree' );
mcp_denied( 'get-database', array( 'databaseId' => $workspace_db['id'] ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $public_id ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $private_db['id'], 'recordId' => $private_record['id'] ), 403 );

$db_guest_view = mcp_call( 'get-database', array( 'databaseId' => $private_db['id'] ) );
mcp_assert( array( (int) $private_db_ws_rec['id'] ) === array_column( $db_guest_view['records'], 'id' ), 'Database guest sees workspace record but not private record' );
mcp_assert( array( $db_guest_id ) === array_column( $db_guest_view['people'], 'id' ), 'Database guest people list does not expose workspace member directory' );

// Database guest with edit access can create, reopen and edit own draft record, never manage sharing.
$guest_draft = mcp_call( 'create-record', array( 'databaseId' => $private_db['id'], 'title' => 'Guest DB Draft 357', 'content' => 'GuestDbDraftBody357' ) )['record'];
mcp_assert( 'draft' === $guest_draft['postStatus'] && true === $guest_draft['canEdit'], 'Database guest draft is created and editable' );
$guest_reopen = mcp_call( 'get-record', array( 'databaseId' => $private_db['id'], 'recordId' => $guest_draft['id'] ) );
mcp_assert( 'Guest DB Draft 357' === $guest_reopen['record']['title'], 'Database guest can reopen own draft record' );
mcp_denied( 'grant-page-access', array( 'pageId' => $private_db['id'], 'userId' => 2, 'level' => 'view' ), 403 );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users' ) )->get_status(), 'Database guest cannot enumerate site users' );

// Revoking the database invite removes database and draft record access and blocks replay.
wp_set_current_user( 1 );
mcp_call( 'revoke-page-invite', array( 'pageId' => $private_db['id'], 'inviteId' => $db_invite_id ) );
wp_set_current_user( $db_guest_id );
mcp_assert( empty( mcp_call( 'list-databases' )['databases'] ), 'Revoked database guest sees zero databases' );
mcp_denied( 'get-database', array( 'databaseId' => $private_db['id'] ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $private_db['id'], 'recordId' => $guest_draft['id'] ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $db_invite_token ), 403 );

// Existing workspace member (reader, user 3) invited to private database redeems safely without becoming a guest.
wp_set_current_user( 1 );
$member_db_inv   = mcp_call( 'create-page-invite', array( 'pageId' => $private_db['id'], 'email' => 'reader@example.test', 'level' => 'view' ) );
$member_db_id    = (string) $member_db_inv['invite']['id'];
$member_db_token = $extract_token( $member_db_inv['url'], 'wp_mem_invite' );

wp_set_current_user( 0 );
$member_dup = wp_mem_guest_complete_onboarding( $member_db_token, $private_db['id'], 'Dup Reader', 'DupPass357!' );
mcp_assert( is_wp_error( $member_dup ) && 'wp_mem_guest_account_exists' === $member_dup->get_error_code(), 'Existing email cannot create duplicate account on database invite' );

wp_set_current_user( 3 );
$member_db_redeem = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $member_db_token ) );
mcp_assert( true === $member_db_redeem['redeemed'] && (int) $private_db['id'] === (int) $member_db_redeem['pageId'] && 'wp_mem_db' === $member_db_redeem['postType'], 'Existing member redeems database invite via token alone' );
mcp_assert( true === $member_db_redeem['access']['read'] && false === $member_db_redeem['access']['edit'], 'View database invite grants read-only access' );
mcp_assert( ! wp_mem_guest_is_scoped_guest( 3 ), 'Existing member remains a regular WordPress member' );
$reader_db_view = mcp_call( 'query-view', array( 'databaseId' => $private_db['id'] ) );
mcp_assert( array( (int) $private_db_ws_rec['id'] ) === array_column( $reader_db_view['records'], 'id' ), 'Existing member sees workspace row in invited database' );
mcp_denied( 'get-record', array( 'databaseId' => $private_db['id'], 'recordId' => $private_record['id'] ), 403 );

wp_set_current_user( 1 );
$member_db_insp = mcp_call( 'inspect-page-invite', array( 'pageId' => $private_db['id'], 'inviteId' => $member_db_id ) );
mcp_assert( 'member' === $member_db_insp['invite']['accountScope'] && false === $member_db_insp['invite']['isGuestAccount'], 'Database invite accepted by existing account reports member scope' );

// Links and invitations must return the same route information to the workspace.
$db_link = mcp_call( 'create-share-link', array( 'pageId' => $private_db['id'], 'level' => 'view' ) );
wp_set_current_user( 3 );
$via_link = mcp_call(
	'redeem-share-token',
	array(
		'pageId' => $private_db['id'],
		'type'   => 'link',
		'token'  => $extract_token( $db_link['url'], 'wp_mem_share' ),
	)
);
mcp_assert( 'wp_mem_db' === ( $via_link['postType'] ?? '' ), 'A database link should open the same database route as an invitation.' );
wp_set_current_user( 1 );
mcp_call( 'revoke-share-link', array( 'pageId' => $private_db['id'], 'linkId' => $db_link['link']['id'] ) );

// Trashed database invalidates pending invitation cleanly.
$trash_db     = mcp_call( 'create-database', array( 'title' => 'Trashed DB 357', 'visibility' => 'private' ) )['database'];
$trash_db_inv = mcp_call( 'create-page-invite', array( 'pageId' => $trash_db['id'], 'email' => 'trash-db-guest@example.test', 'level' => 'view' ) );
$trash_db_tok = $extract_token( $trash_db_inv['url'], 'wp_mem_invite' );
wp_trash_post( $trash_db['id'] );
wp_set_current_user( 0 );
$trash_db_attempt = wp_mem_guest_complete_onboarding( $trash_db_tok, $trash_db['id'], 'Trash Guest', 'TrashPass357!' );
mcp_assert( is_wp_error( $trash_db_attempt ) && 'wp_mem_invite_invalid' === $trash_db_attempt->get_error_code(), 'Trashed database invitation fails closed' );

// -------------------------------------------------------------------------
// 9. #547: Extra capabilities on a guest-marked account must not drop
//    scoped-guest isolation or open ungranted Internal pages.
// -------------------------------------------------------------------------

wp_set_current_user( 1 );
$internal_547_id = $make_page(
	'Internal Staff Handbook 547',
	$block( 'InternalSecretToken547' ),
	'private',
	array(
		'meta_input' => array(
			'_wp_mem_audience' => 'internal',
		),
	)
);
mcp_assert( wp_mem_is_internal_document( get_post( $internal_547_id ) ), '#547 fixture page must be Internal' );

// Ordinary site subscriber (user 3) can read the Internal page.
wp_set_current_user( 3 );
$sub_internal_doc = mcp_call( 'get-document', array( 'pageId' => $internal_547_id ) );
mcp_assert( 'Internal Staff Handbook 547' === $sub_internal_doc['title'], '#547 ordinary subscriber can read Internal page' );

// Invite a fresh guest to $shared_id (view) and complete onboarding.
wp_set_current_user( 1 );
$cap_guest_email  = 'cap-guest-547@example.test';
$cap_guest_invite = mcp_call(
	'create-page-invite',
	array(
		'pageId' => $shared_id,
		'email'  => $cap_guest_email,
		'level'  => 'view',
	)
);
$cap_guest_token = $extract_token( $cap_guest_invite['url'], 'wp_mem_invite' );

wp_set_current_user( 0 );
$cap_guest_onboard = wp_mem_guest_complete_onboarding( $cap_guest_token, $shared_id, 'Upload Guest 547', 'CapGuestPass547!' );
mcp_assert( is_array( $cap_guest_onboard ) && ! empty( $cap_guest_onboard['created'] ), '#547 onboarded fresh guest' );
$cap_guest_id = (int) $cap_guest_onboard['userId'];
mcp_assert( wp_mem_guest_is_scoped_guest( $cap_guest_id ), '#547 fresh guest starts scoped' );

// Add upload_files directly while leaving the guest marker in place.
$cap_guest_user = new WP_User( $cap_guest_id );
$cap_guest_user->add_cap( 'upload_files' );
clean_user_cache( $cap_guest_id );

mcp_assert( user_can( $cap_guest_id, 'upload_files' ), '#547 guest holds upload_files capability' );
mcp_assert( wp_mem_guest_is_scoped_guest( $cap_guest_id ), '#547 guest with upload_files remains a scoped guest' );

wp_set_current_user( $cap_guest_id );
mcp_denied( 'get-document', array( 'pageId' => $internal_547_id ), 403 );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $internal_547_id ) )->get_status(), '#547 guest with upload_files cannot read ungranted Internal page via /wp/v2/pages' );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users' ) )->get_status(), '#547 guest with upload_files still cannot enumerate /wp/v2/users' );
mcp_assert( ! in_array( $internal_547_id, array_column( mcp_call( 'get-tree' )['pages'], 'id' ), true ), '#547 ungranted Internal page stays absent from guest tree' );
$guest_internal_search = mcp_call( 'search-workspace', array( 'q' => 'InternalSecretToken547' ) );
mcp_assert( 0 === (int) ( $guest_internal_search['total'] ?? -1 ) && empty( $guest_internal_search['results'] ), '#547 ungranted Internal page returns zero search hits for guest' );
mcp_assert( false === strpos( wp_json_encode( $guest_internal_search ), 'Internal Staff Handbook 547' ), '#547 ungranted Internal page title stays absent from guest search' );
mcp_assert( 'External Review Brief 357' === mcp_call( 'get-document', array( 'pageId' => $shared_id ) )['title'], '#547 guest retains explicit granted page access' );

// An explicit grant on the Internal page works, and revoking it re-blocks access immediately.
wp_set_current_user( 1 );
$int_grant_res = mcp_call( 'grant-page-access', array( 'pageId' => $internal_547_id, 'userId' => $cap_guest_id, 'level' => 'view' ) );
$int_grant_id  = '';
foreach ( $int_grant_res['grants'] as $g ) {
	if ( (int) ( $g['userId'] ?? 0 ) === $cap_guest_id ) {
		$int_grant_id = (string) $g['id'];
	}
}
mcp_assert( '' !== $int_grant_id, '#547 explicit Internal grant recorded' );
wp_set_current_user( $cap_guest_id );
mcp_assert( 'Internal Staff Handbook 547' === mcp_call( 'get-document', array( 'pageId' => $internal_547_id ) )['title'], '#547 guest can read explicitly granted Internal page' );
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', array( 'pageId' => $internal_547_id, 'grantId' => $int_grant_id ) );
wp_set_current_user( $cap_guest_id );
mcp_denied( 'get-document', array( 'pageId' => $internal_547_id ), 403 );

// Explicitly promoting a guest to a member role (editor) lifts scoped-guest isolation.
wp_set_current_user( 1 );
$promo_guest_email  = 'promo-guest-547@example.test';
$promo_guest_invite = mcp_call( 'create-page-invite', array( 'pageId' => $shared_id, 'email' => $promo_guest_email, 'level' => 'view' ) );
$promo_guest_token  = $extract_token( $promo_guest_invite['url'], 'wp_mem_invite' );
wp_set_current_user( 0 );
$promo_guest_id = (int) wp_mem_guest_complete_onboarding( $promo_guest_token, $shared_id, 'Promoted Guest 547', 'PromoPass547!' )['userId'];
mcp_assert( wp_mem_guest_is_scoped_guest( $promo_guest_id ), '#547 guest starts scoped before role promotion' );
wp_set_current_user( 1 );
( new WP_User( $promo_guest_id ) )->set_role( 'editor' );
clean_user_cache( $promo_guest_id );
mcp_assert( ! wp_mem_guest_is_scoped_guest( $promo_guest_id ), '#547 explicit role promotion to editor lifts scoped-guest isolation' );
wp_set_current_user( $promo_guest_id );
mcp_assert( 'Internal Staff Handbook 547' === mcp_call( 'get-document', array( 'pageId' => $internal_547_id ) )['title'], '#547 promoted editor can read Internal page' );

// -------------------------------------------------------------------------
// 10. #554: Scoped guests cannot enumerate site users through mention APIs
//     or MCP suggest-mentions (view-only, database, comment, edit, Internal).
// -------------------------------------------------------------------------

// 10a. View-only guest on granted page ($shared_id) and granted database ($private_db) is denied all mention discovery.
wp_set_current_user( 1 );
$view_db_grant = mcp_call( 'grant-page-access', array( 'pageId' => $private_db['id'], 'userId' => $cap_guest_id, 'level' => 'view' ) );
wp_set_current_user( $cap_guest_id );

foreach ( array( $shared_id, (int) $private_db['id'] ) as $target_id ) {
	$req_sm = new WP_REST_Request( 'GET', '/wp-mem/v1/sharing/mentions' );
	$req_sm->set_param( 'page_id', $target_id );
	mcp_assert( 403 === rest_do_request( $req_sm )->get_status(), "#554 view-only guest denied /sharing/mentions on object {$target_id}" );

	$req_ms = new WP_REST_Request( 'GET', '/wp-mem/v1/mentions/suggest' );
	$req_ms->set_param( 'page_id', $target_id );
	$req_ms->set_param( 'scope', 'comment' );
	mcp_assert( 403 === rest_do_request( $req_ms )->get_status(), "#554 view-only guest denied /mentions/suggest on object {$target_id}" );

	mcp_denied( 'suggest-mentions', array( 'pageId' => $target_id, 'query' => '' ), 403 );
}
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/mentions/suggest' ) )->get_status(), '#554 view-only guest denied global /mentions/suggest' );
mcp_denied( 'suggest-mentions', array( 'query' => '' ), 403 );

// Even an edit-level guest on a database cannot use mention discovery on a database ID.
wp_set_current_user( 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $private_db['id'], 'userId' => $cap_guest_id, 'level' => 'edit' ) );
wp_set_current_user( $cap_guest_id );
$req_db_sm = new WP_REST_Request( 'GET', '/wp-mem/v1/sharing/mentions' );
$req_db_sm->set_param( 'page_id', (int) $private_db['id'] );
$req_db_sm->set_param( 'scope', 'body' );
mcp_assert( 403 === rest_do_request( $req_db_sm )->get_status(), '#554 edit-level database guest denied /sharing/mentions on database' );
mcp_denied( 'suggest-mentions', array( 'pageId' => (int) $private_db['id'], 'scope' => 'body', 'query' => '' ), 403 );

// 10b. Comment-level guest on an Internal page (where ordinary site members also have read) sees ONLY self in people[].
wp_set_current_user( 1 );
$mention_guest_email  = 'mention-guest-554@example.test';
$mention_guest_invite = mcp_call(
	'create-page-invite',
	array(
		'pageId' => $internal_547_id,
		'email'  => $mention_guest_email,
		'level'  => 'comment',
	)
);
$mention_guest_token = $extract_token( $mention_guest_invite['url'], 'wp_mem_invite' );

wp_set_current_user( 0 );
$mention_guest_id = (int) wp_mem_guest_complete_onboarding( $mention_guest_token, $internal_547_id, 'Guest Commenter 554', 'MentionPass554!' )['userId'];
mcp_assert( wp_mem_guest_is_scoped_guest( $mention_guest_id ), '#554 comment guest is scoped' );

// Even if edit_posts is added directly while guest marker stays set (#547 + #554), global stays 403 and page-scoped stays self-only.
( new WP_User( $mention_guest_id ) )->add_cap( 'edit_posts' );
clean_user_cache( $mention_guest_id );
mcp_assert( wp_mem_guest_is_scoped_guest( $mention_guest_id ), '#554+#547 guest with edit_posts stays scoped' );

wp_set_current_user( $mention_guest_id );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/mentions/suggest' ) )->get_status(), '#554+#547 scoped guest with edit_posts still denied global /mentions/suggest' );
mcp_denied( 'suggest-mentions', array( 'query' => '' ), 403 );
mcp_denied( 'suggest-mentions', array( 'pageId' => $internal_547_id, 'scope' => 'note', 'query' => '' ), 403 );
mcp_denied( 'suggest-mentions', array( 'pageId' => $internal_547_id, 'scope' => 'body', 'query' => '' ), 403 );

$guest_sm_req = new WP_REST_Request( 'GET', '/wp-mem/v1/sharing/mentions' );
$guest_sm_req->set_param( 'page_id', $internal_547_id );
$guest_sm_req->set_param( 'scope', 'comment' );
$guest_sm_req->set_param( 'q', '' );
$guest_sm_res = rest_do_request( $guest_sm_req );
mcp_assert( 200 === $guest_sm_res->get_status(), '#554 comment guest can fetch /sharing/mentions on granted Internal page' );
$guest_sm_data = $guest_sm_res->get_data();
mcp_assert(
	array( $mention_guest_id ) === array_column( $guest_sm_data['people'] ?? array(), 'id' ),
	'#554 /sharing/mentions returns ONLY self for scoped guest on Internal page'
);
mcp_assert(
	array( $internal_547_id ) === array_column( $guest_sm_data['pages'] ?? array(), 'id' ),
	'#554 /sharing/mentions pages[] contains only granted page'
);

$guest_sm_other = new WP_REST_Request( 'GET', '/wp-mem/v1/sharing/mentions' );
$guest_sm_other->set_param( 'page_id', $internal_547_id );
$guest_sm_other->set_param( 'scope', 'comment' );
$guest_sm_other->set_param( 'q', 'editor' );
$guest_sm_other_res = rest_do_request( $guest_sm_other );
mcp_assert( 200 === $guest_sm_other_res->get_status() && empty( $guest_sm_other_res->get_data()['people'] ), '#554 searching for another member returns empty people[] for guest' );

$guest_ms_req = new WP_REST_Request( 'GET', '/wp-mem/v1/mentions/suggest' );
$guest_ms_req->set_param( 'page_id', $internal_547_id );
$guest_ms_req->set_param( 'scope', 'comment' );
$guest_ms_req->set_param( 'q', '' );
$guest_ms_res = rest_do_request( $guest_ms_req );
mcp_assert( 200 === $guest_ms_res->get_status(), '#554 comment guest can fetch /mentions/suggest on granted Internal page' );
$guest_ms_people = array_values( array_filter( $guest_ms_res->get_data()['suggestions'] ?? array(), static fn( $s ) => 'person' === ( $s['kind'] ?? '' ) ) );
mcp_assert( array( $mention_guest_id ) === array_column( $guest_ms_people, 'id' ), '#554 /mentions/suggest returns ONLY self in person suggestions for scoped guest' );

$guest_mcp_sugg = mcp_call( 'suggest-mentions', array( 'pageId' => $internal_547_id, 'scope' => 'comment', 'query' => '' ) );
mcp_assert( array( $mention_guest_id ) === array_column( $guest_mcp_sugg['people'] ?? array(), 'id' ), '#554 MCP suggest-mentions returns ONLY self for scoped guest on Internal page' );
$guest_mcp_editor = mcp_call( 'suggest-mentions', array( 'pageId' => $internal_547_id, 'scope' => 'comment', 'query' => 'editor' ) );
mcp_assert( empty( $guest_mcp_editor['people'] ), '#554 MCP suggest-mentions hides other members when guest queries by name' );

// 10c. Ordinary site member (reader, user 3) still discovers eligible collaborators on the Internal page.
wp_set_current_user( 3 );
$member_mcp_sugg = mcp_call( 'suggest-mentions', array( 'pageId' => $internal_547_id, 'scope' => 'comment', 'query' => 'editor' ) );
mcp_assert( in_array( 2, array_column( $member_mcp_sugg['people'] ?? array(), 'id' ), true ), '#554 ordinary member still discovers eligible collaborators on Internal page' );

wp_set_current_user( 1 );
mcp_feature( 357 );
