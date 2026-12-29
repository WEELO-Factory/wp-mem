<?php
/**
 * Integration tests for wp-mem MCP discussions abilities (#63–69).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$discussions_mail_file = getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl';

$read_mail = static function () use ( $discussions_mail_file ): array {
	if ( ! is_file( $discussions_mail_file ) ) {
		return array();
	}
	$lines = file( $discussions_mail_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
	if ( ! is_array( $lines ) ) {
		return array();
	}
	$items = array();
	foreach ( $lines as $line ) {
		$decoded = json_decode( $line, true );
		if ( is_array( $decoded ) ) {
			$items[] = $decoded;
		}
	}
	return $items;
};

$create_page = static function ( string $title, string $text, array $extra = array() ): int {
	$status = (string) ( $extra['post_status'] ?? 'publish' );
	$args   = array_merge(
		array(
			'post_type'      => 'page',
			'post_status'    => $status,
			'post_title'     => $title,
			'post_content'   => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->',
			'post_author'    => 1,
			'comment_status' => 'open',
			'wp_mem_public'  => 'publish' === $status,
		),
		$extra
	);
	$id = wp_insert_post( $args, true );
	mcp_assert( ! is_wp_error( $id ) && (int) $id > 0, 'Failed to create fixture page: ' . $title );
	return (int) $id;
};

$grant_page_access = static function ( int $page_id, int $target_user_id, string $level ): string {
	$previous = get_current_user_id();
	wp_set_current_user( 1 );
	$req = new WP_REST_Request( 'POST', '/wp-mem/v1/sharing/pages/' . $page_id . '/grants' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( array( 'user_id' => $target_user_id, 'level' => $level ) ) );
	$res  = rest_do_request( $req );
	$data = $res->get_data();
	wp_set_current_user( $previous );
	mcp_assert( ! $res->is_error(), 'Failed to create page grant fixture.' );
	foreach ( (array) ( $data['grants'] ?? array() ) as $grant ) {
		if ( (int) ( $grant['userId'] ?? 0 ) === $target_user_id ) {
			return (string) $grant['id'];
		}
	}
	mcp_assert( false, 'Grant ID not found in fixture response.' );
	return '';
};

$revoke_page_grant = static function ( int $page_id, string $grant_id ): void {
	$previous = get_current_user_id();
	wp_set_current_user( 1 );
	$req = new WP_REST_Request( 'DELETE', '/wp-mem/v1/sharing/pages/' . $page_id . '/grants/' . $grant_id );
	$res = rest_do_request( $req );
	wp_set_current_user( $previous );
	mcp_assert( ! $res->is_error(), 'Failed to revoke page grant fixture.' );
};

// =========================================================================
// #63 — Discuss a page in comments, threaded replies, and open/close settings
// =========================================================================
wp_set_current_user( 1 );
$launch_page = $create_page( 'Product Launch Plan', 'Key milestones for launch week.' );
$other_page  = $create_page( 'Other Reference Page', 'Unrelated page for cross-page checks.' );
$priv_page   = $create_page( 'Private Team Brief', 'Restricted team draft.', array( 'post_status' => 'private' ) );

$comment_res = mcp_call(
	'add-comment',
	array(
		'pageId'  => $launch_page,
		'content' => 'Should we include Q3 metrics here?',
	)
);
$root_cid = (int) ( $comment_res['commentId'] ?? 0 );
mcp_assert( $root_cid > 0, '#63 add-comment must return a positive commentId.' );
mcp_assert( 1 === count( $comment_res['comments'] ?? array() ), '#63 add-comment must return the new root comment.' );

// Empty comment rejected.
mcp_denied( 'add-comment', array( 'pageId' => $launch_page, 'content' => '   ' ), 400 );
// Cross-page parentId rejected.
mcp_denied( 'add-comment', array( 'pageId' => $other_page, 'content' => 'Cross-page reply', 'parentId' => $root_cid ), 400 );

// Reader (ID 3) reads discussion, posts a threaded reply, cannot change settings.
wp_set_current_user( 3 );
$reader_disc = mcp_call( 'get-discussions', array( 'pageId' => $launch_page ) );
mcp_assert( true === $reader_disc['commentsOpen'], '#63 reader sees commentsOpen=true.' );
mcp_assert( true === $reader_disc['canComment'], '#63 reader can comment on open published page.' );
mcp_assert( false === $reader_disc['canEdit'], '#63 reader cannot edit.' );
mcp_assert( empty( $reader_disc['notes'] ), '#63 reader must never receive private notes.' );

$reply_res = mcp_call(
	'add-comment',
	array(
		'pageId'   => $launch_page,
		'parentId' => $root_cid,
		'content'  => 'Yes, let us add revenue and churn.',
	)
);
mcp_assert( (int) ( $reply_res['commentId'] ?? 0 ) > 0, '#63 reader reply returns commentId.' );
mcp_assert( 1 === count( $reply_res['comments'][0]['replies'] ?? array() ), '#63 reply is nested under root comment.' );
mcp_assert( 'Yes, let us add revenue and churn.' === ( $reply_res['comments'][0]['replies'][0]['content'] ?? '' ), '#63 reply content persisted.' );

// Reader cannot close/open discussion settings or read unshared private page discussions.
mcp_denied( 'set-discussion-settings', array( 'pageId' => $launch_page, 'commentsOpen' => false ), 403 );
mcp_denied( 'get-discussions', array( 'pageId' => $priv_page ), 403 );
mcp_denied( 'add-comment', array( 'pageId' => $priv_page, 'content' => 'Unauthorized private comment' ), 403 );

// Explicitly granted commenter on a private page CAN read & comment, still cannot change settings.
$priv_comment_grant = $grant_page_access( $priv_page, 3, 'comment' );
wp_set_current_user( 3 );
$priv_comment_res = mcp_call( 'add-comment', array( 'pageId' => $priv_page, 'content' => 'Collaborator comment on private brief.' ) );
mcp_assert( (int) ( $priv_comment_res['commentId'] ?? 0 ) > 0, '#63 granted commenter can comment on private page.' );
mcp_denied( 'set-discussion-settings', array( 'pageId' => $priv_page, 'commentsOpen' => false ), 403 );
$revoke_page_grant( $priv_page, $priv_comment_grant );

// Admin closes discussion; new replies fail while prior comments remain readable.
wp_set_current_user( 1 );
$closed = mcp_call( 'set-discussion-settings', array( 'pageId' => $launch_page, 'commentsOpen' => false ) );
mcp_assert( false === $closed['commentsOpen'], '#63 admin closes comments.' );

wp_set_current_user( 3 );
mcp_denied( 'add-comment', array( 'pageId' => $launch_page, 'parentId' => $root_cid, 'content' => 'Reply after close' ), 403 );
$after_close = mcp_call( 'get-discussions', array( 'pageId' => $launch_page ) );
mcp_assert( false === $after_close['commentsOpen'], '#63 closed state persists.' );
mcp_assert( 1 === count( $after_close['comments'] ) && 1 === count( $after_close['comments'][0]['replies'] ), '#63 prior comments remain readable after close.' );

// Admin reopens discussion; reader can reply again.
wp_set_current_user( 1 );
$reopened = mcp_call( 'set-discussion-settings', array( 'pageId' => $launch_page, 'commentsOpen' => true ) );
mcp_assert( true === $reopened['commentsOpen'], '#63 admin reopens comments.' );
wp_set_current_user( 3 );
$reply_after_reopen = mcp_call( 'add-comment', array( 'pageId' => $launch_page, 'parentId' => $root_cid, 'content' => 'Confirmed after reopen.' ) );
mcp_assert( 2 === count( $reply_after_reopen['comments'][0]['replies'] ?? array() ), '#63 replying works again after reopening.' );

// #63/#378 draft page starts with comments closed; editor enables comments and threads replies.
wp_set_current_user( 1 );
$draft_plan = $create_page(
	'Draft Planning Notes',
	'Participant follow-up items.',
	array(
		'post_status'    => 'draft',
		'comment_status' => 'closed',
	)
);
$draft_disc = mcp_call( 'get-discussions', array( 'pageId' => $draft_plan ) );
mcp_assert( 'draft' === ( $draft_disc['postStatus'] ?? '' ), '#63/#378 get-discussions exposes draft postStatus.' );
mcp_assert( false === ( $draft_disc['commentsOpen'] ?? true ), '#63/#378 draft page reports commentsOpen=false before enabling.' );
mcp_denied( 'add-comment', array( 'pageId' => $draft_plan, 'content' => 'Blocked while closed' ), 403 );
$draft_opened = mcp_call( 'set-discussion-settings', array( 'pageId' => $draft_plan, 'commentsOpen' => true ) );
mcp_assert( true === ( $draft_opened['commentsOpen'] ?? false ), '#63/#378 editor enables comments on draft.' );
$draft_root = mcp_call( 'add-comment', array( 'pageId' => $draft_plan, 'content' => 'Follow up with workshop attendees?' ) );
$draft_cid  = (int) ( $draft_root['commentId'] ?? 0 );
wp_set_current_user( 2 );
$draft_reply = mcp_call( 'add-comment', array( 'pageId' => $draft_plan, 'parentId' => $draft_cid, 'content' => 'Yes, sending reminders today.' ) );
mcp_assert( 1 === count( $draft_reply['comments'][0]['replies'] ?? array() ), '#63/#378 draft comment reply nests cleanly.' );

// #63 WordPress manual moderation holds non-moderator comments until approved, and core Notes stay isolated.
wp_set_current_user( 1 );
$core_note_boundary = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $launch_page,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Private core note boundary check.',
		'comment_type'     => 'note',
		'comment_approved' => 0,
	)
);
update_option( 'comment_moderation', '1' );
try {
	wp_set_current_user( 3 );
	$held_res = mcp_call( 'add-comment', array( 'pageId' => $launch_page, 'content' => 'Awaiting moderator approval.' ) );
	$held_cid = (int) ( $held_res['commentId'] ?? 0 );
	mcp_assert( 'hold' === ( $held_res['status'] ?? '' ), '#63 manual moderation holds subscriber comment.' );
	mcp_assert( false === strpos( wp_json_encode( $held_res['comments'] ?? array() ), 'Awaiting moderator approval.' ), '#63 unapproved comment stays hidden from discussion list.' );
	mcp_denied( 'add-comment', array( 'pageId' => $launch_page, 'parentId' => $core_note_boundary, 'content' => 'Cannot reply to core note' ), 400 );
	$core_note_req = new WP_REST_Request( 'GET', '/wp/v2/comments' );
	$core_note_req->set_query_params( array( 'post' => $launch_page, 'type' => 'note' ) );
	mcp_assert( 403 === rest_do_request( $core_note_req )->get_status(), '#63 reader denied core Notes via WP REST.' );
	$reader_boundary = mcp_call( 'get-discussions', array( 'pageId' => $launch_page ) );
	mcp_assert( empty( $reader_boundary['notes'] ) && false === strpos( wp_json_encode( $reader_boundary ), 'Private core note boundary check.' ), '#63 core note hidden from reader discussions.' );

	wp_set_current_user( 1 );
	wp_set_comment_status( $held_cid, 'approve' );
	wp_set_current_user( 3 );
	$after_approve = mcp_call( 'get-discussions', array( 'pageId' => $launch_page ) );
	mcp_assert( false !== strpos( wp_json_encode( $after_approve['comments'] ?? array() ), 'Awaiting moderator approval.' ), '#63 approved moderated comment appears in discussion.' );
} finally {
	update_option( 'comment_moderation', '0' );
	wp_delete_comment( $core_note_boundary, true );
}

// No impersonation or arbitrary extra params accepted.
wp_set_current_user( 3 );
mcp_denied( 'add-comment', array( 'pageId' => $launch_page, 'content' => 'Spoof attempt', 'userId' => 1 ), 400 );

// #579 Regression: toggling discussion settings as a user without unfiltered_html
// preserves stored block HTML, fires native WordPress hooks, and restores KSES afterwards.
wp_set_current_user( 1 );
$kses_markup_579 = '<!-- wp:html --><iframe src="https://example.test/embed" title="Quarterly chart"></iframe><!-- /wp:html -->' . "\n\n"
	. '<!-- wp:paragraph {"note":"a\\\\b"} --><p>Keep stored HTML intact.</p><!-- /wp:paragraph -->';
$kses_excerpt_579 = '<iframe src="https://example.test/excerpt" title="Excerpt frame"></iframe>';
$kses_page_579    = wp_insert_post(
	wp_slash(
		array(
			'post_type'      => 'page',
			'post_title'     => 'KSES Safe Discussion Page 579',
			'post_content'   => $kses_markup_579,
			'post_excerpt'   => $kses_excerpt_579,
			'post_status'    => 'private',
			'post_author'    => 1,
			'comment_status' => 'closed',
		)
	),
	true
);
mcp_assert( is_int( $kses_page_579 ) && $kses_page_579 > 0, '#579 created private page with KSES-sensitive HTML block.' );
$page_579_before         = get_post( $kses_page_579 );
$page_579_content_before = (string) $page_579_before->post_content;
$page_579_excerpt_before = (string) $page_579_before->post_excerpt;
mcp_assert( str_contains( $page_579_content_before, '<iframe src="https://example.test/embed"' ), '#579 fixture stores admin-authored iframe markup.' );
mcp_assert( ! user_can( 3, 'unfiltered_html' ), '#579 subscriber lacks unfiltered_html.' );

// Scoped editor (subscriber with page-scoped edit grant) toggles comments open and closed.
// Also trigger an unrelated nested post save inside wp_insert_post_empty_content to confirm
// KSES stays registered throughout and only the target status-only write preserves stored HTML.
$edit_grant_579         = $grant_page_access( $kses_page_579, 3, 'edit' );
$hooks_579              = array();
$kses_in_empty_hook     = null;
$kses_in_save_hook      = null;
$nested_unrelated_id    = 0;
$nested_save_triggered  = false;
$on_empty_nested_579    = static function ( $maybe_empty, $postarr ) use ( $kses_page_579, &$kses_in_empty_hook, &$nested_unrelated_id, &$nested_save_triggered ) {
	if ( ! $nested_save_triggered && (int) ( $postarr['ID'] ?? 0 ) === $kses_page_579 ) {
		$nested_save_triggered = true;
		$kses_in_empty_hook    = ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
		$nested_unrelated_id   = (int) wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_title'   => 'Nested Unrelated Save 579',
					'post_content' => '<iframe src="https://example.test/nested-strip"></iframe><p>Nested safe text</p>',
					'post_status'  => 'draft',
					'post_author'  => 3,
				)
			),
			true
		);
	}
	return $maybe_empty;
};
$on_updated_579 = static function ( $post_id ) use ( $kses_page_579, &$hooks_579 ) {
	if ( (int) $post_id === $kses_page_579 ) {
		$hooks_579[] = 'post_updated';
	}
};
$on_save_579 = static function ( $post_id ) use ( $kses_page_579, &$hooks_579, &$kses_in_save_hook ) {
	if ( (int) $post_id === $kses_page_579 ) {
		$hooks_579[]       = 'save_post_page';
		$kses_in_save_hook = ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
	}
};
$on_after_579 = static function ( $post_id ) use ( $kses_page_579, &$hooks_579 ) {
	if ( (int) $post_id === $kses_page_579 ) {
		$hooks_579[] = 'wp_after_insert_post';
	}
};
add_filter( 'wp_insert_post_empty_content', $on_empty_nested_579, 5, 2 );
add_action( 'post_updated', $on_updated_579 );
add_action( 'save_post_page', $on_save_579 );
add_action( 'wp_after_insert_post', $on_after_579 );
try {
	wp_set_current_user( 3 );
	$opened_579 = mcp_call( 'set-discussion-settings', array( 'pageId' => $kses_page_579, 'commentsOpen' => true ) );
	mcp_assert( true === ( $opened_579['commentsOpen'] ?? false ), '#579 scoped editor opens comments.' );
	clean_post_cache( $kses_page_579 );
	$after_open_579 = get_post( $kses_page_579 );
	mcp_assert( $page_579_content_before === (string) $after_open_579->post_content, '#579 opening comments preserves stored block HTML verbatim.' );
	mcp_assert( $page_579_excerpt_before === (string) $after_open_579->post_excerpt, '#579 opening comments preserves stored excerpt verbatim.' );
	mcp_assert( array( 'post_updated', 'save_post_page', 'wp_after_insert_post' ) === $hooks_579, '#579 native WordPress post-update hooks fire.' );
	mcp_assert( true === $nested_save_triggered && $nested_unrelated_id > 0, '#579 nested unrelated save executed during wp_insert_post_empty_content.' );
	mcp_assert( true === $kses_in_empty_hook, '#579 KSES filters remain registered during wp_insert_post_empty_content.' );
	mcp_assert( ! str_contains( (string) get_post( $nested_unrelated_id )->post_content, '<iframe' ) && str_contains( (string) get_post( $nested_unrelated_id )->post_content, '<p>Nested safe text</p>' ), '#579 unrelated nested save still goes through normal KSES sanitization.' );
	mcp_assert( true === $kses_in_save_hook, '#579 KSES filters remain registered when save_post hooks run.' );
	mcp_assert( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ), '#579 KSES content filter remains active after toggling.' );

	// First update on a fresh page may create an initial revision; verify any stored revision also preserved HTML verbatim.
	$revs_after_open_579 = array_values( wp_get_post_revisions( $kses_page_579 ) );
	mcp_assert( count( $revs_after_open_579 ) >= 1, '#579 initial revision created on first update of fresh page.' );
	mcp_assert( $page_579_content_before === (string) $revs_after_open_579[0]->post_content, '#579 stored revision preserves block HTML verbatim.' );
	mcp_assert( $page_579_excerpt_before === (string) $revs_after_open_579[0]->post_excerpt, '#579 stored revision preserves excerpt verbatim.' );

	$closed_579 = mcp_call( 'set-discussion-settings', array( 'pageId' => $kses_page_579, 'commentsOpen' => false ) );
	mcp_assert( false === ( $closed_579['commentsOpen'] ?? true ), '#579 scoped editor closes comments.' );
	clean_post_cache( $kses_page_579 );
	mcp_assert( $page_579_content_before === (string) get_post( $kses_page_579 )->post_content, '#579 closing comments preserves stored block HTML verbatim.' );
	mcp_assert( count( $revs_after_open_579 ) === count( wp_get_post_revisions( $kses_page_579 ) ), '#579 subsequent comment toggle creates no spurious revision.' );

	// Untitled page whose stored content is pure KSES-stripped markup still toggles without empty_content error.
	wp_set_current_user( 1 );
	$untitled_frame_579 = wp_insert_post(
		wp_slash(
			array(
				'post_type'      => 'page',
				'post_title'     => '',
				'post_content'   => '<iframe src="https://example.test/untitled-frame" title="Untitled"></iframe>',
				'post_excerpt'   => '',
				'post_status'    => 'private',
				'post_author'    => 1,
				'comment_status' => 'closed',
			)
		),
		true
	);
	mcp_assert( is_int( $untitled_frame_579 ) && $untitled_frame_579 > 0, '#579 created untitled pure-iframe fixture.' );
	$untitled_before_579 = (string) get_post( $untitled_frame_579 )->post_content;
	$grant_page_access( $untitled_frame_579, 3, 'edit' );
	wp_set_current_user( 3 );
	$untitled_opened_579 = mcp_call( 'set-discussion-settings', array( 'pageId' => $untitled_frame_579, 'commentsOpen' => true ) );
	clean_post_cache( $untitled_frame_579 );
	mcp_assert( true === ( $untitled_opened_579['commentsOpen'] ?? false ) && $untitled_before_579 === (string) get_post( $untitled_frame_579 )->post_content, '#579 untitled pure-iframe page toggles comments without empty_content failure.' );

	// Subsequent ordinary content update by the same non-unfiltered_html user still goes through KSES.
	$probe_post_579 = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'page',
				'post_title'   => 'KSES Restoration Probe 579',
				'post_content' => '<iframe src="https://example.test/should-strip"></iframe><p>Safe text</p>',
				'post_status'  => 'draft',
				'post_author'  => 3,
			)
		),
		true
	);
	mcp_assert( is_int( $probe_post_579 ) && $probe_post_579 > 0, '#579 created KSES restoration probe.' );
	mcp_assert( ! str_contains( (string) get_post( $probe_post_579 )->post_content, '<iframe' ), '#579 KSES still filters subsequent non-toggle writes.' );
} finally {
	remove_filter( 'wp_insert_post_empty_content', $on_empty_nested_579, 5 );
	remove_action( 'post_updated', $on_updated_579 );
	remove_action( 'save_post_page', $on_save_579 );
	remove_action( 'wp_after_insert_post', $on_after_579 );
}

// Revoking the edit grant restores 403 denial without touching discussion status or content.
$revoke_page_grant( $kses_page_579, $edit_grant_579 );
wp_set_current_user( 3 );
mcp_denied( 'set-discussion-settings', array( 'pageId' => $kses_page_579, 'commentsOpen' => true ), 403 );
clean_post_cache( $kses_page_579 );
mcp_assert( ! comments_open( $kses_page_579 ) && $page_579_content_before === (string) get_post( $kses_page_579 )->post_content, '#579 denied toggle leaves discussion closed and HTML unchanged.' );

// Author role (without unfiltered_html) owning a post toggles discussion settings cleanly.
wp_set_current_user( 1 );
$author_579 = wp_insert_user(
	array(
		'user_login' => 'author_disc_579',
		'user_email' => 'author-disc-579@example.test',
		'user_pass'  => 'AuthorDisc579Pass!',
		'role'       => 'author',
	)
);
mcp_assert( ! is_wp_error( $author_579 ) && $author_579 > 0 && ! user_can( $author_579, 'unfiltered_html' ), '#579 created author user without unfiltered_html.' );
$author_post_579 = wp_insert_post(
	wp_slash(
		array(
			'post_type'      => 'post',
			'post_title'     => 'Author Discussion Post 579',
			'post_content'   => $kses_markup_579,
			'post_status'    => 'private',
			'post_author'    => $author_579,
			'comment_status' => 'closed',
		)
	),
	true
);
$author_post_before_579 = (string) get_post( $author_post_579 )->post_content;
wp_set_current_user( $author_579 );
$author_opened_579 = mcp_call( 'set-discussion-settings', array( 'pageId' => $author_post_579, 'commentsOpen' => true ) );
mcp_assert( true === ( $author_opened_579['commentsOpen'] ?? false ), '#579 author opens comments on owned post.' );
clean_post_cache( $author_post_579 );
mcp_assert( $author_post_before_579 === (string) get_post( $author_post_579 )->post_content, '#579 author discussion toggle preserves stored HTML verbatim.' );
wp_set_current_user( 1 );

mcp_feature( 63 );

// =========================================================================
// #64 — Anchored private editorial notes, replies, orphan detection & privacy
// =========================================================================
wp_set_current_user( 1 );
$revenue_page = $create_page( 'Annual Revenue Report', 'Revenue grew 42 percent year over year in the autumn quarter.' );

$note_res = mcp_call(
	'add-note',
	array(
		'pageId'  => $revenue_page,
		'content' => 'Verify this figure against finance spreadsheet.',
		'anchor'  => array(
			'quote'   => '42 percent year over year',
			'blockId' => 'blk-rev-1',
		),
	)
);
$note_id = (string) ( $note_res['noteId'] ?? '' );
mcp_assert( '' !== $note_id, '#64 add-note returns noteId.' );
mcp_assert( 1 === count( $note_res['notes'] ?? array() ), '#64 add-note persists note.' );
mcp_assert( false === ( $note_res['notes'][0]['anchor']['orphaned'] ?? true ), '#64 anchor matches current page text.' );
mcp_assert( '42 percent year over year' === ( $note_res['notes'][0]['anchor']['quote'] ?? '' ), '#64 anchor quote preserved.' );
mcp_assert( is_int( $note_res['notes'][0]['anchor']['startOffset'] ?? null ), '#64 anchor startOffset computed.' );

// Editor (ID 2) reads private note and replies.
wp_set_current_user( 2 );
$editor_disc = mcp_call( 'get-discussions', array( 'pageId' => $revenue_page ) );
mcp_assert( 1 === count( $editor_disc['notes'] ?? array() ), '#64 editor sees private notes.' );
$note_reply = mcp_call(
	'reply-note',
	array(
		'pageId'  => $revenue_page,
		'noteId'  => $note_id,
		'content' => 'Checked with CFO, numbers match.',
	)
);
mcp_assert( '' !== (string) ( $note_reply['replyId'] ?? '' ), '#64 reply-note returns replyId.' );
mcp_assert( 1 === count( $note_reply['notes'][0]['replies'] ?? array() ), '#64 note reply persisted.' );

// Reader (non-editor) cannot see, add, or reply to private notes.
wp_set_current_user( 3 );
$reader_rev = mcp_call( 'get-discussions', array( 'pageId' => $revenue_page ) );
mcp_assert( empty( $reader_rev['notes'] ), '#64 non-editor must never see private notes.' );
mcp_assert( false === strpos( wp_json_encode( $reader_rev ), 'finance spreadsheet' ), '#64 private note text absent from non-editor response.' );
mcp_denied( 'add-note', array( 'pageId' => $revenue_page, 'content' => 'Unauthorized note' ), 403 );
mcp_denied( 'reply-note', array( 'pageId' => $revenue_page, 'noteId' => $note_id, 'content' => 'Unauthorized reply' ), 403 );

// Guest editor (subscriber with explicit page edit grant) CAN add & read private notes on THAT page.
$guest_edit_page  = $create_page( 'Guest Editable Brief', 'Shared section text for guest review.', array( 'post_status' => 'private' ) );
$guest_edit_grant = $grant_page_access( $guest_edit_page, 3, 'edit' );
wp_set_current_user( 3 );
$guest_note = mcp_call(
	'add-note',
	array(
		'pageId'  => $guest_edit_page,
		'content' => 'Guest editor anchored feedback.',
		'anchor'  => array( 'quote' => 'Shared section text' ),
	)
);
mcp_assert( '' !== (string) ( $guest_note['noteId'] ?? '' ), '#64 guest editor with edit grant can add private notes without global edit_pages.' );
$revoke_page_grant( $guest_edit_page, $guest_edit_grant );
mcp_denied( 'get-discussions', array( 'pageId' => $guest_edit_page ), 403 );

// Change quoted passage on page -> anchor becomes orphaned while note and reply remain intact.
wp_set_current_user( 1 );
wp_update_post(
	array(
		'ID'           => $revenue_page,
		'post_content' => '<!-- wp:paragraph --><p>Audited budget summary approved by finance.</p><!-- /wp:paragraph -->',
	)
);
wp_set_current_user( 2 );
$after_edit_disc = mcp_call( 'get-discussions', array( 'pageId' => $revenue_page ) );
mcp_assert( true === ( $after_edit_disc['notes'][0]['anchor']['orphaned'] ?? false ), '#64 anchor flagged orphaned when quoted passage changes.' );
mcp_assert( false === ( $after_edit_disc['notes'][0]['anchor']['ambiguous'] ?? true ), '#64 orphaned anchor is not marked ambiguous.' );
mcp_assert( 0 === (int) ( $after_edit_disc['notes'][0]['anchor']['matchCount'] ?? -1 ), '#64 orphaned anchor reports zero matches.' );
mcp_assert( array_key_exists( 'startOffset', $after_edit_disc['notes'][0]['anchor'] ) && null === $after_edit_disc['notes'][0]['anchor']['startOffset'], '#64 orphaned anchor startOffset is null.' );
mcp_assert( '42 percent year over year' === ( $after_edit_disc['notes'][0]['anchor']['quote'] ?? '' ), '#64 orphaned anchor keeps original quote.' );
mcp_assert( 1 === count( $after_edit_disc['notes'][0]['replies'] ?? array() ), '#64 note reply preserved after passage edit.' );

// Repeated quotes: context prefix/suffix disambiguates across nearby edits; missing context fails safely as ambiguous.
wp_set_current_user( 1 );
$repeated_page = $create_page(
	'Repeated Budget Plan',
	'Draft budget overview for Q1.',
	array(
		'post_content' => '<!-- wp:paragraph --><p>Draft budget overview for Q1.</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:paragraph --><p>Final budget forecast for Q2.</p><!-- /wp:paragraph -->',
	)
);
$contextual_note = mcp_call(
	'add-note',
	array(
		'pageId'  => $repeated_page,
		'content' => 'Confirm Q2 budget totals.',
		'anchor'  => array(
			'quote'  => 'budget',
			'prefix' => 'Final ',
			'suffix' => ' forecast for Q2.',
		),
	)
);
$contextual_id = (string) ( $contextual_note['noteId'] ?? '' );
$ctx_anchor_before = $contextual_note['notes'][0]['anchor'] ?? array();
mcp_assert( false === ( $ctx_anchor_before['orphaned'] ?? true ) && false === ( $ctx_anchor_before['ambiguous'] ?? true ), '#64 contextual anchor resolves uniquely among repeated words.' );
mcp_assert( 2 === (int) ( $ctx_anchor_before['matchCount'] ?? 0 ), '#64 contextual anchor reports repeated matchCount.' );
$offset_before = (int) ( $ctx_anchor_before['startOffset'] ?? -1 );
mcp_assert( $offset_before > 20, '#64 contextual anchor resolves to the second occurrence, not the first.' );

$ambiguous_note = mcp_call(
	'add-note',
	array(
		'pageId'  => $repeated_page,
		'content' => 'Unscoped repeated quote note.',
		'anchor'  => array( 'quote' => 'budget' ),
	)
);
$ambig_anchor = $ambiguous_note['notes'][1]['anchor'] ?? array();
mcp_assert( false === ( $ambig_anchor['orphaned'] ?? true ) && true === ( $ambig_anchor['ambiguous'] ?? false ), '#64 repeated quote without context is marked ambiguous.' );
mcp_assert(
	array_key_exists( 'startOffset', $ambig_anchor ) && null === $ambig_anchor['startOffset'] &&
	array_key_exists( 'endOffset', $ambig_anchor ) && null === $ambig_anchor['endOffset'],
	'#64 ambiguous anchor does not guess offsets.'
);
mcp_assert( 2 === (int) ( $ambig_anchor['matchCount'] ?? 0 ), '#64 ambiguous anchor reports matchCount.' );

// Nearby edit shifts offsets; another editor reads shifted unique offset and replies.
wp_update_post(
	array(
		'ID'           => $repeated_page,
		'post_content' => '<!-- wp:paragraph --><p>Revised. Draft budget overview for Q1.</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:paragraph --><p>Updated budget forecast for Q2.</p><!-- /wp:paragraph -->',
	)
);
wp_set_current_user( 2 );
$shifted_disc = mcp_call( 'get-discussions', array( 'pageId' => $repeated_page ) );
$shifted_ctx  = $shifted_disc['notes'][0]['anchor'] ?? array();
mcp_assert( false === ( $shifted_ctx['orphaned'] ?? true ) && false === ( $shifted_ctx['ambiguous'] ?? true ), '#64 contextual anchor survives nearby edits.' );
mcp_assert( (int) ( $shifted_ctx['startOffset'] ?? -1 ) > $offset_before, '#64 contextual anchor startOffset shifts with nearby edits.' );
mcp_assert( true === ( $shifted_disc['notes'][1]['anchor']['ambiguous'] ?? false ), '#64 unscoped repeated quote stays ambiguous after nearby edits.' );
$ctx_reply = mcp_call(
	'reply-note',
	array(
		'pageId'  => $repeated_page,
		'noteId'  => $contextual_id,
		'content' => 'Confirmed by team.',
	)
);
mcp_assert( 1 === count( $ctx_reply['notes'][0]['replies'] ?? array() ), '#64 another editor replies to contextualized note.' );
// Non-editor remains barred from private notes and anchors on repeated page.
wp_set_current_user( 3 );
$reader_repeated = mcp_call( 'get-discussions', array( 'pageId' => $repeated_page ) );
mcp_assert( empty( $reader_repeated['notes'] ), '#64 non-editor receives no private notes on repeated-quote page.' );
wp_set_current_user( 2 );

// Invalid anchor quote / invalid noteId path rejected.
mcp_denied( 'add-note', array( 'pageId' => $revenue_page, 'content' => 'Bad anchor', 'anchor' => array( 'quote' => '   ' ) ), 400 );
mcp_denied( 'reply-note', array( 'pageId' => $revenue_page, 'noteId' => '../bad', 'content' => 'Traversal' ), 400 );
mcp_feature( 64 );

// =========================================================================
// #65 — Resolve and reopen discussion threads
// =========================================================================
wp_set_current_user( 1 );
$resolved_res = mcp_call(
	'set-note-status',
	array(
		'pageId' => $revenue_page,
		'noteId' => $note_id,
		'status' => 'resolved',
	)
);
mcp_assert( 'resolved' === ( $resolved_res['notes'][0]['status'] ?? '' ), '#65 note transitions to resolved.' );
mcp_assert( '' !== (string) ( $resolved_res['notes'][0]['resolvedBy'] ?? '' ), '#65 resolvedBy recorded.' );
mcp_assert( null !== ( $resolved_res['notes'][0]['resolvedAt'] ?? null ), '#65 resolvedAt recorded.' );
mcp_assert( 1 === count( $resolved_res['notes'][0]['replies'] ?? array() ), '#65 resolving preserves existing replies.' );

// Editor sees resolved state and reopens the thread.
wp_set_current_user( 2 );
$editor_resolved = mcp_call( 'get-discussions', array( 'pageId' => $revenue_page ) );
mcp_assert( 'resolved' === ( $editor_resolved['notes'][0]['status'] ?? '' ), '#65 resolved state persists for another editor.' );

$reopened_note = mcp_call(
	'set-note-status',
	array(
		'pageId' => $revenue_page,
		'noteId' => $note_id,
		'status' => 'open',
	)
);
mcp_assert( 'open' === ( $reopened_note['notes'][0]['status'] ?? '' ), '#65 another editor can reopen resolved thread.' );
mcp_assert( array_key_exists( 'resolvedAt', $reopened_note['notes'][0] ) && null === $reopened_note['notes'][0]['resolvedAt'], '#65 reopening clears resolvedAt.' );
mcp_assert( 1 === count( $reopened_note['notes'][0]['replies'] ?? array() ), '#65 reopening preserves replies.' );

// #65 Core Notes end-to-end: two threads, marker stripped on resolve, preserved quote on reopen,
// orphaned after owning-block edit (never reattaching to unrelated block), and reader mutation denial.
wp_set_current_user( 1 );
$core_notes_page = $create_page(
	'Core Notes Resolution Spec',
	'Confirm March 15 deadline with ops.'
);
$cn1 = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $core_notes_page,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Double check March 15 with ops.',
		'comment_type'     => 'note',
		'comment_approved' => 0,
	)
);
$cn2 = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $core_notes_page,
		'user_id'          => 1,
		'comment_author'   => 'admin',
		'comment_content'  => 'Confirm Q4 budget signoff.',
		'comment_type'     => 'note',
		'comment_approved' => 0,
	)
);
wp_update_post(
	array(
		'ID'           => $core_notes_page,
		'post_content' => sprintf(
			'<!-- wp:paragraph {"metadata":{"noteId":%1$d}} --><p>Confirm <mark class="wp-note" data-id="%1$d">March 15</mark> deadline with ops.</p><!-- /wp:paragraph -->' . "\n" .
			'<!-- wp:paragraph {"metadata":{"noteId":%2$d}} --><p>Verify <mark class="wp-note" data-id="%2$d">Q4 budget</mark> before launch.</p><!-- /wp:paragraph -->',
			$cn1,
			$cn2
		),
	)
);
$cn1_id = 'note_core_' . $cn1;
$cn2_id = 'note_core_' . $cn2;

wp_set_current_user( 2 );
$cn_reply = mcp_call( 'reply-note', array( 'pageId' => $core_notes_page, 'noteId' => $cn1_id, 'content' => 'Ops confirmed March 15.' ) );
mcp_assert( 1 === count( $cn_reply['notes'][0]['replies'] ?? array() ), '#65 second editor replies to core Note thread.' );

// Resolve thread 1 and simulate WP 7.2 removing <mark class="wp-note" data-id="cn1"> while leaving metadata.noteId and thread 2 untouched.
wp_set_current_user( 1 );
$cn_resolved = mcp_call( 'set-note-status', array( 'pageId' => $core_notes_page, 'noteId' => $cn1_id, 'status' => 'resolved' ) );
wp_update_post(
	array(
		'ID'           => $core_notes_page,
		'post_content' => sprintf(
			'<!-- wp:paragraph {"metadata":{"noteId":%1$d}} --><p>Confirm March 15 deadline with ops.</p><!-- /wp:paragraph -->' . "\n" .
			'<!-- wp:paragraph {"metadata":{"noteId":%2$d}} --><p>Verify <mark class="wp-note" data-id="%2$d">Q4 budget</mark> before launch.</p><!-- /wp:paragraph -->',
			$cn1,
			$cn2
		),
	)
);

wp_set_current_user( 2 );
$cn_after_resolve = mcp_call( 'get-discussions', array( 'pageId' => $core_notes_page ) );
mcp_assert( 'resolved' === ( $cn_after_resolve['notes'][0]['status'] ?? '' ), '#65 core Note 1 shows resolved to second editor.' );
mcp_assert( 'March 15' === ( $cn_after_resolve['notes'][0]['anchor']['quote'] ?? '' ) && false === ( $cn_after_resolve['notes'][0]['anchor']['orphaned'] ?? true ), '#65 preserved quote survives core marker removal.' );
mcp_assert( 'open' === ( $cn_after_resolve['notes'][1]['status'] ?? '' ) && 'Q4 budget' === ( $cn_after_resolve['notes'][1]['anchor']['quote'] ?? '' ), '#65 untouched core Note 2 stays open with its quote.' );

// Second editor reopens thread 1 -> status, quote and reply survive.
$cn_reopened = mcp_call( 'set-note-status', array( 'pageId' => $core_notes_page, 'noteId' => $cn1_id, 'status' => 'open' ) );
mcp_assert( 'open' === ( $cn_reopened['notes'][0]['status'] ?? '' ) && array_key_exists( 'resolvedAt', $cn_reopened['notes'][0] ) && null === $cn_reopened['notes'][0]['resolvedAt'], '#65 core Note 1 reopens cleanly.' );
mcp_assert( 'March 15' === ( $cn_reopened['notes'][0]['anchor']['quote'] ?? '' ) && false === ( $cn_reopened['notes'][0]['anchor']['orphaned'] ?? true ), '#65 reopened core Note 1 preserves exact quote.' );
mcp_assert( 1 === count( $cn_reopened['notes'][0]['replies'] ?? array() ), '#65 reopened core Note 1 preserves replies.' );

// Edit thread 1's owning block to replace "March 15" with "April 2", while placing "March 15" in an unrelated third block.
wp_set_current_user( 1 );
wp_update_post(
	array(
		'ID'           => $core_notes_page,
		'post_content' => sprintf(
			'<!-- wp:paragraph {"metadata":{"noteId":%1$d}} --><p>Confirm April 2 deadline with ops.</p><!-- /wp:paragraph -->' . "\n" .
			'<!-- wp:paragraph {"metadata":{"noteId":%2$d}} --><p>Verify <mark class="wp-note" data-id="%2$d">Q4 budget</mark> before launch.</p><!-- /wp:paragraph -->' . "\n" .
			'<!-- wp:paragraph --><p>Archive note from March 15 last year.</p><!-- /wp:paragraph -->',
			$cn1,
			$cn2
		),
	)
);
wp_set_current_user( 2 );
$cn_after_edit = mcp_call( 'get-discussions', array( 'pageId' => $core_notes_page ) );
mcp_assert( true === ( $cn_after_edit['notes'][0]['anchor']['orphaned'] ?? false ), '#65 edited owning block orphans core Note 1 without reattaching to unrelated paragraph.' );
mcp_assert( array_key_exists( 'startOffset', $cn_after_edit['notes'][0]['anchor'] ) && null === $cn_after_edit['notes'][0]['anchor']['startOffset'], '#65 orphaned core Note 1 clears startOffset.' );
mcp_assert( 'March 15' === ( $cn_after_edit['notes'][0]['anchor']['quote'] ?? '' ), '#65 orphaned core Note 1 preserves original quote.' );
mcp_assert( false === ( $cn_after_edit['notes'][1]['anchor']['orphaned'] ?? true ), '#65 core Note 2 remains anchored after editing block 1.' );

// Reader denied reading or mutating core Notes.
wp_set_current_user( 3 );
$cn_reader = mcp_call( 'get-discussions', array( 'pageId' => $core_notes_page ) );
mcp_assert( empty( $cn_reader['notes'] ), '#65 reader cannot view core Notes.' );
mcp_denied( 'set-note-status', array( 'pageId' => $core_notes_page, 'noteId' => $cn1_id, 'status' => 'resolved' ), 403 );
mcp_denied( 'reply-note', array( 'pageId' => $core_notes_page, 'noteId' => $cn1_id, 'content' => 'Reader mutation blocked' ), 403 );

// Reject unrelated pageId, invalid status, invalid noteId, and read-only user.
wp_set_current_user( 2 );
mcp_denied( 'set-note-status', array( 'pageId' => $other_page, 'noteId' => $note_id, 'status' => 'resolved' ), 404 );
mcp_denied( 'set-note-status', array( 'pageId' => $revenue_page, 'noteId' => $note_id, 'status' => 'archived' ), 400 );
mcp_denied( 'set-note-status', array( 'pageId' => $revenue_page, 'noteId' => 'bad/id', 'status' => 'resolved' ), 400 );
wp_set_current_user( 3 );
mcp_denied( 'set-note-status', array( 'pageId' => $revenue_page, 'noteId' => $note_id, 'status' => 'resolved' ), 403 );
mcp_feature( 65 );

// =========================================================================
// #66 — Mention people, pages, and dates in page blocks AND discussions
// =========================================================================
wp_set_current_user( 1 );
$public_target  = $create_page( 'Roadmap Q4', 'Quarterly roadmap targets.' );
$private_target = $create_page( 'Executive Compensation Secret', 'Confidential pay figures.', array( 'post_status' => 'private' ) );
$kickoff_page   = $create_page( 'Kickoff Notes', 'Owner:' );

// Create a private database and a published wp_mem_record inside it to verify record privacy.
$private_db_id = (int) wp_insert_post(
	array(
		'post_type'   => 'wp_mem_db',
		'post_status' => 'private',
		'post_title'  => 'Private Deals DB',
		'post_author' => 1,
	),
	true
);
$private_rec_id = (int) wp_insert_post(
	array(
		'post_type'      => 'wp_mem_record',
		'post_status'    => 'publish',
		'post_title'     => 'Confidential Deal 777',
		'post_content'   => '<!-- wp:paragraph --><p>Secret acquisition terms.</p><!-- /wp:paragraph -->',
		'post_author'    => 1,
		'comment_status' => 'open',
	),
	true
);
update_post_meta( $private_rec_id, '_wp_mem_db', $private_db_id );

// Admin suggestions (global block-editor mode, without pageId).
$sugg_people = mcp_call( 'suggest-mentions', array( 'query' => 'editor' ) );
mcp_assert( count( $sugg_people['people'] ?? array() ) >= 1, '#66 global suggest-mentions returns editor.' );
mcp_assert( false === strpos( wp_json_encode( $sugg_people ), '@example.test' ), '#66 suggestions must never leak email addresses.' );

$sugg_exec = mcp_call( 'suggest-mentions', array( 'query' => 'Executive' ) );
mcp_assert(
	in_array( $private_target, array_column( $sugg_exec['pages'] ?? array(), 'id' ), true ),
	'#66 admin sees private page in suggestions.'
);

$sugg_rec = mcp_call( 'suggest-mentions', array( 'query' => 'Confidential' ) );
mcp_assert(
	false === strpos( wp_json_encode( $sugg_rec ), 'Confidential Deal 777' ),
	'#66 private database records never appear in page mention suggestions.'
);

$sugg_date = mcp_call( 'suggest-mentions', array( 'query' => 'tomorrow', 'today' => '2026-12-18' ) );
mcp_assert( '2026-12-19' === ( $sugg_date['dates'][0]['value'] ?? '' ), '#66 relative date tomorrow normalizes to ISO.' );
$sugg_bad_date = mcp_call( 'suggest-mentions', array( 'query' => '2027-02-31', 'today' => '2026-12-18' ) );
mcp_assert( empty( $sugg_bad_date['dates'] ), '#66 invalid calendar date is not suggested.' );

// Reader suggestions: global without pageId denied; page-scoped hides private pages and records.
wp_set_current_user( 3 );
mcp_denied( 'suggest-mentions', array( 'query' => 'Roadmap' ), 403 );
mcp_denied( 'suggest-mentions', array( 'pageId' => $private_target, 'query' => 'Roadmap' ), 403 );
mcp_denied( 'suggest-mentions', array( 'pageId' => $private_rec_id, 'query' => 'Roadmap' ), 403 );
mcp_denied( 'get-discussions', array( 'pageId' => $private_rec_id ), 403 );

$reader_sugg_pub = mcp_call( 'suggest-mentions', array( 'pageId' => $kickoff_page, 'query' => 'Roadmap' ) );
mcp_assert(
	in_array( $public_target, array_column( $reader_sugg_pub['pages'] ?? array(), 'id' ), true ),
	'#66 reader sees accessible public page in page-scoped suggestions.'
);
$reader_sugg_priv = mcp_call( 'suggest-mentions', array( 'pageId' => $kickoff_page, 'query' => 'Executive' ) );
mcp_assert(
	false === strpos( wp_json_encode( $reader_sugg_priv ), 'Executive Compensation Secret' ),
	'#66 reader never sees inaccessible private page in suggestions.'
);

// Admin inserts person, public page, private page, and relative/ISO dates into page blocks.
wp_set_current_user( 1 );
$ins_person = mcp_call(
	'insert-page-mention',
	array(
		'pageId'     => $kickoff_page,
		'type'       => 'person',
		'targetId'   => 2,
		'blockIndex' => 0,
	)
);
mcp_assert( 'person' === ( $ins_person['mention']['type'] ?? '' ) && 2 === (int) ( $ins_person['mention']['id'] ?? 0 ), '#66 person mention inserted.' );

$ins_pub_page = mcp_call(
	'insert-page-mention',
	array(
		'pageId'     => $kickoff_page,
		'type'       => 'page',
		'targetId'   => $public_target,
		'blockIndex' => 0,
		'prefix'     => 'see ',
	)
);
mcp_assert( 'Roadmap Q4' === ( $ins_pub_page['mention']['label'] ?? '' ), '#66 public page mention inserted.' );

$ins_priv_page = mcp_call(
	'insert-page-mention',
	array(
		'pageId'     => $kickoff_page,
		'type'       => 'page',
		'targetId'   => $private_target,
		'blockIndex' => 0,
		'prefix'     => 'and ',
	)
);
mcp_assert( 'Executive Compensation Secret' === ( $ins_priv_page['mention']['label'] ?? '' ), '#66 admin sees private page label when inserting.' );

$ins_date = mcp_call(
	'insert-page-mention',
	array(
		'pageId'     => $kickoff_page,
		'type'       => 'date',
		'date'       => 'tomorrow',
		'today'      => '2026-12-18',
		'blockIndex' => 0,
		'prefix'     => 'due ',
	)
);
mcp_assert( '2026-12-19' === ( $ins_date['mention']['value'] ?? '' ), '#66 relative date normalized to 2026-12-19 in block.' );

// Append a new paragraph block (no blockIndex) with explicit ISO date.
$ins_append = mcp_call(
	'insert-page-mention',
	array(
		'pageId' => $kickoff_page,
		'type'   => 'date',
		'date'   => '2027-05-01',
		'prefix' => 'Milestone: ',
	)
);
mcp_assert( 1 === (int) ( $ins_append['blockIndex'] ?? -1 ), '#66 omitting blockIndex appends a new paragraph block.' );

// Stored raw post_content never stores the private page title in plain text.
$raw_kickoff = (string) get_post_field( 'post_content', $kickoff_page );
mcp_assert( false === strpos( $raw_kickoff, 'Executive Compensation Secret' ), '#66 raw page content never persists private page title.' );

// Reject record as page mention target, stale replaceText, invalid date, missing targetId, and unauthorized editor.
mcp_denied( 'insert-page-mention', array( 'pageId' => $kickoff_page, 'type' => 'page', 'targetId' => $private_rec_id ), 403 );
mcp_denied( 'insert-page-mention', array( 'pageId' => $kickoff_page, 'type' => 'page' ), 400 );
mcp_denied( 'insert-page-mention', array( 'pageId' => $kickoff_page, 'type' => 'person' ), 400 );
mcp_denied( 'insert-page-mention', array( 'pageId' => $kickoff_page, 'type' => 'date', 'date' => '2027-02-31' ), 400 );
mcp_denied( 'insert-page-mention', array( 'pageId' => $kickoff_page, 'type' => 'date', 'date' => '2027-05-01', 'blockIndex' => 0, 'replaceText' => 'nonexistent phrase' ), 409 );

// Successful replaceText in a dedicated page preserves surrounding text.
$replace_page = $create_page( 'Replace Mention Page', 'Assigned to @owner for review.' );
$replaced_res = mcp_call(
	'insert-page-mention',
	array(
		'pageId'      => $replace_page,
		'type'        => 'person',
		'targetId'    => 2,
		'blockIndex'  => 0,
		'replaceText' => '@owner',
	)
);
mcp_assert( false !== strpos( $replaced_res['html'], 'Assigned to' ) && false !== strpos( $replaced_res['html'], 'for review.' ), '#66 replaceText preserves surrounding text.' );
mcp_assert( false === strpos( $replaced_res['html'], '@owner' ), '#66 replaceText replaces placeholder.' );

// Password-protected and trashed pages fail closed for non-editors.
$pw_page      = $create_page( 'Locked Page', 'Protected text.', array( 'post_password' => 'secret-pass' ) );
$trashed_page = $create_page( 'Trashed Page', 'Deleted text.' );
wp_trash_post( $trashed_page );
wp_set_current_user( 3 );
mcp_denied( 'get-discussions', array( 'pageId' => $pw_page ), 403 );
mcp_denied( 'get-page-mentions', array( 'pageId' => $pw_page ), 403 );
mcp_denied( 'add-comment', array( 'pageId' => $pw_page, 'content' => 'Blocked comment' ), 403 );
mcp_denied( 'get-discussions', array( 'pageId' => $trashed_page ), 403 );
mcp_denied( 'get-page-mentions', array( 'pageId' => $private_rec_id ), 403 );
wp_set_current_user( 1 );
mcp_denied( 'get-discussions', array( 'pageId' => $trashed_page ), 403 );
// Admin (who owns private DB) CAN discuss the private record, while reader remains denied.
$rec_disc = mcp_call( 'get-discussions', array( 'pageId' => $private_rec_id ) );
mcp_assert( $private_rec_id === (int) ( $rec_disc['pageId'] ?? 0 ), '#66 authorized DB editor can read record discussions.' );

// Read page mentions from two accounts: admin sees private target, reader sees masked Restricted page.
$admin_page_mentions = mcp_call( 'get-page-mentions', array( 'pageId' => $kickoff_page ) );
mcp_assert( 5 === count( $admin_page_mentions['mentions'] ?? array() ), '#66 admin sees all 5 inserted mentions.' );
mcp_assert( false !== strpos( $admin_page_mentions['html'], 'Executive Compensation Secret' ), '#66 admin rendered HTML resolves private page title.' );
mcp_assert( false !== strpos( $admin_page_mentions['html'], 'Roadmap Q4' ), '#66 admin rendered HTML resolves public page title.' );
mcp_assert( false !== strpos( $admin_page_mentions['html'], '2026-12-19' ), '#66 admin rendered HTML contains normalized date.' );

wp_set_current_user( 3 );
mcp_denied( 'insert-page-mention', array( 'pageId' => $kickoff_page, 'type' => 'date', 'date' => '2027-05-01' ), 403 );
$reader_page_mentions = mcp_call( 'get-page-mentions', array( 'pageId' => $kickoff_page ) );
mcp_assert( false === strpos( wp_json_encode( $reader_page_mentions ), 'Executive Compensation Secret' ), '#66 reader page mentions & HTML never disclose private page title.' );
mcp_assert( false !== strpos( $reader_page_mentions['html'], 'Restricted page' ), '#66 reader rendered HTML masks private page as Restricted page.' );
$masked_found = false;
foreach ( (array) ( $reader_page_mentions['mentions'] ?? array() ) as $pm ) {
	if ( 'page' === ( $pm['type'] ?? '' ) && false === ( $pm['accessible'] ?? true ) ) {
		mcp_assert( 0 === (int) ( $pm['id'] ?? -1 ), '#66 masked page mention hides target ID.' );
		mcp_assert( 'Restricted page' === ( $pm['label'] ?? '' ), '#66 masked page mention label is Restricted page.' );
		mcp_assert( array_key_exists( 'href', $pm ) && null === $pm['href'], '#66 masked page mention href is null.' );
		$masked_found = true;
	}
}
mcp_assert( $masked_found, '#66 reader metadata includes masked entry for private page.' );

// Guest editor (subscriber with edit grant) can insert mentions into granted page, but NOT mention inaccessible private pages.
$guest_mention_page  = $create_page( 'Guest Mention Page', 'Notes:' );
$guest_mention_grant = $grant_page_access( $guest_mention_page, 3, 'edit' );
wp_set_current_user( 3 );
mcp_denied( 'insert-page-mention', array( 'pageId' => $guest_mention_page, 'type' => 'page', 'targetId' => $private_target ), 403 );
$guest_ins = mcp_call( 'insert-page-mention', array( 'pageId' => $guest_mention_page, 'type' => 'date', 'date' => '2027-07-04', 'blockIndex' => 0 ) );
mcp_assert( 1 === count( $guest_ins['mentions'] ?? array() ) && '2027-07-04' === ( $guest_ins['mentions'][0]['value'] ?? '' ), '#66 guest editor date mention survives KSES.' );
$revoke_page_grant( $guest_mention_page, $guest_mention_grant );

// Discussion mentions: admin mentions reader + private page + date in a comment on Kickoff Notes.
wp_set_current_user( 1 );
$mail_before_masked = count( $read_mail() );
$disc_mention_res   = mcp_call(
	'add-comment',
	array(
		'pageId'   => $kickoff_page,
		'content'  => 'Please review Executive Compensation Secret with @reader by 2027-06-15.',
		'mentions' => array(
			array( 'type' => 'person', 'id' => 3 ),
			array( 'type' => 'page', 'id' => $private_target, 'label' => 'Executive Compensation Secret' ),
			array( 'type' => 'date', 'value' => '2027-06-15' ),
		),
	)
);
$disc_mention_cid = (int) ( $disc_mention_res['commentId'] ?? 0 );
$raw_comment      = get_comment( $disc_mention_cid );
mcp_assert(
	$raw_comment instanceof WP_Comment && false === strpos( (string) $raw_comment->comment_content, 'Executive Compensation Secret' ),
	'#66 stored raw comment tokenizes private page title instead of persisting plain text.'
);
mcp_assert(
	false !== strpos( (string) ( $disc_mention_res['comments'][0]['content'] ?? '' ), 'Executive Compensation Secret' ),
	'#66 admin sees resolved private page title in discussion.'
);

// Reader sees masked Private page in discussion, inbox, and email, and cannot forge or mention private page.
wp_set_current_user( 3 );
$reader_kickoff_disc = mcp_call( 'get-discussions', array( 'pageId' => $kickoff_page ) );
mcp_assert( false === strpos( wp_json_encode( $reader_kickoff_disc ), 'Executive Compensation Secret' ), '#66 reader discussion never discloses private page title.' );
mcp_assert( false !== strpos( (string) ( $reader_kickoff_disc['comments'][0]['content'] ?? '' ), 'Private page' ), '#66 reader comment text masks private page as Private page.' );
mcp_denied(
	'add-comment',
	array(
		'pageId'   => $kickoff_page,
		'content'  => 'Attempting unauthorized page mention',
		'mentions' => array( array( 'type' => 'page', 'id' => $private_target ) ),
	),
	403
);
$forged = mcp_call(
	'add-comment',
	array(
		'pageId'  => $kickoff_page,
		'content' => 'Forged token [[page:' . $private_target . ']] and record [[page:' . $private_rec_id . ']]',
	)
);
$forged_node = end( $forged['comments'] );
mcp_assert( false === strpos( (string) ( $forged_node['content'] ?? '' ), 'Executive Compensation Secret' ), '#66 forged page token never discloses private page title.' );
mcp_assert( false === strpos( (string) ( $forged_node['content'] ?? '' ), 'Confidential Deal 777' ), '#66 forged record token never discloses record title.' );

$reader_inbox_masked = mcp_call( 'get-inbox' );
mcp_assert( false === strpos( wp_json_encode( $reader_inbox_masked ), 'Executive Compensation Secret' ), '#66 inbox notification conceals private page title.' );
mcp_assert( false !== strpos( wp_json_encode( $reader_inbox_masked ), 'Private page' ), '#66 inbox notification shows masked Private page.' );

$mails_after_masked = array_slice( $read_mail(), $mail_before_masked );
$masked_mail        = null;
foreach ( $mails_after_masked as $m ) {
	if ( 'reader@example.test' === ( $m['to'] ?? '' ) && false !== strpos( (string) ( $m['subject'] ?? '' ), 'mentioned you' ) ) {
		$masked_mail = $m;
		break;
	}
}
mcp_assert( null !== $masked_mail, '#66/#69 reader received mention email.' );
mcp_assert( false !== strpos( (string) $masked_mail['message'], 'Private page' ), '#66/#69 email masks private page as Private page.' );
mcp_assert( false === strpos( (string) $masked_mail['message'], 'Executive Compensation Secret' ), '#66/#69 email never leaks private page title.' );
// #66 Multiword spaced relative dates, private-note suggestion scope, grant/revocation body consistency,
// and deduplicated new body person mention notifications for eligible vs ineligible accounts.
wp_set_current_user( 1 );
$sugg_next_week = mcp_call( 'suggest-mentions', array( 'query' => 'next week', 'today' => '2026-12-21' ) );
mcp_assert( '2026-12-28' === ( $sugg_next_week['dates'][0]['value'] ?? '' ), '#66 multiword next week resolves to 2026-12-28.' );
$sugg_next_space = mcp_call( 'suggest-mentions', array( 'query' => 'next ', 'today' => '2026-12-21' ) );
mcp_assert( in_array( '2026-12-28', array_column( $sugg_next_space['dates'] ?? array(), 'value' ), true ), '#66 partial spaced date prefix "next " returns Next week / Next Monday.' );
$sugg_in_days = mcp_call( 'suggest-mentions', array( 'query' => 'in 3 days', 'today' => '2026-12-21' ) );
mcp_assert( '2026-12-24' === ( $sugg_in_days['dates'][0]['value'] ?? '' ), '#66 multiword "in 3 days" resolves to 2026-12-24.' );

// Private-note mention scope excludes ineligible reader and denies non-editors.
$note_scope_sugg = mcp_call( 'suggest-mentions', array( 'pageId' => $kickoff_page, 'scope' => 'note', 'query' => '' ) );
$note_people_ids = array_column( $note_scope_sugg['people'] ?? array(), 'id' );
mcp_assert( in_array( 2, $note_people_ids, true ) && ! in_array( 3, $note_people_ids, true ), '#66 private-note suggestions include editors and exclude ineligible readers.' );
wp_set_current_user( 3 );
mcp_denied( 'suggest-mentions', array( 'pageId' => $kickoff_page, 'scope' => 'note', 'query' => '' ), 403 );

// Granted private page mention resolves consistently in body HTML + metadata and masks immediately upon revocation.
$priv_mention_grant = $grant_page_access( $private_target, 3, 'view' );
wp_set_current_user( 3 );
$reader_granted_pm = mcp_call( 'get-page-mentions', array( 'pageId' => $kickoff_page ) );
mcp_assert( false !== strpos( (string) ( $reader_granted_pm['html'] ?? '' ), 'Executive Compensation Secret' ), '#66 granted private page mention resolves in rendered body HTML.' );
$granted_meta_ok = false;
foreach ( (array) ( $reader_granted_pm['mentions'] ?? array() ) as $pm ) {
	if ( 'page' === ( $pm['type'] ?? '' ) && $private_target === (int) ( $pm['id'] ?? 0 ) && ! empty( $pm['accessible'] ) ) {
		$granted_meta_ok = true;
	}
}
mcp_assert( $granted_meta_ok, '#66 granted private page mention resolves in metadata.' );
$revoke_page_grant( $private_target, $priv_mention_grant );
wp_set_current_user( 3 );
$reader_revoked_pm = mcp_call( 'get-page-mentions', array( 'pageId' => $kickoff_page ) );
mcp_assert( false === strpos( wp_json_encode( $reader_revoked_pm ), 'Executive Compensation Secret' ), '#66 revoked grant immediately re-masks body HTML and metadata.' );

// Body person mention notifications: eligible notified once, duplicate saves suppressed, ineligible skipped.
delete_user_option( 2, 'wp_mem_inbox' );
delete_user_option( 3, 'wp_mem_inbox' );
wp_set_current_user( 1 );
$body_pub_page  = $create_page( 'Body Mention Public Host', 'Lead:' );
$body_priv_page = $create_page( 'Body Mention Private Host', 'Secret owner:', array( 'post_status' => 'private' ) );
$mail_before_bm = count( $read_mail() );

mcp_call( 'insert-page-mention', array( 'pageId' => $body_pub_page, 'type' => 'person', 'targetId' => 3, 'blockIndex' => 0 ) );
// Duplicate save with unrelated text must NOT emit a second inbox item or email.
wp_update_post(
	array(
		'ID'           => $body_pub_page,
		'post_content' => (string) get_post_field( 'post_content', $body_pub_page ) . "\n<!-- wp:paragraph --><p>Follow-up edit.</p><!-- /wp:paragraph -->",
	)
);
// Unshared private page: reader (ineligible) gets ZERO inbox/email, editor (eligible) gets 1 redacted inbox/email (none on re-save).
mcp_call( 'insert-page-mention', array( 'pageId' => $body_priv_page, 'type' => 'person', 'targetId' => 3, 'blockIndex' => 0 ) );
mcp_call( 'insert-page-mention', array( 'pageId' => $body_priv_page, 'type' => 'person', 'targetId' => 2, 'blockIndex' => 0 ) );
wp_update_post(
	array(
		'ID'           => $body_priv_page,
		'post_content' => (string) get_post_field( 'post_content', $body_priv_page ) . "\n<!-- wp:paragraph --><p>Second private save.</p><!-- /wp:paragraph -->",
	)
);

wp_set_current_user( 3 );
$reader_bm_inbox = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $reader_bm_inbox['items'] ?? array() ) && $body_pub_page === (int) ( $reader_bm_inbox['items'][0]['pageId'] ?? 0 ), '#66 eligible body mention notifies reader once and skips ineligible private page and duplicate save.' );

wp_set_current_user( 2 );
$editor_bm_inbox = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $editor_bm_inbox['items'] ?? array() ) && $body_priv_page === (int) ( $editor_bm_inbox['items'][0]['pageId'] ?? 0 ), '#66 eligible private body mention notifies editor once with no duplicate on re-save.' );
mcp_assert( false === strpos( wp_json_encode( $editor_bm_inbox ), 'Secret owner:' ), '#66 private body mention inbox preview is redacted.' );

$bm_mails        = array_slice( $read_mail(), $mail_before_bm );
$reader_bm_mails = array_values( array_filter( $bm_mails, static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) && false !== strpos( (string) ( $m['subject'] ?? '' ), 'Body Mention' ) ) );
$editor_bm_mails = array_values( array_filter( $bm_mails, static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) && false !== strpos( (string) ( $m['subject'] ?? '' ), 'Body Mention Private Host' ) ) );
mcp_assert( 1 === count( $reader_bm_mails ) && false !== strpos( (string) $reader_bm_mails[0]['subject'], 'Body Mention Public Host' ), '#66 reader receives exactly one email for public body mention and none for private page or re-save.' );
mcp_assert( 1 === count( $editor_bm_mails ) && false !== strpos( (string) $editor_bm_mails[0]['message'], 'Open the workspace to view this update.' ), '#66 editor receives exactly one redacted email for private body mention.' );

mcp_feature( 66 );

// =========================================================================
// #67 — Notify people about mentions and replies (dedup, no self, private note checks)
// =========================================================================
delete_user_option( 1, 'wp_mem_inbox' );
delete_user_option( 2, 'wp_mem_inbox' );
delete_user_option( 3, 'wp_mem_inbox' );

wp_set_current_user( 1 );
$checklist_page = $create_page( 'Launch Checklist', 'Pre-launch tasks.', array( 'post_author' => 2 ) );
$critique_page  = $create_page( 'Design Critique', 'Typography and spacing notes.', array( 'post_author' => 1 ) );

$mail_before_67 = count( $read_mail() );

// Admin mentions editor (ID 2), who is ALSO the page author -> deduplicated into 1 mention notification, zero self-notifications.
$checklist_mention = mcp_call(
	'add-comment',
	array(
		'pageId'   => $checklist_page,
		'content'  => 'Please review @editor before release.',
		'mentions' => array( array( 'type' => 'person', 'id' => 2 ) ),
	)
);
$checklist_cid = (int) ( $checklist_mention['commentId'] ?? 0 );

$admin_inbox = mcp_call( 'get-inbox' );
mcp_assert( 0 === (int) ( $admin_inbox['unread'] ?? -1 ), '#67 sender receives no self-notification.' );

wp_set_current_user( 2 );
$editor_inbox_67 = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $editor_inbox_67['items'] ?? array() ), '#67 author+mention is deduplicated into exactly 1 inbox entry.' );
mcp_assert( false !== strpos( (string) ( $editor_inbox_67['items'][0]['message'] ?? '' ), 'mentioned you' ), '#67 deduplicated notification prefers mention over reply.' );
mcp_assert( 'comment' === ( $editor_inbox_67['items'][0]['scope'] ?? '' ), '#67 comment mention inbox item exposes scope=comment.' );
mcp_assert( (string) $checklist_cid === (string) ( $editor_inbox_67['items'][0]['threadId'] ?? '' ), '#67 comment mention inbox item exposes matching threadId.' );

// Reader starts a thread on Design Critique, admin replies without @mention -> reader notified as participant.
wp_set_current_user( 3 );
$reader_thread = mcp_call(
	'add-comment',
	array(
		'pageId'  => $critique_page,
		'content' => 'Can we adjust the header spacing?',
	)
);
$critique_cid = (int) ( $reader_thread['commentId'] ?? 0 );

wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $critique_page,
		'parentId' => $critique_cid,
		'content'  => 'Good catch, updated spacing.',
	)
);

// Admin creates a private editorial note mentioning BOTH editor (authorized) and reader (unauthorized).
$critique_note = mcp_call(
	'add-note',
	array(
		'pageId'   => $critique_page,
		'content'  => 'Confidential bonus 987654 for @editor and cc @reader',
		'mentions' => array(
			array( 'type' => 'person', 'id' => 2 ),
			array( 'type' => 'person', 'id' => 3 ),
		),
	)
);
$critique_note_id = (string) ( $critique_note['noteId'] ?? '' );

wp_set_current_user( 3 );
$reader_inbox_67 = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $reader_inbox_67['items'] ?? array() ), '#67 reader receives only the public reply, never the private note.' );
mcp_assert( false !== strpos( (string) ( $reader_inbox_67['items'][0]['message'] ?? '' ), 'Good catch, updated spacing.' ), '#67 reader receives thread reply notification.' );
mcp_assert( 'comment' === ( $reader_inbox_67['items'][0]['scope'] ?? '' ), '#67 reply notification exposes scope=comment.' );
mcp_assert( (string) $critique_cid === (string) ( $reader_inbox_67['items'][0]['threadId'] ?? '' ), '#67 reply notification points to parent threadId.' );
mcp_assert( false === strpos( wp_json_encode( $reader_inbox_67 ), 'Confidential bonus 987654' ), '#67 private note never leaks into non-editor inbox.' );

wp_set_current_user( 2 );
$editor_inbox_after_note = mcp_call( 'get-inbox' );
mcp_assert( 2 === count( $editor_inbox_after_note['items'] ?? array() ), '#67 authorized editor receives private note inbox notification.' );
mcp_assert( false !== strpos( (string) ( $editor_inbox_after_note['items'][0]['message'] ?? '' ), 'private discussion' ), '#67 private note inbox preview is redacted.' );
mcp_assert( 'note' === ( $editor_inbox_after_note['items'][0]['scope'] ?? '' ), '#67 private note inbox item exposes scope=note for authorized editor.' );
mcp_assert( $critique_note_id === (string) ( $editor_inbox_after_note['items'][0]['threadId'] ?? '' ), '#67 private note inbox item exposes matching note threadId.' );
mcp_assert( false === strpos( wp_json_encode( $editor_inbox_after_note ), 'Confidential bonus 987654' ), '#67 private note secret text redacted in inbox.' );

// Downgrading a guest editor's edit grant to view hides their private-note inbox item immediately (both REST and MCP).
$downgrade_page  = $create_page( 'Downgrade Note Page', 'Shared draft.', array( 'post_status' => 'private' ) );
$downgrade_grant = $grant_page_access( $downgrade_page, 3, 'edit' );
wp_set_current_user( 1 );
$downgrade_note = mcp_call(
	'add-note',
	array(
		'pageId'   => $downgrade_page,
		'content'  => 'Private editor-only checklist for @reader',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);
$downgrade_note_id = (string) ( $downgrade_note['noteId'] ?? '' );
wp_set_current_user( 3 );
$guest_note_inbox_before = mcp_call( 'get-inbox' );
$guest_note_item         = null;
foreach ( $guest_note_inbox_before['items'] as $it ) {
	if ( (int) $it['pageId'] === $downgrade_page ) {
		$guest_note_item = $it;
	}
}
$guest_note_item_id = (string) ( $guest_note_item['id'] ?? '' );
mcp_assert( '' !== $guest_note_item_id, '#67 guest editor receives private-note inbox notification while holding edit grant.' );
mcp_assert( 'note' === ( $guest_note_item['scope'] ?? '' ) && $downgrade_note_id === ( $guest_note_item['threadId'] ?? '' ), '#67 guest editor receives note scope/threadId while holding edit grant.' );

// Downgrade from edit to view -> private note inbox item disappears from BOTH REST /inbox and MCP get-inbox and cannot be marked read.
$grant_page_access( $downgrade_page, 3, 'view' );
wp_set_current_user( 3 );
$guest_note_inbox_after = mcp_call( 'get-inbox' );
mcp_assert( ! in_array( $downgrade_page, $guest_note_inbox_after['visiblePageIds'] ?? array(), true ), '#67/#68 downgraded guest no longer sees private-note inbox item.' );
mcp_denied( 'mark-inbox-read', array( 'id' => $guest_note_item_id, 'read' => true ), 404 );

$rest_inbox_after = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/inbox' ) )->get_data();
mcp_assert( ! in_array( $downgrade_page, $rest_inbox_after['visiblePageIds'] ?? array(), true ), '#67 REST /inbox also excludes private-note item after edit downgrade.' );
$rest_mark_req = new WP_REST_Request( 'POST', '/wp-mem/v1/inbox/read' );
$rest_mark_req->set_header( 'Content-Type', 'application/json' );
$rest_mark_req->set_body( wp_json_encode( array( 'id' => $guest_note_item_id, 'read' => true ) ) );
$rest_mark_res = rest_do_request( $rest_mark_req );
mcp_assert( 404 === $rest_mark_res->get_status(), '#67 REST /inbox/read returns 404 for disallowed private-note item after downgrade.' );

// Deleted comment target and legacy entry without metadata omit scope/threadId safely without crashing.
wp_set_current_user( 1 );
$deleted_target_page = $create_page( 'Deleted Target Page', 'Body for deleted target test.' );
$del_comment_res     = mcp_call(
	'add-comment',
	array(
		'pageId'   => $deleted_target_page,
		'content'  => 'Temporary comment for @editor',
		'mentions' => array( array( 'type' => 'person', 'id' => 2 ) ),
	)
);
$del_cid = (int) ( $del_comment_res['commentId'] ?? 0 );
wp_delete_comment( $del_cid, true );

// Append a legacy inbox entry without scope/threadId for editor on Launch Checklist.
$editor_raw_inbox   = get_user_option( 'wp_mem_inbox', 2 );
$editor_raw_inbox   = is_array( $editor_raw_inbox ) ? $editor_raw_inbox : array();
$editor_raw_inbox[] = array(
	'id'      => 'legacy_67_entry',
	'pageId'  => $checklist_page,
	'title'   => 'Launch Checklist',
	'message' => 'Legacy notification without thread metadata.',
	'read'    => true,
	'created' => gmdate( 'c' ),
);
update_user_option( 2, 'wp_mem_inbox', $editor_raw_inbox );

wp_set_current_user( 2 );
$editor_inbox_edge = mcp_call( 'get-inbox' );
$deleted_item      = null;
$legacy_item       = null;
foreach ( $editor_inbox_edge['items'] as $it ) {
	if ( (int) $it['pageId'] === $deleted_target_page ) {
		$deleted_item = $it;
	}
	if ( 'legacy_67_entry' === ( $it['id'] ?? '' ) ) {
		$legacy_item = $it;
	}
}
mcp_assert( null !== $deleted_item, '#67 deleted comment notification remains safely readable in inbox.' );
mcp_assert( ! isset( $deleted_item['scope'] ) && ! isset( $deleted_item['threadId'] ), '#67 deleted comment omits scope and threadId.' );
mcp_assert( null !== $legacy_item && ! isset( $legacy_item['scope'] ) && ! isset( $legacy_item['threadId'] ), '#67 legacy inbox item without metadata omits scope and threadId.' );

$revoke_page_grant( $downgrade_page, $downgrade_grant );
mcp_feature( 67 );

// =========================================================================
// #68 — One inbox for updates (aggregation, read/unread, revocation, isolation)
// =========================================================================
delete_user_option( 2, 'wp_mem_inbox' );
delete_user_option( 3, 'wp_mem_inbox' );

wp_set_current_user( 1 );
$alpha_page = $create_page( 'Alpha Spec', 'Alpha body.' );
$beta_page  = $create_page( 'Beta Board Strategy', 'Confidential annual plan.', array( 'post_status' => 'private' ) );
$beta_grant = $grant_page_access( $beta_page, 3, 'comment' );

mcp_call(
	'add-comment',
	array(
		'pageId'   => $alpha_page,
		'content'  => 'First update for @reader',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);
mcp_call(
	'add-comment',
	array(
		'pageId'   => $beta_page,
		'content'  => 'Second private update for @reader',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);

wp_set_current_user( 3 );
$inbox_two = mcp_call( 'get-inbox' );
mcp_assert( 2 === count( $inbox_two['items'] ?? array() ), '#68 inbox aggregates updates from both pages.' );
mcp_assert( 2 === (int) ( $inbox_two['unread'] ?? 0 ), '#68 unread count is 2.' );
mcp_assert( $beta_page === (int) ( $inbox_two['items'][0]['pageId'] ?? 0 ), '#68 newest notification appears first.' );
mcp_assert( $alpha_page === (int) ( $inbox_two['items'][1]['pageId'] ?? 0 ), '#68 older notification appears second.' );
$beta_notif_id  = (string) $inbox_two['items'][0]['id'];
$alpha_notif_id = (string) $inbox_two['items'][1]['id'];

// Mark one item read and verify unreadOnly filter & persistence.
$marked_one = mcp_call( 'mark-inbox-read', array( 'id' => $beta_notif_id, 'read' => true ) );
mcp_assert( 1 === (int) ( $marked_one['unread'] ?? -1 ), '#68 marking one item read decrements unread count.' );
$unread_only = mcp_call( 'get-inbox', array( 'unreadOnly' => true ) );
mcp_assert( 1 === count( $unread_only['items'] ?? array() ) && $alpha_notif_id === (string) ( $unread_only['items'][0]['id'] ?? '' ), '#68 unreadOnly returns only unread items.' );

// Account isolation: editor does not see reader's notifications and cannot mark them read.
wp_set_current_user( 2 );
$editor_isolated = mcp_call( 'get-inbox' );
mcp_assert( 0 === count( $editor_isolated['items'] ?? array() ), '#68 inbox is isolated per user account.' );
mcp_denied( 'mark-inbox-read', array( 'id' => $alpha_notif_id, 'read' => true ), 404 );

// Reader toggles Beta item back to unread, then loses access to Beta page -> notification disappears immediately.
wp_set_current_user( 3 );
$marked_unread = mcp_call( 'mark-inbox-read', array( 'id' => $beta_notif_id, 'read' => false ) );
mcp_assert( 2 === (int) ( $marked_unread['unread'] ?? 0 ), '#68 item can be marked unread again.' );

$revoke_page_grant( $beta_page, $beta_grant );
wp_set_current_user( 3 );
$after_revoke = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $after_revoke['items'] ?? array() ), '#68 revoked page notification immediately removed from inbox.' );
mcp_assert( 1 === (int) ( $after_revoke['unread'] ?? 0 ), '#68 unread count reflects only accessible notifications.' );
mcp_assert( ! in_array( $beta_page, $after_revoke['visiblePageIds'] ?? array(), true ), '#68 visiblePageIds excludes revoked page.' );
mcp_assert( false === strpos( wp_json_encode( $after_revoke ), 'Beta Board Strategy' ), '#68 revoked page title never appears in inbox.' );

// Mark all read and validate empty-input rejection.
$marked_all = mcp_call( 'mark-inbox-read', array( 'all' => true ) );
mcp_assert( 0 === (int) ( $marked_all['unread'] ?? -1 ), '#68 mark-inbox-read all clears unread count.' );
mcp_denied( 'mark-inbox-read', array(), 400 );

// #68 (#397) — Empty inbox exposes permission-checked unresolved follow-ups while hiding
// completed tasks, resolved notes, unrelated drafts, and inaccessible private items.
wp_set_current_user( 1 );
$followup_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Support Follow-ups 397',
		'visibility' => 'workspace',
	)
);
$followup_db_id = (int) ( $followup_db['database']['id'] ?? 0 );
mcp_assert( $followup_db_id > 0, '#68 (#397) follow-up database fixture created.' );

$open_task = mcp_call(
	'create-record',
	array(
		'databaseId' => $followup_db_id,
		'title'      => 'Reply to participant refund request',
		'visibility' => 'workspace',
		'fields'     => array(
			'status'   => 'In progress',
			'due_date' => '2026-01-15',
			'owner'    => 2,
		),
	)
);
$open_task_id = (int) ( $open_task['record']['id'] ?? 0 );

$done_task = mcp_call(
	'create-record',
	array(
		'databaseId' => $followup_db_id,
		'title'      => 'Completed archive item 397',
		'visibility' => 'workspace',
		'fields'     => array(
			'status' => 'Done',
			'owner'  => 2,
		),
	)
);
$done_task_id = (int) ( $done_task['record']['id'] ?? 0 );

$private_task_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $followup_db_id,
		'title'      => 'Private editor-only task 397',
		'visibility' => 'private',
		'fields'     => array(
			'status' => 'To do',
		),
	)
);
$private_task_id = (int) ( $private_task_rec['record']['id'] ?? 0 );

$open_note_page = $create_page( 'Escalation Checklist 397', 'Follow up with partner.' );
$open_note_res  = mcp_call(
	'add-note',
	array(
		'pageId'  => $open_note_page,
		'content' => 'Confirm updated schedule before Friday.',
	)
);
$open_note_id = (string) ( $open_note_res['noteId'] ?? '' );

$unrelated_draft = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Unrelated Scratch Draft 397',
		'post_content' => '<!-- wp:paragraph --><p>Rough scratch notes.</p><!-- /wp:paragraph -->',
		'post_author'  => 2,
	),
	true
);
mcp_assert( is_int( $unrelated_draft ) && $unrelated_draft > 0, '#68 (#397) unrelated draft fixture created.' );

// Editor opens an empty inbox and receives unresolved follow-ups (overdue assigned task first + open note),
// excluding completed task and unrelated ordinary draft.
delete_user_option( 2, 'wp_mem_inbox' );
wp_set_current_user( 2 );
$editor_empty_inbox = mcp_call( 'get-inbox' );
mcp_assert( 0 === count( $editor_empty_inbox['items'] ?? array() ), '#68 (#397) editor inbox has zero notifications.' );
$badge_request = new WP_REST_Request( 'GET', '/wp-mem/v1/inbox' );
$badge_request->set_param( 'summary', 1 );
$document_queries = 0;
$count_queries = static function ( $query ) use ( &$document_queries ) {
	if ( WP_MEM_DOCUMENT_TYPES === $query->get( 'post_type' ) ) {
		++$document_queries;
	}
};
add_action( 'pre_get_posts', $count_queries );
$badge = rest_do_request( $badge_request );
remove_action( 'pre_get_posts', $count_queries );
mcp_assert( 0 === $document_queries, '#68 (#397) the sidebar badge skips the workspace scan for open follow-ups.' );
mcp_assert( array( 'unread' => 0 ) === $badge->get_data(), '#68 (#397) the sidebar only requests the unread total.' );
$editor_follow_ups   = $editor_empty_inbox['followUps'] ?? array();
$editor_followup_ids = array_column( $editor_follow_ups, 'pageId' );
mcp_assert( (int) ( $editor_empty_inbox['followUpCount'] ?? 0 ) >= 2, '#68 (#397) empty inbox reports outstanding followUpCount.' );
mcp_assert( $open_task_id === (int) ( $editor_follow_ups[0]['pageId'] ?? 0 ), '#68 (#397) overdue assigned task ranks first in followUps.' );
mcp_assert( true === ( $editor_follow_ups[0]['overdue'] ?? false ) && true === ( $editor_follow_ups[0]['assignedToMe'] ?? false ), '#68 (#397) overdue and assignedToMe flags set accurately.' );
mcp_assert( in_array( $open_note_page, $editor_followup_ids, true ), '#68 (#397) editor sees open editorial note follow-up.' );
mcp_assert( ! in_array( $done_task_id, $editor_followup_ids, true ), '#68 (#397) completed Done task excluded from followUps.' );
mcp_assert( ! in_array( $unrelated_draft, $editor_followup_ids, true ), '#68 (#397) unrelated ordinary draft excluded from followUps.' );

$note_followup = null;
foreach ( $editor_follow_ups as $fu ) {
	if ( 'note' === ( $fu['kind'] ?? '' ) && (int) ( $fu['pageId'] ?? 0 ) === $open_note_page ) {
		$note_followup = $fu;
		break;
	}
}
mcp_assert( null !== $note_followup && 'note' === ( $note_followup['scope'] ?? '' ) && $open_note_id === ( $note_followup['threadId'] ?? '' ), '#68 (#397) open note follow-up provides Discuss target scope and threadId.' );

// Subscriber (reader) opens an empty inbox: sees shared workspace task, NEVER private task or editor-only private notes.
delete_user_option( 3, 'wp_mem_inbox' );
wp_set_current_user( 3 );
$reader_empty_inbox   = mcp_call( 'get-inbox' );
$reader_follow_ups    = $reader_empty_inbox['followUps'] ?? array();
$reader_followup_ids  = array_column( $reader_follow_ups, 'pageId' );
$reader_followup_json = wp_json_encode( $reader_follow_ups );
mcp_assert( in_array( $open_task_id, $reader_followup_ids, true ), '#68 (#397) reader sees readable workspace follow-up task.' );
mcp_assert( ! in_array( $private_task_id, $reader_followup_ids, true ), '#68 (#397) reader never sees private database record in followUps.' );
mcp_assert( ! in_array( 'note', array_column( $reader_follow_ups, 'kind' ), true ), '#68 (#397) non-editor never sees private editorial notes in followUps.' );
mcp_assert( false === strpos( $reader_followup_json, 'Private editor-only task 397' ), '#68 (#397) private record title never leaks in reader followUps.' );

// #68 (#421) — Standalone tasks via quick-capture, paginated get-inbox traversal over 13+ Notes,
// REST/MCP parity, invalid pagination rejection, and mid-pagination revocation.
wp_set_current_user( 1 );
$standalone_unassigned = mcp_call(
	'quick-capture',
	array(
		'kind'    => 'task',
		'title'   => 'Collect invoices 421',
		'dueDate' => '2025-01-01',
	)
);
$standalone_unassigned_id = (int) ( $standalone_unassigned['id'] ?? 0 );
mcp_assert( $standalone_unassigned_id > 0 && 0 === (int) ( $standalone_unassigned['databaseId'] ?? -1 ), '#68 (#421) quick-capture created unassigned overdue standalone task without database.' );

$standalone_assigned = mcp_call(
	'quick-capture',
	array(
		'kind'    => 'task',
		'title'   => 'Confirm speaker badges 421',
		'dueDate' => '2025-01-02',
		'ownerId' => 2,
	)
);
$standalone_assigned_id = (int) ( $standalone_assigned['id'] ?? 0 );
mcp_assert( $standalone_assigned_id > 0 && 2 === (int) ( $standalone_assigned['ownerId'] ?? 0 ), '#68 (#421) quick-capture created assigned overdue standalone task.' );

$standalone_done = mcp_call(
	'quick-capture',
	array(
		'kind'    => 'task',
		'title'   => 'Completed standalone task 421',
		'dueDate' => '2025-01-01',
		'ownerId' => 2,
	)
);
$standalone_done_id = (int) ( $standalone_done['id'] ?? 0 );
update_post_meta(
	$standalone_done_id,
	'_wp_mem_fields',
	array(
		'status'   => 'Done',
		'due_date' => '2025-01-01',
		'owner'    => 2,
	)
);

// Allowed user (editor) sees assigned overdue standalone task ranked ahead of unassigned overdue standalone task,
// with databaseId 0, while completed standalone task stays hidden.
wp_set_current_user( 2 );
$editor_standalone_inbox = mcp_call( 'get-inbox' );
$editor_standalone_items = $editor_standalone_inbox['followUps'] ?? array();
$assigned_idx            = -1;
$unassigned_idx          = -1;
$done_found              = false;
foreach ( $editor_standalone_items as $idx => $entry ) {
	$pid = (int) ( $entry['pageId'] ?? 0 );
	if ( $pid === $standalone_assigned_id ) {
		$assigned_idx = $idx;
		mcp_assert(
			'task' === ( $entry['kind'] ?? '' )
				&& true === ( $entry['overdue'] ?? false )
				&& true === ( $entry['assignedToMe'] ?? false )
				&& 0 === (int) ( $entry['databaseId'] ?? -1 )
				&& '' === (string) ( $entry['databaseName'] ?? 'x' ),
			'#68 (#421) assigned overdue standalone task reports accurate flags and zero databaseId.'
		);
	} elseif ( $pid === $standalone_unassigned_id ) {
		$unassigned_idx = $idx;
		mcp_assert(
			'task' === ( $entry['kind'] ?? '' )
				&& true === ( $entry['overdue'] ?? false )
				&& false === ( $entry['assignedToMe'] ?? true )
				&& 0 === (int) ( $entry['databaseId'] ?? -1 ),
			'#68 (#421) unassigned overdue standalone task reports overdue=true and assignedToMe=false.'
		);
	} elseif ( $pid === $standalone_done_id ) {
		$done_found = true;
	}
}
mcp_assert( $assigned_idx >= 0 && $unassigned_idx >= 0 && $assigned_idx < $unassigned_idx, '#68 (#421) assigned overdue standalone task ranks ahead of unassigned overdue standalone task.' );
mcp_assert( ! $done_found, '#68 (#421) completed standalone task stays hidden from get-inbox.' );

// Restricted user (reader) cannot see draft standalone tasks or learn their titles until granted access.
wp_set_current_user( 3 );
$reader_before_421       = mcp_call( 'get-inbox' );
$reader_before_421_count = (int) ( $reader_before_421['followUpCount'] ?? -1 );
$reader_before_421_json  = wp_json_encode( $reader_before_421 );
mcp_assert( false === strpos( $reader_before_421_json, 'Collect invoices 421' ), '#68 (#421) draft standalone task title never leaks to restricted reader.' );
mcp_assert( false === strpos( $reader_before_421_json, 'Confirm speaker badges 421' ), '#68 (#421) assigned draft standalone task title never leaks to restricted reader.' );

// Granting reader access to the unassigned standalone task surfaces it in get-inbox; revoking removes it immediately.
wp_set_current_user( 1 );
$standalone_grant = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $standalone_unassigned_id,
		'userId' => 3,
		'level'  => 'view',
	)
);
$standalone_grant_id = (string) ( $standalone_grant['grants'][0]['id'] ?? '' );
wp_set_current_user( 3 );
$reader_with_task = mcp_call( 'get-inbox' );
mcp_assert( ( $reader_before_421_count + 1 ) === (int) ( $reader_with_task['followUpCount'] ?? -1 ), '#68 (#421) granting read access adds standalone task to reader followUpCount.' );
mcp_assert( in_array( $standalone_unassigned_id, array_column( $reader_with_task['followUps'] ?? array(), 'pageId' ), true ), '#68 (#421) reader sees granted standalone task in get-inbox.' );

wp_set_current_user( 1 );
mcp_call(
	'revoke-page-grant',
	array(
		'pageId'  => $standalone_unassigned_id,
		'grantId' => $standalone_grant_id,
	)
);
wp_set_current_user( 3 );
$reader_after_task_revoke = mcp_call( 'get-inbox' );
mcp_assert( $reader_before_421_count === (int) ( $reader_after_task_revoke['followUpCount'] ?? -1 ), '#68 (#421) revoking standalone task grant drops reader followUpCount.' );
mcp_assert( false === strpos( wp_json_encode( $reader_after_task_revoke ), 'Collect invoices 421' ), '#68 (#421) revoked standalone task title stays hidden.' );

// Create 13 private pages with open Notes and grant reader edit access to traverse all pages and test revocation between pages.
wp_set_current_user( 1 );
$note_pages_421 = array();
$note_grants_421 = array();
for ( $i = 1; $i <= 13; $i++ ) {
	$p = $create_page(
		'Handoff Note 421 #' . sprintf( '%02d', $i ),
		'Private handoff checklist ' . $i,
		array( 'post_status' => 'private' )
	);
	$added = mcp_call(
		'add-note',
		array(
			'pageId'  => $p,
			'content' => 'Review handoff #' . $i,
		)
	);
	mcp_assert( '' !== (string) ( $added['noteId'] ?? '' ), '#68 (#421) seeded open note on page ' . $i );
	$grant = mcp_call(
		'grant-page-access',
		array(
			'pageId' => $p,
			'userId' => 3,
			'level'  => 'edit',
		)
	);
	$note_pages_421[ $i ]  = $p;
	$note_grants_421[ $i ] = (string) ( $grant['grants'][0]['id'] ?? '' );
}

// Validate input bounds on get-inbox pagination.
wp_set_current_user( 3 );
mcp_denied( 'get-inbox', array( 'followUpPage' => 0 ), 400 );
mcp_denied( 'get-inbox', array( 'followUpPerPage' => 26 ), 400 );

// Traverse every follow-up page via get-inbox and confirm exact parity with direct REST /wp-mem/v1/inbox.
$expected_reader_total = $reader_before_421_count + 13;
$seen_followup_ids     = array();
$seen_note_pages       = array();
$current_page          = 1;
do {
	$mcp_page = mcp_call(
		'get-inbox',
		array(
			'followUpPage'    => $current_page,
			'followUpPerPage' => 12,
		)
	);
	$rest_req = new WP_REST_Request( 'GET', '/wp-mem/v1/inbox' );
	$rest_req->set_param( 'followUpPage', $current_page );
	$rest_req->set_param( 'followUpPerPage', 12 );
	$rest_res  = rest_do_request( $rest_req );
	$rest_data = $rest_res->get_data();

	mcp_assert( 200 === $rest_res->get_status(), '#68 (#421) direct REST /inbox page ' . $current_page . ' returns 200.' );
	mcp_assert( $expected_reader_total === (int) ( $mcp_page['followUpCount'] ?? -1 ), '#68 (#421) get-inbox followUpCount matches accessible total on page ' . $current_page );
	mcp_assert(
		( $mcp_page['followUpPagination'] ?? null ) === ( $rest_data['followUpPagination'] ?? null ),
		'#68 (#421) get-inbox and REST /inbox return identical followUpPagination on page ' . $current_page
	);
	mcp_assert(
		array_column( $mcp_page['followUps'] ?? array(), 'id' ) === array_column( $rest_data['followUps'] ?? array(), 'id' ),
		'#68 (#421) get-inbox and REST /inbox return identical follow-up order on page ' . $current_page
	);

	foreach ( $mcp_page['followUps'] ?? array() as $entry ) {
		$fid = (string) ( $entry['id'] ?? '' );
		mcp_assert( ! isset( $seen_followup_ids[ $fid ] ), '#68 (#421) no duplicate follow-up across pages: ' . $fid );
		$seen_followup_ids[ $fid ] = true;
		if ( 'note' === ( $entry['kind'] ?? '' ) ) {
			$seen_note_pages[ (int) ( $entry['pageId'] ?? 0 ) ] = true;
		}
	}
	$has_more = ! empty( $mcp_page['followUpPagination']['hasMore'] );
	++$current_page;
} while ( $has_more && $current_page <= 5 );

mcp_assert( $expected_reader_total === count( $seen_followup_ids ), '#68 (#421) paginating get-inbox reaches every accessible follow-up without omissions.' );
foreach ( $note_pages_421 as $i => $pid ) {
	mcp_assert( isset( $seen_note_pages[ $pid ] ), '#68 (#421) all 13 open Notes reachable via get-inbox pagination (missing #' . $i . ').' );
}

// Revoke 2 private pages (one on page 1, one on page 2) and downgrade 1 from edit to view between page 1 and page 2.
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', array( 'pageId' => $note_pages_421[13], 'grantId' => $note_grants_421[13] ) );
mcp_call( 'revoke-page-grant', array( 'pageId' => $note_pages_421[1], 'grantId' => $note_grants_421[1] ) );
mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $note_pages_421[2],
		'grantId' => $note_grants_421[2],
		'level'   => 'view',
	)
);

wp_set_current_user( 3 );
$after_mid_revoke       = mcp_call( 'get-inbox', array( 'followUpPage' => 2, 'followUpPerPage' => 12 ) );
$expected_after_revoke  = $reader_before_421_count + 10;
$after_mid_revoke_json  = wp_json_encode( $after_mid_revoke );
mcp_assert( $expected_after_revoke === (int) ( $after_mid_revoke['followUpCount'] ?? -1 ), '#68 (#421) revocation and edit-downgrade between pages refresh followUpCount immediately.' );
mcp_assert( 1 === (int) ( $after_mid_revoke['followUpPagination']['page'] ?? 0 ) && false === ( $after_mid_revoke['followUpPagination']['hasMore'] ?? true ), '#68 (#421) out-of-range page clamps back to page 1 when accessible set shrinks to <= 12.' );
mcp_assert( false === strpos( $after_mid_revoke_json, 'Handoff Note 421 #13' ), '#68 (#421) revoked page #13 private title stays hidden.' );
mcp_assert( false === strpos( $after_mid_revoke_json, 'Handoff Note 421 #01' ), '#68 (#421) revoked page #01 private title stays hidden.' );
mcp_assert( false === strpos( $after_mid_revoke_json, 'Handoff Note 421 #02' ), '#68 (#421) downgraded view-only page #02 open editorial note stays hidden.' );

// Verify unauthenticated caller is denied get-inbox.
wp_set_current_user( 0 );
mcp_denied( 'get-inbox', array(), 401 );
wp_set_current_user( 1 );

mcp_feature( 68 );

// =========================================================================
// #69 — Deliver important alerts by email (local interception verification)
// =========================================================================
$mails_67_plus = array_slice( $read_mail(), $mail_before_67 );

$mention_email_editor = null;
$reply_email_reader   = null;
$note_email_editor    = null;
$note_email_reader    = null;
$self_email_admin     = null;

foreach ( $mails_67_plus as $mail ) {
	$to      = (string) ( $mail['to'] ?? '' );
	$subject = (string) ( $mail['subject'] ?? '' );
	$message = (string) ( $mail['message'] ?? '' );

	if ( 'editor@example.test' === $to && false !== strpos( $subject, 'Launch Checklist' ) && false !== strpos( $subject, 'mentioned you' ) ) {
		$mention_email_editor = $mail;
	}
	if ( 'reader@example.test' === $to && false !== strpos( $subject, 'Design Critique' ) && false !== strpos( $subject, 'New reply' ) ) {
		$reply_email_reader = $mail;
	}
	if ( 'editor@example.test' === $to && false !== strpos( $subject, 'Design Critique' ) && false !== strpos( $subject, 'mentioned you' ) ) {
		$note_email_editor = $mail;
	}
	if ( 'reader@example.test' === $to && false !== strpos( $subject, 'Design Critique' ) && false !== strpos( $subject, 'mentioned you' ) ) {
		$note_email_reader = $mail;
	}
	if ( 'admin@example.test' === $to && false !== strpos( $subject, 'Launch Checklist' ) ) {
		$self_email_admin = $mail;
	}
}

mcp_assert( null !== $mention_email_editor, '#69 mention email delivered locally to editor.' );
mcp_assert( false !== strpos( (string) $mention_email_editor['message'], '#/read/' . $checklist_page ), '#69 mention email includes workspace page link.' );
mcp_assert( false !== strpos( (string) $mention_email_editor['message'], 'Please review @editor before release.' ), '#69 public mention email includes safe preview.' );
mcp_assert( null === $self_email_admin, '#69 sender never receives self-email.' );

mcp_assert( null !== $reply_email_reader, '#69 reply email delivered locally to thread participant reader.' );
mcp_assert( false !== strpos( (string) $reply_email_reader['message'], '#/read/' . $critique_page ), '#69 reply email includes workspace page link.' );
mcp_assert( false !== strpos( (string) $reply_email_reader['message'], 'Good catch, updated spacing.' ), '#69 public reply email includes reply text.' );

mcp_assert( null !== $note_email_editor, '#69 private note email delivered locally to authorized editor.' );
mcp_assert( false !== strpos( (string) $note_email_editor['message'], 'Open the workspace to view this update.' ), '#69 private note email redacts note body.' );
mcp_assert( false === strpos( (string) $note_email_editor['message'], 'Confidential bonus 987654' ), '#69 private note secret text never leaked in email.' );
mcp_assert( false !== strpos( (string) $note_email_editor['message'], '#/read/' . $critique_page ), '#69 private note email includes workspace link.' );
mcp_assert( null === $note_email_reader, '#69 unauthorized non-editor receives NO email for private note.' );

// Reject any recipient override attempt on discussion mutations.
wp_set_current_user( 1 );
mcp_denied( 'add-comment', array( 'pageId' => $alpha_page, 'content' => 'No override', 'recipients' => array( 'victim@example.test' ) ), 400 );
mcp_denied( 'add-note', array( 'pageId' => $alpha_page, 'content' => 'No override', 'to' => 'victim@example.test' ), 400 );

// #69 — Private editorial reply with different page author, authorized thread links,
// core WordPress Discussion switches, workspace email switches, and core WP 7.2 note redaction.
wp_set_current_user( 1 );
$priv_editorial = $create_page( 'Private Editorial 69', 'Confidential editorial draft.', array( 'post_status' => 'private', 'post_author' => 1 ) );

// Second editor (different from page author admin) starts a private note thread; admin replies without re-mentioning editor.
wp_set_current_user( 2 );
$mail_before_69_priv = count( $read_mail() );
$priv_thread         = mcp_call(
	'add-note',
	array(
		'pageId'  => $priv_editorial,
		'content' => 'PrivateStarterSecret69 on admin page.',
	)
);
$priv_note_id  = (string) ( $priv_thread['noteId'] ?? '' );
$starter_mails = array_slice( $read_mail(), $mail_before_69_priv );
$admin_note_mail = null;
foreach ( $starter_mails as $m ) {
	if ( 'admin@example.test' === ( $m['to'] ?? '' ) ) {
		$admin_note_mail = $m;
	}
}
mcp_assert( null !== $admin_note_mail && false !== strpos( (string) $admin_note_mail['subject'], 'New note' ), '#69 page author receives New note email for unmentioned editorial note.' );
mcp_assert( false === strpos( (string) $admin_note_mail['message'], 'PrivateStarterSecret69' ), '#69 page author private note email redacts note content.' );
mcp_assert( false !== strpos( (string) $admin_note_mail['message'], 'wp_mem_scope=note&wp_mem_thread=' . $priv_note_id ), '#69 private note email links directly to authorized note thread.' );

wp_set_current_user( 1 );
$mail_before_69_reply = count( $read_mail() );
$priv_reply           = mcp_call(
	'reply-note',
	array(
		'pageId'  => $priv_editorial,
		'noteId'  => $priv_note_id,
		'content' => 'PrivateReplySecret69 without mentioning starter.',
	)
);
$priv_reply_id = (string) ( $priv_reply['replyId'] ?? '' );
$reply_mails_69 = array_values(
	array_filter( array_slice( $read_mail(), $mail_before_69_reply ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $reply_mails_69 ), '#69 thread starter (editor) receives exactly 1 reply email without re-mention.' );
mcp_assert( false !== strpos( (string) $reply_mails_69[0]['subject'], 'New reply' ), '#69 reply email subject identifies reply.' );
mcp_assert( false === strpos( (string) $reply_mails_69[0]['message'], 'PrivateReplySecret69' ), '#69 reply email on private note redacts reply content.' );
mcp_assert( false !== strpos( (string) $reply_mails_69[0]['message'], 'wp_mem_scope=note&wp_mem_thread=' . $priv_note_id . '&wp_mem_message=' . $priv_reply_id ), '#69 reply email links directly to authorized note reply.' );

// Core WordPress 7.2 Block Editor Note via /wp/v2/comments: redacted, no duplicate on author+mention, notifies starter on reply.
wp_set_current_user( 2 );
$mail_before_core_note = count( $read_mail() );
$core_note_req         = new WP_REST_Request( 'POST', '/wp/v2/comments' );
$core_note_req->set_header( 'Content-Type', 'application/json' );
$core_note_req->set_body(
	wp_json_encode(
		array(
			'post'    => $priv_editorial,
			'type'    => 'note',
			'status'  => 'hold',
			'content' => 'CoreNoteConfidential69 <span class="wp-note-mention user-1">@admin</span>',
		)
	)
);
$core_note_res = rest_do_request( $core_note_req );
mcp_assert( 201 === $core_note_res->get_status(), '#69 core WP 7.2 note created via /wp/v2/comments.' );
$core_note_id    = (int) ( $core_note_res->get_data()['id'] ?? 0 );
$core_note_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_before_core_note ), static fn( $m ) => 'admin@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $core_note_mails ), '#69 core note mentioning page author sends exactly 1 email (zero duplicate).' );
mcp_assert( str_contains( $core_note_mails[0]['message'], 'wp_mem_scope=note&wp_mem_thread=note_core_' . $core_note_id . '#/read/' . $priv_editorial ), '#69 editor-created Note links to its workspace discussion.' );
mcp_assert( false === strpos( (string) $core_note_mails[0]['message'], 'CoreNoteConfidential69' ), '#69 core note email redacts confidential note body.' );

wp_set_current_user( 1 );
$mail_before_core_reply = count( $read_mail() );
$core_reply_req         = new WP_REST_Request( 'POST', '/wp/v2/comments' );
$core_reply_req->set_header( 'Content-Type', 'application/json' );
$core_reply_req->set_body(
	wp_json_encode(
		array(
			'post'    => $priv_editorial,
			'type'    => 'note',
			'status'  => 'hold',
			'parent'  => $core_note_id,
			'content' => 'CoreNoteReplyConfidential69 without mention',
		)
	)
);
$core_reply_res   = rest_do_request( $core_reply_req );
$core_reply_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_before_core_reply ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 201 === $core_reply_res->get_status(), '#69 core WP 7.2 note reply created.' );
mcp_assert( 1 === count( $core_reply_mails ), '#69 core note reply notifies thread starter without re-mention.' );
$core_reply_id = (int) $core_reply_res->get_data()['id'];
mcp_assert( str_contains( $core_reply_mails[0]['message'], 'wp_mem_thread=note_core_' . $core_note_id . '&wp_mem_message=rep_core_' . $core_reply_id ), '#69 editor-created reply links to the same thread and exact reply.' );
mcp_assert( false === strpos( (string) $core_reply_mails[0]['message'], 'CoreNoteReplyConfidential69' ), '#69 core note reply redacts confidential text.' );

// WordPress Discussion switches & independent workspace email switches managed via workspace settings abilities.
wp_set_current_user( 1 );
$settings_off = mcp_call(
	'update-workspace-settings',
	array(
		'commentsNotify' => false,
		'notesNotify'    => false,
	)
);
mcp_assert( false === $settings_off['commentsNotify'] && false === $settings_off['notesNotify'], '#69 core Discussion switches updated via update-workspace-settings.' );
try {
	$mail_before_disc_off = count( $read_mail() );
	mcp_call(
		'add-comment',
		array(
			'pageId'   => $alpha_page,
			'content'  => 'Suppressed comment @editor while comments_notify is off.',
			'mentions' => array( array( 'type' => 'person', 'id' => 2 ) ),
		)
	);
	mcp_call(
		'add-note',
		array(
			'pageId'   => $priv_editorial,
			'content'  => 'Suppressed note @editor while wp_notes_notify is off.',
			'mentions' => array( array( 'type' => 'person', 'id' => 2 ) ),
		)
	);
	mcp_assert( 0 === count( array_slice( $read_mail(), $mail_before_disc_off ) ), '#69 disabling core Discussion switches suppresses workspace comment and note emails.' );
} finally {
	mcp_call(
		'update-workspace-settings',
		array(
			'commentsNotify'         => true,
			'notesNotify'            => true,
			'workspaceEmailsEnabled' => true,
		)
	);
}

$ws_settings_check = mcp_call( 'get-workspace-settings' );
mcp_assert( true === $ws_settings_check['workspaceEmailsEnabled'] && true === $ws_settings_check['commentsNotify'] && true === $ws_settings_check['notesNotify'], '#69 workspace and Discussion email switches restored cleanly.' );

// Non-admin cannot change workspace email settings.
wp_set_current_user( 3 );
mcp_denied( 'update-workspace-settings', array( 'workspaceEmailsEnabled' => false ), 403 );
wp_set_current_user( 1 );

mcp_feature( 69 );
