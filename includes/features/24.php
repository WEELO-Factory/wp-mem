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

if ( class_exists( 'WP_HTML_Tag_Processor' ) && ! class_exists( 'WP_Mem_Feature_24_Anchor_Scanner' ) ) {
	/**
	 * Core-parser-backed HTML5 anchor scanner built on WP_HTML_Tag_Processor.
	 *
	 * Handles arbitrary quoted attributes (including `>` inside quoted values),
	 * HTML comments, and `<aside class="wp-mem-backlinks">` exclusions without
	 * relying on fragile tag regexes.
	 */
	class WP_Mem_Feature_24_Anchor_Scanner extends WP_HTML_Tag_Processor {
		/**
		 * Return the exact byte span of the current token using core bookmarks.
		 *
		 * @return array{start:int,length:int}|null
		 */
		protected function current_token_span(): ?array {
			if ( ! $this->set_bookmark( 'wp_mem_24_span' ) ) {
				return null;
			}
			$span = isset( $this->bookmarks['wp_mem_24_span'] ) ? $this->bookmarks['wp_mem_24_span'] : null;
			$this->release_bookmark( 'wp_mem_24_span' );
			if ( ! is_object( $span ) || ! isset( $span->start, $span->length ) ) {
				return null;
			}
			return array(
				'start'  => (int) $span->start,
				'length' => (int) $span->length,
			);
		}

		/**
		 * Collect all inline `<a>` elements outside `.wp-mem-backlinks` asides with
		 * exact byte ranges and core-decoded attributes.
		 *
		 * @return array<int, array{open_start:int,open_end:int,close_start:int,close_end:int,attrs:array<string,string>}>
		 */
		public function collect_anchors(): array {
			$anchors         = array();
			$backlinks_depth = 0;
			$open_anchor     = null;

			while ( $this->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
				$tag       = strtoupper( (string) $this->get_tag() );
				$is_closer = $this->is_tag_closer();

				if ( 'A' !== $tag && null !== $open_anchor && ! isset( $open_anchor['limit'] ) ) {
					$span = $this->current_token_span();
					if ( null !== $span ) {
						wp_mem_feature_24_track_label_tag( $open_anchor, strtolower( $tag ), $is_closer, $span['start'], $span['start'] + $span['length'] );
					}
				}

				if ( 'ASIDE' === $tag ) {
					if ( ! $is_closer ) {
						if ( $backlinks_depth > 0 || true === $this->has_class( 'wp-mem-backlinks' ) ) {
							++$backlinks_depth;
						}
					} elseif ( $backlinks_depth > 0 ) {
						--$backlinks_depth;
					}
					continue;
				}

				if ( $backlinks_depth > 0 || 'A' !== $tag ) {
					continue;
				}

				$span = $this->current_token_span();
				if ( null === $span ) {
					continue;
				}

				if ( ! $is_closer ) {
					if ( null !== $open_anchor ) {
						$anchors[] = wp_mem_feature_24_unclosed_anchor( $this->html, $open_anchor, $span['start'] );
					}

					$attrs = array();
					foreach ( array( 'href', 'data-type', 'data-id', 'class' ) as $attr_name ) {
						$val = $this->get_attribute( $attr_name );
						if ( is_string( $val ) ) {
							$attrs[ $attr_name ] = $val;
						}
					}

					$open_anchor = array(
						'open_start' => $span['start'],
						'open_end'   => $span['start'] + $span['length'],
						'attrs'      => $attrs,
					);
				} elseif ( null !== $open_anchor ) {
					unset( $open_anchor['inline'], $open_anchor['limit'] );
					$open_anchor['close_start'] = $span['start'];
					$open_anchor['close_end']   = $span['start'] + $span['length'];
					$anchors[]                  = $open_anchor;
					$open_anchor                = null;
				}
			}

			if ( null !== $open_anchor ) {
				$anchors[] = wp_mem_feature_24_unclosed_anchor( $this->html, $open_anchor, strlen( $this->html ) );
			}

			return $anchors;
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_24_is_record' ) ) {
	/**
	 * Check whether a page post or ID is a database record rather than an ordinary page.
	 *
	 * @param WP_Post|int $post Candidate post object or ID.
	 */
	function wp_mem_feature_24_is_record( mixed $post ): bool {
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
	 * Reuses the workspace's actual read permission decision (including Internal pages,
	 * authorized Private pages, readable drafts, individual sharing grants, revocation,
	 * and password locks) and excludes trashed pages, auto-drafts, and database records.
	 *
	 * @param int      $target_id Candidate target page ID.
	 * @param int|null $user_id   Optional viewer user ID (defaults to current viewer).
	 */
	function wp_mem_feature_24_get_readable_target_page( int $target_id, ?int $user_id = null ): ?WP_Post {
		$target_id = absint( $target_id );
		if ( $target_id <= 0 || ! function_exists( 'get_post' ) ) {
			return null;
		}

		$post = get_post( $target_id );
		if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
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

if ( ! function_exists( 'wp_mem_feature_24_get_editable_source_post' ) ) {
	/**
	 * Resolve a caller-supplied source document ID for audience comparison while authoring.
	 *
	 * Accepts normal editable workspace documents plus an authenticated author's own
	 * editable Gutenberg `auto-draft` page/post without making `auto-draft` posts link
	 * targets or widening access for other users.
	 *
	 * @param int $source_id Candidate source post ID.
	 */
	function wp_mem_feature_24_get_editable_source_post( int $source_id ): ?WP_Post {
		$source_id = absint( $source_id );
		if ( $source_id <= 0 || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			return null;
		}

		$candidate = function_exists( 'wp_mem_document_get_page' )
			? wp_mem_document_get_page( $source_id )
			: ( function_exists( 'get_post' ) ? get_post( $source_id ) : null );

		if ( ! ( $candidate instanceof WP_Post ) ) {
			return null;
		}

		if ( function_exists( 'wp_mem_document_can_edit' ) && wp_mem_document_can_edit( $candidate ) ) {
			return $candidate;
		}

		// Allow only the authenticated author's own editable new Gutenberg auto-draft as source context.
		if ( 'auto-draft' === $candidate->post_status
			&& in_array( $candidate->post_type, array( 'page', 'post' ), true )
			&& ! wp_mem_feature_24_is_record( $candidate )
			&& (int) $candidate->post_author === (int) get_current_user_id()
			&& current_user_can( 'edit_post', $candidate->ID ) ) {
			return $candidate;
		}

		return null;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_audience_rank' ) ) {
	/**
	 * Compute an audience width rank for comparing source and target pages.
	 *
	 * 3 = public (unlocked publish, or planned public draft/auto-draft/schedule)
	 * 2 = internal (site members, unlocked)
	 * 1 = private / draft / auto-draft / password-protected (narrowest)
	 *
	 * @param WP_Post $post              Page post object.
	 * @param bool    $use_planned       Whether to consider saved publication visibility on drafts/auto-drafts/schedules.
	 * @param string  $audience_override Optional incoming `_wp_mem_audience` override during save.
	 */
	function wp_mem_feature_24_audience_rank( WP_Post $post, bool $use_planned = false, string $audience_override = '' ): int {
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
		if ( $use_planned && in_array( $post->post_status, array( 'auto-draft', 'draft', 'pending', 'future' ), true ) ) {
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
	 */
	function wp_mem_feature_24_source_has_wider_audience( mixed $source, WP_Post $target, string $audience_override = '' ): bool {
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
	function wp_mem_feature_24_reference_target( WP_Post $target, ?WP_Post $source = null ): array {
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

		$wider    = wp_mem_feature_24_source_has_wider_audience( $source, $target );
		$id_param = 'post' === $target->post_type ? 'p' : 'page_id';

		return array(
			'url'      => add_query_arg( $id_param, (int) $target->ID, home_url( '/' ) ),
			'label'    => $wider ? __( 'Restricted page', 'wp-mem' ) : $safe_title,
			'isPublic' => false,
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_parse_exclude_ids' ) ) {
	/**
	 * Normalize single, comma-separated, or array exclude page IDs into a unique positive-int set.
	 *
	 * @param mixed $raw Single ID, comma-separated string, or array of IDs.
	 * @return array<int, bool> Map keyed by positive page ID.
	 */
	function wp_mem_feature_24_parse_exclude_ids( mixed $raw ): array {
		$excluded = array();
		if ( is_int( $raw ) || is_numeric( $raw ) ) {
			$id = absint( $raw );
			if ( $id > 0 ) {
				$excluded[ $id ] = true;
			}
			return $excluded;
		}
		$items = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		foreach ( $items as $item ) {
			foreach ( explode( ',', (string) $item ) as $part ) {
				$id = absint( trim( $part ) );
				if ( $id > 0 ) {
					$excluded[ $id ] = true;
				}
			}
		}
		return $excluded;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_parse_subtypes' ) ) {
	/**
	 * Normalize requested workspace target subtypes into a subset of ['page', 'post'].
	 *
	 * @param mixed $raw Single subtype, comma-separated list, or array.
	 * @return string[]
	 */
	function wp_mem_feature_24_parse_subtypes( mixed $raw ): array {
		$allowed = array( 'page', 'post' );
		if ( empty( $raw ) ) {
			return $allowed;
		}
		$items  = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$parsed = array();
		foreach ( $items as $item ) {
			foreach ( explode( ',', (string) $item ) as $part ) {
				$token = strtolower( trim( $part ) );
				if ( 'any' === $token ) {
					return $allowed;
				}
				if ( in_array( $token, $allowed, true ) && ! in_array( $token, $parsed, true ) ) {
					$parsed[] = $token;
				}
			}
		}
		return empty( $parsed ) ? $allowed : $parsed;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_search_link_targets' ) ) {
	/**
	 * Search readable, non-trashed ordinary workspace pages and posts for linking.
	 *
	 * Paginates through candidate matches in deterministic batches so many inaccessible
	 * matches ordered before a readable document never hide the readable match, and never
	 * discloses inaccessible titles, paths, or counts.
	 *
	 * @param array<string, mixed> $input Search arguments: query, limit, page, excludePageId, excludePageIds, sourcePageId, subtypes.
	 * @return array{query:string,count:int,pages:array<int,array<string,mixed>>,subtypes:string[]}
	 */
	function wp_mem_feature_24_search_link_targets( array $input = array() ): array {
		$query       = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
		$limit       = isset( $input['limit'] ) ? max( 1, min( 50, (int) $input['limit'] ) ) : 20;
		$page        = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$excluded    = wp_mem_feature_24_parse_exclude_ids( $input['excludePageIds'] ?? array() );
		$single_excl = isset( $input['excludePageId'] ) ? absint( $input['excludePageId'] ) : 0;
		if ( $single_excl > 0 ) {
			$excluded[ $single_excl ] = true;
		}
		$post_types = wp_mem_feature_24_parse_subtypes( $input['subtypes'] ?? array() );

		$source_id   = isset( $input['sourcePageId'] ) ? absint( $input['sourcePageId'] ) : 0;
		$source_post = $source_id > 0 ? wp_mem_feature_24_get_editable_source_post( $source_id ) : null;

		$needed      = $page * $limit;
		$batch_size  = 100;
		$max_batches = 50;
		$batch_page  = 1;
		$matched     = array();
		$needle      = strtolower( $query );

		do {
			$wp_args = array(
				'post_type'              => $post_types,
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
				$candidate_id = (int) $candidate->ID;
				if ( isset( $excluded[ $candidate_id ] ) ) {
					continue;
				}

				$readable = wp_mem_feature_24_get_readable_target_page( $candidate_id );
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
					'subtype'         => (string) $readable->post_type,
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
			'query'    => $query,
			'count'    => count( $results ),
			'pages'    => array_values( $results ),
			'subtypes' => $post_types,
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_parse_anchor_attrs' ) ) {
	/**
	 * Parse HTML attributes from an opening anchor tag attribute string (CLI fallback).
	 *
	 * @param string $attr_string Raw attribute substring.
	 * @return array<string, string>
	 */
	function wp_mem_feature_24_parse_anchor_attrs( string $attr_string ): array {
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

if ( ! function_exists( 'wp_mem_feature_24_track_label_tag' ) ) {
	/**
	 * Keep inline tag offsets for missing-end-tag recovery only. Never search
	 * for a label in another block, even when there is no later link.
	 *
	 * @param array  $anchor    Currently open anchor.
	 * @param string $tag       Lowercase tag name.
	 * @param bool   $is_closer Whether the tag closes an element.
	 * @param int    $start     Tag start offset.
	 * @param int    $end       Offset immediately after the tag.
	 */
	function wp_mem_feature_24_track_label_tag( array &$anchor, string $tag, bool $is_closer, int $start, $end ): void {
		static $blocks = array(
			'address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'dt', 'dd', 'fieldset', 'figure',
			'figcaption', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav',
			'ol', 'p', 'pre', 'script', 'section', 'style', 'summary', 'table', 'td', 'th', 'tr', 'ul',
		);
		if ( in_array( $tag, $blocks, true ) ) {
			$anchor['limit'] = $start;
			return;
		}
		$anchor['inline'][] = array( $start, $end, $tag, $is_closer );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_label_text' ) ) {
	/**
	 * Ignore malformed bytes for comparison only. Keep the original byte offsets
	 * when replacing a match, including when a bad byte occurs inside a word.
	 *
	 * @param string $text Candidate text.
	 */
	function wp_mem_feature_24_label_text( string $text ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = function_exists( 'wp_scrub_utf8' )
				? wp_scrub_utf8( $text )
				: html_entity_decode( htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_NOQUOTES, 'UTF-8' );
			$text = str_replace( "\u{FFFD}", '', $text );
		}
		return (string) preg_replace( '/[\s\x{a0}]+/u', ' ', $text );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_label_pattern' ) ) {
	/**
	 * Match a complete label, including overlapping occurrences in a URL.
	 *
	 * @param string $label Target title or slug.
	 */
	function wp_mem_feature_24_label_pattern( string $label ): string {
		$label = trim( wp_mem_feature_24_label_text( $label ) );
		if ( '' === $label ) {
			return '';
		}
		// A delimiter in the label itself already separates it from the
		// adjacent word, e.g. "&page=wp-mem" after a query value.
		$before = preg_match( '/^[\p{L}\p{N}]/u', $label ) ? '(?<![\p{L}\p{N}])' : '';
		$after  = preg_match( '/[\p{L}\p{N}]$/u', $label ) ? '(?![\p{L}\p{N}])' : '';
		return '~' . $before . '(?=(' . preg_quote( $label, '~' ) . ')' . $after . ')~iu';
	}
}

if ( ! function_exists( 'wp_mem_feature_24_attribute_has_label' ) ) {
	/**
	 * Check literal and URL-encoded attribute text for a title, slug or previous title.
	 *
	 * @param string   $value  Attribute value.
	 * @param string[] $labels Known target labels.
	 */
	function wp_mem_feature_24_attribute_has_label( string $value, array $labels ): bool {
		// Decode the attribute, never the title. For example, a title
		// containing a literal "%2F" appears as "%252F" in an image URL.
		$values = array_unique( array( $value, rawurldecode( $value ), urldecode( $value ) ) );
		$values = array_map( 'wp_mem_feature_24_label_text', $values );
		foreach ( $labels as $label ) {
			$pattern = wp_mem_feature_24_label_pattern( $label );
			if ( '' === $pattern ) {
				continue;
			}
			foreach ( $values as $candidate ) {
				if ( preg_match( $pattern, $candidate ) ) {
					return true;
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_protect_link_attributes' ) ) {
	/**
	 * Remove private labels from attributes of a retained link or its custom
	 * text, without removing unrelated image descriptions or WordPress IDs.
	 *
	 * @param string       $html       Markup retained for a wider audience.
	 * @param WP_Post|null $target     Linked page.
	 * @param bool         $saved_link Whether the first tag is the saved page link with an already safe href.
	 */
	function wp_mem_feature_24_protect_link_attributes( string $html, mixed $target, bool $saved_link = false ): string {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || ! str_contains( $html, '<' ) ) {
			return $html;
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		$labels    = wp_mem_feature_24_generated_labels( $target );
		while ( $processor->next_tag() ) {
			$anchor     = 'A' === $processor->get_tag() && $target instanceof WP_Post;
			$outer      = $saved_link && $anchor;
			$saved_link = false;

			// Old markup can already contain an ID-based link inside the
			// custom label. It must not restore the denied destination.
			if ( $anchor && ! $outer ) {
				$href = trim( (string) $processor->get_attribute( 'href' ) );
				$type = strtolower( trim( (string) $processor->get_attribute( 'data-type' ) ) );
				$id   = $processor->get_attribute( 'data-id' );
				if ( in_array( $type, array( 'page', 'post' ), true ) && is_numeric( $id ) && (int) $target->ID === absint( $id ) ) {
					$processor->remove_attribute( 'data-type' );
					$processor->remove_attribute( 'data-id' );
					$processor->remove_attribute( 'href' );
				} elseif ( wp_mem_feature_24_is_target_url( $href, (int) $target->ID ) ) {
					$processor->remove_attribute( 'href' );
				}
			}
			foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				$value = $processor->get_attribute( $name );
				// A numeric title or a page called "Page" or "Post" must not break the
				// saved link's canonical WordPress identity.
				if ( $outer && (
					'href' === $name ||
					( 'data-type' === $name && in_array( strtolower( (string) $value ), array( 'page', 'post' ), true ) ) ||
					( 'data-id' === $name && (string) $target->ID === $value )
				) ) {
					continue;
				}
				if ( ! is_string( $value ) || ! wp_mem_feature_24_attribute_has_label( $value, $labels ) ) {
					continue;
				}
				if ( 'alt' === $name ) {
					$processor->set_attribute( 'alt', '' );
				} else {
					$processor->remove_attribute( $name );
				}
			}
		}
		return $processor->get_updated_html();
	}
}

if ( ! function_exists( 'wp_mem_feature_24_recovered_image' ) ) {
	/**
	 * Rebuild an image kept alongside a masked label. Never copy a raw tag
	 * with arbitrary title, aria-*, srcset or data attributes into the output.
	 *
	 * @param string   $html      Original image tag.
	 * @param string[] $labels    Known target labels.
	 * @param int      $target_id Linked page ID.
	 */
	function wp_mem_feature_24_recovered_image( string $html, array $labels, int $target_id ): string {
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $html );
			if ( ! $processor->next_tag( 'IMG' ) ) {
				return '';
			}
			$src = $processor->get_attribute( 'src' );
			$alt = $processor->get_attribute( 'alt' );
		} else {
			$attrs = wp_mem_feature_24_parse_anchor_attrs( $html );
			$src   = $attrs['src'] ?? null;
			$alt   = $attrs['alt'] ?? null;
		}

		if ( ! is_string( $src ) || '' === trim( $src ) || wp_mem_feature_24_attribute_has_label( $src, $labels ) || wp_mem_feature_24_is_target_url( $src, $target_id ) ) {
			return '';
		}
		$src = trim( $src );
		if ( preg_match( '/[\x00-\x1f\x7f]/', $src ) ) {
			return '';
		}
		if ( str_contains( $src, ':' ) && ! preg_match( '~^https?://~i', $src ) ) {
			// A colon before the first path, query or fragment delimiter
			// introduces a scheme. Never turn a blocked scheme into a path.
			if ( preg_match( '~^[^/?#]*:~', $src ) ) {
				return '';
			}
			// KSES would truncate e.g. "/image?size=16:9" to "9" when
			// rendering the document. Escape data colons, never a host port.
			if ( str_starts_with( $src, '//' ) ) {
				$src = function_exists( 'set_url_scheme' ) ? set_url_scheme( $src ) : $src;
			} else {
				$src = str_replace( ':', '%3A', $src );
				if ( ! preg_match( '~^(?:[/?#]|\.\.?/)~', $src ) ) {
					$src = './' . $src;
				}
			}
		}
		// Still let core reject encoded or otherwise disguised protocols.
		if ( function_exists( 'wp_kses_bad_protocol' ) && 0 !== strcasecmp( $src, wp_kses_bad_protocol( $src, array( 'http', 'https' ) ) ) ) {
			return '';
		}

		if ( is_string( $alt ) && wp_mem_feature_24_attribute_has_label( $alt, $labels ) ) {
			$alt = '';
		}
		return '<img src="' . esc_attr( $src ) . '"' . ( is_string( $alt ) ? ' alt="' . esc_attr( $alt ) . '"' : '' ) . '>';
	}
}

if ( ! function_exists( 'wp_mem_feature_24_unclosed_anchor' ) ) {
	/**
	 * Locate the complete visible label across inline tags, without absorbing
	 * following content. Map visible text lengths back to original byte offsets
	 * so the longest matching title or slug wins over its first formatted part.
	 *
	 * @param string $html   Original HTML.
	 * @param array  $anchor Opening tag span, attributes and inline tag spans.
	 * @param int    $limit  Start of the next link or end of the document.
	 * @return array Anchor with a zero-width closing span.
	 */
	function wp_mem_feature_24_unclosed_anchor( string $html, array $anchor, int $limit ): array {
		$limit    = $anchor['limit'] ?? $limit;
		$tags     = $anchor['inline'] ?? array();
		$tags[]   = array( $limit, $limit, '', false );
		$cursor   = $anchor['open_end'];
		$plain    = '';
		$space    = false;
		$ends     = array();
		$markup   = array();
		$stack    = array();
		$fallback = null;

		foreach ( $tags as list( $start, $end, $tag, $closing ) ) {
			// Both tag scanners skip comments. Ignore inline comments but stop
			// at Gutenberg delimiters, including those between freeform blocks.
			// Map Unicode spaces and whitespace entities to the same number
			// of ASCII bytes in the scan copy. One malformed byte must not
			// disable Unicode matching or shift offsets in the original HTML.
			$text = substr( $html, $cursor, $start - $cursor );
			$text = preg_replace_callback(
				'/[\xc2-\xdf][\x80-\xbf]|[\xe0-\xef][\x80-\xbf]{2}|&(?:#\d+|#x[\da-f]+|[a-z][a-z\d]+);/i',
				static function ( $match ) {
					$char = html_entity_decode( $match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					return 1 === preg_match( '/^\s+$/u', $char ) ? str_repeat( ' ', strlen( $match[0] ) ) : $match[0];
				},
				$text
			) ?? $text;
			$parts = preg_split( '/(<!--.*?-->|\s+|[.,!?;:]+(?=\s|$))/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE | PREG_SPLIT_NO_EMPTY );
			if ( false === $parts ) {
				$parts = array( array( $text, 0 ) );
			}
			foreach ( $parts as list( $part, $offset ) ) {
				if ( str_starts_with( $part, '<!--' ) ) {
					if ( preg_match( '~^<!--\s*/?wp:~', $part ) ) {
						break 2;
					}
					continue;
				}

				$decoded = wp_mem_feature_24_label_text( html_entity_decode( $part, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' === $decoded ) {
					continue;
				}
				if ( ' ' === $decoded ) {
					$space = true;
					continue;
				}

				$plain                  .= $space && '' !== $plain ? ' ' . $decoded : $decoded;
				$space                   = false;
				$ends[ strlen( $plain ) ] = $cursor + $offset + strlen( $part );
			}
			if ( null === $fallback && ! $stack && $ends ) {
				$fallback = end( $ends );
			}

			if ( $closing ) {
				// A stray inline closer cannot end the search or pop another
				// wrapper. Keep it if it may close formatting outside the link.
				$wrapper = end( $stack );
				if ( ! $wrapper || $wrapper['tag'] !== $tag ) {
					$markup[ $start ] = array( 'through' => $limit, 'html' => '</' . $tag . '>' );
				} else {
					array_pop( $stack );
					if ( strlen( $plain ) > $wrapper['length'] ) {
						$ends[ strlen( $plain ) ]    = $end;
						$markup[ $wrapper['start'] ] = array( 'through' => $start, 'html' => '<' . $tag . '>' );
					}
				}
			} elseif ( 'img' === $tag ) {
				// Cover image-only labels and images adjacent to the title too.
				$markup[ $start ]         = array( 'through' => $limit, 'image' => substr( $html, $start, $end - $start ) );
				$ends[ strlen( $plain ) ] = $end;
			} elseif ( 'br' === $tag ) {
				$space = true;
			} elseif ( ! in_array( $tag, array( '', 'wbr', 'input', 'source', 'area', 'track', 'embed' ), true ) ) {
				$stack[] = array(
					'tag'    => $tag,
					'length' => strlen( $plain ),
					'start'  => $start,
				);
			}
			$cursor = $end;
		}

		// With no generated match, keep the first complete run of custom text.
		$end = $fallback ?? $anchor['open_end'];
		if ( $ends ) {
			$info   = wp_mem_feature_24_resolve_anchor_target( $anchor['attrs'] );
			$id     = (int) $info['page_id'];
			$target = $id && function_exists( 'get_post' ) ? get_post( $id ) : null;
			$labels = wp_mem_feature_24_generated_labels( $target );
			$url    = explode( ' ', $plain, 2 )[0];
			if ( wp_mem_feature_24_is_target_url( $url, $id ) ) {
				$labels[] = $url;
			}

			$match = '';
			foreach ( $labels as $label ) {
				$label  = trim( wp_mem_feature_24_label_text( $label ) );
				$length = strlen( $label );
				if ( $length > strlen( $match ) && isset( $ends[ $length ] ) && 0 === strncasecmp( $plain, $label, $length ) ) {
					$match = $label;
				}
			}

			if ( '' !== $match || ( isset( $ends[0] ) && ( '' === $plain || $end === $ends[0] ) ) ) {
				// Keep images and reopen only the formatting that continues past
				// the masked title. Its closing tags are still in the original HTML.
				$end   = $ends[ strlen( $match ) ];
				$after = '';
				ksort( $markup );
				foreach ( $markup as $pos => $part ) {
					if ( $pos < $end && $part['through'] >= $end ) {
						$after .= isset( $part['image'] )
							? wp_mem_feature_24_recovered_image( $part['image'], $labels, $id )
							: $part['html'];
					}
				}
				$anchor['after_mask'] = $after;
			}
		}

		unset( $anchor['inline'], $anchor['limit'] );
		$anchor['close_start'] = $end;
		$anchor['close_end']   = $end;
		return $anchor;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_scan_anchors_fallback' ) ) {
	/**
	 * Quote-aware HTML anchor scanner fallback when WP_HTML_Tag_Processor is unavailable.
	 *
	 * Properly skips `>` inside single- or double-quoted attributes and ignores
	 * `<aside class="...wp-mem-backlinks...">` subtrees.
	 *
	 * @param string $html HTML snippet.
	 * @return array<int, array{open_start:int,open_end:int,close_start:int,close_end:int,attrs:array<string,string>}>
	 */
	function wp_mem_feature_24_scan_anchors_fallback( string $html ): array {
		$anchors         = array();
		$len             = strlen( $html );
		$pos             = 0;
		$backlinks_depth = 0;
		$open_anchor     = null;

		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				break;
			}

			if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$comment_end = strpos( $html, '-->', $lt + 4 );
				$pos         = false === $comment_end ? $len : $comment_end + 3;
				continue;
			}

			// Find tag end `>` while respecting single and double quotes.
			$cursor = $lt + 1;
			$quote  = '';
			while ( $cursor < $len ) {
				$ch = $html[ $cursor ];
				if ( '' !== $quote ) {
					if ( $ch === $quote ) {
						$quote = '';
					}
				} elseif ( '"' === $ch || "'" === $ch ) {
					$quote = $ch;
				} elseif ( '>' === $ch ) {
					break;
				}
				++$cursor;
			}
			if ( $cursor >= $len ) {
				break;
			}

			$tag_end  = $cursor + 1;
			$tag_body = substr( $html, $lt + 1, $cursor - $lt - 1 );
			$pos      = $tag_end;

			if ( preg_match( '/^\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9:-]*)(?:\s+(.*))?$/s', $tag_body, $m ) ) {
				$is_closer = '/' === $m[1];
				$tag_name  = strtolower( $m[2] );
				$attr_raw  = $m[3] ?? '';

				if ( 'a' !== $tag_name && null !== $open_anchor && ! isset( $open_anchor['limit'] ) ) {
					wp_mem_feature_24_track_label_tag( $open_anchor, $tag_name, $is_closer, $lt, $tag_end );
				}

				if ( 'aside' === $tag_name ) {
					if ( ! $is_closer ) {
						$aside_attrs = wp_mem_feature_24_parse_anchor_attrs( $attr_raw );
						$classes     = ' ' . strtolower( (string) ( $aside_attrs['class'] ?? '' ) ) . ' ';
						if ( $backlinks_depth > 0 || false !== strpos( $classes, ' wp-mem-backlinks ' ) ) {
							++$backlinks_depth;
						}
					} elseif ( $backlinks_depth > 0 ) {
						--$backlinks_depth;
					}
					continue;
				}

				if ( $backlinks_depth > 0 || 'a' !== $tag_name ) {
					continue;
				}

				if ( ! $is_closer ) {
					if ( null !== $open_anchor ) {
						$anchors[] = wp_mem_feature_24_unclosed_anchor( $html, $open_anchor, $lt );
					}
					$open_anchor = array(
						'open_start' => $lt,
						'open_end'   => $tag_end,
						'attrs'      => wp_mem_feature_24_parse_anchor_attrs( $attr_raw ),
					);
				} elseif ( null !== $open_anchor ) {
					unset( $open_anchor['inline'], $open_anchor['limit'] );
					$open_anchor['close_start'] = $lt;
					$open_anchor['close_end']   = $tag_end;
					$anchors[]                  = $open_anchor;
					$open_anchor                = null;
				}
			}
		}

		if ( null !== $open_anchor ) {
			$anchors[] = wp_mem_feature_24_unclosed_anchor( $html, $open_anchor, $len );
		}

		return $anchors;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_rewrite_anchors' ) ) {
	/**
	 * Walk all inline anchors outside `.wp-mem-backlinks` using WordPress core's
	 * `WP_HTML_Tag_Processor` (with a quote-aware fallback for isolated CLI tests)
	 * and apply a callback to each anchor span.
	 *
	 * @param string   $html     HTML string.
	 * @param callable $callback Receives the opening tag, inner HTML, attributes, full match and markup to retain
	 *                           after masking a recovered generated label (null if none was matched).
	 */
	function wp_mem_feature_24_rewrite_anchors( mixed $html, callable $callback ): string {
		if ( ! is_string( $html ) || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		if ( class_exists( 'WP_Mem_Feature_24_Anchor_Scanner' ) ) {
			$scanner = new WP_Mem_Feature_24_Anchor_Scanner( $html );
			$anchors = $scanner->collect_anchors();
		} else {
			$anchors = wp_mem_feature_24_scan_anchors_fallback( $html );
		}

		if ( empty( $anchors ) ) {
			return $html;
		}

		$out    = '';
		$cursor = 0;

		foreach ( $anchors as $anchor ) {
			$open_start  = $anchor['open_start'];
			$open_end    = $anchor['open_end'];
			$close_start = $anchor['close_start'];
			$close_end   = $anchor['close_end'];

			if ( $open_start < $cursor ) {
				continue;
			}

			$out       .= substr( $html, $cursor, $open_start - $cursor );
			$open_tag   = substr( $html, $open_start, $open_end - $open_start );
			$inner_html = substr( $html, $open_end, $close_start - $open_end );
			$full_match = substr( $html, $open_start, $close_end - $open_start );
			$out       .= (string) $callback( $open_tag, $inner_html, $anchor['attrs'], $full_match, $anchor['after_mask'] ?? null );
			$cursor     = $close_end;
		}

		$out .= substr( $html, $cursor );
		return $out;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_extract_fragment' ) ) {
	/**
	 * Extract a non-workspace URL fragment (such as `#block-b-...` or `#section`) if present.
	 *
	 * @param string $href Candidate href string.
	 * @return string Fragment with leading `#`, or empty string.
	 */
	function wp_mem_feature_24_extract_fragment( string $href ): string {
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

if ( ! function_exists( 'wp_mem_feature_24_workspace_route_parts' ) ) {
	/**
	 * Separate the workspace action and ID from the surrounding URL text.
	 *
	 * @param string $href      Candidate link.
	 * @param int    $target_id Expected page ID.
	 * @return array{base:string,route:string,suffix:string}|null
	 */
	function wp_mem_feature_24_workspace_route_parts( string $href, int $target_id ): ?array {
		$href = trim( $href );
		if ( ! preg_match( '~^([^#]*)(#/(?:read|edit)/([1-9]\d*))(?=$|[/?#])~', $href, $match ) || (int) $match[3] !== (int) $target_id ) {
			return null;
		}
		return array(
			'base'   => $match[1],
			'route'  => $match[2],
			'suffix' => substr( $href, strlen( $match[0] ) ),
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_url_has_private_text' ) ) {
	/**
	 * Check the final address, including matches across component boundaries.
	 * A match is harmless only if it lies entirely in required URL syntax.
	 *
	 * @param array    $parts  Pairs of URL text and whether the text is required.
	 * @param string[] $labels Known target labels.
	 */
	function wp_mem_feature_24_url_has_private_text( array $parts, array $labels ): bool {
		$patterns = array_filter( array_map( 'wp_mem_feature_24_label_pattern', $labels ) );
		foreach ( array( 'strval', 'rawurldecode', 'urldecode' ) as $decode ) {
			// Decoding can change byte lengths. Record the optional ranges in
			// the same representation that the matcher will inspect.
			$url      = '';
			$optional = array();
			foreach ( $parts as list( $text, $required ) ) {
				$start = strlen( $url );
				$url  .= wp_mem_feature_24_label_text( $decode( $text ) );
				if ( ! $required && strlen( $url ) > $start ) {
					$optional[] = array( $start, strlen( $url ) );
				}
			}
			if ( ! $optional ) {
				continue;
			}
			foreach ( $patterns as $pattern ) {
				if ( ! preg_match_all( $pattern, $url, $matches, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				foreach ( $matches[1] as list( $match, $offset ) ) {
					foreach ( $optional as list( $start, $end ) ) {
						if ( $offset < $end && $offset + strlen( $match ) > $start ) {
							return true;
						}
					}
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_protect_workspace_url' ) ) {
	/**
	 * Preserve the configured workspace address and safe optional fields.
	 * Fall back to the required address if a label spans retained fields.
	 *
	 * @param array    $route  Base, route and suffix of the saved destination.
	 * @param string[] $labels Known target labels.
	 */
	function wp_mem_feature_24_protect_workspace_url( array $route, array $labels ): string {
		$url = $route['base'] . $route['route'] . $route['suffix'];
		if ( ! wp_mem_feature_24_attribute_has_label( $url, $labels ) ) {
			return $url;
		}

		$parts      = explode( '?', $route['base'], 2 );
		$path       = $parts[0];
		$params     = isset( $parts[1] ) ? explode( '&', $parts[1] ) : array();
		$workspace  = function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : home_url( '/' );
		$admin      = admin_url( 'admin.php' );
		$admin_path = wp_make_link_relative( $admin );
		$screen     = array_search( 'page=wp-mem', $params, true );
		$is_admin   = false !== $screen && in_array(
			$path,
			array( $admin, $admin_path, ltrim( $admin_path, '/' ), 'admin.php', './admin.php', '' ),
			true
		);
		$known_path = $is_admin || in_array( $path, array( $workspace, wp_make_link_relative( $workspace ) ), true );
		$canonical  = $known_path ? $path . ( $is_admin ? '?page=wp-mem' : '' ) : '';
		$address    = array( array( $path, $known_path ) );
		$separator  = '?';
		foreach ( $params as $index => $param ) {
			$selector = $is_admin && $screen === $index;
			if ( ! $selector && wp_mem_feature_24_attribute_has_label( $param, $labels ) ) {
				continue;
			}
			// Only the first screen selector and the admin query's "?" are
			// required. An "&" before the selector belongs to an optional field.
			$address[] = array( $separator, $is_admin && '?' === $separator );
			$address[] = array( $param, $selector );
			$separator = '&';
		}
		$address[] = array( $route['route'], true );
		if ( '' !== $route['suffix'] && ! wp_mem_feature_24_attribute_has_label( $route['suffix'], $labels ) ) {
			$address[] = array( $route['suffix'], false );
		}
		if ( wp_mem_feature_24_url_has_private_text( $address, $labels ) ) {
			return $canonical . $route['route'];
		}
		return implode( '', array_column( $address, 0 ) );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_page_reference_url' ) ) {
	/**
	 * The page resolver accepts query-only and hash-only references. Give it
	 * those same references for document-relative URLs like index.php?page_id=7.
	 * Keep absolute and network-path URLs intact for its origin checks.
	 *
	 * @param string $href Link, URL label or image source.
	 */
	function wp_mem_feature_24_page_reference_url( string $href ): string {
		$href = trim( $href );
		if ( '' === $href || '/' === $href[0] || false === strpbrk( $href, '?#' ) || str_contains( $href, '\\' ) ) {
			return $href;
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $href ) : parse_url( $href );
		if ( ! isset( $parts['path'] ) || isset( $parts['scheme'] ) || isset( $parts['host'] ) ) {
			return $href;
		}
		if ( isset( $parts['fragment'] ) && preg_match( '~^/(?:read|edit)/[1-9]\d*(?:$|[/?#])~', $parts['fragment'] ) ) {
			return '#' . $parts['fragment'];
		}
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			if ( isset( $query['page_id'] ) || isset( $query['p'] ) || isset( $query['wp_mem_page'] ) ) {
				return '?' . $parts['query'];
			}
		}
		return $href;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_resolve_anchor_target' ) ) {
	/**
	 * Determine whether an inline anchor references an internal WordPress page.
	 *
	 * @param array<string, string> $attrs Parsed anchor attributes.
	 * @return array{is_internal_page:bool,page_id:int}
	 */
	function wp_mem_feature_24_resolve_anchor_target( array $attrs ): array {
		$not_page = array(
			'is_internal_page' => false,
			'page_id'          => 0,
		);

		$href = isset( $attrs['href'] ) ? trim( (string) $attrs['href'] ) : '';

		// Prefer explicit Gutenberg page/post entity attributes when present.
		if ( isset( $attrs['data-type'], $attrs['data-id'] )
			&& in_array( strtolower( trim( $attrs['data-type'] ) ), array( 'page', 'post' ), true )
			&& is_numeric( $attrs['data-id'] ) ) {
			$pid  = absint( $attrs['data-id'] );
			$post = $pid > 0 && function_exists( 'get_post' ) ? get_post( $pid ) : null;
			if ( ! $post ) {
				return array(
					'is_internal_page' => true,
					'page_id'          => 0,
				);
			}
			if ( in_array( $post->post_type, array( 'page', 'post' ), true ) && ! wp_mem_feature_24_is_record( $post ) ) {
				return array(
					'is_internal_page' => true,
					'page_id'          => $pid,
				);
			}
		}

		if ( '' !== $href && function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
			return wp_mem_feature_25_resolve_url_to_page_info( wp_mem_feature_24_page_reference_url( $href ) );
		}

		return $not_page;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_generated_labels' ) ) {
	/**
	 * Return the known, non-URL labels for both normal and malformed page links.
	 *
	 * @param WP_Post|null $target Target page, possibly unreadable to the viewer.
	 * @return string[]
	 */
	function wp_mem_feature_24_generated_labels( mixed $target ): array {
		$labels = array( 'Restricted page' );
		if ( function_exists( '__' ) ) {
			$labels[] = __( 'Restricted page', 'wp-mem' );
		}
		if ( $target instanceof WP_Post ) {
			// WordPress stores non-ASCII slugs in percent-encoded form.
			$slug     = trim( (string) $target->post_name );
			$labels[] = $slug;
			if ( str_contains( $slug, '%' ) ) {
				$labels[] = rawurldecode( $slug );
			}
			$labels[] = function_exists( 'wp_mem_feature_25_clean_title' )
				? wp_mem_feature_25_clean_title( (string) $target->post_title )
				: trim( wp_strip_all_tags( (string) $target->post_title ) );

			if ( defined( 'WP_MEM_PREVIOUS_TITLES_META' ) && function_exists( 'get_post_meta' ) ) {
				$previous = get_post_meta( (int) $target->ID, WP_MEM_PREVIOUS_TITLES_META, true );
				if ( is_array( $previous ) ) {
					$labels = array_merge( $labels, array_filter( $previous, 'is_string' ) );
				}
			}
		}
		return $labels;
	}
}

if ( ! function_exists( 'wp_mem_feature_24_is_generated_label' ) ) {
	/**
	 * Check for a generated label or a URL pointing directly to the target.
	 * Custom prose that only mentions a slug must remain readable.
	 *
	 * @param string       $plain_label Normalized plain-text link label.
	 * @param WP_Post|null $target      Target page object (may be unreadable to viewer).
	 * @param int          $target_id   Target page ID.
	 */
	function wp_mem_feature_24_is_generated_label( string $plain_label, ?WP_Post $target, int $target_id ): bool {
		$plain_label = trim( wp_mem_feature_24_label_text( (string) $plain_label ) );
		if ( '' === $plain_label ) {
			return true;
		}
		foreach ( wp_mem_feature_24_generated_labels( $target ) as $label ) {
			if ( 0 === strcasecmp( $plain_label, trim( wp_mem_feature_24_label_text( $label ) ) ) ) {
				return true;
			}
		}

		// A phrase mentioning a URL is custom prose. Actual href and src
		// attributes can contain spaces in a path or a query value.
		return ! preg_match( '/\s/u', $plain_label ) && wp_mem_feature_24_is_target_url( $plain_label, $target_id );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_is_target_url' ) ) {
	/**
	 * Check a stand-alone URL or path against the linked page.
	 *
	 * @param string $url       Possible URL.
	 * @param int    $target_id Target page ID.
	 */
	function wp_mem_feature_24_is_target_url( string $url, int $target_id ): bool {
		$url = wp_mem_feature_24_page_reference_url( $url );
		if ( $target_id <= 0 || ! preg_match( '~^(?:https?://|/|\?|#/(?:read|edit)/)~i', $url ) ) {
			return false;
		}
		if ( function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
			$resolved = wp_mem_feature_25_resolve_url_to_page_info( $url );
			return $resolved['is_internal_page'] && (int) $resolved['page_id'] === (int) $target_id;
		}

		// In standalone CLI tests there is no site origin or permalink resolver.
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['host'] ) || isset( $parts['scheme'] ) ) {
			return false;
		}
		parse_str( $parts['query'] ?? '', $query );
		$id = $query['wp_mem_page'] ?? $query['page_id'] ?? $query['p'] ?? null;
		return ( is_numeric( $id ) && (int) $id === (int) $target_id ) || null !== wp_mem_feature_24_workspace_route_parts( $url, $target_id );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_replace_anchor_href' ) ) {
	/**
	 * Safely replace the href attribute inside an opening anchor tag string.
	 *
	 * @param string $open_tag Complete `<a ...>` opening tag.
	 * @param string $new_href New URL value.
	 */
	function wp_mem_feature_24_replace_anchor_href( string $open_tag, string $new_href ): string {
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
	 */
	function wp_mem_feature_24_resolve_inline_links_html( mixed $html, ?int $user_id = null ): string {
		if ( ! is_string( $html ) || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		return wp_mem_feature_24_rewrite_anchors(
			$html,
			static function ( $open_tag, $inner_html, array $attrs, $full_match, $after_mask ) use ( $user_id ) {
				$classes = ' ' . strtolower( (string) ( $attrs['class'] ?? '' ) ) . ' ';

				// Leave mentions (#66), buttons (#25), and navigation links (#25) to their dedicated handlers.
				if ( false !== strpos( $classes, ' wp-mem-mention ' )
					|| false !== strpos( $classes, ' wp-block-button__link ' )
					|| false !== strpos( $classes, ' wp-block-navigation-item__content ' ) ) {
					return $full_match;
				}

				$target_info = wp_mem_feature_24_resolve_anchor_target( $attrs );
				if ( ! $target_info['is_internal_page'] ) {
					return $full_match;
				}

				$target_id   = (int) $target_info['page_id'];
				$href        = (string) ( $attrs['href'] ?? '' );
				$plain_label = function_exists( 'wp_mem_feature_25_clean_title' )
					? wp_mem_feature_25_clean_title( $inner_html )
					: trim( wp_strip_all_tags( $inner_html ) );

				$readable = wp_mem_feature_24_get_readable_target_page( $target_id, $user_id );
				if ( $readable instanceof WP_Post ) {
					$updated_open = $open_tag;

					// Keep explicit workspace hash links as-is; refresh other internal URLs to survive moves.
					if ( null === wp_mem_feature_24_workspace_route_parts( $href, $target_id ) ) {
						$fragment   = wp_mem_feature_24_extract_fragment( $href );
						$target_url = (string) get_permalink( $readable ) . $fragment;
						if ( '' !== $target_url ) {
							$updated_open = wp_mem_feature_24_replace_anchor_href( $updated_open, $target_url );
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

					return $updated_open . $next_inner . '</a>';
				}

				// Viewer cannot read target: strip link destination and mask any generated title.
				$raw_target = $target_id > 0 && function_exists( 'get_post' ) ? get_post( $target_id ) : null;
				if ( null !== $after_mask || wp_mem_feature_24_is_generated_label( $plain_label, $raw_target, $target_id ) ) {
					return '<span class="wp-mem-restricted-link" aria-disabled="true">' . esc_html__( 'Restricted page', 'wp-mem' ) . '</span>' . ( $after_mask ?? '' );
				}

				return '<span class="wp-mem-restricted-link" aria-disabled="true">' . wp_mem_feature_24_protect_link_attributes( $inner_html, $raw_target ) . '</span>';
			}
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_24_filter_rendered_block' ) ) {
	/**
	 * Filter rendered Gutenberg blocks to resolve and protect inline page/post links.
	 *
	 * Rendered HTML is always viewer-specific, including on REST requests with context=edit.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @param array  $block         Parsed block array.
	 */
	function wp_mem_feature_24_filter_rendered_block( string $block_content, mixed $block = array() ): string {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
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
	 * Filter rendered content (including classic content and wp_trim_excerpt() when do_blocks is unhooked)
	 * so inline page and post links obey the same privacy rules.
	 *
	 * @param string $content Rendered post content.
	 */
	function wp_mem_feature_24_filter_classic_content( string $content ): string {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return $content;
		}
		if ( ( ! function_exists( 'doing_filter' ) || ! doing_filter( 'get_the_excerpt' ) )
			&& function_exists( 'has_blocks' )
			&& has_blocks( $content ) ) {
			return $content;
		}
		return wp_mem_feature_24_resolve_inline_links_html( $content );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_filter_excerpt' ) ) {
	/**
	 * Filter manual or generated excerpts so inline links to restricted pages/posts are masked.
	 *
	 * @param string $excerpt Post excerpt.
	 */
	function wp_mem_feature_24_filter_excerpt( string $excerpt ): string {
		return wp_mem_feature_24_resolve_inline_links_html( $excerpt );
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
	function wp_mem_feature_24_protect_saved_links( mixed $data, array $postarr ): array {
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

		$updated = wp_mem_feature_24_rewrite_anchors(
			$content,
			static function ( $open_tag, $inner_html, array $attrs, $full_match, $after_mask ) use ( $source_snapshot, $audience_override ) {
				$classes = ' ' . strtolower( (string) ( $attrs['class'] ?? '' ) ) . ' ';

				if ( false !== strpos( $classes, ' wp-mem-mention ' )
					|| false !== strpos( $classes, ' wp-block-button__link ' )
					|| false !== strpos( $classes, ' wp-block-navigation-item__content ' ) ) {
					return $full_match;
				}

				$target_info = wp_mem_feature_24_resolve_anchor_target( $attrs );
				if ( ! $target_info['is_internal_page'] || $target_info['page_id'] <= 0 ) {
					return $full_match;
				}

				$target = function_exists( 'get_post' ) ? get_post( (int) $target_info['page_id'] ) : null;
				if ( ! ( $target instanceof WP_Post ) || ! in_array( $target->post_type, array( 'page', 'post' ), true ) || wp_mem_feature_24_is_record( $target ) ) {
					return $full_match;
				}

				// Public unlocked targets need no rewriting.
				if ( 'publish' === $target->post_status && empty( $target->post_password ) ) {
					return $full_match;
				}

				$href         = (string) ( $attrs['href'] ?? '' );
				$updated_open = $open_tag;
				$changed      = false;

				// Keep the canonical destination separate from text that may
				// contain private labels. A title can itself be "Read" or the ID.
				$wider    = wp_mem_feature_24_source_has_wider_audience( $source_snapshot, $target, $audience_override );
				$id_param = 'post' === $target->post_type ? 'p' : 'page_id';
				$route    = wp_mem_feature_24_workspace_route_parts( $href, $target->ID ) ?? array(
					'base'   => '',
					'route'  => add_query_arg( $id_param, (int) $target->ID, home_url( '/' ) ),
					'suffix' => wp_mem_feature_24_extract_fragment( $href ),
				);
				$safe_url = $wider && ( '' !== $route['base'] || '' !== $route['suffix'] )
					? wp_mem_feature_24_protect_workspace_url( $route, wp_mem_feature_24_generated_labels( $target ) )
					: $route['base'] . $route['route'] . $route['suffix'];
				if ( $href !== $safe_url ) {
					$updated_open = wp_mem_feature_24_replace_anchor_href( $updated_open, $safe_url );
					$changed      = true;
				}

				$next_inner = $inner_html;
				$after      = '';
				if ( $wider ) {
					$plain_label = function_exists( 'wp_mem_feature_25_clean_title' )
						? wp_mem_feature_25_clean_title( $inner_html )
						: trim( wp_strip_all_tags( $inner_html ) );
					if ( null !== $after_mask || wp_mem_feature_24_is_generated_label( $plain_label, $target, (int) $target->ID ) ) {
						$safe_label = esc_html__( 'Restricted page', 'wp-mem' );
						$after      = $after_mask ?? '';
						if ( $next_inner !== $safe_label ) {
							$next_inner = $safe_label;
							$changed    = true;
						}
					}
				}

				$result = $changed ? ( $updated_open . $next_inner . '</a>' . $after ) : $full_match;
				return $wider ? wp_mem_feature_24_protect_link_attributes( $result, $target, true ) : $result;
			}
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
	function wp_mem_feature_24_rest_permission(): bool|WP_Error {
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
	 */
	function wp_mem_feature_24_rest_search( WP_REST_Request $request ): WP_REST_Response {
		$exclude_ids = array_keys( wp_mem_feature_24_parse_exclude_ids( $request->get_param( 'exclude' ) ) );
		$result      = wp_mem_feature_24_search_link_targets(
			array(
				'query'          => (string) $request->get_param( 'search' ),
				'limit'          => (int) $request->get_param( 'per_page' ),
				'page'           => (int) $request->get_param( 'page' ),
				'excludePageIds' => $exclude_ids,
				'sourcePageId'   => (int) $request->get_param( 'source_id' ),
				'subtypes'       => $request->get_param( 'subtype' ),
			)
		);

		return rest_ensure_response( $result );
	}
}

if ( ! function_exists( 'wp_mem_feature_24_register_rest_routes' ) ) {
	/**
	 * Register the authenticated block-editor link target lookup route.
	 */
	function wp_mem_feature_24_register_rest_routes(): void {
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
						'default'           => '',
						'sanitize_callback' => static function ( $value ) {
							return array_keys( wp_mem_feature_24_parse_exclude_ids( $value ) );
						},
					),
					'source_id' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'subtype'   => array(
						'default'           => '',
						'sanitize_callback' => 'wp_mem_feature_24_parse_subtypes',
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
	 */
	function wp_mem_feature_24_enqueue_editor_assets(): void {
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
	add_filter( 'get_the_excerpt', 'wp_mem_feature_24_filter_excerpt', 20 );
	add_filter( 'wp_insert_post_data', 'wp_mem_feature_24_protect_saved_links', 25, 2 );
}
