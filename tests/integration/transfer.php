<?php
require __DIR__ . '/hooks.php';
require ABSPATH . 'wp-includes/class-wp-post.php';
require ABSPATH . 'wp-includes/class-wp-error.php';
require ABSPATH . 'wp-includes/class-wp-http-response.php';
require ABSPATH . 'wp-includes/rest-api/class-wp-rest-response.php';
define( 'OBJECT', 'OBJECT' );
require ABSPATH . 'wp-includes/revision.php';
$GLOBALS['capabilities'] = array( 'read', 'edit_pages', 'edit_post', 'read_post' );
class WP_REST_Request {
	public function __construct( public array $params ) {}
	public function get_param( $key ) { return $this->params[ $key ] ?? null; }
}
function wp_insert_post( $data ) {
	$id = count( $GLOBALS['posts'] ?? array() ) + 1;
	$data['ID'] = $id;
	$GLOBALS['posts'][ $id ] = new WP_Post( (object) $data );
	return $id;
}
function wp_slash( $data ) { return $data; }
function update_post_meta( $id, $name, $value ): void { $GLOBALS['meta'][ $id ][ $name ] = $value; }
function get_post_meta( $id, $name ) { return $GLOBALS['meta'][ $id ][ $name ] ?? ''; }
function get_post( mixed $post ) { return is_object( $post ) ? $post : ( $GLOBALS['posts'][ $post ] ?? null ); }
function get_posts( $args ) { return array_values( $GLOBALS['posts'] ); }
function get_the_title( $post ) { return get_post( $post )->post_title; }
function is_wp_error( mixed $v ) { return $v instanceof WP_Error; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function sanitize_textarea_field( $s ) { return trim( $s ); }
function sanitize_title( $s ) { return strtolower( $s ); }
function rest_ensure_response( mixed $v ) {
	if ( $v instanceof WP_Error || $v instanceof WP_REST_Response ) {
		return $v;
	}
	return new WP_REST_Response( $v );
}
function wp_kses_post( $html ) { return $html; }
function mysql2date( $format, $date ) { return $date; }

$headers = array( 'Work item', 'Estimated hours', 'Ready?' );
$rows = array();
foreach ( range( 1, 41 ) as $id ) {
	$rows[] = array( 'Work item' => 'Card ' . $id, 'Estimated hours' => (string) $id, 'Ready?' => $id % 2 ? 'true' : 'false' );
}
$rows[] = array( 'Work item' => 'Rejected card', 'Estimated hours' => 'many', 'Ready?' => 'true' );
$types = array( 'Estimated hours' => 'number', 'Ready?' => 'boolean' );
$result = wp_mem_transfer_create_csv_database( 'Tracker', $headers, $rows, $types );
expect( 41 === $result['importedCount'] && 1 === $result['rejectedCount'], 'Mixed CSV upload' );
expect( isset( $result['errors'][0]['row'] ) && 43 === $result['errors'][0]['row'], 'Rejected CSV row uses a 1-based line number that includes the header' );
$db = get_post( $result['database']['id'] );
$view = wp_mem_databases_execute_view_query( $db );
expect( 25 === count( $view['records'] ), 'Initial page' );
expect( 1 === $view['records'][0]['fields']['csv_2'], 'Number survives import' );
expect( false === $view['records'][1]['fields']['csv_3'], 'False survives import' );
$query = wp_json_encode( array( 'viewId' => 'view_table', 'search' => 'Card' ) );
$download = wp_mem_transfer_rest_export_database( new WP_REST_Request( array( 'id' => $db->ID, 'query' => $query ) ) );
expect( $download instanceof WP_REST_Response, 'Database export returns a REST response' );
$download = $download->get_data();
expect( 41 === $download['rowCount'], 'Filtered export spans every page' );
expect( $headers === $download['columns'], 'Human-readable header labels' );
expect( str_contains( $download['content'], 'Card 2,2,false' ), 'CSV round trip' );
echo "Passed CSV import, record formatting and export checks.\n";

// Use WordPress's actual by-reference revision lookup for both endpoints of the diff.
$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'Latest' ) );
$revision = array( 'post_type' => 'revision', 'post_parent' => $page );
$first = wp_insert_post( $revision + array( 'post_content' => 'First' ) );
$second = wp_insert_post( $revision + array( 'post_content' => 'Second' ) );
foreach ( array( 'current' => 0, $second => $second ) as $to => $expected ) {
	$request = new WP_REST_Request( array( 'id' => $page, 'from' => (string) $first, 'to' => (string) $to ) );
	$diff = wp_mem_transfer_rest_compare_revisions( $request );
	expect( $diff instanceof WP_REST_Response, 'Revision comparison returns a REST response' );
	$diff = $diff->get_data();
	expect( $first === $diff['from']['id'] && $expected === $diff['to']['id'] && $diff['lines'], 'Compare saved and current revisions' );
}
echo "Passed revision comparison checks.\n";
