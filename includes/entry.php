<?php
/**
 * Authenticated front-end workspace, legacy URL handoff and scoped asset loader.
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


function wp_mem_home_route( array $context ): mixed {
	if ( ! in_array( $context['method'] ?? 'GET', array( 'GET', 'HEAD' ), true ) ) {
		return 'native';
	}

	$home = ! empty( $context['home'] );
	if ( empty( $context['loggedIn'] ) ) {
		return $home && ( empty( $context['publicHome'] ) || ! empty( $context['invitation'] ) ) ? 'login' : 'native';
	}
	return ! empty( $context['canRead'] ) && ( $home || ! empty( $context['document'] ) ) ? 'workspace' : 'native';
}

/**
 * List the features in the workspace bundle for contextual help.
 *
 * @return string[]
 */
function wp_mem_entry_module_order(): array {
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


function wp_mem_entry_plugin_dir(): string {
	if ( defined( 'WP_MEM_DIR' ) && '' !== WP_MEM_DIR ) {
		return rtrim( WP_MEM_DIR, '/\\' ) . '/';
	}
	return rtrim( dirname( __DIR__ ), '/\\' ) . '/';
}


function wp_mem_entry_plugin_url(): string {
	if ( defined( 'WP_MEM_URL' ) && '' !== WP_MEM_URL ) {
		return rtrim( WP_MEM_URL, '/' ) . '/';
	}
	if ( function_exists( 'plugin_dir_url' ) ) {
		return rtrim( plugin_dir_url( dirname( __DIR__ ) . '/wp-mem.php' ), '/' ) . '/';
	}
	return '';
}


function wp_mem_entry_workspace_url(): string {
	return home_url( '/' );
}

function wp_mem_entry_native_url(): mixed {
	return admin_url( 'index.php' );
}


function wp_mem_entry_link_url(): mixed {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted query parameter extraction for login redirect.
	$query = $_GET;
	if ( function_exists( 'wp_mem_login_workspace_destination' ) ) {
		return wp_mem_login_workspace_destination( $query, wp_mem_entry_workspace_url() );
	}
	$args = array();
	foreach ( array( 'wp_mem_page', 'wp_mem_invite', 'wp_mem_share' ) as $key ) {
		if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) ) {
			$args[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( $query[ $key ] ) ) );
		}
	}
	return $args ? add_query_arg( $args, wp_mem_entry_workspace_url() ) : wp_mem_entry_workspace_url();
}


function wp_mem_entry_build_config(): array {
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

	$config = array(
		'siteName'        => $site_name,
		'userName'        => $user_name,
		'userLogin'       => (string) ( $user->user_login ?? '' ),
		'userId'          => $user_id,
		'siteId'          => get_current_blog_id(),
		'canCreate'       => current_user_can( get_post_type_object( 'page' )->cap->create_posts ),
		'canCreatePost'   => current_user_can( get_post_type_object( 'post' )->cap->create_posts ),
		'canEditPages'    => current_user_can( 'edit_pages' ),
		'canPublishPages' => current_user_can( 'publish_pages' ),
		'initialId'       => (int) ( $GLOBALS['wp_mem_initial_document'] ?? 0 ),
		'restRoot'        => $rest_root,
		'nonce'           => $nonce,
		'adminUrl'        => $admin_url,
		'pluginUrl'       => $plugin_url,
		'pluginVersion'   => wp_mem_version(),
		'workspaceUrl'    => $workspace_url,
		'nativeUrl'       => $native_url,
		'modules'         => wp_mem_entry_module_order(),
	);

	return function_exists( 'apply_filters' ) ? (array) apply_filters( 'wp_mem_entry_config', $config ) : $config;
}

/**
 * Preserve links from earlier releases, including incoming share links.
 * Browsers carry the original fragment across a redirect without a fragment.
 */
function wp_mem_entry_register_menu(): void {
	$hook = add_menu_page( 'wp-mem', 'wp-mem', 'read', 'wp-mem', '__return_empty_string', 'dashicons-edit-page', 2 );
	if ( $hook ) {
		add_action( 'load-' . $hook, 'wp_mem_entry_legacy_redirect' );
	}
}

function wp_mem_entry_legacy_redirect(): void {
	wp_safe_redirect( wp_mem_entry_link_url() );
	exit;
}


function wp_mem_entry_is_home(): bool {
	if ( is_front_page() || ( is_home() && ! is_paged() && empty( $GLOBALS['wp_query']->is_posts_page ) ) ) {
		return true;
	}

	// A static front page can resolve to a 404 once its visibility becomes private.
	if ( ! is_404() || 'page' !== get_option( 'show_on_front' ) ) {
		return false;
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed via wp_parse_url() for path comparison only; sanitizing would strip percent-encoded octets.
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query key check for home route detection.
	$query_keys = array_keys( $_GET );
	return untrailingslashit( $path ) === untrailingslashit( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) )
		&& ! array_intersect( $query_keys, array( 'p', 'name', 'page_id', 'pagename', 's', 'attachment_id' ) );
}

function wp_mem_is_workspace_request(): bool {
	return isset( $GLOBALS['wp_mem_initial_document'] ) && is_user_logged_in() && current_user_can( 'read' );
}

/**
 * Validate and allowlist parsed WordPress request query vars for singular
 * post/page 404 shared-document recovery.
 *
 * Rejects archives, searches, feeds, attachments, custom post types,
 * unmatched 404 errors, conflicting identity params, and unexpected vars.
 *
 * @param array $query_vars Parsed WordPress query variables (for example $wp->query_vars).
 * @return array<string, mixed>|null Sanitized singular WP_Query args, or null when ineligible.
 */
function wp_mem_entry_shared_query_args( array $query_vars ): ?array {
	$args = array();

	$disqualifiers = array(
		'error',
		'attachment',
		'attachment_id',
		'feed',
		'tb',
		'embed',
		'robots',
		'favicon',
		'sitemap',
		'sitemap-subtype',
		'sitemap-stylesheet',
		's',
		'preview',
	);

	$positive_ints = array(
		'p'        => null,
		'page_id'  => null,
		'year'     => null,
		'monthnum' => 12,
		'day'      => 31,
		'author'   => null,
	);
	$zero_ints     = array(
		'hour'   => 23,
		'minute' => 59,
		'second' => 59,
	);
	$post_scoping  = array( 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'category_name', 'tag', 'author', 'author_name' );
	$allowed_keys  = array_merge(
		array_keys( $positive_ints ),
		array_keys( $zero_ints ),
		array( 'name', 'pagename', 'category_name', 'tag', 'author_name', 'post_type', 'page', 'paged', 'cpage' )
	);

	foreach ( $query_vars as $key => $value ) {
		if ( ! is_string( $key ) ) {
			return null;
		}
		$is_empty = null === $value || '' === $value || array() === $value;
		if ( in_array( $key, $disqualifiers, true ) ) {
			if ( ! $is_empty ) {
				return null;
			}
			continue;
		}
		if ( ! in_array( $key, $allowed_keys, true ) ) {
			if ( ! $is_empty ) {
				return null;
			}
			continue;
		}
		if ( $is_empty ) {
			continue;
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$raw = trim( (string) $value );
		if ( '' === $raw ) {
			continue;
		}

		if ( 'paged' === $key ) {
			if ( ! ctype_digit( $raw ) || (int) $raw > 1 ) {
				return null;
			}
			continue;
		}

		if ( 'cpage' === $key ) {
			if ( ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
				return null;
			}
			continue;
		}

		if ( 'page' === $key ) {
			$page_num = trim( $raw, '/' );
			if ( '' === $page_num ) {
				continue;
			}
			if ( ! ctype_digit( $page_num ) || (int) $page_num <= 0 ) {
				return null;
			}
			if ( (int) $page_num > 1 ) {
				$args['page'] = (int) $page_num;
			}
			continue;
		}

		if ( 'post_type' === $key ) {
			if ( ! in_array( $raw, array( 'post', 'page' ), true ) ) {
				return null;
			}
			$args['post_type'] = $raw;
			continue;
		}

		if ( array_key_exists( $key, $positive_ints ) ) {
			if ( ! ctype_digit( $raw ) ) {
				return null;
			}
			$int_val = (int) $raw;
			$max_val = $positive_ints[ $key ];
			if ( $int_val <= 0 || ( null !== $max_val && $int_val > $max_val ) ) {
				return null;
			}
			$args[ $key ] = $int_val;
			continue;
		}

		if ( array_key_exists( $key, $zero_ints ) ) {
			if ( ! ctype_digit( $raw ) ) {
				return null;
			}
			$int_val = (int) $raw;
			if ( $int_val < 0 || $int_val > $zero_ints[ $key ] ) {
				return null;
			}
			$args[ $key ] = $int_val;
			continue;
		}

		if ( str_contains( $raw, "\0" ) ) {
			return null;
		}

		if ( 'name' === $key || 'author_name' === $key ) {
			if ( str_contains( $raw, '/' ) ) {
				return null;
			}
			$args[ $key ] = $raw;
			continue;
		}

		if ( 'pagename' === $key || 'category_name' === $key ) {
			$trimmed = trim( $raw, '/' );
			if ( '' === $trimmed || str_contains( $trimmed, '//' ) ) {
				return null;
			}
			$args[ $key ] = $trimmed;
			continue;
		}

		if ( 'tag' === $key ) {
			$args['tag'] = $raw;
		}
	}

	$has_page_identity = isset( $args['page_id'] ) || isset( $args['pagename'] );
	$has_post_identity = isset( $args['p'] ) || isset( $args['name'] );

	if ( ! $has_page_identity && ! $has_post_identity ) {
		return null;
	}
	if ( $has_page_identity && $has_post_identity ) {
		return null;
	}
	if ( isset( $args['post_type'] ) ) {
		if ( $has_page_identity && 'page' !== $args['post_type'] ) {
			return null;
		}
		if ( $has_post_identity && 'post' !== $args['post_type'] ) {
			return null;
		}
	}
	if ( $has_page_identity ) {
		foreach ( $post_scoping as $post_only_key ) {
			if ( isset( $args[ $post_only_key ] ) ) {
				return null;
			}
		}
	}

	return $args;
}

/**
 * Confirm that a candidate resolved via pagename (or attachment-to-post fallback)
 * maps unambiguously to a single document within the given status tier.
 *
 * @param WP_Post  $candidate Resolved candidate post.
 * @param string   $pagename  Requested normalized page path.
 * @param string[] $statuses  Post statuses in the current lookup tier.
 */
function wp_mem_entry_is_unambiguous_pagename_match( WP_Post $candidate, string $pagename, array $statuses ): bool {
	if ( ! function_exists( 'get_posts' ) ) {
		return true;
	}

	if ( 'post' === $candidate->post_type ) {
		$matches = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => $statuses,
				'name'                   => (string) $candidate->post_name,
				'posts_per_page'         => 2,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return 1 === count( $matches );
	}

	if ( 'page' !== $candidate->post_type ) {
		return false;
	}

	$same_leaf = get_posts(
		array(
			'post_type'              => 'page',
			'post_status'            => $statuses,
			'name'                   => (string) $candidate->post_name,
			'posts_per_page'         => 50,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		)
	);
	if ( count( $same_leaf ) <= 1 ) {
		return 1 === count( $same_leaf );
	}
	if ( count( $same_leaf ) >= 50 || ! function_exists( 'get_page_uri' ) ) {
		return false;
	}

	$target_path = rawurldecode( strtolower( trim( (string) $pagename, '/' ) ) );
	$exact_count = 0;
	foreach ( $same_leaf as $page_id ) {
		$uri = rawurldecode( strtolower( trim( (string) get_page_uri( (int) $page_id ), '/' ) ) );
		if ( $uri === $target_path ) {
			++$exact_count;
			if ( $exact_count > 1 ) {
				return false;
			}
		}
	}

	return 1 === $exact_count;
}

/**
 * Resolve a singular shared post or page candidate for 404 recovery using
 * WordPress's parsed rewrite query variables and core WP_Query matching.
 *
 * Live statuses ('publish', 'private') take precedence over protected statuses
 * ('draft', 'pending', 'future') without falling through when a live candidate
 * exists, and any ambiguous multi-match fails closed.
 *
 * @param array $parsed_query_vars Parsed WordPress request query variables.
 */
function wp_mem_entry_resolve_shared_pretty_document( array $parsed_query_vars ): ?WP_Post {
	$lookup_args = wp_mem_entry_shared_query_args( $parsed_query_vars );
	if ( null === $lookup_args || ! class_exists( 'WP_Query' ) ) {
		return null;
	}

	$requested_page_num = isset( $lookup_args['page'] ) ? (int) $lookup_args['page'] : 0;
	unset( $lookup_args['page'] );

	$tiers = array(
		array( 'publish', 'private' ),
		array( 'draft', 'pending', 'future' ),
	);

	foreach ( $tiers as $statuses ) {
		$lookup_query = new WP_Query(
			array_merge(
				$lookup_args,
				array(
					'post_status'            => $statuses,
					'posts_per_page'         => 2,
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			)
		);

		if ( ! empty( $lookup_query->is_posts_page ) ) {
			return null;
		}
		if ( ! $lookup_query->is_singular || empty( $lookup_query->posts ) ) {
			continue;
		}
		if ( count( $lookup_query->posts ) > 1 ) {
			return null;
		}

		$candidate = $lookup_query->posts[0];
		if ( ! ( $candidate instanceof WP_Post ) || ! in_array( $candidate->post_type, array( 'post', 'page' ), true ) ) {
			return null;
		}

		if ( isset( $lookup_args['pagename'] )
			&& ! wp_mem_entry_is_unambiguous_pagename_match( $candidate, (string) $lookup_args['pagename'], $statuses ) ) {
			return null;
		}

		if ( $requested_page_num > 1 ) {
			$max_pages = substr_count( (string) $candidate->post_content, '<!--nextpage-->' ) + 1;
			if ( $requested_page_num > $max_pages ) {
				return null;
			}
		}

		return $candidate;
	}

	return null;
}

function wp_mem_entry_frontend(): void {
	if ( is_admin() || is_feed() || is_embed() || is_trackback() || is_robots() || is_favicon()
		|| is_preview() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( function_exists( 'wp_mem_pwa_is_manifest_request' ) && wp_mem_pwa_is_manifest_request() ) ) {
		return;
	}

	$home        = wp_mem_entry_is_home();
	$post        = get_queried_object();
	$is_document = is_singular( array( 'post', 'page' ) ) && $post instanceof WP_Post && ! post_password_required( $post );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only frontend routing parameters; each key is validated or sanitized below.
	$query       = wp_unslash( $_GET );

	// Allow signed-in readers with a scoped grant to open a shared post or page directly by permalink or ID.
	if ( ! $home && ! $is_document && is_404() && is_user_logged_in() && current_user_can( 'read' )
		&& function_exists( 'wp_mem_document_get_page' ) && function_exists( 'wp_mem_permissions_can_read_document' ) ) {
		$parsed_query_vars = array();
		if ( isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof WP && is_array( $GLOBALS['wp']->query_vars ) && ! empty( $GLOBALS['wp']->query_vars ) ) {
			$parsed_query_vars = $GLOBALS['wp']->query_vars;
		} elseif ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query && is_array( $GLOBALS['wp_query']->query ) ) {
			$parsed_query_vars = $GLOBALS['wp_query']->query;
		}

		$shared_candidate = null;
		$has_get_page_id  = isset( $query['page_id'] ) && is_numeric( $query['page_id'] );
		$has_get_post_id  = isset( $query['p'] ) && is_numeric( $query['p'] );
		if ( ( $has_get_page_id xor $has_get_post_id )
			&& empty( $parsed_query_vars['name'] ) && empty( $parsed_query_vars['pagename'] )
			&& ( empty( $parsed_query_vars ) || null !== wp_mem_entry_shared_query_args( $parsed_query_vars ) ) ) {
			$shared_candidate = wp_mem_document_get_page( absint( $has_get_page_id ? $query['page_id'] : $query['p'] ) );
		} else {
			$shared_candidate = wp_mem_entry_resolve_shared_pretty_document( $parsed_query_vars );
		}

		if ( $shared_candidate instanceof WP_Post
			&& in_array( $shared_candidate->post_type, array( 'post', 'page' ), true )
			&& wp_mem_permissions_can_read_document( $shared_candidate, null, WP_Mem_Document_Read_Policy::Document ) ) {
			$post        = $shared_candidate;
			$is_document = true;
			// Prevent core's 404 permalink guesser from redirecting a resolved shared document.
			if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query
				&& ! isset( $query['page_id'] ) && ! isset( $query['p'] ) ) {
				$GLOBALS['wp_query']->is_404 = false;
			}
		}
	}

	$public_home = $home && 'page' === get_option( 'show_on_front' ) && $post instanceof WP_Post
		&& 'page' === $post->post_type && (int) get_option( 'page_on_front' ) === $post->ID
		&& 'publish' === $post->post_status && '' === $post->post_password;

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

	$route = wp_mem_home_route(
		array(
			'method'     => $method,
			'home'       => $home,
			'publicHome' => $public_home,
			'invitation' => ( function_exists( 'wp_mem_login_invitation_params' )
				? ! empty( wp_mem_login_invitation_params( $query ) )
				: ( isset( $query['wp_mem_invite'] ) || isset( $query['wp_mem_share'] ) ) )
				|| ( function_exists( 'wp_mem_login_discussion_params' )
					&& ! empty( wp_mem_login_discussion_params( $query ) ) ),
			'loggedIn'   => is_user_logged_in(),
			'canRead'    => current_user_can( 'read' ),
			'document'   => $is_document,
		)
	);
	if ( 'native' === $route ) {
		return;
	}
	nocache_headers();
	if ( 'login' === $route ) {
		if ( isset( $query['wp_mem_invite'] ) && is_string( $query['wp_mem_invite'] ) && function_exists( 'wp_mem_guest_login_url' ) ) {
			$invite_token = sanitize_text_field( $query['wp_mem_invite'] );
			$invite_page  = isset( $query['wp_mem_page'] ) ? absint( $query['wp_mem_page'] ) : 0;
			wp_safe_redirect( wp_mem_guest_login_url( $invite_page, $invite_token ) );
			exit;
		}
		wp_safe_redirect( wp_login_url( wp_mem_entry_link_url() ) );
		exit;
	}

	$GLOBALS['wp_mem_initial_document'] = $home ? 0 : $post->ID;
	status_header( 200 );
	show_admin_bar( false );
	add_filter( 'template_include', 'wp_mem_entry_template', PHP_INT_MAX );
}

function wp_mem_entry_template( mixed $template ): mixed {
	return wp_mem_is_workspace_request() ? WP_MEM_DIR . 'includes/templates/workspace.php' : $template;
}


function wp_mem_entry_render_fallback_switch(): void {
	echo '<a class="button wp-mem-native-link" href="' . esc_url( wp_mem_entry_native_url() ) . '">'
		. esc_html__( 'WordPress admin', 'wp-mem' )
		. '</a>';
}


function wp_mem_entry_icon_registry_kses_allowed_html(): array {
	$stroke = array(
		'style'            => true,
		'stroke'           => true,
		'stroke-width'     => true,
		'stroke-linecap'   => true,
		'stroke-linejoin'  => true,
		'stroke-miterlimit' => true,
		'vector-effect'    => true,
	);
	return array(
		'g'       => array(
			'id' => true,
		),
		'svg'     => array_merge(
			array(
				'class'       => true,
				'xmlns'       => true,
				'width'       => true,
				'height'      => true,
				'viewbox'     => true,
				'viewBox'     => true,
				'aria-hidden' => true,
				'role'        => true,
				'focusable'   => true,
				'fill'        => true,
				'fill-rule'   => true,
				'clip-rule'   => true,
			),
			$stroke
		),
		'path'    => array_merge(
			array(
				'fill'      => true,
				'fill-rule' => true,
				'clip-rule' => true,
				'd'         => true,
				'opacity'   => true,
				'transform' => true,
			),
			$stroke
		),
		'polygon' => array_merge(
			array(
				'fill'      => true,
				'fill-rule' => true,
				'clip-rule' => true,
				'points'    => true,
				'transform' => true,
				'focusable' => true,
			),
			$stroke
		),
		'rect'    => array_merge(
			array(
				'fill'      => true,
				'fill-rule' => true,
				'clip-rule' => true,
				'x'         => true,
				'y'         => true,
				'width'     => true,
				'height'    => true,
				'rx'        => true,
				'ry'        => true,
				'transform' => true,
			),
			$stroke
		),
		'circle'  => array_merge(
			array(
				'fill'      => true,
				'fill-rule' => true,
				'clip-rule' => true,
				'cx'        => true,
				'cy'        => true,
				'r'         => true,
				'transform' => true,
			),
			$stroke
		),
	);
}


function wp_mem_entry_render_admin_icons(): void {
	if ( ! method_exists( 'WP_Icons_Registry', 'get_admin_icon_name_for_dashicon' ) ) {
		return;
	}

	$registry = WP_Icons_Registry::get_instance();
	$icons    = array( 'admin-page', 'admin-post', 'admin-users', 'admin-settings', 'admin-home', 'search', 'trash', 'database', 'editor-table' );
	echo '<svg id="wp-mem-admin-icons" width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false"><defs>';
	foreach ( $icons as $slug ) {
		$name = $registry->get_admin_icon_name_for_dashicon( 'dashicons-' . $slug );
		$svg  = $name ? wp_get_icon( $name ) : '';
		if ( '' !== $svg ) {
			echo wp_kses(
				'<g id="wp-mem-icon-' . esc_attr( $slug ) . '">' . $svg . '</g>',
				wp_mem_entry_icon_registry_kses_allowed_html()
			);
		}
	}
	echo '</defs></svg>';
}


function wp_mem_entry_render_page(): void {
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

	wp_mem_entry_render_admin_icons();
	echo '<div id="wp-mem-root"></div>';
	echo '<div id="wp-mem-switch">';
	if ( function_exists( 'has_action' ) && has_action( 'wp_mem_entry_switch_controls', 'wp_mem_switch_render_to_native_form' ) ) {
		do_action( 'wp_mem_entry_switch_controls' );
	} else {
		wp_mem_entry_render_fallback_switch();
	}
	echo '<p><a data-wm-account-link="logout" href="' . esc_url( wp_logout_url( wp_mem_entry_workspace_url() ) ) . '">' . esc_html__( 'Log out', 'wp-mem' ) . '</a></p>';
	echo '</div>';
}


function wp_mem_entry_enqueue_assets(): void {
	if ( ! wp_mem_is_workspace_request() ) {
		return;
	}

	$dir = wp_mem_entry_plugin_dir();
	$url = wp_mem_entry_plugin_url();

	$workspace = $dir . 'assets/admin/workspace.js';
	if ( ! is_file( $workspace ) ) {
		return;
	}
	$style_deps = array( 'dashicons', 'common', 'forms', 'buttons', 'wp-components', 'wp-block-library' );
	$core_block_styles = array(
		'wp-block-table', 'wp-block-table-theme', 'wp-block-code', 'wp-block-code-theme',
		'wp-block-columns', 'wp-block-column', 'wp-block-cover', 'wp-block-image', 'wp-block-social-links',
		'wp-block-math', 'wp-block-tabs', 'wp-block-tab-list', 'wp-block-tab-panels', 'wp-block-tab-panel', 'wp-block-embed',
	);
	$has_separate_block_styles = false;
	foreach ( $core_block_styles as $core_block_style ) {
		if ( wp_style_is( $core_block_style, 'registered' ) ) {
			$style_deps[] = $core_block_style;
			$has_separate_block_styles = true;
		}
	}
	if ( ! $has_separate_block_styles && wp_style_is( 'wp-block-library-theme', 'registered' ) ) {
		$style_deps[] = 'wp-block-library-theme';
	}
	wp_enqueue_style( 'wp-mem-frame', $url . 'assets/admin/frame.css', $style_deps, (string) filemtime( $dir . 'assets/admin/frame.css' ) );
	if ( function_exists( 'wp_get_global_stylesheet' ) ) {
		$presets_css = wp_get_global_stylesheet( array( 'variables', 'presets' ) );
		if ( is_string( $presets_css ) && '' !== trim( $presets_css ) ) {
			wp_add_inline_style( 'wp-mem-frame', $presets_css );
		}
	}
	$dependencies = array( 'wp-api-fetch', 'react', 'react-dom', 'wp-components', 'wp-element', 'wp-primitives', 'wp-i18n' );
	if ( wp_script_is( 'wp-commands', 'registered' ) ) {
		wp_enqueue_style( 'wp-commands' );
		$dependencies[] = 'wp-commands';
	}
	// DataViews uses the matching React runtime and preferences store from WordPress 7.2.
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
	wp_enqueue_script( 'wp-mem-workspace', $url . 'assets/admin/workspace.js', $dependencies, (string) filemtime( $workspace ), true );
	$config = wp_json_encode( wp_mem_entry_build_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	wp_add_inline_script( 'wp-mem-workspace', 'window.wpMemConfig = ' . ( $config ?: '{}' ) . ';', 'before' );
}


function wp_mem_entry_enqueue_appearance(): void {
	if ( ! wp_mem_is_workspace_request() && ! ( function_exists( 'wp_mem_document_is_embed_request' ) && wp_mem_document_is_embed_request() ) ) {
		return;
	}
	$asset = 'assets/admin/appearance.css';
	wp_enqueue_style( 'wp-mem-appearance', wp_mem_entry_plugin_url() . $asset, array(), (string) filemtime( wp_mem_entry_plugin_dir() . $asset ) );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_menu', 'wp_mem_entry_register_menu' );
	add_action( 'template_redirect', 'wp_mem_entry_frontend', 1 );
	add_action( 'wp_enqueue_scripts', 'wp_mem_entry_enqueue_assets' );
	add_action( 'wp_enqueue_scripts', 'wp_mem_entry_enqueue_appearance', 30 );
	add_action( 'admin_enqueue_scripts', 'wp_mem_entry_enqueue_appearance', 30 );
	add_action( 'enqueue_block_assets', 'wp_mem_entry_enqueue_appearance', 30 );
}
