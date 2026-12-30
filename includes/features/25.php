<?php
/**
 * Issue #25: Verify standalone page references in a document.
 *
 * Keeps core entity-referenced Navigation Page Links and internal Button
 * references in sync with the target page's current readable title, current
 * permalink, and access/availability state, while preserving deliberate custom
 * labels and leaving arbitrary external URLs untouched.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_PREVIOUS_TITLES_META' ) ) {
	define( 'WP_MEM_PREVIOUS_TITLES_META', '_wp_mem_previous_titles' );
}

if ( ! function_exists( 'wp_mem_feature_25_clean_title' ) ) {
	/**
	 * Normalize a page title or saved link label to decoded plain text for comparison.
	 *
	 * @param string $raw Raw title or HTML label.
	 */
	function wp_mem_feature_25_clean_title( mixed $raw ): string {
		$text = is_string( $raw ) ? $raw : '';
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$text = wp_strip_all_tags( $text );
		} else {
			$text = strip_tags( $text );
		}
		return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}

if ( ! function_exists( 'wp_mem_feature_25_record_previous_title' ) ) {
	/**
	 * Record a page's previous title when it is renamed so default labels on
	 * standalone references update automatically while deliberate custom labels remain intact.
	 *
	 * @param int     $post_id     Updated post ID.
	 * @param WP_Post $post_after  Post object after update.
	 * @param WP_Post $post_before Post object before update.
	 */
	function wp_mem_feature_25_record_previous_title( int $post_id, mixed $post_after, mixed $post_before ): void {
		if ( ! ( $post_after instanceof WP_Post ) || ! ( $post_before instanceof WP_Post ) ) {
			return;
		}
		if ( ! in_array( $post_after->post_type, array( 'page', 'post' ), true ) || $post_after->post_type !== $post_before->post_type ) {
			return;
		}
		if ( function_exists( 'wp_mem_feature_22_is_record' ) && wp_mem_feature_22_is_record( (int) $post_id ) ) {
			return;
		}
		if ( in_array( $post_before->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}

		$old_title = wp_mem_feature_25_clean_title( (string) $post_before->post_title );
		$new_title = wp_mem_feature_25_clean_title( (string) $post_after->post_title );
		if ( '' === $old_title || $old_title === $new_title ) {
			return;
		}

		$existing = get_post_meta( (int) $post_id, WP_MEM_PREVIOUS_TITLES_META, true );
		$titles   = is_array( $existing ) ? array_values( array_filter( array_map( 'strval', $existing ), 'strlen' ) ) : array();
		if ( ! in_array( $old_title, $titles, true ) ) {
			$titles[] = $old_title;
			if ( count( $titles ) > 50 ) {
				$titles = array_slice( $titles, -50 );
			}
			update_post_meta( (int) $post_id, WP_MEM_PREVIOUS_TITLES_META, $titles );
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_25_find_trashed_page_by_path' ) ) {
	/**
	 * Locate a trashed WordPress page that previously occupied a given normalized path.
	 *
	 * @param string $rel_path Normalized site-relative path (e.g. 'atlas/legacy-notes').
	 * @return int Trashed page ID or 0.
	 */
	function wp_mem_feature_25_find_trashed_page_by_path( string $rel_path ): int {
		$rel_path = function_exists( 'wp_mem_feature_22_normalize_path' )
			? wp_mem_feature_22_normalize_path( $rel_path )
			: strtolower( trim( (string) $rel_path, '/' ) );

		if ( '' === $rel_path || ! function_exists( 'get_posts' ) ) {
			return 0;
		}

		// Check recorded old paths on trashed pages.
		if ( defined( 'WP_MEM_OLD_PAGE_PATH_META' ) ) {
			$by_old = get_posts(
				array(
					'post_type'              => 'page',
					'post_status'            => 'trash',
					'posts_per_page'         => 2,
					'fields'                 => 'ids',
					'meta_key'               => WP_MEM_OLD_PAGE_PATH_META,
					'meta_value'             => $rel_path,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'suppress_filters'       => true,
				)
			);
			if ( is_array( $by_old ) && 1 === count( $by_old ) ) {
				return absint( $by_old[0] );
			}
		}

		// Match trashed pages by _wp_desired_post_slug or '{slug}__trashed' + ancestor path.
		$segments = explode( '/', $rel_path );
		$leaf     = array_pop( $segments );
		if ( '' === $leaf ) {
			return 0;
		}

		$trashed_pages = get_posts(
			array(
				'post_type'              => empty( $segments ) ? array( 'page', 'post' ) : 'page',
				'post_status'            => 'trash',
				'posts_per_page'         => 50,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
			)
		);

		$matches = array();
		foreach ( (array) $trashed_pages as $trashed ) {
			if ( ! ( $trashed instanceof WP_Post ) ) {
				continue;
			}
			if ( function_exists( 'wp_mem_feature_22_is_record' ) && wp_mem_feature_22_is_record( (int) $trashed->ID ) ) {
				continue;
			}

			$desired = strtolower( trim( (string) get_post_meta( $trashed->ID, '_wp_desired_post_slug', true ) ) );
			$slug    = strtolower( trim( (string) $trashed->post_name ) );
			$stripped_slug = preg_replace( '/__trashed(?:-\d+)?$/', '', $slug );

			if ( $desired !== $leaf && $stripped_slug !== $leaf ) {
				continue;
			}

			if ( 'post' === $trashed->post_type ) {
				if ( empty( $segments ) ) {
					$matches[] = (int) $trashed->ID;
				}
				continue;
			}

			// Verify ancestor segments match parent hierarchy.
			$ancestor_segments = array();
			$parent_id         = (int) $trashed->post_parent;
			$visited           = array( (int) $trashed->ID => true );
			while ( $parent_id > 0 && ! isset( $visited[ $parent_id ] ) ) {
				$visited[ $parent_id ] = true;
				$parent                = get_post( $parent_id );
				if ( ! ( $parent instanceof WP_Post ) || 'page' !== $parent->post_type ) {
					break;
				}
				$p_desired = strtolower( trim( (string) get_post_meta( $parent->ID, '_wp_desired_post_slug', true ) ) );
				$p_slug    = preg_replace( '/__trashed(?:-\d+)?$/', '', strtolower( trim( (string) $parent->post_name ) ) );
				$p_seg     = '' !== $p_desired ? $p_desired : $p_slug;
				if ( '' !== $p_seg ) {
					$ancestor_segments[] = $p_seg;
				}
				$parent_id = (int) $parent->post_parent;
			}
			$ancestor_segments = array_reverse( $ancestor_segments );

			if ( $ancestor_segments === $segments ) {
				$matches[] = (int) $trashed->ID;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : 0;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_is_internal_document_post' ) ) {
	/**
	 * Check whether a post object is an ordinary internal workspace document (page or post, not a record).
	 *
	 * @param mixed $post Candidate post object.
	 */
	function wp_mem_feature_25_is_internal_document_post( mixed $post ): bool {
		return ( $post instanceof WP_Post )
			&& in_array( $post->post_type, array( 'page', 'post' ), true )
			&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( (int) $post->ID ) );
	}
}

if ( ! function_exists( 'wp_mem_feature_25_resolve_post_by_rewrite_path' ) ) {
	/**
	 * Resolve a pretty permalink path to an internal post or page ID even when the target is
	 * private, draft, or trashed (cases where core url_to_postid() returns 0 for non-editors).
	 *
	 * @param string $rel_path Normalized site-relative path.
	 * @return int Internal post/page ID or 0.
	 */
	function wp_mem_feature_25_resolve_post_by_rewrite_path( string $rel_path ): int {
		global $wp_rewrite;

		if ( '' === $rel_path || ! ( $wp_rewrite instanceof WP_Rewrite ) ) {
			return 0;
		}

		$rules = $wp_rewrite->wp_rewrite_rules();
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return 0;
		}

		$candidates = array( $rel_path );
		if ( method_exists( $wp_rewrite, 'using_index_permalinks' ) && $wp_rewrite->using_index_permalinks() ) {
			$index_prefix = trim( (string) ( $wp_rewrite->index ?? 'index.php' ), '/' );
			$index_prefix = '' !== $index_prefix ? $index_prefix : 'index.php';
			array_unshift( $candidates, $index_prefix . '/' . ltrim( $rel_path, '/' ) );
		}

		foreach ( $rules as $match => $query ) {
			$matches = array();
			$matched = false;
			foreach ( $candidates as $candidate ) {
				if ( preg_match( "#^{$match}#", $candidate, $matches ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				continue;
			}

			$mapped = class_exists( 'WP_MatchesMapRegex' )
				? WP_MatchesMapRegex::apply( $query, $matches )
				: preg_replace_callback(
					'/\$matches\[(\d+)\]/',
					static function ( mixed $m ) use ( $matches ): mixed {
						$idx = (int) $m[1];
						return isset( $matches[ $idx ] ) ? (string) $matches[ $idx ] : '';
					},
					(string) $query
				);

			$query_part = false !== strpos( $mapped, '?' ) ? explode( '?', $mapped, 2 )[1] : $mapped;
			$qv         = array();
			parse_str( $query_part, $qv );

			$qv_post_type = isset( $qv['post_type'] ) && is_string( $qv['post_type'] )
				? strtolower( trim( $qv['post_type'] ) )
				: '';
			if ( '' !== $qv_post_type && ! in_array( $qv_post_type, array( 'page', 'post' ), true ) ) {
				return 0;
			}

			if ( ! empty( $qv['p'] ) && is_numeric( $qv['p'] ) ) {
				$post = get_post( absint( $qv['p'] ) );
				if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
					return (int) $post->ID;
				}
			}

			if ( ! empty( $qv['page_id'] ) && is_numeric( $qv['page_id'] ) && ( '' === $qv_post_type || 'page' === $qv_post_type ) ) {
				$post = get_post( absint( $qv['page_id'] ) );
				if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
					return (int) $post->ID;
				}
			}

			if ( ! empty( $qv['name'] ) && is_string( $qv['name'] ) && ( '' === $qv_post_type || 'post' === $qv_post_type ) ) {
				$post_slug = trim( $qv['name'], '/' );
				if ( '' !== $post_slug ) {
					$post = get_page_by_path( $post_slug, OBJECT, 'post' );
					if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
						return (int) $post->ID;
					}
					$trashed_id = wp_mem_feature_25_find_trashed_page_by_path( $post_slug );
					if ( $trashed_id > 0 && 'post' === get_post_type( $trashed_id ) ) {
						return $trashed_id;
					}
				}
			}

			if ( ! empty( $qv['pagename'] ) && is_string( $qv['pagename'] ) && ( '' === $qv_post_type || 'page' === $qv_post_type ) ) {
				$page_slug = trim( $qv['pagename'], '/' );
				if ( '' !== $page_slug ) {
					$page = get_page_by_path( $page_slug, OBJECT, 'page' );
					if ( wp_mem_feature_25_is_internal_document_post( $page ) ) {
						return (int) $page->ID;
					}
				}
				continue;
			}

			// First matching rewrite rule mapped to a non-document query var (e.g. CPT query_var, taxonomy, or archive).
			return 0;
		}

		return 0;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
	/**
	 * Distinguish an internal workspace document reference URL (page or post) from an
	 * arbitrary external or non-document URL.
	 *
	 * Resolves live pages/posts, workspace hash routes (#/read/{id}), query params
	 * (?page_id=ID, ?p=ID, ?wp_mem_page=ID, ?pagename=..., ?name=...), pretty post
	 * permalinks including private/draft posts, unambiguously moved paths (#22), and
	 * trashed pages/posts.
	 *
	 * @param string $raw_url Candidate href/url string.
	 * @return array{is_internal_page:bool,page_id:int}
	 */
	function wp_mem_feature_25_resolve_url_to_page_info( mixed $raw_url ): array {
		$not_page = array(
			'is_internal_page' => false,
			'page_id'          => 0,
		);

		if ( ! is_string( $raw_url ) ) {
			return $not_page;
		}

		$url = trim( html_entity_decode( $raw_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $url ) {
			return $not_page;
		}

		if ( preg_match( '/^(mailto|tel|javascript|data):/i', $url ) ) {
			return $not_page;
		}

		// Bare workspace hash route (#/read/{id} or #/edit/{id}).
		if ( '#' === $url[0] ) {
			if ( preg_match( '~^#/(?:read|edit)/([1-9]\d*)(?:$|[/?#])~', $url, $m ) ) {
				$pid  = absint( $m[1] );
				$post = get_post( $pid );
				if ( ! $post ) {
					return array( 'is_internal_page' => true, 'page_id' => 0 );
				}
				if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
					return array( 'is_internal_page' => true, 'page_id' => $pid );
				}
			}
			return $not_page;
		}

		$home_url  = home_url( '/' );
		$home_host = wp_parse_url( $home_url, PHP_URL_HOST );
		$home_port = wp_parse_url( $home_url, PHP_URL_PORT );

		if ( '?' === $url[0] ) {
			$full_url = home_url( '/' . $url );
		} elseif ( '/' === $url[0] && ( strlen( $url ) < 2 || '/' !== $url[1] ) ) {
			$full_url = home_url( $url );
		} else {
			$parsed = wp_parse_url( $url );
			if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
				return $not_page;
			}
			if ( ! $home_host || strtolower( (string) $parsed['host'] ) !== strtolower( (string) $home_host ) ) {
				return $not_page;
			}
			$url_port = isset( $parsed['port'] ) ? (int) $parsed['port'] : null;
			if ( null !== $home_port && null !== $url_port && (int) $home_port !== $url_port ) {
				return $not_page;
			}
			$full_url = $url;
		}

		// Same-origin workspace hash route (e.g. http://site/#/read/42 or /wp-admin/admin.php?page=wp-mem#/read/42).
		$fragment = wp_parse_url( $full_url, PHP_URL_FRAGMENT );
		if ( is_string( $fragment ) && preg_match( '~^/(?:read|edit)/([1-9]\d*)(?:$|[/?#])~', $fragment, $m ) ) {
			$pid  = absint( $m[1] );
			$post = get_post( $pid );
			if ( ! $post ) {
				return array( 'is_internal_page' => true, 'page_id' => 0 );
			}
			if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
				return array( 'is_internal_page' => true, 'page_id' => $pid );
			}
			return $not_page;
		}

		$url_no_fragment = explode( '#', $full_url, 2 )[0];
		$parsed_full     = wp_parse_url( $url_no_fragment );
		$rel_path        = function_exists( 'wp_mem_feature_22_extract_request_path' )
			? wp_mem_feature_22_extract_request_path( $url_no_fragment, $home_url )
			: strtolower( trim( (string) ( $parsed_full['path'] ?? '' ), '/' ) );

		// Check explicit page/post query params (?wp_mem_page=ID, ?page_id=ID, ?p=ID, ?pagename=..., ?name=...).
		if ( ! empty( $parsed_full['query'] ) ) {
			$query_vars = array();
			parse_str( (string) $parsed_full['query'], $query_vars );

			if ( ! empty( $query_vars['wp_mem_page'] ) && is_numeric( $query_vars['wp_mem_page'] ) ) {
				$pid  = absint( $query_vars['wp_mem_page'] );
				$post = get_post( $pid );
				if ( ! $post ) {
					return array( 'is_internal_page' => true, 'page_id' => 0 );
				}
				if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
					return array( 'is_internal_page' => true, 'page_id' => $pid );
				}
				return $not_page;
			}

			if ( '' === $rel_path ) {
				$requested_post_type = isset( $query_vars['post_type'] ) && is_string( $query_vars['post_type'] )
					? strtolower( trim( $query_vars['post_type'] ) )
					: '';
				if ( '' !== $requested_post_type && ! in_array( $requested_post_type, array( 'page', 'post' ), true ) ) {
					return $not_page;
				}
				if ( ! empty( $query_vars['page_id'] ) && is_numeric( $query_vars['page_id'] ) ) {
					$pid  = absint( $query_vars['page_id'] );
					$post = get_post( $pid );
					if ( ! $post ) {
						return array( 'is_internal_page' => true, 'page_id' => 0 );
					}
					if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
						return array( 'is_internal_page' => true, 'page_id' => $pid );
					}
					return $not_page;
				}
				if ( ! empty( $query_vars['p'] ) && is_numeric( $query_vars['p'] ) ) {
					$pid  = absint( $query_vars['p'] );
					$post = get_post( $pid );
					if ( ! $post ) {
						return array( 'is_internal_page' => true, 'page_id' => 0 );
					}
					if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
						return array( 'is_internal_page' => true, 'page_id' => $pid );
					}
					return $not_page;
				}
				if ( ! empty( $query_vars['pagename'] ) && is_string( $query_vars['pagename'] ) ) {
					if ( '' !== $requested_post_type && 'page' !== $requested_post_type ) {
						return $not_page;
					}
					$rel_path = function_exists( 'wp_mem_feature_22_normalize_path' )
						? wp_mem_feature_22_normalize_path( $query_vars['pagename'] )
						: strtolower( trim( $query_vars['pagename'], '/' ) );
				} elseif ( ! empty( $query_vars['name'] ) && is_string( $query_vars['name'] ) ) {
					if ( '' !== $requested_post_type && 'post' !== $requested_post_type ) {
						return $not_page;
					}
					$post_slug = function_exists( 'wp_mem_feature_22_normalize_path' )
						? wp_mem_feature_22_normalize_path( $query_vars['name'] )
						: strtolower( trim( $query_vars['name'], '/' ) );
					if ( '' !== $post_slug ) {
						$post = get_page_by_path( $post_slug, OBJECT, 'post' );
						if ( wp_mem_feature_25_is_internal_document_post( $post ) ) {
							return array( 'is_internal_page' => true, 'page_id' => (int) $post->ID );
						}
						$trashed_id = wp_mem_feature_25_find_trashed_page_by_path( $post_slug );
						if ( $trashed_id > 0 && 'post' === get_post_type( $trashed_id ) ) {
							return array( 'is_internal_page' => true, 'page_id' => $trashed_id );
						}
					}
				}
			}
		}

		// Ignore WordPress admin, REST, login, and static asset paths.
		if ( '' === $rel_path || preg_match( '#^(wp-admin|wp-content|wp-includes|wp-json|wp-login\.php)(/|$)#i', $rel_path ) ) {
			return $not_page;
		}

		// Live URL / hierarchical path lookup (pages and posts, including private/draft posts).
		$live_id = url_to_postid( $url_no_fragment );
		if ( $live_id <= 0 ) {
			$doc = get_page_by_path( $rel_path, OBJECT, array( 'page', 'post' ) );
			if ( $doc instanceof WP_Post ) {
				$live_id = (int) $doc->ID;
			}
		}
		if ( $live_id <= 0 ) {
			$live_id = wp_mem_feature_25_resolve_post_by_rewrite_path( $rel_path );
		}
		if ( $live_id > 0 ) {
			$live_post = get_post( $live_id );
			if ( wp_mem_feature_25_is_internal_document_post( $live_post ) ) {
				return array( 'is_internal_page' => true, 'page_id' => (int) $live_id );
			}
			return $not_page;
		}

		// Unambiguous previously moved path (#22).
		if ( function_exists( 'wp_mem_feature_22_resolve_old_path' ) ) {
			$old = wp_mem_feature_22_resolve_old_path( $rel_path );
			if ( 'unique' === $old['status'] && $old['page_id'] > 0 ) {
				return array( 'is_internal_page' => true, 'page_id' => (int) $old['page_id'] );
			}
		}

		// Trashed page or post that previously lived at this path.
		$trashed_id = wp_mem_feature_25_find_trashed_page_by_path( $rel_path );
		if ( $trashed_id > 0 ) {
			return array( 'is_internal_page' => true, 'page_id' => $trashed_id );
		}

		return $not_page;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_resolve_label' ) ) {
	/**
	 * Resolve a standalone reference label: update default labels to the target's
	 * current title while preserving deliberate custom labels.
	 *
	 * @param WP_Post $target           Readable target page.
	 * @param string  $saved_label      Persisted block label.
	 * @param bool    $explicit_default Whether the block explicitly marked its label as default.
	 */
	function wp_mem_feature_25_resolve_label( WP_Post $target, string $saved_label, bool $explicit_default = false ): string {
		$current_title = function_exists( 'wp_mem_document_safe_title' )
			? wp_mem_document_safe_title( $target )
			: wp_mem_feature_25_clean_title( (string) $target->post_title );

		$clean_saved = wp_mem_feature_25_clean_title( (string) $saved_label );
		$restricted  = __( 'Restricted page', 'wp-mem' );

		if ( $explicit_default || '' === $clean_saved || 'Restricted page' === $clean_saved || $restricted === $clean_saved ) {
			return $current_title;
		}

		if ( $clean_saved === $current_title ) {
			return $current_title;
		}

		$previous_titles = get_post_meta( (int) $target->ID, WP_MEM_PREVIOUS_TITLES_META, true );
		if ( is_array( $previous_titles ) && in_array( $clean_saved, $previous_titles, true ) ) {
			return $current_title;
		}

		return $clean_saved;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_resolve_reference' ) ) {
	/**
	 * Resolve visibility, current label, and current destination URL for a standalone page reference.
	 *
	 * @param int      $target_id        Referenced page ID (0 if target deleted).
	 * @param string   $saved_label      Saved label text.
	 * @param string   $kind             'page-link' or 'button'.
	 * @param int|null $user_id          Optional viewer user ID (defaults to current viewer).
	 * @param bool     $explicit_default Whether the block explicitly uses a default label.
	 * @return array{visible:bool,restricted_placeholder:bool,target_id:int,label:string,url:string}
	 */
	function wp_mem_feature_25_resolve_reference( int $target_id, string $saved_label, string $saved_url, string $kind = 'page-link', ?int $user_id = null, bool $explicit_default = false ): array {
		$target_id = absint( $target_id );
		$target    = $target_id > 0 ? get_post( $target_id ) : null;
		$explicit_anonymous = null !== $user_id && (int) $user_id <= 0;
		$can_read           = false;
		if ( $target instanceof WP_Post ) {
			if ( $explicit_anonymous ) {
				$can_read = in_array( $target->post_type, array( 'page', 'post' ), true )
					&& ! in_array( $target->post_status, array( 'trash', 'auto-draft', 'inherit' ), true )
					&& ( ! function_exists( 'wp_mem_permissions_record_db_id' ) || 0 === wp_mem_permissions_record_db_id( $target ) )
					&& 'publish' === $target->post_status
					&& empty( $target->post_password );
			} elseif ( function_exists( 'wp_mem_permissions_can_read_document' ) ) {
				$can_read = wp_mem_permissions_can_read_document( $target, ( null === $user_id ? 0 : (int) $user_id ), WP_Mem_Document_Read_Policy::AnonymousPublishUnlocked );
			} else {
				$can_read = 'publish' === $target->post_status && empty( $target->post_password );
			}
		}

		if ( $can_read ) {
			return array(
				'visible'                => true,
				'restricted_placeholder' => false,
				'target_id'              => (int) $target->ID,
				'label'                  => wp_mem_feature_25_resolve_label( $target, (string) $saved_label, $explicit_default ),
				'url'                    => (string) get_permalink( $target ),
			);
		}

		// Preserve safe non-disclosing placeholder for logged-out visitors on public pages
		// when an ability-created button points to a private page with the generic "Restricted page" label.
		$is_logged_out = null === $user_id ? ! is_user_logged_in() : 0 === absint( $user_id );
		if ( 'button' === $kind && $is_logged_out && ( $target instanceof WP_Post ) && 'private' === $target->post_status ) {
			$clean_saved = wp_mem_feature_25_clean_title( (string) $saved_label );
			$restricted  = __( 'Restricted page', 'wp-mem' );
			if ( 'Restricted page' === $clean_saved || $restricted === $clean_saved ) {
				return array(
					'visible'                => true,
					'restricted_placeholder' => true,
					'target_id'              => (int) $target->ID,
					'label'                  => $restricted,
					'url'                    => '',
				);
			}
		}

		return array(
			'visible'                => false,
			'restricted_placeholder' => false,
			'target_id'              => $target_id,
			'label'                  => '',
			'url'                    => '',
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_25_nav_link_allowed_statuses' ) ) {
	/**
	 * Allow core/navigation-link to render readable private/shared pages for authorized signed-in viewers.
	 *
	 * @param array    $allowed_statuses Default allowed statuses (['publish']).
	 * @param array    $attributes       Block attributes.
	 * @param WP_Block $block            Block instance.
	 */
	function wp_mem_feature_25_nav_link_allowed_statuses( mixed $allowed_statuses, mixed $attributes, WP_Block $block ): mixed {
		if ( ! is_user_logged_in() || ! is_array( $attributes ) ) {
			return $allowed_statuses;
		}

		$target_id = isset( $attributes['id'] ) && is_numeric( $attributes['id'] ) ? absint( $attributes['id'] ) : 0;
		if ( $target_id <= 0 ) {
			return $allowed_statuses;
		}

		$post = get_post( $target_id );
		if ( wp_mem_feature_25_is_internal_document_post( $post )
			&& function_exists( 'wp_mem_permissions_can_read_document' )
			&& wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::AnonymousPublishUnlocked ) ) {
			$allowed_statuses[] = $post->post_status;
			return array_values( array_unique( $allowed_statuses ) );
		}

		return $allowed_statuses;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_filter_navigation_link_data' ) ) {
	/**
	 * Resolve core/navigation-link page references before core renders the block.
	 *
	 * Updates default labels and URLs from the current readable target page, and
	 * marks unavailable or unauthorized page references for omission.
	 *
	 * @param array $parsed_block Parsed block array.
	 */
	function wp_mem_feature_25_filter_navigation_link_data( mixed $parsed_block ): mixed {
		if ( ! is_array( $parsed_block ) || 'core/navigation-link' !== ( $parsed_block['blockName'] ?? '' ) ) {
			return $parsed_block;
		}

		$attrs            = isset( $parsed_block['attrs'] ) && is_array( $parsed_block['attrs'] ) ? $parsed_block['attrs'] : array();
		$is_internal_page = false;
		$target_id        = 0;

		if ( isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ) {
			$candidate_id = absint( $attrs['id'] );
			$attr_type    = isset( $attrs['type'] ) ? (string) $attrs['type'] : '';
			$attr_kind    = isset( $attrs['kind'] ) ? (string) $attrs['kind'] : '';
			$post         = $candidate_id > 0 ? get_post( $candidate_id ) : null;

			if ( in_array( $attr_type, array( 'page', 'post' ), true ) || ( wp_mem_feature_25_is_internal_document_post( $post ) && 'post-type' === $attr_kind ) ) {
				$is_internal_page = true;
				$target_id        = $candidate_id;
			}
		}

		if ( ! $is_internal_page && ! empty( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
			$url_info = wp_mem_feature_25_resolve_url_to_page_info( $attrs['url'] );
			if ( $url_info['is_internal_page'] ) {
				$is_internal_page = true;
				$target_id        = $url_info['page_id'];
			}
		}

		if ( ! $is_internal_page ) {
			return $parsed_block;
		}

		$explicit_default = ! empty( $attrs['metadata']['wpMemDefaultLabel'] );
		$resolved         = wp_mem_feature_25_resolve_reference(
			$target_id,
			(string) ( $attrs['label'] ?? '' ),
			(string) ( $attrs['url'] ?? '' ),
			'page-link',
			null,
			$explicit_default
		);

		if ( ! $resolved['visible'] ) {
			$parsed_block['attrs']['_wpMemOmit'] = true;
			return $parsed_block;
		}

		$parsed_block['attrs']['id']    = $resolved['target_id'];
		$parsed_block['attrs']['label'] = $resolved['label'];
		$parsed_block['attrs']['url']   = $resolved['url'];
		return $parsed_block;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_render_navigation_link' ) ) {
	/**
	 * Omit core/navigation-link blocks whose target page is unavailable to the current viewer.
	 *
	 * @param string $block_content Rendered HTML.
	 * @param array  $block         Parsed block array.
	 */
	function wp_mem_feature_25_render_navigation_link( mixed $block_content, array $block ): mixed {
		if ( ! empty( $block['attrs']['_wpMemOmit'] ) ) {
			return '';
		}
		return $block_content;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_render_navigation' ) ) {
	/**
	 * Omit empty inline core/navigation wrappers when all standalone page links were hidden.
	 *
	 * @param string $block_content Rendered HTML.
	 * @param array  $block         Parsed block array.
	 */
	function wp_mem_feature_25_render_navigation( mixed $block_content, array $block ): mixed {
		if ( '' === trim( (string) $block_content ) || ! empty( $block['attrs']['ref'] ) ) {
			return $block_content;
		}
		if ( ! empty( $block['innerBlocks'] ) && false === stripos( $block_content, '<li' ) ) {
			return '';
		}
		return $block_content;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_render_button' ) ) {
	/**
	 * Dynamically resolve internal page references on core/button blocks while
	 * preserving deliberate button text and leaving external URLs untouched.
	 *
	 * @param string $block_content Rendered button HTML.
	 * @param array  $block         Parsed block array.
	 */
	function wp_mem_feature_25_render_button( mixed $block_content, array $block ): mixed {
		if ( ! is_string( $block_content ) || '' === trim( $block_content ) ) {
			return $block_content;
		}

		$attrs            = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$is_internal_page = false;
		$target_id        = 0;

		if ( isset( $attrs['metadata']['wpMemTargetPageId'] ) && is_numeric( $attrs['metadata']['wpMemTargetPageId'] ) ) {
			$is_internal_page = true;
			$target_id        = absint( $attrs['metadata']['wpMemTargetPageId'] );
		}

		$href        = '';
		$saved_label = '';
		if ( preg_match( '/<a\b([^>]*)>(.*?)<\/a>/is', $block_content, $anchor_match ) ) {
			$saved_label = wp_mem_feature_25_clean_title( $anchor_match[2] );
			if ( preg_match( '/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $anchor_match[1], $href_match ) ) {
				$raw_href = '' !== $href_match[1] ? $href_match[1] : ( $href_match[2] ?? '' );
				$href     = html_entity_decode( $raw_href, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}

		if ( ! $is_internal_page && '' !== $href ) {
			$url_info = wp_mem_feature_25_resolve_url_to_page_info( $href );
			if ( $url_info['is_internal_page'] ) {
				$is_internal_page = true;
				$target_id        = $url_info['page_id'];
			}
		}

		if ( ! $is_internal_page ) {
			return $block_content;
		}

		$explicit_default = ! empty( $attrs['metadata']['wpMemDefaultLabel'] );
		$resolved         = wp_mem_feature_25_resolve_reference(
			$target_id,
			$saved_label,
			$href,
			'button',
			null,
			$explicit_default
		);

		if ( ! $resolved['visible'] ) {
			return '';
		}

		if ( $resolved['restricted_placeholder'] ) {
			return preg_replace(
				'/<a\b([^>]*)>.*?<\/a>/is',
				'<span class="wp-block-button__link wp-element-button" aria-disabled="true">' . esc_html( $resolved['label'] ) . '</span>',
				$block_content,
				1
			);
		}

		$updated = $block_content;
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $updated );
			if ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
				$processor->set_attribute( 'href', $resolved['url'] );
				$updated = $processor->get_updated_html();
			}
		} elseif ( '' !== $resolved['url'] ) {
			$updated = (string) preg_replace(
				'/(<a\b[^>]*\bhref\s*=\s*)(?:"[^"]*"|\'[^\']*\')/i',
				'$1"' . esc_url( $resolved['url'] ) . '"',
				$updated,
				1
			);
		}

		if ( '' !== $resolved['label'] && $resolved['label'] !== $saved_label ) {
			$updated = (string) preg_replace(
				'/(<a\b[^>]*>).*?(<\/a>)/is',
				'$1' . esc_html( $resolved['label'] ) . '$2',
				$updated,
				1
			);
		}

		return $updated;
	}
}

if ( ! function_exists( 'wp_mem_feature_25_render_buttons' ) ) {
	/**
	 * Omit empty core/buttons wrappers when every inner button reference was hidden.
	 *
	 * @param string $block_content Rendered HTML.
	 * @param array  $block         Parsed block array.
	 */
	function wp_mem_feature_25_render_buttons( mixed $block_content, array $block ): mixed {
		if ( '' === trim( (string) $block_content ) ) {
			return $block_content;
		}
		if ( ! empty( $block['innerBlocks'] ) && false === strpos( $block_content, 'wp-block-button__link' ) ) {
			return '';
		}
		return $block_content;
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'post_updated', 'wp_mem_feature_25_record_previous_title', 20, 3 );
	add_filter( 'render_block_core_navigation_link_allowed_post_status', 'wp_mem_feature_25_nav_link_allowed_statuses', 10, 3 );
	add_filter( 'render_block_data', 'wp_mem_feature_25_filter_navigation_link_data', 10, 1 );
	add_filter( 'render_block_core/navigation-link', 'wp_mem_feature_25_render_navigation_link', 10, 2 );
	add_filter( 'render_block_core/navigation', 'wp_mem_feature_25_render_navigation', 10, 2 );
	add_filter( 'render_block_core/button', 'wp_mem_feature_25_render_button', 10, 2 );
	add_filter( 'render_block_core/buttons', 'wp_mem_feature_25_render_buttons', 10, 2 );
}
