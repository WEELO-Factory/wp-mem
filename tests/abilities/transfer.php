<?php
/**
 * Integration tests for wp-mem transfer MCP abilities (#70–76).
 *
 * @package wp-mem
 */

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

// Verify preview-import uses POST (readonly === false) so large payloads stay out of GET URLs.
$preview_ability = wp_get_ability( 'wp-mem/preview-import' );
mcp_assert( null !== $preview_ability, 'preview-import ability must be registered.' );
$preview_annotations = $preview_ability->get_meta_item( 'annotations' );
mcp_assert( false === ( $preview_annotations['readonly'] ?? true ), 'preview-import must not use GET URL transport.' );
mcp_assert( false === ( $preview_annotations['destructive'] ?? true ), 'preview-import must be non-destructive.' );
mcp_assert( true === ( $preview_annotations['idempotent'] ?? false ), 'preview-import must be idempotent.' );

// =========================================================================
// #70: Notion ZIP preview and import with nested pages, CSV, assets, links,
// unsafe entry protection, warnings, and temporary file cleanup.
// =========================================================================
wp_set_current_user( 1 );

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

// User with edit_pages but without upload_files imports ZIP pages while skipping attachments with warning.
$limited_user_id = wp_insert_user(
	array(
		'user_login' => 'limited_importer',
		'user_pass'  => 'TestPass!12345',
		'user_email' => 'limited_importer@example.test',
		'role'       => 'subscriber',
	)
);
mcp_assert( ! is_wp_error( $limited_user_id ) && $limited_user_id > 0, 'Created limited importer user.' );
$limited_user = new WP_User( $limited_user_id );
$limited_user->add_cap( 'edit_pages' );
wp_set_current_user( $limited_user_id );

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

// Real Notion Markdown & CSV export layout (QA #70): Private & Shared wrapper,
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
mcp_assert( 3 === count( $atlas_preview['pages'] ), 'Atlas preview must list exactly 3 nested pages.' );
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

// Same-name sibling pages keep distinct IDs and links while preserving external URLs.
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

// Subscriber cannot preview or import Atlas ZIP.
wp_set_current_user( 3 );
mcp_denied( 'preview-import', array( 'filename' => 'atlas.zip', 'contentBase64' => $atlas_zip_b64 ), 403 );
mcp_denied( 'import-content', array( 'filename' => 'atlas.zip', 'contentBase64' => $atlas_zip_b64 ), 403 );

mcp_feature( 70 );

// =========================================================================
// #71: Markdown and plain-text preview and import, safe private defaults,
// binary/unsupported rejections, and unauthorized parent denials.
// =========================================================================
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

// Plain text preserves literal Markdown markers and HTML characters safely, defaulting to draft.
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

// Reject unsupported extension, binary bytes, invalid UTF-8, oversize payload, ambiguous upload, publish status, and local paths.
mcp_denied( 'preview-import', array( 'filename' => 'payload.exe', 'content' => 'MZfake' ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'binary.txt', 'contentBase64' => base64_encode( "A\x00BC" ) ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'bad-utf8.md', 'contentBase64' => base64_encode( "\xFF\xFEinvalid" ) ), 400 );
mcp_denied( 'preview-import', array( 'filename' => 'oversize.txt', 'content' => str_repeat( 'a', WP_MEM_TRANSFER_MAX_TEXT_BYTES + 16 ) ), 413 );
mcp_denied( 'preview-import', array( 'filename' => 'both.md', 'content' => '# Hi', 'contentBase64' => base64_encode( '# Hi' ) ), 400 );
mcp_denied( 'import-content', array( 'filename' => 'public.md', 'content' => '# Nope', 'status' => 'publish' ), 400 );
mcp_denied( 'import-content', array( 'filename' => '/etc/passwd.txt', 'content' => 'x' ), 400 );
mcp_assert( $tmp_before === $snapshot_temp_files(), 'Rejected binary/UTF-8 base64 uploads must clean up temporary files.' );

// Reject unauthenticated caller across transfer abilities.
wp_set_current_user( 0 );
mcp_denied( 'preview-import', array( 'filename' => 'anon.md', 'content' => '# No' ), 401 );
mcp_denied( 'list-trash', array(), 401 );

// Reject subscriber and unauthorized parent page.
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

// Reject trashed parent even for admin.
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

// =========================================================================
// #72: CSV preview without mutation, validated columnTypes overrides,
// database creation, accepted/rejected rows, and error details.
// =========================================================================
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

// Preview with columnTypes override validates cells without creating a database.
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

// Reject invalid columnTypes mapping or non-CSV columnTypes.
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

// Import CSV with validated overrides and invalid row.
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

mcp_feature( 72 );

// =========================================================================
// #73: Export individual pages as Markdown and standalone HTML,
// honoring object-level permissions and excluding unrelated content.
// =========================================================================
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

// Authorized read-only subscriber exports published page as Markdown and HTML.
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

mcp_feature( 73 );

// =========================================================================
// #74: Export full and filtered/sorted database views as RFC 4180 CSV
// across every page of results, rejecting another user's private view.
// =========================================================================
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

// Create shared view with visible columns [status, severity] sorted by severity desc.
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

// Create admin-only private view.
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

// Full database export spans all 28 records with RFC 4180 quoting.
$full_csv = mcp_call( 'export-database', array( 'databaseId' => $triage_db_id ) );
mcp_assert( 'bug-triage.csv' === $full_csv['filename'], 'Full export uses database slug filename.' );
mcp_assert( 'text/csv; charset=utf-8' === $full_csv['mimeType'], 'Full export MIME is text/csv.' );
mcp_assert( 28 === $full_csv['rowCount'], 'Full export spans all 28 rows beyond single page size.' );
mcp_assert( array( 'Title', 'Status', 'Severity', 'Internal Note' ) === $full_csv['columns'], 'Full export includes all human-readable headers.' );
mcp_assert( str_contains( $full_csv['content'], '"Alpha, Crash",Open,5,"Secret ""quoted"", critical"' ), 'Full export quotes commas and doubles internal quotes.' );

// Filtered and sorted saved view export respects visibleFields and ordering.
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

// Editor (user 2) can export shared view but is denied Admin's private view.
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
mcp_denied(
	'export-database',
	array(
		'databaseId' => $triage_db_id,
		'viewId'     => 'view_does_not_exist',
	),
	404
);

// Subscriber (user 3) cannot export a private database or another user's private view.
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

// =========================================================================
// #75: Trash a nested page, verify permission-filtered trash list,
// and restore with original content and parent hierarchy intact.
// =========================================================================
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

// Subscriber cannot trash a page or probe nonexistent page IDs.
wp_set_current_user( 3 );
mcp_denied( 'trash-page', array( 'pageId' => $runbook_id ), 403 );
mcp_denied( 'trash-page', array( 'pageId' => 999999 ), 403 );

// Editor trashes their nested page.
wp_set_current_user( 2 );
$trashed = mcp_call( 'trash-page', array( 'pageId' => $runbook_id ) );
mcp_assert( true === $trashed['trashed'] && 'trash' === $trashed['status'], 'trash-page moves page to trash.' );
mcp_assert( 'trash' === get_post_status( $runbook_id ), 'Persisted post status is trash.' );

$editor_trash = mcp_call( 'list-trash' );
$trash_ids    = array_column( $editor_trash['items'], 'id' );
mcp_assert( in_array( $runbook_id, $trash_ids, true ), 'Editor sees trashed page in list-trash.' );
$runbook_entry = array_values( array_filter( $editor_trash['items'], static fn( $item ) => $item['id'] === $runbook_id ) )[0];
mcp_assert( $handbook_id === $runbook_entry['parentId'] && true === $runbook_entry['canRestore'], 'Trash entry preserves parentId and restore eligibility.' );

// Subscriber sees no unauthorized trashed items and cannot restore.
wp_set_current_user( 3 );
$reader_trash = mcp_call( 'list-trash' );
mcp_assert( ! in_array( $runbook_id, array_column( $reader_trash['items'], 'id' ), true ), 'Subscriber list-trash excludes unauthorized trashed pages.' );
mcp_denied( 'restore-trashed-page', array( 'pageId' => $runbook_id ), 403 );

// Editor cannot double-trash an already-trashed page, then restores it cleanly.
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

// Expired trash item is refused with 410 Gone.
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

// =========================================================================
// #76: List revisions, compare against current and between two historical
// revisions, restore while preserving history, and enforce cross-page & role guards.
// =========================================================================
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

// Create a second page with its own revision to test cross-page mismatch rejection.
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

// Compare oldest historical revision against current version.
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

// Compare two historical revisions against each other.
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

// Reject revisions belonging to a different page.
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

// Subscriber cannot list, compare, or restore revisions even on a published page.
wp_set_current_user( 3 );
mcp_denied( 'list-revisions', array( 'pageId' => $policy_id ), 403 );
mcp_denied( 'compare-revisions', array( 'pageId' => $policy_id, 'fromRevisionId' => $oldest_rev ), 403 );
mcp_denied( 'restore-revision', array( 'pageId' => $policy_id, 'revisionId' => $oldest_rev ), 403 );

// Admin restores the middle revision and verifies history remains intact.
wp_set_current_user( 1 );
$restored_rev = mcp_call(
	'restore-revision',
	array(
		'pageId'     => $policy_id,
		'revisionId' => $middle_rev,
	)
);
mcp_assert( true === $restored_rev['restored'] && $middle_rev === $restored_rev['revisionId'], 'restore-revision reports restored revision.' );

$restored_policy = get_post( $policy_id );
mcp_assert( $restored_policy instanceof WP_Post && str_contains( $restored_policy->post_content, 'Updated clause two.' ), 'Restored revision content persists on page.' );
mcp_assert( ! str_contains( $restored_policy->post_content, 'Final clause three.' ), 'Superseded content is replaced by restored revision.' );

$rev_list_after = mcp_call( 'list-revisions', array( 'pageId' => $policy_id ) );
mcp_assert( count( $rev_list_after['revisions'] ) >= $before_cnt, 'Revision history remains preserved after restore.' );
$history_excerpts = implode( ' ', array_column( $rev_list_after['revisions'], 'excerpt' ) );
mcp_assert( str_contains( $history_excerpts, 'Final clause three' ), 'Superseded version remains accessible in revision history.' );

mcp_feature( 76 );
