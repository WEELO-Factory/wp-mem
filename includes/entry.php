<?php
/**
 * Workspace entry point, dashboard landing route, and scoped asset loader (#78).
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_MODE_OPTION' ) ) {
	define( 'WP_MEM_MODE_OPTION', 'wp_mem_admin_mode' );
}

if ( ! defined( 'WP_MEM_SCREEN_ID' ) ) {
	define( 'WP_MEM_SCREEN_ID', 'toplevel_page_wp-mem' );
}

/**
 * Decide whether a WordPress admin request should land in the wp-mem workspace
 * or remain on the native WordPress screen.
 *
 * Pure routing decision function exercised by unit tests and by the
 * `load-index.php` dashboard hook.
 *
 * @param array $context {
 *     Request context.
 *
 *     @type string $screen        WordPress screen ID (e.g. 'dashboard', 'plugins').
 *     @type string $method        HTTP request method (e.g. 'GET', 'POST').
 *     @type bool   $canRead       Whether the current user has the 'read' capability.
 *     @type string $mode          Effective dashboard mode ('workspace' or 'native'). Defaults to 'workspace'.
 *     @type bool   $bypass        Whether an explicit native recovery query flag is present.
 *     @type bool   $network       Whether this is a network admin request.
 *     @type bool   $userAdmin     Whether this is a multisite user admin request.
 *     @type bool   $ajax          Whether this is an admin-ajax request.
 *     @type bool   $rest          Whether this is a REST API request.
 *     @type bool   $cron          Whether this is a cron request.
 *     @type bool   $doingAutosave Whether this is an autosave request.
 *     @type bool   $embed         Whether this is an embedded editor request.
 * }
 * @return string 'workspace' or 'native'.
 */
function wp_mem_home_route( array $context ) {
	$screen = isset( $context['screen'] ) && is_string( $context['screen'] ) ? $context['screen'] : '';
	if ( 'dashboard' !== $screen ) {
		return 'native';
	}

	$method = isset( $context['method'] ) && is_string( $context['method'] ) ? strtoupper( $context['method'] ) : '';
	if ( 'GET' !== $method ) {
		return 'native';
	}

	if ( empty( $context['canRead'] ) ) {
		return 'native';
	}

	if (
		! empty( $context['bypass'] ) ||
		! empty( $context['network'] ) ||
		! empty( $context['userAdmin'] ) ||
		! empty( $context['ajax'] ) ||
		! empty( $context['rest'] ) ||
		! empty( $context['cron'] ) ||
		! empty( $context['doingAutosave'] ) ||
		! empty( $context['embed'] )
	) {
		return 'native';
	}

	$mode = isset( $context['mode'] ) && is_string( $context['mode'] ) && '' !== $context['mode']
		? $context['mode']
		: 'workspace';

	if ( 'workspace' !== $mode ) {
		return 'native';
	}

	return 'workspace';
}

/**
 * Return the ordered list of workspace module areas defined by the contract.
 *
 * @return string[]
 */
function wp_mem_entry_module_order() {
	return array(
		'frame',
		'tree',
		'document',
		'commands',
		'responsive',
		'databases',
		'sharing',
		'transfer',
	);
}

/**
 * Return the plugin root filesystem directory with a trailing slash.
 *
 * @return string
 */
function wp_mem_entry_plugin_dir() {
	if ( defined( 'WP_MEM_DIR' ) && '' !== WP_MEM_DIR ) {
		return rtrim( WP_MEM_DIR, '/\\' ) . '/';
	}
	return rtrim( dirname( __DIR__ ), '/\\' ) . '/';
}

/**
 * Return the plugin root URL with a trailing slash.
 *
 * @return string
 */
function wp_mem_entry_plugin_url() {
	if ( defined( 'WP_MEM_URL' ) && '' !== WP_MEM_URL ) {
		return rtrim( WP_MEM_URL, '/' ) . '/';
	}
	if ( function_exists( 'plugin_dir_url' ) ) {
		return rtrim( plugin_dir_url( dirname( __DIR__ ) . '/wp-mem.php' ), '/' ) . '/';
	}
	return '';
}

/**
 * Return the workspace screen URL.
 *
 * @return string
 */
function wp_mem_entry_workspace_url() {
	return function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=wp-mem' ) : 'admin.php?page=wp-mem';
}

/**
 * Return the explicit one-time native dashboard bypass URL.
 *
 * @return string
 */
function wp_mem_entry_native_url() {
	$base = function_exists( 'admin_url' ) ? admin_url( 'index.php' ) : 'index.php';
	if ( function_exists( 'add_query_arg' ) ) {
		return add_query_arg( 'wp_mem_native', '1', $base );
	}
	return $base . '?wp_mem_native=1';
}

/**
 * Check whether the current request explicitly bypasses the workspace redirect.
 *
 * @return bool
 */
function wp_mem_entry_is_native_bypass() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only recovery bypass flag, does not change state.
	if ( ! isset( $_GET['wp_mem_native'] ) ) {
		return false;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only recovery bypass flag, does not change state.
	$raw = is_scalar( $_GET['wp_mem_native'] ) ? (string) $_GET['wp_mem_native'] : '';
	if ( function_exists( 'wp_unslash' ) ) {
		$raw = (string) wp_unslash( $raw );
	}
	$value = strtolower( trim( $raw ) );
	return ! in_array( $value, array( '', '0', 'false', 'no' ), true );
}

/**
 * Check whether the current request is an explicitly embedded native editor view.
 *
 * @return bool
 */
function wp_mem_entry_is_embed_request() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presentation-only embed scope flag.
	if ( ! isset( $_GET['wp_mem_embed'] ) ) {
		return false;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presentation-only embed scope flag.
	$raw = is_scalar( $_GET['wp_mem_embed'] ) ? (string) $_GET['wp_mem_embed'] : '';
	if ( function_exists( 'wp_unslash' ) ) {
		$raw = (string) wp_unslash( $raw );
	}
	return '1' === trim( $raw );
}

/**
 * Read the current site's stored workspace mode for a user.
 *
 * Works even when includes/switch.php (#79) is not installed.
 *
 * @param int $user_id WordPress user ID.
 * @return string 'workspace' or 'native'.
 */
function wp_mem_entry_get_user_mode( $user_id = 0 ) {
	if ( function_exists( 'wp_mem_switch_get_mode' ) ) {
		return wp_mem_switch_get_mode( $user_id );
	}

	if ( ! $user_id && function_exists( 'get_current_user_id' ) ) {
		$user_id = (int) get_current_user_id();
	}

	if ( $user_id > 0 && function_exists( 'get_user_option' ) ) {
		$stored = get_user_option( WP_MEM_MODE_OPTION, $user_id );
		if ( 'native' === $stored || 'workspace' === $stored ) {
			return $stored;
		}
	}

	return function_exists( 'wp_mem_default_admin_mode' ) ? wp_mem_default_admin_mode() : 'workspace';
}

/**
 * Determine which workspace JS modules are installed, preserving contract order.
 *
 * @return string[]
 */
function wp_mem_entry_installed_modules() {
	$dir       = wp_mem_entry_plugin_dir();
	$installed = array();

	foreach ( wp_mem_entry_module_order() as $area ) {
		if ( is_file( $dir . 'src/admin/' . $area . '.mjs' ) ) {
			$installed[] = $area;
		}
	}

	return $installed;
}

/**
 * Build the window.wpMemConfig payload exposed to assets/admin/boot.mjs.
 *
 * @return array
 */
function wp_mem_entry_build_config() {
	$site_name = '';
	if ( function_exists( 'get_bloginfo' ) ) {
		$site_name = (string) get_bloginfo( 'name', 'display' );
		if ( function_exists( 'wp_specialchars_decode' ) ) {
			$site_name = wp_specialchars_decode( $site_name, ENT_QUOTES );
		}
	}

	$user_id   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$user_name = '';
	if ( function_exists( 'wp_get_current_user' ) ) {
		$user = wp_get_current_user();
		if ( $user && ! empty( $user->display_name ) ) {
			$user_name = (string) $user->display_name;
		} elseif ( $user && ! empty( $user->user_login ) ) {
			$user_name = (string) $user->user_login;
		}
	}

	$create_cap = 'edit_pages';
	if ( function_exists( 'get_post_type_object' ) ) {
		$page_type = get_post_type_object( 'page' );
		if ( $page_type && isset( $page_type->cap->create_posts ) && is_string( $page_type->cap->create_posts ) ) {
			$create_cap = $page_type->cap->create_posts;
		}
	}
	$can_create = function_exists( 'current_user_can' ) && current_user_can( $create_cap );

	$rest_root = function_exists( 'rest_url' ) ? (string) rest_url() : '';
	if ( function_exists( 'esc_url_raw' ) ) {
		$rest_root = esc_url_raw( $rest_root );
	}
	if ( '' !== $rest_root ) {
		$rest_root = rtrim( $rest_root, '/' ) . '/';
	}

	$admin_url = function_exists( 'admin_url' ) ? (string) admin_url() : '';
	if ( function_exists( 'esc_url_raw' ) ) {
		$admin_url = esc_url_raw( $admin_url );
	}
	if ( '' !== $admin_url ) {
		$admin_url = rtrim( $admin_url, '/' ) . '/';
	}

	$plugin_url = wp_mem_entry_plugin_url();
	if ( '' !== $plugin_url && function_exists( 'esc_url_raw' ) ) {
		$plugin_url = rtrim( esc_url_raw( $plugin_url ), '/' ) . '/';
	}

	$workspace_url = wp_mem_entry_workspace_url();
	$native_url    = wp_mem_entry_native_url();
	if ( function_exists( 'esc_url_raw' ) ) {
		$workspace_url = esc_url_raw( $workspace_url );
		$native_url    = esc_url_raw( $native_url );
	}

	$nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '';

	return array(
		'siteName'     => $site_name,
		'userName'     => $user_name,
		'userId'       => $user_id,
		'siteId'       => get_current_blog_id(),
		'canCreate'    => (bool) $can_create,
		'restRoot'     => $rest_root,
		'nonce'        => $nonce,
		'adminUrl'     => $admin_url,
		'pluginUrl'    => $plugin_url,
		'workspaceUrl' => $workspace_url,
		'nativeUrl'    => $native_url,
		'modules'      => wp_mem_entry_installed_modules(),
	);
}

/**
 * Register the top-level wp-mem workspace admin screen for readers.
 *
 * Hooked to `admin_menu` (single-site admin only).
 *
 * @return void
 */
function wp_mem_entry_register_menu() {
	if ( ! function_exists( 'add_menu_page' ) ) {
		return;
	}

	add_menu_page(
		__( 'wp-mem Workspace', 'wp-mem' ),
		__( 'wp-mem', 'wp-mem' ),
		'read',
		'wp-mem',
		'wp_mem_entry_render_page',
		'dashicons-edit-page',
		2
	);
}

/**
 * Redirect ordinary single-site dashboard visits to the wp-mem workspace.
 *
 * Hooked exclusively to `load-index.php` so direct WordPress screens,
 * non-GET traffic, recovery bypass links, and network/user dashboards
 * remain untouched.
 *
 * @return void
 */
function wp_mem_entry_maybe_redirect_dashboard() {
	if ( ! function_exists( 'current_user_can' ) || ! function_exists( 'wp_safe_redirect' ) ) {
		return;
	}

	// Preserve plugin pages mounted under index.php?page=...
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing guard.
	if ( isset( $_GET['page'] ) && '' !== (string) $_GET['page'] ) {
		return;
	}

	$screen_id = 'dashboard';
	if ( function_exists( 'get_current_screen' ) ) {
		$screen = get_current_screen();
		if ( $screen && ! empty( $screen->id ) ) {
			$screen_id = (string) $screen->id;
		}
	}

	$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

	$route = wp_mem_home_route(
		array(
			'screen'        => $screen_id,
			'method'        => $method,
			'canRead'       => current_user_can( 'read' ),
			'mode'          => wp_mem_entry_get_user_mode( $user_id ),
			'bypass'        => wp_mem_entry_is_native_bypass(),
			'network'       => function_exists( 'is_network_admin' ) && is_network_admin(),
			'userAdmin'     => function_exists( 'is_user_admin' ) && is_user_admin(),
			'ajax'          => ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ),
			'rest'          => defined( 'REST_REQUEST' ) && REST_REQUEST,
			'cron'          => ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'DOING_CRON' ) && DOING_CRON ),
			'doingAutosave' => defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE,
			'embed'         => wp_mem_entry_is_embed_request(),
		)
	);

	if ( 'workspace' !== $route ) {
		return;
	}

	wp_safe_redirect( wp_mem_entry_workspace_url() );
	exit;
}

/**
 * Render the standalone server-side native dashboard escape link when #79 is not active.
 *
 * @return void
 */
function wp_mem_entry_render_fallback_switch() {
	echo '<a class="button wp-mem-native-link" href="' . esc_url( wp_mem_entry_native_url() ) . '">'
		. esc_html__( 'WordPress admin', 'wp-mem' )
		. '</a>';
}

/**
 * Render the wp-mem workspace screen markup.
 *
 * Keeps native chrome intact until client frame mount sets body.wp-mem-ready,
 * and always provides a server-rendered escape to native WordPress admin.
 *
 * @return void
 */
function wp_mem_entry_render_page() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'read' ) ) {
		if ( function_exists( 'wp_die' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to access this workspace.', 'wp-mem' ),
				esc_html__( 'Forbidden', 'wp-mem' ),
				array( 'response' => 403 )
			);
		}
		return;
	}

	echo '<div id="wp-mem-root"></div>';
	echo '<div id="wp-mem-switch">';
	if ( function_exists( 'has_action' ) && has_action( 'wp_mem_entry_switch_controls', 'wp_mem_switch_render_to_native_form' ) ) {
		do_action( 'wp_mem_entry_switch_controls' );
	} else {
		wp_mem_entry_render_fallback_switch();
	}
	echo '</div>';
}

/**
 * Enqueue workspace assets exclusively on toplevel_page_wp-mem, and minimal
 * embed chrome styles on explicitly embedded native editor screens.
 *
 * @param string $hook_suffix Current admin page hook suffix.
 * @return void
 */
function wp_mem_entry_enqueue_assets( $hook_suffix ) {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'read' ) ) {
		return;
	}

	$version = defined( 'WP_MEM_VERSION' ) ? WP_MEM_VERSION : '0.0.2';

	// Explicitly embedded native editor surface (post.php / post-new.php with wp_mem_embed=1).
	if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) && wp_mem_entry_is_embed_request() ) {
		$embed_css = '
			html:has(body.wp-mem-embed) { padding-top: 0 !important; }
			body.wp-mem-embed #adminmenumain,
			body.wp-mem-embed #adminmenuback,
			body.wp-mem-embed #adminmenuwrap,
			body.wp-mem-embed #wpadminbar,
			body.wp-mem-embed #wpfooter { display: none !important; }
			body.wp-mem-embed #wpcontent,
			body.wp-mem-embed #wpbody-content { margin-left: 0 !important; padding-left: 0 !important; padding-bottom: 0 !important; }
		';
		wp_register_style( 'wp-mem-embed', false, array(), $version );
		wp_enqueue_style( 'wp-mem-embed' );
		wp_add_inline_style( 'wp-mem-embed', $embed_css );
		return;
	}

	if ( WP_MEM_SCREEN_ID !== $hook_suffix ) {
		return;
	}

	// Hide native WordPress chrome ONLY after frame mount adds body.wp-mem-ready.
	$entry_css = '
		html:has(body.toplevel_page_wp-mem.wp-mem-ready) { padding-top: 0 !important; }
		body.toplevel_page_wp-mem.wp-mem-ready #adminmenumain,
		body.toplevel_page_wp-mem.wp-mem-ready #adminmenuback,
		body.toplevel_page_wp-mem.wp-mem-ready #adminmenuwrap,
		body.toplevel_page_wp-mem.wp-mem-ready #wpadminbar,
		body.toplevel_page_wp-mem.wp-mem-ready #wpfooter,
		body.toplevel_page_wp-mem.wp-mem-ready #screen-meta,
		body.toplevel_page_wp-mem.wp-mem-ready #screen-meta-links,
		body.toplevel_page_wp-mem.wp-mem-ready .update-nag,
		body.toplevel_page_wp-mem.wp-mem-ready .notice { display: none !important; }
		body.toplevel_page_wp-mem.wp-mem-ready #wpcontent,
		body.toplevel_page_wp-mem.wp-mem-ready #wpbody,
		body.toplevel_page_wp-mem.wp-mem-ready #wpbody-content { margin-left: 0 !important; padding: 0 !important; }
		body.toplevel_page_wp-mem:not(.wp-mem-ready) #wp-mem-switch { margin: 16px 0; }
	';
	wp_register_style( 'wp-mem-entry', false, array(), $version );
	wp_enqueue_style( 'wp-mem-entry' );
	wp_add_inline_style( 'wp-mem-entry', $entry_css );

	$dir = wp_mem_entry_plugin_dir();
	$url = wp_mem_entry_plugin_url();

	// Load all available area stylesheets in contract order.
	foreach ( wp_mem_entry_module_order() as $area ) {
		$css_path = $dir . 'assets/admin/' . $area . '.css';
		if ( is_file( $css_path ) ) {
			$mtime = filemtime( $css_path );
			wp_enqueue_style(
				'wp-mem-admin-' . $area,
				$url . 'assets/admin/' . $area . '.css',
				array( 'wp-mem-entry' ),
				false !== $mtime ? (string) $mtime : $version
			);
		}
	}

	// Expose window.wpMemConfig before loading assets/admin/boot.mjs as type="module".
	$config_json = function_exists( 'wp_json_encode' )
		? wp_json_encode( wp_mem_entry_build_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT )
		: json_encode( wp_mem_entry_build_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

	$inline_config = 'window.wpMemConfig = ' . ( is_string( $config_json ) ? $config_json : '{}' ) . ';';

	$boot_path = $dir . 'assets/admin/boot.mjs';
	if ( is_file( $boot_path ) ) {
		$dependencies = array( 'wp-api-fetch' );
		// 7.2 supplies the matching React, components and preferences stores.
		// Keep the existing DOM renderer available on older WordPress installs.
		if ( version_compare( get_bloginfo( 'version' ), '7.2', '>=' ) && is_file( WP_MEM_DIR . 'assets/admin/dataviews.js' ) ) {
			$asset_version = (string) filemtime( WP_MEM_DIR . 'assets/admin/dataviews.js' );
			wp_enqueue_style( 'wp-mem-dataviews', $url . 'assets/admin/dataviews.css', array( 'wp-components', 'wp-theme' ), $asset_version );
			wp_style_add_data( 'wp-mem-dataviews', 'rtl', 'replace' );
			wp_enqueue_script(
				'wp-mem-dataviews',
				$url . 'assets/admin/dataviews.js',
				array( 'react', 'react-dom', 'react-jsx-runtime', 'wp-a11y', 'wp-components', 'wp-compose', 'wp-data', 'wp-date',
					'wp-deprecated', 'wp-element', 'wp-i18n', 'wp-keycodes', 'wp-preferences', 'wp-warning' ),
				$asset_version,
				true
			);
			$dependencies[] = 'wp-mem-dataviews';
		}
		$mtime = filemtime( $boot_path );
		wp_enqueue_script(
			'wp-mem-boot',
			$url . 'assets/admin/boot.mjs',
			$dependencies,
			false !== $mtime ? (string) $mtime : $version,
			true
		);
		wp_add_inline_script( 'wp-mem-boot', $inline_config, 'before' );
	} else {
		wp_register_script( 'wp-mem-config', false, array(), $version, true );
		wp_enqueue_script( 'wp-mem-config' );
		wp_add_inline_script( 'wp-mem-config', $inline_config, 'before' );
	}
}

/** Set the module type only on the external entry script. Keep the inline config synchronous. */
function wp_mem_entry_script_attributes( $attributes ) {
	if ( 'wp-mem-boot-js' === ( $attributes['id'] ?? '' ) ) {
		$attributes['type'] = 'module';
	}
	return $attributes;
}

/**
 * Add body class for explicitly embedded native editor views only.
 *
 * Does NOT add wp-mem-ready; frame JS sets wp-mem-ready only after mounting.
 *
 * @param string $classes Space-separated admin body classes.
 * @return string
 */
function wp_mem_entry_admin_body_class( $classes ) {
	if ( ! wp_mem_entry_is_embed_request() ) {
		return $classes;
	}

	if ( ! function_exists( 'get_current_screen' ) ) {
		return $classes;
	}

	$screen = get_current_screen();
	if ( $screen && in_array( $screen->base, array( 'post', 'post-new' ), true ) ) {
		return trim( $classes . ' wp-mem-embed' );
	}

	return $classes;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_menu', 'wp_mem_entry_register_menu' );
	add_action( 'load-index.php', 'wp_mem_entry_maybe_redirect_dashboard' );
	add_action( 'admin_enqueue_scripts', 'wp_mem_entry_enqueue_assets' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_script_attributes', 'wp_mem_entry_script_attributes' );
	add_filter( 'admin_body_class', 'wp_mem_entry_admin_body_class' );
}
