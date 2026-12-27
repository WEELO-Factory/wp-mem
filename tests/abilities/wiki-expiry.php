<?php
/**
 * Abilities REST & local MCP adapter tests for verification expiry and reminders (#499, #38).
 *
 * Covers discovery, opt-in expiry, site-timezone formatting, read-side effective Needs review
 * before cron runs, credited post_author delivery and reassignment, deduplicated late/repeated
 * cron execution, #351 pageOwner opt-outs, site settings, private-page email redaction,
 * revocation, obsolete work cleanup, renewal, and invalid/unauthorized rejections.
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

$run_due_expiry_cron = static function ( int $now ): int {
	$crons = _get_cron_array();
	$ran   = 0;
	if ( ! is_array( $crons ) ) {
		return 0;
	}
	foreach ( $crons as $timestamp => $hooks ) {
		if ( (int) $timestamp > $now || ! is_array( $hooks ) || empty( $hooks[ WP_MEM_WIKI_EXPIRY_CRON_HOOK ] ) ) {
			continue;
		}
		foreach ( $hooks[ WP_MEM_WIKI_EXPIRY_CRON_HOOK ] as $event ) {
			$args = is_array( $event ) && isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
			wp_unschedule_event( (int) $timestamp, WP_MEM_WIKI_EXPIRY_CRON_HOOK, $args );
			wp_mem_wiki_expiry_handle_cron( (int) ( $args[0] ?? 0 ), (string) ( $args[1] ?? '' ) );
			++$ran;
		}
	}
	return $ran;
};

// Configure non-UTC site timezone and deterministic clock.
$previous_tz = get_option( 'timezone_string', '' );
update_option( 'timezone_string', 'America/New_York' );

$clock_now = strtotime( '2026-07-01T14:00:00Z' ); // 10:00 AM America/New_York (EDT)
$clock_cb  = static function () use ( &$clock_now ): int {
	return $clock_now;
};
add_filter( 'wp_mem_wiki_expiry_now', $clock_cb );

wp_set_current_user( 1 );

// 1. Discovery & schema checks on local MCP adapter.
if ( function_exists( 'mcp_adapter_tool' ) ) {
	$discovered = array_column( mcp_adapter_tool( 'discover-abilities' )['abilities'] ?? array(), 'name' );
	mcp_assert(
		in_array( 'wp-mem/review-wiki-page', $discovered, true )
			&& in_array( 'wp-mem/get-wiki-index', $discovered, true )
			&& in_array( 'wp-mem/get-document', $discovered, true )
			&& in_array( 'wp-mem/get-inbox', $discovered, true ),
		'#38 (#499) MCP discovery exposes review-wiki-page, get-wiki-index, get-document, and get-inbox.'
	);
	$info = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => 'wp-mem/review-wiki-page' ) );
	mcp_assert(
		isset( $info['input_schema']['properties']['expiresAt'] ),
		'#38 (#499) review-wiki-page input schema exposes expiresAt.'
	);
	$index_info  = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => 'wp-mem/get-wiki-index' ) );
	$index_props = $index_info['output_schema']['properties'];
	$entry_props = $index_props['sections']['additionalProperties']['items']['properties'] ?? array();
	mcp_assert(
		isset( $entry_props['reviewExpiresAt'], $entry_props['reviewExpiresAtLocal'], $entry_props['reviewExpired'] )
		&& $entry_props === $index_props['items']['items']['properties'],
		'#38 (#499) custom sections and inventory rows expose the same expiry fields.'
	);
}

// Create dedicated author (alice499) and reassignment target (dave499).
$alice_id = wp_insert_user(
	array(
		'user_login'   => 'alice499',
		'user_email'   => 'alice499@example.test',
		'user_pass'    => wp_generate_password( 20, true ),
		'display_name' => 'Alice Author',
		'role'         => 'editor',
	)
);
$dave_id = wp_insert_user(
	array(
		'user_login'   => 'dave499',
		'user_email'   => 'dave499@example.test',
		'user_pass'    => wp_generate_password( 20, true ),
		'display_name' => 'Dave Owner',
		'role'         => 'editor',
	)
);
mcp_assert( ! is_wp_error( $alice_id ) && ! is_wp_error( $dave_id ), '#38 (#499) created test authors.' );

$wiki_root_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Expiry Wiki Root 499',
		'post_content'  => '<p>Root.</p>',
		'post_author'   => 1,
		'wp_mem_public' => true,
	),
	true
);
mcp_assert( ! is_wp_error( $wiki_root_id ), '#38 (#499) created wiki root.' );
mcp_call( 'set-wiki-root', array( 'rootPageId' => $wiki_root_id ) );

// Alice drafts a page; admin (another user) publishes it — Alice stays credited post_author.
wp_set_current_user( $alice_id );
$runbook_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'On-Call Runbook 499',
		'post_content' => '<p>Escalation steps.</p>',
		'post_parent'  => $wiki_root_id,
		'post_author'  => $alice_id,
	),
	true
);
wp_set_current_user( 1 );
wp_update_post(
	array(
		'ID'            => $runbook_id,
		'post_status'   => 'publish',
		'wp_mem_public' => true,
	)
);
mcp_assert( (int) get_post( $runbook_id )->post_author === $alice_id, '#38 (#499) publishing by another user preserves Alice as post_author.' );

// Also create an indefinite verified page.
$indefinite_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Indefinite Charter 499',
		'post_content'  => '<p>Timeless principles.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
$indef_res = mcp_call(
	'review-wiki-page',
	array(
		'pageId'   => $indefinite_id,
		'status'   => 'verified',
		'note'     => 'Always valid',
		'category' => 'policy',
	)
);
mcp_assert( 'verified' === $indef_res['page']['reviewStatus'] && null === $indef_res['page']['reviewExpiresAt'], '#38 (#499) omitted expiresAt creates indefinite verification.' );

// 2. Verify runbook with a site-local future deadline (2026-07-02 12:00 America/New_York = 2026-07-02T16:00:00Z).
$verified_res = mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $runbook_id,
		'status'    => 'verified',
		'note'      => 'Checked Q3 rotation',
		'category'  => 'guide',
		'expiresAt' => '2026-07-02T12:00',
	)
);
mcp_assert( 'verified' === $verified_res['page']['reviewStatus'], '#38 (#499) verified before expiry.' );
mcp_assert( '2026-07-02T16:00:00Z' === $verified_res['page']['reviewExpiresAt'], '#38 (#499) site-local deadline stored as canonical UTC ISO 8601. Got: ' . wp_json_encode( $verified_res['page'] ) );
mcp_assert( str_contains( (string) $verified_res['page']['reviewExpiresAtLocal'], 'America/New_York' ), '#38 (#499) deadline formatted in site time zone.' );
mcp_assert( false === $verified_res['page']['reviewExpired'], '#38 (#499) reviewExpired is false before deadline.' );

$doc_before = mcp_call( 'get-document', array( 'pageId' => $runbook_id ) );
mcp_assert( 'verified' === ( $doc_before['wiki']['reviewStatus'] ?? null ), '#38 (#499) get-document shows verified before expiry.' );
mcp_assert( '2026-07-02T16:00:00Z' === ( $doc_before['wiki']['reviewExpiresAt'] ?? null ), '#38 (#499) get-document exposes reviewExpiresAt.' );

// 3. Reject invalid, past, needs_review-with-expiry, and unauthorized writes without disturbing verification.
mcp_denied( 'review-wiki-page', array( 'pageId' => $runbook_id, 'status' => 'verified', 'expiresAt' => '2026-02-30' ), 400 );
mcp_denied( 'review-wiki-page', array( 'pageId' => $runbook_id, 'status' => 'verified', 'expiresAt' => '2027-03-14T02:30' ), 400 );
mcp_denied( 'review-wiki-page', array( 'pageId' => $runbook_id, 'status' => 'verified', 'expiresAt' => '2026-07-01T13:59:59Z' ), 400 );
mcp_denied( 'review-wiki-page', array( 'pageId' => $runbook_id, 'status' => 'verified', 'expiresAt' => '2026-07-01T14:00:00Z' ), 400 );
mcp_denied( 'review-wiki-page', array( 'pageId' => $runbook_id, 'status' => 'needs_review', 'expiresAt' => '2026-07-05T12:00:00Z' ), 400 );

wp_set_current_user( 3 ); // reader
mcp_denied( 'review-wiki-page', array( 'pageId' => $runbook_id, 'status' => 'verified', 'expiresAt' => '2026-07-09T12:00:00Z' ), 403 );
wp_set_current_user( 1 );

$doc_undisturbed = mcp_call( 'get-document', array( 'pageId' => $runbook_id ) );
mcp_assert(
	'verified' === $doc_undisturbed['wiki']['reviewStatus']
		&& '2026-07-02T16:00:00Z' === $doc_undisturbed['wiki']['reviewExpiresAt']
		&& 'Checked Q3 rotation' === $doc_undisturbed['wiki']['reviewNote'],
	'#38 (#499) rejected writes leave existing verification completely undisturbed.'
);

// 4. Advance clock to exact expiry (without running cron) — effective status flips immediately.
$token_v1  = (string) get_post_meta( $runbook_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$clock_now = strtotime( '2026-07-02T16:00:00Z' );

$doc_due = mcp_call( 'get-document', array( 'pageId' => $runbook_id ) );
mcp_assert( 'needs_review' === $doc_due['wiki']['reviewStatus'], '#38 (#499) get-document immediately shows needs_review at expiry even before cron runs.' );
mcp_assert( true === $doc_due['wiki']['reviewExpired'] && 'expired' === $doc_due['wiki']['reviewStatusReason'], '#38 (#499) get-document marks reviewExpired=true.' );
mcp_assert( 'Checked Q3 rotation' === $doc_due['wiki']['reviewNote'] && 1 === $doc_due['wiki']['reviewedBy'], '#38 (#499) last human review stays visible after expiry.' );

$idx_all   = mcp_call( 'get-wiki-index' );
$idx_needs = mcp_call( 'get-wiki-index', array( 'reviewStatus' => 'needs_review' ) );
$idx_ver   = mcp_call( 'get-wiki-index', array( 'reviewStatus' => 'verified' ) );
mcp_assert( 1 === $idx_all['countsByStatus']['verified'] && 1 === $idx_all['countsByStatus']['needs_review'], '#38 (#499) wiki totals reflect expired page immediately while indefinite stays verified.' );
mcp_assert( 1 === $idx_needs['totalPages'] && $runbook_id === $idx_needs['sections']['guides'][0]['id'], '#38 (#499) needs_review filter includes expired page.' );
mcp_assert( 1 === $idx_ver['totalPages'] && $indefinite_id === $idx_ver['sections']['policies'][0]['id'], '#38 (#499) verified filter excludes expired page.' );
$inventory = mcp_call( 'get-wiki-index', array( 'view' => 'all_pages', 'reviewStatus' => 'needs_review' ) );
mcp_assert(
	array( $runbook_id ) === array_column( $inventory['items'], 'id' )
	&& $inventory['items'][0]['reviewExpired']
	&& $alice_id === $inventory['items'][0]['ownerId']
	&& 1 === $inventory['items'][0]['reviewedBy']
	&& '2026-07-02T16:00:00Z' === $inventory['items'][0]['reviewExpiresAt'],
	'#38 (#499) All pages filters by effective status and preserves the deadline, owner and reviewer.'
);

// 5. Reassign authorship to Dave before delivery, run late cron + duplicate run.
wp_update_post( array( 'ID' => $runbook_id, 'post_author' => $dave_id ) );
$clock_now   = strtotime( '2026-07-02T18:30:00Z' ); // 2.5h late
$mail_before = count( $read_mail() );
$ran_count   = $run_due_expiry_cron( $clock_now );
mcp_assert( $ran_count >= 1, '#38 (#499) scheduled expiry cron event ran.' );

// Repeated execution must not send duplicates.
$dup_res = wp_mem_wiki_expiry_handle_cron( $runbook_id, $token_v1 );
mcp_assert( 'duplicate' === $dup_res['status'], '#38 (#499) repeated cron run is deduplicated.' );

// Dave receives exactly 1 Inbox item and 1 captured email; Alice (previous owner) receives neither.
wp_set_current_user( $dave_id );
$dave_inbox = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $dave_inbox['items'] ) && 1 === $dave_inbox['unread'], '#38 (#499) reassigned owner Dave receives 1 unread Inbox reminder.' );
mcp_assert( $runbook_id === (int) $dave_inbox['items'][0]['pageId'] && str_contains( $dave_inbox['items'][0]['message'], 'America/New_York' ), '#38 (#499) Inbox reminder links to page with site-timezone deadline.' );

wp_set_current_user( $alice_id );
$alice_inbox = mcp_call( 'get-inbox' );
mcp_assert( 0 === count( $alice_inbox['items'] ), '#38 (#499) previous owner Alice receives no Inbox reminder.' );

$new_mails  = array_slice( $read_mail(), $mail_before );
$dave_mails = array_values( array_filter( $new_mails, static fn( $m ) => 'dave499@example.test' === ( $m['to'] ?? '' ) ) );
$alice_mail = array_values( array_filter( $new_mails, static fn( $m ) => 'alice499@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 1 === count( $dave_mails ), '#38 (#499) reassigned owner Dave receives exactly 1 captured email.' );
mcp_assert( 0 === count( $alice_mail ), '#38 (#499) previous owner Alice receives 0 emails.' );
mcp_assert( str_contains( (string) ( $dave_mails[0]['message'] ?? '' ), '#/read/' . $runbook_id ), '#38 (#499) reminder email links to workspace reader.' );

// 6. Re-verify replaces deadline and resolves Dave's outstanding Inbox reminder.
wp_set_current_user( 1 );
$renewed = mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $runbook_id,
		'status'    => 'verified',
		'note'      => 'Renewed for Q4',
		'expiresAt' => '2026-08-01T12:00:00Z',
	)
);
mcp_assert( 'verified' === $renewed['page']['reviewStatus'] && '2026-08-01T12:00:00Z' === $renewed['page']['reviewExpiresAt'], '#38 (#499) re-verifying replaces deadline.' );
$obsolete_old_token = wp_mem_wiki_expiry_handle_cron( $runbook_id, $token_v1 );
mcp_assert( 'obsolete_token' === $obsolete_old_token['status'], '#38 (#499) old verification token is ignored after re-verification.' );

wp_set_current_user( $dave_id );
$dave_inbox_after = mcp_call( 'get-inbox' );
mcp_assert( 0 === count( $dave_inbox_after['items'] ) && 0 === $dave_inbox_after['unread'], '#38 (#499) re-verifying resolves Dave’s outstanding Inbox reminder.' );

// 7. Respect #351 pageOwner opt-outs and private-page email redaction.
mcp_call( 'set-notification-preferences', array( 'pageOwner' => array( 'inbox' => true, 'email' => false ) ) );
wp_set_current_user( 1 );
$optout_page_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Email Opt-Out Page 499',
		'post_content'  => '<p>Content.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $dave_id,
		'wp_mem_public' => true,
	),
	true
);
mcp_call( 'review-wiki-page', array( 'pageId' => $optout_page_id, 'status' => 'verified', 'category' => 'policy', 'expiresAt' => '2026-07-03T12:00:00Z' ) );
$clock_now   = strtotime( '2026-07-03T12:00:00Z' );
$mail_before = count( $read_mail() );
$run_due_expiry_cron( $clock_now );
$optout_mails = array_values( array_filter( array_slice( $read_mail(), $mail_before ), static fn( $m ) => 'dave499@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 0 === count( $optout_mails ), '#38 (#499) pageOwner email opt-out suppresses expiry reminder email.' );

wp_set_current_user( $dave_id );
$dave_optout_inbox = mcp_call( 'get-inbox' );
mcp_assert( 1 === count( $dave_optout_inbox['items'] ) && $optout_page_id === (int) $dave_optout_inbox['items'][0]['pageId'], '#38 (#499) Inbox channel still delivers when only email is opted out.' );

// Private page email must not reveal title; revoking read access prevents delivery.
wp_set_current_user( 1 );
$private_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Confidential Salary Plan 499',
		'post_content' => '<p>Secret.</p>',
		'post_parent'  => $wiki_root_id,
		'post_author'  => $alice_id,
	),
	true
);
mcp_call( 'review-wiki-page', array( 'pageId' => $private_page_id, 'status' => 'verified', 'category' => 'decision', 'expiresAt' => '2026-07-04T12:00:00Z' ) );
$clock_now   = strtotime( '2026-07-04T12:00:00Z' );
$mail_before = count( $read_mail() );
$run_due_expiry_cron( $clock_now );
$priv_mails = array_values( array_filter( array_slice( $read_mail(), $mail_before ), static fn( $m ) => 'alice499@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 1 === count( $priv_mails ), '#38 (#499) private page owner with access receives reminder email.' );
mcp_assert(
	! str_contains( (string) ( $priv_mails[0]['subject'] ?? '' ), 'Confidential Salary Plan 499' )
		&& ! str_contains( (string) ( $priv_mails[0]['message'] ?? '' ), 'Confidential Salary Plan 499' ),
	'#38 (#499) private page expiry email does not disclose restricted title.'
);

// Revoked access: remove read capability from a draft page's author -> denied at delivery time.
$revoked_uid = wp_insert_user(
	array(
		'user_login'   => 'revoked499',
		'user_email'   => 'revoked499@example.test',
		'user_pass'    => wp_generate_password( 20, true ),
		'display_name' => 'Revoked Owner',
		'role'         => 'subscriber',
	)
);
$draft_revoked_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Inaccessible Draft 499',
		'post_content' => '<p>Draft.</p>',
		'post_parent'  => $wiki_root_id,
		'post_author'  => $revoked_uid,
	),
	true
);
mcp_call( 'review-wiki-page', array( 'pageId' => $draft_revoked_id, 'status' => 'verified', 'category' => 'guide', 'expiresAt' => '2026-07-05T12:00:00Z' ) );
$revoked_tok = (string) get_post_meta( $draft_revoked_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$clock_now   = strtotime( '2026-07-05T12:00:00Z' );
$mail_before = count( $read_mail() );
$revoked_res = wp_mem_wiki_expiry_handle_cron( $draft_revoked_id, $revoked_tok );
mcp_assert( 'access_denied' === $revoked_res['status'], '#38 (#499) inaccessible draft owner is denied reminder delivery.' );
mcp_assert( 0 === count( array_slice( $read_mail(), $mail_before ) ), '#38 (#499) denied owner receives 0 emails.' );
wp_set_current_user( $revoked_uid );
$revoked_inbox = mcp_call( 'get-inbox' );
mcp_assert( 0 === count( $revoked_inbox['items'] ), '#38 (#499) denied owner receives 0 Inbox items.' );

// 8. Obsolete work ignored after trash and manual status change.
wp_set_current_user( 1 );
$trash_page_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Trash Me 499',
		'post_content'  => '<p>Temp.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
mcp_call( 'review-wiki-page', array( 'pageId' => $trash_page_id, 'status' => 'verified', 'category' => 'guide', 'expiresAt' => '2026-07-06T12:00:00Z' ) );
$trash_tok = (string) get_post_meta( $trash_page_id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
mcp_call( 'trash-page', array( 'pageId' => $trash_page_id ) );
$clock_now = strtotime( '2026-07-06T12:00:00Z' );
mcp_assert( 'obsolete_post' === wp_mem_wiki_expiry_handle_cron( $trash_page_id, $trash_tok )['status'], '#38 (#499) trashed page ignores obsolete expiry job.' );

// 9. Real WordPress regression: overlapping cron jobs interleaved via core's add_post_meta
// action (and pre-claim clock hook) produce strictly ONE DB-backed winner, ONE Inbox item,
// and ONE captured email, and an obsolete job cannot interfere with a renewed verification.
wp_set_current_user( 1 );
delete_user_option( $alice_id, 'wp_mem_inbox' );
$clock_now   = strtotime( '2026-07-10T10:00:00Z' );
$race_page   = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Concurrent Race Page 499',
		'post_content'  => '<p>Race check.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $race_page,
		'status'    => 'verified',
		'note'      => 'Race baseline',
		'category'  => 'guide',
		'expiresAt' => '2026-07-11T10:00:00Z',
	)
);
$race_token_v1 = (string) get_post_meta( $race_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$clock_now     = strtotime( '2026-07-11T10:00:00Z' );

// Interleave #1: trigger overlapping execution inside core's `add_post_meta` action before the first postmeta INSERT.
$mail_before_race    = count( $read_mail() );
$interleaved_called  = false;
$interleaved_result  = null;
$add_meta_interleave = static function ( $object_id, $meta_key ) use ( $race_page, $race_token_v1, &$interleaved_called, &$interleaved_result ) {
	if ( ! $interleaved_called && (int) $object_id === (int) $race_page && WP_MEM_WIKI_META_REMINDER_SENT_TOKEN === $meta_key ) {
		$interleaved_called = true;
		$interleaved_result = wp_mem_wiki_expiry_handle_cron( $race_page, $race_token_v1 );
	}
};
add_action( 'add_post_meta', $add_meta_interleave, 10, 2 );
$race_first_result = wp_mem_wiki_expiry_handle_cron( $race_page, $race_token_v1 );
remove_action( 'add_post_meta', $add_meta_interleave, 10 );

mcp_assert( true === $interleaved_called, '#38 (#499) add_post_meta interleaving hook fired before postmeta insert.' );
mcp_assert( 'delivered' === $race_first_result['status'], '#38 (#499) first concurrent worker wins DB claim and delivers.' );
mcp_assert( 'duplicate' === ( $interleaved_result['status'] ?? '' ), '#38 (#499) overlapping worker interleaved on add_post_meta is rejected as duplicate.' );

$race_mails = array_values( array_filter( array_slice( $read_mail(), $mail_before_race ), static fn( $m ) => 'alice499@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 1 === count( $race_mails ), '#38 (#499) overlapping cron jobs send strictly 1 captured email.' );

wp_set_current_user( $alice_id );
$alice_race_inbox = mcp_call( 'get-inbox' );
$alice_race_items = array_values( array_filter( $alice_race_inbox['items'], static fn( $item ) => (int) ( $item['pageId'] ?? 0 ) === $race_page ) );
mcp_assert( 1 === count( $alice_race_items ), '#38 (#499) overlapping cron jobs create strictly 1 Inbox reminder.' );

// Interleave #2: simulate two jobs both passing pre-claim checks concurrently via wp_mem_wiki_expiry_now.
wp_set_current_user( 1 );
delete_user_option( $alice_id, 'wp_mem_inbox' );
$race_page_2 = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Pre-Claim Overlap Page 499',
		'post_content'  => '<p>Pre-claim overlap.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $race_page_2,
		'status'    => 'verified',
		'category'  => 'policy',
		'expiresAt' => '2026-07-12T10:00:00Z',
	)
);
$race2_tok         = (string) get_post_meta( $race_page_2, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$clock_now         = strtotime( '2026-07-12T10:00:00Z' );
$mail_before_race2 = count( $read_mail() );
$pre_claim_ran     = false;
$pre_claim_inner   = null;
$pre_claim_hook    = static function ( $now ) use ( $race_page_2, $race2_tok, &$pre_claim_ran, &$pre_claim_inner ) {
	if ( ! $pre_claim_ran ) {
		$pre_claim_ran   = true;
		$pre_claim_inner = wp_mem_wiki_expiry_handle_cron( $race_page_2, $race2_tok );
	}
	return $now;
};
add_filter( 'wp_mem_wiki_expiry_now', $pre_claim_hook, 20 );
$pre_claim_outer = wp_mem_wiki_expiry_handle_cron( $race_page_2, $race2_tok );
remove_filter( 'wp_mem_wiki_expiry_now', $pre_claim_hook, 20 );

mcp_assert(
	( 'delivered' === ( $pre_claim_inner['status'] ?? '' ) && 'duplicate' === $pre_claim_outer['status'] )
		|| ( 'delivered' === $pre_claim_outer['status'] && 'duplicate' === ( $pre_claim_inner['status'] ?? '' ) ),
	'#38 (#499) pre-claim overlapping executions elect strictly one DB-backed winner.'
);
$race2_mails = array_values( array_filter( array_slice( $read_mail(), $mail_before_race2 ), static fn( $m ) => 'alice499@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 1 === count( $race2_mails ), '#38 (#499) pre-claim overlapping jobs send strictly 1 captured email.' );
wp_set_current_user( $alice_id );
$alice_race2_inbox = mcp_call( 'get-inbox' );
$alice_race2_items = array_values( array_filter( $alice_race2_inbox['items'], static fn( $item ) => (int) ( $item['pageId'] ?? 0 ) === $race_page_2 ) );
mcp_assert( 1 === count( $alice_race2_items ), '#38 (#499) pre-claim overlapping jobs create strictly 1 Inbox reminder.' );

// Interleave #3: obsolete job racing right as a page is renewed must not deliver or interfere with the renewed verification.
wp_set_current_user( 1 );
delete_user_option( $alice_id, 'wp_mem_inbox' );
$renew_race_page = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Renew Race Page 499',
		'post_content'  => '<p>Renew race.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $renew_race_page,
		'status'    => 'verified',
		'category'  => 'guide',
		'expiresAt' => '2026-07-13T10:00:00Z',
	)
);
$old_tok           = (string) get_post_meta( $renew_race_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$clock_now         = strtotime( '2026-07-13T10:00:00Z' );
$mail_before_renew = count( $read_mail() );
$renewed_midflight = false;
$renew_tok_v2      = '';
$midflight_hook    = static function ( $now ) use ( $renew_race_page, &$renewed_midflight, &$renew_tok_v2 ) {
	if ( ! $renewed_midflight ) {
		$renewed_midflight = true;
		WP_Mem_Feature_38_Wiki::set_review_status( $renew_race_page, 'verified', 'Renewed midflight', 1, 'guide', '2026-07-20T10:00:00Z' );
		$renew_tok_v2 = (string) get_post_meta( $renew_race_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
	}
	return $now;
};
add_filter( 'wp_mem_wiki_expiry_now', $midflight_hook, 20 );
$obsolete_midflight = wp_mem_wiki_expiry_handle_cron( $renew_race_page, $old_tok );
remove_filter( 'wp_mem_wiki_expiry_now', $midflight_hook, 20 );

mcp_assert( 'obsolete_token' === $obsolete_midflight['status'], '#38 (#499) midflight renewal turns racing obsolete job into obsolete_token.' );
mcp_assert( '' !== $renew_tok_v2 && $renew_tok_v2 !== $old_tok, '#38 (#499) renewal rotated verification token.' );
mcp_assert( '' === (string) get_post_meta( $renew_race_page, WP_MEM_WIKI_META_REMINDER_SENT_TOKEN, true ), '#38 (#499) obsolete job did not write sent-token meta for renewed verification.' );
mcp_assert( 0 === count( array_slice( $read_mail(), $mail_before_renew ) ), '#38 (#499) obsolete job racing with renewal sends 0 emails.' );

// Renewed verification still fires cleanly once its new deadline arrives.
$clock_now = strtotime( '2026-07-20T10:00:00Z' );
$v2_run    = wp_mem_wiki_expiry_handle_cron( $renew_race_page, $renew_tok_v2 );
mcp_assert( 'delivered' === $v2_run['status'], '#38 (#499) renewed verification delivers cleanly after obsolete job aborted.' );
$v2_mails = array_values( array_filter( array_slice( $read_mail(), $mail_before_renew ), static fn( $m ) => 'alice499@example.test' === ( $m['to'] ?? '' ) ) );
mcp_assert( 1 === count( $v2_mails ), '#38 (#499) renewed verification delivers strictly 1 captured email.' );

// 10. Real WordPress REST regression: core POST /wp/v2/pages/<id> cannot bypass validation/scheduling
// by writing `_wp_mem_wiki_review_expires_at` directly; valid review, deadline, token, and cron stay intact.
wp_set_current_user( 1 );
$clock_now    = strtotime( '2026-07-21T10:00:00Z' );
$bypass_page  = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Core REST Bypass Guard 499',
		'post_content'  => '<p>Original content.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
$guard_verified = mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $bypass_page,
		'status'    => 'verified',
		'note'      => 'Guarded review',
		'category'  => 'policy',
		'expiresAt' => '2026-07-30T14:00:00Z',
	)
);
$guard_token    = (string) get_post_meta( $bypass_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$guard_cron_ts  = wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $bypass_page, $guard_token ) );
mcp_assert( strtotime( '2026-07-30T14:00:00Z' ) === $guard_cron_ts, '#38 (#499) valid review scheduled WP-Cron at deadline.' );
mcp_assert( false === current_user_can( 'edit_post_meta', $bypass_page, WP_MEM_WIKI_META_EXPIRES_AT ), '#38 (#499) direct edit_post_meta capability is denied for expiry meta.' );

// GET /wp/v2/pages/<id>?context=edit must not expose expiry meta.
$core_get = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $bypass_page );
$core_get->set_param( 'context', 'edit' );
$core_get_res  = rest_do_request( $core_get );
$core_get_data = $core_get_res->get_data();
mcp_assert( ! array_key_exists( WP_MEM_WIKI_META_EXPIRES_AT, (array) ( $core_get_data['meta'] ?? array() ) ), '#38 (#499) core REST edit context does not expose expiry meta.' );

// Attempt direct core REST writes with invalid, empty, past, and unscheduled future expiry values.
foreach ( array( 'not-a-date', '', '2020-01-01T00:00:00Z', '2026-09-15T12:00:00Z' ) as $attempt_value ) {
	$core_post = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $bypass_page );
	$core_post->set_header( 'Content-Type', 'application/json' );
	$core_post->set_body(
		wp_json_encode(
			array(
				'content' => get_post( $bypass_page )->post_content, // Isolate the protected meta write from a real edit (#495).
				'meta'    => array(
					WP_MEM_WIKI_META_EXPIRES_AT => $attempt_value,
				),
			)
		)
	);
	$core_post_res = rest_do_request( $core_post );
	mcp_assert( 200 === $core_post_res->get_status() || 403 === $core_post_res->get_status() || 400 === $core_post_res->get_status(), '#38 (#499) core REST post update handled cleanly.' );

	$after_doc = mcp_call( 'get-document', array( 'pageId' => $bypass_page ) );
	mcp_assert(
		'verified' === ( $after_doc['wiki']['reviewStatus'] ?? null )
			&& '2026-07-30T14:00:00Z' === ( $after_doc['wiki']['reviewExpiresAt'] ?? null )
			&& 'Guarded review' === ( $after_doc['wiki']['reviewNote'] ?? null ),
		'#38 (#499) core POST /wp/v2/pages/<id> cannot bypass review expiry validation or disturb valid deadline (' . $attempt_value . ').'
	);
	mcp_assert(
		$guard_token === (string) get_post_meta( $bypass_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true )
			&& $guard_cron_ts === wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $bypass_page, $guard_token ) ),
		'#38 (#499) core POST /wp/v2/pages/<id> preserves verification token and scheduled WP-Cron event.'
	);
}

wp_update_post( array( 'ID' => $bypass_page, 'post_content' => '<p>Replaced instructions.</p>' ) );
mcp_assert(
	'content_changed' === mcp_call( 'get-document', array( 'pageId' => $bypass_page ) )['wiki']['reviewStatusReason']
	&& ! wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $bypass_page, $guard_token ) ),
	'#38 a real edit supersedes the verified deadline and cancels its reminder'
);

// 11. Real WordPress metabox regression (PRRT_kwDOVe5uTs7JIu_T):
// Saving note or expiry alone on an expired page must preserve human review history and
// active owner reminder and surface actionable feedback; explicit renewal and manual review
// work both when already expired and when the deadline passes while the metabox is open.
$render_metabox_html = static function ( int $pid ): string {
	ob_start();
	WP_Mem_Feature_38_Wiki::render_meta_box( get_post( $pid ) );
	return (string) ob_get_clean();
};
$submit_metabox = static function ( int $pid, array $fields ): void {
	$prev_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture restores superglobal.
	$_POST     = array_merge(
		array(
			'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
			'wp_mem_wiki_category'       => (string) get_post_meta( $pid, WP_Mem_Feature_38_Wiki::META_CATEGORY, true ),
		),
		$fields
	);
	WP_Mem_Feature_38_Wiki::save_meta_box( $pid, get_post( $pid ) );
	$_POST = $prev_post;
};

wp_set_current_user( $alice_id );
delete_user_option( $alice_id, 'wp_mem_inbox' );
$clock_now    = strtotime( '2026-08-01T14:00:00Z' );
$metabox_page = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Metabox Expired Page 499',
		'post_content'  => '<p>Procedures.</p>',
		'post_parent'   => $wiki_root_id,
		'post_author'   => $alice_id,
		'wp_mem_public' => true,
	),
	true
);
mcp_call(
	'review-wiki-page',
	array(
		'pageId'    => $metabox_page,
		'status'    => 'verified',
		'note'      => 'Initial note',
		'category'  => 'guide',
		'expiresAt' => '2026-08-02T14:00:25Z',
	)
);

// A deadline created by an agent can have seconds hidden in the editor's local minute.
$clock_now = strtotime( '2026-08-02T14:00:15Z' );
$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_review_status'      => 'verified',
		'wp_mem_wiki_initial_status'     => 'verified',
		'wp_mem_wiki_initial_note'       => 'Initial note',
		'wp_mem_wiki_review_note'        => 'Alice original review',
		'wp_mem_wiki_initial_expires_at' => '2026-08-02T10:00',
		'wp_mem_wiki_review_expires_at'  => '2026-08-02T10:00',
	)
);
$mb_orig_reviewed_at = (string) get_post_meta( $metabox_page, WP_Mem_Feature_38_Wiki::META_REVIEWED_AT, true );
$mb_orig_token       = (string) get_post_meta( $metabox_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$mb_verified         = mcp_call( 'get-document', array( 'pageId' => $metabox_page ) )['wiki'];
mcp_assert(
	'verified' === $mb_verified['reviewStatus']
		&& 'Alice original review' === $mb_verified['reviewNote']
		&& '2026-08-02T14:00:25Z' === $mb_verified['reviewExpiresAt']
		&& strtotime( '2026-08-02T14:00:25Z' ) === wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $metabox_page, $mb_orig_token ) ),
	'#38 (#499) editing a note in the final minute keeps the precise agent deadline and scheduled reminder.'
);

// Expire and deliver reminder to Alice.
$clock_now = strtotime( '2026-08-02T15:00:00Z' );
$run_due_expiry_cron( $clock_now );
$alice_mb_inbox = mcp_call( 'get-inbox' );
mcp_assert(
	1 === count( array_filter( $alice_mb_inbox['items'], static fn( $i ) => (int) ( $i['pageId'] ?? 0 ) === $metabox_page ) ),
	'#38 (#499) Alice has an active expired reminder before metabox edits.'
);

// Another editor (Dave) opens the expired metabox: select defaults to 'expired' placeholder.
wp_set_current_user( $dave_id );
$mb_html_expired = $render_metabox_html( $metabox_page );
mcp_assert(
	str_contains( $mb_html_expired, 'value="expired"' )
		&& str_contains( $mb_html_expired, 'name="wp_mem_wiki_initial_status" value="expired"' ),
	'#38 (#499) expired metabox renders explicit expired placeholder instead of preselecting manual needs_review.'
);

$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_category'          => 'policy',
		'wp_mem_wiki_original_category' => 'guide',
		'wp_mem_wiki_section_home'      => $wiki_root_id,
	)
);
$after_section = mcp_call( 'get-document', array( 'pageId' => $metabox_page ) );
mcp_assert(
	'policies' === $after_section['wiki']['section']
	&& $after_section['wiki']['reviewExpired']
	&& $mb_orig_token === get_post_meta( $metabox_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true ),
	'#38 (#499) changing a section without submitting review fields preserves the expired verification.'
);

// Saving ONLY a note edit while status stays on 'expired' preserves Alice's review and reminder and records feedback.
$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_review_status'      => 'expired',
		'wp_mem_wiki_review_note'        => 'Dave edited note without choosing status',
		'wp_mem_wiki_review_expires_at'  => '',
		'wp_mem_wiki_initial_status'     => 'expired',
		'wp_mem_wiki_initial_note'       => 'Alice original review',
		'wp_mem_wiki_initial_expires_at' => '',
	)
);
mcp_assert(
	$alice_id === (int) get_post_meta( $metabox_page, WP_Mem_Feature_38_Wiki::META_REVIEWED_BY, true )
		&& $mb_orig_reviewed_at === (string) get_post_meta( $metabox_page, WP_Mem_Feature_38_Wiki::META_REVIEWED_AT, true )
		&& 'Alice original review' === (string) get_post_meta( $metabox_page, WP_Mem_Feature_38_Wiki::META_REVIEW_NOTE, true )
		&& $mb_orig_token === (string) get_post_meta( $metabox_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true ),
	'#38 (#499) note-only metabox save on expired page preserves original reviewer, timestamp, note, and token.'
);
$mb_feedback_note = $render_metabox_html( $metabox_page );
mcp_assert(
	str_contains( $mb_feedback_note, 'This verification has expired.' ),
	'#38 (#499) note-only metabox save on expired page surfaces actionable feedback.'
);

// Saving ONLY a new expiry while status stays on 'expired' also preserves Alice's review and reminder.
$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_review_status'      => 'expired',
		'wp_mem_wiki_review_note'        => 'Alice original review',
		'wp_mem_wiki_review_expires_at'  => '2026-08-20T12:00',
		'wp_mem_wiki_initial_status'     => 'expired',
		'wp_mem_wiki_initial_note'       => 'Alice original review',
		'wp_mem_wiki_initial_expires_at' => '',
	)
);
mcp_assert(
	$mb_orig_token === (string) get_post_meta( $metabox_page, WP_MEM_WIKI_META_REVIEW_TOKEN, true ),
	'#38 (#499) expiry-only metabox save on expired page preserves expired verification until status is chosen.'
);
mcp_assert(
	str_contains( $render_metabox_html( $metabox_page ), 'This verification has expired.' ),
	'#38 (#499) expiry-only metabox save on expired page surfaces actionable feedback.'
);
wp_set_current_user( $alice_id );
$alice_mb_still = mcp_call( 'get-inbox' );
mcp_assert(
	1 === count( array_filter( $alice_mb_still['items'], static fn( $i ) => (int) ( $i['pageId'] ?? 0 ) === $metabox_page ) ),
	'#38 (#499) Alice’s expired Inbox reminder stays active after rejected partial metabox saves.'
);

// Explicit renewal from expired metabox (status = 'verified' + new future expiry) succeeds and resolves reminder.
wp_set_current_user( $dave_id );
$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_review_status'      => 'verified',
		'wp_mem_wiki_review_note'        => 'Dave renewed in metabox',
		'wp_mem_wiki_review_expires_at'  => '2026-08-10T10:00',
		'wp_mem_wiki_initial_status'     => 'expired',
		'wp_mem_wiki_initial_note'       => 'Alice original review',
		'wp_mem_wiki_initial_expires_at' => '',
	)
);
$renewed_doc = mcp_call( 'get-document', array( 'pageId' => $metabox_page ) );
mcp_assert(
	'verified' === ( $renewed_doc['wiki']['reviewStatus'] ?? null )
		&& $dave_id === (int) ( $renewed_doc['wiki']['reviewedBy'] ?? 0 )
		&& '2026-08-10T14:00:00Z' === ( $renewed_doc['wiki']['reviewExpiresAt'] ?? null ),
	'#38 (#499) explicit metabox renewal sets verified status, reviewer, and new future deadline.'
);
wp_set_current_user( $alice_id );
mcp_assert(
	0 === count( array_filter( mcp_call( 'get-inbox' )['items'], static fn( $i ) => (int) ( $i['pageId'] ?? 0 ) === $metabox_page ) ),
	'#38 (#499) explicit metabox renewal resolves Alice’s expired reminder.'
);

// Deadline passes while metabox is open (initial_status = 'verified', initial_expiry = '2026-08-10T10:00'):
// 1) Editing note alone fails with future-deadline error without disturbing expired review;
// 2) Explicitly switching to 'needs_review' (leaving prefilled expiry intact) succeeds cleanly!
wp_set_current_user( $dave_id );
$clock_now = strtotime( '2026-08-10T15:00:00Z' );
$run_due_expiry_cron( $clock_now );
$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_review_status'      => 'verified',
		'wp_mem_wiki_review_note'        => 'Edited while expired open',
		'wp_mem_wiki_review_expires_at'  => '2026-08-10T10:00',
		'wp_mem_wiki_initial_status'     => 'verified',
		'wp_mem_wiki_initial_note'       => 'Dave renewed in metabox',
		'wp_mem_wiki_initial_expires_at' => '2026-08-10T10:00',
	)
);
mcp_assert(
	str_contains( $render_metabox_html( $metabox_page ), 'must be in the future' ),
	'#38 (#499) deadline passing while metabox is open rejects stale verified save and surfaces feedback.'
);
$submit_metabox(
	$metabox_page,
	array(
		'wp_mem_wiki_review_status'      => 'needs_review',
		'wp_mem_wiki_review_note'        => 'Explicit manual needs review',
		'wp_mem_wiki_review_expires_at'  => '2026-08-10T10:00',
		'wp_mem_wiki_initial_status'     => 'verified',
		'wp_mem_wiki_initial_note'       => 'Dave renewed in metabox',
		'wp_mem_wiki_initial_expires_at' => '2026-08-10T10:00',
	)
);
$manual_doc = mcp_call( 'get-document', array( 'pageId' => $metabox_page ) );
mcp_assert(
	'needs_review' === ( $manual_doc['wiki']['reviewStatus'] ?? null )
		&& false === ( $manual_doc['wiki']['reviewExpired'] ?? true )
		&& 'Explicit manual needs review' === ( $manual_doc['wiki']['reviewNote'] ?? '' ),
	'#38 (#499) explicit switch to needs_review while deadline passed open succeeds without clearing prefilled expiry.'
);

// Cleanup clock and timezone.
remove_filter( 'wp_mem_wiki_expiry_now', $clock_cb );
update_option( 'timezone_string', $previous_tz );

mcp_feature( 38 );
