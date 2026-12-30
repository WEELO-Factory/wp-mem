<?php
/** Disposable WordPress Playground fixture. Run through records.json only. */
defined( 'ABSPATH' ) || exit;
global $wpdb;
$fixture = get_option( 'wp_mem_test_ids' );
if ( ! $fixture || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'A fresh fixture is required.' );
}
delete_option( 'wp_mem_test_ids' );
list( $legacy_db, $legacy_id, $ordinary ) = $fixture;

function check_record( $condition, $why ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $why );
	}
}

function record_request( $method, $path, array $data = array(), int $expected = 200 ) {
	$request = new WP_REST_Request( $method, $path );
	if ( 'GET' === $method ) {
		$request->set_query_params( $data );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
	}
	$response = rest_do_request( $request );
	check_record( $expected === $response->get_status(), "$method $path " . wp_json_encode( $response->get_data() ) );
	return $response->get_data();
}

wp_mem_index_install();
wp_mem_index_install();
wp_mem_index_batch();
wp_mem_index_batch();
check_record( wp_mem_index_ready( $legacy_db ), 'The index must exist and finish its initial build.' );
$table = $wpdb->prefix . 'wp_mem_values';
check_record( 203 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE db_id=$legacy_db AND field_key=''" ), 'Legacy records missing after migration.' );
check_record( 'page' === get_post_type( $ordinary ), 'Ordinary page changed type.' );
check_record( 'wp_mem_record' === get_post_type( $legacy_id ), 'Existing record did not migrate in place.' );
check_record( str_contains( get_post( $legacy_id )->post_content, '<p>Blocks</p>' ), 'Block content was lost.' );
check_record( 2.5 === get_post_meta( $legacy_id, '_wp_mem_fields', true )['priority'], 'Typed values were lost.' );
check_record( ! is_post_type_viewable( 'wp_mem_record' ), 'Records must stay out of public queries.' );

$base = '/wp-mem/v1/databases';
$schema = wp_mem_databases_default_schema();
$schema[] = array( 'id' => 'done', 'name' => 'Done', 'type' => 'boolean' );
$schema[] = array( 'id' => 'link', 'name' => 'Link', 'type' => 'relation', 'targetDb' => $legacy_db );
$db = record_request( 'POST', $base, array( 'title' => 'Tasks', 'fields' => $schema ), 201 )['database'];
$db_id = $db['id'];
$path = "$base/$db_id";
check_record( 1 === $db['schemaVersion'], 'New schema must start at version 1.' );
$ids = array();
foreach ( range( 1, 41 ) as $i ) {
	$fields = array(
		'status' => 26 === $i ? 'Review' : 'To do',
		'due_date' => 26 === $i ? '2026-12-16' : ( 41 === $i ? '2027-01-20' : '' ),
		'priority' => 1 === $i ? 0 : $i,
		'done' => 0 === $i % 2,
		'tags' => 26 === $i ? array( 'Docs', 'Design' ) : array(),
		'link' => 26 === $i ? array( $legacy_id ) : array(),
	);
	$result = record_request( 'POST', "$path/records", array( 'title' => "Card $i", 'fields' => $fields ), 201 );
	$ids[ $i ] = $result['record']['id'];
}
$record_id = $ids[26];
check_record( 'wp_mem_record' === get_post_type( $record_id ), 'New records must use the private post type.' );
check_record( 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE field_key='tags' AND record_id=$record_id" ), 'Tag rows were lost.' );
check_record( $legacy_id === (int) $wpdb->get_var( "SELECT num_value FROM $table WHERE field_key='link' AND record_id=$record_id" ), 'Relation target missing.' );

$board = array( 'viewId' => 'view_board', 'perPage' => 5, 'lanePages' => '{"To do":2}' );
$calendar = array( 'viewId' => 'view_calendar', 'month' => '2026-12', 'perPage' => 5 );
$columns = record_request( 'GET', $path, $board );
check_record( array_merge( array_slice( $ids, 5, 5 ), array( $record_id ) ) === array_column( $columns['records'], 'id' ), 'Lane pagination affected another status.' );
check_record( array( 40, 0, 1, 0 ) === array_column( $columns['pagination']['lanes'], 'total' ), 'Incorrect lane counts.' );
$month = record_request( 'GET', $path, $calendar );
check_record( in_array( $record_id, array_column( $month['records'], 'id' ), true ), 'December lost record 26.' );
check_record( ! in_array( $ids[41], array_column( $month['records'], 'id' ), true ), 'January record leaked into December.' );
check_record( 39 === $month['pagination']['lanes'][0]['total'] && 6 === count( $month['records'] ), 'Undated pagination is incorrect.' );
record_request( 'GET', $path, array_merge( $calendar, array( 'month' => '2026-13' ) ), 422 );

$sort = array( array( 'field' => 'priority', 'direction' => 'desc' ) );
$filters = array(
	array( 'field' => 'priority', 'op' => 'gt', 'value' => '32' ),
	array( 'field' => 'done', 'op' => 'eq', 'value' => 'false' ),
);
$window = array( 'field' => '', 'layout' => 'table' );
$matches = wp_mem_index_matches( $db_id, $db['fields'], $filters, $sort, '', $window );
check_record( is_array( $matches ) && array( $ids[41], $ids[39], $ids[37], $ids[35], $ids[33] ) === array_keys( $matches ), 'Numeric index or boolean filter failed.' );
foreach ( array(
	array( 'priority', 'eq', 0, 1 ),
	array( 'status', 'in', array( 'Review', 'Done' ), 1 ),
	array( 'tags', 'contains', 'Docs', 1 ),
	array( 'link', 'contains', $legacy_id, 1 ),
	array( 'due_date', 'on_or_after', '2026-12-16', 2 ),
	array( 'done', 'is_not_empty', '', 41 ),
) as list( $field, $op, $value, $expected ) ) {
	$rules = array( compact( 'field', 'op', 'value' ) );
	$indexed = wp_mem_index_matches( $db_id, $db['fields'], $rules, $sort, '', $window );
	$fallback = wp_mem_record_meta_matches( $db_id, $db['fields'], $rules, $sort, '', $window );
	check_record( $fallback === $indexed && $expected === count( $indexed ), "Inconsistent lookup for $field $op." );
}
$export = wp_mem_databases_execute_view_query( get_post( $db_id ), $calendar, true );
check_record( 41 === count( $export['records'] ), 'CSV export must span the full saved view.' );

$native_id = $ids[1];
record_request( 'POST', "/wp/v2/wp_mem_record/$native_id", array( 'title' => 'Changed in editor' ) );
record_request( 'PATCH', "$path/records/$native_id", array( 'title' => 'Stale form', 'revision' => 1 ), 409 );
check_record( 'Changed in editor' === get_post( $native_id )->post_title, 'Stale form overwrote Gutenberg.' );

$patch = array( 'revision' => 1, 'fields' => array( 'priority' => 0.125, 'status' => 'Done', 'link' => array() ) );
record_request( 'PATCH', "$path/records/$record_id", $patch );
record_request( 'PATCH', "$path/records/$record_id", $patch, 409 );
check_record( 0.125 === (float) $wpdb->get_var( "SELECT num_value FROM $table WHERE field_key='priority' AND record_id=$record_id" ), 'Edit missing from index.' );
check_record( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE field_key='link' AND record_id=$record_id" ), 'Old relation survived unlink.' );

$schema[] = array( 'id' => 'cost', 'name' => 'Cost', 'type' => 'number', 'default' => 10 );
$change = array( 'schemaVersion' => 1, 'fields' => $schema );
record_request( 'PATCH', $path, $change );
record_request( 'PATCH', $path, $change, 409 );
check_record( 2 === wp_mem_schema_version( $db_id ), 'Schema version did not advance.' );
check_record( 41 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE db_id=$db_id AND field_key='cost' AND num_value=10" ), 'Changed schema defaults were not reindexed.' );
wp_mem_index_rebuild();
check_record( ! wp_mem_index_ready( $db_id ) && 41 === record_request( 'GET', $path )['pagination']['total'], 'Incomplete index must not hide records.' );
wp_mem_index_batch();
check_record( ! wp_mem_index_ready( $db_id ) && get_option( 'wp_mem_index_cursor' ) > 0, 'Rebuild must record its progress and keep using metadata after the first 100 records.' );
wp_mem_index_batch();
wp_mem_index_batch();
check_record( wp_mem_index_ready( $db_id ), 'Rebuild did not resume.' );

$private_view = record_request( 'POST', "$path/views", array( 'name' => 'Personal', 'layout' => 'grid', 'visibility' => 'private' ), 201 )['view'];
wp_update_post( array( 'ID' => $record_id, 'post_status' => 'private' ) );
$reader = wp_insert_user( array( 'user_login' => 'test-reader', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $reader );

// Descending IDs put private records at positions 200 and 201, across the cache boundary.
$lookups = 0;
$batches = array();
$count_lookups = static function ( $sql ) use ( $table, &$lookups ) {
	if ( str_contains( $sql, "FROM $table " ) ) {
		++$lookups;
	}
	return $sql;
};
$track_batches = static function ( $check, $ids ) use ( &$batches ) {
	if ( count( $ids ) > 1 ) {
		$batches[] = count( $ids );
	}
	return $check;
};
add_filter( 'query', $count_lookups );
add_filter( 'update_post_metadata_cache', $track_batches, 10, 2 );
$page = record_request( 'GET', "$base/$legacy_db", array(
	'sort'    => array( array( 'field' => 'id', 'direction' => 'desc' ) ),
	'page'    => 40,
	'perPage' => 5,
) );
remove_filter( 'query', $count_lookups );
remove_filter( 'update_post_metadata_cache', $track_batches );
check_record( 201 === $page['pagination']['total'], 'Private records affected the cross-batch total.' );
check_record( array( 'Legacy 7', 'Legacy 6', 'Legacy 5', 'Legacy 4', 'Legacy 1' ) === array_column( $page['records'], 'title' ), 'Permission checks changed page size or sort order across batches.' );
check_record( array( 200, 3 ) === $batches, 'Expected two bounded metadata cache loads, got ' . wp_json_encode( $batches ) );
check_record( 1 === $lookups, "Expected one ordered index lookup for 203 candidates, got $lookups." );

record_request( 'GET', $path, array( 'viewId' => $private_view['id'] ), 403 );
$visible = record_request( 'GET', $path, $board );
check_record( 40 === $visible['pagination']['total'] && 0 === $visible['pagination']['lanes'][3]['total'], 'Private records leaked through lane totals.' );
$denied = record_request( 'PATCH', "$path/records/$record_id", $patch, 403 );
check_record( ! isset( $denied['data']['record'] ), 'A failed write exposed a private row.' );
record_request( 'GET', "/wp/v2/wp_mem_record/$record_id", array(), 403 );
wp_set_current_user( 1 );
record_request( 'PATCH', $path, array( 'defaultViewId' => $private_view['id'] ), 422 );
record_request( 'PATCH', "$path/views/view_table", array( 'visibility' => 'private' ) );
check_record( 'view_list' === get_post_meta( $db_id, '_wp_mem_db_default_view', true ), 'Private view retained as the shared default.' );
foreach ( array( 'view_gallery', 'view_board', 'view_calendar' ) as $view_id ) {
	record_request( 'DELETE', "$path/views/$view_id" );
}
record_request( 'DELETE', "$path/views/view_list", array(), 422 );
record_request( 'PATCH', "$path/views/view_list", array( 'visibility' => 'private' ), 422 );
wp_set_current_user( $reader );
check_record( 'view_list' === record_request( 'GET', $path )['database']['defaultViewId'], 'Reader lost the last shared view.' );
wp_set_current_user( 1 );
wp_update_post( array( 'ID' => $db_id, 'post_status' => 'private' ) );
wp_set_current_user( $reader );
check_record( ! wp_mem_permissions_can_read_document( get_post( $ids[1] ), 0, WP_Mem_Document_Read_Policy::LoginLockedPassword ), 'Direct read bypassed database permissions.' );
wp_set_current_user( 0 );
record_request( 'GET', '/wp/v2/wp_mem_record', array(), 403 );
record_request( 'GET', "/wp/v2/wp_mem_record/$legacy_id", array(), 403 );
wp_set_current_user( 1 );
wp_delete_post( $record_id, true );
check_record( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE record_id=$record_id" ), 'Permanent deletion left indexed values.' );

// #565, #569, #570, #577: REST replaceFilters=false, unknown presetId, empty filter operands, and relation sort parity.
$target_db = record_request( 'POST', $base, array( 'title' => 'Sort Targets' ), 201 )['database'];
$target_a  = record_request( 'POST', "$base/{$target_db['id']}/records", array( 'title' => 'Target A', 'visibility' => 'workspace' ), 201 )['record'];
$target_b  = record_request( 'POST', "$base/{$target_db['id']}/records", array( 'title' => 'Target B', 'visibility' => 'workspace' ), 201 )['record'];
$target_p  = record_request( 'POST', "$base/{$target_db['id']}/records", array( 'title' => 'Private Target', 'visibility' => 'private' ), 201 )['record'];

$parity_schema   = wp_mem_databases_default_schema();
$parity_schema[] = array( 'id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => $target_db['id'] );
$parity_db       = record_request( 'POST', $base, array( 'title' => 'Query Parity DB', 'fields' => $parity_schema ), 201 )['database'];
$parity_id       = $parity_db['id'];
$parity_path     = "$base/$parity_id";

$rec_a = record_request( 'POST', "$parity_path/records", array(
	'title'  => 'Record Empty Notes Zero Priority',
	'fields' => array( 'status' => 'Done', 'priority' => 0, 'notes' => '', 'due_date' => '', 'project' => array( $target_b['id'] ) ),
), 201 )['record'];
$rec_b = record_request( 'POST', "$parity_path/records", array(
	'title'  => 'Record Hello Notes',
	'fields' => array( 'status' => 'To do', 'priority' => 5, 'notes' => 'hello', 'due_date' => '2026-12-20', 'project' => array( $target_a['id'] ) ),
), 201 )['record'];
$rec_c = record_request( 'POST', "$parity_path/records", array(
	'title'  => 'Record Private Link',
	'fields' => array( 'status' => 'Done', 'priority' => null, 'notes' => 'world', 'due_date' => '', 'project' => array( $target_p['id'] ) ),
), 201 )['record'];
$rec_d = record_request( 'POST', "$parity_path/records", array(
	'title'  => 'Record No Link',
	'fields' => array( 'status' => '', 'priority' => 10, 'notes' => '', 'due_date' => '', 'project' => array() ),
), 201 )['record'];
$rec_priv = record_request( 'POST', "$parity_path/records", array(
	'title'      => 'Hidden Private Record',
	'visibility' => 'private',
	'fields'     => array( 'status' => 'Done', 'priority' => 0, 'notes' => '', 'due_date' => '' ),
), 201 )['record'];

// #565: replaceFilters=false and replaceFilters=0 preserve saved view filters; true/1 replace them; invalid fails 400.
$done_view = record_request( 'POST', "$parity_path/views", array(
	'name'    => 'Only Done',
	'filters' => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'Done' ) ),
), 201 )['view'];
$keep_false = record_request( 'GET', $parity_path, array(
	'viewId'         => $done_view['id'],
	'replaceFilters' => 'false',
	'filters'        => wp_json_encode( array( array( 'field' => 'notes', 'op' => 'contains', 'value' => 'world' ) ) ),
) );
check_record( array( $rec_c['id'] ) === array_column( $keep_false['records'], 'id' ), '#565 replaceFilters=false discarded saved view filters.' );
$keep_zero = record_request( 'GET', $parity_path, array(
	'viewId'         => $done_view['id'],
	'replaceFilters' => '0',
	'filters'        => wp_json_encode( array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'To do' ) ) ),
) );
check_record( empty( $keep_zero['records'] ), '#565 replaceFilters=0 discarded saved view filters.' );
$replace_true = record_request( 'GET', $parity_path, array(
	'viewId'         => $done_view['id'],
	'replaceFilters' => 'true',
	'filters'        => wp_json_encode( array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'To do' ) ) ),
) );
check_record( array( $rec_b['id'] ) === array_column( $replace_true['records'], 'id' ), '#565 replaceFilters=true did not replace saved view filters.' );
$replace_clear = record_request( 'GET', $parity_path, array(
	'viewId'         => $done_view['id'],
	'replaceFilters' => 'true',
) );
check_record( 5 === $replace_clear['pagination']['total'], '#565 replaceFilters=true without filters did not clear saved view filters.' );
record_request( 'GET', $parity_path, array( 'viewId' => $done_view['id'], 'replaceFilters' => 'notabool' ), 400 );

// #569: unknown presetId returns 404, invalid returns 422, private preset of another user returns 403, valid works.
$shared_preset = record_request( 'POST', "$parity_path/presets", array(
	'name'       => 'Only To do',
	'visibility' => 'shared',
	'filters'    => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'To do' ) ),
), 201 )['preset'];
$priv_preset = record_request( 'POST', "$parity_path/presets", array(
	'name'       => 'Admin Private Preset',
	'visibility' => 'private',
	'filters'    => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'Done' ) ),
), 201 )['preset'];
$with_preset = record_request( 'GET', $parity_path, array( 'presetId' => $shared_preset['id'] ) );
check_record( array( $rec_b['id'] ) === array_column( $with_preset['records'], 'id' ), '#569 valid presetId did not filter records.' );
$missing_preset = record_request( 'GET', $parity_path, array( 'presetId' => 'preset_does_not_exist' ), 404 );
check_record( 'wp_mem_preset_not_found' === ( $missing_preset['code'] ?? '' ), '#569 unknown presetId did not return wp_mem_preset_not_found.' );
record_request( 'GET', $parity_path, array( 'presetId' => '../bad' ), 422 );
record_request( 'GET', "/wp-mem/v1/transfer/export/database/$parity_id", array(
	'query' => wp_json_encode( array( 'viewId' => 'view_table', 'presetId' => 'preset_does_not_exist' ) ),
), 404 );
wp_set_current_user( $reader );
record_request( 'GET', $parity_path, array( 'presetId' => $priv_preset['id'] ), 403 );
record_request( 'GET', $parity_path, array( 'presetId' => 'preset_does_not_exist' ), 404 );
wp_set_current_user( 1 );

// #570: empty filter operands agree between ready index and metadata fallback, including permissions.
$empty_cases = array(
	array( 'priority', 'eq', '', 0 ),
	array( 'priority', 'neq', '', 0 ),
	array( 'priority', 'gt', '', 0 ),
	array( 'priority', 'eq', '0', 2 ),
	array( 'notes', 'contains', '', 5 ),
	array( 'notes', 'not_contains', '', 0 ),
	array( 'notes', 'eq', '', 3 ),
	array( 'notes', 'neq', '', 2 ),
	array( 'status', 'eq', '', 1 ),
	array( 'status', 'neq', '', 4 ),
	array( 'due_date', 'on', '', 0 ),
	array( 'due_date', 'after', '', 0 ),
);
foreach ( $empty_cases as list( $field, $op, $value, $expected_count ) ) {
	$rules    = array( compact( 'field', 'op', 'value' ) );
	$indexed  = wp_mem_index_matches( $parity_id, $parity_db['fields'], $rules, array(), '', $window );
	$fallback = wp_mem_record_meta_matches( $parity_id, $parity_db['fields'], $rules, array(), '', $window );
	check_record( $fallback === $indexed && $expected_count === count( $indexed ), "#570 index/fallback mismatch for $field $op empty operand." );
}
// Verify REST GET agrees with index ready vs during rebuild, and hides private record from reader.
wp_set_current_user( $reader );
$notes_empty_filter = wp_json_encode( array( array( 'field' => 'notes', 'op' => 'contains', 'value' => '' ) ) );
$reader_ready = record_request( 'GET', $parity_path, array( 'filters' => $notes_empty_filter ) );
check_record( 4 === $reader_ready['pagination']['total'] && ! in_array( $rec_priv['id'], array_column( $reader_ready['records'], 'id' ), true ), '#570 ready index leaked private record or dropped empty notes.' );
wp_set_current_user( 1 );
wp_mem_index_rebuild( $parity_id );
wp_set_current_user( $reader );
$reader_fallback = record_request( 'GET', $parity_path, array( 'filters' => $notes_empty_filter ) );
check_record( array_column( $reader_ready['records'], 'id' ) === array_column( $reader_fallback['records'], 'id' ), '#570 REST index vs fallback disagreed on notes contains empty.' );
wp_set_current_user( 1 );
wp_mem_index_batch( $parity_id );
check_record( wp_mem_index_ready( $parity_id ), '#570 parity index did not finish rebuilding.' );

// #577: relation sort agrees between ready index and metadata fallback, is not a no-op, and hides private targets.
$rel_sort_asc  = array( array( 'field' => 'project', 'direction' => 'asc' ) );
$rel_sort_desc = array( array( 'field' => 'project', 'direction' => 'desc' ) );
$rel_multi     = array( array( 'field' => 'status', 'direction' => 'asc' ), array( 'field' => 'project', 'direction' => 'desc' ) );
foreach ( array( $rel_sort_asc, $rel_sort_desc, $rel_multi ) as $s ) {
	$idx = wp_mem_index_matches( $parity_id, $parity_db['fields'], array(), $s, '', $window );
	$fb  = wp_mem_record_meta_matches( $parity_id, $parity_db['fields'], array(), $s, '', $window );
	check_record( array_keys( $fb ) === array_keys( $idx ), '#577 indexed relation sort disagreed with fallback.' );
}
$admin_asc_ids  = array_column( record_request( 'GET', $parity_path, array( 'sort' => wp_json_encode( $rel_sort_asc ) ) )['records'], 'id' );
$admin_desc_ids = array_column( record_request( 'GET', $parity_path, array( 'sort' => wp_json_encode( $rel_sort_desc ) ) )['records'], 'id' );
check_record( $admin_asc_ids !== $admin_desc_ids, '#577 relation sort asc and desc produced identical no-op order.' );
check_record( array_slice( $admin_asc_ids, -2 ) === array( $rec_d['id'], $rec_priv['id'] ), '#577 empty relations must sort last in asc.' );
check_record( array_slice( $admin_desc_ids, -2 ) === array( $rec_d['id'], $rec_priv['id'] ), '#577 empty relations must sort last in desc.' );

// Subscriber cannot read Private Target ($target_p), so $rec_c must sort as empty (last) on both index and fallback.
wp_set_current_user( $reader );
$reader_rel_idx  = wp_mem_index_matches( $parity_id, $parity_db['fields'], array(), $rel_sort_asc, '', $window );
$reader_rel_fb   = wp_mem_record_meta_matches( $parity_id, $parity_db['fields'], array(), $rel_sort_asc, '', $window );
$reader_rel_desc = wp_mem_index_matches( $parity_id, $parity_db['fields'], array(), $rel_sort_desc, '', $window );
check_record( array_keys( $reader_rel_fb ) === array_keys( $reader_rel_idx ), '#577 reader relation sort disagreed between index and fallback.' );
check_record( array_slice( array_keys( $reader_rel_idx ), -2 ) === array( $rec_c['id'], $rec_d['id'] ), '#577 hidden private relation target leaked into reader asc sort order.' );
check_record( array_slice( array_keys( $reader_rel_desc ), -2 ) === array( $rec_c['id'], $rec_d['id'] ), '#577 hidden private relation target leaked into reader desc sort order.' );
wp_set_current_user( 1 );

echo "Passed record migration, indexes, saved views, layout windows and access checks.\n";
