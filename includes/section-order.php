<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_HOME_SECTION_ORDER_OPTION' ) ) {
	define( 'WP_MEM_HOME_SECTION_ORDER_OPTION', 'wp_mem_home_section_order' );
}

if ( ! defined( 'WP_MEM_SIDEBAR_SECTION_ORDER_OPTION' ) ) {
	define( 'WP_MEM_SIDEBAR_SECTION_ORDER_OPTION', 'wp_mem_sidebar_section_order' );
}

function wp_mem_section_order_defaults( string $surface ): array {
	if ( 'home' === $surface ) {
		return array( 'assignments', 'recents', 'favorites', 'pages', 'posts', 'databases' );
	}
	if ( 'sidebar' === $surface ) {
		return array( 'wikis', 'create', 'favorites', 'recents', 'personal', 'shared', 'databases' );
	}
	return array();
}

function wp_mem_section_order_option_name( string $surface ): string {
	return 'home' === $surface ? WP_MEM_HOME_SECTION_ORDER_OPTION : WP_MEM_SIDEBAR_SECTION_ORDER_OPTION;
}

function wp_mem_section_order_normalize( mixed $stored, string $surface ): array {
	$defaults = wp_mem_section_order_defaults( $surface );
	if ( empty( $defaults ) ) {
		return array();
	}

	$allowed = array_flip( $defaults );
	$result  = array();
	$seen    = array();

	if ( is_array( $stored ) ) {
		foreach ( $stored as $item ) {
			if ( ! is_string( $item ) || ! isset( $allowed[ $item ] ) || isset( $seen[ $item ] ) ) {
				continue;
			}
			$seen[ $item ] = true;
			$result[]      = $item;
		}
	}

	foreach ( $defaults as $section_id ) {
		if ( ! isset( $seen[ $section_id ] ) ) {
			$result[] = $section_id;
		}
	}

	return $result;
}

function wp_mem_section_order_validate_input( mixed $raw, string $surface ): array {
	$defaults = wp_mem_section_order_defaults( $surface );
	if ( empty( $defaults ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_section_order_invalid_surface',
			'message' => 'Unknown section order surface.',
			'status'  => 400,
		);
	}

	if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_section_order_invalid_list',
			'message' => sprintf( 'The %s section order must be a list of section identifiers.', $surface ),
			'status'  => 400,
		);
	}

	$allowed = array_flip( $defaults );
	$seen    = array();
	$cleaned = array();

	foreach ( $raw as $entry ) {
		if ( ! is_string( $entry ) || ! isset( $allowed[ $entry ] ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_section_order_unknown_section',
				'message' => sprintf( 'Unsupported section identifier in %s section order.', $surface ),
				'status'  => 400,
			);
		}
		if ( isset( $seen[ $entry ] ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_section_order_duplicate_section',
				'message' => sprintf( 'Duplicate section identifier in %s section order.', $surface ),
				'status'  => 400,
			);
		}
		$seen[ $entry ] = true;
		$cleaned[]      = $entry;
	}

	foreach ( $defaults as $section_id ) {
		if ( ! isset( $seen[ $section_id ] ) ) {
			$cleaned[] = $section_id;
		}
	}

	return array(
		'ok'    => true,
		'value' => $cleaned,
	);
}

function wp_mem_section_order_evaluate_update( array $current, array $input ): array {
	$orig_home    = wp_mem_section_order_normalize( $current['home'] ?? null, 'home' );
	$orig_sidebar = wp_mem_section_order_normalize( $current['sidebar'] ?? null, 'sidebar' );

	$original = array(
		'home'     => $orig_home,
		'sidebar'  => $orig_sidebar,
		'defaults' => array(
			'home'    => wp_mem_section_order_defaults( 'home' ),
			'sidebar' => wp_mem_section_order_defaults( 'sidebar' ),
		),
		'scope'    => 'self-site',
	);

	foreach ( array_keys( $input ) as $key ) {
		if ( 'home' !== $key && 'sidebar' !== $key ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_section_order_unsupported_field',
				'message' => 'Section order updates only accept home and sidebar lists for the signed-in user.',
				'status'  => 400,
				'order'   => $original,
			);
		}
	}

	$has_home    = array_key_exists( 'home', $input );
	$has_sidebar = array_key_exists( 'sidebar', $input );
	if ( ! $has_home && ! $has_sidebar ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_section_order_empty_update',
			'message' => 'Provide home or sidebar section order to update.',
			'status'  => 400,
			'order'   => $original,
		);
	}

	$next_home = $orig_home;
	if ( $has_home ) {
		$validated_home = wp_mem_section_order_validate_input( $input['home'], 'home' );
		if ( empty( $validated_home['ok'] ) ) {
			return array(
				'ok'      => false,
				'code'    => $validated_home['code'],
				'message' => $validated_home['message'],
				'status'  => $validated_home['status'],
				'order'   => $original,
			);
		}
		$next_home = $validated_home['value'];
	}

	$next_sidebar = $orig_sidebar;
	if ( $has_sidebar ) {
		$validated_sidebar = wp_mem_section_order_validate_input( $input['sidebar'], 'sidebar' );
		if ( empty( $validated_sidebar['ok'] ) ) {
			return array(
				'ok'      => false,
				'code'    => $validated_sidebar['code'],
				'message' => $validated_sidebar['message'],
				'status'  => $validated_sidebar['status'],
				'order'   => $original,
			);
		}
		$next_sidebar = $validated_sidebar['value'];
	}

	return array(
		'ok'      => true,
		'changed' => array(
			'home'    => $has_home && $next_home !== $orig_home,
			'sidebar' => $has_sidebar && $next_sidebar !== $orig_sidebar,
		),
		'order'   => array(
			'home'     => $next_home,
			'sidebar'  => $next_sidebar,
			'defaults' => $original['defaults'],
			'scope'    => 'self-site',
		),
	);
}

function wp_mem_section_order_get_surface( int $user_id, string $surface ): array {
	if ( $user_id <= 0 || ! function_exists( 'get_user_meta' ) ) {
		return wp_mem_section_order_defaults( $surface );
	}
	global $wpdb;
	$prefix = isset( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ? (string) $wpdb->get_blog_prefix() : '';
	$stored = get_user_meta( $user_id, $prefix . wp_mem_section_order_option_name( $surface ), true );
	return wp_mem_section_order_normalize( $stored, $surface );
}

function wp_mem_section_order_save_surface( int $user_id, string $surface, array $order ): bool {
	if ( $user_id <= 0 || ! function_exists( 'update_user_option' ) ) {
		return false;
	}
	$normalized = wp_mem_section_order_normalize( $order, $surface );
	$option     = wp_mem_section_order_option_name( $surface );
	$updated    = update_user_option( $user_id, $option, $normalized, false );
	return (bool) $updated || wp_mem_section_order_get_surface( $user_id, $surface ) === $normalized;
}

function wp_mem_section_order_get( int $user_id ): array {
	return array(
		'home'     => wp_mem_section_order_get_surface( $user_id, 'home' ),
		'sidebar'  => wp_mem_section_order_get_surface( $user_id, 'sidebar' ),
		'defaults' => array(
			'home'    => wp_mem_section_order_defaults( 'home' ),
			'sidebar' => wp_mem_section_order_defaults( 'sidebar' ),
		),
		'scope'    => 'self-site',
	);
}

function wp_mem_section_order_permission(): bool|WP_Error {
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
		return new WP_Error(
			'rest_not_logged_in',
			__( 'You must be signed in to customize workspace layout.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	if ( ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_section_order_forbidden',
			__( 'You do not have permission to customize workspace layout.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

function wp_mem_section_order_reject_unexpected_query_params( WP_REST_Request $request ): bool|WP_Error {
	$query = $request->get_query_params();
	if ( empty( $query ) ) {
		return true;
	}
	$allowed = array( 'rest_route', '_locale', '_wpnonce', '_envelope', '_method', '_jsonp' );
	foreach ( array_keys( $query ) as $key ) {
		if ( ! in_array( (string) $key, $allowed, true ) ) {
			return new WP_Error(
				'wp_mem_section_order_unsupported_field',
				__( 'Section order requests are self-only and cannot include unsupported parameters.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}
	return true;
}

function wp_mem_section_order_rest_get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$query_check = wp_mem_section_order_reject_unexpected_query_params( $request );
	if ( is_wp_error( $query_check ) ) {
		return $query_check;
	}
	return rest_ensure_response( wp_mem_section_order_get( (int) get_current_user_id() ) );
}

function wp_mem_section_order_rest_update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$json = $request->get_json_params();
	$body = is_array( $json ) ? $json : $request->get_body_params();

	$query = $request->get_query_params();
	foreach ( $query as $key => $value ) {
		if ( in_array( (string) $key, array( 'rest_route', '_locale', '_wpnonce' ), true ) ) {
			continue;
		}
		$body[ $key ] = $value;
	}

	$user_id    = (int) get_current_user_id();
	$current    = wp_mem_section_order_get( $user_id );
	$evaluation = wp_mem_section_order_evaluate_update( $current, $body );

	if ( empty( $evaluation['ok'] ) ) {
		return new WP_Error(
			(string) ( $evaluation['code'] ?? 'wp_mem_section_order_invalid' ),
			(string) ( $evaluation['message'] ?? __( 'Section order could not be updated.', 'wp-mem' ) ),
			array( 'status' => (int) ( $evaluation['status'] ?? 400 ) )
		);
	}

	$next = $evaluation['order'];
	if ( ! empty( $evaluation['changed']['home'] ) ) {
		if ( ! wp_mem_section_order_save_surface( $user_id, 'home', $next['home'] ) ) {
			return new WP_Error(
				'wp_mem_section_order_save_failed',
				__( 'Could not save Home section order.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
	}
	if ( ! empty( $evaluation['changed']['sidebar'] ) ) {
		if ( ! wp_mem_section_order_save_surface( $user_id, 'sidebar', $next['sidebar'] ) ) {
			return new WP_Error(
				'wp_mem_section_order_save_failed',
				__( 'Could not save Sidebar section order.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
	}

	return rest_ensure_response( wp_mem_section_order_get( $user_id ) );
}

function wp_mem_section_order_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/section-order',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_section_order_rest_get',
				'permission_callback' => 'wp_mem_section_order_permission',
				'args'                => array(),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_section_order_rest_update',
				'permission_callback' => 'wp_mem_section_order_permission',
				'args'                => array(),
			),
		)
	);
}

function wp_mem_section_order_entry_config( mixed $config ): mixed {
	if ( ! is_array( $config ) ) {
		return $config;
	}
	$user_id = isset( $config['userId'] ) ? (int) $config['userId'] : 0;
	if ( $user_id <= 0 && function_exists( 'get_current_user_id' ) ) {
		$user_id = (int) get_current_user_id();
	}
	$order                         = wp_mem_section_order_get( $user_id );
	$config['homeSectionOrder']    = $order['home'];
	$config['sidebarSectionOrder'] = $order['sidebar'];
	return $config;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_section_order_register_routes' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_mem_entry_config', 'wp_mem_section_order_entry_config' );
}
