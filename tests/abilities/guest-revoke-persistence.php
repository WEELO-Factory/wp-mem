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
// Concurrent redeem vs revoke barriers (links, invites, and multi-retry bulk)
// =========================================================================

// 1. Link revoke vs link redeem race (both directions):
//    (a) Concurrent link revoke during redeem-share-token (link) right before grant save -> redeem fails 403, no active grant left.
wp_set_current_user( 1 );
$page_link_race = $make_private_page( 'Link Redeem Revoke Race 552', 1 );
$link_res       = mcp_call( 'create-share-link', array( 'pageId' => $page_link_race, 'level' => 'view' ) );
$link_id        = (string) $link_res['link']['id'];
$link_query     = wp_parse_url( $link_res['url'], PHP_URL_QUERY );
parse_str( is_string( $link_query ) ? $link_query : '', $link_parts );
$link_tok = (string) ( $link_parts['wp_mem_share'] ?? '' );
mcp_assert( '' !== $link_tok, '#552 extracted share link token' );

$link_revoked_mid_redeem = false;
$revoke_link_during_redeem = static function ( $check, $object_id, $meta_key ) use ( &$link_revoked_mid_redeem, &$revoke_link_during_redeem, $page_link_race ) {
	if ( ! $link_revoked_mid_redeem && (int) $object_id === $page_link_race && '_wp_mem_sharing_grants' === $meta_key ) {
		$link_revoked_mid_redeem = true;
		remove_filter( 'add_post_metadata', $revoke_link_during_redeem, 10 );
		remove_filter( 'update_post_metadata', $revoke_link_during_redeem, 10 );
		$links                    = wp_mem_sharing_get_links( $page_link_race );
		$next                     = $links;
		$next[0]['revoked_at']    = time();
		$next[0]['revoked_by']    = 1;
		wp_mem_sharing_save_links( $page_link_race, $next, $links );
	}
	return $check;
};
add_filter( 'add_post_metadata', $revoke_link_during_redeem, 10, 3 );
add_filter( 'update_post_metadata', $revoke_link_during_redeem, 10, 3 );

wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'pageId' => $page_link_race, 'token' => $link_tok ), 403 );
remove_filter( 'add_post_metadata', $revoke_link_during_redeem, 10 );
remove_filter( 'update_post_metadata', $revoke_link_during_redeem, 10 );
mcp_assert( true === $link_revoked_mid_redeem, '#552 link revoke hook ran mid-redeem' );
mcp_assert( '' === wp_mem_sharing_active_grant_level( $page_link_race, 3 ), '#552 post-grant barrier revoked link grant when link was revoked mid-redeem' );

//    (b) Concurrent link grant appended between initial grant scan and link save -> post-link sweep revokes it!
wp_set_current_user( 1 );
$page_link_sweep = $make_private_page( 'Link Post-Sweep Page 552', 1 );
$link2_res       = mcp_call( 'create-share-link', array( 'pageId' => $page_link_sweep, 'level' => 'view' ) );
$link2_id        = (string) $link2_res['link']['id'];

$late_link_grant_injected = false;
$inject_late_link_grant   = static function ( $check, $object_id, $meta_key ) use ( &$late_link_grant_injected, &$inject_late_link_grant, $page_link_sweep, $link2_id ) {
	if ( ! $late_link_grant_injected && (int) $object_id === $page_link_sweep && '_wp_mem_sharing_links' === $meta_key ) {
		$late_link_grant_injected = true;
		remove_filter( 'update_post_metadata', $inject_late_link_grant, 10 );
		$grants   = wp_mem_sharing_get_grants( $page_link_sweep );
		$next     = $grants;
		$next[]   = array(
			'id'         => 'grt_late_link_552',
			'page_id'    => $page_link_sweep,
			'user_id'    => 3,
			'email'      => 'reader@example.test',
			'level'      => 'view',
			'source'     => 'link',
			'invite_id'  => '',
			'link_id'    => $link2_id,
			'granted_by' => 1,
			'granted_at' => time(),
			'expires_at' => 0,
			'revoked_at' => 0,
		);
		wp_mem_sharing_save_grants( $page_link_sweep, $next, $grants );
	}
	return $check;
};
add_filter( 'update_post_metadata', $inject_late_link_grant, 10, 3 );
$rev_link2 = mcp_call( 'revoke-share-link', array( 'pageId' => $page_link_sweep, 'linkId' => $link2_id ) );
remove_filter( 'update_post_metadata', $inject_late_link_grant, 10 );
mcp_assert( true === $late_link_grant_injected && true === $rev_link2['revoked'], '#552 link revoke completed after late redemption' );
mcp_assert( '' === wp_mem_sharing_active_grant_level( $page_link_sweep, 3 ), '#552 post-link sweep revoked late-arriving link grant' );

// 2. Invite revoke vs invite redeem race (both directions):
//    (a) Concurrent invite revoke during redeem-share-token (invite) right before grant save -> redeem fails 403, no active grant left.
wp_set_current_user( 1 );
$page_inv_race = $make_private_page( 'Invite Redeem Revoke Race 552', 1 );
$inv_race_res  = mcp_call( 'create-page-invite', array( 'pageId' => $page_inv_race, 'email' => 'reader@example.test', 'level' => 'view' ) );
$inv_race_tok  = $extract_invite_token( $inv_race_res['url'] );

$inv_revoked_mid_redeem   = false;
$revoke_inv_during_redeem = static function ( $check, $object_id, $meta_key ) use ( &$inv_revoked_mid_redeem, &$revoke_inv_during_redeem, $page_inv_race ) {
	if ( ! $inv_revoked_mid_redeem && (int) $object_id === $page_inv_race && '_wp_mem_sharing_grants' === $meta_key ) {
		$inv_revoked_mid_redeem = true;
		remove_filter( 'add_post_metadata', $revoke_inv_during_redeem, 10 );
		remove_filter( 'update_post_metadata', $revoke_inv_during_redeem, 10 );
		$invites                  = wp_mem_sharing_get_invites( $page_inv_race );
		$next                     = $invites;
		$next[0]['status']        = 'revoked';
		$next[0]['revoked_at']    = time();
		wp_mem_sharing_save_invites( $page_inv_race, $next, $invites );
	}
	return $check;
};
add_filter( 'add_post_metadata', $revoke_inv_during_redeem, 10, 3 );
add_filter( 'update_post_metadata', $revoke_inv_during_redeem, 10, 3 );

wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $inv_race_tok ), 403 );
remove_filter( 'add_post_metadata', $revoke_inv_during_redeem, 10 );
remove_filter( 'update_post_metadata', $revoke_inv_during_redeem, 10 );
mcp_assert( true === $inv_revoked_mid_redeem, '#552 invite revoke hook ran mid-redeem' );
mcp_assert( '' === wp_mem_sharing_active_grant_level( $page_inv_race, 3 ), '#552 post-grant barrier revoked invite grant when invite was revoked mid-redeem' );

//    (b) Concurrent invite grant appended right before invite revocation write -> post-invite sweep in revoke-guest-item revokes it!
wp_set_current_user( 1 );
$page_inv_sweep = $make_private_page( 'Invite Post-Sweep Page 552', 1 );
$inv2_res       = mcp_call( 'create-page-invite', array( 'pageId' => $page_inv_sweep, 'email' => 'reader@example.test', 'level' => 'view' ) );
$inv2_id        = (string) $inv2_res['invite']['id'];

$late_inv_grant_injected = false;
$inject_late_inv_grant   = static function ( $check, $object_id, $meta_key ) use ( &$late_inv_grant_injected, &$inject_late_inv_grant, $page_inv_sweep, $inv2_id ) {
	if ( ! $late_inv_grant_injected && (int) $object_id === $page_inv_sweep && '_wp_mem_sharing_invites' === $meta_key ) {
		$late_inv_grant_injected = true;
		remove_filter( 'update_post_metadata', $inject_late_inv_grant, 10 );
		$grants = wp_mem_sharing_get_grants( $page_inv_sweep );
		$next   = $grants;
		$next[] = array(
			'id'         => 'grt_late_inv_552',
			'page_id'    => $page_inv_sweep,
			'user_id'    => 3,
			'email'      => 'reader@example.test',
			'level'      => 'view',
			'source'     => 'invite',
			'invite_id'  => $inv2_id,
			'link_id'    => '',
			'granted_by' => 1,
			'granted_at' => time(),
			'expires_at' => 0,
			'revoked_at' => 0,
		);
		wp_mem_sharing_save_grants( $page_inv_sweep, $next, $grants );
	}
	return $check;
};
add_filter( 'update_post_metadata', $inject_late_inv_grant, 10, 3 );
$rev_inv2 = mcp_call( 'revoke-guest-item', array( 'pageId' => $page_inv_sweep, 'recordKind' => 'invite', 'recordId' => $inv2_id ) );
remove_filter( 'update_post_metadata', $inject_late_inv_grant, 10 );
mcp_assert( true === $late_inv_grant_injected && true === $rev_inv2['revoked'], '#552 guest invite revoke completed after late redemption' );
mcp_assert( '' === wp_mem_sharing_active_grant_level( $page_inv_sweep, 3 ), '#552 post-invite sweep revoked late-arriving invite grant' );

// 3. Multi-conflict bulk retry accumulates linkedInviteIds across attempts:
//    Attempt 1 hits grant conflict; Attempt 2 finds a newly added linked grant whose invite has a different
//    email (only reachable via linkedInviteIds), saves grants, then hits invite conflict; Attempt 3 must still
//    carry that second invite ID and mark it revoked!
wp_set_current_user( 1 );
$page_multi_bulk = $make_private_page( 'Multi-Retry Bulk Linked Invites 552', 1 );
$now_mb          = time();
wp_mem_sharing_save_invites(
	$page_multi_bulk,
	array(
		array(
			'id'          => 'inv_mb_1',
			'page_id'     => $page_multi_bulk,
			'email'       => 'alias-one-552@example.test',
			'token_hash'  => 'hash_mb_1',
			'level'       => 'view',
			'invited_by'  => 1,
			'created_at'  => $now_mb - 100,
			'expires_at'  => $now_mb + 86400,
			'status'      => 'accepted',
			'accepted_by' => 0,
			'accepted_at' => $now_mb - 90,
			'revoked_at'  => 0,
		),
		array(
			'id'          => 'inv_mb_2',
			'page_id'     => $page_multi_bulk,
			'email'       => 'alias-two-552@example.test',
			'token_hash'  => 'hash_mb_2',
			'level'       => 'view',
			'invited_by'  => 1,
			'created_at'  => $now_mb - 80,
			'expires_at'  => $now_mb + 86400,
			'status'      => 'pending',
			'accepted_by' => 0,
			'accepted_at' => 0,
			'revoked_at'  => 0,
		),
	)
);
wp_mem_sharing_save_grants(
	$page_multi_bulk,
	array(
		array(
			'id'         => 'grt_mb_1',
			'page_id'    => $page_multi_bulk,
			'user_id'    => $guest_b,
			'email'      => 'guest-b-552@example.test',
			'level'      => 'view',
			'source'     => 'invite',
			'invite_id'  => 'inv_mb_1',
			'link_id'    => '',
			'granted_by' => 1,
			'granted_at' => $now_mb - 90,
			'expires_at' => 0,
			'revoked_at' => 0,
		),
	)
);

$mb_stage    = 0;
$inject_mb   = static function ( $check, $object_id, $meta_key ) use ( &$mb_stage, &$inject_mb, $page_multi_bulk, $guest_b, $now_mb ) {
	if ( (int) $object_id !== $page_multi_bulk ) {
		return $check;
	}
	if ( 0 === $mb_stage && '_wp_mem_sharing_grants' === $meta_key ) {
		// Stage 0 -> 1: cause attempt 1 grant CAS conflict by appending a second linked grant (inv_mb_2).
		$mb_stage = 1;
		$cur      = wp_mem_sharing_get_grants( $page_multi_bulk );
		$next     = $cur;
		$next[]   = array(
			'id'         => 'grt_mb_2',
			'page_id'    => $page_multi_bulk,
			'user_id'    => $guest_b,
			'email'      => 'guest-b-552@example.test',
			'level'      => 'view',
			'source'     => 'invite',
			'invite_id'  => 'inv_mb_2',
			'link_id'    => '',
			'granted_by' => 1,
			'granted_at' => $now_mb - 10,
			'expires_at' => 0,
			'revoked_at' => 0,
		);
		wp_mem_sharing_save_grants( $page_multi_bulk, $next, $cur );
		return $check;
	}
	if ( 1 === $mb_stage && '_wp_mem_sharing_invites' === $meta_key ) {
		// Stage 1 -> 2: after attempt 2 commits grants (revoking both grt_mb_1 and grt_mb_2),
		// cause an invite CAS conflict by appending an unrelated invite so attempt 3 must carry inv_mb_2!
		$mb_stage = 2;
		remove_filter( 'update_post_metadata', $inject_mb, 10 );
		$cur    = wp_mem_sharing_get_invites( $page_multi_bulk );
		$next   = $cur;
		$next[] = array(
			'id'          => 'inv_mb_other',
			'page_id'     => $page_multi_bulk,
			'email'       => 'unrelated-552@example.test',
			'token_hash'  => 'hash_mb_other',
			'level'       => 'view',
			'invited_by'  => 1,
			'created_at'  => $now_mb,
			'expires_at'  => $now_mb + 86400,
			'status'      => 'pending',
			'accepted_by' => 0,
			'accepted_at' => 0,
			'revoked_at'  => 0,
		);
		wp_mem_sharing_save_invites( $page_multi_bulk, $next, $cur );
		return $check;
	}
	return $check;
};
add_filter( 'update_post_metadata', $inject_mb, 10, 3 );
$mb_res = mcp_call( 'revoke-guest-access', array( 'userId' => $guest_b ) );
remove_filter( 'update_post_metadata', $inject_mb, 10 );

mcp_assert( 2 === $mb_stage && true === $mb_res['complete'], '#552 multi-conflict bulk revoke completed cleanly' );
$mb_invites = array();
foreach ( wp_mem_sharing_get_invites( $page_multi_bulk ) as $inv ) {
	$mb_invites[ (string) $inv['id'] ] = $inv;
}
mcp_assert( 'revoked' === ( $mb_invites['inv_mb_1']['status'] ?? '' ), '#552 multi-retry bulk revoke marked inv_mb_1 revoked' );
mcp_assert( 'revoked' === ( $mb_invites['inv_mb_2']['status'] ?? '' ), '#552 multi-retry bulk revoke carried and marked inv_mb_2 revoked' );
mcp_assert( 'pending' === ( $mb_invites['inv_mb_other']['status'] ?? '' ), '#552 multi-retry bulk revoke preserved concurrent unrelated invite' );

// 4. Retrying a grant revocation after a failed post-invite sweep revokes any sibling
//    active grant from the same originating invite rather than reporting alreadyEnded.
wp_set_current_user( 1 );
$page_retry_sweep = $make_private_page( 'Grant Retry Post-Sweep Recovery 552', 1 );
$now_rs           = time();
wp_mem_sharing_save_invites(
	$page_retry_sweep,
	array(
		array(
			'id'          => 'inv_rs_1',
			'page_id'     => $page_retry_sweep,
			'email'       => 'reader@example.test',
			'token_hash'  => 'hash_rs_1',
			'level'       => 'view',
			'invited_by'  => 1,
			'created_at'  => $now_rs - 100,
			'expires_at'  => $now_rs + 86400,
			'status'      => 'revoked',
			'accepted_by' => 3,
			'accepted_at' => $now_rs - 90,
			'revoked_at'  => $now_rs - 5,
		),
	)
);
wp_mem_sharing_save_grants(
	$page_retry_sweep,
	array(
		array(
			'id'         => 'grt_rs_ended',
			'page_id'    => $page_retry_sweep,
			'user_id'    => 3,
			'email'      => 'reader@example.test',
			'level'      => 'view',
			'source'     => 'invite',
			'invite_id'  => 'inv_rs_1',
			'link_id'    => '',
			'granted_by' => 1,
			'granted_at' => $now_rs - 90,
			'expires_at' => 0,
			'revoked_at' => $now_rs - 5,
		),
		array(
			'id'         => 'grt_rs_racing',
			'page_id'    => $page_retry_sweep,
			'user_id'    => 3,
			'email'      => 'reader@example.test',
			'level'      => 'view',
			'source'     => 'invite',
			'invite_id'  => 'inv_rs_1',
			'link_id'    => '',
			'granted_by' => 1,
			'granted_at' => $now_rs - 4,
			'expires_at' => 0,
			'revoked_at' => 0,
		),
	)
);

// Defense-in-depth: even before retry cleanup, revoked originating invite denies active grant access.
mcp_assert( '' === wp_mem_sharing_active_grant_level( $page_retry_sweep, 3 ), '#552 revoked originating invite blocks grant access fail-closed' );

// Retrying revoke-guest-item on grt_rs_ended cleans up the sibling racing grant grt_rs_racing too.
$rs_retry = mcp_call(
	'revoke-guest-item',
	array(
		'pageId'     => $page_retry_sweep,
		'recordKind' => 'grant',
		'recordId'   => 'grt_rs_ended',
	)
);
mcp_assert( true === $rs_retry['revoked'] && false === $rs_retry['alreadyEnded'], '#552 grant retry swept sibling active grant from same invite' );
$rs_grants_after = wp_mem_sharing_get_grants( $page_retry_sweep );
mcp_assert( ! empty( $rs_grants_after[1]['revoked_at'] ), '#552 sibling racing grant marked revoked on grant retry' );

// 5. Redemption post-grant barrier surfaces 409 when cleanup write fails, while still denying access fail-closed.
wp_set_current_user( 1 );
$page_barrier_fail = $make_private_page( 'Redemption Barrier Fail 552', 1 );
$inv_bf_res        = mcp_call( 'create-page-invite', array( 'pageId' => $page_barrier_fail, 'email' => 'reader@example.test', 'level' => 'view' ) );
$inv_bf_tok        = $extract_invite_token( $inv_bf_res['url'] );

$bf_stage = 0;
$fail_barrier_cleanup = static function ( $check, $object_id, $meta_key ) use ( &$bf_stage, $page_barrier_fail ) {
	if ( (int) $object_id !== $page_barrier_fail || '_wp_mem_sharing_grants' !== $meta_key ) {
		return $check;
	}
	if ( 0 === $bf_stage ) {
		// Allow initial grant insert, while concurrently marking the invite revoked.
		$bf_stage = 1;
		$invites               = wp_mem_sharing_get_invites( $page_barrier_fail );
		$next                  = $invites;
		$next[0]['status']     = 'revoked';
		$next[0]['revoked_at'] = time();
		wp_mem_sharing_save_invites( $page_barrier_fail, $next, $invites );
		return $check;
	}
	// Fail the follow-up barrier revocation write.
	return false;
};
add_filter( 'add_post_metadata', $fail_barrier_cleanup, 10, 3 );
add_filter( 'update_post_metadata', $fail_barrier_cleanup, 10, 3 );

wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $inv_bf_tok ), 409 );
remove_filter( 'add_post_metadata', $fail_barrier_cleanup, 10 );
remove_filter( 'update_post_metadata', $fail_barrier_cleanup, 10 );
mcp_assert( 1 === $bf_stage, '#552 barrier failure hook triggered' );
mcp_assert( '' === wp_mem_sharing_active_grant_level( $page_barrier_fail, 3 ), '#552 failed barrier cleanup still leaves user with zero active access' );
mcp_denied( 'get-document', array( 'pageId' => $page_barrier_fail ), 403 );

// =========================================================================
// Permission boundary checks
// =========================================================================

wp_set_current_user( 1 );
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

// =========================================================================
// Race 1 — Serialized first-write postmeta prevents duplicate rows on SQLite
// =========================================================================

global $wpdb;

wp_set_current_user( 1 );
$page_fw = $make_private_page( 'First-Write Serialization 552', 1 );

// (a) Concurrent first-write on _wp_mem_sharing_grants via grant-page-access.
$fw_grant_injected = false;
$inject_fw_grant   = static function ( $check, $object_id, $meta_key ) use ( &$fw_grant_injected, &$inject_fw_grant, $page_fw ) {
	if ( ! $fw_grant_injected && (int) $object_id === $page_fw && '_wp_mem_sharing_grants' === $meta_key ) {
		$fw_grant_injected = true;
		remove_filter( 'add_post_metadata', $inject_fw_grant, 10 );
		$first = array(
			array(
				'id'         => 'grt_fw_first',
				'page_id'    => $page_fw,
				'user_id'    => 3,
				'email'      => 'reader@example.test',
				'level'      => 'view',
				'source'     => 'direct',
				'invite_id'  => '',
				'link_id'    => '',
				'granted_by' => 1,
				'granted_at' => time(),
				'expires_at' => 0,
				'revoked_at' => 0,
			),
		);
		$ok = wp_mem_sharing_save_grants( $page_fw, $first, array() );
		mcp_assert( true === $ok, '#552 racing first grant write succeeded' );
	}
	return $check;
};
add_filter( 'add_post_metadata', $inject_fw_grant, 10, 3 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_fw, 'userId' => $guest_b, 'level' => 'edit' ) );
remove_filter( 'add_post_metadata', $inject_fw_grant, 10 );

$fw_grant_rows = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
		$page_fw,
		'_wp_mem_sharing_grants'
	)
);
mcp_assert( true === $fw_grant_injected && 1 === $fw_grant_rows, '#552 concurrent first-write grants produced strictly one wp_postmeta row' );
mcp_assert( 2 === count( wp_mem_sharing_get_grants( $page_fw ) ), '#552 both concurrent first-write grants preserved after CAS retry' );
mcp_assert( 'view' === wp_mem_sharing_active_grant_level( $page_fw, 3 ), '#552 user 3 first-write grant preserved' );
mcp_assert( 'edit' === wp_mem_sharing_active_grant_level( $page_fw, $guest_b ), '#552 guest_b retried grant preserved' );

// (b) Concurrent first-write on _wp_mem_sharing_invites via create-page-invite.
$fw_inv_injected = false;
$inject_fw_inv   = static function ( $check, $object_id, $meta_key ) use ( &$fw_inv_injected, &$inject_fw_inv, $page_fw ) {
	if ( ! $fw_inv_injected && (int) $object_id === $page_fw && '_wp_mem_sharing_invites' === $meta_key ) {
		$fw_inv_injected = true;
		remove_filter( 'add_post_metadata', $inject_fw_inv, 10 );
		$first = array(
			array(
				'id'          => 'inv_fw_first',
				'page_id'     => $page_fw,
				'email'       => 'fw-first@example.test',
				'token_hash'  => hash( 'sha256', 'fw-first-token' ),
				'level'       => 'view',
				'invited_by'  => 1,
				'created_at'  => time(),
				'expires_at'  => time() + 86400,
				'status'      => 'pending',
				'accepted_by' => 0,
				'accepted_at' => 0,
				'revoked_at'  => 0,
			),
		);
		$ok = wp_mem_sharing_save_invites( $page_fw, $first, array() );
		mcp_assert( true === $ok, '#578 racing first invite write succeeded' );
	}
	return $check;
};
add_filter( 'add_post_metadata', $inject_fw_inv, 10, 3 );
mcp_call( 'create-page-invite', array( 'pageId' => $page_fw, 'email' => 'fw-second@example.test', 'level' => 'view' ) );
remove_filter( 'add_post_metadata', $inject_fw_inv, 10 );

$fw_inv_rows = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
		$page_fw,
		'_wp_mem_sharing_invites'
	)
);
mcp_assert( true === $fw_inv_injected && 1 === $fw_inv_rows, '#578 concurrent first-write invites produced strictly one wp_postmeta row' );
mcp_assert( 2 === count( wp_mem_sharing_get_invites( $page_fw ) ), '#578 both concurrent first-write invites preserved after CAS retry' );

// (c) Concurrent first-write on _wp_mem_sharing_links via create-share-link.
$fw_lnk_injected = false;
$inject_fw_lnk   = static function ( $check, $object_id, $meta_key ) use ( &$fw_lnk_injected, &$inject_fw_lnk, $page_fw ) {
	if ( ! $fw_lnk_injected && (int) $object_id === $page_fw && '_wp_mem_sharing_links' === $meta_key ) {
		$fw_lnk_injected = true;
		remove_filter( 'add_post_metadata', $inject_fw_lnk, 10 );
		$first = array(
			array(
				'id'           => 'lnk_fw_first',
				'page_id'      => $page_fw,
				'token_hash'   => hash( 'sha256', 'fw-first-link' ),
				'token_prefix' => 'fwfrst',
				'level'        => 'view',
				'label'        => 'First link',
				'created_by'   => 1,
				'created_at'   => time(),
				'expires_at'   => 0,
				'revoked_at'   => 0,
				'revoked_by'   => 0,
			),
		);
		$ok = wp_mem_sharing_save_links( $page_fw, $first, array() );
		mcp_assert( true === $ok, '#552 racing first link write succeeded' );
	}
	return $check;
};
add_filter( 'add_post_metadata', $inject_fw_lnk, 10, 3 );
mcp_call( 'create-share-link', array( 'pageId' => $page_fw, 'level' => 'view', 'label' => 'Second link' ) );
remove_filter( 'add_post_metadata', $inject_fw_lnk, 10 );

$fw_lnk_rows = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
		$page_fw,
		'_wp_mem_sharing_links'
	)
);
mcp_assert( true === $fw_lnk_injected && 1 === $fw_lnk_rows, '#552 concurrent first-write links produced strictly one wp_postmeta row' );
mcp_assert( 2 === count( wp_mem_sharing_get_links( $page_fw ) ), '#552 both concurrent first-write links preserved after CAS retry' );

// =========================================================================
// Race 2 — Site-wide invite index lock, rollback on create, fail-closed retry on revoke
// =========================================================================

wp_set_current_user( 1 );
$page_idx_a = $make_private_page( 'Invite Index Lock Page A', 1 );
$page_idx_b = $make_private_page( 'Invite Index Lock Page B', 1 );

$inv_a_res  = mcp_call( 'create-page-invite', array( 'pageId' => $page_idx_a, 'email' => 'reader@example.test', 'level' => 'view' ) );
$inv_a_tok  = $extract_invite_token( $inv_a_res['url'] );
$inv_a_hash = (string) ( wp_mem_sharing_get_invites( $page_idx_a )[0]['token_hash'] ?? '' );

$inv_b_res  = mcp_call( 'create-page-invite', array( 'pageId' => $page_idx_b, 'email' => 'reader@example.test', 'level' => 'view' ) );
$inv_b_id   = (string) $inv_b_res['invite']['id'];
$inv_b_tok  = $extract_invite_token( $inv_b_res['url'] );
$inv_b_hash = (string) ( wp_mem_sharing_get_invites( $page_idx_b )[0]['token_hash'] ?? '' );

// Reader redeems Page B invite before we simulate a busy invite-index lock.
wp_set_current_user( 3 );
mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $inv_b_tok ) );
mcp_assert( 'view' === wp_mem_sharing_active_grant_level( $page_idx_b, 3 ), '#578 reader holds active grant on Page B before index lock test' );

wp_set_current_user( 1 );
$held_index_lock = wp_mem_lock_acquire( 'wp_mem_sharing_invite_index_lock', array( 'ttl' => 30 ) );
mcp_assert( is_array( $held_index_lock ), '#578 acquired invite index lease lock for contention test' );

try {
	// Creating a new invite while index lock is busy must return 409 and roll back the invite row.
	mcp_denied( 'create-page-invite', array( 'pageId' => $page_idx_a, 'email' => 'blocked-lock@example.test', 'level' => 'view' ), 409 );
	mcp_assert( 1 === count( wp_mem_sharing_get_invites( $page_idx_a ) ), '#578 failed index lock rolled back new invite on Page A' );

	// Revoking Page B's invite while index lock is busy must return 409 while still revoking access fail-closed.
	mcp_denied(
		'revoke-guest-item',
		array(
			'pageId'     => $page_idx_b,
			'recordKind' => 'invite',
			'recordId'   => $inv_b_id,
		),
		409
	);
	wp_set_current_user( 3 );
	mcp_denied( 'get-document', array( 'pageId' => $page_idx_b ), 403 );
	wp_set_current_user( 1 );
} finally {
	wp_mem_lock_release( $held_index_lock );
}

// Once the lock releases, retrying revoke-guest-item heals the stale hash on Page B without disturbing Page A.
$heal_b = mcp_call(
	'revoke-guest-item',
	array(
		'pageId'     => $page_idx_b,
		'recordKind' => 'invite',
		'recordId'   => $inv_b_id,
	)
);
mcp_assert( 'ended' === $heal_b['state'], '#578 retry after invite index lock release succeeded' );
wp_cache_delete( 'wp_mem_sharing_invite_index', 'options' );
$live_idx_after = get_option( 'wp_mem_sharing_invite_index', array() );
mcp_assert( isset( $live_idx_after[ $inv_a_hash ] ), '#578 Page A invite hash preserved across Page B index update' );
mcp_assert( ! isset( $live_idx_after[ $inv_b_hash ] ), '#578 Page B stale invite hash removed on retry' );

// Page A's untouched invite remains redeemable by reader.
wp_set_current_user( 3 );
$redeem_a = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $inv_a_tok ) );
mcp_assert( true === $redeem_a['redeemed'] && $page_idx_a === (int) $redeem_a['pageId'], '#578 untouched Page A invite still redeemable' );

// =========================================================================
// Race 3 — Per-user wp_mem_shared_pages reconciliation across redeem & revoke
// =========================================================================

wp_set_current_user( 1 );
$page_keep      = $make_private_page( 'Shared Index Keep Page 552', 1 );
$page_reconcile = $make_private_page( 'Shared Index Reconcile Page 552', 1 );

mcp_call( 'grant-page-access', array( 'pageId' => $page_keep, 'userId' => 3, 'level' => 'view' ) );
$rec_inv_res = mcp_call( 'create-page-invite', array( 'pageId' => $page_reconcile, 'email' => 'reader@example.test', 'level' => 'view' ) );
$rec_inv_id  = (string) $rec_inv_res['invite']['id'];
$rec_inv_tok = $extract_invite_token( $rec_inv_res['url'] );

wp_set_current_user( 3 );
mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $rec_inv_tok ) );
wp_cache_delete( 3, 'user_meta' );
$shared_before_revoke = get_user_option( 'wp_mem_shared_pages', 3 );
mcp_assert( is_array( $shared_before_revoke ) && in_array( $page_keep, $shared_before_revoke, true ) && in_array( $page_reconcile, $shared_before_revoke, true ), '#552 user 3 shared index contains both pages before revoke' );

// Owner revokes page_reconcile; then simulate an out-of-order delayed reconciler from redemption.
wp_set_current_user( 1 );
mcp_call( 'revoke-guest-item', array( 'pageId' => $page_reconcile, 'recordKind' => 'invite', 'recordId' => $rec_inv_id ) );
$reconciled_late = wp_mem_sharing_reconcile_user_shared_index( 3, $page_reconcile );
mcp_assert( true === $reconciled_late, '#552 late reconciliation succeeded under per-user lock' );

wp_cache_delete( 3, 'user_meta' );
$shared_after_revoke = get_user_option( 'wp_mem_shared_pages', 3 );
mcp_assert( is_array( $shared_after_revoke ) && in_array( $page_keep, $shared_after_revoke, true ), '#552 unrelated active page_keep preserved in wp_mem_shared_pages' );
mcp_assert( ! in_array( $page_reconcile, $shared_after_revoke, true ), '#552 revoked page_reconcile omitted from wp_mem_shared_pages even after late reconcile' );

wp_set_current_user( 3 );
$listed_shared_ids = array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' );
mcp_assert( in_array( $page_keep, $listed_shared_ids, true ) && ! in_array( $page_reconcile, $listed_shared_ids, true ), '#552 list-shared-pages matches reconciled committed access' );
mcp_denied( 'get-document', array( 'pageId' => $page_reconcile ), 403 );
$kept_doc = mcp_call( 'get-document', array( 'pageId' => $page_keep ) );
mcp_assert( $page_keep === (int) $kept_doc['id'], '#552 user 3 retains access to unrelated page_keep' );

// =========================================================================
// Legacy duplicate postmeta consolidation, shared-index 409 retry, & initial-access guard
// =========================================================================

wp_set_current_user( 1 );
$page_dup = $make_private_page( 'Legacy Duplicate Meta Rows 552', 1 );
$now_dup  = time();
$wpdb->insert(
	$wpdb->postmeta,
	array(
		'post_id'    => $page_dup,
		'meta_key'   => '_wp_mem_sharing_grants',
		'meta_value' => maybe_serialize(
			array(
				array(
					'id'         => 'grt_dup_1',
					'page_id'    => $page_dup,
					'user_id'    => 3,
					'email'      => 'reader@example.test',
					'level'      => 'view',
					'source'     => 'direct',
					'invite_id'  => '',
					'link_id'    => '',
					'granted_by' => 1,
					'granted_at' => $now_dup - 60,
					'expires_at' => 0,
					'revoked_at' => 0,
				),
			)
		),
	)
);
$wpdb->insert(
	$wpdb->postmeta,
	array(
		'post_id'    => $page_dup,
		'meta_key'   => '_wp_mem_sharing_grants',
		'meta_value' => maybe_serialize(
			array(
				array(
					'id'         => 'grt_dup_1',
					'page_id'    => $page_dup,
					'user_id'    => 3,
					'email'      => 'reader@example.test',
					'level'      => 'view',
					'source'     => 'direct',
					'invite_id'  => '',
					'link_id'    => '',
					'granted_by' => 1,
					'granted_at' => $now_dup - 60,
					'expires_at' => 0,
					'revoked_at' => $now_dup - 10,
				),
				array(
					'id'         => 'grt_dup_2',
					'page_id'    => $page_dup,
					'user_id'    => $guest_b,
					'email'      => 'guest-b-552@example.test',
					'level'      => 'edit',
					'source'     => 'direct',
					'invite_id'  => '',
					'link_id'    => '',
					'granted_by' => 1,
					'granted_at' => $now_dup - 30,
					'expires_at' => 0,
					'revoked_at' => 0,
				),
			)
		),
	)
);
wp_cache_delete( $page_dup, 'post_meta' );

$dup_rev = mcp_call( 'revoke-guest-item', array( 'pageId' => $page_dup, 'recordKind' => 'grant', 'recordId' => 'grt_dup_2' ) );
mcp_assert( true === $dup_rev['revoked'] && 'ended' === $dup_rev['state'], '#552 revocation consolidated legacy duplicate rows and revoked grt_dup_2' );
$dup_row_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
		$page_dup,
		'_wp_mem_sharing_grants'
	)
);
mcp_assert( 1 === $dup_row_count, '#552 legacy duplicate postmeta rows collapsed to strictly one row' );
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $page_dup ), 403 );
wp_set_current_user( $guest_b );
mcp_denied( 'get-document', array( 'pageId' => $page_dup ), 403 );

// Busy per-user shared-index lock returns 409 on grant create & invite/link redeem, then heals on retry.
wp_set_current_user( 1 );
$page_ulock_grant = $make_private_page( 'User Lock Grant Page 552', 1 );
$page_ulock_inv   = $make_private_page( 'User Lock Invite Page 552', 1 );
$page_ulock_lnk   = $make_private_page( 'User Lock Link Page 552', 1 );
$ulock_inv_res    = mcp_call( 'create-page-invite', array( 'pageId' => $page_ulock_inv, 'email' => 'reader@example.test', 'level' => 'view' ) );
$ulock_inv_tok    = $extract_invite_token( $ulock_inv_res['url'] );
$ulock_lnk_res    = mcp_call( 'create-share-link', array( 'pageId' => $page_ulock_lnk, 'level' => 'view' ) );
$ulock_lnk_q      = wp_parse_url( $ulock_lnk_res['url'], PHP_URL_QUERY );
parse_str( is_string( $ulock_lnk_q ) ? $ulock_lnk_q : '', $ulock_lnk_parts );
$ulock_lnk_tok    = (string) ( $ulock_lnk_parts['wp_mem_share'] ?? '' );

$held_user_lock = wp_mem_lock_acquire( 'wp_mem_sharing_user_index_lock_3', array( 'ttl' => 30 ) );
mcp_assert( is_array( $held_user_lock ), '#552 acquired per-user index lock for contention test' );
try {
	mcp_denied( 'grant-page-access', array( 'pageId' => $page_ulock_grant, 'userId' => 3, 'level' => 'view' ), 409 );
	wp_set_current_user( 3 );
	mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $ulock_inv_tok ), 409 );
	mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'pageId' => $page_ulock_lnk, 'token' => $ulock_lnk_tok ), 409 );
	wp_set_current_user( 1 );
} finally {
	wp_mem_lock_release( $held_user_lock );
}

// Retrying after lock release reconciles wp_mem_shared_pages cleanly for all three paths.
mcp_call( 'grant-page-access', array( 'pageId' => $page_ulock_grant, 'userId' => 3, 'level' => 'view' ) );
wp_set_current_user( 3 );
$retry_inv_red = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $ulock_inv_tok ) );
$retry_lnk_red = mcp_call( 'redeem-share-token', array( 'type' => 'link', 'pageId' => $page_ulock_lnk, 'token' => $ulock_lnk_tok ) );
mcp_assert( true === $retry_inv_red['redeemed'] && true === $retry_lnk_red['redeemed'], '#552 invite and link redemptions healed shared index on retry' );
$shared_after_ulock = array_column( mcp_call( 'list-shared-pages' )['pages'], 'id' );
mcp_assert(
	in_array( $page_ulock_grant, $shared_after_ulock, true )
	&& in_array( $page_ulock_inv, $shared_after_ulock, true )
	&& in_array( $page_ulock_lnk, $shared_after_ulock, true ),
	'#552 all three retried grants appear in list-shared-pages'
);

// Initial access must not record appliedUserIds or pollute wp_mem_shared_pages when grant persistence fails.
wp_set_current_user( 1 );
$page_parent_ia = $make_private_page( 'Initial Access Parent 552', 1 );
mcp_call( 'grant-page-access', array( 'pageId' => $page_parent_ia, 'userId' => 3, 'level' => 'view' ) );
$fail_ia_grants = static function ( $check, $object_id, $meta_key ) {
	return '_wp_mem_sharing_grants' === $meta_key ? false : $check;
};
add_filter( 'add_post_metadata', $fail_ia_grants, 10, 3 );
add_filter( 'update_post_metadata', $fail_ia_grants, 10, 3 );
$child_ia = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Initial Access Child Fail 552',
			'post_content' => '<!-- wp:paragraph --><p>Child secret.</p><!-- /wp:paragraph -->',
			'post_status'  => 'private',
			'post_author'  => 1,
			'post_parent'  => $page_parent_ia,
		)
	),
	true
);
remove_filter( 'add_post_metadata', $fail_ia_grants, 10 );
remove_filter( 'update_post_metadata', $fail_ia_grants, 10 );
mcp_assert( is_int( $child_ia ) && $child_ia > 0, '#552 created child page under shared parent' );
$ia_marker = get_post_meta( $child_ia, WP_MEM_INITIAL_ACCESS_APPLIED_META, true );
mcp_assert( is_array( $ia_marker ) && empty( $ia_marker['appliedUserIds'] ), '#552 failed initial-access grant save did not record false appliedUserIds' );
wp_cache_delete( 3, 'user_meta' );
$user3_shared_ia = get_user_option( 'wp_mem_shared_pages', 3 );
mcp_assert( ! is_array( $user3_shared_ia ) || ! in_array( $child_ia, $user3_shared_ia, true ), '#552 failed initial-access grant save did not pollute wp_mem_shared_pages' );
