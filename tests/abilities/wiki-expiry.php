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
	$index_info = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => 'wp-mem/get-wiki-index' ) );
	$entry_props = $index_info['output_schema']['properties']['sections']['properties']['guides']['items']['properties'] ?? array();
	mcp_assert(
		isset( $entry_props['reviewExpiresAt'], $entry_props['reviewExpiresAtLocal'], $entry_props['reviewExpired'] ),
		'#38 (#499) get-wiki-index output schema exposes expiry fields.'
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

// Cleanup clock and timezone.
remove_filter( 'wp_mem_wiki_expiry_now', $clock_cb );
update_option( 'timezone_string', $previous_tz );

mcp_feature( 38 );
