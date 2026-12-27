<?php
/** #38 (#495) Editing a verified page through core, Abilities REST and MCP. */

defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );
$id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Outside the wiki',
		'post_content' => '<a href="/old">Plan</a>',
		'post_author'  => 2,
		'post_status'  => 'publish',
	)
);
$ref    = array( 'pageId' => $id );
$verify = static function () use ( $ref ) {
	return mcp_call( 'review-wiki-page', $ref + array( 'status' => 'verified', 'note' => 'Checked' ) )['page'];
};
$wiki   = static function () use ( $ref ) {
	return mcp_call( 'get-document', $ref )['wiki'];
};
$first  = $verify();
$original_status = get_post_status( $id );
wp_update_post( array( 'ID' => $id, 'menu_order' => 3 ) );
mcp_assert( 'verified' === $wiki()['reviewStatus'], '#38 metadata only save' );
$stale = array(
	'_wp_mem_wiki_review_status' => 'verified',
	'_wp_mem_wiki_review_note'   => 'Old note',
	'_wp_mem_wiki_reviewed_by'   => 2,
);
$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
$request->set_param( 'content', '<a href="/new">Plan</a>' );
$request->set_param( 'meta', $stale );
$response = rest_do_request( $request );
mcp_assert( 200 === $response->get_status(), '#38 ordinary block editor save with echoed review fields succeeds' );
$changed = $wiki();
mcp_assert( 'needs_review' === $changed['reviewStatus'], '#38 (#495) changing only a link destination invalidates verification' );
mcp_assert( 'content_changed' === $changed['reviewStatusReason'] && ! $changed['reviewExpired'], '#38 distinguishes an edit from expiry' );
mcp_assert( 1 === $changed['reviewedBy'], '#38 keeps reviewer' );
mcp_assert( 'Checked' === $changed['reviewNote'], '#38 keeps note' );
mcp_assert( $first['reviewedAt'] === $changed['reviewedAt'], '#38 keeps review time' );
mcp_assert( 2 === (int) get_post( $id )->post_author, '#38 keeps owner' );
mcp_assert( $original_status === get_post_status( $id ), '#38 keeps publication status' );
mcp_assert( 0 === mcp_call( 'get-workspace-settings' )['verificationChangeThreshold'], '#38 default threshold is zero' );
foreach ( array( -1, 101, 2.5 ) as $bad ) {
	mcp_denied( 'update-workspace-settings', array( 'verificationChangeThreshold' => $bad ), 400 );
}
wp_set_current_user( 3 );
mcp_denied( 'update-document', $ref + array( 'title' => 'Disallowed' ), 403 );
mcp_denied( 'review-wiki-page', $ref + array( 'status' => 'verified' ), 403 );
mcp_denied( 'update-workspace-settings', array( 'verificationChangeThreshold' => 5 ), 403 );
wp_set_current_user( 1 );
$setting = mcp_call( 'update-workspace-settings', array( 'verificationChangeThreshold' => 5 ) );
mcp_assert( 5 === $setting['verificationChangeThreshold'] && 5 === mcp_call( 'get-workspace-settings' )['verificationChangeThreshold'], '#38 administrator can persist the threshold' );
$base = str_repeat( 'a', 100 );
wp_update_post( array( 'ID' => $id, 'post_content' => $base ) );
// A competing save between writing the verified status and the final read
// must use the same threshold and preserve the original deadline.
$deadline = gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS );
$at_limit = static function ( $meta_id, $object_id, $key, $value ) use ( $id, $base ) {
	if ( $id === $object_id && '_wp_mem_wiki_review_status' === $key && 'verified' === $value ) {
		wp_update_post( array( 'ID' => $id, 'post_content' => $base . '12345' ) );
	}
};
add_action( 'updated_post_meta', $at_limit, 20, 4 );
mcp_call( 'review-wiki-page', $ref + array( 'status' => 'verified', 'note' => 'Checked', 'expiresAt' => $deadline ) );
remove_action( 'updated_post_meta', $at_limit, 20 );
$cycle = get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
mcp_assert( $base . '12345' === get_post( $id )->post_content, '#38 the competing save ran during verification' );
mcp_assert( 'verified' === $wiki()['reviewStatus'] && $deadline === $wiki()['reviewExpiresAt'], '#38 a concurrent edit at the threshold retains verification and its expiry' );
mcp_assert( strtotime( $deadline ) === wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $id, $cycle ) ), '#38 the reminder remains scheduled' );
mcp_assert( null === $wiki()['reviewStatusReason'], '#38 explicit review clears the change reason' );
// Updating a note while the selector still says Verified is not a new verification.
$previous_form = $_POST;
$_POST = array(
	'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
	'wp_mem_wiki_initial_status' => 'verified',
	'wp_mem_wiki_initial_note'   => 'Checked',
	'wp_mem_wiki_review_status'  => 'verified',
	'wp_mem_wiki_review_note'    => 'Edited note',
);
WP_Mem_Feature_38_Wiki::save_meta_box( $id, get_post( $id ) );
mcp_assert( 'Edited note' === $wiki()['reviewNote'], '#38 a note edit is saved on the verified page' );
wp_update_post( array( 'ID' => $id, 'post_content' => $base . '123456' ) );
mcp_assert( 'needs_review' === $wiki()['reviewStatus'], '#38 edits accumulate against the human review' );
$_POST['wp_mem_wiki_review_note'] = 'Stale note';
WP_Mem_Feature_38_Wiki::save_meta_box( $id, get_post( $id ) );
$_POST = $previous_form;
mcp_assert( 'needs_review' === $wiki()['reviewStatus'] && 'Edited note' === $wiki()['reviewNote'], '#38 stale metabox cannot renew the changed page' );
$verify();
wp_update_post( array( 'ID' => $id, 'post_content' => $base . '1234567' ) );
mcp_assert( 'verified' === $wiki()['reviewStatus'], '#38 re-verification establishes a new baseline' );
wp_delete_post_revision( (int) get_post_meta( $id, '_wp_mem_verified_revision', true ) );
wp_update_post( array( 'ID' => $id, 'post_content' => $base . '12345678' ) );
mcp_assert( 'needs_review' === $wiki()['reviewStatus'], '#38 pruned baseline fails closed on a real edit' );
$verify();
mcp_call( 'update-document', $ref + array( 'title' => 'A replacement title' ) );
mcp_assert( 'needs_review' === $wiki()['reviewStatus'], '#38 title changes from an agent invalidate review' );

// The same change must reach the filtered list and its counts.
$root = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Operations' ) );
mcp_call( 'set-wiki-home', array( 'pageId' => $root, 'enabled' => true ) );
wp_update_post( array( 'ID' => $id, 'post_parent' => $root ) );
$query = array( 'rootPageId' => $root, 'view' => 'all_pages', 'reviewStatus' => 'needs_review' );
$inventory = mcp_call( 'get-wiki-index', $query );
mcp_assert(
	array( $id ) === array_column( $inventory['items'], 'id' )
	&& 'content_changed' === $inventory['items'][0]['reviewStatusReason']
	&& 1 === $inventory['countsByStatus']['needs_review'],
	'#38 index rows, reasons and totals include the changed page'
);

// Simulate a competing write just after the review begins to commit.
$overlap = static function ( $meta_id, $object_id, $key, $value ) use ( $id ) {
	if ( $id === $object_id && '_wp_mem_wiki_review_status' === $key && 'verified' === $value ) {
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Concurrent edit' ) );
	}
};
add_action( 'updated_post_meta', $overlap, 20, 4 );
$verify();
remove_action( 'updated_post_meta', $overlap, 20 );
$fresh = $wiki();
mcp_assert(
	'needs_review' === $fresh['reviewStatus'] && 'content_changed' === $fresh['reviewStatusReason']
	&& ! get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ),
	'#38 a concurrent edit cannot inherit verification or leave a stale renewal'
);
$verify();
mcp_assert( empty( mcp_call( 'get-wiki-index', $query )['items'] ), '#38 a new review removes the row from the filtered list' );

// Renew a still-verified page. Six bytes exceed the old threshold, but only
// the last byte was added after the reviewer read the 105-byte page.
wp_update_post( array( 'ID' => $id, 'post_content' => $base ) );
mcp_call( 'review-wiki-page', $ref + array( 'status' => 'verified', 'expiresAt' => $deadline ) );
$old_cycle = get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
wp_update_post( array( 'ID' => $id, 'post_content' => $base . '12345' ) );
$renew_during_edit = static function ( $expires, $content ) use ( $id, $ref ) {
	$edit = static function ( $meta_id, $object_id, $key ) use ( $id, $content ) {
		if ( $id === $object_id && WP_MEM_WIKI_META_EXPIRES_AT === $key ) {
			wp_update_post( array( 'ID' => $id, 'post_content' => $content ) );
		}
	};
	add_action( 'updated_post_meta', $edit, 20, 3 );
	try {
		return mcp_call( 'review-wiki-page', $ref + array( 'status' => 'verified', 'expiresAt' => $expires ) )['page'];
	} finally {
		remove_action( 'updated_post_meta', $edit, 20 );
	}
};
$new_deadline = gmdate( 'Y-m-d\TH:i:s\Z', time() + 2 * DAY_IN_SECONDS );
$renewed      = $renew_during_edit( $new_deadline, $base . '123456' );
$new_cycle    = get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$fresh        = $wiki();
mcp_assert( $base . '123456' === get_post( $id )->post_content, '#38 the edit ran during renewal' );
mcp_assert( 'verified' === $fresh['reviewStatus'] && $new_deadline === $fresh['reviewExpiresAt'] && $new_deadline === $renewed['reviewExpiresAt'], '#38 a small edit keeps the renewed deadline' );
mcp_assert( $new_cycle && $new_cycle !== $old_cycle && ! wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $id, $old_cycle ) ), '#38 renewal retires the old reminder' );
mcp_assert( strtotime( $new_deadline ) === wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $id, $new_cycle ) ), '#38 renewal keeps its own reminder' );

// Six more bytes during the next renewal exceed 5% of the 106-byte version.
$changed = $renew_during_edit( $deadline, $base . '123456789012' );
mcp_assert( 'needs_review' === $changed['reviewStatus'] && 'content_changed' === $changed['reviewStatusReason'], '#38 a large edit interrupts renewal' );
mcp_assert( ! get_post_meta( $id, WP_MEM_WIKI_META_EXPIRES_AT, true ) && ! get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true ), '#38 an interrupted renewal clears its deadline and reminder' );

// A manual decision must survive a save during cleanup of the previous deadline.
mcp_call( 'review-wiki-page', $ref + array( 'status' => 'verified', 'expiresAt' => $deadline ) );
$cycle = get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$edit_during_cleanup = static function ( $meta_ids, $object_id, $key ) use ( $id ) {
	if ( $id === $object_id && WP_MEM_WIKI_META_EXPIRES_AT === $key ) {
		wp_update_post( array( 'ID' => $id, 'post_content' => 'Edited during review' ) );
	}
};
add_action( 'deleted_post_meta', $edit_during_cleanup, 20, 3 );
try {
	$manual = mcp_call( 'review-wiki-page', $ref + array( 'status' => 'needs_review', 'note' => 'Check the dates' ) )['page'];
} finally {
	remove_action( 'deleted_post_meta', $edit_during_cleanup, 20 );
}
mcp_assert( 'Edited during review' === get_post( $id )->post_content, '#38 the edit ran during deadline cleanup' );
mcp_assert( ! wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $id, $cycle ) ), '#38 manual review retires the scheduled reminder' );
$inventory = mcp_call( 'get-wiki-index', $query );
mcp_assert( array( $id ) === array_column( $inventory['items'], 'id' ), '#38 manual decision remains in the Needs review inventory' );
foreach ( array( $manual, $wiki(), $inventory['items'][0] ) as $entry ) {
	mcp_assert( 'needs_review' === $entry['reviewStatus'] && null === $entry['reviewStatusReason'] && null === $entry['reviewExpiresAt'], '#38 the manual decision has no automatic change reason or expiry' );
	mcp_assert( 'Check the dates' === $entry['reviewNote'] && 1 === $entry['reviewedBy'], '#38 the note and reviewer belong to the manual decision' );
}

// Two requests can both have cached an absent option before either inserts the lock.
$lock  = 'wp_mem_wiki_review_lock_' . $id;
$claim = wp_mem_live_acquire_lock( $lock, time() );
mcp_assert( is_string( $claim ), '#38 a finished decision releases the page' );
$previous_form = $_POST;
$clear_review = static function ( $status ) use ( $id ) {
	$_POST = array(
		'wp_mem_wiki_meta_box_nonce' => wp_create_nonce( 'wp_mem_wiki_meta_box' ),
		'wp_mem_wiki_initial_status' => $status,
		'wp_mem_wiki_review_status'  => '',
	);
	WP_Mem_Feature_38_Wiki::save_meta_box( $id, get_post( $id ) );
	return get_transient( 'wp_mem_wiki_mb_err_1_' . $id );
};
try {
	wp_cache_set( 'notoptions', array( $lock => true ), 'options' );
	mcp_assert( false === wp_mem_live_acquire_lock( $lock, time() ) && wp_mem_live_owns_lock( $lock, $claim ), '#38 a cached miss cannot replace the first reviewer' );
	$decision = $ref + array( 'status' => 'verified', 'expiresAt' => $deadline );
	$conflict = mcp_denied( 'review-wiki-page', $decision, 409 );
	mcp_assert( 'wp_mem_review_busy' === $conflict['code'], '#38 the agent can identify a competing save' );
	wp_set_current_user( 3 );
	mcp_denied( 'review-wiki-page', $decision, 403 );
	wp_set_current_user( 1 );
	$error = $clear_review( 'needs_review' );
	mcp_assert( $conflict['message'] === $error['message'], '#38 the metabox reports the same conflict when clearing a review' );
	$unchanged = $wiki();
	mcp_assert( 'needs_review' === $unchanged['reviewStatus'] && 'Check the dates' === $unchanged['reviewNote'] && ! $unchanged['reviewExpiresAt'], '#38 a competing review or reset cannot partially write' );
} finally {
	$_POST = $previous_form;
	wp_mem_live_release_lock( $lock, $claim );
}
mcp_call( 'review-wiki-page', $decision );
$retry = $wiki();
mcp_assert( 'verified' === $retry['reviewStatus'] && $deadline === $retry['reviewExpiresAt'] && wp_mem_wiki_verified_revision( $id ), '#38 a fresh review after the first save sets its baseline and expiry' );
$cycle = get_post_meta( $id, WP_MEM_WIKI_META_REVIEW_TOKEN, true );
$error = $clear_review( 'verified' );
$_POST = $previous_form;
mcp_assert( ! $error && ! $wiki()['reviewStatus'] && ! wp_mem_wiki_verified_revision( $id ), '#38 clearing after release removes the review and baseline' );
mcp_assert( ! wp_next_scheduled( WP_MEM_WIKI_EXPIRY_CRON_HOOK, array( $id, $cycle ) ), '#38 clearing the review retires its reminder' );

mcp_feature( 38 );
