<?php
/**
 * Issue #24 / #491: Find readable private, internal, draft, and shared pages
 * with Gutenberg's `[[` shortcut and link picker while protecting privacy boundaries.
 *
 * Shares workspace read-permission checks and target lookup between the block
 * editor (`/wp-mem/v1/link-targets`) and MCP link abilities (`includes/abilities/blocks.php`)
 * without broadening public `/wp/v2/search`.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_feature_24_is_record' ) ) {
	/**
	 * Check whether a page post or ID is a database record rather than an ordinary page.
	 *
	 * @param WP_Post|int $post Candidate post object or ID.
	 * @return bool
	 */
	function wp_mem_feature_24_is_record( $post ) {
		$post_id = $post instanceof WP_Post ? (int) $post->ID : absint( $post );
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $post ) !== 0 ) {
			return true;
		}
		if ( function_exists( 'wp_mem_feature_22_is_record' ) && wp_mem_feature_22_is_record( $post_id ) ) {
			return true;
		}
		if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $post_id ) ) {
			return true;
		}
		return false;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_get_readable_target_page' ) ) {
	/**
	 * Validate that a target ID refers to a readable, non-trashed ordinary workspace page.
	 *
	 * Reuses the workspace read checks (including Internal pages, authorized Private
	 * pages, readable drafts, individual sharing grants, revocation, and password locks)
	 * and excludes trashed pages and database records.
	 *
	 * @param int      $target_id Candidate target page ID.
	 * @param int|null $user_id   Optional viewer user ID (defaults to current viewer).
	 * @return WP_Post|null
	 */
	function wp_mem_feature_24_get_readable_target_page( $target_id, $user_id = null ) {
		$target_id = absint( $target_id );
		if ( $target_id <= 0 || ! function_exists( 'get_post' ) ) {
			return null;
		}

		$post = get_post( $target_id );
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
			return null;
		}

		if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return null;
		}

		if ( wp_mem_feature_24_is_record( $post ) ) {
			return null;
		}

		$current_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$resolved_user   = null === $user_id ? $current_user_id : absint( $user_id );

		if ( $resolved_user <= 0 ) {
			return ( 'publish' === $post->post_status && empty( $post->post_password ) ) ? $post : null;
		}

		// Honor legacy explicit user allowlists on non-internal private pages consistently with #23/#26/#27.
		$is_private = ( 'private' === $post->post_status )
			|| ( function_exists( 'get_post_meta' ) && 'private' === get_post_meta( $post->ID, '_wp_mem_visibility', true ) );
		if ( $is_private && ! ( function_exists( 'wp_mem_is_internal_document' ) && wp_mem_is_internal_document( $post ) ) && function_exists( 'get_post_meta' ) ) {
			$allowed_users = get_post_meta( $post->ID, '_wp_mem_allowed_user_ids', true );
			if ( is_array( $allowed_users ) && ! empty( $allowed_users ) ) {
				$allowed_ids        = array_map( 'absint', $allowed_users );
				$is_author          = (int) $post->post_author === $resolved_user;
				$has_explicit_grant = function_exists( 'wp_mem_sharing_active_grant_level' ) && '' !== wp_mem_sharing_active_grant_level( $post->ID, $resolved_user );
				if ( ! $is_author && ! $has_explicit_grant && ! in_array( $resolved_user, $allowed_ids, true ) ) {
					return null;
				}
			}
		}

		if ( function_exists( 'wp_mem_feature_22_can_read_target' ) ) {
			return wp_mem_feature_22_can_read_target( $post, $resolved_user ) ? $post : null;
		}

		if ( $resolved_user === $current_user_id && function_exists( 'wp_mem_document_can_read' ) ) {
			return wp_mem_document_can_read( $post ) ? $post : null;
		}

		if ( function_exists( 'user_can' ) && ! user_can( $resolved_user, 'read' ) ) {
			return null;
		}

		if ( ! empty( $post->post_password ) && ( ! function_exists( 'user_can' ) || ! user_can( $resolved_user, 'edit_post', $post->ID ) ) ) {
			if ( $resolved_user !== $current_user_id || ! function_exists( 'post_password_required' ) || post_password_required( $post ) ) {
				return null;
			}
		}

		if ( function_exists( 'wp_mem_sharing_can' ) ) {
			return wp_mem_sharing_can( $post->ID, 'read', $resolved_user ) ? $post : null;
		}

		if ( in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			return ( function_exists( 'user_can' ) && user_can( $resolved_user, 'read_post', $post->ID ) ) ? $post : null;
		}

		return ( function_exists( 'user_can' ) && user_can( $resolved_user, 'edit_post', $post->ID ) ) ? $post : null;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_audience_rank' ) ) {
	/**
	 * Compute an audience width rank for comparing source and target pages.
	 *
	 * 3 = public (unlocked publish, or planned public draft/schedule)
	 * 2 = internal (site members, unlocked)
	 * 1 = private / draft / password-protected (narrowest)
	 *
	 * @param WP_Post $post           Page post object.
	 * @param bool    $use_planned    Whether to consider saved publication visibility on drafts/schedules.
	 * @return int
	 */
	function wp_mem_feature_24_audience_rank( WP_Post $post, $use_planned = false, $audience_override = '' ) {
		if ( ! empty( $post->post_password ) ) {
			return 1;
		}
		if ( 'publish' === $post->post_status ) {
			return 3;
		}
		if ( 'internal' === $audience_override && 'private' === $post->post_status ) {
			return 2;
		}
		if ( '' === $audience_override && function_exists( 'wp_mem_is_internal_document' ) && wp_mem_is_internal_document( $post ) ) {
			return 2;
		}
		if ( $use_planned && in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
			$planned = '' !== $audience_override
				? $audience_override
				: ( function_exists( 'wp_mem_document_visibility' ) ? wp_mem_document_visibility( $post ) : 'private' );
			if ( 'public' === $planned ) {
				return 3;
			}
			if ( 'internal' === $planned ) {
				return 2;
			}
		}
		return 1;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_source_has_wider_audience' ) ) {
	/**
	 * Determine whether a source document has (or may have) a wider audience than a target page.
	 *
	 * When true, generated labels and stored URLs must not disclose the restricted target's
	 * title or slug path in the source document's persisted content.
	 *
	 * @param WP_Post|null $source            Source document post (null treated conservatively as wider).
	 * @param WP_Post      $target            Target page post.
	 * @param string       $audience_override Optional incoming `_wp_mem_audience` override during save.
	 * @return bool
	 */
	function wp_mem_feature_24_source_has_wider_audience( $source, WP_Post $target, $audience_override = '' ) {
		// Nothing is wider than a publicly published unlocked page.
		if ( 'publish' === $target->post_status && empty( $target->post_password ) ) {
			return false;
		}

		if ( ! ( $source instanceof WP_Post ) ) {
			return true;
		}

		$source_rank = wp_mem_feature_24_audience_rank( $source, true, $audience_override );
		$target_rank = wp_mem_feature_24_audience_rank( $target, false );

		if ( $source_rank > $target_rank ) {
			return true;
		}

		// A shared private/draft source may be read by collaborators who cannot read a private target.
		if ( 1 === $target_rank && $source->ID > 0 && function_exists( 'wp_mem_tree_page_has_other_grants' ) ) {
			if ( wp_mem_tree_page_has_other_grants( $source, (int) $source->post_author ) ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_reference_target' ) ) {
	/**
	 * Build a privacy-safe URL and generated default label for referencing a target page.
	 *
	 * Non-public or password-protected targets always use an ID-based URL (`/?page_id=ID`)
	 * so their slug/path is never embedded in stored content. When the source document has
	 * a wider (or unknown) audience, the generated default label falls back to "Restricted page"
	 * and is resolved live at render time for authorized viewers.
	 *
	 * @param WP_Post      $target Readable target page.
	 * @param WP_Post|null $source Optional source page being edited.
	 * @return array{url:string,label:string,isPublic:bool}
	 */
	function wp_mem_feature_24_reference_target( WP_Post $target, $source = null ) {
		$safe_title = function_exists( 'wp_mem_document_safe_title' )
			? wp_mem_document_safe_title( $target )
			: trim( html_entity_decode( wp_strip_all_tags( (string) $target->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		if ( 'publish' === $target->post_status && empty( $target->post_password ) ) {
			return array(
				'url'      => (string) get_permalink( $target ),
				'label'    => $safe_title,
				'isPublic' => true,
			);
		}

		$wider = wp_mem_feature_24_source_has_wider_audience( $source, $target );

		return array(
			'url'      => add_query_arg( 'page_id', (int) $target->ID, home_url( '/' ) ),
			'label'    => $wider ? __( 'Restricted page', 'wp-mem' ) : $safe_title,
			'isPublic' => false,
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_search_link_targets' ) ) {
	/**
	 * Search readable, non-trashed ordinary workspace pages for linking.
	 *
	 * Paginates through candidate matches in deterministic batches so many inaccessible
	 * matches ordered before a readable page never hide the readable match, and never
	 * discloses inaccessible titles, paths, or counts.
	 *
	 * @param array<string, mixed> $input Search arguments: query, limit, page, excludePageId, sourcePageId.
	 * @return array{query:string,count:int,pages:array<int,array<string,mixed>>}
	 */
	function wp_mem_feature_24_search_link_targets( array $input = array() ) {
		$query        = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
		$limit        = isset( $input['limit'] ) ? max( 1, min( 50, (int) $input['limit'] ) ) : 20;
		$page         = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$exclude      = isset( $input['excludePageId'] ) ? absint( $input['excludePageId'] ) : 0;
		$source_id    = isset( $input['sourcePageId'] ) ? absint( $input['sourcePageId'] ) : 0;
		$source_post  = null;

		if ( $source_id > 0 && function_exists( 'wp_mem_document_get_page' ) ) {
			$candidate_source = wp_mem_document_get_page( $source_id );
			if ( $candidate_source instanceof WP_Post && function_exists( 'wp_mem_document_can_edit' ) && wp_mem_document_can_edit( $candidate_source ) ) {
				$source_post = $candidate_source;
			}
		}

		$needed      = $page * $limit;
		$batch_size  = 100;
		$max_batches = 50;
		$batch_page  = 1;
		$matched     = array();
		$needle      = strtolower( $query );

		do {
			$wp_args = array(
				'post_type'              => 'page',
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => $batch_size,
				'paged'                  => $batch_page,
				'orderby'                => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			);
			if ( '' !== $query ) {
				$wp_args['s'] = $query;
			}

			$wp_query    = new WP_Query( $wp_args );
			$batch_posts = is_array( $wp_query->posts ) ? $wp_query->posts : array();
			$batch_count = count( $batch_posts );

			foreach ( $batch_posts as $candidate ) {
				if ( ! ( $candidate instanceof WP_Post ) ) {
					continue;
				}
				if ( $exclude > 0 && (int) $candidate->ID === $exclude ) {
					continue;
				}

				$readable = wp_mem_feature_24_get_readable_target_page( (int) $candidate->ID );
				if ( ! $readable ) {
					continue;
				}

				$title = function_exists( 'wp_mem_document_safe_title' )
					? wp_mem_document_safe_title( $readable )
					: wp_strip_all_tags( (string) $readable->post_title );

				if ( '' !== $needle && false === stripos( $title, $needle ) && false === stripos( (string) $readable->post_name, $needle ) ) {
					continue;
				}

				$reference = wp_mem_feature_24_reference_target( $readable, $source_post );
				$matched[] = array(
					'id'              => (int) $readable->ID,
					'title'           => $title,
					'url'             => $reference['url'],
					'status'          => (string) $readable->post_status,
					'visibility'      => function_exists( 'wp_mem_document_visibility' )
						? wp_mem_document_visibility( $readable )
						: ( 'publish' === $readable->post_status ? 'public' : 'private' ),
					'type'            => 'post',
					'subtype'         => 'page',
					'completionLabel' => $reference['label'],
				);

				if ( count( $matched ) >= $needed ) {
					break 2;
				}
			}

			++$batch_page;
		} while ( $batch_count === $batch_size && $batch_page <= $max_batches );

		$offset  = ( $page - 1 ) * $limit;
		$results = array_slice( $matched, $offset, $limit );

		return array(
			'query' => $query,
			'count' => count( $results ),
			'pages' => array_values( $results ),
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_parse_anchor_attrs' ) ) {
	/**
	 * Parse HTML attributes from an opening anchor tag attribute string.
	 *
	 * @param string $attr_string Raw attribute substring.
	 * @return array<string, string>
	 */
	function wp_mem_feature_24_parse_anchor_attrs( $attr_string ) {
		$attrs = array();
		if ( preg_match_all( '/([a-zA-Z0-9:_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', (string) $attr_string, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$name           = strtolower( $match[1] );
				$value          = '' !== $match[2] ? $match[2] : ( $match[3] ?? '' );
				$attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return $attrs;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_extract_fragment' ) ) {
	/**
	 * Extract a non-workspace URL fragment (such as `#block-b-...` or `#section`) if present.
	 *
	 * @param string $href Candidate href string.
	 * @return string Fragment with leading `#`, or empty string.
	 */
	function wp_mem_feature_24_extract_fragment( $href ) {
		$href = trim( (string) $href );
		if ( '' === $href || false === strpos( $href, '#' ) ) {
			return '';
		}
		$parts = explode( '#', $href, 2 );
		$frag  = isset( $parts[1] ) ? trim( $parts[1] ) : '';
		if ( '' === $frag || 0 === strpos( $frag, '/read/' ) || 0 === strpos( $frag, '/edit/' ) ) {
			return '';
		}
		return '#' . $frag;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_is_workspace_hash_route' ) ) {
	/**
	 * Check whether an href is an explicit workspace reader hash route (`#/read/{id}`).
	 *
	 * @param string $href Candidate href string.
	 * @return bool
	 */
	function wp_mem_feature_24_is_workspace_hash_route( $href ) {
		$href = trim( (string) $href );
		if ( 1 === preg_match( '~^#/(?:read|edit)/[1-9]\d*(?:$|[/?#])~', $href ) ) {
			return true;
		}
		$fragment = function_exists( 'wp_parse_url' ) ? wp_parse_url( $href, PHP_URL_FRAGMENT ) : null;
		return is_string( $fragment ) && 1 === preg_match( '~^/(?:read|edit)/[1-9]\d*(?:$|[/?#])~', $fragment );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_resolve_anchor_target' ) ) {
	/**
	 * Determine whether an inline anchor references an internal WordPress page.
	 *
	 * @param array<string, string> $attrs Parsed anchor attributes.
	 * @return array{is_internal_page:bool,page_id:int}
	 */
	function wp_mem_feature_24_resolve_anchor_target( array $attrs ) {
		$not_page = array(
			'is_internal_page' => false,
			'page_id'          => 0,
		);

		$href = isset( $attrs['href'] ) ? trim( (string) $attrs['href'] ) : '';

		// Prefer explicit Gutenberg page entity attributes when present.
		if ( isset( $attrs['data-type'], $attrs['data-id'] ) && 'page' === strtolower( trim( $attrs['data-type'] ) ) && is_numeric( $attrs['data-id'] ) ) {
			$pid  = absint( $attrs['data-id'] );
			$post = $pid > 0 && function_exists( 'get_post' ) ? get_post( $pid ) : null;
			if ( ! $post ) {
				return array(
					'is_internal_page' => true,
					'page_id'          => 0,
				);
			}
			if ( 'page' === $post->post_type && ! wp_mem_feature_24_is_record( $post ) ) {
				return array(
					'is_internal_page' => true,
					'page_id'          => $pid,
				);
			}
		}

		if ( '' !== $href && function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
			return wp_mem_feature_25_resolve_url_to_page_info( $href );
		}

		return $not_page;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_is_generated_label' ) ) {
	/**
	 * Check whether an inline link's visible text matches a generated target label
	 * (the target's current title, a recorded previous title, its slug/URL, or "Restricted page")
	 * as opposed to deliberate custom author link text.
	 *
	 * @param string       $plain_label Normalized plain-text link label.
	 * @param WP_Post|null $target      Target page object (may be unreadable to viewer).
	 * @param int          $target_id   Target page ID.
	 * @return bool
	 */
	function wp_mem_feature_24_is_generated_label( $plain_label, $target, $target_id ) {
		$plain_label = trim( (string) $plain_label );
		$restricted  = function_exists( '__' ) ? __( 'Restricted page', 'wp-mem' ) : 'Restricted page';

		if ( '' === $plain_label || 'Restricted page' === $plain_label || $restricted === $plain_label ) {
			return true;
		}

		if ( $target_id > 0 && false !== stripos( $plain_label, 'page_id=' . $target_id ) ) {
			return true;
		}

		if ( ! ( $target instanceof WP_Post ) ) {
			return false;
		}

		$clean_title = function_exists( 'wp_mem_feature_25_clean_title' )
			? wp_mem_feature_25_clean_title( (string) $target->post_title )
			: trim( wp_strip_all_tags( (string) $target->post_title ) );

		if ( '' !== $clean_title && 0 === strcasecmp( $plain_label, $clean_title ) ) {
			return true;
		}

		if ( defined( 'WP_MEM_PREVIOUS_TITLES_META' ) && function_exists( 'get_post_meta' ) ) {
			$previous = get_post_meta( (int) $target->ID, WP_MEM_PREVIOUS_TITLES_META, true );
			if ( is_array( $previous ) ) {
				foreach ( $previous as $prev_title ) {
					if ( is_string( $prev_title ) && '' !== $prev_title && 0 === strcasecmp( $plain_label, $prev_title ) ) {
						return true;
					}
				}
			}
		}

		$slug = trim( (string) $target->post_name );
		if ( '' !== $slug && ( 0 === strcasecmp( $plain_label, $slug ) || false !== stripos( $plain_label, '/' . $slug ) ) ) {
			return true;
		}

		return false;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_replace_anchor_href' ) ) {
	/**
	 * Safely replace the href attribute inside an opening anchor tag string.
	 *
	 * @param string $open_tag Complete `<a ...>` opening tag.
	 * @param string $new_href New URL value.
	 * @return string
	 */
	function wp_mem_feature_24_replace_anchor_href( $open_tag, $new_href ) {
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $open_tag );
			if ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
				$processor->set_attribute( 'href', $new_href );
				return $processor->get_updated_html();
			}
		}
		if ( preg_match( '/\bhref\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', $open_tag ) ) {
			return (string) preg_replace(
				'/(\bhref\s*=\s*)(?:"[^"]*"|\'[^\']*\')/i',
				'$1"' . esc_url( $new_href ) . '"',
				$open_tag,
				1
			);
		}
		return substr( $open_tag, 0, -1 ) . ' href="' . esc_url( $new_href ) . '">';
	}
}

if ( ! function_exists( 'wp_mem_feature_24_resolve_inline_links_html' ) ) {
	/**
	 * Resolve inline internal page links for the current viewer.
	 *
	 * - Authorized viewers get current destination URLs (surviving moves) and live titles
	 *   for generated/restricted labels while preserving deliberate custom link text.
	 * - Unauthorized viewers never receive href paths/slugs or generated titles for
	 *   restricted/trashed/revoked targets; custom prose remains non-linking text.
	 * - External URLs, mentions, standalone buttons, navigation links, and backlinks are untouched.
	 *
	 * @param string   $html    Rendered HTML snippet.
	 * @param int|null $user_id Optional viewer user ID (defaults to current viewer).
	 * @return string
	 */
	function wp_mem_feature_24_resolve_inline_links_html( $html, $user_id = null ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		// Protect any existing backlinks aside from being rewritten.
		$placeholders = array();
		$working      = (string) preg_replace_callback(
			'#<aside\b[^>]*\bclass\s*=\s*(?:"[^"]*\bwp-mem-backlinks\b[^"]*"|\'[^\']*\bwp-mem-backlinks\b[^\']*\')[^>]*>.*?</aside>#is',
			static function ( $match ) use ( &$placeholders ) {
				$key                  = '<!--WP_MEM_BL_' . count( $placeholders ) . '-->';
				$placeholders[ $key ] = $match[0];
				return $key;
			},
			$html
		);

		$resolved = preg_replace_callback(
			'/<a\b([^>]*)>(.*?)<\/a>/is',
			static function ( $matches ) use ( $user_id ) {
				$full_tag   = $matches[0];
				$attr_str   = $matches[1];
				$inner_html = $matches[2];
				$attrs      = wp_mem_feature_24_parse_anchor_attrs( $attr_str );
				$classes    = ' ' . strtolower( (string) ( $attrs['class'] ?? '' ) ) . ' ';

				// Leave mentions (#66), buttons (#25), and navigation links (#25) to their dedicated handlers.
				if ( false !== strpos( $classes, ' wp-mem-mention ' )
					|| false !== strpos( $classes, ' wp-block-button__link ' )
					|| false !== strpos( $classes, ' wp-block-navigation-item__content ' ) ) {
					return $full_tag;
				}

				$target_info = wp_mem_feature_24_resolve_anchor_target( $attrs );
				if ( ! $target_info['is_internal_page'] ) {
					return $full_tag;
				}

				$target_id   = (int) $target_info['page_id'];
				$href        = (string) ( $attrs['href'] ?? '' );
				$plain_label = function_exists( 'wp_mem_feature_25_clean_title' )
					? wp_mem_feature_25_clean_title( $inner_html )
					: trim( wp_strip_all_tags( $inner_html ) );

				$readable = wp_mem_feature_24_get_readable_target_page( $target_id, $user_id );
				if ( $readable instanceof WP_Post ) {
					$open_tag = '<a' . $attr_str . '>';

					// Keep explicit workspace hash links as-is; refresh other internal URLs to survive moves.
					if ( ! wp_mem_feature_24_is_workspace_hash_route( $href ) ) {
						$fragment   = wp_mem_feature_24_extract_fragment( $href );
						$target_url = (string) get_permalink( $readable ) . $fragment;
						if ( '' !== $target_url ) {
							$open_tag = wp_mem_feature_24_replace_anchor_href( $open_tag, $target_url );
						}
					}

					// Refresh generated placeholders/previous titles while keeping deliberate custom text intact.
					$current_title = function_exists( 'wp_mem_document_safe_title' )
						? wp_mem_document_safe_title( $readable )
						: wp_strip_all_tags( (string) $readable->post_title );
					$restricted    = __( 'Restricted page', 'wp-mem' );
					$next_inner    = $inner_html;

					if ( 'Restricted page' === $plain_label || $restricted === $plain_label ) {
						$next_inner = esc_html( $current_title );
					} elseif ( wp_strip_all_tags( $inner_html ) === $inner_html && defined( 'WP_MEM_PREVIOUS_TITLES_META' ) ) {
						$previous = get_post_meta( (int) $readable->ID, WP_MEM_PREVIOUS_TITLES_META, true );
						if ( is_array( $previous ) && in_array( $plain_label, $previous, true ) ) {
							$next_inner = esc_html( $current_title );
						}
					}

					return $open_tag . $next_inner . '</a>';
				}

				// Viewer cannot read target: strip link destination and mask any generated title.
				$raw_target = $target_id > 0 && function_exists( 'get_post' ) ? get_post( $target_id ) : null;
				if ( wp_mem_feature_24_is_generated_label( $plain_label, $raw_target, $target_id ) ) {
					return '<span class="wp-mem-restricted-link" aria-disabled="true">' . esc_html__( 'Restricted page', 'wp-mem' ) . '</span>';
				}

				return '<span class="wp-mem-restricted-link" aria-disabled="true">' . $inner_html . '</span>';
			},
			$working
		);

		$output = is_string( $resolved ) ? $resolved : $working;
		if ( ! empty( $placeholders ) ) {
			$output = strtr( $output, $placeholders );
		}
		return $output;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_filter_rendered_block' ) ) {
	/**
	 * Filter rendered Gutenberg blocks to resolve and protect inline page links.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @param array  $block         Parsed block array.
	 * @return string
	 */
	function wp_mem_feature_24_filter_rendered_block( $block_content, $block = array() ) {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return $block_content;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only REST context check; core REST server enforces request authentication.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === $_GET['context'] ) {
			return $block_content;
		}

		$block_name = is_array( $block ) && isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( in_array( $block_name, array( 'core/navigation', 'core/navigation-link', 'core/button', 'core/buttons', 'wp-mem/backlinks' ), true ) ) {
			return $block_content;
		}

		return wp_mem_feature_24_resolve_inline_links_html( $block_content );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_filter_classic_content' ) ) {
	/**
	 * Filter non-block classic page content so inline page links obey the same privacy rules.
	 *
	 * @param string $content Rendered post content.
	 * @return string
	 */
	function wp_mem_feature_24_filter_classic_content( $content ) {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return $content;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only REST context check; core REST server enforces request authentication.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === $_GET['context'] ) {
			return $content;
		}
		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			return $content;
		}
		return wp_mem_feature_24_resolve_inline_links_html( $content );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_protect_saved_links' ) ) {
	/**
	 * Protect restricted target URLs and generated labels in persisted content on save.
	 *
	 * Keeps ID-based URLs (`/?page_id=ID`) for non-public targets so pretty slugs are not
	 * stored in source markup, and replaces generated target titles with "Restricted page"
	 * when the source document has a wider audience than the target page.
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be written.
	 * @param array<string, mixed> $postarr Raw post array.
	 * @return array<string, mixed>
	 */
	function wp_mem_feature_24_protect_saved_links( $data, $postarr ) {
		if ( ! is_array( $data ) || ! isset( $data['post_type'], $data['post_content'] ) ) {
			return $data;
		}
		if ( ! in_array( $data['post_type'], array( 'page', 'post' ), true ) ) {
			return $data;
		}
		if ( isset( $data['post_status'] ) && in_array( $data['post_status'], array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return $data;
		}

		$raw_content = (string) $data['post_content'];
		if ( false === stripos( $raw_content, '<a' ) ) {
			return $data;
		}

		$content           = function_exists( 'wp_unslash' ) ? wp_unslash( $raw_content ) : $raw_content;
		$post_id           = isset( $postarr['ID'] ) ? absint( $postarr['ID'] ) : 0;
		$audience_override = isset( $postarr['meta_input']['_wp_mem_audience'] ) && is_string( $postarr['meta_input']['_wp_mem_audience'] )
			? sanitize_key( $postarr['meta_input']['_wp_mem_audience'] )
			: '';

		// Build a virtual source snapshot reflecting the post status/audience being saved.
		$source_snapshot                = new WP_Post( new stdClass() );
		$source_snapshot->ID            = $post_id;
		$source_snapshot->post_type     = (string) $data['post_type'];
		$source_snapshot->post_status   = (string) ( $data['post_status'] ?? 'draft' );
		$source_snapshot->post_password = (string) ( $data['post_password'] ?? '' );
		$source_snapshot->post_author   = (int) ( $data['post_author'] ?? ( function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 ) );

		$updated = preg_replace_callback(
			'/<a\b([^>]*)>(.*?)<\/a>/is',
			static function ( $matches ) use ( $source_snapshot, $audience_override ) {
				$full_tag   = $matches[0];
				$attr_str   = $matches[1];
				$inner_html = $matches[2];
				$attrs      = wp_mem_feature_24_parse_anchor_attrs( $attr_str );
				$classes    = ' ' . strtolower( (string) ( $attrs['class'] ?? '' ) ) . ' ';

				if ( false !== strpos( $classes, ' wp-mem-mention ' )
					|| false !== strpos( $classes, ' wp-block-button__link ' )
					|| false !== strpos( $classes, ' wp-block-navigation-item__content ' ) ) {
					return $full_tag;
				}

				$target_info = wp_mem_feature_24_resolve_anchor_target( $attrs );
				if ( ! $target_info['is_internal_page'] || $target_info['page_id'] <= 0 ) {
					return $full_tag;
				}

				$target = function_exists( 'get_post' ) ? get_post( (int) $target_info['page_id'] ) : null;
				if ( ! ( $target instanceof WP_Post ) || 'page' !== $target->post_type || wp_mem_feature_24_is_record( $target ) ) {
					return $full_tag;
				}

				// Public unlocked targets need no rewriting.
				if ( 'publish' === $target->post_status && empty( $target->post_password ) ) {
					return $full_tag;
				}

				$href     = (string) ( $attrs['href'] ?? '' );
				$open_tag = '<a' . $attr_str . '>';
				$changed  = false;

				// Never persist a restricted target's pretty slug path; use ID-based URL.
				if ( ! wp_mem_feature_24_is_workspace_hash_route( $href ) ) {
					$fragment = wp_mem_feature_24_extract_fragment( $href );
					$safe_url = add_query_arg( 'page_id', (int) $target->ID, home_url( '/' ) ) . $fragment;
					if ( $href !== $safe_url ) {
						$open_tag = wp_mem_feature_24_replace_anchor_href( $open_tag, $safe_url );
						$changed  = true;
					}
				}

				$next_inner = $inner_html;
				if ( wp_mem_feature_24_source_has_wider_audience( $source_snapshot, $target, $audience_override ) ) {
					$plain_label = function_exists( 'wp_mem_feature_25_clean_title' )
						? wp_mem_feature_25_clean_title( $inner_html )
						: trim( wp_strip_all_tags( $inner_html ) );
					if ( wp_mem_feature_24_is_generated_label( $plain_label, $target, (int) $target->ID ) ) {
						$safe_label = esc_html__( 'Restricted page', 'wp-mem' );
						if ( $next_inner !== $safe_label ) {
							$next_inner = $safe_label;
							$changed    = true;
						}
					}
				}

				return $changed ? ( $open_tag . $next_inner . '</a>' ) : $full_tag;
			},
			$content
		);

		if ( is_string( $updated ) && $updated !== $content ) {
			$data['post_content'] = function_exists( 'wp_slash' ) ? wp_slash( $updated ) : $updated;
		}

		return $data;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_rest_permission' ) ) {
	/**
	 * Permission callback for GET /wp-mem/v1/link-targets.
	 *
	 * Authenticated workspace readers only; public search remains separate and narrow.
	 *
	 * @return true|WP_Error
	 */
	function wp_mem_feature_24_rest_permission() {
		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			return new WP_Error(
				'wp_mem_link_targets_unauthorized',
				__( 'Authentication required.', 'wp-mem' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_rest_search' ) ) {
	/**
	 * REST callback for GET /wp-mem/v1/link-targets.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	function wp_mem_feature_24_rest_search( WP_REST_Request $request ) {
		$result = wp_mem_feature_24_search_link_targets(
			array(
				'query'         => (string) $request->get_param( 'search' ),
				'limit'         => (int) $request->get_param( 'per_page' ),
				'page'          => (int) $request->get_param( 'page' ),
				'excludePageId' => (int) $request->get_param( 'exclude' ),
				'sourcePageId'  => (int) $request->get_param( 'source_id' ),
			)
		);

		return rest_ensure_response( $result );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_register_rest_routes' ) ) {
	/**
	 * Register the authenticated block-editor link target lookup route.
	 *
	 * @return void
	 */
	function wp_mem_feature_24_register_rest_routes() {
		register_rest_route(
			'wp-mem/v1',
			'/link-targets',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_feature_24_rest_search',
				'permission_callback' => 'wp_mem_feature_24_rest_permission',
				'args'                => array(
					'search'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'per_page'  => array(
						'type'              => 'integer',
						'default'           => 20,
						'sanitize_callback' => 'absint',
					),
					'page'      => array(
						'type'              => 'integer',
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'exclude'   => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'source_id' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_enqueue_editor_assets' ) ) {
	/**
	 * Enqueue the block editor integration connecting Gutenberg's `[[` shortcut
	 * and link picker to permission-checked workspace page lookup.
	 *
	 * @return void
	 */
	function wp_mem_feature_24_enqueue_editor_assets() {
		if ( ! defined( 'WP_MEM_URL' ) || ! defined( 'WP_MEM_DIR' ) ) {
			return;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			return;
		}

		$script_path = WP_MEM_DIR . 'assets/features/24.js';
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		wp_enqueue_script(
			'wp-mem-feature-24',
			WP_MEM_URL . 'assets/features/24.js',
			array( 'wp-hooks', 'wp-api-fetch', 'wp-element', 'wp-url', 'wp-data' ),
			(string) filemtime( $script_path ),
			true
		);
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_feature_24_register_rest_routes' );
	add_action( 'enqueue_block_editor_assets', 'wp_mem_feature_24_enqueue_editor_assets' );
	add_filter( 'render_block', 'wp_mem_feature_24_filter_rendered_block', 15, 2 );
	add_filter( 'the_content', 'wp_mem_feature_24_filter_classic_content', 20 );
	add_filter( 'wp_insert_post_data', 'wp_mem_feature_24_protect_saved_links', 25, 2 );
}
