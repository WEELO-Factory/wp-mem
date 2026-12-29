<?php
/**
 * WordPress Abilities API operations for wp-mem discussions, anchored private notes,
 * thread resolution, inline mentions, notifications, inbox, and email-producing events (#63–69).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared JSON Schema for a typed mention input item in comments and private notes.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_discussions_mention_input_schema(): array {
	return wp_mem_mcp_object(
		array(
			'type'  => wp_mem_mcp_string( 'Mention kind.', array( 'person', 'page', 'date' ) ),
			'id'    => wp_mem_mcp_id( 'Target user ID (for person) or readable page ID (for page).' ),
			'value' => wp_mem_mcp_string( 'Calendar date in YYYY-MM-DD or supported relative form such as today, tomorrow, yesterday, next week, last week, in N days, or next <weekday> (for date).' ),
			'label' => wp_mem_mcp_string( 'Optional plain text phrase in content corresponding to a mentioned page.' ),
		),
		array( 'type' )
	);
}

/**
 * Shared JSON Schema for a viewer-resolved mention output item in comments and notes.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_discussions_mention_output_schema(): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'type'       => wp_mem_mcp_string( 'Mention kind.', array( 'person', 'page', 'date' ) ),
			'id'         => array( 'type' => 'integer', 'description' => 'User or page ID (0 when a mentioned page is masked for this viewer).' ),
			'value'      => wp_mem_mcp_string( 'Normalized YYYY-MM-DD value for date mentions.' ),
			'label'      => wp_mem_mcp_string( 'Viewer-safe display label (masked when page access is denied).' ),
			'handle'     => wp_mem_mcp_string( 'Safe handle slug for person mentions.' ),
			'href'       => array( 'type' => array( 'string', 'null' ), 'description' => 'Destination URL when accessible, or null.' ),
			'accessible' => array( 'type' => 'boolean', 'description' => 'Whether the target is accessible to the current viewer.' ),
		),
	);
}

/**
 * Shared JSON Schema for a threaded comment node in discussion outputs.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_discussions_comment_output_schema(): array {
	$reply_item = array(
		'type'       => 'object',
		'properties' => array(
			'id'         => array( 'type' => 'integer' ),
			'parentId'   => array( 'type' => 'integer' ),
			'authorId'   => array( 'type' => 'integer' ),
			'authorName' => wp_mem_mcp_string(),
			'content'    => wp_mem_mcp_string( 'Viewer-resolved comment text with inaccessible page mentions masked.' ),
			'mentions'   => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_output_schema() ),
			'createdAt'  => wp_mem_mcp_string(),
			'replies'    => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
		),
	);

	return array(
		'type'       => 'object',
		'properties' => array(
			'id'         => array( 'type' => 'integer' ),
			'parentId'   => array( 'type' => 'integer' ),
			'authorId'   => array( 'type' => 'integer' ),
			'authorName' => wp_mem_mcp_string(),
			'content'    => wp_mem_mcp_string( 'Viewer-resolved comment text with inaccessible page mentions masked.' ),
			'mentions'   => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_output_schema() ),
			'createdAt'  => wp_mem_mcp_string(),
			'replies'    => wp_mem_mcp_list( $reply_item ),
		),
	);
}

/**
 * Shared JSON Schema for an editor-only private note item in discussion outputs.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_discussions_note_output_schema(): array {
	$anchor_schema = array(
		'type'       => array( 'object', 'null' ),
		'properties' => array(
			'blockId'     => wp_mem_mcp_string(),
			'quote'       => wp_mem_mcp_string(),
			'prefix'      => wp_mem_mcp_string( 'Bounded surrounding text immediately before the quote.' ),
			'suffix'      => wp_mem_mcp_string( 'Bounded surrounding text immediately after the quote.' ),
			'startOffset' => array( 'type' => array( 'integer', 'null' ) ),
			'endOffset'   => array( 'type' => array( 'integer', 'null' ) ),
			'orphaned'    => array( 'type' => 'boolean', 'description' => 'True when the quoted text no longer matches the current page text.' ),
			'ambiguous'   => array( 'type' => 'boolean', 'description' => 'True when multiple occurrences match equally without distinguishing context.' ),
			'matchCount'  => array( 'type' => 'integer', 'description' => 'Number of matching occurrences in the current page text.' ),
		),
	);

	$note_reply_schema = array(
		'type'       => 'object',
		'properties' => array(
			'id'         => wp_mem_mcp_string(),
			'authorId'   => array( 'type' => 'integer' ),
			'authorName' => wp_mem_mcp_string(),
			'content'    => wp_mem_mcp_string(),
			'mentions'   => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_output_schema() ),
			'createdAt'  => wp_mem_mcp_string(),
		),
	);

	return array(
		'type'       => 'object',
		'properties' => array(
			'id'         => wp_mem_mcp_string(),
			'authorId'   => array( 'type' => 'integer' ),
			'authorName' => wp_mem_mcp_string(),
			'content'    => wp_mem_mcp_string(),
			'status'     => wp_mem_mcp_string( 'Thread status.', array( 'open', 'resolved' ) ),
			'resolvedBy' => wp_mem_mcp_string(),
			'resolvedAt' => array( 'type' => array( 'string', 'null' ) ),
			'anchor'     => $anchor_schema,
			'mentions'   => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_output_schema() ),
			'replies'    => wp_mem_mcp_list( $note_reply_schema ),
			'createdAt'  => wp_mem_mcp_string(),
			'updatedAt'  => wp_mem_mcp_string(),
		),
	);
}

/**
 * Shared JSON Schema for inbox output properties.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_discussions_inbox_output_properties(): array {
	return array(
		'items'          => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'id'       => wp_mem_mcp_string(),
					'pageId'   => array( 'type' => 'integer' ),
					'title'    => wp_mem_mcp_string(),
					'message'  => wp_mem_mcp_string(),
					'read'     => array( 'type' => 'boolean' ),
					'created'  => wp_mem_mcp_string(),
					'scope'    => wp_mem_mcp_string( 'Permitted discussion scope when the target thread still exists.', array( 'comment', 'note' ) ),
					'threadId' => wp_mem_mcp_string( 'Permitted discussion thread identifier matching get-discussions comments[].id or notes[].id when available.' ),
					'route'    => wp_mem_mcp_object(
						array(
							'view' => wp_mem_mcp_string( 'Workspace destination view.', array( 'read', 'database', 'databases' ) ),
							'id'   => wp_mem_mcp_id( 'Optional target object ID.' ),
						),
						array( 'view' )
					),
				),
			)
		),
		'unread'         => array( 'type' => 'integer', 'description' => 'Count of unread accessible inbox notifications.' ),
		'visiblePageIds' => wp_mem_mcp_list( wp_mem_mcp_id() ),
		'followUps'      => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'id'           => wp_mem_mcp_string(),
					'kind'         => wp_mem_mcp_string( 'Unresolved follow-up kind.', array( 'task', 'note', 'checklist', 'pending' ) ),
					'pageId'       => array( 'type' => 'integer' ),
					'title'        => wp_mem_mcp_string(),
					'status'       => wp_mem_mcp_string(),
					'dueDate'      => wp_mem_mcp_string( 'YYYY-MM-DD due date when set, otherwise empty.' ),
					'overdue'      => array( 'type' => 'boolean' ),
					'assignedToMe' => array( 'type' => 'boolean' ),
					'openCount'    => array( 'type' => 'integer' ),
					'databaseId'   => array( 'type' => 'integer' ),
					'databaseName' => wp_mem_mcp_string(),
					'scope'        => wp_mem_mcp_string( 'Discussion scope when opening an unresolved note thread.', array( 'note' ) ),
					'threadId'     => wp_mem_mcp_string( 'Note identifier when opening an unresolved editorial note thread.' ),
					'updated'      => wp_mem_mcp_string(),
				),
			)
		),
		'followUpCount'      => array( 'type' => 'integer', 'description' => 'Total count of accessible unresolved workspace follow-ups.' ),
		'followUpPagination' => wp_mem_mcp_object(
			array(
				'page'       => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Current 1-based follow-up page number (clamped to totalPages).' ),
				'perPage'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 25, 'description' => 'Maximum follow-ups returned per page.' ),
				'total'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Total accessible unresolved follow-ups across all pages.' ),
				'totalPages' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Total follow-up pages available.' ),
				'hasMore'    => array( 'type' => 'boolean', 'description' => 'True when another page of follow-ups follows this page.' ),
			),
			array( 'page', 'perPage', 'total', 'totalPages', 'hasMore' )
		),
	);
}

/**
 * Validate a note ID path segment against a strict safe pattern.
 *
 * @param string $note_id Candidate note ID.
 * @return string|WP_Error Validated note ID or 400 WP_Error.
 */
function wp_mem_mcp_discussions_validate_note_id( string $note_id ): string|WP_Error {
	$note_id = trim( $note_id );
	if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $note_id ) ) {
		return new WP_Error(
			'wp_mem_invalid_note_id',
			__( 'Invalid editorial note identifier.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	return $note_id;
}

/**
 * Resolve a reference date (today) string or default to the site's current YYYY-MM-DD date.
 *
 * @param string $raw_today Optional YYYY-MM-DD input.
 * @return string|WP_Error Validated YYYY-MM-DD date or 400 WP_Error.
 */
function wp_mem_mcp_discussions_resolve_today( string $raw_today ): string|WP_Error {
	$trimmed = trim( $raw_today );
	if ( '' === $trimmed ) {
		return wp_date( 'Y-m-d' );
	}
	$parsed = wp_mem_mentions_parse_iso_date( $trimmed );
	if ( null === $parsed ) {
		return new WP_Error(
			'wp_mem_invalid_date',
			__( 'Reference date must be a valid YYYY-MM-DD calendar date.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	return $parsed;
}

/**
 * Check whether a post is a mentionable workspace page or post readable by the given user.
 * Excludes trashed/auto-draft/password-locked items and private wp_mem_record posts.
 *
 * @param int $target_id Candidate post ID.
 * @param int $user_id   Viewing user ID.
 * @return WP_Post|null Readable target post or null.
 */
function wp_mem_mcp_discussions_readable_mention_page( int $target_id, int $user_id ): ?WP_Post {
	if ( $target_id <= 0 || $user_id <= 0 ) {
		return null;
	}
	$target = get_post( $target_id );
	if ( ! ( $target instanceof WP_Post ) ) {
		return null;
	}
	if ( ! in_array( $target->post_type, array( 'page', 'post' ), true ) ) {
		return null;
	}
	if ( ! wp_mem_sharing_can( $target_id, 'read', $user_id ) ) {
		return null;
	}
	return $target;
}

/**
 * Validate and normalize discussion message content and typed mentions for the current user.
 * Rejects inaccessible page mentions, non-existent users, and invalid dates; prevents
 * forged [[page:ID]] tokens for records or inaccessible pages from leaking.
 *
 * @param string               $raw_content  Submitted message text.
 * @param array<int, mixed>    $raw_mentions Submitted typed mention descriptors.
 * @param int                  $user_id      Current authenticated user ID.
 * @return array{content: string, mentions: array<int, array<string, mixed>>}|WP_Error
 */
function wp_mem_mcp_discussions_prepare_message_payload( string $raw_content, array $raw_mentions, int $user_id ): array|WP_Error {
	$content = trim( $raw_content );
	if ( '' === $content ) {
		return new WP_Error(
			'wp_mem_empty_message',
			__( 'Message text cannot be empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	// Sanitize any [[page:ID]] tokens in raw text so records or inaccessible pages can never be forged.
	if ( false !== strpos( $content, '[[page:' ) ) {
		$sanitized = preg_replace_callback(
			'/\[\[page:(\d+)\]\]/',
			static function ( array $matches ) use ( $user_id ): mixed {
				$pid = absint( $matches[1] );
				return null !== wp_mem_mcp_discussions_readable_mention_page( $pid, $user_id )
					? $matches[0]
					: __( 'Private page', 'wp-mem' );
			},
			$content
		);
		if ( is_string( $sanitized ) ) {
			$content = $sanitized;
		}
	}

	$today      = wp_date( 'Y-m-d' );
	$normalized = array();
	$seen       = array();

	foreach ( $raw_mentions as $item ) {
		if ( ! is_array( $item ) ) {
			return new WP_Error(
				'wp_mem_invalid_mention',
				__( 'Each mention must be a typed mention object.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		$type = sanitize_key( (string) ( $item['type'] ?? '' ) );
		if ( 'person' === $type ) {
			$uid  = absint( $item['id'] ?? 0 );
			$user = $uid > 0 ? get_userdata( $uid ) : false;
			if ( ! ( $user instanceof WP_User ) ) {
				return new WP_Error(
					'wp_mem_invalid_mention_person',
					__( 'Mentioned user was not found.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$key = 'person:' . $uid;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$normalized[] = array(
				'type'  => 'person',
				'id'    => $uid,
				'label' => wp_mem_mentions_safe_user_label( $user ),
			);
		} elseif ( 'page' === $type ) {
			$pid    = absint( $item['id'] ?? 0 );
			$target = wp_mem_mcp_discussions_readable_mention_page( $pid, $user_id );
			if ( null === $target ) {
				return new WP_Error(
					'wp_mem_mention_page_forbidden',
					__( 'You do not have permission to mention that page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			$key = 'page:' . $pid;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$entry        = array(
				'type' => 'page',
				'id'   => $pid,
			);
			$raw_label = trim( sanitize_text_field( (string) ( $item['label'] ?? '' ) ) );
			if ( '' !== $raw_label ) {
				$entry['label'] = $raw_label;
			}
			$normalized[] = $entry;
		} elseif ( 'date' === $type ) {
			$raw_val = trim( (string) ( $item['value'] ?? '' ) );
			$iso     = wp_mem_mentions_resolve_date_query( $raw_val, $today );
			if ( null === $iso ) {
				return new WP_Error(
					'wp_mem_invalid_mention_date',
					__( 'Mentioned date must be a valid YYYY-MM-DD date or supported relative date.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$key = 'date:' . $iso;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$normalized[] = array(
				'type'  => 'date',
				'value' => $iso,
				'label' => $iso,
			);
		} else {
			return new WP_Error(
				'wp_mem_invalid_mention_type',
				__( 'Mention type must be person, page, or date.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	return array(
		'content'  => $content,
		'mentions' => $normalized,
	);
}

/**
 * Extract viewer-resolved inline mention metadata from a page's stored block content.
 * Masks inaccessible private/draft/trashed/password-locked pages and records so
 * unauthorized viewers never learn private titles, IDs, or links.
 *
 * @param WP_Post $post    Host page post object.
 * @param int     $user_id Viewing user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_discussions_extract_page_mentions( WP_Post $post, int $user_id ): array {
	$html = (string) $post->post_content;
	if ( '' === $html || false === strpos( $html, 'data-wp-mem-mention-kind' ) ) {
		return array();
	}

	$pattern = '/<(span|time)\b([^>]*\bdata-wp-mem-mention-kind\s*=\s*(?:"(?:person|page|date)"|\'(?:person|page|date)\')[^>]*)>(.*?)<\/\1>/is';
	if ( ! preg_match_all( $pattern, $html, $matches, PREG_SET_ORDER ) ) {
		return array();
	}

	$mentions = array();
	foreach ( $matches as $match ) {
		$attrs = wp_mem_mentions_parse_attributes( $match[2] );
		$kind  = (string) ( $attrs['data-wp-mem-mention-kind'] ?? '' );
		$id    = (string) ( $attrs['data-wp-mem-mention-id'] ?? '' );

		if ( 'person' === $kind ) {
			$uid  = absint( $id );
			$user = $uid > 0 ? get_userdata( $uid ) : false;
			if ( $user instanceof WP_User ) {
				$mentions[] = array(
					'type'       => 'person',
					'id'         => (int) $user->ID,
					'label'      => wp_mem_mentions_safe_user_label( $user ),
					'handle'     => wp_mem_mentions_safe_user_handle( $user ),
					'href'       => esc_url_raw( (string) get_author_posts_url( $user->ID ) ),
					'accessible' => true,
				);
			} else {
				$mentions[] = array(
					'type'       => 'person',
					'id'         => 0,
					'label'      => __( 'Unknown person', 'wp-mem' ),
					'handle'     => '',
					'href'       => null,
					'accessible' => false,
				);
			}
		} elseif ( 'page' === $kind ) {
			$pid    = absint( $id );
			$target = wp_mem_mcp_discussions_readable_mention_page( $pid, $user_id );
			if ( null !== $target ) {
				$title      = wp_mem_document_safe_title( $target );
				$mentions[] = array(
					'type'       => 'page',
					'id'         => (int) $target->ID,
					'label'      => '' !== $title ? $title : __( 'Untitled page', 'wp-mem' ),
					'href'       => esc_url_raw( (string) get_permalink( $target ) ),
					'accessible' => true,
				);
			} else {
				$mentions[] = array(
					'type'       => 'page',
					'id'         => 0,
					'label'      => __( 'Restricted page', 'wp-mem' ),
					'href'       => null,
					'accessible' => false,
				);
			}
		} elseif ( 'date' === $kind ) {
			$raw_date = '' !== $id ? $id : (string) ( $attrs['datetime'] ?? '' );
			$iso_date = wp_mem_mentions_parse_iso_date( $raw_date );
			if ( null !== $iso_date ) {
				$mentions[] = array(
					'type'       => 'date',
					'value'      => $iso_date,
					'label'      => $iso_date,
					'href'       => null,
					'accessible' => true,
				);
			}
		}
	}

	return $mentions;
}

/**
 * Render a page's HTML with inline mentions resolved and masked for the current viewer.
 *
 * @param WP_Post $post    Host page post object.
 * @param int     $user_id Viewing user ID.
 */
function wp_mem_mcp_discussions_render_page_html( WP_Post $post, int $user_id ): string {
	$resolved_raw = wp_mem_mentions_render_resolved_html( (string) $post->post_content );
	$clone        = clone $post;
	$clone->post_content = $resolved_raw;

	// Re-resolve page links for shared readers while keeping inaccessible pages masked.
	$rendered = wp_mem_document_render_content( $clone );
	return wp_mem_mentions_render_resolved_html( $rendered );
}

/**
 * Insert inline mention HTML into a single text block's inner HTML.
 *
 * @param string $html         Existing block inner HTML.
 * @param string $insertion    Safe HTML snippet containing the mention token.
 * @param string $replace_text Optional plain text substring to replace inside text nodes.
 * @return string|WP_Error Updated inner HTML or 409 WP_Error if replaceText was not found.
 */
function wp_mem_mcp_discussions_insert_into_block_html( string $html, string $insertion, string $replace_text ): string|WP_Error {
	if ( '' !== $replace_text ) {
		$parts   = preg_split( '/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$escaped = esc_html( $replace_text );
		$found   = false;

		if ( is_array( $parts ) ) {
			foreach ( $parts as $idx => $part ) {
				if ( 0 !== ( $idx % 2 ) ) {
					continue;
				}
				$pos = strpos( $part, $escaped );
				if ( false !== $pos ) {
					$parts[ $idx ] = substr( $part, 0, $pos ) . $insertion . substr( $part, $pos + strlen( $escaped ) );
					$found         = true;
					break;
				}
				if ( $escaped !== $replace_text ) {
					$raw_pos = strpos( $part, $replace_text );
					if ( false !== $raw_pos ) {
						$parts[ $idx ] = substr( $part, 0, $raw_pos ) . $insertion . substr( $part, $raw_pos + strlen( $replace_text ) );
						$found         = true;
						break;
					}
				}
			}
			if ( $found ) {
				return implode( '', $parts );
			}
		}

		return new WP_Error(
			'wp_mem_mention_target_not_found',
			__( 'The specified text to replace was not found in the target block.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	if ( preg_match( '/(<\/[a-zA-Z0-9]+>\s*)$/', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
		$offset = (int) $matches[1][1];
		$before = substr( $html, 0, $offset );
		$after  = substr( $html, $offset );
		$plain  = wp_strip_all_tags( $before );
		$pad    = ( '' !== trim( $plain ) && ! preg_match( '/\s$/', $plain ) && ! preg_match( '/^[\s.,;:!?)]/', $insertion ) )
			? ' '
			: '';
		return $before . $pad . $insertion . $after;
	}

	$pad = ( '' !== trim( wp_strip_all_tags( $html ) ) && ! preg_match( '/\s$/', $html ) ) ? ' ' : '';
	return $html . $pad . $insertion;
}

/**
 * Update a parsed Gutenberg block's innerHTML and matching innerContent chunk.
 *
 * @param array<string, mixed> $block        Parsed block array.
 * @param string               $insertion    Safe HTML snippet to insert.
 * @param string               $replace_text Optional substring to replace.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_discussions_mutate_block( array $block, string $insertion, string $replace_text ): array|WP_Error {
	$name = (string) ( $block['blockName'] ?? '' );

	if ( 'core/quote' === $name && ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		$last_para = -1;
		foreach ( $block['innerBlocks'] as $idx => $inner ) {
			if ( is_array( $inner ) && 'core/paragraph' === ( $inner['blockName'] ?? '' ) ) {
				$last_para = $idx;
			}
		}
		if ( $last_para >= 0 ) {
			$updated_inner = wp_mem_mcp_discussions_mutate_block( $block['innerBlocks'][ $last_para ], $insertion, $replace_text );
			if ( is_wp_error( $updated_inner ) ) {
				return $updated_inner;
			}
			$block['innerBlocks'][ $last_para ] = $updated_inner;
			return $block;
		}
	}

	$supported = array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/preformatted', 'core/verse' );
	if ( ! in_array( $name, $supported, true ) ) {
		return new WP_Error(
			'wp_mem_unsupported_block',
			__( 'Inline mentions can only be inserted into text blocks.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$inner_html = (string) ( $block['innerHTML'] ?? '' );
	$updated    = wp_mem_mcp_discussions_insert_into_block_html( $inner_html, $insertion, $replace_text );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}

	$block['innerHTML'] = $updated;
	if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
		$replaced_chunk = false;
		foreach ( $block['innerContent'] as $ci => $chunk ) {
			if ( is_string( $chunk ) ) {
				$block['innerContent'][ $ci ] = $updated;
				$replaced_chunk               = true;
				break;
			}
		}
		if ( ! $replaced_chunk ) {
			$block['innerContent'] = array( $updated );
		}
	} else {
		$block['innerContent'] = array( $updated );
	}

	return $block;
}

/**
 * Identify private-note inbox item IDs that the user can no longer view (e.g. edit access revoked).
 *
 * @return array<string, bool> Map of disallowed item IDs.
 */
function wp_mem_mcp_discussions_disallowed_note_inbox_ids( int $user_id ): array {
	$raw = get_user_option( 'wp_mem_inbox', $user_id );
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$disallowed = array();
	foreach ( $raw as $index => $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$is_note = function_exists( 'wp_mem_commands_parse_inbox_target' )
			? ! empty( wp_mem_commands_parse_inbox_target( $entry )['isNote'] )
			: ( 'note' === sanitize_key( (string) ( $entry['scope'] ?? 'comment' ) ) );
		if ( ! $is_note ) {
			continue;
		}
		$page_id = absint( $entry['pageId'] ?? 0 );
		if ( $page_id <= 0 || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
			$item_id = isset( $entry['id'] ) && '' !== (string) $entry['id']
				? sanitize_text_field( (string) $entry['id'] )
				: 'inbox-' . $page_id . '-' . $index;
			$disallowed[ $item_id ] = true;
		}
	}

	return $disallowed;
}

/**
 * Enforce private-note editor permission filtering on inbox responses.
 *
 * @param array<string, mixed> $inbox   Decoded inbox response array.
 * @return array<string, mixed>
 */
function wp_mem_mcp_discussions_filter_inbox( array $inbox, int $user_id ): array {
	$raw_follow_ups = (array) ( $inbox['followUps'] ?? array() );
	$follow_ups     = array();
	foreach ( $raw_follow_ups as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$pid = absint( $entry['pageId'] ?? 0 );
		if ( $pid <= 0 ) {
			continue;
		}
		if ( 'note' === (string) ( $entry['kind'] ?? '' ) && ! wp_mem_sharing_can( $pid, 'edit', $user_id ) ) {
			continue;
		}
		if ( ! wp_mem_sharing_can( $pid, 'read', $user_id ) ) {
			continue;
		}
		$follow_ups[] = $entry;
	}

	$removed         = max( 0, count( $raw_follow_ups ) - count( $follow_ups ) );
	$raw_pagination  = is_array( $inbox['followUpPagination'] ?? null ) ? $inbox['followUpPagination'] : array();
	$per_page        = max( 1, min( 25, absint( $raw_pagination['perPage'] ?? 12 ) ?: 12 ) );
	$follow_up_count = isset( $inbox['followUpCount'] )
		? max( count( $follow_ups ), absint( $inbox['followUpCount'] ) - $removed )
		: count( $follow_ups );
	$total_pages     = max( 1, (int) ceil( $follow_up_count / $per_page ) );
	$page            = min( max( 1, absint( $raw_pagination['page'] ?? 1 ) ?: 1 ), $total_pages );
	$pagination      = array(
		'page'       => $page,
		'perPage'    => $per_page,
		'total'      => $follow_up_count,
		'totalPages' => $total_pages,
		'hasMore'    => $page < $total_pages,
	);

	$disallowed = wp_mem_mcp_discussions_disallowed_note_inbox_ids( $user_id );
	if ( ! $disallowed || ! isset( $inbox['items'] ) || ! is_array( $inbox['items'] ) ) {
		$inbox['followUps']          = $follow_ups;
		$inbox['followUpCount']      = $follow_up_count;
		$inbox['followUpPagination'] = $pagination;
		return $inbox;
	}

	$items       = array();
	$unread      = 0;
	$visible_map = array();

	foreach ( $inbox['items'] as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$id = (string) ( $item['id'] ?? '' );
		if ( '' !== $id && isset( $disallowed[ $id ] ) ) {
			continue;
		}
		$items[] = $item;
		if ( empty( $item['read'] ) ) {
			++$unread;
		}
		$pid = absint( $item['pageId'] ?? 0 );
		if ( $pid > 0 ) {
			$visible_map[ $pid ] = $pid;
		}
	}

	return array(
		'items'              => $items,
		'unread'             => $unread,
		'visiblePageIds'     => array_values( $visible_map ),
		'followUps'          => $follow_ups,
		'followUpCount'      => $follow_up_count,
		'followUpPagination' => $pagination,
	);
}

/**
 * Build normalized date suggestions for a query string relative to a YYYY-MM-DD reference date.
 *
 * @param string $query Sanitized mention query without leading @.
 * @param string $today Validated YYYY-MM-DD reference date.
 * @return array<int, array<string, string>>
 */
function wp_mem_mcp_discussions_suggest_dates( string $query, string $today ): array {
	if ( function_exists( 'wp_mem_mentions_suggest_dates' ) ) {
		$dates = array();
		foreach ( wp_mem_mentions_suggest_dates( $query, $today, true ) as $item ) {
			$dates[] = array(
				'type'  => 'date',
				'value' => (string) $item['value'],
				'label' => (string) $item['label'],
				'hint'  => (string) $item['hint'],
			);
		}
		return $dates;
	}

	$dates   = array();
	$seen    = array();
	$q_lower = strtolower( trim( $query ) );

	$base = strtotime( $today . ' 00:00:00 UTC' ) ?: time();
	$known = array(
		'today'     => gmdate( 'Y-m-d', $base ),
		'tomorrow'  => gmdate( 'Y-m-d', $base + DAY_IN_SECONDS ),
		'yesterday' => gmdate( 'Y-m-d', $base - DAY_IN_SECONDS ),
		'next week' => gmdate( 'Y-m-d', $base + ( 7 * DAY_IN_SECONDS ) ),
		'last week' => gmdate( 'Y-m-d', $base - ( 7 * DAY_IN_SECONDS ) ),
	);

	if ( '' === $q_lower ) {
		return array(
			array(
				'type'  => 'date',
				'value' => $known['today'],
				'label' => $known['today'],
				'hint'  => __( 'Today', 'wp-mem' ),
			),
			array(
				'type'  => 'date',
				'value' => $known['tomorrow'],
				'label' => $known['tomorrow'],
				'hint'  => __( 'Tomorrow', 'wp-mem' ),
			),
		);
	}

	$resolved = wp_mem_mentions_resolve_date_query( $q_lower, $today );
	if ( null !== $resolved ) {
		$seen[ $resolved ] = true;
		$dates[]           = array(
			'type'  => 'date',
			'value' => $resolved,
			'label' => $resolved,
			'hint'  => isset( $known[ $q_lower ] ) ? ucfirst( $q_lower ) : __( 'Date', 'wp-mem' ),
		);
	}

	foreach ( $known as $word => $iso ) {
		if ( 0 === strpos( $word, $q_lower ) && ! isset( $seen[ $iso ] ) ) {
			$seen[ $iso ] = true;
			$dates[]      = array(
				'type'  => 'date',
				'value' => $iso,
				'label' => $iso,
				'hint'  => ucfirst( $word ),
			);
		}
	}

	return $dates;
}

// Read page discussions (public comments + editor-only private notes and resolution state).
wp_mem_mcp_register(
	'get-discussions',
	array( 63, 64, 65 ),
	'Get page discussions',
	'Read threaded public comments, comment-open status, caller capabilities, and (for authorized editors only) anchored private editorial notes and resolution states on a workspace page or record. Page mentions are resolved and masked per viewer.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'Workspace page or record ID.' ),
	),
	array( 'pageId' ),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request( 'GET', '/sharing/pages/' . (int) $input['pageId'] . '/discussions' );
	},
	static function ( array $input ): mixed {
		$page_id = (int) ( $input['pageId'] ?? 0 );
		return null !== wp_mem_sharing_get_valid_page( $page_id )
			&& wp_mem_sharing_can( $page_id, 'read', get_current_user_id() );
	},
	array(
		'pageId'       => array( 'type' => 'integer' ),
		'postStatus'   => wp_mem_mcp_string( 'WordPress post status such as draft, private, or publish.' ),
		'commentsOpen' => array( 'type' => 'boolean' ),
		'canComment'   => array( 'type' => 'boolean' ),
		'canEdit'      => array( 'type' => 'boolean' ),
		'comments'     => wp_mem_mcp_list( wp_mem_mcp_discussions_comment_output_schema() ),
		'notes'        => wp_mem_mcp_list( wp_mem_mcp_discussions_note_output_schema() ),
	)
);

// Post a public comment or threaded reply (with typed mentions, inbox notifications, and email alerts).
wp_mem_mcp_register(
	'add-comment',
	array( 63, 66, 67, 69 ),
	'Post a comment or reply',
	'Post a public comment or threaded reply on an open workspace page or record. Supports typed person, page, and date mentions (tokenizing page mentions so private titles are never stored in plain text). Side effects: delivers deduplicated workspace inbox notifications and may send privacy-redacted email alerts with workspace links to mentioned authorized users and prior thread participants, excluding the sender.',
	'write',
	array(
		'pageId'   => wp_mem_mcp_id( 'Workspace page or record ID.' ),
		'content'  => wp_mem_mcp_string( 'Comment text to post.' ),
		'parentId' => wp_mem_mcp_id( 'Optional parent comment ID on the same page to post a threaded reply.' ),
		'mentions' => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_input_schema() ),
	),
	array( 'pageId', 'content' ),
	static function ( array $input ): mixed {
		$user_id  = get_current_user_id();
		$page_id  = (int) $input['pageId'];
		$prepared = wp_mem_mcp_discussions_prepare_message_payload(
			(string) $input['content'],
			isset( $input['mentions'] ) && is_array( $input['mentions'] ) ? $input['mentions'] : array(),
			$user_id
		);
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$body = array(
			'content'   => $prepared['content'],
			'parent_id' => isset( $input['parentId'] ) ? (int) $input['parentId'] : 0,
			'mentions'  => $prepared['mentions'],
		);

		return wp_mem_mcp_request( 'POST', '/sharing/pages/' . $page_id . '/comments', $body );
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'comment', get_current_user_id() );
	},
	array(
		'commentId' => array( 'type' => 'integer' ),
		'status'    => wp_mem_mcp_string( 'WordPress comment moderation status.', array( 'approve', 'hold', 'spam', 'trash' ) ),
		'comments'  => wp_mem_mcp_list( wp_mem_mcp_discussions_comment_output_schema() ),
	)
);

// Open or close public comments on a page (editors only).
wp_mem_mcp_register(
	'set-discussion-settings',
	array( 63 ),
	'Set page discussion settings',
	'Open or close public comments on a workspace page or record. Requires edit access to the page. Closing comments blocks new comments and replies while keeping existing discussion readable.',
	'set',
	array(
		'pageId'       => wp_mem_mcp_id( 'Workspace page or record ID.' ),
		'commentsOpen' => array( 'type' => 'boolean', 'description' => 'True to allow public comments, false to close comments.' ),
	),
	array( 'pageId', 'commentsOpen' ),
	static function ( array $input ): mixed {
		return wp_mem_mcp_request(
			'POST',
			'/sharing/pages/' . (int) $input['pageId'] . '/discussion-settings',
			array( 'commentsOpen' => (bool) $input['commentsOpen'] )
		);
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'edit', get_current_user_id() );
	},
	array(
		'commentsOpen' => array( 'type' => 'boolean' ),
	)
);

// Create an editor-only private editorial note (optionally anchored to selected text).
wp_mem_mcp_register(
	'add-note',
	array( 64, 66, 67, 69 ),
	'Add a private editorial note',
	'Create an editor-only private note on a workspace page or record, optionally anchored to selected page text and a block ID. Supports typed person, page, and date mentions. Side effects: delivers private-note inbox notifications and privacy-redacted email alerts ONLY to authorized page editors (excluding the sender); non-editors are never notified or emailed.',
	'write',
	array(
		'pageId'   => wp_mem_mcp_id( 'Workspace page or record ID.' ),
		'content'  => wp_mem_mcp_string( 'Private editorial note text.' ),
		'anchor'   => wp_mem_mcp_object(
			array(
				'quote'   => wp_mem_mcp_string( 'Exact selected text passage on the page to anchor the note to.' ),
				'blockId' => wp_mem_mcp_string( 'Optional block identifier containing the quoted text.' ),
				'prefix'  => wp_mem_mcp_string( 'Optional surrounding text immediately before the quote to disambiguate repeated phrases.' ),
				'suffix'  => wp_mem_mcp_string( 'Optional surrounding text immediately after the quote to disambiguate repeated phrases.' ),
			),
			array( 'quote' )
		),
		'mentions' => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_input_schema() ),
	),
	array( 'pageId', 'content' ),
	static function ( array $input ): mixed {
		$user_id  = get_current_user_id();
		$page_id  = (int) $input['pageId'];
		$prepared = wp_mem_mcp_discussions_prepare_message_payload(
			(string) $input['content'],
			isset( $input['mentions'] ) && is_array( $input['mentions'] ) ? $input['mentions'] : array(),
			$user_id
		);
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$body = array(
			'content'  => $prepared['content'],
			'mentions' => $prepared['mentions'],
		);

		if ( isset( $input['anchor'] ) && is_array( $input['anchor'] ) ) {
			$quote = trim( sanitize_text_field( (string) ( $input['anchor']['quote'] ?? '' ) ) );
			if ( '' === $quote ) {
				return new WP_Error(
					'wp_mem_invalid_anchor',
					__( 'Anchored note quote cannot be empty.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$body['anchor'] = array(
				'quote'   => $quote,
				'blockId' => sanitize_text_field( (string) ( $input['anchor']['blockId'] ?? '' ) ),
				'prefix'  => isset( $input['anchor']['prefix'] ) ? (string) $input['anchor']['prefix'] : '',
				'suffix'  => isset( $input['anchor']['suffix'] ) ? (string) $input['anchor']['suffix'] : '',
			);
		}

		return wp_mem_mcp_request( 'POST', '/sharing/pages/' . $page_id . '/notes', $body );
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'edit', get_current_user_id() );
	},
	array(
		'noteId' => wp_mem_mcp_string(),
		'notes'  => wp_mem_mcp_list( wp_mem_mcp_discussions_note_output_schema() ),
	)
);

// Reply to an existing editor-only private editorial note thread.
wp_mem_mcp_register(
	'reply-note',
	array( 64, 66, 67, 69 ),
	'Reply to a private editorial note',
	'Post a reply inside an existing editor-only private note thread on a workspace page or record. Supports typed person, page, and date mentions. Side effects: delivers private-note inbox notifications and privacy-redacted email alerts ONLY to authorized page editors who are thread participants or mentioned (excluding the sender).',
	'write',
	array(
		'pageId'   => wp_mem_mcp_id( 'Workspace page or record ID owning the note.' ),
		'noteId'   => wp_mem_mcp_string( 'Identifier of the private editorial note thread.' ),
		'content'  => wp_mem_mcp_string( 'Reply message text.' ),
		'mentions' => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_input_schema() ),
	),
	array( 'pageId', 'noteId', 'content' ),
	static function ( array $input ): mixed {
		$user_id = get_current_user_id();
		$page_id = (int) $input['pageId'];
		$note_id = wp_mem_mcp_discussions_validate_note_id( (string) $input['noteId'] );
		if ( is_wp_error( $note_id ) ) {
			return $note_id;
		}

		$prepared = wp_mem_mcp_discussions_prepare_message_payload(
			(string) $input['content'],
			isset( $input['mentions'] ) && is_array( $input['mentions'] ) ? $input['mentions'] : array(),
			$user_id
		);
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$body = array(
			'content'  => $prepared['content'],
			'mentions' => $prepared['mentions'],
		);

		return wp_mem_mcp_request( 'POST', '/sharing/pages/' . $page_id . '/notes/' . $note_id . '/replies', $body );
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'edit', get_current_user_id() );
	},
	array(
		'replyId' => wp_mem_mcp_string(),
		'notes'   => wp_mem_mcp_list( wp_mem_mcp_discussions_note_output_schema() ),
	)
);

// Resolve or reopen a private editorial note thread.
wp_mem_mcp_register(
	'set-note-status',
	array( 65 ),
	'Resolve or reopen a note thread',
	'Set an editor-only private note thread status to resolved or open on its owning workspace page or record. Preserves all prior messages and anchor data and updates resolution metadata.',
	'set',
	array(
		'pageId' => wp_mem_mcp_id( 'Workspace page or record ID owning the note.' ),
		'noteId' => wp_mem_mcp_string( 'Identifier of the private editorial note thread.' ),
		'status' => wp_mem_mcp_string( 'Target thread status.', array( 'open', 'resolved' ) ),
	),
	array( 'pageId', 'noteId', 'status' ),
	static function ( array $input ): mixed {
		$page_id = (int) $input['pageId'];
		$note_id = wp_mem_mcp_discussions_validate_note_id( (string) $input['noteId'] );
		if ( is_wp_error( $note_id ) ) {
			return $note_id;
		}

		return wp_mem_mcp_request(
			'POST',
			'/sharing/pages/' . $page_id . '/notes/' . $note_id . '/status',
			array( 'status' => (string) $input['status'] )
		);
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'edit', get_current_user_id() );
	},
	array(
		'notes' => wp_mem_mcp_list( wp_mem_mcp_discussions_note_output_schema() ),
	)
);

// Suggest permitted people, pages, and normalized dates for @mentions.
wp_mem_mcp_register(
	'suggest-mentions',
	array( 66 ),
	'Suggest people, pages, and dates to mention',
	'Search permitted people, readable workspace pages, and unambiguous ISO dates for @mentions in page blocks or page discussions. Pass pageId for a document where you can comment or edit (never databases or view-only pages). Scoped guests never enumerate other workspace users (self-only). Never leaks email addresses, inaccessible pages, or private database records.',
	'read',
	array(
		'query'  => wp_mem_mcp_string( 'Optional search term (with or without leading @) for people, pages, or relative/ISO dates.' ),
		'pageId' => wp_mem_mcp_id( 'Optional workspace page or record ID for page-scoped mention suggestions.' ),
		'scope'  => wp_mem_mcp_string( 'Optional suggestion scope: comment (default, readable collaborators), note (editors only), or body (page content).', array( 'comment', 'note', 'body' ) ),
		'today'  => wp_mem_mcp_string( 'Optional YYYY-MM-DD reference date for resolving relative dates.' ),
		'limit'  => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 20,
			'default'     => 8,
			'description' => 'Maximum suggestions per kind (1 to 20).',
		),
	),
	array(),
	static function ( array $input ): mixed {
		$raw_q   = ltrim( (string) ( $input['query'] ?? '' ), '@' );
		$date_q  = sanitize_text_field( rtrim( $raw_q, ' ' ) ) . ( preg_match( '/\s$/', $raw_q ) ? ' ' : '' );
		$clean_q = sanitize_text_field( trim( $raw_q ) );
		$limit   = isset( $input['limit'] ) ? max( 1, min( 20, (int) $input['limit'] ) ) : 8;
		$scope   = sanitize_key( (string) ( $input['scope'] ?? 'comment' ) );
		if ( ! in_array( $scope, array( 'comment', 'note', 'body' ), true ) ) {
			$scope = 'comment';
		}
		$today   = wp_mem_mcp_discussions_resolve_today( (string) ( $input['today'] ?? '' ) );
		if ( is_wp_error( $today ) ) {
			return $today;
		}

		$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
		if ( $page_id > 0 ) {
			$result = wp_mem_mcp_request(
				'GET',
				'/sharing/mentions',
				array(
					'page_id' => $page_id,
					'scope'   => $scope,
					'q'       => $date_q,
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$people = array();
			foreach ( (array) ( $result['people'] ?? array() ) as $person ) {
				if ( ! is_array( $person ) ) {
					continue;
				}
				$uid  = absint( $person['id'] ?? 0 );
				$user = $uid > 0 ? get_userdata( $uid ) : false;
				if ( ! ( $user instanceof WP_User ) ) {
					continue;
				}
				$people[] = array(
					'type'   => 'person',
					'id'     => (int) $user->ID,
					'label'  => wp_mem_mentions_safe_user_label( $user ),
					'handle' => wp_mem_mentions_safe_user_handle( $user ),
				);
				if ( count( $people ) >= $limit ) {
					break;
				}
			}

			$pages = array();
			foreach ( (array) ( $result['pages'] ?? array() ) as $page_item ) {
				if ( ! is_array( $page_item ) ) {
					continue;
				}
				$pid = absint( $page_item['id'] ?? 0 );
				if ( $pid <= 0 || null === wp_mem_mcp_discussions_readable_mention_page( $pid, get_current_user_id() ) ) {
					continue;
				}
				$pages[] = array(
					'type'  => 'page',
					'id'    => $pid,
					'label' => sanitize_text_field( (string) ( $page_item['label'] ?? '' ) ),
				);
				if ( count( $pages ) >= $limit ) {
					break;
				}
			}

			return array(
				'today'  => $today,
				'people' => $people,
				'pages'  => $pages,
				'dates'  => wp_mem_mcp_discussions_suggest_dates( $date_q, $today ),
			);
		}

		$result = wp_mem_mcp_request(
			'GET',
			'/mentions/suggest',
			array(
				'q'     => $date_q,
				'scope' => $scope,
				'today' => $today,
				'limit' => $limit,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$people = array();
		$pages  = array();
		$dates  = array();

		foreach ( (array) ( $result['suggestions'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$kind = (string) ( $item['kind'] ?? '' );
			if ( 'person' === $kind ) {
				$people[] = array(
					'type'   => 'person',
					'id'     => absint( $item['id'] ?? 0 ),
					'label'  => sanitize_text_field( (string) ( $item['label'] ?? '' ) ),
					'handle' => sanitize_text_field( (string) ( $item['handle'] ?? '' ) ),
				);
			} elseif ( 'page' === $kind ) {
				$pid = absint( $item['id'] ?? 0 );
				if ( $pid > 0 && null !== wp_mem_mcp_discussions_readable_mention_page( $pid, get_current_user_id() ) ) {
					$pages[] = array(
						'type'  => 'page',
						'id'    => $pid,
						'label' => sanitize_text_field( (string) ( $item['label'] ?? '' ) ),
					);
				}
			} elseif ( 'date' === $kind ) {
				$iso = wp_mem_mentions_parse_iso_date( (string) ( $item['value'] ?? '' ) );
				if ( null !== $iso ) {
					$dates[] = array(
						'type'  => 'date',
						'value' => $iso,
						'label' => $iso,
						'hint'  => ! empty( $item['hint'] ) ? sanitize_text_field( (string) $item['hint'] ) : __( 'Date', 'wp-mem' ),
					);
				}
			}
		}

		if ( ! $dates ) {
			$dates = wp_mem_mcp_discussions_suggest_dates( $date_q, $today );
		}

		return array(
			'today'  => (string) ( $result['today'] ?? $today ),
			'people' => $people,
			'pages'  => $pages,
			'dates'  => $dates,
		);
	},
	static function ( array $input ): mixed {
		$page_id = isset( $input['pageId'] ) ? (int) $input['pageId'] : 0;
		$scope   = sanitize_key( (string) ( $input['scope'] ?? 'comment' ) );
		if ( ! in_array( $scope, array( 'comment', 'note', 'body' ), true ) ) {
			$scope = 'comment';
		}
		if ( function_exists( 'wp_mem_mentions_can_suggest' ) ) {
			return wp_mem_mentions_can_suggest( $page_id, $scope, get_current_user_id() );
		}
		if ( $page_id > 0 ) {
			if ( ! wp_mem_sharing_get_valid_page( $page_id ) ) {
				return false;
			}
			$required = ( 'comment' === $scope ) ? 'comment' : 'edit';
			return wp_mem_sharing_can( $page_id, $required, get_current_user_id() );
		}
		if ( function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( get_current_user_id() ) ) {
			return false;
		}
		return current_user_can( 'edit_posts' );
	},
	array(
		'today'  => wp_mem_mcp_string( 'Reference calendar date in YYYY-MM-DD.' ),
		'people' => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'type'   => wp_mem_mcp_string(),
					'id'     => array( 'type' => 'integer' ),
					'label'  => wp_mem_mcp_string(),
					'handle' => wp_mem_mcp_string(),
				),
			)
		),
		'pages'  => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'type'  => wp_mem_mcp_string(),
					'id'    => array( 'type' => 'integer' ),
					'label' => wp_mem_mcp_string(),
				),
			)
		),
		'dates'  => wp_mem_mcp_list(
			array(
				'type'       => 'object',
				'properties' => array(
					'type'  => wp_mem_mcp_string(),
					'value' => wp_mem_mcp_string(),
					'label' => wp_mem_mcp_string(),
					'hint'  => wp_mem_mcp_string(),
				),
			)
		),
	)
);

// Insert a typed person, page, or date inline mention into a workspace page block.
wp_mem_mcp_register(
	'insert-page-mention',
	array( 66 ),
	'Insert an inline mention into a page block',
	'Insert a wp-mem inline person, page, or date mention token into an existing text block or a new paragraph block on an editable workspace page or record. Validates target access, normalizes dates, never stores private page titles in raw block fallback text, routes eligible new person mentions through deduplicated workspace inbox/email notification settings without re-notifying on repeated saves, and returns viewer-resolved HTML and mention metadata.',
	'write',
	array(
		'pageId'      => wp_mem_mcp_id( 'Editable workspace page or record ID.' ),
		'type'        => wp_mem_mcp_string( 'Mention kind to insert.', array( 'person', 'page', 'date' ) ),
		'targetId'    => wp_mem_mcp_id( 'Target user ID (for person) or readable page ID (for page).' ),
		'date'        => wp_mem_mcp_string( 'YYYY-MM-DD calendar date or supported relative date phrase (for date).' ),
		'today'       => wp_mem_mcp_string( 'Optional YYYY-MM-DD reference date for resolving relative dates.' ),
		'blockIndex'  => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Optional 0-based index of an existing top-level text block to insert into. Omit to append a new paragraph block.',
		),
		'replaceText' => wp_mem_mcp_string( 'Optional exact text within the target block to replace with the mention. Fails with 409 if not found.' ),
		'prefix'      => wp_mem_mcp_string( 'Optional plain text inserted immediately before the mention.' ),
		'suffix'      => wp_mem_mcp_string( 'Optional plain text inserted immediately after the mention.' ),
	),
	array( 'pageId', 'type' ),
	static function ( array $input ): mixed {
		$user_id = get_current_user_id();
		$page_id = (int) $input['pageId'];
		$post    = wp_mem_sharing_get_valid_page( $page_id );
		if ( ! $post || ! wp_mem_sharing_can( $page_id, 'edit', $user_id ) ) {
			return wp_mem_sharing_forbidden( __( 'You do not have permission to edit this page.', 'wp-mem' ) );
		}

		$type = (string) $input['type'];
		if ( 'person' === $type ) {
			$target_id = isset( $input['targetId'] ) ? (int) $input['targetId'] : 0;
			if ( $target_id <= 0 ) {
				return new WP_Error(
					'wp_mem_missing_target',
					__( 'Provide targetId for a person mention.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$user = get_userdata( $target_id );
			if ( ! ( $user instanceof WP_User ) ) {
				return new WP_Error(
					'wp_mem_mention_user_not_found',
					__( 'Mentioned user was not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}
			$label            = wp_mem_mentions_safe_user_label( $user );
			$handle           = wp_mem_mentions_safe_user_handle( $user );
			$mention_html     = sprintf(
				'<span class="wp-mem-mention--person" data-wp-mem-mention-kind="person" data-wp-mem-mention-id="%d">@%s</span>',
				(int) $user->ID,
				esc_html( $label )
			);
			$resolved_mention = array(
				'type'       => 'person',
				'id'         => (int) $user->ID,
				'label'      => $label,
				'handle'     => $handle,
				'href'       => esc_url_raw( (string) get_author_posts_url( $user->ID ) ),
				'accessible' => true,
			);
		} elseif ( 'page' === $type ) {
			$target_id = isset( $input['targetId'] ) ? (int) $input['targetId'] : 0;
			if ( $target_id <= 0 ) {
				return new WP_Error(
					'wp_mem_missing_target',
					__( 'Provide targetId for a page mention.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$target = wp_mem_mcp_discussions_readable_mention_page( $target_id, $user_id );
			if ( null === $target ) {
				return new WP_Error(
					'wp_mem_mention_page_forbidden',
					__( 'You do not have permission to mention that page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			$title            = wp_mem_document_safe_title( $target );
			$display_title    = '' !== $title ? $title : __( 'Untitled page', 'wp-mem' );
			$is_public        = ( 'publish' === $target->post_status ) && empty( $target->post_password );
			$stored_fallback  = $is_public ? $display_title : __( 'Restricted page', 'wp-mem' );
			$mention_html     = sprintf(
				'<span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="%d">%s</span>',
				(int) $target->ID,
				esc_html( $stored_fallback )
			);
			$resolved_mention = array(
				'type'       => 'page',
				'id'         => (int) $target->ID,
				'label'      => $display_title,
				'href'       => esc_url_raw( (string) get_permalink( $target ) ),
				'accessible' => true,
			);
		} else {
			$raw_date = trim( (string) ( $input['date'] ?? '' ) );
			if ( '' === $raw_date ) {
				return new WP_Error(
					'wp_mem_mention_invalid_date',
					__( 'Provide a date value for a date mention.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$today = wp_mem_mcp_discussions_resolve_today( (string) ( $input['today'] ?? '' ) );
			if ( is_wp_error( $today ) ) {
				return $today;
			}
			$iso = wp_mem_mentions_resolve_date_query( $raw_date, $today );
			if ( null === $iso ) {
				return new WP_Error(
					'wp_mem_mention_invalid_date',
					__( 'Date must be a valid YYYY-MM-DD calendar date or supported relative expression.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$mention_html     = sprintf(
				'<time class="wp-mem-mention--date" data-wp-mem-mention-kind="date" data-wp-mem-mention-id="%1$s" datetime="%1$s">%2$s</time>',
				esc_attr( $iso ),
				esc_html( $iso )
			);
			$resolved_mention = array(
				'type'       => 'date',
				'value'      => $iso,
				'label'      => $iso,
				'href'       => null,
				'accessible' => true,
			);
		}

		$prefix       = isset( $input['prefix'] ) ? esc_html( (string) $input['prefix'] ) : '';
		$suffix       = isset( $input['suffix'] ) ? esc_html( (string) $input['suffix'] ) : '';
		$insertion    = $prefix . $mention_html . $suffix;
		$replace_text = isset( $input['replaceText'] ) ? (string) $input['replaceText'] : '';

		$raw_blocks   = parse_blocks( (string) $post->post_content );
		$real_indices = array();
		foreach ( $raw_blocks as $raw_idx => $block ) {
			if ( is_array( $block ) && ! empty( $block['blockName'] ) ) {
				$real_indices[] = $raw_idx;
			}
		}

		if ( isset( $input['blockIndex'] ) ) {
			$target_index = (int) $input['blockIndex'];
			if ( ! isset( $real_indices[ $target_index ] ) ) {
				return new WP_Error(
					'wp_mem_invalid_block_index',
					__( 'Target block index does not exist on this page.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$raw_pos = $real_indices[ $target_index ];
			$mutated = wp_mem_mcp_discussions_mutate_block( $raw_blocks[ $raw_pos ], $insertion, $replace_text );
			if ( is_wp_error( $mutated ) ) {
				return $mutated;
			}
			$raw_blocks[ $raw_pos ] = $mutated;
			$inserted_index         = $target_index;
		} else {
			if ( '' !== $replace_text ) {
				return new WP_Error(
					'wp_mem_invalid_replace_target',
					__( 'Specify blockIndex when using replaceText.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$new_block = array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => "\n<p>" . $insertion . "</p>\n",
				'innerContent' => array( "\n<p>" . $insertion . "</p>\n" ),
			);
			$raw_blocks[]   = $new_block;
			$inserted_index = count( $real_indices );
		}

		$updated_content = trim( serialize_blocks( $raw_blocks ) );
		$saved           = wp_mem_mcp_request(
			'POST',
			'/document/' . $page_id,
			array( 'content' => $updated_content )
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$fresh = get_post( $page_id );
		if ( ! ( $fresh instanceof WP_Post ) ) {
			return new WP_Error( 'wp_mem_document_unavailable', __( 'Page could not be reloaded.', 'wp-mem' ), array( 'status' => 500 ) );
		}

		return array(
			'pageId'     => $page_id,
			'blockIndex' => $inserted_index,
			'mention'    => $resolved_mention,
			'mentions'   => wp_mem_mcp_discussions_extract_page_mentions( $fresh, $user_id ),
			'html'       => wp_mem_mcp_discussions_render_page_html( $fresh, $user_id ),
		);
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'edit', get_current_user_id() );
	},
	array(
		'pageId'     => array( 'type' => 'integer' ),
		'blockIndex' => array( 'type' => 'integer' ),
		'mention'    => wp_mem_mcp_discussions_mention_output_schema(),
		'mentions'   => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_output_schema() ),
		'html'       => wp_mem_mcp_string( 'Viewer-resolved sanitized HTML for the updated page.' ),
	)
);

// Read resolved inline mentions and rendered HTML for a workspace page.
wp_mem_mcp_register(
	'get-page-mentions',
	array( 66 ),
	'Get resolved page mentions',
	'Read viewer-resolved inline person, page, and date mention metadata and rendered HTML for a readable workspace page or record. Masks inaccessible private page titles, IDs, and links for the current viewer.',
	'read',
	array(
		'pageId' => wp_mem_mcp_id( 'Readable workspace page or record ID.' ),
	),
	array( 'pageId' ),
	static function ( array $input ): mixed {
		$user_id = get_current_user_id();
		$page_id = (int) $input['pageId'];
		$post    = wp_mem_sharing_get_valid_page( $page_id );
		if ( ! $post || ! wp_mem_sharing_can( $page_id, 'read', $user_id ) ) {
			return wp_mem_sharing_forbidden();
		}

		return array(
			'pageId'   => $page_id,
			'html'     => wp_mem_mcp_discussions_render_page_html( $post, $user_id ),
			'mentions' => wp_mem_mcp_discussions_extract_page_mentions( $post, $user_id ),
		);
	},
	static function ( array $input ): mixed {
		return wp_mem_sharing_can( (int) ( $input['pageId'] ?? 0 ), 'read', get_current_user_id() );
	},
	array(
		'pageId'   => array( 'type' => 'integer' ),
		'html'     => wp_mem_mcp_string( 'Viewer-resolved sanitized page HTML with inaccessible mentions masked.' ),
		'mentions' => wp_mem_mcp_list( wp_mem_mcp_discussions_mention_output_schema() ),
	)
);

// Read the authenticated user's workspace inbox.
wp_mem_mcp_register(
	'get-inbox',
	array( 67, 68 ),
	'Get workspace inbox',
	'Read the authenticated user’s workspace notification inbox (ordered newest first), unread count, visible page IDs, and paginated permission-checked unresolved workspace follow-ups (open/overdue database tasks and standalone tasks without a database, editor-only open notes, unchecked checklists, and pending review pages) so all outstanding work remains reachable even when notification activity is empty. Pass followUpPage (1-based) and followUpPerPage (1-25, default 12) and inspect followUpPagination while hasMore is true. Includes permitted discussion target metadata (scope and threadId matching get-discussions) when the target comment or private note still exists. Automatically removes items for pages whose access was revoked (or private notes if edit access was lost) and masks inaccessible mentioned page titles.',
	'read',
	array(
		'unreadOnly'      => array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'When true, return only unread notifications in items while keeping accurate unread count.',
		),
		'followUpPage'    => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'default'     => 1,
			'description' => '1-based follow-up page number (default 1). Clamps to totalPages if the accessible set shrinks.',
		),
		'followUpPerPage' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 25,
			'default'     => 12,
			'description' => 'Maximum follow-up items returned per page (1 to 25, default 12).',
		),
	),
	array(),
	static function ( array $input ): mixed {
		$params = array();
		if ( isset( $input['followUpPage'] ) ) {
			$params['followUpPage'] = (int) $input['followUpPage'];
		}
		if ( isset( $input['followUpPerPage'] ) ) {
			$params['followUpPerPage'] = (int) $input['followUpPerPage'];
		}

		$inbox = wp_mem_mcp_request( 'GET', '/inbox', $params );
		if ( is_wp_error( $inbox ) ) {
			return $inbox;
		}

		$filtered = wp_mem_mcp_discussions_filter_inbox( $inbox, get_current_user_id() );
		if ( ! empty( $input['unreadOnly'] ) ) {
			$filtered['items'] = array_values(
				array_filter(
					$filtered['items'],
					static function ( mixed $item ): mixed {
						return is_array( $item ) && empty( $item['read'] );
					}
				)
			);
		}

		return $filtered;
	},
	static function (): mixed {
		return is_user_logged_in() && current_user_can( 'read' );
	},
	wp_mem_mcp_discussions_inbox_output_properties()
);

// Mark one or all readable inbox items as read or unread.
wp_mem_mcp_register(
	'mark-inbox-read',
	array( 68 ),
	'Mark inbox notifications read or unread',
	'Mark a single readable inbox notification by ID or all readable inbox notifications for the authenticated user as read (or unread). Returns the updated permission-filtered inbox.',
	'set',
	array(
		'id'   => wp_mem_mcp_string( 'Notification ID to update. Required unless all is true.' ),
		'all'  => array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Set true to update all currently accessible inbox notifications.',
		),
		'read' => array(
			'type'        => 'boolean',
			'default'     => true,
			'description' => 'Target read state (true for read, false for unread).',
		),
	),
	array(),
	static function ( array $input ): mixed {
		$user_id   = get_current_user_id();
		$mark_all  = ! empty( $input['all'] );
		$target_id = trim( sanitize_text_field( (string) ( $input['id'] ?? '' ) ) );
		$read_flag = array_key_exists( 'read', $input ) ? (bool) $input['read'] : true;

		if ( ! $mark_all && '' === $target_id ) {
			return new WP_Error(
				'wp_mem_inbox_invalid_input',
				__( 'Provide a notification id or set all to true.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( ! $mark_all ) {
			$disallowed = wp_mem_mcp_discussions_disallowed_note_inbox_ids( $user_id );
			if ( isset( $disallowed[ $target_id ] ) ) {
				return new WP_Error(
					'wp_mem_inbox_not_found',
					__( 'Notification not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}
		}

		$body = array(
			'all'  => $mark_all,
			'read' => $read_flag,
		);
		if ( ! $mark_all ) {
			$body['id'] = $target_id;
		}

		$result = wp_mem_mcp_request( 'POST', '/inbox/read', $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return wp_mem_mcp_discussions_filter_inbox( $result, $user_id );
	},
	static function (): mixed {
		return is_user_logged_in() && current_user_can( 'read' );
	},
	wp_mem_mcp_discussions_inbox_output_properties()
);
