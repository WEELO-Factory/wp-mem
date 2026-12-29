<?php
/**
 * Run activation.json on a fresh WordPress Playground site. For the network
 * case use activation-multisite.json with --site-url=http://example.test.
 */
defined( 'ABSPATH' ) || exit;
require_once ABSPATH . 'wp-admin/includes/plugin.php';

global $wpdb;
if ( ! isset( $phase ) || ! is_string( $phase ) ) {
	throw new RuntimeException( 'Missing activation phase.' );
}

function wp_mem_activation_check( $ok, $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

function wp_mem_activation_fixture( $type, string $status = 'publish', array $extra = array() ) {
	$id = wp_insert_post(
		$extra + array(
			'post_type'    => $type,
			'post_status'  => $status,
			'post_title'   => 'Privacy test',
			'post_content' => '<!-- wp:paragraph --><p>Keep this body.</p><!-- /wp:paragraph -->',
		),
		true
	);
	wp_mem_activation_check( ! is_wp_error( $id ), 'Fixture creation failed.' );
	return $id;
}

$plugin = 'wp-mem/wp-mem.php';
if ( 'activate' === $phase ) {
	wp_mem_activation_check( ! is_plugin_active( $plugin ), 'Start with an inactive plugin.' );
	$home     = wp_mem_activation_fixture( 'page' );
	$secret   = wp_mem_activation_fixture( 'page', 'publish', array( 'post_password' => 'passphrase' ) );
	$future   = wp_mem_activation_fixture( 'post', 'future', array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
	$draft    = wp_mem_activation_fixture( 'page', 'draft' );
	$pending  = wp_mem_activation_fixture( 'post', 'pending' );
	$trashed  = wp_mem_activation_fixture( 'post', 'trash' );
	$database = wp_mem_activation_fixture( 'wp_mem_db' );
	$record   = wp_mem_activation_fixture( 'page', 'publish', array( 'meta_input' => array( '_wp_mem_db' => $database ) ) );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $home );
	wp_mem_activation_check( wp_next_scheduled( 'publish_future_post', array( $future ) ), 'No publication scheduled.' );
	$batch = array();
	for ( $i = 0; $i < 102; ++$i ) {
		$id           = wp_mem_activation_fixture( $i % 2 ? 'post' : 'page' );
		$batch[ $id ] = get_post( $id )->to_array();
	}

	wp_mem_activation_check( null === activate_plugin( $plugin ), 'Activation failed.' );
	foreach ( $batch as $id => $expected ) {
		$expected['post_status'] = 'private';
		wp_mem_activation_check( $expected === get_post( $id )->to_array(), "Unexpected changes to $id." );
	}
	wp_mem_activation_check( 'publish' === get_post_status( $home ) && '1' === get_post_meta( $home, '_wp_mem_explicit_public', true ), 'Public homepage lost.' );
	wp_mem_activation_check( 'private' === get_post_status( $secret ), 'Passworded page still published.' );
	wp_mem_activation_check( 'private' === get_post_status( $future ) && ! wp_next_scheduled( 'publish_future_post', array( $future ) ), 'Scheduled post could still publish.' );
	wp_mem_activation_check( 'draft' === get_post_status( $draft ) && 'pending' === get_post_status( $pending ) && 'trash' === get_post_status( $trashed ), 'Unpublished statuses changed.' );
	wp_mem_activation_check( 'wp_mem_record' === get_post_type( $record ) && 'publish' === get_post_status( $record ), 'Legacy record access changed.' );
	$reader = wp_insert_user( array( 'user_login' => 'private-reader', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	wp_mem_activation_check( ! user_can( $reader, 'read_post', $id ) && user_can( 1, 'read_post', $id ), 'Native private capabilities changed.' );

	update_option( 'wp_mem_activation_test', array( $home, $id ) );
	deactivate_plugins( $plugin );
} elseif ( 'reactivate' === $phase ) {
	wp_mem_activation_check( ! is_plugin_active( $plugin ), 'Deactivation failed.' );
	list( $home, $old ) = get_option( 'wp_mem_activation_test' );
	$new = wp_mem_activation_fixture( 'post' );
	$set = wp_mem_activation_fixture( 'page', 'publish', array( 'post_password' => 'secret' ) );
	update_option( 'page_on_front', $set );
	wp_mem_activation_check( null === activate_plugin( $plugin ), 'Reactivation failed.' );
	wp_mem_activation_check( 'publish' === get_post_status( $home ), 'Explicit public choice lost on reactivation.' );
	wp_mem_activation_check( 'private' === get_post_status( $new ) && 'private' === get_post_status( $set ), 'Reactivation exposed new content.' );

	delete_option( 'wp_mem_privacy_version' );
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $old ) );
	clean_post_cache( $old );
	wp_mem_activation_check( 'publish' === get_post_status( $old ), 'Simulate a site upgraded in place without the activation hook. Missing upgrade fixture.');

	$block = static function ( $sql ) use ( $wpdb ) {
		return str_starts_with( $sql, "UPDATE $wpdb->posts SET post_status = 'private'" ) ? '' : $sql;
	};
	$abort = static function () {
		return static function ( $message, $title, $args ): void {
			throw new RuntimeException( $message, $args['response'] );
		};
	};
	$status = 0;
	add_filter( 'query', $block );
	add_filter( 'wp_die_handler', $abort );
	try {
		wp_mem_privacy_ensure_site();
	} catch ( RuntimeException $error ) {
		$status = $error->getCode();
	} finally {
		remove_filter( 'query', $block );
		remove_filter( 'wp_die_handler', $abort );
	}
	wp_mem_activation_check( 503 === $status && ! get_option( 'wp_mem_privacy_version' ), 'A refused write must stop the request and leave the migration retryable. Failed migration did not block public reads.');
} elseif ( 'upgrade' === $phase ) {
	list( $home, $old ) = get_option( 'wp_mem_activation_test' );
	wp_mem_activation_check( 'private' === get_post_status( $old ) && 'publish' === get_post_status( $home ), 'Silent upgrade did not migrate before the first read.' );
	wp_mem_activation_check( 1 === (int) get_option( 'wp_mem_privacy_version' ), 'Missing installation marker.' );
	delete_option( 'wp_mem_activation_test' );
	echo "Passed activation, reactivation and upgrade checks.\n";
} elseif ( 'network' === $phase ) {
	wp_mem_activation_check( is_multisite(), 'Expected a multisite fixture.' );
	$main  = get_current_blog_id();
	$first = wp_mem_activation_fixture( 'post' );
	$site  = wp_insert_site( array(
		'domain'  => get_current_site()->domain,
		'path'    => '/second-site/',
		'title'   => 'Second site',
		'user_id' => 1,
	) );
	wp_mem_activation_check( ! is_wp_error( $site ), 'Could not create second site.' );
	switch_to_blog( $site );
	$second = wp_mem_activation_fixture( 'page' );
	$home   = wp_mem_activation_fixture( 'page' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $home );
	restore_current_blog();
	wp_mem_activation_check( null === activate_plugin( $plugin, '', true ), 'Network activation failed.' );
	wp_mem_activation_check( get_current_blog_id() === $main && 'private' === get_post_status( $first ), 'Main site context or privacy changed.' );
	wp_mem_activation_check( wp_mem_settings_update_default_mode( 'native' )['ok'], 'Could not save the main site default.' );
	wp_mem_switch_set_mode( 1, 'workspace' );
	switch_to_blog( $site );
	wp_mem_activation_check( 'private' === get_post_status( $second ) && 'publish' === get_post_status( $home ), 'Wrong privacy policy on second site.' );
	wp_mem_activation_check( 'workspace' === wp_mem_default_admin_mode(), 'Main site default leaked to the second site.' );
	wp_mem_activation_check( false === get_user_option( WP_MEM_MODE_OPTION, 1 ), 'Main site override leaked to the second site.' );
	wp_mem_switch_set_mode( 1, 'native' );
	wp_mem_activation_check( 'native' === wp_mem_switch_get_mode( 1 ), 'Second site override did not take effect.' );

	$author = wpmu_create_user( 'networkcredit', wp_generate_password(), 'networkcredit@example.test' );
	wp_mem_activation_check( $author && grant_super_admin( $author ) && ! is_user_member_of_blog( $author ), '#494 A network administrator can be credited on a site without a local role. Expected a network-only super admin.');
	$network_page_id = wp_mem_activation_fixture( 'page', 'private', array( 'post_author' => $author ) );
	$doc             = wp_mem_document_build_payload( get_post( $network_page_id ) );
	wp_mem_activation_check( $author === $doc['ownerId'], 'Reader lost the credited network administrator.' );
	$assignment = wp_mem_validate_page_author( get_post( $second ), $author );
	wp_mem_activation_check( is_wp_error( $assignment ) && 'wp_mem_invalid_author' === $assignment->get_error_code(), 'New assignments must still require site membership.' );

	$due    = time() + HOUR_IN_SECONDS;
	$review = WP_Mem_Feature_38_Wiki::set_review_status( $network_page_id, 'verified', '', 1, null, gmdate( 'c', $due ) );
	wp_mem_activation_check( ! is_wp_error( $review ) && $author === $review['ownerId'], 'Wiki lost the network author.' );
	add_filter( 'pre_wp_mail', '__return_true' );
	add_filter( 'wp_mem_wiki_expiry_now', static fn() => $due );
	$reminder = wp_mem_wiki_expiry_handle_cron( $network_page_id );
	wp_mem_activation_check( $author === $reminder['ownerId'] && $reminder['inboxSent'], 'Network author did not receive the reminder.' );
	restore_current_blog();
	wp_mem_activation_check( 'native' === wp_mem_default_admin_mode() && 'workspace' === wp_mem_switch_get_mode( 1 ), 'Second site changes affected the main site opening mode.' );
	echo "Passed multisite privacy, opening mode and page ownership checks.\n";
}
