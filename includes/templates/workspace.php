<?php
/**
 * A standalone WordPress application for the workspace editor.
 */
defined( 'ABSPATH' ) || exit;
if ( ! wp_mem_is_workspace_request() ) {
	exit;
}
wp_enqueue_scripts();
$can_set_appearance = function_exists( 'wp_mem_account_check_current_user' ) && true === wp_mem_account_check_current_user();
$high_contrast      = function_exists( 'wp_mem_feature_18_is_high_contrast_enabled' ) && wp_mem_feature_18_is_high_contrast_enabled();
$styles             = array_filter(
	apply_filters(
		'wp_mem_workspace_styles',
		array( 'wp-mem-frame', 'wp-commands', 'wp-mem-dataviews', 'wp-mem-feature-18', 'wp-mem-feature-5-style', 'wp-mem-inline-mentions-front', 'wp-mem-appearance' )
	),
	static function ( mixed $handle ): mixed {
		return wp_style_is( $handle, 'enqueued' );
	}
);
$scripts = array_filter(
	apply_filters(
		'wp_mem_workspace_scripts',
		array( 'wp-mem-workspace', 'wp-mem-feature-5-view' )
	),
	static function ( mixed $handle ): mixed {
		return wp_script_is( $handle, 'enqueued' );
	}
);
?>
<!doctype html>
<html <?php language_attributes(); ?><?php if ( $can_set_appearance ) : ?> data-wp-mem-appearance="<?php echo esc_attr( wp_mem_account_get_appearance( get_current_user_id() ) ); ?>"<?php endif; ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="same-origin">
	<?php
	if ( function_exists( 'wp_mem_pwa_render_head_tags' ) ) {
		wp_mem_pwa_render_head_tags();
	}
	?>
	<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?> — wp-mem</title>
	<?php if ( $can_set_appearance && ! $high_contrast ) : ?>
	<script>
	// Resolve the saved preference before first paint, even if the sidebar starts closed.
	(() => {
		const root = document.documentElement;
		const dark = matchMedia('(prefers-color-scheme: dark)');
		const contrast = matchMedia('(prefers-contrast: more), (forced-colors: active)');
		const theme = document.querySelector('meta[name="theme-color"]');
		function apply() {
			const mode = root.dataset.wpMemAppearance;
			const useDark = mode === 'dark' || (mode === 'system' && dark.matches);
			const scheme = useDark && !contrast.matches ? 'dark' : 'light';
			root.dataset.wpMemScheme = scheme;
			if (theme) {
				theme.setAttribute('content', scheme === 'dark' ? '#141517' : '#ffffff');
			}
		}
		apply();
		dark.addEventListener('change', apply);
		contrast.addEventListener('change', apply);
		new MutationObserver(apply).observe(root, { attributeFilter: ['data-wp-mem-appearance'] });
	})();
	</script>
	<?php endif; ?>
	<?php wp_site_icon(); ?>
	<?php wp_print_styles( $styles ); ?>
</head>
<body <?php body_class( 'wp-mem-workspace wp-core-ui' ); ?>>
	<?php wp_mem_entry_render_page(); ?>
	<?php wp_print_scripts( $scripts ); ?>
</body>
</html>
