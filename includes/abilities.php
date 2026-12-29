<?php
/**
 * Publish workspace operations through the WordPress Abilities API.
 *
 * WordPress.com reads the site's Abilities REST catalog and runs approved
 * operations as the connected user. No credentials or extra server needed.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

// Keep the rest of the plugin usable on WordPress versions before 6.9.
if ( function_exists( 'wp_register_ability_category' ) && function_exists( 'wp_register_ability' ) ) {
	add_action( 'wp_abilities_api_categories_init', 'wp_mem_mcp_category' );
	add_action( 'wp_abilities_api_init', 'wp_mem_mcp_abilities' );
}

function wp_mem_mcp_category(): void {
	wp_register_ability_category(
		'wp-mem',
		array(
			'label'       => 'wp-mem',
			'description' => __( 'Work with documents, databases and collaborators in your private workspace.', 'wp-mem' ),
		)
	);
}

function wp_mem_mcp_abilities(): void {
	foreach ( glob( __DIR__ . '/abilities/*.php' ) as $module ) {
		require_once $module;
	}
}

function wp_mem_mcp_id( string $description = '' ): array {
	return array( 'type' => 'integer', 'minimum' => 1 ) + ( $description ? array( 'description' => $description ) : array() );
}

function wp_mem_mcp_string( string $description = '', array $enum = array() ): array {
	$schema = array( 'type' => 'string' );
	if ( '' !== $description ) {
		$schema['description'] = $description;
	}
	if ( $enum ) {
		$schema['enum'] = $enum;
	}
	return $schema;
}

function wp_mem_mcp_list( array $items ): array {
	return array( 'type' => 'array', 'items' => $items );
}

function wp_mem_mcp_object( array $properties, array $required = array() ): array {
	$schema = array( 'type' => 'object', 'additionalProperties' => false );
	if ( $properties ) {
		$schema['properties'] = $properties;
	}
	if ( $required ) {
		$schema['required'] = $required;
	}
	return $schema;
}

/**
 * Keep transport metadata, access to the workspace and input validation
 * consistent. Resource-specific permissions still apply to every operation.
 *
 * @param int[] $features Roadmap feature IDs covered by this operation.
 * @param string $mode read, write, set (idempotent), destructive or delete.
 */
function wp_mem_mcp_register(
	string $slug,
	array $features,
	string $label,
	string $description,
	string $mode,
	array $properties,
	array $required,
	callable $execute,
	?callable $permission = null,
	array $output = array()
): void {
	$input_schema  = wp_mem_mcp_object( $properties, $required );
	$output_schema = array( 'type' => 'object' );
	if ( ! $required ) {
		// WordPress passes null when a GET has no query parameters.
		$input_schema['default'] = array();
	}
	if ( $output ) {
		$output_schema['properties'] = $output;
	}

	wp_register_ability(
		'wp-mem/' . $slug,
		array(
			'category'              => 'wp-mem',
			'label'                 => $label,
			'description'           => $description,
			'input_schema'          => $input_schema,
			'output_schema'         => $output_schema,
			'required_capabilities' => array( 'read' ),
			'permission_callback'   => static function ( mixed $input = array() ) use ( $permission ): mixed {
				if ( ! is_user_logged_in() || ! current_user_can( 'read' ) || ! is_array( $input ) ) {
					return false;
				}
				return $permission ? $permission( $input ) : true;
			},
			'execute_callback'      => $execute,
			'meta'                  => array(
				'public'          => true,
				'show_in_rest'    => true,
				'mcp'             => array( 'public' => true ),
				'wp_mem_features' => $features,
				'annotations'     => array(
					'readonly'    => 'read' === $mode,
					'destructive' => in_array( $mode, array( 'destructive', 'delete' ), true ),
					'idempotent'  => in_array( $mode, array( 'read', 'set', 'delete' ), true ),
				),
			),
		)
	);
}

/**
 * Dispatch an internal request to a fixed plugin route. The caller supplies
 * validated values, never a URL, method, authentication header or route name.
 * Core runs the normal validation, permission callbacks and response filters.
 */
function wp_mem_mcp_request( string $method, string $path, array $params = array(), array $files = array() ): array|WP_Error {
	if ( ! preg_match( '~^(?:/[a-zA-Z0-9_-]+)+$~D', $path ) ) {
		return new WP_Error( 'wp_mem_invalid_path', __( 'Invalid workspace resource.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	$request = new WP_REST_Request( $method, '/wp-mem/v1' . $path );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} elseif ( $files ) {
		$request->set_file_params( $files );
		$request->set_body_params( $params );
	} elseif ( $params ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}

	$response = rest_do_request( $request );
	return $response->is_error() ? $response->as_error() : $response->get_data();
}
