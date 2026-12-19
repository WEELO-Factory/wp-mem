<?php
/**
 * A standalone WordPress application. Print only the workspace dependency
 * trees so themes and public navigation never become part of the editor.
 */
defined( 'ABSPATH' ) || exit;
if ( ! wp_mem_is_workspace_request() ) {
	exit;
}
wp_enqueue_scripts();
$styles = array_filter(
	apply_filters(
		'wp_mem_workspace_styles',
		array( 'wp-mem-frame', 'wp-commands', 'wp-mem-dataviews', 'wp-mem-feature-18', 'wp-mem-feature-5-style', 'wp-mem-inline-mentions-front' )
	),
	static function ( $handle ) {
		return wp_style_is( $handle, 'enqueued' );
	}
);
$scripts = array_filter(
	apply_filters(
		'wp_mem_workspace_scripts',
		array( 'wp-mem-workspace', 'wp-mem-feature-5-view' )
	),
	static function ( $handle ) {
		return wp_script_is( $handle, 'enqueued' );
	}
);
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="same-origin">
	<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?> — wp-mem</title>
	<?php wp_site_icon(); ?>
	<?php wp_print_styles( $styles ); ?>
</head>
<body <?php body_class( 'wp-mem-workspace wp-core-ui' ); ?>>
	<?php wp_mem_entry_render_page(); ?>
	<?php wp_print_scripts( $scripts ); ?>
</body>
</html>
