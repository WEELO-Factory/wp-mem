<?php
/** #53 #54 #74 #353 #358 — a collaborator can search and export readable relations only. */
defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );
$projects    = (int) mcp_call( 'create-database', array( 'title' => 'Projects', 'visibility' => 'private' ) )['database']['id'];
$new_project = static function ( $title, $visibility ) use ( $projects ) {
	return (int) mcp_call( 'create-record', array(
		'databaseId' => $projects,
		'title'      => $title,
		'visibility' => $visibility,
	) )['record']['id'];
};
$first       = $new_project( 'Hawthorn', 'workspace' );
$next        = $new_project( 'Mulberry', 'workspace' );
$secret      = $new_project( 'Cornflower', 'private' );

$tasks = (int) mcp_call( 'create-database', array(
	'title'      => 'Tasks',
	'visibility' => 'private',
	'fields'     => array(
		array( 'id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => $projects ),
	),
) )['database']['id'];
$task = mcp_call( 'create-record', array(
	'databaseId' => $tasks,
	'title'      => 'Send the proposal',
	'visibility' => 'workspace',
	'fields'     => array( 'project' => array( $first, $secret ) ),
) )['record'];
$handle = array( 'databaseId' => $tasks, 'recordId' => $task['id'] );
foreach ( array( $projects => 'view', $tasks => 'edit' ) as $source => $level ) {
	mcp_call( 'grant-page-access', array( 'pageId' => $source, 'userId' => 3, 'level' => $level ) );
}

// The guest can edit Tasks but cannot read the private project.
wp_set_current_user( 3 );
$visible = mcp_call( 'get-record', $handle )['record'];
mcp_assert( array( $first ) === $visible['fields']['project'], 'The grant should expose only one relation.' );
$matches = static function ( $term ) use ( $tasks ) {
	return mcp_call( 'query-view', array( 'databaseId' => $tasks, 'search' => $term ) )['pagination']['total'];
};
mcp_assert( 0 === $matches( 'Cornflower' ), 'Private relationship title must not alter search counts.' );
mcp_assert( 1 === $matches( 'Hawthorn' ), 'An authorized relationship title should match its task.' );

$updated = mcp_call( 'update-record', $handle + array(
	'revision' => $visible['revision'],
	'fields'   => array( 'project' => array( $next ) ),
) )['record'];
mcp_assert( array( $next ) === $updated['fields']['project'], 'Visible relation replacement failed.' );
mcp_assert( 0 === $matches( 'Hawthorn' ) && 1 === $matches( 'Mulberry' ), 'Relation search is stale after editing.' );

$csv = mcp_call( 'export-database', array( 'databaseId' => $tasks ) )['content'];
mcp_assert( str_contains( $csv, 'Mulberry' ) && ! str_contains( $csv, 'Cornflower' ), 'Export should resolve only the accessible relation.' );

// Removing both database grants must invalidate every surface.
wp_set_current_user( 1 );
$owner = mcp_call( 'get-record', $handle )['record']['fields']['project'];
sort( $owner );
mcp_assert( array( $next, $secret ) === $owner, 'Editing a visible subset must preserve hidden relationships.' );
$ended = mcp_call( 'revoke-guest-access', array( 'guestKey' => 'user:3' ) );
mcp_assert( $ended['complete'] && 2 === $ended['revokedGrants'], 'Bulk removal must include both databases.' );

wp_set_current_user( 3 );
mcp_denied( 'get-record', $handle, 403 );
mcp_denied( 'query-view', array( 'databaseId' => $tasks, 'search' => 'Mulberry' ), 403 );
mcp_denied( 'export-database', array( 'databaseId' => $tasks ), 403 );
mcp_denied( 'list-relation-options', array( 'databaseId' => $projects ), 403 );
