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
$embed_r1 = $views_update_record( $embed_db['id'], $embed_r1['id'], array( 'revision' => (int) $embed_r1['revision'], 'fields' => array( 'status' => 'Review' ) ) );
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

// #43 QA regression: embedded perPage and layout settings match across block render, REST and MCP for editors and readers.
$paged_embed_db = $views_create_db( array( 'title' => 'Paged Embed Tasks' ) );
for ( $i = 1; $i <= 7; ++$i ) {
	$views_create_record(
		$paged_embed_db['id'],
		array(
			'title'      => sprintf( 'Shared Task %02d', $i ),
			'visibility' => 'workspace',
			'fields'     => array( 'status' => $i <= 4 ? 'To do' : 'In progress', 'priority' => $i ),
		)
	);
}
$views_create_record(
	$paged_embed_db['id'],
	array(
		'title'      => 'Confidential Task 08',
		'visibility' => 'private',
		'fields'     => array( 'status' => 'Done', 'priority' => 8 ),
	)
);
$settings_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Embed Display Settings',
		'post_content' => '<!-- wp:paragraph --><p>Opening context.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
wp_mem_sharing_save_grants(
	$settings_page,
	array(
		array(
			'page_id' => $settings_page,
			'user_id' => 3,
			'level'   => 'read',
		),
	)
);
$embed_five  = mcp_call( 'embed-database', array( 'pageId' => $settings_page, 'databaseId' => $paged_embed_db['id'], 'perPage' => 5 ) );
$embed_board = mcp_call( 'embed-database', array( 'pageId' => $settings_page, 'databaseId' => $paged_embed_db['id'], 'layout' => 'board', 'perPage' => 5 ) );
mcp_assert( 5 === $embed_five['embed']['perPage'] && 'table' === $embed_five['embed']['effectiveLayout'], 'Embed 1 did not retain perPage=5 and table layout.' );
mcp_assert( 5 === $embed_board['embed']['perPage'] && 'board' === $embed_board['embed']['effectiveLayout'], 'Embed 2 did not retain board layout and perPage=5.' );

$admin_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $settings_page ) )['embeds'];
$admin_rest_five = wp_mem_mcp_request( 'GET', '/databases/' . $paged_embed_db['id'], array( 'page' => 1, 'perPage' => 5 ) );
$admin_rest_board = wp_mem_mcp_request( 'GET', '/databases/' . $paged_embed_db['id'], array( 'layout' => 'board', 'perPage' => 5 ) );
mcp_assert( 5 === count( $admin_embeds[0]['records'] ) && 8 === $admin_embeds[0]['pagination']['total'] && 2 === $admin_embeds[0]['pagination']['totalPages'], 'Admin MCP embed pagination mismatch.' );
mcp_assert( 5 === count( $admin_rest_five['records'] ) && 8 === $admin_rest_five['pagination']['total'], 'Admin REST pagination must match MCP embed.' );
mcp_assert( 'board' === $admin_embeds[1]['effectiveLayout'] && 'board' === $admin_rest_board['activeView']['effectiveLayout'], 'REST and MCP effective board layout must match.' );

$rendered_five = wp_mem_databases_render_block( array( 'databaseId' => $paged_embed_db['id'], 'perPage' => 5 ) );
$rendered_board = wp_mem_databases_render_block( array( 'databaseId' => $paged_embed_db['id'], 'layout' => 'board', 'perPage' => 5 ) );
mcp_assert( str_contains( $rendered_five, 'data-per-page="5"' ), 'Rendered block HTML missing data-per-page="5".' );
mcp_assert( str_contains( $rendered_board, 'data-layout="board"' ) && str_contains( $rendered_board, 'data-layout-override="board"' ) && str_contains( $rendered_board, 'data-per-page="5"' ), 'Rendered board block HTML missing layout/perPage attributes.' );

wp_set_current_user( 3 );
$reader_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $settings_page ) )['embeds'];
$reader_rest_five = wp_mem_mcp_request( 'GET', '/databases/' . $paged_embed_db['id'], array( 'page' => 1, 'perPage' => 5 ) );
$reader_rest_board = wp_mem_mcp_request( 'GET', '/databases/' . $paged_embed_db['id'], array( 'layout' => 'board', 'perPage' => 5 ) );
mcp_assert( 5 === $reader_embeds[0]['perPage'] && 7 === $reader_embeds[0]['pagination']['total'] && 5 === count( $reader_embeds[0]['records'] ), 'Reader MCP embed must preserve perPage=5 while excluding private row.' );
mcp_assert( 7 === $reader_rest_five['pagination']['total'] && 5 === count( $reader_rest_five['records'] ), 'Reader REST pagination must match MCP embed.' );
mcp_assert( 'board' === $reader_embeds[1]['effectiveLayout'] && 'board' === $reader_rest_board['activeView']['effectiveLayout'], 'Reader REST and MCP board layout must match.' );
mcp_assert( ! in_array( 'Confidential Task 08', array_column( $reader_embeds[0]['records'], 'title' ), true ), 'Private row leaked to reader embed.' );
wp_set_current_user( 1 );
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
$embed_r1 = $views_update_record( $embed_db['id'], $embed_r1['id'], array( 'revision' => (int) $embed_r1['revision'], 'fields' => array( 'status' => 'Done' ) ) );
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

// #44 QA regression: deleting a referenced saved view reports unavailable across REST, block render and MCP without dropping filters.
wp_set_current_user( 1 );
$ephemeral_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $embed_db['id'],
		'name'       => 'Temporary Filter',
		'layout'     => 'table',
		'visibility' => 'shared',
		'filters'    => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'To do' ) ),
	)
)['view'];
$del_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Deleted View Embed Page',
		'post_content' => '<!-- wp:paragraph --><p>Keep surrounding copy.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
wp_mem_sharing_save_grants(
	$del_page,
	array(
		array(
			'page_id' => $del_page,
			'user_id' => 3,
			'level'   => 'read',
		),
	)
);
mcp_call( 'embed-database', array( 'pageId' => $del_page, 'databaseId' => $embed_db['id'], 'viewId' => $ephemeral_view['id'] ) );
mcp_call( 'embed-database', array( 'pageId' => $del_page, 'databaseId' => $embed_db['id'], 'viewId' => $ephemeral_view['id'], 'perPage' => 3, 'layout' => 'list' ) );
mcp_call( 'delete-view', array( 'databaseId' => $embed_db['id'], 'viewId' => $ephemeral_view['id'] ) );

// REST GET and MCP list-embedded-databases/query-view agree on missing view without leaking unfiltered rows.
$rest_deleted = wp_mem_mcp_request( 'GET', '/databases/' . $embed_db['id'], array( 'viewId' => $ephemeral_view['id'] ) );
mcp_assert( is_wp_error( $rest_deleted ) && 'wp_mem_view_not_found' === $rest_deleted->get_error_code() && 404 === (int) ( $rest_deleted->get_error_data()['status'] ?? 0 ), 'REST must return 404 for deleted viewId instead of unfiltered fallback.' );
mcp_denied( 'query-view', array( 'databaseId' => $embed_db['id'], 'viewId' => $ephemeral_view['id'] ), 404 );

$mcp_deleted_embed = mcp_call( 'list-embedded-databases', array( 'pageId' => $del_page ) )['embeds'][0];
mcp_assert( false === $mcp_deleted_embed['accessible'] && 'view_unavailable' === $mcp_deleted_embed['reason'] && empty( $mcp_deleted_embed['records'] ), 'MCP embed must report deleted view unavailable with zero rows.' );

$GLOBALS['post'] = get_post( $del_page );
$rendered_deleted_editor = wp_mem_databases_render_block( array( 'databaseId' => $embed_db['id'], 'viewId' => $ephemeral_view['id'] ) );
mcp_assert( str_contains( $rendered_deleted_editor, 'data-embed-state="unavailable"' ) && ! str_contains( $rendered_deleted_editor, 'Build installer' ), 'Rendered deleted embed must not fall back to unfiltered rows.' );

$repair = array(
	'pageId'            => $del_page,
	'databaseId'        => $embed_db['id'],
	'viewId'            => $done_view['id'],
	'replaceEmbedIndex' => 1,
);
// Reader sees unavailable without private view title or edit capability, and cannot replace the embed block.
wp_set_current_user( 3 );
mcp_denied( 'embed-database', $repair, 403 );
$rest_private = wp_mem_mcp_request( 'GET', '/databases/' . $embed_db['id'], array( 'viewId' => $secret_view['id'] ) );
mcp_assert( is_wp_error( $rest_private ) && 'wp_mem_view_forbidden' === $rest_private->get_error_code() && ! str_contains( $rest_private->get_error_message(), 'Admin Hidden View' ), 'REST must deny private view without leaking title.' );
$rendered_deleted_reader = wp_mem_databases_render_block( array( 'databaseId' => $embed_db['id'], 'viewId' => $secret_view['id'] ) );
mcp_assert( str_contains( $rendered_deleted_reader, 'data-embed-state="unavailable"' ) && ! str_contains( $rendered_deleted_reader, 'data-can-edit-page="1"' ) && ! str_contains( $rendered_deleted_reader, 'Admin Hidden View' ) && ! str_contains( $rendered_deleted_reader, 'Build installer' ), 'Reader unavailable embed must hide private view title and rows.' );
$denied_replace = wp_mem_mcp_request(
	'PATCH',
	'/documents/' . $del_page . '/embed',
	array(
		'databaseId'     => $embed_db['id'],
		'previousViewId' => $ephemeral_view['id'],
		'occurrence'     => 0,
		'viewId'         => $done_view['id'],
	)
);
mcp_assert( is_wp_error( $denied_replace ) && 403 === (int) ( $denied_replace->get_error_data()['status'] ?? 0 ), 'Subscriber must not be able to replace an embedded view.' );

// Authorized editor can persist a valid replacement view while leaving surrounding paragraphs intact.
wp_set_current_user( 1 );
$unchanged = get_post( $del_page )->post_content;
mcp_denied( 'embed-database', array( 'replaceEmbedIndex' => 3 ) + $repair, 404 );
mcp_denied( 'embed-database', array( 'viewId' => '' ) + $repair, 422 );
mcp_denied( 'embed-database', array( 'position' => 0 ) + $repair, 422 );
mcp_assert( $unchanged === get_post( $del_page )->post_content, 'Invalid replacement requests must never insert or remove a block.' );
$repaired = mcp_call( 'embed-database', $repair );
mcp_assert( 1 === $repaired['embedIndex'] && 2 === count( $repaired['embeds'] ), 'Repair must replace only the requested embed.' );
mcp_assert( 'view_unavailable' === $repaired['embeds'][0]['reason'] && $done_view['id'] === $repaired['embed']['viewId'], 'Repairing the second occurrence must leave the first one unchanged.' );
mcp_assert( 3 === $repaired['embed']['perPage'] && 'list' === $repaired['embed']['layout'], 'View repair must preserve block display settings.' );
mcp_denied( 'embed-database', $repair, 409 );
$replaced_embed = wp_mem_mcp_request(
	'PATCH',
	'/documents/' . $del_page . '/embed',
	array(
		'databaseId'     => $embed_db['id'],
		'previousViewId' => $ephemeral_view['id'],
		'occurrence'     => 0,
		'viewId'         => $done_view['id'],
	)
);
mcp_assert( ! is_wp_error( $replaced_embed ) && true === $replaced_embed['ok'] && $done_view['id'] === $replaced_embed['viewId'], 'Authorized editor should be able to replace unavailable embed view.' );
$reloaded_embeds = mcp_call( 'list-embedded-databases', array( 'pageId' => $del_page ) )['embeds'];
mcp_assert( true === $reloaded_embeds[0]['accessible'] && $done_view['id'] === $reloaded_embeds[0]['viewId'] && str_contains( get_post( $del_page )->post_content, 'Keep surrounding copy.' ), 'Replacement embed must persist and preserve surrounding text.' );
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

// #45 QA regression: explicit numeric null clears priority via REST and MCP while omission preserves it, and stale revisions return 409.
wp_set_current_user( 1 );
$cleared_num = mcp_call(
	'update-record',
	array(
		'databaseId' => $proj_db['id'],
		'recordId'   => $pr1['id'],
		'revision'   => (int) $row1_after['revision'],
		'fields'     => array( 'priority' => null ),
	)
)['record'];
mcp_assert( null === $cleared_num['fields']['priority'] && 'Review' === $cleared_num['fields']['status'], 'MCP explicit numeric null must clear priority while preserving omitted status.' );
$after_clear_query = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_table' ) );
$cleared_row = array_values( array_filter( $after_clear_query['records'], static fn( $r ) => $r['id'] === $pr1['id'] ) )[0];
mcp_assert( null === $cleared_row['fields']['priority'], 'Table query must read back null priority after clear.' );

// Restoring numeric 0 and clearing via REST PATCH behaves identically; stale revision is rejected with 409.
$rest_zero = wp_mem_mcp_request(
	'PATCH',
	'/databases/' . $proj_db['id'] . '/records/' . $pr1['id'],
	array( 'revision' => (int) $cleared_num['revision'], 'fields' => array( 'priority' => 0 ) )
);
mcp_assert( ! is_wp_error( $rest_zero ) && 0 === $rest_zero['record']['fields']['priority'], 'REST must preserve numeric zero.' );
$rest_stale = wp_mem_mcp_request(
	'PATCH',
	'/databases/' . $proj_db['id'] . '/records/' . $pr1['id'],
	array( 'revision' => (int) $cleared_num['revision'], 'fields' => array( 'priority' => 7 ) )
);
mcp_assert( is_wp_error( $rest_stale ) && 'wp_mem_revision_conflict' === $rest_stale->get_error_code() && 409 === (int) ( $rest_stale->get_error_data()['status'] ?? 0 ), 'REST must reject genuine stale revision with 409.' );
$rest_null = wp_mem_mcp_request(
	'PATCH',
	'/databases/' . $proj_db['id'] . '/records/' . $pr1['id'],
	array( 'revision' => (int) $rest_zero['record']['revision'], 'fields' => array( 'priority' => null ) )
);
mcp_assert( ! is_wp_error( $rest_null ) && null === $rest_null['record']['fields']['priority'], 'REST must persist explicit numeric null.' );
wp_set_current_user( 3 );
mcp_denied(
	'update-record',
	array(
		'databaseId' => $proj_db['id'],
		'recordId'   => $pr1['id'],
		'revision'   => (int) $rest_null['record']['revision'],
		'fields'     => array( 'priority' => 4 ),
	),
	403
);
wp_set_current_user( 1 );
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
$pr2 = $views_update_record( $proj_db['id'], $pr2['id'], array( 'revision' => (int) $pr2['revision'], 'fields' => array( 'status' => 'Done' ) ) );
$board_after = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_board' ) );
$after_lanes = array_column( $board_after['projection']['lanes'], null, 'key' );
mcp_assert( 0 === $after_lanes['In progress']['total'] && array( $pr2['id'] ) === $after_lanes['Done']['recordIds'], 'Board lanes did not reflect status move.' );

// Private record must not leak into subscriber's board lane totals.
wp_set_current_user( 3 );
$reader_board = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_board' ) );
$reader_lanes = array_column( $reader_board['projection']['lanes'], null, 'key' );
mcp_assert( 0 === $reader_lanes['Done']['total'] && 2 === $reader_board['pagination']['total'], 'Private record leaked into subscriber board lane total.' );
mcp_denied( 'query-view', array( 'databaseId' => $proj_db['id'], 'layout' => 'board', 'statusField' => 'notes' ), 422 );

// #47 QA regression: optional status clears cleanly to Unassigned in both directions; required status rejects clearing across REST & MCP.
wp_set_current_user( 1 );
$pr2_latest = mcp_call( 'get-record', array( 'databaseId' => $proj_db['id'], 'recordId' => $pr2['id'] ) )['record'];
$pr2_unassigned = mcp_call(
	'update-record',
	array(
		'databaseId' => $proj_db['id'],
		'recordId'   => $pr2['id'],
		'revision'   => (int) $pr2_latest['revision'],
		'fields'     => array( 'status' => '' ),
	)
)['record'];
mcp_assert( '' === $pr2_unassigned['fields']['status'], 'Clearing optional status to empty string failed.' );
$board_unassigned = mcp_call( 'query-view', array( 'databaseId' => $proj_db['id'], 'viewId' => 'view_board' ) );
$board_u_lanes = array_column( $board_unassigned['projection']['lanes'], null, 'key' );
mcp_assert( in_array( $pr2['id'], $board_u_lanes['']['recordIds'], true ), 'Cleared card must appear in Unassigned board lane.' );

// Move card back out of Unassigned to Done.
$pr2_reassigned = mcp_call(
	'update-record',
	array(
		'databaseId' => $proj_db['id'],
		'recordId'   => $pr2['id'],
		'revision'   => (int) $pr2_unassigned['revision'],
		'fields'     => array( 'status' => 'Done' ),
	)
)['record'];
mcp_assert( 'Done' === $pr2_reassigned['fields']['status'], 'Moving card from Unassigned back to Done failed.' );

// Required status field denies clearing via both MCP and REST while subscriber is denied with 403.
$req_board_db = $views_create_db(
	array(
		'title'  => 'Required Status Board',
		'fields' => array(
			array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'To do', 'Done' ), 'default' => 'To do', 'required' => true ),
		),
	)
);
$req_rec = $views_create_record( $req_board_db['id'], array( 'title' => 'Must Have Status', 'fields' => array( 'status' => 'To do' ) ) );
$req_denied_mcp = mcp_denied(
	'update-record',
	array(
		'databaseId' => $req_board_db['id'],
		'recordId'   => $req_rec['id'],
		'revision'   => (int) $req_rec['revision'],
		'fields'     => array( 'status' => '' ),
	),
	422
);
mcp_assert( ! empty( $req_denied_mcp['data']['errors']['status'] ), 'Required status clear via MCP must return status validation error.' );
$req_denied_rest = wp_mem_mcp_request(
	'PATCH',
	'/databases/' . $req_board_db['id'] . '/records/' . $req_rec['id'],
	array( 'revision' => (int) $req_rec['revision'], 'fields' => array( 'status' => '' ) )
);
mcp_assert( is_wp_error( $req_denied_rest ) && 422 === (int) ( $req_denied_rest->get_error_data()['status'] ?? 0 ), 'Required status clear via REST must return 422.' );
wp_set_current_user( 3 );
mcp_denied(
	'update-record',
	array(
		'databaseId' => $req_board_db['id'],
		'recordId'   => $req_rec['id'],
		'revision'   => (int) $req_rec['revision'],
		'fields'     => array( 'status' => 'Done' ),
	),
	403
);
wp_set_current_user( 1 );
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
$cal_undated = $views_update_record( $cal_db['id'], $cal_undated['id'], array( 'revision' => (int) $cal_undated['revision'], 'fields' => array( 'due_date' => '2026-12-20' ) ) );
$dec_scheduled = mcp_call( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2026-12' ) );
$sched_days = array_column( $dec_scheduled['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $cal_undated['id'] ) === ( $sched_days['2026-12-20'] ?? array() ) && 0 === $dec_scheduled['projection']['undated']['total'], 'Scheduling undated item did not update calendar.' );

$cal_undated = $views_update_record( $cal_db['id'], $cal_undated['id'], array( 'revision' => (int) $cal_undated['revision'], 'fields' => array( 'due_date' => '2027-01-15' ) ) );
$jan = mcp_call( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2027-01' ) );
$jan_days = array_column( $jan['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $cal_jan['id'] ) === ( $jan_days['2027-01-10'] ?? array() ) && array( $cal_undated['id'] ) === ( $jan_days['2027-01-15'] ?? array() ), 'Rescheduled item missing from January calendar.' );

mcp_denied( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'month' => '2026-13' ), 422 );
mcp_denied( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => 'view_calendar', 'dateField' => 'status' ), 422 );

// #48 QA regression: REST and MCP agree on calendar month queries, impossible dates, and allowed/deleted/private view IDs.
$cal_priv_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $cal_db['id'],
		'name'       => 'Admin Private Calendar',
		'layout'     => 'calendar',
		'visibility' => 'private',
		'dateField'  => 'due_date',
	)
)['view'];
$cal_rest_jan = wp_mem_mcp_request( 'GET', '/databases/' . $cal_db['id'], array( 'viewId' => $cal_priv_view['id'], 'month' => '2027-01' ) );
mcp_assert( ! is_wp_error( $cal_rest_jan ) && 2 === count( $cal_rest_jan['records'] ), 'Owner REST calendar query for 2027-01 failed.' );
$cal_rest_bad_month = wp_mem_mcp_request( 'GET', '/databases/' . $cal_db['id'], array( 'viewId' => 'view_calendar', 'month' => '2027-13' ) );
mcp_assert( is_wp_error( $cal_rest_bad_month ) && 422 === (int) ( $cal_rest_bad_month->get_error_data()['status'] ?? 0 ), 'REST must reject invalid calendar month 2027-13.' );
$cal_jan_rec = mcp_call( 'get-record', array( 'databaseId' => $cal_db['id'], 'recordId' => $cal_jan['id'] ) )['record'];
mcp_denied(
	'update-record',
	array(
		'databaseId' => $cal_db['id'],
		'recordId'   => $cal_jan['id'],
		'revision'   => (int) $cal_jan_rec['revision'],
		'fields'     => array( 'due_date' => '2026-06-31' ),
	),
	422
);
wp_set_current_user( 3 );
$cal_reader_priv_rest = wp_mem_mcp_request( 'GET', '/databases/' . $cal_db['id'], array( 'viewId' => $cal_priv_view['id'], 'month' => '2027-01' ) );
mcp_assert( is_wp_error( $cal_reader_priv_rest ) && 403 === (int) ( $cal_reader_priv_rest->get_error_data()['status'] ?? 0 ), 'Reader REST access to private calendar view must return 403.' );
mcp_denied( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => $cal_priv_view['id'], 'month' => '2027-01' ), 403 );
wp_set_current_user( 1 );
mcp_call( 'delete-view', array( 'databaseId' => $cal_db['id'], 'viewId' => $cal_priv_view['id'] ) );
$cal_deleted_rest = wp_mem_mcp_request( 'GET', '/databases/' . $cal_db['id'], array( 'viewId' => $cal_priv_view['id'], 'month' => '2027-01' ) );
mcp_assert( is_wp_error( $cal_deleted_rest ) && 404 === (int) ( $cal_deleted_rest->get_error_data()['status'] ?? 0 ), 'Deleted calendar view must return 404 via REST.' );
mcp_denied( 'query-view', array( 'databaseId' => $cal_db['id'], 'viewId' => $cal_priv_view['id'], 'month' => '2027-01' ), 404 );
mcp_feature( 48 );

// =============================================================================
// #49 — Save view layouts, sorting and grouping
// #52 — Choose the fields shown in each view
// =============================================================================

wp_set_current_user( 1 );
$views_db = $views_create_db( array( 'title' => 'Sprint Tasks' ) );
$v_r1 = $views_create_record( $views_db['id'], array( 'title' => 'Fix auth bug', 'fields' => array( 'status' => 'In progress', 'priority' => 1, 'owner' => 1, 'notes' => 'OAuth fix' ) ) );
$v_r2 = $views_create_record( $views_db['id'], array( 'title' => 'Ship dark mode', 'fields' => array( 'status' => 'In progress', 'priority' => 5, 'owner' => 2, 'notes' => 'Tokens' ) ) );
$v_r3 = $views_create_record( $views_db['id'], array( 'title' => 'Write docs', 'fields' => array( 'status' => 'To do', 'priority' => 2, 'owner' => 1, 'notes' => 'Guide' ) ) );
$v_r4 = $views_create_record( $views_db['id'], array( 'title' => 'Close billing', 'fields' => array( 'status' => 'Done', 'priority' => 4, 'owner' => null, 'notes' => 'Q4' ) ) );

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

// #49 regression: owner group labels use core display names, multi-sort preserves secondary rules, and non-owners cannot privatize shared views.
$multi_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $views_db['id'],
		'name'       => 'Owner Multi-sort',
		'layout'     => 'table',
		'visibility' => 'shared',
		'groupBy'    => 'owner',
		'sort'       => array(
			array( 'field' => 'status', 'direction' => 'asc' ),
			array( 'field' => 'priority', 'direction' => 'desc' ),
		),
	)
)['view'];
$multi_q = mcp_call( 'query-view', array( 'databaseId' => $views_db['id'], 'viewId' => $multi_view['id'] ) );
$owner_groups = array_column( $multi_q['projection']['groups'], 'label', 'key' );
$admin_name   = get_userdata( 1 )->display_name;
$editor_name  = get_userdata( 2 )->display_name;
mcp_assert( ( $owner_groups['1'] ?? '' ) === $admin_name, 'Owner group label must use core display name for admin.' );
mcp_assert( ( $owner_groups['2'] ?? '' ) === $editor_name, 'Owner group label must use core display name for editor.' );
mcp_assert( 'Unassigned' === ( $owner_groups[''] ?? '' ), 'Missing owner must group under Unassigned.' );
mcp_assert(
	array( $v_r4['id'], $v_r2['id'], $v_r1['id'], $v_r3['id'] ) === array_column( $multi_q['records'], 'id' ),
	'Multi-sort status asc + priority desc order mismatch.'
);

// Flip primary sort direction while preserving secondary priority rule.
$multi_flipped = mcp_call(
	'update-view',
	array(
		'databaseId' => $views_db['id'],
		'viewId'     => $multi_view['id'],
		'sort'       => array(
			array( 'field' => 'status', 'direction' => 'desc' ),
			array( 'field' => 'priority', 'direction' => 'desc' ),
		),
	)
)['view'];
mcp_assert( 2 === count( $multi_flipped['sort'] ) && 'priority' === $multi_flipped['sort'][1]['field'], 'Secondary sort rule was dropped.' );
$multi_q2 = mcp_call( 'query-view', array( 'databaseId' => $views_db['id'], 'viewId' => $multi_view['id'] ) );
mcp_assert(
	array( $v_r3['id'], $v_r2['id'], $v_r1['id'], $v_r4['id'] ) === array_column( $multi_q2['records'], 'id' ),
	'Multi-sort status desc + priority desc order mismatch.'
);

// Non-owner editor cannot switch admin's shared view to private.
wp_set_current_user( 2 );
mcp_denied( 'update-view', array( 'databaseId' => $views_db['id'], 'viewId' => $multi_view['id'], 'visibility' => 'private' ), 403 );
wp_set_current_user( 1 );
mcp_call( 'delete-view', array( 'databaseId' => $views_db['id'], 'viewId' => $multi_view['id'] ) );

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

$status_not_in = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'status', 'op' => 'not_in', 'value' => array( 'Review', 'Done' ) ) ) ) );
mcp_assert( 3 === count( $status_not_in['records'] ), 'Status "not_in" filter failed.' );
mcp_assert( in_array( 'not_in', $meta_views['operatorsByType']['status'], true ), 'operatorsByType.status missing not_in.' );

$bool_true = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'approved', 'op' => 'eq', 'value' => true ) ) ) );
mcp_assert( 2 === count( $bool_true['records'] ), 'Boolean eq true filter failed.' );

// #50 regression: saved false boolean filter normalizes to real boolean false and matches exact IDs across reopen/query.
$bool_false_view = mcp_call(
	'create-view',
	array(
		'databaseId' => $filter_db['id'],
		'name'       => 'Unapproved Items',
		'filters'    => array(
			array( 'field' => 'approved', 'op' => 'eq', 'value' => false ),
			array( 'field' => 'status', 'op' => 'in', 'value' => array( 'To do', 'Done' ) ),
		),
	)
)['view'];
mcp_assert( false === $bool_false_view['filters'][0]['value'], 'Saved false boolean filter must persist as strict boolean false.' );
$listed_bool = array_column( mcp_call( 'list-views', array( 'databaseId' => $filter_db['id'] ) )['views'], null, 'id' );
mcp_assert( false === $listed_bool[ $bool_false_view['id'] ]['filters'][0]['value'], 'Reopened false boolean filter must stay boolean false.' );
$bool_false_q = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'viewId' => $bool_false_view['id'] ) );
$bool_false_ids = array_column( $bool_false_q['records'], 'id' );
sort( $bool_false_ids );
$expected_false_ids = array( $f1['id'], $f4['id'], $f5['id'] );
sort( $expected_false_ids );
mcp_assert( $expected_false_ids === $bool_false_ids, 'Saved false boolean + multi-status view returned wrong IDs.' );

// #50 regression: relation filter respects accessible vs denied private target records.
$rel_target_db = $views_create_db( array( 'title' => 'Filter Targets' ) );
$rel_pub       = $views_create_record( $rel_target_db['id'], array( 'title' => 'Public Target', 'visibility' => 'workspace' ) );
$rel_priv      = $views_create_record( $rel_target_db['id'], array( 'title' => 'Private Target', 'visibility' => 'private' ) );
$rel_src_db    = $views_create_db(
	array(
		'title'  => 'Relation Filtered Tasks',
		'fields' => array(
			array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'To do', 'Done' ), 'default' => 'To do' ),
			array( 'id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => $rel_target_db['id'] ),
		),
	)
);
$rs1 = $views_create_record( $rel_src_db['id'], array( 'title' => 'Task Pub', 'fields' => array( 'project' => array( $rel_pub['id'] ) ) ) );
$rs2 = $views_create_record( $rel_src_db['id'], array( 'title' => 'Task Priv', 'fields' => array( 'project' => array( $rel_priv['id'] ) ) ) );
$rel_admin_pub  = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'filters' => array( array( 'field' => 'project', 'op' => 'contains', 'value' => (string) $rel_pub['id'] ) ) ) );
$rel_admin_priv = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'filters' => array( array( 'field' => 'project', 'op' => 'contains', 'value' => (string) $rel_priv['id'] ) ) ) );
mcp_assert( array( $rs1['id'] ) === array_column( $rel_admin_pub['records'], 'id' ), 'Admin relation filter on public target failed.' );
mcp_assert( array( $rs2['id'] ) === array_column( $rel_admin_priv['records'], 'id' ), 'Admin relation filter on private target failed.' );
wp_set_current_user( 3 );
$rel_reader_pub  = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'filters' => array( array( 'field' => 'project', 'op' => 'contains', 'value' => (string) $rel_pub['id'] ) ) ) );
$rel_reader_priv = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'filters' => array( array( 'field' => 'project', 'op' => 'contains', 'value' => (string) $rel_priv['id'] ) ) ) );
$rel_reader_not  = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'filters' => array( array( 'field' => 'project', 'op' => 'not_contains', 'value' => (string) $rel_priv['id'] ) ) ) );
mcp_assert( array( $rs1['id'] ) === array_column( $rel_reader_pub['records'], 'id' ), 'Reader relation filter on public target failed.' );
mcp_assert( empty( $rel_reader_priv['records'] ) && 0 === $rel_reader_priv['pagination']['total'], 'Denied relation target leaked matches to reader.' );
mcp_assert( 2 === $rel_reader_not['pagination']['total'], 'Denied relation target leaked via not_contains.' );
wp_set_current_user( 1 );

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
// #565 regression: replaceFilters=false preserves saved view filters in both MCP query-view and REST GET.
$kept_mcp = mcp_call(
	'query-view',
	array(
		'databaseId'     => $filter_db['id'],
		'viewId'         => $done_only_v['id'],
		'replaceFilters' => false,
		'filters'        => array( array( 'field' => 'priority', 'op' => 'gte', 'value' => 5 ) ),
	)
);
mcp_assert( array( $f4['id'] ) === array_column( $kept_mcp['records'], 'id' ), '#565 MCP query-view replaceFilters=false must preserve saved view filters.' );
$rest_keep_req = new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $filter_db['id'] );
$rest_keep_req->set_query_params(
	array(
		'viewId'         => $done_only_v['id'],
		'replaceFilters' => 'false',
		'filters'        => wp_json_encode( array( array( 'field' => 'priority', 'op' => 'gte', 'value' => 5 ) ) ),
	)
);
$rest_keep_res = rest_do_request( $rest_keep_req );
mcp_assert( 200 === $rest_keep_res->get_status() && array( $f4['id'] ) === array_column( $rest_keep_res->get_data()['records'], 'id' ), '#565 REST GET replaceFilters=false must preserve saved view filters.' );

// #570 regression: empty text filter operands agree across ready index and rebuilding fallback in MCP query-view.
$notes_contains_empty_idx = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'notes', 'op' => 'contains', 'value' => '' ) ) ) );
$notes_eq_empty_idx       = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'notes', 'op' => 'eq', 'value' => '' ) ) ) );
wp_mem_index_rebuild( $filter_db['id'] );
$notes_contains_empty_fb = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'notes', 'op' => 'contains', 'value' => '' ) ) ) );
$notes_eq_empty_fb       = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'filters' => array( array( 'field' => 'notes', 'op' => 'eq', 'value' => '' ) ) ) );
wp_mem_index_batch( $filter_db['id'] );
mcp_assert( 5 === $notes_contains_empty_idx['pagination']['total'] && array_column( $notes_contains_empty_idx['records'], 'id' ) === array_column( $notes_contains_empty_fb['records'], 'id' ), '#570 notes contains "" must match all records on both index and fallback.' );
mcp_assert( 5 === $notes_eq_empty_idx['pagination']['total'] && array_column( $notes_eq_empty_idx['records'], 'id' ) === array_column( $notes_eq_empty_fb['records'], 'id' ), '#570 notes eq "" must match empty records on both index and fallback.' );

// #577 regression: relation sort via MCP query-view agrees across ready index and fallback, and hides private targets from reader.
$rs_empty = $views_create_record( $rel_src_db['id'], array( 'title' => 'Task Empty Rel', 'fields' => array( 'project' => array() ) ) );
$rel_asc_idx  = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'sort' => array( array( 'field' => 'project', 'direction' => 'asc' ) ) ) );
$rel_desc_idx = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'sort' => array( array( 'field' => 'project', 'direction' => 'desc' ) ) ) );
wp_mem_index_rebuild( $rel_src_db['id'] );
$rel_asc_fb  = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'sort' => array( array( 'field' => 'project', 'direction' => 'asc' ) ) ) );
$rel_desc_fb = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'sort' => array( array( 'field' => 'project', 'direction' => 'desc' ) ) ) );
wp_mem_index_batch( $rel_src_db['id'] );
mcp_assert( array_column( $rel_asc_idx['records'], 'id' ) === array_column( $rel_asc_fb['records'], 'id' ), '#577 relation asc sort must match between index and fallback.' );
mcp_assert( array_column( $rel_desc_idx['records'], 'id' ) === array_column( $rel_desc_fb['records'], 'id' ), '#577 relation desc sort must match between index and fallback.' );
mcp_assert( array_column( $rel_asc_idx['records'], 'id' ) !== array_column( $rel_desc_idx['records'], 'id' ), '#577 relation sort must not be a no-op when indexed.' );
wp_set_current_user( 3 );
$rel_reader_sort = mcp_call( 'query-view', array( 'databaseId' => $rel_src_db['id'], 'sort' => array( array( 'field' => 'project', 'direction' => 'desc' ) ) ) );
mcp_assert( $rs1['id'] === $rel_reader_sort['records'][0]['id'] && array( $rs2['id'], $rs_empty['id'] ) === array_slice( array_column( $rel_reader_sort['records'], 'id' ), 1 ), '#577 reader relation sort must treat inaccessible private target as empty.' );
wp_set_current_user( 1 );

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

// #51 regression: update-preset renames/modifies shared preset without touching views, enforces ownership, and isolates private presets.
$updated_urgent = mcp_call(
	'update-preset',
	array(
		'databaseId' => $filter_db['id'],
		'presetId'   => $urgent_preset['id'],
		'name'       => 'Urgent Review Only',
		'filters'    => array(
			array( 'field' => 'tags', 'op' => 'contains', 'value' => 'Urgent' ),
			array( 'field' => 'status', 'op' => 'in', 'value' => array( 'Review' ) ),
		),
	)
)['preset'];
mcp_assert( 'Urgent Review Only' === $updated_urgent['name'], 'update-preset did not rename preset.' );
$updated_urgent_q = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ) );
mcp_assert( array( $f3['id'] ) === array_column( $updated_urgent_q['records'], 'id' ), 'Updated preset returned wrong records.' );
mcp_denied( 'update-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ), 422 );
mcp_denied( 'update-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'], 'filters' => array( array( 'field' => 'stale_column', 'op' => 'eq', 'value' => 'x' ) ) ), 422 );

// Non-owner editor cannot turn admin's shared preset private.
wp_set_current_user( 2 );
mcp_denied( 'update-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'], 'visibility' => 'private' ), 403 );

// Subscriber can create, query, update and delete own private preset, cannot share it or touch shared presets.
wp_set_current_user( 3 );
mcp_denied( 'update-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'], 'name' => 'Blocked Rename' ), 403 );
$sub_preset = mcp_call(
	'create-preset',
	array(
		'databaseId' => $filter_db['id'],
		'name'       => 'Reader Private Filter',
		'visibility' => 'private',
		'filters'    => array( array( 'field' => 'status', 'op' => 'in', 'value' => array( 'To do' ) ) ),
	)
)['preset'];
mcp_assert( 'private' === $sub_preset['visibility'] && 3 === $sub_preset['ownerId'], 'Private preset ownership mismatch.' );
$sub_preset_q = mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => $sub_preset['id'] ) );
mcp_assert( 2 === $sub_preset_q['pagination']['total'], 'Reader private preset returned wrong matches.' );
mcp_denied( 'update-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $sub_preset['id'], 'visibility' => 'shared' ), 403 );
$sub_preset_upd = mcp_call(
	'update-preset',
	array(
		'databaseId' => $filter_db['id'],
		'presetId'   => $sub_preset['id'],
		'name'       => 'Reader Private Updated',
	)
)['preset'];
mcp_assert( 'Reader Private Updated' === $sub_preset_upd['name'], 'Subscriber could not update own private preset.' );

// Admin cannot see, query, modify, or delete subscriber's private preset; deleting admin's shared preset preserves subscriber's private preset.
wp_set_current_user( 1 );
$admin_presets_check = mcp_call( 'list-presets', array( 'databaseId' => $filter_db['id'] ) );
mcp_assert( ! in_array( $sub_preset['id'], array_column( $admin_presets_check['presets'], 'id' ), true ), 'Private preset leaked to admin list-presets.' );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => $sub_preset['id'] ), 403 );
mcp_denied( 'update-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $sub_preset['id'], 'name' => 'Hijack' ), 403 );
mcp_denied( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $sub_preset['id'] ), 403 );

$deleted_preset = mcp_call( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ) );
mcp_assert( true === $deleted_preset['deleted'] && $urgent_preset['id'] === $deleted_preset['deletedPresetId'], 'delete-preset did not confirm deletion.' );
mcp_denied( 'query-view', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ), 404 );
mcp_denied( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $urgent_preset['id'] ), 404 );
// #569 regression: REST GET and MCP export-database also reject unknown presetId with 404 (and invalid ID with 422).
$rest_missing_preset = new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $filter_db['id'] );
$rest_missing_preset->set_query_params( array( 'presetId' => 'preset_does_not_exist' ) );
mcp_assert( 404 === rest_do_request( $rest_missing_preset )->get_status(), '#569 REST GET must return 404 for unknown presetId.' );
$rest_bad_preset = new WP_REST_Request( 'GET', '/wp-mem/v1/databases/' . $filter_db['id'] );
$rest_bad_preset->set_query_params( array( 'presetId' => '../bad' ) );
mcp_assert( 422 === rest_do_request( $rest_bad_preset )->get_status(), '#569 REST GET must return 422 for malformed presetId.' );
mcp_denied( 'export-database', array( 'databaseId' => $filter_db['id'], 'presetId' => 'preset_does_not_exist' ), 404 );
mcp_assert( 5 === count( mcp_call( 'query-view', array( 'databaseId' => $filter_db['id'] ) )['records'] ), 'Deleting preset must not change records.' );

// Subscriber's private preset is still intact and deletable by subscriber.
wp_set_current_user( 3 );
$sub_presets_after = mcp_call( 'list-presets', array( 'databaseId' => $filter_db['id'] ) );
mcp_assert( in_array( $sub_preset['id'], array_column( $sub_presets_after['presets'], 'id' ), true ), 'Deleting shared preset dropped another user’s private preset.' );
$sub_del = mcp_call( 'delete-preset', array( 'databaseId' => $filter_db['id'], 'presetId' => $sub_preset['id'] ) );
mcp_assert( true === $sub_del['deleted'], 'Subscriber could not delete own private preset.' );
wp_set_current_user( 1 );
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

// #53 regression: database search matches visible relation target titles and person display names, tracks renames, and never leaks private targets into totals.
$search_proj_db = $views_create_db( array( 'title' => 'Harbor Projects' ) );
$proj_sailing   = $views_create_record( $search_proj_db['id'], array( 'title' => 'Sailing', 'visibility' => 'workspace' ) );
$proj_vault     = $views_create_record( $search_proj_db['id'], array( 'title' => 'VaultMarina', 'visibility' => 'private' ) );
$search_work_db = $views_create_db(
	array(
		'title'  => 'Marina Tasks',
		'fields' => array(
			array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'To do', 'Done' ), 'default' => 'To do' ),
			array( 'id' => 'owner', 'name' => 'Owner', 'type' => 'person', 'options' => array(), 'default' => null ),
			array( 'id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => $search_proj_db['id'] ),
		),
	)
);
$named_uid = wp_insert_user(
	array(
		'user_login'   => 'nadia_vesper',
		'user_pass'    => wp_generate_password(),
		'display_name' => 'Nadia Vesper',
		'role'         => 'editor',
	)
);
mcp_assert( is_int( $named_uid ) && $named_uid > 0, 'Could not create fixture user.' );
$st_aster = $views_create_record( $search_work_db['id'], array( 'title' => 'Aster', 'fields' => array( 'owner' => $named_uid, 'project' => array( $proj_sailing['id'] ) ) ) );
$st_bay   = $views_create_record( $search_work_db['id'], array( 'title' => 'Bay', 'fields' => array( 'owner' => 1, 'project' => array( $proj_sailing['id'], $proj_vault['id'] ) ) ) );
$st_pier  = $views_create_record( $search_work_db['id'], array( 'title' => 'Pier', 'fields' => array( 'owner' => null, 'project' => array() ) ) );

$s_rel = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'Sailing' ) );
$s_rel_ids = array_column( $s_rel['records'], 'id' );
sort( $s_rel_ids );
$expected_sailing = array( $st_aster['id'], $st_bay['id'] );
sort( $expected_sailing );
mcp_assert( $expected_sailing === $s_rel_ids && 2 === $s_rel['pagination']['total'], 'Relation label search failed.' );

$s_person = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'Nadia Vesper' ) );
mcp_assert( array( $st_aster['id'] ) === array_column( $s_person['records'], 'id' ) && 1 === $s_person['pagination']['total'], 'Person display name search failed.' );

// Install and populate the derived index, then verify indexed and metadata fallback agree on visible label searches.
wp_mem_index_install();
for ( $batch = 0; $batch < 5 && ! wp_mem_index_ready( $search_work_db['id'] ); ++$batch ) {
	wp_mem_index_batch();
}
mcp_assert( wp_mem_index_ready( $search_work_db['id'] ), 'Index table did not become ready for relation/person search check.' );
$search_schema = wp_mem_databases_get_schema( $search_work_db['id'] );
$search_window = array( 'field' => '', 'layout' => 'table' );
$idx_rel = wp_mem_index_matches( $search_work_db['id'], $search_schema, array(), array(), 'Sailing', $search_window );
$fb_rel  = wp_mem_record_meta_matches( $search_work_db['id'], $search_schema, array(), array(), 'Sailing', $search_window );
mcp_assert( $idx_rel === $fb_rel && 2 === count( $idx_rel ), 'Indexed and fallback relation search disagreed.' );
$idx_person = wp_mem_index_matches( $search_work_db['id'], $search_schema, array(), array(), 'Nadia Vesper', $search_window );
$fb_person  = wp_mem_record_meta_matches( $search_work_db['id'], $search_schema, array(), array(), 'Nadia Vesper', $search_window );
mcp_assert( $idx_person === $fb_person && array( $st_aster['id'] ) === array_keys( $idx_person ), 'Indexed and fallback person search disagreed.' );

// Renaming the related project updates search immediately.
$proj_sailing = $views_update_record( $search_proj_db['id'], $proj_sailing['id'], array( 'revision' => (int) $proj_sailing['revision'], 'title' => 'HarborWay' ) );
$s_old = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'Sailing' ) );
$s_new = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'HarborWay' ) );
mcp_assert( empty( $s_old['records'] ) && 0 === $s_old['pagination']['total'], 'Old related record name still matched after rename.' );
mcp_assert( 2 === $s_new['pagination']['total'], 'Renamed related record title did not match.' );

// Private related target matches for admin but never matches or inflates totals for subscriber.
$s_vault_admin = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'VaultMarina' ) );
mcp_assert( array( $st_bay['id'] ) === array_column( $s_vault_admin['records'], 'id' ) && 1 === $s_vault_admin['pagination']['total'], 'Admin should match accessible private relation target.' );
wp_set_current_user( 3 );
$s_vault_reader = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'VaultMarina' ) );
mcp_assert( empty( $s_vault_reader['records'] ) && 0 === $s_vault_reader['pagination']['total'], 'Private relation title leaked into subscriber search or totals.' );
$s_harbor_reader = mcp_call( 'query-view', array( 'databaseId' => $search_work_db['id'], 'search' => 'HarborWay' ) );
mcp_assert( 2 === $s_harbor_reader['pagination']['total'], 'Subscriber could not search visible relation title.' );
wp_set_current_user( 1 );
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

// #576 Concurrent view and preset writes serialize via collection locks, invalidate stale caches, and return 409 on contention.
wp_set_current_user( 1 );
$conc_db_id     = (int) $dual_db['id'];
$conc_fast_try  = static fn() => 2;
$conc_zero_wait = static fn() => 0;
add_filter( 'wp_mem_databases_lock_max_attempts', $conc_fast_try );
add_filter( 'wp_mem_databases_lock_retry_delay_us', $conc_zero_wait );

$conc_base_preset = mcp_call(
	'create-preset',
	array(
		'databaseId' => $conc_db_id,
		'name'       => 'Concurrency Base Preset',
		'visibility' => 'shared',
		'filters'    => array( array( 'field' => 'stage', 'op' => 'eq', 'value' => 'Build' ) ),
	)
)['preset'];

$conc_view_lock    = wp_mem_databases_collection_lock_name( $conc_db_id, 'views' );
$conc_preset_lock  = wp_mem_databases_collection_lock_name( $conc_db_id, 'presets' );
$conc_view_claim   = wp_mem_lock_acquire( $conc_view_lock, array( 'ttl' => 60 ) );
$conc_preset_claim = wp_mem_lock_acquire( $conc_preset_lock, array( 'ttl' => 60 ) );
mcp_assert( is_array( $conc_view_claim ) && is_array( $conc_preset_claim ), '#576 expected clean acquisition of views and presets locks.' );
try {
	// Even with a stale notoptions cache entry, competing writers must receive 409 and never replace the holder.
	wp_cache_set( 'notoptions', array( $conc_view_lock => true, $conc_preset_lock => true ), 'options' );
	$v_create_busy = mcp_denied( 'create-view', array( 'databaseId' => $conc_db_id, 'name' => 'Blocked View' ), 409 );
	mcp_assert( 'wp_mem_view_busy' === ( $v_create_busy['code'] ?? '' ), '#576 create-view should return wp_mem_view_busy while locked.' );
	$v_update_busy = mcp_denied( 'update-view', array( 'databaseId' => $conc_db_id, 'viewId' => 'view_table', 'name' => 'Blocked Rename' ), 409 );
	mcp_assert( 'wp_mem_view_busy' === ( $v_update_busy['code'] ?? '' ), '#576 update-view should return wp_mem_view_busy while locked.' );
	$v_delete_busy = mcp_denied( 'delete-view', array( 'databaseId' => $conc_db_id, 'viewId' => 'view_board' ), 409 );
	mcp_assert( 'wp_mem_view_busy' === ( $v_delete_busy['code'] ?? '' ), '#576 delete-view should return wp_mem_view_busy while locked.' );

	$p_create_busy = mcp_denied(
		'create-preset',
		array(
			'databaseId' => $conc_db_id,
			'name'       => 'Blocked Preset',
			'filters'    => array( array( 'field' => 'stage', 'op' => 'eq', 'value' => 'Build' ) ),
		),
		409
	);
	mcp_assert( 'wp_mem_preset_busy' === ( $p_create_busy['code'] ?? '' ), '#576 create-preset should return wp_mem_preset_busy while locked.' );
	$p_update_busy = mcp_denied( 'update-preset', array( 'databaseId' => $conc_db_id, 'presetId' => $conc_base_preset['id'], 'name' => 'Blocked Preset Rename' ), 409 );
	mcp_assert( 'wp_mem_preset_busy' === ( $p_update_busy['code'] ?? '' ), '#576 update-preset should return wp_mem_preset_busy while locked.' );
	$p_delete_busy = mcp_denied( 'delete-preset', array( 'databaseId' => $conc_db_id, 'presetId' => $conc_base_preset['id'] ), 409 );
	mcp_assert( 'wp_mem_preset_busy' === ( $p_delete_busy['code'] ?? '' ), '#576 delete-preset should return wp_mem_preset_busy while locked.' );

	// Unauthorized subscriber receives 403 before lock contention, while allowed private create hits 409.
	wp_set_current_user( 3 );
	mcp_denied( 'create-view', array( 'databaseId' => $conc_db_id, 'name' => 'Reader Shared View', 'visibility' => 'shared' ), 403 );
	mcp_denied( 'update-view', array( 'databaseId' => $conc_db_id, 'viewId' => 'view_table', 'name' => 'Reader Hack' ), 403 );
	mcp_denied( 'delete-view', array( 'databaseId' => $conc_db_id, 'viewId' => 'view_board' ), 403 );
	$r_priv_busy = mcp_denied( 'create-view', array( 'databaseId' => $conc_db_id, 'name' => 'Reader Private View', 'visibility' => 'private' ), 409 );
	mcp_assert( 'wp_mem_view_busy' === ( $r_priv_busy['code'] ?? '' ), '#576 reader private view should serialize on the views lock.' );
	mcp_denied(
		'create-preset',
		array(
			'databaseId' => $conc_db_id,
			'name'       => 'Reader Shared Preset',
			'visibility' => 'shared',
			'filters'    => array( array( 'field' => 'stage', 'op' => 'eq', 'value' => 'Build' ) ),
		),
		403
	);
	mcp_denied( 'update-preset', array( 'databaseId' => $conc_db_id, 'presetId' => $conc_base_preset['id'], 'name' => 'Reader Hack' ), 403 );
	mcp_denied( 'delete-preset', array( 'databaseId' => $conc_db_id, 'presetId' => $conc_base_preset['id'] ), 403 );
	mcp_assert( wp_mem_lock_owns( $conc_view_claim ) && wp_mem_lock_owns( $conc_preset_claim ), '#576 competing calls must not disturb active lock ownership.' );
} finally {
	wp_set_current_user( 1 );
	wp_mem_lock_release( $conc_view_claim );
	wp_mem_lock_release( $conc_preset_claim );
}

// Simulate stale post_meta cache + competing SQLite commit released on retry 1 for both views and presets.
global $wpdb;
$conc_cached_views = get_post_meta( $conc_db_id, '_wp_mem_db_views', true );
$conc_view_claim   = wp_mem_lock_acquire( $conc_view_lock, array( 'ttl' => 60 ) );
$conc_view_hook    = static function ( $db_id, $collection, $attempt ) use ( $conc_db_id, &$conc_view_claim, $conc_cached_views, $wpdb ) {
	if ( (int) $db_id === $conc_db_id && 'views' === $collection && 1 === (int) $attempt && is_array( $conc_view_claim ) ) {
		$next   = is_array( $conc_cached_views ) ? $conc_cached_views : array();
		$next[] = array(
			'id'            => 'view_conc_a',
			'name'          => 'Concurrent View A',
			'layout'        => 'table',
			'visibility'    => 'shared',
			'ownerId'       => 1,
			'groupBy'       => '',
			'statusField'   => '',
			'dateField'     => '',
			'sort'          => array(),
			'filters'       => array(),
			'visibleFields' => array( 'stage' ),
			'pageSize'      => 25,
		);
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $next ) ),
			array( 'post_id' => $conc_db_id, 'meta_key' => '_wp_mem_db_views' )
		);
		wp_mem_lock_release( $conc_view_claim );
		$conc_view_claim = false;
	}
};
add_action( 'wp_mem_databases_lock_retry', $conc_view_hook, 10, 3 );
try {
	$conc_view_b = mcp_call( 'create-view', array( 'databaseId' => $conc_db_id, 'name' => 'Concurrent View B', 'visibility' => 'shared' ) );
} finally {
	remove_action( 'wp_mem_databases_lock_retry', $conc_view_hook, 10 );
	if ( is_array( $conc_view_claim ) ) {
		wp_mem_lock_release( $conc_view_claim );
	}
}
$conc_listed_views = array_column( mcp_call( 'list-views', array( 'databaseId' => $conc_db_id ) )['views'], 'name' );
mcp_assert(
	in_array( 'Concurrent View A', $conc_listed_views, true ) && in_array( 'Concurrent View B', $conc_listed_views, true ),
	'#576 serialized view creation must preserve both Concurrent View A and Concurrent View B.'
);

$conc_cached_presets = get_post_meta( $conc_db_id, '_wp_mem_db_presets', true );
$conc_preset_claim   = wp_mem_lock_acquire( $conc_preset_lock, array( 'ttl' => 60 ) );
$conc_preset_hook    = static function ( $db_id, $collection, $attempt ) use ( $conc_db_id, &$conc_preset_claim, $conc_cached_presets, $wpdb ) {
	if ( (int) $db_id === $conc_db_id && 'presets' === $collection && 1 === (int) $attempt && is_array( $conc_preset_claim ) ) {
		$next   = is_array( $conc_cached_presets ) ? $conc_cached_presets : array();
		$next[] = array(
			'id'         => 'preset_conc_a',
			'name'       => 'Concurrent Preset A',
			'visibility' => 'shared',
			'ownerId'    => 1,
			'filters'    => array( array( 'field' => 'stage', 'op' => 'eq', 'value' => 'Build' ) ),
		);
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $next ) ),
			array( 'post_id' => $conc_db_id, 'meta_key' => '_wp_mem_db_presets' )
		);
		wp_mem_lock_release( $conc_preset_claim );
		$conc_preset_claim = false;
	}
};
add_action( 'wp_mem_databases_lock_retry', $conc_preset_hook, 10, 3 );
try {
	mcp_call(
		'create-preset',
		array(
			'databaseId' => $conc_db_id,
			'name'       => 'Concurrent Preset B',
			'visibility' => 'shared',
			'filters'    => array( array( 'field' => 'stage', 'op' => 'eq', 'value' => 'Build' ) ),
		)
	);
} finally {
	remove_action( 'wp_mem_databases_lock_retry', $conc_preset_hook, 10 );
	if ( is_array( $conc_preset_claim ) ) {
		wp_mem_lock_release( $conc_preset_claim );
	}
	remove_filter( 'wp_mem_databases_lock_max_attempts', $conc_fast_try );
	remove_filter( 'wp_mem_databases_lock_retry_delay_us', $conc_zero_wait );
}
$conc_listed_presets = array_column( mcp_call( 'list-presets', array( 'databaseId' => $conc_db_id ) )['presets'], 'name' );
mcp_assert(
	in_array( 'Concurrent Preset A', $conc_listed_presets, true ) && in_array( 'Concurrent Preset B', $conc_listed_presets, true ),
	'#576 serialized preset creation must preserve both Concurrent Preset A and Concurrent Preset B.'
);

// Unauthenticated caller denied across abilities.
wp_set_current_user( 0 );
mcp_denied( 'query-view', array( 'databaseId' => $dual_db['id'] ) );
mcp_denied( 'list-views', array( 'databaseId' => $dual_db['id'] ) );
mcp_denied( 'list-presets', array( 'databaseId' => $dual_db['id'] ) );
mcp_denied( 'list-embedded-databases', array( 'pageId' => $pos_page ) );
mcp_denied( 'embed-database', array( 'pageId' => $pos_page, 'databaseId' => $dual_db['id'] ) );
