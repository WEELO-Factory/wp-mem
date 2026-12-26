<?php
/**
 * WordPress Abilities REST & local MCP adapter tests for reversible multi-home wiki pages (#38, #492).
 *
 * Covers discovery, page inspection via wp-mem/get-document, turning ordinary pages into independent
 * wiki homes and undoing them via wp-mem/set-wiki-home, automatic descendant listing, nested homes,
 * moves, trash/restore, access grants/revocations, restricted home/ancestor isolation, legacy curated
 * root compatibility, embedded shortcode single-render, backup restoration, and denied writes.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$wh_page = static function ( string $title, string $content = '', array $extra = array() ): int {
	$args = array_merge(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => $content,
		),
		$extra
	);
	if ( 'publish' === $args['post_status'] && ! array_key_exists( 'wp_mem_public', $args ) ) {
		$args['wp_mem_public'] = true;
	}
	$id = wp_insert_post( $args, true );
	mcp_assert( ! is_wp_error( $id ) && $id > 0, '#38 (#492) fixture page created: ' . $title );
	return (int) $id;
};

$wh_grant = static function ( int $page_id, int $user_id, string $level ): string {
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
	mcp_assert( ! is_wp_error( $res ) && ! empty( $res['grants'] ), '#38 (#492) sharing grant created' );
	foreach ( $res['grants'] as $grant ) {
		if ( (int) ( $grant['user_id'] ?? $grant['userId'] ?? 0 ) === $user_id && empty( $grant['revoked_at'] ) ) {
			return (string) $grant['id'];
		}
	}
	mcp_assert( false, '#38 (#492) could not locate created sharing grant ID' );
	return '';
};

$wh_revoke = static function ( int $page_id, string $grant_id ): void {
	$prev = get_current_user_id();
	wp_set_current_user( 1 );
	$res = wp_mem_mcp_request( 'DELETE', '/sharing/pages/' . $page_id . '/grants/' . $grant_id );
	wp_set_current_user( $prev );
	mcp_assert( ! is_wp_error( $res ), '#38 (#492) sharing grant revoked' );
};

// ---------------------------------------------------------------------------
// 1. Discovery & Workspace Help alignment
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
mcp_assert( wp_has_ability( 'wp-mem/list-wiki-homes' ), '#38 (#492) list-wiki-homes registered' );
mcp_assert( wp_has_ability( 'wp-mem/set-wiki-home' ), '#38 (#492) set-wiki-home registered' );

$editor_help_wiki = mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) );
mcp_assert(
	in_array( 'wp-mem/list-wiki-homes', $editor_help_wiki['topics'][0]['registeredAbilities'], true )
	&& in_array( 'wp-mem/set-wiki-home', $editor_help_wiki['topics'][0]['registeredAbilities'], true ),
	'#38 (#492) editor workspace help lists list-wiki-homes and set-wiki-home'
);
mcp_assert(
	str_contains( implode( ' ', $editor_help_wiki['topics'][0]['steps'] ), 'Turn into wiki' )
	&& str_contains( implode( ' ', $editor_help_wiki['topics'][0]['steps'] ), 'Undo wiki' ),
	'#38 (#492) editor workspace help documents Turn into wiki and Undo wiki'
);

wp_set_current_user( 3 );
$reader_help_wiki = mcp_call( 'get-workspace-help', array( 'topic' => 'wiki' ) );
mcp_assert(
	in_array( 'wp-mem/list-wiki-homes', $reader_help_wiki['topics'][0]['abilities'], true )
	&& ! in_array( 'wp-mem/set-wiki-home', $reader_help_wiki['topics'][0]['abilities'], true ),
	'#38 (#492) reader workspace help includes list-wiki-homes and excludes set-wiki-home'
);

// ---------------------------------------------------------------------------
// 2. Preserve legacy curated root until explicitly opted in
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$legacy_root_id   = $wh_page( 'Legacy Engineering Wiki', '<p>Legacy root intro.</p>' );
$legacy_guide_id  = $wh_page( 'Legacy Deploy Guide', '<p>Steps.</p>', array( 'post_parent' => $legacy_root_id ) );
$legacy_uncat_id  = $wh_page( 'Legacy Uncategorized Notes', '<p>Scratchpad.</p>', array( 'post_parent' => $legacy_root_id ) );
update_post_meta( $legacy_guide_id, '_wp_mem_wiki_category', 'guide' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $legacy_root_id ) );

$legacy_index = mcp_call( 'get-wiki-index', array( 'rootPageId' => $legacy_root_id ) );
mcp_assert( false === $legacy_index['includeUncategorized'] && 1 === $legacy_index['totalPages'], '#38 (#492) legacy configured root keeps curated index until opted in' );
mcp_assert( empty( $legacy_index['sections']['uncategorized'] ), '#38 (#492) legacy curated root excludes uncategorized descendants' );
$legacy_inventory = mcp_call( 'get-wiki-index', array( 'rootPageId' => $legacy_root_id, 'view' => 'all_pages' ) );
mcp_assert( in_array( $legacy_uncat_id, array_column( $legacy_inventory['items'], 'id' ), true ), '#38 (#497) inventory includes uncategorized pages on a curated root' );
wp_set_current_user( 3 );
$legacy_member = mcp_call( 'get-document', array( 'pageId' => $legacy_uncat_id ) );
mcp_assert( $legacy_root_id === $legacy_member['wiki']['rootPageId'] && ! $legacy_member['wiki']['canReview'], '#38 (#497) opening an inventory-only page preserves its readable root and reader permissions' );
wp_set_current_user( 1 );

$legacy_folder = $wh_page( 'Confidential folder', '', array( 'post_parent' => $legacy_root_id, 'post_status' => 'private' ) );
$legacy_shared = $wh_page( 'Shared checklist', '', array( 'post_parent' => $legacy_folder, 'post_status' => 'private' ) );
update_post_meta( $legacy_shared, '_wp_mem_wiki_category', 'policy' );
$legacy_grant = $wh_grant( $legacy_shared, 3, 'view' );
wp_set_current_user( 3 );
$shared_home = mcp_call( 'get-wiki-index', array( 'rootPageId' => $legacy_root_id ) );
$shared_row  = $shared_home['sections']['uncategorized'][0] ?? array();
mcp_assert( 2 === $shared_home['totalPages'] && $legacy_shared === ( $shared_row['id'] ?? 0 ), '#38 (#497) curated Home keeps the shared link and excludes unassigned pages' );
mcp_assert( null === $shared_row['section'] && null === $shared_row['sectionLabel'] && null === $shared_row['wikiCategory'] && ! $shared_row['canAssignSection'] && empty( $shared_home['sections']['policies'] ), '#38 (#497) a grant on the page does not reveal the section' );
$shared_inventory = mcp_call( 'get-wiki-index', array( 'rootPageId' => $legacy_root_id, 'view' => 'all_pages' ) );
mcp_assert( ! in_array( $legacy_shared, array_column( $shared_inventory['items'], 'id' ), true ), '#38 (#497) inventory still requires a readable path' );
$wh_revoke( $legacy_shared, $legacy_grant );
$revoked_home = mcp_call( 'get-wiki-index', array( 'rootPageId' => $legacy_root_id ) );
mcp_assert( 1 === $revoked_home['totalPages'] && empty( $revoked_home['sections']['uncategorized'] ), '#38 (#497) revocation removes the curated link' );
wp_set_current_user( 1 );

// ---------------------------------------------------------------------------
// 3. Turn an ordinary page into a wiki home (preserve ID, URL, blocks, hierarchy, revisions, ownership, permissions)
// ---------------------------------------------------------------------------
$alpha_blocks = "<!-- wp:paragraph --><p>Welcome to the Alpha Handbook.</p><!-- /wp:paragraph -->\n<!-- wp:paragraph --><p><a href=\"https://example.test/links\">Team links</a></p><!-- /wp:paragraph -->";
$alpha_id     = $wh_page( 'Alpha Handbook', $alpha_blocks, array( 'post_author' => 2 ) );
// Create a real revision before enabling wiki mode so we verify revision history stays intact.
wp_update_post(
	array(
		'ID'           => $alpha_id,
		'post_content' => $alpha_blocks . "\n<!-- wp:paragraph --><p>Updated intro paragraph.</p><!-- /wp:paragraph -->",
	)
);
$alpha_before_post = get_post( $alpha_id );
$alpha_url_before  = get_permalink( $alpha_id );
$alpha_revs_before = count( wp_get_post_revisions( $alpha_id ) );

$alpha_doc_before = mcp_call( 'get-document', array( 'pageId' => $alpha_id ) );
mcp_assert(
	is_array( $alpha_doc_before['wiki'] ?? null )
	&& false === $alpha_doc_before['wiki']['isHome']
	&& true === $alpha_doc_before['wiki']['canManageHome']
	&& false === $alpha_doc_before['wiki']['hasEmbeddedIndex'],
	'#38 (#492) get-document exposes wiki home eligibility before enabling'
);

$alpha_uncat_id = $wh_page( 'Alpha Onboarding', '<p>New hire checklist.</p>', array( 'post_parent' => $alpha_id ) );
$alpha_guide_id = $wh_page( 'Alpha Runbook', '<p>On-call runbook.</p>', array( 'post_parent' => $alpha_id ) );
update_post_meta( $alpha_guide_id, '_wp_mem_wiki_category', 'guide' );
mcp_call( 'review-wiki-page', array( 'pageId' => $alpha_guide_id, 'status' => 'verified', 'note' => 'Q3 verified' ) );

$alpha_priv_child_id = $wh_page( 'Alpha Private Incident', '<p>Restricted incident.</p>', array( 'post_parent' => $alpha_id, 'post_status' => 'private' ) );

$enable_alpha = mcp_call( 'set-wiki-home', array( 'pageId' => $alpha_id, 'enabled' => true ) );
mcp_assert( true === $enable_alpha['ok'] && true === $enable_alpha['isHome'] && true === $enable_alpha['changed'], '#38 (#492) set-wiki-home enables wiki mode on ordinary page' );
mcp_assert( '1' === (string) get_post_meta( $alpha_id, '_wp_mem_wiki_home', true ), '#38 (#492) _wp_mem_wiki_home meta persisted' );
mcp_assert( $legacy_root_id === (int) get_option( 'wp_mem_wiki_root_page_id', 0 ), '#38 (#492) enabling explicit wiki home preserves legacy configured root' );

// Verify repeat enable is idempotent and does not duplicate blocks or create revisions.
$enable_alpha_again = mcp_call( 'set-wiki-home', array( 'pageId' => $alpha_id, 'enabled' => true ) );
mcp_assert( true === $enable_alpha_again['ok'] && true === $enable_alpha_again['isHome'] && false === $enable_alpha_again['changed'], '#38 (#492) repeating set-wiki-home(true) is safe and idempotent' );

$alpha_after_post = get_post( $alpha_id );
mcp_assert( (int) $alpha_after_post->ID === $alpha_id, '#38 (#492) WordPress page ID preserved' );
mcp_assert( get_permalink( $alpha_id ) === $alpha_url_before, '#38 (#492) WordPress page URL preserved' );
mcp_assert( $alpha_after_post->post_content === $alpha_before_post->post_content, '#38 (#492) editable block content preserved without duplicate blocks' );
mcp_assert( (int) $alpha_after_post->post_author === 2, '#38 (#492) page post_author ownership preserved' );
mcp_assert( count( wp_get_post_revisions( $alpha_id ) ) === $alpha_revs_before, '#38 (#492) revisions preserved without spurious writes' );

$alpha_doc_after = mcp_call( 'get-document', array( 'pageId' => $alpha_id ) );
mcp_assert( true === $alpha_doc_after['wiki']['isHome'] && $alpha_id === $alpha_doc_after['wiki']['rootPageId'], '#38 (#492) get-document reflects active wiki home' );

$alpha_index = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
mcp_assert( $legacy_root_id === ( $alpha_index['configuredRootPageId'] ?? null ) && $alpha_id === $alpha_index['rootPageId'], '#38 (#492) scoped index distinguishes the legacy setting from the displayed home' );
$cleared = mcp_call( 'set-wiki-root', array( 'rootPageId' => 0 ) );
mcp_assert( 0 === $cleared['index']['configuredRootPageId'] && $alpha_id === $cleared['index']['rootPageId'], '#38 (#492) clearing the saved root displays the first readable home' );
mcp_assert( $cleared['index'] === mcp_call( 'get-wiki-index' ), '#38 (#492) clearing the root and reading the default index agree' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $legacy_root_id ) );
mcp_assert( true === $alpha_index['isExplicitHome'] && true === $alpha_index['includeUncategorized'], '#38 (#492) scoped get-wiki-index marks opted-in home' );
mcp_assert( 3 === $alpha_index['totalPages'] && 1 === $alpha_index['countsByStatus']['verified'], '#38 (#492) opted-in home counts categorized and uncategorized descendants with optional review' );
mcp_assert( array( $alpha_guide_id ) === array_column( $alpha_index['sections']['guides'], 'id' ), '#38 (#492) categorized guide preserved in guides section' );
$alpha_uncat_ids = array_column( $alpha_index['sections']['uncategorized'], 'id' );
mcp_assert( in_array( $alpha_uncat_id, $alpha_uncat_ids, true ) && in_array( $alpha_priv_child_id, $alpha_uncat_ids, true ), '#38 (#492) uncategorized descendants automatically included' );

$alpha_uncat_only = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id, 'category' => 'uncategorized' ) );
mcp_assert( 2 === $alpha_uncat_only['totalPages'] && empty( $alpha_uncat_only['sections']['guides'] ), '#38 (#492) category=uncategorized filters to uncategorized entries' );

// ---------------------------------------------------------------------------
// 4. Two independent wiki homes, nested wiki home, moves, trash & restoration
// ---------------------------------------------------------------------------
$beta_id       = $wh_page( 'Beta Playbook', '<p>Team Beta home.</p>' );
$beta_child_id = $wh_page( 'Beta Release Checklist', '<p>Checklist.</p>', array( 'post_parent' => $beta_id ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $beta_id, 'enabled' => true ) );

$sub_wiki_id   = $wh_page( 'Alpha Platform Sub-Wiki', '<p>Sub-team wiki.</p>', array( 'post_parent' => $alpha_id ) );
$sub_child_id  = $wh_page( 'Platform SLOs', '<p>SLOs.</p>', array( 'post_parent' => $sub_wiki_id ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $sub_wiki_id, 'enabled' => true ) );

$admin_homes = mcp_call( 'list-wiki-homes' );
$admin_home_ids = array_column( $admin_homes['homes'], 'id' );
mcp_assert(
	in_array( $legacy_root_id, $admin_home_ids, true )
	&& in_array( $alpha_id, $admin_home_ids, true )
	&& in_array( $beta_id, $admin_home_ids, true )
	&& in_array( $sub_wiki_id, $admin_home_ids, true ),
	'#38 (#492) list-wiki-homes discovers legacy root plus independent and nested wiki homes'
);
mcp_assert( $admin_homes['homes'] === WP_Mem_Feature_38_Wiki::get_readable_homes( 1 ), '#38 (#492) list-wiki-homes matches get_readable_homes() contract' );

// Nested home appears in Alpha's nestedHomes and entries, while its own child stays scoped inside Sub-Wiki.
$alpha_with_nested = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
mcp_assert( array( $sub_wiki_id ) === array_column( $alpha_with_nested['nestedHomes'], 'id' ), '#38 (#492) nested wiki home listed in outer wiki nestedHomes' );
mcp_assert( ! str_contains( wp_json_encode( $alpha_with_nested ), 'Platform SLOs' ), '#38 (#492) nested wiki home descendants are not duplicated in outer wiki' );
$sub_wiki_index = mcp_call( 'get-wiki-index', array( 'rootPageId' => $sub_wiki_id ) );
mcp_assert( array( $sub_child_id ) === array_column( $sub_wiki_index['sections']['uncategorized'], 'id' ), '#38 (#492) nested wiki home scopes its own descendants' );

// A nested home's entry belongs to its parent. Removing the parent's section
// must not touch the same section inside the nested home.
foreach ( array( $alpha_id, $sub_wiki_id ) as $home_id ) {
	mcp_call( 'manage-wiki-sections', array( 'rootPageId' => $home_id, 'action' => 'add', 'label' => 'Teams' ) );
}
$assigned = mcp_call( 'set-wiki-page-section', array( 'rootPageId' => $alpha_id, 'pageId' => $sub_wiki_id, 'section' => 'teams' ) );
mcp_assert( array( $sub_wiki_id ) === array_column( $assigned['index']['sections']['teams'], 'id' ), '#38 (#498) the parent wiki can categorize a nested home' );
mcp_call( 'set-wiki-page-section', array( 'rootPageId' => $sub_wiki_id, 'pageId' => $sub_child_id, 'section' => 'teams' ) );
mcp_call( 'manage-wiki-sections', array( 'rootPageId' => $alpha_id, 'action' => 'remove', 'sectionKey' => 'teams' ) );
mcp_assert( '' === get_post_meta( $sub_wiki_id, '_wp_mem_wiki_category', true ), '#38 (#498) removing the parent section clears the nested entry' );
mcp_assert( 'teams' === get_post_meta( $sub_child_id, '_wp_mem_wiki_category', true ), '#38 (#498) descendants inside the nested wiki keep their own section' );

// Move Beta Release Checklist from Beta Playbook into Alpha Handbook.
mcp_call( 'move-page', array( 'pageId' => $beta_child_id, 'parentId' => $alpha_id ) );
$beta_after_move  = mcp_call( 'get-wiki-index', array( 'rootPageId' => $beta_id ) );
$alpha_after_move = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
mcp_assert( 0 === $beta_after_move['totalPages'], '#38 (#492) moved page leaves source wiki home' );
mcp_assert( in_array( $beta_child_id, array_column( $alpha_after_move['sections']['uncategorized'], 'id' ), true ), '#38 (#492) moved page joins destination wiki home' );

// Trash and restore moved page.
wp_trash_post( $beta_child_id );
$alpha_after_trash = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
mcp_assert( ! in_array( $beta_child_id, array_column( $alpha_after_trash['sections']['uncategorized'], 'id' ), true ), '#38 (#492) trashed page removed from wiki index' );
wp_untrash_post( $beta_child_id );
wp_update_post( array( 'ID' => $beta_child_id, 'post_status' => 'publish' ) );
$alpha_after_restore = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
mcp_assert( in_array( $beta_child_id, array_column( $alpha_after_restore['sections']['uncategorized'], 'id' ), true ), '#38 (#492) restored page returns to wiki index' );

// ---------------------------------------------------------------------------
// 5. Restricted homes, restricted ancestors, direct child grants, and grant revocation
// ---------------------------------------------------------------------------
$locked_home_id  = $wh_page( 'Locked Strategy Wiki', '<p>Secret strategy.</p>', array( 'post_password' => 'topsecret' ) );
$locked_child_id = $wh_page( 'Granted Strategy Brief', '<p>Shared brief.</p>', array( 'post_parent' => $locked_home_id, 'post_status' => 'private' ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $locked_home_id, 'enabled' => true ) );
$wh_grant( $locked_child_id, 3, 'view' );

$priv_folder_id      = $wh_page( 'Restricted Folder', '<p>Private folder.</p>', array( 'post_parent' => $alpha_id, 'post_status' => 'private' ) );
$granted_leaf_id     = $wh_page( 'Granted Leaf Doc', '<p>Shared leaf.</p>', array( 'post_parent' => $priv_folder_id, 'post_status' => 'private' ) );
$wh_grant( $granted_leaf_id, 3, 'view' );

$priv_nested_home_id = $wh_page( 'Restricted Nested Wiki', '<p>Hidden sub-wiki.</p>', array( 'post_parent' => $alpha_id, 'post_status' => 'private' ) );
$priv_nested_child   = $wh_page( 'Granted Secret Sub-Child', '<p>Child.</p>', array( 'post_parent' => $priv_nested_home_id, 'post_status' => 'private' ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $priv_nested_home_id, 'enabled' => true ) );
$wh_grant( $priv_nested_child, 3, 'view' );

$priv_child_grant = $wh_grant( $alpha_priv_child_id, 3, 'view' );

wp_set_current_user( 3 );
$reader_homes = mcp_call( 'list-wiki-homes' );
$reader_home_ids = array_column( $reader_homes['homes'], 'id' );
mcp_assert( in_array( $alpha_id, $reader_home_ids, true ) && in_array( $beta_id, $reader_home_ids, true ), '#38 (#492) reader discovers readable wiki homes' );
mcp_assert( ! in_array( $locked_home_id, $reader_home_ids, true ) && ! in_array( $priv_nested_home_id, $reader_home_ids, true ), '#38 (#492) reader never discovers locked or private wiki homes' );

$locked_reader_idx = mcp_call( 'get-wiki-index', array( 'rootPageId' => $locked_home_id ) );
mcp_assert( 0 === $locked_reader_idx['rootPageId'] && null === $locked_reader_idx['rootTitle'] && 0 === $locked_reader_idx['totalPages'], '#38 (#492) locked wiki home returns empty index with zero disclosure even with granted child' );

$granted_locked_doc = mcp_call( 'get-document', array( 'pageId' => $locked_child_id ) );
mcp_assert( null === $granted_locked_doc['wiki'] || 0 === (int) ( $granted_locked_doc['wiki']['rootPageId'] ?? 0 ), '#38 (#492) get-document on granted child never exposes restricted home' );
mcp_assert( ! str_contains( wp_json_encode( $granted_locked_doc ), 'Locked Strategy Wiki' ), '#38 (#492) granted child document never leaks restricted home title' );

$alpha_reader_granted = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
$alpha_reader_json    = wp_json_encode( $alpha_reader_granted );
mcp_assert( str_contains( $alpha_reader_json, 'Alpha Private Incident' ), '#38 (#492) granted private descendant visible in reader wiki index' );
mcp_assert( str_contains( $alpha_reader_json, 'Granted Leaf Doc' ), '#38 (#492) granted leaf under private ancestor visible in reader wiki index' );
mcp_assert( ! str_contains( $alpha_reader_json, 'Restricted Folder' ), '#38 (#492) restricted intermediate ancestor title omitted from path' );
mcp_assert( ! str_contains( $alpha_reader_json, 'Restricted Nested Wiki' ) && ! str_contains( $alpha_reader_json, 'Granted Secret Sub-Child' ), '#38 (#492) restricted nested wiki home and its granted child never leak into outer wiki' );

// Revoke private descendant grant -> immediately disappears from reader index and counts.
wp_set_current_user( 1 );
$wh_revoke( $alpha_priv_child_id, $priv_child_grant );
wp_set_current_user( 3 );
$alpha_reader_revoked = mcp_call( 'get-wiki-index', array( 'rootPageId' => $alpha_id ) );
mcp_assert( $alpha_reader_revoked['totalPages'] === $alpha_reader_granted['totalPages'] - 1, '#38 (#492) revoking grant decrements reader wiki index count' );
mcp_assert( ! str_contains( wp_json_encode( $alpha_reader_revoked ), 'Alpha Private Incident' ), '#38 (#492) revoked descendant disappears from reader index' );

// ---------------------------------------------------------------------------
// 6. Undo wiki preserves page, children, links, review metadata, and other homes
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$undo_alpha = mcp_call( 'set-wiki-home', array( 'pageId' => $alpha_id, 'enabled' => false ) );
mcp_assert( true === $undo_alpha['ok'] && false === $undo_alpha['isHome'] && true === $undo_alpha['changed'], '#38 (#492) undo wiki disables explicit home mode' );
$undo_alpha_repeat = mcp_call( 'set-wiki-home', array( 'pageId' => $alpha_id, 'enabled' => false ) );
mcp_assert( true === $undo_alpha_repeat['ok'] && false === $undo_alpha_repeat['isHome'] && false === $undo_alpha_repeat['changed'], '#38 (#492) repeating undo wiki is safe and idempotent' );

mcp_assert( '' === (string) get_post_meta( $alpha_id, '_wp_mem_wiki_home', true ), '#38 (#492) _wp_mem_wiki_home meta removed on undo' );
mcp_assert( '1' === (string) get_post_meta( $beta_id, '_wp_mem_wiki_home', true ), '#38 (#492) undoing one wiki home leaves another independent home intact' );
mcp_assert( $legacy_root_id === (int) get_option( 'wp_mem_wiki_root_page_id', 0 ), '#38 (#492) undoing explicit home leaves legacy configured root intact' );
mcp_assert( 'verified' === get_post_meta( $alpha_guide_id, '_wp_mem_wiki_review_status', true ), '#38 (#492) undo preserves child review status' );
mcp_assert( 'guide' === get_post_meta( $alpha_guide_id, '_wp_mem_wiki_category', true ), '#38 (#492) undo preserves child category' );
mcp_assert( $alpha_id === (int) get_post( $alpha_guide_id )->post_parent, '#38 (#492) undo preserves child hierarchy' );

// ---------------------------------------------------------------------------
// 7. Embedded [wp_mem_wiki_index] shortcode renders once (no double rendering)
// ---------------------------------------------------------------------------
$embedded_home_id = $wh_page( 'Shortcode Wiki Home', "<p>Lead copy.</p>\n[wp_mem_wiki_index]" );
$embedded_child   = $wh_page( 'Shortcode Child Doc', '<p>Body.</p>', array( 'post_parent' => $embedded_home_id ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $embedded_home_id, 'enabled' => true ) );
$embedded_doc = mcp_call( 'get-document', array( 'pageId' => $embedded_home_id ) );
mcp_assert( true === $embedded_doc['wiki']['hasEmbeddedIndex'], '#38 (#492) get-document flags embedded shortcode to prevent double rendering' );
mcp_assert(
	1 === substr_count( (string) $embedded_doc['html'], 'class="wp-mem-wiki-embedded-index"' )
	&& 1 === substr_count( (string) $embedded_doc['html'], 'wp-mem-wiki-summary' ),
	'#38 (#492) shortcode embeds index once in rendered HTML'
);
$pattern_id = wp_insert_post(
	array(
		'post_type'    => 'wp_block',
		'post_title'   => 'Synced handbook index',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:shortcode -->[wp_mem_wiki_index]<!-- /wp:shortcode -->',
	)
);
wp_update_post( array( 'ID' => $embedded_home_id, 'post_content' => sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ) ) );
$synced_undo = mcp_call( 'set-wiki-home', array( 'pageId' => $embedded_home_id, 'enabled' => false ) );
$synced_home = mcp_call( 'set-wiki-home', array( 'pageId' => $embedded_home_id, 'enabled' => true ) );
$synced_doc  = mcp_call( 'get-document', array( 'pageId' => $embedded_home_id ) );
mcp_assert( str_contains( $synced_doc['html'], 'wp-mem-wiki-embedded-index' ) && $synced_doc['wiki']['hasEmbeddedIndex'], '#38 (#492) a shortcode rendered in a synced pattern is detected for this reader' );
mcp_assert( $synced_undo['wiki']['hasEmbeddedIndex'] && $synced_home['wiki'] === $synced_doc['wiki'], '#38 (#492) undo and enable both report the synced index and the updated wiki context matches get-document' );

// ---------------------------------------------------------------------------
// 8. Denied writes & permission boundaries (configuration rights + page edit access)
// ---------------------------------------------------------------------------
// Reader denied even with a page-scoped edit grant (lacks edit_pages config rights).
$reader_edit_grant = $wh_grant( $beta_id, 3, 'edit' );
wp_set_current_user( 3 );
mcp_denied( 'set-wiki-home', array( 'pageId' => $beta_id, 'enabled' => false ), 403 );
mcp_denied( 'set-wiki-home', array( 'pageId' => $alpha_id, 'enabled' => true ), 403 );
mcp_assert( '1' === (string) get_post_meta( $beta_id, '_wp_mem_wiki_home', true ), '#38 (#492) denied reader write leaves wiki home intact' );

wp_set_current_user( 1 );
$wh_revoke( $beta_id, $reader_edit_grant );

// User with edit_pages + edit_published_pages (no edit_others_pages) cannot toggle another user's page,
// CAN toggle their own page, and a user with edit_pages only is denied on another user's page.
add_role(
	'wiki_home_editor_own',
	'Wiki Home Editor Own',
	array(
		'read'                 => true,
		'edit_pages'           => true,
		'edit_published_pages' => true,
	)
);
$own_editor_id = (int) wp_insert_user(
	array(
		'user_login' => 'wikihomeown492',
		'user_email' => 'wikihomeown492@example.test',
		'user_pass'  => 'WikiHomeOwn492!Pass',
		'role'       => 'wiki_home_editor_own',
	)
);
$own_page_id = $wh_page( 'Own Team Wiki', '<p>Owned page.</p>', array( 'post_author' => $own_editor_id ) );

try {
	wp_set_current_user( $own_editor_id );
	mcp_denied( 'set-wiki-home', array( 'pageId' => $beta_id, 'enabled' => false ), 403 );
	$own_enable = mcp_call( 'set-wiki-home', array( 'pageId' => $own_page_id, 'enabled' => true ) );
	mcp_assert( true === $own_enable['ok'] && true === $own_enable['isHome'], '#38 (#492) user with edit_pages + edit_post can enable wiki home on own page' );
	mcp_call( 'set-wiki-home', array( 'pageId' => $own_page_id, 'enabled' => false ) );
} finally {
	remove_role( 'wiki_home_editor_own' );
	wp_set_current_user( 1 );
}

// Ineligible targets (blog post, database record, trashed page, missing ID) denied.
$blog_post_id = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Not A Page' ) );
$db_res       = mcp_call( 'create-database', array( 'title' => 'Wiki Guard DB', 'visibility' => 'private' ) );
$rec_res      = mcp_call( 'create-record', array( 'databaseId' => (int) $db_res['database']['id'], 'title' => 'Wiki Guard Record' ) );
$trashed_id   = $wh_page( 'Trashed Wiki Candidate' );
wp_trash_post( $trashed_id );

mcp_denied( 'set-wiki-home', array( 'pageId' => $blog_post_id, 'enabled' => true ), 403 );
mcp_denied( 'set-wiki-home', array( 'pageId' => (int) $rec_res['record']['id'], 'enabled' => true ), 403 );
mcp_denied( 'set-wiki-home', array( 'pageId' => $trashed_id, 'enabled' => true ), 403 );
mcp_denied( 'set-wiki-home', array( 'pageId' => 999999, 'enabled' => true ), 403 );

// ---------------------------------------------------------------------------
// 9. Backup snapshot & restore preserves both explicit wiki homes and legacy root
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$snap_created = mcp_call(
	'create-workspace-backup',
	array(
		'label'        => 'Wiki homes 492 snapshot',
		'storePrivate' => true,
	)
);
mcp_assert( ! empty( $snap_created['snapshotId'] ), '#38 (#492) workspace backup snapshot created' );
$snap_id = (string) $snap_created['snapshotId'];

// Remove explicit home & clear legacy root, then restore from snapshot using duplicate handling = update.
mcp_call( 'set-wiki-home', array( 'pageId' => $beta_id, 'enabled' => false ) );
mcp_call( 'set-wiki-root', array( 'rootPageId' => 0 ) );
mcp_assert( '' === (string) get_post_meta( $beta_id, '_wp_mem_wiki_home', true ), '#38 (#492) beta home cleared before restore' );

$snap_val = mcp_call(
	'validate-workspace-backup',
	array(
		'snapshotId'        => $snap_id,
		'duplicateHandling' => 'update',
	)
);
mcp_assert( true === ( $snap_val['valid'] ?? false ) && ! empty( $snap_val['confirmationToken'] ), '#38 (#492) backup validation returned confirmation token' );
$snap_res = mcp_call(
	'restore-workspace-backup',
	array(
		'snapshotId'        => $snap_id,
		'confirm'           => true,
		'confirmationToken' => (string) $snap_val['confirmationToken'],
		'duplicateHandling' => 'update',
	)
);
mcp_assert( 'completed' === ( $snap_res['status'] ?? '' ), '#38 (#492) backup restore completed' );
$restored_beta_id   = (int) ( $snap_res['idMap']['pages'][ $beta_id ] ?? 0 );
$restored_legacy_id = (int) ( $snap_res['idMap']['pages'][ $legacy_root_id ] ?? 0 );
mcp_assert( $restored_beta_id > 0 && '1' === (string) get_post_meta( $restored_beta_id, '_wp_mem_wiki_home', true ), '#38 (#492) backup restore preserved _wp_mem_wiki_home on explicit wiki home' );
mcp_assert( $restored_legacy_id > 0 && $restored_legacy_id === (int) get_option( 'wp_mem_wiki_root_page_id', 0 ), '#38 (#492) backup restore preserved legacy wp_mem_wiki_root_page_id' );

mcp_feature( 38 );
