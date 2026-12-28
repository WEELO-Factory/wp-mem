<?php
/** WordPress.com hosting policy on an isolated local Atomic fixture. */
defined( 'ABSPATH' ) || exit;

foreach ( array( 'upload-media', 'attach-file', 'import-content', 'validate-workspace-backup', 'restore-workspace-backup' ) as $slug ) {
	$name = 'wp-mem/' . $slug;
	$info = function_exists( 'mcp_adapter_tool' )
		? mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => $name ) )
		: rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) )->get_data();
	mcp_assert( str_contains( $info['description'], 'Anyone with the file URL' ), "$slug warns before sending files" );
}

$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Hosted document', 'post_status' => 'private' ) );
$file    = array( 'filename' => 'hosted.pdf', 'contentBase64' => base64_encode( "%PDF-1.4\n%%EOF" ) );
$input   = array( 'pageId' => $page_id, 'upload' => $file );
$created = mcp_call( 'attach-file', $input );
$media   = $created['attachment'];
mcp_feature( 15 );
mcp_assert( str_contains( $media['url'], '/wp-content/uploads/' ) && ! empty( $media['uploadWarning'] ), 'Hosted uploads use core storage and report the warning' );
mcp_assert( str_contains( get_post( $page_id )->post_content, $media['url'] ) && 'private' === get_post_status( $page_id ), 'The page stays private' );
$read = mcp_call( 'get-media', array( 'attachmentId' => $media['id'] ) );
mcp_assert( 'public' === $read['storage'] && ! $read['isPrivate'] && $read['publiclyRetrievable'] && ! $read['storageProtected'], 'Accessible file URL is not described as protected' );
mcp_assert( $media['uploadWarning'] === $read['uploadWarning'], 'Warning survives reloading via get-media' );

$image = array(
	'filename'      => 'picture.png',
	'contentBase64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=',
);
$standalone = mcp_call( 'upload-media', $image );
mcp_feature( 16 );
mcp_assert( $standalone['publiclyRetrievable'] && $standalone['uploadWarning'] === $media['uploadWarning'], 'Unattached uploads report the same exposure' );
$attached = mcp_call( 'upload-media', $image + array( 'pageId' => $page_id ) );
mcp_assert( $attached['parentId'] === $page_id && ! $attached['isPrivate'], 'Page-scoped uploads remain linked to the document' );

// Private backup restores must never fall back to a public file.
$restore = wp_mem_media_with_private_upload( 0, static fn() => 'unexpected public write', true );
mcp_assert( is_wp_error( $restore ) && 503 === $restore->get_error_data()['status'], 'A restore requiring protected storage fails closed' );

// #562 hosted backup restore: non-private-marked attachments on private pages emit public_media_url warning on WordPress.com,
// while explicitly private snapshot attachments still warn and fail closed without writing to public uploads.
$bkp_page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Hosted Backup Private 562', 'post_status' => 'private' ) );
$bkp_att  = mcp_call( 'upload-media', array( 'pageId' => $bkp_page, 'filename' => 'hosted-backup-562.png', 'contentBase64' => $image['contentBase64'] ) );
$bkp_snap = mcp_call( 'create-workspace-backup', array( 'storePrivate' => false, 'includeArchiveBase64' => true ) );
$bkp_raw  = base64_decode( (string) $bkp_snap['archiveBase64'], true );
wp_delete_post( $bkp_page, true );
wp_delete_attachment( (int) $bkp_att['id'], true );

$hosted_val = mcp_call( 'validate-workspace-backup', array( 'archiveBase64' => $bkp_snap['archiveBase64'], 'duplicateHandling' => 'skip' ) );
mcp_assert(
	1 === count( array_keys( array_column( (array) ( $hosted_val['warnings'] ?? array() ), 'code' ), 'public_media_url', true ) ),
	'#562 validate-workspace-backup warns once with public_media_url for hosted non-private attachments on private pages'
);
$hosted_rest = mcp_call(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $bkp_snap['archiveBase64'],
		'confirm'           => true,
		'confirmationToken' => $hosted_val['confirmationToken'],
		'duplicateHandling' => 'skip',
	)
);
mcp_assert( 'completed' === $hosted_rest['status'], '#562 hosted non-private snapshot restores cleanly with warning' );
mcp_assert(
	1 === count( array_keys( array_column( (array) ( $hosted_rest['warnings'] ?? array() ), 'code' ), 'public_media_url', true ) ),
	'#562 restore-workspace-backup warns once with public_media_url on hosted WordPress.com'
);
$restored_hosted_att = (int) ( $hosted_rest['idMap']['attachments'][ (int) $bkp_att['id'] ] ?? 0 );
$restored_hosted_meta = mcp_call( 'get-media', array( 'attachmentId' => $restored_hosted_att ) );
mcp_assert( 'public' === $restored_hosted_meta['storage'] && ! $restored_hosted_meta['isPrivate'] && ! empty( $restored_hosted_meta['uploadWarning'] ), '#562 restored hosted attachment reports public storage and uploadWarning' );
foreach ( array_values( $hosted_rest['idMap']['pages'] ?? array() ) as $pid ) {
	if ( (int) $pid !== $page_id ) {
		wp_delete_post( (int) $pid, true );
	}
}
foreach ( array_values( $hosted_rest['idMap']['attachments'] ?? array() ) as $aid ) {
	if ( ! in_array( (int) $aid, array( (int) $media['id'], (int) $standalone['id'], (int) $attached['id'] ), true ) ) {
		wp_delete_attachment( (int) $aid, true );
	}
}

$priv_snap_tmp = wp_tempnam( 'hosted-priv-562.zip' );
file_put_contents( $priv_snap_tmp, $bkp_raw );
try {
	$zp = new ZipArchive();
	mcp_assert( true === $zp->open( $priv_snap_tmp ), 'Open hosted snapshot copy for private flag check' );
	$m    = json_decode( $zp->getFromName( 'manifest.json' ), true );
	$atts = json_decode( $zp->getFromName( 'data/attachments.json' ), true );
	foreach ( $atts as &$a ) {
		if ( (int) ( $a['id'] ?? 0 ) === (int) $bkp_att['id'] ) {
			$a['isPrivate'] = true;
		}
	}
	unset( $a );
	$zp->addFromString( 'data/attachments.json', wp_json_encode( $atts ) );
	$zp->close();

	$zp2 = new ZipArchive();
	mcp_assert( true === $zp2->open( $priv_snap_tmp ), 'Reopen hosted snapshot copy for digest recomputation' );
	$entries = array();
	foreach ( $m['entries'] as $ep => $info ) {
		$raw            = $zp2->getFromName( $ep );
		$entries[ $ep ] = array( 'sha256' => hash( 'sha256', $raw ), 'bytes' => strlen( $raw ) );
	}
	$m['entries']                    = $entries;
	$m['integrity']['entriesDigest'] = wp_mem_backup_compute_entries_digest( $entries );
	$zp2->addFromString( 'manifest.json', wp_json_encode( $m ) );
	$zp2->close();
	$priv_snap_b64 = base64_encode( (string) file_get_contents( $priv_snap_tmp ) );
} finally {
	wp_delete_file( $priv_snap_tmp );
}
$uploads_base = wp_upload_dir()['basedir'];
$before_priv_files = glob( $uploads_base . '/*/*/*hosted-backup-562*' ) ?: array();
$priv_val = mcp_call( 'validate-workspace-backup', array( 'archiveBase64' => $priv_snap_b64, 'duplicateHandling' => 'skip' ) );
mcp_assert(
	in_array( 'private_media_storage_unavailable', array_column( (array) ( $priv_val['warnings'] ?? array() ), 'code' ), true ),
	'#562 validate-workspace-backup warns when explicitly private snapshot attachment cannot be stored privately'
);
$priv_rest = mcp_call(
	'restore-workspace-backup',
	array(
		'archiveBase64'     => $priv_snap_b64,
		'confirm'           => true,
		'confirmationToken' => $priv_val['confirmationToken'],
		'duplicateHandling' => 'skip',
	)
);
$after_priv_files = glob( $uploads_base . '/*/*/*hosted-backup-562*' ) ?: array();
mcp_assert( 'partial' === $priv_rest['status'] && ! empty( $priv_rest['partialFailures'] ), '#562 explicitly private snapshot attachment fails closed on WordPress.com' );
mcp_assert( count( $after_priv_files ) === count( $before_priv_files ), '#562 failed-closed explicitly private attachment must not write to public uploads' );
foreach ( array_values( $priv_rest['idMap']['pages'] ?? array() ) as $pid ) {
	if ( (int) $pid !== $page_id ) {
		wp_delete_post( (int) $pid, true );
	}
}
foreach ( array_values( $priv_rest['idMap']['attachments'] ?? array() ) as $aid ) {
	if ( ! in_array( (int) $aid, array( (int) $media['id'], (int) $standalone['id'], (int) $attached['id'] ), true ) ) {
		wp_delete_attachment( (int) $aid, true );
	}
}

// #562 failed-migration fail-closed on skip/update reuse: an existing public attachment matching an explicitly
// private snapshot entry must NOT be reused, reparented, or mapped into content when migration fails.
$reuse_up  = wp_upload_bits( 'hosted-reuse-562.png', null, base64_decode( $image['contentBase64'] ) );
$reuse_att = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'Hosted Public Reuse 562',
		'post_status'    => 'inherit',
		'post_author'    => 1,
	),
	$reuse_up['file']
);
update_post_meta( $reuse_att, '_wp_mem_restore_source', $priv_val['entriesDigest'] . ':att:' . (int) $bkp_att['id'] );
foreach ( array( 'skip', 'update' ) as $reuse_mode ) {
	$reuse_val  = mcp_call( 'validate-workspace-backup', array( 'archiveBase64' => $priv_snap_b64, 'duplicateHandling' => $reuse_mode ) );
	$reuse_rest = mcp_call(
		'restore-workspace-backup',
		array(
			'archiveBase64'     => $priv_snap_b64,
			'confirm'           => true,
			'confirmationToken' => $reuse_val['confirmationToken'],
			'duplicateHandling' => $reuse_mode,
		)
	);
	mcp_assert( 'partial' === $reuse_rest['status'], "#562 $reuse_mode must fail closed when existing public attachment cannot migrate to private storage" );
	mcp_assert(
		in_array( 'wp_mem_private_media_migration_failed', array_column( (array) ( $reuse_rest['partialFailures'] ?? array() ), 'code' ), true ),
		"#562 $reuse_mode must report wp_mem_private_media_migration_failed"
	);
	mcp_assert( ! isset( $reuse_rest['idMap']['attachments'][ (int) $bkp_att['id'] ] ), "#562 $reuse_mode must not map unmigrated public attachment into idMap" );
	mcp_assert( 0 === (int) get_post( $reuse_att )->post_parent, "#562 $reuse_mode must not reparent unmigrated public attachment onto private page" );
	foreach ( array_values( $reuse_rest['idMap']['pages'] ?? array() ) as $pid ) {
		if ( (int) $pid !== $page_id ) {
			wp_delete_post( (int) $pid, true );
		}
	}
}
wp_delete_attachment( $reuse_att, true );

$path = wp_tempnam( 'hosted.zip' );
$zip  = new ZipArchive();
mcp_assert( true === $zip->open( $path, ZipArchive::CREATE ), 'Create a ZIP fixture' );
try {
	$zip->addFromString( 'Note.md', "# Note\n\n![Image](picture.png)" );
	$zip->addFromString( 'picture.png', base64_decode( $image['contentBase64'] ) );
	$zip->close();
	$archive = array( 'filename' => 'note.zip', 'contentBase64' => base64_encode( file_get_contents( $path ) ) );
} finally {
	wp_delete_file( $path );
}
foreach ( array( 'preview-import', 'import-content' ) as $slug ) {
	$result = mcp_call( $slug, $archive );
	mcp_assert( 1 === count( array_keys( array_column( $result['warnings'], 'message' ), $media['uploadWarning'], true ) ), "$slug warns once per archive with media" );
}
mcp_feature( 70 );

wp_set_current_user( 3 );
mcp_denied( 'upload-media', $file, 403 );
mcp_denied( 'attach-file', $input, 403 );
mcp_denied( 'get-media', array( 'attachmentId' => $media['id'] ), 403 );
foreach ( array( '/wp/v2/media/' . $media['id'], '/wp/v2/media' ) as $route ) {
	$response = rest_do_request( new WP_REST_Request( 'GET', $route ) );
	mcp_assert( ! str_contains( wp_json_encode( $response->get_data() ), 'hosted.pdf' ), 'Direct links do not grant access to restricted attachment metadata' );
}
