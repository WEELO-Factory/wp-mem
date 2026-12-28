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

// Limited collaborator with edit grant on Client handoff edits visible relations without dropping owner's hidden Secret Project link (#54).
wp_set_current_user( 1 );
$second_pub_project_id = (int) mcp_call(
	'create-record',
	array(
		'databaseId' => $client_projects_id,
		'title'      => 'Second Public Project',
		'visibility' => 'workspace',
	)
)['record']['id'];

if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		$handoff_id,
		array(
			array(
				'id'         => 'grant_handoff_collab',
				'page_id'    => $handoff_id,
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
	// Limited collaborator cannot link the private target directly by ID.
	mcp_denied(
		'update-record',
		array(
			'databaseId' => $shared_tasks_id,
			'recordId'   => $handoff_id,
			'revision'   => (int) $handoff['revision'],
			'fields'     => array( 'project' => array( $secret_project_id ) ),
		),
		422
	);

	// Changing visible selection via MCP omits restricted details in the response while preserving the owner's hidden link.
	$collab_updated = mcp_call(
		'update-record',
		array(
			'databaseId' => $shared_tasks_id,
			'recordId'   => $handoff_id,
			'revision'   => (int) $handoff['revision'],
			'fields'     => array( 'project' => array( $second_pub_project_id ) ),
		)
	)['record'];
	mcp_assert( array( $second_pub_project_id ) === $collab_updated['fields']['project'], 'Collaborator update response leaked or dropped visible relation.' );
	mcp_assert( array( $second_pub_project_id ) === array_column( $collab_updated['resolvedRelations']['project'], 'id' ), 'Collaborator resolvedRelations leaked hidden target.' );

	// Also verify direct workspace REST PATCH preserves the hidden link and omits restricted details.
	$rest_clear_req = new WP_REST_Request( 'PATCH', '/wp-mem/v1/databases/' . $shared_tasks_id . '/records/' . $handoff_id );
	$rest_clear_req->set_header( 'Content-Type', 'application/json' );
	$rest_clear_req->set_body(
		wp_json_encode(
			array(
				'revision' => (int) $collab_updated['revision'],
				'fields'   => array( 'project' => array() ),
			)
		)
	);
	$rest_clear_res = rest_do_request( $rest_clear_req );
	mcp_assert( 200 === $rest_clear_res->get_status(), 'Collaborator REST relation clear should succeed.' );
	$rest_clear_rec = $rest_clear_res->get_data()['record'];
	mcp_assert( array() === $rest_clear_rec['fields']['project'] && array() === $rest_clear_rec['resolvedRelations']['project'], 'Collaborator REST PATCH leaked hidden target.' );

	// Restore visible link to Second Public Project, rename it by stable ID and confirm owner kept Secret Project throughout.
	$collab_relinked = mcp_call(
		'update-record',
		array(
			'databaseId' => $shared_tasks_id,
			'recordId'   => $handoff_id,
			'revision'   => (int) $rest_clear_rec['revision'],
			'fields'     => array( 'project' => array( $second_pub_project_id ) ),
		)
	)['record'];
	$handoff = $collab_relinked;

	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( $handoff_id, array() );
	$owner_handoff = mcp_call( 'get-record', array( 'databaseId' => $shared_tasks_id, 'recordId' => $handoff_id ) )['record'];
	mcp_assert(
		in_array( $second_pub_project_id, $owner_handoff['fields']['project'], true )
		&& in_array( $secret_project_id, $owner_handoff['fields']['project'], true )
		&& 2 === count( $owner_handoff['fields']['project'] ),
		'Collaborator edits must preserve owner hidden relation link without losing visible edits.'
	);

	// Rename linked target and verify resolvedRelations updates title by stable ID.
	$second_pub_rec = mcp_call( 'get-record', array( 'databaseId' => $client_projects_id, 'recordId' => $second_pub_project_id ) )['record'];
	mcp_call(
		'update-record',
		array(
			'databaseId' => $client_projects_id,
			'recordId'   => $second_pub_project_id,
			'revision'   => (int) $second_pub_rec['revision'],
			'title'      => 'Renamed Public Project',
		)
	);
	$after_rename = mcp_call( 'get-record', array( 'databaseId' => $shared_tasks_id, 'recordId' => $handoff_id ) )['record'];
	$renamed_titles = array_column( $after_rename['resolvedRelations']['project'], 'title', 'id' );
	mcp_assert( 'Renamed Public Project' === ( $renamed_titles[ $second_pub_project_id ] ?? '' ), 'Renamed target title did not update by stable ID.' );
	$handoff = $after_rename;
}

// Admin removes the relation cleanly.
wp_set_current_user( 1 );
// A template with a private relation default must not leak the private target ID to subscribers in either REST or MCP.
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
$reader_rest_db = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $shared_tasks_id ) )->get_data()['database'];
mcp_assert( array( $pub_project_id ) === $reader_rest_db['templates'][0]['fields']['project'], 'Private relation default leaked in workspace REST GET /databases/{id}.' );
$reader_rest_tpls = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $shared_tasks_id . '/templates' ) )->get_data()['templates'];
mcp_assert( array( $pub_project_id ) === $reader_rest_tpls[0]['fields']['project'], 'Private relation default leaked in workspace REST GET /databases/{id}/templates.' );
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

// Direct workspace REST PATCH and POST must also reject one-sided reciprocal setup with 403 without silently creating a one-way field (#55).
$rest_patch_55 = new WP_REST_Request( 'PATCH', '/wp-mem/v1/databases/' . (int) $own_db['id'] );
$rest_patch_55->set_header( 'Content-Type', 'application/json' );
$rest_patch_55->set_body(
	wp_json_encode(
		array(
			'schemaVersion' => (int) $own_db['schemaVersion'],
			'fields'        => $own_fields,
		)
	)
);
$rest_patch_55_res = rest_do_request( $rest_patch_55 );
mcp_assert( 403 === $rest_patch_55_res->get_status(), 'Direct REST PATCH must refuse one-sided reciprocal setup with 403.' );

$own_after_denied = mcp_call( 'get-database', array( 'databaseId' => (int) $own_db['id'] ) )['database'];
mcp_assert( ! in_array( 'prog', array_column( $own_after_denied['fields'], 'id' ), true ), 'Denied reciprocal REST PATCH must not silently add a one-way relation on source DB.' );

$rest_create_55 = new WP_REST_Request( 'POST', '/wp-mem/v1/databases' );
$rest_create_55->set_header( 'Content-Type', 'application/json' );
$rest_create_55->set_body(
	wp_json_encode(
		array(
			'title'      => 'Rejected Reciprocal DB',
			'visibility' => 'workspace',
			'fields'     => $own_fields,
		)
	)
);
$rest_create_55_res = rest_do_request( $rest_create_55 );
mcp_assert( 403 === $rest_create_55_res->get_status(), 'Direct REST POST must refuse one-sided reciprocal database creation with 403.' );

mcp_denied(
	'create-database',
	array(
		'title'      => 'Rejected MCP Reciprocal DB',
		'visibility' => 'workspace',
		'fields'     => $own_fields,
	),
	403
);

// Multi-field update combining an editable target and a read-only target must roll back completely without modifying either DB.
$own_second_db = mcp_call( 'create-database', array( 'title' => 'Author Second DB', 'visibility' => 'workspace' ) )['database'];
$multi_fields   = $own_db['fields'];
$multi_fields[] = array(
	'id'             => 'editable_rel',
	'name'           => 'Editable Rel',
	'type'           => 'relation',
	'targetDb'       => (int) $own_second_db['id'],
	'reciprocalName' => 'Back Editable',
);
$multi_fields[] = array(
	'id'             => 'blocked_rel',
	'name'           => 'Blocked Rel',
	'type'           => 'relation',
	'targetDb'       => $programs_id,
	'reciprocalName' => 'Back Blocked',
);
$rest_multi_55 = new WP_REST_Request( 'PATCH', '/wp-mem/v1/databases/' . (int) $own_db['id'] );
$rest_multi_55->set_header( 'Content-Type', 'application/json' );
$rest_multi_55->set_body(
	wp_json_encode(
		array(
			'schemaVersion' => (int) $own_db['schemaVersion'],
			'fields'        => $multi_fields,
		)
	)
);
mcp_assert( 403 === rest_do_request( $rest_multi_55 )->get_status(), 'Multi-field reciprocal update with one read-only target must fail with 403.' );
$own_second_after = mcp_call( 'get-database', array( 'databaseId' => (int) $own_second_db['id'] ) )['database'];
mcp_assert( ! in_array( 'back_editable', array_column( $own_second_after['fields'], 'id' ), true ), 'Failed multi-field reciprocal update must leave editable target DB unchanged.' );

wp_set_current_user( 1 );
$programs_unchanged = mcp_call( 'get-database', array( 'databaseId' => $programs_id ) )['database'];
mcp_assert( ! in_array( 'unauthorized_reverse_field', array_column( $programs_unchanged['fields'], 'id' ), true ), 'Denied reciprocal schema edit mutated target database.' );

// Deduplication and unlinking from both directions (#55).
$second_spec = mcp_call(
	'create-record',
	array(
		'databaseId' => $work_items_id,
		'title'      => 'Second Spec',
		'fields'     => array( 'program' => array( $gemini_id, $gemini_id ) ),
	)
)['record'];
$second_spec_id = (int) $second_spec['id'];
mcp_assert( array( $gemini_id ) === $second_spec['fields']['program'], 'Duplicate relation inputs must collapse on creation.' );

// Linking an already-linked pair twice from the reverse side stays deduplicated.
$gemini_now = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $gemini_id ) )['record'];
mcp_assert( array( $spec_id, $second_spec_id ) === $gemini_now['fields']['linked_items'], 'Gemini should list both specs without duplicates.' );
$gemini_deduped = mcp_call(
	'update-record',
	array(
		'databaseId' => $programs_id,
		'recordId'   => $gemini_id,
		'revision'   => (int) $gemini_now['revision'],
		'fields'     => array( 'linked_items' => array( $spec_id, $spec_id, $second_spec_id ) ),
	)
)['record'];
mcp_assert( array( $spec_id, $second_spec_id ) === $gemini_deduped['fields']['linked_items'], 'Duplicate reverse relation inputs must collapse.' );

// Unlinking Draft Spec from Gemini (project side) automatically removes Gemini from Draft Spec while keeping Second Spec linked.
$gemini_unlinked = mcp_call(
	'update-record',
	array(
		'databaseId' => $programs_id,
		'recordId'   => $gemini_id,
		'revision'   => (int) $gemini_deduped['revision'],
		'fields'     => array( 'linked_items' => array( $second_spec_id ) ),
	)
)['record'];
mcp_assert( array( $second_spec_id ) === $gemini_unlinked['fields']['linked_items'], 'Project-side unlink failed on Gemini.' );
$spec_after_reverse_unlink = mcp_call( 'get-record', array( 'databaseId' => $work_items_id, 'recordId' => $spec_id ) )['record'];
$second_spec_after_unlink  = mcp_call( 'get-record', array( 'databaseId' => $work_items_id, 'recordId' => $second_spec_id ) )['record'];
mcp_assert( array() === $spec_after_reverse_unlink['fields']['program'], 'Project-side unlink left stale link on Draft Spec.' );
mcp_assert( array( $gemini_id ) === $second_spec_after_unlink['fields']['program'], 'Project-side unlink disturbed unrelated Second Spec.' );

// Unlinking from the task side removes the reverse link on Gemini.
mcp_call(
	'update-record',
	array(
		'databaseId' => $work_items_id,
		'recordId'   => $second_spec_id,
		'revision'   => (int) $second_spec_after_unlink['revision'],
		'fields'     => array( 'program' => array() ),
	)
);
$gemini_empty = mcp_call( 'get-record', array( 'databaseId' => $programs_id, 'recordId' => $gemini_id ) )['record'];
mcp_assert( array() === $gemini_empty['fields']['linked_items'], 'Task-side unlink left stale reverse link on Gemini.' );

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

// #56 regression: removed schema properties, template editing/repair, preserved body blocks,
// restricted relation defaults across REST and MCP, and independent created records.
wp_set_current_user( 1 );
$triage_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Triage Queue',
		'visibility' => 'workspace',
		'fields'     => array(
			array(
				'id'      => 'status',
				'name'    => 'Status',
				'type'    => 'status',
				'options' => array( 'To do', 'In progress', 'Review', 'Done' ),
				'default' => 'To do',
			),
			array(
				'id'      => 'severity',
				'name'    => 'Severity',
				'type'    => 'status',
				'options' => array( 'Low', 'Medium', 'High' ),
				'default' => 'Medium',
			),
			array(
				'id'      => 'notes',
				'name'    => 'Notes',
				'type'    => 'text',
				'default' => '',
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
$triage_id = (int) $triage_db['id'];
$triage_body = '<!-- wp:heading --><h2>Steps to reproduce</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Capture trace and logs.</p><!-- /wp:paragraph -->';

$triage_tpl = mcp_call(
	'create-database-template',
	array(
		'databaseId'  => $triage_id,
		'name'        => 'Regression template',
		'description' => 'Triage entry',
		'fields'      => array(
			'status'   => 'In progress',
			'severity' => 'High',
			'notes'    => 'Initial notes',
			'project'  => array( $pub_project_id, $secret_project_id ),
		),
		'content'     => $triage_body,
	)
)['template'];
$triage_tpl_id = (string) $triage_tpl['id'];

// Compare owner vs subscriber across both workspace REST and MCP: no unavailable relation defaults leak.
$owner_rest_triage = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $triage_id ) )->get_data()['database'];
$owner_mcp_triage  = mcp_call( 'list-database-templates', array( 'databaseId' => $triage_id ) )['templates'];
mcp_assert( array( $pub_project_id, $secret_project_id ) === $owner_rest_triage['templates'][0]['fields']['project'], 'Owner REST missing template relation defaults.' );
mcp_assert( array( $pub_project_id, $secret_project_id ) === $owner_mcp_triage[0]['fields']['project'], 'Owner MCP missing template relation defaults.' );

wp_set_current_user( 3 );
$reader_rest_triage      = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $triage_id ) )->get_data()['database'];
$reader_rest_triage_tpls = rest_do_request( new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $triage_id . '/templates' ) )->get_data()['templates'];
$reader_mcp_triage       = mcp_call( 'get-database', array( 'databaseId' => $triage_id ) )['database'];
$reader_mcp_triage_tpls  = mcp_call( 'list-database-templates', array( 'databaseId' => $triage_id ) )['templates'];
mcp_assert( array( $pub_project_id ) === $reader_rest_triage['templates'][0]['fields']['project'], 'Reader REST GET /databases/{id} leaked private template default.' );
mcp_assert( array( $pub_project_id ) === $reader_rest_triage_tpls[0]['fields']['project'], 'Reader REST GET /templates leaked private template default.' );
mcp_assert( array( $pub_project_id ) === $reader_mcp_triage['templates'][0]['fields']['project'], 'Reader MCP get-database leaked private template default.' );
mcp_assert( array( $pub_project_id ) === $reader_mcp_triage_tpls[0]['fields']['project'], 'Reader MCP list-database-templates leaked private template default.' );
mcp_denied( 'update-database-template', array( 'databaseId' => $triage_id, 'templateId' => $triage_tpl_id, 'name' => 'Unauthorized edit' ), 403 );

// Remove the severity property used by the template, then verify creating a record still works and preserves unaffected body blocks.
wp_set_current_user( 1 );
$triage_without_severity = array_values(
	array_filter(
		$triage_db['fields'],
		static fn( $f ) => 'severity' !== ( $f['id'] ?? '' )
	)
);
mcp_call(
	'update-database',
	array(
		'databaseId'    => $triage_id,
		'schemaVersion' => (int) $triage_db['schemaVersion'],
		'fields'        => $triage_without_severity,
	)
);

// Also inject a legacy stale key directly into postmeta to verify read/create/repair reconciliation for pre-existing stale templates.
$raw_triage_tpls = wp_mem_databases_get_templates( $triage_id );
$raw_triage_tpls[0]['fields']['legacy_removed'] = 'stale_value';
update_post_meta( $triage_id, '_wp_mem_db_templates', $raw_triage_tpls );

$reconciled_list = mcp_call( 'list-database-templates', array( 'databaseId' => $triage_id ) )['templates'];
mcp_assert( ! array_key_exists( 'severity', $reconciled_list[0]['fields'] ) && ! array_key_exists( 'legacy_removed', $reconciled_list[0]['fields'] ), 'Stale template fields were not reconciled on read.' );

// Repair/edit the template via update-database-template without sending content; unaffected body blocks stay intact.
mcp_denied( 'update-database-template', array( 'databaseId' => $triage_id, 'templateId' => $triage_tpl_id ), 422 );
mcp_denied( 'update-database-template', array( 'databaseId' => $triage_id, 'templateId' => 'tpl_missing', 'name' => 'Nope' ), 404 );
mcp_denied( 'update-database-template', array( 'databaseId' => $triage_id, 'templateId' => $triage_tpl_id, 'fields' => array( 'bogus' => 'x' ) ), 422 );

$repaired_tpl = mcp_call(
	'update-database-template',
	array(
		'databaseId'  => $triage_id,
		'templateId'  => $triage_tpl_id,
		'name'        => 'Regression template (repaired)',
		'description' => 'Updated defaults',
		'fields'      => array(
			'status'  => 'Review',
			'notes'   => 'Repaired checklist',
			'project' => array( $pub_project_id, $secret_project_id ),
		),
	)
)['template'];
mcp_assert( 'Regression template (repaired)' === $repaired_tpl['name'], 'update-database-template did not update template name.' );
mcp_assert( 'Review' === $repaired_tpl['fields']['status'] && 'Repaired checklist' === $repaired_tpl['fields']['notes'], 'update-database-template did not update template defaults.' );
mcp_assert( $triage_body === $repaired_tpl['content'], 'update-database-template must preserve unaffected body blocks when content is omitted.' );
$stored_after_repair = wp_mem_databases_get_templates( $triage_id );
mcp_assert( ! array_key_exists( 'legacy_removed', $stored_after_repair[0]['fields'] ), 'Repair did not remove stale legacy field from storage.' );

// Limited editor with database edit grant creates a record from the template and edits the template without seeing or deleting Secret Project.
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	wp_mem_sharing_save_grants(
		$triage_id,
		array(
			array(
				'id'         => 'grant_triage_editor',
				'page_id'    => $triage_id,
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
	$limited_created = mcp_call(
		'create-record',
		array(
			'databaseId' => $triage_id,
			'title'      => 'Limited collaborator bug',
			'templateId' => $triage_tpl_id,
		)
	)['record'];
	mcp_assert( array( $pub_project_id ) === $limited_created['fields']['project'], 'Limited collaborator record creation should apply only accessible template relations.' );
	mcp_assert( str_contains( (string) $limited_created['content'], 'Capture trace and logs.' ), 'Template body blocks missing on collaborator record creation.' );

	$limited_edited_tpl = mcp_call(
		'update-database-template',
		array(
			'databaseId' => $triage_id,
			'templateId' => $triage_tpl_id,
			'fields'     => array(
				'status'  => 'Review',
				'notes'   => 'Collaborator repaired notes',
				'project' => array(),
			),
		)
	)['template'];
	mcp_assert( array() === $limited_edited_tpl['fields']['project'], 'Limited editor template update response leaked private default.' );

	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( $triage_id, array() );
	$owner_tpl_after = mcp_call( 'list-database-templates', array( 'databaseId' => $triage_id ) )['templates'][0];
	mcp_assert( array( $secret_project_id ) === $owner_tpl_after['fields']['project'], 'Limited editor template update must preserve untouched hidden relation default.' );
	mcp_assert( $triage_body === $owner_tpl_after['content'], 'Template edit must preserve unaffected body blocks.' );
}

// Create two independent records from the repaired template; editing one leaves the second record and template unchanged.
wp_set_current_user( 1 );
$bug_one = mcp_call(
	'create-record',
	array(
		'databaseId' => $triage_id,
		'title'      => 'Independent bug one',
		'templateId' => $triage_tpl_id,
	)
)['record'];
$bug_two = mcp_call(
	'create-record',
	array(
		'databaseId' => $triage_id,
		'title'      => 'Independent bug two',
		'templateId' => $triage_tpl_id,
	)
)['record'];
mcp_call(
	'update-record',
	array(
		'databaseId' => $triage_id,
		'recordId'   => (int) $bug_one['id'],
		'revision'   => (int) $bug_one['revision'],
		'fields'     => array( 'status' => 'Done', 'notes' => 'Fixed in PR' ),
		'content'    => '<!-- wp:paragraph --><p>Patched bug one only.</p><!-- /wp:paragraph -->',
	)
);
$bug_two_check = mcp_call( 'get-record', array( 'databaseId' => $triage_id, 'recordId' => (int) $bug_two['id'] ) )['record'];
$tpl_check     = mcp_call( 'list-database-templates', array( 'databaseId' => $triage_id ) )['templates'][0];
mcp_assert( 'Review' === $bug_two_check['fields']['status'] && str_contains( (string) $bug_two_check['content'], 'Capture trace and logs.' ), 'Editing first templated record affected second record.' );
mcp_assert( 'Review' === $tpl_check['fields']['status'] && $triage_body === $tpl_check['content'], 'Editing first templated record affected saved template.' );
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

// #576 Concurrent template writes serialize via lock, invalidate stale post_meta caches, and return 409 on contention.
$tpl_fast_try  = static fn() => 2;
$tpl_zero_wait = static fn() => 0;
add_filter( 'wp_mem_databases_lock_max_attempts', $tpl_fast_try );
add_filter( 'wp_mem_databases_lock_retry_delay_us', $tpl_zero_wait );

$tpl_lock  = wp_mem_databases_collection_lock_name( $incidents_id, 'templates' );
$tpl_claim = wp_mem_lock_acquire( $tpl_lock, array( 'ttl' => 60 ) );
mcp_assert( is_array( $tpl_claim ), '#576 expected clean acquisition of templates lock.' );
try {
	wp_cache_set( 'notoptions', array( $tpl_lock => true ), 'options' );
	$t_create_busy = mcp_denied( 'create-database-template', array( 'databaseId' => $incidents_id, 'name' => 'Blocked Template' ), 409 );
	mcp_assert( 'wp_mem_template_busy' === ( $t_create_busy['code'] ?? '' ), '#576 create-database-template should return wp_mem_template_busy while locked.' );
	$t_update_busy = mcp_denied( 'update-database-template', array( 'databaseId' => $incidents_id, 'templateId' => $incident_tpl_id, 'name' => 'Blocked Template Rename' ), 409 );
	mcp_assert( 'wp_mem_template_busy' === ( $t_update_busy['code'] ?? '' ), '#576 update-database-template should return wp_mem_template_busy while locked.' );
	$t_delete_busy = mcp_denied( 'delete-database-template', array( 'databaseId' => $incidents_id, 'templateId' => $incident_tpl_id ), 409 );
	mcp_assert( 'wp_mem_template_busy' === ( $t_delete_busy['code'] ?? '' ), '#576 delete-database-template should return wp_mem_template_busy while locked.' );

	// Subscriber without edit access gets 403 before lock contention.
	wp_set_current_user( 3 );
	mcp_denied( 'create-database-template', array( 'databaseId' => $incidents_id, 'name' => 'Unauthorized Template' ), 403 );
	mcp_denied( 'update-database-template', array( 'databaseId' => $incidents_id, 'templateId' => $incident_tpl_id, 'name' => 'Unauthorized Rename' ), 403 );
	mcp_denied( 'delete-database-template', array( 'databaseId' => $incidents_id, 'templateId' => $incident_tpl_id ), 403 );
	mcp_assert( wp_mem_lock_owns( $tpl_claim ), '#576 competing template calls must not disturb active lock ownership.' );
} finally {
	wp_set_current_user( 1 );
	wp_mem_lock_release( $tpl_claim );
}

// Simulate stale post_meta cache + competing SQLite template commit released on retry 1.
global $wpdb;
$cached_tpls = get_post_meta( $incidents_id, '_wp_mem_db_templates', true );
$tpl_claim   = wp_mem_lock_acquire( $tpl_lock, array( 'ttl' => 60 ) );
$tpl_hook    = static function ( $db_id, $collection, $attempt ) use ( $incidents_id, &$tpl_claim, $cached_tpls, $wpdb ) {
	if ( (int) $db_id === (int) $incidents_id && 'templates' === $collection && 1 === (int) $attempt && is_array( $tpl_claim ) ) {
		$next   = is_array( $cached_tpls ) ? $cached_tpls : array();
		$next[] = array(
			'id'          => 'tpl_conc_a',
			'dbId'        => (int) $incidents_id,
			'name'        => 'Concurrent Template A',
			'description' => 'Saved by editor A',
			'fields'      => array( 'status' => 'Review' ),
			'content'     => '<!-- wp:paragraph --><p>Template A</p><!-- /wp:paragraph -->',
		);
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $next ) ),
			array( 'post_id' => $incidents_id, 'meta_key' => '_wp_mem_db_templates' )
		);
		wp_mem_lock_release( $tpl_claim );
		$tpl_claim = false;
	}
};
add_action( 'wp_mem_databases_lock_retry', $tpl_hook, 10, 3 );
try {
	mcp_call(
		'create-database-template',
		array(
			'databaseId'  => $incidents_id,
			'name'        => 'Concurrent Template B',
			'description' => 'Saved by editor B',
			'fields'      => array( 'status' => 'To do' ),
		)
	);
} finally {
	remove_action( 'wp_mem_databases_lock_retry', $tpl_hook, 10 );
	if ( is_array( $tpl_claim ) ) {
		wp_mem_lock_release( $tpl_claim );
	}
	remove_filter( 'wp_mem_databases_lock_max_attempts', $tpl_fast_try );
	remove_filter( 'wp_mem_databases_lock_retry_delay_us', $tpl_zero_wait );
}
$listed_tpl_names = array_column( mcp_call( 'list-database-templates', array( 'databaseId' => $incidents_id ) )['templates'], 'name' );
mcp_assert(
	in_array( 'Concurrent Template A', $listed_tpl_names, true ) && in_array( 'Concurrent Template B', $listed_tpl_names, true ),
	'#576 serialized template creation must preserve both Concurrent Template A and Concurrent Template B.'
);

mcp_feature( 57 );

// -----------------------------------------------------------------------------
// #573, #574, #575 — Atomic reciprocal record writes and CAS revision concurrency
// -----------------------------------------------------------------------------
wp_set_current_user( 1 );
$atomic_target_db = mcp_call( 'create-database', array( 'title' => 'Atomic Targets', 'visibility' => 'workspace' ) )['database'];
$atomic_target_id = (int) $atomic_target_db['id'];
$atomic_src_fields = wp_mem_databases_default_schema();
$atomic_src_fields[] = array(
	'id'             => 'targets',
	'name'           => 'Targets',
	'type'           => 'relation',
	'targetDb'       => $atomic_target_id,
	'reciprocalName' => 'Sources',
);
$atomic_source_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Atomic Sources',
		'visibility' => 'workspace',
		'fields'     => $atomic_src_fields,
	)
)['database'];
$atomic_source_id = (int) $atomic_source_db['id'];

$target_one = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target One', 'visibility' => 'workspace' ) )['record'];
$target_two = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target Two', 'visibility' => 'workspace' ) )['record'];
$t1_id      = (int) $target_one['id'];
$t2_id      = (int) $target_two['id'];

// #573: Revoking edit access on target between pre-check and reciprocal sync must reject create-record and remove the orphan post.
if ( function_exists( 'wp_mem_sharing_save_grants' ) ) {
	$midflight_user_id = wp_insert_user(
		array(
			'user_login' => 'midflight_revoked_editor',
			'user_email' => 'midflight_revoked_editor@example.test',
			'user_pass'  => wp_generate_password(),
			'role'       => 'subscriber',
		)
	);
	$grant_atomic_edit = static function ( array $post_ids ) use ( $midflight_user_id ) {
		foreach ( $post_ids as $pid ) {
			wp_mem_sharing_save_grants(
				$pid,
				array(
					array(
						'id'         => 'grant_atomic_' . $pid,
						'page_id'    => $pid,
						'user_id'    => $midflight_user_id,
						'level'      => 'edit',
						'granted_by' => 1,
						'created_at' => time(),
						'expires_at' => 0,
						'revoked_at' => 0,
					),
				)
			);
		}
	};

	$grant_atomic_edit( array( $atomic_source_id, $atomic_target_id, $t1_id ) );
	wp_set_current_user( $midflight_user_id );
	$revoked_once = false;
	$revoke_midflight = static function () use ( &$revoked_once, $atomic_target_id, $t1_id ) {
		if ( ! $revoked_once ) {
			$revoked_once = true;
			wp_mem_sharing_save_grants( $atomic_target_id, array() );
			wp_mem_sharing_save_grants( $t1_id, array() );
		}
	};
	add_action( 'save_post_wp_mem_record', $revoke_midflight, 1 );
	$res_573_rest = mcp_response(
		'create-record',
		array(
			'databaseId' => $atomic_source_id,
			'title'      => 'Midflight Revoked Create REST',
			'fields'     => array( 'targets' => array( $t1_id ) ),
		)
	);
	remove_action( 'save_post_wp_mem_record', $revoke_midflight, 1 );
	mcp_assert( 403 === $res_573_rest->get_status(), '#573 create-record must return 403 when target edit access is revoked before sync.' );

	if ( function_exists( 'mcp_adapter_execute' ) ) {
		$grant_atomic_edit( array( $atomic_source_id, $atomic_target_id, $t1_id ) );
		$revoked_once = false;
		add_action( 'save_post_wp_mem_record', $revoke_midflight, 1 );
		$res_573_mcp = mcp_adapter_execute(
			'create-record',
			array(
				'databaseId' => $atomic_source_id,
				'title'      => 'Midflight Revoked Create MCP',
				'fields'     => array( 'targets' => array( $t1_id ) ),
			)
		);
		remove_action( 'save_post_wp_mem_record', $revoke_midflight, 1 );
		mcp_assert( empty( $res_573_mcp['success'] ) && isset( $res_573_mcp['error'] ), '#573 create-record must fail through MCP when target edit access is revoked before sync.' );
	}

	wp_set_current_user( 1 );
	mcp_assert( 0 === count( mcp_call( 'get-database', array( 'databaseId' => $atomic_source_id ) )['records'] ), '#573 failed create-record must not leave an orphan record.' );
	mcp_assert( array() === mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t1_id ) )['record']['fields']['sources'], '#573 failed create-record must not write a one-way reverse link.' );
}

// #573: Failed second target meta write during create-record rolls back the first target and deletes the new record.
wp_set_current_user( 1 );
$t1_rev_before_573 = (int) mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t1_id ) )['record']['revision'];
$fail_t2_write = static function ( $check, $object_id, $meta_key ) use ( $t2_id ) {
	if ( (int) $object_id === $t2_id && '_wp_mem_fields' === $meta_key ) {
		return false;
	}
	return $check;
};
add_filter( 'update_post_metadata', $fail_t2_write, 10, 3 );
$res_573_partial = mcp_response(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Partial Reciprocal Create',
		'fields'     => array( 'targets' => array( $t1_id, $t2_id ) ),
	)
);
remove_filter( 'update_post_metadata', $fail_t2_write, 10 );
mcp_assert( 500 === $res_573_partial->get_status(), '#573 failed reverse meta write must return 500 instead of 201.' );
mcp_assert( 0 === count( mcp_call( 'get-database', array( 'databaseId' => $atomic_source_id ) )['records'] ), '#573 failed reverse meta write must delete the newly created source record.' );
$t1_after_573_partial = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t1_id ) )['record'];
mcp_assert( array() === $t1_after_573_partial['fields']['sources'], '#573 failed second target must roll back first target link.' );
mcp_assert( (int) $t1_after_573_partial['revision'] > $t1_rev_before_573, '#573 failed second target rollback must advance first target revision monotonically.' );

// #574: Create a valid linked record, then fail wp_update_post while unlinking -> both sides and revisions stay intact.
$source_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Linked Source',
		'visibility' => 'workspace',
		'fields'     => array( 'notes' => 'initial', 'targets' => array( $t1_id ) ),
	)
)['record'];
$src_id  = (int) $source_rec['id'];
$src_rev = (int) $source_rec['revision'];
$t1_linked = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t1_id ) )['record'];
mcp_assert( array( $src_id ) === $t1_linked['fields']['sources'], 'Positive create-record must mirror reciprocal link.' );
$t1_linked_rev = (int) $t1_linked['revision'];

$force_post_error = static fn() => true;
add_filter( 'wp_insert_post_empty_content', $force_post_error, 99 );
$res_574_post = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $src_id,
		'revision'   => $src_rev,
		'title'      => 'Failed Title Change',
		'fields'     => array( 'targets' => array() ),
	)
);
remove_filter( 'wp_insert_post_empty_content', $force_post_error, 99 );
mcp_assert( 500 === $res_574_post->get_status(), '#574 failed wp_update_post must return error.' );

$src_after_574_post = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $src_id ) )['record'];
$t1_after_574_post  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t1_id ) )['record'];
mcp_assert( 'Linked Source' === $src_after_574_post['title'], '#574 failed wp_update_post must keep source title.' );
mcp_assert( (int) $src_after_574_post['revision'] > $src_rev, '#574 failed wp_update_post must keep source revision strictly monotonic.' );
mcp_assert( array( $t1_id ) === $src_after_574_post['fields']['targets'], '#574 failed wp_update_post must keep source link.' );
mcp_assert( array( $src_id ) === $t1_after_574_post['fields']['sources'], '#574 failed wp_update_post must not mutate target reverse link.' );
mcp_assert( $t1_linked_rev === (int) $t1_after_574_post['revision'], '#574 failed wp_update_post must not bump target revision.' );

// #574: When source post + fields succeed but reciprocal target sync fails, source title, fields, and partial targets roll back monotonically.
$src_rev_before_sync_fail = (int) $src_after_574_post['revision'];
add_filter( 'update_post_metadata', $fail_t2_write, 10, 3 );
$res_574_sync = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $src_id,
		'revision'   => $src_rev_before_sync_fail,
		'title'      => 'Should Roll Back Source',
		'fields'     => array( 'notes' => 'rolled back', 'targets' => array( $t2_id ) ),
	)
);
remove_filter( 'update_post_metadata', $fail_t2_write, 10 );
mcp_assert( 500 === $res_574_sync->get_status(), '#574 failed reciprocal sync on update-record must return 500.' );

$src_after_574_sync = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $src_id ) )['record'];
$t1_after_574_sync  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t1_id ) )['record'];
$t2_after_574_sync  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t2_id ) )['record'];
mcp_assert( 'Linked Source' === $src_after_574_sync['title'], '#574 failed reciprocal sync must roll back source title.' );
mcp_assert( 'initial' === $src_after_574_sync['fields']['notes'], '#574 failed reciprocal sync must roll back source fields.' );
mcp_assert( array( $t1_id ) === $src_after_574_sync['fields']['targets'], '#574 failed reciprocal sync must roll back source relation.' );
mcp_assert( (int) $src_after_574_sync['revision'] > $src_rev_before_sync_fail, '#574 failed reciprocal sync must advance source revision monotonically.' );
mcp_assert( array( $src_id ) === $t1_after_574_sync['fields']['sources'], '#574 failed reciprocal sync must preserve prior target link.' );
mcp_assert( $t1_linked_rev === (int) $t1_after_574_sync['revision'], '#574 failed reciprocal sync must preserve prior target revision.' );
mcp_assert( array() === $t2_after_574_sync['fields']['sources'], '#574 failed target must remain unlinked.' );

// #575: Overlapping update-record requests with the same valid revision allow strictly one 200 and reject the other with 409.
$src_rev_before_v2 = (int) $src_after_574_sync['revision'];
$src_updated = mcp_call(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $src_id,
		'revision'   => $src_rev_before_v2,
		'title'      => 'Linked Source v2',
		'fields'     => array( 'notes' => 'rev2' ),
	)
)['record'];
mcp_assert( $src_rev_before_v2 + 1 === (int) $src_updated['revision'], 'Updating title and fields together must increment revision by exactly 1.' );

$race_rev       = (int) $src_updated['revision'];
$race_fired     = false;
$race_second_res = null;
$race_second_mcp = null;
$interleave_575 = static function ( $check, $object_id, $meta_key ) use ( &$race_fired, &$race_second_res, &$race_second_mcp, $atomic_source_id, $src_id, $race_rev ) {
	if ( ! $race_fired && (int) $object_id === $src_id && '_wp_mem_fields' === $meta_key ) {
		$race_fired      = true;
		$race_second_res = mcp_response(
			'update-record',
			array(
				'databaseId' => $atomic_source_id,
				'recordId'   => $src_id,
				'revision'   => $race_rev,
				'fields'     => array( 'status' => 'Done' ),
			)
		);
		if ( function_exists( 'mcp_adapter_execute' ) ) {
			$race_second_mcp = mcp_adapter_execute(
				'update-record',
				array(
					'databaseId' => $atomic_source_id,
					'recordId'   => $src_id,
					'revision'   => $race_rev,
					'fields'     => array( 'status' => 'Done' ),
				)
			);
		}
	}
	return $check;
};
add_filter( 'update_post_metadata', $interleave_575, 10, 3 );
$race_first_res = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $src_id,
		'revision'   => $race_rev,
		'fields'     => array( 'notes' => 'winning concurrent write' ),
	)
);
remove_filter( 'update_post_metadata', $interleave_575, 10 );

mcp_assert( 200 === $race_first_res->get_status(), '#575 winning concurrent PATCH must return 200.' );
mcp_assert( null !== $race_second_res && 409 === $race_second_res->get_status(), '#575 losing concurrent PATCH must return 409.' );
mcp_assert( 'wp_mem_revision_conflict' === ( $race_second_res->get_data()['code'] ?? '' ), '#575 losing concurrent PATCH must return wp_mem_revision_conflict.' );
if ( null !== $race_second_mcp ) {
	mcp_assert( empty( $race_second_mcp['success'] ) && isset( $race_second_mcp['error'] ), '#575 losing concurrent update-record must also fail through MCP.' );
}
$src_after_race = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $src_id ) )['record'];
mcp_assert( $race_rev + 1 === (int) $src_after_race['revision'], '#575 concurrent race must advance revision by 1.' );
mcp_assert( 'winning concurrent write' === $src_after_race['fields']['notes'], '#575 winning field write must persist.' );
mcp_assert( 'To do' === $src_after_race['fields']['status'], '#575 losing concurrent write must not overwrite unrelated fields.' );

// #575: Unauthorized subscriber attempting update-record with matching revision receives 403 and does not bump revision.
wp_set_current_user( 3 );
mcp_denied(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $src_id,
		'revision'   => (int) $src_after_race['revision'],
		'fields'     => array( 'notes' => 'unauthorized' ),
	),
	403
);
wp_set_current_user( 1 );
$src_after_denied = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $src_id ) )['record'];
mcp_assert( (int) $src_after_race['revision'] === (int) $src_after_denied['revision'], '#575 denied update-record must not change revision.' );
mcp_assert( 'winning concurrent write' === $src_after_denied['fields']['notes'], '#575 denied update-record must not change fields.' );

// #575: Legacy record without a stored _wp_mem_record_rev row atomically enforces CAS on revision 1.
$legacy_cas_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Legacy CAS Record',
		'visibility' => 'workspace',
	)
)['record'];
$legacy_cas_id = (int) $legacy_cas_rec['id'];
delete_post_meta( $legacy_cas_id, '_wp_mem_record_rev' );
mcp_assert( true === wp_mem_record_compare_and_swap_revision( $legacy_cas_id, 1, 2 ), '#575 first CAS from implicit revision 1 must succeed.' );
mcp_assert( false === wp_mem_record_compare_and_swap_revision( $legacy_cas_id, 1, 2 ), '#575 second CAS from implicit revision 1 must fail.' );
mcp_assert( 2 === wp_mem_record_get_revision( $legacy_cas_id, true ), '#575 legacy record must now be at revision 2.' );

// #573 & #574 deterministic interleaving 1: a newer edit commits on target B1 before target B2 fails during create-record.
wp_set_current_user( 1 );
$t3_rec = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target Three', 'visibility' => 'workspace' ) )['record'];
$t4_rec = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target Four', 'visibility' => 'workspace' ) )['record'];
$t3_id  = (int) $t3_rec['id'];
$t4_id  = (int) $t4_rec['id'];
$peer_src = mcp_call( 'create-record', array( 'databaseId' => $atomic_source_id, 'title' => 'Peer Source', 'visibility' => 'workspace' ) )['record'];
$peer_src_id = (int) $peer_src['id'];
$t3_rev_before = (int) $t3_rec['revision'];

$interleaved_t3 = false;
$t3_concurrent_res = null;
$interleave_target_on_t4 = static function ( $check, $object_id, $meta_key ) use (
	&$interleaved_t3,
	&$t3_concurrent_res,
	$atomic_target_id,
	$t3_id,
	$t4_id,
	$peer_src_id,
	$t3_rev_before
) {
	if ( (int) $object_id === $t4_id && '_wp_mem_fields' === $meta_key ) {
		if ( ! $interleaved_t3 ) {
			$interleaved_t3 = true;
			$t3_current = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t3_id ) )['record'];
			$t3_links   = $t3_current['fields']['sources'];
			$t3_links[] = $peer_src_id;
			$t3_concurrent_res = mcp_response(
				'update-record',
				array(
					'databaseId' => $atomic_target_id,
					'recordId'   => $t3_id,
					'revision'   => $t3_rev_before + 1,
					'title'      => 'Target Three Committed Newer',
					'fields'     => array(
						'notes'   => 'newer target edit must survive rollback',
						'sources' => $t3_links,
					),
				)
			);
		}
		return false;
	}
	return $check;
};
add_filter( 'update_post_metadata', $interleave_target_on_t4, 10, 3 );
$failed_create_interleaved = mcp_response(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Failing Interleaved Create',
		'visibility' => 'workspace',
		'fields'     => array( 'targets' => array( $t3_id, $t4_id ) ),
	)
);
remove_filter( 'update_post_metadata', $interleave_target_on_t4, 10 );

mcp_assert( 500 === $failed_create_interleaved->get_status(), '#573 interleaved failing create-record must return 500.' );
mcp_assert( null !== $t3_concurrent_res && 200 === $t3_concurrent_res->get_status(), '#573 concurrent edit on first target must commit cleanly.' );
$t3_after_interleaved = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t3_id ) )['record'];
mcp_assert( 'Target Three Committed Newer' === $t3_after_interleaved['title'], '#573 rollback must preserve newer target title.' );
mcp_assert( 'newer target edit must survive rollback' === $t3_after_interleaved['fields']['notes'], '#573 rollback must preserve newer target fields.' );
mcp_assert( array( $peer_src_id ) === $t3_after_interleaved['fields']['sources'], '#573 rollback must keep newer reverse link while removing deleted source.' );
mcp_assert( $t3_rev_before + 3 === (int) $t3_after_interleaved['revision'], '#573 target revision must advance monotonically without regressing.' );

// #574 deterministic interleaving 2: a newer edit commits on target B1 before B2 fails during update-record (removing both [B1, B2]).
$upd_src = mcp_call(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Update Interleave Source',
		'visibility' => 'workspace',
		'fields'     => array( 'notes' => 'orig src', 'targets' => array( $t3_id, $t4_id ) ),
	)
)['record'];
$upd_src_id  = (int) $upd_src['id'];
$upd_src_rev = (int) $upd_src['revision'];
$t3_pre_upd  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t3_id ) )['record'];
$t3_pre_rev  = (int) $t3_pre_upd['revision'];

$interleaved_t3_upd = false;
$t3_upd_res = null;
$interleave_target_on_upd = static function ( $check, $object_id, $meta_key ) use (
	&$interleaved_t3_upd,
	&$t3_upd_res,
	$atomic_target_id,
	$t3_id,
	$t4_id,
	$t3_pre_rev
) {
	if ( (int) $object_id === $t4_id && '_wp_mem_fields' === $meta_key ) {
		if ( ! $interleaved_t3_upd ) {
			$interleaved_t3_upd = true;
			$t3_upd_res = mcp_response(
				'update-record',
				array(
					'databaseId' => $atomic_target_id,
					'recordId'   => $t3_id,
					'revision'   => $t3_pre_rev + 1,
					'fields'     => array( 'notes' => 'target edit during update rollback' ),
				)
			);
		}
		return false;
	}
	return $check;
};
add_filter( 'update_post_metadata', $interleave_target_on_upd, 10, 3 );
$failed_upd_target_race = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $upd_src_id,
		'revision'   => $upd_src_rev,
		'title'      => 'Should Roll Back Cleanly',
		'fields'     => array( 'targets' => array() ),
	)
);
remove_filter( 'update_post_metadata', $interleave_target_on_upd, 10 );

mcp_assert( 500 === $failed_upd_target_race->get_status(), '#574 interleaved failing update-record must return 500.' );
mcp_assert( null !== $t3_upd_res && 200 === $t3_upd_res->get_status(), '#574 concurrent target edit must commit before B2 fails.' );
$upd_src_after_t_race = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $upd_src_id ) )['record'];
$t3_after_t_race      = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t3_id ) )['record'];
$t4_after_t_race      = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t4_id ) )['record'];
mcp_assert( 'Update Interleave Source' === $upd_src_after_t_race['title'] && (int) $upd_src_after_t_race['revision'] > $upd_src_rev, '#574 untouched source must roll back title monotonically.' );
mcp_assert( array( $t3_id, $t4_id ) === $upd_src_after_t_race['fields']['targets'], '#574 untouched source must restore original target links.' );
mcp_assert( 'target edit during update rollback' === $t3_after_t_race['fields']['notes'], '#574 rollback must preserve newer target notes.' );
mcp_assert( in_array( $peer_src_id, $t3_after_t_race['fields']['sources'], true ) && in_array( $upd_src_id, $t3_after_t_race['fields']['sources'], true ), '#574 rollback must preserve existing peer link and restore source link.' );
mcp_assert( $t3_pre_rev + 3 === (int) $t3_after_t_race['revision'], '#574 target revision must stay strictly monotonic after surgical compensation.' );
mcp_assert( array( $upd_src_id ) === $t4_after_t_race['fields']['sources'], '#574 failed second target must retain its original link.' );

// #574 deterministic interleaving 3: a newer REST source edit commits while source rollback is pending.
$upd_src_rev_before_3 = (int) $upd_src_after_t_race['revision'];
$interleaved_src_rest = false;
$src_concurrent_res   = null;
$interleave_src_on_t4 = static function ( $check, $object_id, $meta_key ) use (
	&$interleaved_src_rest,
	&$src_concurrent_res,
	$atomic_source_id,
	$upd_src_id,
	$t4_id,
	$upd_src_rev_before_3
) {
	if ( (int) $object_id === $t4_id && '_wp_mem_fields' === $meta_key ) {
		if ( ! $interleaved_src_rest ) {
			$interleaved_src_rest = true;
			$src_concurrent_res = mcp_response(
				'update-record',
				array(
					'databaseId' => $atomic_source_id,
					'recordId'   => $upd_src_id,
					'revision'   => $upd_src_rev_before_3 + 1,
					'title'      => 'Committed Newer Source REST',
					'content'    => '<!-- wp:paragraph --><p>Committed newer body.</p><!-- /wp:paragraph -->',
					'fields'     => array( 'notes' => 'committed newer source note' ),
				)
			);
		}
		return false;
	}
	return $check;
};
add_filter( 'update_post_metadata', $interleave_src_on_t4, 10, 3 );
$failed_upd_src_race = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $upd_src_id,
		'revision'   => $upd_src_rev_before_3,
		'title'      => 'Failed Source REST Write',
		'content'    => '<!-- wp:paragraph --><p>Failed body.</p><!-- /wp:paragraph -->',
		'fields'     => array( 'notes' => 'failed note', 'targets' => array() ),
	)
);
remove_filter( 'update_post_metadata', $interleave_src_on_t4, 10 );

mcp_assert( 500 === $failed_upd_src_race->get_status(), '#574 failing update-record with concurrent source edit must return 500.' );
mcp_assert( null !== $src_concurrent_res && 200 === $src_concurrent_res->get_status(), '#574 concurrent newer source edit must succeed.' );
$src_after_src_race = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $upd_src_id ) )['record'];
$t3_after_src_race  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t3_id ) )['record'];
$t4_after_src_race  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t4_id ) )['record'];
mcp_assert( 'Committed Newer Source REST' === $src_after_src_race['title'], '#574 rollback must not overwrite newer committed source title.' );
mcp_assert( str_contains( (string) $src_after_src_race['content'], 'Committed newer body.' ), '#574 rollback must not overwrite newer committed source content.' );
mcp_assert( 'committed newer source note' === $src_after_src_race['fields']['notes'], '#574 rollback must not overwrite newer committed source fields.' );
mcp_assert( array( $t3_id, $t4_id ) === $src_after_src_race['fields']['targets'], '#574 rollback must restore both targets symmetrically after undoing target unlink first.' );
mcp_assert( (int) $src_after_src_race['revision'] > $upd_src_rev_before_3 + 2, '#574 source revision must advance monotonically and never regress.' );
mcp_assert( in_array( $peer_src_id, $t3_after_src_race['fields']['sources'], true ) && in_array( $upd_src_id, $t3_after_src_race['fields']['sources'], true ), '#574 target B1 must restore source link symmetrically while preserving peer link.' );
mcp_assert( array( $upd_src_id ) === $t4_after_src_race['fields']['sources'], '#574 target B2 whose unlink failed must stay linked to source.' );

// #574 deterministic interleaving 5 (ADD): S adds [T1, T2]; T1 syncs, concurrent B updates S + links T3, then T2 fails -> symmetric drop of T1 and preservation of B's notes + T3!
$t5_rec = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target Five', 'visibility' => 'workspace' ) )['record'];
$t6_rec = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target Six', 'visibility' => 'workspace' ) )['record'];
$t7_rec = mcp_call( 'create-record', array( 'databaseId' => $atomic_target_id, 'title' => 'Target Seven', 'visibility' => 'workspace' ) )['record'];
$t5_id  = (int) $t5_rec['id'];
$t6_id  = (int) $t6_rec['id'];
$t7_id  = (int) $t7_rec['id'];
$add_src = mcp_call(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Add Ordering Source',
		'visibility' => 'workspace',
		'fields'     => array( 'notes' => 'orig add' ),
	)
)['record'];
$add_src_id  = (int) $add_src['id'];
$add_src_rev = (int) $add_src['revision'];
$interleaved_add_ord = false;
$b_add_ord_res       = null;
$interleave_add_ord  = static function ( $check, $object_id, $meta_key ) use (
	&$interleaved_add_ord,
	&$b_add_ord_res,
	$atomic_source_id,
	$add_src_id,
	$t5_id,
	$t6_id,
	$t7_id,
	$add_src_rev
) {
	if ( (int) $object_id === $t6_id && '_wp_mem_fields' === $meta_key ) {
		if ( ! $interleaved_add_ord ) {
			$interleaved_add_ord = true;
			$b_add_ord_res       = mcp_response(
				'update-record',
				array(
					'databaseId' => $atomic_source_id,
					'recordId'   => $add_src_id,
					'revision'   => $add_src_rev + 1,
					'title'      => 'Writer B Preserved Title',
					'fields'     => array( 'notes' => 'writer B note', 'targets' => array( $t5_id, $t6_id, $t7_id ) ),
				)
			);
		}
		return false;
	}
	return $check;
};
add_filter( 'update_post_metadata', $interleave_add_ord, 10, 3 );
$failed_add_ord = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $add_src_id,
		'revision'   => $add_src_rev,
		'title'      => 'Writer A Failed Title',
		'fields'     => array( 'notes' => 'writer A failed', 'targets' => array( $t5_id, $t6_id ) ),
	)
);
remove_filter( 'update_post_metadata', $interleave_add_ord, 10 );

mcp_assert( 500 === $failed_add_ord->get_status(), '#574 add partial rollback ordering must return 500.' );
mcp_assert( null !== $b_add_ord_res && 200 === $b_add_ord_res->get_status(), '#574 concurrent Writer B edit must succeed.' );
$add_src_after = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $add_src_id ) )['record'];
$t5_after      = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t5_id ) )['record'];
$t6_after      = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t6_id ) )['record'];
$t7_after      = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t7_id ) )['record'];
mcp_assert( 'Writer B Preserved Title' === $add_src_after['title'], '#574 add rollback must preserve Writer B title.' );
mcp_assert( 'writer B note' === $add_src_after['fields']['notes'], '#574 add rollback must preserve Writer B notes.' );
mcp_assert( array( $t7_id ) === $add_src_after['fields']['targets'], '#574 add rollback must remove failed T5/T6 links from S while keeping Writer B link T7.' );
mcp_assert( array() === $t5_after['fields']['sources'], '#574 add rollback must remove S from T5 symmetrically.' );
mcp_assert( array() === $t6_after['fields']['sources'], '#574 failed T6 must stay unlinked.' );
mcp_assert( array( $add_src_id ) === $t7_after['fields']['sources'], '#574 Writer B link to T7 must stay intact.' );
mcp_assert( (int) $add_src_after['revision'] > $add_src_rev + 2, '#574 source revision must advance monotonically.' );
mcp_assert( (int) $t5_after['revision'] > (int) $t5_rec['revision'], '#574 target T5 revision must advance monotonically.' );

// #575: Held record lock returns 409 wp_mem_revision_conflict with fresh record (aligned with REST conflict contract).
$held_lock_575 = wp_mem_record_lock( $add_src_id, array( 'ttl' => 30 ) );
mcp_assert( is_array( $held_lock_575 ), '#575 wp_mem_record_lock must return a valid handle.' );
$busy_res_575 = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $add_src_id,
		'revision'   => (int) $add_src_after['revision'],
		'fields'     => array( 'notes' => 'contended write' ),
	)
);
wp_mem_record_unlock( $held_lock_575 );
mcp_assert( 409 === $busy_res_575->get_status(), '#575 lock contention on update-record must return HTTP 409.' );
mcp_assert( 'wp_mem_revision_conflict' === ( $busy_res_575->get_data()['code'] ?? '' ), '#575 lock contention must return wp_mem_revision_conflict.' );

// #574 deterministic interleaving 4: a Gutenberg wp_update_post() save commits on source while rollback is pending.
$gb_src = mcp_call(
	'create-record',
	array(
		'databaseId' => $atomic_source_id,
		'title'      => 'Gutenberg Race Source',
		'visibility' => 'workspace',
		'fields'     => array( 'notes' => 'gb orig', 'targets' => array( $t3_id ) ),
	)
)['record'];
$gb_src_id  = (int) $gb_src['id'];
$gb_src_rev = (int) $gb_src['revision'];
$interleaved_gb = false;
$interleave_gb_on_t3 = static function ( $check, $object_id, $meta_key ) use ( &$interleaved_gb, $gb_src_id, $t3_id ) {
	if ( (int) $object_id === $t3_id && '_wp_mem_fields' === $meta_key ) {
		if ( ! $interleaved_gb ) {
			$interleaved_gb = true;
			wp_update_post(
				array(
					'ID'           => $gb_src_id,
					'post_title'   => 'Gutenberg Saved Title',
					'post_content' => '<!-- wp:paragraph --><p>Saved in Gutenberg.</p><!-- /wp:paragraph -->',
				)
			);
		}
		return false;
	}
	return $check;
};
add_filter( 'update_post_metadata', $interleave_gb_on_t3, 10, 3 );
$failed_gb_race = mcp_response(
	'update-record',
	array(
		'databaseId' => $atomic_source_id,
		'recordId'   => $gb_src_id,
		'revision'   => $gb_src_rev,
		'title'      => 'Should Not Overwrite Gutenberg',
		'fields'     => array( 'targets' => array() ),
	)
);
remove_filter( 'update_post_metadata', $interleave_gb_on_t3, 10 );

mcp_assert( 500 === $failed_gb_race->get_status(), '#574 failing unlink with Gutenberg save must return 500.' );
$gb_src_after = mcp_call( 'get-record', array( 'databaseId' => $atomic_source_id, 'recordId' => $gb_src_id ) )['record'];
$t3_after_gb  = mcp_call( 'get-record', array( 'databaseId' => $atomic_target_id, 'recordId' => $t3_id ) )['record'];
mcp_assert( 'Gutenberg Saved Title' === $gb_src_after['title'], '#574 rollback must not overwrite Gutenberg title.' );
mcp_assert( str_contains( (string) $gb_src_after['content'], 'Saved in Gutenberg.' ), '#574 rollback must not overwrite Gutenberg content.' );
mcp_assert( array( $t3_id ) === $gb_src_after['fields']['targets'], '#574 rollback must repair un-synced unlink on source while preserving Gutenberg save.' );
mcp_assert( in_array( $gb_src_id, $t3_after_gb['fields']['sources'], true ), '#574 target B1 must remain linked to Gutenberg source.' );
mcp_assert( $gb_src_rev + 3 === (int) $gb_src_after['revision'], '#574 source revision must remain strictly monotonic after Gutenberg save and repair.' );
