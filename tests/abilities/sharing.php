<?php
/**
 * Integration tests for wp-mem sharing, invitation, grant, live editing,
 * presence, revision sync, and invite email abilities (#59–62, #69).
 *
 * @package wp-mem
 */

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

// =========================================================================
// #59 — Share a page through a permission-aware link
// =========================================================================

wp_set_current_user( 1 );
$link_page_id    = $make_page( 'Quarterly Forecast', $block( 'Confidential Q4 forecast numbers.' ), 'private' );
$sibling_page_id = $make_page( 'Secret Sibling Page', $block( 'Do not disclose sibling data.' ), 'private' );

// Logged-out user cannot inspect or list sharing state.
wp_set_current_user( 0 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $link_page_id ), 401 );
mcp_denied( 'list-shared-pages', array(), 401 );

// Subscriber without a grant is denied access to a private page.
wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $link_page_id ), 403 );
$shared_before = mcp_call( 'list-shared-pages' );
mcp_assert( empty( $shared_before['pages'] ), 'Reader starts with no shared pages' );

// Admin inspects page sharing and creates a view-only link.
wp_set_current_user( 1 );
$admin_state = mcp_call( 'get-page-sharing', array( 'pageId' => $link_page_id ) );
mcp_assert( true === $admin_state['access']['share'], 'Admin has share permission' );
mcp_assert( empty( $admin_state['links'] ), 'Page starts with no share links' );

$view_link_res = mcp_call(
	'create-share-link',
	array(
		'pageId'        => $link_page_id,
		'level'         => 'view',
		'label'         => 'Stakeholder read-only',
		'expiresInDays' => 7,
	)
);
$view_link_id  = $view_link_res['link']['id'];
$view_token    = $extract_token( $view_link_res['url'], 'wp_mem_share' );
mcp_assert( 'view' === $view_link_res['link']['level'], 'Created link has view level' );
mcp_assert( ! isset( $view_link_res['link']['token_hash'] ), 'Link metadata never exposes token_hash' );
mcp_assert( null !== $view_link_res['link']['expiresAt'], 'Link expiration timestamp is set' );

// Subsequent sharing inspection never reveals the raw link token.
$inspect_after_link = mcp_call( 'get-page-sharing', array( 'pageId' => $link_page_id ) );
mcp_assert( 1 === count( $inspect_after_link['links'] ), 'One active share link listed' );
mcp_assert( false === strpos( wp_json_encode( $inspect_after_link ), $view_token ), 'Inspection response never discloses raw share token' );

// Reader fails to redeem link without pageId or against wrong pageId.
wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $view_token ), 400 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $view_token, 'pageId' => $sibling_page_id ), 403 );

// Reader redeems view link on target page.
$redeem_view = mcp_call(
	'redeem-share-token',
	array(
		'type'   => 'link',
		'token'  => $view_token,
		'pageId' => $link_page_id,
	)
);
mcp_assert( true === $redeem_view['redeemed'], 'View link redeemed' );
mcp_assert( $link_page_id === $redeem_view['pageId'], 'Redemption scoped to target page' );
mcp_assert( 'view' === $redeem_view['level'], 'Redeemed level is view' );
mcp_assert( true === $redeem_view['access']['read'], 'View link grants read' );
mcp_assert( false === $redeem_view['access']['comment'], 'View link denies comment' );
mcp_assert( false === $redeem_view['access']['edit'], 'View link denies edit' );
mcp_assert( false === $redeem_view['access']['share'], 'View link denies share' );

// Reader sees page in list-shared-pages and gets redacted sharing state (no links/invites/grants/presence).
$shared_after_view = mcp_call( 'list-shared-pages' );
mcp_assert( 1 === count( $shared_after_view['pages'] ), 'Reader sees exactly one shared page' );
mcp_assert( $link_page_id === $shared_after_view['pages'][0]['id'], 'Shared list contains target page' );
mcp_assert( 'view' === $shared_after_view['pages'][0]['level'], 'Shared list reports view level' );

$reader_state = mcp_call( 'get-page-sharing', array( 'pageId' => $link_page_id ) );
mcp_assert( empty( $reader_state['links'] ), 'View guest cannot see share links' );
mcp_assert( empty( $reader_state['invites'] ), 'View guest cannot see invitations' );
mcp_assert( empty( $reader_state['grants'] ), 'View guest cannot see grants' );
mcp_assert( empty( $reader_state['presence'] ), 'View guest cannot see presence' );
mcp_denied( 'get-page-sharing', array( 'pageId' => $sibling_page_id ), 403 );
mcp_denied( 'create-share-link', array( 'pageId' => $link_page_id, 'level' => 'view' ), 403 );
mcp_denied( 'get-live-session', array( 'pageId' => $link_page_id ), 403 );
mcp_denied( 'get-page-presence', array( 'pageId' => $link_page_id ), 403 );

// Admin creates an edit link; reader redeems and gains edit (but still NOT share or site role elevation).
wp_set_current_user( 1 );
$edit_link_res = mcp_call(
	'create-share-link',
	array(
		'pageId' => $link_page_id,
		'level'  => 'edit',
		'label'  => 'Contractor edit link',
	)
);
$edit_link_id  = $edit_link_res['link']['id'];
$edit_token    = $extract_token( $edit_link_res['url'], 'wp_mem_share' );

wp_set_current_user( 3 );
$redeem_edit = mcp_call(
	'redeem-share-token',
	array(
		'type'   => 'link',
		'token'  => $edit_token,
		'pageId' => $link_page_id,
	)
);
mcp_assert( true === $redeem_edit['access']['edit'], 'Edit link grants edit on target page' );
mcp_assert( false === $redeem_edit['access']['share'], 'Edit link never escalates to share' );
mcp_assert( in_array( 'subscriber', wp_get_current_user()->roles, true ) && ! current_user_can( 'edit_pages' ), 'Site-wide role remains subscriber' );
$guest_live = mcp_call( 'get-live-session', array( 'pageId' => $link_page_id ) );
mcp_assert( 1 === count( $guest_live['blocks'] ), 'Edit-link guest can access live editing on granted page' );
mcp_denied( 'get-live-session', array( 'pageId' => $sibling_page_id ), 403 );
mcp_denied( 'create-share-link', array( 'pageId' => $link_page_id, 'level' => 'edit' ), 403 );
mcp_denied( 'revoke-share-link', array( 'pageId' => $link_page_id, 'linkId' => $edit_link_id ), 403 );

// Admin revokes both links; reader loses access immediately and cannot reuse revoked tokens.
wp_set_current_user( 1 );
mcp_denied( 'revoke-share-link', array( 'pageId' => $link_page_id, 'linkId' => '../bad' ), 400 );
$revoked_edit = mcp_call( 'revoke-share-link', array( 'pageId' => $link_page_id, 'linkId' => $edit_link_id ) );
mcp_assert( true === $revoked_edit['revoked'], 'Edit link revoked' );
$revoked_view = mcp_call( 'revoke-share-link', array( 'pageId' => $link_page_id, 'linkId' => $view_link_id ) );
mcp_assert( true === $revoked_view['revoked'], 'View link revoked' );
mcp_assert( empty( $revoked_view['links'] ), 'All share links revoked' );
mcp_assert( empty( $revoked_view['grants'] ), 'Link-sourced grants revoked along with links' );

wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $link_page_id ), 403 );
mcp_denied( 'get-live-session', array( 'pageId' => $link_page_id ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $edit_token, 'pageId' => $link_page_id ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $view_token, 'pageId' => $link_page_id ), 403 );
$shared_after_revoke = mcp_call( 'list-shared-pages' );
mcp_assert( empty( $shared_after_revoke['pages'] ), 'Revoked link page removed from list-shared-pages' );

// Expired share link cannot be redeemed and is excluded from active links.
wp_set_current_user( 1 );
$exp_link_res = mcp_call(
	'create-share-link',
	array(
		'pageId'        => $link_page_id,
		'level'         => 'view',
		'expiresInDays' => 1,
	)
);
$exp_token    = $extract_token( $exp_link_res['url'], 'wp_mem_share' );
$stored_links = get_post_meta( $link_page_id, '_wp_mem_sharing_links', true );
foreach ( $stored_links as &$sl ) {
	if ( ( $sl['id'] ?? '' ) === $exp_link_res['link']['id'] ) {
		$sl['expires_at'] = time() - 60;
	}
}
unset( $sl );
update_post_meta( $link_page_id, '_wp_mem_sharing_links', $stored_links );

$after_expiry = mcp_call( 'get-page-sharing', array( 'pageId' => $link_page_id ) );
mcp_assert( empty( $after_expiry['links'] ), 'Expired link omitted from active links' );
wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $exp_token, 'pageId' => $link_page_id ), 403 );

// #59 Regression: fresh private page with WordPress default closed discussion.
wp_set_current_user( 1 );
$fresh_closed_link_page = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Fresh Private Brief 59',
			'post_content' => $block( 'Default closed discussion page.' ),
			'post_status'  => 'private',
			'post_author'  => 1,
		)
	),
	true
);
mcp_assert( is_int( $fresh_closed_link_page ) && $fresh_closed_link_page > 0, 'Created fresh private page with WordPress default discussion setting' );
mcp_assert( ! comments_open( $fresh_closed_link_page ), 'Fresh private page defaults to closed discussion in WordPress core' );

$closed_admin_state = mcp_call( 'get-page-sharing', array( 'pageId' => $fresh_closed_link_page ) );
mcp_assert( false === $closed_admin_state['page']['commentsOpen'], 'get-page-sharing exposes commentsOpen=false on fresh page' );
mcp_assert( false === $closed_admin_state['access']['comment'], 'access.comment is false while discussion is closed' );
mcp_assert( array( 'view', 'edit' ) === $closed_admin_state['resharing']['allowedGrantLevels'], 'allowedGrantLevels omits comment while discussion is closed' );
mcp_assert( true === $closed_admin_state['resharing']['canEnableComments'], 'Owner sees canEnableComments=true' );

// Issuing a comment link without enabling comments fails 409 and never opens comments silently.
$closed_link_err = mcp_denied( 'create-share-link', array( 'pageId' => $fresh_closed_link_page, 'level' => 'comment' ), 409 );
mcp_assert( 'wp_mem_comments_closed' === ( $closed_link_err['code'] ?? '' ), 'Closed discussion link creation returns wp_mem_comments_closed' );
mcp_assert( ! comments_open( $fresh_closed_link_page ), 'Rejected comment link leaves discussion closed' );

// Safe disclosure: unauthorized reader and view-capped delegate receive 403 (never 409 discussion conflict).
wp_set_current_user( 3 );
mcp_denied( 'create-share-link', array( 'pageId' => $fresh_closed_link_page, 'level' => 'comment' ), 403 );
wp_set_current_user( 1 );
mcp_call(
	'set-resharing-policy',
	array(
		'pageId'    => $fresh_closed_link_page,
		'mode'      => 'delegates',
		'delegates' => array( array( 'userId' => 2, 'maxLevel' => 'view' ) ),
	)
);
wp_set_current_user( 2 );
$view_del_err = mcp_denied( 'create-share-link', array( 'pageId' => $fresh_closed_link_page, 'level' => 'comment' ), 403 );
mcp_assert( 'wp_mem_resharing_level_exceeded' === ( $view_del_err['code'] ?? '' ), 'View-capped delegate gets level error before discussion check' );

// Comment-capped delegate cannot override closed discussion with enableComments=true.
wp_set_current_user( 1 );
mcp_call(
	'set-resharing-policy',
	array(
		'pageId'    => $fresh_closed_link_page,
		'mode'      => 'delegates',
		'delegates' => array( array( 'userId' => 2, 'maxLevel' => 'comment' ) ),
	)
);
wp_set_current_user( 2 );
$del_closed_state = mcp_call( 'get-page-sharing', array( 'pageId' => $fresh_closed_link_page ) );
mcp_assert( false === $del_closed_state['resharing']['canEnableComments'], 'Delegate sees canEnableComments=false' );
mcp_assert( array( 'view' ) === $del_closed_state['resharing']['allowedGrantLevels'], 'Comment-capped delegate only sees view while comments are closed' );
mcp_denied( 'create-share-link', array( 'pageId' => $fresh_closed_link_page, 'level' => 'comment', 'enableComments' => true ), 403 );
mcp_denied( 'create-share-link', array( 'pageId' => $fresh_closed_link_page, 'level' => 'comment' ), 409 );
mcp_assert( ! comments_open( $fresh_closed_link_page ), 'Delegate cannot open comments on owner-closed page' );

// Owner explicitly enables comments when creating the comment link; unrelated fresh page stays closed.
wp_set_current_user( 1 );
$unrelated_fresh_page = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Unrelated Fresh Private 59',
			'post_content' => $block( 'Stays private and closed.' ),
			'post_status'  => 'private',
			'post_author'  => 1,
		)
	),
	true
);
$enabled_comment_link = mcp_call(
	'create-share-link',
	array(
		'pageId'         => $fresh_closed_link_page,
		'level'          => 'comment',
		'label'          => 'Explicitly enabled comment link',
		'enableComments' => true,
	)
);
mcp_assert( true === $enabled_comment_link['commentsOpen'], 'Explicit enableComments opens discussion on target page' );
mcp_assert( comments_open( $fresh_closed_link_page ) && ! comments_open( $unrelated_fresh_page ), 'Only target page comments opened; other page stays closed' );
$fresh_comment_token = $extract_token( $enabled_comment_link['url'], 'wp_mem_share' );
$fresh_comment_id    = $enabled_comment_link['link']['id'];

// Reader redeems comment link, verifies effective comment access, and posts a comment without edit rights.
wp_set_current_user( 3 );
$redeemed_fresh = mcp_call( 'redeem-share-token', array( 'type' => 'link', 'token' => $fresh_comment_token, 'pageId' => $fresh_closed_link_page ) );
mcp_assert( 'comment' === $redeemed_fresh['level'] && true === $redeemed_fresh['access']['comment'] && false === $redeemed_fresh['access']['edit'], 'Redeemed comment link reflects effective comment access' );
$posted_59 = mcp_call( 'add-comment', array( 'pageId' => $fresh_closed_link_page, 'content' => 'Feedback via #59 comment link.' ) );
mcp_assert( (int) $posted_59['commentId'] > 0, 'Comment link recipient can post comment when open' );
mcp_denied( 'get-page-sharing', array( 'pageId' => $unrelated_fresh_page ), 403 );

// Owner closes comments later -> effective rights degrade consistently to read/view (no unavailable comment promise).
wp_set_current_user( 1 );
mcp_call( 'set-discussion-settings', array( 'pageId' => $fresh_closed_link_page, 'commentsOpen' => false ) );
wp_set_current_user( 3 );
$degraded_state = mcp_call( 'get-page-sharing', array( 'pageId' => $fresh_closed_link_page ) );
mcp_assert( 'read' === $degraded_state['level'] && false === $degraded_state['access']['comment'] && false === $degraded_state['controls']['discuss'], 'Closing discussion downgrades effective level and hides discuss for commenter' );
$degraded_redeem = mcp_call( 'redeem-share-token', array( 'type' => 'link', 'token' => $fresh_comment_token, 'pageId' => $fresh_closed_link_page ) );
mcp_assert( 'view' === $degraded_redeem['level'] && false === $degraded_redeem['access']['comment'], 'Redemption reports effective view level when discussion is closed' );
$shared_when_closed = mcp_call( 'list-shared-pages' );
$closed_entry       = array_values( array_filter( $shared_when_closed['pages'], static fn( $p ) => (int) $p['id'] === $fresh_closed_link_page ) );
mcp_assert( 1 === count( $closed_entry ) && 'view' === $closed_entry[0]['level'], 'list-shared-pages reports effective view level while comments are closed' );
mcp_denied( 'add-comment', array( 'pageId' => $fresh_closed_link_page, 'content' => 'Blocked after close' ), 403 );

// Revoking the link removes link access while preserving an independent direct view grant.
wp_set_current_user( 1 );
$indep_grant = mcp_call( 'grant-page-access', array( 'pageId' => $fresh_closed_link_page, 'userId' => 3, 'level' => 'view' ) );
$indep_id    = array_values( array_filter( $indep_grant['grants'], static fn( $g ) => 'direct' === $g['source'] ) )[0]['id'];
mcp_call( 'revoke-share-link', array( 'pageId' => $fresh_closed_link_page, 'linkId' => $fresh_comment_id ) );
wp_set_current_user( 3 );
mcp_denied( 'redeem-share-token', array( 'type' => 'link', 'token' => $fresh_comment_token, 'pageId' => $fresh_closed_link_page ), 403 );

// #579 Regression: enabling comments while sharing as a document owner without unfiltered_html
// preserves stored block HTML, fires native WordPress hooks, and keeps delegate restrictions intact.
wp_set_current_user( 1 );
$author_share_579 = wp_insert_user(
	array(
		'user_login' => 'author_share_579',
		'user_email' => 'author-share-579@example.test',
		'user_pass'  => 'AuthorShare579Pass!',
		'role'       => 'author',
	)
);
mcp_assert( ! is_wp_error( $author_share_579 ) && $author_share_579 > 0 && ! user_can( $author_share_579, 'unfiltered_html' ), '#579 created author owner without unfiltered_html for sharing test' );
$share_kses_markup_579 = '<!-- wp:html --><iframe src="https://example.test/share-embed" title="Shared chart"></iframe><!-- /wp:html -->' . "\n\n"
	. '<!-- wp:paragraph --><p>Shared document body.</p><!-- /wp:paragraph -->';
$share_post_579 = wp_insert_post(
	wp_slash(
		array(
			'post_type'      => 'post',
			'post_title'     => 'Author Shared Post 579',
			'post_content'   => $share_kses_markup_579,
			'post_status'    => 'private',
			'post_author'    => $author_share_579,
			'comment_status' => 'closed',
		)
	),
	true
);
mcp_assert( is_int( $share_post_579 ) && $share_post_579 > 0, '#579 created author-owned post with KSES-sensitive block HTML' );
$share_before_579 = (string) get_post( $share_post_579 )->post_content;
mcp_assert( str_contains( $share_before_579, '<iframe src="https://example.test/share-embed"' ), '#579 share fixture stores admin-authored iframe markup' );

$share_hooks_579          = array();
$share_nested_id          = 0;
$share_nested_triggered   = false;
$share_kses_in_empty_hook = null;
$share_on_empty_nested    = static function ( $maybe_empty, $postarr ) use ( $share_post_579, $author_share_579, &$share_nested_id, &$share_nested_triggered, &$share_kses_in_empty_hook ) {
	if ( ! $share_nested_triggered && (int) ( $postarr['ID'] ?? 0 ) === $share_post_579 ) {
		$share_nested_triggered   = true;
		$share_kses_in_empty_hook = ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
		$share_nested_id          = (int) wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'post',
					'post_title'   => 'Nested Share Save 579',
					'post_content' => '<iframe src="https://example.test/nested-share-strip"></iframe><p>Nested share text</p>',
					'post_status'  => 'draft',
					'post_author'  => $author_share_579,
				)
			),
			true
		);
	}
	return $maybe_empty;
};
$share_on_updated = static function ( $post_id ) use ( $share_post_579, &$share_hooks_579 ) {
	if ( (int) $post_id === $share_post_579 ) {
		$share_hooks_579[] = 'post_updated';
	}
};
$share_on_save = static function ( $post_id ) use ( $share_post_579, &$share_hooks_579 ) {
	if ( (int) $post_id === $share_post_579 ) {
		$share_hooks_579[] = 'save_post_post';
	}
};
add_filter( 'wp_insert_post_empty_content', $share_on_empty_nested, 5, 2 );
add_action( 'post_updated', $share_on_updated );
add_action( 'save_post_post', $share_on_save );
try {
	wp_set_current_user( $author_share_579 );
	// Without enableComments, closed post still returns 409 and leaves content untouched.
	mcp_denied( 'create-share-link', array( 'pageId' => $share_post_579, 'level' => 'comment' ), 409 );
	mcp_assert( ! comments_open( $share_post_579 ) && $share_before_579 === (string) get_post( $share_post_579 )->post_content, '#579 rejected comment link leaves post closed and HTML unchanged' );

	// 1. Enable comments while creating a share link (with an unrelated nested save in wp_insert_post_empty_content).
	$share_link_579 = mcp_call(
		'create-share-link',
		array(
			'pageId'         => $share_post_579,
			'level'          => 'comment',
			'label'          => 'Author enabled comment link',
			'enableComments' => true,
		)
	);
	clean_post_cache( $share_post_579 );
	mcp_assert( true === ( $share_link_579['commentsOpen'] ?? false ) && comments_open( $share_post_579 ), '#579 author enables comments via create-share-link' );
	mcp_assert( $share_before_579 === (string) get_post( $share_post_579 )->post_content, '#579 enableComments via create-share-link preserves stored HTML verbatim' );
	mcp_assert( true === $share_nested_triggered && $share_nested_id > 0 && true === $share_kses_in_empty_hook, '#579 KSES stays registered during enableComments nested save' );
	mcp_assert( ! str_contains( (string) get_post( $share_nested_id )->post_content, '<iframe' ) && str_contains( (string) get_post( $share_nested_id )->post_content, '<p>Nested share text</p>' ), '#579 unrelated nested save during enableComments still goes through KSES' );
	mcp_assert( array( 'post_updated', 'save_post_post' ) === $share_hooks_579, '#579 enableComments fires native post_updated and save_post_post hooks' );
	mcp_assert( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ), '#579 KSES remains active after enableComments share link' );
	$share_revs_579 = array_values( wp_get_post_revisions( $share_post_579 ) );
	mcp_assert( count( $share_revs_579 ) >= 1 && $share_before_579 === (string) $share_revs_579[0]->post_content, '#579 initial revision saved during enableComments preserves stored HTML verbatim' );

	// 2. Close comments, then enable comments while inviting a collaborator.
	mcp_call( 'set-discussion-settings', array( 'pageId' => $share_post_579, 'commentsOpen' => false ) );
	$share_invite_579 = mcp_call(
		'create-page-invite',
		array(
			'pageId'         => $share_post_579,
			'email'          => 'guest-579@example.test',
			'level'          => 'comment',
			'enableComments' => true,
		)
	);
	clean_post_cache( $share_post_579 );
	mcp_assert( true === ( $share_invite_579['commentsOpen'] ?? false ) && comments_open( $share_post_579 ), '#579 author enables comments via create-page-invite' );
	mcp_assert( $share_before_579 === (string) get_post( $share_post_579 )->post_content, '#579 enableComments via create-page-invite preserves stored HTML verbatim' );

	// 3. Close comments, then enable comments while granting direct page access.
	mcp_call( 'set-discussion-settings', array( 'pageId' => $share_post_579, 'commentsOpen' => false ) );
	$share_grant_579 = mcp_call(
		'grant-page-access',
		array(
			'pageId'         => $share_post_579,
			'userId'         => 3,
			'level'          => 'comment',
			'enableComments' => true,
		)
	);
	clean_post_cache( $share_post_579 );
	mcp_assert( true === ( $share_grant_579['commentsOpen'] ?? false ) && comments_open( $share_post_579 ), '#579 author enables comments via grant-page-access' );
	mcp_assert( $share_before_579 === (string) get_post( $share_post_579 )->post_content, '#579 enableComments via grant-page-access preserves stored HTML verbatim' );

	// 4. Downgrade grant to view, close comments, then enable comments while updating grant to comment.
	$grant_579_id = (string) ( $share_grant_579['grants'][0]['id'] ?? '' );
	mcp_assert( '' !== $grant_579_id, '#579 captured direct grant id for update-page-grant check' );
	mcp_call( 'update-page-grant', array( 'pageId' => $share_post_579, 'grantId' => $grant_579_id, 'level' => 'view' ) );
	mcp_call( 'set-discussion-settings', array( 'pageId' => $share_post_579, 'commentsOpen' => false ) );
	$share_updated_grant_579 = mcp_call(
		'update-page-grant',
		array(
			'pageId'         => $share_post_579,
			'grantId'        => $grant_579_id,
			'level'          => 'comment',
			'enableComments' => true,
		)
	);
	clean_post_cache( $share_post_579 );
	mcp_assert( true === ( $share_updated_grant_579['commentsOpen'] ?? false ) && comments_open( $share_post_579 ), '#579 author enables comments via update-page-grant' );
	mcp_assert( $share_before_579 === (string) get_post( $share_post_579 )->post_content, '#579 enableComments via update-page-grant preserves stored HTML verbatim' );

	// 5. Close comments; a non-owner delegate is still denied 403 on enableComments=true.
	mcp_call( 'set-discussion-settings', array( 'pageId' => $share_post_579, 'commentsOpen' => false ) );
	mcp_call(
		'set-resharing-policy',
		array(
			'pageId'    => $share_post_579,
			'mode'      => 'delegates',
			'delegates' => array( array( 'userId' => 2, 'maxLevel' => 'comment' ) ),
		)
	);
	wp_set_current_user( 2 );
	mcp_denied( 'create-share-link', array( 'pageId' => $share_post_579, 'level' => 'comment', 'enableComments' => true ), 403 );
	clean_post_cache( $share_post_579 );
	mcp_assert( ! comments_open( $share_post_579 ) && $share_before_579 === (string) get_post( $share_post_579 )->post_content, '#579 denied delegate leaves post closed and HTML unchanged' );
} finally {
	remove_filter( 'wp_insert_post_empty_content', $share_on_empty_nested, 5 );
	remove_action( 'post_updated', $share_on_updated );
	remove_action( 'save_post_post', $share_on_save );
	wp_set_current_user( 1 );
}
$still_reads = mcp_call( 'get-page-sharing', array( 'pageId' => $fresh_closed_link_page ) );
mcp_assert( true === $still_reads['access']['read'], 'Independent direct grant survives share link revocation' );
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', array( 'pageId' => $fresh_closed_link_page, 'grantId' => $indep_id ) );

mcp_feature( 59 );

// =========================================================================
// #60 & #69 — Outside collaborator single-page invitations, grants, and email
// =========================================================================

wp_set_current_user( 1 );
$invite_page_id   = $make_page( 'Client Proposal Secret', $block( 'Scope agreed for phase one.' ), 'private' );
$child_page_id    = $make_page( 'Proposal Subpage Secret', $block( 'Internal subpage notes.' ), 'private', array( 'post_parent' => $invite_page_id ) );
$public_page_id   = $make_page( 'Public Launch Brief', $block( 'Launch milestones.' ), 'publish' );
$mail_count_start = count( $read_mail() );

// Invite reader@example.test to private page: triggers redacted email alert (#69).
$private_invite = mcp_call(
	'create-page-invite',
	array(
		'pageId'        => $invite_page_id,
		'email'         => 'reader@example.test',
		'level'         => 'view',
		'expiresInDays' => 14,
	)
);
$invite_id      = $private_invite['invite']['id'];
$invite_token   = $extract_token( $private_invite['url'], 'wp_mem_invite' );
mcp_assert( 'pending' === $private_invite['invite']['status'], 'New invitation is pending' );
mcp_assert( 'reader@example.test' === $private_invite['invite']['email'], 'Invitation bound to reader email' );
mcp_assert( ! isset( $private_invite['invite']['token_hash'] ), 'Invite response omits token_hash' );

$mails_after_private = array_slice( $read_mail(), $mail_count_start );
mcp_assert( count( $mails_after_private ) >= 1, 'Local mail interceptor captured private page invite email' );
$private_mail = end( $mails_after_private );
mcp_assert( 'reader@example.test' === $private_mail['to'], 'Private invite email sent to invited recipient' );
mcp_assert( false !== stripos( $private_mail['subject'], 'invited you' ), 'Private invite email subject describes invitation' );
mcp_assert( false !== strpos( $private_mail['message'], 'wp_mem_invite=' ), 'Private invite email includes workspace invite link' );
mcp_assert( false !== strpos( $private_mail['message'], 'wp_mem_page=' . $invite_page_id ), 'Private invite email targets invited page ID' );
mcp_assert( false !== strpos( $private_mail['message'], 'Open the workspace to view this update.' ), 'Private page invite email redacts preview text' );
mcp_assert( false === strpos( $private_mail['message'], 'Client Proposal Secret' ), 'Private page title is redacted in invite email body' );

// Invite external email to a public page: includes unredacted page title in preview (#69).
$public_invite = mcp_call(
	'create-page-invite',
	array(
		'pageId' => $public_page_id,
		'email'  => 'external-reviewer@example.test',
		'level'  => 'comment',
	)
);
$mails_after_public = array_slice( $read_mail(), $mail_count_start );
$public_mail        = end( $mails_after_public );
mcp_assert( 'external-reviewer@example.test' === $public_mail['to'], 'Public invite email sent to external collaborator' );
mcp_assert( false !== strpos( $public_mail['message'], 'Public Launch Brief' ), 'Public page invite email includes public page title' );
mcp_assert( false !== strpos( $public_mail['message'], 'wp_mem_invite=' ), 'Public invite email contains invite URL' );
mcp_feature( 69 );

// Wrong account (editor@example.test) cannot redeem invitation issued to reader@example.test.
wp_set_current_user( 2 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ), 403 );

// Invited user redeems without passing pageId (uses invite hash index), idempotently.
wp_set_current_user( 3 );
$redeem_invite = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ) );
mcp_assert( true === $redeem_invite['redeemed'], 'Invited collaborator redeemed invitation' );
mcp_assert( $invite_page_id === $redeem_invite['pageId'], 'Invite redemption resolved target pageId' );
mcp_assert( 'view' === $redeem_invite['level'], 'Invite granted view level' );
mcp_assert( true === $redeem_invite['access']['read'] && false === $redeem_invite['access']['edit'], 'Exact view access enforced' );

// Re-redeeming by same user is idempotent and does not duplicate grants.
$redeem_again = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ) );
mcp_assert( true === $redeem_again['redeemed'], 'Repeated invite redemption by same user succeeds idempotently' );

// Confirm strict single-page scope: neither sibling nor child private page is accessible.
mcp_denied( 'get-page-sharing', array( 'pageId' => $sibling_page_id ), 403 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $child_page_id ), 403 );
$reader_shared = mcp_call( 'list-shared-pages' );
$shared_ids    = array_column( $reader_shared['pages'], 'id' );
mcp_assert( in_array( $invite_page_id, $shared_ids, true ), 'Invited page appears in shared-with-me' );
mcp_assert( ! in_array( $sibling_page_id, $shared_ids, true ) && ! in_array( $child_page_id, $shared_ids, true ), 'Sibling and child pages excluded from shared-with-me' );

// Admin inspects accepted invite & single grant, upgrades to edit, verifies presence, then downgrades.
wp_set_current_user( 1 );
$invite_state = mcp_call( 'get-page-sharing', array( 'pageId' => $invite_page_id ) );
mcp_assert( 1 === count( $invite_state['grants'] ), 'Exactly one grant created despite repeat redemption' );
mcp_assert( 'accepted' === $invite_state['invites'][0]['status'], 'Invitation status updated to accepted' );
$grant_id = $invite_state['grants'][0]['id'];
mcp_assert( 'invite' === $invite_state['grants'][0]['source'], 'Grant source recorded as invite' );

$upgraded = mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $invite_page_id,
		'grantId' => $grant_id,
		'level'   => 'edit',
	)
);
mcp_assert( 'edit' === $upgraded['grants'][0]['level'], 'Grant upgraded to edit' );

// Reader joins presence while holding edit grant; downgrading to comment immediately purges presence.
wp_set_current_user( 3 );
$reader_hb = mcp_call( 'heartbeat-page-presence', array( 'pageId' => $invite_page_id, 'mode' => 'editing' ) );
mcp_assert( 1 === count( $reader_hb['participants'] ), 'Edit-grant collaborator appears in presence' );

wp_set_current_user( 1 );
$downgraded = mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $invite_page_id,
		'grantId' => $grant_id,
		'level'   => 'comment',
	)
);
mcp_assert( 'comment' === $downgraded['grants'][0]['level'], 'Grant downgraded to comment' );
$presence_after_downgrade = mcp_call( 'get-page-presence', array( 'pageId' => $invite_page_id ) );
mcp_assert( empty( $presence_after_downgrade['participants'] ), 'Downgrading from edit immediately purges presence' );

// Revoking the invitation revokes its redeemed grant and blocks re-redemption.
$revoked_invite = mcp_call( 'revoke-page-invite', array( 'pageId' => $invite_page_id, 'inviteId' => $invite_id ) );
mcp_assert( true === $revoked_invite['revoked'], 'Invitation revoked' );
mcp_assert( empty( $revoked_invite['invites'] ), 'Revoked invitation removed from active list' );
mcp_assert( empty( $revoked_invite['grants'] ), 'Redeemed grant revoked with invitation' );

wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $invite_page_id ), 403 );
mcp_denied( 'redeem-share-token', array( 'type' => 'invite', 'token' => $invite_token ), 403 );

// Direct grant creation, validation, upsert, and revocation.
wp_set_current_user( 1 );
mcp_denied( 'grant-page-access', array( 'pageId' => $invite_page_id, 'level' => 'view' ), 400 );
mcp_denied(
	'grant-page-access',
	array(
		'pageId' => $invite_page_id,
		'level'  => 'view',
		'userId' => 3,
		'email'  => 'editor@example.test',
	),
	400
);
mcp_denied(
	'grant-page-access',
	array(
		'pageId' => $invite_page_id,
		'level'  => 'view',
		'email'  => 'nobody@example.test',
	),
	404
);

$direct_grant = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $invite_page_id,
		'level'  => 'view',
		'email'  => 'reader@example.test',
	)
);
mcp_assert( 1 === count( $direct_grant['grants'] ) && 'view' === $direct_grant['grants'][0]['level'], 'Direct grant created by email' );

$direct_update = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $invite_page_id,
		'level'  => 'edit',
		'userId' => 3,
	)
);
mcp_assert( 1 === count( $direct_update['grants'] ) && 'edit' === $direct_update['grants'][0]['level'], 'Direct grant updated in place by userId' );
$direct_grant_id = $direct_update['grants'][0]['id'];

// Edit guest still cannot manage grants.
wp_set_current_user( 3 );
mcp_denied( 'update-page-grant', array( 'pageId' => $invite_page_id, 'grantId' => $direct_grant_id, 'level' => 'view' ), 403 );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $invite_page_id, 'grantId' => $direct_grant_id ), 403 );

wp_set_current_user( 1 );
$revoked_grant = mcp_call( 'revoke-page-grant', array( 'pageId' => $invite_page_id, 'grantId' => $direct_grant_id ) );
mcp_assert( true === $revoked_grant['revoked'], 'Direct grant revoked' );
mcp_assert( empty( $revoked_grant['grants'] ), 'Active grants empty after revoke' );
mcp_denied( 'revoke-page-grant', array( 'pageId' => $invite_page_id, 'grantId' => $direct_grant_id ), 404 );

wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $invite_page_id ), 403 );

// Password-protected page cannot be bypassed via a scoped grant for non-core-editors.
wp_set_current_user( 1 );
$pw_page_id = $make_page( 'Locked Strategy', $block( 'Secret password body.' ), 'publish', array( 'post_password' => 'top-secret-pw' ) );
mcp_call( 'grant-page-access', array( 'pageId' => $pw_page_id, 'level' => 'edit', 'userId' => 3 ) );
wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $pw_page_id ), 403 );
mcp_denied( 'get-live-session', array( 'pageId' => $pw_page_id ), 403 );

// #60 Regression: comment invitations on fresh default closed-discussion page and acceptance after close.
wp_set_current_user( 1 );
$fresh_invite_page = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Fresh Private Invite 60',
			'post_content' => $block( 'Fresh private invite content.' ),
			'post_status'  => 'private',
			'post_author'  => 1,
		)
	),
	true
);
mcp_assert( is_int( $fresh_invite_page ) && $fresh_invite_page > 0 && ! comments_open( $fresh_invite_page ), 'Created fresh closed-discussion page for #60' );

$mail_before_blocked_invite = count( $read_mail() );
$closed_invite_err          = mcp_denied(
	'create-page-invite',
	array(
		'pageId' => $fresh_invite_page,
		'email'  => 'reader@example.test',
		'level'  => 'comment',
	),
	409
);
mcp_assert( 'wp_mem_comments_closed' === ( $closed_invite_err['code'] ?? '' ), 'Comment invite on closed page fails with wp_mem_comments_closed' );
mcp_assert( count( $read_mail() ) === $mail_before_blocked_invite, 'Rejected comment invite sends no email' );
mcp_assert( ! comments_open( $fresh_invite_page ), 'Rejected comment invite preserves closed discussion' );
mcp_denied( 'grant-page-access', array( 'pageId' => $fresh_invite_page, 'userId' => 3, 'level' => 'comment' ), 409 );

// Owner explicitly enables comments when issuing the invitation.
$enabled_invite = mcp_call(
	'create-page-invite',
	array(
		'pageId'         => $fresh_invite_page,
		'email'          => 'reader@example.test',
		'level'          => 'comment',
		'enableComments' => true,
	)
);
mcp_assert( true === $enabled_invite['commentsOpen'], 'enableComments opens discussion for comment invitation' );
$enabled_inv_id    = $enabled_invite['invite']['id'];
$enabled_inv_token = $extract_token( $enabled_invite['url'], 'wp_mem_invite' );

// Owner explicitly closes comments BEFORE acceptance -> redemption reflects effective view-only rights!
mcp_call( 'set-discussion-settings', array( 'pageId' => $fresh_invite_page, 'commentsOpen' => false ) );
wp_set_current_user( 3 );
$redeemed_closed_inv = mcp_call( 'redeem-share-token', array( 'type' => 'invite', 'token' => $enabled_inv_token ) );
mcp_assert( true === $redeemed_closed_inv['redeemed'] && 'view' === $redeemed_closed_inv['level'], 'Accepting comment invite after owner closed discussion yields effective view level' );
mcp_assert( true === $redeemed_closed_inv['access']['read'] && false === $redeemed_closed_inv['access']['comment'] && false === $redeemed_closed_inv['access']['edit'], 'Closed discussion prevents commenting without granting edit' );
mcp_denied( 'add-comment', array( 'pageId' => $fresh_invite_page, 'content' => 'Blocked closed invite comment' ), 403 );

// Owner reopens comments -> invited reviewer can comment without edit rights, then revocation removes access.
wp_set_current_user( 1 );
mcp_call( 'set-discussion-settings', array( 'pageId' => $fresh_invite_page, 'commentsOpen' => true ) );
wp_set_current_user( 3 );
$reopened_inv_state = mcp_call( 'get-page-sharing', array( 'pageId' => $fresh_invite_page ) );
mcp_assert( 'comment' === $reopened_inv_state['level'] && true === $reopened_inv_state['access']['comment'] && false === $reopened_inv_state['access']['edit'], 'Reopening discussion restores comment rights for invited reviewer' );
$inv_comment_60 = mcp_call( 'add-comment', array( 'pageId' => $fresh_invite_page, 'content' => 'Reviewer reply via #60 invite.' ) );
mcp_assert( (int) $inv_comment_60['commentId'] > 0, 'Invited commenter posts reply when discussion is open' );
mcp_denied( 'save-page-sync', array( 'pageId' => $fresh_invite_page, 'baseRevision' => 1, 'title' => 'Blocked' ), 403 );

wp_set_current_user( 1 );
mcp_call( 'revoke-page-invite', array( 'pageId' => $fresh_invite_page, 'inviteId' => $enabled_inv_id ) );
wp_set_current_user( 3 );
mcp_denied( 'get-page-sharing', array( 'pageId' => $fresh_invite_page ), 403 );
mcp_denied( 'add-comment', array( 'pageId' => $fresh_invite_page, 'content' => 'Blocked after revoke' ), 403 );

mcp_feature( 60 );

// =========================================================================
// #61 — Edit the same page together in real time (live text & revision sync)
// =========================================================================

wp_set_current_user( 1 );
$live_page_id = $make_page(
	'Meeting Minutes',
	$block( 'Agenda item one' ) . "\n\n" . $block( 'Action items list' ),
	'publish'
);

// Non-editor cannot read or write live sessions or revision sync.
wp_set_current_user( 3 );
mcp_denied( 'get-live-session', array( 'pageId' => $live_page_id ), 403 );
mcp_denied( 'get-page-sync', array( 'pageId' => $live_page_id ), 403 );
mcp_denied(
	'save-page-sync',
	array(
		'pageId'       => $live_page_id,
		'baseRevision' => 1,
		'title'        => 'Unauthorized title',
	),
	403
);

// Admin and Editor both fetch the initial live snapshot at the same version.
wp_set_current_user( 1 );
$admin_snap = mcp_call( 'get-live-session', array( 'pageId' => $live_page_id ) );
mcp_assert( 64 === strlen( $admin_snap['version'] ), 'Live snapshot returns SHA-256 version' );
mcp_assert( 2 === count( $admin_snap['blocks'] ), 'Live snapshot returns two editable blocks' );
mcp_assert( false === $admin_snap['accepted'], 'Read snapshot sets accepted=false' );
$block_1_id = $admin_snap['blocks'][0]['id'];
$block_2_id = $admin_snap['blocks'][1]['id'];
$v0         = $admin_snap['version'];

wp_set_current_user( 2 );
$editor_snap = mcp_call( 'get-live-session', array( 'pageId' => $live_page_id ) );
mcp_assert( $v0 === $editor_snap['version'], 'Both editors start on the same version' );

// Admin edits block 1.
wp_set_current_user( 1 );
mcp_call( 'review-wiki-page', array( 'pageId' => $live_page_id, 'status' => 'verified' ) );
$admin_edit = mcp_call(
	'apply-live-edits',
	array(
		'pageId'    => $live_page_id,
		'version'   => $v0,
		'operation' => 'op_admin_block1_0001',
		'changes'   => array(
			$block_1_id => 'Agenda item one — finalized by admin',
		),
	)
);
mcp_assert( true === $admin_edit['accepted'], 'Admin live edit accepted' );
mcp_assert( 'content_changed' === mcp_call( 'get-document', array( 'pageId' => $live_page_id ) )['wiki']['reviewStatusReason'], '#38 a collaborative block edit requests review' );
mcp_assert( $v0 !== $admin_edit['version'], 'Live version advances after save' );
$v1 = $admin_edit['version'];

// Retrying the same operation key does not duplicate or overwrite edits.
$admin_retry = mcp_call(
	'apply-live-edits',
	array(
		'pageId'    => $live_page_id,
		'version'   => $v0,
		'operation' => 'op_admin_block1_0001',
		'changes'   => array(
			$block_1_id => 'Duplicate retry payload that must be ignored',
		),
	)
);
mcp_assert( true === $admin_retry['accepted'], 'Retried operation key acknowledged idempotently' );
mcp_assert( $v1 === $admin_retry['version'], 'Retry leaves version unchanged' );
mcp_assert( 'Agenda item one — finalized by admin' === $admin_retry['blocks'][0]['text'], 'Retry does not duplicate or alter saved text' );

// Editor submits against stale version v0 -> signaled via accepted=false with fresh snapshot.
wp_set_current_user( 2 );
$editor_stale = mcp_call(
	'apply-live-edits',
	array(
		'pageId'    => $live_page_id,
		'version'   => $v0,
		'operation' => 'op_editor_stale_0001',
		'changes'   => array(
			$block_2_id => 'Action items list — owned by editor',
		),
	)
);
mcp_assert( false === $editor_stale['accepted'], 'Stale live edit is signaled with accepted=false' );
mcp_assert( $v1 === $editor_stale['version'], 'Stale response returns current server version' );
mcp_assert( 'Agenda item one — finalized by admin' === $editor_stale['blocks'][0]['text'], 'Stale response preserves admin contribution' );

// Editor retries with refreshed version v1 -> both contributions preserved and persisted.
$editor_fresh = mcp_call(
	'apply-live-edits',
	array(
		'pageId'    => $live_page_id,
		'version'   => $editor_stale['version'],
		'operation' => 'op_editor_fresh_0002',
		'changes'   => array(
			$block_2_id => 'Action items list — owned by editor',
		),
	)
);
mcp_assert( true === $editor_fresh['accepted'], 'Refreshed live edit accepted' );
mcp_assert( 'Agenda item one — finalized by admin' === $editor_fresh['blocks'][0]['text'], 'Block 1 preserves admin text' );
mcp_assert( 'Action items list — owned by editor' === $editor_fresh['blocks'][1]['text'], 'Block 2 preserves editor text' );
$persisted_live = get_post( $live_page_id );
mcp_assert( false !== strpos( $persisted_live->post_content, 'Agenda item one — finalized by admin' ), 'Admin live edit persisted in database' );
mcp_assert( false !== strpos( $persisted_live->post_content, 'Action items list — owned by editor' ), 'Editor live edit persisted in database' );

// Stale/missing block ID returns 409, invalid operation key returns 400.
mcp_denied(
	'apply-live-edits',
	array(
		'pageId'    => $live_page_id,
		'version'   => $editor_fresh['version'],
		'operation' => 'op_missing_block_0001',
		'changes'   => array( 'position-999' => 'Ghost block' ),
	),
	409
);
mcp_denied(
	'apply-live-edits',
	array(
		'pageId'    => $live_page_id,
		'version'   => $editor_fresh['version'],
		'operation' => 'short',
		'changes'   => array( $block_1_id => 'Bad op' ),
	),
	400
);

// Live lock contention returns 503 wp_mem_busy without clobbering content.
add_option( 'wp_mem_live_lock_' . $live_page_id, time(), '', false );
try {
	$busy_res = mcp_response(
		'apply-live-edits',
		array(
			'pageId'    => $live_page_id,
			'version'   => $editor_fresh['version'],
			'operation' => 'op_lock_busy_check01',
			'changes'   => array( $block_1_id => 'Should not save while locked' ),
		)
	);
	mcp_assert( 503 === $busy_res->get_status(), 'Held live lock returns HTTP 503' );
	$busy_data = $busy_res->get_data();
	mcp_assert( 'wp_mem_busy' === ( $busy_data['code'] ?? '' ), 'Held live lock returns wp_mem_busy code' );
} finally {
	delete_option( 'wp_mem_live_lock_' . $live_page_id );
}

// Collaborative revision sync: read, save, 409 conflict with server snapshot, noop, and refreshed save.
wp_set_current_user( 1 );
mcp_call( 'review-wiki-page', array( 'pageId' => $live_page_id, 'status' => 'verified' ) );
$sync_admin = mcp_call( 'get-page-sync', array( 'pageId' => $live_page_id ) );
$base_rev   = $sync_admin['revision'];
mcp_assert( $base_rev >= 1, 'Sync snapshot returns valid revision number' );
mcp_assert( 'Meeting Minutes' === $sync_admin['title'], 'Sync snapshot returns current title' );

$saved_admin = mcp_call(
	'save-page-sync',
	array(
		'pageId'       => $live_page_id,
		'baseRevision' => $base_rev,
		'title'        => 'Meeting Minutes (Q4)',
	)
);
mcp_assert( 'saved' === $saved_admin['status'], 'Revision-checked sync save succeeded' );
mcp_assert( 'needs_review' === mcp_call( 'get-document', array( 'pageId' => $live_page_id ) )['wiki']['reviewStatus'], '#38 revision-checked workspace save requests review' );
mcp_assert( $saved_admin['revision'] > $base_rev, 'Sync save incremented revision' );

wp_set_current_user( 2 );
$conflict = mcp_denied(
	'save-page-sync',
	array(
		'pageId'       => $live_page_id,
		'baseRevision' => $base_rev,
		'title'        => 'Editor Stale Title',
	),
	409
);
mcp_assert( 'wp_mem_revision_conflict' === ( $conflict['code'] ?? '' ), 'Stale sync save returns wp_mem_revision_conflict' );
mcp_assert( $saved_admin['revision'] === ( $conflict['data']['serverRevision'] ?? 0 ), '409 conflict includes latest serverRevision' );
mcp_assert( 'Meeting Minutes (Q4)' === ( $conflict['data']['serverTitle'] ?? '' ), '409 conflict includes latest serverTitle' );

$noop_sync = mcp_call(
	'save-page-sync',
	array(
		'pageId'       => $live_page_id,
		'baseRevision' => $saved_admin['revision'],
	)
);
mcp_assert( 'noop' === $noop_sync['status'], 'Sync save without title/content returns noop' );

$saved_editor = mcp_call(
	'save-page-sync',
	array(
		'pageId'       => $live_page_id,
		'baseRevision' => $saved_admin['revision'],
		'title'        => 'Meeting Minutes (Q4 Final)',
	)
);
mcp_assert( 'saved' === $saved_editor['status'], 'Refreshed sync save succeeded' );
mcp_assert( 'Meeting Minutes (Q4 Final)' === get_post( $live_page_id )->post_title, 'Refreshed sync title persisted' );

// Structured rich blocks (formatted paragraph, independent list items, checklist, quote, unsupported table/image),
// scoped guest editor edits without KSES corruption, revision agreement, and revocation enforcement.
wp_set_current_user( 1 );
$rich_content = implode(
	"\n\n",
	array(
		'<!-- wp:paragraph {"wpMemBlockId":"intro-rich"} --><p>Launch plan with a <strong>bold</strong> word and <a href="https://example.test/brief">brief</a>.</p><!-- /wp:paragraph -->',
		'<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Confirm <em>budget</em></li><!-- /wp:list-item --><!-- wp:list-item --><li>Prepare QA checklist</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
		'<!-- wp:wp-mem/checklist {"items":[{"id":"c1","text":"Verify <code>backups</code>","checked":true},{"id":"c2","text":"Send summary","checked":false}]} /-->',
		'<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>Metric</td><td>Ready</td></tr></tbody></table></figure><!-- /wp:table -->',
		'<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->',
	)
);
$rich_page_id = $make_page( 'Structured Coedit Spec', $rich_content, 'private' );

$rich_snap = mcp_call( 'get-live-session', array( 'pageId' => $rich_page_id ) );
mcp_assert( 5 === count( $rich_snap['blocks'] ), 'Structured rich page exposes paragraph, two list items, and two checklist items' );
mcp_assert( true === $rich_snap['blocks'][0]['formatted'] && array( 'bold', 'link' ) === $rich_snap['blocks'][0]['formats'], 'Formatted paragraph reports preserved bold and link formats' );
mcp_assert( 'li' === $rich_snap['blocks'][1]['kind'] && 'li' === $rich_snap['blocks'][2]['kind'], 'List items are exposed as independent editable slots' );
mcp_assert( 'checklist-item' === $rich_snap['blocks'][3]['kind'], 'Checklist items are exposed as independent editable slots' );
mcp_assert( 2 === count( $rich_snap['unsupportedBlocks'] ), 'Unsupported table and divider are explicitly reported' );
mcp_assert( 'Table' === $rich_snap['unsupportedBlocks'][0]['label'] && 'Divider' === $rich_snap['unsupportedBlocks'][1]['label'], 'Unsupported block labels explain skipped blocks' );
mcp_assert( $rich_snap['revision'] >= 1, 'Live snapshot returns collaborative revision number' );
mcp_assert( isset( $rich_snap['nativeCollab']['active'], $rich_snap['lock']['locked'] ), 'Live snapshot includes nativeCollab and lock state' );

// Grant user 3 (subscriber lacking unfiltered_html) temporary edit access on this private rich page.
$rich_grant    = mcp_call(
	'grant-page-access',
	array(
		'pageId' => $rich_page_id,
		'level'  => 'edit',
		'userId' => 3,
	)
);
$rich_grant_id = $rich_grant['grants'][0]['id'];

// Admin edits around bold/link formatting and List item 1.
$rich_admin = mcp_call(
	'apply-live-edits',
	array(
		'pageId'    => $rich_page_id,
		'version'   => $rich_snap['version'],
		'operation' => 'op_rich_admin_00001',
		'changes'   => array(
			$rich_snap['blocks'][0]['id'] => 'Q4 Launch plan with a bold word and brief ready.',
			$rich_snap['blocks'][1]['id'] => 'Confirm budget with finance',
		),
	)
);
mcp_assert( true === $rich_admin['accepted'], 'Admin structured rich edit accepted' );
mcp_assert( $rich_admin['revision'] > $rich_snap['revision'], 'Structured edit increments collaborative revision' );

// Scoped guest editor (user 3) edits List item 2 and Checklist item 1 with unsafe-looking text;
// structured blocks and checked state survive without KSES stripping and literal text is escaped.
wp_set_current_user( 3 );
$guest_snap = mcp_call( 'get-live-session', array( 'pageId' => $rich_page_id ) );
mcp_assert( $rich_admin['version'] === $guest_snap['version'], 'Scoped guest editor reads current structured live version' );
$rich_guest = mcp_call(
	'apply-live-edits',
	array(
		'pageId'    => $rich_page_id,
		'version'   => $guest_snap['version'],
		'operation' => 'op_rich_guest_00002',
		'changes'   => array(
			$guest_snap['blocks'][2]['id'] => 'Prepare QA checklist <script>x</script> [short]',
			$guest_snap['blocks'][3]['id'] => 'Verify backups nightly',
		),
	)
);
mcp_assert( true === $rich_guest['accepted'], 'Scoped guest editor live edit accepted' );

$rich_saved_post = get_post( $rich_page_id );
mcp_assert(
	false !== strpos( $rich_saved_post->post_content, 'Q4 Launch plan with a <strong>bold</strong> word and <a href="https://example.test/brief">brief</a> ready.' ),
	'Saved content preserves inline bold and link formatting around edits'
);
mcp_assert( false !== strpos( $rich_saved_post->post_content, '<li>Confirm <em>budget</em> with finance</li>' ), 'List item 1 preserves italic formatting and admin edit' );
mcp_assert( false !== strpos( $rich_saved_post->post_content, '&lt;script&gt;x&lt;/script&gt; &#91;short&#93;' ), 'Guest editor text is escaped without HTML or shortcode injection' );
mcp_assert( false === strpos( $rich_saved_post->post_content, '<script>' ), 'No raw script tag persisted in post_content' );
$rich_parsed_blocks = array_values( array_filter( parse_blocks( $rich_saved_post->post_content ), static fn( $b ) => ! empty( $b['blockName'] ) ) );
$rich_checklist     = array_values( array_filter( $rich_parsed_blocks, static fn( $b ) => 'wp-mem/checklist' === $b['blockName'] ) );
mcp_assert( 1 === count( $rich_checklist ), 'Checklist block survived guest live edit' );
mcp_assert(
	'Verify <code>backups</code> nightly' === ( $rich_checklist[0]['attrs']['items'][0]['text'] ?? '' ),
	'Checklist item preserves inline code formatting'
);
mcp_assert( true === ( $rich_checklist[0]['attrs']['items'][0]['checked'] ?? false ), 'Checklist checked state survives guest live edit without KSES corruption' );
mcp_assert( false !== strpos( $rich_saved_post->post_content, '<td>Metric</td><td>Ready</td>' ), 'Unsupported table stays untouched in saved content' );
mcp_assert( count( wp_get_post_revisions( $rich_page_id ) ) >= 2, 'Live edits record real WordPress post revisions' );

$rich_sync = mcp_call( 'get-page-sync', array( 'pageId' => $rich_page_id ) );
mcp_assert( $rich_guest['revision'] === $rich_sync['revision'], 'Live snapshot revision agrees with get-page-sync revision' );
mcp_assert( $rich_saved_post->post_content === $rich_sync['content'], 'get-page-sync content matches saved structured blocks' );

// Downgrading guest from edit to view immediately revokes live editing and sync access.
wp_set_current_user( 1 );
mcp_call(
	'update-page-grant',
	array(
		'pageId'  => $rich_page_id,
		'grantId' => $rich_grant_id,
		'level'   => 'view',
	)
);
wp_set_current_user( 3 );
mcp_denied( 'get-live-session', array( 'pageId' => $rich_page_id ), 403 );
mcp_denied(
	'apply-live-edits',
	array(
		'pageId'    => $rich_page_id,
		'version'   => $rich_guest['version'],
		'operation' => 'op_revoked_guest_001',
		'changes'   => array( $guest_snap['blocks'][2]['id'] => 'Unauthorized edit after revoke' ),
	),
	403
);
mcp_denied( 'get-page-sync', array( 'pageId' => $rich_page_id ), 403 );
mcp_denied(
	'save-page-sync',
	array(
		'pageId'       => $rich_page_id,
		'baseRevision' => $rich_sync['revision'],
		'title'        => 'Unauthorized sync overwrite',
	),
	403
);

// Non-document objects (databases) fail closed on live editing and revision sync endpoints.
wp_set_current_user( 1 );
$live_guard_db_id = wp_insert_post(
	array(
		'post_type'   => 'wp_mem_db',
		'post_status' => 'private',
		'post_title'  => 'Coedit Guard DB',
		'post_author' => 1,
	)
);
mcp_assert( $live_guard_db_id > 0, 'Created database fixture for live editing guard' );
mcp_denied( 'get-live-session', array( 'pageId' => $live_guard_db_id ), 403 );
mcp_denied( 'get-page-sync', array( 'pageId' => $live_guard_db_id ), 403 );
mcp_denied(
	'save-page-sync',
	array(
		'pageId'       => $live_guard_db_id,
		'baseRevision' => 1,
		'title'        => 'Cannot sync DB',
	),
	403
);

// Native collaboration capability filter propagates consistently across sharing, live, and sync reads.
$native_collab_filter = static function ( array $info ): array {
	$info['supported'] = true;
	$info['active']    = true;
	return $info;
};
add_filter( 'wp_mem_native_collab_info', $native_collab_filter );
try {
	$sharing_native = mcp_call( 'get-page-sharing', array( 'pageId' => $rich_page_id ) );
	$live_native    = mcp_call( 'get-live-session', array( 'pageId' => $rich_page_id ) );
	$sync_native    = mcp_call( 'get-page-sync', array( 'pageId' => $rich_page_id ) );
	mcp_assert( true === $sharing_native['nativeCollab']['active'], 'get-page-sharing reports active native collaboration' );
	mcp_assert( true === $live_native['nativeCollab']['active'], 'get-live-session reports active native collaboration' );
	mcp_assert( true === $sync_native['nativeCollab']['active'], 'get-page-sync reports active native collaboration' );
} finally {
	remove_filter( 'wp_mem_native_collab_info', $native_collab_filter );
}

mcp_feature( 61 );

// =========================================================================
// #62 — Show other editors' presence on the page
// =========================================================================

wp_set_current_user( 1 );
$presence_page_id = $make_page( 'Architecture RFC', $block( 'System overview paragraph.' ), 'publish' );

// Non-editor cannot inspect, join, or leave presence.
wp_set_current_user( 3 );
mcp_denied( 'get-page-presence', array( 'pageId' => $presence_page_id ), 403 );
mcp_denied( 'heartbeat-page-presence', array( 'pageId' => $presence_page_id, 'mode' => 'editing' ), 403 );
mcp_denied( 'leave-page-presence', array( 'pageId' => $presence_page_id ), 403 );

// Reject invalid / spoofed cursor or identity inputs.
wp_set_current_user( 2 );
mcp_denied(
	'heartbeat-page-presence',
	array(
		'pageId' => $presence_page_id,
		'userId' => 1,
	),
	400
);
mcp_denied(
	'heartbeat-page-presence',
	array(
		'pageId'    => $presence_page_id,
		'selection' => array( 'start' => 20, 'end' => 5 ),
	),
	400
);
mcp_denied(
	'heartbeat-page-presence',
	array(
		'pageId'    => $presence_page_id,
		'sessionId' => 'bad/session id',
	),
	400
);

// Editor joins presence with bounded cursor metadata.
$editor_hb = mcp_call(
	'heartbeat-page-presence',
	array(
		'pageId'     => $presence_page_id,
		'mode'       => 'editing',
		'blockId'    => 'position-0',
		'blockLabel' => 'Overview paragraph',
		'selection'  => array( 'start' => 0, 'end' => 15 ),
	)
);
$editor_sid = $editor_hb['sessionId'];
mcp_assert( '' !== $editor_sid, 'Presence heartbeat returned a sessionId' );
mcp_assert( 1 === count( $editor_hb['participants'] ), 'Roster shows editor' );
mcp_assert( 2 === $editor_hb['participants'][0]['userId'], 'Presence identity bound to current user' );
mcp_assert( 'editing' === $editor_hb['participants'][0]['mode'], 'Presence mode recorded as editing' );
mcp_assert( 15 === $editor_hb['participants'][0]['selection']['end'], 'Presence selection range persisted' );

// Editor updates block cursor in place on the same session while staying in editing mode.
$editor_moved = mcp_call(
	'heartbeat-page-presence',
	array(
		'pageId'     => $presence_page_id,
		'sessionId'  => $editor_sid,
		'mode'       => 'editing',
		'blockId'    => 'position-1',
		'blockLabel' => 'Block 2',
		'selection'  => array( 'start' => 4, 'end' => 12 ),
	)
);
mcp_assert( 1 === count( $editor_moved['participants'] ), 'Block move updates existing presence session in place' );
mcp_assert( 'editing' === $editor_moved['participants'][0]['mode'], 'Mode stays editing after moving blocks' );
mcp_assert( 'position-1' === $editor_moved['participants'][0]['blockId'], 'Updated blockId persisted' );
mcp_assert( 'Block 2' === $editor_moved['participants'][0]['blockLabel'], 'Updated blockLabel persisted' );
mcp_assert( 4 === $editor_moved['participants'][0]['selection']['start'] && 12 === $editor_moved['participants'][0]['selection']['end'], 'Updated selection offsets persisted' );

// Admin joins presence in viewing mode (even with stale cursor hints, viewing retains true viewing state without block cursor).
wp_set_current_user( 1 );
$admin_hb  = mcp_call(
	'heartbeat-page-presence',
	array(
		'pageId'     => $presence_page_id,
		'mode'       => 'viewing',
		'blockId'    => 'stale-block',
		'blockLabel' => 'Block 9',
		'selection'  => array( 'start' => 1, 'end' => 3 ),
	)
);
$admin_sid = $admin_hb['sessionId'];
mcp_assert( 2 === count( $admin_hb['participants'] ), 'Roster shows both active editors' );
$admin_entry = array_values( array_filter( $admin_hb['participants'], static fn( $p ) => $p['sessionId'] === $admin_sid ) );
mcp_assert( 1 === count( $admin_entry ) && 'viewing' === $admin_entry[0]['mode'], 'Admin stays in viewing mode' );
mcp_assert( '' === $admin_entry[0]['blockId'] && '' === $admin_entry[0]['blockLabel'] && null === $admin_entry[0]['selection'], 'Viewing presence clears stale block cursor and selection' );

// Page sharing summary reflects the same presence roster and active collaborator count.
$sharing_presence = mcp_call( 'get-page-sharing', array( 'pageId' => $presence_page_id ) );
mcp_assert( 2 === (int) $sharing_presence['counts']['activeCollaborators'], 'Page sharing summary counts both active collaborators' );
mcp_assert( 2 === count( $sharing_presence['presence'] ), 'Page sharing summary includes both presence entries' );

// Separate page has an isolated presence roster.
$other_presence_page_id = $make_page( 'Unrelated Spec', $block( 'Separate page body.' ), 'publish' );
$other_roster           = mcp_call( 'get-page-presence', array( 'pageId' => $other_presence_page_id ) );
mcp_assert( empty( $other_roster['participants'] ), 'Presence from another page does not leak into unrelated pages' );

// Admin cannot spoof or evict editor's presence session via MCP or direct REST.
mcp_denied(
	'heartbeat-page-presence',
	array(
		'pageId'    => $presence_page_id,
		'sessionId' => $editor_sid,
		'mode'      => 'editing',
	),
	403
);
$rest_spoof_req = new WP_REST_Request( 'POST', '/wp-mem/v1/sharing/pages/' . $presence_page_id . '/presence' );
$rest_spoof_req->set_header( 'Content-Type', 'application/json' );
$rest_spoof_req->set_body( wp_json_encode( array( 'session_id' => $editor_sid, 'mode' => 'editing' ) ) );
$rest_spoof_res = rest_do_request( $rest_spoof_req );
mcp_assert( 403 === $rest_spoof_res->get_status(), 'Direct REST heartbeat rejects hijacking another editor session' );
mcp_denied(
	'leave-page-presence',
	array(
		'pageId'    => $presence_page_id,
		'sessionId' => $editor_sid,
	),
	403
);

// Editor transitions from editing back to viewing; stale cursor clears while session stays active.
wp_set_current_user( 2 );
$editor_viewing = mcp_call(
	'heartbeat-page-presence',
	array(
		'pageId'    => $presence_page_id,
		'sessionId' => $editor_sid,
		'mode'      => 'viewing',
	)
);
$editor_view_entry = array_values( array_filter( $editor_viewing['participants'], static fn( $p ) => $p['sessionId'] === $editor_sid ) );
mcp_assert( 1 === count( $editor_view_entry ) && 'viewing' === $editor_view_entry[0]['mode'], 'Editor transitioned from editing to viewing in place' );
mcp_assert( '' === $editor_view_entry[0]['blockId'] && '' === $editor_view_entry[0]['blockLabel'] && null === $editor_view_entry[0]['selection'], 'Returning to viewing clears previous editing cursor' );

// Editor leaves their session; admin observes roster drop to 1.
$left = mcp_call(
	'leave-page-presence',
	array(
		'pageId'    => $presence_page_id,
		'sessionId' => $editor_sid,
	)
);
mcp_assert( true === $left['left'], 'Editor left presence session' );

wp_set_current_user( 1 );
$roster_after_leave = mcp_call( 'get-page-presence', array( 'pageId' => $presence_page_id ) );
mcp_assert( 1 === count( $roster_after_leave['participants'] ), 'Roster dropped to 1 after editor left' );
mcp_assert( 1 === $roster_after_leave['participants'][0]['userId'], 'Only admin remains in presence roster' );

// Stale presence sessions expire according to WP_MEM_SHARING_PRESENCE_TTL while active peers remain.
wp_set_current_user( 2 );
$editor_rejoin = mcp_call(
	'heartbeat-page-presence',
	array(
		'pageId'     => $presence_page_id,
		'mode'       => 'editing',
		'blockId'    => 'position-0',
		'blockLabel' => 'Block 1',
	)
);
$editor_rejoin_sid = $editor_rejoin['sessionId'];
wp_set_current_user( 1 );
$presence_key    = 'wp_mem_presence_' . $presence_page_id;
$presence_stored = get_transient( $presence_key );
mcp_assert( is_array( $presence_stored ) && isset( $presence_stored[ $admin_sid ], $presence_stored[ $editor_rejoin_sid ] ), 'Both sessions stored in presence transient' );
$presence_stored[ $editor_rejoin_sid ]['lastSeen'] = time() - ( WP_MEM_SHARING_PRESENCE_TTL + 30 );
set_transient( $presence_key, $presence_stored, WP_MEM_SHARING_PRESENCE_TTL * 2 );

$roster_partial = mcp_call( 'get-page-presence', array( 'pageId' => $presence_page_id ) );
mcp_assert( 1 === count( $roster_partial['participants'] ) && 1 === $roster_partial['participants'][0]['userId'], 'Expired peer is pruned while active editor remains' );

$presence_stored = get_transient( $presence_key );
$presence_stored[ $admin_sid ]['lastSeen'] = time() - ( WP_MEM_SHARING_PRESENCE_TTL + 30 );
set_transient( $presence_key, $presence_stored, WP_MEM_SHARING_PRESENCE_TTL * 2 );

$roster_expired = mcp_call( 'get-page-presence', array( 'pageId' => $presence_page_id ) );
mcp_assert( empty( $roster_expired['participants'] ), 'Expired presence sessions are automatically pruned' );

// Non-document objects (databases) fail closed on presence endpoints without leaking errors.
$db_id = wp_insert_post(
	array(
		'post_type'   => 'wp_mem_db',
		'post_status' => 'private',
		'post_title'  => 'Presence Guard DB',
		'post_author' => 1,
	)
);
mcp_assert( $db_id > 0, 'Created database fixture for presence guard' );
mcp_denied( 'get-page-presence', array( 'pageId' => $db_id ), 403 );
mcp_denied( 'heartbeat-page-presence', array( 'pageId' => $db_id, 'mode' => 'editing' ), 403 );

mcp_feature( 62 );

// =========================================================================
// #564 — Granted private post pretty permalinks, denials, and ambiguous paths
// =========================================================================

$prev_permalink_564 = (string) get_option( 'permalink_structure', '' );
$prev_server_564    = array(
	'REQUEST_URI'    => $_SERVER['REQUEST_URI'] ?? '/',
	'PATH_INFO'      => $_SERVER['PATH_INFO'] ?? null,
	'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
);
$prev_get_564       = $_GET;

$set_permalinks_564 = static function ( string $structure ): void {
	global $wp_rewrite;
	wp_set_current_user( 1 );
	$wp_rewrite->set_permalink_structure( $structure );
	create_initial_taxonomies();
	flush_rewrite_rules( false );
};

$probe_frontend_564 = static function ( string $url, int $user_id ): array {
	global $wp, $wp_query;
	$prev_user = get_current_user_id();
	wp_set_current_user( $user_id );
	$parts = wp_parse_url( $url );
	$path  = (string) ( $parts['path'] ?? '/' );
	$qstr  = (string) ( $parts['query'] ?? '' );

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = $path . ( '' !== $qstr ? '?' . $qstr : '' );
	$_SERVER['PATH_INFO']      = str_starts_with( $path, '/index.php/' ) ? substr( $path, strlen( '/index.php' ) ) : '';
	$_GET                      = array();
	if ( '' !== $qstr ) {
		parse_str( $qstr, $_GET );
	}

	$wp->matched_rule  = '';
	$wp->matched_query = '';
	$wp->query_vars    = array();
	$wp->parse_request();
	$wp->query_posts();
	$wp->handle_404();
	unset( $GLOBALS['wp_mem_initial_document'] );
	wp_mem_entry_frontend();

	$result = array(
		'doc'    => $GLOBALS['wp_mem_initial_document'] ?? null,
		'is_404' => is_404(),
	);
	wp_set_current_user( $prev_user );
	return $result;
};

try {
	global $wpdb;
	wp_set_current_user( 1 );
	$cat_564 = wp_insert_term( 'Engineering 564', 'category' );
	mcp_assert( is_array( $cat_564 ), '#564 created Engineering category fixture' );
	$cat_id = (int) $cat_564['term_id'];

	$post_564 = wp_insert_post(
		wp_slash(
			array(
				'post_type'     => 'post',
				'post_title'    => 'Private Launch Post 564',
				'post_name'     => 'private-launch-post-564',
				'post_status'   => 'private',
				'post_author'   => 1,
				'post_date'     => '2026-12-28 10:00:00',
				'post_content'  => '<!-- wp:paragraph --><p>Part one.</p><!-- /wp:paragraph --><!--nextpage--><!-- wp:paragraph --><p>Part two.</p><!-- /wp:paragraph -->',
				'post_category' => array( $cat_id ),
			)
		),
		true
	);
	mcp_assert( is_int( $post_564 ) && $post_564 > 0, '#564 created private post fixture' );

	$ungranted_post_564 = wp_insert_post(
		wp_slash(
			array(
				'post_type'     => 'post',
				'post_title'    => 'Ungranted Private Post 564',
				'post_name'     => 'ungranted-private-post-564',
				'post_status'   => 'private',
				'post_author'   => 1,
				'post_date'     => '2026-12-28 10:00:00',
				'post_content'  => '<!-- wp:paragraph --><p>Restricted body.</p><!-- /wp:paragraph -->',
				'post_category' => array( $cat_id ),
			)
		),
		true
	);
	mcp_assert( is_int( $ungranted_post_564 ) && $ungranted_post_564 > 0, '#564 created ungranted private post fixture' );

	$locked_draft_564 = wp_insert_post(
		wp_slash(
			array(
				'post_type'     => 'post',
				'post_title'    => 'Locked Draft Post 564',
				'post_name'     => 'locked-draft-post-564',
				'post_status'   => 'draft',
				'post_password' => 'secret-pass-564',
				'post_author'   => 1,
				'post_date'     => '2026-12-28 10:00:00',
			)
		),
		true
	);
	$wpdb->update( $wpdb->posts, array( 'post_name' => 'locked-draft-post-564' ), array( 'ID' => $locked_draft_564 ) );
	clean_post_cache( $locked_draft_564 );

	$trashed_post_564 = wp_insert_post(
		wp_slash(
			array(
				'post_type'   => 'post',
				'post_title'  => 'Trashed Post 564',
				'post_name'   => 'trashed-post-564',
				'post_status' => 'private',
				'post_author' => 1,
				'post_date'   => '2026-12-28 10:00:00',
			)
		),
		true
	);

	// Subscriber denied before grant through Abilities/MCP and pretty permalink.
	$set_permalinks_564( '/%year%/%monthnum%/%day%/%postname%/' );
	$day_permalink_564 = (string) get_permalink( $post_564 );
	mcp_assert( str_contains( $day_permalink_564, '/2026/12/28/private-launch-post-564/' ), '#564 admin receives day-and-name pretty permalink' );

	wp_set_current_user( 3 );
	mcp_denied( 'get-document', array( 'pageId' => $post_564 ), 403 );
	mcp_assert( null === $probe_frontend_564( $day_permalink_564, 3 )['doc'], '#564 ungranted subscriber gets 404 on pretty post permalink' );
	mcp_assert( null === $probe_frontend_564( $day_permalink_564, 0 )['doc'], '#564 logged-out visitor gets 404 on pretty post permalink' );

	// Admin grants Subscriber view access via Abilities/MCP.
	wp_set_current_user( 1 );
	$grant_564        = mcp_call( 'grant-page-access', array( 'pageId' => $post_564, 'userId' => 3, 'level' => 'view' ) );
	$grant_564_id     = (string) ( $grant_564['grants'][0]['id'] ?? '' );
	mcp_assert( '' !== $grant_564_id, '#564 granted view access on private post' );
	mcp_call( 'grant-page-access', array( 'pageId' => $locked_draft_564, 'userId' => 3, 'level' => 'view' ) );
	mcp_call( 'grant-page-access', array( 'pageId' => $trashed_post_564, 'userId' => 3, 'level' => 'view' ) );
	wp_trash_post( $trashed_post_564 );

	// Subscriber can read via Abilities/MCP and via pretty permalinks across structures.
	wp_set_current_user( 3 );
	$doc_564 = mcp_call( 'get-document', array( 'pageId' => $post_564 ) );
	mcp_assert( 'post' === ( $doc_564['postType'] ?? '' ) && 'Private Launch Post 564' === ( $doc_564['title'] ?? '' ), '#564 granted subscriber reads private post via get-document' );
	mcp_denied( 'get-document', array( 'pageId' => $ungranted_post_564 ), 403 );

	$day_probe_564 = $probe_frontend_564( $day_permalink_564, 3 );
	mcp_assert( $post_564 === $day_probe_564['doc'] && false === $day_probe_564['is_404'], '#564 day-and-name pretty permalink opens granted private post and clears 404' );
	mcp_assert( null === $probe_frontend_564( '/2025/12/28/private-launch-post-564/', 3 )['doc'], '#564 wrong date segment stays 404' );
	mcp_assert( null === $probe_frontend_564( '/private-launch-post-564/', 3 )['doc'], '#564 bare slug under day-and-name stays 404' );
	mcp_assert( null === $probe_frontend_564( '/2026/12/28/ungranted-private-post-564/', 3 )['doc'], '#564 ungranted private post stays 404' );
	mcp_assert( null === $probe_frontend_564( '/2026/12/28/locked-draft-post-564/', 3 )['doc'], '#564 password-locked post stays 404' );
	mcp_assert( null === $probe_frontend_564( '/2026/12/28/trashed-post-564/', 3 )['doc'], '#564 trashed post stays 404' );
	mcp_assert( $post_564 === $probe_frontend_564( '/2026/12/28/private-launch-post-564/2/', 3 )['doc'], '#564 valid nextpage 2 opens granted private post' );
	mcp_assert( null === $probe_frontend_564( '/2026/12/28/private-launch-post-564/3/', 3 )['doc'], '#564 out-of-range nextpage 3 stays 404' );
	mcp_assert( $post_564 === $probe_frontend_564( '/2026/12/28/private-launch-post-564/comment-page-2/', 3 )['doc'], '#564 comment pagination pretty permalink opens granted private post' );
	mcp_assert( $post_564 === $probe_frontend_564( '/?p=' . $post_564 . '&cpage=2', 3 )['doc'], '#564 comment pagination query parameter opens granted private post' );
	mcp_assert( null === $probe_frontend_564( '/2026/12/28/ungranted-private-post-564/comment-page-2/', 3 )['doc'], '#564 comment pagination on ungranted private post stays 404' );

	// Month-and-name, numeric, category, prefix, and PATHINFO permalink structures.
	$set_permalinks_564( '/%year%/%monthnum%/%postname%/' );
	mcp_assert( $post_564 === $probe_frontend_564( '/2026/12/private-launch-post-564/', 3 )['doc'], '#564 month-and-name pretty permalink opens granted private post' );

	$set_permalinks_564( '/archives/%post_id%' );
	mcp_assert( $post_564 === $probe_frontend_564( '/archives/' . $post_564, 3 )['doc'], '#564 numeric permalink opens granted private post' );
	mcp_assert( null === $probe_frontend_564( '/archives/' . $ungranted_post_564, 3 )['doc'], '#564 numeric permalink denies ungranted private post' );

	$set_permalinks_564( '/%category%/%postname%/' );
	mcp_assert( $post_564 === $probe_frontend_564( '/engineering-564/private-launch-post-564/', 3 )['doc'], '#564 category permalink opens granted private post' );
	mcp_assert( null === $probe_frontend_564( '/engineering-564/ungranted-private-post-564/', 3 )['doc'], '#564 category permalink denies ungranted private post' );

	$set_permalinks_564( '/blog/%postname%/' );
	mcp_assert( $post_564 === $probe_frontend_564( '/blog/private-launch-post-564/', 3 )['doc'], '#564 static prefix permalink opens granted private post' );

	$set_permalinks_564( '/index.php/%year%/%monthnum%/%day%/%postname%/' );
	mcp_assert( $post_564 === $probe_frontend_564( '/index.php/2026/12/28/private-launch-post-564/', 3 )['doc'], '#564 PATHINFO permalink opens granted private post' );

	// Post-name permalinks, page/post collisions, status precedence, and ambiguous duplicates.
	$set_permalinks_564( '/%postname%/' );
	mcp_assert( $post_564 === $probe_frontend_564( '/private-launch-post-564/', 3 )['doc'], '#564 post-name permalink opens granted private post' );

	wp_set_current_user( 1 );
	$collide_page_564 = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Overlap 564', 'post_name' => 'overlap-564', 'post_status' => 'private', 'post_author' => 1 ) );
	$collide_post_564 = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Overlap 564', 'post_name' => 'overlap-564', 'post_status' => 'private', 'post_author' => 1 ) );
	mcp_call( 'grant-page-access', array( 'pageId' => $collide_post_564, 'userId' => 3, 'level' => 'view' ) );
	mcp_assert( null === $probe_frontend_564( '/overlap-564/', 3 )['doc'], '#564 ungranted colliding page blocks granted post at same path' );
	mcp_assert( $collide_post_564 === $probe_frontend_564( '/?p=' . $collide_post_564, 3 )['doc'], '#564 granted colliding post still opens via ?p=' );
	mcp_call( 'grant-page-access', array( 'pageId' => $collide_page_564, 'userId' => 3, 'level' => 'view' ) );
	mcp_assert( $collide_page_564 === $probe_frontend_564( '/overlap-564/', 3 )['doc'], '#564 granted colliding page follows WordPress core page precedence' );

	$live_564  = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Tiered 564', 'post_name' => 'tiered-564', 'post_status' => 'private', 'post_author' => 1 ) );
	$draft_564 = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Tiered Draft 564', 'post_name' => 'tiered-564', 'post_status' => 'draft', 'post_author' => 1 ) );
	$wpdb->update( $wpdb->posts, array( 'post_name' => 'tiered-564' ), array( 'ID' => $draft_564 ) );
	clean_post_cache( $draft_564 );
	mcp_call( 'grant-page-access', array( 'pageId' => $draft_564, 'userId' => 3, 'level' => 'view' ) );
	mcp_assert( null === $probe_frontend_564( '/tiered-564/', 3 )['doc'], '#564 denied live private post blocks fallthrough to granted draft with same slug' );
	mcp_call( 'grant-page-access', array( 'pageId' => $live_564, 'userId' => 3, 'level' => 'view' ) );
	mcp_assert( $live_564 === $probe_frontend_564( '/tiered-564/', 3 )['doc'], '#564 granted live private post wins over draft with same slug' );

	$dup_post_a = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Dup Post A 564', 'post_name' => 'dup-post-564', 'post_status' => 'private', 'post_author' => 1 ) );
	$dup_post_b = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Dup Post B 564', 'post_name' => 'dup-post-564-b', 'post_status' => 'private', 'post_author' => 1 ) );
	$wpdb->update( $wpdb->posts, array( 'post_name' => 'dup-post-564' ), array( 'ID' => $dup_post_b ) );
	clean_post_cache( $dup_post_b );
	mcp_call( 'grant-page-access', array( 'pageId' => $dup_post_a, 'userId' => 3, 'level' => 'view' ) );
	mcp_call( 'grant-page-access', array( 'pageId' => $dup_post_b, 'userId' => 3, 'level' => 'view' ) );
	mcp_assert( null === $probe_frontend_564( '/dup-post-564/', 3 )['doc'], '#564 ambiguous duplicate-slug posts fail closed' );

	$dup_page_a = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Dup Page A 564', 'post_name' => 'dup-page-564', 'post_status' => 'private', 'post_author' => 1 ) );
	$dup_page_b = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Dup Page B 564', 'post_name' => 'dup-page-564-b', 'post_status' => 'private', 'post_author' => 1 ) );
	$wpdb->update( $wpdb->posts, array( 'post_name' => 'dup-page-564' ), array( 'ID' => $dup_page_b ) );
	clean_post_cache( $dup_page_b );
	mcp_call( 'grant-page-access', array( 'pageId' => $dup_page_a, 'userId' => 3, 'level' => 'view' ) );
	mcp_call( 'grant-page-access', array( 'pageId' => $dup_page_b, 'userId' => 3, 'level' => 'view' ) );
	mcp_assert( null === $probe_frontend_564( '/dup-page-564/', 3 )['doc'], '#564 ambiguous duplicate-path pages fail closed' );

	// Revoking the grant via Abilities/MCP immediately denies both get-document and pretty permalink.
	mcp_call( 'revoke-page-grant', array( 'pageId' => $post_564, 'grantId' => $grant_564_id ) );
	wp_set_current_user( 3 );
	mcp_denied( 'get-document', array( 'pageId' => $post_564 ), 403 );
	mcp_assert( null === $probe_frontend_564( '/private-launch-post-564/', 3 )['doc'], '#564 revoked grant immediately 404s on pretty permalink' );
} finally {
	wp_set_current_user( 1 );
	$set_permalinks_564( $prev_permalink_564 );
	$_SERVER['REQUEST_URI']    = $prev_server_564['REQUEST_URI'];
	$_SERVER['REQUEST_METHOD'] = $prev_server_564['REQUEST_METHOD'];
	if ( null === $prev_server_564['PATH_INFO'] ) {
		unset( $_SERVER['PATH_INFO'] );
	} else {
		$_SERVER['PATH_INFO'] = $prev_server_564['PATH_INFO'];
	}
	$_GET = $prev_get_564;
	unset( $GLOBALS['wp_mem_initial_document'] );
}
