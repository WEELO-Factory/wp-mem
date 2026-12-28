<?php
/**
 * wp-mem workspace document REST endpoints and native embedded block editor hooks.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/page-owner.php';

// Never expose arbitrary post types, revisions, or attachments as workspace documents.
const WP_MEM_DOCUMENT_TYPES = array( 'page', 'post', 'wp_mem_record' );

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_document_register_routes' );
	add_action( 'admin_enqueue_scripts', 'wp_mem_document_enqueue_embed_assets' );
	add_filter( 'admin_body_class', 'wp_mem_document_embed_body_class' );
	add_filter( 'redirect_post_location', 'wp_mem_document_preserve_embed_redirect', 10, 2 );
}

/**
 * Return the plugin URL base with a trailing slash.
 *
 * @return string
 */
function wp_mem_document_plugin_url() {
	if ( defined( 'WP_MEM_URL' ) ) {
		return trailingslashit( WP_MEM_URL );
	}
	return trailingslashit( plugin_dir_url( dirname( __FILE__ ) ) );
}

/**
 * Return the plugin directory path with a trailing slash.
 *
 * @return string
 */
function wp_mem_document_plugin_dir() {
	if ( defined( 'WP_MEM_DIR' ) ) {
		return trailingslashit( WP_MEM_DIR );
	}
	return trailingslashit( plugin_dir_path( dirname( __FILE__ ) ) );
}

/**
 * Determine whether the current admin request is an explicitly embedded editor.
 *
 * Strictly scoped to wp_mem_embed=1 on post.php / post-new.php for workspace documents.
 * Ordinary direct WordPress admin visits remain completely untouched.
 *
 * @return bool
 */
function wp_mem_document_is_embed_request() {
	if ( ! function_exists( 'is_admin' ) || ! is_admin() ) {
		return false;
	}
	if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
		|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
		|| ( function_exists( 'is_network_admin' ) && is_network_admin() ) ) {
		return false;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presentation scoping flag only; core enforces auth/capabilities.
	$embed_flag = isset( $_GET['wp_mem_embed'] ) ? sanitize_key( wp_unslash( $_GET['wp_mem_embed'] ) ) : '';
	if ( '1' !== $embed_flag ) {
		return false;
	}

	global $pagenow;
	if ( 'post-new.php' === $pagenow ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core checks post_type capability on post-new.php.
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
		return in_array( $post_type, array( 'page', 'post' ), true );
	}

	if ( 'post.php' === $pagenow ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core checks edit_post capability on post.php.
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( $post_id > 0 ) {
			$post = wp_mem_document_get_page( $post_id );
			return null !== $post;
		}
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			return ( $screen && in_array( $screen->post_type, WP_MEM_DOCUMENT_TYPES, true ) && 'post' === $screen->base );
		}
	}

	return false;
}

/**
 * Retrieve a WordPress workspace document by ID.
 *
 * @param int $page_id Candidate post ID.
 * @return WP_Post|null
 */
function wp_mem_document_get_page( $page_id ) {
	$page_id = absint( $page_id );
	if ( $page_id <= 0 ) {
		return null;
	}

	$post = get_post( $page_id );
	if ( ! ( $post instanceof WP_Post ) ) {
		return null;
	}

	if ( ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return null;
	}

	return $post;
}

/**
 * Check whether the current signed-in user has a sharing grant for a page.
 *
 * @param int    $page_id Page ID.
 * @param string $level   Access level: read, comment, or edit.
 * @return bool
 */
function wp_mem_document_has_sharing_grant( $page_id, $level = 'read' ) {
	if ( ! function_exists( 'wp_mem_sharing_can' ) ) {
		return false;
	}
	return (bool) wp_mem_sharing_can( absint( $page_id ), $level );
}

/**
 * Check whether the current signed-in user can edit a page.
 *
 * @param WP_Post|null $post Page post object.
 * @return bool
 */
function wp_mem_document_can_edit( $post ) {
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $post ) !== 0 ) {
		if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, get_current_user_id() ) ) {
			return false;
		}
		if ( function_exists( 'wp_mem_permissions_can_edit_record' ) && wp_mem_permissions_can_edit_record( $post ) ) {
			return true;
		}
	}

	if ( current_user_can( 'edit_post', $post->ID ) ) {
		return true;
	}

	return wp_mem_document_has_sharing_grant( $post->ID, 'edit' );
}

/**
 * Check whether a page is password-protected and locked for the current user.
 *
 * Editors who can edit the page retain access; readers without the password cookie do not.
 *
 * @param WP_Post|null $post Page post object.
 * @return bool
 */
function wp_mem_document_is_password_locked( $post ) {
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}
	if ( empty( $post->post_password ) ) {
		return false;
	}
	if ( current_user_can( 'edit_post', $post->ID ) ) {
		return false;
	}
	return function_exists( 'post_password_required' ) ? (bool) post_password_required( $post ) : true;
}

/**
 * Check whether the current signed-in user can read a page in the workspace.
 *
 * Enforces real page type, disallows trash/auto-draft/inherit, respects private/draft/pending/future
 * capabilities, respects #86 sharing grants, and blocks locked password-protected pages.
 *
 * @param WP_Post|null $post Page post object.
 * @return bool
 */
function wp_mem_document_can_read( $post ) {
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, WP_MEM_DOCUMENT_TYPES, true ) ) {
		return false;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}

	$allowed_statuses = array( 'publish', 'private', 'draft', 'pending', 'future' );
	if ( ! in_array( $post->post_status, $allowed_statuses, true ) ) {
		return false;
	}

	if ( wp_mem_document_is_password_locked( $post ) ) {
		return false;
	}

	if ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $post ) !== 0 ) {
		if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, get_current_user_id() ) ) {
			return false;
		}
	}

	$can_edit = wp_mem_document_can_edit( $post );
	if ( $can_edit ) {
		return true;
	}

	if ( 'publish' === $post->post_status ) {
		return current_user_can( 'read_post', $post->ID ) || wp_mem_document_has_sharing_grant( $post->ID, 'read' );
	}

	if ( 'private' === $post->post_status ) {
		if ( current_user_can( 'read_post', $post->ID ) ) {
			return true;
		}
		return wp_mem_document_has_sharing_grant( $post->ID, 'read' );
	}

	// Draft, pending, and future pages require edit capability or an explicit sharing read grant.
	return wp_mem_document_has_sharing_grant( $post->ID, 'read' );
}

/**
 * Return a safe plain-text title for a page (decoded text, no raw HTML).
 *
 * @param WP_Post $post Page post object.
 * @return string
 */
function wp_mem_document_safe_title( $post ) {
	$raw = isset( $post->post_title ) ? (string) $post->post_title : '';
	if ( isset( $post->post_type ) && 'wp_mem_record' === $post->post_type ) {
		return function_exists( 'wp_mem_databases_sanitize_text_value' )
			? wp_mem_databases_sanitize_text_value( $raw, true )
			: $raw;
	}
	$clean = wp_strip_all_tags( $raw );
	return html_entity_decode( $clean, ENT_QUOTES, 'UTF-8' );
}

/**
 * Return the allowlist of HTML tags permitted to retain sanitized foreground
 * and background inline color declarations in workspace reading mode (#5, #6).
 *
 * @return string[]
 */
function wp_mem_document_color_style_tags() {
	return array(
		'mark',
		'span',
		'aside',
		'p',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'blockquote',
		'div',
		'ul',
		'ol',
		'li',
		'details',
		'pre',
		'figure',
		'table',
		'td',
		'th',
		'section',
		'a',
	);
}

/**
 * Validate a single numeric RGB channel (0–255 or 0%–100%).
 *
 * @param string $token Raw channel token.
 * @return bool
 */
function wp_mem_document_is_valid_rgb_channel( $token ) {
	if ( preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)%$/', $token ) ) {
		$num = (float) substr( $token, 0, -1 );
		return $num >= 0.0 && $num <= 100.0;
	}
	if ( preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)$/', $token ) ) {
		$num = (float) $token;
		return $num >= 0.0 && $num <= 255.0;
	}
	return false;
}

/**
 * Validate an optional CSS alpha channel (0–1 or 0%–100%).
 *
 * @param string $token Raw alpha token.
 * @return bool
 */
function wp_mem_document_is_valid_alpha_channel( $token ) {
	if ( preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)%$/', $token ) ) {
		$num = (float) substr( $token, 0, -1 );
		return $num >= 0.0 && $num <= 100.0;
	}
	if ( preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)$/', $token ) ) {
		$num = (float) $token;
		return $num >= 0.0 && $num <= 1.0;
	}
	return false;
}

/**
 * Check whether a CSS value is a strictly safe foreground/background color value (#5, #6).
 *
 * Allows hex colors, bounded rgb()/rgba()/hsl()/hsla(), WordPress core/theme preset color
 * variables (`var(--wp--preset--color--<slug>)`), and standard CSS named color keywords.
 * Rejects arbitrary functions, URLs, `!important`, comments, escapes, and custom variables.
 *
 * @param string $value Candidate CSS color value.
 * @return bool
 */
function wp_mem_document_is_safe_color_value( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value || strlen( $value ) > 80 ) {
		return false;
	}
	if ( preg_match( '/[\x00-\x1F\x7F;\\\\!{}\'"<>]|\/\*|\*\//', $value ) ) {
		return false;
	}

	// Hex color (#rgb, #rgba, #rrggbb, #rrggbbaa).
	if ( preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value ) ) {
		return true;
	}

	// WordPress core/theme palette CSS custom property only (no fallback expressions).
	if ( preg_match( '/^var\(\s*--wp--preset--color--[a-z0-9-]+\s*\)$/i', $value ) ) {
		return true;
	}

	// Bounded rgb() / rgba() (comma-separated or CSS Color 4 space/slash form).
	if ( preg_match( '/^rgba?\(\s*([^()]+?)\s*\)$/i', $value, $m ) ) {
		$inner = trim( $m[1] );
		if ( false !== strpos( $inner, ',' ) ) {
			$parts = array_map( 'trim', explode( ',', $inner ) );
			$count = count( $parts );
			if ( 3 !== $count && 4 !== $count ) {
				return false;
			}
			if ( ! wp_mem_document_is_valid_rgb_channel( $parts[0] )
				|| ! wp_mem_document_is_valid_rgb_channel( $parts[1] )
				|| ! wp_mem_document_is_valid_rgb_channel( $parts[2] ) ) {
				return false;
			}
			return 3 === $count || wp_mem_document_is_valid_alpha_channel( $parts[3] );
		}
		if ( preg_match( '/^([^\s\/]+)\s+([^\s\/]+)\s+([^\s\/]+)(?:\s*\/\s*([^\s\/]+))?$/', $inner, $parts ) ) {
			if ( ! wp_mem_document_is_valid_rgb_channel( $parts[1] )
				|| ! wp_mem_document_is_valid_rgb_channel( $parts[2] )
				|| ! wp_mem_document_is_valid_rgb_channel( $parts[3] ) ) {
				return false;
			}
			return empty( $parts[4] ) || wp_mem_document_is_valid_alpha_channel( $parts[4] );
		}
		return false;
	}

	// Bounded hsl() / hsla() (comma-separated or CSS Color 4 space/slash form).
	if ( preg_match( '/^hsla?\(\s*([^()]+?)\s*\)$/i', $value, $m ) ) {
		$inner = trim( $m[1] );
		$h     = '';
		$s     = '';
		$l     = '';
		$a     = '';
		if ( false !== strpos( $inner, ',' ) ) {
			$parts = array_map( 'trim', explode( ',', $inner ) );
			$count = count( $parts );
			if ( 3 !== $count && 4 !== $count ) {
				return false;
			}
			list( $h, $s, $l ) = array( $parts[0], $parts[1], $parts[2] );
			$a                 = 4 === $count ? $parts[3] : '';
		} elseif ( preg_match( '/^([^\s\/]+)\s+([^\s\/]+)\s+([^\s\/]+)(?:\s*\/\s*([^\s\/]+))?$/', $inner, $parts ) ) {
			list( $h, $s, $l ) = array( $parts[1], $parts[2], $parts[3] );
			$a                 = isset( $parts[4] ) ? $parts[4] : '';
		} else {
			return false;
		}
		if ( ! preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)(?:deg)?$/i', $h ) ) {
			return false;
		}
		$hue = (float) preg_replace( '/deg$/i', '', $h );
		if ( $hue < 0.0 || $hue > 360.0 ) {
			return false;
		}
		foreach ( array( $s, $l ) as $pct ) {
			if ( ! preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)%$/', $pct ) ) {
				return false;
			}
			$num = (float) substr( $pct, 0, -1 );
			if ( $num < 0.0 || $num > 100.0 ) {
				return false;
			}
		}
		return '' === $a || wp_mem_document_is_valid_alpha_channel( $a );
	}

	// Safe standard CSS named color keywords and transparent/currentcolor.
	$lower = strtolower( $value );
	if ( ! preg_match( '/^[a-z]+$/', $lower ) ) {
		return false;
	}
	static $named = array(
		'transparent'          => true,
		'currentcolor'         => true,
		'aliceblue'            => true,
		'antiquewhite'         => true,
		'aqua'                 => true,
		'aquamarine'           => true,
		'azure'                => true,
		'beige'                => true,
		'bisque'               => true,
		'black'                => true,
		'blanchedalmond'       => true,
		'blue'                 => true,
		'blueviolet'           => true,
		'brown'                => true,
		'burlywood'            => true,
		'cadetblue'            => true,
		'chartreuse'           => true,
		'chocolate'            => true,
		'coral'                => true,
		'cornflowerblue'       => true,
		'cornsilk'             => true,
		'crimson'              => true,
		'cyan'                 => true,
		'darkblue'             => true,
		'darkcyan'             => true,
		'darkgoldenrod'        => true,
		'darkgray'             => true,
		'darkgreen'            => true,
		'darkgrey'             => true,
		'darkkhaki'            => true,
		'darkmagenta'          => true,
		'darkolivegreen'       => true,
		'darkorange'           => true,
		'darkorchid'           => true,
		'darkred'              => true,
		'darksalmon'           => true,
		'darkseagreen'         => true,
		'darkslateblue'        => true,
		'darkslategray'        => true,
		'darkslategrey'        => true,
		'darkturquoise'        => true,
		'darkviolet'           => true,
		'deeppink'             => true,
		'deepskyblue'          => true,
		'dimgray'              => true,
		'dimgrey'              => true,
		'dodgerblue'           => true,
		'firebrick'            => true,
		'floralwhite'          => true,
		'forestgreen'          => true,
		'fuchsia'              => true,
		'gainsboro'            => true,
		'ghostwhite'           => true,
		'gold'                 => true,
		'goldenrod'            => true,
		'gray'                 => true,
		'green'                => true,
		'greenyellow'          => true,
		'grey'                 => true,
		'honeydew'             => true,
		'hotpink'              => true,
		'indianred'            => true,
		'indigo'               => true,
		'ivory'                => true,
		'khaki'                => true,
		'lavender'             => true,
		'lavenderblush'        => true,
		'lawngreen'            => true,
		'lemonchiffon'         => true,
		'lightblue'            => true,
		'lightcoral'           => true,
		'lightcyan'            => true,
		'lightgoldenrodyellow' => true,
		'lightgray'            => true,
		'lightgreen'           => true,
		'lightgrey'            => true,
		'lightpink'            => true,
		'lightsalmon'          => true,
		'lightseagreen'        => true,
		'lightskyblue'         => true,
		'lightslategray'       => true,
		'lightslategrey'       => true,
		'lightsteelblue'       => true,
		'lightyellow'          => true,
		'lime'                 => true,
		'limegreen'            => true,
		'linen'                => true,
		'magenta'              => true,
		'maroon'               => true,
		'mediumaquamarine'     => true,
		'mediumblue'           => true,
		'mediumorchid'         => true,
		'mediumpurple'         => true,
		'mediumseagreen'       => true,
		'mediumslateblue'      => true,
		'mediumspringgreen'    => true,
		'mediumturquoise'      => true,
		'mediumvioletred'      => true,
		'midnightblue'         => true,
		'mintcream'            => true,
		'mistyrose'            => true,
		'moccasin'             => true,
		'navajowhite'          => true,
		'navy'                 => true,
		'oldlace'              => true,
		'olive'                => true,
		'olivedrab'            => true,
		'orange'               => true,
		'orangered'            => true,
		'orchid'               => true,
		'palegoldenrod'        => true,
		'palegreen'            => true,
		'paleturquoise'        => true,
		'palevioletred'        => true,
		'papayawhip'           => true,
		'peachpuff'            => true,
		'peru'                 => true,
		'pink'                 => true,
		'plum'                 => true,
		'powderblue'           => true,
		'purple'               => true,
		'rebeccapurple'        => true,
		'red'                  => true,
		'rosybrown'            => true,
		'royalblue'            => true,
		'saddlebrown'          => true,
		'salmon'               => true,
		'sandybrown'           => true,
		'seagreen'             => true,
		'seashell'             => true,
		'sienna'               => true,
		'silver'               => true,
		'skyblue'              => true,
		'slateblue'            => true,
		'slategray'            => true,
		'slategrey'            => true,
		'snow'                 => true,
		'springgreen'          => true,
		'steelblue'            => true,
		'tan'                  => true,
		'teal'                 => true,
		'thistle'              => true,
		'tomato'               => true,
		'turquoise'            => true,
		'violet'               => true,
		'wheat'                => true,
		'white'                => true,
		'whitesmoke'           => true,
		'yellow'               => true,
		'yellowgreen'          => true,
	);

	return isset( $named[ $lower ] );
}

/**
 * Filter an inline CSS style string down to strictly validated `color` and
 * `background-color` declarations (#5, #6).
 *
 * All other CSS properties, `!important`, URLs, comments, and invalid values are discarded.
 *
 * @param string $raw_style Raw style attribute value.
 * @return string Safe normalized style string, or empty string if no safe color declarations exist.
 */
function wp_mem_document_sanitize_color_style( $raw_style ) {
	$raw_style = trim( (string) $raw_style );
	if ( '' === $raw_style ) {
		return '';
	}

	$kept  = array();
	$decls = explode( ';', $raw_style );
	foreach ( $decls as $decl ) {
		$decl = trim( $decl );
		if ( '' === $decl || false === strpos( $decl, ':' ) ) {
			continue;
		}
		list( $prop, $val ) = explode( ':', $decl, 2 );
		$prop = strtolower( trim( $prop ) );
		$val  = trim( $val );
		if ( 'color' !== $prop && 'background-color' !== $prop ) {
			continue;
		}
		if ( ! wp_mem_document_is_safe_color_value( $val ) ) {
			continue;
		}
		$kept[ $prop ] = $prop . ':' . $val;
	}

	return implode( ';', array_values( $kept ) );
}

/**
 * Return strict allowed HTML tags and attributes for workspace document reading.
 *
 * Explicitly excludes script, style, iframe, object, embed, form controls, svg, and event handlers.
 * Allows sanitized `color` and `background-color` inline styles only on text/container elements.
 *
 * @return array
 */
function wp_mem_document_allowed_html() {
	$base = function_exists( 'wp_kses_allowed_html' ) ? wp_kses_allowed_html( 'post' ) : array();

	$disallowed = array(
		'script',
		'style',
		'iframe',
		'frame',
		'frameset',
		'object',
		'embed',
		'applet',
		'form',
		'input',
		'button',
		'textarea',
		'select',
		'option',
		'optgroup',
		'fieldset',
		'legend',
		'label',
		'svg',
		'math',
		'link',
		'meta',
		'base',
		'template',
		'noscript',
		'canvas',
	);

	foreach ( $disallowed as $tag ) {
		unset( $base[ $tag ] );
	}

	$common_attrs = array(
		'class'      => true,
		'id'         => true,
		'dir'        => true,
		'lang'       => true,
		'title'      => true,
		'aria-label' => true,
		'role'       => true,
	);

	$extra_tags = array(
		// Benign placeholder populated strictly from server-validated page.pdfPreviews (#16).
		'div'        => array_merge( $common_attrs, array( 'data-wp-mem-pdf-preview' => true ) ),
		// The client keeps only checkboxes belonging to this page's checklist block.
		'input'      => array(
			'type' => array( 'values' => array( 'checkbox' ) ),
			'class' => true, 'disabled' => true, 'checked' => true, 'aria-labelledby' => true,
		),
		'aside'      => array_merge(
			$common_attrs,
			array(
				'data-tone' => true,
				'data-icon' => true,
			)
		),
		'span'       => array_merge(
			$common_attrs,
			array(
				'aria-hidden'   => true,
				'aria-disabled' => true,
			)
		),
		'cite'       => $common_attrs,
		'details'    => array_merge( $common_attrs, array( 'open' => true ) ),
		'summary'    => $common_attrs,
		'figure'     => $common_attrs,
		'figcaption' => $common_attrs,
		'mark'       => array_merge( $common_attrs, array( 'data-color' => true ) ),
		'kbd'        => $common_attrs,
		'time'       => array_merge( $common_attrs, array( 'datetime' => true ) ),
		'picture'    => $common_attrs,
		'source'     => array(
			'src'    => true,
			'srcset' => true,
			'sizes'  => true,
			'media'  => true,
			'type'   => true,
		),
		'audio'      => array_merge(
			$common_attrs,
			array(
				'src'      => true,
				'controls' => true,
				'preload'  => true,
				'loop'     => true,
			)
		),
		'video'      => array_merge(
			$common_attrs,
			array(
				'src'      => true,
				'poster'   => true,
				'controls' => true,
				'preload'  => true,
				'width'    => true,
				'height'   => true,
				'playsinline' => true,
			)
		),
	);

	foreach ( $extra_tags as $tag => $attrs ) {
		$base[ $tag ] = isset( $base[ $tag ] ) && is_array( $base[ $tag ] )
			? array_merge( $base[ $tag ], $attrs )
			: $attrs;
	}

	$color_tags = array_fill_keys( wp_mem_document_color_style_tags(), true );

	// Strip event-handler attributes across all allowed tags; keep style only on safe color tags.
	foreach ( $base as $tag => $attrs ) {
		if ( ! is_array( $attrs ) ) {
			continue;
		}
		if ( isset( $color_tags[ $tag ] ) ) {
			$attrs['style'] = true;
		} else {
			unset( $attrs['style'] );
		}
		foreach ( array_keys( $attrs ) as $attr_name ) {
			if ( 0 === strpos( strtolower( $attr_name ), 'on' ) ) {
				unset( $attrs[ $attr_name ] );
			}
		}
		$base[ $tag ] = $attrs;
	}

	return $base;
}

/**
 * Check whether an HTML URL attribute value is safe to emit in workspace reader output (#550).
 *
 * Rejects ASCII control characters, protocol-relative URLs (`//...`), backslash-authority
 * forms (`/\...`, `\/...`, `\\...`, `\...`), malformed HTTP(S) URLs, and disallowed schemes
 * while preserving same-origin relative paths and valid http/https/mailto/tel links.
 *
 * @param string $raw_url               Candidate URL attribute value.
 * @param bool   $allow_contact_schemes Whether to allow mailto: and tel: schemes.
 * @return bool
 */
function wp_mem_document_is_safe_url( $raw_url, $allow_contact_schemes = true ) {
	$url = trim( (string) $raw_url );
	if ( '' === $url ) {
		return true;
	}
	if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
		return false;
	}
	if ( '\\' === $url[0] || 1 === preg_match( '#^[/\\\\][/\\\\]#', $url ) ) {
		return false;
	}

	// Inspect entity-decoded, whitespace-stripped form to catch obfuscated schemes or authority prefixes.
	$decoded_probe = preg_replace( '/\s+/', '', html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( is_string( $decoded_probe ) && '' !== $decoded_probe ) {
		if ( '\\' === $decoded_probe[0] || 1 === preg_match( '#^[/\\\\][/\\\\]#', $decoded_probe ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^(?:javascript|data|vbscript|file):/i', $decoded_probe ) ) {
			return false;
		}
	}

	if ( '#' === $url[0] || '?' === $url[0] || '/' === $url[0] ) {
		return true;
	}

	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	if ( null === $scheme || '' === $scheme ) {
		if ( 1 === preg_match( '#^[^/?\#]*:#', $url ) ) {
			return false;
		}
		return true;
	}

	$scheme_lower = strtolower( (string) $scheme );
	if ( in_array( $scheme_lower, array( 'http', 'https' ), true ) ) {
		if ( 1 !== preg_match( '#^https?://[^/\\\\]#i', $url ) ) {
			return false;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && '' !== trim( $host );
	}

	if ( $allow_contact_schemes && in_array( $scheme_lower, array( 'mailto', 'tel' ), true ) ) {
		return true;
	}

	return false;
}

/**
 * Extract candidate URLs from an HTML `srcset` attribute following the WHATWG HTML
 * srcset parsing algorithm (preserving commas inside URLs such as `?resize=800,600`).
 *
 * @param string $raw_srcset Raw srcset attribute value.
 * @return string[]
 */
function wp_mem_document_extract_srcset_urls( $raw_srcset ) {
	$input = (string) $raw_srcset;
	$len   = strlen( $input );
	$urls  = array();
	$pos   = 0;

	while ( $pos < $len ) {
		while ( $pos < $len && ( ',' === $input[ $pos ] || false !== strpos( " \t\n\f\r", $input[ $pos ] ) ) ) {
			++$pos;
		}
		if ( $pos >= $len ) {
			break;
		}
		$start = $pos;
		while ( $pos < $len && false === strpos( " \t\n\f\r", $input[ $pos ] ) ) {
			++$pos;
		}
		$url = substr( $input, $start, $pos - $start );
		if ( '' !== $url && ',' === substr( $url, -1 ) ) {
			$url = rtrim( $url, ',' );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
			continue;
		}
		if ( '' !== $url ) {
			$urls[] = $url;
		}
		$in_parens = false;
		while ( $pos < $len ) {
			$ch = $input[ $pos ];
			++$pos;
			if ( $in_parens ) {
				if ( ')' === $ch ) {
					$in_parens = false;
				}
			} elseif ( '(' === $ch ) {
				$in_parens = true;
			} elseif ( ',' === $ch ) {
				break;
			}
		}
	}

	return $urls;
}

/**
 * Sanitize rendered page HTML so no arbitrary scripts, embeds, unsafe URLs, or arbitrary CSS survive.
 *
 * Removes dangerous element subtrees before running strict wp_kses filtering and
 * restricts inline styles to validated foreground/background colors only (#5, #6).
 *
 * @param string $html Rendered HTML string.
 * @return string
 */
function wp_mem_document_sanitize_html( $html ) {
	$html = (string) $html;
	if ( '' === trim( $html ) ) {
		return '';
	}

	// Remove dangerous elements together with their inner text so script/style bodies never render as text.
	$strip_with_body = array(
		'script',
		'style',
		'iframe',
		'frame',
		'frameset',
		'object',
		'embed',
		'applet',
		'svg',
		'math',
		'template',
		'noscript',
		'form',
	);
	$pattern = '#<(' . implode( '|', $strip_with_body ) . ')\b[^>]*>.*?</\1>#is';
	$html    = (string) preg_replace( $pattern, '', $html );
	$html    = (string) preg_replace( '#<(' . implode( '|', $strip_with_body ) . ')\b[^>]*/?>#is', '', $html );

	$protocols   = array( 'http', 'https', 'mailto', 'tel' );
	$style_props = static function () {
		return array( 'color', 'background-color' );
	};
	$style_allow = static function ( $allow_css, $css_test_string ) {
		if ( $allow_css ) {
			return true;
		}
		return '' !== wp_mem_document_sanitize_color_style( (string) $css_test_string );
	};

	$has_filters = function_exists( 'add_filter' ) && function_exists( 'remove_filter' );
	if ( $has_filters ) {
		add_filter( 'safe_style_css', $style_props, PHP_INT_MAX );
		add_filter( 'safecss_filter_attr_allow_css', $style_allow, PHP_INT_MAX, 2 );
	}
	try {
		$clean = wp_kses( $html, wp_mem_document_allowed_html(), $protocols );
	} finally {
		if ( $has_filters ) {
			remove_filter( 'safe_style_css', $style_props, PHP_INT_MAX );
			remove_filter( 'safecss_filter_attr_allow_css', $style_allow, PHP_INT_MAX );
		}
	}

	// Post-process every remaining style and URL attribute with WordPress core's HTML Tag Processor.
	$color_tags         = array_fill_keys( wp_mem_document_color_style_tags(), true );
	$link_url_attrs     = array( 'href', 'cite', 'action' );
	$media_url_attrs    = array( 'src', 'poster', 'data' );
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $clean );
		while ( $processor->next_tag() ) {
			$raw_style = $processor->get_attribute( 'style' );
			if ( null !== $raw_style ) {
				$tag      = strtolower( (string) $processor->get_tag() );
				$safe_css = ( is_string( $raw_style ) && isset( $color_tags[ $tag ] ) )
					? wp_mem_document_sanitize_color_style( $raw_style )
					: '';
				if ( '' !== $safe_css ) {
					$processor->set_attribute( 'style', $safe_css );
				} else {
					$processor->remove_attribute( 'style' );
				}
			}

			foreach ( $link_url_attrs as $url_attr ) {
				$raw_val = $processor->get_attribute( $url_attr );
				if ( is_string( $raw_val ) && ! wp_mem_document_is_safe_url( $raw_val, true ) ) {
					$processor->remove_attribute( $url_attr );
				}
			}
			foreach ( $media_url_attrs as $url_attr ) {
				$raw_val = $processor->get_attribute( $url_attr );
				if ( is_string( $raw_val ) && ! wp_mem_document_is_safe_url( $raw_val, false ) ) {
					$processor->remove_attribute( $url_attr );
				}
			}
			$raw_srcset = $processor->get_attribute( 'srcset' );
			if ( is_string( $raw_srcset ) ) {
				$candidates  = wp_mem_document_extract_srcset_urls( $raw_srcset );
				$srcset_safe = ! empty( $candidates );
				foreach ( $candidates as $candidate ) {
					if ( ! wp_mem_document_is_safe_url( $candidate, false ) ) {
						$srcset_safe = false;
						break;
					}
				}
				if ( ! $srcset_safe ) {
					$processor->remove_attribute( 'srcset' );
				}
			}
		}
		$clean = $processor->get_updated_html();
	}

	// Ensure external links opening in a new tab always include rel="noopener noreferrer".
	$clean = (string) preg_replace_callback(
		'/<a\b([^>]*?)>/i',
		function ( $matches ) {
			$attrs = $matches[1];
			if ( preg_match( '/\btarget\s*=\s*["\']?_blank["\']?/i', $attrs ) ) {
				if ( preg_match( '/\brel\s*=\s*(["\'])(.*?)\1/i', $attrs ) ) {
					$attrs = (string) preg_replace(
						'/\brel\s*=\s*(["\'])(.*?)\1/i',
						'rel="noopener noreferrer"',
						$attrs
					);
				} else {
					$attrs .= ' rel="noopener noreferrer"';
				}
			}
			return '<a' . $attrs . '>';
		},
		$clean
	);

	return trim( $clean );
}

/**
 * Render and sanitize a WordPress page's block/post content safely, collecting
 * server-validated core File attachment PDF previews separately from raw HTML (#16).
 *
 * Raw <object>, <iframe>, and <embed> tags remain unconditionally stripped by
 * wp_mem_document_sanitize_html(). Only validated, authorized core/file PDF blocks
 * receive a per-render random placeholder slot paired with a structured descriptor.
 *
 * @param WP_Post $post Page post object.
 * @return array{html: string, pdfPreviews: array<int, array<string, mixed>>}
 */
function wp_mem_document_render_with_previews( $post ) {
	$raw_content = isset( $post->post_content ) ? (string) $post->post_content : '';
	if ( '' !== trim( $raw_content ) && function_exists( 'wp_mem_permissions_filter_blocks_for_viewer' ) ) {
		$raw_content = wp_mem_permissions_filter_blocks_for_viewer( $raw_content, 0, $post );
	}
	$rendered     = '';
	$pdf_previews = array();

	$preview_filter = function ( $block_content, $block ) use ( $post, &$pdf_previews ) {
		if ( ! is_array( $block ) || 'core/file' !== ( $block['blockName'] ?? '' ) ) {
			return $block_content;
		}
		if ( ! function_exists( 'wp_mem_media_validate_file_preview' ) ) {
			return $block_content;
		}
		$validated = wp_mem_media_validate_file_preview( $block, $post );
		if ( empty( $validated['allowed'] ) ) {
			return $block_content;
		}

		try {
			$token = bin2hex( random_bytes( 6 ) );
		} catch ( Exception $e ) {
			$token = substr( hash( 'sha256', uniqid( 'pdf', true ) ), 0, 12 );
		}
		$slot_id = 'pdf-' . (int) $validated['attachmentId'] . '-' . $token;

		$pdf_previews[] = array(
			'slotId'              => $slot_id,
			'attachmentId'        => (int) $validated['attachmentId'],
			'url'                 => (string) $validated['url'],
			'downloadUrl'         => (string) $validated['downloadUrl'],
			'filename'            => (string) $validated['filename'],
			'title'               => (string) $validated['title'],
			'mimeType'            => 'application/pdf',
			'height'              => (int) $validated['height'],
			'storage'             => (string) $validated['storage'],
			'isPrivate'           => ! empty( $validated['isPrivate'] ),
			'publiclyRetrievable' => ! empty( $validated['publiclyRetrievable'] ),
		);

		$slot_markup = sprintf(
			'<div class="wp-mem-pdf-preview-slot" data-wp-mem-pdf-preview="%s"></div>',
			esc_attr( $slot_id )
		);

		if ( preg_match( '/<div\b[^>]*>/i', (string) $block_content, $m, PREG_OFFSET_CAPTURE ) ) {
			$insert_at = $m[0][1] + strlen( $m[0][0] );
			return substr( (string) $block_content, 0, $insert_at ) . $slot_markup . substr( (string) $block_content, $insert_at );
		}
		return $slot_markup . (string) $block_content;
	};

	if ( '' !== trim( $raw_content ) ) {
		$previous_post = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;

		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'render_block', $preview_filter, 50, 2 );
		}
		try {
			$GLOBALS['post'] = $post;
			if ( function_exists( 'setup_postdata' ) ) {
				setup_postdata( $post );
			}

			$rendered = (string) apply_filters( 'the_content', $raw_content );
		} finally {
			if ( function_exists( 'remove_filter' ) ) {
				remove_filter( 'render_block', $preview_filter, 50 );
			}
			$GLOBALS['post'] = $previous_post;
			if ( $previous_post instanceof WP_Post && function_exists( 'setup_postdata' ) ) {
				setup_postdata( $previous_post );
			} elseif ( function_exists( 'wp_reset_postdata' ) ) {
				wp_reset_postdata();
			}
		}
	}

	if ( 'page' === $post->post_type && function_exists( 'wp_mem_feature_26_maybe_append_backlinks' ) ) {
		$rendered = wp_mem_feature_26_maybe_append_backlinks( $rendered, $post );
	}

	return array(
		'html'        => wp_mem_document_sanitize_html( $rendered ),
		'pdfPreviews' => $pdf_previews,
	);
}

/**
 * Render and sanitize a WordPress page's block/post content safely.
 *
 * @param WP_Post $post Page post object.
 * @return string
 */
function wp_mem_document_render_content( $post ) {
	$result = wp_mem_document_render_with_previews( $post );
	return $result['html'];
}

/**
 * Build permission-filtered ancestor breadcrumbs for a page.
 *
 * Never includes private, draft, password-locked, or otherwise unreadable ancestors.
 *
 * @param WP_Post $post Page post object.
 * @return array<int, array{id: int, title: string}>
 */
function wp_mem_document_get_ancestors( $post ) {
	if ( 'page' !== $post->post_type ) {
		return array();
	}
	$ancestor_ids = array_reverse( get_post_ancestors( $post->ID ) );
	$ancestors    = array();

	foreach ( $ancestor_ids as $ancestor_id ) {
		$ancestor = wp_mem_document_get_page( $ancestor_id );
		if ( null === $ancestor || 'page' !== $ancestor->post_type || ! wp_mem_document_can_read( $ancestor ) ) {
			continue;
		}
		$ancestors[] = array(
			'id'    => (int) $ancestor->ID,
			'title' => wp_mem_document_safe_title( $ancestor ),
		);
	}

	return $ancestors;
}

/**
 * Build permission-filtered direct child subpages for a page.
 *
 * @param WP_Post $post Page post object.
 * @return array<int, array{id: int, title: string, status: string}>
 */
function wp_mem_document_get_children( $post ) {
	if ( 'page' !== $post->post_type ) {
		return array();
	}
	$query = new WP_Query(
		array(
			'post_type'              => 'page',
			'post_parent'            => (int) $post->ID,
			'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page'         => 50,
			'orderby'                => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		)
	);

	$children = array();
	foreach ( $query->posts as $child ) {
		if ( ! ( $child instanceof WP_Post ) || ! wp_mem_document_can_read( $child ) ) {
			continue;
		}
		$children[] = array(
			'id'     => (int) $child->ID,
			'title'  => wp_mem_document_safe_title( $child ),
			'status' => (string) $child->post_status,
		);
	}

	return $children;
}

/**
 * Build permission-filtered contextual related pages for a readable page (#379).
 *
 * Combines incoming backlinks (#26), outgoing page references (#25/#24),
 * readable sibling pages under the same readable parent, and co-referenced pages
 * from readable citing pages so readers can review related planning pages without
 * repeatedly returning to Home. Never discloses inaccessible pages or parents.
 *
 * @param WP_Post $post     Readable page post object.
 * @param array   $children Direct children already listed in the Subpages section.
 * @return array<int, array{id: int, title: string, status: string, statusLabel: string, relation: string, relationLabel: string, workspaceUrl: string}>
 */
function wp_mem_document_get_related_pages( $post, array $children = array() ) {
	if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
		return array();
	}
	if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post->ID ) ) {
		return array();
	}

	$self_id   = (int) $post->ID;
	$child_ids = array();
	foreach ( $children as $child ) {
		if ( ! empty( $child['id'] ) ) {
			$child_ids[ (int) $child['id'] ] = true;
		}
	}

	$workspace_base = function_exists( 'wp_mem_entry_workspace_url' )
		? wp_mem_entry_workspace_url()
		: home_url( '/' );

	$seen    = array( $self_id => true );
	$related = array();
	$limit   = 20;

	$append = static function ( $candidate_post, $relation, $relation_label ) use ( &$seen, &$related, $child_ids, $workspace_base, $limit ) {
		if ( count( $related ) >= $limit ) {
			return;
		}
		if ( ! ( $candidate_post instanceof WP_Post ) || 'page' !== $candidate_post->post_type ) {
			return;
		}
		$cid = (int) $candidate_post->ID;
		if ( $cid <= 0 || isset( $seen[ $cid ] ) || isset( $child_ids[ $cid ] ) ) {
			return;
		}
		if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $cid ) ) {
			return;
		}
		if ( ! wp_mem_document_can_read( $candidate_post ) ) {
			return;
		}

		$seen[ $cid ] = true;
		$related[]    = array(
			'id'            => $cid,
			'title'         => wp_mem_document_safe_title( $candidate_post ),
			'status'        => (string) $candidate_post->post_status,
			'statusLabel'   => wp_mem_document_status_label( (string) $candidate_post->post_status, $candidate_post ),
			'relation'      => $relation,
			'relationLabel' => $relation_label,
			'workspaceUrl'  => $workspace_base . '#/read/' . $cid,
		);
	};

	// 1. Incoming backlinks (pages that cite this page).
	$readable_hubs = array();
	if ( function_exists( 'wp_mem_feature_26_get_visible_backlinks' ) ) {
		foreach ( wp_mem_feature_26_get_visible_backlinks( $self_id ) as $bl ) {
			$source = wp_mem_document_get_page( (int) ( $bl['id'] ?? 0 ) );
			if ( $source instanceof WP_Post && 'page' === $source->post_type && wp_mem_document_can_read( $source ) ) {
				$readable_hubs[] = $source;
				$append( $source, 'linked_from', __( 'Links here', 'wp-mem' ) );
			}
		}
	}

	// 2. Outgoing page references from this page.
	$outgoing = get_post_meta( $self_id, '_wp_mem_outgoing_links', true );
	if ( ( ! is_array( $outgoing ) || empty( $outgoing ) ) && function_exists( 'wp_mem_feature_26_extract_target_page_ids' ) ) {
		$outgoing = wp_mem_feature_26_extract_target_page_ids( (string) $post->post_content, $self_id );
	}
	if ( is_array( $outgoing ) ) {
		foreach ( $outgoing as $target_id ) {
			$target = wp_mem_document_get_page( absint( $target_id ) );
			if ( $target instanceof WP_Post ) {
				$append( $target, 'links_to', __( 'Referenced', 'wp-mem' ) );
			}
		}
	}

	// 3. Readable sibling pages under the same readable parent.
	if ( (int) $post->post_parent > 0 ) {
		$parent = wp_mem_document_get_page( (int) $post->post_parent );
		if ( $parent instanceof WP_Post && 'page' === $parent->post_type && wp_mem_document_can_read( $parent ) ) {
			$parent_label = sprintf(
				/* translators: %s: Readable parent page title. */
				__( 'Under %s', 'wp-mem' ),
				wp_mem_document_safe_title( $parent )
			);
			$siblings = get_posts(
				array(
					'post_type'              => 'page',
					'post_parent'            => (int) $parent->ID,
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => 30,
					'orderby'                => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
						'ID'         => 'ASC',
					),
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			foreach ( (array) $siblings as $sibling ) {
				$append( $sibling, 'sibling', $parent_label );
			}
		}
	}

	// 4. Co-referenced pages linked alongside this page in a readable citing hub.
	foreach ( $readable_hubs as $hub ) {
		$hub_targets = get_post_meta( (int) $hub->ID, '_wp_mem_outgoing_links', true );
		if ( ! is_array( $hub_targets ) || empty( $hub_targets ) ) {
			continue;
		}
		$hub_label = sprintf(
			/* translators: %s: Readable citing page title. */
			__( 'Also in %s', 'wp-mem' ),
			wp_mem_document_safe_title( $hub )
		);
		foreach ( $hub_targets as $peer_id ) {
			$peer = wp_mem_document_get_page( absint( $peer_id ) );
			if ( $peer instanceof WP_Post ) {
				$append( $peer, 'also_linked', $hub_label );
			}
		}
	}

	return $related;
}

/**
 * Format human-readable status label for a page status.
 *
 * @param string $status WordPress post status.
 * @param WP_Post|null $post Document for distinguishing Internal from Private.
 * @return string
 */
function wp_mem_document_status_label( $status, $post = null ) {
	if ( $post && function_exists( 'wp_mem_is_internal_document' ) && wp_mem_is_internal_document( $post ) ) {
		return __( 'Published', 'wp-mem' );
	}
	$map = array(
		'publish' => __( 'Published', 'wp-mem' ),
		'draft'   => __( 'Draft', 'wp-mem' ),
		'private' => __( 'Private', 'wp-mem' ),
		'pending' => __( 'Pending review', 'wp-mem' ),
		'future'  => __( 'Scheduled', 'wp-mem' ),
	);
	return isset( $map[ $status ] ) ? $map[ $status ] : ucfirst( (string) $status );
}

/**
 * Build the workspace REST payload for a readable page.
 *
 * @param WP_Post $post Page post object (already verified readable).
 * @return array<string, mixed>
 */
function wp_mem_document_build_payload( $post ) {
	$can_edit        = wp_mem_document_can_edit( $post );
	$can_native_edit = $can_edit && current_user_can( 'edit_post', $post->ID );

	$edit_url        = '';
	$native_edit_url = '';
	if ( $can_native_edit ) {
		$edit_url = add_query_arg(
			array(
				'post'         => (int) $post->ID,
				'action'       => 'edit',
				'wp_mem_embed' => '1',
			),
			admin_url( 'post.php' )
		);
		$native_edit_url = add_query_arg(
			array(
				'post'   => (int) $post->ID,
				'action' => 'edit',
			),
			admin_url( 'post.php' )
		);
	}

	$owner       = 'page' === $post->post_type && ! wp_mem_permissions_record_db_id( $post ) ? wp_mem_page_owner( $post ) : null;
	$author_name = $owner['ownerName'] ?? '';
	if ( null === $owner && ! empty( $post->post_author ) ) {
		$author = get_userdata( (int) $post->post_author );
		if ( $author && ! empty( $author->display_name ) ) {
			$author_name = wp_strip_all_tags( (string) $author->display_name );
		}
	}

	$modified_gmt       = ! empty( $post->post_modified_gmt ) && '0000-00-00 00:00:00' !== $post->post_modified_gmt
		? $post->post_modified_gmt
		: $post->post_modified;
	$modified_timestamp = $modified_gmt ? strtotime( $modified_gmt . ' UTC' ) : false;
	$modified_formatted = $modified_timestamp
		? wp_date( get_option( 'date_format' ), $modified_timestamp )
		: '';

	$parent_id = 0;
	if ( 'page' === $post->post_type && ! empty( $post->post_parent ) ) {
		$parent_post = wp_mem_document_get_page( (int) $post->post_parent );
		if ( null !== $parent_post && 'page' === $parent_post->post_type && wp_mem_document_can_read( $parent_post ) ) {
			$parent_id = (int) $parent_post->ID;
		}
	}

	$permalink = '';
	if ( 'publish' === $post->post_status || $can_edit ) {
		$permalink = (string) get_permalink( $post );
	}

	$children      = wp_mem_document_get_children( $post );
	$related_pages = wp_mem_document_get_related_pages( $post, $children );
	$rendered_doc  = wp_mem_document_render_with_previews( $post );
	$wiki_context  = 'page' === $post->post_type && class_exists( 'WP_Mem_Feature_38_Wiki' )
		? WP_Mem_Feature_38_Wiki::get_page_review_context( $post, 0, $rendered_doc['html'] )
		: null;

	$payload = array(
		'id'                => (int) $post->ID,
		'postType'          => $post->post_type,
		'title'             => wp_mem_document_safe_title( $post ),
		'canEdit'           => $can_edit,
		'canNativeEdit'     => $can_native_edit,
		'canDelete'         => current_user_can( 'delete_post', $post->ID ),
		'html'              => $rendered_doc['html'],
		'pdfPreviews'       => $rendered_doc['pdfPreviews'],
		'editUrl'           => $edit_url,
		'nativeEditUrl'     => $native_edit_url,
		'permalink'         => $permalink,
		'ancestors'         => wp_mem_document_get_ancestors( $post ),
		'children'          => $children,
		'relatedPages'      => $related_pages,
		'wiki'              => $wiki_context,
		'parentId'          => $parent_id,
		'status'            => (string) $post->post_status,
		'statusLabel'       => wp_mem_document_status_label( (string) $post->post_status, $post ),
		'passwordProtected' => ! empty( $post->post_password ),
		'modified'          => $modified_gmt ? (string) $modified_gmt : '',
		'modifiedFormatted' => $modified_formatted,
		'authorName'        => $author_name,
	);

	if ( function_exists( 'wp_mem_document_visibility' ) && in_array( $post->post_type, array( 'page', 'post' ), true ) && ! wp_mem_permissions_record_db_id( $post ) ) {
		$payload['visibility'] = wp_mem_document_visibility( $post );
	}

	if ( null !== $owner ) {
		$payload += $owner;
		$payload['canReassignOwner'] = $can_native_edit && wp_mem_can_assign_page_author( $post );
	}

	// A missing optional tree module cannot establish that the draft is unshared.
	if ( function_exists( 'wp_mem_tree_page_has_other_grants' ) ) {
		$payload['hasShares'] = wp_mem_tree_page_has_other_grants( $post, (int) $post->post_author );
	}

	// Provide raw plain/block source only to authorized editors who need fallback editing.
	if ( $can_edit && ! $can_native_edit ) {
		$payload['rawContent'] = (string) $post->post_content;
	}

	return $payload;
}

/**
 * Register wp-mem/v1 document REST API routes.
 *
 * @return void
 */
function wp_mem_document_register_routes() {
	$document_type = array(
		'type'    => 'string',
		'enum'    => array( 'page', 'post' ),
		'default' => 'page',
	);
	register_rest_route(
		'wp-mem/v1',
		'/document/new',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_document_rest_new',
			'permission_callback' => 'wp_mem_document_rest_can_create',
			'args'                => array(
				'postType' => $document_type,
				'parent'   => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/document',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_document_rest_create',
			'permission_callback' => 'wp_mem_document_rest_can_create',
			'args'                => array(
				'postType' => $document_type,
				'title'    => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'content'  => array(
					'type'    => 'string',
					'default' => '',
				),
				'parentId' => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'status'        => array(
					'type'              => 'string',
					'default'           => 'draft',
					'sanitize_callback' => 'sanitize_key',
				),
				'initialAccess' => array(
					'default' => 'inherit',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/document/(?P<id>\d+)',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_document_rest_get',
				'permission_callback' => 'wp_mem_document_rest_auth_check',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_document_rest_update',
				'permission_callback' => 'wp_mem_document_rest_auth_check',
				'args'                => array(
					'id'      => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'title'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'content' => array(
						'type' => 'string',
					),
					'status'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			),
		)
	);
}

/**
 * REST permission check for signed-in workspace readers.
 *
 * Per-object read/edit permissions are enforced inside each endpoint handler.
 *
 * @return bool|WP_Error
 */
function wp_mem_document_rest_auth_check() {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_document_unauthorized',
			__( 'Authentication required.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	return true;
}

/**
 * Check the selected post type's native creation capability.
 *
 * @param WP_REST_Request $request REST request.
 * @return bool|WP_Error
 */
function wp_mem_document_rest_can_create( WP_REST_Request $request ) {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_document_unauthorized',
			__( 'Authentication required.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	$type = get_post_type_object( $request['postType'] );
	if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to create this type of content.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Handle GET /wp-mem/v1/document/{id}.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_document_rest_get( WP_REST_Request $request ) {
	$page_id = absint( $request['id'] );
	$post    = wp_mem_document_get_page( $page_id );

	if ( null === $post ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( wp_mem_document_is_password_locked( $post ) ) {
		return new WP_Error(
			'wp_mem_document_protected',
			__( 'This page is password protected.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( ! wp_mem_document_can_read( $post ) ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return rest_ensure_response( wp_mem_document_build_payload( $post ) );
}

/**
 * Handle GET /wp-mem/v1/document/new.
 *
 * Returns the core WordPress creation URL scoped for workspace embedding.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response
 */
function wp_mem_document_rest_new( WP_REST_Request $request ) {
	$post_type = $request['postType'];
	$parent_id = 'page' === $post_type ? absint( $request['parent'] ) : 0;
	$ancestors = array();
	$valid_parent_id = 0;

	if ( $parent_id > 0 ) {
		$parent_post = wp_mem_document_get_page( $parent_id );
		if ( null !== $parent_post && 'page' === $parent_post->post_type && wp_mem_document_can_read( $parent_post ) ) {
			$valid_parent_id = (int) $parent_post->ID;
			$ancestors       = wp_mem_document_get_ancestors( $parent_post );
			$ancestors[]     = array(
				'id'    => (int) $parent_post->ID,
				'title' => wp_mem_document_safe_title( $parent_post ),
			);
		}
	}

	$embed_args = array(
		'post_type'    => $post_type,
		'wp_mem_embed' => '1',
	);
	if ( $valid_parent_id > 0 ) {
		$embed_args['wp_mem_parent'] = $valid_parent_id;
	}

	$edit_url = add_query_arg( $embed_args, admin_url( 'post-new.php' ) );
	$native_edit_url = add_query_arg(
		array( 'post_type' => $post_type ),
		admin_url( 'post-new.php' )
	);

	$payload = array(
		'canCreate'     => true,
		'postType'      => $post_type,
		'parentId'      => $valid_parent_id,
		'ancestors'     => $ancestors,
		'editUrl'       => $edit_url,
		'nativeEditUrl' => $native_edit_url,
	);
	if ( 'page' === $post_type && function_exists( 'wp_mem_initial_access_preview_for_parent' ) ) {
		$payload['initialAccessPreview'] = wp_mem_initial_access_preview_for_parent( $valid_parent_id, (int) get_current_user_id(), false );
	}

	return rest_ensure_response( $payload );
}

/**
 * Handle POST /wp-mem/v1/document (create a new draft/page via REST).
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_document_rest_create( WP_REST_Request $request ) {
	$type      = get_post_type_object( $request['postType'] );
	$title     = sanitize_text_field( (string) $request->get_param( 'title' ) );
	$content   = (string) $request->get_param( 'content' );
	$parent_id = 'page' === $type->name ? absint( $request->get_param( 'parentId' ) ) : 0;
	$status    = sanitize_key( (string) $request->get_param( 'status' ) );

	$allowed_statuses = array( 'draft', 'pending' );
	if ( current_user_can( $type->cap->publish_posts ) ) {
		$allowed_statuses[] = 'publish';
		$allowed_statuses[] = 'private';
	}
	if ( ! in_array( $status, $allowed_statuses, true ) ) {
		$status = 'draft';
	}

	$valid_parent_id = 0;
	if ( $parent_id > 0 ) {
		$parent_post = wp_mem_document_get_page( $parent_id );
		if ( null !== $parent_post && 'page' === $parent_post->post_type && wp_mem_document_can_read( $parent_post ) ) {
			$valid_parent_id = (int) $parent_post->ID;
		}
	}

	$raw_initial_access = $request->get_param( 'initialAccess' );
	$initial_access     = function_exists( 'wp_mem_initial_access_normalize_choice' )
		? wp_mem_initial_access_normalize_choice( $raw_initial_access )
		: 'inherit';
	if ( '' === $initial_access ) {
		return new WP_Error(
			'wp_mem_invalid_initial_access',
			__( 'initialAccess must be inherit or private.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$insert_args = wp_slash(
		array(
			'post_type'    => $type->name,
			'post_status'  => $status,
			'post_title'   => $title,
			'post_content' => $content,
			'post_parent'  => $valid_parent_id,
		)
	);

	if ( 'page' === $type->name && function_exists( 'wp_mem_initial_access_with_create_override' ) ) {
		$post_id = wp_mem_initial_access_with_create_override(
			'private' === $initial_access,
			static fn() => wp_insert_post( $insert_args, true )
		);
	} else {
		$post_id = wp_insert_post( $insert_args, true );
	}

	if ( is_wp_error( $post_id ) ) {
		return new WP_Error(
			'wp_mem_document_create_failed',
			__( 'Could not create page.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$post = wp_mem_document_get_page( $post_id );
	if ( null === $post ) {
		return new WP_Error(
			'wp_mem_document_create_failed',
			__( 'Could not load newly created page.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$response = rest_ensure_response( wp_mem_document_build_payload( $post ) );
	$response->set_status( 201 );
	return $response;
}

/**
 * Handle POST/PUT/PATCH /wp-mem/v1/document/{id} for authorized editors.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_document_rest_update( WP_REST_Request $request ) {
	$page_id = absint( $request['id'] );
	$post    = wp_mem_document_get_page( $page_id );

	if ( null === $post || ! wp_mem_document_can_edit( $post ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to edit this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$update = array( 'ID' => (int) $post->ID );

	if ( null !== $request->get_param( 'title' ) ) {
		$update['post_title'] = sanitize_text_field( (string) $request->get_param( 'title' ) );
	}
	if ( null !== $request->get_param( 'content' ) ) {
		$update['post_content'] = (string) $request->get_param( 'content' );
	}
	if ( null !== $request->get_param( 'status' ) ) {
		// A page-scoped editing grant does not confer publishing rights.
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'wp_mem_document_forbidden', __( 'You cannot change visibility.', 'wp-mem' ), array( 'status' => 403 ) );
		}
		$type             = get_post_type_object( $post->post_type );
		$requested_status = sanitize_key( (string) $request->get_param( 'status' ) );
		$allowed_statuses = array( 'draft', 'pending' );
		if ( current_user_can( $type->cap->publish_posts ) ) {
			$allowed_statuses[] = 'publish';
			$allowed_statuses[] = 'private';
		}
		if ( in_array( $requested_status, $allowed_statuses, true ) ) {
			$update['post_status'] = $requested_status;
		}
	}

	$result = wp_update_post( wp_slash( $update ), true );
	if ( is_wp_error( $result ) ) {
		return new WP_Error(
			'wp_mem_document_update_failed',
			__( 'Could not save page changes.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	$updated = wp_mem_document_get_page( $page_id );
	if ( null === $updated ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	return rest_ensure_response( wp_mem_document_build_payload( $updated ) );
}

/**
 * Add wp-mem-embed body class only when rendering an embedded page editor.
 *
 * @param string $classes Space-separated admin body classes.
 * @return string
 */
function wp_mem_document_embed_body_class( $classes ) {
	if ( ! wp_mem_document_is_embed_request() ) {
		return $classes;
	}
	return trim( (string) $classes . ' wp-mem-embed' );
}

/**
 * Preserve wp_mem_embed=1 across classic editor redirects for workspace documents.
 *
 * @param string $location Redirect URL.
 * @param int    $post_id  Saved post ID.
 * @return string
 */
function wp_mem_document_preserve_embed_redirect( $location, $post_id ) {
	$post = wp_mem_document_get_page( $post_id );
	if ( null === $post ) {
		return $location;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirect preservation only; save already nonce-verified by core.
	$from_request = isset( $_REQUEST['wp_mem_embed'] ) && '1' === sanitize_key( wp_unslash( $_REQUEST['wp_mem_embed'] ) );
	$referer      = function_exists( 'wp_get_referer' ) ? (string) wp_get_referer() : '';
	$from_referer = false !== strpos( $referer, 'wp_mem_embed=1' );

	if ( $from_request || $from_referer ) {
		return add_query_arg( 'wp_mem_embed', '1', $location );
	}

	return $location;
}

/**
 * Enqueue embedded editor styling and parent-bridge script on wp_mem_embed=1 page editor screens.
 *
 * @return void
 */
function wp_mem_document_enqueue_embed_assets() {
	if ( ! wp_mem_document_is_embed_request() ) {
		return;
	}

	$css = <<<'CSS'
html.wp-toolbar:has(body.wp-mem-embed) {
	padding-top: 0 !important;
}
body.wp-mem-embed {
	background: #ffffff;
}
body.wp-mem-embed #wpadminbar,
body.wp-mem-embed #adminmenumain,
body.wp-mem-embed #adminmenuback,
body.wp-mem-embed #adminmenuwrap,
body.wp-mem-embed #wpfooter,
body.wp-mem-embed #screen-meta,
body.wp-mem-embed #screen-meta-links,
body.wp-mem-embed .edit-post-fullscreen-mode-close,
body.wp-mem-embed .edit-site-hub__back-button {
	display: none !important;
}
body.wp-mem-embed #wpcontent,
body.wp-mem-embed #wpbody,
body.wp-mem-embed #wpbody-content {
	margin-left: 0 !important;
	padding-top: 0 !important;
	padding-bottom: 0 !important;
}
body.wp-mem-embed .interface-interface-skeleton {
	top: 0 !important;
	left: 0 !important;
}
body.wp-mem-embed .editor-post-publish-panel {
	top: 0;
}
body.wp-mem-embed .edit-post-header,
body.wp-mem-embed .editor-header {
	border-bottom-color: #e6e6e4;
}
CSS;

	wp_register_style( 'wp-mem-document-embed', false, array(), wp_mem_version() );
	wp_enqueue_style( 'wp-mem-document-embed' );
	wp_add_inline_style( 'wp-mem-document-embed', $css );

	$script_path = wp_mem_document_plugin_dir() . 'assets/admin/document-editor.js';
	$script_url  = wp_mem_document_plugin_url() . 'assets/admin/document-editor.js';
	$version     = file_exists( $script_path ) ? (string) filemtime( $script_path ) : wp_mem_version();
	$deps        = array();
	if ( function_exists( 'wp_mem_register_shared_helpers_script' ) && '' !== wp_mem_register_shared_helpers_script() ) {
		$deps[] = 'wp-mem-helpers';
	}

	wp_enqueue_script(
		'wp-mem-document-editor',
		$script_url,
		$deps,
		$version,
		true
	);

	global $pagenow;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only editor metadata.
	$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only optional parent hint validated below.
	$parent_id = isset( $_GET['wp_mem_parent'] ) ? absint( $_GET['wp_mem_parent'] ) : 0;
	if ( $parent_id > 0 ) {
		$screen = get_current_screen();
		$parent_post = wp_mem_document_get_page( $parent_id );
		if ( ! $screen || 'page' !== $screen->post_type || ! $parent_post || 'page' !== $parent_post->post_type || ! wp_mem_document_can_read( $parent_post ) ) {
			$parent_id = 0;
		}
	}

	$embed_config = array(
		'postId'   => $post_id,
		'isNew'    => 'post-new.php' === $pagenow,
		'parentId' => $parent_id,
	);

	wp_add_inline_script(
		'wp-mem-document-editor',
		'window.wpMemEmbedConfig = ' . wp_json_encode( $embed_config ) . ';',
		'before'
	);
}
