<?php
/**
 * Integration tests for portable complete workspace export (#361) via WordPress Abilities REST and MCP.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );

// Two distinct valid 1x1 PNG payloads so duplicate-filename byte integrity is verifiable.
$png_a = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=' );
$png_b = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' );
mcp_assert( is_string( $png_a ) && is_string( $png_b ) && $png_a !== $png_b, 'Fixture PNG payloads must differ.' );

$upload_fixture = static function ( string $filename, string $bytes, int $parent_id = 0 ): array {
	$uploaded = wp_upload_bits( $filename, null, $bytes );
	mcp_assert( empty( $uploaded['error'] ) && ! empty( $uploaded['file'] ), 'Fixture upload failed: ' . ( $uploaded['error'] ?? '' ) );
	$filetype = wp_check_filetype( $uploaded['file'] );
	$att_id   = wp_insert_attachment(
		array(
			'post_mime_type' => $filetype['type'] ?: 'image/png',
			'post_title'     => pathinfo( $filename, PATHINFO_FILENAME ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		),
		$uploaded['file'],
		$parent_id
	);
	mcp_assert( ! is_wp_error( $att_id ) && $att_id > 0, 'Could not insert fixture attachment.' );
	return array(
		'id'    => (int) $att_id,
		'url'   => (string) wp_get_attachment_url( $att_id ),
		'file'  => (string) get_attached_file( $att_id ),
		'bytes' => $bytes,
		'sha'   => hash( 'sha256', $bytes ),
	);
};

// 1. Build a rich workspace fixture: hierarchy, Unicode, private/draft, trashed, excluded, secrets,
//    two related databases, typed rows, two same-named uploads, and a shared attachment.
$parent_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Engineering Handbook',
		'post_content'  => '<!-- wp:paragraph --><p>Top-level workspace hub.</p><!-- /wp:paragraph -->',
		'post_author'   => 1,
		'wp_mem_public' => true,
	)
);
mcp_assert( $parent_id > 0, 'Could not create parent page.' );
update_post_meta( $parent_id, '_wp_mem_explicit_public', '1' );
// Attach secret-like post meta that MUST be stripped from export.
update_post_meta( $parent_id, '_wp_mem_sharing_links', array( array( 'tokenHash' => 'super-secret-token-361' ) ) );
update_post_meta( $parent_id, '_custom_api_token', 'super-secret-token-361' );

$att_shared = $upload_fixture( 'shared-diagram.png', $png_a, $parent_id );
$att_dup_1  = $upload_fixture( 'spec-sheet.png', $png_a, $parent_id );
$att_dup_2  = $upload_fixture( 'spec-sheet.png', $png_b, 0 );

$child_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_parent'  => $parent_id,
		'post_title'   => '日本語 Architecture Spec',
		'post_content' => '<!-- wp:paragraph --><p>Nested private spec linking to <a href="' . esc_url( get_permalink( $parent_id ) ) . '">Handbook</a>.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image {"id":' . $att_shared['id'] . '} --><figure class="wp-block-image"><img src="' . esc_url( $att_shared['url'] ) . '" alt="Shared diagram" class="wp-image-' . $att_shared['id'] . '"/></figure><!-- /wp:image -->',
		'post_author'  => 1,
	)
);
mcp_assert( $child_id > 0, 'Could not create nested private child page.' );

$draft_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Q4 Confidential Draft',
		'post_content' => '<!-- wp:paragraph --><p>Owner draft referencing shared and duplicate uploads.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image {"id":' . $att_shared['id'] . '} --><figure class="wp-block-image"><img src="' . esc_url( $att_shared['url'] ) . '" alt="Shared diagram" class="wp-image-' . $att_shared['id'] . '"/></figure><!-- /wp:image -->'
			. '<!-- wp:image {"id":' . $att_dup_2['id'] . '} --><figure class="wp-block-image"><img src="' . esc_url( $att_dup_2['url'] ) . '" alt="Second spec" class="wp-image-' . $att_dup_2['id'] . '"/></figure><!-- /wp:image -->',
		'post_author'  => 1,
	)
);
mcp_assert( $draft_id > 0, 'Could not create owner draft page.' );

$trashed_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'trash',
		'post_title'   => 'Deleted Trashed Page',
		'post_content' => '<!-- wp:paragraph --><p>Must not appear in export.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	)
);
mcp_assert( $trashed_id > 0, 'Could not create trashed fixture.' );

$denied_obj_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Policy Excluded Page',
		'post_content' => '<!-- wp:paragraph --><p>Excluded by per-object access check.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	)
);
mcp_assert( $denied_obj_id > 0, 'Could not create excluded page fixture.' );

// Create two related databases via existing wp-mem abilities.
$projects_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Launch Projects',
		'visibility' => 'private',
	)
);
$projects_db_id = (int) ( $projects_db['database']['id'] ?? $projects_db['id'] ?? 0 );
mcp_assert( $projects_db_id > 0, 'Could not create Projects database.' );

$tasks_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Launch Tasks',
		'visibility' => 'private',
		'fields'     => array(
			array(
				'id'   => 'notes',
				'name' => 'Notes',
				'type' => 'text',
			),
			array(
				'id'   => 'points',
				'name' => 'Points',
				'type' => 'number',
			),
			array(
				'id'   => 'done',
				'name' => 'Done',
				'type' => 'boolean',
			),
			array(
				'id'       => 'project',
				'name'     => 'Project',
				'type'     => 'relation',
				'targetDb' => $projects_db_id,
			),
		),
	)
);
$tasks_db_id = (int) ( $tasks_db['database']['id'] ?? $tasks_db['id'] ?? 0 );
mcp_assert( $tasks_db_id > 0, 'Could not create Tasks database.' );

$proj_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $projects_db_id,
		'title'      => 'Portable Exit Program',
		'visibility' => 'private',
	)
);
$proj_rec_id = (int) ( $proj_rec['record']['id'] ?? $proj_rec['id'] ?? 0 );
mcp_assert( $proj_rec_id > 0, 'Could not create project record.' );

$task_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $tasks_db_id,
		'title'      => 'Export "ZIP", with commas',
		'visibility' => 'private',
		'fields'     => array(
			'notes'   => 'Verify offline bytes, hierarchy, and relations',
			'points'  => 5,
			'done'    => true,
			'project' => array( $proj_rec_id ),
		),
	)
);
$task_rec_id = (int) ( $task_rec['record']['id'] ?? $task_rec['id'] ?? 0 );
mcp_assert( $task_rec_id > 0, 'Could not create linked task record.' );

// Force multi-page pagination (batch size 2) and exclude $denied_obj_id via per-object policy filter.
$batch_filter = static fn() => 2;
$deny_filter  = static fn( bool $allowed, WP_Post $post ) => (int) $post->ID === $denied_obj_id ? false : $allowed;
add_filter( 'wp_mem_workspace_export_batch_size', $batch_filter );
add_filter( 'wp_mem_workspace_export_can_read_object', $deny_filter, 10, 2 );

// 2. Owner initiates portable export through ability (REST or MCP depending on runner mode).
$exported = mcp_call(
	'export-workspace',
	array(
		'includeDrafts'        => true,
		'includePrivate'       => true,
		'includeArchiveBase64' => true,
	)
);

remove_filter( 'wp_mem_workspace_export_batch_size', $batch_filter );
remove_filter( 'wp_mem_workspace_export_can_read_object', $deny_filter, 10 );

mcp_assert( true === ( $exported['complete'] ?? false ) && 'complete' === ( $exported['status'] ?? '' ), 'Expected a complete workspace export.' );
mcp_assert( 'wp-mem-workspace-export' === ( $exported['format'] ?? '' ), 'Export response must identify wp-mem-workspace-export format.' );
mcp_assert( ! str_contains( (string) $exported['filename'], '-incomplete' ), 'Complete export filename must not carry -incomplete suffix.' );
mcp_assert( ! empty( $exported['exportId'] ) && ! empty( $exported['archiveBase64'] ), 'Export must return exportId and base64 ZIP.' );
mcp_assert( (int) ( $exported['counts']['excluded']['pages'] ?? 0 ) >= 1, 'Per-object excluded page count must be recorded.' );

// Verify archive bytes, SHA-256, and offline unpacked contents.
$zip_bytes = base64_decode( (string) $exported['archiveBase64'], true );
mcp_assert( is_string( $zip_bytes ) && hash( 'sha256', $zip_bytes ) === $exported['sha256'], 'ZIP SHA-256 digest must match.' );

$tmp_zip = tempnam( sys_get_temp_dir(), 'wpmem-361-verify-' );
file_put_contents( $tmp_zip, $zip_bytes );
$zip = new ZipArchive();
mcp_assert( true === $zip->open( $tmp_zip ), 'Generated export must open as a valid ZIP archive.' );
try {
	$manifest_raw = $zip->getFromName( 'manifest.json' );
	mcp_assert( is_string( $manifest_raw ), 'ZIP must contain manifest.json.' );
	$manifest = json_decode( $manifest_raw, true, 512, JSON_THROW_ON_ERROR );
	mcp_assert( true === $manifest['complete'] && 'complete' === $manifest['status'], 'Manifest must report complete status.' );
	mcp_assert( 'wp-mem-workspace-export' === ( $manifest['format'] ?? '' ) && ! empty( $manifest['formatNotice'] ), 'Manifest must clearly identify wp-mem-workspace-export format.' );
	mcp_assert( $manifest['counts']['databases'] >= 2 && $manifest['counts']['records'] >= 2, 'Manifest must include both databases and records.' );
	mcp_assert( $manifest['counts']['attachments'] >= 3, 'Manifest must include shared and duplicate-named attachments.' );

	$index_html = $zip->getFromName( 'index.html' );
	mcp_assert( is_string( $index_html ) && str_contains( $index_html, 'Engineering Handbook' ) && ! str_contains( $index_html, 'Incomplete archive' ), 'index.html must list content without incomplete warning.' );
	mcp_assert( str_contains( $index_html, 'wp-mem-workspace-export' ), 'index.html must identify the portable export archive format.' );
	mcp_assert( ! str_contains( $index_html, 'Private: 日本語 Architecture Spec' ), 'index.html must not inject WordPress Private: title prefix.' );

	// Verify nested child page path, canonical unfiltered title, visibility metadata, Unicode preservation, and relative offline links.
	$pages_by_id = array();
	foreach ( $manifest['pages'] as $p ) {
		$pages_by_id[ (int) $p['id'] ] = $p;
	}
	mcp_assert( isset( $pages_by_id[ $parent_id ], $pages_by_id[ $child_id ], $pages_by_id[ $draft_id ] ), 'Parent, nested private child, and draft pages must be exported.' );
	mcp_assert( ! isset( $pages_by_id[ $trashed_id ] ) && ! isset( $pages_by_id[ $denied_obj_id ] ), 'Trashed and per-object denied pages must be excluded.' );
	mcp_assert( (int) $pages_by_id[ $child_id ]['parentId'] === $parent_id, 'Child page hierarchy parentId must be preserved.' );
	mcp_assert( '日本語 Architecture Spec' === $pages_by_id[ $child_id ]['title'], 'Private page manifest title must match unfiltered stored title without Private: prefix.' );
	mcp_assert( 'private' === ( $pages_by_id[ $child_id ]['visibility'] ?? '' ), 'Private page visibility must be tracked as metadata.' );
	mcp_assert( 'public' === ( $pages_by_id[ $parent_id ]['visibility'] ?? '' ), 'Public page visibility must be tracked as metadata.' );
	mcp_assert( 'draft' === ( $pages_by_id[ $draft_id ]['visibility'] ?? '' ), 'Draft page visibility must be tracked as metadata.' );
	mcp_assert( 'pages/Engineering Handbook/日本語 Architecture Spec.md' === $pages_by_id[ $child_id ]['paths']['markdown'], 'Private page path must not contain a Private- visibility prefix.' );

	// Compare exported canonical title directly with authorized get-document ability output.
	$live_child = mcp_call( 'get-document', array( 'pageId' => $child_id ) );
	mcp_assert( $pages_by_id[ $child_id ]['title'] === $live_child['title'], 'Exported private page title must match authorized get-document title.' );

	$child_md   = $zip->getFromName( $pages_by_id[ $child_id ]['paths']['markdown'] );
	$child_html = $zip->getFromName( $pages_by_id[ $child_id ]['paths']['html'] );
	mcp_assert( is_string( $child_md ) && str_contains( $child_md, '../../attachments/' ), 'Nested child Markdown must use relative offline attachment links.' );
	mcp_assert( str_starts_with( $child_md, "# 日本語 Architecture Spec\n" ), 'Nested private Markdown heading must use canonical unfiltered title.' );
	mcp_assert( is_string( $child_html ) && str_contains( $child_html, '<h1>日本語 Architecture Spec</h1>' ) && ! str_contains( $child_html, 'Private: 日本語 Architecture Spec' ), 'Nested private HTML heading must use canonical unfiltered title.' );
	mcp_assert( str_contains( $child_html, '<meta name="wp-mem-visibility" content="private">' ), 'Nested private HTML must record visibility in metadata.' );

	// Verify database schema, views, canonical directory/title, typed CSV escaping, and relations.
	$dbs_by_id = array();
	foreach ( $manifest['databases'] as $d ) {
		$dbs_by_id[ (int) $d['id'] ] = $d;
	}
	mcp_assert( isset( $dbs_by_id[ $projects_db_id ], $dbs_by_id[ $tasks_db_id ] ), 'Both databases must be in manifest.' );
	mcp_assert( 'Launch Tasks' === $dbs_by_id[ $tasks_db_id ]['title'] && 'private' === ( $dbs_by_id[ $tasks_db_id ]['visibility'] ?? '' ), 'Private database manifest title must stay canonical with private visibility metadata.' );
	mcp_assert( 'databases/Launch Tasks/records.csv' === $dbs_by_id[ $tasks_db_id ]['paths']['csv'], 'Private database archive directory must not contain a Private- prefix.' );
	$tasks_csv    = $zip->getFromName( $dbs_by_id[ $tasks_db_id ]['paths']['csv'] );
	$tasks_schema = json_decode( (string) $zip->getFromName( $dbs_by_id[ $tasks_db_id ]['paths']['schema'] ), true, 512, JSON_THROW_ON_ERROR );
	$tasks_recs   = json_decode( (string) $zip->getFromName( $dbs_by_id[ $tasks_db_id ]['paths']['records'] ), true, 512, JSON_THROW_ON_ERROR );
	mcp_assert( is_string( $tasks_csv ) && str_contains( $tasks_csv, '"Export ""ZIP"", with commas"' ) && str_contains( $tasks_csv, 'Portable Exit Program (#' . $proj_rec_id . ')' ), 'Tasks CSV must escape quotes/commas and resolve relation target.' );
	mcp_assert( ! empty( $tasks_schema['views'] ) && ! empty( $tasks_schema['fields'] ), 'Database schema JSON must include fields and views.' );
	mcp_assert( 'private' === ( $tasks_recs[0]['visibility'] ?? '' ) && ! str_contains( (string) $tasks_recs[0]['paths']['markdown'], 'Private-' ), 'Private record export must keep canonical filename and private visibility metadata.' );
	mcp_assert( ! empty( $tasks_recs[0]['resolvedRelations']['project'][0]['htmlPath'] ), 'Records JSON must map relation target archive path.' );
	mcp_assert( ! empty( $manifest['relationships']['databaseRelations'] ), 'Manifest must map cross-database relations.' );

	// Verify shared attachment deduplication and byte-for-byte integrity for all 3 attachments.
	$atts_by_id = array();
	foreach ( $manifest['attachments'] as $a ) {
		$atts_by_id[ (int) $a['id'] ] = $a;
	}
	mcp_assert( isset( $atts_by_id[ $att_shared['id'] ], $atts_by_id[ $att_dup_1['id'] ], $atts_by_id[ $att_dup_2['id'] ] ), 'All 3 attachments must be packaged.' );
	mcp_assert( $atts_by_id[ $att_dup_1['id'] ]['archivePath'] !== $atts_by_id[ $att_dup_2['id'] ]['archivePath'], 'Duplicate-named uploads must have distinct archive paths.' );
	mcp_assert( count( $atts_by_id[ $att_shared['id'] ]['referencedBy'] ) >= 2, 'Shared attachment must record all referencing pages.' );
	foreach ( array( $att_shared, $att_dup_1, $att_dup_2 ) as $fixture ) {
		$packed = $zip->getFromName( $atts_by_id[ $fixture['id'] ]['archivePath'] );
		mcp_assert( $packed === $fixture['bytes'], 'Attachment bytes in ZIP must match original upload byte-for-byte.' );
	}

	// Verify secrets, tokens, emails, and excluded content never leak anywhere in text entries.
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$name = $zip->getNameIndex( $i );
		if ( ! str_starts_with( $name, 'attachments/' ) ) {
			$text = (string) $zip->getFromIndex( $i );
			mcp_assert( ! str_contains( $text, 'super-secret-token-361' ), "Secret token leaked into $name." );
			mcp_assert( ! str_contains( $text, 'admin@example.test' ), "Admin email leaked into $name." );
			mcp_assert( ! str_contains( $text, 'Policy Excluded Page' ), "Excluded page title leaked into $name." );
			mcp_assert( ! str_contains( $text, 'Deleted Trashed Page' ), "Trashed page leaked into $name." );
		}
	}
} finally {
	$zip->close();
	if ( file_exists( $tmp_zip ) ) {
		unlink( $tmp_zip );
	}
}

// 2b. Guard against accidentally importing this wp-mem portable export through the Notion ZIP importer.
$preview_err = mcp_denied(
	'preview-import',
	array(
		'filename'      => (string) $exported['filename'],
		'contentBase64' => (string) $exported['archiveBase64'],
	),
	400
);
mcp_assert(
	'wp_mem_wrong_archive_format' === ( $preview_err['code'] ?? '' )
	&& str_contains( (string) ( $preview_err['message'] ?? '' ), 'wp-mem-workspace-export' ),
	'preview-import must reject wp-mem portable export archives with clear format guidance.'
);
$import_err = mcp_denied(
	'import-content',
	array(
		'filename'      => (string) $exported['filename'],
		'contentBase64' => (string) $exported['archiveBase64'],
	),
	400
);
mcp_assert(
	'wp_mem_wrong_archive_format' === ( $import_err['code'] ?? '' ),
	'import-content must reject wp-mem portable export archives without creating standalone pages.'
);

// 3. Owner retrieves staged export via get-workspace-export.
$export_id = (string) $exported['exportId'];
$fetched   = mcp_call(
	'get-workspace-export',
	array(
		'exportId'             => $export_id,
		'includeArchiveBase64' => true,
	)
);
mcp_assert( $fetched['exportId'] === $export_id && $fetched['sha256'] === $exported['sha256'], 'Owner get-workspace-export must return matching staged archive.' );

// 4. Denied workflows: editor (member), reader (subscriber), and a different admin cannot initiate/retrieve/delete owner 1's export.
$editor = get_user_by( 'login', 'editor' );
$reader = get_user_by( 'login', 'reader' );
mcp_assert( $editor instanceof WP_User && $reader instanceof WP_User, 'Fixture member users must exist.' );

wp_set_current_user( $editor->ID );
mcp_denied( 'export-workspace', array(), 403 );
mcp_denied( 'get-workspace-export', array( 'exportId' => $export_id ), 403 );
mcp_denied( 'delete-workspace-export', array( 'exportId' => $export_id ), 403 );

wp_set_current_user( $reader->ID );
mcp_denied( 'export-workspace', array(), 403 );
mcp_denied( 'get-workspace-export', array( 'exportId' => $export_id ), 403 );

$other_admin_id = wp_insert_user(
	array(
		'user_login' => 'owner_other_361',
		'user_email' => 'owner_other_361@example.test',
		'user_pass'  => wp_generate_password( 20 ),
		'role'       => 'administrator',
	)
);
mcp_assert( ! is_wp_error( $other_admin_id ) && $other_admin_id > 0, 'Could not create second admin user.' );
wp_set_current_user( (int) $other_admin_id );
mcp_denied( 'get-workspace-export', array( 'exportId' => $export_id ), 403 );
mcp_denied( 'delete-workspace-export', array( 'exportId' => $export_id ), 403 );

// 5. Owner deletes staged export cleanly (and temp files are removed on disk).
wp_set_current_user( 1 );
$deleted = mcp_call( 'delete-workspace-export', array( 'exportId' => $export_id ) );
mcp_assert( true === ( $deleted['deleted'] ?? false ), 'Owner delete-workspace-export must delete staged files.' );
$deleted_again = mcp_call( 'delete-workspace-export', array( 'exportId' => $export_id ) );
mcp_assert( false === ( $deleted_again['deleted'] ?? true ), 'Second delete-workspace-export must be idempotent.' );
mcp_denied( 'get-workspace-export', array( 'exportId' => $export_id ), 404 );
mcp_denied( 'get-workspace-export', array( 'exportId' => '../invalid' ), 400 );

// 6. Missing attachment file produces an explicitly incomplete archive (cannot be mistaken for complete).
mcp_assert( file_exists( $att_dup_2['file'] ) && unlink( $att_dup_2['file'] ), 'Could not remove fixture attachment file to simulate missing asset.' );
$incomplete = mcp_call(
	'export-workspace',
	array(
		'includeDrafts'        => true,
		'includePrivate'       => true,
		'includeArchiveBase64' => true,
	)
);
mcp_assert( false === ( $incomplete['complete'] ?? true ) && 'incomplete' === ( $incomplete['status'] ?? '' ), 'Missing attachment must mark export incomplete.' );
mcp_assert( str_ends_with( (string) $incomplete['filename'], '-incomplete.zip' ), 'Incomplete export filename must end with -incomplete.zip.' );
mcp_assert( 1 === count( (array) ( $incomplete['missingFiles'] ?? array() ) ), 'Missing file must be reported explicitly.' );
mcp_assert( (int) $incomplete['missingFiles'][0]['attachmentId'] === $att_dup_2['id'], 'Missing file entry must identify the missing attachment.' );
mcp_assert( ! str_contains( (string) $incomplete['missingFiles'][0]['expectedPath'], ABSPATH ), 'Missing file expectedPath must never expose server ABSPATH.' );

$inc_tmp = tempnam( sys_get_temp_dir(), 'wpmem-361-inc-' );
file_put_contents( $inc_tmp, base64_decode( (string) $incomplete['archiveBase64'], true ) );
$inc_zip = new ZipArchive();
mcp_assert( true === $inc_zip->open( $inc_tmp ), 'Incomplete export must still be a readable ZIP.' );
try {
	$inc_manifest = json_decode( (string) $inc_zip->getFromName( 'manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
	$inc_index    = (string) $inc_zip->getFromName( 'index.html' );
	mcp_assert( false === $inc_manifest['complete'] && 'incomplete' === $inc_manifest['status'], 'Unpacked manifest must declare incomplete status.' );
	mcp_assert( str_contains( $inc_index, 'Incomplete archive' ), 'Unpacked index.html must display incomplete warning.' );
} finally {
	$inc_zip->close();
	if ( file_exists( $inc_tmp ) ) {
		unlink( $inc_tmp );
	}
}
mcp_call( 'delete-workspace-export', array( 'exportId' => (string) $incomplete['exportId'] ) );

// 7. Size limit handling reports truncation explicitly.
$tiny_limit = static fn() => 10;
add_filter( 'wp_mem_workspace_export_max_file_bytes', $tiny_limit );
$limited = mcp_call( 'export-workspace', array( 'includeDrafts' => true, 'includePrivate' => true ) );
remove_filter( 'wp_mem_workspace_export_max_file_bytes', $tiny_limit );
mcp_assert( false === ( $limited['complete'] ?? true ) && true === ( $limited['limits']['truncated'] ?? false ), 'Size limit must mark export truncated and incomplete.' );
mcp_assert( in_array( 'maxFileBytes', (array) ( $limited['limits']['reached'] ?? array() ), true ), 'Size limit must report maxFileBytes.' );
mcp_call( 'delete-workspace-export', array( 'exportId' => (string) $limited['exportId'] ) );

// 8. Interrupted generation cleans up working temporary files immediately.
$crash_hook = static function () {
	throw new RuntimeException( 'Simulated mid-export crash' );
};
add_action( 'wp_mem_workspace_export_before_finalize', $crash_hook );
$failed = wp_mem_workspace_export_generate();
remove_action( 'wp_mem_workspace_export_before_finalize', $crash_hook );
mcp_assert( is_wp_error( $failed ) && 'wp_mem_export_failed' === $failed->get_error_code(), 'Interrupted export must fail cleanly.' );
$tdir      = wp_mem_workspace_export_temp_dir();
$leftovers = is_string( $tdir ) && is_dir( $tdir ) ? array_values( array_diff( scandir( $tdir ), array( '.', '..' ) ) ) : array();
mcp_assert( empty( $leftovers ), 'Interrupted generation must leave zero temporary files behind.' );

mcp_feature( 361 );
