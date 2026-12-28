<?php
/**
 * Integration tests for REST optimistic lock validation, atomic schema CAS, and
 * reciprocal target-schema version protection (#568, #571, #572).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );
$lock_db_a = mcp_call( 'create-database', array( 'title' => 'Schema Lock Alpha', 'visibility' => 'workspace' ) )['database'];
$lock_db_b = mcp_call( 'create-database', array( 'title' => 'Schema Lock Beta', 'visibility' => 'workspace' ) )['database'];
$lock_db_c = mcp_call( 'create-database', array( 'title' => 'Schema Lock Gamma', 'visibility' => 'workspace' ) )['database'];
$lock_a_id = (int) $lock_db_a['id'];
$lock_b_id = (int) $lock_db_b['id'];
$lock_c_id = (int) $lock_db_c['id'];

$lock_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $lock_a_id,
		'title'      => 'Optimistic Lock Row',
		'visibility' => 'workspace',
		'fields'     => array( 'notes' => 'Initial note' ),
	)
)['record'];
$lock_rec_id = (int) $lock_rec['id'];

// #568: Direct REST schema PATCH without schemaVersion or with malformed schemaVersion is rejected with 422.
$proposed_a_fields   = $lock_db_a['fields'];
$proposed_a_fields[] = array( 'id' => 'region', 'name' => 'Region', 'type' => 'text', 'default' => '' );

$missing_sv = wp_mem_mcp_request( 'PATCH', '/databases/' . $lock_a_id, array( 'fields' => $proposed_a_fields ) );
mcp_assert(
	is_wp_error( $missing_sv ) && 'schema_version_required' === $missing_sv->get_error_code() && 422 === (int) ( $missing_sv->get_error_data()['status'] ?? 0 ),
	'#568 REST schema PATCH without schemaVersion must return 422 schema_version_required.'
);
foreach ( array( null, '', 0, -2, 'abc', 1.5, true, array( 1 ) ) as $bad_sv ) {
	$bad_sv_res = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . $lock_a_id,
		array(
			'schemaVersion' => $bad_sv,
			'fields'        => $proposed_a_fields,
		)
	);
	mcp_assert(
		is_wp_error( $bad_sv_res ) && 422 === (int) ( $bad_sv_res->get_error_data()['status'] ?? 0 ),
		'#568 REST schema PATCH with malformed schemaVersion must return 422.'
	);
}
$lock_a_after_missing_sv = mcp_call( 'get-database', array( 'databaseId' => $lock_a_id ) )['database'];
mcp_assert( 1 === (int) $lock_a_after_missing_sv['schemaVersion'] && ! in_array( 'region', array_column( $lock_a_after_missing_sv['fields'], 'id' ), true ), '#568 Rejected schema PATCH must not mutate fields or schemaVersion.' );

// Title/description-only REST PATCH without fields does not require schemaVersion.
$title_only_res = wp_mem_mcp_request( 'PATCH', '/databases/' . $lock_a_id, array( 'title' => 'Schema Lock Alpha Renamed' ) );
mcp_assert( ! is_wp_error( $title_only_res ) && 'Schema Lock Alpha Renamed' === $title_only_res['database']['title'], '#568 Title-only PATCH without fields must still succeed.' );

// #568: Direct REST record PATCH without revision or with malformed revision is rejected with 422.
$missing_rev = wp_mem_mcp_request( 'PATCH', '/databases/' . $lock_a_id . '/records/' . $lock_rec_id, array( 'title' => 'No Revision Update' ) );
mcp_assert(
	is_wp_error( $missing_rev ) && 'revision_required' === $missing_rev->get_error_code() && 422 === (int) ( $missing_rev->get_error_data()['status'] ?? 0 ),
	'#568 REST record PATCH without revision must return 422 revision_required.'
);
foreach ( array( null, '', 0, -1, 'bad', 2.5, false, array( 1 ) ) as $bad_rev ) {
	$bad_rev_res = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . $lock_a_id . '/records/' . $lock_rec_id,
		array(
			'revision' => $bad_rev,
			'fields'   => array( 'notes' => 'Should not save' ),
		)
	);
	mcp_assert(
		is_wp_error( $bad_rev_res ) && 422 === (int) ( $bad_rev_res->get_error_data()['status'] ?? 0 ),
		'#568 REST record PATCH with malformed revision must return 422.'
	);
}
$lock_rec_unchanged = mcp_call( 'get-record', array( 'databaseId' => $lock_a_id, 'recordId' => $lock_rec_id ) )['record'];
mcp_assert( 'Optimistic Lock Row' === $lock_rec_unchanged['title'] && 1 === (int) $lock_rec_unchanged['revision'], '#568 Rejected record PATCH must leave title and revision unchanged.' );

// #568 permission boundary: read-only subscriber omitting schemaVersion or revision gets 403, not 422.
wp_set_current_user( 3 );
$sub_schema_no_sv = wp_mem_mcp_request( 'PATCH', '/databases/' . $lock_a_id, array( 'fields' => $proposed_a_fields ) );
mcp_assert( is_wp_error( $sub_schema_no_sv ) && 403 === (int) ( $sub_schema_no_sv->get_error_data()['status'] ?? 0 ), '#568 Subscriber omitting schemaVersion must receive 403.' );
$sub_record_no_rev = wp_mem_mcp_request( 'PATCH', '/databases/' . $lock_a_id . '/records/' . $lock_rec_id, array( 'title' => 'Hijack' ) );
mcp_assert( is_wp_error( $sub_record_no_rev ) && 403 === (int) ( $sub_record_no_rev->get_error_data()['status'] ?? 0 ), '#568 Subscriber omitting revision must receive 403.' );

// #571: Atomic schema CAS + per-database schema lock prevent concurrent schema overwrites.
wp_set_current_user( 1 );
$held_a_lock = wp_mem_databases_acquire_schema_locks( array( $lock_a_id ) );
mcp_assert( is_array( $held_a_lock ) && isset( $held_a_lock[ $lock_a_id ] ), '#571 Test must acquire schema lock on DB A.' );
try {
	// While another writer holds DB A's lock, REST PATCH and MCP update-database both fail with 409 without mutating title, fields or version.
	$busy_rest = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . $lock_a_id,
		array(
			'title'         => 'Should Not Rename While Locked',
			'schemaVersion' => 1,
			'fields'        => $proposed_a_fields,
		)
	);
	mcp_assert( is_wp_error( $busy_rest ) && 'stale_schema' === $busy_rest->get_error_code() && 409 === (int) ( $busy_rest->get_error_data()['status'] ?? 0 ), '#571 Contended REST schema PATCH must return 409 stale_schema.' );
	mcp_denied(
		'update-database',
		array(
			'databaseId'    => $lock_a_id,
			'schemaVersion' => 1,
			'fields'        => $proposed_a_fields,
		),
		409
	);
	// Metadata-only title PATCH while schema lock is held also serializes and returns 409.
	$busy_title_only = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . $lock_a_id,
		array( 'title' => 'Should Not Race Title While Locked' )
	);
	mcp_assert( is_wp_error( $busy_title_only ) && 'stale_schema' === $busy_title_only->get_error_code() && 409 === (int) ( $busy_title_only->get_error_data()['status'] ?? 0 ), '#571 Title-only PATCH must serialize with schema lock and return 409 while held.' );
	// Subscriber still receives 403 even while the lock is held.
	wp_set_current_user( 3 );
	$sub_locked = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . $lock_a_id,
		array(
			'schemaVersion' => 1,
			'fields'        => $proposed_a_fields,
		)
	);
	mcp_assert( is_wp_error( $sub_locked ) && 403 === (int) ( $sub_locked->get_error_data()['status'] ?? 0 ), '#571 Subscriber must receive 403 even when schema lock is held.' );
	wp_set_current_user( 1 );
} finally {
	wp_mem_databases_release_schema_locks( $held_a_lock );
}
$lock_a_after_busy = mcp_call( 'get-database', array( 'databaseId' => $lock_a_id ) )['database'];
mcp_assert( 'Schema Lock Alpha Renamed' === $lock_a_after_busy['title'] && 1 === (int) $lock_a_after_busy['schemaVersion'] && ! in_array( 'region', array_column( $lock_a_after_busy['fields'], 'id' ), true ), '#571 Contended schema PATCH must leave title, fields, and schemaVersion untouched.' );

// SQLite-backed CAS: first winner succeeds (1 -> 2), second attempt with version 1 returns false without clobbering.
$cas_win  = wp_mem_schema_version_cas( $lock_a_id, 1 );
$cas_lose = wp_mem_schema_version_cas( $lock_a_id, 1 );
mcp_assert( 2 === $cas_win && false === $cas_lose, '#571 SQLite wp_mem_schema_version_cas must allow strictly one winner per version.' );
// Valid schema PATCH at version 2 advances to exactly 3 (no double bump) and rejects stale version 2 replay with 409.
$saved_a = mcp_call(
	'update-database',
	array(
		'databaseId'    => $lock_a_id,
		'schemaVersion' => 2,
		'fields'        => $proposed_a_fields,
	)
)['database'];
mcp_assert( 3 === (int) $saved_a['schemaVersion'] && in_array( 'region', array_column( $saved_a['fields'], 'id' ), true ), '#571 Valid schema update must advance version by exactly 1.' );
$competing_a_fields   = $lock_db_a['fields'];
$competing_a_fields[] = array( 'id' => 'lost_field', 'name' => 'Lost Field', 'type' => 'text', 'default' => '' );
$stale_a_res = wp_mem_mcp_request(
	'PATCH',
	'/databases/' . $lock_a_id,
	array(
		'schemaVersion' => 2,
		'fields'        => $competing_a_fields,
	)
);
mcp_assert( is_wp_error( $stale_a_res ) && 'stale_schema' === $stale_a_res->get_error_code() && 409 === (int) ( $stale_a_res->get_error_data()['status'] ?? 0 ), '#571 Stale schema PATCH must return 409 without overwriting winner.' );
$lock_a_final = mcp_call( 'get-database', array( 'databaseId' => $lock_a_id ) )['database'];
mcp_assert( in_array( 'region', array_column( $lock_a_final['fields'], 'id' ), true ) && ! in_array( 'lost_field', array_column( $lock_a_final['fields'], 'id' ), true ), '#571 Winner field list must stay intact after competing 409.' );

// #572: Reciprocal schema commit rejects stale target snapshots without clobbering concurrent target edits.
$recip_plan_fields   = $lock_a_final['fields'];
$recip_plan_fields[] = array(
	'id'             => 'beta_link',
	'name'           => 'Beta Link',
	'type'           => 'relation',
	'targetDb'       => $lock_b_id,
	'reciprocalName' => 'Linked Alphas',
);
$recip_plan_validated = wp_mem_databases_validate_schema( $recip_plan_fields );
mcp_assert( ! is_wp_error( $recip_plan_validated ), '#572 Reciprocal test schema must validate.' );
$stale_recip_plan = wp_mem_databases_plan_reciprocal_schema( $recip_plan_validated, $lock_a_id );
mcp_assert( ! is_wp_error( $stale_recip_plan ) && 1 === (int) ( $stale_recip_plan['target_updates'][ $lock_b_id ]['version'] ?? 0 ), '#572 Reciprocal plan must snapshot target DB schemaVersion.' );

// Editor A concurrently adds 'budget' field on DB B (version 1 -> 2).
$db_b_with_budget   = $lock_db_b['fields'];
$db_b_with_budget[] = array( 'id' => 'budget', 'name' => 'Budget', 'type' => 'number', 'default' => null );
$db_b_v2 = mcp_call(
	'update-database',
	array(
		'databaseId'    => $lock_b_id,
		'schemaVersion' => 1,
		'fields'        => $db_b_with_budget,
	)
)['database'];
mcp_assert( 2 === (int) $db_b_v2['schemaVersion'] && in_array( 'budget', array_column( $db_b_v2['fields'], 'id' ), true ), '#572 Concurrent edit on DB B must advance version to 2.' );

// Committing Editor B's stale snapshot onto DB B must fail with 409 without wiping 'budget'.
$stale_commit = wp_mem_databases_commit_reciprocal_schema( $stale_recip_plan['target_updates'], $lock_a_id );
mcp_assert( is_wp_error( $stale_commit ) && 'stale_schema' === $stale_commit->get_error_code() && 409 === (int) ( $stale_commit->get_error_data()['status'] ?? 0 ), '#572 Stale reciprocal target commit must fail with 409 stale_schema.' );
$db_b_preserved = mcp_call( 'get-database', array( 'databaseId' => $lock_b_id ) )['database'];
mcp_assert( 2 === (int) $db_b_preserved['schemaVersion'] && in_array( 'budget', array_column( $db_b_preserved['fields'], 'id' ), true ) && ! in_array( 'linked_alphas', array_column( $db_b_preserved['fields'], 'id' ), true ), '#572 Stale reciprocal commit must preserve concurrent target field and version.' );

// #572: Multi-target reciprocal conflict rolls back earlier target DB's schema AND schemaVersion.
$multi_recip_fields   = $lock_a_final['fields'];
$multi_recip_fields[] = array(
	'id'             => 'gamma_link',
	'name'           => 'Gamma Link',
	'type'           => 'relation',
	'targetDb'       => $lock_c_id,
	'reciprocalName' => 'Linked From Alpha C',
);
$multi_recip_fields[] = array(
	'id'             => 'beta_link',
	'name'           => 'Beta Link',
	'type'           => 'relation',
	'targetDb'       => $lock_b_id,
	'reciprocalName' => 'Linked From Alpha B',
);
$multi_plan = wp_mem_databases_plan_reciprocal_schema( wp_mem_databases_validate_schema( $multi_recip_fields ), $lock_a_id );
mcp_assert( ! is_wp_error( $multi_plan ), '#572 Multi-target plan must succeed.' );
// Advance DB B (second target) from version 2 -> 3 concurrently before commit.
$db_b_v3_fields   = $db_b_preserved['fields'];
$db_b_v3_fields[] = array( 'id' => 'cost_center', 'name' => 'Cost center', 'type' => 'text', 'default' => '' );
$db_b_v3 = mcp_call(
	'update-database',
	array(
		'databaseId'    => $lock_b_id,
		'schemaVersion' => 2,
		'fields'        => $db_b_v3_fields,
	)
)['database'];
mcp_assert( 3 === (int) $db_b_v3['schemaVersion'], '#572 DB B must advance to version 3.' );
$multi_commit = wp_mem_databases_commit_reciprocal_schema( $multi_plan['target_updates'], $lock_a_id );
mcp_assert( is_wp_error( $multi_commit ) && 409 === (int) ( $multi_commit->get_error_data()['status'] ?? 0 ), '#572 Multi-target commit with stale second target must fail with 409.' );
$db_c_rolled = mcp_call( 'get-database', array( 'databaseId' => $lock_c_id ) )['database'];
mcp_assert( 1 === (int) $db_c_rolled['schemaVersion'] && ! in_array( 'linked_from_alpha_c', array_column( $db_c_rolled['fields'], 'id' ), true ), '#572 Failed multi-target commit must roll back first target schema and schemaVersion.' );
$db_b_still_v3 = mcp_call( 'get-database', array( 'databaseId' => $lock_b_id ) )['database'];
mcp_assert( 3 === (int) $db_b_still_v3['schemaVersion'] && in_array( 'cost_center', array_column( $db_b_still_v3['fields'], 'id' ), true ), '#572 Concurrent target edit on DB B must remain intact.' );

// #572: Target lock contention returns 409 on both PATCH and POST/create-database, while unauthorized user still gets 403.
$lock_limited_id = wp_insert_user(
	array(
		'user_login' => 'lock_limited_author',
		'user_email' => 'lock_limited_author@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
$lock_limited_user = new WP_User( $lock_limited_id );
$lock_limited_user->add_cap( 'edit_pages' );
$lock_limited_user->add_cap( 'publish_pages' );
wp_set_current_user( $lock_limited_id );
$lock_limited_db = mcp_call( 'create-database', array( 'title' => 'Limited Author DB', 'visibility' => 'workspace' ) )['database'];
wp_set_current_user( 1 );

$held_b_lock = wp_mem_databases_acquire_schema_locks( array( $lock_b_id ) );
mcp_assert( is_array( $held_b_lock ) && isset( $held_b_lock[ $lock_b_id ] ), '#572 Test must acquire schema lock on DB B.' );
try {
	mcp_denied(
		'update-database',
		array(
			'databaseId'    => $lock_a_id,
			'schemaVersion' => (int) $lock_a_final['schemaVersion'],
			'fields'        => $recip_plan_fields,
		),
		409
	);
	mcp_denied(
		'create-database',
		array(
			'title'      => 'Blocked Reciprocal Create',
			'visibility' => 'workspace',
			'fields'     => $recip_plan_fields,
		),
		409
	);
	// Limited editor who owns $lock_limited_db but cannot edit DB B still gets 403 (never 409) while DB B is locked.
	wp_set_current_user( $lock_limited_id );
	$limited_fields_b   = $lock_limited_db['fields'];
	$limited_fields_b[] = array(
		'id'             => 'deny_beta',
		'name'           => 'Deny Beta',
		'type'           => 'relation',
		'targetDb'       => $lock_b_id,
		'reciprocalName' => 'Unauthorized',
	);
	$limited_locked_res = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . (int) $lock_limited_db['id'],
		array(
			'schemaVersion' => (int) $lock_limited_db['schemaVersion'],
			'fields'        => $limited_fields_b,
		)
	);
	mcp_assert( is_wp_error( $limited_locked_res ) && 403 === (int) ( $limited_locked_res->get_error_data()['status'] ?? 0 ), '#572 Unauthorized editor must get 403 even while target DB lock is held.' );
	wp_set_current_user( 1 );
} finally {
	wp_mem_databases_release_schema_locks( $held_b_lock );
}
$lock_a_after_b_busy = mcp_call( 'get-database', array( 'databaseId' => $lock_a_id ) )['database'];
mcp_assert( 3 === (int) $lock_a_after_b_busy['schemaVersion'] && ! in_array( 'beta_link', array_column( $lock_a_after_b_busy['fields'], 'id' ), true ), '#572 Target lock contention must leave source DB unchanged.' );

// Positive path: after target lock releases, adding the reciprocal relation via MCP succeeds on top of DB B v3 -> v4, keeping all prior fields.
$paired_a = mcp_call(
	'update-database',
	array(
		'databaseId'    => $lock_a_id,
		'schemaVersion' => 3,
		'fields'        => $recip_plan_fields,
	)
)['database'];
mcp_assert( 4 === (int) $paired_a['schemaVersion'] && in_array( 'beta_link', array_column( $paired_a['fields'], 'id' ), true ), '#572 Reciprocal update must advance source schemaVersion cleanly.' );
$db_b_v4     = mcp_call( 'get-database', array( 'databaseId' => $lock_b_id ) )['database'];
$db_b_v4_ids = array_column( $db_b_v4['fields'], 'id' );
mcp_assert(
	4 === (int) $db_b_v4['schemaVersion']
	&& in_array( 'budget', $db_b_v4_ids, true )
	&& in_array( 'cost_center', $db_b_v4_ids, true )
	&& in_array( 'linked_alphas', $db_b_v4_ids, true ),
	'#572 Reciprocal update must preserve all concurrent target fields and advance target schemaVersion cleanly.'
);

// Failed wp_update_post() during a title + schema + reciprocal PATCH must not commit source or target schema changes.
$fail_post_filter = static fn() => true;
$abort_fields     = $paired_a['fields'];
$abort_fields[]   = array(
	'id'             => 'aborted_gamma_link',
	'name'           => 'Aborted Gamma Link',
	'type'           => 'relation',
	'targetDb'       => $lock_c_id,
	'reciprocalName' => 'Aborted Backlink',
);
add_filter( 'wp_insert_post_empty_content', $fail_post_filter, 99 );
try {
	$abort_res = wp_mem_mcp_request(
		'PATCH',
		'/databases/' . $lock_a_id,
		array(
			'title'         => 'Aborted Rename',
			'schemaVersion' => 4,
			'fields'        => $abort_fields,
		)
	);
} finally {
	remove_filter( 'wp_insert_post_empty_content', $fail_post_filter, 99 );
}
mcp_assert( is_wp_error( $abort_res ), '#571 Failed wp_update_post must return WP_Error.' );
$lock_a_after_abort = mcp_call( 'get-database', array( 'databaseId' => $lock_a_id ) )['database'];
$lock_c_after_abort = mcp_call( 'get-database', array( 'databaseId' => $lock_c_id ) )['database'];
mcp_assert(
	4 === (int) $lock_a_after_abort['schemaVersion']
	&& 'Schema Lock Alpha Renamed' === $lock_a_after_abort['title']
	&& ! in_array( 'aborted_gamma_link', array_column( $lock_a_after_abort['fields'], 'id' ), true ),
	'#571 Failed wp_update_post must leave source title, schema, and schemaVersion untouched.'
);
mcp_assert(
	1 === (int) $lock_c_after_abort['schemaVersion']
	&& ! in_array( 'aborted_backlink', array_column( $lock_c_after_abort['fields'], 'id' ), true ),
	'#572 Failed wp_update_post must leave reciprocal target schema and schemaVersion untouched.'
);
