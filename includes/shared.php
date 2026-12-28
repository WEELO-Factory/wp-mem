<?php
/**
 * Shared declarative definitions loaded from includes/workspace-manifest.json.
 *
 * Single source of truth consumed by PHP and bundled into JS by esbuild so
 * platform modifier keys, route patterns, layout selection rules, and help
 * topics stay in lockstep across runtimes.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_shared_manifest' ) ) {
	/**
	 * Load and cache the declarative PHP/JS workspace manifest.
	 *
	 * @return array<string, mixed>
	 */
	function wp_mem_shared_manifest(): array {
		static $manifest = null;

		if ( null === $manifest ) {
			$raw      = file_get_contents( __DIR__ . '/workspace-manifest.json' );
			$decoded  = is_string( $raw ) ? json_decode( $raw, true, 512, JSON_THROW_ON_ERROR ) : array();
			$manifest = is_array( $decoded ) ? $decoded : array();
		}

		return $manifest;
	}
}

if ( ! function_exists( 'wp_mem_shared_platform_mods' ) ) {
	/**
	 * Return platform modifier prefixes from the shared manifest.
	 *
	 * @param string $platform 'mac' or 'standard'.
	 * @return array{mod: string, shiftMod: string}
	 */
	function wp_mem_shared_platform_mods( string $platform = 'standard' ): array {
		$manifest = wp_mem_shared_manifest();
		$mods     = $manifest['platformMods'] ?? array();
		$key      = 'mac' === $platform ? 'mac' : 'standard';
		$entry    = is_array( $mods[ $key ] ?? null ) ? $mods[ $key ] : array();

		return array(
			'mod'      => (string) ( $entry['mod'] ?? 'Ctrl+' ),
			'shiftMod' => (string) ( $entry['shiftMod'] ?? 'Ctrl+Shift+' ),
		);
	}
}

if ( ! function_exists( 'wp_mem_shared_route_pattern' ) ) {
	/**
	 * Resolve a named route regex pattern from the shared manifest.
	 *
	 * @param string $name Pattern key in routes.patterns.
	 * @return string Raw regex pattern body without delimiters.
	 */
	function wp_mem_shared_route_pattern( string $name ): string {
		static $cache = array();

		if ( isset( $cache[ $name ] ) ) {
			return $cache[ $name ];
		}

		$manifest = wp_mem_shared_manifest();
		$routes   = $manifest['routes'] ?? array();
		$tokens   = is_array( $routes['tokens'] ?? null ) ? $routes['tokens'] : array();
		$patterns = is_array( $routes['patterns'] ?? null ) ? $routes['patterns'] : array();
		$template = (string) ( $patterns[ $name ] ?? '' );

		if ( '' === $template ) {
			return '';
		}

		$replacements = array();
		foreach ( $tokens as $token => $value ) {
			$replacements[ '{' . $token . '}' ] = (string) $value;
		}

		$cache[ $name ] = strtr( $template, $replacements );
		return $cache[ $name ];
	}
}

if ( ! function_exists( 'wp_mem_shared_route_regex' ) ) {
	/**
	 * Compile a named shared route pattern into a PCRE regex matching JS end-of-string semantics (/D).
	 *
	 * @param string $name Pattern key in routes.patterns.
	 * @return string Delimited PCRE regex.
	 */
	function wp_mem_shared_route_regex( string $name ): string {
		$pattern = wp_mem_shared_route_pattern( $name );
		return '~' . str_replace( '~', '\\~', $pattern ) . '~D';
	}
}

if ( ! function_exists( 'wp_mem_shared_normalize_layout' ) ) {
	/**
	 * Normalize a raw layout identifier against the shared layout rules, returning '' when unsupported.
	 *
	 * @param mixed $layout Raw layout value.
	 * @return string
	 */
	function wp_mem_shared_normalize_layout( $layout ): string {
		if ( ! is_string( $layout ) ) {
			return '';
		}

		$manifest  = wp_mem_shared_manifest();
		$rules     = is_array( $manifest['layouts'] ?? null ) ? $manifest['layouts'] : array();
		$aliases   = is_array( $rules['aliases'] ?? null ) ? $rules['aliases'] : array();
		$supported = is_array( $rules['supported'] ?? null ) ? $rules['supported'] : array();

		$normalized = strtolower( trim( $layout ) );
		if ( isset( $aliases[ $normalized ] ) ) {
			$normalized = (string) $aliases[ $normalized ];
		}

		return in_array( $normalized, $supported, true ) ? $normalized : '';
	}
}

if ( ! function_exists( 'wp_mem_shared_resolve_layout' ) ) {
	/**
	 * Resolve an effective database layout against available schema field types using shared rules.
	 *
	 * @param mixed               $layout Requested layout.
	 * @param array<int, mixed>   $types  List of schema field type strings.
	 * @return string
	 */
	function wp_mem_shared_resolve_layout( $layout, array $types = array() ): string {
		$manifest = wp_mem_shared_manifest();
		$rules    = is_array( $manifest['layouts'] ?? null ) ? $manifest['layouts'] : array();
		$default  = (string) ( $rules['default'] ?? 'table' );
		$requires = is_array( $rules['requiresFieldType'] ?? null ) ? $rules['requiresFieldType'] : array();

		$normalized = wp_mem_shared_normalize_layout( $layout );
		if ( '' === $normalized ) {
			return $default;
		}

		if ( isset( $requires[ $normalized ] ) ) {
			$required_type = strtolower( trim( (string) $requires[ $normalized ] ) );
			$normalized_types = array();
			foreach ( $types as $type ) {
				if ( is_string( $type ) ) {
					$normalized_types[] = strtolower( trim( $type ) );
				}
			}

			if ( ! in_array( $required_type, $normalized_types, true ) ) {
				return $default;
			}
		}

		return $normalized;
	}
}

if ( ! function_exists( 'wp_mem_shared_help_matches_condition' ) ) {
	/**
	 * Evaluate a declarative help manifest condition against resolved boolean flags.
	 *
	 * @param mixed               $when  Condition string ("flag" or "!flag"), list of conditions, or null.
	 * @param array<string, bool> $flags Resolved boolean flag map.
	 * @return bool
	 */
	function wp_mem_shared_help_matches_condition( $when, array $flags ): bool {
		if ( null === $when || '' === $when ) {
			return true;
		}

		$conditions = is_array( $when ) ? $when : array( $when );
		foreach ( $conditions as $condition ) {
			if ( ! is_string( $condition ) || '' === $condition ) {
				continue;
			}
			$negated = '!' === $condition[0];
			$key     = $negated ? substr( $condition, 1 ) : $condition;
			$value   = ! empty( $flags[ $key ] );
			if ( $negated ? $value : ! $value ) {
				return false;
			}
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_shared_help_resolve_string' ) ) {
	/**
	 * Resolve a declarative string or choose-block from the help manifest.
	 *
	 * @param mixed                 $spec         Raw string or choose spec.
	 * @param array<string, bool>   $flags        Resolved boolean flags.
	 * @param array<string, string> $replacements Template placeholder map.
	 * @return string
	 */
	function wp_mem_shared_help_resolve_string( $spec, array $flags, array $replacements ): string {
		if ( is_string( $spec ) ) {
			return strtr( $spec, $replacements );
		}

		if ( is_array( $spec ) && is_array( $spec['choose'] ?? null ) ) {
			foreach ( $spec['choose'] as $branch ) {
				if ( is_array( $branch ) && wp_mem_shared_help_matches_condition( $branch['when'] ?? null, $flags ) ) {
					return strtr( (string) ( $branch['value'] ?? '' ), $replacements );
				}
			}
		}

		return '';
	}
}

if ( ! function_exists( 'wp_mem_shared_help_resolve_list' ) ) {
	/**
	 * Resolve a declarative list of string entries or choose-blocks from the help manifest.
	 *
	 * @param array<int, mixed>     $entries      Declarative list entries.
	 * @param array<string, bool>   $flags        Resolved boolean flags.
	 * @param array<string, string> $replacements Template placeholder map.
	 * @return array<int, string>
	 */
	function wp_mem_shared_help_resolve_list( array $entries, array $flags, array $replacements ): array {
		$resolved = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( ! wp_mem_shared_help_matches_condition( $entry['when'] ?? null, $flags ) ) {
				continue;
			}

			if ( is_array( $entry['choose'] ?? null ) ) {
				foreach ( $entry['choose'] as $branch ) {
					if ( is_array( $branch ) && wp_mem_shared_help_matches_condition( $branch['when'] ?? null, $flags ) ) {
						foreach ( (array) ( $branch['items'] ?? array() ) as $item ) {
							$resolved[] = strtr( (string) $item, $replacements );
						}
						break;
					}
				}
				continue;
			}

			foreach ( (array) ( $entry['items'] ?? array() ) as $item ) {
				$resolved[] = strtr( (string) $item, $replacements );
			}
		}

		return $resolved;
	}
}

if ( ! function_exists( 'wp_mem_shared_build_help_topics' ) ) {
	/**
	 * Build role- and screen-aware workspace help topics from the shared manifest (#39, #416, #471).
	 *
	 * Mirrors buildHelpTopics() in src/admin/commands.mjs.
	 *
	 * @param array<string, mixed> $options Context options matching buildHelpTopics().
	 * @return array<int, array<string, mixed>>
	 */
	function wp_mem_shared_build_help_topics( array $options = array() ): array {
		$can_create         = ! empty( $options['canCreate'] );
		$can_create_post    = ! empty( $options['canCreatePost'] );
		$can_edit_pages      = array_key_exists( 'canEditPages', $options ) ? (bool) $options['canEditPages'] : $can_create;
		$can_set_appearance  = ! empty( $options['canSetAppearance'] );
		$has_accessible_wiki = ! empty( $options['hasAccessibleWiki'] );
		$modules            = is_array( $options['modules'] ?? null ) ? $options['modules'] : array();
		$platform           = array_key_exists( 'platform', $options )
			? ( 'mac' === (string) $options['platform'] ? 'mac' : 'standard' )
			: ( ! empty( $options['isMac'] ) ? 'mac' : 'standard' );
		$mods               = wp_mem_shared_platform_mods( $platform );
		$page_context       = is_array( $options['pageContext'] ?? null ) ? $options['pageContext'] : null;

		$has_page_context = null !== $page_context;
		$is_database      = $has_page_context && ( ! empty( $page_context['isDatabase'] ) || 'database' === ( $page_context['objectType'] ?? '' ) );
		$is_record        = $has_page_context && ! $is_database && ( ! empty( $page_context['isRecord'] ) || 'record' === ( $page_context['objectType'] ?? '' ) );
		$object_type      = ! $has_page_context
			? ''
			: ( $is_database
				? 'database'
				: ( $is_record
					? 'record'
					: ( 'post' === ( $page_context['objectType'] ?? '' ) ? 'post' : 'page' ) ) );
		$raw_mode         = $has_page_context ? (string) ( $page_context['mode'] ?? '' ) : '';
		$mode             = ! $has_page_context
			? ''
			: ( ( 'edit' === $raw_mode || 'create' === $raw_mode )
				? $raw_mode
				: ( $is_database ? 'view' : 'read' ) );

		$can_edit_current          = $has_page_context ? ! empty( $page_context['canEdit'] ) : $can_edit_pages;
		$can_create_record_current = $is_database
			? ( array_key_exists( 'canCreateRecord', $page_context ) ? (bool) $page_context['canCreateRecord'] : $can_edit_current )
			: false;
		$can_discuss_current       = $has_page_context ? ( ! $is_database && ! empty( $page_context['canDiscuss'] ) ) : $can_edit_pages;
		$can_share_current         = $has_page_context ? ! empty( $page_context['canShare'] ) : $can_edit_pages;

		$flags = array(
			'canCreate'              => $can_create,
			'canCreatePost'          => $can_create_post,
			'canEditPages'           => $can_edit_pages,
			'canSetAppearance'       => $can_set_appearance,
			'hasAccessibleWiki'      => $has_accessible_wiki,
			'hasDatabases'           => empty( $modules ) || in_array( 'databases', $modules, true ),
			'hasSharing'             => empty( $modules ) || in_array( 'sharing', $modules, true ),
			'hasTransfer'            => empty( $modules ) || in_array( 'transfer', $modules, true ),
			'hasPageContext'         => $has_page_context,
			'isDatabase'             => $is_database,
			'isRecord'               => $is_record,
			'isCreateMode'           => 'create' === $mode,
			'isEditMode'             => 'edit' === $mode,
			'canEditCurrent'         => $can_edit_current,
			'canCreateRecordCurrent' => $can_create_record_current,
			'canDiscussCurrent'      => $can_discuss_current,
			'canShareCurrent'        => $can_share_current,
			'canWorkWithPages'       => $can_create || $can_create_post || $can_edit_current,
			'canPublish'             => $can_create || $can_create_post || $can_edit_pages,
		);

		$manifest = wp_mem_shared_manifest();
		$help     = is_array( $manifest['help'] ?? null ) ? $manifest['help'] : array();
		$guidance = is_array( $help['guidance'] ?? null ) ? $help['guidance'] : array();

		$replacements = array(
			'{mod}'                    => $mods['mod'],
			'{shiftMod}'               => $mods['shiftMod'],
			'{objectType}'             => $object_type,
			'{createObjectType}'       => 'post' === $object_type ? 'post' : 'page',
			'{sharedPageGuidance}'     => (string) ( $guidance['sharedPage'] ?? '' ),
			'{databaseAccessGuidance}' => (string) ( $guidance['databaseAccess'] ?? '' ),
			'{noteGuidance}'           => (string) ( $guidance['note'] ?? '' ),
			'{taskGuidance}'           => (string) ( $guidance['task'] ?? '' ),
		);

		$topics = array();
		foreach ( (array) ( $help['topics'] ?? array() ) as $def ) {
			if ( ! is_array( $def ) ) {
				continue;
			}
			if ( ! wp_mem_shared_help_matches_condition( $def['when'] ?? null, $flags ) ) {
				continue;
			}

			$topic = array(
				'id'       => (string) ( $def['id'] ?? '' ),
				'title'    => wp_mem_shared_help_resolve_string( $def['title'] ?? '', $flags, $replacements ),
				'summary'  => wp_mem_shared_help_resolve_string( $def['summary'] ?? '', $flags, $replacements ),
				'keywords' => wp_mem_shared_help_resolve_list( (array) ( $def['keywords'] ?? array() ), $flags, $replacements ),
			);

			if ( isset( $def['steps'] ) && is_array( $def['steps'] ) ) {
				$topic['steps'] = wp_mem_shared_help_resolve_list( $def['steps'], $flags, $replacements );
			}

			if ( isset( $def['shortcuts'] ) && is_array( $def['shortcuts'] ) ) {
				$shortcuts = array();
				foreach ( $def['shortcuts'] as $shortcut ) {
					if ( ! is_array( $shortcut ) ) {
						continue;
					}
					if ( ! wp_mem_shared_help_matches_condition( $shortcut['when'] ?? null, $flags ) ) {
						continue;
					}
					$shortcuts[] = array(
						'keys'  => strtr( (string) ( $shortcut['keys'] ?? '' ), $replacements ),
						'label' => strtr( (string) ( $shortcut['label'] ?? '' ), $replacements ),
					);
				}
				$topic['shortcuts'] = $shortcuts;
			}

			$topics[] = $topic;
		}

		return $topics;
	}
}

if ( ! function_exists( 'wp_mem_url_is_valid_utf8' ) ) {
	/**
	 * Detect whether a candidate URL is valid UTF-8.
	 *
	 * Unicode whitespace stripping uses `/u` regular expressions, which fail on
	 * invalid byte sequences. Reject those inputs instead of skipping the checks.
	 *
	 * @param string $value Candidate string.
	 * @return bool
	 */
	function wp_mem_url_is_valid_utf8( $value ): bool {
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( $value, 'UTF-8' );
		}

		return 1 === preg_match( '//u', $value );
	}
}

if ( ! function_exists( 'wp_mem_url_has_control_chars' ) ) {
	/**
	 * Detect ASCII control characters, including DEL (0x7F), in a candidate URL.
	 *
	 * @param string $value Candidate string.
	 * @return bool
	 */
	function wp_mem_url_has_control_chars( $value ): bool {
		$length = strlen( $value );
		for ( $i = 0; $i < $length; $i++ ) {
			$code = ord( $value[ $i ] );
			if ( $code <= 0x1F || 0x7F === $code ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wp_mem_decode_url_entities' ) ) {
	/**
	 * Decode HTML entities in a URL until the value stabilizes.
	 *
	 * @param string $url Raw URL.
	 * @return string
	 */
	function wp_mem_decode_url_entities( $url ): string {
		$decoded = (string) $url;
		for ( $i = 0; $i < 3; $i++ ) {
			$next = html_entity_decode( $decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $next === $decoded ) {
				break;
			}
			$decoded = $next;
		}

		return $decoded;
	}
}

if ( ! function_exists( 'wp_mem_url_has_authority_prefix' ) ) {
	/**
	 * Detect protocol-relative or backslash authority prefixes.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	function wp_mem_url_has_authority_prefix( $url ): bool {
		return str_starts_with( $url, '//' )
			|| str_starts_with( $url, '/\\' )
			|| str_starts_with( $url, '\\/' )
			|| str_starts_with( $url, '\\' );
	}
}

if ( ! function_exists( 'wp_mem_extract_http_url_host' ) ) {
	/**
	 * Extract the raw HTTP(S) host from a URL without IDN punycode conversion.
	 *
	 * @param string $url Candidate URL.
	 * @return string
	 */
	function wp_mem_extract_http_url_host( $url ): string {
		$scheme_pos = stripos( $url, '://' );
		if ( false === $scheme_pos ) {
			return '';
		}

		$authority = substr( $url, $scheme_pos + 3 );
		$authority = preg_split( '/[\/?#]/', $authority, 2 );
		$authority = is_array( $authority ) ? (string) $authority[0] : '';
		$at        = strrpos( $authority, '@' );
		if ( false !== $at ) {
			$authority = substr( $authority, $at + 1 );
		}

		if ( str_starts_with( $authority, '[' ) ) {
			$end = strpos( $authority, ']' );
			return false === $end ? '' : substr( $authority, 0, $end + 1 );
		}

		$colon = strrpos( $authority, ':' );
		if ( false !== $colon && ctype_digit( substr( $authority, $colon + 1 ) ) ) {
			$authority = substr( $authority, 0, $colon );
		}

		return $authority;
	}
}

if ( ! function_exists( 'wp_mem_is_valid_url_host' ) ) {
	/**
	 * Validate an HTTP(S) host extracted from a URL.
	 *
	 * Accepts ASCII and Unicode IDN labels, underscores, and a single trailing dot.
	 *
	 * @param string $host Host value from the raw URL authority.
	 * @return bool
	 */
	function wp_mem_is_valid_url_host( $host ): bool {
		$host = trim( (string) $host );
		if ( '' === $host || str_contains( $host, '\\' ) || str_contains( $host, ' ' ) ) {
			return false;
		}

		if ( str_starts_with( $host, '[' ) ) {
			if ( ! str_ends_with( $host, ']' ) ) {
				return false;
			}
			$ip = substr( $host, 1, -1 );
			return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}

		if ( str_ends_with( $host, '.' ) ) {
			$host = substr( $host, 0, -1 );
			if ( '' === $host || str_ends_with( $host, '.' ) ) {
				return false;
			}
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}

		$labels = explode( '.', $host );
		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( '/^[\p{L}\p{N}_](?:[\p{L}\p{N}_-]{0,61}[\p{L}\p{N}_])?$/u', $label ) ) {
				return false;
			}
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_is_safe_http_url' ) ) {
	/**
	 * Validate an absolute HTTP(S) URL, requiring `://` and a real host.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	function wp_mem_is_safe_http_url( $url ): bool {
		if ( 1 !== preg_match( '#^https?://#i', $url ) ) {
			return false;
		}

		$authority = substr( $url, (int) strpos( $url, '://' ) + 3 );
		if ( '' === $authority || str_starts_with( $authority, '/' ) || str_starts_with( $authority, '\\' ) ) {
			return false;
		}

		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}

		return wp_mem_is_valid_url_host( wp_mem_extract_http_url_host( $url ) );
	}
}

if ( ! function_exists( 'wp_mem_is_safe_url' ) ) {
	/**
	 * Canonical URL safety check shared by document, transfer, and abilities.
	 *
	 * Policy options are explicit so `tel:`, `mailto:`, `#`, and empty values never depend on load order:
	 * - `allow_empty` (bool, default false)
	 * - `allow_tel` (bool, default false)
	 * - `allow_mailto` (bool, default true)
	 * - `allow_hash` (bool, default true)
	 *
	 * @param mixed                $url    Candidate URL.
	 * @param array<string, mixed> $policy Safety policy.
	 * @return bool
	 */
	function wp_mem_is_safe_url( $url, array $policy = array() ): bool {
		$allow_empty  = ! empty( $policy['allow_empty'] );
		$allow_tel    = ! empty( $policy['allow_tel'] );
		$allow_mailto = ! array_key_exists( 'allow_mailto', $policy ) || ! empty( $policy['allow_mailto'] );
		$allow_hash   = ! array_key_exists( 'allow_hash', $policy ) || ! empty( $policy['allow_hash'] );

		if ( ! is_string( $url ) || ! wp_mem_url_is_valid_utf8( $url ) ) {
			return false;
		}

		$trimmed = preg_replace( '/^\s+|\s+$/u', '', $url );
		if ( ! is_string( $trimmed ) ) {
			return false;
		}
		$value = $trimmed;
		if ( '' === $value ) {
			return $allow_empty;
		}

		if ( wp_mem_url_has_control_chars( $value ) || str_contains( $value, '\\' ) ) {
			return false;
		}

		$decoded = wp_mem_decode_url_entities( $value );
		if ( ! wp_mem_url_is_valid_utf8( $decoded ) || wp_mem_url_has_control_chars( $decoded ) || str_contains( $decoded, '\\' ) ) {
			return false;
		}

		$stripped = preg_replace( '/\s+/u', '', $decoded );
		if ( ! is_string( $stripped ) ) {
			return false;
		}
		$probe = strtolower( $stripped );
		if ( 1 === preg_match( '/^(?:javascript|data|vbscript|file):/', $probe ) ) {
			return false;
		}

		if ( wp_mem_url_has_authority_prefix( $value ) || wp_mem_url_has_authority_prefix( $decoded ) ) {
			return false;
		}

		if ( str_contains( $value, ' ' ) || str_contains( $decoded, ' ' ) ) {
			return false;
		}

		if ( str_starts_with( $decoded, '#' ) ) {
			return $allow_hash;
		}
		if ( str_starts_with( $decoded, '?' ) ) {
			return true;
		}

		if ( 1 === preg_match( '/^([a-z][a-z0-9+.-]*):/i', $decoded, $scheme_match ) ) {
			$scheme = strtolower( $scheme_match[1] );
			if ( 'http' === $scheme || 'https' === $scheme ) {
				return wp_mem_is_safe_http_url( $decoded );
			}
			if ( 'mailto' === $scheme ) {
				return $allow_mailto && strlen( $decoded ) > 7;
			}
			if ( 'tel' === $scheme ) {
				return $allow_tel && strlen( $decoded ) > 4;
			}
			return false;
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_secure_inline_link_rel' ) ) {
	/**
	 * Protect new tabs without losing link annotations such as nofollow and ugc.
	 * KSES allows the rel attribute but does not check its tokens against target.
	 *
	 * @param WP_HTML_Tag_Processor $tag Processor positioned at an anchor.
	 */
	function wp_mem_secure_inline_link_rel( WP_HTML_Tag_Processor $tag ): void {
		$blank = '_blank' === strtolower( trim( (string) $tag->get_attribute( 'target' ) ) );
		$rel   = $tag->get_attribute( 'rel' );
		if ( ! $blank && ! is_string( $rel ) ) {
			return;
		}

		$tokens = preg_split( '/\s+/', is_string( $rel ) ? $rel : '', -1, PREG_SPLIT_NO_EMPTY );
		$keep   = array();
		foreach ( $tokens as $token ) {
			$key = strtolower( $token );
			if ( 'opener' === $key || ( $blank && in_array( $key, array( 'noopener', 'noreferrer' ), true ) ) ) {
				continue;
			}
			$keep[] = $token;
		}
		if ( $blank ) {
			$keep[] = 'noopener';
			$keep[] = 'noreferrer';
		}
		if ( $keep ) {
			$tag->set_attribute( 'rel', implode( ' ', $keep ) );
		} else {
			$tag->remove_attribute( 'rel' );
		}
	}
}

if ( ! function_exists( 'wp_mem_extract_srcset_urls' ) ) {
	/**
	 * Extract candidate URLs from an HTML `srcset` attribute following the WHATWG HTML
	 * srcset parsing algorithm (preserving commas inside URLs such as `?resize=800,600`).
	 *
	 * @param mixed $srcset Raw srcset attribute value.
	 * @return array<int, string>
	 */
	function wp_mem_extract_srcset_urls( $srcset ): array {
		$input = is_string( $srcset ) ? $srcset : '';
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
}

if ( ! function_exists( 'wp_mem_normalize_filesystem_path' ) ) {
	/**
	 * Normalize a filesystem path, resolving symlinks on the deepest existing ancestor
	 * so macOS (/var -> /private/var) and Linux comparisons agree reliably.
	 *
	 * @param string $path Candidate path.
	 * @return string Normalized forward-slash path (empty string on invalid input).
	 */
	function wp_mem_normalize_filesystem_path( string $path ): string {
		$path = trim( $path );
		if ( '' === $path || false !== strpos( $path, "\0" ) ) {
			return '';
		}
		$replaced = str_replace( '\\', '/', $path );
		$real     = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn on paths outside allowed directories; false return is handled.
		if ( false !== $real ) {
			return rtrim( str_replace( '\\', '/', $real ), '/' ) ?: '/';
		}

		// Resolve deepest existing ancestor when the leaf directory does not exist yet.
		$trimmed  = rtrim( $replaced, '/' );
		$segments = array();
		$current  = $trimmed;
		while ( '' !== $current && '/' !== $current && ! preg_match( '/^[A-Za-z]:$/', $current ) ) {
			$parent = dirname( $current );
			if ( $parent === $current ) {
				break;
			}
			array_unshift( $segments, basename( $current ) );
			$current       = $parent;
			$ancestor_real = @realpath( $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may warn when probing ancestor directories; false return is handled.
			if ( false !== $ancestor_real ) {
				$base = rtrim( str_replace( '\\', '/', $ancestor_real ), '/' );
				return $base . '/' . implode( '/', $segments );
			}
		}

		return '' !== $trimmed ? $trimmed : '/';
	}
}

if ( ! function_exists( 'wp_mem_is_outside_webroot' ) ) {
	/**
	 * Determine whether a candidate path lies strictly outside all web-accessible roots.
	 *
	 * Rejects empty, relative, null-byte, `..` traversal, and symlink candidate paths.
	 * Resolves remaining paths (including non-existent leaves under a symlinked root)
	 * before comparing against DOCUMENT_ROOT, ABSPATH, WP_CONTENT_DIR, and uploads.
	 *
	 * Pure-testable when $roots is supplied explicitly.
	 *
	 * @param string        $path  Candidate directory or file path.
	 * @param string[]|null $roots Optional explicit webroot list (for unit tests).
	 * @return bool
	 */
	function wp_mem_is_outside_webroot( string $path, ?array $roots = null ): bool {
		if ( '' === trim( $path ) || false !== strpos( $path, "\0" ) ) {
			return false;
		}

		$replaced      = str_replace( '\\', '/', $path );
		$unix_absolute = isset( $replaced[0] ) && '/' === $replaced[0];
		$win_absolute  = (bool) preg_match( '/^[A-Za-z]:\//', $replaced );
		if ( ! $unix_absolute && ! $win_absolute ) {
			return false;
		}

		$raw_segments = explode( '/', $replaced );
		if ( in_array( '..', $raw_segments, true ) ) {
			return false;
		}
		if ( is_link( $path ) ) {
			return false;
		}

		$norm = wp_mem_normalize_filesystem_path( $path );
		if ( '' === $norm || '/' === $norm ) {
			return false;
		}
		$norm_with_slash = rtrim( $norm, '/' ) . '/';

		if ( null === $roots ) {
			$roots = array();
			if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && '' !== ABSPATH ) {
				$roots[] = ABSPATH;
			}
			if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ) {
				$roots[] = WP_CONTENT_DIR;
			}
			if ( function_exists( 'wp_get_upload_dir' ) ) {
				$uploads = wp_get_upload_dir();
				if ( is_array( $uploads ) && ! empty( $uploads['basedir'] ) ) {
					$roots[] = (string) $uploads['basedir'];
				}
			} elseif ( function_exists( 'wp_upload_dir' ) ) {
				$uploads = wp_upload_dir();
				if ( is_array( $uploads ) && ! empty( $uploads['basedir'] ) ) {
					$roots[] = (string) $uploads['basedir'];
				}
			}
			if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Server filesystem path normalized by wp_mem_normalize_filesystem_path(); wp_unslash() would strip Windows backslashes.
				$roots[] = $_SERVER['DOCUMENT_ROOT'];
			}
		}

		foreach ( $roots as $root ) {
			if ( ! is_string( $root ) || '' === trim( $root ) ) {
				continue;
			}
			$norm_root = wp_mem_normalize_filesystem_path( $root );
			if ( '' === $norm_root || '/' === $norm_root ) {
				continue;
			}
			$root_prefix = rtrim( $norm_root, '/' ) . '/';
			if ( $norm === $norm_root || str_starts_with( $norm_with_slash, $root_prefix ) ) {
				return false;
			}
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_neutralize_csv_cell' ) ) {
	/**
	 * Neutralize spreadsheet formula injection in a CSV cell value.
	 *
	 * Prefixes a leading apostrophe when a non-numeric string starts with
	 * `=`, `+`, `-`, `@`, tab, or carriage return so spreadsheet apps treat
	 * the cell as text. Integers, floats, booleans, null, and numeric strings
	 * are returned unchanged.
	 *
	 * @param mixed $value Raw cell value.
	 * @return mixed Neutralized value.
	 */
	function wp_mem_neutralize_csv_cell( $value ) {
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return $value;
		}

		$str = (string) $value;
		if ( '' === $str || is_numeric( $str ) ) {
			return $str;
		}

		$first = $str[0];
		if ( '=' === $first || '+' === $first || '-' === $first || '@' === $first || "\t" === $first || "\r" === $first ) {
			return "'" . $str;
		}

		return $str;
	}
}
