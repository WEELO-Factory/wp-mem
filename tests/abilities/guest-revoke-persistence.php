<?php
/**
 * Integration tests for #552 (concurrent guest revokes cannot restore revoked
 * access) and #578 (invite revoke must not commit while grant write fails)
 * across WordPress Abilities REST and the MCP adapter.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$make_private_page = static function ( string $title, int $author = 1 ): int {
	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'      => 'page',
				'post_title'     => $title,
				'post_content'   => '<!-- wp:paragraph --><p>Confidential body.</p><!-- /wp:paragraph -->',
				'post_status'    => 'private',
				'post_author'    => $author,
				'comment_status' => 'open',
			)
		),
		true
	);
	mcp_assert( is_int( $id ) && $id > 0, "Created fixture page: $title" );
	return $id;
};

$extract_invite_token = static function ( string $url ): string {
	$query = wp_parse_url( $url, PHP_URL_QUERY );
	parse_str( is_string( $query ) ? $query : '', $parts );
	$token = (string) ( $parts['wp_mem_invite'] ?? '' );
	mcp_assert( '' !== $token, "Expected wp_mem_invite token in URL: $url" );
	return $token;
};

wp_set_current_user( 1 );

$guest_b = wp_insert_user(
	array(
		'user_login'   => 'guest_b_552',
		'user_email'   => 'guest-b-552@example.test',
		'user_pass'    => wp_generate_password( 20 ),
		'display_name' => 'Guest B 552',
		'role'         => 'subscriber',
	)
);
mcp_assert( is_int( $guest_b ) && $guest_b > 0, 'Created second guest user for #552/#578 tests' );

// =========================================================================
// #552 — Concurrent guest revokes cannot restore revoked access
// =========================================================================

$page_cas = $make_private_page( 'Concurrent Revoke Page 552', 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_cas, 'userId' => 3, 'level' => 'view' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $page_cas, 'userId' => $guest_b, 'level' => 'edit' ) );

$initial_grants = wp_mem_sharing_get_grants( $page_cas );
mcp_assert( 2 === count( $initial_grants ), '#552 fixture has two active grants' );
$g1_id = (string) $initial_grants[0]['id'];
$g2_id = (string) $initial_grants[1]['id'];

// 1. Direct stale snapshot test: Manager A and Manager B read the same snapshot.
//    A commits G1 revoke; B's stale persist must fail with 409 conflict and leave G1 revoked.
$ctx_before = wp_mem_guests_load_wp_context( 1, array( $page_cas ) );
$chg_a      = wp_mem_guests_revoke_single( $ctx_before['pages'][0], 'grant', $g1_id, time() );
$chg_b      = wp_mem_guests_revoke_single( $ctx_before['pages'][0], 'grant', $g2_id, time() + 1 );

$res_a = wp_mem_guests_persist_wp_change( 1, $page_cas, $chg_a );
mcp_assert( true === $res_a, '#552 Manager A revoke succeeds' );

$res_b = wp_mem_guests_persist_wp_change( 1, $page_cas, $chg_b );
mcp_assert( is_wp_error( $res_b ) && 'wp_mem_persist_conflict' === $res_b->get_error_code(), '#552 stale Manager B persist returns wp_mem_persist_conflict' );
$err_b_data = $res_b->get_error_data();
mcp_assert( 409 === (int) ( $err_b_data['status'] ?? 0 ), '#552 stale persist returns HTTP 409' );

$after_stale = wp_mem_sharing_get_grants( $page_cas );
mcp_assert( ! empty( $after_stale[0]['revoked_at'] ) && empty( $after_stale[1]['revoked_at'] ), '#552 G1 remains revoked after stale B write' );

wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $page_cas ), 403 );
mcp_assert( ! in_array( $page_cas, array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' ), true ), '#552 user 3 stays denied after stale B write' );

// 2. True SQL-level CAS race through Abilities REST / MCP `revoke-guest-item`:
//    Manager B enters update_post_meta(..., $prev_value) with [G1 active, G2 active],
//    Manager A commits G1 revoke right before the SQL UPDATE executes.
//    SQLite's WHERE meta_value = $prev_value must reject Attempt 1 without restoring G1,
//    and the bounded retry must revoke G2 while keeping G1 revoked.
wp_set_current_user( 1 );
$page_race = $make_private_page( 'SQL Race Revoke Page 552', 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_race, 'userId' => 3, 'level' => 'view' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $page_race, 'userId' => $guest_b, 'level' => 'view' ) );

$race_grants = wp_mem_sharing_get_grants( $page_race );
$rg1_id      = (string) $race_grants[0]['id'];
$rg2_id      = (string) $race_grants[1]['id'];
$injected    = false;

$inject_overlap = static function ( $check, $object_id, $meta_key ) use ( &$injected, &$inject_overlap, $page_race, $rg1_id ) {
	if ( ! $injected && (int) $object_id === $page_race && '_wp_mem_sharing_grants' === $meta_key ) {
		$injected = true;
		remove_filter( 'update_post_metadata', $inject_overlap, 10 );
		// Simulate Manager A committing G1 revoke while Manager B is mid-write.
		$current                    = wp_mem_sharing_get_grants( $page_race );
		$updated                    = $current;
		$updated[0]['revoked_at']   = time();
		$committed                  = wp_mem_sharing_save_grants( $page_race, $updated, $current );
		mcp_assert( true === $committed, '#552 simulated Manager A commit succeeded mid-flight' );
	}
	return $check;
};
add_filter( 'update_post_metadata', $inject_overlap, 10, 3 );

$rev_race = mcp_call(
	'revoke-guest-item',
	array(
		'pageId'     => $page_race,
		'recordKind' => 'grant',
		'recordId'   => $rg2_id,
	)
);
remove_filter( 'update_post_metadata', $inject_overlap, 10 );

mcp_assert( true === $injected, '#552 race filter executed during revoke-guest-item' );
mcp_assert( true === $rev_race['revoked'] && 'ended' === $rev_race['state'], '#552 Manager B revoke-guest-item succeeded on CAS retry' );

$race_final = wp_mem_sharing_get_grants( $page_race );
mcp_assert( ! empty( $race_final[0]['revoked_at'] ) && ! empty( $race_final[1]['revoked_at'] ), '#552 both G1 and G2 are revoked after overlapping revokes' );

wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $page_race ), 403 );
wp_set_current_user( $guest_b );
mcp_denied( 'get-document', array( 'pageId' => $page_race ), 403 );

// 3. Same SQL-level overlap during bulk `revoke-guest-access` AND direct `revoke-page-grant`.
wp_set_current_user( 1 );
$page_bulk = $make_private_page( 'Bulk Race Page 552', 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_bulk, 'userId' => 3, 'level' => 'view' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $page_bulk, 'userId' => $guest_b, 'level' => 'view' ) );

$bulk_injected = false;
$inject_bulk   = static function ( $check, $object_id, $meta_key ) use ( &$bulk_injected, &$inject_bulk, $page_bulk ) {
	if ( ! $bulk_injected && (int) $object_id === $page_bulk && '_wp_mem_sharing_grants' === $meta_key ) {
		$bulk_injected = true;
		remove_filter( 'update_post_metadata', $inject_bulk, 10 );
		$current                  = wp_mem_sharing_get_grants( $page_bulk );
		$updated                  = $current;
		$updated[0]['revoked_at'] = time();
		wp_mem_sharing_save_grants( $page_bulk, $updated, $current );
	}
	return $check;
};
add_filter( 'update_post_metadata', $inject_bulk, 10, 3 );

$bulk_race_res = mcp_call( 'revoke-guest-access', array( 'userId' => $guest_b ) );
remove_filter( 'update_post_metadata', $inject_bulk, 10 );

mcp_assert( true === $bulk_injected, '#552 bulk race filter executed' );
mcp_assert( true === $bulk_race_res['complete'] && 0 === (int) $bulk_race_res['remainingCount'], '#552 bulk revoke completed cleanly on CAS retry' );
$bulk_final = wp_mem_sharing_get_grants( $page_bulk );
mcp_assert( ! empty( $bulk_final[0]['revoked_at'] ) && ! empty( $bulk_final[1]['revoked_at'] ), '#552 bulk revoke preserved concurrent G1 revoke and revoked G2' );

// Direct sharing `revoke-page-grant` overlap test.
$page_direct = $make_private_page( 'Direct Grant Race Page 552', 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_direct, 'userId' => 3, 'level' => 'view' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $page_direct, 'userId' => $guest_b, 'level' => 'view' ) );
$dir_grants = wp_mem_sharing_get_grants( $page_direct );
$dir_g2_id  = (string) $dir_grants[1]['id'];

$dir_injected = false;
$inject_dir   = static function ( $check, $object_id, $meta_key ) use ( &$dir_injected, &$inject_dir, $page_direct ) {
	if ( ! $dir_injected && (int) $object_id === $page_direct && '_wp_mem_sharing_grants' === $meta_key ) {
		$dir_injected = true;
		remove_filter( 'update_post_metadata', $inject_dir, 10 );
		$current                  = wp_mem_sharing_get_grants( $page_direct );
		$updated                  = $current;
		$updated[0]['revoked_at'] = time();
		wp_mem_sharing_save_grants( $page_direct, $updated, $current );
	}
	return $check;
};
add_filter( 'update_post_metadata', $inject_dir, 10, 3 );

$dir_rev = mcp_call( 'revoke-page-grant', array( 'pageId' => $page_direct, 'grantId' => $dir_g2_id ) );
remove_filter( 'update_post_metadata', $inject_dir, 10 );

mcp_assert( true === $dir_injected && true === $dir_rev['revoked'], '#552 direct revoke-page-grant succeeded on CAS retry' );
$dir_final = wp_mem_sharing_get_grants( $page_direct );
mcp_assert( ! empty( $dir_final[0]['revoked_at'] ) && ! empty( $dir_final[1]['revoked_at'] ), '#552 direct revoke-page-grant preserved concurrent G1 revoke' );

// =========================================================================
// #578 — Invite revoke must not commit invite cancel when grant write fails
// =========================================================================

wp_set_current_user( 1 );
$page_inv = $make_private_page( 'Invite Revoke Atomicity 578', 1 );
$inv_res  = mcp_call(
	'create-page-invite',
	array(
		'pageId' => $page_inv,
		'email'  => 'reader@example.test',
		'level'  => 'edit',
	)
);
$inv_id  = (string) $inv_res['invite']['id'];
$inv_tok = $extract_invite_token( $inv_res['url'] );

// Reader redeems the invite -> accepted invite + active grant.
wp_set_current_user( 3 );
mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $inv_tok ) );
mcp_assert( 'edit' === wp_mem_sharing_active_grant_level( $page_inv, 3 ), '#578 reader has active edit grant from accepted invite' );

wp_set_current_user( 1 );
$inv_hash = (string) ( wp_mem_sharing_get_invites( $page_inv )[0]['token_hash'] ?? '' );
mcp_assert( '' !== $inv_hash, '#578 invite hash present before revoke' );

$fail_grants_578 = static function ( $check, $object_id, $meta_key ) use ( $page_inv ) {
	return (int) $object_id === $page_inv && '_wp_mem_sharing_grants' === $meta_key ? false : $check;
};

// 1. Revoking the accepted invite via `revoke-guest-item` when grants write fails:
//    Must return 409 AND leave the invite `accepted` (not committed as revoked) and index intact.
add_filter( 'update_post_metadata', $fail_grants_578, 10, 3 );
mcp_denied(
	'revoke-guest-item',
	array(
		'pageId'     => $page_inv,
		'recordKind' => 'invite',
		'recordId'   => $inv_id,
	),
	409
);
// 2. Same check via direct `revoke-page-invite`: must also return 409 without cancelling the invite.
mcp_denied(
	'revoke-page-invite',
	array(
		'pageId'   => $page_inv,
		'inviteId' => $inv_id,
	),
	409
);
remove_filter( 'update_post_metadata', $fail_grants_578, 10 );

$inv_after_grant_fail   = wp_mem_sharing_get_invites( $page_inv )[0] ?? array();
$grant_after_grant_fail = wp_mem_sharing_get_grants( $page_inv )[0] ?? array();
$index_after_grant_fail = get_option( 'wp_mem_sharing_invite_index', array() );

mcp_assert( 'accepted' === ( $inv_after_grant_fail['status'] ?? '' ) && empty( $inv_after_grant_fail['revoked_at'] ), '#578 invite remains accepted when grant write fails' );
mcp_assert( empty( $grant_after_grant_fail['revoked_at'] ), '#578 grant remained untouched on grant write failure' );
mcp_assert( isset( $index_after_grant_fail[ $inv_hash ] ), '#578 invite index entry untouched when grant write fails' );

// 3. Reverse failure: grants write succeeds while invites write fails.
//    Handler returns 409, AND access MUST already be revoked (fail-closed) with replay blocked.
$fail_invites_578 = static function ( $check, $object_id, $meta_key ) use ( $page_inv ) {
	return (int) $object_id === $page_inv && '_wp_mem_sharing_invites' === $meta_key ? false : $check;
};
add_filter( 'update_post_metadata', $fail_invites_578, 10, 3 );
mcp_denied(
	'revoke-guest-item',
	array(
		'pageId'     => $page_inv,
		'recordKind' => 'invite',
		'recordId'   => $inv_id,
	),
	409
);
remove_filter( 'update_post_metadata', $fail_invites_578, 10 );

$grant_after_inv_fail = wp_mem_sharing_get_grants( $page_inv )[0] ?? array();
mcp_assert( ! empty( $grant_after_inv_fail['revoked_at'] ), '#578 grant is already revoked even when invite write fails (fail-closed)' );

wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $page_inv ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $inv_tok ), 403 );
mcp_assert( ! in_array( $page_inv, array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' ), true ), '#578 reader shared index cleared fail-closed even when invite write failed' );

// 4. Retrying the invite revoke after the invite failure finishes cleanly.
wp_set_current_user( 1 );
$retry_inv_rev = mcp_call(
	'revoke-guest-item',
	array(
		'pageId'     => $page_inv,
		'recordKind' => 'invite',
		'recordId'   => $inv_id,
	)
);
mcp_assert( true === $retry_inv_rev['revoked'] && 'ended' === $retry_inv_rev['state'], '#578 retry finishes revoking invite cleanly' );
$inv_final   = wp_mem_sharing_get_invites( $page_inv )[0] ?? array();
$index_final = get_option( 'wp_mem_sharing_invite_index', array() );
mcp_assert( 'revoked' === ( $inv_final['status'] ?? '' ) && ! empty( $inv_final['revoked_at'] ), '#578 invite marked revoked on retry' );
mcp_assert( ! isset( $index_final[ $inv_hash ] ), '#578 invite index entry removed once both writes confirm' );

// =========================================================================
// Permission boundary checks
// =========================================================================

$page_perm = $make_private_page( 'Permission Boundary 552 578', 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_perm, 'userId' => 3, 'level' => 'edit' ) );
$perm_grant_id = (string) ( wp_mem_sharing_get_grants( $page_perm )[0]['id'] ?? '' );

wp_set_current_user( 3 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_perm, 'recordKind' => 'grant', 'recordId' => $perm_grant_id ), 403 );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $page_perm, 'grantId' => $perm_grant_id ), 403 );

wp_set_current_user( 2 );
mcp_denied( 'revoke-guest-item', array( 'pageId' => $page_perm, 'recordKind' => 'grant', 'recordId' => $perm_grant_id ), 403 );

wp_set_current_user( 1 );
$perm_grants_after = wp_mem_sharing_get_grants( $page_perm );
mcp_assert( empty( $perm_grants_after[0]['revoked_at'] ), '#552/#578 unauthorized callers left grant untouched' );
