<?php
/**
 * Integration tests for wp-mem navigation MCP abilities (#17, #29–33, #35–39).
 *
 * Runs inside an isolated WordPress 7.2 + SQLite fixture via tests/abilities/run.mjs.
 * Initial users: admin (1), editor (2), reader/subscriber (3).
 *
 * @package wp-mem
 */

$nav_page = static function ( string $title, string $content = '', array $extra = array() ): int {
	$args = array_merge(
		array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'post_title'     => $title,
			'post_content'   => $content,
			'post_author'    => get_current_user_id() ?: 1,
			'comment_status' => 'open',
		),
		$extra
	);
	if ( 'publish' === $args['post_status'] && ! array_key_exists( 'wp_mem_public', $args ) ) {
		$args['wp_mem_public'] = true;
	}
	$id = wp_insert_post( $args, true );
	mcp_assert( ! is_wp_error( $id ) && $id > 0, "Failed to insert fixture page '$title'" );
	return (int) $id;
};

$nav_ids = static function ( array $items, string $key = 'id' ): array {
	return array_values( array_map( static fn( $item ) => (int) $item[ $key ], $items ) );
};

$nav_grant = static function ( int $page_id, int $user_id, string $level = 'view' ): string {
	$prev = get_current_user_id();
	wp_set_current_user( 1 );
	$res = wp_mem_mcp_request(
		'POST',
		'/sharing/pages/' . $page_id . '/grants',
		array(
			'user_id' => $user_id,
			'level'   => $level,
		)
	);
	wp_set_current_user( $prev );
	mcp_assert( ! is_wp_error( $res ) && ! empty( $res['grants'] ), 'Failed to grant sharing access' );
	foreach ( $res['grants'] as $grant ) {
		if ( (int) ( $grant['user_id'] ?? $grant['userId'] ?? 0 ) === $user_id && empty( $grant['revoked_at'] ) ) {
			return (string) $grant['id'];
		}
	}
	mcp_assert( false, 'Could not locate created sharing grant ID' );
	return '';
};

$nav_revoke = static function ( int $page_id, string $grant_id ): void {
	$prev = get_current_user_id();
	wp_set_current_user( 1 );
	$res = wp_mem_mcp_request( 'DELETE', '/sharing/pages/' . $page_id . '/grants/' . $grant_id );
	wp_set_current_user( $prev );
	mcp_assert( ! is_wp_error( $res ), 'Failed to revoke sharing grant' );
};

// ---------------------------------------------------------------------------
// Unauthenticated denial checks across navigation abilities
// ---------------------------------------------------------------------------
wp_set_current_user( 0 );
mcp_denied( 'get-tree' );
mcp_denied( 'search-workspace', array( 'q' => 'test' ) );
mcp_denied( 'list-capture-destinations' );
mcp_denied( 'get-wiki-index' );
mcp_denied( 'get-command-guide' );
mcp_denied( 'get-workspace-help' );
wp_set_current_user( 1 );

// ---------------------------------------------------------------------------
// #29 — Sidebar tree & persisted per-user expanded branches + grant filtering
// ---------------------------------------------------------------------------
$eng_id        = $nav_page( 'Engineering', '<p>Engineering root.</p>' );
$api_guide_id  = $nav_page( 'API Guide', '<p>Endpoint reference.</p>', array( 'post_parent' => $eng_id ) );
$ops_id        = $nav_page( 'Operations', '<p>Ops root.</p>' );
$runbook_id    = $nav_page( 'Runbook', '<p>Ops runbook.</p>', array( 'post_parent' => $ops_id ) );
$secret_id     = $nav_page( 'Executive Plan', '<p>Confidential.</p>', array( 'post_status' => 'private' ) );
$pw_protected  = $nav_page( 'Protected Spec', '<p>Secret body.</p>', array( 'post_password' => 'topsecret' ) );
$shared_branch = $nav_page( 'Partner Hub', '<p>Shared branch.</p>', array( 'post_status' => 'draft' ) );
$shared_child  = $nav_page( 'Partner Details', '<p>Child details.</p>', array( 'post_status' => 'draft', 'post_parent' => $shared_branch ) );

// Admin expands Engineering and verifies persistence via get-tree.
$exp = mcp_call( 'set-tree-branch', array( 'pageId' => $eng_id, 'expanded' => true ) );
mcp_assert( in_array( $eng_id, $exp['expanded'], true ), '#29 admin expanded Engineering' );

$admin_tree = mcp_call( 'get-tree' );
mcp_assert( in_array( $eng_id, $admin_tree['expanded'], true ), '#29 Engineering stays expanded across reads' );
mcp_assert( in_array( $secret_id, $nav_ids( $admin_tree['pages'] ), true ), '#29 admin sees private Executive Plan' );
mcp_assert( in_array( $api_guide_id, $nav_ids( $admin_tree['pages'] ), true ), '#29 admin sees nested API Guide' );

// Validation errors on set-tree-branch.
mcp_denied( 'set-tree-branch', array(), 400 );
mcp_denied( 'set-tree-branch', array( 'pageId' => $eng_id ), 400 );
mcp_denied( 'set-tree-branch', array( 'pageId' => $eng_id, 'expanded' => true, 'expandedIds' => array( $eng_id ) ), 400 );

// Reader has isolated branch state, cannot see private or password-protected pages, and cannot expand inaccessible branches.
$grant_branch = $nav_grant( $shared_branch, 3, 'view' );
$grant_child  = $nav_grant( $shared_child, 3, 'view' );
wp_set_current_user( 3 );

$reader_tree = mcp_call( 'get-tree' );
$reader_page_ids = $nav_ids( $reader_tree['pages'] );
mcp_assert( empty( $reader_tree['expanded'] ), '#29 reader starts with empty expanded list (isolated from admin)' );
mcp_assert( ! in_array( $secret_id, $reader_page_ids, true ), '#29 reader does not see private page' );
mcp_assert( ! in_array( $pw_protected, $reader_page_ids, true ), '#29 reader does not see password-protected page' );
mcp_assert( in_array( $shared_branch, $reader_page_ids, true ), '#29 reader sees granted draft branch' );

mcp_denied( 'set-tree-branch', array( 'pageId' => $secret_id, 'expanded' => true ), 403 );
mcp_denied( 'set-tree-branch', array( 'pageId' => $pw_protected, 'expanded' => true ), 403 );

$reader_exp = mcp_call( 'set-tree-branch', array( 'expandedIds' => array( $ops_id, $shared_branch, $secret_id ) ) );
mcp_assert( in_array( $ops_id, $reader_exp['expanded'], true ), '#29 reader expands Operations' );
mcp_assert( in_array( $shared_branch, $reader_exp['expanded'], true ), '#29 reader expands granted Partner Hub' );
mcp_assert( ! in_array( $secret_id, $reader_exp['expanded'], true ), '#29 inaccessible ID silently excluded from expandedIds' );

// Revoke Partner Hub grant -> disappears from reader tree and expanded state on reload.
$nav_revoke( $shared_branch, $grant_branch );
$nav_revoke( $shared_child, $grant_child );
$reader_tree_after = mcp_call( 'get-tree' );
mcp_assert( ! in_array( $shared_branch, $nav_ids( $reader_tree_after['pages'] ), true ), '#29 revoked page removed from tree' );
mcp_assert( ! in_array( $shared_branch, $reader_tree_after['expanded'], true ), '#29 revoked page pruned from expanded' );
mcp_assert( in_array( $ops_id, $reader_tree_after['expanded'], true ), '#29 remaining expanded branch kept' );

// Admin's expanded list is completely unaffected by reader's actions.
wp_set_current_user( 1 );
$admin_tree_check = mcp_call( 'get-tree' );
mcp_assert( in_array( $eng_id, $admin_tree_check['expanded'], true ), '#29 admin expanded branch preserved' );
mcp_assert( ! in_array( $ops_id, $admin_tree_check['expanded'], true ), '#29 admin does not inherit reader expanded state' );

// Collapse Engineering and verify collapsing an already-collapsed branch never saves the opposite preference.
$collapsed = mcp_call( 'set-tree-branch', array( 'pageId' => $eng_id, 'expanded' => false ) );
mcp_assert( ! in_array( $eng_id, $collapsed['expanded'], true ), '#29 admin collapses Engineering' );
$collapsed_again = mcp_call( 'set-tree-branch', array( 'pageId' => $eng_id, 'expanded' => false ) );
mcp_assert( ! in_array( $eng_id, $collapsed_again['expanded'], true ), '#29 collapsing collapsed branch stays collapsed' );
mcp_call( 'set-tree-branch', array( 'expandedIds' => array( $eng_id, $ops_id ) ) );
$cleared = mcp_call( 'set-tree-branch', array( 'expandedIds' => array() ) );
mcp_assert( empty( $cleared['expanded'] ), '#29 expandedIds empty array clears expanded branches' );
mcp_feature( 29 );

// ---------------------------------------------------------------------------
// #30 — Personal vs Shared sidebar sections & transition on share/revoke
// ---------------------------------------------------------------------------
$admin_draft_id  = $nav_page( 'Draft Memo', '<p>Admin private notes.</p>', array( 'post_status' => 'draft', 'post_author' => 1 ) );
$editor_draft_id = $nav_page( 'Editor Scratchpad', '<p>Editor notes.</p>', array( 'post_status' => 'draft', 'post_author' => 2 ) );

$admin_personal = mcp_call( 'get-tree', array( 'section' => 'personal' ) );
$admin_shared   = mcp_call( 'get-tree', array( 'section' => 'shared' ) );
mcp_assert( str_contains( (string) ( $admin_personal['sectionNotes']['personal'] ?? '' ), 'WordPress role' ), '#30 get-tree explains WordPress role access for Personal' );
mcp_assert( in_array( $admin_draft_id, $nav_ids( $admin_personal['sections']['personal'] ), true ), '#30 owner-only draft is in admin Personal' );
mcp_assert( ! in_array( $admin_draft_id, $nav_ids( $admin_shared['sections']['shared'] ), true ), '#30 owner-only draft is not in admin Shared' );
mcp_assert( in_array( $editor_draft_id, $nav_ids( $admin_shared['sections']['shared'] ), true ), '#30 other user draft appears in admin Shared' );
mcp_assert( in_array( $eng_id, $nav_ids( $admin_shared['sections']['shared'] ), true ), '#30 published page is in Shared' );

// Share admin's draft with reader -> moves to Shared for admin AND appears in Shared for reader.
$draft_grant = $nav_grant( $admin_draft_id, 3, 'view' );
$admin_after_share = mcp_call( 'get-tree' );
mcp_assert( in_array( $admin_draft_id, $nav_ids( $admin_after_share['sections']['shared'] ), true ), '#30 shared draft moves to owner Shared section' );
mcp_assert( ! in_array( $admin_draft_id, $nav_ids( $admin_after_share['sections']['personal'] ), true ), '#30 shared draft leaves owner Personal section' );

wp_set_current_user( 3 );
$reader_after_share = mcp_call( 'get-tree' );
mcp_assert( in_array( $admin_draft_id, $nav_ids( $reader_after_share['sections']['shared'] ), true ), '#30 recipient sees granted draft in Shared' );
mcp_assert( empty( $reader_after_share['sections']['personal'] ), '#30 reader has empty Personal section' );

// Revoke grant -> moves back to Personal for admin and disappears for reader.
$nav_revoke( $admin_draft_id, $draft_grant );
$reader_after_revoke = mcp_call( 'get-tree' );
mcp_assert( ! in_array( $admin_draft_id, $nav_ids( $reader_after_revoke['pages'] ), true ), '#30 recipient loses access after revoke' );

wp_set_current_user( 1 );
$admin_after_revoke = mcp_call( 'get-tree' );
mcp_assert( in_array( $admin_draft_id, $nav_ids( $admin_after_revoke['sections']['personal'] ), true ), '#30 draft returns to owner Personal after revoke' );
mcp_assert( ! in_array( $admin_draft_id, $nav_ids( $admin_after_revoke['sections']['shared'] ), true ), '#30 draft leaves owner Shared after revoke' );

// Live share link immediately moves owner draft to Shared before redemption, tracks redemption/revocation/expiry and independent grants, and hides inaccessible ancestors.
$priv_ancestor_id = $nav_page( 'Private Parent Vault', '<p>Hidden ancestor.</p>', array( 'post_status' => 'private', 'post_author' => 1 ) );
$link_draft_id    = $nav_page( 'Link Shared Brief', '<p>Shared via link.</p>', array( 'post_status' => 'draft', 'post_author' => 1, 'post_parent' => $priv_ancestor_id ) );
$before_link      = mcp_call( 'get-tree' );
mcp_assert( in_array( $link_draft_id, $nav_ids( $before_link['sections']['personal'] ), true ), '#30 unlinked draft starts in owner Personal' );

$created_link = mcp_call( 'create-share-link', array( 'pageId' => $link_draft_id, 'level' => 'view', 'label' => 'Review link' ) );
$share_url    = (string) ( $created_link['url'] ?? '' );
parse_str( (string) wp_parse_url( $share_url, PHP_URL_QUERY ), $share_query );
$share_token  = (string) ( $share_query['wp_mem_share'] ?? '' );
$share_link_id = (string) ( $created_link['link']['id'] ?? '' );
mcp_assert( '' !== $share_token && '' !== $share_link_id, '#30 created live share link token and ID' );

$after_link_create = mcp_call( 'get-tree' );
mcp_assert( true === mcp_call( 'get-document', array( 'pageId' => $link_draft_id ) )['hasShares'], '#445 live link counts before redemption' );
mcp_assert( in_array( $link_draft_id, $nav_ids( $after_link_create['sections']['shared'] ), true ), '#30 live share link moves page to owner Shared before redemption' );
mcp_assert( ! in_array( $link_draft_id, $nav_ids( $after_link_create['sections']['personal'] ), true ), '#30 live share link removes page from owner Personal before redemption' );

// Reader redeems share link -> sees child in Shared with parent=0 and inaccessible ancestor hidden.
wp_set_current_user( 3 );
mcp_call( 'redeem-share-token', array( 'pageId' => $link_draft_id, 'type' => 'link', 'token' => $share_token ) );
$reader_link_tree = mcp_call( 'get-tree' );
$reader_link_by_id = array_column( $reader_link_tree['sections']['shared'], null, 'id' );
mcp_assert( isset( $reader_link_by_id[ $link_draft_id ] ), '#30 redeemed share link appears in recipient Shared' );
mcp_assert( 0 === (int) $reader_link_by_id[ $link_draft_id ]['parent'], '#30 inaccessible private ancestor stays hidden (parent=0)' );
mcp_assert( ! str_contains( wp_json_encode( $reader_link_tree ), 'Private Parent Vault' ), '#30 private ancestor title never disclosed' );

// Revoking the share link returns page to Personal for owner and removes it for reader.
wp_set_current_user( 1 );
mcp_call( 'revoke-share-link', array( 'pageId' => $link_draft_id, 'linkId' => $share_link_id ) );
$after_link_revoke = mcp_call( 'get-tree' );
mcp_assert( in_array( $link_draft_id, $nav_ids( $after_link_revoke['sections']['personal'] ), true ), '#30 revoking share link returns draft to owner Personal' );

wp_set_current_user( 3 );
$reader_after_link_revoke = mcp_call( 'get-tree' );
mcp_assert( ! in_array( $link_draft_id, $nav_ids( $reader_after_link_revoke['pages'] ), true ), '#30 revoking share link removes draft from recipient tree' );

// Independent direct grant keeps draft in Shared even after a separate link is revoked or expires.
wp_set_current_user( 1 );
$indep_grant = $nav_grant( $link_draft_id, 3, 'view' );
$temp_link   = mcp_call( 'create-share-link', array( 'pageId' => $link_draft_id, 'level' => 'view', 'expiresInDays' => 1 ) );
$temp_link_id = (string) ( $temp_link['link']['id'] ?? '' );
mcp_call( 'revoke-share-link', array( 'pageId' => $link_draft_id, 'linkId' => $temp_link_id ) );
$with_indep = mcp_call( 'get-tree' );
mcp_assert( in_array( $link_draft_id, $nav_ids( $with_indep['sections']['shared'] ), true ), '#30 independent grant keeps page in owner Shared after link revoke' );
$nav_revoke( $link_draft_id, $indep_grant );

// Expired link alone returns page to Personal.
$exp_link = mcp_call( 'create-share-link', array( 'pageId' => $link_draft_id, 'level' => 'view', 'expiresInDays' => 1 ) );
$exp_link_id = (string) ( $exp_link['link']['id'] ?? '' );
$stored_links = wp_mem_sharing_get_links( $link_draft_id );
foreach ( $stored_links as &$sl ) {
	if ( (string) ( $sl['id'] ?? '' ) === $exp_link_id ) {
		$sl['expires_at'] = time() - 60;
	}
}
unset( $sl );
wp_mem_sharing_save_links( $link_draft_id, $stored_links );
$after_expiry = mcp_call( 'get-tree' );
mcp_assert( false === mcp_call( 'get-document', array( 'pageId' => $link_draft_id ) )['hasShares'], '#445 expired link does not imply active sharing' );
mcp_assert( in_array( $link_draft_id, $nav_ids( $after_expiry['sections']['personal'] ), true ), '#30 expired share link returns page to owner Personal' );
mcp_feature( 30 );

// ---------------------------------------------------------------------------
// #31 — Pin / unpin favorites, order, user isolation, trash & revoke cleanup
// ---------------------------------------------------------------------------
$handbook_id = $nav_page( 'Team Handbook', '<p>Operating manual.</p>' );
$roadmap_id  = $nav_page( 'Q2 Roadmap', '<p>Quarterly milestones.</p>' );
$old_spec_id = $nav_page( 'Old Spec', '<p>Outdated spec.</p>' );
$budget_id   = $nav_page( 'Budget 2026', '<p>Restricted budget.</p>', array( 'post_status' => 'draft' ) );

$p1 = mcp_call( 'pin-page', array( 'pageId' => $handbook_id, 'pinned' => true ) );
mcp_assert( $p1['pins'] === array( $handbook_id ), '#31 pin first page' );

$p2 = mcp_call( 'pin-page', array( 'pageId' => $roadmap_id, 'pinned' => true ) );
mcp_assert( $p2['pins'] === array( $handbook_id, $roadmap_id ), '#31 pin second page preserves order' );

// Idempotent re-pinning does not duplicate.
$p2_dup = mcp_call( 'pin-page', array( 'pageId' => $handbook_id, 'pinned' => true ) );
mcp_assert( $p2_dup['pins'] === array( $handbook_id, $roadmap_id ), '#31 re-pinning does not duplicate' );

// Unpin first page and verify idempotent second unpin.
$p3 = mcp_call( 'pin-page', array( 'pageId' => $handbook_id, 'pinned' => false ) );
mcp_assert( $p3['pins'] === array( $roadmap_id ), '#31 unpin removes only target page' );
$p3_idem = mcp_call( 'pin-page', array( 'pageId' => $handbook_id, 'pinned' => false ) );
mcp_assert( $p3_idem['pins'] === array( $roadmap_id ), '#31 repeated unpin is idempotent' );

// Reader isolation + inaccessible & password-protected pin denial + trash/revoke cleanup.
$budget_grant = $nav_grant( $budget_id, 3, 'view' );
wp_set_current_user( 3 );
mcp_denied( 'pin-page', array( 'pageId' => $secret_id, 'pinned' => true ), 403 );
mcp_denied( 'pin-page', array( 'pageId' => $pw_protected, 'pinned' => true ), 403 );

$rp1 = mcp_call( 'pin-page', array( 'pageId' => $handbook_id, 'pinned' => true ) );
$rp2 = mcp_call( 'pin-page', array( 'pageId' => $budget_id, 'pinned' => true ) );
$rp3 = mcp_call( 'pin-page', array( 'pageId' => $old_spec_id, 'pinned' => true ) );
mcp_assert( $rp3['pins'] === array( $handbook_id, $budget_id, $old_spec_id ), '#31 reader pins isolated from admin' );

// Revoke budget grant and trash Old Spec -> both vanish from reader's pins.
$nav_revoke( $budget_id, $budget_grant );
wp_set_current_user( 1 );
wp_trash_post( $old_spec_id );

wp_set_current_user( 3 );
$reader_pins_after = mcp_call( 'get-tree' );
mcp_assert( $reader_pins_after['pins'] === array( $handbook_id ), '#31 trashed and revoked pages disappear from favorites' );
mcp_assert( count( $reader_pins_after['pinItems'] ) === 1 && $reader_pins_after['pinItems'][0]['id'] === $handbook_id, '#31 pinItems matches reconciled pins' );

// Admin pin remains untouched.
wp_set_current_user( 1 );
$admin_pins_check = mcp_call( 'get-tree' );
mcp_assert( $admin_pins_check['pins'] === array( $roadmap_id ), '#31 admin pins isolated from reader' );
mcp_feature( 31 );

// ---------------------------------------------------------------------------
// #32 — Recently visited pages: order, deduplication, isolation, trash/revoke
// ---------------------------------------------------------------------------
$board_title = 'Board Deck for the workshop on instructor questions, participant communications and operations follow-up before publication';
$board_id    = $nav_page( $board_title, '<p>Board notes.</p>', array( 'post_status' => 'draft' ) );
$temp_id     = $nav_page( 'Temporary Spec', '<p>Will be trashed.</p>' );

$v1 = mcp_call( 'record-page-visit', array( 'pageId' => $handbook_id ) );
mcp_assert( $v1['lastPageId'] === $handbook_id, '#32 lastPageId updates on first visit' );
mcp_assert( $nav_ids( $v1['recents'] ) === array( $handbook_id ), '#32 recents has first page' );

$v2 = mcp_call( 'record-page-visit', array( 'pageId' => $roadmap_id ) );
mcp_assert( $v2['lastPageId'] === $roadmap_id, '#32 lastPageId updates on second visit' );
mcp_assert( $nav_ids( $v2['recents'] ) === array( $roadmap_id, $handbook_id ), '#32 newest visit moves to front' );

// Revisit handbook -> moves back to top without duplicating, even when both visits share the same Unix second (B ID > A ID).
$v3 = mcp_call( 'record-page-visit', array( 'pageId' => $handbook_id ) );
mcp_assert( $v3['lastPageId'] === $handbook_id, '#32 revisit updates lastPageId' );
mcp_assert( $nav_ids( $v3['recents'] ) === array( $handbook_id, $roadmap_id ), '#32 revisit deduplicates and promotes to front' );

// Verify direct REST /tree/visit and MCP record-page-visit agree on same-second A, B, A ordering.
$tie_a = $nav_page( 'Tie Visit A', '<p>First.</p>' );
$tie_b = $nav_page( 'Tie Visit B', '<p>Second.</p>' );
mcp_assert( $tie_b > $tie_a, '#32 second page has higher ID for tie-break regression' );
$rest_a1 = wp_mem_mcp_request( 'POST', '/tree/visit', array( 'pageId' => $tie_a ) );
$rest_b  = wp_mem_mcp_request( 'POST', '/tree/visit', array( 'pageId' => $tie_b ) );
$rest_a2 = wp_mem_mcp_request( 'POST', '/tree/visit', array( 'pageId' => $tie_a ) );
mcp_assert( array_slice( $nav_ids( $rest_a2['recents'] ), 0, 2 ) === array( $tie_a, $tie_b ), '#32 same-second REST A, B, A orders A before B' );
$tree_after_tie = mcp_call( 'get-tree' );
mcp_assert( array_slice( $nav_ids( $tree_after_tie['recents'] ), 0, 2 ) === array( $tie_a, $tie_b ), '#32 get-tree preserves A, B tie order across reload' );

// Reader isolation + denial on inaccessible page + trash/revoke cleanup.
$owner_visit = mcp_call( 'record-page-visit', array( 'pageId' => $board_id ) );
mcp_assert( false === $owner_visit['recents'][0]['hasShares'], '#444 owner sees unshared draft before opening it' );
mcp_assert( false === $owner_visit['recents'][0]['isEmptyDraft'], '#453 populated draft is not marked empty in record-page-visit' );
mcp_assert( false === mcp_call( 'get-document', array( 'pageId' => $board_id ) )['hasShares'], '#445 initial draft response reports no shares' );
$empty_draft      = $nav_page( 'Board Deck alternative', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->', array( 'post_status' => 'draft' ) );
$media_only_draft = $nav_page( 'Board Deck diagram', '<img src="/diagram.png" alt="Plan">', array( 'post_status' => 'draft' ) );
$empty_pub_page   = $nav_page( 'Board Deck published blank', '' );
$empty_priv_page  = $nav_page( 'Board Deck private blank', '', array( 'post_status' => 'private' ) );
$secret_att_id    = wp_insert_attachment(
	array(
		'post_title'     => 'Restricted diagram',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
		'post_parent'    => $secret_id,
	),
	'restricted-diagram.png',
	$secret_id
);
mcp_assert( ! is_wp_error( $secret_att_id ) && $secret_att_id > 0, '#453/#456 fixture private attachment created' );
$restricted_media_draft = $nav_page(
	'Board Deck restricted media',
	'<!-- wp:image {"id":' . (int) $secret_att_id . '} --><figure class="wp-block-image"><img src="/restricted-diagram.png" alt="Private"/></figure><!-- /wp:image -->',
	array( 'post_status' => 'draft' )
);

$drafts = mcp_call( 'search-workspace', array( 'q' => 'Board Deck' ) );
$empty_flags = array_column( $drafts['results'], 'isEmptyDraft', 'pageId' );
mcp_assert( $empty_flags[ $empty_draft ] && false === $empty_flags[ $board_id ], '#446 distinguish blank and populated drafts from search results' );
mcp_assert( false === $empty_flags[ $media_only_draft ] && false === $empty_flags[ $empty_pub_page ] && false === $empty_flags[ $empty_priv_page ], '#446 media-only and non-draft pages stay non-empty in search' );

// #453 / #456: get-tree pages, sections, and recents match search emptiness logic.
mcp_call( 'record-page-visit', array( 'pageId' => $empty_pub_page ) );
mcp_call( 'record-page-visit', array( 'pageId' => $empty_priv_page ) );
mcp_call( 'record-page-visit', array( 'pageId' => $media_only_draft ) );
mcp_call( 'record-page-visit', array( 'pageId' => $restricted_media_draft ) );
$empty_visit = mcp_call( 'record-page-visit', array( 'pageId' => $empty_draft ) );
mcp_assert( true === $empty_visit['recents'][0]['isEmptyDraft'] && false === $empty_visit['recents'][0]['hasShares'], '#453 record-page-visit marks empty draft with sharing status' );
$owner_tree = mcp_call( 'get-tree' );
$owner_page_empty = array_column( $owner_tree['pages'], 'isEmptyDraft', 'id' );
$owner_personal_empty = array_column( $owner_tree['sections']['personal'], 'isEmptyDraft', 'id' );
$owner_recent_empty = array_column( $owner_tree['recents'], 'isEmptyDraft', 'id' );
mcp_assert(
	true === $owner_page_empty[ $empty_draft ]
	&& true === $owner_personal_empty[ $empty_draft ]
	&& false === $owner_page_empty[ $board_id ]
	&& false === $owner_page_empty[ $media_only_draft ]
	&& false === $owner_page_empty[ $restricted_media_draft ]
	&& false === $owner_page_empty[ $empty_pub_page ]
	&& false === $owner_page_empty[ $empty_priv_page ],
	'#456 get-tree pages and sections mark only genuinely empty drafts'
);
mcp_assert(
	true === $owner_recent_empty[ $empty_draft ]
	&& false === $owner_recent_empty[ $board_id ]
	&& false === $owner_recent_empty[ $media_only_draft ]
	&& false === $owner_recent_empty[ $restricted_media_draft ]
	&& false === $owner_recent_empty[ $empty_pub_page ]
	&& false === $owner_recent_empty[ $empty_priv_page ],
	'#453 get-tree recents mark only genuinely empty drafts'
);
// Re-visit $board_id so it stays at index 0 for the #444 sharing assertions below.
mcp_call( 'record-page-visit', array( 'pageId' => $board_id ) );

$board_grant            = $nav_grant( $board_id, 3, 'view' );
$restricted_media_grant = $nav_grant( $restricted_media_draft, 3, 'view' );
mcp_assert( true === mcp_call( 'get-tree' )['recents'][0]['hasShares'], '#444 recent status reflects a new grant without another visit' );
wp_set_current_user( 3 );
mcp_denied( 'record-page-visit', array( 'pageId' => $secret_id ), 403 );
mcp_denied( 'record-page-visit', array( 'pageId' => $empty_draft ), 403 );
$reader_empty_recents = mcp_call( 'get-tree' );
mcp_assert( empty( $reader_empty_recents['recents'] ) && 0 === $reader_empty_recents['lastPageId'], '#32 reader starts with empty recents' );
mcp_assert( ! in_array( $empty_draft, $nav_ids( $reader_empty_recents['pages'] ), true ), '#456 unshared empty draft omitted from reader get-tree' );
$reader_page_empty = array_column( $reader_empty_recents['pages'], 'isEmptyDraft', 'id' );
mcp_assert(
	true === ( $reader_page_empty[ $restricted_media_draft ] ?? null )
	&& false === ( $reader_page_empty[ $board_id ] ?? null )
	&& false === ( $reader_page_empty[ $empty_pub_page ] ?? null ),
	'#456 viewer-filtered block check marks restricted-attachment-only draft empty for reader without leaking attachment'
);

mcp_call( 'record-page-visit', array( 'pageId' => $handbook_id ) );
mcp_call( 'record-page-visit', array( 'pageId' => $temp_id ) );
$reader_restricted_visit = mcp_call( 'record-page-visit', array( 'pageId' => $restricted_media_draft ) );
mcp_assert( true === $reader_restricted_visit['recents'][0]['isEmptyDraft'] && true === $reader_restricted_visit['recents'][0]['hasShares'], '#453 reader record-page-visit marks restricted-attachment-only draft empty and shared' );
$rv = mcp_call( 'record-page-visit', array( 'pageId' => $board_id ) );
mcp_assert( $nav_ids( $rv['recents'] ) === array( $board_id, $restricted_media_draft, $temp_id, $handbook_id ), '#32 reader recents ordered newest-first' );
mcp_assert( empty( mcp_call( 'get-inbox' )['items'] ), '#442 reader has an empty Inbox' );
$recent = mcp_call( 'get-tree' )['recents'][0];
mcp_assert( $rv['recents'][0]['title'] === $board_title && $recent['title'] === $board_title, '#447/#448 visits and tree retain the full title independently of sharing' );
mcp_assert( false === $rv['recents'][0]['isEmptyDraft'] && false === $recent['isEmptyDraft'], '#453 populated shared draft stays non-empty for reader' );
$resumed = mcp_call( 'get-document', array( 'pageId' => $recent['id'] ) );
mcp_assert( $board_id === $resumed['id'] && $recent['hasShares'] && $resumed['hasShares'] && ! $resumed['canEdit'], '#442/#443/#445 resume the shared draft with read-only access' );
$visible_drafts = mcp_call( 'search-workspace', array( 'q' => 'Board Deck' ) );
mcp_assert( in_array( $board_id, $nav_ids( $visible_drafts['results'], 'pageId' ), true ) && ! in_array( $empty_draft, $nav_ids( $visible_drafts['results'], 'pageId' ), true ), '#446 inaccessible empty draft omitted' );

// Share empty draft with reader -> appears as empty in both pages and recents, then vanishes on revoke.
$empty_draft_grant = $nav_grant( $empty_draft, 3, 'view' );
$reader_empty_visit = mcp_call( 'record-page-visit', array( 'pageId' => $empty_draft ) );
mcp_assert( true === $reader_empty_visit['recents'][0]['isEmptyDraft'] && true === $reader_empty_visit['recents'][0]['hasShares'], '#453 granted empty draft exposes isEmptyDraft and hasShares' );
$reader_tree_with_empty = mcp_call( 'get-tree' );
mcp_assert( true === array_column( $reader_tree_with_empty['pages'], 'isEmptyDraft', 'id' )[ $empty_draft ], '#456 granted empty draft exposes isEmptyDraft in get-tree pages' );
mcp_assert( true === array_column( $reader_tree_with_empty['recents'], 'isEmptyDraft', 'id' )[ $empty_draft ], '#453 granted empty draft exposes isEmptyDraft in get-tree recents' );

$nav_revoke( $empty_draft, $empty_draft_grant );
$nav_revoke( $restricted_media_draft, $restricted_media_grant );
$nav_revoke( $board_id, $board_grant );
mcp_denied( 'get-document', array( 'pageId' => $board_id ), 403 );
wp_set_current_user( 1 );
mcp_assert( false === mcp_call( 'get-tree' )['recents'][0]['hasShares'], '#444 last revoked grant returns draft to unshared' );
// Populating the empty draft clears isEmptyDraft in both pages and recents without another visit.
wp_update_post( array( 'ID' => $empty_draft, 'post_content' => '<!-- wp:paragraph --><p>Added instructions.</p><!-- /wp:paragraph -->' ) );
$tree_after_fill = mcp_call( 'get-tree' );
mcp_assert( false === array_column( $tree_after_fill['pages'], 'isEmptyDraft', 'id' )[ $empty_draft ], '#456 populating draft clears isEmptyDraft in get-tree pages' );
mcp_assert( false === array_column( $tree_after_fill['recents'], 'isEmptyDraft', 'id' )[ $empty_draft ], '#453 populating draft clears isEmptyDraft in get-tree recents' );
wp_trash_post( $temp_id );
wp_trash_post( $empty_pub_page );
wp_trash_post( $empty_priv_page );
wp_trash_post( $media_only_draft );
wp_trash_post( $restricted_media_draft );
wp_trash_post( $empty_draft );

wp_set_current_user( 3 );
$reader_recents_after = mcp_call( 'get-tree' );
mcp_assert( $nav_ids( $reader_recents_after['recents'] ) === array( $handbook_id ), '#32 trashed and revoked pages removed from recents' );
mcp_assert( 0 === $reader_recents_after['lastPageId'], '#32 revoked lastPageId cleared' );
mcp_feature( 32 );

// ---------------------------------------------------------------------------
// #33 — Quick capture destinations & note/task capture + reader denial
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$empty_dests = mcp_call( 'list-capture-destinations' );
mcp_assert( $empty_dests['canCreate'] && empty( $empty_dests['databases'] ), '#33 a creator can capture notes before setting up any task databases' );
$capture_help = mcp_call( 'get-workspace-help', array( 'topic' => 'capture' ) );
$capture_text = implode( ' ', $capture_help['topics'][0]['steps'] );
mcp_assert( str_contains( $capture_text, 'Quick capture below Home' ), '#615 creator help locates Quick capture below Home' );
mcp_assert( str_contains( $capture_text, 'draft page under Personal' ) && str_contains( $capture_text, 'can edit the draft' ) && str_contains( $capture_text, 'choose Share' ), '#33 capture help explains where notes go and who can see them' );
mcp_assert( str_contains( $capture_text, 'database you can edit' ) && str_contains( $capture_text, 'New database' ), '#33 capture help explains how to get a task destination' );
mcp_assert( in_array( 'wp-mem/create-database', $capture_help['topics'][0]['registeredAbilities'], true ), '#33 agents can discover how to create a missing task destination' );

$launch_db_res = mcp_call( 'create-database', array( 'title' => 'Q2 Launch', 'visibility' => 'workspace' ) );
$launch_db_id  = (int) $launch_db_res['database']['id'];
mcp_assert( $launch_db_id > 0, 'Q2 Launch database ID must be positive' );

$dests_admin = mcp_call( 'list-capture-destinations' );
mcp_assert( true === $dests_admin['canCreate'], '#33 admin can quick capture' );
mcp_assert( in_array( $launch_db_id, $nav_ids( $dests_admin['databases'] ), true ), '#33 Q2 Launch listed as capture destination' );

// Capture personal draft note.
$cap_note = mcp_call(
	'quick-capture',
	array(
		'kind'            => 'note',
		'title'           => 'Webhook Retries Note',
		'text'            => 'Check backoff timing with platform team.',
		'clientRequestId' => 'note-req-001',
	)
);
mcp_assert( 'note' === $cap_note['kind'] && 'draft' === $cap_note['status'], '#33 captured note saved as draft' );
mcp_assert( 0 === $cap_note['databaseId'], '#33 note has no databaseId' );
mcp_assert( 'draft' === get_post_status( $cap_note['id'] ), '#33 note persisted as draft in DB' );
mcp_assert( get_current_user_id() === mcp_call( 'get-document', array( 'pageId' => $cap_note['id'] ) )['ownerId'], '#20 quick capture credits the creator' );
$note_tree = mcp_call( 'get-tree', array( 'section' => 'personal' ) );
mcp_assert( in_array( $cap_note['id'], $nav_ids( $note_tree['sections']['personal'] ), true ), '#33 default note is listed in Personal' );

// Duplicate clientRequestId returns existing item without duplicating.
$cap_note_dup = mcp_call(
	'quick-capture',
	array(
		'kind'            => 'note',
		'title'           => 'Webhook Retries Note',
		'text'            => 'Check backoff timing with platform team.',
		'clientRequestId' => 'note-req-001',
	)
);
mcp_assert( $cap_note_dup['id'] === $cap_note['id'] && ! empty( $cap_note_dup['duplicate'] ), '#33 clientRequestId deduplicates retries' );

// Capture dated task into Q2 Launch database.
$cap_task = mcp_call(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => 'Finalize DNS cutover',
		'text'       => 'Verify TTL 24 hours ahead.',
		'databaseId' => $launch_db_id,
		'dueDate'    => '2026-06-15',
	)
);
mcp_assert( 'task' === $cap_task['kind'], '#33 captured task kind is task' );
mcp_assert( $cap_task['databaseId'] === $launch_db_id, '#33 task linked to target database' );
mcp_assert( 'To do' === ( $cap_task['fields']['status'] ?? '' ), '#33 task initialized with To do status' );
mcp_assert( '2026-06-15' === ( $cap_task['fields']['due_date'] ?? '' ), '#33 task persisted dueDate' );
mcp_assert( 'private' === $cap_task['status'], '#33 task record saved privately off public frontend' );
mcp_assert( $launch_db_id === (int) get_post_meta( $cap_task['id'], '_wp_mem_db', true ), '#33 task _wp_mem_db meta persisted' );

// Capture text-only note (auto-derives title from first line).
$cap_auto = mcp_call(
	'quick-capture',
	array(
		'kind' => 'note',
		'text' => "Auto titled note\n\nSecond paragraph.",
	)
);
mcp_assert( 'Auto titled note' === $cap_auto['title'] && 'draft' === $cap_auto['status'], '#33 text-only note derives title and stays draft' );

// Invalid quick-capture inputs and forbidden destinations rejected.
mcp_denied( 'quick-capture', array( 'kind' => 'note' ), 400 );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'title' => 'Bad note', 'databaseId' => $launch_db_id ), 400 );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'title' => 'Bad due', 'dueDate' => '2026-06-15' ), 400 );
mcp_denied( 'quick-capture', array( 'kind' => 'task', 'title' => 'Bad date', 'dueDate' => '2026-02-30' ), 400 );
mcp_denied( 'quick-capture', array( 'kind' => 'task', 'title' => 'Not a DB', 'databaseId' => $handbook_id ), 403 );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'title' => 'Missing parent', 'parentId' => 999999 ), 403 );

// Reader cannot capture notes or tasks and sees canCreate=false with no destinations.
wp_set_current_user( 3 );
$dests_reader = mcp_call( 'list-capture-destinations' );
mcp_assert( false === $dests_reader['canCreate'], '#33 reader cannot capture' );
mcp_assert( empty( $dests_reader['databases'] ), '#33 reader sees no capture databases' );
mcp_assert( false === ( $dests_reader['canCreateDatabase'] ?? true ), '#33 (#386) reader cannot create capture database' );
mcp_assert( false === ( $dests_reader['canRequestAccess'] ?? true ), '#33 (#386) reader cannot request capture database access' );
mcp_assert( empty( $dests_reader['readableDatabases'] ?? array() ), '#33 (#386) reader sees no readable capture databases' );
mcp_assert( empty( $dests_reader['people'] ?? array() ), '#33 (#386) reader sees no capture people directory' );
mcp_denied( 'get-document', array( 'pageId' => $cap_note['id'] ), 403 );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'title' => 'Unauthorized Note' ), 403 );
mcp_denied( 'quick-capture', array( 'kind' => 'task', 'title' => 'Unauthorized Task', 'databaseId' => $launch_db_id ), 403 );
mcp_denied( 'request-capture-access', array( 'databaseId' => $launch_db_id ), 403 );
mcp_denied( 'save-capture-draft', array( 'title' => 'Unauthorized Draft' ), 403 );
mcp_denied( 'discard-capture-draft', array(), 403 );
mcp_assert( array_key_exists( 'pendingDraft', $dests_reader ) && null === $dests_reader['pendingDraft'], '#33 (#420) reader sees null pendingDraft' );

// ---------------------------------------------------------------------------
// #33 (#381) — Surface accessible matches & update intentionally without overwrites
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$writer_id = (int) wp_insert_user(
	array(
		'user_login' => 'capture_writer',
		'user_email' => 'capture_writer@example.test',
		'user_pass'  => 'capture-writer-pass-1234',
		'role'       => 'page_writer',
	)
);
mcp_assert( $writer_id > 0, '#33 (#381/#386) created page_writer user' );

$followup_note = mcp_call(
	'quick-capture',
	array(
		'kind'  => 'note',
		'title' => 'Follow up on instructor brief for Sam',
		'text'  => 'Confirm room setup and schedule with Sam.',
	)
);
$shared_brief_id  = $nav_page( 'Shared instructor brief overview', '<p>Shared instructor schedule.</p>' );
$private_brief_id = $nav_page( 'Confidential instructor brief budget', '<p>Private numbers.</p>', array( 'post_status' => 'private' ) );
$private_db_res   = mcp_call( 'create-database', array( 'title' => 'Private Operations', 'visibility' => 'private' ) );
$private_db_id    = (int) $private_db_res['database']['id'];
$private_task     = mcp_call(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => 'Private instructor brief task',
		'text'       => 'Restricted database task.',
		'databaseId' => $private_db_id,
	)
);

// Shorter title + additional details surfaces existing follow-up for admin.
// #381 Draft contents belong in the Abilities request body, never in the URL.
$match_transport = wp_get_ability( 'wp-mem/find-capture-matches' )->get_meta_item( 'annotations' );
mcp_assert( ! $match_transport['readonly'] && $match_transport['idempotent'] && ! $match_transport['destructive'], '#33 (#381) matching uses an idempotent POST for private drafts' );
$matches_admin = mcp_call(
	'find-capture-matches',
	array(
		'kind'  => 'note',
		'title' => 'Instructor brief',
		'text'  => 'Add slide deck link and arrival checklist for Sam.',
	)
);
$matched_followup = null;
foreach ( $matches_admin['matches'] as $candidate ) {
	if ( (int) $candidate['id'] === (int) $followup_note['id'] ) {
		$matched_followup = $candidate;
		break;
	}
}
mcp_assert( null !== $matched_followup, '#33 (#381) find-capture-matches surfaces existing follow-up from shorter title' );
mcp_assert( true === $matched_followup['canEdit'] && '' !== (string) ( $matched_followup['baseVersion'] ?? '' ), '#33 (#381) match includes editability and baseVersion' );

// Intentional update appends details without overwriting title or prior body, and deduplicates retries.
$updated_followup = mcp_call(
	'quick-capture',
	array(
		'kind'            => 'note',
		'targetId'        => $followup_note['id'],
		'baseVersion'     => $matched_followup['baseVersion'],
		'title'           => 'Instructor brief',
		'text'            => 'Add slide deck link and arrival checklist for Sam.',
		'clientRequestId' => 'followup-update-001',
	)
);
mcp_assert( (int) $updated_followup['id'] === (int) $followup_note['id'], '#33 (#381) intentional update modifies existing note ID' );
mcp_assert( true === ( $updated_followup['updated'] ?? false ) && true === ( $updated_followup['appended'] ?? false ), '#33 (#381) response reports intentional append update' );
mcp_assert( 'Follow up on instructor brief for Sam' === $updated_followup['title'], '#33 (#381) existing title preserved when updating with shorter draft title' );
$updated_post = get_post( $followup_note['id'] );
mcp_assert( str_contains( $updated_post->post_content, 'Confirm room setup and schedule with Sam.' ), '#33 (#381) prior body content preserved' );
mcp_assert( str_contains( $updated_post->post_content, 'Add slide deck link and arrival checklist for Sam.' ), '#33 (#381) new follow-up details appended' );

// Duplicate clientRequestId retry must not append a second copy.
$updated_dup = mcp_call(
	'quick-capture',
	array(
		'kind'            => 'note',
		'targetId'        => $followup_note['id'],
		'baseVersion'     => $matched_followup['baseVersion'],
		'title'           => 'Instructor brief',
		'text'            => 'Add slide deck link and arrival checklist for Sam.',
		'clientRequestId' => 'followup-update-001',
	)
);
mcp_assert( ! empty( $updated_dup['duplicate'] ), '#33 (#381) retry of update deduplicated by clientRequestId' );
mcp_assert( 1 === substr_count( get_post( $followup_note['id'] )->post_content, 'Add slide deck link and arrival checklist for Sam.' ), '#33 (#381) retry did not append twice' );

// Stale baseVersion is rejected with HTTP 409 without overwriting concurrent changes.
mcp_denied(
	'quick-capture',
	array(
		'kind'        => 'note',
		'targetId'    => $followup_note['id'],
		'baseVersion' => $matched_followup['baseVersion'],
		'title'       => 'Instructor brief',
		'text'        => 'Stale concurrent edit attempt.',
	),
	409
);
mcp_assert( ! str_contains( get_post( $followup_note['id'] )->post_content, 'Stale concurrent edit attempt.' ), '#33 (#381) 409 conflict leaves target untouched' );

// Invalid update combinations rejected.
mcp_denied(
	'quick-capture',
	array(
		'kind'       => 'task',
		'targetId'   => $followup_note['id'],
		'databaseId' => $launch_db_id,
		'text'       => 'Cannot combine targetId and databaseId.',
	),
	400
);
mcp_denied(
	'quick-capture',
	array(
		'kind'     => 'note',
		'targetId' => $launch_db_id,
		'text'     => 'Cannot target a database post.',
	),
	403
);
mcp_denied(
	'quick-capture',
	array(
		'kind'        => 'note',
		'targetId'    => $followup_note['id'],
		'baseVersion' => $updated_followup['baseVersion'],
		'title'       => 'Instructor brief',
	),
	400
);

// Permission boundaries for page_writer and reader on matching & updating.
wp_set_current_user( $writer_id );
$matches_writer = mcp_call(
	'find-capture-matches',
	array(
		'kind'  => 'note',
		'title' => 'Instructor brief',
		'text'  => 'Room setup and schedule.',
	)
);
$writer_match_ids = $nav_ids( $matches_writer['matches'] );
mcp_assert( in_array( $shared_brief_id, $writer_match_ids, true ), '#33 (#381) writer sees readable shared page match' );
mcp_assert( ! in_array( $followup_note['id'], $writer_match_ids, true ), '#33 (#381) writer cannot see admin personal draft match' );
mcp_assert( ! in_array( $private_brief_id, $writer_match_ids, true ), '#33 (#381) writer cannot see admin private page match' );
mcp_assert( ! in_array( $private_task['id'], $writer_match_ids, true ), '#33 (#381) writer cannot see private database record match' );
foreach ( $matches_writer['matches'] as $candidate ) {
	if ( (int) $candidate['id'] === $shared_brief_id ) {
		mcp_assert( false === $candidate['canEdit'], '#33 (#381) read-only shared page marked canEdit=false for writer' );
	}
}
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'targetId' => $shared_brief_id, 'text' => 'Unauthorized edit.' ), 403 );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'targetId' => $private_brief_id, 'text' => 'Unauthorized private edit.' ), 403 );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'targetId' => $followup_note['id'], 'text' => 'Unauthorized draft edit.' ), 403 );

wp_set_current_user( 3 );
$matches_reader = mcp_call( 'find-capture-matches', array( 'kind' => 'note', 'title' => 'Instructor brief' ) );
$reader_match_ids = $nav_ids( $matches_reader['matches'] );
mcp_assert( in_array( $shared_brief_id, $reader_match_ids, true ), '#33 (#381) reader sees readable shared page in matches' );
mcp_assert( ! in_array( $private_brief_id, $reader_match_ids, true ) && ! in_array( $followup_note['id'], $reader_match_ids, true ), '#33 (#381) reader never sees private or draft matches' );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'targetId' => $shared_brief_id, 'text' => 'Subscriber cannot update.' ), 403 );

// ---------------------------------------------------------------------------
// #33 (#386) — Task owner assignment, direct DB setup & access request workflow
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$dests_admin_full = mcp_call( 'list-capture-destinations' );
mcp_assert( true === ( $dests_admin_full['canCreateDatabase'] ?? false ), '#33 (#386) admin can create capture database' );
mcp_assert( ! empty( $dests_admin_full['people'] ), '#33 (#386) capture destinations include people for task owner' );

$owned_task = mcp_call(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => 'Assign workshop facilitator',
		'text'       => 'Confirm owner and schedule.',
		'databaseId' => $launch_db_id,
		'ownerId'    => 2,
		'dueDate'    => '2026-07-10',
	)
);
mcp_assert( 2 === (int) ( $owned_task['ownerId'] ?? 0 ), '#33 (#386) task capture returns ownerId' );
$owned_record = mcp_call( 'get-record', array( 'databaseId' => $launch_db_id, 'recordId' => $owned_task['id'] ) );
mcp_assert( 2 === (int) ( $owned_record['record']['fields']['owner'] ?? 0 ), '#33 (#386) task owner persisted on database record' );
mcp_assert( '2026-07-10' === ( $owned_record['record']['fields']['due_date'] ?? '' ), '#33 (#386) task due_date persisted on database record' );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'title' => 'Note owner invalid', 'ownerId' => 2 ), 400 );
mcp_denied( 'quick-capture', array( 'kind' => 'task', 'title' => 'Unknown owner', 'databaseId' => $launch_db_id, 'ownerId' => 999999 ), 400 );

// page_writer sees workspace DB as readable-only (not editable) and cannot see private DB.
wp_set_current_user( $writer_id );
$dests_writer = mcp_call( 'list-capture-destinations' );
mcp_assert( true === $dests_writer['canCreate'], '#33 (#386) page_writer can quick capture' );
mcp_assert( true === ( $dests_writer['canCreateDatabase'] ?? false ), '#33 (#386) page_writer can create own task database' );
mcp_assert( true === ( $dests_writer['canRequestAccess'] ?? false ), '#33 (#386) page_writer can request access' );
mcp_assert( empty( $dests_writer['databases'] ), '#33 (#386) page_writer has no editable database yet' );
mcp_assert( in_array( $launch_db_id, $nav_ids( $dests_writer['readableDatabases'] ?? array() ), true ), '#33 (#386) page_writer sees readable workspace DB for access request' );
mcp_assert( ! in_array( $private_db_id, $nav_ids( $dests_writer['readableDatabases'] ?? array() ), true ), '#33 (#386) private DB hidden from readableDatabases' );

// Denied access requests on private DB or non-DB post.
mcp_denied( 'request-capture-access', array( 'databaseId' => $private_db_id, 'note' => 'Probe private DB' ), 403 );
mcp_denied( 'request-capture-access', array( 'databaseId' => $handbook_id, 'note' => 'Not a DB' ), 403 );

// Valid access request notifies admin in Inbox and mail, and deduplicates repeats.
$mailbox_path = getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl';
$mail_before  = is_file( $mailbox_path ) ? count( file( $mailbox_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) : 0;
$req_res      = mcp_call(
	'request-capture-access',
	array(
		'databaseId' => $launch_db_id,
		'note'       => 'Need edit access to add workshop tasks.',
	)
);
mcp_assert( true === ( $req_res['ok'] ?? false ) && false === ( $req_res['duplicate'] ?? true ), '#33 (#386) access request created' );
mcp_assert( (int) ( $req_res['notifiedCount'] ?? 0 ) >= 1, '#33 (#386) access request notified administrator' );
$req_dup = mcp_call(
	'request-capture-access',
	array(
		'databaseId' => $launch_db_id,
		'note'       => 'Repeat request.',
	)
);
mcp_assert( true === ( $req_dup['duplicate'] ?? false ) && 0 === (int) ( $req_dup['notifiedCount'] ?? -1 ), '#33 (#386) duplicate access request does not spam notifications' );
$mail_after = is_file( $mailbox_path ) ? file( $mailbox_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
mcp_assert( count( $mail_after ) > $mail_before, '#33 (#386) access request sent notification email to admin' );

$dests_writer_pending = mcp_call( 'list-capture-destinations' );
mcp_assert( count( $dests_writer_pending['pendingRequests'] ?? array() ) >= 1, '#33 (#386) pending access request visible to requester' );

// Admin sees access request in Inbox, can mark it read, and grants edit access.
wp_set_current_user( 1 );
$admin_inbox = mcp_call( 'get-inbox' );
$req_inbox_item = null;
foreach ( $admin_inbox['items'] as $inbox_item ) {
	if ( (int) ( $inbox_item['pageId'] ?? 0 ) === $launch_db_id && str_contains( (string) ( $inbox_item['message'] ?? '' ), 'edit access' ) ) {
		$req_inbox_item = $inbox_item;
		break;
	}
}
mcp_assert( null !== $req_inbox_item, '#33 (#386) admin receives access request in workspace Inbox' );
mcp_call( 'mark-inbox-read', array( 'id' => $req_inbox_item['id'], 'read' => true ) );
$nav_grant( $launch_db_id, $writer_id, 'edit' );

// After grant, page_writer sees Q2 Launch as editable, pending request clears, and task capture succeeds.
wp_set_current_user( $writer_id );
$dests_writer_granted = mcp_call( 'list-capture-destinations' );
mcp_assert( in_array( $launch_db_id, $nav_ids( $dests_writer_granted['databases'] ), true ), '#33 (#386) granted DB moves into editable databases' );
mcp_assert( ! in_array( $launch_db_id, $nav_ids( $dests_writer_granted['readableDatabases'] ?? array() ), true ), '#33 (#386) granted DB leaves readableDatabases' );
mcp_assert( empty( $dests_writer_granted['pendingRequests'] ?? array() ), '#33 (#386) fulfilled pending request clears automatically' );
mcp_denied( 'request-capture-access', array( 'databaseId' => $launch_db_id ), 400 );

$writer_task = mcp_call(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => 'Check projector cables',
		'text'       => 'Test HDMI adapter.',
		'databaseId' => $launch_db_id,
		'ownerId'    => $writer_id,
		'dueDate'    => '2026-07-12',
	)
);
mcp_assert( $writer_task['databaseId'] === $launch_db_id && (int) $writer_task['ownerId'] === $writer_id, '#33 (#386) writer resumes task capture after grant' );

// Writer can also request a new task database (without databaseId) and create a new task database directly.
$general_req = mcp_call( 'request-capture-access', array( 'note' => 'Please set up a shared workshop task database.' ) );
mcp_assert( true === ( $general_req['ok'] ?? false ) && 0 === (int) ( $general_req['request']['databaseId'] ?? -1 ), '#33 (#386) general task database request recorded' );
mcp_assert( (int) ( $general_req['notifiedCount'] ?? 0 ) >= 1, '#33 (#386) general task database request notifies administrator' );

// Grant edit on shared brief -> writer can intentionally append -> revoke -> denied 403.
wp_set_current_user( 1 );
$general_inbox = mcp_call( 'get-inbox' );
$general_inbox_item = null;
foreach ( $general_inbox['items'] as $inbox_item ) {
	if ( 'databases' === ( $inbox_item['route']['view'] ?? '' ) && str_contains( (string) ( $inbox_item['message'] ?? '' ), 'task database' ) ) {
		$general_inbox_item = $inbox_item;
		break;
	}
}
mcp_assert( null !== $general_inbox_item, '#33 (#386) admin receives general task database request in Inbox' );
mcp_call( 'mark-inbox-read', array( 'id' => $general_inbox_item['id'], 'read' => true ) );

// Intentional update on an existing database task record preserves status, prior body, and updates owner/dueDate cleanly.
$capture_schema = wp_mem_databases_get_schema( $launch_db_id );
$capture_schema[] = array( 'id' => 'reference', 'name' => 'Reference', 'type' => 'relation', 'targetDb' => $launch_db_id );
update_post_meta( $launch_db_id, '_wp_mem_db_schema', $capture_schema );
$capture_fields = get_post_meta( $owned_task['id'], '_wp_mem_fields', true );
$capture_fields['reference'] = array( $private_brief_id ); // Not a visible target in the related database.
$capture_fields['notes'] = 'Folder\\instructions';
update_post_meta( $owned_task['id'], '_wp_mem_fields', wp_slash( $capture_fields ) );
$task_matches = mcp_call( 'find-capture-matches', array( 'kind' => 'task', 'title' => 'workshop facilitator', 'databaseId' => $launch_db_id ) );
$matched_task = null;
foreach ( $task_matches['matches'] as $candidate ) {
	if ( (int) $candidate['id'] === (int) $owned_task['id'] ) {
		$matched_task = $candidate;
		break;
	}
}
mcp_assert( null !== $matched_task && 'record' === $matched_task['type'], '#33 (#381) find-capture-matches surfaces accessible database task records' );
mcp_assert( empty( $matched_task['fields']['reference'] ), '#33 (#381) matches omit unavailable relation IDs' );
mcp_denied( 'quick-capture', array( 'kind' => 'task', 'targetId' => $owned_task['id'], 'text' => 'Missing concurrency token' ), 400 );
$updated_task = mcp_call(
	'quick-capture',
	array(
		'kind'        => 'task',
		'targetId'    => $owned_task['id'],
		'baseVersion' => $matched_task['baseVersion'],
		'title'       => 'Workshop facilitator',
		'text'        => 'Confirm backup co-facilitator.',
		'dueDate'     => '2026-07-15',
	)
);
mcp_assert( true === ( $updated_task['updated'] ?? false ) && 'To do' === ( $updated_task['fields']['status'] ?? '' ), '#33 (#381) updating database task preserves existing status' );
mcp_assert( empty( $updated_task['fields']['reference'] ), '#33 (#381) append response omits unavailable relation IDs' );
$stored_task_fields = get_post_meta( $owned_task['id'], '_wp_mem_fields', true );
mcp_assert( $stored_task_fields['reference'] === $capture_fields['reference'] && $stored_task_fields['notes'] === $capture_fields['notes'], '#33 (#381) updating a task leaves unrelated stored values intact' );
mcp_assert( 2 === (int) ( $updated_task['ownerId'] ?? 0 ) && '2026-07-15' === ( $updated_task['fields']['due_date'] ?? '' ), '#33 (#381/#386) updating database task preserves owner and applies dueDate' );
$task_post = get_post( $owned_task['id'] );
mcp_assert( str_contains( $task_post->post_content, 'Confirm owner and schedule.' ) && str_contains( $task_post->post_content, 'Confirm backup co-facilitator.' ), '#33 (#381) updating database task appends without overwriting body' );

$shared_grant_id = $nav_grant( $shared_brief_id, $writer_id, 'edit' );
wp_set_current_user( $writer_id );
$writer_edit_matches = mcp_call( 'find-capture-matches', array( 'kind' => 'note', 'title' => 'Shared instructor brief' ) );
$shared_match_after  = null;
foreach ( $writer_edit_matches['matches'] as $candidate ) {
	if ( (int) $candidate['id'] === $shared_brief_id ) {
		$shared_match_after = $candidate;
		break;
	}
}
mcp_assert( null !== $shared_match_after && true === $shared_match_after['canEdit'], '#33 (#381) sharing edit grant flips match canEdit to true' );
$writer_append = mcp_call(
	'quick-capture',
	array(
		'kind'        => 'note',
		'targetId'    => $shared_brief_id,
		'baseVersion' => $shared_match_after['baseVersion'],
		'title'       => 'Instructor brief',
		'text'        => 'Collaborator schedule note.',
	)
);
mcp_assert( true === ( $writer_append['updated'] ?? false ), '#33 (#381) writer with edit grant can intentionally append to shared page' );
$nav_revoke( $shared_brief_id, $shared_grant_id );
wp_set_current_user( $writer_id );
mcp_denied( 'quick-capture', array( 'kind' => 'note', 'targetId' => $shared_brief_id, 'text' => 'After revoke.' ), 403 );

$writer_db_res = mcp_call( 'create-database', array( 'title' => 'Writer Prep Tasks' ) );
$writer_db_id  = (int) $writer_db_res['database']['id'];
$dests_writer_new_db = mcp_call( 'list-capture-destinations' );
mcp_assert( in_array( $writer_db_id, $nav_ids( $dests_writer_new_db['databases'] ), true ), '#33 (#386) newly created database immediately available for task capture' );

// ---------------------------------------------------------------------------
// #33 (#420) — Private pending task draft resume/discard + fresh access request after grant/revoke
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$prep_420_res = mcp_call( 'create-database', array( 'title' => 'Equipment Prep 420', 'visibility' => 'workspace' ) );
$prep_420_id  = (int) $prep_420_res['database']['id'];
mcp_assert( $prep_420_id > 0, '#33 (#420) created workspace database for grant/revoke cycle' );

// Writer validates and saves a private pending task draft, checks isolation, and verifies discard.
wp_set_current_user( $writer_id );
mcp_denied( 'save-capture-draft', array( 'title' => '   ', 'text' => '' ), 400 );
mcp_denied( 'save-capture-draft', array( 'title' => 'Bad owner', 'ownerId' => 999999 ), 400 );
mcp_denied( 'save-capture-draft', array( 'title' => 'Bad date', 'dueDate' => '2027-02-30' ), 400 );
mcp_denied( 'save-capture-draft', array( 'title' => 'Private DB', 'databaseId' => $private_db_id ), 403 );
mcp_denied( 'save-capture-draft', array( 'title' => 'Scope override', 'userId' => 1 ), 400 );
$rest_scope_err = wp_mem_mcp_request( 'POST', '/capture/draft', array( 'title' => 'Scope override', 'userId' => 1 ) );
mcp_assert( is_wp_error( $rest_scope_err ) && 400 === (int) ( $rest_scope_err->get_error_data()['status'] ?? 0 ), '#33 (#420) direct REST rejects userId override on /capture/draft' );
$rest_blog_err = wp_mem_mcp_request( 'DELETE', '/capture/draft', array( 'blogId' => 2 ) );
mcp_assert( is_wp_error( $rest_blog_err ) && 400 === (int) ( $rest_blog_err->get_error_data()['status'] ?? 0 ), '#33 (#420) direct REST rejects blogId override on DELETE /capture/draft' );

$saved_draft_1 = mcp_call(
	'save-capture-draft',
	array(
		'title'      => 'Inspect AV cables',
		'text'       => 'Check AV\HDMI and power adapters.',
		'ownerId'    => $writer_id,
		'dueDate'    => '2027-02-15',
		'databaseId' => $prep_420_id,
	)
);
mcp_assert( true === ( $saved_draft_1['ok'] ?? false ) && 'Inspect AV cables' === ( $saved_draft_1['draft']['title'] ?? '' ), '#33 (#420) save-capture-draft persists private task draft' );

$dests_420_draft = mcp_call( 'list-capture-destinations' );
mcp_assert(
	'Inspect AV cables' === ( $dests_420_draft['pendingDraft']['title'] ?? '' )
	&& 'Check AV\HDMI and power adapters.' === ( $dests_420_draft['pendingDraft']['text'] ?? '' )
	&& $writer_id === (int) ( $dests_420_draft['pendingDraft']['ownerId'] ?? 0 )
	&& '2027-02-15' === ( $dests_420_draft['pendingDraft']['dueDate'] ?? '' )
	&& $prep_420_id === (int) ( $dests_420_draft['pendingDraft']['databaseId'] ?? 0 ),
	'#33 (#420) list-capture-destinations returns author private pendingDraft'
);

// Other accounts (admin manager and reader) cannot read writer private draft.
wp_set_current_user( 1 );
$admin_dests_420 = mcp_call( 'list-capture-destinations' );
mcp_assert( array_key_exists( 'pendingDraft', $admin_dests_420 ) && null === $admin_dests_420['pendingDraft'], '#33 (#420) manager cannot read requester private pendingDraft' );
wp_set_current_user( 3 );
$reader_dests_420 = mcp_call( 'list-capture-destinations' );
mcp_assert( array_key_exists( 'pendingDraft', $reader_dests_420 ) && null === $reader_dests_420['pendingDraft'], '#33 (#420) reader cannot read requester private pendingDraft' );

// Discard clears the private draft idempotently.
wp_set_current_user( $writer_id );
$discard_1 = mcp_call( 'discard-capture-draft' );
mcp_assert( true === ( $discard_1['ok'] ?? false ) && true === ( $discard_1['discarded'] ?? false ), '#33 (#420) discard-capture-draft removes saved draft' );
$dests_after_discard = mcp_call( 'list-capture-destinations' );
mcp_assert( array_key_exists( 'pendingDraft', $dests_after_discard ) && null === $dests_after_discard['pendingDraft'], '#33 (#420) list-capture-destinations shows null pendingDraft after discard' );
$discard_2 = mcp_call( 'discard-capture-draft' );
mcp_assert( true === ( $discard_2['ok'] ?? false ) && false === ( $discard_2['discarded'] ?? true ), '#33 (#420) second discard-capture-draft is idempotent' );

// Save draft again, request access, verify no leak and duplicate suppression while live pending.
mcp_call(
	'save-capture-draft',
	array(
		'title'      => 'Inspect AV cables',
		'text'       => 'Check AV\HDMI and power adapters.',
		'ownerId'    => $writer_id,
		'dueDate'    => '2027-02-15',
		'databaseId' => $prep_420_id,
	)
);
$mail_before_420 = is_file( $mailbox_path ) ? count( file( $mailbox_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) : 0;
$req_420_first   = mcp_call(
	'request-capture-access',
	array(
		'databaseId' => $prep_420_id,
		'note'       => 'Need access to log AV tasks.',
	)
);
mcp_assert( false === ( $req_420_first['duplicate'] ?? true ) && 1 === (int) ( $req_420_first['notifiedCount'] ?? 0 ), '#33 (#420) first access request notifies manager once' );
$mail_after_req1_420 = is_file( $mailbox_path ) ? file( $mailbox_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
mcp_assert( count( $mail_after_req1_420 ) === $mail_before_420 + 1, '#33 (#420) first request sends exactly one manager email' );
mcp_assert( false === strpos( implode( "\n", $mail_after_req1_420 ), 'Inspect AV cables' ), '#33 (#420) access request email never leaks private draft title' );
mcp_assert( false === strpos( wp_json_encode( get_option( 'wp_mem_capture_access_requests', array() ) ), 'Inspect AV cables' ), '#33 (#420) access request option stays separate from private draft' );

$req_420_dup = mcp_call( 'request-capture-access', array( 'databaseId' => $prep_420_id, 'note' => 'Retry while live.' ) );
mcp_assert( true === ( $req_420_dup['duplicate'] ?? false ) && 0 === (int) ( $req_420_dup['notifiedCount'] ?? -1 ), '#33 (#420) retry of live pending request sends no duplicate' );
$mail_after_dup_420 = is_file( $mailbox_path ) ? count( file( $mailbox_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) : 0;
mcp_assert( $mail_after_dup_420 === $mail_before_420 + 1, '#33 (#420) duplicate retry sends no extra email' );

wp_set_current_user( 1 );
$admin_inbox_420_1 = mcp_call( 'get-inbox' );
$inbox_420_count_1 = count(
	array_filter(
		$admin_inbox_420_1['items'],
		static fn( $item ) => (int) ( $item['pageId'] ?? 0 ) === $prep_420_id
	)
);
mcp_assert( 1 === $inbox_420_count_1, '#33 (#420) manager inbox receives exactly one notification for first request' );
mcp_assert( false === strpos( wp_json_encode( $admin_inbox_420_1 ), 'Inspect AV cables' ), '#33 (#420) manager inbox never leaks private task draft' );

// Grant edit access then immediately revoke it without writer polling in between.
$grant_420_1 = $nav_grant( $prep_420_id, $writer_id, 'edit' );
$nav_revoke( $prep_420_id, $grant_420_1 );

// After revocation: task capture is denied (403), no stale pending request resurfaces, and private draft survives.
wp_set_current_user( $writer_id );
mcp_denied(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => 'Inspect AV cables',
		'databaseId' => $prep_420_id,
	),
	403
);
$dests_after_revoke_420 = mcp_call( 'list-capture-destinations' );
$stale_420_pending      = array_filter(
	$dests_after_revoke_420['pendingRequests'] ?? array(),
	static fn( $r ) => (int) ( $r['databaseId'] ?? 0 ) === $prep_420_id
);
mcp_assert( empty( $stale_420_pending ), '#33 (#420) revoked grant does not resurrect fulfilled request as pending' );
mcp_assert( 'Inspect AV cables' === ( $dests_after_revoke_420['pendingDraft']['title'] ?? '' ), '#33 (#420) failed save after revocation preserves private pendingDraft' );

// Fresh access request after revocation is NOT treated as duplicate and notifies manager once.
$req_420_second = mcp_call(
	'request-capture-access',
	array(
		'databaseId' => $prep_420_id,
		'note'       => 'Need access restored for AV prep.',
	)
);
mcp_assert( false === ( $req_420_second['duplicate'] ?? true ) && 1 === (int) ( $req_420_second['notifiedCount'] ?? 0 ), '#33 (#420) request after grant and revocation is treated as fresh' );
mcp_assert( ( $req_420_second['request']['id'] ?? '' ) !== ( $req_420_first['request']['id'] ?? '' ), '#33 (#420) fresh request gets a distinct request ID' );
$mail_after_req2_420 = is_file( $mailbox_path ) ? count( file( $mailbox_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) : 0;
mcp_assert( $mail_after_req2_420 === $mail_before_420 + 2, '#33 (#420) fresh request sends one new manager email' );

$req_420_second_dup = mcp_call( 'request-capture-access', array( 'databaseId' => $prep_420_id, 'note' => 'Retry second.' ) );
mcp_assert( true === ( $req_420_second_dup['duplicate'] ?? false ) && 0 === (int) ( $req_420_second_dup['notifiedCount'] ?? -1 ), '#33 (#420) retrying second live request deduplicates again' );

wp_set_current_user( 1 );
$admin_inbox_420_2 = mcp_call( 'get-inbox' );
$inbox_420_count_2 = count(
	array_filter(
		$admin_inbox_420_2['items'],
		static fn( $item ) => (int) ( $item['pageId'] ?? 0 ) === $prep_420_id
	)
);
mcp_assert( 2 === $inbox_420_count_2, '#33 (#420) manager inbox receives exactly one new notification for fresh request' );

// Second grant allows resuming pendingDraft, saving one task with all fields, and clearing pendingDraft.
$grant_420_2 = $nav_grant( $prep_420_id, $writer_id, 'edit' );
wp_set_current_user( $writer_id );
$dests_before_save_420 = mcp_call( 'list-capture-destinations' );
mcp_assert( in_array( $prep_420_id, $nav_ids( $dests_before_save_420['databases'] ), true ), '#33 (#420) re-granted database is editable' );
$resumed_420 = $dests_before_save_420['pendingDraft'];
mcp_assert( is_array( $resumed_420 ) && 'Inspect AV cables' === $resumed_420['title'], '#33 (#420) private pendingDraft remains ready to resume after second grant' );

$saved_task_420 = mcp_call(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => $resumed_420['title'],
		'text'       => $resumed_420['text'],
		'databaseId' => $prep_420_id,
		'ownerId'    => $resumed_420['ownerId'],
		'dueDate'    => $resumed_420['dueDate'],
	)
);
mcp_assert( $saved_task_420['databaseId'] === $prep_420_id && $writer_id === (int) $saved_task_420['ownerId'], '#33 (#420) resumed draft saves into re-granted database' );
$saved_rec_420 = mcp_call( 'get-record', array( 'databaseId' => $prep_420_id, 'recordId' => $saved_task_420['id'] ) );
mcp_assert(
	'Inspect AV cables' === ( $saved_rec_420['record']['title'] ?? '' )
	&& $writer_id === (int) ( $saved_rec_420['record']['fields']['owner'] ?? 0 )
	&& '2027-02-15' === ( $saved_rec_420['record']['fields']['due_date'] ?? '' ),
	'#33 (#420) saved task record preserves title, owner, and due date'
);
$dests_after_save_420 = mcp_call( 'list-capture-destinations' );
mcp_assert( array_key_exists( 'pendingDraft', $dests_after_save_420 ) && null === $dests_after_save_420['pendingDraft'], '#33 (#420) saving task clears private pendingDraft automatically' );
$nav_revoke( $prep_420_id, $grant_420_2 );

wp_set_current_user( 1 );
mcp_feature( 33 );

// ---------------------------------------------------------------------------
// #35 & #36 — Cross-workspace search, permissions, and combined filters
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$pub_mig_id    = $nav_page( 'Public Migration Guide', '<p>Public migration steps.</p>', array( 'post_date' => '2026-04-10 10:00:00', 'post_date_gmt' => '2026-04-10 10:00:00' ) );
$priv_mig_id   = $nav_page( 'Executive Migration Plan', '<p>Confidential migration budget.</p>', array( 'post_status' => 'private' ) );
$editor_mig_id = $nav_page( 'Editor Migration Checklist', '<p>Migration checklist by editor.</p>', array( 'post_author' => 2, 'post_date' => '2026-04-20 10:00:00', 'post_date_gmt' => '2026-04-20 10:00:00' ) );

// Force distinct modified timestamps so date-range filter tests are deterministic.
global $wpdb;
$wpdb->update(
	$wpdb->posts,
	array( 'post_modified' => '2026-04-10 10:00:00', 'post_modified_gmt' => '2026-04-10 10:00:00' ),
	array( 'ID' => $pub_mig_id )
);
$wpdb->update(
	$wpdb->posts,
	array( 'post_modified' => '2026-04-20 10:00:00', 'post_modified_gmt' => '2026-04-20 10:00:00' ),
	array( 'ID' => $editor_mig_id )
);
clean_post_cache( $pub_mig_id );
clean_post_cache( $editor_mig_id );

// Approved public comment by editor on public page, plus private editorial note on public page, plus comment on private page.
$pub_comment_id = wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_mig_id,
		'user_id'          => 2,
		'comment_author'   => 'editor',
		'comment_content'  => 'Rollback plan for the migration window.',
		'comment_approved' => 1,
		'comment_date'     => '2026-04-12 10:00:00',
		'comment_date_gmt' => '2026-04-12 10:00:00',
	)
);
$priv_note_comment_id = wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_mig_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_type'     => 'wp_mem_note',
		'comment_content'  => 'Internal editorial migration secret note.',
		'comment_approved' => 1,
	)
);
$secret_comment_id = wp_insert_comment(
	array(
		'comment_post_ID'  => $priv_mig_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Secret migration approval details.',
		'comment_approved' => 1,
	)
);

// Create a database record matching "migration".
$mig_task = mcp_call(
	'quick-capture',
	array(
		'kind'       => 'task',
		'title'      => 'Cutover Migration Runbook',
		'text'       => 'Verify migration metrics before switching traffic.',
		'databaseId' => $launch_db_id,
	)
);
$wpdb->update(
	$wpdb->posts,
	array( 'post_modified' => '2026-04-15 10:00:00', 'post_modified_gmt' => '2026-04-15 10:00:00' ),
	array( 'ID' => $mig_task['id'] )
);
clean_post_cache( $mig_task['id'] );

// Admin search finds page, private page, comment, editorial note, and database record.
$pub_reply_id = wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_mig_id,
		'comment_parent'   => $pub_comment_id,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Migration reply referencing [[page:' . $priv_mig_id . ']].',
		'comment_approved' => 1,
		'comment_date'     => '2026-04-18 10:00:00',
		'comment_date_gmt' => '2026-04-18 10:00:00',
	)
);
update_comment_meta(
	$pub_reply_id,
	'_wp_mem_mentions',
	array( array( 'type' => 'page', 'id' => $priv_mig_id ) )
);
// A restored private comment may use the standard WordPress comment type.
$restricted_reply = wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_mig_id,
		'comment_parent'   => $pub_comment_id,
		'user_id'          => 1,
		'comment_content'  => 'Editor-only migration decision.',
		'comment_approved' => 1,
	)
);
update_comment_meta( $restricted_reply, '_wp_mem_private', '1' );

$admin_search = mcp_call( 'search-workspace', array( 'q' => 'migration' ) );
$admin_result_ids = array_column( $admin_search['results'], 'id' );
$admin_by_id      = array_column( $admin_search['results'], null, 'id' );
mcp_assert( in_array( 'page:' . $pub_mig_id, $admin_result_ids, true ), '#35 admin search finds public page' );
mcp_assert( in_array( 'page:' . $priv_mig_id, $admin_result_ids, true ), '#35 admin search finds private page' );
mcp_assert( in_array( 'comment:' . $pub_comment_id, $admin_result_ids, true ), '#35 admin search finds comment' );
mcp_assert( in_array( 'comment:' . $pub_reply_id, $admin_result_ids, true ), '#35 admin search finds nested reply comment' );
mcp_assert( in_array( 'record:' . $mig_task['id'], $admin_result_ids, true ), '#35 admin search finds database record' );
mcp_assert(
	array( 'scope' => 'comment', 'threadId' => (string) $pub_comment_id ) === ( $admin_by_id[ 'comment:' . $pub_comment_id ]['route']['discussion'] ?? null ),
	'#35 public comment search result includes route.discussion target'
);
mcp_assert(
	array( 'scope' => 'comment', 'threadId' => (string) $pub_reply_id ) === ( $admin_by_id[ 'comment:' . $pub_reply_id ]['route']['discussion'] ?? null ),
	'#35 nested reply search result includes exact reply route.discussion target'
);
mcp_assert( ! isset( $admin_by_id[ 'page:' . $pub_mig_id ]['route']['discussion'] ), '#35 page result omits route.discussion' );
mcp_assert( ! isset( $admin_by_id[ 'record:' . $mig_task['id'] ]['route']['discussion'] ), '#35 record result omits route.discussion' );
mcp_assert( ! isset( $admin_by_id[ 'comment:' . $priv_note_comment_id ]['route']['discussion'] ), '#35 legacy private note comment omits public route.discussion' );

// Agents can open the matched comment and reply in context via get-discussions, while databases are rejected.
$admin_discussions = mcp_call( 'get-discussions', array( 'pageId' => $pub_mig_id ) );
$root_node         = null;
foreach ( $admin_discussions['comments'] as $node ) {
	if ( (int) $node['id'] === (int) $pub_comment_id ) {
		$root_node = $node;
		break;
	}
}
mcp_assert( is_array( $root_node ), '#35 get-discussions locates matched root comment' );
mcp_assert( in_array( (int) $restricted_reply, $nav_ids( $root_node['replies'] ), true ), '#35 editors can read marked private replies' );
mcp_assert(
	in_array( (int) $pub_reply_id, array_map( 'intval', array_column( $root_node['replies'], 'id' ) ), true ),
	'#35 get-discussions locates matched reply inside parent thread'
);
mcp_denied( 'get-discussions', array( 'pageId' => $launch_db_id ), 403 );

// Reader search sees only public page + approved public comment/reply (with private mention masked); no private page, no private record, no editorial note, no secret comment.
wp_set_current_user( 3 );
$reader_search = mcp_call( 'search-workspace', array( 'q' => 'migration' ) );
$reader_result_ids = array_column( $reader_search['results'], 'id' );
$reader_by_id      = array_column( $reader_search['results'], null, 'id' );
$reader_json       = wp_json_encode( $reader_search );
mcp_assert( in_array( 'page:' . $pub_mig_id, $reader_result_ids, true ), '#35 reader search finds public page' );
mcp_assert( in_array( 'comment:' . $pub_comment_id, $reader_result_ids, true ), '#35 reader search finds public comment' );
mcp_assert( in_array( 'comment:' . $pub_reply_id, $reader_result_ids, true ), '#35 reader search finds public reply' );
mcp_assert(
	false !== strpos( (string) ( $reader_by_id[ 'comment:' . $pub_reply_id ]['snippet'] ?? '' ), 'Private page' ),
	'#35 reader comment snippet masks private page mention'
);
mcp_assert( ! in_array( 'page:' . $priv_mig_id, $reader_result_ids, true ), '#35 reader search omits private page' );
mcp_assert( ! in_array( 'comment:' . $priv_note_comment_id, $reader_result_ids, true ), '#35 reader search omits private editorial note' );
mcp_assert( ! in_array( 'comment:' . $secret_comment_id, $reader_result_ids, true ), '#35 reader search omits comment on private page' );
mcp_assert( ! in_array( 'record:' . $mig_task['id'], $reader_result_ids, true ), '#35 reader search omits private record' );
mcp_assert( false === stripos( $reader_json, 'Executive Migration Plan' ), '#35 no private title disclosure' );
mcp_assert( false === stripos( $reader_json, 'editorial migration secret' ), '#35 no editorial note snippet disclosure' );

$reader_discussions = mcp_call( 'get-discussions', array( 'pageId' => $pub_mig_id ) );
mcp_assert( ! isset( $reader_by_id[ 'comment:' . $restricted_reply ] ), '#35 search excludes marked private replies' );
mcp_assert( false === strpos( wp_json_encode( $reader_discussions ), 'Editor-only migration decision.' ), '#35 opening the public match excludes marked private replies' );
mcp_assert( false === stripos( wp_json_encode( $reader_discussions ), 'Executive Migration Plan' ), '#35 reader get-discussions omits inaccessible page mention title' );
mcp_assert( empty( $reader_discussions['notes'] ), '#35 reader get-discussions omits private editorial notes' );
mcp_denied( 'get-discussions', array( 'pageId' => $priv_mig_id ), 403 );

// #35 (#454) Search results expose actual sharing state (hasShares, visibility) matching Recent/Document without identity leaks.
wp_set_current_user( 1 );
$search_ability_schema = wp_get_ability( 'wp-mem/search-workspace' )->get_output_schema();
$search_item_props     = $search_ability_schema['properties']['results']['items']['properties'] ?? array();
mcp_assert( isset( $search_item_props['hasShares'], $search_item_props['visibility'] ), '#35 (#454) search-workspace output schema advertises hasShares and visibility' );

$handoff_454_id = $nav_page(
	'Workshop454 Handoff Draft',
	'<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->',
	array( 'post_status' => 'draft' )
);
$internal_454_id = $nav_page(
	'Workshop454 Internal Guide',
	'<p>Internal copy for site members.</p>',
	array(
		'post_status' => 'private',
		'meta_input'  => array( '_wp_mem_audience' => 'internal' ),
	)
);
$post_454_id = $nav_page(
	'Workshop454 Draft Post',
	'<p>Internal post draft.</p>',
	array(
		'post_type'   => 'post',
		'post_status' => 'draft',
	)
);
$find_result_454 = static function ( array $response, string $typed_id ): ?array {
	foreach ( $response['results'] ?? array() as $row ) {
		if ( ( $row['id'] ?? '' ) === $typed_id ) {
			return $row;
		}
	}
	return null;
};

// Record and comment results omit hasShares/visibility; public page carries visibility=public.
mcp_assert( 'public' === ( $admin_by_id[ 'page:' . $pub_mig_id ]['visibility'] ?? null ), '#35 (#454) public page reports visibility=public' );
mcp_assert( ! array_key_exists( 'hasShares', $admin_by_id[ 'record:' . $mig_task['id'] ] ) && ! array_key_exists( 'visibility', $admin_by_id[ 'record:' . $mig_task['id'] ] ), '#35 (#454) record search result omits hasShares and visibility' );
mcp_assert( ! array_key_exists( 'hasShares', $admin_by_id[ 'comment:' . $pub_comment_id ] ) && ! array_key_exists( 'visibility', $admin_by_id[ 'comment:' . $pub_comment_id ] ), '#35 (#454) comment search result omits hasShares and visibility' );

// Unshared empty draft: owner and editor (role access) both see hasShares=false + isEmptyDraft=true; reader is denied.
mcp_call( 'record-page-visit', array( 'pageId' => $handoff_454_id ) );
$owner_454_unshared = mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) );
$rest_454_unshared  = wp_mem_mcp_request( 'GET', '/search', array( 'q' => 'Workshop454' ) );
$owner_handoff_row  = $find_result_454( $owner_454_unshared, 'page:' . $handoff_454_id );
$rest_handoff_row   = $find_result_454( $rest_454_unshared, 'page:' . $handoff_454_id );
$owner_internal_row = $find_result_454( $owner_454_unshared, 'page:' . $internal_454_id );
$owner_post_row     = $find_result_454( $owner_454_unshared, 'post:' . $post_454_id );
$recent_454_entry   = mcp_call( 'get-tree' )['recents'][0] ?? array();
mcp_assert(
	is_array( $owner_handoff_row )
	&& false === $owner_handoff_row['hasShares']
	&& 'private' === $owner_handoff_row['visibility']
	&& true === $owner_handoff_row['isEmptyDraft']
	&& $owner_handoff_row === $rest_handoff_row,
	'#35 (#454) unshared empty draft reports hasShares=false and isEmptyDraft=true consistently across MCP and direct REST'
);
mcp_assert( ( $recent_454_entry['id'] ?? 0 ) === $handoff_454_id && $recent_454_entry['hasShares'] === $owner_handoff_row['hasShares'], '#35 (#454) unshared search result matches Recent hasShares' );
mcp_assert( is_array( $owner_internal_row ) && 'internal' === $owner_internal_row['visibility'] && false === $owner_internal_row['hasShares'], '#35 (#454) internal page reports visibility=internal' );
mcp_assert( is_array( $owner_post_row ) && false === $owner_post_row['hasShares'] && 'private' === $owner_post_row['visibility'], '#35 (#454) unshared draft post reports hasShares=false' );

wp_set_current_user( 2 );
$editor_handoff_row = $find_result_454( mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) ), 'page:' . $handoff_454_id );
mcp_assert( is_array( $editor_handoff_row ) && false === $editor_handoff_row['hasShares'] && true === $editor_handoff_row['isEmptyDraft'], '#35 (#454) editor reading another author unshared draft via WP role still sees hasShares=false' );

wp_set_current_user( 3 );
$reader_454_before = mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) );
mcp_assert( null === $find_result_454( $reader_454_before, 'page:' . $handoff_454_id ), '#35 (#454) reader cannot see unshared draft in search' );
mcp_assert( null === $find_result_454( $reader_454_before, 'post:' . $post_454_id ), '#35 (#454) reader cannot see unshared draft post in search' );
$reader_internal_row = $find_result_454( $reader_454_before, 'page:' . $internal_454_id );
mcp_assert( is_array( $reader_internal_row ) && 'internal' === $reader_internal_row['visibility'] && false === $reader_internal_row['hasShares'], '#35 (#454) site member sees internal page with visibility=internal' );
mcp_assert( ! str_contains( wp_json_encode( $reader_454_before ), 'Workshop454 Handoff Draft' ), '#35 (#454) denied unshared draft title and sharing state are never disclosed' );

// Direct grant flips hasShares to true for owner and granted reader without leaking collaborator identities.
$grant_454 = $nav_grant( $handoff_454_id, 3, 'view' );
wp_set_current_user( 1 );
$owner_454_shared  = $find_result_454( mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) ), 'page:' . $handoff_454_id );
$recent_454_shared = mcp_call( 'get-tree' )['recents'][0] ?? array();
mcp_assert( true === ( $owner_454_shared['hasShares'] ?? null ) && true === ( $owner_454_shared['isEmptyDraft'] ?? null ) && true === ( $recent_454_shared['hasShares'] ?? null ), '#35 (#454) direct grant flips search and Recent hasShares to true while preserving isEmptyDraft' );

wp_set_current_user( 3 );
$reader_454_shared = mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) );
$reader_handoff_shared = $find_result_454( $reader_454_shared, 'page:' . $handoff_454_id );
mcp_assert( is_array( $reader_handoff_shared ) && true === $reader_handoff_shared['hasShares'] && true === $reader_handoff_shared['isEmptyDraft'], '#35 (#454) granted reader sees shared draft with hasShares=true' );
$reader_shared_json = wp_json_encode( $reader_handoff_shared );
mcp_assert(
	! array_key_exists( 'grants', $reader_handoff_shared )
	&& ! array_key_exists( 'invites', $reader_handoff_shared )
	&& ! array_key_exists( 'links', $reader_handoff_shared )
	&& ! str_contains( $reader_shared_json, '@example.test' ),
	'#35 (#454) search result never exposes collaborator identities, emails, grants, or share tokens'
);

// Revoking direct grant returns owner to hasShares=false and hides page from reader.
$nav_revoke( $handoff_454_id, $grant_454 );
wp_set_current_user( 1 );
$owner_454_revoked = $find_result_454( mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) ), 'page:' . $handoff_454_id );
mcp_assert( false === ( $owner_454_revoked['hasShares'] ?? null ), '#35 (#454) revoking last grant returns search hasShares to false' );
wp_set_current_user( 3 );
$reader_454_revoked = mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) );
$recovery_454 = mcp_call( 'search-workspace', array( 'q' => 'Workshop454 Handoff' ) )['recovery'];
$suggested_454 = $recovery_454['suggestedPages'] ?? array();
mcp_assert( count( $suggested_454 ) > 0 && count( $suggested_454 ) <= 3, '#35 (#454) no-match suggestions include up to three readable documents' );
mcp_assert( ! in_array( $handoff_454_id, array_column( $suggested_454, 'id' ), true ) && ! str_contains( wp_json_encode( $recovery_454 ), 'Workshop454 Handoff Draft' ), '#35 (#454) revoked document is absent from suggestions' );
mcp_assert(
	null === $find_result_454( $reader_454_revoked, 'page:' . $handoff_454_id )
	&& ! str_contains( wp_json_encode( $reader_454_revoked ), 'Workshop454 Handoff Draft' )
	&& 0 === mcp_call( 'search-workspace', array( 'q' => 'Workshop454 Handoff' ) )['total'],
	'#35 (#454) revoked reader sees zero matches and no disclosure'
);

// Active share link flips hasShares to true for owner while unredeemed reader stays denied; revoking link flips back to false.
wp_set_current_user( 1 );
$link_454 = mcp_call( 'create-share-link', array( 'pageId' => $post_454_id, 'level' => 'view' ) );
$link_454_id = (string) ( $link_454['link']['id'] ?? '' );
mcp_assert( '' !== $link_454_id, '#35 (#454) created active share link on draft post' );
$owner_post_linked = $find_result_454( mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) ), 'post:' . $post_454_id );
mcp_assert( true === ( $owner_post_linked['hasShares'] ?? null ), '#35 (#454) active share link flips post search hasShares to true' );
wp_set_current_user( 3 );
mcp_assert( 0 === mcp_call( 'search-workspace', array( 'q' => 'Workshop454 Draft Post' ) )['total'], '#35 (#454) unredeemed share link does not expose draft post in reader search' );
wp_set_current_user( 1 );
mcp_call( 'revoke-share-link', array( 'pageId' => $post_454_id, 'linkId' => $link_454_id ) );
$owner_post_unlinked = $find_result_454( mcp_call( 'search-workspace', array( 'q' => 'Workshop454' ) ), 'post:' . $post_454_id );
mcp_assert( false === ( $owner_post_unlinked['hasShares'] ?? null ), '#35 (#454) revoking share link returns post search hasShares to false' );
mcp_feature( 35 );

// #36 Combined filters: author + date + type, then clear filters.
wp_set_current_user( 1 );
$comment_filtered = mcp_call(
	'search-workspace',
	array(
		'q'      => 'migration',
		'type'   => 'comment',
		'author' => 2,
		'from'   => '2026-04-11',
		'to'     => '2026-04-13',
	)
);
mcp_assert( array_column( $comment_filtered['results'], 'id' ) === array( 'comment:' . $pub_comment_id ), '#36 combined type+author+date matches only editor comment' );

$record_filtered = mcp_call(
	'search-workspace',
	array(
		'q'    => 'migration',
		'type' => 'record',
		'from' => '2026-04-14',
		'to'   => '2026-04-16',
	)
);
mcp_assert( array_column( $record_filtered['results'], 'id' ) === array( 'record:' . $mig_task['id'] ), '#36 combined type+date matches only migration record' );

$unfiltered = mcp_call( 'search-workspace', array( 'q' => 'migration', 'type' => 'all' ) );
mcp_assert( $unfiltered['total'] >= 4, '#36 clearing filters restores full result set' );

// Bounded limit & offset pagination enforcement + 28-match continuation + comment-only author facets + reversed date rejection + #385 recovery.
$bounded = mcp_call( 'search-workspace', array( 'q' => 'migration', 'limit' => 1 ) );
mcp_assert( count( $bounded['results'] ) === 1 && $bounded['total'] >= 4 && true === $bounded['hasMore'], '#35 bounded limit truncates results while preserving total and hasMore' );
mcp_denied( 'search-workspace', array( 'q' => 'migration', 'limit' => 999 ), 400 );

// Reject invalid calendar dates and reversed date ranges (do not silently swap).
mcp_denied( 'search-workspace', array( 'q' => 'migration', 'from' => '2026-02-30' ), 400 );
mcp_denied( 'search-workspace', array( 'q' => 'migration', 'to' => 'not-a-date' ), 400 );
mcp_denied( 'search-workspace', array( 'q' => 'migration', 'from' => '2026-04-20', 'to' => '2026-04-05' ), 400 );

// Comment-only author is discoverable on initial empty search and stays discoverable when switching to Posts.
$comment_only_uid = wp_insert_user(
	array(
		'user_login'   => 'commenter36',
		'user_pass'    => wp_generate_password( 16, true ),
		'user_email'   => 'commenter36@example.test',
		'display_name' => 'Commenter Only',
		'role'         => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $comment_only_uid ) && $comment_only_uid > 0, '#36 created comment-only author fixture' );
$comment_only_cid = wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_mig_id,
		'user_id'          => (int) $comment_only_uid,
		'comment_author'   => 'Commenter Only',
		'comment_content'  => 'Comment-only author feedback on release.',
		'comment_approved' => 1,
	)
);
mcp_assert( $comment_only_cid > 0, '#36 created approved comment by comment-only author' );

$initial_search = mcp_call( 'search-workspace', array() );
mcp_assert( in_array( (int) $comment_only_uid, $nav_ids( $initial_search['authors'] ), true ), '#36 initial author facet includes comment-only author' );
$posts_search = mcp_call( 'search-workspace', array( 'type' => 'post' ) );
mcp_assert( in_array( (int) $comment_only_uid, $nav_ids( $posts_search['authors'] ), true ), '#36 switching to post type preserves comment-only author' );
mcp_assert( in_array( 2, $nav_ids( $posts_search['authors'] ), true ), '#36 switching to post type preserves page-only author (editor)' );

// Pagination across 28 public matches plus 1 private match excluded from reader totals.
$batch_public_ids = array();
for ( $i = 1; $i <= 28; ++$i ) {
	$batch_public_ids[] = $nav_page( sprintf( 'Batch36 Item %02d', $i ), '<p>Shared batch36match item.</p>' );
}
$batch_private_id = $nav_page( 'Batch36 Private Item', '<p>Secret batch36match item.</p>', array( 'post_status' => 'private' ) );

$admin_page1 = mcp_call( 'search-workspace', array( 'q' => 'batch36match', 'limit' => 25, 'offset' => 0 ) );
$admin_page2 = mcp_call( 'search-workspace', array( 'q' => 'batch36match', 'limit' => 25, 'offset' => 25 ) );
mcp_assert( 29 === $admin_page1['total'] && 25 === count( $admin_page1['results'] ) && true === $admin_page1['hasMore'], '#36 admin sees total 29 with 25 on first page and hasMore=true' );
mcp_assert( 29 === $admin_page2['total'] && 4 === count( $admin_page2['results'] ) && false === $admin_page2['hasMore'], '#36 admin reaches remaining 4 items on second page' );

wp_set_current_user( 3 );
$reader_page1 = mcp_call( 'search-workspace', array( 'q' => 'batch36match', 'limit' => 25, 'offset' => 0 ) );
$reader_page2 = mcp_call( 'search-workspace', array( 'q' => 'batch36match', 'limit' => 25, 'offset' => 25 ) );
mcp_assert( 28 === $reader_page1['total'] && 25 === count( $reader_page1['results'] ) && true === $reader_page1['hasMore'], '#36 reader sees accessible total 28 excluding private item' );
mcp_assert( 28 === $reader_page2['total'] && 3 === count( $reader_page2['results'] ) && false === $reader_page2['hasMore'], '#36 reader reaches 28th item on second page' );
$reader_all_ids = array_merge( array_column( $reader_page1['results'], 'objectId' ), array_column( $reader_page2['results'], 'objectId' ) );
mcp_assert( count( array_unique( $reader_all_ids ) ) === 28 && ! in_array( $batch_private_id, $reader_all_ids, true ), '#36 pagination reaches all 28 accessible items without private leaks' );

// #385 empty-search recovery via search-workspace for reader and editor without leaking denied content.
$reader_empty_search = mcp_call( 'search-workspace', array( 'q' => 'Confidential migration budget' ) );
mcp_assert( 0 === $reader_empty_search['total'] && is_array( $reader_empty_search['recovery'] ?? null ), '#35 empty search returns recovery guidance (#385)' );
mcp_assert( ! str_contains( wp_json_encode( $reader_empty_search ), 'Executive Migration Plan' ), '#35 empty search recovery never leaks private titles (#385)' );
$reader_recovery_ids = array_column( $reader_empty_search['recovery']['suggestions'], 'id' );
mcp_assert( in_array( 'clear-query', $reader_recovery_ids, true ) && in_array( 'browse-pages', $reader_recovery_ids, true ) && ! in_array( 'create-page', $reader_recovery_ids, true ), '#35 reader empty-search recovery omits create-page (#385)' );

wp_set_current_user( 1 );
$editor_empty_filtered = mcp_call( 'search-workspace', array( 'q' => 'workshop385transfer', 'type' => 'record' ) );
mcp_assert( 0 === $editor_empty_filtered['total'] && 'filters_active' === ( $editor_empty_filtered['recovery']['reason'] ?? '' ), '#35 filtered empty search identifies active filters (#385)' );
$editor_recovery_ids = array_column( $editor_empty_filtered['recovery']['suggestions'], 'id' );
mcp_assert( str_contains( $editor_empty_filtered['recovery']['message'], 'Team Wiki is unavailable' ), '#35 (#457) filtering preserves the explanation for missing wiki access' );
mcp_assert( in_array( 'clear-filters', $editor_recovery_ids, true ) && in_array( 'create-page', $editor_recovery_ids, true ) && ! in_array( 'browse-wiki', $editor_recovery_ids, true ), '#35 (#457) filtered empty search omits browse-wiki when no wiki pages are accessible' );

// #418/#457 Unmatched wiki query when no wiki root is configured yet: omit browse-wiki and explain unavailability.
$unconfigured_admin_mcp  = mcp_call( 'search-workspace', array( 'q' => 'wiki' ) );
$unconfigured_admin_rest = wp_mem_mcp_request( 'GET', '/search', array( 'q' => 'wiki' ) );
mcp_assert( 0 === $unconfigured_admin_mcp['total'] && $unconfigured_admin_mcp['recovery'] === $unconfigured_admin_rest['recovery'], '#35 (#457) unconfigured wiki recovery matches between MCP and direct REST' );
mcp_assert( ! in_array( 'browse-wiki', array_column( $unconfigured_admin_mcp['recovery']['suggestions'], 'id' ), true ), '#35 (#457) unconfigured wiki omits browse-wiki for admin' );
mcp_assert( str_contains( $unconfigured_admin_mcp['recovery']['message'], 'Team Wiki is unavailable' ), '#35 (#457) unconfigured wiki explains unavailability' );

// #418/#457 Configure a private wiki with one categorized policy: accessible to admin, hidden from reader until granted.
$wiki_457_root_id   = $nav_page( 'Private Handbook Hub 457', '<p>Private hub.</p>', array( 'post_status' => 'private' ) );
$wiki_457_policy_id = $nav_page( 'Private Policy 457', '<p>Private policy rules.</p>', array( 'post_status' => 'private', 'post_parent' => $wiki_457_root_id ) );
update_post_meta( $wiki_457_policy_id, '_wp_mem_wiki_category', 'policy' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_457_root_id ) );

$editor_empty_with_wiki = mcp_call( 'search-workspace', array( 'q' => 'workshop385transfer', 'type' => 'record' ) );
$editor_with_wiki_ids   = array_column( $editor_empty_with_wiki['recovery']['suggestions'], 'id' );
mcp_assert( ! str_contains( $editor_empty_with_wiki['recovery']['message'], 'Team Wiki is unavailable' ), '#35 (#457) filtering preserves accessible wiki browsing' );
mcp_assert( in_array( 'clear-filters', $editor_with_wiki_ids, true ) && in_array( 'create-page', $editor_with_wiki_ids, true ) && in_array( 'browse-wiki', $editor_with_wiki_ids, true ), '#35 (#457) editor empty-search recovery offers broadening, wiki, and create-page when wiki is accessible' );

$admin_wiki_mcp  = mcp_call( 'search-workspace', array( 'q' => 'wiki' ) );
$admin_wiki_rest = wp_mem_mcp_request( 'GET', '/search', array( 'q' => 'wiki' ) );
mcp_assert( 0 === $admin_wiki_mcp['total'] && $admin_wiki_mcp['recovery'] === $admin_wiki_rest['recovery'], '#35 (#418) admin unmatched wiki recovery matches between MCP and direct REST' );
$admin_wiki_ids = array_column( $admin_wiki_mcp['recovery']['suggestions'], 'id' );
mcp_assert( 1 === count( array_keys( $admin_wiki_ids, 'browse-wiki', true ) ), '#35 (#418) admin unmatched wiki recovery offers browse-wiki exactly once' );
mcp_assert( in_array( 'create-page', $admin_wiki_ids, true ) && in_array( 'help', $admin_wiki_ids, true ), '#35 (#418) admin unmatched wiki recovery retains create-page and help' );
$admin_wiki_index_followup = mcp_call( 'get-wiki-index' );
mcp_assert( is_array( $admin_wiki_index_followup['sections'] ?? null ) && 1 === (int) ( $admin_wiki_index_followup['totalPages'] ?? 0 ), '#35 (#418) admin can follow browse-wiki suggestion via get-wiki-index' );

// Reader has accessible pages elsewhere, but the private wiki root and policy are inaccessible -> omit browse-wiki without leaking private data.
wp_set_current_user( 3 );
$reader_wiki_mcp  = mcp_call( 'search-workspace', array( 'q' => 'wiki' ) );
$reader_wiki_rest = wp_mem_mcp_request( 'GET', '/search', array( 'q' => 'wiki' ) );
mcp_assert( 0 === $reader_wiki_mcp['total'] && $reader_wiki_mcp['recovery'] === $reader_wiki_rest['recovery'], '#35 (#457) reader unmatched wiki recovery matches between MCP and direct REST' );
$reader_wiki_ids = array_column( $reader_wiki_mcp['recovery']['suggestions'], 'id' );
mcp_assert( ! in_array( 'browse-wiki', $reader_wiki_ids, true ), '#35 (#457) reader omits browse-wiki when wiki root is inaccessible' );
mcp_assert( in_array( 'browse-pages', $reader_wiki_ids, true ) && ! in_array( 'create-page', $reader_wiki_ids, true ) && in_array( 'help', $reader_wiki_ids, true ), '#35 (#457) reader keeps accessible browsing and help without create-page' );
mcp_assert( str_contains( $reader_wiki_mcp['recovery']['message'], 'Team Wiki is unavailable' ), '#35 (#457) reader unmatched wiki recovery explains wiki unavailability' );
mcp_assert( ! str_contains( wp_json_encode( $reader_wiki_mcp ), 'Private Handbook Hub 457' ) && ! str_contains( wp_json_encode( $reader_wiki_mcp ), 'Private Policy 457' ) && ! str_contains( wp_json_encode( $reader_wiki_mcp ), 'Executive Migration Plan' ) && ! str_contains( wp_json_encode( $reader_wiki_rest ), 'Batch36 Private Item' ), '#35 (#457) reader unmatched wiki recovery never discloses restricted wiki or page titles' );

// Readable wiki root with zero readable categorized pages still omits browse-wiki.
wp_set_current_user( 1 );
$wiki_457_root_grant = $nav_grant( $wiki_457_root_id, 3, 'view' );
wp_set_current_user( 3 );
$reader_empty_root_search = mcp_call( 'search-workspace', array( 'q' => 'wiki' ) );
mcp_assert( ! in_array( 'browse-wiki', array_column( $reader_empty_root_search['recovery']['suggestions'], 'id' ), true ), '#35 (#457) readable wiki root with zero readable categorized pages still omits browse-wiki' );
mcp_assert( ! str_contains( wp_json_encode( $reader_empty_root_search ), 'Private Policy 457' ), '#35 (#457) readable root empty search never discloses ungranted child wiki title' );

// Granting access to a categorized wiki page exposes browse-wiki once and allows get-wiki-index follow-up.
wp_set_current_user( 1 );
$wiki_457_policy_grant = $nav_grant( $wiki_457_policy_id, 3, 'view' );
wp_set_current_user( 3 );
$reader_granted_wiki_mcp  = mcp_call( 'search-workspace', array( 'q' => 'wiki' ) );
$reader_granted_wiki_rest = wp_mem_mcp_request( 'GET', '/search', array( 'q' => 'wiki' ) );
mcp_assert( 0 === $reader_granted_wiki_mcp['total'] && $reader_granted_wiki_mcp['recovery'] === $reader_granted_wiki_rest['recovery'], '#35 (#418/#457) granted reader wiki recovery matches between MCP and direct REST' );
$reader_granted_wiki_ids = array_column( $reader_granted_wiki_mcp['recovery']['suggestions'], 'id' );
mcp_assert( 1 === count( array_keys( $reader_granted_wiki_ids, 'browse-wiki', true ) ), '#35 (#418/#457) reader receives browse-wiki once when a wiki page is accessible' );
mcp_assert( ! str_contains( $reader_granted_wiki_mcp['recovery']['message'], 'Team Wiki is unavailable' ), '#35 (#457) accessible wiki recovery does not claim unavailability' );
$reader_wiki_index_followup = mcp_call( 'get-wiki-index' );
mcp_assert( 1 === (int) ( $reader_wiki_index_followup['totalPages'] ?? 0 ) && ! str_contains( wp_json_encode( $reader_wiki_index_followup ), 'Executive Migration Plan' ), '#35 (#418/#457) reader follow-up get-wiki-index returns accessible wiki page without disclosing restricted titles' );

// Revoking the page grant hides browse-wiki again while keeping the saved wiki root intact.
wp_set_current_user( 1 );
$nav_revoke( $wiki_457_policy_id, $wiki_457_policy_grant );
wp_set_current_user( 3 );
$reader_revoked_wiki_search = mcp_call( 'search-workspace', array( 'q' => 'wiki' ) );
mcp_assert( ! in_array( 'browse-wiki', array_column( $reader_revoked_wiki_search['recovery']['suggestions'], 'id' ), true ), '#35 (#457) revoking wiki page grant removes browse-wiki from empty search recovery' );

// Empty-workspace scoped guest with zero accessible pages or databases sees workspace_empty, no browse-wiki, unavailability explanation, and access guidance.
wp_set_current_user( 1 );
$empty_guest_uid = wp_insert_user(
	array(
		'user_login' => 'emptyguest457',
		'user_pass'  => wp_generate_password( 16, true ),
		'user_email' => 'emptyguest457@example.test',
		'role'       => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $empty_guest_uid ) && $empty_guest_uid > 0, '#35 (#457) created empty-workspace scoped guest' );
update_user_option( (int) $empty_guest_uid, WP_MEM_GUEST_ACCOUNT_OPTION, '1' );
wp_set_current_user( (int) $empty_guest_uid );
$guest_empty_mcp  = mcp_call( 'search-workspace', array() );
$guest_empty_rest = wp_mem_mcp_request( 'GET', '/search', array() );
mcp_assert( 0 === $guest_empty_mcp['total'] && $guest_empty_mcp['recovery'] === $guest_empty_rest['recovery'], '#35 (#457) empty-workspace guest recovery matches between MCP and direct REST' );
mcp_assert( 'workspace_empty' === ( $guest_empty_mcp['recovery']['reason'] ?? '' ) && 0 === (int) ( $guest_empty_mcp['recovery']['accessibleCount'] ?? -1 ), '#35 (#457) empty-workspace guest gets workspace_empty recovery' );
$guest_empty_ids = array_column( $guest_empty_mcp['recovery']['suggestions'], 'id' );
mcp_assert( ! in_array( 'browse-wiki', $guest_empty_ids, true ) && ! in_array( 'browse-pages', $guest_empty_ids, true ) && ! in_array( 'browse-databases', $guest_empty_ids, true ) && in_array( 'help', $guest_empty_ids, true ), '#35 (#457) empty-workspace guest omits unavailable wiki/pages/databases and keeps help' );
mcp_assert( str_contains( $guest_empty_mcp['recovery']['message'], 'Team Wiki is unavailable' ) && str_contains( $guest_empty_mcp['recovery']['message'], 'Shared in the sidebar' ), '#35 (#457) empty-workspace guest explains wiki unavailability and retains access guidance' );
mcp_assert( ! str_contains( wp_json_encode( $guest_empty_mcp ), 'Private Handbook Hub 457' ) && ! str_contains( wp_json_encode( $guest_empty_mcp ), 'Public Migration Guide' ), '#35 (#457) empty-workspace guest never discloses restricted or ungranted titles' );

// Restore unconfigured wiki state before #37/#38 suites.
wp_set_current_user( 1 );
mcp_assert( $wiki_457_root_id === mcp_call( 'get-wiki-index' )['rootPageId'], '#35 (#457) empty-search checks leave saved wiki root intact' );
$nav_revoke( $wiki_457_root_id, $wiki_457_root_grant );
mcp_call( 'set-wiki-root', array( 'rootPageId' => 0 ) );
wp_trash_post( $wiki_457_policy_id );
wp_trash_post( $wiki_457_root_id );

// Denied access checks: unauthenticated caller and account without read capability are denied on search-workspace and get-wiki-index.
wp_set_current_user( 0 );
mcp_denied( 'search-workspace', array( 'q' => 'wiki' ) );
mcp_denied( 'get-wiki-index' );

wp_set_current_user( 1 );
$no_read_uid = wp_insert_user(
	array(
		'user_login' => 'noread418',
		'user_pass'  => wp_generate_password( 16, true ),
		'user_email' => 'noread418@example.test',
		'role'       => '',
	)
);
mcp_assert( ! is_wp_error( $no_read_uid ) && $no_read_uid > 0, '#35 (#418) created user without read capability' );
wp_set_current_user( (int) $no_read_uid );
mcp_assert( 403 === mcp_response( 'search-workspace', array( 'q' => 'wiki' ) )->get_status(), '#35 (#418) account without read capability is denied search-workspace via Abilities REST' );
mcp_assert( 403 === mcp_response( 'get-wiki-index', array() )->get_status(), '#35 (#418) account without read capability is denied get-wiki-index via Abilities REST' );
$no_read_direct_rest = wp_mem_mcp_request( 'GET', '/search', array( 'q' => 'wiki' ) );
mcp_assert( is_wp_error( $no_read_direct_rest ) && 403 === (int) ( $no_read_direct_rest->get_error_data()['status'] ?? 0 ), '#35 (#418) account without read capability is denied direct REST /search' );
if ( function_exists( 'mcp_adapter_execute' ) ) {
	$no_read_mcp_req = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
	$no_read_mcp_req->set_header( 'Content-Type', 'application/json' );
	$no_read_mcp_req->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => (object) array() ) ) );
	mcp_assert( 403 === rest_do_request( $no_read_mcp_req )->get_status(), '#35 (#418) account without read capability is denied MCP adapter session initialization' );
}

// Reader cannot act on excluded creation or private document destinations via Abilities REST or MCP.
wp_set_current_user( 3 );
mcp_denied( 'create-document', array( 'title' => 'Unauthorized from empty wiki search' ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $priv_mig_id ), 403 );

wp_set_current_user( 1 );
$no_wiki_recovery = wp_mem_commands_build_search_recovery(
	array(
		'query'          => 'wiki',
		'type'           => 'all',
		'accessibleDocs' => 1,
		'accessibleDbs'  => 0,
		'canCreatePage'  => false,
		'canBrowseWiki'  => false,
	)
);
mcp_assert( ! in_array( 'browse-wiki', array_column( $no_wiki_recovery['suggestions'], 'id' ), true ), '#35 (#418) recovery helper omits browse-wiki when wiki destination is unavailable' );
mcp_feature( 36 );

// ---------------------------------------------------------------------------
// #37 — Title jump lookup: ordered candidates, no visit mutation, no hidden/trashed hits
// ---------------------------------------------------------------------------
$q2_plan_id    = $nav_page( 'Q2 Launch Plan', '<p>Plan.</p>' );
$q2_retro_id   = $nav_page( 'Q2 Launch Retrospective', '<p>Retro.</p>' );
$q2_budget_id  = $nav_page( 'Q2 Launch Budget', '<p>Private budget.</p>', array( 'post_status' => 'private' ) );
$q2_trashed_id = $nav_page( 'Q2 Launch Archive', '<p>Trashed.</p>' );
wp_trash_post( $q2_trashed_id );

$wpdb->update(
	$wpdb->posts,
	array( 'post_modified' => '2026-05-01 10:00:00', 'post_modified_gmt' => '2026-05-01 10:00:00' ),
	array( 'ID' => $q2_plan_id )
);
$wpdb->update(
	$wpdb->posts,
	array( 'post_modified' => '2026-05-02 10:00:00', 'post_modified_gmt' => '2026-05-02 10:00:00' ),
	array( 'ID' => $q2_retro_id )
);
clean_post_cache( $q2_plan_id );
clean_post_cache( $q2_retro_id );

wp_set_current_user( 3 );
$recents_before_jump = mcp_call( 'get-tree' )['recents'];

$jump = mcp_call( 'jump-to-page', array( 'query' => 'q2 launch' ) );
$jump_ids = $nav_ids( $jump['matches'], 'pageId' );
mcp_assert( $jump_ids === array( $q2_retro_id, $q2_plan_id ), '#37 title jump orders newest matching prefix candidate first' );
mcp_assert( ! in_array( $q2_budget_id, $jump_ids, true ), '#37 private candidate absent from reader title jump' );
mcp_assert( ! in_array( $q2_trashed_id, $jump_ids, true ), '#37 trashed candidate absent from title jump' );
mcp_assert( str_contains( $jump['matches'][0]['workspaceUrl'], '#/read/' . $q2_retro_id ), '#37 match includes usable workspaceUrl' );
mcp_assert( 'wp-mem/get-document' === $jump['openAbility'], '#37 exposes openAbility reference' );

// Exact match outranks prefix match.
$exact_jump = mcp_call( 'jump-to-page', array( 'query' => 'Q2 Launch Plan' ) );
mcp_assert( $exact_jump['matches'][0]['pageId'] === $q2_plan_id, '#37 exact title match ranks first' );

// Child of inaccessible private parent must not disclose parent title in context; password-protected page excluded.
wp_set_current_user( 1 );
$hidden_parent_child = $nav_page( 'Q2 Launch Public Child', '<p>Visible child.</p>', array( 'post_parent' => $q2_budget_id ) );
wp_set_current_user( 3 );
$child_jump = mcp_call( 'jump-to-page', array( 'query' => 'Q2 Launch Public Child' ) );
mcp_assert( 1 === $child_jump['total'] && '' === $child_jump['matches'][0]['context'], '#37 unreadable parent title omitted from context' );
$pw_jump = mcp_call( 'jump-to-page', array( 'query' => 'Protected Spec' ) );
mcp_assert( 0 === $pw_jump['total'], '#37 password-protected page excluded from reader title jump' );

// Confirm jump-to-page did NOT mutate recents.
$recents_after_jump = mcp_call( 'get-tree' )['recents'];
mcp_assert( $nav_ids( $recents_after_jump ) === $nav_ids( $recents_before_jump ), '#37 jump-to-page does not record a visit' );

// Blank query rejected.
mcp_denied( 'jump-to-page', array( 'query' => '   ' ), 400 );
mcp_feature( 37 );

// ---------------------------------------------------------------------------
// #38 — Shared team wiki: root config, review status, search/filter, counts isolation
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$wiki_root_id     = $nav_page( 'Engineering Wiki', '<p>Team knowledge hub.</p>' );
$wiki_guide_id    = $nav_page( 'Deployment Guide', '<p>Deploy steps.</p>', array( 'post_parent' => $wiki_root_id ) );
$wiki_policy_id   = $nav_page( 'Security Policy', '<p>Security rules.</p>', array( 'post_parent' => $wiki_root_id ) );
$wiki_private_id  = $nav_page( 'Compensation Policy', '<p>Private bands.</p>', array( 'post_parent' => $wiki_root_id, 'post_status' => 'private' ) );
$wiki_outside_id  = $nav_page( 'Outside Scratchpad', '<p>Unrelated.</p>' );

update_post_meta( $wiki_guide_id, '_wp_mem_wiki_category', 'guide' );
update_post_meta( $wiki_policy_id, '_wp_mem_wiki_category', 'policy' );
update_post_meta( $wiki_private_id, '_wp_mem_wiki_category', 'policy' );
update_post_meta( $wiki_outside_id, '_wp_mem_wiki_category', 'guide' );

$set_root = mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );
mcp_assert( true === $set_root['ok'], '#38 set-wiki-root succeeds for admin' );
mcp_assert( $set_root['index']['rootPageId'] === $wiki_root_id, '#38 rootPageId persisted' );
mcp_assert( 3 === $set_root['index']['totalPages'], '#38 admin sees all 3 categorized pages under root and excludes outside page' );

$rev_guide = mcp_call(
	'review-wiki-page',
	array(
		'pageId' => $wiki_guide_id,
		'status' => 'verified',
		'note'   => 'Checked for Q2 release',
	)
);
mcp_assert( 'verified' === $rev_guide['page']['reviewStatus'], '#38 guide marked verified' );
mcp_assert( 1 === $rev_guide['page']['reviewedBy'], '#38 reviewer ID recorded as current user' );
mcp_assert( 'Checked for Q2 release' === $rev_guide['page']['reviewNote'], '#38 review note persisted' );

$rev_policy = mcp_call(
	'review-wiki-page',
	array(
		'pageId' => $wiki_policy_id,
		'status' => 'needs_review',
		'note'   => 'Refresh MFA guidance',
	)
);
mcp_assert( 'needs_review' === $rev_policy['page']['reviewStatus'], '#38 policy marked needs_review' );

mcp_call(
	'review-wiki-page',
	array(
		'pageId' => $wiki_private_id,
		'status' => 'verified',
		'note'   => 'HR approved',
	)
);

// Admin index shows 3 total, 2 verified, 1 needs_review; searchable by query & status.
$wiki_admin = mcp_call( 'get-wiki-index' );
mcp_assert( 3 === $wiki_admin['totalPages'], '#38 admin sees 3 total wiki pages' );
mcp_assert( 2 === $wiki_admin['countsByStatus']['verified'], '#38 admin sees 2 verified' );
mcp_assert( 1 === $wiki_admin['countsByStatus']['needs_review'], '#38 admin sees 1 needs_review' );

$wiki_search = mcp_call( 'get-wiki-index', array( 'query' => 'MFA', 'category' => 'policy', 'reviewStatus' => 'needs_review' ) );
mcp_assert( 1 === $wiki_search['totalPages'], '#38 wiki search filters by note, category, and status' );
mcp_assert( $wiki_search['sections']['policies'][0]['id'] === $wiki_policy_id, '#38 wiki search returns Security Policy' );

// Reader sees ONLY the 2 readable pages (1 verified, 1 needs_review), never private Compensation Policy or its count.
wp_set_current_user( 3 );
$wiki_reader = mcp_call( 'get-wiki-index' );
mcp_assert( 2 === $wiki_reader['totalPages'], '#38 restricted page excluded from reader totalPages' );
mcp_assert( 1 === $wiki_reader['countsByStatus']['verified'], '#38 restricted verified page excluded from reader verified count' );
mcp_assert( 1 === $wiki_reader['countsByStatus']['needs_review'], '#38 reader sees readable needs_review count' );
mcp_assert( false === stripos( wp_json_encode( $wiki_reader ), 'Compensation Policy' ), '#38 reader wiki index does not disclose private page title' );
mcp_assert( false === $wiki_reader['sections']['guides'][0]['canReview'], '#38 reader has canReview=false' );
mcp_assert( null === $wiki_reader['sections']['guides'][0]['editUrl'], '#38 reader editUrl is null' );

// Reader denied wiki root config and page reviews.
mcp_denied( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ), 403 );
mcp_denied( 'review-wiki-page', array( 'pageId' => $wiki_guide_id, 'status' => 'verified' ), 403 );

// Inaccessible private root page does not leak rootPageId or rootTitle to reader.
wp_set_current_user( 1 );
$priv_root_id = $nav_page( 'Private Wiki Root', '<p>Hidden.</p>', array( 'post_status' => 'private' ) );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $priv_root_id ) );

wp_set_current_user( 3 );
$wiki_hidden_root = mcp_call( 'get-wiki-index' );
mcp_assert( 0 === $wiki_hidden_root['rootPageId'] && null === $wiki_hidden_root['rootTitle'] && 0 === $wiki_hidden_root['totalPages'], '#38 private wiki root not disclosed to reader' );
$hidden_root_empty_search = mcp_call( 'search-workspace', array( 'q' => 'unmatched457term' ) );
mcp_assert( ! in_array( 'browse-wiki', array_column( $hidden_root_empty_search['recovery']['suggestions'], 'id' ), true ), '#457 empty search omits browse-wiki while wiki root is private' );
$handbooks = mcp_call( 'search-workspace', array( 'q' => 'Team Handbook' ) );
mcp_assert( in_array( $handbook_id, $nav_ids( $handbooks['results'], 'pageId' ), true ), '#437 reader can search beyond the empty wiki' );

// Restore public wiki root, then verify password-protected wiki page exclusion for reader.
wp_set_current_user( 1 );
mcp_assert( $priv_root_id === mcp_call( 'get-wiki-index' )['rootPageId'], '#437 discovery leaves the saved root intact' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );
$wiki_pw_id = $nav_page( 'Protected Wiki Decision', '<p>Secret decision.</p>', array( 'post_parent' => $wiki_root_id, 'post_password' => 'wikisecret' ) );
$rev_pw = mcp_call(
	'review-wiki-page',
	array(
		'pageId'   => $wiki_pw_id,
		'status'   => 'verified',
		'note'     => 'Board signed off',
		'category' => 'decision',
	)
);
mcp_assert( 'decision' === $rev_pw['page']['wikiCategory'], '#38 review-wiki-page sets wiki category' );
mcp_assert( 4 === $rev_pw['index']['totalPages'], '#38 admin sees password-protected decision in wiki index' );

wp_set_current_user( 3 );
$wiki_reader_pw = mcp_call( 'get-wiki-index' );
mcp_assert( 2 === $wiki_reader_pw['totalPages'] && 1 === $wiki_reader_pw['countsByStatus']['verified'], '#38 password-protected wiki page excluded from reader index and counts' );
mcp_assert( false === stripos( wp_json_encode( $wiki_reader_pw ), 'Protected Wiki Decision' ), '#38 password-protected wiki title not disclosed to reader' );

// Uncategorize via empty string and verify removal; invalid root and review inputs rejected.
wp_set_current_user( 1 );
$uncat = mcp_call( 'review-wiki-page', array( 'pageId' => $wiki_pw_id, 'status' => 'needs_review', 'category' => '' ) );
mcp_assert( null === $uncat['page']['wikiCategory'] && 3 === $uncat['index']['totalPages'], '#38 empty category removes page from wiki index' );
mcp_denied( 'review-wiki-page', array( 'pageId' => $wiki_guide_id, 'status' => 'approved' ), 400 );
mcp_denied( 'set-wiki-root', array( 'rootPageId' => 999999 ), 403 );
$cleared_root = mcp_call( 'set-wiki-root', array( 'rootPageId' => 0 ) );
mcp_assert( 0 === $cleared_root['index']['rootPageId'] && null === $cleared_root['index']['rootTitle'], '#38 set-wiki-root 0 clears wiki root' );

// Restore public wiki root for clean state.
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );

// Regression #38: named page grant makes a private wiki page visible in index and document reader,
// updates counts consistently, denies reader review writes, and hides again on revocation.
$wiki_grant_id = $nav_grant( $wiki_private_id, 3, 'view' );
wp_set_current_user( 3 );
$wiki_after_grant = mcp_call( 'get-wiki-index' );
mcp_assert( 3 === $wiki_after_grant['totalPages'] && 2 === $wiki_after_grant['countsByStatus']['verified'], '#38 named page grant makes private wiki policy visible and updates reader counts' );
$granted_policy_ids = array_column( $wiki_after_grant['sections']['policies'], 'id' );
mcp_assert( in_array( $wiki_private_id, $granted_policy_ids, true ), '#38 granted private wiki policy appears in policies section' );
$granted_doc = mcp_call( 'get-document', array( 'pageId' => $wiki_private_id ) );
mcp_assert( 'verified' === ( $granted_doc['wiki']['reviewStatus'] ?? null ) && false === ( $granted_doc['wiki']['canReview'] ?? true ), '#38 document reader exposes read-only wiki review status for granted reader' );
mcp_denied( 'review-wiki-page', array( 'pageId' => $wiki_private_id, 'status' => 'needs_review' ), 403 );

wp_set_current_user( 1 );
$nav_revoke( $wiki_private_id, $wiki_grant_id );
wp_set_current_user( 3 );
$wiki_after_revoke = mcp_call( 'get-wiki-index' );
mcp_assert( 2 === $wiki_after_revoke['totalPages'] && 1 === $wiki_after_revoke['countsByStatus']['verified'], '#38 revoking grant removes private wiki policy from reader index and counts' );
mcp_assert( false === stripos( wp_json_encode( $wiki_after_revoke ), 'Compensation Policy' ), '#38 revoked private wiki policy title is no longer disclosed' );

// Password-protected wiki root hides rootPageId, entries, and counts from reader via REST and MCP.
wp_set_current_user( 1 );
$pw_root_id = $nav_page( 'Protected Wiki Root', '<p>Locked root.</p>', array( 'post_password' => 'rootpass' ) );
$pw_child_id = $nav_page( 'Guide Under Locked Root', '<p>Child guide.</p>', array( 'post_parent' => $pw_root_id ) );
update_post_meta( $pw_child_id, '_wp_mem_wiki_category', 'guide' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $pw_root_id ) );
wp_set_current_user( 3 );
$rest_pw_root = wp_mem_mcp_request( 'GET', '/wiki/index' );
mcp_assert( is_array( $rest_pw_root ) && 0 === (int) ( $rest_pw_root['rootPageId'] ?? -1 ) && array_key_exists( 'rootTitle', $rest_pw_root ) && null === $rest_pw_root['rootTitle'] && 0 === (int) ( $rest_pw_root['totalPages'] ?? -1 ), '#38 REST wiki index hides password-protected root ID and entries from reader' );
$mcp_pw_root = mcp_call( 'get-wiki-index' );
mcp_assert( 0 === $mcp_pw_root['configuredRootPageId'], '#38 the saved wiki root ID stays hidden when password locked' );
mcp_assert( 0 === $mcp_pw_root['rootPageId'] && null === $mcp_pw_root['rootTitle'] && 0 === $mcp_pw_root['totalPages'], '#38 MCP wiki index hides password-protected root ID and entries from reader' );
$pw_root_empty_search = mcp_call( 'search-workspace', array( 'q' => 'unmatched457pw' ) );
mcp_assert( ! in_array( 'browse-wiki', array_column( $pw_root_empty_search['recovery']['suggestions'], 'id' ), true ), '#457 empty search omits browse-wiki when wiki root is password-protected' );
mcp_assert( ! str_contains( wp_json_encode( $pw_root_empty_search ), 'Protected Wiki Root' ) && ! str_contains( wp_json_encode( $pw_root_empty_search ), 'Guide Under Locked Root' ), '#457 empty search never discloses locked wiki root or child titles' );

wp_set_current_user( 1 );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );

// #38/#415 — Split page creation and edit_pages roles: set-wiki-root and get-wiki-index align with
// the direct REST routes and workspace config, deny writes without edit_pages (or to inaccessible roots),
// and leave the previous root intact on every rejected request.
$wiki_alt_root_id = $nav_page( 'Product Wiki', '<p>Product knowledge base.</p>' );
$wiki_alt_guide   = $nav_page( 'Release Runbook', '<p>Release steps.</p>', array( 'post_parent' => $wiki_alt_root_id ) );
update_post_meta( $wiki_alt_guide, '_wp_mem_wiki_category', 'guide' );

$page_post_type       = get_post_type_object( 'page' );
$orig_create_page_cap = $page_post_type->cap->create_posts;
$page_post_type->cap->create_posts = 'wp_mem_test_create_pages';

add_role( 'wiki_editor_no_create', 'Wiki editor (no create)', array( 'read' => true, 'edit_pages' => true ) );
add_role( 'wiki_creator_no_edit', 'Wiki creator (no edit)', array( 'read' => true, 'wp_mem_test_create_pages' => true ) );

$wiki_editor_only_id = wp_insert_user(
	array(
		'user_login' => 'wikieditor415',
		'user_email' => 'wikieditor415@example.test',
		'user_pass'  => 'WikiEditor415!Pass',
		'role'       => 'wiki_editor_no_create',
	)
);
$wiki_creator_only_id = wp_insert_user(
	array(
		'user_login' => 'wikicreator415',
		'user_email' => 'wikicreator415@example.test',
		'user_pass'  => 'WikiCreator415!Pass',
		'role'       => 'wiki_creator_no_edit',
	)
);
mcp_assert( is_int( $wiki_editor_only_id ) && $wiki_editor_only_id > 0, '#38/#415 created editor-without-create user' );
mcp_assert( is_int( $wiki_creator_only_id ) && $wiki_creator_only_id > 0, '#38/#415 created creator-without-edit user' );

try {
	// 1. Editor without creation rights: entry config exposes canEditPages=true, canCreate=false.
	wp_set_current_user( $wiki_editor_only_id );
	$editor_entry_cfg = wp_mem_entry_build_config();
	mcp_assert( true === $editor_entry_cfg['canEditPages'] && false === $editor_entry_cfg['canCreate'], '#38/#415 entry config splits canEditPages=true and canCreate=false for editor-only role' );

	// Ability set-wiki-root succeeds for a readable root and matches get-wiki-index and direct GET /wiki/index.
	$editor_set_ability = mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_alt_root_id ) );
	mcp_assert( true === $editor_set_ability['ok'] && $wiki_alt_root_id === $editor_set_ability['index']['rootPageId'], '#38/#415 editor-only role saves readable wiki root via set-wiki-root' );
	$editor_get_ability = mcp_call( 'get-wiki-index' );
	$editor_get_direct  = wp_mem_mcp_request( 'GET', '/wiki/index' );
	mcp_assert( $wiki_alt_root_id === $editor_get_ability['rootPageId'] && 1 === $editor_get_ability['totalPages'], '#38/#415 get-wiki-index reflects root saved by editor-only role' );
	mcp_assert( is_array( $editor_get_direct ) && $wiki_alt_root_id === (int) $editor_get_direct['rootPageId'] && 1 === (int) $editor_get_direct['totalPages'], '#38/#415 direct GET /wiki/index matches get-wiki-index for editor-only role' );

	// Direct POST /wiki/root also succeeds for a readable root, then switch back to alt root via ability.
	$editor_set_direct = wp_mem_mcp_request( 'POST', '/wiki/root', array( 'root_page_id' => $wiki_root_id ) );
	mcp_assert( is_array( $editor_set_direct ) && true === ( $editor_set_direct['ok'] ?? false ) && $wiki_root_id === (int) ( $editor_set_direct['index']['rootPageId'] ?? 0 ), '#38/#415 editor-only role saves readable wiki root via direct POST /wiki/root' );
	mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_alt_root_id ) );

	// Editor-only role is denied setting an inaccessible private or password-protected root; previous root stays intact.
	foreach ( array( $priv_root_id, $pw_root_id ) as $inaccessible_root_id ) {
		mcp_denied( 'set-wiki-root', array( 'rootPageId' => $inaccessible_root_id ), 403 );
		$direct_denied = wp_mem_mcp_request( 'POST', '/wiki/root', array( 'root_page_id' => $inaccessible_root_id ) );
		mcp_assert( is_wp_error( $direct_denied ) && 403 === (int) ( $direct_denied->get_error_data()['status'] ?? 0 ), '#38/#415 direct POST /wiki/root denies inaccessible root for editor-only role' );
		mcp_assert( $wiki_alt_root_id === (int) get_option( 'wp_mem_wiki_root_page_id', 0 ), '#38/#415 denied editor-only root update leaves previous root intact' );
	}

	// 2. Creator without edit_pages: entry config exposes canCreate=true, canEditPages=false.
	wp_set_current_user( $wiki_creator_only_id );
	$creator_entry_cfg = wp_mem_entry_build_config();
	mcp_assert( false === $creator_entry_cfg['canEditPages'] && true === $creator_entry_cfg['canCreate'], '#38/#415 entry config splits canEditPages=false and canCreate=true for creator-only role' );

	// Denied on set-wiki-root and direct POST /wiki/root for readable root, clear (0), and inaccessible root.
	foreach ( array( $wiki_root_id, 0, $priv_root_id, $pw_root_id ) as $attempted_root_id ) {
		mcp_denied( 'set-wiki-root', array( 'rootPageId' => $attempted_root_id ), 403 );
		$direct_creator_denied = wp_mem_mcp_request( 'POST', '/wiki/root', array( 'root_page_id' => $attempted_root_id ) );
		mcp_assert( is_wp_error( $direct_creator_denied ) && 403 === (int) ( $direct_creator_denied->get_error_data()['status'] ?? 0 ), '#38/#415 direct POST /wiki/root denies creator-only role' );
		mcp_assert( $wiki_alt_root_id === (int) get_option( 'wp_mem_wiki_root_page_id', 0 ), '#38/#415 rejected creator-only request leaves previous wiki root intact' );
	}
	$creator_get_ability = mcp_call( 'get-wiki-index' );
	$creator_get_direct  = wp_mem_mcp_request( 'GET', '/wiki/index' );
	mcp_assert( $wiki_alt_root_id === $creator_get_ability['rootPageId'] && 1 === $creator_get_ability['totalPages'], '#38/#415 get-wiki-index shows intact wiki root for creator-only role' );
	mcp_assert( is_array( $creator_get_direct ) && $wiki_alt_root_id === (int) $creator_get_direct['rootPageId'] && 1 === (int) $creator_get_direct['totalPages'], '#38/#415 direct GET /wiki/index matches get-wiki-index for creator-only role' );

	// 3. Admin sets an inaccessible private or password-protected root; both split roles have it excluded
	//    across get-wiki-index and direct GET /wiki/index.
	foreach ( array( $priv_root_id, $pw_root_id ) as $hidden_root_id ) {
		wp_set_current_user( 1 );
		mcp_call( 'set-wiki-root', array( 'rootPageId' => $hidden_root_id ) );
		foreach ( array( $wiki_editor_only_id, $wiki_creator_only_id ) as $split_user_id ) {
			wp_set_current_user( $split_user_id );
			$hidden_ability = mcp_call( 'get-wiki-index' );
			$hidden_direct  = wp_mem_mcp_request( 'GET', '/wiki/index' );
			mcp_assert( 0 === $hidden_ability['rootPageId'] && null === $hidden_ability['rootTitle'] && 0 === $hidden_ability['totalPages'], '#38/#415 get-wiki-index excludes inaccessible root for split role' );
			mcp_assert( is_array( $hidden_direct ) && 0 === (int) ( $hidden_direct['rootPageId'] ?? -1 ) && array_key_exists( 'rootTitle', $hidden_direct ) && null === $hidden_direct['rootTitle'] && 0 === (int) ( $hidden_direct['totalPages'] ?? -1 ), '#38/#415 direct GET /wiki/index excludes inaccessible root for split role' );
		}
	}
} finally {
	$page_post_type->cap->create_posts = $orig_create_page_cap;
	remove_role( 'wiki_editor_no_create' );
	remove_role( 'wiki_creator_no_edit' );
	wp_set_current_user( 1 );
	mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );
}

// #38/#498 — Per-handbook custom sections, uncategorized pages on opted-in homes,
// independent page section assignment, cross-wiki moves, and permission-filtered section names & counts.
wp_set_current_user( 1 );
$support_home_id = $nav_page( 'Support Handbook 498', '<p>Support intro.</p>' );
$eng_home_id     = $nav_page( 'Engineering Handbook 498', '<p>Eng intro.</p>' );
$secret_home_id  = $nav_page( 'Secret Exec Handbook 498', '<p>Hidden home.</p>', array( 'post_status' => 'private' ) );
update_post_meta( $support_home_id, '_wp_mem_wiki_home', '1' );
update_post_meta( $eng_home_id, '_wp_mem_wiki_home', '1' );
update_post_meta( $secret_home_id, '_wp_mem_wiki_home', '1' );

$support_uncat_id   = $nav_page( 'On-Call Checklist 498', '<p>Uncategorized page.</p>', array( 'post_parent' => $support_home_id ) );
$support_guide_id   = $nav_page( 'Escalation Guide 498', '<p>Escalation steps.</p>', array( 'post_parent' => $support_home_id ) );
$support_private_id = $nav_page( 'Internal Billing Playbook 498', '<p>Private billing.</p>', array( 'post_parent' => $support_home_id, 'post_status' => 'private' ) );
$eng_guide_id       = $nav_page( 'Release Guide 498', '<p>Release steps.</p>', array( 'post_parent' => $eng_home_id ) );
$secret_child_id    = $nav_page( 'Exec Board Brief 498', '<p>Granted child under secret home.</p>', array( 'post_parent' => $secret_home_id, 'post_status' => 'private' ) );
update_post_meta( $support_guide_id, '_wp_mem_wiki_category', 'guide' );
update_post_meta( $eng_guide_id, '_wp_mem_wiki_category', 'guide' );

// Shared interface: get_readable_homes() lists readable homes for admin, hides private home from reader.
$admin_homes = WP_Mem_Feature_38_Wiki::get_readable_homes( 1 );
$admin_home_ids = array_column( $admin_homes, 'id' );
mcp_assert(
	in_array( $support_home_id, $admin_home_ids, true )
		&& in_array( $eng_home_id, $admin_home_ids, true )
		&& in_array( $secret_home_id, $admin_home_ids, true ),
	'#38/#498 get_readable_homes returns explicit opted-in homes for admin'
);

// Opted-in handbook starts with default Guides/Policies/Decisions and automatically includes uncategorized pages.
$support_initial = mcp_call( 'get-wiki-index', array( 'rootPageId' => $support_home_id ) );
mcp_assert( true === $support_initial['includeUncategorized'], '#38/#498 opted-in home exposes includeUncategorized=true' );
mcp_assert( true === $support_initial['canManageSections'], '#38/#498 admin has canManageSections=true' );
mcp_assert(
	array( 'guides', 'policies', 'decisions' ) === array_column( $support_initial['sectionDefinitions'], 'key' ),
	'#38/#498 new handbook starts with Guides, Policies, Decisions defaults'
);
mcp_assert(
	in_array( $support_uncat_id, array_column( $support_initial['sections']['uncategorized'], 'id' ), true ),
	'#38/#498 uncategorized page is automatically discoverable in opted-in handbook'
);
mcp_assert(
	in_array( $support_guide_id, array_column( $support_initial['sections']['guides'], 'id' ), true ),
	'#38/#498 legacy guide assignment preserved under Guides section'
);

// Add custom sections to Support Handbook and Secret Handbook; verify Engineering Handbook stays unchanged.
$add_triage = mcp_call(
	'manage-wiki-sections',
	array(
		'rootPageId' => $support_home_id,
		'action'     => 'add',
		'label'      => 'Troubleshooting',
	)
);
mcp_assert( true === $add_triage['ok'] && 'troubleshooting' === $add_triage['section']['key'], '#38/#498 add Troubleshooting section to Support Handbook' );

$add_faqs = mcp_call(
	'manage-wiki-sections',
	array(
		'rootPageId' => $support_home_id,
		'action'     => 'add',
		'label'      => 'FAQs',
	)
);
mcp_assert( true === $add_faqs['ok'] && 'faqs' === $add_faqs['section']['key'], '#38/#498 add FAQs section to Support Handbook' );

mcp_call(
	'manage-wiki-sections',
	array(
		'rootPageId' => $secret_home_id,
		'action'     => 'add',
		'label'      => 'Secret Board Minutes',
	)
);
mcp_call(
	'set-wiki-page-section',
	array(
		'pageId'     => $secret_child_id,
		'section'    => 'secret-board-minutes',
		'rootPageId' => $secret_home_id,
	)
);

// The author can review their own draft without reading its private handbook.
$writer_draft = $nav_page( 'Writer note 498', '', array( 'post_parent' => $secret_home_id, 'post_author' => $writer_id, 'post_status' => 'draft' ) );
mcp_call( 'set-wiki-page-section', array( 'pageId' => $writer_draft, 'section' => 'secret-board-minutes' ) );
wp_set_current_user( $writer_id );
$writer_review = mcp_call( 'review-wiki-page', array( 'pageId' => $writer_draft, 'status' => 'verified' ) );
mcp_assert( null === $writer_review['page']['section'] && null === $writer_review['page']['sectionLabel'] && null === $writer_review['page']['wikiCategory'], '#38 (#498) the review response hides private handbook sections' );
mcp_denied( 'review-wiki-page', array( 'pageId' => $writer_draft, 'status' => 'needs_review', 'category' => '' ), 403 );
mcp_denied( 'set-wiki-page-section', array( 'pageId' => $writer_draft, 'section' => 'guides' ), 403 );
wp_set_current_user( 1 );
mcp_assert( 'secret-board-minutes' === get_post_meta( $writer_draft, '_wp_mem_wiki_category', true ) && 'verified' === get_post_meta( $writer_draft, '_wp_mem_wiki_review_status', true ), '#38 (#498) denied section updates do not change the page' );
wp_delete_post( $writer_draft, true );

// Reject duplicate, empty, overly long, and reserved section names; reject non-wiki-home target.
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => 'troubleshooting' ), 409 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => '   ' ), 400 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => str_repeat( 'a', 81 ) ), 400 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => 'Uncategorized' ), 400 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => 'All' ), 400 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $wiki_outside_id, 'action' => 'add', 'label' => 'Notes' ), 400 );

// Rename Guides -> How-Tos on Support Handbook: stable key 'guides' preserved, legacy page stays in guides, Engineering untouched.
$rename_guides = mcp_call(
	'manage-wiki-sections',
	array(
		'rootPageId' => $support_home_id,
		'action'     => 'rename',
		'sectionKey' => 'guides',
		'label'      => 'How-Tos',
	)
);
mcp_assert( 'guides' === $rename_guides['section']['key'] && 'How-Tos' === $rename_guides['section']['label'], '#38/#498 rename keeps stable key guides' );
mcp_assert( 'How-Tos' === $rename_guides['index']['sections']['guides'][0]['sectionLabel'], '#38/#498 renamed section updates entry sectionLabel' );

$eng_after_support_edit = mcp_call( 'get-wiki-index', array( 'rootPageId' => $eng_home_id ) );
mcp_assert(
	array( 'Guides', 'Policies', 'Decisions' ) === array_column( $eng_after_support_edit['sectionDefinitions'], 'label' ),
	'#38/#498 changing Support Handbook sections leaves Engineering Handbook unchanged'
);

// An editor tab opened before an agent assigned a section must not undo the assignment.
$section_route = '/wp/v2/pages/' . $support_guide_id;
$read_snapshot = new WP_REST_Request( 'GET', $section_route );
$read_snapshot->set_param( 'context', 'edit' );
$snapshot_meta = rest_do_request( $read_snapshot )->get_data()['meta'];
mcp_assert( 'guide' === $snapshot_meta['_wp_mem_wiki_category'], '#38/#498 page editor can read its original section' );
mcp_call( 'set-wiki-page-section', array( 'pageId' => $support_guide_id, 'section' => 'faqs' ) );
$stale_save = new WP_REST_Request( 'POST', $section_route );
$stale_save->set_param( 'content', '<p>Updated escalation steps.</p>' );
$stale_save->set_param( 'meta', $snapshot_meta );
mcp_assert( 200 === rest_do_request( $stale_save )->get_status(), '#38/#498 stale page can still save content' );
$saved_guide = mcp_call( 'get-document', array( 'pageId' => $support_guide_id ) );
mcp_assert( 'faqs' === $saved_guide['wiki']['section'] && str_contains( get_post_field( 'post_content', $support_guide_id ), 'Updated escalation' ), '#38/#498 page edit preserves the newer agent assignment' );
$explicit_section = new WP_REST_Request( 'POST', $section_route );
$explicit_section->set_param( 'meta', array( '_wp_mem_wiki_category' => 'guide' ) );
mcp_assert( 200 === rest_do_request( $explicit_section )->get_status() && 'guide' === get_post_meta( $support_guide_id, '_wp_mem_wiki_category', true ), '#38/#498 explicit legacy category-only patch still assigns a section' );

// Review Escalation Guide as Editor (user 2), then reorganize its section as Admin (user 1) via set-wiki-page-section:
// verify review status, reviewer ID, reviewedAt, reviewNote, post_author, post_status, and post_parent stay completely intact!
wp_set_current_user( 2 );
foreach ( array( 'policies' => 'policy', 'decisions' => 'decision', 'guides' => 'guide' ) as $key => $legacy ) {
	$alias_review = mcp_call( 'review-wiki-page', array( 'pageId' => $support_guide_id, 'status' => 'needs_review', 'section' => $key, 'category' => $legacy ) );
	mcp_assert( $key === $alias_review['page']['section'] && $legacy === $alias_review['page']['wikiCategory'], '#38 (#498) review accepts matching section and category for ' . $key );
}
mcp_denied( 'review-wiki-page', array( 'pageId' => $support_guide_id, 'status' => 'verified', 'section' => 'guides', 'category' => 'decision' ), 400 );
mcp_assert( 'needs_review' === get_post_meta( $support_guide_id, '_wp_mem_wiki_review_status', true ), '#38 (#498) a conflicting category cannot change verification' );
$editor_review = mcp_call(
	'review-wiki-page',
	array(
		'pageId'     => $support_guide_id,
		'status'     => 'verified',
		'note'       => 'Editor verified escalation steps',
		'rootPageId' => $support_home_id,
	)
);
$orig_reviewed_at = $editor_review['page']['reviewedAt'];
$orig_post        = get_post( $support_guide_id );

wp_set_current_user( 1 );
$moved_sec = mcp_call(
	'set-wiki-page-section',
	array(
		'pageId'     => $support_guide_id,
		'section'    => 'troubleshooting',
		'rootPageId' => $support_home_id,
	)
);
mcp_assert( true === $moved_sec['ok'] && 'troubleshooting' === $moved_sec['page']['section'] && 'Troubleshooting' === $moved_sec['page']['sectionLabel'], '#38/#498 set-wiki-page-section assigns custom section' );
mcp_assert(
	'verified' === $moved_sec['page']['reviewStatus']
		&& 2 === $moved_sec['page']['reviewedBy']
		&& $orig_reviewed_at === $moved_sec['page']['reviewedAt']
		&& 'Editor verified escalation steps' === $moved_sec['page']['reviewNote'],
	'#38/#498 reorganizing section preserves reviewer metadata without recounting verification'
);
$after_sec_post = get_post( $support_guide_id );
mcp_assert(
	(int) $orig_post->post_author === (int) $after_sec_post->post_author
		&& $orig_post->post_status === $after_sec_post->post_status
		&& (int) $orig_post->post_parent === (int) $after_sec_post->post_parent,
	'#38/#498 reorganizing section does not alter author, status, or parent'
);

// Assign custom section to unreviewed page -> stays unreviewed (never counts as verification!).
$assign_unrev = mcp_call(
	'set-wiki-page-section',
	array(
		'pageId'     => $support_uncat_id,
		'section'    => 'faqs',
		'rootPageId' => $support_home_id,
	)
);
mcp_assert( 'faqs' === $assign_unrev['page']['section'] && null === $assign_unrev['page']['reviewStatus'] && null === $assign_unrev['page']['reviewedBy'], '#38/#498 assigning section to unreviewed page never marks it reviewed' );

// Also assign private page under Support to FAQs to test permission-filtered counts.
mcp_call(
	'set-wiki-page-section',
	array(
		'pageId'     => $support_private_id,
		'section'    => 'faqs',
		'rootPageId' => $support_home_id,
	)
);

// Reject assigning a Support custom section to an Engineering page.
mcp_denied( 'set-wiki-page-section', array( 'pageId' => $eng_guide_id, 'section' => 'troubleshooting' ), 400 );

// Dynamic filtering on get-wiki-index by custom section, uncategorized, and query matching custom section label; reject conflicting filters.
$filter_faqs = mcp_call( 'get-wiki-index', array( 'rootPageId' => $support_home_id, 'section' => 'faqs' ) );
mcp_assert( 2 === $filter_faqs['totalPages'] && 2 === count( $filter_faqs['sections']['faqs'] ), '#38/#498 admin sees both public and private FAQs when filtering by custom section' );
$filter_by_label = mcp_call( 'get-wiki-index', array( 'rootPageId' => $support_home_id, 'query' => 'Troubleshooting' ) );
mcp_assert( 1 === $filter_by_label['totalPages'] && $support_guide_id === $filter_by_label['sections']['troubleshooting'][0]['id'], '#38/#498 query matches custom section label' );
$matched_counts = array_column( $filter_by_label['sectionDefinitions'], 'count', 'key' );
$choice_counts  = array_column( $filter_by_label['availableSections'], 'count', 'key' );
mcp_assert( 0 === $matched_counts['faqs'] && 2 === $choice_counts['faqs'], '#38/#497 filtered groups match their entries and inventory choices retain readable totals' );
mcp_denied( 'get-wiki-index', array( 'rootPageId' => $support_home_id, 'section' => 'faqs', 'category' => 'guide' ), 400 );

// Restricted reader checks: hidden private handbook & section name, filtered FAQs count, direct-grant child does not leak hidden home section name, denied writes.
$secret_child_grant = $nav_grant( $secret_child_id, 3, 'view' );
wp_set_current_user( 3 );
$reader_support = mcp_call( 'get-wiki-index', array( 'rootPageId' => $support_home_id ) );
mcp_assert( false === $reader_support['canManageSections'], '#38/#498 reader has canManageSections=false' );
mcp_assert( ! in_array( $secret_home_id, array_column( $reader_support['homes'], 'id' ), true ), '#38/#498 private handbook omitted from reader homes' );
$reader_faqs_def = array_values( array_filter( $reader_support['sectionDefinitions'], static fn( $d ) => 'faqs' === $d['key'] ) )[0] ?? null;
mcp_assert( is_array( $reader_faqs_def ) && 1 === $reader_faqs_def['count'], '#38/#498 reader section count excludes restricted private page' );
mcp_assert( ! str_contains( wp_json_encode( $reader_support ), 'Internal Billing Playbook 498' ), '#38/#498 restricted page title omitted from reader wiki index' );

$reader_secret_index = mcp_call( 'get-wiki-index', array( 'rootPageId' => $secret_home_id ) );
mcp_assert( 0 === $reader_secret_index['rootPageId'] && empty( $reader_secret_index['sectionDefinitions'] ), '#38/#498 private handbook returns empty index and no section names for reader' );
mcp_assert( ! str_contains( wp_json_encode( $reader_secret_index ), 'Secret Board Minutes' ), '#38/#498 private handbook custom section name never leaked to reader' );

$reader_secret_child_doc = mcp_call( 'get-document', array( 'pageId' => $secret_child_id ) );
mcp_assert( ! str_contains( wp_json_encode( $reader_secret_child_doc ), 'Secret Board Minutes' ), '#38/#498 direct grant on child page does not leak hidden wiki home section name' );

// Reader denied writes to manage-wiki-sections and set-wiki-page-section via Abilities REST and MCP.
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => 'Reader Section' ), 403 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'rename', 'sectionKey' => 'faqs', 'label' => 'Hacked' ), 403 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'remove', 'sectionKey' => 'faqs' ), 403 );
mcp_denied( 'set-wiki-page-section', array( 'pageId' => $support_guide_id, 'section' => 'faqs' ), 403 );
mcp_denied( 'set-wiki-page-section', array( 'pageId' => $support_guide_id, 'section' => '' ), 403 );

// Unauthenticated caller denied writes.
wp_set_current_user( 0 );
mcp_denied( 'manage-wiki-sections', array( 'rootPageId' => $support_home_id, 'action' => 'add', 'label' => 'Anon' ) );
mcp_denied( 'set-wiki-page-section', array( 'pageId' => $support_guide_id, 'section' => 'faqs' ) );

// Remove Troubleshooting from Support Handbook: Escalation Guide becomes uncategorized with review metadata intact!
wp_set_current_user( 1 );
$nav_revoke( $secret_child_id, $secret_child_grant );
$remove_triage = mcp_call(
	'manage-wiki-sections',
	array(
		'rootPageId' => $support_home_id,
		'action'     => 'remove',
		'sectionKey' => 'troubleshooting',
	)
);
mcp_assert( true === $remove_triage['ok'] && 1 === $remove_triage['affectedCount'], '#38/#498 removing section reports affected visible page count' );
mcp_assert(
	in_array( $support_guide_id, array_column( $remove_triage['index']['sections']['uncategorized'], 'id' ), true ),
	'#38/#498 page from removed section remains discoverable under uncategorized'
);
$uncat_entry = array_values( array_filter( $remove_triage['index']['sections']['uncategorized'], static fn( $e ) => $support_guide_id === $e['id'] ) )[0] ?? null;
mcp_assert(
	is_array( $uncat_entry )
		&& 'verified' === $uncat_entry['reviewStatus']
		&& 2 === $uncat_entry['reviewedBy']
		&& $orig_reviewed_at === $uncat_entry['reviewedAt'],
	'#38/#498 removing section preserves reviewer metadata on affected page'
);

// Cross-wiki move: move On-Call Checklist (section: faqs in Support) into Engineering Handbook (no faqs) -> section cleared without applying unrelated section!
mcp_call( 'move-page', array( 'pageId' => $support_uncat_id, 'parentId' => $eng_home_id ) );
$eng_after_move = mcp_call( 'get-wiki-index', array( 'rootPageId' => $eng_home_id ) );
mcp_assert(
	in_array( $support_uncat_id, array_column( $eng_after_move['sections']['uncategorized'], 'id' ), true ),
	'#38/#498 page moved to wiki without matching section becomes uncategorized instead of silently taking unrelated section'
);

// Cross-wiki move with renamed key: move Release Guide (guides='Guides' in Engineering) into Support (guides='How-Tos') -> cleared instead of filing under How-Tos!
mcp_call( 'move-page', array( 'pageId' => $eng_guide_id, 'parentId' => $support_home_id ) );
$support_after_move = mcp_call( 'get-wiki-index', array( 'rootPageId' => $support_home_id ) );
mcp_assert(
	in_array( $eng_guide_id, array_column( $support_after_move['sections']['uncategorized'], 'id' ), true )
		&& empty( $support_after_move['sections']['guides'] ),
	'#38/#498 page moved to wiki where same key was renamed becomes uncategorized'
);

// Clear section explicitly via set-wiki-page-section with empty string.
$cleared_sec = mcp_call( 'set-wiki-page-section', array( 'pageId' => $support_private_id, 'section' => '', 'rootPageId' => $support_home_id ) );
mcp_assert( null === $cleared_sec['page']['section'] && null === $cleared_sec['page']['wikiCategory'], '#38/#498 empty section clears assignment' );

// Clean up #498 fixture homes so subsequent suites see the original wiki state cleanly.
foreach ( array( $secret_child_id, $secret_home_id, $support_private_id, $support_guide_id, $support_uncat_id, $eng_guide_id, $support_home_id, $eng_home_id ) as $cleanup_id ) {
	wp_trash_post( $cleanup_id );
}

// #38/#497 — All pages & Pages I own inventory: uncategorized/unreviewed inclusion, credited post_author
// ownership distinct from reviewer, shared _wp_mem_wiki_home / get_readable_homes() discovery, sorting,
// owner/section/reviewStatus filters, pagination, reassignment, and active-filter revocation parity.
wp_set_current_user( 1 );
$wiki_497_home_id    = $nav_page( 'Handbook 497', '<p>Shared team handbook home.</p>' );
$wiki_497_priv_home  = $nav_page( 'Private Handbook 497', '<p>Restricted home.</p>', array( 'post_status' => 'private' ) );
update_post_meta( $wiki_497_home_id, '_wp_mem_wiki_home', '1' );
update_post_meta( $wiki_497_priv_home, '_wp_mem_wiki_home', '1' );

$wiki_497_author_id = wp_insert_user(
	array(
		'user_login'   => 'wikiauthor497',
		'display_name' => 'Maya Author',
		'user_email'   => 'wikiauthor497@example.test',
		'user_pass'    => 'WikiAuthor497!Pass',
		'role'         => 'editor',
	)
);
mcp_assert( is_int( $wiki_497_author_id ) && $wiki_497_author_id > 0, '#38/#497 created second author account' );

$w497_uncat_id = $nav_page( 'Alpha Uncategorized', '<p>Unreviewed uncategorized member.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_author' => $wiki_497_author_id ) );
$w497_guide_id = $nav_page( 'Beta Operations Guide', '<p>Needs review by Maya.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_author' => $wiki_497_author_id ) );
$w497_admin_id = $nav_page( 'Gamma Admin Policy', '<p>Owned by admin.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_author' => 1 ) );
$w497_priv_id  = $nav_page( 'Delta Restricted Note', '<p>Private Maya note.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_author' => $wiki_497_author_id, 'post_status' => 'private' ) );
update_post_meta( $w497_guide_id, '_wp_mem_wiki_category', 'guide' );
update_post_meta( $w497_admin_id, '_wp_mem_wiki_category', 'policy' );

// Admin reviews Maya's guide so owner (Maya) and reviewer (admin) are distinct.
mcp_call(
	'review-wiki-page',
	array(
		'pageId'     => $w497_guide_id,
		'status'     => 'needs_review',
		'note'       => 'Confirm escalation contact',
		'rootPageId' => $wiki_497_home_id,
	)
);
mcp_call(
	'review-wiki-page',
	array(
		'pageId'     => $w497_admin_id,
		'status'     => 'verified',
		'note'       => 'Checked Q2',
		'rootPageId' => $wiki_497_home_id,
	)
);

// Shared interface WP_Mem_Feature_38_Wiki::get_readable_homes() returns only readable homes.
$admin_homes = WP_Mem_Feature_38_Wiki::get_readable_homes( 1 );
$admin_home_ids = array_column( $admin_homes, 'id' );
mcp_assert( in_array( $wiki_497_home_id, $admin_home_ids, true ) && in_array( $wiki_497_priv_home, $admin_home_ids, true ), '#38/#497 admin get_readable_homes() includes readable explicit homes' );
$reader_homes = WP_Mem_Feature_38_Wiki::get_readable_homes( 3 );
$reader_home_ids = array_column( $reader_homes, 'id' );
mcp_assert( in_array( $wiki_497_home_id, $reader_home_ids, true ) && ! in_array( $wiki_497_priv_home, $reader_home_ids, true ), '#38/#497 reader get_readable_homes() excludes private wiki home' );

// Opted-in home includes uncategorized section and all 4 readable members for admin, matching direct REST.
$w497_all_mcp  = mcp_call(
	'get-wiki-index',
	array(
		'rootPageId'    => $wiki_497_home_id,
		'view'          => 'all_pages',
		'sortBy'        => 'title',
		'sortDirection' => 'asc',
		'page'          => 1,
		'perPage'       => 2,
	)
);
$w497_all_rest = wp_mem_mcp_request(
	'GET',
	'/wiki/index',
	array(
		'root_page_id'          => $wiki_497_home_id,
		'view'                  => 'all_pages',
		'include_uncategorized' => true,
		'sort_by'               => 'title',
		'sort_direction'        => 'asc',
		'page'                  => 1,
		'per_page'              => 2,
	)
);
mcp_assert( true === $w497_all_mcp['isWikiHome'] && 4 === $w497_all_mcp['totalPages'] && 2 === $w497_all_mcp['unreviewedCount'], '#38/#497 All pages includes uncategorized and unreviewed members on opted-in home' );
mcp_assert( isset( $w497_all_mcp['sections']['uncategorized'] ) && 2 === count( $w497_all_mcp['sections']['uncategorized'] ), '#38/#497 opted-in home sections includes uncategorized bucket' );
mcp_assert( 2 === count( $w497_all_mcp['items'] ) && 2 === $w497_all_mcp['pagination']['totalPages'] && true === $w497_all_mcp['pagination']['hasMore'], '#38/#497 pagination slices page 1 of 2 deterministically' );
mcp_assert( $w497_all_mcp['items'][0]['id'] === $w497_uncat_id && $w497_all_mcp['items'][1]['id'] === $w497_guide_id, '#38/#497 title ASC ordering matches expected IDs' );
mcp_assert( $w497_all_mcp['items'][1]['ownerId'] === $wiki_497_author_id && 'Maya Author' === $w497_all_mcp['items'][1]['ownerName'] && 1 === $w497_all_mcp['items'][1]['reviewedBy'], '#38/#497 owner (post_author) and reviewer stay distinct' );
mcp_assert( array_column( $w497_all_mcp['items'], 'id' ) === array_column( $w497_all_rest['items'], 'id' ) && $w497_all_mcp['pagination'] === $w497_all_rest['pagination'], '#38/#497 Abilities/MCP and direct REST return identical paged items' );

// Page 2 and descending sort.
$w497_page2 = mcp_call(
	'get-wiki-index',
	array(
		'rootPageId'    => $wiki_497_home_id,
		'view'          => 'all_pages',
		'sortBy'        => 'title',
		'sortDirection' => 'asc',
		'page'          => 2,
		'perPage'       => 2,
	)
);
mcp_assert( 2 === $w497_page2['pagination']['page'] && false === $w497_page2['pagination']['hasMore'] && array_column( $w497_page2['items'], 'id' ) === array( $w497_priv_id, $w497_admin_id ), '#38/#497 page 2 returns remaining sorted items' );

// Second author (Maya) combines Pages I own + Needs review, reviews it, and sees it clear;
// then explicit post_author reassignment moves Alpha Uncategorized from Maya to admin.
wp_set_current_user( $wiki_497_author_id );
$maya_owned_needs = mcp_call(
	'get-wiki-index',
	array(
		'rootPageId'   => $wiki_497_home_id,
		'view'         => 'owned',
		'ownedByMe'    => true,
		'reviewStatus' => 'needs_review',
	)
);
mcp_assert( 1 === $maya_owned_needs['totalPages'] && $maya_owned_needs['items'][0]['id'] === $w497_guide_id, '#38/#497 Pages I own + Needs review isolates Maya owned guide needing review' );

$maya_owned_all = mcp_call(
	'get-wiki-index',
	array(
		'rootPageId' => $wiki_497_home_id,
		'ownedByMe'  => true,
		'section'    => 'uncategorized',
	)
);
mcp_assert( 2 === $maya_owned_all['totalPages'], '#38/#497 ownedByMe + section=uncategorized finds Maya uncategorized pages' );

// Explicit post_author reassignment moves Alpha Uncategorized to admin without copying or altering reviewer metadata.
wp_set_current_user( 1 );
wp_update_post( array( 'ID' => $w497_uncat_id, 'post_author' => 1 ) );
clean_post_cache( $w497_uncat_id );
$admin_owned_after = mcp_call(
	'get-wiki-index',
	array(
		'rootPageId' => $wiki_497_home_id,
		'view'       => 'owned',
		'sortBy'     => 'title',
	)
);
mcp_assert( array_column( $admin_owned_after['items'], 'id' ) === array( $w497_uncat_id, $w497_admin_id ), '#38/#497 reassigned page immediately appears in new owner Pages I own with same ID' );
wp_set_current_user( $wiki_497_author_id );
$maya_owned_after = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'owned' ) );
mcp_assert( ! in_array( $w497_uncat_id, array_column( $maya_owned_after['items'], 'id' ), true ), '#38/#497 reassigned page leaves previous owner Pages I own' );

// Reader permissions: private page excluded from rows, owner counts, totals, and pagination;
// granting then revoking private page while filtering by owner removes it everywhere; review denied.
wp_set_current_user( 3 );
$reader_before_grant = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'all_pages', 'ownerId' => $wiki_497_author_id ) );
mcp_assert( 1 === $reader_before_grant['totalPages'] && array_column( $reader_before_grant['items'], 'id' ) === array( $w497_guide_id ), '#38/#497 reader filtered by owner excludes private page' );
mcp_assert( false === $reader_before_grant['items'][0]['canReview'], '#38/#497 reader inventory rows have canReview=false' );
mcp_denied( 'review-wiki-page', array( 'pageId' => $w497_guide_id, 'status' => 'verified' ), 403 );
// Private home scoped by rootPageId returns empty index without leaking title or pages.
$reader_priv_home = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_priv_home, 'view' => 'all_pages' ) );
mcp_assert( 0 === $reader_priv_home['rootPageId'] && null === $reader_priv_home['rootTitle'] && 0 === $reader_priv_home['totalPages'], '#38/#497 private wiki home hidden from reader even when queried by rootPageId' );

wp_set_current_user( 1 );
$w497_grant_id = $nav_grant( $w497_priv_id, 3, 'view' );
wp_set_current_user( 3 );
$reader_granted = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'all_pages', 'ownerId' => $wiki_497_author_id ) );
mcp_assert( 2 === $reader_granted['totalPages'] && in_array( $w497_priv_id, array_column( $reader_granted['items'], 'id' ), true ), '#38/#497 granted private page appears under active owner filter' );

wp_set_current_user( 1 );
$nav_revoke( $w497_priv_id, $w497_grant_id );
wp_set_current_user( 3 );
$reader_revoked = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'all_pages', 'ownerId' => $wiki_497_author_id ) );
mcp_assert( 1 === $reader_revoked['totalPages'] && ! in_array( $w497_priv_id, array_column( $reader_revoked['items'], 'id' ), true ), '#38/#497 revoked page disappears from rows, totals, and pagination under active filter' );

// Verify restricted-only owner disappears completely from reader's owners facet list.
wp_set_current_user( 1 );
$wiki_497_solo_owner = wp_insert_user(
	array(
		'user_login'   => 'wikisolo497',
		'display_name' => 'Solo Hidden Owner',
		'user_email'   => 'wikisolo497@example.test',
		'user_pass'    => 'WikiSolo497!Pass',
		'role'         => 'editor',
	)
);
$w497_solo_priv = $nav_page( 'Solo Secret Page', '<p>Only private.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_author' => $wiki_497_solo_owner, 'post_status' => 'private' ) );
wp_set_current_user( 3 );
$reader_owners_check = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'all_pages' ) );
mcp_assert( ! in_array( $wiki_497_solo_owner, array_column( $reader_owners_check['owners'], 'id' ), true ), '#38/#497 owner with only unreadable pages is excluded from reader owner choices' );
mcp_assert( false === stripos( wp_json_encode( $reader_owners_check ), 'Solo Hidden Owner' ), '#38/#497 hidden owner display name is never leaked to reader' );

// Regression #497 thread 1: custom section keys (_wp_mem_wiki_sections / _wp_mem_wiki_section_home / _wp_mem_wiki_category)
// persist through real WP update_post_meta(), surface in sectionDefinitions and section filters, and reject invalid/foreign assignments.
wp_set_current_user( 1 );
$w497_support_home = $nav_page( 'Support Handbook 497', '<p>Support wiki.</p>' );
update_post_meta( $w497_support_home, '_wp_mem_wiki_home', '1' );
update_post_meta(
	$w497_support_home,
	'_wp_mem_wiki_sections',
	array(
		array( 'key' => 'troubleshooting', 'label' => 'Troubleshooting' ),
		array( 'key' => 'faqs', 'label' => 'FAQs' ),
	)
);
$w497_support_page = $nav_page( 'Resetting Two-Factor Auth', '<p>Recovery steps.</p>', array( 'post_parent' => $w497_support_home, 'post_author' => $wiki_497_author_id ) );
update_post_meta( $w497_support_page, '_wp_mem_wiki_category', 'troubleshooting' );
update_post_meta( $w497_support_page, '_wp_mem_wiki_section_home', $w497_support_home );
mcp_assert( 'troubleshooting' === get_post_meta( $w497_support_page, '_wp_mem_wiki_category', true ), '#38/#497 custom section key persists through real WordPress meta sanitization' );

$w497_support_idx = mcp_call( 'get-wiki-index', array( 'rootPageId' => $w497_support_home, 'view' => 'all_pages', 'section' => 'troubleshooting' ) );
mcp_assert( 1 === $w497_support_idx['totalPages'] && $w497_support_idx['items'][0]['id'] === $w497_support_page, '#38/#497 custom section key resolves and filters in get-wiki-index' );
mcp_assert( 'troubleshooting' === $w497_support_idx['items'][0]['section'] && 'Troubleshooting' === $w497_support_idx['items'][0]['sectionLabel'] && null === $w497_support_idx['items'][0]['wikiCategory'], '#38/#497 custom section exposes key, label, and null legacy wikiCategory' );
mcp_assert( array_column( $w497_support_idx['sectionDefinitions'], 'key' ) === array( 'troubleshooting', 'faqs' ), '#38/#497 sectionDefinitions reflects #498 _wp_mem_wiki_sections data model' );

// Reject invalid or foreign section assignment in direct REST review endpoint while preserving valid custom/legacy writes.
$invalid_sec_res = wp_mem_mcp_request(
	'POST',
	'/wiki/pages/' . $w497_support_page . '/review',
	array(
		'status'   => 'verified',
		'category' => 'nonexistent_section',
	)
);
mcp_assert( is_wp_error( $invalid_sec_res ) && 400 === (int) ( $invalid_sec_res->get_error_data()['status'] ?? 0 ), '#38/#497 invalid section assignment rejected with HTTP 400' );
$foreign_sec_res = wp_mem_mcp_request(
	'POST',
	'/wiki/pages/' . $w497_support_page . '/review',
	array(
		'status'   => 'verified',
		'category' => 'guide',
	)
);
mcp_assert( is_wp_error( $foreign_sec_res ) && 400 === (int) ( $foreign_sec_res->get_error_data()['status'] ?? 0 ), '#38/#497 foreign legacy section not defined in custom handbook rejected with HTTP 400' );

// Foreign _wp_mem_wiki_section_home from another handbook does not silently apply across handbooks.
$w497_foreign_page = $nav_page( 'Moved From Handbook', '<p>Moved page.</p>', array( 'post_parent' => $w497_support_home ) );
update_post_meta( $w497_foreign_page, '_wp_mem_wiki_category', 'troubleshooting' );
update_post_meta( $w497_foreign_page, '_wp_mem_wiki_section_home', $wiki_497_home_id );
$w497_foreign_idx = mcp_call( 'get-wiki-index', array( 'rootPageId' => $w497_support_home, 'view' => 'all_pages', 'section' => 'uncategorized' ) );
mcp_assert( in_array( $w497_foreign_page, array_column( $w497_foreign_idx['items'], 'id' ), true ), '#38/#497 page with foreign _wp_mem_wiki_section_home falls back to uncategorized' );

// Regression #497 meta box & viewer-aware section protection:
// 1. Authorized editor with readable handbook sees custom sections selected, preserves custom section on
//    unrelated/missing-field save and ordinary save, and can intentionally clear it.
ob_start();
WP_Mem_Feature_38_Wiki::render_meta_box( get_post( $w497_support_page ) );
$admin_mb_html = (string) ob_get_clean();
mcp_assert( str_contains( $admin_mb_html, 'value="troubleshooting"' ) && str_contains( $admin_mb_html, 'Troubleshooting' ) && str_contains( $admin_mb_html, 'value="faqs"' ), '#38/#497 meta box renders custom handbook sections' );
mcp_assert( 1 === preg_match( '/<option\s+value="troubleshooting"[^>]*selected/i', $admin_mb_html ), '#38/#497 meta box selects active custom section' );

$saved_post = $_POST;
try {
	// Missing wp_mem_wiki_category field on an unrelated save preserves existing custom section.
	$_POST = array(
		'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
	);
	WP_Mem_Feature_38_Wiki::save_meta_box( $w497_support_page, get_post( $w497_support_page ) );
	mcp_assert( 'troubleshooting' === get_post_meta( $w497_support_page, '_wp_mem_wiki_category', true ) && $w497_support_home === (int) get_post_meta( $w497_support_page, '_wp_mem_wiki_section_home', true ), '#38/#497 missing-field meta box save preserves custom section' );

	// Intentional clearing when allowed removes section assignment.
	$_POST = array(
		'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
		'wp_mem_wiki_category'          => '',
		'wp_mem_wiki_section_home'      => $w497_support_home,
		'wp_mem_wiki_original_category' => 'troubleshooting',
	);
	WP_Mem_Feature_38_Wiki::save_meta_box( $w497_support_page, get_post( $w497_support_page ) );
	mcp_assert( '' === get_post_meta( $w497_support_page, '_wp_mem_wiki_category', true ) && 0 === (int) get_post_meta( $w497_support_page, '_wp_mem_wiki_section_home', true ) && ! metadata_exists( 'post', $w497_support_page, '_wp_mem_wiki_section_home' ), '#38/#497 intentional meta box clear removes section assignment' );

	// Re-assign custom section via meta box save.
	$_POST = array(
		'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
		'wp_mem_wiki_category'          => 'troubleshooting',
		'wp_mem_wiki_section_home'      => $w497_support_home,
		'wp_mem_wiki_original_category' => '',
	);
	WP_Mem_Feature_38_Wiki::save_meta_box( $w497_support_page, get_post( $w497_support_page ) );
	mcp_assert( 'troubleshooting' === get_post_meta( $w497_support_page, '_wp_mem_wiki_category', true ) && $w497_support_home === (int) get_post_meta( $w497_support_page, '_wp_mem_wiki_section_home', true ), '#38/#497 meta box save persists valid custom section' );
} finally {
	$_POST = $saved_post;
}

// Permitted editor GET /wp/v2/pages/{id}?context=edit preserves readable _wp_mem_wiki_category
// while withholding internal _wp_mem_wiki_section_home and _wp_mem_wiki_sections fields.
$admin_edit_req = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $w497_support_page );
$admin_edit_req->set_param( 'context', 'edit' );
$admin_edit_res  = rest_do_request( $admin_edit_req );
$admin_edit_meta = is_array( $admin_edit_res->get_data()['meta'] ?? null ) ? $admin_edit_res->get_data()['meta'] : array();
mcp_assert( 200 === $admin_edit_res->get_status() && 'troubleshooting' === ( $admin_edit_meta['_wp_mem_wiki_category'] ?? null ), '#38/#497 permitted editor keeps readable _wp_mem_wiki_category on core edit endpoint' );
mcp_assert( ! array_key_exists( '_wp_mem_wiki_section_home', $admin_edit_meta ) && ! array_key_exists( '_wp_mem_wiki_sections', $admin_edit_meta ), '#38/#497 internal section meta fields are not exposed on /wp/v2/pages edit responses' );

// Ordinary core REST title save on a default-sections wiki home never creates empty _wp_mem_wiki_sections meta
// or overrides default Guides/Policies/Decisions.
$default_home_orig_title = get_post( $wiki_497_home_id )->post_title;
$default_home_edit_req   = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $wiki_497_home_id );
$default_home_edit_req->set_param( 'title', $default_home_orig_title . ' Updated' );
$default_home_edit_res  = rest_do_request( $default_home_edit_req );
$default_home_edit_meta = is_array( $default_home_edit_res->get_data()['meta'] ?? null ) ? $default_home_edit_res->get_data()['meta'] : array();
mcp_assert( 200 === $default_home_edit_res->get_status() && ! array_key_exists( '_wp_mem_wiki_sections', $default_home_edit_meta ), '#38/#497 wiki home edit response omits _wp_mem_wiki_sections' );
mcp_assert( ! metadata_exists( 'post', $wiki_497_home_id, '_wp_mem_wiki_sections' ), '#38/#497 ordinary wiki home save does not create empty _wp_mem_wiki_sections meta' );
mcp_assert( array_column( WP_Mem_Feature_38_Wiki::get_sections_for_home( $wiki_497_home_id ), 'key' ) === array( 'guides', 'policies', 'decisions' ), '#38/#497 default Guides/Policies/Decisions survive ordinary wiki home save' );
wp_update_post( array( 'ID' => $wiki_497_home_id, 'post_title' => $default_home_orig_title ) );

// 2. Page editor who can edit a page under a hidden handbook OR behind a restricted intermediate ancestor
//    never receives hidden section keys/labels in review responses, meta box, or list column,
//    cannot probe or clear hidden sections (403), and preserves the hidden section on review-only or page saves.
add_role(
	'wiki_scoped_author_497',
	'Wiki scoped author 497',
	array(
		'read'                 => true,
		'edit_pages'           => true,
		'edit_published_pages' => true,
		'publish_pages'        => true,
	)
);
$w497_scoped_editor_id = wp_insert_user(
	array(
		'user_login'   => 'wikiscoped497',
		'display_name' => 'Scoped Page Editor',
		'user_email'   => 'wikiscoped497@example.test',
		'user_pass'    => 'WikiScoped497!Pass',
		'role'         => 'wiki_scoped_author_497',
	)
);
mcp_assert( is_int( $w497_scoped_editor_id ) && $w497_scoped_editor_id > 0, '#38/#497 created scoped page editor without read_private_pages' );

$w497_hidden_sec_home = $nav_page( 'Secret Ops Wiki 497', '<p>Hidden handbook.</p>', array( 'post_status' => 'private' ) );
update_post_meta( $w497_hidden_sec_home, '_wp_mem_wiki_home', '1' );
update_post_meta(
	$w497_hidden_sec_home,
	'_wp_mem_wiki_sections',
	array( array( 'key' => 'secret_ops', 'label' => 'Secret Ops' ) )
);
$w497_page_under_hidden_home = $nav_page(
	'Editable Under Hidden Home 497',
	'<p>Authored by scoped editor.</p>',
	array( 'post_parent' => $w497_hidden_sec_home, 'post_author' => $w497_scoped_editor_id )
);
update_post_meta( $w497_page_under_hidden_home, '_wp_mem_wiki_category', 'secret_ops' );
update_post_meta( $w497_page_under_hidden_home, '_wp_mem_wiki_section_home', $w497_hidden_sec_home );

$w497_restricted_mid_folder = $nav_page( 'Private Mid Folder 497', '<p>Restricted ancestor.</p>', array( 'post_parent' => $w497_support_home, 'post_status' => 'private' ) );
$w497_page_under_mid_folder = $nav_page(
	'Editable Behind Restricted Folder 497',
	'<p>Authored by scoped editor.</p>',
	array( 'post_parent' => $w497_restricted_mid_folder, 'post_author' => $w497_scoped_editor_id )
);
update_post_meta( $w497_page_under_mid_folder, '_wp_mem_wiki_category', 'troubleshooting' );
update_post_meta( $w497_page_under_mid_folder, '_wp_mem_wiki_section_home', $w497_support_home );

try {
	wp_set_current_user( $w497_scoped_editor_id );
	foreach ( array(
		array( 'id' => $w497_page_under_hidden_home, 'expected_meta' => 'secret_ops', 'expected_home' => $w497_hidden_sec_home, 'secret_label' => 'Secret Ops', 'probe' => 'secret_ops' ),
		array( 'id' => $w497_page_under_mid_folder, 'expected_meta' => 'troubleshooting', 'expected_home' => $w497_support_home, 'secret_label' => 'Troubleshooting', 'probe' => 'troubleshooting' ),
	) as $blocked_case ) {
		$bid = $blocked_case['id'];

		// Review-only update via Abilities REST / local MCP succeeds, preserves hidden meta, and withholds section key/label.
		$rev_only = mcp_call( 'review-wiki-page', array( 'pageId' => $bid, 'status' => 'verified', 'note' => 'Checked copy' ) );
		mcp_assert( 'verified' === $rev_only['page']['reviewStatus'] && null === $rev_only['page']['section'] && null === $rev_only['page']['sectionLabel'] && null === $rev_only['page']['wikiCategory'], '#38/#497 review-only response withholds hidden section key and label' );
		mcp_assert( false === stripos( wp_json_encode( $rev_only['page'] ), $blocked_case['probe'] ) && false === stripos( wp_json_encode( $rev_only['page'] ), $blocked_case['secret_label'] ), '#38/#497 review response never leaks hidden handbook section identifiers or labels' );
		mcp_assert( $blocked_case['expected_meta'] === get_post_meta( $bid, '_wp_mem_wiki_category', true ) && $blocked_case['expected_home'] === (int) get_post_meta( $bid, '_wp_mem_wiki_section_home', true ), '#38/#497 review-only update preserves hidden section meta' );

		// Attempting to clear or change section via Abilities REST/MCP is denied (403).
		mcp_denied( 'review-wiki-page', array( 'pageId' => $bid, 'status' => 'verified', 'category' => '' ), 403 );
		mcp_denied( 'review-wiki-page', array( 'pageId' => $bid, 'status' => 'verified', 'category' => 'guide' ), 403 );

		// Probing actual hidden section key vs bogus key via direct REST both return 403 (no probing oracle).
		foreach ( array( $blocked_case['probe'], 'bogus_probe', '' ) as $attempt_cat ) {
			$probe_res = wp_mem_mcp_request( 'POST', '/wiki/pages/' . $bid . '/review', array( 'status' => 'verified', 'category' => $attempt_cat ) );
			mcp_assert( is_wp_error( $probe_res ) && 403 === (int) ( $probe_res->get_error_data()['status'] ?? 0 ), '#38/#497 direct REST denies probing or clearing hidden section with 403' );
		}
		mcp_assert( $blocked_case['expected_meta'] === get_post_meta( $bid, '_wp_mem_wiki_category', true ), '#38/#497 denied section changes leave hidden section intact' );

		// Meta box omits section selector, never leaks hidden labels, and forged/ordinary saves preserve hidden meta.
		ob_start();
		WP_Mem_Feature_38_Wiki::render_meta_box( get_post( $bid ) );
		$blocked_mb_html = (string) ob_get_clean();
		mcp_assert( ! str_contains( $blocked_mb_html, 'wp_mem_wiki_category' ) && false === stripos( $blocked_mb_html, $blocked_case['secret_label'] ) && false === stripos( $blocked_mb_html, $blocked_case['probe'] ), '#38/#497 meta box hides section selector and hidden labels behind restricted home/ancestor' );

		$_POST = array(
			'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
			'wp_mem_wiki_category'          => '',
			'wp_mem_wiki_section_home'      => $blocked_case['expected_home'],
			'wp_mem_wiki_original_category' => $blocked_case['expected_meta'],
		);
		WP_Mem_Feature_38_Wiki::save_meta_box( $bid, get_post( $bid ) );
		mcp_assert( $blocked_case['expected_meta'] === get_post_meta( $bid, '_wp_mem_wiki_category', true ) && $blocked_case['expected_home'] === (int) get_post_meta( $bid, '_wp_mem_wiki_section_home', true ), '#38/#497 blocked editor cannot clear hidden section via meta box POST' );

		// Pages list column withholds hidden section label behind restricted home or restricted intermediate ancestor.
		ob_start();
		WP_Mem_Feature_38_Wiki::render_pages_column( 'wp_mem_wiki_review', $bid );
		$col_out = (string) ob_get_clean();
		mcp_assert( false === stripos( $col_out, $blocked_case['secret_label'] ) && false === stripos( $col_out, $blocked_case['probe'] ), '#38/#497 Pages list column withholds hidden section behind restricted home or intermediate ancestor' );

		// Core GET /wp/v2/pages/{id}?context=edit withholds raw _wp_mem_wiki_category and _wp_mem_wiki_section_home.
		$core_get_req = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $bid );
		$core_get_req->set_param( 'context', 'edit' );
		$core_get_res  = rest_do_request( $core_get_req );
		$core_get_meta = is_array( $core_get_res->get_data()['meta'] ?? null ) ? $core_get_res->get_data()['meta'] : array();
		mcp_assert( 200 === $core_get_res->get_status(), '#38/#497 scoped editor can fetch own page in core edit context' );
		mcp_assert( ! array_key_exists( '_wp_mem_wiki_category', $core_get_meta ) && ! array_key_exists( '_wp_mem_wiki_section_home', $core_get_meta ) && ! array_key_exists( '_wp_mem_wiki_sections', $core_get_meta ), '#38/#497 core GET ?context=edit withholds _wp_mem_wiki_category, _wp_mem_wiki_section_home, and _wp_mem_wiki_sections behind restricted home or ancestor' );
		mcp_assert( false === stripos( wp_json_encode( $core_get_meta ), $blocked_case['probe'] ), '#38/#497 core GET ?context=edit meta never leaks raw hidden section key' );

		// A stale editor snapshot accompanying an ordinary title edit must neither block the save nor alter hidden data.
		$updated_title = get_post( $bid )->post_title . ' Saved';
		$core_put_req  = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $bid );
		$core_put_req->set_param( 'title', $updated_title );
		$core_put_req->set_param( 'meta', array( '_wp_mem_wiki_category' => 'guide' ) );
		$core_put_res  = rest_do_request( $core_put_req );
		$core_put_meta = is_array( $core_put_res->get_data()['meta'] ?? null ) ? $core_put_res->get_data()['meta'] : array();
		mcp_assert( 200 === $core_put_res->get_status() && $updated_title === get_post( $bid )->post_title, '#38/#497 scoped editor ordinary core REST title save persists' );
		mcp_assert( ! array_key_exists( '_wp_mem_wiki_category', $core_put_meta ) && ! array_key_exists( '_wp_mem_wiki_section_home', $core_put_meta ), '#38/#497 core REST update response still withholds hidden section meta' );
		mcp_assert( $blocked_case['expected_meta'] === get_post_meta( $bid, '_wp_mem_wiki_category', true ) && $blocked_case['expected_home'] === (int) get_post_meta( $bid, '_wp_mem_wiki_section_home', true ), '#38/#497 ordinary core REST title save preserves hidden section assignment' );

		// Direct core REST meta writes to _wp_mem_wiki_category remain forbidden (403) behind restricted home/ancestor.
		foreach ( array( '', 'guide', $blocked_case['probe'] ) as $meta_attempt ) {
			$meta_write_req = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $bid );
			$meta_write_req->set_param( 'meta', array( '_wp_mem_wiki_category' => $meta_attempt ) );
			$meta_write_res = rest_do_request( $meta_write_req );
			mcp_assert( 403 === $meta_write_res->get_status(), '#38/#497 core REST meta write to _wp_mem_wiki_category returns 403 when blocked' );
		}
		mcp_assert( $blocked_case['expected_meta'] === get_post_meta( $bid, '_wp_mem_wiki_category', true ) && $blocked_case['expected_home'] === (int) get_post_meta( $bid, '_wp_mem_wiki_section_home', true ), '#38/#497 forbidden core REST meta writes leave hidden section intact' );
	}
} finally {
	$_POST = $saved_post;
	wp_set_current_user( 1 );
	remove_role( 'wiki_scoped_author_497' );
	foreach ( array( $w497_page_under_mid_folder, $w497_restricted_mid_folder, $w497_page_under_hidden_home, $w497_hidden_sec_home ) as $tmp_id ) {
		wp_trash_post( $tmp_id );
	}
}

// Regression #497 thread 2: nested home visibility & restricted ancestors.
// Outer wiki includes a readable nested home itself, keeps its descendants scoped to that nested home,
// and NEVER crosses a restricted ancestor or hidden nested home into the outer inventory or document context.
$w497_nested_home        = $nav_page( 'Nested Public Wiki 497', '<p>Public nested wiki.</p>', array( 'post_parent' => $wiki_497_home_id ) );
update_post_meta( $w497_nested_home, '_wp_mem_wiki_home', '1' );
$w497_nested_child       = $nav_page( 'Nested Child Guide 497', '<p>Scoped to nested wiki.</p>', array( 'post_parent' => $w497_nested_home ) );
$w497_hidden_nested_home = $nav_page( 'Hidden Nested Wiki 497', '<p>Private nested wiki.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_status' => 'private', 'post_author' => $wiki_497_solo_owner ) );
update_post_meta( $w497_hidden_nested_home, '_wp_mem_wiki_home', '1' );
$w497_granted_under_hidden = $nav_page( 'Granted Under Hidden Home 497', '<p>Directly granted child.</p>', array( 'post_parent' => $w497_hidden_nested_home, 'post_status' => 'private', 'post_author' => $wiki_497_solo_owner ) );
$w497_hidden_folder      = $nav_page( 'Hidden Folder 497', '<p>Private non-home folder.</p>', array( 'post_parent' => $wiki_497_home_id, 'post_status' => 'private', 'post_author' => $wiki_497_solo_owner ) );
$w497_granted_under_folder = $nav_page( 'Granted Under Hidden Folder 497', '<p>Directly granted leaf.</p>', array( 'post_parent' => $w497_hidden_folder, 'post_status' => 'private', 'post_author' => $wiki_497_solo_owner ) );
$g_hidden_home_child     = $nav_grant( $w497_granted_under_hidden, 3, 'view' );
$g_hidden_folder_child   = $nav_grant( $w497_granted_under_folder, 3, 'view' );

wp_set_current_user( 3 );
$reader_home = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'home' ) );
$shared_leaf = array_values( array_filter( $reader_home['sections']['uncategorized'], static fn( $entry ) => $w497_granted_under_folder === $entry['id'] ) )[0] ?? null;
mcp_assert( $shared_leaf && ! in_array( 'Hidden Folder 497', $shared_leaf['path'], true ) && null === $shared_leaf['section'] && ! $shared_leaf['canAssignSection'], '#38/#497 Home keeps a directly shared leaf without its private path or section' );
$reader_outer = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_home_id, 'view' => 'all_pages' ) );
$reader_outer_ids = array_column( $reader_outer['items'], 'id' );
mcp_assert( in_array( $w497_nested_home, $reader_outer_ids, true ), '#38/#497 readable nested home itself appears in outer wiki inventory' );
mcp_assert( ! in_array( $w497_nested_child, $reader_outer_ids, true ), '#38/#497 descendants of readable nested home stay scoped to nested home' );
mcp_assert( ! in_array( $w497_hidden_nested_home, $reader_outer_ids, true ) && ! in_array( $w497_granted_under_hidden, $reader_outer_ids, true ), '#38/#497 hidden nested home and its granted descendant never appear in outer wiki' );
mcp_assert( ! in_array( $w497_hidden_folder, $reader_outer_ids, true ) && ! in_array( $w497_granted_under_folder, $reader_outer_ids, true ), '#38/#497 restricted non-home ancestor blocks its granted descendant from outer wiki' );
mcp_assert( ! in_array( $wiki_497_solo_owner, array_column( $reader_outer['owners'], 'id' ), true ), '#38/#497 owners behind restricted ancestors or nested homes never leak into outer owner choices' );

$reader_nested = mcp_call( 'get-wiki-index', array( 'rootPageId' => $w497_nested_home, 'view' => 'all_pages' ) );
mcp_assert( array_column( $reader_nested['items'], 'id' ) === array( $w497_nested_child ), '#38/#497 nested home index scopes its own descendants' );

$doc_under_hidden_home = mcp_call( 'get-document', array( 'pageId' => $w497_granted_under_hidden ) );
mcp_assert( null === $doc_under_hidden_home['wiki'] || ( false === ( $doc_under_hidden_home['wiki']['inWiki'] ?? true ) && 0 === (int) ( $doc_under_hidden_home['wiki']['rootPageId'] ?? -1 ) ), '#38/#497 document context does not cross hidden nested home into outer wiki' );
$doc_under_hidden_folder = mcp_call( 'get-document', array( 'pageId' => $w497_granted_under_folder ) );
mcp_assert( null === $doc_under_hidden_folder['wiki'] || ( false === ( $doc_under_hidden_folder['wiki']['inWiki'] ?? true ) && 0 === (int) ( $doc_under_hidden_folder['wiki']['rootPageId'] ?? -1 ) ), '#38/#497 document context does not cross restricted ancestor into outer wiki' );

// Regression #497 thread 3: fallback to a single readable home when configured root is hidden,
// while protecting explicit inaccessible rootPageId requests and preserving independent configuredRootPageId.
wp_set_current_user( 1 );
$nav_revoke( $w497_granted_under_hidden, $g_hidden_home_child );
$nav_revoke( $w497_granted_under_folder, $g_hidden_folder_child );
// Temporarily leave only Support Handbook 497 as the single readable explicit home while setting site root to private.
delete_post_meta( $wiki_497_home_id, '_wp_mem_wiki_home' );
delete_post_meta( $w497_nested_home, '_wp_mem_wiki_home' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_497_priv_home ) );

wp_set_current_user( 3 );
$reader_fallback = mcp_call( 'get-wiki-index' );
mcp_assert( $w497_support_home === $reader_fallback['rootPageId'] && 0 === $reader_fallback['configuredRootPageId'], '#38/#497 reader falls back to single readable explicit home when configured root is hidden' );
$reader_explicit_hidden = mcp_call( 'get-wiki-index', array( 'rootPageId' => $wiki_497_priv_home ) );
mcp_assert( 0 === $reader_explicit_hidden['rootPageId'] && null === $reader_explicit_hidden['rootTitle'] && 0 === $reader_explicit_hidden['totalPages'], '#38/#497 explicit inaccessible rootPageId still returns empty index without falling back' );

wp_set_current_user( 1 );
$admin_switched = mcp_call( 'get-wiki-index', array( 'rootPageId' => $w497_support_home ) );
mcp_assert( $w497_support_home === $admin_switched['rootPageId'] && $wiki_497_priv_home === $admin_switched['configuredRootPageId'], '#38/#497 viewing another home keeps configuredRootPageId independent' );

// Clean up #497 wiki homes so subsequent tests keep the legacy root state.
wp_set_current_user( 1 );
foreach ( array( $w497_granted_under_folder, $w497_hidden_folder, $w497_granted_under_hidden, $w497_hidden_nested_home, $w497_nested_child, $w497_nested_home, $w497_foreign_page, $w497_support_page, $w497_support_home, $w497_solo_priv, $w497_priv_id, $w497_admin_id, $w497_guide_id, $w497_uncat_id, $wiki_497_priv_home, $wiki_497_home_id ) as $cleanup_id ) {
	wp_trash_post( $cleanup_id );
}
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );
mcp_feature( 38 );

// ---------------------------------------------------------------------------
// #17 — Permission-aware keyboard command & shortcut guide
// ---------------------------------------------------------------------------
wp_set_current_user( 2 ); // Editor.
$editor_cmds = mcp_call( 'get-command-guide', array( 'platform' => 'mac' ) );
$editor_cmd_ids = array_column( $editor_cmds['commands'], 'id' );
mcp_assert( in_array( 'search', $editor_cmd_ids, true ), '#17 editor sees search shortcut' );
mcp_assert( in_array( 'quick-capture', $editor_cmd_ids, true ), '#17 editor sees quick-capture shortcut' );
mcp_assert( in_array( 'insert-block', $editor_cmd_ids, true ), '#17 editor sees insert-block shortcut' );
mcp_assert( in_array( 'table-cell-navigation', $editor_cmd_ids, true ), '#14/#17 editor sees table cell navigation and exit shortcut' );
mcp_assert( in_array( 'format-bold', $editor_cmd_ids, true ), '#17 editor sees format-bold shortcut' );
mcp_assert( in_array( 'save-page', $editor_cmd_ids, true ), '#17 editor sees save-page shortcut' );
mcp_assert( in_array( 'undo', $editor_cmd_ids, true ), '#17 editor sees undo shortcut' );

$sidebar_lookup = mcp_call( 'get-command-guide', array( 'query' => 'sidebar' ) );
mcp_assert( 1 === $sidebar_lookup['total'] && 'toggle-sidebar' === $sidebar_lookup['commands'][0]['id'] && str_contains( $sidebar_lookup['commands'][0]['description'], 'embedded editor' ), '#17 toggle-sidebar command documents embedded editor routing' );

// Look up a shortcut by query ("Ctrl+S" / "undo") and verify operational equivalents.
$undo_lookup = mcp_call( 'get-command-guide', array( 'query' => 'undo' ) );
mcp_assert( 1 === $undo_lookup['total'] && 'undo' === $undo_lookup['commands'][0]['id'], '#17 editor can look up undo shortcut' );
mcp_assert( in_array( 'wp-mem/restore-revision', $undo_lookup['commands'][0]['abilities'], true ), '#17 undo maps to revision restore ability' );

$search_lookup = mcp_call( 'get-command-guide', array( 'query' => '⌘K', 'platform' => 'mac' ) );
mcp_assert( $search_lookup['total'] >= 1, '#17 lookup by Mac shortcut key works' );
mcp_assert( in_array( 'wp-mem/search-workspace', $search_lookup['commands'][0]['registeredAbilities'], true ), '#17 navigation shortcut reports live registered ability' );

// Reader excludes unauthorized creation/editing/formatting/saving/undo commands.
wp_set_current_user( 3 );
$reader_cmds = mcp_call( 'get-command-guide' );
$reader_cmd_ids = array_column( $reader_cmds['commands'], 'id' );
mcp_assert( in_array( 'search', $reader_cmd_ids, true ), '#17 reader sees search shortcut' );
mcp_assert( in_array( 'jump-to-page', $reader_cmd_ids, true ), '#17 reader sees jump-to-page shortcut' );
mcp_assert( ! in_array( 'quick-capture', $reader_cmd_ids, true ), '#17 reader excluded from quick-capture command' );
mcp_assert( ! in_array( 'new-page', $reader_cmd_ids, true ), '#17 reader excluded from new-page command' );
mcp_assert( ! in_array( 'insert-block', $reader_cmd_ids, true ), '#17 reader excluded from insert-block command' );
mcp_assert( ! in_array( 'table-cell-navigation', $reader_cmd_ids, true ), '#14/#17 reader excluded from table cell editing command' );
mcp_assert( ! in_array( 'format-bold', $reader_cmd_ids, true ), '#17 reader excluded from format-bold command' );
mcp_assert( ! in_array( 'save-page', $reader_cmd_ids, true ), '#17 reader excluded from save-page command' );
mcp_assert( ! in_array( 'undo', $reader_cmd_ids, true ), '#17 reader excluded from undo command' );

// Reader with explicit per-page edit sharing grant gets editor commands for THAT pageId, still no site-wide page creation.
$collab_page_id = $nav_page( 'Shared Editable Draft', '<p>Collab.</p>', array( 'post_status' => 'draft', 'post_author' => 1 ) );
mcp_denied( 'get-command-guide', array( 'pageId' => $collab_page_id ), 403 );

$edit_grant = $nav_grant( $collab_page_id, 3, 'edit' );
$guest_edit_cmds = mcp_call( 'get-command-guide', array( 'pageId' => $collab_page_id ) );
$guest_edit_ids  = array_column( $guest_edit_cmds['commands'], 'id' );
mcp_assert( true === $guest_edit_cmds['permissions']['canEditTarget'], '#17 explicit edit grant sets canEditTarget=true' );
mcp_assert( in_array( 'save-page', $guest_edit_ids, true ), '#17 explicit edit guest gets page editing shortcuts' );
mcp_denied( 'list-revisions', array( 'pageId' => $collab_page_id ), 403 );
mcp_assert( ! in_array( 'undo', $guest_edit_ids, true ), '#17 a page grant does not permit restoring historical revisions' );
mcp_assert( ! in_array( 'quick-capture', $guest_edit_ids, true ) && ! in_array( 'new-page', $guest_edit_ids, true ), '#17 explicit edit guest still lacks site-wide creation shortcuts' );
$nav_revoke( $collab_page_id, $edit_grant );
mcp_denied( 'get-command-guide', array( 'pageId' => $collab_page_id ), 403 );
mcp_feature( 17 );

// ---------------------------------------------------------------------------
// #39 — Searchable, role-aware in-product workspace help (aligned with buildHelpTopics)
// ---------------------------------------------------------------------------
wp_set_current_user( 2 ); // Editor.
$editor_help = mcp_call( 'get-workspace-help' );
mcp_assert( wp_mem_version() === $editor_help['pluginVersion'], '#39 help reports the installed wp-mem version' );
$editor_topic_ids = array_column( $editor_help['topics'], 'id' );
mcp_assert( $editor_topic_ids === array( 'editing', 'search', 'capture', 'sharing', 'wiki', 'imports', 'shortcuts' ), '#39 editor sees all 7 buildHelpTopics sections including wiki' );

$edit_search = mcp_call( 'get-workspace-help', array( 'query' => 'editing' ) );
mcp_assert( 1 === $edit_search['total'] && 'editing' === $edit_search['topics'][0]['id'], '#39 search for editing finds editing topic' );
mcp_assert( str_contains( implode( ' ', $edit_search['topics'][0]['steps'] ), 'New page' ), '#39 editor editing topic includes New page guidance' );
mcp_assert( in_array( 'wp-mem/get-tree', $edit_search['topics'][0]['registeredAbilities'], true ), '#39 editing topic references working navigation ability' );

$share_search = mcp_call( 'get-workspace-help', array( 'query' => 'sharing' ) );
mcp_assert( 1 === $share_search['total'] && 'sharing' === $share_search['topics'][0]['id'], '#39 search for sharing finds sharing topic' );

$import_search = mcp_call( 'get-workspace-help', array( 'query' => 'import' ) );
mcp_assert( 1 === $import_search['total'] && 'imports' === $import_search['topics'][0]['id'], '#39 search for import finds imports topic' );
$import_steps = implode( ' ', $import_search['topics'][0]['steps'] );
mcp_assert( str_contains( $import_steps, 'profile icon and choose Import' ) && str_contains( $import_steps, 'Trash next to Help at the bottom of the sidebar' ), '#39 help locates Import and Trash in the workspace' );
mcp_assert( str_contains( $import_steps, 'WordPress logo next to the profile icon' ) && str_contains( $import_steps, 'wp-admin' ), '#39 help names the wp-admin switch' );

$wiki_search = mcp_call( 'get-workspace-help', array( 'query' => 'wiki' ) );
mcp_assert( 1 === $wiki_search['total'] && 'wiki' === $wiki_search['topics'][0]['id'], '#39 search for wiki finds team wiki topic' );
mcp_assert( true === ( $wiki_search['permissions']['hasAccessibleWiki'] ?? false ) && ! empty( $wiki_search['wikiHomes'] ), '#39/#496 help shares server wiki visibility and destinations' );
mcp_assert( str_contains( implode( ' ', $wiki_search['topics'][0]['steps'] ), 'readable handbook from the sidebar below Search' ), '#39/#496 help points to readable handbooks in the sidebar' );
mcp_assert( in_array( 'wp-mem/review-wiki-page', $wiki_search['topics'][0]['registeredAbilities'], true ), '#39 editor wiki help includes review-wiki-page ability' );

$step_search = mcp_call( 'get-workspace-help', array( 'query' => 'column type mapping' ) );
mcp_assert( 1 === $step_search['total'] && 'imports' === $step_search['topics'][0]['id'], '#39 help search matches phrases inside step text' );

$missing_help = mcp_call( 'get-workspace-help', array( 'query' => 'billing' ) );
mcp_assert( wp_mem_version() === $missing_help['pluginVersion'], '#39 empty search results keep the plugin version' );
mcp_assert( 0 === $missing_help['total'] && empty( $missing_help['topics'] ), '#39 unmatched help query returns empty list' );

// Reader receives tailored read-only help guidance without New page / Import / Quick capture shortcut / Share / Discuss on view-only pages.
wp_set_current_user( 3 );
$shared_help = mcp_call( 'get-workspace-help', array( 'query' => 'shared' ) );
mcp_assert( wp_mem_version() === $shared_help['pluginVersion'], '#39 readers can check the version in filtered help' );
mcp_assert( 1 === $shared_help['total'] && 'sharing' === $shared_help['topics'][0]['id'], '#39 reader can find shared material guidance' );
$shared_topic = $shared_help['topics'][0];
$shared_steps = implode( ' ', $shared_topic['steps'] );
mcp_assert( str_contains( $shared_steps, 'under Shared in the sidebar' ) && str_contains( $shared_steps, 'Ask the page owner' ) && str_contains( $shared_steps, 'site administrator' ), '#39 reader help describes finding and requesting access to pages and databases' );
mcp_assert( ! array_diff( array( 'wp-mem/get-tree', 'wp-mem/list-databases' ), $shared_topic['registeredAbilities'] ), '#39 shared material guidance links to filtered listings' );
mcp_assert( ! str_contains( wp_json_encode( $shared_help ), 'Executive Plan' ), '#39 help does not reveal restricted titles' );

$reader_recovery = mcp_call( 'get-workspace-help', array( 'query' => 'WordPress logo' ) );
$reader_steps    = implode( ' ', $reader_recovery['topics'][0]['steps'] );
mcp_assert( str_contains( $reader_steps, 'Trash next to Help' ) && ! str_contains( $reader_steps, 'choose Import' ), '#39 readers can find footer controls without Import instructions' );

$reader_help_edit = mcp_call( 'get-workspace-help', array( 'topic' => 'editing' ) );
$appearance_help = mcp_call( 'get-workspace-help', array( 'query' => 'dark' ) );
mcp_assert( in_array( 'wp-mem/update-account', $appearance_help['topics'][0]['abilities'], true ), '#452 a reader can discover how to change appearance' );
$reader_edit_text = implode( ' ', $reader_help_edit['topics'][0]['steps'] );
mcp_assert( ! str_contains( $reader_edit_text, 'New page' ), '#39 reader editing help omits New page' );
mcp_assert( ! in_array( 'wp-mem/create-document', $reader_help_edit['topics'][0]['abilities'], true ), '#39 reader editing abilities exclude create-document' );

$reader_help_cap = mcp_call( 'get-workspace-help', array( 'topic' => 'capture' ) );
mcp_assert( ! str_contains( implode( ' ', $reader_help_cap['topics'][0]['steps'] ), 'Quick capture below Home' ), '#615 reader help omits the unavailable shortcut' );
mcp_assert( str_contains( implode( ' ', $reader_help_cap['topics'][0]['steps'] ), 'Quick capture requires page creation permissions.' ), '#39 reader capture topic matches buildHelpTopics read-only copy' );
mcp_assert( ! in_array( 'wp-mem/quick-capture', $reader_help_cap['topics'][0]['abilities'], true ), '#39 reader capture abilities exclude quick-capture' );
mcp_assert( ! in_array( 'wp-mem/create-database', $reader_help_cap['topics'][0]['abilities'], true ), '#39 reader capture help excludes database creation' );

$reader_help_keys = mcp_call( 'get-workspace-help', array( 'topic' => 'shortcuts', 'platform' => 'mac' ) );
$reader_key_labels = array_column( $reader_help_keys['topics'][0]['shortcuts'], 'label' );
mcp_assert( ! in_array( 'Open Quick capture (note or task)', $reader_key_labels, true ), '#39 reader shortcuts omit Quick capture' );
mcp_assert( in_array( 'Toggle workspace sidebar (works in the embedded editor too)', $reader_key_labels, true ), '#17 workspace help documents embedded editor sidebar shortcut' );
mcp_assert( in_array( 'wp-mem/get-command-guide', $reader_help_keys['topics'][0]['registeredAbilities'], true ), '#39 shortcuts topic references live get-command-guide ability' );

// Reader on a view-only page omits Import, Share, and Discuss instructions, and is denied private pageId.
wp_set_current_user( 1 );
$view_only_page_id = $nav_page( 'View Only Handbook', '<p>Read-only policy.</p>', array( 'post_status' => 'draft', 'comment_status' => 'closed' ) );
$view_only_grant   = $nav_grant( $view_only_page_id, 3, 'view' );
wp_set_current_user( 3 );
$view_only_help = mcp_call( 'get-workspace-help', array( 'pageId' => $view_only_page_id ) );
$view_only_by_id = array_column( $view_only_help['topics'], null, 'id' );
mcp_assert( false === $view_only_help['permissions']['canShareCurrent'] && false === $view_only_help['permissions']['canDiscussCurrent'], '#39 view-only page reports no share/discuss controls for reader' );
mcp_assert( 'Exports and recovery' === $view_only_by_id['imports']['title'] && ! str_contains( implode( ' ', $view_only_by_id['imports']['steps'] ), 'Import' ), '#39 reader imports topic omits Import instructions' );
mcp_assert( ! str_contains( implode( ' ', $view_only_by_id['sharing']['steps'] ), 'Discuss' ) && ! str_contains( implode( ' ', $view_only_by_id['sharing']['steps'] ), 'use Share' ), '#39 view-only sharing topic omits absent Share and Discuss actions' );
mcp_assert( array( 'wp-mem/list-wiki-homes', 'wp-mem/get-wiki-index', 'wp-mem/get-tree', 'wp-mem/pin-page' ) === $view_only_by_id['wiki']['abilities'], '#39/#496 reader wiki topic lists read and personal pin abilities without editor review or root config abilities' );
mcp_denied( 'get-workspace-help', array( 'pageId' => $secret_id ), 403 );
$nav_revoke( $view_only_page_id, $view_only_grant );

// Reader with explicit comment grant on a page sees Discuss guidance while Share remains omitted.
wp_set_current_user( 1 );
mcp_denied( 'grant-page-access', array( 'pageId' => $view_only_page_id, 'userId' => 3, 'level' => 'comment' ), 409 );
mcp_call( 'set-discussion-settings', array( 'pageId' => $view_only_page_id, 'commentsOpen' => true ) );
wp_set_current_user( 3 );
$comment_grant_39 = $nav_grant( $view_only_page_id, 3, 'comment' );
$commenter_help = mcp_call( 'get-workspace-help', array( 'pageId' => $view_only_page_id, 'topic' => 'sharing' ) );
mcp_assert( true === $commenter_help['permissions']['canDiscussCurrent'] && false === $commenter_help['permissions']['canShareCurrent'], '#39 comment grant enables Discuss in page-scoped help' );
mcp_assert( str_contains( implode( ' ', $commenter_help['topics'][0]['steps'] ), 'Discuss' ) && ! str_contains( implode( ' ', $commenter_help['topics'][0]['steps'] ), 'use Share' ), '#39 commenter sees Discuss guidance without Share' );
$nav_revoke( $view_only_page_id, $comment_grant_39 );

// #416 — Screen- and permission-aware editing guidance across database, record, post, page, and read-only contexts.
wp_set_current_user( 1 );
$help_ws_db      = mcp_call( 'create-database', array( 'title' => 'Help Workspace DB', 'visibility' => 'workspace' ) );
$help_ws_db_id   = (int) $help_ws_db['database']['id'];
$help_ws_rec     = mcp_call( 'create-record', array( 'databaseId' => $help_ws_db_id, 'title' => 'Help Shared Record', 'visibility' => 'workspace' ) );
$help_ws_rec_id  = (int) $help_ws_rec['record']['id'];
$help_priv_db    = mcp_call( 'create-database', array( 'title' => 'Help Private DB', 'visibility' => 'private' ) );
$help_priv_db_id = (int) $help_priv_db['database']['id'];
$help_priv_rec   = mcp_call( 'create-record', array( 'databaseId' => $help_priv_db_id, 'title' => 'Help Private Record', 'visibility' => 'private' ) );
$help_priv_rec_id = (int) $help_priv_rec['record']['id'];
$help_post_id    = $nav_page( 'Help Public Post', '<p>Post body.</p>', array( 'post_type' => 'post', 'comment_status' => 'closed' ) );

// Owner (admin) on editable database: Share allowed without Discuss or header Edit.
$admin_db_help   = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id ) );
$admin_db_topics = array_column( $admin_db_help['topics'], null, 'id' );
mcp_assert( 'database' === $admin_db_help['objectType'] && true === $admin_db_help['permissions']['canEditCurrent'] && false === $admin_db_help['permissions']['canDiscussCurrent'] && true === $admin_db_help['permissions']['canShareCurrent'], '#416 owner database permissions match visible Share/edit controls without Discuss' );
mcp_assert( 'Manage database access and guest links.' === $admin_db_topics['sharing']['summary'] && str_contains( implode( ' ', $admin_db_topics['sharing']['steps'] ), 'Use Share in the header' ) && in_array( 'wp-mem/get-page-sharing', $admin_db_topics['sharing']['abilities'], true ) && ! in_array( 'wp-mem/get-discussions', $admin_db_topics['sharing']['abilities'], true ), '#416 owner database sharing help matches Share control without discussions' );

// Non-owner editor on admin's database: editable database guidance, no header Edit, no Discuss, and no Share under owner-only resharing policy.
wp_set_current_user( 2 );
$editor_db_help   = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id ) );
$editor_db_topics = array_column( $editor_db_help['topics'], null, 'id' );
$editor_db_edit   = implode( ' ', $editor_db_topics['editing']['steps'] );
mcp_assert( 'database' === $editor_db_help['objectType'], '#416 database pageId resolves objectType=database' );
mcp_assert( true === $editor_db_help['permissions']['canEditCurrent'] && false === $editor_db_help['permissions']['canDiscussCurrent'] && false === $editor_db_help['permissions']['canShareCurrent'], '#416 non-owner editor database permissions reflect editable access without absent Share or Discuss' );
mcp_assert( ! str_contains( $editor_db_edit, 'Choose Edit in the page header' ), '#416 editor database help omits absent page-header Edit instruction' );
mcp_assert( str_contains( $editor_db_edit, 'open an editable record first' ) && str_contains( $editor_db_edit, 'New record' ) && str_contains( $editor_db_edit, 'Database options' ), '#416 editor database help guides opening an editable record, New record, and Database options' );
mcp_assert( ! array_diff( array( 'wp-mem/get-database', 'wp-mem/query-view', 'wp-mem/create-record', 'wp-mem/update-record', 'wp-mem/update-database' ), $editor_db_topics['editing']['registeredAbilities'] ), '#416 editor database help includes registered database editing abilities' );
mcp_assert( $editor_db_topics['editing']['abilities'] === $editor_db_topics['editing']['registeredAbilities'], '#416 editor database editing abilities are all registered' );
mcp_assert( ! in_array( 'wp-mem/update-document', $editor_db_topics['editing']['abilities'], true ) && ! in_array( 'wp-mem/insert-block', $editor_db_topics['editing']['abilities'], true ), '#416 database help excludes page block-editor write abilities' );
mcp_assert( ! in_array( 'wp-mem/get-page-sharing', $editor_db_topics['sharing']['abilities'], true ) && ! in_array( 'wp-mem/get-discussions', $editor_db_topics['sharing']['abilities'], true ), '#416 non-owner database sharing excludes restricted Share and absent discussions' );

// Searching database editing steps via query matches editing topic.
$db_step_search = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id, 'query' => 'open an editable record' ) );
mcp_assert( 1 === $db_step_search['total'] && 'editing' === $db_step_search['topics'][0]['id'], '#416 searching database editing step phrase returns editing topic' );

// Editor on editable record, post, and page.
$editor_rec_help  = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_rec_id, 'topic' => 'editing' ) );
$editor_rec_steps = implode( ' ', $editor_rec_help['topics'][0]['steps'] );
mcp_assert( 'record' === $editor_rec_help['objectType'] && true === $editor_rec_help['permissions']['canEditCurrent'], '#416 record pageId resolves editable record context' );
mcp_assert( str_contains( $editor_rec_steps, 'Choose Edit in the page header to update this record in the block editor, or Edit properties to change its database fields.' ), '#416 editable record help includes both Edit and Edit properties' );
mcp_assert( in_array( 'wp-mem/update-record', $editor_rec_help['topics'][0]['registeredAbilities'], true ) && in_array( 'wp-mem/update-document', $editor_rec_help['topics'][0]['registeredAbilities'], true ) && in_array( 'wp-mem/restore-revision', $editor_rec_help['topics'][0]['registeredAbilities'], true ), '#416 editor record help includes record, document, and revision abilities' );

$editor_post_help = mcp_call( 'get-workspace-help', array( 'pageId' => $help_post_id, 'topic' => 'editing' ) );
mcp_assert( 'post' === $editor_post_help['objectType'] && str_contains( implode( ' ', $editor_post_help['topics'][0]['steps'] ), 'Choose Edit in the page header to update this post in the block editor.' ), '#416 editable post help matches post Edit header button' );

$editor_page_help = mcp_call( 'get-workspace-help', array( 'pageId' => $view_only_page_id, 'topic' => 'editing' ) );
mcp_assert( 'page' === $editor_page_help['objectType'] && str_contains( implode( ' ', $editor_page_help['topics'][0]['steps'] ), 'Choose Edit in the page header to update this page in the block editor.' ), '#416 editable page help matches page Edit header button' );

// Reader on read-only database, record, and post: view-only guidance, no restricted write abilities, private DB/record denied.
wp_set_current_user( 3 );
$reader_db_help   = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id ) );
$reader_db_topics = array_column( $reader_db_help['topics'], null, 'id' );
$reader_db_edit   = implode( ' ', $reader_db_topics['editing']['steps'] );
mcp_assert( 'database' === $reader_db_help['objectType'] && false === $reader_db_help['permissions']['canEditCurrent'] && false === $reader_db_help['permissions']['canDiscussCurrent'] && false === $reader_db_help['permissions']['canShareCurrent'], '#416 reader database help reports view-only permissions' );
mcp_assert( str_contains( $reader_db_edit, 'This database is view-only for your account. Open a record to read it' ), '#416 reader database help describes view-only database' );
mcp_assert( ! str_contains( $reader_db_edit, 'Choose Edit in the page header' ) && ! str_contains( $reader_db_edit, 'New record' ) && ! str_contains( $reader_db_edit, 'Edit properties' ) && ! str_contains( $reader_db_edit, 'New page' ), '#416 reader database help omits absent edit and creation actions' );
mcp_assert( ! array_intersect( array( 'wp-mem/create-record', 'wp-mem/update-record', 'wp-mem/update-database', 'wp-mem/update-document', 'wp-mem/create-document', 'wp-mem/restore-revision' ), $reader_db_topics['editing']['abilities'] ), '#416 reader database help excludes all write abilities' );
mcp_assert( ! in_array( 'wp-mem/get-page-sharing', $reader_db_topics['sharing']['abilities'], true ) && ! in_array( 'wp-mem/get-discussions', $reader_db_topics['sharing']['abilities'], true ), '#416 reader database sharing excludes restricted share and discussion abilities' );

$reader_rec_help  = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_rec_id, 'topic' => 'editing' ) );
$reader_rec_steps = implode( ' ', $reader_rec_help['topics'][0]['steps'] );
mcp_assert( 'record' === $reader_rec_help['objectType'] && false === $reader_rec_help['permissions']['canEditCurrent'], '#416 reader record help reports view-only record' );
mcp_assert( str_contains( $reader_rec_steps, 'This record is view-only for your account.' ) && ! str_contains( $reader_rec_steps, 'Choose Edit in the page header' ) && ! str_contains( $reader_rec_steps, 'Edit properties' ), '#416 reader record help omits Edit and Edit properties' );
mcp_assert( ! array_intersect( array( 'wp-mem/update-record', 'wp-mem/update-document', 'wp-mem/insert-block', 'wp-mem/restore-revision' ), $reader_rec_help['topics'][0]['abilities'] ), '#416 reader record help excludes write abilities' );

$reader_post_help  = mcp_call( 'get-workspace-help', array( 'pageId' => $help_post_id, 'topic' => 'editing' ) );
$reader_post_steps = implode( ' ', $reader_post_help['topics'][0]['steps'] );
mcp_assert( 'post' === $reader_post_help['objectType'] && str_contains( $reader_post_steps, 'This post is view-only for your account.' ) && ! str_contains( $reader_post_steps, 'Choose Edit in the page header' ), '#416 reader post help describes view-only post' );
mcp_assert( ! in_array( 'wp-mem/update-document', $reader_post_help['topics'][0]['abilities'], true ), '#416 reader post help excludes update-document' );

// Denied private database and private record contexts fail closed with 403.
mcp_denied( 'get-workspace-help', array( 'pageId' => $help_priv_db_id ), 403 );
mcp_denied( 'get-workspace-help', array( 'pageId' => $help_priv_rec_id ), 403 );

// Scoped database edit grant unlocks database/record editing guidance for reader without exposing Share, New page, or restore-revision.
$db_edit_grant = $nav_grant( $help_ws_db_id, 3, 'edit' );
$scoped_db_help  = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id, 'topic' => 'editing' ) );
$scoped_db_steps = implode( ' ', $scoped_db_help['topics'][0]['steps'] );
mcp_assert( true === $scoped_db_help['permissions']['canEditCurrent'] && false === $scoped_db_help['permissions']['canShareCurrent'] && false === $scoped_db_help['permissions']['canDiscussCurrent'], '#416 scoped database edit grant sets canEditCurrent without Share or Discuss' );
mcp_assert( str_contains( $scoped_db_steps, 'open an editable record first' ) && str_contains( $scoped_db_steps, 'New record' ) && ! str_contains( $scoped_db_steps, 'Choose Edit in the page header' ) && ! str_contains( $scoped_db_steps, 'New page' ), '#416 scoped database editor help matches database controls without page creation' );
mcp_assert( in_array( 'wp-mem/create-record', $scoped_db_help['topics'][0]['registeredAbilities'], true ) && ! in_array( 'wp-mem/create-document', $scoped_db_help['topics'][0]['abilities'], true ) && ! in_array( 'wp-mem/update-document', $scoped_db_help['topics'][0]['abilities'], true ), '#416 scoped database editor help limits abilities to database record writes' );

$scoped_rec_help  = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_rec_id, 'topic' => 'editing' ) );
$scoped_rec_steps = implode( ' ', $scoped_rec_help['topics'][0]['steps'] );
mcp_assert( true === $scoped_rec_help['permissions']['canEditCurrent'] && str_contains( $scoped_rec_steps, 'Choose Edit in the page header to update this record in the block editor, or Edit properties to change its database fields.' ), '#416 scoped database editor sees Edit and Edit properties on editable record' );
mcp_assert( in_array( 'wp-mem/update-record', $scoped_rec_help['topics'][0]['registeredAbilities'], true ) && in_array( 'wp-mem/update-document', $scoped_rec_help['topics'][0]['registeredAbilities'], true ) && ! in_array( 'wp-mem/restore-revision', $scoped_rec_help['topics'][0]['abilities'], true ), '#416 scoped record editor omits core-only restore-revision ability' );

$nav_revoke( $help_ws_db_id, $db_edit_grant );
$revoked_db_help = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id, 'topic' => 'editing' ) );
mcp_assert( false === $revoked_db_help['permissions']['canEditCurrent'] && str_contains( implode( ' ', $revoked_db_help['topics'][0]['steps'] ), 'This database is view-only for your account.' ), '#416 revoking scoped database grant restores view-only help guidance' );

// Writer with site-wide edit_pages viewing another owner's read-only page and database gets view-only current-screen guidance without write abilities for the target.
wp_set_current_user( $writer_id );
$writer_ro_page  = mcp_call( 'get-workspace-help', array( 'pageId' => $eng_id, 'topic' => 'editing' ) );
$writer_ro_steps = implode( ' ', $writer_ro_page['topics'][0]['steps'] );
mcp_assert( true === $writer_ro_page['permissions']['canEditPages'] && false === $writer_ro_page['permissions']['canEditCurrent'], '#416 page_writer on another owner page has canEditPages=true and canEditCurrent=false' );
mcp_assert( str_contains( $writer_ro_steps, 'This page is view-only for your account.' ) && ! str_contains( $writer_ro_steps, 'Choose Edit in the page header' ), '#416 page_writer on view-only page sees view-only step without absent Edit instruction' );
mcp_assert( in_array( 'wp-mem/create-document', $writer_ro_page['topics'][0]['registeredAbilities'], true ) && ! array_intersect( array( 'wp-mem/update-document', 'wp-mem/insert-block', 'wp-mem/format-inline-text', 'wp-mem/restore-revision' ), $writer_ro_page['topics'][0]['abilities'] ), '#416 page_writer on view-only page keeps create-document while omitting restricted edit abilities' );

$writer_ro_db = mcp_call( 'get-workspace-help', array( 'pageId' => $help_ws_db_id, 'topic' => 'editing' ) );
mcp_assert( false === $writer_ro_db['permissions']['canEditCurrent'] && str_contains( implode( ' ', $writer_ro_db['topics'][0]['steps'] ), 'This database is view-only for your account.' ) && ! in_array( 'wp-mem/create-record', $writer_ro_db['topics'][0]['abilities'], true ), '#416 page_writer on read-only workspace database sees view-only database guidance without create-record' );
mcp_feature( 39 );

// ---------------------------------------------------------------------------
// #31 (#414) — Pinned database records persist outside the page tree and
// enforce both record and database permissions across REST and MCP
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$fav_page_414 = $nav_page( 'Favorite Guide 414', '<p>Ordinary page pinned alongside records.</p>' );
$fav_db_res   = mcp_call( 'create-database', array( 'title' => 'Ops Queue 414', 'visibility' => 'private' ) );
$fav_db_id    = (int) $fav_db_res['database']['id'];
mcp_assert( $fav_db_id > 0, '#31 (#414) private database fixture created' );

$fav_priv_rec_res = mcp_call(
	'create-record',
	array(
		'databaseId' => $fav_db_id,
		'title'      => 'Private Escalation 414',
		'visibility' => 'private',
	)
);
$fav_priv_rec_id = (int) $fav_priv_rec_res['record']['id'];

$fav_shared_rec_res = mcp_call(
	'create-record',
	array(
		'databaseId' => $fav_db_id,
		'title'      => 'Shared Triage 414',
		'visibility' => 'workspace',
	)
);
$fav_shared_rec_id = (int) $fav_shared_rec_res['record']['id'];

$fav_trash_rec_res = mcp_call(
	'create-record',
	array(
		'databaseId' => $fav_db_id,
		'title'      => 'Disposable Row 414',
		'visibility' => 'workspace',
	)
);
$fav_trash_rec_id = (int) $fav_trash_rec_res['record']['id'];

mcp_assert(
	$fav_priv_rec_id > 0 && $fav_shared_rec_id > 0 && $fav_trash_rec_id > 0,
	'#31 (#414) database record fixtures created'
);

// Databases themselves are not document favorites.
mcp_denied( 'pin-page', array( 'pageId' => $fav_db_id, 'pinned' => true ), 403 );

// Admin pins ordinary page then private record; duplicate pin preserves order.
$admin_pin_page = mcp_call( 'pin-page', array( 'pageId' => $fav_page_414, 'pinned' => true ) );
$admin_pin_rec  = mcp_call( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ) );
$admin_pin_dup  = mcp_call( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ) );
mcp_assert( $admin_pin_dup['pins'] === $admin_pin_rec['pins'], '#31 (#414) duplicate record pin is idempotent' );

$admin_tree_mcp  = mcp_call( 'get-tree' );
$admin_tree_rest = wp_mem_mcp_request( 'GET', '/tree' );
mcp_assert( ! is_wp_error( $admin_tree_rest ), '#31 (#414) direct REST /tree succeeds for admin' );
mcp_assert( $admin_tree_mcp['pins'] === $admin_tree_rest['pins'], '#31 (#414) admin MCP and REST tree pins agree' );
mcp_assert( $admin_tree_mcp['pinItems'] === $admin_tree_rest['pinItems'], '#31 (#414) admin MCP and REST pinItems agree' );
mcp_assert(
	in_array( $fav_priv_rec_id, $admin_tree_mcp['pins'], true )
	&& array_search( $fav_page_414, $admin_tree_mcp['pins'], true ) < array_search( $fav_priv_rec_id, $admin_tree_mcp['pins'], true ),
	'#31 (#414) pinned database record stays in Favorites in chosen order on fresh get-tree'
);
$admin_pin_by_id = array_column( $admin_tree_mcp['pinItems'], null, 'id' );
mcp_assert(
	isset( $admin_pin_by_id[ $fav_priv_rec_id ] )
	&& 'wp_mem_record' === ( $admin_pin_by_id[ $fav_priv_rec_id ]['postType'] ?? '' )
	&& 'Private Escalation 414' === ( $admin_pin_by_id[ $fav_priv_rec_id ]['title'] ?? '' ),
	'#31 (#414) pinned database record resolves hydrated pinItem metadata'
);
mcp_assert(
	! in_array( $fav_priv_rec_id, $nav_ids( $admin_tree_mcp['pages'] ), true )
	&& ! in_array( $fav_priv_rec_id, $nav_ids( $admin_tree_mcp['sections']['personal'] ), true )
	&& ! in_array( $fav_priv_rec_id, $nav_ids( $admin_tree_mcp['sections']['shared'] ), true ),
	'#31 (#414) pinned database records stay out of the page tree'
);

// Reader denied writes when missing database access, record access, or both.
wp_set_current_user( 3 );
mcp_denied( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ), 403 );
mcp_denied( 'pin-page', array( 'pageId' => $fav_shared_rec_id, 'pinned' => true ), 403 );

// Grant database only -> private record still denied, workspace record becomes readable.
$reader_db_grant_414 = $nav_grant( $fav_db_id, 3, 'view' );
wp_set_current_user( 3 );
mcp_denied( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ), 403 );

// Revoke database, grant private record only -> record still denied without parent database access.
$nav_revoke( $fav_db_id, $reader_db_grant_414 );
$reader_rec_grant_414 = $nav_grant( $fav_priv_rec_id, 3, 'view' );
wp_set_current_user( 3 );
mcp_denied( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ), 403 );

// Restore database grant so Reader has both database and record access.
$reader_db_grant_414 = $nav_grant( $fav_db_id, 3, 'view' );
wp_set_current_user( 3 );
$record_visit_496 = mcp_call( 'record-page-visit', array( 'pageId' => $fav_priv_rec_id ) );
$recent_tree_496  = mcp_call( 'get-tree' );
$recent_rest_496  = wp_mem_mcp_request( 'GET', '/tree' );
mcp_assert(
	$fav_priv_rec_id === $record_visit_496['lastPageId']
	&& $fav_priv_rec_id === $recent_tree_496['lastPageId']
	&& $fav_priv_rec_id === $recent_tree_496['recents'][0]['id']
	&& ! in_array( $fav_priv_rec_id, $recent_tree_496['pins'], true )
	&& ! in_array( $fav_priv_rec_id, $nav_ids( $recent_tree_496['pages'] ), true ),
	'#32 (#496) unpinned records persist in Recent outside the page hierarchy'
);
mcp_assert(
	$recent_rest_496['recents'] === $recent_tree_496['recents'] && $recent_rest_496['lastPageId'] === $fav_priv_rec_id,
	'#32 (#496) REST and MCP retain the same readable record across repeated tree reads'
);
mcp_call( 'pin-page', array( 'pageId' => $fav_page_414, 'pinned' => true ) );
mcp_call( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ) );
mcp_call( 'pin-page', array( 'pageId' => $fav_shared_rec_id, 'pinned' => true ) );
mcp_call( 'pin-page', array( 'pageId' => $fav_trash_rec_id, 'pinned' => true ) );

$reader_tree_before_mcp  = mcp_call( 'get-tree' );
$reader_tree_before_rest = wp_mem_mcp_request( 'GET', '/tree' );
mcp_assert( ! is_wp_error( $reader_tree_before_rest ), '#31 (#414) direct REST /tree succeeds for reader' );
mcp_assert( $reader_tree_before_mcp['pins'] === $reader_tree_before_rest['pins'], '#31 (#414) reader MCP and REST tree pins agree' );
mcp_assert( $reader_tree_before_mcp['pinItems'] === $reader_tree_before_rest['pinItems'], '#31 (#414) reader MCP and REST pinItems agree' );
$reader_tail = array_slice( $reader_tree_before_mcp['pins'], -4 );
mcp_assert(
	$reader_tail === array( $fav_page_414, $fav_priv_rec_id, $fav_shared_rec_id, $fav_trash_rec_id ),
	'#31 (#414) reader mixed page and record favorites persist in chosen order'
);
mcp_assert(
	! in_array( $fav_priv_rec_id, $nav_ids( $reader_tree_before_mcp['pages'] ), true )
	&& ! in_array( $fav_shared_rec_id, $nav_ids( $reader_tree_before_mcp['pages'] ), true ),
	'#31 (#414) reader records stay out of page tree'
);

// Trashing a pinned record removes it without affecting remaining pins.
wp_set_current_user( 1 );
wp_trash_post( $fav_trash_rec_id );
wp_set_current_user( 3 );
$reader_after_trash = mcp_call( 'get-tree' );
mcp_assert( ! in_array( $fav_trash_rec_id, $reader_after_trash['pins'], true ), '#31 (#414) trashed record disappears from favorites' );
mcp_assert( ! str_contains( wp_json_encode( $reader_after_trash ), 'Disposable Row 414' ), '#31 (#414) trashed record title never leaks' );

// Revocation path 1: revoke record grant only (keep database grant).
$nav_revoke( $fav_priv_rec_id, $reader_rec_grant_414 );
wp_set_current_user( 3 );
$reader_after_rec_revoke_mcp  = mcp_call( 'get-tree' );
$reader_after_rec_revoke_rest = wp_mem_mcp_request( 'GET', '/tree' );
mcp_assert( 0 === $reader_after_rec_revoke_mcp['lastPageId'] && 0 === $reader_after_rec_revoke_rest['lastPageId'], '#32 (#496) record revocation clears the last visit' );
mcp_denied( 'record-page-visit', array( 'pageId' => $fav_priv_rec_id ), 403 );
mcp_assert( $reader_after_rec_revoke_mcp['pins'] === $reader_after_rec_revoke_rest['pins'], '#31 (#414) MCP and REST agree after record revocation' );
mcp_assert( ! in_array( $fav_priv_rec_id, $reader_after_rec_revoke_mcp['pins'], true ), '#31 (#414) record revocation removes record pin' );
mcp_assert( ! str_contains( wp_json_encode( $reader_after_rec_revoke_mcp ), 'Private Escalation 414' ), '#31 (#414) revoked record title never leaks in MCP' );
mcp_assert( ! str_contains( wp_json_encode( $reader_after_rec_revoke_rest ), 'Private Escalation 414' ), '#31 (#414) revoked record title never leaks in REST' );
mcp_assert(
	in_array( $fav_page_414, $reader_after_rec_revoke_mcp['pins'], true )
	&& in_array( $fav_shared_rec_id, $reader_after_rec_revoke_mcp['pins'], true ),
	'#31 (#414) record revocation preserves remaining accessible pins'
);
mcp_denied( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ), 403 );

// Admin's pinned record remains untouched; restoring reader's record grant does not expose admin's pins or resurrect the revoked pin.
wp_set_current_user( 1 );
mcp_assert( in_array( $fav_priv_rec_id, mcp_call( 'get-tree' )['pins'], true ), '#31 (#414) admin pin isolated from reader record revocation' );
$reader_rec_grant_414 = $nav_grant( $fav_priv_rec_id, 3, 'view' );
wp_set_current_user( 3 );
$reader_after_rec_restore = mcp_call( 'get-tree' );
mcp_assert( ! in_array( $fav_priv_rec_id, $reader_after_rec_restore['pins'], true ), '#31 (#414) restored record grant does not resurrect removed pin or expose admin pin' );
mcp_call( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ) );
mcp_assert( in_array( $fav_priv_rec_id, mcp_call( 'get-tree' )['pins'], true ), '#31 (#414) reader can re-pin record after grant restoration' );

// Revocation path 2: revoke database grant only (keep direct record grant).
mcp_call( 'record-page-visit', array( 'pageId' => $fav_priv_rec_id ) );
$nav_revoke( $fav_db_id, $reader_db_grant_414 );
wp_set_current_user( 3 );
$reader_after_db_revoke_mcp  = mcp_call( 'get-tree' );
$reader_after_db_revoke_rest = wp_mem_mcp_request( 'GET', '/tree' );
mcp_assert( 0 === $reader_after_db_revoke_mcp['lastPageId'] && 0 === $reader_after_db_revoke_rest['lastPageId'], '#32 (#496) database revocation clears the last visit' );
mcp_denied( 'record-page-visit', array( 'pageId' => $fav_priv_rec_id ), 403 );
mcp_assert( $reader_after_db_revoke_mcp['pins'] === $reader_after_db_revoke_rest['pins'], '#31 (#414) MCP and REST agree after database revocation' );
mcp_assert(
	! in_array( $fav_priv_rec_id, $reader_after_db_revoke_mcp['pins'], true )
	&& ! in_array( $fav_shared_rec_id, $reader_after_db_revoke_mcp['pins'], true ),
	'#31 (#414) database revocation removes all pinned records from that database'
);
mcp_assert(
	! str_contains( wp_json_encode( $reader_after_db_revoke_mcp ), 'Private Escalation 414' )
	&& ! str_contains( wp_json_encode( $reader_after_db_revoke_mcp ), 'Shared Triage 414' )
	&& ! str_contains( wp_json_encode( $reader_after_db_revoke_rest ), 'Private Escalation 414' )
	&& ! str_contains( wp_json_encode( $reader_after_db_revoke_rest ), 'Shared Triage 414' ),
	'#31 (#414) revoked database record titles never leak'
);
mcp_assert( in_array( $fav_page_414, $reader_after_db_revoke_mcp['pins'], true ), '#31 (#414) database revocation keeps ordinary page pin' );
mcp_denied( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => true ), 403 );
mcp_denied( 'pin-page', array( 'pageId' => $fav_shared_rec_id, 'pinned' => true ), 403 );

// Admin's pin remains intact; restoring database grant does not expose admin's pins.
wp_set_current_user( 1 );
mcp_assert( in_array( $fav_priv_rec_id, mcp_call( 'get-tree' )['pins'], true ), '#31 (#414) admin pin isolated from reader database revocation' );
$reader_db_grant_414 = $nav_grant( $fav_db_id, 3, 'view' );
wp_set_current_user( 3 );
$reader_after_db_restore = mcp_call( 'get-tree' );
mcp_assert(
	! in_array( $fav_priv_rec_id, $reader_after_db_restore['pins'], true )
	&& ! in_array( $fav_shared_rec_id, $reader_after_db_restore['pins'], true ),
	'#31 (#414) restored database grant does not expose admin pins or resurrect removed pins'
);

// Unpinning a record removes only the actor's pin and leaves the underlying record intact.
wp_set_current_user( 1 );
$admin_unpin = mcp_call( 'pin-page', array( 'pageId' => $fav_priv_rec_id, 'pinned' => false ) );
mcp_assert( ! in_array( $fav_priv_rec_id, $admin_unpin['pins'], true ), '#31 (#414) admin unpin removes record from pin-page response' );
mcp_assert( ! in_array( $fav_priv_rec_id, mcp_call( 'get-tree' )['pins'], true ), '#31 (#414) admin unpin persists across get-tree' );
$intact_record = mcp_call( 'get-record', array( 'databaseId' => $fav_db_id, 'recordId' => $fav_priv_rec_id ) );
mcp_assert( 'Private Escalation 414' === ( $intact_record['record']['title'] ?? '' ), '#31 (#414) unpinning leaves underlying record intact' );
$nav_revoke( $fav_priv_rec_id, $reader_rec_grant_414 );
$nav_revoke( $fav_db_id, $reader_db_grant_414 );

// ---------------------------------------------------------------------------
// #29/#38 (#496) — Conditional readable wiki shortcuts across tree, index,
// Help, search recovery, pinning, lifecycle transitions, and denials
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$saved_legacy_root_496 = (int) get_option( 'wp_mem_wiki_root_page_id', 0 );
mcp_call( 'set-wiki-root', array( 'rootPageId' => 0 ) );

// 1. With no configured wiki and no explicit homes, all four surfaces omit wiki destinations.
$empty_tree_admin  = mcp_call( 'get-tree' );
$empty_index_admin = mcp_call( 'get-wiki-index' );
$empty_help_admin  = mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) );
$empty_srch_admin  = mcp_call( 'search-workspace', array( 'q' => 'unmatched496empty' ) );
mcp_assert( array() === $empty_tree_admin['wikiHomes'], '#29 (#496) get-tree omits wikiHomes when no handbook exists' );
mcp_assert( array() === $empty_index_admin['wikiHomes'], '#38 (#496) get-wiki-index omits homes when no handbook exists' );
mcp_assert( false === $empty_help_admin['permissions']['hasAccessibleWiki'] && array() === $empty_help_admin['wikiHomes'], '#39 (#496) get-workspace-help reports no accessible wiki when none exists' );
mcp_assert( str_contains( implode( ' ', $empty_help_admin['topics'][0]['steps'] ), 'Wiki setup in Export and history' ), '#39 (#496) editor help points to Wiki setup in Export and history before first wiki exists' );
mcp_assert( array() === $empty_srch_admin['recovery']['wikiHomes'] && ! in_array( 'browse-wiki', array_column( $empty_srch_admin['recovery']['suggestions'], 'id' ), true ), '#35 (#496) search recovery omits wiki destinations when no handbook exists' );

wp_set_current_user( 3 );
$empty_tree_reader = mcp_call( 'get-tree' );
$empty_help_reader = mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) );
mcp_assert( array() === $empty_tree_reader['wikiHomes'], '#29 (#496) reader get-tree omits wikiHomes when no handbook exists' );
mcp_assert( false === $empty_help_reader['permissions']['hasAccessibleWiki'] && str_contains( implode( ' ', $empty_help_reader['topics'][0]['steps'] ), 'wiki shortcuts are hidden from the sidebar' ), '#39 (#496) reader help hides absent sidebar wiki shortcut when none exists' );
mcp_assert( array( 'wp-mem/list-wiki-homes', 'wp-mem/get-wiki-index' ) === $empty_help_reader['topics'][0]['abilities'], '#39 (#496) reader wiki abilities stay read-only when no handbook exists' );

// 2. A blank explicit wiki home without readable children is distinguished from an authored home and omitted.
wp_set_current_user( 1 );
$blank_home_496 = $nav_page( 'Blank Draft Handbook 496', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->' );
mcp_call( 'set-wiki-home', array( 'pageId' => $blank_home_496, 'enabled' => true ) );
mcp_assert( array() === mcp_call( 'get-tree' )['wikiHomes'], '#38 (#496) blank explicit wiki home with no children is omitted' );

// 3. One authored explicit handbook appears identically across get-tree, get-wiki-index, get-workspace-help, and search recovery.
$handbook_a_496 = $nav_page( 'Engineering Handbook 496', '<p>Welcome to engineering practices.</p>' );
mcp_call( 'set-wiki-home', array( 'pageId' => $handbook_a_496, 'enabled' => true ) );

$one_tree  = mcp_call( 'get-tree' );
$one_index = mcp_call( 'get-wiki-index' );
$one_help  = mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) );
$one_srch  = mcp_call( 'search-workspace', array( 'q' => 'unmatched496onehome' ) );
mcp_assert(
	1 === count( $one_tree['wikiHomes'] )
	&& $handbook_a_496 === $one_tree['wikiHomes'][0]['id']
	&& 'Engineering Handbook 496' === $one_tree['wikiHomes'][0]['title']
	&& 'home' === $one_tree['wikiHomes'][0]['kind']
	&& array( 'view' => 'read', 'id' => $handbook_a_496 ) === $one_tree['wikiHomes'][0]['route'],
	'#29 (#496) authored explicit handbook appears in get-tree targeting its actual home'
);
mcp_assert( in_array( $blank_home_496, array_column( $one_index['homes'], 'id' ), true ), '#38 (#496) a blank readable home stays available in the switcher for setup' );
mcp_assert( $one_tree['wikiHomes'] === $one_index['wikiHomes'], '#38 (#496) get-wiki-index exposes the same readable homes as get-tree' );
mcp_assert( true === $one_help['permissions']['hasAccessibleWiki'] && $one_tree['wikiHomes'] === $one_help['wikiHomes'], '#39 (#496) get-workspace-help exposes the same readable homes as get-tree' );
mcp_assert( $one_tree['wikiHomes'] === $one_srch['recovery']['wikiHomes'], '#35 (#496) search-workspace recovery exposes the same readable homes' );
$one_srch_ids = array_column( $one_srch['recovery']['suggestions'], 'id' );
mcp_assert( in_array( 'browse-wiki-home:' . $handbook_a_496, $one_srch_ids, true ), '#35 (#496) search recovery suggests opening the actual handbook home' );
mcp_assert( ! in_array( $handbook_a_496, array_column( $one_srch['recovery']['suggestedPages'], 'id' ), true ), '#35 (#496) search recovery avoids duplicating handbook home in suggestedPages' );

// 4. Two handbooks (one public, one private): admin sees both; reader sees only public, pins it via pin-page, and is denied pinning private.
$handbook_b_496 = $nav_page( 'Executive Handbook 496', '<p>Private leadership handbook.</p>', array( 'post_status' => 'private' ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $handbook_b_496, 'enabled' => true ) );

$two_tree_admin = mcp_call( 'get-tree' );
$two_admin_ids  = array_column( $two_tree_admin['wikiHomes'], 'id' );
mcp_assert( 2 === count( $two_admin_ids ) && in_array( $handbook_a_496, $two_admin_ids, true ) && in_array( $handbook_b_496, $two_admin_ids, true ), '#29 (#496) admin sees both readable handbooks' );

wp_set_current_user( 3 );
$reader_one_tree  = mcp_call( 'get-tree' );
$reader_one_index = mcp_call( 'get-wiki-index' );
$reader_one_help  = mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) );
$reader_one_srch  = mcp_call( 'search-workspace', array( 'q' => 'unmatched496reader' ) );
mcp_assert( array( $handbook_a_496 ) === array_column( $reader_one_tree['wikiHomes'], 'id' ), '#29 (#496) reader sees only permitted handbook' );
mcp_assert( $reader_one_tree['wikiHomes'] === $reader_one_index['wikiHomes'] && $reader_one_tree['wikiHomes'] === $reader_one_help['wikiHomes'] && $reader_one_tree['wikiHomes'] === $reader_one_srch['recovery']['wikiHomes'], '#38 (#496) all four reader surfaces agree on permitted handbooks' );
foreach ( array( $reader_one_tree, $reader_one_index, $reader_one_help, $reader_one_srch ) as $payload_496 ) {
	mcp_assert( ! str_contains( wp_json_encode( $payload_496 ), 'Executive Handbook 496' ), '#38 (#496) restricted handbook title never leaks to reader' );
}
// Reader pins the readable handbook via pin-page and is denied pinning the private handbook.
$reader_pin_a = mcp_call( 'pin-page', array( 'pageId' => $handbook_a_496, 'pinned' => true ) );
mcp_assert( in_array( $handbook_a_496, $reader_pin_a['pins'], true ), '#31 (#496) reader can pin readable handbook via pin-page' );
mcp_denied( 'pin-page', array( 'pageId' => $handbook_b_496, 'pinned' => true ), 403 );

// 5. Grant, rename, revocation, trash, restoration, and undo all stay in sync without leaks.
wp_set_current_user( 1 );
$grant_b_496 = $nav_grant( $handbook_b_496, 3, 'view' );
wp_update_post( array( 'ID' => $handbook_b_496, 'post_title' => 'Renamed Executive Handbook 496' ) );
wp_set_current_user( 3 );
$reader_granted_tree = mcp_call( 'get-tree' );
$reader_granted_map  = array_column( $reader_granted_tree['wikiHomes'], 'title', 'id' );
mcp_assert( 2 === count( $reader_granted_map ) && 'Renamed Executive Handbook 496' === ( $reader_granted_map[ $handbook_b_496 ] ?? '' ), '#29 (#496) grant and rename immediately reflect in reader wikiHomes' );
mcp_call( 'pin-page', array( 'pageId' => $handbook_b_496, 'pinned' => true ) );

// Revoking grant removes private handbook from wikiHomes, pins, Help, and search recovery.
wp_set_current_user( 1 );
$nav_revoke( $handbook_b_496, $grant_b_496 );
wp_set_current_user( 3 );
$reader_revoked_tree = mcp_call( 'get-tree' );
mcp_assert( array( $handbook_a_496 ) === array_column( $reader_revoked_tree['wikiHomes'], 'id' ), '#29 (#496) revocation removes private handbook from reader wikiHomes' );
mcp_assert( ! in_array( $handbook_b_496, $reader_revoked_tree['pins'], true ) && in_array( $handbook_a_496, $reader_revoked_tree['pins'], true ), '#31 (#496) revocation prunes revoked handbook pin while preserving reader other Favorites' );
mcp_assert( ! str_contains( wp_json_encode( $reader_revoked_tree ), 'Renamed Executive Handbook 496' ), '#38 (#496) revoked handbook title suppressed after revocation' );
mcp_denied( 'pin-page', array( 'pageId' => $handbook_b_496, 'pinned' => true ), 403 );

// Trash and restore Handbook A, then undo wiki home meta.
wp_set_current_user( 1 );
wp_trash_post( $handbook_a_496 );
wp_set_current_user( 3 );
mcp_assert( array() === mcp_call( 'get-tree' )['wikiHomes'], '#29 (#496) trashing handbook removes it from wikiHomes' );
mcp_assert( false === mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) )['permissions']['hasAccessibleWiki'], '#39 (#496) trashing last readable handbook updates Help visibility' );

wp_set_current_user( 1 );
wp_untrash_post( $handbook_a_496 );
wp_update_post( array( 'ID' => $handbook_a_496, 'post_status' => 'publish' ) );
wp_set_current_user( 3 );
mcp_assert( array( $handbook_a_496 ) === array_column( mcp_call( 'get-tree' )['wikiHomes'], 'id' ), '#29 (#496) restoring handbook returns it to wikiHomes' );

wp_set_current_user( 1 );
mcp_call( 'set-wiki-home', array( 'pageId' => $handbook_a_496, 'enabled' => false ) );
wp_set_current_user( 3 );
mcp_assert( array() === mcp_call( 'get-tree' )['wikiHomes'], '#29 (#496) undoing wiki home removes shortcut while keeping page readable' );
mcp_assert( $handbook_a_496 === (int) mcp_call( 'get-document', array( 'pageId' => $handbook_a_496 ) )['id'], '#38 (#496) undoing wiki home leaves underlying page readable' );

// Cleanup #496 fixtures and restore prior legacy root.
wp_set_current_user( 1 );
wp_trash_post( $blank_home_496 );
wp_trash_post( $handbook_a_496 );
wp_trash_post( $handbook_b_496 );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $saved_legacy_root_496 ) );

// ============================================================================
// Regression #544, #545, #546: Viewer-specific masking in document ?context=edit,
// auto-generated excerpts, workspace search, and capture matching snippets.
// ============================================================================
wp_set_current_user( 1 );
$secret_546_page = $nav_page(
	'Staff only 546',
	'<!-- wp:paragraph --><p>Confidential 546 page body.</p><!-- /wp:paragraph -->',
	array( 'post_status' => 'private' )
);
$secret_546_link_page = $nav_page(
	'Secret Linked Page 546',
	'<!-- wp:paragraph --><p>Confidential linked page.</p><!-- /wp:paragraph -->',
	array( 'post_status' => 'private' )
);
$secret_546_post = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'private',
		'post_title'   => 'Secret Linked Post 546',
		'post_content' => '<!-- wp:paragraph --><p>Confidential linked post.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
$secret_546_btn_page = $nav_page(
	'Hidden Button Page 546',
	'<!-- wp:paragraph --><p>Confidential button target.</p><!-- /wp:paragraph -->',
	array( 'post_status' => 'private' )
);
$internal_546_host = $nav_page(
	'InternalHost546 Overview',
	'<!-- wp:paragraph --><p>Placeholder.</p><!-- /wp:paragraph -->',
	array(
		'post_status' => 'private',
		'meta_input'  => array( '_wp_mem_audience' => 'internal' ),
	)
);
// Store raw unredacted mention, inline page link, inline post link, and button directly in DB
// to simulate pre-existing content or targets made private after save.
global $wpdb;
$raw_546_content = sprintf(
	'<!-- wp:paragraph --><p>InternalHost546 summary mentions <span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="%1$d">Staff only 546</span>, links <a href="%2$s" data-type="page" data-id="%3$d">Secret Linked Page 546</a> and <a href="%4$s" data-type="post" data-id="%5$d">Secret Linked Post 546</a>.</p><!-- /wp:paragraph -->' . "\n" .
	'<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"metadata":{"wpMemTargetPageId":%6$d,"wpMemDefaultLabel":true}} --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="%7$s">Hidden Button Page 546</a></div><!-- /wp:button --></div><!-- /wp:buttons -->',
	$secret_546_page,
	esc_url( add_query_arg( 'page_id', $secret_546_link_page, home_url( '/' ) ) ),
	$secret_546_link_page,
	esc_url( (string) get_permalink( $secret_546_post ) ),
	$secret_546_post,
	$secret_546_btn_page,
	esc_url( add_query_arg( 'page_id', $secret_546_btn_page, home_url( '/' ) ) )
);
$wpdb->update( $wpdb->posts, array( 'post_content' => $raw_546_content ), array( 'ID' => $internal_546_host ) );
clean_post_cache( $internal_546_host );

// #544: Subscriber calling GET /wp-mem/v1/document/{internalId}?context=edit sees Restricted page, never Staff only 546.
wp_set_current_user( 3 );
$prev_nav_ctx    = $_GET['context'] ?? null;
$_GET['context'] = 'edit';
try {
	$doc_544_req = new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $internal_546_host );
	$doc_544_req->set_param( 'context', 'edit' );
	$doc_544_data = rest_do_request( $doc_544_req )->get_data();
	$doc_544_html = (string) ( $doc_544_data['html'] ?? '' );
	mcp_assert( str_contains( $doc_544_html, 'Restricted page' ), '#544 subscriber document?context=edit masks mention to Restricted page' );
	foreach ( array( 'Staff only 546', 'Secret Linked Page 546', 'Secret Linked Post 546', 'Hidden Button Page 546' ) as $leaked_544 ) {
		mcp_assert( ! str_contains( $doc_544_html, $leaked_544 ), '#544 subscriber document?context=edit never leaks ' . $leaked_544 );
	}
} finally {
	if ( null === $prev_nav_ctx ) {
		unset( $_GET['context'] );
	} else {
		$_GET['context'] = $prev_nav_ctx;
	}
}

// #546: Subscriber cannot search for any of the 4 hidden titles and never sees them in search or capture snippets.
foreach ( array( 'Staff only 546', 'Secret Linked Page 546', 'Secret Linked Post 546', 'Hidden Button Page 546' ) as $probe_546 ) {
	$probe_srch = mcp_call( 'search-workspace', array( 'q' => $probe_546 ) );
	mcp_assert( 0 === (int) $probe_srch['total'], '#546 subscriber search-workspace returns 0 results for ' . $probe_546 );

	$cap_probe_req = new WP_REST_Request( 'POST', '/wp-mem/v1/capture/matches' );
	$cap_probe_req->set_param( 'title', $probe_546 );
	$cap_probe_req->set_param( 'text', $probe_546 );
	$cap_probe_res = rest_do_request( $cap_probe_req )->get_data();
	mcp_assert( 0 === (int) ( $cap_probe_res['total'] ?? -1 ), '#546 subscriber capture/matches returns 0 matches for ' . $probe_546 );
}

$host_srch_sub = mcp_call( 'search-workspace', array( 'q' => 'InternalHost546' ) );
$host_sub_json = wp_json_encode( $host_srch_sub );
mcp_assert( 1 === (int) $host_srch_sub['total'], '#546 subscriber still finds InternalHost546 by its own title' );
mcp_assert( str_contains( $host_sub_json, 'Restricted page' ), '#546 subscriber search snippet includes Restricted page' );
foreach ( array( 'Staff only 546', 'Secret Linked Page 546', 'Secret Linked Post 546', 'Hidden Button Page 546' ) as $leaked_546 ) {
	mcp_assert( ! str_contains( $host_sub_json, $leaked_546 ), '#546 subscriber search snippet never leaks ' . $leaked_546 );
}

$cap_host_req = new WP_REST_Request( 'POST', '/wp-mem/v1/capture/matches' );
$cap_host_req->set_param( 'title', 'InternalHost546' );
$cap_host_res  = rest_do_request( $cap_host_req )->get_data();
$cap_host_json = wp_json_encode( $cap_host_res );
mcp_assert( (int) ( $cap_host_res['total'] ?? 0 ) >= 1, '#546 subscriber capture/matches finds InternalHost546 by its own title' );
mcp_assert( str_contains( $cap_host_json, 'Restricted page' ), '#546 subscriber capture snippet includes Restricted page' );
foreach ( array( 'Staff only 546', 'Secret Linked Page 546', 'Secret Linked Post 546', 'Hidden Button Page 546' ) as $leaked_546 ) {
	mcp_assert( ! str_contains( $cap_host_json, $leaked_546 ), '#546 subscriber capture snippet never leaks ' . $leaked_546 );
}

// Authorized editor searching for Staff only 546 finds InternalHost546 with resolved live title in snippet.
wp_set_current_user( 2 );
$ed_srch_546 = mcp_call( 'search-workspace', array( 'q' => 'Staff only 546' ) );
$ed_546_ids  = array_column( $ed_srch_546['results'], 'objectId' );
mcp_assert( in_array( $internal_546_host, $ed_546_ids, true ), '#546 authorized editor finds host page mentioning readable private page' );

// #545: Auto-generated excerpt on a public page mentioning a private page masks the private title for anonymous visitors.
wp_set_current_user( 1 );
$pub_545_host = $nav_page(
	'Public Excerpt Host 545',
	sprintf(
		'<!-- wp:paragraph --><p>Public announcement referencing <span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="%d">Staff only 546</span> today.</p><!-- /wp:paragraph -->',
		$secret_546_page
	),
	array( 'post_status' => 'publish', 'post_excerpt' => '' )
);
mcp_assert( ! str_contains( (string) get_post( $pub_545_host )->post_content, 'Staff only 546' ), '#545 saving public page masks stored private mention title' );
// Also verify excerpt masking when DB still holds the raw private title (e.g. target became private after save).
$wpdb->update(
	$wpdb->posts,
	array(
		'post_content' => sprintf(
			'<!-- wp:paragraph --><p>Public announcement referencing <span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="%d">Staff only 546</span> today.</p><!-- /wp:paragraph -->',
			$secret_546_page
		),
	),
	array( 'ID' => $pub_545_host )
);
clean_post_cache( $pub_545_host );

wp_set_current_user( 0 );
$pub_545_res  = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $pub_545_host ) )->get_data();
$pub_545_excp = (string) ( $pub_545_res['excerpt']['rendered'] ?? '' );
$pub_545_body = (string) ( $pub_545_res['content']['rendered'] ?? '' );
mcp_assert( ! str_contains( $pub_545_excp, 'Staff only 546' ), '#545 anonymous /wp/v2/pages excerpt.rendered never leaks private mention title' );
mcp_assert( str_contains( $pub_545_excp, 'Restricted page' ), '#545 anonymous /wp/v2/pages excerpt.rendered shows Restricted page' );
mcp_assert( ! str_contains( $pub_545_body, 'Staff only 546' ), '#545 anonymous /wp/v2/pages content.rendered never leaks private mention title' );

wp_set_current_user( 1 );
$admin_545_res  = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $pub_545_host ) )->get_data();
$admin_545_excp = (string) ( $admin_545_res['excerpt']['rendered'] ?? '' );
mcp_assert( str_contains( $admin_545_excp, 'Staff only 546' ), '#545 authorized editor still sees live private mention title in excerpt.rendered' );

// Cleanup #544/#545/#546 fixtures.
wp_trash_post( $secret_546_page );
wp_trash_post( $secret_546_link_page );
wp_trash_post( $secret_546_post );
wp_trash_post( $secret_546_btn_page );
wp_trash_post( $internal_546_host );
wp_trash_post( $pub_545_host );
