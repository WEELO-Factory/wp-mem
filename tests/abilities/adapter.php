<?php
/**
 * A second, independent transport test using the upstream MCP Adapter. Sessions
 * belong to individual users. These are local JSON-RPC requests, not a claim
 * about a site's WordPress.com connection or its MCP switches.
 */
defined( 'ABSPATH' ) || exit;

function mcp_rpc( string $method, array $params = array() ): array {
	static $sessions = array();
	static $sequence = 0;
	$user            = get_current_user_id();
	$version         = '2025-11-25';
	if ( ! isset( $sessions[ $user ] ) && 'initialize' !== $method ) {
		mcp_rpc(
			'initialize',
			array(
				'protocolVersion' => $version,
				'capabilities'    => (object) array(),
				'clientInfo'      => array( 'name' => 'wp-mem-integration', 'version' => '1.0' ),
			)
		);
		mcp_rpc( 'notifications/initialized' );
	}
	$request = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_header( 'Accept', 'application/json, text/event-stream' );
	if ( isset( $sessions[ $user ] ) ) {
		$request->set_header( 'Mcp-Session-Id', $sessions[ $user ] );
		$request->set_header( 'MCP-Protocol-Version', $version );
	}
	$body = array( 'jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params );
	if ( 'notifications/initialized' !== $method ) {
		$body['id'] = ++$sequence;
	}
	$request->set_body( wp_json_encode( $body ) );
	$response = rest_do_request( $request );
	if ( 'notifications/initialized' === $method ) {
		mcp_assert( 202 === $response->get_status(), 'MCP initialization was not acknowledged' );
		return array();
	}
	$data = json_decode( wp_json_encode( $response->get_data() ), true, 512, JSON_THROW_ON_ERROR );
	mcp_assert( 200 === $response->get_status() && ( $data['id'] ?? null ) === $sequence, "Unexpected $method response" );
	if ( 'initialize' === $method ) {
		$headers = array_change_key_case( $response->get_headers() );
		mcp_assert( isset( $headers['mcp-session-id'] ) && $version === $data['result']['protocolVersion'], 'MCP session negotiation failed' );
		$sessions[ $user ] = $headers['mcp-session-id'];
	}
	return $data;
}

function mcp_adapter_tool( string $tool, array $arguments = array() ): array {
	$data = mcp_rpc( 'tools/call', array( 'name' => 'mcp-adapter-' . $tool, 'arguments' => (object) $arguments ) );
	if ( isset( $data['error'] ) || ! empty( $data['result']['isError'] ) ) {
		return array( 'success' => false, 'error' => $data['error']['message'] ?? $data['result']['content'][0]['text'] );
	}
	return $data['result']['structuredContent'];
}

function mcp_adapter_execute( string $slug, array $input ): array {
	return mcp_adapter_tool( 'execute-ability', array( 'ability_name' => 'wp-mem/' . $slug, 'parameters' => (object) $input ) );
}
