<?php
/**
 * Reliable workspace sign-in, safe local redirect handling, invitation context
 * preservation, and core account recovery hooks.
 *
 * Builds directly on WordPress core wp-login.php, username/email authentication,
 * lost-password email delivery, and reset key validation.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Query parameter names that carry sensitive credentials, reset keys, or
 * private invitation tokens and must never appear in agent-facing URLs.
 *
 * @return string[]
 */
function wp_mem_login_secret_param_names() {
	return array(
		'pwd',
		'pass1',
		'pass2',
		'password',
		'key',
		'rp_key',
		'wp_mem_invite',
		'wp_mem_share',
	);
}

/**
 * Validate and normalize allowed scoped invitation parameters.
 *
 * Only `wp_mem_invite`, `wp_mem_share`, and positive integer `wp_mem_page`
 * (when paired with a valid token) are retained. Unknown or malformed values
 * are dropped.
 *
 * @param array $input Raw query/input parameters.
 * @return array<string, string>
 */
function wp_mem_login_invitation_params( array $input ) {
	$token_key = '';
	$token     = '';

	foreach ( array( 'wp_mem_invite', 'wp_mem_share' ) as $candidate ) {
		if ( ! isset( $input[ $candidate ] ) || ! is_string( $input[ $candidate ] ) ) {
			continue;
		}
		$value = trim( $input[ $candidate ] );
		if ( preg_match( '/^[A-Za-z0-9_-]{8,128}$/D', $value ) ) {
			$token_key = $candidate;
			$token     = $value;
			break;
		}
	}

	if ( '' === $token_key ) {
		return array();
	}

	$params = array();
	if ( isset( $input['wp_mem_page'] ) && ( is_int( $input['wp_mem_page'] ) || is_string( $input['wp_mem_page'] ) ) ) {
		$raw_page = is_int( $input['wp_mem_page'] ) ? (string) $input['wp_mem_page'] : trim( $input['wp_mem_page'] );
		if ( preg_match( '/^[1-9][0-9]*$/D', $raw_page ) ) {
			$params['wp_mem_page'] = $raw_page;
		}
	}

	$params[ $token_key ] = $token;
	return $params;
}

/**
 * Validate and normalize safe, non-secret discussion link parameters so away recipients
 * following an email link land directly on the authorized source thread after sign-in (#69).
 *
 * Requires valid positive integer `wp_mem_page`, `wp_mem_scope` ('comment' or 'note'),
 * and `wp_mem_thread` (plus optional `wp_mem_message`). Drops unknown or malformed values.
 *
 * @param array $input Raw query/input parameters.
 * @return array<string, string>
 */
function wp_mem_login_discussion_params( array $input ) {
	$raw_page = $input['wp_mem_page'] ?? '';
	if ( is_int( $raw_page ) ) {
		$raw_page = (string) $raw_page;
	}
	if ( ! is_string( $raw_page ) || ! preg_match( '/^[1-9][0-9]*$/D', trim( $raw_page ) ) ) {
		return array();
	}

	$raw_scope = $input['wp_mem_scope'] ?? '';
	if ( ! is_string( $raw_scope ) ) {
		return array();
	}
	$scope = strtolower( trim( $raw_scope ) );
	if ( ! in_array( $scope, array( 'comment', 'note' ), true ) ) {
		return array();
	}

	$raw_thread = $input['wp_mem_thread'] ?? '';
	if ( is_int( $raw_thread ) ) {
		$raw_thread = (string) $raw_thread;
	}
	if ( ! is_string( $raw_thread ) ) {
		return array();
	}
	$thread = trim( $raw_thread );
	if ( 'comment' === $scope ) {
		if ( ! preg_match( '/^(?:comment-|c-)?([1-9][0-9]*)$/D', $thread, $m ) ) {
			return array();
		}
		$thread = $m[1];
	} elseif ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $thread ) ) {
		return array();
	}

	$params = array(
		'wp_mem_page'   => trim( $raw_page ),
		'wp_mem_scope'  => $scope,
		'wp_mem_thread' => $thread,
	);

	$raw_message = $input['wp_mem_message'] ?? '';
	if ( is_int( $raw_message ) ) {
		$raw_message = (string) $raw_message;
	}
	if ( is_string( $raw_message ) ) {
		$message = trim( $raw_message );
		if ( '' !== $message ) {
			if ( 'comment' === $scope && preg_match( '/^(?:comment-|c-)?([1-9][0-9]*)$/D', $message, $m ) ) {
				$params['wp_mem_message'] = $m[1];
			} elseif ( 'note' === $scope && preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $message ) ) {
				$params['wp_mem_message'] = $message;
			}
		}
	}

	return $params;
}

/**
 * Append query arguments to a URL without depending on WordPress bootstrap.
 *
 * @param array<string, string> $args Query parameters.
 * @param string                $url  Base URL.
 * @return string
 */
function wp_mem_login_add_query_args( array $args, $url ) {
	if ( empty( $args ) ) {
		return (string) $url;
	}
	if ( function_exists( 'add_query_arg' ) ) {
		$encoded = array();
		foreach ( $args as $key => $value ) {
			$encoded[ $key ] = rawurlencode( (string) $value );
		}
		return (string) add_query_arg( $encoded, $url );
	}

	$base  = (string) $url;
	$parts = parse_url( $base );
	if ( ! is_array( $parts ) ) {
		return $base;
	}
	$query = array();
	if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
		parse_str( $parts['query'], $query );
	}
	foreach ( $args as $key => $value ) {
		$query[ $key ] = (string) $value;
	}
	$rebuilt = '';
	if ( isset( $parts['scheme'] ) ) {
		$rebuilt .= $parts['scheme'] . '://';
	}
	if ( isset( $parts['host'] ) ) {
		$rebuilt .= $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$rebuilt .= ':' . $parts['port'];
		}
	}
	$rebuilt .= $parts['path'] ?? '/';
	if ( ! empty( $query ) ) {
		$rebuilt .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}
	if ( isset( $parts['fragment'] ) && '' !== $parts['fragment'] ) {
		$rebuilt .= '#' . $parts['fragment'];
	}
	return $rebuilt;
}

/**
 * Build a local workspace destination URL preserving valid invitation parameters.
 *
 * @param array  $params   Raw query/input parameters (e.g. $_GET).
 * @param string $home_url Optional workspace base URL override.
 * @return string
 */
function wp_mem_login_workspace_destination( array $params = array(), $home_url = '' ) {
	if ( '' === $home_url ) {
		$home_url = function_exists( 'wp_mem_entry_workspace_url' )
			? wp_mem_entry_workspace_url()
			: ( function_exists( 'home_url' ) ? home_url( '/' ) : '/' );
	}

	$clean = array();
	foreach ( array( 'wp_mem_page', 'wp_mem_invite', 'wp_mem_share', 'wp_mem_scope', 'wp_mem_thread', 'wp_mem_message' ) as $key ) {
		if ( isset( $params[ $key ] ) && ( is_string( $params[ $key ] ) || is_int( $params[ $key ] ) ) ) {
			$value         = is_string( $params[ $key ] ) && function_exists( 'wp_unslash' )
				? wp_unslash( $params[ $key ] )
				: $params[ $key ];
			$clean[ $key ] = $value;
		}
	}

	$allowed = wp_mem_login_invitation_params( $clean );
	if ( empty( $allowed ) ) {
		$allowed = wp_mem_login_discussion_params( $clean );
	}
	return empty( $allowed ) ? (string) $home_url : wp_mem_login_add_query_args( $allowed, $home_url );
}

/**
 * Normalize an origin + path prefix from a base URL (supports subdirectory installs).
 *
 * @param string $url Base URL.
 * @return array{scheme: string, host: string, port: int, path: string, origin: string}|null
 */
function wp_mem_login_parse_base( $url ) {
	if ( ! is_string( $url ) || '' === trim( $url ) ) {
		return null;
	}
	$parts = parse_url( trim( $url ) );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return null;
	}
	$scheme = strtolower( $parts['scheme'] );
	if ( 'http' !== $scheme && 'https' !== $scheme ) {
		return null;
	}
	$host   = strtolower( $parts['host'] );
	$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
	$path   = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
	$path   = '/' . ltrim( $path, '/' );
	$path   = rtrim( $path, '/' ) . '/';
	$origin = $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

	return array(
		'scheme' => $scheme,
		'host'   => $host,
		'port'   => $port,
		'path'   => $path,
		'origin' => $origin,
	);
}

/**
 * Canonical origin for a parsed site base. Redirect builders must use this
 * value so a supplied scheme never appears in an emitted URL.
 *
 * @param mixed $base Parsed base URL.
 * @return string
 */
function wp_mem_login_origin( $base ) {
	if ( ! is_array( $base ) || ! isset( $base['origin'] ) || ! is_string( $base['origin'] ) || '' === $base['origin'] ) {
		return '';
	}

	$origin = $base['origin'];
	$scheme = isset( $base['scheme'] ) ? strtolower( (string) $base['scheme'] ) : '';
	if ( 'https' === $scheme && str_starts_with( strtolower( $origin ), 'http://' ) ) {
		return '';
	}
	if ( '' !== $scheme && ! str_starts_with( strtolower( $origin ), $scheme . '://' ) ) {
		return '';
	}

	return $origin;
}

/**
 * Whether a parsed redirect URL belongs to a parsed site origin.
 *
 * Hosts must match. An explicit port must match the site port. On an HTTPS
 * site, an HTTP URL for the same host is accepted so the resolver can rebuild
 * it from the HTTPS site origin.
 *
 * @param array $parts Parsed candidate URL.
 * @param array $base  Parsed site base.
 * @return bool
 */
function wp_mem_login_redirect_matches_origin( array $parts, array $base ) {
	if ( empty( $parts['host'] ) ) {
		return true;
	}
	if ( empty( $base['host'] ) || strtolower( (string) $parts['host'] ) !== $base['host'] ) {
		return false;
	}

	$site_port = isset( $base['port'] ) ? (int) $base['port'] : 0;
	if ( isset( $parts['port'] ) ) {
		return (int) $parts['port'] === $site_port;
	}

	$site_scheme      = isset( $base['scheme'] ) ? strtolower( (string) $base['scheme'] ) : '';
	$candidate_scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : $site_scheme;
	$default_port     = 'https' === $candidate_scheme ? 443 : 80;
	if ( $default_port === $site_port ) {
		return true;
	}

	return 'https' === $site_scheme && 'http' === $candidate_scheme && 443 === $site_port;
}

/**
 * Determine whether a normalized path falls within an install path prefix on a
 * strict segment boundary (so `/notes` matches `/notes/` and `/notes/a`, never `/notes-evil/`).
 *
 * @param string $candidate_path Candidate URL path.
 * @param string $prefix_path    Normalized prefix ending in `/`.
 * @return bool
 */
function wp_mem_login_path_within_prefix( $candidate_path, $prefix_path ) {
	$candidate = '/' . ltrim( (string) $candidate_path, '/' );
	$prefix    = '/' . ltrim( rtrim( (string) $prefix_path, '/' ), '/' );
	if ( '/' === $prefix ) {
		return true;
	}
	return $candidate === $prefix || str_starts_with( $candidate, $prefix . '/' );
}

/**
 * Check whether a URL path contains dot-segment traversal (`..` or `.`) or backslashes.
 *
 * @param string $path Candidate path.
 * @return bool
 */
function wp_mem_login_has_path_traversal( $path ) {
	if ( str_contains( $path, '\\' ) ) {
		return true;
	}
	$decoded = rawurldecode( $path );
	if ( str_contains( $decoded, '\\' ) ) {
		return true;
	}
	foreach ( explode( '/', $decoded ) as $segment ) {
		if ( '.' === $segment || '..' === $segment ) {
			return true;
		}
	}
	return false;
}

/**
 * Check whether a query parameter list contains any credential/secret/invite parameter.
 *
 * @param array $query Parsed query parameters.
 * @param bool  $allow_invitation Whether wp_mem_invite/wp_mem_share are allowed.
 * @return bool
 */
function wp_mem_login_query_has_forbidden_secrets( array $query, $allow_invitation ) {
	$forbidden = array( 'pwd', 'pass1', 'pass2', 'password', 'key', 'rp_key' );
	if ( ! $allow_invitation ) {
		$forbidden[] = 'wp_mem_invite';
		$forbidden[] = 'wp_mem_share';
	}
	foreach ( array_keys( $query ) as $param ) {
		if ( in_array( strtolower( (string) $param ), $forbidden, true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Strip userinfo credentials and secret query parameters from a URL string.
 *
 * @param string $url              Candidate URL.
 * @param bool   $allow_invitation Whether wp_mem_invite/wp_mem_share are permitted.
 * @return string
 */
function wp_mem_login_strip_credentials( $url, $allow_invitation = false ) {
	if ( ! is_string( $url ) || '' === trim( $url ) ) {
		return '';
	}
	$parts = parse_url( trim( $url ) );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return '';
	}
	$scheme = strtolower( $parts['scheme'] );
	if ( 'http' !== $scheme && 'https' !== $scheme ) {
		return '';
	}

	$rebuilt = $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	$rebuilt .= $parts['path'] ?? '/';

	if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
		parse_str( $parts['query'], $query );
		$blocked = array( 'pwd', 'pass1', 'pass2', 'password', 'key', 'rp_key' );
		if ( ! $allow_invitation ) {
			$blocked[] = 'wp_mem_invite';
			$blocked[] = 'wp_mem_share';
		}
		foreach ( array_keys( $query ) as $name ) {
			if ( in_array( strtolower( (string) $name ), $blocked, true ) ) {
				unset( $query[ $name ] );
			}
		}
		if ( ! empty( $query ) ) {
			$rebuilt .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
	}

	return $rebuilt;
}

/**
 * Resolve and validate a sign-in destination against the site's local workspace
 * and native wp-admin URLs, supporting subdirectory installs and optional
 * scoped invitation parameters.
 *
 * @param array $context {
 *     @type string $destination     Optional requested surface: 'default', 'workspace', or 'native'.
 *     @type string $redirect        Optional candidate local URL or path.
 *     @type string $homeUrl         Workspace root URL (defaults to home_url( '/' )).
 *     @type string $adminUrl        Native admin base URL (defaults to admin_url()).
 *     @type string $siteUrl         WordPress install URL (defaults to site_url( '/' )).
 *     @type array  $params          Optional invitation parameters.
 *     @type bool   $allowInvitation Whether invitation tokens may be retained (false for MCP).
 *     @type string $fallback        Default surface when unspecified or rejected ('workspace' or 'native').
 * }
 * @return array{url: string, surface: string, valid: bool, reason: string, hasInvitation: bool, invitationType: string, pageId: int}
 */
function wp_mem_login_resolve_destination( array $context = array() ) {
	$home_url = isset( $context['homeUrl'] ) && is_string( $context['homeUrl'] ) && '' !== $context['homeUrl']
		? $context['homeUrl']
		: ( function_exists( 'wp_mem_entry_workspace_url' )
			? wp_mem_entry_workspace_url()
			: ( function_exists( 'home_url' ) ? home_url( '/' ) : 'http://127.0.0.1/' ) );

	$admin_url = isset( $context['adminUrl'] ) && is_string( $context['adminUrl'] ) && '' !== $context['adminUrl']
		? $context['adminUrl']
		: ( function_exists( 'admin_url' ) ? admin_url() : rtrim( $home_url, '/' ) . '/wp-admin/' );

	$site_url = isset( $context['siteUrl'] ) && is_string( $context['siteUrl'] ) && '' !== $context['siteUrl']
		? $context['siteUrl']
		: ( function_exists( 'site_url' ) ? site_url( '/' ) : $home_url );

	$fallback_surface = ( isset( $context['fallback'] ) && 'native' === $context['fallback'] ) ? 'native' : 'workspace';
	$allow_invitation = array_key_exists( 'allowInvitation', $context ) ? (bool) $context['allowInvitation'] : true;

	$home_base  = wp_mem_login_parse_base( $home_url );
	$admin_base = wp_mem_login_parse_base( $admin_url );
	$site_base  = wp_mem_login_parse_base( $site_url );

	$workspace_default = ( null !== $home_base )
		? wp_mem_login_origin( $home_base ) . $home_base['path']
		: rtrim( $home_url, '/' ) . '/';
	$native_default    = ( null !== $admin_base )
		? wp_mem_login_origin( $admin_base ) . rtrim( $admin_base['path'], '/' ) . '/index.php'
		: rtrim( $admin_url, '/' ) . '/index.php';
	$fallback_url      = 'native' === $fallback_surface ? $native_default : $workspace_default;

	$reject = static function ( $reason ) use ( $fallback_url, $fallback_surface ) {
		return array(
			'url'            => $fallback_url,
			'surface'        => $fallback_surface,
			'valid'          => false,
			'reason'         => $reason,
			'hasInvitation'  => false,
			'invitationType' => '',
			'pageId'         => 0,
		);
	};

	if ( null === $home_base || null === $admin_base ) {
		return $reject( 'invalid_site_url' );
	}

	$requested_destination = 'default';
	if ( array_key_exists( 'destination', $context ) && null !== $context['destination'] && '' !== $context['destination'] ) {
		if ( ! is_string( $context['destination'] ) ) {
			return $reject( 'invalid_destination' );
		}
		$requested_destination = strtolower( trim( $context['destination'] ) );
		if ( ! in_array( $requested_destination, array( 'default', 'workspace', 'native' ), true ) ) {
			return $reject( 'invalid_destination' );
		}
	}

	$has_redirect = array_key_exists( 'redirect', $context ) && null !== $context['redirect'] && '' !== $context['redirect'];
	if ( $has_redirect ) {
		if ( ! is_string( $context['redirect'] ) ) {
			return $reject( 'malformed_redirect' );
		}
		$raw_redirect = trim( $context['redirect'] );
		if ( '' === $raw_redirect || preg_match( '/[\x00-\x1F\x7F]/', $raw_redirect ) ) {
			return $reject( 'malformed_redirect' );
		}
		if ( str_starts_with( $raw_redirect, '//' ) ) {
			return $reject( 'off_site_redirect' );
		}

		$parts = parse_url( $raw_redirect );
		if ( ! is_array( $parts ) ) {
			return $reject( 'malformed_redirect' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $reject( 'credentials_not_allowed' );
		}
		if ( isset( $parts['scheme'] ) ) {
			$scheme = strtolower( $parts['scheme'] );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return $reject( 'invalid_scheme' );
			}
			if ( empty( $parts['host'] ) ) {
				return $reject( 'malformed_redirect' );
			}
		} elseif ( ! empty( $parts['host'] ) || isset( $parts['port'] ) ) {
			return $reject( 'malformed_redirect' );
		}

		$path = $parts['path'] ?? '/';
		if ( '' === $path ) {
			$path = '/';
		}
		if ( ! str_starts_with( $path, '/' ) ) {
			return $reject( 'malformed_redirect' );
		}
		if ( wp_mem_login_has_path_traversal( $path ) ) {
			return $reject( 'outside_install_path' );
		}

		// Reject login loops (wp-login.php is never a valid post-login destination).
		$trimmed_path = rtrim( strtolower( $path ), '/' );
		if ( str_ends_with( $trimmed_path, '/wp-login.php' ) || 'wp-login.php' === ltrim( $trimmed_path, '/' ) ) {
			return $reject( 'login_loop' );
		}

		$matches_origin = static function ( array $base ) use ( $parts ) {
			return wp_mem_login_redirect_matches_origin( $parts, $base );
		};

		$is_native    = $matches_origin( $admin_base ) && wp_mem_login_path_within_prefix( $path, $admin_base['path'] );
		$is_workspace = $matches_origin( $home_base ) && wp_mem_login_path_within_prefix( $path, $home_base['path'] );

		if ( ! $is_native && ! $is_workspace ) {
			$host_matches_any = empty( $parts['host'] )
				|| $matches_origin( $home_base )
				|| $matches_origin( $admin_base )
				|| ( null !== $site_base && $matches_origin( $site_base ) );
			return $reject( $host_matches_any ? 'outside_install_path' : 'off_site_redirect' );
		}

		$surface = $is_native ? 'native' : 'workspace';
		if ( 'workspace' === $requested_destination && 'native' === $surface ) {
			return $reject( 'destination_mismatch' );
		}
		if ( 'native' === $requested_destination && 'workspace' === $surface ) {
			return $reject( 'destination_mismatch' );
		}

		$base  = 'native' === $surface ? $admin_base : $home_base;
		$query = array();
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			parse_str( $parts['query'], $query );
		}

		if ( wp_mem_login_query_has_forbidden_secrets( $query, $allow_invitation ) ) {
			return $reject( 'credentials_not_allowed' );
		}

		$invitation      = array();
		$invitation_type = '';
		$page_id         = 0;

		if ( 'workspace' === $surface ) {
			$is_workspace_root = rtrim( $path, '/' ) . '/' === $home_base['path'];
			$has_invite_keys   = isset( $query['wp_mem_invite'] ) || isset( $query['wp_mem_share'] ) || isset( $query['wp_mem_page'] )
				|| isset( $query['wp_mem_scope'] ) || isset( $query['wp_mem_thread'] ) || isset( $query['wp_mem_message'] );
			if ( $is_workspace_root && $has_invite_keys ) {
				$invitation = $allow_invitation ? wp_mem_login_invitation_params( $query ) : array();
				if ( ! empty( $invitation ) ) {
					$query = $invitation;
					if ( isset( $invitation['wp_mem_invite'] ) ) {
						$invitation_type = 'invite';
					} elseif ( isset( $invitation['wp_mem_share'] ) ) {
						$invitation_type = 'share';
					}
					$page_id = isset( $invitation['wp_mem_page'] ) ? (int) $invitation['wp_mem_page'] : 0;
				} else {
					$discussion = wp_mem_login_discussion_params( $query );
					$query      = $discussion;
					$page_id    = isset( $discussion['wp_mem_page'] ) ? (int) $discussion['wp_mem_page'] : 0;
				}
			} elseif ( $has_invite_keys ) {
				unset( $query['wp_mem_invite'], $query['wp_mem_share'], $query['wp_mem_page'], $query['wp_mem_scope'], $query['wp_mem_thread'], $query['wp_mem_message'] );
			}
		} else {
			unset( $query['wp_mem_invite'], $query['wp_mem_share'], $query['wp_mem_page'], $query['wp_mem_scope'], $query['wp_mem_thread'], $query['wp_mem_message'] );
		}

		$origin = wp_mem_login_origin( $base );
		if ( '' === $origin ) {
			return $reject( 'invalid_site_url' );
		}

		$resolved_url = $origin . $path;
		if ( ! empty( $query ) ) {
			$resolved_url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		if ( isset( $parts['fragment'] ) && '' !== $parts['fragment'] && ! preg_match( '/[\x00-\x1F\x7F]/', $parts['fragment'] ) ) {
			$resolved_url .= '#' . $parts['fragment'];
		}

		return array(
			'url'            => $resolved_url,
			'surface'        => $surface,
			'valid'          => true,
			'reason'         => '',
			'hasInvitation'  => ! empty( $invitation ),
			'invitationType' => $invitation_type,
			'pageId'         => $page_id,
		);
	}

	// No explicit redirect URL: derive local destination from surface and optional invitation params.
	$surface = 'default' === $requested_destination ? $fallback_surface : $requested_destination;
	if ( 'native' === $surface ) {
		return array(
			'url'            => $native_default,
			'surface'        => 'native',
			'valid'          => true,
			'reason'         => '',
			'hasInvitation'  => false,
			'invitationType' => '',
			'pageId'         => 0,
		);
	}

	$raw_params = isset( $context['params'] ) && is_array( $context['params'] ) ? $context['params'] : array();
	$invitation = $allow_invitation ? wp_mem_login_invitation_params( $raw_params ) : array();
	$url        = empty( $invitation ) ? $workspace_default : wp_mem_login_add_query_args( $invitation, $workspace_default );

	$invitation_type = '';
	if ( isset( $invitation['wp_mem_invite'] ) ) {
		$invitation_type = 'invite';
	} elseif ( isset( $invitation['wp_mem_share'] ) ) {
		$invitation_type = 'share';
	}

	return array(
		'url'            => $url,
		'surface'        => 'workspace',
		'valid'          => true,
		'reason'         => '',
		'hasInvitation'  => ! empty( $invitation ),
		'invitationType' => $invitation_type,
		'pageId'         => isset( $invitation['wp_mem_page'] ) ? (int) $invitation['wp_mem_page'] : 0,
	);
}

/**
 * Generate safe, credential-free login and recovery action URLs honoring
 * WordPress `login_url` and `lostpassword_url` filters and subdirectory installs.
 *
 * @param array $context {
 *     @type string        $destination     'default', 'workspace', or 'native'.
 *     @type string        $redirect        Optional candidate redirect URL.
 *     @type string        $homeUrl         Workspace root URL.
 *     @type string        $adminUrl        Native admin URL.
 *     @type string        $siteUrl         Site URL (for wp-login.php base).
 *     @type array         $params          Optional invitation parameters.
 *     @type bool          $allowInvitation Whether invitation params are allowed (default false for actions).
 *     @type string        $fallback        Fallback surface ('workspace' or 'native').
 *     @type callable|null $loginUrlBuilder Optional override for wp_login_url( $redirect ).
 *     @type callable|null $lostUrlBuilder  Optional override for wp_lostpassword_url( $redirect ).
 * }
 * @return array{valid: bool, reason: string, destination: array, loginUrl: string, recoveryUrl: string, workspaceUrl: string, nativeUrl: string}
 */
function wp_mem_login_build_actions( array $context = array() ) {
	$allow_invitation = array_key_exists( 'allowInvitation', $context ) ? (bool) $context['allowInvitation'] : false;
	$context['allowInvitation'] = $allow_invitation;

	$home_url = isset( $context['homeUrl'] ) && is_string( $context['homeUrl'] ) && '' !== $context['homeUrl']
		? $context['homeUrl']
		: ( function_exists( 'wp_mem_entry_workspace_url' )
			? wp_mem_entry_workspace_url()
			: ( function_exists( 'home_url' ) ? home_url( '/' ) : 'http://127.0.0.1/' ) );

	$admin_url = isset( $context['adminUrl'] ) && is_string( $context['adminUrl'] ) && '' !== $context['adminUrl']
		? $context['adminUrl']
		: ( function_exists( 'admin_url' ) ? admin_url() : rtrim( $home_url, '/' ) . '/wp-admin/' );

	$site_url = isset( $context['siteUrl'] ) && is_string( $context['siteUrl'] ) && '' !== $context['siteUrl']
		? $context['siteUrl']
		: ( function_exists( 'site_url' ) ? site_url( '/' ) : $home_url );

	$resolved = wp_mem_login_resolve_destination(
		$context + array(
			'homeUrl'  => $home_url,
			'adminUrl' => $admin_url,
			'siteUrl'  => $site_url,
		)
	);

	$login_builder = isset( $context['loginUrlBuilder'] ) && is_callable( $context['loginUrlBuilder'] )
		? $context['loginUrlBuilder']
		: null;
	$lost_builder  = isset( $context['lostUrlBuilder'] ) && is_callable( $context['lostUrlBuilder'] )
		? $context['lostUrlBuilder']
		: null;

	$dest_url = $resolved['url'];

	if ( $login_builder ) {
		$login_url = (string) $login_builder( $dest_url );
	} elseif ( function_exists( 'wp_login_url' ) ) {
		$login_url = (string) wp_login_url( $dest_url );
	} else {
		$base_login = rtrim( $site_url, '/' ) . '/wp-login.php';
		$login_url  = wp_mem_login_add_query_args( array( 'redirect_to' => $dest_url ), $base_login );
		if ( function_exists( 'apply_filters' ) ) {
			$login_url = (string) apply_filters( 'login_url', $login_url, $dest_url, false );
		}
	}

	if ( $lost_builder ) {
		$recovery_url = (string) $lost_builder( '' );
	} elseif ( function_exists( 'wp_lostpassword_url' ) ) {
		$recovery_url = (string) wp_lostpassword_url();
	} else {
		$recovery_url = rtrim( $site_url, '/' ) . '/wp-login.php?action=lostpassword';
		if ( function_exists( 'apply_filters' ) ) {
			$recovery_url = (string) apply_filters( 'lostpassword_url', $recovery_url, '' );
		}
	}

	$login_url    = wp_mem_login_strip_credentials( $login_url, $allow_invitation );
	$recovery_url = wp_mem_login_strip_credentials( $recovery_url, false );
	$home_base    = wp_mem_login_parse_base( $home_url );
	$admin_base   = wp_mem_login_parse_base( $admin_url );

	return array(
		'valid'        => $resolved['valid'],
		'reason'       => $resolved['reason'],
		'destination'  => array(
			'surface' => $resolved['surface'],
			'url'     => $resolved['url'],
		),
		'loginUrl'     => $login_url,
		'recoveryUrl'  => $recovery_url,
		'workspaceUrl' => ( null !== $home_base )
			? wp_mem_login_origin( $home_base ) . $home_base['path']
			: rtrim( $home_url, '/' ) . '/',
		'nativeUrl'    => ( null !== $admin_base )
			? wp_mem_login_origin( $admin_base ) . rtrim( $admin_base['path'], '/' ) . '/index.php'
			: rtrim( $admin_url, '/' ) . '/index.php',
	);
}

/**
 * Resolve a user's effective post-login surface ('workspace' or 'native') from
 * their personal opening preference ('default', 'workspace', 'native') and the
 * site default dashboard mode.
 *
 * @param mixed  $personal_preference Stored user preference ('default', 'workspace', 'native', or empty).
 * @param string $site_default        Site default mode ('workspace' or 'native').
 * @return string 'workspace' or 'native'.
 */
function wp_mem_login_resolve_user_mode( $personal_preference, $site_default = 'workspace' ) {
	if ( 'workspace' === $personal_preference || 'native' === $personal_preference ) {
		return $personal_preference;
	}
	return 'native' === $site_default ? 'native' : 'workspace';
}

/**
 * Pure helper for the `login_redirect` filter.
 *
 * Keeps existing standalone login behavior (empty hidden field on GET; user's
 * workspace/native preference on POST) while strictly validating any explicit
 * `redirect_to` against local workspace and wp-admin URLs.
 *
 * @param array $args {
 *     @type string $destination        Current filtered destination.
 *     @type string $requested          Raw requested redirect_to.
 *     @type bool   $authenticated      Whether `$user` is an authenticated WP_User.
 *     @type bool   $canRead            Whether the authenticated user can read.
 *     @type string $userMode           User's effective mode ('workspace' or 'native').
 *     @type string $personalPreference Optional personal opening preference ('default', 'workspace', 'native').
 *     @type string $siteDefault        Optional site default mode ('workspace' or 'native').
 *     @type string $homeUrl            Workspace root URL.
 *     @type string $adminUrl           Native admin URL.
 *     @type string $siteUrl            Site URL.
 * }
 * @return string
 */
function wp_mem_login_resolve_login_redirect( array $args ) {
	$destination   = isset( $args['destination'] ) && is_string( $args['destination'] ) ? $args['destination'] : '';
	$requested     = isset( $args['requested'] ) && is_string( $args['requested'] ) ? $args['requested'] : '';
	$authenticated = ! empty( $args['authenticated'] );
	$can_read      = ! empty( $args['canRead'] );
	if ( isset( $args['userMode'] ) && is_string( $args['userMode'] ) && '' !== $args['userMode'] ) {
		$user_mode = 'native' === $args['userMode'] ? 'native' : 'workspace';
	} else {
		$user_mode = wp_mem_login_resolve_user_mode(
			$args['personalPreference'] ?? 'default',
			isset( $args['siteDefault'] ) && is_string( $args['siteDefault'] ) ? $args['siteDefault'] : 'workspace'
		);
	}
	$home_url      = isset( $args['homeUrl'] ) && is_string( $args['homeUrl'] ) ? $args['homeUrl'] : '/';
	$admin_url     = isset( $args['adminUrl'] ) && is_string( $args['adminUrl'] ) ? $args['adminUrl'] : '/wp-admin/';
	$site_url      = isset( $args['siteUrl'] ) && is_string( $args['siteUrl'] ) ? $args['siteUrl'] : $home_url;

	if ( '' === trim( $requested ) ) {
		if ( '' !== $destination ) {
			$home_base = wp_mem_login_parse_base( $home_url );
			if ( null !== $home_base && 'https' === $home_base['scheme'] && str_starts_with( strtolower( $destination ), 'http://' ) ) {
				$resolved_destination = wp_mem_login_resolve_destination(
					array(
						'redirect'        => $destination,
						'homeUrl'         => $home_url,
						'adminUrl'        => $admin_url,
						'siteUrl'         => $site_url,
						'allowInvitation' => true,
						'fallback'        => ( $authenticated && $can_read && 'workspace' === $user_mode ) ? 'workspace' : 'native',
					)
				);
				return $resolved_destination['url'];
			}
			return $destination;
		}
		if ( ! $authenticated ) {
			return '';
		}
		$home_base  = wp_mem_login_parse_base( $home_url );
		$admin_base = wp_mem_login_parse_base( $admin_url );
		if ( $can_read && 'workspace' === $user_mode ) {
			return ( null !== $home_base )
				? wp_mem_login_origin( $home_base ) . $home_base['path']
				: rtrim( $home_url, '/' ) . '/';
		}
		return ( null !== $admin_base )
			? wp_mem_login_origin( $admin_base ) . rtrim( $admin_base['path'], '/' ) . '/index.php'
			: rtrim( $admin_url, '/' ) . '/index.php';
	}

	$fallback = ( $authenticated && $can_read && 'workspace' === $user_mode ) ? 'workspace' : 'native';
	$resolved = wp_mem_login_resolve_destination(
		array(
			'redirect'        => $requested,
			'homeUrl'         => $home_url,
			'adminUrl'        => $admin_url,
			'siteUrl'         => $site_url,
			'allowInvitation' => true,
			'fallback'        => $fallback,
		)
	);

	if ( $resolved['valid'] ) {
		return $resolved['url'];
	}

	// Never echo an untrusted/off-site redirect_to back into the login form on GET.
	if ( ! $authenticated ) {
		return '';
	}

	return $resolved['url'];
}

/**
 * Pure helper for the `login_url` filter on recovery/reset confirmation screens.
 *
 * Preserves a valid explicit local return destination (including scoped
 * invitation context). When no explicit return destination is present, leaves
 * the core login URL untouched so signing in uses the same destination
 * resolution as ordinary sign-in (honoring Site default, wp-mem workspace, and
 * WordPress admin opening preferences).
 *
 * @param array $args {
 *     @type string $loginUrl          Filtered base login URL.
 *     @type string $redirect          Redirect argument passed directly to wp_login_url().
 *     @type string $requestedRedirect Optional explicit redirect_to carried by the current screen.
 *     @type string $homeUrl           Workspace root URL.
 *     @type string $adminUrl          Native admin URL.
 *     @type string $siteUrl           Site URL.
 * }
 * @return string
 */
function wp_mem_login_resolve_screen_login_url( array $args ) {
	$login_url = isset( $args['loginUrl'] ) && is_string( $args['loginUrl'] ) ? $args['loginUrl'] : '';
	$redirect  = isset( $args['redirect'] ) && is_string( $args['redirect'] ) ? $args['redirect'] : '';
	if ( '' === $login_url || '' !== trim( $redirect ) ) {
		return $login_url;
	}

	$requested = isset( $args['requestedRedirect'] ) && is_string( $args['requestedRedirect'] )
		? trim( $args['requestedRedirect'] )
		: '';
	if ( '' === $requested ) {
		return $login_url;
	}

	$home_url  = isset( $args['homeUrl'] ) && is_string( $args['homeUrl'] ) ? $args['homeUrl'] : '/';
	$admin_url = isset( $args['adminUrl'] ) && is_string( $args['adminUrl'] ) ? $args['adminUrl'] : '/wp-admin/';
	$site_url  = isset( $args['siteUrl'] ) && is_string( $args['siteUrl'] ) ? $args['siteUrl'] : $home_url;

	$resolved = wp_mem_login_resolve_destination(
		array(
			'redirect'        => $requested,
			'homeUrl'         => $home_url,
			'adminUrl'        => $admin_url,
			'siteUrl'         => $site_url,
			'allowInvitation' => true,
		)
	);
	if ( ! $resolved['valid'] ) {
		return $login_url;
	}

	return wp_mem_login_add_query_args( array( 'redirect_to' => $resolved['url'] ), $login_url );
}

/**
 * Pure helper for the `lostpassword_redirect` filter.
 *
 * Wraps a valid local destination into `wp-login.php?checkemail=confirm&redirect_to=...`
 * so WordPress always shows the confirmation notice while preserving the safe
 * return target. Rejects off-site or malformed URLs by returning `''` (so core
 * defaults to `wp-login.php?checkemail=confirm`).
 *
 * @param array $args {
 *     @type string $requested Raw redirect_to passed to lostpassword.
 *     @type string $homeUrl   Workspace root URL.
 *     @type string $adminUrl  Native admin URL.
 *     @type string $siteUrl   Site URL.
 *     @type string $loginBase Base wp-login.php URL (optional).
 * }
 * @return string
 */
function wp_mem_login_lostpassword_redirect_value( array $args ) {
	$requested = isset( $args['requested'] ) && is_string( $args['requested'] ) ? trim( $args['requested'] ) : '';
	if ( '' === $requested ) {
		return '';
	}

	$home_url  = isset( $args['homeUrl'] ) && is_string( $args['homeUrl'] ) ? $args['homeUrl'] : '/';
	$admin_url = isset( $args['adminUrl'] ) && is_string( $args['adminUrl'] ) ? $args['adminUrl'] : '/wp-admin/';
	$site_url  = isset( $args['siteUrl'] ) && is_string( $args['siteUrl'] ) ? $args['siteUrl'] : $home_url;

	// If already pointing to local checkemail=confirm, validate any nested redirect_to.
	$parts     = parse_url( $requested );
	$site_base = wp_mem_login_parse_base( $site_url );
	if ( is_array( $parts ) && isset( $parts['path'] ) && str_ends_with( strtolower( rtrim( $parts['path'], '/' ) ), '/wp-login.php' ) ) {
		$same_origin = empty( $parts['host'] );
		if ( ! $same_origin && null !== $site_base ) {
			$same_origin = wp_mem_login_redirect_matches_origin( $parts, $site_base );
		}
		if ( ! $same_origin ) {
			return '';
		}
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}
		if ( isset( $query['checkemail'] ) && 'confirm' === $query['checkemail'] ) {
			$nested = isset( $query['redirect_to'] ) && is_string( $query['redirect_to'] ) ? $query['redirect_to'] : '';
			if ( '' === $nested ) {
				return '';
			}
			$requested = $nested;
		}
	}

	$resolved = wp_mem_login_resolve_destination(
		array(
			'redirect'        => $requested,
			'homeUrl'         => $home_url,
			'adminUrl'        => $admin_url,
			'siteUrl'         => $site_url,
			'allowInvitation' => true,
			'fallback'        => 'workspace',
		)
	);

	if ( ! $resolved['valid'] ) {
		return '';
	}

	$login_url = isset( $args['loginBase'] ) && is_string( $args['loginBase'] ) && '' !== $args['loginBase']
		? wp_mem_login_add_query_args( array( 'redirect_to' => $resolved['url'] ), $args['loginBase'] )
		: ( function_exists( 'wp_login_url' )
			? wp_login_url( $resolved['url'] )
			: wp_mem_login_add_query_args( array( 'redirect_to' => $resolved['url'] ), rtrim( $site_url, '/' ) . '/wp-login.php' ) );

	return wp_mem_login_add_query_args( array( 'checkemail' => 'confirm' ), $login_url );
}

/**
 * Return the discoverable password recovery URL honoring WordPress `lostpassword_url` filters.
 *
 * @param string $redirect Optional validated local redirect target.
 * @return string
 */
function wp_mem_login_recovery_url( $redirect = '' ) {
	if ( ! function_exists( 'wp_lostpassword_url' ) ) {
		return '';
	}
	return (string) wp_lostpassword_url( $redirect );
}

/**
 * Filter WordPress `login_redirect` at priority 20 (after `wp_mem_switch_login_redirect`)
 * to reject off-site/malformed redirects and preserve valid local workspace or
 * invitation destinations.
 *
 * @param string           $destination Current redirect destination.
 * @param string           $requested   Raw requested redirect_to parameter.
 * @param WP_User|WP_Error $user        Authenticated user or error object.
 * @return string
 */
function wp_mem_login_filter_redirect( $destination, $requested, $user ) {
	$authenticated = $user instanceof WP_User && $user->ID > 0;
	$can_read      = $authenticated && function_exists( 'user_can' ) && user_can( $user, 'read' );
	$user_mode     = $authenticated && function_exists( 'wp_mem_switch_get_mode' )
		? wp_mem_switch_get_mode( $user->ID )
		: 'workspace';

	return wp_mem_login_resolve_login_redirect(
		array(
			'destination'   => is_string( $destination ) ? $destination : '',
			'requested'     => is_string( $requested ) ? $requested : '',
			'authenticated' => $authenticated,
			'canRead'       => $can_read,
			'userMode'      => $user_mode,
			'homeUrl'       => function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' ),
			'adminUrl'      => function_exists( 'admin_url' ) ? admin_url() : '',
			'siteUrl'       => function_exists( 'site_url' ) ? site_url( '/' ) : home_url( '/' ),
		)
	);
}

/**
 * Preserve a validated local redirect destination on the wp-login.php
 * "Lost your password?" link so recovery stays tied to the workspace.
 *
 * @param string $html_link Default core HTML link.
 * @return string
 */
function wp_mem_login_filter_lost_password_link( $html_link ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-login.php redirect_to hint validated by wp_mem_login_resolve_destination().
	$raw = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
	if ( ! function_exists( 'wp_lostpassword_url' ) || '' === trim( $raw ) ) {
		return $html_link;
	}

	$resolved = wp_mem_login_resolve_destination(
		array(
			'redirect'        => $raw,
			'homeUrl'         => function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' ),
			'adminUrl'        => admin_url(),
			'siteUrl'         => site_url( '/' ),
			'allowInvitation' => true,
		)
	);
	if ( ! $resolved['valid'] ) {
		return $html_link;
	}

	return sprintf(
		'<a class="wp-login-lost-password" href="%s">%s</a>',
		esc_url( wp_lostpassword_url( $resolved['url'] ) ),
		esc_html__( 'Lost your password?', 'wp-mem' )
	);
}

/**
 * Filter `lostpassword_redirect` so requesting a password reset always shows
 * the core confirmation screen while preserving a safe local return target.
 *
 * @param string $lostpassword_redirect Raw redirect_to value.
 * @return string
 */
function wp_mem_login_filter_lostpassword_redirect( $lostpassword_redirect ) {
	if ( ! is_string( $lostpassword_redirect ) || '' === trim( $lostpassword_redirect ) ) {
		return '';
	}

	return wp_mem_login_lostpassword_redirect_value(
		array(
			'requested' => $lostpassword_redirect,
			'homeUrl'   => function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' ),
			'adminUrl'  => admin_url(),
			'siteUrl'   => site_url( '/' ),
		)
	);
}

/**
 * Sanitize `$_REQUEST['redirect_to']` before WordPress processes a lostpassword POST
 * so off-site URLs never trigger an unexpected redirect away from confirmation.
 *
 * @return void
 */
function wp_mem_login_sanitize_lostpassword_request() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitizes wp-login.php lostpassword redirect_to before core processes the request.
	if ( ! isset( $_REQUEST['redirect_to'] ) || ! is_string( $_REQUEST['redirect_to'] ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitizes wp-login.php lostpassword redirect_to before core processes the request.
	$raw  = esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) );
	$safe = wp_mem_login_lostpassword_redirect_value(
		array(
			'requested' => $raw,
			'homeUrl'   => function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' ),
			'adminUrl'  => admin_url(),
			'siteUrl'   => site_url( '/' ),
		)
	);
	if ( '' === $safe ) {
		unset( $_REQUEST['redirect_to'], $_POST['redirect_to'], $_GET['redirect_to'] );
	} else {
		$_REQUEST['redirect_to'] = $safe;
	}
}

/**
 * Track the user whose password was just reset so the post-reset "Log in" link
 * can return them safely to the workspace.
 *
 * @param WP_User $user User whose password was reset.
 * @return void
 */
function wp_mem_login_record_password_reset( $user ) {
	if ( $user instanceof WP_User && $user->ID > 0 ) {
		$GLOBALS['wp_mem_login_reset_user_id'] = (int) $user->ID;
	}
}

/**
 * Carry an explicit safe local return destination on the core "Log in" link
 * rendered on password-reset confirmation, checkemail, and lostpassword screens.
 *
 * When no explicit return destination is present, leaves the login URL without
 * a forced redirect_to so signing in follows the user's ordinary opening
 * preference (Site default, wp-mem workspace, or WordPress admin).
 *
 * @param string $login_url    Filtered login URL.
 * @param string $redirect     Requested redirect argument passed to wp_login_url().
 * @param bool   $force_reauth Whether reauth was requested.
 * @return string
 */
function wp_mem_login_filter_login_url( $login_url, $redirect, $force_reauth ) {
	static $guard = false;
	if ( $guard || '' !== (string) $redirect ) {
		return $login_url;
	}

	$requested = '';
	if ( ! empty( $GLOBALS['wp_mem_login_reset_user_id'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-login.php return hint validated below.
		$requested = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
	} else {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-login.php screen state check.
		$checkemail = isset( $_GET['checkemail'] ) && is_string( $_GET['checkemail'] ) ? sanitize_key( wp_unslash( $_GET['checkemail'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-login.php screen state check.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'confirm' === $checkemail || in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-login.php return hint validated below.
			$requested = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';
		}
	}

	if ( '' === trim( $requested ) ) {
		return $login_url;
	}

	$guard = true;
	$url   = wp_mem_login_resolve_screen_login_url(
		array(
			'loginUrl'          => (string) $login_url,
			'redirect'          => (string) $redirect,
			'requestedRedirect' => $requested,
			'homeUrl'           => function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' ),
			'adminUrl'          => admin_url(),
			'siteUrl'           => site_url( '/' ),
		)
	);
	$guard = false;
	return $url;
}

/**
 * Render a discoverable password recovery action inside the workspace's
 * server-rendered footer and the account menu.
 *
 * @return void
 */
function wp_mem_login_render_recovery_link() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'read' ) ) {
		return;
	}
	$url = wp_mem_login_recovery_url();
	if ( '' === $url ) {
		return;
	}
	echo '<p class="wp-mem-recovery-action"><a data-wm-account-link="password" href="' . esc_url( $url ) . '">'
		. esc_html__( 'Reset password', 'wp-mem' )
		. '</a></p>';
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'login_redirect', 'wp_mem_login_filter_redirect', 20, 3 );
	add_filter( 'lost_password_html_link', 'wp_mem_login_filter_lost_password_link', 10, 1 );
	add_filter( 'lostpassword_redirect', 'wp_mem_login_filter_lostpassword_redirect', 10, 1 );
	add_filter( 'login_url', 'wp_mem_login_filter_login_url', 20, 3 );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'login_form_lostpassword', 'wp_mem_login_sanitize_lostpassword_request', 5 );
	add_action( 'login_form_retrievepassword', 'wp_mem_login_sanitize_lostpassword_request', 5 );
	add_action( 'after_password_reset', 'wp_mem_login_record_password_reset', 10, 1 );
	add_action( 'wp_mem_entry_switch_controls', 'wp_mem_login_render_recovery_link', 20 );
}
