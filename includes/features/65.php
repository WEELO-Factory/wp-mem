<?php
/**
 * Issue #65: Core WordPress Notes integration and anchor preservation across
 * resolve and reopen transitions.
 *
 * Prefers WordPress 7.2 core Notes (`comment_type = 'note'` and `<mark class="wp-note" data-id="N">`)
 * whenever a usable core anchor survives. Captures a minimal quote, bounded surrounding
 * context, and block reference before core strips the inline marker on resolve, restores
 * the inline highlight on reopen ONLY when the exact quoted passage uniquely resolves in
 * the owning block, and never reattaches to unrelated or ambiguous words.
 *
 * Keeps public comment moderation and non-editor privacy boundaries strictly separate.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_CORE_NOTE_PREFIX' ) ) {
	define( 'WP_MEM_CORE_NOTE_PREFIX', 'note_core_' );
}

if ( ! defined( 'WP_MEM_CORE_NOTE_ANCHOR_META' ) ) {
	define( 'WP_MEM_CORE_NOTE_ANCHOR_META', '_wp_mem_note_anchor' );
}

if ( ! function_exists( 'wp_mem_core_notes_supported' ) ) {
	/**
	 * Determine whether the active WordPress installation supports native core Notes
	 * for the given post object (matching WP 7.2 WP_REST_Comments_Controller).
	 *
	 * @param WP_Post|null $post Post object.
	 * @return bool
	 */
	function wp_mem_core_notes_supported( $post ) {
		if ( ! ( $post instanceof WP_Post ) || ! function_exists( 'get_all_post_type_supports' ) ) {
			return false;
		}
		$supports = get_all_post_type_supports( $post->post_type );
		if ( empty( $supports['editor'] ) || ! is_array( $supports['editor'] ) ) {
			return false;
		}
		foreach ( $supports['editor'] as $item ) {
			if ( is_array( $item ) && ! empty( $item['notes'] ) ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_parse_id' ) ) {
	/**
	 * Parse a wp-mem core note identifier ('note_core_<id>') into its numeric comment ID.
	 *
	 * @param string $note_id Note identifier.
	 * @return int Positive comment ID or 0 if not a core note identifier.
	 */
	function wp_mem_core_notes_parse_id( $note_id ) {
		if ( ! is_string( $note_id ) ) {
			return 0;
		}
		if ( preg_match( '/^note_core_([1-9]\d*)$/D', trim( $note_id ), $matches ) ) {
			return (int) $matches[1];
		}
		return 0;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_format_id' ) ) {
	/**
	 * Format a numeric core Note comment ID into its wp-mem identifier.
	 *
	 * @param int $comment_id Core note comment ID.
	 * @return string
	 */
	function wp_mem_core_notes_format_id( $comment_id ) {
		return WP_MEM_CORE_NOTE_PREFIX . absint( $comment_id );
	}
}

if ( ! function_exists( 'wp_mem_core_notes_parse_tag_attrs' ) ) {
	/**
	 * Parse HTML attributes from a `<mark ...>` opening tag fragment.
	 *
	 * @param string $attr_string Raw attribute substring.
	 * @return array<string, string>
	 */
	function wp_mem_core_notes_parse_tag_attrs( $attr_string ) {
		$attrs = array();
		if ( preg_match_all( '/([a-zA-Z0-9:_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', (string) $attr_string, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$name           = strtolower( $match[1] );
				$val            = isset( $match[2] ) && '' !== $match[2] ? $match[2] : ( $match[3] ?? '' );
				$attrs[ $name ] = html_entity_decode( $val, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return $attrs;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_html_to_plain' ) ) {
	/**
	 * Convert an HTML fragment inside a single block to entity-decoded plain text.
	 *
	 * @param string $html HTML fragment.
	 * @return string
	 */
	function wp_mem_core_notes_html_to_plain( $html ) {
		$html = (string) preg_replace( '/<br\s*\/?>/i', "\n", (string) $html );
		$text = wp_strip_all_tags( $html, false );
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_mem_core_notes_sanitize_context' ) ) {
	/**
	 * Sanitize bounded prefix or suffix context around a core Note quote.
	 *
	 * @param mixed  $value   Raw context text.
	 * @param string $side    'prefix' or 'suffix'.
	 * @param int    $max_len Maximum characters.
	 * @return string
	 */
	function wp_mem_core_notes_sanitize_context( $value, $side = 'prefix', $max_len = 64 ) {
		if ( function_exists( 'wp_mem_sharing_sanitize_anchor_context' ) ) {
			return wp_mem_sharing_sanitize_anchor_context( $value, $side, $max_len );
		}
		$text = wp_strip_all_tags( (string) $value, false );
		$text = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		if ( 'prefix' === $side ) {
			$text = ltrim( $text, ' ' );
			return strlen( $text ) > $max_len ? substr( $text, -$max_len ) : $text;
		}
		$text = rtrim( $text, ' ' );
		return strlen( $text ) > $max_len ? substr( $text, 0, $max_len ) : $text;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_extract_markers' ) ) {
	/**
	 * Scan parsed Gutenberg blocks in post content for WordPress core Note block
	 * references (`metadata.noteId`) and inline markers (`<mark class="wp-note" data-id="N">`).
	 *
	 * Handles nested `<mark>` tags safely using a stack scanner and recurses into `innerBlocks`.
	 *
	 * @param string $post_content Raw post_content block markup.
	 * @return array<int, array<string, mixed>> Map keyed by integer core note comment ID.
	 */
	function wp_mem_core_notes_extract_markers( $post_content ) {
		$post_content = (string) $post_content;
		if ( '' === trim( $post_content ) ) {
			return array();
		}

		$blocks  = function_exists( 'parse_blocks' ) ? parse_blocks( $post_content ) : array();
		$markers = array();

		$walk = static function ( array $list, string $parent_path ) use ( &$walk, &$markers ) {
			$idx = 0;
			foreach ( $list as $block ) {
				if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
					continue;
				}
				$path       = '' === $parent_path ? (string) $idx : $parent_path . '.' . $idx;
				$block_name = (string) $block['blockName'];
				$inner_html = (string) ( $block['innerHTML'] ?? '' );
				$block_text = trim( wp_mem_core_notes_html_to_plain( $inner_html ) );

				$raw_note_ids = $block['attrs']['metadata']['noteId'] ?? null;
				if ( null !== $raw_note_ids ) {
					$id_list = is_array( $raw_note_ids ) ? $raw_note_ids : array( $raw_note_ids );
					foreach ( $id_list as $raw_id ) {
						$nid = absint( $raw_id );
						if ( $nid <= 0 ) {
							continue;
						}
						if ( ! isset( $markers[ $nid ] ) ) {
							$markers[ $nid ] = array(
								'noteId'        => $nid,
								'quote'         => '',
								'prefix'        => '',
								'suffix'        => '',
								'blockIndex'    => $idx,
								'blockPath'     => $path,
								'blockName'     => $block_name,
								'blockText'     => $block_text,
								'hasCoreMarker' => false,
							);
						} else {
							$markers[ $nid ]['blockIndex'] = $idx;
							$markers[ $nid ]['blockPath']  = $path;
							$markers[ $nid ]['blockName']  = $block_name;
							$markers[ $nid ]['blockText']  = $block_text;
						}
					}
				}

				if ( false !== stripos( $inner_html, '<mark' ) && false !== stripos( $inner_html, 'wp-note' ) ) {
					if ( preg_match_all( '/<(\/?)mark\b([^>]*)>/is', $inner_html, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
						$stack = array();
						foreach ( $tags as $tag ) {
							$is_close   = '/' === $tag[1][0];
							$full_start = (int) $tag[0][1];
							$full_len   = strlen( $tag[0][0] );
							if ( ! $is_close ) {
								$stack[] = array(
									'attrs'        => wp_mem_core_notes_parse_tag_attrs( $tag[2][0] ),
									'openStart'    => $full_start,
									'contentStart' => $full_start + $full_len,
								);
							} elseif ( ! empty( $stack ) ) {
								$open  = array_pop( $stack );
								$attrs = $open['attrs'];
								$cls   = (string) ( $attrs['class'] ?? '' );
								$id_s  = trim( (string) ( $attrs['data-id'] ?? '' ) );
								if ( 1 !== preg_match( '/(?:^|\s)wp-note(?:\s|$)/', $cls ) || ! ctype_digit( $id_s ) ) {
									continue;
								}
								$nid = (int) $id_s;
								if ( $nid <= 0 ) {
									continue;
								}
								$inner_slice  = substr( $inner_html, $open['contentStart'], max( 0, $full_start - $open['contentStart'] ) );
								$before_slice = substr( $inner_html, 0, $open['openStart'] );
								$after_slice  = substr( $inner_html, $full_start + $full_len );

								$quote = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', wp_mem_core_notes_html_to_plain( $inner_slice ) ) );
								if ( '' === $quote ) {
									continue;
								}

								$markers[ $nid ] = array(
									'noteId'        => $nid,
									'quote'         => $quote,
									'prefix'        => wp_mem_core_notes_sanitize_context( wp_mem_core_notes_html_to_plain( $before_slice ), 'prefix' ),
									'suffix'        => wp_mem_core_notes_sanitize_context( wp_mem_core_notes_html_to_plain( $after_slice ), 'suffix' ),
									'blockIndex'    => $idx,
									'blockPath'     => $path,
									'blockName'     => $block_name,
									'blockText'     => $block_text,
									'hasCoreMarker' => true,
								);
							}
						}
					}
				}

				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'], $path );
				}
				++$idx;
			}
		};

		$walk( $blocks, '' );
		return $markers;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_capture_anchors_for_post' ) ) {
	/**
	 * Persist minimal preserved anchor metadata for every live core Note marker
	 * on a post. Never deletes an existing preserved anchor when core strips
	 * `<mark class="wp-note">` on resolve.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	function wp_mem_core_notes_capture_anchors_for_post( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! ( $post instanceof WP_Post ) ) {
			return;
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		if ( ! wp_mem_core_notes_supported( $post ) ) {
			return;
		}

		$markers = wp_mem_core_notes_extract_markers( (string) $post->post_content );
		if ( empty( $markers ) ) {
			return;
		}

		foreach ( $markers as $nid => $entry ) {
			$comment = get_comment( $nid );
			if ( ! ( $comment instanceof WP_Comment ) || 'note' !== $comment->comment_type || (int) $comment->comment_post_ID !== (int) $post_id ) {
				continue;
			}
			$existing = get_comment_meta( $nid, WP_MEM_CORE_NOTE_ANCHOR_META, true );
			$existing = is_array( $existing ) ? $existing : array();

			if ( ! empty( $entry['hasCoreMarker'] ) && '' !== (string) ( $entry['quote'] ?? '' ) ) {
				update_comment_meta(
					$nid,
					WP_MEM_CORE_NOTE_ANCHOR_META,
					array(
						'quote'                 => (string) $entry['quote'],
						'prefix'                => (string) ( $entry['prefix'] ?? '' ),
						'suffix'                => (string) ( $entry['suffix'] ?? '' ),
						'blockId'               => ! empty( $existing['blockId'] ) && 0 !== strpos( (string) $existing['blockId'], 'core-block:' )
							? (string) $existing['blockId']
							: 'core-block:' . (string) $entry['blockPath'],
						'blockIndex'            => (int) $entry['blockIndex'],
						'blockPath'             => (string) $entry['blockPath'],
						'blockName'             => (string) $entry['blockName'],
						'attributeKey'          => ! empty( $existing['attributeKey'] ) ? sanitize_key( (string) $existing['attributeKey'] ) : 'content',
						'coreNoteId'            => (int) $nid,
						'reopenedWithoutMarker' => false,
					)
				);
			} elseif ( ! empty( $existing['quote'] ) ) {
				// Preserve the saved quote/context while refreshing the block reference from metadata.noteId.
				$existing['blockIndex'] = (int) $entry['blockIndex'];
				$existing['blockPath']  = (string) $entry['blockPath'];
				$existing['blockName']  = (string) $entry['blockName'];
				if ( empty( $existing['blockId'] ) || 0 === strpos( (string) $existing['blockId'], 'core-block:' ) ) {
					$existing['blockId'] = 'core-block:' . (string) $entry['blockPath'];
				}
				update_comment_meta( $nid, WP_MEM_CORE_NOTE_ANCHOR_META, $existing );
			}
		}
	}
}

if ( ! function_exists( 'wp_mem_core_notes_on_status_change' ) ) {
	/**
	 * Track resolution metadata and preserve anchor state when a core Note
	 * transitions between open ('hold') and resolved ('approve') via native WP REST/UI.
	 *
	 * @param int|string $comment_id Comment ID.
	 * @param string     $status     New status ('approve', 'hold', '1', '0', ...).
	 * @return void
	 */
	function wp_mem_core_notes_on_status_change( $comment_id, $status ) {
		$comment = get_comment( absint( $comment_id ) );
		if ( ! ( $comment instanceof WP_Comment ) || 'note' !== $comment->comment_type || (int) $comment->comment_parent !== 0 ) {
			return;
		}
		$post = get_post( (int) $comment->comment_post_ID );
		if ( $post instanceof WP_Post ) {
			wp_mem_core_notes_capture_anchors_for_post( (int) $post->ID, $post );
		}

		$is_resolved = in_array( (string) $status, array( 'approve', 'approved', '1' ), true );
		$is_open     = in_array( (string) $status, array( 'hold', '0' ), true );

		if ( $is_resolved ) {
			$actor = get_current_user_id();
			if ( $actor > 0 ) {
				update_comment_meta( (int) $comment->comment_ID, '_wp_mem_resolved_by', $actor );
			}
			update_comment_meta( (int) $comment->comment_ID, '_wp_mem_resolved_at', time() );
		} elseif ( $is_open ) {
			delete_comment_meta( (int) $comment->comment_ID, '_wp_mem_resolved_by' );
			delete_comment_meta( (int) $comment->comment_ID, '_wp_mem_resolved_at' );

			$saved = get_comment_meta( (int) $comment->comment_ID, WP_MEM_CORE_NOTE_ANCHOR_META, true );
			if ( is_array( $saved ) && ! empty( $saved['quote'] ) && $post instanceof WP_Post ) {
				$markers = wp_mem_core_notes_extract_markers( (string) $post->post_content );
				$live    = $markers[ (int) $comment->comment_ID ] ?? null;
				$saved['reopenedWithoutMarker'] = empty( $live['hasCoreMarker'] );
				update_comment_meta( (int) $comment->comment_ID, WP_MEM_CORE_NOTE_ANCHOR_META, $saved );
			}
		}
	}
}

if ( ! function_exists( 'wp_mem_core_notes_resolve_anchor' ) ) {
	/**
	 * Resolve a core Note's anchor for the workspace UI, REST, and MCP.
	 *
	 * - Prefers a live core `<mark class="wp-note" data-id="N">` when present.
	 * - Otherwise uses preserved `_wp_mem_note_anchor` metadata resolved against
	 *   the owning block (when `metadata.noteId` identifies it) or the document text.
	 * - Never reattaches to unrelated or ambiguous words.
	 *
	 * @param int                                 $core_id    Core note comment ID.
	 * @param WP_Post                             $post       Owning post object.
	 * @param array<int, array<string, mixed>>    $markers    Extracted core markers for `$post`.
	 * @param string                              $plain_text Full document plain text.
	 * @return array<string, mixed>|null
	 */
	function wp_mem_core_notes_resolve_anchor( $core_id, $post, array $markers, $plain_text ) {
		$core_id = absint( $core_id );
		$live    = $markers[ $core_id ] ?? null;
		$saved   = get_comment_meta( $core_id, WP_MEM_CORE_NOTE_ANCHOR_META, true );
		$saved   = is_array( $saved ) ? $saved : array();

		// 1. Prefer live core `<mark class="wp-note" data-id="N">` whenever present.
		if ( is_array( $live ) && ! empty( $live['hasCoreMarker'] ) && '' !== (string) ( $live['quote'] ?? '' ) ) {
			$candidate = array(
				'blockId' => ! empty( $saved['blockId'] ) ? (string) $saved['blockId'] : 'core-block:' . (string) $live['blockPath'],
				'quote'   => (string) $live['quote'],
				'prefix'  => (string) ( $live['prefix'] ?? '' ),
				'suffix'  => (string) ( $live['suffix'] ?? '' ),
			);
			return wp_mem_sharing_resolve_anchor( $candidate, (string) $plain_text );
		}

		// 2. Fall back to minimal preserved anchor when core removed the marker.
		if ( empty( $saved['quote'] ) ) {
			return null;
		}

		$candidate = array(
			'blockId' => (string) ( $saved['blockId'] ?? ( isset( $live['blockPath'] ) ? 'core-block:' . $live['blockPath'] : '' ) ),
			'quote'   => (string) $saved['quote'],
			'prefix'  => (string) ( $saved['prefix'] ?? '' ),
			'suffix'  => (string) ( $saved['suffix'] ?? '' ),
		);

		// When core metadata.noteId ties this note to a specific block, check that
		// owning block first so a deleted quote NEVER reattaches to an unrelated block.
		if ( is_array( $live ) && array_key_exists( 'blockText', $live ) ) {
			$block_res = wp_mem_sharing_resolve_anchor( $candidate, (string) $live['blockText'] );
			if ( ! is_array( $block_res ) ) {
				return null;
			}
			if ( ! empty( $block_res['orphaned'] ) || ! empty( $block_res['ambiguous'] ) ) {
				return $block_res;
			}
			// Unique match in the owning block: compute document-level offsets for reading view.
			$doc_res = wp_mem_sharing_resolve_anchor( $candidate, (string) $plain_text );
			if ( is_array( $doc_res ) && empty( $doc_res['orphaned'] ) && empty( $doc_res['ambiguous'] ) ) {
				return $doc_res;
			}
			return $block_res;
		}

		return wp_mem_sharing_resolve_anchor( $candidate, (string) $plain_text );
	}
}

if ( ! function_exists( 'wp_mem_core_notes_get_threads' ) ) {
	/**
	 * Load WordPress core Notes (`comment_type = 'note'`) for a post in the same
	 * normalized structure used by wp-mem editorial notes.
	 *
	 * @param int|WP_Post $post_or_id Post object or ID.
	 * @return array<int, array<string, mixed>>
	 */
	function wp_mem_core_notes_get_threads( $post_or_id ) {
		$post = $post_or_id instanceof WP_Post ? $post_or_id : get_post( absint( $post_or_id ) );
		if ( ! ( $post instanceof WP_Post ) || ! wp_mem_core_notes_supported( $post ) ) {
			return array();
		}

		$raw_notes = get_comments(
			array(
				'post_id' => (int) $post->ID,
				'type'    => 'note',
				'status'  => array( 'hold', 'approve' ),
				'orderby' => 'comment_ID',
				'order'   => 'ASC',
			)
		);

		if ( empty( $raw_notes ) || ! is_array( $raw_notes ) ) {
			return array();
		}

		$roots    = array();
		$children = array();

		foreach ( $raw_notes as $comment ) {
			if ( ! ( $comment instanceof WP_Comment ) || 'note' !== $comment->comment_type ) {
				continue;
			}
			$parent_id = (int) $comment->comment_parent;
			if ( 0 === $parent_id ) {
				$roots[ (int) $comment->comment_ID ] = $comment;
			} else {
				$children[ $parent_id ][] = $comment;
			}
		}

		$threads = array();
		foreach ( $roots as $root_id => $root ) {
			$is_resolved       = ( '1' === (string) $root->comment_approved || 'approve' === (string) $root->comment_approved );
			$root_created      = strtotime( $root->comment_date_gmt . ' UTC' ) ?: time();
			$updated_at        = $root_created;
			$last_resolved_by  = 0;
			$last_resolved_at  = 0;
			$formatted_replies = array();

			foreach ( (array) ( $children[ $root_id ] ?? array() ) as $child ) {
				$child_ts = strtotime( $child->comment_date_gmt . ' UTC' ) ?: $root_created;
				if ( $child_ts > $updated_at ) {
					$updated_at = $child_ts;
				}
				$status_event = (string) get_comment_meta( (int) $child->comment_ID, '_wp_note_status', true );
				$plain_body   = trim( wp_strip_all_tags( (string) $child->comment_content ) );

				if ( 'resolved' === $status_event ) {
					$last_resolved_by = (int) $child->user_id;
					$last_resolved_at = $child_ts;
				}
				// WordPress 7.2 writes empty child notes with _wp_note_status to log resolve/reopen transitions.
				if ( '' !== $status_event && '' === $plain_body ) {
					continue;
				}

				$child_mentions      = get_comment_meta( (int) $child->comment_ID, '_wp_mem_mentions', true );
				$child_author_id     = (int) $child->user_id;
				$child_author_name   = '' !== trim( (string) $child->comment_author ) ? (string) $child->comment_author : __( 'Editor', 'wp-mem' );
				$formatted_replies[] = array(
					'id'          => 'rep_core_' . (int) $child->comment_ID,
					'author_id'   => $child_author_id,
					'author_name' => $child_author_name,
					'content'     => (string) $child->comment_content,
					'mentions'    => is_array( $child_mentions ) ? $child_mentions : array(),
					'created_at'  => $child_ts,
				);
			}

			$resolved_by = 0;
			$resolved_at = 0;
			if ( $is_resolved ) {
				$meta_by     = absint( get_comment_meta( $root_id, '_wp_mem_resolved_by', true ) );
				$meta_at     = absint( get_comment_meta( $root_id, '_wp_mem_resolved_at', true ) );
				$resolved_by = $meta_by > 0 ? $meta_by : $last_resolved_by;
				$resolved_at = $meta_at > 0 ? $meta_at : ( $last_resolved_at > 0 ? $last_resolved_at : $updated_at );
			}

			$root_mentions = get_comment_meta( $root_id, '_wp_mem_mentions', true );
			$saved_anchor  = get_comment_meta( $root_id, WP_MEM_CORE_NOTE_ANCHOR_META, true );
			$author_name   = '' !== trim( (string) $root->comment_author ) ? (string) $root->comment_author : __( 'Editor', 'wp-mem' );

			$threads[] = array(
				'id'              => wp_mem_core_notes_format_id( $root_id ),
				'core_comment_id' => $root_id,
				'page_id'         => (int) $post->ID,
				'author_id'       => (int) $root->user_id,
				'author_name'     => $author_name,
				'content'         => (string) $root->comment_content,
				'status'          => $is_resolved ? 'resolved' : 'open',
				'resolved_by'     => $resolved_by,
				'resolved_at'     => $resolved_at,
				'anchor'          => is_array( $saved_anchor ) ? $saved_anchor : null,
				'mentions'        => is_array( $root_mentions ) ? $root_mentions : array(),
				'replies'         => $formatted_replies,
				'created_at'      => $root_created,
				'updated_at'      => $updated_at,
			);
		}

		return $threads;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_create' ) ) {
	/**
	 * Create a WordPress core Note (`comment_type = 'note'`, open status `'0'`)
	 * with optional preserved anchor and mention metadata.
	 *
	 * @param WP_Post                   $post     Owning post.
	 * @param int                       $user_id  Author user ID.
	 * @param string                    $content  Sanitized/tokenized note content.
	 * @param array<int, array>         $mentions Sanitized mention descriptors.
	 * @param array<string, mixed>|null $anchor   Optional anchor payload.
	 * @return string|WP_Error Formatted core note ID ('note_core_<id>') or WP_Error.
	 */
	function wp_mem_core_notes_create( WP_Post $post, $user_id, $content, array $mentions = array(), $anchor = null ) {
		$user = get_userdata( absint( $user_id ) );
		$cid  = wp_insert_comment(
			array(
				'comment_post_ID'      => (int) $post->ID,
				'comment_parent'       => 0,
				'user_id'              => absint( $user_id ),
				'comment_author'       => $user ? $user->display_name : __( 'Editor', 'wp-mem' ),
				'comment_author_email' => $user ? $user->user_email : '',
				'comment_content'      => (string) $content,
				'comment_type'         => 'note',
				'comment_approved'     => 0,
			)
		);

		if ( ! $cid || is_wp_error( $cid ) ) {
			return new WP_Error( 'wp_mem_note_failed', __( 'Could not save editorial note.', 'wp-mem' ), array( 'status' => 500 ) );
		}

		$cid = (int) $cid;
		if ( ! empty( $mentions ) ) {
			update_comment_meta( $cid, '_wp_mem_mentions', $mentions );
		}
		if ( is_array( $anchor ) && ! empty( $anchor['quote'] ) ) {
			update_comment_meta(
				$cid,
				WP_MEM_CORE_NOTE_ANCHOR_META,
				array(
					'blockId'               => sanitize_text_field( (string) ( $anchor['blockId'] ?? '' ) ),
					'quote'                 => trim( sanitize_text_field( (string) $anchor['quote'] ) ),
					'prefix'                => wp_mem_core_notes_sanitize_context( $anchor['prefix'] ?? '', 'prefix' ),
					'suffix'                => wp_mem_core_notes_sanitize_context( $anchor['suffix'] ?? '', 'suffix' ),
					'attributeKey'          => 'content',
					'coreNoteId'            => $cid,
					'reopenedWithoutMarker' => false,
				)
			);
		}

		return wp_mem_core_notes_format_id( $cid );
	}
}

if ( ! function_exists( 'wp_mem_core_notes_reply' ) ) {
	/**
	 * Append a reply comment (`comment_type = 'note'`) to an existing core Note thread.
	 *
	 * @param WP_Post           $post     Owning post.
	 * @param int               $core_id  Root core Note comment ID.
	 * @param int               $user_id  Replying editor user ID.
	 * @param string            $content  Sanitized/tokenized reply text.
	 * @param array<int, array> $mentions Sanitized mention descriptors.
	 * @return array{replyId: string, participants: int[]}|WP_Error
	 */
	function wp_mem_core_notes_reply( WP_Post $post, $core_id, $user_id, $content, array $mentions = array() ) {
		$root = get_comment( absint( $core_id ) );
		if ( ! ( $root instanceof WP_Comment ) || 'note' !== $root->comment_type || (int) $root->comment_parent !== 0 || (int) $root->comment_post_ID !== (int) $post->ID ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}
		if ( in_array( (string) $root->comment_approved, array( 'trash', 'spam' ), true ) ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		$participants = array( absint( $post->post_author ), absint( $root->user_id ) );
		$siblings     = get_comments(
			array(
				'post_id' => (int) $post->ID,
				'parent'  => (int) $root->comment_ID,
				'type'    => 'note',
				'status'  => array( 'hold', 'approve' ),
			)
		);
		foreach ( (array) $siblings as $sib ) {
			if ( $sib instanceof WP_Comment && absint( $sib->user_id ) > 0 ) {
				$participants[] = absint( $sib->user_id );
			}
		}

		$user = get_userdata( absint( $user_id ) );
		$rid  = wp_insert_comment(
			array(
				'comment_post_ID'      => (int) $post->ID,
				'comment_parent'       => (int) $root->comment_ID,
				'user_id'              => absint( $user_id ),
				'comment_author'       => $user ? $user->display_name : __( 'Editor', 'wp-mem' ),
				'comment_author_email' => $user ? $user->user_email : '',
				'comment_content'      => (string) $content,
				'comment_type'         => 'note',
				'comment_approved'     => 0,
			)
		);

		if ( ! $rid || is_wp_error( $rid ) ) {
			return new WP_Error( 'wp_mem_note_reply_failed', __( 'Could not save editorial note reply.', 'wp-mem' ), array( 'status' => 500 ) );
		}

		$rid = (int) $rid;
		if ( ! empty( $mentions ) ) {
			update_comment_meta( $rid, '_wp_mem_mentions', $mentions );
		}

		return array(
			'replyId'      => 'rep_core_' . $rid,
			'participants' => array_values( array_unique( array_filter( $participants ) ) ),
		);
	}
}

if ( ! function_exists( 'wp_mem_core_notes_set_status' ) ) {
	/**
	 * Resolve or reopen a core Note thread while preserving anchor metadata and
	 * recording WordPress 7.2's standard `_wp_note_status` audit entry.
	 *
	 * @param WP_Post $post    Owning post.
	 * @param int     $core_id Root core Note comment ID.
	 * @param int     $user_id Acting editor user ID.
	 * @param string  $status  'open' or 'resolved'.
	 * @return true|WP_Error
	 */
	function wp_mem_core_notes_set_status( WP_Post $post, $core_id, $user_id, $status ) {
		$root = get_comment( absint( $core_id ) );
		if ( ! ( $root instanceof WP_Comment ) || 'note' !== $root->comment_type || (int) $root->comment_parent !== 0 || (int) $root->comment_post_ID !== (int) $post->ID ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}
		if ( in_array( (string) $root->comment_approved, array( 'trash', 'spam' ), true ) ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		// Snapshot any live `<mark class="wp-note">` anchor before changing resolution status.
		wp_mem_core_notes_capture_anchors_for_post( (int) $post->ID, $post );

		$target_approved = ( 'resolved' === $status ) ? 'approve' : 'hold';
		wp_set_comment_status( (int) $root->comment_ID, $target_approved );

		$user = get_userdata( absint( $user_id ) );
		$log  = wp_insert_comment(
			array(
				'comment_post_ID'      => (int) $post->ID,
				'comment_parent'       => (int) $root->comment_ID,
				'user_id'              => absint( $user_id ),
				'comment_author'       => $user ? $user->display_name : __( 'Editor', 'wp-mem' ),
				'comment_author_email' => $user ? $user->user_email : '',
				'comment_content'      => '',
				'comment_type'         => 'note',
				'comment_approved'     => ( 'resolved' === $status ) ? 1 : 0,
			)
		);
		if ( $log && ! is_wp_error( $log ) ) {
			update_comment_meta( (int) $log, '_wp_note_status', ( 'resolved' === $status ) ? 'resolved' : 'reopen' );
		}

		if ( 'resolved' === $status ) {
			update_comment_meta( (int) $root->comment_ID, '_wp_mem_resolved_by', absint( $user_id ) );
			update_comment_meta( (int) $root->comment_ID, '_wp_mem_resolved_at', time() );
		} else {
			delete_comment_meta( (int) $root->comment_ID, '_wp_mem_resolved_by' );
			delete_comment_meta( (int) $root->comment_ID, '_wp_mem_resolved_at' );
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_core_notes_register_rest' ) ) {
	/**
	 * Expose preserved core Note anchor metadata strictly to editors of that post
	 * and provide an editor-only route for saving a minimal quote before core removes
	 * `<mark class="wp-note">` on resolve.
	 *
	 * @return void
	 */
	function wp_mem_core_notes_register_rest() {
		register_rest_field(
			'comment',
			'wp_mem_note_anchor',
			array(
				'get_callback' => static function ( $comment_arr ) {
					$cid     = absint( $comment_arr['id'] ?? 0 );
					$comment = $cid > 0 ? get_comment( $cid ) : null;
					if ( ! ( $comment instanceof WP_Comment ) || 'note' !== $comment->comment_type || (int) $comment->comment_parent !== 0 ) {
						return null;
					}
					$post_id = (int) $comment->comment_post_ID;
					$can     = function_exists( 'wp_mem_sharing_can' )
						? wp_mem_sharing_can( $post_id, 'edit', get_current_user_id() )
						: current_user_can( 'edit_post', $post_id );
					if ( ! $can ) {
						return null;
					}
					$saved = get_comment_meta( $cid, WP_MEM_CORE_NOTE_ANCHOR_META, true );
					if ( ! is_array( $saved ) || empty( $saved['quote'] ) ) {
						return null;
					}
					return array(
						'quote'                 => (string) $saved['quote'],
						'prefix'                => (string) ( $saved['prefix'] ?? '' ),
						'suffix'                => (string) ( $saved['suffix'] ?? '' ),
						'blockPath'             => (string) ( $saved['blockPath'] ?? '' ),
						'blockIndex'            => isset( $saved['blockIndex'] ) ? (int) $saved['blockIndex'] : 0,
						'attributeKey'          => (string) ( $saved['attributeKey'] ?? 'content' ),
						'reopenedWithoutMarker' => ! empty( $saved['reopenedWithoutMarker'] ),
					);
				},
				'schema'       => array(
					'description' => __( 'Preserved minimal quote and block reference for an editorial note.', 'wp-mem' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view', 'edit' ),
				),
			)
		);

		register_rest_route(
			'wp-mem/v1',
			'/sharing/pages/(?P<id>\d+)/notes/(?P<note_id>[a-zA-Z0-9_-]+)/anchor',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_core_notes_rest_save_anchor',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_core_notes_rest_save_anchor' ) ) {
	/**
	 * POST /wp-mem/v1/sharing/pages/{id}/notes/{note_id}/anchor
	 *
	 * Editor-only persistence of minimal quote/context for a core Note so resolving
	 * before the first post save still retains the exact quoted selection.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	function wp_mem_core_notes_rest_save_anchor( WP_REST_Request $request ) {
		$page_id = absint( $request['id'] );
		$user_id = get_current_user_id();
		if ( ! function_exists( 'wp_mem_sharing_can' ) || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
			return function_exists( 'wp_mem_sharing_forbidden' )
				? wp_mem_sharing_forbidden( __( 'Only editors can update editorial note anchors.', 'wp-mem' ) )
				: new WP_Error( 'wp_mem_forbidden', __( 'Forbidden.', 'wp-mem' ), array( 'status' => 403 ) );
		}

		$core_id = wp_mem_core_notes_parse_id( (string) $request['note_id'] );
		if ( $core_id <= 0 ) {
			return new WP_Error( 'wp_mem_invalid_note_id', __( 'Invalid core note identifier.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$comment = get_comment( $core_id );
		if ( ! ( $comment instanceof WP_Comment ) || 'note' !== $comment->comment_type || (int) $comment->comment_parent !== 0 || (int) $comment->comment_post_ID !== $page_id ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Editorial note not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		$quote = trim( sanitize_text_field( (string) $request->get_param( 'quote' ) ) );
		if ( '' === $quote ) {
			return new WP_Error( 'wp_mem_invalid_anchor', __( 'Anchor quote cannot be empty.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$block_path    = preg_replace( '/[^0-9.]/', '', (string) $request->get_param( 'blockPath' ) );
		$attribute_key = sanitize_key( (string) ( $request->get_param( 'attributeKey' ) ?: 'content' ) );
		$anchor        = array(
			'quote'                 => $quote,
			'prefix'                => wp_mem_core_notes_sanitize_context( $request->get_param( 'prefix' ) ?? '', 'prefix' ),
			'suffix'                => wp_mem_core_notes_sanitize_context( $request->get_param( 'suffix' ) ?? '', 'suffix' ),
			'blockId'               => '' !== $block_path ? 'core-block:' . $block_path : '',
			'blockIndex'            => absint( $request->get_param( 'blockIndex' ) ),
			'blockPath'             => $block_path,
			'blockName'             => sanitize_text_field( (string) $request->get_param( 'blockName' ) ),
			'attributeKey'          => '' !== $attribute_key ? $attribute_key : 'content',
			'coreNoteId'            => $core_id,
			'reopenedWithoutMarker' => false,
		);

		update_comment_meta( $core_id, WP_MEM_CORE_NOTE_ANCHOR_META, $anchor );

		return rest_ensure_response(
			array(
				'noteId' => wp_mem_core_notes_format_id( $core_id ),
				'anchor' => $anchor,
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_core_notes_enqueue_editor_assets' ) ) {
	/**
	 * Enqueue the core Notes anchor preservation & reopen restoration helper in the block editor.
	 *
	 * @return void
	 */
	function wp_mem_core_notes_enqueue_editor_assets() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$base_url    = defined( 'WP_MEM_URL' ) ? WP_MEM_URL : plugin_dir_url( dirname( __DIR__ ) );
		$base_dir    = defined( 'WP_MEM_DIR' ) ? WP_MEM_DIR : plugin_dir_path( dirname( __DIR__ ) );
		$script_rel  = 'assets/features/65.js';
		$script_path = $base_dir . $script_rel;
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		wp_enqueue_script(
			'wp-mem-core-notes-anchors',
			$base_url . $script_rel,
			array( 'wp-data', 'wp-rich-text', 'wp-api-fetch' ),
			(string) filemtime( $script_path ),
			true
		);
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'save_post', 'wp_mem_core_notes_capture_anchors_for_post', 20, 2 );
	add_action( 'wp_set_comment_status', 'wp_mem_core_notes_on_status_change', 10, 2 );
	add_action( 'rest_api_init', 'wp_mem_core_notes_register_rest' );
	add_action( 'enqueue_block_editor_assets', 'wp_mem_core_notes_enqueue_editor_assets' );
}
