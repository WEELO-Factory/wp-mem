<?php
/**
 * Issue #26: Add automatic backlinks for incoming page references.
 *
 * Parses page blocks on save to maintain a reverse index of internal page links,
 * reconciles links on trash/untrash/delete, performs one-time indexing of existing
 * pages, and renders permission-filtered backlinks in reading view, block editor,
 * dynamic block, and REST API without ever disclosing restricted pages.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_feature_26_user_can_view_page' ) ) {
	/**
	 * Strictly check whether a user can read a page before disclosing its title, URL, or count.
	 *
	 * Uses the same object-level read rules as the workspace (including active page-scoped
	 * sharing grants and password-lock enforcement) without disclosing restricted pages.
	 *
	 * @param WP_Post|int $post    Page object or ID.
	 * @param int|null    $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	function wp_mem_feature_26_user_can_view_page( $post, $user_id = null ) {
		$page = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
		if ( ! ( $page instanceof WP_Post ) || ! in_array( $page->post_type, array( 'page', 'post' ), true ) ) {
			return false;
		}

		if ( in_array( $page->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return false;
		}

		if ( function_exists( 'wp_mem_feature_22_is_record' ) && wp_mem_feature_22_is_record( (int) $page->ID ) ) {
			return false;
		}

		$current_user_id = (int) get_current_user_id();
		$user_id         = null === $user_id ? $current_user_id : absint( $user_id );
		$is_author       = $user_id > 0 && (int) $page->post_author === $user_id;
		$visibility      = get_post_meta( $page->ID, '_wp_mem_visibility', true );
		$is_private      = ( 'private' === $page->post_status ) || ( 'private' === $visibility );

		// Enforce password lock consistently for all non-editors.
		if ( ! empty( $page->post_password ) ) {
			if ( $user_id <= 0 || ! user_can( $user_id, 'edit_post', $page->ID ) ) {
				if ( $user_id !== $current_user_id || ! function_exists( 'post_password_required' ) || post_password_required( $page ) ) {
					return false;
				}
			}
		}

		if ( $user_id <= 0 ) {
			return 'publish' === $page->post_status && ! $is_private;
		}

		if ( ! user_can( $user_id, 'read' ) ) {
			return false;
		}

		$shared_read        = function_exists( 'wp_mem_sharing_can' ) && (bool) wp_mem_sharing_can( $page->ID, 'read', $user_id );
		$has_explicit_grant = function_exists( 'wp_mem_sharing_active_grant_level' ) && '' !== wp_mem_sharing_active_grant_level( $page->ID, $user_id );

		if ( $is_private && ! ( function_exists( 'wp_mem_is_internal_document' ) && wp_mem_is_internal_document( $page ) ) ) {
			$allowed_users = get_post_meta( $page->ID, '_wp_mem_allowed_user_ids', true );
			$private_cap = 'post' === $page->post_type ? 'read_private_posts' : 'read_private_pages';
			if ( is_array( $allowed_users ) && ! empty( $allowed_users ) ) {
				$allowed_ids = array_map( 'absint', $allowed_users );
				if ( ! $is_author && ! $has_explicit_grant && ! in_array( $user_id, $allowed_ids, true ) ) {
					return false;
				}
			} elseif ( ! $is_author && ! $has_explicit_grant && ! user_can( $user_id, $private_cap ) ) {
				return false;
			}
		}

		if ( function_exists( 'wp_mem_sharing_can' ) ) {
			return $shared_read;
		}

		if ( 'publish' === $page->post_status || 'private' === $page->post_status ) {
			return user_can( $user_id, 'read_post', $page->ID );
		}

		// Drafts, pending, and scheduled pages are visible only to users who can edit them.
		return user_can( $user_id, 'edit_post', $page->ID );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_resolve_internal_url_to_page_id' ) ) {
	/**
	 * Resolve an internal URL (permalink, workspace reader route, query param, or
	 * unambiguously moved previous path) to a WordPress page ID, discarding external URLs.
	 *
	 * @param string $raw_url Candidate href/url.
	 * @return int Page ID or 0 if external or not a page.
	 */
	function wp_mem_feature_26_resolve_internal_url_to_page_id( $raw_url ) {
		if ( ! is_string( $raw_url ) ) {
			return 0;
		}

		$url = trim( html_entity_decode( $raw_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $url ) {
			return 0;
		}

		if ( preg_match( '/^(mailto|tel|javascript|data):/i', $url ) ) {
			return 0;
		}

		if ( function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
			$resolved_info = wp_mem_feature_25_resolve_url_to_page_info( $raw_url );
			return ( ! empty( $resolved_info['is_internal_page'] ) && ! empty( $resolved_info['page_id'] ) )
				? (int) $resolved_info['page_id']
				: 0;
		}

		// Recognize bare workspace hash routes (#/read/{id} or #/edit/{id}).
		if ( '#' === $url[0] ) {
			if ( preg_match( '~^#/(?:read|edit)/([1-9]\d*)(?:$|[/?#])~', $url, $m ) ) {
				$candidate_id = absint( $m[1] );
				if ( $candidate_id > 0 && in_array( get_post_type( $candidate_id ), array( 'page', 'post' ), true )
					&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $candidate_id ) ) ) {
					return $candidate_id;
				}
			}
			return 0;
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
				return 0;
			}
			if ( ! $home_host || strtolower( $parsed['host'] ) !== strtolower( $home_host ) ) {
				return 0;
			}
			$url_port = isset( $parsed['port'] ) ? (int) $parsed['port'] : null;
			if ( null !== $home_port && null !== $url_port && (int) $home_port !== $url_port ) {
				return 0;
			}
			$full_url = $url;
		}

		// Recognize same-origin workspace hash routes (e.g. http://site/#/read/42 or /wp-admin/admin.php?page=wp-mem#/read/42).
		$fragment = wp_parse_url( $full_url, PHP_URL_FRAGMENT );
		if ( is_string( $fragment ) && preg_match( '~^/(?:read|edit)/([1-9]\d*)(?:$|[/?#])~', $fragment, $m ) ) {
			$candidate_id = absint( $m[1] );
			if ( $candidate_id > 0 && 'page' === get_post_type( $candidate_id )
				&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $candidate_id ) ) ) {
				return $candidate_id;
			}
		}

		$url_no_fragment = explode( '#', $full_url, 2 )[0];
		if ( ! is_string( $url_no_fragment ) || '' === $url_no_fragment ) {
			return 0;
		}

		// Recognize explicit workspace page query parameter (?wp_mem_page=ID) on same-origin URLs.
		$parsed_full = wp_parse_url( $url_no_fragment );
		if ( ! empty( $parsed_full['query'] ) ) {
			$query_vars = array();
			parse_str( (string) $parsed_full['query'], $query_vars );
			if ( ! empty( $query_vars['wp_mem_page'] ) && is_numeric( $query_vars['wp_mem_page'] ) ) {
				$candidate_id = absint( $query_vars['wp_mem_page'] );
				if ( $candidate_id > 0 && 'page' === get_post_type( $candidate_id )
					&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $candidate_id ) ) ) {
					return $candidate_id;
				}
			}
		}

		// Preserve query parameters first so plain permalinks (e.g. /?page_id=4) resolve.
		$post_id = url_to_postid( $url_no_fragment );
		if ( $post_id <= 0 ) {
			$home_path = wp_parse_url( $home_url, PHP_URL_PATH );
			$home_path = is_string( $home_path ) ? trim( $home_path, '/' ) : '';
			$url_path  = isset( $parsed_full['path'] ) && is_string( $parsed_full['path'] ) ? trim( $parsed_full['path'], '/' ) : '';
			$rel_path  = $url_path;
			if ( '' !== $home_path && ( $rel_path === $home_path || 0 === strpos( $rel_path, $home_path . '/' ) ) ) {
				$rel_path = trim( substr( $rel_path, strlen( $home_path ) ), '/' );
			}

			if ( ! empty( $parsed_full['query'] ) && ( '' === $rel_path || 'index.php' === $rel_path ) ) {
				$query_vars = array();
				parse_str( $parsed_full['query'], $query_vars );
				if ( ! empty( $query_vars['page_id'] ) && is_numeric( $query_vars['page_id'] ) ) {
					$post_id = absint( $query_vars['page_id'] );
				} elseif ( ! empty( $query_vars['p'] ) && is_numeric( $query_vars['p'] ) ) {
					$post_id = absint( $query_vars['p'] );
				} elseif ( ! empty( $query_vars['pagename'] ) && is_string( $query_vars['pagename'] ) ) {
					$page = get_page_by_path( trim( $query_vars['pagename'], '/' ), OBJECT, 'page' );
					if ( $page instanceof WP_Post ) {
						$post_id = (int) $page->ID;
					}
				}
			}

			if ( $post_id <= 0 ) {
				$path_only_url = explode( '?', $url_no_fragment, 2 )[0];
				if ( $path_only_url !== $url_no_fragment && '' !== $path_only_url ) {
					$post_id = url_to_postid( $path_only_url );
				}
			}

			if ( $post_id <= 0 && '' !== $rel_path && 'index.php' !== $rel_path ) {
				$page = get_page_by_path( $rel_path, OBJECT, 'page' );
				if ( $page instanceof WP_Post ) {
					$post_id = (int) $page->ID;
				} elseif ( function_exists( 'wp_mem_feature_22_resolve_old_path' ) ) {
					// Coordinate with #22: preserve backlinks when citing pages are re-saved after a target moves.
					$resolved = wp_mem_feature_22_resolve_old_path( $rel_path );
					if ( 'unique' === $resolved['status'] && $resolved['page_id'] > 0 ) {
						$post_id = (int) $resolved['page_id'];
					}
				}
			}
		}

		if ( $post_id > 0 && in_array( get_post_type( $post_id ), array( 'page', 'post' ), true )
			&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $post_id ) ) ) {
			return (int) $post_id;
		}

		return 0;
	}
}

if ( ! function_exists( 'wp_mem_feature_26_extract_hrefs_from_html' ) ) {
	/**
	 * Extract anchor href attributes from an HTML snippet.
	 *
	 * @param string $html HTML string.
	 * @return array<string>
	 */
	function wp_mem_feature_26_extract_hrefs_from_html( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, 'href' ) ) {
			return array();
		}

		$hrefs = array();

		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $html );
			while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $href ) && '' !== $href ) {
					$hrefs[] = $href;
				}
			}
			return $hrefs;
		}

		if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $html, $matches ) ) {
			foreach ( $matches[1] as $index => $double_quoted ) {
				$value = '' !== $double_quoted ? $double_quoted : $matches[2][ $index ];
				if ( '' !== $value ) {
					$hrefs[] = $value;
				}
			}
		}

		return $hrefs;
	}
}

if ( ! function_exists( 'wp_mem_feature_26_collect_targets_from_blocks' ) ) {
	/**
	 * Recursively inspect parsed blocks to collect referenced page IDs.
	 *
	 * @param array $blocks     Parsed blocks.
	 * @param int   $source_id  Source page ID (excluded as self-reference).
	 * @param array $target_ids Reference map of target page IDs.
	 * @return void
	 */
	function wp_mem_feature_26_collect_targets_from_blocks( array $blocks, $source_id, array &$target_ids ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

			// Standalone page/post link blocks (e.g., core/navigation-link referencing a page or post).
			if (
				isset( $attrs['id'] ) &&
				is_numeric( $attrs['id'] ) &&
				(
					( isset( $attrs['type'] ) && in_array( $attrs['type'], array( 'page', 'post' ), true ) ) ||
					( isset( $block['blockName'] ) && 'core/navigation-link' === $block['blockName'] )
				)
			) {
				$candidate_id = absint( $attrs['id'] );
				if ( $candidate_id > 0 && $candidate_id !== $source_id && in_array( get_post_type( $candidate_id ), array( 'page', 'post' ), true )
					&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $candidate_id ) ) ) {
					$target_ids[ $candidate_id ] = $candidate_id;
				}
			}

			// Standalone button references carrying stable entity metadata (#25).
			if ( isset( $attrs['metadata']['wpMemTargetPageId'] ) && is_numeric( $attrs['metadata']['wpMemTargetPageId'] ) ) {
				$candidate_id = absint( $attrs['metadata']['wpMemTargetPageId'] );
				if ( $candidate_id > 0 && $candidate_id !== $source_id && in_array( get_post_type( $candidate_id ), array( 'page', 'post' ), true )
					&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $candidate_id ) ) ) {
					$target_ids[ $candidate_id ] = $candidate_id;
				}
			}

			// URL attributes on blocks (navigation-link, button, image links, etc.).
			foreach ( array( 'url', 'href' ) as $url_attr ) {
				if ( ! empty( $attrs[ $url_attr ] ) && is_string( $attrs[ $url_attr ] ) ) {
					$resolved_id = wp_mem_feature_26_resolve_internal_url_to_page_id( $attrs[ $url_attr ] );
					if ( $resolved_id > 0 && $resolved_id !== $source_id ) {
						$target_ids[ $resolved_id ] = $resolved_id;
					}
				}
			}

			// Inline links inside block HTML (href resolution + Gutenberg page entity attributes).
			if ( ! empty( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
				foreach ( wp_mem_feature_26_extract_hrefs_from_html( $block['innerHTML'] ) as $href ) {
					$resolved_id = wp_mem_feature_26_resolve_internal_url_to_page_id( $href );
					if ( $resolved_id > 0 && $resolved_id !== $source_id ) {
						$target_ids[ $resolved_id ] = $resolved_id;
					}
				}
				if ( class_exists( 'WP_HTML_Tag_Processor' ) && false !== stripos( $block['innerHTML'], 'data-id' ) ) {
					$processor = new WP_HTML_Tag_Processor( $block['innerHTML'] );
					while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
						$data_type = $processor->get_attribute( 'data-type' );
						$data_id   = $processor->get_attribute( 'data-id' );
						if ( is_string( $data_type ) && in_array( strtolower( trim( $data_type ) ), array( 'page', 'post' ), true ) && is_numeric( $data_id ) ) {
							$candidate_id = absint( $data_id );
							if ( $candidate_id > 0 && $candidate_id !== $source_id && in_array( get_post_type( $candidate_id ), array( 'page', 'post' ), true )
								&& ( ! function_exists( 'wp_mem_feature_22_is_record' ) || ! wp_mem_feature_22_is_record( $candidate_id ) ) ) {
								$target_ids[ $candidate_id ] = $candidate_id;
							}
						}
					}
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				wp_mem_feature_26_collect_targets_from_blocks( $block['innerBlocks'], $source_id, $target_ids );
			}
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_26_extract_target_page_ids' ) ) {
	/**
	 * Parse a page's block content and return deduplicated internal target page IDs.
	 *
	 * @param string $content   Post content.
	 * @param int    $source_id Source page ID.
	 * @return array<int>
	 */
	function wp_mem_feature_26_extract_target_page_ids( $content, $source_id ) {
		$source_id  = absint( $source_id );
		$target_ids = array();

		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return array();
		}

		if ( function_exists( 'parse_blocks' ) ) {
			$blocks = parse_blocks( $content );
			wp_mem_feature_26_collect_targets_from_blocks( $blocks, $source_id, $target_ids );
		} else {
			foreach ( wp_mem_feature_26_extract_hrefs_from_html( $content ) as $href ) {
				$resolved_id = wp_mem_feature_26_resolve_internal_url_to_page_id( $href );
				if ( $resolved_id > 0 && $resolved_id !== $source_id ) {
					$target_ids[ $resolved_id ] = $resolved_id;
				}
			}
		}

		unset( $target_ids[ $source_id ] );
		return array_values( $target_ids );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_update_reverse_index' ) ) {
	/**
	 * Diff previous and current outgoing target sets for a source page and update reverse index meta.
	 *
	 * @param int        $source_id   Source page ID.
	 * @param array<int> $new_targets New unique target page IDs.
	 * @return void
	 */
	function wp_mem_feature_26_update_reverse_index( $source_id, array $new_targets ) {
		$source_id   = absint( $source_id );
		$new_targets = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $new_targets ),
					static function ( $target_id ) use ( $source_id ) {
						return $target_id > 0 && $target_id !== $source_id;
					}
				)
			)
		);

		$previous_raw     = get_post_meta( $source_id, '_wp_mem_outgoing_links', true );
		$previous_targets = is_array( $previous_raw ) ? array_values( array_unique( array_map( 'absint', $previous_raw ) ) ) : array();

		$removed_targets = array_diff( $previous_targets, $new_targets );
		$added_targets   = array_diff( $new_targets, $previous_targets );

		foreach ( $removed_targets as $target_id ) {
			$sources = get_post_meta( $target_id, '_wp_mem_backlink_sources', true );
			if ( is_array( $sources ) ) {
				$updated_sources = array_values(
					array_filter(
						array_map( 'absint', $sources ),
						static function ( $id ) use ( $source_id ) {
							return $id > 0 && $id !== $source_id;
						}
					)
				);
				update_post_meta( $target_id, '_wp_mem_backlink_sources', $updated_sources );
			}
		}

		foreach ( $added_targets as $target_id ) {
			$sources   = get_post_meta( $target_id, '_wp_mem_backlink_sources', true );
			$sources   = is_array( $sources ) ? array_map( 'absint', $sources ) : array();
			$sources[] = $source_id;
			$sources   = array_values( array_unique( array_filter( $sources ) ) );
			update_post_meta( $target_id, '_wp_mem_backlink_sources', $sources );
		}

		update_post_meta( $source_id, '_wp_mem_outgoing_links', $new_targets );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_index_page' ) ) {
	/**
	 * Index a single page's outgoing links into the reverse backlinks index.
	 *
	 * @param int          $post_id Page ID.
	 * @param WP_Post|null $post    Optional page object.
	 * @return void
	 */
	function wp_mem_feature_26_index_page( $post_id, $post = null ) {
		$page = $post instanceof WP_Post ? $post : get_post( absint( $post_id ) );
		if ( ! ( $page instanceof WP_Post ) || ! in_array( $page->post_type, array( 'page', 'post' ), true ) ) {
			return;
		}
		if ( function_exists( 'wp_mem_feature_22_is_record' ) && wp_mem_feature_22_is_record( (int) $page->ID ) ) {
			return;
		}

		if ( in_array( $page->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			wp_mem_feature_26_update_reverse_index( $page->ID, array() );
			return;
		}

		$targets = wp_mem_feature_26_extract_target_page_ids( $page->post_content, $page->ID );
		wp_mem_feature_26_update_reverse_index( $page->ID, $targets );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_on_save_page' ) ) {
	/**
	 * Update backlinks index on page save.
	 *
	 * @param int     $post_id Page ID.
	 * @param WP_Post $post    Page object.
	 * @param bool    $update  Whether this is an existing page being updated.
	 * @return void
	 */
	function wp_mem_feature_26_on_save_page( $post_id, $post, $update ) {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		wp_mem_feature_26_index_page( $post_id, $post );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_on_trash_post' ) ) {
	/**
	 * Remove a trashed page from all target pages' backlink lists.
	 *
	 * @param int $post_id Trashed post ID.
	 * @return void
	 */
	function wp_mem_feature_26_on_trash_post( $post_id ) {
		if ( ! in_array( get_post_type( $post_id ), array( 'page', 'post' ), true ) ) {
			return;
		}

		wp_mem_feature_26_update_reverse_index( $post_id, array() );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_on_untrash_post' ) ) {
	/**
	 * Re-index a restored page or post after untrash.
	 *
	 * @param int $post_id Restored post ID.
	 * @return void
	 */
	function wp_mem_feature_26_on_untrash_post( $post_id ) {
		if ( ! in_array( get_post_type( $post_id ), array( 'page', 'post' ), true ) ) {
			return;
		}

		$page = get_post( $post_id );
		if ( $page instanceof WP_Post ) {
			$targets = wp_mem_feature_26_extract_target_page_ids( $page->post_content, $page->ID );
			wp_mem_feature_26_update_reverse_index( $page->ID, $targets );
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_26_on_delete_post' ) ) {
	/**
	 * Clean up both outgoing and incoming backlink references before permanent deletion.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	function wp_mem_feature_26_on_delete_post( $post_id ) {
		if ( ! in_array( get_post_type( $post_id ), array( 'page', 'post' ), true ) ) {
			return;
		}

		$post_id = absint( $post_id );

		// Remove this page as a source on all pages it linked to.
		wp_mem_feature_26_update_reverse_index( $post_id, array() );

		// Remove this page as a target from any sources that pointed to it.
		$incoming_sources = get_post_meta( $post_id, '_wp_mem_backlink_sources', true );
		if ( is_array( $incoming_sources ) ) {
			foreach ( $incoming_sources as $source_id ) {
				$source_id = absint( $source_id );
				$outgoing  = get_post_meta( $source_id, '_wp_mem_outgoing_links', true );
				if ( is_array( $outgoing ) ) {
					$updated = array_values(
						array_filter(
							array_map( 'absint', $outgoing ),
							static function ( $id ) use ( $post_id ) {
								return $id > 0 && $id !== $post_id;
							}
						)
					);
					update_post_meta( $source_id, '_wp_mem_outgoing_links', $updated );
				}
			}
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_26_maybe_index_existing_pages' ) ) {
	/**
	 * Perform a one-time backfill index of existing pages.
	 *
	 * @return void
	 */
	function wp_mem_feature_26_maybe_index_existing_pages() {
		if ( '2' === get_option( 'wp_mem_backlinks_index_version' ) ) {
			return;
		}

		$paged = 1;
		do {
			$query = new WP_Query(
				array(
					'post_type'              => array( 'page', 'post' ),
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => 100,
					'paged'                  => $paged,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
				)
			);

			foreach ( $query->posts as $page ) {
				wp_mem_feature_26_index_page( $page->ID, $page );
			}

			$count = count( $query->posts );
			++$paged;
		} while ( 100 === $count );

		update_option( 'wp_mem_backlinks_index_version', '2', false );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_get_visible_backlinks' ) ) {
	/**
	 * Return permission-filtered backlinks for a target page.
	 *
	 * @param int      $target_page_id Target page ID.
	 * @param int|null $user_id        Optional user ID (defaults to current user).
	 * @return array<array{id:int,title:string,url:string}>
	 */
	function wp_mem_feature_26_get_visible_backlinks( $target_page_id, $user_id = null ) {
		$target_page_id = absint( $target_page_id );
		if ( $target_page_id <= 0 ) {
			return array();
		}

		if ( ! wp_mem_feature_26_user_can_view_page( $target_page_id, $user_id ) ) {
			return array();
		}

		$raw_sources = get_post_meta( $target_page_id, '_wp_mem_backlink_sources', true );
		if ( ! is_array( $raw_sources ) || empty( $raw_sources ) ) {
			return array();
		}

		$seen      = array();
		$backlinks = array();

		foreach ( $raw_sources as $source_id ) {
			$source_id = absint( $source_id );
			if ( $source_id <= 0 || $source_id === $target_page_id || isset( $seen[ $source_id ] ) ) {
				continue;
			}
			$seen[ $source_id ] = true;

			$source = get_post( $source_id );
			if ( ! wp_mem_feature_26_user_can_view_page( $source, $user_id ) ) {
				continue;
			}

			$backlinks[] = array(
				'id'    => (int) $source->ID,
				'title' => get_the_title( $source ),
				'url'   => get_permalink( $source ),
			);
		}

		usort(
			$backlinks,
			static function ( $a, $b ) {
				return strcasecmp( $a['title'], $b['title'] );
			}
		);

		return $backlinks;
	}
}

if ( ! function_exists( 'wp_mem_feature_26_render_backlinks_markup' ) ) {
	/**
	 * Render an accessible Backlinks section for a page, hiding restricted sources completely.
	 *
	 * @param int $page_id Target page ID.
	 * @return string
	 */
	function wp_mem_feature_26_render_backlinks_markup( $page_id ) {
		// Shared by the automatic section and the dynamic block in rendered REST content.
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$backlinks = wp_mem_feature_26_get_visible_backlinks( $page_id );
		if ( empty( $backlinks ) ) {
			return '';
		}

		$items = '';
		foreach ( $backlinks as $item ) {
			$items .= sprintf(
				'<li><a href="%1$s">%2$s</a></li>',
				esc_url( $item['url'] ),
				esc_html( $item['title'] )
			);
		}

		return sprintf(
			'<aside class="wp-mem-backlinks" aria-label="%1$s"><h2 class="wp-mem-backlinks__heading">%2$s</h2><ul class="wp-mem-backlinks__list">%3$s</ul></aside>',
			esc_attr__( 'Backlinks', 'wp-mem' ),
			esc_html__( 'Backlinks', 'wp-mem' ),
			$items
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_26_maybe_append_backlinks' ) ) {
	/**
	 * Append the automatic permission-filtered Backlinks section to page HTML
	 * unless an explicit Backlinks block is already present.
	 *
	 * Shared by the singular frontend loop and the signed-in workspace reader.
	 *
	 * @param string      $content Rendered page HTML.
	 * @param WP_Post|int $post    Target page object or ID.
	 * @return string
	 */
	function wp_mem_feature_26_maybe_append_backlinks( $content, $post ) {
		$page = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
		if ( ! ( $page instanceof WP_Post ) || ! in_array( $page->post_type, array( 'page', 'post' ), true ) ) {
			return $content;
		}
		if ( function_exists( 'wp_mem_feature_22_is_record' ) && wp_mem_feature_22_is_record( (int) $page->ID ) ) {
			return $content;
		}

		if ( false !== strpos( $content, 'class="wp-mem-backlinks"' ) ) {
			return $content;
		}

		if ( function_exists( 'has_block' ) && has_block( 'wp-mem/backlinks', $page ) ) {
			return $content;
		}

		$markup = wp_mem_feature_26_render_backlinks_markup( $page->ID );
		if ( '' === $markup ) {
			return $content;
		}

		return '' === trim( $content ) ? $markup : $content . "\n" . $markup;
	}
}

if ( ! function_exists( 'wp_mem_feature_26_append_backlinks_to_content' ) ) {
	/**
	 * Append the permission-filtered Backlinks section to singular page content.
	 *
	 * @param string $content Page content HTML.
	 * @return string
	 */
	function wp_mem_feature_26_append_backlinks_to_content( $content ) {
		if ( is_admin() || ! is_singular( array( 'page', 'post' ) ) || ! is_main_query() || ! in_the_loop() ) {
			return $content;
		}

		$page_id = get_the_ID();
		if ( ! $page_id ) {
			return $content;
		}

		return wp_mem_feature_26_maybe_append_backlinks( $content, $page_id );
	}
}

if ( ! function_exists( 'wp_mem_feature_26_register_block_and_index' ) ) {
	/**
	 * Register the dynamic wp-mem/backlinks block and run one-time indexing if needed.
	 *
	 * @return void
	 */
	function wp_mem_feature_26_register_block_and_index() {
		if ( function_exists( 'register_block_type' ) ) {
			register_block_type(
				'wp-mem/backlinks',
				array(
					'api_version'     => 3,
					'title'           => __( 'Page Backlinks', 'wp-mem' ),
					'category'        => 'widgets',
					'render_callback' => static function () {
						$page_id = get_the_ID();
						return $page_id ? wp_mem_feature_26_render_backlinks_markup( $page_id ) : '';
					},
				)
			);
		}

		wp_mem_feature_26_maybe_index_existing_pages();
	}
}

if ( ! function_exists( 'wp_mem_feature_26_register_rest_routes' ) ) {
	/**
	 * Register REST API endpoint for permission-filtered backlinks.
	 *
	 * @return void
	 */
	function wp_mem_feature_26_register_rest_routes() {
		register_rest_route(
			'wp-mem/v1',
			'/pages/(?P<id>\d+)/backlinks',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_feature_26_rest_get_backlinks',
				'permission_callback' => 'wp_mem_feature_26_rest_permission',
				'args'                => array(
					'id' => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0;
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_26_rest_permission' ) ) {
	/**
	 * Permission callback for GET /wp-mem/v1/pages/{id}/backlinks.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	function wp_mem_feature_26_rest_permission( WP_REST_Request $request ) {
		$page_id = absint( $request['id'] );
		if ( ! is_user_logged_in() || ! wp_mem_feature_26_user_can_view_page( $page_id, get_current_user_id() ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to view backlinks for this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_26_rest_get_backlinks' ) ) {
	/**
	 * REST callback returning only backlinks the current reader is permitted to view.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	function wp_mem_feature_26_rest_get_backlinks( WP_REST_Request $request ) {
		$page_id   = absint( $request['id'] );
		$backlinks = wp_mem_feature_26_get_visible_backlinks( $page_id, get_current_user_id() );

		return rest_ensure_response(
			array(
				'pageId'    => $page_id,
				'count'     => count( $backlinks ),
				'backlinks' => $backlinks,
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_26_enqueue_editor_assets' ) ) {
	/**
	 * Enqueue the block editor sidebar panel displaying backlinks for the current page.
	 *
	 * @return void
	 */
	function wp_mem_feature_26_enqueue_editor_assets() {
		if ( ! defined( 'WP_MEM_URL' ) || ! defined( 'WP_MEM_DIR' ) ) {
			return;
		}

		$script_path = WP_MEM_DIR . 'assets/features/26.js';
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		wp_enqueue_script(
			'wp-mem-feature-26',
			WP_MEM_URL . 'assets/features/26.js',
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-editor' ),
			(string) filemtime( $script_path ),
			true
		);
	}
}

add_action( 'save_post_page', 'wp_mem_feature_26_on_save_page', 20, 3 );
add_action( 'save_post_post', 'wp_mem_feature_26_on_save_page', 20, 3 );
add_action( 'wp_trash_post', 'wp_mem_feature_26_on_trash_post', 20, 1 );
add_action( 'untrash_post', 'wp_mem_feature_26_on_untrash_post', 20, 1 );
add_action( 'before_delete_post', 'wp_mem_feature_26_on_delete_post', 20, 1 );
add_action( 'init', 'wp_mem_feature_26_register_block_and_index', 20 );
add_filter( 'the_content', 'wp_mem_feature_26_append_backlinks_to_content', 30 );
add_action( 'rest_api_init', 'wp_mem_feature_26_register_rest_routes' );
add_action( 'enqueue_block_editor_assets', 'wp_mem_feature_26_enqueue_editor_assets' );
