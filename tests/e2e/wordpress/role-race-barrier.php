<?php
// Opt-in deterministic write-window hold for concurrent owner-role E2E tests (#553).
defined( 'ABSPATH' ) || exit;
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( $state ) {
	add_filter(
		'update_user_metadata',
		static function ( $check, $object_id, $meta_key ) use ( $state ) {
			global $wpdb;
			static $held = array();
			$file        = $state . '/role-race-barrier.json';
			if ( ! is_file( $file ) || ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_blog_prefix' ) ) {
				return $check;
			}
			if ( $meta_key !== $wpdb->get_blog_prefix() . 'capabilities' ) {
				return $check;
			}
			$config = json_decode( (string) file_get_contents( $file ), true );
			if ( ! is_array( $config ) ) {
				return $check;
			}
			$targets = array_map( 'intval', is_array( $config['targets'] ?? null ) ? $config['targets'] : array() );
			$uid     = (int) $object_id;
			if ( ! in_array( $uid, $targets, true ) || ! empty( $held[ $uid ] ) ) {
				return $check;
			}
			$held[ $uid ] = true;
			$hold_ms      = max( 0, min( 1500, (int) ( $config['holdMs'] ?? 250 ) ) );
			if ( $hold_ms > 0 ) {
				usleep( $hold_ms * 1000 );
			}
			return $check;
		},
		1,
		3
	);
}
