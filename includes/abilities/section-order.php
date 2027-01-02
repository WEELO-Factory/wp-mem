<?php

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$home_item    = wp_mem_mcp_string( 'Home page section identifier.', wp_mem_section_order_defaults( 'home' ) );
	$sidebar_item = wp_mem_mcp_string( 'Sidebar section identifier.', wp_mem_section_order_defaults( 'sidebar' ) );
	$home_list    = wp_mem_mcp_list( $home_item );
	$sidebar_list = wp_mem_mcp_list( $sidebar_item );

	$output_schema = array(
		'home'     => $home_list,
		'sidebar'  => $sidebar_list,
		'defaults' => wp_mem_mcp_object(
			array(
				'home'    => $home_list,
				'sidebar' => $sidebar_list,
			),
			array( 'home', 'sidebar' )
		),
		'scope'    => wp_mem_mcp_string( 'Preference isolation scope.', array( 'self-site' ) ),
	);

	wp_mem_mcp_register(
		'get-section-order',
		array( 29 ),
		'Get Home and Sidebar section order',
		'Read your personal order of Home page sections and Sidebar sections on this site, along with canonical default orders. Preferences are isolated to the signed-in user and current site.',
		'read',
		array(),
		array(),
		static function (): mixed {
			return wp_mem_mcp_request( 'GET', '/section-order' );
		},
		null,
		$output_schema
	);

	wp_mem_mcp_register(
		'set-section-order',
		array( 29 ),
		'Reorder Home or Sidebar sections',
		'Update your personal order of Home page sections and/or Sidebar sections on this site. Provide home and/or sidebar lists of unique valid section IDs; omitted sections append in canonical order, and an empty list resets that surface to default.',
		'set',
		array(
			'home'    => $home_list,
			'sidebar' => $sidebar_list,
		),
		array(),
		static function ( array $input ): mixed {
			return wp_mem_mcp_request( 'POST', '/section-order', $input );
		},
		null,
		$output_schema
	);
} )();
