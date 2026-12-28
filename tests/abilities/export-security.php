<?php
/**
 * Dedicated Abilities REST and MCP regression tests for #543 (CSV formula neutralization)
 * and #559 (refusing workspace export staging inside the web root).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );

$parse_csv = static function ( string $csv ): array {
	$fp = fopen( 'php://temp', 'r+' );
	fwrite( $fp, $csv );
	rewind( $fp );
	$rows = array();
	while ( false !== ( $row = fgetcsv( $fp, 0, ',', '"', '' ) ) ) {
		$rows[] = $row;
	}
	fclose( $fp );
	return $rows;
};

// =========================================================================
// #543: Neutralize spreadsheet formula cells across database CSV export and
// workspace export records.csv while preserving negative numbers and access
// boundaries.
// =========================================================================

$workspace_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Formula Export Check 543',
		'visibility' => 'workspace',
		'fields'     => array(
			array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text' ),
			array( 'id' => 'delta', 'name' => 'Delta', 'type' => 'number' ),
			array( 'id' => 'tags', 'name' => 'Tags', 'type' => 'tags', 'options' => array( '+urgent', 'safe' ) ),
		),
	)
);
$workspace_db_id = (int) ( $workspace_db['database']['id'] ?? $workspace_db['id'] ?? 0 );
mcp_assert( $workspace_db_id > 0, 'Created workspace database for #543.' );

$private_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Private Formula DB 543',
		'visibility' => 'private',
		'fields'     => array(
			array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text' ),
		),
	)
);
$private_db_id = (int) ( $private_db['database']['id'] ?? $private_db['id'] ?? 0 );
mcp_assert( $private_db_id > 0, 'Created private database for #543 permission boundary.' );

mcp_call(
	'create-record',
	array(
		'databaseId' => $workspace_db_id,
		'title'      => '=1+1',
		'visibility' => 'workspace',
		'fields'     => array(
			'notes' => '=HYPERLINK("http://example.test","click")',
			'delta' => -15,
			'tags'  => array( '+urgent', 'safe' ),
		),
	)
);

mcp_call(
	'create-record',
	array(
		'databaseId' => $workspace_db_id,
		'title'      => '+2+2',
		'visibility' => 'workspace',
		'fields'     => array(
			'notes' => '-3+3',
			'delta' => 4,
			'tags'  => array( 'safe' ),
		),
	)
);

mcp_call(
	'create-record',
	array(
		'databaseId' => $workspace_db_id,
		'title'      => '@SUM(1,1)',
		'visibility' => 'workspace',
		'fields'     => array(
			'notes' => '  =1+1',
			'delta' => 0,
		),
	)
);

mcp_call(
	'create-record',
	array(
		'databaseId' => $workspace_db_id,
		'title'      => 'Normal Row',
		'visibility' => 'workspace',
		'fields'     => array(
			'notes' => '2 + 2 = 4',
			'delta' => 10,
		),
	)
);

// Private record in the workspace DB must stay hidden from subscriber exports.
mcp_call(
	'create-record',
	array(
		'databaseId' => $workspace_db_id,
		'title'      => '=SECRET_PRIVATE_ROW',
		'visibility' => 'private',
		'fields'     => array(
			'notes' => 'Private formula row',
		),
	)
);

// 1. Database CSV export as owner neutralizes all formula-leading cells and keeps negative numbers.
$owner_csv  = mcp_call( 'export-database', array( 'databaseId' => $workspace_db_id ) );
$owner_rows = $parse_csv( $owner_csv['content'] );
mcp_assert( array( 'Title', 'Notes', 'Delta', 'Tags' ) === $owner_rows[0], '#543 CSV headers intact.' );
$owner_by_title = array();
foreach ( array_slice( $owner_rows, 1 ) as $r ) {
	$owner_by_title[ $r[0] ] = $r;
}
mcp_assert( isset( $owner_by_title["'=1+1"] ), '#543 leading = title must be neutralized.' );
mcp_assert( '\'=HYPERLINK("http://example.test","click")' === $owner_by_title["'=1+1"][1], '#543 HYPERLINK formula cell must be neutralized.' );
mcp_assert( '-15' === $owner_by_title["'=1+1"][2], '#543 finite negative number column must remain numeric.' );
mcp_assert( "'+urgent, safe" === $owner_by_title["'=1+1"][3], '#543 formula-leading tag list must be neutralized.' );
mcp_assert( isset( $owner_by_title["'+2+2"] ) && "'-3+3" === $owner_by_title["'+2+2"][1], '#543 leading + and - cells must be neutralized.' );
mcp_assert( isset( $owner_by_title["'@SUM(1,1)"] ) && "'  =1+1" === $owner_by_title["'@SUM(1,1)"][1], '#543 leading @ and whitespace-prefixed = cells must be neutralized.' );
mcp_assert( isset( $owner_by_title['Normal Row'] ) && '2 + 2 = 4' === $owner_by_title['Normal Row'][1], '#543 non-formula text remains unchanged.' );
mcp_assert( isset( $owner_by_title["'=SECRET_PRIVATE_ROW"] ), '#543 owner sees private record neutralized.' );

// 2. Read-only subscriber sees neutralized workspace records, excludes private record, and cannot export private DB.
$reader = get_user_by( 'login', 'reader' );
mcp_assert( $reader instanceof WP_User, 'Fixture reader user must exist.' );
wp_set_current_user( $reader->ID );
$reader_csv = mcp_call( 'export-database', array( 'databaseId' => $workspace_db_id ) );
mcp_assert( 4 === (int) $reader_csv['rowCount'], '#543 subscriber export includes only workspace records.' );
mcp_assert( ! str_contains( $reader_csv['content'], 'SECRET_PRIVATE_ROW' ), '#543 subscriber CSV excludes private record.' );
$reader_rows = $parse_csv( $reader_csv['content'] );
$reader_by_title = array();
foreach ( array_slice( $reader_rows, 1 ) as $r ) {
	$reader_by_title[ $r[0] ] = $r;
}
mcp_assert( isset( $reader_by_title["'=1+1"] ) && '\'=HYPERLINK("http://example.test","click")' === $reader_by_title["'=1+1"][1], '#543 subscriber CSV neutralizes formula cells.' );
mcp_denied( 'export-database', array( 'databaseId' => $private_db_id ), 403 );

// 3. Workspace export archive (records.csv) neutralizes the same formula cells and stages outside webroot.
wp_set_current_user( 1 );
$ws_export = mcp_call(
	'export-workspace',
	array(
		'includeDrafts'        => true,
		'includePrivate'       => true,
		'includeArchiveBase64' => true,
	)
);
$ws_export_id = (string) ( $ws_export['exportId'] ?? '' );
mcp_assert( '' !== $ws_export_id && ! empty( $ws_export['archiveBase64'] ), '#543 workspace export succeeded.' );
try {
	$zip_bytes = base64_decode( (string) $ws_export['archiveBase64'], true );
	$tmp_zip   = tempnam( sys_get_temp_dir(), 'wpmem-543-ws-' );
	file_put_contents( $tmp_zip, $zip_bytes );
	$zip = new ZipArchive();
	mcp_assert( true === $zip->open( $tmp_zip ), '#543 workspace export ZIP opens cleanly.' );
	try {
		$manifest = json_decode( (string) $zip->getFromName( 'manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
		$target_db = null;
		foreach ( $manifest['databases'] as $db_entry ) {
			if ( (int) $db_entry['id'] === $workspace_db_id ) {
				$target_db = $db_entry;
				break;
			}
		}
		mcp_assert( is_array( $target_db ), '#543 workspace manifest contains formula test database.' );
		$records_csv = (string) $zip->getFromName( (string) $target_db['paths']['csv'] );
		$ws_rows     = $parse_csv( $records_csv );
		$ws_by_title = array();
		foreach ( array_slice( $ws_rows, 1 ) as $r ) {
			$ws_by_title[ $r[0] ] = $r;
		}
		mcp_assert( isset( $ws_by_title["'=1+1"] ), '#543 workspace records.csv neutralizes leading = title.' );
		mcp_assert( '\'=HYPERLINK("http://example.test","click")' === $ws_by_title["'=1+1"][1], '#543 workspace records.csv neutralizes HYPERLINK cell.' );
		mcp_assert( '-15' === $ws_by_title["'=1+1"][2], '#543 workspace records.csv preserves negative number.' );
		mcp_assert( isset( $ws_by_title["'+2+2"] ) && "'-3+3" === $ws_by_title["'+2+2"][1], '#543 workspace records.csv neutralizes + and - cells.' );
		mcp_assert( isset( $ws_by_title["'@SUM(1,1)"] ) && "'  =1+1" === $ws_by_title["'@SUM(1,1)"][1], '#543 workspace records.csv neutralizes @ and whitespace-prefixed = cells.' );
	} finally {
		$zip->close();
		if ( file_exists( $tmp_zip ) ) {
			unlink( $tmp_zip );
		}
	}
} finally {
	mcp_call( 'delete-workspace-export', array( 'exportId' => $ws_export_id ) );
}

// =========================================================================
// #559: Refuse workspace export staging when temp base resolves inside webroot
// (e.g., WordPress get_temp_dir() falling back to wp-content/).
// =========================================================================

$staging_dir = wp_mem_workspace_export_temp_dir();
mcp_assert( is_string( $staging_dir ) && wp_mem_is_outside_webroot( $staging_dir ), '#559 default workspace export staging dir is strictly outside webroot.' );

// Pre-existing stranded legacy staging archive under WP_CONTENT_DIR must be purged
// even when the webroot guard refuses new staging.
$legacy_dir = rtrim( WP_CONTENT_DIR, '/\\' ) . '/' . wp_mem_workspace_export_dir_name();
$legacy_id  = 'exp_' . str_repeat( 'f', 32 );
mkdir( $legacy_dir, 0700, true );
file_put_contents( $legacy_dir . '/' . $legacy_id . '.zip', 'PK-stranded' );
file_put_contents( $legacy_dir . '/' . $legacy_id . '.json', wp_json_encode( array( 'ownerUserId' => 1, 'expiresAtUnix' => time() + 600 ) ) );

$public_temp_filter = static fn() => WP_CONTENT_DIR;
add_filter( 'wp_mem_workspace_export_temp_base', $public_temp_filter );
try {
	// Owner request must purge stranded legacy files, fail closed with 500 wp_mem_export_temp_public,
	// and leave no wp-mem-exports-* directory in wp-content.
	wp_set_current_user( 1 );
	$rest_res = mcp_response( 'export-workspace', array( 'includeDrafts' => true, 'includePrivate' => true ) );
	$rest_data = $rest_res->get_data();
	mcp_assert( 500 === $rest_res->get_status(), '#559 REST export-workspace must return 500 when staging dir is under webroot.' );
	mcp_assert( 'wp_mem_export_temp_public' === ( $rest_data['code'] ?? '' ), '#559 REST export-workspace must return wp_mem_export_temp_public error code.' );
	mcp_assert( ! str_contains( (string) ( $rest_data['message'] ?? '' ), ABSPATH ), '#559 error message must not leak ABSPATH.' );
	mcp_assert( ! is_dir( $legacy_dir ), '#559 pre-existing stranded legacy webroot staging directory must be purged.' );

	if ( function_exists( 'mcp_adapter_execute' ) ) {
		$mcp_res = mcp_adapter_execute( 'export-workspace', array( 'includeDrafts' => true, 'includePrivate' => true ) );
		mcp_assert( empty( $mcp_res['success'] ) && ! empty( $mcp_res['error'] ), '#559 MCP export-workspace must fail closed when staging dir is under webroot.' );
	}

	$leaked_dirs = glob( rtrim( WP_CONTENT_DIR, '/\\' ) . '/wp-mem-exports-*' );
	mcp_assert( empty( $leaked_dirs ), '#559 must not create any wp-mem-exports-* directory inside WP_CONTENT_DIR.' );

	// Non-owner must still receive 403 forbidden before staging check.
	wp_set_current_user( $reader->ID );
	mcp_denied( 'export-workspace', array(), 403 );
} finally {
	remove_filter( 'wp_mem_workspace_export_temp_base', $public_temp_filter );
	wp_set_current_user( 1 );
}

// Once temp base is outside webroot again, delete-workspace-export can remove an owner's
// pre-upgrade legacy webroot archive while still denying another admin, and export-workspace succeeds.
$legacy_del_id = 'exp_' . str_repeat( 'e', 32 );
mkdir( $legacy_dir, 0700, true );
file_put_contents( $legacy_dir . '/' . $legacy_del_id . '.zip', 'PK-stranded-delete' );
file_put_contents( $legacy_dir . '/' . $legacy_del_id . '.json', wp_json_encode( array( 'ownerUserId' => 1, 'expiresAtUnix' => time() + 600 ) ) );

$other_admin_id = wp_insert_user(
	array(
		'user_login' => 'owner_other_559',
		'user_email' => 'owner_other_559@example.test',
		'user_pass'  => wp_generate_password( 20 ),
		'role'       => 'administrator',
	)
);
mcp_assert( ! is_wp_error( $other_admin_id ) && $other_admin_id > 0, 'Created second admin for #559 legacy delete check.' );
wp_set_current_user( (int) $other_admin_id );
mcp_denied( 'delete-workspace-export', array( 'exportId' => $legacy_del_id ), 403 );
mcp_assert( file_exists( $legacy_dir . '/' . $legacy_del_id . '.zip' ), '#559 other admin must not delete owner legacy archive.' );

wp_set_current_user( 1 );
$legacy_del_res = mcp_call( 'delete-workspace-export', array( 'exportId' => $legacy_del_id ) );
mcp_assert( true === ( $legacy_del_res['deleted'] ?? false ) && ! is_dir( $legacy_dir ), '#559 owner delete-workspace-export must remove stranded legacy webroot archive.' );
$legacy_del_again = mcp_call( 'delete-workspace-export', array( 'exportId' => $legacy_del_id ) );
mcp_assert( false === ( $legacy_del_again['deleted'] ?? true ), '#559 repeated delete-workspace-export remains idempotent.' );

// Stranded legacy archive without verifiable owner sidecar metadata must fail closed on delete-workspace-export
// (and still be purged by stale cleanup).
$legacy_unowned_id = 'exp_' . str_repeat( 'd', 32 );
mkdir( $legacy_dir, 0700, true );
file_put_contents( $legacy_dir . '/' . $legacy_unowned_id . '.zip.part', 'PK-orphaned' );
wp_set_current_user( (int) $other_admin_id );
mcp_denied( 'delete-workspace-export', array( 'exportId' => $legacy_unowned_id ), 403 );
mcp_assert( file_exists( $legacy_dir . '/' . $legacy_unowned_id . '.zip.part' ), '#559 unowned legacy part must not be deleted via delete-workspace-export.' );
wp_set_current_user( 1 );
mcp_assert( 1 === wp_mem_workspace_export_cleanup_stale() && ! is_dir( $legacy_dir ), '#559 stale cleanup still purges orphaned legacy webroot artifacts.' );

$recovered = mcp_call( 'export-workspace', array( 'includeDrafts' => false, 'includePrivate' => false ) );
mcp_assert( ! empty( $recovered['exportId'] ), '#559 export-workspace recovers once temp dir is outside webroot.' );
mcp_call( 'delete-workspace-export', array( 'exportId' => (string) $recovered['exportId'] ) );
