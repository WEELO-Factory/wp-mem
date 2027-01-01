<?php

defined( 'ABSPATH' ) || exit;

( static function (): void {
	global $wpdb;

	$default_home    = array( 'assignments', 'recents', 'favorites', 'pages', 'posts', 'databases' );
	$default_sidebar = array( 'wikis', 'create', 'favorites', 'recents', 'personal', 'shared', 'databases' );

	wp_set_current_user( 1 );
	mcp_feature( 29 );

	$initial = mcp_call( 'get-section-order' );
	mcp_assert( $default_home === $initial['home'], 'Admin default Home section order mismatch' );
	mcp_assert( $default_sidebar === $initial['sidebar'], 'Admin default Sidebar section order mismatch' );
	mcp_assert( $default_home === $initial['defaults']['home'], 'Default Home metadata mismatch' );
	mcp_assert( $default_sidebar === $initial['defaults']['sidebar'], 'Default Sidebar metadata mismatch' );
	mcp_assert( 'self-site' === $initial['scope'], 'Section order scope must be self-site' );

	$custom_home = array( 'databases', 'pages', 'posts', 'favorites', 'recents', 'assignments' );
	$after_home  = mcp_call( 'set-section-order', array( 'home' => $custom_home ) );
	mcp_assert( $custom_home === $after_home['home'], 'Custom Home section order did not save' );
	mcp_assert( $default_sidebar === $after_home['sidebar'], 'Updating Home must leave Sidebar unchanged' );

	$config = wp_mem_entry_build_config();
	mcp_assert( $custom_home === $config['homeSectionOrder'], 'wpMemConfig must include saved homeSectionOrder' );
	mcp_assert( $default_sidebar === $config['sidebarSectionOrder'], 'wpMemConfig must include default sidebarSectionOrder' );

	$partial_sidebar = mcp_call( 'set-section-order', array( 'sidebar' => array( 'databases', 'shared' ) ) );
	$expected_side   = array( 'databases', 'shared', 'wikis', 'create', 'favorites', 'recents', 'personal' );
	mcp_assert( $expected_side === $partial_sidebar['sidebar'], 'Partial Sidebar list must append missing defaults in canonical order' );
	mcp_assert( $custom_home === $partial_sidebar['home'], 'Updating Sidebar must preserve custom Home order' );

	$idempotent = mcp_call( 'set-section-order', array( 'sidebar' => $expected_side ) );
	mcp_assert( $expected_side === $idempotent['sidebar'], 'Idempotent set-section-order call should succeed' );

	mcp_assert(
		$expected_side === get_user_meta( 1, $wpdb->get_blog_prefix() . WP_MEM_SIDEBAR_SECTION_ORDER_OPTION, true ),
		'Sidebar section order must be persisted under the current site prefix'
	);

	mcp_denied( 'get-section-order', array( 'userId' => 2 ), 400 );
	mcp_denied( 'set-section-order', array(), 400 );
	mcp_denied( 'set-section-order', array( 'userId' => 2, 'home' => $default_home ), 400 );
	mcp_denied( 'set-section-order', array( 'home' => array( 'pages', 'unknown_section' ) ), 400 );
	mcp_denied( 'set-section-order', array( 'sidebar' => array( 'personal', 'personal' ) ), 400 );
	mcp_denied(
		'set-section-order',
		array(
			'home'    => array( 'posts', 'pages' ),
			'sidebar' => array( 'not-a-section' ),
		),
		400
	);

	$unchanged = mcp_call( 'get-section-order' );
	mcp_assert( $custom_home === $unchanged['home'], 'Atomic validation failure must leave Home order unchanged' );
	mcp_assert( $expected_side === $unchanged['sidebar'], 'Atomic validation failure must leave Sidebar order unchanged' );

	$reset_home = mcp_call( 'set-section-order', array( 'home' => array() ) );
	mcp_assert( $default_home === $reset_home['home'], 'Empty list must reset Home section order to default' );
	mcp_assert( $expected_side === $reset_home['sidebar'], 'Resetting Home must leave Sidebar unchanged' );

	$rest_req = new WP_REST_Request( 'POST', '/wp-mem/v1/section-order' );
	$rest_req->set_header( 'Content-Type', 'application/json' );
	$rest_req->set_body( wp_json_encode( array( 'sidebar' => array( 'personal', 'databases', 'shared' ) ) ) );
	$rest_res = rest_do_request( $rest_req );
	mcp_assert( 200 === $rest_res->get_status(), 'Direct REST POST /section-order failed' );
	mcp_assert(
		array( 'personal', 'databases', 'shared', 'wikis', 'create', 'favorites', 'recents' ) === $rest_res->get_data()['sidebar'],
		'Direct REST POST /section-order returned unexpected sidebar order'
	);

	$bad_query = new WP_REST_Request( 'GET', '/wp-mem/v1/section-order' );
	$bad_query->set_query_params( array( 'userId' => '1' ) );
	mcp_assert( 400 === rest_do_request( $bad_query )->get_status(), 'Direct REST GET /section-order must reject userId query param' );

	update_user_option( 3, WP_MEM_HOME_SECTION_ORDER_OPTION, array( 'databases' ), true );
	update_user_meta( 3, 'wp_99_' . WP_MEM_HOME_SECTION_ORDER_OPTION, array( 'databases' ) );
	wp_set_current_user( 3 );
	$reader_initial = mcp_call( 'get-section-order' );
	mcp_assert( $default_home === $reader_initial['home'], 'Subscriber Home order must stay isolated from admin, global options, and other sites' );
	mcp_assert( $default_sidebar === $reader_initial['sidebar'], 'Subscriber Sidebar order must stay isolated from admin' );

	update_user_meta( 3, $wpdb->get_blog_prefix() . WP_MEM_HOME_SECTION_ORDER_OPTION, array( 'corrupt', 42, 'posts', 'posts' ) );
	$reader_corrupt = mcp_call( 'get-section-order' );
	mcp_assert(
		array( 'posts', 'assignments', 'recents', 'favorites', 'pages', 'databases' ) === $reader_corrupt['home'],
		'Corrupt stored section order must normalize cleanly without dropping valid defaults'
	);
	delete_user_meta( 3, WP_MEM_HOME_SECTION_ORDER_OPTION );
	delete_user_meta( 3, 'wp_99_' . WP_MEM_HOME_SECTION_ORDER_OPTION );

	$reader_saved = mcp_call( 'set-section-order', array( 'home' => array( 'posts', 'pages' ) ) );
	mcp_assert( 'posts' === $reader_saved['home'][0] && 'pages' === $reader_saved['home'][1], 'Subscriber must be able to save personal section order' );

	wp_set_current_user( 1 );
	$admin_check = mcp_call( 'get-section-order' );
	mcp_assert( $default_home === $admin_check['home'], 'Subscriber update must not affect admin order' );

	$no_read_id = wp_insert_user(
		array(
			'user_login' => 'noread765',
			'user_email' => 'noread765@example.test',
			'user_pass'  => wp_generate_password( 24, true, true ),
			'role'       => '',
		)
	);
	mcp_assert( is_int( $no_read_id ) && $no_read_id > 0, 'Could not create no-read test user' );
	wp_set_current_user( $no_read_id );
	mcp_assert( 403 === mcp_response( 'get-section-order', array() )->get_status(), 'User without read capability must be denied get-section-order' );
	mcp_assert( 403 === mcp_response( 'set-section-order', array( 'home' => $default_home ) )->get_status(), 'User without read capability must be denied set-section-order' );

	wp_set_current_user( 0 );
	mcp_denied( 'get-section-order', array(), 401 );
	mcp_denied( 'set-section-order', array( 'home' => $default_home ), 401 );

	wp_set_current_user( 1 );
} )();
