<?php
// Opt-in controlled clock for verification expiry E2E tests (#499).
defined( 'ABSPATH' ) || exit;
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( $state ) {
	add_filter(
		'wp_mem_wiki_expiry_now',
		static function ( $now ) use ( $state ) {
			$file = $state . '/wiki-clock';
			if ( is_file( $file ) ) {
				$raw = trim( (string) file_get_contents( $file ) );
				if ( '' !== $raw && preg_match( '/^-?\d+$/', $raw ) ) {
					return (int) $raw;
				}
			}
			return $now;
		}
	);
}
