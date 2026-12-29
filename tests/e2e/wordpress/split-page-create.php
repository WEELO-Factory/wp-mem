<?php
// Opt-in test fixture only: split page creation from edit_pages for a single disposable test.
defined( 'ABSPATH' ) || exit;
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( ! $state || ! is_file( $state . '/split-page-create' ) ) {
	return;
}
add_action(
	'init',
	static function (): void {
		$page = get_post_type_object( 'page' );
		if ( $page && isset( $page->cap ) ) {
			$page->cap->create_posts = 'wp_mem_test_create_pages';
		}
	}
);
