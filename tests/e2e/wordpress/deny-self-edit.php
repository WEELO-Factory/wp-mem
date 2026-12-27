<?php
// Opt in on a disposable site to exercise a reader who cannot edit their profile.
defined( 'ABSPATH' ) || exit;
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( $state && is_file( $state . '/deny-self-edit' ) ) {
	add_filter(
		'map_meta_cap',
		static function ( $caps, $cap, $user_id, $args ) {
			return 'edit_user' === $cap && $user_id === ( $args[0] ?? null ) ? array( 'do_not_allow' ) : $caps;
		},
		10,
		4
	);
}
