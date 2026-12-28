<?php
/**
 * Integration tests for recoverable workspace snapshots and operator restore (#360)
 * through WordPress Abilities REST and the WordPress MCP Adapter.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

$tiny_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=' );

// Verify ability annotations & transport safety (base64 payloads never use GET).
$validate_ability = wp_get_ability( 'wp-mem/validate-workspace-backup' );
mcp_assert( null !== $validate_ability, 'validate-workspace-backup must be registered.' );
$val_ann = $validate_ability->get_meta_item( 'annotations' );
mcp_assert( false === ( $val_ann['readonly'] ?? true ), 'validate-workspace-backup must use POST.' );
mcp_assert( false === ( $val_ann['destructive'] ?? true ), 'validate-workspace-backup must be non-destructive.' );
mcp_assert( true === ( $val_ann['idempotent'] ?? false ), 'validate-workspace-backup must be idempotent.' );

$restore_ability = wp_get_ability( 'wp-mem/restore-workspace-backup' );
mcp_assert( null !== $restore_ability, 'restore-workspace-backup must be registered.' );
mcp_assert( true === ( $restore_ability->get_meta_item( 'annotations' )['destructive'] ?? false ), 'restore-workspace-backup must be marked destructive.' );

// 1. Populate a realistic workspace as Administrator (user 1).
wp_set_current_user( 1 );
$editor_user = get_user_by( 'login', 'editor' );
$reader_user = get_user_by( 'login', 'reader' );
mcp_assert( $editor_user instanceof WP_User && $reader_user instanceof WP_User, 'Fixture users editor and reader must exist.' );

$parent_doc = mcp_call( 'create-document', array( 'title' => 'Operations Hub 360', 'status' => 'publish', 'public' => true ) );
$parent_id  = (int) $parent_doc['id'];
$child_doc  = mcp_call( 'create-document', array( 'title' => 'Private Runbook 360', 'status' => 'private', 'parentId' => $parent_id ) );
$child_id   = (int) $child_doc['id'];
$shared_doc = mcp_call( 'create-document', array( 'title' => 'Shared Playbook 360', 'status' => 'private', 'parentId' => $parent_id ) );
$shared_id  = (int) $shared_doc['id'];
update_post_meta( $parent_id, '_wp_mem_wiki_home', 1 );
mcp_call( 'set-wiki-page-section', array( 'pageId' => $child_id, 'section' => 'policies' ) );
update_post_meta( $shared_id, '_wp_mem_wiki_category', 'guide' ); // Legacy assignment without origin.
$internal   = mcp_call( 'create-document', array( 'title' => 'Member Guide 360', 'status' => 'publish', 'visibility' => 'internal' ) );

$media = mcp_call(
	'upload-media',
	array(
		'pageId'        => $parent_id,
		'filename'      => 'topology-360.png',
		'contentBase64' => base64_encode( $tiny_png ),
	)
);
$att_id = (int) $media['id'];
mcp_call( 'insert-media', array( 'pageId' => $parent_id, 'kind' => 'image', 'attachmentId' => $att_id, 'caption' => 'Topology' ) );
$priv_media = mcp_call(
	'upload-media',
	array(
		'pageId'        => $child_id,
		'filename'      => 'private-secret-562.png',
		'contentBase64' => base64_encode( $tiny_png ),
	)
);
$priv_att_id = (int) $priv_media['id'];
mcp_assert( wp_mem_media_is_private_stored( $priv_att_id ), '#562 fixture private-page image must be stored privately.' );
mcp_call( 'insert-media', array( 'pageId' => $child_id, 'kind' => 'image', 'attachmentId' => $priv_att_id, 'caption' => 'Private diagram' ) );
mcp_call( 'insert-page-reference', array( 'pageId' => $parent_id, 'targetPageId' => $child_id, 'kind' => 'page-link', 'label' => 'Private Runbook 360' ) );

// Grant reader access ONLY to shared_id (child_id stays strictly private to admin/editor).
mcp_call( 'grant-page-access', array( 'pageId' => $shared_id, 'userId' => (int) $reader_user->ID, 'level' => 'view' ) );
// Create a share link so we can confirm its secret token is excluded from the backup.
$share_link = mcp_call( 'create-share-link', array( 'pageId' => $shared_id, 'level' => 'view' ) );
mcp_call( 'set-discussion-settings', array( 'pageId' => $parent_id, 'commentsOpen' => true ) );
mcp_call( 'add-comment', array( 'pageId' => $parent_id, 'content' => 'Pre-backup operator note.' ) );

// Core can remove a resolved Note's markup. Both the saved quote and open markers must survive a new comment ID.
$resolved = wp_insert_comment( array( 'comment_post_ID' => $shared_id, 'comment_type' => 'note', 'comment_approved' => 0, 'user_id' => 1, 'comment_content' => 'Private review.' ) );
$open     = wp_insert_comment( array( 'comment_post_ID' => $shared_id, 'comment_type' => 'note', 'comment_approved' => 0, 'user_id' => 1, 'comment_content' => 'Open discussion.' ) );
$marked   = '<!-- wp:paragraph {"metadata":{"noteId":%1$d}} --><p>Meet at <mark class="wp-note" data-id="%1$d">Orchard</mark> on Monday.</p><!-- /wp:paragraph -->';
wp_update_post( array( 'ID' => $shared_id, 'post_content' => wp_slash( sprintf( $marked, $resolved ) ) ) );
$thread = array( 'pageId' => $shared_id, 'noteId' => wp_mem_core_notes_format_id( $resolved ) );
mcp_call( 'reply-note', $thread + array( 'content' => 'Before lunch.' ) );
mcp_call( 'set-note-status', $thread + array( 'status' => 'resolved' ) );
$content = sprintf( '<!-- wp:paragraph --><p>Meet at Orchard on Monday. <mark data-id="%d">Unrelated</mark></p><!-- /wp:paragraph -->', $open );
wp_update_post( array( 'ID' => $shared_id, 'post_content' => wp_slash( $content . sprintf( str_replace( 'Orchard', 'Garden', $marked ), $open ) ) ) );

// Create two databases with a cross-database relation and linked records.
$projects_db = mcp_call( 'create-database', array( 'title' => 'Initiatives 360', 'visibility' => 'workspace' ) );
$proj_db_id  = (int) $projects_db['database']['id'];
$tasks_db    = mcp_call(
	'create-database',
	array(
		'title'      => 'Runbook Tasks 360',
		'visibility' => 'private',
		'fields'     => array(
			array( 'id' => 'priority', 'name' => 'Priority', 'type' => 'number' ),
			array( 'id' => 'initiative', 'name' => 'Initiative', 'type' => 'relation', 'targetDb' => $proj_db_id ),
		),
	)
);
$task_db_id = (int) $tasks_db['database']['id'];
// Preserve custom first-column label and a database grant for existing user reader, while keeping a second private DB ungranted.
update_post_meta( $task_db_id, '_wp_mem_title_column', 'Runbook Item' );
update_post_meta( $task_db_id, '_custom_db_tag_360', 'dr-tier-1' );
mcp_call( 'grant-page-access', array( 'pageId' => $task_db_id, 'userId' => (int) $reader_user->ID, 'level' => 'view' ) );

$restricted_db    = mcp_call( 'create-database', array( 'title' => 'Admin Only Secrets 360', 'visibility' => 'private' ) );
$restricted_db_id = (int) $restricted_db['database']['id'];

$proj_rec = mcp_call( 'create-record', array( 'databaseId' => $proj_db_id, 'title' => 'Disaster Recovery Drill', 'visibility' => 'workspace' ) );
$task_rec = mcp_call(
	'create-record',
	array(
		'databaseId' => $task_db_id,
		'title'      => 'Verify restored media bytes',
		'visibility' => 'workspace',
		'fields'     => array(
			'priority'   => 1,
			'initiative' => array( (int) $proj_rec['record']['id'] ),
		),
	)
);
update_post_meta( (int) $task_rec['record']['id'], '_custom_rec_meta_360', 'checksum-ready' );

// Embed internal workspace page + database links AND an external link on parent_id so cross-site remapping & external preservation are verified.
$source_origin = home_url( '/' );
$parent_post   = get_post( $parent_id );
wp_update_post(
	array(
		'ID'           => $parent_id,
		'post_content' => $parent_post->post_content
			. "\n<!-- wp:paragraph -->\n<p>"
			. '<a href="' . esc_url( $source_origin . '#/read/' . $shared_id ) . '">Workspace Shared Link</a> '
			. '<a href="' . esc_url( $source_origin . '#/database/' . $task_db_id ) . '">Workspace DB Link</a> '
			. '<a href="https://external.example.org/#/read/' . $shared_id . '">External Reference</a>'
			. "</p>\n<!-- /wp:paragraph -->",
	)
);
update_option( 'wp_mem_default_admin_mode', 'native' );

// 2. Inspect backup status and create a versioned private snapshot.
$status = mcp_call( 'get-backup-status' );
mcp_assert( 1 === (int) $status['schemaVersion'], 'Expected schemaVersion 1.' );
mcp_assert( true === $status['storageProtected'], 'Private backup storage must live outside webroot.' );
mcp_assert( $status['currentCounts']['pages'] >= 3 && $status['currentCounts']['databases'] >= 2, 'Status must reflect populated workspace.' );

$created = mcp_call(
	'create-workspace-backup',
	array(
		'label'                => 'Ability DR snapshot',
		'storePrivate'         => true,
		'includeArchiveBase64' => true,
	)
);
mcp_assert( true === $created['storageProtected'], 'Created snapshot must use protected storage.' );
mcp_assert( ! empty( $created['archiveBase64'] ) && ! empty( $created['snapshotId'] ), 'Snapshot must return ID and base64 archive.' );
mcp_assert( $created['counts']['attachments'] >= 1 && $created['counts']['grants'] >= 1, 'Snapshot must count attachments and grants.' );

// Confirm no backup .zip was written anywhere inside ABSPATH or uploads.
$uploads_base = wp_upload_dir()['basedir'];
$leaked_files = glob( $uploads_base . '/*wp-mem-snapshot*.zip' );
mcp_assert( empty( $leaked_files ), 'No downloadable snapshot may exist in uploads.' );

// Confirm share link token secret is absent from all ZIP entries.
$archive_bytes = base64_decode( $created['archiveBase64'], true );
mcp_assert( is_string( $archive_bytes ) && '' !== $archive_bytes, 'Decoded archive bytes must be non-empty.' );
$tmp_check = tempnam( sys_get_temp_dir(), 'wpmem-chk-360-' );
file_put_contents( $tmp_check, $archive_bytes );
try {
	$zip = new ZipArchive();
	mcp_assert( true === $zip->open( $tmp_check, ZipArchive::RDONLY ), 'Created snapshot must be a valid ZIP.' );
	$token_fragment = (string) ( $share_link['token'] ?? '' );
	$admin_pass_hash = (string) get_userdata( 1 )->user_pass;
	mcp_assert( '' !== $admin_pass_hash, 'Admin password hash must exist on fixture.' );
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$name  = (string) $zip->getNameIndex( $i );
		$entry = $zip->getFromIndex( $i );
		if ( '' !== $token_fragment ) {
			mcp_assert( false === strpos( $entry, $token_fragment ), 'Share link token must never appear in snapshot.' );
		}
		mcp_assert( false === strpos( $entry, $admin_pass_hash ), 'Admin password hash must never appear in snapshot.' );
		if ( 'data/users.json' === $name ) {
			mcp_assert( false === strpos( $entry, 'user_pass' ), 'User password field must never appear in data/users.json.' );
		}
	}
	$zip->close();
} finally {
	@unlink( $tmp_check );
}

// 3. Reject corrupted archive & unsupported schema version BEFORE any writes.
$corrupt_bytes        = $archive_bytes;
$corrupt_bytes[ strlen( $corrupt_bytes ) - 10 ] = chr( ord( $corrupt_bytes[ strlen( $corrupt_bytes ) - 10 ] ) ^ 0xFF );
mcp_denied( 'validate-workspace-backup', array( 'archiveBase64' => base64_encode( $corrupt_bytes ) ), 400 );

$tmp_bad_ver = tempnam( sys_get_temp_dir(), 'wpmem-badv-360-' );
file_put_contents( $tmp_bad_ver, $archive_bytes );
try {
	$z = new ZipArchive();
	$z->open( $tmp_bad_ver );
	$m                  = json_decode( $z->getFromName( 'manifest.json' ), true );
	$m['schemaVersion'] = 99;
	$z->addFromString( 'manifest.json', wp_json_encode( $m ) );
	$z->close();
	$bad_ver_b64 = base64_encode( file_get_contents( $tmp_bad_ver ) );
} finally {
	@unlink( $tmp_bad_ver );
}
mcp_denied( 'validate-workspace-backup', array( 'archiveBase64' => $bad_ver_b64 ), 400 );

// Reject portable workspace export (#361) with explicit format mismatch guidance BEFORE writes.
$portable_export = mcp_call(
	'export-workspace',
	array(
		'includeDrafts'        => true,
		'includePrivate'       => true,
		'includeArchiveBase64' => true,
	)
);
$portable_err = mcp_denied(
	'validate-workspace-backup',
	array( 'archiveBase64' => $portable_export['archiveBase64'] ),
	400
);
mcp_assert(
	'wp_mem_unsupported_snapshot_format' === ( $portable_err['code'] ?? '' )
	&& str_contains( (string) ( $portable_err['message'] ?? '' ), 'wp-mem-workspace-export' ),
	'Portable export rejected by Backup & restore must explain the format mismatch.'
);
mcp_call( 'delete-workspace-export', array( 'exportId' => (string) $portable_export['exportId'] ) );

// Restore without valid confirmation token must be rejected before writes.
mcp_denied(
	'restore-workspace-backup',
	array(
		'snapshotId'        => $created['snapshotId'],
		'confirm'           => true,
		'confirmationToken' => 'cfm_invalid_token',
	),
	400
);

// Helper to produce a valid-digest modified snapshot base64 archive for #562/#563 regression tests.
$rewrite_snapshot_b64 = static function ( string $source_bytes, callable $mutator ): string {
	$tmp = tempnam( sys_get_temp_dir(), 'wpmem-mod-562-' );
	file_put_contents( $tmp, $source_bytes );
	try {
		$z = new ZipArchive();
		mcp_assert( true === $z->open( $tmp ), 'Modified snapshot fixture must open.' );
		$manifest = json_decode( $z->getFromName( 'manifest.json' ), true );
		$mutator( $z, $manifest );
		$z->close();

		$z2 = new ZipArchive();
		mcp_assert( true === $z2->open( $tmp ), 'Modified snapshot fixture must reopen for digest recomputation.' );
		$entries = array();
		foreach ( $manifest['entries'] as $path => $info ) {
			$raw              = $z2->getFromName( $path );
			$entries[ $path ] = array(
				'sha256' => hash( 'sha256', $raw ),
				'bytes'  => strlen( $raw ),
			);
		}
		$manifest['entries']                    = $entries;
		$manifest['integrity']['entriesDigest'] = wp_mem_backup_compute_entries_digest( $entries );
		$z2->addFromString( 'manifest.json', wp_json_encode( $manifest ) );
		$z2->close();
		return base64_encode( (string) file_get_contents( $tmp ) );
	} finally {
		@unlink( $tmp );
	}
};

// #563: Reject a valid-digest snapshot containing a serialized meta payload string BEFORE any writes.
$serialized_meta_b64 = $rewrite_snapshot_b64(
	$archive_bytes,
	static function ( ZipArchive $z ) use ( $child_id ): void {
		$docs = json_decode( $z->getFromName( 'data/documents.json' ), true );
		foreach ( $docs as &$d ) {
			if ( (int) ( $d['id'] ?? 0 ) === $child_id ) {
				$d['meta']['custom_payload'] = 'O:8:"stdClass":0:{}';
			}
		}
		unset( $d );
		$z->addFromString( 'data/documents.json', wp_json_encode( $docs ) );
	}
);
$err_563_val = mcp_denied( 'validate-workspace-backup', array( 'archiveBase64' => $serialized_meta_b64 ), 400 );
mcp_assert( 'wp_mem_unsafe_meta_value' === ( $err_563_val['code'] ?? '' ), '#563 validate must reject serialized meta strings with wp_mem_unsafe_meta_value.' );
$err_563_rest = mcp_denied(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $serialized_meta_b64,
		'confirm'           => true,
		'confirmationToken' => 'cfm_0000000000000000',
		'duplicateHandling' => 'skip',
	),
	400
);
mcp_assert( 'wp_mem_unsafe_meta_value' === ( $err_563_rest['code'] ?? '' ), '#563 restore must reject serialized meta strings before writes.' );

// #562: Craft a valid-digest snapshot where the private page's image has isPrivate=false.
$tampered_562_b64 = $rewrite_snapshot_b64(
	$archive_bytes,
	static function ( ZipArchive $z ) use ( $priv_att_id ): void {
		$atts = json_decode( $z->getFromName( 'data/attachments.json' ), true );
		foreach ( $atts as &$a ) {
			if ( (int) ( $a['id'] ?? 0 ) === $priv_att_id ) {
				$a['isPrivate'] = false;
			}
		}
		unset( $a );
		$z->addFromString( 'data/attachments.json', wp_json_encode( $atts ) );
	}
);

// 4. Simulate catastrophic workspace loss on this disposable install.
foreach ( array( $child_id, $shared_id, $internal['id'], $parent_id, (int) $task_rec['record']['id'], (int) $proj_rec['record']['id'], $task_db_id, $proj_db_id, $restricted_db_id ) as $del_id ) {
	wp_delete_post( $del_id, true );
}
wp_delete_attachment( $att_id, true );
wp_delete_attachment( $priv_att_id, true );
update_option( 'wp_mem_default_admin_mode', 'workspace' );
mcp_assert( null === get_post( $parent_id ) && null === get_post( $task_db_id ), 'Simulated loss must remove original posts.' );

// #562: Validate and restore the tampered isPrivate=false snapshot and confirm the private-page file NEVER lands in public uploads.
$preview_562 = mcp_call(
	'validate-workspace-backup',
	array(
		'archiveBase64'     => $tampered_562_b64,
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( true === $preview_562['valid'] && ! empty( $preview_562['confirmationToken'] ), '#562 tampered-flag snapshot must validate cleanly with warning.' );
$warning_codes_562 = array_column( (array) ( $preview_562['warnings'] ?? array() ), 'code' );
mcp_assert( in_array( 'attachment_privacy_enforced', $warning_codes_562, true ), '#562 validation must warn that attachment privacy will be enforced.' );
$restored_562 = mcp_call(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $tampered_562_b64,
		'confirm'           => true,
		'confirmationToken' => $preview_562['confirmationToken'],
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( 'completed' === $restored_562['status'], '#562 restore must complete cleanly.' );
$restored_priv_att_562 = (int) ( $restored_562['idMap']['attachments'][ $priv_att_id ] ?? 0 );
mcp_assert( $restored_priv_att_562 > 0 && wp_mem_media_is_private_stored( $restored_priv_att_562 ), '#562 restored private-page image must remain privately stored despite isPrivate=false in snapshot.' );
$restored_priv_url_562 = (string) wp_get_attachment_url( $restored_priv_att_562 );
mcp_assert( str_contains( $restored_priv_url_562, 'wp_mem_media=' . $restored_priv_att_562 ) && ! str_contains( $restored_priv_url_562, '/wp-content/uploads/' ), '#562 restored private-page image must use protected delivery URL.' );
mcp_assert( empty( glob( $uploads_base . '/*/*/*private-secret-562*' ) ) && empty( glob( $uploads_base . '/*private-secret-562*' ) ), '#562 private-page image bytes must never be written to public uploads.' );
mcp_assert( file_get_contents( get_attached_file( $restored_priv_att_562 ) ) === $tiny_png, '#562 restored private image bytes must match original PNG.' );
$anon_deliv_562   = wp_mem_media_prepare_delivery( $restored_priv_att_562, array( 'userId' => 0 ) );
$reader_deliv_562 = wp_mem_media_prepare_delivery( $restored_priv_att_562, array( 'userId' => (int) $reader_user->ID ) );
$admin_deliv_562  = wp_mem_media_prepare_delivery( $restored_priv_att_562, array( 'userId' => 1 ) );
mcp_assert( false === $anon_deliv_562['ok'] && 401 === $anon_deliv_562['status'], '#562 signed-out delivery of restored private image must return 401.' );
mcp_assert( false === $reader_deliv_562['ok'] && 403 === $reader_deliv_562['status'], '#562 unauthorized reader delivery of restored private image must return 403.' );
mcp_assert( true === $admin_deliv_562['ok'] && 200 === $admin_deliv_562['status'], '#562 admin delivery of restored private image must return 200.' );

// #562 defense-in-depth: an existing public attachment reparented to a private page on update restore must be migrated to private storage.
$pub_up_562  = wp_upload_bits( 'reparent-migrate-562.png', null, $tiny_png );
$pub_att_562 = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'Reparent Migrate 562',
		'post_status'    => 'inherit',
		'post_author'    => 1,
	),
	$pub_up_562['file']
);
update_post_meta( $pub_att_562, '_wp_mem_restore_source', $preview_562['entriesDigest'] . ':att:' . $priv_att_id );
wp_delete_attachment( $restored_priv_att_562, true );
mcp_assert( ! wp_mem_media_is_private_stored( $pub_att_562 ) && is_file( $pub_up_562['file'] ), '#562 pre-existing attachment starts in public uploads before update restore.' );
$preview_562_upd = mcp_call(
	'validate-workspace-backup',
	array(
		'archiveBase64'     => $tampered_562_b64,
		'duplicateHandling' => 'update',
	)
);
$restored_562_upd = mcp_call(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $tampered_562_b64,
		'confirm'           => true,
		'confirmationToken' => $preview_562_upd['confirmationToken'],
		'duplicateHandling' => 'update',
	)
);
mcp_assert( 'completed' === $restored_562_upd['status'], '#562 update restore migrating public attachment must complete cleanly.' );
mcp_assert( wp_mem_media_is_private_stored( $pub_att_562 ), '#562 reparenting during update restore must migrate existing public attachment to private storage.' );
mcp_assert( ! is_file( $pub_up_562['file'] ), '#562 public copy must be removed after private migration on reparent.' );
$restored_562['idMap']['attachments'][ $priv_att_id ] = $pub_att_562;

// Clean up #562 restored posts so the standard round-trip restore below runs on a clean slate.
foreach ( array_merge( array_values( $restored_562['idMap']['pages'] ?? array() ), array_values( $restored_562['idMap']['records'] ?? array() ), array_values( $restored_562['idMap']['databases'] ?? array() ) ) as $cleanup_id ) {
	wp_delete_post( (int) $cleanup_id, true );
}
foreach ( array_values( $restored_562['idMap']['attachments'] ?? array() ) as $cleanup_att ) {
	wp_delete_attachment( (int) $cleanup_att, true );
}
update_option( 'wp_mem_default_admin_mode', 'workspace' );

// 5. Validate, confirm and restore from the base64 archive (simulating clean-target operator restore).
$preview = mcp_call(
	'validate-workspace-backup',
	array(
		'archiveBase64'     => $created['archiveBase64'],
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( true === $preview['valid'] && ! empty( $preview['confirmationToken'] ), 'Validation must return confirmationToken.' );
mcp_assert( (int) ( $preview['omittedState']['excludedShareLinks'] ?? 0 ) >= 1, 'Preview must report omitted share link tokens.' );
mcp_assert( null === get_post( $parent_id ), 'Validation must not write any posts.' );

$restored = mcp_call(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $created['archiveBase64'],
		'confirm'           => true,
		'confirmationToken' => $preview['confirmationToken'],
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( 'completed' === $restored['status'], 'Restore must complete cleanly.' );
mcp_assert( empty( $restored['partialFailures'] ), 'Restore must report zero partial failures.' );
mcp_assert( $restored['verification']['attachmentsVerified'] >= 1, 'Restored attachment bytes must pass SHA-256 verification.' );

$new_parent_id        = (int) $restored['idMap']['pages'][ $parent_id ];
$new_child_id         = (int) $restored['idMap']['pages'][ $child_id ];
$new_shared_id        = (int) $restored['idMap']['pages'][ $shared_id ];
$new_proj_db_id       = (int) $restored['idMap']['databases'][ $proj_db_id ];
$new_task_db_id       = (int) $restored['idMap']['databases'][ $task_db_id ];
$new_restricted_db_id = (int) $restored['idMap']['databases'][ $restricted_db_id ];
$new_proj_rec         = (int) $restored['idMap']['records'][ (int) $proj_rec['record']['id'] ];
$new_task_rec         = (int) $restored['idMap']['records'][ (int) $task_rec['record']['id'] ];
$new_att_id           = (int) $restored['idMap']['attachments'][ $att_id ];

$new_open     = (int) ( $restored['idMap']['comments'][ $open ] ?? 0 );
$new_resolved = (int) ( $restored['idMap']['comments'][ $resolved ] ?? 0 );
$restored_doc = get_post( $new_shared_id )->post_content;
mcp_assert( $new_open > 0 && $new_open !== $open && $new_resolved > 0 && $new_resolved !== $resolved, 'Restore must allocate new WordPress Note IDs.' );
mcp_assert( str_contains( $restored_doc, '"noteId":' . $new_open ) && str_contains( $restored_doc, 'class="wp-note" data-id="' . $new_open . '"' ), 'Core Notes must remap both block and inline references.' );
mcp_assert( str_contains( $restored_doc, '<mark data-id="' . $open . '">Unrelated' ), 'Ordinary marks must keep their original data attributes.' );
$discussions = mcp_call( 'get-discussions', array( 'pageId' => $new_shared_id ) );
$notes       = array_column( $discussions['notes'], null, 'id' );
$review      = $notes[ wp_mem_core_notes_format_id( $new_resolved ) ] ?? array();
mcp_assert( 'resolved' === ( $review['status'] ?? '' ) && 'Orchard' === ( $review['anchor']['quote'] ?? '' ), 'Resolved private Notes keep their status and quoted text after core removes the marker.' );
mcp_assert( 1 === count( $review['replies'] ?? array() ), 'A resolution entry must not become an extra empty reply.' );

mcp_assert( (int) get_post( $new_child_id )->post_parent === $new_parent_id, 'Restored child page must link to remapped parent.' );
mcp_assert( file_get_contents( get_attached_file( $new_att_id ) ) === $tiny_png, 'Restored attachment bytes on disk must match original PNG.' );
mcp_assert( 'native' === get_option( 'wp_mem_default_admin_mode' ), 'Restored default admin mode setting must match snapshot.' );

// Verify database metadata (_wp_mem_title_column + custom meta), record metadata and remapped internal vs external links.
mcp_assert( 'Runbook Item' === get_post_meta( $new_task_db_id, '_wp_mem_title_column', true ), 'Custom first-column label must survive restore.' );
mcp_assert( 'dr-tier-1' === get_post_meta( $new_task_db_id, '_custom_db_tag_360', true ), 'Database safe metadata must survive restore.' );
mcp_assert( 'checksum-ready' === get_post_meta( $new_task_rec, '_custom_rec_meta_360', true ), 'Record safe metadata must survive restore.' );
$csv_after = mcp_call( 'export-database', array( 'databaseId' => $new_task_db_id ) );
mcp_assert( str_starts_with( (string) ( $csv_after['content'] ?? '' ), 'Runbook Item,' ), 'Exported CSV after restore must keep custom first-column label.' );

$restored_parent_content = (string) get_post( $new_parent_id )->post_content;
mcp_assert( str_contains( $restored_parent_content, home_url( '/' ) . '#/read/' . $new_shared_id ), 'Internal workspace page link must remap to target origin and ID.' );
mcp_assert( str_contains( $restored_parent_content, home_url( '/' ) . '#/database/' . $new_task_db_id ), 'Internal workspace database link must remap to target origin and ID.' );
mcp_assert( str_contains( $restored_parent_content, 'https://external.example.org/#/read/' . $shared_id ), 'External link must stay completely untouched on restore.' );

// Verify restored database records and remapped relations are queryable through query-view.
$view_res = mcp_call( 'query-view', array( 'databaseId' => $new_task_db_id ) );
mcp_assert( 1 === count( $view_res['records'] ), 'Restored task database must return its record.' );
mcp_assert( array( $new_proj_rec ) === $view_res['records'][0]['fields']['initiative'], 'Record relation must point to remapped project record.' );

// Verify safe retry with duplicateHandling='skip' does not duplicate items.
mcp_assert( $new_parent_id === (int) get_post_meta( $new_child_id, '_wp_mem_wiki_section_home', true ), '#38 (#498) the original section points to the restored handbook' );
mcp_call( 'set-wiki-page-section', array( 'pageId' => $new_child_id, 'section' => '' ) );
mcp_call( 'set-wiki-page-section', array( 'pageId' => $new_shared_id, 'section' => 'decisions' ) );
$preview_retry = mcp_call(
	'validate-workspace-backup',
	array(
		'archiveBase64'     => $created['archiveBase64'],
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( $preview_retry['impact']['wouldSkip'] >= 6, 'Retry validation must detect already-restored items.' );

// #567: A confirmation token issued for skip MUST be rejected for update and duplicate without modifying restored posts.
$err_567_update = mcp_denied(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $created['archiveBase64'],
		'confirm'           => true,
		'confirmationToken' => $preview_retry['confirmationToken'],
		'duplicateHandling' => 'update',
	),
	400
);
mcp_assert( 'wp_mem_confirmation_mismatch' === ( $err_567_update['code'] ?? '' ), '#567 skip token must be rejected when restore requests update.' );
$err_567_dup = mcp_denied(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $created['archiveBase64'],
		'confirm'           => true,
		'confirmationToken' => $preview_retry['confirmationToken'],
		'duplicateHandling' => 'duplicate',
	),
	400
);
mcp_assert( 'wp_mem_confirmation_mismatch' === ( $err_567_dup['code'] ?? '' ), '#567 skip token must be rejected when restore requests duplicate.' );
mcp_assert( ! metadata_exists( 'post', $new_child_id, '_wp_mem_wiki_section_home' ), '#567 rejected mismatch must leave local page state untouched.' );

$retry = mcp_call(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $created['archiveBase64'],
		'confirm'           => true,
		'confirmationToken' => $preview_retry['confirmationToken'],
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( 0 === (int) $retry['restored']['pages'] && 0 === (int) $retry['restored']['databases'], 'Safe retry with skip must not duplicate pages or databases.' );
mcp_assert( 0 === (int) $retry['restored']['comments'], 'Retry must not duplicate comments or core Notes.' );
mcp_assert( ! metadata_exists( 'post', $new_child_id, '_wp_mem_wiki_section_home' ), '#38 (#498) skip keeps the local section cleared' );
mcp_assert( $new_parent_id === (int) get_post_meta( $new_shared_id, '_wp_mem_wiki_section_home', true ), '#38 (#498) skip preserves local assignment origin' );

$update_input   = array( 'archiveBase64' => $created['archiveBase64'], 'duplicateHandling' => 'update' );
$update_preview = mcp_call( 'validate-workspace-backup', $update_input );
mcp_call( 'restore-workspace-backup', $update_input + array( 'confirm' => true, 'confirmationToken' => $update_preview['confirmationToken'] ) );
mcp_assert( ! metadata_exists( 'post', $new_shared_id, '_wp_mem_wiki_section_home' ) && 'guide' === get_post_meta( $new_shared_id, '_wp_mem_wiki_category', true ), '#38 (#498) update restores a legacy category without inheriting a stale origin' );
mcp_assert( $new_parent_id === (int) get_post_meta( $new_child_id, '_wp_mem_wiki_section_home', true ), '#38 (#498) update remaps the archived section origin' );

// 6. Verify access rules after restore: restricted reader remains denied on private page and ungranted private DB,
//    while retaining restored grants on both the shared page and the shared private database.
wp_set_current_user( (int) $reader_user->ID );
mcp_denied( 'get-document', array( 'pageId' => $new_child_id ), 403 );
$member_guide = mcp_call( 'get-document', array( 'pageId' => $restored['idMap']['pages'][ $internal['id'] ] ) );
mcp_assert( 'internal' === $member_guide['visibility'] && ! $member_guide['isPublic'], 'Restored Internal pages remain available only to members.' );
$reader_shared = mcp_call( 'get-document', array( 'pageId' => $new_shared_id ) );
mcp_assert( 'Shared Playbook 360' === $reader_shared['title'], 'Reader must keep restored view grant on shared page.' );
$reader_disc = mcp_call( 'get-discussions', array( 'pageId' => $new_shared_id ) );
mcp_assert( empty( $reader_disc['notes'] ) && ! str_contains( wp_json_encode( $reader_disc ), 'Private review.' ), 'A restored view grant must not expose editorial Notes.' );

$reader_db = mcp_call( 'get-database', array( 'databaseId' => $new_task_db_id ) );
mcp_assert( 'Runbook Tasks 360' === ( $reader_db['database']['title'] ?? '' ), 'Reader must keep restored view grant on private database.' );
mcp_assert( 1 === count( (array) ( $reader_db['records'] ?? array() ) ), 'Reader must read accessible record in restored granted database.' );
mcp_denied( 'get-database', array( 'databaseId' => $new_restricted_db_id ), 403 );

// 7. Verify non-administrators (editor and reader) are denied on ALL 5 backup abilities through REST and MCP.
foreach ( array( (int) $editor_user->ID, (int) $reader_user->ID ) as $non_admin_id ) {
	wp_set_current_user( $non_admin_id );
	mcp_denied( 'get-backup-status', array(), 403 );
	mcp_denied( 'create-workspace-backup', array(), 403 );
	mcp_denied( 'validate-workspace-backup', array( 'snapshotId' => $created['snapshotId'] ), 403 );
	mcp_denied(
		'restore-workspace-backup',
		array(
			'snapshotId'        => $created['snapshotId'],
			'confirm'           => true,
			'confirmationToken' => 'cfm_0000000000000000',
		),
		403
	);
	mcp_denied( 'delete-workspace-backup', array( 'snapshotId' => $created['snapshotId'] ), 403 );
}

// 8. Delete the privately stored snapshot as admin and verify cleanup.
wp_set_current_user( 1 );
$deleted = mcp_call( 'delete-workspace-backup', array( 'snapshotId' => $created['snapshotId'] ) );
mcp_assert( true === $deleted['deleted'] && true === $deleted['fileRemoved'], 'Deleting stored snapshot must remove its private file.' );
mcp_denied( 'validate-workspace-backup', array( 'snapshotId' => $created['snapshotId'] ), 404 );

mcp_feature( 360 );
