<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_PWA_THEME_COLOR_LIGHT' ) ) {
	define( 'WP_MEM_PWA_THEME_COLOR_LIGHT', '#ffffff' );
}

if ( ! defined( 'WP_MEM_PWA_THEME_COLOR_DARK' ) ) {
	define( 'WP_MEM_PWA_THEME_COLOR_DARK', '#141517' );
}

function wp_mem_pwa_decode_site_name( string $raw_name ): string {
	$decoded = function_exists( 'wp_specialchars_decode' )
		? wp_specialchars_decode( $raw_name, ENT_QUOTES )
		: html_entity_decode( $raw_name, ENT_QUOTES, 'UTF-8' );
	$clean   = trim( (string) preg_replace( '/\s+/u', ' ', $decoded ) );
	return '' !== $clean ? $clean : 'wp-mem';
}

function wp_mem_pwa_short_name( string $name ): string {
	$clean = wp_mem_pwa_decode_site_name( $name );
	$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $clean, 'UTF-8' ) : strlen( $clean );
	if ( $len <= 15 ) {
		return $clean;
	}

	$slice = function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 15, 'UTF-8' ) : substr( $clean, 0, 15 );
	$space = function_exists( 'mb_strrpos' ) ? mb_strrpos( $slice, ' ', 0, 'UTF-8' ) : strrpos( $slice, ' ' );
	if ( false !== $space && $space >= 4 ) {
		$slice = function_exists( 'mb_substr' ) ? mb_substr( $slice, 0, $space, 'UTF-8' ) : substr( $slice, 0, $space );
	}
	$trimmed = preg_replace( '/^[\s\-_\x{2013}\x{2014}:,]+|[\s\-_\x{2013}\x{2014}:,]+$/u', '', $slice );
	return is_string( $trimmed ) && '' !== $trimmed ? $trimmed : 'wp-mem';
}

function wp_mem_pwa_normalize_home_url( string $home_url ): string {
	$clean = '' !== $home_url && function_exists( 'esc_url_raw' ) ? esc_url_raw( $home_url ) : trim( $home_url );
	if ( '' === $clean ) {
		return '/';
	}
	return rtrim( $clean, '/' ) . '/';
}

function wp_mem_pwa_manifest_url( string $home_url = '' ): string {
	$base = '' !== $home_url
		? wp_mem_pwa_normalize_home_url( $home_url )
		: ( function_exists( 'home_url' ) ? wp_mem_pwa_normalize_home_url( (string) home_url( '/' ) ) : '/' );
	if ( function_exists( 'add_query_arg' ) ) {
		return add_query_arg( 'wp_mem_manifest', '1', $base );
	}
	return $base . '?wp_mem_manifest=1';
}

function wp_mem_pwa_plugin_url( string $override = '' ): string {
	if ( '' !== $override ) {
		$base = function_exists( 'esc_url_raw' ) ? esc_url_raw( $override ) : trim( $override );
		return '' !== $base ? rtrim( $base, '/' ) . '/' : '';
	}
	if ( function_exists( 'wp_mem_entry_plugin_url' ) ) {
		$base = wp_mem_entry_plugin_url();
		return '' !== $base ? rtrim( $base, '/' ) . '/' : '';
	}
	if ( defined( 'WP_MEM_URL' ) && '' !== WP_MEM_URL ) {
		return rtrim( (string) WP_MEM_URL, '/' ) . '/';
	}
	return '';
}

function wp_mem_pwa_fallback_icon_url( int $size, string $plugin_url = '' ): string {
	$allowed = array( 180, 192, 512 );
	if ( ! in_array( $size, $allowed, true ) ) {
		$size = 192;
	}
	$base = wp_mem_pwa_plugin_url( $plugin_url );
	return $base . 'assets/icons/icon-' . $size . '.png';
}

function wp_mem_pwa_icon_mime_type( string $url ): string {
	$path = function_exists( 'wp_parse_url' )
		? (string) wp_parse_url( $url, PHP_URL_PATH )
		: (string) parse_url( $url, PHP_URL_PATH );
	$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
	return match ( $ext ) {
		'jpg', 'jpeg' => 'image/jpeg',
		'webp'        => 'image/webp',
		'gif'         => 'image/gif',
		'ico'         => 'image/x-icon',
		'svg'         => 'image/svg+xml',
		default       => 'image/png',
	};
}

/**
 * Build the public Web App Manifest payload without exposing any private workspace data.
 *
 * @param array<string, mixed> $context Optional overrides for isolated testing.
 * @return array<string, mixed>
 */
function wp_mem_pwa_build_manifest( array $context = array() ): array {
	$raw_site_name = array_key_exists( 'siteName', $context )
		? (string) $context['siteName']
		: ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name', 'display' ) : '' );
	$name          = wp_mem_pwa_decode_site_name( $raw_site_name );
	$short_name    = wp_mem_pwa_short_name( $name );

	$raw_home = array_key_exists( 'homeUrl', $context )
		? (string) $context['homeUrl']
		: ( function_exists( 'home_url' ) ? (string) home_url( '/' ) : '/' );
	$home_url = wp_mem_pwa_normalize_home_url( $raw_home );

	$plugin_url = array_key_exists( 'pluginUrl', $context )
		? (string) $context['pluginUrl']
		: '';

	$icon_192 = array_key_exists( 'siteIcon192', $context )
		? (string) $context['siteIcon192']
		: ( function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 192 ) : '' );
	$icon_512 = array_key_exists( 'siteIcon512', $context )
		? (string) $context['siteIcon512']
		: ( function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 512 ) : '' );

	if ( function_exists( 'esc_url_raw' ) ) {
		$icon_192 = '' !== $icon_192 ? esc_url_raw( $icon_192 ) : '';
		$icon_512 = '' !== $icon_512 ? esc_url_raw( $icon_512 ) : '';
	}

	$icons = array();
	if ( '' !== $icon_192 || '' !== $icon_512 ) {
		if ( '' !== $icon_192 ) {
			$icons[] = array(
				'src'     => $icon_192,
				'sizes'   => '192x192',
				'type'    => wp_mem_pwa_icon_mime_type( $icon_192 ),
				'purpose' => 'any',
			);
		}
		if ( '' !== $icon_512 ) {
			$icons[] = array(
				'src'     => $icon_512,
				'sizes'   => '512x512',
				'type'    => wp_mem_pwa_icon_mime_type( $icon_512 ),
				'purpose' => 'any',
			);
		}
	} else {
		foreach ( array( 180, 192, 512 ) as $size ) {
			$icons[] = array(
				'src'     => wp_mem_pwa_fallback_icon_url( $size, $plugin_url ),
				'sizes'   => $size . 'x' . $size,
				'type'    => 'image/png',
				'purpose' => 'any',
			);
		}
	}

	return array(
		'name'             => $name,
		'short_name'       => $short_name,
		'start_url'        => $home_url,
		'scope'            => $home_url,
		'display'          => 'standalone',
		'background_color' => WP_MEM_PWA_THEME_COLOR_LIGHT,
		'theme_color'      => WP_MEM_PWA_THEME_COLOR_LIGHT,
		'icons'            => $icons,
	);
}

function wp_mem_pwa_resolve_theme_color(
	string $appearance,
	bool $prefers_dark,
	bool $prefers_more_contrast = false,
	bool $high_contrast = false,
	bool $can_set_appearance = true
): string {
	if ( ! $can_set_appearance || $high_contrast || $prefers_more_contrast ) {
		return WP_MEM_PWA_THEME_COLOR_LIGHT;
	}
	$use_dark = 'dark' === $appearance || ( 'system' === $appearance && $prefers_dark );
	return $use_dark ? WP_MEM_PWA_THEME_COLOR_DARK : WP_MEM_PWA_THEME_COLOR_LIGHT;
}

/**
 * Register the public manifest query variable with WordPress.
 *
 * @return string[]
 */
function wp_mem_pwa_register_query_var( mixed $vars ): array {
	$list   = is_array( $vars ) ? $vars : array();
	$list[] = 'wp_mem_manifest';
	return $list;
}

/**
 * Determine whether the current request is asking for the public Web App Manifest.
 *
 * @param array<string, mixed>|null $query Optional query parameters for isolated testing.
 */
function wp_mem_pwa_is_manifest_request( ?array $query = null, ?string $method = null ): bool {
	if ( null === $method ) {
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ) {
			$method = function_exists( 'sanitize_text_field' ) && function_exists( 'wp_unslash' )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
				: '';
		} else {
			$method = 'GET';
		}
	}

	if ( ! in_array( strtoupper( $method ), array( 'GET', 'HEAD' ), true ) ) {
		return false;
	}

	if ( null !== $query ) {
		if ( ! isset( $query['wp_mem_manifest'] ) ) {
			return false;
		}
		$flag = $query['wp_mem_manifest'];
	} elseif ( function_exists( 'get_query_var' ) ) {
		$flag = get_query_var( 'wp_mem_manifest', '' );
	} else {
		return false;
	}

	return is_scalar( $flag ) && '1' === trim( (string) $flag );
}

/**
 * Collect escaped-ready metadata values for workspace and login head tags.
 *
 * @param array<string, mixed> $context Optional overrides for isolated testing.
 * @return array{manifest_url: string, app_title: string, theme_color: string, touch_icon_url: string}
 */
function wp_mem_pwa_head_tag_data( array $context = array() ): array {
	$raw_site_name = array_key_exists( 'siteName', $context )
		? (string) $context['siteName']
		: ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name', 'display' ) : '' );
	$app_title     = wp_mem_pwa_decode_site_name( $raw_site_name );

	$home_url     = array_key_exists( 'homeUrl', $context ) ? (string) $context['homeUrl'] : '';
	$manifest_url = wp_mem_pwa_manifest_url( $home_url );

	$has_site_icon = array_key_exists( 'hasSiteIcon', $context )
		? (bool) $context['hasSiteIcon']
		: ( function_exists( 'has_site_icon' ) && has_site_icon() );

	$plugin_url     = array_key_exists( 'pluginUrl', $context ) ? (string) $context['pluginUrl'] : '';
	$touch_icon_url = $has_site_icon ? '' : wp_mem_pwa_fallback_icon_url( 180, $plugin_url );

	return array(
		'manifest_url'   => $manifest_url,
		'app_title'      => $app_title,
		'theme_color'    => WP_MEM_PWA_THEME_COLOR_LIGHT,
		'touch_icon_url' => $touch_icon_url,
	);
}

/**
 * Print PWA manifest, iOS Home Screen, theme-color, and fallback apple-touch-icon head tags.
 *
 * @param array<string, mixed> $context Optional overrides for isolated testing.
 */
function wp_mem_pwa_render_head_tags( array $context = array() ): void {
	$data = wp_mem_pwa_head_tag_data( $context );

	echo '<link rel="manifest" href="' . esc_url( $data['manifest_url'] ) . '" crossorigin="use-credentials">' . "\n";
	echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
	echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
	echo '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
	echo '<meta name="apple-mobile-web-app-title" content="' . esc_attr( $data['app_title'] ) . '">' . "\n";
	echo '<meta name="theme-color" content="' . esc_attr( $data['theme_color'] ) . '">' . "\n";

	if ( '' !== $data['touch_icon_url'] ) {
		echo '<link rel="apple-touch-icon" sizes="180x180" href="' . esc_url( $data['touch_icon_url'] ) . '">' . "\n";
	}
}

function wp_mem_pwa_render_login_head(): void {
	wp_mem_pwa_render_head_tags();
}

function wp_mem_pwa_maybe_serve_manifest(): void {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}

	if ( ! wp_mem_pwa_is_manifest_request() ) {
		return;
	}

	$manifest = wp_mem_pwa_build_manifest();

	status_header( 200 );
	if ( ! headers_sent() ) {
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Cache-Control: no-cache' );
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] )
		? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
		: 'GET';
	if ( 'HEAD' !== $method ) {
		echo wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	exit;
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'query_vars', 'wp_mem_pwa_register_query_var' );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'template_redirect', 'wp_mem_pwa_maybe_serve_manifest', 0 );
	add_action( 'login_head', 'wp_mem_pwa_render_login_head' );
}
