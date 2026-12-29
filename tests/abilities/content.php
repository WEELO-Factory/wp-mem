<?php
/**
 * Integration tests for wp-mem MCP content abilities (#15, #16, #18, #19).
 *
 * Executed by tests/abilities/runner.php inside an isolated WordPress 7.2 install.
 * Initial users: admin (1), editor (2), reader/subscriber (3).
 *
 * @package wp-mem
 */

( static function (): void {
	// ------------------------------------------------------------------------
	// Valid minimal binary media fixtures (matching tests/e2e/content.spec.mjs)
	// ------------------------------------------------------------------------
	$png_b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=';
	$png_raw = base64_decode( $png_b64, true );

	$pdf_raw = "%PDF-1.4\n"
		. "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
		. "2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n"
		. "3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\n"
		. "xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \n"
		. "trailer<</Size 4/Root 1 0 R>>\nstartxref\n170\n%%EOF\n";
	$pdf_b64 = base64_encode( $pdf_raw );

	$wav_data_len = 1600;
	$wav_raw      = 'RIFF'
		. pack( 'V', 36 + $wav_data_len )
		. 'WAVEfmt '
		. pack( 'VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8 )
		. 'data'
		. pack( 'V', $wav_data_len )
		. str_repeat( "\x80", $wav_data_len );
	$wav_b64      = base64_encode( $wav_raw );

	$webm_path = dirname( __DIR__ ) . '/e2e/media/blue.webm';
	mcp_assert( is_file( $webm_path ), 'Expected blue.webm fixture in tests/e2e/media/' );
	$webm_raw = (string) file_get_contents( $webm_path );
	$webm_b64 = base64_encode( $webm_raw );

	$count_attachments = static function (): int {
		$q = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		return count( $q->posts );
	};

	$extract_block_ids = static function ( string $content ): array {
		$walk = static function ( array $blocks ) use ( &$walk ): array {
			$ids = array();
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				if ( ! empty( $block['attrs']['wpMemBlockId'] ) && is_string( $block['attrs']['wpMemBlockId'] ) ) {
					$ids[] = $block['attrs']['wpMemBlockId'];
				}
				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					$ids = array_merge( $ids, $walk( $block['innerBlocks'] ) );
				}
			}
			return $ids;
		};
		return $walk( parse_blocks( $content ) );
	};

	// Create auxiliary roles (contributor & author) for fine-grained permission separation tests.
	wp_set_current_user( 1 );
	$contributor_id = wp_insert_user(
		array(
			'user_login' => 'content_contrib',
			'user_email' => 'content_contrib@example.test',
			'user_pass'  => 'Pass-Contrib-1234!',
			'role'       => 'contributor',
		)
	);
	mcp_assert( ! is_wp_error( $contributor_id ) && $contributor_id > 0, 'Contributor fixture user created' );

	$author_id = wp_insert_user(
		array(
			'user_login' => 'content_author',
			'user_email' => 'content_author@example.test',
			'user_pass'  => 'Pass-Author-1234!',
			'role'       => 'author',
		)
	);
	mcp_assert( ! is_wp_error( $author_id ) && $author_id > 0, 'Author fixture user created' );

	// ========================================================================
	// #15 – Attach files to pages
	// ========================================================================
	wp_set_current_user( 1 );

	$attach_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Release Attachments',
			'post_content' => '<!-- wp:paragraph --><p>Release artifacts below.</p><!-- /wp:paragraph -->',
			'wp_mem_public' => true,
		),
		true
	);
	mcp_assert( ! is_wp_error( $attach_page_id ) && $attach_page_id > 0, 'Attachment target page created' );

	// 15.1 Upload an existing library PDF via upload-media, then attach without duplicating.
	$uploaded_pdf = mcp_call(
		'upload-media',
		array(
			'filename'      => 'handbook-guide.pdf',
			'contentBase64' => $pdf_b64,
			'mimeType'      => 'application/pdf',
			'title'         => 'Handbook Guide',
			'pageId'        => $attach_page_id,
		)
	);
	mcp_assert( $uploaded_pdf['id'] > 0, 'upload-media returns positive attachment ID' );
	mcp_assert( 'application/pdf' === $uploaded_pdf['mimeType'], 'upload-media detects application/pdf' );
	mcp_assert( 'pdf' === $uploaded_pdf['mediaKind'], 'upload-media classifies pdf mediaKind' );
	mcp_assert( hash( 'sha256', $pdf_raw ) === $uploaded_pdf['sha256'], 'upload-media sha256 matches uploaded bytes' );
	mcp_assert( strlen( $pdf_raw ) === $uploaded_pdf['sizeBytes'], 'upload-media sizeBytes matches uploaded bytes' );
	mcp_assert( $attach_page_id === $uploaded_pdf['parentId'], 'upload-media links parentId when pageId supplied' );

	$stored_pdf_file = get_attached_file( $uploaded_pdf['id'] );
	mcp_assert( is_string( $stored_pdf_file ) && is_file( $stored_pdf_file ), 'Uploaded PDF exists on disk' );
	mcp_assert( $pdf_raw === (string) file_get_contents( $stored_pdf_file ), 'Stored PDF bytes match input exactly' );

	$media_count_before = $count_attachments();
	$attached_existing  = mcp_call(
		'attach-file',
		array(
			'pageId'       => $attach_page_id,
			'attachmentId' => $uploaded_pdf['id'],
			'label'        => 'Handbook Guide PDF',
		)
	);
	mcp_feature( 15 );
	mcp_assert( false === $attached_existing['createdMedia'], 'Attaching existing media does not duplicate it' );
	mcp_assert( $count_attachments() === $media_count_before, 'Media Library attachment count unchanged when reusing existing file' );
	mcp_assert( 'core/file' === $attached_existing['blockName'], 'attach-file inserts core/file block' );
	mcp_assert( $uploaded_pdf['url'] === $attached_existing['downloadUrl'], 'attach-file returns attachment download URL' );
	mcp_assert( true === $attached_existing['showDownloadButton'], 'attach-file enables download button by default' );
	mcp_assert( true === $attached_existing['displayPreview'], 'attach-file enables inline PDF preview for admin by default' );

	// 15.2 Attach a newly uploaded local file directly via attach-file upload payload.
	$attached_upload = mcp_call(
		'attach-file',
		array(
			'pageId' => $attach_page_id,
			'upload' => array(
				'filename'      => 'release-notes.pdf',
				'contentBase64' => $pdf_b64,
				'mimeType'      => 'application/pdf',
				'title'         => 'Release Notes',
			),
			'downloadButtonText' => 'Download PDF',
			'displayPreview'     => false,
		)
	);
	mcp_assert( true === $attached_upload['createdMedia'], 'attach-file with upload creates a new Media Library item' );
	mcp_assert( $count_attachments() === $media_count_before + 1, 'Media Library count increments by 1 on new upload' );
	mcp_assert( false === $attached_upload['displayPreview'], 'Explicit displayPreview=false respected' );
	mcp_assert( 3 === $attached_upload['blockCount'], 'Page now contains intro paragraph + 2 file blocks' );

	$reloaded_attach_page = get_post( $attach_page_id );
	$parsed_attach_blocks = array_values(
		array_filter(
			parse_blocks( $reloaded_attach_page->post_content ),
			static fn( $b ) => ! empty( $b['blockName'] )
		)
	);
	mcp_assert( 3 === count( $parsed_attach_blocks ), 'Persisted post_content parses into 3 native blocks' );
	mcp_assert( 'core/file' === $parsed_attach_blocks[1]['blockName'], 'Second block is core/file' );
	mcp_assert( $uploaded_pdf['id'] === (int) $parsed_attach_blocks[1]['attrs']['id'], 'First File block links existing attachment ID' );
	mcp_assert( 'core/file' === $parsed_attach_blocks[2]['blockName'], 'Third block is core/file' );
	mcp_assert( $attached_upload['attachment']['id'] === (int) $parsed_attach_blocks[2]['attrs']['id'], 'Second File block links uploaded attachment ID' );
	mcp_assert( str_contains( $parsed_attach_blocks[1]['innerHTML'], 'wp-block-file__button wp-element-button' ), 'Native Gutenberg download button markup present' );
	mcp_assert( str_contains( $parsed_attach_blocks[1]['innerHTML'], '<object class="wp-block-file__embed"' ), 'PDF embed object present when displayPreview=true' );
	mcp_assert( ! str_contains( $parsed_attach_blocks[2]['innerHTML'], '<object' ), 'No object tag when displayPreview=false' );

	// Workspace reader strips <object> safely while keeping download links intact.
	$reader_html = wp_mem_document_render_content( $reloaded_attach_page );
	mcp_assert( ! str_contains( $reader_html, '<object' ), 'Workspace reader strips <object> from rendered HTML' );
	mcp_assert( str_contains( $reader_html, $uploaded_pdf['url'] ), 'Workspace reader preserves existing file download URL' );
	mcp_assert( str_contains( $reader_html, $attached_upload['downloadUrl'] ), 'Workspace reader preserves uploaded file download URL' );

	// 15.3 Security & validation denials for upload-media and attach-file.
	mcp_denied( 'upload-media', array( 'filename' => '../secret.pdf', 'contentBase64' => $pdf_b64 ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => '/etc/passwd', 'contentBase64' => $pdf_b64 ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'https://example.test/file.pdf', 'contentBase64' => $pdf_b64 ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'shell.php', 'contentBase64' => base64_encode( '<?php echo 1;' ) ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'xss.html', 'contentBase64' => base64_encode( '<script>alert(1)</script>' ) ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'vector.svg', 'contentBase64' => base64_encode( '<svg onload="alert(1)"></svg>' ) ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'spoofed.pdf', 'contentBase64' => base64_encode( '<html><body>not a pdf</body></html>' ) ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'fake.png', 'contentBase64' => base64_encode( 'not really a png' ) ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'wrong-mime.png', 'contentBase64' => $png_b64, 'mimeType' => 'application/pdf' ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'bad-b64.pdf', 'contentBase64' => 'not@@@valid!!!base64' ), 400 );
	mcp_denied( 'upload-media', array( 'filename' => 'datauri.pdf', 'contentBase64' => 'data:application/pdf;base64,' . $pdf_b64 ), 400 );
	$oversized_b64 = str_repeat( 'A', ( (int) ceil( wp_mem_mcp_content_max_upload_bytes() / 3 ) ) * 4 + 12 );
	mcp_denied( 'upload-media', array( 'filename' => 'too-large.pdf', 'contentBase64' => $oversized_b64 ), 413 );
	mcp_denied( 'attach-file', array( 'pageId' => $attach_page_id ), 400 );
	mcp_denied(
		'attach-file',
		array(
			'pageId'       => $attach_page_id,
			'attachmentId' => $uploaded_pdf['id'],
			'upload'       => array( 'filename' => 'both.pdf', 'contentBase64' => $pdf_b64 ),
		),
		400
	);
	mcp_denied( 'attach-file', array( 'pageId' => $attach_page_id, 'attachmentId' => $attach_page_id ), 403 );

	// 15.4 Guest editor (Subscriber with explicit wp-mem edit grant) + inaccessible attachment isolation.
	$guest_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'private',
			'post_title'   => 'Shared Guest Page',
			'post_content' => '<!-- wp:paragraph --><p>Collaborative draft.</p><!-- /wp:paragraph -->',
		),
		true
	);
	$secret_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'private',
			'post_title'   => 'Admin Secret Page',
			'post_content' => '<!-- wp:paragraph --><p>Top secret.</p><!-- /wp:paragraph -->',
		),
		true
	);
	$guest_pdf = mcp_call(
		'upload-media',
		array(
			'filename'      => 'shared-spec.pdf',
			'contentBase64' => $pdf_b64,
			'pageId'        => $guest_page_id,
		)
	);
	$secret_pdf = mcp_call(
		'upload-media',
		array(
			'filename'      => 'secret-audit.pdf',
			'contentBase64' => $pdf_b64,
			'pageId'        => $secret_page_id,
		)
	);
	$unattached_pdf = mcp_call(
		'upload-media',
		array(
			'filename'      => 'unattached-internal.pdf',
			'contentBase64' => $pdf_b64,
		)
	);
	$locked_page_id = wp_insert_post(
		array(
			'post_type'     => 'page',
			'post_status'   => 'publish',
			'post_title'    => 'Password Locked Page',
			'post_password' => 'secret-pass-42',
			'post_content'  => '<!-- wp:paragraph --><p>Locked.</p><!-- /wp:paragraph -->',
			'wp_mem_public' => true,
		),
		true
	);
	$locked_pdf = mcp_call(
		'upload-media',
		array(
			'filename'      => 'locked-doc.pdf',
			'contentBase64' => $pdf_b64,
			'pageId'        => $locked_page_id,
		)
	);
	$guest_img = mcp_call(
		'upload-media',
		array(
			'filename'      => 'guest-diagram.png',
			'contentBase64' => $png_b64,
			'mimeType'      => 'image/png',
			'altText'       => 'Guest diagram',
			'pageId'        => $guest_page_id,
		)
	);

	// Grant Subscriber (ID 3) an explicit wp-mem page-scoped edit grant on $guest_page_id.
	wp_mem_sharing_save_grants(
		$guest_page_id,
		array(
			array(
				'page_id'    => $guest_page_id,
				'user_id'    => 3,
				'level'      => 'edit',
				'via'        => 'invite',
				'granted_by' => 1,
				'created_at' => time(),
			),
		)
	);

	wp_set_current_user( 3 );
	// Reader without edit access cannot attach files to Admin's public page.
	mcp_denied( 'attach-file', array( 'pageId' => $attach_page_id, 'attachmentId' => $uploaded_pdf['id'] ), 403 );
	// Subscriber cannot upload new media (lacks upload_files).
	mcp_denied( 'upload-media', array( 'filename' => 'reader.pdf', 'contentBase64' => $pdf_b64 ), 403 );
	mcp_denied(
		'attach-file',
		array(
			'pageId' => $guest_page_id,
			'upload' => array( 'filename' => 'reader.pdf', 'contentBase64' => $pdf_b64 ),
		),
		403
	);
	// Subscriber with edit grant on $guest_page_id CANNOT attach Admin's secret, password-locked, or unattached PDFs.
	$guest_before = get_post( $guest_page_id )->post_content;
	mcp_denied( 'attach-file', array( 'pageId' => $guest_page_id, 'attachmentId' => $secret_pdf['id'] ), 403 );
	mcp_denied( 'attach-file', array( 'pageId' => $guest_page_id, 'attachmentId' => $locked_pdf['id'] ), 403 );
	mcp_denied( 'attach-file', array( 'pageId' => $guest_page_id, 'attachmentId' => $unattached_pdf['id'] ), 403 );
	mcp_assert( get_post( $guest_page_id )->post_content === $guest_before, 'Denied attachment attempts leave page untouched' );

	// Subscriber with edit grant CAN attach the PDF belonging to their shared page (no blanket edit_pages check),
	// and without unfiltered_html no privileged <object> markup is injected.
	$guest_attached = mcp_call(
		'attach-file',
		array(
			'pageId'         => $guest_page_id,
			'attachmentId'   => $guest_pdf['id'],
			'displayPreview' => true,
		)
	);
	mcp_assert( false === $guest_attached['displayPreview'], 'Unprivileged guest editor does not inject <object> preview' );
	mcp_assert( ! str_contains( get_post( $guest_page_id )->post_content, '<object' ), 'Saved guest page contains no <object> markup' );
	mcp_assert( str_contains( get_post( $guest_page_id )->post_content, $guest_pdf['url'] ), 'Saved guest page contains accessible download link' );

	// Guest editor can also insert accessible inline image on shared page and is denied inaccessible media.
	$guest_inserted = mcp_call(
		'insert-media',
		array(
			'pageId'       => $guest_page_id,
			'kind'         => 'auto',
			'attachmentId' => $guest_img['id'],
		)
	);
	mcp_assert( 'image' === $guest_inserted['kind'] && 'core/image' === $guest_inserted['blockName'], 'Guest editor inserts auto-detected image on shared page' );
	mcp_denied( 'insert-media', array( 'pageId' => $guest_page_id, 'kind' => 'file', 'attachmentId' => $secret_pdf['id'] ), 403 );

	// 15.5 Protected storage isolation, byte delivery, get-media, revocation, fail-closed, and visibility transitions.
	wp_set_current_user( 1 );
	$uploads_base_norm = rtrim( str_replace( '\\', '/', (string) realpath( wp_upload_dir()['basedir'] ) ), '/' ) . '/';
	$private_storage   = wp_mem_media_private_storage_dir();
	mcp_assert( is_array( $private_storage ) && ! empty( $private_storage['outsideWebroot'] ), 'Private media storage is outside webroot' );
	mcp_assert( defined( 'WP_MEM_PRIVATE_MEDIA_DIR' ) && realpath( (string) WP_MEM_PRIVATE_MEDIA_DIR ) === realpath( $private_storage['dir'] ), 'Uses the configured wp-config.php directory' );
	$private_base_norm = rtrim( str_replace( '\\', '/', (string) realpath( $private_storage['dir'] ) ), '/' ) . '/';

	// Public page upload stays in standard public uploads; private/locked/unattached workspace uploads stay strictly outside webroot.
	mcp_assert( 'public' === $uploaded_pdf['storage'] && false === $uploaded_pdf['isPrivate'] && true === $uploaded_pdf['publiclyRetrievable'], 'Public page PDF reports public storage' );
	mcp_assert( str_starts_with( str_replace( '\\', '/', (string) realpath( get_attached_file( $uploaded_pdf['id'] ) ) ), $uploads_base_norm ), 'Public page PDF resides in standard uploads' );

	foreach ( array( $guest_pdf, $secret_pdf, $locked_pdf, $unattached_pdf ) as $priv_item ) {
		mcp_assert( '' === $priv_item['uploadWarning'], 'No public URL warning for a protected file' );
		mcp_assert( 'protected' === $priv_item['storage'] && true === $priv_item['isPrivate'] && false === $priv_item['publiclyRetrievable'], 'Private upload reports protected private storage' );
		mcp_assert( str_contains( $priv_item['url'], 'wp_mem_media=' . $priv_item['id'] ), 'Private upload URL routes through protected endpoint' );
		$priv_path = (string) realpath( (string) get_attached_file( $priv_item['id'] ) );
		mcp_assert( '' !== $priv_path && str_starts_with( str_replace( '\\', '/', $priv_path ), $private_base_norm ), 'Private upload resides in protected storage outside webroot' );
		mcp_assert( ! str_starts_with( str_replace( '\\', '/', $priv_path ), $uploads_base_norm ), 'Private upload never resides inside public uploads' );
	}

	// Verify real protected byte delivery policy & byte ranges for owner, shared reader, unrelated reader, and signed-out visitor.
	$deliver_owner = wp_mem_media_prepare_delivery( $guest_pdf['id'], array( 'userId' => 1 ) );
	mcp_assert( true === $deliver_owner['ok'] && 200 === $deliver_owner['status'], 'Owner receives 200 for private PDF' );
	mcp_assert( $pdf_raw === (string) file_get_contents( $deliver_owner['filePath'] ), 'Owner delivered bytes match original PDF exactly' );
	mcp_assert( str_contains( $deliver_owner['headers']['Cache-Control'], 'no-store' ), 'Private delivery forbids proxy caching' );
	mcp_assert( 'nosniff' === $deliver_owner['headers']['X-Content-Type-Options'], 'Private delivery sets nosniff' );

	$deliver_range = wp_mem_media_prepare_delivery( $guest_pdf['id'], array( 'userId' => 1, 'range' => 'bytes=0-7' ) );
	mcp_assert( true === $deliver_range['ok'] && 206 === $deliver_range['status'] && 8 === $deliver_range['length'], 'Protected delivery supports HTTP byte ranges (206)' );
	$deliver_dl = wp_mem_media_prepare_delivery( $guest_pdf['id'], array( 'userId' => 1, 'download' => true ) );
	mcp_assert( true === $deliver_dl['ok'] && str_starts_with( $deliver_dl['headers']['Content-Disposition'], 'attachment;' ), 'Forced download sets attachment disposition' );

	$deliver_shared = wp_mem_media_prepare_delivery( $guest_pdf['id'], array( 'userId' => 3 ) );
	mcp_assert( true === $deliver_shared['ok'] && 200 === $deliver_shared['status'], 'Shared reader receives 200 for shared private PDF' );
	$deliver_secret_sub = wp_mem_media_prepare_delivery( $secret_pdf['id'], array( 'userId' => 3 ) );
	mcp_assert( false === $deliver_secret_sub['ok'] && 403 === $deliver_secret_sub['status'] && null === $deliver_secret_sub['filename'], 'Unrelated reader gets 403 and no metadata for private PDF' );
	$deliver_anon = wp_mem_media_prepare_delivery( $guest_pdf['id'], array( 'userId' => 0 ) );
	mcp_assert( false === $deliver_anon['ok'] && 401 === $deliver_anon['status'] && null === $deliver_anon['filename'], 'Signed-out visitor gets 401 and no metadata for private PDF' );

	// REST /wp/v2/media collection and single item must exclude unattached private & secret private attachments for unauthorized/anonymous callers.
	wp_set_current_user( 0 );
	$anon_media_single = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $unattached_pdf['id'] ) );
	mcp_assert( 401 === $anon_media_single->get_status(), 'Signed-out visitor denied /wp/v2/media/{id} for unattached private workspace upload' );
	$anon_media_list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) );
	$anon_media_ids  = is_array( $anon_media_list->get_data() ) ? array_column( $anon_media_list->get_data(), 'id' ) : array();
	mcp_assert( ! in_array( $unattached_pdf['id'], $anon_media_ids, true ) && ! in_array( $secret_pdf['id'], $anon_media_ids, true ), 'Signed-out /wp/v2/media collection omits private workspace files' );

	// Verify get-media ability (REST & MCP) for owner, shared reader, and denial after revocation.
	wp_set_current_user( 1 );
	$media_got_owner = mcp_call( 'get-media', array( 'attachmentId' => $guest_pdf['id'], 'includeContentBase64' => true ) );
	mcp_assert( true === $media_got_owner['contentIncluded'] && $pdf_raw === base64_decode( $media_got_owner['contentBase64'], true ), 'get-media returns exact PDF bytes to owner' );
	mcp_assert( 'protected' === $media_got_owner['storage'] && true === $media_got_owner['isPrivate'] && true === $media_got_owner['canPreviewPdf'] && true === $media_got_owner['storageProtected'], 'get-media reports accurate storage and PDF preview truth' );

	// Dedicated revocation fixture page so $guest_page_id remains intact for later #19 checks.
	$revoke_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'private',
			'post_title'   => 'Revocable Attachment Page',
			'post_content' => '<!-- wp:paragraph --><p>Private doc.</p><!-- /wp:paragraph -->',
		),
		true
	);
	$revoke_attached = mcp_call(
		'attach-file',
		array(
			'pageId' => $revoke_page_id,
			'upload' => array(
				'filename'      => 'revocable-brief.pdf',
				'contentBase64' => $pdf_b64,
				'mimeType'      => 'application/pdf',
			),
			'displayPreview' => true,
		)
	);
	$revoke_att_id = (int) $revoke_attached['attachment']['id'];
	mcp_assert( 'protected' === $revoke_attached['storage'] && true === $revoke_attached['isPrivate'], 'attach-file upload to private page uses protected storage' );

	wp_mem_sharing_save_grants(
		$revoke_page_id,
		array(
			array(
				'id'         => 'grt_media_15',
				'page_id'    => $revoke_page_id,
				'user_id'    => 3,
				'level'      => 'view',
				'via'        => 'direct',
				'granted_by' => 1,
				'created_at' => time(),
			),
		)
	);

	wp_set_current_user( 3 );
	$shared_got = mcp_call( 'get-media', array( 'attachmentId' => $revoke_att_id, 'includeContentBase64' => true ) );
	mcp_assert( true === $shared_got['contentIncluded'] && $pdf_raw === base64_decode( $shared_got['contentBase64'], true ), 'Shared reader downloads exact private bytes via get-media' );
	mcp_denied( 'get-media', array( 'attachmentId' => $secret_pdf['id'], 'includeContentBase64' => true ), 403 );
	mcp_denied( 'get-media', array( 'attachmentId' => $locked_pdf['id'] ), 403 );
	mcp_denied( 'get-media', array( 'attachmentId' => $unattached_pdf['id'] ), 403 );

	// Revoke grant -> immediate 403 on BOTH get-media AND direct byte delivery!
	wp_set_current_user( 1 );
	wp_mem_sharing_save_grants( $revoke_page_id, array() );
	wp_set_current_user( 3 );
	mcp_denied( 'get-media', array( 'attachmentId' => $revoke_att_id, 'includeContentBase64' => true ), 403 );
	$deliver_revoked = wp_mem_media_prepare_delivery( $revoke_att_id, array( 'userId' => 3 ) );
	mcp_assert( false === $deliver_revoked['ok'] && 403 === $deliver_revoked['status'] && null === $deliver_revoked['filename'], 'Revoked reader is immediately denied byte delivery (403)' );

	// Fail closed when protected storage is unconfigured or points inside the webroot; public uploads continue working.
	wp_set_current_user( 1 );
	$unconfigured_filter = static fn() => '';
	add_filter( 'wp_mem_private_media_dir', $unconfigured_filter, 99 );
	try {
		$unconf_res = mcp_response( 'upload-media', array( 'pageId' => $secret_page_id, 'filename' => 'blocked-unconf.pdf', 'contentBase64' => $pdf_b64 ) );
		mcp_assert( 503 === $unconf_res->get_status(), 'Private upload fails closed (503) when private storage is unconfigured' );
		$pub_still_ok = mcp_call( 'upload-media', array( 'pageId' => $attach_page_id, 'filename' => 'public-still-works.pdf', 'contentBase64' => $pdf_b64 ) );
		mcp_assert( 'public' === $pub_still_ok['storage'], 'Public page upload still succeeds when private storage is unconfigured' );
	} finally {
		remove_filter( 'wp_mem_private_media_dir', $unconfigured_filter, 99 );
	}

	$in_webroot_filter = static fn() => wp_upload_dir()['basedir'] . '/leaked-private';
	add_filter( 'wp_mem_private_media_dir', $in_webroot_filter, 99 );
	try {
		$in_web_res = mcp_response( 'upload-media', array( 'pageId' => $secret_page_id, 'filename' => 'blocked-webroot.pdf', 'contentBase64' => $pdf_b64 ) );
		mcp_assert( 503 === $in_web_res->get_status(), 'Private upload fails closed (503) when storage dir points inside webroot' );
	} finally {
		remove_filter( 'wp_mem_private_media_dir', $in_webroot_filter, 99 );
	}

	// Visibility transition: Public -> Private migrates exclusive child file out of public uploads; Private -> Public allows visitor delivery.
	$trans_page_id = wp_insert_post(
		array(
			'post_type'     => 'page',
			'post_status'   => 'publish',
			'post_title'    => 'Transitioning Attachment Page',
			'post_content'  => '<!-- wp:paragraph --><p>Starts public.</p><!-- /wp:paragraph -->',
			'wp_mem_public' => true,
		),
		true
	);
	$trans_file = mcp_call(
		'attach-file',
		array(
			'pageId' => $trans_page_id,
			'upload' => array(
				'filename'      => 'transition-doc.pdf',
				'contentBase64' => $pdf_b64,
				'mimeType'      => 'application/pdf',
			),
		)
	);
	$trans_att_id    = (int) $trans_file['attachment']['id'];
	$old_public_path = (string) get_attached_file( $trans_att_id );
	mcp_assert( 'public' === $trans_file['storage'] && is_file( $old_public_path ), 'File on public page starts in public uploads' );

	// Core keeps image-editor backup files outside the normal list of image sizes.
	$backup_name = wp_unique_filename( dirname( $old_public_path ), 'transition-original.jpg' );
	$backup_path = dirname( $old_public_path ) . '/' . $backup_name;
	file_put_contents( $backup_path, 'original-image-fixture' );
	update_post_meta( $trans_att_id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => $backup_name ) ) );
	wp_update_post( array( 'ID' => $trans_page_id, 'post_status' => 'private' ) );
	mcp_assert( wp_mem_media_is_private_stored( $trans_att_id ), 'Transitioning public page to private migrates exclusive child attachment to private storage' );
	mcp_assert( ! file_exists( $old_public_path ), 'Migrated public upload bytes are removed from webroot' );
	$private_backup = dirname( get_attached_file( $trans_att_id ) ) . '/' . $backup_name;
	mcp_assert( ! file_exists( $backup_path ) && is_file( $private_backup ) && 'original-image-fixture' === file_get_contents( $private_backup ), '#15 image editor backups move intact with the attachment' );
	mcp_assert( 401 === wp_mem_media_prepare_delivery( $trans_att_id, array( 'userId' => 0 ) )['status'], 'Signed-out visitor immediately denied after page becomes private' );

	wp_update_post( array( 'ID' => $trans_page_id, 'post_status' => 'publish', 'wp_mem_public' => true ) );
	mcp_assert( 200 === wp_mem_media_prepare_delivery( $trans_att_id, array( 'userId' => 0 ) )['status'], 'Signed-out visitor can download protected attachment after explicit public publish' );
	wp_update_post( array( 'ID' => $trans_page_id, 'post_status' => 'private' ) );
	mcp_assert( 401 === wp_mem_media_prepare_delivery( $trans_att_id, array( 'userId' => 0 ) )['status'], 'Signed-out visitor immediately denied again when reverted to private' );

	// Public reuse on a private page preserves public bytes and never falsely labels them as private.
	$reused_on_private = mcp_call( 'attach-file', array( 'pageId' => $revoke_page_id, 'attachmentId' => $uploaded_pdf['id'] ) );
	mcp_assert( false === $reused_on_private['createdMedia'] && 'public' === $reused_on_private['storage'] && false === $reused_on_private['isPrivate'] && true === $reused_on_private['publiclyRetrievable'], 'Public library item reused on private page honestly reports public storage' );

	// ========================================================================
	// #16 – Display images, files, audio and video in the page
	// ========================================================================
	wp_set_current_user( 1 );

	$media_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Inline Media Showcase',
			'post_content' => '<!-- wp:paragraph --><p>Media overview</p><!-- /wp:paragraph -->',
			'wp_mem_public' => true,
		),
		true
	);
	mcp_assert( ! is_wp_error( $media_page_id ) && $media_page_id > 0, 'Inline media showcase page created' );

	$img_main = mcp_call(
		'upload-media',
		array(
			'filename'      => 'arch.png',
			'contentBase64' => $png_b64,
			'mimeType'      => 'image/png',
			'altText'       => 'System diagram',
			'pageId'        => $media_page_id,
		)
	);
	$img_step1 = mcp_call(
		'upload-media',
		array(
			'filename'      => 'step1.png',
			'contentBase64' => $png_b64,
			'mimeType'      => 'image/png',
			'altText'       => 'Step one',
			'pageId'        => $media_page_id,
		)
	);
	$img_step2 = mcp_call(
		'upload-media',
		array(
			'filename'      => 'step2.png',
			'contentBase64' => $png_b64,
			'mimeType'      => 'image/png',
			'altText'       => 'Step two',
			'pageId'        => $media_page_id,
		)
	);
	$audio_item = mcp_call(
		'upload-media',
		array(
			'filename'      => 'briefing.wav',
			'contentBase64' => $wav_b64,
			'mimeType'      => 'audio/wav',
			'pageId'        => $media_page_id,
		)
	);
	$video_item = mcp_call(
		'upload-media',
		array(
			'filename'      => 'demo.webm',
			'contentBase64' => $webm_b64,
			'mimeType'      => 'video/webm',
			'pageId'        => $media_page_id,
		)
	);
	$pdf_item = mcp_call(
		'upload-media',
		array(
			'filename'      => 'spec.pdf',
			'contentBase64' => $pdf_b64,
			'mimeType'      => 'application/pdf',
			'title'         => 'Architecture Spec',
			'pageId'        => $media_page_id,
		)
	);

	// Insert every media block kind: image, gallery, audio, video, file/PDF, plus auto-detection.
	$res_img = mcp_call(
		'insert-media',
		array(
			'pageId'       => $media_page_id,
			'kind'         => 'image',
			'attachmentId' => $img_main['id'],
			'caption'      => 'High-level system diagram',
		)
	);
	mcp_feature( 16 );
	mcp_assert( 'core/image' === $res_img['blockName'] && 'inline-image' === $res_img['display'], 'Image block inserted' );

	$res_gallery = mcp_call(
		'insert-media',
		array(
			'pageId'        => $media_page_id,
			'kind'          => 'gallery',
			'attachmentIds' => array( $img_step1['id'], $img_step2['id'] ),
			'columns'       => 2,
			'caption'       => 'Setup steps',
		)
	);
	mcp_assert( 'core/gallery' === $res_gallery['blockName'] && 'image-grid' === $res_gallery['display'], 'Gallery block inserted' );
	mcp_assert( 2 === count( $res_gallery['items'] ), 'Gallery contains 2 image items' );

	$res_audio = mcp_call(
		'insert-media',
		array(
			'pageId'       => $media_page_id,
			'kind'         => 'audio',
			'attachmentId' => $audio_item['id'],
			'preload'      => 'metadata',
		)
	);
	mcp_assert( 'core/audio' === $res_audio['blockName'] && 'audio-player' === $res_audio['display'], 'Audio block inserted' );
	mcp_assert( true === $res_audio['controls'], 'Audio block includes playback controls' );

	$res_video = mcp_call(
		'insert-media',
		array(
			'pageId'       => $media_page_id,
			'kind'         => 'video',
			'attachmentId' => $video_item['id'],
			'playsInline'  => true,
		)
	);
	mcp_assert( 'core/video' === $res_video['blockName'] && 'video-player' === $res_video['display'], 'Video block inserted' );
	mcp_assert( true === $res_video['controls'], 'Video block includes playback controls' );

	$res_pdf = mcp_call(
		'insert-media',
		array(
			'pageId'         => $media_page_id,
			'kind'           => 'file',
			'attachmentId'   => $pdf_item['id'],
			'displayPreview' => true,
		)
	);
	mcp_assert( 'core/file' === $res_pdf['blockName'] && 'inline-pdf' === $res_pdf['display'], 'PDF file block inserted with inline-pdf display' );
	mcp_assert( true === $res_pdf['downloadable'] && true === $res_pdf['displayPreview'], 'PDF block is downloadable with preview enabled' );

	// Reopen persisted media via list-page-media and inspect raw + rendered markup.
	$listed_media = mcp_call( 'list-page-media', array( 'pageId' => $media_page_id ) );
	mcp_assert( 5 === $listed_media['count'], 'list-page-media returns all 5 persisted media blocks' );
	mcp_assert(
		array( 'image', 'gallery', 'audio', 'video', 'file' ) === array_column( $listed_media['media'], 'kind' ),
		'Persisted media blocks retain exact document order'
	);
	mcp_assert( 'System diagram' === $listed_media['media'][0]['alt'], 'Persisted image retains accessible alt text' );
	mcp_assert( 'High-level system diagram' === $listed_media['media'][0]['caption'], 'Persisted image retains caption' );
	mcp_assert( 2 === count( $listed_media['media'][1]['items'] ), 'Persisted gallery retains both nested images' );
	mcp_assert( 'Step one' === $listed_media['media'][1]['items'][0]['alt'], 'Gallery item 1 retains alt text' );
	mcp_assert( 'Step two' === $listed_media['media'][1]['items'][1]['alt'], 'Gallery item 2 retains alt text' );
	mcp_assert( true === $listed_media['media'][2]['controls'], 'Persisted audio retains controls' );
	mcp_assert( true === $listed_media['media'][3]['controls'], 'Persisted video retains controls' );
	mcp_assert( 'inline-pdf' === $listed_media['media'][4]['display'] && true === $listed_media['media'][4]['downloadable'], 'Persisted PDF retains inline-pdf and download link' );

	$media_post   = get_post( $media_page_id );
	$frontend_out = apply_filters( 'the_content', $media_post->post_content );
	$reader_out   = wp_mem_document_render_content( $media_post );
	mcp_assert( str_contains( $frontend_out, '<img' ) && str_contains( $frontend_out, 'alt="System diagram"' ), 'Frontend renders inline image' );
	mcp_assert( str_contains( $frontend_out, 'wp-block-gallery' ) && str_contains( $frontend_out, 'columns-2' ), 'Frontend renders 2-column gallery' );
	mcp_assert( 1 === preg_match( '/<audio\b[^>]*\bcontrols\b/i', $frontend_out ), 'Frontend renders audio player with controls' );
	mcp_assert( 1 === preg_match( '/<video\b[^>]*\bcontrols\b/i', $frontend_out ), 'Frontend renders video player with controls' );
	mcp_assert( 1 === preg_match( '/<object\b[^>]*\bclass="[^"]*\bwp-block-file__embed\b[^"]*"[^>]*\btype="application\/pdf"/i', $frontend_out ), 'Frontend renders inline PDF object' );
	mcp_assert( ! str_contains( $reader_out, '<object' ) && str_contains( $reader_out, 'wp-block-file__button' ), 'Workspace reader strips <object> and keeps PDF download button' );
	mcp_assert( str_contains( $reader_out, '<audio' ) && str_contains( $reader_out, '<video' ), 'Workspace reader keeps safe audio and video players' );

	// Incompatible MIME types and unauthorized attachment IDs must fail without changing the page.
	$snapshot_media_content = $media_post->post_content;
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'image', 'attachmentId' => $pdf_item['id'] ), 400 );
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'audio', 'attachmentId' => $img_main['id'] ), 400 );
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'video', 'attachmentId' => $audio_item['id'] ), 400 );
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'gallery', 'attachmentIds' => array( $img_step1['id'], $pdf_item['id'] ) ), 400 );
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'image', 'attachmentIds' => array( $img_step1['id'], $img_step2['id'] ) ), 400 );
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'image', 'attachmentId' => $img_main['id'], 'position' => 99 ), 400 );
	mcp_assert( get_post( $media_page_id )->post_content === $snapshot_media_content, 'Incompatible media rejections do not modify saved document' );

	// Verify auto-detection and explicit position insertion (position=0 inserts ahead of existing blocks).
	$auto_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'Auto Media Positioning',
			'post_content' => '<!-- wp:paragraph --><p>Anchor paragraph</p><!-- /wp:paragraph -->',
		),
		true
	);
	$auto_gallery = mcp_call(
		'insert-media',
		array(
			'pageId'        => $auto_page_id,
			'attachmentIds' => array( $img_step1['id'], $img_step2['id'] ),
			'position'      => 0,
		)
	);
	mcp_assert( 'gallery' === $auto_gallery['kind'] && 0 === $auto_gallery['blockIndex'], 'Auto-detection selects gallery for multiple images at position 0' );
	$auto_pdf = mcp_call(
		'insert-media',
		array(
			'pageId'       => $auto_page_id,
			'attachmentId' => $pdf_item['id'],
		)
	);
	mcp_assert( 'file' === $auto_pdf['kind'] && 2 === $auto_pdf['blockIndex'], 'Auto-detection selects file for PDF and appends at end' );

	// Unauthorized reader cannot insert media or read media on Admin's private secret page.
	wp_set_current_user( 3 );
	mcp_denied( 'insert-media', array( 'pageId' => $media_page_id, 'kind' => 'image', 'attachmentId' => $img_main['id'] ), 403 );
	mcp_denied( 'list-page-media', array( 'pageId' => $secret_page_id ), 403 );
	// Reader CAN inspect media on a published readable page, and REST/MCP preview metadata matches what reader can open.
	$reader_media = mcp_call( 'list-page-media', array( 'pageId' => $media_page_id ) );
	mcp_assert( 5 === $reader_media['count'], 'Authorized reader can inspect media blocks on published page' );
	mcp_assert( 'inline-pdf' === $reader_media['media'][4]['display'] && true === $reader_media['media'][4]['displayPreview'], 'list-page-media reports inline-pdf for validated PDF' );
	$reader_doc_payload = mcp_call( 'get-document', array( 'pageId' => $media_page_id ) );
	mcp_assert( 1 === count( $reader_doc_payload['pdfPreviews'] ) && $pdf_item['id'] === (int) $reader_doc_payload['pdfPreviews'][0]['attachmentId'], 'get-document pdfPreviews matches validated PDF preview' );
	mcp_assert( str_contains( $reader_doc_payload['html'], 'data-wp-mem-pdf-preview="' . $reader_doc_payload['pdfPreviews'][0]['slotId'] . '"' ), 'Sanitized reader HTML includes matching PDF preview slot' );
	mcp_assert( ! str_contains( $reader_doc_payload['html'], '<object' ), 'Sanitized reader HTML still strips raw <object> tags' );

	// 16.2 Safe attachment PDF preview enforcement: valid private PDF previews, while disabled preview, non-PDF,
	// external unvalidated File URLs, arbitrary raw embeds, and denied sibling PDFs never produce a preview.
	wp_set_current_user( 1 );
	$preview_test_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'private',
			'post_title'   => 'PDF Preview Validation Page',
			'post_content' => '<!-- wp:paragraph --><p>Preview check.</p><!-- /wp:paragraph -->',
		),
		true
	);
	$valid_priv_pdf = mcp_call(
		'attach-file',
		array(
			'pageId' => $preview_test_page,
			'upload' => array(
				'filename'      => 'approved-preview.pdf',
				'contentBase64' => $pdf_b64,
				'mimeType'      => 'application/pdf',
				'title'         => 'Approved Preview',
			),
			'displayPreview' => true,
		)
	);
	$disabled_priv_pdf = mcp_call(
		'attach-file',
		array(
			'pageId' => $preview_test_page,
			'upload' => array(
				'filename'      => 'disabled-preview.pdf',
				'contentBase64' => $pdf_b64,
				'mimeType'      => 'application/pdf',
				'title'         => 'Disabled Preview',
			),
			'displayPreview' => false,
		)
	);
	$txt_file = mcp_call(
		'upload-media',
		array(
			'pageId'        => $preview_test_page,
			'filename'      => 'plain-notes.txt',
			'contentBase64' => base64_encode( "Plain text notes\n" ),
			'mimeType'      => 'text/plain',
		)
	);
	// Append: tampered non-PDF with displayPreview=true, unvalidated external File block (id=0),
	// raw injected <object>/<iframe>, and unauthorized sibling secret PDF block.
	$extra_blocks = implode(
		"\n\n",
		array(
			sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf"></object><a href="%2$s">Tampered Text</a></div><!-- /wp:file -->',
				$txt_file['id'],
				esc_url_raw( $txt_file['url'] )
			),
			'<!-- wp:file {"id":0,"href":"https://evil.example/external.pdf","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="https://evil.example/external.pdf" type="application/pdf"></object><a href="https://evil.example/external.pdf">External PDF</a></div><!-- /wp:file -->',
			'<!-- wp:html --><object class="wp-block-file__embed" data="https://evil.example/raw.html" type="text/html"></object><iframe src="https://evil.example/frame"></iframe><!-- /wp:html -->',
			sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf"></object><a href="%2$s">Secret Sibling PDF</a></div><!-- /wp:file -->',
				$secret_pdf['id'],
				esc_url_raw( $secret_pdf['url'] )
			),
		)
	);
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $preview_test_page,
				'post_content' => get_post( $preview_test_page )->post_content . "\n\n" . $extra_blocks,
			)
		)
	);
	wp_mem_sharing_save_grants(
		$preview_test_page,
		array(
			array(
				'id'         => 'grt_pdf_16',
				'page_id'    => $preview_test_page,
				'user_id'    => 3,
				'level'      => 'view',
				'via'        => 'direct',
				'granted_by' => 1,
				'created_at' => time(),
			),
		)
	);

	wp_set_current_user( 3 );
	$shared_doc_16   = mcp_call( 'get-document', array( 'pageId' => $preview_test_page ) );
	$shared_media_16 = mcp_call( 'list-page-media', array( 'pageId' => $preview_test_page ) );
	mcp_assert( ! str_contains( $shared_doc_16['html'], '<object' ) && ! str_contains( $shared_doc_16['html'], '<iframe' ), 'Arbitrary <object> and <iframe> embeds are stripped from reader HTML' );
	mcp_assert( ! str_contains( $shared_doc_16['html'], 'Secret Sibling PDF' ), 'Denied sibling private PDF block is stripped from reader HTML' );
	mcp_assert( 1 === count( $shared_doc_16['pdfPreviews'] ), 'Only the 1 validated, authorized core File PDF receives a reader preview' );
	mcp_assert( $valid_priv_pdf['attachment']['id'] === (int) $shared_doc_16['pdfPreviews'][0]['attachmentId'], 'Preview matches the authorized private PDF attachment' );
	mcp_assert( 'protected' === $shared_doc_16['pdfPreviews'][0]['storage'] && true === $shared_doc_16['pdfPreviews'][0]['isPrivate'], 'Private PDF preview preserves protected storage status' );

	// Match list-page-media 1-to-1 with what the same shared account can open.
	$inline_entries = array_values( array_filter( $shared_media_16['media'], static fn( $m ) => 'inline-pdf' === $m['display'] ) );
	mcp_assert( 1 === count( $inline_entries ) && $valid_priv_pdf['attachment']['id'] === (int) $inline_entries[0]['attachmentId'], 'list-page-media reports inline-pdf only for the validated authorized PDF' );
	$listed_att_ids = array_column( $shared_media_16['media'], 'attachmentId' );
	mcp_assert( ! in_array( $secret_pdf['id'], $listed_att_ids, true ), 'list-page-media omits denied sibling private PDF' );
	$disabled_entry = array_values( array_filter( $shared_media_16['media'], static fn( $m ) => (int) $m['attachmentId'] === (int) $disabled_priv_pdf['attachment']['id'] ) );
	mcp_assert( 1 === count( $disabled_entry ) && 'download-link' === $disabled_entry[0]['display'] && false === $disabled_entry[0]['displayPreview'], 'Disabled PDF preview reports download-link' );
	$txt_entry = array_values( array_filter( $shared_media_16['media'], static fn( $m ) => (int) $m['attachmentId'] === (int) $txt_file['id'] ) );
	mcp_assert( 1 === count( $txt_entry ) && 'download-link' === $txt_entry[0]['display'] && false === $txt_entry[0]['displayPreview'], 'Non-PDF file reports download-link even if block attributes are tampered' );
	$ext_entry = array_values( array_filter( $shared_media_16['media'], static fn( $m ) => 0 === (int) $m['attachmentId'] ) );
	mcp_assert( 1 === count( $ext_entry ) && 'download-link' === $ext_entry[0]['display'] && false === $ext_entry[0]['displayPreview'], 'Unvalidated external File URL (id=0) never reports inline-pdf' );

	// ========================================================================
	// #18 – High-contrast reading and editing
	// ========================================================================
	wp_set_current_user( 1 );
	$contrast_page_content_before = get_post( $media_page_id )->post_content;

	$c_initial = mcp_call( 'get-contrast' );
	mcp_feature( 18 );
	mcp_assert( false === $c_initial['enabled'] && 'standard' === $c_initial['mode'], 'Admin contrast starts in standard mode' );
	mcp_assert( 'user-site' === $c_initial['scope'], 'Contrast reports user-site scope' );
	mcp_assert( str_contains( $c_initial['systemModeInteraction'], 'prefers-contrast' ), 'Contrast explains prefers-contrast interaction' );
	mcp_assert( str_contains( $c_initial['systemModeInteraction'], 'forced-colors' ), 'Contrast explains forced-colors interaction' );
	mcp_assert( '#000000' === $c_initial['tokens']['text'] && '#ffffff' === $c_initial['tokens']['background'], 'WCAG AAA contrast tokens returned' );
	mcp_assert( '#ffffff' === $c_initial['tokens']['selectionText'] && '#000000' === $c_initial['tokens']['selectionBackground'], '#18 contrast tokens pair selection foreground and background' );
	mcp_assert(
		home_url( '/' ) . '#/edit/' . $media_page_id === wp_mem_feature_18_resolve_redirect( home_url( '/' ), '#/edit/' . $media_page_id, home_url( '/' ) ),
		'#18 contrast redirect helper preserves active editor route'
	);
	mcp_assert(
		home_url( '/' ) . '#/database/4/view_calendar?month=2027-01' === wp_mem_feature_18_resolve_redirect( home_url( '/' ), '#/database/4/view_calendar?month=2027-01', home_url( '/' ) ),
		'#413 contrast redirect helper preserves saved database calendar month'
	);
	mcp_assert(
		home_url( '/' ) . '#/database/4?month=2027-01' === wp_mem_feature_18_resolve_redirect( home_url( '/' ), '#/database/4?month=2027-01', home_url( '/' ) ),
		'#413 contrast redirect helper preserves default database calendar month'
	);
	mcp_assert(
		home_url( '/?page_id=' . $media_page_id ) . '#section-2' === wp_mem_feature_18_resolve_redirect( home_url( '/?page_id=' . $media_page_id ), '#section-2', home_url( '/' ) ),
		'#413 contrast redirect helper preserves document anchor'
	);
	mcp_assert(
		home_url( '/' ) === wp_mem_feature_18_resolve_redirect( home_url( '/' ), '#/database/4/view_calendar?month=2027-13', home_url( '/' ) ),
		'#413 contrast redirect helper rejects malformed calendar month'
	);
	mcp_assert(
		home_url( '/' ) === wp_mem_feature_18_resolve_redirect( home_url( '/' ), '#/database/4/view_calendar?month=0000-01', home_url( '/' ) ),
		'#413 contrast redirect helper rejects zero year calendar month'
	);
	mcp_assert(
		home_url( '/' ) === wp_mem_feature_18_resolve_redirect( home_url( '/' ), '#/read/' . $media_page_id . '?month=2027-01', home_url( '/' ) ),
		'#413 contrast redirect helper rejects calendar month on non-database route'
	);
	mcp_assert(
		home_url( '/' ) === wp_mem_feature_18_resolve_redirect( 'https://evil.invalid/phish', '#/database/4/view_calendar?month=2027-01', home_url( '/' ) ),
		'#413 contrast redirect helper rejects cross-origin referer even with valid calendar route'
	);
	mcp_assert(
		home_url( '/' ) === wp_mem_feature_18_resolve_redirect( 'https://evil.invalid/phish', '#/read/' . $media_page_id, home_url( '/' ) ),
		'#18 contrast redirect helper rejects cross-origin referer'
	);

	$c_on = mcp_call( 'set-contrast', array( 'enabled' => true ) );
	mcp_assert( true === $c_on['enabled'] && 'high-contrast' === $c_on['mode'], 'Admin enables high-contrast mode' );
	// Idempotent repeat call must also succeed cleanly.
	$c_on_again = mcp_call( 'set-contrast', array( 'enabled' => true ) );
	mcp_assert( true === $c_on_again['enabled'], 'set-contrast is idempotent when already enabled' );
	mcp_assert( true === mcp_call( 'get-contrast' )['enabled'], 'Persisted high-contrast state reads back as true' );
	mcp_assert( true === wp_mem_feature_18_is_high_contrast_enabled( 1 ), 'Feature 18 helper reflects enabled state for user 1' );

	// Another user (Editor ID 2) remains completely unaffected.
	wp_set_current_user( 2 );
	$editor_contrast = mcp_call( 'get-contrast' );
	mcp_assert( false === $editor_contrast['enabled'] && 'standard' === $editor_contrast['mode'], 'Editor account stays in standard mode' );

	// Subscriber (ID 3) can independently enable contrast for their own account.
	wp_set_current_user( 3 );
	$sub_on = mcp_call( 'set-contrast', array( 'enabled' => true ) );
	mcp_assert( true === $sub_on['enabled'], 'Subscriber enables their own high-contrast preference' );

	// Admin turns contrast back off; Subscriber stays enabled, Editor stays disabled, page unchanged.
	wp_set_current_user( 1 );
	$c_off = mcp_call( 'set-contrast', array( 'enabled' => false ) );
	mcp_assert( false === $c_off['enabled'] && 'standard' === $c_off['mode'], 'Admin disables high-contrast mode' );
	mcp_assert( false === mcp_call( 'get-contrast' )['enabled'], 'Persisted state reads back as false for admin' );
	mcp_assert( true === wp_mem_feature_18_is_high_contrast_enabled( 3 ), 'Subscriber contrast remains enabled after admin toggles off' );
	mcp_assert( false === wp_mem_feature_18_is_high_contrast_enabled( 2 ), 'Editor contrast remains disabled' );
	mcp_assert( get_post( $media_page_id )->post_content === $contrast_page_content_before, 'Toggling contrast never alters saved documents' );

	// Reject caller-supplied userId override (additionalProperties: false) and unauthenticated calls.
	mcp_denied( 'get-contrast', array( 'userId' => 2 ), 400 );
	mcp_denied( 'set-contrast', array( 'enabled' => true, 'userId' => 2 ), 400 );
	wp_set_current_user( 0 );
	mcp_denied( 'get-contrast' );
	mcp_denied( 'set-contrast', array( 'enabled' => true ) );

	// ========================================================================
	// #19 – Reusable page templates (independent unsynced WordPress patterns)
	// ========================================================================
	wp_set_current_user( 1 );

	// Seed a synced pattern and a trashed unsynced pattern to verify strict filtering.
	$synced_pattern_id = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			'post_title'   => 'Synced Footer Banner',
			'post_content' => '<!-- wp:paragraph --><p>Synced content.</p><!-- /wp:paragraph -->',
		),
		true
	);
	$trashed_pattern_id = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'trash',
			'post_title'   => 'Trashed Template',
			'post_content' => '<!-- wp:paragraph --><p>Deleted template.</p><!-- /wp:paragraph -->',
		),
		true
	);
	update_post_meta( $trashed_pattern_id, 'wp_pattern_sync_status', 'unsynced' );

	// 19.1 Create an unsynced pattern template from native Gutenberg block markup.
	$brief_v1_markup = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Original Brief</h2>\n<!-- /wp:heading -->\n\n"
		. "<!-- wp:paragraph -->\n<p>Initial summary prompt.</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:list -->\n<ul class=\"wp-block-list\"><li>Wins</li><li>Blockers</li></ul>\n<!-- /wp:list -->";

	$tpl = mcp_call(
		'create-page-template',
		array(
			'title'   => 'Project Brief Template',
			'content' => $brief_v1_markup,
		)
	);
	mcp_feature( 19 );
	mcp_assert( $tpl['id'] > 0 && false === $tpl['synced'], 'create-page-template creates unsynced pattern' );
	mcp_assert( 'wp_block' === get_post_type( $tpl['id'] ), 'Template stored as native wp_block post' );
	mcp_assert( 'unsynced' === get_post_meta( $tpl['id'], 'wp_pattern_sync_status', true ), 'wp_pattern_sync_status meta set to unsynced' );
	mcp_assert( 3 === $tpl['blockCount'], 'Template contains 3 top-level blocks' );

	// 19.2 Create a second template from an existing readable source page.
	$source_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'private',
			'post_title'   => 'Meeting Source Page',
			'post_content' => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Agenda</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Add topics here.</p>\n<!-- /wp:paragraph -->",
		),
		true
	);
	$source_block_ids = $extract_block_ids( get_post( $source_page_id )->post_content );
	$tpl_from_page    = mcp_call(
		'create-page-template',
		array(
			'title'        => 'Weekly Meeting Agenda',
			'sourcePageId' => $source_page_id,
			'status'       => 'private',
		)
	);
	mcp_assert( 'private' === $tpl_from_page['status'] && false === $tpl_from_page['synced'], 'Private template created from source page' );
	$tpl_from_page_ids = $extract_block_ids( $tpl_from_page['content'] );
	mcp_assert( ! empty( $tpl_from_page_ids ) && empty( array_intersect( $source_block_ids, $tpl_from_page_ids ) ), 'Template copied from source page gets fresh block IDs' );

	// 19.3 List and read templates; synced & trashed patterns must be excluded.
	$tpl_list     = mcp_call( 'list-page-templates' );
	$listed_ids   = array_column( $tpl_list['templates'], 'id' );
	mcp_assert( in_array( $tpl['id'], $listed_ids, true ), 'Published unsynced template appears in list' );
	mcp_assert( in_array( $tpl_from_page['id'], $listed_ids, true ), 'Private unsynced template visible to owner' );
	mcp_assert( ! in_array( $synced_pattern_id, $listed_ids, true ), 'Synced pattern excluded from page templates list' );
	mcp_assert( ! in_array( $trashed_pattern_id, $listed_ids, true ), 'Trashed pattern excluded from page templates list' );

	$filtered_list = mcp_call( 'list-page-templates', array( 'search' => 'Brief' ) );
	mcp_assert( 1 === $filtered_list['total'] && $tpl['id'] === $filtered_list['templates'][0]['id'], 'list-page-templates search filter narrows results' );

	$tpl_read = mcp_call( 'get-page-template', array( 'templateId' => $tpl['id'] ) );
	mcp_assert( 'Project Brief Template' === $tpl_read['title'] && false === $tpl_read['synced'], 'get-page-template returns full template' );
	mcp_assert( str_contains( $tpl_read['content'], 'Original Brief' ), 'get-page-template returns stored block markup' );
	$template_v1_ids = $extract_block_ids( $tpl_read['content'] );

	// Synced, trashed, and non-pattern IDs are rejected on get/update/apply.
	mcp_denied( 'get-page-template', array( 'templateId' => $synced_pattern_id ), 403 );
	mcp_denied( 'get-page-template', array( 'templateId' => $trashed_pattern_id ), 403 );
	mcp_denied( 'get-page-template', array( 'templateId' => $attach_page_id ), 403 );
	mcp_denied( 'update-page-template', array( 'templateId' => $synced_pattern_id, 'title' => 'Nope' ), 403 );
	mcp_denied( 'apply-page-template', array( 'templateId' => $synced_pattern_id ), 403 );

	// 19.4 Create Page 1 from v1 template, update template to v2, then create Page 2.
	$early = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $tpl['id'],
			'title'      => 'Early Brief',
			'parentId'   => $attach_page_id,
		)
	);
	mcp_assert( true === $early['created'] && 'draft' === $early['status'], 'apply-page-template creates private draft page by default' );
	mcp_assert( $attach_page_id === $early['parentId'], 'apply-page-template honors validated parentId' );
	mcp_assert( false === $early['synced'], 'Applied page is independent (synced=false)' );
	mcp_assert( ! empty( $early['blockIds'] ) && empty( array_intersect( $template_v1_ids, $early['blockIds'] ) ), 'Page 1 receives fresh block IDs distinct from template' );

	$early_post = get_post( $early['pageId'] );
	mcp_assert( str_contains( $early_post->post_content, 'Original Brief' ), 'Page 1 contains v1 template defaults' );
	mcp_assert( ! str_contains( $early_post->post_content, '<!-- wp:block' ), 'Page 1 does not contain a synced wp:block reference' );

	// Update template defaults to v2.
	$brief_v2_markup = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Revised Brief</h2>\n<!-- /wp:heading -->\n\n"
		. "<!-- wp:paragraph -->\n<p>Updated Q4 summary prompt.</p>\n<!-- /wp:paragraph -->";
	$tpl_v2 = mcp_call(
		'update-page-template',
		array(
			'templateId' => $tpl['id'],
			'content'    => $brief_v2_markup,
		)
	);
	mcp_assert( str_contains( $tpl_v2['content'], 'Revised Brief' ), 'update-page-template persists revised content' );
	mcp_assert( 'unsynced' === get_post_meta( $tpl['id'], 'wp_pattern_sync_status', true ), 'Updated template remains unsynced' );

	// Create Page 2 from updated template.
	$later = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $tpl['id'],
			'title'      => 'Later Brief',
		)
	);
	mcp_assert( true === $later['created'] && $later['pageId'] !== $early['pageId'], 'Second page created cleanly' );
	mcp_assert( ! empty( $later['blockIds'] ) && empty( array_intersect( $early['blockIds'], $later['blockIds'] ) ), 'Page 2 block IDs are distinct from Page 1 block IDs' );

	$early_after = get_post( $early['pageId'] );
	$later_after = get_post( $later['pageId'] );
	mcp_assert( str_contains( $early_after->post_content, 'Original Brief' ) && ! str_contains( $early_after->post_content, 'Revised Brief' ), 'Page 1 remains independent and unaffected by template update' );
	mcp_assert( str_contains( $later_after->post_content, 'Revised Brief' ) && ! str_contains( $later_after->post_content, 'Original Brief' ), 'Page 2 includes the new template defaults' );

	// Apply template into an existing page with append mode.
	$existing_target_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'Append Target',
			'post_content' => '<!-- wp:paragraph --><p>Existing intro.</p><!-- /wp:paragraph -->',
		),
		true
	);
	$existing_ids_before = $extract_block_ids( get_post( $existing_target_id )->post_content );
	$appended            = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $tpl['id'],
			'pageId'     => $existing_target_id,
			'insertMode' => 'append',
		)
	);
	mcp_assert( false === $appended['created'] && 3 === $appended['blockCount'], 'Template appended into existing page' );
	mcp_assert( empty( array_intersect( $existing_ids_before, $appended['blockIds'] ) ), 'Appended blocks have fresh non-colliding block IDs' );
	$appended_content = get_post( $existing_target_id )->post_content;
	mcp_assert( str_contains( $appended_content, 'Existing intro.' ) && str_contains( $appended_content, 'Revised Brief' ), 'Existing content preserved alongside applied template blocks' );

	// 19.5 Reject missing/inaccessible parentId instead of silently creating a top-level page.
	$trashed_parent = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'trash',
			'post_title'  => 'Trashed Parent',
		),
		true
	);
	mcp_denied( 'apply-page-template', array( 'templateId' => $tpl['id'], 'parentId' => $trashed_parent ), 403 );
	mcp_denied( 'apply-page-template', array( 'templateId' => $tpl['id'], 'parentId' => 999999 ), 403 );

	// 19.6 Reject privileged/unsafe markup in template create & update.
	mcp_denied( 'create-page-template', array( 'title' => 'Bad Script', 'content' => '<!-- wp:paragraph --><p><script>alert(1)</script></p><!-- /wp:paragraph -->' ), 400 );
	mcp_denied( 'create-page-template', array( 'title' => 'Bad HTML Block', 'content' => '<!-- wp:html --><div>raw</div><!-- /wp:html -->' ), 400 );
	mcp_denied( 'create-page-template', array( 'title' => 'Bad Shortcode', 'content' => '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->' ), 400 );
	mcp_denied( 'create-page-template', array( 'title' => 'Bad Synced Ref', 'content' => '<!-- wp:block {"ref":' . $synced_pattern_id . '} /-->' ), 400 );
	mcp_denied( 'create-page-template', array( 'title' => 'Bad JS Link', 'content' => '<!-- wp:paragraph --><p><a href="javascript:alert(1)">click</a></p><!-- /wp:paragraph -->' ), 400 );
	mcp_denied( 'create-page-template', array( 'title' => 'Bad JSON Attr', 'content' => '<!-- wp:file {"href":"javascript:alert(1)"} --><div class="wp-block-file"></div><!-- /wp:file -->' ), 400 );
	mcp_denied( 'update-page-template', array( 'templateId' => $tpl['id'], 'content' => '<!-- wp:paragraph --><p onclick="alert(1)">hi</p><!-- /wp:paragraph -->' ), 400 );
	mcp_denied( 'update-page-template', array( 'templateId' => $tpl['id'] ), 400 );
	$tpl_renamed = mcp_call( 'update-page-template', array( 'templateId' => $tpl['id'], 'title' => 'Project Brief Template v2' ) );
	mcp_assert( 'Project Brief Template v2' === $tpl_renamed['title'], 'update-page-template supports title-only updates' );

	// 19.7 Separate pattern & page permission enforcement across roles.
	// Subscriber (ID 3) lacks wp_block read capability -> denied all template operations, even on a page they can edit!
	wp_set_current_user( 3 );
	mcp_denied( 'list-page-templates', array(), 403 );
	mcp_denied( 'get-page-template', array( 'templateId' => $tpl['id'] ), 403 );
	mcp_denied( 'create-page-template', array( 'title' => 'Sub Tpl', 'content' => $brief_v1_markup ), 403 );
	mcp_denied( 'update-page-template', array( 'templateId' => $tpl['id'], 'title' => 'Hijack' ), 403 );
	mcp_denied( 'apply-page-template', array( 'templateId' => $tpl['id'] ), 403 );
	mcp_denied( 'apply-page-template', array( 'templateId' => $tpl['id'], 'pageId' => $guest_page_id ), 403 );

	// Contributor has edit_posts (can read published patterns) but lacks publish_posts and page creation!
	wp_set_current_user( $contributor_id );
	$contrib_list = mcp_call( 'list-page-templates' );
	$contrib_ids  = array_column( $contrib_list['templates'], 'id' );
	mcp_assert( in_array( $tpl['id'], $contrib_ids, true ), 'Contributor can list published unsynced template' );
	mcp_assert( ! in_array( $tpl_from_page['id'], $contrib_ids, true ), 'Contributor cannot see Admin private template in list' );
	$contrib_read = mcp_call( 'get-page-template', array( 'templateId' => $tpl['id'] ) );
	mcp_assert( false === $contrib_read['canEdit'], 'Contributor sees canEdit=false on Admin template' );
	mcp_denied( 'get-page-template', array( 'templateId' => $tpl_from_page['id'] ), 403 );
	mcp_denied( 'create-page-template', array( 'title' => 'Contrib Tpl', 'content' => $brief_v1_markup ), 403 );
	mcp_denied( 'update-page-template', array( 'templateId' => $tpl['id'], 'title' => 'No' ), 403 );
	// Contributor can read the pattern, yet MUST be denied creating a page from it (separate page permission check!).
	mcp_denied( 'apply-page-template', array( 'templateId' => $tpl['id'], 'title' => 'Blocked Page' ), 403 );

	// Author has publish_posts (can create patterns) but cannot edit Admin's pattern or copy Admin's private page!
	wp_set_current_user( $author_id );
	mcp_denied( 'update-page-template', array( 'templateId' => $tpl['id'], 'title' => 'Author Override' ), 403 );
	mcp_denied( 'create-page-template', array( 'title' => 'Stolen Private', 'sourcePageId' => $secret_page_id ), 403 );
	mcp_denied( 'apply-page-template', array( 'templateId' => $tpl['id'], 'title' => 'No Page Cap' ), 403 );

	// Editor (ID 2) can read, update, and apply published unsynced templates into new workspace pages.
	wp_set_current_user( 2 );
	$editor_applied = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $tpl['id'],
			'title'      => 'Editor Brief',
		)
	);
	mcp_assert( true === $editor_applied['created'] && 'draft' === $editor_applied['status'], 'Editor creates draft page from template' );
	mcp_assert( 2 === (int) get_post( $editor_applied['pageId'] )->post_author, 'Created page authored by current user (editor)' );

	// 19.8 Core PDF File blocks with default inline preview in reusable page templates (#19).
	wp_set_current_user( 1 );
	$pdf_template_source_id = wp_insert_post(
		array(
			'post_type'     => 'page',
			'post_status'   => 'publish',
			'post_title'    => 'PDF Brief Source',
			'post_content'  => '<!-- wp:heading --><h2 class="wp-block-heading">Spec Overview</h2><!-- /wp:heading -->' . "\n\n" . '<!-- wp:paragraph --><p>Placeholder notes.</p><!-- /wp:paragraph -->',
			'wp_mem_public' => true,
		),
		true
	);
	$pdf_tpl_attach = mcp_call(
		'attach-file',
		array(
			'pageId'         => $pdf_template_source_id,
			'attachmentId'   => $pdf_item['id'],
			'label'          => 'Architecture Spec',
			'displayPreview' => true,
		)
	);
	mcp_assert( true === $pdf_tpl_attach['displayPreview'], '#19 source page contains core PDF File block with inline preview' );

	// Creating a template from the page with a PDF File block must succeed and retain the checked PDF preview.
	$pdf_tpl = mcp_call(
		'create-page-template',
		array(
			'title'        => 'Spec Brief With PDF',
			'sourcePageId' => $pdf_template_source_id,
		)
	);
	mcp_assert( $pdf_tpl['id'] > 0 && false === $pdf_tpl['synced'], '#19 create-page-template accepts page with core PDF File block' );
	mcp_assert( str_contains( $pdf_tpl['content'], '<object class="wp-block-file__embed"' ) && str_contains( $pdf_tpl['content'], $pdf_item['url'] ), '#19 template retains validated inline PDF preview' );

	// Also accept a Gutenberg-created unsynced pattern wrapping a PDF File block inside a core/group.
	$grouped_pdf_pattern_id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Grouped PDF Pattern',
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Grouped intro.</p><!-- /wp:paragraph -->' . wp_mem_mcp_content_build_file_block( get_post( $pdf_item['id'] ), array( 'displayPreview' => true, 'label' => 'Grouped Spec' ) )['markup'] . '</div><!-- /wp:group -->',
			)
		),
		true
	);
	update_post_meta( $grouped_pdf_pattern_id, 'wp_pattern_sync_status', 'unsynced' );

	$pdf_copy_a = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $pdf_tpl['id'],
			'title'      => 'PDF Brief Instance A',
		)
	);
	$pdf_copy_b = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $pdf_tpl['id'],
			'title'      => 'PDF Brief Instance B',
		)
	);
	mcp_assert( $pdf_copy_a['pageId'] !== $pdf_copy_b['pageId'], '#19 applying PDF template twice creates distinct pages' );
	mcp_assert( ! empty( $pdf_copy_a['blockIds'] ) && empty( array_intersect( $pdf_copy_a['blockIds'], $pdf_copy_b['blockIds'] ) ), '#19 PDF template instances receive fresh distinct block IDs' );
	$pdf_content_a = get_post( $pdf_copy_a['pageId'] )->post_content;
	$pdf_content_b = get_post( $pdf_copy_b['pageId'] )->post_content;
	mcp_assert( str_contains( $pdf_content_a, '<object class="wp-block-file__embed"' ) && str_contains( $pdf_content_b, '<object class="wp-block-file__embed"' ), '#19 both applied PDF pages retain valid inline PDF block' );
	preg_match( '/\bid="(wp-block-file--media-[^"]+)"/', $pdf_content_a, $fid_a );
	preg_match( '/\bid="(wp-block-file--media-[^"]+)"/', $pdf_content_b, $fid_b );
	mcp_assert( ! empty( $fid_a[1] ) && ! empty( $fid_b[1] ) && $fid_a[1] !== $fid_b[1], '#19 applied PDF File blocks get distinct element IDs' );

	// Applying the grouped Gutenberg PDF pattern also succeeds cleanly.
	$grouped_applied = mcp_call(
		'apply-page-template',
		array(
			'templateId' => $grouped_pdf_pattern_id,
			'title'      => 'Grouped PDF Page',
		)
	);
	mcp_assert( true === $grouped_applied['created'] && str_contains( get_post( $grouped_applied['pageId'] )->post_content, 'Grouped Spec' ), '#19 applying grouped PDF unsynced pattern succeeds' );

	// Author (without unfiltered_html) creating a template from the public PDF source gets the safe core/file download-link equivalent.
	wp_set_current_user( $author_id );
	$author_pdf_tpl = mcp_call(
		'create-page-template',
		array(
			'title'        => 'Author PDF Brief',
			'sourcePageId' => $pdf_template_source_id,
		)
	);
	mcp_assert( $author_pdf_tpl['id'] > 0 && ! str_contains( $author_pdf_tpl['content'], '<object' ) && str_contains( $author_pdf_tpl['content'], $pdf_item['url'] ), '#19 user without unfiltered_html gets safe core/file download equivalent' );

	// Subscriber is still denied creating or applying the PDF template.
	wp_set_current_user( 3 );
	mcp_denied( 'create-page-template', array( 'title' => 'Sub PDF', 'sourcePageId' => $pdf_template_source_id ), 403 );
	mcp_denied( 'apply-page-template', array( 'templateId' => $pdf_tpl['id'], 'title' => 'Sub PDF Copy' ), 403 );

	// Reject unavailable/trashed/unauthorized PDF attachments and all arbitrary/invalid object embeds.
	wp_set_current_user( 1 );
	$trashed_pdf = mcp_call(
		'upload-media',
		array(
			'filename'      => 'retired-spec.pdf',
			'contentBase64' => $pdf_b64,
			'mimeType'      => 'application/pdf',
			'pageId'        => $pdf_template_source_id,
		)
	);
	wp_trash_post( $trashed_pdf['id'] );

	// Trashed PDF attachment -> 403.
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Trashed PDF Tpl',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf" style="width:100%%;height:600px" aria-label="Retired"></object><a href="%2$s">Retired</a></div><!-- /wp:file -->',
				$trashed_pdf['id'],
				esc_url( $trashed_pdf['url'] )
			),
		),
		403
	);

	// Author referencing Admin's private PDF attachment -> 403.
	wp_set_current_user( $author_id );
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Private PDF Tpl',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf" style="width:100%%;height:600px" aria-label="Secret"></object><a href="%2$s">Secret</a></div><!-- /wp:file -->',
				$secret_pdf['id'],
				esc_url( $secret_pdf['url'] )
			),
		),
		403
	);

	// Admin attempting invalid embeds must still be rejected (400).
	wp_set_current_user( 1 );
	// Missing attachment id on object embed.
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Unreferenced Object',
			'content' => sprintf(
				'<!-- wp:file {"href":"%1$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%1$s" type="application/pdf"></object></div><!-- /wp:file -->',
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
	// Non-PDF attachment (PNG) masquerading as PDF object.
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Non-PDF Object',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf"></object></div><!-- /wp:file -->',
				$img_main['id'],
				esc_url( $img_main['url'] )
			),
		),
		400
	);
	// External mismatched data URL with valid PDF id.
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'External Object URL',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="https://evil.invalid/exploit.pdf" type="application/pdf"></object></div><!-- /wp:file -->',
				$pdf_item['id'],
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
	// Wrong MIME type / disallowed style / nested param / object inside paragraph / iframe / embed.
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'HTML Object Type',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="text/html"></object></div><!-- /wp:file -->',
				$pdf_item['id'],
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Nested Object Param',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf"><param name="x" value="1"></object></div><!-- /wp:file -->',
				$pdf_item['id'],
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Unsafe Object Style',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="%2$s" type="application/pdf" style="position:fixed;inset:0"></object></div><!-- /wp:file -->',
				$pdf_item['id'],
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Object In Paragraph',
			'content' => sprintf(
				'<!-- wp:paragraph --><p><object class="wp-block-file__embed" data="%1$s" type="application/pdf"></object></p><!-- /wp:paragraph -->',
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
	mcp_denied(
		'create-page-template',
		array(
			'title'   => 'Iframe In File',
			'content' => sprintf(
				'<!-- wp:file {"id":%1$d,"href":"%2$s"} --><div class="wp-block-file"><iframe src="%2$s"></iframe></div><!-- /wp:file -->',
				$pdf_item['id'],
				esc_url( $pdf_item['url'] )
			),
		),
		400
	);
} )();
