<?php
/** Run one integration suite inside a disposable, activated WordPress install. */
require_once dirname( __DIR__, 2 ) . '/scripts/php-cli-argv.php';
$cli_argv = wp_mem_cli_argv();
if ( 'cli' !== PHP_SAPI || getcwd() !== realpath( getenv( 'WP_MEM_E2E_ROOT' ) ) || ! preg_match( '/^(?:[a-z-]+|launch-[0-9]+)$/D', $cli_argv[1] ?? '' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST']       = '127.0.0.1';
$_SERVER['SERVER_PORT']     = 80;
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require getcwd() . '/wordpress/wp-load.php';
wp_set_current_user( 1 );
if ( getenv( 'WP_MEM_TEST_MCP' ) ) {
	require __DIR__ . '/adapter.php';
}

$report = array( 'catalog' => array(), 'features' => array(), 'calls' => array(), 'assertions' => 0 );
foreach ( wp_get_abilities() as $name => $registered ) {
	if ( str_starts_with( $name, 'wp-mem/' ) ) {
		$report['catalog'][ substr( $name, 7 ) ] = $registered->get_meta_item( 'wp_mem_features' );
	}
}

function mcp_assert( $condition, string $message ): void {
	global $report;
	++$report['assertions'];
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function mcp_feature_ids(): array {
	static $ids;
	if ( ! isset( $ids ) ) {
		$launch = json_decode( file_get_contents( dirname( __DIR__ ) . '/launch.json' ), true, 512, JSON_THROW_ON_ERROR );
		$ids    = array_merge( range( 4, 76 ), array_keys( $launch ) );
	}
	return $ids;
}

function mcp_feature( int $id ): void {
	global $report;
	mcp_assert( in_array( $id, mcp_feature_ids(), true ), "Unknown roadmap feature #$id" );
	$report['features'][] = $id;
}

/** Model the requests to the site, including REST query string coercion. */
function mcp_response( string $slug, array $input, ?string $method = null ) {
	$name = 'wp-mem/' . $slug;
	mcp_assert( wp_has_ability( $name ), "Missing $name" );
	$annotations = wp_get_ability( $name )->get_meta_item( 'annotations' );
	$method ??= $annotations['readonly'] ? 'GET' : ( $annotations['destructive'] && $annotations['idempotent'] ? 'DELETE' : 'POST' );
	$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
	if ( 'POST' === $method ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'input' => (object) $input ) ) );
	} else {
		parse_str( http_build_query( array( 'input' => $input ) ), $params );
		$request->set_query_params( $params );
	}
	return rest_do_request( $request );
}

function mcp_call( string $slug, array $input = array() ): array {
	global $report;
	if ( function_exists( 'mcp_adapter_execute' ) ) {
		$result = mcp_adapter_execute( $slug, $input );
		mcp_assert( ! empty( $result['success'] ), "$slug failed through MCP " . ( $result['error'] ?? '' ) );
		$report['calls'][] = $slug;
		return $result['data'];
	}
	$response = mcp_response( $slug, $input );
	$status   = $response->get_status();
	$data     = json_decode( wp_json_encode( $response->get_data() ), true, 512, JSON_THROW_ON_ERROR );
	mcp_assert( $status >= 200 && $status < 300, "$slug returned $status " . ( $data['code'] ?? '' ) . ' ' . ( $data['message'] ?? '' ) );
	$report['calls'][] = $slug;
	return $data;
}

function mcp_denied( string $slug, array $input = array(), int $expected_status = 0 ): array {
	$response = mcp_response( $slug, $input );
	$status   = $response->get_status();
	$data     = $response->get_data();
	mcp_assert( $status >= 400 && $status < 500 && ( ! $expected_status || $expected_status === $status ),
		"$slug expected " . ( $expected_status ?: 'a client error' ) . ", got $status " . ( $data['message'] ?? '' ) );
	if ( function_exists( 'mcp_adapter_execute' ) && get_current_user_id() ) {
		$result = mcp_adapter_execute( $slug, $input );
		mcp_assert( empty( $result['success'] ) && isset( $result['error'] ), "$slug must also be denied through MCP" );
	}
	return $data;
}

function mcp_run_suite( $file ): void {
	require $file;
}

mcp_run_suite( __DIR__ . '/' . $cli_argv[1] . '.php' );
$report['calls'] = array_values( array_unique( $report['calls'] ) );
file_put_contents( getenv( 'WP_MEM_E2E_STATE' ) . '/report.json', wp_json_encode( $report ) );
