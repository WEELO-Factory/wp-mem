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

function wp_mem_read_matrix_grant_users( int $page_id, array $user_ids, string $level = 'view' ): void {
	$grants = array();
	foreach ( $user_ids as $user_id ) {
		$grants[] = array(
			'id'         => 'grt_649_' . $page_id . '_' . $user_id . '_' . $level,
			'page_id'    => $page_id,
			'user_id'    => (int) $user_id,
			'level'      => $level,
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

function wp_mem_read_matrix_row( WP_Post $post, int $user_id ): array {
	return array(
		'transfer'     => wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ),
		'commands'     => wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ),
		'tree'         => wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::Document ),
		'document'     => wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::Document ),
		'mentions'     => wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::Document ),
		'feature23'    => wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::Document ),
		'databases'    => wp_mem_permissions_can_read_document( $post, null, WP_Mem_Document_Read_Policy::DatabaseView ),
		'feature22'    => wp_mem_permissions_can_read_document( $post, (int) $user_id, WP_Mem_Document_Read_Policy::Document ),
		'export'       => wp_mem_workspace_export_includes_document(
			$post,
			array(
				'includePrivate' => true,
				'includeDrafts'  => true,
			)
		),
		'initial'      => ( $user_id > 0 && wp_mem_permissions_can_read_document( $post, $user_id, WP_Mem_Document_Read_Policy::Document ) ),
		'navigation'   => wp_mem_mcp_navigation_favorite_visible( (int) $post->ID, $user_id ),
		'pages'        => wp_mem_read_matrix_bool( wp_mem_mcp_pages_unavailable_document_error( (int) $post->ID ) ),
		'wiki'         => class_exists( 'WP_Mem_Feature_38_Wiki' ) ? WP_Mem_Feature_38_Wiki::can_read_page( $post, $user_id ) : false,
		'coreReadPost' => $user_id > 0 ? user_can( $user_id, 'read_post', $post->ID ) : false,
	);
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
$pending_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'pending',
		'post_title'   => 'Pending 677',
		'post_content' => 'pending',
		'post_author'  => $admin_id,
	)
);
$future_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'future',
		'post_title'    => 'Future 677',
		'post_content'  => 'future',
		'post_author'   => $admin_id,
		'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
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
$password_view_share_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'draft',
		'post_title'    => 'Password view share 677',
		'post_content'  => 'password-view',
		'post_password' => 'secret677',
		'post_author'   => $admin_id,
	)
);
wp_mem_read_matrix_publish_public( $password_view_share_id );
wp_update_post(
	array(
		'ID'            => $password_view_share_id,
		'post_password' => 'secret677',
	)
);
wp_mem_read_matrix_grant_users( $password_view_share_id, array( $reader_id ), 'view' );
$password_edit_share_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'draft',
		'post_title'    => 'Password edit share 677',
		'post_content'  => 'password-edit',
		'post_password' => 'secret677',
		'post_author'   => $admin_id,
	)
);
wp_mem_read_matrix_publish_public( $password_edit_share_id );
wp_update_post(
	array(
		'ID'            => $password_edit_share_id,
		'post_password' => 'secret677',
	)
);
wp_mem_read_matrix_grant_users( $password_edit_share_id, array( $reader_id ), 'edit' );
$password_draft_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'draft',
		'post_title'    => 'Password draft 677',
		'post_content'  => 'password-draft',
		'post_password' => 'secret677',
		'post_author'   => $admin_id,
	)
);
wp_mem_read_matrix_grant_users( $password_draft_id, array( $reader_id ), 'edit' );
$author_password_draft_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'draft',
		'post_title'    => 'Author password draft 677',
		'post_content'  => 'author-password-draft',
		'post_password' => 'secret677',
		'post_author'   => $reader_id,
	)
);
$legacy_private_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Legacy visibility 677',
		'post_content' => 'legacy',
		'post_author'  => $admin_id,
	)
);
wp_mem_read_matrix_publish_public( $legacy_private_id );
update_post_meta( $legacy_private_id, '_wp_mem_visibility', 'private' );
update_post_meta( $legacy_private_id, '_wp_mem_allowed_user_ids', array( $admin_id ) );
$legacy_allowed_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Legacy allowed 677',
		'post_content' => 'legacy-allowed',
		'post_author'  => $admin_id,
	)
);
update_post_meta( $legacy_allowed_id, '_wp_mem_audience', 'private' );
update_post_meta( $legacy_allowed_id, '_wp_mem_visibility', 'private' );
update_post_meta( $legacy_allowed_id, '_wp_mem_allowed_user_ids', array( $reader_id ) );
$reader_draft_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Reader draft 677',
		'post_content' => 'reader-draft',
		'post_author'  => $reader_id,
	)
);
$reader_private_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Reader private 677',
		'post_content' => 'reader-private',
		'post_author'  => $reader_id,
	)
);
update_post_meta( $reader_private_id, '_wp_mem_audience', 'private' );
$reader_password_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'draft',
		'post_title'    => 'Reader password 677',
		'post_content'  => 'reader-password',
		'post_password' => 'secret677',
		'post_author'   => $reader_id,
	)
);
wp_mem_read_matrix_publish_public( $reader_password_id );
wp_update_post(
	array(
		'ID'            => $reader_password_id,
		'post_password' => 'secret677',
	)
);
$reader_publish_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Reader publish 677',
		'post_content' => 'reader-publish',
		'post_author'  => $reader_id,
	)
);
wp_mem_read_matrix_publish_public( $reader_publish_id );
$reader_pending_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'pending',
		'post_title'   => 'Reader pending 677',
		'post_content' => 'reader-pending',
		'post_author'  => $reader_id,
	)
);
$reader_future_id = wp_mem_read_matrix_insert(
	array(
		'post_type'     => 'page',
		'post_status'   => 'future',
		'post_title'    => 'Reader future 677',
		'post_content'  => 'reader-future',
		'post_author'   => $reader_id,
		'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
	)
);
$reassign_draft_id = wp_mem_read_matrix_insert(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Reassigned draft 677',
		'post_content' => 'reassign',
		'post_author'  => $reader_id,
	)
);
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
	'publish'             => $publish_id,
	'private'             => $private_id,
	'internal'            => $internal_id,
	'draft'               => $draft_id,
	'pending'             => $pending_id,
	'future'              => $future_id,
	'password'            => $password_id,
	'shared'              => $shared_id,
	'password_view_share' => $password_view_share_id,
	'password_edit_share' => $password_edit_share_id,
	'password_draft'      => $password_draft_id,
	'legacy_visibility'   => $legacy_private_id,
	'legacy_allowed'      => $legacy_allowed_id,
	'author_draft'        => $reader_draft_id,
	'author_private'      => $reader_private_id,
	'author_password'     => $reader_password_id,
	'author_publish'      => $reader_publish_id,
	'author_pending'      => $reader_pending_id,
	'author_future'       => $reader_future_id,
	'author_password_draft' => $author_password_draft_id,
	'post'                => $post_id,
	'record'              => $record_id,
	'orphan_record'       => $orphan_record_id,
	'trash'               => $trash_id,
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
		$row = wp_mem_read_matrix_row( $post, (int) $user_id );
		$results[ $user_label ][ $post_label ] = $row;
		$policy_map = array(
			WP_Mem_Document_Read_Policy::Document->value     => $row['document'],
			WP_Mem_Document_Read_Policy::DatabaseView->value => $row['databases'],
			WP_Mem_Document_Read_Policy::Reference->value => $row['databases'] && ( 0 === wp_mem_permissions_record_db_id( $post ) || wp_mem_record_has_parent_access( $post->ID, (int) $user_id ) ),
		);
		foreach ( WP_Mem_Document_Read_Policy::cases() as $policy ) {
			wp_mem_read_matrix_assert( isset( $policy_map[ $policy->value ] ), 'Policy ' . $policy->value . ' has no matrix row.' );
			$actual = wp_mem_permissions_can_read_document( $post, null, $policy );
			wp_mem_read_matrix_assert( $actual === $policy_map[ $policy->value ], 'Policy ' . $policy->value . ' drifted for ' . $user_label . '/' . $post_label );
		}
	}
}

wp_set_current_user( $reader_id );
require_once ABSPATH . 'wp-includes/class-phpass.php';
$hasher             = new PasswordHash( 8, true );
$cookie             = 'wp-postpass_' . md5( (string) get_option( 'siteurl' ) );
$_COOKIE[ $cookie ] = $hasher->HashPassword( 'secret649' );
$password_post      = get_post( $password_id );
wp_mem_read_matrix_assert( $password_post instanceof WP_Post, 'Missing password fixture for cookie check.' );
wp_mem_read_matrix_assert( ! post_password_required( $password_post ), 'Password cookie should unlock core rendering.' );
$results['reader_password_cookie'] = array(
	'password' => wp_mem_permissions_can_read_document( $password_post, $reader_id, WP_Mem_Document_Read_Policy::Document ),
);
unset( $_COOKIE[ $cookie ] );

wp_update_post(
	array(
		'ID'          => $reassign_draft_id,
		'post_author' => $editor_id,
	)
);
$reassigned = get_post( $reassign_draft_id );
wp_mem_read_matrix_assert( $reassigned instanceof WP_Post && (int) $reassigned->post_author === $editor_id, 'Could not reassign draft author.' );
wp_set_current_user( $reader_id );
$results['reassignment']['old_author_draft'] = wp_mem_permissions_can_read_document( $reassigned, $reader_id, WP_Mem_Document_Read_Policy::Document );
wp_set_current_user( $editor_id );
$results['reassignment']['new_author_draft'] = wp_mem_permissions_can_read_document( $reassigned, $editor_id, WP_Mem_Document_Read_Policy::Document );

wp_set_current_user( $admin_id );
$results['logged_in_literal_zero'] = array(
	'publish' => wp_mem_permissions_can_read_document( $publish_id, 0, WP_Mem_Document_Read_Policy::Document ),
);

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
wp_mem_read_matrix_assert( ! wp_mem_permissions_can_read_document( $legacy_record_id, null, WP_Mem_Document_Read_Policy::Reference ), 'Record mentions and backlinks require access to the parent database even for the author.' );
$results['author_record_without_parent'] = array(
	'database_view' => wp_mem_permissions_can_read_document( $legacy_record_id, null, WP_Mem_Document_Read_Policy::DatabaseView ),
	'document'      => wp_mem_permissions_can_read_document( $legacy_record_id, null, WP_Mem_Document_Read_Policy::Document ),
);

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

	wp_mem_read_matrix_assert(
		true === $results['author_record_without_parent']['database_view'],
		'The current author of a record can read it through DatabaseView without parent database access.'
	);
	wp_mem_read_matrix_assert(
		false === $results['author_record_without_parent']['document'],
		'Database records must stay unreadable through page features, including for the current author.'
	);
	wp_mem_read_matrix_assert(
		false === $results['logged_in_literal_zero']['publish'],
		'Literal user ID 0 must stay anonymous even while another user is logged in.'
	);
	$legacy_payload = wp_mem_document_build_payload( get_post( $legacy_record_id ) );
	wp_mem_read_matrix_assert(
		'page' === ( $legacy_payload['postType'] ?? '' ) && true === ( $legacy_payload['isRecord'] ?? false ),
		'A legacy page-backed record must be marked isRecord in the document payload.'
	);
	wp_mem_read_matrix_assert(
		true === $results['reader']['author_password_draft']['document'],
		'The current author of a password-protected draft can read it.'
	);

	wp_set_current_user( $editor_id );
	$anonymous_reference = wp_mem_feature_25_resolve_reference( $private_id, 'Private 649', '', 'page-link', 0 );
	wp_mem_read_matrix_assert( empty( $anonymous_reference['visible'] ), 'Explicit anonymous viewer must not inherit the signed-in editor read.' );
	wp_mem_read_matrix_assert( 'Private 649' !== $anonymous_reference['label'], 'Explicit anonymous viewer must not receive a private page label.' );
	$anonymous_public = wp_mem_feature_25_resolve_reference( $publish_id, 'Publish 649', '', 'page-link', 0 );
	wp_mem_read_matrix_assert( empty( $anonymous_public['visible'] ), 'Explicit anonymous viewer must not receive a published page through wp-mem features.' );

	fwrite( STDOUT, "Read matrix matches pinned snapshot.\n" );
	exit( 0 );
}

fwrite( STDOUT, $encoded . "\n" );
