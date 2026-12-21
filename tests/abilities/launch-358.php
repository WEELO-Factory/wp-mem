<?php
/**
 * Integration tests for #358 — Review and revoke guest access across the workspace
 * through both WordPress Abilities REST and the MCP adapter.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$make_page = static function ( string $title, string $content, int $author = 1, string $status = 'private' ): int {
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

// 1. Verify discovery metadata and schema for the #358 abilities.
wp_set_current_user( 1 );
foreach ( array( 'list-guest-access', 'revoke-guest-item', 'revoke-guest-access' ) as $slug ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	mcp_assert( null !== $ability, "Missing wp-mem/$slug ability" );
	mcp_assert( in_array( 358, (array) $ability->get_meta_item( 'wp_mem_features' ), true ), "Ability $slug must map to #358" );
}

// Create disposable test users inside this isolated SQLite site:
// - page_writer owns Page D only (cannot manage Admin's Pages A/B/C)
// - guest2 is an unrelated collaborator on Page A
$writer_id = wp_insert_user(
	array(
		'user_login'   => 'writer358',
		'user_email'   => 'writer358@example.test',
		'user_pass'    => wp_generate_password( 20 ),
		'display_name' => 'Writer Owner',
		'role'         => 'page_writer',
	)
);
mcp_assert( is_int( $writer_id ) && $writer_id > 0, 'Created page_writer fixture user' );

$guest2_id = wp_insert_user(
	array(
		'user_login'   => 'guest2_358',
		'user_email'   => 'guest2@example.test',
		'user_pass'    => wp_generate_password( 20 ),
		'display_name' => 'Unrelated Guest',
		'role'         => 'subscriber',
	)
);
mcp_assert( is_int( $guest2_id ) && $guest2_id > 0, 'Created second guest fixture user' );

// Admin creates pages A, B, C, and a Trashed page.
wp_set_current_user( 1 );
$page_a       = $make_page( 'Client Proposal 358', $block( 'Proposal body.' ), 1 );
$page_b       = $make_page( 'Project Timeline 358', $block( 'Timeline body.' ), 1 );
$page_c       = $make_page( 'Pending Brief 358', $block( 'Pending brief body.' ), 1 );
$trashed_page = $make_page( 'Trashed Secret 358', $block( 'Trashed body.' ), 1 );

// Writer creates their own private page D.
wp_set_current_user( $writer_id );
$page_d = $make_page( 'Writer Own Draft 358', $block( 'Writer body.' ), $writer_id );

// Admin invites reader@example.test (user 3) to A (view), B (edit), C (comment), and expired invite on A.
wp_set_current_user( 1 );
$inv_a       = mcp_call( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'reader@example.test', 'level' => 'view' ) );
$inv_b       = mcp_call( 'create-page-invite', array( 'pageId' => $page_b, 'email' => 'reader@example.test', 'level' => 'edit' ) );
$inv_c       = mcp_call( 'create-page-invite', array( 'pageId' => $page_c, 'email' => 'reader@example.test', 'level' => 'comment' ) );
$inv_expired = mcp_call( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'lapsed@example.test', 'level' => 'view', 'expiresInDays' => 1 ) );
$tok_a       = $extract_token( $inv_a['url'], 'wp_mem_invite' );
$tok_b       = $extract_token( $inv_b['url'], 'wp_mem_invite' );
$tok_c       = $extract_token( $inv_c['url'], 'wp_mem_invite' );

// Backdate lapsed@example.test invite to test ended/expired inventory state.
$raw_a_invites = get_post_meta( $page_a, '_wp_mem_sharing_invites', true );
foreach ( $raw_a_invites as &$ri ) {
	if ( ( $ri['id'] ?? '' ) === $inv_expired['invite']['id'] ) {
		$ri['expires_at'] = time() - 120;
	}
}
unset( $ri );
update_post_meta( $page_a, '_wp_mem_sharing_invites', $raw_a_invites );

// Grant unrelated guest2 access to Page A, plus reader direct access on Trashed page before trashing it.
mcp_call( 'grant-page-access', array( 'pageId' => $page_a, 'userId' => $guest2_id, 'level' => 'view' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $trashed_page, 'userId' => 3, 'level' => 'view' ) );
wp_trash_post( $trashed_page );

// Writer grants reader access on Page D.
wp_set_current_user( $writer_id );
mcp_call( 'grant-page-access', array( 'pageId' => $page_d, 'userId' => 3, 'level' => 'comment' ) );

// Reader (user 3) redeems Page A and Page B (leaving Page C pending).
wp_set_current_user( 3 );
mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $tok_a ) );
mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $tok_b ) );

// Admin ALSO adds an independent direct grant for reader on Page B (mixed sources: invite + direct).
wp_set_current_user( 1 );
$page_b_grants = get_post_meta( $page_b, '_wp_mem_sharing_grants', true );
$page_b_grants[] = array(
	'id'         => 'grt_direct_indep_358',
	'page_id'    => $page_b,
	'user_id'    => 3,
	'email'      => 'reader@example.test',
	'level'      => 'comment',
	'source'     => 'direct',
	'invite_id'  => '',
	'link_id'    => '',
	'granted_by' => 1,
	'granted_at' => time(),
	'expires_at' => 0,
	'revoked_at' => 0,
);
update_post_meta( $page_b, '_wp_mem_sharing_grants', $page_b_grants );

// =========================================================================
// Negative & authorization boundary checks (anonymous, subscriber, restricted owner)
// =========================================================================

// Anonymous caller denied (401).
wp_set_current_user( 0 );
mcp_denied( 'list-guest-access', array(), 401 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_a, 'recordKind' => 'invite', 'recordId' => $inv_c['invite']['id'] ), 401 );
mcp_denied( 'revoke-guest-access', array( 'email' => 'reader@example.test' ), 401 );

// Subscriber (reader, even with edit grant on Page B) cannot list or revoke guest access (403 on REST & MCP).
wp_set_current_user( 3 );
mcp_denied( 'list-guest-access', array(), 403 );
mcp_denied( 'list-guest-access', array( 'pageId' => $page_b ), 403 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_b, 'recordKind' => 'grant', 'recordId' => 'grt_direct_indep_358' ), 403 );
mcp_denied( 'revoke-guest-access', array( 'email' => 'reader@example.test' ), 403 );

// Being able to edit another person's page is not permission to manage its guests.
wp_set_current_user( 2 );
mcp_assert( current_user_can( 'edit_post', $page_c ), 'Editor fixture must have normal content rights' );
if ( wp_has_ability( 'wp-mem/set-resharing-policy' ) ) {
	wp_set_current_user( 1 );
	mcp_call( 'set-resharing-policy', array( 'pageId' => $page_c, 'mode' => 'editors', 'editorMaxLevel' => 'view' ) );
	wp_set_current_user( 2 );
	mcp_assert( wp_mem_sharing_can( $page_c, 'share' ), 'Limited resharing enabled for the editor' );
}
mcp_denied( 'list-guest-access', array( 'pageId' => $page_c ), 403 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_c, 'recordKind' => 'invite', 'recordId' => $inv_c['invite']['id'] ), 403 );
mcp_assert( empty( mcp_call( 'list-guest-access' )['items'] ), 'Cross-page inventory must omit other owners’ guests' );
mcp_assert( empty( mcp_call( 'revoke-guest-access', array( 'email' => 'reader@example.test' ) )['revokedPages'] ), 'Bulk revocation must also respect ownership' );

// Restricted owner (page_writer) sees ONLY Page D, is denied on Admin's Page A, and bulk revoke touches ONLY Page D.
wp_set_current_user( $writer_id );
$writer_inventory = mcp_call( 'list-guest-access' );
$writer_page_ids  = array_values( array_unique( array_column( $writer_inventory['items'], 'pageId' ) ) );
mcp_assert( array( $page_d ) === $writer_page_ids, 'Restricted owner only sees guests on pages they own' );
mcp_assert( false === strpos( wp_json_encode( $writer_inventory ), 'Client Proposal 358' ), 'Admin page title redacted from restricted owner' );
mcp_assert( false === strpos( wp_json_encode( $writer_inventory ), 'Trashed Secret 358' ), 'Trashed page redacted from restricted owner' );
mcp_denied( 'list-guest-access', array( 'pageId' => $page_a ), 403 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_a, 'recordKind' => 'invite', 'recordId' => $inv_c['invite']['id'] ), 403 );

$writer_bulk = mcp_call( 'revoke-guest-access', array( 'email' => 'reader@example.test' ) );
mcp_assert( true === $writer_bulk['complete'] && array( $page_d ) === $writer_bulk['revokedPages'], 'Restricted owner bulk revoke only affects Page D' );

// Confirm reader still has Page A and Page B after writer's scoped bulk revoke, while Page D is gone.
wp_set_current_user( 3 );
$reader_shared_after_writer = array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' );
mcp_assert( in_array( $page_a, $reader_shared_after_writer, true ) && in_array( $page_b, $reader_shared_after_writer, true ), 'Admin pages unaffected by restricted owner bulk revoke' );
mcp_assert( ! in_array( $page_d, $reader_shared_after_writer, true ), 'Writer page revoked from reader shared list' );

// =========================================================================
// Authorized owner (Admin) inventory, pagination, secret redaction & revocations
// =========================================================================

wp_set_current_user( 1 );
$full_inventory = mcp_call( 'list-guest-access' );
$encoded_inv    = wp_json_encode( $full_inventory );
mcp_assert( false === strpos( $encoded_inv, $tok_a ) && false === strpos( $encoded_inv, $tok_b ) && false === strpos( $encoded_inv, $tok_c ), 'Inventory never exposes raw invitation tokens' );
mcp_assert( false === strpos( $encoded_inv, 'token_hash' ), 'Inventory never exposes token_hash' );
mcp_assert( false === strpos( $encoded_inv, 'Trashed Secret 358' ), 'Trashed pages excluded from active inventory' );

mcp_assert( $full_inventory['counts']['active'] >= 4, 'Inventory includes active grants across pages' );
mcp_assert( $full_inventory['counts']['pending'] >= 1, 'Inventory includes pending invite on Page C' );
mcp_assert( $full_inventory['counts']['ended'] >= 2, 'Inventory includes expired invite and writer-revoked grant' );

// Verify pagination on list-guest-access.
$paged_1 = mcp_call( 'list-guest-access', array( 'perPage' => 2, 'page' => 1 ) );
$paged_2 = mcp_call( 'list-guest-access', array( 'perPage' => 2, 'page' => 2 ) );
mcp_assert( 2 === count( $paged_1['items'] ) && true === $paged_1['pagination']['hasMore'], 'First inventory page respects perPage' );
mcp_assert( count( $paged_2['items'] ) >= 1 && $paged_1['items'][0]['entryId'] !== $paged_2['items'][0]['entryId'], 'Second inventory page advances items' );

// Validation errors on invalid inputs.
mcp_denied( 'revoke-guest-access', array(), 400 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_a, 'recordKind' => 'grant', 'recordId' => '../bad' ), 400 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_a, 'recordKind' => 'grant', 'recordId' => 'grt_nonexistent' ), 404 );

// Locate reader's invite-sourced grants on Page A and Page B.
$reader_items = mcp_call( 'list-guest-access', array( 'guest' => 'reader@example.test', 'state' => 'open' ) )['items'];
$grant_a      = null;
$grant_b_inv  = null;
foreach ( $reader_items as $item ) {
	if ( 'grant' === $item['recordKind'] && $page_a === $item['pageId'] ) {
		$grant_a = $item['recordId'];
	}
	if ( 'grant' === $item['recordKind'] && $page_b === $item['pageId'] && 'invite' === $item['source'] ) {
		$grant_b_inv = $item['recordId'];
	}
}
mcp_assert( is_string( $grant_a ) && is_string( $grant_b_inv ), 'Found active invite grants for reader on Page A and Page B' );

// A storage failure must leave the grant in the inventory and allow a safe retry.
$fail_guest_write = static function ( $result, $id, $key ) use ( $page_b ) {
	return $page_b === $id && '_wp_mem_sharing_grants' === $key ? false : $result;
};
add_filter( 'update_post_metadata', $fail_guest_write, 10, 3 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_b, 'recordKind' => 'grant', 'recordId' => $grant_b_inv ), 409 );
remove_filter( 'update_post_metadata', $fail_guest_write, 10 );
$remaining = mcp_call( 'list-guest-access', array( 'pageId' => $page_b, 'state' => 'open' ) );
mcp_assert( in_array( $grant_b_inv, array_column( $remaining['items'], 'recordId' ), true ), 'Failed revocation remains visible for retry' );

// 1. Revoke reader's invite grant on Page B: independent direct grant grt_direct_indep_358 MUST be retained!
$revoke_b_inv = mcp_call( 'revoke-guest-item', array( 'pageId' => $page_b, 'recordKind' => 'grant', 'recordId' => $grant_b_inv ) );
mcp_assert( true === $revoke_b_inv['revoked'] && true === $revoke_b_inv['retainedPageAccess'] && true === $revoke_b_inv['accountPreserved'], 'Single grant revoke preserves independent grant on same page' );

// Stale retry on same grant is idempotent.
$retry_b_inv = mcp_call( 'revoke-guest-item', array( 'pageId' => $page_b, 'recordKind' => 'grant', 'recordId' => $grant_b_inv ) );
mcp_assert( false === $retry_b_inv['revoked'] && true === $retry_b_inv['alreadyEnded'], 'Stale single revoke reports alreadyEnded idempotently' );

// 2. Revoke reader's sole grant on Page A: removes Page A from reader while preserving Page B and unrelated guest2.
$revoke_a = mcp_call( 'revoke-guest-item', array( 'pageId' => $page_a, 'recordKind' => 'grant', 'recordId' => $grant_a ) );
mcp_assert( true === $revoke_a['revoked'] && false === $revoke_a['retainedPageAccess'], 'Revoking sole grant clears Page A access' );

// 3. Cancel reader's pending invite on Page C.
$cancel_c = mcp_call( 'revoke-guest-item', array( 'pageId' => $page_c, 'recordKind' => 'invite', 'recordId' => $inv_c['invite']['id'] ) );
mcp_assert( true === $cancel_c['revoked'] && 'ended' === $cancel_c['state'] && 'revoked' === $cancel_c['stateReason'], 'Pending invite cancelled' );

// Verify reader lost Page A, cannot redeem cancelled Page C invite or old Page A invite, and still has Page B.
wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $page_a ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $tok_c ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $tok_a ), 403 );
$shared_mid = array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' );
mcp_assert( ! in_array( $page_a, $shared_mid, true ) && in_array( $page_b, $shared_mid, true ), 'Page A removed from shared index while Page B remains usable' );

// Verify unrelated guest2 still has Page A.
wp_set_current_user( $guest2_id );
$guest2_shared = array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' );
mcp_assert( in_array( $page_a, $guest2_shared, true ), 'Unrelated guest retains access to Page A' );

// 4. Bulk remove all remaining access for reader (direct grant on Page B + new pending invite on Page A).
wp_set_current_user( 1 );
$new_inv_a = mcp_call( 'create-page-invite', array( 'pageId' => $page_a, 'email' => 'reader@example.test', 'level' => 'view' ) );
$new_tok_a = $extract_token( $new_inv_a['url'], 'wp_mem_invite' );

$bulk_res = mcp_call( 'revoke-guest-access', array( 'guestKey' => 'user:3' ) );
mcp_assert( true === $bulk_res['complete'] && false === $bulk_res['partial'] && true === $bulk_res['accountPreserved'], 'Bulk revoke completed cleanly' );
mcp_assert( 1 === $bulk_res['revokedGrants'] && 1 === $bulk_res['revokedInvites'] && 2 === $bulk_res['revokedCount'], 'Bulk revoke removed remaining grant and pending invite' );

// Stale retry on bulk revoke reports alreadyEnded cleanly.
$bulk_retry = mcp_call( 'revoke-guest-access', array( 'email' => 'reader@example.test' ) );
mcp_assert( true === $bulk_retry['complete'] && 0 === $bulk_retry['revokedCount'] && true === $bulk_retry['alreadyEnded'], 'Stale bulk revoke is idempotent' );

// Verify reader has zero remaining shared pages, cannot redeem new invite, and WP user account is preserved.
wp_set_current_user( 3 );
mcp_assert( empty( mcp_call( 'list-shared-pages' )['pages'] ), 'Reader has no remaining shared pages after bulk revoke' );
mcp_denied( 'get-page-sharing', array( 'pageId' => $page_b ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $new_tok_a ), 403 );
$preserved_user = get_userdata( 3 );
mcp_assert( $preserved_user instanceof WP_User && in_array( 'subscriber', $preserved_user->roles, true ), 'WordPress account preserved after bulk revocation' );

// Verify unrelated guest2 STILL has Page A after reader's bulk revoke.
wp_set_current_user( $guest2_id );
mcp_assert( in_array( $page_a, array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' ), true ), 'Unrelated guest still unaffected after bulk revoke' );

// =========================================================================
// Mixed supported object types (page + post + wp_mem_db + wp_mem_record),
// distinct guest vs member labels, failure reporting & complete verification
// =========================================================================

wp_set_current_user( 1 );
$admin_db = mcp_call( 'create-database', array( 'title' => 'Client Tracker DB 358', 'visibility' => 'private' ) )['database'];
$admin_db_ws = mcp_call( 'create-record', array( 'databaseId' => $admin_db['id'], 'title' => 'Tracker Row 358', 'visibility' => 'workspace' ) )['record'];
$admin_db_pending = mcp_call( 'create-database', array( 'title' => 'Pending DB 358', 'visibility' => 'private' ) )['database'];
$admin_post = wp_insert_post(
	wp_slash(
		array(
			'post_type'   => 'post',
			'post_title'  => 'Private Post 358',
			'post_status' => 'private',
			'post_author' => 1,
		)
	),
	true
);
mcp_assert( is_int( $admin_post ) && $admin_post > 0, 'Created private post fixture for mixed-type inventory' );

// Writer creates their own private database to verify cross-manager isolation on databases too.
wp_set_current_user( $writer_id );
$writer_db = mcp_call( 'create-database', array( 'title' => 'Writer DB 358', 'visibility' => 'private' ) )['database'];

// Admin invites a fresh scoped guest to Page A, Post, Client Tracker DB (accepted), and Pending DB (pending),
// plus grants unrelated guest2 access to Client Tracker DB.
wp_set_current_user( 1 );
$mixed_guest_email = 'mixed-guest-358@example.test';
$mix_page_inv = mcp_call( 'create-page-invite', array( 'pageId' => $page_a, 'email' => $mixed_guest_email, 'level' => 'view' ) );
$mix_db_inv   = mcp_call( 'create-page-invite', array( 'pageId' => $admin_db['id'], 'email' => $mixed_guest_email, 'level' => 'edit' ) );
$mix_db2_inv  = mcp_call( 'create-page-invite', array( 'pageId' => $admin_db_pending['id'], 'email' => $mixed_guest_email, 'level' => 'view' ) );
$mix_page_tok = $extract_token( $mix_page_inv['url'], 'wp_mem_invite' );
$mix_db_tok   = $extract_token( $mix_db_inv['url'], 'wp_mem_invite' );
$mix_db2_tok  = $extract_token( $mix_db2_inv['url'], 'wp_mem_invite' );
mcp_call( 'grant-page-access', array( 'pageId' => $admin_db['id'], 'userId' => $guest2_id, 'level' => 'view' ) );

// Fresh guest completes onboarding via Page A, then redeems Client Tracker DB.
wp_set_current_user( 0 );
$mixed_onboarded = wp_mem_guest_complete_onboarding( $mix_page_tok, $page_a, 'Mixed Guest 358', 'MixedGuestPass!358' );
mcp_assert( is_array( $mixed_onboarded ) && ! empty( $mixed_onboarded['userId'] ), 'Onboarded fresh mixed-type guest' );
$mixed_guest_id = (int) $mixed_onboarded['userId'];

wp_set_current_user( $mixed_guest_id );
mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $mix_db_tok ) );
mcp_assert( array( (int) $admin_db['id'] ) === array_column( mcp_call( 'list-databases' )['databases'], 'id' ), 'Mixed guest has active database access' );

// Admin grants mixed guest direct access to the private post as well; writer grants mixed guest Writer DB.
wp_set_current_user( 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $admin_post, 'userId' => $mixed_guest_id, 'level' => 'view' ) );
wp_set_current_user( $writer_id );
mcp_call( 'grant-page-access', array( 'pageId' => $writer_db['id'], 'userId' => $mixed_guest_id, 'level' => 'view' ) );

// Other managers (editor & writer) cannot see or revoke Admin's database guest entries.
wp_set_current_user( 2 );
mcp_denied( 'list-guest-access', array( 'pageId' => $admin_db['id'] ), 403 );
mcp_assert( empty( mcp_call( 'list-guest-access', array( 'guest' => $mixed_guest_email ) )['items'] ), 'Non-owner editor cannot see Admin database guest entries' );

wp_set_current_user( $writer_id );
$writer_mixed = mcp_call( 'list-guest-access', array( 'guest' => $mixed_guest_email ) );
mcp_assert( array( (int) $writer_db['id'] ) === array_column( $writer_mixed['items'], 'pageId' ), 'Writer sees only own database in guest inventory' );
mcp_denied( 'list-guest-access', array( 'pageId' => $admin_db['id'] ), 403 );

// Admin inventory shows ALL manageable types (page, post, wp_mem_db active + pending) and distinguishes Guest vs Member.
wp_set_current_user( 1 );
$admin_mixed_inv = mcp_call( 'list-guest-access', array( 'guest' => $mixed_guest_email ) );
$mixed_types     = array_values( array_unique( array_column( $admin_mixed_inv['items'], 'pageType' ) ) );
sort( $mixed_types );
mcp_assert( array( 'page', 'post', 'wp_mem_db' ) === $mixed_types, 'Owner inventory includes page, post and database entries' );
mcp_assert( in_array( (int) $admin_db['id'], array_column( $admin_mixed_inv['items'], 'pageId' ), true ), 'Active database grant appears in owner inventory' );
mcp_assert( in_array( (int) $admin_db_pending['id'], array_column( $admin_mixed_inv['items'], 'pageId' ), true ), 'Pending database invite appears in owner inventory' );
$mixed_summary = $admin_mixed_inv['guests'][0] ?? array();
mcp_assert( 'guest' === ( $mixed_summary['accountScope'] ?? '' ) && true === ( $mixed_summary['isGuestAccount'] ?? false ), 'Scoped guest summary carries distinct guest account label' );

$member_inv_check = mcp_call( 'list-guest-access', array( 'guest' => 'reader@example.test' ) );
$member_summary   = $member_inv_check['guests'][0] ?? array();
mcp_assert( 'member' === ( $member_summary['accountScope'] ?? '' ) && false === ( $member_summary['isGuestAccount'] ?? true ), 'Existing member summary stays distinct from scoped guest' );

// Single-item revoke on a database grant removes DB access while preserving page and post access.
$db_grant_entry = array_values(
	array_filter(
		$admin_mixed_inv['items'],
		static fn( $item ) => 'grant' === $item['recordKind'] && (int) $admin_db['id'] === (int) $item['pageId']
	)
)[0] ?? null;
mcp_assert( is_array( $db_grant_entry ), 'Found active database grant entry in inventory' );

$rev_single_db = mcp_call(
	'revoke-guest-item',
	array(
		'pageId'     => $admin_db['id'],
		'recordKind' => 'grant',
		'recordId'   => $db_grant_entry['recordId'],
	)
);
mcp_assert( true === $rev_single_db['revoked'] && 'ended' === $rev_single_db['state'], 'Single database revocation succeeded' );

wp_set_current_user( $mixed_guest_id );
mcp_denied( 'get-database', array( 'databaseId' => $admin_db['id'] ), 403 );
mcp_denied( 'get-record', array( 'databaseId' => $admin_db['id'], 'recordId' => $admin_db_ws['id'] ), 403 );
mcp_assert( ! in_array( (int) $admin_db['id'], (array) get_user_option( 'wp_mem_shared_pages', $mixed_guest_id ), true ), 'Revoked database removed from shared index immediately' );
mcp_assert( in_array( $page_a, array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' ), true ), 'Shared page remains usable after single database revoke' );

// Re-grant Client Tracker DB, then simulate persistence failure on the DB during revoke-all:
// MUST NOT confirm complete removal; must report remaining access instead!
wp_set_current_user( 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $admin_db['id'], 'userId' => $mixed_guest_id, 'level' => 'view' ) );

$fail_db_revoke = static function ( $result, $id, $key ) use ( $admin_db ) {
	return (int) $admin_db['id'] === (int) $id && '_wp_mem_sharing_grants' === $key ? false : $result;
};
add_filter( 'update_post_metadata', $fail_db_revoke, 10, 3 );
$partial_req = new WP_REST_Request( 'POST', '/wp-mem/v1/guests/revoke-all' );
$partial_req->set_header( 'Content-Type', 'application/json' );
$partial_req->set_body( wp_json_encode( array( 'email' => $mixed_guest_email ) ) );
$partial_res = rest_do_request( $partial_req );
remove_filter( 'update_post_metadata', $fail_db_revoke, 10 );
mcp_assert( 500 === $partial_res->get_status(), 'Incomplete bulk revocation fails rather than confirming complete removal' );
$partial_data = $partial_res->as_error()->get_error_data();
mcp_assert( false === ( $partial_data['result']['complete'] ?? true ) && (int) ( $partial_data['result']['remainingCount'] ?? 0 ) >= 1, 'Incomplete bulk revocation reports remaining access count' );
mcp_assert( in_array( (int) $admin_db['id'], array_column( $partial_data['result']['remainingPages'] ?? array(), 'pageId' ), true ), 'Incomplete bulk revocation identifies the remaining database' );

// Retry revoke-all cleanly -> verifies 0 remaining access across all manageable types (including DB).
$final_bulk = mcp_call( 'revoke-guest-access', array( 'email' => $mixed_guest_email ) );
mcp_assert( true === $final_bulk['complete'] && 0 === (int) $final_bulk['remainingCount'] && empty( $final_bulk['remainingPages'] ), 'Retry revoke-all completes with zero verified remaining access' );
mcp_assert( in_array( (int) $admin_db['id'], $final_bulk['revokedPages'], true ), 'Retry revoke-all revoked the remaining database grant' );

// Fresh reads as mixed guest confirm Admin's page, post, active DB, and pending DB invite are all denied,
// while WP account is preserved and Writer's DB was left untouched by Admin? (Admin has manage_options so Admin manages all!)
wp_set_current_user( $mixed_guest_id );
mcp_assert( empty( mcp_call( 'list-shared-pages' )['pages'] ), 'Mixed guest has zero remaining shared pages' );
mcp_assert( empty( mcp_call( 'list-databases' )['databases'] ), 'Mixed guest has zero remaining shared databases' );
mcp_assert( empty( wp_mem_sharing_get_shared_page_ids( $mixed_guest_id ) ), 'Mixed guest shared index is completely empty' );
mcp_denied( 'get-document', array( 'pageId' => $page_a ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $admin_post ), 403 );
mcp_denied( 'get-database', array( 'databaseId' => $admin_db['id'] ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $mix_db2_tok ), 403 );
mcp_assert( get_userdata( $mixed_guest_id ) instanceof WP_User, 'Mixed guest WordPress account preserved' );

// Unrelated guest2 still retains access to Admin's Client Tracker DB!
wp_set_current_user( $guest2_id );
mcp_assert( in_array( (int) $admin_db['id'], array_column( mcp_call( 'list-databases' )['databases'], 'id' ), true ), 'Unrelated guest retains database access after mixed guest removal' );

wp_set_current_user( 1 );
mcp_feature( 358 );
