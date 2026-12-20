<?php
/**
 * Integration tests for wp-mem database MCP abilities (roadmap #4, #40–42, #54–57).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

// Verify private post-type defaults for databases and records.
mcp_assert( ! is_post_type_viewable( 'wp_mem_db' ), 'Databases must use a non-public post type.' );
mcp_assert( ! is_post_type_viewable( 'wp_mem_record' ), 'Database records must use a non-public post type.' );

// Anonymous callers are denied across database operations.
wp_set_current_user( 0 );
mcp_denied( 'list-databases', array(), 401 );
mcp_denied( 'create-database', array( 'title' => 'Anon DB' ), 401 );

// -----------------------------------------------------------------------------
// #42 — Open a database as its own page (list, create, get, update, delete)
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );

$created_projects = mcp_call(
	'create-database',
	array(
		'title'       => 'Engineering Roadmap',
		'visibility'  => 'workspace',
		'description' => 'Quarterly technical milestones',
		'layout'      => 'board',
	)
);
$projects_db = $created_projects['database'];
$projects_id = (int) $projects_db['id'];

mcp_assert( $projects_id > 0, 'create-database must return a positive database ID.' );
mcp_assert( 'wp_mem_db' === get_post_type( $projects_id ), 'Created database must use wp_mem_db post type.' );
mcp_assert( 'Engineering Roadmap' === $projects_db['title'], 'Database title did not persist.' );
mcp_assert( 'Quarterly technical milestones' === $projects_db['description'], 'Database description did not persist.' );
mcp_assert( 1 === (int) $projects_db['schemaVersion'], 'New database schemaVersion must start at 1.' );
mcp_assert( 'view_board' === $projects_db['defaultViewId'], 'Initial layout preference did not select board default view.' );
mcp_assert( str_contains( (string) $projects_db['link'], '#/database/' . $projects_id ), 'Database link must point to standalone workspace route.' );

// Create a private database that subscribers must never see.
$secret_db = mcp_call( 'create-database', array( 'title' => 'Executive Vault' ) )['database'];
$secret_db_id = (int) $secret_db['id'];
mcp_assert( 'private' === get_post_status( $secret_db_id ), 'Creation must persist private status by default.' );

// Create, update, and delete a temporary database.
$temp_db = mcp_call( 'create-database', array( 'title' => 'Scratchpad DB' ) )['database'];
$temp_db_id = (int) $temp_db['id'];
$updated_temp = mcp_call(
	'update-database',
	array(
		'databaseId'    => $temp_db_id,
		'title'         => 'Renamed Scratchpad',
		'description'   => 'Updated workspace description',
		'defaultViewId' => 'view_list',
	)
)['database'];
mcp_assert( 'Renamed Scratchpad' === $updated_temp['title'], 'update-database failed to rename database.' );
mcp_assert( 'Updated workspace description' === $updated_temp['description'], 'update-database failed to update description.' );
mcp_assert( 'view_list' === $updated_temp['defaultViewId'], 'update-database failed to update defaultViewId.' );
mcp_denied( 'update-database', array( 'databaseId' => $temp_db_id ), 422 );

$deleted_temp = mcp_call( 'delete-database', array( 'databaseId' => $temp_db_id ) );
mcp_assert( true === $deleted_temp['deleted'] && $temp_db_id === (int) $deleted_temp['id'], 'delete-database must confirm trashed ID.' );
mcp_assert( 'trash' === get_post_status( $temp_db_id ), 'delete-database must move database to trash.' );
mcp_denied( 'get-database', array( 'databaseId' => $temp_db_id ), 403 );

// Admin directory lists readable non-trashed databases; get-database reopens by ID.
$admin_list = mcp_call( 'list-databases' );
$admin_ids  = array_column( $admin_list['databases'], 'id' );
mcp_assert( true === $admin_list['canCreate'], 'Admin must have canCreate=true.' );
mcp_assert( in_array( $projects_id, $admin_ids, true ), 'Admin directory missing Engineering Roadmap.' );
mcp_assert( in_array( $secret_db_id, $admin_ids, true ), 'Admin directory missing private Executive Vault.' );
mcp_assert( ! in_array( $temp_db_id, $admin_ids, true ), 'Trashed database leaked into list-databases.' );

$reopened = mcp_call( 'get-database', array( 'databaseId' => $projects_id ) );
mcp_assert( $projects_id === (int) $reopened['database']['id'], 'get-database returned wrong database.' );
mcp_assert( ! empty( $reopened['database']['views'] ), 'get-database must return visible views.' );
mcp_assert( str_contains( (string) $reopened['database']['link'], '#/database/' . $projects_id ), 'get-database must return workspace link.' );
mcp_assert( str_ends_with( (string) $reopened['activeView']['link'], '#/database/' . $projects_id . '/' . $reopened['activeView']['id'] ), 'activeView must expose a direct saved-view workspace link.' );
mcp_assert( ! empty( $reopened['people'] ), 'get-database must return minimal people list.' );

// Owner can create a private board view, inspect its direct link, and reopen it via get-database(viewId).
$private_board = mcp_call(
	'create-view',
	array(
		'databaseId' => $projects_id,
		'name'       => 'Owner Private Board',
		'layout'     => 'board',
		'visibility' => 'private',
		'groupBy'    => 'status',
		'sort'       => array( array( 'field' => 'priority', 'direction' => 'desc' ) ),
	)
)['view'];
$private_board_id = (string) $private_board['id'];
mcp_assert( str_ends_with( (string) $private_board['link'], '#/database/' . $projects_id . '/' . $private_board_id ), 'Private board view must return its direct workspace link.' );

$reopened_private = mcp_call(
	'get-database',
	array(
		'databaseId' => $projects_id,
		'viewId'     => $private_board_id,
	)
);
mcp_assert( $private_board_id === (string) $reopened_private['activeView']['id'], 'get-database(viewId) did not activate owner private board.' );
mcp_assert( 'board' === (string) $reopened_private['activeView']['effectiveLayout'], 'get-database(viewId) did not preserve board layout.' );
mcp_assert( str_ends_with( (string) $reopened_private['activeView']['link'], '#/database/' . $projects_id . '/' . $private_board_id ), 'get-database(viewId) activeView link mismatch.' );
mcp_denied( 'get-database', array( 'databaseId' => $projects_id, 'viewId' => 'view_does_not_exist' ), 404 );
mcp_denied( 'get-database', array( 'databaseId' => $projects_id, 'viewId' => '../bad' ), 422 );

// Subscriber directory omits unauthorized private database and private views, and denies mutations/private view reads.
wp_set_current_user( 3 );
$reader_list = mcp_call( 'list-databases' );
$reader_ids  = array_column( $reader_list['databases'], 'id' );
mcp_assert( false === $reader_list['canCreate'], 'Subscriber must have canCreate=false.' );
mcp_assert( in_array( $projects_id, $reader_ids, true ), 'Subscriber should see readable Engineering Roadmap.' );
mcp_assert( ! in_array( $secret_db_id, $reader_ids, true ), 'Subscriber directory leaked private Executive Vault.' );
$reader_projects = mcp_call( 'get-database', array( 'databaseId' => $projects_id ) );
mcp_assert( ! in_array( $private_board_id, array_column( $reader_projects['database']['views'], 'id' ), true ), 'Subscriber database read leaked owner private board.' );
mcp_denied( 'get-database', array( 'databaseId' => $projects_id, 'viewId' => $private_board_id ), 403 );
mcp_denied( 'get-database', array( 'databaseId' => $projects_id, 'viewId' => 'view_does_not_exist' ), 404 );
mcp_denied( 'get-database', array( 'databaseId' => $secret_db_id ), 403 );
mcp_denied( 'get-database', array( 'databaseId' => $secret_db_id, 'viewId' => 'view_table' ), 403 );
mcp_denied( 'create-database', array( 'title' => 'Unauthorized DB' ), 403 );
mcp_denied( 'update-database', array( 'databaseId' => $projects_id, 'title' => 'Hijacked' ), 403 );
mcp_denied( 'delete-database', array( 'databaseId' => $projects_id ), 403 );

// Deleting the private board makes subsequent get-database(viewId) return 404 safely.
wp_set_current_user( 1 );
mcp_call( 'delete-view', array( 'databaseId' => $projects_id, 'viewId' => $private_board_id ) );
mcp_denied( 'get-database', array( 'databaseId' => $projects_id, 'viewId' => $private_board_id ), 404 );
mcp_feature( 42 );

// -----------------------------------------------------------------------------
// #4 — Create a page inside a collection
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$alpha_db = mcp_call( 'create-database', array( 'title' => 'Collection Alpha', 'visibility' => 'workspace' ) )['database'];
$beta_db  = mcp_call( 'create-database', array( 'title' => 'Collection Beta' ) )['database'];
$alpha_id = (int) $alpha_db['id'];
$beta_id  = (int) $beta_db['id'];

$alpha_created = mcp_call(
	'create-record',
	array(
		'databaseId' => $alpha_id,
		'title'      => 'Launch brief',
		'content'    => '<!-- wp:paragraph --><p>Alpha collection body text.</p><!-- /wp:paragraph -->',
		'fields'     => array(
			'status' => 'In progress',
			'notes'  => 'Ready for review',
		),
	)
);
$alpha_rec = $alpha_created['record'];
$alpha_rec_id = (int) $alpha_rec['id'];

mcp_assert( true === $alpha_created['ok'], 'create-record must return ok=true.' );
mcp_assert( $alpha_id === (int) $alpha_rec['dbId'], 'create-record must return owning collection dbId.' );
mcp_assert( $alpha_rec_id > 0, 'create-record must return new record page ID.' );
mcp_assert( 'wp_mem_record' === get_post_type( $alpha_rec_id ), 'Collection record must be stored as wp_mem_record, not public page.' );
mcp_assert( str_contains( (string) $alpha_rec['content'], 'Alpha collection body text.' ), 'Record body content was not stored.' );

// Verify record stays out of public Pages queries and anonymous REST access.
$public_pages = get_posts(
	array(
		'post_type'      => 'page',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
mcp_assert( ! in_array( $alpha_rec_id, $public_pages, true ), 'Database record must not appear in public Pages query.' );
wp_set_current_user( 0 );
mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/wp_mem_record/' . $alpha_rec_id ) )->get_status(), 'Anonymous REST access to record must be forbidden.' );
wp_set_current_user( 1 );

$alpha_read = mcp_call(
	'get-record',
	array(
		'databaseId' => $alpha_id,
		'recordId'   => $alpha_rec_id,
	)
);
mcp_assert( 'In progress' === $alpha_read['record']['fields']['status'], 'Record field did not round-trip in Alpha.' );
mcp_assert( str_contains( (string) $alpha_read['record']['content'], 'Alpha collection body text.' ), 'Record content did not round-trip in Alpha.' );

$beta_read = mcp_call( 'get-database', array( 'databaseId' => $beta_id ) );
mcp_assert( 0 === count( $beta_read['records'] ), 'Creating a record in Alpha must leave Beta unchanged.' );

wp_set_current_user( 3 );
mcp_denied(
	'create-record',
	array(
		'databaseId' => $alpha_id,
		'title'      => 'Subscriber injection',
	),
	403
);
mcp_feature( 4 );

// -----------------------------------------------------------------------------
// #40 — Store records as pages in a database (body + fields sync, context, guest grant)
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$updated_alpha = mcp_call(
	'update-record',
	array(
		'databaseId' => $alpha_id,
		'recordId'   => $alpha_rec_id,
		'revision'   => (int) $alpha_rec['revision'],
		'title'      => 'Launch brief v2',
		'content'    => '<!-- wp:paragraph --><p>Updated body copy synced with properties.</p><!-- /wp:paragraph -->',
		'fields'     => array(
			'status' => 'Review',
			'notes'  => 'Synced notes',
		),
	)
)['record'];
mcp_assert( 2 === (int) $updated_alpha['revision'], 'update-record must advance revision.' );
mcp_assert( 'Launch brief v2' === $updated_alpha['title'], 'Updated record title missing.' );
mcp_assert( str_contains( (string) $updated_alpha['content'], 'Updated body copy synced with properties.' ), 'Updated body content missing.' );

$alpha_record_again = mcp_call(
	'get-record',
	array(
		'databaseId' => $alpha_id,
		'recordId'   => $alpha_rec_id,
	)
)['record'];
$alpha_db_again = mcp_call( 'get-database', array( 'databaseId' => $alpha_id ) );
mcp_assert( 'Review' === $alpha_record_again['fields']['status'] && 'Synced notes' === $alpha_record_again['fields']['notes'], 'Record read did not reflect updates.' );
mcp_assert( str_contains( (string) $alpha_record_again['content'], 'Updated body copy synced with properties.' ), 'Record read lost updated body.' );
mcp_assert( 1 === count( $alpha_db_again['records'] ) && 'Review' === $alpha_db_again['records'][0]['fields']['status'], 'Database read did not reflect record update.' );

// Record context distinguishes database records from ordinary pages.
$ctx_record = mcp_call( 'get-record-context', array( 'recordId' => $alpha_rec_id ) );
mcp_assert( true === $ctx_record['isRecord'] && $alpha_id === (int) $ctx_record['database']['id'], 'get-record-context must identify database record.' );

$ordinary_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Standalone Memo',
		'post_content' => '<!-- wp:paragraph --><p>Not in any database.</p><!-- /wp:paragraph -->',
	)
);
$ctx_page = mcp_call( 'get-record-context', array( 'recordId' => $ordinary_page_id ) );
mcp_assert( false === $ctx_page['isRecord'], 'Ordinary page must return isRecord=false.' );

// Mismatched databaseId is denied on both get-record and update-record.
mcp_denied( 'get-record', array( 'databaseId' => $beta_id, 'recordId' => $alpha_rec_id ), 403 );
mcp_denied(
	'update-record',
	array(
		'databaseId' => $beta_id,
		'recordId'   => $alpha_rec_id,
		'revision'   => (int) $updated_alpha['revision'],
		'fields'     => array( 'notes' => 'Wrong db' ),
	),
	403
);

// An explicitly permitted guest (subscriber with a page-scoped edit sharing grant) can update the record without edit_pages.
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		$alpha_rec_id,
		array(
			array(
				'id'         => 'grant_guest_edit',
				'page_id'    => $alpha_rec_id,
				'user_id'    => 3,
				'level'      => 'edit',
				'granted_by' => 1,
				'created_at' => time(),
				'expires_at' => 0,
				'revoked_at' => 0,
			),
		)
	);
	wp_set_current_user( 3 );
	$guest_edited = mcp_call(
		'update-record',
		array(
			'databaseId' => $alpha_id,
			'recordId'   => $alpha_rec_id,
			'revision'   => (int) $updated_alpha['revision'],
			'fields'     => array( 'notes' => 'Edited by explicitly granted guest' ),
		)
	)['record'];
	mcp_assert( 'Edited by explicitly granted guest' === $guest_edited['fields']['notes'], 'Explicitly granted guest must be able to edit record.' );
	mcp_assert( 3 === (int) $guest_edited['lastEditor']['id'], 'Guest edit must record subscriber as lastEditor.' );

	// Revoke guest grant and verify subscriber is denied again.
	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( $alpha_rec_id, array() );
	wp_set_current_user( 3 );
	mcp_denied(
		'update-record',
		array(
			'databaseId' => $alpha_id,
			'recordId'   => $alpha_rec_id,
			'revision'   => (int) $guest_edited['revision'],
			'fields'     => array( 'notes' => 'Should fail after revoke' ),
		),
		403
	);
}

// Private record context and reads are hidden from subscribers.
wp_set_current_user( 1 );
$private_rec_id = (int) mcp_call(
	'create-record',
	array(
		'databaseId' => $alpha_id,
		'title'      => 'Confidential Alpha Row',
	)
)['record']['id'];
mcp_assert( 'private' === get_post_status( $private_rec_id ), 'Creation must persist private status by default.' );
wp_set_current_user( 3 );
mcp_denied( 'get-record', array( 'databaseId' => $alpha_id, 'recordId' => $private_rec_id ), 403 );
mcp_denied( 'get-record-context', array( 'recordId' => $private_rec_id ), 403 );
mcp_feature( 40 );

// -----------------------------------------------------------------------------
// #41 — Typed fields, automatic metadata & stale-write protection
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$budget_db = mcp_call( 'create-database', array( 'title' => 'Budget Tracker' ) )['database'];
$budget_id = (int) $budget_db['id'];

$next_schema   = $budget_db['fields'];
$next_schema[] = array(
	'id'      => 'approved',
	'name'    => 'Approved',
	'type'    => 'boolean',
	'default' => false,
);

// Schema updates require schemaVersion.
mcp_denied(
	'update-database',
	array(
		'databaseId' => $budget_id,
		'fields'     => $next_schema,
	),
	422
);

$updated_budget = mcp_call(
	'update-database',
	array(
		'databaseId'    => $budget_id,
		'schemaVersion' => (int) $budget_db['schemaVersion'],
		'fields'        => $next_schema,
	)
)['database'];
mcp_assert( 2 === (int) $updated_budget['schemaVersion'], 'Schema update must increment schemaVersion.' );
mcp_assert( in_array( 'approved', array_column( $updated_budget['fields'], 'id' ), true ), 'Custom boolean field did not persist.' );

// Stale schemaVersion is rejected with 409 without losing saved schema.
mcp_denied(
	'update-database',
	array(
		'databaseId'    => $budget_id,
		'schemaVersion' => 1,
		'fields'        => $budget_db['fields'],
	),
	409
);
$budget_after_stale = mcp_call( 'get-database', array( 'databaseId' => $budget_id ) )['database'];
mcp_assert( in_array( 'approved', array_column( $budget_after_stale['fields'], 'id' ), true ), 'Stale schema write clobbered approved field.' );

// Create record with every typed field populated.
$spend_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $budget_id,
		'title'      => 'Q2 Cloud Spend',
		'fields'     => array(
			'status'   => 'In progress',
			'due_date' => '2026-06-15',
			'owner'    => 2,
			'priority' => 3.5,
			'tags'     => array( 'Engineering', 'Docs' ),
			'notes'    => 'Reserved instances',
			'approved' => true,
		),
	)
)['record'];
$spend_id = (int) $spend_rec['id'];
mcp_assert( 1 === (int) $spend_rec['creator']['id'], 'Creator must be admin (1).' );
mcp_assert( 1 === (int) $spend_rec['lastEditor']['id'], 'Initial lastEditor must be admin (1).' );
mcp_assert( true === $spend_rec['fields']['approved'], 'Boolean field did not persist.' );
mcp_assert( 3.5 === (float) $spend_rec['fields']['priority'], 'Number field did not persist.' );
mcp_assert( 2 === (int) $spend_rec['fields']['owner'], 'Person field did not persist.' );
mcp_assert( '2026-06-15' === $spend_rec['fields']['due_date'], 'Date field did not persist.' );

// Edit as editor (2): creator stays admin (1), lastEditor becomes editor (2).
wp_set_current_user( 2 );
$editor_saved = mcp_call(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $spend_rec['revision'],
		'fields'     => array(
			'status' => 'Review',
			'notes'  => 'Editor verified spend',
		),
	)
)['record'];
mcp_assert( 1 === (int) $editor_saved['creator']['id'], 'Editor update must preserve original creator.' );
mcp_assert( 2 === (int) $editor_saved['lastEditor']['id'], 'Editor update must set lastEditor to editor (2).' );
mcp_assert( 2 === (int) $editor_saved['revision'], 'Editor update must advance revision.' );

// Reject invalid values across all six typed properties, missing revision, metadata override, stale revision, and denied subscriber writes.
wp_set_current_user( 1 );
$denied_status = mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'status' => 'NotAStatus' ),
	),
	422
);
mcp_assert( ! empty( $denied_status['data']['errors']['status'] ), 'Invalid status must return a status field error.' );
$denied_tags = mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'tags' => array( 'UnlistedTag' ) ),
	),
	422
);
mcp_assert( ! empty( $denied_tags['data']['errors']['tags'] ), 'Unlisted tag must return a tags field error.' );
$denied_date = mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'due_date' => '2027-02-29' ),
	),
	422
);
mcp_assert( ! empty( $denied_date['data']['errors']['due_date'] ), 'Invalid calendar date must return a due_date field error.' );
$denied_priority = mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'priority' => 'not numeric' ),
	),
	422
);
mcp_assert( ! empty( $denied_priority['data']['errors']['priority'] ), 'Non-numeric priority must return a priority field error.' );
$denied_owner = mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'owner' => 7777777 ),
	),
	422
);
mcp_assert( ! empty( $denied_owner['data']['errors']['owner'] ), 'Unknown person must return an owner field error.' );
mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'notes' => array( 'x' => 'test' ) ),
	),
	400
);
mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'fields'     => array( 'notes' => 'Missing revision' ),
	),
	400
);
mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'creator'    => array( 'id' => 2, 'name' => 'Spoofed' ),
		'fields'     => array( 'notes' => 'Metadata spoof' ),
	),
	400
);
mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => 1,
		'fields'     => array( 'notes' => 'Stale admin overwrite' ),
	),
	409
);
wp_set_current_user( 3 );
mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $editor_saved['revision'],
		'fields'     => array( 'tags' => array( 'Urgent' ) ),
	),
	403
);
wp_set_current_user( 1 );

$spend_persisted = mcp_call(
	'get-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
	)
)['record'];
mcp_assert( 'Review' === $spend_persisted['fields']['status'], 'Rejected writes must not change status.' );
mcp_assert( array( 'Engineering', 'Docs' ) === $spend_persisted['fields']['tags'], 'Rejected writes must not change tags.' );
mcp_assert( 3.5 === (float) $spend_persisted['fields']['priority'], 'Rejected writes must not change priority.' );
mcp_assert( 2 === (int) $spend_persisted['fields']['owner'], 'Rejected writes must not change owner.' );
mcp_assert( '2026-06-15' === $spend_persisted['fields']['due_date'], 'Rejected writes must not change due_date.' );
mcp_assert( 'Editor verified spend' === $spend_persisted['fields']['notes'], 'Stale write clobbered editor notes.' );
mcp_assert( $spend_rec['createdAt'] === $spend_persisted['createdAt'], 'Creation timestamp must stay unchanged.' );
mcp_assert( 1 === (int) $spend_persisted['creator']['id'] && 2 === (int) $spend_persisted['lastEditor']['id'], 'Metadata corrupted after rejected writes.' );

// Correcting the rejected unlisted tag to a valid tag succeeds and preserves creator metadata.
$corrected_tags = mcp_call(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => (int) $spend_persisted['revision'],
		'fields'     => array( 'tags' => array( 'Docs', 'Urgent' ) ),
	)
)['record'];
mcp_assert( array( 'Docs', 'Urgent' ) === $corrected_tags['fields']['tags'], 'Corrected valid tags did not save.' );
mcp_assert( 1 === (int) $corrected_tags['creator']['id'] && $spend_rec['createdAt'] === $corrected_tags['createdAt'], 'Tag correction must preserve creator and createdAt.' );
$spend_persisted = $corrected_tags;

// A native WordPress editor save also advances revision and rejects stale MCP updates.
$rev_before_native = (int) $spend_persisted['revision'];
wp_update_post(
	array(
		'ID'           => $spend_id,
		'post_content' => '<!-- wp:paragraph --><p>Saved in block editor.</p><!-- /wp:paragraph -->',
	)
);
mcp_denied(
	'update-record',
	array(
		'databaseId' => $budget_id,
		'recordId'   => $spend_id,
		'revision'   => $rev_before_native,
		'fields'     => array( 'notes' => 'Should conflict with native save' ),
	),
	409
);
mcp_feature( 41 );

// -----------------------------------------------------------------------------
// #54 — Link records across databases & exclude inaccessible targets
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$client_projects_id = (int) mcp_call( 'create-database', array( 'title' => 'Client Projects', 'visibility' => 'workspace' ) )['database']['id'];
$pub_project_id     = (int) mcp_call( 'create-record', array( 'databaseId' => $client_projects_id, 'title' => 'Public Project', 'visibility' => 'workspace' ) )['record']['id'];
$secret_project_id  = (int) mcp_call( 'create-record', array( 'databaseId' => $client_projects_id, 'title' => 'Secret Project' ) )['record']['id'];
mcp_assert( 'private' === get_post_status( $secret_project_id ), 'Creation must persist private status by default.' );

$shared_tasks_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Shared Tasks',
		'visibility' => 'workspace',
		'fields'     => array(
			array(
				'id'      => 'status',
				'name'    => 'Status',
				'type'    => 'status',
				'options' => array( 'To do', 'Done' ),
				'default' => 'To do',
			),
			array(
				'id'       => 'project',
				'name'     => 'Project',
				'type'     => 'relation',
				'targetDb' => $client_projects_id,
			),
		),
	)
)['database'];
$shared_tasks_id = (int) $shared_tasks_db['id'];

$admin_opts_all    = mcp_call( 'list-relation-options', array( 'databaseId' => $client_projects_id ) )['options'];
$admin_opts_search = mcp_call( 'list-relation-options', array( 'databaseId' => $client_projects_id, 'search' => 'Public' ) )['options'];
mcp_assert( 2 === count( $admin_opts_all ), 'Admin must see both relation target options.' );
mcp_assert( 1 === count( $admin_opts_search ) && $pub_project_id === (int) $admin_opts_search[0]['id'], 'Relation option search filter failed.' );

$handoff = mcp_call(
	'create-record',
	array(
		'databaseId' => $shared_tasks_id,
		'title'      => 'Client handoff',
		'visibility' => 'workspace',
		'fields'     => array(
			'status'  => 'To do',
			'project' => array( $pub_project_id, $secret_project_id ),
		),
	)
)['record'];
$handoff_id = (int) $handoff['id'];
mcp_assert( array( $pub_project_id, $secret_project_id ) === $handoff['fields']['project'], 'Admin link failed to save both targets.' );

// Reject linking a record from a different database.
mcp_denied(
	'update-record',
	array(
		'databaseId' => $shared_tasks_id,
		'recordId'   => $handoff_id,
		'revision'   => (int) $handoff['revision'],
		'fields'     => array( 'project' => array( $alpha_rec_id ) ),
	),
	422
);

// Subscriber sees only Public Project in options, record read, and database read.
wp_set_current_user( 3 );
$reader_opts = mcp_call( 'list-relation-options', array( 'databaseId' => $client_projects_id ) )['options'];
mcp_assert( array( $pub_project_id ) === array_column( $reader_opts, 'id' ), 'Inaccessible target leaked into relation options.' );
mcp_denied( 'list-relation-options', array( 'databaseId' => $secret_db_id ), 403 );

$reader_handoff = mcp_call(
	'get-record',
	array(
		'databaseId' => $shared_tasks_id,
		'recordId'   => $handoff_id,
	)
)['record'];
mcp_assert( array( $pub_project_id ) === $reader_handoff['fields']['project'], 'Inaccessible relation ID leaked in get-record fields.' );
mcp_assert( array( $pub_project_id ) === array_column( $reader_handoff['resolvedRelations']['project'], 'id' ), 'Inaccessible relation title leaked in resolvedRelations.' );

$reader_tasks_db = mcp_call( 'get-database', array( 'databaseId' => $shared_tasks_id ) );
mcp_assert( array( $pub_project_id ) === $reader_tasks_db['records'][0]['fields']['project'], 'Inaccessible relation leaked in get-database.' );

// Admin removes the relation cleanly.
wp_set_current_user( 1 );
// A template with a private relation default must not leak the private target ID to subscribers.
$rel_tpl_id = (string) mcp_call(
	'create-database-template',
	array(
		'databaseId' => $shared_tasks_id,
		'name'       => 'Client kickoff',
		'fields'     => array( 'project' => array( $pub_project_id, $secret_project_id ) ),
	)
)['template']['id'];
wp_set_current_user( 3 );
$reader_rel_tpls = mcp_call( 'list-database-templates', array( 'databaseId' => $shared_tasks_id ) )['templates'];
mcp_assert( array( $pub_project_id ) === $reader_rel_tpls[0]['fields']['project'], 'Private relation default leaked in list-database-templates.' );
$reader_rel_db = mcp_call( 'get-database', array( 'databaseId' => $shared_tasks_id ) )['database'];
mcp_assert( array( $pub_project_id ) === $reader_rel_db['templates'][0]['fields']['project'], 'Private relation default leaked in get-database templates.' );
wp_set_current_user( 1 );
mcp_call( 'delete-database-template', array( 'databaseId' => $shared_tasks_id, 'templateId' => $rel_tpl_id ) );

$unlinked = mcp_call(
	'update-record',
	array(
		'databaseId' => $shared_tasks_id,
		'recordId'   => $handoff_id,
		'revision'   => (int) $handoff['revision'],
		'fields'     => array( 'project' => array() ),
	)
)['record'];
mcp_assert( array() === $unlinked['fields']['project'] && array() === $unlinked['resolvedRelations']['project'], 'Relation removal failed.' );
mcp_feature( 54 );

// -----------------------------------------------------------------------------
// #55 — Show a relationship from both ends (reciprocal pairing, reassignment, two-sided auth)
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$programs_id = (int) mcp_call( 'create-database', array( 'title' => 'Programs', 'visibility' => 'workspace' ) )['database']['id'];
$apollo_id   = (int) mcp_call( 'create-record', array( 'databaseId' => $programs_id, 'title' => 'Apollo', 'visibility' => 'workspace' ) )['record']['id'];
$gemini_id   = (int) mcp_call( 'create-record', array( 'databaseId' => $programs_id, 'title' => 'Gemini', 'visibility' => 'workspace' ) )['record']['id'];

$work_items_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Work Items',
		'visibility' => 'workspace',
		'fields'     => array(
			array(
				'id'      => 'status',
				'name'    => 'Status',
				'type'    => 'status',
				'options' => array( 'To do', 'In progress', 'Done' ),
				'default' => 'To do',
			),
			array(
				'id'      => 'notes',
				'name'    => 'Notes',
				'type'    => 'text',
				'default' => '',
			),
			array(
				'id'             => 'program',
				'name'           => 'Program',
				'type'           => 'relation',
				'targetDb'       => $programs_id,
				'reciprocalName' => 'Linked items',
			),
		),
	)
)['database'];
$work_items_id = (int) $work_items_db['id'];

$program_field = null;
foreach ( $work_items_db['fields'] as $field_def ) {
	if ( 'program' === $field_def['id'] ) {
		$program_field = $field_def;
	}
}
mcp_assert( is_array( $program_field ) && 'linked_items' === ( $program_field['reciprocalFieldId'] ?? '' ), 'Reciprocal field did not auto-pair on create-database.' );

$programs_refreshed = mcp_call( 'get-database', array( 'databaseId' => $programs_id ) )['database'];
mcp_assert( in_array( 'linked_items', array_column( $programs_refreshed['fields'], 'id' ), true ), 'Target database missing auto-created reciprocal field.' );

// Create bidirectional link Draft Spec <-> Apollo.
$spec_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $work_items_id,
		'title'      => 'Draft Spec',
		'fields'     => array(
			'status'  => 'To do',
			'program' => array( $apollo_id ),
		),
	)
)['record'];
$spec_id = (int) $spec_rec['id'];

$apollo_after_link = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $apollo_id ) )['record'];
mcp_assert( array( $spec_id ) === $apollo_after_link['fields']['linked_items'], 'Reciprocal link missing on Apollo.' );

// Reassign Draft Spec from Apollo to Gemini and verify both old and new endpoints.
$spec_reassigned = mcp_call(
	'update-record',
	array(
		'databaseId' => $work_items_id,
		'recordId'   => $spec_id,
		'revision'   => (int) $spec_rec['revision'],
		'fields'     => array( 'program' => array( $gemini_id ) ),
	)
)['record'];

$apollo_after_move = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $apollo_id ) )['record'];
$gemini_after_move = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $gemini_id ) )['record'];
mcp_assert( array() === $apollo_after_move['fields']['linked_items'], 'Old reciprocal endpoint (Apollo) still retained link.' );
mcp_assert( array( $spec_id ) === $gemini_after_move['fields']['linked_items'], 'New reciprocal endpoint (Gemini) missing link.' );

// Two-sided permission enforcement on record edits: subscriber with edit grant on Draft Spec ONLY cannot alter reciprocal link.
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		$spec_id,
		array(
			array(
				'id'         => 'grant_spec_only',
				'page_id'    => $spec_id,
				'user_id'    => 3,
				'level'      => 'edit',
				'granted_by' => 1,
				'created_at' => time(),
				'expires_at' => 0,
				'revoked_at' => 0,
			),
		)
	);
	wp_set_current_user( 3 );
	// Non-relation edit on Draft Spec succeeds.
	$spec_guest_note = mcp_call(
		'update-record',
		array(
			'databaseId' => $work_items_id,
			'recordId'   => $spec_id,
			'revision'   => (int) $spec_reassigned['revision'],
			'fields'     => array( 'notes' => 'Guest note allowed' ),
		)
	)['record'];
	mcp_assert( 'Guest note allowed' === $spec_guest_note['fields']['notes'], 'Guest should be able to edit non-relation field on granted record.' );

	// Attempting to reassign reciprocal relation fails with 403 because subscriber cannot edit Gemini/Apollo.
	mcp_denied(
		'update-record',
		array(
			'databaseId' => $work_items_id,
			'recordId'   => $spec_id,
			'revision'   => (int) $spec_guest_note['revision'],
			'fields'     => array( 'program' => array( $apollo_id ) ),
		),
		403
	);

	// Both sides remain completely unchanged after denied reverse edit.
	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( $spec_id, array() );
	$spec_check   = mcp_call( 'get-record', array( 'databaseId' => $work_items_id, 'recordId' => $spec_id ) )['record'];
	$gemini_check = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $gemini_id ) )['record'];
	$apollo_check = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $apollo_id ) )['record'];
	mcp_assert( array( $gemini_id ) === $spec_check['fields']['program'], 'Denied reverse edit mutated source record.' );
	mcp_assert( array( $spec_id ) === $gemini_check['fields']['linked_items'], 'Denied reverse edit mutated Gemini reciprocal link.' );
	mcp_assert( array() === $apollo_check['fields']['linked_items'], 'Denied reverse edit mutated Apollo reciprocal link.' );
}

// Two-sided permission enforcement on schema reciprocal pairing: user who owns Source DB but cannot edit Programs is denied 403.
wp_set_current_user( 1 );
$limited_editor_id = wp_insert_user(
	array(
		'user_login' => 'limited_db_author',
		'user_email' => 'limited_db_author@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
$limited_user = new WP_User( $limited_editor_id );
$limited_user->add_cap( 'edit_pages' );
$limited_user->add_cap( 'publish_pages' );

wp_set_current_user( $limited_editor_id );
$own_db = mcp_call( 'create-database', array( 'title' => 'Author Owned DB', 'visibility' => 'workspace' ) )['database'];
$own_fields   = $own_db['fields'];
$own_fields[] = array(
	'id'             => 'prog',
	'name'           => 'Program',
	'type'           => 'relation',
	'targetDb'       => $programs_id,
	'reciprocalName' => 'Unauthorized Reverse Field',
);
mcp_denied(
	'update-database',
	array(
		'databaseId'    => (int) $own_db['id'],
		'schemaVersion' => (int) $own_db['schemaVersion'],
		'fields'        => $own_fields,
	),
	403
);
wp_set_current_user( 1 );
$programs_unchanged = mcp_call( 'get-database', array( 'databaseId' => $programs_id ) )['database'];
mcp_assert( ! in_array( 'unauthorized_reverse_field', array_column( $programs_unchanged['fields'], 'id' ), true ), 'Denied reciprocal schema edit mutated target database.' );

// Also verify create-record denies reciprocal link when caller can create in own DB but cannot edit target record.
$admin_paired_fields   = $own_db['fields'];
$admin_paired_fields[] = array(
	'id'             => 'prog',
	'name'           => 'Program',
	'type'           => 'relation',
	'targetDb'       => $programs_id,
	'reciprocalName' => 'Author Items',
);
mcp_call(
	'update-database',
	array(
		'databaseId'    => (int) $own_db['id'],
		'schemaVersion' => (int) $own_db['schemaVersion'],
		'fields'        => $admin_paired_fields,
	)
);
wp_set_current_user( $limited_editor_id );
mcp_denied(
	'create-record',
	array(
		'databaseId' => (int) $own_db['id'],
		'title'      => 'Blocked reciprocal creation',
		'fields'     => array( 'prog' => array( $apollo_id ) ),
	),
	403
);
wp_set_current_user( 1 );
mcp_assert( 0 === count( mcp_call( 'get-database', array( 'databaseId' => (int) $own_db['id'] ) )['records'] ), 'Denied reciprocal create-record must not leave an orphan record.' );
$apollo_still_clean = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $apollo_id ) )['record'];
mcp_assert( array() === $apollo_still_clean['fields']['author_items'], 'Denied reciprocal create-record mutated target record.' );
mcp_feature( 55 );

// A database author may edit their own definitions and templates while a
// relation target on somebody else's database has become private.
$source = array( 'databaseId' => (int) $own_db['id'] );
mcp_call( 'create-database-template', $source + array(
	'name'   => 'Program follow-up',
	'fields' => array( 'prog' => array( $apollo_id ) ),
) );
wp_update_post( array( 'ID' => $apollo_id, 'post_status' => 'private' ) );
$limited_user->add_cap( 'edit_published_pages' );
wp_set_current_user( $limited_editor_id );
mcp_denied( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $apollo_id ), 403 );
$updated_source = mcp_call( 'update-database', $source + array( 'title' => 'Updated owner database' ) );
mcp_assert( array() === $updated_source['database']['templates'][0]['fields']['prog'], 'Updating a database disclosed a private template relation' );
$added = mcp_call( 'create-database-template', $source + array( 'name' => 'Another template' ) );
mcp_assert( array() === $added['templates'][0]['fields']['prog'], 'Creating a template disclosed a private relation' );
$remaining = mcp_call( 'delete-database-template', $source + array( 'templateId' => $added['template']['id'] ) );
mcp_assert( array() === $remaining['templates'][0]['fields']['prog'], 'Deleting a template disclosed a private relation' );
wp_set_current_user( 1 );
$admin_defaults = mcp_call( 'list-database-templates', $source );
mcp_assert( array( $apollo_id ) === $admin_defaults['templates'][0]['fields']['prog'], 'Redaction must not rewrite the saved relation' );

// -----------------------------------------------------------------------------
// #56 — Templates for recurring database entries (list, create, delete)
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$bugs_id = (int) mcp_call( 'create-database', array( 'title' => 'Bug Tracker', 'visibility' => 'workspace' ) )['database']['id'];

$initial_tpls = mcp_call( 'list-database-templates', array( 'databaseId' => $bugs_id ) );
mcp_assert( array() === $initial_tpls['templates'] && true === $initial_tpls['canEdit'], 'New database should start with empty template list.' );

$bug_tpl_res = mcp_call(
	'create-database-template',
	array(
		'databaseId'  => $bugs_id,
		'name'        => 'Bug report',
		'description' => 'Standard triage template',
		'fields'      => array(
			'status'   => 'In progress',
			'priority' => 1,
			'notes'    => 'Include reproduction steps',
		),
		'content'     => '<!-- wp:paragraph --><p>Steps to reproduce the issue.</p><!-- /wp:paragraph -->',
	)
);
$bug_tpl    = $bug_tpl_res['template'];
$bug_tpl_id = (string) $bug_tpl['id'];
mcp_assert( '' !== $bug_tpl_id && $bugs_id === (int) $bug_tpl['dbId'], 'create-database-template must return template ID and dbId.' );
mcp_assert( 'In progress' === $bug_tpl['fields']['status'], 'Template default fields did not save.' );

// Reject invalid template defaults.
mcp_denied(
	'create-database-template',
	array(
		'databaseId' => $bugs_id,
		'name'       => 'Invalid defaults',
		'fields'     => array( 'status' => 'BogusStatus' ),
	),
	422
);

$listed_tpls = mcp_call( 'list-database-templates', array( 'databaseId' => $bugs_id ) );
mcp_assert( 1 === count( $listed_tpls['templates'] ) && $bug_tpl_id === $listed_tpls['templates'][0]['id'], 'list-database-templates missing saved template.' );

// Subscriber can list readable DB templates (canEdit=false) but cannot create or delete them.
wp_set_current_user( 3 );
$reader_tpls = mcp_call( 'list-database-templates', array( 'databaseId' => $bugs_id ) );
mcp_assert( false === $reader_tpls['canEdit'] && 1 === count( $reader_tpls['templates'] ), 'Subscriber should list templates read-only.' );
mcp_denied( 'list-database-templates', array( 'databaseId' => $secret_db_id ), 403 );
mcp_denied( 'create-database-template', array( 'databaseId' => $bugs_id, 'name' => 'Sneaky' ), 403 );
mcp_denied( 'delete-database-template', array( 'databaseId' => $bugs_id, 'templateId' => $bug_tpl_id ), 403 );

// Create a record from Bug report, then delete Bug report and confirm existing record stays intact.
wp_set_current_user( 1 );
$bug_rec_id = (int) mcp_call(
	'create-record',
	array(
		'databaseId' => $bugs_id,
		'title'      => 'Checkout 500 error',
		'templateId' => $bug_tpl_id,
	)
)['record']['id'];

mcp_denied( 'delete-database-template', array( 'databaseId' => $bugs_id, 'templateId' => '../invalid' ), 400 );
$after_delete = mcp_call(
	'delete-database-template',
	array(
		'databaseId' => $bugs_id,
		'templateId' => $bug_tpl_id,
	)
);
mcp_assert( array() === $after_delete['templates'], 'delete-database-template did not remove template.' );

$bug_rec_after = mcp_call( 'get-record', array( 'databaseId' => $bugs_id, 'recordId' => $bug_rec_id ) )['record'];
mcp_assert( 'In progress' === $bug_rec_after['fields']['status'], 'Deleting template altered existing record status.' );
mcp_assert( 'Include reproduction steps' === $bug_rec_after['fields']['notes'], 'Deleting template altered existing record notes.' );
mcp_assert( str_contains( (string) $bug_rec_after['content'], 'Steps to reproduce the issue.' ), 'Deleting template altered existing record body.' );
mcp_feature( 56 );

// -----------------------------------------------------------------------------
// #57 — Use a template for a new record's page (blank vs templated, overrides, cross-DB denial)
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$incidents_id = (int) mcp_call( 'create-database', array( 'title' => 'Incidents' ) )['database']['id'];
$incident_tpl = mcp_call(
	'create-database-template',
	array(
		'databaseId' => $incidents_id,
		'name'       => 'Incident Review',
		'fields'     => array(
			'status'   => 'Review',
			'priority' => 1,
			'notes'    => 'Postmortem required',
		),
		'content'    => '<!-- wp:paragraph --><p>Root cause summary goes here.</p><!-- /wp:paragraph -->',
	)
)['template'];
$incident_tpl_id = (string) $incident_tpl['id'];

// Create another database with its own template to test cross-DB rejection.
$other_db_id  = (int) mcp_call( 'create-database', array( 'title' => 'Other Collection' ) )['database']['id'];
$other_tpl_id = (string) mcp_call(
	'create-database-template',
	array(
		'databaseId' => $other_db_id,
		'name'       => 'Foreign template',
		'fields'     => array( 'notes' => 'Wrong database' ),
	)
)['template']['id'];

// Blank record does not inherit template defaults or body.
$blank_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $incidents_id,
		'title'      => 'Ad-hoc scratch note',
	)
)['record'];
mcp_assert( 'To do' === $blank_rec['fields']['status'], 'Blank record should use schema default status.' );
mcp_assert( '' === $blank_rec['fields']['notes'], 'Blank record must not inherit template notes.' );
mcp_assert( '' === trim( (string) $blank_rec['content'] ), 'Blank record must not inherit template body.' );

// Templated record merges schema defaults < template defaults < explicit field overrides and keeps template body.
$templated_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $incidents_id,
		'title'      => 'API outage 2026-05',
		'templateId' => $incident_tpl_id,
		'fields'     => array( 'priority' => 2 ),
	)
)['record'];
mcp_assert( 'Review' === $templated_rec['fields']['status'], 'Templated record missing template status.' );
mcp_assert( 'Postmortem required' === $templated_rec['fields']['notes'], 'Templated record missing template notes.' );
mcp_assert( 2 === (int) $templated_rec['fields']['priority'], 'Explicit field override must beat template default.' );
mcp_assert( str_contains( (string) $templated_rec['content'], 'Root cause summary goes here.' ), 'Templated record missing template body content.' );

// Explicit non-empty content overrides template body while preserving template field defaults.
$overridden_body_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $incidents_id,
		'title'      => 'Custom body incident',
		'templateId' => $incident_tpl_id,
		'content'    => '<!-- wp:paragraph --><p>Custom incident write-up.</p><!-- /wp:paragraph -->',
	)
)['record'];
mcp_assert( 'Review' === $overridden_body_rec['fields']['status'], 'Template fields must still apply when content is overridden.' );
mcp_assert( str_contains( (string) $overridden_body_rec['content'], 'Custom incident write-up.' ), 'Explicit content must override template body.' );
mcp_assert( ! str_contains( (string) $overridden_body_rec['content'], 'Root cause summary' ), 'Template body should be replaced by explicit content.' );

// Template belonging to another database is rejected without creating a record.
mcp_denied(
	'create-record',
	array(
		'databaseId' => $incidents_id,
		'title'      => 'Cross-DB template record',
		'templateId' => $other_tpl_id,
	),
	422
);
$incidents_after = mcp_call( 'get-database', array( 'databaseId' => $incidents_id ) );
mcp_assert( 3 === count( $incidents_after['records'] ), 'Rejected cross-DB template must not leave an orphan record.' );
mcp_feature( 57 );
