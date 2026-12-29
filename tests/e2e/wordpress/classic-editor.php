<?php
defined( 'ABSPATH' ) || exit;
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( $state && is_file( $state . '/classic-editor' ) ) {
	add_filter( 'use_block_editor_for_post_type', '__return_false' );
}
