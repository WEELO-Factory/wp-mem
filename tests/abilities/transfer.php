<?php

defined( 'ABSPATH' ) || exit;

$tiny_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' );

/**
 * Build an in-memory ZIP archive as base64 using ZipArchive, cleaning up the builder file immediately.
 *
 * @param array<int, array{path:string, content:string, symlink?:bool}> $entries Archive entries.
 * @return string Base64-encoded ZIP bytes.
 */
$build_zip_b64 = static function ( array $entries ): string {
	$tmp = tempnam( sys_get_temp_dir(), 'wpmem-test-zip-' );
	mcp_assert( is_string( $tmp ) && '' !== $tmp, 'Could not allocate test ZIP temp file.' );
	$zip = new ZipArchive();
	try {
		mcp_assert( true === $zip->open( $tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE ), 'Could not open test ZipArchive.' );
		foreach ( $entries as $entry ) {
			$zip->addFromString( $entry['path'], $entry['content'] );
			if ( ! empty( $entry['symlink'] ) && method_exists( $zip, 'setExternalAttributesName' ) ) {
				$zip->setExternalAttributesName( $entry['path'], ZipArchive::OPSYS_UNIX, 0120777 << 16 );
			}
		}
		$zip->close();
		$bytes = file_get_contents( $tmp );
		mcp_assert( is_string( $bytes ) && '' !== $bytes, 'Built ZIP bytes are empty.' );
		return base64_encode( $bytes );
	} finally {
		if ( file_exists( $tmp ) ) {
			unlink( $tmp );
		}
	}
};

$snapshot_temp_files = static function (): array {
	$dir   = rtrim( get_temp_dir(), '/\\' );
	$items = is_dir( $dir ) ? scandir( $dir ) : array();
	if ( ! is_array( $items ) ) {
		return array();
	}
	return array_values(
		array_filter(
			$items,
			static fn( string $name ): bool => 1 === preg_match( '/^(?:notion-export|broken|binary|bad-utf8|limited)/i', $name )
		)
	);
};

$preview_ability = wp_get_ability( 'wp-mem/preview-import' );
mcp_assert( null !== $preview_ability, 'Verify preview-import uses POST (readonly === false) so large payloads stay out of GET URLs. preview-import ability must be registered.');
$preview_annotations = $preview_ability->get_meta_item( 'annotations' );
mcp_assert( false === ( $preview_annotations['readonly'] ?? true ), 'preview-import must not use GET URL transport.' );
mcp_assert( false === ( $preview_annotations['destructive'] ?? true ), 'preview-import must be non-destructive.' );
mcp_assert( true === ( $preview_annotations['idempotent'] ?? false ), 'preview-import must be idempotent.' );

// #70: Notion ZIP preview and import with nested pages, CSV, assets, links,
// unsafe entry protection, warnings, and temporary file cleanup.
wp_set_current_user( 1 );

$sample = json_decode( file_get_contents( __DIR__ . '/../support/notion-export.json' ), true, 32, JSON_THROW_ON_ERROR );
$csv_path = $sample[4]['path'];
$sample[1]['content'] .= "\n\n- Check @Plan\n- Keep [custom label](Alpha%2033333333333333333333333333333333.md)\n- Open @Work and @Item";
$sample[5]['content'] .= "\n\nCheck @Plan and December 1, 2026. Open @Work.";
$annotations = array(
	array( 'text' => '@Plan', 'page' => str_repeat( '3', 32 ) ),
	array( 'text' => '@Work', 'page' => str_repeat( '4', 32 ) ),
	array( 'text' => '@Item', 'page' => str_repeat( '5', 32 ) ),
	array( 'text' => 'December 1, 2026', 'date' => '2026-12-01' ),
);
$settings = array(
	'audience' => 'draft',
	'databases' => array(
		$csv_path => array(
			'fields' => array(
				'Status' => array( 'type' => 'status', 'options' => array( 'Ready', 'Done' ), 'default' => 'Ready', 'colors' => array( 'Done' => 'green' ), 'groups' => array( 'Ready' => 'Open' ) ),
				'Tags' => array( 'type' => 'tags', 'options' => array( 'A', 'B', 'C, D' ), 'values' => array( 'A, B' => array( 'A', 'B' ) ) ),
			),
			'view' => array( 'name' => 'Queue', 'layout' => 'board', 'groupBy' => 'Status', 'columns' => array( 'Status', 'Due' ) ),
			'description' => 'Work queue',
		),
	),
	'metadata' => array(
		str_repeat( '1', 32 ) => array( 'icon' => '📚', 'editedAt' => '2025-03-08', 'toggles' => array( 'Actions', 'Review' ) ),
		str_repeat( '2', 32 ) => array( 'mentions' => $annotations ),
		str_repeat( '5', 32 ) => array( 'mentions' => $annotations, 'icon' => '🗂️', 'editedAt' => '2026-02-14' ),
	),
);
$args = array( 'filename' => 'sample.zip', 'contentBase64' => $build_zip_b64( $sample ), 'notionOptions' => wp_json_encode( $settings ) );
$invalid = array( 'notionOptions' => '{"databases":{"missing.csv":{"fields":{"Owner":"person"}}}}' ) + $args;
mcp_denied( 'preview-import', $invalid, 400 );
mcp_denied( 'import-content', $invalid, 400 );
$private = mcp_call( 'preview-import', array( 'status' => 'private', 'notionOptions' => '{}' ) + $args );
mcp_assert( array( 'private' ) === array_values( array_unique( $private['report']['audience'] ) ), '#718 preview reflects a publisher requesting private status' );
$dry = mcp_call( 'preview-import', $args );
mcp_assert( 3 === $dry['totals']['pages'] && 1 === $dry['totals']['records'] && 'draft' === $dry['report']['audience']['databases'], '#701 #702 #718 preview' );
mcp_assert( ! array_intersect( array( 'missing_mention', 'excluded_mention' ), array_column( $dry['warnings'], 'code' ) ), '#716 selected record and database are confirmed mention targets' );
$done = mcp_call( 'import-content', $args );
mcp_assert( $dry['warnings'] === $done['warnings'] && $dry['totals'] === $done['totals'], '#701 Same warning counts and paths.' );
mcp_assert( $dry['warningCount'] === $done['warningCount'] && $dry['warningCount'] === array_sum( array_column( $dry['warnings'], 'count' ) ), '#701 total counts include grouped occurrences' );
$sample_ids = array_column( $done['pages'], 'id', 'title' );
$sample_db = (int) $done['databases'][0]['id'];
$details = mcp_call( 'get-database', array( 'databaseId' => $sample_db ) );
$sample_view = $details['database']['views'][0];
mcp_assert( 'Queue' === $sample_view['name'] && 'board' === $sample_view['layout'] && 'csv_6' === $sample_view['groupBy'] && 'csv_3' === $sample_view['sort'][0]['field'] && 'desc' === $sample_view['sort'][0]['direction'], '#707 view reloaded' );
$sample_row = (int) $details['records'][0]['id'];
$sample_fields = get_post_meta( $sample_row, '_wp_mem_fields', true );
mcp_assert( 'Sample user' === $sample_fields['csv_2'] && '2026-12-01' === $sample_fields['csv_3'] && 9500 === (int) $sample_fields['csv_4'] && array( 'A', 'B' ) === $sample_fields['csv_7'], '#703 #704 #705 native fields' );
$context = mcp_call( 'get-record-context', array( 'recordId' => $sample_row ) );
mcp_assert( '🗂️' === $context['record']['sourceIcon'] && '2026-02-14' === $context['record']['sourceEditedAt'], '#719 supplied record metadata survives a fresh read' );
mcp_assert( '€9,500.00' === wp_mem_transfer_format_database_csv_cell( get_post_meta( $sample_db, '_wp_mem_db_schema', true )[2], $sample_fields['csv_4'] ), '#704 keep the currency in a CSV export' );
$matching = mcp_call(
	'query-view',
	array(
		'databaseId' => $sample_db,
		'filters' => array(
			array( 'field' => 'csv_4', 'op' => 'gte', 'value' => 9499 ),
			array( 'field' => 'csv_3', 'op' => 'before', 'value' => '2026-12-02' ),
			array( 'field' => 'csv_7', 'op' => 'contains', 'value' => 'B' ),
		),
	)
);
mcp_assert( array( $sample_row ) === array_column( $matching['records'], 'id' ), '#704 #705 number, date and single tag operators' );
$updated = mcp_call(
	'update-record',
	array(
		'databaseId' => $sample_db,
		'recordId' => $sample_row,
		'revision' => $details['records'][0]['revision'],
		'fields' => array( 'csv_6' => 'Done' ),
	)
);
mcp_assert( 'Done' === $updated['record']['fields']['csv_6'], '#705 edit a status after import' );
$queue = mcp_call( 'query-view', array( 'databaseId' => $sample_db, 'viewId' => $sample_view['id'] ) );
$queue_lanes = array_column( $queue['projection']['lanes'], 'recordIds', 'key' );
mcp_assert( array( $sample_row ) === $queue_lanes['Done'], '#705 native board moves edited records to the new lane' );
$month = mcp_call( 'query-view', array( 'databaseId' => $sample_db, 'viewId' => 'view_calendar', 'month' => '2026-12' ) );
$dates = array_column( $month['projection']['days'], 'recordIds', 'date' );
mcp_assert( array( $sample_row ) === $dates['2026-12-01'], '#704 native calendar keeps the local day' );
$hub_doc = mcp_call( 'get-document', array( 'pageId' => $sample_ids['Hub'] ) );
mcp_assert( str_contains( $hub_doc['html'], 'wp-mem-callout' ) && str_contains( $hub_doc['html'], '<details' ) && str_contains( $hub_doc['html'], 'language-json' ), '#708 #709 #711 rendered blocks' );
mcp_assert( str_contains( get_post( $sample_row )->post_content, 'wp:wp-mem/callout' ), '#708 row body' );
mcp_assert( str_contains( get_post( $sample_ids['Zulu'] )->post_content, 'data-wp-mem-mention-kind="date"' ), '#716 explicit date only' );
mcp_assert( '📚' === get_post_meta( $sample_ids['Hub'], '_wp_mem_icon', true ), '#719 explicit icon' );
$citations = static fn() => mcp_call( 'get-backlinks', array( 'pageId' => $sample_ids['Alpha'] ) );
mcp_assert( array( 'Task', 'Zulu' ) === array_column( $citations()['backlinks'], 'title' ), '#713 #714 ordinary and record citations only' );
mcp_assert( empty( wp_mem_document_get_children( get_post( $sample_ids['Hub'] ) ) ) && array( 'Zulu', 'Alpha' ) === array_column( $hub_doc['children'], 'title' ), '#712 listed children omitted from the automatic list' );
$original_hub = get_post( $sample_ids['Hub'] )->post_content;
$extra_link = '<!-- wp:paragraph --><p>See <a href="' . esc_url( get_permalink( $sample_ids['Alpha'] ) ) . '">this citation</a></p><!-- /wp:paragraph -->';
wp_update_post( wp_slash( array( 'ID' => $sample_ids['Hub'], 'post_content' => $original_hub . $extra_link ) ) );
mcp_assert( 3 === $citations()['count'], '#713 child with an explicit citation counts once' );
wp_update_post( wp_slash( array( 'ID' => $sample_ids['Hub'], 'post_content' => $original_hub ) ) );
mcp_assert( 2 === $citations()['count'], '#713 remove the citation while keeping structural navigation' );
wp_update_post( array( 'ID' => $sample_ids['Alpha'], 'post_title' => 'Updated plan' ) );
$mentions = static fn( int $id ) => mcp_call( 'get-document', array( 'pageId' => $id ) )['html'];
$row_link = '#/read/' . $sample_row;
$db_link = '#/database/' . $sample_db;
$zulu_html = $mentions( $sample_ids['Zulu'] );
mcp_assert( str_contains( $zulu_html, $row_link ) && str_contains( $zulu_html, $db_link ), '#716 resolve the row and database to workspace links' );
mcp_assert( str_contains( $mentions( $sample_ids['Zulu'] ), 'Updated plan' ) && str_contains( $mentions( $sample_ids['Zulu'] ), 'custom label' ), '#716 native list mention follows renames while links keep their labels' );
$record_html = wp_mem_mentions_render_resolved_html( mcp_call( 'get-record', array( 'databaseId' => $sample_db, 'recordId' => $sample_row ) )['record']['content'] );
mcp_assert( str_contains( $record_html, 'Updated plan' ) && str_contains( $record_html, '2026-12-01' ), '#716 native record mentions and date' );
mcp_assert( str_contains( $record_html, $db_link ), '#716 record body links to the selected database' );
$grant_read = static function ( int $id ): void {
	wp_mem_sharing_save_grants(
		$id,
		array(
			array( 'id' => 'grt_import_' . $id, 'page_id' => $id, 'user_id' => 3, 'level' => 'view', 'granted_by' => 1, 'created_at' => time(), 'expires_at' => 0, 'revoked_at' => 0 ),
		)
	);
};
foreach ( array( 0, 3 ) as $viewer ) {
	wp_set_current_user( $viewer );
	mcp_assert( ! wp_mem_permissions_can_read_document( $sample_ids['Hub'], $viewer ) && ! wp_mem_record_has_parent_access( $sample_row, $viewer ), '#718 no implicit access to drafts or database' );
}
wp_set_current_user( 2 );
mcp_denied( 'get-document', array( 'pageId' => $sample_ids['Hub'] ), 403 );
mcp_denied( 'get-record', array( 'recordId' => $sample_row, 'databaseId' => $sample_db ), 403 );
mcp_assert( empty( mcp_call( 'get-database', array( 'databaseId' => $sample_db ) )['records'] ), '#718 editor sees definition but no draft records in workspace' );
mcp_assert( user_can( 2, 'edit_post', $sample_ids['Hub'] ) && wp_mem_record_has_parent_access( $sample_row, 2 ), '#718 WordPress editors retain role access' );
wp_set_current_user( 1 );
$grant_read( $sample_ids['Zulu'] );
wp_set_current_user( 3 );
$masked = $mentions( $sample_ids['Zulu'] );
mcp_assert( ! str_contains( $masked, 'Updated plan' ) && str_contains( $masked, 'Restricted page' ), '#716 mask inaccessible mention' );
mcp_assert( ! str_contains( $masked, 'Task' ) && ! str_contains( $masked, 'Jobs' ) && ! str_contains( $masked, $row_link ) && ! str_contains( $masked, $db_link ), '#716 no titles or links to inaccessible records or databases' );
wp_set_current_user( 1 );
$grant_read( $sample_db );
wp_set_current_user( 3 );
$db_only = $mentions( $sample_ids['Zulu'] );
mcp_assert( str_contains( $db_only, $db_link ) && ! str_contains( $db_only, $row_link ) && ! str_contains( $db_only, 'Task' ), '#716 a database grant alone cannot disclose a draft row' );
wp_set_current_user( 1 );
$grant_read( $sample_row );
wp_set_current_user( 3 );
mcp_assert( str_contains( $mentions( $sample_ids['Zulu'] ), $row_link ), '#716 show a record mention with both grants' );
wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $sample_db, array() );
wp_set_current_user( 3 );
$revoked = $mentions( $sample_ids['Zulu'] );
mcp_assert( ! str_contains( $revoked, $row_link ) && ! str_contains( $revoked, 'Task' ) && ! str_contains( $revoked, $db_link ), '#716 revoking the parent hides the record mention' );
wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $sample_row, array() );
wp_mem_sharing_save_grants( $sample_ids['Zulu'], array() );
$grant_read( $sample_ids['Alpha'] );
wp_set_current_user( 3 );
mcp_assert( 0 === $citations()['count'], '#714 target only' );
wp_set_current_user( 1 );
$grant_read( $sample_row );
wp_set_current_user( 3 );
mcp_assert( 0 === $citations()['count'], '#714 missing database access' );
wp_set_current_user( 1 );
$grant_read( $sample_db );
wp_set_current_user( 3 );
mcp_assert( array( 'Task' ) === array_column( $citations()['backlinks'], 'title' ), '#714 parent and row grant' );
wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $sample_db, array() );
wp_set_current_user( 3 );
mcp_assert( 0 === $citations()['count'] && empty( $citations()['backlinks'] ), '#714 revocation removes the link, title and count' );
wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $sample_row, array() );
wp_mem_sharing_save_grants( $sample_ids['Alpha'], array() );
wp_trash_post( $sample_row );
mcp_assert( 1 === $citations()['count'], '#714 no trashed record' );
wp_untrash_post( $sample_row );
mcp_assert( 2 === $citations()['count'], '#714 restored record' );
wp_update_post( array( 'ID' => $sample_row, 'post_content' => 'No citation' ) );
mcp_assert( 1 === $citations()['count'], '#714 edited record' );
wp_set_current_user( 3 );
mcp_denied( 'preview-import', $args, 403 );
mcp_denied( 'import-content', $args, 403 );
mcp_denied( 'get-backlinks', array( 'pageId' => $sample_ids['Alpha'] ), 403 );
wp_set_current_user( 1 );

$media_args = array(
	'filename' => 'review.zip',
	'contentBase64' => $build_zip_b64(
		array(
			array( 'path' => 'Notes.md', 'content' => '# Notes' . "\n\n![Shared](shared.png)" ),
			array( 'path' => 'Other.md', 'content' => '# Other' . "\n\n![Shared](shared.png)" ),
			array( 'path' => 'shared.png', 'content' => $tiny_png ),
			array( 'path' => 'orphan.png', 'content' => $tiny_png ),
		)
	),
	'notionOptions' => wp_json_encode( array( 'roots' => array( 'Notes.md', 'Other.md' ) ) ),
);
$planned = mcp_call( 'preview-import', $media_args );
$created = mcp_call( 'import-content', $media_args );
mcp_assert( 2 === $planned['totals']['attachments'] && $planned['totals'] === $created['totals'] && ! $created['warnings'], '#720 keeping all roots includes shared and unreferenced attachments' );
foreach ( $created['assets'] as $file ) {
	mcp_assert( 0 === (int) get_post( $file['id'] )->post_parent, '#558 ambiguous or unowned attachments stay unassigned' );
}

$folder     = 'Project Hub 1234567890abcdef1234567890abcdef';
$child_path = $folder . '/Design Spec aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md';
$db_path    = $folder . '/Sprint Tasks bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.csv';
$asset_path = $folder . '/diagram-70.png';

$project_zip_b64 = $build_zip_b64(
	array(
		array(
			'path'    => $folder . '.md',
			'content' => implode(
				"\n",
				array(
					'# Project Hub',
					'',
					'Welcome to the workspace migration.',
					'',
					'See [Design Spec](' . str_replace( ' ', '%20', $child_path ) . ') and [Sprint Tasks](' . str_replace( ' ', '%20', $db_path ) . ').',
					'',
					'Also check [Missing guide](missing-guide.md).',
					'',
					'![System diagram](' . str_replace( ' ', '%20', $asset_path ) . ')',
				)
			),
		),
		array(
			'path'    => $child_path,
			'content' => "# Design Spec\n\nDetailed architecture notes for the child page.\n",
		),
		array(
			'path'    => $db_path,
			'content' => "Task,Points,Done\nShip importer,5,true\nVerify links,3,false\n",
		),
		array(
			'path'    => $asset_path,
			'content' => $tiny_png,
		),
		array(
			'path'    => '../escape.md',
			'content' => "# Escaped Page\n\nMust never be imported.\n",
		),
		array(
			'path'    => 'symlink-escape.md',
			'content' => '/etc/passwd',
			'symlink' => true,
		),
		array(
			'path'    => 'runner.sh',
			'content' => "#!/bin/sh\necho blocked\n",
		),
	)
);

$posts_before = count( get_posts( array( 'post_type' => array( 'page', 'wp_mem_db', 'wp_mem_record', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1 ) ) );
$tmp_before   = $snapshot_temp_files();

$zip_preview = mcp_call(
	'preview-import',
	array(
		'filename'      => 'notion-export.zip',
		'contentBase64' => $project_zip_b64,
	)
);

mcp_assert( 'zip' === $zip_preview['kind'], 'ZIP preview should report kind zip.' );
mcp_assert( 2 === count( $zip_preview['pages'] ), 'ZIP preview should list 2 safe Markdown pages.' );
mcp_assert( 1 === count( $zip_preview['databases'] ), 'ZIP preview should list 1 CSV database.' );
mcp_assert( 1 === count( $zip_preview['assets'] ), 'ZIP preview should list 1 verified PNG asset.' );
mcp_assert( true === $zip_preview['canUploadFiles'], 'Admin can upload ZIP attachments.' );
mcp_assert( null === $zip_preview['pages'][0]['parentPath'], 'Root ZIP page has null parentPath.' );
mcp_assert( $folder . '.md' === $zip_preview['pages'][1]['parentPath'], 'Nested ZIP page parentPath resolves to parent page.' );

$preview_warning_codes = array_column( $zip_preview['warnings'], 'code' );
mcp_assert( in_array( 'unsafe_path', $preview_warning_codes, true ), 'ZIP preview must warn on traversal/symlink entries.' );
mcp_assert( in_array( 'unsupported_file', $preview_warning_codes, true ), 'ZIP preview must warn on unsupported files.' );
mcp_assert( in_array( 'missing_target', $preview_warning_codes, true ), 'ZIP preview must warn on unresolved links.' );

$posts_after_preview = count( get_posts( array( 'post_type' => array( 'page', 'wp_mem_db', 'wp_mem_record', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1 ) ) );
mcp_assert( $posts_before === $posts_after_preview, 'ZIP preview must not persist any posts or attachments.' );
mcp_assert( $tmp_before === $snapshot_temp_files(), 'ZIP preview must clean up temporary upload files.' );

$import_parent = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Migration Root',
		'post_status' => 'private',
		'post_author' => 1,
	)
);

$zip_import = mcp_call(
	'import-content',
	array(
		'filename'      => 'notion-export.zip',
		'contentBase64' => $project_zip_b64,
		'parentId'      => $import_parent,
	)
);

mcp_assert( 'zip' === $zip_import['kind'], 'ZIP import should report kind zip.' );
mcp_assert( 2 === count( $zip_import['pages'] ), 'ZIP import should create 2 pages.' );
mcp_assert( 1 === count( $zip_import['databases'] ), 'ZIP import should create 1 database.' );
mcp_assert( 1 === count( $zip_import['assets'] ), 'ZIP import should sideload 1 verified PNG.' );
mcp_assert( 2 === $zip_import['databases'][0]['importedCount'], 'ZIP CSV database should import both rows.' );
mcp_assert( 0 === $zip_import['databases'][0]['rejectedCount'], 'ZIP CSV database should reject 0 rows.' );
mcp_assert( $tmp_before === $snapshot_temp_files(), 'ZIP import must clean up temporary upload files.' );

foreach ( $zip_import['pages'] as $imported_page ) {
	$credit = mcp_call( 'get-document', array( 'pageId' => $imported_page['id'] ) );
	mcp_assert( get_current_user_id() === $credit['ownerId'], '#20 an imported page credits the importing account' );
}
$hub_page   = $zip_import['pages'][0];
$child_page = $zip_import['pages'][1];
$zip_db     = $zip_import['databases'][0];
$zip_asset  = $zip_import['assets'][0];

mcp_assert( $import_parent === $hub_page['parentId'], 'Top-level ZIP page must nest under requested parentId.' );
mcp_assert( $hub_page['id'] === $child_page['parentId'], 'Child ZIP page must nest under parent ZIP page.' );

$hub_post   = get_post( $hub_page['id'] );
$child_post = get_post( $child_page['id'] );
mcp_assert( $hub_post instanceof WP_Post && 'draft' === $hub_post->post_status, 'Imported ZIP pages default to private draft status.' );
mcp_assert( $child_post instanceof WP_Post && (int) $child_post->post_parent === $hub_page['id'], 'Child page hierarchy must persist.' );
mcp_assert( str_contains( $hub_post->post_content, '#/read/' . $child_page['id'] ), 'Internal page link must be rewritten to workspace URL.' );
mcp_assert( str_contains( $hub_post->post_content, '#/database/' . $zip_db['id'] ), 'Internal database link must be rewritten to workspace URL.' );
mcp_assert( str_contains( $hub_post->post_content, $zip_asset['url'] ), 'Image link must be rewritten to sideloaded attachment URL.' );

$escaped_posts = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'title' => 'Escaped Page', 'numberposts' => 5 ) );
mcp_assert( empty( $escaped_posts ), 'Traversal entry must never be imported.' );

$import_warning_codes = array_column( $zip_import['warnings'], 'code' );
mcp_assert( in_array( 'unsafe_path', $import_warning_codes, true ), 'ZIP import must report unsafe_path warning.' );
mcp_assert( in_array( 'unsupported_file', $import_warning_codes, true ), 'ZIP import must report unsupported_file warning.' );
mcp_assert( in_array( 'missing_target', $import_warning_codes, true ), 'ZIP import must report missing_target warning.' );

// Malformed ZIP, local path / URL filenames, and non-base64 ZIP must fail cleanly without leaking temp files.
mcp_denied( 'preview-import', array( 'filename' => 'broken.zip', 'contentBase64' => base64_encode( 'not-a-zip-archive' ) ), 400 );
mcp_assert( $tmp_before === $snapshot_temp_files(), 'Failed ZIP preview must still clean up temporary files.' );
mcp_denied( 'preview-import', array( 'filename' => 'raw.zip', 'content' => 'PK...' ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'bad-b64.zip', 'contentBase64' => '%%%not-base64%%%' ), 400 );
mcp_denied( 'preview-import', array( 'filename' => '../etc/passwd.zip', 'contentBase64' => $project_zip_b64 ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'https://example.com/export.zip', 'contentBase64' => $project_zip_b64 ), 400 );

$limited_user_id = wp_insert_user(
	array(
		'user_login' => 'limited_importer',
		'user_pass'  => 'TestPass!12345',
		'user_email' => 'limited_importer@example.test',
		'role'       => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $limited_user_id ) && $limited_user_id > 0, 'User with edit_pages but without upload_files imports ZIP pages while skipping attachments with warning. Created limited importer user.');
$limited_user = new WP_User( $limited_user_id );
$limited_user->add_cap( 'edit_pages' );
wp_set_current_user( $limited_user_id );

$limited = mcp_call( 'preview-import', $media_args );
$skipped = mcp_call( 'import-content', $media_args );
mcp_assert( ! $limited['canUploadFiles'] && ! $limited['assets'] && 0 === $limited['totals']['attachments'] && $limited['totals'] === $skipped['totals'], '#701 preview counts only permitted files' );
mcp_assert( $limited['warnings'] === $skipped['warnings'] && array( 'upload_permission_denied', 'upload_permission_denied' ) === array_column( $limited['warnings'], 'code' ), '#701 one permission warning per skipped attachment' );

$limited_zip = mcp_call(
	'import-content',
	array(
		'filename'      => 'limited.zip',
		'contentBase64' => $project_zip_b64,
	)
);
mcp_assert( 2 === count( $limited_zip['pages'] ), 'User with edit_pages can import ZIP pages.' );
mcp_assert( 0 === count( $limited_zip['assets'] ), 'User without upload_files cannot sideload ZIP assets.' );
mcp_assert(
	in_array( 'upload_permission_denied', array_column( $limited_zip['warnings'], 'code' ), true ),
	'Missing upload_files capability must be reported in warnings.'
);

// stripped-ID companion folders, _all.csv duplicate, task row Markdown files,
// leading title H1 alongside secondary H1, internal links, and PNG + PDF assets.
wp_set_current_user( 1 );
$tiny_pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n170\n%%EOF\n";

$atlas_zip_b64 = $build_zip_b64(
	array(
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md',
			'content' => "# WMQA19 Atlas\n\nProject briefing and decisions\n\n# Release plan\n\n[Atlas Tasks](WMQA19%20Atlas/Atlas%20Tasks%20feed0000000000000000000000000006.csv)\n\n[WMQA19 Review](WMQA19%20Atlas/WMQA19%20Review%20feed0000000000000000000000000004.md)",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006.csv',
			'content' => "\xEF\xBB\xBFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006_all.csv',
			'content' => "\xEF\xBB\xBFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md',
			'content' => "# WMQA19 Review\n\nAtlas launch review and open questions.\n\n[WMQA19 Schedule](WMQA19%20Review/WMQA19%20Schedule%20feed0000000000000000000000000005.md)",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links feed0000000000000000000000000001.md',
			'content' => "# Verify links\n\nStatus: Not started\nStatus 1: Not started",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Check permissions feed0000000000000000000000000002.md',
			'content' => "# Check permissions\n\nStatus: Not started\nStatus 1: Not started",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule feed0000000000000000000000000005.md',
			'content' => "# WMQA19 Schedule\n\nMilestones and links\n\n![atlas.png](WMQA19%20Schedule/atlas.png)\n\n[brief.pdf](WMQA19%20Schedule/brief.pdf)",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/atlas.png',
			'content' => $tiny_png,
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/brief.pdf',
			'content' => $tiny_pdf,
		),
	)
);

$atlas_preview = mcp_call(
	'preview-import',
	array(
		'filename'      => 'atlas.zip',
		'contentBase64' => $atlas_zip_b64,
	)
);
mcp_assert( 3 === count( $atlas_preview['pages'] ), 'Real Notion Markdown & CSV export layout (QA #70): Private & Shared wrapper,. Atlas preview must list exactly 3 nested pages.');
mcp_assert( 1 === count( $atlas_preview['databases'] ), 'Atlas preview must deduplicate _all.csv into 1 database.' );
mcp_assert( 2 === $atlas_preview['databases'][0]['rowCount'], 'Atlas preview database reports 2 task rows.' );
mcp_assert( 2 === count( $atlas_preview['assets'] ), 'Atlas preview lists both PNG and PDF assets.' );
mcp_assert( empty( $atlas_preview['warnings'] ), 'Clean Atlas Notion export previews with zero warnings.' );
mcp_assert( null === $atlas_preview['pages'][0]['parentPath'], 'Atlas root page has null parentPath.' );
mcp_assert( 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md' === $atlas_preview['pages'][1]['parentPath'], 'Review nests under Atlas in preview.' );
mcp_assert( 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md' === $atlas_preview['pages'][2]['parentPath'], 'Schedule nests under Review in preview.' );

$atlas_import = mcp_call(
	'import-content',
	array(
		'filename'      => 'atlas.zip',
		'contentBase64' => $atlas_zip_b64,
	)
);
mcp_assert( 3 === count( $atlas_import['pages'] ), 'Atlas import creates exactly 3 pages without duplicating task rows.' );
mcp_assert( 1 === count( $atlas_import['databases'] ), 'Atlas import creates exactly 1 database.' );
mcp_assert( 2 === $atlas_import['databases'][0]['importedCount'], 'Atlas Tasks database imports both rows.' );
mcp_assert( 2 === count( $atlas_import['assets'] ), 'Atlas import sideloads both PNG and PDF assets.' );
mcp_assert( empty( $atlas_import['warnings'] ), 'Clean Atlas Notion export imports with zero warnings.' );

$atlas_pages_by_title = array_column( $atlas_import['pages'], null, 'title' );
$atlas_id             = (int) $atlas_pages_by_title['WMQA19 Atlas']['id'];
$review_id            = (int) $atlas_pages_by_title['WMQA19 Review']['id'];
$schedule_id          = (int) $atlas_pages_by_title['WMQA19 Schedule']['id'];
$atlas_db_id          = (int) $atlas_import['databases'][0]['id'];

mcp_assert( 0 === (int) get_post( $atlas_id )->post_parent, 'WMQA19 Atlas has parent 0.' );
mcp_assert( $atlas_id === (int) get_post( $review_id )->post_parent, 'WMQA19 Review nests under WMQA19 Atlas.' );
mcp_assert( $review_id === (int) get_post( $schedule_id )->post_parent, 'WMQA19 Schedule nests under WMQA19 Review.' );
mcp_assert( $atlas_id === (int) get_post( $atlas_db_id )->post_parent, 'Atlas Tasks database nests under WMQA19 Atlas.' );

$atlas_body    = (string) get_post( $atlas_id )->post_content;
$review_body   = (string) get_post( $review_id )->post_content;
$schedule_body = (string) get_post( $schedule_id )->post_content;
mcp_assert( ! str_contains( $atlas_body, '>WMQA19 Atlas</h1>' ), 'Atlas body omits duplicated title heading.' );
mcp_assert( str_contains( $atlas_body, '>Release plan</h1>' ), 'Atlas body preserves secondary H1 heading.' );
mcp_assert( str_contains( $atlas_body, '#/database/' . $atlas_db_id ), 'Atlas links to Atlas Tasks database.' );
mcp_assert( str_contains( $atlas_body, '#/read/' . $review_id ), 'Atlas links to WMQA19 Review.' );
mcp_assert( ! str_contains( $review_body, '>WMQA19 Review</h1>' ), 'Review body omits duplicated title heading.' );
mcp_assert( str_contains( $review_body, '#/read/' . $schedule_id ), 'Review links to WMQA19 Schedule.' );
mcp_assert( ! str_contains( $schedule_body, '>WMQA19 Schedule</h1>' ), 'Schedule body omits duplicated title heading.' );

foreach ( $atlas_import['assets'] as $asset ) {
	mcp_assert( $schedule_id === (int) get_post( (int) $asset['id'] )->post_parent, 'Atlas asset attaches to WMQA19 Schedule.' );
	mcp_assert( str_contains( $schedule_body, $asset['url'] ), 'Schedule body references sideloaded asset URL.' );
}

$atlas_db_read = mcp_call( 'get-database', array( 'databaseId' => $atlas_db_id ) );
$atlas_records = array_column( $atlas_db_read['records'], 'title' );
sort( $atlas_records );
mcp_assert( array( 'Check permissions', 'Verify links' ) === $atlas_records, 'Atlas Tasks contains both task records.' );

// consistently in preview-import and import-content, rewrites the link from the record,
// preserves supported grandchild page nesting, isolates _all.csv aliases and missing row parents,
// and denies unauthorized accounts and record parentId destinations.
$row_child_path      = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links/Instructions.md';
$row_grandchild_path = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links/Instructions/Checklist.md';
$missing_row_child   = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Deleted row/Orphan.md';
$atlas_row_child_b64 = $build_zip_b64(
	array(
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md',
			'content' => "# WMQA19 Atlas\n\nProject briefing.\n\n[Atlas Tasks](WMQA19%20Atlas/Atlas%20Tasks%20feed0000000000000000000000000006.csv)\n\n[WMQA19 Review](WMQA19%20Atlas/WMQA19%20Review%20feed0000000000000000000000000004.md)",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006.csv',
			'content' => "\xEF\xBB\xBFName,Status,Status 1\r\nCheck permissions,Not started,Not started",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006_all.csv',
			'content' => "\xEF\xBB\xBFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md',
			'content' => "# WMQA19 Review\n\nReview notes.\n",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links feed0000000000000000000000000001.md',
			'content' => "# Verify links\n\nStatus: Not started\nStatus 1: Not started\n\nFollow [Instructions](Verify%20links/Instructions.md) before marking complete.\n",
		),
		array(
			'path'    => $row_child_path,
			'content' => "# Instructions\n\nConfirm every internal link opens in the workspace.\n\nSee [Checklist](Instructions/Checklist.md) and [All Tasks](../../Atlas%20Tasks%20feed0000000000000000000000000006_all.csv).\n",
		),
		array(
			'path'    => $row_grandchild_path,
			'content' => "# Checklist\n\nVerify links across pages.\n",
		),
		array(
			'path'    => $missing_row_child,
			'content' => "# Orphan\n\nParent row does not exist in CSV.\n",
		),
		array(
			'path'    => 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Check permissions feed0000000000000000000000000002.md',
			'content' => "# Check permissions\n\nStatus: Not started\nStatus 1: Not started",
		),
	)
);

$rc_preview = mcp_call(
	'preview-import',
	array(
		'filename'      => 'atlas-row-child.zip',
		'contentBase64' => $atlas_row_child_b64,
	)
);
mcp_assert( 5 === count( $rc_preview['pages'] ), '#412: Child page nested under a database record reports path-specific unsupported_parent. #412 preview lists 5 standalone pages without duplicating task rows.');
mcp_assert( 1 === count( $rc_preview['databases'] ), '#412 preview deduplicates _all.csv into 1 database.' );
$rc_preview_by_path = array_column( $rc_preview['pages'], null, 'path' );
mcp_assert( null === $rc_preview_by_path[ $row_child_path ]['parentPath'], '#412 row child parentPath is null in preview.' );
mcp_assert( $row_child_path === $rc_preview_by_path[ $row_grandchild_path ]['parentPath'], '#412 supported grandchild keeps parentPath to Instructions.' );
mcp_assert( null === $rc_preview_by_path[ $missing_row_child ]['parentPath'], '#412 missing-parent child parentPath is null.' );

$rc_preview_warnings_by_path = array_column( $rc_preview['warnings'], null, 'path' );
mcp_assert( 2 === count( $rc_preview['warnings'] ), '#412 preview reports exactly 2 hierarchy warnings (unsupported_parent + missing_parent).' );
mcp_assert(
	'unsupported_parent' === ( $rc_preview_warnings_by_path[ $row_child_path ]['code'] ?? '' )
	&& str_contains( (string) ( $rc_preview_warnings_by_path[ $row_child_path ]['message'] ?? '' ), 'Verify links' )
	&& str_contains( (string) ( $rc_preview_warnings_by_path[ $row_child_path ]['message'] ?? '' ), 'Atlas Tasks' ),
	'#412 preview reports unsupported_parent with source path, record title, and database title.'
);
mcp_assert(
	'missing_parent' === ( $rc_preview_warnings_by_path[ $missing_row_child ]['code'] ?? '' ),
	'#412 preview reports missing_parent for missing row folder.'
);

$rc_import = mcp_call(
	'import-content',
	array(
		'filename'      => 'atlas-row-child.zip',
		'contentBase64' => $atlas_row_child_b64,
	)
);
mcp_assert( $rc_preview['warnings'] === $rc_import['warnings'], '#412 import-content warnings match preview-import identically.' );
mcp_assert( 5 === count( $rc_import['pages'] ), '#412 import-content creates 5 pages without duplicating rows.' );

$rc_pages_by_path = array_column( $rc_import['pages'], null, 'path' );
$rc_atlas_id      = (int) $rc_pages_by_path['Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md']['id'];
$rc_review_id     = (int) $rc_pages_by_path['Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md']['id'];
$rc_inst_id       = (int) $rc_pages_by_path[ $row_child_path ]['id'];
$rc_check_id      = (int) $rc_pages_by_path[ $row_grandchild_path ]['id'];
$rc_orphan_id     = (int) $rc_pages_by_path[ $missing_row_child ]['id'];
$rc_db_id         = (int) $rc_import['databases'][0]['id'];

mcp_assert( 0 === (int) get_post( $rc_atlas_id )->post_parent, '#412 Atlas root stays top-level.' );
mcp_assert( $rc_atlas_id === (int) get_post( $rc_review_id )->post_parent, '#412 Review nests under Atlas.' );
mcp_assert( 0 === (int) get_post( $rc_inst_id )->post_parent, '#412 row child Instructions stays top-level instead of attaching to non-page record.' );
mcp_assert( $rc_inst_id === (int) get_post( $rc_check_id )->post_parent, '#412 grandchild Checklist preserves its real parent Instructions.' );
mcp_assert( 0 === (int) get_post( $rc_orphan_id )->post_parent, '#412 missing-parent Orphan stays top-level.' );

$rc_db_read     = mcp_call( 'get-database', array( 'databaseId' => $rc_db_id ) );
$rc_verify_recs = array_values( array_filter( $rc_db_read['records'], static fn( $r ) => 'Verify links' === ( $r['title'] ?? '' ) ) );
mcp_assert( 1 === count( $rc_verify_recs ), '#412 Verify links record imported once from _all.csv.' );
$rc_verify_id = (int) $rc_verify_recs[0]['id'];
mcp_denied( 'get-document', array( 'pageId' => $rc_verify_id ), 403 );
$rc_verify_doc = mcp_call( 'get-record', array( 'databaseId' => $rc_db_id, 'recordId' => $rc_verify_id ) );
mcp_assert( str_contains( (string) ( $rc_verify_doc['record']['content'] ?? $rc_verify_doc['record']['searchText'] ?? '' ), '#/read/' . $rc_inst_id ) || str_contains( wp_json_encode( $rc_verify_doc ), '#/read/' . $rc_inst_id ), '#412 Verify links record opens Instructions via rewritten workspace link.' );

$rc_inst_doc = mcp_call( 'get-document', array( 'pageId' => $rc_inst_id ) );
mcp_assert( 0 === (int) $rc_inst_doc['parentId'], '#412 get-document reports parentId 0 for Instructions.' );
mcp_assert( str_contains( (string) $rc_inst_doc['html'], '#/read/' . $rc_check_id ), '#412 Instructions links to Checklist.' );
mcp_assert( str_contains( (string) $rc_inst_doc['html'], '#/database/' . $rc_db_id ), '#412 Instructions links to _all.csv database.' );
$rc_check_doc = mcp_call( 'get-document', array( 'pageId' => $rc_check_id ) );
mcp_assert( $rc_inst_id === (int) $rc_check_doc['parentId'], '#412 get-document reports Instructions as parent of Checklist.' );

mcp_denied(
	'import-content',
	array(
		'filename'      => 'atlas-row-child.zip',
		'contentBase64' => $atlas_row_child_b64,
		'parentId'      => $rc_verify_id,
	),
	403
);

$posts_before_denied_412 = count( get_posts( array( 'post_type' => array( 'page', 'wp_mem_db', 'wp_mem_record' ), 'post_status' => 'any', 'numberposts' => -1 ) ) );
wp_set_current_user( 3 );
mcp_denied( 'preview-import', array( 'filename' => 'atlas-row-child.zip', 'contentBase64' => $atlas_row_child_b64 ), 403 );
mcp_denied( 'import-content', array( 'filename' => 'atlas-row-child.zip', 'contentBase64' => $atlas_row_child_b64 ), 403 );
wp_set_current_user( 1 );
$posts_after_denied_412 = count( get_posts( array( 'post_type' => array( 'page', 'wp_mem_db', 'wp_mem_record' ), 'post_status' => 'any', 'numberposts' => -1 ) ) );
mcp_assert( $posts_before_denied_412 === $posts_after_denied_412, '#412 denied subscriber import creates zero posts.' );

$siblings_zip_b64 = $build_zip_b64(
	array(
		array(
			'path'    => 'Notes 11111111111111111111111111111111.md',
			'content' => "# Notes\n\nAlpha notes.\n",
		),
		array(
			'path'    => 'Notes 22222222222222222222222222222222.md',
			'content' => "# Notes\n\nBeta notes.\n",
		),
		array(
			'path'    => 'Index 33333333333333333333333333333333.md',
			'content' => "# Index\n\n- [Alpha](Notes%2011111111111111111111111111111111.md)\n- [Beta](Notes%2022222222222222222222222222222222.md)\n- [Docs](https://wordpress.org/documentation/)\n",
		),
	)
);
$siblings_import = mcp_call(
	'import-content',
	array(
		'filename'      => 'siblings.zip',
		'contentBase64' => $siblings_zip_b64,
	)
);
mcp_assert( 3 === count( $siblings_import['pages'] ) && empty( $siblings_import['warnings'] ), 'Same-name sibling pages import cleanly.' );
$siblings_by_path = array_column( $siblings_import['pages'], null, 'path' );
$notes_a_id       = (int) $siblings_by_path['Notes 11111111111111111111111111111111.md']['id'];
$notes_b_id       = (int) $siblings_by_path['Notes 22222222222222222222222222222222.md']['id'];
$index_body       = (string) get_post( (int) $siblings_by_path['Index 33333333333333333333333333333333.md']['id'] )->post_content;
mcp_assert( $notes_a_id !== $notes_b_id, 'Same-name siblings receive distinct page IDs.' );
mcp_assert( str_contains( $index_body, '#/read/' . $notes_a_id ) && str_contains( $index_body, '#/read/' . $notes_b_id ), 'Links resolve to each distinct same-name sibling.' );
mcp_assert( str_contains( $index_body, 'https://wordpress.org/documentation/' ), 'External URLs remain unchanged.' );

// #558 & #566: Root-level ZIP assets stay in protected private storage (never public uploads),
// infer single-referrer ownership, never fall back to a public parent, fail closed when private
// storage is unavailable, and ZIP page/record titles and block content preserve backslashes.
wp_set_current_user( 1 );
$sec_zip_b64 = $build_zip_b64(
	array(
		array(
			'path'    => 'Notes.md',
			'content' => "# C:\\notes\n\nPath is C:\\notes and inline `C:\\notes\\file.txt`.\n\n- [ ] Check C:\\notes\\draft\n\n![Secret](secret.png)\n\n![Angle [1]](<angle(1) secret.png>)\n",
		),
		array(
			'path'    => 'SharedA.md',
			'content' => "# Shared A\n\n![Shared](shared.png)\n",
		),
		array(
			'path'    => 'SharedB.md',
			'content' => "# Shared B\n\n![Shared](shared.png)\n",
		),
		array(
			'path'    => 'Tracker.csv',
			'content' => "Task,Status\nCheck C:\\notes,Open\n",
		),
		array(
			'path'    => 'Tracker/Check Cnotes.md',
			'content' => "# Check C:\\notes\n\nStatus: Open\n\nInspect C:\\notes\\row.txt and ![Bug](../bug.png)\n",
		),
		array(
			'path'    => 'secret.png',
			'content' => $tiny_png,
		),
		array(
			'path'    => 'angle(1) secret.png',
			'content' => $tiny_png,
		),
		array(
			'path'    => 'shared.png',
			'content' => $tiny_png,
		),
		array(
			'path'    => 'orphan.png',
			'content' => $tiny_png,
		),
		array(
			'path'    => 'bug.png',
			'content' => $tiny_png,
		),
	)
);

$sec_import = mcp_call(
	'import-content',
	array(
		'filename'      => 'private-root-assets.zip',
		'contentBase64' => $sec_zip_b64,
	)
);
mcp_assert( 5 === count( $sec_import['assets'] ), '#558 all five root-level ZIP assets sideload cleanly.' );

$sec_pages  = array_column( $sec_import['pages'], null, 'path' );
$sec_assets = array_column( $sec_import['assets'], null, 'path' );
$notes_id   = (int) $sec_pages['Notes.md']['id'];
$tracker_id = (int) $sec_import['databases'][0]['id'];
$tracker_db = mcp_call( 'get-database', array( 'databaseId' => $tracker_id ) );
$bug_rec_id = (int) $tracker_db['records'][0]['id'];

// #566: Backslashes survive wp_insert_post() and wp_update_post() for pages, checklists, and records.
$notes_post = get_post( $notes_id );
mcp_assert( $notes_post instanceof WP_Post && 'C:\\notes' === $notes_post->post_title, '#566 ZIP page title preserves backslashes.' );
mcp_assert( str_contains( (string) $notes_post->post_content, 'Path is C:\\notes' ), '#566 ZIP page paragraph preserves backslashes.' );
mcp_assert( str_contains( (string) $notes_post->post_content, '<code>C:\\notes\\file.txt</code>' ), '#566 ZIP inline code preserves backslashes.' );
$notes_doc = mcp_call( 'get-document', array( 'pageId' => $notes_id ) );
mcp_assert( 'C:\\notes' === $notes_doc['title'] && str_contains( (string) $notes_doc['html'], 'C:\\notes\\draft' ), '#566 get-document exposes preserved backslashes in title and checklist.' );
$bug_rec_post = get_post( $bug_rec_id );
mcp_assert( $bug_rec_post instanceof WP_Post && 'Check C:\\notes' === $bug_rec_post->post_title, '#566 ZIP database record title preserves backslashes.' );
mcp_assert( str_contains( (string) $bug_rec_post->post_content, 'C:\\notes\\row.txt' ), '#566 ZIP record companion Markdown preserves backslashes.' );

// #558: Ownership and private storage checks on root-level assets (single-referrer, record-referrer, multi-referrer, unreferenced).
$secret_att_id = (int) $sec_assets['secret.png']['id'];
$angle_att_id  = (int) $sec_assets['angle(1) secret.png']['id'];
$bug_att_id    = (int) $sec_assets['bug.png']['id'];
$shared_att_id = (int) $sec_assets['shared.png']['id'];
$orphan_att_id = (int) $sec_assets['orphan.png']['id'];

mcp_assert( $notes_id === (int) get_post( $secret_att_id )->post_parent, '#558 single-referrer root asset attaches to Notes.md.' );
mcp_assert( $notes_id === (int) get_post( $angle_att_id )->post_parent, '#558 angle-bracket/parenthesized/nested-label root asset attaches to Notes.md.' );
mcp_assert( $bug_rec_id === (int) get_post( $bug_att_id )->post_parent, '#558 single-referrer record asset attaches to wp_mem_record.' );
mcp_assert( 0 === (int) get_post( $shared_att_id )->post_parent, '#558 multi-referrer root asset stays unattached.' );
mcp_assert( 0 === (int) get_post( $orphan_att_id )->post_parent, '#558 unreferenced root asset stays unattached.' );

foreach ( array( 'secret.png', 'angle(1) secret.png', 'bug.png', 'shared.png', 'orphan.png' ) as $asset_key ) {
	$att_id  = (int) $sec_assets[ $asset_key ]['id'];
	$att_url = (string) $sec_assets[ $asset_key ]['url'];
	mcp_assert( str_contains( $att_url, 'wp_mem_media=' . $att_id ), "#558 {$asset_key} returns protected media URL." );
	mcp_assert( ! str_contains( $att_url, '/wp-content/uploads/' ), "#558 {$asset_key} never returns public uploads URL." );
	mcp_assert( wp_mem_media_is_private_stored( $att_id ), "#558 {$asset_key} bytes are stored in private media storage." );
	$anon_delivery = wp_mem_media_prepare_delivery( $att_id, array( 'userId' => 0 ) );
	mcp_assert( empty( $anon_delivery['ok'] ) && 401 === (int) $anon_delivery['status'], "#558 signed-out request to {$asset_key} is denied with 401." );
	$sub_delivery = wp_mem_media_prepare_delivery( $att_id, array( 'userId' => 3 ) );
	mcp_assert( empty( $sub_delivery['ok'] ) && 403 === (int) $sub_delivery['status'], "#558 unauthorized subscriber request to {$asset_key} is denied with 403." );
	$owner_delivery = wp_mem_media_prepare_delivery( $att_id, array( 'userId' => 1 ) );
	mcp_assert( ! empty( $owner_delivery['ok'] ) && 200 === (int) $owner_delivery['status'], "#558 importing user can read {$asset_key} with 200." );
	$media_meta = mcp_call( 'get-media', array( 'attachmentId' => $att_id ) );
	mcp_assert( 'protected' === $media_meta['storage'] && ! empty( $media_meta['isPrivate'] ) && empty( $media_meta['publiclyRetrievable'] ), "#558 get-media reports protected storage for {$asset_key}." );
}

// Subscriber cannot inspect protected ZIP assets via get-media, and sharing Notes.md grants
// read delivery for secret.png (owned by Notes.md) without exposing orphan.png.
wp_set_current_user( 3 );
mcp_denied( 'get-media', array( 'attachmentId' => $secret_att_id ), 403 );
mcp_denied( 'get-media', array( 'attachmentId' => $orphan_att_id ), 403 );
wp_set_current_user( 1 );
$notes_share_link = mcp_call( 'create-share-link', array( 'pageId' => $notes_id, 'level' => 'view' ) );
parse_str( (string) wp_parse_url( (string) $notes_share_link['url'], PHP_URL_QUERY ), $notes_share_query );
wp_set_current_user( 3 );
mcp_call( 'redeem-share-token', array( 'type' => 'link', 'token' => (string) ( $notes_share_query['wp_mem_share'] ?? '' ), 'pageId' => $notes_id ) );
$shared_secret_delivery = wp_mem_media_prepare_delivery( $secret_att_id, array( 'userId' => 3 ) );
$shared_orphan_delivery = wp_mem_media_prepare_delivery( $orphan_att_id, array( 'userId' => 3 ) );
mcp_assert( ! empty( $shared_secret_delivery['ok'] ) && 200 === (int) $shared_secret_delivery['status'], '#558 shared page viewer can load asset owned by Notes.md.' );
mcp_assert( empty( $shared_orphan_delivery['ok'] ) && 403 === (int) $shared_orphan_delivery['status'], '#558 unowned orphan.png stays forbidden to shared page viewer.' );
wp_set_current_user( 1 );

// #558: Importing under a published public parentId must still keep root/unowned ZIP assets private.
$public_import_parent = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_title'    => 'Public ZIP Destination',
		'post_status'   => 'publish',
		'wp_mem_public' => true,
		'post_author'   => 1,
	)
);
mcp_assert( 'publish' === get_post_status( $public_import_parent ), '#558 public parent fixture must actually be published.' );
$pub_parent_import = mcp_call(
	'import-content',
	array(
		'filename'      => 'public-parent-assets.zip',
		'contentBase64' => $sec_zip_b64,
		'parentId'      => $public_import_parent,
	)
);
$pub_parent_assets = array_column( $pub_parent_import['assets'], null, 'path' );
foreach ( array( 'secret.png', 'orphan.png' ) as $asset_key ) {
	$att_id = (int) $pub_parent_assets[ $asset_key ]['id'];
	mcp_assert( $public_import_parent !== (int) get_post( $att_id )->post_parent, "#558 {$asset_key} must not attach to a public parentId." );
	mcp_assert( wp_mem_media_is_private_stored( $att_id ), "#558 {$asset_key} under public parentId remains privately stored." );
	$anon = wp_mem_media_prepare_delivery( $att_id, array( 'userId' => 0 ) );
	mcp_assert( empty( $anon['ok'] ) && 401 === (int) $anon['status'], "#558 {$asset_key} under public parentId denies signed-out access." );
}

// #558: Self-hosted ZIP import fails closed (never falls back to public uploads) when private storage is unavailable.
$orphan_only_b64 = $build_zip_b64(
	array(
		array( 'path' => 'Notes.md', 'content' => "# Notes\n\n![Orphan](secret-fail.png)\n" ),
		array( 'path' => 'secret-fail.png', 'content' => $tiny_png ),
		array( 'path' => 'unreferenced-fail.png', 'content' => $tiny_png ),
	)
);
$uploads_dir = wp_get_upload_dir();
add_filter( 'wp_mem_private_media_dir', '__return_empty_string', 999 );
try {
	$fail_closed_import = mcp_call(
		'import-content',
		array(
			'filename'      => 'fail-closed.zip',
			'contentBase64' => $orphan_only_b64,
		)
	);
} finally {
	remove_filter( 'wp_mem_private_media_dir', '__return_empty_string', 999 );
}
mcp_assert( empty( $fail_closed_import['assets'] ), '#558 unavailable private storage fails closed with zero sideloaded ZIP assets.' );
mcp_assert(
	2 === count( array_filter( $fail_closed_import['warnings'], static fn( $w ) => 'asset_upload_failed' === ( $w['code'] ?? '' ) ) ),
	'#558 unavailable private storage reports asset_upload_failed for both owned and unowned ZIP assets.'
);
$public_files_after = ! empty( $uploads_dir['path'] ) && is_dir( $uploads_dir['path'] )
	? glob( $uploads_dir['path'] . '/*fail*.png' )
	: array();
mcp_assert( empty( $public_files_after ), '#558 fail-closed ZIP import writes zero bytes into public uploads.' );

wp_set_current_user( 3 );
mcp_denied( 'preview-import', array( 'filename' => 'atlas.zip', 'contentBase64' => $atlas_zip_b64 ), 403 );
mcp_denied( 'import-content', array( 'filename' => 'atlas.zip', 'contentBase64' => $atlas_zip_b64 ), 403 );

mcp_feature( 70 );

// #71: Markdown and plain-text preview and import, safe private defaults,
// binary/unsupported rejections, and unauthorized parent denials.
wp_set_current_user( 1 );

$md_content = implode(
	"\n",
	array(
		'# Release Notes',
		'',
		'## Highlights',
		'',
		'Built **fast** and *portable* imports with `wp-mem`.',
		'',
		'Read [WordPress Docs](https://wordpress.org/documentation/) and avoid [Unsafe](javascript:alert(1)).',
		'',
		'- First milestone',
		'- Second milestone',
	)
);

$md_preview = mcp_call(
	'preview-import',
	array(
		'filename' => 'release-notes.md',
		'content'  => $md_content,
	)
);
mcp_assert( 'markdown' === $md_preview['kind'], 'Markdown preview reports kind markdown.' );
mcp_assert( 'Release Notes' === $md_preview['title'], 'Markdown preview extracts H1 title.' );
mcp_assert( str_contains( $md_preview['previewHtml'], 'Highlights' ), 'Markdown preview renders headings.' );
mcp_assert( str_contains( $md_preview['previewHtml'], 'https://wordpress.org/documentation/' ), 'Markdown preview preserves safe links.' );
mcp_assert( ! str_contains( $md_preview['previewHtml'], 'javascript:' ), 'Markdown preview strips unsafe link schemes.' );

$md_import = mcp_call(
	'import-content',
	array(
		'filename' => 'release-notes.md',
		'content'  => $md_content,
		'title'    => 'Q4 Release Notes',
		'parentId' => $import_parent,
		'status'   => 'private',
	)
);
mcp_assert( 'markdown' === $md_import['kind'], 'Markdown import reports kind markdown.' );
mcp_assert( 'Q4 Release Notes' === $md_import['page']['title'], 'Explicit title override persists.' );
mcp_assert( 'private' === $md_import['page']['status'], 'Publisher can request private import status.' );
$md_post = get_post( $md_import['page']['id'] );
mcp_assert( $md_post instanceof WP_Post && 'private' === $md_post->post_status, 'Persisted Markdown page status is private.' );
mcp_assert( (int) $md_post->post_parent === $import_parent, 'Persisted Markdown page nests under parentId.' );
mcp_assert( str_contains( $md_post->post_content, '<strong>fast</strong>' ), 'Persisted Markdown keeps bold markup.' );
mcp_assert( str_contains( $md_post->post_content, 'https://wordpress.org/documentation/' ), 'Persisted Markdown keeps safe links.' );
mcp_assert( ! str_contains( $md_post->post_content, 'javascript:' ), 'Persisted Markdown strips unsafe URLs.' );

// Regression #551: Markdown preview and import strip protocol-relative and backslash links/images while keeping safe URLs.
$md_551 = implode(
	"\n",
	array(
		'# Import URL Safety',
		'',
		'Visit [Payroll](//evil.example), [Backslash](/\\evil.example/phish), [Mixed](\\\\/evil.example/phish), and [Double](\\\\\\\\evil.example/phish).',
		'',
		'![ProtoImg](//evil.example/x.png)',
		'',
		'Inline ![BackslashImg](/\\evil.example/y.png) and [Safe Path](/docs/guide) plus [WordPress](https://wordpress.org/documentation/).',
	)
);
$preview_551 = mcp_call(
	'preview-import',
	array(
		'filename' => 'url-safety-551.md',
		'content'  => $md_551,
	)
);
mcp_assert( ! str_contains( $preview_551['previewHtml'], 'evil.example' ), '#551 preview-import strips protocol-relative and backslash links and images.' );
mcp_assert( str_contains( $preview_551['previewHtml'], 'Payroll' ) && str_contains( $preview_551['previewHtml'], 'ProtoImg' ), '#551 preview-import preserves visible text when stripping unsafe URLs.' );
mcp_assert( str_contains( $preview_551['previewHtml'], 'href="/docs/guide"' ) && str_contains( $preview_551['previewHtml'], 'href="https://wordpress.org/documentation/"' ), '#551 preview-import preserves safe root-relative and HTTPS links.' );
mcp_assert( in_array( 'unsafe_url', array_column( $preview_551['warnings'], 'code' ), true ), '#551 preview-import reports unsafe_url warning.' );

$import_551 = mcp_call(
	'import-content',
	array(
		'filename' => 'url-safety-551.md',
		'content'  => $md_551,
	)
);
$post_551 = get_post( $import_551['page']['id'] );
mcp_assert( $post_551 instanceof WP_Post && ! str_contains( $post_551->post_content, 'evil.example' ), '#551 import-content persists content without protocol-relative or backslash URLs.' );
mcp_assert( str_contains( $post_551->post_content, 'href="/docs/guide"' ) && str_contains( $post_551->post_content, 'href="https://wordpress.org/documentation/"' ), '#551 import-content preserves safe links.' );
mcp_assert( in_array( 'unsafe_url', array_column( $import_551['warnings'], 'code' ), true ), '#551 import-content reports unsafe_url warning.' );

$clean_export_551 = wp_mem_transfer_sanitize_export_html( '<p><a href="//evil.example">Proto</a> <a href="/\\evil.example">Slash</a> <a href="tel:+15551234567">Call</a> <img src="//evil.example/x.png" alt="Img" /> <img src="mailto:team@example.org" alt="MailImg" /> <a href="/docs/guide">Safe</a></p>' );
mcp_assert( ! str_contains( $clean_export_551, 'evil.example' ) && ! str_contains( $clean_export_551, 'tel:+15551234567' ) && ! str_contains( $clean_export_551, 'mailto:team@example.org' ) && str_contains( $clean_export_551, 'href="/docs/guide"' ), '#551 export/preview HTML sanitizer strips protocol-relative, backslash, tel:, and image mailto: URLs directly.' );

// combined emphasis, nested lists, task lists (wp-mem/checklist), GFM tables, and warns on unsupported syntax.
$mixed_md = implode(
	"\n",
	array(
		'# Mixed Spec',
		'',
		'Keep snake_case_identifier and foo__bar__baz literal while rendering [**Bold Link**](https://example.org/spec), ***bold italic***, **bold *inner* text**, and ~~legacy~~.',
		'',
		'- Parent item',
		'  - Nested child item',
		'    1. Deep ordered child',
		'',
		'- [ ] Open task with **bold**',
		'- [x] Completed task with snake_case_value',
		'',
		'| Column | Details |',
		'| :--- | ---: |',
		'| **Row 1** | Pipe a \\| b |',
		'',
		'<div class="raw-note">Literal HTML block</div>',
		'',
		'$$',
		'E = mc^2',
		'$$',
		'',
		'[^fn1]: Footnote explanation text',
	)
);

$mixed_preview = mcp_call(
	'preview-import',
	array(
		'filename' => 'mixed-spec.md',
		'content'  => $mixed_md,
	)
);
mcp_assert( 'Mixed Spec' === $mixed_preview['title'], 'QA #71 regression: mixed Markdown preserves intraword underscores, formatted link labels,. Mixed Markdown preview extracts H1 title.');
mcp_assert( ( $mixed_preview['warningCount'] ?? 0 ) >= 3, 'Mixed Markdown preview reports warnings for raw HTML, math, and footnote.' );
mcp_assert( str_contains( $mixed_preview['previewHtml'], 'snake_case_identifier' ), 'Preview keeps snake_case_identifier literal.' );
mcp_assert( ! str_contains( $mixed_preview['previewHtml'], '<em>case</em>' ), 'Preview does not italicize intraword underscores.' );
mcp_assert( str_contains( $mixed_preview['previewHtml'], '<a href="https://example.org/spec"><strong>Bold Link</strong></a>' ), 'Preview renders formatted link label.' );
mcp_assert( str_contains( $mixed_preview['previewHtml'], '<table' ) && str_contains( $mixed_preview['previewHtml'], 'Pipe a | b' ), 'Preview renders GFM table with escaped pipe.' );
mcp_assert( str_contains( $mixed_preview['previewHtml'], 'type="checkbox"' ), 'Preview renders checklist items.' );

$mixed_mcp_import = mcp_call(
	'import-content',
	array(
		'filename' => 'mixed-spec.md',
		'content'  => $mixed_md,
	)
);
mcp_assert( ( $mixed_mcp_import['warningCount'] ?? 0 ) === $mixed_preview['warningCount'], 'Mixed Markdown import warningCount matches preview.' );

$rest_md_req = new WP_REST_Request( 'POST', '/wp-mem/v1/transfer/import' );
$rest_md_req->set_header( 'Content-Type', 'application/json' );
$rest_md_req->set_body(
	wp_json_encode(
		array(
			'filename' => 'mixed-spec.md',
			'content'  => $mixed_md,
		)
	)
);
$rest_md_res = rest_do_request( $rest_md_req );
mcp_assert( 200 === $rest_md_res->get_status(), 'REST Markdown import succeeds.' );
$rest_md_id = (int) $rest_md_res->get_data()['page']['id'];
$mcp_md_id  = (int) $mixed_mcp_import['page']['id'];

$mcp_blocks  = mcp_call( 'get-document-blocks', array( 'pageId' => $mcp_md_id ) );
$rest_blocks = mcp_call( 'get-document-blocks', array( 'pageId' => $rest_md_id ) );
$normalize_block_tree = static function ( array $blocks ) use ( &$normalize_block_tree ): array {
	$out = array();
	foreach ( $blocks as $b ) {
		if ( ! is_array( $b ) || empty( $b['blockName'] ) ) {
			continue;
		}
		$attrs = isset( $b['attrs'] ) && is_array( $b['attrs'] ) ? $b['attrs'] : array();
		unset( $attrs['wpMemBlockId'] );
		$out[] = array(
			'blockName'   => $b['blockName'],
			'attrs'       => $attrs,
			'innerHTML'   => trim( (string) ( $b['innerHTML'] ?? '' ) ),
			'innerBlocks' => $normalize_block_tree( $b['innerBlocks'] ?? array() ),
		);
	}
	return $out;
};
$mcp_source  = (string) get_post( $mcp_md_id )->post_content;
$rest_source = (string) get_post( $rest_md_id )->post_content;
mcp_assert(
	$normalize_block_tree( parse_blocks( $mcp_source ) ) === $normalize_block_tree( parse_blocks( $rest_source ) ),
	'REST and MCP Markdown imports produce identical block trees.'
);
mcp_assert(
	array_column( $mcp_blocks['blocks'], 'blockName' ) === array_column( $rest_blocks['blocks'], 'blockName' ),
	'get-document-blocks reports identical block lists for REST and MCP imports.'
);

$parsed_mixed = array_values( array_filter( parse_blocks( $mcp_source ), static fn( $b ) => ! empty( $b['blockName'] ) ) );
$mixed_names  = array_column( $parsed_mixed, 'blockName' );
mcp_assert( in_array( 'core/list', $mixed_names, true ), 'Mixed Markdown creates core/list.' );
mcp_assert( in_array( 'wp-mem/checklist', $mixed_names, true ), 'Mixed Markdown creates wp-mem/checklist for task items.' );
mcp_assert( in_array( 'core/table', $mixed_names, true ), 'Mixed Markdown creates core/table for GFM table.' );

$list_block = array_values( array_filter( $parsed_mixed, static fn( $b ) => 'core/list' === $b['blockName'] ) )[0];
mcp_assert( 'core/list-item' === ( $list_block['innerBlocks'][0]['blockName'] ?? '' ), 'Parent list item uses core/list-item.' );
mcp_assert( 'core/list' === ( $list_block['innerBlocks'][0]['innerBlocks'][0]['blockName'] ?? '' ), 'Nested child list sits inside parent core/list-item.' );
mcp_assert(
	true === ( $list_block['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['ordered'] ?? false ),
	'Deep ordered nested list preserves ordered hierarchy.'
);

$checklist_block = array_values( array_filter( $parsed_mixed, static fn( $b ) => 'wp-mem/checklist' === $b['blockName'] ) )[0];
mcp_assert( 2 === count( $checklist_block['attrs']['items'] ?? array() ), 'Checklist preserves both task items.' );
mcp_assert( false === ( $checklist_block['attrs']['items'][0]['checked'] ?? true ), 'Unchecked task preserves checked=false.' );
mcp_assert( true === ( $checklist_block['attrs']['items'][1]['checked'] ?? false ), 'Checked task preserves checked=true.' );
mcp_assert( str_contains( $checklist_block['attrs']['items'][1]['text'] ?? '', 'snake_case_value' ), 'Checklist item keeps snake_case_value literal.' );
mcp_assert( str_contains( $mcp_source, 'snake_case_identifier' ) && ! str_contains( $mcp_source, '<em>case</em>' ), 'Persisted blocks keep snake_case_identifier literal.' );
mcp_assert( str_contains( $mcp_source, '<a href="https://example.org/spec"><strong>Bold Link</strong></a>' ), 'Persisted blocks preserve bold link label.' );
mcp_assert( str_contains( $mcp_source, '<strong><em>bold italic</em></strong>' ) || str_contains( $mcp_source, '<em><strong>bold italic</strong></em>' ), 'Persisted blocks preserve combined bold+italic.' );
mcp_assert( str_contains( $mcp_source, '<s>legacy</s>' ), 'Persisted blocks preserve strikethrough.' );
mcp_assert( str_contains( $mcp_source, 'Pipe a | b' ), 'Persisted table unescapes escaped pipe cleanly.' );
mcp_assert( str_contains( $mcp_source, '&lt;div class=&quot;raw-note&quot;&gt;' ), 'Unsupported raw HTML is escaped literally.' );

$page_count_before_reject = count( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) );
mcp_denied( 'import-content', array( 'filename' => 'bad.pdf', 'content' => '%PDF-1.4' ), 400 );
wp_set_current_user( 3 );
mcp_denied( 'import-content', array( 'filename' => 'denied.md', 'content' => '# Should Not Create' ), 403 );
wp_set_current_user( 1 );
$page_count_after_reject = count( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) );
mcp_assert( $page_count_before_reject === $page_count_after_reject, 'Invalid files and denied import requests create zero pages.' );

$txt_content = "# Not a heading\nLine two with <b>literal tags</b>.\n\nCompare 5 < 10 & 20 > 15 cleanly.\n";
$txt_import  = mcp_call(
	'import-content',
	array(
		'filename' => 'standup_notes.txt',
		'content'  => $txt_content,
	)
);
mcp_assert( 'text' === $txt_import['kind'], 'Plain text import reports kind text.' );
mcp_assert( 'draft' === $txt_import['page']['status'], 'Plain text import defaults to draft.' );
$txt_post = get_post( $txt_import['page']['id'] );
mcp_assert( $txt_post instanceof WP_Post && str_contains( $txt_post->post_content, '# Not a heading' ), 'Plain text keeps literal hash.' );
mcp_assert( str_contains( $txt_post->post_content, '&lt;b&gt;literal tags&lt;/b&gt;' ), 'Plain text escapes literal HTML tags.' );
mcp_assert( ! str_contains( $txt_post->post_content, '<b>literal tags</b>' ), 'Plain text never turns literal tags into HTML.' );

mcp_denied( 'preview-import', array( 'filename' => 'payload.exe', 'content' => 'MZfake' ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'binary.txt', 'contentBase64' => base64_encode( "A\x00BC" ) ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'bad-utf8.md', 'contentBase64' => base64_encode( "\xFF\xFEinvalid" ) ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'oversize.txt', 'content' => str_repeat( 'a', WP_MEM_TRANSFER_MAX_TEXT_BYTES + 16 ) ), 413 );
mcp_denied( 'preview-import', array( 'filename' => 'both.md', 'content' => '# Hi', 'contentBase64' => base64_encode( '# Hi' ) ), 400 );
mcp_denied( 'import-content', array( 'filename' => 'public.md', 'content' => '# Nope', 'status' => 'publish' ), 400 );
mcp_denied( 'import-content', array( 'filename' => '/etc/passwd.txt', 'content' => 'x' ), 400 );
mcp_assert( $tmp_before === $snapshot_temp_files(), 'Rejected binary/UTF-8 base64 uploads must clean up temporary files.' );

wp_set_current_user( 0 );
mcp_denied( 'preview-import', array( 'filename' => 'anon.md', 'content' => '# No' ), 401 );
mcp_denied( 'list-trash', array(), 401 );

wp_set_current_user( 3 );
mcp_denied( 'preview-import', array( 'filename' => 'note.md', 'content' => '# No' ), 403 );
mcp_denied( 'import-content', array( 'filename' => 'note.md', 'content' => '# No' ), 403 );

wp_set_current_user( $limited_user_id );
mcp_denied(
	'import-content',
	array(
		'filename' => 'child.md',
		'content'  => '# Unauthorized Child',
		'parentId' => $import_parent,
	),
	403
);

wp_set_current_user( 1 );
$trashed_parent = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Trashed Parent',
		'post_status' => 'draft',
		'post_author' => 1,
	)
);
wp_trash_post( $trashed_parent );
mcp_denied(
	'import-content',
	array(
		'filename' => 'under-trash.md',
		'content'  => '# Nope',
		'parentId' => $trashed_parent,
	),
	403
);

mcp_feature( 71 );

// #72: CSV preview without mutation, validated columnTypes overrides,
// database creation, accepted/rejected rows, and error details.
wp_set_current_user( 1 );

$csv_content = implode(
	"\n",
	array(
		'Task,Points,Due Date,Shipped,Code,Amount',
		'"Fix, login",5,2026-05-01,true,001,120',
		'"Say ""hello""",8,2026-05-15,false,002,not-a-number',
		'Ship docs,3,2026-06-01,yes,003,45.5',
	)
);

$dbs_before = count( get_posts( array( 'post_type' => 'wp_mem_db', 'post_status' => 'any', 'numberposts' => -1 ) ) );

$csv_preview = mcp_call(
	'preview-import',
	array(
		'filename' => 'sprint_tracker.csv',
		'content'  => $csv_content,
	)
);
mcp_assert( 'csv' === $csv_preview['kind'], 'CSV preview reports kind csv.' );
mcp_assert( 3 === $csv_preview['totalRows'], 'CSV preview reports 3 data rows.' );
mcp_assert( 'text' === $csv_preview['inferredTypes']['Task'], 'Task inferred as text.' );
mcp_assert( 'number' === $csv_preview['inferredTypes']['Points'], 'Points inferred as number.' );
mcp_assert( 'date' === $csv_preview['inferredTypes']['Due Date'], 'Due Date inferred as date.' );
mcp_assert( 'boolean' === $csv_preview['inferredTypes']['Shipped'], 'Shipped inferred as boolean.' );
mcp_assert( 'number' === $csv_preview['inferredTypes']['Code'], 'Code inferred as number.' );
mcp_assert( 'text' === $csv_preview['inferredTypes']['Amount'], 'Amount with invalid number inferred as text.' );

$csv_override_preview = mcp_call(
	'preview-import',
	array(
		'filename'    => 'sprint_tracker.csv',
		'content'     => $csv_content,
		'columnTypes' => array(
			'Code'   => 'text',
			'Amount' => 'number',
		),
	)
);
mcp_assert( 'text' === $csv_override_preview['columnTypes']['Code'], 'Override keeps Code as text.' );
mcp_assert( 'number' === $csv_override_preview['columnTypes']['Amount'], 'Override sets Amount to number.' );
mcp_assert( 'date' === $csv_override_preview['columnTypes']['Due Date'], 'Unspecified columns retain inferred types.' );
mcp_assert( 1 === count( $csv_override_preview['errors'] ), 'Preview reports 1 cell error for invalid number.' );
mcp_assert( 3 === $csv_override_preview['errors'][0]['row'] && 'Amount' === $csv_override_preview['errors'][0]['column'], 'Preview error identifies Row 3 Amount.' );

$dbs_after_preview = count( get_posts( array( 'post_type' => 'wp_mem_db', 'post_status' => 'any', 'numberposts' => -1 ) ) );
mcp_assert( $dbs_before === $dbs_after_preview, 'CSV preview must not create a database.' );

mcp_denied(
	'import-content',
	array(
		'filename'    => 'sprint_tracker.csv',
		'content'     => $csv_content,
		'columnTypes' => array( 'NonExistent' => 'text' ),
	),
	400
);
mcp_denied(
	'import-content',
	array(
		'filename'    => 'sprint_tracker.csv',
		'content'     => $csv_content,
		'columnTypes' => array( 'Code' => 'bogus_type' ),
	),
	400
);
mcp_denied(
	'import-content',
	array(
		'filename'    => 'note.md',
		'content'     => '# Hello',
		'columnTypes' => array( 'Code' => 'text' ),
	),
	400
);

$csv_import = mcp_call(
	'import-content',
	array(
		'filename'    => 'sprint_tracker.csv',
		'content'     => $csv_content,
		'title'       => 'Sprint Tracker',
		'columnTypes' => array(
			'Code'   => 'text',
			'Amount' => 'number',
		),
	)
);

mcp_assert( 'csv' === $csv_import['kind'], 'CSV import reports kind csv.' );
mcp_assert( 'Sprint Tracker' === $csv_import['database']['title'], 'CSV database title matches override.' );
mcp_assert( 'text' === $csv_import['database']['schema']['Code'], 'Stored schema preserves Code as text.' );
mcp_assert( 'number' === $csv_import['database']['schema']['Amount'], 'Stored schema preserves Amount as number.' );
mcp_assert( 'date' === $csv_import['database']['schema']['Due Date'], 'Stored schema retains inferred date type.' );
mcp_assert( 2 === $csv_import['importedCount'], 'CSV import accepts 2 valid rows.' );
mcp_assert( 1 === $csv_import['rejectedCount'], 'CSV import rejects 1 invalid row.' );
mcp_assert( 1 === count( $csv_import['errors'] ), 'CSV import returns rejection detail.' );
mcp_assert( 3 === $csv_import['errors'][0]['row'] && 'Amount' === $csv_import['errors'][0]['column'] && 'not-a-number' === $csv_import['errors'][0]['value'], 'CSV rejection detail identifies bad cell.' );
mcp_assert( '001' === $csv_import['records'][0]['fields']['Code'], 'Text override preserves leading zeros.' );
mcp_assert( 5 === $csv_import['records'][0]['fields']['Points'], 'Number field stored as integer.' );
mcp_assert( true === $csv_import['records'][0]['fields']['Shipped'], 'Boolean field stored as boolean.' );

$csv_db_id = $csv_import['database']['id'];
$stored_schema = get_post_meta( $csv_db_id, '_wp_mem_db_schema', true );
$schema_by_name = is_array( $stored_schema ) ? array_column( $stored_schema, 'type', 'name' ) : array();
mcp_assert( 'text' === ( $schema_by_name['Code'] ?? '' ) && 'number' === ( $schema_by_name['Amount'] ?? '' ), 'Persisted database meta schema reflects overrides.' );

// in title and text, preservation warnings, and >10 conversion errors reported in full.
$qa72_rows = array(
	'Code,Item,Notes,Flag',
	'"001","Alpha' . "\n" . '<v1> & ""q""","Line 1' . "\n" . '<b>tag</b> & 日本語",yes',
	'"1.50","Beta <draft>","Plain & clean",no',
);
for ( $err_i = 1; $err_i <= 12; $err_i++ ) {
	$qa72_rows[] = '"bad-' . $err_i . '","Invalid ' . $err_i . '","note",true';
}
$qa72_csv = implode( "\n", $qa72_rows );

$qa72_preview = mcp_call(
	'preview-import',
	array(
		'filename'    => 'qa72-codes.csv',
		'content'     => $qa72_csv,
		'columnTypes' => array(
			'Code' => 'number',
			'Flag' => 'boolean',
		),
	)
);
mcp_assert( 12 === ( $qa72_preview['errorCount'] ?? 0 ) && 12 === count( $qa72_preview['errors'] ), 'QA #72 regression: typed first column (no duplicate on export), literal angle brackets & quoted newlines. CSV preview reports all 12 invalid rows without silent truncation.');
mcp_assert( 4 === $qa72_preview['errors'][0]['row'] && 15 === $qa72_preview['errors'][11]['row'], 'CSV preview reports exact source row numbers for all 12 errors.' );
mcp_assert( ( $qa72_preview['warningCount'] ?? 0 ) >= 4, 'CSV preview warns before import when number/boolean types normalize literal values (001, 1.50, yes, no).' );
mcp_assert( in_array( 'value_not_preserved', array_column( $qa72_preview['warnings'], 'code' ), true ), 'Preservation warning uses value_not_preserved code.' );

$qa72_import = mcp_call(
	'import-content',
	array(
		'filename'    => 'qa72-codes.csv',
		'content'     => $qa72_csv,
		'title'       => 'QA72 Numeric First Col',
		'columnTypes' => array(
			'Code' => 'number',
			'Flag' => 'boolean',
		),
	)
);
mcp_assert( 2 === $qa72_import['importedCount'] && 12 === $qa72_import['rejectedCount'], 'Typed first column imports 2 valid rows and rejects 12 invalid rows.' );
mcp_assert( 12 === ( $qa72_import['errorCount'] ?? 0 ), 'CSV import reports full errorCount.' );
mcp_assert( '' !== ( $qa72_import['database']['titleFieldId'] ?? '' ), 'Numeric first column records unambiguous titleFieldId.' );

$qa72_export = mcp_call( 'export-database', array( 'databaseId' => $qa72_import['database']['id'] ) );
mcp_assert( array( 'Code', 'Item', 'Notes', 'Flag' ) === $qa72_export['columns'], 'Export numeric-first-column CSV back: Code must appear ONCE (no duplicate header), and multiline/literal text must survive. Typed first column exports once without duplicating Code header.');
$qa72_fp = fopen( 'php://temp', 'r+' );
fwrite( $qa72_fp, $qa72_export['content'] );
rewind( $qa72_fp );
$qa72_parsed = array();
while ( false !== ( $row = fgetcsv( $qa72_fp, 0, ',', '"', '' ) ) ) {
	$qa72_parsed[] = $row;
}
fclose( $qa72_fp );
mcp_assert( array( 'Code', 'Item', 'Notes', 'Flag' ) === $qa72_parsed[0], 'Independent CSV parse matches unique headers.' );
$qa72_by_code = array();
foreach ( array_slice( $qa72_parsed, 1 ) as $r ) {
	$qa72_by_code[ $r[0] ] = $r;
}
mcp_assert( isset( $qa72_by_code['1'] ), 'Numeric code 001 stored as 1 under number mapping.' );
mcp_assert( "Alpha\n<v1> & \"q\"" === $qa72_by_code['1'][1], 'Quoted newline, <v1>, ampersand, and quotes survive in text column.' );
mcp_assert( "Line 1\n<b>tag</b> & 日本語" === $qa72_by_code['1'][2], 'Quoted newline, literal <b>tag</b>, ampersand, and Unicode survive.' );
mcp_assert( 'true' === $qa72_by_code['1'][3], 'Boolean yes exports as true.' );

$qa72_text_title_csv = "Title,Notes\n\"Line A\n<v1> & \"\"ok\"\"\",\"Body\n<span>literal</span>\"\n";
$qa72_text_import    = mcp_call(
	'import-content',
	array(
		'filename' => 'qa72-literal-title.csv',
		'content'  => $qa72_text_title_csv,
		'title'    => 'QA72 Literal Titles',
	)
);
$qa72_text_export = mcp_call( 'export-database', array( 'databaseId' => $qa72_text_import['database']['id'] ) );
$qa72_fp2         = fopen( 'php://temp', 'r+' );
fwrite( $qa72_fp2, $qa72_text_export['content'] );
rewind( $qa72_fp2 );
$qa72_parsed2 = array();
while ( false !== ( $row = fgetcsv( $qa72_fp2, 0, ',', '"', '' ) ) ) {
	$qa72_parsed2[] = $row;
}
fclose( $qa72_fp2 );
mcp_assert( "Line A\n<v1> & \"ok\"" === ( $qa72_parsed2[1][0] ?? '' ), 'Quoted newline, <v1>, &, and quotes survive in record title column.' );
mcp_assert( "Body\n<span>literal</span>" === ( $qa72_parsed2[1][1] ?? '' ), 'Quoted newline and literal <span> survive in text column.' );

$dbs_before_denied = count( get_posts( array( 'post_type' => 'wp_mem_db', 'post_status' => 'any', 'numberposts' => -1 ) ) );
wp_set_current_user( 3 );
mcp_denied( 'import-content', array( 'filename' => 'nope.csv', 'content' => "A,B\n1,2\n" ), 403 );
wp_set_current_user( 1 );
$dbs_after_denied = count( get_posts( array( 'post_type' => 'wp_mem_db', 'post_status' => 'any', 'numberposts' => -1 ) ) );
mcp_assert( $dbs_before_denied === $dbs_after_denied, 'Denied subscriber CSV import creates zero databases.' );

mcp_feature( 72 );

// #73: Export individual pages as Markdown and standalone HTML,
// honoring object-level permissions and excluding unrelated content.
wp_set_current_user( 1 );

$public_page_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_title'    => 'Architecture Overview',
		'post_content'  => implode(
			"\n\n",
			array(
				'<!-- wp:heading --><h2>Goals</h2><!-- /wp:heading -->',
				'<!-- wp:paragraph --><p>Design a <strong>reliable</strong> workflow based on <a href="https://example.org/rfc">RFC 42</a>.</p><!-- /wp:paragraph -->',
				'<!-- wp:list --><ul><li>Fast</li><li>Portable</li></ul><!-- /wp:list -->',
				'<!-- wp:quote --><blockquote class="wp-block-quote"><p>Keep it simple.</p></blockquote><!-- /wp:quote -->',
			)
		),
		'post_status'   => 'publish',
		'post_author'   => 1,
		'wp_mem_public' => true,
	)
);
$private_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Executive Memo',
		'post_content' => '<!-- wp:paragraph --><p>Confidential strategy secret.</p><!-- /wp:paragraph -->',
		'post_status'  => 'private',
		'post_author'  => 1,
	)
);
$draft_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Internal Draft',
		'post_content' => '<!-- wp:paragraph --><p>Unpublished draft secret.</p><!-- /wp:paragraph -->',
		'post_status'  => 'draft',
		'post_author'  => 1,
	)
);

wp_set_current_user( 3 );

$md_export = mcp_call(
	'export-page',
	array(
		'pageId' => $public_page_id,
		'format' => 'markdown',
	)
);
mcp_assert( $public_page_id === $md_export['pageId'], 'Markdown export returns pageId.' );
mcp_assert( 'architecture-overview.md' === $md_export['filename'], 'Markdown export suggests slug .md filename.' );
mcp_assert( 'text/markdown; charset=utf-8' === $md_export['mimeType'], 'Markdown export returns text/markdown MIME.' );
mcp_assert( str_contains( $md_export['content'], '# Architecture Overview' ), 'Markdown export includes title H1.' );
mcp_assert( str_contains( $md_export['content'], '## Goals' ), 'Markdown export includes headings.' );
mcp_assert( str_contains( $md_export['content'], '**reliable**' ), 'Markdown export includes emphasis.' );
mcp_assert( str_contains( $md_export['content'], '[RFC 42](https://example.org/rfc)' ), 'Markdown export includes links.' );
mcp_assert( str_contains( $md_export['content'], '- Fast' ) && str_contains( $md_export['content'], '> Keep it simple.' ), 'Markdown export includes lists and quotes.' );
mcp_assert( ! str_contains( $md_export['content'], 'Confidential strategy secret' ), 'Markdown export never leaks unrelated private pages.' );

$html_export = mcp_call(
	'export-page',
	array(
		'pageId' => $public_page_id,
		'format' => 'html',
	)
);
mcp_assert( 'architecture-overview.html' === $html_export['filename'], 'HTML export suggests slug .html filename.' );
mcp_assert( 'text/html; charset=utf-8' === $html_export['mimeType'], 'HTML export returns text/html MIME.' );
mcp_assert( str_contains( $html_export['content'], '<!DOCTYPE html>' ), 'HTML export is standalone HTML5.' );
mcp_assert( str_contains( $html_export['content'], '<title>Architecture Overview</title>' ), 'HTML export includes title element.' );
mcp_assert( str_contains( $html_export['content'], '<strong>reliable</strong>' ), 'HTML export includes body markup.' );
mcp_assert( ! str_contains( $html_export['content'], '<script' ), 'HTML export omits scripts.' );
mcp_assert( ! str_contains( $html_export['content'], 'Confidential strategy secret' ), 'HTML export never leaks unrelated pages.' );

// Subscriber is denied private and draft pages without leaking title or content.
$private_denied = mcp_denied( 'export-page', array( 'pageId' => $private_page_id, 'format' => 'markdown' ), 403 );
mcp_assert( ! str_contains( wp_json_encode( $private_denied ), 'Confidential' ) && ! str_contains( wp_json_encode( $private_denied ), 'Executive Memo' ), 'Private page denial leaks nothing.' );
mcp_denied( 'export-page', array( 'pageId' => $draft_page_id, 'format' => 'html' ), 403 );
mcp_denied( 'export-page', array( 'pageId' => $public_page_id, 'format' => 'pdf' ), 400 );

// with escaped pipe, wp-mem/checklist round-trip, restricted attachment filtering, REST vs MCP parity.
wp_set_current_user( 1 );
$structured_md = implode(
	"\n",
	array(
		'# Quarterly Plan',
		'',
		'- Top item',
		'  - Nested bullet',
		'    1. Ordered leaf',
		'- \\[X] A literal marker',
		'',
		'- [ ] Draft checklist item',
		'- [x] Checked **milestone** item',
		'',
		'| Metric | Rule |',
		'| :--- | ---: |',
		'| Latency | a \\| b |',
	)
);
$structured_blocks = wp_mem_transfer_markdown_to_blocks( wp_mem_transfer_strip_leading_md_title( $structured_md ) )['blocks'];
$structured_page_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Quarterly Plan',
			'post_content' => $structured_blocks,
			'post_status'  => 'private',
			'post_author'  => 1,
		)
	)
);
$allowed_att_id = wp_insert_attachment(
	array(
		'post_title'     => 'Public Diagram',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
		'post_parent'    => $structured_page_id,
		'post_author'    => 1,
	),
	'public-diagram.png',
	$structured_page_id
);
$secret_owner_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Secret Owner Page',
		'post_content' => '<!-- wp:paragraph --><p>Top secret owner.</p><!-- /wp:paragraph -->',
		'post_status'  => 'private',
		'post_author'  => 1,
	)
);
$restricted_att_id = wp_insert_attachment(
	array(
		'post_title'     => 'Secret Attachment',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
		'post_parent'    => $secret_owner_id,
		'post_author'    => 1,
	),
	'secret-attachment.png',
	$secret_owner_id
);
$restricted_att_url = wp_get_attachment_url( $restricted_att_id );
wp_update_post(
	wp_slash(
		array(
			'ID'           => $structured_page_id,
			'post_content' => $structured_blocks
				. "\n\n<!-- wp:image {\"id\":" . $restricted_att_id . '} --><figure class="wp-block-image"><img src="' . esc_url( $restricted_att_url ) . '" alt="Secret Attachment"/></figure><!-- /wp:image -->',
		)
	)
);

// so grant Subscriber (user 3) read-only access to $structured_page_id ONLY (not $secret_owner_id).
mcp_call(
	'grant-page-access',
	array(
		'pageId' => $structured_page_id,
		'userId' => 3,
		'level'  => 'view',
	)
);

wp_set_current_user( 3 );
$priv_md_mcp = mcp_call( 'export-page', array( 'pageId' => $structured_page_id, 'format' => 'markdown' ) );
$priv_html_mcp = mcp_call( 'export-page', array( 'pageId' => $structured_page_id, 'format' => 'html' ) );

$rest_exp_req = new WP_REST_Request( 'GET', '/wp-mem/v1/transfer/export/page/' . $structured_page_id );
$rest_exp_req->set_param( 'format', 'markdown' );
$rest_exp_res = rest_do_request( $rest_exp_req );
mcp_assert( 200 === $rest_exp_res->get_status(), 'QA #73 regression: private page canonical title (no Private: prefix), nested lists, GFM table. Grant Editor (user 2) read access to $structured_page_id? Actually Editor can read admin\\\'s private pages,. REST export-page succeeds for authorized reader.');
mcp_assert( $priv_md_mcp['content'] === $rest_exp_res->get_data()['content'], 'REST and MCP Markdown exports match identically.' );

mcp_assert( 'quarterly-plan.md' === $priv_md_mcp['filename'], 'Private page Markdown filename omits private- prefix.' );
mcp_assert( ! str_contains( $priv_md_mcp['content'], 'Private:' ), 'Private page Markdown omits Private: title prefix.' );
mcp_assert( str_starts_with( $priv_md_mcp['content'], "# Quarterly Plan\n" ), 'Private page Markdown starts with canonical H1.' );
mcp_assert( str_contains( $priv_md_mcp['content'], "- Top item\n  - Nested bullet\n    1. Ordered leaf" ), 'Markdown preserves nested list indentation.' );
mcp_assert( str_contains( $priv_md_mcp['content'], '- \\[X] A literal marker' ), 'Markdown exports literal checkboxes as ordinary bullets.' );
mcp_assert( str_contains( $priv_md_mcp['content'], "- [ ] Draft checklist item\n- [x] Checked **milestone** item" ), 'Markdown preserves checklist items and checked state.' );
mcp_assert( str_contains( $priv_md_mcp['content'], '| Metric | Rule |' ) && str_contains( $priv_md_mcp['content'], '| Latency | a \\| b |' ), 'Markdown preserves GFM table delimiters and escaped pipe.' );
mcp_assert( str_contains( $priv_md_mcp['content'], 'Public Diagram' ), 'Markdown includes viewer-accessible page attachment.' );
mcp_assert( ! str_contains( $priv_md_mcp['content'], 'secret-attachment.png' ) && ! str_contains( $priv_md_mcp['content'], 'Secret Attachment' ), 'Markdown filters restricted attachment references.' );

mcp_assert( 'quarterly-plan.html' === $priv_html_mcp['filename'], 'Private page HTML filename omits private- prefix.' );
mcp_assert( str_contains( $priv_html_mcp['content'], '<title>Quarterly Plan</title>' ) && ! str_contains( $priv_html_mcp['content'], 'Private:' ), 'Private page HTML omits Private: prefix.' );
mcp_assert( str_contains( $priv_html_mcp['content'], '<table' ) && str_contains( $priv_html_mcp['content'], 'a | b' ), 'HTML export preserves table markup and cell content.' );
mcp_assert( str_contains( $priv_html_mcp['content'], 'type="checkbox"' ) && str_contains( $priv_html_mcp['content'], 'checked' ), 'HTML export preserves read-only checklist checkboxes.' );
mcp_assert( ! str_contains( $priv_html_mcp['content'], 'secret-attachment.png' ), 'HTML export filters restricted attachment references.' );

wp_set_current_user( 1 );
$reimported = mcp_call(
	'import-content',
	array(
		'filename' => $priv_md_mcp['filename'],
		'content'  => $priv_md_mcp['content'],
	)
);
mcp_assert( 'Quarterly Plan' === $reimported['page']['title'], 'Round-trip: reimport exported Markdown as admin and verify canonical title + wp-mem/checklist state + table + nested list survive. Reimported Markdown keeps canonical title without Private: prefix.');
$reimported_blocks = array_values( array_filter( parse_blocks( get_post( $reimported['page']['id'] )->post_content ), static fn( $b ) => ! empty( $b['blockName'] ) ) );
$re_checklist      = array_values( array_filter( $reimported_blocks, static fn( $b ) => 'wp-mem/checklist' === $b['blockName'] ) )[0] ?? null;
mcp_assert( null !== $re_checklist && 2 === count( $re_checklist['attrs']['items'] ?? array() ), 'Reimported Markdown restores wp-mem/checklist.' );
mcp_assert( false === ( $re_checklist['attrs']['items'][0]['checked'] ?? true ) && true === ( $re_checklist['attrs']['items'][1]['checked'] ?? false ), 'Round-trip preserves unchecked and checked task states.' );
mcp_assert( in_array( 'core/table', array_column( $reimported_blocks, 'blockName' ), true ), 'Round-trip restores core/table.' );
mcp_assert( in_array( 'core/list', array_column( $reimported_blocks, 'blockName' ), true ), 'Round-trip restores nested core/list.' );

mcp_feature( 73 );

// #74: Export full and filtered/sorted database views as RFC 4180 CSV
// across every page of results, rejecting another user's private view.
wp_set_current_user( 1 );

$db_create_req = new WP_REST_Request( 'POST', '/wp-mem/v1/databases' );
$db_create_req->set_header( 'Content-Type', 'application/json' );
$db_create_req->set_body(
	wp_json_encode(
		array(
			'title'  => 'Bug Triage',
			'fields' => array(
				array( 'id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => array( 'Open', 'Closed' ) ),
				array( 'id' => 'severity', 'name' => 'Severity', 'type' => 'number' ),
				array( 'id' => 'internal_note', 'name' => 'Internal Note', 'type' => 'text' ),
			),
		)
	)
);
$db_create_res = rest_do_request( $db_create_req );
mcp_assert( 200 === $db_create_res->get_status() || 201 === $db_create_res->get_status(), 'Created test database for export.' );
$triage_db_id = (int) $db_create_res->get_data()['database']['id'];

$shared_view_req = new WP_REST_Request( 'POST', '/wp-mem/v1/databases/' . $triage_db_id . '/views' );
$shared_view_req->set_header( 'Content-Type', 'application/json' );
$shared_view_req->set_body(
	wp_json_encode(
		array(
			'name'          => 'Open Queue',
			'layout'        => 'table',
			'visibility'    => 'shared',
			'visibleFields' => array( 'status', 'severity' ),
			'sort'          => array( array( 'field' => 'severity', 'direction' => 'desc' ) ),
		)
	)
);
$shared_view_res = rest_do_request( $shared_view_req );
mcp_assert( $shared_view_res->get_status() >= 200 && $shared_view_res->get_status() < 300, 'Created shared view.' );
$shared_view_id = (string) $shared_view_res->get_data()['view']['id'];

$private_view_req = new WP_REST_Request( 'POST', '/wp-mem/v1/databases/' . $triage_db_id . '/views' );
$private_view_req->set_header( 'Content-Type', 'application/json' );
$private_view_req->set_body(
	wp_json_encode(
		array(
			'name'          => 'Admin Private Queue',
			'layout'        => 'table',
			'visibility'    => 'private',
			'visibleFields' => array( 'status', 'internal_note' ),
		)
	)
);
$private_view_res = rest_do_request( $private_view_req );
mcp_assert( $private_view_res->get_status() >= 200 && $private_view_res->get_status() < 300, 'Created private view.' );
$private_view_id = (string) $private_view_res->get_data()['view']['id'];

// Seed 28 records (> default 25 page size) including quoted commas and escaped quotes.
$seed_records = array(
	array( 'title' => 'Alpha, Crash', 'fields' => array( 'status' => 'Open', 'severity' => 5, 'internal_note' => 'Secret "quoted", critical' ) ),
	array( 'title' => 'Minor glitch', 'fields' => array( 'status' => 'Open', 'severity' => 2, 'internal_note' => 'Secret minor' ) ),
	array( 'title' => 'Old typo', 'fields' => array( 'status' => 'Closed', 'severity' => 1, 'internal_note' => 'Secret typo' ) ),
);
for ( $i = 1; $i <= 25; $i++ ) {
	$seed_records[] = array(
		'title'  => 'Backlog Closed ' . $i,
		'fields' => array( 'status' => 'Closed', 'severity' => 1, 'internal_note' => 'Secret backlog ' . $i ),
	);
}
foreach ( $seed_records as $rec ) {
	$r_req = new WP_REST_Request( 'POST', '/wp-mem/v1/databases/' . $triage_db_id . '/records' );
	$r_req->set_header( 'Content-Type', 'application/json' );
	$r_req->set_body( wp_json_encode( $rec ) );
	$r_res = rest_do_request( $r_req );
	mcp_assert( $r_res->get_status() >= 200 && $r_res->get_status() < 300, 'Seeded database record.' );
}

$full_csv = mcp_call( 'export-database', array( 'databaseId' => $triage_db_id ) );
mcp_assert( 'bug-triage.csv' === $full_csv['filename'], 'Full export uses database slug filename.' );
mcp_assert( 'text/csv; charset=utf-8' === $full_csv['mimeType'], 'Full export MIME is text/csv.' );
mcp_assert( 28 === $full_csv['rowCount'], 'Full export spans all 28 rows beyond single page size.' );
mcp_assert( array( 'Title', 'Status', 'Severity', 'Internal Note' ) === $full_csv['columns'], 'Full export includes all human-readable headers.' );
mcp_assert( str_contains( $full_csv['content'], '"Alpha, Crash",Open,5,"Secret ""quoted"", critical"' ), 'Full export quotes commas and doubles internal quotes.' );

$view_csv = mcp_call(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'viewId'     => $shared_view_id,
		'filters'    => array(
			array( 'field' => 'status', 'op' => 'eq', 'value' => 'Open' ),
		),
	)
);
mcp_assert( 'bug-triage-view.csv' === $view_csv['filename'], 'View export uses -view.csv filename.' );
mcp_assert( 2 === $view_csv['rowCount'], 'Filtered view export includes only matching Open rows.' );
mcp_assert( array( 'Title', 'Status', 'Severity' ) === $view_csv['columns'], 'Filtered view export respects visibleFields order.' );
$view_lines = explode( "\n", trim( $view_csv['content'] ) );
mcp_assert(
	array(
		'Title,Status,Severity',
		'"Alpha, Crash",Open,5',
		'Minor glitch,Open,2',
	) === $view_lines,
	'Filtered view export preserves descending severity order and excludes hidden columns.'
);
mcp_assert( ! str_contains( $view_csv['content'], 'Internal Note' ) && ! str_contains( $view_csv['content'], 'Secret' ), 'Hidden column values are absent from view CSV.' );

// Multi-page filtered export (all 26 Closed items) spans beyond page size 25.
$closed_csv = mcp_call(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'filters'    => array(
			array( 'field' => 'status', 'op' => 'eq', 'value' => 'Closed' ),
		),
		'search'     => 'Backlog Closed',
	)
);
mcp_assert( 25 === $closed_csv['rowCount'], 'Ad-hoc filtered+searched export without explicit viewId works across records.' );

wp_set_current_user( 2 );
$editor_shared = mcp_call(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'viewId'     => $shared_view_id,
	)
);
mcp_assert( 28 === $editor_shared['rowCount'], 'Editor can export shared view across all pages.' );
mcp_denied(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'viewId'     => $private_view_id,
	),
	403
);

// tags, empty boolean, preserved multiline text from REST & MCP writes, and canonical private DB filename.
wp_set_current_user( 1 );
$rel_target_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Project Milestones',
		'visibility' => 'workspace',
		'fields'     => array(
			array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text' ),
		),
	)
);
$rel_target_db_id = (int) $rel_target_db['database']['id'];
$rel_public_rec   = mcp_call(
	'create-record',
	array(
		'databaseId' => $rel_target_db_id,
		'title'      => 'Public Milestone',
		'visibility' => 'workspace',
	)
);
$rel_secret_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $rel_target_db_id,
		'title'      => 'Restricted Milestone',
		'visibility' => 'private',
	)
);

$rich_db = mcp_call(
	'create-database',
	array(
		'title'      => 'Typed Export DB',
		'visibility' => 'workspace',
		'fields'     => array(
			array( 'id' => 'owner', 'name' => 'Owner', 'type' => 'person' ),
			array( 'id' => 'milestone', 'name' => 'Milestone', 'type' => 'relation', 'targetDb' => $rel_target_db_id ),
			array( 'id' => 'labels', 'name' => 'Labels', 'type' => 'tags', 'options' => array( 'backend', 'urgent' ) ),
			array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text' ),
			array( 'id' => 'verified', 'name' => 'Verified', 'type' => 'boolean' ),
		),
	)
);
$rich_db_id = (int) $rich_db['database']['id'];

$mcp_rich_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $rich_db_id,
		'title'      => 'MCP Record',
		'visibility' => 'workspace',
		'fields'     => array(
			'owner'     => 2,
			'milestone' => array( $rel_public_rec['record']['id'], $rel_secret_rec['record']['id'] ),
			'labels'    => array( 'backend', 'urgent' ),
			'notes'     => "First line\nSecond line <tag> & \"q\"",
		),
	)
);
mcp_assert( "First line\nSecond line <tag> & \"q\"" === ( $mcp_rich_rec['record']['fields']['notes'] ?? '' ), 'QA #74 regression: readable labels for person, accessible relation (excluding restricted targets),. MCP create-record preserves multiline text and literal angle brackets.');

$rest_rec_req = new WP_REST_Request( 'POST', '/wp-mem/v1/databases/' . $rich_db_id . '/records' );
$rest_rec_req->set_header( 'Content-Type', 'application/json' );
$rest_rec_req->set_body(
	wp_json_encode(
		array(
			'title'      => 'REST Record',
			'visibility' => 'workspace',
			'fields'     => array(
				'owner'    => 1,
				'labels'   => array( 'backend' ),
				'notes'    => "REST line 1\nREST line 2",
				'verified' => true,
			),
		)
	)
);
$rest_rec_res = rest_do_request( $rest_rec_req );
mcp_assert( $rest_rec_res->get_status() >= 200 && $rest_rec_res->get_status() < 300, 'REST create-record succeeds.' );
mcp_call(
	'create-record',
	array(
		'databaseId' => $rich_db_id,
		'title'      => 'Admin Secret Record',
		'visibility' => 'private',
		'fields'     => array( 'notes' => 'Top secret row' ),
	)
);

// empty boolean stays empty, multiline notes intact, restricted record and restricted relation target excluded!
wp_set_current_user( 3 );
$reader_rich_csv = mcp_call( 'export-database', array( 'databaseId' => $rich_db_id ) );
mcp_assert( 2 === $reader_rich_csv['rowCount'], 'Export as Subscriber (user 3): readable person display name, only accessible relation, comma-joined tags,. Subscriber export excludes Admin Secret Record.');
mcp_assert( ! str_contains( $reader_rich_csv['content'], 'Admin Secret Record' ), 'Restricted record absent from subscriber CSV.' );
mcp_assert( ! str_contains( $reader_rich_csv['content'], 'Restricted Milestone' ), 'Restricted relation target absent from subscriber CSV.' );
mcp_assert( ! str_contains( $reader_rich_csv['content'], '["backend"' ), 'Tags are not serialized as JSON array.' );

$rich_fp = fopen( 'php://temp', 'r+' );
fwrite( $rich_fp, $reader_rich_csv['content'] );
rewind( $rich_fp );
$rich_rows = array();
while ( false !== ( $row = fgetcsv( $rich_fp, 0, ',', '"', '' ) ) ) {
	$rich_rows[] = $row;
}
fclose( $rich_fp );
mcp_assert( array( 'Title', 'Owner', 'Milestone', 'Labels', 'Notes', 'Verified' ) === $rich_rows[0], 'Typed DB export headers match schema.' );
$rich_by_title = array();
foreach ( array_slice( $rich_rows, 1 ) as $r ) {
	$rich_by_title[ $r[0] ] = $r;
}
$editor_display = get_userdata( 2 )->display_name;
mcp_assert( $editor_display === $rich_by_title['MCP Record'][1], 'Person cell uses readable display name instead of numeric ID.' );
mcp_assert( 'Public Milestone (#' . $rel_public_rec['record']['id'] . ')' === $rich_by_title['MCP Record'][2], 'Relation cell lists only accessible target in Title (#ID) format.' );
mcp_assert( 'backend, urgent' === $rich_by_title['MCP Record'][3], 'Tags cell formats as comma-separated labels.' );
mcp_assert( "First line\nSecond line <tag> & \"q\"" === $rich_by_title['MCP Record'][4], 'Multiline notes and literal angle brackets round-trip in CSV.' );
mcp_assert( '' === $rich_by_title['MCP Record'][5], 'Unset boolean cell remains empty in CSV.' );
mcp_assert( "REST line 1\nREST line 2" === $rich_by_title['REST Record'][4] && 'true' === $rich_by_title['REST Record'][5], 'REST-created multiline text and boolean export cleanly.' );

wp_set_current_user( 1 );
$priv_db_csv = mcp_call( 'export-database', array( 'databaseId' => $csv_db_id ) );
mcp_assert( 'sprint-tracker.csv' === $priv_db_csv['filename'], 'Private database CSV filename omits private- prefix.' );
mcp_denied(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'viewId'     => 'view_does_not_exist',
	),
	404
);

wp_set_current_user( 3 );
mcp_denied( 'export-database', array( 'databaseId' => $csv_db_id ), 403 );
mcp_denied(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'viewId'     => $private_view_id,
	),
	403
);

mcp_feature( 74 );

// #75: Trash a nested page, verify permission-filtered trash list,
// and restore with original content and parent hierarchy intact.
wp_set_current_user( 1 );

$handbook_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Engineering Handbook',
		'post_content' => '<!-- wp:paragraph --><p>Top-level handbook.</p><!-- /wp:paragraph -->',
		'post_status'  => 'private',
		'post_author'  => 2,
	)
);
$runbook_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Deployment Runbook',
		'post_content' => '<!-- wp:paragraph --><p>Run smoke checks before release.</p><!-- /wp:paragraph -->',
		'post_status'  => 'private',
		'post_parent'  => $handbook_id,
		'post_author'  => 2,
	)
);

wp_set_current_user( 3 );
mcp_denied( 'trash-page', array( 'pageId' => $runbook_id ), 403 );
mcp_denied( 'trash-page', array( 'pageId' => 999999 ), 403 );

wp_set_current_user( 2 );
$trashed = mcp_call( 'trash-page', array( 'pageId' => $runbook_id ) );
mcp_assert( true === $trashed['trashed'] && 'trash' === $trashed['status'], 'trash-page moves page to trash.' );
mcp_assert( 'trash' === get_post_status( $runbook_id ), 'Persisted post status is trash.' );

$editor_trash = mcp_call( 'list-trash' );
$trash_ids    = array_column( $editor_trash['items'], 'id' );
mcp_assert( in_array( $runbook_id, $trash_ids, true ), 'Editor sees trashed page in list-trash.' );
$runbook_entry = array_values( array_filter( $editor_trash['items'], static fn( $item ) => $item['id'] === $runbook_id ) )[0];
mcp_assert( $handbook_id === $runbook_entry['parentId'] && true === $runbook_entry['canRestore'], 'Trash entry preserves parentId and restore eligibility.' );

wp_set_current_user( 3 );
$reader_trash = mcp_call( 'list-trash' );
mcp_assert( ! in_array( $runbook_id, array_column( $reader_trash['items'], 'id' ), true ), 'Subscriber list-trash excludes unauthorized trashed pages.' );
mcp_denied( 'restore-trashed-page', array( 'pageId' => $runbook_id ), 403 );

wp_set_current_user( 2 );
mcp_denied( 'trash-page', array( 'pageId' => $runbook_id ), 404 );

$restored = mcp_call( 'restore-trashed-page', array( 'pageId' => $runbook_id ) );
mcp_assert( true === $restored['restored'] && $handbook_id === $restored['parentId'], 'restore-trashed-page returns restored state and parentId.' );
mcp_assert( 'private' === $restored['status'], 'Restored private page keeps private status.' );

$restored_post = get_post( $runbook_id );
mcp_assert( $restored_post instanceof WP_Post && 'private' === $restored_post->post_status, 'Persisted status restored to private.' );
mcp_assert( (int) $restored_post->post_parent === $handbook_id, 'Persisted parent hierarchy remains intact.' );
mcp_assert( str_contains( $restored_post->post_content, 'Run smoke checks before release.' ), 'Original content survives trash and restore.' );

$after_restore_trash = mcp_call( 'list-trash' );
mcp_assert( ! in_array( $runbook_id, array_column( $after_restore_trash['items'], 'id' ), true ), 'Restored page leaves list-trash.' );
mcp_denied( 'restore-trashed-page', array( 'pageId' => $runbook_id ), 404 );

$expired_id = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Expired Trash Page',
		'post_status' => 'draft',
		'post_author' => 2,
	)
);
mcp_call( 'trash-page', array( 'pageId' => $expired_id ) );
update_post_meta( $expired_id, '_wp_trash_meta_time', time() - ( 45 * DAY_IN_SECONDS ) );
mcp_denied( 'restore-trashed-page', array( 'pageId' => $expired_id ), 410 );

mcp_feature( 75 );

// #76: List revisions, compare against current and between two historical
// revisions, restore while preserving history, and enforce cross-page & role guards.
wp_set_current_user( 1 );

$policy_id = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_title'    => 'Policy Draft',
		'post_content'  => '<!-- wp:paragraph --><p>Initial placeholder.</p><!-- /wp:paragraph -->',
		'post_status'   => 'publish',
		'post_author'   => 1,
		'wp_mem_public' => true,
	)
);
wp_update_post(
	array(
		'ID'           => $policy_id,
		'post_title'   => 'Policy Draft',
		'post_content' => '<!-- wp:paragraph --><p>Baseline clause one.</p><!-- /wp:paragraph -->',
	)
);
wp_update_post(
	array(
		'ID'           => $policy_id,
		'post_title'   => 'Policy Draft',
		'post_content' => '<!-- wp:paragraph --><p>Updated clause two.</p><!-- /wp:paragraph -->',
	)
);
wp_update_post(
	array(
		'ID'           => $policy_id,
		'post_title'   => 'Policy Final',
		'post_content' => '<!-- wp:paragraph --><p>Final clause three.</p><!-- /wp:paragraph -->',
	)
);

$other_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Other Page',
		'post_content' => '<!-- wp:paragraph --><p>Other v1.</p><!-- /wp:paragraph -->',
		'post_status'  => 'private',
		'post_author'  => 1,
	)
);
wp_update_post(
	array(
		'ID'           => $other_page_id,
		'post_title'   => 'Other Page',
		'post_content' => '<!-- wp:paragraph --><p>Other v2.</p><!-- /wp:paragraph -->',
	)
);
$other_revs   = mcp_call( 'list-revisions', array( 'pageId' => $other_page_id ) );
$other_rev_id = $other_revs['revisions'][0]['id'];

$rev_list = mcp_call( 'list-revisions', array( 'pageId' => $policy_id ) );
mcp_assert( $policy_id === $rev_list['pageId'] && true === $rev_list['canRestore'], 'list-revisions returns page metadata and canRestore.' );
mcp_assert( count( $rev_list['revisions'] ) >= 3, 'Expected at least 3 saved revisions on Policy page.' );

$revs_asc    = array_reverse( $rev_list['revisions'] );
$oldest_rev  = $revs_asc[0]['id'];
$middle_rev  = $revs_asc[1]['id'];
$before_cnt  = count( $rev_list['revisions'] );

$diff_current = mcp_call(
	'compare-revisions',
	array(
		'pageId'         => $policy_id,
		'fromRevisionId' => $oldest_rev,
	)
);
mcp_assert( $oldest_rev === $diff_current['from']['id'], 'Current comparison reports baseline revision ID.' );
mcp_assert( 0 === $diff_current['to']['id'], 'Current comparison reports target ID 0.' );
mcp_assert( true === $diff_current['titleChanged'], 'Title change from Policy Draft to Policy Final is detected.' );
$removed_current = array_column( array_filter( $diff_current['lines'], static fn( $l ) => 'removed' === $l['type'] ), 'text' );
$added_current   = array_column( array_filter( $diff_current['lines'], static fn( $l ) => 'added' === $l['type'] ), 'text' );
mcp_assert( in_array( 'Baseline clause one.', $removed_current, true ), 'Current diff shows removed baseline text.' );
mcp_assert( in_array( 'Final clause three.', $added_current, true ), 'Current diff shows added current text.' );

$diff_historical = mcp_call(
	'compare-revisions',
	array(
		'pageId'         => $policy_id,
		'fromRevisionId' => $oldest_rev,
		'toRevisionId'   => $middle_rev,
	)
);
mcp_assert( $middle_rev === $diff_historical['to']['id'], 'Historical comparison reports target revision ID.' );
$added_hist = array_column( array_filter( $diff_historical['lines'], static fn( $l ) => 'added' === $l['type'] ), 'text' );
mcp_assert( in_array( 'Updated clause two.', $added_hist, true ), 'Historical diff shows middle revision text.' );

mcp_denied(
	'compare-revisions',
	array(
		'pageId'         => $policy_id,
		'fromRevisionId' => $other_rev_id,
	),
	400
);
mcp_denied(
	'compare-revisions',
	array(
		'pageId'         => $policy_id,
		'fromRevisionId' => $oldest_rev,
		'toRevisionId'   => $other_rev_id,
	),
	400
);
mcp_denied(
	'restore-revision',
	array(
		'pageId'     => $policy_id,
		'revisionId' => $other_rev_id,
	),
	400
);

wp_set_current_user( 3 );
mcp_denied( 'list-revisions', array( 'pageId' => $policy_id ), 403 );
mcp_denied( 'compare-revisions', array( 'pageId' => $policy_id, 'fromRevisionId' => $oldest_rev ), 403 );
mcp_denied( 'restore-revision', array( 'pageId' => $policy_id, 'revisionId' => $oldest_rev ), 403 );

wp_set_current_user( 1 );
$credited_owner = get_post( $policy_id )->post_author;
mcp_call( 'review-wiki-page', array( 'pageId' => $policy_id, 'status' => 'verified' ) );
$restored_rev = mcp_call(
	'restore-revision',
	array(
		'pageId'     => $policy_id,
		'revisionId' => $middle_rev,
	)
);
mcp_assert( true === $restored_rev['restored'] && $middle_rev === $restored_rev['revisionId'], 'restore-revision reports restored revision.' );

$restored_policy = get_post( $policy_id );
mcp_assert( $credited_owner === $restored_policy->post_author, '#20 restore retains the credited author' );
mcp_assert( 'needs_review' === mcp_call( 'get-document', array( 'pageId' => $policy_id ) )['wiki']['reviewStatus'], '#38 restoring different content requires review' );
mcp_assert( $restored_policy instanceof WP_Post && str_contains( $restored_policy->post_content, 'Updated clause two.' ), 'Restored revision content persists on page.' );
mcp_assert( ! str_contains( $restored_policy->post_content, 'Final clause three.' ), 'Superseded content is replaced by restored revision.' );

$rev_list_after = mcp_call( 'list-revisions', array( 'pageId' => $policy_id ) );
mcp_assert( count( $rev_list_after['revisions'] ) >= $before_cnt, 'Revision history remains preserved after restore.' );
$history_excerpts = implode( ' ', array_column( $rev_list_after['revisions'], 'excerpt' ) );
mcp_assert( str_contains( $history_excerpts, 'Final clause three' ), 'Superseded version remains accessible in revision history.' );

mcp_feature( 76 );
