<?php
/** Check discovery independently from the per-feature execution tests. */
defined( 'ABSPATH' ) || exit;

$base   = '/wp-abilities/v1/abilities';
$listed = array();
$page   = 1;
do {
	$request = new WP_REST_Request( 'GET', $base );
	$request->set_query_params( array( 'per_page' => 20, 'page' => $page, 'category' => 'wp-mem' ) );
	$response = rest_do_request( $request );
	mcp_assert( 200 === $response->get_status(), 'Ability catalog failed' );
	foreach ( $response->get_data() as $item ) {
		$listed[ $item['name'] ] = $item;
	}
	++$page;
} while ( $page <= (int) $response->get_headers()['X-WP-TotalPages'] );

// WordPress 6.9 and 7.0 do not support filtering wp_get_abilities by namespace.
$registered = array_filter( wp_get_abilities(), static fn( $name ) => str_starts_with( $name, 'wp-mem/' ), ARRAY_FILTER_USE_KEY );
ksort( $registered );
ksort( $listed );
mcp_assert( count( $registered ) > 0, 'No wp-mem abilities registered' );
mcp_assert( array_keys( $registered ) === array_keys( $listed ), 'REST discovery and registration disagree' );

if ( function_exists( 'mcp_adapter_tool' ) ) {
	$tools = array_column( mcp_rpc( 'tools/list' )['result']['tools'], 'name' );
	mcp_assert( in_array( 'mcp-adapter-execute-ability', $tools, true ), 'MCP execution is missing' );
	$discovered = array_column( mcp_adapter_tool( 'discover-abilities' )['abilities'], 'name' );
	mcp_assert( ! array_diff( array_keys( $listed ), $discovered ), 'MCP discovery omitted a workspace ability' );
}

foreach ( $listed as $name => $item ) {
	$ability = $registered[ $name ];
	$meta    = $ability->get_meta();
	$schema  = $item['input_schema'];
	$slug    = substr( $name, 7 );
	mcp_assert( $meta['public'] && $meta['show_in_rest'] && $meta['mcp']['public'], "Missing exposure flag for $name" );
	mcp_assert( ! empty( $meta['wp_mem_features'] ) && ! array_diff( $meta['wp_mem_features'], mcp_feature_ids() ), "Invalid feature IDs for $name" );
	mcp_assert( $item['label'] && $item['description'] && 'wp-mem' === $item['category'], "Missing description for $name" );
	mcp_assert( 'object' === $schema['type'] && false === $schema['additionalProperties'], "Unbounded input for $name" );
	mcp_assert( 'object' === $item['output_schema']['type'], "Missing output schema for $name" );
	mcp_assert( ! array_diff( $schema['required'] ?? array(), array_keys( (array) ( $schema['properties'] ?? array() ) ) ), "Undeclared inputs for $name" );
	foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $annotation ) {
		mcp_assert( is_bool( $item['meta']['annotations'][ $annotation ] ), "Missing $annotation for $name" );
	}
	$detail = rest_do_request( $base . '/' . $name );
	mcp_assert( 200 === $detail->get_status() && $detail->get_data()['name'] === $name, "Describe failed for $name" );
	if ( function_exists( 'mcp_adapter_tool' ) ) {
		$info = mcp_adapter_tool( 'get-ability-info', array( 'ability_name' => $name ) );
		mcp_assert( ( $info['name'] ?? '' ) === $name && isset( $info['input_schema'], $info['output_schema'] ), "MCP describe failed for $name" );
	}

	// Reject extra parameters, including attempts to override the route or caller.
	mcp_assert( 400 === mcp_response( $slug, array( 'unauthorizedOverride' => 1 ) )->get_status(), "Unexpected input accepted for $name" );
	$wrong_method = $meta['annotations']['readonly'] ? 'POST' : 'GET';
	mcp_assert( 405 === mcp_response( $slug, array(), $wrong_method )->get_status(), "Wrong method allowed for $name" );
}

wp_set_current_user( 0 );
mcp_assert( 401 === rest_do_request( $base )->get_status(), 'Anonymous discovery' );
foreach ( $registered as $name => $ability ) {
	mcp_assert( false === $ability->check_permissions( array() ), "Anonymous access to $name" );
}
