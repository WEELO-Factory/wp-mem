<?php
/**
 * WordPress Abilities API operations for reversible multi-home Team Wiki pages (#38, #492).
 *
 * Loaded during wp_abilities_api_init by includes/abilities.php.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Permission callback for set-wiki-home (#38, #492).
 *
 * Enforces both wiki configuration rights (`edit_pages`) and edit access to the
 * specific eligible target page.
 *
 * @param array<string, mixed> $input Validated input.
 * @return true|WP_Error
 */
function wp_mem_mcp_wiki_homes_can_set_home( array $input ) {
	$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
	if ( $page_id <= 0
		|| ! class_exists( 'WP_Mem_Feature_38_Wiki' )
		|| ! WP_Mem_Feature_38_Wiki::can_manage_wiki_home( $page_id ) ) {
		return new WP_Error(
			'forbidden',
			__( 'You are not allowed to change wiki mode for this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Execute list-wiki-homes: discover all readable wiki homes (explicit homes and any
 * readable legacy configured wiki root) without disclosing restricted pages.
 *
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_wiki_homes_list() {
	$data = wp_mem_mcp_request( 'GET', '/wiki/homes' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$user_id   = (int) get_current_user_id();
	$raw_homes = isset( $data['homes'] ) && is_array( $data['homes'] ) ? $data['homes'] : array();
	$homes     = array();

	foreach ( $raw_homes as $home ) {
		if ( ! is_array( $home ) || empty( $home['id'] ) ) {
			continue;
		}
		$home_id = (int) $home['id'];
		$post    = get_post( $home_id );
		if ( ! ( $post instanceof WP_Post ) || wp_mem_tree_is_record( $home_id ) ) {
			continue;
		}
		if ( ! empty( $post->post_password ) && ! wp_mem_tree_can_read_page( $post, $user_id ) ) {
			continue;
		}
		$homes[] = array(
			'id'    => $home_id,
			'title' => (string) ( $home['title'] ?? '' ),
		);
	}

	return array(
		'total' => count( $homes ),
		'homes' => $homes,
	);
}

/**
 * Execute set-wiki-home: enable or undo explicit wiki home mode on an eligible page.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_wiki_homes_set_home( array $input ) {
	$page_id = (int) $input['pageId'];
	$enabled = (bool) $input['enabled'];

	$result = wp_mem_mcp_request(
		'POST',
		'/wiki/pages/' . $page_id . '/home',
		array( 'enabled' => $enabled )
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	if ( isset( $result['index'] ) && is_array( $result['index'] ) && function_exists( 'wp_mem_mcp_navigation_filter_wiki_index' ) ) {
		$result['index'] = wp_mem_mcp_navigation_filter_wiki_index( $result['index'] );
	}

	return $result;
}

wp_mem_mcp_register(
	'list-wiki-homes',
	array( 38 ),
	'List accessible wiki homes',
	'Discover all readable wiki homes on this site, including independently enabled wiki home pages and any readable legacy configured wiki root. Omits restricted, private, trashed, or password-locked homes.',
	'read',
	array(),
	array(),
	'wp_mem_mcp_wiki_homes_list',
	static fn() => wp_mem_tree_rest_permission(),
	array(
		'total' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Count of readable wiki homes.',
		),
		'homes' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Readable wiki home page ID.' ),
					'title' => wp_mem_mcp_string( 'Readable wiki home page title.' ),
				),
				array( 'id', 'title' )
			)
		),
	)
);

wp_mem_mcp_register(
	'set-wiki-home',
	array( 38 ),
	'Turn a page into a wiki home or undo wiki mode',
	'Enable (enabled: true) or undo (enabled: false) wiki home mode on an eligible WordPress page while keeping its ID, URL, editable blocks, hierarchy, revisions, ownership, permissions, links, and review metadata intact. Independent of other wiki homes and the legacy site-wide root. Requires edit_pages configuration rights and edit access to the target page.',
	'set',
	array(
		'pageId'  => wp_mem_mcp_id( 'Eligible editable WordPress page ID.' ),
		'enabled' => array(
			'type'        => 'boolean',
			'description' => 'True to turn the page into a wiki home; false to undo wiki mode.',
		),
	),
	array( 'pageId', 'enabled' ),
	'wp_mem_mcp_wiki_homes_set_home',
	'wp_mem_mcp_wiki_homes_can_set_home',
	array(
		'ok'      => array( 'type' => 'boolean' ),
		'pageId'  => wp_mem_mcp_id( 'Updated page ID.' ),
		'title'   => wp_mem_mcp_string( 'Page title.' ),
		'isHome'  => array(
			'type'        => 'boolean',
			'description' => 'Whether explicit wiki home mode is now enabled on this page.',
		),
		'changed' => array(
			'type'        => 'boolean',
			'description' => 'True when the call changed wiki home state; false when repeating an already-active state.',
		),
		'wiki'    => array(
			'type'        => array( 'object', 'null' ),
			'description' => 'Refreshed page wiki context matching wp-mem/get-document.',
		),
		'index'   => wp_mem_mcp_navigation_schema( 'wiki_index' ),
		'homes'   => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Readable wiki home page ID.' ),
					'title' => wp_mem_mcp_string( 'Readable wiki home page title.' ),
				),
				array( 'id', 'title' )
			)
		),
	)
);
