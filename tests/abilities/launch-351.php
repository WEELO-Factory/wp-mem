<?php
/**
 * Integration tests for wp-mem notification preference abilities (#351).
 *
 * Exercises WordPress Abilities REST and MCP discovery/execution, per-user and per-site
 * persistence, delivery-time channel filtering, mention/reply overlap, legacy opt-outs,
 * site delivery settings, invitation email preservation, revocation, and denied inputs.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$mail_file = getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl';

$read_mail = static function () use ( $mail_file ): array {
	if ( ! is_file( $mail_file ) ) {
		return array();
	}
	$lines = file( $mail_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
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
// 1. Discovery, schemas, and default preferences for connected users
// =========================================================================
wp_set_current_user( 3 ); // reader (subscriber)

if ( function_exists( 'mcp_adapter_tool' ) ) {
	$discovered = array_column( mcp_adapter_tool( 'discover-abilities' )['abilities'] ?? array(), 'name' );
	mcp_assert(
		in_array( 'wp-mem/get-notification-preferences', $discovered, true )
			&& in_array( 'wp-mem/set-notification-preferences', $discovered, true ),
		'#351 MCP discovery must include notification preference abilities.'
	);
	$info = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => 'wp-mem/set-notification-preferences' ) );
	mcp_assert(
		isset( $info['input_schema']['properties']['mentions'], $info['input_schema']['properties']['replies'] ),
		'#351 MCP describe must expose mentions and replies schemas.'
	);
}

$reader_defaults = mcp_call( 'get-notification-preferences' );
mcp_assert( 3 === (int) ( $reader_defaults['userId'] ?? 0 ), '#351 get-notification-preferences returns caller userId.' );
mcp_assert( (int) get_current_blog_id() === (int) ( $reader_defaults['siteId'] ?? 0 ), '#351 response includes siteId.' );
mcp_assert(
	true === ( $reader_defaults['preferences']['mentions']['inbox'] ?? null )
		&& true === ( $reader_defaults['preferences']['mentions']['email'] ?? null )
		&& true === ( $reader_defaults['preferences']['replies']['inbox'] ?? null )
		&& true === ( $reader_defaults['preferences']['replies']['email'] ?? null ),
	'#351 existing accounts default to all channels enabled when site defaults are enabled.'
);

// =========================================================================
// 2. Opposite channels for mentions vs replies + mention/reply overlap
// =========================================================================
wp_set_current_user( 1 );
$public_page = $create_page( 'Release Notes 351', 'Notification preference verification page.' );
$grant_page_access( $public_page, 3, 'comment' );

// Reader starts a thread so reader is a participant on that root comment.
wp_set_current_user( 3 );
$root_comment = mcp_call(
	'add-comment',
	array(
		'pageId'  => $public_page,
		'content' => 'Reader started this thread.',
	)
);
$reader_root_id = (int) ( $root_comment['commentId'] ?? 0 );
mcp_assert( $reader_root_id > 0, '#351 reader fixture comment created.' );

// Clear inboxes before testing delivery.
delete_user_option( 2, 'wp_mem_inbox' );
delete_user_option( 3, 'wp_mem_inbox' );

// Reader sets opposite channels: mentions -> inbox only; replies -> email only.
wp_set_current_user( 3 );
$opposite = mcp_call(
	'set-notification-preferences',
	array(
		'mentions' => array( 'inbox' => true, 'email' => false ),
		'replies'  => array( 'inbox' => false, 'email' => true ),
	)
);
mcp_assert(
	true === $opposite['preferences']['mentions']['inbox']
		&& false === $opposite['preferences']['mentions']['email']
		&& false === $opposite['preferences']['replies']['inbox']
		&& true === $opposite['preferences']['replies']['email'],
	'#351 set-notification-preferences persists opposite mention and reply choices.'
);

$reread = mcp_call( 'get-notification-preferences' );
mcp_assert( $reread['preferences'] === $opposite['preferences'], '#351 saved preferences persist on readback.' );

// Editor remains completely unaffected.
wp_set_current_user( 2 );
$editor_prefs = mcp_call( 'get-notification-preferences' );
mcp_assert(
	true === $editor_prefs['preferences']['mentions']['email']
		&& true === $editor_prefs['preferences']['replies']['inbox'],
	'#351 second recipient preferences remain isolated.'
);

$mail_cursor = count( $read_mail() );

// Collaborator (admin) triggers:
// A) Mention-only comment to reader & editor.
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $public_page,
		'content'  => 'Heads up @reader and @editor on launch timing.',
		'mentions' => array(
			array( 'type' => 'person', 'id' => 3 ),
			array( 'type' => 'person', 'id' => 2 ),
		),
	)
);

// B) Reply-only to reader's thread (no @mention).
mcp_call(
	'add-comment',
	array(
		'pageId'   => $public_page,
		'parentId' => $reader_root_id,
		'content'  => 'Following up on your thread without mentioning you.',
	)
);

// Inspect reader inbox & intercepted mail.
wp_set_current_user( 3 );
$reader_inbox = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $reader_inbox['items'] ?? array() ), '#351 reader inbox receives only the mention, not the reply.' );
mcp_assert( false !== strpos( (string) $reader_inbox['items'][0]['message'], 'Heads up @reader' ), '#351 reader inbox contains mention alert.' );

$mails_round_1  = array_slice( $read_mail(), $mail_cursor );
$reader_mails_1 = array_values( array_filter( $mails_round_1, static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) ) );
$editor_mails_1 = array_values( array_filter( $mails_round_1, static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 1 === count( $reader_mails_1 ), '#351 reader receives only reply email, not mention email.' );
mcp_assert( false !== strpos( (string) $reader_mails_1[0]['subject'], 'New reply' ), '#351 reader email is the reply notification.' );
mcp_assert( 1 === count( $editor_mails_1 ) && false !== strpos( (string) $editor_mails_1[0]['subject'], 'mentioned you' ), '#351 editor still receives mention email.' );

wp_set_current_user( 2 );
$editor_inbox = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $editor_inbox['items'] ?? array() ), '#351 editor still receives mention inbox alert.' );

// C) Mention + reply overlap in the same event: reader has mentions.inbox=true and replies.email=true.
// Neither enabled channel may be dropped, and neither may duplicate.
$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $public_page,
		'parentId' => $reader_root_id,
		'content'  => 'Overlap update for @reader in thread.',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);

wp_set_current_user( 3 );
$reader_inbox_overlap = mcp_call( 'get-inbox' );
mcp_assert( 2 === count( $reader_inbox_overlap['items'] ?? array() ), '#351 overlap adds exactly one inbox alert.' );
mcp_assert( false !== strpos( (string) $reader_inbox_overlap['items'][0]['message'], 'mentioned you' ), '#351 overlap inbox prefers mention.' );
$reader_overlap_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $reader_overlap_mails ), '#351 overlap still sends one email via enabled replies.email channel.' );
mcp_assert( false !== strpos( (string) $reader_overlap_mails[0]['subject'], 'New reply' ), '#351 overlap email uses enabled reply channel.' );

// =========================================================================
// 3. Change preferences again, verify next events & invitation emails
// =========================================================================
wp_set_current_user( 3 );
$flipped = mcp_call(
	'set-notification-preferences',
	array(
		'mentions' => array( 'inbox' => false, 'email' => true ),
		'replies'  => array( 'inbox' => true, 'email' => false ),
	)
);
mcp_assert(
	false === $flipped['preferences']['mentions']['inbox']
		&& true === $flipped['preferences']['mentions']['email']
		&& true === $flipped['preferences']['replies']['inbox']
		&& false === $flipped['preferences']['replies']['email'],
	'#351 updated preferences saved.'
);

$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $public_page,
		'content'  => 'Second mention for @reader after flip.',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);
mcp_call(
	'add-comment',
	array(
		'pageId'   => $public_page,
		'parentId' => $reader_root_id,
		'content'  => 'Second reply for reader after flip.',
	)
);

wp_set_current_user( 3 );
$reader_inbox_flipped = mcp_call( 'get-inbox' );
mcp_assert( 3 === count( $reader_inbox_flipped['items'] ?? array() ), '#351 flipped prefs deliver reply to inbox and skip mention in inbox.' );
mcp_assert( false !== strpos( (string) $reader_inbox_flipped['items'][0]['message'], 'Second reply for reader after flip.' ), '#351 newest inbox alert is the reply.' );

$reader_mails_flipped = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $reader_mails_flipped ), '#351 flipped prefs deliver mention by email and skip reply by email.' );
mcp_assert( false !== strpos( (string) $reader_mails_flipped[0]['subject'], 'mentioned you' ), '#351 email after flip is the mention.' );

// Disable ALL discussion emails for reader, then verify invitation emails are STILL sent.
wp_set_current_user( 3 );
mcp_call(
	'set-notification-preferences',
	array(
		'mentions' => array( 'email' => false ),
		'replies'  => array( 'email' => false ),
	)
);
$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
$invite_page = $create_page( 'Invite Target 351', 'Collaboration invite target.' );
mcp_call(
	'create-page-invite',
	array(
		'pageId' => $invite_page,
		'email'  => 'reader@example.test',
		'level'  => 'view',
	)
);
$invite_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $invite_mails ) && false !== strpos( (string) $invite_mails[0]['subject'], 'invited you' ), '#351 invitation emails remain unaffected by discussion notification opt-outs.' );

// =========================================================================
// 4. Legacy opt-outs, site-level reply/email suppression, and revocation
// =========================================================================
// Create a fresh subscriber to verify legacy opt-out preservation.
$legacy_uid = wp_insert_user(
	array(
		'user_login' => 'legacy351',
		'user_email' => 'legacy351@example.test',
		'user_pass'  => 'TestPass351!@#',
		'role'       => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $legacy_uid ) && $legacy_uid > 0, '#351 legacy fixture user created.' );
update_user_option( $legacy_uid, 'wp_mem_sharing_reply_emails', '0', false );

wp_set_current_user( $legacy_uid );
$legacy_read = mcp_call( 'get-notification-preferences' );
mcp_assert(
	false === $legacy_read['preferences']['replies']['email'] && true === $legacy_read['preferences']['mentions']['email'],
	'#351 legacy user reply-email opt-out is preserved.'
);
$legacy_partial = mcp_call( 'set-notification-preferences', array( 'mentions' => array( 'inbox' => false ) ) );
mcp_assert(
	false === $legacy_partial['preferences']['replies']['email'] && false === $legacy_partial['preferences']['mentions']['inbox'],
	'#351 partial update preserves prior legacy opt-out.'
);

// Site-level legacy reply-email opt-out gates reply emails while keeping mention emails & reply inbox active.
update_option( 'wp_mem_sharing_reply_emails', '0' );
try {
	wp_set_current_user( 3 );
	mcp_call(
		'set-notification-preferences',
		array(
			'mentions' => array( 'inbox' => true, 'email' => true ),
			'replies'  => array( 'inbox' => true, 'email' => true ),
		)
	);
	$site_reply_off = mcp_call( 'get-notification-preferences' );
	mcp_assert(
		false === $site_reply_off['site']['replyEmailsEnabled']
			&& true === $site_reply_off['effective']['mentions']['email']
			&& false === $site_reply_off['effective']['replies']['email'],
		'#351 site legacy reply-email setting suppresses effective reply emails while keeping mention emails enabled.'
	);
	$mail_cursor = count( $read_mail() );
	wp_set_current_user( 1 );
	mcp_call(
		'add-comment',
		array(
			'pageId'   => $public_page,
			'parentId' => $reader_root_id,
			'content'  => 'Site reply-email off check.',
		)
	);
	$reply_blocked_mails = array_values(
		array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
	);
	mcp_assert( 0 === count( $reply_blocked_mails ), '#351 site reply-email off prevents reply email.' );
} finally {
	delete_option( 'wp_mem_sharing_reply_emails' );
}

// Site-level email suppression overrides effective delivery without erasing user choices.
wp_set_current_user( 3 );
mcp_call(
	'set-notification-preferences',
	array(
		'mentions' => array( 'inbox' => true, 'email' => true ),
		'replies'  => array( 'inbox' => true, 'email' => true ),
	)
);
update_option( 'wp_mem_sharing_email_enabled', '0' );
try {
	$suppressed_read = mcp_call( 'get-notification-preferences' );
	mcp_assert(
		false === $suppressed_read['site']['emailEnabled']
			&& true === $suppressed_read['preferences']['mentions']['email']
			&& false === $suppressed_read['effective']['mentions']['email'],
		'#351 site email suppression reflects in effective delivery without erasing saved user choice.'
	);
	$mail_cursor = count( $read_mail() );
	wp_set_current_user( 1 );
	mcp_call(
		'add-comment',
		array(
			'pageId'   => $public_page,
			'content'  => 'Suppressed email mention for @reader.',
			'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
		)
	);
	$suppressed_mails = array_values(
		array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
	);
	mcp_assert( 0 === count( $suppressed_mails ), '#351 site-wide email suppression prevents discussion emails.' );
} finally {
	delete_option( 'wp_mem_sharing_email_enabled' );
}

// Private page revocation: no inbox item and no email after access is revoked.
wp_set_current_user( 1 );
$private_page  = $create_page( 'Private Strategy 351', 'Restricted body.', array( 'post_status' => 'private' ) );
$private_grant = $grant_page_access( $private_page, 3, 'comment' );
$mail_cursor   = count( $read_mail() );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $private_page,
		'content'  => 'PrivateSecretToken351 for @reader.',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);
$priv_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $priv_mails ), '#351 granted reader gets redacted private email.' );
mcp_assert( false === strpos( (string) $priv_mails[0]['message'], 'PrivateSecretToken351' ), '#351 private email redacts sensitive text.' );

$revoke_page_grant( $private_page, $private_grant );
$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $private_page,
		'content'  => 'PostRevokeSecret351 for @reader.',
		'mentions' => array( array( 'type' => 'person', 'id' => 3 ) ),
	)
);
$post_revoke_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'reader@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 0 === count( $post_revoke_mails ), '#351 revoked recipient receives no private email.' );

wp_set_current_user( 3 );
$inbox_after_revoke = mcp_call( 'get-inbox' );
mcp_assert( ! in_array( $private_page, $inbox_after_revoke['visiblePageIds'] ?? array(), true ), '#351 revoked private page never appears in inbox.' );
mcp_assert( false === strpos( wp_json_encode( $inbox_after_revoke ), 'PostRevokeSecret351' ), '#351 revoked private alert never leaks in inbox.' );

// =========================================================================
// 5. Negative REST and MCP checks (self-only, invalid inputs, unauth/no-cap)
// =========================================================================
wp_set_current_user( 3 );
$before_denied = mcp_call( 'get-notification-preferences' );

// Cannot target another user or pass invalid keys/values.
mcp_denied( 'get-notification-preferences', array( 'userId' => 1 ), 400 );
mcp_denied( 'set-notification-preferences', array(), 400 );
mcp_denied( 'set-notification-preferences', array( 'mentions' => array() ), 400 );
mcp_denied( 'set-notification-preferences', array( 'userId' => 1, 'mentions' => array( 'inbox' => false ) ), 400 );
mcp_denied( 'set-notification-preferences', array( 'invites' => array( 'email' => false ) ), 400 );
mcp_denied( 'set-notification-preferences', array( 'mentions' => array( 'sms' => true ) ), 400 );
mcp_denied( 'set-notification-preferences', array( 'mentions' => array( 'email' => 'maybe' ) ), 400 );
mcp_denied( 'set-notification-preferences', array( 'replies' => array( 'inbox' => 2 ) ), 400 );

// Wrong HTTP verbs rejected.
mcp_assert( 405 === mcp_response( 'get-notification-preferences', array(), 'POST' )->get_status(), '#351 GET ability rejects POST.' );
mcp_assert( 405 === mcp_response( 'set-notification-preferences', array(), 'GET' )->get_status(), '#351 set ability rejects GET.' );

// Direct REST self-only and strict boolean guards reject userId overrides and string/int booleans.
$rest_bad_get = new WP_REST_Request( 'GET', '/wp-mem/v1/notifications/preferences' );
$rest_bad_get->set_query_params( array( 'userId' => 1 ) );
mcp_assert( 400 === rest_do_request( $rest_bad_get )->get_status(), '#351 REST GET rejects userId override.' );

// Direct REST POST also rejects extraneous account selectors in query string (#351 alignment with #347).
foreach ( array( 'userId', 'user_id', 'accountId' ) as $selector_key ) {
	$rest_bad_post_q = new WP_REST_Request( 'POST', '/wp-mem/v1/notifications/preferences' );
	$rest_bad_post_q->set_query_params( array( $selector_key => 1 ) );
	$rest_bad_post_q->set_header( 'Content-Type', 'application/json' );
	$rest_bad_post_q->set_body( wp_json_encode( array( 'mentions' => array( 'email' => false ) ) ) );
	mcp_assert( 400 === rest_do_request( $rest_bad_post_q )->get_status(), "#351 REST POST rejects query selector $selector_key." );
}

$rest_bad_account_get = new WP_REST_Request( 'GET', '/wp-mem/v1/account' );
$rest_bad_account_get->set_query_params( array( 'userId' => 1 ) );
mcp_assert( 400 === rest_do_request( $rest_bad_account_get )->get_status(), '#351/#347 REST GET /account rejects userId selector.' );

foreach (
	array(
		array( 'mentions' => array( 'email' => 'false' ) ),
		array( 'replies' => array( 'inbox' => 0 ) ),
	) as $bad_rest_body
) {
	$rest_bad_post = new WP_REST_Request( 'POST', '/wp-mem/v1/notifications/preferences' );
	$rest_bad_post->set_header( 'Content-Type', 'application/json' );
	$rest_bad_post->set_body( wp_json_encode( $bad_rest_body ) );
	mcp_assert( 400 === rest_do_request( $rest_bad_post )->get_status(), '#351 REST POST rejects non-boolean channel value.' );
}

// Failed writes leave stored preferences unchanged.
$after_denied = mcp_call( 'get-notification-preferences' );
mcp_assert( $before_denied['preferences'] === $after_denied['preferences'], '#351 rejected inputs do not modify preferences.' );

// =========================================================================
// 6. Top-level mention vs threaded reply for page author, explicit pageOwner,
//    real boolean + core schema boolean-string conversion (#351)
// =========================================================================
wp_set_current_user( 2 ); // editor owns the page.
$author_page = $create_page( 'Author Classification 351', 'Top-level mention vs reply check.', array( 'post_author' => 2 ) );
delete_user_option( 2, 'wp_mem_inbox' );

// Real boolean update via ability: mentions -> inbox only (email=false); replies -> email only (inbox=false); pageOwner -> enabled.
$author_prefs = mcp_call(
	'set-notification-preferences',
	array(
		'mentions'  => array( 'inbox' => true, 'email' => false ),
		'replies'   => array( 'inbox' => false, 'email' => true ),
		'pageOwner' => array( 'inbox' => true, 'email' => true ),
	)
);
mcp_assert(
	false === $author_prefs['preferences']['mentions']['email']
		&& true === $author_prefs['preferences']['replies']['email']
		&& true === ( $author_prefs['pageOwner']['email'] ?? null ),
	'#351 author real-boolean preferences persisted including explicit pageOwner.'
);

// Documented WordPress core Abilities schema boolean-string conversion ("false" -> false) on Abilities REST / MCP.
$bool_str_res = mcp_call(
	'set-notification-preferences',
	array(
		'mentions' => array( 'email' => 'false' ),
	)
);
mcp_assert(
	false === ( $bool_str_res['preferences']['mentions']['email'] ?? null ),
	'#351 WordPress core schema validation normalizes boolean string "false" to false on Abilities REST/MCP.'
);

// A) Top-level comment mentioning page author (editor): NO parent comment -> 1 mention in inbox, 0 emails (never "New reply").
$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $author_page,
		'content'  => 'Top-level mention for @editor without parent.',
		'mentions' => array( array( 'type' => 'person', 'id' => 2 ) ),
	)
);
$top_mention_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 0 === count( $top_mention_mails ), '#351 top-level mention of page author with mentions.email=false sends ZERO emails (no New reply fallback).' );
wp_set_current_user( 2 );
$author_inbox_top = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $author_inbox_top['items'] ?? array() ) && false !== strpos( (string) $author_inbox_top['items'][0]['message'], 'mentioned you' ), '#351 top-level mention still delivers to enabled mentions.inbox.' );

// B) Top-level comment WITHOUT mentioning page author -> explicit pageOwner delivers "New comment" (not "New reply").
$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'  => $author_page,
		'content' => 'Unmentioned comment on author page.',
	)
);
$owner_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $owner_mails ) && false !== strpos( (string) $owner_mails[0]['subject'], 'New comment' ), '#351 unmentioned comment notifies page author via explicit pageOwner as New comment.' );

// Opt out of pageOwner.email immediately -> next unmentioned comment sends 0 emails.
wp_set_current_user( 2 );
$owner_off = mcp_call( 'set-notification-preferences', array( 'pageOwner' => array( 'email' => false ) ) );
mcp_assert( false === ( $owner_off['pageOwner']['email'] ?? null ), '#351 pageOwner email opt-out takes effect immediately.' );

$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'  => $author_page,
		'content' => 'Second unmentioned comment after pageOwner email opt-out.',
	)
);
$owner_off_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 0 === count( $owner_off_mails ), '#351 opted-out pageOwner receives zero emails for unmentioned comment.' );

// C) Editor starts a real thread, then admin replies mentioning editor -> genuine overlap: inbox=mention, email=New reply.
wp_set_current_user( 2 );
$editor_thread = mcp_call(
	'add-comment',
	array(
		'pageId'  => $author_page,
		'content' => 'Editor starts a real comment thread.',
	)
);
$editor_root_id = (int) ( $editor_thread['commentId'] ?? 0 );
$mail_cursor    = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $author_page,
		'parentId' => $editor_root_id,
		'content'  => 'Real threaded reply mentioning @editor.',
		'mentions' => array( array( 'type' => 'person', 'id' => 2 ) ),
	)
);
$thread_reply_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 1 === count( $thread_reply_mails ) && false !== strpos( (string) $thread_reply_mails[0]['subject'], 'New reply' ), '#351 real threaded reply still delivers New reply email via enabled replies.email.' );
mcp_assert( false !== strpos( (string) $thread_reply_mails[0]['message'], 'wp_mem_scope=comment' ), '#351/#69 reply email links to authorized comment thread.' );

// Restore editor defaults before #419 replay checks.
wp_set_current_user( 2 );
mcp_call(
	'set-notification-preferences',
	array(
		'mentions'  => array( 'inbox' => true, 'email' => true ),
		'replies'   => array( 'inbox' => true, 'email' => true ),
		'pageOwner' => array( 'inbox' => true, 'email' => true ),
	)
);

// =========================================================================
// 7. Existing 0.0.9 options without pageOwner inherit each saved reply channel
//    across partial saves, overrides, fresh defaults, isolation, and revocation (#419)
// =========================================================================
$fresh419_uid = wp_insert_user(
	array(
		'user_login' => 'fresh419',
		'user_email' => 'fresh419@example.test',
		'user_pass'  => 'TestPass419!@#',
		'role'       => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $fresh419_uid ) && $fresh419_uid > 0, '#419 fresh subscriber fixture created.' );

wp_set_current_user( $fresh419_uid );
$fresh419_initial = mcp_call( 'get-notification-preferences' );
mcp_assert(
	true === ( $fresh419_initial['pageOwner']['inbox'] ?? null )
		&& true === ( $fresh419_initial['pageOwner']['email'] ?? null ),
	'#419 fresh account defaults both pageOwner channels to enabled.'
);
// Partial update of replies on a fresh account must retain fresh pageOwner defaults.
$fresh419_after_replies = mcp_call(
	'set-notification-preferences',
	array(
		'replies' => array( 'inbox' => false, 'email' => false ),
	)
);
mcp_assert(
	true === ( $fresh419_after_replies['pageOwner']['inbox'] ?? null )
		&& true === ( $fresh419_after_replies['pageOwner']['email'] ?? null ),
	'#419 fresh account retains pageOwner defaults after disabling replies.'
);
// Cross-account write is rejected and leaves editor untouched.
mcp_denied( 'set-notification-preferences', array( 'userId' => 2, 'pageOwner' => array( 'email' => false ) ), 400 );

foreach (
	array(
		'00' => array( 'inbox' => false, 'email' => false ),
		'01' => array( 'inbox' => false, 'email' => true ),
		'10' => array( 'inbox' => true, 'email' => false ),
		'11' => array( 'inbox' => true, 'email' => true ),
	) as $combo => $legacy_replies
) {
	$legacy_009 = array(
		'mentions' => array( 'inbox' => false, 'email' => false ),
		'replies'  => $legacy_replies,
	);
	update_user_option( 2, 'wp_mem_notification_preferences', $legacy_009, false );

	wp_set_current_user( 2 );
	$read_009 = mcp_call( 'get-notification-preferences' );
	mcp_assert(
		$legacy_replies['inbox'] === ( $read_009['pageOwner']['inbox'] ?? null )
			&& $legacy_replies['email'] === ( $read_009['pageOwner']['email'] ?? null ),
		"#419 0.0.9 option {$combo} inherits saved reply channels into pageOwner on read."
	);

	foreach ( array( 'publish', 'private' ) as $page_status ) {
		wp_set_current_user( 1 );
		$legacy_page = $create_page(
			"Legacy 009 {$combo} {$page_status} 419",
			'Authored by editor for #419.',
			array(
				'post_status' => $page_status,
				'post_author' => 2,
			)
		);
		delete_user_option( 2, 'wp_mem_inbox' );
		$mail_cursor = count( $read_mail() );
		$marker      = "Legacy419Marker{$combo}{$page_status}";
		mcp_call(
			'add-comment',
			array(
				'pageId'  => $legacy_page,
				'content' => $marker,
			)
		);
		wp_set_current_user( 2 );
		$inbox_009 = mcp_call( 'get-inbox' );
		$mails_009 = array_values(
			array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
		);
		mcp_assert(
			( $legacy_replies['inbox'] ? 1 : 0 ) === count( $inbox_009['items'] ?? array() ),
			"#419 0.0.9 {$combo} ({$page_status}) honors inherited pageOwner.inbox."
		);
		mcp_assert(
			( $legacy_replies['email'] ? 1 : 0 ) === count( $mails_009 ),
			"#419 0.0.9 {$combo} ({$page_status}) honors inherited pageOwner.email."
		);
		if ( 'private' === $page_status && ! empty( $mails_009 ) ) {
			mcp_assert(
				false === strpos( (string) $mails_009[0]['message'], $marker ),
				"#419 0.0.9 {$combo} private email redacts comment body."
			);
		}
	}

	// Unrelated partial save preserves inherited pageOwner channels on write and readback.
	wp_set_current_user( 2 );
	$partial_009 = mcp_call( 'set-notification-preferences', array( 'mentions' => array( 'inbox' => true ) ) );
	$reload_009  = mcp_call( 'get-notification-preferences' );
	mcp_assert(
		$legacy_replies['inbox'] === ( $partial_009['pageOwner']['inbox'] ?? null )
			&& $legacy_replies['email'] === ( $partial_009['pageOwner']['email'] ?? null )
			&& $legacy_replies['inbox'] === ( $reload_009['pageOwner']['inbox'] ?? null )
			&& $legacy_replies['email'] === ( $reload_009['pageOwner']['email'] ?? null ),
		"#419 0.0.9 {$combo} preserves inherited pageOwner across unrelated partial save and reload."
	);
}

// Re-enabling replies on a 0.0.9 00 opt-out never silently turns pageOwner on, while explicit overrides win per channel.
update_user_option(
	2,
	'wp_mem_notification_preferences',
	array(
		'mentions' => array( 'inbox' => false, 'email' => false ),
		'replies'  => array( 'inbox' => false, 'email' => false ),
	),
	false
);
wp_set_current_user( 2 );
$after_replies_on = mcp_call( 'set-notification-preferences', array( 'replies' => array( 'inbox' => true, 'email' => true ) ) );
mcp_assert(
	false === ( $after_replies_on['pageOwner']['inbox'] ?? null )
		&& false === ( $after_replies_on['pageOwner']['email'] ?? null ),
	'#419 re-enabling replies on a 0.0.9 opt-out never silently enables pageOwner.'
);

// Single-channel explicit override on a 0.0.9 00 option updates only that channel.
update_user_option(
	2,
	'wp_mem_notification_preferences',
	array(
		'mentions' => array( 'inbox' => true, 'email' => false ),
		'replies'  => array( 'inbox' => false, 'email' => false ),
	),
	false
);
$single_override = mcp_call( 'set-notification-preferences', array( 'pageOwner' => array( 'email' => true ) ) );
mcp_assert(
	false === ( $single_override['pageOwner']['inbox'] ?? null )
		&& true === ( $single_override['pageOwner']['email'] ?? null ),
	'#419 explicit single-channel pageOwner override wins while preserving inherited opt-out on the other channel.'
);

// Explicit pageOwner override governs delivery without affecting another account (fresh419).
$override_page = $create_page( 'Explicit Override 419', 'Override check.', array( 'post_author' => 2 ) );
delete_user_option( 2, 'wp_mem_inbox' );
$mail_cursor = count( $read_mail() );
wp_set_current_user( 1 );
mcp_call( 'add-comment', array( 'pageId' => $override_page, 'content' => 'OverrideUnmentioned419' ) );
wp_set_current_user( 2 );
$override_inbox = mcp_call( 'get-inbox' );
$override_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'editor@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 0 === count( $override_inbox['items'] ?? array() ) && 1 === count( $override_mails ), '#419 explicit pageOwner override delivers only email and skips inbox.' );

wp_set_current_user( $fresh419_uid );
$fresh419_isolated = mcp_call( 'get-notification-preferences' );
mcp_assert(
	true === ( $fresh419_isolated['pageOwner']['inbox'] ?? null )
		&& true === ( $fresh419_isolated['pageOwner']['email'] ?? null ),
	'#419 second account preferences stay isolated from editor updates.'
);

// Revocation on a private page suppresses both inbox and email for pageOwner/mention/reply.
$revoked_author_uid = wp_insert_user(
	array(
		'user_login' => 'revokedauthor419',
		'user_email' => 'revokedauthor419@example.test',
		'user_pass'  => 'TestPass419!@#',
		'role'       => 'author',
	)
);
mcp_assert( ! is_wp_error( $revoked_author_uid ) && $revoked_author_uid > 0, '#419 author fixture created.' );
wp_set_current_user( 1 );
$revoked_private_page = $create_page(
	'Revoked Author Private 419',
	'Restricted body.',
	array(
		'post_status' => 'private',
		'post_author' => $revoked_author_uid,
	)
);
$revoked_author_obj = get_user_by( 'id', $revoked_author_uid );
$revoked_author_obj->set_role( '' );
delete_user_option( $revoked_author_uid, 'wp_mem_inbox' );
$mail_cursor = count( $read_mail() );
mcp_call(
	'add-comment',
	array(
		'pageId'   => $revoked_private_page,
		'content'  => 'RevokedAuthorPrivateSecret419',
		'mentions' => array( array( 'type' => 'person', 'id' => $revoked_author_uid ) ),
	)
);
mcp_call(
	'add-comment',
	array(
		'pageId'  => $revoked_private_page,
		'content' => 'RevokedAuthorUnmentioned419',
	)
);
$revoked_author_mails = array_values(
	array_filter( array_slice( $read_mail(), $mail_cursor ), static fn( $m ) => 'revokedauthor419@example.test' === ( $m['to'] ?? '' ) )
);
mcp_assert( 0 === count( $revoked_author_mails ), '#419 revoked private page author receives zero emails.' );
$revoked_author_inbox = get_user_option( 'wp_mem_inbox', $revoked_author_uid );
mcp_assert( empty( $revoked_author_inbox ), '#419 revoked private page author receives zero inbox items.' );

// Restore editor defaults for remaining negative tests.
wp_set_current_user( 2 );
mcp_call(
	'set-notification-preferences',
	array(
		'mentions'  => array( 'inbox' => true, 'email' => true ),
		'replies'   => array( 'inbox' => true, 'email' => true ),
		'pageOwner' => array( 'inbox' => true, 'email' => true ),
	)
);
wp_set_current_user( 3 );

// User without read capability is denied (403) on Abilities REST, plugin REST, and MCP server.
$nocap_uid = wp_insert_user(
	array(
		'user_login' => 'nocap351',
		'user_email' => 'nocap351@example.test',
		'user_pass'  => 'TestPass351!@#',
		'role'       => '',
	)
);
mcp_assert( ! is_wp_error( $nocap_uid ) && $nocap_uid > 0, '#351 no-capability fixture user created.' );
wp_set_current_user( $nocap_uid );
mcp_assert( 403 === mcp_response( 'get-notification-preferences', array() )->get_status(), '#351 no-cap user denied get-notification-preferences.' );
mcp_assert( 403 === mcp_response( 'set-notification-preferences', array( 'mentions' => array( 'email' => false ) ) )->get_status(), '#351 no-cap user denied set-notification-preferences.' );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/notifications/preferences' ) )->get_status(), '#351 no-cap user denied plugin REST GET.' );
if ( function_exists( 'mcp_adapter_execute' ) ) {
	$nocap_mcp = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
	$nocap_mcp->set_header( 'Content-Type', 'application/json' );
	$nocap_mcp->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => (object) array() ) ) );
	mcp_assert( 403 === rest_do_request( $nocap_mcp )->get_status(), '#351 no-cap user denied MCP server access.' );
}

// Anonymous caller is denied (401).
wp_set_current_user( 0 );
mcp_denied( 'get-notification-preferences', array(), 401 );
mcp_denied( 'set-notification-preferences', array( 'mentions' => array( 'email' => false ) ), 401 );

wp_set_current_user( 1 );
mcp_feature( 351 );
