<?php
/** #342 — Database and record visibility through real WordPress insertion and reads. */
defined( 'ABSPATH' ) || exit;

foreach ( array( 'create-database' => 'database', 'create-record' => 'record' ) as $slug => $key ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	$choice  = $ability->get_input_schema()['properties']['visibility'];
	mcp_assert( 'private' === $choice['default'] && array( 'private', 'workspace' ) === $choice['enum'], "$slug must describe both choices and its private default." );
	mcp_assert( isset( $ability->get_output_schema()['properties'][ $key ]['properties']['postStatus'] ), "$slug must describe the actual stored status." );
}

// Old clients wrote directly to the workspace REST endpoints without visibility.
$legacy = wp_mem_mcp_request( 'POST', '/databases', array( 'title' => 'Existing database' ) )['database'];
$old    = wp_mem_mcp_request( 'POST', '/databases/' . $legacy['id'] . '/records', array( 'title' => 'Existing record' ) )['record'];
mcp_assert( 'publish' === $legacy['postStatus'] && 'publish' === $old['postStatus'], 'Legacy REST clients keep workspace sharing.' );

$vault     = mcp_call( 'create-database', array( 'title' => 'Private vault' ) )['database'];
$team      = mcp_call( 'create-database', array( 'title' => 'Team board', 'visibility' => 'workspace' ) )['database'];
$vault_ref = array( 'databaseId' => $vault['id'] );
$team_ref  = array( 'databaseId' => $team['id'] );
$note      = mcp_call( 'create-record', $vault_ref + array( 'title' => 'Gate342 confidential', 'content' => 'Restricted note' ) )['record'];
$child     = mcp_call( 'create-record', $vault_ref + array( 'title' => 'Gate342 restricted child', 'visibility' => 'workspace' ) )['record'];
$mine      = mcp_call( 'create-record', $team_ref + array( 'title' => 'Gate342 personal', 'fields' => array( 'notes' => 'Secret field' ) ) )['record'];
$explicit  = mcp_call( 'create-record', $team_ref + array( 'title' => 'Gate342 explicit', 'visibility' => 'private' ) )['record'];
$shared    = mcp_call( 'create-record', $team_ref + array( 'title' => 'Gate342 shared', 'visibility' => 'workspace' ) )['record'];

foreach ( array( 'private' => array( $vault, $note, $mine, $explicit ), 'publish' => array( $team, $shared, $child ) ) as $status => $items ) {
	foreach ( $items as $item ) {
		mcp_assert( $status === $item['postStatus'] && $status === get_post_status( $item['id'] ), $item['title'] . ' returned or stored the wrong status.' );
		mcp_assert( ! is_post_type_viewable( get_post_type( $item['id'] ) ), 'Neither visibility may expose a public post type.' );
	}
}
$owner_read = mcp_call( 'get-record', $vault_ref + array( 'recordId' => $note['id'] ) );
mcp_assert( 'private' === $owner_read['database']['postStatus'] && 'Restricted note' === $owner_read['record']['content'], 'Owner lost access to the private record.' );
mcp_assert( 2 === mcp_call( 'export-database', $vault_ref )['rowCount'], 'Owner must be able to export both records in the vault.' );

// Neither a core status nor a malformed value can request broader access.
foreach ( array( 'publish', 'public', '', null, array( 'workspace' ) ) as $bad ) {
	$input = array( 'title' => 'Invalid', 'visibility' => $bad );
	mcp_denied( 'create-database', $input, 400 );
	mcp_denied( 'create-record', $team_ref + $input, 400 );
	foreach ( array( '/databases', '/databases/' . $team['id'] . '/records' ) as $path ) {
		$error = wp_mem_mcp_request( 'POST', $path, $input );
		mcp_assert( is_wp_error( $error ) && 400 === $error->get_error_data()['status'], "$path must validate visibility before insertion." );
	}
}

$task = mcp_call( 'quick-capture', $team_ref + array( 'kind' => 'task', 'title' => 'Gate342 task', 'dueDate' => '2027-01-03' ) );
$csv  = mcp_call( 'import-content', array(
	'filename' => 'private.csv',
	'content'  => "Name,Score\nGate342 imported,1\n",
	'status'   => 'private',
) );
$imported = $csv['database']['id'];
$row      = $csv['records'][0]['id'];
foreach ( array( $task['id'], $imported, $row ) as $id ) {
	mcp_assert( 'private' === get_post_status( $id ), 'Private quick capture and CSV import must stay private.' );
}
mcp_assert( 4 === mcp_call( 'query-view', $team_ref )['pagination']['total'], 'Owner should see every record in the shared database.' );

// A user allowed to create pages but unable to publish gets an editable draft in either mode.
$writer = wp_insert_user( array( 'user_login' => 'draft_creator', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
( new WP_User( $writer ) )->add_cap( 'edit_pages' );
wp_set_current_user( $writer );
mcp_assert( current_user_can( 'publish_posts' ) && ! current_user_can( 'publish_pages' ), 'The test writer must be able to publish posts only.' );
mcp_assert( ! wp_mem_entry_build_config()['canPublishPages'], 'The workspace must tell this writer that either choice would save a draft.' );
$drafts = array();
foreach ( array( array(), array( 'visibility' => 'workspace' ) ) as $choice ) {
	$db     = mcp_call( 'create-database', $choice + array( 'title' => 'Draft database' ) )['database'];
	$record = mcp_call( 'create-record', $choice + array( 'databaseId' => $db['id'], 'title' => 'Gate342 draft' ) )['record'];
	mcp_assert( 'draft' === $db['postStatus'] && 'draft' === $record['postStatus'], 'No publishing rights must always produce drafts.' );
	$drafts[ $db['id'] ] = array( $record['id'] );
}
mcp_denied( 'create-record', $team_ref + array( 'title' => 'Unauthorized' ), 403 );

wp_set_current_user( 3 );
$directory = array_column( mcp_call( 'list-databases' )['databases'], null, 'id' );
mcp_assert( isset( $directory[ $legacy['id'] ] ) && 'publish' === mcp_call( 'get-record', array( 'databaseId' => $legacy['id'], 'recordId' => $old['id'] ) )['record']['postStatus'], 'Pre-existing workspace records must remain readable.' );
foreach ( array_merge( array( $vault['id'], $imported ), array_keys( $drafts ) ) as $db_id ) {
	mcp_assert( ! isset( $directory[ $db_id ] ), 'A restricted database appeared in the Subscriber directory.' );
	foreach ( array( 'get-database', 'list-relation-options', 'list-views', 'query-view', 'export-database' ) as $slug ) {
		mcp_denied( $slug, array( 'databaseId' => $db_id ), 403 );
	}
}
foreach ( array(
	$vault['id'] => array( $note['id'], $child['id'] ),
	$team['id']  => array( $mine['id'], $explicit['id'], $task['id'] ),
	$imported    => array( $row ),
) + $drafts as $db_id => $hidden ) {
	foreach ( $hidden as $id ) {
		mcp_denied( 'get-record', array( 'databaseId' => $db_id, 'recordId' => $id ), 403 );
		mcp_denied( 'get-record-context', array( 'recordId' => $id ), 403 );
		mcp_denied( 'get-document', array( 'pageId' => $id ), 403 );
	}
}
mcp_assert( 1 === $directory[ $team['id'] ]['recordCount'], 'Directory counts must omit private records.' );
mcp_assert( 'publish' === mcp_call( 'get-record', $team_ref + array( 'recordId' => $shared['id'] ) )['record']['postStatus'], 'Deliberately shared record is missing.' );
foreach ( array( 'get-database' => 'records', 'list-relation-options' => 'options', 'query-view' => 'records' ) as $slug => $key ) {
	$result = mcp_call( $slug, $team_ref );
	mcp_assert( array( $shared['id'] ) === array_column( $result[ $key ], 'id' ), "$slug must return only the shared record." );
	mcp_assert( ! str_contains( wp_json_encode( $result ), 'Secret field' ), "$slug leaked a private field." );
}
$search = mcp_call( 'search-workspace', array( 'q' => 'Gate342', 'type' => 'record' ) );
mcp_assert( array( 'record:' . $shared['id'] ) === array_column( $search['results'], 'id' ), 'Search must expose only the shared record.' );
$export = mcp_call( 'export-database', $team_ref );
mcp_assert( 1 === $export['rowCount'] && str_contains( $export['content'], $shared['title'] ) && ! str_contains( $export['content'], 'Secret field' ), 'CSV export leaked restricted data.' );

// The CLI harness starts without the index. Rebuild it and repeat the same reads.
wp_set_current_user( 1 );
wp_mem_index_install();
mcp_assert( wp_mem_index_ready( $team['id'] ), 'Expected the database index to be ready.' );
wp_set_current_user( 3 );
$matches = wp_mem_index_matches( $team['id'], $team['fields'], array(), array(), '', array( 'field' => '' ) );
mcp_assert( array( $shared['id'] ) === array_keys( $matches ), 'Indexed query returned a private record.' );
mcp_assert( 1 === mcp_call( 'query-view', $team_ref )['pagination']['total'], 'Indexed view counts include private records.' );
mcp_assert( $export['content'] === mcp_call( 'export-database', $team_ref )['content'], 'Indexing changed the permission-filtered export.' );

wp_set_current_user( 0 );
foreach ( array( $vault_ref, $team_ref ) as $ref ) {
	mcp_denied( 'get-database', $ref, 401 );
}
foreach ( array( $note, $child, $mine, $shared ) as $item ) {
	mcp_denied( 'get-record', array( 'databaseId' => $item['dbId'], 'recordId' => $item['id'] ), 401 );
	mcp_assert( 403 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/wp_mem_record/' . $item['id'] ) )->get_status(), 'Anonymous core REST exposed a record.' );
}
mcp_feature( 4 );
mcp_feature( 40 );
mcp_feature( 42 );
