<?php
/** Follow the same cross-feature workflows a connected client would use. */
defined( 'ABSPATH' ) || exit;

$commands = mcp_call( 'get-command-guide' )['commands'];
$topics   = mcp_call( 'get-workspace-help' )['topics'];
foreach ( array_merge( $commands, $topics ) as $entry ) {
	mcp_assert( $entry['abilities'] === $entry['registeredAbilities'], 'Unregistered action in ' . $entry['id'] );
}
$actions = array_column( $commands, 'abilities', 'id' );
$invoke  = static function ( string $id, array $params = array(), int $action = 0 ) use ( $actions ) {
	mcp_assert( isset( $actions[ $id ][ $action ] ), 'No action for ' . $id );
	return mcp_call( substr( $actions[ $id ][ $action ], 7 ), $params );
};

$doc = $invoke( 'new-page', array( 'title' => 'Launch agenda', 'status' => 'publish' ) );
mcp_assert( 'private' === $doc['status'], 'New agenda must be private' );
$page = array( 'pageId' => $doc['id'] );
$part = $invoke( 'slash-insert', $page + array( 'command' => '/h3', 'text' => 'Opening remarks' ) );
$invoke( 'format-bold', $page + array(
	'blockRef' => $part['block']['blockRef'],
	'action'   => 'add',
	'format'   => 'bold',
	'text'     => 'Opening',
	'version'  => $part['version'],
) );
$read = $invoke( 'open-selected', $page );
mcp_assert( str_contains( $read['html'], '<strong>Opening</strong>' ), 'Rendered page did not reflect the shortcut edits' );
$history = $invoke( 'undo', $page );
$invoke( 'save-page', $page + array( 'title' => 'Revised agenda' ) );
mcp_assert( 'Revised agenda' === $invoke( 'open-selected', $page )['title'], 'Save failed' );
$invoke( 'undo', $page + array( 'revisionId' => $history['revisions'][0]['id'] ), 1 );
mcp_assert( 'Launch agenda' === $invoke( 'open-selected', $page )['title'], 'Shortcut undo failed' );

// The same subscriber moves through edit, view and revocation without changing site role.
$grant = mcp_call( 'grant-page-access', $page + array( 'level' => 'edit', 'userId' => 3 ) );
$grant_ref = $page + array( 'grantId' => $grant['grants'][0]['id'] );
wp_set_current_user( 3 );
mcp_call( 'insert-block', $page + array( 'type' => 'paragraph', 'text' => 'Guest draft' ) );
mcp_call( 'add-note', $page + array( 'content' => 'Editorial only' ) );
wp_set_current_user( 1 );
mcp_call( 'update-page-grant', $grant_ref + array( 'level' => 'view' ) );
wp_set_current_user( 3 );
$guest = mcp_call( 'get-document', $page );
mcp_assert( str_contains( $guest['html'], 'Guest draft' ) && ! isset( $guest['rawContent'] ), 'Read-only content leaked source or lost the edit' );
mcp_assert( ! str_contains( wp_json_encode( mcp_call( 'get-discussions', $page ) ), 'Editorial only' ), 'Private note survived downgrade' );
foreach ( array( 'get-document-blocks', 'get-live-session', 'get-page-presence' ) as $private_action ) {
	mcp_denied( $private_action, $page, 403 );
}
wp_set_current_user( 1 );
mcp_call( 'revoke-page-grant', $grant_ref );
wp_set_current_user( 3 );
mcp_denied( 'get-document', $page, 403 );
mcp_denied( 'export-page', $page + array( 'format' => 'markdown' ), 403 );
mcp_denied( 'find-in-document', $page + array( 'query' => 'Guest' ), 403 );
wp_set_current_user( 1 );

// A record can be moved on a board, rescheduled, edited inline and exported
// without writing a second copy, including when its view lives on another page.
$db = mcp_call( 'create-database', array(
	'title'  => 'Review schedule',
	'fields' => array(
		array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'Open', 'Done' ), 'default' => 'Open' ),
		array( 'id' => 'due_date', 'name' => 'Due', 'type' => 'date', 'default' => '' ),
	),
) )['database'];
$collection = array( 'databaseId' => $db['id'] );
$record = mcp_call( 'create-record', $collection + array( 'title' => 'Review a draft', 'fields' => array( 'due_date' => '2027-01-03' ) ) )['record'];
$record_ref = $collection + array( 'recordId' => $record['id'] );
mcp_call( 'create-record', $collection + array( 'title' => 'Not ready' ) );
mcp_call( 'embed-database', $page + $collection );
$changed = mcp_call( 'update-record', $record_ref + array(
	'revision' => $record['revision'],
	'fields'   => array( 'status' => 'Done', 'due_date' => '2027-02-07' ),
) )['record'];
mcp_denied( 'update-record', $record_ref + array( 'revision' => $record['revision'], 'title' => 'Stale' ), 409 );
$board = mcp_call( 'query-view', $collection + array( 'layout' => 'board' ) );
$lanes = array_column( $board['projection']['lanes'], 'recordIds', 'key' );
mcp_assert( array( $record['id'] ) === $lanes['Done'], 'Status edit did not move the card' );
$calendar = mcp_call( 'query-view', $collection + array( 'layout' => 'calendar', 'month' => '2027-02' ) );
$days = array_column( $calendar['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $record['id'] ) === $days['2027-02-07'], 'Calendar lost the rescheduled card' );
foreach ( array( 'table', 'list' ) as $layout ) {
	$result = mcp_call( 'query-view', $collection + array( 'layout' => $layout, 'search' => 'Review a draft' ) );
	mcp_assert( array( $record['id'] ) === array_column( $result['records'], 'id' ), 'Lookup failed for ' . $layout );
	mcp_assert( $changed['revision'] === $result['records'][0]['revision'], 'Row has the wrong revision in ' . $layout );
}
$embeds = mcp_call( 'list-embedded-databases', $page );
$rows = array_column( $embeds['embeds'][0]['records'], 'fields', 'id' );
mcp_assert( 'Done' === $rows[ $record['id'] ]['status'], 'Embedded table is stale' );
$csv = mcp_call( 'export-database', $collection + array( 'filters' => array( array( 'field' => 'status', 'op' => 'eq', 'value' => 'Done' ) ) ) );
mcp_assert( 1 === $csv['rowCount'] && str_contains( $csv['content'], 'Review a draft' ) && ! str_contains( $csv['content'], 'Not ready' ), 'CSV export disagrees with board' );
