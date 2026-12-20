<?php
/**
 * Integration tests for wp-mem views MCP abilities (#43–53, #58).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$views_create_db = static function ( array $payload ): array {
	$res = wp_mem_mcp_request( 'POST', '/databases', $payload );
	mcp_assert( ! is_wp_error( $res ) && ! empty( $res['database']['id'] ), 'Fixture database creation failed.' );
	return $res['database'];
};

$views_create_record = static function ( int $db_id, array $payload ): array {
	$res = wp_mem_mcp_request( 'POST', '/databases/' . $db_id . '/records', $payload );
	mcp_assert( ! is_wp_error( $res ) && ! empty( $res['record']['id'] ), 'Fixture record creation failed.' );
	return $res['record'];
};

$views_update_record = static function ( int $db_id, int $record_id, array $payload ): array {
	$res = wp_mem_mcp_request( 'PATCH', '/databases/' . $db_id . '/records/' . $record_id, $payload );
	mcp_assert( ! is_wp_error( $res ) && ! empty( $res['record']['id'] ), 'Fixture record update failed.' );
	return $res['record'];
};

// =============================================================================
// #43 — Place a database inside a document
// #44 — Show a linked view of an existing database
// =============================================================================

wp_set_current_user( 1 );

$embed_db = $views_create_db( array( 'title' => 'Release Tracker' ) );
$embed_r1 = $views_create_record(
	$embed_db['id'],
	array(
		'title'  => 'Build installer',
		'fields' => array( 'status' => 'In progress', 'priority' => 1, 'notes' => 'Check signatures' ),
	)
);
$embed_r2 = $views_create_record(
	$embed_db['id'],
	array(
		'title'  => 'Publish release notes',
		'fields' => array( 'status' => 'Done', 'priority' => 2, 'notes' => 'Changelog ready' ),
	)
);

$doc_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Q3 Release Hub',
		'post_content' => '<!-- wp:paragraph --><p>Plan overview before the embedded tracker.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
mcp_assert( is_int( $doc_id ) && $doc_id > 0, 'Could not create fixture document.' );

$embedded = mcp_call(
	'embed-database',
	array(
		'pageId'     => $doc_id,
		'databaseId' => $embed_db['id'],
	)
);
mcp_assert( $doc_id === $embedded['pageId'], 'embed-database returned wrong pageId.' );
mcp_assert( 1 === $embedded['blockIndex'] && 0 === $embedded['embedIndex'], 'Expected embed appended at block 1, embed 0.' );
mcp_assert( $embed_db['id'] === $embedded['embed']['databaseId'], 'Embed did not link to source database.' );
mcp_assert( str_contains( get_post( $doc_id )->post_content, '<!-- wp:wp-mem/database' ), 'Native wp-mem/database block missing from post content.' );

$listed_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $doc_id ) );
mcp_assert( 1 === count( $listed_embeds['embeds'] ), 'Expected 1 embedded database.' );
mcp_assert( true === $listed_embeds['embeds'][0]['accessible'], 'Embed should be accessible to admin.' );
mcp_assert( 2 === count( $listed_embeds['embeds'][0]['records'] ), 'Expected both source records in live embed.' );

// Updating the source record reflects live through the embed.
$views_update_record( $embed_db['id'], $embed_r1['id'], array( 'fields' => array( 'status' => 'Review' ) ) );
$listed_after_edit = mcp_call( 'list-embedded-databases', array( 'pageId' => $doc_id ) );
$found_r1 = array_values( array_filter( $listed_after_edit['embeds'][0]['records'], static fn( $r ) => $r['id'] === $embed_r1['id'] ) );
mcp_assert( 1 === count( $found_r1 ) && 'Review' === $found_r1[0]['fields']['status'], 'Embedded database did not reflect live source record edit.' );

// Removing the block leaves surrounding content and source records intact.
$removed = mcp_call(
	'remove-embedded-database',
	array(
		'pageId'     => $doc_id,
		'embedIndex' => 0,
	)
);
mcp_assert( true === $removed['removed'] && 0 === $removed['remainingCount'], 'Expected embed removal to leave 0 embeds.' );
mcp_assert( str_contains( get_post( $doc_id )->post_content, 'Plan overview before the embedded tracker.' ), 'Surrounding document block was lost.' );
mcp_assert( ! str_contains( get_post( $doc_id )->post_content, 'wp-mem/database' ), 'Removed database block still present.' );

$after_remove_query = mcp_call( 'query-view', array( 'databaseId' => $embed_db['id'] ) );
$still_r1 = array_values( array_filter( $after_remove_query['records'], static fn( $r ) => $r['id'] === $embed_r1['id'] ) );
mcp_assert( 2 === count( $after_remove_query['records'] ) && 'Review' === $still_r1[0]['fields']['status'], 'Removing embed must keep source records and edits intact.' );
mcp_feature( 43 );

// Permissions on #43: read-only subscriber denied embed & remove; sharing edit grant allowed without edit_pages.
wp_set_current_user( 3 );
mcp_denied( 'embed-database', array( 'pageId' => $doc_id, 'databaseId' => $embed_db['id'] ), 403 );
mcp_denied( 'remove-embedded-database', array( 'pageId' => $doc_id, 'embedIndex' => 0 ), 403 );

wp_set_current_user( 1 );
$granted_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Shared Collaborator Doc',
		'post_content' => '<!-- wp:paragraph --><p>Shared notes.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
wp_mem_sharing_save_grants(
	$granted_page_id,
	array(
		array(
			'page_id' => $granted_page_id,
			'user_id' => 3,
			'level'   => 'edit',
		),
	)
);
wp_set_current_user( 3 );
$guest_embed = mcp_call(
	'embed-database',
	array(
		'pageId'     => $granted_page_id,
		'databaseId' => $embed_db['id'],
	)
);
mcp_assert( $embed_db['id'] === $guest_embed['embed']['databaseId'], 'Explicit edit-grant collaborator must be able to embed readable database.' );
$guest_remove = mcp_call(
	'remove-embedded-database',
	array(
		'pageId'     => $granted_page_id,
		'databaseId' => $embed_db['id'],
	)
);
mcp_assert( true === $guest_remove['removed'], 'Explicit edit-grant collaborator must be able to remove embed.' );

// Private database embedded in public page must be redacted for unauthorized readers.
wp_set_current_user( 1 );
$private_db = $views_create_db( array( 'title' => 'Executive Compensation', 'visibility' => 'private' ) );
$views_create_record( $private_db['id'], array( 'title' => 'Secret Salary Row' ) );
mcp_call( 'embed-database', array( 'pageId' => $granted_page_id, 'databaseId' => $private_db['id'] ) );
wp_set_current_user( 3 );
$redacted_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $granted_page_id ) );
mcp_assert( 1 === count( $redacted_embeds['embeds'] ), 'Expected 1 restricted embed entry.' );
mcp_assert( false === $redacted_embeds['embeds'][0]['accessible'], 'Private database embed must not be accessible to subscriber.' );
mcp_assert( 'database_unavailable' === $redacted_embeds['embeds'][0]['reason'], 'Expected database_unavailable reason.' );
mcp_assert( '' === $redacted_embeds['embeds'][0]['databaseTitle'] && 0 === $redacted_embeds['embeds'][0]['databaseId'], 'Private database ID/title leaked.' );
mcp_assert( empty( $redacted_embeds['embeds'][0]['records'] ), 'Private database records leaked.' );
mcp_denied( 'embed-database', array( 'pageId' => $granted_page_id, 'databaseId' => $private_db['id'] ), 403 );

// #44 — Embed two distinct saved views of the same database & deny private views of another user.
wp_set_current_user( 1 );
$active_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $embed_db['id'],
		'name'       => 'Active Only',
		'layout'     => 'table',
		'visibility' => 'shared',
		'filters'    => array( array( 'field' => 'status', 'op' => 'neq', 'value' => 'Done' ) ),
	)
)['view'];
$done_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $embed_db['id'],
		'name'       => 'Completed Only',
		'layout'     => 'list',
		'visibility' => 'shared',
		'filters'    => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'Done' ) ),
	)
)['view'];
$secret_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $embed_db['id'],
		'name'       => 'Admin Hidden View',
		'layout'     => 'table',
		'visibility' => 'private',
	)
)['view'];

mcp_call( 'embed-database', array( 'pageId' => $doc_id, 'databaseId' => $embed_db['id'], 'viewId' => $active_view['id'] ) );
mcp_call( 'embed-database', array( 'pageId' => $doc_id, 'databaseId' => $embed_db['id'], 'viewId' => $done_view['id'] ) );

$two_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $doc_id ) );
mcp_assert( 2 === count( $two_embeds['embeds'] ), 'Expected two linked view embeds.' );
mcp_assert( $active_view['id'] === $two_embeds['embeds'][0]['viewId'] && 'table' === $two_embeds['embeds'][0]['effectiveLayout'], 'First embed lost saved table view identity.' );
mcp_assert( $done_view['id'] === $two_embeds['embeds'][1]['viewId'] && 'list' === $two_embeds['embeds'][1]['effectiveLayout'], 'Second embed lost saved list view identity.' );
mcp_assert( array( $embed_r1['id'] ) === array_column( $two_embeds['embeds'][0]['records'], 'id' ), 'Active view embed returned wrong rows.' );
mcp_assert( array( $embed_r2['id'] ) === array_column( $two_embeds['embeds'][1]['records'], 'id' ), 'Completed view embed returned wrong rows.' );

// Updating source record shifts it between linked views without duplicating rows.
$views_update_record( $embed_db['id'], $embed_r1['id'], array( 'fields' => array( 'status' => 'Done' ) ) );
$two_embeds_moved = mcp_call( 'list-embedded-databases', array( 'pageId' => $doc_id ) );
mcp_assert( empty( $two_embeds_moved['embeds'][0]['records'] ), 'Moved record should leave Active Only embed.' );
mcp_assert( 2 === count( $two_embeds_moved['embeds'][1]['records'] ), 'Moved record should appear in Completed Only embed.' );

// Deny unknown viewId and another user's private viewId on embed-database.
mcp_denied( 'embed-database', array( 'pageId' => $doc_id, 'databaseId' => $embed_db['id'], 'viewId' => 'view_nonexistent' ), 404 );
wp_set_current_user( 2 );
mcp_denied( 'embed-database', array( 'pageId' => $doc_id, 'databaseId' => $embed_db['id'], 'viewId' => $secret_view['id'] ), 403 );

// Admin embeds their private view -> editor reading page embeds gets redacted view_unavailable.
wp_set_current_user( 1 );
mcp_call( 'embed-database', array( 'pageId' => $doc_id, 'databaseId' => $embed_db['id'], 'viewId' => $secret_view['id'] ) );
wp_set_current_user( 2 );
$editor_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $doc_id ) );
mcp_assert( 3 === count( $editor_embeds['embeds'] ), 'Expected 3 embeds on page.' );
mcp_assert( false === $editor_embeds['embeds'][2]['accessible'], 'Private view embed must not be accessible to editor.' );
mcp_assert( 'view_unavailable' === $editor_embeds['embeds'][2]['reason'], 'Expected view_unavailable reason.' );
mcp_assert( '' === $editor_embeds['embeds'][2]['viewName'] && '' === $editor_embeds['embeds'][2]['viewId'], 'Private view identity leaked.' );
mcp_assert( empty( $editor_embeds['embeds'][2]['records'] ), 'Private view records leaked.' );
mcp_feature( 44 );

// =============================================================================
// #45 — Editable table projection
// #46 — Compact list projection
// #47 — Kanban board grouped by status
// =============================================================================

wp_set_current_user( 1 );
$proj_db = $views_create_db( array( 'title' => 'Product Delivery' ) );
$pr1 = $views_create_record(
	$proj_db['id'],
	array(
		'title'  => 'Login timeout',
		'fields' => array( 'status' => 'To do', 'due_date' => '2026-07-10', 'owner' => 1, 'priority' => 1, 'notes' => 'Repro needed' ),
	)
);
$pr2 = $views_create_record(
	$proj_db['id'],
	array(
		'title'      => 'API schema',
		'visibility' => 'private',
		'fields'     => array( 'status' => 'In progress', 'due_date' => '2026-07-14', 'owner' => 2, 'priority' => 2, 'notes' => 'OpenAPI draft' ),
	)
);
$pr3 = $views_create_record(
	$proj_db['id'],
	array(
		'title'  => 'Legacy item',
		'fields' => array( 'status' => '', 'priority' => 3, 'notes' => 'No lane assigned' ),
	)
);

// #45 Table projection returns typed fields, stable IDs, revisions and editability.
$table = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_table' ) );
mcp_assert( 'table' === $table['projection']['layout'], 'Expected table projection layout.' );
mcp_assert( 3 === count( $table['records'] ), 'Expected 3 records in table.' );
$row1 = array_values( array_filter( $table['records'], static fn( $r ) => $r['id'] === $pr1['id'] ) )[0];
mcp_assert( 1 === $row1['revision'] && true === $row1['canEdit'], 'Expected revision 1 and canEdit true for admin.' );
mcp_assert( 'To do' === $row1['fields']['status'] && 1 === $row1['fields']['priority'], 'Table row fields mismatch.' );

$views_update_record( $proj_db['id'], $pr1['id'], array( 'revision' => 1, 'fields' => array( 'status' => 'Review', 'priority' => 9 ) ) );
$table_after = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_table' ) );
$row1_after = array_values( array_filter( $table_after['records'], static fn( $r ) => $r['id'] === $pr1['id'] ) )[0];
mcp_assert( 'Review' === $row1_after['fields']['status'] && 9 === $row1_after['fields']['priority'], 'Updated cells not reflected in table query.' );
mcp_assert( 'Repro needed' === $row1_after['fields']['notes'] && $row1_after['revision'] > 1, 'Untouched field lost or revision did not increment.' );

wp_set_current_user( 3 );
$reader_table = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_table' ) );
mcp_assert( false === $reader_table['canEdit'] && false === $reader_table['records'][0]['canEdit'], 'Subscriber should see read-only table.' );
mcp_feature( 45 );

// #46 Compact list respects configured summary fields, links, search and ad-hoc list layout.
wp_set_current_user( 1 );
$list_view = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_list' ) );
mcp_assert( 'list' === $list_view['projection']['layout'], 'Expected list projection layout.' );
mcp_assert( array( 'status', 'due_date', 'owner' ) === $list_view['visibleFields'], 'Compact list must respect saved summary fields.' );
mcp_assert( ! in_array( 'notes', $list_view['visibleFields'], true ), 'Hidden notes field should not be in list visibleFields.' );
mcp_assert( str_contains( $list_view['records'][0]['link'], '#/read/' ), 'List records must include workspace page destinations.' );

$list_narrow = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_list', 'search' => 'API schema' ) );
mcp_assert( array( $pr2['id'] ) === array_column( $list_narrow['records'], 'id' ), 'Search on list view did not narrow results.' );

$adhoc_list = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'layout' => 'list' ) );
mcp_assert( 'list' === $adhoc_list['activeView']['effectiveLayout'] && 'list' === $adhoc_list['projection']['layout'], 'Ad-hoc list layout override failed.' );
mcp_feature( 46 );

// #47 Kanban board groups records into status lanes plus Unassigned and enforces privacy on lane counts.
$board = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_board' ) );
mcp_assert( 'board' === $board['projection']['layout'] && 'status' === $board['projection']['statusField'], 'Expected board layout with statusField.' );
$lanes_by_key = array();
foreach ( $board['projection']['lanes'] as $lane ) {
	$lanes_by_key[ $lane['key'] ] = $lane;
}
mcp_assert( array( $pr1['id'] ) === $lanes_by_key['Review']['recordIds'], 'Review lane missing moved card.' );
mcp_assert( array( $pr2['id'] ) === $lanes_by_key['In progress']['recordIds'], 'In progress lane missing card.' );
mcp_assert( isset( $lanes_by_key[''] ) && true === $lanes_by_key['']['isUnassigned'] && array( $pr3['id'] ) === $lanes_by_key['']['recordIds'], 'Unassigned lane missing legacy card.' );

// Move card via record update and verify board updates cleanly.
$views_update_record( $proj_db['id'], $pr2['id'], array( 'fields' => array( 'status' => 'Done' ) ) );
$board_after = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_board' ) );
$after_lanes = array_column( $board_after['projection']['lanes'], null, 'key' );
mcp_assert( 0 === $after_lanes['In progress']['total'] && array( $pr2['id'] ) === $after_lanes['Done']['recordIds'], 'Board lanes did not reflect status move.' );

// Private record must not leak into subscriber's board lane totals.
wp_set_current_user( 3 );
$reader_board = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_board' ) );
$reader_lanes = array_column( $reader_board['projection']['lanes'], null, 'key' );
mcp_assert( 0 === $reader_lanes['Done']['total'] && 2 === $reader_board['pagination']['total'], 'Private record leaked into subscriber board lane total.' );
mcp_denied( 'query-view', array( 'databaseId' => $proj_db['id'], 'layout' => 'board', 'statusField' => 'notes' ), 422 );
mcp_feature( 47 );

// =============================================================================
// #48 — Plot dated records on a calendar
// =============================================================================

wp_set_current_user( 1 );
$cal_db = $views_create_db(
	array(
		'title'  => 'Editorial Calendar',
		'fields' => array(
			array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'Draft', 'Published' ), 'default' => 'Draft' ),
			array( 'id' => 'due_date', 'name' => 'Due date', 'type' => 'date', 'default' => '' ),
			array( 'id' => 'publish_date', 'name' => 'Publish date', 'type' => 'date', 'default' => '' ),
		),
	)
);
$cal_dec = $views_create_record( $cal_db['id'], array( 'title' => 'Mid-month feature', 'fields' => array( 'due_date' => '2026-12-15', 'publish_date' => '2026-12-18' ) ) );
$cal_jan = $views_create_record( $cal_db['id'], array( 'title' => 'Next month launch', 'fields' => array( 'due_date' => '2027-01-10', 'publish_date' => '' ) ) );
$cal_undated = $views_create_record( $cal_db['id'], array( 'title' => 'Backlog pitch', 'fields' => array( 'due_date' => '', 'publish_date' => '' ) ) );

$dec = mcp_call( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2026-12' ) );
mcp_assert( 'calendar' === $dec['projection']['layout'] && 'due_date' === $dec['projection']['dateField'], 'Expected calendar projection on due_date.' );
mcp_assert( '2026-12' === $dec['projection']['month'], 'Calendar month mismatch.' );
$dec_days = array_column( $dec['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $cal_dec['id'] ) === ( $dec_days['2026-12-15'] ?? array() ), 'December feature missing from 2026-12-15.' );
mcp_assert( ! isset( $dec_days['2027-01-10'] ), 'January record leaked into December calendar.' );
mcp_assert( array( $cal_undated['id'] ) === $dec['projection']['undated']['recordIds'], 'Undated pitch missing from undated bucket.' );

// Switch active dateField to publish_date.
$dec_pub = mcp_call( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2026-12', 'dateField' => 'publish_date' ) );
$pub_days = array_column( $dec_pub['projection']['days'], 'recordIds', 'date' );
mcp_assert( 'publish_date' === $dec_pub['projection']['dateField'] && array( $cal_dec['id'] ) === ( $pub_days['2026-12-18'] ?? array() ), 'Switching calendar dateField failed.' );

// Schedule undated record and move across months.
$views_update_record( $cal_db['id'], $cal_undated['id'], array( 'fields' => array( 'due_date' => '2026-12-20' ) ) );
$dec_scheduled = mcp_call( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2026-12' ) );
$sched_days = array_column( $dec_scheduled['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $cal_undated['id'] ) === ( $sched_days['2026-12-20'] ?? array() ) && 0 === $dec_scheduled['projection']['undated']['total'], 'Scheduling undated item did not update calendar.' );

$views_update_record( $cal_db['id'], $cal_undated['id'], array( 'fields' => array( 'due_date' => '2027-01-15' ) ) );
$jan = mcp_call( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2027-01' ) );
$jan_days = array_column( $jan['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $cal_jan['id'] ) === ( $jan_days['2027-01-10'] ?? array() ) && array( $cal_undated['id'] ) === ( $jan_days['2027-01-15'] ?? array() ), 'Rescheduled item missing from January calendar.' );

mcp_denied( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2026-13' ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'dateField' => 'status' ), 422 );
mcp_feature( 48 );

// =============================================================================
// #49 — Save view layouts, sorting and grouping
// #52 — Choose the fields shown in each view
// =============================================================================

wp_set_current_user( 1 );
$views_db = $views_create_db( array( 'title' => 'Sprint Tasks' ) );
$v_r1 = $views_create_record( $views_db['id'], array( 'title' => 'Fix auth bug', 'fields' => array( 'status' => 'In progress', 'priority' => 1, 'notes' => 'OAuth fix' ) ) );
$v_r2 = $views_create_record( $views_db['id'], array( 'title' => 'Ship dark mode', 'fields' => array( 'status' => 'In progress', 'priority' => 5, 'notes' => 'Tokens' ) ) );
$v_r3 = $views_create_record( $views_db['id'], array( 'title' => 'Write docs', 'fields' => array( 'status' => 'To do', 'priority' => 2, 'notes' => 'Guide' ) ) );
$v_r4 = $views_create_record( $views_db['id'], array( 'title' => 'Close billing', 'fields' => array( 'status' => 'Done', 'priority' => 4, 'notes' => 'Q4' ) ) );

$grouped_res = mcp_call(
	'create-view',
	array(
		'databaseId'    => $views_db['id'],
		'name'          => 'Grouped by status',
		'layout'        => 'table',
		'visibility'    => 'shared',
		'groupBy'       => 'status',
		'sort'          => array( array( 'field' => 'priority', 'direction' => 'desc' ) ),
		'visibleFields' => array( 'notes', 'status', 'priority' ),
		'pageSize'      => 10,
	)
);
$grouped_id = $grouped_res['view']['id'];
mcp_assert( 'status' === $grouped_res['view']['groupBy'], 'Saved view did not persist groupBy.' );
mcp_assert( array( 'notes', 'status', 'priority' ) === $grouped_res['view']['visibleFields'], 'Saved view did not preserve visibleFields order.' );
mcp_assert( str_ends_with( (string) $grouped_res['view']['link'], '#/database/' . $views_db['id'] . '/' . $grouped_id ), 'create-view must return a direct saved-view workspace link.' );

$grouped_query = mcp_call( 'query-view', array( 'databaseId' => $views_db['id'], 'viewId' => $grouped_id ) );
mcp_assert( str_ends_with( (string) $grouped_query['activeView']['link'], '#/database/' . $views_db['id'] . '/' . $grouped_id ), 'query-view activeView must include its direct saved-view workspace link.' );
mcp_assert( array( 'notes', 'status', 'priority' ) === $grouped_query['visibleFields'], 'Query did not return saved visibleFields order.' );
mcp_assert( array( 'notes', 'status', 'priority' ) === array_column( $grouped_query['visibleColumns'], 'id' ), 'visibleColumns order mismatch.' );
$groups_by_key = array_column( $grouped_query['projection']['groups'], null, 'key' );
mcp_assert( 3 === count( $groups_by_key ), 'Expected 3 status groups.' );
mcp_assert( array( $v_r2['id'], $v_r1['id'] ) === $groups_by_key['In progress']['recordIds'], 'Sort order inside In progress group failed.' );

// Second view with distinct visibleFields; updating first view leaves second view untouched (#52).
$compact_res = mcp_call(
	'create-view',
	array(
		'databaseId'    => $views_db['id'],
		'name'          => 'Compact Summary',
		'layout'        => 'table',
		'visibility'    => 'shared',
		'visibleFields' => array( 'priority', 'due_date' ),
	)
);
$compact_id = $compact_res['view']['id'];

mcp_call(
	'update-view',
	array(
		'databaseId'    => $views_db['id'],
		'viewId'        => $grouped_id,
		'visibleFields' => array( 'status', 'priority' ),
		'setAsDefault'  => true,
	)
);
$all_listed = mcp_call( 'list-views', array( 'databaseId' => $views_db['id'] ) );
$listed_by_id = array_column( $all_listed['views'], null, 'id' );
mcp_assert( $grouped_id === $all_listed['defaultViewId'], 'setAsDefault did not update defaultViewId.' );
mcp_assert( array( 'status', 'priority' ) === $listed_by_id[ $grouped_id ]['visibleFields'], 'Updated visibleFields did not persist.' );
mcp_assert( array( 'priority', 'due_date' ) === $listed_by_id[ $compact_id ]['visibleFields'], 'Updating one view unexpectedly modified another view.' );
mcp_denied( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $compact_id, 'visibleFields' => array( 'nonexistent_col' ) ), 422 );
mcp_feature( 52 );

// Private view isolation & per-user ownership (#49).
$admin_priv = mcp_call(
	'create-view',
	array(
		'databaseId' => $views_db['id'],
		'name'       => 'Admin Scratchpad',
		'layout'     => 'grid',
		'visibility' => 'private',
	)
)['view'];
mcp_denied( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $admin_priv['id'], 'setAsDefault' => true ), 422 );

wp_set_current_user( 2 );
$editor_views = mcp_call( 'list-views', array( 'databaseId' => $views_db['id'] ) );
mcp_assert( ! in_array( $admin_priv['id'], array_column( $editor_views['views'], 'id' ), true ), 'Admin private view leaked to editor list-views.' );
mcp_denied( 'query-view', array( 'databaseId' => $views_db['id'], 'viewId' => $admin_priv['id'] ), 403 );
mcp_denied( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $admin_priv['id'], 'name' => 'Hijack' ), 403 );
mcp_denied( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $admin_priv['id'] ), 403 );

// Subscriber can create/update/delete own private view, cannot create/modify/delete shared views.
wp_set_current_user( 3 );
mcp_denied( 'create-view', array( 'databaseId' => $views_db['id'], 'name' => 'Blocked Shared', 'visibility' => 'shared' ), 403 );
mcp_denied( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $compact_id, 'name' => 'Blocked Edit' ), 403 );
mcp_denied( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $compact_id ), 403 );

$sub_priv = mcp_call(
	'create-view',
	array(
		'databaseId' => $views_db['id'],
		'name'       => 'My Personal List',
		'layout'     => 'list',
		'visibility' => 'private',
	)
)['view'];
mcp_denied( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $sub_priv['id'], 'visibility' => 'shared' ), 403 );
$sub_updated = mcp_call( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $sub_priv['id'], 'name' => 'My Updated List' ) )['view'];
mcp_assert( 'My Updated List' === $sub_updated['name'], 'Subscriber could not update own private view.' );
$sub_deleted = mcp_call( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $sub_priv['id'] ) );
mcp_assert( true === $sub_deleted['deleted'] && $sub_priv['id'] === $sub_deleted['deletedViewId'], 'Subscriber could not delete own private view.' );

// Delete a view as admin without deleting records; reject unknown viewId and last shared view deletion.
wp_set_current_user( 1 );
mcp_call( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $admin_priv['id'] ) );
mcp_call( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $compact_id ) );
mcp_denied( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => 'view_does_not_exist' ), 404 );
mcp_denied( 'query-view', array( 'databaseId' => $views_db['id'], 'viewId' => '../bad' ), 422 );

$after_del_records = mcp_call( 'query-view', array( 'databaseId' => $views_db['id'] ) );
mcp_assert( 4 === count( $after_del_records['records'] ), 'Deleting views must not delete database records.' );

// Cannot delete the final remaining shared view.
$remaining_shared = array_values( array_filter( mcp_call( 'list-views', array( 'databaseId' => $views_db['id'] ) )['views'], static fn( $v ) => 'shared' === $v['visibility'] ) );
for ( $i = 0; $i < count( $remaining_shared ) - 1; ++$i ) {
	mcp_call( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $remaining_shared[ $i ]['id'] ) );
}
mcp_denied( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => end( $remaining_shared )['id'] ), 422 );
mcp_feature( 49 );

// =============================================================================
// #50 — Filter operators for database fields
// #51 — Apply common filters in one click (quick filter presets)
// =============================================================================

wp_set_current_user( 1 );
$filter_schema = wp_mem_databases_default_schema();
$filter_schema[] = array( 'id' => 'approved', 'name' => 'Approved', 'type' => 'boolean', 'options' => array(), 'default' => false );
$filter_db = $views_create_db( array( 'title' => 'Deliverables', 'fields' => $filter_schema ) );

$f1 = $views_create_record( $filter_db['id'], array( 'title' => 'Alpha spec', 'fields' => array( 'priority' => 2, 'due_date' => '2026-05-05', 'owner' => 1, 'status' => 'To do', 'tags' => array( 'Docs' ), 'approved' => false ) ) );
$f2 = $views_create_record( $filter_db['id'], array( 'title' => 'Beta rollout', 'fields' => array( 'priority' => 8, 'due_date' => '2026-05-12', 'owner' => 1, 'status' => 'In progress', 'tags' => array( 'Urgent', 'Engineering' ), 'approved' => true ) ) );
$f3 = $views_create_record( $filter_db['id'], array( 'title' => 'Gamma audit', 'fields' => array( 'priority' => 5, 'due_date' => '2026-05-20', 'owner' => 2, 'status' => 'Review', 'tags' => array( 'Urgent' ), 'approved' => true ) ) );
$f4 = $views_create_record( $filter_db['id'], array( 'title' => 'Delta archive', 'fields' => array( 'priority' => 10, 'due_date' => '2026-06-01', 'owner' => 1, 'status' => 'Done', 'tags' => array(), 'approved' => false ) ) );
$f5 = $views_create_record( $filter_db['id'], array( 'title' => 'Unscheduled idea', 'fields' => array( 'priority' => null, 'due_date' => '', 'owner' => null, 'status' => 'To do', 'tags' => array(), 'approved' => false ) ) );

$meta_views = mcp_call( 'list-views', array( 'databaseId' => $filter_db['id'] ) );
mcp_assert( isset( $meta_views['operatorsByType']['number'], $meta_views['operatorsByType']['date'], $meta_views['operatorsByType']['person'] ), 'operatorsByType missing expected field types.' );

// Combine number >= 5 AND date before 2026-05-25.
$combo = mcp_call(
	'query-view',
	array(
		'databaseId' => $filter_db['id'],
		'filters'    => array(
			array( 'field' => 'priority', 'op' => 'gte', 'value' => 5 ),
			array( 'field' => 'due_date', 'op' => 'before', 'value' => '2026-05-25' ),
		),
	)
);
$combo_ids = array_column( $combo['records'], 'id' );
sort( $combo_ids );
$expected_combo = array( $f2['id'], $f3['id'] );
sort( $expected_combo );
mcp_assert( $expected_combo === $combo_ids, 'Combined number + date filter failed.' );

// is_empty on date, status in list, boolean eq, and viewer-relative is_me.
$empty_date = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'due_date', 'op' => 'is_empty' ) ) ) );
mcp_assert( array( $f5['id'] ) === array_column( $empty_date['records'], 'id' ), 'is_empty filter on date failed.' );

$status_in = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'status', 'op' => 'in', 'value' => array( 'Review', 'Done' ) ) ) ) );
mcp_assert( 2 === count( $status_in['records'] ), 'Status "in" filter failed.' );

$bool_true = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'approved', 'op' => 'eq', 'value' => true ) ) ) );
mcp_assert( 2 === count( $bool_true['records'] ), 'Boolean eq true filter failed.' );

$mine_admin = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'owner', 'op' => 'is_me' ) ) ) );
mcp_assert( 3 === count( $mine_admin['records'] ), 'is_me for admin should match 3 records.' );
wp_set_current_user( 2 );
$mine_editor = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'owner', 'op' => 'is_me' ) ) ) );
mcp_assert( array( $f3['id'] ) === array_column( $mine_editor['records'], 'id' ), 'is_me for editor should match only Gamma audit.' );

// replaceFilters clears a saved view's built-in filters.
wp_set_current_user( 1 );
$done_only_v = mcp_call(
	'create-view',
	array(
		'databaseId' => $filter_db['id'],
		'name'       => 'Only Done',
		'filters'    => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'Done' ) ),
	)
)['view'];
$replaced = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'viewId' => $done_only_v['id'], 'replaceFilters' => true, 'filters' => array() ) );
mcp_assert( 5 === count( $replaced['records'] ), 'replaceFilters true with empty filters should clear saved view filters.' );

// Invalid field/operator pairs and mistyped values fail safely with 422.
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'missing_field', 'op' => 'eq', 'value' => 'x' ) ) ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'notes', 'op' => 'gt', 'value' => '5' ) ) ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'due_date', 'op' => 'before', 'value' => '2026-02-30' ) ) ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'priority', 'op' => 'gte', 'value' => 'not-a-number' ) ) ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'approved', 'op' => 'eq', 'value' => 'maybe' ) ) ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'owner', 'op' => 'eq', 'value' => 'abc' ) ) ), 422 );
mcp_feature( 50 );

// #51 Quick filter presets: viewer-relative built-in My open items + custom preset lifecycle.
$presets_list = mcp_call( 'list-presets', array( 'databaseId' => $filter_db['id'] ) );
mcp_assert( true === $presets_list['canManage'], 'Admin should be able to manage presets.' );
mcp_assert( in_array( 'preset_my_open', array_column( $presets_list['presets'], 'id' ), true ), 'Built-in preset_my_open missing.' );

$admin_open = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => 'preset_my_open' ) );
mcp_assert( 2 === count( $admin_open['records'] ), 'My open items for admin should exclude Done and other owners.' );

wp_set_current_user( 2 );
$editor_open = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => 'preset_my_open' ) );
mcp_assert( array( $f3['id'] ) === array_column( $editor_open['records'], 'id' ), 'My open items for editor must evaluate relative to editor.' );

wp_set_current_user( 3 );
$reader_presets = mcp_call( 'list-presets', array( 'databaseId' => $filter_db['id'] ) );
mcp_assert( false === $reader_presets['canManage'], 'Subscriber must not have canManage on presets.' );
mcp_denied(
	'create-preset',
	array(
		'databaseId' => $filter_db['id'],
		'name'       => 'Blocked Preset',
		'filters'    => array( array( 'field' => 'tags', 'op' => 'contains', 'value' => 'Urgent' ) ),
	),
	403
);
mcp_denied( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => 'preset_my_open' ), 403 );

wp_set_current_user( 1 );
$urgent_preset = mcp_call(
	'create-preset',
	array(
		'databaseId' => $filter_db['id'],
		'name'       => 'Urgent items',
		'filters'    => array( array( 'field' => 'tags', 'op' => 'contains', 'value' => 'Urgent' ) ),
	)
)['preset'];

$urgent_query = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ) );
mcp_assert( 2 === count( $urgent_query['records'] ), 'Custom Urgent items preset returned wrong count.' );

$deleted_preset = mcp_call( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ) );
mcp_assert( true === $deleted_preset['deleted'] && $urgent_preset['id'] === $deleted_preset['deletedPresetId'], 'delete-preset did not confirm deletion.' );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ), 404 );
mcp_denied( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ), 404 );
mcp_assert( 5 === count( mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'] ) )['records'] ), 'Deleting preset must not change records.' );
mcp_feature( 51 );

// =============================================================================
// #53 — Find a record within one database
// =============================================================================

wp_set_current_user( 1 );
$eng_db = $views_create_db( array( 'title' => 'Engineering' ) );
$mkt_db = $views_create_db( array( 'title' => 'Marketing' ) );

$eng1 = $views_create_record(
	$eng_db['id'],
	array(
		'title'   => 'Deploy billing service',
		'fields'  => array( 'status' => 'In progress', 'notes' => 'quarterly rollover' ),
		'content' => '<!-- wp:paragraph --><p>Check stripe webhook retry budget.</p><!-- /wp:paragraph -->',
	)
);
$eng2 = $views_create_record(
	$eng_db['id'],
	array(
		'title'   => 'Audit DNS records',
		'fields'  => array( 'status' => 'Done', 'notes' => 'cloudflare migration' ),
		'content' => '<!-- wp:paragraph --><p>Verify zone TTL defaults.</p><!-- /wp:paragraph -->',
	)
);
$views_create_record(
	$mkt_db['id'],
	array(
		'title'   => 'Deploy billing newsletter',
		'fields'  => array( 'status' => 'In progress', 'notes' => 'quarterly rollover' ),
		'content' => '<!-- wp:paragraph --><p>Check stripe webhook retry copy.</p><!-- /wp:paragraph -->',
	)
);

$s_title = mcp_call( 'query-view', array( 'databaseId' => $eng_db['id'], 'search' => 'billing' ) );
mcp_assert( array( $eng1['id'] ) === array_column( $s_title['records'], 'id' ), 'Title search must match current DB only.' );

$s_prop = mcp_call( 'query-view', array( 'databaseId' => $eng_db['id'], 'search' => 'cloudflare' ) );
mcp_assert( array( $eng2['id'] ) === array_column( $s_prop['records'], 'id' ), 'Property search failed.' );

$s_body = mcp_call( 'query-view', array( 'databaseId' => $eng_db['id'], 'search' => 'webhook retry' ) );
mcp_assert( array( $eng1['id'] ) === array_column( $s_body['records'], 'id' ), 'Record body search failed or leaked second DB.' );

$s_combo = mcp_call(
	'query-view',
	array(
		'databaseId' => $eng_db['id'],
		'search'     => 'billing',
		'filters'    => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'Done' ) ),
	)
);
mcp_assert( empty( $s_combo['records'] ), 'Combined search and filter should exclude non-matching status.' );
mcp_denied( 'query-view', array( 'databaseId' => $eng_db['id'], 'search' => str_repeat( 'a', 201 ) ) );
mcp_feature( 53 );

// =============================================================================
// #58 — Optimize loading for large database views & independent board lane paging
// =============================================================================

wp_set_current_user( 1 );
$big_db = $views_create_db( array( 'title' => 'Large Backlog' ) );
$expected_all_ids = array();
$todo_ids = array();
$done_ids = array();
$unassigned_ids = array();

// 12 To do + 3 Done + 6 Unassigned = 21 records, ALL with equal priority = 5 to verify deterministic ID tie-breaking.
for ( $i = 1; $i <= 12; ++$i ) {
	$rec = $views_create_record( $big_db['id'], array( 'title' => sprintf( 'Todo %02d', $i ), 'fields' => array( 'status' => 'To do', 'priority' => 5 ) ) );
	$expected_all_ids[] = $rec['id'];
	$todo_ids[] = $rec['id'];
}
for ( $i = 1; $i <= 3; ++$i ) {
	$rec = $views_create_record( $big_db['id'], array( 'title' => sprintf( 'Done %02d', $i ), 'fields' => array( 'status' => 'Done', 'priority' => 5 ) ) );
	$expected_all_ids[] = $rec['id'];
	$done_ids[] = $rec['id'];
}
for ( $i = 1; $i <= 6; ++$i ) {
	$rec = $views_create_record( $big_db['id'], array( 'title' => sprintf( 'Loose %02d', $i ), 'fields' => array( 'status' => '', 'priority' => 5 ) ) );
	$expected_all_ids[] = $rec['id'];
	$unassigned_ids[] = $rec['id'];
}
sort( $expected_all_ids );
sort( $todo_ids );
sort( $done_ids );
sort( $unassigned_ids );

$seen_ids = array();
for ( $p = 1; $p <= 3; ++$p ) {
	$pg = mcp_call(
		'query-view',
		array(
			'databaseId' => $big_db['id'],
			'sort'       => array( array( 'field' => 'priority', 'direction' => 'asc' ) ),
			'page'       => $p,
			'perPage'    => 10,
		)
	);
	mcp_assert( 21 === $pg['pagination']['total'] && 3 === $pg['pagination']['totalPages'], 'Unexpected pagination totals.' );
	mcp_assert( ( $p < 3 ) === $pg['pagination']['hasMore'], 'hasMore mismatch on page ' . $p );
	foreach ( $pg['records'] as $rec ) {
		$seen_ids[] = $rec['id'];
	}
}
mcp_assert( $expected_all_ids === $seen_ids, 'Multi-page traversal with equal sort keys had duplicates, omissions or unstable order.' );

// Independent board lane pagination (To do page 2, Unassigned page 2, Done stays on page 1).
$board_paged = mcp_call(
	'query-view',
	array(
		'databaseId'     => $big_db['id'],
		'viewId'         => 'view_board',
		'sort'           => array( array( 'field' => 'priority', 'direction' => 'asc' ) ),
		'perPage'        => 5,
		'lanePages'      => array( 'To do' => 2 ),
		'unassignedPage' => 2,
	)
);
$paged_lanes = array_column( $board_paged['projection']['lanes'], null, 'key' );
mcp_assert( 2 === $paged_lanes['To do']['page'] && 3 === $paged_lanes['To do']['totalPages'] && true === $paged_lanes['To do']['hasMore'], 'To do lane cursor metadata wrong.' );
mcp_assert( array_slice( $todo_ids, 5, 5 ) === $paged_lanes['To do']['recordIds'], 'To do page 2 returned wrong cards.' );
mcp_assert( 1 === $paged_lanes['Done']['page'] && $done_ids === $paged_lanes['Done']['recordIds'], 'Done lane should remain independently on page 1.' );
mcp_assert( 2 === $paged_lanes['']['page'] && array_slice( $unassigned_ids, 5, 1 ) === $paged_lanes['']['recordIds'], 'Unassigned lane page 2 returned wrong card.' );

// Enforce bounds before running query.
mcp_denied( 'query-view', array( 'databaseId' => $big_db['id'], 'perPage' => 101 ) );
mcp_denied( 'query-view', array( 'databaseId' => $big_db['id'], 'perPage' => 0 ) );
mcp_denied( 'query-view', array( 'databaseId' => $big_db['id'], 'page' => 0 ) );
mcp_denied( 'query-view', array( 'databaseId' => $big_db['id'], 'viewId' => 'view_board', 'lanePages' => array( 'To do' => 0 ) ) );
mcp_denied( 'create-view', array( 'databaseId' => $big_db['id'], 'name' => 'Too big', 'pageSize' => 101 ) );
mcp_denied( 'update-view', array( 'databaseId' => $big_db['id'], 'viewId' => 'view_table' ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $big_db['id'], 'filters' => array_fill( 0, 26, array( 'field' => 'status', 'op' => 'is_not_empty' ) ) ) );
mcp_denied( 'query-view', array( 'databaseId' => $big_db['id'], 'sort' => array_fill( 0, 13, array( 'field' => 'title', 'direction' => 'asc' ) ) ) );
mcp_feature( 58 );

// =============================================================================
// Additional edge cases: empty DB, statusField/groupBy overrides, position,
// password-protected/private pages, trashed DB, and unauthenticated denials
// =============================================================================

wp_set_current_user( 1 );

// Empty database across table, board, and calendar layouts.
$empty_db = $views_create_db( array( 'title' => 'Empty Tracker' ) );
$empty_table = mcp_call( 'query-view', array( 'databaseId' => $empty_db['id'], 'layout' => 'table' ) );
mcp_assert( 0 === $empty_table['pagination']['total'] && empty( $empty_table['records'] ), 'Empty table query failed.' );
$empty_board = mcp_call( 'query-view', array( 'databaseId' => $empty_db['id'], 'layout' => 'board' ) );
mcp_assert( 'board' === $empty_board['projection']['layout'] && 4 === count( $empty_board['projection']['lanes'] ), 'Empty board should still list schema lanes.' );
$empty_cal = mcp_call( 'query-view', array( 'databaseId' => $empty_db['id'], 'layout' => 'calendar', 'month' => '2026-12' ) );
mcp_assert( 'calendar' === $empty_cal['projection']['layout'] && 0 === $empty_cal['projection']['undated']['total'], 'Empty calendar query failed.' );

// Dual status field override & ad-hoc groupBy.
$dual_db = $views_create_db(
	array(
		'title'  => 'Dual Status Board',
		'fields' => array(
			array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'Open', 'Closed' ), 'default' => 'Open' ),
			array( 'id' => 'stage', 'name' => 'Stage', 'type' => 'status', 'options' => array( 'Intake', 'Build', 'Ship' ), 'default' => 'Intake' ),
		),
	)
);
$d_rec = $views_create_record( $dual_db['id'], array( 'title' => 'Launch feature', 'fields' => array( 'status' => 'Open', 'stage' => 'Build' ) ) );
$stage_board = mcp_call( 'query-view', array( 'databaseId' => $dual_db['id'], 'layout' => 'board', 'statusField' => 'stage' ) );
$stage_lanes = array_column( $stage_board['projection']['lanes'], null, 'key' );
mcp_assert( 'stage' === $stage_board['projection']['statusField'] && array( $d_rec['id'] ) === $stage_lanes['Build']['recordIds'], 'Custom statusField override failed.' );
$adhoc_grouped = mcp_call( 'query-view', array( 'databaseId' => $dual_db['id'], 'layout' => 'table', 'groupBy' => 'stage' ) );
mcp_assert( 'stage' === $adhoc_grouped['projection']['groupBy'] && 'Build' === $adhoc_grouped['projection']['groups'][0]['key'], 'Ad-hoc groupBy override failed.' );

// Position 0 insertion and out-of-range position rejection on embed-database.
$pos_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Positioned Embeds',
		'post_content' => '<!-- wp:paragraph --><p>Trailing note.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
$prepended = mcp_call( 'embed-database', array( 'pageId' => $pos_page, 'databaseId' => $dual_db['id'], 'position' => 0 ) );
mcp_assert( 0 === $prepended['blockIndex'] && 0 === $prepended['embedIndex'], 'Expected embed prepended at block index 0.' );
mcp_denied( 'embed-database', array( 'pageId' => $pos_page, 'databaseId' => $dual_db['id'], 'position' => 99 ), 422 );

// Private and password-protected pages denied to subscriber.
$priv_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Admin Private Note',
		'post_content' => '<!-- wp:wp-mem/database {"databaseId":' . (int) $dual_db['id'] . '} /-->',
		'post_author'  => 1,
	),
	true
);
$pw_page = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_password' => 'topsecret',
		'post_title'    => 'Locked Page',
		'post_content'  => '<!-- wp:wp-mem/database {"databaseId":' . (int) $dual_db['id'] . '} /-->',
		'post_author'   => 1,
	),
	true
);
wp_set_current_user( 3 );
mcp_denied( 'list-embedded-databases', array( 'pageId' => $priv_page ), 403 );
mcp_denied( 'list-embedded-databases', array( 'pageId' => $pw_page ), 403 );

// Trashed database returns 404.
wp_set_current_user( 1 );
wp_trash_post( $empty_db['id'] );
mcp_denied( 'query-view', array( 'databaseId' => $empty_db['id'] ), 404 );
mcp_denied( 'list-views', array( 'databaseId' => $empty_db['id'] ), 404 );
mcp_denied( 'embed-database', array( 'pageId' => $pos_page, 'databaseId' => $empty_db['id'] ), 404 );
mcp_denied( 'update-view', array( 'databaseId' => $empty_db['id'], 'viewId' => 'view_table', 'name' => 'Nope' ), 404 );

// Unauthenticated caller denied across abilities.
wp_set_current_user( 0 );
mcp_denied( 'query-view', array( 'databaseId' => $dual_db['id'] ) );
mcp_denied( 'list-views', array( 'databaseId' => $dual_db['id'] ) );
mcp_denied( 'list-presets', array( 'databaseId' => $dual_db['id'] ) );
mcp_denied( 'list-embedded-databases', array( 'pageId' => $pos_page ) );
mcp_denied( 'embed-database', array( 'pageId' => $pos_page, 'databaseId' => $dual_db['id'] ) );
