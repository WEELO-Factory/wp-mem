<?php
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$root = getenv( 'WP_MEM_E2E_ROOT' );
if ( ! is_string( $root ) || '' === $root ) {
	fwrite( STDERR, "WP_MEM_E2E_ROOT is required.\n" );
	exit( 2 );
}

$_SERVER['HTTP_HOST']       = '127.0.0.1';
$_SERVER['SERVER_PORT']     = '80';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require $root . '/wordpress/wp-load.php';

if ( ! function_exists( 'wp_mem_mcp_pages_unavailable_document_error' ) ) {
	require_once WP_PLUGIN_DIR . '/wp-mem/includes/abilities/pages.php';
}
if ( ! function_exists( 'wp_mem_mcp_navigation_favorite_visible' ) ) {
	require_once WP_PLUGIN_DIR . '/wp-mem/includes/abilities/navigation.php';
}

function wp_mem_read_matrix_assert( bool $ok, string $why ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
}

function wp_mem_read_matrix_user_id( string $login ): int {
	$user = get_user_by( 'login', $login );
	wp_mem_read_matrix_assert( $user instanceof WP_User, 'Missing user ' . $login );
	return (int) $user->ID;
}

function wp_mem_read_matrix_insert( array $args ): int {
	$id = wp_insert_post( $args, true );
	wp_mem_read_matrix_assert( ! is_wp_error( $id ), 'Could not insert fixture post.' );
	return (int) $id;
}

function wp_mem_read_matrix_publish_public( int $post_id ): void {
	update_post_meta( $post_id, '_wp_mem_explicit_public', '1' );
	$updated = wp_update_post(
		array(
			'ID'          => $post_id,
			'post_status' => 'publish',
		),
		true
	);
	wp_mem_read_matrix_assert( ! is_wp_error( $updated ) && 'publish' === get_post_status( $post_id ), 'Could not publish a public fixture.' );
}

function wp_mem_read_matrix_grant_users( int $page_id, array $user_ids ): void {
	$grants = array();
	foreach ( $user_ids as $user_id ) {
		$grants[] = array(
			'id'         => 'grt_649_' . $page_id . '_' . $user_id,
			'page_id'    => $page_id,
			'user_id'    => (int) $user_id,
			'level'      => 'view',
			'created_at' => time(),
			'revoked_at' => 0,
		);
	}
	$saved = wp_mem_sharing_save_grants( $page_id, $grants );
	wp_mem_read_matrix_assert( $saved, 'Could not save sharing grant.' );
}

function wp_mem_read_matrix_bool( mixed $value ): bool {
	if ( $value instanceof WP_Error ) {
		return false;
	}
	return (bool) $value;
}

wp_set_current_user( 1 );

$admin_id  = 1;
$editor_id = wp_mem_read_matrix_user_id( 'editor' );
$reader_id = wp_mem_read_matrix_user_id( 'reader' );
$guest_id  = wp_insert_user(
	array(
		'user_login' => 'guest649',
		'user_email' => 'guest649@example.test',
		'user_pass'  => wp_generate_password( 24 ),
		'role'       => 'subscriber',
	)
);
wp_mem_read_matrix_assert( ! is_wp_error( $guest_id ), 'Could not create guest user.' );
$guest_id = (int) $guest_id;
update_user_option( $guest_id, WP_MEM_GUEST_ACCOUNT_OPTION, 1, false );

$publish_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Publish 649',
		'post_content' => 'publish',
		'post_author'  => $admin_id,
	)
);
wp_mem_read_matrix_publish_public( $publish_id );
$private_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Private 649',
		'post_content' => 'private',
		'post_author'  => $admin_id,
	)
);
update_post_meta( $private_id, '_wp_mem_audience', 'private' );
$internal_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Internal 649',
		'post_content' => 'internal',
		'post_author'  => $admin_id,
	)
);
update_post_meta( $internal_id, '_wp_mem_audience', 'internal' );
$draft_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Draft 649',
		'post_content' => 'draft',
		'post_author'  => $admin_id,
	)
);
$password_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'draft',
		'post_title'    => 'Password 649',
		'post_content'  => 'password',
		'post_password' => 'secret649',
		'post_author'   => $admin_id,
	)
);
wp_mem_read_matrix_publish_public( $password_id );
wp_update_post(
	array(
		'ID'            => $password_id,
		'post_password' => 'secret649',
	)
);
$shared_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Shared 649',
		'post_content' => 'shared',
		'post_author'  => $admin_id,
	)
);
update_post_meta( $shared_id, '_wp_mem_audience', 'private' );
wp_mem_read_matrix_grant_users( $shared_id, array( $reader_id, $guest_id ) );
$post_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'Post 649',
		'post_content' => 'post',
		'post_author'  => $admin_id,
	)
);
wp_mem_read_matrix_publish_public( $post_id );
$db_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'wp_mem_db',
		'post_status'  => 'publish',
		'post_title'   => 'Database 649',
		'post_content' => 'db',
		'post_author'  => $admin_id,
	)
);
$record_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'wp_mem_record',
		'post_status'  => 'publish',
		'post_title'   => 'Record 649',
		'post_content' => 'record',
		'post_author'  => $admin_id,
	)
);
update_post_meta( $record_id, '_wp_mem_db', $db_id );
$orphan_record_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'wp_mem_record',
		'post_status'  => 'publish',
		'post_title'   => 'Orphan record 649',
		'post_content' => 'orphan',
		'post_author'  => $admin_id,
	)
);
$trash_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Trash 649',
		'post_content' => 'trash',
		'post_author'  => $admin_id,
	)
);
wp_trash_post( $trash_id );

$posts = array(
	'publish'       => $publish_id,
	'private'       => $private_id,
	'internal'      => $internal_id,
	'draft'         => $draft_id,
	'password'      => $password_id,
	'shared'        => $shared_id,
	'post'          => $post_id,
	'record'        => $record_id,
	'orphan_record' => $orphan_record_id,
	'trash'         => $trash_id,
);
$users = array(
	'admin'     => $admin_id,
	'editor'    => $editor_id,
	'reader'    => $reader_id,
	'guest'     => $guest_id,
	'anonymous' => 0,
);

$results = array();
foreach ( $users as $user_label => $user_id ) {
	wp_set_current_user( $user_id );
	foreach ( $posts as $post_label => $post_id_value ) {
		$post = get_post( $post_id_value );
		wp_mem_read_matrix_assert( $post instanceof WP_Post, 'Missing fixture ' . $post_label );
		$row = array(
			'transfer'     => wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::EditOnlyPassword ),
			'commands'     => wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginParentDatabase ),
			'tree'         => wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::AuthorCookiePrivateEdit ),
			'document'     => wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginLockedPassword ),
			'mentions'     => wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::AnonymousPublicViewable ),
			'feature23'    => wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::PageLegacyVisibility ),
			'databases'    => wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ),
			'feature22'    => wp_mem_permissions_can_read_document( $post, (int) $user_id, WP_Mem_Document_Read_Policy::AnonymousPublishUnlocked ),
			'export'       => wp_mem_workspace_export_includes_document(
				$post,
				array(
					'includePrivate' => true,
					'includeDrafts'  => true,
				)
			),
			'initial'      => ( $user_id > 0 && wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::AuthorCookiePrivateEdit ) ),
			'navigation'   => wp_mem_mcp_navigation_favorite_visible( (int) $post->ID, $user_id ),
			'pages'        => wp_mem_read_matrix_bool( wp_mem_mcp_pages_unavailable_document_error( (int) $post->ID ) ),
			'wiki'         => class_exists( 'WP_Mem_Feature_38_Wiki' ) ? WP_Mem_Feature_38_Wiki::can_read_page( $post, $user_id ) : false,
			'coreReadPost' => $user_id > 0 ? user_can( $user_id, 'read_post', $post->ID ) : false,
		);
		$results[ $user_label ][ $post_label ] = $row;
		$policy_map = array(
			WP_Mem_Document_Read_Policy::LoginLockedPassword->value       => $row['document'],
			WP_Mem_Document_Read_Policy::AuthorCookiePrivateEdit->value   => $row['tree'],
			WP_Mem_Document_Read_Policy::EditOnlyPassword->value          => $row['transfer'],
			WP_Mem_Document_Read_Policy::LoginParentDatabase->value       => $row['commands'],
			WP_Mem_Document_Read_Policy::AnonymousPublicViewable->value   => $row['mentions'],
			WP_Mem_Document_Read_Policy::AnonymousPublishUnlocked->value  => $row['feature22'],
			WP_Mem_Document_Read_Policy::PageLegacyVisibility->value      => $row['feature23'],
			WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord->value => $row['databases'],
		);
		foreach ( WP_Mem_Document_Read_Policy::cases() as $policy ) {
			$policy_user = in_array( $policy, array( WP_Mem_Document_Read_Policy::AuthorCookiePrivateEdit, WP_Mem_Document_Read_Policy::AnonymousPublicViewable, WP_Mem_Document_Read_Policy::PageLegacyVisibility, WP_Mem_Document_Read_Policy::AnonymousPublishUnlocked ), true )
				? (int) $user_id
				: 0;
			$actual = wp_mem_permissions_can_read_document( $post, $policy_user, $policy );
			wp_mem_read_matrix_assert( $actual === $policy_map[ $policy->value ], 'Policy ' . $policy->value . ' drifted for ' . $user_label . '/' . $post_label );
		}
	}
}

$snapshot_path = getenv( 'WP_MEM_READ_MATRIX_SNAPSHOT' );
$encoded       = wp_json_encode( $results );
wp_mem_read_matrix_assert( is_string( $encoded ), 'Could not encode matrix.' );

if ( is_string( $snapshot_path ) && '' !== $snapshot_path ) {
	if ( ! is_file( $snapshot_path ) ) {
		file_put_contents( $snapshot_path, $encoded );
		fwrite( STDOUT, "Wrote read-matrix snapshot.\n" );
		exit( 0 );
	}
	$expected = json_decode( (string) file_get_contents( $snapshot_path ), true );
	wp_mem_read_matrix_assert( is_array( $expected ), 'Snapshot is not an array.' );
	wp_mem_read_matrix_assert( $expected === $results, 'Read matrix drifted from the pinned snapshot: ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $results ) ) );

	$page_editor_id = wp_insert_user(
		array(
			'user_login' => 'pageeditor649',
			'user_email' => 'pageeditor649@example.test',
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => 'subscriber',
		)
	);
	wp_mem_read_matrix_assert( ! is_wp_error( $page_editor_id ), 'Could not create page editor.' );
	$page_editor = new WP_User( (int) $page_editor_id );
	$page_editor->add_cap( 'edit_pages' );
	$page_editor->add_cap( 'publish_pages' );
	$page_editor->add_cap( 'edit_published_pages' );
	$private_db_id = wp_mem_read_matrix_insert(
		array(
			'post_type'   => 'wp_mem_db',
			'post_status' => 'private',
			'post_title'  => 'Private database 649',
			'post_author' => $admin_id,
		)
	);
	$legacy_record_id = wp_mem_read_matrix_insert(
		array(
			'post_type'     => 'page',
			'post_status'   => 'draft',
			'post_title'    => 'Password legacy record 649',
			'post_content'  => 'legacy',
			'post_password' => 'secret649',
			'post_author'   => (int) $page_editor_id,
		)
	);
	update_post_meta( $legacy_record_id, '_wp_mem_db', $private_db_id );
	update_post_meta( $legacy_record_id, '_wp_mem_explicit_public', '1' );
	wp_update_post(
		array(
			'ID'            => $legacy_record_id,
			'post_password' => 'secret649',
		)
	);
	wp_set_current_user( (int) $page_editor_id );
	wp_mem_read_matrix_assert( user_can( (int) $page_editor_id, 'edit_post', $legacy_record_id ), 'Page editor should edit the password-protected legacy record.' );
	wp_mem_read_matrix_assert( ! wp_mem_record_has_parent_access( $legacy_record_id, (int) $page_editor_id ), 'Page editor should lack parent database access.' );
	wp_mem_read_matrix_assert(
		wp_mem_permissions_can_read_document( $legacy_record_id, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ),
		'Password-protected legacy record should stay readable to its page editor.'
	);

	wp_set_current_user( $editor_id );
	$anonymous_reference = wp_mem_feature_25_resolve_reference( $private_id, 'Private 649', '', 'page-link', 0 );
	wp_mem_read_matrix_assert( empty( $anonymous_reference['visible'] ), 'Explicit anonymous viewer must not inherit the signed-in editor read.' );
	wp_mem_read_matrix_assert( 'Private 649' !== $anonymous_reference['label'], 'Explicit anonymous viewer must not receive a private page label.' );

	fwrite( STDOUT, "Read matrix matches pinned snapshot.\n" );
	exit( 0 );
}

fwrite( STDOUT, $encoded . "\n" );
