<?php
/**
 * Persistent two-way signed switch between the wp-mem workspace and native wp-admin (#79).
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

if ( ! defined( 'WP_MEM_SWITCH_ACTION' ) ) {
	define( 'WP_MEM_SWITCH_ACTION', 'wp_mem_switch_mode' );
}

if ( ! defined( 'WP_MEM_SWITCH_NONCE_ACTION' ) ) {
	define( 'WP_MEM_SWITCH_NONCE_ACTION', 'wp_mem_switch_mode' );
}

/**
 * Validate a signed mode-switch request and derive its safe local state change.
 *
 * Pure state-transition function exercised by unit tests and by the
 * `admin_post_wp_mem_switch_mode` handler. Any user-supplied external redirect
 * target is always ignored in favor of a locally derived destination.
 *
 * @param array $request {
 *     Mode-switch request parameters.
 *
 *     @type string $method     HTTP request method. Must be 'POST'.
 *     @type bool   $canRead    Whether the current user has the 'read' capability.
 *     @type bool   $nonceValid Whether the WordPress nonce check succeeded.
 *     @type int    $siteId     Current site/blog ID.
 *     @type int    $userId     Current user ID.
 *     @type string $target     Requested mode ('native' or 'workspace').
 *     @type string $redirect   Ignored; destinations are always derived locally.
 * }
 * @return array|null Validated transition payload, or null when rejected.
 */
function wp_mem_mode_change( array $request ) {
	$method = isset( $request['method'] ) && is_string( $request['method'] )
		? strtoupper( $request['method'] )
		: '';
	if ( 'POST' !== $method ) {
		return null;
	}

	if ( empty( $request['canRead'] ) ) {
		return null;
	}

	if ( empty( $request['nonceValid'] ) ) {
		return null;
	}

	$site_id = isset( $request['siteId'] ) ? (int) $request['siteId'] : 0;
	$user_id = isset( $request['userId'] ) ? (int) $request['userId'] : 0;
	if ( $site_id <= 0 || $user_id <= 0 ) {
		return null;
	}

	$target = isset( $request['target'] ) && is_string( $request['target'] ) ? $request['target'] : '';
	if ( 'native' !== $target && 'workspace' !== $target ) {
		return null;
	}

	return array(
		'siteId'      => $site_id,
		'userId'      => $user_id,
		'mode'        => $target,
		'destination' => 'native' === $target ? 'dashboard' : 'workspace',
	);
}

/**
 * Respect an explicit choice on this site, then fall back to the site's dashboard.
 *
 * @param int $user_id WordPress user ID. Defaults to current user.
 * @return string 'workspace' or 'native'.
 */
function wp_mem_switch_get_mode( $user_id = 0 ) {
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
 * Persist the mode preference for a user on the current site only.
 *
 * Uses `update_user_option( ..., false )` so preferences are scoped to the
 * current blog prefix and never leak across sites or users.
 *
 * @param int    $user_id WordPress user ID.
 * @param string $mode    'native' or 'workspace'.
 * @return bool
 */
function wp_mem_switch_set_mode( $user_id, $mode ) {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 || ( 'native' !== $mode && 'workspace' !== $mode ) ) {
		return false;
	}

	if ( ! function_exists( 'update_user_option' ) ) {
		return false;
	}

	return (bool) update_user_option( $user_id, WP_MEM_MODE_OPTION, $mode, false );
}

/**
 * Derive the safe local WordPress admin URL for a validated destination key.
 *
 * @param string $destination 'dashboard' or 'workspace'.
 * @return string
 */
function wp_mem_switch_destination_url( $destination ) {
	if ( 'dashboard' === $destination ) {
		return function_exists( 'admin_url' ) ? admin_url( 'index.php' ) : 'index.php';
	}

	return wp_mem_entry_workspace_url();
}

/**
 * Handle signed POST mode-switch requests via admin-post.php.
 *
 * Hooked exclusively to `admin_post_wp_mem_switch_mode` (authenticated users only).
 *
 * @return void
 */
function wp_mem_switch_handle_post() {
	if ( ! function_exists( 'current_user_can' ) || ! function_exists( 'wp_verify_nonce' ) ) {
		return;
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	$nonce  = '';
	if ( isset( $_POST['_wpnonce'] ) && is_scalar( $_POST['_wpnonce'] ) ) {
		$nonce = sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) );
	}

	$target = '';
	if ( isset( $_POST['target'] ) && is_scalar( $_POST['target'] ) ) {
		$target = sanitize_key( wp_unslash( (string) $_POST['target'] ) );
	}

	$redirect = '';
	if ( isset( $_POST['redirect'] ) && is_scalar( $_POST['redirect'] ) ) {
		$redirect = function_exists( 'esc_url_raw' )
			? esc_url_raw( wp_unslash( (string) $_POST['redirect'] ) )
			: sanitize_text_field( wp_unslash( (string) $_POST['redirect'] ) );
	}

	$can_read    = function_exists( 'is_user_logged_in' ) && is_user_logged_in() && current_user_can( 'read' );
	$nonce_valid = '' !== $nonce && false !== wp_verify_nonce( $nonce, WP_MEM_SWITCH_NONCE_ACTION );
	$site_id     = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	$user_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

	$change = wp_mem_mode_change(
		array(
			'method'     => $method,
			'canRead'    => $can_read,
			'nonceValid' => $nonce_valid,
			'siteId'     => $site_id,
			'userId'     => $user_id,
			'target'     => $target,
			'redirect'   => $redirect,
		)
	);

	if ( null === $change ) {
		if ( function_exists( 'wp_die' ) ) {
			wp_die(
				esc_html__( 'Unable to update workspace mode preference.', 'wp-mem' ),
				esc_html__( 'Forbidden', 'wp-mem' ),
				array( 'response' => 403 )
			);
		}
		return;
	}

	wp_mem_switch_set_mode( $change['userId'], $change['mode'] );

	$url = wp_mem_switch_destination_url( $change['destination'] );
	if ( function_exists( 'wp_safe_redirect' ) ) {
		wp_safe_redirect( $url );
		exit;
	}
}

/**
 * Render the signed POST form inside #wp-mem-switch to switch to native WordPress admin.
 *
 * Works without JavaScript and also includes a noscript one-time dashboard bypass link.
 *
 * @return void
 */
function wp_mem_switch_render_to_native_form() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'read' ) ) {
		return;
	}

	$action_url = function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php';

	echo '<form id="wp-mem-native-form" method="post" action="' . esc_url( $action_url ) . '" class="wp-mem-switch-form">';
	echo '<input type="hidden" name="action" value="' . esc_attr( WP_MEM_SWITCH_ACTION ) . '" />';
	echo '<input type="hidden" name="target" value="native" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( WP_MEM_SWITCH_NONCE_ACTION, '_wpnonce', false, true );
	}
	echo '<button type="submit" class="button button-secondary wp-mem-switch-button">'
		. esc_html__( 'WordPress admin', 'wp-mem' )
		. '</button>';
	echo '</form>';
	echo '<noscript><p class="wp-mem-bypass-fallback"><a href="' . esc_url( wp_mem_entry_native_url() ) . '">'
		. esc_html__( 'Open native dashboard once', 'wp-mem' )
		. '</a></p></noscript>';
}

/**
 * Determine whether the current screen is a native single-site wp-admin screen
 * where the return-to-workspace control should be shown.
 *
 * @return bool
 */
function wp_mem_switch_is_native_admin_surface() {
	if ( ! function_exists( 'is_admin' ) || ! is_admin() ) {
		return false;
	}

	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'read' ) ) {
		return false;
	}

	if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
		return false;
	}

	if ( function_exists( 'is_user_admin' ) && is_user_admin() ) {
		return false;
	}

	if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
		return false;
	}

	return ! wp_mem_document_is_embed_request();
}

/**
 * Build the HTML for a signed POST form returning the user to the wp-mem workspace.
 *
 * @param string $button_class CSS classes for the submit button.
 * @param string $label        Visible button label.
 * @return string
 */
function wp_mem_switch_build_to_workspace_form( $button_class, $label ) {
	$action_url = function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php';
	$nonce_html = function_exists( 'wp_nonce_field' )
		? wp_nonce_field( WP_MEM_SWITCH_NONCE_ACTION, '_wpnonce', false, false )
		: '';

	return '<form method="post" action="' . esc_url( $action_url ) . '" class="wp-mem-return-form">'
		. '<input type="hidden" name="action" value="' . esc_attr( WP_MEM_SWITCH_ACTION ) . '" />'
		. '<input type="hidden" name="target" value="workspace" />'
		. $nonce_html
		. '<button type="submit" class="' . esc_attr( $button_class ) . '" data-wm-switch="workspace">'
		. esc_html( $label )
		. '</button>'
		. '</form>';
}

/**
 * Add a no-JS return-to-workspace POST button to the WordPress admin bar in native wp-admin.
 *
 * @param WP_Admin_Bar $wp_admin_bar WordPress admin bar instance.
 * @return void
 */
function wp_mem_switch_add_admin_bar_node( $wp_admin_bar ) {
	if ( ! wp_mem_switch_is_native_admin_surface() ) {
		return;
	}

	if ( ! is_object( $wp_admin_bar ) || ! method_exists( $wp_admin_bar, 'add_node' ) ) {
		return;
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'wp-mem-return',
			'title' => wp_mem_switch_build_to_workspace_form(
				'wp-mem-adminbar-return-btn',
				__( 'Open wp-mem', 'wp-mem' )
			),
			'meta'  => array(
				'class' => 'wp-mem-adminbar-return',
			),
		)
	);
}

/**
 * Keep a default destination for logins without an explicit return URL.
 * Visiting the front page or wp-admin directly always wins.
 */
function wp_mem_switch_login_redirect( $destination, $requested, $user ) {
	if ( '' !== $requested || ( '' !== $destination && admin_url() !== $destination ) ) {
		return $destination;
	}
	// On the initial form WordPress fills redirect_to with admin_url(). Keep
	// an unspecified target empty so a real wp-admin link remains distinct.
	if ( ! ( $user instanceof WP_User ) ) {
		return '';
	}
	if ( ! user_can( $user, 'read' ) || 'workspace' !== wp_mem_switch_get_mode( $user->ID ) ) {
		return '' !== $destination ? $destination : admin_url();
	}
	return wp_mem_entry_workspace_url();
}

/**
 * Scope minimal styling for the native admin bar return form on native screens.
 *
 * @return void
 */
function wp_mem_switch_enqueue_native_styles() {
	if ( ! wp_mem_switch_is_native_admin_surface() ) {
		return;
	}

	$version = wp_mem_version();
	$css     = '
		#wp-admin-bar-wp-mem-return .wp-mem-return-form { display: inline; margin: 0; padding: 0; }
		#wp-admin-bar-wp-mem-return .wp-mem-adminbar-return-btn {
			background: transparent;
			border: 0;
			color: inherit;
			cursor: pointer;
			font: inherit;
			line-height: inherit;
			margin: 0;
			padding: 0;
		}
		#wp-admin-bar-wp-mem-return .wp-mem-adminbar-return-btn:hover,
		#wp-admin-bar-wp-mem-return .wp-mem-adminbar-return-btn:focus {
			color: var(--wp-admin-theme-color, currentColor);
			outline: 1px solid currentColor;
			outline-offset: 2px;
		}
	';

	wp_register_style( 'wp-mem-switch-native', false, array(), $version );
	wp_enqueue_style( 'wp-mem-switch-native' );
	wp_add_inline_style( 'wp-mem-switch-native', $css );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_post_' . WP_MEM_SWITCH_ACTION, 'wp_mem_switch_handle_post' );
	add_action( 'wp_mem_entry_switch_controls', 'wp_mem_switch_render_to_native_form' );
	add_action( 'admin_bar_menu', 'wp_mem_switch_add_admin_bar_node', 90 );
	add_filter( 'login_redirect', 'wp_mem_switch_login_redirect', 10, 3 );
	add_action( 'admin_enqueue_scripts', 'wp_mem_switch_enqueue_native_styles' );
}
